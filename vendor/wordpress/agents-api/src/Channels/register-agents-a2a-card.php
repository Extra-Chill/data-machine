<?php
/**
 * Public A2A Agent Card discovery for opted-in agents.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Channels;

defined( 'ABSPATH' ) || exit;

const AGENTS_A2A_DIRECTORY_EXTENSION = 'https://github.com/Automattic/agents-api/blob/main/docs/external-clients.md#a2a-agent-directory';

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			AGENTS_CHAT_JSONRPC_NAMESPACE,
			AGENTS_CHAT_JSONRPC_ROUTE . '/agent-card\.json',
			array(
				'methods'             => 'GET',
				'callback'            => __NAMESPACE__ . '\\agents_a2a_rest_card',
				'permission_callback' => '__return_true',
			)
		);
	}
);

// Match the site's well-known path even when no rewrite rules are installed.
add_action( 'parse_request', __NAMESPACE__ . '\\agents_a2a_serve_well_known', 0 );

/** Serve the discovery document without redirecting to the REST API. */
function agents_a2a_serve_well_known( \WP $wp ): void {
	// With plain permalinks WP::parse_request may leave $wp->request empty.
	$uri  = is_string( $_SERVER['REQUEST_URI'] ?? null ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact path comparison only.
	$path = wp_parse_url( $uri, PHP_URL_PATH );
	if ( '.well-known/agent-card.json' !== $wp->request && wp_parse_url( home_url( '/.well-known/agent-card.json' ), PHP_URL_PATH ) !== $path ) {
		return;
	}

	$card = agents_a2a_primary_card();
	wp_send_json( $card ?? array( 'message' => 'No discoverable agent.' ), null === $card ? 404 : 200 );
}

/** Return an individual public card, independently of chat authorization. */
function agents_a2a_rest_card( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
	$slug  = \AgentsAPI\AI\agents_api_scalar_to_string( $request->get_url_params()['agent_id'] ?? null );
	$agent = \WP_Agents_Registry::get_instance()?->get_all_registered()[ $slug ] ?? null;
	if ( null === $agent || ! $agent->is_human_facing() ) {
		return new \WP_Error( 'agents_a2a_card_not_found', 'No discoverable agent by that name.', array( 'status' => 404 ) );
	}

	return rest_ensure_response( agents_a2a_card( $agent ) );
}

/** @return array<string,mixed>|null */
function agents_a2a_primary_card(): ?array {
	$agents = array_filter(
		\WP_Agents_Registry::get_instance()?->get_all_registered() ?? array(),
		static fn( \WP_Agent $agent ): bool => $agent->is_human_facing()
	);
	$first  = array_key_first( $agents );
	if ( null === $first ) {
		return null;
	}

	$primary = apply_filters( 'agents_a2a_primary_agent', $first, $agents );
	$primary = is_string( $primary ) && isset( $agents[ $primary ] ) ? $primary : $first;
	$card    = agents_a2a_card( $agents[ $primary ] );
	unset( $agents[ $primary ] );
	if ( array() !== $agents ) {
		$card['capabilities'] = array(
			'streaming'  => true,
			'extensions' => array(
				array(
					'uri'         => AGENTS_A2A_DIRECTORY_EXTENSION,
					'description' => 'Other human-facing agents on this site.',
					'required'    => false,
					'params'      => array(
						'agentCardUrls' => array_values( array_map( static fn( \WP_Agent $agent ): string => rest_url( agents_a2a_agent_path( $agent ) . '/agent-card.json' ), $agents ) ),
					),
				),
			),
		);
	}

	return $card;
}

/** Build a REST path before rest_url() adds the plain-permalink query string. */
function agents_a2a_agent_path( \WP_Agent $agent ): string {
	return AGENTS_CHAT_JSONRPC_NAMESPACE . '/agent/' . $agent->get_slug();
}

/** @return array<string,mixed> */
function agents_a2a_card( \WP_Agent $agent ): array {
	$description  = $agent->get_description();
	$description  = '' !== $description ? $description : sprintf( 'Chat with %s.', $agent->get_label() );
	$input_modes  = apply_filters( 'agents_a2a_image_input_modes', array(), $agent );
	$output_modes = apply_filters( 'agents_a2a_image_output_modes', array(), $agent );

	$card = array(
		'protocolVersion'    => '0.3.0',
		'name'               => $agent->get_label(),
		'description'        => $description,
		'url'                => rest_url( agents_a2a_agent_path( $agent ) ),
		'preferredTransport' => 'JSONRPC',
		'version'            => defined( 'AGENTS_API_VERSION' ) ? AGENTS_API_VERSION : '0.0.0',
		'capabilities'       => array( 'streaming' => true ),
		'defaultInputModes'  => agents_a2a_card_modes( $input_modes ),
		'defaultOutputModes' => agents_a2a_card_modes( $output_modes ),
		'skills'             => array(
			array(
				'id'          => $agent->get_slug(),
				'name'        => $agent->get_label(),
				'description' => $description,
				'tags'        => array( 'chat' ),
			),
		),
		'securitySchemes'    => array(
			'applicationPassword' => array(
				'type'        => 'http',
				'scheme'      => 'basic',
				'description' => 'WordPress username and application password over HTTPS.',
			),
			'wordpressNonce'      => array(
				'type'        => 'apiKey',
				'in'          => 'header',
				'name'        => 'X-WP-Nonce',
				'description' => 'A wp_rest nonce with the same-origin WordPress login cookie.',
			),
		),
		'security'           => array( array( 'applicationPassword' => array() ), array( 'wordpressNonce' => array() ) ),
	);

	if ( '' !== $agent->get_icon_url() ) {
		$card['iconUrl'] = $agent->get_icon_url();
	}

	return $card;
}

/** @return string[] */
function agents_a2a_card_modes( mixed $images ): array {
	$modes = array( 'text/plain' );
	foreach ( is_array( $images ) ? $images : array() as $image ) {
		if ( is_string( $image ) && preg_match( '#^image/[a-z0-9.+-]+$#D', $image ) && ! in_array( $image, $modes, true ) ) {
			$modes[] = $image;
		}
	}
	return $modes;
}
