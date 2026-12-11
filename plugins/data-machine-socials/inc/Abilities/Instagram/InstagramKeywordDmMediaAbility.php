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
use DataMachineSocials\Auth\AccountAccess;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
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
				'account'   => AccountAccess::SCHEMA,
				'media_id'  => array(
					'type'        => 'string',
					'description' => __( 'Instagram media ID', 'data-machine-socials' ),
				),
				'permalink' => array(
					'type'        => 'string',
					'description' => __( 'Instagram post permalink (resolved to a media ID over recent account media)', 'data-machine-socials' ),
				),
			);

			wp_register_ability(
				'datamachine/instagram-keyword-dm-enable',
				array(
					'label'               => __( 'Enable Instagram Keyword DM for Media', 'data-machine-socials' ),
					'description'         => __( 'Enable comment-keyword DMs on one Instagram media item (by media_id or permalink), with its destination link. No WordPress post required.', 'data-machine-socials' ),
					'category'            => 'datamachine-socials',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => $target + array(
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
							'account'      => AccountAccess::SCHEMA,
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
	public function checkPermission( ?array $input = null ): bool|\WP_Error {
		return AccountAccess::permission( $input, static fn() => PublishAuthorization::can_publish() );
	}

	/**
	 * Enable keyword DMs on one media item.
	 *
	 * @param array $input Enable request.
	 * @return array|\WP_Error
	 */
	public function enable( array $input ): array|\WP_Error {
		$account = (string) ( $input['account'] ?? '' );
		$allowed = $this->authorizeAccount( $account );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$target = $this->resolveTarget( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		$destination = trim( (string) ( $input['destination_url'] ?? '' ) );
		if ( '' !== $destination && ! wp_http_validate_url( $destination ) ) {
			return new \WP_Error( 'invalid_param', 'destination_url must be a valid http(s) URL', array( 'status' => 400 ) );
		}
		$post_id = absint( $input['post_id'] ?? 0 );
		if ( $post_id && ! get_post( $post_id ) ) {
			return new \WP_Error( 'invalid_post', 'Post not found', array( 'status' => 404 ) );
		}

		$allowed = AccountAccess::canEnableKeywordDm( $account, $target['media_id'] );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( '' !== $account ) {
			$owned = $this->checkMediaOwner( $target['media_id'], $account );
			if ( is_wp_error( $owned ) ) {
				return $owned;
			}
		}

		$patch = array(
			'enabled' => true,
			'source'  => (string) ( MediaKeywordDmConfig::get( $target['media_id'] )['source'] ?? 'manual' ),
		);
		if ( '' !== $destination ) {
			$patch['destination_url'] = $destination;
		}
		if ( $post_id ) {
			$patch['post_id'] = $post_id;
		}
		if ( '' !== $target['permalink'] ) {
			$patch['permalink'] = $target['permalink'];
		}
		foreach ( array( 'keywords', 'template', 'title', 'public_reply', 'public_reply_text' ) as $key ) {
			if ( array_key_exists( $key, $input ) && null !== $input[ $key ] && '' !== $input[ $key ] ) {
				$patch[ $key ] = $input[ $key ];
			}
		}

		$saved = MediaKeywordDmConfig::save( $target['media_id'], $patch, $account );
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
		$account = (string) ( $input['account'] ?? '' );
		$allowed = $this->authorizeAccount( $account );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$target = $this->resolveTarget( $input );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		$saved = MediaKeywordDmConfig::disable( $target['media_id'], $account );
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
	public function listConfigs( $input = array() ): array|\WP_Error {
		$input   = is_array( $input ) ? $input : array();
		$account = (string) ( $input['account'] ?? '' );
		$allowed = $this->authorizeAccount( $account );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$configs = array_values( MediaKeywordDmConfig::forAccount( $account ) );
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

	private function authorizeAccount( string $account ): true|\WP_Error {
		if ( '' === $account ) {
			return true;
		}
		$auth = $this->resolveProvider( 'instagram', 'Instagram', false, InstagramAuth::class, $account );
		return is_wp_error( $auth ) ? $auth : true;
	}

	/** Check ownership before creating a campaign that can run without a user. */
	private function checkMediaOwner( string $media_id, string $account ): true|\WP_Error {
		$resolved = $this->resolveCredentials( 'instagram', 'Instagram', false, InstagramAuth::class, $account );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$user_id = $resolved['provider']->get_user_id();
		$result  = \DataMachine\Core\HttpClient::get(
			InstagramAuth::FB_API_URL . '/' . rawurlencode( $media_id ) . '?' . http_build_query(
				array(
					'fields'       => 'owner',
					'access_token' => $resolved['token'],
				)
			),
			array( 'context' => 'Instagram Keyword DM Media Owner' )
		);
		$body    = ! empty( $result['success'] ) ? json_decode( $result['data'], true ) : null;
		return $user_id && (string) ( $body['owner']['id'] ?? '' ) === $user_id ? true : AccountAccess::denied();
	}

	/**
	 * Resolve `media_id` or `permalink` input to a media ID.
	 *
	 * @param array $input Request input.
	 * @return array{media_id: string, permalink: string}|\WP_Error
	 */
	private function resolveTarget( array $input ): array|\WP_Error {
		$media_id  = trim( sanitize_text_field( (string) ( $input['media_id'] ?? '' ) ) );
		$permalink = trim( (string) ( $input['permalink'] ?? '' ) );

		if ( '' !== $media_id ) {
			if ( '' === MediaKeywordDmConfig::normalize_media_id( $media_id ) ) {
				return new \WP_Error( 'invalid_media_id', 'media_id is not a valid Instagram media ID', array( 'status' => 400 ) );
			}

			return array(
				'media_id'  => $media_id,
				'permalink' => '' !== $permalink ? esc_url_raw( $permalink ) : '',
			);
		}

		if ( '' === $permalink ) {
			return new \WP_Error( 'missing_param', 'media_id or permalink is required', array( 'status' => 400 ) );
		}

		$resolved = $this->resolvePermalink( $permalink, (string) ( $input['account'] ?? '' ) );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		return array(
			'media_id'  => $resolved,
			'permalink' => esc_url_raw( $permalink ),
		);
	}

	/**
	 * Resolve a permalink to a media ID: stored configs first, then the
	 * account's recent media via datamachine/instagram-read.
	 *
	 * @param string $permalink Instagram post URL.
	 * @return string|\WP_Error Media ID.
	 */
	public function resolvePermalink( string $permalink, string $account = '' ): string|\WP_Error {
		$allowed = $this->authorizeAccount( $account );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$shortcode = self::shortcode( $permalink );
		if ( '' === $shortcode ) {
			return new \WP_Error( 'invalid_permalink', 'permalink must be an Instagram post URL like https://www.instagram.com/p/<shortcode>/', array( 'status' => 400 ) );
		}

		foreach ( MediaKeywordDmConfig::forAccount( $account ) as $media_id => $config ) {
			if ( self::shortcode( (string) ( $config['permalink'] ?? '' ) ) === $shortcode ) {
				return (string) $media_id;
			}
		}

		$reader = new InstagramReadAbility();
		$after  = '';
		for ( $page = 0; $page < self::PERMALINK_MAX_PAGES; $page++ ) {
			$request = array(
				'account' => $account,
				'action'  => 'list',
				'limit'   => self::PERMALINK_PAGE_SIZE,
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
