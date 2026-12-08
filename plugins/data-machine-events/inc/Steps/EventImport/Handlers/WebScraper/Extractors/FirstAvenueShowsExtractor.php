<?php
/**
 * First Avenue show-card grid extractor.
 *
 * first-avenue.com (First Avenue, 7th St Entry, Fine Line, Turf Club, Palace
 * Theatre, The Fitzgerald and other First Avenue Productions rooms) is a
 * WordPress install with an `event` CPT, but its REST payload carries no
 * event date or venue: `acf` is empty, `meta` only holds `_acf_changed` /
 * `footnotes`, and the WP `date` is the publish date. WordPressGenericExtractor
 * therefore maps 0 events from it, and the page JSON-LD is a Yoast
 * CollectionPage, not Events.
 *
 * The listing HTML does carry everything. `/shows/` renders a month grid and
 * venue pages (`/venue/fine-line/`) render an upcoming list, both made of the
 * same theme card:
 *
 *   <div id="day-2026-12-10"></div>            (only on /shows/, once per day)
 *   <div class="show_list_item" id="post-N">
 *     <div class="date ..."><div class="month">Dec</div><div class="day">10</div>
 *     <div class="venue_label ... venue-fine-line"><div class="venue_name">Fine Line</div>
 *     <h4><a href="https://first-avenue.com/event/2026-12-amtrac/">Amtrac</a></h4>
 *     <h5><em>with</em> Leo Himself</h5>
 *     <a href="https://www.axs.com/events/..."><span>Buy Tickets</span></a>
 *   </div>
 *
 * The card shows month + day only. The year comes from the nearest preceding
 * `day-YYYY-MM-D` anchor, else the card's `<div class="year">`, else the
 * `/event/YYYY-MM-slug/` detail URL, else month/day inference.
 *
 * Regression coverage for data-machine#4348.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors
 * @since   0.111.2
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FirstAvenueShowsExtractor extends BaseExtractor {

	private const CARD_MARKER = 'class="show_list_item"';

	/**
	 * Detect the First Avenue show-card markup.
	 *
	 * @param string $html Page HTML.
	 * @return bool True when show cards with venue labels are present.
	 */
	public function canExtract( string $html ): bool {
		return false !== strpos( $html, self::CARD_MARKER )
			&& false !== strpos( $html, 'class="venue_name"' )
			&& 1 === preg_match( '#<div class="month">#', $html );
	}

	/**
	 * Extract events from every show card on the page.
	 *
	 * @param string $html       Page HTML.
	 * @param string $source_url Listing URL.
	 * @return array Normalized events.
	 */
	public function extract( string $html, string $source_url ): array {
		if ( ! preg_match_all( '#<div class="show_list_item"[^>]*>#', $html, $cards, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}

		$day_anchors = array();
		if ( preg_match_all( '#id="day-(\d{4})-(\d{1,2})-(\d{1,2})"#', $html, $anchors, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $anchors as $anchor ) {
				$day_anchors[] = array(
					'offset' => $anchor[0][1],
					'year'   => (int) $anchor[1][0],
					'month'  => (int) $anchor[2][0],
					'day'    => (int) $anchor[3][0],
				);
			}
		}

		$events = array();
		$count  = count( $cards[0] );
		for ( $i = 0; $i < $count; $i++ ) {
			$start = $cards[0][ $i ][1];
			if ( $i + 1 < $count ) {
				$end = $cards[0][ $i + 1 ][1];
			} else {
				$end = $this->lastCardEnd( $html, $start );
			}

			$card   = substr( $html, $start, $end - $start );
			$anchor = $this->precedingAnchor( $day_anchors, $start );
			$event  = $this->parseCard( $card, $anchor, $source_url );
			if ( null !== $event ) {
				$events[] = $event;
			}
		}

		return $events;
	}

	/**
	 * Get the extraction method identifier.
	 *
	 * @return string Method identifier.
	 */
	public function getMethod(): string {
		return 'first_avenue_shows';
	}

	/**
	 * End offset of the final card: the trailing month pagination block or
	 * the closing section, whichever comes first.
	 *
	 * @param string $html  Page HTML.
	 * @param int    $start Card start offset.
	 * @return int End offset.
	 */
	private function lastCardEnd( string $html, int $start ): int {
		$end = strlen( $html );
		foreach ( array( 'class="month_pagination"', '</section>' ) as $marker ) {
			$pos = strpos( $html, $marker, $start );
			if ( false !== $pos && $pos < $end ) {
				$end = $pos;
			}
		}
		return $end;
	}

	/**
	 * Find the last day anchor before a card offset.
	 *
	 * @param array $anchors Day anchors in document order.
	 * @param int   $offset  Card start offset.
	 * @return array|null Anchor, or null when none precedes the card.
	 */
	private function precedingAnchor( array $anchors, int $offset ): ?array {
		$found = null;
		foreach ( $anchors as $anchor ) {
			if ( $anchor['offset'] > $offset ) {
				break;
			}
			$found = $anchor;
		}
		return $found;
	}

	/**
	 * Parse one show card.
	 *
	 * @param string     $card       Card HTML.
	 * @param array|null $anchor     Preceding day anchor.
	 * @param string     $source_url Listing URL.
	 * @return array|null Event, or null when title or date is missing.
	 */
	private function parseCard( string $card, ?array $anchor, string $source_url ): ?array {
		if ( ! preg_match( '#<h4[^>]*>\s*<a[^>]+href="([^"]+)"[^>]*>(.*?)</a>#is', $card, $title_match ) ) {
			return null;
		}

		$detail_url = $this->resolveUrl( html_entity_decode( $title_match[1], ENT_QUOTES, 'UTF-8' ), $source_url );
		$title      = $this->cleanText( $title_match[2] );
		if ( '' === $title ) {
			return null;
		}

		$start_date = $this->resolveDate( $card, $anchor, $detail_url );
		if ( '' === $start_date ) {
			return null;
		}

		$venue = '';
		if ( preg_match( '#<div class="venue_name">(.*?)</div>#is', $card, $venue_match ) ) {
			$venue = $this->cleanText( $venue_match[1] );
		}

		$ticket_url = $detail_url;
		if ( preg_match( '#<a[^>]+href="([^"]+)"[^>]*>\s*<span>\s*Buy Tickets\s*</span>#i', $card, $ticket_match ) ) {
			$ticket_url = $this->resolveUrl( html_entity_decode( $ticket_match[1], ENT_QUOTES, 'UTF-8' ), $source_url );
		}

		$image_url = '';
		// The live markup omits url()'s closing paren, so stop at quote, paren or whitespace.
		if ( preg_match( '#class="photo"[^>]*background-image:\s*url\(\s*[\'"]?([^)\'"\s>]+)#i', $card, $image_match ) ) {
			$image_url = html_entity_decode( trim( $image_match[1], " \t\"'" ), ENT_QUOTES, 'UTF-8' );
		}

		// Tagline (e.g. "SECOND SHOW ADDED") and supporting acts ("with zouz").
		// Only the show_name block after the title, never trailing page chrome.
		$name_block = substr( $card, strpos( $card, $title_match[0] ) + strlen( $title_match[0] ) );
		$btn_pos    = strpos( $name_block, 'class="btn-row' );
		if ( false !== $btn_pos ) {
			$name_block = substr( $name_block, 0, $btn_pos );
		}
		$notes = array();
		if ( preg_match( '#<h6[^>]*>(.*?)</h6>#is', $name_block, $tagline_match ) ) {
			$notes[] = $this->cleanText( $tagline_match[1] );
		}
		if ( preg_match( '#<h5[^>]*>(.*?)</h5>#is', $name_block, $support_match ) ) {
			$notes[] = $this->cleanText( $support_match[1] );
		}
		$notes = array_values( array_filter( $notes ) );

		return array(
			'title'         => $this->sanitizeText( $title ),
			'description'   => $this->sanitizeText( implode( '. ', $notes ) ),
			'startDate'     => $start_date,
			'endDate'       => '',
			'startTime'     => '',
			'endTime'       => '',
			'venue'         => $this->sanitizeText( $venue ),
			'venueAddress'  => '',
			'venueCity'     => '',
			'venueState'    => '',
			'venueZip'      => '',
			'venueCountry'  => '',
			'venueTimezone' => '',
			'price'         => '',
			'ticketUrl'     => esc_url_raw( $ticket_url ),
			'imageUrl'      => esc_url_raw( $image_url ),
			'eventType'     => 'Event',
			'source_url'    => esc_url_raw( $detail_url ),
		);
	}

	/**
	 * Resolve the card date to Y-m-d.
	 *
	 * @param string     $card       Card HTML.
	 * @param array|null $anchor     Preceding day anchor.
	 * @param string     $detail_url Event detail URL.
	 * @return string Date, or '' when unresolvable.
	 */
	private function resolveDate( string $card, ?array $anchor, string $detail_url ): string {
		if ( ! preg_match( '#<div class="month">\s*([A-Za-z]{3,9})\s*</div>\s*<div class="day">\s*(\d{1,2})\s*</div>#i', $card, $date_match ) ) {
			return '';
		}

		$month_name = $date_match[1];
		$day        = (int) $date_match[2];
		$timestamp  = strtotime( $month_name . ' 1 2000' );
		if ( false === $timestamp ) {
			return '';
		}
		$month = (int) gmdate( 'n', $timestamp );

		$year = 0;
		if ( null !== $anchor && $anchor['month'] === $month && $anchor['day'] === $day ) {
			$year = $anchor['year'];
		} elseif ( preg_match( '#<div class="year">\s*(\d{4})\s*</div>#', $card, $year_match ) ) {
			$year = (int) $year_match[1];
		} elseif ( preg_match( '#/event/(\d{4})-(\d{2})-#', $detail_url, $slug_match ) && (int) $slug_match[2] === $month ) {
			$year = (int) $slug_match[1];
		}

		if ( $year > 0 ) {
			return checkdate( $month, $day, $year ) ? sprintf( '%04d-%02d-%02d', $year, $month, $day ) : '';
		}

		return $this->inferDateFromMonthDay( $month_name, (string) $day );
	}

	/**
	 * Strip tags, decode entities and collapse whitespace (incl. &nbsp;).
	 *
	 * @param string $html HTML fragment.
	 * @return string Plain text.
	 */
	private function cleanText( string $html ): string {
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );
		return trim( (string) $text );
	}
}
