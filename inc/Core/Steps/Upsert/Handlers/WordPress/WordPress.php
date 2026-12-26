<?php
/**
 * WordPress Update handler for post modification.
 *
 * Delegates to UpdateWordPressAbility for business logic.
 *
 * @package DataMachine\Core\Steps\Upsert\Handlers\WordPress
 */

namespace DataMachine\Core\Steps\Upsert\Handlers\WordPress;

use DataMachine\Core\EngineData;
use DataMachine\Core\Steps\Upsert\Handlers\UpsertHandler;
use DataMachine\Core\Steps\HandlerRegistrationTrait;
use DataMachine\Core\Steps\Upsert\Handlers\WordPress\WordPressSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WordPress extends UpsertHandler {
	use HandlerRegistrationTrait;

	public function __construct() {
		self::registerHandler(
			'wordpress_update',
			'upsert',
			self::class,
			'WordPress Update',
			'Update existing WordPress posts and pages',
			false,
			null,
			WordPressSettings::class,
			array( self::class, 'registerTools' )
		);
	}

	public static function registerTools( $tools, $handler_slug, $handler_config ) {
		if ( 'wordpress_update' === $handler_slug ) {
			$tools['wordpress_update'] = array(
				'class'                   => self::class,
				'client_context_bindings' => array( 'job_id' ),
				'method'                  => 'handle_tool_call',
				'handler'                 => 'wordpress_update',
				'description'             => 'Update an existing WordPress post. Supports surgical text find/replace, block-level edits by index, full content replacement, title updates, and taxonomy assignment. The target is the item fetched by the previous step.',
				'parameters'              => array(
					'type'       => 'object',
					'properties' => array(
						'content'       => array(
							'type'        => 'string',
							'description' => 'Full content replacement (replaces entire post content)',
						),
						'title'         => array(
							'type'        => 'string',
							'description' => 'New post title',
						),
						'updates'       => array(
							'type'        => 'array',
							'description' => 'Surgical find/replace operations on post content text (HTML-attribute-safe)',
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'find'    => array(
										'type'        => 'string',
										'description' => 'Text to find in post content',
									),
									'replace' => array(
										'type'        => 'string',
										'description' => 'Replacement text',
									),
								),
								'required'   => array( 'find', 'replace' ),
							),
						),
						'block_updates' => array(
							'type'        => 'array',
							'description' => 'Block-level find/replace targeting specific Gutenberg blocks by zero-based index',
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'block_index' => array(
										'type'        => 'integer',
										'description' => 'Zero-based index of the block to edit',
									),
									'find'        => array(
										'type'        => 'string',
										'description' => 'Text to find within the block',
									),
									'replace'     => array(
										'type'        => 'string',
										'description' => 'Replacement text',
									),
								),
								'required'   => array( 'block_index', 'find', 'replace' ),
							),
						),
						'taxonomies'    => array(
							'type'        => 'object',
							'description' => 'Taxonomy terms to assign (e.g. {"category": "News", "post_tag": ["update", "fix"]})',
						),
					),
				),
			);

			// The target URL is a tool argument only on sites that hook the
			// model-supplied target opt-in. resolveTargetUrl() still decides
			// per call; otherwise the job's fetched item is the target.
			if ( function_exists( 'has_filter' ) && has_filter( 'datamachine_wordpress_update_allow_unbound_target' ) ) {
				$tools['wordpress_update']['parameters']['properties']['source_url'] = array(
					'type'        => 'string',
					'description' => 'Permalink of the post to update. Only used when the previous step did not fetch an item.',
				);
			}
		}
		return $tools;
	}

	protected function executeUpsert( array $parameters, array $handler_config ): array {
		$job_id = $parameters['job_id'] ?? null;
		$target = self::resolveTargetUrl( $parameters, $job_id );
		if ( is_wp_error( $target ) ) {
			return array(
				'success'   => false,
				'error'     => $target->get_error_message(),
				'tool_name' => 'wordpress_update',
			);
		}
		$source_url = $target;

		$input = array(
			'source_url'    => $source_url,
			'title'         => $parameters['title'] ?? '',
			'content'       => $parameters['content'] ?? '',
			'updates'       => $parameters['updates'] ?? array(),
			'block_updates' => $parameters['block_updates'] ?? array(),
			'taxonomies'    => $parameters['taxonomies'] ?? array(),
			'job_id'        => $job_id,
		);

		$ability = wp_get_ability( 'datamachine/update-wordpress' );

		if ( ! $ability ) {
			return array(
				'success'   => false,
				'error'     => 'datamachine/update-wordpress ability not registered',
				'tool_name' => 'wordpress_update',
			);
		}

		$result = $ability->execute( $input );

		if ( is_wp_error( $result ) ) {
			do_action(
				'datamachine_log',
				'error',
				'WordPress Update: Ability execution failed',
				array(
					'job_id' => $job_id,
					'error'  => $result->get_error_message(),
				)
			);

			return array(
				'success'   => false,
				'error'     => $result->get_error_message(),
				'tool_name' => 'wordpress_update',
			);
		}

		if ( ! empty( $result['logs'] ) ) {
			foreach ( $result['logs'] as $log_entry ) {
				$level          = $log_entry['level'] ?? 'debug';
				$message        = $log_entry['message'] ?? 'WordPress Update log entry';
				$data           = $log_entry['data'] ?? array();
				$data['job_id'] = $job_id;
				do_action( 'datamachine_log', $level, $message, $data );
			}
		}

		if ( ! $result['success'] ) {
			return array(
				'success'   => false,
				'error'     => $result['error'] ?? 'WordPress post update failed',
				'tool_name' => 'wordpress_update',
			);
		}

		return array(
			'success'   => true,
			'data'      => array(
				'updated_id'       => $result['post_id'],
				'post_url'         => $result['post_url'] ?? '',
				'taxonomy_results' => $result['taxonomy_results'] ?? array(),
				'changes_applied'  => $result['changes_applied'] ?? array(),
			),
			'tool_name' => 'wordpress_update',
		);
	}

	/**
	 * Resolve the post URL this update may target.
	 *
	 * The job's fetched item (engine source_url) is authoritative. A
	 * model-supplied source_url is accepted only when it resolves to the same
	 * post. Without an engine item, a model-supplied URL is refused unless
	 * the datamachine_wordpress_update_allow_unbound_target filter opts in.
	 *
	 * @param array           $parameters Tool parameters (engine set by UpsertHandler).
	 * @param int|string|null $job_id     Job ID.
	 * @return string|\WP_Error Target URL or error.
	 */
	public static function resolveTargetUrl( array $parameters, $job_id ) {
		$engine     = $parameters['engine'] ?? null;
		$engine_url = $engine instanceof EngineData ? (string) $engine->getSourceUrl() : '';
		$model_url  = is_string( $parameters['source_url'] ?? null ) ? trim( $parameters['source_url'] ) : '';

		if ( '' !== $engine_url ) {
			if ( '' !== $model_url && $model_url !== $engine_url ) {
				$engine_post = (int) url_to_postid( $engine_url );
				if ( $engine_post <= 0 || (int) url_to_postid( $model_url ) !== $engine_post ) {
					return new \WP_Error(
						'wordpress_update_target_mismatch',
						'source_url must match the item fetched for this job.'
					);
				}
			}
			return $engine_url;
		}

		/**
		 * Whether wordpress_update may target a model-supplied URL when the job
		 * has no fetched item.
		 *
		 * @param bool            $allow     Default false.
		 * @param string          $model_url Model-supplied source_url.
		 * @param int|string|null $job_id    Job ID.
		 */
		$allow = '' !== $model_url && function_exists( 'apply_filters' )
			&& true === apply_filters( 'datamachine_wordpress_update_allow_unbound_target', false, $model_url, $job_id );
		if ( $allow ) {
			return $model_url;
		}

		return new \WP_Error(
			'wordpress_update_target_unbound',
			'WordPress Update needs a source_url from the item fetched for this job.'
		);
	}

	public static function get_label(): string {
		return __( 'WordPress Update', 'data-machine' );
	}
}
