<?php
/**
 * Lets an agent offer to do something on a schedule, in the conversation it is asked in.
 *
 * The agent only proposes it. Someone in the conversation who may manage flows approves it, and
 * then it's a flow with one message step, which runs as that person.
 *
 * @package DataMachine\Engine\AI\Tools\Global
 */

namespace DataMachine\Engine\AI\Tools\Global;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use DataMachine\Abilities\AgentToolAbilities;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Engine\AI\Actions\PendingActionHandler;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use DataMachine\Engine\AI\Tools\BaseTool;
use DataMachine\Engine\Scheduling\FlowRoutines;

defined( 'ABSPATH' ) || exit;

class ScheduleMessage extends BaseTool {

	private const TOOL = 'schedule_message';

	public function __construct() {
		$this->registerTool(
			self::TOOL,
			array( self::class, 'definition' ),
			array( AgentToolAbilities::MODE_RUNTIME ),
			array( 'access_level' => 'public' )
		);
		add_filter(
			'wp_agent_pending_action_handlers',
			static fn( array $handlers ): array => $handlers + array(
				self::TOOL => new PendingActionHandler( array( self::class, 'create' ), array( self::class, 'can_resolve' ) ),
			)
		);
	}

	public static function definition(): array {
		$text = static fn( string $description ): array => array(
			'type'        => 'string',
			'description' => $description,
		);
		return array(
			'class'       => self::class,
			'method'      => 'handle_tool_call',
			'label'       => 'Schedule a Message',
			'description' => 'Propose an automation: a message sent to you in this conversation on a schedule, which you answer here each time. Nothing is scheduled until a person approves it.',
			'parameters'  => array(
				'type'       => 'object',
				'required'   => array( 'name', 'message', 'schedule' ),
				'properties' => array(
					'name'     => $text( 'Short name people recognize the automation by.' ),
					'message'  => $text( 'What you are asked each time, complete enough to act on without the rest of this conversation.' ),
					'schedule' => $text( sprintf( 'When it is sent: a five-field cron expression in the site\'s time zone (%s), such as "0 9 * * 1" for every Monday at 9:00.', wp_timezone_string() ) ),
				),
			),
			'runtime'     => array( 'duplicate_policy' => 'repeatable' ),
		);
	}

	/**
	 * Ask for approval, in the conversation the agent is answering.
	 *
	 * @param array $parameters Tool parameters.
	 * @param array $tool_def   Tool definition.
	 * @return array Approval request, or an error.
	 */
	public function handle_tool_call( array $parameters, array $tool_def = array() ): array {
		unset( $tool_def );
		$input = array();
		foreach ( array( 'name', 'message', 'schedule' ) as $field ) {
			$input[ $field ] = is_string( $parameters[ $field ] ?? null ) ? trim( $parameters[ $field ] ) : '';
			if ( '' === $input[ $field ] ) {
				return $this->buildErrorResponse( "The {$field} is missing.", self::TOOL );
			}
		}
		if ( '' === WP_Agent_Ability_Dispatcher::current_session_id() ) {
			return $this->buildErrorResponse( 'This works only while you answer a message in one of this site\'s conversations. Nothing was scheduled.', self::TOOL );
		}
		$first  = FlowRoutines::next_cron_run( $input['schedule'], time() );
		$second = null === $first ? null : FlowRoutines::next_cron_run( $input['schedule'], $first );
		if ( null === $second ) {
			return $this->buildErrorResponse( 'The schedule is not a cron expression that repeats.', self::TOOL );
		}

		$when   = static fn( int $time ): string => (string) wp_date( 'l, F j, Y \a\t g:i a', $time );
		$staged = PendingActionHelper::stage(
			array(
				'kind'        => self::TOOL,
				// People can check dates, unlike a cron expression.
				'summary'     => sprintf( 'Add the automation “%1$s”. It runs %2$s, then %3$s, and so on.', $input['name'], $when( $first ), $when( $second ) ),
				'apply_input' => $input,
				'agent_id'    => (int) PermissionHelper::get_acting_agent_id(),
			)
		);
		return empty( $staged['staged'] )
			? $this->buildErrorResponse( (string) ( $staged['error'] ?? 'The approval could not be requested.' ), self::TOOL )
			: $staged + array(
				'success'   => true,
				'tool_name' => self::TOOL,
			);
	}

	/** It runs as whoever approves it, so they need to manage flows and be in the conversation. */
	public static function can_resolve( WP_Agent_Pending_Action $action ): bool {
		$conversation = wp_get_ability( 'agents/get-conversation-session' );
		return PermissionHelper::can_manage()
			&& $conversation
			&& ! is_wp_error( $conversation->execute( array( 'session_id' => (string) $action->get_session_id() ) ) );
	}

	/**
	 * Add the approved automation.
	 *
	 * @param array $input Approved name, message and schedule.
	 * @return array|\WP_Error
	 */
	public static function create( array $input, WP_Agent_Pending_Action $action ): array|\WP_Error {
		$agent = ( new Agents() )->get_agent( (int) substr( (string) $action->get_agent(), strlen( 'agent:' ) ) );
		if ( ! $agent ) {
			return new \WP_Error( 'agent_not_found', 'The agent that proposed this is gone.', array( 'status' => 404 ) );
		}

		$added = wp_get_ability( 'datamachine/create-pipeline' )->execute(
			array(
				'pipeline_name' => wp_slash( $input['name'] ),
				'agent_id'      => (int) $agent['agent_id'],
				'workflow'      => array(
					'steps' => array(
						array(
							'step_type'          => 'message',
							'flow_step_settings' => array(
								'message'    => $input['message'],
								'agent'      => $agent['agent_slug'],
								'session_id' => (string) $action->get_session_id(),
							),
						),
					),
				),
				'flow_config'   => array(
					'flow_name'         => wp_slash( $input['name'] ),
					'scheduling_config' => array(
						'interval'        => 'cron',
						'cron_expression' => $input['schedule'],
					),
				),
			)
		);
		if ( is_wp_error( $added ) ) {
			return $added;
		}

		$flow_id = (int) ( $added['flow_id'] ?? 0 );
		if ( $flow_id <= 0 || ! ( new Flows() )->update_flow( $flow_id, array( 'user_id' => get_current_user_id() ) ) ) {
			wp_get_ability( 'datamachine/delete-pipeline' )->execute( array( 'pipeline_id' => (int) $added['pipeline_id'] ) );
			return new \WP_Error( 'schedule_message_failed', 'The automation could not be added.', array( 'status' => 500 ) );
		}
		return array(
			'success'  => true,
			'flow_id'  => $flow_id,
			'next_run' => FlowRoutines::next_run( $flow_id ),
		);
	}
}
