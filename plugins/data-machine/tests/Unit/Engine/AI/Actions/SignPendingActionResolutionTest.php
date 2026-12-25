<?php
/**
 * Signed links decide exactly the action and decision they were signed for.
 *
 * @package DataMachine\Tests\Unit\Engine\AI\Actions
 */

namespace DataMachine\Tests\Unit\Engine\AI\Actions;

use DataMachine\Engine\AI\Actions\PendingActionHandler;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use DataMachine\Engine\AI\Actions\SignPendingActionResolutionAbility;
use WP_UnitTestCase;

use function AgentsAPI\AI\Approvals\agents_get_pending_action_store;
use function AgentsAPI\AI\Approvals\agents_resolve_pending_action;

class SignPendingActionResolutionTest extends WP_UnitTestCase {

	private const KIND = 'test_signed_link';

	private int $applied = 0;

	// Before each test's transaction, where WordPress would create it as a temporary table.
	public static function wpSetUpBeforeClass(): void {
		\AgentsAPI\AI\Approvals\agents_get_pending_action_store()->maybe_install_schema();
	}

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'wp_agent_pending_action_handlers', array( $this, 'handlers' ) );
	}

	public function handlers( array $handlers ): array {
		$handlers[ self::KIND ] = new PendingActionHandler(
			function (): array {
				++$this->applied;
				return array( 'done' => true );
			}
		);
		return $handlers;
	}

	public function test_approve_link_accepts_once_for_an_anonymous_visitor(): void {
		$links = $this->links();
		wp_set_current_user( 0 );

		$result = SignPendingActionResolutionAbility::resolve_token( $this->token( $links['approve_url'] ) );
		$this->assertTrue( $result['success'], (string) ( $result['error'] ?? '' ) );
		$this->assertSame( 'accepted', $result['decision'] );
		$this->assertSame( array( 'done' => true ), $result['result'] );
		$this->assertSame( 'accepted', $this->status( $links['action_id'] ) );

		$again = SignPendingActionResolutionAbility::resolve_token( $this->token( $links['approve_url'] ) );
		$this->assertTrue( $again['already_resolved'] );
		$this->assertSame( 1, $this->applied );
	}

	public function test_reject_link_rejects_without_applying(): void {
		$links = $this->links();
		wp_set_current_user( 0 );

		$result = SignPendingActionResolutionAbility::resolve_token( $this->token( $links['reject_url'] ) );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'rejected', $this->status( $links['action_id'] ) );
		$this->assertSame( 0, $this->applied );
	}

	public function test_link_allows_no_other_decision_or_action(): void {
		$links = $this->links();
		$other = $this->links();
		wp_set_current_user( 0 );

		$attempts = array();
		$attempt  = static function () use ( &$attempts, $links, $other ): void {
			if ( ! empty( $attempts ) ) {
				return;
			}
			$attempts[] = 'started';
			foreach ( array( array( $links['action_id'], 'accepted' ), array( $other['action_id'], 'rejected' ) ) as $target ) {
				$attempts[] = agents_resolve_pending_action(
					array(
						'action_id' => $target[0],
						'decision'  => $target[1],
					)
				);
			}
		};
		// Runs while the reject link is the authenticated caller.
		add_filter(
			'agents_pending_action_can_resolve',
			static function ( $allowed ) use ( $attempt ) {
				$attempt();
				return $allowed;
			},
			1
		);

		$result = SignPendingActionResolutionAbility::resolve_token( $this->token( $links['reject_url'] ) );

		$this->assertTrue( $result['success'] );
		$this->assertWPError( $attempts[1], 'a reject link cannot accept' );
		$this->assertWPError( $attempts[2], 'a link cannot decide another action' );
		$this->assertSame( 'rejected', $this->status( $links['action_id'] ) );
		$this->assertSame( 'pending', $this->status( $other['action_id'] ) );
		$this->assertSame( 0, $this->applied );
	}

	public function test_changed_token_and_rotated_secret_are_refused(): void {
		$links = $this->links();
		$token = $this->token( $links['approve_url'] );
		wp_set_current_user( 0 );

		$changed = ( 'a' === $token[0] ? 'b' : 'a' ) . substr( $token, 1 );
		$this->assertFalse( SignPendingActionResolutionAbility::resolve_token( $changed )['success'] );

		SignPendingActionResolutionAbility::rotate_secret();
		$this->assertFalse( SignPendingActionResolutionAbility::resolve_token( $token )['success'] );
		$this->assertSame( 'pending', $this->status( $links['action_id'] ) );
	}

	public function test_opening_the_link_changes_nothing_until_it_is_confirmed(): void {
		$links = $this->links();
		$token = $this->token( $links['approve_url'] );
		wp_set_current_user( 0 );

		$get = $this->request( 'GET', array( 't' => $token ) );
		$this->assertTrue( $get['requires_confirmation'] );
		$this->assertSame( 'pending', $this->status( $links['action_id'] ) );

		$unconfirmed = $this->request( 'POST', array( 't' => $token ) );
		$this->assertFalse( $unconfirmed['success'] );
		$this->assertSame( 'pending', $this->status( $links['action_id'] ) );

		$confirmed = $this->request( 'POST', array( 't' => $token, 'confirm' => $get['confirm']['confirm'] ) );
		$this->assertTrue( $confirmed['success'] );
		$this->assertSame( 'accepted', $this->status( $links['action_id'] ) );
	}

	public function test_only_someone_who_may_decide_can_sign(): void {
		$action_id = $this->stage();
		$this->assertTrue( SignPendingActionResolutionAbility::execute_for_caller( array( 'action_id' => $action_id ) )['success'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( SignPendingActionResolutionAbility::execute_for_caller( array( 'action_id' => $action_id ) )['success'] );
	}

	private function stage(): string {
		$staged = PendingActionHelper::stage(
			array(
				'kind'        => self::KIND,
				'summary'     => 'Do the thing.',
				'apply_input' => array( 'thing' => 1 ),
			)
		);
		$this->assertTrue( $staged['staged'] );
		return $staged['action_id'];
	}

	/** @return array{action_id:string,approve_url:string,reject_url:string} */
	private function links(): array {
		$links = SignPendingActionResolutionAbility::execute( array( 'action_id' => $this->stage() ) );
		$this->assertTrue( $links['success'] );
		return $links;
	}

	private function token( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return (string) $query['t'];
	}

	private function status( string $action_id ): string {
		return agents_get_pending_action_store()->get( $action_id, true )->get_status();
	}

	/** @return array<string,mixed> */
	private function request( string $method, array $params ): array {
		$request = new \WP_REST_Request( $method, '/datamachine/v1/actions/resolve-by-token' );
		$request->set_header( 'accept', 'application/json' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return SignPendingActionResolutionAbility::handle_rest( $request )->get_data();
	}
}
