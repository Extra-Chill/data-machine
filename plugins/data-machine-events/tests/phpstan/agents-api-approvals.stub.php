<?php
/**
 * Declarations of the Agents API approval types this plugin uses.
 *
 * Agents API ships in Data Machine's Composer vendor directory, which a fresh
 * checkout does not have. Read by PHPStan only (see phpstan.neon.dist), never
 * loaded at runtime. Signatures match wordpress/agents-api 0.63.0.
 *
 * @package DataMachineEvents\Tests
 */

namespace AgentsAPI\AI\Approvals;

class WP_Agent_Pending_Action {

	public function get_action_id(): string {}

	public function get_kind(): string {}

	/** @return mixed */
	public function get_preview() {}

	/** @return mixed */
	public function get_apply_input() {}

	public function get_status(): string {}

	public function get_created_at(): string {}

	/** @return array<string,mixed> */
	public function get_resolution_metadata(): array {}
}

final class WP_Agent_Approval_Decision {

	public static function accepted(): self {}

	public static function rejected(): self {}
}

interface WP_Agent_Pending_Action_Store {

	public function get( string $action_id, bool $include_resolved = false ): ?WP_Agent_Pending_Action;

	/**
	 * @param array<string,mixed> $filters Query filters.
	 * @return array<int,WP_Agent_Pending_Action>
	 */
	public function list( array $filters = array() ): array;

	/**
	 * @param mixed               $result   Resolution result.
	 * @param array<string,mixed> $metadata Resolution metadata.
	 */
	public function record_resolution( string $action_id, WP_Agent_Approval_Decision $decision, string $resolver, $result = null, ?string $error = null, array $metadata = array() ): bool;
}
