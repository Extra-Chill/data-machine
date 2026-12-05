<?php
/**
 * Ticket URL key migration scheduling tests (#4270).
 *
 * The migration runs its batches on Action Scheduler instead of a
 * self-rescheduling WP-Cron event, so throughput follows Action Scheduler
 * queue runs rather than WP-Cron frequency.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\TicketUrlKeyMigration;
use WP_UnitTestCase;
use const DataMachineEvents\Core\EVENT_TICKET_URL_META_KEY;

class TicketUrlKeyMigrationTest extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();

		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not loaded.' );
		}
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
		$this->reset();
	}

	public function tearDown(): void {
		$this->reset();
		parent::tearDown();
	}

	private function reset(): void {
		delete_option( TicketUrlKeyMigration::VERSION_OPTION );
		delete_option( TicketUrlKeyMigration::CURSOR_OPTION );
		wp_clear_scheduled_hook( TicketUrlKeyMigration::LEGACY_CRON_HOOK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( TicketUrlKeyMigration::ACTION_HOOK );
		}
	}

	/**
	 * Pending batch actions keyed by action ID.
	 *
	 * @return array<int,\ActionScheduler_Action>
	 */
	private function pendingActions(): array {
		return as_get_scheduled_actions(
			array(
				'hook'     => TicketUrlKeyMigration::ACTION_HOOK,
				'group'    => TicketUrlKeyMigration::ACTION_GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			)
		);
	}

	private function makeEvent(): int {
		$attrs    = array(
			'startDate' => '2099-12-17',
			'startTime' => '20:00',
			'ticketUrl' => 'https://whollyticket.com/paymentpage/payment.php?event_id=' . wp_rand( 1000, 999999 ),
		);
		$event_id = self::factory()->post->create(
			array(
				'post_type'    => Event_Post_Type::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Migration Event ' . uniqid(),
				'post_content' => '<!-- wp:data-machine-events/event-details ' . wp_json_encode( $attrs ) . ' --><div class="wp-block-data-machine-events-event-details"></div><!-- /wp:data-machine-events/event-details -->',
			)
		);
		update_post_meta( $event_id, EVENT_TICKET_URL_META_KEY, 'https://whollyticket.com/paymentpage/payment.php' );

		return (int) $event_id;
	}

	public function test_maybe_schedule_enqueues_one_action_scheduler_batch(): void {
		update_option( TicketUrlKeyMigration::CURSOR_OPTION, 42, false );

		$this->assertTrue( TicketUrlKeyMigration::maybeSchedule() );
		$this->assertFalse( TicketUrlKeyMigration::maybeSchedule(), 'A queued batch blocks a second chain.' );

		$actions = $this->pendingActions();
		$this->assertCount( 1, $actions );
		$this->assertSame( array( 42 ), array_values( reset( $actions )->get_args() ), 'The batch resumes from the stored cursor.' );
		$this->assertFalse( wp_next_scheduled( TicketUrlKeyMigration::LEGACY_CRON_HOOK ), 'No WP-Cron event is scheduled.' );
	}

	public function test_batch_enqueues_its_follow_up_through_action_scheduler(): void {
		$this->makeEvent();
		$this->makeEvent();
		$this->makeEvent();

		$result = TicketUrlKeyMigration::runBatch( 1 );

		$this->assertEmpty( $result['done'] );
		$cursor = (int) get_option( TicketUrlKeyMigration::CURSOR_OPTION );
		$this->assertSame( (int) $result['next_id'], $cursor );
		$this->assertGreaterThan( 0, $cursor );

		$actions = $this->pendingActions();
		$this->assertCount( 1, $actions, 'Each batch enqueues exactly one follow-up.' );
		$action = reset( $actions );
		$this->assertSame( array( $cursor ), array_values( $action->get_args() ) );
		// Async actions carry a NullSchedule (no date): due immediately, no delay.
		$date = $action->get_schedule()->get_date();
		$this->assertTrue( null === $date || $date->getTimestamp() <= time(), 'The follow-up runs immediately, with no delay.' );
		$this->assertFalse( wp_next_scheduled( TicketUrlKeyMigration::LEGACY_CRON_HOOK ), 'No WP-Cron chain is scheduled.' );
	}

	public function test_completion_records_version_and_clears_cursor(): void {
		$event_id = $this->makeEvent();

		$guard = 0;
		do {
			$result = TicketUrlKeyMigration::runBatch( 500 );
		} while ( empty( $result['done'] ) && ++$guard < 50 );

		$this->assertNotSame( 'https://whollyticket.com/paymentpage/payment.php', get_post_meta( $event_id, EVENT_TICKET_URL_META_KEY, true ) );
		$this->assertFalse( TicketUrlKeyMigration::isPending() );
		$this->assertSame( TicketUrlKeyMigration::KEY_VERSION, (int) get_option( TicketUrlKeyMigration::VERSION_OPTION ) );
		$this->assertFalse( get_option( TicketUrlKeyMigration::CURSOR_OPTION ) );

		as_unschedule_all_actions( TicketUrlKeyMigration::ACTION_HOOK );
		$this->assertFalse( TicketUrlKeyMigration::maybeSchedule(), 'A completed migration never reschedules.' );
		$this->assertSame( array( 'done' => true ), TicketUrlKeyMigration::runBatch(), 'A completed migration is a no-op.' );
		$this->assertCount( 0, $this->pendingActions() );
	}

	public function test_legacy_cron_hook_is_cleared_and_cursor_preserved(): void {
		update_option( TicketUrlKeyMigration::CURSOR_OPTION, 123456, false );
		wp_schedule_single_event( time() + 15, TicketUrlKeyMigration::LEGACY_CRON_HOOK );
		$this->assertNotFalse( wp_next_scheduled( TicketUrlKeyMigration::LEGACY_CRON_HOOK ) );

		TicketUrlKeyMigration::clearLegacyCron();

		$this->assertFalse( wp_next_scheduled( TicketUrlKeyMigration::LEGACY_CRON_HOOK ) );
		$this->assertSame( 123456, (int) get_option( TicketUrlKeyMigration::CURSOR_OPTION ), 'The in-flight cursor is not reset.' );

		$this->assertTrue( TicketUrlKeyMigration::maybeSchedule() );
		$actions = $this->pendingActions();
		$this->assertCount( 1, $actions );
		$this->assertSame( array( 123456 ), array_values( reset( $actions )->get_args() ), 'The Action Scheduler chain continues from the stored cursor.' );
	}

	public function test_action_handler_runs_a_batch_from_the_stored_cursor(): void {
		$first  = $this->makeEvent();
		$second = $this->makeEvent();
		update_option( TicketUrlKeyMigration::CURSOR_OPTION, $first, false );

		TicketUrlKeyMigration::handleAction( 0 );

		$this->assertSame( 'https://whollyticket.com/paymentpage/payment.php', get_post_meta( $first, EVENT_TICKET_URL_META_KEY, true ), 'Posts before the cursor are not revisited.' );
		$this->assertNotSame( 'https://whollyticket.com/paymentpage/payment.php', get_post_meta( $second, EVENT_TICKET_URL_META_KEY, true ) );
	}
}
