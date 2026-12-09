<?php
/**
 * TicketWeb / Ticketmaster WordPress plugin extractor.
 *
 * Many independent rooms (The Independent, Brick & Mortar Music Hall, Neck of
 * the Woods, August Hall, Bimbo's 365 Club, ...) publish their calendar with
 * the TicketWeb "tw-plugin" WordPress plugin. It renders a server-side
 * upcoming-events list where each show is a `.tw-section` block with
 * consistent child classes:
 *
 *   .tw-name a            title + event detail link (`/tm-event/<slug>/`)
 *   .tw-event-date        "12.5", "Sat, Dec 5" or "December 05, 2026"
 *   .tw-event-time        "Show: 9:00 PM"
 *   .tw-event-door-time   "7:00 pm"
 *   .tw-price             "$22.39"
 *   .tw-age-restriction   "All Ages"
 *   .tw-attractions       "with Band A, Band B"
 *   .tw-info-price-buy-tix a.tw-buy-tix-btn   ticketweb/ticketmaster buy link
 *
 * The same page can render a featured slider and the full list, so events
 * are de-duplicated on detail URL + date.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors;

use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\PageVenueExtractor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TicketWebPluginExtractor extends BaseExtractor {

	private const SECTION_XPATH = "//*[contains(concat(' ', normalize-space(@class), ' '), ' tw-section ')]";

	/**
	 * English month names/abbreviations as a capturing regex group (case-insensitive use).
	 */
	private const MONTH_PATTERN = '\b(Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|June?|July?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)\b';

	public function canExtract( string $html ): bool {
		if ( false === strpos( $html, 'tw-section' ) || false === strpos( $html, 'tw-name' ) ) {
			return false;
		}

		return false !== strpos( $html, 'tw-plugin' )
			|| false !== strpos( $html, '/tm-event/' )
			|| false !== strpos( $html, 'tw-event-date' );
	}

	public function extract( string $html, string $source_url ): array {
		$loaded = $this->loadDom( $html );
		$xpath  = $loaded['xpath'];
		$nodes  = $this->queryElements( $xpath, self::SECTION_XPATH );

		if ( empty( $nodes ) ) {
			return array();
		}

		$page_venue = PageVenueExtractor::extract( $html, $source_url );
		$events     = array();
		$seen       = array();

		foreach ( $nodes as $node ) {
			$event = $this->normalizeEvent( $xpath, $node, $source_url );
			if ( '' === $event['title'] || empty( $event['startDate'] ) ) {
				continue;
			}

			$key = strtolower( ( $event['eventUrl'] ?? $event['title'] ) . '|' . $event['startDate'] );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$events[] = $this->mergePageVenueData( $event, $page_venue );
		}

		return $events;
	}

	public function getMethod(): string {
		return 'ticketweb_plugin';
	}

	/**
	 * Normalize a `get_events_for_calendar` admin-ajax response.
	 *
	 * The calendar view (FullCalendar) loads its events from admin-ajax. The
	 * response carries `events` (FullCalendar entries: id, title, start,
	 * displayTime, doors, venue HTML, image HTML, url "#tw-event-dialog-<id>")
	 * and `popupdata`, HTML with one `.tw-cal-event-popup#tw-event-dialog-<id>`
	 * block per event holding the detail link, buy link and price.
	 *
	 * @param array  $data       Decoded JSON response.
	 * @param string $source_url Calendar page URL (base for relative links).
	 * @return array Normalized events.
	 */
	public function extractCalendarResponse( array $data, string $source_url ): array {
		$entries = is_array( $data['events'] ?? null ) && ! empty( $data['events'] )
			? $data['events']
			: ( is_array( $data['mobile_events'] ?? null ) ? $data['mobile_events'] : array() );
		if ( empty( $entries ) ) {
			return array();
		}

		$popups = $this->parseCalendarPopups( is_string( $data['popupdata'] ?? null ) ? $data['popupdata'] : '', $source_url );
		$events = array();
		$seen   = array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$title = $this->decodeText( (string) ( $entry['title'] ?? '' ) );
			$start = (string) ( $entry['start'] ?? '' );
			if ( '' === $title || ! preg_match( '/^(\d{4}-\d{2}-\d{2})/', $start, $date ) ) {
				continue;
			}

			$id = (string) ( $entry['id'] ?? '' );
			if ( '' === $id && preg_match( '/tw-event-dialog-(\w+)/', (string) ( $entry['url'] ?? '' ), $m ) ) {
				$id = $m[1];
			}

			$key = '' !== $id ? 'id:' . $id : strtolower( $title . '|' . $date[1] );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$event = array(
				'title'       => $title,
				'description' => '',
				'startDate'   => $date[1],
			);

			$show = $this->parseTimeString( (string) ( $entry['displayTime'] ?? '' ) );
			if ( '' === $show && preg_match( '/\d{2}:\d{2}/', (string) ( $entry['sortkey'] ?? '' ), $m ) && '00:00' !== $m[0] ) {
				$show = $m[0];
			}
			$doors = $this->parseTimeString( (string) ( $entry['doors'] ?? '' ) );
			if ( '' !== $doors ) {
				$event['doorsTime'] = $doors;
			}
			if ( '' !== $show || '' !== $doors ) {
				$event['startTime'] = '' !== $show ? $show : $doors;
			}

			$venue = $this->decodeText( (string) ( $entry['venue'] ?? '' ) );
			if ( '' !== $venue ) {
				$event['venue'] = $venue;
			}

			if ( preg_match( '/<img[^>]+src=["\']([^"\']+)["\']/i', (string) ( $entry['imageUrl'] ?? '' ), $m ) ) {
				$event['imageUrl'] = esc_url_raw( $this->resolveUrl( html_entity_decode( $m[1], ENT_QUOTES ), $source_url ) );
			}

			if ( '' !== $id && isset( $popups[ $id ] ) ) {
				$event = array_merge( $event, $popups[ $id ] );
			}

			$events[] = $event;
		}

		return $events;
	}

	/**
	 * Parse `.tw-cal-event-popup` blocks keyed by event id.
	 *
	 * @param string $html       Response `popupdata` HTML.
	 * @param string $source_url Calendar page URL (base for relative links).
	 * @return array<string, array<string, string>> id => event fields (eventUrl, ticketUrl, price, imageUrl, description).
	 */
	private function parseCalendarPopups( string $html, string $source_url ): array {
		if ( '' === trim( $html ) || false === strpos( $html, 'tw-event-dialog-' ) ) {
			return array();
		}

		$xpath  = $this->loadDom( '<div>' . $html . '</div>' )['xpath'];
		$popups = array();

		foreach ( $this->queryElements( $xpath, "//*[starts-with(@id, 'tw-event-dialog-')]" ) as $node ) {
			$id     = substr( $node->getAttribute( 'id' ), strlen( 'tw-event-dialog-' ) );
			$fields = array();

			$link = $this->queryFirstElement( $xpath, ".//*[contains(concat(' ', normalize-space(@class), ' '), ' tw-name ')]//a[@href]", $node )
				?? $this->queryFirstElement( $xpath, ".//a[contains(@class, 'tw-more-info-btn')][@href]", $node );
			if ( $link ) {
				$fields['eventUrl'] = esc_url_raw( $this->resolveUrl( $link->getAttribute( 'href' ), $source_url ) );
			}

			$ticket = $this->queryFirstElement( $xpath, ".//a[contains(@class, 'tw-buy-tix-btn')][@href]", $node );
			if ( $ticket ) {
				$fields['ticketUrl'] = esc_url_raw( html_entity_decode( $ticket->getAttribute( 'href' ), ENT_QUOTES ) );
			}

			$price_text = $this->classText( $xpath, $node, 'tw-price' );
			if ( '' !== $price_text && preg_match( '/\$\s?[\d,]+(?:\.\d{2})?/', $price_text, $m ) ) {
				$fields['price'] = str_replace( ' ', '', $m[0] );
			} elseif ( '' !== $price_text && false !== stripos( $price_text, 'free' ) ) {
				$fields['price'] = 'Free';
			}

			$attractions = $this->classText( $xpath, $node, 'tw-attractions' );
			if ( '' !== $attractions ) {
				$fields['description'] = $attractions;
			}

			$img = $this->queryFirstElement( $xpath, ".//*[contains(@class, 'tw-event-image-cal-pop')]//img[@src]", $node );
			if ( $img && 0 !== strpos( $img->getAttribute( 'src' ), 'data:' ) ) {
				$fields['imageUrl'] = esc_url_raw( $this->resolveUrl( $img->getAttribute( 'src' ), $source_url ) );
			}

			if ( '' !== $id ) {
				$popups[ $id ] = $fields;
			}
		}

		return $popups;
	}

	/**
	 * Strip tags and decode HTML entities (titles arrive as "&amp;", "&#039;").
	 *
	 * @param string $html Text or HTML fragment.
	 */
	private function decodeText( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return $this->sanitizeText( str_replace( "\u{00A0}", ' ', $text ) );
	}

	/**
	 * Normalize one `.tw-section` block.
	 */
	private function normalizeEvent( \DOMXPath $xpath, \DOMElement $node, string $source_url ): array {
		$event = array(
			'title'       => '',
			'description' => '',
		);

		$name_node = $this->queryFirstElement( $xpath, ".//*[contains(@class, 'tw-name')]", $node );
		if ( $name_node ) {
			$event['title'] = $this->sanitizeText( $name_node->textContent );
			$link           = $this->queryFirstElement( $xpath, './/a[@href]', $name_node );
			if ( $link ) {
				$event['eventUrl'] = esc_url_raw( $this->resolveUrl( $link->getAttribute( 'href' ), $source_url ) );
			}
		}

		$date_text = $this->classText( $xpath, $node, 'tw-event-date' );
		$month     = $this->classText( $xpath, $node, 'tw-event-month' );
		if ( '' !== $month && preg_match( '/^\d{1,2}$/', $date_text ) ) {
			// Split layout: <span.tw-event-month>December</span><span.tw-event-date>6</span>.
			$date_text = $month . ' ' . $date_text;
		}
		$date = '' === $date_text ? '' : $this->parseDateText( $date_text );
		if ( '' !== $date ) {
			$event['startDate'] = $date;
		}

		$show_text = $this->classText( $xpath, $node, 'tw-event-time' );
		if ( '' !== $show_text ) {
			$show = $this->extractTimeFromText( $show_text );
			if ( null === $show && preg_match( '/\d{1,2}(?::\d{2})?\s*[ap]\.?m/i', $show_text, $m ) ) {
				$show = $this->parseTimeString( $m[0] );
			}
			if ( null !== $show && '' !== $show ) {
				$event['startTime'] = $show;
			}
		}

		$door_text = $this->classText( $xpath, $node, 'tw-event-door-time' );
		if ( '' !== $door_text && preg_match( '/\d{1,2}(?::\d{2})?\s*[ap]\.?m/i', $door_text, $m ) ) {
			$event['doorsTime'] = $this->parseTimeString( $m[0] );
			if ( empty( $event['startTime'] ) ) {
				$event['startTime'] = $event['doorsTime'];
			}
		}

		$price_text = $this->classText( $xpath, $node, 'tw-price' );
		if ( '' !== $price_text && preg_match( '/\$\s?[\d,]+(?:\.\d{2})?/', $price_text, $m ) ) {
			$event['price'] = str_replace( ' ', '', $m[0] );
		} elseif ( '' !== $price_text && false !== stripos( $price_text, 'free' ) ) {
			$event['price'] = 'Free';
		}

		// Some themes nest .tw-price inside .tw-age-restriction; drop the price.
		$age = trim( (string) preg_replace( '/\$\s?[\d,]+(?:\.\d{2})?/', '', $this->classText( $xpath, $node, 'tw-age-restriction' ) ) );
		if ( '' !== $age ) {
			$event['ageRestriction'] = $age;
		}

		$attractions = $this->classText( $xpath, $node, 'tw-attractions' );
		if ( '' !== $attractions ) {
			$event['description'] = $attractions;
		}

		$img = $this->queryFirstElement( $xpath, ".//*[contains(@class, 'tw-image')]//img", $node );
		if ( $img ) {
			$src = $img->getAttribute( 'src' );
			if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
				$src = $img->getAttribute( 'data-src' );
			}
			if ( '' !== $src && 0 !== strpos( $src, 'data:' ) ) {
				$event['imageUrl'] = esc_url_raw( $this->resolveUrl( $src, $source_url ) );
			}
		}

		$ticket = $this->queryFirstElement( $xpath, ".//a[contains(@class, 'tw-buy-tix-btn')][@href]", $node )
			?? $this->queryFirstElement( $xpath, ".//a[@href][contains(@href, 'ticketweb.') or contains(@href, 'ticketmaster.') or contains(@href, 'etix.') or contains(@href, 'axs.com')]", $node );
		if ( $ticket ) {
			$event['ticketUrl'] = esc_url_raw( html_entity_decode( $ticket->getAttribute( 'href' ), ENT_QUOTES ) );
		}

		return $event;
	}

	/**
	 * Text of the first descendant whose class list contains $class_name exactly.
	 */
	private function classText( \DOMXPath $xpath, \DOMElement $node, string $class_name ): string {
		$found = $this->queryFirstElement(
			$xpath,
			".//*[contains(concat(' ', normalize-space(@class), ' '), ' " . $class_name . " ')]",
			$node
		);
		return $found ? $this->sanitizeText( $found->textContent ) : '';
	}

	/**
	 * Parse the plugin's date formats into Y-m-d.
	 *
	 * Supported: "December 05, 2026", "Sat, Dec 5", "Wed Dec, 9 2026",
	 * "Wed 9 Dec 2026", "12.5", "12/5", "12.05.26".
	 * Year-less dates roll forward via inferDateFromMonthDay().
	 */
	public function parseDateText( string $text, ?\DateTimeImmutable $now = null ): string {
		$text  = trim( preg_replace( '/\s+/', ' ', $text ) );
		$month = self::MONTH_PATTERN;

		// Explicit year with month name: "December 05, 2026", "Sat, Dec 5 2026",
		// and the comma-after-month variant "Wed Dec, 9 2026" (Moe's Alley).
		if ( preg_match( '/' . $month . '\.?,?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})\b/i', $text, $m ) ) {
			return $this->formatMonthNameDate( $m[1], (int) $m[2], (int) $m[3] );
		}

		// Day before month: "Wed 9 Dec 2026", "9th December, 2026".
		if ( preg_match( '/\b(\d{1,2})(?:st|nd|rd|th)?\s+' . $month . '\.?,?\s+(\d{4})\b/i', $text, $m ) ) {
			return $this->formatMonthNameDate( $m[2], (int) $m[1], (int) $m[3] );
		}

		// Numeric with year: "12.05.2026", "12/5/26".
		if ( preg_match( '/^(?:[A-Za-z]+,?\s*)?(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{2,4})$/', $text, $m ) ) {
			$year = strlen( $m[3] ) === 2 ? 2000 + (int) $m[3] : (int) $m[3];
			return checkdate( (int) $m[1], (int) $m[2], $year ) ? sprintf( '%04d-%02d-%02d', $year, (int) $m[1], (int) $m[2] ) : '';
		}

		// Numeric month.day without year: "12.5", "12/5".
		if ( preg_match( '/^(?:[A-Za-z]+,?\s*)?(\d{1,2})[.\/](\d{1,2})$/', $text, $m ) ) {
			$month = (int) $m[1];
			$day   = (int) $m[2];
			if ( $month < 1 || $month > 12 || $day < 1 || $day > 31 ) {
				return '';
			}
			$month_name = array( 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' )[ $month - 1 ];
			return $this->inferDateFromMonthDay( $month_name, (string) $day, $now );
		}

		// Month name without year: "Sat, Dec 5", "Dec 5", "Wed Dec, 9".
		if ( preg_match( '/' . $month . '\.?,?\s+(\d{1,2})(?:st|nd|rd|th)?\b/i', $text, $m ) ) {
			return $this->inferDateFromMonthDay( $m[1], $m[2], $now );
		}

		return '';
	}

	/**
	 * Format a month-name date as Y-m-d, or '' when it is not a real date.
	 *
	 * @param string $month_name Month name or abbreviation.
	 * @param int    $day        Day of month.
	 * @param int    $year       Four-digit year.
	 */
	private function formatMonthNameDate( string $month_name, int $day, int $year ): string {
		$month = (int) gmdate( 'n', (int) strtotime( substr( $month_name, 0, 3 ) . ' 1 2000' ) );
		return checkdate( $month, $day, $year ) ? sprintf( '%04d-%02d-%02d', $year, $month, $day ) : '';
	}
}
