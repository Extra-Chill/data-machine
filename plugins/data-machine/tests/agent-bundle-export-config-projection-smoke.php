<?php
/**
 * Round-trip coverage for portable agent config export projection (#2913).
 *
 * Run with: php tests/agent-bundle-export-config-projection-smoke.php
 *
 * @package DataMachine\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $title ) {
		$title = strtolower( (string) $title );
		$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
		return trim( (string) $title, '-' );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) );
	}
}

if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	$GLOBALS['export_config_filters'] = array();
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['export_config_filters'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		if ( empty( $GLOBALS['export_config_filters'][ $hook ] ) ) {
			return $value;
		}

		ksort( $GLOBALS['export_config_filters'][ $hook ], SORT_NUMERIC );
		foreach ( $GLOBALS['export_config_filters'][ $hook ] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$value = $callback[0]( ...array_slice( array_merge( array( $value ), $args ), 0, $callback[1] ) );
			}
		}
		return $value;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( ...$args ) {
		unset( $args );
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( ...$args ) {
		unset( $args );
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
	}
}

require_once __DIR__ . '/agents-api-loader.php';
datamachine_tests_require_agents_api();
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Metadata;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Query;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Read_Result;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Scope;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Store;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Store_Capabilities;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Write_Result;
use DataMachine\Core\Agents\AgentBundler;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Engine\Bundle\AgentBundleArrayAdapter;

final class ExportConfigAgentsRepository extends Agents {
	public function __construct( private array $agent ) {
	}

	public function get_by_slug( string $agent_slug ): ?array {
		return $agent_slug === $this->agent['agent_slug'] ? $this->agent : null;
	}
}

final class ExportConfigPipelinesRepository extends Pipelines {
	public function __construct() {
	}

	public function get_all_pipelines( ?int $user_id = null, ?int $agent_id = null, ?string $search = null, ?int $per_page = null, int $offset = 0 ): array {
		unset( $user_id, $agent_id, $search, $per_page, $offset );
		return array();
	}
}

final class ExportConfigFlowsRepository extends Flows {
	public function __construct() {
	}

	public function get_all_flows( ?int $user_id = null, ?int $agent_id = null ): array {
		unset( $user_id, $agent_id );
		return array();
	}
}

final class ExportConfigDirectoryManager extends DirectoryManager {
	public function get_agent_identity_directory( string $agent_slug ): string {
		return sys_get_temp_dir() . '/missing-agent-' . $agent_slug;
	}

	public function get_user_directory( int $user_id ): string {
		return sys_get_temp_dir() . '/missing-user-' . $user_id;
	}
}

/** The agent here has no daily memory. */
final class ExportConfigEmptyMemoryStore implements WP_Agent_Memory_Store {
	public function capabilities(): WP_Agent_Memory_Store_Capabilities {
		return WP_Agent_Memory_Store_Capabilities::none();
	}

	public function read( WP_Agent_Memory_Scope $scope, array $metadata_fields = WP_Agent_Memory_Metadata::FIELDS ): WP_Agent_Memory_Read_Result {
		return WP_Agent_Memory_Read_Result::not_found();
	}

	public function write( WP_Agent_Memory_Scope $scope, string $content, ?string $if_match = null, ?WP_Agent_Memory_Metadata $metadata = null ): WP_Agent_Memory_Write_Result {
		throw new LogicException( 'Export must not write memory.' );
	}

	public function exists( WP_Agent_Memory_Scope $scope ): bool {
		return false;
	}

	public function delete( WP_Agent_Memory_Scope $scope ): WP_Agent_Memory_Write_Result {
		throw new LogicException( 'Export must not delete memory.' );
	}

	public function list_layer( WP_Agent_Memory_Scope $scope_query, ?WP_Agent_Memory_Query $query = null ): array {
		return array();
	}

	public function list_subtree( WP_Agent_Memory_Scope $scope_query, string $prefix, ?WP_Agent_Memory_Query $query = null ): array {
		return array();
	}
}

add_filter( 'wp_agent_memory_store', static fn() => new ExportConfigEmptyMemoryStore() );

$failures = array();
$passes   = 0;

function export_config_assert( string $label, bool $condition ): void {
	global $failures, $passes;
	if ( $condition ) {
		++$passes;
		echo "  PASS: {$label}\n";
		return;
	}

	$failures[] = $label;
	echo "  FAIL: {$label}\n";
}

function export_config_assert_equals( string $label, $expected, $actual ): void {
	export_config_assert( $label, $expected === $actual );
}

function export_config_bundler( array $agent ): AgentBundler {
	$reflection = new ReflectionClass( AgentBundler::class );
	$bundler    = $reflection->newInstanceWithoutConstructor();
	$properties = array(
		'agents_repo'       => new ExportConfigAgentsRepository( $agent ),
		'pipelines_repo'    => new ExportConfigPipelinesRepository(),
		'flows_repo'        => new ExportConfigFlowsRepository(),
		'directory_manager' => new ExportConfigDirectoryManager(),
	);

	foreach ( $properties as $name => $value ) {
		$property = $reflection->getProperty( $name );
		$property->setValue( $bundler, $value );
	}

	return $bundler;
}

$agent = array(
	'agent_id'     => 2913,
	'agent_slug'   => 'events-bot',
	'agent_name'   => 'Events Bot',
	'owner_id'     => 1,
	'site_scope'   => 7,
	'agent_config' => array(
		'default_provider'        => 'openai',
		'default_model'           => 'gpt-5.5',
		'tool_policy'             => array(
			'mode'  => 'allow',
			'tools' => array( 'datamachine/search' ),
		),
		'example_extension'       => array( 'graph' => array( 'enabled' => true ) ),
		'example'                 => array(
			'runtime_endpoints' => array( 'events' => array( 'url' => 'https://runtime.example.test' ) ),
			'auth_refs'       => array( 'events' => 'runtime:events' ),
		),
		'plugin_runtime'          => array( 'endpoint' => 'https://plugin-runtime.example.test' ),
		'backup_private'          => array( 'token' => 'do-not-export' ),
		'datamachine_bundle'      => array(
			'adopted'          => true,
			'bundle_slug'      => 'events-bot',
			'bundle_version'   => '1.2.3',
			'template_slug'    => 'events-template',
			'template_version' => '4.5.6',
			'source_ref'       => 'refs/heads/main',
			'source_revision'  => 'abc123',
		),
	),
);

add_filter(
	'datamachine_agent_config_artifact_projection_policies',
	static function ( array $policies ): array {
		$policies['example.runtime_endpoints'] = array(
			'tracking' => 'exclude',
			'merge'    => 'preserve_local',
			'reason'   => 'preserve_plugin_runtime_config',
		);
		$policies['example.auth_refs'] = array(
			'tracking' => 'exclude',
			'merge'    => 'preserve_local',
			'reason'   => 'preserve_plugin_runtime_config',
		);
		$policies['plugin_runtime'] = array(
			'tracking' => 'exclude',
			'merge'    => 'preserve_local',
			'reason'   => 'preserve_plugin_runtime_config',
		);
		$policies['backup_private'] = array(
			'tracking'      => 'exclude',
			'backup_egress' => 'exclude',
			'merge'         => 'preserve_local',
			'reason'        => 'exclude_private_backup_config',
		);
		return $policies;
	}
);

echo "=== Agent Bundle Export Config Projection Smoke (#2913) ===\n";

foreach ( array( 'share', 'move', 'backup', 'fork' ) as $profile ) {
	echo "\n[{$profile}] Adopted agent export remains portable\n";
	$result    = export_config_bundler( $agent )->export_directory_object( 'events-bot', array( 'profile' => $profile ) );
	$directory = $result['directory'] ?? null;
	export_config_assert( "{$profile} export succeeds", ! empty( $result['success'] ) && null !== $directory );
	if ( null === $directory ) {
		continue;
	}

	$round_trip = AgentBundleArrayAdapter::to_array_bundle( $directory );
	$config     = $round_trip['agent']['agent_config'] ?? array();
	export_config_assert( "{$profile} omits runtime bundle metadata", ! array_key_exists( 'datamachine_bundle', $config ) );
	if ( 'backup' === $profile ) {
		export_config_assert_equals( 'backup keeps restorable plugin runtime context', 'https://runtime.example.test', $config['example']['runtime_endpoints']['events']['url'] ?? null );
		export_config_assert_equals( 'backup keeps restorable plugin auth refs', 'runtime:events', $config['example']['auth_refs']['events'] ?? null );
		export_config_assert_equals( 'backup keeps tracking-excluded plugin config', 'https://plugin-runtime.example.test', $config['plugin_runtime']['endpoint'] ?? null );
	} else {
		export_config_assert( "{$profile} omits plugin runtime context", ! isset( $config['example']['runtime_endpoints'] ) );
		export_config_assert( "{$profile} omits plugin runtime auth refs", ! isset( $config['example']['auth_refs'] ) );
		export_config_assert( "{$profile} omits tracking-excluded plugin config", ! isset( $config['plugin_runtime'] ) );
	}
	export_config_assert( "{$profile} honors explicit backup-private exclusion", ! isset( $config['backup_private'] ) );
	export_config_assert_equals( "{$profile} keeps default provider", 'openai', $config['default_provider'] ?? null );
	export_config_assert_equals( "{$profile} keeps default model", 'gpt-5.5', $config['default_model'] ?? null );
	export_config_assert_equals( "{$profile} keeps tool policy", array( 'datamachine/search' ), $config['tool_policy']['tools'] ?? null );
	export_config_assert_equals( "{$profile} keeps plugin bundle-owned policy", true, $config['example_extension']['graph']['enabled'] ?? null );
	export_config_assert_equals( "{$profile} keeps site scope", 7, $round_trip['agent']['site_scope'] ?? null );
}

if ( ! empty( $failures ) ) {
	echo "\nFAILED: " . count( $failures ) . " export config projection assertions failed.\n";
	exit( 1 );
}

echo "\nAll {$passes} export config projection assertions passed.\n";
