<?php
/**
 * Agent Tool Abilities
 *
 * For a runtime outside WordPress that runs one of the site's agents: which tools the agent may
 * use here, and running one of them as the agent. Both resolve the agent's saved tool policy, so
 * the runtime can't reach a tool the agent doesn't have. Skill selection grants the skill reader
 * separately from tool policy.
 *
 * @package DataMachine\Abilities
 */

namespace DataMachine\Abilities;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\Tools\WP_Agent_Tool_Result;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Core\Auth\UserSessionAgentContext;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Engine\AI\Actions\ActionPolicyResolver;
use DataMachine\Engine\AI\ToolSchemaNormalizer;
use DataMachine\Engine\AI\Tools\SiteAbilityToolPolicy;
use DataMachine\Engine\AI\Tools\AgentSkillTool;
use DataMachine\Engine\AI\Tools\ToolExecutor;
use DataMachine\Engine\AI\Tools\ToolPolicyResolver;

use function AgentsAPI\AI\Approvals\agents_maybe_approve_result;
use function AgentsAPI\AI\Connectors\agents_chat_permission;

defined( 'ABSPATH' ) || exit;

class AgentToolAbilities {

	/** The mode of tools only a runtime outside WordPress gets, since they need the chat turn it is running. */
	public const MODE_RUNTIME = 'runtime';

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		AbilityRegistration::on_abilities_api_init( array( self::class, 'register' ) );
		self::$registered = true;
	}

	public static function register(): void {
		add_filter( 'wp_pre_execute_ability', array( self::class, 'guardPersonInput' ), 1, 3 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'guardRestPersonInput' ), 10, 3 );

		$agent_slug = array(
			'type'        => 'string',
			'description' => 'Slug of the agent. A slug no agent has is an error.',
		);

		$person_id = array(
			'type'        => 'integer',
			'description' => 'Local WP-CLI only. Run for this WordPress user, with no more permissions than the agent owner.',
		);

		wp_register_ability(
			'datamachine/list-agent-tools',
			array(
				'label'               => 'List Agent Tools',
				'description'         => 'List the tools an agent\'s saved tool policy gives it on this site, plus its skill reader when skills are available, with the parameters each takes. For a runtime outside WordPress that runs the agent. Tools of a flow\'s own steps are not included. With site_abilities, also lists the other abilities of the site\'s plugins its policy allows, marked deferred. A site can have hundreds.',
				'category'            => 'datamachine-agent',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug' ),
					'properties' => array(
						'agent_slug'     => $agent_slug,
						'person_id'      => $person_id,
						'site_abilities' => array(
							'type'        => 'boolean',
							'description' => 'Whether to include the abilities of the site\'s plugins that the policy allows without naming them.',
							'default'     => false,
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'tools'   => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'name'        => array( 'type' => 'string' ),
									'label'       => array( 'type' => 'string' ),
									'description' => array( 'type' => 'string' ),
									'parameters'  => array( 'type' => 'object' ),
									'ability'     => array( 'type' => 'string' ),
									'readonly'    => array( 'type' => 'boolean' ),
									'deferred'    => array( 'type' => 'boolean' ),
									'approval'    => array( 'type' => 'boolean' ),
								),
							),
						),
					),
				),
				'execute_callback'    => array( self::class, 'listTools' ),
				'permission_callback' => array( self::class, 'canUse' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array( 'readonly' => true ),
				),
			)
		);

		wp_register_ability(
			'datamachine/run-agent-tool',
			array(
				'label'               => 'Run Agent Tool',
				'description'         => 'Run one of the tools datamachine/list-agent-tools lists for an agent, as that agent: with its identity and its owner\'s permissions. Local WP-CLI callers may also limit the run to a person\'s permissions. The result is the tool\'s own, also when it fails.',
				'category'            => 'datamachine-agent',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug', 'tool' ),
					'properties' => array(
						'agent_slug' => $agent_slug,
						'person_id'  => $person_id,
						'tool'       => array(
							'type'        => 'string',
							'description' => 'Name of the tool.',
						),
						'parameters' => array(
							'type'        => 'object',
							'description' => 'The tool\'s parameters.',
							'default'     => array(),
						),
					),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( self::class, 'runTool' ),
				'permission_callback' => array( self::class, 'canUse' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}

	/** Return the explicit 403 before WordPress turns permission errors into generic failures. */
	public static function guardPersonInput( $pre, string $ability, $input ) {
		if ( in_array( $ability, array( 'datamachine/list-agent-tools', 'datamachine/run-agent-tool' ), true ) && is_array( $input ) && array_key_exists( 'person_id', $input ) ) {
			$permission = self::canUse( $input );
			if ( is_wp_error( $permission ) ) {
				return $permission;
			}
		}
		return $pre;
	}

	/** REST must return 403 even for callers who are not logged in. */
	public static function guardRestPersonInput( $response, array $handler, \WP_REST_Request $request ) {
		if ( null !== $response || ! preg_match( '#^/wp-abilities/v1/abilities/datamachine/(?:list-agent-tools|run-agent-tool)/run$#i', $request->get_route() ) ) {
			return $response;
		}
		$source = in_array( $request->get_method(), array( 'GET', 'DELETE' ), true ) ? $request->get_query_params() : $request->get_json_params();
		$input  = $source['input'] ?? null;
		return is_array( $input ) && array_key_exists( 'person_id', $input ) ? self::personInputForbidden() : $response;
	}

	/** A person or an operator's runtime may. An agent can't reach another's tools this way. */
	public static function canUse( $input = null ): bool|\WP_Error {
		$allowed = ! PermissionHelper::in_agent_context() && PermissionHelper::can_manage();
		if ( is_array( $input ) && array_key_exists( 'person_id', $input ) && ( ! $allowed || ! defined( 'WP_CLI' ) || true !== constant( 'WP_CLI' ) || wp_is_serving_rest_request() || wp_is_rest_endpoint() ) ) {
			return self::personInputForbidden();
		}
		return $allowed;
	}

	private static function personInputForbidden(): \WP_Error {
		return new \WP_Error( 'person_id_forbidden', 'Using person_id requires authorized local WP-CLI access.', array( 'status' => 403 ) );
	}

	/**
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public static function listTools( array $input ): array|\WP_Error {
		$agent = self::resolveAgent( $input );
		if ( is_wp_error( $agent ) ) {
			return $agent;
		}

		// The resolver excludes abilities already represented in $own, including the skill reader.
		$own    = self::toolsOf( $agent );
		$more   = empty( $input['site_abilities'] ) ? array() : ( new ToolPolicyResolver() )->siteAbilities( (int) $agent['agent_id'], $own );
		$tools  = array();
		$policy = new ActionPolicyResolver();
		foreach ( $own + $more as $name => $tool ) {
			$ability     = wp_has_ability( (string) ( $tool['ability'] ?? '' ) ) ? wp_get_ability( $tool['ability'] ) : null;
			$annotations = ( $tool['annotations'] ?? array() ) + (array) ( $ability?->get_meta()['annotations'] ?? array() );
			$tools[]     = array(
				'name'        => $name,
				'label'       => (string) ( $tool['label'] ?? $name ),
				'description' => (string) ( $tool['description'] ?? '' ),
				'parameters'  => ToolSchemaNormalizer::normalize( $tool['parameters'] ?? array() ),
				'ability'     => (string) ( $tool['ability'] ?? '' ),
				'readonly'    => true === ( $annotations['readonly'] ?? null ),
				'deferred'    => isset( $more[ $name ] ),
				'approval'    => $policy->mayStage( $name, $tool, $agent['agent_config'] ?? array() ),
			);
		}

		return array(
			'success' => true,
			'tools'   => $tools,
		);
	}

	/**
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public static function runTool( array $input ): array|\WP_Error {
		$agent = self::resolveAgent( $input );
		if ( is_wp_error( $agent ) ) {
			return $agent;
		}

		$name  = (string) ( $input['tool'] ?? '' );
		$tools = self::toolsOf( $agent );
		if ( ! isset( $tools[ $name ] ) ) {
			$tools += ( new ToolPolicyResolver() )->siteAbilities( (int) $agent['agent_id'], $tools );
		}
		if ( ! isset( $tools[ $name ] ) ) {
			return new \WP_Error(
				'tool_not_available',
				sprintf( 'This agent has no tool "%s" here.', $name ),
				array( 'status' => 403 )
			);
		}

		$agent_id      = (int) $agent['agent_id'];
		$owner_id      = (int) $agent['owner_id'];
		$user_id       = (int) ( $input['person_id'] ?? $owner_id );
		$person_id     = $user_id === $owner_id ? null : $user_id;
		$previous_user = get_current_user_id();
		// An operator running another person's agent is not that person. An explicit,
		// authorized person_id identifies the person the local runtime is answering.
		$approval_principal = $user_id === $previous_user || isset( $input['person_id'] )
			? ( WP_Agent_Ability_Dispatcher::current_model_principal() ?? WP_Agent_Execution_Principal::user_session( $user_id, (string) $agent_id ) )
			: null;

		try {
			if ( null === $person_id ) {
				wp_set_current_user( $owner_id );
			}
			return PermissionHelper::run_as_agent_context(
				$agent_id,
				$owner_id,
				static function () use ( $agent_id, $owner_id, $user_id, $person_id, $name, $input, $tools, $approval_principal ): array {
					// A model chose this call, so it must not count as a decision by a human.
					PermissionHelper::set_system_agent_context( $agent_id, $owner_id );
					$execute = static function () use ( $name, $input, $tools, $agent_id, $user_id, $approval_principal ): array {
						$result = ToolExecutor::executeTool(
							$name,
							(array) ( $input['parameters'] ?? array() ),
							$tools,
							array(
								'agent_id' => $agent_id,
								'user_id'  => $user_id,
							),
							ToolPolicyResolver::MODE_SYSTEM,
							$agent_id
						);
						if ( null === $approval_principal || empty( $result['staged'] ) || SiteAbilityToolPolicy::KIND !== ( $tools[ $name ]['action_kind'] ?? null ) ) {
							return $result;
						}

						$applied = agents_maybe_approve_result( $result, $approval_principal );
						if ( $applied === $result ) {
							return $result;
						}
						return is_wp_error( $applied )
							? WP_Agent_Tool_Result::error( $name, $applied->get_error_message(), array( 'wp_error_code' => $applied->get_error_code() ) )
							: WP_Agent_Tool_Result::success( $name, $applied, array( 'ability' => $tools[ $name ]['ability'] ) );
					};
					return null === $person_id ? $execute() : UserSessionAgentContext::with_principal( PermissionHelper::get_execution_principal(), $execute );
				},
				person_id: $person_id
			);
		} finally {
			if ( null === $person_id ) {
				wp_set_current_user( $previous_user );
			}
		}
	}

	/**
	 * The agent the input names, when the caller may operate it.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error Agent row.
	 */
	private static function resolveAgent( array $input ): array|\WP_Error {
		$has_person = array_key_exists( 'person_id', $input );
		if ( $has_person ) {
			$permission = self::canUse( $input );
			if ( is_wp_error( $permission ) ) {
				return $permission;
			}
		}

		$agent = ( new Agents() )->get_by_slug( (string) ( $input['agent_slug'] ?? '' ) );
		if ( ! $agent ) {
			return new \WP_Error( 'agent_not_found', 'No agent has this slug.', array( 'status' => 404 ) );
		}
		if ( ! PermissionHelper::can_access_agent( (int) $agent['agent_id'], \WP_Agent_Access_Grant::ROLE_OPERATOR ) ) {
			return new \WP_Error( 'operator_access_required', 'Using this agent\'s tools requires operator access to it.', array( 'status' => 403 ) );
		}

		if ( $has_person && ! self::personCanChat( $input['person_id'], $agent['agent_slug'] ) ) {
			return new \WP_Error( 'person_chat_forbidden', 'This person does not have permission to chat with the agent.', array( 'status' => 403 ) );
		}

		return $agent;
	}

	/** Ask Agents API about the person's own permissions, not those of the runtime operator. */
	private static function personCanChat( mixed $person_id, string $agent_slug ): bool {
		if ( ! is_int( $person_id ) || $person_id <= 0 || ! get_userdata( $person_id ) ) {
			return false;
		}

		$previous_user = get_current_user_id();
		try {
			wp_set_current_user( $person_id );
			$principal = WP_Agent_Execution_Principal::user_session( $person_id, WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID, WP_Agent_Execution_Principal::REQUEST_CONTEXT_CLI );
			return UserSessionAgentContext::with_principal( $principal, static fn(): bool => agents_chat_permission( array( 'agent' => $agent_slug ) ) );
		} finally {
			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * What the agent's policy leaves of the site's tools. The runtime isn't one of Data Machine's
	 * modes, so it's offered the tools of each, and those meant only for such a runtime.
	 *
	 * @param array $agent Agent row.
	 * @return array<string,array<string,mixed>> Tool declarations by name.
	 */
	private static function toolsOf( array $agent ): array {
		$tools = ( new ToolPolicyResolver() )->resolve(
			array(
				'modes'    => array( ...array_keys( ToolPolicyResolver::getModes() ), self::MODE_RUNTIME ),
				'agent_id' => (int) $agent['agent_id'],
			)
		);

		// Another client runs these.
		$tools = array_filter( $tools, static fn( array $tool ): bool => 'client' !== ( $tool['executor'] ?? '' ) );

		// Skill selection grants this tool independently of the tool policy.
		return array_replace( $tools, AgentSkillTool::runtimeDeclaration( $agent['agent_slug'] ) );
	}
}
