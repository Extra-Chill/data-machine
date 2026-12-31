<?php
/**
 * Instagram publish handler.
 *
 * Handles publishing content to Instagram with support for single images
 * and carousels (up to 20 images). Uses async container creation pattern.
 *
 * Ported from post-to-instagram plugin to data-machine-socials.
 *
 * @package DataMachineSocials
 * @subpackage Handlers\Instagram
 * @since 0.2.0
 */

namespace DataMachineSocials\Handlers\Instagram;

use DataMachine\Core\EngineData;
use DataMachine\Core\Steps\Publish\Handlers\PublishHandler;
use DataMachine\Core\Steps\HandlerRegistrationTrait;
use DataMachineSocials\Abilities\Instagram\InstagramPublishAbility;
use DataMachineSocials\KeywordDm\MediaKeywordDmConfig;
use Exception;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Instagram extends PublishHandler {

	use HandlerRegistrationTrait;

	public function __construct() {
		parent::__construct( 'instagram' );

		// Self-register with filters
		self::registerHandler(
			'instagram_publish',
			'publish',
			self::class,
			'Instagram',
			sprintf( 'Post content to Instagram with support for single images and carousels (up to %d images)', InstagramPublishAbility::MAX_CAROUSEL_IMAGES ),
			true,
			InstagramAuth::class,
			InstagramSettings::class,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Registry callback signature.
			function ( $handler_slug, $_handler_config, $_engine_data ) {
				return array(
					'instagram_publish' => array(
						'class'                   => self::class,
						'client_context_bindings' => array( 'job_id' ),
						'method'                  => 'handle_tool_call',
						'handler'                 => $handler_slug,
						'description'             => sprintf( 'Post content to Instagram. Supports single images and carousels (up to %d images). Images are processed async.', InstagramPublishAbility::MAX_CAROUSEL_IMAGES ),
						'parameters'              => array(
							'type'       => 'object',
							'properties' => array(
								'content'      => array(
									'type'        => 'string',
									'description' => 'The caption text to post to Instagram (max 2200 characters)',
								),
								'image_urls'   => array(
									'type'        => 'array',
									'description' => sprintf( 'Array of image URLs (2-%d for carousel, 1 for single image)', InstagramPublishAbility::MAX_CAROUSEL_IMAGES ),
									'maxItems'    => InstagramPublishAbility::MAX_CAROUSEL_IMAGES,
									'items'       => array(
										'type'   => 'string',
										'format' => 'uri',
									),
								),
								'aspect_ratio' => array(
									'type'        => 'string',
									'description' => 'Aspect ratio for images: 1:1, 4:5, 3:4, or 1.91:1',
									'enum'        => array( '1:1', '4:5', '3:4', '1.91:1' ),
									'default'     => '4:5',
								),
								'keyword_dm'   => array(
									'type'        => 'object',
									'description' => 'Optional: opt this post into comment-keyword DMs using flat fields (enabled, keywords, template, destination_url) or an ordered rules list. Destinations default to the source post URL.',
									'properties'  => array(
										'enabled' => array( 'type' => 'boolean' ),
										'rules'   => MediaKeywordDmConfig::rules_schema(),
									) + MediaKeywordDmConfig::flat_schema(),
								),
							),
							'required'   => array( 'content' ),
						),
					),
				);
			},
			'instagram',
			array(
				'charLimit'           => 2200,
				'maxImages'           => InstagramPublishAbility::MAX_CAROUSEL_IMAGES,
				'aspectRatios'        => array( '1:1', '4:5', '3:4', '1.91:1' ),
				'defaultAspectRatio'  => '4:5',
				'supportsCarousel'    => true,
				'supportsVideo'       => true,
				'supportedMediaKinds' => array( 'image', 'carousel', 'reel', 'story' ),
				'composer'            => array(
					'crossPostCompatible' => true,
					'mediaKinds'          => array( 'image', 'carousel', 'reel', 'story' ),
				),
				'capabilities'        => array(
					array(
						'slug'  => 'publish',
						'label' => 'Publish',
					),
					array(
						'slug'  => 'comments',
						'label' => 'Comments',
					),
					array(
						'slug'  => 'giveaway',
						'label' => 'Giveaway',
					),
				),
				'preview'             => array(
					'aspectRatio'     => '1:1',
					'captionPosition' => 'below',
					'previewSurface'  => 'square',
				),
			)
		);
	}

	protected function executePublish( array $parameters, array $handler_config ): array {
		$engine = $parameters['engine'] ?? null;
		if ( ! $engine instanceof EngineData ) {
			$engine = new EngineData( $parameters['engine_data'] ?? array(), $parameters['job_id'] ?? null );
		}

		// Resolve media from engine data — video takes priority (becomes a Reel).
		$media           = $this->resolveMediaUrls( $engine );
		$video_url       = $media['video_url'];
		$video_file_path = $media['video_file_path'];
		$image_url       = $media['image_url'];

		// Build image URLs array.
		$image_urls = array();
		if ( ! empty( $image_url ) ) {
			$image_urls[] = $image_url;
		}

		// If additional images provided in parameters.
		if ( ! empty( $parameters['image_urls'] ) && is_array( $parameters['image_urls'] ) ) {
			$image_urls = array_merge( $image_urls, $parameters['image_urls'] );
		}

		// Get aspect ratio from config or parameters.
		$aspect_ratio = $parameters['aspect_ratio'] ?? $handler_config['default_aspect_ratio'] ?? '4:5';

		// Auto-detect media_kind: if video is present, publish as Reel.
		$media_kind = 'image';
		if ( ! empty( $video_url ) ) {
			$media_kind = 'reel';
		}

		// Get content based on caption source setting.
		$content        = '';
		$caption_source = $handler_config['caption_source'] ?? 'content';

		switch ( $caption_source ) {
			case 'post_excerpt':
				$content = self::sourcePostField( $engine, 'excerpt' );
				$content = '' !== $content ? $content : ( $parameters['content'] ?? '' );
				break;
			case 'post_title':
				$content = self::sourcePostField( $engine, 'title' );
				$content = '' !== $content ? $content : ( $parameters['content'] ?? '' );
				break;
			case 'content':
			default:
				$content = $parameters['content'] ?? '';
				break;
		}

		$publish_input = array(
			'content'      => $content,
			'media_kind'   => $media_kind,
			'image_urls'   => $image_urls,
			'aspect_ratio' => $aspect_ratio,
			'source_url'   => $engine->getSourceUrl(),
		);

		// Pass video URL and file path for Reel publishing (file path enables pre-publish validation).
		if ( ! empty( $video_url ) ) {
			$publish_input['video_url']       = $video_url;
			$publish_input['video_file_path'] = $video_file_path;
		}

		$keyword_dm = self::keywordDmOptions( $parameters, $handler_config );
		if ( null !== $keyword_dm ) {
			$publish_input['keyword_dm'] = $keyword_dm;
			$source_post_id              = $publish_input['source_url'] ? url_to_postid( (string) $publish_input['source_url'] ) : 0;
			if ( $source_post_id > 0 ) {
				$publish_input['post_id'] = $source_post_id;
			}
		}

		$result = InstagramPublishAbility::execute_publish( $publish_input );
		if ( is_wp_error( $result ) ) {
			return $this->errorResponse( $result->get_error_message(), array( 'code' => $result->get_error_code() ), 'critical' );
		}

		if ( $result['success'] ) {
			return $this->successResponse(
				array(
					'media_id'    => $result['media_id'] ?? '',
					'media_kind'  => $result['media_kind'] ?? $media_kind,
					'permalink'   => $result['permalink'] ?? '',
					'content'     => $content,
					'image_count' => count( $image_urls ),
					'keyword_dm'  => $result['keyword_dm'] ?? null,
				)
			);
		}

		return $this->errorResponse(
			$result['error'] ?? 'Instagram publish failed',
			array(),
			'critical'
		);
	}

	/**
	 * Title or excerpt of the WordPress post the job is publishing from.
	 *
	 * Resolves the post from engine data `post_id`, falling back to the
	 * source URL. Returns an empty string when no post is found.
	 *
	 * @param EngineData $engine Engine data.
	 * @param string     $field  `title` or `excerpt`.
	 * @return string
	 */
	private static function sourcePostField( EngineData $engine, string $field ): string {
		$post_id = absint( $engine->get( 'post_id', 0 ) );
		if ( $post_id <= 0 ) {
			$source_url = $engine->getSourceUrl();
			$post_id    = $source_url ? url_to_postid( $source_url ) : 0;
		}
		if ( $post_id <= 0 ) {
			return '';
		}

		$value = 'excerpt' === $field ? get_the_excerpt( $post_id ) : get_the_title( $post_id );

		return trim( wp_strip_all_tags( html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * Keyword-DM publish options from the tool call or the handler settings.
	 *
	 * Opt-in: returns null unless the call passes `keyword_dm` or the flow's
	 * handler settings enable `keyword_dm_enabled`.
	 *
	 * @param array $parameters     Tool parameters.
	 * @param array $handler_config Handler settings.
	 * @return array|null
	 */
	public static function keywordDmOptions( array $parameters, array $handler_config ): ?array {
		if ( isset( $parameters['keyword_dm'] ) && is_array( $parameters['keyword_dm'] ) ) {
			return $parameters['keyword_dm'];
		}
		if ( empty( $handler_config['keyword_dm_enabled'] ) ) {
			return null;
		}

		return array_filter(
			array(
				'enabled'         => true,
				'keywords'        => (string) ( $handler_config['keyword_dm_keywords'] ?? '' ),
				'template'        => (string) ( $handler_config['keyword_dm_template'] ?? '' ),
				'destination_url' => (string) ( $handler_config['keyword_dm_destination_url'] ?? '' ),
			),
			static fn( $value ) => '' !== $value
		);
	}

	public static function get_label(): string {
		return __( 'Instagram', 'data-machine-socials' );
	}
}
