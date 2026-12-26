<?php
/**
 * Optional conversation transcript search contract.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

defined( 'ABSPATH' ) || exit;

interface WP_Agent_Searchable_Conversation_Store extends WP_Agent_Conversation_Store {

	/**
	 * Search messages within one workspace and user, using the same isolation as list_sessions().
	 *
	 * @param WP_Agent_Workspace_Scope $workspace Workspace owning the sessions.
	 * @param int                     $user_id   User owning the sessions.
	 * @param string                  $query     Search text. A blank query returns no hits.
	 * @param array<string,mixed>      $args      Optional agent_slug, context, inclusive since/until
	 *                                           (GMT datetimes as Y-m-d H:i:s), limit (20 by default,
	 *                                           at most 100), and zero-based offset.
	 * @return list<array{session_id:string,title:string,agent_slug:string,context:string,sequence:int,item_id:string,role:string,created_gmt:string,snippet:string,score:float}> Hits in relevance order. Pass sequence minus one as the read_messages() cursor.
	 */
	public function search_messages( WP_Agent_Workspace_Scope $workspace, int $user_id, string $query, array $args = array() ): array;
}
