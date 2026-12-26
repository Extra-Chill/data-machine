<?php
/**
 * Agent conversation session summary contract.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

defined( 'ABSPATH' ) || exit;

/**
 * Optional store capability: update session summary fields (metadata,
 * provider, model) without rewriting the transcript.
 */
interface WP_Agent_Conversation_Summary_Store {

	/**
	 * Update session summary fields without touching the transcript.
	 *
	 * @param string       $session_id Session UUID.
	 * @param array<mixed> $metadata   Session metadata.
	 * @param string       $provider   Provider identifier, or empty to keep the stored value.
	 * @param string       $model      Model identifier, or empty to keep the stored value.
	 * @return bool True on success.
	 */
	public function update_session_summary( string $session_id, array $metadata, string $provider, string $model ): bool;
}
