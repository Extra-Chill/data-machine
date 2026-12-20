<?php
/**
 * Short-circuit AI web_fetch requests to bot-blocked ticketing domains.
 *
 * The Data Machine `web_fetch` AI tool lets event pipelines fetch arbitrary
 * URLs to enrich event data. In practice the AI repeatedly points it at
 * ticketing platforms (Ticketmaster, TicketWeb, AXS, SeatGeek, etc.) that
 * structurally block server-side bots and return HTTP 403 — regardless of
 * User-Agent. Each blocked fetch still happens *inside* a billed AI model
 * turn, so the failure is pure wasted OpenAI spend, and the job frequently
 * ends in `failed - tool_result_failed`.
 *
 * Ticketing domains account for a large share of failed fetches in event
 * automation, particularly within the Ticketmaster domain family.
 *
 * Ticketmaster data is *already* imported through the structured Ticketmaster
 * Discovery API handler (inc/Steps/EventImport/Handlers/Ticketmaster/), so the
 * AI never needs to scrape ticketmaster.com at all.
 *
 * Advertise the policy on the resolved tool and enforce it before dispatch
 * for browser-mode GETs. Structured API requests do not use that fingerprint.
 *
 * @package DataMachineEvents
 * @subpackage Core
 * @since 0.41.0
 */

namespace DataMachineEvents\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register the web_fetch guard.
 */
function register_web_fetch_guard(): void {
	add_filter( 'pre_http_request', __NAMESPACE__ . '\\block_ticketing_web_fetch', 10, 3 );
	add_filter( 'datamachine_resolved_tools', __NAMESPACE__ . '\\describe_web_fetch_policy' );
}

/** Tell the model which URLs to avoid before it decides whether to call the tool. */
function describe_web_fetch_policy( array $tools ): array {
	if ( ! isset( $tools['web_fetch']['description'] ) ) {
		return $tools;
	}

	$hosts = blocked_web_fetch_hosts();
	if ( ! empty( $hosts ) ) {
		$tools['web_fetch']['description'] .= ' Do not fetch URLs (including embedded frames) on these blocked domains or their subdomains: '
			. implode( ', ', $hosts ) . '. Use structured data already supplied by the import source instead. Do not retry a policy-blocked URL.';
	}

	return $tools;
}

/**
 * Default list of host suffixes the AI web_fetch tool should never scrape.
 *
 * These are ticketing/discovery platforms that structurally block server-side
 * bots (HTTP 403) and whose data is either already imported via a structured
 * API handler (Ticketmaster Discovery API) or otherwise not usefully scrapable.
 *
 * Matched as case-insensitive host suffixes, so `ticketmaster.com` also covers
 * `www.ticketmaster.com` and `ticketmaster.ca` is matched on its own entry.
 *
 * @return string[] Lowercase host suffixes.
 */
function blocked_web_fetch_hosts(): array {
	$hosts = array(
		// Ticketmaster family (already imported via the Discovery API handler).
		'ticketmaster.com',
		'ticketmaster.ca',
		'ticketmaster.evyy.net',
		'livenation.com',
		// TicketWeb (Ticketmaster-owned, same bot block).
		'ticketweb.com',
		'ticketweb.ca',
		// Other primary-ticketing platforms that reliably 403 server-side bots.
		'axs.com',
		'seatgeek.com',
		'bandsintown.com',
		'tixr.com',
	);

	/**
	 * Filter the host suffixes blocked for the AI web_fetch tool.
	 *
	 * Other sites or future maintainers can add/remove ticketing domains
	 * without a code change in this plugin.
	 *
	 * @param string[] $hosts Lowercase host suffixes.
	 */
	$hosts = apply_filters( 'data_machine_events_web_fetch_blocked_hosts', $hosts );

	return array_values( array_filter( array_map( 'strtolower', (array) $hosts ) ) );
}

/**
 * Short-circuit a web_fetch HTTP request to a bot-blocked ticketing domain.
 *
 * Hooked on `pre_http_request`. Returning a non-false value short-circuits
 * WordPress's HTTP API and prevents the outbound request entirely.
 *
 * We only intervene when BOTH conditions hold:
 *   1. The target host matches a blocked ticketing domain.
 *   2. The request uses the browser-mode GET fingerprint shared by web_fetch
 *      and the scraper, so we do not interfere
 *      with the plugin's own structured API calls (Ticketmaster Discovery,
 *      DICE, etc.) which use a different header profile.
 *
 * @param false|array|\WP_Error $preempt Short-circuit return value. Default false.
 * @param array                 $args    HTTP request arguments.
 * @param mixed                 $url     The request URL (string when delivered by the HTTP API).
 * @return false|array|\WP_Error Passthrough of any earlier short-circuit, false to allow the request, WP_Error to block it.
 */
function block_ticketing_web_fetch( $preempt, $args, $url ) {
	// Respect any earlier short-circuit.
	if ( false !== $preempt ) {
		return $preempt;
	}

	if ( ! is_string( $url ) || '' === $url ) {
		return $preempt;
	}

	// HttpClient sends Sec-Fetch-Mode: navigate in browser mode.
	// Structured API handlers in this plugin do not use that mode.
	$headers = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();
	if ( ! is_web_fetch_request( $headers, $args ) ) {
		return $preempt;
	}

	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	if ( '' === $host ) {
		return $preempt;
	}

	if ( ! host_matches_blocklist( $host, blocked_web_fetch_hosts() ) ) {
		return $preempt;
	}

	// HttpClient logs the policy refusal once; it is not a connection failure.
	return new \WP_Error(
		'web_fetch_blocked_ticketing_domain',
		sprintf(
			/* translators: %s: target host name. */
			__( 'Fetching "%s" was blocked by policy before dispatch. Do not retry this ticketing URL. Use structured data already supplied by the import source instead.', 'data-machine-events' ),
			$host
		),
		array(
			'host'                            => $host,
			'datamachine_http_policy_blocked' => true,
		)
	);
}

/**
 * Determine whether an HTTP request originates from the AI web_fetch tool.
 *
 * The web_fetch tool uses HttpClient browser_mode, which sets a distinctive
 * set of browser navigation headers. We require the Sec-Fetch-Mode: navigate
 * header (a fingerprint of browser_mode) on a GET request. This deliberately
 * avoids blocking the plugin's own structured API calls.
 *
 * @param array $headers Request headers (header name => value).
 * @param array $args    Full request args.
 * @return bool True when the request matches the web_fetch tool fingerprint.
 */
function is_web_fetch_request( array $headers, array $args ): bool {
	$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	if ( 'GET' !== $method ) {
		return false;
	}

	foreach ( $headers as $name => $value ) {
		if ( 0 === strcasecmp( (string) $name, 'Sec-Fetch-Mode' ) && 'navigate' === strtolower( (string) $value ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Check whether a host matches any suffix in the blocklist.
 *
 * Matches exact host or any subdomain of a blocked suffix, e.g. `ticketmaster.com`
 * matches `www.ticketmaster.com` and `ticketmaster.com`, but not `notticketmaster.com`.
 *
 * @param string   $host      Lowercase host to test.
 * @param string[] $blocklist Lowercase host suffixes.
 * @return bool True when the host is blocked.
 */
function host_matches_blocklist( string $host, array $blocklist ): bool {
	foreach ( $blocklist as $blocked ) {
		if ( '' === $blocked ) {
			continue;
		}
		if ( $host === $blocked || str_ends_with( $host, '.' . $blocked ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether a URL points at a host that structurally blocks automated imports.
 *
 * Public, reusable predicate over the SAME blocklist the web_fetch guard
 * enforces (the single source of truth, filterable via
 * `data_machine_events_web_fetch_blocked_hosts`). Any caller that fetches or
 * scrapes a user-supplied URL can use this to reject a known bot-blocked
 * ticketing/aggregator domain up front — before spending a network round-trip
 * that will only ever return HTTP 403 — and surface a clear message instead of
 * a generic "couldn't read that page" failure.
 *
 * This helper is deliberately domain-agnostic: it knows nothing about what the
 * caller intends to extract, only that the host is on the bot-blocked list.
 *
 * @param string $url Absolute http/https URL (or bare host).
 * @return bool True when the URL's host is a known bot-blocked domain.
 */
function is_bot_blocked_host( string $url ): bool {
	if ( '' === $url ) {
		return false;
	}

	$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
	if ( '' === $host ) {
		// Allow callers to pass a bare host instead of a full URL.
		$host = strtolower( trim( $url ) );
	}

	if ( '' === $host ) {
		return false;
	}

	return host_matches_blocklist( $host, blocked_web_fetch_hosts() );
}

/**
 * Generic, domain-agnostic message explaining why a bot-blocked host can't be
 * imported automatically, and what to do instead.
 *
 * Intentionally carries no assumption about what kind of content the caller is
 * importing — it only states that the source blocks automated requests and that
 * the user should provide the original source page instead. Callers can wrap or
 * localize this for their own surface.
 *
 * @param string $host The bot-blocked host (e.g. "www.bandsintown.com").
 * @return string Human-readable, generic guidance message.
 */
function bot_blocked_host_message( string $host ): string {
	return sprintf(
		/* translators: %s: the host name that was submitted, e.g. www.bandsintown.com */
		__( '%s blocks automated imports, so its listings can\'t be read automatically. Paste the original source page instead and we\'ll try again.', 'data-machine-events' ),
		$host
	);
}
