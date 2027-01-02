<?php
/**
 * Get Jobs Ability
 *
 * Handles job querying and listing with filtering, pagination, and sorting.
 *
 * @package DataMachine\Abilities\Job
 * @since 0.17.0
 */

namespace DataMachine\Abilities\Job;

defined( 'ABSPATH' ) || exit;

class GetJobsAbility {

	use JobHelpers;

	private const DEFAULT_PER_PAGE = 50;

	public function __construct() {
		$this->initDatabases();

		$this->registerAbility();
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/get-jobs',
				array(
					'label'               => __( 'Get Jobs', 'data-machine' ),
					'description'         => __( 'List jobs with optional filtering by flow_id, pipeline_id, or status. Supports pagination, sorting, and single job lookup via job_id.', 'data-machine' ),
					'category'            => 'datamachine-jobs',
					'input_schema'        => array(
						'type'       => 'object',
						'default'    => array(),
						'properties' => array(
							'job_id'              => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => __( 'Get a specific job by ID (ignores pagination/filters when provided)', 'data-machine' ),
							),
							'user_id'             => array(
								'type'        => 'integer',
								'description' => __( 'Filter jobs by WordPress user ID.', 'data-machine' ),
							),
							'agent_id'            => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter jobs by agent ID. Takes priority over user_id when provided.', 'data-machine' ),
							),
							'flow_id'             => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'string' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter jobs by flow ID (integer or "direct")', 'data-machine' ),
							),
							'pipeline_id'         => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'string' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter jobs by pipeline ID (integer or "direct")', 'data-machine' ),
							),
							'status'              => array(
								'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter jobs by status (pending, processing, completed, failed, completed_no_items, agent_skipped)', 'data-machine' ),
							),
							'source'              => array(
								'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter jobs by source (pipeline, system, api, direct)', 'data-machine' ),
							),
							'handler'             => array(
								'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter jobs by generic handler slug recorded in job outcome metadata.', 'data-machine' ),
							),
							'per_page'            => array(
								'type'        => 'integer',
								'default'     => self::DEFAULT_PER_PAGE,
								'minimum'     => 1,
								'maximum'     => 100,
								'description' => __( 'Number of jobs per page', 'data-machine' ),
							),
							'offset'              => array(
								'type'        => 'integer',
								'default'     => 0,
								'minimum'     => 0,
								'description' => __( 'Offset for pagination', 'data-machine' ),
							),
							'orderby'             => array(
								'type'        => 'string',
								'default'     => 'j.job_id',
								'description' => __( 'Column to order by', 'data-machine' ),
							),
							'order'               => array(
								'type'        => 'string',
								'enum'        => array( 'ASC', 'DESC' ),
								'default'     => 'DESC',
								'description' => __( 'Sort order', 'data-machine' ),
							),
							'since'               => array(
								'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter jobs created at or after this datetime (Y-m-d H:i:s)', 'data-machine' ),
							),
							'count_only'          => array(
								'type'        => 'boolean',
								'description' => __( 'Return the total without loading the job list.', 'data-machine' ),
							),
							'fields'              => array(
								'type'        => 'array',
								'items'       => array( 'type' => 'string' ),
								'description' => __( 'Optional database field projection for low-memory list output.', 'data-machine' ),
							),
							'metadata'            => array(
								'type'        => 'object',
								'description' => __( 'Exact metadata filters keyed by engine_data dot-path, for generic execution lookups.', 'data-machine' ),
							),
							'metadata_scan_limit' => array(
								'type'        => 'integer',
								'default'     => 1000,
								'minimum'     => 1,
								'maximum'     => 5000,
								'description' => __( 'Maximum candidate jobs to scan when applying exact metadata filters.', 'data-machine' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'         => array( 'type' => 'boolean' ),
							'jobs'            => array( 'type' => 'array' ),
							'total'           => array( 'type' => 'integer' ),
							'per_page'        => array( 'type' => 'integer' ),
							'offset'          => array( 'type' => 'integer' ),
							'filters_applied' => array( 'type' => 'object' ),
							'error'           => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
						'annotations'          => array( 'readonly' => true ),
					),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Execute get-jobs ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error Result with jobs list or a query failure.
	 */
	public function execute( array $input ): array|\WP_Error {
		$job_id          = $input['job_id'] ?? null;
		$flow_id         = $input['flow_id'] ?? null;
		$pipeline_id     = $input['pipeline_id'] ?? null;
		$user_id         = $input['user_id'] ?? null;
		$agent_id        = $input['agent_id'] ?? null;
		$status          = $input['status'] ?? null;
		$source          = $input['source'] ?? null;
		$handler         = $input['handler'] ?? null;
		$since           = $input['since'] ?? null;
		$per_page        = (int) ( $input['per_page'] ?? self::DEFAULT_PER_PAGE );
		$offset          = (int) ( $input['offset'] ?? 0 );
		$orderby         = $input['orderby'] ?? 'j.job_id';
		$order           = $input['order'] ?? 'DESC';
		$fields          = $input['fields'] ?? null;
		$metadata        = \DataMachine\Core\ExecutionQuery::normalize_metadata_filters( $input['metadata'] ?? array() );
		$ownership_scope = $this->jobCollectionScope(
			null !== $user_id ? (int) $user_id : null,
			null !== $agent_id ? (int) $agent_id : null
		);
		if ( is_wp_error( $ownership_scope ) ) {
			return $ownership_scope;
		}

		// Direct job lookup by ID - bypasses pagination and filters.
		if ( null !== $job_id ) {
			if ( ! is_numeric( $job_id ) || (int) $job_id <= 0 ) {
				return new \WP_Error( 'invalid_job_id', 'job_id must be a positive integer', array( 'status' => 400 ) );
			}

			$job         = $this->db_jobs->get_job( (int) $job_id );
			$query_error = $this->jobQueryFailed();
			if ( $query_error ) {
				return $query_error;
			}

			if ( ! $job ) {
				return array(
					'success'         => true,
					'jobs'            => array(),
					'total'           => 0,
					'per_page'        => $per_page,
					'offset'          => $offset,
					'filters_applied' => array( 'job_id' => (int) $job_id ),
				);
			}

			if ( ! $this->canAccessJob( $job ) ) {
				return $this->jobQueryAccessDenied();
			}

			$jobs_enriched = $this->enrichJobNames( array( $job ) );
			$job           = $this->addDisplayFields( $jobs_enriched[0] );

			return array(
				'success'         => true,
				'jobs'            => array( $job ),
				'total'           => 1,
				'per_page'        => $per_page,
				'offset'          => $offset,
				'filters_applied' => array( 'job_id' => (int) $job_id ),
			);
		}

		$args = array(
			'orderby'  => $orderby,
			'order'    => $order,
			'per_page' => $per_page,
			'offset'   => $offset,
		);

		if ( is_array( $fields ) && ! empty( $fields ) ) {
			$args['fields'] = $fields;
		}

		$filters_applied = array();

		if ( null !== $flow_id ) {
			$args['flow_id']            = $flow_id;
			$filters_applied['flow_id'] = $flow_id;
		}

		if ( null !== $pipeline_id ) {
			$args['pipeline_id']            = $pipeline_id;
			$filters_applied['pipeline_id'] = $pipeline_id;
		}

		if ( null !== $status && '' !== $status ) {
			$args['status']            = sanitize_text_field( $status );
			$filters_applied['status'] = $args['status'];
		}

		if ( null !== $source && '' !== $source ) {
			$args['source']            = sanitize_text_field( $source );
			$filters_applied['source'] = $args['source'];
		}

		if ( null !== $handler && '' !== $handler ) {
			$args['handler']            = sanitize_key( (string) $handler );
			$filters_applied['handler'] = $args['handler'];
		}

		if ( isset( $ownership_scope['agent_id'] ) ) {
			$args['agent_id']            = $ownership_scope['agent_id'];
			$filters_applied['agent_id'] = $args['agent_id'];
		} elseif ( isset( $ownership_scope['user_id'] ) ) {
			$args['user_id']            = $ownership_scope['user_id'];
			$filters_applied['user_id'] = $args['user_id'];
		}

		if ( null !== $since && '' !== $since ) {
			$args['since']            = sanitize_text_field( $since );
			$filters_applied['since'] = $args['since'];
		}

		if ( isset( $input['parent_job_id'] ) ) {
			$args['parent_job_id']            = (int) $input['parent_job_id'];
			$filters_applied['parent_job_id'] = $args['parent_job_id'];
		}

		if ( ! empty( $input['hide_children'] ) ) {
			$args['hide_children']            = true;
			$filters_applied['hide_children'] = true;
		}

		$count_only     = ! empty( $input['count_only'] );
		$metadata_query = array();
		if ( ! empty( $metadata ) ) {
			$args['metadata']            = $metadata;
			$args['metadata_scan_limit'] = (int) ( $input['metadata_scan_limit'] ?? 1000 );
			$metadata_query              = $this->db_jobs->query_executions_by_metadata( $args );
			$query_error                 = $this->jobQueryFailed();
			if ( $query_error ) {
				return $query_error;
			}
			$jobs                        = $metadata_query['jobs'];
			$total                       = $metadata_query['total'];
			$filters_applied['metadata'] = $metadata;
		} else {
			$jobs = array();
			if ( ! $count_only ) {
				$jobs        = $this->db_jobs->get_jobs_for_list_table( $args );
				$query_error = $this->jobQueryFailed();
				if ( $query_error ) {
					return $query_error;
				}
			}

			try {
				$total = $this->db_jobs->get_jobs_count( $args, true );
			} catch ( \RuntimeException ) {
				return new \WP_Error( 'job_query_failed', __( 'Unable to query jobs.', 'data-machine' ), array( 'status' => 500 ) );
			}
		}

		if ( $count_only ) {
			$jobs = array();
		} else {
			if ( empty( $args['fields'] ) ) {
				$jobs = $this->enrichJobNames( $jobs );
			}
			$jobs = array_map( array( $this, 'addDisplayFields' ), $jobs );
		}

		$result = array(
			'success'         => true,
			'jobs'            => $jobs,
			'total'           => $total,
			'per_page'        => $per_page,
			'offset'          => $offset,
			'filters_applied' => $filters_applied,
		);

		if ( ! empty( $metadata_query ) ) {
			$result['metadata_query'] = array(
				'scanned'    => $metadata_query['scanned'],
				'scan_limit' => $metadata_query['scan_limit'],
			);
		}

		return $result;
	}
}
