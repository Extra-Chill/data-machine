<?php
/**
 * Tests for the AGENTS.md recurring agent task inventory.
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Tests\Unit\AI;

use DataMachine\Engine\AI\RecurringAgentTasksSection;
use PHPUnit\Framework\TestCase;

final class RecurringAgentTasksSectionTest extends TestCase {

	public function test_only_enabled_recurring_agent_dispatches_are_listed(): void {
		$fetch                                     = self::flow( 1 );
		$fetch['flow_config']['step']['step_type'] = 'fetch';
		$cleanup                                   = self::flow( 2 );
		$cleanup['flow_config']['step']['flow_step_settings']['task_type'] = 'cleanup';
		$paused                                    = self::flow( 3 );
		$paused['scheduling_config']['enabled']    = false;
		$manual                                    = self::flow( 4 );
		$manual['scheduling_config']['interval']   = 'manual';
		$one_time                                  = self::flow( 5 );
		$one_time['scheduling_config']['interval'] = 'one_time';

		$text = RecurringAgentTasksSection::format(
			array( $fetch, $cleanup, $paused, $manual, $one_time, self::flow( 6 ) ),
			static fn() => 'wp --url=example.test',
			function ( array $ids ): array {
				$this->assertSame( array( 6 ), $ids );
				return array( 6 => '2027-01-01 09:00:00' );
			}
		);

		$this->assertSame( 1, substr_count( $text, "\n- #" ) );
		$this->assertStringContainsString( '#6 Flow 6 — Weekly (next: 2027-01-01 09:00:00 UTC) — connector / recipient', $text );
		$this->assertStringContainsString( '`wp --url=example.test datamachine flows get <id>` before describing or changing a recurring process.', $text );
		$this->assertStringContainsString( 'Change a recurring process by updating its existing flow with `wp --url=example.test datamachine flows update <id> --handler-config`. Keep one flow per recurring process.', $text );
	}

	public function test_cap_counts_flows_and_resolves_next_runs_only_for_visible_rows(): void {
		$flows                                = array_map( array( self::class, 'flow' ), range( 1, 12 ) );
		$flows[0]['flow_config']['duplicate'] = $flows[0]['flow_config']['step'];
		$text                                 = RecurringAgentTasksSection::format(
			$flows,
			static fn() => 'wp',
			function ( array $ids ): array {
				$this->assertSame( range( 1, 10 ), $ids );
				return array();
			}
		);

		$this->assertSame( 10, substr_count( $text, "\n- #" ) );
		$this->assertStringContainsString( '+2 more: `wp datamachine flows list`', $text );
	}

	public function test_empty_inventory_skips_cli_and_scheduler_resolution(): void {
		$unexpected = function (): never {
			$this->fail( 'Empty inventory must not resolve commands or next runs.' );
		};

		$this->assertSame( '', RecurringAgentTasksSection::format( array(), $unexpected, $unexpected ) );
	}

	public function test_summary_is_limited_to_first_line_and_120_characters(): void {
		$flow = self::flow( 1 );
		$flow['flow_config']['step']['flow_step_settings']['params']['message'] = str_repeat( 'é', 135 ) . "extra\r\nsecond line";
		$text = RecurringAgentTasksSection::format( array( $flow ), static fn() => 'wp', static fn() => array() );

		$this->assertStringContainsString( str_repeat( 'é', 119 ) . '…', $text );
		$this->assertStringNotContainsString( 'extra', $text );
		$this->assertStringNotContainsString( 'second line', $text );
	}

	public function test_render_does_not_query_a_non_wordpress_database_stub(): void {
		$previous = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Deliberately model a standalone database stub.
		$GLOBALS['wpdb'] = new class() {
			public bool $ready    = true;
			public string $prefix = 'stub_';

			public function __call( string $method, array $args ): never {
				throw new \LogicException( 'Unexpected database query during rendering.' );
			}
		};

		try {
			$this->assertSame( '', RecurringAgentTasksSection::render() );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original runtime state.
			$GLOBALS['wpdb'] = $previous;
		}
	}

	private static function flow( int $id ): array {
		return array(
			'flow_id'           => $id,
			'flow_name'         => 'Flow ' . $id,
			'scheduling_config' => array( 'interval' => 'weekly' ),
			'flow_config'       => array(
				'step' => array(
					'step_type'          => 'system_task',
					'flow_step_settings' => array(
						'task_type' => 'dispatch_message',
						'params'    => array(
							'connector' => 'connector',
							'recipient' => 'recipient',
							'message'   => 'Standing prompt',
						),
					),
				),
			),
		);
	}
}
