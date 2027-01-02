<?php
/**
 * Read-only ability that composes the site's chat context for runtimes outside agents/chat.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\Core\Database\Chat\WP_Agent_Transcript_Visibility;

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
				'description'         => 'Return what the site gives a runtime for a turn: the chat context sections, the same text agents/chat passes as context_sections and empty when nothing is known, and the only tools the turn may run.',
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
						'run_id'         => array( 'type' => 'string' ),
						'claim_token'    => array( 'type' => 'string' ),
						'workspace'      => agents_chat_workspace_schema(),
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
						'text'  => array( 'type' => 'string' ),
						'tools' => array(
							'type'        => array( 'array', 'null' ),
							'items'       => array( 'type' => 'string' ),
							'description' => 'The only tools the agent may run in this turn when it answers the caller. Empty for none, null for no limit.',
						),
					),
					'required'   => array( 'text', 'tools' ),
				),
				'execute_callback'    => __NAMESPACE__ . '\\agents_compose_chat_context',
				'permission_callback' => 'AgentsAPI\\Core\\Database\\Chat\\agents_conversation_sessions_permission',
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						// Use POST so a run claim never appears in the URL.
						'readonly'   => false,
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
 * @return array{text:string,tools:string[]|null}|\WP_Error
 */
function agents_compose_chat_context( array $input ): array|\WP_Error {
	$session     = null;
	$run_context = null;
	$targets     = array();
	$session_id  = agents_conversation_sessions_string_value( $input['session_id'] ?? '' );
	if ( '' !== trim( $session_id ) ) {
		$context = agents_conversation_sessions_context( $input );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$session = agents_conversation_sessions_owned_session( $session_id, $context );
		if ( is_wp_error( $session ) ) {
			return $session;
		}
		$token = agents_chat_optional_string( $input['claim_token'] ?? null );
		$run   = agents_chat_optional_string( $input['run_id'] ?? null );
		$agent = agents_chat_optional_string( $input['agent'] ?? null );
		if ( null === $token && null === $run && null !== $agent ) {
			$claim = WP_Agent_Ability_Dispatcher::host_chat_claim( $agent, $session_id );
			$token = $claim['token'] ?? null;
			$run   = $claim['run_id'] ?? null;
			if ( null !== $claim && null !== $claim['workspace'] ) {
				$input['workspace'] = $claim['workspace']->to_array();
			}
		}
		$claim = null;
		if ( null !== $token && null !== $run && null !== $agent ) {
			$run_context = WP_Agent_Chat_Run_Control::context_from_input( array( 'principal' => $context['principal'] ) + $input, true );
			if ( is_wp_error( $run_context ) ) {
				return $run_context;
			}
			$workspace   = $run_context['workspace'];
			$run_context = null;
			$claim       = WP_Agent_Chat_Run_Control::transcript_read_claim( $session_id, $run, $token, $workspace );
			$callback    = WP_Agent_Chat_Run_Control::send_callback( $run, $token, $session_id, $agent, $workspace );
			if ( null !== $callback ) {
				// The replies are for the person who asked, whoever composes this turn.
				$previous_user = get_current_user_id();
				$run_context   = agents_chat_restore_routing_source( $callback['source'] );
				wp_set_current_user( $previous_user );
				$targets = $callback['targets'];
				if ( null !== $run_context ) {
					$run_context['workspace'] = $workspace;
				}
			}
		}
		$transcript = $context['store']->get_session( $session_id );
		if ( is_array( $transcript['messages'] ?? null ) ) {
			$requester           = null !== $claim ? WP_Agent_Transcript_Visibility::requester( $claim, $session ) : 0;
			$session['messages'] = WP_Agent_Transcript_Visibility::project( $transcript['messages'], requester: $requester, claimed_run: $claim['run_id'] ?? null );
		}
	}

	$client_context = is_array( $input['client_context'] ?? null ) ? $input['client_context'] : array();
	return array(
		'text'  => agents_chat_compose_context(
			array(
				'agent'                 => $input['agent'] ?? null,
				'session_id'            => '' === $session_id ? null : $session_id,
				'client_context'        => agents_chat_strip_runtime_tool_declaration_fields( agents_chat_string_keyed_array( $client_context ) ),
				'_agents_send_callback' => $targets,
			),
			$session,
			(bool) apply_filters( 'agents_api_chat_context_from_cli', false ),
			$run_context
		),
		'tools' => agents_chat_tools( array( 'agent' => $input['agent'] ?? null ) ),
	);
}

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
	\WP_CLI::add_command( 'agents chat-context', WP_Agent_Chat_Context_CLI_Command::class );
}
