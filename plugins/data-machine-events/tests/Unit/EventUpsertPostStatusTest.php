<?php
/**
 * Event-specific visibility policy at the core upsert boundary.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\EngineData;
use DataMachine\Core\ExecutionContext;
use DataMachine\Core\Steps\Fetch\Handlers\FetchHandler;
use DataMachine\Core\WordPress\PostTracking;
use DataMachineEvents\Core\DuplicateDetection\EventMergeHelper;
use DataMachineEvents\Core\DuplicateDetection\PreAIEventDedupGate;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventImportDraft;
use DataMachineEvents\Core\EventOwnership;

require_once __DIR__ . '/EventUpsertTestCase.php';

/**
 * Regression coverage for overlapping flows with different status settings.
 */
class EventUpsertPostStatusTest extends EventUpsertTestCase {

	/**
	 * Build a future event fixture.
	 *
	 * @return array Event parameters.
	 */
	private function event(): array {
		return array(
			'title'     => 'Visibility Policy Concert',
			'venue'     => 'Visibility Policy Hall',
			'startDate' => ( new \DateTimeImmutable( '+4 days', wp_timezone() ) )->format( 'Y-m-d' ),
			'startTime' => '20:00',
		);
	}

	/**
	 * Draft flows must retain the status of visible events.
	 *
	 * @param string $status Existing visibility.
	 * @dataProvider protected_statuses
	 */
	public function test_draft_flow_preserves_existing_visibility( string $status ): void {
		$event   = $this->event();
		$created = $this->invoke_upsert( $event, array( 'post_status' => $status ) );
		$this->assertTrue( $created['success'], wp_json_encode( $created ) );
		$post_id = (int) $created['data']['post_id'];
		$this->assertSame( $status, get_post_status( $post_id ) );

		// Match through duplicate detection, as overlapping import flows do.
		$event['description'] = 'Updated by a draft-configured flow.';
		$result               = $this->invoke_upsert( $event, array( 'post_status' => 'draft' ) );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( $post_id, (int) $result['data']['post_id'] );
		$this->assertSame( $status, get_post_status( $post_id ) );
		$this->assertStringContainsString( $event['description'], get_post_field( 'post_content', $post_id ) );
	}

	/**
	 * Existing visible statuses.
	 *
	 * @return array Status test cases.
	 */
	public static function protected_statuses(): array {
		return array(
			'published' => array( 'publish' ),
			'private'   => array( 'private' ),
		);
	}

	/**
	 * Scheduled events retain their status at the persistence boundary.
	 */
	public function test_draft_flow_preserves_scheduled_status_at_boundary(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_type'     => \DataMachineEvents\Core\Event_Post_Type::POST_TYPE,
				'post_status'   => 'future',
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ),
			)
		);
		$this->assertSame( 'future', get_post_status( $post_id ) );
		$context = null;
		add_filter(
			'datamachine_events_before_event_upsert_persistence',
			static function ( $preflight, $resolved ) use ( &$context ) {
				$context = $resolved;
				return false;
			},
			10,
			2
		);
		$event             = $this->event();
		$event['event_id'] = $post_id;
		$this->invoke_upsert( $event, array( 'post_status' => 'draft' ) );

		$this->assertIsArray( $context );
		$this->assertSame( $post_id, $context['existing_post_id'] );
		$this->assertSame( 'future', $context['post_status'] );
	}

	/**
	 * Configured status applies to creates.
	 */
	public function test_draft_flow_creates_draft(): void {
		$result = $this->invoke_upsert( $this->event(), array( 'post_status' => 'draft' ) );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( 'created', $result['data']['action'] );
		$this->assertSame( 'draft', get_post_status( $result['data']['post_id'] ) );
	}

	/**
	 * Legacy drafts lack proof that the importer can republish them.
	 */
	public function test_publish_flow_preserves_unmarked_draft(): void {
		$event   = $this->event();
		$created = $this->invoke_upsert( $event, array( 'post_status' => 'draft' ) );
		$this->assertTrue( $created['success'], wp_json_encode( $created ) );
		$post_id           = (int) $created['data']['post_id'];
		$event['event_id'] = $post_id;

		$result = $this->invoke_upsert( $event, array( 'post_status' => 'publish' ) );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( $post_id, (int) $result['data']['post_id'] );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
	}

	public function test_processed_occurrence_reaches_gate_and_is_published_once(): void {
		$event   = $this->listedEvent();
		$post_id = $this->createImportDraft( $event );
		$job_id  = 4701;
		$engine  = $this->replayEngine( $event );
		wp_cache_set( $job_id, $engine->all(), 'datamachine_engine_data' );
		$history = new ProcessedItems();
		$history->create_table();
		$this->assertTrue( $history->add_processed_item( 'fetch-4701', $event['source_type'], $event['item_identifier'], $job_id ) );
		$config  = array(
			'flow_id'      => 29,
			'pipeline_id'  => 1,
			'flow_step_id' => 'fetch-4701',
		);
		$context = ExecutionContext::fromConfig( $config, (string) $job_id, $event['source_type'] );
		$fetch   = new class( $event ) extends FetchHandler {
			protected string $handler_type = 'universal_web_scraper';

			public function __construct( private array $event ) {}

			protected function executeFetch( array $config, ExecutionContext $context ): array {
				return array(
					'title'    => $this->event['title'],
					'content'  => 'Currently listed by the venue.',
					'metadata' => array( 'item_identifier' => $this->event['item_identifier'] ),
				);
			}
		};

		$this->assertTrue( $context->classifySourceItems( array( $event['item_identifier'] ) )['classifications'][0]['reprocess_eligible'] );
		$packets = $fetch->get_fetch_data( 1, $config, (string) $job_id );
		$this->assertCount( 1, $packets );
		$this->assertSame( array(), $fetch->get_fetch_data( 1, $config, (string) $job_id ) );
		$content = get_post_field( 'post_content', $post_id );
		$first   = PreAIEventDedupGate::check( null, $engine, array(), $job_id );
		$this->assertTrue( $first['skip'] );
		$this->assertStringContainsString( 'published import draft', $first['reason'] );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( 'publish', EventDatesTable::get( $post_id )->post_status );
		$this->assertNotEmpty( get_post_field( 'post_name', $post_id ) );
		$this->assertSame( $content, get_post_field( 'post_content', $post_id ) );
		$this->assertSame( 1, $this->countEventsWithTitle( $event['title'] ) );

		$this->assertFalse( metadata_exists( 'post', $post_id, EventImportDraft::META_KEY ) );
		$history->add_processed_item( 'fetch-4701', $event['source_type'], $event['item_identifier'], $job_id );
		$this->assertTrue( $context->isItemProcessed( $event['item_identifier'] ) );
		$second = PreAIEventDedupGate::check( null, $engine, array(), $job_id );
		$this->assertTrue( $second['skip'] );
		$this->assertStringContainsString( 'event already exists', $second['reason'] );
		wp_cache_delete( $job_id, 'datamachine_engine_data' );
	}

	public function test_explicit_deferral_waits_until_the_source_relists_the_event(): void {
		$event   = $this->listedEvent();
		$created = $this->invoke_upsert( $event );
		$this->assertTrue( $created['success'], wp_json_encode( $created ) );
		$post_id = (int) $created['data']['post_id'];
		update_post_meta( $post_id, PostTracking::FLOW_ID_META_KEY, 29 );

		$this->assertTrue( EventImportDraft::defer( $post_id ) );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertFalse( EventImportDraft::defer( $post_id ) );

		$other_listing = array_replace( $event, array( 'item_identifier' => 'another-show' ) );
		PreAIEventDedupGate::check( null, $this->replayEngine( $other_listing ), array(), 4701 );
		$this->assertSame( 'draft', get_post_status( $post_id ) );

		PreAIEventDedupGate::check( null, $this->replayEngine( $event ), array(), 4701 );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
	}

	/** @dataProvider protectedDrafts */
	public function test_protected_import_draft_stays_hidden( string $protection ): void {
		$event   = $this->listedEvent();
		$post_id = $this->createImportDraft( $event );
		$status  = 'publish';
		switch ( $protection ) {
			case 'human':
				EventOwnership::markHumanOwned( $post_id, get_current_user_id() );
				break;
			case 'edited':
				wp_update_post(
					array(
						'ID'           => $post_id,
						'post_excerpt' => 'Editor notes',
					)
				);
				$this->assertFalse( metadata_exists( 'post', $post_id, EventImportDraft::META_KEY ) );
				break;
			case 'merged':
				update_post_meta( $post_id, EventMergeHelper::MERGED_INTO_META_KEY, 67890 );
				break;
			case 'cancelled':
				$event['eventStatus'] = 'EventCancelled';
				break;
			case 'published rival':
				$rival = wp_insert_post(
					array(
						'post_type'   => get_post_type( $post_id ),
						'post_title'  => $event['title'],
						'post_status' => 'publish',
					)
				);
				wp_set_object_terms( $rival, wp_get_object_terms( $post_id, 'venue', array( 'fields' => 'ids' ) ), 'venue' );
				EventDatesTable::upsert( $rival, EventDatesTable::get( $post_id )->start_datetime );
				break;
			case 'draft flow':
				$status = 'draft';
				break;
		}

		PreAIEventDedupGate::check( null, $this->replayEngine( $event, $status ), array(), 4701 );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
	}

	public static function protectedDrafts(): array {
		return array_map( static fn( string $protection ): array => array( $protection ), array( 'human', 'edited', 'merged', 'cancelled', 'draft flow', 'published rival' ) );
	}

	private function listedEvent(): array {
		return $this->event() + array(
			'source_type'     => 'universal_web_scraper',
			'item_identifier' => 'weekly-show-' . wp_generate_uuid4(),
			'job'             => array( 'flow_id' => 29 ),
		);
	}

	private function createImportDraft( array $event ): int {
		$created = $this->invoke_upsert( $event, array( 'post_status' => 'draft' ) );
		$this->assertTrue( $created['success'], wp_json_encode( $created ) );
		$post_id = (int) $created['data']['post_id'];
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertTrue( metadata_exists( 'post', $post_id, EventImportDraft::META_KEY ) );
		return $post_id;
	}

	private function replayEngine( array $event, string $status = 'publish' ): EngineData {
		return new EngineData(
			$event + array(
				'flow_config' => array(
					'upsert' => array(
						'handler_slugs'   => array( 'upsert_event' ),
						'handler_configs' => array( 'upsert_event' => array( 'post_status' => $status ) ),
					),
				),
			),
			null
		);
	}

	/**
	 * Ordinary trash retains the configured restoration behavior.
	 */
	public function test_draft_flow_restores_ordinary_trash_as_draft(): void {
		$event   = $this->event();
		$created = $this->invoke_upsert( $event );
		$this->assertTrue( $created['success'], wp_json_encode( $created ) );
		$post_id = (int) $created['data']['post_id'];
		wp_trash_post( $post_id );
		$event['event_id'] = $post_id;

		$result = $this->invoke_upsert( $event, array( 'post_status' => 'draft' ) );

		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		$this->assertSame( $post_id, (int) $result['data']['post_id'] );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
	}
}
