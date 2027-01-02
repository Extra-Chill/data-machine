<?php
/**
 * Deprecated datamachine/exa-search alias.
 *
 * Exa search moved into Data Machine core as the default provider of
 * datamachine/web-search (#4335). This alias keeps existing REST, MCP and
 * agent callers working for one release by calling the core ability with
 * `provider: exa`. Use datamachine/web-search instead.
 *
 * @package DataMachineBusiness\Abilities\Search
 */

namespace DataMachineBusiness\Abilities\Search;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\WebSearchAbilities;

defined( 'ABSPATH' ) || exit;

class ExaSearchAbility {

	public const ABILITY     = 'datamachine/exa-search';
	public const PROVIDER    = 'exa';
	public const MAX_RESULTS = 25;

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}
		AbilityRegistration::on_abilities_api_init( array( $this, 'register' ) );
		self::$registered = true;
	}

	/** Legacy input schema: core's contract plus Exa's `type`. */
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
					'default'     => 5,
					'description' => 'Number of results, clamped to 1-25.',
				),
				'type'                 => array(
					'type'    => 'string',
					'enum'    => array( 'auto', 'neural', 'keyword', 'fast' ),
					'default' => 'auto',
				),
				'include_domains'      => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'exclude_domains'      => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'start_published_date' => array(
					'type'        => 'string',
					'description' => 'Earliest publication date (ISO date).',
				),
				'include_text'         => array(
					'type'    => 'boolean',
					'default' => true,
				),
			),
			'additionalProperties' => false,
		);
	}

	public function register(): void {
		if ( ! self::core_available() ) {
			return;
		}

		wp_register_ability(
			self::ABILITY,
			array(
				'label'               => __( 'Exa Search (deprecated)', 'data-machine-business' ),
				'description'         => __( 'Deprecated: use datamachine/web-search. Searches the web with Exa through core web search (provider "exa") and returns the same results.', 'data-machine-business' ),
				'category'            => 'datamachine-content',
				'input_schema'        => self::input_schema(),
				'output_schema'       => WebSearchAbilities::output_schema(),
				'execute_callback'    => array( self::class, 'execute' ),
				'permission_callback' => array( self::class, 'can_search' ),
				'meta'                => array(
					'show_in_rest' => true,
					'deprecated'   => array(
						'replacement' => WebSearchAbilities::ABILITY,
						'provider'    => self::PROVIDER,
					),
					'annotations'  => array(
						'readonly'   => false,
						'idempotent' => true,
					),
				),
			)
		);
	}

	public static function can_search(): bool {
		return self::core_available() && WebSearchAbilities::can_search();
	}

	/**
	 * Map legacy input to datamachine/web-search with provider "exa".
	 *
	 * @param array $input Legacy input.
	 */
	public static function to_web_search_input( array $input ): array {
		$mapped = array_intersect_key(
			$input,
			array_flip( array( 'query', 'num_results', 'include_domains', 'exclude_domains', 'start_published_date', 'include_text' ) )
		);

		$mapped['provider'] = self::PROVIDER;
		if ( isset( $input['type'] ) ) {
			$mapped['provider_options'] = array( 'type' => (string) $input['type'] );
		}

		return $mapped;
	}

	/**
	 * Run the search through core.
	 *
	 * @param array $input Legacy input.
	 * @return array|\WP_Error
	 */
	public static function execute( array $input ) {
		if ( ! self::core_available() ) {
			return new \WP_Error(
				'exa_search_unavailable',
				'Exa search now lives in Data Machine core (datamachine/web-search). Update Data Machine to use it.',
				array( 'status' => 503 )
			);
		}

		return WebSearchAbilities::execute( self::to_web_search_input( $input ) );
	}

	private static function core_available(): bool {
		return class_exists( WebSearchAbilities::class );
	}
}
