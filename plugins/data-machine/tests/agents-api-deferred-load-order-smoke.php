<?php
/**
 * Boot the real plugin with the deferred Agents API bundle.
 *
 * @package DataMachine\Tests
 */

// WordPress accepts callback names before their classes have been loaded.
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
	$GLOBALS['__agents_api_smoke_actions'][ $hook ][ $priority ][] = $callback;
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
	$GLOBALS['__agents_api_smoke_filters'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
}

require_once __DIR__ . '/agents-api-smoke-helpers.php';
define( 'WPINC', 'wp-includes' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
$GLOBALS['wpdb'] = (object) array( 'prefix' => 'wp_', 'base_prefix' => 'wp_' );

function plugin_dir_path( string $file ): string {
	return dirname( $file ) . '/';
}
function plugin_dir_url( string $file ): string {
	return 'https://example.test/plugins/' . basename( dirname( $file ) ) . '/';
}
function plugin_basename( string $file ): string {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}
function sanitize_key( string $value ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) );
}
function get_option( $option, $default = false ) {
	return $default;
}
function is_multisite(): bool {
	return false;
}
function register_activation_hook( $file, $callback ): void {}
function register_deactivation_hook( $file, $callback ): void {}
function has_filter( $hook, $callback = false ) {
	foreach ( $GLOBALS['__agents_api_smoke_filters'][ $hook ] ?? array() as $priority => $callbacks ) {
		foreach ( $callbacks as $registered ) {
			if ( false === $callback || $callback === $registered[0] ) {
				return $priority;
			}
		}
	}
	return false;
}

$guard = static function ( string $class ): void {
	if ( str_starts_with( $class, 'WP_Agent' ) || ( str_starts_with( $class, 'AgentsAPI\\' ) && 'AgentsAPI\\Bootstrap\\Versions' !== $class ) ) {
		throw new RuntimeException( 'Premature Agents API autoload: ' . $class );
	}
};
spl_autoload_register( $guard );
add_action( 'agents_api_loaded', static function () use ( $guard ): void {
	spl_autoload_unregister( $guard );
}, -100 );

require dirname( __DIR__ ) . '/data-machine.php';

if ( defined( 'AGENTS_API_LOADED' ) || function_exists( 'wp_get_agent' ) || isset( $datamachine_agents_api_load_state ) ) {
	throw new RuntimeException( 'The bootstrap must only register the copy during plugin inclusion.' );
}

// Skip Action Scheduler and schema maintenance; exercise Data Machine's runtime.
foreach ( $GLOBALS['__agents_api_smoke_actions']['plugins_loaded'] as $priority => $callbacks ) {
	foreach ( $callbacks as $key => $callback ) {
		if ( 5 === $priority || ( is_array( $callback ) && 'ActionScheduler_Versions' === $callback[0] ) ) {
			unset( $GLOBALS['__agents_api_smoke_actions']['plugins_loaded'][ $priority ][ $key ] );
		}
	}
}
datamachine_request_full_runtime( 'load-order smoke' );
do_action( 'plugins_loaded' );

if ( ! did_action( 'agents_api_loaded' ) || ! function_exists( 'wp_get_agent' ) || get_file_data( dirname( __DIR__ ) . '/vendor/wordpress/agents-api/agents-api.php', array( 'version' => 'Version' ) )['version'] !== AGENTS_API_VERSION
	|| 'bundled' !== $datamachine_agents_api_load_state['loaded'] || null !== $datamachine_agents_api_load_state['warning']
	|| ! has_filter( 'rest_request_before_callbacks' )
	|| ! has_filter( 'agents_api_runtime_tool_declarations', array( \DataMachine\Engine\AI\Tools\AgentSkillTool::class, 'declarations' ) )
	|| ! \DataMachine\Engine\AI\MemoryFileRegistry::is_registered( 'SITE.md' )
	|| ! ( apply_filters( 'wp_agent_access_store', null ) instanceof WP_Agent_Access_Store )
	|| ! ( apply_filters( 'wp_agent_identity_store', null ) instanceof \AgentsAPI\Core\Identity\WP_Agent_Identity_Store ) ) {
	throw new RuntimeException( 'Data Machine did not finish integrating with the selected Agents API runtime.' );
}

echo "Deferred Agents API load order smoke passed.\n";
