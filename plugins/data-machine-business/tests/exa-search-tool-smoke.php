<?php
/** Run: php tests/exa-search-tool-smoke.php */
/**
 * Deprecated exa_search tool alias: opt-in only, no config handlers of its
 * own, delegates to core web search. No WordPress or network required.
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['exa_options']   = array();
	$GLOBALS['exa_abilities'] = array();
	class WP_Error {
		public function __construct( private $code, private $message, private $data = null ) {}
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function __( $text ) { return $text; }
	function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
	function wp_json_encode( $value ) { return json_encode( $value ); }
	function get_site_option( $key, $default = false ) { return $GLOBALS['exa_options'][ $key ] ?? $default; }
	function update_site_option( $key, $value ) { $GLOBALS['exa_options'][ $key ] = $value; return true; }
	function apply_filters( $hook, $value ) { return $value; }
	function wp_register_ability( $name, $definition ) { $GLOBALS['exa_abilities'][ $name ] = $definition; }
	function exa_check( $condition, $message ) {
		if ( ! $condition ) {
			fwrite( STDERR, "FAIL: {$message}\n" );
			exit( 1 );
		}
	}
}
namespace DataMachine\Abilities {
	class PermissionHelper {
		public static function can( $action ) { return true; }
	}
	class AbilityRegistration {
		public static function on_abilities_api_init( $callback ) { call_user_func( $callback ); }
	}
}
namespace DataMachine\Core {
	class HttpClient {
		public static function post( $url, $options = array() ) { throw new \RuntimeException( 'Network must not be used' ); }
	}
}
namespace DataMachine\Engine\AI\Tools {
	class BaseTool {
		public $configuration_id = null;
		public $registration;
		protected function registerConfigurationHandlers( $id ) { $this->configuration_id = $id; }
		protected function registerTool( ...$args ) { $this->registration = $args; }
	}
}
namespace {
	$core = dirname( __DIR__, 2 ) . '/data-machine/inc/Abilities';
	require $core . '/WebSearch/WebSearchProvider.php';
	require $core . '/WebSearch/ExaWebSearchProvider.php';
	require $core . '/WebSearch/WebSearchConfig.php';
	require $core . '/WebSearchAbilities.php';
	require dirname( __DIR__ ) . '/inc/Abilities/Search/ExaSearchAbility.php';
	require dirname( __DIR__ ) . '/inc/Tools/ExaSearch.php';

	use DataMachine\Abilities\WebSearch\ExaWebSearchProvider;
	use DataMachineBusiness\Abilities\Search\ExaSearchAbility;
	use DataMachineBusiness\Tools\ExaSearch;

	$tool = new ExaSearch();
	exa_check( null === $tool->configuration_id, 'config moved to core web_search' );
	exa_check( 'exa_search' === $tool->registration[0] && array( 'pipeline' ) === $tool->registration[2], 'tool id and modes' );
	exa_check( true === $tool->registration[3]['requires_opt_in'], 'alias tool is opt-in only' );
	exa_check( 'datamachine/exa-search' === $tool->registration[3]['ability'], 'alias tool gated by the alias ability' );
	$definition = $tool->getToolDefinition();
	exa_check( ExaSearch::class === $definition['class'] && 'handle_tool_call' === $definition['method'] && false === $definition['requires_config'], 'tool definition' );
	exa_check( ExaSearchAbility::input_schema() === $definition['parameters'], 'schema shared with alias ability' );
	exa_check( str_contains( $definition['description'], 'Deprecated' ), 'description marks deprecation' );

	$r = $tool->handle_tool_call( array( 'query' => 'test' ) );
	exa_check( ! $r['success'] && str_contains( $r['error'], 'not configured' ) && 'exa_search' === $r['tool_name'], 'not-configured error propagated' );

	$GLOBALS['exa_options']['datamachine_search_config'] = array( 'web_search' => array( 'providers' => array( 'exa' => array( 'api_key' => 'KEY' ) ) ) );
	ExaWebSearchProvider::$http_post = static fn() => array( 'success' => true, 'data' => '{"results":[{"title":"Delegated"}]}' );
	$r = $tool->handle_tool_call( array( 'query' => 'test' ) );
	exa_check( $r['success'] && 'exa_search' === $r['tool_name'] && 'Delegated' === $r['data']['results'][0]['title'] && 'exa' === $r['data']['provider'], 'delegated result' );

	$providers = file_get_contents( dirname( __DIR__ ) . '/inc/Bootstrap/ProviderModules.php' );
	exa_check( str_contains( $providers, 'new \\DataMachineBusiness\\Tools\\ExaSearch()' ), 'provider instantiates tool' );
	echo "Exa Search tool alias smoke passed.\n";
}
