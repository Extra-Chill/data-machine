<?php
/**
 * Read-only ability that composes the site's chat context for runtimes outside agents/chat.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_context;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_owned_session;
use function AgentsAPI\Core\Database\Chat\agents_conversation_sessions_string_value;

defined( 'ABSPATH' ) || exit;

const AGENTS_COMPOSE_CHAT_CONTEXT_ABILITY = 'agents/compose-chat-context';

add_action(
	'wp_abilities_api_init',
	static function (): void {
		if ( wp_has_ability( AGENTS_COMPOSE_CHAT_CONTEXT_ABILITY ) ) {
			return;
		}

		wp_register_ability(
			AGENTS_COMPOSE_CHAT_CONTEXT_ABILITY,
			array(
				'label'               => 'Compose Chat Context',
				'description'         => 'Return the chat context sections the site composes for a turn, the same text agents/chat passes to its runtime as context_sections. Empty when nothing is known.',
				'category'            => 'agents-api',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'agent'          => array(
							'type'        => 'string',
							'description' => 'Agent slug for the turn.',
						),
						'session_id'     => array(
							'type'        => 'string',
							'description' => 'Conversation session the caller can read. For a channel-owned session, the stored connector, channel and thread title are used.',
						),
						'client_context' => array(
							'type'                 => 'object',
							'description'          => 'Client hints, the same shape as agents/chat client_context: client_name, client_label, source.',
							'additionalProperties' => true,
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'text' => array( 'type' => 'string' ),
					),
					'required'   => array( 'text' ),
				),
				'execute_callback'    => __NAMESPACE__ . '\\agents_compose_chat_context',
				'permission_callback' => 'AgentsAPI\\Core\\Database\\Chat\\agents_conversation_sessions_permission',
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'   => true,
						'idempotent' => true,
					),
				),
			)
		);
	}
);

/**
 * Compose chat context for one turn, authorizing any session against the caller.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{text:string}|\WP_Error
 */
function agents_compose_chat_context( array $input ): array|\WP_Error {
	$session    = null;
	$session_id = agents_conversation_sessions_string_value( $input['session_id'] ?? '' );
	if ( '' !== trim( $session_id ) ) {
		$context = agents_conversation_sessions_context( $input );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$session = agents_conversation_sessions_owned_session( $session_id, $context );
		if ( is_wp_error( $session ) ) {
			return $session;
		}
	}

	$client_context = is_array( $input['client_context'] ?? null ) ? $input['client_context'] : array();
	return array(
		'text' => agents_chat_compose_context(
			array(
				'agent'          => $input['agent'] ?? null,
				'session_id'     => '' === $session_id ? null : $session_id,
				'client_context' => agents_chat_strip_runtime_tool_declaration_fields( agents_chat_string_keyed_array( $client_context ) ),
			),
			$session
		),
	);
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
	\WP_CLI::add_command( 'agents chat-context', WP_Agent_Chat_Context_CLI_Command::class );
}
