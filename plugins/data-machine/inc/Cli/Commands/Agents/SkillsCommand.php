<?php
/**
 * WP-CLI commands for agent skills.
 *
 * @package DataMachine\Cli\Commands\Agents
 */

namespace DataMachine\Cli\Commands\Agents;

use DataMachine\Abilities\AgentSkillAbilities;
use DataMachine\Abilities\AgentAbilities;
use DataMachine\Cli\BaseCommand;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/** Manage an agent's own skills and shared skill selection. */
final class SkillsCommand extends BaseCommand {

	/**
	 * List own and shared skill metadata as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <agent>
	 * : Agent slug or ID.
	 *
	 * @subcommand list
	 */
	public function list_skills( array $args ): void {
		$this->run_skill( 'list', array( 'agent' => $args[0] ) );
	}

	/**
	 * Read a skill as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <agent>
	 * : Agent slug or ID.
	 *
	 * <name>
	 * : Skill slug.
	 */
	public function get( array $args ): void {
		$this->run_skill( 'get', array(
			'agent' => $args[0],
			'name'  => $args[1],
		) );
	}

	/**
	 * Save instructions from a local Markdown file without front matter.
	 *
	 * ## OPTIONS
	 *
	 * <agent>
	 * : Agent slug or ID.
	 *
	 * <name>
	 * : Skill slug.
	 *
	 * <file>
	 * : Local instructions file.
	 *
	 * --description=<description>
	 * : Single-line skill description.
	 */
	public function save( array $args, array $assoc_args ): void {
		$body = is_file( $args[2] ) && is_readable( $args[2] ) ? file_get_contents( $args[2], false, null, 0, \DataMachine\Core\Agents\AgentSkills::MAX_BODY + 1 ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Operator-supplied local file.
		if ( false === $body ) {
			WP_CLI::error( 'Cannot read the instructions file.' );
		}
		$this->run_skill( 'save', array(
			'agent'        => $args[0],
			'name'         => $args[1],
			'description'  => $assoc_args['description'],
			'instructions' => $body,
		) );
	}

	/**
	 * Delete an agent-owned skill.
	 *
	 * ## OPTIONS
	 *
	 * <agent>
	 * : Agent slug or ID.
	 *
	 * <name>
	 * : Skill slug.
	 */
	public function delete( array $args ): void {
		$this->run_skill( 'delete', array(
			'agent' => $args[0],
			'name'  => $args[1],
		) );
	}

	/**
	 * Replace the selected shared skill names.
	 *
	 * ## OPTIONS
	 *
	 * <agent>
	 * : Agent slug or ID.
	 *
	 * [<name>...]
	 * : Skill slugs. Omit to clear the selection.
	 */
	public function select( array $args ): void {
		$agent  = array_shift( $args );
		$result = $this->require_success( AgentAbilities::updateAgent( array(
			'agent'        => $agent,
			'skill_policy' => array(
				'mode'    => 'explicit',
				'allowed' => $args,
			),
		) ), 'Could not update the shared skill selection.' );
		WP_CLI::line( (string) wp_json_encode( $result['agent']['agent_config']['datamachine_subagent']['skill_policy'] ) );
	}

	private function run_skill( string $operation, array $input ): void {
		$result = AgentSkillAbilities::execute( $operation, $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::line( (string) wp_json_encode( $result ) );
	}
}
