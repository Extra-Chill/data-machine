<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,Generic.Formatting.MultipleStatementAlignment,WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- Data Machine owns custom operational tables; recovery evidence uses descriptive keys.
/**
 * Recover Stuck Jobs Ability
 *
 * Recovers stuck processing jobs, expired pending AI deferrals whose exact scheduler action is absent,
 * and pending jobs that no live Action Scheduler action can advance.
 *
 * @package DataMachine\Abilities\Job
 * @since 0.17.0
 */

namespace DataMachine\Abilities\Job;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\JobStatus;
use DataMachine\Core\PendingJobRecoveryPolicy;
use DataMachine\Core\ChildJobRecoveryPolicy;
use DataMachine\Core\Database\BaseRepository;
use DataMachine\Core\DirectJobEnqueuer;
use DataMachine\Core\DirectOperationRecoveryPolicy;
use DataMachine\Core\EngineData;
use DataMachine\Core\Jobs\JobFailureRecord;
use DataMachine\Core\Jobs\JobReaper;
use DataMachine\Core\Jobs\SchedulerEvidence;
use DataMachine\Core\ActionScheduler\BatchScheduler;
use DataMachine\Core\ActionScheduler\PathlessBatchRecovery;
use DataMachine\Abilities\Engine\PipelineBatchScheduler;

defined( 'ABSPATH' ) || exit;

class RecoverStuckJobsAbility {

	use JobHelpers;

	/** Result key counting processing jobs failed as timed out; read by the job reaper. */
	public const RESULT_TIMED_OUT = 'timed_out';

	private const CANDIDATE_BATCH_SIZE = 50;
	private const JOB_DETAIL_LIMIT     = 100;
	private const ACTION_HISTORY_LIMIT = 20;
	private const ACTION_SCAN_PAGE_SIZE = 50;
	private const RECOVERY_CLAIM_TTL   = 300;
	private const DEFAULT_APPLY_LIMIT   = 3;
	private const MAX_APPLY_LIMIT       = 100;

	/** Status reason for processing jobs failed by the generic timeout branch. */
	public const JOB_TIMEOUT_REASON = 'job_timeout';

	/** Per-run bound on pending orphans terminalized (or previewed). */
	private const MAX_PENDING_ORPHANS_PER_RUN = 500;

	/** Candidate rows read per page while scanning pending orphans. */
	private const PENDING_ORPHAN_PAGE_SIZE = 100;

	/** Hard cap on pending rows examined per run, including excluded rows. */
	private const PENDING_ORPHAN_SCAN_LIMIT = 5000;

	/** Scheduler evidence for the current pass (one batch query, reloaded only when stale). */
	private ?SchedulerEvidence $scheduler_evidence = null;

	public function __construct() {
		$this->initDatabases();

		$this->registerAbility();
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/recover-stuck-jobs',
				array(
					'label'               => __( 'Recover Stuck Jobs', 'data-machine' ),
					'description'         => __( 'Recover stuck processing jobs, expired pending AI deferrals, and pending jobs with no live scheduler action.', 'data-machine' ),
					'category'            => 'datamachine-jobs',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'dry_run'       => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => __( 'Preview what would be updated without making changes', 'data-machine' ),
							),
							'flow_id'       => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => __( 'Filter to recover jobs only for a specific flow ID', 'data-machine' ),
							),
							'job_id'        => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'minimum'     => 1,
								'description' => __( 'Recover one exact job ID', 'data-machine' ),
							),
							'limit'         => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => self::MAX_APPLY_LIMIT,
								'default'     => self::DEFAULT_APPLY_LIMIT,
								'description' => __( 'Broad mode logical-touch cap. With job_id, the effective request is one target and the input is retained for diagnostics; exact compound recovery may consume up to MAX_APPLY_LIMIT=100 logical touches even with limit=1.', 'data-machine' ),
							),
							'recover_pathless_children' => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => __( 'Explicitly authorize applying pathless child recovery', 'data-machine' ),
							),
							'recover_pending_orphans' => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => __( 'Explicitly authorize applying pending-orphan recovery. Dry-runs always diagnose pending orphans without this flag.', 'data-machine' ),
							),
							'pending_grace_minutes' => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'description' => __( 'Minimum age in minutes before a pending job with no live scheduler action is recoverable. Defaults to 60 (filterable).', 'data-machine' ),
							),
							'pending_limit' => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => self::MAX_PENDING_ORPHANS_PER_RUN,
								'default'     => self::MAX_PENDING_ORPHANS_PER_RUN,
								'description' => __( 'Per-run bound on pending orphans previewed or terminalized. Independent of the logical-touch limit.', 'data-machine' ),
							),
							'timeout_hours' => array(
								'type'        => 'integer',
								'default'     => 2,
								'description' => __( 'Hours before a processing job without status override is considered timed out', 'data-machine' ),
							),
							'recovery_trigger' => array(
								'type'        => 'string',
								'default'     => 'operator',
								'description' => __( 'Recovery initiator used in machine-readable evidence', 'data-machine' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'       => array( 'type' => 'boolean' ),
							'recovered'     => array( 'type' => 'integer' ),
							'skipped'       => array( 'type' => 'integer' ),
							'timed_out'     => array( 'type' => 'integer' ),
							'stale_actions' => array( 'type' => 'integer' ),
							'requeued'      => array( 'type' => 'integer' ),
							'pathless_terminal' => array( 'type' => 'integer' ),
							'pathless_requeued' => array( 'type' => 'integer' ),
							'claimed_elsewhere' => array( 'type' => 'integer' ),
							'pathless_policy_skipped' => array( 'type' => 'integer' ),
							'pending_ai_terminalized' => array( 'type' => 'integer' ),
							'pending_ai_guarded' => array( 'type' => 'integer' ),
							'pending_orphans_terminalized' => array( 'type' => 'integer' ),
							'pending_orphans' => array(
								'type'        => 'object',
								'description' => __( 'Pending-orphan scope: per-verdict counts, skip reasons, grace window, and per-run bound.', 'data-machine' ),
							),
							'batch_parents_completed' => array( 'type' => 'integer' ),
							'mutations'     => array( 'type' => 'integer' ),
							'attempted'     => array(
								'type'        => 'integer',
								'description' => __( 'Compatibility alias for logical_touches', 'data-machine' ),
							),
							'touched'       => array(
								'type'        => 'integer',
								'description' => __( 'Compatibility alias for logical_touches', 'data-machine' ),
							),
							'mutated'       => array(
								'type'        => 'integer',
								'description' => __( 'Compatibility alias for logical_mutations', 'data-machine' ),
							),
							'target_attempts' => array(
								'type'        => 'integer',
								'description' => __( 'Exact recovery targets admitted for logical operations', 'data-machine' ),
							),
							'logical_touches' => array( 'type' => 'integer' ),
							'logical_mutations' => array( 'type' => 'integer' ),
							'input_limit'   => array(
								'type'        => 'integer',
								'description' => __( 'Clamped limit input, including the default when omitted', 'data-machine' ),
							),
							'requested_limit' => array(
								'type'        => 'integer',
								'description' => __( 'Effective request in limit_unit: one target in exact mode or input_limit logical touches in broad mode', 'data-machine' ),
							),
							'apply_limit'   => array(
								'type'        => 'integer',
								'description' => __( 'Effective logical-touch safety cap; exact compound recovery may consume up to MAX_APPLY_LIMIT=100 logical touches even when input_limit is 1', 'data-machine' ),
							),
							'limit_mode'    => array( 'type' => 'string' ),
							'limit_value'   => array( 'type' => 'integer' ),
							'limit_unit'    => array( 'type' => 'string' ),
							'logical_touch_limit' => array(
								'type'        => 'integer',
								'description' => __( 'Compatibility alias for apply_limit', 'data-machine' ),
							),
							'limit_reached' => array( 'type' => 'boolean' ),
							'scope'         => array( 'type' => 'object' ),
							'dry_run'       => array( 'type' => 'boolean' ),
							'jobs'          => array( 'type' => 'array' ),
							'message'       => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Permission callback.
	 *
	 * Site-wide recovery requires privileged operational access. Other managers
	 * must name a job or flow, and every named row must be one they may access.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public function checkPermission( $input = null ): bool {
		if ( PermissionHelper::has_privileged_resource_access( 'manage_flows' ) ) {
			return true;
		}

		$input   = is_array( $input ) ? $input : array();
		$job_id  = is_numeric( $input['job_id'] ?? null ) ? (int) $input['job_id'] : 0;
		$flow_id = is_numeric( $input['flow_id'] ?? null ) ? (int) $input['flow_id'] : 0;
		if ( ! PermissionHelper::can_manage() || ( $job_id <= 0 && $flow_id <= 0 ) ) {
			return false;
		}

		if ( $flow_id > 0 && ! PermissionHelper::can_access_flow( $flow_id ) ) {
			return false;
		}

		if ( $job_id > 0 ) {
			$job = $this->db_jobs->get_job( $job_id );
			return ! is_array( $job ) || $this->canAccessJob( $job );
		}

		return true;
	}

	/**
	 * Execute recover-stuck-jobs ability.
	 *
	 * Finds jobs with status='processing' that have a job_status override in engine_data
	 * and updates them to their intended final status. Also recovers timed-out jobs.
	 *
	 * @param array $input Input parameters with optional dry_run, flow_id, and timeout_hours.
	 * @return array|\WP_Error Result with recovered/skipped counts or validation failure.
	 */
	public function execute( array $input ): array|\WP_Error {
		global $wpdb;
		$this->scheduler_evidence = null;
		$table = $wpdb->prefix . 'datamachine_jobs';
		$requested_job_id = array_key_exists( 'job_id', $input ) && null !== $input['job_id'] ? filter_var( $input['job_id'], FILTER_VALIDATE_INT ) : null;
		if ( array_key_exists( 'job_id', $input ) && null !== $input['job_id'] && ( false === $requested_job_id || $requested_job_id <= 0 ) ) {
			return new \WP_Error( 'get_jobs_failed', 'job_id must be a positive integer.', array( 'status' => 500 ) );
		}

		$dry_run       = ! empty( $input['dry_run'] );
		$flow_id       = isset( $input['flow_id'] ) && is_numeric( $input['flow_id'] ) ? (int) $input['flow_id'] : null;
		$job_id_scope  = is_int( $requested_job_id ) ? $requested_job_id : null;
		$timeout_hours = isset( $input['timeout_hours'] ) && is_numeric( $input['timeout_hours'] ) ? max( 1, (int) $input['timeout_hours'] ) : 2;
		$input_limit     = isset( $input['limit'] ) && is_numeric( $input['limit'] ) ? max( 1, min( self::MAX_APPLY_LIMIT, (int) $input['limit'] ) ) : self::DEFAULT_APPLY_LIMIT;
		$requested_limit = null === $job_id_scope ? $input_limit : 1;
		$apply_limit     = null === $job_id_scope ? $requested_limit : self::MAX_APPLY_LIMIT;
		$recover_pathless_children = ! empty( $input['recover_pathless_children'] );
		$recover_pending_orphans   = ! empty( $input['recover_pending_orphans'] );
		$pending_grace_seconds     = $this->resolvePendingGraceSeconds( $input );
		$pending_limit             = isset( $input['pending_limit'] ) && is_numeric( $input['pending_limit'] ) ? max( 1, min( self::MAX_PENDING_ORPHANS_PER_RUN, (int) $input['pending_limit'] ) ) : self::MAX_PENDING_ORPHANS_PER_RUN;

		$recovered      = 0;
		$skipped        = 0;
		$jobs           = array();
		$jobs_omitted   = 0;
		$jobs_truncated = false;
		$mutations      = 0;
		$attempted      = 0;
		$touched        = 0;
		$mutated        = 0;
		$target_attempts = 0;
		$limit_reached  = false;
		$exact_target_admitted = false;
		$pending_ai_terminalized = 0;
		$pending_ai_guarded      = 0;
		$batch_parents_completed = 0;
		$recovery_trigger = isset( $input['recovery_trigger'] ) ? sanitize_key( (string) $input['recovery_trigger'] ) : 'operator';

		// Pending AI recovery is intentionally first so dry-run and apply inspect the
		// same bounded candidate set before processing-only recovery consumes touches.
		$pending_ai_candidate_limit = null === $job_id_scope ? $apply_limit : 1;
		$pending_ai_jobs = $this->getExpiredPendingAIDeferrals( $flow_id, $job_id_scope, $pending_ai_candidate_limit );
		if ( count( $pending_ai_jobs ) > $pending_ai_candidate_limit ) {
			$limit_reached  = true;
			$pending_ai_jobs = array_slice( $pending_ai_jobs, 0, $pending_ai_candidate_limit );
		}
		foreach ( $pending_ai_jobs as $job ) {
			$job_id      = (int) $job['job_id'];
			$job_flow_id = (int) $job['flow_id'];
			$engine_data = is_array( $job['engine_data'] ) ? $job['engine_data'] : array();
			$throttle    = is_array( $engine_data['ai_concurrency_throttle'] ?? null ) ? $engine_data['ai_concurrency_throttle'] : array();
			$resume      = is_array( $engine_data['ai_concurrency_resume_ownership'] ?? null ) ? $engine_data['ai_concurrency_resume_ownership'] : array();
			$ownership   = array(
				'action_id'     => (int) ( $throttle['action_id'] ?? 0 ),
				'generation'    => (int) ( $throttle['resume_generation'] ?? 0 ),
				'flow_step_id'  => (string) ( $throttle['flow_step_id'] ?? '' ),
				'next_retry_at' => (string) ( $throttle['next_retry_at'] ?? '' ),
			);
			$retry_time    = strtotime( $ownership['next_retry_at'] );
			$valid_receipt = 0 < $ownership['generation']
				&& 'scheduled' === (string) ( $resume['status'] ?? '' )
				&& (int) ( $resume['action_id'] ?? 0 ) === $ownership['action_id']
				&& (int) ( $resume['generation'] ?? 0 ) === $ownership['generation']
				&& (string) ( $resume['flow_step_id'] ?? '' ) === $ownership['flow_step_id']
				&& $ownership['action_id'] > 0
				&& '' !== $ownership['flow_step_id']
				&& false !== $retry_time
				&& $retry_time < time();
			$action_evidence = $valid_receipt ? $this->getRecordedActionEvidence( $ownership['action_id'] ) : array(
				'complete' => true,
				'exists'   => false,
				'status'   => '',
			);

			if ( ! $valid_receipt || empty( $action_evidence['complete'] ) || ! empty( $action_evidence['exists'] ) ) {
				++$skipped;
				++$pending_ai_guarded;
				$this->appendJobDetail(
					$jobs,
					$jobs_omitted,
					array(
						'job_id'       => $job_id,
						'flow_id'      => $job_flow_id,
						'scope'        => 'pending_ai_deferral',
						'status'       => 'skipped',
						'reason'       => ! $valid_receipt ? 'incomplete_ai_resume_ownership' : ( empty( $action_evidence['complete'] ) ? 'scheduler_evidence_incomplete' : 'recorded_scheduler_action_exists' ),
						'action_id'    => $ownership['action_id'],
						'action_status' => (string) ( $action_evidence['status'] ?? '' ),
						'generation'   => $ownership['generation'],
						'next_retry_at' => $ownership['next_retry_at'],
					)
				);
				continue;
			}

			if ( $dry_run ) {
				++$pending_ai_terminalized;
				$this->appendJobDetail( $jobs, $jobs_omitted, array(
					'job_id'       => $job_id,
					'flow_id'      => $job_flow_id,
					'scope'        => 'pending_ai_deferral',
					'status'       => 'would_terminalize_expired_ai_deferral',
					'target_status' => 'cancelled - ai_concurrency_stranded',
					'reason'       => 'expired_retry_action_missing',
					'action_id'    => $ownership['action_id'],
					'generation'   => $ownership['generation'],
					'next_retry_at' => $ownership['next_retry_at'],
				) );
				continue;
			}

			if ( ! $this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted ) ) {
				$limit_reached = true;
				break;
			}
			$result = $this->db_jobs->transition_expired_ai_deferral( $job_id, 'cancelled - ai_concurrency_stranded', $ownership, $recovery_trigger );
			if ( ! empty( $result['success'] ) && ! empty( $result['changed'] ) ) {
				++$pending_ai_terminalized;
				++$mutations;
				++$mutated;
				$this->appendJobDetail( $jobs, $jobs_omitted, array(
					'job_id'       => $job_id,
					'flow_id'      => $job_flow_id,
					'scope'        => 'pending_ai_deferral',
					'status'       => 'terminalized_expired_ai_deferral',
					'target_status' => 'cancelled - ai_concurrency_stranded',
					'reason'       => 'expired_retry_action_missing',
					'action_id'    => $ownership['action_id'],
					'generation'   => $ownership['generation'],
				) );
			} else {
				++$skipped;
				++$pending_ai_guarded;
				$this->appendJobDetail( $jobs, $jobs_omitted, array(
					'job_id'  => $job_id,
					'flow_id' => $job_flow_id,
					'scope'   => 'pending_ai_deferral',
					'status'  => 'skipped',
					'reason'  => 'pending_ai_ownership_changed',
				) );
			}
		}

		// Pending orphans: pending rows older than the grace window with no live scheduler
		// action. Dry-runs always diagnose; apply requires explicit authorization so the
		// automatic worker pass never terminalizes them.
		$pending_orphans_enabled = $dry_run || $recover_pending_orphans;
		$pending_orphans         = $this->emptyPendingOrphanSummary( $pending_orphans_enabled, $pending_grace_seconds, $pending_limit );
		if ( $pending_orphans_enabled ) {
			$pending_orphans = $this->recoverPendingOrphans( $dry_run, $flow_id, $job_id_scope, $pending_grace_seconds, $pending_limit, $timeout_hours, $recovery_trigger, $jobs, $jobs_omitted );
			$skipped        += $pending_orphans['guarded'];
			$mutations      += $pending_orphans['terminalized'];
			$mutated        += $pending_orphans['terminalized'];
			$limit_reached   = $limit_reached || $pending_orphans['limit_reached'];
		}

		$last_job_id = 0;
		while ( true ) {
			$where_clause = $wpdb->prepare(
				"WHERE status = 'processing' AND job_id > %d AND engine_data LIKE %s",
				$last_job_id,
				'%"job_status"%'
			);
			if ( $job_id_scope ) {
				$where_clause = $wpdb->prepare(
					"WHERE status = 'processing' AND job_id = %d AND engine_data LIKE %s",
					$job_id_scope,
					'%"job_status"%'
				);
			}
			if ( $flow_id ) {
				$where_clause .= $wpdb->prepare( ' AND flow_id = %d', $flow_id );
			}

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Dynamic WHERE clause is prepared above; limit is an internal constant.
			$stuck_jobs = $wpdb->get_results(
				"SELECT job_id, flow_id
					 FROM {$table}
					 {$where_clause}
					 ORDER BY job_id ASC
					 LIMIT " . self::CANDIDATE_BATCH_SIZE
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

			if ( empty( $stuck_jobs ) ) {
				break;
			}

			foreach ( $stuck_jobs as $job ) {
				if ( ! $dry_run && null === $job_id_scope && $touched >= $apply_limit ) {
					$limit_reached = true;
					break 2;
				}
				$last_job_id = max( $last_job_id, (int) $job->job_id );
				$engine_data = $this->getJobEngineData( (int) $job->job_id );
				$status      = $engine_data['job_status'] ?? null;

				// Truncate to fit varchar(255) column. Full reason is in engine_data.
				if ( $status && strlen( $status ) > 255 ) {
					$status = substr( $status, 0, 252 ) . '...';
				}

				// A bare failure override would terminalize with no recorded cause.
				if ( $status && JobStatus::isStatusFailure( $status ) && ! JobStatus::fromString( $status )->hasReason() ) {
					$status = JobStatus::failed( 'stuck_status_override' )->toString();
				}

				if ( ! $status || ! JobStatus::isStatusFinal( $status ) ) {
					++$skipped;
					$this->appendJobDetail( $jobs, $jobs_omitted, array(
						'job_id'  => (int) $job->job_id,
						'flow_id' => (int) $job->flow_id,
						'status'  => 'skipped',
						'reason'  => sprintf( 'Invalid or non-final status: %s', $status ?? 'null' ),
					) );
					continue;
				}

				if ( $dry_run ) {
					++$recovered;
					$this->appendJobDetail( $jobs, $jobs_omitted, array(
						'job_id'        => (int) $job->job_id,
						'flow_id'       => (int) $job->flow_id,
						'status'        => 'would_recover',
						'target_status' => $status,
					) );
				} else {
					if ( ! $this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted ) ) {
						$limit_reached = true;
						break 2;
					}
					if ( JobStatus::isStatusFailure( $status ) && empty( $engine_data['error'] ) && empty( $engine_data['error_message'] ) ) {
						$override_reason = (string) JobStatus::fromString( $status )->getReason();
						JobFailureRecord::record(
							(int) $job->job_id,
							$override_reason,
							sprintf( 'Job %d was stuck processing with a final status override (%s) and was finalized by recovery.', (int) $job->job_id, $status ),
							array(
								'failure_source'   => $this->failureSource( $recovery_trigger ),
								'recovery_trigger' => $recovery_trigger,
								'recovery_pass'    => 'status_override',
							)
						);
					}
					$result = $this->db_jobs->transition_job_status( (int) $job->job_id, $status, true );

					if ( $result ) {
						++$recovered;
						++$mutations;
						++$mutated;
						$this->appendJobDetail( $jobs, $jobs_omitted, array(
							'job_id'        => (int) $job->job_id,
							'flow_id'       => (int) $job->flow_id,
							'status'        => 'recovered',
							'target_status' => $status,
						) );
					} else {
						++$skipped;
						$this->appendJobDetail( $jobs, $jobs_omitted, array(
							'job_id'  => (int) $job->job_id,
							'flow_id' => (int) $job->flow_id,
							'status'  => 'skipped',
							'reason'  => 'Database update failed',
						) );
					}
				}
			}
			if ( $job_id_scope ) {
				break;
			}
		}

		// Second recovery pass: timed-out jobs (processing without job_status override, older than timeout).
		$timed_out     = 0;
		$stale_actions = 0;
		$requeued      = 0;
		$pathless_terminal = 0;
		$pathless_requeued = 0;
		$claimed_elsewhere = 0;
		$pathless_policy_skipped = 0;

		$last_job_id = 0;
		while ( true ) {
			$timeout_where = $wpdb->prepare(
				"WHERE status = 'processing' AND job_id > %d AND engine_data NOT LIKE %s AND created_at < DATE_SUB(NOW(), INTERVAL %d HOUR)",
				$last_job_id,
				'%"job_status"%',
				$timeout_hours
			);
			if ( $job_id_scope ) {
				$timeout_where = $wpdb->prepare(
					"WHERE status = 'processing' AND job_id = %d AND engine_data NOT LIKE %s AND created_at < DATE_SUB(NOW(), INTERVAL %d HOUR)",
					$job_id_scope,
					'%"job_status"%',
					$timeout_hours
				);
			}
			if ( $flow_id ) {
				$timeout_where .= $wpdb->prepare( ' AND flow_id = %d', $flow_id );
			}

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Dynamic WHERE clause is prepared above; limit is an internal constant.
			$timed_out_jobs = $wpdb->get_results(
				"SELECT job_id, flow_id
					 FROM {$table}
					 {$timeout_where}
					 ORDER BY job_id ASC
					 LIMIT " . self::CANDIDATE_BATCH_SIZE
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

			if ( empty( $timed_out_jobs ) ) {
				break;
			}

			foreach ( $timed_out_jobs as $job ) {
				if ( ! $dry_run && null === $job_id_scope && $touched >= $apply_limit ) {
					$limit_reached = true;
					break 2;
				}
				$last_job_id = max( $last_job_id, (int) $job->job_id );
				$engine_data = $this->getJobEngineData( (int) $job->job_id );

				$job_id      = (int) $job->job_id;
				$job_flow_id = (int) $job->flow_id;

				$job_row = $this->db_jobs->get_job( $job_id );
				if ( is_array( $job_row ) && JobStatus::PROCESSING !== (string) ( $job_row['status'] ?? '' ) ) {
					// Already moved on in this pass (e.g. a child failed with its parent).
					continue;
				}
				$child_diagnosis = null;
				if ( is_array( $job_row ) && (int) ( $job_row['parent_job_id'] ?? 0 ) > 0 ) {
					$child_diagnosis = ChildJobRecoveryPolicy::diagnose(
						$job_row,
						$engine_data,
						$this->getStepActionHistory( $job_id ),
						$timeout_hours * HOUR_IN_SECONDS,
						time()
					);
				}
				$direct_recovery = null;
				if ( is_array( $job_row ) ) {
					$operation_generation = (int) ( $job_row['operation_generation'] ?? 0 );
					$operation_token      = (string) ( $job_row['operation_claim_token'] ?? '' );
					$live_execution       = ( new DirectJobEnqueuer( $this->db_jobs ) )->liveGenerationExecution( $job_id, $operation_generation, $operation_token );
					// Only a pending/in-progress receipt is a live path; a receipt Action
					// Scheduler already failed (or completed) cannot advance the operation.
					$recorded_status      = DirectOperationRecoveryPolicy::recordedActionStatus( (int) ( $job_row['operation_action_id'] ?? 0 ) );
					$direct_recovery      = DirectOperationRecoveryPolicy::diagnose(
						$job_row,
						$live_execution,
						DirectOperationRecoveryPolicy::isLiveActionStatus( $recorded_status )
					);
					if ( is_array( $direct_recovery ) ) {
						$direct_recovery['action_status'] = $recorded_status;
					}
				}
				if ( is_array( $direct_recovery ) ) {
					$effects_begun = ! empty( $job_row['operation_effects_begun_at'] );
					$children      = $effects_begun ? $this->db_jobs->get_nonterminal_child_ids( $job_id ) : array();
					$disposition   = $effects_begun ? 'terminalize' : 'requeue';
					if ( $dry_run ) {
						if ( $effects_begun ) {
							++$timed_out;
						} else {
							++$requeued;
						}
						$this->appendJobDetail( $jobs, $jobs_omitted, DirectOperationRecoveryPolicy::evidence( $job_row, $direct_recovery, 'would_' . $disposition . '_missing_direct_action', $recovery_trigger, count( $children ) ) );
						continue;
					}

					// Child cleanup rides on the parent's terminalization and is not gated by the
					// touch cap, so an open-child count can never pin the parent in processing.
					if ( ! $this->hasTouchCapacity( $touched, $apply_limit, 1 ) || ! $this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted ) ) {
						$limit_reached = true;
						break 2;
					}

					if ( ! $effects_begun ) {
						$step_id = (string) $job_row['operation_step_id'];
						$result  = $this->db_jobs->commit_missing_direct_operation_requeue(
							$job_id,
							(int) $job_row['operation_action_id'],
							(int) $job_row['operation_generation'],
							(string) $job_row['operation_claim_token'],
							$recovery_trigger,
							static fn( int $generation, string $token ): int => (int) as_schedule_single_action(
								time(),
								DirectJobEnqueuer::HOOK,
								array(
									'job_id'                => $job_id,
									'flow_step_id'          => $step_id,
									'operation_generation'  => $generation,
									'operation_claim_token' => $token,
								),
								DirectJobEnqueuer::GROUP,
								true
							)
						);
						if ( ! empty( $result['success'] ) ) {
							++$requeued;
							++$mutations;
							++$mutated;
							$this->appendJobDetail(
								$jobs,
								$jobs_omitted,
								DirectOperationRecoveryPolicy::evidence( $job_row, $direct_recovery, 'requeued_missing_direct_action', $recovery_trigger, 0 ) + array(
									'recovery_action_id'             => (int) $result['action_id'],
									'recovery_operation_generation' => (int) $result['generation'],
								)
							);
						} else {
							++$skipped;
							$this->appendJobDetail( $jobs, $jobs_omitted, DirectOperationRecoveryPolicy::evidence( $job_row, $direct_recovery, 'skipped', $recovery_trigger, 0 ) + array( 'reason' => (string) ( $result['reason'] ?? 'direct_operation_requeue_failed' ) ) );
						}
						continue;
					}

					$status         = JobStatus::failed( 'scheduler_path_lost_after_effects' )->toString();
					$direct_message = sprintf( 'Direct operation job %d lost its scheduler action %d after effects began and was failed by recovery.', $job_id, (int) $job_row['operation_action_id'] );
					$direct_detail  = array(
						'failure_source'       => $this->failureSource( $recovery_trigger ),
						'recovery_trigger'     => $recovery_trigger,
						'recovery_pass'        => 'missing_direct_action',
						'scheduler_action'     => array(
							'action_id' => (int) $job_row['operation_action_id'],
							'status'    => 'missing',
						),
						'operation_generation' => (int) $job_row['operation_generation'],
					);
					JobFailureRecord::record( $job_id, 'scheduler_path_lost_after_effects', $direct_message, $direct_detail );
					$result = $this->db_jobs->transition_missing_direct_operation(
						$job_id,
						$status,
						(int) $job_row['operation_action_id'],
						(int) $job_row['operation_generation'],
						(string) $job_row['operation_claim_token'],
						$recovery_trigger
					);
					if ( empty( $result['success'] ) ) {
						++$skipped;
						$this->appendJobDetail( $jobs, $jobs_omitted, DirectOperationRecoveryPolicy::evidence( $job_row, $direct_recovery, 'skipped', $recovery_trigger, count( $children ) ) + array( 'reason' => 'direct_operation_owner_changed' ) );
						continue;
					}
					++$timed_out;
					++$mutations;
					++$mutated;
					$children_terminalized = $this->failChildrenOfTerminalizedParent( $job_id, ChildJobRecoveryPolicy::PARENT_FAILED_REASON, $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted, $mutated );
					$this->appendJobDetail( $jobs, $jobs_omitted, DirectOperationRecoveryPolicy::evidence( $job_row, $direct_recovery, 'terminalized_missing_direct_action', $recovery_trigger, $children_terminalized ) );
					continue;
				}

				// Orphan of an already-terminal parent: nothing can advance or consume it,
				// so it is not an ambiguous pathless child and needs no explicit authorization.
				$parent_status = is_array( $child_diagnosis ) ? $this->parentJobStatus( (int) $job_row['parent_job_id'] ) : null;
				if ( is_array( $child_diagnosis ) && ChildJobRecoveryPolicy::isOrphanOfTerminalParent( $child_diagnosis, $parent_status ) ) {
					$orphan_status = ChildJobRecoveryPolicy::orphanTerminalStatus( (string) $parent_status );
					if ( $dry_run ) {
						++$pathless_terminal;
						$this->appendJobDetail( $jobs, $jobs_omitted, $this->childRecoveryEvidence( $job_row, $child_diagnosis, 'would_terminalize_orphaned_child', $recovery_trigger, 'parent_job_terminal' ) + array(
							'parent_status' => $parent_status,
							'target_status' => $orphan_status,
						) );
						continue;
					}
					if ( ! $this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted ) ) {
						$limit_reached = true;
						break 2;
					}
					$orphan_result = $this->db_jobs->transition_job_status_result( $job_id, $orphan_status, true );
					if ( ! empty( $orphan_result['success'] ) && ! empty( $orphan_result['changed'] ) ) {
						++$pathless_terminal;
						++$mutations;
						++$mutated;
						$this->appendJobDetail( $jobs, $jobs_omitted, $this->childRecoveryEvidence( $job_row, $child_diagnosis, 'terminalized_orphaned_child', $recovery_trigger, 'parent_job_terminal' ) + array(
							'parent_status' => $parent_status,
							'target_status' => $orphan_status,
						) );
					} else {
						++$skipped;
						$this->appendJobDetail( $jobs, $jobs_omitted, $this->childRecoveryEvidence( $job_row, $child_diagnosis, 'skipped', $recovery_trigger, 'orphaned_child_transition_failed' ) );
					}
					continue;
				}

				if ( is_array( $child_diagnosis ) && ! empty( $child_diagnosis['has_active_path'] ) ) {
					++$skipped;
					$this->appendJobDetail( $jobs, $jobs_omitted, $this->childRecoveryEvidence( $job_row, $child_diagnosis, 'skipped', $recovery_trigger ) );
					continue;
				}

				if ( is_array( $child_diagnosis ) ) {
					$planned_status = ! empty( $child_diagnosis['retry_eligible'] ) ? 'would_requeue_pathless_child' : 'would_transition_pathless_child';
					if ( ! $recover_pathless_children ) {
						++$skipped;
						++$pathless_policy_skipped;
						$this->appendJobDetail( $jobs, $jobs_omitted, $this->childRecoveryEvidence( $job_row, $child_diagnosis, 'skipped', $recovery_trigger, 'pathless_child_apply_policy_required' ) );
						continue;
					}
					if ( $dry_run ) {
						if ( ! empty( $child_diagnosis['retry_eligible'] ) ) {
							++$requeued;
							++$pathless_requeued;
						} else {
							++$pathless_terminal;
						}
						$this->appendJobDetail( $jobs, $jobs_omitted, $this->childRecoveryEvidence( $job_row, $child_diagnosis, $planned_status, $recovery_trigger ) );
						continue;
					}
					// Diagnosis can change after claiming, so reserve claim + rollback/requeue + finish/terminal.
					$required_touches = 3;
					if ( ! $this->hasTouchCapacity( $touched, $apply_limit, $required_touches ) || ! $this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted ) ) {
						$limit_reached = true;
						break 2;
					}

					$claim = $this->claimPathlessChildRecovery( $job_id, $recovery_trigger );
					if ( empty( $claim['owned'] ) ) {
						++$skipped;
						++$claimed_elsewhere;
						$this->appendJobDetail( $jobs, $jobs_omitted, $this->childRecoveryEvidence( $job_row, $child_diagnosis, 'skipped', $recovery_trigger, 'recovery_claim_not_owned' ) );
						continue;
					}
					++$mutated;

					$engine_data  = $this->getJobEngineData( $job_id );
					$claimed_job  = $this->db_jobs->get_job( $job_id );
					$claimed_job  = is_array( $claimed_job ) ? $claimed_job : array();
					$child_diagnosis = ChildJobRecoveryPolicy::diagnose( $claimed_job, $engine_data, $this->getStepActionHistory( $job_id ), $timeout_hours * HOUR_IN_SECONDS, time() );
					if ( ! empty( $child_diagnosis['has_active_path'] ) ) {
						++$skipped;
						$this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted, false );
						if ( $this->finishPathlessChildRecovery( $job_id, (string) $claim['token'], (int) $claim['generation'], 'scheduler_path_observed', array() ) ) {
							++$mutated;
						}
						$this->appendJobDetail( $jobs, $jobs_omitted, $this->childRecoveryEvidence( $job_row, $child_diagnosis, 'skipped', $recovery_trigger, 'scheduler_path_appeared_after_claim' ) );
						continue;
					}

					if ( ! empty( $child_diagnosis['retry_eligible'] ) ) {
						$this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted, false );
						$retry_args = array_merge(
							$child_diagnosis['retry_args'],
							array(
								'recovery_generation'  => (int) $claim['generation'],
								'recovery_claim_token' => (string) $claim['token'],
							)
						);
						$requeue = $this->db_jobs->commit_recovery_owned_requeue(
							$job_id,
							(string) $claim['token'],
							(int) $claim['generation'],
							static fn(): int => (int) as_schedule_single_action( time(), 'datamachine_execute_step', $retry_args, 'data-machine', true )
						);
						$action_id = (int) ( $requeue['action_id'] ?? 0 );
						if ( ! empty( $requeue['success'] ) && $action_id > 0 ) {
							++$requeued;
							++$pathless_requeued;
							++$mutations;
							++$mutated;
							$this->appendJobDetail( $jobs, $jobs_omitted, $this->childRecoveryEvidence( $job_row, $child_diagnosis, 'requeued_pathless_child', $recovery_trigger ) + array( 'recovery_action_id' => (int) $action_id ) );
							continue;
						}
						$race_job       = $this->db_jobs->get_job( $job_id );
						$race_job       = is_array( $race_job ) ? $race_job : array();
						$race_diagnosis = ChildJobRecoveryPolicy::diagnose( $race_job, $this->getJobEngineData( $job_id ), $this->getStepActionHistory( $job_id ), $timeout_hours * HOUR_IN_SECONDS, time() );
						if ( ! empty( $race_diagnosis['has_active_path'] ) ) {
							++$skipped;
							$this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted, false );
							if ( $this->finishPathlessChildRecovery( $job_id, (string) $claim['token'], (int) $claim['generation'], 'scheduler_path_observed', array() ) ) {
								++$mutated;
							}
							$this->appendJobDetail( $jobs, $jobs_omitted, $this->childRecoveryEvidence( $job_row, $race_diagnosis, 'skipped', $recovery_trigger, 'concurrent_scheduler_path_won' ) );
							continue;
						}
					}

					$this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted, false );
					$result = $this->db_jobs->transition_recovery_owned_child( $job_id, JobStatus::failed( 'scheduler_path_lost' )->toString(), (string) $claim['token'], (int) $claim['generation'] );
					if ( ! empty( $result['success'] ) ) {
						++$pathless_terminal;
						++$mutations;
						++$mutated;
						$this->appendJobDetail( $jobs, $jobs_omitted, $this->childRecoveryEvidence( $job_row, $child_diagnosis, 'transitioned_pathless_child', $recovery_trigger ) );
					} else {
						++$skipped;
					}
					continue;
				}

				// Batch parents route through their completion logic, not the
				// timeout path: a fully scheduled, fully terminal
				// children_complete parent must complete from its child
				// results, never fail. Runs before the scheduler-ownership
				// guard because pruned Action Scheduler evidence would
				// otherwise shield these parents from recovery forever.
				if ( $this->isPipelineBatchParent( $engine_data ) ) {
					if ( $dry_run ) {
						$prediction = PipelineBatchScheduler::parentCompletionDue( $job_id );
						if ( 'due' === $prediction['outcome'] ) {
							++$batch_parents_completed;
							$this->appendJobDetail( $jobs, $jobs_omitted, array(
								'job_id'        => $job_id,
								'flow_id'       => $job_flow_id,
								'status'        => 'would_complete_batch_parent',
								'target_status' => $prediction['parent_status'],
							) );
							continue;
						}
					} else {
						if ( ! $this->hasTouchCapacity( $touched, $apply_limit, 1 ) || ! $this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted ) ) {
							$limit_reached = true;
							break 2;
						}
						$reconciliation = PipelineBatchScheduler::reconcileParent( $job_id );
						if ( 'completed' === $reconciliation['outcome'] ) {
							++$batch_parents_completed;
							++$mutations;
							++$mutated;
							$this->appendJobDetail( $jobs, $jobs_omitted, array(
								'job_id'        => $job_id,
								'flow_id'       => $job_flow_id,
								'status'        => 'completed_batch_parent',
								'target_status' => $reconciliation['parent_status'],
							) );
							continue;
						}
						if ( 'error' === $reconciliation['outcome'] ) {
							++$skipped;
							$this->appendJobDetail( $jobs, $jobs_omitted, array(
								'job_id'  => $job_id,
								'flow_id' => $job_flow_id,
								'status'  => 'skipped',
								'reason'  => 'batch_parent_completion_not_durable',
							) );
							continue;
						}
						// not_due — children still running or worklist still
						// draining: fall through to the standard ownership,
						// pathless, and timeout handling below.
					}
				}

				$scheduler_ownership = $this->getActiveSchedulerWork( $job_id, $engine_data, $timeout_hours );
				if ( ! empty( $scheduler_ownership['owned'] ) ) {
					++$skipped;
					$this->appendJobDetail(
						$jobs,
						$jobs_omitted,
						array(
							'job_id'  => $job_id,
							'flow_id' => $job_flow_id,
							'status'  => 'skipped',
							'reason'  => 'Pending or in-progress scheduler work exists',
							'scheduler_ownership' => $scheduler_ownership,
						)
					);
					continue;
				}

				if ( PathlessBatchRecovery::isRecoverable( $engine_data ) ) {
					if ( $dry_run ) {
						++$requeued;
						$this->appendJobDetail( $jobs, $jobs_omitted, array(
							'job_id'  => $job_id,
							'flow_id' => $job_flow_id,
							'status'  => 'would_requeue_pathless_batch',
						) );
						continue;
					}
					if ( ! $this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted ) ) {
						$limit_reached = true;
						break 2;
					}
					if ( PathlessBatchRecovery::recover( $job_id ) ) {
						++$requeued;
						++$mutations;
						++$mutated;
						$this->appendJobDetail( $jobs, $jobs_omitted, array(
							'job_id'  => $job_id,
							'flow_id' => $job_flow_id,
							'status'  => 'requeued_pathless_batch',
						) );
					} else {
						++$skipped;
					}
					continue;
				}

				$timeout_status = JobStatus::failed( self::JOB_TIMEOUT_REASON )->toString();
				if ( $dry_run ) {
					++$timed_out;
					$this->appendJobDetail( $jobs, $jobs_omitted, array(
						'job_id'          => $job_id,
						'flow_id'         => $job_flow_id,
						'status'          => 'would_timeout',
						'target_status'   => JobStatus::failed( self::JOB_TIMEOUT_REASON )->toString(),
						'children_to_fail' => count( $this->db_jobs->get_nonterminal_child_ids( $job_id ) ),
					) );
				} else {
					$backup = $engine_data['queued_prompt_backup'] ?? array();
					$required_touches = empty( $backup ) ? 1 : 2;
					if ( ! $this->hasTouchCapacity( $touched, $apply_limit, $required_touches ) || ! $this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted ) ) {
						$limit_reached = true;
						break 2;
					}
					$timeout_detail  = $this->timeoutFailureDetail( $job_id, is_array( $job_row ) ? $job_row : array(), $engine_data, $timeout_hours, $recovery_trigger );
					$timeout_message = sprintf(
						'Job %d stayed processing for more than %d hour(s) with no live scheduler work and was failed by %s recovery.',
						$job_id,
						$timeout_hours,
						$timeout_detail['failure_source']
					);
					JobFailureRecord::record( $job_id, self::JOB_TIMEOUT_REASON, $timeout_message, $timeout_detail );
					$result = $this->db_jobs->transition_job_status( $job_id, $timeout_status, true );

					if ( $result ) {
						++$timed_out;
						++$mutations;
						++$mutated;
						$children_terminalized = $this->failChildrenOfTerminalizedParent( $job_id, ChildJobRecoveryPolicy::PARENT_TIMED_OUT_REASON, $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted, $mutated );
						$this->appendJobDetail( $jobs, $jobs_omitted, array(
							'job_id'                => $job_id,
							'flow_id'               => $job_flow_id,
							'status'                => 'timed_out',
							'target_status'         => $timeout_status,
							'reason'                => self::JOB_TIMEOUT_REASON,
							'children_terminalized' => $children_terminalized,
						) );
						// Restore drain-mode queued_prompt_backup if the prior run removed an entry.
						if ( ! empty( $backup ) ) {
							$this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted, false );
							if ( $this->restoreQueuedPromptBackup( $job_flow_id, $backup ) ) {
								++$requeued;
								++$mutations;
								++$mutated;
							}
						}
					} else {
						$this->appendJobDetail( $jobs, $jobs_omitted, array(
							'job_id'  => $job_id,
							'flow_id' => $job_flow_id,
							'status'  => 'skipped',
							'reason'  => 'Database update failed for timeout',
						) );
					}
				}
			}
			if ( $job_id_scope ) {
				break;
			}
		}

		$terminal_actions = $this->getTerminalBackedInProgressActions( $flow_id, $job_id_scope );
		foreach ( $terminal_actions as $action ) {
			if ( ! $dry_run && null === $job_id_scope && $touched >= $apply_limit ) {
				$limit_reached = true;
				break;
			}
			if ( ! $dry_run && ! $this->consumeTouchBudget( $attempted, $touched, $target_attempts, $apply_limit, null !== $job_id_scope, $exact_target_admitted ) ) {
				$limit_reached = true;
				break;
			}
			$job_id         = (int) $action['job_id'];
			$action_id      = (int) $action['action_id'];
			$job_flow_id    = (int) $action['flow_id'];
			$terminal_state = (string) $action['job_status'];
			$action_hook    = (string) $action['hook'];

			if ( $dry_run ) {
				++$stale_actions;
				$this->appendJobDetail( $jobs, $jobs_omitted, array(
					'job_id'        => $job_id,
					'flow_id'       => $job_flow_id,
					'action_id'     => $action_id,
					'hook'          => $action_hook,
					'status'        => 'would_reconcile_action',
					'target_status' => $terminal_state,
				) );
				continue;
			}

			if ( $this->completeTerminalBackedAction( $action_id, $action_hook, $job_id, $terminal_state ) ) {
				++$stale_actions;
				++$mutations;
				++$mutated;
				$this->appendJobDetail( $jobs, $jobs_omitted, array(
					'job_id'        => $job_id,
					'flow_id'       => $job_flow_id,
					'action_id'     => $action_id,
					'hook'          => $action_hook,
					'status'        => 'reconciled_action',
					'target_status' => $terminal_state,
				) );
			} else {
				++$skipped;
				$this->appendJobDetail( $jobs, $jobs_omitted, array(
					'job_id'    => $job_id,
					'flow_id'   => $job_flow_id,
					'action_id' => $action_id,
					'hook'      => $action_hook,
					'status'    => 'skipped',
					'reason'    => 'Action Scheduler reconciliation failed',
				) );
			}
		}

		$jobs_truncated = $jobs_omitted > 0;

		$limit_mode          = null === $job_id_scope ? 'broad_touch_cap' : 'exact_target';
		$limit_value         = $requested_limit;
		$limit_unit          = null === $job_id_scope ? 'logical_touch' : 'target';
		$logical_touch_limit = $apply_limit;
		$message = $dry_run
			? sprintf( 'Dry run complete. Would terminalize %d pending orphans, %d expired pending AI deferrals, recover %d jobs, complete %d batch parents, timeout %d jobs, requeue %d pathless children, terminalize %d pathless children, reconcile %d terminal-backed actions, guard %d pending AI deferrals, and guard %d pathless children requiring explicit authorization.', $pending_orphans['would_terminalize'], $pending_ai_terminalized, $recovered, $batch_parents_completed, $timed_out, $pathless_requeued, $pathless_terminal, $stale_actions, $pending_ai_guarded, $pathless_policy_skipped )
			: sprintf( 'Recovery complete. Target attempts/logical touches/logical mutations: %d/%d/%d (%s input limit %d; requested limit %d %s; logical-touch safety cap %d), outcomes: %d, pending orphans terminalized: %d, pending AI terminalized: %d, recovered: %d, batch parents completed: %d, timed out: %d, pathless requeued: %d, pathless terminal: %d, reconciled actions: %d, pending AI guarded: %d, policy-skipped: %d', $target_attempts, $touched, $mutated, $limit_mode, $input_limit, $limit_value, $limit_unit, $logical_touch_limit, $mutations, $pending_orphans['terminalized'], $pending_ai_terminalized, $recovered, $batch_parents_completed, $timed_out, $pathless_requeued, $pathless_terminal, $stale_actions, $pending_ai_guarded, $pathless_policy_skipped );

		if ( ! $dry_run && ( $mutations > 0 || $claimed_elsewhere > 0 || $pathless_policy_skipped > 0 ) ) {
			do_action(
				'datamachine_log',
				'info',
				'Stuck jobs recovered via ability',
				array(
					'recovered'     => $recovered,
					'timed_out'     => $timed_out,
					'stale_actions' => $stale_actions,
					'requeued'      => $requeued,
					'pathless_requeued' => $pathless_requeued,
					'pathless_terminal' => $pathless_terminal,
					'claimed_elsewhere' => $claimed_elsewhere,
					'pathless_policy_skipped' => $pathless_policy_skipped,
					'pending_ai_terminalized' => $pending_ai_terminalized,
					'pending_ai_guarded' => $pending_ai_guarded,
					'pending_orphans_terminalized' => $pending_orphans['terminalized'],
					'pending_orphan_verdicts' => $pending_orphans['verdicts'],
					'batch_parents_completed' => $batch_parents_completed,
					'mutations'     => $mutations,
					'attempted'     => $attempted,
					'touched'       => $touched,
					'mutated'       => $mutated,
					'target_attempts' => $target_attempts,
					'logical_touches' => $touched,
					'logical_mutations' => $mutated,
					'input_limit'    => $input_limit,
					'requested_limit' => $requested_limit,
					'apply_limit'   => $apply_limit,
					'limit_mode'    => $limit_mode,
					'limit_value'   => $limit_value,
					'limit_unit'    => $limit_unit,
					'logical_touch_limit' => $logical_touch_limit,
					'limit_reached' => $limit_reached,
					'job_id'        => $job_id_scope,
					'flow_id'       => $flow_id,
				)
			);
		}

		return array(
			'success'        => true,
			'recovered'      => $recovered,
			'skipped'        => $skipped,
			self::RESULT_TIMED_OUT => $timed_out,
			'stale_actions'  => $stale_actions,
			'requeued'       => $requeued,
			'pathless_terminal' => $pathless_terminal,
			'pathless_requeued' => $pathless_requeued,
			'claimed_elsewhere' => $claimed_elsewhere,
			'pathless_policy_skipped' => $pathless_policy_skipped,
			'pending_ai_terminalized' => $pending_ai_terminalized,
			'pending_ai_guarded' => $pending_ai_guarded,
			'pending_orphans_terminalized' => $pending_orphans['terminalized'],
			'pending_orphans' => $pending_orphans,
			'batch_parents_completed' => $batch_parents_completed,
			'mutations'      => $mutations,
			'attempted'      => $attempted,
			'touched'        => $touched,
			'mutated'        => $mutated,
			'target_attempts' => $target_attempts,
			'logical_touches' => $touched,
			'logical_mutations' => $mutated,
			'input_limit'     => $input_limit,
			'requested_limit' => $requested_limit,
			'apply_limit'    => $apply_limit,
			'limit_mode'     => $limit_mode,
			'limit_value'    => $limit_value,
			'limit_unit'     => $limit_unit,
			'logical_touch_limit' => $logical_touch_limit,
			'limit_reached'  => $limit_reached,
			'scope'          => array(
				'job_id'                    => $job_id_scope,
				'flow_id'                   => $flow_id,
				'statuses'                  => array( 'processing', 'pending' ),
				'includes_pending_ai'       => true,
				'pending_ai_requirement'    => 'expired deferred throttle with exact absent action receipt',
				'includes_pending_orphans'  => true,
				'pending_orphan_requirement' => 'pending row older than the grace window with no live scheduler action, no future retry/throttle, and no unexpired enqueue lease',
				'pending_orphan_apply_authorized' => $recover_pending_orphans,
				'pending_grace_seconds'     => $pending_grace_seconds,
				'recover_pathless_children' => $recover_pathless_children,
			),
			'dry_run'        => $dry_run,
			'jobs'           => $jobs,
			'jobs_omitted'   => $jobs_omitted,
			'jobs_truncated' => $jobs_truncated,
			'message'        => $message,
		);
	}

	/**
	 * Name the recovery path that failed a job, for machine-readable evidence.
	 *
	 * @param string $recovery_trigger Recovery initiator.
	 * @return string `job_reaper` for the scheduled reaper, otherwise `recover_stuck`.
	 */
	private function failureSource( string $recovery_trigger ): string {
		return JobReaper::RECOVERY_TRIGGER === $recovery_trigger ? 'job_reaper' : 'recover_stuck';
	}

	/**
	 * Build structured failure evidence for a job failed by the timeout pass.
	 *
	 * @param int                 $job_id           Job ID.
	 * @param array<string,mixed> $job_row          Job row.
	 * @param array<string,mixed> $engine_data      Job engine data.
	 * @param int                 $timeout_hours    Timeout window.
	 * @param string              $recovery_trigger Recovery initiator.
	 * @return array<string,mixed> Failure detail.
	 */
	private function timeoutFailureDetail( int $job_id, array $job_row, array $engine_data, int $timeout_hours, string $recovery_trigger ): array {
		$created_at = (string) ( $job_row['created_at'] ?? '' );
		$created_ts = '' === $created_at ? false : strtotime( $created_at . ' UTC' );
		$metrics    = is_array( $engine_data['run_metrics'] ?? null ) ? $engine_data['run_metrics'] : array();
		$detail     = array(
			'failure_source'   => $this->failureSource( $recovery_trigger ),
			'recovery_trigger' => $recovery_trigger,
			'recovery_pass'    => 'processing_timeout',
			'timeout_hours'    => $timeout_hours,
			'job_created_at'   => '' === $created_at ? null : $created_at,
			'job_age_seconds'  => false === $created_ts ? null : max( 0, time() - $created_ts ),
			'last_activity_at' => is_string( $metrics['last_activity_at'] ?? null ) && '' !== $metrics['last_activity_at'] ? $metrics['last_activity_at'] : null,
		);

		$history = $this->getStepActionHistory( $job_id );
		$latest  = $history[0] ?? null;
		if ( is_array( $latest ) ) {
			$detail['scheduler_action'] = array_filter(
				array(
					'action_id'        => (int) ( $latest['action_id'] ?? 0 ),
					'hook'             => (string) ( $latest['hook'] ?? '' ),
					'status'           => (string) ( $latest['status'] ?? '' ),
					'attempts'         => (int) ( $latest['attempts'] ?? 0 ),
					'scheduled_at_gmt' => (string) ( $latest['scheduled_date_gmt'] ?? '' ),
					'last_attempt_gmt' => (string) ( $latest['last_attempt_gmt'] ?? '' ),
				),
				static fn( $value ) => '' !== $value && 0 !== $value
			);
		} else {
			$detail['scheduler_action'] = array( 'status' => 'not_found' );
		}

		return array_filter( $detail, static fn( $value ) => null !== $value );
	}

	/** Whether this engine snapshot belongs to a children_complete pipeline batch parent.
	 *
	 * @param array $engine_data Job engine snapshot.
	 * @return bool Whether completion routing applies.
	 */
	private function isPipelineBatchParent( array $engine_data ): bool {
		if ( empty( $engine_data['batch'] ) ) {
			return false;
		}
		$strategy = (string) ( $engine_data['batch_completion_strategy'] ?? '' );
		if ( '' !== $strategy && BatchScheduler::COMPLETION_STRATEGY_CHILDREN_COMPLETE !== $strategy ) {
			return false;
		}
		$context = (string) ( $engine_data['batch_context'] ?? '' );
		return '' === $context || PipelineBatchScheduler::BATCH_CONTEXT === $context;
	}

	/**
	 * Count stale processing work without loading job payloads.
	 *
	 * @param int|null $flow_id Optional flow filter.
	 * @param int      $timeout_hours Timeout window.
	 * @return int Stale processing candidate count.
	 */
	public static function countStuckCandidates( ?int $flow_id = null, int $timeout_hours = 2 ): int {
		global $wpdb;
		$table         = $wpdb->prefix . 'datamachine_jobs';
		$timeout_hours = max( 1, $timeout_hours );

		$where = $wpdb->prepare(
			"WHERE status = 'processing' AND ( engine_data LIKE %s OR ( engine_data NOT LIKE %s AND created_at < DATE_SUB(NOW(), INTERVAL %d HOUR) ) )",
			'%"job_status"%',
			'%"job_status"%',
			$timeout_hours
		);
		if ( $flow_id ) {
			$where .= $wpdb->prepare( ' AND flow_id = %d', $flow_id );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic WHERE clause is prepared above.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where}" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Fetch one bounded review set of expired pending AI deferrals. */
	private function getExpiredPendingAIDeferrals( ?int $flow_id, ?int $job_id, int $limit ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'datamachine_jobs';
		$state = "JSON_EXTRACT(engine_data, '$.ai_concurrency_throttle.state')";
		$retry = "JSON_EXTRACT(engine_data, '$.ai_concurrency_throttle.next_retry_at')";
		// MySQL returns JSON strings; SQLite returns unquoted scalar values.
		if ( ! BaseRepository::is_sqlite() ) {
			$state = "JSON_UNQUOTE({$state})";
			$retry = "JSON_UNQUOTE({$retry})";
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Both expressions are fixed SQL literals.
		$where = $wpdb->prepare(
			"WHERE status = 'pending'
			 AND COALESCE({$state}, 'deferred') = 'deferred'
			 AND {$retry} < %s",
			gmdate( 'c' )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $flow_id ) {
			$where .= $wpdb->prepare( ' AND flow_id = %d', $flow_id );
		}
		if ( $job_id ) {
			$where .= $wpdb->prepare( ' AND job_id = %d', $job_id );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Dynamic WHERE is prepared above and the limit is clamped by the ability schema.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT job_id, flow_id FROM {$table} {$where} ORDER BY job_id ASC LIMIT %d",
				max( 1, min( self::MAX_APPLY_LIMIT, $limit ) ) + 1
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

		foreach ( $rows as &$row ) {
			$row['engine_data'] = $this->getJobEngineData( (int) $row['job_id'] );
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Resolve the pending-orphan grace window in seconds.
	 *
	 * @param array<string,mixed> $input Ability input.
	 */
	private function resolvePendingGraceSeconds( array $input ): int {
		$default = PendingJobRecoveryPolicy::DEFAULT_GRACE_SECONDS;
		if ( isset( $input['pending_grace_minutes'] ) && is_numeric( $input['pending_grace_minutes'] ) ) {
			$default = max( 1, (int) $input['pending_grace_minutes'] ) * MINUTE_IN_SECONDS;
		}

		return max( MINUTE_IN_SECONDS, $default );
	}

	/**
	 * Zeroed pending-orphan summary.
	 *
	 * @return array<string,mixed>
	 */
	private function emptyPendingOrphanSummary( bool $enabled, int $grace_seconds, int $limit ): array {
		return array(
			'enabled'           => $enabled,
			'grace_seconds'     => $grace_seconds,
			'limit'             => $limit,
			'limit_reached'     => false,
			'evidence_complete' => true,
			'scanned'           => 0,
			'would_terminalize' => 0,
			'terminalized'      => 0,
			'guarded'           => 0,
			'verdicts'          => array_fill_keys( PendingJobRecoveryPolicy::verdicts(), 0 ),
			'skipped_reasons'   => array(),
		);
	}

	/**
	 * Diagnose and (unless dry-run) terminalize pending jobs no live scheduler action can advance.
	 *
	 * Candidates are `pending` rows older than the grace window. Rows with a future
	 * retry/AI throttle, an unexpired enqueue lease, batch state, or a live Action
	 * Scheduler action are excluded. Terminalization goes through the Jobs
	 * compare-and-set transition, never a raw UPDATE.
	 *
	 * @param bool                            $dry_run       Preview only.
	 * @param int|null                        $flow_id       Optional flow scope.
	 * @param int|null                        $job_id_scope  Optional exact job scope.
	 * @param int                             $grace_seconds Minimum row age.
	 * @param int                             $limit         Per-run bound on actionable rows.
	 * @param int                             $timeout_hours In-progress action freshness window.
	 * @param string                          $trigger       Recovery initiator.
	 * @param array<int,array<string,mixed>>  $jobs          Job detail rows (by reference).
	 * @param int                             $jobs_omitted  Omitted detail count (by reference).
	 * @return array<string,mixed> Pending-orphan summary.
	 */
	private function recoverPendingOrphans( bool $dry_run, ?int $flow_id, ?int $job_id_scope, int $grace_seconds, int $limit, int $timeout_hours, string $trigger, array &$jobs, int &$jobs_omitted ): array {
		global $wpdb;
		$table   = $wpdb->prefix . 'datamachine_jobs';
		$now     = time();
		$summary = $this->emptyPendingOrphanSummary( true, $grace_seconds, $limit );
		$limit   = max( 1, min( self::MAX_PENDING_ORPHANS_PER_RUN, $limit ) );

		$evidence = $this->schedulerEvidence();
		if ( ! $evidence->isComplete() ) {
			// Absence of a live action cannot be proven; refuse to infer orphans.
			$summary['evidence_complete'] = false;
			return $summary;
		}

		$live_actions = $evidence->liveActionMap( $now, max( 1, $timeout_hours ) * HOUR_IN_SECONDS );
		$cutoff       = gmdate( 'Y-m-d H:i:s', $now - $grace_seconds );
		$last_job_id = 0;
		$actionable  = 0;

		while ( $summary['scanned'] < self::PENDING_ORPHAN_SCAN_LIMIT ) {
			$sql  = 'SELECT job_id, flow_id, status, created_at, operation_state, operation_claimed_at, operation_generation FROM %i WHERE status = %s AND job_id > %d AND created_at < %s';
			$args = array( $table, JobStatus::PENDING, $last_job_id, $cutoff );
			if ( $flow_id ) {
				$sql   .= ' AND flow_id = %s';
				$args[] = (string) $flow_id;
			}
			if ( $job_id_scope ) {
				$sql   .= ' AND job_id = %d';
				$args[] = $job_id_scope;
			}
			$sql   .= ' ORDER BY job_id ASC LIMIT %d';
			$args[] = self::PENDING_ORPHAN_PAGE_SIZE;

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Fixed clauses with typed placeholders for every identifier and value.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
			if ( empty( $rows ) ) {
				break;
			}

			foreach ( $rows as $row ) {
				$job_id       = (int) $row['job_id'];
				$last_job_id  = max( $last_job_id, $job_id );
				++$summary['scanned'];

				$diagnosis = PendingJobRecoveryPolicy::diagnose(
					$row,
					$this->getJobEngineData( $job_id ),
					$live_actions[ $job_id ] ?? array(),
					$now,
					$grace_seconds
				);
				if ( '' === $diagnosis['verdict'] ) {
					$summary['skipped_reasons'][ $diagnosis['skip'] ] = ( $summary['skipped_reasons'][ $diagnosis['skip'] ] ?? 0 ) + 1;
					continue;
				}

				if ( $actionable >= $limit ) {
					$summary['limit_reached'] = true;
					break 2;
				}
				++$actionable;

				$verdict    = $diagnosis['verdict'];
				$target     = PendingJobRecoveryPolicy::terminalStatus( $verdict );
				$created_at = strtotime( (string) $row['created_at'] . ' UTC' );
				$detail     = array(
					'job_id'          => $job_id,
					'flow_id'         => (string) $row['flow_id'],
					'scope'           => 'pending_orphan',
					'verdict'         => $verdict,
					'target_status'   => $target,
					'operation_state' => $diagnosis['operation_state'],
					'job_age_seconds' => false === $created_at ? 0 : max( 0, $now - $created_at ),
				);

				if ( $dry_run ) {
					++$summary['would_terminalize'];
					++$summary['verdicts'][ $verdict ];
					$this->appendJobDetail( $jobs, $jobs_omitted, $detail + array( 'status' => 'would_terminalize_pending_orphan' ) );
					continue;
				}

				$result = $this->db_jobs->transition_orphaned_pending_job(
					$job_id,
					$verdict,
					$diagnosis['operation_state'],
					(int) ( $row['operation_generation'] ?? 0 ),
					$trigger,
					$grace_seconds
				);
				if ( ! empty( $result['success'] ) && ! empty( $result['changed'] ) ) {
					++$summary['terminalized'];
					++$summary['verdicts'][ $verdict ];
					$this->appendJobDetail( $jobs, $jobs_omitted, $detail + array( 'status' => 'terminalized_pending_orphan' ) );
				} else {
					++$summary['guarded'];
					$this->appendJobDetail( $jobs, $jobs_omitted, $detail + array(
						'status'         => 'skipped',
						'reason'         => 'pending_orphan_state_changed',
						'current_status' => (string) ( $result['current_status'] ?? '' ),
					) );
				}
			}
			if ( $job_id_scope ) {
				break;
			}
		}

		return $summary;
	}

	/**
	 * Scheduler evidence for this pass: ONE batch query, reloaded only when stale.
	 */
	private function schedulerEvidence(): SchedulerEvidence {
		if ( null === $this->scheduler_evidence || $this->scheduler_evidence->isStale( time() ) ) {
			$this->scheduler_evidence = SchedulerEvidence::load();
		}
		return $this->scheduler_evidence;
	}

	/** Read an exact Action Scheduler receipt and fail closed on query errors. */
	private function getRecordedActionEvidence( int $action_id ): array {
		global $wpdb;
		$actions_table    = $wpdb->prefix . 'actionscheduler_actions';
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact action receipt is required ownership evidence.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT action_id, status FROM %i WHERE action_id = %d LIMIT 1', $actions_table, $action_id ), ARRAY_A );
		return array(
			'complete' => '' === (string) $wpdb->last_error,
			'exists'   => is_array( $row ),
			'status'   => is_array( $row ) ? (string) ( $row['status'] ?? '' ) : '',
		);
	}

	/** @return array<int,array<string,mixed>> */
	private function getStepActionHistory( int $job_id, int $required_action_id = 0 ): array {
		global $wpdb;
		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$job_arg_prefix = '%"job_id":' . $wpdb->esc_like( (string) $job_id );
		$like_job_comma = $job_arg_prefix . ',%';
		$like_job_end   = $job_arg_prefix . '}%';
		$history      = array();
		$history_count = 0;
		$before_id    = PHP_INT_MAX;

		while ( $history_count < self::ACTION_HISTORY_LIMIT ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is generated from the WP prefix.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT action_id, hook, status, claim_id, scheduled_date_gmt, last_attempt_gmt, attempts, args
					 FROM {$actions_table}
					 WHERE hook IN (%s, %s)
					 AND (args LIKE %s OR args LIKE %s)
					 AND action_id < %d
					 ORDER BY action_id DESC
					 LIMIT %d",
					'datamachine_execute_step',
					'datamachine_resume_ai_step',
					$like_job_comma,
					$like_job_end,
					$before_id,
					self::ACTION_SCAN_PAGE_SIZE
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( empty( $rows ) ) {
				break;
			}

			$last_row  = end( $rows );
			$before_id = is_array( $last_row ) ? (int) ( $last_row['action_id'] ?? 0 ) : 0;
			foreach ( $rows as $row ) {
				$args = json_decode( (string) ( $row['args'] ?? '' ), true );
				if ( ! is_array( $args ) || ! ChildJobRecoveryPolicy::actionBelongsToJob( $args, $job_id ) ) {
					continue;
				}
				$row['decoded_args'] = $args;
				$history[]           = $row;
				++$history_count;
				if ( self::ACTION_HISTORY_LIMIT <= $history_count ) {
					break;
				}
			}
		}

		if ( $required_action_id > 0 && ! in_array( $required_action_id, array_map( 'intval', array_column( $history, 'action_id' ) ), true ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is generated from the WP prefix.
			$required = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT action_id, hook, status, claim_id, scheduled_date_gmt, last_attempt_gmt, attempts, args FROM {$actions_table} WHERE action_id = %d AND hook IN (%s, %s)",
					$required_action_id,
					'datamachine_execute_step',
					'datamachine_resume_ai_step'
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$args = is_array( $required ) ? json_decode( (string) ( $required['args'] ?? '' ), true ) : null;
			if ( is_array( $required ) && is_array( $args ) && ChildJobRecoveryPolicy::actionBelongsToJob( $args, $job_id ) ) {
				$required['decoded_args'] = $args;
				$history[]                = $required;
			}
		}
		return $history;
	}

	/** @return array{owned:bool,token:string,generation:int,expires_at:string} */
	private function claimPathlessChildRecovery( int $job_id, string $trigger ): array {
		$job = $this->db_jobs->get_job( $job_id );
		if ( ! is_array( $job ) || JobStatus::PROCESSING !== ( $job['status'] ?? '' ) || (int) ( $job['parent_job_id'] ?? 0 ) <= 0 ) {
			return array(
				'owned' => false,
				'token' => '',
				'generation' => 0,
				'expires_at' => '',
			);
		}
		$engine_data       = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
		$owner             = is_array( $engine_data['scheduler_recovery'] ?? null ) ? $engine_data['scheduler_recovery'] : array();
		$receipt           = is_array( $owner['receipt'] ?? null ) ? $owner['receipt'] : array();
		$actions           = $this->getStepActionHistory( $job_id, (int) ( $receipt['action_id'] ?? 0 ) );
		if ( ! ChildJobRecoveryPolicy::canClaimNextGeneration( $job, $engine_data, $actions, time() ) ) {
			return array(
				'owned'      => false,
				'token'      => '',
				'generation' => 0,
				'expires_at' => '',
			);
		}
		$observed_owner = is_array( $engine_data['scheduler_recovery'] ?? null ) ? $engine_data['scheduler_recovery'] : array();

		$token = bin2hex( random_bytes( 16 ) );
		$now   = time();
		$result = EngineData::mutate(
			$job_id,
			static function ( array $engine ) use ( $token, $trigger, $now, $job, $actions, $observed_owner ): ?array {
				$current = is_array( $engine['scheduler_recovery'] ?? null ) ? $engine['scheduler_recovery'] : array();
				if ( empty( $observed_owner ) !== empty( $current ) ) {
					return null;
				}
				if ( ! empty( $observed_owner ) && ( (int) ( $current['generation'] ?? 0 ) !== (int) ( $observed_owner['generation'] ?? 0 ) || ! hash_equals( (string) ( $observed_owner['token'] ?? '' ), (string) ( $current['token'] ?? '' ) ) ) ) {
					return null;
				}
				$current_job                = $job;
				$current_job['engine_data'] = $engine;
				if ( ! ChildJobRecoveryPolicy::canClaimNextGeneration( $current_job, $engine, $actions, $now ) ) {
					return null;
				}
				$engine['scheduler_recovery'] = array(
					'schema'     => 'datamachine.scheduler-recovery.v1',
					'state'      => 'claimed',
					'token'      => $token,
					'generation' => max( 0, (int) ( $current['generation'] ?? 0 ) ) + 1,
					'trigger'    => $trigger,
					'claimed_at' => gmdate( 'c', $now ),
					'expires_at' => gmdate( 'c', $now + self::RECOVERY_CLAIM_TTL ),
				);
				return $engine;
			},
			'scheduler_recovery_claim'
		);

		$state = is_array( $result['snapshot']['scheduler_recovery'] ?? null ) ? $result['snapshot']['scheduler_recovery'] : array();
		return array(
			'owned' => ! empty( $result['success'] ) && hash_equals( $token, (string) ( $state['token'] ?? '' ) ),
			'token' => $token,
			'generation' => (int) ( $state['generation'] ?? 0 ),
			'expires_at' => (string) ( $state['expires_at'] ?? '' ),
		);
	}

	/** @param array<string,mixed> $extra */
	private function finishPathlessChildRecovery( int $job_id, string $token, int $generation, string $state, array $extra ): bool {
		$result = EngineData::mutate(
			$job_id,
			static function ( array $engine ) use ( $token, $generation, $state, $extra ): ?array {
				$current = is_array( $engine['scheduler_recovery'] ?? null ) ? $engine['scheduler_recovery'] : array();
				$expiry  = strtotime( (string) ( $current['expires_at'] ?? '' ) );
				if ( ! hash_equals( $token, (string) ( $current['token'] ?? '' ) ) || (int) ( $current['generation'] ?? 0 ) !== $generation || 'claimed' !== ( $current['state'] ?? '' ) || false === $expiry || $expiry <= time() ) {
					return null;
				}
				$engine['scheduler_recovery'] = array_merge(
					$current,
					$extra,
					array(
						'state'        => $state,
						'completed_at' => gmdate( 'c' ),
					)
				);
				return $engine;
			},
			'scheduler_recovery_finish'
		);
		return ! empty( $result['success'] );
	}

	/** @return array<string,mixed> */
	private function childRecoveryEvidence( array $job, array $diagnosis, string $status, string $trigger, string $reason = '' ): array {
		$current_job = $this->db_jobs->get_job( (int) ( $job['job_id'] ?? 0 ) );
		if ( is_array( $current_job ) ) {
			$job = $current_job;
		}
		$action = is_array( $diagnosis['active_action'] ?? null ) ? $diagnosis['active_action'] : ( is_array( $diagnosis['latest_action'] ?? null ) ? $diagnosis['latest_action'] : array() );
		$args    = is_array( $action['decoded_args'] ?? null ) ? $action['decoded_args'] : array();
		$action_generation = (int) ( $args['recovery_generation'] ?? $args['ai_resume_generation'] ?? $args['operation_generation'] ?? 0 );
		$action_generation_valid = 0 < $action_generation && ( ! empty( $diagnosis['has_active_path'] ) || ! empty( $diagnosis['retry_eligible'] ) );
		$engine     = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
		$ownership  = ChildJobRecoveryPolicy::recoveryOwnershipEvidence( $engine, time() );
		$claim      = $this->activeClaimEvidence( $engine, (int) ( $job['job_id'] ?? 0 ) );
		$created    = strtotime( (string) ( $job['created_at'] ?? '' ) . ' UTC' );
		$claimed_at = strtotime( (string) ( $ownership['claimed_at'] ?? '' ) );
		$lease_at   = strtotime( (string) ( $ownership['renewed_at'] ?? $ownership['claimed_at'] ?? '' ) );
		$token      = (string) ( $ownership['token'] ?? '' );
		return array(
			'job_id'             => (int) ( $job['job_id'] ?? 0 ),
			'flow_id'            => (int) ( $job['flow_id'] ?? 0 ),
			'parent_job_id'      => (int) ( $job['parent_job_id'] ?? 0 ),
			'status'             => $status,
			'disposition'        => $status,
			'reason'             => '' !== $reason ? $reason : (string) ( $diagnosis['reason'] ?? '' ),
			'owner'              => '' === $token ? 'none' : substr( hash( 'sha256', $token ), 0, 16 ),
			'job_age_seconds'    => false === $created ? 0 : max( 0, time() - $created ),
			'scheduler_path'     => ! empty( $diagnosis['has_active_path'] ) ? 'active' : 'none',
			'action_id'          => (int) ( $action['action_id'] ?? 0 ),
			'action_hook'        => (string) ( $action['hook'] ?? '' ),
			'action_status'      => (string) ( $action['status'] ?? '' ),
			'action_claim_id'    => (int) ( $action['claim_id'] ?? 0 ),
			'action_generation'  => $action_generation_valid ? $action_generation : 0,
			'action_generation_state' => $action_generation_valid ? 'valid' : ( 0 === $action_generation ? 'legacy_unfenced' : 'invalid' ),
			'operation_state'    => (string) ( $job['operation_state'] ?? '' ),
			'operation_generation' => (int) ( $job['operation_generation'] ?? 0 ),
			'recovery_lease_state' => (string) ( $ownership['state'] ?? 'none' ),
			'recovery_lease_generation' => (int) ( $ownership['generation'] ?? 0 ),
			'recovery_lease_token_state' => '' === $token ? 'invalid_or_missing' : 'valid',
			'recovery_lease_age_seconds' => false === $lease_at ? 0 : max( 0, time() - $lease_at ),
			'recovery_lease_claim_age_seconds' => false === $claimed_at ? 0 : max( 0, time() - $claimed_at ),
			'recovery_lease_expires_at' => (string) ( $ownership['expires_at'] ?? '' ),
			'receipt_state'      => (string) ( $ownership['receipt_state'] ?? 'missing' ),
			'receipt_action_id'  => (int) ( $ownership['receipt_action_id'] ?? 0 ),
			'item_claim_state'   => (string) $claim['state'],
			'item_claim_job_id'  => $claim['active'] > 0 ? (int) ( $job['job_id'] ?? 0 ) : 0,
			'item_claim_declared_count' => $claim['declared'],
			'item_claim_active_count' => $claim['active'],
			'terminal_accounting_state' => isset( $job['terminal_accounting_state'] ) ? (int) $job['terminal_accounting_state'] : null,
			'terminal_accounting_owner_state' => empty( $job['terminal_accounting_owner'] ) ? 'none' : 'present',
			'retry_eligible'     => ! empty( $diagnosis['retry_eligible'] ),
			'recovery_trigger'   => $trigger,
		);
	}

	/** Validate persisted claim descriptors against current repository ownership. */
	private function activeClaimEvidence( array $engine, int $job_id ): array {
		$candidates = array();
		if ( is_array( $engine['_datamachine_item_claim'] ?? null ) ) {
			$candidates[] = $engine['_datamachine_item_claim'];
		}
		if ( is_array( $engine['_datamachine_item_claims'] ?? null ) ) {
			$candidates = array_merge( $candidates, $engine['_datamachine_item_claims'] );
		}

		$declared = 0;
		$active   = 0;
		$seen     = array();
		foreach ( $candidates as $claim ) {
			if ( ! is_array( $claim ) ) {
				continue;
			}
			$token = (string) ( $claim['ownership_token'] ?? '' );
			if ( '' === $token || isset( $seen[ $token ] ) ) {
				continue;
			}
			$seen[ $token ] = true;
			++$declared;
			if ( $this->db_processed_items->owns_active_claim( $claim, $job_id ) ) {
				++$active;
			}
		}

		return array(
			'state'    => 0 < $active ? 'active_owned' : ( 0 < $declared ? 'stale_or_unowned' : 'none' ),
			'declared' => $declared,
			'active'   => $active,
		);
	}

	/**
	 * Fetch and decode one job's engine data.
	 *
	 * @param int $job_id Job ID.
	 * @return array<string,mixed> Decoded engine data.
	 */
	private function getJobEngineData( int $job_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'datamachine_jobs';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is generated from the WP prefix.
		$raw = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT engine_data FROM {$table} WHERE job_id = %d",
				$job_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$decoded = is_string( $raw ) ? json_decode( $raw, true ) : array();
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Append a bounded job detail row to keep dry-run output memory-safe.
	 *
	 * @param array<int,array<string,mixed>> $jobs Job details.
	 * @param int                           $jobs_omitted Omitted detail count.
	 * @param array<string,mixed>           $detail Detail row.
	 */
	private function appendJobDetail( array &$jobs, int &$jobs_omitted, array $detail ): void {
		if ( count( $jobs ) < self::JOB_DETAIL_LIMIT ) {
			$jobs[] = $detail;
			return;
		}

		++$jobs_omitted;
	}

	/** Admit an operator target and record one logical recovery touch. */
	private function consumeTouchBudget( int &$attempted, int &$touched, int &$target_attempts, int $limit, bool $exact_scope, bool &$exact_target_admitted, bool $new_target = true ): bool {
		if ( $touched >= $limit ) {
			return false;
		}

		if ( $new_target && ( ! $exact_scope || ! $exact_target_admitted ) ) {
			++$target_attempts;
		}
		++$attempted;
		$exact_target_admitted = $exact_scope || $exact_target_admitted;
		++$touched;
		return true;
	}

	/** Current status of a parent job, or null when the parent row is absent. */
	private function parentJobStatus( int $parent_job_id ): ?string {
		$parent = $parent_job_id > 0 ? $this->db_jobs->get_job_metadata( $parent_job_id ) : null;
		return is_array( $parent ) ? (string) ( $parent['status'] ?? '' ) : null;
	}

	/**
	 * Fail the open children of a parent this pass just terminalized.
	 *
	 * Child cleanup belongs to the parent's terminalization, so it is never
	 * blocked by the touch cap; touch accounting saturates at the cap. A child
	 * that loses a race here is healed later as an orphan of a terminal parent.
	 *
	 * @return int Children terminalized.
	 */
	private function failChildrenOfTerminalizedParent( int $parent_job_id, string $reason, int &$attempted, int &$touched, int &$target_attempts, int $limit, bool $exact_scope, bool &$exact_target_admitted, int &$mutated ): int {
		$terminalized = count( $this->db_jobs->fail_nonterminal_children( $parent_job_id, $reason ) );
		for ( $index = 0; $index < $terminalized; ++$index ) {
			$this->consumeTouchBudget( $attempted, $touched, $target_attempts, $limit, $exact_scope, $exact_target_admitted, false );
			++$mutated;
		}

		return $terminalized;
	}

	/** Ensure a compound recovery path can finish without touching N+1. */
	private function hasTouchCapacity( int $touched, int $limit, int $required ): bool {
		return $required > 0 && ( $touched + $required ) <= $limit;
	}

	/**
	 * Find orphaned in-progress Data Machine Action Scheduler actions whose job is terminal.
	 *
	 * @param int|null $flow_id Optional flow filter.
	 * @return array<int,array{action_id:int,hook:string,job_id:int,flow_id:int,job_status:string}>
	 */
	private function getTerminalBackedInProgressActions( ?int $flow_id, ?int $job_id_scope = null ): array {
		global $wpdb;

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$claims_table  = $wpdb->prefix . 'actionscheduler_claims';
		$jobs_table    = $wpdb->prefix . 'datamachine_jobs';

		$action_jobs = array();
		foreach ( SchedulerEvidence::hookJobArgs() as $hook => $spec ) {
			if ( ! empty( $spec['positional_only'] ) ) {
				continue;
			}
			$arg_like = '%"' . $wpdb->esc_like( $spec['arg'] ) . '"%';

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are generated from the WP prefix.
			$actions = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT a.action_id, a.hook, a.args
					 FROM {$actions_table} a
					 LEFT JOIN {$claims_table} c ON c.claim_id = a.claim_id
					 WHERE a.hook = %s
					 AND a.status = %s
					 AND a.group_id IN (SELECT group_id FROM {$wpdb->prefix}actionscheduler_groups WHERE slug = %s)
					 AND (a.claim_id = 0 OR c.claim_id IS NULL)
					 AND a.args LIKE %s",
					$hook,
					'in-progress',
					'data-machine',
					$arg_like
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			foreach ( $actions as $action ) {
				$job_id = SchedulerEvidence::extractJobId( (string) ( $action->args ?? '' ), (string) ( $action->hook ?? $hook ) );
				if ( $job_id > 0 ) {
					$action_jobs[ (int) $action->action_id ] = array(
						'hook'   => (string) ( $action->hook ?? $hook ),
						'job_id' => $job_id,
					);
				}
			}
		}

		if ( empty( $action_jobs ) ) {
			return array();
		}

		$job_ids          = array_values( array_unique( array_column( $action_jobs, 'job_id' ) ) );
		$job_placeholders = implode( ',', array_fill( 0, count( $job_ids ), '%d' ) );
		$query_args       = array_merge( array( $jobs_table ), $job_ids );
		$sql              = "SELECT job_id, flow_id, status FROM %i WHERE job_id IN ({$job_placeholders})";
		if ( $flow_id ) {
			$sql         .= ' AND flow_id = %d';
			$query_args[] = $flow_id;
		}
		if ( $job_id_scope ) {
			$sql         .= ' AND job_id = %d';
			$query_args[] = $job_id_scope;
		}

		// The identifier and every generated integer placeholder are prepared at this boundary.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The query contains fixed clauses and generated integer placeholders only.
		$terminal_jobs = $wpdb->get_results( $wpdb->prepare( $sql, ...$query_args ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		if ( empty( $terminal_jobs ) ) {
			return array();
		}

		$jobs_by_id = array();
		foreach ( $terminal_jobs as $job ) {
			if ( ! JobStatus::isStatusFinal( (string) ( $job['status'] ?? '' ) ) ) {
				continue;
			}

			$jobs_by_id[ (int) $job['job_id'] ] = $job;
		}

		$terminal_actions = array();
		foreach ( $action_jobs as $action_id => $action ) {
			$job_id = (int) $action['job_id'];
			if ( ! isset( $jobs_by_id[ $job_id ] ) ) {
				continue;
			}

			$job                = $jobs_by_id[ $job_id ];
			$terminal_actions[] = array(
				'action_id'  => (int) $action_id,
				'hook'       => (string) $action['hook'],
				'job_id'     => (int) $job_id,
				'flow_id'    => (int) $job['flow_id'],
				'job_status' => (string) $job['status'],
			);
		}

		return $terminal_actions;
	}

	/**
	 * Check whether scheduler or child work still owns executable work for a job.
	 *
	 * @param int                  $job_id Job ID.
	 * @param array<string, mixed> $engine_data Job engine data.
	 * @param int                  $timeout_hours Hours before in-progress actions are considered stale.
	 * @return array<string,mixed> Scheduler ownership evidence.
	 */
	private function getActiveSchedulerWork( int $job_id, array $engine_data, int $timeout_hours ): array {
		$evidence = $this->schedulerEvidence();
		if ( ! $evidence->isComplete() ) {
			// Absence of a live action cannot be proven; refuse to infer it.
			return array(
				'owned'             => true,
				'type'              => 'scheduler_evidence_incomplete',
				'action_ids'        => array(),
				'job_ids'           => array(),
				'evidence_complete' => false,
			);
		}

		$action_ids = $this->getActiveStepActionIds( $job_id, $timeout_hours );
		if ( ! empty( $action_ids ) ) {
			return array(
				'owned'      => true,
				'type'       => 'step_action',
				'action_ids' => $action_ids,
				'job_ids'    => array( $job_id ),
			);
		}

		$batch = PathlessBatchRecovery::diagnoseActiveWork( $job_id, $engine_data, $timeout_hours, $evidence );
		if ( ! empty( $batch['owned'] ) ) {
			$type = 'fresh_child_rows';
			if ( empty( $batch['evidence_complete'] ) ) {
				$type = 'child_action_evidence_incomplete';
			} elseif ( ! empty( $batch['chunk_action'] ) ) {
				$type = 'batch_chunk_action';
			} elseif ( ! empty( $batch['child_action_ids'] ) ) {
				$type = 'child_step_action';
			}
			return array(
				'owned'      => true,
				'type'       => $type,
				'action_ids' => array_map( 'intval', $batch['child_action_ids'] ?? array() ),
				'job_ids'    => array_map( 'intval', $batch['active_child_job_ids'] ?? array() ),
				'evidence_complete' => ! empty( $batch['evidence_complete'] ),
			);
		}

		return array(
			'owned'      => false,
			'action_ids' => array(),
			'job_ids'    => array(),
		);
	}

	/**
	 * Check whether Action Scheduler still owns executable step work for a job.
	 *
	 * Pipeline jobs can stay in the `processing` state across multiple scheduled
	 * steps. If a later `datamachine_execute_step` action is still pending or
	 * in-progress, timeout recovery must not mark the job failed just because the
	 * original job row is old.
	 *
	 * @param int $job_id Job ID.
	 * @param int $timeout_hours Hours before in-progress actions are considered stale.
	 * @return array<int,int> Pending or fresh in-progress action IDs.
	 */
	private function getActiveStepActionIds( int $job_id, int $timeout_hours ): array {
		if ( $job_id <= 0 ) {
			return array();
		}

		return $this->schedulerEvidence()->liveActionIds( $job_id, time(), max( 1, $timeout_hours ) * HOUR_IN_SECONDS, SchedulerEvidence::stepHooks() );
	}

	/**
	 * Complete a stale in-progress Action Scheduler action without touching the terminal job.
	 *
	 * @param int    $action_id Action Scheduler action ID.
	 * @param int    $job_id Data Machine job ID.
	 * @param string $job_status Terminal Data Machine job status.
	 * @return bool Whether the Action Scheduler row was reconciled.
	 */
	private function completeTerminalBackedAction( int $action_id, string $hook, int $job_id, string $job_status ): bool {
		global $wpdb;

		$actions_table = $wpdb->prefix . 'actionscheduler_actions';
		$claims_table  = $wpdb->prefix . 'actionscheduler_claims';
		$logs_table    = $wpdb->prefix . 'actionscheduler_logs';
		$now_gmt       = current_time( 'mysql', true );
		$now_local     = current_time( 'mysql', false );

		$result = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i a
				 LEFT JOIN %i c ON c.claim_id = a.claim_id
				 SET a.status = %s,
					 a.claim_id = 0,
					 a.last_attempt_gmt = %s,
					 a.last_attempt_local = %s
				 WHERE a.action_id = %d
					 AND a.hook = %s
					 AND a.status = %s
					 AND (a.claim_id = 0 OR c.claim_id IS NULL)',
				$actions_table,
				$claims_table,
				'complete',
				$now_gmt,
				$now_local,
				$action_id,
				$hook,
				'in-progress'
			)
		);

		if ( false === $result || 0 === (int) $result ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$logs_table,
			array(
				'action_id'      => $action_id,
				'message'        => sprintf(
					'Data Machine reconciled stale in-progress %s action: job %d is already terminal (%s).',
					$hook,
					$job_id,
					$job_status
				),
				'log_date_gmt'   => $now_gmt,
				'log_date_local' => $now_local,
			),
			array( '%d', '%s', '%s', '%s' )
		);

		return true;
	}
}
