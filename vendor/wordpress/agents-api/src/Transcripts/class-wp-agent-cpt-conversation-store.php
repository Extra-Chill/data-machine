<?php
/**
 * Opt-in CPT-backed conversation transcript store + lock primitive.
 *
 * A WordPress-native default implementation of the conversation-session
 * contracts, backed by `wp_posts` + `wp_postmeta`. No custom tables.
 *
 * This store is dormant by default: it registers nothing unless a consumer
 * opts in via the `agents_api_enable_default_conversation_store` filter (see
 * register-default-conversation-store.php). It exists so small consumers and
 * experiments get durable sessions with a single switch, without owning
 * persistence infrastructure or installing a separate package. High-volume
 * products keep registering their own store through the
 * `wp_agent_conversation_store` filter and never enable this one.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Default WordPress-native conversation transcript store.
 *
 * Implements `WP_Agent_Principal_Conversation_Store` (and therefore
 * `WP_Agent_Conversation_Store`) plus `WP_Agent_Conversation_Lock`. Ownership
 * is keyed by `(owner_type, owner_key)` so non-user principals (audience/token)
 * are first-class; the int-user methods delegate to the `_for_owner` variants.
 * User-owned sessions also set `post_author` for WordPress author integration,
 * but the owner meta is the source of truth.
 *
 * Storage choices: messages JSON in `post_content` (encoded without `<`, `>`,
 * `&`, or quote characters so save-time KSES cannot alter it), ownership / workspace /
 * provider continuity / context in dedicated meta, title in `post_title`. List
 * and dedup queries use `WP_Query` + `meta_query`; the single-writer lock uses
 * an atomic `add_post_meta($unique=true)` fast path plus a compare-and-swap
 * `$wpdb->update()` slow path for expired-lock reclamation.
 */
final class WP_Agent_Cpt_Conversation_Store implements WP_Agent_Named_Conversation_Store, WP_Agent_Conversation_Lock, WP_Agent_Conversation_Summary_Store {

	public const POST_TYPE = 'agents_api_session';

	public const OWNER_TYPE_USER = 'user';

	private const META_SESSION_ID           = '_agents_api_session_id';
	private const META_WORKSPACE_TYPE       = '_agents_api_workspace_type';
	private const META_WORKSPACE_ID         = '_agents_api_workspace_id';
	private const META_OWNER_TYPE           = '_agents_api_owner_type';
	private const META_OWNER_KEY            = '_agents_api_owner_key';
	private const META_AGENT_SLUG           = '_agents_api_agent_slug';
	private const META_METADATA             = '_agents_api_metadata';
	private const META_PROVIDER             = '_agents_api_provider';
	private const META_MODEL                = '_agents_api_model';
	private const META_PROVIDER_RESPONSE_ID = '_agents_api_provider_response_id';
	private const META_CONTEXT              = '_agents_api_context';
	private const META_LAST_READ_AT         = '_agents_api_last_read_at';
	private const META_EXPIRES_AT           = '_agents_api_expires_at';
	private const META_LOCK                 = '_agents_api_lock';
	private const META_TOKEN_ID             = '_agents_api_token_id';
	private const META_SCOPE                = '_agents_api_scope';
	private const META_PARENT_SESSION_ID    = '_agents_api_parent_session_id';
	private const META_MESSAGE_COUNT        = '_agents_api_message_count';
	private const META_LAST_ACTIVITY        = '_agents_api_last_activity';

	/**
	 * Register the session post type.
	 *
	 * Sessions are not surfaced in wp-admin (`show_ui = false`) and have no
	 * front-end permalinks (`public = false`) because they are per-owner data,
	 * not site content — mirroring how `wp_block` is registered.
	 *
	 * Every primitive capability maps to `do_not_allow`: access goes through the
	 * session abilities, which authorize the session owner. The store itself
	 * calls the post functions directly and needs no capability.
	 */
	public static function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Agent Sessions', 'agents-api' ),
					'singular_name' => __( 'Agent Session', 'agents-api' ),
				),
				'public'              => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'rewrite'             => false,
				'has_archive'         => false,
				'supports'            => array( 'title', 'editor', 'author', 'custom-fields' ),
				'can_export'          => false,
				'capability_type'     => self::POST_TYPE,
				'map_meta_cap'        => true,
				'capabilities'        => array_fill_keys(
					array(
						'read',
						'create_posts',
						'edit_posts',
						'edit_others_posts',
						'edit_private_posts',
						'edit_published_posts',
						'publish_posts',
						'read_private_posts',
						'delete_posts',
						'delete_others_posts',
						'delete_private_posts',
						'delete_published_posts',
					),
					'do_not_allow'
				),
			)
		);
	}

	/**
	 * Keep post-level capabilities off session posts.
	 *
	 * Covers session posts that remain while the post type is not registered
	 * (another backend is active, or none), where core falls back to the ordinary
	 * post capabilities.
	 *
	 * @param string[] $caps    Primitive capabilities required so far.
	 * @param string   $cap     Requested capability.
	 * @param int      $user_id User ID being checked.
	 * @param mixed[]  $args    Additional arguments, post first.
	 * @return string[] Required primitive capabilities.
	 */
	public static function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		unset( $user_id );
		if ( ! in_array( $cap, array( 'read_post', 'read_page', 'edit_post', 'edit_page', 'delete_post', 'delete_page', 'publish_post' ), true ) ) {
			return $caps;
		}

		$post = $args[0] ?? null;
		if ( ! $post instanceof \WP_Post ) {
			$post_id = self::int_value( $post );
			$post    = $post_id > 0 ? get_post( $post_id ) : null;
		}

		return $post instanceof \WP_Post && self::POST_TYPE === $post->post_type ? array( 'do_not_allow' ) : $caps;
	}

	/**
	 * Canonical owner shape for a WordPress user ID.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array{type:string,key:string}
	 */
	public static function user_owner( int $user_id ): array {
		return array(
			'type' => self::OWNER_TYPE_USER,
			'key'  => (string) $user_id,
		);
	}

	/* --------------------- Conversation store contract -------------------- */

	public function create_session( WP_Agent_Workspace_Scope $workspace, int $user_id, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string {
		return $this->create_session_for_owner( $workspace, self::user_owner( $user_id ), $agent_slug, $metadata, $context, $scope, $parent_session_id );
	}

	/** @return array<int,array<string,mixed>> */
	public function list_sessions( WP_Agent_Workspace_Scope $workspace, int $user_id, array $args = array() ): array {
		return $this->list_sessions_for_owner( $workspace, self::user_owner( $user_id ), $args );
	}

	/** @return array<string,mixed>|null */
	public function get_recent_pending_session( WP_Agent_Workspace_Scope $workspace, int $user_id, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array {
		return $this->get_recent_pending_session_for_owner( $workspace, self::user_owner( $user_id ), $seconds, $context, $token_id );
	}

	/** @return array<string,mixed>|null */
	public function get_session( string $session_id, bool $include_messages = true ): ?array {
		$post = $this->find_post_by_session_id( $session_id );
		return null === $post ? null : $this->session_array( $post, $include_messages );
	}

	/** @inheritdoc */
	public function read_messages( string $session_id, int $cursor = 0, int $limit = 50 ): array|\WP_Error|null {
		$post = $this->find_post_by_session_id( $session_id );
		if ( null === $post ) {
			return null;
		}
		$messages = $this->decode_messages( $post->post_content );
		if ( is_wp_error( $messages ) ) {
			return $messages;
		}
		$cursor = max( 0, $cursor );
		$page   = array_slice( $messages, $cursor, max( 1, min( 100, $limit ) ) );
		$next   = $cursor + count( $page );
		return array(
			'messages'    => $page,
			'next_cursor' => $next < count( $messages ) ? $next : null,
		);
	}

	/** @inheritdoc */
	public function append_messages( string $session_id, array $messages ): bool {
		return $this->append_message_page( $session_id, $messages, $appended );
	}

	/**
	 * @param list<array<string,mixed>> $messages Items to append.
	 * @param list<array<string,mixed>>|null $appended Items accepted by the append.
	 * @param-out list<array<string,mixed>> $appended
	 */
	public function append_message_page( string $session_id, array $messages, ?array &$appended ): bool {
		$appended = array();
		if ( count( $messages ) > 100 ) {
			return false;
		}
		$lock = $this->acquire_session_lock( $session_id );
		if ( null === $lock ) {
			return false;
		}
		try {
			$post = $this->find_post_by_session_id( $session_id );
			if ( null === $post ) {
				return false;
			}
			$existing = $this->decode_messages( $post->post_content );
			if ( is_wp_error( $existing ) ) {
				return false;
			}
			if ( array() === $messages ) {
				return true;
			}

			$count = count( $existing );
			$seen  = array();
			foreach ( $existing as $message ) {
				$id = is_array( $message ) ? $message['id'] ?? null : null;
				if ( is_string( $id ) && '' !== $id ) {
					$seen[ $id ] = true;
				}
			}
			$inserted = array();
			foreach ( $messages as $message ) {
				$id = $message['id'] ?? null;
				if ( is_string( $id ) && '' !== $id ) {
					if ( isset( $seen[ $id ] ) ) {
						continue;
					}
					$seen[ $id ] = true;
				}
				$existing[] = $message;
				$inserted[] = $message;
			}
			if ( count( $existing ) !== $count && ! $this->write_messages( $post, $existing ) ) {
				return false;
			}
			$appended = $inserted;
			return true;
		} finally {
			$this->release_session_lock( $session_id, $lock );
		}
	}

	public function update_session( string $session_id, array $messages, array $metadata = array(), string $provider = '', string $model = '', ?string $provider_response_id = null ): bool {
		$post = $this->find_post_by_session_id( $session_id );
		if ( null === $post || ! $this->write_messages( $post, array_values( $messages ) ) ) {
			return false;
		}
		return $this->write_session_summary( $post, $metadata, $provider, $model, $provider_response_id );
	}

	/**
	 * Update session summary fields without touching the transcript.
	 *
	 * @param array<mixed> $metadata Session metadata.
	 */
	public function update_session_summary( string $session_id, array $metadata, string $provider, string $model ): bool {
		$post = $this->find_post_by_session_id( $session_id );
		return null !== $post && $this->write_session_summary( $post, $metadata, $provider, $model, null );
	}

	/** @param array<mixed> $metadata Session metadata. */
	private function write_session_summary( \WP_Post $post, array $metadata, string $provider, string $model, ?string $provider_response_id ): bool {
		update_post_meta( $post->ID, self::META_METADATA, wp_json_encode( $metadata ) );
		if ( '' !== $provider ) {
			update_post_meta( $post->ID, self::META_PROVIDER, $provider );
		}
		if ( '' !== $model ) {
			update_post_meta( $post->ID, self::META_MODEL, $model );
		}
		if ( null !== $provider_response_id ) {
			update_post_meta( $post->ID, self::META_PROVIDER_RESPONSE_ID, $provider_response_id );
		}
		return true;
	}

	/** @param list<mixed> $messages Full transcript. */
	private function write_messages( \WP_Post $post, array $messages ): bool {
		$messages_json = self::encode_messages( $messages );
		if ( null === $messages_json ) {
			return false;
		}

		$updated = wp_update_post(
			array(
				'ID'           => $post->ID,
				// wp_update_post unslashes post_content; wp_slash preserves the
				// JSON's escaped quotes (notably tool_result payloads that nest
				// JSON in their content field).
				'post_content' => (string) wp_slash( $messages_json ),
			),
			true
		);

		if ( ! self::post_write_succeeded( $updated ) ) {
			return false;
		}

		update_post_meta( $post->ID, self::META_MESSAGE_COUNT, count( $messages ) );
		update_post_meta( $post->ID, self::META_LAST_ACTIVITY, gmdate( 'Y-m-d H:i:s' ) );
		return true;
	}

	public function delete_session( string $session_id ): bool {
		$post = $this->find_post_by_session_id( $session_id );
		if ( null === $post ) {
			return true;
		}
		$result = wp_delete_post( $post->ID, true );
		return false !== $result && null !== $result;
	}

	public function update_title( string $session_id, string $title ): bool {
		$post = $this->find_post_by_session_id( $session_id );
		if ( null === $post ) {
			return false;
		}

		$updated = wp_update_post(
			array(
				'ID'         => $post->ID,
				'post_title' => wp_slash( $title ),
			),
			true
		);

		return self::post_write_succeeded( $updated );
	}

	/* ---------------- Principal conversation store contract --------------- */

	public function create_session_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug = '', array $metadata = array(), string $context = 'chat', string $scope = '', ?string $parent_session_id = null ): string {
		return $this->insert_session( self::uuid4(), $workspace, $owner, $agent_slug, $metadata, $context, $scope, $parent_session_id );
	}

	/** @inheritdoc */
	public function create_named_session( string $session_id, WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug = '', array $metadata = array(), string $scope = '', ?string $parent_session_id = null ): string {
		// Post metadata has no unique index. Serialize creation for the same id
		// (including case variants, which WordPress may compare as equal).
		$lock = 'agents_api_named_session_' . hash( 'sha256', strtolower( $session_id ) );
		if ( ! \AgentsAPI\AI\Routines\WP_Agent_Routine_Option_Lock::acquire( $lock, 60 ) ) {
			return '';
		}
		try {
			return null === $this->find_post_by_session_id( $session_id ) ? $this->insert_session( $session_id, $workspace, $owner, $agent_slug, $metadata, 'chat', $scope, $parent_session_id ) : '';
		} finally {
			\AgentsAPI\AI\Routines\WP_Agent_Routine_Option_Lock::release( $lock );
		}
	}

	/**
	 * @param array{type:string,key:string} $owner Conversation owner.
	 * @param array<mixed> $metadata Session metadata.
	 */
	private function insert_session( string $session_id, WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug, array $metadata, string $context, string $scope = '', ?string $parent_session_id = null ): string {
		$owner      = $this->normalize_owner( $owner );
		$empty_json = self::encode_messages( array() ) ?? '[]';

		$post_id = wp_insert_post(
			array(
				'post_type'    => self::POST_TYPE,
				'post_status'  => 'publish',
				'post_author'  => self::OWNER_TYPE_USER === $owner['type'] ? (int) $owner['key'] : 0,
				'post_title'   => '',
				// wp_insert_post unslashes post_content; wp_slash compensates so
				// JSON-escaped characters survive the round-trip.
				'post_content' => (string) wp_slash( $empty_json ),
			),
			true
		);

		$post_id = self::post_id_value( $post_id );
		if ( 0 === $post_id ) {
			return '';
		}

		update_post_meta( $post_id, self::META_SESSION_ID, $session_id );
		update_post_meta( $post_id, self::META_WORKSPACE_TYPE, $workspace->workspace_type );
		update_post_meta( $post_id, self::META_WORKSPACE_ID, $workspace->workspace_id );
		update_post_meta( $post_id, self::META_OWNER_TYPE, $owner['type'] );
		update_post_meta( $post_id, self::META_OWNER_KEY, $owner['key'] );
		update_post_meta( $post_id, self::META_AGENT_SLUG, $agent_slug );
		update_post_meta( $post_id, self::META_METADATA, wp_json_encode( $metadata ) );
		update_post_meta( $post_id, self::META_CONTEXT, $context );
		update_post_meta( $post_id, self::META_SCOPE, wp_slash( $scope ) );
		update_post_meta( $post_id, self::META_PARENT_SESSION_ID, wp_slash( $parent_session_id ?? '' ) );
		update_post_meta( $post_id, self::META_MESSAGE_COUNT, 0 );

		if ( isset( $metadata['token_id'] ) ) {
			update_post_meta( $post_id, self::META_TOKEN_ID, self::int_value( $metadata['token_id'] ) );
		}

		return $session_id;
	}

	/** @return array<int,array<string,mixed>> */
	public function list_sessions_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, array $args = array() ): array {
		$owner  = $this->normalize_owner( $owner );
		$limit  = isset( $args['limit'] ) ? max( 1, self::int_value( $args['limit'] ) ) : 50;
		$offset = isset( $args['offset'] ) ? max( 0, self::int_value( $args['offset'] ) ) : 0;

		$meta_query = $this->owner_meta_query( $workspace, $owner );

		if ( isset( $args['agent_slug'] ) && '' !== $args['agent_slug'] ) {
			$meta_query[] = array(
				'key'   => self::META_AGENT_SLUG,
				'value' => self::string_value( $args['agent_slug'] ),
			);
		}

		if ( isset( $args['context'] ) && '' !== $args['context'] ) {
			$meta_query[] = array(
				'key'   => self::META_CONTEXT,
				'value' => self::string_value( $args['context'] ),
			);
		}

		foreach ( array(
			'scope'             => self::META_SCOPE,
			'parent_session_id' => self::META_PARENT_SESSION_ID,
		) as $filter => $key ) {
			if ( isset( $args[ $filter ] ) ) {
				$meta_query[] = array(
					'key'   => $key,
					'value' => self::string_value( $args[ $filter ] ),
				);
			}
		}

		$query = new \WP_Query(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'any',
				'posts_per_page'         => $limit,
				'offset'                 => $offset,
				'orderby'                => array(
				'modified' => 'DESC',
				'ID'       => 'DESC',
					),
				'order'                  => 'DESC',
				'meta_query'             => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'suppress_filters'       => true,
			)
		);

		$sessions = array();
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$sessions[] = $this->session_array( $post, false );
		}

		return $sessions;
	}

	/** @return array<string,mixed>|null */
	public function get_recent_pending_session_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, int $seconds = 600, string $context = 'chat', ?int $token_id = null ): ?array {
		$owner  = $this->normalize_owner( $owner );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $seconds ) );

		$meta_query   = $this->owner_meta_query( $workspace, $owner );
		$meta_query[] = array(
			'key'   => self::META_CONTEXT,
			'value' => $context,
		);

		if ( null !== $token_id ) {
			$meta_query[] = array(
				'key'   => self::META_TOKEN_ID,
				'value' => $token_id,
				'type'  => 'NUMERIC',
			);
		}

		$query = new \WP_Query(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'any',
				'posts_per_page'         => 1,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'date_query'             => array(
					array(
						'after'     => $cutoff,
						'inclusive' => true,
						'column'    => 'post_date_gmt',
					),
				),
				'meta_query'             => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'suppress_filters'       => true,
				'fields'                 => 'all',
			)
		);

		if ( empty( $query->posts ) ) {
			return null;
		}

		$post = $query->posts[0];
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		$messages = $this->decode_messages( $post->post_content );

		// "Pending" = empty transcript or actively-locked session. An
		// undecodable transcript is never treated as empty.
		if ( array() === $messages || $this->lock_active( $post->ID ) ) {
			return $this->session_array( $post );
		}

		return null;
	}

	/* ---------------------------- Lock contract --------------------------- */

	public function acquire_session_lock( string $session_id, int $ttl_seconds = 300 ): ?string {
		global $wpdb;
		/** @var \wpdb $wpdb */

		$post = $this->find_post_by_session_id( $session_id );
		if ( null === $post ) {
			return null;
		}

		$token   = self::uuid4();
		$expires = time() + max( 1, $ttl_seconds );
		$value   = wp_json_encode(
			array(
				'token'   => $token,
				'expires' => $expires,
			)
		);
		if ( ! is_string( $value ) ) {
			return null;
		}

		// Fast path: no lock present. add_post_meta with $unique=true is atomic.
		$added = $this->add_unique_post_meta( $post->ID, self::META_LOCK, $value );
		if ( $added ) {
			return $token;
		}

		// Slow path: a lock row exists. Read it; if not yet expired, lose.
		$existing_raw = get_post_meta( $post->ID, self::META_LOCK, true );
		if ( ! is_string( $existing_raw ) || '' === $existing_raw ) {
			// Race: meta disappeared between calls. Retry once.
			add_post_meta( $post->ID, self::META_LOCK, $value, true );
			$current_raw = get_post_meta( $post->ID, self::META_LOCK, true );
			return is_string( $current_raw ) && hash_equals( $value, $current_raw ) ? $token : null;
		}

		$existing = json_decode( $existing_raw, true );
		if ( ! is_array( $existing ) || self::int_value( $existing['expires'] ?? 0 ) > time() ) {
			return null;
		}

		// Atomic compare-and-swap on the expired lock. The WHERE meta_value =
		// $existing_raw clause is the test; the SET is the swap. Concurrent
		// callers that read the same expired lock race here, and only one sees
		// rows_affected = 1.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => $value ),
			array(
				'post_id'    => $post->ID,
				'meta_key'   => self::META_LOCK,
				'meta_value' => $existing_raw,
			),
			array( '%s' ),
			array( '%d', '%s', '%s' )
		);

		if ( false === $rows ) {
			return null;
		}

		// Bust the post-meta cache so subsequent reads see the new lock value.
		wp_cache_delete( $post->ID, 'post_meta' );

		return 1 === $rows ? $token : null;
	}

	public function release_session_lock( string $session_id, string $lock_token ): bool {
		global $wpdb;
		/** @var \wpdb $wpdb */

		$post = $this->find_post_by_session_id( $session_id );
		if ( null === $post ) {
			return false;
		}

		// Capture the exact raw stored value, not just its decoded form, so the
		// delete can be scoped to it below.
		$existing_raw = get_post_meta( $post->ID, self::META_LOCK, true );
		if ( ! is_string( $existing_raw ) || '' === $existing_raw ) {
			return false;
		}

		$existing = json_decode( $existing_raw, true );
		if ( ! is_array( $existing ) || ( $existing['token'] ?? '' ) !== $lock_token ) {
			return false;
		}

		// Delete only the exact value we validated. This must be one database query:
		// delete_post_meta() first selects matching meta IDs and then deletes them,
		// leaving another race if an expired lock is reacquired between those calls.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->delete(
			$wpdb->postmeta,
			array(
				'post_id'    => $post->ID,
				'meta_key'   => self::META_LOCK,
				'meta_value' => $existing_raw,
			),
			array( '%d', '%s', '%s' )
		);

		if ( false === $rows || 0 === $rows ) {
			return false;
		}

		wp_cache_delete( $post->ID, 'post_meta' );
		return true;
	}

	/* ------------------------------ Migration ------------------------------ */

	/**
	 * IDs of session posts after a given ID, oldest first.
	 *
	 * Reads `wp_posts` directly so it works while the post type is not
	 * registered (the table backend never registers it).
	 *
	 * @param int $after_id Only return IDs greater than this.
	 * @param int $limit    Maximum IDs to return; 0 for all.
	 * @return array<int,int>
	 */
	public function session_post_ids( int $after_id = 0, int $limit = 0 ): array {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration read.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT ID FROM %i WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT %d',
				$wpdb->posts,
				self::POST_TYPE,
				$after_id,
				$limit > 0 ? $limit : PHP_INT_MAX
			)
		);

		$post_ids = array();
		foreach ( $ids as $id ) {
			$id = self::int_value( $id );
			if ( $id > 0 ) {
				$post_ids[] = $id;
			}
		}
		return $post_ids;
	}

	/**
	 * Export one session post for migration to another backend.
	 *
	 * Returns the contract-shaped session plus the raw stored transcript (so an
	 * undecodable transcript is copied as-is) and the pending-dedup token id.
	 *
	 * @param int $post_id Session post ID.
	 * @return array{session:array<string,mixed>,raw_messages:string,token_id:int|null}|null Null when the post is not a session post or has no session id.
	 */
	public function export_session_post( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		if ( '' === $this->meta_string( $post->ID, self::META_SESSION_ID ) ) {
			return null;
		}

		$token_id = get_post_meta( $post->ID, self::META_TOKEN_ID, true );

		return array(
			'session'      => $this->session_array( $post ),
			'raw_messages' => (string) $post->post_content,
			'token_id'     => is_numeric( $token_id ) ? (int) $token_id : null,
		);
	}

	/* ----------------------------- Internals ------------------------------ */

	/**
	 * Build the workspace + owner meta_query prefix shared by list/dedup.
	 *
	 * @param WP_Agent_Workspace_Scope      $workspace Workspace scope.
	 * @param array{type:string,key:string} $owner     Normalized owner.
	 * @return array<int|string,mixed>
	 */
	private function owner_meta_query( WP_Agent_Workspace_Scope $workspace, array $owner ): array {
		return array(
			'relation' => 'AND',
			array(
				'key'   => self::META_WORKSPACE_TYPE,
				'value' => $workspace->workspace_type,
			),
			array(
				'key'   => self::META_WORKSPACE_ID,
				'value' => $workspace->workspace_id,
			),
			array(
				'key'   => self::META_OWNER_TYPE,
				'value' => $owner['type'],
			),
			array(
				'key'   => self::META_OWNER_KEY,
				'value' => $owner['key'],
			),
		);
	}

	/**
	 * Coerce a caller-supplied owner into the canonical shape.
	 *
	 * @param array<string,mixed> $owner Raw owner.
	 * @return array{type:string,key:string}
	 */
	private function normalize_owner( array $owner ): array {
		$type = isset( $owner['type'] ) ? self::string_value( $owner['type'] ) : '';
		$type = '' !== $type ? $type : self::OWNER_TYPE_USER;
		$key  = isset( $owner['key'] ) ? self::string_value( $owner['key'] ) : '0';
		return array(
			'type' => $type,
			'key'  => $key,
		);
	}

	private function find_post_by_session_id( string $session_id ): ?\WP_Post {
		if ( '' === trim( $session_id ) ) {
			return null;
		}

		$query = new \WP_Query(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'any',
				'posts_per_page'         => 1,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'suppress_filters'       => true,
				'meta_key'               => self::META_SESSION_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'             => $session_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		if ( empty( $query->posts ) || ! $query->posts[0] instanceof \WP_Post ) {
			return null;
		}

		return $query->posts[0];
	}

	/**
	 * Export a session row.
	 *
	 * When the stored transcript cannot be decoded, `messages` is null and
	 * `messages_error` carries the error code, so callers never mistake a
	 * damaged transcript for an empty history and overwrite it.
	 *
	 * @return array<string,mixed>
	 */
	private function session_array( \WP_Post $post, bool $include_messages = true ): array {
		$metadata_raw = get_post_meta( $post->ID, self::META_METADATA, true );
		$metadata     = is_string( $metadata_raw ) && '' !== $metadata_raw ? json_decode( $metadata_raw, true ) : array();
		if ( ! is_array( $metadata ) ) {
			$metadata = array();
		}

		$owner_type = $this->meta_string( $post->ID, self::META_OWNER_TYPE );
		if ( '' === $owner_type ) {
			$owner_type = self::OWNER_TYPE_USER;
		}
		$owner_key = $this->meta_string( $post->ID, self::META_OWNER_KEY );

		$context = $this->meta_string( $post->ID, self::META_CONTEXT );
		if ( '' === $context ) {
			$context = 'chat';
		}

		$count   = $this->meta_string( $post->ID, self::META_MESSAGE_COUNT );
		$session = array(
			'session_id'           => $this->meta_string( $post->ID, self::META_SESSION_ID ),
			'workspace_type'       => $this->meta_string( $post->ID, self::META_WORKSPACE_TYPE ),
			'workspace_id'         => $this->meta_string( $post->ID, self::META_WORKSPACE_ID ),
			'owner_type'           => $owner_type,
			'owner_key'            => $owner_key,
			'user_id'              => self::OWNER_TYPE_USER === $owner_type ? (int) $owner_key : 0,
			'agent_slug'           => $this->meta_string( $post->ID, self::META_AGENT_SLUG ),
			'title'                => (string) $post->post_title,
			'scope'                => $this->meta_string( $post->ID, self::META_SCOPE ),
			'parent_session_id'    => $this->nullable_meta_string( $post->ID, self::META_PARENT_SESSION_ID ),
			'message_count'        => '' === $count ? null : (int) $count,
			'last_activity_at'     => $this->nullable_meta_string( $post->ID, self::META_LAST_ACTIVITY ),
			'metadata'             => $metadata,
			'provider'             => $this->meta_string( $post->ID, self::META_PROVIDER ),
			'model'                => $this->meta_string( $post->ID, self::META_MODEL ),
			'provider_response_id' => $this->nullable_meta_string( $post->ID, self::META_PROVIDER_RESPONSE_ID ),
			'context'              => $context,
			'mode'                 => $context,
			'created_at'           => (string) $post->post_date_gmt,
			'updated_at'           => (string) $post->post_modified_gmt,
			'last_read_at'         => $this->nullable_meta_string( $post->ID, self::META_LAST_READ_AT ),
			'expires_at'           => $this->nullable_meta_string( $post->ID, self::META_EXPIRES_AT ),
		);

		if ( $include_messages ) {
			$messages = $this->decode_messages( $post->post_content );
			if ( is_wp_error( $messages ) ) {
				$session['messages']       = null;
				$session['message_count']  = null;
				$session['messages_error'] = $messages->get_error_code();
			} else {
				$session['messages']      = $messages;
				$session['message_count'] = count( $messages );
			}
		}

		return $session;
	}

	/**
	 * Read a post meta value coerced to a string.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @return string
	 */
	private function meta_string( int $post_id, string $key ): string {
		$value = get_post_meta( $post_id, $key, true );
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Encode a transcript for `post_content`.
	 *
	 * The output contains no `<`, `>`, `&`, quote-in-string, or backslash-zero
	 * sequences, so content filters that run on save (KSES for users without
	 * `unfiltered_html`) leave the stored bytes untouched. Backslash escapes
	 * are rewritten as `\u005c` so no `\0` sequence can appear.
	 *
	 * @param array<int,mixed> $messages Messages.
	 * @return string|null JSON, or null when the messages cannot be encoded.
	 */
	private static function encode_messages( array $messages ): ?string {
		$json = wp_json_encode( $messages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PRESERVE_ZERO_FRACTION );
		if ( ! is_string( $json ) ) {
			return null;
		}

		// Every backslash in JSON output starts an escape, and `\\` is the only
		// escape whose second character is a backslash, so a left-to-right
		// replacement only rewrites escaped backslashes.
		return str_replace( '\\\\', '\\u005c', $json );
	}

	/**
	 * Decode a stored transcript.
	 *
	 * @return list<mixed>|\WP_Error Messages, or an error when the stored
	 *                                    content is not a JSON array.
	 */
	private function decode_messages( string $raw ): array|\WP_Error {
		if ( '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			return new \WP_Error( 'agents_conversation_transcript_undecodable', 'The stored conversation transcript could not be decoded.' );
		}

		return array_values( $decoded );
	}

	private function nullable_meta_string( int $post_id, string $key ): ?string {
		$value = get_post_meta( $post_id, $key, true );
		if ( '' === $value || null === $value || ! is_scalar( $value ) ) {
			return null;
		}
		return (string) $value;
	}

	/** @return array{token?:mixed,expires?:mixed}|null */
	private function read_lock( int $post_id ): ?array {
		$raw = get_post_meta( $post_id, self::META_LOCK, true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	private function add_unique_post_meta( int $post_id, string $key, string $value ): bool {
		return (bool) add_post_meta( $post_id, $key, $value, true );
	}

	private function lock_active( int $post_id ): bool {
		$lock = $this->read_lock( $post_id );
		if ( null === $lock ) {
			return false;
		}
		return self::int_value( $lock['expires'] ?? 0 ) > time();
	}

	private static function int_value( mixed $value ): int {
		if ( is_int( $value ) ) {
			return $value;
		}

		if ( is_float( $value ) || is_string( $value ) || is_bool( $value ) ) {
			return (int) $value;
		}

		return 0;
	}

	private static function string_value( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function post_write_succeeded( mixed $result ): bool {
		return ! is_wp_error( $result ) && is_int( $result ) && $result > 0;
	}

	private static function post_id_value( mixed $result ): int {
		if ( ! self::post_write_succeeded( $result ) || ! is_int( $result ) ) {
			return 0;
		}

		return $result;
	}

	private static function uuid4(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}
		// Fallback for environments without WP loaded.
		$data    = random_bytes( 16 );
		$data[6] = chr( ( ord( $data[6] ) & 0x0f ) | 0x40 );
		$data[8] = chr( ( ord( $data[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
	}
}
