<?php
/**
 * Resolve agent scope for authenticated human REST callers.
 *
 * @package DataMachine\Core\Auth
 */

namespace DataMachine\Core\Auth;

use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Agents\AgentIdentityResolver;
use DataMachine\Core\PluginSettings;

/**
 * Resolution only: never authenticates a caller or changes their capabilities.
 */
final class UserSessionAgentContext {

	/** @var array Entries owned by this resolver, including nested REST dispatches. */
	private array $contexts = array();

	public function __construct() {
		add_filter( 'rest_request_before_callbacks', array( $this, 'resolve' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'restore' ), 10, 3 );
		add_filter( 'agents_api_execution_principal', array( $this, 'principal' ) );
	}

	/** Resolve after REST authentication (including cookie nonce validation). */
	public function resolve( $response, array $handler, \WP_REST_Request $request ) {
		if ( PermissionHelper::in_agent_context() ) {
			return $response;
		}

		$previous = PermissionHelper::get_execution_principal();
		$entry    = end( $this->contexts );
		if ( null !== $previous && ( ! $entry || $previous !== $entry[1] ) ) {
			// Context established by another execution path is not ours to replace.
			return $response;
		}

		// Each dispatch resolves independently, even when an outer human request
		// already has scope. Inaccessible nested selectors must not inherit it.
		$this->contexts[] = array( $request, null, $previous );
		PermissionHelper::set_execution_principal( null );
		if ( null !== $response || get_current_user_id() <= 0 ) {
			return $response;
		}

		// An explicit invalid/inaccessible selector must never fall back to a default.
		$selector = $request->get_header( 'X-Datamachine-Agent' );
		if ( null === $selector ) {
			$selector = PluginSettings::get( 'default_agent', '' );
		}
		$selector = trim( (string) $selector );
		if ( '' === $selector ) {
			return $response;
		}

		try {
			$agent_id = ( new AgentIdentityResolver() )->resolve_agent_id( $selector );
		} catch ( \InvalidArgumentException $e ) {
			return $response;
		}

		if ( ! PermissionHelper::can_access_agent( $agent_id, 'operator' ) ) {
			return $response;
		}

		$auth_source = null !== rest_get_authenticated_app_password()
			? WP_Agent_Execution_Principal::AUTH_SOURCE_APPLICATION_PASSWORD
			: ( true === ( $GLOBALS['wp_rest_auth_cookie'] ?? null ) ? WP_Agent_Execution_Principal::AUTH_SOURCE_USER : null );
		if ( null === $auth_source ) {
			return $response;
		}

		$principal = new WP_Agent_Execution_Principal( get_current_user_id(), (string) $agent_id, $auth_source, WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST );
		$this->contexts[ array_key_last( $this->contexts ) ][1] = $principal;
		PermissionHelper::set_execution_principal( $principal );

		return $response;
	}

	/** Publish trusted host context without treating an arbitrary current user as authenticated. */
	public function principal( $principal ) {
		return $principal ?? PermissionHelper::get_execution_principal();
	}

	/** Attest the WordPress user selected by a trusted local WP-CLI command. */
	public static function with_cli_user( callable $callback ): mixed {
		$user_id = get_current_user_id();
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || $user_id <= 0 ) {
			return $callback();
		}

		$principal = WP_Agent_Execution_Principal::user_session(
			$user_id,
			WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID,
			WP_Agent_Execution_Principal::REQUEST_CONTEXT_CLI
		);
		return self::with_principal( $principal, $callback );
	}

	/** Publish a verified, operation-specific principal for one synchronous callback. */
	public static function with_principal( WP_Agent_Execution_Principal $principal, callable $callback ): mixed {
		$filter = static fn() => $principal;
		add_filter( 'agents_api_execution_principal', $filter, PHP_INT_MAX );
		try {
			return $callback();
		} finally {
			remove_filter( 'agents_api_execution_principal', $filter, PHP_INT_MAX );
		}
	}

	/** Do not leak human agent scope into subsequent dispatches. */
	public function restore( $response, array $handler, \WP_REST_Request $request ) {
		$entry = end( $this->contexts );
		if ( $entry && $entry[0] === $request ) {
			array_pop( $this->contexts );
			if ( PermissionHelper::get_execution_principal() === $entry[1] ) {
				PermissionHelper::set_execution_principal( $entry[2] );
			}
		}
		return $response;
	}
}
