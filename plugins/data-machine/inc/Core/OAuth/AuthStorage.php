<?php
/**
 * Where connected accounts are kept.
 *
 * The sites of a network share them when they belong together, and otherwise each has its own. The
 * main site keeps using the network's, which is where accounts connected before are.
 *
 * @package DataMachine\Core\OAuth
 */

namespace DataMachine\Core\OAuth;

use DataMachine\Core\Network\Network;

defined( 'ABSPATH' ) || exit;

final class AuthStorage {

	public const OPTION = 'datamachine_auth_data';

	/** @return array<string,mixed> Accounts by provider. */
	public static function read(): array {
		$data = self::is_own() ? get_option( self::OPTION, array() ) : get_site_option( self::OPTION, array() );
		return is_array( $data ) ? $data : array();
	}

	/** @param array<string,mixed> $data Accounts by provider. */
	public static function write( array $data ): bool {
		return self::is_own() ? update_option( self::OPTION, $data, false ) : update_site_option( self::OPTION, $data );
	}

	/** Discard what this process has cached, such as before changing it under a lock. */
	public static function forget_cached(): void {
		if ( is_multisite() && ! self::is_own() ) {
			$network_id = get_current_network_id();
			wp_cache_delete( $network_id . ':' . self::OPTION, 'site-options' );
			wp_cache_delete( "$network_id:notoptions", 'site-options' );
			return;
		}
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** Whether this site has accounts of its own. */
	private static function is_own(): bool {
		return Network::sites_are_separate() && ! is_main_site();
	}
}
