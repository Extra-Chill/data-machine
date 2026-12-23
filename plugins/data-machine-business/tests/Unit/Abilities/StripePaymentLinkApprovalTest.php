<?php
/**
 * A Stripe Payment Link needs one unused approval of exactly its request.
 *
 * @package DataMachineBusiness\Tests
 */

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Receipt;
use DataMachineBusiness\Abilities\Stripe\StripePaymentLinkApproval;

class StripePaymentLinkApprovalTest extends WP_UnitTestCase {

	private const INPUT = array( 'request_id' => 'req-1' );

	private function action( array $input ): WP_Agent_Pending_Action {
		return WP_Agent_Pending_Action::from_array(
			array(
				'action_id'   => 'act_1',
				'kind'        => StripePaymentLinkApproval::KIND,
				'summary'     => 'Create a Payment Link.',
				'preview'     => array(),
				'apply_input' => $input,
				'created_at'  => gmdate( 'c' ),
			)
		);
	}

	public function test_receipt_allows_the_approved_request_once(): void {
		$handler = StripePaymentLinkApproval::handlers( array() )[ StripePaymentLinkApproval::KIND ];
		$accept  = WP_Agent_Approval_Decision::accepted();
		$context = array( 'receipt' => new WP_Agent_Pending_Action_Receipt( 'act_1', StripePaymentLinkApproval::KIND, self::INPUT, 'user:1' ) );

		$changed = $handler->handle_pending_action( $this->action( array( 'request_id' => 'req-2' ) ), $accept, array(), $context );
		$this->assertSame( 'datamachine_pending_action_not_approved', $changed->get_error_code() );

		// The approved request reaches Stripe's own checks, which refuse this incomplete one.
		$first = $handler->handle_pending_action( $this->action( self::INPUT ), $accept, array(), $context );
		$this->assertWPError( $first );
		$this->assertNotSame( 'datamachine_pending_action_not_approved', $first->get_error_code() );

		$second = $handler->handle_pending_action( $this->action( self::INPUT ), $accept, array(), $context );
		$this->assertSame( 'datamachine_pending_action_not_approved', $second->get_error_code() );
	}

	public function test_only_an_administrator_decides_without_a_signed_link(): void {
		$handler = StripePaymentLinkApproval::handlers( array() )[ StripePaymentLinkApproval::KIND ];
		$accept  = WP_Agent_Approval_Decision::accepted();
		$claimed = array( 'resolution_transport' => 'signed_url' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $handler->can_resolve_pending_action( $this->action( self::INPUT ), $accept ) );
		foreach ( array( self::factory()->user->create( array( 'role' => 'editor' ) ), 0 ) as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertFalse( $handler->can_resolve_pending_action( $this->action( self::INPUT ), $accept, array(), $claimed ) );
		}
	}
}
