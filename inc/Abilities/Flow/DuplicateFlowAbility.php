<?php
/**
 * Duplicate Flow Ability
 *
 * Handles flow duplication including cross-pipeline copying with config mapping.
 *
 * @package DataMachine\Abilities\Flow
 * @since 0.15.3
 */

namespace DataMachine\Abilities\Flow;

use DataMachine\Core\Flows\WebhookCredentials;
use DataMachine\Engine\Scheduling\FlowRoutines;

defined( 'ABSPATH' ) || exit;

class DuplicateFlowAbility {

	use FlowHelpers;

	public function __construct() {
		$this->initDatabases();

		$this->registerAbility();
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/duplicate-flow',
				array(
					'label'               => __( 'Duplicate Flow', 'data-machine' ),
					'description'         => __( 'Duplicate a flow, optionally to a different pipeline.', 'data-machine' ),
					'category'            => 'datamachine-flow',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'source_flow_id' ),
						'properties' => array(
							'source_flow_id'        => array(
								'type'        => 'integer',
								'description' => __( 'Source flow ID to duplicate', 'data-machine' ),
							),
							'target_pipeline_id'    => array(
								'type'        => 'integer',
								'description' => __( 'Target pipeline ID (defaults to source pipeline)', 'data-machine' ),
							),
							'flow_name'             => array(
								'type'        => 'string',
								'description' => __( 'Name for new flow (defaults to "Copy of {source}")', 'data-machine' ),
							),
							'scheduling_config'     => array(
								'type'        => 'object',
								'description' => __( 'Scheduling config (defaults to when the source runs)', 'data-machine' ),
							),
							'step_config_overrides' => array(
								'type'        => 'object',
								'description' => __( 'Step overrides keyed by step_type or execution_order', 'data-machine' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'            => array( 'type' => 'boolean' ),
							'flow_id'            => array( 'type' => 'integer' ),
							'flow_name'          => array( 'type' => 'string' ),
							'source_flow_id'     => array( 'type' => 'integer' ),
							'source_pipeline_id' => array( 'type' => 'integer' ),
							'target_pipeline_id' => array( 'type' => 'integer' ),
							'flow_step_ids'      => array( 'type' => 'array' ),
							'scheduling'         => array( 'type' => 'string' ),
							'error'              => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Execute duplicate flow ability.
	 *
	 * @param array $input Input parameters with source_flow_id, optional target_pipeline_id, flow_name, etc.
	 * @return array Result with duplicated flow data.
	 */
	public function execute( array $input ): array|\WP_Error {
		$source_flow_id = $input['source_flow_id'] ?? null;

		if ( ! is_numeric( $source_flow_id ) || (int) $source_flow_id <= 0 ) {
			return new \WP_Error( 'invalid_source_flow_id', 'source_flow_id is required and must be a positive integer', array( 'status' => 400 ) );
		}

		$source_flow_id = (int) $source_flow_id;
		$source_flow    = $this->db_flows->get_flow( $source_flow_id );

		if ( ! $source_flow ) {
			do_action( 'datamachine_log', 'error', 'Source flow not found for copy', array( 'source_flow_id' => $source_flow_id ) );
			return new \WP_Error( 'flow_not_found', 'Source flow not found', array( 'status' => 404 ) );
		}

		$source_pipeline_id = (int) $source_flow['pipeline_id'];
		$target_pipeline_id = isset( $input['target_pipeline_id'] ) ? (int) $input['target_pipeline_id'] : $source_pipeline_id;
		$is_cross_pipeline  = ( $target_pipeline_id !== $source_pipeline_id );

		$source_pipeline = $this->db_pipelines->get_pipeline( $source_pipeline_id );
		if ( ! $source_pipeline ) {
			return new \WP_Error( 'pipeline_not_found', 'Source pipeline not found', array( 'status' => 404 ) );
		}

		$target_pipeline = $this->db_pipelines->get_pipeline( $target_pipeline_id );
		if ( ! $target_pipeline ) {
			return new \WP_Error( 'pipeline_not_found', 'Target pipeline not found', array( 'status' => 404 ) );
		}

		if ( $is_cross_pipeline ) {
			$source_pipeline_config = $source_pipeline['pipeline_config'] ?? array();
			$target_pipeline_config = $target_pipeline['pipeline_config'] ?? array();

			$compatibility = $this->validatePipelineCompatibility( $source_pipeline_config, $target_pipeline_config );
			if ( ! $compatibility['compatible'] ) {
				do_action(
					'datamachine_log',
					'error',
					'Pipeline compatibility validation failed',
					array(
						'source_pipeline_id' => $source_pipeline_id,
						'target_pipeline_id' => $target_pipeline_id,
						'error'              => (string) ( $compatibility['error'] ?? 'Incompatible pipelines.' ),
					)
				);
				return new \WP_Error( 'incompatible_pipelines', (string) ( $compatibility['error'] ?? 'Incompatible pipelines.' ), array( 'status' => 400 ) );
			}
		}

		$new_flow_name = isset( $input['flow_name'] ) && ! empty( $input['flow_name'] )
			? sanitize_text_field( $input['flow_name'] )
			: sprintf( 'Copy of %s', $source_flow['flow_name'] );

		$requested_scheduling_config = $input['scheduling_config'] ?? ( $source_flow['scheduling_config'] ?? array() );
		$scheduling_config           = $this->getIntervalOnlySchedulingConfig(
			is_array( $requested_scheduling_config ) ? $requested_scheduling_config : array()
		);

		$flow_data = array(
			'pipeline_id'       => $target_pipeline_id,
			'flow_name'         => $new_flow_name,
			'flow_config'       => array(),
			'scheduling_config' => $scheduling_config,
		);

		// Propagate agent_id from source flow (or override from input).
		$agent_id = $input['agent_id'] ?? ( $source_flow['agent_id'] ?? null );
		if ( ! empty( $agent_id ) ) {
			$flow_data['agent_id'] = (int) $agent_id;
		}

		$new_flow_id = $this->db_flows->create_flow( $flow_data );
		if ( ! $new_flow_id ) {
			do_action(
				'datamachine_log',
				'error',
				'Failed to create flow during copy',
				array(
					'source_flow_id'     => $source_flow_id,
					'target_pipeline_id' => $target_pipeline_id,
				)
			);
			return new \WP_Error( 'flow_duplication_failed', 'Failed to create new flow', array( 'status' => 500 ) );
		}

		$new_flow_config = $this->buildCopiedFlowConfig(
			$source_flow['flow_config'] ?? array(),
			$source_pipeline['pipeline_config'] ?? array(),
			$target_pipeline['pipeline_config'] ?? array(),
			$new_flow_id,
			$target_pipeline_id,
			$input['step_config_overrides'] ?? array()
		);

		$this->db_flows->update_flow(
			$new_flow_id,
			array( 'flow_config' => $new_flow_config )
		);

		if ( isset( $scheduling_config['interval'] ) && 'manual' !== $scheduling_config['interval'] ) {
			$scheduling_result = FlowRoutines::sync( $new_flow_id, $scheduling_config );
			if ( is_wp_error( $scheduling_result ) ) {
				do_action(
					'datamachine_log',
					'error',
					'Failed to schedule copied flow',
					array(
						'flow_id' => $new_flow_id,
						'error'   => $scheduling_result->get_error_message(),
					)
				);
			}
		}

		$new_flow = $this->db_flows->get_flow( $new_flow_id );

		do_action(
			'datamachine_log',
			'info',
			'Flow copied successfully',
			array(
				'source_flow_id'     => $source_flow_id,
				'new_flow_id'        => $new_flow_id,
				'source_pipeline_id' => $source_pipeline_id,
				'target_pipeline_id' => $target_pipeline_id,
				'cross_pipeline'     => $is_cross_pipeline,
			)
		);

		return array(
			'success'            => true,
			'flow_id'            => $new_flow_id,
			'flow_name'          => $new_flow_name,
			'source_flow_id'     => $source_flow_id,
			'source_pipeline_id' => $source_pipeline_id,
			'target_pipeline_id' => $target_pipeline_id,
			'flow_data'          => $new_flow ? WebhookCredentials::for_flow_read( $new_flow ) : null,
			'flow_step_ids'      => array_keys( $new_flow_config ),
			'scheduling'         => $scheduling_config['interval'] ?? 'manual',
		);
	}
}
