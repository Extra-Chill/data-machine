<?php
/**
 * WP-CLI `datamachine agents active` subcommands.
 *
 * @package DataMachine\Cli\Commands\Agents
 */

namespace DataMachine\Cli\Commands\Agents;

defined( 'ABSPATH' ) || exit;

use WP_CLI;
use DataMachine\Abilities\AgentAbilities;
use DataMachine\Cli\BaseCommand;

/**
 * Get or set the active agent for CLI/default user context.
 */
class ActiveCommand extends BaseCommand {

	/**
	 * Show the active agent for CLI/default user context.
	 *
	 * ## OPTIONS
	 *
	 * [--user_id=<id>]
	 * : User ID whose active agent should be read.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine agents active get
	 *     wp datamachine agents active get --user_id=1 --format=json
	 */
	public function get( array $args, array $assoc_args ): void {
		$result = AgentAbilities::getActiveAgent( $this->user_input( $assoc_args ) );
		$result = $this->require_success( $result, 'Failed to get active agent.' );

		$item = array(
			'agent_slug'   => $result['agent_slug'] ?? '',
			'source'       => $result['source'] ?? '',
			'needs_choice' => ! empty( $result['needs_choice'] ) ? 'Yes' : 'No',
		);

		if ( ! empty( $result['agent'] ) && is_array( $result['agent'] ) ) {
			$item['agent_id']   = (int) ( $result['agent']['agent_id'] ?? 0 );
			$item['agent_name'] = (string) ( $result['agent']['agent_name'] ?? '' );
		}

		$this->format_items( array( $item ), array_keys( $item ), $assoc_args );
	}

	/**
	 * Set the active agent for CLI/default user context.
	 *
	 * ## OPTIONS
	 *
	 * [<agent>]
	 * : Agent slug or ID.
	 *
	 * [--user_id=<id>]
	 * : User ID whose active agent should be changed.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine agents active set example-agent
	 *     wp datamachine agents active set wordpress-com-wiki --user_id=1
	 */
	public function set( array $args, array $assoc_args ): void {
		$agent = isset( $args[0] ) ? (string) $args[0] : '';
		if ( '' === $agent ) {
			WP_CLI::error( 'Agent is required. Usage: wp datamachine agents active set <agent>' );
			return;
		}

		$input          = $this->user_input( $assoc_args );
		$input['agent'] = $agent;
		$result         = $this->require_success( AgentAbilities::setActiveAgent( $input ), 'Failed to set active agent.' );

		WP_CLI::success( sprintf( 'Active agent set to %s for user %d.', (string) $result['agent_slug'], (int) $result['user_id'] ) );
	}

	/**
	 * Build the ability input from the optional --user_id flag.
	 *
	 * @param array $assoc_args CLI arguments.
	 * @return array
	 */
	private function user_input( array $assoc_args ): array {
		$user_id = \WP_CLI\Utils\get_flag_value( $assoc_args, 'user_id', null );
		return null === $user_id ? array() : array( 'user_id' => (int) $user_id );
	}
}
