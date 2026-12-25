<?php
/** Run: php tests/exa-search-ability-smoke.php */
/**
 * Deprecated datamachine/exa-search alias parity with core
 * datamachine/web-search (provider "exa"). Loads the in-tree core web search
 * classes; no WordPress or network required.
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['exa_options']   = array();
	$GLOBALS['exa_can']       = array();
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
		public static function can( $action ) { return in_array( $action, $GLOBALS['exa_can'], true ); }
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
namespace {
	$core = dirname( __DIR__, 2 ) . '/data-machine/inc/Abilities';
	require $core . '/WebSearch/WebSearchProvider.php';
	require $core . '/WebSearch/ExaWebSearchProvider.php';
	require $core . '/WebSearch/WebSearchConfig.php';
	require $core . '/WebSearchAbilities.php';
	require dirname( __DIR__ ) . '/inc/Abilities/Search/ExaSearchAbility.php';

	use DataMachine\Abilities\WebSearch\ExaWebSearchProvider;
	use DataMachine\Abilities\WebSearchAbilities as Core;
	use DataMachineBusiness\Abilities\Search\ExaSearchAbility as E;

	/* The business copy of the Exa client is gone. */
	$alias_source = file_get_contents( dirname( __DIR__ ) . '/inc/Abilities/Search/ExaSearchAbility.php' );
	exa_check( ! str_contains( $alias_source, 'api.exa.ai' ) && ! str_contains( $alias_source, 'HttpClient' ), 'alias has no HTTP client of its own' );

	/* Registration: deprecated alias pointing at core. */
	new E();
	new E();
	$definition = $GLOBALS['exa_abilities']['datamachine/exa-search'] ?? array();
	exa_check( str_contains( $definition['label'] ?? '', 'deprecated' ) && $definition['meta']['show_in_rest'], 'alias registered as deprecated' );
	exa_check( 'datamachine/web-search' === $definition['meta']['deprecated']['replacement'] && 'exa' === $definition['meta']['deprecated']['provider'], 'alias names its replacement' );
	exa_check( Core::output_schema() === $definition['output_schema'], 'alias shares core output schema' );
	exa_check( array( 'query' ) === $definition['input_schema']['required'] && isset( $definition['input_schema']['properties']['type'] ), 'legacy input schema kept' );

	/* Permission parity. */
	exa_check( ! E::can_search() && ! Core::can_search(), 'denied without web_search' );
	$GLOBALS['exa_can'] = array( 'web_search' );
	exa_check( E::can_search() && Core::can_search(), 'allowed with web_search' );

	/* Input mapping. */
	exa_check(
		array( 'query' => 'q', 'num_results' => 3, 'provider' => 'exa', 'provider_options' => array( 'type' => 'neural' ) )
			=== E::to_web_search_input( array( 'query' => 'q', 'num_results' => 3, 'type' => 'neural', 'bogus' => 1 ) ),
		'legacy input maps to provider exa + provider_options.type'
	);

	/* Not-configured parity. */
	$alias = E::execute( array( 'query' => 'test' ) );
	$core  = Core::execute( array( 'query' => 'test', 'provider' => 'exa' ) );
	exa_check( is_wp_error( $alias ) && 'web_search_not_configured' === $alias->get_error_code(), 'alias returns core not-configured error' );
	exa_check( $core->get_error_message() === $alias->get_error_message() && $core->get_error_data() === $alias->get_error_data(), 'not-configured parity' );

	/* Result parity, with the key stored the legacy business way. */
	$GLOBALS['exa_options']['datamachine_search_config'] = array( 'exa_search' => array( 'api_key' => 'KEY' ) );
	$bodies = array();
	ExaWebSearchProvider::$http_post = static function ( $url, $options ) use ( &$bodies ) {
		$bodies[] = array( $url, $options );
		return array(
			'success'     => true,
			'status_code' => 200,
			'data'        => json_encode( array( 'results' => array(
				array( 'title' => 'Title', 'url' => 'https://example.com', 'publishedDate' => '2026-01-01', 'author' => 'Author', 'text' => 'Extract' ),
				array( 'title' => 'Partial' ),
			) ) ),
		);
	};
	$cases = array(
		array( 'query' => '  test  ' ),
		array(
			'query' => 'test', 'num_results' => 100, 'type' => 'neural',
			'include_domains' => array( 'example.com' ), 'exclude_domains' => array( 'spam.com' ),
			'start_published_date' => '2025-01-01', 'include_text' => false,
		),
		array( 'query' => 'x', 'num_results' => -5, 'type' => 'keyword' ),
		array( 'query' => 'x', 'type' => 'invalid' ),
		array( 'query' => ' ' ),
	);
	foreach ( $cases as $i => $legacy ) {
		$bodies = array();
		$alias  = E::execute( $legacy );
		$alias_http = $bodies;
		$bodies = array();
		$core   = Core::execute( E::to_web_search_input( $legacy ) );
		exa_check( $core == $alias && $alias_http === $bodies, "alias parity case {$i}" );
	}
	exa_check( ! is_wp_error( E::execute( $cases[0] ) ), 'legacy-stored key works through the alias' );
	$r = E::execute( $cases[0] );
	exa_check( 'exa' === $r['provider'] && 'Title' === $r['results'][0]['title'] && 'Extract' === $r['results'][0]['text'], 'alias returns core results' );
	$bodies = array();
	E::execute( $cases[1] );
	$sent = json_decode( $bodies[0][1]['body'] ?? '{}', true );
	exa_check( 'neural' === $sent['type'] && 25 === $sent['numResults'], 'legacy type reaches Exa' );
	exa_check( 'web_search_invalid_option' === E::execute( $cases[3] )->get_error_code(), 'invalid legacy type rejected by core' );

	$providers = file_get_contents( dirname( __DIR__ ) . '/inc/Bootstrap/ProviderModules.php' );
	exa_check( str_contains( $providers, 'new \\DataMachineBusiness\\Abilities\\Search\\ExaSearchAbility()' ) && str_contains( $providers, "'datamachine/exa-search', 'tool:exa_search'" ), 'provider registration' );
	echo "Exa Search alias smoke passed.\n";
}
