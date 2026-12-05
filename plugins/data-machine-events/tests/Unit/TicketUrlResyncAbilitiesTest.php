<?php
/**
 * Ticket URL key resync + one-time migration tests (#4264).
 *
 * Before #4264 the stored dedup key dropped every query param except u/e,
 * so every Wholly Ticket `payment.php?event_id=N` event shared one key. The
 * resync ability (batch mode) and TicketUrlKeyMigration recompute stored keys
 * from the Event Details block's `ticketUrl` attribute.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Abilities\TicketUrlResyncAbilities;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\TicketUrlKeyMigration;
use WP_UnitTestCase;
use const DataMachineEvents\Core\EVENT_TICKET_URL_META_KEY;

class TicketUrlResyncAbilitiesTest extends WP_UnitTestCase {

	private const COLLAPSED = 'https://whollyticket.com/paymentpage/payment.php';

	public function setUp(): void {
		parent::setUp();

		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		delete_option( TicketUrlKeyMigration::VERSION_OPTION );
		delete_option( TicketUrlKeyMigration::CURSOR_OPTION );
		wp_clear_scheduled_hook( TicketUrlKeyMigration::LEGACY_CRON_HOOK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( TicketUrlKeyMigration::ACTION_HOOK );
		}
	}

	public function tearDown(): void {
		delete_option( TicketUrlKeyMigration::VERSION_OPTION );
		delete_option( TicketUrlKeyMigration::CURSOR_OPTION );
		wp_clear_scheduled_hook( TicketUrlKeyMigration::LEGACY_CRON_HOOK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( TicketUrlKeyMigration::ACTION_HOOK );
		}
		parent::tearDown();
	}

	/** Create an event whose stored key is the pre-#4264 collapsed value. */
	private function makeCollapsedEvent( string $ticket_url ): int {
		$attrs    = array(
			'startDate' => '2099-12-17',
			'startTime' => '20:00',
			'ticketUrl' => $ticket_url,
		);
		$event_id = self::factory()->post->create(
			array(
				'post_type'    => Event_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Collapsed Key Event ' . uniqid(),
				'post_content' => '<!-- wp:data-machine-events/event-details ' . wp_json_encode( $attrs ) . ' --><div class="wp-block-data-machine-events-event-details"></div><!-- /wp:data-machine-events/event-details -->',
			)
		);
		update_post_meta( $event_id, EVENT_TICKET_URL_META_KEY, self::COLLAPSED );

		return (int) $event_id;
	}

	public function test_save_post_writes_query_preserving_key(): void {
		$event_id = $this->makeCollapsedEvent( 'https://whollyticket.com/paymentpage/payment.php?event_id=85262&utm_source=x' );
		wp_update_post( array( 'ID' => $event_id ) );

		$this->assertSame( self::COLLAPSED . '?event_id=85262', get_post_meta( $event_id, EVENT_TICKET_URL_META_KEY, true ) );
	}

	public function test_batch_resync_rewrites_collapsed_keys_with_a_resumable_cursor(): void {
		$first  = $this->makeCollapsedEvent( 'https://whollyticket.com/paymentpage/payment.php?event_id=85262' );
		$second = $this->makeCollapsedEvent( 'https://whollyticket.com/paymentpage/payment.php?event_id=85212' );
		$ability = new TicketUrlResyncAbilities();

		$preview = $ability->executeResync(
			array(
				'after_id'   => $first - 1,
				'batch_size' => 1,
			)
		);
		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame( 1, $preview['updated'] );
		$this->assertSame( $first, $preview['next_id'] );
		$this->assertFalse( $preview['done'] );
		$this->assertSame( self::COLLAPSED, get_post_meta( $first, EVENT_TICKET_URL_META_KEY, true ), 'Dry run writes nothing.' );

		$applied = $ability->executeResync(
			array(
				'after_id'   => $first - 1,
				'batch_size' => 1,
				'dry_run'    => false,
			)
		);
		$this->assertSame( 1, $applied['updated'] );
		$this->assertSame( self::COLLAPSED . '?event_id=85262', get_post_meta( $first, EVENT_TICKET_URL_META_KEY, true ) );
		$this->assertSame( self::COLLAPSED, get_post_meta( $second, EVENT_TICKET_URL_META_KEY, true ), 'The cursor bounds the batch.' );

		$rest = $ability->executeResync(
			array(
				'after_id'   => $applied['next_id'],
				'batch_size' => 50,
				'dry_run'    => false,
			)
		);
		$this->assertTrue( $rest['done'] );
		$this->assertSame( self::COLLAPSED . '?event_id=85212', get_post_meta( $second, EVENT_TICKET_URL_META_KEY, true ) );

		$again = $ability->resyncBatch( 0, 50, false );
		$this->assertSame( 0, $again['updated'], 'Resync is idempotent.' );
	}

	public function test_migration_runs_once_and_records_the_key_version(): void {
		$event_id = $this->makeCollapsedEvent( 'https://tickets.knuckleheadskc.com/eventperformances.asp?evt=4401' );

		$this->assertTrue( TicketUrlKeyMigration::isPending() );

		$guard = 0;
		do {
			$result = TicketUrlKeyMigration::runBatch( 500 );
		} while ( empty( $result['done'] ) && ++$guard < 50 );

		$this->assertSame( 'https://tickets.knuckleheadskc.com/eventperformances.asp?evt=4401', get_post_meta( $event_id, EVENT_TICKET_URL_META_KEY, true ) );
		$this->assertFalse( TicketUrlKeyMigration::isPending() );
		$this->assertSame( TicketUrlKeyMigration::KEY_VERSION, (int) get_option( TicketUrlKeyMigration::VERSION_OPTION ) );
		$this->assertFalse( get_option( TicketUrlKeyMigration::CURSOR_OPTION ) );

		$this->assertFalse( TicketUrlKeyMigration::maybeSchedule(), 'A completed migration never reschedules.' );
	}
}
