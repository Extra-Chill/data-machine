<?php
/**
 * Run unified event quality audit.
 *
 * Thin CLI wrapper around the event-quality-audit ability.
 *
 * @package DataMachineEvents\Cli\Check
 */

namespace DataMachineEvents\Cli\Check;

use DataMachineEvents\Abilities\EventQualityAuditAbilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CheckQualityCommand {

	/**
	 * Run unified event quality audit.
	 *
	 * ## OPTIONS
	 *
	 * [--scope=<scope>]
	 * : Which events to scan.
	 * ---
	 * default: upcoming
	 * options:
	 *   - upcoming
	 *   - past
	 *   - all
	 * ---
	 *
	 * [--days-ahead=<days>]
	 * : Days to look ahead for upcoming scope.
	 * ---
	 * default: 90
	 * ---
	 *
	 * [--flow-id=<id>]
	 * : Optional flow ID filter.
	 *
	 * [--location-term-id=<id>]
	 * : Optional location term ID filter.
	 *
	 * [--issue=<issue>]
	 * : Optional issue filter.
	 * ---
	 * default: all
	 * options:
	 *   - all
	 *   - missing_start_date
	 *   - missing_start_time
	 *   - missing_venue
	 *   - duplicates
	 *   - corrupted_affiliate_redirect
	 *   - long_span_no_occurrences
	 *   - entity_title
	 * ---
	 *
	 * [--max-span-hours=<hours>]
	 * : Threshold for the long_span_no_occurrences rule: flag published
	 * upcoming occurrences with no occurrenceDates spanning more than this
	 * many hours.
	 * ---
	 * default: 48
	 * ---
	 *
	 * [--limit=<limit>]
	 * : Max rows to show per category.
	 * ---
	 * default: 25
	 * ---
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
	 * @param array $args Positional args.
	 * @param array $assoc_args Named args.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$abilities = new EventQualityAuditAbilities();
		$result    = $abilities->executeAudit(
			array(
				'scope'            => $assoc_args['scope'] ?? 'upcoming',
				'days_ahead'       => (int) ( $assoc_args['days-ahead'] ?? 90 ),
				'flow_id'          => (int) ( $assoc_args['flow-id'] ?? 0 ),
				'location_term_id' => (int) ( $assoc_args['location-term-id'] ?? 0 ),
				'issue'            => $assoc_args['issue'] ?? 'all',
				'limit'            => (int) ( $assoc_args['limit'] ?? 25 ),
				'max_span_hours'   => (int) ( $assoc_args['max-span-hours'] ?? 48 ),
			)
		);

		if ( $result instanceof \WP_Error ) {
			\WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( isset( $result['error'] ) ) {
			\WP_CLI::error( $result['error'] );
		}

		$format = $assoc_args['format'] ?? 'table';
		if ( 'json' === $format ) {
			\WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		\WP_CLI::log( sprintf( 'Scanned %d events (%s scope)', $result['total_scanned'] ?? 0, $result['scope'] ?? 'unknown' ) );
		\WP_CLI::log( $result['message'] ?? '' );
		\WP_CLI::log( '' );

		$rows = array(
			array(
				'Category' => 'Missing Start Date',
				'Count'    => $result['missing_start_date']['count'] ?? 0,
			),
			array(
				'Category' => 'Missing Start Time',
				'Count'    => $result['missing_start_time']['count'] ?? 0,
			),
			array(
				'Category' => 'Missing Venue',
				'Count'    => $result['missing_venue']['count'] ?? 0,
			),
			array(
				'Category' => 'Probable Duplicates',
				'Count'    => $result['probable_duplicates']['count'] ?? 0,
			),
			array(
				'Category' => 'Corrupted Affiliate Redirects',
				'Count'    => $result['corrupted_affiliate_redirect']['count'] ?? 0,
			),
			array(
				'Category' => 'Long Spans (No occurrenceDates)',
				'Count'    => $result['long_span_no_occurrences']['count'] ?? 0,
			),
			array(
				'Category' => 'Entity-Bearing Titles',
				'Count'    => $result['entity_title']['count'] ?? 0,
			),
		);

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'Category', 'Count' ) );
		\WP_CLI::log( '' );

		$this->print_lineup_check( $result['lineup_check'] ?? array() );

		if ( ! empty( $result['long_span_no_occurrences']['events'] ) ) {
			\WP_CLI::log( sprintf(
				'--- Long Spans — More Than %d Hours, No occurrenceDates (probable series-range leak, issue #199) ---',
				$result['long_span_no_occurrences']['max_span_hours'] ?? 48
			) );
			$span_rows = array();
			foreach ( $result['long_span_no_occurrences']['events'] as $event ) {
				$flow_id     = (int) ( $event['flow_id'] ?? 0 );
				$span_rows[] = array(
					'ID'    => $event['id'] ?? 0,
					'Title' => mb_substr( (string) ( $event['title'] ?? '' ), 0, 40 ),
					'Start' => (string) ( $event['start_datetime'] ?? '' ),
					'End'   => (string) ( $event['end_datetime'] ?? '' ),
					'Hours' => (int) ( $event['span_hours'] ?? 0 ),
					'Flow'  => $flow_id > 0 ? $flow_id : '—',
				);
			}
			\WP_CLI\Utils\format_items( 'table', $span_rows, array( 'ID', 'Title', 'Start', 'End', 'Hours', 'Flow' ) );
			\WP_CLI::log( '' );
		}

		if ( ! empty( $result['corrupted_affiliate_redirect']['events'] ) ) {
			\WP_CLI::log( '--- Corrupted Affiliate Redirects ---' );
			$redirect_rows = array();
			foreach ( $result['corrupted_affiliate_redirect']['events'] as $event ) {
				$redirect_rows[] = array(
					'ID'        => $event['id'] ?? 0,
					'Title'     => mb_substr( (string) ( $event['title'] ?? '' ), 0, 40 ),
					'Attribute' => $event['attribute'] ?? '',
					'Value'     => mb_substr( (string) ( $event['value'] ?? '' ), 0, 60 ),
				);
			}
			\WP_CLI\Utils\format_items( 'table', $redirect_rows, array( 'ID', 'Title', 'Attribute', 'Value' ) );
			\WP_CLI::log( '' );
		}

		if ( ! empty( $result['entity_title']['events'] ) ) {
			\WP_CLI::log( '--- Entity-Bearing Titles (stored HTML entities, issue #844) ---' );
			$entity_rows = array();
			foreach ( $result['entity_title']['events'] as $event ) {
				$flow_id       = (int) ( $event['flow_id'] ?? 0 );
				$entity_rows[] = array(
					'ID'    => $event['id'] ?? 0,
					'Title' => mb_substr( (string) ( $event['title'] ?? '' ), 0, 50 ),
					'Flow'  => $flow_id > 0 ? $flow_id : '—',
				);
			}
			\WP_CLI\Utils\format_items( 'table', $entity_rows, array( 'ID', 'Title', 'Flow' ) );
			\WP_CLI::log( '' );
			\WP_CLI::log( 'Fix with: wp data-machine-events repair-entity-titles' );
			\WP_CLI::log( '' );
		}

		if ( ! empty( $result['culprit_flows'] ) ) {
			\WP_CLI::log( '--- Top Culprit Flows ---' );
			$flow_rows = array();
			foreach ( $result['culprit_flows'] as $flow ) {
				$flow_rows[] = array(
					'Flow ID' => $flow['flow_id'] ?? 0,
					'Flow'    => $flow['flow_name'] ?? '',
					'Count'   => $flow['count'] ?? 0,
				);
			}
			\WP_CLI\Utils\format_items( 'table', $flow_rows, array( 'Flow ID', 'Flow', 'Count' ) );
		}
	}

	/**
	 * Print the totals of the daily lineup check.
	 *
	 * @param array $check EventLineupCheck::summary().
	 */
	private function print_lineup_check( array $check ): void {
		if ( empty( $check['last_run'] ) ) {
			\WP_CLI::log( 'Lineup check: no run yet.' );
			\WP_CLI::log( '' );
			return;
		}
		$run = $check['last_run'];

		\WP_CLI::log( sprintf( '--- Lineup Check (last run %s) ---', $run['finished_at'] ) );

		$display = array(
			$this->total( 'Events Checked', $run['checked'] ),
			$this->total( 'Events Flagged', $run['flagged'] ),
			$this->total( 'Artists Removed', $run['artists_removed'] ),
		);
		foreach ( array_keys( $run['terms_removed'] + $run['terms_flagged'] ) as $slug ) {
			$taxonomy  = get_taxonomy( $slug );
			$label     = $taxonomy ? $taxonomy->labels->singular_name : $slug;
			$display[] = $this->total( sprintf( '%s Terms Removed', $label ), $run['terms_removed'][ $slug ] ?? 0 );
			$display[] = $this->total( sprintf( 'Events With Unclear %s', $label ), $run['terms_flagged'][ $slug ] ?? 0 );
		}
		$maintenance = $run['performer_maintenance'] ?? array();
		if ( $maintenance ) {
			foreach ( \DataMachineEvents\Core\EventPerformerMaintenance::ACTIONS as $action => $label ) {
				$display[] = $this->total( $label, $maintenance['applied'][ $action ] ?? 0 );
				$display[] = $this->total( 'Dry Run: ' . $label, $maintenance['planned'][ $action ] ?? 0 );
			}
		}
		array_push(
			$display,
			$this->total( 'Failed Fixes', $run['failed'] ),
			$this->total( 'Flows With a Jump in Flags', count( $run['flow_jumps'] ) ),
			$this->total( 'Events Waiting for a Review', $check['reviews_pending'] ),
			$this->total( 'Last Reviews: Removed', $check['last_reviews']['remove'] ?? 0 ),
			$this->total( 'Last Reviews: Kept', $check['last_reviews']['keep'] ?? 0 ),
			$this->total( 'Last Reviews: Unsure', $check['last_reviews']['unsure'] ?? 0 ),
			$this->total( 'Last Reviews: Failed', $check['last_reviews']['failed'] ?? 0 )
		);
		\WP_CLI\Utils\format_items( 'table', $display, array( 'Total', 'Count' ) );
		if ( ! empty( $maintenance['listing'] ) ) {
			\WP_CLI::log( 'Performer maintenance dry run (up to 100 rows; full listing in the run log):' );
			\WP_CLI\Utils\format_items( 'table', array_map( static fn( array $row ): array => $row + array(
				'event_id'    => '',
				'target_id'   => '',
				'replacement' => $row['target_name'] ?? '',
				'evidence'    => isset( $row['peer_artist_id'], $row['evidence_events'] )
					? sprintf( 'With term %d on events %s', $row['peer_artist_id'], implode( ', ', $row['evidence_events'] ) )
					: '',
			), $maintenance['listing'] ), array( 'action', 'term_id', 'term_name', 'event_id', 'target_id', 'replacement', 'evidence' ) );
		}
		if ( ! $run['caught_up'] ) {
			\WP_CLI::log( 'The last run stopped at its limit. The next run continues from there.' );
		}
		\WP_CLI::log( '' );
	}

	/**
	 * One row of the lineup check table.
	 *
	 * @param string $label Label.
	 * @param int    $count Count.
	 * @return array{Total:string, Count:int}
	 */
	private function total( string $label, int $count ): array {
		return array(
			'Total' => $label,
			'Count' => $count,
		);
	}
}
