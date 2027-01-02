<?php
/**
 * Registration for the built-in access store.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Auth;

defined( 'ABSPATH' ) || exit;

// Runs last, so a host's store always wins, even when its callback only adds one if none exists.
add_filter(
	'wp_agent_access_store',
	static function ( $store ) {
		// Without a database there is nowhere to keep grants.
		if ( $store instanceof \WP_Agent_Access_Store || ! ( $GLOBALS['wpdb'] ?? null ) instanceof \wpdb ) {
			return $store;
		}

		/**
		 * Filter whether a built-in store is used when no host supplies one.
		 *
		 * @param bool   $enabled Whether to use the built-in store.
		 * @param string $name    Store name: 'access' for agent access grants.
		 */
		return apply_filters( 'agents_api_enable_default_store', true, 'access' ) ? new \WP_Agent_Table_Access_Store() : $store;
	},
	PHP_INT_MAX
);

// Grants go with the account even while another store is in use, so turning this one back on can't restore them.
$agents_api_delete_user_grants = static function ( int $user_id ): void {
	( new \WP_Agent_Table_Access_Store() )->delete_user_grants( $user_id );
};
add_action( 'deleted_user', $agents_api_delete_user_grants );
// WordPress switches to the site before this action.
add_action( 'remove_user_from_blog', $agents_api_delete_user_grants );
add_action(
	'wpmu_delete_user',
	static function ( int $user_id ): void {
		( new \WP_Agent_Table_Access_Store() )->delete_user_grants_on_network( $user_id );
	}
);
