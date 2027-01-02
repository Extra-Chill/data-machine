<?php
/**
 * WP-CLI commands for the built-in conversation session stores.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * Manage Agents API conversation sessions.
 */
final class WP_Agent_Sessions_CLI_Command {

	/**
	 * Search conversation messages for the current user. Select the user with --user.
	 *
	 * ## OPTIONS
	 *
	 * <query>
	 * : Text to search for. Quote queries containing spaces.
	 *
	 * [--agent=<slug>]
	 * : Only search sessions for this agent.
	 *
	 * [--context=<context>]
	 * : Only search sessions in this context.
	 *
	 * [--limit=<number>]
	 * : Number of hits to return (1–100, default 20).
	 *
	 * [--offset=<number>]
	 * : Skip this many hits (default 0).
	 *
	 * ## EXAMPLES
	 *
	 *     wp agents sessions search 'release planning' --user=alice
	 *
	 * @param array<int,string>         $args       Positional arguments.
	 * @param array<string,string|bool> $assoc_args Command options.
	 */
	public function search( array $args, array $assoc_args ): void {
		$input = array( 'query' => $args[0] ?? '' );
		foreach ( array( 'agent', 'context', 'limit', 'offset' ) as $option ) {
			if ( isset( $assoc_args[ $option ] ) ) {
				$input[ $option ] = $assoc_args[ $option ];
			}
		}
		if ( ! agents_conversation_sessions_permission( $input ) ) {
			\WP_CLI::error( 'Cannot search conversation sessions. Select an authorized user with --user.' );
		}
		$result = agents_search_conversation_sessions( $input );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		$json = wp_json_encode( $result['hits'] );
		if ( false === $json ) {
			\WP_CLI::error( 'Could not encode search results as JSON.' );
		}
		\WP_CLI::log( $json );
	}

	/**
	 * Move one batch of legacy table transcripts into message rows.
	 *
	 * Optional manual drain of the same queue as WP-Cron. Repeat until the
	 * command reports completion; chat can continue during migration.
	 *
	 * ## OPTIONS
	 *
	 * [--batch-size=<number>]
	 * : Maximum sessions to copy in this invocation (1–100). Defaults to 20.
	 *
	 * @param array<int,string>         $args       Positional arguments.
	 * @param array<string,string|bool> $assoc_args Command options.
	 */
	public function migrate_messages( array $args, array $assoc_args ): void {
		unset( $args );
		if ( 'table' !== agents_api_default_conversation_store_backend() ) {
			\WP_CLI::error( 'Select the table conversation store before migrating its messages.' );
		}
		$result = ( new WP_Agent_Table_Conversation_Store() )->migrate_legacy_transcripts( max( 1, (int) ( $assoc_args['batch-size'] ?? WP_Agent_Table_Conversation_Store::MIGRATION_BATCH_SIZE ) ) );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		\WP_CLI::log( sprintf( 'Migrated sessions: %d; remaining: %d', $result['migrated'], $result['remaining'] ) );
		\WP_CLI::success( $result['complete'] ? 'Message migration complete.' : 'Batch complete; repeat this command to continue.' );
	}

	/**
	 * Move sessions from one built-in backend to another.
	 *
	 * Copies every `agents_api_session` post into the sessions table, verifies
	 * each copy by reading it back, then deletes the post. Safe to re-run:
	 * sessions already copied are skipped. Sites also migrate on their own, a batch
	 * per request; this runs everything in one pass. Runs only when the table store is
	 * the site's active conversation store, so the copied sessions stay readable.
	 *
	 * ## OPTIONS
	 *
	 * --from=<backend>
	 * : Source backend.
	 * ---
	 * options:
	 *   - posts
	 * ---
	 *
	 * --to=<backend>
	 * : Destination backend.
	 * ---
	 * options:
	 *   - table
	 * ---
	 *
	 * [--dry-run]
	 * : Report what would be copied without writing anything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp agents sessions migrate --from=posts --to=table --dry-run
	 *     wp agents sessions migrate --from=posts --to=table
	 *
	 * @param array<int,string>          $args       Positional arguments.
	 * @param array<string,string|bool> $assoc_args Associative arguments.
	 */
	public function migrate( array $args, array $assoc_args ): void {
		unset( $args );
		$from    = (string) ( $assoc_args['from'] ?? '' );
		$to      = (string) ( $assoc_args['to'] ?? '' );
		$dry_run = ! empty( $assoc_args['dry-run'] );

		if ( 'posts' !== $from || 'table' !== $to ) {
			\WP_CLI::error( 'Only --from=posts --to=table is supported.' );
		}

		$active = apply_filters( 'wp_agent_conversation_store', null, array() );
		if ( ! $active instanceof WP_Agent_Table_Conversation_Store ) {
			\WP_CLI::error( "The table store is not this site's active conversation store; select it with the agents_api_enable_default_conversation_store filter ('table') before migrating." );
		}

		$target = new WP_Agent_Table_Conversation_Store();
		if ( ! $dry_run && ! $target->maybe_install_schema() ) {
			\WP_CLI::error( sprintf( 'Could not create the %s table.', $target->table_name() ) );
		}
		if ( $dry_run && ! $target->table_exists() ) {
			$target = null;
		}

		$source = new WP_Agent_Cpt_Conversation_Store();
		if ( null === $target ) {
			// Nothing has been copied yet, so every session post would be copied.
			$count = count( $source->session_post_ids() );
			\WP_CLI::log( sprintf( 'Found: %d', $count ) );
			\WP_CLI::log( sprintf( 'Would copy: %d', $count ) );
			\WP_CLI::success( 'Dry run complete; nothing was written.' );
			return;
		}

		$result = ( new WP_Agent_Conversation_Store_Migrator( $source, $target ) )->migrate_posts_to_table( $dry_run );

		foreach ( $result['errors'] as $error ) {
			\WP_CLI::warning( $error );
		}

		\WP_CLI::log( sprintf( 'Found: %d', $result['found'] ) );
		\WP_CLI::log( sprintf( '%s: %d', $dry_run ? 'Would copy' : 'Copied', $result['copied'] ) );
		\WP_CLI::log( sprintf( 'Skipped (already copied): %d', $result['skipped'] ) );
		\WP_CLI::log( sprintf( 'Deleted posts: %d', $result['deleted'] ) );
		\WP_CLI::log( sprintf( 'Failed: %d', $result['failed'] ) );

		if ( ! $dry_run && 0 === $result['failed'] ) {
			update_option( WP_Agent_Table_Conversation_Store::MIGRATION_OPTION, 'done', true );
		}

		if ( $result['failed'] > 0 ) {
			\WP_CLI::error( sprintf( '%d session(s) could not be migrated and were left in place.', $result['failed'] ) );
		}

		\WP_CLI::success( $dry_run ? 'Dry run complete; nothing was written.' : 'Migration complete.' );
	}
}
