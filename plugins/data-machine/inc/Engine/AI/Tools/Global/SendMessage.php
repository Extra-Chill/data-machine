<?php
/**
 * Lets an agent that a runtime outside WordPress runs send work to other channels and threads,
 * and find where it can.
 *
 * Agents API binds both abilities to the claimed chat turn the agent is answering, and refuses them
 * without one. So they are tools only for those runtimes (`datamachine/run-agent-tool`), not for flows.
 * An agent whose chat turns run in PHP enables the abilities by name in `enabled_tools`.
 *
 * @package DataMachine\Engine\AI\Tools\Global
 */

namespace DataMachine\Engine\AI\Tools\Global;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use DataMachine\Abilities\AgentToolAbilities;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Engine\AI\Tools\BaseTool;

defined( 'ABSPATH' ) || exit;

class SendMessage extends BaseTool {

	/** What a model needs to know beyond the ability's description. */
	private const NOTES = array(
		'agents/send-message' => ' Only the agents in `mentions` and those that answer every message there reply. Their replies come back to you in this conversation, once, after your turn has ended and all of them are done.',
	);

	private const ABILITIES = array(
		'send_message'      => 'agents/send-message',
		'list_send_targets' => 'agents/list-send-targets',
	);

	public function __construct() {
		foreach ( self::ABILITIES as $tool => $ability ) {
			$this->registerTool(
				$tool,
				static fn(): array => self::definition( $ability ),
				array( AgentToolAbilities::MODE_RUNTIME ),
				array(
					'ability'      => $ability,
					'access_level' => 'public',
				)
			);
		}
	}

	/** The ability's own description and parameters, but for the run, which the runtime binds. */
	private static function definition( string $name ): array {
		$ability = wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		if ( ! $ability ) {
			return array();
		}
		$parameters = $ability->get_input_schema();
		unset( $parameters['properties']['run_id'] );
		if ( isset( $parameters['required'] ) ) {
			$parameters['required'] = array_values( array_diff( $parameters['required'], array( 'run_id' ) ) );
		}

		return array(
			'class'       => self::class,
			'method'      => 'handle_tool_call',
			'label'       => $ability->get_label(),
			'description' => $ability->get_description() . ( self::NOTES[ $name ] ?? '' ),
			'parameters'  => $parameters,
			'runtime'     => array( 'duplicate_policy' => 'repeatable' ),
		);
	}

	/**
	 * @param array $parameters Tool parameters.
	 * @param array $tool_def   Tool definition.
	 * @return array Tool result.
	 */
	public function handle_tool_call( array $parameters, array $tool_def = array() ): array {
		$ability = $tool_def['ability'];
		$tool    = (string) array_search( $ability, self::ABILITIES, true );
		$agent   = ( new Agents() )->get_agent( (int) PermissionHelper::get_acting_agent_id() );
		$input   = array_intersect_key( $parameters, (array) ( $tool_def['parameters']['properties'] ?? array() ) );
		$result  = WP_Agent_Ability_Dispatcher::dispatch_for_model( $ability, $input, WP_Agent_Ability_Dispatcher::CALLER_TOOL_EXECUTOR, (string) ( $agent['agent_slug'] ?? '' ) );

		return is_wp_error( $result )
			? $this->buildErrorResponse(
				'ability_invalid_permissions' === $result->get_error_code() ? 'This works only while you answer a message in one of this site\'s conversations. Nothing was sent.' : $result->get_error_message(),
				$tool
			)
			: array(
				'success'   => true,
				'tool_name' => $tool,
				'data'      => $result,
			);
	}
}
