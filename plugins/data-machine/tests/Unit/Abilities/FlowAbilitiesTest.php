<?php
/**
 * Flow ability tests.
 *
 * Integration coverage for the get-flows / create-flow / update-flow /
 * delete-flow / duplicate-flow abilities. Pre-#1298 these went through
 * the `FlowAbilities` proxy class; the tests now drive the abilities
 * directly via `wp_get_ability()`, matching the production CLI surface.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use WP_UnitTestCase;

class FlowAbilitiesTest extends WP_UnitTestCase {

	private int $test_pipeline_id;
	private int $test_flow_id;

	/**
	 * Set up test fixtures.
	 */
	public function set_up(): void {
		parent::set_up();

		$user_id = self::factory()->user->create(['role' => 'administrator']);
		wp_set_current_user($user_id);

		$pipeline_ability = wp_get_ability( 'datamachine/create-pipeline' );
		$flow_ability     = wp_get_ability( 'datamachine/create-flow' );

		$pipeline = $pipeline_ability->execute( [ 'pipeline_name' => 'Test Pipeline for Abilities' ] );
		$this->test_pipeline_id = $pipeline['pipeline_id'];

		$flow = $flow_ability->execute( [ 'pipeline_id' => $this->test_pipeline_id, 'flow_name' => 'Test Flow for Abilities' ] );
		$this->test_flow_id = $flow['flow_id'];
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tear_down(): void {
		parent::tear_down();
	}

	public function test_ability_registered(): void {
		$ability = wp_get_ability('datamachine/get-flows');

		$this->assertNotNull($ability);
		$this->assertSame('datamachine/get-flows', $ability->get_name());
	}

	public function test_get_all_flows(): void {
		$result = wp_get_ability('datamachine/get-flows')->execute([
			'pipeline_id' => null,
			'handler_slug' => null,
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertIsArray($result);
		$this->assertTrue($result['success']);
		$this->assertArrayHasKey('flows', $result);
		$this->assertArrayHasKey('total', $result);
		$this->assertArrayHasKey('per_page', $result);
		$this->assertArrayHasKey('offset', $result);
		$this->assertArrayHasKey('output_mode', $result);
		$this->assertArrayHasKey('filters_applied', $result);
		$this->assertEquals('full', $result['output_mode']);

		$flows = $result['flows'];
		$this->assertIsArray($flows);
		$this->assertGreaterThan(0, count($flows));

		$first_flow = $flows[0];
		$this->assertArrayHasKey('flow_id', $first_flow);
		$this->assertArrayHasKey('flow_name', $first_flow);
		$this->assertArrayHasKey('pipeline_id', $first_flow);
		$this->assertArrayHasKey('flow_config', $first_flow);
		$this->assertArrayHasKey('scheduling_config', $first_flow);
		$this->assertArrayHasKey('last_run', $first_flow);
		$this->assertArrayHasKey('last_run_status', $first_flow);
		$this->assertArrayHasKey('next_run', $first_flow);
	}

	public function test_get_flows_by_pipeline_id(): void {
		$result = wp_get_ability('datamachine/get-flows')->execute([
			'pipeline_id' => $this->test_pipeline_id,
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertTrue($result['success']);
		$this->assertArrayHasKey('flows', $result);

		$flows = $result['flows'];
		$this->assertGreaterThan(0, count($flows));

		foreach ($flows as $flow) {
			$this->assertEquals($this->test_pipeline_id, $flow['pipeline_id']);
		}

		$this->assertEquals($this->test_pipeline_id, $result['filters_applied']['pipeline_id']);
	}

	public function test_get_flows_by_step_type(): void {
		$add = static fn( string $name, string $step_type, array $settings ) => wp_get_ability( 'datamachine/create-pipeline' )->execute( [
			'pipeline_name' => $name,
			'workflow'      => [ 'steps' => [ [ 'step_type' => $step_type, 'flow_step_settings' => $settings ] ] ],
			'flow_config'   => [ 'flow_name' => $name, 'scheduling_config' => [ 'interval' => 'manual' ] ],
		] );
		$message = $add( 'Morning summary', 'message', [ 'message' => 'Say hello', 'agent' => 'mia', 'session_id' => 'chat' ] );
		$other   = $add( 'Mentions it', 'ai', [ 'user_message' => '"step_type":"message"' ] );

		$get = static fn( array $input ) => wp_get_ability( 'datamachine/get-flows' )->execute( $input + [ 'step_type' => 'message' ] );
		foreach ( [ [], [ 'output_mode' => 'list' ], [ 'pipeline_id' => $message['pipeline_id'] ] ] as $input ) {
			$found = $get( $input );
			$this->assertSame( [ (int) $message['flow_id'] ], array_column( $found['flows'], 'flow_id' ) );
			$this->assertSame( 1, $found['total'] );
		}
		$this->assertSame( 0, $get( [ 'pipeline_id' => $other['pipeline_id'] ] )['total'] );
	}

	public function test_get_flows_by_handler_slug(): void {
		$step_ability = wp_get_ability( 'datamachine/add-pipeline-step' );
		$flow_ability = wp_get_ability( 'datamachine/create-flow' );
		$step_ability->execute( [
			'pipeline_id' => $this->test_pipeline_id,
			'step_type'   => 'fetch',
		] );

		$flow = $flow_ability->execute( [
			'pipeline_id'       => $this->test_pipeline_id,
			'flow_name'         => 'RSS Test Flow',
			'scheduling_config' => [ 'interval' => 'manual' ],
			'step_configs'      => [
				'fetch' => [
					'handler_slug'   => 'rss',
					'handler_config' => [],
				],
			],
		] );

		$result = wp_get_ability('datamachine/get-flows')->execute([
			'pipeline_id' => $this->test_pipeline_id,
			'handler_slug' => 'rss',
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertTrue($result['success']);

		$flows = $result['flows'];
		$this->assertGreaterThan(0, count($flows));

		$found_test_flow = false;
		foreach ($flows as $flow_data) {
			if ($flow_data['flow_id'] === $flow['flow_id']) {
				$found_test_flow = true;
				break;
			}
		}

		$this->assertTrue($found_test_flow, 'Test flow should be in results when filtered by handler_slug');
		$this->assertEquals('rss', $result['filters_applied']['handler_slug']);
	}

	public function test_handler_slug_any_step_match(): void {
		$pipeline_ability = wp_get_ability( 'datamachine/create-pipeline' );
		$flow_ability     = wp_get_ability( 'datamachine/create-flow' );

		$pipeline = $pipeline_ability->execute( [
			'pipeline_name' => 'Multi-Handler Pipeline',
			'steps'         => [
				[
					'step_type' => 'fetch',
					'label'     => 'Fetch Step',
				],
				[
					'step_type' => 'publish',
					'label'     => 'Publish Step',
				],
			],
		] );

		// Use step_configs to set handlers through the proper API contract.
		// Passing flow_config directly gets overwritten by syncStepsToFlow.
		$flow = $flow_ability->execute( [
			'pipeline_id'  => $pipeline['pipeline_id'],
			'flow_name'    => 'Multi-Handler Flow',
			'step_configs' => [
				'fetch'   => [
					'handler_slug'   => 'rss',
					'handler_config' => [],
				],
				'publish' => [
					'handler_slug'   => 'wordpress_publish',
					'handler_config' => [],
				],
			],
		] );

		$result = wp_get_ability('datamachine/get-flows')->execute([
			'pipeline_id' => $pipeline['pipeline_id'],
			'handler_slug' => 'wordpress_publish',
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertTrue($result['success']);
		$this->assertGreaterThan(0, count($result['flows']));

		$found_flow = null;
		foreach ($result['flows'] as $flow_data) {
			if ($flow_data['flow_id'] === $flow['flow_id']) {
				$found_flow = $flow_data;
				break;
			}
		}

		$this->assertNotNull($found_flow);
		$this->assertEquals('Multi-Handler Flow', $found_flow['flow_name']);
	}

	public function test_get_flows_with_pagination(): void {
		// Create a second flow so pagination has data at offset=1
		$flow_ability = wp_get_ability( 'datamachine/create-flow' );
		$flow_ability->execute( [
			'pipeline_id' => $this->test_pipeline_id,
			'flow_name'   => 'Second Flow for Pagination',
		] );

		$result1 = wp_get_ability('datamachine/get-flows')->execute([
			'per_page' => 1,
			'offset' => 0
		]);

		$result2 = wp_get_ability('datamachine/get-flows')->execute([
			'per_page' => 1,
			'offset' => 1
		]);

		$this->assertTrue($result1['success']);
		$this->assertTrue($result2['success']);

		$this->assertEquals(1, count($result1['flows']));
		$this->assertEquals(1, count($result2['flows']));

		$this->assertEquals(0, $result1['offset']);
		$this->assertEquals(1, $result2['offset']);
	}

	public function test_get_flows_with_both_filters(): void {
		$result = wp_get_ability('datamachine/get-flows')->execute([
			'pipeline_id' => $this->test_pipeline_id,
			'handler_slug' => null,
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertTrue($result['success']);
		$this->assertGreaterThan(0, count($result['flows']));
	}

	public function test_empty_results(): void {
		$result = wp_get_ability('datamachine/get-flows')->execute([
			'pipeline_id' => 999999,
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertTrue($result['success']);
		$this->assertIsArray($result['flows']);
		$this->assertEquals(0, count($result['flows']));
		$this->assertEquals(0, $result['total']);
	}

	public function test_output_mode_full(): void {
		$result = wp_get_ability('datamachine/get-flows')->execute([
			'pipeline_id' => $this->test_pipeline_id,
			'output_mode' => 'full',
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertTrue($result['success']);
		$this->assertEquals('full', $result['output_mode']);
		$this->assertGreaterThan(0, count($result['flows']));

		$first_flow = $result['flows'][0];
		$this->assertArrayHasKey('flow_id', $first_flow);
		$this->assertArrayHasKey('flow_name', $first_flow);
		$this->assertArrayHasKey('pipeline_id', $first_flow);
		$this->assertArrayHasKey('flow_config', $first_flow);
		$this->assertArrayHasKey('scheduling_config', $first_flow);
		$this->assertArrayHasKey('last_run', $first_flow);
		$this->assertArrayHasKey('last_run_status', $first_flow);
		$this->assertArrayHasKey('next_run', $first_flow);
	}

	public function test_output_mode_summary(): void {
		$result = wp_get_ability('datamachine/get-flows')->execute([
			'pipeline_id' => $this->test_pipeline_id,
			'output_mode' => 'summary',
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertTrue($result['success']);
		$this->assertEquals('summary', $result['output_mode']);
		$this->assertGreaterThan(0, count($result['flows']));

		$first_flow = $result['flows'][0];
		$this->assertArrayHasKey('flow_id', $first_flow);
		$this->assertArrayHasKey('flow_name', $first_flow);
		$this->assertArrayHasKey('pipeline_id', $first_flow);
		$this->assertArrayHasKey('last_run_status', $first_flow);
		$this->assertArrayNotHasKey('flow_config', $first_flow);
		$this->assertArrayNotHasKey('scheduling_config', $first_flow);
		$this->assertArrayNotHasKey('next_run', $first_flow);
	}

	public function test_an_automation_is_added_by_what_it_does(): void {
		$bread    = self::factory()->category->create( array( 'name' => 'Bread' ) );
		$agent_id = ( new \DataMachine\Core\Database\Agents\Agents() )->create_if_missing( 'baker', 'Baker', get_current_user_id() );
		// An earlier test can have read the choices, before this category was one.
		\DataMachine\Abilities\HandlerAbilities::clearCache();
		$options  = wp_get_ability( 'datamachine/get-automation-options' );
		$offered  = $options->execute( array() );
		$this->assertContains( 'rss', array_column( $offered['sources'], 'type' ) );
		$this->assertContains( array( 'id' => $agent_id, 'name' => 'Baker' ), $offered['agents'] );
		( new \DataMachine\Core\Database\Agents\Agents() )->create_if_missing( 'local', 'Local', get_current_user_id(), array(), get_current_blog_id() );
		$this->assertSame( 'Local', $options->execute( array() )['agents'][0]['name'], 'Of this site, though it was made later.' );
		$this->assertSame( 'draft', $options->execute( array( 'type' => 'wordpress_publish' ) )['settings']->post_status['default'] );

		$create = static fn( array $input ): mixed => wp_get_ability( 'datamachine/create-automation' )->execute( $input + array( 'name' => 'Bread news', 'instruction' => 'Write a post.', 'schedule' => '0 9 * * 1', 'agent_id' => $agent_id ) );
		// Forms send a term's ID as text.
		$added = $create( array( 'source' => array( 'type' => 'rss', 'settings' => array( 'feed_url' => 'https://example.com/feed/' ) ), 'destination' => array( 'type' => 'wordpress_publish', 'settings' => array( 'taxonomy_category_selection' => (string) $bread ) ) ) );
		$steps = array_values( wp_get_ability( 'datamachine/get-flows' )->execute( array( 'flow_id' => $added['flow_id'] ) )['flows'][0]['flow_config'] );
		$this->assertSame( array( 'fetch', 'ai', 'publish' ), array_column( $steps, 'step_type' ) );
		$post = $steps[2]['handler_configs']['wordpress_publish'];
		$this->assertSame( array( 'draft', $bread ), array( $post['post_status'], (int) $post['taxonomy_category_selection'] ) );

		$another = static fn( array $input ): mixed => wp_get_ability( 'datamachine/add-another-automation' )->execute( $input + array( 'flow_id' => $added['flow_id'] ) );
		$oven    = $another( array( 'name' => 'Oven news', 'source_settings' => array( 'feed_url' => 'https://example.org/ovens/' ) ) );
		$flows   = array_map( static fn( int $id ): array => wp_get_ability( 'datamachine/get-flows' )->execute( array( 'flow_id' => $id ) )['flows'][0], array( $added['flow_id'], $oven['flow_id'] ) );
		$this->assertSame( $flows[0]['pipeline_id'], $flows[1]['pipeline_id'] );
		$this->assertSame( '0 9 * * 1', $flows[1]['scheduling_config']['cron_expression'] );
		$this->assertNotNull( $oven['next_run'] );
		$steps = array_values( $flows[1]['flow_config'] );
		$this->assertSame( array( 'https://example.org/ovens/', 'Write a post.', $bread ), array( $steps[0]['handler_configs']['rss']['feed_url'], $steps[1]['prompt_queue'][0]['prompt'], (int) $steps[2]['handler_configs']['wordpress_publish']['taxonomy_category_selection'] ) );
		$this->assertSame( 'https://example.com/feed/', array_values( $flows[0]['flow_config'] )[0]['handler_configs']['rss']['feed_url'] );
		$this->assertWPError( $another( array( 'name' => 'Broken', 'source_settings' => array( 'feed_url' => '' ) ) ) );

		$this->assertSame( 'invalid_settings', $create( array( 'source' => array( 'type' => 'rss', 'settings' => array() ) ) )->get_error_code() );
		$this->assertSame( 'invalid_automation', $create( array( 'schedule' => '2020-01-01 09:00' ) )->get_error_code() );
	}

	public function test_overview_says_what_each_automation_does(): void {
		$added = wp_get_ability( 'datamachine/create-pipeline' )->execute( array(
			'pipeline_name' => 'Festival news',
			'workflow'      => array( 'steps' => array(
				array( 'step_type' => 'fetch', 'handler_slugs' => array( 'rss' ), 'handler_configs' => array( 'rss' => array( 'feed_url' => 'https://example.com/feed/' ) ) ),
				array( 'step_type' => 'ai', 'user_message' => 'Write a post.' ),
				array( 'step_type' => 'publish', 'handler_slugs' => array( 'wordpress_publish' ), 'handler_configs' => array( 'wordpress_publish' => array( 'post_type' => 'post', 'post_status' => 'draft' ) ) ),
			) ),
			'flow_config'   => array( 'flow_name' => 'Daily news', 'scheduling_config' => array( 'interval' => 'cron', 'cron_expression' => '0 9 * * *' ) ),
		) );

		$sites = wp_get_ability( 'datamachine/list-automations' )->execute( array() )['sites'];
		$this->assertCount( 1, $sites );
		$news = array_column( $sites[0]['automations'], null, 'flow_id' )[ $added['flow_id'] ];
		$this->assertSame( array( 'Daily news', 'Festival news', '0 9 * * *', true ), array( $news['flow_name'], $news['group'], $news['schedule'], $news['enabled'] ) );
		$this->assertSame( 'https://example.com/feed/', $news['source']['url'] );
		$this->assertSame( 'ai', $news['work']['type'] );
		$this->assertSame( array( 'Posts', 'draft' ), array( $news['destination']['post_type'], $news['destination']['post_status'] ) );

		$run = static fn( string $site ): mixed => wp_get_ability( 'datamachine/run-on-site' )->execute( array( 'site' => $site, 'ability' => 'datamachine/pause-flow', 'input' => array( 'flow_id' => $added['flow_id'] ) ) );
		$this->assertSame( 1, $run( home_url( '/' ) )['paused'] );
		wp_get_ability( 'datamachine/update-flow-step' )->execute( array( 'flow_step_id' => $news['work']['step_id'], 'user_message' => 'Shorter: "C:\\new"' ) );
		$flow = wp_get_ability( 'datamachine/get-flows' )->execute( array( 'flow_id' => $added['flow_id'] ) )['flows'][0];
		$this->assertSame( 'Shorter: "C:\\new"', $flow['flow_config'][ $news['work']['step_id'] ]['prompt_queue'][0]['prompt'] );
		$this->assertSame( 'site_not_found', $run( 'elsewhere.example' )->get_error_code() );
	}

	public function test_output_mode_ids(): void {
		$result = wp_get_ability('datamachine/get-flows')->execute([
			'pipeline_id' => $this->test_pipeline_id,
			'output_mode' => 'ids',
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertTrue($result['success']);
		$this->assertEquals('ids', $result['output_mode']);
		$this->assertGreaterThan(0, count($result['flows']));

		$first_flow = $result['flows'][0];
		$this->assertIsInt($first_flow);
	}

	public function test_output_mode_default_is_full(): void {
		$result = wp_get_ability('datamachine/get-flows')->execute([
			'pipeline_id' => $this->test_pipeline_id,
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertTrue($result['success']);
		$this->assertEquals('full', $result['output_mode']);
	}

	public function test_output_mode_invalid_defaults_to_full(): void {
		$result = wp_get_ability('datamachine/get-flows')->execute([
			'pipeline_id' => $this->test_pipeline_id,
			'output_mode' => 'invalid_mode',
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertWPError( $result );
	}

	public function test_single_flow_with_output_modes(): void {
		$result_full = wp_get_ability('datamachine/get-flows')->execute([
			'flow_id' => $this->test_flow_id,
			'output_mode' => 'full'
		]);

		$this->assertTrue($result_full['success']);
		$this->assertEquals('full', $result_full['output_mode']);
		$this->assertEquals(1, count($result_full['flows']));
		$this->assertArrayHasKey('flow_config', $result_full['flows'][0]);

		$result_summary = wp_get_ability('datamachine/get-flows')->execute([
			'flow_id' => $this->test_flow_id,
			'output_mode' => 'summary'
		]);

		$this->assertTrue($result_summary['success']);
		$this->assertEquals('summary', $result_summary['output_mode']);
		$this->assertEquals(1, count($result_summary['flows']));
		$this->assertArrayNotHasKey('flow_config', $result_summary['flows'][0]);

		$result_ids = wp_get_ability('datamachine/get-flows')->execute([
			'flow_id' => $this->test_flow_id,
			'output_mode' => 'ids'
		]);

		$this->assertTrue($result_ids['success']);
		$this->assertEquals('ids', $result_ids['output_mode']);
		$this->assertEquals(1, count($result_ids['flows']));
		$this->assertIsInt($result_ids['flows'][0]);
	}

	public function test_permission_callback(): void {
		wp_set_current_user(0);

		$ability = wp_get_ability('datamachine/get-flows');
		$this->assertNotNull($ability);

		$result = $ability->execute([
			'pipeline_id' => null,
			'per_page' => 20,
			'offset' => 0
		]);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'ability_invalid_permissions', $result->get_error_code() );

		$user_id = self::factory()->user->create(['role' => 'administrator']);
		wp_set_current_user($user_id);
	}

	public function test_ability_not_found(): void {
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$ability = wp_get_ability('datamachine/non-existent-ability');
		$this->assertNull($ability);
	}

	public function test_delete_flow_ability_registered(): void {
		$ability = wp_get_ability('datamachine/delete-flow');

		$this->assertNotNull($ability);
		$this->assertSame('datamachine/delete-flow', $ability->get_name());
	}

	public function test_delete_flow_with_valid_id_deletes_flow(): void {
		$result = wp_get_ability('datamachine/delete-flow')->execute([
			'flow_id' => $this->test_flow_id
		]);

		$this->assertTrue($result['success']);
		$this->assertEquals($this->test_flow_id, $result['flow_id']);
		$this->assertEquals($this->test_pipeline_id, $result['pipeline_id']);
		$this->assertArrayHasKey('message', $result);

		$db_flows = new \DataMachine\Core\Database\Flows\Flows();
		$flow = $db_flows->get_flow($this->test_flow_id);
		$this->assertNull($flow);
	}

	public function test_delete_flow_with_invalid_id_returns_error(): void {
		$result = wp_get_ability('datamachine/delete-flow')->execute([
			'flow_id' => 999999
		]);

		$this->assertWPError($result);
		$this->assertStringContainsString('not found', $result->get_error_message());
	}

	public function test_delete_flow_with_zero_id_returns_error(): void {
		$result = wp_get_ability('datamachine/delete-flow')->execute([
			'flow_id' => 0
		]);

		$this->assertWPError($result);
		$this->assertStringContainsString('positive integer', $result->get_error_message());
	}

	public function test_create_flow_ability_registered(): void {
		$ability = wp_get_ability('datamachine/create-flow');

		$this->assertNotNull($ability);
		$this->assertSame('datamachine/create-flow', $ability->get_name());
	}

	public function test_create_flow_with_valid_pipeline_creates_flow(): void {
		$result = wp_get_ability('datamachine/create-flow')->execute([
			'pipeline_id' => $this->test_pipeline_id,
			'flow_name' => 'Test Created Flow'
		]);

		$this->assertTrue($result['success']);
		$this->assertArrayHasKey('flow_id', $result);
		$this->assertEquals('Test Created Flow', $result['flow_name']);
		$this->assertEquals($this->test_pipeline_id, $result['pipeline_id']);
		$this->assertArrayHasKey('flow_data', $result);
		$this->assertArrayHasKey('synced_steps', $result);
	}

	public function test_create_flow_with_invalid_pipeline_returns_error(): void {
		$result = wp_get_ability('datamachine/create-flow')->execute([
			'pipeline_id' => 999999,
			'flow_name' => 'Should Not Exist'
		]);

		$this->assertWPError($result);
		$this->assertSame('pipeline_not_found', $result->get_error_code());
		$this->assertSame(404, $result->get_error_data()['status']);
	}

	public function test_create_flow_defaults_name_to_flow(): void {
		$result = wp_get_ability('datamachine/create-flow')->execute([
			'pipeline_id' => $this->test_pipeline_id
		]);

		$this->assertTrue($result['success']);
		$this->assertEquals('Flow', $result['flow_name']);
	}

	public function test_create_flow_with_scheduling_config(): void {
		$result = wp_get_ability('datamachine/create-flow')->execute([
			'pipeline_id' => $this->test_pipeline_id,
			'flow_name' => 'Scheduled Flow',
			'scheduling_config' => ['interval' => 'manual']
		]);

		$this->assertTrue($result['success']);
		$this->assertArrayHasKey('flow_data', $result);
		$this->assertEquals('manual', $result['flow_data']['scheduling_config']['interval'] ?? null);
	}

	public function test_update_flow_ability_registered(): void {
		$ability = wp_get_ability('datamachine/update-flow');

		$this->assertNotNull($ability);
		$this->assertSame('datamachine/update-flow', $ability->get_name());
	}

	public function test_update_flow_updates_name(): void {
		$result = wp_get_ability('datamachine/update-flow')->execute([
			'flow_id' => $this->test_flow_id,
			'flow_name' => 'Updated Flow Name'
		]);

		$this->assertTrue($result['success']);
		$this->assertEquals('Updated Flow Name', $result['flow_name']);
		$this->assertEquals($this->test_flow_id, $result['flow_id']);
	}

	public function test_update_flow_requires_at_least_one_field(): void {
		$result = wp_get_ability('datamachine/update-flow')->execute([
			'flow_id' => $this->test_flow_id
		]);

		$this->assertWPError( $result );
		$this->assertSame( 'update_failed', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	public function test_update_flow_with_invalid_id_returns_error(): void {
		$result = wp_get_ability('datamachine/update-flow')->execute([
			'flow_id' => 999999,
			'flow_name' => 'Should Not Update'
		]);

		$this->assertWPError( $result );
		$this->assertSame( 'flow_not_found', $result->get_error_code() );
		$this->assertSame( 404, $result->get_error_data()['status'] );
	}

	public function test_update_flow_with_empty_name_returns_error(): void {
		$result = wp_get_ability('datamachine/update-flow')->execute([
			'flow_id' => $this->test_flow_id,
			'flow_name' => ''
		]);

		$this->assertWPError( $result );
		$this->assertSame( 'update_failed', $result->get_error_code() );
	}

	public function test_duplicate_flow_ability_registered(): void {
		$ability = wp_get_ability('datamachine/duplicate-flow');

		$this->assertNotNull($ability);
		$this->assertSame('datamachine/duplicate-flow', $ability->get_name());
	}

	public function test_duplicate_flow_same_pipeline(): void {
		$result = wp_get_ability('datamachine/duplicate-flow')->execute([
			'source_flow_id' => $this->test_flow_id
		]);

		$this->assertTrue($result['success']);
		$this->assertArrayHasKey('flow_id', $result);
		$this->assertNotEquals($this->test_flow_id, $result['flow_id']);
		$this->assertEquals($this->test_flow_id, $result['source_flow_id']);
		$this->assertEquals($this->test_pipeline_id, $result['source_pipeline_id']);
		$this->assertEquals($this->test_pipeline_id, $result['target_pipeline_id']);
		$this->assertStringContainsString('Copy of', $result['flow_name']);
	}

	public function test_duplicate_flow_with_custom_name(): void {
		$result = wp_get_ability('datamachine/duplicate-flow')->execute([
			'source_flow_id' => $this->test_flow_id,
			'flow_name' => 'My Custom Copy'
		]);

		$this->assertTrue($result['success']);
		$this->assertEquals('My Custom Copy', $result['flow_name']);
	}

	public function test_duplicate_flow_with_invalid_source_returns_error(): void {
		$result = wp_get_ability('datamachine/duplicate-flow')->execute([
			'source_flow_id' => 999999
		]);

		$this->assertWPError($result);
		$this->assertStringContainsString('not found', $result->get_error_message());
	}

	public function test_duplicate_flow_with_invalid_target_pipeline_returns_error(): void {
		$result = wp_get_ability('datamachine/duplicate-flow')->execute([
			'source_flow_id' => $this->test_flow_id,
			'target_pipeline_id' => 999999
		]);

		$this->assertWPError($result);
		$this->assertStringContainsString('not found', $result->get_error_message());
	}
}
