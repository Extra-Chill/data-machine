<?php
/**
 * Who may decide a pending action besides the people Agents API allows.
 *
 * @package DataMachine\Engine\AI\Actions
 */

namespace DataMachine\Engine\AI\Actions;

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Default_Pending_Action_Resolver;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Handler;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Agents\AgentIdentityResolver;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Workspace\WordPressWorkspaceScope;

use function AgentsAPI\AI\Approvals\agents_get_approval_mode;
use function AgentsAPI\AI\Approvals\agents_pending_action_execution_principal;
use function AgentsAPI\AI\Approvals\agents_pending_action_model_caller;

defined( 'ABSPATH' ) || exit;

/**
 * Adds signed links and resolver grants to the built-in rule.
 *
 * A signed link decides only the action and decision it was signed for. An
 * agent or system task needs a resolver grant stored with the action. Everyone
 * else keeps the built-in rule. Decision payload and context come from the
 * caller: they can fail a grant's evidence requirement, never satisfy identity.
 */
final class PendingActionDecisionPolicy {

	public static function register(): void {
		add_filter( 'agents_pending_action_can_resolve', array( self::class, 'can_resolve' ), 10, 6 );
		add_filter( 'agents_api_approval_mode', array( self::class, 'approval_mode' ), 5, 4 );
	}

	/**
	 * Use the mode a person saved for the agent's slug: actions name Data Machine agents as `agent:<id>`.
	 *
	 * @param mixed                   $mode    Mode so far.
	 * @param WP_Agent_Pending_Action $action  Action.
	 * @param int                     $user_id Person.
	 * @param string                  $tool    Tool the action is for.
	 */
	public static function approval_mode( mixed $mode, WP_Agent_Pending_Action $action, int $user_id, string $tool = '' ): mixed {
		$name = (string) $action->get_agent();
		if ( ! str_starts_with( $name, 'agent:' ) ) {
			return $mode;
		}
		$agent = ( new Agents() )->get_agent( (int) substr( $name, strlen( 'agent:' ) ) );
		return $agent ? agents_get_approval_mode( $user_id, (string) $agent['agent_slug'], $tool ) : $mode;
	}

	/**
	 * Filter callback for `agents_pending_action_can_resolve`.
	 *
	 * @param mixed                      $allowed  Built-in answer.
	 * @param WP_Agent_Pending_Action    $action   Stored action.
	 * @param WP_Agent_Approval_Decision $decision Decision.
	 * @param WP_Agent_Resolution_Actor  $actor    Authenticated actor.
	 * @param array<mixed>               $payload  Untrusted decision payload.
	 * @param array<mixed>               $context  Untrusted caller context.
	 */
	public static function can_resolve( mixed $allowed, WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, WP_Agent_Resolution_Actor $actor, array $payload = array(), array $context = array() ): bool {
		// The person decided this beforehand, so it isn't the agent's decision, though it is made during its call.
		if ( ! $actor->automatic && self::is_staged_by( $actor, $action ) ) {
			return false;
		}

		$type = self::resolver_type( $actor );
		if ( 'signed_url' === $type ) {
			return SignPendingActionResolutionAbility::is_resolving( $action->get_action_id(), $decision, $actor );
		}
		// Agents and system tasks need a grant, even when they run for someone who may decide.
		if ( true === $allowed && ! in_array( $type, array( 'agent', 'system_task' ), true ) ) {
			return true;
		}

		return 'user' !== $type && self::has_grant( $action, $decision, $actor, $type, $payload, $context );
	}

	/**
	 * Whether an actor could decide an action, asked without deciding it.
	 *
	 * @param array{action:WP_Agent_Pending_Action,user_id:int,ability_name:string} $record   Stored action.
	 * @param WP_Agent_Approval_Decision                                            $decision Decision.
	 * @param WP_Agent_Resolution_Actor                                             $actor    Authenticated actor.
	 */
	public static function may_decide( array $record, WP_Agent_Approval_Decision $decision, WP_Agent_Resolution_Actor $actor ): bool {
		$person  = WP_Agent_Default_Pending_Action_Resolver::person_id( $actor );
		$allowed = $person > 0 && ( $record['user_id'] === $person || current_user_can( 'manage_options' ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Agents API hook, asked with the arguments its resolver uses.
		$allowed = apply_filters( 'agents_pending_action_can_resolve', $allowed, $record['action'], $decision, $actor, array(), array() );
		if ( true !== $allowed ) {
			return false;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Agents API hook.
		$handler = apply_filters( 'wp_agent_pending_action_handlers', array() )[ $record['action']->get_kind() ] ?? null;

		return ! $handler instanceof WP_Agent_Pending_Action_Handler
			|| $handler->can_resolve_pending_action( $record['action'], $decision );
	}

	/**
	 * Whether the actor, or the agent driving this call, staged the action.
	 */
	private static function is_staged_by( WP_Agent_Resolution_Actor $actor, WP_Agent_Pending_Action $action ): bool {
		$staged_by = self::agent_key( $action->get_agent() );
		if ( '' === $staged_by ) {
			return false;
		}

		if ( self::agent_key( agents_pending_action_model_caller()['agent'] ?? null ) === $staged_by ) {
			return true;
		}

		// A person who merely has this agent selected is still a person.
		return ! in_array( self::resolver_type( $actor ), array( 'user', 'signed_url' ), true )
			&& self::agent_key( $actor->effective_agent_id ) === $staged_by;
	}

	/**
	 * One comparable key for an agent named as `agent:<id>`, `<id>` or its slug.
	 */
	private static function agent_key( ?string $agent ): string {
		$agent = trim( (string) $agent );
		if ( str_starts_with( $agent, 'agent:' ) ) {
			$agent = substr( $agent, strlen( 'agent:' ) );
		}
		if ( '' === $agent || ctype_digit( $agent ) ) {
			return $agent;
		}

		try {
			return (string) ( new AgentIdentityResolver() )->resolve_agent_id( $agent );
		} catch ( \InvalidArgumentException $error ) {
			unset( $error );
			return $agent;
		}
	}

	/**
	 * Kind of actor, from its authentication and never from caller data.
	 */
	private static function resolver_type( WP_Agent_Resolution_Actor $actor ): string {
		return match ( $actor->auth_source ) {
			SignPendingActionResolutionAbility::AUTH_SOURCE       => 'signed_url',
			WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN => 'agent',
			WP_Agent_Execution_Principal::AUTH_SOURCE_SYSTEM      => 'system_task',
			WP_Agent_Execution_Principal::AUTH_SOURCE_USER,
			WP_Agent_Execution_Principal::AUTH_SOURCE_APPLICATION_PASSWORD => $actor->autonomous ? 'agent' : 'user',
			default => 'operator' === $actor->actor_type ? 'operator' : 'unknown',
		};
	}

	/**
	 * Whether a grant stored with the action covers this actor and decision.
	 *
	 * @param WP_Agent_Pending_Action    $action   Stored action.
	 * @param WP_Agent_Approval_Decision $decision Decision.
	 * @param WP_Agent_Resolution_Actor  $actor    Authenticated actor.
	 * @param string                     $type     Kind of actor.
	 * @param array<mixed>               $payload  Decision payload.
	 * @param array<mixed>               $context  Caller context.
	 */
	private static function has_grant( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, WP_Agent_Resolution_Actor $actor, string $type, array $payload, array $context ): bool {
		$workspace = $action->get_workspace();
		if ( null === $workspace || $workspace->to_array() !== WordPressWorkspaceScope::current()->to_array() || ! self::session_matches( $action ) ) {
			return false;
		}

		$resolver = null !== $actor->actor_key ? $actor->actor_type . ':' . $actor->actor_key : 'user:' . $actor->acting_user_id;
		$grants   = PendingActionHelper::metadata( $action )['resolver_grants'] ?? array();
		foreach ( is_array( $grants ) ? $grants : array() as $grant ) {
			if ( is_array( $grant )
				&& self::covers( $grant['types'] ?? $grant['type'] ?? $grant['resolver_type'] ?? null, $type )
				&& self::covers( $grant['resolvers'] ?? $grant['resolver'] ?? null, $resolver )
				&& self::covers( $grant['decisions'] ?? $grant['decision'] ?? null, $decision->value() )
				&& self::covers( $grant['kinds'] ?? $grant['kind'] ?? null, $action->get_kind() )
				&& ( ! isset( $grant['agent_id'] ) || self::agent_key( (string) $grant['agent_id'] ) === self::agent_key( $action->get_agent() ) )
				&& ( ! isset( $grant['session_id'] ) || self::session( PendingActionHelper::context( $action ) ) === (string) $grant['session_id'] )
				&& self::has_fields( $grant['required_payload_fields'] ?? null, $payload )
				&& self::has_fields( $grant['required_context_fields'] ?? null, $context )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A machine bound to a session reaches only actions staged in that session.
	 */
	private static function session_matches( WP_Agent_Pending_Action $action ): bool {
		$principal = agents_pending_action_execution_principal() ?? PermissionHelper::get_execution_principal();
		$session   = null === $principal ? '' : self::session( $principal->request_metadata );

		return '' === $session || self::session( PendingActionHelper::context( $action ) ) === $session;
	}

	/**
	 * @param array<mixed> $values Context or request metadata.
	 */
	private static function session( array $values ): string {
		foreach ( array( 'session_id', 'transcript_session_id' ) as $key ) {
			if ( ! empty( $values[ $key ] ) && is_scalar( $values[ $key ] ) ) {
				return (string) $values[ $key ];
			}
		}

		return '';
	}

	/**
	 * Whether a grant constraint is absent or lists the value.
	 */
	private static function covers( mixed $constraint, string $value ): bool {
		$list = self::string_list( $constraint );
		return empty( $list ) || in_array( $value, $list, true );
	}

	/**
	 * @param mixed        $fields Required field names.
	 * @param array<mixed> $values Values the caller sent.
	 */
	private static function has_fields( mixed $fields, array $values ): bool {
		foreach ( self::string_list( $fields ) as $field ) {
			if ( ! isset( $values[ $field ] ) || '' === $values[ $field ] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @return string[]
	 */
	private static function string_list( mixed $value ): array {
		$list = array_filter( is_array( $value ) ? $value : array( $value ), 'is_scalar' );
		return array_values( array_filter( array_map( 'strval', $list ), static fn( string $item ): bool => '' !== $item ) );
	}
}
