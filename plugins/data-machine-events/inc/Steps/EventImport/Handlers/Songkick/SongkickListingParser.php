<?php
/**
 * Songkick listing page parser.
 *
 * Songkick's public listing pages (metro-area calendars, artist calendars and
 * venue calendars) embed one schema.org `MusicEvent` JSON-LD block per
 * listing row and render Rails `will_paginate` navigation with a
 * `rel="next"` link. This parser is pure: it takes page HTML and returns
 * standardized event arrays, so the handler, the test ability and the
 * fixture tests all share one mapping.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\Songkick
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\Songkick;

use DataMachineEvents\Core\DateTimeParser;
use DataMachineEvents\Core\VenueTimezoneResolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SongkickListingParser {

	/** Songkick host every listing and canonical URL lives on. */
	const HOST = 'www.songkick.com';

	/** Listing kinds the handler accepts, keyed by URL path segment. */
	const LISTING_KINDS = array(
		'metro-areas' => 'metro_area',
		'artists'     => 'artist',
		'venues'      => 'venue',
	);

	/** schema.org eventStatus suffixes mapped to the event schema statuses. */
	const STATUS_MAP = array(
		'EventCancelled'   => 'EventCancelled',
		'EventPostponed'   => 'EventPostponed',
		'EventRescheduled' => 'EventRescheduled',
		'EventScheduled'   => 'EventScheduled',
	);

	/**
	 * Normalize a configured Songkick listing URL.
	 *
	 * Accepts metro-area, artist and venue URLs with or without a locale
	 * prefix (`/en/`), query string or fragment. Artist and venue URLs are
	 * pointed at their `/calendar` view, which lists every upcoming date.
	 *
	 * @param string $url Configured URL.
	 * @return array{url: string, kind: string, id: string}|null Null when the URL is not a supported Songkick listing.
	 */
	public static function normalizeListingUrl( string $url ): ?array {
		$url = trim( $url );
		if ( '' === $url ) {
			return null;
		}
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'https://' . ltrim( $url, '/' );
		}

		$parts = wp_parse_url( $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( 'songkick.com' !== $host && self::HOST !== $host ) {
			return null;
		}

		$path = (string) ( $parts['path'] ?? '' );
		if ( ! preg_match( '#^(?:/[a-z]{2})?/(metro-areas|artists|venues)/(\d+)(-[a-z0-9\-]*)?(?:/calendar)?/?$#i', $path, $m ) ) {
			return null;
		}

		$segment = strtolower( $m[1] );
		$slug    = $m[2] . strtolower( $m[3] ?? '' );
		$path    = '/' . $segment . '/' . $slug;
		if ( 'metro-areas' !== $segment ) {
			$path .= '/calendar';
		}

		return array(
			'url'  => 'https://' . self::HOST . $path,
			'kind' => self::LISTING_KINDS[ $segment ],
			'id'   => $m[2],
		);
	}

	/**
	 * URL of one listing page. Page 1 is the bare listing URL, which is the
	 * variant Songkick's CDN serves from cache; `?page=1` is a separate,
	 * usually uncached, cache key.
	 *
	 * @param string $listing_url Normalized listing URL.
	 * @param int    $page        1-based page number.
	 */
	public static function pageUrl( string $listing_url, int $page ): string {
		return $page <= 1 ? $listing_url : add_query_arg( 'page', $page, $listing_url );
	}

	/**
	 * Whether the page links to a following page.
	 *
	 * @param string $html Page HTML.
	 */
	public static function hasNextPage( string $html ): bool {
		return 1 === preg_match( '#<a\b[^>]*\bclass="[^"]*\bnext_page\b[^"]*"[^>]*>#i', $html )
			|| 1 === preg_match( '#<a\b[^>]*\brel="next"[^>]*\bhref="[^"]*[?&]page=\d+#i', $html );
	}

	/**
	 * Extract raw schema.org MusicEvent/Event objects from JSON-LD blocks.
	 *
	 * @param string $html Page HTML.
	 * @return array<int, array> Raw event objects in page order.
	 */
	public static function extractJsonLdEvents( string $html ): array {
		if ( ! preg_match_all( '#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $matches ) ) {
			return array();
		}

		$events = array();
		foreach ( $matches[1] as $json ) {
			$decoded = json_decode( trim( html_entity_decode( $json, ENT_NOQUOTES, 'UTF-8' ) ), true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}

			$nodes = isset( $decoded['@graph'] ) && is_array( $decoded['@graph'] ) ? $decoded['@graph'] : $decoded;
			if ( isset( $nodes['@type'] ) ) {
				$nodes = array( $nodes );
			}

			foreach ( $nodes as $node ) {
				if ( ! is_array( $node ) ) {
					continue;
				}
				$types = (array) ( $node['@type'] ?? array() );
				if ( array_intersect( $types, array( 'MusicEvent', 'Event', 'Festival' ) ) ) {
					$events[] = $node;
				}
			}
		}

		return $events;
	}

	/**
	 * Songkick's numeric event ID from a concert or festival URL.
	 *
	 * Concert URLs look like `/concerts/43258196-artist-at-venue`; festival
	 * instances like `/festivals/3813674-name/id/43511458-name-2026`. The event
	 * ID is the last numeric segment that identifies the dated instance.
	 *
	 * @param string $url Songkick event URL.
	 */
	public static function eventId( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( preg_match( '#/id/(\d+)#', $path, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '#/concerts/(\d+)#', $path, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Canonical, tracking-free https Songkick URL.
	 *
	 * @param string $url Raw Songkick URL.
	 */
	public static function canonicalUrl( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $path || ( 'songkick.com' !== $host && self::HOST !== $host ) ) {
			return '';
		}
		$path = (string) preg_replace( '#^/[a-z]{2}(?=/)#', '', $path );
		return 'https://' . self::HOST . $path;
	}

	/**
	 * Map one raw JSON-LD event to the standardized event packet.
	 *
	 * Returns null when the event cannot be placed: no Songkick ID, no start
	 * date, or no venue name (online-only or malformed geography).
	 *
	 * @param array $raw Raw schema.org event.
	 * @return array|null Standardized event, or null when unusable.
	 */
	public static function mapEvent( array $raw ): ?array {
		$url = (string) ( $raw['url'] ?? '' );
		if ( '' === $url && ! empty( $raw['offers'][0]['url'] ) ) {
			$url = (string) $raw['offers'][0]['url'];
		}
		$event_id   = self::eventId( $url );
		$source_url = self::canonicalUrl( $url );
		if ( '' === $event_id || '' === $source_url ) {
			return null;
		}

		$location = $raw['location'] ?? array();
		if ( is_array( $location ) && isset( $location[0] ) && is_array( $location[0] ) ) {
			$location = $location[0];
		}
		if ( ! is_array( $location ) ) {
			$location = array();
		}
		$venue = self::text( $location['name'] ?? '' );
		if ( '' === $venue ) {
			return null;
		}

		$address = is_array( $location['address'] ?? null ) ? $location['address'] : array();
		$country = self::text( $address['addressCountry'] ?? '' );
		if ( is_array( $address['addressCountry'] ?? null ) ) {
			$country = self::text( $address['addressCountry']['name'] ?? '' );
		}
		$country_code = VenueTimezoneResolver::normalizeCountry( $country );
		$state        = self::text( $address['addressRegion'] ?? '' );
		$coordinates  = self::coordinates( $location['geo'] ?? null );

		$timezone = '';
		$resolved = VenueTimezoneResolver::resolveOffline( $coordinates, '' !== $country_code ? $country_code : $country, $state );
		if ( is_array( $resolved ) && DateTimeParser::isValidTimezone( $resolved['timezone'] ) ) {
			$timezone = $resolved['timezone'];
		}

		$start = self::splitLocal( (string) ( $raw['startDate'] ?? '' ) );
		if ( '' === $start['date'] || ! DateTimeParser::isValidYmd( $start['date'] ) ) {
			return null;
		}
		$start_parsed = DateTimeParser::parseLocal( $start['date'], $start['time'], $timezone );

		$end      = self::splitLocal( (string) ( $raw['endDate'] ?? '' ) );
		$end_date = '';
		$end_time = '';
		if ( '' !== $end['date'] && DateTimeParser::isValidYmd( $end['date'] ) && $end['date'] > $start['date'] ) {
			$end_parsed = DateTimeParser::parseLocal( $end['date'], $end['time'], $timezone );
			$end_date   = $end_parsed['date'];
			$end_time   = $end_parsed['time'];
		}

		$lineup = array();
		foreach ( (array) ( $raw['performer'] ?? array() ) as $performer ) {
			$name = is_array( $performer ) ? self::text( $performer['name'] ?? '' ) : self::text( (string) $performer );
			if ( '' !== $name && ! in_array( $name, $lineup, true ) ) {
				$lineup[] = $name;
			}
		}

		$title = self::cleanTitle( self::text( $raw['name'] ?? '' ), $venue );
		if ( '' === $title && ! empty( $lineup ) ) {
			$title = implode( ', ', $lineup );
		}

		$status_raw = (string) ( $raw['eventStatus'] ?? '' );
		$status_key = (string) preg_replace( '#^.*/#', '', $status_raw );

		$event = array(
			'source_item_id'   => $event_id,
			'title'            => $title,
			'startDate'        => $start_parsed['date'],
			'startTime'        => $start_parsed['time'],
			'endDate'          => $end_date,
			'endTime'          => $end_time,
			'venue'            => $venue,
			'artist'           => $lineup[0] ?? '',
			'price'            => '',
			'ticketUrl'        => '',
			'source_url'       => $source_url,
			'image'            => esc_url_raw( (string) ( $raw['image'] ?? '' ) ),
			'description'      => '',
			'venueAddress'     => self::text( $address['streetAddress'] ?? '' ),
			'venueCity'        => self::text( $address['addressLocality'] ?? '' ),
			'venueState'       => $state,
			'venueZip'         => self::text( $address['postalCode'] ?? '' ),
			'venueCountry'     => '' !== $country_code ? $country_code : $country,
			'venueWebsite'     => self::venueWebsite( $location['sameAs'] ?? '' ),
			'venueCoordinates' => $coordinates,
			'venueTimezone'    => $timezone,
		);

		if ( count( $lineup ) > 1 ) {
			$event['lineup'] = $lineup;
		}

		if ( isset( self::STATUS_MAP[ $status_key ] ) && 'EventScheduled' !== $status_key ) {
			$event['eventStatus'] = self::STATUS_MAP[ $status_key ];
		}

		return $event;
	}

	/**
	 * Parse a listing page into standardized events.
	 *
	 * @param string $html Page HTML.
	 * @return array{events: array<int, array>, raw_count: int, unmappable: int, has_next: bool}
	 */
	public static function parsePage( string $html ): array {
		$raw_events = self::extractJsonLdEvents( $html );
		$events     = array();
		$unmappable = 0;

		foreach ( $raw_events as $raw ) {
			$event = self::mapEvent( $raw );
			if ( null === $event ) {
				++$unmappable;
				continue;
			}
			$events[] = $event;
		}

		return array(
			'events'     => $events,
			'raw_count'  => count( $raw_events ),
			'unmappable' => $unmappable,
			'has_next'   => self::hasNextPage( $html ),
		);
	}

	/**
	 * Strip Songkick's " @ Venue" title suffix so titles match other sources.
	 *
	 * @param string $name  Raw event name.
	 * @param string $venue Venue name.
	 */
	public static function cleanTitle( string $name, string $venue ): string {
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		if ( '' !== $venue ) {
			$suffix = ' @ ' . $venue;
			if ( strlen( $name ) > strlen( $suffix ) && 0 === strcasecmp( substr( $name, -strlen( $suffix ) ), $suffix ) ) {
				return trim( substr( $name, 0, -strlen( $suffix ) ) );
			}
		}
		$at = strrpos( $name, ' @ ' );
		if ( false !== $at && $at > 0 ) {
			return trim( substr( $name, 0, $at ) );
		}
		return $name;
	}

	/**
	 * Split a schema.org local datetime ("2026-12-01T18:00:00" or "2026-12-01").
	 *
	 * Songkick emits venue-local wall-clock times without an offset.
	 *
	 * @param string $value Raw date or datetime.
	 * @return array{date: string, time: string}
	 */
	private static function splitLocal( string $value ): array {
		$value = trim( $value );
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2})(?::\d{2})?)?/', $value, $m ) ) {
			return array(
				'date' => '',
				'time' => '',
			);
		}
		return array(
			'date' => $m[1],
			'time' => $m[2] ?? '',
		);
	}

	/**
	 * Valid "lat,lng" from a GeoCoordinates node, or empty.
	 *
	 * @param mixed $geo GeoCoordinates node.
	 */
	private static function coordinates( $geo ): string {
		if ( ! is_array( $geo ) ) {
			return '';
		}
		$lat = $geo['latitude'] ?? null;
		$lng = $geo['longitude'] ?? null;
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return '';
		}
		$lat = (float) $lat;
		$lng = (float) $lng;
		if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ( 0.0 === $lat && 0.0 === $lng ) ) {
			return '';
		}
		return $lat . ',' . $lng;
	}

	/**
	 * Venue website from `sameAs`, ignoring Songkick's own pages.
	 *
	 * @param mixed $same_as sameAs value.
	 */
	private static function venueWebsite( $same_as ): string {
		$url = is_array( $same_as ) ? (string) ( $same_as[0] ?? '' ) : (string) $same_as;
		if ( '' === $url || false !== stripos( $url, 'songkick.com' ) ) {
			return '';
		}
		return esc_url_raw( $url );
	}

	/**
	 * Decode entities and sanitize a scalar text value.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function text( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return sanitize_text_field( html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
