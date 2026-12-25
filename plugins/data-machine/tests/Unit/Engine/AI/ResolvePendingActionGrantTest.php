<?php
/**
 * Regression coverage for delegated pending-action resolution (#4208).
 *
 * @package DataMachine\Tests\Unit\Engine\AI
 */

namespace DataMachine\Tests\Unit\Engine\AI;

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Engine\AI\Actions\PendingActionHandler;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use WP_UnitTestCase;

use function AgentsAPI\AI\Approvals\agents_get_pending_action_store;
use function AgentsAPI\AI\Approvals\agents_resolve_pending_action;

class ResolvePendingActionGrantTest extends WP_UnitTestCase {

	private const KIND = 'test_event_submission';

	// Before each test's transaction, where WordPress would create it as a temporary table.
	public static function wpSetUpBeforeClass(): void {
		\AgentsAPI\AI\Approvals\agents_get_pending_action_store()->maybe_install_schema();
	}

	/** @dataProvider resolution_cases */
	public function test_resolver_grant_delegates_guest_action( string $principal_type, ?array $grant_override, string $decision, bool $with_evidence, bool $allowed, array $context = array(), bool $handler_allowed = true ): void {
		$owner_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$grant    = array_replace(
			array(
				'types'                   => array( 'agent', 'system_task' ),
				'resolvers'               => array( 'token:42', 'system_task:56' ),
				'kinds'                   => array( self::KIND ),
				'decisions'               => array( 'accepted' ),
				'required_payload_fields' => array( 'rationale', 'checks', 'decision' ),
			),
			$grant_override ?? array()
		);
		$staged = PendingActionHelper::stage(
			array(
				'kind'            => self::KIND,
				'summary'         => 'Review a guest submission.',
				'apply_input'     => array( 'submission' => 123 ),
				'context'         => array( 'session_id' => 'submission-session' ),
				'resolver_grants' => null === $grant_override ? array() : array( $grant ),
			)
		);
		$this->assertTrue( $staged['staged'] );
		$action_id = $staged['action_id'];

		$applied  = 0;
		$handlers = static function ( array $map ) use ( &$applied, $handler_allowed ): array {
			$map[ self::KIND ] = new PendingActionHandler(
				static function () use ( &$applied ) {
					++$applied;
					return array( 'success' => true );
				},
				static fn(): bool => $handler_allowed
			);
			return $map;
		};

		wp_set_current_user( $owner_id );
		if ( 'system_task' === $principal_type ) {
			PermissionHelper::set_system_agent_context( 56, $owner_id );
		} else {
			PermissionHelper::set_agent_context( 56, $owner_id, null, 42 );
		}
		$principal = static fn(): ?WP_Agent_Execution_Principal => PermissionHelper::get_execution_principal();
		add_filter( 'agents_api_execution_principal', $principal );
		add_filter( 'wp_agent_pending_action_handlers', $handlers );

		try {
			$result = agents_resolve_pending_action(
				array(
					'action_id' => $action_id,
					'decision'  => $decision,
					'context'   => $context,
					'payload'   => array( 'checks' => array( 'date' => true ), 'decision' => $decision ) + ( $with_evidence ? array( 'rationale' => 'Verified submission.' ) : array() ),
				)
			);

			if ( $allowed ) {
				$this->assertNotWPError( $result );
				$this->assertSame( $decision, $result['decision'] );
				$this->assertSame( 'accepted' === $decision ? 1 : 0, $applied );
				$this->assertSame( $decision, agents_get_pending_action_store()->get( $action_id, true )->get_status() );
			} else {
				$this->assertWPError( $result );
				$this->assertSame( 0, $applied );
				$this->assertSame( 'pending', agents_get_pending_action_store()->get( $action_id, true )->get_status() );
			}
		} finally {
			remove_filter( 'wp_agent_pending_action_handlers', $handlers );
			remove_filter( 'agents_api_execution_principal', $principal );
			PermissionHelper::clear_agent_context();
			wp_set_current_user( 0 );
		}
	}

	public static function resolution_cases(): array {
		return array(
			'granted agent'         => array( 'agent', array(), 'accepted', true, true ),
			'granted system task'   => array( 'system_task', array(), 'accepted', true, true ),
			'granted rejection'     => array( 'agent', array( 'decisions' => array( 'rejected' ) ), 'rejected', true, true ),
			'no grants'             => array( 'agent', null, 'accepted', true, false ),
			'wrong resolver'        => array( 'agent', array( 'resolvers' => array( 'token:99' ) ), 'accepted', true, false ),
			'wrong type'            => array( 'agent', array( 'types' => array( 'system_task' ) ), 'accepted', true, false ),
			'wrong kind'            => array( 'agent', array( 'kinds' => array( 'other_kind' ) ), 'accepted', true, false ),
			'wrong decision'        => array( 'agent', array(), 'rejected', true, false ),
			'missing evidence'      => array( 'agent', array(), 'accepted', false, false ),
			'ungranted system task' => array( 'system_task', null, 'accepted', true, false ),
			'claimed in context'    => array( 'agent', null, 'accepted', true, false, array( 'resolver_grants' => array( array() ), 'auth_source' => 'system' ) ),
			'other session granted' => array( 'agent', array( 'session_id' => 'unrelated-session' ), 'accepted', true, false ),
			'handler veto'          => array( 'agent', array(), 'accepted', true, false, array(), false ),
		);
	}
}
