<?php
/**
 * Schedule Flow Ability
 *
 * Schedules flow execution for later. Handles manual (clear schedule),
 * one-time execution at specific timestamps, and recurring execution
 * at defined intervals.
 *
 * Backs the datamachine_run_flow_later action hook.
 *
 * @package DataMachine\Abilities\Engine
 * @since 0.30.0
 */

namespace DataMachine\Abilities\Engine;

use DataMachine\Engine\Scheduling\FlowRoutines;

defined( 'ABSPATH' ) || exit;

class ScheduleFlowAbility {

	use EngineHelpers;

	public function __construct() {
		$this->initDatabases();

		$this->registerAbility();
	}

	/**
	 * Register the datamachine/schedule-flow ability.
	 */
	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/schedule-flow',
				array(
					'label'               => __( 'Schedule Flow', 'data-machine' ),
					'description'         => __( 'Schedule flow execution: manual (clear), one-time timestamp, or recurring interval.', 'data-machine' ),
					'category'            => 'datamachine-jobs',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'flow_id', 'interval_or_timestamp' ),
						'properties' => array(
							'flow_id'               => array(
								'type'        => 'integer',
								'description' => __( 'Flow ID to schedule.', 'data-machine' ),
							),
							'interval_or_timestamp' => array(
								'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'integer' ) ),
								'description' => __( "Either 'manual', numeric timestamp, interval key, or cron expression.", 'data-machine' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'        => array( 'type' => 'boolean' ),
							'flow_id'        => array( 'type' => 'integer' ),
							'schedule_type'  => array( 'type' => 'string' ),
							'action_id'      => array( 'anyOf' => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ) ),
							'scheduled_time' => array( 'type' => 'string' ),
							'error'          => array( 'type' => 'string' ),
							'error_code'     => array( 'type' => 'string' ),
							'status'         => array( 'type' => 'integer' ),
							'retryable'      => array( 'type' => 'boolean' ),
							'retry_after_ms' => array( 'type' => 'integer' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array(
						'show_in_rest' => false,
						'annotations'  => array(
							'readonly'    => false,
							'destructive' => false,
							'idempotent'  => true,
						),
					),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Execute the schedule-flow ability.
	 *
	 * @param array $input Input with flow_id and interval_or_timestamp.
	 * @return array Result with scheduling details.
	 */
	public function execute( array $input ): array|\WP_Error {
		$flow_id               = (int) ( $input['flow_id'] ?? 0 );
		$interval_or_timestamp = $input['interval_or_timestamp'] ?? null;
		if ( $flow_id <= 0 ) {
			return new \WP_Error( 'invalid_flow_id', 'flow_id must be a positive integer.', array( 'status' => 400 ) );
		}

		if ( 'manual' === $interval_or_timestamp ) {
			return $this->clearSchedule( $flow_id );
		}

		if ( is_numeric( $interval_or_timestamp ) ) {
			return $this->scheduleOneTime( $flow_id, (int) $interval_or_timestamp );
		}

		// Detect cron expressions and route to cron scheduling.
		if ( is_string( $interval_or_timestamp )
			&& FlowRoutines::looks_like_cron_expression( $interval_or_timestamp )
		) {
			return $this->scheduleCron( $flow_id, $interval_or_timestamp );
		}

		return $this->scheduleRecurring( $flow_id, $interval_or_timestamp );
	}

	/**
	 * Clear an existing schedule (set to manual).
	 *
	 * @param int $flow_id Flow ID.
	 * @return array Result.
	 */
	private function clearSchedule( int $flow_id ): array|\WP_Error {
		$result = FlowRoutines::sync(
			$flow_id,
			array( 'interval' => 'manual' ),
			true
		);
		if ( is_wp_error( $result ) ) {
			return $this->scheduleError( $result );
		}
		do_action(
			'datamachine_log',
			'info',
			'Flow schedule cleared (set to manual)',
			array( 'flow_id' => $flow_id )
		);

		return array(
			'success'       => true,
			'flow_id'       => $flow_id,
			'schedule_type' => 'manual',
		);
	}

	/**
	 * Schedule a one-time execution at a specific timestamp.
	 *
	 * @param int $flow_id   Flow ID.
	 * @param int $timestamp Unix timestamp for execution.
	 * @return array Result.
	 */
	private function scheduleOneTime( int $flow_id, int $timestamp ): array|\WP_Error {
		$scheduling = $this->db_flows->get_flow_scheduling( $flow_id );
		if ( null === $scheduling ) {
			return new \WP_Error( 'flow_not_found', "Flow {$flow_id} not found", array( 'status' => 404 ) );
		}

		// Timestamp requests are extra runs, not edits to a recurring schedule.
		$preserve_schedule = ! in_array( $scheduling['interval'] ?? 'manual', array( '', 'manual', 'one_time' ), true );
		$action_id         = null;
		if ( $preserve_schedule ) {
			$result = FlowRoutines::enqueue_one_time( $flow_id, $timestamp );
			if ( ! is_wp_error( $result ) ) {
				$action_id = $result;
			}
		} else {
			$result = FlowRoutines::sync(
				$flow_id,
				array(
					'interval'  => 'one_time',
					'timestamp' => $timestamp,
				),
				true
			);
			if ( ! is_wp_error( $result ) ) {
				$ids       = as_get_scheduled_actions(
					array(
						'hook'     => FlowRoutines::ONE_TIME_HOOK,
						'args'     => array( 'flow_id' => $flow_id ),
						'group'    => FlowRoutines::ONE_TIME_GROUP,
						'status'   => 'pending',
						'per_page' => 1,
					),
					'ids'
				);
				$action_id = empty( $ids ) ? null : (int) reset( $ids );
			}
		}
		if ( is_wp_error( $result ) ) {
			return $this->scheduleError( $result );
		}

		do_action(
			'datamachine_log',
			'info',
			$preserve_schedule ? 'Flow scheduled for one-time execution; recurring schedule preserved' : 'Flow scheduled for one-time execution',
			array(
				'flow_id'        => $flow_id,
				'timestamp'      => $timestamp,
				'scheduled_time' => wp_date( 'c', $timestamp ),
			)
		);

		return array(
			'success'        => true,
			'flow_id'        => $flow_id,
			'schedule_type'  => 'one_time',
			'action_id'      => $action_id,
			'scheduled_time' => wp_date( 'c', $timestamp ),
		);
	}

	/**
	 * Schedule execution using a cron expression.
	 *
	 * Delegates to FlowRoutines::sync() which registers the flow as an
	 * Agents API routine with a cron-expression trigger.
	 *
	 * @param int    $flow_id         Flow ID.
	 * @param string $cron_expression Cron expression string (e.g. "0 9 * * 1-5").
	 * @return array Result.
	 */
	private function scheduleCron( int $flow_id, string $cron_expression ): array|\WP_Error {
		$result = FlowRoutines::sync(
			$flow_id,
			array(
				'interval'        => 'cron',
				'cron_expression' => $cron_expression,
			)
		);

		if ( is_wp_error( $result ) ) {
			return $this->scheduleError( $result );
		}

		return array(
			'success'         => true,
			'flow_id'         => $flow_id,
			'schedule_type'   => 'cron',
			'cron_expression' => $cron_expression,
			'scheduled_time'  => FlowRoutines::next_run( $flow_id ),
		);
	}

	/**
	 * Schedule recurring execution at a defined interval.
	 *
	 * Delegates to FlowRoutines::sync() which is the single source of truth
	 * for recurring scheduling (stagger included).
	 *
	 * @param int    $flow_id  Flow ID.
	 * @param string $interval Interval key from datamachine_scheduler_intervals filter.
	 * @return array Result.
	 */
	private function scheduleRecurring( int $flow_id, string $interval ): array|\WP_Error {
		$result = FlowRoutines::sync(
			$flow_id,
			array( 'interval' => $interval )
		);

		if ( is_wp_error( $result ) ) {
			return $this->scheduleError( $result );
		}

		return array(
			'success'        => true,
			'flow_id'        => $flow_id,
			'schedule_type'  => 'recurring',
			'scheduled_time' => FlowRoutines::next_run( $flow_id ),
		);
	}

	/**
	 * Preserve scheduler retry/status metadata at the ability boundary.
	 */
	private function scheduleError( \WP_Error $error ): \WP_Error {
		$data = $error->get_error_data();
		return new \WP_Error(
			$error->get_error_code(),
			$error->get_error_message(),
			is_array( $data ) ? $data : array( 'status' => 500 )
		);
	}
}
