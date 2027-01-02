<?php
/**
 * A message step reaches an agent and takes the outcome of its chat run, or goes out through a connector.
 *
 * @package DataMachine\Tests\Unit\Core\Steps\Message
 */

namespace DataMachine\Tests\Unit\Core\Steps\Message;

use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Member_Store;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Pause_Store;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Engine\Scheduling\FlowRoutines;
use DataMachine\Tests\Unit\Support\WpAiClientTestDouble;
use WP_UnitTestCase;

require_once dirname( __DIR__, 3 ) . '/Support/WpAiClientTestDoubles.php';

class MessageStepTest extends WP_UnitTestCase {

	/** @var list<array<string,mixed>> Turns the runtime was given. */
	private array $turns = array();

	/** @var list<array<string,mixed>> Messages that went out through a connector. */
	private array $dispatched = array();

	private int $user_id;

	public function set_up(): void {
		parent::set_up();
		// Agents API commits its own transactions, which would end the test's, so run as a site does.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		self::commit_transaction();
		$GLOBALS['wpdb']->query( 'SET autocommit = 1' );
		datamachine_test_prepare_site();
		add_filter( 'agents_api_enable_default_conversation_store', array( $this, 'use_table_store' ) );
		\AgentsAPI\Core\Database\Chat\agents_api_install_conversation_tables();
		( new WP_Agent_Conversation_Member_Store() )->maybe_install_schema();
		( new WP_Agent_Conversation_Pause_Store() )->maybe_install_schema();
		\AgentsAPI\AI\Approvals\agents_get_pending_action_store()->maybe_install_schema();
		$this->user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->user_id );
	}

	public function tear_down(): void {
		WpAiClientTestDouble::reset();
		remove_filter( 'agents_api_enable_default_conversation_store', array( $this, 'use_table_store' ) );
		datamachine_test_prepare_site();
		self::delete_user( $this->user_id );
		parent::tear_down();
	}

	public function use_table_store(): string {
		return 'table';
	}

	private function create_ledger(): void {
		wp_get_ability( 'datamachine/create-agent' )->execute( array( 'agent_slug' => 'ledger', 'agent_name' => 'Ledger' ) );
		// Agents are registered when a request starts, so begin a new one.
		\WP_Agents_Registry::reset_for_tests();
		\WP_Agents_Registry::init();
	}

	/** @dataProvider outcomes */
	public function test_job_takes_the_outcome_of_the_chat_run( string $ends, bool $later, string $status, int $turns ): void {
		add_filter(
			'wp_agent_chat_handler',
			fn() => function ( array $turn ) use ( $later ): array {
				$this->turns[] = $turn;
				$result        = array( 'session_id' => $turn['session_id'] );
				return $result + ( $later ? array( 'reply' => '', 'status' => 'pending', 'completed' => false ) : array( 'reply' => 'Two invoices are late.', 'completed' => true ) );
			},
			PHP_INT_MAX
		);
		$this->create_ledger();
		$session = $this->run_ability( 'agents/create-conversation-session', array( 'agent' => 'ledger' ) )['session']['session_id'];
		$step    = static fn( string $message ): array => array(
			'step_type'          => 'message',
			'flow_step_settings' => array( 'agent' => 'ledger', 'message' => $message, 'session_id' => $session ),
		);
		$flow    = $this->run_ability( 'datamachine/create-pipeline', array(
			'pipeline_name' => 'Overdue invoices',
			'workflow'      => array( 'steps' => array( $step( 'Check the invoices.' ), $step( 'Summarize this.' ) ) ),
			'flow_config'   => array( 'flow_name' => 'Overdue invoices', 'scheduling_config' => array( 'interval' => 'manual' ) ),
		) );
		$job     = $this->run_ability( 'datamachine/run-flow', array( 'flow_id' => $flow['flow_id'] ) )['job_id'];
		$drain   = static fn() => wp_get_ability( 'datamachine/drain-job' )->execute( array( 'job_id' => $job ) );
		$drain();

		for ( $ended = 0; $later && $ended < count( $this->turns ); $ended++ ) {
			$this->assertSame( 'waiting', ( new Jobs() )->get_job( $job )['status'] );
			$turn  = $this->turns[ $ended ];
			$claim = array( $turn['run_id'], $turn['_agents_run_claim_token'] );
			WP_Agent_Chat_Run_Control::append_run_messages( ...$claim, messages: array( array( 'role' => 'assistant', 'content' => 'Two invoices are late.' ) ) );
			WP_Agent_Chat_Run_Control::set_run_status( ...$claim, status: $ends );
			$drain();
		}

		$ended_job = ( new Jobs() )->get_job( $job );
		$this->assertSame( $status, $ended_job['status'], self::why( $ended_job ) );
		$this->assertCount( $turns, $this->turns, self::why( $ended_job ) );
		$this->assertSame( 'Check the invoices.', $this->turns[0]['message'] );
		if ( 2 === $turns ) {
			$this->assertStringContainsString( 'Two invoices are late.', $this->turns[1]['message'] );
		}
	}

	/** @dataProvider messages */
	public function test_message_carries_what_an_earlier_step_found( array $settings, array $chat, array $sent ): void {
		add_filter(
			'wp_agent_chat_handler',
			fn() => function ( array $turn ): array {
				$this->turns[] = $turn;
				$session = $turn['session_id'] ?? $this->run_ability( 'agents/create-conversation-session', array( 'agent' => 'ledger' ) )['session']['session_id'];
				return array( 'session_id' => $session, 'reply' => 'Read it.', 'completed' => true );
			},
			PHP_INT_MAX
		);
		add_filter(
			'wp_agent_dispatch_message_handler',
			fn() => function ( array $input ): array {
				$this->dispatched[] = array_intersect_key( $input, array_flip( array( 'connector', 'recipient', 'message', 'attachments' ) ) );
				return array( 'sent' => true, 'connector' => $input['connector'], 'recipient' => $input['recipient'] );
			},
			PHP_INT_MAX
		);
		$item = static fn( string $title, int $id, string $text ): string => "<item><title>{$title}</title><link>https://example.com/{$id}/</link><guid>{$id}</guid><description>{$text}</description></item>";
		add_filter(
			'pre_http_request',
			static fn( $response, $args, $url ) => 'https://example.com/feed/' === $url ? array(
				'headers'  => array(),
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'cookies'  => array(),
				'body'     => '<rss version="2.0"><channel>' . $item( 'Late fees', 1, 'They go up in May.' ) . '</channel></rss>',
			) : $response,
			10,
			3
		);
		$this->create_ledger();
		$flow = $this->run_ability( 'datamachine/create-pipeline', array(
			'pipeline_name' => 'News',
			'workflow'      => array( 'steps' => array(
				array( 'step_type' => 'fetch', 'handler_slugs' => array( 'rss' ), 'handler_configs' => array( 'rss' => array( 'feed_url' => 'https://example.com/feed/' ) ) ),
				array( 'step_type' => 'message', 'flow_step_settings' => $settings ),
			) ),
			'flow_config'   => array( 'flow_name' => 'News', 'scheduling_config' => array( 'interval' => 'manual' ) ),
		) );
		$job  = $this->run_ability( 'datamachine/run-flow', array( 'flow_id' => $flow['flow_id'] ) )['job_id'];
		wp_get_ability( 'datamachine/drain-job' )->execute( array( 'job_id' => $job ) );

		$ended_job = ( new Jobs() )->get_job( $job );
		$this->assertSame( 'completed', $ended_job['status'], self::why( $ended_job ) );
		$this->assertSame( $chat, array_column( $this->turns, 'message' ) );
		$this->assertSame( $sent, $this->dispatched );
	}

	/** @dataProvider sources */
	public function test_agent_gets_each_source_item_once( int $max_items, string $message, array $runs ): void {
		add_filter(
			'wp_agent_chat_handler',
			fn() => function ( array $turn ): array {
				$this->turns[] = $turn;
				$session = $this->run_ability( 'agents/create-conversation-session', array( 'agent' => 'ledger' ) )['session']['session_id'];
				return array( 'session_id' => $session, 'reply' => 'Read it.', 'completed' => true );
			},
			PHP_INT_MAX
		);
		add_filter(
			'pre_http_request',
			static fn( $response, $args, $url ) => 'https://example.com/feed/' === $url ? array(
				'headers'  => array(),
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'cookies'  => array(),
				'body'     => '<rss version="2.0"><channel><item><title>One</title><guid>1</guid></item><item><title>Two</title><guid>2</guid></item></channel></rss>',
			) : $response,
			10,
			3
		);
		$this->create_ledger();
		$flow = $this->run_ability( 'datamachine/create-pipeline', array(
			'pipeline_name' => 'News',
			'workflow'      => array( 'steps' => array(
				array( 'step_type' => 'fetch', 'handler_slugs' => array( 'rss' ), 'handler_configs' => array( 'rss' => array( 'feed_url' => 'https://example.com/feed/', 'max_items' => $max_items ) ) ),
				array( 'step_type' => 'message', 'flow_step_settings' => array( 'agent' => 'ledger', 'message' => $message ) ),
			) ),
			'flow_config'   => array( 'flow_name' => 'News', 'scheduling_config' => array( 'interval' => 'manual' ) ),
		) );
		foreach ( $runs as $titles ) {
			$this->turns = array();
			$job         = $this->run_ability( 'datamachine/run-flow', array( 'flow_id' => $flow['flow_id'] ) )['job_id'];
			wp_get_ability( 'datamachine/drain-job' )->execute( array( 'job_id' => $job ) );
			preg_match_all( '/One|Two/', implode( ' ', array_column( $this->turns, 'message' ) ), $sent );
			sort( $sent[0] );
			$this->assertSame( $titles, $sent[0] );
		}
	}

	public static function sources(): array {
		return array(
			'one per run'         => array( 1, 'Explain {{title}}.', array( array( 'One' ), array( 'Two' ), array() ) ),
			'all in one message'  => array( 0, 'What matters here?', array( array( 'One', 'Two' ), array() ) ),
		);
	}

	public function test_agent_proposes_an_automation_and_answers_in_the_same_chat_once_approved(): void {
		add_filter(
			'wp_agent_chat_handler',
			fn() => function ( array $turn ): array {
				$this->turns[] = $turn;
				return array( 'session_id' => $turn['session_id'], 'reply' => 'All paid.', 'completed' => true );
			},
			PHP_INT_MAX
		);
		add_filter( 'agents_api_execution_principal', static fn() => WP_Agent_Execution_Principal::user_session( get_current_user_id(), WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID ) );
		$this->create_ledger();
		$session = $this->run_ability( 'agents/create-conversation-session', array( 'agent' => 'ledger' ) )['session']['session_id'];
		$propose = fn( array $change = array() ): array => $this->run_ability( 'datamachine/run-agent-tool', array(
			'agent_slug' => 'ledger',
			'tool'       => 'create_automation',
			'parameters' => $change + array( 'name' => "Ann's check", 'instruction' => 'Who is "late"? C:\\new @ledger', 'schedule' => '0 9 * * 1' ),
		) );
		$flows   = fn(): array => $this->run_ability( 'datamachine/get-flows', array( 'step_type' => 'message' ) )['flows'];

		$this->assertStringContainsString( 'Nothing was added.', $propose()['error'] );
		add_filter( 'agents_api_current_session_id', static fn(): string => $session );
		$this->assertFalse( $propose( array( 'schedule' => 'every Monday' ) )['success'] );
		$this->assertStringContainsString( 'has passed', $propose( array( 'schedule' => '2020-01-06 09:00' ) )['error'] );
		$this->assertFalse( $propose( array( 'schedule' => '2099-02-30 09:00' ) )['success'], 'That day does not exist.' );
		update_option( 'timezone_string', 'America/New_York' );
		$single = $propose( array( 'schedule' => '2099-01-05 09:00' ) )['result']['payload'];
		$this->assertStringContainsString( 'It runs once, on Monday, January 5, 2099 at 9:00 am.', $single['summary'] );
		$once = (int) $this->run_ability( 'agents/resolve-pending-action', array( 'action_id' => $single['action_id'], 'decision' => 'accepted' ) )['result']['flow_id'];
		$this->assertStringStartsWith( '2099-01-05 14:00', (string) FlowRoutines::next_run( $once ) );
		$this->run_ability( 'datamachine/delete-flow', array( 'flow_id' => $once ) );
		update_option( 'timezone_string', '' );
		$request = $propose()['result']['payload'];
		$this->assertSame( $session, $request['session_id'] );
		// What a tool holds itself names it, for approval settings per tool.
		$tool_of = static fn( string $id ): ?string => \AgentsAPI\AI\Approvals\agents_get_pending_action_store()->get( $id )->get_metadata()['tool'] ?? null;
		$this->assertSame( 'create_automation', $tool_of( $request['action_id'] ) );
		$approve = array( 'action_id' => $request['action_id'], 'decision' => 'accepted' );
		$this->assertSame( array(), $flows() );

		// Someone who manages the site but isn't in the conversation can't have it run there as them.
		$outsider = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $outsider );
		$refused = wp_get_ability( 'agents/resolve-pending-action' )->execute( $approve );
		self::delete_user( $outsider );
		wp_set_current_user( $this->user_id );
		$this->assertWPError( $refused );

		$flow_id = $this->run_ability( 'agents/resolve-pending-action', $approve )['result']['flow_id'];
		$flow    = $flows()[0];
		$this->assertSame( array( $flow_id, "Ann's check", $this->user_id ), array( (int) $flow['flow_id'], $flow['flow_name'], (int) ( new Flows() )->get_flow( $flow_id )['user_id'] ) );
		$this->assertSame( 'Monday 09:00', wp_date( 'l H:i', strtotime( FlowRoutines::next_run( $flow_id ) . ' UTC' ) ) );

		$job = $this->run_ability( 'datamachine/run-flow', array( 'flow_id' => $flow_id ) )['job_id'];
		wp_get_ability( 'datamachine/drain-job' )->execute( array( 'job_id' => $job ) );
		$this->assertSame( 'completed', ( new Jobs() )->get_job( $job )['status'] );
		$this->assertSame( array( $session, 'Who is "late"? C:\\new @ledger' ), array( $this->turns[0]['session_id'], $this->turns[0]['message'] ) );
	}

	/** What a bot sets up can also write posts by itself, from what is new in a feed. */
	public function test_agent_proposes_an_automation_that_turns_a_feed_into_posts(): void {
		add_filter( 'agents_api_execution_principal', static fn() => WP_Agent_Execution_Principal::user_session( get_current_user_id(), WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID ) );
		$this->create_ledger();
		( new \DataMachine\Core\Database\Agents\Agents() )->update_agent( (int) ( new \DataMachine\Core\Database\Agents\Agents() )->get_by_slug( 'ledger' )['agent_id'], array( 'agent_config' => array( 'default_provider' => 'openai', 'default_model' => 'gpt-test' ) ) );
		$session = $this->run_ability( 'agents/create-conversation-session', array( 'agent' => 'ledger' ) )['session']['session_id'];
		add_filter( 'agents_api_current_session_id', static fn(): string => $session );
		// The site publishes unless told otherwise, which nobody in the conversation chose.
		update_option( 'datamachine_handler_defaults', array( 'wordpress_publish' => array( 'post_status' => 'publish' ) ) );
		\DataMachine\Abilities\HandlerAbilities::clearSiteDefaultsCache();
		$tool    = fn( string $name, array $input ): array => $this->run_ability( 'datamachine/run-agent-tool', array( 'agent_slug' => 'ledger', 'tool' => $name, 'parameters' => $input ) );
		$propose = static fn( array $source, array $destination ): array => $tool( 'create_automation', array(
			'name'        => 'Fee news',
			'instruction' => 'Write a short post about this.',
			'schedule'    => '0 9 * * *',
			'source'      => array( 'type' => 'rss', 'settings' => $source ),
			'destination' => array( 'type' => 'wordpress_publish', 'settings' => $destination ),
		) );

		$options = $tool( 'list_automation_options', array() )['result'];
		$this->assertContains( 'rss', array_column( $options['sources'], 'type' ) );
		$this->assertContains( 'wordpress_publish', array_column( $options['destinations'], 'type' ) );
		$this->assertTrue( $tool( 'list_automation_options', array( 'type' => 'rss' ) )['result']['settings']->feed_url['required'] );

		$feed = array( 'feed_url' => 'https://example.com/feed/' );
		foreach ( array(
			'needs the setting feed_url'  => array( array(), array() ),
			'has no setting colour'       => array( $feed + array( 'colour' => 'red' ), array() ),
			"doesn't take that value"     => array( $feed, array( 'post_status' => 'printed' ) ),
		) as $said => $given ) {
			$this->assertStringContainsString( $said, $propose( ...$given )['error'] );
		}
		$this->assertStringContainsString( 'goes out without anyone reviewing it first', $propose( $feed, array( 'post_status' => 'publish' ) )['result']['payload']['summary'] );
		$request = $propose( $feed, array() )['result']['payload'];
		$this->assertStringContainsString( 'https://example.com/feed/', $request['summary'] );
		$this->assertStringContainsString( 'saved as drafts', $request['summary'] );
		$flow_id = (int) $this->run_ability( 'agents/resolve-pending-action', array( 'action_id' => $request['action_id'], 'decision' => 'accepted' ) )['result']['flow_id'];
		$this->assertSame( $this->user_id, (int) ( new Flows() )->get_flow( $flow_id )['user_id'] );

		add_filter(
			'pre_http_request',
			static fn( $response, $args, $url ) => 'https://example.com/feed/' === $url ? array(
				'headers'  => array(),
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'cookies'  => array(),
				'body'     => '<rss version="2.0"><channel><item><title>Late fees</title><link>https://example.com/1/</link><guid>1</guid><description>They go up in May.</description></item></channel></rss>',
			) : $response,
			10,
			3
		);
		$asked = array();
		WpAiClientTestDouble::reset();
		WpAiClientTestDouble::set_response_callback( static function ( array $request ) use ( &$asked ): array {
			$asked[] = (string) wp_json_encode( $request['messages'] ?? $request );
			return array( 'success' => true, 'data' => array( 'content' => '', 'tool_calls' => array( array( 'id' => 'call_1', 'name' => 'wordpress_publish', 'parameters' => array( 'title' => 'Fees go up', 'content' => '<p>From May.</p>' ) ) ) ) );
		} );
		$job = $this->run_ability( 'datamachine/run-flow', array( 'flow_id' => $flow_id ) )['job_id'];
		wp_get_ability( 'datamachine/drain-job' )->execute( array( 'job_id' => $job ) );
		$ended = ( new Jobs() )->get_job( $job );
		$posts = get_posts( array( 'post_status' => 'any', 'title' => 'Fees go up' ) );
		$this->assertCount( 1, $posts, self::why( $ended ) );
		$this->assertSame( 'draft', $posts[0]->post_status );
		$this->assertStringContainsString( 'Write a short post about this.', $asked[0] );
		$this->assertStringContainsString( 'They go up in May.', $asked[0] );
	}

	/** The abilities behind automations are tools too, and change nothing until someone approves. */
	public function test_agent_changes_automations_only_once_approved(): void {
		add_filter( 'agents_api_execution_principal', static fn() => WP_Agent_Execution_Principal::user_session( get_current_user_id(), WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID ) );
		$this->create_ledger();
		$agents   = new \DataMachine\Core\Database\Agents\Agents();
		$agent_id = (int) $agents->get_by_slug( 'ledger' )['agent_id'];
		$names    = array( 'get-flows', 'create-pipeline', 'update-flow', 'run-flow', 'delete-flow' );
		$agents->update_agent( $agent_id, array( 'agent_config' => array( 'tool_policy' => array( 'mode' => 'allow', 'tools' => array_map( static fn( string $name ): string => "datamachine/{$name}", $names ) ) ) ) );
		$tools = array_column( $this->run_ability( 'datamachine/list-agent-tools', array( 'agent_slug' => 'ledger' ) )['tools'], 'readonly', 'ability' );
		$this->assertSame( array( true, false ), array( $tools['datamachine/get-flows'], $tools['datamachine/create-pipeline'] ) );

		$use     = fn( string $ability, array $input ): array => $this->run_ability( 'datamachine/run-agent-tool', array( 'agent_slug' => 'ledger', 'tool' => "wpab__datamachine__{$ability}", 'parameters' => $input ) );
		$approve = fn( array $held ): array => $this->run_ability( 'agents/resolve-pending-action', array( 'action_id' => $held['payload']['action_id'], 'decision' => 'accepted' ) )['result'];
		$flows   = static fn(): array => ( new Flows() )->get_all_flows();
		$input   = array(
			'pipeline_name' => 'Late fees',
			'workflow'      => array( 'steps' => array(
				array( 'step_type' => 'fetch', 'handler_slugs' => array( 'rss' ), 'handler_configs' => array( 'rss' => array( 'feed_url' => 'https://example.com/feed' ) ) ),
				array( 'step_type' => 'publish', 'handler_slugs' => array( 'wordpress_publish' ), 'handler_configs' => array( 'wordpress_publish' => array( 'post_status' => 'publish' ) ) ),
			) ),
			'flow_config'   => array( 'flow_name' => 'Late fees', 'scheduling_config' => array( 'interval' => 'cron', 'cron_expression' => '0 9 * * 1' ) ),
		);

		$held    = $use( 'create-pipeline', $input );
		$summary = $held['payload']['summary'];
		foreach ( array( 'Add the automation “Late fees”', 'https://example.com/feed', 'post status: publish', 'Runs Monday' ) as $said ) {
			$this->assertStringContainsString( $said, $summary );
		}
		$this->assertSame( array(), $flows() );
		// It creates the automation all the same, so asking for a check is no way around approval.
		$this->assertSame( 'approval_required', $use( 'create-pipeline', $input + array( 'validate_only' => true ) )['type'] );
		$this->assertSame( array(), $flows() );

		$action = \AgentsAPI\AI\Approvals\agents_get_pending_action_store()->get( $held['payload']['action_id'] );
		$this->assertSame( 'wpab__datamachine__create-pipeline', $action->get_metadata()['tool'] );
		$flow_id = (int) $approve( $held )['flow_id'];
		$this->assertSame( array( 'Late fees', $agent_id, $this->user_id ), array( $flows()[0]['flow_name'], (int) $flows()[0]['agent_id'], (int) $flows()[0]['user_id'] ) );

		foreach ( array( 'run-flow' => 'Run the automation now “Late fees”.', 'delete-flow' => 'Delete the automation “Late fees”.' ) as $ability => $said ) {
			$held = $use( $ability, array( 'flow_id' => $flow_id ) );
			$this->assertSame( $said, $held['payload']['summary'] );
		}
		$this->assertCount( 1, $flows() );
		$this->assertSame( array(), ( new Jobs() )->get_jobs_for_flow( $flow_id ) );
		$approve( $held );
		$this->assertSame( array(), $flows() );
	}

	public function test_an_automation_answers_only_in_a_conversation_its_owner_can_open(): void {
		$this->create_ledger();
		$session = $this->run_ability( 'agents/create-conversation-session', array( 'agent' => 'ledger' ) )['session']['session_id'];
		$input   = fn( string $slug ): array => array(
			'name'        => 'Digest',
			'instruction' => 'Sum it up.',
			'schedule'    => '0 9 * * 1',
			'agent_id'    => ( new \DataMachine\Core\Database\Agents\Agents() )->create_if_missing( $slug, $slug, get_current_user_id() ),
			'session_id'  => $session,
		);
		$flow = $this->run_ability( 'datamachine/create-automation', $input( 'ledger' ) )['flow_id'];
		$this->assertSame( $session, current( ( new Flows() )->get_flow( $flow )['flow_config'] )['flow_step_settings']['session_id'] );

		$outsider = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $outsider );
		$refused = wp_get_ability( 'datamachine/create-automation' )->execute( $input( 'theirs' ) );
		self::delete_user( $outsider );
		wp_set_current_user( $this->user_id );
		$this->assertWPError( $refused );
		$this->assertSame( 'conversation_forbidden', $refused->get_error_code() );
	}

	public static function messages(): array {
		$found = "Late fees\nhttps://example.com/1/\nThey go up in May.";
		$out   = array( 'connector' => 'example', 'recipient' => 'room-42' );
		return array(
			'to an agent'            => array( array( 'agent' => 'ledger', 'message' => 'What matters here?' ), array( "What matters here?\n\n" . $found ), array() ),
			'to an agent, placed'    => array( array( 'agent' => 'ledger', 'message' => 'Explain {{title}}.' ), array( 'Explain Late fees.' ), array() ),
			'to a connector'         => array( $out + array( 'message' => 'News:' ), array(), array( $out + array( 'message' => "News:\n\n" . $found ) ) ),
			'to a connector, placed' => array(
				$out + array( 'message' => '<@42> {{title}}: {{metadata.source_url}}{{metadata.missing}}', 'options' => '{"attachments":[{"url":"https://example.com/a.png"}]}' ),
				array(),
				array( $out + array( 'message' => '<@42> Late fees: https://example.com/1/', 'attachments' => array( array( 'url' => 'https://example.com/a.png' ) ) ) ),
			),
		);
	}

	public static function outcomes(): array {
		return array(
			'reply within the request' => array( 'completed', false, 'completed', 2 ),
			'reply later'              => array( 'completed', true, 'completed', 2 ),
			'failed later'             => array( 'failed', true, 'failed', 1 ),
			'cancelled later'          => array( 'cancelled', true, 'cancelled', 1 ),
		);
	}

	/** Short enough that CI logs don't cut it off. */
	private static function why( array $job ): string {
		return sprintf( '%s: %s', $job['status_reason'] ?? '', $job['engine_data']['error_message'] ?? '' );
	}

	private function run_ability( string $name, array $input ): array {
		$result = wp_get_ability( $name )->execute( $input );
		$this->assertNotWPError( $result );
		return $result;
	}
}
