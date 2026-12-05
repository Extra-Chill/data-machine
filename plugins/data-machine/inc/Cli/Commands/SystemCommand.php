<?php
/**
 * WP-CLI System Command
 *
 * Wraps SystemAbilities for health checks and system task runs.
 *
 * @package DataMachine\Cli\Commands
 * @since 0.41.0
 */

namespace DataMachine\Cli\Commands;

use WP_CLI;
use DataMachine\Cli\AbilityRunner;
use DataMachine\Cli\BaseCommand;
use DataMachine\Core\ActionScheduler\ClaimIndexMigration;
use DataMachine\Core\ActionScheduler\ActionInsertReadiness;
use DataMachine\Core\Bootstrap\DependencyChecker;
use DataMachine\Core\FilesRepository\PrivateFilesHealth;
use DataMachine\Core\FilesRepository\StorageWritabilityPreflight;
use DataMachine\Engine\Tasks\TaskRegistry;
use DataMachine\Engine\AI\System\Tasks\SystemTask;

defined( 'ABSPATH' ) || exit;

/**
 * System health checks and diagnostics.
 *
 * @since 0.41.0
 */
class SystemCommand extends BaseCommand {

	/**
	 * Inspect read-only evidence relevant to Action Scheduler action inserts.
	 *
	 * This command does not insert a probe row and cannot prove that a future
	 * insert will succeed or establish the cause of an earlier engine failure.
	 *
	 * ## OPTIONS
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
	 *     wp datamachine system action-scheduler-insert-readiness
	 *     wp datamachine system action-scheduler-insert-readiness --format=json
	 *
	 * @subcommand action-scheduler-insert-readiness
	 */
	public function action_scheduler_insert_readiness( array $args, array $assoc_args ): void {
		unset( $args );
		$format = $assoc_args['format'] ?? 'table';
		$result = ( new ActionInsertReadiness() )->inspect();

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		} else {
			WP_CLI::log( sprintf( 'Table:           %s', $result['table'] ) );
			WP_CLI::log( sprintf( 'Status:          %s', $result['status'] ) );
			WP_CLI::log( 'Write test:      not performed' );
			if ( isset( $result['engine'] ) ) {
				WP_CLI::log( sprintf( 'Engine:          %s', $result['engine'] ) );
				WP_CLI::log( sprintf( 'Rows estimate:   %s', number_format_i18n( $result['rows_estimate'] ) ) );
				WP_CLI::log( sprintf( 'AUTO_INCREMENT:  %s', null === $result['auto_increment'] ? 'unknown' : number_format_i18n( $result['auto_increment'] ) ) );
				WP_CLI::log( sprintf( 'MAX(action_id):  %s', number_format_i18n( $result['max_action_id'] ) ) );
			}
			foreach ( $result['errors'] as $error ) {
				WP_CLI::warning( $error );
			}
			foreach ( $result['limitations'] as $limitation ) {
				WP_CLI::log( 'Limitation:      ' . $limitation );
			}
			if ( isset( $result['recommendation'] ) ) {
				WP_CLI::log( 'Recommendation:  ' . $result['recommendation'] );
			}
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( 'Action Scheduler insert readiness inspection failed.' );
			return;
		}

		WP_CLI::success( 'Read-only Action Scheduler insert evidence collected.' );
	}

	/**
	 * Verify that Data Machine private files cannot be fetched over HTTP.
	 *
	 * Writes a canary file to the active private root and requests it over
	 * loopback HTTP from every URL the root maps to. When the canary is served,
	 * the root is recorded as exposed, private files switch to the next safe
	 * directory or the database, and existing files are moved.
	 *
	 * ## OPTIONS
	 *
	 * [--no-fallback]
	 * : Report only; do not switch backends or move files when exposed.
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
	 *     wp datamachine system private-files
	 *     wp datamachine system private-files --no-fallback --format=json
	 *
	 * @subcommand private-files
	 */
	public function private_files( array $args, array $assoc_args ): void {
		unset( $args );
		$apply  = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'fallback', true );
		$result = PrivateFilesHealth::check( $apply );

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		} else {
			WP_CLI::log( sprintf( 'Backend:       %s', $result['backend'] ) );
			WP_CLI::log( sprintf( 'Status:        %s', $result['status'] ) );
			WP_CLI::log( sprintf( 'URLs checked:  %d', $result['checked_urls'] ) );
			WP_CLI::log( sprintf( 'URLs serving:  %d', $result['served_urls'] ) );
			WP_CLI::log( sprintf( 'Message:       %s', $result['message'] ) );
			if ( isset( $result['status_after'] ) ) {
				WP_CLI::log( sprintf( 'Now:           %s (%s)', $result['status_after'], $result['new_backend'] ?? '' ) );
				WP_CLI::log( sprintf( 'Now message:   %s', $result['message_after'] ?? '' ) );
			}
		}

		$effective = (string) ( $result['status_after'] ?? $result['status'] );
		if ( PrivateFilesHealth::STATUS_EXPOSED === $effective ) {
			WP_CLI::error( 'Private files are reachable over HTTP.' );
			return;
		}
		if ( PrivateFilesHealth::STATUS_UNVERIFIED === $effective ) {
			WP_CLI::warning( 'Could not verify that private files are not web-served.' );
			return;
		}

		WP_CLI::success( 'Private files are not reachable over HTTP.' );
	}

	/**
	 * Run system health checks.
	 *
	 * ## OPTIONS
	 *
	 * [--types=<types>]
	 * : Comma-separated check types to run. Use "all" for all default checks.
	 * ---
	 * default: all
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
	 * ## EXAMPLES
	 *
	 *     wp datamachine system health
	 *     wp datamachine system health --types=system
	 *     wp datamachine system health --format=json
	 *
	 * @subcommand health
	 */
	public function health( array $args, array $assoc_args ): void {
		$types_raw = $assoc_args['types'] ?? 'all';
		$format    = $assoc_args['format'] ?? 'table';
		$types     = array_map( 'trim', explode( ',', $types_raw ) );
		$result    = AbilityRunner::execute( 'datamachine/system-health-check', array( 'types' => $types ) );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		// Writability is a property of the process user, so probe it from this
		// CLI process: workers launched the same way would break claimed jobs.
		$storage = StorageWritabilityPreflight::check();
		if ( is_array( $result['results'] ?? null ) ) {
			$result['results']['job_storage'] = array(
				'label'  => 'Job Storage (CLI process)',
				'result' => array(
					'status'   => $storage['writable'] ? 'ok' : StorageWritabilityPreflight::REASON,
					'message'  => $storage['writable']
						? sprintf( 'Writable by process user %s: %s', $storage['user'], $storage['path'] )
						: $storage['message'],
					'path'     => $storage['path'],
					'user'     => $storage['user'],
					'writable' => $storage['writable'],
				),
			);
		}

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		// Table output.
		WP_CLI::log( $result['summary'] );
		WP_CLI::log( '' );

		foreach ( $result['results'] as $type_id => $data ) {
			WP_CLI::log( sprintf( '--- %s ---', $data['label'] ) );

			$check_result = $data['result'] ?? array();

			if ( isset( $check_result['version'] ) ) {
				WP_CLI::log( sprintf( '  Plugin version: %s', $check_result['version'] ) );
			}
			if ( isset( $check_result['php_version'] ) ) {
				WP_CLI::log( sprintf( '  PHP version:    %s', $check_result['php_version'] ) );
			}
			if ( isset( $check_result['wp_version'] ) ) {
				WP_CLI::log( sprintf( '  WP version:     %s', $check_result['wp_version'] ) );
			}
			if ( isset( $check_result['abilities'] ) ) {
				WP_CLI::log( sprintf( '  Abilities:      %d registered', count( $check_result['abilities'] ) ) );
			}
			if ( isset( $check_result['rest_status'] ) ) {
				$rest_ok = $check_result['rest_status']['namespace_registered'] ?? false;
				WP_CLI::log( sprintf( '  REST API:       %s', $rest_ok ? 'registered' : 'NOT registered' ) );
			}
			if ( isset( $check_result['status'] ) ) {
				WP_CLI::log( sprintf( '  Status:         %s', $check_result['status'] ) );
			}
			if ( isset( $check_result['message'] ) ) {
				WP_CLI::log( sprintf( '  Message:        %s', $check_result['message'] ) );
			}
			if ( ! empty( $check_result['warnings'] ) ) {
				foreach ( $check_result['warnings'] as $warning ) {
					WP_CLI::warning(
						sprintf(
							'%s: live %s bytes, reclaimable %s bytes (%s%%). Run %s',
							$warning['table'],
							number_format_i18n( (int) $warning['live_bytes'] ),
							number_format_i18n( (int) $warning['reclaimable_bytes'] ),
							number_format_i18n( 100 * (float) $warning['reclaim_ratio'], 1 ),
							$warning['command']
						)
					);
				}
			}
			if ( isset( $check_result[ DependencyChecker::CHECK_ACTION_SCHEDULER ] ) && is_array( $check_result[ DependencyChecker::CHECK_ACTION_SCHEDULER ] ) ) {
				$action_scheduler = $check_result[ DependencyChecker::CHECK_ACTION_SCHEDULER ];
				WP_CLI::log( sprintf( '  Pending:        %d', (int) ( $action_scheduler['pending_count'] ?? 0 ) ) );
				WP_CLI::log( sprintf( '  Due now:        %d', (int) ( $action_scheduler['due_count'] ?? 0 ) ) );
				if ( ! empty( $action_scheduler['oldest_due_gmt'] ) ) {
					WP_CLI::log( sprintf( '  Oldest due:     %s GMT', $action_scheduler['oldest_due_gmt'] ) );
				}
				if ( ! empty( $action_scheduler['last_attempt_gmt'] ) ) {
					WP_CLI::log( sprintf( '  Last attempt:   %s GMT', $action_scheduler['last_attempt_gmt'] ) );
				}
			}
			if ( isset( $check_result['wp_cron'] ) && is_array( $check_result['wp_cron'] ) ) {
				$wp_cron = $check_result['wp_cron'];
				if ( ! empty( $wp_cron['action_scheduler_run_queue_next_gmt'] ) ) {
					WP_CLI::log( sprintf( '  WP-Cron AS run: %s GMT', $wp_cron['action_scheduler_run_queue_next_gmt'] ) );
				}
				if ( null !== ( $wp_cron['action_scheduler_run_queue_overdue_seconds'] ?? null ) ) {
					WP_CLI::log( sprintf( '  WP-Cron lag:    %d seconds', (int) $wp_cron['action_scheduler_run_queue_overdue_seconds'] ) );
				}
			}
			if ( isset( $check_result['routines'] ) && is_array( $check_result['routines'] ) ) {
				$routines = $check_result['routines'];
				if ( ! empty( $routines['next_pending_gmt'] ) ) {
					WP_CLI::log( sprintf( '  Routines:       next %s GMT', $routines['next_pending_gmt'] ) );
				}
				if ( ! empty( $routines['last_attempt_gmt'] ) ) {
					WP_CLI::log( sprintf( '  Routines:       last attempted %s GMT', $routines['last_attempt_gmt'] ) );
				}
			}
			if ( isset( $check_result['flow_schedule_coverage'] ) && is_array( $check_result['flow_schedule_coverage'] ) ) {
				$coverage = $check_result['flow_schedule_coverage'];
				WP_CLI::log(
					sprintf(
						'  Flow schedules: %d covered, %d missing, %d orphaned removed',
						(int) ( $coverage['covered'] ?? 0 ),
						(int) ( $coverage['missing'] ?? 0 ),
						(int) ( $coverage['removed'] ?? 0 )
					)
				);
			}
			if ( ! empty( $check_result['rejected_schedules'] ) && is_array( $check_result['rejected_schedules'] ) ) {
				WP_CLI::log( sprintf( '  Rejected schedules: %d (rejected every tick, never running)', count( $check_result['rejected_schedules'] ) ) );
				foreach ( $check_result['rejected_schedules'] as $rejected ) {
					WP_CLI::log(
						sprintf(
							'    - %s (task %s): %d consecutive rejections since %s GMT',
							$rejected['schedule_id'] ?? '?',
							$rejected['task_type'] ?? '?',
							(int) ( $rejected['consecutive_count'] ?? 0 ),
							$rejected['first_rejected_gmt'] ?? '?'
						)
					);
				}
			}
			if ( isset( $check_result['unowned_pipelines'] ) || isset( $check_result['unowned_flows'] ) ) {
				WP_CLI::log( sprintf( '  Unowned pipelines: %d', (int) ( $check_result['unowned_pipelines'] ?? 0 ) ) );
				WP_CLI::log( sprintf( '  Unowned flows:     %d', (int) ( $check_result['unowned_flows'] ?? 0 ) ) );
			}
			if ( ! empty( $check_result['worker_heartbeat'] ) && is_array( $check_result['worker_heartbeat'] ) ) {
				WP_CLI::warning( (string) ( $check_result['worker_heartbeat']['message'] ?? 'Data Machine worker heartbeat absent while due work is unclaimed.' ) );
			}
			if ( ! empty( $check_result['recommendation'] ) ) {
				WP_CLI::log( sprintf( '  Recommendation: %s', $check_result['recommendation'] ) );
			}

			WP_CLI::log( '' );
		}

		WP_CLI::log( sprintf( 'Available check types: %s', implode( ', ', $result['available'] ) ) );
	}

	/**
	 * Inspect or explicitly build the Action Scheduler claim-order index.
	 *
	 * This command is inspection-only unless --apply is supplied. The migration
	 * fails closed unless online DDL and conservative database disk headroom are
	 * established for the current site's Action Scheduler table.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Apply the generated online DDL after all preflight checks pass.
	 *
	 * [--available-disk-bytes=<bytes>]
	 * : Operator-established free bytes on the database data/tmp filesystems.
	 * Required when DB_HOST is remote and local disk headroom cannot be measured.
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
	 *     wp datamachine system action-scheduler-claim-index
	 *     wp datamachine system action-scheduler-claim-index --apply
	 *     wp datamachine system action-scheduler-claim-index --available-disk-bytes=21474836480 --apply
	 *
	 * @subcommand action-scheduler-claim-index
	 */
	public function action_scheduler_claim_index( array $args, array $assoc_args ): void {
		$format = $assoc_args['format'] ?? 'table';
		$apply  = isset( $assoc_args['apply'] );
		$disk   = null;

		if ( isset( $assoc_args['available-disk-bytes'] ) ) {
			$raw_disk = (string) $assoc_args['available-disk-bytes'];
			if ( ! ctype_digit( $raw_disk ) || (int) $raw_disk < 1 ) {
				WP_CLI::error( '--available-disk-bytes must be a positive integer.' );
				return;
			}
			$disk = (int) $raw_disk;
		}

		$migration = new ClaimIndexMigration();
		try {
			$result = $apply ? $migration->apply( $disk ) : $migration->inspect( $disk );
		} catch ( \RuntimeException $error ) {
			WP_CLI::error( $error->getMessage() );
			return;
		}

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		} else {
			WP_CLI::log( sprintf( 'Table:          %s', $result['table'] ) );
			WP_CLI::log( sprintf( 'Index:          %s', $result['matching_index'] ?? $result['index'] ) );
			WP_CLI::log( sprintf( 'Expected:       %s', implode( ', ', $result['expected_columns'] ) ) );
			WP_CLI::log( sprintf( 'Status:         %s', $result['status'] ?? 'unknown' ) );
			if ( isset( $result['runtime'] ) ) {
				WP_CLI::log( sprintf( 'Runtime:        %s %s / %s', $result['runtime']['vendor'], $result['runtime']['version'], $result['engine'] ) );
			}
			if ( isset( $result['rows_estimate'] ) ) {
				WP_CLI::log( sprintf( 'Rows estimate:  %s', number_format_i18n( $result['rows_estimate'] ) ) );
			}
			if ( isset( $result['claim_plan'] ) ) {
				$plan_key   = '' !== $result['claim_plan']['key'] ? $result['claim_plan']['key'] : 'no index';
				$plan_extra = '' !== $result['claim_plan']['extra'] ? $result['claim_plan']['extra'] : 'no Extra detail';
				WP_CLI::log( sprintf( 'Claim plan:     %s; %s rows; %s', $plan_key, number_format_i18n( $result['claim_plan']['rows'] ), $plan_extra ) );
			}
			if ( isset( $result['disk'] ) ) {
				$free = null === $result['disk']['free_bytes'] ? 'unknown' : size_format( $result['disk']['free_bytes'], 2 );
				WP_CLI::log( sprintf( 'Disk headroom:  %s available; %s required (%s)', $free, size_format( $result['disk']['required_bytes'], 2 ), $result['disk']['source'] ) );
			}
			if ( ! empty( $result['ddl'] ) && ! $result['ready'] ) {
				WP_CLI::log( 'DDL:            ' . $result['ddl'] );
			}
			foreach ( $result['blockers'] ?? array() as $blocker ) {
				WP_CLI::warning( $blocker );
			}
		}

		if ( ! $result['success'] || ( $apply && ! $result['ready'] ) ) {
			WP_CLI::error( 'Action Scheduler claim index migration is not ready to apply.' );
			return;
		}

		if ( $result['ready'] ) {
			WP_CLI::success( $result['applied'] ? 'Action Scheduler claim index created and verified.' : 'Action Scheduler claim index is ready.' );
			return;
		}

		WP_CLI::log( 'Dry run only. Re-run with --apply to execute the displayed online DDL.' );
	}

	/**
	 * Schedule a system task to run now.
	 *
	 * Enqueues a registered system task via the datamachine/run-task ability.
	 * Only tasks with supports_run: true can be scheduled manually; process the
	 * resulting job with `wp datamachine worker run` or `wp datamachine drain`.
	 *
	 * ## OPTIONS
	 *
	 * <task_type>
	 * : The task type to run (e.g. alt_text_generation, daily_memory_generation).
	 *
	 * [--param=<param>]
	 * : Structured task param as key=value. Repeatable.
	 *
	 * [--params=<json>]
	 * : JSON object of structured task params.
	 *
	 * [--agent=<agent>]
	 * : Agent ID or slug for agent-scoped tasks.
	 *
	 * [--dry-run]
	 * : Request preview mode for tasks that support it.
	 *
	 * [--apply]
	 * : Request apply mode for mutating tasks.
	 *
	 * [--wait]
	 * : After scheduling, synchronously drain only the created job. Does not drain
	 * unrelated overdue Data Machine work.
	 *
	 * [--step-budget=<number>]
	 * : Maximum due job actions to execute with --wait.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--time-budget-ms=<milliseconds>]
	 * : Maximum wall-clock milliseconds to drain with --wait.
	 * ---
	 * default: 300000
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
	 * ## EXAMPLES
	 *
	 *     wp datamachine system run daily_memory_generation --agent=example-agent
	 *     wp datamachine system run daily_memory_generation
	 *     wp datamachine system run daily_memory_generation --param=agent_slug=my-agent --wait
	 *     wp datamachine system run alt_text_generation --format=json
	 *     wp datamachine system run retention_logs --dry-run
	 *
	 * @subcommand run
	 */
	public function run( array $args, array $assoc_args ): void {
		$task_type = $args[0] ?? '';
		$format    = $assoc_args['format'] ?? 'table';

		if ( empty( $task_type ) ) {
			WP_CLI::error( 'Task type is required. Use: wp datamachine system run <task_type>' );
			return;
		}

		$params = self::parseRunTaskParams( $assoc_args );
		if ( isset( $params['error'] ) ) {
			WP_CLI::error( $params['error'] );
			return;
		}

		$result = AbilityRunner::execute( 'datamachine/run-task', array(
			'task_type'   => $task_type,
			'task_params' => $params,
		) );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( ! empty( $assoc_args['wait'] ) ) {
			$step_budget    = isset( $assoc_args['step-budget'] ) ? max( 1, (int) $assoc_args['step-budget'] ) : 50;
			$time_budget_ms = isset( $assoc_args['time-budget-ms'] ) ? max( 1, (int) $assoc_args['time-budget-ms'] ) : 300000;

			$result['drain'] = AbilityRunner::execute( 'datamachine/drain-job', array(
				'job_id'         => (int) ( $result['job_id'] ?? 0 ),
				'step_budget'    => $step_budget,
				'time_budget_ms' => $time_budget_ms,
			) );
		}

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		WP_CLI::success( $result['message'] );
		if ( isset( $result['drain'] ) ) {
			$drain = $result['drain'];
			if ( is_wp_error( $drain ) ) {
				WP_CLI::error( $drain->get_error_message() );
				return;
			}
			WP_CLI::success( sprintf( 'Job #%d drained to %s.', (int) $drain['job_id'], $drain['terminal_state'] ) );
		}
	}

	/**
	 * Parse `system run` structured task params.
	 *
	 * @param array $assoc_args WP-CLI associative args.
	 * @return array Parsed params, or array{error: string} on parse failure.
	 */
	private static function parseRunTaskParams( array $assoc_args ): array {
		$params = array();

		if ( isset( $assoc_args['params'] ) ) {
			$decoded = json_decode( (string) $assoc_args['params'], true );
			if ( ! is_array( $decoded ) || array_is_list( $decoded ) ) {
				return array( 'error' => '--params must be a JSON object.' );
			}
			$params = $decoded;
		}

		$param_args = self::collectRunTaskParamArgs( $assoc_args );
		if ( ! is_array( $param_args ) ) {
			return array( 'error' => '--param must be key=value.' );
		}

		foreach ( $param_args as $param_arg ) {
			if ( ! is_string( $param_arg ) || ! str_contains( $param_arg, '=' ) ) {
				return array( 'error' => '--param must be key=value.' );
			}
			list( $key, $value ) = explode( '=', $param_arg, 2 );
			if ( '' === trim( $key ) ) {
				return array( 'error' => '--param key cannot be empty.' );
			}
			$params[ trim( $key ) ] = self::coerceRunTaskParamValue( $value );
		}

		if ( array_key_exists( 'agent', $assoc_args ) ) {
			if ( '' === trim( (string) $assoc_args['agent'] ) ) {
				return array( 'error' => '--agent cannot be empty.' );
			}
			$params['agent'] = self::coerceRunTaskParamValue( (string) $assoc_args['agent'] );
		}

		if ( ! empty( $assoc_args['dry-run'] ) && ! empty( $assoc_args['apply'] ) ) {
			return array( 'error' => 'Use either --dry-run or --apply, not both.' );
		}
		if ( ! empty( $assoc_args['dry-run'] ) ) {
			$params['dry_run'] = true;
		}
		if ( ! empty( $assoc_args['apply'] ) ) {
			$params['dry_run'] = false;
			$params['apply']   = true;
		}

		return $params;
	}

	/**
	 * Collect repeatable `--param` values from WP-CLI args.
	 *
	 * WP-CLI keeps only the last value for repeated named args unless the
	 * command uses a generic `--<field>=<value>` synopsis. Preserve the public
	 * `--param=key=value` contract by reading the raw argv when repeats exist.
	 *
	 * @param array      $assoc_args WP-CLI associative args.
	 * @param array|null $argv Raw argv override for tests.
	 * @return array|string
	 */
	private static function collectRunTaskParamArgs( array $assoc_args, ?array $argv = null ): array|string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw WP-CLI parameters are unslashed here and parsed by the task schema below; text sanitization would corrupt JSON and URLs.
		$raw_argv   = isset( $_SERVER['argv'] ) ? wp_unslash( $_SERVER['argv'] ) : array();
		$argv       = $argv ?? array_map(
			static function ( $arg ): string {
				// Preserve raw CLI parameter payloads; values are parsed/coerced after
				// the `--param` boundary and may intentionally contain JSON/URLs.
				return (string) $arg;
			},
			$raw_argv
		);
		$raw_params = array();

		$argv_values = array_values( $argv );
		foreach ( $argv_values as $index => $arg ) {
			if ( ! is_string( $arg ) ) {
				continue;
			}
			if ( str_starts_with( $arg, '--param=' ) ) {
				$raw_params[] = substr( $arg, strlen( '--param=' ) );
				continue;
			}
			if ( '--param' === $arg && isset( $argv_values[ $index + 1 ] ) ) {
				$raw_params[] = (string) $argv_values[ $index + 1 ];
			}
		}

		if ( count( $raw_params ) > 1 || ( ! isset( $assoc_args['param'] ) && ! empty( $raw_params ) ) ) {
			return $raw_params;
		}

		$param_args = $assoc_args['param'] ?? array();
		if ( is_string( $param_args ) ) {
			$param_args = array( $param_args );
		}
		return $param_args;
	}

	/**
	 * Coerce scalar CLI param values to simple JSON-like types.
	 *
	 * @param string $value Raw CLI value.
	 * @return mixed
	 */
	private static function coerceRunTaskParamValue( string $value ): mixed {
		$trimmed = trim( $value );
		if ( 'true' === strtolower( $trimmed ) ) {
			return true;
		}
		if ( 'false' === strtolower( $trimmed ) ) {
			return false;
		}
		if ( 'null' === strtolower( $trimmed ) ) {
			return null;
		}
		if ( is_numeric( $trimmed ) ) {
			return str_contains( $trimmed, '.' ) ? (float) $trimmed : (int) $trimmed;
		}
		return $value;
	}

	/**
	 * List all editable system task prompts.
	 *
	 * Shows each task's editable prompts with their labels and override status.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine system prompts
	 *     wp datamachine system prompts --format=json
	 *
	 * @subcommand prompts
	 */
	public function prompts( array $args, array $assoc_args ): void {
		$format    = $assoc_args['format'] ?? 'table';
		$handlers  = TaskRegistry::getHandlers();
		$overrides = SystemTask::getAllPromptOverrides();

		$rows = array();

		foreach ( $handlers as $task_type => $handler_class ) {
			if ( ! class_exists( $handler_class ) ) {
				continue;
			}

			$task = new $handler_class();
			if ( ! $task instanceof SystemTask ) {
				continue;
			}
			$definitions = $task->getPromptDefinitions();

			if ( empty( $definitions ) ) {
				continue;
			}

			foreach ( $definitions as $prompt_key => $definition ) {
				$has_override = isset( $overrides[ $task_type ][ $prompt_key ] )
					&& '' !== $overrides[ $task_type ][ $prompt_key ];

				$rows[] = array(
					'task_type'    => $task_type,
					'prompt_key'   => $prompt_key,
					'label'        => $definition['label'],
					'has_override' => $has_override ? 'yes' : 'no',
					'variables'    => implode( ', ', array_keys( $definition['variables'] ) ),
				);
			}
		}

		if ( empty( $rows ) ) {
			WP_CLI::log( 'No editable prompts found.' );
			return;
		}

		$this->format_items( $rows, array( 'task_type', 'prompt_key', 'label', 'has_override', 'variables' ), $assoc_args );
	}

	/**
	 * Get the current (effective) prompt for a task.
	 *
	 * Shows the override if set, otherwise the default template.
	 *
	 * ## OPTIONS
	 *
	 * <task_type>
	 * : Task type identifier (e.g. alt_text_generation).
	 *
	 * <prompt_key>
	 * : Prompt key within the task (e.g. generate).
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
	 *     wp datamachine system prompt-get alt_text_generation generate
	 *     wp datamachine system prompt-get daily_memory_generation memory_cleanup --format=json
	 *
	 * @subcommand prompt-get
	 */
	public function prompt_get( array $args, array $assoc_args ): void {
		$task_type  = $args[0] ?? '';
		$prompt_key = $args[1] ?? '';
		$format     = $assoc_args['format'] ?? 'table';

		if ( empty( $task_type ) || empty( $prompt_key ) ) {
			WP_CLI::error( 'Both task_type and prompt_key are required.' );
			return;
		}

		$resolved = $this->resolve_task_prompt( $task_type, $prompt_key );

		if ( null === $resolved ) {
			return; // Error already logged.
		}

		list( $definition, $task ) = $resolved;

		$overrides    = SystemTask::getAllPromptOverrides();
		$has_override = isset( $overrides[ $task_type ][ $prompt_key ] )
			&& '' !== $overrides[ $task_type ][ $prompt_key ];
		$effective    = $has_override ? $overrides[ $task_type ][ $prompt_key ] : $definition['default'];

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( array(
				'task_type'    => $task_type,
				'prompt_key'   => $prompt_key,
				'label'        => $definition['label'],
				'description'  => $definition['description'],
				'has_override' => $has_override,
				'variables'    => $definition['variables'],
				'effective'    => $effective,
				'default'      => $definition['default'],
				'override'     => $has_override ? $overrides[ $task_type ][ $prompt_key ] : null,
			), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		WP_CLI::log( sprintf( 'Task:        %s', $task_type ) );
		WP_CLI::log( sprintf( 'Prompt:      %s', $prompt_key ) );
		WP_CLI::log( sprintf( 'Label:       %s', $definition['label'] ) );
		WP_CLI::log( sprintf( 'Description: %s', $definition['description'] ) );
		WP_CLI::log( sprintf( 'Override:    %s', $has_override ? 'yes' : 'no (using default)' ) );
		WP_CLI::log( sprintf( 'Variables:   %s', implode( ', ', array_map(
			function ( $k, $v ) {
				return '{{' . $k . '}} — ' . $v;
			},
			array_keys( $definition['variables'] ),
			array_values( $definition['variables'] )
		) ) ) );
		WP_CLI::log( '' );
		WP_CLI::log( '--- Effective Prompt ---' );
		WP_CLI::log( $effective );
	}

	/**
	 * Set a prompt override for a task.
	 *
	 * ## OPTIONS
	 *
	 * <task_type>
	 * : Task type identifier.
	 *
	 * <prompt_key>
	 * : Prompt key within the task.
	 *
	 * <prompt>
	 * : The override prompt text. Use {{variable}} placeholders.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine system prompt-set alt_text_generation generate "Write a brief alt text. Context: {{context}}"
	 *
	 * @subcommand prompt-set
	 */
	public function prompt_set( array $args, array $assoc_args ): void {
		$task_type  = $args[0] ?? '';
		$prompt_key = $args[1] ?? '';
		$prompt     = $args[2] ?? '';

		if ( empty( $task_type ) || empty( $prompt_key ) || empty( $prompt ) ) {
			WP_CLI::error( 'task_type, prompt_key, and prompt text are all required.' );
			return;
		}

		$resolved = $this->resolve_task_prompt( $task_type, $prompt_key );

		if ( null === $resolved ) {
			return;
		}

		$saved = SystemTask::setPromptOverride( $task_type, $prompt_key, $prompt );

		if ( $saved ) {
			WP_CLI::success( sprintf( 'Prompt override set for %s/%s.', $task_type, $prompt_key ) );
		} else {
			WP_CLI::error( 'Failed to save prompt override.' );
		}
	}

	/**
	 * Reset a prompt override to default.
	 *
	 * ## OPTIONS
	 *
	 * <task_type>
	 * : Task type identifier.
	 *
	 * <prompt_key>
	 * : Prompt key within the task.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine system prompt-reset alt_text_generation generate
	 *
	 * @subcommand prompt-reset
	 */
	public function prompt_reset( array $args, array $assoc_args ): void {
		$task_type  = $args[0] ?? '';
		$prompt_key = $args[1] ?? '';

		if ( empty( $task_type ) || empty( $prompt_key ) ) {
			WP_CLI::error( 'Both task_type and prompt_key are required.' );
			return;
		}

		$resolved = $this->resolve_task_prompt( $task_type, $prompt_key );

		if ( null === $resolved ) {
			return;
		}

		$reset = SystemTask::setPromptOverride( $task_type, $prompt_key, '' );

		if ( $reset ) {
			WP_CLI::success( sprintf( 'Prompt override removed for %s/%s (using default).', $task_type, $prompt_key ) );
		} else {
			WP_CLI::error( 'Failed to reset prompt override.' );
		}
	}

	/**
	 * Resolve and validate a task prompt definition.
	 *
	 * @param string $task_type  Task type identifier.
	 * @param string $prompt_key Prompt key.
	 * @return array|null [definition, task] or null on error.
	 */
	private function resolve_task_prompt( string $task_type, string $prompt_key ): ?array {
		$handlers = TaskRegistry::getHandlers();

		if ( ! isset( $handlers[ $task_type ] ) ) {
			WP_CLI::error( sprintf( 'Unknown task type: %s', $task_type ) );
			return null;
		}

		$handler_class = $handlers[ $task_type ];

		if ( ! class_exists( $handler_class ) ) {
			WP_CLI::error( sprintf( 'Task handler class not found: %s', $handler_class ) );
			return null;
		}

		$task = new $handler_class();
		if ( ! $task instanceof SystemTask ) {
			WP_CLI::error( sprintf( 'Task handler class is not a SystemTask: %s', $handler_class ) );
			return null;
		}
		$definitions = $task->getPromptDefinitions();

		if ( ! isset( $definitions[ $prompt_key ] ) ) {
			$available = ! empty( $definitions ) ? implode( ', ', array_keys( $definitions ) ) : 'none';
			WP_CLI::error( sprintf(
				'Unknown prompt key "%s" for task "%s". Available: %s',
				$prompt_key,
				$task_type,
				$available
			) );
			return null;
		}

		return array( $definitions[ $prompt_key ], $task );
	}
}
