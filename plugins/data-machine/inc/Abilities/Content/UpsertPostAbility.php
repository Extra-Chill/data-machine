<?php
/**
 * UpsertPostAbility — datamachine/upsert-post
 *
 * Generic idempotent upsert for any WordPress post type. Finds an existing
 * post by identity, compares content, and returns created/updated/no_change.
 *
 * Identity resolution supports three strategies:
 *   1. post_id — explicit numeric ID (fastest, most deterministic)
 *   2. post_name + parent_id — slug-based lookup within a parent scope
 *   3. meta_key + meta_value — custom meta-based identity (e.g. _source_file)
 *
 * When content_hash is provided, the ability compares it against a stored
 * hash in post meta (_datamachine_content_hash) and returns no_change when
 * they match. This makes pipelines safe to re-run without churn.
 *
 * Provenance is stamped automatically: _datamachine_post_flow_id is written
 * by PostTracking (already in core), and this ability adds _datamachine_content_hash
 * plus optional _datamachine_raw_source for round-trip sync.
 *
 * @package DataMachine\Abilities\Content
 * @since   0.77.0
 */

namespace DataMachine\Abilities\Content;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Content\ContentFormat;
use DataMachine\Core\Database\PostIdentityReservations\PostIdentityReservations;
use DataMachine\Core\SourceDate;
use DataMachine\Core\WordPress\ResolvePostByPath;
use DataMachine\Core\WordPress\PostTracking;
use DataMachine\Core\WordPress\WordPressPublishHelper;

defined( 'ABSPATH' ) || exit;

class UpsertPostAbility {

	public const ABILITY_NAME           = 'datamachine/upsert-post';
	public const META_CONTENT_HASH      = '_datamachine_content_hash';
	public const META_RAW_SOURCE        = '_datamachine_raw_source';
	public const META_STUB_MARKER       = '_datamachine_auto_stub';
	public const META_ORIGINAL_DATE_GMT = '_datamachine_original_date_gmt';

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->register_ability();
		$this->register_tool();
		self::$registered = true;
	}

	/**
	 * Register the WordPress ability.
	 */
	private function register_ability(): void {
		$register = function () {
			wp_register_ability(
				self::ABILITY_NAME,
				array(
					'label'               => __( 'Upsert Post', 'data-machine' ),
					'description'         => __( 'Idempotently create or update a WordPress post. Returns created, updated, or no_change based on content hash comparison.', 'data-machine' ),
					'category'            => 'datamachine-content',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'post_type', 'title', 'content' ),
						'properties' => array(
							'post_type'              => array(
								'type'        => 'string',
								'description' => 'Post type slug (e.g. post, page, wiki, ec_doc).',
							),
							'title'                  => array(
								'type'        => 'string',
								'description' => 'Post title.',
							),
							'content'                => array(
								'type'        => 'string',
								'description' => 'Post content. Replaces existing content when updating. Raw ability callers that omit content_format are treated as providing block markup for backwards compatibility.',
							),
							'content_format'         => array(
								'type'        => 'string',
								'enum'        => array( 'blocks', 'html', 'markdown' ),
								'description' => 'Authoring/source format of content, not the stored post_content format. Raw ability/API calls default to blocks for compatibility. Pass markdown or html when supplying those source formats; the post type stored format is decided by datamachine_post_content_format.',
							),
							'post_id'                => array(
								'type'        => 'integer',
								'description' => 'Explicit post ID. Most deterministic identity. Overrides other identity fields.',
							),
							'slug'                   => array(
								'type'        => 'string',
								'description' => 'Post slug (post_name). Used with parent_id for scoped lookup.',
							),
							'parent_id'              => array(
								'type'        => 'integer',
								'description' => 'Parent post ID for scoped slug lookup.',
							),
							'parent_path'            => array(
								'type'        => 'string',
								'description' => 'Slash-delimited parent slug path (e.g. "artist/link-pages"). Resolved via ResolvePostByPath. Overrides parent_id.',
							),
							'identity_meta'          => array(
								'type'        => 'object',
								'description' => 'Custom meta-based identity. {key: "_source_file", value: "artist/getting-started.md"}',
								'properties'  => array(
									'key'   => array( 'type' => 'string' ),
									'value' => array( 'type' => 'string' ),
								),
								'required'    => array( 'key', 'value' ),
							),
							'content_hash'           => array(
								'type'        => 'string',
								'description' => 'Hash of normalized content for no_change detection. If omitted, no idempotency check is performed (always writes).',
							),
							'raw_source'             => array(
								'type'        => 'string',
								'description' => 'Optional raw source (e.g. markdown) stored in _datamachine_raw_source meta for round-trip sync.',
							),
							'source_url'             => array(
								'type'        => 'string',
								'description' => 'Original source URL for attribution and dedupe.',
							),
							'original_date_gmt'      => array(
								'type'        => 'string',
								'description' => 'Original source publication date in GMT.',
							),

							'add_source_attribution' => array(
								'type'        => 'boolean',
								'description' => 'When true, append a clickable source link to the stored content when source_url is available.',
							),

							'post_status'            => array(
								'type'        => 'string',
								'description' => 'Post status. Defaults to publish when creating; updates keep the existing status unless one is given.',
							),
							'post_author'            => array(
								'type'        => 'integer',
								'description' => 'Post author user ID. Only applied on create; ignored on update.',
							),
							'post_excerpt'           => array(
								'type'        => 'string',
								'description' => 'Post excerpt.',
							),
							'taxonomies'             => array(
								'type'        => 'object',
								'description' => 'Taxonomy terms to assign. {taxonomy: [term1, term2]}',
							),
							'meta_input'             => array(
								'type'        => 'object',
								'description' => 'Additional post meta to set.',
							),
							'create_stubs'           => array(
								'type'        => 'boolean',
								'description' => 'When parent_path is provided, auto-create missing intermediate nodes as stubs.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'  => array( 'type' => 'boolean' ),
							'action'   => array(
								'type' => 'string',
								'enum' => array( 'created', 'updated', 'no_change' ),
							),
							'message'  => array( 'type' => 'string' ),
							'post_id'  => array( 'type' => 'integer' ),
							'post_url' => array( 'type' => 'string' ),
							'path'     => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'execute' ),
					'permission_callback' => array( self::class, 'check_permission' ),
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => true ),
						'annotations'  => array(
							'readonly'    => false,
							'destructive' => false,
							'idempotent'  => true,
						),
					),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register );
	}

	/**
	 * Register as a pipeline / system tool.
	 */
	private function register_tool(): void {
		add_filter(
			'datamachine_tools',
			function ( array $tools ): array {
				$tools['upsert_post'] = array(
					'_callable'                => array( self::class, 'getToolDefinition' ),
					'modes'                    => array( 'pipeline', 'system' ),
					'ability'                  => self::ABILITY_NAME,
					// Generic content-writing tools are opt-in for pipeline AI
					// steps so a model cannot improvise arbitrary publishes that
					// bypass the flow's declared handler. System unaffected.
					// See https://github.com/Extra-Chill/data-machine/issues/2852.
					'requires_pipeline_opt_in' => true,
				);
				return $tools;
			}
		);
	}

	/**
	 * Model tool definition.
	 */
	public static function getToolDefinition(): array {
		return array(
			'class'       => self::class,
			'method'      => 'handleToolCall',
			'description' => 'Idempotently create or update a WordPress post. For normal authored prose, write content as markdown and omit content_format; Data Machine converts that authoring format to the post type stored format. Only set content_format when you are intentionally providing html or serialized block markup.',
			'parameters'  => array(
				'type'       => 'object',
				'properties' => array(
					'post_type'              => array(
						'type'        => 'string',
						'description' => 'Post type slug.',
					),
					'title'                  => array(
						'type'        => 'string',
						'description' => 'Post title.',
					),
					'content'                => array(
						'type'        => 'string',
						'description' => 'Post content to author. Use markdown for normal prose unless content_format explicitly says otherwise.',
					),
					'content_format'         => array(
						'type'        => 'string',
						'enum'        => array( 'markdown', 'html', 'blocks' ),
						'description' => 'Optional authoring/source format for content. Omit for normal prose; AI tool calls default to markdown. Set to html or blocks only when content is already in that format. This is distinct from the stored format chosen by the post type.',
					),
					'slug'                   => array(
						'type'        => 'string',
						'description' => 'Post slug for lookup.',
					),
					'parent_id'              => array(
						'type'        => 'integer',
						'description' => 'Parent post ID.',
					),
					'parent_path'            => array(
						'type'        => 'string',
						'description' => 'Slash-delimited parent path (e.g. "artist/link-pages").',
					),
					'post_author'            => array(
						'type'        => 'integer',
						'description' => 'Post author user ID (create only).',
					),
					'content_hash'           => array(
						'type'        => 'string',
						'description' => 'Hash for idempotency check.',
					),
					'source_url'             => array(
						'type'        => 'string',
						'description' => 'Original source URL for attribution and dedupe.',
					),
					'original_date_gmt'      => array(
						'type'        => 'string',
						'description' => 'Original source publication date in GMT.',
					),

					'add_source_attribution' => array(
						'type'        => 'boolean',
						'description' => 'When true, append a clickable source link to the stored content when source_url is available.',
					),
				),
				'required'   => array( 'post_type', 'title', 'content' ),
			),
		);
	}

	/**
	 * Handle a model tool call.
	 */
	public static function handleToolCall( array $params, array $tool_def = array() ): array {
		unset( $tool_def );
		if ( empty( $params['content_format'] ) ) {
			$params['content_format'] = 'markdown';
		}

		$result = self::upsert( $params, true );
		if ( is_wp_error( $result ) ) {
			return array(
				'success'    => false,
				'error'      => $result->get_error_message(),
				'error_code' => $result->get_error_code(),
				'error_data' => $result->get_error_data(),
				'tool_name'  => 'upsert_post',
			);
		}
		return array(
			'success'   => ! empty( $result['success'] ),
			'data'      => $result,
			'tool_name' => 'upsert_post',
		);
	}

	/**
	 * Execute the upsert.
	 *
	 * @param array $input Input parameters.
	 * @return array Result with action: created|updated|no_change.
	 */
	public static function execute( array $input ): array|\WP_Error {
		// Requests made with an agent token carry model-authored content too.
		return self::upsert( $input, is_int( PermissionHelper::get_acting_token_id() ) );
	}

	/**
	 * Run the upsert.
	 *
	 * @param array $input          Input parameters.
	 * @param bool  $model_authored Sanitize the text fields whatever the acting
	 *                              user's unfiltered_html right.
	 * @return array|\WP_Error Result with action: created|updated|no_change.
	 */
	private static function upsert( array $input, bool $model_authored ): array|\WP_Error {
		$post_type         = sanitize_key( $input['post_type'] ?? '' );
		$title             = trim( $input['title'] ?? '' );
		$content           = $input['content'] ?? '';
		$content_format    = sanitize_key( $input['content_format'] ?? 'blocks' );
		$post_id           = absint( $input['post_id'] ?? 0 );
		$slug              = sanitize_title( $input['slug'] ?? '' );
		$parent_id         = absint( $input['parent_id'] ?? 0 );
		$parent_path       = trim( $input['parent_path'] ?? '' );
		$identity_meta     = ! empty( $input['identity_meta'] ) ? $input['identity_meta'] : null;
		$content_hash      = $input['content_hash'] ?? '';
		$raw_source        = $input['raw_source'] ?? '';
		$source_url        = esc_url_raw( (string) ( $input['source_url'] ?? '' ) );
		$original_date_gmt = SourceDate::normalizeGmt( $input['original_date_gmt'] ?? '' );

		$add_source_attribution = ! empty( $input['add_source_attribution'] );

		// Empty means "not supplied": creates default to publish, updates keep
		// the stored status (resolved in execute_resolved_write()).
		$post_status  = self::supplied_status( $input );
		$post_author  = absint( $input['post_author'] ?? 0 );
		$post_excerpt = $input['post_excerpt'] ?? '';
		$taxonomies   = $input['taxonomies'] ?? array();
		$meta_input   = $input['meta_input'] ?? array();
		$create_stubs = ! empty( $input['create_stubs'] );

		if ( $model_authored ) {
			$title        = sanitize_text_field( $title );
			$post_excerpt = wp_kses_post( (string) $post_excerpt );
		}

		if ( '' === $post_type || '' === $title ) {
			return new \WP_Error( 'invalid_upsert_input', 'post_type and title are required.', array( 'status' => 400 ) );
		}

		// Authorize the requested operation before anything is written: parent
		// stub creation and identity reservation both allocate posts.
		$authorized = self::authorize_request( $input );
		if ( is_wp_error( $authorized ) ) {
			return $authorized;
		}

		if ( $add_source_attribution && '' !== $source_url ) {
			$content = WordPressPublishHelper::applySourceAttribution(
				(string) $content,
				$source_url,
				array(
					'link_handling'  => 'append',
					'content_format' => $content_format,
				)
			);

			if ( '' !== $raw_source ) {
				$raw_source = WordPressPublishHelper::applySourceAttribution(
					(string) $raw_source,
					$source_url,
					array(
						'link_handling'  => 'append',
						'content_format' => $content_format,
					)
				);
			}

			if ( '' !== $content_hash ) {
				$content_hash = hash( 'sha256', (string) $content );
			}
		}

		$stored_content = ContentFormat::sourceToStored( (string) $content, $content_format, $post_type );
		if ( is_wp_error( $stored_content ) ) {
			return new \WP_Error( $stored_content->get_error_code(), $stored_content->get_error_message(), array_merge( array( 'status' => 400 ), is_array( $stored_content->get_error_data() ) ? $stored_content->get_error_data() : array() ) );
		}

		if ( $model_authored ) {
			$stored_content = BlockSanitizer::sanitizeModelContent( $stored_content, ContentFormat::storedFormat( $post_type ) );
		}

		// Resolve parent_path if provided.
		if ( '' !== $parent_path ) {
			if ( $create_stubs ) {
				$resolved = ResolvePostByPath::resolve_or_create_stubs(
					$parent_path,
					$post_type,
					self::META_STUB_MARKER
				);
			} else {
				$resolved = ResolvePostByPath::resolve( $parent_path, $post_type );
			}

			if ( is_wp_error( $resolved ) ) {
				return new \WP_Error( $resolved->get_error_code(), $resolved->get_error_message(), array_merge( array( 'status' => 404 ), is_array( $resolved->get_error_data() ) ? $resolved->get_error_data() : array() ) );
			}

			$parent_id = (int) $resolved;
		}

		$write_context = array(
			'post_type'         => $post_type,
			'title'             => $title,
			'stored_content'    => $stored_content,
			'slug'              => $slug,
			'parent_id'         => $parent_id,
			'content_hash'      => $content_hash,
			'raw_source'        => $raw_source,
			'source_url'        => $source_url,
			'original_date_gmt' => $original_date_gmt,
			'post_status'       => $post_status,
			'post_author'       => $post_author,
			'post_excerpt'      => $post_excerpt,
			'taxonomies'        => $taxonomies,
			'meta_input'        => $meta_input,
		);

		// Explicit post IDs are validated up front; slug lookup only runs here
		// when no identity is provided (identity writes resolve slugs under lock).
		$existing_id = 0;
		if ( $post_id > 0 || null === $identity_meta ) {
			$existing_id = self::resolve_existing_post( $post_id, $slug, $parent_id, $post_type );
			if ( is_wp_error( $existing_id ) ) {
				return new \WP_Error( $existing_id->get_error_code(), $existing_id->get_error_message(), array_merge( array( 'status' => 404 ), is_array( $existing_id->get_error_data() ) ? $existing_id->get_error_data() : array() ) );
			}
		}

		// The post-identity reservations table owns identity: any provided
		// identity_meta resolves through it (or fails validation there).
		if ( null !== $identity_meta ) {
			return self::execute_identity_backed(
				$write_context,
				is_array( $identity_meta ) ? $identity_meta : array(),
				$slug,
				$parent_id,
				$post_id
			);
		}

		return self::execute_resolved_write( $write_context, (int) $existing_id );
	}

	/**
	 * Ability permission callback.
	 *
	 * Requires the use_tools action (or a management capability) plus WordPress object capabilities for the
	 * requested write. Targets resolved later (slug, identity meta) are
	 * re-checked at write time by execute().
	 *
	 * @param mixed $input Ability input.
	 * @return bool|\WP_Error
	 */
	public static function check_permission( $input = null ): bool|\WP_Error {
		if ( ! PermissionHelper::can( 'use_tools' ) && ! PermissionHelper::can_manage() ) {
			return false;
		}

		$input = is_array( $input ) ? $input : array();
		if ( '' === sanitize_key( (string) ( $input['post_type'] ?? '' ) ) ) {
			// Let input validation report the missing post type.
			return true;
		}

		$authorized = self::authorize_request( $input );
		if ( is_wp_error( $authorized ) ) {
			return $authorized;
		}

		$post_id = absint( $input['post_id'] ?? 0 );
		if ( $post_id > 0 && get_post( $post_id ) instanceof \WP_Post ) {
			return self::authorize_existing_post( $post_id, self::effective_request_status( $input ) );
		}

		return true;
	}

	/**
	 * Authorize the post-type level capabilities a request needs.
	 *
	 * - create_posts for the post type (an upsert may always create).
	 * - publish_posts when the requested status is publish, future, or
	 *   private, or when missing parent stubs would be created (stubs publish).
	 * - edit_others_posts when assigning a different author or setting
	 *   protected meta (meta_input keys or the identity_meta key).
	 * - assign_terms for each requested taxonomy.
	 *
	 * @param array $input Raw ability input.
	 * @return true|\WP_Error
	 */
	private static function authorize_request( array $input ): bool|\WP_Error {
		$post_type   = sanitize_key( (string) ( $input['post_type'] ?? '' ) );
		$post_status = self::effective_request_status( $input );
		$post_author = absint( $input['post_author'] ?? 0 );
		$taxonomies  = $input['taxonomies'] ?? array();

		$type_object = get_post_type_object( $post_type );
		if ( ! $type_object instanceof \WP_Post_Type ) {
			// Unregistered post types have no capability mapping; only fully
			// trusted contexts and site administrators may write them.
			if ( PermissionHelper::can_wp_capability( 'manage_options' ) ) {
				return true;
			}
			return self::forbidden( sprintf( 'Post type "%s" is not registered.', $post_type ) );
		}

		$caps = $type_object->cap;

		if ( ! PermissionHelper::can_wp_capability( $caps->create_posts ) ) {
			return self::forbidden( sprintf( 'You are not allowed to create %s posts.', $post_type ) );
		}

		$needs_publish = in_array( $post_status, array( 'publish', 'future', 'private' ), true )
			|| ( ! empty( $input['create_stubs'] ) && '' !== trim( (string) ( $input['parent_path'] ?? '' ) ) );
		if ( $needs_publish && ! PermissionHelper::can_wp_capability( $caps->publish_posts ) ) {
			return self::forbidden( sprintf( 'You are not allowed to publish %s posts.', $post_type ) );
		}

		if ( $post_author > 0 && PermissionHelper::acting_user_id() !== $post_author
			&& ! PermissionHelper::can_wp_capability( $caps->edit_others_posts ) ) {
			return self::forbidden( 'You are not allowed to create posts as another user.' );
		}

		// Protected (underscore-prefixed) meta is internal plugin/core state.
		// Only principals trusted to edit any post of this type may set it.
		$meta_keys    = is_array( $input['meta_input'] ?? null ) ? array_map( 'strval', array_keys( $input['meta_input'] ) ) : array();
		$identity_key = is_array( $input['identity_meta'] ?? null ) && is_string( $input['identity_meta']['key'] ?? null )
			? sanitize_key( $input['identity_meta']['key'] )
			: '';
		if ( '' !== $identity_key ) {
			$meta_keys[] = $identity_key;
		}
		foreach ( $meta_keys as $meta_key ) {
			if ( is_protected_meta( $meta_key, 'post' ) && ! PermissionHelper::can_wp_capability( $caps->edit_others_posts ) ) {
				return self::forbidden( sprintf( 'You are not allowed to set protected meta "%s".', $meta_key ) );
			}
		}

		if ( is_array( $taxonomies ) ) {
			foreach ( array_keys( $taxonomies ) as $taxonomy ) {
				$tax_object = get_taxonomy( (string) $taxonomy );
				if ( ! $tax_object instanceof \WP_Taxonomy ) {
					continue;
				}
				if ( ! PermissionHelper::can_wp_capability( $tax_object->cap->assign_terms ) ) {
					return self::forbidden( sprintf( 'You are not allowed to assign %s terms.', $taxonomy ) );
				}
			}
		}

		return true;
	}

	/**
	 * Caller-supplied post status, or '' when none was given.
	 *
	 * @param array $input Raw ability input.
	 * @return string
	 */
	private static function supplied_status( array $input ): string {
		return is_scalar( $input['post_status'] ?? null ) ? sanitize_key( (string) $input['post_status'] ) : '';
	}

	/**
	 * Status a request will write, for up-front authorization.
	 *
	 * Uses the supplied status; otherwise the stored status of an explicit
	 * post_id target (updates keep it); otherwise publish (the create default).
	 * Targets resolved later by slug or identity are authorized as creates
	 * here, which is the stricter case.
	 *
	 * @param array $input Raw ability input.
	 * @return string
	 */
	private static function effective_request_status( array $input ): string {
		$supplied = self::supplied_status( $input );
		if ( '' !== $supplied ) {
			return $supplied;
		}

		$post_id = absint( $input['post_id'] ?? 0 );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( $post instanceof \WP_Post && sanitize_key( (string) ( $input['post_type'] ?? '' ) ) === $post->post_type ) {
			return (string) $post->post_status;
		}

		return 'publish';
	}

	/**
	 * Authorize an update of an existing post.
	 *
	 * @param int    $post_id     Existing post ID.
	 * @param string $post_status Requested status.
	 * @return true|\WP_Error
	 */
	private static function authorize_existing_post( int $post_id, string $post_status ): bool|\WP_Error {
		if ( ! PermissionHelper::can_wp_capability( 'edit_post', $post_id ) ) {
			return self::forbidden( sprintf( 'You are not allowed to edit post #%d.', $post_id ) );
		}

		if ( 'trash' === $post_status && 'trash' !== get_post_status( $post_id )
			&& ! PermissionHelper::can_wp_capability( 'delete_post', $post_id ) ) {
			return self::forbidden( sprintf( 'You are not allowed to trash post #%d.', $post_id ) );
		}

		return true;
	}

	/** Whether the acting principal may create new terms in a taxonomy. */
	private static function can_create_terms( string $taxonomy ): bool {
		$tax_object = get_taxonomy( $taxonomy );
		return $tax_object instanceof \WP_Taxonomy && PermissionHelper::can_wp_capability( $tax_object->cap->edit_terms );
	}

	/** Build a 403 authorization error. */
	private static function forbidden( string $message ): \WP_Error {
		return new \WP_Error( 'upsert_post_forbidden', $message, array( 'status' => 403 ) );
	}

	/**
	 * Execute an identity-backed write while holding its advisory fence.
	 *
	 * @param array  $context          Normalized write context.
	 * @param array  $identity_meta    Identity meta input.
	 * @param string $slug             Slug fallback.
	 * @param int    $parent_id        Slug parent scope.
	 * @param int    $explicit_post_id Explicit post candidate.
	 * @return array|\WP_Error
	 */
	private static function execute_identity_backed(
		array $context,
		array $identity_meta,
		string $slug,
		int $parent_id,
		int $explicit_post_id = 0
	): array|\WP_Error {
		$post_type = $context['post_type'];

		$slug_fallback_id = 0;
		if ( $explicit_post_id <= 0 && '' !== $slug ) {
			$slug_fallback_id = self::resolve_existing_post( 0, $slug, $parent_id, $post_type );
			if ( is_wp_error( $slug_fallback_id ) ) {
				return new \WP_Error( $slug_fallback_id->get_error_code(), $slug_fallback_id->get_error_message(), (array) $slug_fallback_id->get_error_data() + array( 'status' => 500 ) );
			}
		}

		$identity = PostIdentityReservations::normalize_identity( $post_type, $identity_meta );
		if ( is_wp_error( $identity ) ) {
			return new \WP_Error( $identity->get_error_code(), $identity->get_error_message(), (array) $identity->get_error_data() + array( 'status' => 400 ) );
		}

		$shell = array(
			'post_author'    => $context['post_author'] > 0 ? $context['post_author'] : get_current_user_id(),
			'comment_status' => get_default_comment_status( $post_type ),
			'ping_status'    => get_default_comment_status( $post_type, 'pingback' ),
			'post_date'      => current_time( 'mysql' ),
			'post_date_gmt'  => current_time( 'mysql', true ),
			'guid'           => 'urn:uuid:' . wp_generate_uuid4(),
		);

		$reservations = new PostIdentityReservations();
		$locked       = $reservations->acquire_lock( $identity['identity_hash'] );
		if ( is_wp_error( $locked ) ) {
			return new \WP_Error( $locked->get_error_code(), $locked->get_error_message(), (array) $locked->get_error_data() + array( 'status' => 503 ) );
		}

		$result   = array();
		$released = false;
		try {
			$reservation = $reservations->reserve_and_resolve(
				$post_type,
				$identity_meta,
				$explicit_post_id,
				(int) $slug_fallback_id,
				$shell
			);
			if ( is_wp_error( $reservation ) ) {
				$result = new \WP_Error( $reservation->get_error_code(), $reservation->get_error_message(), (array) $reservation->get_error_data() + array( 'status' => 500 ) );
			} else {
				do_action( 'datamachine_upsert_post_identity_before_population', (int) $reservation['post_id'] );

				$result = self::execute_resolved_write( $context, (int) $reservation['post_id'], $reservation, $reservations );
			}
		} catch ( \Throwable ) {
			try {
				$reservations->record_error( $identity['identity_hash'], 'identity_population_exception' );
			} catch ( \Throwable $diagnostic_exception ) {
				// Diagnostic persistence must not replace the retryable ability result.
				unset( $diagnostic_exception );
			}
			$result = new \WP_Error(
				'identity_population_exception',
				'Post identity population failed unexpectedly; retry is required.',
				array(
					'status'    => 500,
					'retryable' => true,
				)
			);
		} finally {
			try {
				$released = $reservations->release_lock( $identity['identity_hash'] );
			} catch ( \Throwable ) {
				$released = false;
			}
		}

		if ( ! $released ) {
			return new \WP_Error(
				'identity_lock_release_uncertain',
				'Post identity lock release is uncertain; retry is required.',
				array(
					'status'    => 500,
					'retryable' => true,
				)
			);
		}

		return $result;
	}

	/**
	 * Populate or update one already-resolved post through normal WordPress APIs.
	 *
	 * @param array                         $context      Normalized write context.
	 * @param int                           $existing_id  Existing or linked post ID.
	 * @param array|null                    $reservation Reservation outcome.
	 * @param PostIdentityReservations|null $reservations Reservation repository.
	 * @return array
	 */
	private static function execute_resolved_write(
		array $context,
		int $existing_id,
		?array $reservation = null,
		?PostIdentityReservations $reservations = null
	): array|\WP_Error {
		$post_type         = $context['post_type'];
		$title             = $context['title'];
		$stored_content    = $context['stored_content'];
		$slug              = $context['slug'];
		$parent_id         = $context['parent_id'];
		$content_hash      = $context['content_hash'];
		$raw_source        = $context['raw_source'];
		$source_url        = $context['source_url'];
		$original_date_gmt = $context['original_date_gmt'];
		$post_status       = $context['post_status'];
		$post_author       = $context['post_author'];
		$post_excerpt      = $context['post_excerpt'];
		$taxonomies        = $context['taxonomies'];
		$meta_input        = $context['meta_input'];
		$has_reservation   = null !== $reservation && $reservations instanceof PostIdentityReservations;
		$post              = $existing_id > 0 ? get_post( $existing_id ) : null;

		// A shell allocated by this request's own reservation is a create, which
		// authorize_request() already covered. Every other resolved post is an
		// update and must be editable by the acting principal.
		$is_own_allocation = $has_reservation && ! empty( $reservation['allocated'] );
		$is_update         = $existing_id > 0 && ! $is_own_allocation && $post instanceof \WP_Post;

		// Updates keep the stored status unless the caller supplied one; a
		// supplied publish/future/private status was gated by authorize_request().
		if ( '' === $post_status ) {
			$post_status = $is_update ? (string) $post->post_status : 'publish';
		}

		if ( $existing_id > 0 && ! $is_own_allocation ) {
			$authorized = self::authorize_existing_post( $existing_id, $post_status );
			if ( is_wp_error( $authorized ) ) {
				return $authorized;
			}
		}

		// Idempotency check. Parent/slug/status changes still need a write even
		// when the content hash is unchanged.
		if ( $existing_id > 0 && '' !== $content_hash ) {
			$stored_hash = get_post_meta( $existing_id, self::META_CONTENT_HASH, true );
			$same_parent = ! $post instanceof \WP_Post || $parent_id <= 0 || (int) $post->post_parent === $parent_id;
			$same_slug   = ! $post instanceof \WP_Post || '' === $slug || (string) $post->post_name === $slug;
			$same_status = ! $post instanceof \WP_Post || (string) $post->post_status === $post_status;

			$identity_complete = ! $has_reservation
				|| (string) get_post_meta( $existing_id, $reservation['identity']['meta_key'], true ) === $reservation['identity']['meta_value'];
			if ( $stored_hash === $content_hash && $same_parent && $same_slug && $same_status && $identity_complete ) {
				self::applySourceMetadata( $existing_id, $source_url, $original_date_gmt );
				if ( $has_reservation ) {
					$completed = $reservations->mark_complete( $reservation['identity'], $existing_id );
					if ( is_wp_error( $completed ) ) {
						return new \WP_Error( $completed->get_error_code(), $completed->get_error_message(), (array) $completed->get_error_data() + array( 'status' => 500 ) );
					}
				}
				$post_title = $post instanceof \WP_Post ? $post->post_title : $title;
				return array(
					'success'  => true,
					'action'   => 'no_change',
					'message'  => sprintf( 'No change: %s', $post_title ),
					'post_id'  => $existing_id,
					'post_url' => get_permalink( $existing_id ),
					'path'     => ResolvePostByPath::build_path( $existing_id ),
				);
			}
		}

		if ( $post instanceof \WP_Post && 'trash' === $post->post_status && 'trash' !== $post_status ) {
			$untrashed = wp_untrash_post( $existing_id );
			if ( ! $untrashed || 'trash' === get_post_status( $existing_id ) ) {
				return new \WP_Error( 'post_untrash_failed', 'Post could not be restored from the Trash.', array( 'status' => 500 ) );
			}
		}

		// Build post data. wp_insert_post() runs wp_unslash() over its input,
		// so text fields are slashed first; otherwise backslashes in content
		// are lost, which breaks block comment JSON (an escaped quote \" in an
		// attribute becomes a bare " and the block's attrs parse as null).
		$post_data = array(
			'post_type'    => $post_type,
			'post_title'   => (string) wp_slash( (string) $title ),
			'post_content' => (string) wp_slash( (string) $stored_content ),
			'post_status'  => $post_status,
		);

		if ( '' !== $slug ) {
			$post_data['post_name'] = $slug;
		}

		if ( '' !== $post_excerpt ) {
			$post_data['post_excerpt'] = (string) wp_slash( (string) $post_excerpt );
		}

		if ( $parent_id > 0 ) {
			$post_data['post_parent'] = $parent_id;
		}

		if ( null !== $original_date_gmt ) {
			$post_data['post_date_gmt'] = $original_date_gmt;
			$post_data['post_date']     = get_date_from_gmt( $original_date_gmt );
		} elseif ( $post instanceof \WP_Post && '0000-00-00 00:00:00' !== $post->post_date ) {
			/*
			 * Carry the stored publication date forward.
			 *
			 * Updates here go through wp_insert_post() with an ID rather than
			 * wp_update_post(), because the reservation flow needs the insert
			 * path. wp_update_post() is the function that merges omitted
			 * fields with the existing row; wp_insert_post() does not, and
			 * wp_resolve_post_date() has no update branch:
			 *
			 *   // If the date is empty, set the date to now.
			 *   if ( empty( $post_date ) || '0000-00-00 00:00:00' === $post_date ) {
			 *
			 * So omitting post_date on an update silently restamps the post to
			 * the moment of the write. For a caller that re-upserts unchanged
			 * content on a schedule, that rewrites the date every pass, fires
			 * post_updated, and turns a no-op into a publish -> publish
			 * transition for everything listening.
			 *
			 * Measured on the events site before this fix: 37,703 posts
			 * carrying _wp_old_date, one with six separate rewrites.
			 */
			$post_data['post_date'] = $post->post_date;
			if ( '0000-00-00 00:00:00' !== $post->post_date_gmt ) {
				$post_data['post_date_gmt'] = $post->post_date_gmt;
			}
		}

		if ( $existing_id > 0 ) {
			$post_data['ID'] = $existing_id;
			$was_allocated   = $has_reservation && ! empty( $reservation['allocated'] );
			$action          = $was_allocated ? 'created' : 'updated';
			if ( $was_allocated ) {
				$post_data['post_author']    = $reservation['shell']['post_author'];
				$post_data['comment_status'] = $reservation['shell']['comment_status'];
				$post_data['ping_status']    = $reservation['shell']['ping_status'];
			} elseif ( $post instanceof \WP_Post ) {
				$post_data = self::carry_existing_fields( $post_data, $post );
			}
		} else {
			$action = 'created';
			if ( $post_author > 0 ) {
				$post_data['post_author'] = $post_author;
			}
		}

		// Merge caller-supplied meta_input.
		$all_meta = is_array( $meta_input ) ? $meta_input : array();
		if ( $has_reservation ) {
			$all_meta[ $reservation['identity']['meta_key'] ] = wp_slash( $reservation['identity']['meta_value'] );
		}

		if ( '' !== $content_hash ) {
			$all_meta[ self::META_CONTENT_HASH ] = $content_hash;
		}

		if ( '' !== $raw_source ) {
			$all_meta[ self::META_RAW_SOURCE ] = $raw_source;
		}

		if ( '' !== $source_url ) {
			$all_meta[ PostTracking::SOURCE_URL_META_KEY ] = $source_url;
		}

		if ( null !== $original_date_gmt ) {
			$all_meta[ self::META_ORIGINAL_DATE_GMT ] = $original_date_gmt;
		}

		if ( ! empty( $all_meta ) ) {
			$post_data['meta_input'] = $all_meta;
		}

		$id = wp_insert_post( $post_data, true );

		if ( is_wp_error( $id ) ) {
			if ( $has_reservation ) {
				$reservations->record_error( $reservation['identity']['identity_hash'], (string) $id->get_error_code() );
			}
			return new \WP_Error( 'post_write_failed', $id->get_error_message(), array( 'status' => 500 ) );
		}

		// Assign taxonomies.
		if ( is_array( $taxonomies ) && ! empty( $taxonomies ) ) {
			foreach ( $taxonomies as $taxonomy => $terms ) {
				if ( ! taxonomy_exists( $taxonomy ) ) {
					continue;
				}
				$term_ids = array();
				$terms    = is_array( $terms ) ? $terms : array( $terms );

				foreach ( $terms as $term ) {
					if ( is_numeric( $term ) ) {
						$term_ids[] = (int) $term;
					} else {
						$existing = get_term_by( 'name', $term, $taxonomy );
						if ( ! $existing ) {
							$existing = get_term_by( 'slug', sanitize_title( $term ), $taxonomy );
						}
						if ( $existing instanceof \WP_Term ) {
							$term_ids[] = (int) $existing->term_id;
						} elseif ( self::can_create_terms( $taxonomy ) ) {
							// Create term if not found.
							$result = wp_insert_term( $term, $taxonomy );
							if ( is_array( $result ) ) {
								$term_ids[] = (int) $result['term_id'];
							}
						}
					}
				}

				if ( ! empty( $term_ids ) ) {
					wp_set_object_terms( (int) $id, $term_ids, $taxonomy );
				}
			}
		}

		if ( $has_reservation ) {
			$completed = $reservations->mark_complete( $reservation['identity'], (int) $id );
			if ( is_wp_error( $completed ) ) {
				return new \WP_Error( $completed->get_error_code(), $completed->get_error_message(), (array) $completed->get_error_data() + array( 'status' => 500 ) );
			}
		}

		$post       = get_post( (int) $id );
		$post_title = $post instanceof \WP_Post ? $post->post_title : $title;

		return array(
			'success'  => true,
			'action'   => $action,
			'message'  => sprintf( '%s: %s', ucfirst( $action ), $post_title ),
			'post_id'  => (int) $id,
			'post_url' => get_permalink( (int) $id ),
			'path'     => ResolvePostByPath::build_path( (int) $id ),
		);
	}

	/**
	 * Carry stored fields the caller did not supply onto an update.
	 *
	 * wp_insert_post() with an ID does not merge omitted fields with the
	 * stored row (wp_update_post() does): an empty author becomes the current
	 * user, and password, parent, excerpt, comment and ping status fall back
	 * to defaults. Keep the stored values unless the request set them.
	 *
	 * @param array    $post_data Post data built from the request.
	 * @param \WP_Post $post      Stored post.
	 * @return array
	 */
	private static function carry_existing_fields( array $post_data, \WP_Post $post ): array {
		$carried = array(
			'post_author'    => (int) $post->post_author,
			'post_password'  => (string) wp_slash( (string) $post->post_password ),
			'post_parent'    => (int) $post->post_parent,
			'post_excerpt'   => (string) wp_slash( (string) $post->post_excerpt ),
			'post_name'      => (string) $post->post_name,
			'comment_status' => (string) $post->comment_status,
			'ping_status'    => (string) $post->ping_status,
			'menu_order'     => (int) $post->menu_order,
		);

		// A trashed post's stored slug carries core's `__trashed` suffix. Let the
		// write derive the slug again (as before) instead of keeping the suffix.
		if ( 'trash' === $post->post_status || str_ends_with( (string) $post->post_name, '__trashed' ) ) {
			unset( $carried['post_name'] );
		}

		foreach ( $carried as $field => $value ) {
			if ( ! array_key_exists( $field, $post_data ) ) {
				$post_data[ $field ] = $value;
			}
		}

		return $post_data;
	}

	/**
	 * Apply source metadata to an existing post when content is unchanged.
	 *
	 * @param int         $post_id           Post ID.
	 * @param string      $source_url        Source URL.
	 * @param string|null $original_date_gmt Original source date.
	 */
	private static function applySourceMetadata( int $post_id, string $source_url, ?string $original_date_gmt ): void {
		$update = array( 'ID' => $post_id );

		if ( '' !== $source_url ) {
			update_post_meta( $post_id, PostTracking::SOURCE_URL_META_KEY, $source_url );
		}

		if ( null !== $original_date_gmt ) {
			update_post_meta( $post_id, self::META_ORIGINAL_DATE_GMT, $original_date_gmt );
			$update['post_date_gmt'] = $original_date_gmt;
			$update['post_date']     = get_date_from_gmt( $original_date_gmt );
		}

		if ( count( $update ) > 1 ) {
			wp_update_post( $update );
		}
	}

	/**
	 * Resolve an existing post by the provided identity fields.
	 *
	 * Priority: post_id > slug+parent_id. Identity meta resolves through
	 * PostIdentityReservations, never through this lookup.
	 *
	 * @param int    $post_id      Explicit post ID.
	 * @param string $slug         Post slug.
	 * @param int    $parent_id    Parent post ID.
	 * @param string $post_type    Post type.
	 * @return int|\WP_Error Existing post ID, 0 if not found, or WP_Error.
	 */
	private static function resolve_existing_post(
		int $post_id,
		string $slug,
		int $parent_id,
		string $post_type
	) {
		// 1. Explicit post_id.
		if ( $post_id > 0 ) {
			$post             = get_post( $post_id );
			$actual_post_type = is_object( $post ) ? (string) $post->post_type : '';
			if ( $actual_post_type === $post_type ) {
				return $post_id;
			}
			return new \WP_Error(
				'not_found',
				sprintf( 'Post #%d not found or wrong post type.', $post_id )
			);
		}

		// 2. Slug + parent_id.
		if ( '' !== $slug ) {
			$args = array(
				'post_type'      => $post_type,
				'post_status'    => 'any',
				'name'           => $slug,
				'post_parent'    => $parent_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			);

			$query = new \WP_Query( $args );
			if ( ! empty( $query->posts ) ) {
				$found = $query->posts[0];
				return $found instanceof \WP_Post ? (int) $found->ID : (int) $found;
			}
		}

		return 0;
	}
}
