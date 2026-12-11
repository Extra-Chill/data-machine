<?php
/**
 * Instagram post image primitive.
 *
 * Resolves a public Business/Creator Instagram post URL (or shortcode) to the
 * post's image bytes, so agents without a shell can read flyers. Returns the
 * image-result shape (`type: image`, `image_base64`, `mimeType`, …) that MCP
 * gateways convert into viewable image content.
 *
 * Another account's media cannot be read by ID through the Graph API, so the
 * post is located by paging the owner's Business Discovery media and matching
 * permalink shortcodes.
 *
 * @package DataMachineSocials
 */

namespace DataMachineSocials\Abilities\Instagram;

use DataMachine\Abilities\PermissionHelper;
use DataMachineSocials\Auth\AccountAccess;
use DataMachineSocials\Abilities\AbstractSocialAbility;
use DataMachineSocials\Auth\CredentialResolver;
use DataMachineSocials\Handlers\Facebook\FacebookAuth;
use DataMachineSocials\Handlers\Instagram\InstagramAccountSettings;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\PublishAuthorization;

defined( 'ABSPATH' ) || exit;

class InstagramPostImageAbility extends AbstractSocialAbility {
	public const MAX_EDGE  = 2000;
	public const MAX_BYTES = 20 * MB_IN_BYTES;
	public const MAX_PAGES = 4;

	private const PATH_KINDS = array( 'p', 'reel', 'reels', 'tv' );

	public function __construct() {
		$this->registerAbility( function () {
			wp_register_ability( 'datamachine-socials/instagram-post-image', array(
				'label'               => __( 'Instagram post image', 'data-machine-socials' ),
				'description'         => __( 'View the image of a public Business/Creator Instagram post (flyers, lineups, tour dates). Pass the post URL or shortcode; returns the image itself plus caption and slide_count. For carousels, call again with an integer `slide` to view another slide, or pass `slide: "all"` to list every slide (index, url, media_type, width/height when Instagram reports them) in one call without downloading images. Video/reel posts and video slides return the thumbnail.', 'data-machine-socials' ),
				'category'            => 'datamachine-socials',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'url' ),
					'properties' => array(
						'account'  => AccountAccess::SCHEMA,
						'url'      => array(
							'type'        => 'string',
							'description' => 'Instagram post/reel URL or bare shortcode.',
						),
						'username' => array(
							'type'        => 'string',
							'description' => 'Optional owner handle. Resolved from the URL or public post page when omitted.',
						),
						'slide'    => array(
							'anyOf'       => array(
								array(
									'type'    => 'integer',
									'minimum' => 0,
								),
								array(
									'type' => 'string',
									'enum' => array( 'all' ),
								),
							),
							'default'     => 0,
							'description' => '0-based carousel slide index, or "all" to return every slide\'s URL and metadata in one call.',
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'type'         => array( 'type' => 'string' ),
						'image_base64' => array( 'type' => 'string' ),
						'mimeType'     => array( 'type' => 'string' ),
						'url'          => array( 'type' => 'string' ),
						'final_url'    => array( 'type' => 'string' ),
						'width'        => array( 'type' => 'integer' ),
						'height'       => array( 'type' => 'integer' ),
						'slide'        => array( 'type' => 'integer' ),
						'slide_count'  => array( 'type' => 'integer' ),
						'media_type'   => array( 'type' => 'string' ),
						'permalink'    => array( 'type' => 'string' ),
						'caption'      => array( 'type' => 'string' ),
						'username'     => array( 'type' => 'string' ),
						'slides'       => array(
							'type'        => 'array',
							'description' => 'Only with slide "all": every slide in order.',
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'index'      => array( 'type' => 'integer' ),
									'url'        => array( 'type' => 'string' ),
									'media_type' => array( 'type' => 'string' ),
									'width'      => array( 'type' => 'integer' ),
									'height'     => array( 'type' => 'integer' ),
								),
							),
						),
					),
				),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => array( $this, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array( 'readonly' => true ),
				),
			) );
		}, true );
	}

	public function checkPermission( ?array $input = null ): bool|\WP_Error {
		return AccountAccess::permission( $input, static fn() => PublishAuthorization::can_edit() && PermissionHelper::can( 'use_tools' ) );
	}

	/**
	 * Parse a post URL or bare shortcode.
	 *
	 * @return array{shortcode:string,username:string}|null
	 */
	public static function parseInput( string $input ): ?array {
		$input = trim( $input );
		if ( '' === $input ) {
			return null;
		}
		if ( preg_match( '/^[A-Za-z0-9_-]{5,}$/', $input ) ) {
			return array(
				'shortcode' => $input,
				'username'  => '',
			);
		}
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $input ) ) {
			$input = 'https://' . $input;
		}
		$host = strtolower( (string) wp_parse_url( $input, PHP_URL_HOST ) );
		if ( ! preg_match( '/(^|\.)instagram\.com$/', $host ) && ! preg_match( '/(^|\.)instagr\.am$/', $host ) ) {
			return null;
		}
		$parts = array_values( array_filter( explode( '/', (string) wp_parse_url( $input, PHP_URL_PATH ) ) ) );
		foreach ( $parts as $i => $part ) {
			if ( in_array( strtolower( $part ), self::PATH_KINDS, true ) && isset( $parts[ $i + 1 ] ) && preg_match( '/^[A-Za-z0-9_-]+$/', $parts[ $i + 1 ] ) ) {
				$username = $i > 0 ? (string) InstagramAccountSettings::normalizeUsername( $parts[ $i - 1 ] ) : '';
				return array(
					'shortcode' => $parts[ $i + 1 ],
					'username'  => $username,
				);
			}
		}
		return null;
	}

	/** Shortcode from a Graph permalink, or '' when absent. */
	public static function permalinkShortcode( string $permalink ): string {
		$parsed = self::parseInput( $permalink );
		return $parsed && false !== strpos( $permalink, '/' ) ? $parsed['shortcode'] : '';
	}

	/** Whether a URL points at an Instagram/Facebook media CDN over https. */
	public static function isCdnUrl( string $url ): bool {
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return false;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return (bool) preg_match( '/(^|\.)(cdninstagram\.com|fbcdn\.net)$/', $host );
	}

	/**
	 * Select the image URL for a slide.
	 *
	 * @return array{url:string,slide_count:int}|\WP_Error
	 */
	public static function selectImage( array $post, int $slide ) {
		$type = (string) ( $post['media_type'] ?? '' );
		if ( 'CAROUSEL_ALBUM' === $type ) {
			$children = array_values( $post['children']['data'] ?? array() );
			$count    = count( $children );
			if ( ! $count ) {
				return new \WP_Error( 'instagram_no_image', 'Instagram returned no slides for this carousel.' );
			}
			if ( $slide >= $count ) {
				return new \WP_Error( 'invalid_param', sprintf( 'Slide %d is out of range; this post has %d slides (0-%d).', $slide, $count, $count - 1 ), array( 'slide_count' => $count ) );
			}
			$child = $children[ $slide ];
			$url   = 'VIDEO' === ( $child['media_type'] ?? '' ) ? ( $child['thumbnail_url'] ?? '' ) : ( $child['media_url'] ?? '' );
		} else {
			$count = 1;
			if ( $slide > 0 ) {
				return new \WP_Error( 'invalid_param', sprintf( 'Slide %d is out of range; this post has 1 slide.', $slide ), array( 'slide_count' => 1 ) );
			}
			$url = 'IMAGE' === $type ? ( $post['media_url'] ?? '' ) : ( $post['thumbnail_url'] ?? '' );
		}
		if ( '' === (string) $url ) {
			return new \WP_Error( 'instagram_no_image', 'Instagram returned no image for this post.' );
		}
		return array(
			'url'         => (string) $url,
			'slide_count' => $count,
		);
	}

	/**
	 * List every slide of a post. Video slides (and video/reel posts) resolve to
	 * their thumbnail. Width/height are included only when Instagram reports them.
	 *
	 * @return array<int,array{index:int,url:string,media_type:string,width?:int,height?:int}>|\WP_Error
	 */
	public static function selectAllSlides( array $post ) {
		$type  = (string) ( $post['media_type'] ?? '' );
		$items = 'CAROUSEL_ALBUM' === $type ? array_values( $post['children']['data'] ?? array() ) : array( $post );
		if ( ! $items ) {
			return new \WP_Error( 'instagram_no_image', 'Instagram returned no slides for this carousel.' );
		}
		$slides = array();
		foreach ( $items as $index => $item ) {
			$item_type = (string) ( $item['media_type'] ?? '' );
			// Same rule as selectImage(): carousel children fall back to media_url
			// unless they are video; standalone posts use media_url only for images.
			$use_media = 'CAROUSEL_ALBUM' === $type ? 'VIDEO' !== $item_type : 'IMAGE' === $item_type;
			$url       = $use_media ? ( $item['media_url'] ?? '' ) : ( $item['thumbnail_url'] ?? '' );
			$slide     = array(
				'index'      => (int) $index,
				'url'        => (string) $url,
				'media_type' => $item_type,
			);
			if ( ! empty( $item['width'] ) && ! empty( $item['height'] ) ) {
				$slide['width']  = (int) $item['width'];
				$slide['height'] = (int) $item['height'];
			}
			$slides[] = $slide;
		}
		if ( ! array_filter( array_column( $slides, 'url' ) ) ) {
			return new \WP_Error( 'instagram_no_image', 'Instagram returned no image for this post.' );
		}
		return $slides;
	}

	public function execute( array $input ): array|\WP_Error {
		$parsed = self::parseInput( (string) ( $input['url'] ?? '' ) );
		if ( ! $parsed ) {
			return new \WP_Error( 'invalid_param', 'Provide an Instagram post URL (instagram.com/p/…, /reel/…, /tv/…) or shortcode.' );
		}
		$all   = is_string( $input['slide'] ?? null ) && 'all' === strtolower( trim( $input['slide'] ) );
		$slide = $all ? 0 : max( 0, (int) ( $input['slide'] ?? 0 ) );

		$username = InstagramAccountSettings::normalizeUsername( (string) ( $input['username'] ?? '' ) );
		if ( ! $username ) {
			$username = $parsed['username'] ? $parsed['username'] : $this->ownerFromPostPage( $parsed['shortcode'] );
		}
		if ( ! $username ) {
			return new \WP_Error( 'instagram_owner_unknown', 'Could not determine the account that owns this post. Pass `username` (the poster\'s handle).' );
		}

		$post = $this->findPost( $username, $parsed['shortcode'], (string) ( $input['account'] ?? '' ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		if ( $all ) {
			$slides = self::selectAllSlides( $post );
			if ( is_wp_error( $slides ) ) {
				return $slides;
			}
			return array(
				'slides'      => $slides,
				'slide_count' => count( $slides ),
				'media_type'  => (string) ( $post['media_type'] ?? '' ),
				'permalink'   => (string) ( $post['permalink'] ?? '' ),
				'caption'     => (string) ( $post['caption'] ?? '' ),
				'username'    => $username,
			);
		}

		$selected = self::selectImage( $post, $slide );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}

		$image = $this->downloadImage( $selected['url'] );
		if ( is_wp_error( $image ) ) {
			return $image;
		}

		return array_merge( $image, array(
			'url'         => $selected['url'],
			'slide'       => $slide,
			'slide_count' => $selected['slide_count'],
			'media_type'  => (string) ( $post['media_type'] ?? '' ),
			'permalink'   => (string) ( $post['permalink'] ?? '' ),
			'caption'     => (string) ( $post['caption'] ?? '' ),
			'username'    => $username,
		) );
	}

	/** Read the owner handle from the public post page metadata. */
	private function ownerFromPostPage( string $shortcode ): string {
		$response = wp_safe_remote_get( 'https://www.instagram.com/p/' . rawurlencode( $shortcode ) . '/', array(
			'timeout'             => 15,
			'limit_response_size' => 2 * MB_IN_BYTES,
			'headers'             => array( 'Accept-Language' => 'en-US,en;q=0.9' ),
		) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}
		$html     = html_entity_decode( (string) wp_remote_retrieve_body( $response ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$patterns = array(
			'#<meta[^>]+property=["\']og:url["\'][^>]+content=["\']https?://(?:www\.)?instagram\.com/([A-Za-z0-9._]+)/(?:p|reel|tv)/#i',
			'#<meta[^>]+name=["\']twitter:title["\'][^>]+content=["\'][^"\']*?\(@([A-Za-z0-9._]{1,30})\)#i',
			'#"owner":\{[^}]*?"username":"([A-Za-z0-9._]{1,30})"#',
		);
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $html, $m ) ) {
				$username = (string) InstagramAccountSettings::normalizeUsername( $m[1] );
				if ( $username && ! in_array( $username, array( 'p', 'reel', 'tv', 'explore', 'accounts' ), true ) ) {
					return $username;
				}
			}
		}
		return '';
	}

	/** Page the owner's Business Discovery media until the shortcode matches. */
	private function findPost( string $username, string $shortcode, string $account ): array|\WP_Error {
		$credentials = CredentialResolver::token( 'instagram', 'Instagram', false, InstagramAuth::class, $account );
		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}
		$user_id = $credentials['provider']->get_user_id();
		if ( ! $user_id ) {
			return new \WP_Error( 'missing_auth', 'Instagram account ID unavailable. Re-authorize in WP Admin > Data Machine > Settings.', array( 'status' => 401 ) );
		}
		$after = '';
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$media    = 'media.limit(50)' . ( $after ? '.after(' . $after . ')' : '' );
			$fields   = "business_discovery.username({$username}){username,{$media}{id,timestamp,media_type,caption,media_url,thumbnail_url,permalink,children{media_url,media_type,thumbnail_url}}}";
			$url      = 'https://graph.facebook.com/' . FacebookAuth::GRAPH_API_VERSION . '/' . rawurlencode( $user_id );
			$response = wp_remote_get( add_query_arg( array( 'fields' => $fields ), $url ), array(
				'timeout' => 30,
				'headers' => array( 'Authorization' => 'Bearer ' . $credentials['token'] ),
			) );
			if ( is_wp_error( $response ) ) {
				return new \WP_Error( 'instagram_api', 'Instagram request failed. Please retry.' );
			}
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( isset( $body['error'] ) ) {
				return FetchInstagramAccountAbility::graphError( $body['error'] );
			}
			$account = $body['business_discovery'] ?? null;
			if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! is_array( $account ) ) {
				return new \WP_Error( 'instagram_api', 'Invalid Business Discovery response from Instagram.' );
			}
			foreach ( $account['media']['data'] ?? array() as $post ) {
				if ( self::permalinkShortcode( (string) ( $post['permalink'] ?? '' ) ) === $shortcode ) {
					return $post;
				}
			}
			$next = (string) ( $account['media']['paging']['cursors']['after'] ?? '' );
			if ( ! $next || $next === $after || ! preg_match( '/^[a-zA-Z0-9_=-]+$/', $next ) || empty( $account['media']['data'] ) ) {
				break;
			}
			$after = $next;
		}
		return new \WP_Error( 'instagram_post_not_found', sprintf( 'Post %s was not found in @%s\'s recent posts (searched up to %d). Check the username, or the post may be older or from a personal account.', $shortcode, $username, self::MAX_PAGES * 50 ), array( 'status' => 404 ) );
	}

	/** Download a CDN image, downscale it, and return the image-result fields. */
	private function downloadImage( string $url ): array|\WP_Error {
		if ( ! self::isCdnUrl( $url ) ) {
			return new \WP_Error( 'instagram_image_host', 'Refusing to download an image from a non-Instagram CDN host.' );
		}
		$response = wp_safe_remote_get( $url, array(
			'timeout'             => 30,
			'redirection'         => 0,
			'limit_response_size' => self::MAX_BYTES,
		) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new \WP_Error( 'instagram_image_download', 'Could not download the Instagram image. The CDN link may have expired; retry.' );
		}
		$bytes = (string) wp_remote_retrieve_body( $response );
		if ( '' === $bytes || strlen( $bytes ) >= self::MAX_BYTES ) {
			return new \WP_Error( 'instagram_image_download', 'Instagram image was empty or too large.' );
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp = wp_tempnam( 'ig-post-image' );
		if ( ! $tmp ) {
			return new \WP_Error( 'instagram_image_process', 'Could not create a temporary file.' );
		}
		$out = '';
		try {
			file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$info = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $tmp ) : getimagesize( $tmp );
			$mime = is_array( $info ) ? (string) ( $info['mime'] ?? '' ) : '';
			if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true ) ) {
				return new \WP_Error( 'instagram_image_process', 'Downloaded file is not a supported image.' );
			}
			$width  = (int) $info[0];
			$height = (int) $info[1];
			if ( max( $width, $height ) > self::MAX_EDGE ) {
				$editor = wp_get_image_editor( $tmp );
				if ( is_wp_error( $editor ) ) {
					return new \WP_Error( 'instagram_image_process', 'No image editor is available to resize the image.' );
				}
				$editor->resize( self::MAX_EDGE, self::MAX_EDGE, false );
				$out   = $tmp . '-resized.jpg';
				$saved = $editor->save( $out, 'image/jpeg' );
				if ( is_wp_error( $saved ) ) {
					return new \WP_Error( 'instagram_image_process', 'Could not resize the image.' );
				}
				$out    = (string) $saved['path'];
				$bytes  = (string) file_get_contents( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$mime   = (string) $saved['mime-type'];
				$width  = (int) $saved['width'];
				$height = (int) $saved['height'];
			}
		} finally {
			wp_delete_file( $tmp );
			if ( $out ) {
				wp_delete_file( $out );
			}
		}

		return array(
			'type'         => 'image',
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JSON-safe image transport for MCP image content.
			'image_base64' => base64_encode( $bytes ),
			'mimeType'     => $mime,
			'final_url'    => $url,
			'width'        => $width,
			'height'       => $height,
		);
	}
}
