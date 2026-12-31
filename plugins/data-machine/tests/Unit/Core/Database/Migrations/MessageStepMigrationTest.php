<?php
/**
 * Stored agent_message steps and dispatch_message tasks become message steps.
 *
 * @package DataMachine\Tests\Unit\Core\Database\Migrations
 */

namespace DataMachine\Tests\Unit\Core\Database\Migrations;

use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Flows\MessageStepMigration;
use DataMachine\Core\Database\Migrations\MigrationRunner;
use DataMachine\Core\Database\Pipelines\Pipelines;
use WP_UnitTestCase;

class MessageStepMigrationTest extends WP_UnitTestCase {

	public function test_old_steps_become_message_steps_in_batches_and_others_stay(): void {
		$task  = static fn( string $type, array $params ): array => array(
			'step_type'          => 'system_task',
			'flow_step_settings' => array( 'task_type' => $type, 'params' => $params ),
		);
		$other = $task( 'agent_call', array( 'channel' => 'unchanged', 'input' => new \stdClass() ) );
		$send  = $task( 'dispatch_message', array( 'connector' => 'roadie', 'recipient' => 'room-42', 'message' => 'Hi {{title}}!', 'conversation_id' => 'c1', 'attachments' => array( 'a.png' ) ) );
		$old   = $task( 'dispatch_message', array( 'channel' => 'roadie', 'recipient' => 'room-42', 'message' => 'Hi!' ) );
		$ask   = array( 'step_type' => 'agent_message', 'flow_step_settings' => array( 'agent' => 'ledger', 'message' => 'Check.' ) );

		// What a pipeline stores of a task leaves out which one it is.
		$pipeline = ( new Pipelines() )->create_pipeline( array(
			'pipeline_name'   => 'Messages',
			'pipeline_config' => array(
				'send'  => array( 'pipeline_step_id' => 'send', 'step_type' => 'system_task' ),
				'mixed' => array( 'pipeline_step_id' => 'mixed', 'step_type' => 'system_task' ),
				'ask'   => array( 'pipeline_step_id' => 'ask', 'step_type' => 'agent_message' ),
			),
		) );
		$create   = static function ( array $steps ) use ( $pipeline ): int {
			foreach ( $steps as $id => $step ) {
				$steps[ $id ] = array( 'pipeline_step_id' => $id ) + $step;
			}
			return (int) ( new Flows() )->create_flow( array(
				'pipeline_id'       => $pipeline,
				'flow_name'         => 'Messages',
				'flow_config'       => $steps,
				'scheduling_config' => array( 'interval' => 'manual' ),
			) );
		};
		$first    = $create( array( 'send' => $send, 'mixed' => $other, 'ask' => $ask ) );
		$second   = $create( array( 'send' => $old, 'mixed' => $old ) );
		$steps    = static fn( int $flow ): array => json_decode( ( new Flows() )->get_flow_config_json( $flow ), true );

		$this->assertSame( 3, MigrationRunner::find( MessageStepMigration::ID )->inspect()['remaining'] );
		$batch = MigrationRunner::run( MessageStepMigration::ID, 2 );
		$this->assertSame( array( true, false, 1 ), array( $batch['success'], $batch['complete'], $batch['remaining'] ) );
		$this->assertTrue( MigrationRunner::run( MessageStepMigration::ID, 2 )['complete'] );
		$this->assertSame( 'already_complete', MigrationRunner::run( MessageStepMigration::ID, 2 )['code'] );

		$plain = array( 'connector' => 'roadie', 'recipient' => 'room-42', 'message' => 'Hi!' );
		$this->assertSame( array( 'message', 'system_task', 'message' ), array_column( $steps( $first ), 'step_type' ) );
		$this->assertSame(
			array( 'message' => 'Hi {{title}}!', 'session_id' => 'c1', 'options' => array( 'attachments' => array( 'a.png' ) ) ) + $plain,
			array_replace( array_flip( array( 'message', 'session_id', 'options' ) ), $steps( $first )['send']['flow_step_settings'] )
		);
		$this->assertStringContainsString( '"params":{"channel":"unchanged","input":{}}', ( new Flows() )->get_flow_config_json( $first ) );
		$this->assertSame( $ask['flow_step_settings'], $steps( $first )['ask']['flow_step_settings'] );
		$this->assertSame( array( $plain, $plain ), array_column( $steps( $second ), 'flow_step_settings' ) );
		$this->assertSame(
			array( 'message', 'system_task', 'message' ),
			array_column( ( new Pipelines() )->get_pipeline( $pipeline )['pipeline_config'], 'step_type' )
		);
	}
}
