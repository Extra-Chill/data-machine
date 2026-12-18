<?php
/**
 * Publish WordPress Ability
 *
 * Abilities API primitive for publishing WordPress posts.
 * Centralizes post creation, taxonomy assignment, and featured image handling.
 *
 * @package DataMachine\Abilities\Publish
 */

namespace DataMachine\Abilities\Publish;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Content\ContentFormat;
use DataMachine\Core\SourceDate;
use DataMachine\Core\WordPress\MediaLibraryImporter;
use DataMachine\Core\WordPress\PostTracking;
use DataMachine\Core\WordPress\WordPressPublishHelper;
use DataMachine\Core\WordPress\WordPressSettingsResolver;

defined( 'ABSPATH' ) || exit;

class PublishWordPressAbility {

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->registerAbilities();
		self::$registered = true;
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/publish-wordpress',
				array(
					'label'               => __( 'Publish WordPress Post', 'data-machine' ),
					'description'         => __( 'Pipeline publish handler: create WordPress posts with taxonomy assignment and featured images. Operator-only because it accepts server filesystem paths (featured_image_path) and pipeline job IDs. Non-pipeline callers (chat, agents, editorial tools) should use datamachine/upsert-post, which carries object-level capability checks.', 'data-machine' ),
					'category'            => 'datamachine-publishing',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'title', 'content', 'post_type' ),
						'properties' => array(
							'title'                  => array(
								'type'        => 'string',
								'description' => __( 'Post title', 'data-machine' ),
							),
							'content'                => array(
								'type'        => 'string',
								'description' => __( 'Post content in the format declared by content_format', 'data-machine' ),
							),
							'content_format'         => array(
								'type'        => 'string',
								'enum'        => array( 'html', 'markdown', 'blocks' ),
								'default'     => 'html',
								'description' => __( 'Format of the supplied content before storage conversion', 'data-machine' ),
							),
							'post_type'              => array(
								'type'        => 'string',
								'description' => __( 'WordPress post type', 'data-machine' ),
							),
							'post_status'            => array(
								'type'        => 'string',
								'default'     => 'draft',
								'description' => __( 'Post status (draft, publish, pending, private)', 'data-machine' ),
							),
							'post_author'            => array(
								'type'        => 'integer',
								'default'     => 0,
								'description' => __( 'Post author user ID (0 for current user)', 'data-machine' ),
							),
							'taxonomies'             => array(
								'type'        => 'object',
								'default'     => array(),
								'description' => __( 'Taxonomy terms to assign (taxonomy => array of term IDs or names)', 'data-machine' ),
							),
							'featured_image_path'    => array(
								'type'        => 'string',
								'default'     => '',
								'description' => __( 'Path to featured image file', 'data-machine' ),
							),
							'source_url'             => array(
								'type'        => 'string',
								'default'     => '',
								'description' => __( 'Source URL for attribution', 'data-machine' ),
							),
							'original_date_gmt'      => array(
								'type'        => 'string',
								'default'     => '',
								'description' => __( 'Original source publication date in GMT', 'data-machine' ),
							),
							'add_source_attribution' => array(
								'type'        => 'boolean',
								'default'     => true,
								'description' => __( 'Whether to append source attribution to content', 'data-machine' ),
							),
							'post_parent'            => array(
								'type'        => 'integer',
								'default'     => 0,
								'description' => __( 'Parent post ID for hierarchical post types (pages, etc.)', 'data-machine' ),
							),
							'job_id'                 => array(
								'type'        => 'integer',
								'default'     => null,
								'description' => __( 'Job ID for tracking', 'data-machine' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'               => array( 'type' => 'boolean' ),
							'post_id'               => array( 'type' => 'integer' ),
							'post_title'            => array( 'type' => 'string' ),
							'post_url'              => array( 'type' => 'string' ),
							'taxonomy_results'      => array( 'type' => 'object' ),
							'featured_image_result' => array( 'type' => 'object' ),
							'error'                 => array( 'type' => 'string' ),
							'logs'                  => array( 'type' => 'array' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Permission callback for ability.
	 *
	 * Intentionally gated on can_manage(): this is the pipeline publish
	 * handler, and its input accepts `featured_image_path` (a server
	 * filesystem path) and `job_id` (pipeline job linkage). Neither carries
	 * object-level capability checks, so it must not be opened to editorial
	 * roles. Non-pipeline callers should use datamachine/upsert-post, which
	 * enforces per-post and per-taxonomy WordPress capabilities.
	 *
	 * @return bool True if user has permission.
	 */
	public function checkPermission(): bool {
		return PermissionHelper::can_manage();
	}

	/**
	 * Execute WordPress publish ability.
	 *
	 * @param array $input Input parameters.
	 * @return array Result with post data or error.
	 */
	public function execute( array $input ): array|\WP_Error {
		$logs   = array();
		$config = $this->normalizeConfig( $input );

		$title                  = $config['title'];
		$content                = $config['content'];
		$content_format         = sanitize_key( $config['content_format'] );
		$content_format         = '' !== $content_format ? $content_format : 'html';
		$post_type              = $config['post_type'];
		$post_status            = $config['post_status'];
		$post_author            = $config['post_author'];
		$taxonomies             = $config['taxonomies'];
		$featured_image_path    = $config['featured_image_path'];
		$source_url             = $config['source_url'];
		$original_date_gmt      = $this->normalizeOriginalDateGmt( $config['original_date_gmt'] );
		$add_source_attribution = $config['add_source_attribution'];
		$job_id                 = $config['job_id'];

		if ( empty( $title ) || empty( $content ) ) {
			$logs[] = array(
				'level'   => 'error',
				'message' => 'WordPress: Missing required parameters',
				'data'    => array(
					'provided_parameters' => array_keys( $input ),
					'required_parameters' => array( 'title', 'content' ),
				),
			);
			return new \WP_Error(
				'publish_parameters_required',
				'Missing required parameters: title and content',
				array(
					'status'              => 400,
					'logs'                => $logs,
					'provided_parameters' => array_keys( $input ),
				)
			);
		}

		if ( empty( $post_type ) ) {
			$logs[] = array(
				'level'   => 'error',
				'message' => 'WordPress: Post type is required',
			);
			return new \WP_Error(
				'publish_post_type_required',
				'Post type is required',
				array(
					'status' => 400,
					'logs'   => $logs,
				)
			);
		}

		$content = wp_unslash( $content );

		if ( empty( trim( wp_strip_all_tags( $content ) ) ) ) {
			$logs[] = array(
				'level'   => 'error',
				'message' => 'WordPress: Content was empty after sanitization',
				'data'    => array(
					'original_content_length'  => strlen( $config['content'] ),
					'sanitized_content_length' => strlen( $content ),
				),
			);
			return new \WP_Error(
				'publish_content_empty',
				'Content was empty after sanitization',
				array(
					'status' => 422,
					'logs'   => $logs,
				)
			);
		}

		if ( $add_source_attribution && ! empty( $source_url ) ) {
			$content = WordPressPublishHelper::applySourceAttribution(
				$content,
				$source_url,
				array(
					'link_handling'  => 'append',
					'content_format' => $content_format,
				)
			);
		}

		$stored_content = ContentFormat::sourceToStored( $content, $content_format, $post_type );
		if ( is_wp_error( $stored_content ) ) {
			$logs[] = array(
				'level'   => 'error',
				'message' => 'WordPress: Content format conversion failed',
				'data'    => array(
					'content_format' => $content_format,
					'stored_format'  => ContentFormat::storedFormat( $post_type ),
					'error'          => $stored_content->get_error_message(),
				),
			);
			return new \WP_Error(
				$stored_content->get_error_code(),
				$stored_content->get_error_message(),
				array_merge(
					array(
						'status' => 422,
						'logs'   => $logs,
					),
					is_array( $stored_content->get_error_data() ) ? $stored_content->get_error_data() : array()
				)
			);
		}

		$content = $stored_content;
		if ( in_array( ContentFormat::storedFormat( $post_type ), array( 'html', 'blocks' ), true ) ) {
			$content = wp_filter_post_kses( $content );
		}

		$post_data = array(
			'post_title'   => sanitize_text_field( wp_unslash( $title ) ),
			'post_content' => $content,
			'post_status'  => $post_status,
			'post_type'    => $post_type,
			'post_author'  => WordPressSettingsResolver::getPostAuthor(
				array( 'post_author' => $post_author )
			),
		);

		if ( null !== $original_date_gmt ) {
			$post_data['post_date_gmt'] = $original_date_gmt;
			$post_data['post_date']     = get_date_from_gmt( $original_date_gmt );
		}

		// Support hierarchical post types (pages, custom hierarchical CPTs).
		$post_parent = (int) ( $config['post_parent'] ?? 0 );
		if ( $post_parent > 0 ) {
			$post_data['post_parent'] = $post_parent;
		}

		$logs[] = array(
			'level'   => 'debug',
			'message' => 'WordPress: Creating post',
			'data'    => array(
				'post_author'    => $post_data['post_author'],
				'post_status'    => $post_data['post_status'],
				'post_type'      => $post_data['post_type'],
				'content_format' => $content_format,
				'stored_format'  => ContentFormat::storedFormat( $post_type ),
				'title_length'   => strlen( $post_data['post_title'] ),
				'content_length' => strlen( $post_data['post_content'] ),
			),
		);

		$post_id = wp_insert_post( $post_data, true );

		if ( is_wp_error( $post_id ) ) {
			$logs[] = array(
				'level'   => 'error',
				'message' => 'WordPress: Post creation failed',
				'data'    => array(
					'error'     => $post_id->get_error_message(),
					'post_data' => $post_data,
				),
			);
			return new \WP_Error(
				'publish_post_creation_failed',
				'Post creation failed: ' . $post_id->get_error_message(),
				array(
					'status'        => 500,
					'logs'          => $logs,
					'wp_error_code' => $post_id->get_error_code(),
					'post_data'     => $post_data,
				)
			);
		}

		$logs[] = array(
			'level'   => 'debug',
			'message' => 'WordPress: Post created',
			'data'    => array( 'post_id' => $post_id ),
		);

		$taxonomy_results = array();
		if ( ! empty( $taxonomies ) && is_array( $taxonomies ) ) {
			foreach ( $taxonomies as $taxonomy => $terms ) {
				if ( ! is_array( $terms ) ) {
					$terms = array( $terms );
				}

				$term_ids = array();
				$errors   = array();
				foreach ( $terms as $term ) {
					if ( is_numeric( $term ) ) {
						$term_ids[] = intval( $term );
					} else {
						$term_obj = get_term_by( 'name', $term, $taxonomy );
						if ( ! $term_obj ) {
							$term_obj = get_term_by( 'slug', $term, $taxonomy );
						}
						if ( $term_obj ) {
							$term_ids[] = $term_obj->term_id;
						} else {
							$result = wp_insert_term( $term, $taxonomy );
							if ( is_wp_error( $result ) ) {
								$errors[] = array(
									'code'    => $result->get_error_code(),
									'message' => $result->get_error_message(),
									'term'    => $term,
								);
								continue;
							}
							$term_ids[] = $result['term_id'];
						}
					}
				}

				if ( ! empty( $term_ids ) ) {
					$set_result = wp_set_object_terms( $post_id, $term_ids, $taxonomy );
					if ( is_wp_error( $set_result ) ) {
						$errors[] = array(
							'code'     => $set_result->get_error_code(),
							'message'  => $set_result->get_error_message(),
							'term_ids' => $term_ids,
						);
					}
				}

				$taxonomy_results[ $taxonomy ] = array(
					'success'  => empty( $errors ),
					'term_ids' => $term_ids,
				);
				if ( ! empty( $errors ) ) {
					$taxonomy_results[ $taxonomy ]['errors'] = $errors;

					$logs[] = array(
						'level'   => 'warning',
						'message' => 'WordPress: Taxonomy assignment completed with errors',
						'data'    => array(
							'taxonomy' => $taxonomy,
							'errors'   => $errors,
						),
					);
				}
			}
		}

		if ( ! empty( $taxonomy_results ) ) {
			$logs[] = array(
				'level'   => 'debug',
				'message' => 'WordPress: Taxonomies processed',
				'data'    => $taxonomy_results,
			);
		}

		$featured_image_result = null;
		if ( ! empty( $featured_image_path ) && file_exists( $featured_image_path ) ) {
			$attachment_id = $this->attachImageToPost( $post_id, $featured_image_path );
			if ( $attachment_id ) {
				$featured_image_result = array(
					'success'        => true,
					'attachment_id'  => $attachment_id,
					'attachment_url' => wp_get_attachment_url( $attachment_id ),
				);
				$logs[]                = array(
					'level'   => 'debug',
					'message' => 'WordPress: Featured image attached',
					'data'    => array( 'attachment_id' => $attachment_id ),
				);
			}
		}

		if ( $job_id ) {
			datamachine_merge_engine_data(
				$job_id,
				array(
					'post_id'       => $post_id,
					'post_type'     => $post_type,
					'published_url' => get_permalink( $post_id ),
				)
			);
		}

		if ( ! empty( $source_url ) ) {
			update_post_meta( $post_id, PostTracking::SOURCE_URL_META_KEY, esc_url_raw( $source_url ) );
		}

		if ( null !== $original_date_gmt ) {
			update_post_meta( $post_id, '_datamachine_original_date_gmt', $original_date_gmt );
		}

		$logs[] = array(
			'level'   => 'debug',
			'message' => 'WordPress: Post published successfully',
			'data'    => array(
				'post_id'  => $post_id,
				'post_url' => get_permalink( $post_id ),
			),
		);

		return array(
			'success'               => true,
			'post_id'               => $post_id,
			'post_title'            => $title,
			'post_url'              => get_permalink( $post_id ),
			'taxonomy_results'      => $taxonomy_results,
			'featured_image_result' => $featured_image_result,
			'logs'                  => $logs,
		);
	}

	/**
	 * Normalize input configuration with defaults.
	 */
	private function normalizeConfig( array $input ): array {
		$defaults = array(
			'title'                  => '',
			'content'                => '',
			'post_type'              => '',
			'post_status'            => 'draft',
			'post_author'            => 0,
			'taxonomies'             => array(),
			'featured_image_path'    => '',
			'source_url'             => '',
			'original_date_gmt'      => '',
			'content_format'         => 'html',
			'add_source_attribution' => true,
			'post_parent'            => 0,
			'job_id'                 => null,
		);

		return array_merge( $defaults, $input );
	}

	/**
	 * Normalize an arbitrary source date into a MySQL GMT datetime.
	 *
	 * @param mixed $date Source date value.
	 * @return string|null MySQL GMT datetime or null when invalid.
	 */
	private function normalizeOriginalDateGmt( $date ): ?string {
		return SourceDate::normalizeGmt( $date );
	}

	/**
	 * Attach image to post as featured image.
	 */
	private function attachImageToPost( int $post_id, string $image_path ): ?int {
		$attachment_id = MediaLibraryImporter::sideloadLocalFile( $image_path, $post_id );
		if ( is_wp_error( $attachment_id ) ) {
			return null;
		}

		return set_post_thumbnail( $post_id, $attachment_id ) ? $attachment_id : null;
	}
}
