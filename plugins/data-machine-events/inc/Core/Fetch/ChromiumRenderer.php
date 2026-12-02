<?php
/**
 * Headless Chromium renderer.
 *
 * Runs the installed Chromium (Playwright cache, PATH, or an explicit
 * `chromium_path` setting) with `--dump-dom` so page JavaScript — including
 * JS challenge interstitials — runs before the DOM is captured.
 *
 * Each host gets a persistent browser profile directory, so cookies issued
 * after a challenge (clearance cookies) are reused on the next scheduled run
 * instead of re-solving the challenge every time.
 *
 * The browser runs with its stock user agent and fingerprint; this class adds
 * no anti-detection or CAPTCHA-solving behaviour.
 *
 * @package DataMachineEvents\Core\Fetch
 */

namespace DataMachineEvents\Core\Fetch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ChromiumRenderer implements HeadlessRenderer {

	/** @var array<string, mixed> */
	private array $settings;

	private ?string $binary = null;

	/**
	 * @param array<string, mixed>|null $settings Fetch tier settings (defaults to the stored option).
	 */
	public function __construct( ?array $settings = null ) {
		$this->settings = $settings ?? FetchTierSettings::get();
	}

	/** {@inheritdoc} */
	public function isAvailable(): bool {
		return function_exists( 'proc_open' ) && null !== $this->binary();
	}

	/**
	 * Resolve the Chromium binary path.
	 */
	public function binary(): ?string {
		if ( null !== $this->binary ) {
			return '' === $this->binary ? null : $this->binary;
		}

		$this->binary = '';
		foreach ( $this->candidates() as $candidate ) {
			if ( '' !== $candidate && is_file( $candidate ) && is_executable( $candidate ) ) {
				$this->binary = $candidate;
				break;
			}
		}

		return '' === $this->binary ? null : $this->binary;
	}

	/**
	 * Candidate binary paths, most specific first.
	 *
	 * @return string[]
	 */
	private function candidates(): array {
		$candidates = array( (string) ( $this->settings['chromium_path'] ?? '' ) );

		$home = (string) getenv( 'HOME' );
		if ( '' !== $home ) {
			$patterns = array(
				$home . '/.cache/ms-playwright/chromium-*/chrome-linux*/chrome',
				$home . '/.cache/ms-playwright/chromium_headless_shell-*/chrome-linux*/headless_shell',
			);
			foreach ( $patterns as $pattern ) {
				$matches = glob( $pattern );
				if ( is_array( $matches ) && ! empty( $matches ) ) {
					natsort( $matches );
					$candidates[] = (string) end( $matches );
				}
			}
		}

		foreach ( array( '/usr/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/google-chrome' ) as $path ) {
			$candidates[] = $path;
		}

		return $candidates;
	}

	/**
	 * Build the Chromium argument vector.
	 *
	 * @param string $url     URL to render.
	 * @param array  $options Render options.
	 * @return string[]
	 */
	public function buildCommand( string $url, array $options = array() ): array {
		$budget = max( 1000, (int) ( $options['budget_ms'] ?? $this->settings['render_budget_ms'] ?? 15000 ) );

		$command = array(
			(string) $this->binary(),
			'--headless=new',
			'--disable-gpu',
			'--disable-dev-shm-usage',
			'--no-first-run',
			'--no-default-browser-check',
			'--mute-audio',
			'--hide-scrollbars',
			'--virtual-time-budget=' . $budget,
			'--dump-dom',
		);

		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$command[] = '--no-sandbox';
		}

		$profile = $this->profileDir( (string) ( $options['profile_key'] ?? '' ) );
		if ( null !== $profile ) {
			$command[] = '--user-data-dir=' . $profile;
		}

		$proxy = isset( $options['proxy_server'] ) && '' !== (string) $options['proxy_server']
			? (string) $options['proxy_server']
			: self::chromiumProxyServer( (string) ( $options['proxy_url'] ?? '' ) );
		if ( null !== $proxy ) {
			$command[] = '--proxy-server=' . $proxy;
		}

		$command[] = $url;

		return $command;
	}

	/**
	 * Convert a proxy URL to Chromium's --proxy-server value.
	 *
	 * Chromium cannot take proxy credentials on the command line, so
	 * credentialed proxies return null here; render() relays them through a
	 * LocalProxyForwarder instead (credentials never reach the command line).
	 *
	 * @param string $proxy_url Proxy URL.
	 */
	public static function chromiumProxyServer( string $proxy_url ): ?string {
		if ( '' === $proxy_url ) {
			return null;
		}

		$parts = wp_parse_url( $proxy_url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'http' ) );
		if ( ! in_array( $scheme, array( 'http', 'https', 'socks4', 'socks5' ), true ) ) {
			return null;
		}

		return $scheme . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	/**
	 * Persistent profile directory for a host.
	 *
	 * @param string $key Profile key (host).
	 */
	private function profileDir( string $key ): ?string {
		if ( '' === $key ) {
			return null;
		}

		$base = (string) ( $this->settings['profile_dir'] ?? '' );
		if ( '' === $base ) {
			$base = trailingslashit( get_temp_dir() ) . 'dme-browser-profiles';
		}

		$dir = trailingslashit( $base ) . md5( strtolower( $key ) );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return null;
		}

		return $dir;
	}

	/** {@inheritdoc} */
	public function render( string $url, array $options = array() ): array {
		if ( ! $this->isAvailable() ) {
			return array(
				'success' => false,
				'error'   => 'Chromium binary not found',
			);
		}

		$timeout   = max( 5, (int) ( $options['timeout'] ?? $this->settings['render_timeout'] ?? 60 ) );
		$proxy_url = trim( (string) ( $options['proxy_url'] ?? '' ) );
		$forwarder = null;

		if ( '' !== $proxy_url && null === self::chromiumProxyServer( $proxy_url ) ) {
			// Authenticated (or socks5h) proxy: relay through a loopback forwarder
			// that adds the credentials, so they never appear on the command line.
			$forwarder = $this->forwarderFor( $proxy_url );
			$address   = null === $forwarder ? null : $forwarder->start();
			if ( null === $address ) {
				// Never fall back to direct egress when a proxy was requested.
				return array(
					'success' => false,
					'error'   => 'Headless proxy forwarding unavailable for the configured proxy',
				);
			}
			$options['proxy_server'] = $address;
		}

		try {
			return $this->run( array_values( $this->buildCommand( $url, $options ) ), $timeout, $forwarder );
		} finally {
			if ( null !== $forwarder ) {
				$forwarder->close();
			}
		}
	}

	/**
	 * Build a forwarder for an upstream proxy, or null when unsupported.
	 *
	 * @param string $proxy_url Upstream proxy URL.
	 */
	private function forwarderFor( string $proxy_url ): ?LocalProxyForwarder {
		try {
			return new LocalProxyForwarder( $proxy_url );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	/**
	 * Run Chromium and collect the dumped DOM, pumping the forwarder while waiting.
	 *
	 * @param string[]                 $command   Argument vector.
	 * @param int                      $timeout   Wall-clock limit, seconds.
	 * @param LocalProxyForwarder|null $forwarder Active forwarder, if any.
	 * @return array{success: bool, data?: string, error?: string}
	 */
	private function run( array $command, int $timeout, ?LocalProxyForwarder $forwarder ): array {
		$pipes   = array();
		$process = proc_open( // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found, WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Headless browser render is an explicit, opt-in tier.
			array_values( $command ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);

		if ( ! is_resource( $process ) ) {
			return array(
				'success' => false,
				'error'   => 'Failed to start Chromium',
			);
		}

		fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$stdout    = '';
		$stderr    = '';
		$deadline  = microtime( true ) + $timeout;
		$timed_out = false;

		while ( true ) {
			$stdout .= (string) stream_get_contents( $pipes[1] );
			$stderr .= (string) stream_get_contents( $pipes[2] );
			$status  = proc_get_status( $process );
			if ( ! $status['running'] ) {
				break;
			}
			if ( microtime( true ) > $deadline ) {
				$timed_out = true;
				proc_terminate( $process, 9 );
				break;
			}
			if ( null !== $forwarder ) {
				$forwarder->pump( 0.05 );
			} else {
				usleep( 100000 );
			}
		}

		$stdout .= (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		proc_close( $process );

		if ( $timed_out ) {
			return array(
				'success' => false,
				'error'   => sprintf( 'Chromium render timed out after %ds', $timeout ),
			);
		}

		if ( '' === trim( $stdout ) ) {
			return array(
				'success' => false,
				'error'   => 'Chromium returned an empty DOM' . ( '' !== $stderr ? ': ' . substr( trim( $stderr ), -300 ) : '' ),
			);
		}

		return array(
			'success' => true,
			'data'    => self::unwrapPlainText( $stdout ),
		);
	}

	/**
	 * Unwrap Chromium's viewer DOM for non-HTML documents.
	 *
	 * Chromium renders JSON/ICS/plain-text responses as
	 * `<html><head>…</head><body><pre>…</pre></body></html>`. Return the raw
	 * text so structured extractors (JSON APIs, ICS feeds) still parse it.
	 *
	 * @param string $dom Dumped DOM.
	 */
	public static function unwrapPlainText( string $dom ): string {
		$trimmed = trim( $dom );
		if ( preg_match( '#^<html><head>(?:<meta[^>]*>|<link[^>]*>)*</head><body><pre[^>]*>(.*)</pre>(?:<div[^>]*>.*?</div>)?</body></html>$#is', $trimmed, $m ) ) {
			return html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		return $dom;
	}
}
