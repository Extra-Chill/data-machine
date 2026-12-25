<?php
/**
 * Stored dispatch-message connector migration tests.
 *
 * @package DataMachine\Tests\Unit\Core\Database\Migrations
 */

namespace DataMachine\Tests\Unit\Core\Database\Migrations;

use DataMachine\Core\Database\Flows\DispatchMessageConnectorMigration;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Migrations\MigrationRunner;
use DataMachine\Core\Database\Pipelines\Pipelines;
use WP_UnitTestCase;

class DispatchMessageConnectorMigrationTest extends WP_UnitTestCase {

	public function test_migrates_in_batches_and_leaves_other_steps_untouched(): void {
		$flows       = new Flows();
		$pipeline_id = ( new Pipelines() )->create_pipeline(
			array(
				'pipeline_name'   => 'Outbound dispatch',
				'pipeline_config' => array(),
			)
		);
		$config      = array(
			'dispatch' => array(
				'step_type'          => 'system_task',
				'flow_step_settings' => array(
					'task_type' => 'dispatch_message',
					'params'    => array(
						'channel'   => 'roadie',
						'recipient' => 'room-42',
						'message'   => 'Hi!',
					),
				),
			),
			'other'    => array(
				'step_type'          => 'system_task',
				'flow_step_settings' => array(
					'task_type' => 'agent_call',
					'params'    => array(
						'channel' => 'unchanged',
						'input'   => new \stdClass(),
					),
				),
			),
		);
		$flow_data   = array(
			'pipeline_id'       => $pipeline_id,
			'flow_name'         => 'Dispatch with another step',
			'flow_config'       => $config,
			'scheduling_config' => array( 'interval' => 'manual' ),
		);
		$first_id    = (int) $flows->create_flow( $flow_data );
		$second_id   = (int) $flows->create_flow( $flow_data );
		$this->assertGreaterThan( 0, $first_id );
		$this->assertGreaterThan( $first_id, $second_id );

		$id        = DispatchMessageConnectorMigration::ID;
		$migration = MigrationRunner::find( $id );
		$this->assertInstanceOf( DispatchMessageConnectorMigration::class, $migration );
		$this->assertSame( 2, $migration->inspect()['remaining'] );
		$this->assertFalse( $migration->isComplete() );

		$batch = MigrationRunner::run( $id, 1 );
		$this->assertTrue( $batch['success'] );
		$this->assertFalse( $batch['complete'] );
		$this->assertSame( 1, $batch['migrated'] );
		$this->assertSame( 1, $batch['remaining'] );
		$this->assertSame( wp_json_encode( $config ), $flows->get_flow_config_json( $second_id ) );

		$expected                                             = $config;
		$expected['dispatch']['flow_step_settings']['params'] = array(
			'recipient' => 'room-42',
			'message'   => 'Hi!',
			'connector' => 'roadie',
		);
		$this->assertSame( wp_json_encode( $expected ), $flows->get_flow_config_json( $first_id ) );

		$batch = MigrationRunner::run( $id, 1 );
		$this->assertTrue( $batch['success'] );
		$this->assertTrue( $batch['complete'] );
		$this->assertSame( wp_json_encode( $expected ), $flows->get_flow_config_json( $second_id ) );

		$rerun = MigrationRunner::run( $id, 1 );
		$this->assertSame( 'already_complete', $rerun['code'] );
		$this->assertTrue( $rerun['complete'] );
		$this->assertSame( 0, $rerun['remaining'] );
		$this->assertTrue( $migration->isComplete() );
		$this->assertSame( wp_json_encode( $expected ), $flows->get_flow_config_json( $first_id ) );
		$this->assertSame( wp_json_encode( $expected ), $flows->get_flow_config_json( $second_id ) );
	}
}
