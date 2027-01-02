<?php
/**
 * Add an automation in terms of what it does, without knowing how a pipeline is built.
 *
 * @package DataMachine\Abilities\Flow
 */

namespace DataMachine\Abilities\Flow;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Network\Network;
use DataMachine\Engine\Automations\AutomationBuilder;

defined( 'ABSPATH' ) || exit;

final class AutomationAbilities {

	public function __construct() {
		AbilityRegistration::on_abilities_api_init( array( self::class, 'register' ) );
	}

	public static function register(): void {
		$text     = static fn( string $description ): array => array(
			'type'        => 'string',
			'description' => $description,
		);
		$place    = static fn( string $description ): array => array(
			'type'        => 'object',
			'description' => $description,
			'required'    => array( 'type' ),
			'properties'  => array(
				'type'     => $text( 'A type from datamachine/get-automation-options.' ),
				'settings' => array(
					'type'        => 'object',
					'description' => 'Values for its settings, by their keys.',
				),
			),
		);
		$schedule = $text( 'When it runs, in the site\'s time zone: a five-field cron expression or a local date and time such as "2027-01-04 09:00" for a single run.' );
		wp_register_ability(
			'datamachine/create-automation',
			array(
				'label'               => 'Create Automation',
				'description'         => 'Add something Data Machine does again and again on a schedule, or once at a later time. With a destination, AI follows the instruction and the result goes there. Without one, the agent is asked in the given conversation, or in a new conversation each time if none is given. With a source, a run starts with what is new there, and does nothing when nothing is. It runs as the current user.',
				'category'            => 'datamachine-flow',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'name', 'instruction', 'schedule', 'agent_id' ),
					'properties' => array(
						'name'           => $text( 'Name people recognize the automation by.' ),
						'instruction'    => $text( 'What to do each time.' ),
						'schedule'       => $text( 'When it runs, in the site\'s time zone: a cron expression with five fields, or a date and time such as "2027-01-04 09:00" for a single run.' ),
						'agent_id'       => array(
							'type'        => 'integer',
							'description' => 'Agent that does it.',
						),
						'source'         => $place( 'What to read first.' ),
						'destination'    => $place( 'Where the result goes. Posts are saved as drafts unless the post_status setting says otherwise.' ),
						'session_id'     => $text( 'An accessible conversation to answer in, when there is no destination.' ),
						'start_from_now' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'Skip items already available from the source when this automation is added.',
						),
						'paused'         => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => 'Keep the schedule but do not run unattended until resumed.',
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'  => array( 'type' => 'boolean' ),
						'flow_id'  => array( 'type' => 'integer' ),
						'next_run' => array( 'anyOf' => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ) ),
					),
				),
				'execute_callback'    => array( self::class, 'create' ),
				'permission_callback' => array( PermissionHelper::class, 'can_manage' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
		wp_register_ability(
			'datamachine/update-automation',
			array(
				'label'               => 'Update Automation',
				'description'         => 'Change an existing automation without replacing it or losing its history. Only the fields you provide change.',
				'category'            => 'datamachine-flow',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'flow_id' ),
					'properties' => array(
						'flow_id'     => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'name'        => $text( 'The new name.' ),
						'instruction' => $text( 'What to do each time.' ),
						'schedule'    => $schedule,
						'source'      => array(
							'anyOf' => array(
								$place( 'The new source or settings to change for its current type.' ),
								array(
									'type'        => 'null',
									'description' => 'Remove the source.',
								),
							),
						),
					),
				),
				'execute_callback'    => array( AutomationBuilder::class, 'update' ),
				'permission_callback' => array( PermissionHelper::class, 'can_manage_workflow_input' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
		wp_register_ability(
			'datamachine/add-another-automation',
			array(
				'label'               => 'Add Another Automation',
				'description'         => 'Add an automation like one there is. It shares the steps of that one\'s pipeline, and copies its instruction, settings and schedule, except for what is given here. It runs as the current user.',
				'category'            => 'datamachine-flow',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'flow_id', 'name' ),
					'properties' => array(
						'flow_id'         => array(
							'type'        => 'integer',
							'description' => 'Automation to copy.',
						),
						'name'            => $text( 'Name of the new one.' ),
						'instruction'     => $text( 'What to do each time.' ),
						'schedule'        => $text( 'When it runs, in the site\'s time zone: a cron expression with five fields, or a date and time such as "2027-01-04 09:00" for a single run.' ),
						'source_settings' => array(
							'type'        => 'object',
							'description' => 'Settings of what it reads to change, by their keys.',
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'  => array( 'type' => 'boolean' ),
						'flow_id'  => array( 'type' => 'integer' ),
						'next_run' => array( 'anyOf' => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ) ),
					),
				),
				'execute_callback'    => array( AutomationBuilder::class, 'addAnother' ),
				'permission_callback' => array( PermissionHelper::class, 'can_manage' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
		wp_register_ability(
			'datamachine/get-automation-options',
			array(
				'label'               => 'Get Automation Options',
				'description'         => 'List what an automation on this site can read from and send its results to, and the agents that can do it. With a type, list the settings of that source or destination instead.',
				'category'            => 'datamachine-flow',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'type'   => $text( 'A source or destination type.' ),
						'search' => $text( 'With a type: only include choices of its settings whose name contains this, where a setting has many.' ),
					),
					'default'    => array(),
				),
				'execute_callback'    => array( self::class, 'options' ),
				'permission_callback' => array( PermissionHelper::class, 'can_manage' ),
				'meta'                => array(
					'show_in_rest' => true,
				),
			)
		);
	}

	public static function create( array $input ): array|\WP_Error {
		$agent_id = (int) $input['agent_id'];
		// It gets what the agent's owner may do.
		if ( ! PermissionHelper::can_access_agent( $agent_id, PermissionHelper::role_to_work_as_agent() ) ) {
			return new \WP_Error( 'forbidden', 'You may not have this agent do something.', array( 'status' => 403 ) );
		}
		// The site is the one this runs on.
		unset( $input['site'] );
		$checked = AutomationBuilder::propose( $input );
		if ( is_wp_error( $checked ) ) {
			$checked->add_data( array( 'status' => 400 ) );
			return $checked;
		}
		return AutomationBuilder::add( $checked['input'], $agent_id, $input['session_id'] ?? '' );
	}

	public static function options( array $input = array() ): array|\WP_Error {
		$options = AutomationBuilder::options( array_intersect_key( $input, array_flip( array( 'type', 'search' ) ) ) );
		if ( is_wp_error( $options ) || ! empty( $input['type'] ) ) {
			return $options;
		}
		unset( $options['other_sites'] );
		// Sites that work together share their agents, also those made on one of them.
		$listed = wp_get_ability( 'datamachine/list-agents' )->execute( Network::sites_work_together() ? array( 'site_id' => 0 ) : array() );
		return $options + array(
			'agents' => is_wp_error( $listed ) ? array() : array_map(
				static fn( array $agent ): array => array(
					'id'   => (int) $agent['agent_id'],
					'name' => (string) $agent['agent_name'],
				),
				$listed['agents']
			),
		);
	}
}
