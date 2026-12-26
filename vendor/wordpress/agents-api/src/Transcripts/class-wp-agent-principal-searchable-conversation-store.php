<?php
/**
 * Optional principal-owner-aware conversation search contract.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

defined( 'ABSPATH' ) || exit;

interface WP_Agent_Principal_Searchable_Conversation_Store extends WP_Agent_Searchable_Conversation_Store, WP_Agent_Principal_Conversation_Store {

	/**
	 * Search with the same arguments, hits, and isolation as search_messages(),
	 * scoped to a canonical principal owner instead of an integer user ID.
	 * Wrappers should expose this capability only if they can preserve that scope.
	 *
	 * @param WP_Agent_Workspace_Scope     $workspace Workspace owning the sessions.
	 * @param array{type:string,key:string} $owner     Canonical principal owner.
	 * @param string                       $query    Search text.
	 * @param array<string,mixed>           $args     Filters and pagination.
	 * @return list<array{session_id:string,title:string,agent_slug:string,context:string,sequence:int,item_id:string,role:string,created_gmt:string,snippet:string,score:float}>
	 */
	public function search_messages_for_owner( WP_Agent_Workspace_Scope $workspace, array $owner, string $query, array $args = array() ): array;
}
