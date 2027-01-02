<?php
/**
 * Automation abilities against saved flows and the real RSS fetch step.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use WP_UnitTestCase;

class AutomationAbilitiesTest extends WP_UnitTestCase {

	private int $agent_id;
	private const FEED = 'https://example.com/feed/';

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->agent_id = ( new Agents() )->create_if_missing( 'news-reader', 'News Reader', get_current_user_id(), array(
			'tool_policy' => array( 'mode' => 'allow', 'tools' => array( 'datamachine/update-automation' ) ),
		) );
		add_filter( 'pre_http_request', array( $this, 'serve_feed' ), 10, 3 );
	}

	private array $feed_items = array();
	private int $feed_status = 200;

	public function serve_feed( $response, array $args, string $url ) {
		if ( self::FEED !== $url ) {
			return $response;
		}
		$xml = '<rss version="2.0"><channel><title>News</title>';
		foreach ( $this->feed_items as $id => $title ) {
			$xml .= sprintf( '<item><guid>%s</guid><title>%s</title></item>', $id, $title );
		}
		return array( 'headers' => array(), 'response' => array( 'code' => $this->feed_status ), 'body' => $xml . '</channel></rss>' );
	}

	public function test_first_fetch_can_include_backlog_or_start_from_now(): void {
		$this->feed_items = array( 'rye' => 'Rye', 'wheat' => 'Wheat' );
		$backlog = $this->create();
		$now = $this->create( array( 'start_from_now' => true, 'source' => $this->source( array( 'max_items' => 1 ) ) ) );
		$this->feed_items['oat'] = 'Oat';

		$this->assertSame( 3, $this->fetch_packets( $backlog['flow_id'] ) );
		$this->assertSame( 1, $this->fetch_packets( $now['flow_id'] ) );
		$this->assertSame( array( 'oat' ), $this->never_processed( $now['flow_id'] ) );
		$this->assertNull( $now['next_run'] );
		$this->assertFalse( ( new Flows() )->get_flow( $now['flow_id'] )['scheduling_config']['enabled'] );
	}

	public function test_changing_a_filter_sends_only_what_was_still_to_be_sent(): void {
		// With the first filter, rye was sent and oat wasn't yet. Wheat didn't match.
		$this->feed_items = array( 'rye' => 'Rye bread', 'wheat' => 'Wheat bread', 'oat' => 'Oat and rye bread' );
		$flow_id = $this->create( array( 'source' => $this->source( array( 'search' => 'rye' ) ) ) )['flow_id'];
		$before = ( new Flows() )->get_flow( $flow_id );
		$step_id = array_key_first( $before['flow_config'] );
		$this->execute( 'mark-items-processed', array( 'flow_step_id' => $step_id, 'source_type' => 'rss', 'item_identifiers' => array( 'rye' ) ) );

		$updated = $this->execute( 'update-automation', array( 'flow_id' => $flow_id, 'source' => array( 'type' => 'rss', 'settings' => array( 'search' => 'bread' ) ) ) );
		$after = ( new Flows() )->get_flow( $flow_id );
		$this->assertSame( $flow_id, $updated['flow_id'] );
		$this->assertSame( array_keys( $before['flow_config'] ), array_keys( $after['flow_config'] ) );
		$this->assertSame( array( 'oat' ), $this->never_processed( $flow_id ) );
		$this->assertSame( 1, $this->fetch_packets( $flow_id ) );
	}

	public function test_failed_baseline_read_adds_nothing(): void {
		$this->feed_status = 503;
		$flows = new Flows();
		$pipelines = new Pipelines();
		$before = array( $flows->get_all_flows(), $pipelines->get_all_pipelines() );
		$result = wp_get_ability( 'datamachine/create-automation' )->execute( $this->input( array( 'start_from_now' => true ) ) );
		$this->assertWPError( $result );
		$this->assertSame( 'handler_fetch_failed', $result->get_error_code() );
		$this->assertSame( $before, array( $flows->get_all_flows(), $pipelines->get_all_pipelines() ) );
	}

	public function test_a_private_conversation_is_refused_for_another_user(): void {
		add_filter( 'agents_api_enable_default_conversation_store', array( $this, 'table_store' ) );
		try {
			\AgentsAPI\Core\Database\Chat\agents_api_install_conversation_tables();
			// The store is there once an agent is registered, which happens when a request starts.
			\WP_Agents_Registry::reset_for_tests();
			\WP_Agents_Registry::init();
			$session = wp_get_ability( 'agents/create-conversation-session' )->execute( array() );
			$this->assertNotWPError( $session );
			$input = array( 'session_id' => $session['session']['session_id'] );
			$flow_id = $this->create( $input )['flow_id'];
			$steps = array_values( ( new Flows() )->get_flow( $flow_id )['flow_config'] );
			$this->assertSame( $input['session_id'], $steps[1]['flow_step_settings']['session_id'] );

			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$this->agent_id = ( new Agents() )->create_if_missing( 'another-reader', 'Another Reader', get_current_user_id() );
			$result = wp_get_ability( 'datamachine/create-automation' )->execute( $this->input( $input ) );
			$this->assertWPError( $result );
			$this->assertSame( 'conversation_forbidden', $result->get_error_code() );
		} finally {
			remove_filter( 'agents_api_enable_default_conversation_store', array( $this, 'table_store' ) );
		}
	}

	public function table_store(): string {
		return 'table';
	}

	public function test_agent_update_waits_for_approval(): void {
		$flow_id = $this->create()['flow_id'];
		\AgentsAPI\AI\Approvals\agents_get_pending_action_store()->maybe_install_schema();
		$pending = $this->execute( 'run-agent-tool', array(
			'agent_slug' => 'news-reader',
			'tool' => 'wpab__datamachine__update-automation',
			'parameters' => array( 'flow_id' => $flow_id, 'name' => 'Morning news', 'source' => null ),
		) );
		$this->assertTrue( $pending['staged'] ?? false, wp_json_encode( $pending ) );
		$this->assertStringContainsString( 'Rename it to “Morning news”', $pending['payload']['summary'] );
		$this->assertStringContainsString( 'Remove its source', $pending['payload']['summary'] );
		$this->assertSame( 'News', ( new Flows() )->get_flow( $flow_id )['flow_name'] );
	}

	public function test_removing_and_adding_a_source_preserves_the_flow_and_work_step(): void {
		$flow_id = $this->create()['flow_id'];
		$flows = new Flows();
		$before = $flows->get_flow( $flow_id );
		$work_id = array_key_last( $before['flow_config'] );
		$update = fn( array $input ) => $this->execute( 'update-automation', array( 'flow_id' => $flow_id ) + $input );
		$this->assertSame( $flow_id, $update( array( 'source' => null ) )['flow_id'] );
		$this->assertSame( array( $work_id ), array_keys( $flows->get_flow( $flow_id )['flow_config'] ) );
		$this->assertSame( 0, $flows->get_flow( $flow_id )['flow_config'][ $work_id ]['execution_order'] );
		$this->assertSame( $flow_id, $update( array( 'source' => $this->source() ) )['flow_id'] );
		$after = $flows->get_flow( $flow_id );
		$this->assertSame( array( 'fetch', 'message' ), array_column( $after['flow_config'], 'step_type' ) );
		$this->assertSame( $before['flow_config'][ $work_id ], $after['flow_config'][ $work_id ] );
		$this->assertSame( $before['user_id'], $after['user_id'] );
		$this->assertSame( $before['scheduling_config'], $after['scheduling_config'] );
	}

	public function test_update_changes_name_instruction_and_schedule_without_resuming(): void {
		$flow_id = $this->create()['flow_id'];
		$flows   = new Flows();
		$before  = $flows->get_flow( $flow_id );
		$updated = $this->execute( 'update-automation', array(
			'flow_id'     => $flow_id,
			'name'        => 'Morning news',
			'instruction' => 'List the headlines.',
			'schedule'    => '0 10 * * *',
		) );
		$after   = $flows->get_flow( $flow_id );
		$work_id = array_key_last( $before['flow_config'] );
		$this->assertSame( $flow_id, $updated['flow_id'] );
		$this->assertNull( $updated['next_run'] );
		$this->assertSame( 'Morning news', $after['flow_name'] );
		$this->assertSame( 'List the headlines.', $after['flow_config'][ $work_id ]['flow_step_settings']['message'] );
		$this->assertSame( '0 10 * * *', $after['scheduling_config']['cron_expression'] );
		$this->assertFalse( $after['scheduling_config']['enabled'] );
		$this->assertSame( $before['user_id'], $after['user_id'] );
	}

	public function test_options_have_boolean_readiness(): void {
		$options = $this->execute( 'get-automation-options', array() );
		$this->assertNotEmpty( $options['sources'] );
		$this->assertNotEmpty( $options['destinations'] );
		foreach ( array_merge( $options['sources'], $options['destinations'] ) as $option ) {
			$this->assertIsBool( $option['ready'], $option['type'] );
		}
		$this->assertTrue( $this->execute( 'get-automation-options', array( 'type' => 'rss' ) )['ready'] );
	}

	public function test_invalid_source_patch_leaves_other_fields_unchanged(): void {
		$flow_id = $this->create()['flow_id'];
		$flows = new Flows();
		$before = $flows->get_flow( $flow_id );
		$result = wp_get_ability( 'datamachine/update-automation' )->execute( array(
			'flow_id' => $flow_id,
			'name' => 'Changed',
			'instruction' => 'Different instructions.',
			'schedule' => '0 10 * * *',
			'source' => array( 'type' => 'rss', 'settings' => array( 'unknown' => 'invalid' ) ),
		) );
		$this->assertWPError( $result );
		$this->assertSame( $before, $flows->get_flow( $flow_id ) );
	}

	private function fetch_packets( int $flow_id ): int {
		$job = $this->execute( 'run-flow', array( 'flow_id' => $flow_id ) )['job_id'];
		// Execute the real fetch, stopping before the agent is asked to reply.
		wp_get_ability( 'datamachine/drain-job' )->execute( array( 'job_id' => $job, 'step_budget' => 1 ) );
		return datamachine_get_engine_data( $job )['run_metrics']['counts']['fetch_packets'];
	}

	private function never_processed( int $flow_id ): array {
		return $this->execute( 'processed-items-find-never-processed', array(
			'flow_step_id' => array_key_first( ( new Flows() )->get_flow( $flow_id )['flow_config'] ),
			'source_type' => 'rss',
			'candidate_identifiers' => array( 'rye', 'wheat', 'oat' ),
		) )['never_processed'];
	}

	private function input( array $input ): array {
		return $input + array( 'name' => 'News', 'instruction' => 'Summarize the news.', 'schedule' => '0 9 * * *', 'agent_id' => $this->agent_id, 'paused' => true, 'source' => $this->source() );
	}

	private function source( array $settings = array() ): array {
		return array( 'type' => 'rss', 'settings' => array( 'feed_url' => self::FEED ) + $settings );
	}

	private function create( array $input = array() ): array {
		return $this->execute( 'create-automation', $this->input( $input ) );
	}

	private function execute( string $ability, array $input ): array {
		$result = wp_get_ability( 'datamachine/' . $ability )->execute( $input );
		$this->assertNotWPError( $result );
		return $result;
	}
}
