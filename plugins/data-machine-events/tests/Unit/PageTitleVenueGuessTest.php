<?php
/**
 * A venue name guessed from the page title yields to the pinned venue.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\BandzoogleExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\CraftpeakExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\ElfsightEventsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\EmbeddedCalendarExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\GenericHtmlEventsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\JsonLdExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\MusicItemExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\SquarespaceExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\WeeblyExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\WordPressGenericExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\PageVenueExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\StructuredDataProcessor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\UniversalWebScraper;

class PageTitleVenueGuessTest extends \WP_UnitTestCase {

	private const SOURCE_URL = 'https://venue.test/';

	public function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		parent::tearDown();
	}

	public function test_pinned_venue_and_its_metadata_replace_the_title_guess(): void {
		$venue = $this->pinnedVenue();
		$items = $this->process( $this->launchpadEvents(), array( 'venue' => $venue ) );

		$this->assertCount( 3, $items );
		$this->assertStringStartsWith( "New Year's Eve Dance Party", $items[0]['title'] );
		foreach ( $items as $item ) {
			$payload = json_decode( $item['content'], true );
			$this->assertSame( 'Launchpad', $payload['event']['venue'] );
			$this->assertSame( $venue, $item['metadata']['_engine_data']['venue_term_id'] );
			$this->assertSame( '618 Central Ave SW', $payload['venue_metadata']['venueAddress'] );
			$this->assertSame( 'Albuquerque', $payload['venue_metadata']['venueCity'] );
			$this->assertSame( '87102', $payload['venue_metadata']['venueZip'] );
			$this->assertStringNotContainsString( PageVenueExtractor::TITLE_GUESS_KEY, wp_json_encode( $item ) );
		}
	}

	public function test_venue_pinned_by_name_replaces_the_title_guess(): void {
		$items = $this->process(
			$this->launchpadEvents(),
			array(
				'venue_name' => 'Launchpad',
				'venue_city' => 'Albuquerque',
			)
		);

		$this->assertCount( 3, $items );
		$payload = json_decode( $items[0]['content'], true );
		$this->assertSame( 'Launchpad', $payload['event']['venue'] );
		$this->assertSame( 'Albuquerque', $payload['venue_metadata']['venueCity'] );
	}

	public function test_explicit_conflicting_venue_is_skipped_even_when_it_equals_the_title(): void {
		$html = '<title>Launchpad Rocks</title><script type="application/ld+json">' . wp_json_encode(
			array(
				'@type'     => 'MusicEvent',
				'name'      => 'Fixture Show',
				'startDate' => '2099-07-01T20:00:00',
				'location'  => array(
					'@type' => 'Place',
					'name'  => 'Launchpad Rocks',
				),
			)
		) . '</script>';

		$events = ( new JsonLdExtractor() )->extract( $html, self::SOURCE_URL );
		$this->assertCount( 1, $events );
		$this->assertSame( array(), $this->process( $events, array( 'venue' => $this->pinnedVenue() ) ) );
	}

	public function test_unpinned_flow_keeps_the_guess_and_its_identity(): void {
		$events = $this->launchpadEvents();
		$plain  = array_map(
			static function ( array $event ): array {
				unset( $event[ PageVenueExtractor::TITLE_GUESS_KEY ] );
				return $event;
			},
			$events
		);
		$this->assertNotSame( $plain, $events );

		$items    = $this->process( $events, array() );
		$expected = $this->process( $plain, array() );
		$this->assertCount( 3, $items );
		foreach ( $items as $i => $item ) {
			unset( $item['metadata']['import_timestamp'], $expected[ $i ]['metadata']['import_timestamp'] );
			$this->assertSame( $expected[ $i ], $item );
			$payload = json_decode( $item['content'], true );
			$this->assertSame( 'Launchpad Rocks', $payload['event']['venue'] );
			$this->assertSame( 'Santa Fe', $payload['venue_metadata']['venueCity'] );
			$this->assertStringNotContainsString( PageVenueExtractor::TITLE_GUESS_KEY, wp_json_encode( $item ) );
		}
	}

	public function test_squarespace_site_title_yields_but_an_item_location_does_not(): void {
		$html = '<script>Static.SQUARESPACE_CONTEXT = {"siteTitle":"Launchpad Rocks"};</script>';
		$json = wp_json_encode(
			array(
				'upcoming' => array(
					array(
						'title'     => 'No Location Show',
						'startDate' => '2099-07-01T20:00:00',
					),
					array(
						'title'     => 'Elsewhere Show',
						'startDate' => '2099-07-02T20:00:00',
						'location'  => array( 'addressTitle' => 'Launchpad Rocks' ),
					),
				),
			)
		);
		add_filter(
			'pre_http_request',
			static fn() => array(
				'headers'  => array(),
				'body'     => $json,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			)
		);

		$events = ( new SquarespaceExtractor() )->extract( $html, self::SOURCE_URL );
		$this->assertSame( array( 'Launchpad Rocks', 'Launchpad Rocks' ), array_column( $events, 'venue' ) );

		$items = $this->process( $events, array( 'venue' => $this->pinnedVenue() ) );
		$this->assertSame( array( 'No Location Show' ), array_column( $items, 'title' ) );
		$this->assertSame( 'Launchpad', json_decode( $items[0]['content'], true )['event']['venue'] );
	}

	public function test_only_title_data_is_marked_as_a_guess(): void {
		$title = '<title>Launchpad Rocks</title>';
		$place = '<script type="application/ld+json">{"@type":"MusicVenue","name":"Launchpad Rocks"}</script>';

		$this->assertTrue( PageVenueExtractor::extract( $title )[ PageVenueExtractor::TITLE_GUESS_KEY ] );
		$this->assertFalse( PageVenueExtractor::extract( $title . $place )[ PageVenueExtractor::TITLE_GUESS_KEY ] );
		$this->assertFalse( PageVenueExtractor::extract( '<p>No title</p>' )[ PageVenueExtractor::TITLE_GUESS_KEY ] );
	}

	/**
	 * Every extractor that copies the page venue name carries its provenance,
	 * and drops it when the event names a venue.
	 *
	 * @dataProvider extractorEvents
	 */
	public function test_extractors_carry_provenance( string $extractor_class, string $method, callable $args, bool $is_guess ): void {
		$page_venue = PageVenueExtractor::extract( '<title>Launchpad Rocks</title>' );
		$reflection = new \ReflectionMethod( $extractor_class, $method );
		$event      = $reflection->invokeArgs( new $extractor_class(), $args( $page_venue ) );

		$this->assertSame( 'Launchpad Rocks', $event['venue'] );
		$this->assertSame( $is_guess, ! empty( $event[ PageVenueExtractor::TITLE_GUESS_KEY ] ) );
	}

	public static function extractorEvents(): array {
		$name = 'Launchpad Rocks';
		$url  = self::SOURCE_URL;
		$ical = static fn( string $location ): object => (object) array(
			'summary'  => 'Show',
			'location' => $location,
			'dtstart'  => '20990701T200000',
		);
		$places = array(
			array(
				'id'   => 'a',
				'name' => $name,
			),
		);
		$detail = '<p class="event-location">' . $name . '</p>';
		$tour   = '<h2 class="event-title">' . $name . '</h2>';
		$gig    = '<div class="gig-venue">' . $name . '</div>';

		return array(
			'merge helper, guess'       => array( MusicItemExtractor::class, 'mergePageVenueData', static fn( $page ) => array( array(), $page ), true ),
			'merge helper, explicit'    => array( MusicItemExtractor::class, 'mergePageVenueData', static fn( $page ) => array( array( 'venue' => $name ), $page ), false ),
			'craftpeak, guess'          => array( CraftpeakExtractor::class, 'normalizeEvent', static fn( $page ) => array( array(), $page ), true ),
			'weebly, guess'             => array( WeeblyExtractor::class, 'newEventArray', static fn( $page ) => array( $page ), true ),
			'theme listing, guess'      => array( WordPressGenericExtractor::class, 'parseThemeListingArticle', static fn( $page ) => array( '', '', $url, $page ), true ),
			'wp rest, guess'            => array( WordPressGenericExtractor::class, 'mapRestItem', static fn( $page ) => array( array(), $url, $page ), true ),
			'wp rest, explicit'         => array( WordPressGenericExtractor::class, 'mapRestItem', static fn( $page ) => array( array( 'acf' => array( 'venue' => $name ) ), $url, $page ), false ),
			'elfsight, guess'           => array( ElfsightEventsExtractor::class, 'normalizeEvent', static fn( $page ) => array( array(), array(), $page, '' ), true ),
			'elfsight, explicit'        => array( ElfsightEventsExtractor::class, 'normalizeEvent', static fn( $page ) => array( array( 'location' => 'a' ), $places, $page, '' ), false ),
			'embedded ical, guess'      => array( EmbeddedCalendarExtractor::class, 'normalizeEvent', static fn( $page ) => array( $ical( '' ), $page, 'UTC' ), true ),
			'embedded ical, explicit'   => array( EmbeddedCalendarExtractor::class, 'normalizeEvent', static fn( $page ) => array( $ical( $name ), $page, 'UTC' ), false ),
			'bandzoogle, guess'         => array( BandzoogleExtractor::class, 'parseEventDetailBlock', static fn( $page ) => array( '', $url, $page, 2099, '', '' ), true ),
			'bandzoogle, explicit'      => array( BandzoogleExtractor::class, 'parseEventDetailBlock', static fn( $page ) => array( $detail, $url, $page, 2099, '', '' ), false ),
			'bandzoogle tour, explicit' => array( BandzoogleExtractor::class, 'parseEventDetailBlock', static fn( $page ) => array( $tour, $url, $page, 2099, '', '', true ), false ),
			'bandzoogle gig, guess'     => array( BandzoogleExtractor::class, 'parseGigInfoBlock', static fn( $page ) => array( '', $url, $page ), true ),
			'bandzoogle gig, explicit'  => array( BandzoogleExtractor::class, 'parseGigInfoBlock', static fn( $page ) => array( $gig, $url, $page ), false ),
		);
	}

	private function launchpadEvents(): array {
		$html      = file_get_contents( dirname( __DIR__ ) . '/Fixtures/launchpad/event-rows.html' );
		$extractor = new GenericHtmlEventsExtractor();
		$this->assertTrue( $extractor->canExtract( $html ) );

		$events = $extractor->extract( $html, self::SOURCE_URL );
		$this->assertCount( 3, $events );
		$this->assertSame( 'Launchpad Rocks', $events[0]['venue'] );
		return $events;
	}

	private function pinnedVenue(): int {
		$venue = self::factory()->term->create(
			array(
				'taxonomy' => 'venue',
				'name'     => 'Launchpad',
			)
		);
		update_term_meta( $venue, '_venue_address', '618 Central Ave SW' );
		update_term_meta( $venue, '_venue_city', 'Albuquerque' );
		update_term_meta( $venue, '_venue_state', 'NM' );
		update_term_meta( $venue, '_venue_zip', '87102' );
		return $venue;
	}

	private function process( array $events, array $config ): array {
		$context = $this->createMock( ExecutionContext::class );
		$context->method( 'classifySourceItems' )->willReturn( array( 'classifications' => array() ) );
		$result = ( new StructuredDataProcessor( new UniversalWebScraper() ) )->process( $events, 'fixture', self::SOURCE_URL, $config, $context );
		$this->assertNotNull( $result );
		return $result['items'];
	}
}
