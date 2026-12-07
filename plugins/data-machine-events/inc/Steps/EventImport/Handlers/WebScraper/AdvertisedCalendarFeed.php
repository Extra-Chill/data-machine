<?php
/**
 * Advertised iCal feed discovery.
 *
 * Listing pages that render events client-side (e.g. City Winery's Shopify
 * pages driven by a vivenu widget) often still advertise a machine-readable
 * feed in their <head>:
 *
 *     <link rel="alternate" type="text/calendar" href="https://.../events.ics">
 *
 * This helper finds that link, resolves it against the page URL and
 * percent-encodes characters that are unsafe in a URL (raw spaces in the
 * path are common: ".../feeds/New York City/events.ics").
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\WebScraper
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper;

use WP_Http;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Discovers a text/calendar alternate link on an HTML page.
 */
class AdvertisedCalendarFeed {

	/**
	 * Return the first advertised iCal feed URL, or null when none is found.
	 *
	 * @param string $html     Page HTML.
	 * @param string $page_url URL the HTML was fetched from (base for relative hrefs).
	 * @return string|null Absolute, percent-encoded http(s) feed URL.
	 */
	public static function discover( string $html, string $page_url ): ?string {
		if ( '' === $html || false === stripos( $html, 'text/calendar' ) ) {
			return null;
		}

		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'link' ) ) ) {
			$rel  = strtolower( trim( (string) $tags->get_attribute( 'rel' ) ) );
			$type = strtolower( trim( (string) $tags->get_attribute( 'type' ) ) );
			$href = trim( (string) $tags->get_attribute( 'href' ) );

			if ( '' === $href || ! in_array( 'alternate', (array) preg_split( '/\s+/', $rel ), true ) ) {
				continue;
			}

			// Allow media-type parameters such as "text/calendar; charset=utf-8".
			if ( 'text/calendar' !== trim( explode( ';', $type )[0] ) ) {
				continue;
			}

			$url = self::resolve( $href, $page_url );
			if ( null !== $url ) {
				return $url;
			}
		}

		return null;
	}

	/**
	 * Resolve an href against the page URL and percent-encode unsafe characters.
	 *
	 * @param string $href     Raw href attribute value.
	 * @param string $page_url Page URL.
	 * @return string|null Absolute http(s) URL, or null when unusable.
	 */
	public static function resolve( string $href, string $page_url ): ?string {
		$href = self::encodeUnsafe( $href );
		if ( 0 === strpos( $href, 'webcal://' ) ) {
			$href = 'https://' . substr( $href, strlen( 'webcal://' ) );
		}

		$url    = WP_Http::make_absolute_url( $href, self::encodeUnsafe( $page_url ) );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ( 'http' !== $scheme && 'https' !== $scheme ) || '' === $host ) {
			return null;
		}

		return $url;
	}

	/**
	 * Percent-encode every character outside RFC 3986's unreserved/reserved
	 * sets. Existing percent escapes are preserved, so already-encoded URLs
	 * are left untouched.
	 *
	 * @param string $url URL or URL fragment.
	 * @return string
	 */
	public static function encodeUnsafe( string $url ): string {
		return (string) preg_replace_callback(
			'/[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]/',
			static fn( array $m ): string => rawurlencode( $m[0] ),
			$url
		);
	}
}
