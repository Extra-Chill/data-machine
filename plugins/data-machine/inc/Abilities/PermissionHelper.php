<?php
/**
 * Permission helper for Data Machine abilities.
 *
 * @package DataMachine\Abilities
 * @since 0.20.4
 */

namespace DataMachine\Abilities;

use DataMachine\Core\Network\Network;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Core\Auth\AgentTokenRequestScope;
use DataMachine\Core\Auth\JobAuthority;
use DataMachine\Core\Database\Agents\AgentTokens;

/**
 * Helper class for ability permission checks.
 *
 * Centralizes permission logic to handle:
 * - WP-CLI commands
 * - Action Scheduler background processing
 * - Pre-authenticated contexts (webhook tokens, API keys)
 * - Standard user capability checks
 *
 * @see https://github.com/Extra-Chill/data-machine/issues/346
 */
class PermissionHelper {

	/**
	 * Data Machine capability map.
	 *
	 * @since 0.37.0
	 * @var array<string, string>
	 */
	private const CAPABILITY_MAP = array(
		'manage_agents'    => 'datamachine_manage_agents',
		'manage_flows'     => 'datamachine_manage_flows',
		'manage_settings'  => 'datamachine_manage_settings',
		'view_analytics'   => 'datamachine_view_analytics',
		'render_images'    => 'datamachine_render_images',
		'upload_media'     => 'upload_files',
		'search_content'   => 'read',
		'read_content'     => 'read',
		'daily_memory'     => 'datamachine_daily_memory',
		'use_tools'        => 'datamachine_use_tools',
		'send_site_email'  => 'datamachine_send_site_email',
		'view_logs'        => 'datamachine_view_logs',
		'create_own_agent' => 'datamachine_create_own_agent',
		'web_fetch'        => 'edit_posts',
		'web_search'       => 'edit_posts',
	);

	/**
	 * Whether the current execution context has been pre-authenticated.
	 *
	 * When true, can_manage() returns true without checking WordPress
	 * capabilities. This allows callers that have already authenticated
	 * via alternative mechanisms (Bearer tokens, API keys, etc.) to
	 * execute abilities through the standard wp_get_ability() path
	 * instead of bypassing the Abilities API entirely.
	 *
	 * @since 0.31.0
	 *
	 * @var bool
	 */
	private static bool $authenticated_context = false;

	/**
	 * Acting user ID for pre-authenticated contexts.
	 *
	 * @since 0.37.0
	 * @var int
	 */
	private static int $authenticated_user_id = 0;

	/**
	 * Whether the current callback runs as the system (no acting user).
	 *
	 * @var bool
	 */
	private static bool $system_context = false;

	/**
	 * Acting agent ID when authenticated via agent bearer token.
	 *
	 * @since 0.47.0
	 * @var int|null
	 */
	private static ?int $acting_agent_id = null;

	/**
	 * Acting token ID when authenticated via agent bearer token.
	 *
	 * Distinguishes multiple external logins/clients authenticated to the same
	 * agent. This is optional runtime context for integrations like messaging bridges
	 * that need login-level routing on top of agent-level authorization.
	 *
	 * @since 0.47.1
	 * @var int|null
	 */
	private static ?int $acting_token_id = null;

	/**
	 * Owner user ID for the acting agent.
	 *
	 * @since 0.47.0
	 * @var int
	 */
	private static int $agent_owner_id = 0;

	/** Person for whom a local runtime is running an agent tool. */
	private static ?int $agent_person_id = null;

	/**
	 * Capability restrictions from the agent's bearer token.
	 * Null means unrestricted (all agent capabilities apply).
	 * Array means only these DM capabilities are allowed for this token.
	 *
	 * @since 0.47.0
	 * @var \WP_Agent_Capability_Ceiling|null
	 */
	private static ?\WP_Agent_Capability_Ceiling $capability_ceiling = null;

	/**
	 * Structured token scope for Data Machine ability-category enforcement.
	 *
	 * @since 1.0.0
	 * @var array|null
	 */
	private static ?array $agent_token_scope = null;

	/**
	 * Ability scopes carried by the running job, on top of any token scope.
	 *
	 * @var array<int,array>
	 */
	private static array $job_scopes = array();

	/**
	 * Request capability scope to restore when a job context ends.
	 *
	 * @var array|null
	 */
	private static ?array $previous_request_scope = null;

	/**
	 * Agents API execution principal for the current request.
	 *
	 * @since 0.103.15
	 * @var WP_Agent_Execution_Principal|null
	 */
	private static ?WP_Agent_Execution_Principal $execution_principal = null;

	/**
	 * Cross-site caller context for the current request.
	 *
	 * Populated by AgentAuthMiddleware from canonical Agents API caller headers
	 * after bearer-token resolution.
	 * Describes who is calling and where this request sits in an
	 * agent-to-agent chain. Null means no A2A caller context is set —
	 * typically a top-of-chain request (admin UI, CLI, direct REST call).
	 *
	 * @since 0.71.0
	 * @var \WP_Agent_Caller_Context|null
	 */
	private static ?\WP_Agent_Caller_Context $caller_context = null;

	/**
	 * Check if current context has admin-level permissions.
	 *
	 * Allows execution in:
	 * - WP-CLI context (command line)
	 * - Action Scheduler background processing (scheduled jobs)
	 * - Pre-authenticated context (set via run_as_authenticated())
	 * - Standard requests with logged-in admin user
	 *
	 * @since 0.20.4
	 *
	 * @return bool True if permission granted.
	 */
	public static function can_manage(): bool {
		return self::can( 'manage_flows' ) || self::can( 'manage_settings' ) || self::can( 'manage_agents' );
	}

	/**
	 * Whether whoever is acting administers only this site, on a network whose sites are separate.
	 *
	 * What the network shares, such as its table of agents, is then not all theirs.
	 */
	public static function is_limited_to_site(): bool {
		return Network::sites_are_separate() && ! self::is_trusted_runtime() && ! is_super_admin( self::acting_user_id() );
	}

	/** Whether a user may manage Data Machine on this site, whoever is asking. */
	public static function user_can_manage( int $user_id ): bool {
		return self::user_can( $user_id, 'manage_flows' ) || self::user_can( $user_id, 'manage_settings' ) || self::user_can( $user_id, 'manage_agents' );
	}

	/**
	 * Whether the acting principal may change global settings or read secrets.
	 *
	 * Global settings, the system agent, providers, tool credentials, and
	 * unmasked secrets require the dedicated settings capability
	 * (datamachine_manage_settings, or manage_options); manage_flows and
	 * manage_agents alone are not sufficient.
	 *
	 * @return bool
	 */
	public static function can_manage_settings(): bool {
		return self::can( 'manage_settings' );
	}

	/**
	 * Check object visibility before returning content from read-only abilities.
	 *
	 * Draft-like statuses are owner-scoped for non-operators, even editors.
	 * Password-protected and non-public post types require edit access; other
	 * non-public statuses use WordPress's per-post read capability mapping.
	 *
	 * @param \WP_Post $post Post being returned.
	 * @return bool
	 */
	public static function can_read_post( \WP_Post $post ): bool {
		if ( self::can_manage() ) {
			return true;
		}

		if ( ! self::can( 'read_content' ) ) {
			return false;
		}

		if ( is_post_publicly_viewable( $post ) && '' === $post->post_password ) {
			return true;
		}

		if ( in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft', 'future' ), true )
			&& self::acting_user_id() !== (int) $post->post_author ) {
			return false;
		}

		$post_type = get_post_type_object( $post->post_type );
		if ( ! $post_type || ! is_post_type_viewable( $post_type ) || '' !== $post->post_password ) {
			return self::can_wp_capability( 'edit_post', $post->ID );
		}

		return self::can_wp_capability( 'read_post', $post->ID );
	}

	/**
	 * Actions implied by any management capability.
	 *
	 * Holders of manage_flows / manage_settings / manage_agents (and
	 * administrators via manage_options) pass these actions without a
	 * dedicated capability grant — no regression for existing operators.
	 *
	 * - view_analytics: read-only analytics access.
	 * - render_images: image-template rendering is a content-creation
	 *   action; admins/operators keep access while the dedicated
	 *   datamachine_render_images cap lets sites grant it to content teams.
	 * - upload_media: importing a remote file into the Media Library maps to
	 *   core's upload_files, the same capability that gates the Media
	 *   Library itself, so editors and authors can bring images in.
	 * - search_content: read-only search over published posts (local-search).
	 *   Maps to core's read, since the results are already public.
	 * - read_content: public post and taxonomy reads, mapped to core read.
	 * - daily_memory: reading and appending the acting agent's daily memory.
	 *   Scope comes from the execution principal; overwrite and delete stay
	 *   behind can_manage() inside DailyMemoryAbilities.
	 * - web_fetch: reading a public http(s) page as text (SSRF-protected,
	 *   nothing persisted) maps to core's edit_posts, so anyone who can draft
	 *   content (contributors, submit-for-review roles) can research it.
	 * - web_search: searching the web through the site's configured provider
	 *   (read-only, nothing persisted) pairs with web_fetch and uses the same
	 *   edit_posts gate.
	 *
	 * @since 0.37.0
	 * @var string[]
	 */
	private const IMPLIED_BY_MANAGEMENT = array( 'view_analytics', 'render_images', 'upload_media', 'daily_memory', 'search_content', 'read_content', 'web_fetch', 'web_search' );

	/**
	 * Check whether current context can perform an action.
	 *
	 * @since 0.37.0
	 *
	 * @param string $action Action key (manage_agents, manage_flows, manage_settings, render_images, upload_media, search_content, daily_memory, use_tools, send_site_email, view_logs, create_own_agent, web_fetch, web_search, read_content).
	 * @return bool
	 */
	public static function can( string $action ): bool {
		// Some actions are implied by any management capability (see
		// IMPLIED_BY_MANAGEMENT) so existing manage_* holders keep access
		// without a dedicated grant.
		if ( in_array( $action, self::IMPLIED_BY_MANAGEMENT, true ) && self::can_manage() ) {
			return true;
		}

		// Agent context: evaluated first so an acting agent is always bounded
		// by its owner's capabilities and token ceiling, including inside
		// WP-CLI and Action Scheduler runs (pipeline AI steps).
		if ( null !== self::$agent_person_id ) {
			return self::user_can( self::$agent_person_id, $action ) && self::agent_can( $action );
		}

		if ( null !== self::$acting_agent_id ) {
			return self::agent_can( $action );
		}

		// Pre-authenticated context: evaluate acting user if provided.
		if ( self::$authenticated_context ) {
			if ( self::$authenticated_user_id > 0 ) {
				return self::user_can( self::$authenticated_user_id, $action );
			}

			return true;
		}

		// Operator WP-CLI and Action Scheduler runs with no acting principal.
		if ( self::is_trusted_runtime() ) {
			return true;
		}

		if ( ! is_user_logged_in() ) {
			return false;
		}

		return self::user_can( get_current_user_id(), $action );
	}

	/**
	 * Check a concrete WordPress capability (primitive or meta) for the acting principal.
	 *
	 * Use this for object-level authorization (edit_post, publish_posts,
	 * assign_terms, ...) that the Data Machine action map cannot express. The
	 * trusted-context rules mirror can():
	 *
	 * - Agent context (bearer token or pipeline agent) checks the agent owner's capabilities, bounded by
	 *   the token's capability ceiling: every primitive capability the meta
	 *   capability maps to must be allowed by the ceiling.
	 * - Pre-authenticated context checks the acting user; without an acting
	 *   user (system context) it is trusted.
	 * - WP-CLI and Action Scheduler queue runs with no acting principal are
	 *   trusted (see is_trusted_runtime()).
	 * - Otherwise the logged-in user must hold the capability.
	 *
	 * Unlike user_can() via can(), manage_options is NOT treated as a blanket
	 * grant here; WordPress capability mapping already decides what
	 * administrators may do with an object.
	 *
	 * @param string $capability WordPress capability or meta capability.
	 * @param mixed  ...$args    Optional object arguments (e.g. post ID).
	 * @return bool
	 */
	public static function can_wp_capability( string $capability, ...$args ): bool {
		$capability = trim( $capability );
		if ( '' === $capability ) {
			return false;
		}

		if ( null !== self::$agent_person_id && ( ! self::ceiling_allows_mapped_capability( self::$agent_person_id, $capability, $args ) || ! user_can( self::$agent_person_id, $capability, ...$args ) ) ) {
			return false;
		}

		if ( null !== self::$acting_agent_id || null !== self::$agent_person_id ) {
			if ( self::$agent_owner_id <= 0 ) {
				return false;
			}

			return self::ceiling_allows_mapped_capability( self::$agent_owner_id, $capability, $args )
				&& user_can( self::$agent_owner_id, $capability, ...$args );
		}

		if ( self::$authenticated_context ) {
			if ( self::$authenticated_user_id > 0 ) {
				return self::ceiling_allows_mapped_capability( self::$authenticated_user_id, $capability, $args )
					&& user_can( self::$authenticated_user_id, $capability, ...$args );
			}

			return true;
		}

		if ( self::is_trusted_runtime() ) {
			return true;
		}

		if ( ! is_user_logged_in() ) {
			return false;
		}

		$user_id = get_current_user_id();
		return self::ceiling_allows_mapped_capability( $user_id, $capability, $args )
			&& user_can( $user_id, $capability, ...$args );
	}

	/**
	 * Whether the active capability ceiling (if any) allows a capability.
	 *
	 * Meta capabilities are resolved through map_meta_cap() for the given
	 * user so a ceiling expressed in primitive capabilities (edit_posts,
	 * publish_posts, edit_others_posts, ...) bounds object-level checks too.
	 *
	 * @param int    $user_id    User whose capabilities are being mapped.
	 * @param string $capability Requested capability.
	 * @param array  $args       Object arguments.
	 * @return bool
	 */
	private static function ceiling_allows_mapped_capability( int $user_id, string $capability, array $args ): bool {
		$ceiling = self::$capability_ceiling;
		if ( ! $ceiling instanceof \WP_Agent_Capability_Ceiling ) {
			return true;
		}

		if ( $ceiling->allows_capability( $capability ) ) {
			return true;
		}

		$primitives = map_meta_cap( $capability, $user_id, ...$args );
		if ( empty( $primitives ) ) {
			return false;
		}

		foreach ( $primitives as $primitive ) {
			if ( 'do_not_allow' === $primitive || ! $ceiling->allows_capability( (string) $primitive ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Get current acting user ID for permission-bounded execution.
	 *
	 * @since 0.37.0
	 *
	 * @return int
	 */
	public static function acting_user_id(): int {
		if ( null !== self::$agent_person_id ) {
			return self::$agent_person_id;
		}

		// Agent context without a person: return the owner's user ID.
		if ( null !== self::$acting_agent_id && self::$agent_owner_id > 0 ) {
			return self::$agent_owner_id;
		}

		if ( self::$authenticated_context && self::$authenticated_user_id > 0 ) {
			return self::$authenticated_user_id;
		}

		// System context: trusted server code acting on its own behalf, never
		// as whichever user happens to own the request.
		if ( self::$system_context ) {
			return 0;
		}

		return get_current_user_id();
	}

	/**
	 * Execute a callback within a pre-authenticated context.
	 *
	 * Sets the authenticated context flag before executing the callback,
	 * ensuring it is always reset afterward — even if an exception is thrown.
	 * This guarantees the elevated context never leaks beyond the callback scope.
	 *
	 * Usage:
	 *
	 *     $result = PermissionHelper::run_as_authenticated( function () use ( $input ) {
	 *         $ability = wp_get_ability( 'datamachine/execute-workflow' );
	 *         return $ability->execute( $input );
	 *     } );
	 *
	 * @since 0.31.0
	 *
	 * @param callable $callback The callback to execute in authenticated context.
	 * @return mixed The return value of the callback.
	 *
	 * @throws \Throwable Re-throws any exception from the callback after resetting context.
	 */
	public static function run_as_authenticated( callable $callback, int $acting_user_id = 0 ) {
		self::$authenticated_context = true;
		self::$authenticated_user_id = absint( $acting_user_id );

		try {
			$result = $callback();
		} finally {
			self::$authenticated_context = false;
			self::$authenticated_user_id = 0;
		}

		return $result;
	}

	/**
	 * Execute a callback as the system: pre-authenticated with no acting user.
	 *
	 * Use for work that trusted server code performs on its own behalf, such as
	 * transactional mail, regardless of who owns the current request. Unlike
	 * run_as_authenticated(), the request's logged-in user is never attributed
	 * as the actor, so issuer-bound work (queued email grants) records a system
	 * issuer instead of a user who lacks the capability to issue it.
	 *
	 * Re-entrant: the previous context is restored afterward, even if an
	 * exception is thrown.
	 *
	 * @param callable $callback The callback to execute as the system.
	 * @return mixed The return value of the callback.
	 *
	 * @throws \Throwable Re-throws any exception from the callback after restoring context.
	 */
	public static function run_as_system( callable $callback ) {
		$previous = array( self::$authenticated_context, self::$authenticated_user_id, self::$system_context );

		self::$authenticated_context = true;
		self::$authenticated_user_id = 0;
		self::$system_context        = true;

		try {
			return $callback();
		} finally {
			list( self::$authenticated_context, self::$authenticated_user_id, self::$system_context ) = $previous;
		}
	}

	/**
	 * Whether the current callback runs as the system (see run_as_system()).
	 *
	 * @return bool
	 */
	public static function is_system_context(): bool {
		return self::$system_context && ! self::in_agent_context();
	}

	/**
	 * Check whether the current context is pre-authenticated.
	 *
	 * Useful for logging and debugging to determine why a permission
	 * check passed.
	 *
	 * @since 0.31.0
	 *
	 * @return bool True if running in a pre-authenticated context.
	 */
	public static function is_authenticated_context(): bool {
		return null === self::$agent_person_id && self::$authenticated_context;
	}

	/**
	 * Set agent execution context.
	 *
	 * Called by AgentAuthMiddleware after resolving a bearer token.
	 * Sets the acting agent identity and optional capability restrictions.
	 *
	 * @since 0.47.0
	 *
	 * @param int        $agent_id     Agent ID.
	 * @param int        $owner_id     Agent owner's WordPress user ID.
	 * @param array|null $capabilities Token capability restrictions (null = unrestricted).
	 * @param int|null   $token_id        Token ID for login-level runtime scoping.
	 * @param string     $request_context Agents API request context for the execution principal.
	 */
	public static function set_agent_context( int $agent_id, int $owner_id, ?array $capabilities = null, ?int $token_id = null, string $request_context = WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST ): void {
		$scope = AgentTokens::normalize_capability_payload( $capabilities );

		self::$acting_agent_id     = $agent_id;
		self::$acting_token_id     = $token_id;
		self::$agent_owner_id      = $owner_id;
		self::$agent_token_scope   = $scope['stored_payload'];
		self::$job_scopes          = array();
		self::$capability_ceiling  = new \WP_Agent_Capability_Ceiling(
			$owner_id,
			$scope['allowed_capabilities'],
			array(
				'agent_id' => $agent_id,
				'token_id' => $token_id,
				'scope'    => $scope['stored_payload'],
			)
		);
		self::$execution_principal = null !== $token_id
			? WP_Agent_Execution_Principal::agent_token(
				$owner_id,
				(string) $agent_id,
				$token_id,
				$request_context,
				array(),
				null,
				null,
				self::$capability_ceiling
			)
			: WP_Agent_Execution_Principal::user_session(
				$owner_id,
				(string) $agent_id,
				$request_context,
				array(),
				null,
				null,
				self::$capability_ceiling
			);
	}

	/**
	 * Set agent context for a trusted background job, not a user session.
	 *
	 * @param int        $agent_id  Agent ID.
	 * @param int        $owner_id  Agent owner's WordPress user ID.
	 * @param array|null $authority Authority stored on the job (see JobAuthority), or null when nothing narrows it.
	 */
	public static function set_system_agent_context( int $agent_id, int $owner_id, ?array $authority = null ): void {
		$request_context = wp_doing_cron()
			? WP_Agent_Execution_Principal::REQUEST_CONTEXT_CRON
			: ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) ? WP_Agent_Execution_Principal::REQUEST_CONTEXT_CLI : WP_Agent_Execution_Principal::REQUEST_CONTEXT_RUNTIME );
		self::set_agent_context( $agent_id, $owner_id, null, null, $request_context );

		$authority = JobAuthority::normalize( $authority );
		if ( null !== $authority ) {
			self::$job_scopes         = $authority['scopes'];
			self::$capability_ceiling = new \WP_Agent_Capability_Ceiling(
				$owner_id,
				$authority['allowed_capabilities'],
				array( 'agent_id' => $agent_id ),
				$authority['denied_capabilities']
			);

			$previous_request_scope         = AgentTokenRequestScope::narrow( $owner_id, $authority['allowed_capabilities'] );
			self::$previous_request_scope ??= $previous_request_scope;
		}

		self::$execution_principal = new WP_Agent_Execution_Principal(
			self::$agent_person_id ?? $owner_id,
			(string) $agent_id,
			WP_Agent_Execution_Principal::AUTH_SOURCE_SYSTEM,
			$request_context,
			capability_ceiling: self::$capability_ceiling,
			actor_type: 'system_task',
			actor_key: (string) $agent_id
		);
	}

	/**
	 * Execute a callback in a temporary agent principal context.
	 *
	 * This is for trusted operator paths which need agent-scoped storage without
	 * requiring an agent bearer token. The full prior runtime context is restored
	 * even when the callback throws.
	 *
	 * @param int      $agent_id        Agent ID.
	 * @param int      $owner_id        Agent owner's WordPress user ID.
	 * @param callable $callback        Work to execute in the agent context.
	 * @param string   $request_context Agents API request context for the principal.
	 * @param int|null $person_id       Trusted person whose capabilities also bound the agent.
	 * @return mixed Callback return value.
	 *
	 * @throws \Throwable Re-throws callback exceptions after restoring context.
	 */
	public static function run_as_agent_context( int $agent_id, int $owner_id, callable $callback, string $request_context = WP_Agent_Execution_Principal::REQUEST_CONTEXT_CLI, ?int $person_id = null ) {
		$previous = array(
			'authenticated_context' => self::$authenticated_context,
			'authenticated_user_id' => self::$authenticated_user_id,
			'acting_agent_id'       => self::$acting_agent_id,
			'acting_token_id'       => self::$acting_token_id,
			'agent_owner_id'        => self::$agent_owner_id,
			'capability_ceiling'    => self::$capability_ceiling,
			'agent_token_scope'     => self::$agent_token_scope,
			'job_scopes'            => self::$job_scopes,
			'execution_principal'   => self::$execution_principal,
			'caller_context'        => self::$caller_context,
			'system_context'        => self::$system_context,
			'agent_person_id'       => self::$agent_person_id,
		);

		// Map the original capability for the owner too: meta capabilities can
		// require different primitives for a post's author and for other users.
		// do_not_allow also bounds multisite super admins, unlike user_has_cap.
		$checking_owner = false;
		$limit          = static function ( array $caps, string $cap, int $user_id, array $args ) use ( $person_id, $owner_id, &$checking_owner ): array {
			if ( $user_id !== $person_id || in_array( 'do_not_allow', $caps, true ) ) {
				return $caps;
			}
			if ( $checking_owner ) {
				return array( 'do_not_allow' );
			}
			$checking_owner = true;
			try {
				return user_can( $owner_id, $cap, ...$args ) ? $caps : array( 'do_not_allow' );
			} finally {
				$checking_owner = false;
			}
		};

		$previous_user = null === $person_id || $person_id === $owner_id ? null : get_current_user_id();

		try {
			self::$agent_person_id ??= $person_id;
			self::set_agent_context( $agent_id, $owner_id, null, null, $request_context );
			if ( null !== $person_id && $person_id !== $owner_id ) {
				add_filter( 'map_meta_cap', $limit, PHP_INT_MAX, 4 );
				wp_set_current_user( $person_id );
			}
			return $callback();
		} finally {
			self::$authenticated_context = $previous['authenticated_context'];
			self::$authenticated_user_id = $previous['authenticated_user_id'];
			self::$acting_agent_id       = $previous['acting_agent_id'];
			self::$acting_token_id       = $previous['acting_token_id'];
			self::$agent_owner_id        = $previous['agent_owner_id'];
			self::$capability_ceiling    = $previous['capability_ceiling'];
			self::$agent_token_scope     = $previous['agent_token_scope'];
			self::$job_scopes            = $previous['job_scopes'];
			self::$execution_principal   = $previous['execution_principal'];
			self::$caller_context        = $previous['caller_context'];
			self::$system_context        = $previous['system_context'];
			self::$agent_person_id       = $previous['agent_person_id'];
			if ( null !== $previous_user ) {
				remove_filter( 'map_meta_cap', $limit, PHP_INT_MAX );
				wp_set_current_user( $previous_user );
			}
		}
	}

	/**
	 * Clear agent execution context.
	 *
	 * @since 0.47.0
	 */
	public static function clear_agent_context(): void {
		self::$acting_agent_id     = null;
		self::$acting_token_id     = null;
		self::$agent_owner_id      = 0;
		self::$capability_ceiling  = null;
		self::$agent_token_scope   = null;
		self::$job_scopes          = array();
		self::$execution_principal = null;
		self::$caller_context      = null;

		if ( null !== self::$previous_request_scope ) {
			AgentTokenRequestScope::restore( self::$previous_request_scope );
			self::$previous_request_scope = null;
		}
	}

	/**
	 * Authority that work queued from the current context must keep.
	 *
	 * @return array|null Normalized authority (see JobAuthority), or null when the context is not narrowed.
	 */
	public static function current_job_authority(): ?array {
		if ( null === self::$acting_agent_id ) {
			return null;
		}

		return JobAuthority::normalize(
			array(
				'allowed_capabilities' => self::$capability_ceiling?->allowed_capabilities,
				'denied_capabilities'  => self::$capability_ceiling->denied_capabilities ?? array(),
				'scopes'               => self::active_ability_scopes(),
			)
		);
	}

	/**
	 * Ability scopes in force: the token's own and any carried by the running job.
	 *
	 * @return array<int,array>
	 */
	private static function active_ability_scopes(): array {
		$scopes = array();
		foreach ( array_merge( array( self::$agent_token_scope ), self::$job_scopes ) as $payload ) {
			$scope = AgentTokens::normalize_capability_payload( $payload )['stored_payload'];
			if ( null !== $scope ) {
				$scopes[] = $scope;
			}
		}

		return $scopes;
	}

	/**
	 * Set the Agents API execution principal for the current request.
	 *
	 * @since 0.103.15
	 *
	 * @param WP_Agent_Execution_Principal $principal Execution principal.
	 */
	public static function set_execution_principal( ?WP_Agent_Execution_Principal $principal ): void {
		self::$execution_principal = $principal;
		if ( null !== $principal && $principal->capability_ceiling instanceof \WP_Agent_Capability_Ceiling ) {
			self::$capability_ceiling = $principal->capability_ceiling;
		}
	}

	/**
	 * Get the current Agents API execution principal, if one is active.
	 *
	 * @since 0.103.15
	 *
	 * @return WP_Agent_Execution_Principal|null
	 */
	public static function get_execution_principal(): ?WP_Agent_Execution_Principal {
		return self::$execution_principal;
	}

	/**
	 * Set the cross-site caller context for the current request.
	 *
	 * Called by {@see \DataMachine\Core\Auth\AgentAuthMiddleware} after
	 * parsing canonical Agents API caller headers.
	 *
	 * @since 0.71.0
	 *
	 * @param \WP_Agent_Caller_Context $context
	 */
	public static function set_caller_context( \WP_Agent_Caller_Context $context ): void {
		self::$caller_context = $context;
	}

	/**
	 * Get the cross-site caller context for the current request.
	 *
	 * @since 0.71.0
	 *
	 * @return \WP_Agent_Caller_Context|null
	 */
	public static function get_caller_context(): ?\WP_Agent_Caller_Context {
		return self::$caller_context;
	}

	/**
	 * Get the acting agent ID, if in agent context.
	 *
	 * @since 0.47.0
	 *
	 * @return int|null Agent ID or null if not in agent context.
	 */
	public static function get_acting_agent_id(): ?int {
		// Human session principals supply storage scope only. Keep them out of
		// the token context fields used by can(), acting_user_id(), and ceilings.
		return self::$acting_agent_id ?? ( isset( self::$execution_principal->effective_agent_id ) && ctype_digit( self::$execution_principal->effective_agent_id )
			? (int) self::$execution_principal->effective_agent_id
			: null );
	}

	/**
	 * Get the acting token ID, if in agent bearer-token context.
	 *
	 * This enables login/client-level routing for integrations that need to
	 * distinguish multiple active tokens for the same agent.
	 *
	 * @since 0.47.1
	 *
	 * @return int|null Token ID or null if not in agent token context.
	 */
	public static function get_acting_token_id(): ?int {
		return self::$acting_token_id;
	}

	/**
	 * Check if currently executing in an agent context.
	 *
	 * @since 0.47.0
	 *
	 * @return bool True if a bearer token resolved to an agent.
	 */
	public static function in_agent_context(): bool {
		return null !== self::$acting_agent_id || null !== self::$agent_person_id;
	}

	/**
	 * Check whether the current token scope allows a Data Machine ability.
	 *
	 * Raw WordPress capabilities remain enforced separately through the Agents API
	 * capability ceiling. This method applies Data Machine's structured scope
	 * metadata: category allow-list, explicit ability allow-list, and deny-list.
	 *
	 * @since 1.0.0
	 *
	 * @param string $ability_slug Ability slug, e.g. datamachine/get-posts.
	 * @param string $category     Optional already-resolved ability category.
	 * @return bool
	 */
	public static function can_use_ability( string $ability_slug, string $category = '' ): bool {
		if ( '' === trim( $ability_slug ) ) {
			return false;
		}

		if ( null === self::$acting_agent_id ) {
			return true;
		}

		foreach ( self::active_ability_scopes() as $scope ) {
			if ( ! self::scope_allows_ability( $scope, $ability_slug, $category ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether one ability scope permits an ability.
	 *
	 * @param array  $scope        Normalized scope payload.
	 * @param string $ability_slug Ability slug.
	 * @param string $category     Optional already-resolved ability category.
	 * @return bool
	 */
	private static function scope_allows_ability( array $scope, string $ability_slug, string $category ): bool {
		$deny = (array) ( $scope['ability_deny'] ?? array() );
		if ( in_array( $ability_slug, $deny, true ) ) {
			return false;
		}

		$allow = (array) ( $scope['ability_allow'] ?? array() );
		if ( in_array( $ability_slug, $allow, true ) ) {
			return true;
		}

		$categories = (array) ( $scope['ability_categories'] ?? array() );
		if ( array() === $categories ) {
			return true;
		}

		if ( '' === $category ) {
			$registry = \WP_Abilities_Registry::get_instance();
			if ( method_exists( $registry, 'is_registered' ) && $registry->is_registered( $ability_slug ) ) {
				$ability = $registry->get_registered( $ability_slug );
				if ( $ability instanceof \WP_Ability ) {
					$category = (string) $ability->get_category();
				}
			}
		}

		return '' !== $category && in_array( $category, $categories, true );
	}

	/**
	 * Whether the current token scope names an ability explicitly.
	 *
	 * Category-level grants are not enough for this check: it is used for
	 * abilities that must be opted into one by one (for example bundle import).
	 * Outside an agent token context, or for a full-ceiling token, it returns true.
	 *
	 * @param string $ability_slug Ability slug.
	 * @return bool
	 */
	public static function token_explicitly_allows_ability( string $ability_slug ): bool {
		if ( null === self::$acting_agent_id ) {
			return true;
		}

		foreach ( self::active_ability_scopes() as $scope ) {
			if ( in_array( $ability_slug, (array) ( $scope['ability_deny'] ?? array() ), true )
				|| ! in_array( $ability_slug, (array) ( $scope['ability_allow'] ?? array() ), true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the acting agent's owner holds a Data Machine action capability.
	 *
	 * Checks the owner's own WordPress capabilities (the agent ceiling). Only
	 * meaningful in an agent context; returns false otherwise.
	 *
	 * @param string $action Action key.
	 * @return bool
	 */
	public static function agent_owner_can( string $action ): bool {
		if ( null === self::$acting_agent_id || self::$agent_owner_id <= 0 ) {
			return false;
		}

		return self::user_can( self::$agent_owner_id, $action )
			&& ( null === self::$agent_person_id || self::user_can( self::$agent_person_id, $action ) );
	}

	/**
	 * Whether the current context may administer any agent.
	 *
	 * True for WP-CLI and Action Scheduler runs with no acting principal,
	 * system/pre-authenticated contexts, and principals that can manage agents
	 * while acting as a site administrator. An agent running inside a queue is
	 * evaluated against its owner's capabilities. Used where a caller may act on agents it neither owns nor
	 * holds an admin grant for (cross-owner import upgrades, choosing an owner).
	 *
	 * @return bool
	 */
	public static function can_administer_agents(): bool {
		if ( self::is_trusted_runtime() ) {
			return true;
		}

		if ( ! self::can( 'manage_agents' ) || self::is_limited_to_site() ) {
			return false;
		}

		if ( ! self::in_agent_context() && self::$authenticated_context ) {
			return true;
		}

		$user_id = self::acting_user_id();
		return $user_id > 0 && user_can( $user_id, 'manage_options' );
	}

	/**
	 * Whether this is a person-scoped agent tool invocation.
	 */
	public static function in_agent_person_context(): bool {
		return null !== self::$agent_person_id;
	}

	/**
	 * Check if an agent can perform an action.
	 *
	 * Enforces the capability ceiling:
	 * 1. If token has capability restrictions, check the action is in the allowed list
	 * 2. Check the owner's WordPress capabilities (the ceiling — agent can never exceed)
	 *
	 * @since 0.47.0
	 *
	 * @param string $action Action key.
	 * @return bool
	 */
	private static function agent_can( string $action ): bool {
		$capability = self::CAPABILITY_MAP[ $action ] ?? null;
		if ( empty( $capability ) || self::$agent_owner_id <= 0 ) {
			return false;
		}

		$principal = self::$execution_principal ?? WP_Agent_Execution_Principal::user_session(
			self::$agent_owner_id,
			(string) self::$acting_agent_id,
			WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST,
			array(),
			null,
			null,
			self::$capability_ceiling
		);

		$policy = new \WP_Agent_WordPress_Authorization_Policy(
			null,
			static fn( int $user_id, string $required_capability ): bool => self::user_has_capability( $user_id, $required_capability )
		);

		return $policy->can( $principal, $capability, array( 'capability_ceiling' => self::$capability_ceiling ) );
	}

	/**
	 * Resolve user_id for scoped REST API queries.
	 *
	 * Determines whose data should be returned based on the request:
	 * - If `user_id` param is present and caller is admin → use that user_id
	 * - If caller is admin and no `user_id` param → return null (all users)
	 * - If caller is non-admin → always return their own user_id
	 *
	 * @since 0.40.0
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @param string           $action  Action key for admin check (default: 'manage_flows').
	 * @return int|null User ID to filter by, or null for all users (admin default).
	 */
	public static function resolve_scoped_user_id( \WP_REST_Request $request, string $action = 'manage_flows' ): ?int {
		$requested_user_id = $request->get_param( 'user_id' );
		$is_admin          = self::can( $action );

		// Admin with explicit user filter → scope to that user.
		if ( $is_admin && null !== $requested_user_id && '' !== $requested_user_id ) {
			return (int) $requested_user_id;
		}

		// Admin with no filter → all users.
		if ( $is_admin ) {
			return null;
		}

		// Non-admin → always their own data.
		return self::acting_user_id();
	}

	/**
	 * Check if the acting user owns a resource.
	 *
	 * Returns true if:
	 * - Resource has user_id 0 (single-agent mode, anyone can access)
	 * - Resource belongs to the acting user
	 * - Acting user is an admin (can manage any resource)
	 *
	 * @since 0.40.0
	 *
	 * @param int    $resource_user_id User ID on the resource record.
	 * @param string $action           Action key for admin check (default: 'manage_flows').
	 * @return bool True if the acting user can access this resource.
	 */
	public static function owns_resource( int $resource_user_id, string $action = 'manage_flows' ): bool {
		// Single-agent mode resources (user_id 0) are accessible to anyone with the capability.
		if ( 0 === $resource_user_id ) {
			return true;
		}

		// Admins can access any resource.
		if ( self::has_privileged_resource_access( $action ) ) {
			return true;
		}

		// Owner check.
		return self::acting_user_id() === $resource_user_id;
	}

	/**
	 * Whether the current scope may operate across resource owners.
	 *
	 * @param string $action Data Machine action key.
	 * @return bool
	 */
	public static function has_privileged_resource_access( string $action = 'manage_flows' ): bool {
		// Agents, and what they know about people, are kept for the whole network.
		if ( 'manage_agents' === $action && self::is_limited_to_site() ) {
			return false;
		}
		return self::can( $action ) && ( self::is_authenticated_context() || self::is_trusted_runtime() || current_user_can( 'manage_options' ) );
	}

	/**
	 * Whether this is an operator WP-CLI or Action Scheduler run with no acting principal.
	 *
	 * Trusted runtime contexts never apply while an acting agent (bearer token
	 * or pipeline AI step) or an authenticated acting user is installed: those
	 * principals are always evaluated against their own capabilities.
	 *
	 * @return bool
	 */
	public static function is_trusted_runtime(): bool {
		if ( self::in_agent_context() ) {
			return false;
		}

		if ( self::$authenticated_context && self::$authenticated_user_id > 0 ) {
			return false;
		}

		$trusted = ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) ) || doing_action( 'action_scheduler_run_queue' );

		/**
		 * Filter whether a principal-less runtime context is trusted as an operator.
		 *
		 * @param bool $trusted Whether the context is WP-CLI or an Action Scheduler queue run.
		 */
		return (bool) apply_filters( 'datamachine_trusted_runtime_context', $trusted );
	}

	/**
	 * Whether the acting scope may access a flow row.
	 *
	 * @param array|int $flow Flow row or flow ID. Missing flows return true so callers report not-found.
	 * @return bool
	 */
	public static function can_access_flow( $flow ): bool {
		if ( ! is_array( $flow ) ) {
			$flow_id = (int) $flow;
			if ( $flow_id <= 0 ) {
				return true;
			}
			$flow = ( new \DataMachine\Core\Database\Flows\Flows() )->get_flow( $flow_id );
			if ( ! is_array( $flow ) ) {
				return true;
			}
		}

		return self::can_access_owned_row( $flow );
	}

	/**
	 * Whether the acting scope may access a pipeline row.
	 *
	 * @param array|int $pipeline Pipeline row or pipeline ID. Missing pipelines return true so callers report not-found.
	 * @return bool
	 */
	public static function can_access_pipeline( $pipeline ): bool {
		if ( ! is_array( $pipeline ) ) {
			$pipeline_id = (int) $pipeline;
			if ( $pipeline_id <= 0 ) {
				return true;
			}
			$pipeline = ( new \DataMachine\Core\Database\Pipelines\Pipelines() )->get_pipeline( $pipeline_id );
			if ( ! is_array( $pipeline ) ) {
				return true;
			}
		}

		return self::can_access_owned_row( $pipeline );
	}

	/**
	 * Whether the acting scope may access a job row referenced by workflow input.
	 *
	 * @param int $job_id Job ID. Missing jobs return true so callers report not-found.
	 * @return bool
	 */
	public static function can_access_job_id( int $job_id ): bool {
		if ( $job_id <= 0 ) {
			return true;
		}

		$job = ( new \DataMachine\Core\Database\Jobs\Jobs() )->get_job( $job_id );
		return ! is_array( $job ) || self::can_access_owned_row( $job );
	}

	/**
	 * Check ownership of a row carrying user_id / agent_id columns.
	 *
	 * @param array $row Flow, pipeline, or job row.
	 * @return bool
	 */
	public static function can_access_owned_row( array $row ): bool {
		$agent_id = isset( $row['agent_id'] ) && (int) $row['agent_id'] > 0 ? (int) $row['agent_id'] : null;
		$user_id  = max( 0, (int) ( $row['user_id'] ?? 0 ) );

		if ( null === $agent_id && 0 === $user_id ) {
			return self::can_manage();
		}

		return self::owns_agent_resource( $agent_id, $user_id );
	}

	/**
	 * Validate every flow, pipeline, job, and agent reference in workflow ability input.
	 *
	 * Shared permission gate for Flow, FlowStep, Pipeline, Queue, Webhook
	 * trigger, memory-file, and Engine abilities. Recognised keys: flow_id,
	 * source_flow_id, flow_ids, flow_step_id, pipeline_id, source_pipeline_id,
	 * target_pipeline_id, pipeline_ids, pipeline_step_id, job_id, and the agent
	 * target key agent_id. Nested `updates` / `steps` / `flow_configs` / `flows` / `pipelines`
	 * entries are checked too, and cross-owner `global_scope` operations
	 * require privileged resource access.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_access_workflow_input( $input ): bool {
		if ( ! is_array( $input ) ) {
			return true;
		}

		foreach ( array( 'flow_id', 'source_flow_id' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) && ! self::can_access_flow( (int) $input[ $key ] ) ) {
				return false;
			}
		}

		foreach ( array( 'pipeline_id', 'source_pipeline_id', 'target_pipeline_id' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) && ! self::can_access_pipeline( (int) $input[ $key ] ) ) {
				return false;
			}
		}

		foreach ( (array) ( $input['flow_ids'] ?? array() ) as $flow_id ) {
			if ( is_scalar( $flow_id ) && ! self::can_access_flow( (int) $flow_id ) ) {
				return false;
			}
		}

		foreach ( (array) ( $input['pipeline_ids'] ?? array() ) as $pipeline_id ) {
			if ( is_scalar( $pipeline_id ) && ! self::can_access_pipeline( (int) $pipeline_id ) ) {
				return false;
			}
		}

		if ( isset( $input['flow_step_id'] ) && is_string( $input['flow_step_id'] ) ) {
			$position = strrpos( $input['flow_step_id'], '_' );
			if ( false !== $position ) {
				$flow_id = substr( $input['flow_step_id'], $position + 1 );
				if ( ctype_digit( $flow_id ) && ! self::can_access_flow( (int) $flow_id ) ) {
					return false;
				}
			}
		}

		if ( isset( $input['pipeline_step_id'] ) && is_string( $input['pipeline_step_id'] ) ) {
			$position = strpos( $input['pipeline_step_id'], '_' );
			if ( false !== $position ) {
				$pipeline_id = substr( $input['pipeline_step_id'], 0, $position );
				if ( ctype_digit( $pipeline_id ) && ! self::can_access_pipeline( (int) $pipeline_id ) ) {
					return false;
				}
			}
		}

		if ( isset( $input['job_id'] ) && is_scalar( $input['job_id'] ) && ! self::can_access_job_id( (int) $input['job_id'] ) ) {
			return false;
		}

		if ( isset( $input['agent_id'] ) && is_scalar( $input['agent_id'] ) && (int) $input['agent_id'] > 0
			&& ! self::can_access_agent( (int) $input['agent_id'], self::role_to_work_as_agent() ) ) {
			return false;
		}

		if ( ! empty( $input['global_scope'] ) && ! self::has_privileged_resource_access( 'manage_flows' ) ) {
			return false;
		}

		foreach ( array( 'updates', 'steps', 'flow_configs', 'flows', 'pipelines' ) as $key ) {
			foreach ( (array) ( $input[ $key ] ?? array() ) as $entry ) {
				if ( is_array( $entry ) && ! self::can_access_workflow_input( $entry ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Scope list filters to rows the acting principal may access.
	 *
	 * Privileged operators keep the caller-supplied filters. Other callers keep
	 * an explicit agent_id (validated by can_access_workflow_input()) and are
	 * otherwise restricted to rows they own.
	 *
	 * @param int|null $user_id  Requested user filter.
	 * @param int|null $agent_id Requested agent filter.
	 * @param string   $action   Action key for the privileged check.
	 * @return array{0: int|null, 1: int|null} Scoped [user_id, agent_id].
	 */
	public static function scope_owner_filters( ?int $user_id, ?int $agent_id, string $action = 'manage_flows' ): array {
		if ( self::has_privileged_resource_access( $action ) ) {
			return array( $user_id, $agent_id );
		}

		if ( null !== $agent_id && $agent_id > 0 && self::can_access_agent( $agent_id ) ) {
			return array( null, $agent_id );
		}

		return array( self::acting_user_id(), null );
	}

	/**
	 * Agent IDs the acting user owns or holds an access grant for.
	 *
	 * @return int[]
	 */
	public static function accessible_agent_ids(): array {
		$user_id = self::acting_user_id();
		if ( $user_id <= 0 ) {
			return array();
		}

		$owned = array_map(
			static fn( $agent ) => (int) ( $agent['agent_id'] ?? 0 ),
			( new \DataMachine\Core\Database\Agents\Agents() )->get_all_by_owner_id( $user_id )
		);

		$granted = ( new \DataMachine\Core\Database\Agents\AgentAccess() )->get_agent_ids_for_user( $user_id );

		return array_values( array_unique( array_filter( array_merge( $owned, array_map( 'intval', $granted ) ) ) ) );
	}

	/**
	 * Whether the acting principal may read logs for every agent.
	 *
	 * @return bool
	 */
	public static function can_view_all_logs(): bool {
		return self::has_privileged_resource_access( 'view_logs' );
	}

	/**
	 * Workflow ability permission gate: management capability plus row access.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_manage_workflow_input( $input = null ): bool {
		return self::can_manage() && self::can_access_workflow_input( $input );
	}

	/**
	 * Resolve agent_id for scoped REST API queries.
	 *
	 * Determines which agent's data should be returned based on the request:
	 * - If `agent_id` param is present and caller has access → use that agent_id
	 * - If caller is admin and no `agent_id` param → return null (all agents)
	 * - If caller is non-admin → resolve via ownership, then access grants
	 *
	 * @since 0.41.0
	 * @since 0.57.0 Non-admin fallback checks access grants when user owns no agent.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @param string           $action  Action key for admin check (default: 'manage_flows').
	 * @return int|null Agent ID to filter by, or null for all agents (admin default).
	 */
	public static function resolve_scoped_agent_id( \WP_REST_Request $request, string $action = 'manage_flows' ): ?int {
		$requested_agent    = $request->get_param( 'agent' );
		$requested_agent_id = $request->get_param( 'agent_id' );
		$requested_slug     = $request->get_param( 'agent_slug' );
		$is_admin           = self::can( $action );

		// Explicit agent parameter — use it if caller has access. `agent` and
		// `agent_slug` are slug-first aliases; `agent_id` remains compatible.
		if (
			( null !== $requested_agent && '' !== $requested_agent )
			|| ( null !== $requested_slug && '' !== $requested_slug )
			|| ( null !== $requested_agent_id && '' !== $requested_agent_id )
		) {
			$context = array();
			if ( null !== $requested_agent && '' !== $requested_agent ) {
				$context['agent'] = (string) $requested_agent;
			}
			if ( null !== $requested_slug && '' !== $requested_slug ) {
				$context['agent_slug'] = (string) $requested_slug;
			}
			if ( null !== $requested_agent_id && '' !== $requested_agent_id ) {
				$context['agent_id'] = (int) $requested_agent_id;
			}

			try {
				if ( isset( $context['agent'] ) ) {
					$identity = ( new \DataMachine\Core\Agents\AgentIdentityResolver() )->resolve_agent_identity( $context['agent'] );
					unset( $context['agent'] );
					$context['agent_id']   = $context['agent_id'] ?? $identity->agent_id;
					$context['agent_slug'] = $context['agent_slug'] ?? $identity->agent_slug;
				}

				$agent_id = ( new \DataMachine\Core\Agents\AgentIdentityResolver() )->resolve_agent_identity( $context )->agent_id;
			} catch ( \InvalidArgumentException $e ) {
				return null;
			}

			// Admins can access any agent, unless the network has others'.
			if ( $is_admin && ! self::is_limited_to_site() ) {
				return $agent_id;
			}

			// Non-admin: verify they have access to this agent.
			if ( self::can_access_agent( $agent_id ) ) {
				return $agent_id;
			}

			// Fallback: try user_id-based scoping via resolve_scoped_user_id.
			return null;
		}

		// Admin with no filter → all agents.
		if ( $is_admin ) {
			return null;
		}

		// Non-admin with no explicit agent_id: resolve via owner_id first.
		$user_id     = self::acting_user_id();
		$agents_repo = new \DataMachine\Core\Database\Agents\Agents();
		$agent       = $agents_repo->get_by_owner_id( $user_id );

		if ( $agent ) {
			return (int) $agent['agent_id'];
		}

		// Fallback: check access grants (user may have access to an agent they don't own).
		$access_repo    = new \DataMachine\Core\Database\Agents\AgentAccess();
		$accessible_ids = $access_repo->get_agent_ids_for_user( $user_id );

		if ( ! empty( $accessible_ids ) ) {
			return $accessible_ids[0];
		}

		// No agent found — return 0 which will match nothing (safe fallback).
		return 0;
	}

	/**
	 * Check if the acting user can access an agent.
	 *
	 * Returns true if:
	 * - User is an admin (manage_options or authenticated context)
	 * - User is the agent's owner
	 * - User has an explicit access grant via agent_access table
	 *
	 * @since 0.41.0
	 *
	 * @param int    $agent_id     Agent ID to check.
	 * @param string $minimum_role Minimum role required (default: 'viewer').
	 * @return bool True if the acting user can access this agent.
	 */
	public static function can_access_agent( int $agent_id, string $minimum_role = 'viewer' ): bool {
		// Admins and principal-less operator runtimes can access any agent.
		if ( self::is_trusted_runtime() || ( self::can( 'manage_agents' ) && ( self::is_authenticated_context() || current_user_can( 'manage_options' ) ) && self::is_agent_of_site( $agent_id, $minimum_role ) ) ) {
			return true;
		}

		$user_id = self::acting_user_id();

		if ( $user_id <= 0 ) {
			return false;
		}

		// Check if user is the agent owner.
		$agents_repo = new \DataMachine\Core\Database\Agents\Agents();
		$agent       = $agents_repo->get_agent( $agent_id );

		if ( $agent && (int) $agent['owner_id'] === $user_id ) {
			return true;
		}

		// Check explicit access grants.
		$access_repo = new \DataMachine\Core\Database\Agents\AgentAccess();
		$grant       = $access_repo->get_access( (string) $agent_id, $user_id );
		$can_access  = $grant instanceof \WP_Agent_Access_Grant && $grant->role_meets( $minimum_role );

		/**
		 * Filter whether a user can access an agent.
		 *
		 * Allows plugins to grant or deny agent access based on custom logic
		 * (e.g. team membership, organization roles, subscription status).
		 * Returning true from this filter overrides the default access check.
		 *
		 * @since 0.62.0
		 *
		 * @param bool   $can_access   Whether the user can access the agent.
		 * @param int    $agent_id     Agent ID.
		 * @param int    $user_id      User ID.
		 * @param string $minimum_role Minimum role required.
		 */
		return apply_filters( 'datamachine_can_access_agent', $can_access, $agent_id, $user_id, $minimum_role );
	}

	/**
	 * The role it takes to have a flow run as an agent, which gives it the agent owner's permissions.
	 */
	public static function role_to_work_as_agent(): string {
		return self::is_limited_to_site() ? 'operator' : 'viewer';
	}

	/**
	 * Whether administering this site is enough to reach an agent.
	 *
	 * On a network whose sites are separate, that takes an agent that belongs to this site alone. An
	 * agent runs with its owner's permissions, so one of a network administrator can only be seen.
	 */
	private static function is_agent_of_site( int $agent_id, string $minimum_role ): bool {
		if ( ! self::is_limited_to_site() ) {
			return true;
		}
		$agent = ( new \DataMachine\Core\Database\Agents\Agents() )->get_agent( $agent_id );
		if ( ! $agent ) {
			return true; // Callers report that it doesn't exist.
		}
		return get_current_blog_id() === (int) ( $agent['site_scope'] ?? 0 )
			&& ( 'viewer' === $minimum_role || ! is_super_admin( (int) $agent['owner_id'] ) );
	}

	/**
	 * Check if the acting user owns a resource scoped by agent_id.
	 *
	 * Returns true if:
	 * - Resource has agent_id NULL (single-agent mode, anyone can access)
	 * - User can access the resource's agent
	 * - Fallback to user_id-based ownership check
	 *
	 * @since 0.41.0
	 *
	 * @param int|null $resource_agent_id Agent ID on the resource record (null = unscoped).
	 * @param int      $resource_user_id  User ID on the resource record.
	 * @param string   $action            Action key for admin check (default: 'manage_flows').
	 * @return bool True if the acting user can access this resource.
	 */
	public static function owns_agent_resource( ?int $resource_agent_id, int $resource_user_id, string $action = 'manage_flows' ): bool {
		// Unscoped resources (agent_id NULL) — fall back to user_id check.
		if ( null === $resource_agent_id ) {
			return self::owns_resource( $resource_user_id, $action );
		}

		// Agent-scoped — check agent access.
		return self::can_access_agent( $resource_agent_id, self::role_to_work_as_agent() );
	}

	/**
	 * Check capability for a specific user against Data Machine action.
	 *
	 * @since 0.37.0
	 *
	 * @param int    $user_id User ID.
	 * @param string $action  Action key.
	 * @return bool
	 */
	private static function user_can( int $user_id, string $action ): bool {
		$mapped_capability = self::CAPABILITY_MAP[ $action ] ?? null;

		if ( null === $mapped_capability ) {
			return false;
		}

		return self::user_has_capability( $user_id, $mapped_capability );
	}

	/**
	 * Check a concrete WordPress capability for a user under Data Machine policy.
	 *
	 * Administrators retain Data Machine admin behavior through manage_options;
	 * named Data Machine caps remain the narrower operator/viewer surface.
	 *
	 * @since 0.103.15
	 *
	 * @param int    $user_id    User ID.
	 * @param string $capability WordPress capability.
	 * @return bool
	 */
	private static function user_has_capability( int $user_id, string $capability ): bool {
		return user_can( $user_id, $capability ) || user_can( $user_id, 'manage_options' );
	}
}
