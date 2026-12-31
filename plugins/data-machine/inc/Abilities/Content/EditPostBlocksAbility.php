<?php
/**
 * Edit Post Blocks Ability
 *
 * Surgical find/replace within specific Gutenberg blocks by index.
 * Parses → edits targeted blocks → sanitizes → saves. The write
 * primitive for block-level content editing.
 *
 * @package DataMachine\Abilities\Content
 * @since 0.28.0
 */

namespace DataMachine\Abilities\Content;

use DataMachine\Core\Content\ContentFormat;
use DataMachine\Engine\AI\Actions\PendingActionHelper;

defined( 'ABSPATH' ) || exit;

class EditPostBlocksAbility {

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->registerAbility();
		self::$registered = true;
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/edit-post-blocks',
				array(
					'label'               => __( 'Edit Post Blocks', 'data-machine' ),
					'description'         => __( 'Surgical find/replace within specific Gutenberg blocks by index', 'data-machine' ),
					'category'            => 'datamachine-content',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'post_id', 'edits' ),
						'properties' => array(
							'post_id' => array(
								'type'        => 'integer',
								'description' => __( 'Post ID to edit', 'data-machine' ),
							),
							'blog_id' => array(
								'type'        => 'integer',
								'description' => __( 'Optional. Multisite blog ID the post lives on. Omit to use the current site. The edit (and its preview/apply) runs in that blog\'s context.', 'data-machine' ),
							),
							'edits'   => array(
								'type'        => 'array',
								'description' => __( 'Array of edit operations', 'data-machine' ),
								'items'       => array(
									'type'       => 'object',
									'required'   => array( 'block_index', 'find', 'replace' ),
									'properties' => array(
										'block_index' => array(
											'type'        => 'integer',
											'description' => __( 'Zero-based block index to edit', 'data-machine' ),
										),
										'find'        => array(
											'type'        => 'string',
											'description' => __( 'Text to find within the block', 'data-machine' ),
										),
										'replace'     => array(
											'type'        => 'string',
											'description' => __( 'Replacement text', 'data-machine' ),
										),
									),
								),
							),
							'preview' => array(
								'type'        => 'boolean',
								'description' => __( 'When true, return diff preview without applying changes', 'data-machine' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'         => array( 'type' => 'boolean' ),
							'post_id'         => array( 'type' => 'integer' ),
							'post_url'        => array( 'type' => 'string' ),
							'changes_applied' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'object' ),
							),
							'error'           => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'execute' ),
					'permission_callback' => array( PostBlocksPermission::class, 'check' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Execute the ability.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	public static function execute( array $input ): array|\WP_Error {
		return self::execute_with_pending_authorization( $input );
	}

	/** Apply a staged edit. Only the pending-action handler calls this, after using the approval's receipt. */
	public static function apply_approved( array $input ): array|\WP_Error {
		// Re-check edit_post for the acting principal right before writing:
		// capabilities may have changed since the action was staged.
		$can_edit = PostBlocksPermission::authorize_apply( $input );
		if ( is_wp_error( $can_edit ) ) {
			return $can_edit;
		}

		return self::execute_with_pending_authorization( $input, true );
	}

	/**
	 * @param array $input    Ability input.
	 * @param bool  $approved Whether this applies a staged edit. Only apply_approved() sets this.
	 */
	private static function execute_with_pending_authorization( array $input, bool $approved = false ): array|\WP_Error {
		// Resolve the target blog. On multisite the post may live on another
		// site than the one this request landed on; switch to it so the post
		// read and the eventual apply target the right post. blog_id rides
		// inside apply_input below so the resolve replay re-enters the same
		// context.
		//
		// IMPORTANT: pending-action STAGING must NOT happen inside this switch
		// — the store is per-blog and the resolve runs on the calling blog, so
		// staging is bracketed back to the origin blog via
		// BlogContext::run_on_origin() in the preview branch.
		$ctx = BlogContext::enter( $input );
		if ( is_wp_error( $ctx ) ) {
			return $ctx;
		}

		try {
			return self::execute_in_context( $input, $ctx, $approved );
		} finally {
			BlogContext::leave( $ctx );
		}
	}

	/**
	 * Execute the edit within the (already-resolved) blog context.
	 *
	 * @param array           $input    Ability input.
	 * @param array|\WP_Error $ctx      Blog context token from BlogContext::enter().
	 * @param bool            $approved Whether this applies a staged edit.
	 * @return array
	 */
	private static function execute_in_context( array $input, $ctx, bool $approved ): array|\WP_Error {
		$post_id = absint( $input['post_id'] ?? 0 );
		$blog_id = absint( $input['blog_id'] ?? 0 );
		$edits   = $input['edits'] ?? array();
		$preview = ! empty( $input['preview'] );

		if ( $post_id <= 0 ) {
			return new \WP_Error( 'invalid_edit_post_id', 'Valid post_id is required', array( 'status' => 400 ) );
		}

		if ( empty( $edits ) || ! is_array( $edits ) ) {
			return new \WP_Error( 'invalid_edit_operations', 'At least one edit operation is required', array( 'status' => 400 ) );
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error( 'edit_post_not_found', sprintf( 'Post #%d does not exist', $post_id ), array( 'status' => 404 ) );
		}

		$block_content = ContentFormat::storedToBlocks( (string) $post->post_content, (string) $post->post_type );
		if ( is_wp_error( $block_content ) ) {
			return self::content_format_error( $block_content, $post_id );
		}

		$blocks          = parse_blocks( $block_content );
		$original_blocks = $blocks;
		$total_blocks    = count( $blocks );
		$changes         = array();

		if ( $approved ) {
			$changed = StagedBlocks::verify( $blocks, $edits, (array) ( $input['original_blocks'] ?? array() ) );
			if ( null !== $changed ) {
				return $changed;
			}
		}

		foreach ( $edits as $edit ) {
			$block_index = $edit['block_index'] ?? null;
			$find        = $edit['find'] ?? '';
			$replace     = $edit['replace'] ?? '';

			if ( null === $block_index || '' === $find ) {
				$changes[] = array(
					'block_index' => $block_index,
					'success'     => false,
					'error'       => 'Missing required block_index or find parameter',
				);
				continue;
			}

			$block_index = absint( $block_index );

			if ( $block_index >= $total_blocks ) {
				$changes[] = array(
					'block_index' => $block_index,
					'success'     => false,
					'error'       => sprintf( 'Block index %d out of range (total: %d)', $block_index, $total_blocks ),
				);
				continue;
			}

			$inner_html = $blocks[ $block_index ]['innerHTML'] ?? '';

			if ( false === strpos( $inner_html, $find ) ) {
				$changes[] = array(
					'block_index' => $block_index,
					'find'        => mb_substr( $find, 0, 100 ),
					'success'     => false,
					'error'       => 'Target text not found in block',
				);
				continue;
			}

			$new_html                            = self::smart_text_replace( $inner_html, $find, $replace );
			$blocks[ $block_index ]['innerHTML'] = $new_html;

			// Also update innerContent entries that match.
			if ( ! empty( $blocks[ $block_index ]['innerContent'] ) ) {
				$blocks[ $block_index ]['innerContent'] = array_map(
					function ( $content ) use ( $find, $replace ) {
						if ( is_string( $content ) ) {
							return self::smart_text_replace( $content, $find, $replace );
						}
						return $content;
					},
					$blocks[ $block_index ]['innerContent']
				);
			}

			$changes[] = array(
				'block_index'    => $block_index,
				'block_name'     => $blocks[ $block_index ]['blockName'] ?? 'unknown',
				'find_length'    => strlen( $find ),
				'replace_length' => strlen( $replace ),
				'success'        => true,
			);
		}

		// Only save/preview if at least one edit succeeded.
		$successful = array_filter( $changes, fn( $c ) => ! empty( $c['success'] ) );

		if ( empty( $successful ) ) {
			return self::operations_failed_error( $post_id, $changes );
		}

		$new_content    = BlockSanitizer::sanitizeAndSerialize( $blocks );
		$stored_content = ContentFormat::blocksToStored( $new_content, (string) $post->post_type );
		if ( is_wp_error( $stored_content ) ) {
			return self::content_format_error( $stored_content, $post_id );
		}

		// --- Preview mode: stage pending action, return preview envelope ---
		if ( $preview ) {
			$action_id = PendingActionHelper::generate_id();

			// Stage only the operations that worked, so approval applies all or nothing.
			$edits     = array_values( array_intersect_key( array_values( $edits ), $successful ) );
			$originals = StagedBlocks::originals( $original_blocks, $edits );

			// Build per-edit diff data for the frontend.
			$diffs = array();
			foreach ( $edits as $edit ) {
				$block_index = absint( $edit['block_index'] ?? 0 );
				if ( $block_index < $total_blocks && ! empty( $edit['find'] ) ) {
					$diffs[] = array(
						'block_index'        => $block_index,
						'originalContent'    => $edit['find'],
						'replacementContent' => $edit['replace'] ?? '',
					);
				}
			}

			$diff = CanonicalDiffPreview::build(
				array(
					'action_id'           => $action_id,
					'diff_type'           => 'edit',
					'original_content'    => implode( "\n", array_column( $diffs, 'originalContent' ) ),
					'replacement_content' => implode( "\n", array_column( $diffs, 'replacementContent' ) ),
					'summary'             => 'Preview generated. Accept or reject to apply changes.',
					'items'               => $diffs,
				)
			);

			$title = '' !== $post->post_title ? $post->post_title : sprintf( '#%d', $post_id );
			// Stage on the ORIGIN (calling) blog: the pending-action store is
			// per-blog and the accept/resolve turn runs on the calling blog, so
			// the action must persist there — not in the target blog we're
			// currently switched into. The apply replay re-enters the target
			// blog via the stamped blog_id in apply_input.
			$envelope = BlogContext::run_on_origin(
				$ctx,
				static function () use ( $action_id, $post_id, $edits, $originals, $blog_id, $diff, $title ) {
					return PendingActionHelper::stage(
						array(
							'action_id'    => $action_id,
							'kind'         => 'edit_post_blocks',
							'summary'      => sprintf( 'Edit “%s”', $title ),
							'apply_input'  => BlogContext::with_blog_id(
								array(
									'post_id'         => $post_id,
									'edits'           => $edits,
									'original_blocks' => $originals,
								),
								$blog_id
							),
							'preview_data' => $diff,
							'context'      => BlogContext::with_blog_id( array( 'post_id' => $post_id ), $blog_id ),
						)
					);
				}
			);

			if ( empty( $envelope['staged'] ) ) {
				return new \WP_Error(
					'edit_preview_stage_failed',
					$envelope['error'] ?? 'Failed to stage preview.',
					array(
						'status'  => 500,
						'post_id' => $post_id,
					)
				);
			}

			return array_merge(
				$envelope,
				array(
					'success'         => true,
					'is_preview'      => true,
					'kind'            => 'edit_post_blocks',
					'preview'         => $diff,
					'post_id'         => $post_id,
					'changes_applied' => $changes,
				)
			);
		}

		// --- Normal mode: apply immediately ---
		$result = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => $stored_content,
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return new \WP_Error(
				'edit_post_update_failed',
				'Failed to save: ' . $result->get_error_message(),
				array(
					'status'        => 500,
					'post_id'       => $post_id,
					'wp_error_code' => $result->get_error_code(),
				)
			);
		}

		do_action(
			'datamachine_log',
			'info',
			sprintf( 'Block edits applied to post #%d (%d edits)', $post_id, count( $successful ) ),
			array(
				'post_id'     => $post_id,
				'edits_total' => count( $edits ),
				'edits_ok'    => count( $successful ),
			)
		);

		return array(
			'success'         => true,
			'post_id'         => $post_id,
			'post_url'        => get_permalink( $post_id ),
			'changes_applied' => $changes,
		);
	}

	private static function content_format_error( \WP_Error $error, int $post_id ): \WP_Error {
		return new \WP_Error(
			$error->get_error_code(),
			$error->get_error_message(),
			array_merge(
				array(
					'status'  => 500,
					'post_id' => $post_id,
				),
				is_array( $error->get_error_data() ) ? $error->get_error_data() : array()
			)
		);
	}

	private static function operations_failed_error( int $post_id, array $changes ): \WP_Error {
		return new \WP_Error(
			'edit_operations_failed',
			'No edits were applied — all operations failed',
			array(
				'status'          => 422,
				'post_id'         => $post_id,
				'changes_applied' => $changes,
			)
		);
	}

	/**
	 * HTML-aware text replacement.
	 *
	 * Splits content into HTML tags and text nodes, only performs
	 * replacement within text nodes. This prevents corruption of
	 * HTML attributes (href, class, src, etc.) when the search text
	 * matches attribute values.
	 *
	 * Ported from Wordsurf's edit_post tool.
	 *
	 * @since 0.58.0
	 *
	 * @param string $content        HTML content.
	 * @param string $find           Text to search for.
	 * @param string $replace        Replacement text.
	 * @param bool   $case_sensitive Case-sensitive search (default true).
	 * @return string Modified content.
	 */
	private static function smart_text_replace( string $content, string $find, string $replace, bool $case_sensitive = true ): string {
		// No HTML tags — simple replacement.
		if ( false === strpos( $content, '<' ) ) {
			return $case_sensitive
				? str_replace( $find, $replace, $content )
				: str_ireplace( $find, $replace, $content );
		}

		// Split into HTML tags and text nodes.
		$parts  = preg_split( '/(<[^>]+>)/', $content, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$result = '';

		foreach ( $parts as $part ) {
			// HTML tag — pass through untouched.
			if ( str_starts_with( $part, '<' ) && str_ends_with( $part, '>' ) ) {
				$result .= $part;
				continue;
			}

			// Text node — safe to replace.
			$result .= $case_sensitive
				? str_replace( $find, $replace, $part )
				: str_ireplace( $find, $replace, $part );
		}

		return $result;
	}
}
