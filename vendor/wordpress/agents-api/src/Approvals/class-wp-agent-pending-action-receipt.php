<?php
/**
 * One-time proof that an operation was approved.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Approvals;

defined( 'ABSPATH' ) || exit;

/**
 * Issued by the default resolver after it claims an accepted action.
 *
 * Handlers get it as `$context['receipt']`. It covers one operation with one
 * exact input, can be used once, and is never serialized or stored.
 */
final class WP_Agent_Pending_Action_Receipt {

	/** Whether the receipt was used. */
	private bool $used = false;

	/**
	 * Issue a receipt for a claimed action.
	 *
	 * @param string $action_id Approved action.
	 * @param string $operation Ability name for a gated ability call, otherwise the action kind.
	 * @param mixed  $input     Approved input.
	 * @param string $resolver  Who approved it.
	 */
	public function __construct(
		public readonly string $action_id,
		public readonly string $operation,
		public readonly mixed $input,
		public readonly string $resolver,
	) {}

	/**
	 * Use the receipt for an operation. True once, and only for what was approved.
	 *
	 * @param string $operation Operation about to run.
	 * @param mixed  $input     Its input.
	 */
	public function consume( string $operation, mixed $input ): bool {
		if ( $this->used || $operation !== $this->operation || $input !== $this->input ) {
			return false;
		}
		$this->used = true;
		return true;
	}
}
