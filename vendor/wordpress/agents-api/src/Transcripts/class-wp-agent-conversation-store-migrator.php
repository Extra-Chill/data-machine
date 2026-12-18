<?php
/**
 * Copies conversation sessions between the built-in default store backends.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * Moves `agents_api_session` posts into the sessions table.
 *
 * Each post is copied with its session id, owner, workspace, metadata,
 * transcript, title, context, provider continuity and timestamps, read back
 * from the table and compared field by field, and only then deleted. The table
 * row records the source post ID, so a re-run skips sessions that were already
 * copied (and finishes deleting their posts if a previous run stopped early).
 */
final class WP_Agent_Conversation_Store_Migrator {

	public function __construct(
		private WP_Agent_Cpt_Conversation_Store $source,
		private WP_Agent_Table_Conversation_Store $target
	) {}

	/**
	 * Run the posts-to-table migration.
	 *
	 * @param bool $dry_run  When true, count what would happen and write nothing.
	 * @param int  $after_id Only migrate posts with a greater ID.
	 * @param int  $limit    Maximum posts to process; 0 for all.
	 * @return array{found:int,copied:int,skipped:int,deleted:int,failed:int,last_id:int,errors:array<int,string>}
	 */
	public function migrate_posts_to_table( bool $dry_run = false, int $after_id = 0, int $limit = 0 ): array {
		$result = array(
			'last_id' => $after_id,
			'found'   => 0,
			'copied'  => 0,
			'skipped' => 0,
			'deleted' => 0,
			'failed'  => 0,
			'errors'  => array(),
		);

		foreach ( $this->source->session_post_ids( $after_id, $limit ) as $post_id ) {
			++$result['found'];
			$result['last_id'] = $post_id;

			$export = $this->source->export_session_post( $post_id );
			if ( null === $export ) {
				++$result['failed'];
				$result['errors'][] = sprintf( 'Post %d has no session id; left in place.', $post_id );
				continue;
			}
			$session    = $export['session'];
			$session_id = is_string( $session['session_id'] ?? null ) ? $session['session_id'] : '';

			$existing = $this->target->get_session_by_source_post_id( $post_id );
			if ( null !== $existing ) {
				++$result['skipped'];
				if ( $dry_run ) {
					continue;
				}
				if ( ! self::same_session( $session, $existing ) ) {
					++$result['failed'];
					$result['errors'][] = sprintf( 'Post %d was already copied but the table row differs; post left in place.', $post_id );
					continue;
				}
				$this->delete_post( $post_id, $result );
				continue;
			}

			if ( null !== $this->target->get_session( $session_id ) ) {
				++$result['failed'];
				$result['errors'][] = sprintf( 'Session %s from post %d already exists in the table from another source; post left in place.', $session_id, $post_id );
				continue;
			}

			if ( $dry_run ) {
				++$result['copied'];
				continue;
			}

			if ( ! $this->target->import_session( $session, $export['raw_messages'], $export['token_id'], $post_id ) ) {
				++$result['failed'];
				$result['errors'][] = sprintf( 'Post %d could not be written to the table; post left in place.', $post_id );
				continue;
			}

			$copy = $this->target->get_session( $session_id );
			if ( null === $copy || ! self::same_session( $session, $copy ) ) {
				// Remove the unverified copy so a re-run retries this post.
				$this->target->delete_session( $session_id );
				++$result['failed'];
				$result['errors'][] = sprintf( 'Post %d did not read back identically from the table; post left in place.', $post_id );
				continue;
			}

			++$result['copied'];
			$this->delete_post( $post_id, $result );
		}

		return $result;
	}

	/**
	 * Delete a migrated post, recording the outcome.
	 *
	 * @param int                                                                                           $post_id Post ID.
	 * @param array{found:int,copied:int,skipped:int,deleted:int,failed:int,last_id:int,errors:array<int,string>} $result  Running result.
	 */
	private function delete_post( int $post_id, array &$result ): void {
		$deleted = wp_delete_post( $post_id, true );
		if ( false === $deleted || null === $deleted ) {
			++$result['failed'];
			$result['errors'][] = sprintf( 'Post %d was copied but could not be deleted; a re-run will retry.', $post_id );
			return;
		}
		++$result['deleted'];
	}

	/**
	 * Whether two session arrays carry the same data, ignoring key order.
	 *
	 * @param array<string,mixed> $expected Source session.
	 * @param array<string,mixed> $actual   Copied session.
	 */
	private static function same_session( array $expected, array $actual ): bool {
		if ( is_array( $expected['messages'] ?? null ) && is_array( $actual['messages'] ?? null ) ) {
			foreach ( $expected['messages'] as $index => $message ) {
				$copied = $actual['messages'][ $index ] ?? null;
				if ( is_array( $message ) && is_array( $copied ) && ( ! is_string( $message['id'] ?? null ) || '' === $message['id'] ) ) {
					// The table adds identity to a previously unkeyed item.
					if ( array_key_exists( 'id', $message ) ) {
						$copied['id'] = $message['id'];
					} else {
						unset( $copied['id'] );
					}
					$actual['messages'][ $index ] = $copied;
				}
			}
		}
		ksort( $expected );
		ksort( $actual );
		return $expected === $actual;
	}
}
