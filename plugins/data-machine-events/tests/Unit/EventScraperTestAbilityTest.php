<?php
/**
 * EventScraperTest Ability — qualify-path regression tests.
 *
 * Issue #265: the test-event-scraper ability was reading only the first
 * DataPacket returned by UniversalWebScraper::get_fetch_data() and
 * discarding the rest, so multi-event calendars (Bandzoogle, multi-event
 * JSON-LD pages, Tribe REST, etc.) appeared to qualify v2 as `events: 1`
 * regardless of how many events were actually extracted. The fix walks
 * every packet and surfaces the full count via event_data.items[],
 * event_data.event_count, and extraction_info.event_count.
 *
 * These tests cover:
 *   1. The internal summarizer (summarizeEventsFromPackets) — gives a
 *      deterministic unit-level check independent of the HTTP layer.
 *   2. End-to-end runs against committed Bandzoogle and JSON-LD fixtures,
 *      with the HTTP layer mocked via the `pre_http_request` filter so
 *      UniversalWebScraper::fetch_html() returns the fixture content.
 *      Each end-to-end test asserts the ability's count matches what the
 *      underlying extractor's direct `extract()` call returns on the same
 *      HTML, including the inverse case (single-event JSON-LD page should
 *      still report exactly 1).
 *
 * @package DataMachineEvents\Tests\Unit
 * @since   0.36.0
 */

namespace DataMachineEvents\Tests\Unit;

use WP_UnitTestCase;
use ReflectionClass;
use DataMachineEvents\Abilities\EventScraperTest;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\BandzoogleExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\EventbriteExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\GenericHtmlEventsExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\JsonLdExtractor;

class EventScraperTestAbilityTest extends WP_UnitTestCase {

	private string $fixtures_dir;

	public function setUp(): void {
		parent::setUp();
		$this->fixtures_dir = dirname( __DIR__ ) . '/Fixtures';
	}

	public function tearDown(): void {
		remove_all_filters( 'pre_http_request' );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_ability_is_registered_with_complete_context_schema(): void {
		$ability = wp_get_ability( 'data-machine-events/test-event-scraper' );

		$this->assertNotNull( $ability );
		$this->assertSame( 'data-machine-events/test-event-scraper', $ability->get_name() );

		$input = $ability->get_input_schema();
		$this->assertSame( array( 'target_url' ), $input['required'] );
		$this->assertArrayHasKey( 'handler_config', $input['properties'] );
		$this->assertArrayHasKey( 'exclude_keywords', $input['properties']['handler_config']['properties'] );
		$this->assertArrayNotHasKey( 'flow_step_id', $input['properties'] );

		$output = $ability->get_output_schema();
		$this->assertArrayHasKey( 'event_data', $output['properties'] );
		$this->assertArrayHasKey( 'items', $output['properties']['event_data']['properties'] );
		$this->assertArrayHasKey( 'extraction_info', $output['properties'] );
		$this->assertArrayHasKey( 'context_supplied', $output['properties']['extraction_info']['properties'] );
		$this->assertArrayHasKey( 'duplicate_packet_count', $output['properties']['extraction_info']['properties'] );
		$this->assertArrayHasKey( 'production_max_items', $output['properties']['extraction_info']['properties'] );
		$this->assertArrayHasKey( 'candidate_packet_count', $output['properties']['extraction_info']['properties'] );
		$this->assertArrayHasKey( 'raw_section_count', $output['properties']['extraction_info']['properties'] );
		$this->assertArrayHasKey( 'flyer_candidate_count', $output['properties']['extraction_info']['properties'] );
		$this->assertArrayNotHasKey( 'summary_truncated', $output['properties']['extraction_info']['properties'] );
		$this->assertArrayNotHasKey( 'processed_event_count', $output['properties']['extraction_info']['properties'] );
		$this->assertArrayNotHasKey( 'eligible_event_count', $output['properties']['extraction_info']['properties'] );
	}

	public function test_ability_permission_uses_shared_read_gate_by_default(): void {
		$ability = wp_get_ability( 'data-machine-events/test-event-scraper' );
		$this->assertNotNull( $ability );

		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );
		$this->assertFalse( $ability->check_permissions( array( 'target_url' => 'https://example.com/events' ) ) );
		$denied = $ability->execute( array( 'target_url' => 'https://example.com/events' ) );
		$this->assertInstanceOf( \WP_Error::class, $denied );
		$this->assertSame( 'ability_invalid_permissions', $denied->get_error_code() );

		// Default read capability is edit_posts: contributors pass, no manage_options needed.
		$contributor_id = self::factory()->user->create( array( 'role' => 'contributor' ) );
		wp_set_current_user( $contributor_id );
		$this->assertTrue( $ability->check_permissions( array( 'target_url' => 'https://example.com/events' ) ) );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$this->assertTrue( $ability->check_permissions( array( 'target_url' => 'https://example.com/events' ) ) );
	}

	/**
	 * Regression for #3992: platform consumers that filter
	 * `datamachine_events_read_capability` to a custom capability can grant
	 * the scraper diagnostic to a role holding only that capability.
	 */
	public function test_filtered_read_capability_grants_execution_to_custom_cap_holder(): void {
		$capability = 'dme_test_custom_events_read';
		$filter     = static fn(): string => $capability;
		add_filter( 'datamachine_events_read_capability', $filter );

		try {
			$ability = wp_get_ability( 'data-machine-events/test-event-scraper' );
			$this->assertNotNull( $ability );

			$holder = $this->createUserWithOnlyCapability( $capability );
			$this->assertFalse( user_can( $holder, 'manage_options' ) );
			$this->assertFalse( user_can( $holder, 'edit_posts' ) );

			$this->mockHttpResponse( $this->buildJsonLdHtml( 2, 'Custom Cap Event' ) );
			wp_set_current_user( $holder );
			$this->assertTrue( $ability->check_permissions( array( 'target_url' => 'https://example.com/custom-cap' ) ) );
			$result = $ability->execute( array( 'target_url' => 'https://example.com/custom-cap' ) );
			$this->assertIsArray( $result, (string) wp_json_encode( $result ) );
			$this->assertTrue( $result['success'] ?? false, (string) wp_json_encode( $result ) );
			$this->assertSame( 2, $result['event_data']['event_count'] );

			// A user without the filtered capability is denied, even with the
			// default edit_posts capability the filter replaced.
			$contributor_id = self::factory()->user->create( array( 'role' => 'contributor' ) );
			wp_set_current_user( $contributor_id );
			$this->assertFalse( $ability->check_permissions( array( 'target_url' => 'https://example.com/custom-cap' ) ) );
			$denied = $ability->execute( array( 'target_url' => 'https://example.com/custom-cap' ) );
			$this->assertInstanceOf( \WP_Error::class, $denied );
			$this->assertSame( 'ability_invalid_permissions', $denied->get_error_code() );
		} finally {
			remove_filter( 'datamachine_events_read_capability', $filter );
		}
	}

	public function test_ability_rejects_missing_target_url_from_schema(): void {
		$ability = wp_get_ability( 'data-machine-events/test-event-scraper' );
		$this->assertNotNull( $ability );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$result = $ability->execute( array() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ability_invalid_input', $result->get_error_code() );
	}

	// ────────────────────────────────────────────────────────────────────
	// Unit-level: summarizer reads every packet's event payload
	// ────────────────────────────────────────────────────────────────────

	/**
	 * Synthesizes the exact packet entry shape produced by
	 * StructuredDataProcessor::process() → FetchHandler::toDataPackets() →
	 * DataPacket::addTo() and asserts the summarizer counts each packet's
	 * inner event correctly.
	 *
	 * This is the lowest-level guarantee that the fix cannot regress to
	 * "first packet only" without breaking this test.
	 */
	public function test_summarizer_counts_every_packet_event() {
		$ability = new EventScraperTest();
		$method  = ( new ReflectionClass( $ability ) )->getMethod( 'summarizeEventsFromPackets' );
		$method->setAccessible( true );

		$packets = array();
		foreach ( range( 1, 5 ) as $i ) {
			$packets[] = $this->buildPacketEntry(
				array(
					'title'     => 'Event ' . $i,
					'startDate' => sprintf( '2026-06-%02d', $i ),
					'startTime' => '20:00',
					'ticketUrl' => 'https://example.com/tickets/' . $i,
				)
			);
		}

		$summary = $method->invoke( $ability, $packets );

		$this->assertCount( 5, $summary, 'Summarizer must return one entry per packet.' );
		$this->assertSame( 'Event 1', $summary[0]['title'] );
		$this->assertSame( '2026-06-05', $summary[4]['startDate'] );
	}

	/**
	 * Skipping non-event packets (raw_html / vision_flyer / malformed JSON)
	 * keeps the summary list focused on extractable structured events.
	 */
	public function test_summarizer_skips_non_event_packets() {
		$ability = new EventScraperTest();
		$method  = ( new ReflectionClass( $ability ) )->getMethod( 'summarizeEventsFromPackets' );
		$method->setAccessible( true );

		$packets = array(
			$this->buildPacketEntry( array( 'title' => 'Real Event', 'startDate' => '2026-06-01' ) ),
			array( 'data' => array( 'body' => '' ) ),
			array( 'data' => array( 'body' => 'not-json' ) ),
			array( 'data' => array( 'body' => wp_json_encode( array( 'raw_html' => '<p>section</p>' ) ) ) ),
		);

		$summary = $method->invoke( $ability, $packets );

		$this->assertCount( 1, $summary, 'Only the one decodable event packet should be summarized.' );
		$this->assertSame( 'Real Event', $summary[0]['title'] );
	}

	/**
	 * Regression for #511: qualification must apply the production config,
	 * collapse repeated source records by stable identifier, and explicitly
	 * report that handler context was supplied.
	 */
	public function test_qualification_matches_production_config_and_stable_identity() {
		$html = '<script type="application/ld+json">' . wp_json_encode(
			array(
				array(
					'@context'  => 'https://schema.org',
					'@type'     => 'MusicEvent',
					'name'      => 'Repeated Concert',
					'startDate' => '2030-08-01T20:00:00-04:00',
				),
				array(
					'@context'  => 'https://schema.org',
					'@type'     => 'MusicEvent',
					'name'      => 'Repeated Concert',
					'startDate' => '2030-08-01T20:00:00-04:00',
				),
				array(
					'@context'  => 'https://schema.org',
					'@type'     => 'MusicEvent',
					'name'      => 'Trivia Club',
					'startDate' => '2030-08-02T20:00:00-04:00',
				),
			)
		) . '</script>';

		$this->mockHttpResponse( $html );

		$config = array(
			'exclude_keywords' => 'Trivia Club',
			'venue_name'        => 'Test Venue',
		);

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$ability = wp_get_ability( 'data-machine-events/test-event-scraper' );
		$this->assertNotNull( $ability );
		$result = $ability->execute(
			array(
				'target_url'     => 'https://example.com/events',
				'handler_config' => $config,
			)
		);

		$this->assertIsArray( $result );
		$this->assertSame( 2, $result['extraction_info']['extracted_packet_count'] );
		$this->assertSame( 1, $result['extraction_info']['unique_source_event_count'] );
		$this->assertSame( 1, $result['extraction_info']['duplicate_packet_count'] );
		$this->assertTrue( $result['extraction_info']['context_supplied'] );
		$this->assertSame( 1, $result['event_data']['event_count'] );
		$this->assertCount( 1, $result['event_data']['items'] );
	}

	public function test_max_items_does_not_cap_source_inventory_and_packet_bound_is_surfaced(): void {
		$this->mockHttpResponse( $this->buildJsonLdHtml( 105, 'Inventory Event' ) );

		$this->loginAsAdministrator();

		$ability = wp_get_ability( 'data-machine-events/test-event-scraper' );
		$this->assertNotNull( $ability );
		$result = $ability->execute(
			array(
				'target_url'     => 'https://example.com/large-calendar',
				'handler_config' => array(
					'max_items'  => 1,
					'venue_name' => 'Inventory Venue',
				),
			)
		);

		// The production cap (1) is reported but not applied. The delegated
		// datamachine/test-handler raw mode is bounded to 100 packets, and that
		// bound must be surfaced rather than silently undercounting (#3869).
		$this->assertIsArray( $result );
		$this->assertSame( EventScraperTest::MAX_PACKET_LIMIT, $result['extraction_info']['extracted_packet_count'] );
		$this->assertSame( EventScraperTest::MAX_PACKET_LIMIT, $result['extraction_info']['unique_source_event_count'] );
		$this->assertSame( 1, $result['extraction_info']['production_max_items'] );
		$this->assertSame( 0, $result['extraction_info']['candidate_packet_count'] );
		$this->assertSame( EventScraperTest::MAX_PACKET_LIMIT, $result['event_data']['event_count'] );
		$this->assertCount( EventScraperTest::MAX_PACKET_LIMIT, $result['event_data']['items'] );
		$this->assertSame( 0, $result['extraction_info']['omitted_packet_count'] );
		$this->assertContains( 'packet_limit', $result['extraction_info']['truncation_reasons'] );
		$this->assertSame( 'warning', $result['status'] );
		$this->assertNotEmpty(
			array_filter( $result['warnings'], static fn( string $warning ): bool => str_starts_with( $warning, 'PACKET LIMIT:' ) ),
			'Packet bound must be surfaced as a warning.'
		);
	}

	// ────────────────────────────────────────────────────────────────────
	// #3869: delegation to datamachine/test-handler + output modes
	// ────────────────────────────────────────────────────────────────────

	public function test_ability_schema_exposes_output_mode_and_limits(): void {
		$ability = wp_get_ability( 'data-machine-events/test-event-scraper' );
		$this->assertNotNull( $ability );

		$input = $ability->get_input_schema();
		$this->assertSame( array( 'compact', 'raw' ), $input['properties']['output_mode']['enum'] );
		$this->assertSame( 'compact', $input['properties']['output_mode']['default'] );
		$this->assertSame( 100, $input['properties']['limit']['maximum'] );
		$this->assertSame( 4096, $input['properties']['byte_limit']['minimum'] );
		$this->assertSame( 5242880, $input['properties']['byte_limit']['maximum'] );

		$output = $ability->get_output_schema();
		foreach ( array( 'raw_events', 'packets', 'omitted_packet_count', 'truncation', 'limits' ) as $key ) {
			$this->assertArrayHasKey( $key, $output['properties'] );
		}
		$this->assertNotContains( 'raw_events', $output['required'] );
	}

	public function test_handler_executes_once_through_test_handler_ability(): void {
		$this->mockHttpResponse( $this->buildJsonLdHtml( 3, 'Delegated Event' ) );

		$executions = array();
		$listener   = static function ( string $name ) use ( &$executions ): void {
			$executions[] = $name;
		};
		add_action( 'wp_before_execute_ability', $listener );

		$this->loginAsAdministrator();

		try {
			$result = wp_get_ability( 'data-machine-events/test-event-scraper' )->execute(
				array(
					'target_url'  => 'https://example.com/delegated',
					'output_mode' => 'raw',
				)
			);
		} finally {
			remove_action( 'wp_before_execute_ability', $listener );
		}

		$this->assertIsArray( $result, (string) wp_json_encode( $result ) );
		$this->assertSame(
			1,
			count( array_keys( $executions, EventScraperTest::TEST_HANDLER_ABILITY, true ) ),
			'Exactly one datamachine/test-handler execution per scrape, in raw mode too.'
		);
		$this->assertSame( 3, $result['event_data']['event_count'] );
	}

	public function test_event_scraper_test_no_longer_instantiates_handler_directly(): void {
		$source = (string) file_get_contents( (string) ( new ReflectionClass( EventScraperTest::class ) )->getFileName() );
		$code   = '';
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$code .= is_array( $token ) ? $token[1] : $token;
		}

		$this->assertStringNotContainsString( 'new UniversalWebScraper', $code );
		$this->assertStringNotContainsString( 'get_fetch_data(', $code );
		$this->assertStringNotContainsString( 'Handlers\\WebScraper\\UniversalWebScraper', $code );
		$this->assertStringContainsString( 'TEST_HANDLER_ABILITY', $code );
	}

	public function test_compact_output_is_unchanged(): void {
		$this->mockHttpResponse( $this->buildJsonLdHtml( 3, 'Compact Event' ) );

		$result = ( new EventScraperTest() )->test( 'https://example.com/compact', array( 'venue_name' => 'Compact Hall' ) );

		$this->assertIsArray( $result, (string) wp_json_encode( $result ) );
		$this->assertSame(
			array( 'success', 'status', 'target_url', 'event_data', 'extraction_info', 'coverage_issues', 'warnings', 'logs' ),
			array_keys( $result )
		);
		$this->assertSame( 3, $result['event_data']['event_count'] );
		$this->assertCount( 3, $result['event_data']['items'] );
		$this->assertSame( array( 'title', 'startDate', 'startTime', 'ticketUrl' ), array_keys( $result['event_data']['items'][0] ) );
		$this->assertSame( 'Compact Event 1', $result['event_data']['title'] );
		$this->assertSame( 'event', $result['extraction_info']['payload_type'] );
		$this->assertArrayNotHasKey( 'omitted_packet_count', $result['extraction_info'] );
		$this->assertArrayNotHasKey( 'truncation_reasons', $result['extraction_info'] );
		$this->assertTrue( $result['extraction_info']['context_supplied'] );
	}

	public function test_raw_mode_returns_full_events_and_packets_from_same_execution(): void {
		$html = '<script type="application/ld+json">' . wp_json_encode(
			array(
				array(
					'@context'    => 'https://schema.org',
					'@type'       => 'MusicEvent',
					'name'        => 'Raw Concert',
					'description' => 'A complete description that compact summaries drop.',
					'startDate'   => '2030-08-01T20:00:00-04:00',
					'endDate'     => '2030-08-01T23:00:00-04:00',
				),
				array(
					'@context'    => 'https://schema.org',
					'@type'       => 'MusicEvent',
					'name'        => 'Raw Concert',
					'description' => 'A complete description that compact summaries drop.',
					'startDate'   => '2030-08-01T20:00:00-04:00',
					'endDate'     => '2030-08-01T23:00:00-04:00',
				),
				array(
					'@context'  => 'https://schema.org',
					'@type'     => 'MusicEvent',
					'name'      => 'Second Raw Show',
					'startDate' => '2030-08-03T21:00:00-04:00',
				),
			)
		) . '</script>';
		$this->mockHttpResponse( $html );

		$config  = array( 'venue_name' => 'Raw Hall' );
		$compact = ( new EventScraperTest() )->test( 'https://example.com/raw', $config );
		$raw     = ( new EventScraperTest() )->test( 'https://example.com/raw', $config, array( 'output_mode' => 'raw' ) );

		$this->assertIsArray( $compact, (string) wp_json_encode( $compact ) );
		$this->assertIsArray( $raw, (string) wp_json_encode( $raw ) );

		// Compact projection is identical in both modes (logs aside).
		foreach ( array( 'success', 'status', 'target_url', 'event_data', 'extraction_info', 'coverage_issues', 'warnings' ) as $key ) {
			$this->assertSame( $compact[ $key ], $raw[ $key ], "Compact field {$key} must not change in raw mode." );
		}

		$this->assertSame( 'raw', $raw['output_mode'] );
		$this->assertSame( 2, $raw['extraction_info']['unique_source_event_count'] );
		$this->assertSame( 1, $raw['extraction_info']['duplicate_packet_count'] );

		// raw_events: complete decoded event per unique structured packet.
		$this->assertCount( 2, $raw['raw_events'] );
		$this->assertSame( 'Raw Concert', $raw['raw_events'][0]['title'] );
		$this->assertSame( 'Second Raw Show', $raw['raw_events'][1]['title'] );
		$this->assertStringContainsString( 'complete description', (string) ( $raw['raw_events'][0]['description'] ?? '' ) );
		$this->assertNotEmpty( $raw['raw_events'][0]['endDate'] ?? '' );
		$this->assertGreaterThan( 4, count( $raw['raw_events'][0] ), 'raw_events must carry the full event, not the summary.' );

		// packets: test-handler raw envelopes, before stable-identifier dedup.
		$this->assertCount( 3, $raw['packets'] );
		$this->assertSame( 3, $raw['packet_count'] );
		$this->assertSame( 0, $raw['omitted_packet_count'] );
		foreach ( array( 'type', 'timestamp', 'data', 'metadata' ) as $key ) {
			$this->assertArrayHasKey( $key, $raw['packets'][0] );
		}
		$body = json_decode( $raw['packets'][0]['data']['body'], true );
		$this->assertSame( $raw['raw_events'][0], $body['event'] );
		$this->assertFalse( $raw['truncation']['truncated'] );
		$this->assertSame( EventScraperTest::MAX_PACKET_LIMIT, $raw['limits']['packet_count'] );
		$this->assertSame( EventScraperTest::MAX_BYTE_LIMIT, $raw['limits']['bytes'] );
	}

	public function test_byte_limit_omission_is_surfaced(): void {
		$this->mockHttpResponse( $this->buildJsonLdHtml( 20, 'Byte Event', str_repeat( 'Long description. ', 200 ) ) );

		$this->loginAsAdministrator();

		$result = wp_get_ability( 'data-machine-events/test-event-scraper' )->execute(
			array(
				'target_url'     => 'https://example.com/bytes',
				'handler_config' => array( 'venue_name' => 'Byte Hall' ),
				'output_mode'    => 'raw',
				'byte_limit'     => 65536,
			)
		);

		$this->assertIsArray( $result, (string) wp_json_encode( $result ) );
		$returned = count( $result['packets'] );
		$this->assertSame( 20, $result['packet_count'] );
		$this->assertGreaterThan( 0, $returned, 'At least one packet must fit the byte limit.' );
		$this->assertGreaterThan( 0, $result['omitted_packet_count'] );
		$this->assertSame( 20 - $returned, $result['omitted_packet_count'] );
		$this->assertContains( 'byte_limit', $result['truncation']['reasons'] );
		$this->assertSame( 65536, $result['limits']['bytes'] );

		// Compact diagnostics flag the omission instead of silently undercounting.
		$this->assertSame( $result['omitted_packet_count'], $result['extraction_info']['omitted_packet_count'] );
		$this->assertContains( 'byte_limit', $result['extraction_info']['truncation_reasons'] );
		$this->assertSame( $returned, $result['event_data']['event_count'] );
		$this->assertCount( $returned, $result['raw_events'] );
		$this->assertSame( 'warning', $result['status'] );
		$this->assertNotEmpty(
			array_filter( $result['warnings'], static fn( string $warning ): bool => str_starts_with( $warning, 'BYTE LIMIT:' ) )
		);
	}

	public function test_limit_is_forwarded_and_bounded(): void {
		$this->assertSame(
			array(
				'limit'      => 100,
				'byte_limit' => 5242880,
			),
			EventScraperTest::normalizeLimits( array() )
		);
		$this->assertSame(
			array(
				'limit'      => 100,
				'byte_limit' => 4096,
			),
			EventScraperTest::normalizeLimits(
				array(
					'limit'      => 0,
					'byte_limit' => 1,
				)
			)
		);
		$this->assertSame( 100, EventScraperTest::normalizeLimits( array( 'limit' => 500 ) )['limit'] );

		$this->mockHttpResponse( $this->buildJsonLdHtml( 5, 'Limited Event' ) );
		$result = ( new EventScraperTest() )->test( 'https://example.com/limited', null, array( 'limit' => 2 ) );

		$this->assertIsArray( $result, (string) wp_json_encode( $result ) );
		$this->assertSame( 2, $result['event_data']['event_count'] );
		$this->assertContains( 'packet_limit', $result['extraction_info']['truncation_reasons'] );
	}

	public function test_raw_and_vision_packets_report_truthful_source_counts(): void {
		$ability = new EventScraperTest();
		$method  = ( new ReflectionClass( $ability ) )->getMethod( 'analyzePacketEntries' );
		$method->setAccessible( true );

		$raw = $method->invoke(
			$ability,
			array( $this->buildNonEventPacketEntry( array( 'raw_html' => '<article>Event</article>' ), 'raw-section' ) ),
			false,
			null
		);
		$vision = $method->invoke(
			$ability,
			array(
				$this->buildNonEventPacketEntry(
					array(
						'source_type' => 'vision_flyer',
						'image_url'   => 'https://example.com/flyer.jpg',
					),
					'vision-flyer'
				),
			),
			true,
			5
		);

		foreach ( array( $raw, $vision ) as $inventory ) {
			$this->assertSame( 1, $inventory['extraction_info']['extracted_packet_count'] );
			$this->assertSame( 0, $inventory['extraction_info']['event_count'] );
			$this->assertSame( 0, $inventory['extraction_info']['unique_source_event_count'] );
			$this->assertSame( 0, $inventory['extraction_info']['duplicate_packet_count'] );
			$this->assertSame( 1, $inventory['extraction_info']['candidate_packet_count'] );
		}
		$this->assertSame( 1, $raw['extraction_info']['raw_section_count'] );
		$this->assertSame( 0, $raw['extraction_info']['flyer_candidate_count'] );
		$this->assertNull( $raw['extraction_info']['production_max_items'] );
		$this->assertFalse( $raw['extraction_info']['context_supplied'] );
		$this->assertSame( 0, $vision['extraction_info']['raw_section_count'] );
		$this->assertSame( 1, $vision['extraction_info']['flyer_candidate_count'] );
		$this->assertSame( 5, $vision['extraction_info']['production_max_items'] );
		$this->assertTrue( $vision['extraction_info']['context_supplied'] );
	}

	// ────────────────────────────────────────────────────────────────────
	// End-to-end: ability count matches direct extractor count
	// ────────────────────────────────────────────────────────────────────

	/**
	 * Regression for #265.
	 *
	 * For the committed Bandzoogle Elephant Room snapshot, the ability MUST
	 * report the same count BandzoogleExtractor::extract() returns directly
	 * on the same HTML. Prior to the fix this returned 1 regardless of how
	 * many events the snapshot contained.
	 */
	public function test_test_event_scraper_returns_correct_event_count_for_bandzoogle_fixture() {
		$fixture_path = $this->fixtures_dir . '/bandzoogle-elephant-room.html';
		if ( ! file_exists( $fixture_path ) ) {
			$this->markTestSkipped( 'Bandzoogle fixture not present.' );
		}

		$html         = (string) file_get_contents( $fixture_path );
		$future_year  = (int) current_time( 'Y' ) + 1;
		$html         = str_replace( '2026', (string) $future_year, $html );
		$target_url   = 'https://elephantroom.com/calendar';
		$direct       = ( new BandzoogleExtractor() )->extract( $html, $target_url );
		$direct_count = count( $direct );

		// Sanity: fixture must contain >1 event, otherwise this test cannot
		// catch the regression it's named after.
		$this->assertGreaterThan(
			1,
			$direct_count,
			'Bandzoogle fixture must contain multiple events to exercise the qualify-path fix.'
		);

		$this->mockHttpResponse( $html );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$ability = wp_get_ability( 'data-machine-events/test-event-scraper' );
		$this->assertNotNull( $ability );
		$result = $ability->execute( array( 'target_url' => $target_url ) );

		$this->assertIsArray( $result, 'Ability must succeed against the Bandzoogle fixture.' );
		$this->assertTrue( $result['success'] ?? false, 'Ability must report success.' );
		$this->assertSame(
			$direct_count,
			$result['event_data']['event_count'] ?? null,
			'event_data.event_count must match BandzoogleExtractor::extract() count exactly.'
		);
		$this->assertSame(
			$direct_count,
			count( $result['event_data']['items'] ?? array() ),
			'event_data.items[] length must match BandzoogleExtractor::extract() count exactly.'
		);
		$this->assertSame(
			$direct_count,
			$result['extraction_info']['event_count'] ?? null,
			'extraction_info.event_count must mirror event_data.event_count.'
		);
	}

	public function test_eventbrite_diagnostic_matches_direct_missing_end_payload(): void {
		$html       = (string) file_get_contents( $this->fixtures_dir . '/eventbrite/lofi-missing-end.html' );
		$target_url = 'https://www.eventbrite.com/o/lo-fi-brewing-14959647606';
		$direct     = ( new EventbriteExtractor() )->extract( $html, $target_url );
		$this->mockHttpResponse( $html );

		$ability = new EventScraperTest();
		$result  = $ability->test( $target_url, array( 'venue_name' => 'Lo-Fi Brewing' ) );

		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$this->assertCount( 1, $direct );
		$diagnostic = $result['event_data']['items'][0];
		$this->assertSame( $direct[0]['title'], $diagnostic['title'] );
		$this->assertSame( $direct[0]['startDate'], $diagnostic['startDate'] );
		$this->assertSame( $direct[0]['startTime'], $diagnostic['startTime'] );
		$this->assertArrayNotHasKey( 'endDate', $diagnostic );
		$this->assertArrayNotHasKey( 'endTime', $diagnostic );
	}

	/**
	 * Regression for the JSON-LD half of #265.
	 *
	 * Multi-event JSON-LD pages (Charleston Pour House — 12 events in the
	 * committed fixture) must report the same count JsonLdExtractor returns
	 * directly. Previously the ability undercounted these the same way as
	 * Bandzoogle calendars.
	 */
	public function test_test_event_scraper_returns_correct_count_for_jsonld_fixture() {
		$fixture_path = $this->fixtures_dir . '/ld+json/charleston-pour-house.html';
		if ( ! file_exists( $fixture_path ) ) {
			$this->markTestSkipped( 'Charleston Pour House JSON-LD fixture not present.' );
		}

		$html         = (string) file_get_contents( $fixture_path );
		$html         = str_replace( '2026-', ( (int) gmdate( 'Y' ) + 5 ) . '-', $html );
		$target_url   = 'https://charlestonpourhouse.com';
		$direct       = ( new JsonLdExtractor() )->extract( $html, $target_url );
		$direct_count = count( $direct );

		$this->assertGreaterThan(
			1,
			$direct_count,
			'JSON-LD fixture must contain multiple events to exercise this regression.'
		);

		$this->mockHttpResponse( $html );

		$ability = new EventScraperTest();
		$result  = $ability->test( $target_url );

		$this->assertIsArray( $result, 'Ability must succeed against the JSON-LD fixture.' );
		$this->assertTrue( $result['success'] ?? false, 'Ability must report success.' );
		$this->assertSame(
			$direct_count,
			$result['event_data']['event_count'] ?? null,
			'event_data.event_count must match JsonLdExtractor::extract() count exactly.'
		);
		$this->assertSame(
			$direct_count,
			count( $result['event_data']['items'] ?? array() ),
			'event_data.items[] length must match JsonLdExtractor::extract() count exactly.'
		);
	}

	/**
	 * @dataProvider generic_server_rendered_listing_provider
	 */
	public function test_server_rendered_listing_wins_before_fallback( string $fixture, string $target_url ): void {
		$html   = (string) file_get_contents( $this->fixtures_dir . '/wp-generic/' . $fixture );
		$html   = preg_replace( '/(August \d{1,2}(?:st|nd|rd|th))(?!, \d{4})/', '$1, ' . ( (int) gmdate( 'Y' ) + 1 ), $html );
		$direct = ( new GenericHtmlEventsExtractor() )->extract( $html, $target_url );
		$this->mockHttpResponse( $html );

		$result = ( new EventScraperTest() )->test( $target_url );

		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$this->assertCount( 3, $direct );
		$this->assertSame( 'event', $result['extraction_info']['payload_type'] );
		$this->assertSame( 'generic_html_events', $result['extraction_info']['extraction_method'] );
		$this->assertSame( $target_url, $result['target_url'] );
		$this->assertSame( 3, $result['event_data']['event_count'] );
		$this->assertSame( 3, $result['extraction_info']['unique_source_event_count'] );
	}

	public function test_image_only_listing_still_reaches_vision_fallback(): void {
		$html       = (string) file_get_contents( $this->fixtures_dir . '/wp-generic/image-only-flyers.html' );
		$target_url = 'https://venue.example.com/flyers/';
		$this->mockHttpResponse( $html );

		$result = ( new EventScraperTest() )->test( $target_url );

		$this->assertTrue( $result['success'] ?? false, wp_json_encode( $result ) );
		$this->assertSame( 'vision_flyer', $result['extraction_info']['payload_type'] );
		$this->assertSame( 'vision', $result['extraction_info']['extraction_method'] );
		$this->assertSame( 0, $result['extraction_info']['unique_source_event_count'] );
		$this->assertSame( 1, $result['extraction_info']['flyer_candidate_count'] );
		$this->assertSame( $target_url, $result['event_data']['page_url'] );
		$this->assertSame( 'https://venue.example.com/flyer-one.jpg', $result['event_data']['image_url'] );
	}

	public function generic_server_rendered_listing_provider(): array {
		return array(
			'cactus shopify cards' => array( 'shopify-image-with-text-events.html', 'https://cactus.example.com/pages/calendar' ),
			'roosters event rows'  => array( 'events-manager-resentitem-list.html', 'https://venue.example.com/live-music/' ),
		);
	}

	/**
	 * Inverse-regression guard: a single-event JSON-LD page (Royal American
	 * detail page in #264's fixture set) must STILL report exactly 1. This
	 * protects against an over-counting bug where the fix could
	 * accidentally double-count via both `items[]` and the top-level event
	 * record, or where a future refactor could insert spurious entries.
	 */
	public function test_test_event_scraper_returns_correct_count_for_single_event_jsonld() {
		$fixture_path = $this->fixtures_dir . '/ld+json/royal-american-single-event.html';
		if ( ! file_exists( $fixture_path ) ) {
			$this->markTestSkipped( 'Royal American single-event fixture not present.' );
		}

		$html         = (string) file_get_contents( $fixture_path );
		$target_url   = 'https://royalamerican.com/events/single';
		$direct       = ( new JsonLdExtractor() )->extract( $html, $target_url );
		$direct_count = count( $direct );

		$this->assertSame(
			1,
			$direct_count,
			'Single-event JSON-LD fixture must yield exactly 1 event from JsonLdExtractor.'
		);

		$this->mockHttpResponse( $html );

		$ability = new EventScraperTest();
		$result  = $ability->test( $target_url );

		$this->assertIsArray( $result, 'Ability must succeed against the single-event fixture.' );
		$this->assertTrue( $result['success'] ?? false, 'Ability must report success.' );
		$this->assertSame(
			1,
			$result['event_data']['event_count'] ?? null,
			'Single-event JSON-LD page must report event_count of exactly 1.'
		);
		$this->assertCount(
			1,
			$result['event_data']['items'] ?? array(),
			'Single-event JSON-LD page must produce items[] with exactly one entry.'
		);
		$this->assertFalse( $result['extraction_info']['context_supplied'] );
	}

	// ────────────────────────────────────────────────────────────────────
	// Helpers
	// ────────────────────────────────────────────────────────────────────

	/**
	 * Build a packet entry shaped like DataPacket::addTo() output, with a
	 * body that matches StructuredDataProcessor::process()'s JSON layout.
	 *
	 * @param array $event Event fields (title / startDate / startTime / ticketUrl).
	 * @return array Packet entry.
	 */
	private function buildPacketEntry( array $event ): array {
		return array(
			'type'      => 'fetch',
			'timestamp' => time(),
			'data'      => array(
				'title' => $event['title'] ?? '',
				'body'  => wp_json_encode(
					array(
						'event'             => $event,
						'import_source'     => 'universal_web_scraper',
						'extraction_method' => 'test',
					)
				),
			),
			'metadata'  => array(
				'source_type' => 'universal_web_scraper',
			),
		);
	}

	private function createUserWithOnlyCapability( string $capability ): int {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = new \WP_User( $user_id );
		$user->set_role( '' );
		$user->add_cap( $capability );

		return $user_id;
	}

	private function loginAsAdministrator(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Build a JSON-LD listing page with $count future MusicEvent records.
	 */
	private function buildJsonLdHtml( int $count, string $title_prefix, string $description = '' ): string {
		$events = array();
		foreach ( range( 1, $count ) as $index ) {
			$event = array(
				'@context'  => 'https://schema.org',
				'@type'     => 'MusicEvent',
				'name'      => $title_prefix . ' ' . $index,
				'startDate' => sprintf( '2030-09-%02dT20:00:00-04:00', ( ( $index - 1 ) % 28 ) + 1 ),
			);
			if ( '' !== $description ) {
				$event['description'] = $description . ' #' . $index;
			}
			$events[] = $event;
		}

		return '<script type="application/ld+json">' . wp_json_encode( $events ) . '</script>';
	}

	private function buildNonEventPacketEntry( array $payload, string $identifier ): array {
		return array(
			'data'     => array(
				'title' => 'Diagnostic Packet',
				'body'  => wp_json_encode( $payload ),
			),
			'metadata' => array(
				'item_identifier' => $identifier,
				'source_type'     => 'universal_web_scraper',
			),
		);
	}

	/**
	 * Short-circuit WP_Http so UniversalWebScraper::fetch_html() returns
	 * the supplied HTML instead of making a network call. Returns a
	 * synthetic 200 response shaped to satisfy DataMachine\Core\HttpClient::get().
	 */
	private function mockHttpResponse( string $html ): void {
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( $html ) {
				// Image downloads stream to a file and must be real image bytes.
				if ( ! empty( $args['filename'] ) && preg_match( '/\.(jpe?g|png|gif|webp)$/i', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
					file_put_contents( $args['filename'], base64_decode( '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
					return array(
						'headers'  => array( 'content-type' => 'image/jpeg' ),
						'body'     => '',
						'response' => array(
							'code'    => 200,
							'message' => 'OK',
						),
						'cookies'  => array(),
						'filename' => $args['filename'],
					);
				}

				return array(
					'headers'  => array(),
					'body'     => $html,
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}
}
