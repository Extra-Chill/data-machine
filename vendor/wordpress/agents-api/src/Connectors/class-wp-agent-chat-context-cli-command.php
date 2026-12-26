<?php
/**
 * WP-CLI command for the agents/compose-chat-context ability.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Connectors;

defined( 'ABSPATH' ) || exit;

/**
 * Print the chat context the site composes for a turn.
 */
final class WP_Agent_Chat_Context_CLI_Command {

	/**
	 * Print the chat context the site composes for a turn, as JSON {"text": "..."}. Select the caller with --user.
	 *
	 * ## OPTIONS
	 *
	 * [--agent=<slug>]
	 * : Agent slug for the turn.
	 *
	 * [--session-id=<id>]
	 * : Conversation session the caller can read.
	 *
	 * [--client-context=<json>]
	 * : Client hints as a JSON object, for example {"client_name":"acme-desk","client_label":"Acme Desk"}.
	 *
	 * ## EXAMPLES
	 *
	 *     wp agents chat-context --user=alice --client-context='{"client_name":"acme-desk","client_label":"Acme Desk"}'
	 *
	 * @param array<int,string>         $args       Positional arguments.
	 * @param array<string,string|bool> $assoc_args Command options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$input = array();
		foreach ( array( 'agent', 'session_id' ) as $key ) {
			$option = str_replace( '_', '-', $key );
			if ( isset( $assoc_args[ $option ] ) ) {
				$input[ $key ] = agents_chat_optional_string( $assoc_args[ $option ] ) ?? '';
			}
		}
		if ( isset( $assoc_args['client-context'] ) ) {
			$client_context = json_decode( agents_chat_optional_string( $assoc_args['client-context'] ) ?? '', true );
			if ( ! is_array( $client_context ) ) {
				\WP_CLI::error( '--client-context must be a JSON object.' );
			}
			$input['client_context'] = $client_context;
		}

		$ability = wp_get_ability( AGENTS_COMPOSE_CHAT_CONTEXT_ABILITY );
		$result  = $ability ? $ability->execute( $input ) : new \WP_Error( 'agents_compose_chat_context_unavailable', 'The chat context ability is not registered.' );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		$json = wp_json_encode( $result );
		if ( false === $json ) {
			\WP_CLI::error( 'Could not encode the chat context as JSON.' );
		}
		\WP_CLI::log( $json );
	}
}
