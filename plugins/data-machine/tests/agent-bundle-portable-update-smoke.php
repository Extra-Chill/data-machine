<?php
/**
 * Pure-PHP smoke test for portable bundle update semantics (#1534/#1539).
 *
 * Run with: php tests/agent-bundle-portable-update-smoke.php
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

if ( ! function_exists( 'did_action' ) ) {
	function did_action( $hook = '' ) {
		return 0;
	}
}

if ( ! function_exists( 'doing_action' ) ) {
	function doing_action( $hook = '' ) {
		return false;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( ...$args ) {
		// no-op
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( ...$args ) {
		// no-op
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value = null, ...$args ) {
		return $value;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( ...$args ) {
		// no-op
	}
}

require_once __DIR__ . '/agents-api-loader.php';
datamachine_tests_require_agents_api();
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use DataMachine\Core\Agents\AgentBundler;
use WP_Agent_Package_Artifact_Hasher as AgentBundleArtifactHasher;
use WP_Agent_Package_Artifact_Status as AgentBundleArtifactStatus;
use DataMachine\Engine\Bundle\AgentBundleDirectory;
use DataMachine\Engine\Bundle\AgentBundleArrayAdapter;
use DataMachine\Engine\Bundle\AgentBundleManifest;
use DataMachine\Engine\Bundle\AgentBundlePipelineFile;
use DataMachine\Engine\Bundle\AgentBundleFlowFile;
use DataMachine\Engine\Bundle\BundleStepIdRemapper;

$failures = array();
$passes   = 0;

function assert_bundle_update( string $label, bool $condition ): void {
	global $failures, $passes;
	if ( $condition ) {
		++$passes;
		echo "  PASS: {$label}\n";
		return;
	}
	$failures[] = $label;
	echo "  FAIL: {$label}\n";
}

function assert_bundle_update_equals( string $label, $expected, $actual ): void {
	assert_bundle_update( $label, $expected === $actual );
}

function call_bundle_private( AgentBundler $bundler, string $method, array $args = array() ) {
	$reflection = new ReflectionMethod( AgentBundler::class, $method );
	return $reflection->invokeArgs( $bundler, $args );
}

echo "=== Agent Bundle Portable Update Smoke (#1534/#1539) ===\n";

$manifest = AgentBundleManifest::from_array(
	array(
		'schema_version'  => 1,
		'bundle_slug'     => 'Woo Brain',
		'bundle_version'  => '2026.04.28',
		'exported_at'     => '2026-04-28T00:00:00Z',
		'exported_by'     => 'data-machine/test',
		'agent'           => array(
			'slug'         => 'woo-agent',
			'label'        => 'Woo Agent',
			'description'  => 'Maintains WooCommerce knowledge.',
			'agent_config' => array(),
		),
		'included'        => array(
			'memory'       => array(),
			'pipelines'    => array( 'daily-ingest' ),
			'flows'        => array( 'daily-ingest-flow' ),
			'handler_auth' => 'refs',
		),
	)
);

$directory = new AgentBundleDirectory(
	$manifest,
	array(),
	array(
		new AgentBundlePipelineFile(
			'Daily Ingest',
			'Daily ingest',
			array(
				array(
					'step_position' => 0,
					'step_type'     => 'fetch',
					'step_config'   => array( 'label' => 'Fetch' ),
				),
			)
		),
	),
	array(
		new AgentBundleFlowFile(
			'Daily Ingest Flow',
			'Daily ingest flow',
			'Daily Ingest',
			'daily',
			array( 'mcp' => 5 ),
			array(
				array(
					'step_position'       => 0,
					'handler_slugs'       => array( 'mcp' ),
					'handler_configs'     => array( 'mcp' => array( 'provider' => 'mgs' ) ),
					'config_patch_queue'  => array( array( 'patch' => array( 'query' => 'WooCommerce' ), 'added_at' => '2026-04-27T00:00:00Z' ) ),
					'queue_mode'          => 'loop',
				)
			)
		),
	)
);

$array_bundle = AgentBundleArrayAdapter::to_array_bundle( $directory );
assert_bundle_update_equals( 'directory adapter preserves bundle slug for updater', 'woo-brain', $array_bundle['bundle_slug'] ?? null );
assert_bundle_update_equals( 'directory adapter preserves semantic bundle version', '2026.04.28', $array_bundle['bundle_version'] ?? null );
assert_bundle_update_equals( 'pipeline carries portable slug into array importer', 'daily-ingest', $array_bundle['pipelines'][0]['portable_slug'] ?? null );
assert_bundle_update_equals( 'flow carries portable slug into array importer', 'daily-ingest-flow', $array_bundle['flows'][0]['portable_slug'] ?? null );

$bundler_reflection = new ReflectionClass( AgentBundler::class );
$bundler            = $bundler_reflection->newInstanceWithoutConstructor();

$pipeline_payload = call_bundle_private(
	$bundler,
	'pipeline_artifact_payload',
	array(
		array(
			'pipeline_name'   => 'Daily ingest',
			'pipeline_config' => array( 'step-1' => array( 'step_type' => 'fetch' ) ),
		),
		'daily-ingest',
	)
);
$installed_hash = AgentBundleArtifactHasher::hash( $pipeline_payload );
$record         = array( 'installed_hash' => $installed_hash );

assert_bundle_update( 'clean artifact is safe to update in place', ! call_bundle_private( $bundler, 'artifact_has_local_modifications', array( $record, $pipeline_payload ) ) );
assert_bundle_update( 'changed artifact is detected as local modification', call_bundle_private( $bundler, 'artifact_has_local_modifications', array( $record, array_merge( $pipeline_payload, array( 'pipeline_name' => 'Locally edited' ) ) ) ) );
assert_bundle_update_equals( 'artifact classifier labels changed payload modified', AgentBundleArtifactStatus::MODIFIED, AgentBundleArtifactStatus::classify( $installed_hash, AgentBundleArtifactHasher::hash( array_merge( $pipeline_payload, array( 'pipeline_name' => 'Locally edited' ) ) ) ) );

$incoming_flow_config = array(
	'flow-step-1' => array(
		'handler_slugs'      => array( 'mcp' ),
		'handler_configs'    => array( 'mcp' => array( 'provider' => 'mgs', 'query' => 'New seed' ) ),
		'config_patch_queue' => array( array( 'patch' => array( 'query' => 'New seed' ), 'added_at' => '2026-04-27T00:00:00Z' ) ),
		'queue_mode'         => 'drain',
	),
);
$existing_flow_config = array(
	'flow-step-1' => array(
		'config_patch_queue' => array( array( 'patch' => array( 'query' => 'Local queue head' ), 'added_at' => '2026-04-27T00:00:00Z' ) ),
		'queue_mode'         => 'static',
	),
);
$preserved = call_bundle_private( $bundler, 'preserve_runtime_queue_fields', array( $incoming_flow_config, $existing_flow_config ) );
assert_bundle_update_equals( 'upgrade preserves existing config_patch_queue', 'Local queue head', $preserved['flow-step-1']['config_patch_queue'][0]['patch']['query'] ?? null );
assert_bundle_update_equals( 'upgrade preserves existing queue_mode', 'static', $preserved['flow-step-1']['queue_mode'] ?? null );

$runtime_stripped_payload = call_bundle_private(
	$bundler,
	'flow_artifact_payload',
	array(
		array(
			'flow_name'   => 'Runtime queue revision test',
			'flow_config' => array(
				'2_bundle_step_0_4' => array(
					'pipeline_step_id'         => '2_bundle_step_0',
					'_queue_consume_revision' => 17,
				),
			),
		),
		'runtime-queue-revision-test',
	)
);
assert_bundle_update( 'flow artifact hashing ignores queue consume revision', ! isset( $runtime_stripped_payload['flow_config']['2_bundle_step_0_4']['_queue_consume_revision'] ) );

$remapped_pipeline = BundleStepIdRemapper::remap_pipeline_step_ids(
	array(
		'2_bundle_step_0' => array(
			'pipeline_step_id' => '2_bundle_step_0',
			'step_type'        => 'fetch',
		),
	),
	2,
	3
);
assert_bundle_update( 'pipeline step key remaps to installed pipeline ID', isset( $remapped_pipeline['3_bundle_step_0'] ) );
assert_bundle_update_equals( 'pipeline step metadata remaps to installed pipeline ID', '3_bundle_step_0', $remapped_pipeline['3_bundle_step_0']['pipeline_step_id'] ?? null );

$remapped_flow = BundleStepIdRemapper::remap_flow_step_ids(
	array(
		'2_bundle_step_0_4' => array(
			'flow_step_id'     => '2_bundle_step_0_4',
			'pipeline_step_id' => '2_bundle_step_0',
			'pipeline_id'      => 2,
			'flow_id'          => 4,
		),
	),
	2,
	3,
	9
);
assert_bundle_update( 'flow step key remaps to installed pipeline and flow IDs', isset( $remapped_flow['3_bundle_step_0_9'] ) );
assert_bundle_update_equals( 'flow step metadata pipeline_step_id remaps', '3_bundle_step_0', $remapped_flow['3_bundle_step_0_9']['pipeline_step_id'] ?? null );
assert_bundle_update_equals( 'flow step metadata pipeline_id remaps', 3, $remapped_flow['3_bundle_step_0_9']['pipeline_id'] ?? null );
assert_bundle_update_equals( 'flow step metadata flow_id remaps', 9, $remapped_flow['3_bundle_step_0_9']['flow_id'] ?? null );

$normalized_existing_flow_payload = call_bundle_private(
	$bundler,
	'normalized_existing_flow_payload',
	array(
		array(
			'flow_id'     => 9,
			'flow_name'   => 'Existing stale flow',
			'flow_config' => array(
				'3_bundle_step_0_9' => array(
					'flow_step_id'     => '2_bundle_step_0_9',
					'pipeline_step_id' => '2_bundle_step_0',
					'pipeline_id'      => 2,
					'flow_id'          => 9,
				),
			),
		),
		'existing-stale-flow',
		3,
	)
);
// Artifact comparisons use portable IDs, not installation-specific IDs.
assert_bundle_update( 'existing stale flow payload uses portable step key', isset( $normalized_existing_flow_payload['flow_config']['bundle_step_0'] ) );
assert_bundle_update_equals( 'existing stale flow payload uses portable pipeline step ID', 'bundle_step', $normalized_existing_flow_payload['flow_config']['bundle_step_0']['pipeline_step_id'] ?? null );
assert_bundle_update( 'existing stale flow payload omits installed pipeline metadata', ! array_key_exists( 'pipeline_id', $normalized_existing_flow_payload['flow_config']['bundle_step_0'] ?? array() ) );

$agent_bundler_source = file_get_contents( dirname( __DIR__ ) . '/inc/Core/Agents/AgentBundler.php' ) ?: '';
$pipelines_source     = file_get_contents( dirname( __DIR__ ) . '/inc/Core/Database/Pipelines/Pipelines.php' ) ?: '';
$flows_source         = file_get_contents( dirname( __DIR__ ) . '/inc/Core/Database/Flows/Flows.php' ) ?: '';
$bootstrap_source     = file_get_contents( dirname( __DIR__ ) . '/inc/Core/Bootstrap/CliServiceProvider.php' ) ?: '';
$agents_cli_source    = file_get_contents( dirname( __DIR__ ) . '/inc/Cli/Commands/AgentsCommand.php' ) ?: '';
$bundle_cli_source    = file_get_contents( dirname( __DIR__ ) . '/inc/Cli/Commands/AgentBundleCommand.php' ) ?: '';
assert_bundle_update( 'importer resolves existing pipelines by portable slug', str_contains( $agent_bundler_source, 'get_by_portable_slug( $agent_id, $portable_slug )' ) );
assert_bundle_update( 'importer updates existing pipelines instead of duplicating', str_contains( $agent_bundler_source, 'update_pipeline(' ) );
assert_bundle_update( 'importer resolves existing flows by portable slug', str_contains( $agent_bundler_source, 'get_by_portable_slug( (int) $new_pipeline_id, $portable_slug )' ) );
assert_bundle_update( 'importer updates existing flows instead of duplicating', str_contains( $agent_bundler_source, 'update_flow(' ) );
assert_bundle_update( 'pipelines repository exposes portable slug lookup', str_contains( $pipelines_source, 'function get_by_portable_slug' ) );
assert_bundle_update( 'flows repository exposes portable slug lookup', str_contains( $flows_source, 'function get_by_portable_slug' ) );
assert_bundle_update( 'canonical agents command is registered', str_contains( $bootstrap_source, "'datamachine agents'" ) && str_contains( $bootstrap_source, 'Commands\\AgentsCommand::class' ) );
assert_bundle_update( 'top-level agent-bundle command is not registered', ! str_contains( $bootstrap_source, 'datamachine agent-bundle' ) );
assert_bundle_update( 'agent CLI inherits package lifecycle helper', str_contains( $agents_cli_source, 'class AgentsCommand extends AgentBundleCommand' ) );
assert_bundle_update( 'package CLI exposes install command', str_contains( $bundle_cli_source, 'function install(' ) );
assert_bundle_update( 'package CLI exposes non-conflicting installed command', str_contains( $bundle_cli_source, 'function installed(' ) );
assert_bundle_update( 'package CLI does not claim agent list command', ! str_contains( $bundle_cli_source, '@subcommand list' ) );
assert_bundle_update( 'package CLI exposes status command', str_contains( $bundle_cli_source, 'function status(' ) );
assert_bundle_update( 'package CLI exposes diff command', str_contains( $bundle_cli_source, 'function diff(' ) );
assert_bundle_update( 'package CLI exposes upgrade command', str_contains( $bundle_cli_source, 'function upgrade(' ) );
assert_bundle_update( 'package CLI delegates upgrades to canonical ability', str_contains( $bundle_cli_source, 'AgentAbilities::applyAgentBundleUpgrade( $input )' ) );
assert_bundle_update( 'package CLI delegates staged action resolution to canonical ability', str_contains( $bundle_cli_source, 'AgentAbilities::resolveAgentBundleUpgradeAction(' ) );

// Native WP-CLI subcommands (#3457, #4125): every subcommand is a documented public method, no `$args[0]` dispatch.
$cli_sources = array();
foreach ( array( 'AgentsCommand', 'AgentBundleCommand', 'ExternalCommand', 'ChatIdentityCommand', 'Agents/ActiveCommand', 'Agents/AccessCommand', 'Agents/TokenCommand' ) as $cli_file ) {
	$cli_sources[ $cli_file ] = file_get_contents( dirname( __DIR__ ) . "/inc/Cli/Commands/{$cli_file}.php" ) ?: '';
	assert_bundle_update( "{$cli_file} has no action switch or dispatch shim", ! preg_match( '/switch \( \$action \)|function dispatch\(|\$action\s*=\s*\$args\[0\]/', $cli_sources[ $cli_file ] ) );
}
// Documented public methods of one class (by file => class), keyed by subcommand spelling.
$cli_subcommands = static function ( string $file, string $class_name ) use ( &$cli_sources ): array {
	$source = $cli_sources[ $file ];
	$start  = strpos( $source, "\nclass {$class_name} " );
	if ( false === $start ) {
		return array();
	}
	$end  = strpos( $source, "\nclass ", $start + 1 );
	$body = false === $end ? substr( $source, $start ) : substr( $source, $start, $end - $start );
	preg_match_all( '#(/\*\*(?:(?!\*/).)*\*/)\s*public function (\w+)\(#s', $body, $matches, PREG_SET_ORDER );
	$out = array();
	foreach ( $matches as $match ) {
		if ( ! str_starts_with( $match[2], '__' ) ) {
			$out[ preg_match( '/@subcommand\s+(\S+)/', $match[1], $m ) ? $m[1] : $match[2] ] = $match[1];
		}
	}
	return $out;
};
$cli_expected = array(
	'datamachine agents'        => array( $cli_subcommands( 'AgentsCommand', 'AgentsCommand' ) + $cli_subcommands( 'AgentBundleCommand', 'AgentBundleCommand' ), array( 'list', 'rename', 'create', 'show', 'delete', 'prune', 'config', 'export', 'import', 'cleanup-legacy-context-files', 'install', 'run-bundle', 'installed', 'graph', 'status', 'inspect', 'validate', 'diff', 'upgrade', 'adopt', 'apply', 'rebase' ) ),
	'datamachine agents active' => array( $cli_subcommands( 'Agents/ActiveCommand', 'ActiveCommand' ), array( 'get', 'set' ) ),
	'datamachine agents access' => array( $cli_subcommands( 'Agents/AccessCommand', 'AccessCommand' ), array( 'grant', 'grant-audience', 'revoke', 'revoke-audience', 'list' ) ),
	'datamachine agents token'  => array( $cli_subcommands( 'Agents/TokenCommand', 'TokenCommand' ), array( 'create', 'list', 'revoke' ) ),
	'datamachine external'      => array( $cli_subcommands( 'ExternalCommand', 'ExternalCommand' ), array( 'add', 'list', 'remove', 'show', 'test', 'connect', 'call' ) ),
	'datamachine chat-identity' => array( $cli_subcommands( 'ChatIdentityCommand', 'ChatIdentityCommand' ), array( 'link', 'unlink', 'list' ) ),
);
foreach ( $cli_expected as $cli_command => list( $cli_actual, $cli_names ) ) {
	assert_bundle_update( "{$cli_command} is registered natively", 1 === preg_match( "/'" . preg_quote( $cli_command, '/' ) . "'\\s*=>/", $bootstrap_source ) );
	assert_bundle_update( "{$cli_command} exposes exactly the expected subcommands", array() === array_diff( $cli_names, array_keys( $cli_actual ) ) && array() === array_diff( array_keys( $cli_actual ), $cli_names ) );
	foreach ( $cli_actual as $cli_name => $cli_doc ) {
		assert_bundle_update( "{$cli_command} {$cli_name} documents EXAMPLES", str_contains( $cli_doc, '## EXAMPLES' ) );
	}
}
assert_bundle_update( 'grant-audience routes through the registered ability', str_contains( $cli_sources['Agents/AccessCommand'], "AbilityRunner::execute(\n\t\t\t'datamachine/grant-agent-audience-access'" ) );

$failure_count = is_array( $GLOBALS['failures'] ?? null ) ? count( $GLOBALS['failures'] ) : 0;
if ( 0 !== $failure_count ) {
	echo "\nFAILED: " . $failure_count . " portable update assertions failed.\n";
	exit( 1 );
}

echo "\nAll {$passes} portable update assertions passed.\n";
