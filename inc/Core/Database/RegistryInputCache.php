<?php
/**
 * Object-cache snapshots used to rebuild the request-local registries.
 *
 * @package DataMachine\Core\Database
 */

namespace DataMachine\Core\Database;

final class RegistryInputCache {

	private const GROUP = 'datamachine_registry_inputs';

	private static bool $bundle_transaction = false;

	/** Pause cache reads and fills on the connection importing a bundle. */
	public static function set_bundle_transaction( bool $active ): void {
		self::$bundle_transaction = $active;
	}

	private static function can_cache(): bool {
		return ! self::$bundle_transaction && ! TransactionScope::is_open();
	}

	private static function register_group(): void {
		// Agents are shared across sites. The full table name still isolates each site's flows.
		wp_cache_add_global_groups( array( self::GROUP ) );
	}

	public static function get( string $table ): mixed {
		if ( ! self::can_cache() ) {
			return false;
		}

		self::register_group();
		return wp_cache_get( $table, self::GROUP );
	}

	public static function set( string $table, array $rows ): void {
		if ( self::can_cache() ) {
			self::register_group();
			// Bound staleness if a concurrent reader refills with pre-write data.
			wp_cache_set( $table, $rows, self::GROUP, MINUTE_IN_SECONDS );
		}
	}

	public static function delete( string $table ): void {
		self::register_group();
		wp_cache_delete( $table, self::GROUP );
	}
}
