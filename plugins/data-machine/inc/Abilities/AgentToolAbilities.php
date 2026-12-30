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

use DataMachine\Core\AbilityResult;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use DataMachine\Engine\AI\ToolSchemaNormalizer;
use DataMachine\Engine\AI\Tools\AgentSkillTool;
use DataMachine\Engine\AI\Tools\Global\PageEditTools;
use DataMachine\Engine\AI\Tools\ToolExecutor;
use DataMachine\Engine\AI\Tools\ToolPolicyResolver;

use function AgentsAPI\AI\Approvals\agents_maybe_approve_result;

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
		$agent_slug = array(
			'type'        => 'string',
			'description' => 'Slug of the agent. A slug no agent has is an error.',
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
				'description'         => 'Run one of the tools datamachine/list-agent-tools lists for an agent, as that agent: with its identity and its owner\'s permissions. The result is the tool\'s own, also when it fails.',
				'category'            => 'datamachine-agent',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'agent_slug', 'tool' ),
					'properties' => array(
						'agent_slug' => $agent_slug,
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

	/** A person or an operator's runtime may. An agent can't reach another's tools this way. */
	public static function canUse(): bool {
		return ! PermissionHelper::in_agent_context() && PermissionHelper::can_manage();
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
		$own   = self::toolsOf( $agent );
		$more  = empty( $input['site_abilities'] ) ? array() : ( new ToolPolicyResolver() )->siteAbilities( (int) $agent['agent_id'], $own );
		$tools = array();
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
		$previous_user = get_current_user_id();

		// The owner supplies capabilities for the proposal, but the requesting person decides it.
		$proposal = PageEditTools::isProposal( $name );
		$run      = static fn(): array => ToolExecutor::executeTool(
			$name,
			(array) ( $input['parameters'] ?? array() ),
			$tools,
			array(
				'agent_id' => $agent_id,
				'user_id'  => $owner_id,
			),
			ToolPolicyResolver::MODE_SYSTEM,
			$agent_id
		);

		// As in a flow's AI step, WordPress's own capability checks see the agent's owner.
		wp_set_current_user( $owner_id );
		try {
			$result = PermissionHelper::run_as_agent_context(
				$agent_id,
				$owner_id,
				static function () use ( $agent_id, $owner_id, $previous_user, $proposal, $run ): array {
					// A model chose this call, so it must not count as a decision by the owner.
					PermissionHelper::set_system_agent_context( $agent_id, $owner_id );
					return $proposal ? PendingActionHelper::propose_for( $agent_id, $previous_user, $run ) : $run();
				}
			);
		} finally {
			wp_set_current_user( $previous_user );
		}

		// Honor the requester's saved preference via the existing pending-action resolver.
		if ( $proposal && 'approval_required' === ( $result['result']['type'] ?? null ) ) {
			$approval = $result['result'];
			$settled  = agents_maybe_approve_result( $approval );
			if ( is_wp_error( $settled ) ) {
				return $settled;
			}
			if ( is_array( $settled ) && $approval !== $settled ) {
				return AbilityResult::tool_envelope( $settled, $name );
			}
		}

		return $result;
	}

	/**
	 * The agent the input names, when the caller may operate it.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error Agent row.
	 */
	private static function resolveAgent( array $input ): array|\WP_Error {
		$agent = ( new Agents() )->get_by_slug( (string) ( $input['agent_slug'] ?? '' ) );
		if ( ! $agent ) {
			return new \WP_Error( 'agent_not_found', 'No agent has this slug.', array( 'status' => 404 ) );
		}
		if ( ! PermissionHelper::can_access_agent( (int) $agent['agent_id'], \WP_Agent_Access_Grant::ROLE_OPERATOR ) ) {
			return new \WP_Error( 'operator_access_required', 'Using this agent\'s tools requires operator access to it.', array( 'status' => 403 ) );
		}

		return $agent;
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

		// Outside runtimes use propose_insert_content, with the ability's permission check.
		unset( $tools['insert_content'] );

		// Another client runs these.
		$tools = array_filter( $tools, static fn( array $tool ): bool => 'client' !== ( $tool['executor'] ?? '' ) );

		// Skill selection grants this tool independently of the tool policy.
		return array_replace( $tools, AgentSkillTool::runtimeDeclaration( $agent['agent_slug'] ) );
	}
}
