<?php
/**
 * Staged actions run through their handlers once they are approved.
 *
 * @package DataMachine\Tests\Unit\Engine\AI\Actions
 */

namespace DataMachine\Tests\Unit\Engine\AI\Actions;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Receipt;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\Publish\SendEmailAbility;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Engine\AI\Actions\PendingActionHandler;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use WP_UnitTestCase;

use function AgentsAPI\AI\Approvals\agents_get_pending_action_store;
use function AgentsAPI\AI\Approvals\agents_resolve_pending_action;
use function AgentsAPI\AI\Approvals\agents_set_approval_mode;
use function DataMachine\Engine\AI\datamachine_build_loop_tool_executor;

class PendingActionHandlersTest extends WP_UnitTestCase {

	private int $admin_id;

	// Before each test's transaction, where WordPress would create it as a temporary table.
	public static function wpSetUpBeforeClass(): void {
		\AgentsAPI\AI\Approvals\agents_get_pending_action_store()->maybe_install_schema();
	}

	public function set_up(): void {
		parent::set_up();
		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		add_filter( 'agents_api_execution_principal', array( $this, 'principal' ) );
	}

	public function principal(): WP_Agent_Execution_Principal {
		return WP_Agent_Execution_Principal::user_session( get_current_user_id(), WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID );
	}

	public function test_handler_applies_only_the_approved_input_and_only_once(): void {
		$applied = array();
		$handler = new PendingActionHandler(
			static function ( array $input ) use ( &$applied ): string {
				$applied[] = $input;
				return 'done';
			}
		);
		$input   = array( 'amount' => 5 );
		$accept  = WP_Agent_Approval_Decision::accepted();
		$receipt = new WP_Agent_Pending_Action_Receipt( 'act_1', 'test_kind', $input, 'user:1' );
		$context = array( 'receipt' => $receipt );

		$this->assertWPError( $handler->handle_pending_action( $this->action( $input ), $accept ) );
		$this->assertWPError( $handler->handle_pending_action( $this->action( array( 'amount' => 500 ) ), $accept, array(), $context ) );
		$this->assertSame( array(), $applied );

		$this->assertSame( 'done', $handler->handle_pending_action( $this->action( $input ), $accept, array(), $context ) );
		$this->assertWPError( $handler->handle_pending_action( $this->action( $input ), $accept, array(), $context ) );
		$this->assertSame( array( $input ), $applied );
	}

	public function test_action_staged_by_a_tool_belongs_to_the_running_conversation(): void {
		$tool     = array(
			'name'          => 'test_tool',
			'description'   => 'Test.',
			'parameters'    => array( 'a' => array( 'type' => 'integer' ) ),
			'action_policy' => 'preview',
			'action_kind'   => 'test_kind',
		);
		$executor = datamachine_build_loop_tool_executor( array( 'test_tool' => $tool ), array( 'client_context' => array( 'session_id' => 'from-client' ) ), 'chat' );
		$staged   = $executor->executeWP_Agent_Tool_Call( array( 'tool_name' => 'test_tool', 'parameters' => array( 'a' => 1 ) ), $tool, array( 'session_id' => 'conversation-1' ) );
		$outside  = PendingActionHelper::stage( array( 'kind' => 'test_kind', 'summary' => 'Try.', 'apply_input' => array( 'a' => 1 ) ) );
		$store    = agents_get_pending_action_store();

		$this->assertSame( 'conversation-1', $store->get( $staged['action_id'] )->get_session_id() );
		$this->assertNull( $store->get( $outside['action_id'] )->get_session_id() );
	}

	public function test_failed_apply_is_announced_as_failed(): void {
		add_filter(
			'wp_agent_pending_action_handlers',
			static fn( array $handlers ): array => $handlers + array( 'test_kind' => new PendingActionHandler( static fn() => new \WP_Error( 'nope', 'It broke.' ) ) )
		);
		$statuses = array();
		add_action(
			'wp_agent_pending_action_resolved',
			static function ( WP_Agent_Pending_Action $action ) use ( &$statuses ): void {
				$statuses[] = $action->get_status();
			}
		);

		$staged = PendingActionHelper::stage( array( 'kind' => 'test_kind', 'summary' => 'Try.', 'apply_input' => array( 'a' => 1 ) ) );
		$result = $this->resolve( $staged['action_id'] );

		$this->assertWPError( $result );
		$this->assertSame( array( 'failed' ), $statuses );
	}

	public function test_only_the_named_person_approves_an_email_and_it_is_sent_once(): void {
		$person = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_user_by( 'id', $person )->add_cap( 'datamachine_send_site_email' );
		$sent = 0;
		add_filter(
			'pre_wp_mail',
			static function () use ( &$sent ): bool {
				++$sent;
				return true;
			}
		);
		$staged = ( new SendEmailAbility() )->execute(
			array(
				'to'           => 'recipient@example.com',
				'subject'      => 'Approval test',
				'body'         => 'Approved body',
				'on_behalf_of' => $person,
			)
		);
		$this->assertTrue( $staged['staged'] );

		$this->assertWPError( $this->resolve( $staged['action_id'] ), 'an administrator is not the named person' );
		$this->assertSame( 0, $sent );

		wp_set_current_user( $person );
		$this->assertNotWPError( $this->resolve( $staged['action_id'] ) );
		$this->resolve( $staged['action_id'] );
		$this->assertSame( 1, $sent );
	}

	public function test_an_agent_gets_the_result_once_its_person_approves_by_default(): void {
		$agent_id = ( new Agents() )->create_if_missing( 'baker', 'Baker', $this->admin_id );
		$applied  = array();
		add_filter(
			'wp_agent_pending_action_handlers',
			static function ( array $handlers ) use ( &$applied ): array {
				$handlers['test_kind'] = new PendingActionHandler(
					static function ( array $input ) use ( &$applied ): array {
						$applied[] = $input['a'];
						return array( 'saved' => $input['a'] );
					}
				);
				return $handlers;
			}
		);
		$raise = function ( int $value, array $metadata = array() ) use ( $agent_id ): mixed {
			$hold = static fn() => PendingActionHelper::stage(
				array(
					'kind'        => 'test_kind',
					'summary'     => 'Try.',
					'apply_input' => array( 'a' => $value ),
					'agent_id'    => $agent_id,
					'metadata'    => $metadata,
				)
			);
			add_filter( 'wp_pre_execute_ability', $hold );
			try {
				return WP_Agent_Ability_Dispatcher::dispatch_for_model( 'datamachine/list-agent-tools', array( 'agent_slug' => 'baker' ), 'tool_executor', 'baker', $this->principal() );
			} finally {
				remove_filter( 'wp_pre_execute_ability', $hold );
			}
		};

		$this->assertTrue( $raise( 1 )['staged'] );
		agents_set_approval_mode( $this->admin_id, 'approve', 'baker' );
		$this->assertSame( array( 'saved' => 2 ), $raise( 2 ) );
		$this->assertTrue( $raise( 3, array( 'always_ask' => true ) )['staged'] );
		$this->assertSame( array( 2 ), $applied );
	}

	public function test_an_agent_cannot_decide_what_it_staged_even_with_a_grant(): void {
		foreach ( array( '77', 'agent:77' ) as $identity ) {
			$staged = PendingActionHelper::stage(
				array(
					'kind'            => 'test_kind',
					'summary'         => 'Try.',
					'apply_input'     => array( 'a' => 1 ),
					'agent_id'        => 77,
					'resolver_grants' => array( array( 'types' => array( 'agent' ) ) ),
				)
			);
			$agent = fn() => WP_Agent_Execution_Principal::agent_token( $this->admin_id, $identity, 5 );
			add_filter( 'agents_api_execution_principal', $agent, 20 );
			$result = $this->resolve( $staged['action_id'] );
			remove_filter( 'agents_api_execution_principal', $agent, 20 );

			$this->assertWPError( $result, $identity );
			$this->assertSame( 'pending', agents_get_pending_action_store()->get( $staged['action_id'], true )->get_status() );
		}
	}

	public function test_action_is_decided_on_the_site_it_belongs_to(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite test suite is not active.' );
		}

		$applied_on = array();
		add_filter(
			'wp_agent_pending_action_handlers',
			static function ( array $handlers ) use ( &$applied_on ): array {
				$handlers['test_kind'] = new PendingActionHandler(
					static function () use ( &$applied_on ): bool {
						$applied_on[] = get_current_blog_id();
						return true;
					}
				);
				return $handlers;
			}
		);
		$blog_id = self::factory()->blog->create( array( 'user_id' => $this->admin_id ) );
		switch_to_blog( $blog_id );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		agents_get_pending_action_store()->maybe_install_schema();
		$staged = PendingActionHelper::stage( array( 'kind' => 'test_kind', 'summary' => 'Try.', 'apply_input' => array( 'a' => 1 ) ) );
		restore_current_blog();

		$ability = wp_get_ability( 'agents/resolve-pending-action' );
		$input   = array( 'action_id' => $staged['action_id'], 'decision' => 'accepted' );
		$this->assertWPError( $ability->execute( $input ), 'unknown on this site' );
		$this->assertNotWPError( $ability->execute( $input + array( 'context' => array( 'wordpress' => array( 'blog_id' => $blog_id ) ) ) ) );
		$this->assertSame( array( $blog_id ), $applied_on );
	}

	private function action( array $input ): WP_Agent_Pending_Action {
		return WP_Agent_Pending_Action::from_array(
			array(
				'action_id'   => 'act_1',
				'kind'        => 'test_kind',
				'summary'     => 'Try.',
				'preview'     => array(),
				'apply_input' => $input,
				'created_at'  => gmdate( 'c' ),
			)
		);
	}

	private function resolve( string $action_id ): mixed {
		return agents_resolve_pending_action(
			array(
				'action_id' => $action_id,
				'decision'  => 'accepted',
			)
		);
	}
}
