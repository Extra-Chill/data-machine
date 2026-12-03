<?php
/**
 * Regression coverage for delegated pending-action resolution (#4208).
 *
 * @package DataMachine\Tests\Unit\Engine\AI
 */

namespace DataMachine\Tests\Unit\Engine\AI;

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Engine\AI\Actions\PendingActionAuthorizationReceipt;
use DataMachine\Engine\AI\Actions\PendingActionScope;
use DataMachine\Engine\AI\Actions\PendingActionStore;
use DataMachine\Engine\AI\Actions\ResolvePendingActionAbility;
use WP_UnitTestCase;

class ResolvePendingActionGrantTest extends WP_UnitTestCase {

	private const KIND = 'test_event_submission';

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
		$action_id = 'act_' . wp_generate_uuid4();
		$this->assertTrue(
			PendingActionStore::store(
				$action_id,
				array(
					'kind'            => self::KIND,
					'summary'         => 'Review a guest submission.',
					'created_by'      => 0,
					'agent_id'        => 0,
					'apply_input'     => array( 'submission' => 123 ),
					'metadata'        => array( 'datamachine' => array( 'resolver_grants' => null === $grant_override ? array() : array( $grant ) ) ),
				)
			)
		);

		$applied  = 0;
		$handlers = static function ( array $map ) use ( &$applied, $handler_allowed ): array {
			$map[ self::KIND ] = array(
				'can_resolve' => static fn() => $handler_allowed,
				'apply'       => static function ( array $input, array $stored, array $receipt ) use ( &$applied ) {
					$authorization = PendingActionAuthorizationReceipt::authorization( $stored );
					$authorized    = PendingActionAuthorizationReceipt::consume(
						$receipt,
						self::KIND,
						$authorization['operation'],
						$authorization['target'],
						$input,
						(string) ( $stored['agent'] ?? $stored['creator'] ?? '' ),
						$stored['workspace']
					);
					if ( is_wp_error( $authorized ) ) {
						return $authorized;
					}
					++$applied;
					return array( 'success' => true );
				},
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
		add_filter( 'datamachine_cli_bypass_permissions', '__return_false' );
		add_filter( 'datamachine_pending_action_handlers', $handlers );

		try {
			$this->assertFalse( PendingActionScope::can_access_payload( PendingActionStore::get( $action_id ) ) );
			$result = ResolvePendingActionAbility::execute(
				array(
					'action_id' => $action_id,
					'decision'  => $decision,
					'context'   => $context,
					'payload'   => array( 'checks' => array( 'date' => true ), 'decision' => $decision ) + ( $with_evidence ? array( 'rationale' => 'Verified submission.' ) : array() ),
				)
			);

			if ( $allowed ) {
				$this->assertNotWPError( $result );
				$this->assertTrue( $result['success'] );
				$this->assertSame( $decision, $result['decision'] );
				$this->assertSame( 'accepted' === $decision ? 1 : 0, $applied );
				$this->assertSame( $decision, PendingActionStore::inspect( $action_id )['status'] );
			} else {
				$this->assertWPError( $result );
				$this->assertSame( 'You do not have permission to resolve this pending action.', $result->get_error_message() );
				$this->assertSame( 0, $applied );
				$this->assertNotNull( PendingActionStore::get( $action_id ) );
			}
		} finally {
			remove_filter( 'datamachine_pending_action_handlers', $handlers );
			remove_filter( 'datamachine_cli_bypass_permissions', '__return_false' );
			remove_filter( 'agents_api_execution_principal', $principal );
			PermissionHelper::clear_agent_context();
			wp_set_current_user( 0 );
			PendingActionStore::delete( $action_id );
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
			'operator-wide request' => array( 'agent', array(), 'accepted', true, false, array( 'operator_wide' => true ) ),
			'outside session scope' => array( 'agent', array(), 'accepted', true, false, array( 'session_id' => 'unrelated-session' ) ),
			'handler veto'          => array( 'agent', array(), 'accepted', true, false, array(), false ),
		);
	}
}
