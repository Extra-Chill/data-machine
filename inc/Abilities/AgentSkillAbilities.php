<?php
/**
 * Agent skill management abilities.
 *
 * @package DataMachine\Abilities
 */

namespace DataMachine\Abilities;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use DataMachine\Core\Agents\AgentSkills;
use DataMachine\Core\Database\Agents\Agents;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class AgentSkillAbilities {

	public const GET = 'datamachine/get-agent-skill';

	public static function register( callable $register ): void {
		$string                         = array( 'type' => 'string' );
		$fields                         = array(
			'name'        => $string + array( 'description' => 'Skill slug.' ),
			'description' => $string + array( 'description' => 'Single-line skill description.' ),
		);
		$summary                        = array(
			'type'       => 'object',
			'properties' => $fields,
		);
		$list                           = array(
			'type'  => 'array',
			'items' => $summary,
		);
		$shared                         = $list;
		$shared['items']['properties'] += array(
			'picked'    => array( 'type' => 'boolean' ),
			'available' => array( 'type' => 'boolean' ),
		);
		$instructions                   = $string + array( 'description' => 'Markdown instructions, without front matter.' );
		$operations                     = array(
			'list'   => array(
				'list-agent-skills',
				'List Agent Skills',
				'List one agent’s own skill names and descriptions and the shared catalog with picked and available status.',
				array(),
				array(
					'own'    => $list,
					'shared' => $shared,
				),
			),
			'get'    => array(
				'get-agent-skill',
				'Get Agent Skill',
				'Read a named own or picked shared skill for one agent. Returns its description, instructions and companion file names.',
				array( 'name' => $fields['name'] ),
				$fields + array(
					'instructions' => $instructions,
					'files'        => array(
						'type'  => 'array',
						'items' => $string,
					),
				),
			),
			'save'   => array( 'save-agent-skill', 'Save Agent Skill', 'Create or replace an agent-owned skill using its name, description and instructions. Returns the saved name.', $fields + array( 'instructions' => $instructions ), array( 'name' => $string ) ),
			'delete' => array( 'delete-agent-skill', 'Delete Agent Skill', 'Delete an agent-owned skill and its companion files by name. Returns the deleted name.', array( 'name' => $fields['name'] ), array( 'name' => $string ) ),
		);
		foreach ( $operations as $operation => list( $slug, $label, $description, $input, $output ) ) {
			$register(
				'datamachine/' . $slug,
				array(
					'label'               => $label,
					'description'         => $description,
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array( 'agent' => $string + array( 'description' => 'Agent slug or ID; defaults to the acting agent when known.' ) ) + $input,
						'required'   => array_keys( $input ),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => $output,
					),
					'permission_callback' => static function ( $input = null ) use ( $operation ) {
						// Discovery evaluates permission without input. Execution rechecks the target.
						return null === $input ? self::can_operation( $operation ) : self::permission( $operation, (array) $input );
					},
					'execute_callback'    => static fn( array $input ) => self::execute( $operation, $input ),
					'meta'                => array(
						'show_in_rest'         => true,
						'mcp'                  => array( 'public' => true ),
						'datamachine_internal' => true,
						'annotations'          => array( 'readonly' => in_array( $operation, array( 'get', 'list' ), true ) ),
					),
				)
			);
		}
	}

	private static function can_operation( string $operation ): bool {
		return in_array( $operation, array( 'save', 'delete' ), true ) ? PermissionHelper::can_manage() : ( PermissionHelper::can_manage() || PermissionHelper::can( 'use_tools' ) );
	}

	private static function permission( string $operation, array $input ): bool|WP_Error {
		$result = self::target( $operation, $input );
		return is_wp_error( $result ) ? $result : true;
	}

	private static function target( string $operation, array $input ): array|WP_Error {
		$denied = new WP_Error( 'agent_skill_access_denied', 'Access to this agent’s skills is denied.', array( 'status' => 403 ) );
		if ( ! self::can_operation( $operation ) ) {
			return $denied;
		}
		$agents = new Agents();
		$model  = class_exists( WP_Agent_Ability_Dispatcher::class ) ? WP_Agent_Ability_Dispatcher::current_model_call() : null;
		$acting = PermissionHelper::get_acting_agent_id();
		if ( null !== $model ) {
			$caller = self::find( $agents, $model['agent'] );
			if ( ! $caller || ( null !== $acting && (int) $caller['agent_id'] !== $acting ) ) {
				return $denied;
			}
			$acting = (int) $caller['agent_id'];
		}
		$requested = (string) ( $input['agent'] ?? $acting ?? '' );
		if ( '' === $requested ) {
			return new WP_Error( 'agent_skill_target_required', 'An agent slug or ID is required.', array( 'status' => 400 ) );
		}
		$agent = self::find( $agents, $requested );
		$role  = in_array( $operation, array( 'save', 'delete' ), true ) ? 'admin' : 'viewer';
		if ( ( null !== $acting && (int) ( $agent['agent_id'] ?? 0 ) !== $acting ) || ( $agent && ! PermissionHelper::can_access_agent( (int) $agent['agent_id'], $role ) ) ) {
			return $denied;
		}
		return $agent ?? new WP_Error( 'agent_skill_target_missing', 'Agent not found.', array( 'status' => 404 ) );
	}

	private static function find( Agents $agents, string $target ): ?array {
		$id = str_starts_with( $target, 'agent:' ) ? substr( $target, 6 ) : $target;
		return ctype_digit( $id ) ? $agents->get_agent( (int) $id ) : ( '' === $target ? null : $agents->get_by_slug( $target ) );
	}

	public static function execute( string $operation, array $input ): array|WP_Error {
		$agent = self::target( $operation, $input );
		if ( is_wp_error( $agent ) ) {
			return $agent;
		}
		$skills = new AgentSkills( $agent );
		$name   = (string) ( $input['name'] ?? '' );
		return match ( $operation ) {
			'list'   => $skills->listing(),
			'get'    => $skills->read( $name ),
			'save'   => $skills->save( $name, (string) ( $input['description'] ?? '' ), (string) ( $input['instructions'] ?? '' ) ),
			'delete' => $skills->delete( $name ),
			default  => new WP_Error( 'agent_skill_operation_invalid', 'Unknown skill operation.', array( 'status' => 400 ) ),
		};
	}
}
