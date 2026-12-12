<?php
/**
 * Optional store contract for client-chosen conversation identifiers.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

defined( 'ABSPATH' ) || exit;

interface WP_Agent_Named_Conversation_Store extends WP_Agent_Principal_Conversation_Store {

	/**
	 * Insert a session with the exact requested id, or return an empty string.
	 * Must never overwrite an existing session, including on concurrent inserts.
	 *
	 * @param array{type:string,key:string} $owner Conversation owner.
	 * @param array<string,mixed>          $metadata Session metadata.
	 */
	public function create_named_session( string $session_id, WP_Agent_Workspace_Scope $workspace, array $owner, string $agent_slug = '', array $metadata = array(), string $scope = '', ?string $parent_session_id = null ): string;
}
