<?php
/**
 * Action Scheduler Queue Tuning
 *
 * Supplies Data Machine's per-blog queue tuning to Agents API's Action
 * Scheduler runner policy. Agents API owns every queue-runner/reaper filter,
 * the async dispatch outside wp-admin, the transient claim-deadlock retry and
 * the early recovery of claims whose process has died; Data Machine only
 * provides the base values and opts into those features.
 *
 * Settings (PluginSettings `queue_tuning`):
 * - concurrent_batches: Number of batches that can run simultaneously (default: 3)
 * - batch_size: Number of actions claimed per batch (default: 25)
 * - time_limit: Maximum seconds per batch execution (default: 60)
 *
 * @package DataMachine\Core\ActionScheduler
 * @since 0.21.0
 */

namespace DataMachine\Core\ActionScheduler;

use AgentsAPI\AI\Workflows\WP_Agent_Action_Scheduler_Runner_Features;
use DataMachine\Core\PluginSettings;

defined( 'ABSPATH' ) || exit;

add_filter( 'agents_api_action_scheduler_runner_policy', __NAMESPACE__ . '\\datamachine_queue_runner_policy', 10, 2 );
add_action( 'action_scheduler_init', __NAMESPACE__ . '\\datamachine_guard_incomplete_queue_schema' );

/**
 * Base Action Scheduler runner policy for the current blog.
 *
 * @param array $policy  Policy defaults from Agents API.
 * @param int   $blog_id Current blog id.
 * @return array Policy with Data Machine's tuning and runner features.
 */
function datamachine_queue_runner_policy( array $policy, int $blog_id ): array {
	$defaults     = PluginSettings::getDefaultQueueTuning();
	$tuning       = PluginSettings::get( 'queue_tuning', array() );
	$tuning       = is_array( $tuning ) ? $tuning : array();
	$tables_ready = datamachine_queue_schema_ready( $blog_id );

	foreach ( array( 'concurrent_batches', 'batch_size', 'time_limit' ) as $key ) {
		$policy[ $key ] = isset( $tuning[ $key ] ) ? absint( $tuning[ $key ] ) : $defaults[ $key ];
	}

	$policy['async_dispatch_outside_admin']    = $tables_ready;
	$policy['retry_transient_claim_deadlocks'] = $tables_ready;
	$policy['recover_dead_process_claims']     = $tables_ready;

	return $policy;
}

/**
 * Whether the current blog's Action Scheduler tables exist, cached per blog.
 *
 * @param int  $blog_id Blog id.
 * @param bool $refresh Re-check the schema instead of using the cached result.
 * @return bool
 */
function datamachine_queue_schema_ready( int $blog_id, bool $refresh = false ): bool {
	static $ready = array();

	if ( $refresh || ! isset( $ready[ $blog_id ] ) ) {
		$ready[ $blog_id ] = GroupRegistrar::tablesExist();
	}

	return $ready[ $blog_id ];
}

/**
 * Keep Action Scheduler off an incomplete custom-table schema.
 *
 * Runs before Agents API's priority-20 runner-feature pass, which sees all
 * features disabled for this blog and therefore leaves the queue alone.
 */
function datamachine_guard_incomplete_queue_schema(): void {
	if ( datamachine_queue_schema_ready( get_current_blog_id(), true ) ) {
		return;
	}

	$runner = \ActionScheduler::runner();
	remove_action( 'action_scheduler_run_queue', array( $runner, 'run' ) );
	remove_action( 'action_scheduler_run_queue', array( WP_Agent_Action_Scheduler_Runner_Features::class, 'run_queue_with_retry' ) );
	$runner->unhook_dispatch_async_request();
}
