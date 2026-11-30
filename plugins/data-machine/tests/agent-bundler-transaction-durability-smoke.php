<?php
/**
 * Source contract smoke for bundle transaction durability, plus the single
 * bundle import representation (#3459): a current-schema bundle array converts
 * to the directory object and imports (dry run); a legacy or schemaless array
 * is rejected with a typed WP_Error.
 *
 * Run with: php tests/agent-bundler-transaction-durability-smoke.php
 *
 * @package DataMachine\Tests
 */

$source = file_get_contents( dirname( __DIR__ ) . '/inc/Core/Agents/AgentBundler.php' );
if ( ! is_string( $source ) ) {
	exit( 1 );
}

$checks = array(
	'COMMIT failure throws rather than returning success' => str_contains( $source, "if ( false === \$wpdb->query( 'COMMIT' ) )" ) && str_contains( $source, 'Database COMMIT failed:' ),
	'normal import surfaces rollback diagnostics' => str_contains( $source, 'Agent install rolled back: %s' ) && str_contains( $source, 'Rollback also failed: %s' ),
	'graph import surfaces rollback diagnostics' => str_contains( $source, 'Subagent graph install rolled back: %s' ) && str_contains( $source, 'commit_transaction( $transaction_started );' ),
);

$failed = 0;
foreach ( $checks as $label => $passed ) {
	echo ( $passed ? 'PASS' : 'FAIL' ) . ": {$label}\n";
	if ( ! $passed ) {
		++$failed;
	}
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

require_once __DIR__ . '/agents-api-smoke-helpers.php';

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) );
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user_id, $key = '', $single = false ) {
		unset( $user_id, $key, $single );
		return '';
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $message;
		private mixed $data;

		public function __construct( string $code = '', string $message = '', mixed $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
agents_api_smoke_require_module();
require_once dirname( __DIR__ ) . '/inc/Engine/Bundle/register-agent-package-artifacts.php';
do_action( 'init' );
WP_Agent_Package_Artifacts_Registry::reset_for_tests();

final class ImportSchemaAgentsRepository extends \DataMachine\Core\Database\Agents\Agents {
	public function __construct() {
	}

	public function get_by_slug( string $agent_slug ): ?array {
		unset( $agent_slug );
		return null;
	}

	public function get_all_by_owner_id( int $owner_id ): array {
		unset( $owner_id );
		return array();
	}
}

$failures = $failed;
$passes   = 0;

$assert = static function ( string $label, bool $condition ) use ( &$failures, &$passes ): void {
	if ( $condition ) {
		++$passes;
		echo "  PASS: {$label}\n";
		return;
	}
	++$failures;
	echo "  FAIL: {$label}\n";
};

$bundler    = ( new ReflectionClass( \DataMachine\Core\Agents\AgentBundler::class ) )->newInstanceWithoutConstructor();
$repository = new ReflectionProperty( \DataMachine\Core\Agents\AgentBundler::class, 'agents_repo' );
$repository->setValue( $bundler, new ImportSchemaAgentsRepository() );

$bundle = array(
	'bundle_schema_version' => \DataMachine\Engine\Bundle\BundleSchema::VERSION,
	'bundle_version'        => '1.0.0',
	'bundle_slug'           => 'schema-smoke-agent',
	'agent'                 => array(
		'agent_slug'   => 'schema-smoke-agent',
		'agent_name'   => 'Schema Smoke Agent',
		'agent_config' => array(),
	),
	'files'                 => array( 'SOUL.md' => "# Soul\n" ),
	'pipelines'             => array(
		array(
			'original_id'     => 1,
			'pipeline_name'   => 'Smoke Pipeline',
			'portable_slug'   => 'smoke-pipeline',
			'pipeline_config' => array(
				'1_step' => array(
					'pipeline_step_id' => '1_step',
					'execution_order'  => 0,
					'step_type'        => 'fetch',
				),
			),
		),
	),
	'flows'                 => array(
		array(
			'original_id'          => 1,
			'original_pipeline_id' => 1,
			'flow_name'            => 'Smoke Flow',
			'portable_slug'        => 'smoke-flow',
			'flow_config'          => array(
				'1_step_1' => array(
					'pipeline_step_id' => '1_step',
					'pipeline_id'      => 1,
					'flow_id'          => 1,
					'flow_step_id'     => '1_step_1',
					'execution_order'  => 0,
				),
			),
			'scheduling_config'    => array( 'interval' => 'manual' ),
		),
	),
);

echo "=== AgentBundler import schema smoke (#3459) ===\n";

echo "\n[1] Current-schema bundle imports through the directory object\n";
$result = $bundler->import( $bundle, null, 7, true );
$assert( 'current-schema import returns an array result', is_array( $result ) );
$assert( 'current-schema dry run succeeds', is_array( $result ) && true === ( $result['success'] ?? null ) );
$summary = is_array( $result ) && is_array( $result['summary'] ?? null ) ? $result['summary'] : array();
$assert( 'summary carries the agent slug', 'schema-smoke-agent' === ( $summary['agent_slug'] ?? null ) );
$assert( 'summary counts the converted pipeline', 1 === ( $summary['pipelines'] ?? null ) );
$assert( 'summary counts the converted flow', 1 === ( $summary['flows'] ?? null ) );
$assert( 'summary counts agent memory files', 1 === ( $summary['files'] ?? null ) );
$assert( 'summary reports the bundle version', '1.0.0' === ( $summary['bundle_version'] ?? null ) );

echo "\n[2] Legacy and schemaless bundles are rejected with a typed WP_Error\n";
$cases = array(
	'legacy schema version'  => array( 0, '0' ),
	'future schema version'  => array( \DataMachine\Engine\Bundle\BundleSchema::VERSION + 1, (string) ( \DataMachine\Engine\Bundle\BundleSchema::VERSION + 1 ) ),
	'missing schema version' => array( null, 'none' ),
);
foreach ( $cases as $label => $case ) {
	list( $version, $found ) = $case;
	$legacy = $bundle;
	if ( null === $version ) {
		unset( $legacy['bundle_schema_version'] );
	} else {
		$legacy['bundle_schema_version'] = $version;
	}

	$error = $bundler->import( $legacy, null, 7, true );
	$assert( "{$label}: returns WP_Error", $error instanceof WP_Error );
	if ( ! $error instanceof WP_Error ) {
		continue;
	}
	$data = $error->get_error_data();
	$assert( "{$label}: error code is datamachine_bundle_unsupported_schema", 'datamachine_bundle_unsupported_schema' === $error->get_error_code() );
	$assert( "{$label}: message names the found version", str_contains( $error->get_error_message(), 'found ' . $found ) );
	$assert( "{$label}: message names the expected version", str_contains( $error->get_error_message(), 'expected ' . \DataMachine\Engine\Bundle\BundleSchema::VERSION ) );
	$assert( "{$label}: data carries found/expected versions", is_array( $data ) && $found === ( $data['found_version'] ?? null ) && \DataMachine\Engine\Bundle\BundleSchema::VERSION === ( $data['expected_version'] ?? null ) );
}

echo "\n[3] The legacy array import path is gone\n";
$source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Core/Agents/AgentBundler.php' );
$assert( 'legacy_template_metadata() helper is deleted', ! str_contains( $source, 'legacy_template_metadata' ) );
$assert( 'graph nodes no longer recurse through import()', ! str_contains( $source, '_graph_node' ) );

echo "\nPasses: {$passes}, Failures: {$failures}\n";
exit( $failures > 0 ? 1 : 0 );
