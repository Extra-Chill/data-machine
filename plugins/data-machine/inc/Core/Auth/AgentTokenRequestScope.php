<?php
/**
 * Agent Token Request Scope
 *
 * Bounds what a request authenticated by a Data Machine agent bearer token
 * may do outside Data Machine's own permission checks.
 *
 * Bearer-token authentication sets the WordPress current user to the agent
 * owner so owner capabilities remain the ceiling. Two request-wide limits keep
 * the token from acting as a full owner session:
 *
 * 1. Route scope: tokens authenticate only Data Machine and Agents API
 *    routes, plus the ability runner for datamachine/* and agents/*
 *    abilities. Every other REST route rejects them, and so does the
 *    authorization consent route, which needs a user session.
 * 2. Capability scope: while a token request is active, the owner's WordPress
 *    capabilities are intersected with the token's capability allow-list, and
 *    account/credential/code management capabilities are refused outright.
 *
 * @package DataMachine\Core\Auth
 */

namespace DataMachine\Core\Auth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AgentTokenRequestScope {

	/**
	 * Capabilities a token-authenticated request never receives, regardless of
	 * the owner's role or the token scope.
	 *
	 * @var string[]
	 */
	public const DEFAULT_DENIED_CAPABILITIES = array(
		// Application passwords and user accounts.
		'create_app_password',
		'edit_app_password',
		'delete_app_password',
		'delete_app_passwords',
		'read_app_password',
		'list_app_passwords',
		'create_users',
		'edit_users',
		'edit_user',
		'promote_users',
		'promote_user',
		'delete_users',
		'delete_user',
		'remove_users',
		'remove_user',
		'add_users',
		'edit_user_meta',
		'add_user_meta',
		'delete_user_meta',
		// Code and site management.
		'install_plugins',
		'activate_plugins',
		'activate_plugin',
		'deactivate_plugin',
		'resume_plugin',
		'edit_plugins',
		'update_plugins',
		'delete_plugins',
		'install_themes',
		'switch_themes',
		'edit_themes',
		'update_themes',
		'delete_themes',
		'resume_theme',
		'update_core',
		'update_languages',
		'install_languages',
		'edit_files',
		'unfiltered_upload',
		'manage_network',
		'manage_network_users',
		'manage_network_plugins',
		'manage_network_themes',
		'manage_network_options',
		'manage_sites',
		'create_sites',
		'delete_sites',
		'delete_site',
		'upgrade_network',
		'setup_network',
	);

	/**
	 * Capabilities always available to a scoped token (baseline identity).
	 *
	 * @var string[]
	 */
	private const BASELINE_CAPABILITIES = array( 'exist', 'read' );

	/**
	 * Whether a token request scope is active.
	 *
	 * @var bool
	 */
	private static bool $active = false;

	/**
	 * Owner user ID the scope applies to.
	 *
	 * @var int
	 */
	private static int $user_id = 0;

	/**
	 * Token capability allow-list. Null means unrestricted by the token.
	 *
	 * @var string[]|null
	 */
	private static ?array $allowed_capabilities = null;

	/**
	 * Whether the capability filters are registered.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Whether a token may authenticate the given REST route.
	 *
	 * @param string $route  REST route (e.g. /datamachine/v1/files).
	 * @param string $method HTTP method.
	 * @return bool
	 */
	public static function is_route_allowed( string $route, string $method = 'GET' ): bool {
		$route  = strtolower( '/' . ltrim( trim( $route ), '/' ) );
		$method = strtoupper( trim( $method ) );

		$allowed = (bool) preg_match( '#^/datamachine(?:-[a-z0-9-]+)?/v[0-9]+(?:/|$)#', $route )
			|| (bool) preg_match( '#^/agents-api/v[0-9]+(?:/|$)#', $route )
			|| (bool) preg_match( '#^/wp-abilities/v[0-9]+/abilities/(?:datamachine(?:-[a-z0-9-]+)?|agents)/#', $route );

		// Read-only ability discovery.
		if ( ! $allowed && in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			$allowed = (bool) preg_match( '#^/wp-abilities/v[0-9]+/(?:abilities|categories(?:/[a-z0-9-]+)?)/?$#', $route );
		}

		/**
		 * Filter whether a Data Machine agent bearer token may authenticate a REST route.
		 *
		 * Tokens are restricted to Data Machine and Agents API routes plus the
		 * datamachine/* and agents/* ability runner routes by default. Extensions that serve token clients on
		 * their own namespace can opt routes in here.
		 *
		 * @param bool   $allowed Whether the route accepts token authentication.
		 * @param string $route   Normalized (lowercase) REST route.
		 * @param string $method  HTTP method.
		 */
		if ( function_exists( 'apply_filters' ) ) {
			$allowed = (bool) apply_filters( 'datamachine_agent_token_rest_route_allowed', $allowed, $route, $method );
		}

		// Consent needs the user's own session, so this route is not filterable.
		if ( preg_match( '#^/datamachine/v[0-9]+/agent/authorize(?:/|$)#', $route ) ) {
			return false;
		}

		return $allowed;
	}

	/**
	 * Resolve the REST route of the current request, or '' when unknown.
	 *
	 * @return string
	 */
	public static function current_rest_route(): string {
		$wp = $GLOBALS['wp'] ?? null;
		if ( is_object( $wp ) && isset( $wp->query_vars['rest_route'] ) && is_string( $wp->query_vars['rest_route'] ) ) {
			return '/' . ltrim( $wp->query_vars['rest_route'], '/' );
		}

		if ( function_exists( 'agents_api_application_password_rest_route' ) ) {
			return (string) agents_api_application_password_rest_route();
		}

		return '';
	}

	/**
	 * Resolve the HTTP method of the current request.
	 *
	 * @return string
	 */
	public static function current_request_method(): string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared against a fixed list only.
		return strtoupper( preg_replace( '/[^A-Za-z]/', '', $method ) ?? 'GET' );
	}

	/**
	 * Activate the capability scope for a token-authenticated owner.
	 *
	 * @param int           $user_id              Agent owner user ID.
	 * @param string[]|null $allowed_capabilities Token capability allow-list, null when unrestricted.
	 */
	public static function activate( int $user_id, ?array $allowed_capabilities ): void {
		self::$active               = $user_id > 0;
		self::$user_id              = $user_id;
		self::$allowed_capabilities = null === $allowed_capabilities
			? null
			: array_values( array_unique( array_merge( array_map( 'strval', $allowed_capabilities ), self::BASELINE_CAPABILITIES ) ) );

		if ( ! self::$hooked && function_exists( 'add_filter' ) ) {
			add_filter( 'map_meta_cap', array( self::class, 'filter_map_meta_cap' ), PHP_INT_MAX, 4 );
			add_filter( 'user_has_cap', array( self::class, 'filter_user_has_cap' ), PHP_INT_MAX, 4 );
			self::$hooked = true;
		}
	}

	/**
	 * Deactivate the capability scope.
	 */
	public static function deactivate(): void {
		self::$active               = false;
		self::$user_id              = 0;
		self::$allowed_capabilities = null;
	}

	/**
	 * Activate the scope for a queued job, keeping any scope already active for the same user.
	 *
	 * @param int           $user_id              Agent owner user ID.
	 * @param string[]|null $allowed_capabilities Capability allow-list, null when unrestricted.
	 * @return array State for restore().
	 */
	public static function narrow( int $user_id, ?array $allowed_capabilities ): array {
		$previous = array( self::$active, self::$user_id, self::$allowed_capabilities );

		if ( self::applies_to( $user_id ) && null !== self::$allowed_capabilities ) {
			$allowed_capabilities = null === $allowed_capabilities
				? self::$allowed_capabilities
				: array_values( array_intersect( $allowed_capabilities, self::$allowed_capabilities ) );
		}
		self::activate( $user_id, $allowed_capabilities );

		return $previous;
	}

	/**
	 * Restore the scope replaced by narrow().
	 *
	 * @param array $state State returned by narrow().
	 */
	public static function restore( array $state ): void {
		list( self::$active, self::$user_id, self::$allowed_capabilities ) = $state;
	}

	/**
	 * Whether a token capability scope is active.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return self::$active;
	}

	/**
	 * Capabilities refused to every token request.
	 *
	 * @return string[]
	 */
	public static function denied_capabilities(): array {
		$denied = self::DEFAULT_DENIED_CAPABILITIES;

		/**
		 * Filter capabilities refused to Data Machine agent token requests.
		 *
		 * @param string[] $denied Capability names.
		 */
		if ( function_exists( 'apply_filters' ) ) {
			$denied = apply_filters( 'datamachine_agent_token_denied_capabilities', $denied );
		}

		return is_array( $denied ) ? array_values( array_map( 'strval', $denied ) ) : self::DEFAULT_DENIED_CAPABILITIES;
	}

	/**
	 * Enforce the token scope at capability-mapping time.
	 *
	 * Mapping-time enforcement also bounds multisite super admins, whose
	 * checks bypass the user_has_cap filter but still honor do_not_allow.
	 *
	 * @param mixed  $caps    Primitive capabilities required.
	 * @param string $cap     Requested capability.
	 * @param int    $user_id User ID.
	 * @param array  $args    Capability arguments.
	 * @return mixed
	 */
	public static function filter_map_meta_cap( $caps, $cap, $user_id, $args ) {
		unset( $args );

		if ( ! self::applies_to( (int) $user_id ) ) {
			return $caps;
		}

		$cap  = (string) $cap;
		$caps = is_array( $caps ) ? $caps : array();

		if ( in_array( $cap, self::denied_capabilities(), true ) ) {
			return array( 'do_not_allow' );
		}

		foreach ( $caps as $primitive ) {
			if ( in_array( (string) $primitive, self::denied_capabilities(), true ) ) {
				return array( 'do_not_allow' );
			}
		}

		if ( null === self::$allowed_capabilities ) {
			return $caps;
		}

		if ( in_array( $cap, self::$allowed_capabilities, true ) ) {
			return $caps;
		}

		if ( array() === $caps ) {
			return array( 'do_not_allow' );
		}

		foreach ( $caps as $primitive ) {
			if ( ! in_array( (string) $primitive, self::$allowed_capabilities, true ) ) {
				return array( 'do_not_allow' );
			}
		}

		return $caps;
	}

	/**
	 * Keep Data Machine's administrator fallback for scoped admin tokens.
	 *
	 * Data Machine treats manage_options as implying its own capabilities. A
	 * scoped token never receives manage_options itself, so grant the Data
	 * Machine capabilities the token explicitly allows when the owner holds
	 * manage_options.
	 *
	 * @param mixed    $allcaps All capabilities of the user.
	 * @param string[] $caps    Required primitive capabilities.
	 * @param array    $args    Capability arguments.
	 * @param mixed    $user    User object.
	 * @return mixed
	 */
	public static function filter_user_has_cap( $allcaps, $caps, $args, $user ) {
		unset( $args );

		$user_id = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : 0;
		if ( ! is_array( $allcaps ) || ! self::applies_to( $user_id ) || null === self::$allowed_capabilities ) {
			return $allcaps;
		}

		if ( empty( $allcaps['manage_options'] ) ) {
			return $allcaps;
		}

		foreach ( (array) $caps as $primitive ) {
			$primitive = (string) $primitive;
			if ( str_starts_with( $primitive, 'datamachine_' ) && in_array( $primitive, self::$allowed_capabilities, true ) ) {
				$allcaps[ $primitive ] = true;
			}
		}

		return $allcaps;
	}

	/**
	 * Whether the active scope applies to a user.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function applies_to( int $user_id ): bool {
		return self::$active && $user_id > 0 && $user_id === self::$user_id;
	}
}
