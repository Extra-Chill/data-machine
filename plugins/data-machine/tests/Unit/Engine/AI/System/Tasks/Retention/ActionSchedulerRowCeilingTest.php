<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fills and reads Action Scheduler's own table.
/**
 * Runs the Action Scheduler row ceiling against the real database.
 *
 * @package DataMachine\Tests\Unit\Engine\AI\System\Tasks\Retention
 */

namespace DataMachine\Tests\Unit\Engine\AI\System\Tasks\Retention;

use DataMachine\Engine\AI\System\Tasks\Retention\RetentionCleanup;
use WP_UnitTestCase;

class ActionSchedulerRowCeilingTest extends WP_UnitTestCase {

	public function test_recent_rows_beyond_the_ceiling_are_deleted_oldest_first(): void {
		global $wpdb;

		$hook  = 'datamachine_execute_step';
		$table = $wpdb->prefix . 'actionscheduler_actions';
		$now   = time();
		$kept  = RetentionCleanup::actionSchedulerHookMaxRows()[ $hook ] + 1;

		// Other tests can leave some queued.
		$wpdb->delete( $table, array( 'hook' => $hook ) );

		// All too recent to be deleted by age. The three oldest are beyond the ceiling.
		$statuses = array( 'complete', 'failed', 'canceled' );
		foreach ( array_chunk( range( 0, $kept + 2 ), 1000 ) as $ages ) {
			$rows = array_map(
				static function ( int $age ) use ( $hook, $now, $kept, $statuses ): string {
					// Rows within the ceiling are a minute old at most.
					$date = gmdate( 'Y-m-d H:i:s', $age < $kept ? $now - $age % 60 : $now - 60 - $age % 60 );
					return "('$hook', '{$statuses[ $age % 3 ]}', '$date', '$date', '[]')";
				},
				$ages
			);
			$wpdb->query( "INSERT INTO $table (hook, status, scheduled_date_gmt, last_attempt_gmt, args) VALUES " . implode( ',', $rows ) );
		}

		$result = RetentionCleanup::cleanupActionSchedulerActions();

		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( 3, $result['ceiling_actions_deleted'] );
		$this->assertSame( (string) $kept, (string) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE hook = %s", $hook ) ) );
	}
}
