<?php
/**
 * Tiered page fetcher shared by every scraper and the venue qualifier.
 *
 * Escalates one URL through progressively heavier fetch tiers and stops at
 * the first tier that returns real page content:
 *
 *   1. plain            — HttpClient with the honest DataMachine user agent.
 *   2. browser_headers  — HttpClient with browser-shaped headers.
 *   3. proxy            — browser headers through the configured proxy
 *                         (only when `proxy_url` is set).
 *   4. headless         — real headless Chromium render (optionally through
 *                         the proxy), letting JS challenges complete.
 *
 * Politeness:
 *   - Per-host minimum interval between requests (`host_min_interval`).
 *   - The tier that last worked for a host is remembered (`tier_memory_ttl`),
 *     so scheduled runs go straight to it instead of re-hitting tiers that are
 *     known to be challenged.
 *   - Repeated fully-blocked fetches put the host in exponential backoff.
 *   - Hosts on the ticketing blocklist (web-fetch-guard.php) never escalate
 *     to proxy/headless — their data comes from structured API handlers.
 *
 * Hosts on the `proxy_hosts` setting egress through the proxy on every tier
 * (the separate proxy tier is skipped for them as redundant). Every result
 * and attempt carries `via_proxy`.
 *
 * Every result records the winning tier; aggregate counts are kept in the
 * `data_machine_events_fetch_tier_metrics` option and broadcast on the
 * `data_machine_events_fetch_tier_result` action.
 *
 * @package DataMachineEvents\Core\Fetch
 */

namespace DataMachineEvents\Core\Fetch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TieredFetcher {

	public const TIER_PLAIN    = 'plain';
	public const TIER_BROWSER  = 'browser_headers';
	public const TIER_PROXY    = 'proxy';
	public const TIER_HEADLESS = 'headless';

	public const METRICS_OPTION = 'data_machine_events_fetch_tier_metrics';

	private const TRANSIENT_PREFIX = 'dme_fetch_';

	/** @var array<string, mixed> */
	private array $settings;

	private ?HeadlessRenderer $renderer;

	private bool $renderer_resolved;

	/** @var callable(float): void */
	private $sleeper;

	/** @var callable(): float */
	private $clock;

	/**
	 * @param array<string, mixed>|null $settings Settings override (defaults to stored option).
	 * @param HeadlessRenderer|null     $renderer Renderer override (tests inject a fake).
	 * @param callable|null             $sleeper  Sleep implementation, receives seconds.
	 * @param callable|null             $clock    Clock returning unix time as float.
	 */
	public function __construct( ?array $settings = null, ?HeadlessRenderer $renderer = null, ?callable $sleeper = null, ?callable $clock = null ) {
		$this->settings          = null === $settings ? FetchTierSettings::get() : array_merge( FetchTierSettings::defaults(), $settings );
		$this->renderer          = $renderer;
		$this->renderer_resolved = null !== $renderer;
		$this->sleeper           = $sleeper ?? static function ( float $seconds ): void {
			usleep( (int) round( $seconds * 1000000 ) );
		};
		$this->clock             = $clock ?? static fn(): float => microtime( true );
	}

	/**
	 * Fetch a URL, escalating through tiers until real content is returned.
	 *
	 * @param string $url     Absolute URL.
	 * @param array  $options {
	 *     @type int    $timeout HTTP timeout in seconds (default 30).
	 *     @type string $context Log context label.
	 * }
	 * @return array{success: bool, data: string, status_code: int, tier: ?string, via_proxy: bool, attempts: array<int, array{tier: string, outcome: string, status_code: int, via_proxy: bool}>, blocked: bool, challenge: ?string, error: string, backoff_until?: int}
	 */
	public function fetch( string $url, array $options = array() ): array {
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$result = array(
			'success'     => false,
			'data'        => '',
			'status_code' => 0,
			'tier'        => null,
			'via_proxy'   => false,
			'attempts'    => array(),
			'blocked'     => false,
			'challenge'   => null,
			'error'       => '',
		);

		$backoff_until = '' === $host ? 0 : (int) get_transient( $this->key( 'backoff', $host ) );
		if ( $backoff_until > (int) ( $this->clock )() ) {
			$result['blocked']       = true;
			$result['backoff_until'] = $backoff_until;
			$result['error']         = sprintf( 'Host %s is in fetch backoff until %s after repeated bot-blocked fetches', $host, gmdate( 'c', $backoff_until ) );
			$this->record( $url, $result, 'backoff' );
			return $result;
		}

		$context = (string) ( $options['context'] ?? 'Tiered Fetch' );
		$timeout = (int) ( $options['timeout'] ?? 30 );

		foreach ( $this->tierOrder( $url, $host ) as $tier ) {
			if ( ! empty( $result['attempts'] ) && ! $this->shouldEscalate( $tier, $result ) ) {
				break;
			}

			// A probe deadline stops escalation; the first tier still runs.
			if ( ! empty( $result['attempts'] ) && ProbeLimits::deadlinePassed( ( $this->clock )() ) ) {
				break;
			}

			$this->throttle( $host );
			$attempt = $this->attempt( $tier, $url, $host, $timeout, $context );

			$result['attempts'][] = array(
				'tier'        => $tier,
				'outcome'     => $attempt['outcome'],
				'status_code' => $attempt['status_code'],
				'via_proxy'   => $attempt['via_proxy'],
			);

			$result['via_proxy']   = $attempt['via_proxy'];
			$result['status_code'] = $attempt['status_code'];
			$result['error']       = $attempt['error'];
			$result['data']        = $attempt['data'];

			if ( null !== $attempt['challenge'] ) {
				$result['challenge'] = $attempt['challenge'];
			}
			if ( 'challenge' === $attempt['outcome'] || ChallengeDetector::isBlockStatus( $attempt['status_code'] ) ) {
				$result['blocked'] = true;
			}

			if ( 'ok' === $attempt['outcome'] ) {
				$result['success'] = true;
				$result['tier']    = $tier;
				$result['blocked'] = false;
				$result['error']   = '';
				break;
			}
		}

		if ( '' !== $host ) {
			$this->updateHostState( $host, $result );
		}

		$this->record( $url, $result, $result['success'] ? (string) $result['tier'] : ( $result['blocked'] ? 'blocked' : 'failed' ) );

		return $result;
	}

	/**
	 * Tiers available for a URL, remembered tier first.
	 *
	 * @param string $url  URL.
	 * @param string $host Lowercase host.
	 * @return string[]
	 */
	public function tierOrder( string $url, string $host ): array {
		$tiers = array( self::TIER_PLAIN, self::TIER_BROWSER );

		$escalation_allowed = ! ( function_exists( 'DataMachineEvents\\Core\\is_bot_blocked_host' ) && \DataMachineEvents\Core\is_bot_blocked_host( $url ) );

		// Proxy-routed hosts already use the proxy on the header tiers.
		if ( $escalation_allowed && '' !== $this->proxyUrl() && ! $this->routedViaProxy( $url ) ) {
			$tiers[] = self::TIER_PROXY;
		}

		if ( $escalation_allowed && ! empty( $this->settings['headless_enabled'] ) ) {
			$renderer = $this->renderer();
			if ( null !== $renderer && $renderer->isAvailable() ) {
				$tiers[] = self::TIER_HEADLESS;
			}
		}

		$remembered = '' === $host ? '' : (string) get_transient( $this->key( 'tier', $host ) );
		if ( '' !== $remembered && in_array( $remembered, $tiers, true ) ) {
			$tiers = array_merge( array( $remembered ), array_values( array_diff( $tiers, array( $remembered ) ) ) );
		}

		return $tiers;
	}

	/**
	 * Whether a failed attempt justifies trying the next tier.
	 *
	 * HTTP header tiers always retry each other (preserves the historical
	 * browser↔standard fallback). Proxy/headless tiers are only spent on
	 * bot-block signals: a challenge page, a block status, or a dropped
	 * connection — never on an ordinary 404/500.
	 *
	 * @param string $tier   Next tier.
	 * @param array  $result Result so far.
	 */
	private function shouldEscalate( string $tier, array $result ): bool {
		if ( in_array( $tier, array( self::TIER_PLAIN, self::TIER_BROWSER ), true ) ) {
			return true;
		}

		foreach ( $result['attempts'] as $attempt ) {
			if ( 'challenge' === $attempt['outcome']
				|| 'error' === $attempt['outcome']
				|| ChallengeDetector::isBlockStatus( (int) $attempt['status_code'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Run one tier.
	 *
	 * @return array{outcome: string, status_code: int, data: string, error: string, challenge: ?string, via_proxy: bool}
	 */
	private function attempt( string $tier, string $url, string $host, int $timeout, string $context ): array {
		$via_proxy = '' !== $this->proxyUrl()
			&& ( self::TIER_PROXY === $tier || self::TIER_HEADLESS === $tier || $this->routedViaProxy( $url ) );

		if ( self::TIER_HEADLESS === $tier ) {
			$rendered = $this->renderer()->render(
				$url,
				array(
					'proxy_url'   => $this->proxyUrl(),
					'profile_key' => $host,
					'timeout'     => (int) $this->settings['render_timeout'],
					'budget_ms'   => (int) $this->settings['render_budget_ms'],
				)
			);
			$response = array(
				'success'     => ! empty( $rendered['success'] ),
				'data'        => (string) ( $rendered['data'] ?? '' ),
				'status_code' => ! empty( $rendered['success'] ) ? 200 : 0,
				'error'       => (string) ( $rendered['error'] ?? '' ),
			);
		} else {
			$args = array(
				'timeout'      => $timeout,
				'browser_mode' => self::TIER_PLAIN !== $tier,
				'context'      => $context . ' [' . $tier . ']',
			);
			if ( $via_proxy ) {
				$args['proxy_url'] = $this->proxyUrl();
			}
			$response = \DataMachine\Core\HttpClient::get( $url, $args );
		}

		$body      = (string) ( $response['data'] ?? '' );
		$status    = (int) ( $response['status_code'] ?? 0 );
		$challenge = ChallengeDetector::vendor( $body );

		if ( null !== $challenge ) {
			$outcome = 'challenge';
		} elseif ( ! empty( $response['success'] ) ) {
			$outcome = 'ok';
		} elseif ( 0 === $status ) {
			$outcome = 'error';
		} else {
			$outcome = 'http_' . $status;
		}

		$error = (string) ( $response['error'] ?? '' );
		if ( 'challenge' === $outcome && '' === $error ) {
			$error = sprintf( '%s bot challenge served', $challenge );
		}
		if ( '' === $error && 'ok' !== $outcome ) {
			$error = 'HTTP ' . $status;
		}

		return array(
			'outcome'     => $outcome,
			'status_code' => $status,
			'data'        => $body,
			'error'       => $error,
			'challenge'   => $challenge,
			'via_proxy'   => $via_proxy,
		);
	}

	/**
	 * Wait until the per-host minimum interval has elapsed.
	 *
	 * @param string $host Lowercase host.
	 */
	private function throttle( string $host ): void {
		if ( '' === $host ) {
			return;
		}

		$interval = max( 0.0, (float) $this->settings['host_min_interval'] );
		$key      = $this->key( 'last', $host );
		$last     = (float) get_transient( $key );
		$now      = ( $this->clock )();

		if ( $interval > 0 && $last > 0 && ( $now - $last ) < $interval ) {
			$wait = $interval - ( $now - $last );

			// Probe deadline: never pace past it (no sleep once it has passed).
			$remaining = ProbeLimits::remaining( $now );
			if ( null !== $remaining ) {
				$wait = min( $wait, $remaining );
			}

			if ( $wait > 0 ) {
				( $this->sleeper )( $wait );
				$now += $wait;
			}
		}

		set_transient( $key, (string) $now, max( 60, (int) ceil( $interval ) ) );
	}

	/**
	 * Persist tier memory and failure/backoff state for a host.
	 *
	 * @param string $host   Lowercase host.
	 * @param array  $result Fetch result.
	 */
	private function updateHostState( string $host, array $result ): void {
		if ( $result['success'] ) {
			delete_transient( $this->key( 'failures', $host ) );
			if ( self::TIER_PLAIN === $result['tier'] ) {
				delete_transient( $this->key( 'tier', $host ) );
			} else {
				set_transient( $this->key( 'tier', $host ), $result['tier'], (int) $this->settings['tier_memory_ttl'] );
			}
			return;
		}

		if ( ! $result['blocked'] ) {
			return;
		}

		$failures = (int) get_transient( $this->key( 'failures', $host ) ) + 1;
		set_transient( $this->key( 'failures', $host ), $failures, WEEK_IN_SECONDS );

		$threshold = max( 1, (int) $this->settings['backoff_threshold'] );
		if ( $failures < $threshold ) {
			return;
		}

		$window = (int) min(
			(int) $this->settings['backoff_max'],
			(int) $this->settings['backoff_base'] * ( 2 ** min( 16, $failures - $threshold ) )
		);
		$until  = (int) ( $this->clock )() + $window;
		set_transient( $this->key( 'backoff', $host ), $until, $window );
	}

	/**
	 * Record metrics and broadcast the result.
	 *
	 * @param string $url    URL.
	 * @param array  $result Fetch result.
	 * @param string $bucket Metrics bucket (tier name, blocked, failed, backoff).
	 */
	private function record( string $url, array $result, string $bucket ): void {
		$metrics = get_option( self::METRICS_OPTION, array() );
		$metrics = is_array( $metrics ) ? $metrics : array();

		$metrics['counts']            = isset( $metrics['counts'] ) && is_array( $metrics['counts'] ) ? $metrics['counts'] : array();
		$metrics['counts'][ $bucket ] = (int) ( $metrics['counts'][ $bucket ] ?? 0 ) + 1;
		$metrics['updated_at']        = time();

		if ( ! empty( $result['via_proxy'] ) ) {
			$metrics['via_proxy']            = isset( $metrics['via_proxy'] ) && is_array( $metrics['via_proxy'] ) ? $metrics['via_proxy'] : array();
			$metrics['via_proxy'][ $bucket ] = (int) ( $metrics['via_proxy'][ $bucket ] ?? 0 ) + 1;
		}

		update_option( self::METRICS_OPTION, $metrics, false );

		/**
		 * Fires after every tiered fetch with the outcome and winning tier.
		 *
		 * @param array  $result Fetch result (body included).
		 * @param string $url    Requested URL.
		 */
		do_action( 'data_machine_events_fetch_tier_result', $result, $url );
	}

	/**
	 * Aggregate tier metrics: counts per winning tier plus blocked/failed/backoff.
	 *
	 * `via_proxy` holds the same buckets for fetches that went through the
	 * proxy; `via_proxy_hosts` counts proxy-routed requests per host
	 * (ProxyRouter, including dedicated handlers).
	 *
	 * @return array{counts?: array<string, int>, via_proxy?: array<string, int>, via_proxy_hosts?: array<string, int>, updated_at?: int}
	 */
	public static function metrics(): array {
		$metrics = get_option( self::METRICS_OPTION, array() );
		return is_array( $metrics ) ? $metrics : array();
	}

	/**
	 * Configured proxy URL.
	 */
	private function proxyUrl(): string {
		return FetchTierSettings::proxyUrl( $this->settings );
	}

	/**
	 * Whether a URL's host is on `proxy_hosts` (always egresses via the proxy).
	 *
	 * @param string $url URL.
	 */
	private function routedViaProxy( string $url ): bool {
		return FetchTierSettings::routesViaProxy( $url, $this->settings );
	}

	/**
	 * Resolve the headless renderer (injected, filtered, or Chromium).
	 */
	private function renderer(): ?HeadlessRenderer {
		if ( ! $this->renderer_resolved ) {
			$this->renderer_resolved = true;

			/**
			 * Filter the headless renderer used by the tiered fetcher.
			 *
			 * @param HeadlessRenderer|null $renderer Renderer, or null for Chromium.
			 * @param array                 $settings Fetch tier settings.
			 */
			$filtered       = apply_filters( 'data_machine_events_headless_renderer', null, $this->settings );
			$this->renderer = $filtered instanceof HeadlessRenderer ? $filtered : new ChromiumRenderer( $this->settings );
		}

		return $this->renderer;
	}

	/**
	 * Transient key for host state.
	 *
	 * @param string $kind State kind.
	 * @param string $host Lowercase host.
	 */
	private function key( string $kind, string $host ): string {
		return self::TRANSIENT_PREFIX . $kind . '_' . md5( $host );
	}
}
