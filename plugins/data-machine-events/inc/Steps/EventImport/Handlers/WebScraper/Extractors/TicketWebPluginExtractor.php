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
	 * Supported: "December 05, 2026", "Sat, Dec 5", "12.5", "12/5", "12.05.26".
	 * Year-less dates roll forward via inferDateFromMonthDay().
	 */
	public function parseDateText( string $text, ?\DateTimeImmutable $now = null ): string {
		$text = trim( preg_replace( '/\s+/', ' ', $text ) );

		// Explicit year with month name: "December 05, 2026", "Sat, Dec 5 2026".
		if ( preg_match( '/([A-Za-z]{3,9})\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})/', $text, $m ) ) {
			$ts = strtotime( "{$m[1]} {$m[2]} {$m[3]}" );
			return false === $ts ? '' : gmdate( 'Y-m-d', $ts );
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

		// Month name without year: "Sat, Dec 5", "Dec 5".
		if ( preg_match( '/([A-Za-z]{3,9})\.?\s+(\d{1,2})(?:st|nd|rd|th)?\b/', $text, $m ) ) {
			if ( false === strtotime( "{$m[1]} 1 2000" ) ) {
				return '';
			}
			return $this->inferDateFromMonthDay( $m[1], $m[2], $now );
		}

		return '';
	}
}
