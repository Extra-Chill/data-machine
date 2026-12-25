<?php
/**
 * Pending actions move from the retired table into the Agents API store.
 *
 * @package DataMachine\Tests\Unit\Core\Database\Migrations
 */

namespace DataMachine\Tests\Unit\Core\Database\Migrations;

use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Core\Database\Migrations\LegacyPendingActionsMigration;
use DataMachine\Core\Database\Migrations\MigrationRunner;
use DataMachine\Engine\AI\Actions\PendingActionHandler;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use WP_UnitTestCase;

use function AgentsAPI\AI\Approvals\agents_get_pending_action_store;

class LegacyPendingActionsMigrationTest extends WP_UnitTestCase {

	// Outside the test transaction: SHOW TABLES does not list temporary tables.
	public static function wpSetUpBeforeClass(): void {
		global $wpdb;
		agents_get_pending_action_store()->maybe_install_schema();
		$table = LegacyPendingActionsMigration::table_name();
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		$wpdb->query(
			"CREATE TABLE {$table} (
				action_id varchar(191) NOT NULL, kind varchar(100) NOT NULL, summary text NOT NULL,
				preview_data longtext NULL, apply_input longtext NULL, agent varchar(191) NULL,
				workspace_type varchar(100) NULL, workspace_id varchar(191) NULL, creator varchar(191) NULL,
				context longtext NULL, metadata longtext NULL, status varchar(20) NOT NULL DEFAULT 'pending',
				created_at datetime NOT NULL, expires_at datetime NULL, resolved_at datetime NULL,
				resolver varchar(191) NULL, resolution_result longtext NULL, resolution_error text NULL,
				resolution_metadata longtext NULL, receipt_nonce varchar(64) NULL, receipt_consumed_at datetime NULL,
				receipt_operation varchar(191) NULL, receipt_evidence longtext NULL, PRIMARY KEY  (action_id)
			)"
		);
	}

	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		$table = LegacyPendingActionsMigration::table_name();
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	public function set_up(): void {
		parent::set_up();
		delete_option( LegacyPendingActionsMigration::STATE_OPTION );
		delete_option( MigrationRunner::COMPLETED_OPTION );
	}

	public function test_rows_move_unchanged_across_batches_and_a_rerun(): void {
		$expires = gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS );
		$this->insert( 'act_pending', array( 'created_at' => '2026-01-01 10:00:00', 'expires_at' => $expires ) );
		$this->insert(
			'act_accepted',
			array(
				'created_at'          => '2026-01-02 10:00:00',
				'status'              => 'accepted',
				'resolved_at'         => '2026-01-03 10:00:00',
				'resolver'            => 'user:9',
				'resolution_result'   => wp_json_encode( array( 'post_id' => 12 ) ),
				'resolution_metadata' => wp_json_encode( array( 'note' => 'fine' ) ),
			)
		);
		$this->insert( 'act_broken', array( 'created_at' => '2026-01-02 11:00:00', 'apply_input' => '{"a":' ) );
		$this->insert( 'act_expired', array( 'created_at' => '2026-01-04 10:00:00', 'status' => 'expired', 'expires_at' => '2026-01-05 10:00:00', 'resolved_at' => '2026-01-05 10:00:00' ) );

		$announced = 0;
		foreach ( array( 'wp_agent_pending_action_resolved', 'wp_agent_pending_action_expired' ) as $hook ) {
			add_action(
				$hook,
				static function () use ( &$announced ): void {
					++$announced;
				}
			);
		}

		$migration = new LegacyPendingActionsMigration();
		$first     = $migration->apply( 2 );
		$this->assertTrue( $first['success'], $first['error'] );
		$this->assertFalse( $first['complete'] );
		$this->assertSame( 2, $first['remaining'] );
		$this->assertNull( $this->stored( 'act_expired' ) );

		$second = $migration->apply( 2 );
		$this->assertTrue( $second['complete'] );
		$this->assertSame( array( 'act_broken' ), array_keys( $second['skipped'] ), 'a broken row is reported and does not block the rest' );
		$this->assertTrue( $migration->isComplete() );

		$pending = $this->stored( 'act_pending' )->to_array();
		$this->assertSame( 'pending', $pending['status'] );
		$this->assertSame( 'user:7', $pending['creator'] );
		$this->assertSame( 'agent:3', $pending['agent'] );
		$this->assertSame( array( 'n' => 1 ), $pending['apply_input'] );
		$this->assertSame( strtotime( '2026-01-01 10:00:00 UTC' ), strtotime( $pending['created_at'] ) );
		$this->assertSame( strtotime( $expires . ' UTC' ), strtotime( $pending['expires_at'] ) );
		$this->assertSame( 'chat-1', PendingActionHelper::context( $this->stored( 'act_pending' ) )['session_id'] );

		$accepted = $this->stored( 'act_accepted' );
		$this->assertSame( 'accepted', $accepted->get_status() );
		$this->assertSame( array( 'post_id' => 12 ), $accepted->to_array()['resolution_result'] );
		$this->assertSame( 'user:9', $accepted->to_array()['resolver'] );
		$this->assertSame( array( 'note' => 'fine' ), $accepted->get_resolution_metadata() );
		$this->assertSame( strtotime( '2026-01-03 10:00:00 UTC' ), strtotime( $accepted->to_array()['resolved_at'] ) );

		$this->assertSame( 'expired', $this->stored( 'act_expired' )->get_status() );
		$this->assertSame( 0, $announced );

		delete_option( LegacyPendingActionsMigration::STATE_OPTION );
		$rerun = $migration->apply( 10 );
		$this->assertTrue( $rerun['complete'] );
		$this->assertSame( 0, $rerun['migrated'], 'nothing is copied twice' );
		$this->assertCount( 3, agents_get_pending_action_store()->list() );
	}

	public function test_waiting_row_can_be_decided_before_the_migration_ran(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		add_filter( 'agents_api_execution_principal', static fn() => WP_Agent_Execution_Principal::user_session( $admin, WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID ) );
		$applied = array();
		add_filter(
			'wp_agent_pending_action_handlers',
			static function ( array $handlers ) use ( &$applied ): array {
				$handlers['legacy_kind'] = new PendingActionHandler(
					static function ( array $input ) use ( &$applied ): bool {
						$applied[] = $input;
						return true;
					}
				);
				return $handlers;
			}
		);
		$this->insert( 'act_waiting', array( 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );

		$result = wp_get_ability( 'agents/resolve-pending-action' )->execute(
			array(
				'action_id' => 'act_waiting',
				'decision'  => 'accepted',
			)
		);

		$this->assertNotWPError( $result );
		$this->assertSame( array( array( 'n' => 1 ) ), $applied );

		// The migration does not bring the old, still pending row back.
		$this->assertTrue( ( new LegacyPendingActionsMigration() )->apply( 10 )['complete'] );
		$this->assertSame( 'accepted', $this->stored( 'act_waiting' )->get_status() );
	}

	public function test_completed_site_does_not_query_for_old_rows(): void {
		MigrationRunner::recordComplete( new LegacyPendingActionsMigration() );
		$queries = array();
		add_filter(
			'query',
			static function ( string $query ) use ( &$queries ): string {
				// The completion record is an autoloaded option, read from the database only while WordPress installs.
				if ( ! str_contains( $query, MigrationRunner::COMPLETED_OPTION ) ) {
					$queries[] = $query;
				}
				return $query;
			}
		);

		LegacyPendingActionsMigration::import_one( 'act_unknown' );
		$this->assertSame( array(), $queries );
	}

	private function insert( string $action_id, array $row ): void {
		global $wpdb;
		$inserted = $wpdb->insert(
			LegacyPendingActionsMigration::table_name(),
			$row + array(
				'action_id'      => $action_id,
				'kind'           => 'legacy_kind',
				'summary'        => 'An old action.',
				'preview_data'   => wp_json_encode( array( 'title' => 'Preview' ) ),
				'apply_input'    => wp_json_encode( array( 'n' => 1 ) ),
				'agent'          => 'agent:3',
				'workspace_type' => 'site',
				'workspace_id'   => 'https://example.org',
				'creator'        => 'user:7',
				'context'        => wp_json_encode( array( 'session_id' => 'chat-1' ) ),
				'metadata'       => wp_json_encode( array( 'source' => 'test' ) ),
				'status'         => 'pending',
			)
		);
		$this->assertSame( 1, $inserted );
	}

	private function stored( string $action_id ): ?\AgentsAPI\AI\Approvals\WP_Agent_Pending_Action {
		return agents_get_pending_action_store()->get( $action_id, true );
	}
}
