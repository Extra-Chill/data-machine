<?php
/**
 * Shared agent-side ability dispatcher.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\AI\Abilities;

use AgentsAPI\AI\Tools\WP_Agent_Tool_Parameters;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use function AgentsAPI\AI\Approvals\agents_maybe_approve_result;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves Abilities API abilities and invokes core WP_Ability::execute().
 */
class WP_Agent_Ability_Dispatcher {

	/**
	 * Redacted placeholder used for sensitive parameter values.
	 */
	public const REDACTED_VALUE = WP_Agent_Tool_Parameters::REDACTED_VALUE;

	/**
	 * Caller source for abilities dispatched by the ability tool executor.
	 */
	public const CALLER_TOOL_EXECUTOR = 'tool_executor';

	/**
	 * Caller source for abilities dispatched through agents/ability-call.
	 */
	public const CALLER_ABILITY_CALL = 'ability_call';

	/**
	 * Stack of in-flight model-driven dispatch frames.
	 *
	 * @var array<int,array{source:string,agent:string,principal:?WP_Agent_Execution_Principal,session_id:string,chat_claim:?array{run_id:string,token:string,workspace:?\AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope}}>
	 */
	private static array $model_calls = array();

	/**
	 * Dispatch an ability on behalf of a model tool call.
	 *
	 * Marks the execution as model-driven for its duration so permission
	 * callbacks can distinguish it from a direct human/operator request, and
	 * drops any caller-supplied identity parameter. A declared capability ceiling
	 * bounds every capability check the ability makes, including its permission
	 * callback; nested dispatches stay inside the ceilings already in effect.
	 *
	 * @param string                            $ability_name Registered ability name.
	 * @param array<mixed>                      $parameters   Ability parameters.
	 * @param string                            $source       Caller source (one of the CALLER_* constants).
	 * @param string                            $agent        Effective agent driving the call, when known.
	 * @param WP_Agent_Execution_Principal|null $principal    Trusted host execution principal, if available.
	 * @param \WP_Agent_Capability_Ceiling|null $ceiling      Capability ceiling for this call. Defaults to the principal's ceiling.
	 * @param string                            $session_id   Conversation session the call belongs to, when known.
	 * @param array{run_id:string,token:string,workspace:?\AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope}|null $chat_claim Runtime-bound chat claim.
	 * @return mixed|\WP_Error Ability result, or a WP_Error before dispatch. See `agents_maybe_approve_result()` for one that asks for approval.
	 */
	public static function dispatch_for_model( string $ability_name, array $parameters, string $source, string $agent = '', ?WP_Agent_Execution_Principal $principal = null, ?\WP_Agent_Capability_Ceiling $ceiling = null, string $session_id = '', ?array $chat_claim = null ) {
		unset( $parameters[ WP_Agent_Tool_Parameters::RESERVED_IDENTITY_PARAMETER ] );

		$parent = self::current_model_call();
		if ( '' === $agent && null !== $parent ) {
			$agent = $parent['agent'];
		}

		if ( null === $chat_claim ) {
			if ( null === $parent ) {
				$chat_claim = self::host_chat_claim( $agent, '' !== $session_id ? $session_id : self::current_session_id() );
			} elseif ( $parent['agent'] === $agent ) {
				$chat_claim = self::current_chat_claim();
			}
		}
		if ( 'agents/send-message' === $ability_name && null !== $chat_claim ) {
			$parameters['run_id'] = $chat_claim['run_id'];
		}

		self::$model_calls[] = array(
			'chat_claim' => $chat_claim,
			'source'     => $source,
			'agent'      => $agent,
			'principal'  => $principal ?? self::current_model_principal(),
			'session_id' => '' !== $session_id ? $session_id : ( self::$model_calls[ count( self::$model_calls ) - 1 ]['session_id'] ?? '' ),
		);

		try {
			return \WP_Agent_Capability_Scope::run(
				$ceiling ?? $principal?->capability_ceiling,
				static fn() => agents_maybe_approve_result( self::dispatch( $ability_name, $parameters ) )
			);
		} finally {
			array_pop( self::$model_calls );
		}
	}

	/**
	 * Return the innermost model-driven dispatch frame, if any.
	 *
	 * @return array{source:string,agent:string}|null
	 */
	public static function current_model_call(): ?array {
		$count = count( self::$model_calls );

		if ( 0 === $count ) {
			return null;
		}
		$call = self::$model_calls[ $count - 1 ];
		return array(
			'source' => $call['source'],
			'agent'  => $call['agent'],
		);
	}

	/** @return array{run_id:string,token:string,workspace:?\AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope}|null Runtime-bound chat claim. */
	public static function current_chat_claim(): ?array {
		return self::$model_calls[ count( self::$model_calls ) - 1 ]['chat_claim'] ?? null;
	}

	/**
	 * Return the claimed chat turn an agent is running in a conversation, as its host knows it.
	 *
	 * @return array{run_id:string,token:string,workspace:?\AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope}|null
	 */
	public static function host_chat_claim( string $agent, string $session_id ): ?array {
		if ( '' === $agent || '' === $session_id ) {
			return null;
		}
		/**
		 * Filters the claimed chat turn an agent is running in a conversation.
		 *
		 * For hosts whose runtime calls abilities or composes chat context outside the
		 * conversation loop. Return only a claim the host was handed for this agent and
		 * session, never one from ability input. Agents API checks it against the run.
		 *
		 * @param mixed  $claim      Null, or an array with `run_id`, `token` and an optional `workspace` scope.
		 * @param string $agent      Agent slug.
		 * @param string $session_id Conversation session ID.
		 */
		$claim = apply_filters( 'agents_api_current_chat_claim', null, $agent, $session_id );
		if ( ! is_array( $claim ) || ! is_string( $claim['run_id'] ?? null ) || ! is_string( $claim['token'] ?? null ) || '' === $claim['run_id'] || '' === $claim['token'] ) {
			return null;
		}
		$workspace = $claim['workspace'] ?? null;
		return array(
			'run_id'    => $claim['run_id'],
			'token'     => $claim['token'],
			'workspace' => $workspace instanceof \AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope ? $workspace : null,
		);
	}

	/** Return the trusted principal for the active model dispatch, if supplied by its host. */
	public static function current_model_principal(): ?WP_Agent_Execution_Principal {
		return self::$model_calls[ count( self::$model_calls ) - 1 ]['principal'] ?? null;
	}

	/** Return the conversation session the running ability call belongs to, or ''. */
	public static function current_session_id(): string {
		$session_id = self::$model_calls[ count( self::$model_calls ) - 1 ]['session_id'] ?? '';
		/**
		 * Filters the conversation session the running ability call belongs to.
		 *
		 * For hosts whose runtime calls abilities outside the conversation loop.
		 * Return only a session the host has verified, never one from ability input.
		 *
		 * @param mixed $session_id Session ID, or an empty string when unknown.
		 */
		$filtered = apply_filters( 'agents_api_current_session_id', $session_id );
		return is_string( $filtered ) ? trim( $filtered ) : '';
	}

	/**
	 * Dispatch an ability through WordPress core's WP_Ability::execute().
	 *
	 * @param string       $ability_name Registered ability name.
	 * @param array<mixed> $parameters   Ability parameters.
	 * @return mixed|\WP_Error Ability result, or a WP_Error before dispatch.
	 */
	public static function dispatch( string $ability_name, array $parameters = array() ) {
		$ability_name = trim( $ability_name );
		if ( '' === $ability_name ) {
			return new \WP_Error( 'ability_name_missing', 'Ability name is required.' );
		}

		if ( ! function_exists( 'wp_get_ability' ) ) {
			return new \WP_Error( 'abilities_api_missing', 'Abilities API is not loaded; cannot dispatch ability.' );
		}

		$ability = wp_get_ability( $ability_name );
		if ( ! $ability instanceof \WP_Ability ) {
			return new \WP_Error( 'ability_not_found', 'Ability is not registered.', array( 'ability_name' => $ability_name ) );
		}

		return $ability->execute( $parameters );
	}

	/**
	 * Return ability parameters with sensitive values redacted.
	 *
	 * Sensitivity is detected from explicit ability metadata and JSON-schema
	 * annotations, then backed by a conservative key-name fallback.
	 *
	 * @param string       $ability_name Registered ability name.
	 * @param array<mixed> $parameters   Raw ability parameters.
	 * @return array<string,mixed> Redacted parameters.
	 */
	public static function redacted_parameters( string $ability_name, array $parameters ): array {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( trim( $ability_name ) ) : null;
		$schema  = $ability instanceof \WP_Ability ? $ability->get_input_schema() : array();
		$meta    = array();

		if ( $ability instanceof \WP_Ability && method_exists( $ability, 'get_meta_item' ) ) {
			$meta['sensitive_parameters']  = $ability->get_meta_item( 'sensitive_parameters', array() );
			$meta['parameter_sensitivity'] = $ability->get_meta_item( 'parameter_sensitivity', array() );
		}

		return WP_Agent_Tool_Parameters::redactedParameters( $parameters, array_merge( $meta, $schema ) );
	}

	/**
	 * Resolve sensitive parameter paths declared by an ability.
	 *
	 * @param \WP_Ability $ability Ability object.
	 * @return array<string,bool> Dot paths keyed to true.
	 */
	public static function sensitive_parameter_paths( \WP_Ability $ability ): array {
		$definition = $ability->get_input_schema();
		if ( method_exists( $ability, 'get_meta_item' ) ) {
			$definition['sensitive_parameters']  = $ability->get_meta_item( 'sensitive_parameters', array() );
			$definition['parameter_sensitivity'] = $ability->get_meta_item( 'parameter_sensitivity', array() );
		}

		return WP_Agent_Tool_Parameters::sensitiveParameterPaths( $definition );
	}
}
