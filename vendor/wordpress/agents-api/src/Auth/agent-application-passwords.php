<?php
/**
 * Agent-scoped application passwords.
 *
 * A password created by wp_create_agent_application_password() carries the
 * Agents API app_id and authenticates only REST requests under
 * `/agents-api/v1/agent/` and `/wp-abilities/v1/abilities/agents/`.
 * Ability permission callbacks still decide access. All other REST routes
 * and XML-RPC reject it.
 *
 * @package AgentsAPI
 */

defined( 'ABSPATH' ) || exit;

/** App id stored on agent-scoped application passwords. */
const AGENTS_API_APPLICATION_PASSWORD_APP_ID = '6f0c2d35-1a8e-4b7f-9c43-a2e5d7b8f019';

/** REST route prefixes an agent-scoped password may authenticate. */
const AGENTS_API_APPLICATION_PASSWORD_ROUTE_PREFIXES = array(
	'/agents-api/v1/agent/',
	'/wp-abilities/v1/abilities/agents/',
);

add_action( 'wp_authenticate_application_password_errors', 'agents_api_application_password_enforce_scope', 10, 3 );

/**
 * Refuse an agent-scoped password outside the agent and Agents API ability REST routes.
 *
 * @param WP_Error            $error Authentication errors collected so far.
 * @param WP_User             $user  User being authenticated.
 * @param array<string,mixed> $item  Matched application password.
 */
function agents_api_application_password_enforce_scope( WP_Error $error, WP_User $user, array $item ): void {
	unset( $user );
	if ( AGENTS_API_APPLICATION_PASSWORD_APP_ID !== ( $item['app_id'] ?? '' ) ) {
		return;
	}

	$is_xmlrpc = defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST;
	if ( ! $is_xmlrpc ) {
		$route = agents_api_application_password_rest_route();
		foreach ( AGENTS_API_APPLICATION_PASSWORD_ROUTE_PREFIXES as $prefix ) {
			if ( 0 === stripos( $route, $prefix ) ) {
				return;
			}
		}
	}

	$error->add(
		'agents_api_application_password_out_of_scope',
		'This application password can only be used with Agents API agent and ability REST routes.',
		array( 'status' => 401 )
	);
}

/**
 * Resolve the REST route of the current request, or '' when it is not one.
 *
 * Once WordPress has parsed the request, its `rest_route` query var is what the
 * REST server dispatches. Before that, mirror WP::parse_request(): a
 * `rest_route` GET/POST variable overrides the pretty `/wp-json/…` path.
 */
function agents_api_application_password_rest_route(): string {
	$wp = $GLOBALS['wp'] ?? null;
	if ( $wp instanceof WP && isset( $wp->query_vars['rest_route'] ) ) {
		$route = $wp->query_vars['rest_route'];
		return is_string( $route ) ? '/' . ltrim( $route, '/' ) : '';
	}

	$uri  = is_string( $_SERVER['REQUEST_URI'] ?? null ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared against a route prefix only.
	$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
	// The rest_route variable and REST permalinks only reach the REST API through the front controller.
	if ( str_ends_with( $path, '.php' ) && ! str_ends_with( $path, '/index.php' ) ) {
		return '';
	}

	// phpcs:ignore WordPress.Security.NonceVerification -- Read-only routing, mirroring WP::parse_request().
	$route = $_GET['rest_route'] ?? $_POST['rest_route'] ?? null;
	if ( null !== $route ) {
		return is_string( $route ) ? '/' . ltrim( wp_unslash( $route ), '/' ) : '';
	}

	$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	if ( preg_match( '#^' . preg_quote( $home, '#' ) . '/(?:index\.php/)?' . preg_quote( rest_get_url_prefix(), '#' ) . '(/.*)?$#', $path, $matches ) ) {
		return $matches[1] ?? '/';
	}

	return '';
}

if ( ! function_exists( 'wp_create_agent_application_password' ) ) {
	/**
	 * Create an application password scoped to agent and Agents API ability REST routes.
	 *
	 * Replaces the user's existing agent-scoped passwords with the same name, so a
	 * client that mints one per connection does not accumulate credentials.
	 *
	 * @param int    $user_id User ID.
	 * @param string $name    Application password name, shown in the user's profile.
	 * @return array{0:string,1:array<string,mixed>}|WP_Error The plain password and its
	 *                                                       stored item, like core.
	 */
	function wp_create_agent_application_password( int $user_id, string $name ) {
		$user = get_userdata( $user_id );
		if ( ! $user || ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new WP_Error( 'application_passwords_disabled_for_user', 'Application passwords are not available for this user.', array( 'status' => 403 ) );
		}

		$name = sanitize_text_field( $name );
		foreach ( WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
			if ( AGENTS_API_APPLICATION_PASSWORD_APP_ID === $item['app_id'] && $name === $item['name'] ) {
				WP_Application_Passwords::delete_application_password( $user_id, $item['uuid'] );
			}
		}

		return WP_Application_Passwords::create_new_application_password(
			$user_id,
			array(
				'name'   => $name,
				'app_id' => AGENTS_API_APPLICATION_PASSWORD_APP_ID,
			)
		);
	}
}
