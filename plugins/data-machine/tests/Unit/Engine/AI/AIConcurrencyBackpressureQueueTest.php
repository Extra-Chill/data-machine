<?php
/**
 * Real-database coverage for the AI resume queue reads (#4570).
 *
 * @package DataMachine\Tests\Unit\Engine\AI
 */

namespace DataMachine\Tests\Unit\Engine\AI;

use DataMachine\Engine\AI\AIConcurrencyBackpressure;
use DataMachine\Engine\AI\PipelineAIConcurrencyLimiter;
use WP_UnitTestCase;

final class AIConcurrencyBackpressureQueueTest extends WP_UnitTestCase {

	private int $now;

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_site();
		$this->now = time();

		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'actionscheduler_actions', array( 'hook' => AIConcurrencyBackpressure::RESUME_HOOK ) );
	}

	public function test_wakes_overdue_oldest_job_and_skips_claimed_and_woken(): void {
		// Numeric job order differs from string order, action order and date order.
		$this->waiter( 1000, $this->now + 60 );
		$claimed = $this->waiter( 7, $this->now - 900 );
		$this->waiter( 8, $this->now, '', AIConcurrencyBackpressure::WOKEN_PRIORITY );
		$oldest = $this->waiter( 99, $this->now - 300 );
		$this->waiter( 500, $this->now - 1600 );
		$this->update( $claimed, array( 'claim_id' => 42 ) );

		$wake = AIConcurrencyBackpressure::wakeEarliestDeferred( $this->now );

		$this->assertTrue( $wake['woke'], $wake['reason'] );
		$this->assertSame( $oldest, $wake['previous_action_id'] );
		$this->assertSame( 99, $wake['job_id'] );
		$this->assertSame( 'canceled', $this->row( $oldest )['status'] );
		$replacement = $this->row( $wake['action_id'] );
		$this->assertSame( 'pending', $replacement['status'] );
		$this->assertSame( AIConcurrencyBackpressure::WOKEN_PRIORITY, (int) $replacement['priority'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $this->now ), $replacement['scheduled_date_gmt'] );

		$this->assertSame( 500, AIConcurrencyBackpressure::wakeEarliestDeferred( $this->now )['job_id'] );
	}

	public function test_reads_job_id_from_extended_args(): void {
		$this->waiter( 50, $this->now );
		$long = $this->waiter( 20, $this->now, str_repeat( 'a', 200 ) );
		$this->assertNotEmpty( $this->row( $long )['extended_args'] );

		$wake = AIConcurrencyBackpressure::wakeEarliestDeferred( $this->now );

		$this->assertTrue( $wake['woke'], $wake['reason'] );
		$this->assertSame( $long, $wake['previous_action_id'] );
		$this->assertSame( $this->row( $long )['extended_args'], $this->row( $wake['action_id'] )['extended_args'] );
	}

	public function test_woken_count_and_hold_expire(): void {
		update_option( 'datamachine_settings', array( 'pipeline_ai_concurrency_limit' => 1 ) );
		\DataMachine\Core\PluginSettings::clearCache();

		$this->waiter( 10, $this->now );
		$this->assertSame( 0, AIConcurrencyBackpressure::pendingWokenCount( $this->now ) );
		$this->assertNull( PipelineAIConcurrencyLimiter::holdForWoken( 'openai', null, 'ai-1', $this->now ) );

		$this->assertTrue( AIConcurrencyBackpressure::wakeEarliestDeferred( $this->now )['woke'] );
		$this->assertSame( 1, AIConcurrencyBackpressure::pendingWokenCount( $this->now ) );
		$hold = PipelineAIConcurrencyLimiter::holdForWoken( 'openai', null, 'ai-1', $this->now );
		$this->assertIsArray( $hold );
		$this->assertFalse( $hold['acquired'] );

		$expired = $this->now + AIConcurrencyBackpressure::WOKEN_HOLD_SECONDS + 1;
		$this->assertSame( 0, AIConcurrencyBackpressure::pendingWokenCount( $expired ) );
		$this->assertNull( PipelineAIConcurrencyLimiter::holdForWoken( 'openai', null, 'ai-1', $expired ) );
	}

	public function test_waiting_count_covers_all_pending_waiters(): void {
		$this->assertSame( 0, AIConcurrencyBackpressure::waitingCount() );

		$this->waiter( 10, $this->now - 60 );
		$this->waiter( 11, $this->now + HOUR_IN_SECONDS );
		$this->waiter( 12, $this->now, '', AIConcurrencyBackpressure::WOKEN_PRIORITY );
		$this->update( $this->waiter( 13, $this->now ), array( 'status' => 'complete' ) );

		$this->assertSame( 3, AIConcurrencyBackpressure::waitingCount() );
	}

	public function test_release_wakes_waiter_scheduled_an_hour_ahead(): void {
		$waiter = $this->waiter( 10, $this->now + HOUR_IN_SECONDS );

		$wake = AIConcurrencyBackpressure::wakeEarliestDeferred( $this->now );

		$this->assertTrue( $wake['woke'], $wake['reason'] );
		$this->assertSame( $waiter, $wake['previous_action_id'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $this->now ), $this->row( $wake['action_id'] )['scheduled_date_gmt'] );
	}

	private function waiter( int $job_id, int $due, string $token = '', int $priority = 10 ): int {
		$action_id = (int) as_schedule_single_action(
			$due,
			AIConcurrencyBackpressure::RESUME_HOOK,
			array(
				'job_id'                => $job_id,
				'flow_step_id'          => 'ai-1',
				'operation_generation'  => 0,
				'operation_claim_token' => $token,
				'ai_resume_generation'  => 1,
			),
			AIConcurrencyBackpressure::RESUME_GROUP,
			false,
			$priority
		);
		$this->assertGreaterThan( 0, $action_id );
		return $action_id;
	}

	/** @param array<string,mixed> $values Column values. */
	private function update( int $action_id, array $values ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'actionscheduler_actions', $values, array( 'action_id' => $action_id ) );
	}

	/** @return array<string,mixed> */
	private function row( int $action_id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE action_id = %d', $wpdb->prefix . 'actionscheduler_actions', $action_id ), ARRAY_A );
	}
}
