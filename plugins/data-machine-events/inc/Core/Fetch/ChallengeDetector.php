<?php
/**
 * Bot-challenge page detection for the tiered fetcher.
 *
 * Recognises interstitial challenge pages (Cloudflare managed/JS challenge,
 * SiteGround sgcaptcha, DataDome, generic "checking your browser") so the
 * tiered fetcher can tell "the server answered with a challenge" apart from
 * "the server answered with the page".
 *
 * Markers are deliberately limited to strings that only appear on the
 * challenge interstitial itself. Strings that also appear on normal pages
 * (for example Cloudflare's injected /cdn-cgi/challenge-platform/ beacon or a
 * Turnstile widget on a contact form) are excluded so real pages are not
 * misclassified.
 *
 * @package DataMachineEvents\Core\Fetch
 */

namespace DataMachineEvents\Core\Fetch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ChallengeDetector {

	/**
	 * Body markers mapped to the protection vendor they identify.
	 *
	 * @var array<string, string>
	 */
	private const MARKERS = array(
		'sgcaptcha'                       => 'siteground',
		'cloudflare-challenge'            => 'cloudflare',
		'window._cf_chl_opt'              => 'cloudflare',
		'<title>Just a moment...</title>' => 'cloudflare',
		'cf-browser-verification'         => 'cloudflare',
		'Checking your browser'           => 'generic',
		'geo.captcha-delivery.com'        => 'datadome',
		'_Incapsula_Resource'             => 'incapsula',
	);

	/**
	 * Identify the challenge vendor for a response body.
	 *
	 * @param string $body Response body.
	 * @return string|null Vendor slug, or null when the body is not a challenge page.
	 */
	public static function vendor( string $body ): ?string {
		if ( '' === $body ) {
			return null;
		}

		foreach ( self::MARKERS as $marker => $vendor ) {
			if ( false !== stripos( $body, $marker ) ) {
				return $vendor;
			}
		}

		return null;
	}

	/**
	 * Whether a response body is a bot challenge rather than page content.
	 *
	 * @param string $body Response body.
	 */
	public static function isChallenge( string $body ): bool {
		return null !== self::vendor( $body );
	}

	/**
	 * Whether an HTTP status is a bot-block style refusal worth escalating.
	 *
	 * @param int $status HTTP status code (0 for transport failures).
	 */
	public static function isBlockStatus( int $status ): bool {
		return in_array( $status, array( 401, 403, 429, 503 ), true );
	}
}
