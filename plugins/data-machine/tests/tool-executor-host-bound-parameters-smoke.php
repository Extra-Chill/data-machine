<?php
/**
 * Pure-PHP smoke test: host-owned run identifiers win over model arguments.
 *
 * Handler tools bind job_id from runtime context. Agents API treats legacy
 * client_context_bindings as non-authoritative, so ToolExecutor re-declares
 * bindings for run identifiers as authoritative and drops undeclared
 * host-owned keys (run identifiers, engine snapshots) from model arguments.
 *
 * Run with: php tests/tool-executor-host-bound-parameters-smoke.php
 *
 * Refs BET-204.
 *
 * @package DataMachine\Tests
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
			public function get_error_message(): string {
				return $this->message;
			}
			public function get_error_code(): string {
				return $this->code;
			}
			public function get_error_data() {
				return $this->data;
			}
		}
	}

	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}

	function do_action( ...$args ): void {}

	$GLOBALS['host_bound_smoke_filter'] = null;
	function apply_filters( string $hook, $value, ...$args ) {
		unset( $args );
		if ( 'datamachine_host_bound_tool_parameters' === $hook && is_callable( $GLOBALS['host_bound_smoke_filter'] ) ) {
			return call_user_func( $GLOBALS['host_bound_smoke_filter'], $value );
		}
		return $value;
	}
}

namespace DataMachine\Engine\AI\Actions {
	class ActionPolicyResolver {
		public const MODE_SYSTEM = 'system';

		public function resolveForTool( array $args ): string {
			return $args['tool_def']['action_policy'] ?? 'direct';
		}
	}

	class PendingActionHelper {
		public static function stage( array $args ): array {
			return array( 'staged' => true, 'args' => $args );
		}
	}
}

namespace DataMachine\Core\WordPress {
	class PostTracking {
		public static function extractPostId( array $tool_result ): int {
			unset( $tool_result );
			return 0;
		}
		public static function store( int $post_id, array $tool_def, int $job_id ): void {}
	}
}

namespace DataMachine\Tests\HostBoundParametersSmoke {
	use DataMachine\Engine\AI\Actions\ActionPolicyResolver;
	use DataMachine\Engine\AI\Tools\ToolExecutor;

	$vendor = dirname( __DIR__ ) . '/vendor/wordpress/agents-api/src';
	foreach ( array(
		'Tools/class-wp-agent-tool-declaration.php',
		'Tools/class-wp-agent-tool-parameters.php',
		'Tools/class-wp-agent-tool-call.php',
		'Runtime/class-wp-agent-citation-metadata.php',
		'Tools/class-wp-agent-tool-result.php',
		'Tools/class-wp-agent-tool-executor.php',
		'Tools/class-wp-agent-tool-executor-registry.php',
		'Tools/class-wp-agent-tool-execution-core.php',
		'Tools/class-wp-agent-action-policy.php',
		'Workspace/class-wp-agent-workspace-scope.php',
	) as $file ) {
		require_once $vendor . '/' . $file;
	}
	require_once dirname( __DIR__ ) . '/inc/Core/AbilityResult.php';
	require_once dirname( __DIR__ ) . '/inc/Core/Workspace/WordPressWorkspaceScope.php';
	require_once dirname( __DIR__ ) . '/inc/Engine/AI/ToolSchemaNormalizer.php';
	require_once dirname( __DIR__ ) . '/inc/Engine/AI/Tools/AbilityToolAdapter.php';
	require_once dirname( __DIR__ ) . '/inc/Engine/AI/Tools/Execution/ToolExecutionCore.php';
	require_once dirname( __DIR__ ) . '/inc/Engine/AI/Tools/ToolExecutor.php';

	class RecordingTool {
		public static array $received = array();

		public function handle_tool_call( array $parameters, array $tool_def ): array {
			self::$received = $parameters;
			return array(
				'success'   => true,
				'tool_name' => $tool_def['name'] ?? 'recording_tool',
			);
		}
	}

	$failures = array();
	$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
		echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . "\n";
		if ( ! $condition ) {
			$failures[] = $label;
		}
	};

	$run = static function ( array $tool_def, array $model_args, array $payload ): array {
		RecordingTool::$received = array();
		$name                    = $tool_def['name'];
		$result                  = ToolExecutor::executeTool( $name, $model_args, array( $name => $tool_def ), $payload, ActionPolicyResolver::MODE_SYSTEM );
		return array( $result, RecordingTool::$received );
	};

	$handler_tool = array(
		'name'                    => 'wordpress_publish',
		'class'                   => RecordingTool::class,
		'method'                  => 'handle_tool_call',
		'client_context_bindings' => array( 'job_id' ),
		'parameters'              => array(
			'type'       => 'object',
			'properties' => array( 'title' => array( 'type' => 'string' ) ),
		),
	);

	// Bound job_id: the running job wins over a model-supplied one.
	list( $result, $received ) = $run(
		$handler_tool,
		array(
			'title'        => 'Hello',
			'job_id'       => 1,
			'flow_step_id' => 'other_step',
			'pipeline_id'  => 9,
			'engine_data'  => array( 'dry_run_mode' => false ),
		),
		array( 'job_id' => 4242, 'flow_step_id' => 'real_step' )
	);
	$assert( ! empty( $result['success'] ), 'handler tool executes' );
	$assert( 4242 === ( $received['job_id'] ?? null ), 'bound job_id comes from the running job, not model arguments' );
	$assert( 'Hello' === ( $received['title'] ?? null ), 'ordinary model arguments still pass through' );
	$assert( ! array_key_exists( 'flow_step_id', $received ), 'undeclared model flow_step_id is dropped' );
	$assert( ! array_key_exists( 'pipeline_id', $received ), 'undeclared model pipeline_id is dropped' );
	$assert( ! array_key_exists( 'engine_data', $received ), 'model engine_data is dropped' );

	// Bound job_id without a running job: never filled from model arguments.
	list( $result, $received ) = $run( $handler_tool, array( 'title' => 'Hello', 'job_id' => 1 ), array() );
	$assert( ! array_key_exists( 'job_id', $received ), 'bound job_id stays unset when the context has no job' );

	// A tool that declares job_id as a normal argument keeps receiving it.
	$lookup_tool = array(
		'name'       => 'get_job',
		'class'      => RecordingTool::class,
		'method'     => 'handle_tool_call',
		'parameters' => array(
			'type'       => 'object',
			'properties' => array( 'job_id' => array( 'type' => 'integer' ) ),
		),
	);
	list( $result, $received ) = $run( $lookup_tool, array( 'job_id' => 77, 'engine_data' => array( 'x' => 1 ) ), array( 'job_id' => 4242 ) );
	$assert( 77 === ( $received['job_id'] ?? null ), 'schema-declared job_id argument is preserved for unbound tools' );
	$assert( ! array_key_exists( 'engine_data', $received ), 'engine_data is dropped even for tools declaring other run arguments' );

	// Legacy flat parameter maps are recognised as declarations too.
	$legacy_tool               = $lookup_tool;
	$legacy_tool['name']       = 'legacy_get_job';
	$legacy_tool['parameters'] = array( 'job_id' => array( 'type' => 'integer' ) );
	list( $result, $received ) = $run( $legacy_tool, array( 'job_id' => 78 ), array() );
	$assert( 78 === ( $received['job_id'] ?? null ), 'legacy flat schema declaration keeps job_id argument' );

	// The host-bound list is filterable.
	$GLOBALS['host_bound_smoke_filter'] = static fn( array $keys ): array => array_merge( $keys, array( 'tenant_id' ) );
	list( $result, $received )          = $run( $handler_tool, array( 'title' => 'x', 'tenant_id' => 5 ), array( 'job_id' => 1 ) );
	$assert( ! array_key_exists( 'tenant_id', $received ), 'filter can add host-owned parameter names' );
	$GLOBALS['host_bound_smoke_filter'] = null;

	if ( $failures ) {
		echo count( $failures ) . " failure(s).\n";
		exit( 1 );
	}

	echo "Tool executor host-bound parameters smoke passed.\n";
}
