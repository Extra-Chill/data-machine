<?php
/**
 * Mixed-venue RHP listing regression coverage.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\RhpEventsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\StructuredDataProcessor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\UniversalWebScraper;

class RhpEventsExtractorTest extends \WP_UnitTestCase {

	private const SOURCE_URL = 'https://thebroadberry.com/events/?view=list';

	private function fixture(): string {
		return file_get_contents( dirname( __DIR__ ) . '/Fixtures/rhp-mixed-venues.html' );
	}

	public function test_extracts_venue_links_and_falls_back_to_tagline(): void {
		$events = ( new RhpEventsExtractor() )->extract( $this->fixture(), self::SOURCE_URL );

		$this->assertCount( 4, $events );
		$this->assertSame( array( 'The Broadberry', 'Richmond Music Hall', 'Broadberry' ), array_column( $events, 'venue' ) );
		$this->assertSame( array( 'the-broadberry-2', 'richmond-music-hall' ), array_column( $events, 'venueSlug' ) );
	}

	public function test_sister_venue_does_not_inherit_the_page_venue_address(): void {
		$html = str_replace( '<body>', '<head><title>The Broadberry</title></head><body><footer>2729 W Broad St, Richmond, VA 23220</footer>', $this->fixture() );
		$events = ( new RhpEventsExtractor() )->extract( $html, self::SOURCE_URL );

		$this->assertSame( '2729 W Broad St', $events[0]['venueAddress'] );
		$this->assertArrayNotHasKey( 'venueAddress', $events[1] );
	}

	public function test_filters_by_one_or_more_venue_link_slugs(): void {
		$extractor = new RhpEventsExtractor();
		$html      = $this->fixture();

		$this->assertSame( array( 'Richmond Show' ), array_column( $extractor->extract( $html, self::SOURCE_URL . '&rhp_venue=richmond-music-hall' ), 'title' ) );
		$this->assertSame( array( 'Broadberry Show', 'Richmond Show' ), array_column( $extractor->extract( $html, self::SOURCE_URL . '&rhp_venue=the-broadberry-2%2C%20richmond-music-hall' ), 'title' ) );
		$this->assertSame( array(), $extractor->extract( $html, self::SOURCE_URL . '&rhp_venue=not-listed' ) );
	}

	public function test_pinned_flow_skips_mismatch_but_keeps_exact_variant_and_blank_venues(): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => 'The Broadberry',
			)
		);
		$events  = ( new RhpEventsExtractor() )->extract( $this->fixture(), self::SOURCE_URL );
		$context = $this->createMock( ExecutionContext::class );
		$context->expects( $this->once() )->method( 'log' )->with(
			'warning',
			'Universal Web Scraper: Skipping event at a different venue than configured',
			array(
				'title'            => 'Richmond Show',
				'source_venue'     => 'Richmond Music Hall',
				'configured_venue' => 'The Broadberry',
			)
		);

		$result = ( new StructuredDataProcessor( new UniversalWebScraper() ) )->process( $events, 'rhp_events', self::SOURCE_URL, array( 'venue' => $term_id ), $context );

		$this->assertSame( array( 'Broadberry Show', 'Legacy Show', 'Unlabeled Show' ), array_column( $result['items'], 'title' ) );
		foreach ( $result['items'] as $item ) {
			$this->assertSame( $term_id, $item['metadata']['_engine_data']['venue_term_id'] );
		}
	}

	public function test_all_mismatches_return_an_empty_result_instead_of_allowing_fallback(): void {
		$events = ( new RhpEventsExtractor() )->extract( $this->fixture(), self::SOURCE_URL . '&rhp_venue=richmond-music-hall' );
		$result = ( new StructuredDataProcessor( new UniversalWebScraper() ) )->process(
			$events,
			'rhp_events',
			self::SOURCE_URL,
			array( 'venue_name' => 'The Broadberry' ),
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
				? str_replace( array( 'richmond-music-hall', '</body>' ), array( 'the-national', '<a rel="next" href="/events/?page=2">Next</a></body>' ), $fixture )
				: $fixture;
			return array(
				'headers'  => array( 'content-type' => 'text/html' ),
				'body'     => $body,
				'response' => array( 'code' => 200 ),
			);
		};
		add_filter( 'pre_http_request', $mock, 10, 3 );
		try {
			$result = ( new UniversalWebScraper() )->get_fetch_data( 'direct', array( 'source_url' => self::SOURCE_URL . '&rhp_venue=richmond-music-hall' ) );
		} finally {
			remove_filter( 'pre_http_request', $mock, 10 );
		}

		$this->assertSame( array( self::SOURCE_URL, 'https://thebroadberry.com/events/?page=2' ), $requests );
		$this->assertCount( 1, $result );
		$this->assertSame( 'Richmond Show', $result[0]->addTo( array() )[0]['metadata']['original_title'] );
	}
}
