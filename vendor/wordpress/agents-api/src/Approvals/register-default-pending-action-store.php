<?php
/**
 * Registers the built-in pending action store and resolver.
 *
 * Both run last, so a host's own always wins, even when its callback only adds
 * one if none exists. Turn them off with:
 *
 *     add_filter(
 *         'agents_api_enable_default_store',
 *         static fn( $enabled, $name ) => 'approvals' === $name ? false : $enabled,
 *         10,
 *         2
 *     );
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Approvals;

defined( 'ABSPATH' ) || exit;

add_filter(
	'wp_agent_pending_action_store',
	static function ( $store ) {
		if ( $store instanceof WP_Agent_Pending_Action_Store || ! ( $GLOBALS['wpdb'] ?? null ) instanceof \wpdb ) {
			return $store;
		}
		/**
		 * Filters whether Agents API provides a built-in store when the host has none.
		 *
		 * @param bool   $enabled Whether to provide it. Default true.
		 * @param string $name    Store name, such as 'approvals'.
		 */
		return apply_filters( 'agents_api_enable_default_store', true, 'approvals' ) ? new WP_Agent_Table_Pending_Action_Store() : $store;
	},
	PHP_INT_MAX
);

add_filter(
	'wp_agent_pending_action_resolver',
	static function ( $resolver ) {
		if ( $resolver instanceof WP_Agent_Pending_Action_Resolver ) {
			return $resolver;
		}
		// A host with its own store also brings the resolver for it.
		$store = agents_get_pending_action_store();
		return $store instanceof WP_Agent_Table_Pending_Action_Store ? new WP_Agent_Default_Pending_Action_Resolver( $store ) : $resolver;
	},
	PHP_INT_MAX
);
