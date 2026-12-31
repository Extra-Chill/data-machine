<?php
/**
 * Message step settings.
 *
 * @package DataMachine\Core\Steps\Message
 */

namespace DataMachine\Core\Steps\Message;

use DataMachine\Core\Steps\Settings\SettingsHandler;

defined( 'ABSPATH' ) || exit;

class MessageSettings extends SettingsHandler {

	public static function get_fields(): array {
		return array(
			'message'    => array(
				'type'        => 'textarea',
				'label'       => 'Message',
				'description' => 'What to send. Results of earlier steps are added below it, unless it places them itself with {{title}}, {{content}} or {{metadata.<path>}}: then each result gets a message of its own.',
				'required'    => true,
				'default'     => '',
			),
			'agent'      => array(
				'type'        => 'text',
				'label'       => 'Agent',
				'description' => 'Slug of the agent to message. Defaults to the agent that owns the flow. The step waits for its reply.',
				'default'     => '',
			),
			'connector'  => array(
				'type'        => 'text',
				'label'       => 'Connector',
				'description' => 'Sends the message outside the site instead, through this connector.',
				'default'     => '',
			),
			'recipient'  => array(
				'type'        => 'text',
				'label'       => 'Recipient',
				'description' => 'Who or where the connector sends the message, in the form it takes.',
				'default'     => '',
			),
			'session_id' => array(
				'type'        => 'text',
				'label'       => 'Chat',
				'description' => 'ID of the chat to send the message in. Leave empty to start a new one on each run.',
				'default'     => '',
			),
			'options'    => array(
				'type'        => 'json',
				'label'       => 'Connector options',
				'description' => 'Other fields the connector takes, such as attachments.',
				'default'     => '{}',
			),
		);
	}

	/** The message is text for a reader outside the page, so what looks like a tag in it, such as a mention, stays. */
	public static function sanitize( array $raw_settings ): array {
		return array( 'message' => wp_check_invalid_utf8( (string) ( $raw_settings['message'] ?? '' ) ) ) + parent::sanitize( $raw_settings );
	}
}
