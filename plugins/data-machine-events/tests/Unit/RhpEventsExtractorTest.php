<?php
/**
 * RHP listing regression coverage.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\RhpEventsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\StructuredDataProcessor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\UniversalWebScraper;

class RhpEventsExtractorTest extends \WP_UnitTestCase {

	private const SOURCE_URL = 'https://moonbeam.example.test/events/?view=list';

	private function fixture(): string {
		return str_replace( '{{event_date}}', ( new \DateTimeImmutable( 'tomorrow' ) )->format( 'D, M j' ), file_get_contents( dirname( __DIR__ ) . '/Fixtures/rhp-mixed-venues.html' ) );
	}

	private function row( string $title, string $date ): string {
		return '<div class="rhpSingleEvent"><h2 class="rhp-event__title--list">' . $title . '</h2><span class="singleEventDate">' . $date . '</span></div>';
	}

	/** @dataProvider yearlessDates */
	public function test_resolves_yearless_dates( string $now, string $text, ?string $expected ): void {
		$extractor = new RhpEventsExtractor( new \DateTimeImmutable( $now ) );
		$events    = $extractor->extract( $this->row( 'Paper Comet', $text ), self::SOURCE_URL );

		$this->assertCount( 1, $events );
		$this->assertSame( $expected, $events[0]['startDate'] ?? null );
	}

	public static function yearlessDates(): array {
		return array(
			'yesterday'               => array( '2026-05-30 13:00', 'Fri, May 29', '2026-05-29' ),
			'today, full weekday'     => array( '2026-05-30 13:00', 'Saturday, May 30', '2026-05-30' ),
			'last December'           => array( '2027-01-20 13:00', 'Thu, Dec 31', '2026-12-31' ),
			'no weekday match'        => array( '2026-05-30 13:00', 'Mon, May 29', '2026-05-29' ),
			'unrecognized weekday'    => array( '2026-05-30 13:00', 'Zed, May 29', '2026-05-29' ),
			'weekday absent'          => array( '2027-01-02 13:00', 'Dec 31', '2026-12-31' ),
			'leap day next year'      => array( '2027-12-30 13:00', 'Tue, Feb 29', '2028-02-29' ),
			'leap day after cutoff'   => array( '2028-03-20 13:00', 'Tue, Feb 29', '2028-02-29' ),
			'no leap year candidate'  => array( '2026-03-02 13:00', 'Sun, Feb 29', null ),
		);
	}

	public function test_december_page_can_list_january_rows_without_a_new_heading(): void {
		$html = '<main><h2 class="rhp-events-list-separator-month">December 2026</h2>'
			. $this->row( 'Paper Comet', 'Thu, Dec 31' )
			. $this->row( 'Satin Compass', 'Fri, Jan 1' ) . '</main>';

		// The January row's weekday points to 2027 even without a January separator.
		$extractor = new RhpEventsExtractor( new \DateTimeImmutable( '2026-12-30 13:00' ) );
		$this->assertSame( array( '2026-12-31', '2027-01-01' ), array_column( $extractor->extract( $html, self::SOURCE_URL ), 'startDate' ) );
	}

	public function test_processor_filters_yesterdays_show_and_keeps_todays_show(): void {
		$now       = new \DateTimeImmutable( 'now' );
		$yesterday = $now->modify( '-1 day' );
		$html      = '<main>' . $this->row( 'Paper Comet', $yesterday->format( 'D, M j' ) ) . $this->row( 'Satin Compass', $now->format( 'D, M j' ) ) . '</main>';
		$extractor = new RhpEventsExtractor( $now );
		$events    = $extractor->extract( $html, self::SOURCE_URL );
		$result    = ( new StructuredDataProcessor( new UniversalWebScraper() ) )->process(
			$events,
			$extractor->getMethod(),
			self::SOURCE_URL,
			array( 'venue_name' => 'The Moonbeam Room' ),
			$this->createMock( ExecutionContext::class )
		);

		$this->assertSame( array( $yesterday->format( 'Y-m-d' ), $now->format( 'Y-m-d' ) ), array_column( $events, 'startDate' ) );
		$this->assertSame( array( 'Satin Compass' ), array_column( $result['items'], 'title' ) );
	}

	public function test_extracts_venue_links_and_falls_back_to_tagline(): void {
		$events = ( new RhpEventsExtractor() )->extract( $this->fixture(), self::SOURCE_URL );

		$this->assertCount( 4, $events );
		$this->assertSame( array( 'The Moonbeam Room', 'Cloud Lantern Hall', 'Moonbeam Room' ), array_column( $events, 'venue' ) );
		$this->assertSame( array( 'moonbeam-room-2', 'cloud-lantern-hall' ), array_column( $events, 'venueSlug' ) );
	}

	public function test_sister_venue_does_not_inherit_the_page_venue_address(): void {
		$html   = str_replace( '<body>', '<head><title>The Moonbeam Room</title></head><body><footer>42 Stardust Ave, Silver Cove, VA 23000</footer>', $this->fixture() );
		$events = ( new RhpEventsExtractor() )->extract( $html, self::SOURCE_URL );

		$this->assertSame( '42 Stardust Ave', $events[0]['venueAddress'] );
		$this->assertArrayNotHasKey( 'venueAddress', $events[1] );
	}

	public function test_filters_by_one_or_more_venue_link_slugs(): void {
		$extractor = new RhpEventsExtractor();
		$html      = $this->fixture();

		$this->assertSame( array( 'Cloud Lantern Show' ), array_column( $extractor->extract( $html, self::SOURCE_URL . '&rhp_venue=cloud-lantern-hall' ), 'title' ) );
		$this->assertSame( array( 'Moonbeam Show', 'Cloud Lantern Show' ), array_column( $extractor->extract( $html, self::SOURCE_URL . '&rhp_venue=moonbeam-room-2%2C%20cloud-lantern-hall' ), 'title' ) );
		$this->assertSame( array(), $extractor->extract( $html, self::SOURCE_URL . '&rhp_venue=not-listed' ) );
	}

	public function test_pinned_flow_skips_mismatch_but_keeps_exact_variant_and_blank_venues(): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => 'The Moonbeam Room',
			)
		);
		$events  = ( new RhpEventsExtractor() )->extract( $this->fixture(), self::SOURCE_URL );
		$context = $this->createMock( ExecutionContext::class );
		$context->expects( $this->once() )->method( 'log' )->with(
			'warning',
			'Universal Web Scraper: Skipping event at a different venue than configured',
			array(
				'title'            => 'Cloud Lantern Show',
				'source_venue'     => 'Cloud Lantern Hall',
				'configured_venue' => 'The Moonbeam Room',
			)
		);

		$result = ( new StructuredDataProcessor( new UniversalWebScraper() ) )->process( $events, 'rhp_events', self::SOURCE_URL, array( 'venue' => $term_id ), $context );

		$this->assertSame( array( 'Moonbeam Show', 'Legacy Show', 'Unlabeled Show' ), array_column( $result['items'], 'title' ) );
		foreach ( $result['items'] as $item ) {
			$this->assertSame( $term_id, $item['metadata']['_engine_data']['venue_term_id'] );
		}
	}

	public function test_all_mismatches_return_an_empty_result_instead_of_allowing_fallback(): void {
		$events = ( new RhpEventsExtractor() )->extract( $this->fixture(), self::SOURCE_URL . '&rhp_venue=cloud-lantern-hall' );
		$result = ( new StructuredDataProcessor( new UniversalWebScraper() ) )->process(
			$events,
			'rhp_events',
			self::SOURCE_URL,
			array( 'venue_name' => 'The Moonbeam Room' ),
			$this->createMock( ExecutionContext::class )
		);

		$this->assertSame( array( 'items' => array() ), $result );
	}

	public function test_filter_is_not_sent_to_origin_and_survives_pagination(): void {
		$requests = array();
		$fixture  = $this->fixture();
		$mock     = static function ( $preempt, $args, $url ) use ( &$requests, $fixture ) {
			$requests[] = $url;
			// Page 1 has no matching row, but advertises a next link without the filter.
			$body = self::SOURCE_URL === $url
				? str_replace( array( 'cloud-lantern-hall', '</body>' ), array( 'starling-room', '<a rel="next" href="/events/?page=2">Next</a></body>' ), $fixture )
				: $fixture;
			return array(
				'headers'  => array( 'content-type' => 'text/html' ),
				'body'     => $body,
				'response' => array( 'code' => 200 ),
			);
		};
		add_filter( 'pre_http_request', $mock, 10, 3 );
		try {
			$result = ( new UniversalWebScraper() )->get_fetch_data( 'direct', array( 'source_url' => self::SOURCE_URL . '&rhp_venue=cloud-lantern-hall' ) );
		} finally {
			remove_filter( 'pre_http_request', $mock, 10 );
		}

		$this->assertSame( array( self::SOURCE_URL, 'https://moonbeam.example.test/events/?page=2' ), $requests );
		$this->assertCount( 1, $result );
		$this->assertSame( 'Cloud Lantern Show', $result[0]->addTo( array() )[0]['metadata']['original_title'] );
	}
}
