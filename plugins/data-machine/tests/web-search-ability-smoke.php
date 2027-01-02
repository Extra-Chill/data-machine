<?php
/**
 * Smoke test: datamachine/web-search provider seam, selection,
 * not-configured path, Exa provider mapping, tool config and migration of
 * the legacy data-machine-business exa_search key.
 *
 * Run with: php tests/web-search-ability-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['ws_options']   = array();
	$GLOBALS['ws_writes']    = 0;
	$GLOBALS['ws_filters']   = array();
	$GLOBALS['ws_abilities'] = array();
	$GLOBALS['ws_can']       = array();

	class WP_Error {
		public function __construct( private $code = '', private $message = '', private $data = null ) {}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function __( $text ) {
		return $text;
	}
	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- stub.
	}
	function wp_json_encode( $value ) {
		return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- stub.
	}
	function get_site_option( $key, $fallback = false ) {
		return $GLOBALS['ws_options'][ $key ] ?? $fallback;
	}
	function update_site_option( $key, $value ) {
		++$GLOBALS['ws_writes'];
		$GLOBALS['ws_options'][ $key ] = $value;
		return true;
	}
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['ws_filters'][ $hook ][] = array( $callback, $args );
		return true;
	}
	function apply_filters( $hook, $value, ...$rest ) {
		foreach ( $GLOBALS['ws_filters'][ $hook ] ?? array() as $entry ) {
			$value = call_user_func_array( $entry[0], array_slice( array_merge( array( $value ), $rest ), 0, $entry[1] ) );
		}
		return $value;
	}
	function wp_register_ability( $name, $definition ) {
		$GLOBALS['ws_abilities'][ $name ] = $definition;
	}

	$GLOBALS['ws_failures'] = 0;
	$GLOBALS['ws_passes']   = 0;
	function ws_check( $condition, $message ) {
		if ( $condition ) {
			++$GLOBALS['ws_passes'];
			return;
		}
		++$GLOBALS['ws_failures'];
		fwrite( STDERR, "FAIL: {$message}\n" );
	}
}

namespace DataMachine\Abilities {
	class PermissionHelper {
		public static function is_limited_to_site(): bool {
			return false;
		}
		public static function can( $action ) {
			return in_array( $action, $GLOBALS['ws_can'], true );
		}
	}
	class AbilityRegistration {
		public static function on_abilities_api_init( $callback ) {
			call_user_func( $callback );
		}
	}
}

namespace DataMachine\Core {
	class HttpClient {
		public static function post( $url, $options = array() ) {
			throw new \RuntimeException( 'real HTTP must not be used in the smoke test' );
		}
	}
}

namespace DataMachine\Engine\AI\Tools {
	abstract class BaseTool {
		public $registration = array();
		public $config_tool_id = '';
		protected function registerTool( ...$args ) {
			$this->registration = $args;
		}
		protected function registerConfigurationHandlers( $tool_id ) {
			$this->config_tool_id = $tool_id;
		}
	}
}

namespace {
	require dirname( __DIR__ ) . '/inc/Abilities/WebSearch/WebSearchProvider.php';
	require dirname( __DIR__ ) . '/inc/Abilities/WebSearch/ExaWebSearchProvider.php';
	require dirname( __DIR__ ) . '/inc/Abilities/WebSearch/WebSearchConfig.php';
	require dirname( __DIR__ ) . '/inc/Abilities/WebSearchAbilities.php';
	require dirname( __DIR__ ) . '/inc/Engine/AI/Tools/Global/WebSearch.php';
}

namespace WsTest {
	use DataMachine\Abilities\WebSearch\WebSearchProvider;

	/** Configurable fake provider. */
	class FakeProvider implements WebSearchProvider {
		public array $calls = array();
		public function __construct( private string $id, private string $label = 'Fake' ) {}
		public function get_id(): string {
			return $this->id;
		}
		public function get_label(): string {
			return $this->label;
		}
		public function get_config_fields(): array {
			return array( 'token' => array( 'type' => 'password', 'label' => 'Token' ) );
		}
		public function is_configured( array $config ): bool {
			return ! empty( $config['token'] );
		}
		public function get_setup_instructions(): string {
			return "{$this->label}: set {$this->id}_token.";
		}
		public function search( array $input, array $config ) {
			$this->calls[] = array( $input, $config );
			return array(
				array(
					'title' => $this->id . ' result',
					'url'   => 'https://' . $this->id . '.example/',
					'text'  => 'full text',
					'extra' => 'dropped',
				),
			);
		}
	}
}

namespace {
	$root = dirname( __DIR__ );

	use DataMachine\Abilities\WebSearch\ExaWebSearchProvider as Exa;
	use DataMachine\Abilities\WebSearch\WebSearchConfig as Config;
	use DataMachine\Abilities\WebSearchAbilities as W;
	use DataMachine\Engine\AI\Tools\Global\WebSearch as Tool;
	use WsTest\FakeProvider;

	$reset = static function ( array $config = array() ) {
		$GLOBALS['ws_options'] = array( Config::OPTION => $config );
		$GLOBALS['ws_writes']  = 0;
		unset( $GLOBALS['ws_filters'][ W::PROVIDER_FILTER ] );
	};
	$exa_http = array();
	Exa::$http_post = static function ( $url, $options ) use ( &$exa_http ) {
		$exa_http[] = array( $url, $options, json_decode( $options['body'], true ) );
		return array(
			'success'     => true,
			'status_code' => 200,
			'data'        => json_encode(
				array(
					'results' => array(
						array( 'title' => 'Title', 'url' => 'https://example.com', 'publishedDate' => '2026-01-01', 'author' => 'Author', 'text' => "Extract  with\n spaces", 'id' => 'ignored' ),
						array( 'title' => 'Partial' ),
					),
				)
			),
		);
	};

	/* Registration and permission. */
	new W();
	new W();
	$definition = $GLOBALS['ws_abilities']['datamachine/web-search'] ?? array();
	ws_check( 'Web Search' === ( $definition['label'] ?? '' ) && true === $definition['meta']['show_in_rest'], 'ability registered for REST/MCP' );
	ws_check( false === $definition['meta']['annotations']['readonly'], 'paid search is not readonly' );
	ws_check( array( 'query' ) === $definition['input_schema']['required'], 'query is required' );
	foreach ( array( 'query', 'num_results', 'include_domains', 'exclude_domains', 'start_published_date', 'include_text', 'provider', 'provider_options' ) as $key ) {
		ws_check( isset( $definition['input_schema']['properties'][ $key ] ), "input schema has {$key}" );
	}
	foreach ( array( 'title', 'url', 'published_date', 'author', 'snippet', 'text' ) as $key ) {
		ws_check( isset( $definition['output_schema']['properties']['results']['items']['properties'][ $key ] ), "output schema has {$key}" );
	}
	ws_check( ! W::can_search(), 'no web_search permission denies' );
	$GLOBALS['ws_can'] = array( 'web_search' );
	ws_check( W::can_search(), 'web_search permission allows' );
	$helper = (string) file_get_contents( $root . '/inc/Abilities/PermissionHelper.php' );
	ws_check( 1 === preg_match( "/'web_search'\s*=>\s*'edit_posts'/", $helper ), 'PermissionHelper maps web_search to edit_posts' );

	/* Exa is the default provider. */
	$reset();
	ws_check( array( 'exa' ) === array_keys( W::providers() ), 'Exa is the only default provider' );
	ws_check( ! W::is_configured(), 'unconfigured by default' );

	/* Not-configured path: no HTTP, clear guidance. */
	$r = W::execute( array( 'query' => 'test' ) );
	ws_check( is_wp_error( $r ) && 'web_search_not_configured' === $r->get_error_code(), 'not configured error code' );
	ws_check( is_wp_error( $r ) && 503 === $r->get_error_data()['status'], 'not configured is 503' );
	ws_check( is_wp_error( $r ) && array( 'exa' ) === $r->get_error_data()['providers'], 'not configured lists providers' );
	foreach ( array( 'Exa API key', 'Data Machine > Agent > Tools > Web Search', 'datamachine/save-tool-config', 'web_search', 'exa_api_key' ) as $guidance ) {
		ws_check( is_wp_error( $r ) && str_contains( $r->get_error_message(), $guidance ), "setup guidance mentions {$guidance}" );
	}
	ws_check( 0 === count( $exa_http ), 'no HTTP without config' );
	ws_check( 'web_search_query_required' === W::execute( array( 'query' => '  ' ) )->get_error_code(), 'empty query rejected' );

	/* No providers at all still returns not-configured, not a fatal. */
	add_filter( W::PROVIDER_FILTER, static fn() => array( 'junk', new \stdClass() ) );
	$r = W::execute( array( 'query' => 'x' ) );
	ws_check( is_wp_error( $r ) && 'web_search_not_configured' === $r->get_error_code() && str_contains( $r->get_error_message(), 'No web search providers' ), 'zero providers -> not configured' );
	$reset();

	/* Exa request mapping and normalization. */
	$reset( array( 'web_search' => array( 'providers' => array( 'exa' => array( 'api_key' => 'KEY' ) ) ) ) );
	ws_check( W::is_configured(), 'configured with exa key' );
	$r = W::execute( array( 'query' => '  test  ' ) );
	$seen = end( $exa_http );
	ws_check( 'https://api.exa.ai/search' === $seen[0], 'Exa endpoint' );
	ws_check( 'KEY' === $seen[1]['headers']['x-api-key'], 'Exa key header' );
	ws_check( array( 'query' => 'test', 'numResults' => 5, 'type' => 'auto', 'contents' => array( 'text' => array( 'maxCharacters' => 2000 ) ) ) === $seen[2], 'default Exa body' );
	ws_check( ! is_wp_error( $r ) && true === $r['success'] && 'exa' === $r['provider'] && 'test' === $r['query'], 'result summary names provider' );
	ws_check(
		array(
			'title'          => 'Title',
			'url'            => 'https://example.com',
			'published_date' => '2026-01-01',
			'author'         => 'Author',
			'snippet'        => 'Extract with spaces',
			'text'           => "Extract  with\n spaces",
		) === $r['results'][0],
		'normalized row with snippet and text'
	);
	ws_check( '' === $r['results'][1]['author'] && '' === $r['results'][1]['snippet'] && ! isset( $r['results'][1]['text'] ), 'missing fields default' );

	$r = W::execute(
		array(
			'query'                => 'test',
			'num_results'          => 100,
			'include_domains'      => array( 'example.com', '' ),
			'exclude_domains'      => array( 'spam.com' ),
			'start_published_date' => '2025-01-01',
			'include_text'         => false,
			'provider_options'     => array( 'type' => 'neural' ),
		)
	);
	$seen = end( $exa_http );
	ws_check( 25 === $seen[2]['numResults'] && 'neural' === $seen[2]['type'], 'upper clamp and Exa type option' );
	ws_check( array( 'example.com' ) === $seen[2]['includeDomains'] && array( 'spam.com' ) === $seen[2]['excludeDomains'] && '2025-01-01' === $seen[2]['startPublishedDate'], 'filters mapped' );
	ws_check( ! isset( $seen[2]['contents'] ) && ! isset( $r['results'][0]['text'] ), 'text disabled' );
	W::execute( array( 'query' => 'x', 'num_results' => -3 ) );
	ws_check( 1 === end( $exa_http )[2]['numResults'], 'lower clamp' );
	ws_check( 'web_search_invalid_option' === W::execute( array( 'query' => 'x', 'provider_options' => array( 'type' => 'bogus' ) ) )->get_error_code(), 'invalid Exa type' );

	$failures = array(
		'transport failure'   => array( null, false, '', 'web_search_failed', true ),
		'invalid key'         => array( 401, false, '{"error":"Invalid API key"}', 'web_search_failed', false ),
		'credits exhausted'   => array( 402, false, '{"error":"You have exceeded your credits limit"}', 'web_search_quota_exceeded', false ),
		'tagged budget error' => array( 403, false, '{"tag":"TEAM_BUDGET_EXCEEDED","error":"Budget exceeded"}', 'web_search_quota_exceeded', false ),
		'rate limit'          => array( 429, true, '{"message":"Rate limit exceeded"}', 'web_search_rate_limited', true ),
		'server error'        => array( 500, false, '{"error":"Server error"}', 'web_search_failed', true ),
		'invalid JSON'        => array( 200, true, 'not json', 'web_search_failed', false ),
		'invalid results'     => array( 200, true, '{"results":null}', 'web_search_failed', false ),
	);
	$saved = Exa::$http_post;
	foreach ( $failures as $label => list( $status, $success, $body, $code, $retryable ) ) {
		Exa::$http_post = static fn() => array(
			'success'     => $success,
			'status_code' => $status,
			'data'        => $body,
		);
		$r = W::execute( array( 'query' => 'x' ) );
		ws_check( is_wp_error( $r ) && $code === $r->get_error_code(), "{$label}: error code" );
		ws_check(
			is_wp_error( $r ) && array(
				'status'          => 502,
				'upstream_status' => $status,
				'provider'        => 'exa',
				'retryable'       => $retryable,
			) === $r->get_error_data(),
			"{$label}: error metadata"
		);
	}
	Exa::$http_post = $saved;

	/* Provider selection. */
	$fake  = new FakeProvider( 'fake', 'Fake' );
	$other = new FakeProvider( 'other', 'Other' );
	$with_fakes = static function () use ( $fake, $other ) {
		add_filter(
			W::PROVIDER_FILTER,
			static function ( $providers ) use ( $fake, $other ) {
				$providers[] = $fake;
				$providers[] = $other;
				return $providers;
			}
		);
	};

	// Only one configured provider -> auto-selected even though Exa is first.
	$reset( array( 'web_search' => array( 'providers' => array( 'other' => array( 'token' => 'T' ) ) ) ) );
	$with_fakes();
	ws_check( array( 'exa', 'fake', 'other' ) === array_keys( W::providers() ), 'filter adds providers in order' );
	$r = W::execute( array( 'query' => 'q' ) );
	ws_check( ! is_wp_error( $r ) && 'other' === $r['provider'], 'single configured provider auto-selected' );
	ws_check( array( 'token' => 'T' ) === $other->calls[0][1], 'provider receives its own config' );
	ws_check( 'q' === $other->calls[0][0]['query'] && 5 === $other->calls[0][0]['num_results'] && true === $other->calls[0][0]['include_text'], 'provider receives normalized input' );
	ws_check( ! isset( $r['results'][0]['extra'] ) && 'full text' === $r['results'][0]['text'], 'core normalizes provider rows' );

	// Several configured, none selected -> first in registration order.
	$reset(
		array(
			'web_search' => array(
				'providers' => array(
					'exa'   => array( 'api_key' => 'KEY' ),
					'other' => array( 'token' => 'T' ),
				),
			),
		)
	);
	$with_fakes();
	ws_check( 'exa' === W::execute( array( 'query' => 'q' ) )['provider'], 'first configured provider wins without a selection' );

	// Site selection beats registration order.
	$GLOBALS['ws_options'][ Config::OPTION ]['web_search']['provider'] = 'other';
	ws_check( 'other' === W::execute( array( 'query' => 'q' ) )['provider'], 'site-selected provider used' );

	// Explicit input beats site selection.
	ws_check( 'exa' === W::execute( array( 'query' => 'q', 'provider' => 'EXA' ) )['provider'], 'explicit provider input wins (case-insensitive)' );

	// Selected but unconfigured -> not configured for that provider, no fallback.
	$GLOBALS['ws_options'][ Config::OPTION ]['web_search']['provider'] = 'fake';
	$r = W::execute( array( 'query' => 'q' ) );
	ws_check( is_wp_error( $r ) && 'web_search_not_configured' === $r->get_error_code() && str_contains( $r->get_error_message(), 'The Fake web search provider' ) && array( 'fake' ) === $r->get_error_data()['providers'], 'selected unconfigured provider reports itself' );

	// Selected provider no longer registered -> auto-select.
	$GLOBALS['ws_options'][ Config::OPTION ]['web_search']['provider'] = 'removed';
	ws_check( 'exa' === W::execute( array( 'query' => 'q' ) )['provider'], 'unregistered selection falls back to auto' );

	// Unknown explicit provider.
	$r = W::execute( array( 'query' => 'q', 'provider' => 'nope' ) );
	ws_check( is_wp_error( $r ) && 'web_search_unknown_provider' === $r->get_error_code() && str_contains( $r->get_error_message(), 'exa, fake, other' ), 'unknown provider lists available ones' );

	// Explicit unconfigured provider.
	$r = W::execute( array( 'query' => 'q', 'provider' => 'fake' ) );
	ws_check( is_wp_error( $r ) && 'web_search_not_configured' === $r->get_error_code(), 'explicit unconfigured provider -> not configured' );

	// A filter can replace Exa by id.
	$reset( array( 'web_search' => array( 'providers' => array( 'exa' => array( 'token' => 'T' ) ) ) ) );
	$replacement = new FakeProvider( 'exa', 'Hosted Exa' );
	add_filter( W::PROVIDER_FILTER, static fn( $providers ) => array( $replacement ) );
	ws_check( 'Hosted Exa' === W::providers()['exa']->get_label() && 'exa' === W::execute( array( 'query' => 'q' ) )['provider'] && 1 === count( $replacement->calls ), 'provider id replaces default' );

	/* Config migration from data-machine-business exa_search. */
	$reset(
		array(
			'exa_search'    => array( 'api_key' => ' LEGACY ' ),
			'google_search' => array( 'api_key' => 'G', 'search_engine_id' => 'CX' ),
		)
	);
	ws_check( W::is_configured(), 'legacy exa key makes web search configured' );
	$stored = $GLOBALS['ws_options'][ Config::OPTION ];
	ws_check( array( 'provider' => '', 'providers' => array( 'exa' => array( 'api_key' => 'LEGACY' ) ) ) === $stored['web_search'], 'legacy key migrated into providers.exa' );
	ws_check( array( 'api_key' => ' LEGACY ' ) === $stored['exa_search'], 'legacy entry kept for older business installs' );
	ws_check( array( 'api_key' => 'G', 'search_engine_id' => 'CX' ) === $stored['google_search'], 'google_search config untouched' );
	$writes = $GLOBALS['ws_writes'];
	Config::get();
	ws_check( $writes === $GLOBALS['ws_writes'], 'migration runs once' );
	W::execute( array( 'query' => 'migrated' ) );
	ws_check( 'LEGACY' === end( $exa_http )[1]['headers']['x-api-key'], 'migrated key is used for search' );

	// Once web_search exists, a cleared key is not resurrected from legacy.
	$GLOBALS['ws_options'][ Config::OPTION ]['web_search'] = array( 'provider' => '', 'providers' => array() );
	ws_check( ! W::is_configured(), 'cleared key stays cleared' );
	$reset( array( 'exa_search' => array( 'api_key' => '' ) ) );
	Config::get();
	ws_check( 0 === $GLOBALS['ws_writes'] && ! isset( $GLOBALS['ws_options'][ Config::OPTION ]['web_search'] ), 'empty legacy key is not migrated' );
	ws_check( null === Config::migrate_legacy( array() ), 'nothing to migrate returns null' );

	/* web_search tool: definition, config and delegation. */
	$reset();
	$tool = new Tool();
	ws_check( 'web_search' === $tool->config_tool_id && 'web_search' === $tool->registration[0], 'tool and config ids' );
	ws_check( array( 'pipeline' ) === $tool->registration[2] && 'datamachine/web-search' === $tool->registration[3]['ability'], 'tool is pipeline-visible and gated by the ability' );
	$tool_definition = $tool->getToolDefinition();
	ws_check( true === $tool_definition['requires_config'] && W::input_schema() === $tool_definition['parameters'] && 'handle_tool_call' === $tool_definition['method'], 'tool definition shares the ability schema' );
	ws_check( false === $tool->check_configuration( true, 'web_search' ) && true === $tool->check_configuration( true, 'other' ), 'configured check scoped to web_search' );

	$fields = $tool->get_config_fields( array(), 'web_search' );
	ws_check( array( 'provider', 'exa_api_key' ) === array_keys( $fields ) && 'password' === $fields['exa_api_key']['type'], 'config fields: provider + exa_api_key' );
	ws_check( array( 'x' ) === $tool->get_config_fields( array( 'x' ), 'google_search' ), 'other tool fields pass through' );

	$GLOBALS['ws_options'][ Config::OPTION ] = array( 'google_search' => array( 'api_key' => 'G' ) );
	ws_check( true === $tool->save_configuration( null, 'web_search', array( 'exa_api_key' => ' NEW ' ) )['success'], 'save exa key' );
	ws_check( array( 'provider' => '', 'exa_api_key' => 'NEW' ) === $tool->get_configuration( array(), 'web_search' ), 'flattened config' );
	ws_check( 'G' === $GLOBALS['ws_options'][ Config::OPTION ]['google_search']['api_key'], 'save preserves other search tools' );
	ws_check( $tool->check_configuration( false, 'web_search' ), 'configured after save' );
	$tool->save_configuration( null, 'web_search', array( 'exa_api_key' => 'NEW0****************1234', 'provider' => 'auto' ) );
	ws_check( 'NEW' === Config::provider_config( 'exa' )['api_key'], 'masked secret keeps stored value' );
	$tool->save_configuration( null, 'web_search', array( 'provider' => 'exa' ) );
	ws_check( 'exa' === Config::selected_provider() && 'NEW' === Config::provider_config( 'exa' )['api_key'], 'partial save keeps other fields' );
	$bad = $tool->save_configuration( null, 'web_search', array( 'provider' => 'bing' ) );
	ws_check( is_wp_error( $bad ) && 'tool_config_invalid' === $bad->get_error_code() && 'exa' === Config::selected_provider(), 'unknown provider rejected' );
	$tool->save_configuration( null, 'web_search', array( 'exa_api_key' => '' ) );
	ws_check( ! $tool->check_configuration( true, 'web_search' ), 'empty value clears key' );
	ws_check( 'passthrough' === $tool->save_configuration( 'passthrough', 'google_search', array() ), 'other tool saves pass through' );

	$r = $tool->handle_tool_call( array( 'query' => 'q' ) );
	ws_check( false === $r['success'] && 'web_search' === $r['tool_name'] && str_contains( $r['error'], 'not configured' ), 'tool surfaces not-configured error' );
	$tool->save_configuration( null, 'web_search', array( 'exa_api_key' => 'KEY' ) );
	$r = $tool->handle_tool_call( array( 'query' => 'q' ) );
	ws_check( true === $r['success'] && 'Title' === $r['data']['results'][0]['title'] && str_contains( $r['data']['message'], 'Found 2 results' ), 'tool delegates to the ability' );

	/* Bootstrap wiring. */
	$abilities = (string) file_get_contents( $root . '/inc/Core/Bootstrap/AbilityServiceProvider.php' );
	$runtime   = (string) file_get_contents( $root . '/inc/Core/Bootstrap/RuntimeServiceProvider.php' );
	ws_check( str_contains( $abilities, 'new \\DataMachine\\Abilities\\WebSearchAbilities();' ), 'ability registered at bootstrap' );
	ws_check( str_contains( $runtime, 'new \\DataMachine\\Engine\\AI\\Tools\\Global\\WebSearch();' ), 'tool registered at bootstrap' );

	if ( $GLOBALS['ws_failures'] ) {
		fwrite( STDERR, "{$GLOBALS['ws_failures']} web search assertions failed.\n" );
		exit( 1 );
	}
	echo "Web search smoke passed ({$GLOBALS['ws_passes']} assertions).\n";
}
