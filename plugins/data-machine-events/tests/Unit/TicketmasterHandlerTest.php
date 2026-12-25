<?php
/**
 * Ticketmaster Handler Tests
 *
 * Tests Ticketmaster API integration handler.
 *
 * @package DataMachineEvents\Tests\Unit
 * @since 0.9.16
 */

namespace DataMachineEvents\Tests\Unit;

use WP_UnitTestCase;
use DataMachine\Abilities\Engine\ExecuteStepAbility;
use DataMachine\Abilities\Engine\PipelineBatchScheduler;
use DataMachine\Abilities\HandlerAbilities;
use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\BatchItems\BatchItems;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Core\Database\ProcessedItems\FanoutClaimOwnership;
use DataMachine\Core\Database\TrackedItems\TrackedItems;
use DataMachine\Core\EngineData;
use DataMachine\Core\ExecutionContext;
use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\JobStatus;
use DataMachine\Core\PluginSettings;
use DataMachine\Core\RunMetrics;
use DataMachine\Core\Steps\FlowStepConfigFactory;
use DataMachine\Core\Steps\Fetch\Tools\FetchItemDispositionTool;
use DataMachine\Engine\Actions\Handlers\StepLifecycleHandler;
use DataMachine\Engine\AI\AIConcurrencyBackpressure;
use DataMachine\Engine\AI\PipelineAIConcurrencyLimiter;
use DataMachine\Engine\AI\Tools\ToolManager;
use DataMachine\Tests\Unit\Support\WpAiClientTestDouble;
use DataMachineEvents\Core\DuplicateDetection\PreAIEventDedupGate;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Core\VenueSourceAliases;
use DataMachineEvents\Steps\EventImport\Handlers\Ticketmaster\Ticketmaster;
use DataMachineEvents\Steps\EventImport\Handlers\Ticketmaster\TicketmasterSettings;
use DataMachineEvents\Steps\EventImport\Handlers\Ticketmaster\TicketmasterSourceIdentity;
use ReflectionClass;

require_once DATAMACHINE_PATH . 'tests/Unit/Support/WpAiClientTestDoubles.php';

class TicketmasterHandlerTest extends WP_UnitTestCase {

	private Ticketmaster $handler;
	private \Closure $tracked_completion_filter;

	public function setUp(): void {
		parent::setUp();
		$this->ensureEventIdentityTables();
		Agents::create_table();
		BatchItems::create_table();
		Flows::create_table();
		Jobs::create_table();
		Pipelines::create_table();
		( new ProcessedItems() )->create_table();
		( new TrackedItems() )->create_table();
		$this->tracked_completion_filter = static fn( array $handlers ): array => TrackedItems::registerClaimCompletionHandler( $handlers );
		add_filter( 'datamachine_item_claim_completion_handlers', $this->tracked_completion_filter );
		$this->handler                   = new Ticketmaster();
		set_transient( 'data_machine_events_ticketmaster_classifications', array( 'music' => 'Music' ) );
	}

	public function tearDown(): void {
		remove_filter( 'data_machine_events_junk_payload_patterns', array( $this->handler, 'register_junk_patterns' ), 10 );
		remove_filter( 'datamachine_item_claim_completion_handlers', $this->tracked_completion_filter );
		WpAiClientTestDouble::reset();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( AIConcurrencyBackpressure::RESUME_HOOK );
			as_unschedule_all_actions( PipelineBatchScheduler::BATCH_HOOK );
		}
		delete_transient( 'data_machine_events_ticketmaster_classifications' );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_handler_extends_event_import_handler() {
		$this->assertInstanceOf(
			\DataMachineEvents\Steps\EventImport\Handlers\EventImportHandler::class,
			$this->handler
		);
	}

	public function test_settings_class_exists() {
		$this->assertTrue( class_exists( TicketmasterSettings::class ) );
	}

	public function test_geohash_encodes_charleston_coordinates(): void {
		$this->assertSame( 'djz4mn', Ticketmaster::encodeGeohash( 32.7765, -79.9311 ) );
	}

	public function test_configured_radius_filters_distant_ticketmaster_venue_but_keeps_nearby_and_unlocated_events(): void {
		$charleston = array(
			'lat' => 32.7765,
			'lng' => -79.9311,
		);
		$nearby     = array(
			'lat' => 32.8,
			'lng' => -79.9,
		);
		$ballwin    = array(
			'lat' => 38.5951,
			'lng' => -90.5462,
		);
		$this->assertLessThanOrEqual( 50, Ticketmaster::distanceMiles( $charleston, $nearby ) );
		$this->assertGreaterThan( 50, Ticketmaster::distanceMiles( $charleston, $ballwin ) );
		$this->assertArrayNotHasKey( 'venueCoordinates', $this->ticketmasterEvent( 'without-coordinates', 'Unlocated event' )['_embedded']['venues'][0] );
	}

	public function test_maps_explicit_source_statuses(): void {
		$method = $this->getProtectedMethod( 'map_ticketmaster_event' );
		foreach ( array(
			'cancelled'   => 'EventCancelled',
			'postponed'   => 'EventPostponed',
			'rescheduled' => 'EventRescheduled',
		) as $status => $expected ) {
			$raw = $this->ticketmasterEvent( 'status-test', 'Status Test Concert' );
			$raw['dates']['status']['code'] = $status;
			$event = $method->invoke( $this->handler, $raw );
			$this->assertSame( $expected, $event['eventStatus'] );
		}
	}

	public function test_map_event_returns_array() {
		$method = $this->getProtectedMethod( 'map_ticketmaster_event' );

		$api_event = array(
			'name'      => 'Test Concert',
			'id'        => 'TM123456',
			'url'       => 'https://www.ticketmaster.com/event/123',
			'dates'     => array(
				'start'    => array(
					'localDate' => '2099-03-15',
					'localTime' => '19:30:00',
				),
				'timezone' => 'America/Denver',
			),
			'_embedded' => array(
				'venues' => array(
					array(
						'name'       => 'Test Arena',
						'address'    => array(
							'line1' => '123 Main St',
						),
						'city'       => array(
							'name' => 'Denver',
						),
						'state'      => array(
							'stateCode' => 'CO',
						),
						'postalCode' => '80202',
						'country'    => array(
							'countryCode' => 'US',
						),
						'timezone'   => 'America/Denver',
					),
				),
			),
		);

		$result = $method->invoke( $this->handler, $api_event );

		$this->assertIsArray( $result );
		$this->assertEquals( 'Test Concert', $result['title'] );
		$this->assertEquals( 'Test Arena', $result['venue'] );
		$this->assertEquals( '2099-03-15', $result['startDate'] );
		$this->assertEquals( '19:30', $result['startTime'] );
	}

	public function test_lineup_keeps_support_acts_and_skips_non_music_attractions(): void {
		$attraction = static fn( string $name, string $segment ): array => array(
			'name'            => $name,
			'classifications' => array( array( 'segment' => array( 'name' => $segment ) ) ),
		);
		$tm_event   = array(
			'name'      => 'Vacations - Pursuit of Anything Tour',
			'dates'     => array( 'start' => array( 'localDate' => '2099-03-05' ) ),
			'_embedded' => array(
				'attractions' => array(
					$attraction( 'Vacations', 'Music' ),
					$attraction( 'TWEN', 'Music' ),
					$attraction( 'Premium Parking', 'Miscellaneous' ),
					$attraction( 'twen', 'Music' ),
					array( 'name' => 'Unclassified Opener' ),
				),
			),
		);

		$this->assertSame( array( 'Vacations', 'TWEN', 'Unclassified Opener' ), Ticketmaster::lineupFromEvent( $tm_event ) );

		$result = $this->getProtectedMethod( 'map_ticketmaster_event' )->invoke( $this->handler, $tm_event );
		$this->assertSame( array( 'Vacations', 'TWEN', 'Unclassified Opener' ), $result['performers'] );
		$this->assertArrayNotHasKey( 'artist', $result );
		$this->assertArrayNotHasKey( 'lineup', $result );
	}

	public function test_single_act_event_has_one_performer(): void {
		$tm_event = array(
			'name'      => 'Vacations',
			'dates'     => array( 'start' => array( 'localDate' => '2099-03-05' ) ),
			'_embedded' => array( 'attractions' => array( array( 'name' => 'Vacations' ) ) ),
		);

		$result = $this->getProtectedMethod( 'map_ticketmaster_event' )->invoke( $this->handler, $tm_event );
		$this->assertSame( array( 'Vacations' ), $result['performers'] );
		$this->assertArrayNotHasKey( 'artist', $result );
	}

	public function test_engine_data_carries_legacy_lineup_as_performers(): void {
		$engine = \DataMachineEvents\Steps\EventImport\EventEngineData::buildEngineData(
			array(
				'title'     => 'Vacations',
				'startDate' => '2099-03-05',
				'lineup'    => array( 'Vacations', 'TWEN', '' ),
			),
			array()
		);
		$this->assertSame( array( 'Vacations', 'TWEN' ), $engine['performers'] );
	}

	public function test_map_event_does_not_store_box_office_line_as_venue_phone(): void {
		$method = $this->getProtectedMethod( 'map_ticketmaster_event' );

		$result = $method->invoke(
			$this->handler,
			array(
				'name'      => 'Gavin Adcock w/ The Creekers',
				'id'        => 'Z7r9jZ1A7-Y8O',
				'url'       => 'https://www.ticketmaster.com/event/Z7r9jZ1A7-Y8O',
				'dates'     => array(
					'start' => array(
						'localDate' => '2099-09-19',
						'localTime' => '18:00:00',
					),
				),
				'_embedded' => array(
					'venues' => array(
						array(
							'name'          => 'Round Rock Amp',
							'address'       => array( 'line1' => '3701 N IH-35' ),
							'city'          => array( 'name' => 'Round Rock' ),
							'state'         => array( 'stateCode' => 'TX' ),
							'country'       => array( 'countryCode' => 'US' ),
							'timezone'      => 'America/Chicago',
							'boxOfficeInfo' => array( 'phoneNumberDetail' => 'To contact House of Blues, please call (312) 923-2000.' ),
						),
					),
				),
			)
		);

		$this->assertSame( '', $result['venuePhone'], 'Ticketmaster box-office lines are market-wide, not the venue phone.' );
	}

	public function test_new_event_uses_stable_ticketmaster_source_identity(): void {
		$handler = new TicketmasterHandlerTestDouble(
			array(
				0 => $this->ticketmasterPage( array( $this->ticketmasterEvent( 'TM-new-event', 'New Event ' . uniqid() ) ) ),
			)
		);

		$packets = $handler->get_fetch_data( 1, $this->handlerConfig( '32.7765,-79.9311', 'charleston-fetch' ), '1001' );

		$this->assertCount( 1, $packets );
		$packet = $packets[0]->addTo( array() )[0];
		$this->assertSame( 'TM-new-event', $packet['metadata']['source_item_id'] );
		$this->assertArrayNotHasKey( 'item_identifier', $packet['metadata'] );
		$this->assertSame( 'TM-new-event', $packet['metadata']['_engine_data']['item_identifier'] );
		$claim = $packet['metadata'][ ProcessedItems::CLAIM_METADATA_KEY ];
		$this->assertSame( TicketmasterSourceIdentity::CLAIM_SCOPE, $claim['identity_scope'] );
		$this->assertSame( 'ticketmaster', $claim['source_type'] );
		$this->assertSame( 'TM-new-event', $claim['item_identifier'] );
		$this->assertSame( 'tracked_item', $claim['completion']['handler'] );
		$this->assertFalse( $claim['completion']['retain_processed'] );
		$this->assertSame( $claim['disposition_id'], $packet['metadata'][ ProcessedItems::DISPOSITION_ID_METADATA_KEY ] );
		$this->failPacket( $packet, 1001 );
	}

	public function test_single_packet_survives_real_ai_parking_resumes_and_upsert(): void {
		$handler_filter = static function ( array $handlers, ?string $step_type = null ): array {
			if ( null === $step_type || 'upsert' === $step_type ) {
				$handlers['ticketmaster_test_upsert'] = array(
					'label' => 'Ticketmaster Test Upsert',
					'type'  => 'upsert',
					'class' => TicketmasterClaimTestUpsertHandler::class,
				);
			}
			return $handlers;
		};
		$tools_filter   = static function ( array $tools ): array {
			$tools['__handler_tools_ticketmaster_test_upsert'] = array(
				'_handler_callable' => static fn( string $slug, array $config ): array => array(
					'ticketmaster_test_upsert' => array(
						'description'             => 'Complete the Ticketmaster test upsert.',
						'class'                   => TicketmasterClaimTestUpsertTool::class,
						'client_context_bindings' => array( 'job_id' ),
						'method'                  => 'handle',
						'handler'                 => $slug,
						'handler_config'          => $config,
						'parameters'              => array(
							'description' => array(
								'type'     => 'string',
								'required' => true,
							),
						),
					),
				),
				'handler'           => 'ticketmaster_test_upsert',
				'modes'             => array( 'pipeline' ),
				'access_level'      => 'admin',
			);
			return $tools;
		};
		add_filter( 'datamachine_handlers', $handler_filter, 10, 2 );
		add_filter( 'datamachine_tools', $tools_filter );
		HandlerAbilities::clearCache();
		ToolManager::clearCache();
		$fixture               = $this->createExecutionFixture( 'ticketmaster_test_upsert' );
		$item_id               = 'TM-inline-' . uniqid();
		$job_id                = $this->createJob( 'Ticketmaster inline lifecycle', 0, $fixture );
		$engine                = $this->executionEngine( $job_id, $fixture );
		$config                = $this->handlerConfig( '32.7765,-79.9311', 'source-step' );
		$config['pipeline_id'] = $fixture['pipeline_id'];
		$config['flow_id']     = $fixture['flow_id'];
		$this->assertTrue( datamachine_set_engine_data( $job_id, $engine ) );
		$packets = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $this->ticketmasterEvent( $item_id, 'Inline Resume Event' ) ) ) ) ) )
			->get_fetch_data( $fixture['pipeline_id'], $config, (string) $job_id );
		$packet  = $packets[0]->addTo( array() )[0];
		$claim   = $packet['metadata'][ ProcessedItems::CLAIM_METADATA_KEY ];
		$this->assertSame( 'inline_continuation', $this->routeSourcePackets( $job_id, $fixture, array( $packet ) )['outcome'] );

		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . ProcessedItems::TABLE_NAME,
			array( 'claim_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 60 ) ),
			array( 'claim_token' => $claim['ownership_token'] ),
			array( '%s' ),
			array( '%s' )
		);
		$original_settings = get_option( 'datamachine_settings', array() );
		update_option(
			'datamachine_settings',
			array_merge(
				$original_settings,
				array(
					'pipeline_ai_concurrency_limit' => 1,
					'mode_models' => array(
						'pipeline' => array(
							'provider' => 'fake_provider',
							'model'    => 'fake-model',
						),
					),
				)
			)
		);
		PluginSettings::clearCache();
		$blocker = PipelineAIConcurrencyLimiter::acquire( 'fake_provider', array(
			'job_id'       => 999999,
			'flow_step_id' => 'blocker',
		) );
		$this->assertTrue( $blocker['acquired'] );

		$scheduled_packets = array();
		$schedule_capture  = static function ( int $scheduled_job_id, string $flow_step_id, array $routed_packets ) use ( $job_id, &$scheduled_packets ): void {
			if ( $scheduled_job_id === $job_id && 'upsert-step' === $flow_step_id ) {
				$scheduled_packets = $routed_packets;
			}
		};
		add_action( 'datamachine_schedule_next_step', $schedule_capture, 1, 3 );
		WpAiClientTestDouble::reset();
		WpAiClientTestDouble::set_response_callback(
			static fn(): array => array(
				'success' => true,
				'data'    => array(
					'content'    => '',
					'tool_calls' => array(
						array(
							'name'       => 'ticketmaster_test_upsert',
							'parameters' => array(
								'description'    => 'Production-shaped AI resume coverage.',
								'disposition_id' => $claim['disposition_id'],
							),
						),
					),
					'usage'      => array(
						'prompt_tokens'     => 10,
						'completion_tokens' => 5,
						'total_tokens'      => 15,
					),
				),
			)
		);

		try {
			$executor = new ExecuteStepAbility();
			if ( ! wp_get_ability( 'datamachine/execute-step' ) ) {
				$owners          = new \ReflectionProperty( AbilityRegistration::class, 'registration_owners' );
				$original_owners = $owners->getValue();
				$owners->setValue( null, array() );
				( new \ReflectionMethod( $executor, 'registerAbility' ) )->invoke( $executor );
				$owners->setValue( null, $original_owners );
			}
			$this->assertNotNull( wp_get_ability( 'datamachine/execute-step' ) );
			$first = $executor->execute( array(
				'job_id'       => $job_id,
				'flow_step_id' => 'ai-step',
			) );
			$this->assertSame( 'blocked', $first['outcome'] );
			$after_first = datamachine_get_engine_data( $job_id );
			$this->assertSame( 1, $after_first['ai_concurrency_throttle']['resume_generation'] );
			$this->assertSame( $claim, $after_first[ ProcessedItems::CLAIM_METADATA_KEY ] );
			$this->assertGreaterThan( time() + 3000, strtotime( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT claim_expires_at FROM %i WHERE claim_token = %s', $wpdb->prefix . ProcessedItems::TABLE_NAME, $claim['ownership_token'] ) ) ) );

			if ( ! function_exists( 'datamachine_resume_ai_step_action' ) ) {
				require_once DATAMACHINE_PATH . 'inc/Engine/Actions/Engine.php';
			}
			\datamachine_resume_ai_step_action( $job_id, 'ai-step', 0, '', 1 );
			$this->assertFalse( AIConcurrencyBackpressure::beginGeneration( $job_id, 'ai-step', 1, time() ) );
			$after_second = datamachine_get_engine_data( $job_id );
			$this->assertSame( 2, $after_second['ai_concurrency_throttle']['resume_generation'] );
			$this->assertSame( $claim, $after_second[ ProcessedItems::CLAIM_METADATA_KEY ] );
			$this->assertSame( $claim['disposition_id'], $packet['metadata'][ ProcessedItems::DISPOSITION_ID_METADATA_KEY ] );

			$blocker['lease']->release();
			$this->assertTrue( AIConcurrencyBackpressure::beginGeneration( $job_id, 'ai-step', 2, time() ) );
			$resumed = $executor->execute(
				array(
					'job_id'               => $job_id,
					'flow_step_id'         => 'ai-step',
					'ai_resume_generation' => 2,
				)
			);
			$this->assertSame(
				'inline_continuation',
				$resumed['outcome'],
				wp_json_encode(
					array(
						'result' => $resumed,
						'job'    => ( new Jobs() )->get_job( $job_id ),
						'engine' => datamachine_get_engine_data( $job_id ),
					)
				)
			);
			$this->assertCount( 1, $scheduled_packets );
			$this->assertSame( $claim, $scheduled_packets[0]['metadata'][ ProcessedItems::CLAIM_METADATA_KEY ] );
			$this->assertSame( $claim['disposition_id'], $scheduled_packets[0]['metadata'][ ProcessedItems::DISPOSITION_ID_METADATA_KEY ] );
			$this->assertSame( 'completed', $executor->execute( array(
				'job_id'       => $job_id,
				'flow_step_id' => 'upsert-step',
			) )['outcome'] );
		} finally {
			$blocker['lease']->release();
			remove_action( 'datamachine_schedule_next_step', $schedule_capture, 1 );
			\DataMachine\Core\PluginSettings::clearCache();
			remove_filter( 'datamachine_handlers', $handler_filter, 10 );
			remove_filter( 'datamachine_tools', $tools_filter );
			update_option( 'datamachine_settings', $original_settings );
			PluginSettings::clearCache();
			HandlerAbilities::clearCache();
			ToolManager::clearCache();
			WpAiClientTestDouble::reset();
		}

		$tracked = ( new TrackedItems() )->get( TicketmasterSourceIdentity::TRACK_NAMESPACE, $item_id );
		$this->assertSame( $packet['metadata']['source_revision'], $tracked['source_revision'] );
		$this->assertFalse( ( new ProcessedItems() )->has_active_claim( TicketmasterSourceIdentity::CLAIM_SCOPE, 'ticketmaster', $item_id ) );
		$this->assertSame( 1, RunMetrics::fromJob( ( new Jobs() )->get_job( $job_id ) )['counts']['processed'] );
	}

	/**
	 * Issue #864: `ProcessedItems::resolve_disposition_claim()` binds a
	 * garbled/wrong disposition_id to the sole active claim whenever exactly
	 * one is active (data-machine#3544 — LLMs miscopy the 64-char sha256 id
	 * at a steady rate, so a single active claim can only mean that packet).
	 * A wrong-identity assertion is only a real assertion when a second,
	 * distinct claim is active on the same job — otherwise "wrong" and
	 * "inferred" are indistinguishable and the assertion is meaningless
	 * against current, intentional resolver behavior. This claims a decoy
	 * item alongside the target so the wrong id genuinely fails to resolve.
	 */
	public function test_reject_and_defer_resolve_exact_ticketmaster_disposition(): void {
		foreach ( array( 'reject_source', 'defer_item' ) as $disposition ) {
			$item_id  = 'TM-' . $disposition . '-' . uniqid();
			$decoy_id = 'TM-' . $disposition . '-decoy-' . uniqid();
			$job_id   = $this->createJob( 'Ticketmaster ' . $disposition );
			$packets  = ( new TicketmasterHandlerTestDouble(
				array(
					0 => $this->ticketmasterPage(
						array(
							$this->ticketmasterEvent( $item_id, 'Disposition Event' ),
							$this->ticketmasterEvent( $decoy_id, 'Decoy Disposition Event' ),
						)
					),
				)
			) )->get_fetch_data( 1, $this->handlerConfig( '32.7765,-79.9311', $disposition . '-fetch' ), (string) $job_id );
			$this->assertCount( 2, $packets );
			$packet_arrays = array_map( static fn( $p ): array => $p->addTo( array() )[0], $packets );
			$packet        = null;
			foreach ( $packet_arrays as $candidate ) {
				if ( $item_id === ( $candidate['metadata']['source_item_id'] ?? null ) ) {
					$packet = $candidate;
					break;
				}
			}
			$this->assertNotNull( $packet, 'Target packet must be present alongside the decoy claim.' );
			$this->assertTrue( StepLifecycleHandler::reconcileStepOutput( $job_id, array( 'step_type' => 'event_import' ), $packet_arrays, true )['success'] );
			$disposition_id = $packet['metadata'][ ProcessedItems::DISPOSITION_ID_METADATA_KEY ];
			$tool           = new FetchItemDispositionTool();
			$wrong          = $tool->handle_tool_call(
				array(
					'reason'         => 'Wrong packet identity',
					'job_id'         => $job_id,
					'disposition_id' => str_repeat( '0', 64 ),
					'engine'         => EngineData::forJob( $job_id ),
				),
				array( 'disposition' => $disposition )
			);
			$this->assertFalse( $wrong['success'] );
			$parameters = array(
				'reason'         => 'Canonical disposition test',
				'job_id'         => $job_id,
				'disposition_id' => $disposition_id,
				'engine'         => EngineData::forJob( $job_id ),
			);
			$result     = $tool->handle_tool_call( $parameters, array( 'disposition' => $disposition ) );
			$this->assertTrue( $result['success'] );
			$this->assertSame( $disposition_id, $result['disposition_id'] );
			$parameters['reason'] = 'Replay';
			$replay               = $tool->handle_tool_call( $parameters, array( 'disposition' => $disposition ) );
			$this->assertTrue( $replay['already_dispositioned'] );

			$packet['metadata']['packet_disposition'] = $disposition;
			$reconciled                               = StepLifecycleHandler::reconcileStepOutput( $job_id, array( 'step_type' => 'ai' ), array( $packet ), true );
			$replayed                                 = StepLifecycleHandler::reconcileStepOutput( $job_id, array( 'step_type' => 'ai' ), array( $packet ), true );
			$this->assertTrue( $reconciled['success'] );
			$this->assertTrue( $replayed['success'] );
			$tracked = ( new TrackedItems() )->get( TicketmasterSourceIdentity::TRACK_NAMESPACE, $item_id );
			if ( 'reject_source' === $disposition ) {
				$this->assertNotNull( $tracked );
			} else {
				$this->assertNull( $tracked );
			}
			$this->assertFalse( ( new ProcessedItems() )->has_active_claim( TicketmasterSourceIdentity::CLAIM_SCOPE, 'ticketmaster', $item_id ) );
		}
	}

	public function test_failed_ai_and_upsert_release_claim_without_revision(): void {
		foreach ( array( 'ai', 'upsert' ) as $step_type ) {
			$item_id = 'TM-failed-' . $step_type . '-' . uniqid();
			$job_id  = $this->createJob( 'Ticketmaster failed ' . $step_type );
			$packets = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $this->ticketmasterEvent( $item_id, 'Failed Event' ) ) ) ) ) )
				->get_fetch_data( 1, $this->handlerConfig( '32.7765,-79.9311', $step_type . '-failure-fetch' ), (string) $job_id );
			$packet  = $packets[0]->addTo( array() )[0];
			$this->assertTrue( StepLifecycleHandler::reconcileStepOutput( $job_id, array( 'step_type' => 'event_import' ), array( $packet ), true )['success'] );
			$this->assertTrue( StepLifecycleHandler::reconcileStepOutput( $job_id, array( 'step_type' => $step_type ), array(), false )['success'] );
			$this->assertFalse( ( new ProcessedItems() )->has_active_claim( TicketmasterSourceIdentity::CLAIM_SCOPE, 'ticketmaster', $item_id ) );
			$this->assertNull( ( new TrackedItems() )->get( TicketmasterSourceIdentity::TRACK_NAMESPACE, $item_id ) );
		}
	}

	public function test_two_packet_scheduled_fanout_settles_without_parent_claims(): void {
		$fixture   = $this->createExecutionFixture();
		$parent_id = $this->createJob( 'Ticketmaster fanout parent', 0, $fixture );
		$engine    = $this->executionEngine( $parent_id, $fixture );
		$this->assertTrue( ( new Jobs() )->start_job( $parent_id ) );
		$this->assertTrue( datamachine_set_engine_data( $parent_id, $engine ) );
		$events                = array(
			$this->ticketmasterEvent( 'TM-fanout-a-' . uniqid(), 'Fanout A' ),
			$this->ticketmasterEvent( 'TM-fanout-b-' . uniqid(), 'Fanout B' ),
		);
		$config                = $this->handlerConfig( '32.7765,-79.9311', 'source-step' );
		$config['pipeline_id'] = $fixture['pipeline_id'];
		$config['flow_id']     = $fixture['flow_id'];
		$packets               = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( $events ) ) ) )
			->get_fetch_data( $fixture['pipeline_id'], $config, (string) $parent_id );
		$this->assertCount( 2, $packets );
		$packet_arrays = array_map( static fn( $packet ): array => $packet->addTo( array() )[0], $packets );
		$claims        = array_column( array_column( $packet_arrays, 'metadata' ), ProcessedItems::CLAIM_METADATA_KEY );
		$result        = $this->routeSourcePackets( $parent_id, $fixture, $packet_arrays );
		$this->assertSame( 'batch_scheduled', $result['outcome'] );
		$this->assertTrue( $result['batch']['adopted'] );
		$this->assertArrayNotHasKey( 'packet_fanout_transfer', datamachine_get_engine_data( $parent_id ) );

		global $wpdb;
		$work_items = $wpdb->get_col( $wpdb->prepare( 'SELECT payload FROM %i WHERE batch_job_id = %d ORDER BY item_index', $wpdb->prefix . BatchItems::TABLE_NAME, $parent_id ) );
		$this->assertCount( 2, $work_items );
		foreach ( $work_items as $index => $payload ) {
			$stored = json_decode( $payload, true );
			$this->assertSame( $claims[ $index ], $stored['metadata'][ ProcessedItems::CLAIM_METADATA_KEY ] );
			$this->assertSame( $claims[ $index ]['disposition_id'], $stored['metadata'][ ProcessedItems::DISPOSITION_ID_METADATA_KEY ] );
		}

		( new PipelineBatchScheduler() )->processChunk( $parent_id );
		$children = $wpdb->get_results( $wpdb->prepare( 'SELECT job_id FROM %i WHERE parent_job_id = %d ORDER BY job_id', $wpdb->prefix . 'datamachine_jobs', $parent_id ), ARRAY_A );
		$this->assertCount( 2, $children );
		$ownership = new FanoutClaimOwnership();
		$this->assertCount( 0, $ownership->active_claims_for_job( $parent_id ) );
		foreach ( $children as $index => $child ) {
			$child_id     = (int) $child['job_id'];
			$child_engine = datamachine_get_engine_data( $child_id );
			$this->assertSame( $claims[ $index ], $child_engine[ ProcessedItems::CLAIM_METADATA_KEY ] );
			$this->assertTrue( ( new Jobs() )->complete_job( $child_id, JobStatus::COMPLETED ) );
			PipelineBatchScheduler::onChildComplete( $child_id, JobStatus::COMPLETED );
			$this->assertCount( 0, $ownership->active_claims_for_job( $child_id ) );
		}
		$this->assertSame( JobStatus::COMPLETED, ( new Jobs() )->get_job( $parent_id )['status'] );
	}

	public function test_case_variant_sql_row_uses_acquisition_descriptor_authoritatively(): void {
		$lowercase = 'tm-case-' . uniqid();
		$uppercase = strtoupper( $lowercase );
		$processed = new ProcessedItems();
		$token     = $processed->claim_item_owned( TicketmasterSourceIdentity::CLAIM_SCOPE, 'ticketmaster', $lowercase, 1701 );
		$this->assertIsString( $token );
		$this->assertTrue( $processed->complete_owned_claim( TicketmasterSourceIdentity::CLAIM_SCOPE, 'ticketmaster', $lowercase, $token, 1701 ) );

		$packets = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $this->ticketmasterEvent( $uppercase, 'Case Variant Event' ) ) ) ) ) )
			->get_fetch_data( 1, $this->handlerConfig( '32.7765,-79.9311', 'case-variant-fetch' ), '1702' );
		$this->assertCount( 1, $packets );
		$packet = $packets[0]->addTo( array() )[0];
		$claim  = $packet['metadata'][ ProcessedItems::CLAIM_METADATA_KEY ];
		$this->assertSame( $uppercase, $claim['item_identifier'] );
		$this->assertSame( ProcessedItems::disposition_identity( TicketmasterSourceIdentity::CLAIM_SCOPE, 'ticketmaster', $uppercase ), $claim['disposition_id'] );
		$this->completePacket( $packet, 1702 );
		$this->assertNotNull( ( new TrackedItems() )->get( TicketmasterSourceIdentity::TRACK_NAMESPACE, $uppercase ) );
	}

	public function test_unchanged_post_acquisition_legacy_revision_releases_exact_claim(): void {
		$item_id         = 'TM-unchanged-release-' . uniqid();
		$job_id          = $this->createJob( 'Ticketmaster unchanged release' );
		$raw             = $this->ticketmasterEvent( $item_id, 'Unchanged Release Event' );
		$event           = $this->getProtectedMethod( 'map_ticketmaster_event' )->invoke( $this->handler, $raw );
		unset( $event[ VenueSourceAliases::EVENT_FIELD ] );
		$legacy_revision = hash( 'sha256', (string) wp_json_encode( $event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		$calls           = 0;
		$filter          = static function ( bool $skip, array $context ) use ( &$calls, $legacy_revision ): bool {
			++$calls;
			if ( 1 === $calls ) {
				( new TrackedItems() )->upsert(
					array(
						'namespace'       => TicketmasterSourceIdentity::TRACK_NAMESPACE,
						'item_id'         => $context['item_identifier'],
						'item_type'       => 'event',
						'state'           => TrackedItems::STATE_GENERATED,
						'source_revision' => $legacy_revision,
					)
				);
				return false;
			}
			return $skip;
		};
		add_filter( 'datamachine_should_reprocess_item', $filter, 10, 2 );
		try {
			$packets = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $raw ) ) ) ) )
				->get_fetch_data( 1, $this->handlerConfig( '32.7765,-79.9311', 'unchanged-release-fetch' ), (string) $job_id );
		} finally {
			remove_filter( 'datamachine_should_reprocess_item', $filter, 10 );
		}

		$this->assertCount( 0, $packets );
		$this->assertSame( 2, $calls );
		$this->assertFalse( ( new ProcessedItems() )->has_active_claim( TicketmasterSourceIdentity::CLAIM_SCOPE, 'ticketmaster', $item_id ) );
	}

	public function test_unchanged_exact_release_failure_surfaces_and_terminal_cleanup_releases_job_claim(): void {
		global $wpdb;
		$item_id = 'TM-release-failure-' . uniqid();
		$job_id  = $this->createJob( 'Ticketmaster release failure' );
		$calls   = 0;
		$filter  = static function ( bool $skip, array $context ) use ( &$calls, $job_id, $wpdb ): bool {
			++$calls;
			if ( 1 === $calls ) {
				( new TrackedItems() )->upsert(
					array(
						'namespace'       => TicketmasterSourceIdentity::TRACK_NAMESPACE,
						'item_id'         => $context['item_identifier'],
						'item_type'       => 'event',
						'state'           => TrackedItems::STATE_GENERATED,
						'source_revision' => $context['source_revision'],
					)
				);
				return false;
			}
			$wpdb->update(
				$wpdb->prefix . ProcessedItems::TABLE_NAME,
				array( 'claim_token' => 'replacement-token' ),
				array(
					'job_id'          => $job_id,
					'item_identifier' => $context['item_identifier'],
				),
				array( '%s' ),
				array( '%d', '%s' )
			);
			return $skip;
		};
		add_filter( 'datamachine_should_reprocess_item', $filter, 10, 2 );
		try {
			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'Ticketmaster could not release the exact unchanged-revision claim.' );
			( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $this->ticketmasterEvent( $item_id, 'Release Failure Event' ) ) ) ) ) )
				->get_fetch_data( 1, $this->handlerConfig( '32.7765,-79.9311', 'release-failure-fetch' ), (string) $job_id );
		} finally {
			remove_filter( 'datamachine_should_reprocess_item', $filter, 10 );
			$this->assertTrue( StepLifecycleHandler::handleFailed( $job_id, array() ) );
			$this->assertFalse( ( new ProcessedItems() )->has_active_claim( TicketmasterSourceIdentity::CLAIM_SCOPE, 'ticketmaster', $item_id ) );
		}
	}

	public function test_repeated_ticketmaster_ids_across_pages_only_schedule_once(): void {
		$repeated = $this->ticketmasterEvent( 'TM-overlap', 'Overlap Event ' . uniqid() );
		$handler  = new TicketmasterHandlerTestDouble(
			array(
				0 => $this->ticketmasterPage( array( $repeated ), 0, 2 ),
				1 => $this->ticketmasterPage(
					array(
						$repeated,
						$this->ticketmasterEvent( 'TM-distinct', 'Distinct Event ' . uniqid() ),
					),
					1,
					2
				),
			)
		);

		$packets = $handler->get_fetch_data( 1, $this->handlerConfig( '37.7749,-122.4194', 'sf-pages' ), '1002' );

		$this->assertCount( 2, $packets );
		foreach ( $packets as $packet ) {
			$this->failPacket( $packet->addTo( array() )[0], 1002 );
		}
	}

	public function test_distinct_city_flows_racing_same_id_create_one_packet(): void {
		$raw_event = $this->ticketmasterEvent( 'TM-race-' . uniqid(), 'Cross-flow Race' );
		$logs      = array();
		$logger    = static function ( string $level, string $message, array $context ) use ( &$logs ): void {
			$level;
			if ( 'Ticketmaster: Import fan-out summary' === $message ) {
				$logs[] = $context;
			}
		};
		add_action( 'datamachine_log', $logger, 10, 3 );

		$san_francisco = new TicketmasterHandlerTestDouble(
			array( 0 => $this->ticketmasterPage( array( $raw_event ) ) )
		);
		$oakland       = new TicketmasterHandlerTestDouble(
			array( 0 => $this->ticketmasterPage( array( $raw_event ) ) )
		);

		$first  = $san_francisco->get_fetch_data( 1, $this->handlerConfig( '37.7749,-122.4194', 'san-francisco-fetch' ), '1101' );
		$second = $oakland->get_fetch_data( 1, $this->handlerConfig( '37.8044,-122.2712', 'oakland-fetch' ), '1102' );

		remove_action( 'datamachine_log', $logger, 10 );
		$this->assertCount( 1, $first );
		$this->assertCount( 0, $second );
		$this->assertCount( 2, $logs );
		$this->assertSame( count( $first ), $logs[0]['source_claimed'] );
		$this->assertSame( count( $first ), $logs[0]['packets_ready'] );
		$this->assertSame( count( $second ), $logs[1]['source_claimed'] );
		$this->assertSame( count( $second ), $logs[1]['packets_ready'] );
		$this->assertSame( 1, $logs[1]['contended_claims'] );
		$this->failPacket( $first[0]->addTo( array() )[0], 1101 );
	}

	public function test_ticketmaster_revision_input_keys(): void {
		$raw                             = $this->ticketmasterEvent( 'TM-revision-keys', 'Revision Keys Concert' );
		$raw['dates']['status']['code']  = 'postponed';
		$raw['_embedded']['attractions'] = array( array( 'name' => 'Headliner' ), array( 'name' => 'Opener' ) );
		$event                           = $this->getProtectedMethod( 'map_ticketmaster_event' )->invoke( $this->handler, $raw );
		$content                         = $event;
		unset( $content['source_url'], $content[ VenueSourceAliases::EVENT_FIELD ] );

		$this->assertSame(
			array(
				'title',
				'startDate',
				'endDate',
				'startTime',
				'endTime',
				'venue',
				'performers',
				'organizer',
				'price',
				'ticketUrl',
				'description',
				'venueAddress',
				'venueCity',
				'venueState',
				'venueZip',
				'venueCountry',
				'venuePhone',
				'venueWebsite',
				'venueCoordinates',
				'venueTimezone',
				'eventStatus',
			),
			array_keys( $content ),
			'Mapped field changes must be reviewed for source revision compatibility.'
		);
		$this->assertSame(
			hash( 'sha256', (string) wp_json_encode( $content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
			TicketmasterSourceIdentity::revision( $event )
		);
	}

	public function test_unchanged_ticketmaster_events_skip_with_both_4092_revision_formats(): void {
		$job_id = $this->createJob( 'Ticketmaster revision transition' );
		$config = $this->handlerConfig( '37.7749,-122.4194', 'revision-transition' );
		$events = array();
		foreach ( array( false, true ) as $includes_source_url ) {
			$item_id = 'TM-revision-' . uniqid();
			$raw     = $this->ticketmasterEvent( $item_id, 'Revision Transition Concert' );
			$event   = $this->getProtectedMethod( 'map_ticketmaster_event' )->invoke( $this->handler, $raw );
			$this->assertSame( $raw['url'], $event['source_url'] );
			unset( $event[ VenueSourceAliases::EVENT_FIELD ] );
			if ( ! $includes_source_url ) {
				unset( $event['source_url'] );
			}
			( new TrackedItems() )->upsert(
				array(
					'namespace'       => TicketmasterSourceIdentity::TRACK_NAMESPACE,
					'item_id'         => $item_id,
					'item_type'       => 'event',
					'state'           => TrackedItems::STATE_GENERATED,
					'source_revision' => hash( 'sha256', (string) wp_json_encode( $event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
				)
			);
			$events[] = $raw;
		}

		$unchanged = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( $events ) ) ) )
			->get_fetch_data( 1, $config, (string) $job_id );
		$this->assertCount( 0, $unchanged, 'Both tracked revision formats must suppress unchanged events.' );

		$events[1]['name'] = 'Updated Revision Transition Concert';
		$changed          = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( $events ) ) ) )
			->get_fetch_data( 1, $config, (string) $job_id );
		$this->assertCount( 1, $changed, 'A title change must not be suppressed by the legacy revision.' );
		$packet = $changed[0]->addTo( array() )[0];
		$this->assertSame( $events[1]['id'], $packet['metadata']['source_item_id'] );
		$this->failPacket( $packet, $job_id );
	}

	/**
	 * Hashes produced by the released mappers for one fixture event: the current
	 * and pre-#4514 code, each with and without source_url (#4092).
	 *
	 * Do not update these to make a test pass. Production rows hold hashes of
	 * these shapes, so a mismatch means the change re-imports every event.
	 *
	 * @return array<string,array{0:string[],1:string,2:array<string,string>}>
	 */
	public static function pinnedRevisions(): array {
		return array(
			'no performer, onsale' => array(
				array(),
				'onsale',
				array(
					'current'                       => '67e7052b2b4b2a2f6a668ecfc8298018bc320b1186ac3af41ef80fb00c5e6fb4',
					'performers with source_url'    => '17895ddb8f1d3cb63d8d8c86c78023a14dae16fdb37dcd705448bee1b65481de',
					'artist and lineup'             => '0ac3c942a654b88ec8bd10056be71984515220a08f8f361cc0ab5d9b8c63ad7f',
					'artist, lineup and source_url' => '290a342d883b9f01a045960b379725ffeda0ae81e2dcbfcda968f6583c433229',
				),
			),
			'no performer, postponed' => array(
				array(),
				'postponed',
				array(
					'current'                       => '1e9258605b06759664ce29fab9bb34a8737f1f83430cc3fd6bea8c988ef43c2c',
					'performers with source_url'    => 'd7bb5fd87afba759e9b65864cbd0840b28a99f2a33109821adae0424a82f6a5e',
					'artist and lineup'             => '81606dfd3ea959feb2c48a134bb2ed5619983f58ac6f8a8872f58bab5b773eea',
					'artist, lineup and source_url' => '1f0da18eb695f7188c244494be783fb8610a6033b76b88acfa411b40d591b32c',
				),
			),
			'single act, onsale' => array(
				array( 'Headliner' ),
				'onsale',
				array(
					'current'                       => '24eca15a8dd0ed248470f8d7ece7a2f9f53a7a2bb650dd0df70b6e365bccfb52',
					'performers with source_url'    => 'ec55ecf1b1b280cafa9e6bd7b06b812080bd61d2cdaa8888af3cfb678161c095',
					'artist and lineup'             => 'dd10b89ba8d2de7f742d3ff87c2a5e47b36375c13391df561fe0b8b7d9e2ba92',
					'artist, lineup and source_url' => '3ff416aaab0e9bddad87dcfcddcafde37d48bb5c2fe17cedd86ea4e52223cb86',
				),
			),
			'single act, postponed' => array(
				array( 'Headliner' ),
				'postponed',
				array(
					'current'                       => 'e5cee2456475b8dbeac0bd8a133bc304d128eb68d9afb50fab94a559750b64c0',
					'performers with source_url'    => '63dac7232c6b261aeff510337335d1296f41fae4f17c7ebb7ff3ba5b15b99552',
					'artist and lineup'             => '84ea563f33a91bbcb38f798cf276e16bb36c07b5f66a36d9cf6b421f5f798ae5',
					'artist, lineup and source_url' => '21cec604bcd29ac76953f91098ee329125e35df27ea39c8232d55ad494781fbb',
				),
			),
			'multi act, onsale' => array(
				array( 'Headliner', 'Opener' ),
				'onsale',
				array(
					'current'                       => '6acb35c50fa500d55abba4c46e8d7eaa4573f99f1f703b5c093464e2c6e7dcc7',
					'performers with source_url'    => '4d4fda4011222a9a5eaf7d6c8d8953e6565f24c0ad8ad69837df053492d33420',
					'artist and lineup'             => '125521f5b553996774ce7eea2bfaa37f31f60c4e41609120f134bd9e94ed2329',
					'artist, lineup and source_url' => '1ef2d5a9e10cbbdcedb1a0811248dd529954230a4deac0a1166908c09ee350e6',
				),
			),
			'multi act, postponed' => array(
				array( 'Headliner', 'Opener' ),
				'postponed',
				array(
					'current'                       => '4df8089d5a4823bc57fb9bb4986bf748a48bbe399fd61030409902acf3bcb640',
					'performers with source_url'    => '65f4493499fef00e8a21efe868bd30ba741526ccf693d31d124bebe9f1fc9023',
					'artist and lineup'             => '8a55188356f0bcd4d7e2dcec4b2f0e70e95656541db6d11644397885f82cde29',
					'artist, lineup and source_url' => 'c3d15c89a21706ed7de7cd66bfde02a6c3530ff526c41beefe6d6386edea58a4',
				),
			),
		);
	}

	/**
	 * @dataProvider pinnedRevisions
	 */
	public function test_pinned_revisions_are_stable( array $acts, string $status, array $hashes ): void {
		$event = $this->getProtectedMethod( 'map_ticketmaster_event' )->invoke( $this->handler, $this->pinnedEvent( $acts, $status ) );

		$this->assertSame( $hashes['current'], TicketmasterSourceIdentity::revision( $event ) );
		$this->assertEqualsCanonicalizing( array_values( array_diff_key( $hashes, array( 'current' => '' ) ) ), TicketmasterSourceIdentity::legacyRevisions( $event ) );
	}

	public function test_pinned_revisions_of_aliased_venue_are_stable(): void {
		$event = $this->getProtectedMethod( 'map_ticketmaster_event' )->invoke( $this->handler, $this->pinnedEvent( array( 'Headliner', 'Opener' ), 'postponed' ) );
		// VenueSourceAliases::canonicalize_event() appends these after the mapped fields.
		$event['venuePhone']        = '555-0100';
		$event['venueTicketingUrl'] = 'https://venue.example/tickets';
		$event['venueCapacity']     = '900';

		$this->assertSame( '3c6552bed3672182a067e16bc939cb6264850563a3e0907943b0740ad4ba7732', TicketmasterSourceIdentity::revision( $event ) );
		$this->assertContains( '319c7adb9032d6ae1df4984640dd3c0fa6a97e58e1fa4ab63c9f1a3186c5730f', TicketmasterSourceIdentity::legacyRevisions( $event ) );
	}

	/**
	 * @dataProvider pinnedRevisions
	 */
	public function test_every_stored_generation_skips_unchanged_and_admits_changed_events( array $acts, string $status, array $hashes ): void {
		$job_id  = $this->createJob( 'Ticketmaster stored generations' );
		$raw     = $this->pinnedEvent( $acts, $status );
		$changes = array_fill_keys( array( 'date', 'venue', 'price', 'performers' ), $raw );

		$changes['date']['dates']['start']['localDate']       = '2099-08-16';
		$changes['venue']['_embedded']['venues'][0]['name']   = 'Other Arena';
		$changes['price']['priceRanges'][0]['max']            = 60;
		$changes['performers']['_embedded']['attractions'][] = array( 'name' => 'Added Act' );

		foreach ( $hashes as $generation => $hash ) {
			$this->storeRevision( $raw['id'], $hash );
			$this->assertCount( 0, $this->fetchPinned( $raw, $job_id ), "Pre-cap check must skip: {$generation}." );

			foreach ( $changes as $field => $changed ) {
				$packets = $this->fetchPinned( $changed, $job_id );
				$this->assertCount( 1, $packets, "Changed {$field} must be processed over: {$generation}." );
				$packet = $packets[0]->addTo( array() )[0];
				$this->assertNotContains( $packet['metadata']['source_revision'], $hashes );
				$this->failPacket( $packet, $job_id );
			}
		}
	}

	/**
	 * @dataProvider pinnedRevisions
	 */
	public function test_claim_recheck_accepts_every_stored_generation( array $acts, string $status, array $hashes ): void {
		$job_id = $this->createJob( 'Ticketmaster claim recheck generations' );
		$raw    = $this->pinnedEvent( $acts, $status );

		foreach ( $hashes as $generation => $hash ) {
			$calls  = 0;
			$filter = function ( bool $skip, array $context ) use ( &$calls, $hash ): bool {
				++$calls;
				if ( 1 === $calls ) {
					// Another city commits the row between the pre-cap check and the claim.
					$this->storeRevision( $context['item_identifier'], $hash );
					return false;
				}
				return $skip;
			};
			add_filter( 'datamachine_should_reprocess_item', $filter, 10, 2 );
			try {
				$packets = $this->fetchPinned( $raw, $job_id );
			} finally {
				remove_filter( 'datamachine_should_reprocess_item', $filter, 10 );
			}

			$this->assertCount( 0, $packets, "Recheck under the claim must skip: {$generation}." );
			$this->assertSame( 2, $calls );
			$this->assertFalse( ( new ProcessedItems() )->has_active_claim( TicketmasterSourceIdentity::CLAIM_SCOPE, 'ticketmaster', $raw['id'] ) );
		}
	}

	private function fetchPinned( array $raw, int $job_id ): array {
		return ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $raw ) ) ) ) )
			->get_fetch_data( 1, $this->handlerConfig( '37.8,-122.2', 'pinned-revisions' ), (string) $job_id );
	}

	private function storeRevision( string $item_id, string $revision ): void {
		( new TrackedItems() )->upsert(
			array(
				'namespace'       => TicketmasterSourceIdentity::TRACK_NAMESPACE,
				'item_id'         => $item_id,
				'item_type'       => 'event',
				'state'           => TrackedItems::STATE_GENERATED,
				'source_revision' => $revision,
			)
		);
	}

	/** Raw Discovery API event behind the pinned hashes. Changing it invalidates them. */
	private function pinnedEvent( array $acts, string $status ): array {
		return array(
			'id'          => 'TM-pinned',
			'name'        => 'Pinned Revision Concert',
			'url'         => 'https://www.ticketmaster.com/event/TM-pinned',
			'info'        => 'Doors at 7',
			'dates'       => array(
				'status' => array( 'code' => $status ),
				'start'  => array(
					'localDate' => '2099-08-15',
					'localTime' => '20:00:00',
				),
			),
			'promoter'    => array( 'name' => 'Pinned Presents' ),
			'priceRanges' => array(
				array(
					'min'      => 25,
					'max'      => 40,
					'currency' => 'USD',
				),
			),
			'_embedded'   => array(
				'attractions' => array_map( static fn( string $name ): array => array( 'name' => $name ), $acts ),
				'venues'      => array(
					array(
						'id'         => 'KovZpinned',
						'name'       => 'Pinned Arena',
						'timezone'   => 'America/Los_Angeles',
						'address'    => array( 'line1' => '1 Music Way' ),
						'city'       => array( 'name' => 'Oakland' ),
						'state'      => array( 'stateCode' => 'CA' ),
						'postalCode' => '94601',
						'country'    => array( 'countryCode' => 'US' ),
						'location'   => array(
							'latitude'  => '37.8',
							'longitude' => '-122.2',
						),
					),
				),
			),
		);
	}

	public function test_mutable_future_event_revision_reaches_upsert(): void {
		$item_id = 'TM-mutable-' . uniqid();
		$initial = $this->ticketmasterEvent( $item_id, 'Initial Title' );
		$first   = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $initial ) ) ) ) )
			->get_fetch_data( 1, $this->handlerConfig( '37.7749,-122.4194', 'mutable-initial' ), '1201' );
		$this->assertCount( 1, $first );
		$this->completePacket( $first[0]->addTo( array() )[0], 1201 );

		$changed                                   = $initial;
		$changed['name']                           = 'Updated Title';
		$changed['url']                            = 'https://www.ticketmaster.com/event/' . $item_id . '-updated';
		$changed['dates']['start']['localDate']    = '2099-08-16';
		$changed['dates']['start']['localTime']    = '21:30:00';
		$changed['_embedded']['venues'][0]['name'] = 'Updated Arena';
		$changed['priceRanges'][0]                 = array(
			'min'      => 45,
			'max'      => 60,
			'currency' => 'USD',
		);
		$second                                    = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $changed ) ) ) ) )
			->get_fetch_data( 1, $this->handlerConfig( '37.8044,-122.2712', 'mutable-update' ), '1202' );

		$this->assertCount( 1, $second, 'A changed source revision must reach EventUpsert.' );
		$body = json_decode( $second[0]->addTo( array() )[0]['data']['body'], true );
		$this->assertSame( 'Updated Title', $body['event']['title'] );
		$this->assertSame( '2099-08-16', $body['event']['startDate'] );
		$this->assertSame( 'Updated Arena', $body['event']['venue'] );
		$this->assertSame( '$45.00 - $60.00', $body['event']['price'] );
		$this->failPacket( $second[0]->addTo( array() )[0], 1202 );
	}

	public function test_failure_after_identity_insertion_releases_claim_for_retry(): void {
		$item_id               = 'TM-retry-' . uniqid();
		$title                 = 'Interrupted Import ' . uniqid();
		$ticket_url            = 'https://www.ticketmaster.com/event/' . $item_id;
		$raw_event             = $this->ticketmasterEvent( $item_id, $title, $ticket_url );
		[ $post_id, $term_id ] = $this->seedImportedEvent( $title, $ticket_url );

		$first = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $raw_event ) ) ) ) )
			->get_fetch_data( 1, $this->handlerConfig( '37.7749,-122.4194', 'retry-first' ), '1301' );
		$this->assertCount( 1, $first, 'An identity-index row must not suppress source processing.' );
		$this->failPacket( $first[0]->addTo( array() )[0], 1301 );

		$retry = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $raw_event ) ) ) ) )
			->get_fetch_data( 1, $this->handlerConfig( '37.8044,-122.2712', 'retry-second' ), '1302' );
		$this->assertCount( 1, $retry, 'A failed child must not persist its source revision.' );
		$this->failPacket( $retry[0]->addTo( array() )[0], 1302 );

		wp_delete_post( $post_id, true );
		wp_delete_term( $term_id, 'venue' );
	}

	public function test_overflow_items_are_selected_on_later_runs(): void {
		$prefix = uniqid();
		$events = array(
			$this->ticketmasterEvent( 'TM-overflow-a-' . $prefix, 'Overflow A' ),
			$this->ticketmasterEvent( 'TM-overflow-b-' . $prefix, 'Overflow B' ),
		);

		$first = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( $events ) ) ) )
			->get_fetch_data( 1, $this->handlerConfig( '34.0522,-118.2437', 'overflow-first', 1 ), '1401' );
		$this->assertCount( 1, $first );
		$this->assertSame( 'TM-overflow-a-' . $prefix, $first[0]->addTo( array() )[0]['metadata']['source_item_id'] );
		$this->completePacket( $first[0]->addTo( array() )[0], 1401 );

		$second = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( $events ) ) ) )
			->get_fetch_data( 1, $this->handlerConfig( '34.0522,-118.2437', 'overflow-second', 1 ), '1402' );
		$this->assertCount( 1, $second );
		$this->assertSame( 'TM-overflow-b-' . $prefix, $second[0]->addTo( array() )[0]['metadata']['source_item_id'] );
		$this->failPacket( $second[0]->addTo( array() )[0], 1402 );
	}

	public function test_reprocess_policy_can_select_unchanged_revision(): void {
		$item_id   = 'TM-reprocess-' . uniqid();
		$raw_event = $this->ticketmasterEvent( $item_id, 'Reprocess Event' );
		$first     = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $raw_event ) ) ) ) )
			->get_fetch_data( 1, $this->handlerConfig( '40.7128,-74.0060', 'reprocess-first' ), '1501' );
		$this->completePacket( $first[0]->addTo( array() )[0], 1501 );

		$unchanged = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $raw_event ) ) ) ) )
			->get_fetch_data( 1, $this->handlerConfig( '40.7128,-74.0060', 'reprocess-default' ), '1502' );
		$this->assertCount( 0, $unchanged );

		$policy = static function ( bool $skip, array $context ): bool {
			return TicketmasterSourceIdentity::CLAIM_SCOPE === $context['flow_step_id'] ? false : $skip;
		};
		add_filter( 'datamachine_should_reprocess_item', $policy, 10, 2 );
		$reprocessed = ( new TicketmasterHandlerTestDouble( array( 0 => $this->ticketmasterPage( array( $raw_event ) ) ) ) )
			->get_fetch_data( 1, $this->handlerConfig( '40.7128,-74.0060', 'reprocess-policy' ), '1503' );
		remove_filter( 'datamachine_should_reprocess_item', $policy, 10 );

		$this->assertCount( 1, $reprocessed );
		$this->failPacket( $reprocessed[0]->addTo( array() )[0], 1503 );
	}

	public function test_ticketmaster_settings_expose_and_sanitize_fanout_bound(): void {
		$fields = TicketmasterSettings::get_fields();
		$this->assertSame( Ticketmaster::DEFAULT_MAX_ITEMS, $fields['max_items']['default'] );
		$this->assertSame( 25, TicketmasterSettings::sanitize( array( 'max_items' => 25 ) )['max_items'] );
		$this->assertSame( Ticketmaster::DEFAULT_MAX_ITEMS, TicketmasterSettings::sanitize( array( 'max_items' => 1000 ) )['max_items'] );
		$this->assertSame( Ticketmaster::DEFAULT_MAX_ITEMS, TicketmasterSettings::get_defaults()['max_items'] );
	}

	public function test_default_classification_searches_all_event_types(): void {
		$config  = TicketmasterSettings::get_defaults();
		$handler = new Ticketmaster();
		$method  = new \ReflectionMethod( $handler, 'build_search_params' );
		$params  = $method->invoke( $handler, $config, 'key', ExecutionContext::direct( 'ticketmaster' ) );

		$this->assertSame( '', $config['classification_type'] );
		$this->assertArrayNotHasKey( 'segmentName', $params );
	}

	public function test_attraction_ids_are_normalized(): void {
		$this->assertSame( 'K8vZ9171FAV,K8vZ9174G2V', Ticketmaster::normalize_attraction_ids( " K8vZ9171FAV,  K8vZ9174G2V\nK8vZ9171FAV, <b>x</b>, " ) );
		$this->assertSame( '', Ticketmaster::normalize_attraction_ids( '' ) );
		$this->assertSame( 'K8vZ9171FAV', TicketmasterSettings::sanitize( array( 'attraction_ids' => 'K8vZ9171FAV' ) )['attraction_ids'] );
		$this->assertArrayHasKey( 'attraction_ids', TicketmasterSettings::get_fields() );
		$this->assertSame( '', TicketmasterSettings::get_defaults()['attraction_ids'] );
	}

	public function test_artist_mode_sets_attraction_filter_and_skips_geo(): void {
		set_transient( 'data_machine_events_ticketmaster_classifications', array( 'music' => 'Music' ), HOUR_IN_SECONDS );
		$handler = new Ticketmaster();
		$method  = new \ReflectionMethod( $handler, 'build_search_params' );
		$context = ExecutionContext::direct( 'ticketmaster' );

		$artist = $method->invoke( $handler, array(
			'classification_type' => 'music',
			'location'            => '32.7765,-79.9311',
			'attraction_ids'      => 'K8vZ9171FAV, K8vZ9174G2V',
		), 'key', $context );
		$this->assertSame( 'Music', $artist['segmentName'] );
		$this->assertSame( 'K8vZ9171FAV,K8vZ9174G2V', $artist['attractionId'] );
		$this->assertArrayNotHasKey( 'geoPoint', $artist );
		$this->assertArrayNotHasKey( 'radius', $artist );

		$geo = $method->invoke( $handler, array(
			'classification_type' => 'music',
			'location'            => '32.7765,-79.9311',
		), 'key', $context );
		$this->assertArrayNotHasKey( 'attractionId', $geo );
		$this->assertArrayHasKey( 'geoPoint', $geo );
	}

	public function test_pre_ai_gate_allows_ticketmaster_revision_updates(): void {
		$engine = new EngineData(
			array(
				'source_type' => 'ticketmaster',
				'flow_config' => array(
					'upsert' => array( 'handler_slugs' => array( 'upsert_event' ) ),
				),
			),
			null
		);

		$this->assertNull( PreAIEventDedupGate::check( null, $engine, array(), 1601 ) );
	}

	public function test_map_event_handles_missing_venue() {
		$method = $this->getProtectedMethod( 'map_ticketmaster_event' );

		$api_event = array(
			'name'  => 'No Venue Event',
			'id'    => 'TM789',
			'dates' => array(
				'start' => array(
					'localDate' => '2099-04-01',
				),
			),
		);

		$result = $method->invoke( $this->handler, $api_event );

		$this->assertIsArray( $result );
		$this->assertEquals( 'No Venue Event', $result['title'] );
		$this->assertEquals( '', $result['venue'] ?? '' );
	}

	/**
	 * Issue #818: the Discovery API returns an Impact Radius affiliate
	 * wrapper (our API key is affiliate-linked). The handler must store the
	 * CANONICAL vendor URL — no affiliate ID may be frozen into post_content.
	 */
	public function test_map_event_stores_canonical_url_from_affiliate_wrapper() {
		$method    = $this->getProtectedMethod( 'map_ticketmaster_event' );
		$canonical = 'https://www.ticketmaster.com/event/Z7r9jZ1A7JFo-';

		$api_event        = $this->ticketmasterEvent( 'TM818', 'Canonical Storage Event' );
		$api_event['url'] = 'https://ticketmaster.evyy.net/c/1191134/264167/4272?u=' . rawurlencode( $canonical ) . '&utm_medium=affiliate';

		$result = $method->invoke( $this->handler, $api_event );

		$this->assertSame( $canonical, $result['ticketUrl'], 'Import must store the canonical vendor URL, not the affiliate wrapper.' );
		$this->assertStringNotContainsString( 'evyy.net', $result['ticketUrl'] );
	}

	public function test_map_event_keeps_already_canonical_url_unchanged() {
		$method    = $this->getProtectedMethod( 'map_ticketmaster_event' );
		$canonical = 'https://www.ticketmaster.com/event/123';

		$api_event        = $this->ticketmasterEvent( 'TM819', 'Already Canonical Event' );
		$api_event['url'] = $canonical;

		$result = $method->invoke( $this->handler, $api_event );

		$this->assertSame( $canonical, $result['ticketUrl'] );
	}

	/**
	 * A mangled wrapper (`u=httpswww...`, inner URL no longer valid) cannot
	 * be unwrapped — the safe fallback is storing the wrapper as-is (all
	 * read paths handle both shapes); unwrapping must not corrupt the URL.
	 */
	public function test_map_event_falls_back_to_wrapper_when_inner_url_is_mangled() {
		$method = $this->getProtectedMethod( 'map_ticketmaster_event' );
		$stored = 'https://ticketmaster.evyy.net/c/1191134/264167/4272?u=httpswww.ticketmaster.comeventZ7r9jZ1A7jv1d&utm_medium=affiliate';

		$api_event        = $this->ticketmasterEvent( 'TM820', 'Mangled Wrapper Event' );
		$api_event['url'] = $stored;

		$result = $method->invoke( $this->handler, $api_event );

		$this->assertSame( $stored, $result['ticketUrl'], 'Unrecoverable wrapper must be stored verbatim, not mangled further.' );
	}

	public function test_map_event_handles_price_ranges() {
		$method = $this->getProtectedMethod( 'map_ticketmaster_event' );

		$api_event = array(
			'name'        => 'Priced Event',
			'id'          => 'TM456',
			'priceRanges' => array(
				array(
					'min'      => 25.00,
					'max'      => 75.00,
					'currency' => 'USD',
				),
			),
			'dates'       => array(
				'start' => array(
					'localDate' => '2099-05-01',
				),
			),
		);

		$result = $method->invoke( $this->handler, $api_event );

		$this->assertIsArray( $result );
		$this->assertNotEmpty( $result['price'] ?? '' );
	}

	public function test_map_event_formats_price_correctly() {
		$method = $this->getProtectedMethod( 'map_ticketmaster_event' );

		$api_event = array(
			'name'        => 'Price Format Test',
			'id'          => 'TM789',
			'priceRanges' => array(
				array(
					'min'      => 50.00,
					'max'      => 50.00,
					'currency' => 'USD',
				),
			),
			'dates'       => array(
				'start' => array(
					'localDate' => '2099-06-01',
				),
			),
		);

		$result = $method->invoke( $this->handler, $api_event );

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'price', $result );
		$this->assertEquals( '$50.00', $result['price'] );
	}

	public function test_map_event_handles_missing_price() {
		$method = $this->getProtectedMethod( 'map_ticketmaster_event' );

		$api_event = array(
			'name'  => 'No Price Event',
			'id'    => 'TM999',
			'dates' => array(
				'start' => array(
					'localDate' => '2099-07-01',
				),
			),
		);

		$result = $method->invoke( $this->handler, $api_event );

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'price', $result );
		$this->assertEquals( '', $result['price'] );
	}

	public function test_is_rate_limited_detects_429_from_error_message() {
		$method = $this->getProtectedMethod( 'is_rate_limited' );

		$result = array(
			'success' => false,
			'error'   => 'Ticketmaster GET returned HTTP 429: {"fault":{"faultstring":"Spike arrest violation"}}',
		);

		$this->assertTrue( $method->invoke( $this->handler, $result ) );
	}

	public function test_is_rate_limited_detects_429_from_status_code() {
		$method = $this->getProtectedMethod( 'is_rate_limited' );

		$result = array(
			'success'     => false,
			'status_code' => 429,
			'error'       => 'throttled',
		);

		$this->assertTrue( $method->invoke( $this->handler, $result ) );
	}

	public function test_is_rate_limited_false_for_success() {
		$method = $this->getProtectedMethod( 'is_rate_limited' );

		$result = array(
			'success'     => true,
			'status_code' => 200,
			'data'        => '{}',
		);

		$this->assertFalse( $method->invoke( $this->handler, $result ) );
	}

	public function test_is_rate_limited_false_for_other_errors() {
		$method = $this->getProtectedMethod( 'is_rate_limited' );

		$result = array(
			'success' => false,
			'error'   => 'Ticketmaster GET returned HTTP 500: server error',
		);

		$this->assertFalse( $method->invoke( $this->handler, $result ) );
	}

	public function test_retry_after_seconds_parses_delta_seconds_header() {
		$method = $this->getProtectedMethod( 'retry_after_seconds' );

		$result = array(
			'success' => false,
			'headers' => array( 'Retry-After' => '5' ),
		);

		$this->assertSame( 5, $method->invoke( $this->handler, $result ) );
	}

	public function test_retry_after_seconds_is_case_insensitive() {
		$method = $this->getProtectedMethod( 'retry_after_seconds' );

		$result = array(
			'success' => false,
			'headers' => array( 'retry-after' => '3' ),
		);

		$this->assertSame( 3, $method->invoke( $this->handler, $result ) );
	}

	public function test_retry_after_seconds_null_when_absent() {
		$method = $this->getProtectedMethod( 'retry_after_seconds' );

		$result = array(
			'success' => false,
			'error'   => 'Ticketmaster GET returned HTTP 429: throttled',
		);

		$this->assertNull( $method->invoke( $this->handler, $result ) );
	}

	public function test_backoff_grows_exponentially_and_is_clamped() {
		$method = $this->getProtectedMethod( 'rate_limit_backoff_seconds' );

		$result = array(
			'success' => false,
			'error'   => 'Ticketmaster GET returned HTTP 429: throttled',
		);

		// Without a Retry-After header, delay grows with the attempt index and
		// is clamped to RATE_LIMIT_BACKOFF_MAX_SECONDS. Jitter adds 0 or 1s.
		$delay0 = $method->invoke( $this->handler, $result, 0 );
		$delay3 = $method->invoke( $this->handler, $result, 3 );

		$this->assertGreaterThanOrEqual( 1, $delay0 );
		$this->assertLessThanOrEqual( 8, $delay0 );
		$this->assertLessThanOrEqual( 8, $delay3 );
	}

	public function test_backoff_respects_retry_after_header() {
		$method = $this->getProtectedMethod( 'rate_limit_backoff_seconds' );

		$result = array(
			'success' => false,
			'headers' => array( 'Retry-After' => '4' ),
		);

		$this->assertSame( 4, $method->invoke( $this->handler, $result, 0 ) );
	}

	public function test_backoff_clamps_oversized_retry_after_header() {
		$method = $this->getProtectedMethod( 'rate_limit_backoff_seconds' );

		$result = array(
			'success' => false,
			'headers' => array( 'Retry-After' => '600' ),
		);

		$this->assertSame( 8, $method->invoke( $this->handler, $result, 0 ) );
	}

	private function getProtectedMethod( string $name ) {
		$reflection = new ReflectionClass( $this->handler );
		$method     = $reflection->getMethod( $name );
		$method->setAccessible( true );
		return $method;
	}

	public function test_register_junk_patterns_seeds_ticketmaster_defaults() {
		$result = $this->handler->register_junk_patterns( array(), 'ticketmaster' );

		$this->assertContains( 'CCPER-', $result['id'] );
		$this->assertContains( 'CCPER-', $result['title'] );
		$this->assertContains( 'Standalone Upsell', $result['title'] );
		$this->assertContains( 'Test Event', $result['title'] );
		$this->assertContains( 'Upcoming Event', $result['title_prefix_no_performer'] );
		$this->assertTrue( $result['honor_test_flag'] );
	}

	public function test_register_junk_patterns_ignores_other_sources() {
		$empty  = array(
			'id'    => array(),
			'title' => array(),
		);
		$result = $this->handler->register_junk_patterns( $empty, 'dice' );

		$this->assertSame( $empty, $result );
	}

	public function test_junk_patterns_exposed_via_filter() {
		$patterns = apply_filters( 'data_machine_events_junk_payload_patterns', array(), 'ticketmaster' );

		$this->assertNotEmpty( $patterns['id'] );
		$this->assertNotEmpty( $patterns['title'] );
		$this->assertNotEmpty( $patterns['title_prefix_no_performer'] );
	}

	public function test_is_junk_payload_drops_ccper_event() {
		$filter = new \DataMachineEvents\Steps\EventImport\JunkPayloadFilter();
		$this->assertTrue(
			$filter->is_junk(
				array(
					'source_id'        => 'CCPER-2756',
					'title'            => 'Upcoming Event CCPER-2756',
					'artist'           => '',
					'is_explicit_test' => false,
				),
				'ticketmaster'
			)
		);
	}

	public function test_is_junk_payload_drops_explicit_test_flag() {
		$filter = new \DataMachineEvents\Steps\EventImport\JunkPayloadFilter();
		$this->assertTrue(
			$filter->is_junk(
				array(
					'source_id'        => 'Z5xNormal',
					'title'            => 'Some Real Event',
					'artist'           => 'Real Artist',
					'is_explicit_test' => true,
				),
				'ticketmaster'
			)
		);
	}

	public function test_is_junk_payload_keeps_normal_event() {
		$filter = new \DataMachineEvents\Steps\EventImport\JunkPayloadFilter();
		$this->assertFalse(
			$filter->is_junk(
				array(
					'source_id'        => 'vvG1hZwAd_k-p',
					'title'            => 'Phish - Summer Tour 2026',
					'artist'           => 'Phish',
					'is_explicit_test' => false,
				),
				'ticketmaster'
			)
		);
	}

	public function test_artist_queries_chunk_normalized_ids_and_deduplicate_across_paginated_shards(): void {
		$ids                      = array_map( static fn( int $i ): string => sprintf( 'artist%03d', $i ), range( 1, 51 ) );
		$config                   = $this->handlerConfig( '32.7765,-79.9311', 'artist-shards' );
		$config['attraction_ids'] = implode( ', ', $ids ) . ',artist001,invalid!';
		$queries                  = array();
		$http                     = function ( $pre, $args, $url ) use ( &$queries ): array {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$queries[] = $query;
			$events    = array( $this->ticketmasterEvent( 'shared-shard-event', 'Shared Concert' ) );
			if ( 1 === (int) $query['page'] ) {
				$events[] = $this->ticketmasterEvent( 'event-' . explode( ',', $query['attractionId'] )[0], 'Unique Concert' );
			}
			return $this->ticketmasterHttpResponse( $events, (int) $query['page'], 2, 51 );
		};
		add_filter( 'pre_http_request', $http, 10, 3 );
		try {
			$packets = ( new TicketmasterHttpTestDouble() )->get_fetch_data( 1, $config, '1801' );
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
		}
		$this->assertCount( 4, $packets );
		$this->assertCount( 6, $queries );
		foreach ( array_chunk( $ids, Ticketmaster::ATTRACTION_IDS_PER_QUERY ) as $index => $chunk ) {
			foreach ( array( 0, 1 ) as $page ) {
				$query = $queries[ $index * 2 + $page ];
				$this->assertSame( implode( ',', $chunk ), $query['attractionId'] );
				$this->assertSame( (string) $page, $query['page'] );
				$this->assertSame( '50', $query['size'] );
				$this->assertSame( 'date,asc', $query['sort'] );
				$this->assertArrayNotHasKey( 'geoPoint', $query );
				$this->assertArrayNotHasKey( 'radius', $query );
			}
		}
	}

	public function test_artist_fanout_prefers_soonest_event_across_shards_and_drains_backlog(): void {
		$config                   = $this->handlerConfig( '32.7765,-79.9311', 'artist-order', 1 );
		$config['attraction_ids'] = implode( ',', array_map( static fn( int $i ): string => sprintf( 'artist%03d', $i ), range( 1, 26 ) ) );
		$http                     = function ( $pre, $args, $url ): array {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$is_later_shard                       = 'artist026' === $query['attractionId'];
			$event                                = $this->ticketmasterEvent( $is_later_shard ? 'soon-event' : 'distant-event', 'Tour Concert' );
			$event['dates']['start']['localDate'] = $is_later_shard ? '2099-01-01' : '2099-12-01';
			return $this->ticketmasterHttpResponse( array( $event ) );
		};
		add_filter( 'pre_http_request', $http, 10, 3 );
		try {
			$first = ( new TicketmasterHttpTestDouble() )->get_fetch_data( 1, $config, '1802' );
			$this->assertCount( 1, $first );
			$this->assertSame( 'soon-event', $first[0]->addTo( array() )[0]['metadata']['source_item_id'] );
			$this->completePacket( $first[0]->addTo( array() )[0], 1802 );
			$second = ( new TicketmasterHttpTestDouble() )->get_fetch_data( 1, $config, '1803' );
			$this->assertCount( 1, $second );
			$this->assertSame( 'distant-event', $second[0]->addTo( array() )[0]['metadata']['source_item_id'] );
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
		}
	}

	/** @dataProvider truncatedQueryModes */
	public function test_query_truncation_is_visible_and_geo_pagination_is_unchanged( bool $artist_mode ): void {
		$config           = $this->handlerConfig( '32.7765,-79.9311', 'truncated-query' );
		$config['radius'] = '75';
		if ( $artist_mode ) {
			$config['attraction_ids'] = 'artist001';
		}
		$queries  = array();
		$warnings = array();
		$http     = function ( $pre, $args, $url ) use ( &$queries ): array {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$queries[] = $query;
			return $this->ticketmasterHttpResponse( array( $this->ticketmasterEvent( 'truncated-event', 'Truncated Concert' ) ), (int) $query['page'], 22, 1067 );
		};
		$logger   = static function ( string $level, string $message, array $context ) use ( &$warnings ): void {
			if ( 'warning' === $level && false !== strpos( $message, 'pagination cap' ) ) {
				$warnings[] = $context;
			}
		};
		add_filter( 'pre_http_request', $http, 10, 3 );
		add_action( 'datamachine_log', $logger, 10, 3 );
		try {
			$packets = ( new TicketmasterHttpTestDouble() )->get_fetch_data( 1, $config, '1804' );
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
			remove_action( 'datamachine_log', $logger, 10 );
		}
		$this->assertCount( 1, $packets );
		$this->assertCount( 20, $queries );
		$this->assertSame( range( 0, 19 ), array_map( 'intval', array_column( $queries, 'page' ) ) );
		$this->assertCount( 1, $warnings );
		$this->assertSame( 1067, $warnings[0]['total_elements'] );
		$this->assertSame( 1000, $warnings[0]['reachable_count'] );
		foreach ( $queries as $query ) {
			$this->assertSame( '50', $query['size'] );
			$this->assertSame( 'date,asc', $query['sort'] );
			if ( ! $artist_mode ) {
				$this->assertArrayNotHasKey( 'attractionId', $query );
				// Discovery API geoPoint is a geohash since #3707.
				$this->assertSame( 'djz4mn', $query['geoPoint'] );
				$this->assertSame( '75', $query['radius'] );
				$this->assertSame( 'miles', $query['unit'] );
			}
		}
	}

	public static function truncatedQueryModes(): array {
		return array(
			// Geo mode splits over-cap queries into date windows instead (#4108);
			// see TicketmasterGeoWindowTest.
			'artist' => array( true ),
		);
	}

	private function ticketmasterHttpResponse( array $events, int $page = 0, int $total_pages = 1, int $total = 1 ): array {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'body'     => wp_json_encode(
				array(
					'_embedded' => array( 'events' => $events ),
					'page'      => array(
						'number'        => $page,
						'totalPages'    => $total_pages,
						'totalElements' => $total,
					),
				)
			),
		);
	}

	private function handlerConfig( string $location, string $flow_step_id, int $max_items = Ticketmaster::DEFAULT_MAX_ITEMS ): array {
		return array(
			'pipeline_id'         => 1,
			'flow_id'             => abs( crc32( $flow_step_id ) ),
			'flow_step_id'        => $flow_step_id,
			'classification_type' => 'music',
			'location'            => $location,
			'max_items'           => $max_items,
		);
	}

	private function completePacket( array $packet, int $job_id ): void {
		$this->assertTrue( StepLifecycleHandler::handleCompleted( $job_id, array( ProcessedItems::CLAIM_METADATA_KEY => $packet['metadata'][ ProcessedItems::CLAIM_METADATA_KEY ] ) ) );
	}

	private function failPacket( array $packet, int $job_id ): void {
		$this->assertTrue( StepLifecycleHandler::handleFailed( $job_id, array( ProcessedItems::CLAIM_METADATA_KEY => $packet['metadata'][ ProcessedItems::CLAIM_METADATA_KEY ] ) ) );
	}

	private function createJob( string $label, int $parent_job_id = 0, array $fixture = array() ): int {
		$job_id = ( new Jobs() )->create_job(
			array(
				'pipeline_id'   => $fixture['pipeline_id'] ?? 1,
				'flow_id'       => $fixture['flow_id'] ?? 1,
				'label'         => $label,
				'parent_job_id' => $parent_job_id,
				'user_id'       => $fixture['user_id'] ?? 0,
				'agent_id'      => $fixture['agent_id'] ?? null,
			)
		);
		$this->assertIsInt( $job_id );
		return $job_id;
	}

	private function createExecutionFixture( string $upsert_handler = 'upsert_event' ): array {
		datamachine_register_capabilities();
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		$agent_id    = ( new Agents() )->create_if_missing( 'ticketmaster-claims-' . uniqid(), 'Ticketmaster Claim Test Agent', $user_id );
		$pipeline_id = ( new Pipelines() )->create_pipeline(
			array(
				'pipeline_name'   => 'Ticketmaster Claim Lifecycle',
				'pipeline_config' => array(),
				'user_id'         => $user_id,
				'agent_id'        => $agent_id,
			)
		);
		$this->assertIsInt( $pipeline_id );
		$flow_id = ( new Flows() )->create_flow(
			array(
				'pipeline_id'       => $pipeline_id,
				'flow_name'         => 'Ticketmaster Claim Lifecycle Flow',
				'flow_config'       => array(),
				'scheduling_config' => array( 'enabled' => true ),
				'user_id'           => $user_id,
				'agent_id'          => $agent_id,
			)
		);
		$this->assertIsInt( $flow_id );

		$flow_config     = array(
			'source-step' => FlowStepConfigFactory::build(
				array(
					'flow_step_id'     => 'source-step',
					'pipeline_step_id' => 'pipeline-source',
					'step_type'        => 'event_import',
					'execution_order'  => 0,
					'pipeline_id'      => $pipeline_id,
					'flow_id'          => $flow_id,
					'handler_slugs'    => array( 'ticketmaster' ),
					'handler_configs'  => array( 'ticketmaster' => array() ),
				)
			),
			'ai-step'     => FlowStepConfigFactory::build(
				array(
					'flow_step_id'     => 'ai-step',
					'pipeline_step_id' => 'pipeline-ai',
					'step_type'        => 'ai',
					'execution_order'  => 1,
					'pipeline_id'      => $pipeline_id,
					'flow_id'          => $flow_id,
					'queue_mode'       => 'static',
					'prompt_queue'     => array(
						array(
							'prompt'   => 'Call upsert_event exactly once.',
							'added_at' => gmdate( 'c' ),
						),
					),
				)
			),
			'upsert-step' => FlowStepConfigFactory::build(
				array(
					'flow_step_id'     => 'upsert-step',
					'pipeline_step_id' => 'pipeline-upsert',
					'step_type'        => 'upsert',
					'execution_order'  => 2,
					'pipeline_id'      => $pipeline_id,
					'flow_id'          => $flow_id,
					'handler_slugs'    => array( $upsert_handler ),
					'handler_configs'  => array( $upsert_handler => array() ),
				)
			),
		);
		$pipeline_config = array(
			'pipeline-ai' => array( 'system_prompt' => 'Create the supplied event through the required upsert tool.' ),
		);
		$this->assertTrue( ( new Pipelines() )->update_pipeline( $pipeline_id, array( 'pipeline_config' => $pipeline_config ) ) );
		$this->assertTrue( ( new Flows() )->update_flow( $flow_id, array( 'flow_config' => $flow_config ) ) );
		HandlerAbilities::clearCache();
		ToolManager::clearCache();

		return compact( 'user_id', 'agent_id', 'pipeline_id', 'flow_id', 'flow_config', 'pipeline_config' );
	}

	private function executionEngine( int $job_id, array $fixture ): array {
		return array(
			'job'             => array(
				'job_id'      => $job_id,
				'flow_id'     => $fixture['flow_id'],
				'pipeline_id' => $fixture['pipeline_id'],
				'user_id'     => $fixture['user_id'],
				'agent_id'    => $fixture['agent_id'],
			),
			'flow_config'     => $fixture['flow_config'],
			'pipeline_config' => $fixture['pipeline_config'],
		);
	}

	private function routeSourcePackets( int $job_id, array $fixture, array $packets ): array {
		$engine = datamachine_get_engine_data( $job_id );
		$route  = new \ReflectionMethod( ExecuteStepAbility::class, 'routeAfterExecution' );
		return $route->invoke(
			new ExecuteStepAbility(),
			$job_id,
			'source-step',
			$fixture['flow_id'],
			$fixture['flow_config']['source-step'],
			'event_import',
			'',
			$packets,
			array(
				'job_id' => $job_id,
				'engine' => new EngineData( $engine, $job_id ),
			),
			true,
			null
		);
	}

	private function ticketmasterEvent( string $id, string $title, string $ticket_url = '' ): array {
		return array(
			'id'        => $id,
			'name'      => $title,
			'url'       => '' !== $ticket_url ? $ticket_url : 'https://www.ticketmaster.com/event/' . rawurlencode( $id ),
			'dates'     => array(
				'status' => array( 'code' => 'onsale' ),
				'start'  => array(
					'localDate' => '2099-08-15',
					'localTime' => '20:00:00',
				),
			),
			'_embedded' => array(
				'venues' => array(
					array(
						'name'     => 'Overlap Arena',
						'timezone' => 'America/Los_Angeles',
						'address'  => array( 'line1' => '1 Music Way' ),
						'city'     => array( 'name' => 'Oakland' ),
						'state'    => array( 'stateCode' => 'CA' ),
					),
				),
			),
		);
	}

	private function ticketmasterPage( array $events, int $number = 0, int $total_pages = 1 ): array {
		return array(
			'events' => $events,
			'page'   => array(
				'number'     => $number,
				'totalPages' => $total_pages,
			),
		);
	}

	private function ensureEventIdentityTables(): void {
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
	}

	private function seedImportedEvent( string $title, string $ticket_url ): array {
		$term = wp_insert_term( 'Overlap Arena ' . uniqid(), 'venue' );
		$this->assertNotWPError( $term );
		$term_id = (int) $term['term_id'];
		update_term_meta( $term_id, '_venue_address', '1 Music Way' );
		update_term_meta( $term_id, '_venue_city', 'Oakland' );

		$post_id = wp_insert_post(
			array(
				'post_title'  => $title,
				'post_type'   => Event_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$this->assertGreaterThan( 0, $post_id );
		wp_set_object_terms( $post_id, array( $term_id ), 'venue' );
		update_post_meta( $post_id, \DataMachineEvents\Core\EVENT_TICKET_URL_META_KEY, $ticket_url );
		EventDatesTable::upsert( $post_id, '2099-08-15 20:00:00' );

		return array( $post_id, $term_id );
	}
}

class TicketmasterHandlerTestDouble extends Ticketmaster {

	private array $pages;

	public function __construct( array $pages ) {
		$this->pages = $pages;
		parent::__construct();
	}

	protected function getAuthProvider( string $provider_key ): ?object {
		$provider_key;
		return new class() {
			public function get_account(): array {
				return array( 'api_key' => 'test-key' );
			}
		};
	}

	protected function fetch_events( array $params, ExecutionContext $context ): array {
		$context;
		return $this->pages[ (int) ( $params['page'] ?? 0 ) ] ?? array(
			'events' => array(),
			'page'   => array(
				'number'     => (int) ( $params['page'] ?? 0 ),
				'totalPages' => 0,
			),
		);
	}
}

/** Use real HTTP pagination with only credentials stubbed. */
class TicketmasterHttpTestDouble extends Ticketmaster {

	protected function getAuthProvider( string $provider_key ): ?object {
		return new class() {
			public function get_account(): array {
				return array( 'api_key' => 'test-key' );
			}
		};
	}
}

class TicketmasterClaimTestUpsertHandler {
}

class TicketmasterClaimTestUpsertTool {

	public function handle( array $parameters, array $tool_def ): array {
		$tool_def;
		return array(
			'success' => true,
			'data'    => array(
				'description' => (string) ( $parameters['description'] ?? '' ),
			),
		);
	}
}
