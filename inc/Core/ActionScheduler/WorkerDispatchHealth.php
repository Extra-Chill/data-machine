<?php
/**
 * Shared worker dispatch-health snapshot.
 *
 * Builds the same scheduler, queue-trigger, and worker-lease evidence that
 * `wp datamachine worker status` reports, and classifies it through
 * WorkerHealth. Lives outside the CLI layer so WP-Cron surfaces (the WAKE
 * briefing) and the system health ability read identical evidence.
 *
 * @package DataMachine\Core\ActionScheduler
 */

namespace DataMachine\Core\ActionScheduler;

use DataMachine\Cli\WorkerHealth;
use DataMachine\Cli\WorkerLock;

defined( 'ABSPATH' ) || exit;

class WorkerDispatchHealth {

	/**
	 * Staleness threshold for live heartbeats and scheduler dispatch evidence.
	 */
	public const STALE_THRESHOLD_SECONDS = 900;

	public const LAST_ONCE_COMPLETION_OPTION = 'datamachine_worker_last_once_completion';

	// Allow two ticks of the supervised two-minute timer between completions.
	private const ONCE_COMPLETION_THRESHOLD_SECONDS = 240;

	/**
	 * Health conditions meaning due work exists and no live worker claimed it.
	 */
	private const UNCLAIMED_CONDITIONS = array( 'due_work_unclaimed', 'scheduler_dispatcher_starved' );

	/**
	 * Record a completed global queue pass from `worker run --once`.
	 */
	public static function recordOnceCompletion(): void {
		update_option( self::LAST_ONCE_COMPLETION_OPTION, time(), false );
	}

	/**
	 * Collect dispatch evidence and its WorkerHealth classification.
	 *
	 * @param string $lane Normalized worker lane ('' for global scope).
	 * @return array{drain_status:array<string,mixed>,lock:array<string,mixed>,dispatch_evidence:array<string,mixed>,health:array<string,mixed>}
	 */
	public static function snapshot( string $lane = '' ): array {
		$drain_status         = ( new ScopedDrainService() )->status( array( 'lane' => $lane ) );
		$lock                 = WorkerLock::snapshot( null, 600, $lane );
		$now                  = time();
		$threshold            = self::STALE_THRESHOLD_SECONDS;
		$stale_due_sample     = is_string( $drain_status['stale_due_sample_gmt'] ?? null ) ? $drain_status['stale_due_sample_gmt'] : null;
		$stale_due_sample_at  = null === $stale_due_sample ? false : strtotime( $stale_due_sample . ' UTC' );
		$stale_due_sample_age = false === $stale_due_sample_at ? null : max( 0, $now - $stale_due_sample_at );
		$attempt_sample       = is_string( $drain_status['in_progress_attempt_sample_gmt'] ?? null ) ? $drain_status['in_progress_attempt_sample_gmt'] : null;
		$attempt_sample_at    = null === $attempt_sample ? false : strtotime( $attempt_sample . ' UTC' );
		$attempt_sample_age   = false === $attempt_sample_at ? null : max( 0, $now - $attempt_sample_at );
		$queue_trigger        = '' === $lane
			? self::queueTriggerEvidence( $now, $threshold )
			: array(
				'queue_trigger_state'           => 'not_applicable',
				'queue_trigger_next_gmt'        => null,
				'queue_trigger_overdue_seconds' => null,
			);
		$heartbeat_at         = (int) ( $lock['heartbeat_at'] ?? 0 );
		$heartbeat_age        = isset( $lock['heartbeat_age_seconds'] ) ? (int) $lock['heartbeat_age_seconds'] : null;
		$heartbeat_state      = 'absent';

		if ( 'held' === $lock['lock_status'] ) {
			$heartbeat_state = null !== $heartbeat_age && $heartbeat_age <= $threshold ? 'fresh' : 'stale';
		} elseif ( '' === $lane ) {
			$last_completion = (int) get_option( self::LAST_ONCE_COMPLETION_OPTION, 0 );
			$completion_age  = time() - $last_completion;
			if ( $last_completion > 0 && $completion_age >= 0 ) {
				$heartbeat_at    = $last_completion;
				$heartbeat_age   = $completion_age;
				$heartbeat_state = $completion_age <= self::ONCE_COMPLETION_THRESHOLD_SECONDS ? 'recent_run' : 'stale';
			}
		}

		$dispatch_evidence = array(
			'scope'                                  => '' === $lane ? 'global' : 'lane',
			'due_count'                              => (int) ( $drain_status['due_pending'] ?? 0 ),
			'stale_due_sample_gmt'                   => $stale_due_sample,
			'stale_due_sample_age_seconds'           => $stale_due_sample_age,
			'in_progress_count'                      => (int) ( $drain_status['in_progress_actions'] ?? 0 ),
			'in_progress_attempt_sample_gmt'         => $attempt_sample,
			'in_progress_attempt_sample_age_seconds' => $attempt_sample_age,
			'worker_heartbeat_state'                 => $heartbeat_state,
			'worker_heartbeat_at_gmt'                => $heartbeat_at > 0 ? gmdate( 'Y-m-d H:i:s', $heartbeat_at ) : null,
			'worker_heartbeat_age_seconds'           => $heartbeat_age,
			'in_progress_actions_capped'             => (bool) ( $drain_status['in_progress_actions_capped'] ?? false ),
			'concurrency_deferred_actions'           => (int) ( $drain_status['concurrency_deferred_actions'] ?? 0 ),
			'concurrency_deferred_actions_capped'    => (bool) ( $drain_status['concurrency_deferred_actions_capped'] ?? false ),
		) + $queue_trigger;

		return array(
			'drain_status'      => $drain_status,
			'lock'              => $lock,
			'dispatch_evidence' => $dispatch_evidence,
			'health'            => WorkerHealth::classify( $dispatch_evidence, $threshold ),
		);
	}

	/**
	 * Derive the absent/stale worker heartbeat signal from dispatch evidence.
	 *
	 * Pure: returns null for a fresh heartbeat, recent run, or no due work.
	 *
	 * @param array<string,mixed> $dispatch_evidence Evidence from snapshot().
	 * @param array<string,mixed> $health            WorkerHealth::classify() result.
	 * @return array<string,mixed>|null Signal details, or null when healthy.
	 */
	public static function heartbeatSignal( array $dispatch_evidence, array $health ): ?array {
		$condition       = (string) ( $health['condition'] ?? '' );
		$heartbeat_state = (string) ( $dispatch_evidence['worker_heartbeat_state'] ?? 'absent' );
		$due_count       = max( 0, (int) ( $dispatch_evidence['due_count'] ?? 0 ) );

		if ( ! in_array( $condition, self::UNCLAIMED_CONDITIONS, true )
			|| ! in_array( $heartbeat_state, array( 'absent', 'stale' ), true )
			|| $due_count <= 0
		) {
			return null;
		}

		$overdue = $dispatch_evidence['queue_trigger_overdue_seconds'] ?? null;
		if ( null === $overdue ) {
			$overdue = $dispatch_evidence['stale_due_sample_age_seconds'] ?? null;
		}
		$overdue = null === $overdue ? null : max( 0, (int) $overdue );

		$message = sprintf(
			'Data Machine worker heartbeat %s: %d due action(s) unclaimed',
			$heartbeat_state,
			$due_count
		);
		if ( null !== $overdue ) {
			$message .= sprintf( ', queue overdue %ds', $overdue );
		}

		return array(
			'condition'              => $condition,
			'worker_heartbeat_state' => $heartbeat_state,
			'due_count'              => $due_count,
			'overdue_seconds'        => $overdue,
			'recommendation'         => $health['recommendation'] ?? null,
			'message'                => $message,
		);
	}

	/**
	 * Read the live heartbeat signal for the current site.
	 *
	 * @return array<string,mixed>|null Signal details, or null when healthy.
	 */
	public static function currentHeartbeatSignal(): ?array {
		$snapshot = self::snapshot();

		return self::heartbeatSignal( $snapshot['dispatch_evidence'], $snapshot['health'] );
	}

	/**
	 * Build the system health check report from dispatch evidence.
	 *
	 * Pure: callers supply the snapshot so tests can drive any state.
	 *
	 * @param array<string,mixed> $snapshot snapshot() result.
	 * @return array<string,mixed> Health check result.
	 */
	public static function healthReport( array $snapshot ): array {
		$evidence = (array) ( $snapshot['dispatch_evidence'] ?? array() );
		$health   = (array) ( $snapshot['health'] ?? array() );
		$signal   = self::heartbeatSignal( $evidence, $health );
		$report   = array(
			'status'                 => null === $signal ? 'ok' : 'warning',
			'condition'              => (string) ( $health['condition'] ?? 'unknown' ),
			'worker_heartbeat_state' => (string) ( $evidence['worker_heartbeat_state'] ?? 'absent' ),
			'due_count'              => (int) ( $evidence['due_count'] ?? 0 ),
			'worker_heartbeat'       => $signal,
		);

		if ( null !== $signal ) {
			$report['message'] = $signal['message'];
			$command           = is_array( $signal['recommendation'] ) ? (string) ( $signal['recommendation']['command'] ?? '' ) : '';
			if ( '' !== $command ) {
				$report['recommendation'] = sprintf( 'Run `%s` or install the supervised datamachine-worker service.', $command );
			}
		}

		return $report;
	}

	/**
	 * System health check callback.
	 *
	 * @param array $options Per-check options (unused).
	 * @return array<string,mixed> Health check result.
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Shared health-check callback signature.
	public static function healthCheck( array $options = array() ): array {
		return self::healthReport( self::snapshot() );
	}

	/**
	 * Read the existing Action Scheduler WP-Cron queue trigger.
	 *
	 * @return array{queue_trigger_state:string,queue_trigger_next_gmt:?string,queue_trigger_overdue_seconds:?int}
	 */
	private static function queueTriggerEvidence( int $now, int $stale_threshold_seconds ): array {
		$next    = wp_next_scheduled( 'action_scheduler_run_queue', array( 'WP Cron' ) );
		$overdue = is_int( $next ) ? max( 0, $now - $next ) : null;

		if ( ! is_int( $next ) ) {
			$state = 'missing';
		} elseif ( $next > $now ) {
			$state = 'scheduled';
		} elseif ( $overdue > $stale_threshold_seconds ) {
			$state = 'overdue';
		} else {
			$state = 'due';
		}

		return array(
			'queue_trigger_state'           => $state,
			'queue_trigger_next_gmt'        => is_int( $next ) ? gmdate( 'Y-m-d H:i:s', $next ) : null,
			'queue_trigger_overdue_seconds' => $overdue,
		);
	}
}
