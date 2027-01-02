<?php
/**
 * Registration for the built-in conversation stores.
 *
 * A site with agents saves their conversations in the table store unless the
 * host supplies its own store. One filter picks another store or none:
 *
 *     // wp_posts + wp_postmeta (the `agents_api_session` post type).
 *     add_filter( 'agents_api_enable_default_conversation_store', fn() => 'posts' );
 *
 *     // Per-site `{$wpdb->prefix}agents_api_*` tables, even before any agent is registered.
 *     add_filter( 'agents_api_enable_default_conversation_store', fn() => 'table' );
 *
 *     // No built-in store.
 *     add_filter( 'agents_api_enable_default_conversation_store', '__return_false' );
 *
 * A selected store is a fallback on `wp_agent_conversation_store` at priority 5,
 * so a host store registered at the default priority always wins. The unselected
 * default runs last, so it also gives way to a host that only adds a store when
 * none exists. The post type is registered only for 'posts', and the schema is
 * installed only while the table store is in use. The
 * capability mapping for session posts always applies, so posts left by an earlier
 * 'posts' selection stay owner-scoped.
 *
 * Under 'table', session posts saved by the 'posts' backend move into the
 * table automatically, a batch per request, the way plugin schema upgrades
 * converge on first load after a deploy. `wp agents sessions migrate` runs the
 * same move in one pass.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * Built-in conversation store backend in use.
 *
 * @return string 'posts', 'table', or '' when no built-in store is in use.
 */
function agents_api_default_conversation_store_backend(): string {
	if ( ! function_exists( 'apply_filters' ) ) {
		return '';
	}
	$selected = agents_api_selected_conversation_store_backend( '' );
	if ( '' !== $selected || ! agents_api_site_has_agents() ) {
		return $selected;
	}
	// Nobody selected one, so the default applies unless the host has its own store.
	return apply_filters( 'wp_agent_conversation_store', null, array() ) instanceof WP_Agent_Table_Conversation_Store ? 'table' : '';
}

/**
 * Backend the site selected.
 *
 * @param string $fallback Backend when the site selects nothing.
 * @return string 'posts', 'table', or ''.
 */
function agents_api_selected_conversation_store_backend( string $fallback ): string {
	/**
	 * Filters which built-in conversation store the site uses.
	 *
	 * @param mixed $backend 'posts', 'table', or any other value for none.
	 */
	$selected = apply_filters( 'agents_api_enable_default_conversation_store', $fallback );
	return in_array( $selected, array( 'posts', 'table' ), true ) ? $selected : '';
}

/**
 * Whether any agent is registered on this site.
 *
 * @return bool
 */
function agents_api_site_has_agents(): bool {
	if ( ! class_exists( 'WP_Agents_Registry' ) || ! did_action( 'init' ) ) {
		return false;
	}
	$registry = \WP_Agents_Registry::get_instance();
	return null !== $registry && array() !== $registry->get_all_registered();
}

/**
 * Whether a built-in default conversation store is enabled.
 *
 * @return bool
 */
function agents_api_default_conversation_store_enabled(): bool {
	return '' !== agents_api_default_conversation_store_backend();
}

/**
 * Move one batch of `agents_api_session` posts into the active table store.
 *
 * Gated by an autoloaded option: once nothing is left it holds 'done' and each
 * request pays one option read. Otherwise it holds the last processed post ID,
 * so posts that fail to migrate are skipped and left in place for
 * `wp agents sessions migrate` instead of being retried on every request.
 * Runs only while the table store is the active conversation store.
 *
 * @param int $limit Posts per batch.
 */
function agents_api_migrate_conversation_session_posts( int $limit = WP_Agent_Table_Conversation_Store::MIGRATION_BATCH_SIZE ): void {
	if ( function_exists( 'wp_installing' ) && wp_installing() ) {
		return;
	}
	$state = get_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION, '0' );
	if ( 'done' === $state ) {
		return;
	}
	$target = apply_filters( 'wp_agent_conversation_store', null, array() );
	if ( ! $target instanceof WP_Agent_Table_Conversation_Store ) {
		return;
	}

	$result = ( new WP_Agent_Conversation_Store_Migrator( new WP_Agent_Cpt_Conversation_Store(), $target ) )
		->migrate_posts_to_table( false, is_numeric( $state ) ? (int) $state : 0, $limit );

	update_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION, $result['found'] < $limit ? 'done' : (string) $result['last_id'], true );
}

/**
 * Install the table store's schemas and schedule its legacy transcript migration.
 */
function agents_api_install_conversation_tables(): void {
	$table_store = new WP_Agent_Table_Conversation_Store();
	if ( $table_store->maybe_install_schema() ) {
		( new WP_Agent_Channel_Store() )->maybe_install_schema();
		$table_store->schedule_legacy_transcript_migration();
	}
}

if ( function_exists( 'add_action' ) ) {
	add_action(
		'init',
		static function (): void {
			$backend = agents_api_selected_conversation_store_backend( '' );
			if ( 'posts' === $backend ) {
				WP_Agent_Cpt_Conversation_Store::register_post_type();
			} elseif ( 'table' === $backend ) {
				agents_api_install_conversation_tables();
			}
		},
		5
	);
	// Agents are registered at priority 10; before that, nothing says the site has any.
	add_action(
		'init',
		static function (): void {
			if ( 'table' === agents_api_default_conversation_store_backend() ) {
				agents_api_install_conversation_tables();
			}
		},
		15
	);
	add_action(
		'init',
		static function (): void {
			if ( 'table' === agents_api_default_conversation_store_backend() ) {
				agents_api_migrate_conversation_session_posts();
			}
		},
		20
	);
	add_action(
		'agents_api_migrate_session_messages',
		static function (): void {
			if ( 'table' !== agents_api_default_conversation_store_backend() || ! WP_Agent_Table_Conversation_Store::owns_legacy_transcript_migration() ) {
				return;
			}
			$store = new WP_Agent_Table_Conversation_Store();
			$store->migrate_legacy_transcripts( WP_Agent_Table_Conversation_Store::MIGRATION_BATCH_SIZE );
			$store->schedule_legacy_transcript_migration();
		}
	);
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'map_meta_cap', array( WP_Agent_Cpt_Conversation_Store::class, 'map_meta_cap' ), 10, 4 );
	add_filter(
		'wp_agent_conversation_store',
		static function ( $store ) {
			if ( $store instanceof WP_Agent_Conversation_Store ) {
				return $store;
			}
			$backend = agents_api_selected_conversation_store_backend( '' );
			if ( 'posts' === $backend ) {
				return new WP_Agent_Cpt_Conversation_Store();
			}
			if ( 'table' === $backend ) {
				$table_store = new WP_Agent_Table_Conversation_Store();
				return $table_store->maybe_install_schema() ? $table_store : $store;
			}
			return $store;
		},
		5
	);
	// Without a database there is nowhere to keep conversations.
	add_filter(
		'wp_agent_conversation_store',
		static function ( $store ) {
			if ( $store instanceof WP_Agent_Conversation_Store || ! ( $GLOBALS['wpdb'] ?? null ) instanceof \wpdb || ! agents_api_site_has_agents() || 'table' !== agents_api_selected_conversation_store_backend( 'table' ) ) {
				return $store;
			}
			$table_store = new WP_Agent_Table_Conversation_Store();
			return $table_store->maybe_install_schema() ? $table_store : $store;
		},
		PHP_INT_MAX
	);
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
	\WP_CLI::add_command( 'agents sessions', WP_Agent_Sessions_CLI_Command::class );
	\WP_CLI::add_command( 'agents channels', WP_Agent_Channels_CLI_Command::class );
	\WP_CLI::add_command( 'agents members', WP_Agent_Members_CLI_Command::class );
}
