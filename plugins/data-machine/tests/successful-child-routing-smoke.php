<?php
/**
 * Pure-PHP regression for successful child lifecycle routing.
 *
 * Run with: php tests/successful-child-routing-smoke.php
 *
 * @package DataMachine\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
}

$datamachine_successful_child_logs = array();
$datamachine_execute_step_result   = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code, private string $message, private $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( string $hook, ...$args ): void {
		$GLOBALS['datamachine_successful_child_logs'][] = array(
			'hook' => $hook,
			'args' => $args,
		);
	}
}

if ( ! function_exists( 'datamachine_get_engine_data' ) ) {
	function datamachine_get_engine_data( int $job_id ): array {
		unset( $job_id );
		return array();
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
	}
}

if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $name ): object {
		unset( $name );
		return new class() {
			public function execute( array $input ) {
				unset( $input );
				return $GLOBALS['datamachine_execute_step_result'];
			}
		};
	}
}

require_once __DIR__ . '/smoke-wp-stubs.php';

require_once __DIR__ . '/../inc/Core/JobStatus.php';
require_once __DIR__ . '/../inc/Core/Steps/StepTypeMetadata.php';
require_once __DIR__ . '/../inc/Core/StepResult.php';
require_once __DIR__ . '/../inc/Core/StepExecutionResult.php';
require_once __DIR__ . '/../inc/Core/Database/BaseRepository.php';
require_once __DIR__ . '/../inc/Core/Flows/WebhookCredentials.php';
require_once __DIR__ . '/../inc/Core/Database/Jobs/Jobs.php';
require_once __DIR__ . '/../inc/Core/Database/ProcessedItems/ProcessedItemDeferrals.php';
require_once __DIR__ . '/../inc/Core/Database/ProcessedItems/ProcessedItems.php';
require_once __DIR__ . '/../inc/Engine/ExecutionPlan.php';
require_once __DIR__ . '/../inc/Engine/StepNavigator.php';
require_once __DIR__ . '/../inc/Engine/Actions/Engine.php';
require_once __DIR__ . '/../inc/Engine/Actions/Handlers/StepLifecycleHandler.php';
require_once __DIR__ . '/../inc/Abilities/Engine/EngineHelpers.php';
require_once __DIR__ . '/../inc/Abilities/Engine/ExecuteStepAbility.php';

use DataMachine\Abilities\Engine\ExecuteStepAbility;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\JobStatus;

class DataMachine_Successful_Child_Jobs extends Jobs {
	public array $transitions = array();

	public function __construct() {}

	public function get_job( int $job_id ): ?array {
		return array(
			'job_id' => $job_id,
			'status' => JobStatus::PROCESSING,
		);
	}

	public function transition_job_status_result( int $job_id, string $status, bool $require_final = false ): array {
		$this->transitions[] = array( $job_id, $status, $require_final );
		return array(
			'success'        => true,
			'changed'        => false,
			'current_status' => JobStatus::PROCESSING,
			'status'         => $status,
		);
	}
}

$reflection = new ReflectionClass( ExecuteStepAbility::class );
$ability    = $reflection->newInstanceWithoutConstructor();
$jobs       = new DataMachine_Successful_Child_Jobs();
$reflection->getProperty( 'db_jobs' )->setValue( $ability, $jobs );
$route = $reflection->getMethod( 'routeAfterExecution' );

$result = $route->invoke(
	$ability,
	2930,
	'handler_step',
	9,
	array(
		'pipeline_id' => 3,
		'step_type'   => 'upsert',
	),
	'upsert',
	'DataMachine\\Core\\Steps\\Upsert\\UpsertStep',
	array( array( 'type' => 'handler_complete' ) ),
	array(
		'job_id' => 2930,
		'data'   => array( array( 'type' => 'handler_complete' ) ),
	),
	true,
	JobStatus::PROCESSING
);

$failures = 0;
$assert   = static function ( string $label, bool $condition ) use ( &$failures ): void {
	if ( $condition ) {
		echo "  [PASS] {$label}\n";
		return;
	}

	++$failures;
	echo "  [FAIL] {$label}\n";
};

echo "=== successful-child-routing-smoke ===\n";
$assert( 'successful child completes normally', 'completed' === ( $result['outcome'] ?? '' ) );
$assert( 'stale processing override is not reported as completion', 'completed_override' !== ( $result['outcome'] ?? '' ) );
$assert( 'normal terminal transition is committed', array( 2930, JobStatus::COMPLETED, true ) === ( $jobs->transitions[0] ?? array() ) );
$assert(
	'non-terminal override is diagnosed',
	1 === count(
		array_filter(
			$GLOBALS['datamachine_successful_child_logs'],
			static fn( array $entry ): bool => 'datamachine_log' === ( $entry['hook'] ?? '' )
				&& 'Ignoring non-terminal job status override after successful step execution' === ( $entry['args'][1] ?? '' )
		)
	)
);

$GLOBALS['datamachine_execute_step_result'] = new WP_Error(
	'terminal_transition_failed',
	'Step routing could not be committed.',
	array(
		'status'    => 500,
		'retryable' => true,
	)
);
$terminal_failure_surfaced = false;
try {
	datamachine_execute_step_action( 2930, 'handler_step' );
} catch ( RuntimeException $exception ) {
	$terminal_failure_surfaced = 'Step routing could not be committed.' === $exception->getMessage();
}
$assert( 'terminal commit failure keeps the scheduler action failed and recoverable', $terminal_failure_surfaced );

$GLOBALS['datamachine_execute_step_result'] = new WP_Error( 'stale_step_generation', 'Stale generation.', array( 'status' => 409 ) );
$stale_generation_noop = true;
try {
	datamachine_execute_step_action( 2930, 'handler_step' );
} catch ( RuntimeException ) {
	$stale_generation_noop = false;
}
$assert( 'stale generation remains a non-failing scheduler no-op', $stale_generation_noop );

$GLOBALS['datamachine_execute_step_result'] = new WP_Error( 'job_not_found', 'Job not found.', array( 'retryable' => false ) );
$non_retryable_noop                          = true;
try {
	datamachine_execute_step_action( 2930, 'handler_step' );
} catch ( RuntimeException ) {
	$non_retryable_noop = false;
}
$assert( 'native non-retryable failure remains a completed scheduler action', $non_retryable_noop );

$GLOBALS['datamachine_execute_step_result'] = new WP_Error( 'scheduler_unavailable', 'Scheduler unavailable.', array( 'retryable' => true ) );
$retryable_failure_surfaced                  = false;
try {
	datamachine_execute_step_action( 2930, 'handler_step' );
} catch ( RuntimeException $exception ) {
	$retryable_failure_surfaced = 'Scheduler unavailable.' === $exception->getMessage();
}
$assert( 'native retryable failure keeps the scheduler action failed', $retryable_failure_surfaced );

echo "\nSuccessful child routing smoke complete: {$failures} failures.\n";
exit( $failures > 0 ? 1 : 0 );
