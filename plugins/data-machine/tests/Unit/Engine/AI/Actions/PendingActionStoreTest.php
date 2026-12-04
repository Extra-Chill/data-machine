<?php
/**
 * Public-API coverage for canonical principal storage in PendingActionStore (#4251).
 *
 * @package DataMachine\Tests\Unit\Engine\AI\Actions
 */

namespace DataMachine\Tests\Unit\Engine\AI\Actions;

use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Status;
use DataMachine\Engine\AI\Actions\PendingActionStore;
use WP_UnitTestCase;

class PendingActionStoreTest extends WP_UnitTestCase {

	private string $kind;

	public function set_up(): void {
		parent::set_up();
		PendingActionStore::create_table();
		$this->kind = 'store_principal_' . strtolower( wp_generate_password( 8, false ) );
	}

	public function test_principal_helpers_convert_numeric_ids_once(): void {
		$this->assertSame( 'user:7', PendingActionStore::user_principal( 7 ) );
		$this->assertSame( 'agent:3', PendingActionStore::agent_principal( 3 ) );
		$this->assertNull( PendingActionStore::user_principal( 0 ) );
		$this->assertNull( PendingActionStore::agent_principal( -1 ) );
		$this->assertSame( 7, PendingActionStore::principal_id( 'user:7', 'user' ) );
		$this->assertSame( 3, PendingActionStore::principal_id( 'agent:3', 'agent' ) );
		$this->assertSame( 0, PendingActionStore::principal_id( 'agent:3', 'user' ) );
		$this->assertSame( 0, PendingActionStore::principal_id( null, 'user' ) );
	}

	public function test_create_stores_only_canonical_principals(): void {
		$action_id = $this->create( 'user:11', 'agent:21' );

		$payload = PendingActionStore::get( $action_id );

		$this->assertIsArray( $payload );
		$this->assertSame( 'user:11', $payload['creator'] );
		$this->assertSame( 'agent:21', $payload['agent'] );
		$this->assertArrayNotHasKey( 'agent_id', $payload );
		$this->assertArrayNotHasKey( 'created_by', $payload );
		$this->assertArrayNotHasKey( 'resolved_by', $payload );
	}

	public function test_list_by_owner_matches_canonical_creator_only(): void {
		$mine   = $this->create( 'user:11', 'agent:21' );
		$theirs = $this->create( 'user:12', 'agent:21' );

		$ids = $this->listed_ids( array( 'owner' => PendingActionStore::user_principal( 11 ) ) );

		$this->assertContains( $mine, $ids );
		$this->assertNotContains( $theirs, $ids );
	}

	public function test_list_by_agent_matches_canonical_agent_only(): void {
		$agent_action = $this->create( 'user:11', 'agent:21' );
		$other_agent  = $this->create( 'user:11', 'agent:22' );
		$no_agent     = $this->create( 'user:11', null );

		$ids = $this->listed_ids( array( 'agent_scope' => PendingActionStore::agent_principal( 21 ) ) );

		$this->assertContains( $agent_action, $ids );
		$this->assertNotContains( $other_agent, $ids );
		$this->assertNotContains( $no_agent, $ids );

		$summary = PendingActionStore::summary(
			array(
				'kind'          => $this->kind,
				'owner'         => 'user:11',
				'context_limit' => 0,
			)
		);
		$this->assertSame( 1, $summary['by_agent']['agent:21'] ?? null );
		$this->assertSame( 1, $summary['by_agent']['agent:22'] ?? null );
	}

	public function test_resolve_records_canonical_resolver(): void {
		$user_id   = self::factory()->user->create();
		$action_id = $this->create( 'user:11', 'agent:21' );
		wp_set_current_user( $user_id );

		$this->assertTrue( PendingActionStore::record_resolution( $action_id, WP_Agent_Pending_Action_Status::REJECTED ) );

		$this->assertNull( PendingActionStore::get( $action_id ) );
		$resolved = PendingActionStore::inspect( $action_id );
		$this->assertIsArray( $resolved );
		$this->assertSame( WP_Agent_Pending_Action_Status::REJECTED, $resolved['status'] );
		$this->assertSame( 'user:' . $user_id, $resolved['resolver'] );
		$this->assertSame( PendingActionStore::user_principal( $user_id ), $resolved['resolver'] );
		$this->assertArrayNotHasKey( 'resolved_by', $resolved );
		$this->assertSame( 'user:11', $resolved['creator'] );
	}

	public function test_schema_has_no_numeric_principal_columns(): void {
		global $wpdb;

		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', PendingActionStore::get_table_name() ) );

		$this->assertContains( 'agent', $columns );
		$this->assertContains( 'creator', $columns );
		$this->assertContains( 'resolver', $columns );
		$this->assertNotContains( 'agent_id', $columns );
		$this->assertNotContains( 'created_by', $columns );
		$this->assertNotContains( 'resolved_by', $columns );
		$this->assertSame( PendingActionStore::SCHEMA_VERSION, (int) get_option( PendingActionStore::SCHEMA_VERSION_OPTION ) );
	}

	public function test_schema_migration_drops_numeric_principal_columns_once(): void {
		global $wpdb;

		$table = PendingActionStore::get_table_name();
		foreach ( array( 'agent_id', 'created_by', 'resolved_by' ) as $column ) {
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN %i bigint(20) unsigned NULL', $table, $column ) ) ) {
				$this->markTestSkipped( 'The test database cannot add the retired columns: ' . $wpdb->last_error );
			}
		}
		$this->assertContains( 'created_by', $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );

		delete_option( PendingActionStore::SCHEMA_VERSION_OPTION );
		PendingActionStore::create_table();

		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		$this->assertNotContains( 'agent_id', $columns );
		$this->assertNotContains( 'created_by', $columns );
		$this->assertNotContains( 'resolved_by', $columns );
		$this->assertSame( PendingActionStore::SCHEMA_VERSION, (int) get_option( PendingActionStore::SCHEMA_VERSION_OPTION ) );

		$schema_changes = array();
		$recorder       = static function ( string $query ) use ( &$schema_changes ): string {
			if ( 1 === preg_match( '/^ALTER TABLE .*DROP/i', ltrim( $query ) ) ) {
				$schema_changes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $recorder );
		try {
			PendingActionStore::create_table();
		} finally {
			remove_filter( 'query', $recorder );
		}
		$this->assertSame( array(), $schema_changes, 'The migration runs once per site.' );
	}

	private function create( ?string $creator, ?string $agent ): string {
		$action_id = PendingActionStore::generate_id();
		$this->assertTrue(
			PendingActionStore::store(
				$action_id,
				array(
					'kind'        => $this->kind,
					'summary'     => 'Principal storage test.',
					'apply_input' => array( 'value' => $action_id ),
					'creator'     => $creator,
					'agent'       => $agent,
				)
			)
		);

		return $action_id;
	}

	/** @return string[] */
	private function listed_ids( array $filters ): array {
		return array_column( PendingActionStore::list( array_merge( array( 'kind' => $this->kind ), $filters ) ), 'action_id' );
	}
}
