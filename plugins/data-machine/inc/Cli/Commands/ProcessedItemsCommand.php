<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This CLI command reports and repairs Data Machine custom-table state; fresh reads are required.
/**
 * WP-CLI Processed Items Command
 *
 * Wraps ProcessedItemsAbilities for deduplication tracking management.
 *
 * @package DataMachine\Cli\Commands
 * @since 0.41.0
 */

namespace DataMachine\Cli\Commands;

use WP_CLI;
use DataMachine\Cli\BaseCommand;
use DataMachine\Abilities\ProcessedItemsAbilities;
use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\JobStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Processed items (deduplication) management.
 *
 * @since 0.41.0
 */
class ProcessedItemsCommand extends BaseCommand {

	/**
	 * Legacy job status written before AI rejections finished as completed_no_items.
	 */
	private const LEGACY_SOURCE_REJECTED_JOB_STATUS = 'agent_skipped - source-rejected';

	/**
	 * Step result value FetchItemDispositionTool records for reject_source.
	 */
	private const SOURCE_REJECTED_STEP_RESULT = 'source_rejected';

	/**
	 * Engine data key FetchItemDispositionTool records the rejection reason under.
	 */
	private const SOURCE_REJECTION_REASON_KEY = 'source_rejection_reason';

	/**
	 * Audit processed items vs actual published posts per flow.
	 *
	 * Shows how many items were marked as "processed" in dedup tracking
	 * versus how many posts were actually published. A large gap indicates
	 * items that were fetched and deduped but never imported (the max_items
	 * burn bug).
	 *
	 * ## OPTIONS
	 *
	 * [--handler=<handler_type>]
	 * : Filter to a specific handler type (e.g., "source_api", "catalog_import", "web_scraper").
	 *
	 * [--pipeline=<pipeline_id>]
	 * : Filter to a specific pipeline.
	 *
	 * [--min-waste=<count>]
	 * : Only show flows with at least this many wasted items. Default: 10.
	 *
	 * [--format=<format>]
	 * : Output format. Default: table.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine processed-items audit
	 *     wp datamachine processed-items audit --handler=source_api
	 *     wp datamachine processed-items audit --pipeline=3 --min-waste=0
	 *
	 * @subcommand audit
	 */
	public function audit( array $args, array $assoc_args ): void {
		global $wpdb;

		$handler_filter  = $assoc_args['handler'] ?? null;
		$pipeline_filter = isset( $assoc_args['pipeline'] ) ? (int) $assoc_args['pipeline'] : null;
		$min_waste       = (int) ( $assoc_args['min-waste'] ?? 10 );
		$format          = $assoc_args['format'] ?? 'table';

		$db    = new ProcessedItems();
		$table = $db->get_table_name();

		// Get processed items grouped by flow_step_id and source_type.
		// Pipeline + flow IDs are parsed from flow_step_id in PHP (deterministic prefix
		// {pipeline_id}_{uuid}_{flow_id}); avoiding SQL string functions like
		// SUBSTRING_INDEX keeps this portable across MySQL and the SQLite drop-in.
		$where_clauses = array();
		$prepare_args  = array( $table );

		if ( $handler_filter ) {
			$where_clauses[] = 'source_type = %s';
			$prepare_args[]  = $handler_filter;
		}

		if ( null !== $pipeline_filter ) {
			// flow_step_id always begins with the pipeline_id followed by an underscore.
			$where_clauses[] = 'flow_step_id LIKE %s';
			$prepare_args[]  = $wpdb->esc_like( $pipeline_filter . '_' ) . '%';
		}

		$where_sql = ! empty( $where_clauses ) ? 'WHERE ' . implode( ' AND ', $where_clauses ) : '';

		// Fixed predicates and their values are constructed together before preparation.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The generated WHERE clause contains fixed predicates with matching prepared values.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					flow_step_id,
					source_type,
					COUNT(*) as processed_count,
					MIN(processed_timestamp) as first_processed,
					MAX(processed_timestamp) as last_processed
				FROM %i
				{$where_sql}
				GROUP BY flow_step_id, source_type
				ORDER BY processed_count DESC",
				...$prepare_args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( empty( $results ) ) {
			WP_CLI::log( 'No processed items found.' );
			return;
		}

		// Enrich with flow names; pipeline_id and flow_id come from the flow_step_id prefix.
		$db_flows = new \DataMachine\Core\Database\Flows\Flows();
		$rows     = array();

		foreach ( $results as $row ) {
			$ids = $this->parse_flow_step_id( (string) $row['flow_step_id'] );
			if ( null === $ids ) {
				// Malformed flow_step_id — skip rather than misattribute.
				continue;
			}

			$pipeline_id = $ids['pipeline_id'];
			$flow_id     = $ids['flow_id'];

			// Defensive: skip rows that slipped past the LIKE filter (shouldn't happen).
			if ( null !== $pipeline_filter && $pipeline_id !== $pipeline_filter ) {
				continue;
			}

			$processed = (int) $row['processed_count'];
			$waste     = $processed; // Conservative: all processed items are "waste" until proven otherwise.

			if ( $waste < $min_waste ) {
				continue;
			}

			$flow      = $db_flows->get_flow( $flow_id );
			$flow_name = is_array( $flow ) ? ( $flow['flow_name'] ?? '(deleted)' ) : '(deleted)';

			$rows[] = array(
				'flow_id'     => $flow_id,
				'flow_name'   => $flow_name,
				'pipeline_id' => $pipeline_id,
				'handler'     => $row['source_type'],
				'processed'   => $processed,
				'first_seen'  => $row['first_processed'],
				'last_seen'   => $row['last_processed'],
			);
		}

		if ( empty( $rows ) ) {
			WP_CLI::log( 'No flows match the criteria.' );
			return;
		}

		// Summary.
		$total_processed = array_sum( array_column( $rows, 'processed' ) );
		WP_CLI::log( sprintf( 'Total processed items across %d flows: %s', count( $rows ), number_format( $total_processed ) ) );
		WP_CLI::log( '' );

		WP_CLI\Utils\format_items( $format, $rows, array_keys( $rows[0] ) );
	}

	/**
	 * Parse pipeline_id and flow_id from a flow_step_id.
	 *
	 * Format: {pipeline_id}_{uuid}_{flow_id}, where pipeline_id and flow_id are
	 * positive integers and uuid is a v4 UUID (contains dashes, no underscores).
	 *
	 * @param string $flow_step_id Composite flow step ID.
	 * @return array{pipeline_id:int,flow_id:int}|null Null when the input is malformed.
	 */
	private function parse_flow_step_id( string $flow_step_id ): ?array {
		if ( '' === $flow_step_id ) {
			return null;
		}

		$first_underscore = strpos( $flow_step_id, '_' );
		$last_underscore  = strrpos( $flow_step_id, '_' );

		if ( false === $first_underscore || false === $last_underscore || $first_underscore === $last_underscore ) {
			return null;
		}

		$pipeline_part = substr( $flow_step_id, 0, $first_underscore );
		$flow_part     = substr( $flow_step_id, $last_underscore + 1 );

		if ( ! ctype_digit( $pipeline_part ) || ! ctype_digit( $flow_part ) ) {
			return null;
		}

		return array(
			'pipeline_id' => (int) $pipeline_part,
			'flow_id'     => (int) $flow_part,
		);
	}

	/**
	 * Clear processed items for a pipeline, flow, handler, or date range.
	 *
	 * Resets deduplication tracking so items can be re-processed.
	 *
	 * ## OPTIONS
	 *
	 * [--pipeline=<pipeline_id>]
	 * : Clear all processed items for this pipeline ID.
	 *
	 * [--flow=<flow_id>]
	 * : Clear all processed items for this flow ID.
	 *
	 * [--handler=<handler_type>]
	 * : Clear all processed items for this handler type (e.g., "source_api", "catalog_import").
	 *
	 * [--after=<date>]
	 * : Only clear items processed after this date (YYYY-MM-DD or datetime).
	 *
	 * [--before=<date>]
	 * : Only clear items processed before this date (YYYY-MM-DD or datetime).
	 *
	 * [--all]
	 * : Clear ALL processed items. Requires --yes.
	 *
	 * [--dry-run]
	 * : Show what would be deleted without actually deleting.
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine processed-items clear --pipeline=12
	 *     wp datamachine processed-items clear --flow=42
	 *     wp datamachine processed-items clear --handler=source_api --yes
	 *     wp datamachine processed-items clear --handler=source_api --after=2025-01-01
	 *     wp datamachine processed-items clear --all --yes
	 *     wp datamachine processed-items clear --handler=catalog_import --dry-run
	 *
	 * @subcommand clear
	 */
	public function clear( array $args, array $assoc_args ): void {
		$pipeline_id  = $assoc_args['pipeline'] ?? null;
		$flow_id      = $assoc_args['flow'] ?? null;
		$handler      = $assoc_args['handler'] ?? null;
		$after        = $assoc_args['after'] ?? null;
		$before       = $assoc_args['before'] ?? null;
		$clear_all    = isset( $assoc_args['all'] );
		$dry_run      = isset( $assoc_args['dry-run'] );
		$skip_confirm = isset( $assoc_args['yes'] );

		// Validate: need at least one filter.
		$has_filter = $pipeline_id || $flow_id || $handler || $after || $before || $clear_all;
		if ( ! $has_filter ) {
			WP_CLI::error( 'Specify at least one of: --pipeline, --flow, --handler, --after, --before, or --all.' );
			return;
		}

		// Handler, date, and all scopes use the filtered query path.
		if ( $handler || $after || $before || $clear_all ) {
			$this->clear_with_filters( $assoc_args );
			return;
		}

		// For pipeline-only and flow-only clears, validate the same target for preview and deletion.
		if ( $pipeline_id && $flow_id ) {
			WP_CLI::error( 'Specify either --pipeline or --flow, not both.' );
			return;
		}

		$clear_type = $pipeline_id ? 'pipeline' : 'flow';
		$target_id  = (int) ( $pipeline_id ? $pipeline_id : $flow_id );

		if ( $dry_run ) {
			if ( 0 === $target_id ) {
				WP_CLI::error( 'Target ID is required and must be an integer.' );
				return;
			}

			$this->clear_with_filters(
				array(
					$clear_type => $target_id,
					'dry-run'   => true,
				)
			);
			return;
		}

		if ( ! $skip_confirm ) {
			WP_CLI::confirm(
				sprintf( 'Clear all processed items for %s %d? This resets deduplication.', $clear_type, $target_id )
			);
		}

		$ability = new ProcessedItemsAbilities();
		$result  = $ability->executeClearProcessedItems(
			array(
				'clear_type' => $clear_type,
				'target_id'  => $target_id,
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['error'] ?? 'Failed to clear processed items.' );
			return;
		}

		WP_CLI::success( $result['message'] );
	}

	/**
	 * Preview or clear processed items using scoped DB queries.
	 *
	 * @param array $assoc_args CLI associative args.
	 */
	private function clear_with_filters( array $assoc_args ): void {
		global $wpdb;

		$handler      = $assoc_args['handler'] ?? null;
		$pipeline_id  = $assoc_args['pipeline'] ?? null;
		$flow_id      = $assoc_args['flow'] ?? null;
		$after        = $assoc_args['after'] ?? null;
		$before       = $assoc_args['before'] ?? null;
		$clear_all    = isset( $assoc_args['all'] );
		$dry_run      = isset( $assoc_args['dry-run'] );
		$skip_confirm = isset( $assoc_args['yes'] );

		$db    = new ProcessedItems();
		$table = $db->get_table_name();

		$where_parts = array();
		$values      = array( $table );

		if ( $handler ) {
			$where_parts[] = 'source_type = %s';
			$values[]      = $handler;
		}

		if ( $flow_id ) {
			$where_parts[] = 'flow_step_id LIKE %s';
			$values[]      = ProcessedItems::flow_step_id_pattern_for_flow( $flow_id );
		}

		if ( $pipeline_id ) {
			// Get flows for this pipeline and build OR condition.
			$db_flows = new \DataMachine\Core\Database\Flows\Flows();
			$flows    = $db_flows->get_flows_for_pipeline( (int) $pipeline_id );

			if ( empty( $flows ) && ! $dry_run ) {
				WP_CLI::error( sprintf( 'No flows found for pipeline %s.', $pipeline_id ) );
				return;
			}

			$flow_patterns = array();
			foreach ( $flows as $flow ) {
				$flow_patterns[] = 'flow_step_id LIKE %s';
				$values[]        = ProcessedItems::flow_step_id_pattern_for_flow( $flow['flow_id'] );
			}
			$where_parts[] = empty( $flow_patterns ) ? '1 = 0' : '(' . implode( ' OR ', $flow_patterns ) . ')';
		}

		if ( $after ) {
			$where_parts[] = 'processed_timestamp >= %s';
			$values[]      = $after;
		}

		if ( $before ) {
			$where_parts[] = 'processed_timestamp <= %s';
			$values[]      = $before;
		}

		if ( ! $clear_all && empty( $where_parts ) ) {
			WP_CLI::error( 'No valid filters provided.' );
			return;
		}

		$where_sql = ! empty( $where_parts ) ? 'WHERE ' . implode( ' AND ', $where_parts ) : '';

		// Count first.
		// Fixed predicates and their values are constructed together before preparation.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The generated WHERE clause contains fixed predicates with matching prepared values.
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i {$where_sql}", ...$values ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( 0 === $count && ! $dry_run ) {
			WP_CLI::log( 'No processed items match the criteria.' );
			return;
		}

		// Build description for confirmation.
		$desc_parts = array();
		if ( $handler ) {
			$desc_parts[] = "handler={$handler}";
		}
		if ( $pipeline_id ) {
			$desc_parts[] = "pipeline={$pipeline_id}";
		}
		if ( $flow_id ) {
			$desc_parts[] = "flow={$flow_id}";
		}
		if ( $after ) {
			$desc_parts[] = "after={$after}";
		}
		if ( $before ) {
			$desc_parts[] = "before={$before}";
		}
		if ( $clear_all ) {
			$desc_parts[] = 'ALL';
		}

		$desc = implode( ', ', $desc_parts );

		if ( $dry_run ) {
			WP_CLI::log( sprintf( 'DRY RUN: Would delete %s processed items matching: %s', number_format( $count ), $desc ) );
			return;
		}

		if ( ! $skip_confirm ) {
			WP_CLI::confirm(
				sprintf( 'Delete %s processed items matching: %s?', number_format( $count ), $desc )
			);
		}

		// Delete.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The generated WHERE clause contains fixed predicates with matching prepared values.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i {$where_sql}", ...$values ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $deleted ) {
			WP_CLI::error( 'Database error during deletion: ' . $wpdb->last_error );
			return;
		}

		WP_CLI::success( sprintf( 'Deleted %s processed items (%s).', number_format( $deleted ), $desc ) );
	}

	/**
	 * Remove orphaned processed items whose jobs no longer exist.
	 *
	 * When completed-job retention purges old jobs, their processed_items
	 * records can persist longer (different retention window). These orphans
	 * block re-ingestion because dedup says "already processed" but the
	 * evidence (the job) is gone. This command cleans them up.
	 *
	 * ## OPTIONS
	 *
	 * [--flow=<flow_id>]
	 * : Only clean orphans for this flow ID.
	 *
	 * [--dry-run]
	 * : Show what would be deleted without actually deleting.
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine processed-items cleanup-orphans --dry-run
	 *     wp datamachine processed-items cleanup-orphans --yes
	 *     wp datamachine processed-items cleanup-orphans --flow=9 --yes
	 *
	 * @subcommand cleanup-orphans
	 */
	public function cleanup_orphans( array $args, array $assoc_args ): void {
		global $wpdb;

		$flow_id      = $assoc_args['flow'] ?? null;
		$dry_run      = isset( $assoc_args['dry-run'] );
		$skip_confirm = isset( $assoc_args['yes'] );

		$db    = new ProcessedItems();
		$table = $db->get_table_name();
		$jobs  = $wpdb->prefix . 'datamachine_jobs';

		$where_extra = '';
		$values      = array( $table, $jobs );

		if ( $flow_id ) {
			$where_extra = ' AND pi.flow_step_id LIKE %s';
			$values[]    = ProcessedItems::flow_step_id_pattern_for_flow( $flow_id );
		}

		// Count orphans.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The optional flow predicate is fixed and paired with its prepared value.
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i pi LEFT JOIN %i j ON pi.job_id = j.job_id WHERE j.job_id IS NULL{$where_extra}", ...$values ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( 0 === $count ) {
			WP_CLI::success( 'No orphaned processed items found.' );
			return;
		}

		$scope = $flow_id ? sprintf( 'flow %d', (int) $flow_id ) : 'all flows';

		if ( $dry_run ) {
			WP_CLI::log( sprintf( 'DRY RUN: Would delete %s orphaned processed items for %s.', number_format( $count ), $scope ) );
			return;
		}

		if ( ! $skip_confirm ) {
			WP_CLI::confirm(
				sprintf( 'Delete %s orphaned processed items for %s? This unblocks re-ingestion of those items.', number_format( $count ), $scope )
			);
		}

		// Delete orphans.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The optional flow predicate is fixed and paired with its prepared value.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE pi FROM %i pi LEFT JOIN %i j ON pi.job_id = j.job_id WHERE j.job_id IS NULL{$where_extra}", ...$values ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( false === $deleted ) {
			WP_CLI::error( 'Database error during deletion: ' . $wpdb->last_error );
			return;
		}

		WP_CLI::success( sprintf( 'Deleted %s orphaned processed items for %s.', number_format( $deleted ), $scope ) );
	}

	/**
	 * List processed items whose owning job rejected its source.
	 *
	 * Matches persisted rejection evidence by default: legacy
	 * `agent_skipped - source-rejected` jobs and current reject_source jobs
	 * (typically `completed_no_items`) that recorded a source_rejection_reason.
	 *
	 * ## OPTIONS
	 *
	 * [--pipeline=<pipeline_id>]
	 * : Filter by owning job pipeline ID.
	 *
	 * [--flow=<flow_id>]
	 * : Filter by owning job flow ID.
	 *
	 * [--source-type=<source_type>]
	 * : Filter by processed item source type.
	 *
	 * [--after=<date>]
	 * : Only include items processed on or after this date (YYYY-MM-DD or datetime).
	 *
	 * [--before=<date>]
	 * : Only include items processed on or before this date (YYYY-MM-DD or datetime).
	 *
	 * [--job-status=<status>]
	 * : Match owning jobs by this exact status instead of persisted source-rejection
	 * evidence. By default, jobs match when they carry the legacy
	 * `agent_skipped - source-rejected` status or a `reject_source` step result
	 * with a non-empty `source_rejection_reason`, so empty `completed_no_items`
	 * runs without rejection evidence are excluded.
	 *
	 * [--reason=<substring>]
	 * : Only match jobs whose recorded source_rejection_reason contains this substring.
	 *
	 * [--limit=<count>]
	 * : Maximum rows to display. Default: 50.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format. Default: table.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine processed-items source-rejected --pipeline=12
	 *     wp datamachine processed-items source-rejected --source-type=slack --after=2026-05-01 --format=json
	 *     wp datamachine processed-items source-rejected --flow=34 --reason=location
	 *
	 * @subcommand source-rejected
	 */
	public function source_rejected( array $args, array $assoc_args ): void {
		global $wpdb;

		$limit  = max( 1, (int) ( $assoc_args['limit'] ?? 50 ) );
		$format = $assoc_args['format'] ?? 'table';

		$db              = new ProcessedItems();
		$processed_table = $db->get_table_name();
		$jobs_table      = $wpdb->prefix . 'datamachine_jobs';
		$query_parts     = $this->build_source_rejected_query_parts( $assoc_args, $processed_table, $jobs_table );

		$count_sql = "SELECT COUNT(*) FROM %i pi INNER JOIN %i j ON pi.job_id = j.job_id {$query_parts['where_sql']}";
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The query helper returns fixed predicates with matching prepared values.
		$count = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, ...$query_parts['values'] ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( 0 === $count ) {
			WP_CLI::log( 'No source-rejected processed items match the criteria.' );
			return;
		}

		$rows_sql = "SELECT
				pi.id,
				pi.flow_step_id,
				pi.source_type,
				pi.item_identifier,
				pi.job_id,
				j.pipeline_id,
				j.flow_id,
				j.status AS job_status,
				pi.processed_timestamp,
				j.completed_at
			FROM %i pi
			INNER JOIN %i j ON pi.job_id = j.job_id
			{$query_parts['where_sql']}
			ORDER BY pi.processed_timestamp DESC, pi.id DESC
			LIMIT %d";

		$row_values = array_merge( $query_parts['values'], array( $limit ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The query helper returns fixed predicates with matching prepared values.
		$rows = $wpdb->get_results( $wpdb->prepare( $rows_sql, ...$row_values ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		WP_CLI::log( sprintf( 'Matched %s source-rejected processed item(s). Showing %d example(s).', number_format( $count ), count( $rows ) ) );

		$formatted = array_map(
			static function ( array $row ): array {
				return array(
					'id'                  => (int) $row['id'],
					'job_id'              => (int) $row['job_id'],
					'pipeline_id'         => $row['pipeline_id'],
					'flow_id'             => $row['flow_id'],
					'flow_step_id'        => $row['flow_step_id'],
					'source_type'         => $row['source_type'],
					'item_identifier'     => $row['item_identifier'],
					'job_status'          => $row['job_status'],
					'processed_timestamp' => $row['processed_timestamp'],
					'completed_at'        => $row['completed_at'],
				);
			},
			(array) $rows
		);

		WP_CLI\Utils\format_items( $format, $formatted, array_keys( $formatted[0] ) );
	}

	/**
	 * Clear processed rows whose owning job rejected its source.
	 *
	 * Uses the same persisted rejection evidence as `source-rejected`, so
	 * empty `completed_no_items` runs without a rejection are left alone.
	 *
	 * ## OPTIONS
	 *
	 * [--pipeline=<pipeline_id>]
	 * : Filter by owning job pipeline ID.
	 *
	 * [--flow=<flow_id>]
	 * : Filter by owning job flow ID.
	 *
	 * [--source-type=<source_type>]
	 * : Filter by processed item source type.
	 *
	 * [--after=<date>]
	 * : Only clear items processed on or after this date (YYYY-MM-DD or datetime).
	 *
	 * [--before=<date>]
	 * : Only clear items processed on or before this date (YYYY-MM-DD or datetime).
	 *
	 * [--job-status=<status>]
	 * : Match owning jobs by this exact status instead of persisted source-rejection
	 * evidence. By default, jobs match when they carry the legacy
	 * `agent_skipped - source-rejected` status or a `reject_source` step result
	 * with a non-empty `source_rejection_reason`, so empty `completed_no_items`
	 * runs without rejection evidence are excluded.
	 *
	 * [--reason=<substring>]
	 * : Only match jobs whose recorded source_rejection_reason contains this substring.
	 *
	 * [--dry-run]
	 * : Show matching counts and example identifiers without deleting.
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine processed-items clear-source-rejected --pipeline=12 --dry-run
	 *     wp datamachine processed-items clear-source-rejected --source-type=slack --after=2026-05-01 --yes
	 *     wp datamachine processed-items clear-source-rejected --flow=34 --reason=irrelevant_location --dry-run
	 *
	 * @subcommand clear-source-rejected
	 */
	public function clear_source_rejected( array $args, array $assoc_args ): void {
		global $wpdb;

		$dry_run      = isset( $assoc_args['dry-run'] );
		$skip_confirm = isset( $assoc_args['yes'] );
		$examples     = 10;

		$db              = new ProcessedItems();
		$processed_table = $db->get_table_name();
		$jobs_table      = $wpdb->prefix . 'datamachine_jobs';
		$query_parts     = $this->build_source_rejected_query_parts( $assoc_args, $processed_table, $jobs_table );

		$ids_sql = "SELECT pi.id, pi.job_id, pi.source_type, pi.item_identifier, pi.processed_timestamp
			FROM %i pi
			INNER JOIN %i j ON pi.job_id = j.job_id
			{$query_parts['where_sql']}
			ORDER BY pi.processed_timestamp DESC, pi.id DESC";
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The query helper returns fixed predicates with matching prepared values.
		$matches = $wpdb->get_results( $wpdb->prepare( $ids_sql, ...$query_parts['values'] ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( empty( $matches ) ) {
			WP_CLI::log( 'No source-rejected processed items match the criteria.' );
			return;
		}

		$count        = count( $matches );
		$description  = $this->describe_source_rejected_filters( $assoc_args );
		$example_rows = array_slice( $matches, 0, $examples );

		WP_CLI::log( sprintf( 'Matched %s source-rejected processed item(s) for %s.', number_format( $count ), $description ) );
		WP_CLI::log( 'Examples:' );
		WP_CLI\Utils\format_items( 'table', $example_rows, array( 'id', 'job_id', 'source_type', 'item_identifier', 'processed_timestamp' ) );

		if ( $dry_run ) {
			WP_CLI::log( sprintf( 'DRY RUN: Would delete %s processed item(s).', number_format( $count ) ) );
			return;
		}

		if ( ! $skip_confirm ) {
			WP_CLI::confirm( sprintf( 'Delete %s processed item(s) for %s? This allows matching source items to be fetched again.', number_format( $count ), $description ) );
		}

		$deleted = 0;
		$ids     = array_map( 'intval', array_column( $matches, 'id' ) );
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = sprintf( 'DELETE FROM %%i WHERE id IN (%s)', $placeholders );
			/** @var literal-string $sql */
			$values = array_merge( array( $processed_table ), $chunk );
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The bounded fragment contains integer placeholders only.
			$result = $wpdb->query( $wpdb->prepare( $sql, ...$values ) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( false === $result ) {
				WP_CLI::error( 'Database error during deletion: ' . $wpdb->last_error );
				return;
			}
			$deleted += (int) $result;
		}

		WP_CLI::success( sprintf( 'Deleted %s source-rejected processed item(s) for %s.', number_format( $deleted ), $description ) );
	}

	/**
	 * Build source-rejected processed-item query filters.
	 *
	 * @param array  $assoc_args CLI associative args.
	 * @param string $processed_table Processed items table name.
	 * @param string $jobs_table Jobs table name.
	 * @return array{where_sql:string,values:array<int,mixed>}
	 */
	private function build_source_rejected_query_parts( array $assoc_args, string $processed_table, string $jobs_table ): array {
		global $wpdb;

		$job_status  = isset( $assoc_args['job-status'] ) ? trim( (string) $assoc_args['job-status'] ) : '';
		$reason      = isset( $assoc_args['reason'] ) ? trim( (string) $assoc_args['reason'] ) : '';
		$pipeline_id = $assoc_args['pipeline'] ?? null;
		$flow_id     = $assoc_args['flow'] ?? null;
		$source_type = $assoc_args['source-type'] ?? null;
		$after       = $assoc_args['after'] ?? null;
		$before      = $assoc_args['before'] ?? null;

		$where_parts = array( 'pi.status = %s' );
		$values      = array( $processed_table, $jobs_table, ProcessedItems::STATUS_PROCESSED );

		if ( '' !== $job_status ) {
			// Explicit operator override: match the owning job status only.
			$parsed_status = JobStatus::fromString( $job_status );
			if ( $parsed_status->hasReason() ) {
				$where_parts[] = '(j.status = %s OR (j.status = %s AND (j.status_reason = %s OR j.engine_data LIKE %s)))';
				$values[]      = $job_status;
				$values[]      = $parsed_status->getBaseStatus();
				$values[]      = $parsed_status->getReason();
				$values[]      = '%' . $wpdb->esc_like( '"job_status_reason":"' . $parsed_status->getReason() . '"' ) . '%';
			} else {
				$where_parts[] = 'j.status = %s';
				$values[]      = $parsed_status->getBaseStatus();
			}
		} else {
			// Default: match persisted source-rejection evidence, not a status string.
			// Legacy runs finished as `agent_skipped - source-rejected`; current AI
			// reject_source runs finish as completed_no_items with the rejection
			// recorded in engine_data step_results (see FetchItemDispositionTool).
			$legacy        = JobStatus::fromString( self::LEGACY_SOURCE_REJECTED_JOB_STATUS );
			$where_parts[] = '(j.status = %s OR (j.status = %s AND (j.status_reason = %s OR j.engine_data LIKE %s)) OR j.engine_data LIKE %s OR j.engine_data REGEXP %s)';
			$values[]      = self::LEGACY_SOURCE_REJECTED_JOB_STATUS;
			$values[]      = $legacy->getBaseStatus();
			$values[]      = $legacy->getReason();
			$values[]      = '%' . $wpdb->esc_like( '"job_status_reason":"' . $legacy->getReason() . '"' ) . '%';
			$values[]      = '%' . $wpdb->esc_like( '"result":"' . self::SOURCE_REJECTED_STEP_RESULT . '"' ) . '%';
			$values[]      = '"' . self::SOURCE_REJECTION_REASON_KEY . '":"[^"]';
		}

		if ( '' !== $reason ) {
			$where_parts[] = 'j.engine_data REGEXP %s';
			$values[]      = '"' . self::SOURCE_REJECTION_REASON_KEY . '":"[^"]*' . self::regex_literal( self::json_string_fragment( $reason ) );
		}

		if ( null !== $pipeline_id && '' !== (string) $pipeline_id ) {
			$where_parts[] = 'j.pipeline_id = %s';
			$values[]      = (string) $pipeline_id;
		}

		if ( null !== $flow_id && '' !== (string) $flow_id ) {
			$where_parts[] = 'j.flow_id = %s';
			$values[]      = (string) $flow_id;
		}

		if ( null !== $source_type && '' !== (string) $source_type ) {
			$where_parts[] = 'pi.source_type = %s';
			$values[]      = (string) $source_type;
		}

		if ( null !== $after && '' !== (string) $after ) {
			$where_parts[] = 'pi.processed_timestamp >= %s';
			$values[]      = (string) $after;
		}

		if ( null !== $before && '' !== (string) $before ) {
			$where_parts[] = 'pi.processed_timestamp <= %s';
			$values[]      = (string) $before;
		}

		return array(
			'where_sql' => 'WHERE ' . implode( ' AND ', $where_parts ),
			'values'    => $values,
		);
	}

	/**
	 * Encode a value the way it appears inside a JSON string in engine_data.
	 *
	 * @param string $value Raw value.
	 * @return string JSON string body without surrounding quotes.
	 */
	private static function json_string_fragment( string $value ): string {
		$encoded = wp_json_encode( $value );
		if ( ! is_string( $encoded ) || strlen( $encoded ) < 2 ) {
			return $value;
		}

		return substr( $encoded, 1, -1 );
	}

	/**
	 * Escape a literal for use inside a SQL REGEXP pattern.
	 *
	 * Every character outside [A-Za-z0-9_ ] is backslash-escaped, which both
	 * MySQL (ICU) and MariaDB (PCRE) treat as a literal.
	 *
	 * @param string $value Literal text.
	 * @return string Regex-safe pattern fragment.
	 */
	private static function regex_literal( string $value ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_ ]/', '\\\\$0', $value );
	}

	/**
	 * Describe source-rejected filters for operator-facing output.
	 *
	 * @param array $assoc_args CLI associative args.
	 * @return string Human-readable filter description.
	 */
	private function describe_source_rejected_filters( array $assoc_args ): string {
		$job_status = isset( $assoc_args['job-status'] ) ? trim( (string) $assoc_args['job-status'] ) : '';
		$parts      = array(
			'' !== $job_status ? 'job-status=' . $job_status : 'evidence=source-rejection',
		);

		foreach ( array( 'reason', 'pipeline', 'flow', 'source-type', 'after', 'before' ) as $key ) {
			if ( isset( $assoc_args[ $key ] ) && '' !== (string) $assoc_args[ $key ] ) {
				$parts[] = $key . '=' . (string) $assoc_args[ $key ];
			}
		}

		return implode( ', ', $parts );
	}

	/**
	 * Check if a specific item has been processed.
	 *
	 * ## OPTIONS
	 *
	 * --flow-step=<flow_step_id>
	 * : Flow step ID in format "{pipeline_step_id}_{flow_id}".
	 *
	 * --source=<source_type>
	 * : Source type (e.g., "rss", "reddit", "WordPress").
	 *
	 * --item=<item_identifier>
	 * : Item identifier (GUID, URL, or post ID).
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine processed-items check --flow-step=3_12 --source=rss --item="https://example.com/post-1"
	 *
	 * @subcommand check
	 */
	public function check( array $args, array $assoc_args ): void {
		$flow_step_id    = $assoc_args['flow-step'] ?? '';
		$source_type     = $assoc_args['source'] ?? '';
		$item_identifier = $assoc_args['item'] ?? '';

		if ( empty( $flow_step_id ) ) {
			WP_CLI::error( 'Flow step ID is required (--flow-step=<id>).' );
			return;
		}

		if ( empty( $source_type ) ) {
			WP_CLI::error( 'Source type is required (--source=<type>).' );
			return;
		}

		if ( empty( $item_identifier ) ) {
			WP_CLI::error( 'Item identifier is required (--item=<identifier>).' );
			return;
		}

		$ability = new ProcessedItemsAbilities();
		$result  = $ability->executeCheckProcessedItem(
			array(
				'flow_step_id'    => $flow_step_id,
				'source_type'     => $source_type,
				'item_identifier' => $item_identifier,
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['error'] ?? 'Failed to check processed item.' );
			return;
		}

		if ( $result['is_processed'] ) {
			WP_CLI::log( 'Status: PROCESSED' );
			WP_CLI::log( sprintf( 'Item "%s" has already been processed for flow step %s.', $item_identifier, $flow_step_id ) );
		} else {
			WP_CLI::log( 'Status: NOT PROCESSED' );
			WP_CLI::log( sprintf( 'Item "%s" has not been processed for flow step %s.', $item_identifier, $flow_step_id ) );
		}
	}

	/**
	 * Check if a flow step has any processing history.
	 *
	 * ## OPTIONS
	 *
	 * --flow-step=<flow_step_id>
	 * : Flow step ID in format "{pipeline_step_id}_{flow_id}".
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine processed-items history --flow-step=3_12
	 *
	 * @subcommand history
	 */
	public function history( array $args, array $assoc_args ): void {
		$flow_step_id = $assoc_args['flow-step'] ?? '';

		if ( empty( $flow_step_id ) ) {
			WP_CLI::error( 'Flow step ID is required (--flow-step=<id>).' );
			return;
		}

		$ability = new ProcessedItemsAbilities();
		$result  = $ability->executeHasProcessedHistory(
			array(
				'flow_step_id' => $flow_step_id,
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['error'] ?? 'Failed to check processing history.' );
			return;
		}

		if ( $result['has_history'] ) {
			WP_CLI::success( sprintf( 'Flow step %s has processing history.', $flow_step_id ) );
		} else {
			WP_CLI::log( sprintf( 'Flow step %s has no processing history (first run or cleared).', $flow_step_id ) );
		}
	}

	/**
	 * Get the last-processed timestamp for a specific item.
	 *
	 * ## OPTIONS
	 *
	 * --flow-step-id=<flow_step_id>
	 * : Flow step ID in format "{pipeline_step_id}_{flow_id}".
	 *
	 * --source-type=<source_type>
	 * : Source type (e.g., "rss", "wiki_post", "venue").
	 *
	 * --item-identifier=<item_identifier>
	 * : Unique identifier for the item.
	 *
	 * [--format=<format>]
	 * : Output format. Default: table.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine processed-items get-processed-at --flow-step-id=3_12 --source-type=rss --item-identifier=https://example.com/post-1
	 *     wp datamachine processed-items get-processed-at --flow-step-id=3_12 --source-type=wiki_post --item-identifier=42 --format=json
	 *
	 * @subcommand get-processed-at
	 */
	public function get_processed_at( array $args, array $assoc_args ): void {
		$flow_step_id    = $assoc_args['flow-step-id'] ?? '';
		$source_type     = $assoc_args['source-type'] ?? '';
		$item_identifier = $assoc_args['item-identifier'] ?? '';
		$format          = $assoc_args['format'] ?? 'table';

		if ( '' === $flow_step_id || '' === $source_type || '' === $item_identifier ) {
			WP_CLI::error( '--flow-step-id, --source-type, and --item-identifier are all required.' );
			return;
		}

		$ability = new ProcessedItemsAbilities();
		$result  = $ability->executeGetProcessedAt(
			array(
				'flow_step_id'    => $flow_step_id,
				'source_type'     => $source_type,
				'item_identifier' => $item_identifier,
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['error'] ?? 'Failed to get processed-at timestamp.' );
			return;
		}

		$processed_at = $result['processed_at'];

		$rows = array(
			array(
				'flow_step_id'      => $flow_step_id,
				'source_type'       => $source_type,
				'item_identifier'   => $item_identifier,
				'processed_at_unix' => null === $processed_at ? '—' : (string) $processed_at,
				'processed_at_iso'  => null === $processed_at ? '—' : gmdate( 'Y-m-d\\TH:i:s\\Z', (int) $processed_at ),
			),
		);

		WP_CLI\Utils\format_items( $format, $rows, array_keys( $rows[0] ) );
	}

	/**
	 * Find candidate items that are stale (processed longer ago than the window).
	 *
	 * ## OPTIONS
	 *
	 * --flow-step-id=<flow_step_id>
	 * : Flow step ID in format "{pipeline_step_id}_{flow_id}".
	 *
	 * --source-type=<source_type>
	 * : Source type identifier.
	 *
	 * --candidate-ids=<csv>
	 * : Comma-separated list of candidate item identifiers to check.
	 *
	 * --max-age-days=<days>
	 * : Staleness threshold in days (integer >= 1).
	 *
	 * [--limit=<limit>]
	 * : Maximum number of identifiers returned. Default 100.
	 *
	 * [--format=<format>]
	 * : Output format. Default: table.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine processed-items find-stale --flow-step-id=3_12 --source-type=wiki_post \
	 *         --candidate-ids=1,2,3,4 --max-age-days=7
	 *
	 * @subcommand find-stale
	 */
	public function find_stale( array $args, array $assoc_args ): void {
		$flow_step_id = $assoc_args['flow-step-id'] ?? '';
		$source_type  = $assoc_args['source-type'] ?? '';
		$ids_csv      = $assoc_args['candidate-ids'] ?? '';
		$max_age_days = $assoc_args['max-age-days'] ?? null;
		$limit        = (int) ( $assoc_args['limit'] ?? 100 );
		$format       = $assoc_args['format'] ?? 'table';

		if ( '' === $flow_step_id || '' === $source_type || '' === $ids_csv ) {
			WP_CLI::error( '--flow-step-id, --source-type, and --candidate-ids are all required.' );
			return;
		}

		if ( null === $max_age_days || ! is_numeric( $max_age_days ) || (int) $max_age_days < 1 ) {
			WP_CLI::error( '--max-age-days is required and must be an integer >= 1.' );
			return;
		}

		$candidates = array_values(
			array_filter(
				array_map( 'trim', explode( ',', (string) $ids_csv ) ),
				static function ( $v ) {
					return '' !== $v;
				}
			)
		);

		if ( empty( $candidates ) ) {
			WP_CLI::error( '--candidate-ids cannot be empty.' );
			return;
		}

		$ability = new ProcessedItemsAbilities();
		$result  = $ability->executeFindStale(
			array(
				'flow_step_id'          => $flow_step_id,
				'source_type'           => $source_type,
				'candidate_identifiers' => $candidates,
				'max_age_days'          => (int) $max_age_days,
				'limit'                 => $limit,
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['error'] ?? 'Failed to find stale items.' );
			return;
		}

		$stale = $result['stale_ids'];

		WP_CLI::log( sprintf( 'Stale: %d of %d candidate(s) older than %d day(s).', count( $stale ), count( $candidates ), (int) $max_age_days ) );

		if ( empty( $stale ) ) {
			return;
		}

		$rows = array();
		foreach ( $stale as $id ) {
			$rows[] = array( 'item_identifier' => $id );
		}

		WP_CLI\Utils\format_items( $format, $rows, array_keys( $rows[0] ) );
	}

	/**
	 * Find candidate items that have never been processed.
	 *
	 * ## OPTIONS
	 *
	 * --flow-step-id=<flow_step_id>
	 * : Flow step ID in format "{pipeline_step_id}_{flow_id}".
	 *
	 * --source-type=<source_type>
	 * : Source type identifier.
	 *
	 * --candidate-ids=<csv>
	 * : Comma-separated list of candidate item identifiers to check.
	 *
	 * [--limit=<limit>]
	 * : Maximum number of identifiers returned. Default 100.
	 *
	 * [--format=<format>]
	 * : Output format. Default: table.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine processed-items find-never-processed --flow-step-id=3_12 --source-type=wiki_post \
	 *         --candidate-ids=1,2,3,4
	 *
	 * @subcommand find-never-processed
	 */
	public function find_never_processed( array $args, array $assoc_args ): void {
		$flow_step_id = $assoc_args['flow-step-id'] ?? '';
		$source_type  = $assoc_args['source-type'] ?? '';
		$ids_csv      = $assoc_args['candidate-ids'] ?? '';
		$limit        = (int) ( $assoc_args['limit'] ?? 100 );
		$format       = $assoc_args['format'] ?? 'table';

		if ( '' === $flow_step_id || '' === $source_type || '' === $ids_csv ) {
			WP_CLI::error( '--flow-step-id, --source-type, and --candidate-ids are all required.' );
			return;
		}

		$candidates = array_values(
			array_filter(
				array_map( 'trim', explode( ',', (string) $ids_csv ) ),
				static function ( $v ) {
					return '' !== $v;
				}
			)
		);

		if ( empty( $candidates ) ) {
			WP_CLI::error( '--candidate-ids cannot be empty.' );
			return;
		}

		$ability = new ProcessedItemsAbilities();
		$result  = $ability->executeFindNeverProcessed(
			array(
				'flow_step_id'          => $flow_step_id,
				'source_type'           => $source_type,
				'candidate_identifiers' => $candidates,
				'limit'                 => $limit,
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['error'] ?? 'Failed to find never-processed items.' );
			return;
		}

		$never = $result['never_processed'];

		WP_CLI::log( sprintf( 'Never-processed: %d of %d candidate(s).', count( $never ), count( $candidates ) ) );

		if ( empty( $never ) ) {
			return;
		}

		$rows = array();
		foreach ( $never as $id ) {
			$rows[] = array( 'item_identifier' => $id );
		}

		WP_CLI\Utils\format_items( $format, $rows, array_keys( $rows[0] ) );
	}
}
