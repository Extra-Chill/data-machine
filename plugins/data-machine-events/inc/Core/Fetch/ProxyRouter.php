<?php
/**
 * Per-host proxy routing for every WordPress HTTP request.
 *
 * Hosts on the `proxy_hosts` fetch-tier setting (for example `api.axs.com`
 * or `www.seetickets.com`) always egress through the configured `proxy_url`.
 * The routing is applied at the WordPress HTTP API layer
 * (`http_request_args` + `http_api_curl`), which is the path shared by
 * DataMachine's HttpClient, the handler `httpGet()` / `httpPost()` helpers and
 * plain `wp_remote_*()` calls — so dedicated handlers (AXS, See Tickets,
 * Songkick, Resident Advisor, …) need no proxy code of their own and keep
 * their own pacing, rate limits, and backoff unchanged.
 *
 * Requests to every other host keep direct egress.
 *
 * Proxy credentials are passed to cURL as separate username/password options
 * (never on a command line). Each routed request is counted per host in the
 * fetch-tier metrics option under `via_proxy_hosts` and broadcast on the
 * `data_machine_events_proxy_routed` action.
 *
 * @package DataMachineEvents\Core\Fetch
 */

namespace DataMachineEvents\Core\Fetch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ProxyRouter {

	/**
	 * Request-args marker set on requests routed through the proxy.
	 */
	public const ARG = 'dme_via_proxy';

	/**
	 * Register the routing filter. Idempotent.
	 */
	public static function register(): void {
		if ( ! has_filter( 'http_request_args', array( self::class, 'filterRequestArgs' ) ) ) {
			add_filter( 'http_request_args', array( self::class, 'filterRequestArgs' ), 10, 2 );
		}
	}

	/**
	 * Mark requests to proxy hosts and attach the cURL proxy configurator.
	 *
	 * The cURL hook is attached lazily (first routed request) so installs
	 * without `proxy_hosts` never touch `http_api_curl`.
	 *
	 * @param mixed  $args Request args.
	 * @param string $url  Request URL.
	 * @return mixed
	 */
	public static function filterRequestArgs( $args, $url ) {
		if ( ! is_array( $args ) || ! is_string( $url ) ) {
			return $args;
		}

		$settings = FetchTierSettings::get();
		if ( ! FetchTierSettings::routesViaProxy( $url, $settings ) ) {
			return $args;
		}

		$args[ self::ARG ] = true;

		if ( ! has_action( 'http_api_curl', array( self::class, 'applyToCurl' ) ) ) {
			// Priority 20: runs after HttpClient's per-request proxy hook so the configured proxy wins.
			add_action( 'http_api_curl', array( self::class, 'applyToCurl' ), 20, 3 );
		}

		self::record( $url );

		return $args;
	}

	/**
	 * Configure the cURL handle of a routed request.
	 *
	 * @param mixed  $handle cURL handle.
	 * @param mixed  $args   Parsed request args.
	 * @param string $url    Request URL.
	 */
	public static function applyToCurl( $handle, $args = array(), $url = '' ): void {
		unset( $url );
		if ( ! is_array( $args ) || empty( $args[ self::ARG ] ) || ! function_exists( 'curl_setopt' ) ) {
			return;
		}

		foreach ( self::curlOptions( FetchTierSettings::proxyUrl( FetchTierSettings::get() ) ) as $option => $value ) {
			curl_setopt( $handle, $option, $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- WordPress exposes the cURL handle only through this hook.
		}
	}

	/**
	 * cURL options for a proxy URL.
	 *
	 * Credentials are stripped from CURLOPT_PROXY and passed (URL-decoded) via
	 * CURLOPT_PROXYUSERNAME / CURLOPT_PROXYPASSWORD.
	 *
	 * @param string $proxy_url Proxy URL (`http://user:pass@host:port`, `socks5://…`).
	 * @return array<int, mixed>
	 */
	public static function curlOptions( string $proxy_url ): array {
		$parts = '' === $proxy_url ? false : wp_parse_url( $proxy_url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! defined( 'CURLOPT_PROXY' ) ) {
			return array();
		}

		$scheme  = strtolower( (string) ( $parts['scheme'] ?? 'http' ) );
		$host    = (string) $parts['host'];
		$port    = isset( $parts['port'] ) ? (int) $parts['port'] : self::defaultPort( $scheme );
		$options = array(
			CURLOPT_PROXY => $scheme . '://' . ( false !== strpos( $host, ':' ) && '[' !== $host[0] ? '[' . $host . ']' : $host ) . ':' . $port,
		);

		$type = self::curlProxyType( $scheme );
		if ( null !== $type && defined( 'CURLOPT_PROXYTYPE' ) ) {
			$options[ CURLOPT_PROXYTYPE ] = $type;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			$options[ CURLOPT_PROXYUSERNAME ] = rawurldecode( (string) ( $parts['user'] ?? '' ) );
			$options[ CURLOPT_PROXYPASSWORD ] = rawurldecode( (string) ( $parts['pass'] ?? '' ) );
			if ( defined( 'CURLOPT_PROXYAUTH' ) && defined( 'CURLAUTH_BASIC' ) && str_starts_with( $scheme, 'http' ) ) {
				$options[ CURLOPT_PROXYAUTH ] = CURLAUTH_BASIC;
			}
		}

		return $options;
	}

	/**
	 * Default port for a proxy scheme.
	 *
	 * @param string $scheme Proxy scheme.
	 */
	public static function defaultPort( string $scheme ): int {
		return match ( $scheme ) {
			'https' => 443,
			'socks4', 'socks4a', 'socks5', 'socks5h' => 1080,
			default => 8080,
		};
	}

	/**
	 * cURL proxy type constant for a scheme.
	 *
	 * @param string $scheme Proxy scheme.
	 */
	private static function curlProxyType( string $scheme ): ?int {
		$constant = match ( $scheme ) {
			'http' => 'CURLPROXY_HTTP',
			'https' => 'CURLPROXY_HTTPS',
			'socks4' => 'CURLPROXY_SOCKS4',
			'socks4a' => 'CURLPROXY_SOCKS4A',
			'socks5' => 'CURLPROXY_SOCKS5',
			'socks5h' => 'CURLPROXY_SOCKS5_HOSTNAME',
			default => '',
		};

		return '' !== $constant && defined( $constant ) ? (int) constant( $constant ) : null;
	}

	/**
	 * Count a routed request and broadcast it.
	 *
	 * @param string $url Request URL.
	 */
	private static function record( string $url ): void {
		$host    = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$metrics = get_option( TieredFetcher::METRICS_OPTION, array() );
		$metrics = is_array( $metrics ) ? $metrics : array();

		$metrics['via_proxy_hosts']          = isset( $metrics['via_proxy_hosts'] ) && is_array( $metrics['via_proxy_hosts'] ) ? $metrics['via_proxy_hosts'] : array();
		$metrics['via_proxy_hosts'][ $host ] = (int) ( $metrics['via_proxy_hosts'][ $host ] ?? 0 ) + 1;
		$metrics['updated_at']               = time();
		update_option( TieredFetcher::METRICS_OPTION, $metrics, false );

		do_action(
			'datamachine_log',
			'debug',
			'Fetch proxy: request routed via proxy',
			array(
				'host'      => $host,
				'via_proxy' => true,
			)
		);

		/**
		 * Fires when a request is routed through the proxy because its host is on `proxy_hosts`.
		 *
		 * @param string $host Lowercase host.
		 * @param string $url  Request URL.
		 */
		do_action( 'data_machine_events_proxy_routed', $host, $url );
	}
}
