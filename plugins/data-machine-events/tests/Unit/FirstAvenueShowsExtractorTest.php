<?php
/**
 * First Avenue show-card grid extractor tests.
 *
 * Fixtures captured from first-avenue.com (data-machine#4348):
 *   shows.html                                 /shows/ month grid (December 2026, 71 shows)
 *   venue-fine-line.html                       /venue/fine-line/ upcoming list (no day anchors)
 *   event-2026-12-angine-de-poitrine-tue.html  one /event/<slug>/ detail page
 *   wp-v2-types.json                           /wp-json/wp/v2/types
 *   wp-v2-event.json                           /wp-json/wp/v2/event?per_page=5&_embed
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\FirstAvenueShowsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\WordPressGenericExtractor;
use WP_UnitTestCase;

// Fixtures are local files, never remote requests.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
class FirstAvenueShowsExtractorTest extends WP_UnitTestCase {

	private function fixture( string $name ): string {
		return file_get_contents( __DIR__ . '/../Fixtures/first-avenue/' . $name );
	}

	/** Index events by "date title venue" for readable assertions. */
	private function byKey( array $events ): array {
		$indexed = array();
		foreach ( $events as $event ) {
			$indexed[ $event['startDate'] . ' ' . $event['title'] . ' @ ' . $event['venue'] ] = $event;
		}
		return $indexed;
	}

	public function test_shows_month_grid_yields_every_card(): void {
		$extractor = new FirstAvenueShowsExtractor();
		$html      = $this->fixture( 'shows.html' );

		$this->assertTrue( $extractor->canExtract( $html ) );
		$this->assertSame( 'first_avenue_shows', $extractor->getMethod() );

		$events = $extractor->extract( $html, 'https://first-avenue.com/shows/' );

		// Page header: "Viewing 71 shows in December 2026".
		$this->assertCount( 71, $events );
		$this->assertSame( '2026-12-01', $events[0]['startDate'] );
		$this->assertSame( '2026-12-31', $events[70]['startDate'] );

		foreach ( $events as $event ) {
			$this->assertNotSame( '', $event['title'] );
			$this->assertMatchesRegularExpression( '/^2026-12-\d{2}$/', $event['startDate'] );
			$this->assertNotSame( '', $event['venue'] );
			$this->assertNotSame( '', $event['ticketUrl'] );
			$this->assertStringStartsWith( 'https://first-avenue.com/event/2026-12-', $event['source_url'] );
		}

		// Last card must not pick up the trailing month-pagination chrome.
		$this->assertStringNotContainsString( 'December 2026', $events[70]['description'] );

		$venues = array_unique( array_column( $events, 'venue' ) );
		foreach ( array( 'First Avenue', '7th St Entry', 'Fine Line', 'Turf Club', 'The Fitzgerald Theater' ) as $room ) {
			$this->assertContains( $room, $venues );
		}

		$events = $this->byKey( $events );

		$amtrac = $events['2026-12-10 Amtrac @ Fine Line'];
		$this->assertSame( 'https://www.axs.com/events/1566076/amtrac-tickets?skin=fineline', $amtrac['ticketUrl'] );
		$this->assertSame( 'https://first-avenue.com/event/2026-12-amtrac/', $amtrac['source_url'] );
		$this->assertSame( 'with Leo Himself', $amtrac['description'] );
		$this->assertStringContainsString( 'Amtrac-121026-1080v1.jpg', $amtrac['imageUrl'] );

		// No Buy Tickets button: ticket URL falls back to the detail page.
		$angine = $events['2026-12-01 Angine de Poitrine @ First Avenue'];
		$this->assertSame( 'https://first-avenue.com/event/2026-12-angine-de-poitrine-tue/', $angine['ticketUrl'] );
		$this->assertSame( 'SECOND SHOW ADDED. with zouz', $angine['description'] );

		// Non-breaking space in the card title is normalized.
		$this->assertArrayHasKey( '2026-12-01 Angine de Poitrine ⏤ Official Merch Pop Up @ The Depot Tavern', $events );

		// Cards after the first of a day inherit the preceding day anchor.
		$this->assertArrayHasKey( '2026-12-02 sahn @ 7th St Entry', $events );
		$this->assertArrayHasKey( '2026-12-31 FINAL DROP ⏤ House & Techno NYE Party @ Fine Line', $events );
	}

	public function test_venue_page_resolves_year_from_event_slug(): void {
		$extractor = new FirstAvenueShowsExtractor();
		$html      = $this->fixture( 'venue-fine-line.html' );

		$this->assertTrue( $extractor->canExtract( $html ) );

		$events = $extractor->extract( $html, 'https://first-avenue.com/venue/fine-line/' );

		$this->assertCount( 6, $events );
		$this->assertSame( array( 'Fine Line' ), array_values( array_unique( array_column( $events, 'venue' ) ) ) );
		$this->assertSame(
			array( '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-18', '2026-12-19', '2026-12-31' ),
			array_column( $events, 'startDate' )
		);
		$this->assertSame( 'Amtrac', $events[0]['title'] );
		$this->assertSame( 'https://www.axs.com/events/1566076/amtrac-tickets?skin=fineline', $events[0]['ticketUrl'] );
	}

	public function test_day_anchor_sets_year_across_new_year(): void {
		$card = static function ( string $month, int $day, string $slug, string $title ): string {
			return '<div class="show_list_item" id="post-1">'
				. '<div class="date d-flex"><div class="month">' . $month . '</div><div class="day">' . $day . '</div></div>'
				. '<div class="venue_label"><div class="venue_name">Turf Club</div></div>'
				. '<h4 class="lg"><a href="https://first-avenue.com/event/' . $slug . '/">' . $title . '</a></h4>'
				. '</div>';
		};

		$html = '<section>'
			. '<div id="day-2026-12-31"></div>' . $card( 'Dec', 31, '2026-12-nye', 'NYE' )
			. '<div id="day-2027-1-2"></div>' . $card( 'Jan', 2, 'jan-show', 'January Show' )
			. '</section>';

		$events = ( new FirstAvenueShowsExtractor() )->extract( $html, 'https://first-avenue.com/shows/' );

		$this->assertSame( array( '2026-12-31', '2027-01-02' ), array_column( $events, 'startDate' ) );
		$this->assertSame( 'https://first-avenue.com/event/jan-show/', $events[1]['ticketUrl'] );
	}

	public function test_detail_page_and_generic_html_are_not_claimed(): void {
		$extractor = new FirstAvenueShowsExtractor();

		$this->assertFalse( $extractor->canExtract( $this->fixture( 'event-2026-12-angine-de-poitrine-tue.html' ) ) );
		$this->assertFalse( $extractor->canExtract( '<html><body><div class="show">Gig</div></body></html>' ) );
	}

	/**
	 * Why a card extractor is needed: the `event` CPT REST payload has no
	 * date or venue fields (empty acf, meta = _acf_changed/footnotes), so the
	 * generic WP REST tier maps none of it, and /shows/ has no <article> cards.
	 */
	public function test_wp_rest_event_cpt_carries_no_event_dates(): void {
		$types      = $this->fixture( 'wp-v2-types.json' );
		$collection = $this->fixture( 'wp-v2-event.json' );

		$items = json_decode( $collection, true );
		$this->assertCount( 5, $items );
		foreach ( $items as $item ) {
			$this->assertSame( array(), $item['acf'] );
			$this->assertSame( array( '_acf_changed', 'footnotes' ), array_keys( $item['meta'] ) );
		}

		$generic = new class( $types, $collection ) extends WordPressGenericExtractor {
			private string $types;
			private string $collection;

			public function __construct( string $types, string $collection ) {
				$this->types      = $types;
				$this->collection = $collection;
			}

			protected function fetchUrl( string $url, array $args = array(), string $context = '' ): ?string {
				if ( false !== strpos( $url, '/wp-json/wp/v2/types' ) ) {
					return $this->types;
				}
				if ( false !== strpos( $url, '/wp-json/wp/v2/event?' ) ) {
					return $this->collection;
				}
				return null;
			}
		};

		$html = $this->fixture( 'shows.html' );
		$this->assertTrue( $generic->canExtract( $html ) );
		$this->assertSame( array(), $generic->extract( $html, 'https://first-avenue.com/shows/' ) );
	}
}
