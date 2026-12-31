<?php
/**
 * Regression coverage for ephemeral and saved pipeline step lookups.
 *
 * Run with: php tests/ephemeral-pipeline-step-lookup-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Engine\AI\Directives {
	// Capture the saved memory selection at the filesystem boundary.
	class MemoryFilesReader {
		public static function read( array $files, string $scope, int $id, int $user_id, int $agent_id ): array {
			return array( $files, $scope, $id, $user_id, $agent_id );
		}
	}
}

namespace {
	use DataMachine\Core\Database\Pipelines\Pipelines;
	use DataMachine\Core\Steps\AI\Directives\PipelineMemoryFilesDirective;
	use DataMachine\Engine\AI\Tools\ToolManager;

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'WPINC', 'wp-includes' );
	define( 'ARRAY_A', 'ARRAY_A' );
	require_once __DIR__ . '/smoke-bootstrap.php';
	require_once __DIR__ . '/smoke-wp-stubs.php';
	require_once __DIR__ . '/../inc/Engine/Filters/DataMachineFilters.php';

	function do_action( string $hook, ...$args ): void {
		if ( 'datamachine_log' === $hook ) {
			$GLOBALS['pipeline_step_logs'][] = $args;
		}
	}

	function sanitize_file_name( string $filename ): string {
		return $filename;
	}

	function assert_pipeline_step_lookup( $expected, $actual, string $message ): void {
		if ( $expected !== $actual ) {
			throw new \RuntimeException( $message . ': ' . var_export( $actual, true ) );
		}
		echo "PASS: {$message}\n";
	}

	$wpdb = new class() {
		public string $prefix = 'wp_';
		public array $lookups = array();
		public array $configs = array();

		public function prepare( string $sql, string $table, int $id ): int {
			$this->lookups[] = array( $table, $id );
			return $id;
		}

		public function get_row( int $id, string $format ): ?array {
			return isset( $this->configs[ $id ] ) ? array( 'pipeline_config' => $this->get_var( $id ) ) : null;
		}

		public function get_var( int $id ): ?string {
			return isset( $this->configs[ $id ] ) ? wp_json_encode( $this->configs[ $id ] ) : null;
		}
	};

	$GLOBALS['pipeline_step_logs'] = array();
	datamachine_register_utility_filters();
	add_filter(
		'datamachine_split_pipeline_step_id',
		static function ( $parts, string $step_id ) {
			// Fail even if an ephemeral lookup would otherwise stop before SQL on ID 0.
			if ( 'ephemeral_pipeline_0' === $step_id ) {
				throw new \RuntimeException( 'Ephemeral ID reached the saved step ID parser' );
			}
			return $parts;
		},
		5,
		2
	);

	$pipelines = new Pipelines();
	$tools     = new ToolManager();
	assert_pipeline_step_lookup( array(), $pipelines->get_pipeline_step_config( 'ephemeral_pipeline_0' ), 'Ephemeral step has no saved config' );
	assert_pipeline_step_lookup( array(), $tools->get_step_disabled_tools( 'ephemeral_pipeline_0' ), 'Saved tool settings have no ephemeral entry' );
	assert_pipeline_step_lookup( array(), PipelineMemoryFilesDirective::get_outputs( 'test', array(), 'ephemeral_pipeline_0' ), 'Ephemeral step injects no saved pipeline memory' );
	assert_pipeline_step_lookup( array(), $wpdb->lookups, 'Ephemeral step makes no pipelines lookup' );
	assert_pipeline_step_lookup( array(), $GLOBALS['pipeline_step_logs'], 'Ephemeral step logs nothing' );

	$saved_step_id   = '42_12345678-1234-4123-8123-123456789abc';
	$missing_step_id = '43_12345678-1234-4123-8123-123456789abc';
	assert_pipeline_step_lookup( array(), $pipelines->get_pipeline_step_config( $missing_step_id ), 'Missing saved pipeline returns no config' );
	assert_pipeline_step_lookup(
		array( array( 'error', 'Pipeline not found', array( 'pipeline_step_id' => $missing_step_id, 'pipeline_id' => 43 ) ) ),
		$GLOBALS['pipeline_step_logs'],
		'Missing saved pipeline still logs an error with its ID'
	);

	$wpdb->configs[42] = array(
		$saved_step_id => array( 'disabled_tools' => array( 'saved_tool' ) ),
		'memory_files' => array( 'guide.md' ),
	);
	$GLOBALS['pipeline_step_logs'] = array();
	assert_pipeline_step_lookup( array( 'saved_tool' ), $tools->get_step_disabled_tools( $saved_step_id ), 'Saved step keeps its stored tool settings' );
	assert_pipeline_step_lookup(
		array( array( 'guide.md' ), 'Pipeline', 42, 7, 0 ),
		PipelineMemoryFilesDirective::get_outputs( 'test', array(), $saved_step_id, array( 'user_id' => 7 ) ),
		'Saved step still passes its configured pipeline memory to the reader'
	);
	assert_pipeline_step_lookup( array(), $GLOBALS['pipeline_step_logs'], 'Normal saved step logs no lookup error' );
}
