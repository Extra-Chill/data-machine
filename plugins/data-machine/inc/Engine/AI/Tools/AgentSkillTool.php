<?php
/**
 * Run-scoped, read-only skill discovery for Agents API chat.
 *
 * @package DataMachine\Engine\AI\Tools
 */

namespace DataMachine\Engine\AI\Tools;

use AgentsAPI\AI\Tools\WP_Agent_Tool_Executor;
use AgentsAPI\AI\Tools\WP_Agent_Tool_Executor_Registry;
use AgentsAPI\AI\Tools\WP_Agent_Tool_Result;
use DataMachine\Abilities\AgentSkillAbilities;
use DataMachine\Core\Agents\AgentSkills;
use DataMachine\Core\Database\Agents\Agents;

defined( 'ABSPATH' ) || exit;

final class AgentSkillTool implements WP_Agent_Tool_Executor {

	private const TOOL = AgentSkillAbilities::GET;
	private const TARGET = 'datamachine-agent-skill';

	public function __construct( private int $agent_id ) {}

	public static function register(): void {
		add_filter( 'agents_api_runtime_agent_config', array( self::class, 'config' ), 20, 2 );
		add_filter( 'agents_api_runtime_tool_declarations', array( self::class, 'declarations' ), 20, 2 );
		add_filter( 'agents_api_tool_executors', array( self::class, 'executors' ), 20, 2 );
	}

	/** Reserve the host ability name so it is declared only when skills are available. */
	public static function config( array $config, \WP_Agent $agent ): array {
		$listing = self::catalog( $agent->get_slug() );
		$names = is_array( $config['enabled_tools'] ?? null ) ? $config['enabled_tools'] : array();
		if ( ! $names ) {
			foreach ( array( 'tools', 'abilities', 'tool_names' ) as $key ) {
				if ( is_array( $config[ $key ] ?? null ) ) {
					$names = array_merge( $names, $config[ $key ] );
				}
			}
		}
		if ( ! $listing && ! in_array( self::TOOL, $names, true ) ) {
			return $config;
		}
		$names = array_values( array_diff( $names, array( self::TOOL ) ) );
		if ( $listing ) {
			$names[] = self::TOOL;
		} else {
			// The chat handler falls back to aliases when enabled_tools is empty.
			foreach ( array( 'tools', 'abilities', 'tool_names' ) as $key ) {
				if ( is_array( $config[ $key ] ?? null ) ) {
					$config[ $key ] = array_values( array_diff( $config[ $key ], array( self::TOOL ) ) );
				}
			}
		}
		$config['enabled_tools'] = $names;
		return $config;
	}

	public static function declarations( array $tools, ?\WP_Agent $agent ): array {
		$definition = self::definition( $agent?->get_slug() ?? '' );
		if ( $definition ) {
			$tools[ self::TOOL ] = array(
				'name'     => self::TOOL,
				'executor' => 'host',
			) + $definition + array(
				'runtime' => array( WP_Agent_Tool_Executor_Registry::RUNTIME_EXECUTOR_TARGET => self::TARGET ),
			);
		}
		return $tools;
	}

	/** Declare the skill reader for a runtime that uses Data Machine's tool abilities. */
	public static function runtimeDeclaration( string $slug ): array {
		$definition = self::definition( $slug );
		return $definition ? array(
			'get_agent_skill' => $definition + array(
				'label'             => 'Get Agent Skill',
				'ability'           => self::TOOL,
				'execution_ability' => self::TOOL,
				'annotations'       => array( 'readonly' => true ),
			),
		) : array();
	}

	private static function definition( string $slug ): array {
		$catalog = self::catalog( $slug );
		if ( ! $catalog ) {
			return array();
		}
		$lines = array();
		foreach ( $catalog as $skill ) {
			$lines[] = $skill['name'] . ': ' . $skill['description'];
		}
		return array(
			'description' => "Read the instructions for one skill by name. Available skills:\n" . implode( "\n", $lines ),
			'parameters'  => array(
				'type'                 => 'object',
				'properties'           => array( 'name' => array( 'type' => 'string' ) ),
				'required'             => array( 'name' ),
				'additionalProperties' => false,
			),
		);
	}

	public static function executors( array $executors, array $context ): array {
		$agent = self::agent( (string) ( $context['agent_slug'] ?? '' ) );
		if ( $agent ) {
			$executors[ self::TARGET ] = new self( (int) $agent['agent_id'] );
		}
		return $executors;
	}

	public function executeWP_Agent_Tool_Call( array $tool_call, array $tool_definition, array $context = array() ): array {
		$agent = ( new Agents() )->get_agent( $this->agent_id );
		if ( ! $agent || self::TOOL !== ( $tool_call['tool_name'] ?? null ) ) {
			return WP_Agent_Tool_Result::error( self::TOOL, 'Skill is not available to this agent.' );
		}
		$result = ( new AgentSkills( $agent ) )->read( (string) ( $tool_call['parameters']['name'] ?? '' ) );
		return is_wp_error( $result ) ? WP_Agent_Tool_Result::error( self::TOOL, $result->get_error_message() ) : WP_Agent_Tool_Result::success( self::TOOL, $result );
	}

	private static function agent( string $slug ): ?array {
		return '' === $slug ? null : ( new Agents() )->get_by_slug( $slug );
	}

	private static function catalog( string $slug ): array {
		$agent = self::agent( $slug );
		$listing = $agent ? ( new AgentSkills( $agent ) )->listing() : null;
		if ( ! is_array( $listing ) ) {
			return array();
		}
		$skills = array_column( $listing['own'], null, 'name' );
		foreach ( $listing['shared'] as $skill ) {
			if ( $skill['picked'] && $skill['available'] ) {
				$skills[ $skill['name'] ] ??= $skill;
			}
		}
		return $skills;
	}
}
