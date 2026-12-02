<?php
/**
 * Behavioral smoke for Data Machine drains delegating claims to the Agents API
 * scoped drain (#2252, #4165).
 *
 * Run with: php tests/drain-claim-ownership-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace AgentsAPI\AI\Workflows {
	/** Records the options Data Machine hands to the Agents API drain. */
	final class WP_Agent_Workflow_Scoped_Drain {
		/** @var array<int,array<string,mixed>> */
		public static array $calls = array();
		/** @var array<int,array<string,mixed>> */
		public static array $results = array();

		public function drain( array $options = array() ): array {
			self::$calls[] = $options;
			return array_shift( self::$results ) ?? array(
				'batches'           => 1,
				'actions_processed' => 0,
				'warnings'          => 0,
				'stop_reason'       => 'empty',
				'terminal_state'    => '',
			);
		}
	}
}

namespace DataMachine\Core\ActionScheduler {
	final class GroupRegistrar {
		public static int $ensured = 0;
		public static function ensureDataMachineGroup(): void {
			++self::$ensured;
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );

	$GLOBALS['dm_filters'] = array();
	function add_filter( string $hook, callable $callback ): void {
		$GLOBALS['dm_filters'][ $hook ] = $callback;
	}
	function remove_filter( string $hook ): void {
		unset( $GLOBALS['dm_filters'][ $hook ] );
	}
	function apply_filters( string $hook, $value ) {
		return isset( $GLOBALS['dm_filters'][ $hook ] ) ? $GLOBALS['dm_filters'][ $hook ]( $value ) : $value;
	}
	function absint( $value ): int {
		return abs( (int) $value );
	}
	function wp_json_encode( $value ): string {
		return (string) json_encode( $value );
	}

	class ActionScheduler_Action {
		public function __construct( private string $hook, private array $args ) {}
		public function get_hook(): string {
			return $this->hook;
		}
		public function get_args(): array {
			return $this->args;
		}
	}

	/** Minimal wpdb: status counts move from pending to complete between snapshots. */
	class wpdb {
		public string $prefix = 'wp_';
		public int $snapshots = 0;
		public function prepare( string $query, ...$args ): string {
			return $query;
		}
		public function get_var( string $query ): int {
			return 0;
		}
		public function get_col( string $query ): array {
			return array( 'datamachine_execute_step' );
		}
		public function get_results( string $query, $output = null ): array {
			if ( ARRAY_A === $output ) {
				return array();
			}
			++$this->snapshots;
			$complete = $this->snapshots > 1 ? 2 : 0;
			return array(
				(object) array( 'hook' => 'datamachine_execute_step', 'status' => 'complete', 'count' => $complete ),
				(object) array( 'hook' => 'datamachine_execute_step', 'status' => 'pending', 'count' => 2 - $complete ),
			);
		}
	}

	require_once __DIR__ . '/../inc/Core/ActionScheduler/ScopedDrainService.php';

	use AgentsAPI\AI\Workflows\WP_Agent_Workflow_Scoped_Drain;
	use DataMachine\Core\ActionScheduler\GroupRegistrar;
	use DataMachine\Core\ActionScheduler\ScopedDrainService;

	$assertions = 0;
	function assert_true( bool $condition, string $message ): void {
		global $assertions;
		++$assertions;
		if ( ! $condition ) {
			fwrite( STDERR, "FAIL: {$message}\n" );
			exit( 1 );
		}
	}

	$service = new ScopedDrainService();

	// Unscoped drain: group-wide hooks, look-ahead claims bounded to the batch size.
	$GLOBALS['wpdb']                        = new wpdb();
	WP_Agent_Workflow_Scoped_Drain::$results = array(
		array( 'batches' => 2, 'actions_processed' => 2, 'warnings' => 0, 'stop_reason' => 'limit', 'terminal_state' => '' ),
	);
	$stats = $service->drain( array( 'limit' => 2, 'batch_size' => 100000, 'time_limit' => 30, 'stop_before_timeout' => 5 ) );
	$call  = WP_Agent_Workflow_Scoped_Drain::$calls[0];
	assert_true( 1 === GroupRegistrar::$ensured, 'drain ensures the Data Machine group before claiming' );
	assert_true( 'data-machine' === $call['group'], 'drain claims only within the Data Machine group' );
	assert_true( false === $call['allow_group_fallback'], 'drain never falls back to hook-only claims across groups' );
	assert_true( array( 'datamachine_execute_step' ) === $call['hooks'], 'group-wide drain scopes the claim to due Data Machine hooks' );
	assert_true( 500 === $call['batch_size'] && 500 === $call['claim_size'], 'direct drain input is capped at 500 actions per claim' );
	assert_true( true === $call['look_ahead'] && null === $call['action_filter'], 'unscoped drain uses look-ahead claim sizing without a filter' );
	assert_true( 2 === $call['limit'] && 5000 === $call['stop_before_timeout_ms'], 'drain forwards its step budget and timeout margin' );
	assert_true( $call['time_limit_ms'] > 29000 && $call['time_limit_ms'] <= 30000, 'drain forwards its remaining wall-clock deadline' );
	assert_true( 'Data Machine drain' === $call['execution_context'], 'drain records the Data Machine execution context' );
	assert_true( ! isset( $GLOBALS['dm_filters']['agents_workflow_scoped_drain_memory_soft_limit_ratio'] ), 'drain removes its memory soft-limit bridge afterwards' );
	assert_true( 'limit' === $stats['stop_reason'] && 2 === $stats['batches'], 'drain reports the scoped drain stop reason and batches' );
	assert_true( 2 === $stats['step_executions'] && 2 === $stats['actions_processed'] && 0 === $stats['other_actions'], 'drain shapes processed counts from Data Machine status deltas' );
	assert_true( 'datamachine_execute_step' === $stats['hooks'] && '' === $stats['job_ids'] && '' === $stats['lane'], 'drain keeps its public result shape' );

	// Job + lane scoped drain: filter matches job/parent job and the lane.
	WP_Agent_Workflow_Scoped_Drain::$calls   = array();
	WP_Agent_Workflow_Scoped_Drain::$results = array(
		array( 'batches' => 1, 'actions_processed' => 0, 'warnings' => 0, 'stop_reason' => 'no_progress', 'terminal_state' => '' ),
	);
	$GLOBALS['wpdb'] = new wpdb();
	$warnings        = array();
	$stats           = $service->drain(
		array(
			'job_ids'          => '7, 9',
			'lane'             => 'background',
			'hooks'            => array( ScopedDrainService::HOOK_BATCH_CHUNK ),
			'batch_size'       => 1,
			'warning_callback' => static function ( string $message ) use ( &$warnings ): void {
				$warnings[] = $message;
			},
		)
	);
	$call   = WP_Agent_Workflow_Scoped_Drain::$calls[0];
	$filter = $call['action_filter'];
	assert_true( 1 === count( WP_Agent_Workflow_Scoped_Drain::$calls ), 'explicit hook scope runs a single scoped drain' );
	assert_true( array( 'datamachine_pipeline_batch_chunk' ) === $call['hooks'], 'explicit hook scope is passed through' );
	assert_true( false === $call['look_ahead'] && 500 === $call['claim_size'], 'job-scoped drains claim past unrelated due work' );
	assert_true( is_callable( $filter ), 'job/lane scope supplies an action filter' );
	assert_true( $filter( new ActionScheduler_Action( 'datamachine_pipeline_batch_chunk', array( 'job_id' => 7 ) ) ), 'filter matches a job action' );
	assert_true( $filter( new ActionScheduler_Action( 'datamachine_pipeline_batch_chunk', array( 'parent_job_id' => 9, 'chunk' => 1 ) ) ), 'filter matches a parent-job batch action' );
	assert_true( ! $filter( new ActionScheduler_Action( 'datamachine_pipeline_batch_chunk', array( 'job_id' => 71 ) ) ), 'filter rejects other jobs' );
	assert_true( 'no_progress' === $stats['stop_reason'] && 1 === $stats['warnings'], 'no-progress stops count as a warning' );
	assert_true( array( 'Drain stopped because Action Scheduler made no observable progress.' ) === $warnings, 'no-progress stops reach the warning callback' );
	assert_true( '7,9' === $stats['job_ids'] && 'background' === $stats['lane'], 'scoped drain reports its job and lane scope' );

	// Publish lane restricts hooks to execute-step and terminal state passes through.
	WP_Agent_Workflow_Scoped_Drain::$calls   = array();
	WP_Agent_Workflow_Scoped_Drain::$results = array(
		array( 'batches' => 1, 'actions_processed' => 1, 'warnings' => 0, 'stop_reason' => 'terminal_status', 'terminal_state' => 'completed' ),
	);
	$GLOBALS['wpdb'] = new wpdb();
	$stats           = $service->drain( array( 'lane' => 'publish', 'terminal_status_callback' => static fn() => '' ) );
	$call            = WP_Agent_Workflow_Scoped_Drain::$calls[0];
	assert_true( array( ScopedDrainService::HOOK_EXECUTE_STEP ) === $call['hooks'], 'publish lane claims only execute-step actions' );
	assert_true( is_callable( $call['terminal_status_callback'] ), 'terminal status callback is forwarded' );
	assert_true( 'terminal_status' === $stats['stop_reason'] && 'completed' === $stats['terminal_state'], 'terminal state reaches the Data Machine result' );

	echo "OK ({$assertions} assertions)\n";
}
