<?php
/**
 * Regression coverage for the cached rows used to rebuild runtime registries.
 *
 * @package DataMachine\Tests\Unit\Core\Database
 */

namespace DataMachine\Tests\Unit\Core\Database;

use DataMachine\Abilities\AgentAbilities;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Flows\Flows;
use WP_UnitTestCase;

class RegistryInputCacheTest extends WP_UnitTestCase {

	public function test_flow_schedule_snapshot_is_invalidated_by_writes(): void {
		$flows = new Flows();
		$flows->invalidate_flow_schedules_cache();
		$before = $flows->get_flow_schedules();

		$queries = get_num_queries();
		$this->assertSame( $before, ( new Flows() )->get_flow_schedules() );
		$this->assertSame( $queries, get_num_queries(), 'A warm schedule read must not query.' );

		$flow_id = $flows->create_flow(
			array(
				'pipeline_id'       => 1,
				'flow_name'         => 'Cached schedule',
				'flow_config'       => array(),
				'scheduling_config' => array( 'interval' => 'manual' ),
			)
		);
		$this->assertGreaterThan( 0, $flow_id );
		$created = array_column( ( new Flows() )->get_flow_schedules(), null, 'flow_id' );
		$this->assertSame( array( 'interval' => 'manual' ), $created[ $flow_id ]['scheduling_config'] );

		$this->assertTrue( $flows->update_flow_scheduling( $flow_id, array( 'interval' => 'daily' ) ) );
		$updated = ( new Flows() )->get_flow_schedules();
		$this->assertSame( array( 'interval' => 'daily' ), array_column( $updated, 'scheduling_config', 'flow_id' )[ $flow_id ] );

		$queries = get_num_queries();
		$this->assertSame( $updated, ( new Flows() )->get_flow_schedules() );
		$this->assertSame( $queries, get_num_queries() );

		$this->assertTrue( $flows->update_flow( $flow_id, array( 'flow_name' => 'Renamed schedule' ) ) );
		$this->assertSame( 'Renamed schedule', array_column( ( new Flows() )->get_flow_schedules(), 'flow_name', 'flow_id' )[ $flow_id ] );

		$this->assertTrue( $flows->update_flow_scheduling_metadata( $flow_id, array( 'enabled' => false ) ) );
		$this->assertSame( array( 'interval' => 'daily', 'enabled' => false ), array_column( ( new Flows() )->get_flow_schedules(), 'scheduling_config', 'flow_id' )[ $flow_id ] );

		$this->assertTrue( $flows->delete_flow( $flow_id ) );
		$this->assertSame( $before, ( new Flows() )->get_flow_schedules() );
	}

	public function test_agent_registry_rows_are_invalidated_by_create_update_and_delete(): void {
		$agents   = new Agents();
		$owner_id = self::factory()->user->create();
		$agents->invalidate_registry_cache();
		$before = $agents->get_all_for_registry();

		$queries = get_num_queries();
		$this->assertSame( $before, ( new Agents() )->get_all_for_registry() );
		$this->assertSame( $queries, get_num_queries(), 'A warm agent read must not query.' );

		$agent_id = $agents->create_if_missing( 'registry-cache-test', 'Cached agent', $owner_id );
		$this->assertGreaterThan( 0, $agent_id );
		$created = ( new Agents() )->get_all_for_registry();
		$this->assertSame( 'Cached agent', array_column( $created, 'agent_name', 'agent_id' )[ $agent_id ] );

		$this->assertTrue( $agents->update_agent( $agent_id, array( 'agent_name' => 'Updated agent' ) ) );
		$updated = ( new Agents() )->get_all_for_registry();
		$this->assertSame( 'Updated agent', array_column( $updated, 'agent_name', 'agent_id' )[ $agent_id ] );

		$queries = get_num_queries();
		$this->assertSame( $updated, ( new Agents() )->get_all_for_registry() );
		$this->assertSame( $queries, get_num_queries() );

		$result = AgentAbilities::deleteAgent( array( 'agent_id' => $agent_id ) );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( $before, ( new Agents() )->get_all_for_registry() );
	}
}
