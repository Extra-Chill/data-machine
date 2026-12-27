<?php
/**
 * Pure-PHP smoke for agent bearer token request scoping.
 *
 * Covers route scoping (tokens authenticate only Data Machine / Agents API
 * routes) and request-wide capability scoping (owner capabilities bounded by
 * the token ceiling, account/credential capabilities refused).
 *
 *   php tests/agent-token-request-scope-smoke.php
 *
 * Refs BET-198.
 *
 * @package DataMachine\Tests
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	$GLOBALS['datamachine_test_filters'] = array();

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
			public function get_error_code(): string {
				return $this->code;
			}
			public function get_error_data(): mixed {
				return $this->data;
			}
		}
	}

	function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['datamachine_test_filters'][ $hook ][] = $callback;
		return true;
	}

	function apply_filters( string $hook, $value, ...$args ) {
		foreach ( $GLOBALS['datamachine_test_filters'][ $hook ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}

	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}

	function sanitize_text_field( $value ) {
		return trim( (string) $value );
	}

	function wp_unslash( $value ) {
		return $value;
	}

	function do_action( ...$args ): void {
		unset( $args );
	}
}

namespace {
	require_once __DIR__ . '/../inc/Core/Auth/AgentTokenRequestScope.php';
	require_once __DIR__ . '/../inc/Core/Auth/AgentAuthMiddleware.php';

	use DataMachine\Core\Auth\AgentAuthMiddleware;
	use DataMachine\Core\Auth\AgentTokenRequestScope;

	$failures = 0;
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		echo ( $condition ? 'PASS' : 'FAIL' ) . ": {$message}\n";
		if ( ! $condition ) {
			++$failures;
		}
	};

	echo "[1] Route scope\n";
	$assert( AgentTokenRequestScope::is_route_allowed( '/datamachine/v1/trigger/42', 'POST' ), 'datamachine/v1 routes accept tokens' );
	$assert( AgentTokenRequestScope::is_route_allowed( '/datamachine-business/v1/x', 'POST' ), 'datamachine-* extension namespaces accept tokens' );
	$assert( AgentTokenRequestScope::is_route_allowed( '/agents-api/v1/agent/chat', 'POST' ), 'agents-api routes accept tokens' );
	$assert( AgentTokenRequestScope::is_route_allowed( '/wp-abilities/v1/abilities/datamachine/list-agent-files/run', 'POST' ), 'datamachine ability runner accepts tokens' );
	$assert( AgentTokenRequestScope::is_route_allowed( '/wp-abilities/v1/abilities/agents/chat/run', 'POST' ), 'agents ability runner accepts tokens' );
	$assert( AgentTokenRequestScope::is_route_allowed( '/wp-abilities/v1/abilities', 'GET' ), 'ability discovery accepts tokens for GET' );
	$assert( ! AgentTokenRequestScope::is_route_allowed( '/wp-abilities/v1/abilities/core/get-user-info/run', 'GET' ), 'non Data Machine ability runner rejects tokens' );
	$assert( ! AgentTokenRequestScope::is_route_allowed( '/wp/v2/users/1/application-passwords', 'POST' ), 'application password route rejects tokens' );
	$assert( ! AgentTokenRequestScope::is_route_allowed( '/wp/v2/users/me', 'GET' ), 'core users route rejects tokens' );
	$assert( ! AgentTokenRequestScope::is_route_allowed( '/WP/V2/USERS', 'GET' ), 'route scope is case-insensitive' );
	$assert( ! AgentTokenRequestScope::is_route_allowed( '/wp/v2/plugins', 'POST' ), 'core plugins route rejects tokens' );
	$assert( ! AgentTokenRequestScope::is_route_allowed( '/wp/v2/settings', 'POST' ), 'core settings route rejects tokens' );
	$assert( ! AgentTokenRequestScope::is_route_allowed( '/batch/v1', 'POST' ), 'batch route rejects tokens' );
	$assert( ! AgentTokenRequestScope::is_route_allowed( '/datamachinex/v1/x', 'POST' ), 'lookalike namespace rejects tokens' );
	$assert( ! AgentTokenRequestScope::is_route_allowed( '', 'GET' ), 'unknown route rejects tokens' );

	$assert( ! AgentTokenRequestScope::is_route_allowed( '/datamachine/v1/agent/authorize', 'GET' ), 'consent screen route needs a user session' );
	$assert( ! AgentTokenRequestScope::is_route_allowed( '/datamachine/v1/Agent/Authorize/', 'POST' ), 'consent submission route needs a user session' );

	add_filter(
		'datamachine_agent_token_rest_route_allowed',
		static fn( bool $allowed, string $route ) => $allowed || '/intelligence/v1/search' === $route,
		10,
		3
	);
	$assert( AgentTokenRequestScope::is_route_allowed( '/intelligence/v1/search', 'POST' ), 'route scope is filterable' );
	add_filter( 'datamachine_agent_token_rest_route_allowed', static fn( bool $allowed, string $route ) => $allowed || '/datamachine/v1/agent/authorize' === $route, 10, 3 );
	$assert( ! AgentTokenRequestScope::is_route_allowed( '/datamachine/v1/agent/authorize', 'POST' ), 'consent route cannot be opened to tokens by filter' );

	echo "\n[2] Middleware rejects tokens outside the route scope before resolving them\n";
	$middleware = ( new ReflectionClass( AgentAuthMiddleware::class ) )->newInstanceWithoutConstructor();

	$GLOBALS['wp']                 = (object) array( 'query_vars' => array( 'rest_route' => '/wp/v2/users/1/application-passwords' ) );
	$_SERVER['REQUEST_METHOD']     = 'POST';
	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer datamachine_agent_abc123';
	$result                        = $middleware->authenticate( null );
	$assert( $result instanceof WP_Error && 'datamachine_token_route_not_allowed' === $result->get_error_code(), 'core route returns route error for agent token' );
	$assert( $result instanceof WP_Error && 401 === ( $result->get_error_data()['status'] ?? 0 ), 'route error is a 401' );
	$assert( ! AgentTokenRequestScope::is_active(), 'rejected request never activates a capability scope' );

	$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer other_token';
	$assert( null === $middleware->authenticate( null ), 'non Data Machine bearer tokens pass through' );
	$assert( true === $middleware->authenticate( true ), 'existing auth results pass through' );
	unset( $_SERVER['HTTP_AUTHORIZATION'] );

	echo "\n[3] Capability scope\n";
	$owner = (object) array( 'ID' => 7 );

	$assert( array( 'manage_options' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'manage_options' ), 'manage_options', 7, array() ), 'inactive scope leaves capability mapping untouched' );

	// Full-ceiling token.
	AgentTokenRequestScope::activate( 7, null );
	$assert( array( 'do_not_allow' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'edit_users' ), 'create_app_password', 7, array( 7 ) ), 'full-ceiling token cannot create application passwords' );
	$assert( array( 'do_not_allow' ) === AgentTokenRequestScope::filter_map_meta_cap( array(), 'edit_user', 7, array( 7 ) ), 'full-ceiling token cannot edit its own user' );
	$assert( array( 'do_not_allow' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'promote_users' ), 'promote_user', 7, array( 2 ) ), 'full-ceiling token cannot promote users' );
	$assert( array( 'do_not_allow' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'install_plugins' ), 'install_plugins', 7, array() ), 'full-ceiling token cannot install plugins' );
	$assert( array( 'manage_options' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'manage_options' ), 'manage_options', 7, array() ), 'full-ceiling token keeps owner manage_options for Data Machine admin checks' );
	$assert( array( 'edit_users' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'edit_users' ), 'edit_user', 9, array( 9 ) ), 'scope only applies to the token owner' );

	// Restricted token.
	AgentTokenRequestScope::activate( 7, array( 'datamachine_use_tools', 'edit_posts' ) );
	$assert( array( 'do_not_allow' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'manage_options' ), 'manage_options', 7, array() ), 'restricted token loses manage_options' );
	$assert( array( 'edit_posts' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'edit_posts' ), 'edit_post', 7, array( 5 ) ), 'restricted token keeps meta caps whose primitives are allowed' );
	$assert( array( 'do_not_allow' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'edit_others_posts' ), 'edit_post', 7, array( 6 ) ), 'restricted token loses meta caps mapping outside the ceiling' );
	$assert( array( 'read' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'read' ), 'read', 7, array() ), 'restricted token keeps baseline read' );
	$assert( array( 'datamachine_use_tools' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'datamachine_use_tools' ), 'datamachine_use_tools', 7, array() ), 'restricted token keeps allowed Data Machine caps' );

	$filtered = AgentTokenRequestScope::filter_user_has_cap( array( 'manage_options' => true ), array( 'datamachine_use_tools' ), array( 'datamachine_use_tools' ), $owner );
	$assert( ! empty( $filtered['datamachine_use_tools'] ), 'admin owner keeps allowed Data Machine caps through the manage_options fallback' );
	$filtered = AgentTokenRequestScope::filter_user_has_cap( array( 'manage_options' => true ), array( 'datamachine_manage_flows' ), array( 'datamachine_manage_flows' ), $owner );
	$assert( empty( $filtered['datamachine_manage_flows'] ), 'fallback never grants Data Machine caps outside the ceiling' );
	$filtered = AgentTokenRequestScope::filter_user_has_cap( array( 'read' => true ), array( 'datamachine_use_tools' ), array( 'datamachine_use_tools' ), $owner );
	$assert( empty( $filtered['datamachine_use_tools'] ), 'fallback requires the owner to hold manage_options' );

	add_filter( 'datamachine_agent_token_denied_capabilities', static fn( array $denied ) => array_merge( $denied, array( 'list_users' ) ) );
	AgentTokenRequestScope::activate( 7, null );
	$assert( array( 'do_not_allow' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'list_users' ), 'list_users', 7, array() ), 'denied capabilities are filterable' );

	AgentTokenRequestScope::deactivate();
	$assert( array( 'edit_users' ) === AgentTokenRequestScope::filter_map_meta_cap( array( 'edit_users' ), 'edit_user', 7, array( 7 ) ), 'deactivated scope leaves capability mapping untouched' );

	echo "\n" . ( 0 === $failures ? 'All assertions passed.' : "{$failures} assertion(s) failed." ) . "\n";
	exit( $failures > 0 ? 1 : 0 );
}
