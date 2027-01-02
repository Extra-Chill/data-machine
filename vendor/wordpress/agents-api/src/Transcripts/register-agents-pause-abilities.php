<?php
/**
 * Abilities that pause and resume the agents in a conversation.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Execution_Principal;

defined( 'ABSPATH' ) || exit;

add_action(
	'wp_abilities_api_init',
	static function (): void {
		$abilities = array(
			'agents/pause-conversation'  => array(
				'label'       => 'Pause Agents in a Conversation',
				'description' => 'Stop every agent from answering in a session or channel, including its threads. Messages are still saved. Returns the pause that applies now.',
			),
			'agents/resume-conversation' => array(
				'label'       => 'Resume Agents in a Conversation',
				'description' => 'End the pause set on a session or channel. Returns the pause that still applies from a parent channel, or null.',
			),
		);
		foreach ( $abilities as $name => $args ) {
			if ( wp_has_ability( $name ) ) {
				continue;
			}
			wp_register_ability(
				$name,
				$args + array(
					'category'            => 'agents-api',
					'input_schema'        => agents_channel_object_schema(
						array(
							'scope'     => agents_member_scope_schema(),
							'workspace' => agents_conversation_sessions_workspace_schema(),
						),
						array( 'scope' )
					),
					'output_schema'       => agents_channel_object_schema( array( 'pause' => agents_pause_schema() ), array( 'pause' ) ),
					'execute_callback'    => __NAMESPACE__ . ( 'agents/pause-conversation' === $name ? '\\agents_pause_conversation' : '\\agents_resume_conversation' ),
					'permission_callback' => __NAMESPACE__ . '\\agents_pause_permission',
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array(
							'readonly'   => false,
							'idempotent' => true,
						),
					),
				)
			);
		}
	}
);

/**
 * Schema for the pause that applies to a conversation.
 *
 * @return array<string,mixed>
 */
function agents_pause_schema(): array {
	return array(
		'type'                 => array( 'object', 'null' ),
		'description'          => 'The pause that applies now, or null when agents can answer.',
		'properties'           => array(
			'scope'     => agents_member_scope_schema(),
			'paused_by' => array(
				'type'        => 'integer',
				'description' => 'WordPress user ID, or 0 for someone without an account.',
			),
			'paused_at' => array(
				'type'   => 'string',
				'format' => 'date-time',
			),
		),
		'additionalProperties' => false,
	);
}

/**
 * Anyone who can post in a session may pause it; a channel takes the right to manage it. Agents may do neither.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{scope:array{type:string,id:string},session:?array<string,mixed>,owner:array{type:string,key:string}}|\WP_Error
 */
function agents_pause_scope( array $input ): array|\WP_Error {
	$principal = agents_conversation_sessions_principal( $input );
	if ( null === $principal || WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === $principal->auth_source ) {
		return agents_conversation_session_owner_forbidden( '' );
	}
	$context = agents_member_scope( $input, false );
	if ( ! is_wp_error( $context ) && 'session' === $context['scope']['type'] && agents_conversation_session_owner_allowed( $principal, $context['owner'], 'append', $context['session'] ) ) {
		return $context;
	}
	return agents_member_scope( $input, true );
}

/**
 * Whether the caller may pause and resume this conversation.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_pause_permission( array $input ): bool {
	return ! is_wp_error( agents_pause_scope( $input ) );
}

/**
 * Stop agents from answering.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{pause:array<string,mixed>|null}|\WP_Error
 */
function agents_pause_conversation( array $input ): array|\WP_Error {
	return agents_set_pause( $input, true );
}

/**
 * Let agents answer again.
 *
 * @param array<string,mixed> $input Ability input.
 * @return array{pause:array<string,mixed>|null}|\WP_Error
 */
function agents_resume_conversation( array $input ): array|\WP_Error {
	return agents_set_pause( $input, false );
}

/**
 * Save or end a pause.
 *
 * @param array<string,mixed> $input Ability input.
 * @param bool                $pause Pause, or resume.
 * @return array{pause:array<string,mixed>|null}|\WP_Error
 */
function agents_set_pause( array $input, bool $pause ): array|\WP_Error {
	if ( ! WP_Agent_Conversation_Member_Store::enabled() ) {
		return new \WP_Error( 'agents_pause_store_disabled', 'Pausing needs the table conversation store (agents_api_enable_default_conversation_store).', array( 'status' => 501 ) );
	}
	$context = agents_pause_scope( $input );
	if ( is_wp_error( $context ) ) {
		return $context;
	}
	$store   = new WP_Agent_Conversation_Pause_Store();
	$user_id = agents_conversation_sessions_principal( $input )->acting_user_id ?? 0;
	$written = $store->maybe_install_schema() && ( $pause ? $store->pause( $context['scope'], $user_id ) : $store->resume( $context['scope'] ) );
	$current = $written ? $store->resolve( agents_member_context_scopes( $context ) ) : false;
	return false === $current ? agents_pause_store_unavailable() : array( 'pause' => $current );
}

/** The error for a pause that can't be read or saved. */
function agents_pause_store_unavailable(): \WP_Error {
	return new \WP_Error( 'agents_pause_store_unavailable', 'The conversation pause store is unavailable.', array( 'status' => 503 ) );
}
