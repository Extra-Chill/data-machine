<?php
/**
 * See Tickets listing parser.
 *
 * Pure HTML → event-row parser for public See Tickets (UK/EU) listing pages:
 * venue pages, promoter pages, tour pages, and location search results.
 * See Tickets publishes schema.org Event JSON-LD on these pages, so the
 * parser reads the embedded JSON-LD and never scrapes rendered markup.
 *
 * Kept free of HTTP and WordPress pipeline state so fixture tests can drive
 * it directly.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\SeeTickets
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\SeeTickets;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SeeTicketsListingParser {

	/** Schema.org types treated as events. */
	private const EVENT_TYPES = array( 'Event', 'MusicEvent', 'Festival', 'ComedyEvent', 'TheaterEvent', 'DanceEvent' );

	/** Recursion guard for JSON-LD graphs. */
	private const MAX_DEPTH = 10;

	/**
	 * Text markers of the See Tickets anti-bot interstitial.
	 *
	 * The interstitial is served with HTTP 403 today, but a 200 with the
	 * same body must also count as blocked so we never parse it as "empty".
	 */
	private const BLOCK_MARKERS = array(
		'Unusual Traffic Detected',
		'mainwebapp/busypages',
		'cf-challenge',
	);

	/**
	 * Whether an HTML body is the See Tickets anti-bot / busy interstitial.
	 */
	public static function isBlockPage( string $html ): bool {
		foreach ( self::BLOCK_MARKERS as $marker ) {
			if ( false !== stripos( $html, $marker ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Parse every Event node embedded as JSON-LD in a listing page.
	 *
	 * @param string $html Listing page HTML.
	 * @return array<int, array<string, mixed>> Normalized raw rows (see mapNode()).
	 */
	public static function parse( string $html ): array {
		if ( ! preg_match_all( '/<script[^>]*type=["\']application\/ld(?:\+|&#x2B;|&#43;|&plus;)json["\'][^>]*>(.*?)<\/script>/is', $html, $matches ) ) {
			return array();
		}

		$rows = array();
		$seen = array();

		foreach ( $matches[1] as $json ) {
			$data = json_decode( trim( $json ), true );
			if ( ! is_array( $data ) ) {
				continue;
			}

			$nodes = array();
			self::collect( $data, $nodes, 0 );

			foreach ( $nodes as $node ) {
				$row = self::mapNode( $node );
				if ( null === $row ) {
					continue;
				}
				$key = '' !== $row['id'] ? $row['id'] : md5( $row['title'] . '|' . $row['start'] . '|' . $row['venue'] );
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$rows[]       = $row;
			}
		}

		return $rows;
	}

	/**
	 * Whether a listing page links to the given page number.
	 *
	 * Recognises `rel="next"` and any href carrying `page=<n>`.
	 */
	public static function hasNextPage( string $html, int $next_page ): bool {
		if ( preg_match( '/<(?:link|a)\b[^>]*rel=["\']next["\']/i', $html ) ) {
			return true;
		}
		return (bool) preg_match( '/href=["\'][^"\']*[?&](?:amp;)?page=' . $next_page . '(?:[&"\'#])/i', $html );
	}

	/**
	 * Extract the stable See Tickets event ID from an event URL.
	 *
	 * Event URLs end in a numeric ID: /event/{slug}/{venue-slug}/{id}.
	 */
	public static function eventIdFromUrl( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( preg_match( '#/event/(?:[^/]+/)*(\d+)/?$#i', $path, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Canonical event URL: scheme, host, and path only (drops tracking/affiliate query).
	 */
	public static function canonicalUrl( string $url ): string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES ) );
		// Search result JSON-LD uses root-relative event URLs ("/event/...").
		if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			$url = 'https://www.seetickets.com' . $url;
		}
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			return '';
		}
		return 'https://' . strtolower( $parts['host'] ) . ( $parts['path'] ?? '/' );
	}

	/**
	 * @param mixed $node      Decoded JSON-LD node.
	 * @param array $collected Accumulator.
	 * @param int   $depth     Recursion depth.
	 */
	private static function collect( $node, array &$collected, int $depth ): void {
		if ( $depth > self::MAX_DEPTH || ! is_array( $node ) ) {
			return;
		}

		if ( array_is_list( $node ) ) {
			foreach ( $node as $child ) {
				self::collect( $child, $collected, $depth + 1 );
			}
			return;
		}

		if ( self::isEvent( $node ) ) {
			$collected[] = $node;
		}

		foreach ( array( '@graph', 'subEvent', 'event', 'events' ) as $key ) {
			if ( isset( $node[ $key ] ) && is_array( $node[ $key ] ) ) {
				self::collect( $node[ $key ], $collected, $depth + 1 );
			}
		}

		if ( isset( $node['itemListElement'] ) && is_array( $node['itemListElement'] ) ) {
			foreach ( $node['itemListElement'] as $item ) {
				if ( is_array( $item ) && isset( $item['item'] ) && is_array( $item['item'] ) ) {
					self::collect( $item['item'], $collected, $depth + 1 );
				} else {
					self::collect( $item, $collected, $depth + 1 );
				}
			}
		}
	}

	private static function isEvent( array $node ): bool {
		$types = (array) ( $node['@type'] ?? array() );
		foreach ( $types as $type ) {
			if ( is_string( $type ) && in_array( $type, self::EVENT_TYPES, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Map one JSON-LD Event node to a raw See Tickets row.
	 *
	 * @return array<string, mixed>|null Null when name or startDate is missing.
	 */
	private static function mapNode( array $node ): ?array {
		$title = self::text( $node['name'] ?? '' );
		$start = is_string( $node['startDate'] ?? null ) ? trim( $node['startDate'] ) : '';
		if ( '' === $title || '' === $start ) {
			return null;
		}

		$offers    = self::offers( $node['offers'] ?? array() );
		$event_url = is_string( $node['url'] ?? null ) ? $node['url'] : '';
		$offer_url = '';
		foreach ( $offers as $offer ) {
			if ( is_string( $offer['url'] ?? null ) && '' !== $offer['url'] ) {
				$offer_url = $offer['url'];
				break;
			}
		}

		$url = self::canonicalUrl( '' !== $event_url ? $event_url : $offer_url );
		$id  = self::eventIdFromUrl( $url );
		if ( '' === $id && '' !== $offer_url ) {
			$id = self::eventIdFromUrl( self::canonicalUrl( $offer_url ) );
		}
		if ( '' === $id && is_string( $node['@id'] ?? null ) ) {
			$id = self::eventIdFromUrl( $node['@id'] );
		}

		$location = $node['location'] ?? array();
		if ( is_array( $location ) && array_is_list( $location ) ) {
			$location = $location[0] ?? array();
		}
		$location = is_array( $location ) ? $location : array( 'name' => (string) $location );
		$address  = $location['address'] ?? array();
		if ( is_string( $address ) ) {
			$address = array( 'streetAddress' => $address );
		}
		$address = is_array( $address ) ? $address : array();
		$country = $address['addressCountry'] ?? '';
		if ( is_array( $country ) ) {
			$country = $country['name'] ?? $country['@id'] ?? '';
		}

		$geo         = is_array( $location['geo'] ?? null ) ? $location['geo'] : array();
		$coordinates = '';
		if ( isset( $geo['latitude'], $geo['longitude'] ) && is_numeric( $geo['latitude'] ) && is_numeric( $geo['longitude'] ) ) {
			$coordinates = $geo['latitude'] . ',' . $geo['longitude'];
		}

		return array(
			'id'           => $id,
			'title'        => $title,
			'start'        => $start,
			'end'          => is_string( $node['endDate'] ?? null ) ? trim( $node['endDate'] ) : '',
			'url'          => $url,
			'description'  => is_string( $node['description'] ?? null ) ? $node['description'] : '',
			'image'        => self::image( $node['image'] ?? '' ),
			'status'       => self::status( $node['eventStatus'] ?? '' ),
			'performers'   => self::names( $node['performer'] ?? array() ),
			'venue'        => self::text( $location['name'] ?? '' ),
			'street'       => self::text( $address['streetAddress'] ?? '' ),
			'city'         => self::text( $address['addressLocality'] ?? '' ),
			'region'       => self::text( $address['addressRegion'] ?? '' ),
			'postcode'     => self::text( $address['postalCode'] ?? '' ),
			'country'      => self::text( (string) $country ),
			'coordinates'  => $coordinates,
			'offers'       => $offers,
			'availability' => self::status( $offers[0]['availability'] ?? '' ),
		);
	}

	/**
	 * @param mixed $offers Offer, AggregateOffer, or list of offers.
	 * @return array<int, array<string, mixed>>
	 */
	private static function offers( $offers ): array {
		if ( ! is_array( $offers ) || empty( $offers ) ) {
			return array();
		}
		if ( ! array_is_list( $offers ) ) {
			$offers = isset( $offers['offers'] ) && is_array( $offers['offers'] ) && array_is_list( $offers['offers'] )
				? array_merge( array( $offers ), $offers['offers'] )
				: array( $offers );
		}
		return array_values( array_filter( $offers, 'is_array' ) );
	}

	/** Strip a schema.org URL prefix from an enum value (EventCancelled, SoldOut). */
	private static function status( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		$pos   = strrpos( $value, '/' );
		return false === $pos ? $value : substr( $value, $pos + 1 );
	}

	/**
	 * @param mixed $value Person/Organization node, list, or string.
	 * @return string[]
	 */
	private static function names( $value ): array {
		if ( is_string( $value ) ) {
			return '' !== trim( $value ) ? array( self::text( $value ) ) : array();
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		if ( ! array_is_list( $value ) ) {
			$value = array( $value );
		}
		$names = array();
		foreach ( $value as $item ) {
			$name = is_array( $item ) ? self::text( $item['name'] ?? '' ) : self::text( (string) $item );
			if ( '' !== $name && ! in_array( $name, $names, true ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/** @param mixed $image */
	private static function image( $image ): string {
		if ( is_array( $image ) ) {
			$image = array_is_list( $image ) ? ( $image[0] ?? '' ) : $image;
			if ( is_array( $image ) ) {
				$image = $image['url'] ?? $image['contentUrl'] ?? '';
			}
		}
		return is_string( $image ) ? trim( $image ) : '';
	}

	/** @param mixed $value */
	private static function text( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return trim( html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
