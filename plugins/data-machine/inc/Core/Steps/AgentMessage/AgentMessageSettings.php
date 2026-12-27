<?php
/**
 * Agent Message step settings.
 *
 * @package DataMachine\Core\Steps\AgentMessage
 */

namespace DataMachine\Core\Steps\AgentMessage;

use DataMachine\Core\Steps\Settings\SettingsHandler;

defined( 'ABSPATH' ) || exit;

class AgentMessageSettings extends SettingsHandler {

	public static function get_fields(): array {
		return array(
			'message'    => array(
				'type'        => 'textarea',
				'label'       => 'Message',
				'description' => 'What to send the agent. Results of earlier steps are added below it.',
				'required'    => true,
				'default'     => '',
			),
			'agent'      => array(
				'type'        => 'text',
				'label'       => 'Agent',
				'description' => 'Slug of the agent to message. Defaults to the agent that owns the flow.',
				'default'     => '',
			),
			'session_id' => array(
				'type'        => 'text',
				'label'       => 'Chat',
				'description' => 'Session ID of the chat to message the agent in. Leave empty to start a new chat on each run.',
				'default'     => '',
			),
		);
	}
}
