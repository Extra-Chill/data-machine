<?php
/**
 * Web Search Abilities
 *
 * Provider-neutral web search, exposed as the datamachine/web-search ability
 * (REST/MCP/CLI) and shared by the web_search agent tool. Pairs with
 * datamachine/web-fetch: search finds a page, fetch reads it.
 *
 * Providers register through the `datamachine_web_search_providers` filter
 * (see WebSearch\WebSearchProvider). Core ships Exa as the default provider.
 * Selection order:
 *
 * 1. An explicit `provider` input (must be registered and configured).
 * 2. The site's chosen provider (Agent > Tools > Web Search), if registered.
 * 3. The first configured provider, in registration order.
 *
 * With nothing configured the ability returns `web_search_not_configured`
 * with setup instructions for every registered provider.
 *
 * @package DataMachine\Abilities
 */

namespace DataMachine\Abilities;

use DataMachine\Abilities\WebSearch\ExaWebSearchProvider;
use DataMachine\Abilities\WebSearch\WebSearchConfig;
use DataMachine\Abilities\WebSearch\WebSearchProvider;

defined( 'ABSPATH' ) || exit;

class WebSearchAbilities {

	public const ABILITY         = 'datamachine/web-search';
	public const PROVIDER_FILTER = 'datamachine_web_search_providers';
	public const MAX_RESULTS     = 25;
	public const DEFAULT_RESULTS = 5;

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		AbilityRegistration::on_abilities_api_init( array( $this, 'register' ) );
		self::$registered = true;
	}

	/**
	 * Shared ability and tool input schema.
	 */
	public static function input_schema(): array {
		return array(
			'type'                 => 'object',
			'required'             => array( 'query' ),
			'properties'           => array(
				'query'                => array(
					'type'        => 'string',
					'description' => 'Search query.',
				),
				'num_results'          => array(
					'type'        => 'integer',
					'default'     => self::DEFAULT_RESULTS,
					'description' => 'Number of results, clamped to 1-25.',
				),
				'include_domains'      => array(
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'description' => 'Only return results from these domains.',
				),
				'exclude_domains'      => array(
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'description' => 'Never return results from these domains.',
				),
				'start_published_date' => array(
					'type'        => 'string',
					'description' => 'Earliest publication date (ISO date, e.g. 2026-01-01).',
				),
				'include_text'         => array(
					'type'        => 'boolean',
					'default'     => true,
					'description' => 'Include extracted page text with each result.',
				),
				'provider'             => array(
					'type'        => 'string',
					'description' => 'Optional provider id (e.g. "exa"). Defaults to the site\'s configured provider.',
				),
				'provider_options'     => array(
					'type'        => 'object',
					'description' => 'Optional provider-specific options, e.g. {"type": "neural"} for Exa.',
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Shared output schema.
	 */
	public static function output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'success'  => array( 'type' => 'boolean' ),
				'query'    => array( 'type' => 'string' ),
				'provider' => array( 'type' => 'string' ),
				'results'  => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'title'          => array( 'type' => 'string' ),
							'url'            => array( 'type' => 'string' ),
							'published_date' => array( 'type' => 'string' ),
							'author'         => array( 'type' => 'string' ),
							'snippet'        => array( 'type' => 'string' ),
							'text'           => array( 'type' => 'string' ),
						),
					),
				),
			),
		);
	}

	/**
	 * Register datamachine/web-search.
	 */
	public function register(): void {
		wp_register_ability(
			self::ABILITY,
			array(
				'label'               => __( 'Web Search', 'data-machine' ),
				'description'         => __( 'Search the web and get up to 25 results (title, URL, publication date, author, snippet and optional text). Use it to find a page when you do not have a URL yet; read a result with datamachine/web-fetch. Returns web_search_not_configured with setup instructions if no search provider is configured.', 'data-machine' ),
				'category'            => 'datamachine-content',
				'input_schema'        => self::input_schema(),
				'output_schema'       => self::output_schema(),
				'execute_callback'    => array( self::class, 'execute' ),
				'permission_callback' => array( self::class, 'can_search' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'   => true,
						'idempotent' => true,
					),
				),
			)
		);
	}

	/**
	 * Permission callback: anyone who can draft content.
	 */
	public static function can_search(): bool {
		return PermissionHelper::can( 'web_search' );
	}

	/**
	 * Registered providers keyed by id, in registration order.
	 *
	 * @return array<string, WebSearchProvider>
	 */
	public static function providers(): array {
		$default = new ExaWebSearchProvider();

		/**
		 * Filter the available web search providers.
		 *
		 * Add a WebSearchProvider instance to offer another backend (Brave,
		 * Tavily, a host-supplied provider). Keys are ignored; providers are
		 * keyed by get_id(), so returning one with an existing id replaces it.
		 *
		 * @since 0.233.0
		 *
		 * @param WebSearchProvider[] $providers Providers keyed by id.
		 */
		$filtered = apply_filters( self::PROVIDER_FILTER, array( $default->get_id() => $default ) );

		$providers = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $provider ) {
			if ( $provider instanceof WebSearchProvider && '' !== $provider->get_id() ) {
				$providers[ $provider->get_id() ] = $provider;
			}
		}

		return $providers;
	}

	/**
	 * Whether any registered provider is configured.
	 */
	public static function is_configured(): bool {
		foreach ( self::providers() as $id => $provider ) {
			if ( $provider->is_configured( WebSearchConfig::provider_config( $id ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pick the provider for a request.
	 *
	 * @param string $requested Explicit provider id, or ''.
	 * @return WebSearchProvider|\WP_Error
	 */
	public static function select_provider( string $requested = '' ) {
		$providers = self::providers();
		$requested = strtolower( trim( $requested ) );

		if ( '' !== $requested ) {
			if ( ! isset( $providers[ $requested ] ) ) {
				return new \WP_Error(
					'web_search_unknown_provider',
					sprintf( 'Unknown web search provider "%s". Available providers: %s.', $requested, implode( ', ', array_keys( $providers ) ) ?: 'none' ),
					array( 'status' => 400 )
				);
			}
			return self::configured_or_error( $providers[ $requested ] );
		}

		$selected = WebSearchConfig::selected_provider();
		if ( '' !== $selected && isset( $providers[ $selected ] ) ) {
			return self::configured_or_error( $providers[ $selected ] );
		}

		foreach ( $providers as $id => $provider ) {
			if ( $provider->is_configured( WebSearchConfig::provider_config( $id ) ) ) {
				return $provider;
			}
		}

		return self::not_configured_error( $providers );
	}

	/**
	 * Ability execute callback.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public static function execute( array $input ) {
		$query = sanitize_text_field( (string) ( $input['query'] ?? '' ) );
		if ( '' === $query ) {
			return new \WP_Error( 'web_search_query_required', 'A search query is required.', array( 'status' => 400 ) );
		}

		$provider = self::select_provider( (string) ( $input['provider'] ?? '' ) );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}

		$normalized = array(
			'query'                => $query,
			'num_results'          => max( 1, min( self::MAX_RESULTS, (int) ( $input['num_results'] ?? self::DEFAULT_RESULTS ) ) ),
			'include_domains'      => self::string_list( $input['include_domains'] ?? array() ),
			'exclude_domains'      => self::string_list( $input['exclude_domains'] ?? array() ),
			'start_published_date' => sanitize_text_field( (string) ( $input['start_published_date'] ?? '' ) ),
			'include_text'         => (bool) ( $input['include_text'] ?? true ),
			'provider_options'     => is_array( $input['provider_options'] ?? null ) ? $input['provider_options'] : array(),
		);

		$rows = $provider->search( $normalized, WebSearchConfig::provider_config( $provider->get_id() ) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		if ( ! is_array( $rows ) ) {
			return new \WP_Error( 'web_search_failed', sprintf( '%s returned an unreadable response.', $provider->get_label() ), array( 'status' => 502 ) );
		}

		$results = array();
		foreach ( $rows as $row ) {
			$row    = (array) $row;
			$result = array(
				'title'          => (string) ( $row['title'] ?? '' ),
				'url'            => (string) ( $row['url'] ?? '' ),
				'published_date' => (string) ( $row['published_date'] ?? '' ),
				'author'         => (string) ( $row['author'] ?? '' ),
				'snippet'        => (string) ( $row['snippet'] ?? '' ),
			);
			if ( $normalized['include_text'] && isset( $row['text'] ) ) {
				$result['text'] = (string) $row['text'];
			}
			$results[] = $result;
		}

		return array(
			'success'  => true,
			'query'    => $query,
			'provider' => $provider->get_id(),
			'results'  => $results,
		);
	}

	/**
	 * @param WebSearchProvider $provider Candidate.
	 * @return WebSearchProvider|\WP_Error
	 */
	private static function configured_or_error( WebSearchProvider $provider ) {
		if ( $provider->is_configured( WebSearchConfig::provider_config( $provider->get_id() ) ) ) {
			return $provider;
		}
		return self::not_configured_error( array( $provider->get_id() => $provider ), $provider );
	}

	/**
	 * @param array<string, WebSearchProvider> $providers Providers to describe.
	 * @param WebSearchProvider|null           $wanted    The specific provider that is missing config.
	 */
	private static function not_configured_error( array $providers, ?WebSearchProvider $wanted = null ): \WP_Error {
		$setup = array();
		foreach ( $providers as $id => $provider ) {
			$setup[ $id ] = $provider->get_setup_instructions();
		}

		$intro = null === $wanted
			? 'Web search is not configured on this site. An administrator needs to configure a search provider.'
			: sprintf( 'The %s web search provider is not configured on this site.', $wanted->get_label() );

		$message = empty( $setup )
			? $intro . ' No web search providers are registered.'
			: $intro . ' ' . implode( ' ', $setup );

		return new \WP_Error(
			'web_search_not_configured',
			$message,
			array(
				'status'    => 503,
				'providers' => array_keys( $providers ),
				'setup'     => $setup,
			)
		);
	}

	/**
	 * @param mixed $value Raw list.
	 * @return string[]
	 */
	private static function string_list( $value ): array {
		$list = array();
		foreach ( (array) $value as $item ) {
			if ( is_scalar( $item ) ) {
				$item = sanitize_text_field( (string) $item );
				if ( '' !== $item ) {
					$list[] = $item;
				}
			}
		}
		return $list;
	}
}
