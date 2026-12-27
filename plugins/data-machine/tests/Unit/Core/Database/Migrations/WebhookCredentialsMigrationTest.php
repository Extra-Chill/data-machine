<?php
/**
 * Webhook credential migration and legacy job presentation coverage.
 *
 * @package DataMachine\Tests\Unit\Core\Database\Migrations
 */

namespace DataMachine\Tests\Unit\Core\Database\Migrations;

use DataMachine\Abilities\Job\GetJobsAbility;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Database\Migrations\WebhookCredentialsMigration;
use DataMachine\Core\EngineData;
use DataMachine\Core\Flows\WebhookCredentials;
use WP_UnitTestCase;

class WebhookCredentialsMigrationTest extends WP_UnitTestCase {

	public function test_batched_cleanup_preserves_noncredential_data_and_legacy_reads_are_safe(): void {
		global $wpdb;

		datamachine_test_prepare_site();
		delete_option( WebhookCredentialsMigration::STATE_OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$pipeline = wp_get_ability( 'datamachine/create-pipeline' )->execute( array( 'pipeline_name' => 'Webhook migration test' ) );
		$flow     = wp_get_ability( 'datamachine/create-flow' )->execute( array(
			'pipeline_id' => (int) $pipeline['pipeline_id'],
			'flow_name'   => 'Legacy flow',
		) );
		$flow_id  = (int) $flow['flow_id'];
		$jobs     = new Jobs();
		$table    = $jobs->get_table_name();
		$args     = array(
			'source'      => 'pipeline',
			'user_id'     => get_current_user_id(),
			'flow_id'     => $flow_id,
			'pipeline_id' => (int) $pipeline['pipeline_id'],
		);
		$parent   = $jobs->create_job( $args );
		$this->assertIsInt( $parent );
		$child = $jobs->create_job( $args + array( 'parent_job_id' => $parent ) );
		$this->assertIsInt( $child );

		$public       = array(
			'interval'        => 'manual',
			'webhook_enabled' => true,
			'settings'        => (object) array(),
		);
		$config       = $public + array(
			'webhook_secrets'         => array(
				array(
					'id'    => 'current',
					'value' => 'fake-legacy-hmac',
				),
			),
			'webhook_token'           => 'fake-legacy-bearer',
			'webhook_challenge_token' => 'fake-legacy-verify',
		);
		$legacy       = array(
			'flow'      => array( 'scheduling' => $config ),
			'unrelated' => array( 'value' => 'keep me' ),
		);
		$legacy_child = array(
			'engine_data' => $legacy,
			'task_type'   => 'fixture',
		);
		$expected     = array(
			'flow'      => array( 'scheduling' => $public ),
			'unrelated' => array( 'value' => 'keep me' ),
		);
		$this->assertSame( 1, $wpdb->update( $table, array( 'engine_data' => wp_json_encode( $legacy ) ), array( 'job_id' => $parent ) ) );
		$this->assertSame( 1, $wpdb->update( $table, array( 'engine_data' => wp_json_encode( $legacy_child ) ), array( 'job_id' => $child ) ) );
		$flow_table = ( new Flows() )->get_table_name();
		$this->assertSame( 1, $wpdb->update( $flow_table, array( 'scheduling_config' => wp_json_encode( $config ) ), array( 'flow_id' => $flow_id ) ) );

		// CLI and REST job reads consume this ability/repository boundary.
		$ability = new GetJobsAbility();
		$shown   = $ability->execute( array( 'job_id' => $parent ) );
		$listed  = $ability->execute( array(
			'flow_id' => $flow_id,
			'fields'  => array( 'job_id', 'engine_data' ),
		) );
		$this->assertNotEmpty( $shown['jobs'][0]['engine_data']['flow']['scheduling'] );
		$this->assertCount( 2, $listed['jobs'] );
		wp_cache_set( $child, $legacy_child, 'datamachine_engine_data' );
		foreach ( array( $shown, $listed, $jobs->get_children( $parent ), EngineData::retrieve( $child ) ) as $surface ) {
			$this->assertStringNotContainsString( 'fake-legacy-', wp_json_encode( $surface ) );
		}

		$migration = new WebhookCredentialsMigration();
		$first     = $migration->apply( 1 );
		$this->assertTrue( $first['success'], $first['error'] );
		$this->assertTrue( $first['progress'] );
		$this->assertFalse( $first['complete'] );
		$this->assertStringContainsString( 'fake-legacy-', $wpdb->get_var( $wpdb->prepare( 'SELECT engine_data FROM %i WHERE job_id = %d', $table, $child ) ) );
		for ( $i = 0; $i < 10; ++$i ) {
			if ( $migration->isComplete() ) {
				break;
			}
			// Recreate the migration to verify it resumes from durable state.
			$migration = new WebhookCredentialsMigration();
			$result    = $migration->apply( 10 );
			$this->assertTrue( $result['success'], $result['error'] );
		}
		$this->assertTrue( $migration->isComplete() );
		foreach ( array(
			$parent => $expected,
			$child  => array(
				'engine_data' => $expected,
				'task_type'   => 'fixture',
			),
		) as $id => $expected_json ) {
			$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT engine_data FROM %i WHERE job_id = %d', $table, $id ) );
			$this->assertJsonStringEqualsJsonString( wp_json_encode( $expected_json ), $stored );
			$this->assertMatchesRegularExpression( '/"settings":\s*\{\}/', $stored );
		}
		$this->assertFalse( wp_cache_get( $child, 'datamachine_engine_data' ) );
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT scheduling_config FROM %i WHERE flow_id = %d', $flow_table, $flow_id ) );
		$this->assertStringNotContainsString( 'fake-legacy-', $stored );
		$this->assertMatchesRegularExpression( '/"settings":\s*\{\}/', $stored );
		$decoded = json_decode( $stored, true );
		$this->assertSame( 'fake-legacy-bearer', WebhookCredentials::decrypt( $decoded['webhook_token'] ) );
		$this->assertSame( 'fake-legacy-verify', WebhookCredentials::decrypt( $decoded['webhook_challenge_token'] ) );
		$this->assertSame( 'fake-legacy-hmac', WebhookCredentials::decrypt( $decoded['webhook_secrets'][0]['value'] ) );
		$this->assertFalse( $migration->apply( 10 )['progress'] );
		$this->assertSame( $stored, $wpdb->get_var( $wpdb->prepare( 'SELECT scheduling_config FROM %i WHERE flow_id = %d', $flow_table, $flow_id ) ) );
	}
}
