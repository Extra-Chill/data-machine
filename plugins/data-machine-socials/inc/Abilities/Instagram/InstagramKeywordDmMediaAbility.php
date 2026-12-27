<?php
/**
 * Instagram Comment-Keyword DM per-media abilities.
 *
 * Keyword DMs are opt-in per Instagram media item. These abilities manage the
 * media-keyed config store (MediaKeywordDmConfig), which needs no WordPress
 * post, so they work for already-live posts published outside Data Machine.
 *
 * Registers:
 * - datamachine/instagram-keyword-dm-enable   Enable (or update) one media item.
 * - datamachine/instagram-keyword-dm-disable  Disable one media item.
 * - datamachine/instagram-keyword-dm-list     List media-keyed configs.
 *
 * Media can be addressed by `media_id` or by `permalink`. Permalinks are
 * resolved to a media ID through datamachine/instagram-read (`list` action)
 * over the account's recent media, matching the permalink shortcode.
 *
 * @package    DataMachineSocials
 * @subpackage Abilities\Instagram
 */

namespace DataMachineSocials\Abilities\Instagram;

use DataMachineSocials\Abilities\AbstractSocialAbility;
use DataMachineSocials\KeywordDm\MediaKeywordDmConfig;
use DataMachineSocials\PublishAuthorization;

defined( 'ABSPATH' ) || exit;

/**
 * Enable, disable and list media-keyed keyword DM configs.
 */
class InstagramKeywordDmMediaAbility extends AbstractSocialAbility {

	/** Recent-media pages (100 items each) scanned when resolving a permalink. */
	const PERMALINK_MAX_PAGES = 5;

	const PERMALINK_PAGE_SIZE = 100;

	/**
	 * Register the abilities.
	 */
	public function __construct() {
		$this->registerAbility( $this->registerCallback(), true );
	}

	/**
	 * Build the ability registration callback.
	 */
	private function registerCallback(): callable {
		return function () {
			$result_schema = array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'data'    => array( 'type' => 'object' ),
					'error'   => array( 'type' => 'string' ),
				),
			);
			$target        = array(
				'media_id'  => array(
					'type'        => 'string',
					'description' => __( 'Instagram media ID', 'data-machine-socials' ),
				),
				'permalink' => array(
					'type'        => 'string',
					'description' => __( 'Instagram post permalink or live /stories/<user>/<id>/ URL', 'data-machine-socials' ),
				),
			);

			wp_register_ability(
				'datamachine/instagram-keyword-dm-enable',
				array(
					'label'               => __( 'Enable Instagram Keyword DM for Media', 'data-machine-socials' ),
					'description'         => __( 'Enable keyword DMs on an Instagram post or live story, with its destination link. No WordPress post required.', 'data-machine-socials' ),
					'category'            => 'datamachine-socials',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => $target + array(
							'is_story'          => array(
								'type'        => 'boolean',
								'description' => __( 'Resolve media_id against the account’s live stories.', 'data-machine-socials' ),
							),
							'rules'             => MediaKeywordDmConfig::rules_schema(),
							'destination_url'   => array(
								'type'        => 'string',
								'format'      => 'uri',
								'description' => __( 'Link sent in the DM (required unless post_id is given)', 'data-machine-socials' ),
							),
							'keywords'          => array(
								'type'        => array( 'string', 'array' ),
								'items'       => array( 'type' => 'string' ),
								'description' => __( 'Keyword(s), text or emoji. Required unless the site default keywords are set.', 'data-machine-socials' ),
							),
							'template'          => array(
								'type'        => 'string',
								'description' => __( 'DM template ({url}, {title}). Required unless the site default template is set.', 'data-machine-socials' ),
							),
							'title'             => array(
								'type'        => 'string',
								'description' => __( 'Optional {title} value', 'data-machine-socials' ),
							),
							'public_reply'      => array( 'type' => 'boolean' ),
							'public_reply_text' => array( 'type' => 'string' ),
							'post_id'           => array(
								'type'        => 'integer',
								'description' => __( 'Optional WordPress post; its permalink is the destination fallback', 'data-machine-socials' ),
							),
						),
					),
					'output_schema'       => $result_schema,
					'execute_callback'    => array( $this, 'enable' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);

			wp_register_ability(
				'datamachine/instagram-keyword-dm-disable',
				array(
					'label'               => __( 'Disable Instagram Keyword DM for Media', 'data-machine-socials' ),
					'description'         => __( 'Disable comment-keyword DMs on one Instagram media item (config is kept for re-enabling).', 'data-machine-socials' ),
					'category'            => 'datamachine-socials',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => $target,
					),
					'output_schema'       => $result_schema,
					'execute_callback'    => array( $this, 'disable' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);

			wp_register_ability(
				'datamachine/instagram-keyword-dm-list',
				array(
					'label'               => __( 'List Instagram Keyword DM Media', 'data-machine-socials' ),
					'description'         => __( 'List Instagram media items with a comment-keyword DM config.', 'data-machine-socials' ),
					'category'            => 'datamachine-socials',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'enabled_only' => array(
								'type'    => 'boolean',
								'default' => false,
							),
						),
					),
					'output_schema'       => $result_schema,
					'execute_callback'    => array( $this, 'listConfigs' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};
	}

	/**
	 * Same capability as publishing.
	 */
	public function checkPermission(): bool {
		return PublishAuthorization::can_publish();
	}

	/**
	 * Enable keyword DMs on one media item.
	 *
	 * @param array $input Enable request.
	 * @return array|\WP_Error
	 */
	public function enable( array $input ): array|\WP_Error {
		$target = $this->resolveTarget( $input, true );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		$post_id = absint( $input['post_id'] ?? 0 );
		if ( $post_id && ! get_post( $post_id ) ) {
			return new \WP_Error( 'invalid_post', 'Post not found', array( 'status' => 404 ) );
		}

		$current = MediaKeywordDmConfig::get( $target['media_id'] );
		$patch   = array(
			'enabled'  => true,
			'source'   => (string) ( $current['source'] ?? 'manual' ),
			'is_story' => ! empty( $target['is_story'] ) || ! empty( $current['is_story'] ),
		);
		if ( $post_id ) {
			$patch['post_id'] = $post_id;
		}
		if ( '' !== $target['permalink'] ) {
			$patch['permalink'] = $target['permalink'];
		}
		$current_has_rules = isset( $current['rules'] );
		if ( array_key_exists( 'rules', $input ) || $current_has_rules ) {
			// Preserve even empty flat fields here so the shared validator can reject mixing.
			$patch += array_intersect_key( $input, array_flip( array_merge( array( 'rules' ), MediaKeywordDmConfig::RULE_FIELDS ) ) );
		} else {
			foreach ( MediaKeywordDmConfig::RULE_FIELDS as $key ) {
				if ( isset( $input[ $key ] ) && '' !== $input[ $key ] ) {
					$patch[ $key ] = $input[ $key ];
				}
			}
		}

		$saved = MediaKeywordDmConfig::save( $target['media_id'], $patch );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		do_action( 'datamachine_log', 'info', 'Instagram keyword DM enabled for media', array( 'media_id' => $target['media_id'] ) );

		return array(
			'success' => true,
			'data'    => array(
				'media_id' => $target['media_id'],
				'config'   => $saved,
			),
		);
	}

	/**
	 * Disable keyword DMs on one media item.
	 *
	 * @param array $input Disable request.
	 * @return array|\WP_Error
	 */
	public function disable( array $input ): array|\WP_Error {
		$target = $this->resolveTarget( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		$saved = MediaKeywordDmConfig::disable( $target['media_id'] );
		if ( null === $saved ) {
			return new \WP_Error( 'not_found', 'No keyword DM config exists for media ' . $target['media_id'], array( 'status' => 404 ) );
		}

		do_action( 'datamachine_log', 'info', 'Instagram keyword DM disabled for media', array( 'media_id' => $target['media_id'] ) );

		return array(
			'success' => true,
			'data'    => array(
				'media_id' => $target['media_id'],
				'config'   => $saved,
			),
		);
	}

	/**
	 * List media-keyed configs.
	 *
	 * @param array|null $input List options.
	 * @return array
	 */
	public function listConfigs( $input = array() ): array {
		$input   = is_array( $input ) ? $input : array();
		$configs = array_values( MediaKeywordDmConfig::all() );
		if ( ! empty( $input['enabled_only'] ) ) {
			$configs = array_values( array_filter( $configs, static fn( $config ) => ! empty( $config['enabled'] ) ) );
		}

		return array(
			'success' => true,
			'data'    => array(
				'count' => count( $configs ),
				'media' => $configs,
			),
		);
	}

	/**
	 * Resolve `media_id` or `permalink` input to a media ID.
	 *
	 * @param array $input Request input.
	 * @param bool  $enable Whether to verify story IDs against live stories.
	 * @return array{media_id: string, permalink: string, is_story?: bool}|\WP_Error
	 */
	private function resolveTarget( array $input, bool $enable = false ): array|\WP_Error {
		$media_id  = trim( sanitize_text_field( (string) ( $input['media_id'] ?? '' ) ) );
		$permalink = trim( (string) ( $input['permalink'] ?? '' ) );

		if ( '' !== $media_id && '' === MediaKeywordDmConfig::normalize_media_id( $media_id ) ) {
			return new \WP_Error( 'invalid_media_id', 'media_id is not a valid Instagram media ID', array( 'status' => 400 ) );
		}

		$story_path = self::storyPath( $permalink );
		if ( $enable && ( '' !== $story_path || ! empty( $input['is_story'] ) || ! empty( MediaKeywordDmConfig::get( $media_id )['is_story'] ) ) ) {
			if ( '' === $story_path && '' === $media_id ) {
				return new \WP_Error( 'invalid_story_target', 'Provide a story media ID or Instagram story URL.', array( 'status' => 400 ) );
			}
			return $this->resolveLiveStory( $media_id, $story_path );
		}

		if ( '' !== $media_id ) {
			return array(
				'media_id'  => $media_id,
				'permalink' => '' !== $permalink ? esc_url_raw( $permalink ) : '',
			);
		}

		if ( '' === $permalink ) {
			return new \WP_Error( 'missing_param', 'media_id or permalink is required', array( 'status' => 400 ) );
		}

		if ( '' !== $story_path ) {
			// Allow disabling by a saved URL even after the story expires.
			foreach ( MediaKeywordDmConfig::all() as $id => $config ) {
				if ( ! empty( $config['is_story'] ) && self::storyPath( $config['permalink'] ?? '' ) === $story_path ) {
					return array(
						'media_id'  => (string) $id,
						'permalink' => $permalink,
					);
				}
			}
			return $this->resolveLiveStory( '', $story_path );
		}

		$resolved = $this->resolvePermalink( $permalink );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		return array(
			'media_id'  => $resolved,
			'permalink' => esc_url_raw( $permalink ),
		);
	}

	/**
	 * Compare against Graph IDs and canonical story paths, not arbitrary URLs.
	 *
	 * @return array{media_id: string, permalink: string, is_story: true}|\WP_Error
	 */
	private function resolveLiveStory( string $media_id, string $path ): array|\WP_Error {
		$reader = new InstagramReadAbility();
		$after  = '';
		for ( $page = 0; $page < self::PERMALINK_MAX_PAGES; ++$page ) {
			$result = $reader->execute( array(
				'action' => 'stories',
				'limit'  => self::PERMALINK_PAGE_SIZE,
				'after'  => $after,
			) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			foreach ( $result['data']['media'] as $item ) {
				$id        = MediaKeywordDmConfig::normalize_media_id( (string) ( $item['id'] ?? '' ) );
				$canonical = self::storyPath( (string) ( $item['permalink'] ?? '' ) );
				$fallback  = '/stories/' . strtolower( (string) ( $item['username'] ?? '' ) ) . '/' . $id;
				if ( '' === $id || ( '' !== $media_id && $id !== $media_id ) || ( '' !== $path && $path !== $canonical && $path !== $fallback ) ) {
					continue;
				}
				$matched_path = '' !== $path ? $path : $canonical;
				return array(
					'media_id'  => $id,
					'permalink' => $matched_path ? 'https://www.instagram.com' . $matched_path . '/' : '',
					'is_story'  => true,
				);
			}
			$after = (string) ( $result['data']['cursors']['after'] ?? '' );
			if ( empty( $result['data']['has_next'] ) || '' === $after ) {
				break;
			}
		}

		return new \WP_Error( 'story_not_found', 'No matching live story found on the connected Instagram account.', array( 'status' => 404 ) );
	}

	private static function storyPath( string $url ): string {
		$parts = wp_parse_url( $url );
		$path  = $parts['path'] ?? '';
		if ( ! in_array( strtolower( $parts['host'] ?? '' ), array( 'instagram.com', 'www.instagram.com' ), true )
			|| ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'https', 'http' ), true )
			|| ! preg_match( '#^/stories/[a-z0-9._]+/[0-9]+/?$#iD', $path ) ) {
			return '';
		}
		return strtolower( rtrim( $path, '/' ) );
	}

	/**
	 * Resolve a permalink to a media ID: stored configs first, then the
	 * account's recent media via datamachine/instagram-read.
	 *
	 * @param string $permalink Instagram post URL.
	 * @return string|\WP_Error Media ID.
	 */
	public function resolvePermalink( string $permalink ): string|\WP_Error {
		$shortcode = self::shortcode( $permalink );
		if ( '' === $shortcode ) {
			return new \WP_Error( 'invalid_permalink', 'permalink must be an Instagram post URL like https://www.instagram.com/p/<shortcode>/', array( 'status' => 400 ) );
		}

		foreach ( MediaKeywordDmConfig::all() as $media_id => $config ) {
			if ( self::shortcode( (string) ( $config['permalink'] ?? '' ) ) === $shortcode ) {
				return (string) $media_id;
			}
		}

		$reader = new InstagramReadAbility();
		$after  = '';
		for ( $page = 0; $page < self::PERMALINK_MAX_PAGES; $page++ ) {
			$request = array(
				'action' => 'list',
				'limit'  => self::PERMALINK_PAGE_SIZE,
			);
			if ( '' !== $after ) {
				$request['after'] = $after;
			}
			$result = $reader->execute( $request );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			foreach ( (array) ( $result['data']['media'] ?? array() ) as $item ) {
				if ( ! empty( $item['id'] ) && self::shortcode( (string) ( $item['permalink'] ?? '' ) ) === $shortcode ) {
					return (string) $item['id'];
				}
			}

			$after = (string) ( $result['data']['cursors']['after'] ?? '' );
			if ( empty( $result['data']['has_next'] ) || '' === $after ) {
				break;
			}
		}

		return new \WP_Error(
			'media_not_found',
			sprintf( 'No media with shortcode %s found in the account\'s recent media; pass --media-id instead.', $shortcode ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Extract the shortcode from an Instagram permalink (/p/, /reel/, /tv/).
	 *
	 * @param string $permalink Instagram URL.
	 */
	public static function shortcode( string $permalink ): string {
		if ( preg_match( '#instagram\.com/(?:[A-Za-z0-9._]+/)?(?:p|reels?|tv)/([A-Za-z0-9_-]+)#i', $permalink, $matches ) ) {
			return $matches[1];
		}

		return '';
	}
}
