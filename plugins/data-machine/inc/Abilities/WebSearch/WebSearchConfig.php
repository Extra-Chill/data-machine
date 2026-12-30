<?php
/**
 * Site configuration storage for datamachine/web-search.
 *
 * Stored in the shared `datamachine_search_config` site option under the
 * `web_search` key:
 *
 *     array(
 *         'provider'  => '',                         // '' = auto-select.
 *         'providers' => array( 'exa' => array( 'api_key' => '...' ) ),
 *     )
 *
 * The first read migrates the legacy data-machine-business `exa_search`
 * entry (`array( 'api_key' => '...' )`) into `providers.exa`. The legacy
 * entry is copied, not deleted, so a site still running an older
 * data-machine-business keeps searching until that plugin is updated.
 *
 * @package DataMachine\Abilities\WebSearch
 */

namespace DataMachine\Abilities\WebSearch;

defined( 'ABSPATH' ) || exit;

class WebSearchConfig {

	public const OPTION     = 'datamachine_search_config';
	public const KEY        = 'web_search';
	public const LEGACY_EXA = 'exa_search';

	/**
	 * Full web search configuration, migrating legacy storage on first read.
	 *
	 * @return array{provider:string,providers:array<string,array>}
	 */
	public static function get(): array {
		$stored = get_site_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		if ( ! isset( $stored[ self::KEY ] ) ) {
			$migrated = self::migrate_legacy( $stored );
			if ( null !== $migrated ) {
				$stored[ self::KEY ] = $migrated;
				update_site_option( self::OPTION, $stored );
			}
		}

		return self::normalize( $stored[ self::KEY ] ?? array() );
	}

	/**
	 * Persist the web search configuration without touching other search
	 * tools that share the option (e.g. google_search).
	 *
	 * @param array $config Configuration in get() shape.
	 * @return bool Whether the stored value now matches.
	 */
	public static function save( array $config ): bool {
		$stored = get_site_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$config = self::normalize( $config );

		if ( isset( $stored[ self::KEY ] ) && $stored[ self::KEY ] === $config ) {
			return true;
		}

		if ( \DataMachine\Abilities\PermissionHelper::is_limited_to_site() ) {
			return false;
		}

		$stored[ self::KEY ] = $config;
		return (bool) update_site_option( self::OPTION, $stored );
	}

	/**
	 * Stored configuration for one provider.
	 *
	 * @param string $provider_id Provider id.
	 */
	public static function provider_config( string $provider_id ): array {
		$config = self::get();
		return (array) ( $config['providers'][ $provider_id ] ?? array() );
	}

	/**
	 * Site-selected provider id, or '' for auto-select.
	 */
	public static function selected_provider(): string {
		return self::get()['provider'];
	}

	/**
	 * Build the web_search entry from legacy storage.
	 *
	 * @param array $stored Whole `datamachine_search_config` value.
	 * @return array|null New web_search entry, or null when there is nothing to migrate.
	 */
	public static function migrate_legacy( array $stored ): ?array {
		$legacy_key = trim( (string) ( $stored[ self::LEGACY_EXA ]['api_key'] ?? '' ) );
		if ( '' === $legacy_key ) {
			return null;
		}

		return array(
			'provider'  => '',
			'providers' => array(
				ExaWebSearchProvider::ID => array( 'api_key' => $legacy_key ),
			),
		);
	}

	/**
	 * @param mixed $config Raw stored value.
	 * @return array{provider:string,providers:array<string,array>}
	 */
	private static function normalize( $config ): array {
		$config    = is_array( $config ) ? $config : array();
		$providers = array();
		foreach ( (array) ( $config['providers'] ?? array() ) as $id => $values ) {
			if ( is_string( $id ) && is_array( $values ) ) {
				$providers[ $id ] = $values;
			}
		}

		return array(
			'provider'  => is_string( $config['provider'] ?? null ) ? $config['provider'] : '',
			'providers' => $providers,
		);
	}
}
