<?php
/**
 * Event source identity compatibility tests.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Venue_Taxonomy;
use DataMachineEvents\Utilities\EventIdentifierGenerator;
use DataMachineEvents\Utilities\EventSourceIdentity;
use WP_UnitTestCase;

class EventSourceIdentityTest extends WP_UnitTestCase {

	private string $flow_step_id;
	private string $source_type = 'universal_web_scraper';
	private array $post_ids = array();
	private array $term_ids = array();

	public function setUp(): void {
		parent::setUp();

		$this->flow_step_id = 'identity-transition-' . wp_generate_uuid4();
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			Venue_Taxonomy::register();
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		( new ProcessedItems() )->create_table();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tearDown(): void {
		global $wpdb;

		foreach ( $this->post_ids as $post_id ) {
			$wpdb->delete( EventDatesTable::table_name(), array( 'post_id' => $post_id ), array( '%d' ) );
			wp_delete_post( $post_id, true );
		}
		foreach ( $this->term_ids as $term_id ) {
			wp_delete_term( $term_id, 'venue' );
		}
		$wpdb->delete( $wpdb->prefix . ProcessedItems::TABLE_NAME, array( 'flow_step_id' => $this->flow_step_id ), array( '%s' ) );
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	public function test_processed_legacy_hash_advances_when_canonical_event_is_missing(): void {
		$event      = $this->event();
		$current    = $this->currentIdentifier( $event );
		$legacy     = EventIdentifierGenerator::generateLegacy( $event['title'], $event['startDate'], $event['venue'] );
		$context    = $this->context();
		$repository = new ProcessedItems();

		$repository->add_processed_item( $this->flow_step_id, $this->source_type, $legacy, 1001 );
		$resolved = EventSourceIdentity::resolve( $event, $context );

		$this->assertSame( $current, $resolved['item_identifier'], 'Missing canonical events must escape the old date-only processed hash.' );
		$this->assertFalse( $repository->has_item_been_processed( $this->flow_step_id, $this->source_type, $current ), 'Identity resolution must never mark the new hash before successful ingestion.' );

		$repository->add_processed_item( $this->flow_step_id, $this->source_type, $current, 1002 );
		$state = $context->classifySourceItems( array( $current ) );
		$this->assertFalse( $state['classifications'][0]['selected'], 'A successfully migrated current hash must not replay again.' );
	}

	public function test_processed_legacy_hash_does_not_replay_existing_canonical_event(): void {
		$event      = $this->event();
		$legacy     = EventIdentifierGenerator::generateLegacy( $event['title'], $event['startDate'], $event['venue'] );
		$context    = $this->context();
		$repository = new ProcessedItems();

		$this->seedCanonicalEvent( $event );
		$repository->add_processed_item( $this->flow_step_id, $this->source_type, $legacy, 2001 );
		$resolved = EventSourceIdentity::resolve( $event, $context );

		$this->assertSame( $legacy, $resolved['item_identifier'], 'Existing canonical events must retain the processed legacy identity during transition.' );
		$state = $context->classifySourceItems( array( $resolved['item_identifier'] ) );
		$this->assertFalse( $state['classifications'][0]['selected'], 'The retained legacy identity must be filtered instead of replaying an existing event.' );
	}

	public function test_late_show_advances_when_early_show_owns_legacy_hash(): void {
		$early      = $this->event();
		$late       = $early;
		$late['startTime'] = '21:30';
		$current    = $this->currentIdentifier( $late );
		$legacy     = EventIdentifierGenerator::generateLegacy( $late['title'], $late['startDate'], $late['venue'] );
		$context    = $this->context();
		$repository = new ProcessedItems();

		$this->seedCanonicalEvent( $early );
		$repository->add_processed_item( $this->flow_step_id, $this->source_type, $legacy, 3001 );
		$resolved = EventSourceIdentity::resolve( $late, $context );

		$this->assertSame( $current, $resolved['item_identifier'], 'A canonical early show must not strand a distinct late show behind their shared legacy date-only hash.' );
		$this->assertFalse( $repository->has_item_been_processed( $this->flow_step_id, $this->source_type, $current ) );
	}

	/**
	 * #796 design decision: ICS occurrence identities (UID::RECURRENCE-ID)
	 * deliberately do NOT participate in item identity.
	 *
	 * Item identity must stay keyed on mutable content so an edited
	 * occurrence arrives as a NEW fetch item. A stable occurrence identity
	 * would instead freeze repeat edits at fetch: once the occurrence is
	 * processed, every later edit of the same occurrence (same UID, same
	 * RECURRENCE-ID, new title) resolves to the already-processed identifier
	 * and is skipped before the dedup gate or upsert ever sees it.
	 *
	 * Changed revisions are instead let through by PreAIEventDedupGate, so
	 * resolve() must ignore occurrenceIdentity entirely.
	 */
	public function test_occurrence_identity_does_not_change_item_identity(): void {
		$event = $this->event();
		$event['uid']                = 'weekly-series-uid';
		$event['recurrenceId']       = '20260909T210000Z';
		$event['occurrenceIdentity'] = 'weekly-series-uid::20260909T210000Z';

		$context = $this->context();
		$plain   = EventSourceIdentity::resolve( $this->event(), $context );
		$with    = EventSourceIdentity::resolve( $event, $context );

		$this->assertSame( $plain, $with, 'occurrenceIdentity must not alter identity resolution.' );
		$this->assertSame(
			$this->currentIdentifier( $event ),
			$with['item_identifier'],
			'Item identity must stay keyed on content so edited occurrences re-enter the pipeline.'
		);
	}

	public function test_stable_id_survives_title_and_time_edits(): void {
		$event                   = $this->event();
		$event['source_item_id'] = 'provider-123';
		$first                   = EventSourceIdentity::resolve( $event, $this->context() );
		$event['title']          = 'A completely different title';
		$event['startTime']      = '23:00';
		$edited                  = EventSourceIdentity::resolve( $event, $this->context() );

		$this->assertSame( 'provider-123', $first['item_identifier'] );
		$this->assertSame( $first['item_identifier'], $edited['item_identifier'] );
		$this->assertNotSame( $first['event_identifier'], $edited['event_identifier'] );
	}

	public function test_processed_content_identity_links_stable_identity_to_canonical_post(): void {
		$event   = $this->event();
		$current = $this->currentIdentifier( $event );
		$this->seedCanonicalEvent( $event );
		$post_id = $this->post_ids[0];
		( new ProcessedItems() )->add_processed_item( $this->flow_step_id, $this->source_type, $current, 4001 );
		$event['source_item_id'] = 'provider-migration';

		$resolved = EventSourceIdentity::resolve( $event, $this->context() );
		$this->assertSame( 'provider-migration', $resolved['item_identifier'] );
		$stable = \DataMachineEvents\Core\DuplicateDetection\EventIdentity::sourceIdentity(
			array(
				'source'    => $this->source_type,
				'source_id' => $resolved['item_identifier'],
			),
			new \DataMachine\Core\EngineData( $event, 0 )
		);
		$this->assertTrue( \DataMachineEvents\Core\EventOwnership::linksSourceIdentity( $post_id, $stable ) );

		$event['title']     = 'Renamed beyond recognition';
		$event['startTime'] = '23:00';
		$identity = \DataMachineEvents\Core\DuplicateDetection\EventIdentity::resolve(
			array(
				'title'     => $event['title'],
				'source'    => $this->source_type,
				'source_id' => $resolved['item_identifier'],
			),
			new \DataMachine\Core\EngineData( $event, 0 )
		);
		$this->assertSame( $post_id, $identity['post_id'] );
		$this->assertSame( 'source_identity', $identity['strategy'] );
	}

	public function test_processed_content_without_canonical_event_advances_to_stable_id(): void {
		$event = $this->event();
		( new ProcessedItems() )->add_processed_item( $this->flow_step_id, $this->source_type, $this->currentIdentifier( $event ), 4002 );
		$event['source_item_id'] = 'missing-canonical';
		$resolved = EventSourceIdentity::resolve( $event, $this->context() );
		$this->assertSame( 'missing-canonical', $resolved['item_identifier'] );
		$this->assertFalse( ( new ProcessedItems() )->has_item_been_processed( $this->flow_step_id, $this->source_type, 'missing-canonical' ) );
	}

	/**
	 * #4117: fetch-phase source identity runs for every raw provider event,
	 * so resolving an unclaimed stable ID must only check the source claim and
	 * never pay for venue identity resolution (alias, address, proximity, name).
	 */
	public function test_unclaimed_stable_id_does_not_resolve_venue_identity(): void {
		$event                   = $this->event();
		$event['source_item_id'] = 'provider-unclaimed';
		$event['venueAddress']   = '1977 Maybank Hwy';
		$event['venueCity']      = 'Charleston';
		$event['venueState']     = 'SC';

		$probe    = $this->watchVenueResolution();
		$resolved = EventSourceIdentity::resolve( $event, $this->context() );
		$counts   = $probe();

		$this->assertSame( 'provider-unclaimed', $resolved['item_identifier'] );
		$this->assertSame( 0, $counts['venue_queries'], 'Fetch-phase source identity must not run venue lookup queries.' );
		$this->assertSame( 0, $counts['name_normalizations'], 'Fetch-phase source identity must not reach venue name resolution.' );
		$this->assertGreaterThan( 0, $counts['source_claim_queries'], 'The source claim must still be checked for unclaimed stable IDs.' );
	}

	public function test_processed_stable_id_returns_early_without_identity_lookups(): void {
		$event                   = $this->event();
		$event['source_item_id'] = 'provider-processed';
		( new ProcessedItems() )->add_processed_item( $this->flow_step_id, $this->source_type, 'provider-processed', 5001 );

		$probe    = $this->watchVenueResolution();
		$resolved = EventSourceIdentity::resolve( $event, $this->context() );
		$counts   = $probe();

		$this->assertSame( 'provider-processed', $resolved['item_identifier'] );
		$this->assertSame( 0, $counts['venue_queries'] );
		$this->assertSame( 0, $counts['name_normalizations'] );
		$this->assertSame( 0, $counts['source_claim_queries'], 'Processed stable IDs need no canonical lookup.' );
	}

	public function test_stable_id_claim_still_resolves_without_venue_resolution(): void {
		$event                   = $this->event();
		$event['source_item_id'] = 'provider-claimed';
		$this->seedCanonicalEvent( $event );
		$post_id  = $this->post_ids[0];
		$identity = \DataMachineEvents\Core\DuplicateDetection\EventIdentity::sourceIdentity(
			array(
				'source'    => $this->source_type,
				'source_id' => 'provider-claimed',
			),
			new \DataMachine\Core\EngineData( $event, 0 )
		);
		update_post_meta( $post_id, \DataMachineEvents\Steps\Upsert\Events\EventUpsert::SOURCE_IDENTITY_META_KEY, $identity );

		$claim = \DataMachineEvents\Core\DuplicateDetection\EventIdentity::sourceClaim( $identity );
		$this->assertSame( $post_id, $claim['post_id'] );
		$this->assertSame( 'source_identity', $claim['strategy'] );

		$probe    = $this->watchVenueResolution();
		$resolved = EventSourceIdentity::resolve( $event, $this->context() );
		$counts   = $probe();

		$this->assertSame( 'provider-claimed', $resolved['item_identifier'] );
		$this->assertSame( 0, $counts['venue_queries'] );
		$this->assertSame( 0, $counts['name_normalizations'] );
	}

	/**
	 * Count venue identity work until the returned closure is called.
	 *
	 * @return callable(): array{venue_queries:int, name_normalizations:int, source_claim_queries:int}
	 */
	private function watchVenueResolution(): callable {
		$counts = array(
			'venue_queries'        => 0,
			'name_normalizations'  => 0,
			'source_claim_queries' => 0,
		);

		$query = static function ( $sql ) use ( &$counts ) {
			if ( false !== strpos( $sql, "'venue'" ) || false !== strpos( $sql, '_venue_' ) ) {
				++$counts['venue_queries'];
			}
			if ( false !== strpos( $sql, \DataMachineEvents\Steps\Upsert\Events\EventUpsert::SOURCE_IDENTITY_META_KEY ) ) {
				++$counts['source_claim_queries'];
			}
			return $sql;
		};
		$normalize = static function ( $name ) use ( &$counts ) {
			++$counts['name_normalizations'];
			return $name;
		};

		wp_cache_flush();
		add_filter( 'query', $query );
		add_filter( 'data_machine_events_normalize_venue_name', $normalize );

		return static function () use ( &$counts, $query, $normalize ): array {
			remove_filter( 'query', $query );
			remove_filter( 'data_machine_events_normalize_venue_name', $normalize );
			return $counts;
		};
	}

	private function event(): array {
		return array(
			'title'         => 'Motown Throwdown ' . $this->flow_step_id,
			'startDate'     => '2026-04-26',
			'startTime'     => '13:30',
			'venue'         => 'Charleston Pour House ' . $this->flow_step_id,
			'venueTimezone' => 'America/New_York',
		);
	}

	private function context(): ExecutionContext {
		return ExecutionContext::fromFlow( 219, 219, $this->flow_step_id, null, $this->source_type );
	}

	private function currentIdentifier( array $event ): string {
		return EventIdentifierGenerator::generate( $event['title'], $event['startDate'], $event['venue'], $event['startTime'], $event['venueTimezone'] );
	}

	private function seedCanonicalEvent( array $event ): void {
		$term = wp_insert_term( $event['venue'], 'venue' );
		$this->assertNotWPError( $term );
		$term_id          = (int) $term['term_id'];
		$this->term_ids[] = $term_id;

		$post_id = wp_insert_post(
			array(
				'post_title'  => $event['title'],
				'post_type'   => Event_Post_Type::POST_TYPE,
				'post_status' => 'publish',
			)
		);
		$this->assertGreaterThan( 0, $post_id );
		$this->post_ids[] = $post_id;
		wp_set_object_terms( $post_id, array( $term_id ), 'venue' );
		EventDatesTable::upsert( $post_id, $event['startDate'] . ' ' . $event['startTime'] . ':00' );
	}
}
