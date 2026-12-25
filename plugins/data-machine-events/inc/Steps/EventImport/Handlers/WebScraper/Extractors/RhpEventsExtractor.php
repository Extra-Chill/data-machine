<?php
// phpcs:disable WordPress.DateTime.RestrictedFunctions.date_date,Squiz.PHP.CommentedOutCode.Found -- Existing callback contracts, trusted identifiers, and renderer boundaries are reviewed and intentional.
/**
 * RHP Events extractor.
 *
 * Extracts event data from websites using the RHP Events WordPress plugin by parsing
 * the structured HTML event listings with consistent CSS class patterns.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors;

use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\PageVenueExtractor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RhpEventsExtractor extends BaseExtractor {

	public const VENUE_QUERY_PARAM = 'rhp_venue';

	/** @return string[]|null Requested slugs, or null when no filter is configured. */
	public static function venueFilterFromUrl( string $url ): ?array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $params );
		$filter = $params[ self::VENUE_QUERY_PARAM ] ?? null;
		if ( null === $filter ) {
			return null;
		}

		return is_string( $filter ) ? array_map( 'trim', explode( ',', strtolower( $filter ) ) ) : array();
	}

	public function canExtract( string $html ): bool {
		return strpos( $html, 'rhpSingleEvent' ) !== false
			&& strpos( $html, 'rhp-event' ) !== false;
	}

	public function extract( string $html, string $source_url ): array {
		$loaded      = $this->loadDom( $html );
		$xpath       = $loaded['xpath'];
		$event_nodes = $this->queryElements( $xpath, "//*[contains(@class, 'rhpSingleEvent')]" );

		if ( empty( $event_nodes ) ) {
			return array();
		}

		$page_venue = PageVenueExtractor::extract( $html, $source_url );

		$current_year = $this->detectYear( $xpath );
		$venue_filter = self::venueFilterFromUrl( $source_url );
		$events       = array();

		foreach ( $event_nodes as $event_node ) {
			$normalized = $this->normalizeEvent( $xpath, $event_node, $current_year, $source_url );
			if ( null !== $venue_filter && ( ! isset( $normalized['venueSlug'] ) || ! in_array( $normalized['venueSlug'], $venue_filter, true ) ) ) {
				continue;
			}
			if ( ! empty( $normalized['title'] ) ) {
				$event_venue = $normalized['venue'] ?? '';
				$page_name   = $page_venue['venue'];
				// Page-level address and timezone belong to the site's venue, not its siblings.
				if ( '' === $event_venue || '' === $page_name || 0 === strcasecmp( $event_venue, $page_name ) || Venue_Taxonomy::venue_names_are_variants( $event_venue, $page_name ) ) {
					$normalized = $this->mergePageVenueData( $normalized, $page_venue );
				}
				$events[] = $normalized;
			}
		}

		return $events;
	}

	// mergePageVenueData() is inherited from BaseExtractor.

	public function getMethod(): string {
		return 'rhp_events';
	}

	/**
	 * Detect year from month separator or use current year.
	 *
	 * RHP Events displays month separators like "December 2025" which include the year.
	 */
	private function detectYear( \DOMXPath $xpath ): int {
		$month_separators = $this->queryElements( $xpath, "//*[contains(@class, 'rhp-events-list-separator-month')]" );

		foreach ( $month_separators as $separator ) {
			$text = trim( $separator->textContent );
			if ( preg_match( '/\b(20\d{2})\b/', $text, $matches ) ) {
				return (int) $matches[1];
			}
		}
		return (int) date( 'Y' );
	}

	/**
	 * Normalize RHP event node to standardized format.
	 */
	private function normalizeEvent( \DOMXPath $xpath, \DOMElement $node, int $year, string $source_url ): array {
		$event = array(
			'title'       => $this->extractTitle( $xpath, $node ),
			'description' => '', // RHP list view doesn't include descriptions
		);

		$this->parseDate( $event, $xpath, $node, $year );
		$this->parseTime( $event, $xpath, $node );
		$this->parseVenue( $event, $xpath, $node );
		$this->parsePrice( $event, $xpath, $node );
		$this->parseImage( $event, $xpath, $node );
		$this->parseLinks( $event, $xpath, $node, $source_url );
		$this->parseAgeRestriction( $event, $xpath, $node );

		return $event;
	}

	/**
	 * Extract event title.
	 */
	private function extractTitle( \DOMXPath $xpath, \DOMElement $node ): string {
		$selectors = array(
			".//*[contains(@class, 'rhp-event__title--list')]",
			".//h2[contains(@class, 'eventTitle')]",
			".//*[contains(@class, 'eventTitleDiv')]//a",
		);

		foreach ( $selectors as $selector ) {
			$title_node = $this->queryFirstElement( $xpath, $selector, $node );
			if ( $title_node ) {
				return $this->sanitizeText( $title_node->textContent );
			}
		}

		return '';
	}

	/**
	 * Parse date from event node.
	 *
	 * RHP displays dates like "Fri, Dec 26" without year.
	 */
	private function parseDate( array &$event, \DOMXPath $xpath, \DOMElement $node, int $year ): void {
		$date_node = $this->queryFirstElement( $xpath, ".//*[contains(@class, 'singleEventDate')]", $node );
		if ( ! $date_node ) {
			return;
		}

		$date_text = trim( $date_node->textContent );
		// Pattern: "Fri, Dec 26" or "Sat, Dec 27"
		if ( preg_match( '/\w+,?\s*(\w+)\s+(\d{1,2})/', $date_text, $matches ) ) {
			$month = $matches[1];
			$day   = $matches[2];

			$date_string = "{$month} {$day}, {$year}";
			$timestamp   = strtotime( $date_string );

			if ( false !== $timestamp ) {
				// If the parsed date is in the past, try next year
				if ( $timestamp < strtotime( '-1 day' ) ) {
					$next_year = strtotime( "{$month} {$day}, " . ( $year + 1 ) );
					if ( false !== $next_year ) {
						$timestamp = $next_year;
					}
				}
				$event['startDate'] = date( 'Y-m-d', $timestamp );
			}
		}
	}

	/**
	 * Parse time from event node.
	 *
	 * RHP displays times like "Doors: 7 pm | Show: 8 pm" or "Doors: 7 pm // Show: 8 pm"
	 */
	private function parseTime( array &$event, \DOMXPath $xpath, \DOMElement $node ): void {
		$selectors = array(
			".//*[contains(@class, 'rhp-event__time-text--list')]",
			".//*[contains(@class, 'eventDoorStartDate')]",
			".//*[contains(@class, 'rhp-event__doortext--card')]",
		);

		$time_node = null;
		foreach ( $selectors as $selector ) {
			$time_node = $this->queryFirstElement( $xpath, $selector, $node );
			if ( $time_node ) {
				break;
			}
		}

		if ( ! $time_node ) {
			return;
		}

		$time_text = trim( $time_node->textContent );

		// Extract doors time (supports both | and // separators)
		if ( preg_match( '/doors[:\s]*(\d{1,2}(?::\d{2})?\s*(?:am|pm)?)/i', $time_text, $matches ) ) {
			$event['doorsTime'] = $this->normalizeTime( $matches[1] );
		}

		// Extract show time as start time
		if ( preg_match( '/show[:\s]*(\d{1,2}(?::\d{2})?\s*(?:am|pm)?)/i', $time_text, $matches ) ) {
			$event['startTime'] = $this->normalizeTime( $matches[1] );
		} elseif ( ! empty( $event['doorsTime'] ) ) {
			// If no show time, use doors time as start
			$event['startTime'] = $event['doorsTime'];
		}
	}

	/**
	 * @deprecated Use BaseExtractor::parseTimeString() instead.
	 */
	private function normalizeTime( string $time ): string {
		return $this->parseTimeString( $time );
	}

	/**
	 * Parse venue from event node.
	 *
	 * Prefer the per-row venue link; older templates use the tagline.
	 */
	private function parseVenue( array &$event, \DOMXPath $xpath, \DOMElement $node ): void {
		$link = $this->queryFirstElement( $xpath, ".//a[contains(concat(' ', normalize-space(@class), ' '), ' venueLink ')]", $node );
		if ( $link ) {
			$path = (string) wp_parse_url( $link->getAttribute( 'href' ), PHP_URL_PATH );
			if ( preg_match( '#(?:^|/)venue/([^/]+)/?$#', $path, $matches ) ) {
				$event['venueSlug'] = strtolower( rawurldecode( $matches[1] ) );
			}

			$name = $this->sanitizeText( $link->getAttribute( 'title' ) );
			if ( '' === $name ) {
				$name = $this->sanitizeText( $link->textContent );
			}
			if ( '' !== $name ) {
				$event['venue'] = $name;
				return;
			}
		}

		$venue_node = $this->queryFirstElement( $xpath, ".//*[contains(@class, 'eventTagLine')]", $node );
		if ( $venue_node ) {
			$event['venue'] = $this->sanitizeText( $venue_node->textContent );
		}
	}

	/**
	 * Parse price from event node.
	 *
	 * RHP displays prices like "$12.70" or "$24.20 / Day Of : $30.05"
	 */
	private function parsePrice( array &$event, \DOMXPath $xpath, \DOMElement $node ): void {
		$price_node = $this->queryFirstElement( $xpath, ".//*[contains(@class, 'rhp-event__cost-text--list')]", $node );
		if ( ! $price_node ) {
			return;
		}

		$price_text = trim( $price_node->textContent );

		// Extract first price (advance price)
		if ( preg_match( '/\$[\d,]+(?:\.\d{2})?/', $price_text, $matches ) ) {
			$event['price'] = $this->sanitizeText( $matches[0] );
		}

		// Store full price text for context
		$event['priceDescription'] = $this->sanitizeText( $price_text );
	}

	/**
	 * Parse image from event node.
	 */
	private function parseImage( array &$event, \DOMXPath $xpath, \DOMElement $node ): void {
		$selectors = array(
			".//img[contains(@class, 'eventListImage')]",
			".//img[contains(@class, 'rhp-event__image')]",
			".//*[contains(@class, 'rhp-event-thumb')]//img",
		);

		foreach ( $selectors as $selector ) {
			$img_node = $this->queryFirstElement( $xpath, $selector, $node );
			if ( $img_node && $img_node->hasAttribute( 'src' ) ) {
				$event['imageUrl'] = esc_url_raw( $img_node->getAttribute( 'src' ) );
				return;
			}
		}
	}

	/**
	 * Parse ticket and event URLs.
	 */
	private function parseLinks( array &$event, \DOMXPath $xpath, \DOMElement $node, string $source_url ): void {
		// Ticket URL - look for Buy Tickets link
		$ticket_node = $this->queryFirstElement( $xpath, ".//*[contains(@class, 'rhp-event-cta')]//a[contains(@href, 'etix') or contains(@href, 'ticket') or contains(text(), 'Ticket')]", $node );
		if ( $ticket_node && $ticket_node->hasAttribute( 'href' ) ) {
			$event['ticketUrl'] = esc_url_raw( $ticket_node->getAttribute( 'href' ) );
		}

		// Event detail URL - look for More Info link or title link
		$detail_selectors = array(
			".//*[contains(@class, 'eventMoreInfo')]//a",
			".//*[contains(@class, 'eventTitleDiv')]//a",
			".//a[contains(@class, 'url')]",
		);

		foreach ( $detail_selectors as $selector ) {
			$detail_node = $this->queryFirstElement( $xpath, $selector, $node );
			if ( $detail_node && $detail_node->hasAttribute( 'href' ) ) {
				$href = $detail_node->getAttribute( 'href' );
				// Make absolute if relative
				if ( strpos( $href, 'http' ) !== 0 ) {
					$parsed = wp_parse_url( $source_url );
					$base   = ( $parsed['scheme'] ?? 'https' ) . '://' . ( $parsed['host'] ?? '' );
					$href   = $base . '/' . ltrim( $href, '/' );
				}
				$event['eventUrl'] = esc_url_raw( $href );
				break;
			}
		}
	}

	/**
	 * Parse age restriction.
	 */
	private function parseAgeRestriction( array &$event, \DOMXPath $xpath, \DOMElement $node ): void {
		$age_node = $this->queryFirstElement( $xpath, ".//*[contains(@class, 'rhp-event__age-restriction')]", $node );
		if ( $age_node ) {
			$event['ageRestriction'] = $this->sanitizeText( $age_node->textContent );
		}
	}
}
