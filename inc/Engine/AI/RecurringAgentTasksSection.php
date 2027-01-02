<?php
/**
 * Render the recurring agent-dispatch inventory for AGENTS.md.
 *
 * @package DataMachine\Engine\AI
 */

namespace DataMachine\Engine\AI;

use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Engine\Scheduling\FlowRoutines;

defined( 'ABSPATH' ) || exit;

final class RecurringAgentTasksSection {

	private const LIMIT = 10;

	/** Whether WordPress can query the current site's tables. Does not query the database. */
	public static function database_ready(): bool {
		global $wpdb;
		return $wpdb instanceof \wpdb && ! empty( $wpdb->ready ) && ! empty( $wpdb->prefix );
	}

	/** Read live definitions only when the section is composed. */
	public static function render(): string {
		if ( ! self::database_ready() ) {
			return '';
		}

		$repository = new Flows();
		if ( ! Flows::database_table_exists( $repository->get_table_name() ) ) {
			return '';
		}

		return self::format(
			array_values( array_column( array_merge( $repository->get_flows_with_step_type( 'system_task' ), $repository->get_flows_with_step_type( 'message' ) ), null, 'flow_id' ) ),
			'datamachine_agents_md_wp_cli_cmd',
			array( FlowRoutines::class, 'next_runs' ),
			apply_filters( 'datamachine_scheduler_intervals', array() )
		);
	}

	/**
	 * Format decoded flow definitions. Look up next runs only for visible rows.
	 *
	 * @param array    $flows Decoded flows.
	 * @param callable $cli_command Site-specific WP-CLI prefix resolver.
	 * @param callable $next_runs Resolves next runs by flow ID in UTC.
	 * @param array    $intervals Scheduler interval definitions.
	 */
	public static function format( array $flows, callable $cli_command, callable $next_runs, array $intervals = array() ): string {
		$visible = array();
		$total   = 0;
		foreach ( $flows as $flow ) {
			$schedule = $flow['scheduling_config'] ?? array();
			$interval = $schedule['interval'] ?? '';
			if ( ! is_array( $schedule ) || ! is_string( $interval ) || in_array( $interval, array( '', 'manual', 'one_time' ), true ) || ! Flows::is_flow_enabled( $schedule ) ) {
				continue;
			}

			foreach ( $flow['flow_config'] as $step ) {
				$settings = $step['flow_step_settings'] ?? array();
				$type     = $step['step_type'] ?? '';
				if ( 'message' !== $type && ( 'system_task' !== $type || 'agent_call' !== ( $settings['task_type'] ?? '' ) ) ) {
					continue;
				}

				++$total;
				if ( $total <= self::LIMIT ) {
					$id             = (int) $flow['flow_id'];
					$label          = self::schedule_label( $interval, $schedule, $intervals );
					$visible[ $id ] = array( $flow['flow_name'], $label, 'message' === $type ? self::message_details( $settings ) : self::agent_call_details( is_array( $settings['params'] ?? null ) ? $settings['params'] : array() ) );
				}
				break;
			}
		}

		if ( ! $visible ) {
			return '';
		}

		$wp    = $cli_command();
		$runs  = $next_runs( array_keys( $visible ) );
		$lines = array( '## Recurring agent tasks', '' );
		foreach ( $visible as $id => $details ) {
			list( $name, $schedule, $params ) = $details;

			$message = self::first_line( $params['message'] ?? '' );
			$summary = mb_strlen( $message ) > 120 ? mb_substr( $message, 0, 119 ) . '…' : $message;
			$lines[] = sprintf(
				'- #%d %s — %s (next: %s) — %s / %s%s',
				$id,
				self::first_line( $name ),
				self::first_line( $schedule ),
				isset( $runs[ $id ] ) ? $runs[ $id ] . ' UTC' : 'not scheduled',
				self::first_line( $params['destination_type'] ?? '' ),
				self::first_line( $params['recipient'] ?? '' ),
				'' === $summary ? '' : ' — ' . $summary
			);
		}

		if ( $total > self::LIMIT ) {
			$lines[] = sprintf( '+%d more: `%s datamachine flows list`', $total - self::LIMIT, $wp );
		}

		$lines[] = '';
		$lines[] = "Read the live prompt with `{$wp} datamachine flows get <id>` before describing or changing a recurring process. Change a recurring process by updating its existing flow with `{$wp} datamachine flows update <id> --handler-config`. Keep one flow per recurring process.";
		return implode( "\n", $lines );
	}

	/** Use registered interval labels and keep the live next run separate from cron syntax. */
	private static function schedule_label( string $interval, array $schedule, array $intervals ): string {
		if ( 'cron' === $interval || FlowRoutines::looks_like_cron_expression( $interval ) ) {
			$expression  = 'cron' === $interval ? self::first_line( $schedule['cron_expression'] ?? '' ) : $interval;
			$description = FlowRoutines::describe_cron_expression( $expression, self::first_line( $schedule['timezone'] ?? '' ) );
			return $description === $expression || str_starts_with( $description, 'Next:' ) ? 'Cron: ' . $expression : $description;
		}

		return $intervals[ $interval ]['label'] ?? ucfirst( str_replace( '_', ' ', $interval ) );
	}

	/** Where a message step sends its message. */
	private static function message_details( array $settings ): array {
		$connector = $settings['connector'] ?? '';
		$agent     = $settings['agent'] ?? '';
		return array(
			'destination_type' => '' === $connector ? 'agent' : $connector,
			'recipient'        => '' === $connector ? ( '' === $agent ? '(flow owner)' : $agent ) : ( $settings['recipient'] ?? '' ),
			'message'          => $settings['message'] ?? '',
		);
	}

	/** Where an agent call goes. */
	private static function agent_call_details( array $params ): array {
		// Agent-call targets can be secret-bearing URLs. Show only their host.
		$target = $params['target']['id'] ?? '';
		$target = self::first_line( is_array( $target ) ? reset( $target ) : $target );
		$host   = wp_parse_url( $target, PHP_URL_HOST );
		return array(
			'destination_type' => $params['target']['type'] ?? '',
			'recipient'        => is_string( $host ) && '' !== $host ? $host : '(see flow)',
			'message'          => $params['input']['task'] ?? '',
		);
	}

	/** Keep flow values on one Markdown line. */
	private static function first_line( mixed $value ): string {
		return is_string( $value ) ? trim( explode( "\n", str_replace( "\r", "\n", $value ), 2 )[0] ) : '';
	}
}
