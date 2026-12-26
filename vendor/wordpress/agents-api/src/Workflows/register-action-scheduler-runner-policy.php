<?php
/**
 * Single registration point for Agents API's Action Scheduler runner policy.
 *
 * This is the ONLY file in Agents API that adds callbacks to Action Scheduler's
 * queue-runner and reaper filters:
 *
 *   - `action_scheduler_queue_runner_concurrent_batches`
 *   - `action_scheduler_queue_runner_batch_size`
 *   - `action_scheduler_queue_runner_time_limit`
 *   - `action_scheduler_failure_period`
 *   - `action_scheduler_timeout_period`
 *
 * Every callback delegates to {@see WP_Agent_Action_Scheduler_Runner_Policy},
 * which composes the consumer's base policy
 * (`agents_api_action_scheduler_runner_policy`, resolved per call for the current
 * blog) with the workflow executor's in-flight workload adjustments. Consumers
 * should supply a base policy instead of hooking these filters directly, so the
 * two sides compose rather than overwrite each other.
 *
 * The opt-in runner features (async dispatch outside wp-admin, transient
 * claim-deadlock retry, dead-process claim recovery) are applied from `action_scheduler_init` via
 * {@see WP_Agent_Action_Scheduler_Runner_Features}, which also hooks
 * `action_scheduler_allow_async_request_runner` while async dispatch is enabled.
 *
 * Registered UNCONDITIONALLY (not gated on Action Scheduler being available):
 * these filters only fire from inside Action Scheduler's own queue runner and
 * QueueCleaner, so they are inert on a no-AS install, and registering at load
 * avoids a plugin-load-order race where AS loading after agents-api would leave
 * the filters unregistered. The policy class itself loads lazily on first call.
 *
 * @package AgentsAPI
 * @since   0.6.0
 */

namespace AgentsAPI\AI\Workflows;

defined( 'ABSPATH' ) || exit;

// Runner knobs at priority 100 so the composed value runs after most direct
// callers; reaper windows at priority 20. Both unchanged from the previous
// registrations in register-workflow-branch-executor.php.
add_filter(
	'action_scheduler_queue_runner_concurrent_batches',
	static function ( $batches ) {
		return WP_Agent_Action_Scheduler_Runner_Policy::concurrent_batches( $batches );
	},
	100
);
add_filter(
	'action_scheduler_queue_runner_batch_size',
	static function ( $batch_size ) {
		return WP_Agent_Action_Scheduler_Runner_Policy::batch_size( $batch_size );
	},
	100
);
add_filter(
	'action_scheduler_queue_runner_time_limit',
	static function ( $time_limit ) {
		return WP_Agent_Action_Scheduler_Runner_Policy::time_limit( $time_limit );
	},
	100
);
add_filter(
	'action_scheduler_failure_period',
	static function ( $period ) {
		return WP_Agent_Action_Scheduler_Runner_Policy::failure_period( $period );
	},
	20
);
add_filter(
	'action_scheduler_timeout_period',
	static function ( $period ) {
		return WP_Agent_Action_Scheduler_Runner_Policy::timeout_period( $period );
	},
	20
);

// Opt-in runner features (`async_dispatch_outside_admin`,
// `retry_transient_claim_deadlocks`, `recover_dead_process_claims` in the base
// policy). Re-evaluated for the current blog on every Action Scheduler init; all
// default off, in which case
// no Action Scheduler callback is touched. See
// WP_Agent_Action_Scheduler_Runner_Features.
add_action(
	'action_scheduler_init',
	static function (): void {
		WP_Agent_Action_Scheduler_Runner_Features::apply();
	},
	20
);
