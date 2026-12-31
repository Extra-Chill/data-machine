<?php
/**
 * Queues conversation title jobs when Agents API saves a reply.
 *
 * @package DataMachine\Engine\AI\System
 */

namespace DataMachine\Engine\AI\System;

defined( 'ABSPATH' ) || exit;

use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\PluginSettings;
use DataMachine\Engine\AI\System\Tasks\ConversationTitleTask;
use DataMachine\Engine\AI\TranscriptStore;
use DataMachine\Engine\Tasks\TaskScheduler;

final class ConversationTitleListener {

	/** Processed-items identity of a conversation whose title job was queued. */
	private const SCOPE       = 'conversation_titles';
	private const SOURCE_TYPE = 'conversation';

	/**
	 * Listen for saved conversation messages.
	 */
	public static function register(): void {
		add_action( 'agents_api_conversation_messages_saved', array( self::class, 'onMessagesSaved' ) );
	}

	/**
	 * Queue one title job for a conversation that has received a reply.
	 *
	 * Runs in the request that saved the reply, so it does only indexed lookups
	 * and lets nothing escape into the save.
	 *
	 * @param mixed $event Saved-messages event: session_id, agent_slug, run_id, messages.
	 */
	public static function onMessagesSaved( $event ): void {
		$session_id = is_array( $event ) && is_string( $event['session_id'] ?? null ) ? $event['session_id'] : '';
		$messages   = is_array( $event ) && is_array( $event['messages'] ?? null ) ? $event['messages'] : array();
		if ( '' === $session_id || ! in_array( 'assistant', array_column( $messages, 'role' ), true ) ) {
			return;
		}

		try {
			if ( ConversationTitleTask::isEnabled() ) {
				self::queue( $session_id );
			}
		} catch ( \Throwable $error ) {
			do_action(
				'datamachine_log',
				'warning',
				'Conversation title job could not be queued',
				array(
					'session_id' => $session_id,
					'exception'  => get_class( $error ),
					'context'    => 'system',
				)
			);
		}
	}

	/**
	 * @param string $session_id Conversation session ID.
	 */
	private static function queue( string $session_id ): void {
		$handled = new ProcessedItems();
		if ( $handled->has_item_been_processed( self::SCOPE, self::SOURCE_TYPE, $session_id ) ) {
			return;
		}

		$acting          = datamachine_resolve_system_agent_context();
		$system_defaults = PluginSettings::resolveModelForAgentMode( $acting['agent_id'], 'system' );
		if ( $acting['agent_id'] <= 0 || empty( $system_defaults['provider'] ) || empty( $system_defaults['model'] ) ) {
			return;
		}

		$session = TranscriptStore::get()?->get_session( $session_id, false );
		if ( null === $session || ! ConversationTitleTask::isChatSession( $session ) ) {
			return;
		}

		// The operation key settles two saves racing past the check above.
		$job_id = TaskScheduler::schedule(
			ConversationTitleTask::TASK_TYPE,
			array( 'session_id' => $session_id ),
			array(
				'user_id'            => $acting['user_id'],
				'agent_id'           => $acting['agent_id'],
				'triggering_user_id' => $acting['triggering_user_id'],
			),
			0,
			'conversation-title:' . $session_id
		);

		// Recorded for failed jobs too, so later messages do not retry them.
		if ( $job_id ) {
			$handled->add_processed_item( self::SCOPE, self::SOURCE_TYPE, $session_id, $job_id );
		}
	}
}
