<?php
/**
 * Get Flows Ability
 *
 * Handles flow querying and listing with filtering, pagination, and output modes.
 *
 * @package DataMachine\Abilities\Flow
 * @since 0.15.3
 */

namespace DataMachine\Abilities\Flow;

use DataMachine\Abilities\PermissionHelper;

defined( 'ABSPATH' ) || exit;

class GetFlowsAbility {

	use FlowHelpers;

	/**
	 * Default per_page for REST callers. CLI defaults to 0 (all).
	 */
	private const DEFAULT_PER_PAGE = 20;

	public function __construct() {
		$this->initDatabases();

		$this->registerAbility();
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/get-flows',
				array(
					'label'               => __( 'Get Flows', 'data-machine' ),
					'description'         => __( 'Get flows with optional filtering by pipeline ID or handler slug. Supports single flow retrieval and flexible output modes.', 'data-machine' ),
					'category'            => 'datamachine-flow',
					'input_schema'        => array(
						'type'       => 'object',
						'default'    => array(),
						'properties' => array(
							'flow_id'      => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => __( 'Get a specific flow by ID (ignores pagination when provided)', 'data-machine' ),
							),
							'user_id'      => array(
								'type'        => 'integer',
								'description' => __( 'Filter flows by WordPress user ID. Defaults to showing all.', 'data-machine' ),
							),
							'agent_id'     => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter flows by agent ID. Takes priority over user_id when provided.', 'data-machine' ),
							),
							'pipeline_id'  => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter flows by pipeline ID', 'data-machine' ),
							),
							'handler_slug' => array(
								'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter flows using this handler slug (any step that uses this handler)', 'data-machine' ),
							),
							'step_type'    => array(
								'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter flows by the type of a step they have, such as message', 'data-machine' ),
							),
							'per_page'     => array(
								'type'        => 'integer',
								'default'     => self::DEFAULT_PER_PAGE,
								'minimum'     => 0,
								'description' => __( 'Number of flows per page. 0 = return all flows (no pagination).', 'data-machine' ),
							),
							'offset'       => array(
								'type'        => 'integer',
								'default'     => 0,
								'minimum'     => 0,
								'description' => __( 'Offset for pagination', 'data-machine' ),
							),
							'output_mode'  => array(
								'type'        => 'string',
								'enum'        => array( 'full', 'list', 'overview', 'summary', 'ids' ),
								'default'     => 'full',
								'description' => __( 'Output mode: full=all data with handler enrichment, list=flow data with status (no handler enrichment), overview=what each reads, does and sends where, with its schedule and last run, summary=key fields only, ids=just flow_ids', 'data-machine' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'flows'           => array( 'type' => 'array' ),
							'total'           => array( 'type' => 'integer' ),
							'per_page'        => array( 'type' => 'integer' ),
							'offset'          => array( 'type' => 'integer' ),
							'filters_applied' => array( 'type' => 'object' ),
							'output_mode'     => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array( 'readonly' => true ),
					),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Execute get flows ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error Result with flows data or a query failure.
	 */
	public function execute( array $input ): array|\WP_Error {
		try {
			$flow_id      = $input['flow_id'] ?? null;
			$pipeline_id  = $input['pipeline_id'] ?? null;
			$user_id      = isset( $input['user_id'] ) ? (int) $input['user_id'] : null;
			$agent_id     = isset( $input['agent_id'] ) ? (int) $input['agent_id'] : null;
			$handler_slug = $input['handler_slug'] ?? null;
			$step_type    = $input['step_type'] ?? null;
			$per_page     = (int) ( $input['per_page'] ?? self::DEFAULT_PER_PAGE );
			$offset       = (int) ( $input['offset'] ?? 0 );
			$output_mode  = $input['output_mode'] ?? 'full';

			// per_page=0 means "return all" — used by CLI. Use PHP_INT_MAX to bypass pagination.
			$effective_per_page = ( 0 === $per_page ) ? PHP_INT_MAX : $per_page;

			if ( ! in_array( $output_mode, array( 'full', 'list', 'overview', 'summary', 'ids' ), true ) ) {
				$output_mode = 'full';
			}

			if ( $flow_id ) {
				$flow = $this->db_flows->get_flow( (int) $flow_id );
				if ( ! $flow ) {
					return array(
						'success'         => true,
						'flows'           => array(),
						'total'           => 0,
						'per_page'        => $per_page,
						'offset'          => $offset,
						'output_mode'     => $output_mode,
						'filters_applied' => array( 'flow_id' => $flow_id ),
					);
				}

				$formatted_flow = $this->formatFlowByMode( $flow, $output_mode );

				return array(
					'success'         => true,
					'flows'           => array( $formatted_flow ),
					'total'           => 1,
					'per_page'        => $per_page,
					'offset'          => $offset,
					'output_mode'     => $output_mode,
					'filters_applied' => array( 'flow_id' => $flow_id ),
				);
			}

			list( $user_id, $agent_id ) = PermissionHelper::scope_owner_filters( $user_id, $agent_id );

			$filters_applied = array(
				'pipeline_id'  => $pipeline_id,
				'user_id'      => $user_id,
				'agent_id'     => $agent_id,
				'handler_slug' => $handler_slug,
				'step_type'    => $step_type,
			);

			$flows = array();
			$total = 0;

			// Use lightweight summary queries for modes that don't need flow_config.
			// Handler and step type filtering still need flow_config.
			$use_summary_query = in_array( $output_mode, array( 'list', 'summary', 'ids' ), true ) && ! $handler_slug && null === $step_type;

			if ( $pipeline_id ) {
				$flows = $use_summary_query
					? $this->db_flows->get_flows_for_pipeline_summary( $pipeline_id, $effective_per_page, $offset )
					: $this->db_flows->get_flows_for_pipeline_paginated( $pipeline_id, $effective_per_page, $offset, $step_type );
				$total = $this->db_flows->count_flows_for_pipeline( $pipeline_id, $step_type );
			} elseif ( $use_summary_query ) {
				$flows = $this->db_flows->get_all_flows_summary( $effective_per_page, $offset, $user_id, $agent_id );
				$total = $this->countAllFlows( $user_id, $agent_id );
			} else {
				$flows = $this->getAllFlowsPaginated( $effective_per_page, $offset, $user_id, $agent_id, $step_type );
				$total = $this->countAllFlows( $user_id, $agent_id, $step_type );
			}

			if ( ! PermissionHelper::has_privileged_resource_access( 'manage_flows' ) ) {
				$flows = array_values( array_filter( $flows, static fn( $flow ) => is_array( $flow ) && PermissionHelper::can_access_owned_row( $flow ) ) );
			}

			if ( $handler_slug ) {
				$flows = $this->filterByHandlerSlug( $flows, $handler_slug );
			}

			$formatted_flows = $this->formatFlowsByMode( $flows, $output_mode );

			return array(
				'success'         => true,
				'flows'           => $formatted_flows,
				'total'           => $total,
				'per_page'        => $per_page,
				'offset'          => $offset,
				'output_mode'     => $output_mode,
				'filters_applied' => $filters_applied,
			);
		} catch ( \Exception $e ) {
			return isset( $input['flow_id'] )
				? new \WP_Error( 'flow_not_found', $e->getMessage(), array( 'status' => 400 ) )
				: new \WP_Error( 'ability_error', $e->getMessage(), array( 'status' => 500 ) );
		}
	}
}
