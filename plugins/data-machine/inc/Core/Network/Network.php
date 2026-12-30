<?php
/**
 * Whether the sites of a multisite network belong together.
 *
 * On some networks one team runs every site. On others each site is a different customer's. Data
 * Machine can't tell, so a network administrator says which it is. Until then the sites are
 * separate: whoever administers one of them reaches its own agents, connected accounts and
 * automations, and nobody else's. Network administrators are never limited.
 *
 * @package DataMachine\Core\Network
 */

namespace DataMachine\Core\Network;

defined( 'ABSPATH' ) || exit;

final class Network {

	/** Network option a network administrator sets. */
	public const OPTION = 'datamachine_sites_work_together';

	/** Whether this is a network whose sites belong together. */
	public static function sites_work_together(): bool {
		/**
		 * Filters whether the sites of this network belong together: whether they share agents and
		 * connected accounts, and whoever manages several of them can work on each from any of them.
		 *
		 * @param bool $together What the network administrator set. Off by default.
		 */
		return self::exists() && true === apply_filters( 'datamachine_sites_work_together', (bool) get_site_option( self::OPTION, false ) );
	}

	/** Whether this is a network whose sites have to be kept apart. False without a network. */
	public static function sites_are_separate(): bool {
		return self::exists() && ! self::sites_work_together();
	}

	private static function exists(): bool {
		return function_exists( 'is_multisite' ) && is_multisite();
	}
}
