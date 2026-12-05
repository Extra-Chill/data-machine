<?php
/**
 * TicketWeb WordPress plugin ("tw-plugin") extractor tests.
 *
 * Fixtures are trimmed live captures (2026-12-05) from San Francisco rooms the
 * venue qualifier previously rejected as unsupported_source.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\TicketWebPluginExtractor;
use WP_UnitTestCase;

// Fixtures are local files, never remote requests.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
class TicketWebPluginExtractorTest extends WP_UnitTestCase {

	private TicketWebPluginExtractor $extractor;

	public function setUp(): void {
		parent::setUp();
		$this->extractor = new TicketWebPluginExtractor();
	}

	private function fixture( string $name ): string {
		return file_get_contents( __DIR__ . '/../Fixtures/ticketweb-plugin/' . $name );
	}

	public function test_method(): void {
		$this->assertSame( 'ticketweb_plugin', $this->extractor->getMethod() );
	}

	public function test_does_not_claim_unrelated_html(): void {
		$this->assertFalse( $this->extractor->canExtract( '<html><body><div class="event">Show</div></body></html>' ) );
		$this->assertFalse( $this->extractor->canExtract( '<div class="tw-section">no name block</div>' ) );
	}

	public function test_independent_list_layout(): void {
		$html = $this->fixture( 'independent-list.html' );
		$this->assertTrue( $this->extractor->canExtract( $html ) );

		$events = $this->extractor->extract( $html, 'https://www.theindependentsf.com/' );
		$this->assertCount( 3, $events );
		$this->assertSame( array( 'Dragon Smoke', 'Fireworks', 'Wishy' ), array_column( $events, 'title' ) );
		$this->assertSame( '12-05', substr( $events[0]['startDate'], 5 ) );
		$this->assertSame( '21:00', $events[0]['startTime'] );
		$this->assertSame( 'with The Heeters, DJ Harry Duncan', $events[0]['description'] );
		$this->assertSame( 'https://www.theindependentsf.com/tm-event/dragon-smoke-2/', $events[0]['eventUrl'] );
		$this->assertStringStartsWith( 'https://www.ticketweb.com/event/dragon-smoke-the-independent-tickets/14242194', $events[0]['ticketUrl'] );
	}

	public function test_brick_and_mortar_doors_price_and_age(): void {
		$events = $this->extractor->extract( $this->fixture( 'brick-and-mortar-list.html' ), 'https://www.brickandmortarmusic.com/' );
		$this->assertCount( 3, $events );
		$this->assertSame( 'Tommy Fleece + Reserv', $events[0]['title'] );
		$this->assertSame( '21:00', $events[0]['startTime'] );
		$this->assertSame( '20:00', $events[0]['doorsTime'] );
		$this->assertSame( '$30.14', $events[0]['price'] );
		$this->assertSame( 'All Ages', $events[0]['ageRestriction'] );
	}

	public function test_august_hall_full_date_with_year(): void {
		$events = $this->extractor->extract( $this->fixture( 'august-hall-grid.html' ), 'https://www.augusthallsf.com/' );
		$this->assertSame( array( '2026-12-05', '2026-12-09', '2026-12-14' ), array_column( $events, 'startDate' ) );
		$this->assertStringContainsString( 'ticketmaster.com', $events[0]['ticketUrl'] );
	}

	public function test_bimbos_split_month_and_day(): void {
		$events = $this->extractor->extract( $this->fixture( 'bimbos-split-date.html' ), 'https://bimbos365club.com/' );
		$this->assertCount( 3, $events );
		$this->assertSame( '12-06', substr( $events[0]['startDate'], 5 ) );
		$this->assertSame( '20:00', $events[0]['startTime'] );
		$this->assertSame( '19:00', $events[0]['doorsTime'] );
		$this->assertSame( '21 and up', $events[0]['ageRestriction'] );
	}

	public function test_dedupes_repeated_sections(): void {
		$html = $this->fixture( 'independent-list.html' );
		$html = str_replace( '</body>', '<div class="tw-plugin">' . $html . '</div></body>', $html );
		$this->assertCount( 3, $this->extractor->extract( $html, 'https://www.theindependentsf.com/' ) );
	}

	/**
	 * @dataProvider date_provider
	 */
	public function test_parse_date_text( string $text, string $expected ): void {
		$now = new \DateTimeImmutable( '2026-12-01 12:00:00', new \DateTimeZone( 'UTC' ) );
		$this->assertSame( $expected, $this->extractor->parseDateText( $text, $now ) );
	}

	public function date_provider(): array {
		return array(
			'full month with year' => array( 'December 05, 2026', '2026-12-05' ),
			'weekday month day'    => array( 'Sat, Dec 5', '2026-12-05' ),
			'numeric month.day'    => array( '12.5', '2026-12-05' ),
			'rolls into next year' => array( '1.9', '2027-01-09' ),
			'numeric with year'    => array( '12/05/26', '2026-12-05' ),
			'garbage'              => array( 'TBA', '' ),
			'invalid numeric'      => array( '13.40', '' ),
		);
	}
}
