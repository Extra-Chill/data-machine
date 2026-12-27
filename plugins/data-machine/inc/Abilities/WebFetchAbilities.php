<?php
/**
 * Web Fetch Abilities
 *
 * Read-only retrieval of a public web page as readable text. Exposed as the
 * datamachine/web-fetch ability (REST/MCP) and shared by the web_fetch
 * pipeline and system tool, so both paths use one implementation and one set of
 * safety rules:
 *
 * - http(s) on the default ports only, no embedded credentials.
 * - Hosts must resolve to public addresses ({@see PublicAddressGuard}):
 *   loopback, private, link-local (including 169.254.169.254), reserved,
 *   multicast and unique-local ranges, plus IPv6 forms that embed one of
 *   those IPv4 ranges, are rejected before any request and again for every
 *   redirect hop. The validated address is pinned for the request so the
 *   transport cannot resolve the host a second time.
 * - Response bodies are capped (2 MB) and returned as extracted text
 *   (50,000 characters max), never raw bytes.
 *
 * @package DataMachine\Abilities
 */

namespace DataMachine\Abilities;

use DataMachine\Core\Http\PublicAddressGuard;
use DataMachine\Core\HttpClient;

defined( 'ABSPATH' ) || exit;

class WebFetchAbilities {

	public const MAX_RESPONSE_BYTES = 2097152;
	public const MAX_CONTENT_CHARS  = 50000;
	public const MAX_REDIRECTS      = 5;
	public const TIMEOUT_SECONDS    = 20;
	public const MAX_EMBEDS         = 10;

	private static bool $registered = false;

	/**
	 * Host resolver override for tests: callable( string $host ): string[].
	 *
	 * @var callable|null
	 */
	public static $resolver = null;

	/**
	 * HTTP GET override for tests: callable( string $url, array $options ): array.
	 *
	 * @var callable|null
	 */
	public static $http_get = null;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		AbilityRegistration::on_abilities_api_init( array( $this, 'register' ) );
		self::$registered = true;
	}

	/**
	 * Register datamachine/web-fetch.
	 */
	public function register(): void {
		wp_register_ability(
			'datamachine/web-fetch',
			array(
				'label'               => __( 'Web Fetch', 'data-machine' ),
				'description'         => __( 'Fetch a public web page (http/https) and return its title and readable text (up to 50,000 characters). Use it to read an article, show listing, episode page or profile you have a link for. The result also lists `embeds`: absolute URLs of iframes/frames on the page. If the page text is a shell with no real content (for example a ticket or calendar page), web_fetch the relevant embed URL to read the embedded widget. Internal and private network addresses are refused.', 'data-machine' ),
				'category'            => 'datamachine-content',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'url' ),
					'properties'           => array(
						'url' => array(
							'type'        => 'string',
							'description' => 'Full http:// or https:// URL of a public web page.',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'url'               => array( 'type' => 'string' ),
						'final_url'         => array( 'type' => 'string' ),
						'title'             => array( 'type' => 'string' ),
						'content'           => array( 'type' => 'string' ),
						'content_length'    => array( 'type' => 'integer' ),
						'content_truncated' => array( 'type' => 'boolean' ),
						'fetch_timestamp'   => array( 'type' => 'string' ),
						'embeds'            => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Absolute, deduplicated src URLs of <iframe>/<frame> elements (max 10). Fetch one when the page text is an empty shell.',
						),
					),
				),
				'execute_callback'    => array( self::class, 'execute' ),
				'permission_callback' => fn() => PermissionHelper::can( 'web_fetch' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'   => true,
						'idempotent' => true,
					),
				),
			)
		);
	}

	/**
	 * Ability execute callback.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public static function execute( array $input ) {
		return self::fetch( (string) ( $input['url'] ?? '' ) );
	}

	/**
	 * Fetch a public URL and extract readable content.
	 *
	 * @param string $url URL to fetch.
	 * @return array|\WP_Error
	 */
	public static function fetch( string $url ) {
		$url = trim( $url );
		if ( '' === $url ) {
			return new \WP_Error( 'web_fetch_url_required', 'A url is required.', array( 'status' => 400 ) );
		}

		$current = $url;
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$ips = self::resolve_public_url( $current );
			if ( is_wp_error( $ips ) ) {
				return $ips;
			}

			$result = self::http_get( $current, $ips );
			$status = (int) ( $result['status_code'] ?? 0 );

			if ( $status >= 300 && $status < 400 ) {
				$location = self::header_value( $result['headers'] ?? array(), 'location' );
				if ( '' === $location ) {
					return new \WP_Error( 'web_fetch_failed', sprintf( 'Redirect from %s had no Location header.', $current ), array( 'status' => 502 ) );
				}
				$current = self::resolve_location( $current, $location );
				continue;
			}

			if ( empty( $result['success'] ) ) {
				return new \WP_Error( 'web_fetch_failed', sprintf( 'Failed to fetch %s: %s', $current, (string) ( $result['error'] ?? 'unknown error' ) ), array( 'status' => 502 ) );
			}

			$body = (string) ( $result['data'] ?? '' );
			if ( '' === $body ) {
				return new \WP_Error( 'web_fetch_empty', sprintf( 'No content received from %s.', $current ), array( 'status' => 502 ) );
			}

			$extracted = self::extract_readable_content( $body );
			$content   = $extracted['content'];
			$truncated = false;
			if ( strlen( $content ) > self::MAX_CONTENT_CHARS ) {
				$content   = substr( $content, 0, self::MAX_CONTENT_CHARS ) . '... [Content truncated]';
				$truncated = true;
			}

			return array(
				'url'               => $url,
				'final_url'         => $current,
				'title'             => $extracted['title'],
				'content'           => $content,
				'content_length'    => strlen( $content ),
				'content_truncated' => $truncated,
				'fetch_timestamp'   => gmdate( 'Y-m-d H:i:s' ),
				'embeds'            => self::extract_embeds( $body, $current ),
			);
		}

		return new \WP_Error( 'web_fetch_too_many_redirects', sprintf( 'Stopped after %d redirects.', self::MAX_REDIRECTS ), array( 'status' => 502 ) );
	}

	/**
	 * Validate that a URL points at a public http(s) host.
	 *
	 * @param string $url URL.
	 * @return true|\WP_Error
	 */
	public static function validate_public_url( string $url ) {
		$ips = self::resolve_public_url( $url );
		return is_wp_error( $ips ) ? $ips : true;
	}

	/**
	 * Validate a URL and return the public addresses its host resolves to.
	 *
	 * @param string $url URL.
	 * @return string[]|\WP_Error
	 */
	private static function resolve_public_url( string $url ) {
		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( trim( (string) ( $parts['host'] ?? '' ), '[]' ) );

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return new \WP_Error( 'web_fetch_invalid_url', 'Only http:// and https:// URLs can be fetched.', array( 'status' => 400 ) );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new \WP_Error( 'web_fetch_invalid_url', 'URLs with embedded credentials are not allowed.', array( 'status' => 400 ) );
		}
		if ( isset( $parts['port'] ) && ! in_array( (int) $parts['port'], array( 80, 443 ), true ) ) {
			return new \WP_Error( 'web_fetch_blocked_host', 'Only the default http and https ports are allowed.', array( 'status' => 403 ) );
		}

		$ips = self::with_resolver( static fn() => PublicAddressGuard::resolve_public_host( $host ) );
		if ( is_wp_error( $ips ) ) {
			$unresolvable = 'host_unresolvable' === $ips->get_error_code();
			return new \WP_Error(
				$unresolvable ? 'web_fetch_unresolvable' : 'web_fetch_blocked_host',
				$ips->get_error_message(),
				array( 'status' => $unresolvable ? 400 : 403 )
			);
		}

		return $ips;
	}

	/**
	 * Whether an IP address is publicly routable.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 * @return bool
	 */
	public static function is_public_ip( string $ip ): bool {
		return PublicAddressGuard::is_public_ip( $ip );
	}

	/**
	 * Extract a page title and readable text from HTML.
	 *
	 * @param string $html_content HTML.
	 * @return array{title:string,content:string}
	 */
	public static function extract_readable_content( string $html_content ): array {
		$title = '';
		if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $html_content, $title_matches ) ) {
			$title = trim( html_entity_decode( wp_strip_all_tags( $title_matches[1] ), ENT_QUOTES, 'UTF-8' ) );
		}

		$content = preg_replace( '/<script[^>]*>.*?<\/script>/is', '', $html_content );
		$content = preg_replace( '/<style[^>]*>.*?<\/style>/is', '', $content );

		foreach ( array( 'nav', 'header', 'footer', 'aside', 'menu' ) as $element ) {
			$content = preg_replace( "/<{$element}[^>]*>.*?<\/{$element}>/is", '', $content );
		}

		foreach ( array( 'p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'li', 'br' ) as $element ) {
			$content = preg_replace( "/<\/{$element}>/i", "</{$element}>\n", $content );
		}

		$content = wp_strip_all_tags( $content );
		$content = html_entity_decode( $content, ENT_QUOTES, 'UTF-8' );
		$content = preg_replace( '/\n\s*\n/', "\n\n", $content );
		$content = preg_replace( '/[ \t]+/', ' ', $content );
		$content = trim( $content );
		$content = preg_replace( '/\n{3,}/', "\n\n", $content );

		return array(
			'title'   => $title,
			'content' => $content,
		);
	}

	/**
	 * Extract absolute, deduplicated iframe/frame src URLs from HTML.
	 *
	 * Readable-text extraction strips tags, which hides content that lives in
	 * embedded documents (ticket widgets, calendars). Surfacing the embed URLs
	 * lets the caller decide whether to fetch them; each followed URL is still
	 * validated by fetch().
	 *
	 * @param string $html_content HTML.
	 * @param string $base_url     URL the HTML was served from (final_url).
	 * @param int    $limit        Maximum number of embeds to return.
	 * @return string[] Absolute http(s) URLs in document order.
	 */
	public static function extract_embeds( string $html_content, string $base_url, int $limit = self::MAX_EMBEDS ): array {
		if ( $limit <= 0 ) {
			return array();
		}

		/* Ignore embeds inside comments and scripts. */
		$html = preg_replace( '/<!--.*?-->/s', '', $html_content );
		$html = preg_replace( '/<script[^>]*>.*?<\/script>/is', '', (string) $html );

		if ( ! preg_match_all( '/<(?:iframe|frame)\b[^>]*?\ssrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', (string) $html, $matches, PREG_SET_ORDER ) ) {
			return array();
		}

		$embeds = array();
		foreach ( $matches as $match ) {
			$src = $match[1] ?? '';
			if ( '' === $src ) {
				$src = $match[2] ?? '';
			}
			if ( '' === $src ) {
				$src = $match[3] ?? '';
			}
			$src = trim( html_entity_decode( $src, ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $src || str_starts_with( $src, '#' ) ) {
				continue;
			}
			if ( preg_match( '#^([a-z][a-z0-9+.-]*):#i', $src, $scheme_match ) && ! in_array( strtolower( $scheme_match[1] ), array( 'http', 'https' ), true ) ) {
				continue;
			}

			$absolute = self::resolve_location( $base_url, $src );
			$absolute = preg_replace( '/#.*$/', '', $absolute );
			if ( ! preg_match( '#^https?://[^/]#i', (string) $absolute ) || in_array( $absolute, $embeds, true ) ) {
				continue;
			}

			$embeds[] = $absolute;
			if ( count( $embeds ) >= $limit ) {
				break;
			}
		}

		return $embeds;
	}

	/**
	 * Run a callback with this class's resolver seam applied to the guard.
	 *
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	private static function with_resolver( callable $callback ) {
		if ( ! is_callable( self::$resolver ) ) {
			return $callback();
		}

		$previous                     = PublicAddressGuard::$resolver;
		PublicAddressGuard::$resolver = self::$resolver;
		try {
			return $callback();
		} finally {
			PublicAddressGuard::$resolver = $previous;
		}
	}

	/**
	 * Perform one GET without following redirects, pinned to validated IPs.
	 *
	 * @param string   $url URL.
	 * @param string[] $ips Validated public addresses for the URL host.
	 * @return array HttpClient-style result.
	 */
	private static function http_get( string $url, array $ips ): array {
		$options = array(
			'timeout'             => self::TIMEOUT_SECONDS,
			'browser_mode'        => true,
			'limit_response_size' => self::MAX_RESPONSE_BYTES,
			'context'             => 'Web Fetch',
		);

		if ( is_callable( self::$http_get ) ) {
			return (array) call_user_func( self::$http_get, $url, $options + array( 'pinned_ips' => $ips ) );
		}

		/* Redirects are followed by fetch() so every hop is validated. */
		$no_redirects = static function ( $args ) {
			$args['redirection'] = 0;
			return $args;
		};
		add_filter( 'http_request_args', $no_redirects, 999 );
		try {
			return PublicAddressGuard::with_pinned_resolution( $url, $ips, static fn() => HttpClient::get( $url, $options ) );
		} finally {
			remove_filter( 'http_request_args', $no_redirects, 999 );
		}
	}

	/**
	 * Read a header value from HttpClient headers (array or WP headers object).
	 *
	 * @param mixed  $headers Headers.
	 * @param string $name    Lowercase header name.
	 * @return string
	 */
	private static function header_value( $headers, string $name ): string {
		if ( is_object( $headers ) && method_exists( $headers, 'offsetGet' ) ) {
			$value = $headers->offsetGet( $name );
		} else {
			$value = null;
			foreach ( (array) $headers as $key => $header_value ) {
				if ( strtolower( (string) $key ) === $name ) {
					$value = $header_value;
					break;
				}
			}
		}
		if ( is_array( $value ) ) {
			$value = end( $value );
		}

		return trim( (string) $value );
	}

	/**
	 * Resolve a Location header against the current URL.
	 *
	 * @param string $base     Current URL.
	 * @param string $location Location header value.
	 * @return string Absolute URL.
	 */
	private static function resolve_location( string $base, string $location ): string {
		if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $location ) ) {
			return $location;
		}

		$parts  = wp_parse_url( $base );
		$parts  = is_array( $parts ) ? $parts : array();
		$scheme = (string) ( $parts['scheme'] ?? 'https' );
		$origin = $scheme . '://' . (string) ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		if ( str_starts_with( $location, '//' ) ) {
			return $scheme . ':' . $location;
		}
		if ( str_starts_with( $location, '/' ) ) {
			return $origin . $location;
		}
		if ( str_starts_with( $location, '?' ) ) {
			return $origin . (string) ( $parts['path'] ?? '/' ) . $location;
		}
		$path = isset( $parts['path'] ) ? preg_replace( '#/[^/]*$#', '/', $parts['path'] ) : '/';

		return $origin . $path . $location;
	}
}
