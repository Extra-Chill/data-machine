<?php
/**
 * Jobs Database Repository
 *
 * Job lifecycle management with engine data storage. Owns CRUD, status
 * transitions, flow health bookkeeping, and schema migrations for the
 * datamachine_jobs table.
 *
 * Pipeline → Flow architecture implementation.
 *
 * @package    DataMachine
 * @subpackage Core\Database\Jobs
 * @since      0.15.0
 */

namespace DataMachine\Core\Database\Jobs;

use DataMachine\Core\Database\BaseRepository;
use DataMachine\Core\Database\TransactionScope;
use DataMachine\Core\Database\LifecycleStateTransition;
use DataMachine\Core\Database\RunMetadata\RunMetadata;
use DataMachine\Core\DataPacketStore;
use DataMachine\Core\ExecutionQuery;
use DataMachine\Core\ChildJobRecoveryPolicy;
use DataMachine\Core\DirectOperationRecoveryPolicy;
use DataMachine\Core\EngineData;
use DataMachine\Core\Flows\WebhookCredentials;
use DataMachine\Core\JobStatus;
use DataMachine\Core\PendingJobRecoveryPolicy;
use DataMachine\Core\RunMetrics;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Auth\JobAuthority;
use DataMachine\Core\RunLifecycleStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Jobs extends BaseRepository {
	private ?int $engine_data_query_budget = null;

	const TABLE_NAME = 'datamachine_jobs';

	private const TERMINAL_ACCOUNTING_METRICS      = 0;
	private const TERMINAL_ACCOUNTING_CORE         = 1;
	private const TERMINAL_ACCOUNTING_LIFECYCLE    = 2;
	private const TERMINAL_ACCOUNTING_NOTIFY       = 3;
	public const TERMINAL_ACCOUNTING_COMPLETE      = 4;
	private const TERMINAL_PROJECTION_MAX_FAILURES = 5;
	private const RECOVERY_LEASE_TTL               = 300;
	private const IDEMPOTENT_INSERT_MAX_ATTEMPTS   = 3;
	private const IDEMPOTENT_INSERT_RETRY_US       = 10000;
	private const INSERT_FAILURE_LOG_TTL           = 300;

	/** Job currently owning the connection-wide terminal transaction. */
	private static ?int $terminalizing_job = null;
	/** @var array<int,array<int,array{token:string,generation:int,mode:string}>> */
	private static array $recovery_execution_fences = array();

	/** Fence every terminal callback issued while a recovery action executes. */
	public static function begin_recovery_execution_fence( int $job_id, string $token, int $generation ): void {
		if ( 0 < $job_id && '' !== $token && 0 < $generation ) {
			self::$recovery_execution_fences[ $job_id ][] = array(
				'token'      => $token,
				'generation' => $generation,
				'mode'       => 'execution',
			);
		}
	}

	/** Clear only the exact request-local recovery execution fence owner. */
	public static function end_recovery_execution_fence( int $job_id, string $token, int $generation ): void {
		$stack = self::$recovery_execution_fences[ $job_id ] ?? array();
		for ( $index = count( $stack ) - 1; $index >= 0; --$index ) {
			$current = $stack[ $index ];
			if ( $current['generation'] !== $generation || ! hash_equals( $token, $current['token'] ) ) {
				continue;
			}
			unset( $stack[ $index ] );
			break;
		}
		if ( empty( $stack ) ) {
			unset( self::$recovery_execution_fences[ $job_id ] );
		} else {
			self::$recovery_execution_fences[ $job_id ] = array_values( $stack );
		}
	}

	// ---------------------------------------------------------------------
	// CRUD
	// ---------------------------------------------------------------------

	/**
	 * Create a new job record.
	 *
	 * Supports three execution modes:
	 * - Direct execution: pipeline_id='direct', flow_id='direct' (API workflows without saved pipeline/flow)
	 * - Database flow: pipeline_id and flow_id are numeric strings (saved pipelines and flows)
	 * - Standalone: pipeline_id=null, flow_id=null (jobs without pipeline/flow context)
	 *
	 * @param array $job_data Job data with optional pipeline_id and flow_id
	 * @return int|false Job ID on success, false on failure
	 */
	public function create_job( array $job_data ): int|false {
		$prepared = $this->prepare_job_insert( $job_data );
		if ( false === $prepared ) {
			return false;
		}

		$inserted = $this->insert_prepared_job( $prepared );

		if ( false === $inserted ) {
			do_action(
				'datamachine_log',
				'error',
				'Failed to insert job',
				array(
					'pipeline_id' => $prepared['pipeline_id'],
					'flow_id'     => $prepared['flow_id'],
					'db_error'    => $this->wpdb->last_error,
				)
			);
			return false;
		}

		$job_id = (int) $this->wpdb->insert_id;
		( new RunLifecycleStore( $this ) )->mark_job_created(
			$job_id,
			array(
				'run_type' => $prepared['data']['source'] ?? 'job',
			)
		);

		return $job_id;
	}

	/**
	 * Create a job once for a deterministic idempotency key, or return the existing job.
	 *
	 * @param array $job_data Job data. Requires a non-empty idempotency_key.
	 * @return array{job_id:int,created:bool,already_exists:bool,job:?array}|false Result on success, false on invalid input or insert failure.
	 */
	public function create_or_get_job( array $job_data ): array|false {
		$idempotency_key = $this->normalize_idempotency_key( $job_data['idempotency_key'] ?? '' );
		if ( '' === $idempotency_key ) {
			do_action(
				'datamachine_log',
				'error',
				'Invalid job data: create_or_get_job requires idempotency_key'
			);
			return false;
		}

		$existing = $this->get_job_by_idempotency_key( $idempotency_key );
		if ( null !== $existing ) {
			return array(
				'job_id'         => (int) $existing['job_id'],
				'created'        => false,
				'already_exists' => true,
				'job'            => $existing,
			);
		}

		$job_data['idempotency_key'] = $idempotency_key;
		$prepared                    = $this->prepare_job_insert( $job_data );
		if ( false === $prepared ) {
			return false;
		}

		$db_error = '';
		$attempts = 0;
		while ( $attempts < self::IDEMPOTENT_INSERT_MAX_ATTEMPTS ) {
			++$attempts;
			$inserted = $this->insert_prepared_job( $prepared );
			if ( false !== $inserted ) {
				break;
			}

			// Preserve the write error before the recovery read resets wpdb::last_error.
			$db_error = (string) $this->wpdb->last_error;
			$existing = $this->get_job_by_idempotency_key( $idempotency_key );
			if ( null !== $existing ) {
				return $this->existing_idempotent_job_result( $existing );
			}

			if ( $this->is_duplicate_database_error( $db_error ) ) {
				$existing = $this->wait_for_idempotent_race_winner( $idempotency_key );
				if ( null !== $existing ) {
					return $this->existing_idempotent_job_result( $existing );
				}
				break;
			}

			if ( ! $this->is_retryable_database_error( $db_error ) || $attempts >= self::IDEMPOTENT_INSERT_MAX_ATTEMPTS ) {
				break;
			}
			usleep( self::IDEMPOTENT_INSERT_RETRY_US * $attempts );
		}

		if ( false === $inserted ) {
			$this->report_idempotent_insert_failure( $prepared, $idempotency_key, $db_error, $attempts );
			return false;
		}

		$job_id = (int) $this->wpdb->insert_id;
		( new RunLifecycleStore( $this ) )->mark_job_created(
			$job_id,
			array(
				'run_type' => $prepared['data']['source'] ?? 'job',
			)
		);

		return array(
			'job_id'         => $job_id,
			'created'        => true,
			'already_exists' => false,
			'job'            => $this->get_job( $job_id ),
		);
	}

	/**
	 * Fetch a job by idempotency key.
	 *
	 * @param string $idempotency_key Job idempotency key.
	 * @return array|null Job row, or null when not found.
	 */
	public function get_job_by_idempotency_key( string $idempotency_key ): ?array {
		$idempotency_key = $this->normalize_idempotency_key( $idempotency_key );
		if ( '' === $idempotency_key ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$job = $this->wpdb->get_row( $this->wpdb->prepare( 'SELECT * FROM %i WHERE idempotency_key = %s LIMIT 1', $this->table_name, $idempotency_key ), ARRAY_A );

		$job = $this->decode_job_json( $job );

		return $job ? $job : null;
	}

	/** Fetch a job by the hash of its public operation receipt. */
	public function get_job_by_operation_ref_hash( string $operation_ref_hash ): ?array {
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $operation_ref_hash ) ) {
			return null;
		}

		// phpcs:disable WordPress.DB.PreparedSQL -- The nested prepare binds the plugin table identifier and receipt hash.
		$job = $this->wpdb->get_row( $this->wpdb->prepare( 'SELECT * FROM %i WHERE operation_ref_hash = %s LIMIT 1', $this->table_name, $operation_ref_hash ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL
		$job = $this->decode_job_json( $job );
		return $job ? $job : null;
	}

	/**
	 * Prepare sanitized insert data shared by create_job() and create_or_get_job().
	 *
	 * @param array $job_data Raw job data.
	 * @return array{data:array,format:array,pipeline_id:mixed,flow_id:mixed}|false Prepared insert data, or false when invalid.
	 */
	private function prepare_job_insert( array $job_data ): array|false {
		try {
			$authority = $this->authority_for_new_job( $job_data );
		} catch ( \RuntimeException $e ) {
			do_action( 'datamachine_log', 'error', 'Job not created: execution authority could not be resolved', array( 'error' => $e->getMessage() ) );
			return false;
		}

		$pipeline_id = $job_data['pipeline_id'] ?? null;
		$flow_id     = $job_data['flow_id'] ?? null;

		// Direct execution: both must be explicitly 'direct'.
		$is_direct_execution = ( 'direct' === $pipeline_id && 'direct' === $flow_id );

		// Database flow: both must be valid numeric IDs > 0.
		$is_database_flow = ( is_numeric( $pipeline_id ) && (int) $pipeline_id > 0 && is_numeric( $flow_id ) && (int) $flow_id > 0 );

		// No pipeline/flow context: both are null.
		$is_contextless = ( null === $pipeline_id && null === $flow_id );

		if ( ! $is_direct_execution && ! $is_database_flow && ! $is_contextless ) {
			do_action(
				'datamachine_log',
				'error',
				'Invalid job data: must provide both IDs as "direct", both as valid numeric IDs, or both as null',
				array(
					'pipeline_id' => $pipeline_id,
					'flow_id'     => $flow_id,
				)
			);
			return false;
		}

		// Normalize to string for database storage (null stays null when no context).
		if ( $is_database_flow ) {
			$pipeline_id = (string) absint( $pipeline_id );
			$flow_id     = (string) absint( $flow_id );
		}
		// Direct and contextless keep their values ('direct' or null).

		// Sanitize source — accept any string, don't gatekeep values.
		$default_source = $is_contextless ? 'direct' : ( $is_direct_execution ? 'direct' : 'pipeline' );
		$source         = sanitize_key( $job_data['source'] ?? $default_source );

		$label = isset( $job_data['label'] ) ? mb_substr( sanitize_text_field( $job_data['label'] ), 0, 255, 'UTF-8' ) : null;

		$parent_job_id = isset( $job_data['parent_job_id'] ) ? absint( $job_data['parent_job_id'] ) : 0;
		$user_id       = isset( $job_data['user_id'] ) ? absint( $job_data['user_id'] ) : 0;
		$agent_id      = isset( $job_data['agent_id'] ) ? absint( $job_data['agent_id'] ) : null;

		$data = array(
			'user_id' => $user_id,
			'source'  => $source,
			'label'   => $label,
			'status'  => 'pending',
		);

		$format = array( '%d', '%s', '%s', '%s' );

		if ( null !== $agent_id && $agent_id > 0 ) {
			$data['agent_id'] = $agent_id;
			$format[]         = '%d';
		}

		// Only include pipeline_id/flow_id when they have values (NULL omission lets DB default apply).
		if ( ! $is_contextless ) {
			$data['pipeline_id'] = $pipeline_id;
			$data['flow_id']     = $flow_id;
			$format[]            = '%s';
			$format[]            = '%s';
		}

		if ( $parent_job_id > 0 ) {
			$data['parent_job_id'] = $parent_job_id;
			$format[]              = '%d';
		}

		$idempotency_key = $this->normalize_idempotency_key( $job_data['idempotency_key'] ?? '' );
		if ( '' !== $idempotency_key ) {
			$data['idempotency_key'] = $idempotency_key;
			$format[]                = '%s';
		}

		if ( isset( $job_data['engine_data'] ) && is_array( $job_data['engine_data'] ) ) {
			$encoded_engine_data = wp_json_encode( WebhookCredentials::strip_from_job( $job_data['engine_data'] ) );
			if ( false === $encoded_engine_data ) {
				return false;
			}

			$data['engine_data'] = $encoded_engine_data;
			$format[]            = '%s';
		}

		if ( isset( $job_data['operation_envelope'] ) && is_array( $job_data['operation_envelope'] ) ) {
			$encoded_envelope = wp_json_encode( $job_data['operation_envelope'] );
			if ( false === $encoded_envelope ) {
				return false;
			}
			$data['operation_envelope'] = $encoded_envelope;
			$format[]                   = '%s';
		}

		// Written only when something narrows the job, and never taken from
		// $job_data, so callers cannot supply their own value.
		if ( null !== $authority ) {
			$encoded_authority = wp_json_encode( $authority );
			if ( false === $encoded_authority ) {
				return false;
			}
			$data['execution_authority'] = $encoded_authority;
			$format[]                    = '%s';
		}

		foreach ( array( 'request_fingerprint', 'operation_state', 'operation_step_id', 'operation_ref_hash' ) as $operation_field ) {
			if ( isset( $job_data[ $operation_field ] ) && is_scalar( $job_data[ $operation_field ] ) ) {
				$data[ $operation_field ] = sanitize_text_field( (string) $job_data[ $operation_field ] );
				$format[]                 = '%s';
			}
		}

		return array(
			'data'        => $data,
			'format'      => $format,
			'pipeline_id' => $pipeline_id,
			'flow_id'     => $flow_id,
		);
	}

	/**
	 * Resolve the authority a new job must keep.
	 *
	 * Combines the calling context, the parent job, and the job whose work is
	 * creating this one. Registered delegated operations run as their own frozen
	 * execution owner and opt out with `inherit_authority` => false.
	 *
	 * @param array $job_data Raw job data.
	 * @return array|null
	 */
	private function authority_for_new_job( array $job_data ): ?array {
		if ( false === ( $job_data['inherit_authority'] ?? true ) ) {
			return null;
		}

		$authorities = array( PermissionHelper::current_job_authority() );
		$source_ids  = array( absint( $job_data['parent_job_id'] ?? 0 ), JobAuthority::running_job_id() );
		foreach ( array_unique( array_filter( $source_ids ) ) as $source_id ) {
			$authorities[] = $this->get_execution_authority( $source_id );
		}

		return JobAuthority::intersect( ...$authorities );
	}

	/**
	 * Read the authority stored on a job.
	 *
	 * Jobs created before authority was recorded have none and run unrestricted.
	 *
	 * @param int $job_id Job ID.
	 * @return array|null Normalized authority, or null when nothing narrows the job.
	 * @throws \RuntimeException When the stored value cannot be read.
	 */
	public function get_execution_authority( int $job_id ): ?array {
		if ( $job_id <= 0 ) {
			return null;
		}

		// phpcs:disable WordPress.DB.PreparedSQL -- The nested prepare binds the plugin table identifier and job ID.
		$row = $this->wpdb->get_row( $this->wpdb->prepare( 'SELECT execution_authority FROM %i WHERE job_id = %d', $this->table_name, $job_id ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL

		if ( null === $row && '' !== (string) $this->wpdb->last_error ) {
			// Before the column exists no job can carry an authority.
			if ( preg_match( '/unknown column|no such column/i', (string) $this->wpdb->last_error ) ) {
				return null;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception, logged only.
			throw new \RuntimeException( sprintf( 'Could not read execution authority for job %d.', $job_id ) );
		}

		return JobAuthority::normalize( $row['execution_authority'] ?? null );
	}

	/**
	 * Narrow a pre-created job to the calling context before it runs.
	 *
	 * @param int $job_id Job ID.
	 * @return bool False when the narrowed authority could not be stored.
	 */
	public function narrow_execution_authority( int $job_id ): bool {
		$current = PermissionHelper::current_job_authority();
		if ( null === $current ) {
			return true;
		}

		try {
			$authority = JobAuthority::intersect( $this->get_execution_authority( $job_id ), $current );
		} catch ( \RuntimeException $e ) {
			return false;
		}

		return false !== $this->wpdb->update(
			$this->table_name,
			array( 'execution_authority' => wp_json_encode( $authority ) ),
			array( 'job_id' => $job_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Claim responsibility for durably enqueueing a job operation.
	 *
	 * Failed/preparing operations are immediately reclaimable. An enqueuing
	 * claim becomes reclaimable after the lease to recover a crashed submitter.
	 *
	 * @param int $job_id        Job ID.
	 * @param int $lease_seconds Claim lease in seconds.
	 * @return array{token:string,generation:int}|false Claim details, or false when another generation owns it.
	 */
	public function claim_operation_enqueue( int $job_id, int $lease_seconds = 30 ): array|false {
		if ( $job_id <= 0 ) {
			return false;
		}

		$lease_cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $lease_seconds ) );
		$claimed_at   = gmdate( 'Y-m-d H:i:s' );
		$claim_token  = bin2hex( random_bytes( 16 ) );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The nested prepare binds the plugin table identifier and every scalar value.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- The nested prepare binds the plugin table identifier and every scalar value.
		$updated = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE %i SET operation_state = 'enqueuing', operation_claimed_at = %s, operation_claim_token = %s, operation_generation = COALESCE(operation_generation, 0) + 1 WHERE job_id = %d AND (operation_state IN ('preparing', 'enqueue_failed') OR (operation_state = 'enqueuing' AND (operation_claimed_at IS NULL OR operation_claimed_at < %s)))",
				$this->table_name,
				$claimed_at,
				$claim_token,
				$job_id,
				$lease_cutoff
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		if ( 1 !== (int) $updated ) {
			return false;
		}

		$job = $this->get_job_metadata( $job_id );
		if ( ! is_array( $job ) || ! hash_equals( $claim_token, (string) ( $job['operation_claim_token'] ?? '' ) ) ) {
			return false;
		}

		return array(
			'token'      => $claim_token,
			'generation' => (int) ( $job['operation_generation'] ?? 0 ),
		);
	}

	/**
	 * Check whether an enqueue claim still owns the active generation.
	 */
	public function owns_operation_enqueue_claim( int $job_id, string $token, int $generation ): bool {
		$job = $this->get_job_metadata( $job_id );

		return is_array( $job )
			&& 'enqueuing' === ( $job['operation_state'] ?? '' )
			&& (int) ( $job['operation_generation'] ?? 0 ) === $generation
			&& '' !== $token
			&& hash_equals( $token, (string) ( $job['operation_claim_token'] ?? '' ) );
	}

	/**
	 * Make an enqueued-but-unowned pending operation reclaimable.
	 *
	 * @param int $job_id Job ID.
	 * @return bool Whether the operation was reset.
	 */
	public function reclaim_missing_operation_action( int $job_id ): bool {
		if ( $job_id <= 0 ) {
			return false;
		}

		// phpcs:disable WordPress.DB.PreparedSQL -- The nested prepare binds the plugin table identifier and job ID.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE %i SET operation_state = 'enqueue_failed', operation_action_id = NULL WHERE job_id = %d AND status = 'pending' AND operation_state = 'enqueued'",
				$this->table_name,
				$job_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		return 1 === (int) $updated;
	}

	/**
	 * Record the durable enqueue outcome for an operation.
	 *
	 * @param int    $job_id   Job ID.
	 * @param string $state    enqueued or enqueue_failed.
	 * @param int    $action_id  Action Scheduler action ID when available.
	 * @param string $token      Active claim token.
	 * @param int    $generation Active claim generation.
	 * @return bool
	 */
	public function finish_operation_enqueue( int $job_id, string $state, int $action_id, string $token, int $generation ): bool {
		if ( $job_id <= 0 || '' === $token || $generation <= 0 || ! in_array( $state, array( 'enqueued', 'enqueue_failed' ), true ) ) {
			return false;
		}

		// phpcs:disable WordPress.DB.PreparedSQL -- The nested prepare binds the plugin table identifier and every scalar value.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $this->wpdb->query(
			$this->wpdb->prepare(
				'UPDATE %i SET operation_state = %s, operation_claimed_at = NULL, operation_action_id = %d WHERE job_id = %d AND operation_state = %s AND operation_generation = %d AND operation_claim_token = %s',
				$this->table_name,
				$state,
				max( 0, $action_id ),
				$job_id,
				'enqueuing',
				$generation,
				$token
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		return 1 === (int) $updated;
	}

	/**
	 * Replace a missing direct-operation action while the recorded generation owns the locked row.
	 *
	 * @param callable(int,string):int $schedule Scheduler callback receiving the new generation and token.
	 * @return array{success:bool,action_id:int,generation:int,token:string,reason:string}
	 */
	public function commit_missing_direct_operation_requeue( int $job_id, int $action_id, int $generation, string $token, string $trigger, callable $schedule ): array {
		$result = array(
			'success'    => false,
			'action_id'  => 0,
			'generation' => 0,
			'token'      => '',
			'reason'     => 'operation_not_owned',
		);
		if ( $job_id <= 0 || $action_id <= 0 || $generation <= 0 || '' === $token ) {
			return $result;
		}

		$scope = TransactionScope::begin( $this->wpdb );
		if ( null === $scope ) {
			$result['reason'] = 'transaction_start_failed';
			return $result;
		}

		$job = $this->get_job_for_update( $job_id );
		if ( ! $this->missing_direct_operation_owner_matches( $job, $action_id, $generation, $token ) || ! empty( $job['operation_effects_begun_at'] ) ) {
			$scope->rollback();
			$result['reason'] = ! empty( $job['operation_effects_begun_at'] ) ? 'operation_effects_begun' : 'operation_not_owned';
			return $result;
		}

		$new_generation = $generation + 1;
		$new_token      = bin2hex( random_bytes( 16 ) );
		try {
			$new_action_id = (int) $schedule( $new_generation, $new_token );
		} catch ( \Throwable ) {
			$scope->rollback();
			$result['reason'] = 'scheduler_exception';
			return $result;
		}
		if ( $new_action_id <= 0 ) {
			$scope->rollback();
			$result['reason'] = 'schedule_failed';
			return $result;
		}
		if ( ! DirectOperationRecoveryPolicy::recordedActionExists( $new_action_id ) ) {
			$scope->rollback();
			$result['reason'] = 'action_receipt_missing';
			return $result;
		}
		$engine = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
		unset( $engine['job_status_reason'] );
		$engine['direct_operation_recovery']   = array(
			'schema'                        => 'datamachine.direct-operation-recovery.v1',
			'state'                         => 'requeued',
			'trigger'                       => sanitize_key( $trigger ),
			'missing_action_id'             => $action_id,
			'previous_operation_generation' => $generation,
			'action_id'                     => $new_action_id,
			'operation_generation'          => $new_generation,
			'recovered_at'                  => gmdate( 'c' ),
		);
		$run_lifecycle                         = is_array( $engine[ RunLifecycleStore::META_KEY ] ?? null ) ? $engine[ RunLifecycleStore::META_KEY ] : array();
		$run_lifecycle['updated_at']           = current_time( 'mysql', true );
		$engine[ RunLifecycleStore::META_KEY ] = $run_lifecycle;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $this->wpdb->update(
			$this->table_name,
			array(
				'status'                => JobStatus::PENDING,
				'status_reason'         => null,
				'operation_state'       => 'enqueued',
				'operation_claimed_at'  => null,
				'operation_claim_token' => $new_token,
				'operation_generation'  => $new_generation,
				'operation_action_id'   => $new_action_id,
				'engine_data'           => wp_json_encode( $engine ),
			),
			array(
				'job_id' => $job_id,
				'status' => JobStatus::PROCESSING,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' ),
			array( '%d', '%s' )
		);
		if ( 1 !== (int) $updated || ! $scope->commit() ) {
			$scope->rollback();
			$result['reason'] = 'receipt_commit_failed';
			return $result;
		}

		return array(
			'success'    => true,
			'action_id'  => $new_action_id,
			'generation' => $new_generation,
			'token'      => $new_token,
			'reason'     => 'requeued',
		);
	}

	/**
	 * Reopen a failed job for an explicit retry.
	 *
	 * @param int $job_id Job ID.
	 * @return bool Whether the failed row was reopened.
	 */
	public function reopen_failed_job( int $job_id ): bool {
		if ( $job_id <= 0 ) {
			return false;
		}

		// phpcs:disable WordPress.DB.PreparedSQL -- The nested prepare binds the plugin table identifier, job ID, and status.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE %i SET status = 'pending', status_reason = NULL, completed_at = NULL, terminal_accounting_state = NULL, terminal_accounting_owner = NULL, terminal_accounting_claimed_at = NULL, terminal_accounting_processed_count = 0, terminal_accounting_projection_failures = 0, operation_state = 'preparing', operation_claimed_at = NULL, operation_claim_token = NULL, operation_action_id = NULL WHERE job_id = %d AND status = %s",
				$this->table_name,
				$job_id,
				JobStatus::FAILED
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		if ( 1 !== (int) $updated ) {
			return false;
		}
		EngineData::mutate(
			$job_id,
			static function ( array $engine ): array {
				unset( $engine['job_status_reason'] );
				return $engine;
			},
			'job_reopened'
		);
		return true;
	}

	/** Mark that a direct operation may have entered owner-controlled effects. */
	public function mark_operation_effects_begun( int $job_id, int $generation, string $token ): bool {
		if ( 0 >= $job_id || 0 >= $generation || '' === $token ) {
			return false;
		}
		// phpcs:disable WordPress.DB.PreparedSQL -- The nested prepare binds the plugin table identifier and every scalar value.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE %i SET operation_effects_begun_at = COALESCE(operation_effects_begun_at, %s) WHERE job_id = %d AND flow_id = 'direct' AND operation_generation = %d AND operation_claim_token = %s AND operation_state = 'enqueued' AND completed_at IS NULL",
				$this->table_name,
				current_time( 'mysql', true ),
				$job_id,
				$generation,
				$token
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL
		if ( 1 === (int) $updated ) {
			return true;
		}
		$job = false !== $updated ? $this->get_job_metadata( $job_id ) : null;
		return is_array( $job )
			&& 'enqueued' === (string) ( $job['operation_state'] ?? '' )
			&& (int) ( $job['operation_generation'] ?? 0 ) === $generation
			&& hash_equals( $token, (string) ( $job['operation_claim_token'] ?? '' ) )
			&& ! empty( $job['operation_effects_begun_at'] )
			&& empty( $job['completed_at'] );
	}

	/** Persist the bounded delegated reconciliation envelope. */
	public function store_operation_envelope( int $job_id, array $envelope ): bool {
		$encoded = wp_json_encode( $envelope );
		if ( $job_id <= 0 || ! is_string( $encoded ) || strlen( $encoded ) > 262144 ) {
			return false;
		}
		return false !== $this->wpdb->update( $this->table_name, array( 'operation_envelope' => $encoded ), array( 'job_id' => $job_id ), array( '%s' ), array( '%d' ) );
	}

	/**
	 * Insert prepared job data.
	 *
	 * @param array{data:array,format:array} $prepared Prepared insert data.
	 * @return int|false Number of rows inserted, or false on failure.
	 */
	private function insert_prepared_job( array $prepared ): int|false {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return $this->wpdb->insert( $this->table_name, $prepared['data'], $prepared['format'] );
	}

	/**
	 * Build the canonical response for a competing idempotent insert winner.
	 *
	 * @return array{job_id: int, created: bool, already_exists: bool, job: array}
	 */
	private function existing_idempotent_job_result( array $existing ): array {
		return array(
			'job_id'         => (int) $existing['job_id'],
			'created'        => false,
			'already_exists' => true,
			'job'            => $existing,
		);
	}

	/** Give a committed duplicate-race winner a bounded visibility window. */
	private function wait_for_idempotent_race_winner( string $idempotency_key ): ?array {
		for ( $attempt = 1; $attempt < self::IDEMPOTENT_INSERT_MAX_ATTEMPTS; ++$attempt ) {
			usleep( self::IDEMPOTENT_INSERT_RETRY_US * $attempt );
			$existing = $this->get_job_by_idempotency_key( $idempotency_key );
			if ( null !== $existing ) {
				return $existing;
			}
		}

		return null;
	}

	/** Whether an insert error proves another writer won the unique-key race. */
	private function is_duplicate_database_error( string $db_error ): bool {
		return str_contains( $db_error, '1062' ) || false !== stripos( $db_error, 'Duplicate entry' );
	}

	/** Retry only bounded transaction-contention failures. */
	private function is_retryable_database_error( string $db_error ): bool {
		return str_contains( $db_error, '1205' )
			|| str_contains( $db_error, '1213' )
			|| false !== stripos( $db_error, 'Lock wait timeout' )
			|| false !== stripos( $db_error, 'Deadlock found' );
	}

	/** Emit safe, rate-limited diagnostics while keeping a per-failure signal. */
	private function report_idempotent_insert_failure( array $prepared, string $idempotency_key, string $db_error, int $attempts ): void {
		$error_type = $this->is_duplicate_database_error( $db_error ) ? 'duplicate_without_winner' : ( $this->is_retryable_database_error( $db_error ) ? 'contention_exhausted' : 'non_retryable' );
		$key_type   = str_contains( $idempotency_key, ':' ) ? explode( ':', $idempotency_key, 2 )[0] : 'untyped';
		$context    = array(
			'pipeline_id'          => $prepared['pipeline_id'],
			'flow_id'              => $prepared['flow_id'],
			'idempotency_key_type' => sanitize_key( $key_type ),
			'idempotency_key_hash' => hash( 'sha256', $idempotency_key ),
			'db_error'             => mb_substr( sanitize_text_field( $db_error ), 0, 500, 'UTF-8' ),
			'error_type'           => $error_type,
			'attempts'             => $attempts,
			'log_throttle_seconds' => self::INSERT_FAILURE_LOG_TTL,
		);

		$throttle_key = 'insert_failure_' . hash( 'sha256', $error_type . '|' . $prepared['pipeline_id'] . '|' . $prepared['flow_id'] . '|' . $idempotency_key );
		if ( wp_cache_add( $throttle_key, 1, 'datamachine_job_insert_failures', self::INSERT_FAILURE_LOG_TTL ) ) {
			do_action( 'datamachine_log', 'error', 'Failed to insert idempotent job', $context );
		}
	}

	/**
	 * Normalize a job idempotency key for storage and lookup.
	 *
	 * @param mixed $idempotency_key Raw idempotency key.
	 * @return string Normalized idempotency key, or empty string.
	 */
	private function normalize_idempotency_key( mixed $idempotency_key ): string {
		if ( ! is_scalar( $idempotency_key ) ) {
			return '';
		}

		return substr( sanitize_text_field( (string) $idempotency_key ), 0, 191 );
	}

	public function get_job( int $job_id ): ?array {
		if ( empty( $job_id ) ) {
			return null;
		}

		// phpcs:disable WordPress.DB.PreparedSQL -- The nested prepare binds the plugin table identifier and job ID.
		$job = $this->wpdb->get_row( $this->wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d', $this->table_name, $job_id ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL

		$job = $this->decode_job_json( $job );

		return $job;
	}

	/** Fetch job metadata without selecting or decoding JSON envelopes. */
	public function get_job_metadata( int $job_id ): ?array {
		if ( empty( $job_id ) ) {
			return null;
		}

		$fields = 'job_id, user_id, agent_id, pipeline_id, flow_id, parent_job_id, source, label, status, status_reason, created_at, completed_at, handler_slug, terminal_accounting_state, terminal_accounting_owner, terminal_accounting_claimed_at, terminal_accounting_processed_count, operation_state, operation_action_id, operation_claimed_at, operation_claim_token, operation_generation, operation_effects_begun_at, operation_step_id, operation_ref_hash, request_fingerprint';
		// phpcs:disable WordPress.DB.PreparedSQL -- The nested prepare binds the plugin table identifier and job ID.
		$job = $this->wpdb->get_row( $this->wpdb->prepare( "SELECT {$fields} FROM %i WHERE job_id = %d", $this->table_name, $job_id ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL

		return is_array( $job ) ? $job : null;
	}

	/** Decode JSON-backed columns returned by direct row reads. */
	private function decode_job_json( $job ) {
		if ( ! is_array( $job ) ) {
			return $job;
		}
		foreach ( array( 'engine_data', 'operation_envelope' ) as $column ) {
			if ( isset( $job[ $column ] ) && is_string( $job[ $column ] ) ) {
				$decoded = json_decode( $job[ $column ], true );
				if ( JSON_ERROR_NONE === json_last_error() ) {
					$job[ $column ] = 'engine_data' === $column && is_array( $decoded ) ? WebhookCredentials::strip_from_job( $decoded ) : $decoded;
				} elseif ( 'engine_data' === $column ) {
					$job[ $column ] = array();
				}
			}
		}
		return $job;
	}

	/**
	 * Get jobs count with optional filtering.
	 *
	 * @param array $args          Filter arguments:
	 *                    - flow_id: Filter by flow ID or 'direct' (optional)
	 *                    - pipeline_id: Filter by pipeline ID or 'direct' (optional)
	 *                    - status: Filter by status (optional)
	 * @param bool  $fail_on_error Throw when the database query fails.
	 * @return int Total count
	 */
	public function get_jobs_count( array $args = array(), bool $fail_on_error = false ): int {
		$where_clauses = array();
		$where_values  = array();

		if ( ! empty( $args['flow_id'] ) ) {
			$where_clauses[] = 'flow_id = %s';
			$where_values[]  = (string) $args['flow_id'];
		}

		if ( ! empty( $args['pipeline_id'] ) ) {
			$where_clauses[] = 'pipeline_id = %s';
			$where_values[]  = (string) $args['pipeline_id'];
		}

		if ( ! empty( $args['status'] ) ) {
			$this->append_status_filter( $where_clauses, $where_values, 'status', (string) $args['status'] );
		}

		if ( ! empty( $args['source'] ) ) {
			$where_clauses[] = 'source = %s';
			$where_values[]  = sanitize_text_field( $args['source'] );
		}

		if ( ! empty( $args['handler'] ) ) {
			$handler = sanitize_key( (string) $args['handler'] );
			if ( '' !== $handler ) {
				// Match the promoted handler_slug column so filtering survives
				// engine_data being shed from terminal jobs by retention.
				$where_clauses[] = 'handler_slug = %s';
				$where_values[]  = $handler;
			}
		}

		if ( isset( $args['user_id'] ) ) {
			$where_clauses[] = 'user_id = %d';
			$where_values[]  = absint( $args['user_id'] );
		}

		if ( isset( $args['agent_id'] ) ) {
			$where_clauses[] = 'agent_id = %d';
			$where_values[]  = absint( $args['agent_id'] );
		}

		if ( ! empty( $args['since'] ) ) {
			$where_clauses[] = 'created_at >= %s';
			$where_values[]  = sanitize_text_field( $args['since'] );
		}

		if ( isset( $args['parent_job_id'] ) ) {
			$where_clauses[] = 'parent_job_id = %d';
			$where_values[]  = absint( $args['parent_job_id'] );
		}

		if ( ! empty( $args['hide_children'] ) ) {
			$where_clauses[] = '(parent_job_id IS NULL OR parent_job_id = 0)';
		}

		$where_sql = '';
		if ( ! empty( $where_clauses ) ) {
			$where_sql = 'WHERE ' . implode( ' AND ', $where_clauses );
		}

		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- Dynamic clauses are fixed repository fragments; every value is passed to prepare().
		$count = $this->wpdb->get_var( $this->wpdb->prepare(
			"SELECT COUNT(job_id) FROM %i {$where_sql}",
			array_merge( array( $this->table_name ), $where_values )
		) );
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders

		// phpcs:disable WordPress.DB.PreparedSQL -- The query variable is fully prepared immediately above.
		// phpcs:enable WordPress.DB.PreparedSQL
		if ( null === $count && $fail_on_error ) {
			$error = (string) $this->wpdb->last_error;
			throw new \RuntimeException( '' !== $error ? 'Unable to count jobs: ' . esc_html( $error ) : 'Unable to count jobs: database query returned no result.' );
		}

		return (int) $count;
	}

	/**
	 * Count in-flight (non-terminal) jobs.
	 *
	 * "In-flight" means a job that Action Scheduler is still fanning out work
	 * for: pending (admitted, first step not yet scheduled) or processing
	 * (executing steps). This is the load the scheduler must throttle against
	 * — every in-flight job spawns a chain of `datamachine_execute_step`
	 * actions, so admitting an unbounded number of them is what bloats the
	 * Action Scheduler tables and deadlocks the claim query.
	 *
	 * Deliberately a single cheap COUNT over an indexed status column — it
	 * never hydrates or decodes the heavy engine_data blob.
	 *
	 * @return int Number of pending + processing jobs.
	 */
	public function count_active_jobs(): int {
		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- The fixed query uses typed placeholders for every identifier and value.
		$query = $this->wpdb->prepare(
			'SELECT COUNT(job_id) FROM %i WHERE status IN (%s, %s)',
			$this->table_name,
			'pending',
			'processing'
		);
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders

		// phpcs:disable WordPress.DB.PreparedSQL -- The query variable is fully prepared immediately above.
		$count = $this->wpdb->get_var( $query );
		// phpcs:enable WordPress.DB.PreparedSQL
		return (int) $count;
	}

	/** Count terminal jobs whose durable post-commit accounting is incomplete. */
	public function count_incomplete_terminal_accounting( array $args = array() ): int {
		$where_parts  = $this->build_jobs_summary_where( $args, 'j' );
		$where_sql    = '' === $where_parts['sql'] ? 'WHERE' : $where_parts['sql'] . ' AND';
		$where_values = $where_parts['values'];
		$query_args   = array_merge( array( $this->table_name ), $where_values, array( self::TERMINAL_ACCOUNTING_COMPLETE ) );
		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- The repository builds the WHERE fragment from fixed clauses and passes every value through prepare().
		$count = $this->wpdb->get_var( $this->wpdb->prepare(
			"SELECT COUNT(j.job_id) FROM %i j {$where_sql} j.terminal_accounting_state IS NOT NULL AND j.terminal_accounting_state < %d",
			...$query_args
		) );
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders

		// phpcs:disable WordPress.DB.PreparedSQL -- The dynamic WHERE query is fully prepared immediately above.
		// phpcs:enable WordPress.DB.PreparedSQL
		return (int) $count;
	}

	/**
	 * Get replay candidates, excluding receipts with exhausted projection retries.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function get_incomplete_terminal_accounting( int $limit = 100 ): array {
		$limit = max( 1, min( 5000, $limit ) );
		$query = $this->wpdb->prepare(
			'SELECT job_id, status, completed_at, terminal_accounting_state, terminal_accounting_owner, terminal_accounting_claimed_at, terminal_accounting_processed_count FROM %i WHERE terminal_accounting_state IS NOT NULL AND terminal_accounting_state < %d AND terminal_accounting_projection_failures < %d ORDER BY job_id ASC LIMIT %d',
			$this->table_name,
			self::TERMINAL_ACCOUNTING_COMPLETE,
			self::TERMINAL_PROJECTION_MAX_FAILURES,
			$limit
		);

		// phpcs:disable WordPress.DB.PreparedSQL -- The query variable is fully prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * List lightweight job rows created on a calendar day, ownership-scoped.
	 *
	 * Backs the daily-memory activity context (#3487). The day window is a
	 * range predicate over created_at ([midnight, next midnight)) so the
	 * query stays index-friendly instead of wrapping the column in DATE().
	 *
	 * Scope semantics match the repository's ownership-filter idiom: an
	 * absent scope key narrows nothing. Passing both `user_id` and
	 * `agent_id` reads exactly one execution principal's jobs; passing only
	 * one key is a deliberately authorized aggregate along that dimension;
	 * passing neither is the site-wide day aggregate. Principal-bound
	 * callers (ordinary daily-memory compaction) must pass both keys so the
	 * breadth is an explicit authority choice, never an accident of
	 * omitted predicates.
	 *
	 * @param string $date  Date string in `Y-m-d` format (UTC).
	 * @param array  $scope Optional ownership scope: `user_id`, `agent_id`.
	 * @return array<int, array<string, mixed>> Job rows ordered by job_id.
	 * @since next
	 */
	public function get_jobs_for_day( string $date, array $scope = array() ): array {
		$next_day = strtotime( $date . ' +1 day UTC' );
		if ( false === $next_day ) {
			return array();
		}

		$where        = array(
			'created_at >= %s',
			'created_at < %s',
		);
		$where_values = array(
			$date . ' 00:00:00',
			gmdate( 'Y-m-d H:i:s', $next_day ),
		);

		if ( isset( $scope['user_id'] ) ) {
			$where[]        = 'user_id = %d';
			$where_values[] = absint( $scope['user_id'] );
		}

		if ( isset( $scope['agent_id'] ) ) {
			$where[]        = 'agent_id = %d';
			$where_values[] = absint( $scope['agent_id'] );
		}

		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- Fixed predicate fragments; every value is passed through prepare().
		$rows = $this->wpdb->get_results( $this->wpdb->prepare(
			'SELECT job_id, user_id, agent_id, pipeline_id, flow_id, source, label, status, created_at, completed_at
			 FROM %i
			 WHERE ' . implode( ' AND ', $where ) . '
			 ORDER BY job_id ASC',
			array_merge( array( $this->table_name ), $where_values )
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Get memory-safe aggregate job summary counts.
	 *
	 * Uses grouped SQL queries so operator dashboards can inspect large job
	 * backlogs without hydrating or decoding long engine_data blobs.
	 *
	 * @param array $args Filter arguments matching get_jobs_count().
	 * @return array Summary buckets and totals.
	 */
	public function get_jobs_summary( array $args = array() ): array {
		$where_parts  = $this->build_jobs_summary_where( $args, 'j' );
		$where_sql    = $where_parts['sql'];
		$where_values = $where_parts['values'];

		return array(
			'total'                                => $this->get_jobs_count( $args ),
			'failed_count'                         => $this->get_jobs_count( array_merge( $args, array( 'status' => 'failed' ) ) ),
			'stuck_processing_count'               => $this->get_stuck_processing_count( $args ),
			'incomplete_terminal_accounting_count' => $this->count_incomplete_terminal_accounting( $args ),
			'status'                               => $this->get_status_summary_rows( $where_sql, $where_values ),
			'pipeline'                             => $this->get_pipeline_summary_rows( $where_sql, $where_values ),
			'flow'                                 => $this->get_flow_summary_rows( $where_sql, $where_values ),
			'handler'                              => $this->get_handler_summary_rows( $args, $where_sql, $where_values ),
			'filters'                              => $this->summarize_job_filters( $args ),
		);
	}

	/**
	 * Build WHERE SQL for aggregate summary queries.
	 *
	 * @param array          $args  Filter arguments.
	 * @param literal-string $alias Table alias.
	 * @return array{sql:literal-string,values:array}
	 */
	private function build_jobs_summary_where( array $args, string $alias = 'j' ): array {
		$prefix        = '' !== $alias ? $alias . '.' : '';
		$where_clauses = array();
		$where_values  = array();

		if ( ! empty( $args['flow_id'] ) ) {
			$where_clauses[] = $prefix . 'flow_id = %s';
			$where_values[]  = (string) $args['flow_id'];
		}

		if ( ! empty( $args['pipeline_id'] ) ) {
			$where_clauses[] = $prefix . 'pipeline_id = %s';
			$where_values[]  = (string) $args['pipeline_id'];
		}

		if ( ! empty( $args['status'] ) ) {
			$this->append_status_filter( $where_clauses, $where_values, $prefix . 'status', (string) $args['status'] );
		}

		if ( ! empty( $args['source'] ) ) {
			$where_clauses[] = $prefix . 'source = %s';
			$where_values[]  = sanitize_text_field( $args['source'] );
		}

		if ( ! empty( $args['handler'] ) ) {
			$handler = sanitize_key( (string) $args['handler'] );
			if ( '' !== $handler ) {
				// Match the promoted handler_slug column so filtering survives
				// engine_data being shed from terminal jobs by retention.
				$where_clauses[] = $prefix . 'handler_slug = %s';
				$where_values[]  = $handler;
			}
		}

		if ( isset( $args['user_id'] ) ) {
			$where_clauses[] = $prefix . 'user_id = %d';
			$where_values[]  = absint( $args['user_id'] );
		}

		if ( isset( $args['agent_id'] ) ) {
			$where_clauses[] = $prefix . 'agent_id = %d';
			$where_values[]  = absint( $args['agent_id'] );
		}

		if ( ! empty( $args['since'] ) ) {
			$where_clauses[] = $prefix . 'created_at >= %s';
			$where_values[]  = sanitize_text_field( $args['since'] );
		}

		if ( isset( $args['parent_job_id'] ) ) {
			$where_clauses[] = $prefix . 'parent_job_id = %d';
			$where_values[]  = absint( $args['parent_job_id'] );
		}

		if ( ! empty( $args['hide_children'] ) ) {
			$where_clauses[] = '(' . $prefix . 'parent_job_id IS NULL OR ' . $prefix . 'parent_job_id = 0)';
		}

		return array(
			'sql'    => empty( $where_clauses ) ? '' : 'WHERE ' . implode( ' AND ', $where_clauses ),
			'values' => $where_values,
		);
	}

	/**
	 * Get aggregate status summary rows.
	 *
	 * @param literal-string $where_sql Repository-built WHERE fragment.
	 */
	private function get_status_summary_rows( string $where_sql, array $where_values ): array {
		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- Dynamic clauses are fixed repository fragments; every value is passed to prepare().
		$rows = $this->wpdb->get_results( $this->wpdb->prepare(
			"SELECT j.status AS status,
				COUNT(*) AS count
			 FROM %i j
			 {$where_sql}
			 GROUP BY 1
			 ORDER BY count DESC",
			array_merge( array( $this->table_name ), $where_values )
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders

		// phpcs:disable WordPress.DB.PreparedSQL -- The dynamic summary query is fully prepared immediately above.
		// phpcs:enable WordPress.DB.PreparedSQL

		return $this->normalize_summary_rows( $rows ? $rows : array(), array( 'status' ) );
	}

	/**
	 * Get aggregate pipeline summary rows.
	 *
	 * @param literal-string $where_sql Repository-built WHERE fragment.
	 */
	private function get_pipeline_summary_rows( string $where_sql, array $where_values ): array {
		$pipelines_table = $this->wpdb->prefix . 'datamachine_pipelines';

		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- Dynamic clauses are fixed repository fragments; every value is passed to prepare().
		$rows = $this->wpdb->get_results( $this->wpdb->prepare(
			"SELECT j.pipeline_id, p.pipeline_name, COUNT(*) AS count
			 FROM %i j
			 LEFT JOIN %i p ON j.pipeline_id = p.pipeline_id
			 {$where_sql}
			 GROUP BY j.pipeline_id, p.pipeline_name
			 ORDER BY count DESC",
			array_merge( array( $this->table_name, $pipelines_table ), $where_values )
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders

		// phpcs:disable WordPress.DB.PreparedSQL -- The dynamic summary query is fully prepared immediately above.
		// phpcs:enable WordPress.DB.PreparedSQL

		return $this->normalize_summary_rows( $rows ? $rows : array(), array( 'pipeline_id', 'pipeline_name' ) );
	}

	/**
	 * Get aggregate flow summary rows.
	 *
	 * @param literal-string $where_sql Repository-built WHERE fragment.
	 */
	private function get_flow_summary_rows( string $where_sql, array $where_values ): array {
		$flows_table = $this->wpdb->prefix . 'datamachine_flows';

		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- Dynamic clauses are fixed repository fragments; every value is passed to prepare().
		$rows = $this->wpdb->get_results( $this->wpdb->prepare(
			"SELECT j.flow_id, f.flow_name, j.pipeline_id, COUNT(*) AS count
			 FROM %i j
			 LEFT JOIN %i f ON j.flow_id = f.flow_id
			 {$where_sql}
			 GROUP BY j.flow_id, f.flow_name, j.pipeline_id
			 ORDER BY count DESC",
			array_merge( array( $this->table_name, $flows_table ), $where_values )
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders

		// phpcs:disable WordPress.DB.PreparedSQL -- The dynamic summary query is fully prepared immediately above.
		// phpcs:enable WordPress.DB.PreparedSQL

		return $this->normalize_summary_rows( $rows ? $rows : array(), array( 'flow_id', 'flow_name', 'pipeline_id' ) );
	}

	/**
	 * Get aggregate handler summary rows without selecting engine_data blobs.
	 *
	 * @param literal-string $where_sql Repository-built WHERE fragment.
	 */
	private function get_handler_summary_rows( array $args, string $where_sql, array $where_values ): array {
		if ( ! empty( $args['handler'] ) ) {
			$handler = sanitize_key( (string) $args['handler'] );
			return '' === $handler ? array() : array(
				array(
					'handler_slug' => $handler,
					'count'        => $this->get_jobs_count( $args ),
				),
			);
		}

		// Aggregate from the promoted handler_slug column rather than scanning
		// engine_data. This keeps handler summaries correct even after
		// retention sheds engine_data from terminal jobs (the column survives).
		$handler_where = '' === $where_sql
			? "WHERE j.handler_slug IS NOT NULL AND j.handler_slug != ''"
			: $where_sql . " AND j.handler_slug IS NOT NULL AND j.handler_slug != ''";

		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- Dynamic clauses are fixed repository fragments; every value is passed to prepare().
		$rows = $this->wpdb->get_results( $this->wpdb->prepare(
			"SELECT j.handler_slug AS handler_slug, COUNT(*) AS count
			 FROM %i j
			 {$handler_where}
			 GROUP BY j.handler_slug
			 ORDER BY count DESC",
			array_merge( array( $this->table_name ), $where_values )
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders

		// phpcs:disable WordPress.DB.PreparedSQL -- The dynamic summary query is fully prepared immediately above.
		// phpcs:enable WordPress.DB.PreparedSQL

		return $this->normalize_summary_rows( $rows ? $rows : array(), array( 'handler_slug' ) );
	}

	/**
	 * Count processing jobs older than the dashboard stuck threshold.
	 *
	 * @param array<string,mixed> $args Job filters.
	 * @return int Stuck processing job count.
	 */
	public function get_stuck_processing_count( array $args ): int {
		$stuck_args           = $args;
		$stuck_args['status'] = 'processing';
		$where_parts          = $this->build_jobs_summary_where( $stuck_args, 'j' );
		$where_sql            = '' === $where_parts['sql'] ? 'WHERE j.created_at < %s' : $where_parts['sql'] . ' AND j.created_at < %s';
		$stuck_seconds        = defined( 'HOUR_IN_SECONDS' ) ? 2 * HOUR_IN_SECONDS : 7200;
		$where_values         = array_merge( $where_parts['values'], array( gmdate( 'Y-m-d H:i:s', time() - $stuck_seconds ) ) );

		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- Dynamic clauses are fixed repository fragments; every value is passed to prepare().
		$count = $this->wpdb->get_var( $this->wpdb->prepare(
			"SELECT COUNT(j.job_id) FROM %i j {$where_sql}",
			array_merge( array( $this->table_name ), $where_values )
		) );
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders

		// phpcs:disable WordPress.DB.PreparedSQL -- The dynamic summary query is fully prepared immediately above.
		// phpcs:enable WordPress.DB.PreparedSQL
		return (int) $count;
	}

	/**
	 * Normalize aggregate rows to stable scalar arrays.
	 */
	private function normalize_summary_rows( array $rows, array $fields ): array {
		$normalized = array();

		foreach ( $rows as $row ) {
			$item = array();
			foreach ( $fields as $field ) {
				$item[ $field ] = isset( $row[ $field ] ) ? (string) $row[ $field ] : '';
			}
			$item['count'] = (int) ( $row['count'] ?? 0 );
			$normalized[]  = $item;
		}

		return $normalized;
	}

	/**
	 * Return the filters applied to a job summary query.
	 */
	private function summarize_job_filters( array $args ): array {
		$filters = array();
		foreach ( array( 'pipeline_id', 'flow_id', 'handler', 'status', 'source', 'since', 'user_id', 'agent_id', 'parent_job_id', 'hide_children' ) as $key ) {
			if ( isset( $args[ $key ] ) && '' !== $args[ $key ] ) {
				$filters[ $key ] = $args[ $key ];
			}
		}

		return $filters;
	}

	/**
	 * Get paginated jobs with pipeline and flow names.
	 *
	 * Supports filtering by flow_id, pipeline_id, and status.
	 *
	 * @param array $args Query arguments:
	 *                    - orderby: Column to order by (default: 'j.job_id')
	 *                    - order: ASC or DESC (default: 'DESC')
	 *                    - per_page: Results per page (default: 20)
	 *                    - offset: Pagination offset (default: 0)
	 *                    - flow_id: Filter by flow ID (optional)
	 *                    - pipeline_id: Filter by pipeline ID (optional)
	 *                    - status: Filter by status (optional)
	 * @return array Jobs with pipeline and flow names
	 */
	public function get_jobs_for_list_table( array $args ): array {
		$orderby  = $args['orderby'] ?? 'j.job_id';
		$order    = strtoupper( $args['order'] ?? 'DESC' );
		$per_page = (int) ( $args['per_page'] ?? 20 );
		$offset   = (int) ( $args['offset'] ?? 0 );
		$fields   = $args['fields'] ?? null;

		$pipelines_table = $this->wpdb->prefix . 'datamachine_pipelines';
		$flows_table     = $this->wpdb->prefix . 'datamachine_flows';

		// Validate order direction
		$order = 'ASC' === $order ? 'ASC' : 'DESC';

		// Validate orderby column (whitelist approach)
		$valid_orderby = array(
			'j.job_id',
			'j.pipeline_id',
			'j.flow_id',
			'j.status',
			'j.created_at',
			'j.completed_at',
			'p.pipeline_name',
			'f.flow_name',
		);
		$order_index   = array_search( $orderby, $valid_orderby, true );
		$orderby       = false === $order_index ? 'j.job_id' : $valid_orderby[ $order_index ];

		$where_clauses = array();
		$where_values  = array();

		if ( ! empty( $args['flow_id'] ) ) {
			$where_clauses[] = 'j.flow_id = %s';
			$where_values[]  = (string) $args['flow_id'];
		}

		if ( ! empty( $args['pipeline_id'] ) ) {
			$where_clauses[] = 'j.pipeline_id = %s';
			$where_values[]  = (string) $args['pipeline_id'];
		}

		if ( ! empty( $args['status'] ) ) {
			$this->append_status_filter( $where_clauses, $where_values, 'j.status', (string) $args['status'] );
		}

		if ( ! empty( $args['source'] ) ) {
			$where_clauses[] = 'j.source = %s';
			$where_values[]  = sanitize_text_field( $args['source'] );
		}

		$job_id_filter = array_values( array_filter( array_map( 'absint', (array) ( $args['job_ids'] ?? array() ) ) ) );
		if ( ! empty( $job_id_filter ) ) {
			$where_clauses[] = 'j.job_id IN (' . implode( ',', array_fill( 0, count( $job_id_filter ), '%d' ) ) . ')';
			$where_values    = array_merge( $where_values, $job_id_filter );
		}

		if ( ! empty( $args['handler'] ) ) {
			$handler = sanitize_key( (string) $args['handler'] );
			if ( '' !== $handler ) {
				// Match the promoted handler_slug column so filtering survives
				// engine_data being shed from terminal jobs by retention.
				$where_clauses[] = 'j.handler_slug = %s';
				$where_values[]  = $handler;
			}
		}

		foreach ( array_filter( (array) ( $args['engine_data_contains'] ?? array() ), 'is_string' ) as $engine_data_marker ) {
			if ( '' === $engine_data_marker ) {
				continue;
			}

			$where_clauses[] = 'j.engine_data LIKE %s';
			$where_values[]  = '%' . $this->wpdb->esc_like( $engine_data_marker ) . '%';
		}

		if ( isset( $args['user_id'] ) ) {
			$where_clauses[] = 'j.user_id = %d';
			$where_values[]  = absint( $args['user_id'] );
		}

		if ( isset( $args['agent_id'] ) ) {
			$where_clauses[] = 'j.agent_id = %d';
			$where_values[]  = absint( $args['agent_id'] );
		}

		if ( ! empty( $args['since'] ) ) {
			$where_clauses[] = 'j.created_at >= %s';
			$where_values[]  = sanitize_text_field( $args['since'] );
		}

		if ( isset( $args['parent_job_id'] ) ) {
			$where_clauses[] = 'j.parent_job_id = %d';
			$where_values[]  = absint( $args['parent_job_id'] );
		}

		if ( ! empty( $args['hide_children'] ) ) {
			$where_clauses[] = '(j.parent_job_id IS NULL OR j.parent_job_id = 0)';
		}

		$where_sql = '';
		if ( ! empty( $where_clauses ) ) {
			$where_sql = 'WHERE ' . implode( ' AND ', $where_clauses );
		}

		$select_fields       = 'j.*, p.pipeline_name, f.flow_name';
		$include_child_count = true;
		$decode_engine_data  = true;

		if ( is_array( $fields ) && ! empty( $fields ) ) {
			$allowed_fields = array(
				'job_id'        => 'j.job_id AS job_id',
				'user_id'       => 'j.user_id AS user_id',
				'pipeline_id'   => 'j.pipeline_id AS pipeline_id',
				'flow_id'       => 'j.flow_id AS flow_id',
				'source'        => 'j.source AS source',
				'label'         => 'j.label AS label',
				'parent_job_id' => 'j.parent_job_id AS parent_job_id',
				'status'        => 'j.status AS status',
				'status_reason' => 'j.status_reason AS status_reason',
				'engine_data'   => 'j.engine_data AS engine_data',
				'created_at'    => 'j.created_at AS created_at',
				'completed_at'  => 'j.completed_at AS completed_at',
				'pipeline_name' => 'p.pipeline_name AS pipeline_name',
				'flow_name'     => 'f.flow_name AS flow_name',
			);

			$requested_fields = array_values( array_unique( array_filter( array_map( 'strval', $fields ) ) ) );
			if ( ! in_array( 'job_id', $requested_fields, true ) ) {
				$requested_fields[] = 'job_id';
			}

			$select_parts = array();
			foreach ( $requested_fields as $field ) {
				if ( isset( $allowed_fields[ $field ] ) ) {
					$select_parts[] = $allowed_fields[ $field ];
				}
			}

			if ( ! empty( $select_parts ) ) {
				$select_fields       = implode( ', ', $select_parts );
				$include_child_count = in_array( 'child_count', $requested_fields, true );
				$decode_engine_data  = in_array( 'engine_data', $requested_fields, true );
			}
		}

		$child_count_select = $include_child_count
			? ', (SELECT COUNT(*) FROM %i c WHERE c.parent_job_id = j.job_id) AS child_count'
			: '';
		$query_tables       = $include_child_count
			? array( $this->table_name, $this->table_name, $pipelines_table, $flows_table )
			: array( $this->table_name, $pipelines_table, $flows_table );

		// Note: orderby is validated above, so safe to interpolate.
		// For direct execution jobs, LEFT JOINs will return NULL for pipeline_name/flow_name.
		// JOIN uses j.pipeline_id (varchar) directly against CAST of p.pipeline_id (int) to varchar
		// for index-friendly matching on the jobs table side.
		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- Select and order fragments are allowlisted repository values; every scalar filter is prepared.
		$results = $this->wpdb->get_results( $this->wpdb->prepare(
			"SELECT {$select_fields}{$child_count_select}
			 FROM %i j
			 LEFT JOIN %i p ON j.pipeline_id = p.pipeline_id
			 LEFT JOIN %i f ON j.flow_id = f.flow_id
			 {$where_sql}
			 ORDER BY {$orderby} {$order}
			 LIMIT %d OFFSET %d",
			array_merge(
				$query_tables,
				$where_values,
				array( $per_page, $offset )
			)
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders

		// phpcs:disable WordPress.DB.PreparedSQL -- The dynamic listing query is fully prepared immediately above.
		// phpcs:enable WordPress.DB.PreparedSQL
		if ( $results && $decode_engine_data ) {
			foreach ( $results as &$result ) {
				if ( isset( $result['engine_data'] ) && is_string( $result['engine_data'] ) && '' !== $result['engine_data'] ) {
					$decoded               = json_decode( $result['engine_data'], true );
					$result['engine_data'] = is_array( $decoded ) ? WebhookCredentials::strip_from_job( $decoded ) : array();
				} else {
					$result['engine_data'] = array();
				}
			}
			unset( $result );
		}

		return $results ? $results : array();
	}

	/**
	 * Query execution job records by exact engine metadata filters.
	 *
	 * This is the supported read-only primitive for downstream consumers that
	 * need to find executions by generic metadata without querying internal
	 * tables or decoding engine_data themselves.
	 *
	 * @param array $args Query arguments. Supports get_jobs_for_list_table args plus:
	 *                    - metadata: array of engine_data dot-path => exact value.
	 *                    - metadata_scan_limit: max candidate rows to scan after indexed filters.
	 * @return array{jobs:array,total:int,scanned:int,scan_limit:int,filters:array}
	 */
	public function query_executions_by_metadata( array $args = array() ): array {
		$metadata_filters    = ExecutionQuery::normalize_metadata_filters( $args['metadata'] ?? array() );
		$per_page            = max( 1, min( 500, (int) ( $args['per_page'] ?? 50 ) ) );
		$offset              = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$run_metadata        = new RunMetadata();
		$matching_job_ids    = $run_metadata->query_job_ids( $metadata_filters, $per_page, $offset );
		$total               = $run_metadata->count_jobs( $metadata_filters );
		$has_ownership_scope = isset( $args['user_id'] ) || isset( $args['agent_id'] );
		if ( ! $has_ownership_scope && ( ! empty( $matching_job_ids ) || $total > 0 ) ) {
			if ( empty( $matching_job_ids ) ) {
				return array(
					'jobs'       => array(),
					'total'      => $total,
					'scanned'    => 0,
					'scan_limit' => $per_page,
					'filters'    => $metadata_filters,
					'indexed'    => true,
				);
			}

			$query_args             = $args;
			$query_args['job_ids']  = $matching_job_ids;
			$query_args['per_page'] = $per_page;
			$query_args['offset']   = 0;
			unset( $query_args['metadata'], $query_args['metadata_scan_limit'], $query_args['engine_data_contains'] );

			return array(
				'jobs'       => $this->get_jobs_for_list_table( $query_args ),
				'total'      => $total,
				'scanned'    => count( $matching_job_ids ),
				'scan_limit' => $per_page,
				'filters'    => $metadata_filters,
				'indexed'    => true,
			);
		}

		$scan_limit = max( $per_page + $offset, min( 5000, (int) ( $args['metadata_scan_limit'] ?? 1000 ) ) );

		$query_args                         = $args;
		$query_args['per_page']             = $scan_limit;
		$query_args['offset']               = 0;
		$query_args['fields']               = $this->metadata_query_fields( $args['fields'] ?? array() );
		$key_markers                        = array_map(
			static function ( string $path ): string {
				$segments = explode( '.', $path );
				return '"' . end( $segments ) . '"';
			},
			array_keys( $metadata_filters )
		);
		$query_args['engine_data_contains'] = array_values( array_unique( array_merge( (array) ( $args['engine_data_contains'] ?? array() ), $key_markers ) ) );

		unset( $query_args['metadata'], $query_args['metadata_scan_limit'] );

		$candidates = $this->get_jobs_for_list_table( $query_args );
		$matches    = array_values(
			array_filter(
				$candidates,
				static function ( array $job ) use ( $metadata_filters ): bool {
					return ExecutionQuery::matches_metadata_filters( is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array(), $metadata_filters );
				}
			)
		);

		$jobs = array_slice( $matches, $offset, $per_page );
		if ( is_array( $args['fields'] ?? null ) && ! in_array( 'engine_data', $args['fields'], true ) ) {
			foreach ( $jobs as &$job ) {
				unset( $job['engine_data'] );
			}
			unset( $job );
		}

		return array(
			'jobs'       => $jobs,
			'total'      => count( $matches ),
			'scanned'    => count( $candidates ),
			'scan_limit' => $scan_limit,
			'filters'    => $metadata_filters,
			'indexed'    => false,
		);
	}

	/**
	 * Ensure metadata queries include engine_data for exact matching.
	 *
	 * @param mixed $fields Requested fields.
	 * @return array Fields needed for candidate matching.
	 */
	private function metadata_query_fields( mixed $fields ): array {
		$fields = is_array( $fields ) ? $fields : array();
		if ( empty( $fields ) ) {
			return array();
		}

		if ( ! in_array( 'engine_data', $fields, true ) ) {
			$fields[] = 'engine_data';
		}

		return $fields;
	}

	/**
	 * Get all jobs for a flow.
	 *
	 * @param int|string $flow_id Flow ID or 'direct'
	 * @return array Jobs for the flow
	 */
	public function get_jobs_for_flow( int|string $flow_id ): array {

		if ( empty( $flow_id ) ) {
			return array();
		}

		// Skip if numeric and <= 0 (but allow 'direct' string)
		if ( is_numeric( $flow_id ) && (int) $flow_id <= 0 ) {
			return array();
		}

		// phpcs:disable WordPress.DB.PreparedSQL -- Table name and flow ID are prepared.
		$results = $this->wpdb->get_results( $this->wpdb->prepare( 'SELECT * FROM %i WHERE flow_id = %s ORDER BY created_at DESC', $this->table_name, (string) $flow_id ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL

		return array_map( $this->redact_raw_job( ... ), $results ? $results : array() );
	}

	/**
	 * Get all child jobs of a parent job, ordered by job_id ascending.
	 *
	 * Used by fan-out system tasks (parent schedules N children via
	 * TaskScheduler::scheduleBatch) to walk their children's effects
	 * for undo, status aggregation, etc. Children are linked via the
	 * indexed `parent_job_id` column.
	 *
	 * Engine data is decoded from JSON to match get_job()'s shape so
	 * callers can treat parent and child rows uniformly.
	 *
	 * @since 0.83.0
	 *
	 * @param int $parent_job_id Parent job ID.
	 * @return array Array of child job rows with engine_data decoded, or empty array.
	 */
	public function get_children( int $parent_job_id ): array {
		if ( $parent_job_id <= 0 ) {
			return array();
		}

		// phpcs:disable WordPress.DB.PreparedSQL -- Query is prepared on the next line.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE parent_job_id = %d ORDER BY job_id ASC',
				$this->table_name,
				$parent_job_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		if ( empty( $rows ) ) {
			return array();
		}

		foreach ( $rows as &$row ) {
			if ( isset( $row['engine_data'] ) && is_string( $row['engine_data'] ) && '' !== $row['engine_data'] ) {
				$decoded = json_decode( $row['engine_data'], true );
				if ( json_last_error() === JSON_ERROR_NONE ) {
					$row['engine_data'] = is_array( $decoded ) ? WebhookCredentials::strip_from_job( $decoded ) : $decoded;
				} else {
					$row['engine_data'] = array();
				}
			} else {
				$row['engine_data'] = array();
			}
		}
		unset( $row );

		return $rows;
	}

	/**
	 * IDs of a parent's children that are still pending or processing.
	 *
	 * @param int $parent_job_id Parent job ID.
	 * @return array<int,int> Child job IDs, ascending.
	 */
	public function get_nonterminal_child_ids( int $parent_job_id ): array {
		if ( $parent_job_id <= 0 ) {
			return array();
		}

		// phpcs:disable WordPress.DB.PreparedSQL -- Query is prepared on the next line.
		$ids = $this->wpdb->get_col(
			$this->wpdb->prepare(
				'SELECT job_id FROM %i WHERE parent_job_id = %d AND status IN (%s, %s) ORDER BY job_id ASC',
				$this->table_name,
				$parent_job_id,
				JobStatus::PENDING,
				JobStatus::PROCESSING
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		return array_map( 'intval', $ids );
	}

	/**
	 * Fail every pending/processing child of a parent that recovery terminalized.
	 *
	 * Shared by all terminal-failure recovery paths so a failed or timed-out
	 * parent never leaves its children open. Each child moves through the
	 * normal compare-and-set terminal transition with `failed - {reason}`;
	 * children that already reached a final state are left untouched.
	 *
	 * Call only after the parent's own terminal transition has committed.
	 *
	 * @param int    $parent_job_id Parent job ID.
	 * @param string $reason        Machine-readable cause, e.g. parent_job_failed.
	 * @return array<int,int> Child job IDs this call terminalized.
	 */
	public function fail_nonterminal_children( int $parent_job_id, string $reason ): array {
		$status       = JobStatus::failed( $reason )->toString();
		$terminalized = array();
		foreach ( $this->get_nonterminal_child_ids( $parent_job_id ) as $child_id ) {
			$result = $this->transition_job_status_result( $child_id, $status, true );
			if ( ! empty( $result['success'] ) && ! empty( $result['changed'] ) ) {
				$terminalized[] = $child_id;
			}
		}

		return $terminalized;
	}

	/**
	 * Get the latest job for each flow in a batch.
	 *
	 * Uses a subquery to efficiently get the most recent job per flow_id.
	 *
	 * @param array $flow_ids Array of flow IDs to query (numeric IDs only, not 'direct')
	 * @return array Map of [flow_id => job_row] for flows that have jobs
	 */
	public function get_latest_jobs_by_flow_ids( array $flow_ids ): array {
		if ( empty( $flow_ids ) ) {
			return array();
		}

		// Filter to numeric IDs only (this method is for database flows, not direct execution)
		$flow_ids = array_filter( $flow_ids, fn( $id ) => is_numeric( $id ) && (int) $id > 0 );
		$flow_ids = array_map( fn( $id ) => (string) $id, $flow_ids );

		if ( empty( $flow_ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $flow_ids ), '%s' ) );

		// Subquery to get max job_id per flow, then join to get full row
		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- Dynamic IN placeholders match the filtered flow ID values passed to prepare().
		$query = $this->wpdb->prepare(
			"SELECT j.* FROM %i j
             INNER JOIN (
                 SELECT flow_id, MAX(job_id) as max_job_id
                 FROM %i
                 WHERE flow_id IN ({$placeholders})
                 GROUP BY flow_id
             ) latest ON j.job_id = latest.max_job_id",
			array_merge( array( $this->table_name, $this->table_name ), $flow_ids )
		);
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders

		// phpcs:disable WordPress.DB.PreparedSQL -- Query is prepared above.
		$results = $this->wpdb->get_results( $query, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL

		if ( ! $results ) {
			return array();
		}

		// Key by flow_id for easy lookup (keep as string for consistency)
		$jobs_by_flow = array();
		foreach ( $results as $job ) {
			$jobs_by_flow[ $job['flow_id'] ] = $this->redact_raw_job( $job );
		}

		return $jobs_by_flow;
	}

	/**
	 * Resolve a status prefix to known variants for indexed lookups.
	 *
	 * Status is a bounded vocabulary, so exact IN matching is sufficient.
	 *
	 * @param string $status_prefix The base status (e.g. 'completed', 'failed').
	 * @return string[] Exact status values to match.
	 */
	private function resolve_status_match( string $status_prefix ): array {
		return 'completed' === $status_prefix
			? array( JobStatus::COMPLETED, JobStatus::COMPLETED_NO_ITEMS, JobStatus::AGENT_SKIPPED )
			: array( JobStatus::fromString( $status_prefix )->getBaseStatus() );
	}

	/**
	 * Build an exact status IN predicate.
	 *
	 * @return literal-string
	 */
	private function status_match_sql( array $status_values, array &$values ): string {
		$placeholders = implode( ',', array_fill( 0, count( $status_values ), '%s' ) );
		$values       = array_merge( $values, $status_values );
		return "status IN ({$placeholders})";
	}

	/**
	 * Add an exact canonical status filter.
	 *
	 * @param list<literal-string> $clauses Repository-built predicates.
	 * @param-out list<literal-string> $clauses
	 * @param literal-string $column Repository-selected status column.
	 */
	private function append_status_filter( array &$clauses, array &$values, string $column, string $status ): void {
		$clauses[] = $column . ' = %s';
		$values[]  = JobStatus::fromString( sanitize_text_field( $status ) )->getBaseStatus();
	}

	/**
	 * Delete old jobs by status and age.
	 *
	 * Removes jobs matching the given status pattern that are older than
	 * the specified number of days.
	 *
	 * @since 0.28.0
	 *
	 * @param string $status_pattern Base status to match (e.g., 'failed').
	 * @param int    $older_than_days Delete jobs older than this many days.
	 * @return int|false Number of deleted rows, or false on error.
	 */
	public function delete_old_jobs( string $status_pattern, int $older_than_days ): int|false {
		if ( empty( $status_pattern ) || $older_than_days < 1 ) {
			return false;
		}

		$cutoff_datetime = gmdate( 'Y-m-d H:i:s', time() - ( $older_than_days * DAY_IN_SECONDS ) );
		$match           = $this->resolve_status_match( $status_pattern );
		$age_column      = 'cancelled' === $status_pattern ? 'completed_at' : 'created_at';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Status clauses are fixed and append matching values.
		$values     = array();
		$status_sql = $this->status_match_sql( $match, $values );
		$result     = $this->wpdb->query( $this->wpdb->prepare( "DELETE FROM %i WHERE {$status_sql} AND {$age_column} < %s", ...array_merge( array( $this->table_name ), $values, array( $cutoff_datetime ) ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		do_action(
			'datamachine_log',
			'info',
			'Deleted old jobs',
			array(
				'status_pattern'  => $status_pattern,
				'older_than_days' => $older_than_days,
				'cutoff_datetime' => $cutoff_datetime,
				'jobs_deleted'    => false !== $result ? $result : 0,
				'success'         => false !== $result,
			)
		);

		return false === $result ? false : (int) $result;
	}

	/**
	 * Count jobs matching a status pattern older than a given age.
	 *
	 * @since 0.28.0
	 *
	 * @param string $status_pattern Base status to match (e.g., 'failed').
	 * @param int    $older_than_days Count jobs older than this many days.
	 * @return int Number of matching jobs.
	 */
	public function count_old_jobs( string $status_pattern, int $older_than_days ): int {
		if ( empty( $status_pattern ) || $older_than_days < 1 ) {
			return 0;
		}

		$cutoff_datetime = gmdate( 'Y-m-d H:i:s', time() - ( $older_than_days * DAY_IN_SECONDS ) );
		$match           = $this->resolve_status_match( $status_pattern );
		$age_column      = 'cancelled' === $status_pattern ? 'completed_at' : 'created_at';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Status clauses are fixed and append matching values.
		$values     = array();
		$status_sql = $this->status_match_sql( $match, $values );
		$count      = $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$status_sql} AND {$age_column} < %s", ...array_merge( array( $this->table_name ), $values, array( $cutoff_datetime ) ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return (int) $count;
	}

	/**
	 * Delete jobs by status criteria or all jobs.
	 */
	public function delete_jobs( array $criteria = array() ): int|false {

		if ( empty( $criteria ) ) {
			do_action( 'datamachine_log', 'warning', 'No criteria provided for jobs deletion' );
			return false;
		}

		if ( ! empty( $criteria['failed'] ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL -- Table name is the repository table; value is prepared.
			$result = $this->wpdb->query( $this->wpdb->prepare( 'DELETE FROM %i WHERE status = %s', $this->table_name, JobStatus::FAILED ) );
			// phpcs:enable WordPress.DB.PreparedSQL
		} else {
			// phpcs:disable WordPress.DB.PreparedSQL -- Table name is the repository table.
			$result = $this->wpdb->query( $this->wpdb->prepare( 'DELETE FROM %i', $this->table_name ) );
			// phpcs:enable WordPress.DB.PreparedSQL
		}

		do_action(
			'datamachine_log',
			'debug',
			'Deleted jobs',
			array(
				'criteria'     => $criteria,
				'jobs_deleted' => false !== $result ? $result : 0,
				'success'      => false !== $result,
			)
		);

		return false === $result ? false : (int) $result;
	}

	// ---------------------------------------------------------------------
	// Engine data
	// ---------------------------------------------------------------------

	/**
	 * Store engine data for centralized access via datamachine_engine_data filter.
	 */
	public function store_engine_data( int $job_id, array $data ): bool {
		if ( $job_id <= 0 ) {
			do_action( 'datamachine_log', 'error', 'Invalid job ID for engine_data storage', array( 'job_id' => $job_id ) );
			return false;
		}

		$data    = WebhookCredentials::strip_from_job( $data );
		$encoded = wp_json_encode( $data );
		if ( ! is_string( $encoded ) ) {
			$this->log_engine_data_write_rejection( $job_id, 'json_encode_failed', '', null, $data );
			return false;
		}

		$estimated_query_bytes = $this->estimate_engine_data_query_bytes( strlen( $encoded ) );
		if ( $estimated_query_bytes > $this->engine_data_query_budget() ) {
			$this->log_engine_data_write_rejection( $job_id, 'engine_data_query_oversize', $encoded, null, $data );
			return false;
		}

		$storage_envelope = $this->engine_data_storage_envelope( $data, $encoded );
		$update_data      = $storage_envelope['data'];
		$format           = $storage_envelope['format'];

		$result = $this->wpdb->update(
			$this->table_name,
			$update_data,
			array( 'job_id' => $job_id ),
			$format,
			array( '%d' )
		);

		if ( false === $result ) {
			do_action(
				'datamachine_log',
				'error',
				'Failed to store engine_data',
				array(
					'job_id'   => $job_id,
					'db_error' => $this->wpdb->last_error,
				)
			);
			return false;
		}

		wp_cache_set( $job_id, $data, 'datamachine_engine_data' );

		do_action(
			'datamachine_log',
			'debug',
			'Stored engine_data successfully',
			array(
				'job_id'    => $job_id,
				'data_keys' => array_keys( $data ),
			)
		);

		return true;
	}

	/**
	 * Store engine data inside a caller-owned transaction without publishing cache state.
	 *
	 * The caller must hold the job row lock and must call
	 * publish_committed_engine_data() only after COMMIT succeeds.
	 */
	public function store_engine_data_in_transaction( int $job_id, array $data ): bool {
		if ( $job_id <= 0 ) {
			return false;
		}

		$data    = WebhookCredentials::strip_from_job( $data );
		$encoded = wp_json_encode( $data );
		if ( ! is_string( $encoded ) ) {
			$this->log_engine_data_write_rejection( $job_id, 'json_encode_failed', '', null, $data );
			return false;
		}
		if ( $this->estimate_engine_data_query_bytes( strlen( $encoded ) ) > $this->engine_data_query_budget() ) {
			$this->log_engine_data_write_rejection( $job_id, 'engine_data_query_oversize', $encoded, null, $data );
			return false;
		}

		$storage_envelope = $this->engine_data_storage_envelope( $data, $encoded );
		$result           = $this->wpdb->update(
			$this->table_name,
			$storage_envelope['data'],
			array( 'job_id' => $job_id ),
			$storage_envelope['format'],
			array( '%d' )
		);
		if ( false === $result ) {
			return false;
		}

		return true;
	}

	/** Invalidate cache after commit so an older writer cannot publish over a newer snapshot. */
	public function publish_committed_engine_data( int $job_id, array $data ): void {
		unset( $data );
		wp_cache_delete( $job_id, 'datamachine_engine_data' );
	}

	/** Whether the current wpdb error requires restarting the complete transaction. */
	public function has_retryable_transaction_error(): bool {
		return $this->is_retryable_db_error( $this->database_error() );
	}

	/**
	 * Store engine data only when the persisted snapshot still matches the caller's baseline.
	 *
	 * @param int   $job_id        Job ID.
	 * @param array $expected_data Engine data snapshot read before mutation.
	 * @param array $new_data      Engine data snapshot to persist.
	 * @return array{updated:bool,conflict:bool,retryable?:bool,error:string|null}
	 */
	public function compare_and_swap_engine_data( int $job_id, array $expected_data, array $new_data ): array {
		if ( $job_id <= 0 ) {
			do_action( 'datamachine_log', 'error', 'Invalid job ID for engine_data compare-and-swap', array( 'job_id' => $job_id ) );
			return array(
				'updated'  => false,
				'conflict' => false,
				'error'    => 'invalid_job_id',
			);
		}

		// Validate the caller's decoded baseline, then use the persisted bytes as
		// the write fence. JSON formatting is not preserved by decoding (e.g.
		// after JSON_REMOVE), and a shed SQL NULL is not the JSON string '[]'.
		$baseline = $this->get_raw_engine_data_row( $job_id );
		if ( null === $baseline ) {
			return array(
				'updated'  => false,
				'conflict' => false,
				'error'    => 'engine_data_read_failed',
			);
		}
		$expected_encoded = $baseline['engine_data'];
		$snapshot         = $expected_encoded ?? '';
		$decoded          = '' === $snapshot ? array() : json_decode( $snapshot, true );
		if ( ! is_array( $decoded ) ) {
			return array(
				'updated'  => false,
				'conflict' => false,
				'error'    => 'invalid_engine_data_snapshot',
			);
		}
		if ( WebhookCredentials::strip_from_job( $decoded ) !== WebhookCredentials::strip_from_job( $expected_data ) ) {
			return array(
				'updated'  => false,
				'conflict' => true,
				'error'    => null,
			);
		}

		$new_data    = WebhookCredentials::strip_from_job( $new_data );
		$new_encoded = wp_json_encode( $new_data );
		if ( ! is_string( $new_encoded ) ) {
			$this->log_engine_data_write_rejection( $job_id, 'json_encode_failed', '', $expected_encoded, $new_data );
			return array(
				'updated'  => false,
				'conflict' => false,
				'error'    => 'json_encode_failed',
			);
		}

		$estimated_query_bytes = $this->estimate_engine_data_query_bytes( strlen( $new_encoded ), strlen( $snapshot ) );
		if ( $estimated_query_bytes > $this->engine_data_query_budget() ) {
			$this->log_engine_data_write_rejection( $job_id, 'engine_data_query_oversize', $new_encoded, $expected_encoded, $new_data );
			return array(
				'updated'   => false,
				'conflict'  => false,
				'retryable' => false,
				'error'     => 'engine_data_query_oversize',
			);
		}

		$storage_envelope = $this->engine_data_storage_envelope( $new_data, $new_encoded );
		// Let wpdb build the predicate, including IS NULL for a shed snapshot.
		$result = $this->wpdb->update(
			$this->table_name,
			$storage_envelope['data'],
			array(
				'job_id'      => $job_id,
				'engine_data' => $expected_encoded,
			),
			$storage_envelope['format'],
			array( '%d', '%s' )
		);

		if ( false === $result ) {
			$db_error  = (string) $this->wpdb->last_error;
			$retryable = $this->is_retryable_db_error( $db_error );

			do_action(
				'datamachine_log',
				$retryable ? 'warning' : 'error',
				$retryable
					? 'Transient DB lock contention during engine_data compare-and-swap, retrying'
					: 'Failed to compare-and-swap engine_data',
				array(
					'job_id'    => $job_id,
					'db_error'  => $db_error,
					'retryable' => $retryable,
				)
			);

			return array(
				'updated'   => false,
				'conflict'  => false,
				'retryable' => $retryable,
				'error'     => $retryable ? 'deadlock' : 'db_error',
			);
		}

		// An affected-row count of zero can also mean the desired values were
		// already present (e.g. an integral float and int encode identically).
		if ( 0 === (int) $result && ( $expected_encoded !== $new_encoded || ! $this->engine_data_values_match( $job_id, $storage_envelope['data'] ) ) ) {
			return array(
				'updated'  => false,
				'conflict' => true,
				'error'    => null,
			);
		}

		wp_cache_set( $job_id, $new_data, 'datamachine_engine_data' );

		return array(
			'updated'  => true,
			'conflict' => false,
			'error'    => null,
		);
	}

	/**
	 * Read the raw CAS baseline, distinguishing a missing row from a SQL NULL.
	 *
	 * @return array{engine_data: string|null, task_type: mixed, handler_slug: mixed}|null
	 */
	private function get_raw_engine_data_row( int $job_id ): ?array {
		// phpcs:disable WordPress.DB.PreparedSQL -- The nested prepare binds the plugin table identifier and job ID.
		$row = $this->wpdb->get_row( $this->wpdb->prepare( 'SELECT engine_data, task_type, handler_slug FROM %i WHERE job_id = %d', $this->table_name, $job_id ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL
		if ( null === $row ) {
			return null;
		}

		return array(
			'engine_data'  => isset( $row['engine_data'] ) ? (string) $row['engine_data'] : null,
			'task_type'    => $row['task_type'],
			'handler_slug' => $row['handler_slug'],
		);
	}

	/** Verify a zero-row update really was a no-op, including promoted columns. */
	private function engine_data_values_match( int $job_id, array $values ): bool {
		$row = $this->get_raw_engine_data_row( $job_id );
		foreach ( $values as $column => $value ) {
			if ( ( $row[ $column ] ?? null ) !== $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Remove one top-level key without binding the complete engine_data value.
	 *
	 * @return array{updated:bool,retryable:bool,error:string|null}
	 */
	public function remove_engine_data_key( int $job_id, string $key ): array {
		if ( $job_id <= 0 || ! in_array( $key, array( 'batch_state' ), true ) ) {
			return array(
				'updated'   => false,
				'retryable' => false,
				'error'     => 'invalid_engine_data_key_removal',
			);
		}

		$json_path = '$."' . $key . '"';
		// Atomic JSON mutation avoids binding a potentially oversized snapshot.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The nested prepare binds the plugin table identifier and every scalar value.
		// phpcs:disable WordPress.DB.PreparedSQL -- The nested prepare binds the plugin table identifier and every scalar value.
		$result = $this->wpdb->query(
			$this->wpdb->prepare(
				'UPDATE %i SET engine_data = JSON_REMOVE(engine_data, %s) WHERE job_id = %d AND JSON_CONTAINS_PATH(engine_data, %s, %s)',
				$this->table_name,
				$json_path,
				$job_id,
				'one',
				$json_path
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		if ( false === $result ) {
			$db_error  = (string) $this->wpdb->last_error;
			$retryable = $this->is_retryable_db_error( $db_error );
			do_action(
				'datamachine_log',
				$retryable ? 'warning' : 'error',
				'Failed to remove engine_data key',
				array(
					'job_id'    => $job_id,
					'key'       => $key,
					'db_error'  => substr( $db_error, 0, 512 ),
					'retryable' => $retryable,
				)
			);
			return array(
				'updated'   => false,
				'retryable' => $retryable,
				'error'     => $retryable ? 'deadlock' : 'db_error',
			);
		}

		wp_cache_delete( $job_id, 'datamachine_engine_data' );
		return array(
			'updated'   => true,
			'retryable' => false,
			'error'     => null,
		);
	}

	/** Conservatively estimate prepared SQL bytes after string escaping. */
	private function estimate_engine_data_query_bytes( int $new_bytes, int $expected_bytes = 0 ): int {
		return 4096 + ( 2 * ( $new_bytes + $expected_bytes ) );
	}

	/** Keep engine_data statements below the current connection packet limit. */
	private function engine_data_query_budget(): int {
		if ( null !== $this->engine_data_query_budget ) {
			return $this->engine_data_query_budget;
		}

		$max_allowed_packet             = (int) $this->wpdb->get_var( 'SELECT @@SESSION.max_allowed_packet' );
		$budget                         = 0 < $max_allowed_packet ? (int) floor( $max_allowed_packet * 0.8 ) : PHP_INT_MAX;
		$this->engine_data_query_budget = $budget;
		return $this->engine_data_query_budget;
	}

	/** Log bounded write diagnostics without exposing engine payload content. */
	private function log_engine_data_write_rejection( int $job_id, string $error, string $new_encoded, ?string $expected_encoded, array $new_data ): void {
		$key_sizes = array();
		foreach ( $new_data as $key => $value ) {
			$encoded_value              = wp_json_encode( $value );
			$key_sizes[ (string) $key ] = is_string( $encoded_value ) ? strlen( $encoded_value ) : -1;
		}
		arsort( $key_sizes, SORT_NUMERIC );
		$key_sizes = array_slice( $key_sizes, 0, 10, true );

		$expected_bytes = null === $expected_encoded ? 0 : strlen( $expected_encoded );
		do_action(
			'datamachine_log',
			'error',
			'Rejected engine_data write before database query',
			array(
				'job_id'                => $job_id,
				'error'                 => $error,
				'expected_bytes'        => $expected_bytes,
				'new_bytes'             => strlen( $new_encoded ),
				'estimated_query_bytes' => $this->estimate_engine_data_query_bytes( strlen( $new_encoded ), $expected_bytes ),
				'top_level_key_bytes'   => $key_sizes,
			)
		);
	}

	/**
	 * Determine whether a DB error string represents a transient lock condition
	 * that should be retried by re-reading the latest snapshot.
	 *
	 * Covers InnoDB deadlocks (MySQL 1213) and lock-wait timeouts (MySQL 1205),
	 * both of which MySQL explicitly recommends resolving by restarting the
	 * transaction rather than treating as a fatal failure.
	 *
	 * @param string $db_error Raw $wpdb->last_error message.
	 * @return bool True when the error is transient and retryable.
	 */
	private function is_retryable_db_error( string $db_error ): bool {
		if ( '' === $db_error ) {
			return false;
		}

		$needles = array(
			'deadlock found',
			'try restarting transaction',
			'lock wait timeout exceeded',
		);

		$haystack = strtolower( $db_error );
		foreach ( $needles as $needle ) {
			if ( false !== strpos( $haystack, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Retrieve stored engine data for datamachine_engine_data filter access.
	 */
	public function retrieve_engine_data( int $job_id ): array {
		$job = $this->get_job( $job_id );

		if ( $job && isset( $job['engine_data'] ) && is_array( $job['engine_data'] ) ) {
			return $job['engine_data'];
		}

		return array();
	}

	/**
	 * Build column updates that mirror store_engine_data() promotion behavior.
	 *
	 * @param array  $data    Engine data snapshot.
	 * @param string $encoded JSON-encoded engine_data.
	 * @return array{data:array<string,mixed>,format:array<int,string>}
	 */
	private function engine_data_storage_envelope( array $data, string $encoded ): array {
		$update_data = array( 'engine_data' => $encoded );
		$format      = array( '%s' );

		// Promote task_type to its own indexed column for fast lookups.
		if ( isset( $data['task_type'] ) && is_string( $data['task_type'] ) ) {
			$update_data['task_type'] = sanitize_key( $data['task_type'] );
			$format[]                 = '%s';
		}

		// Promote the first handler_slug to its own column so handler
		// summaries / filtering survive engine_data being shed from terminal
		// jobs by retention (see RetentionCleanup::cleanupEngineData()).
		// Extracted from the encoded blob so the column matches exactly what
		// the legacy REGEXP_SUBSTR( engine_data, ... ) aggregation produced.
		$handler_slug = self::extract_handler_slug( $encoded );
		if ( '' !== $handler_slug ) {
			$update_data['handler_slug'] = $handler_slug;
			$format[]                    = '%s';
		}

		return array(
			'data'   => $update_data,
			'format' => $format,
		);
	}

	/**
	 * Extract the first handler_slug from an encoded engine_data blob.
	 *
	 * Mirrors the legacy `REGEXP_SUBSTR( engine_data, '"handler_slug":"[^"]+"' )`
	 * aggregation so the promoted handler_slug column carries the exact value
	 * the handler-summary query used to derive on the fly. Promoting it lets
	 * retention shed the heavy engine_data blob from terminal jobs without
	 * losing handler stats/filtering (see RetentionCleanup::cleanupEngineData()).
	 *
	 * @param string $encoded JSON-encoded engine_data.
	 * @return string Handler slug, or '' when none present.
	 */
	private static function extract_handler_slug( string $encoded ): string {
		if ( '' === $encoded || ! str_contains( $encoded, '"handler_slug"' ) ) {
			return '';
		}

		if ( preg_match( '/"handler_slug":"([^"]+)"/', $encoded, $matches ) ) {
			return sanitize_key( $matches[1] );
		}

		return '';
	}

	// ---------------------------------------------------------------------
	// Status transitions
	// ---------------------------------------------------------------------

	/**
	 * Update the status for a job.
	 *
	 * @param int    $job_id The job ID.
	 * @param string $status The new status (e.g., 'processing').
	 * @return bool True on success, false on failure.
	 */
	public function start_job( int $job_id, string $status = 'processing' ): bool {
		$result = $this->transition_job_status_result( $job_id, $status );

		if ( $result['changed'] ) {
			RunMetrics::start( $job_id, array( 'status' => $status ) );
		}

		return $result['success'];
	}

	/**
	 * Update the status and completed_at time for a job.
	 *
	 * Accepts compound statuses like "agent_skipped - reason" via JobStatus validation.
	 *
	 * @param int    $job_id The job ID.
	 * @param string $status The final status (any JobStatus final status, may be compound).
	 * @return bool True on success, false on failure.
	 */
	public function complete_job( int $job_id, string $status ): bool {
		return $this->transition_job_status( $job_id, $status, true );
	}

	/**
	 * Cancel a pending direct operation while atomically fencing its generation.
	 *
	 * @return array{success: bool, changed: bool, current_status: ?string, status: string}
	 */
	public function cancel_pending_direct_operation( int $job_id ): array {
		return $this->transition_terminal_job_status_result( $job_id, JobStatus::CANCELLED, null, true );
	}

	/**
	 * Update job status.
	 *
	 * @param int    $job_id The job ID.
	 * @param string $status The new status.
	 * @return bool True on success, false on failure.
	 */
	public function update_job_status( int $job_id, string $status ): bool {
		return $this->transition_job_status( $job_id, $status );
	}

	/**
	 * Transition a job to a new status.
	 *
	 * Final statuses receive terminal accounting in one place: completed_at,
	 * run metrics completion, and datamachine_job_complete hooks.
	 *
	 * @param int    $job_id        The job ID.
	 * @param string $status        The new status.
	 * @param bool   $require_final Whether to reject non-final statuses.
	 * @return bool True on success, false on failure.
	 */
	public function transition_job_status( int $job_id, string $status, bool $require_final = false ): bool {
		$result = $this->transition_job_status_result( $job_id, $status, $require_final );

		return $result['success'];
	}

	/**
	 * Claim one exact waiting webhook gate and hand off its next step atomically.
	 *
	 * The scheduler callback must insert through this repository's wpdb connection.
	 * Its write, the durable input packet, and the receipt then share one transaction.
	 *
	 * @param array                    $data_packets Durable input for the resumed step.
	 * @param callable(int,string):int $schedule Scheduler callback returning an action ID.
	 * @return array{success:bool,owned:bool,already_resumed:bool,reason:string,job_id:int,next_flow_step_id:string,flow_step_id:string,action_id:int}
	 */
	public function claim_webhook_gate_resume( int $job_id, string $token, string $received_at, array $data_packets, callable $schedule ): array {
		global $wpdb;

		$result = array(
			'success'           => false,
			'owned'             => false,
			'already_resumed'   => false,
			'reason'            => 'invalid_claim',
			'job_id'            => $job_id,
			'next_flow_step_id' => '',
			'flow_step_id'      => '',
			'action_id'         => 0,
		);
		if ( $job_id <= 0 || 1 !== preg_match( '/^[a-f0-9]{64}$/', $token ) || '' === $received_at ) {
			return $result;
		}
		if ( $wpdb !== $this->wpdb ) {
			$result['reason'] = 'database_connection_mismatch';
			return $result;
		}
		foreach ( $data_packets as $index => $packet ) {
			if ( is_array( $packet ) && DataPacketStore::is_ref( $packet ) ) {
				$packet = DataPacketStore::hydrate( $packet );
				if ( null === $packet ) {
					$result['reason'] = 'payload_persistence_failed';
					return $result;
				}
				$data_packets[ $index ] = $packet;
			}
		}

		$scope = TransactionScope::begin( $this->wpdb );
		if ( null === $scope ) {
			$result['reason'] = 'transaction_start_failed';
			return $result;
		}

		$job = $this->get_job_for_update( $job_id );
		if ( ! is_array( $job ) ) {
			$scope->rollback();
			$result['reason'] = 'job_not_found';
			return $result;
		}
		if ( ! is_array( $job['engine_data'] ?? null ) ) {
			$scope->rollback();
			$result['reason'] = 'malformed_engine_data';
			return $result;
		}

		$engine = $job['engine_data'];
		$gate   = $engine['webhook_gate'] ?? null;
		if ( ! is_array( $gate ) ) {
			$scope->rollback();
			$result['reason'] = 'gate_not_found';
			return $result;
		}
		if ( ! is_string( $gate['token'] ?? null ) || ! hash_equals( $gate['token'], $token ) ) {
			$scope->rollback();
			$result['reason'] = 'token_mismatch';
			return $result;
		}

		$result['next_flow_step_id'] = is_string( $gate['next_flow_step_id'] ?? null ) ? $gate['next_flow_step_id'] : '';
		$result['flow_step_id']      = is_string( $gate['flow_step_id'] ?? null ) ? $gate['flow_step_id'] : '';
		if ( '' === $result['next_flow_step_id'] ) {
			$scope->rollback();
			$result['reason'] = 'next_step_missing';
			return $result;
		}
		if ( 'received' === (string) ( $gate['status'] ?? '' ) ) {
			$scope->rollback();
			$action_id = (int) ( $gate['action_id'] ?? 0 );
			$packets   = $engine['step_input_packets'][ $result['next_flow_step_id'] ] ?? null;
			if ( $action_id <= 0 || ! is_array( $packets ) || empty( $packets ) ) {
				$result['reason'] = 'malformed_gate_receipt';
				return $result;
			}
			$result['success']         = true;
			$result['already_resumed'] = true;
			$result['reason']          = 'already_resumed';
			$result['action_id']       = $action_id;
			return $result;
		}
		if ( JobStatus::WAITING !== (string) ( $job['status'] ?? '' ) || 'waiting' !== (string) ( $gate['status'] ?? '' ) ) {
			$scope->rollback();
			$result['reason'] = 'gate_not_waiting';
			return $result;
		}
		if ( empty( $data_packets ) ) {
			$scope->rollback();
			$result['reason'] = 'payload_missing';
			return $result;
		}
		$gate['status']      = 'received';
		$gate['received_at'] = $received_at;
		foreach ( $data_packets as &$packet ) {
			if ( is_array( $packet ) ) {
				$packet['metadata']                 = is_array( $packet['metadata'] ?? null ) ? $packet['metadata'] : array();
				$packet['metadata']['flow_step_id'] = $result['flow_step_id'];
			}
		}
		unset( $packet );
		$engine['step_input_packets'][ $result['next_flow_step_id'] ] = $data_packets;
		$engine['webhook_gate']                                       = $gate;
		unset( $engine['job_status'] );

		if ( ! is_string( wp_json_encode( $engine ) ) ) {
			$scope->rollback();
			$result['reason'] = 'payload_persistence_failed';
			return $result;
		}

		try {
			$action_id = (int) $schedule( $job_id, $result['next_flow_step_id'] );
		} catch ( \Throwable ) {
			$scope->rollback();
			$result['reason'] = 'scheduler_exception';
			return $result;
		}
		if ( $action_id <= 0 ) {
			$scope->rollback();
			$result['reason'] = 'schedule_failed';
			return $result;
		}

		$run_lifecycle                       = is_array( $engine['run_lifecycle'] ?? null ) ? $engine['run_lifecycle'] : array();
		$run_lifecycle['run_id']             = (string) ( $run_lifecycle['run_id'] ?? 'job:' . $job_id );
		$run_lifecycle['job_id']             = $job_id;
		$run_lifecycle['attempt']            = max( 1, (int) ( $run_lifecycle['attempt'] ?? 1 ) );
		$run_lifecycle['replay_events']      = is_array( $run_lifecycle['replay_events'] ?? null ) ? array_values( $run_lifecycle['replay_events'] ) : array();
		$run_lifecycle['artifact_refs']      = is_array( $run_lifecycle['artifact_refs'] ?? null ) ? array_values( $run_lifecycle['artifact_refs'] ) : array();
		$run_lifecycle['updated_at']         = current_time( 'mysql', true );
		$engine['run_lifecycle']             = $run_lifecycle;
		$engine['webhook_gate']['action_id'] = $action_id;
		if ( ! $this->store_engine_data_in_transaction( $job_id, $engine ) ) {
			$scope->rollback();
			$result['reason'] = 'lifecycle_persistence_failed';
			return $result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The locked jobs row is the ownership boundary.
		$updated = $this->wpdb->update(
			$this->table_name,
			array(
				'status'        => JobStatus::PROCESSING,
				'status_reason' => null,
			),
			array(
				'job_id' => $job_id,
				'status' => JobStatus::WAITING,
			),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( 1 !== (int) $updated ) {
			$scope->rollback();
			$result['reason'] = 'status_persistence_failed';
			return $result;
		}

		wp_cache_delete( $job_id, 'datamachine_engine_data' );
		if ( ! $scope->commit() ) {
			$scope->rollback();
			$result['reason'] = 'transaction_commit_failed';
			return $result;
		}
		$this->publish_committed_engine_data( $job_id, $engine );

		$result['success']   = true;
		$result['owned']     = true;
		$result['reason']    = 'claimed';
		$result['action_id'] = $action_id;
		return $result;
	}

	/** Atomically terminalize one exact gate only while it remains waiting. */
	public function timeout_webhook_gate( int $job_id, string $token ): array {
		if ( $job_id <= 0 || 1 !== preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return $this->status_transition_result( false, false, null, JobStatus::FAILED );
		}

		return $this->transition_terminal_job_status_result(
			$job_id,
			JobStatus::failed( 'webhook_gate_timeout' )->toString(),
			array(
				'mode'  => 'webhook_gate_timeout',
				'token' => $token,
			)
		);
	}

	/**
	 * Commit a pathless-child terminal transition while its recovery lease owns the locked row.
	 *
	 * @return array{success:bool,changed:bool,current_status:?string,status:string}
	 */
	// phpcs:disable Generic.Formatting.MultipleStatementAlignment,WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- Recovery receipts use descriptive keys.
	public function transition_recovery_owned_child( int $job_id, string $status, string $token, int $generation ): array {
		if ( ! JobStatus::isStatusFinal( $status ) || '' === $token || $generation <= 0 ) {
			return $this->status_transition_result( false, false, null, $status );
		}

		return $this->transition_terminal_job_status_result(
			$job_id,
			$status,
			array(
				'token'      => $token,
				'generation' => $generation,
				'mode'       => 'lease',
			)
		);
	}

	/** Commit a terminal execution result only while its recovery generation still owns the job. */
	public function transition_recovery_execution_owned_job( int $job_id, string $status, string $token, int $generation ): array {
		if ( ! JobStatus::isStatusFinal( $status ) || '' === $token || $generation <= 0 ) {
			return $this->status_transition_result( false, false, null, $status );
		}

		return $this->transition_terminal_job_status_result(
			$job_id,
			$status,
			array(
				'token'      => $token,
				'generation' => $generation,
				'mode'       => 'execution',
			)
		);
	}

	/**
	 * Terminalize an orphaned pending job, compare-and-set on the observed row state.
	 *
	 * The locked row must still be `pending`, carry the observed operation state and
	 * generation, and still yield the observed verdict from the pending-orphan policy
	 * (no future retry/throttle, no live enqueue lease). Any drift rolls back.
	 *
	 * @param int    $job_id                    Job ID.
	 * @param string $verdict                   PendingJobRecoveryPolicy verdict observed by the caller.
	 * @param string $observed_operation_state  Observed operation_state ('' for NULL).
	 * @param int    $observed_generation       Observed operation_generation.
	 * @param string $trigger                   Recovery initiator recorded in engine_data.
	 * @param int    $grace_seconds             Grace window the caller applied.
	 * @return array{success: bool, changed: bool, current_status: ?string, status: string}
	 */
	public function transition_orphaned_pending_job( int $job_id, string $verdict, string $observed_operation_state, int $observed_generation, string $trigger, int $grace_seconds ): array {
		if ( $job_id <= 0 || ! in_array( $verdict, PendingJobRecoveryPolicy::verdicts(), true ) ) {
			return $this->status_transition_result( false, false, null, JobStatus::FAILED );
		}

		return $this->transition_terminal_job_status_result(
			$job_id,
			PendingJobRecoveryPolicy::terminalStatus( $verdict ),
			array(
				'mode'            => 'pending_orphan',
				'verdict'         => $verdict,
				'operation_state' => $observed_operation_state,
				'generation'      => $observed_generation,
				'grace_seconds'   => max( 0, $grace_seconds ),
				'trigger'         => sanitize_key( $trigger ),
			)
		);
	}

	/** Commit a terminal direct-operation recovery only while the recorded action generation owns the row. */
	public function transition_missing_direct_operation( int $job_id, string $status, int $action_id, int $generation, string $token, string $trigger ): array {
		if ( ! JobStatus::isStatusFinal( $status ) || $action_id <= 0 || $generation <= 0 || '' === $token ) {
			return $this->status_transition_result( false, false, null, $status );
		}

		return $this->transition_terminal_job_status_result(
			$job_id,
			$status,
			array(
				'action_id'  => $action_id,
				'generation' => $generation,
				'token'      => $token,
				'trigger'    => sanitize_key( $trigger ),
				'mode'       => 'operation',
			)
		);
	}

	/** Terminalize an expired pending AI deferral only while its exact action receipt remains absent. */
	public function transition_expired_ai_deferral( int $job_id, string $status, array $ownership, string $trigger ): array {
		$action_id  = (int) ( $ownership['action_id'] ?? 0 );
		$generation = (int) ( $ownership['generation'] ?? 0 );
		$flow_step  = (string) ( $ownership['flow_step_id'] ?? '' );
		$retry_at   = (string) ( $ownership['next_retry_at'] ?? '' );
		if ( ! JobStatus::isStatusFinal( $status ) || $action_id <= 0 || $generation <= 0 || '' === $flow_step || '' === $retry_at ) {
			return $this->status_transition_result( false, false, null, $status );
		}

		return $this->transition_terminal_job_status_result(
			$job_id,
			$status,
			array(
				'action_id'     => $action_id,
				'generation'    => $generation,
				'flow_step_id'  => $flow_step,
				'next_retry_at' => $retry_at,
				'trigger'       => sanitize_key( $trigger ),
				'mode'          => 'ai_deferral',
			)
		);
	}

	/** Renew the exact recovery generation immediately before handler execution. */
	public function renew_recovery_execution_owner( int $job_id, string $token, int $generation ): bool {
		if ( $job_id <= 0 || '' === $token || $generation <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$scope = TransactionScope::begin( $this->wpdb );
		if ( null === $scope ) {
			return false;
		}

		$job   = $this->get_job_for_update( $job_id );
		$owner = array(
			'token'      => $token,
			'generation' => $generation,
			'mode'       => 'execution',
		);
		if ( ! is_array( $job ) || JobStatus::PROCESSING !== ( $job['status'] ?? '' ) || ! $this->terminal_recovery_owner_matches( $job, $owner ) ) {
			$scope->rollback();
			return false;
		}

		$engine = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
		$now    = time();
		$engine['scheduler_recovery']['state']        = 'running';
		$engine['scheduler_recovery']['heartbeat_at'] = gmdate( 'c', $now );
		$engine['scheduler_recovery']['expires_at']   = gmdate( 'c', $now + self::RECOVERY_LEASE_TTL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $this->wpdb->update(
			$this->table_name,
			array( 'engine_data' => wp_json_encode( $engine ) ),
			array(
				'job_id' => $job_id,
				'status' => JobStatus::PROCESSING,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		if ( 1 !== (int) $updated ) {
			$scope->rollback();
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$committed = $scope->commit();
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $job_id, 'datamachine_engine_data' );
		}
		return $committed;
	}

	/**
	 * Schedule and receipt one child requeue inside the recovery owner's locked transaction.
	 *
	 * The scheduler callback uses the same database transaction, so a crash or failed receipt
	 * rolls back both the Action Scheduler insert and the jobs-row mutation.
	 *
	 * @param callable():int $schedule Scheduler callback returning an action ID.
	 * @return array{success:bool,action_id:int,reason:string}
	 */
	public function commit_recovery_owned_requeue( int $job_id, string $token, int $generation, callable $schedule ): array {
		$result = array(
			'success'   => false,
			'action_id' => 0,
			'reason'    => 'lease_not_owned',
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$scope = TransactionScope::begin( $this->wpdb );
		if ( null === $scope ) {
			$result['reason'] = 'transaction_start_failed';
			return $result;
		}

		$job = $this->get_job_for_update( $job_id );
		if ( JobStatus::PROCESSING !== ( $job['status'] ?? '' ) || (int) ( $job['parent_job_id'] ?? 0 ) <= 0 || ! $this->renew_recovery_owner_on_locked_job( $job, $token, $generation ) ) {
			$scope->rollback();
			return $result;
		}

		$engine  = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
		unset( $engine['job_status_reason'] );
		$receipt = is_array( $engine['scheduler_recovery']['receipt'] ?? null ) ? $engine['scheduler_recovery']['receipt'] : array();
		if ( (int) ( $receipt['generation'] ?? 0 ) === $generation && (int) ( $receipt['action_id'] ?? 0 ) > 0 ) {
			$scope->rollback();
			return array(
				'success'   => true,
				'action_id' => (int) $receipt['action_id'],
				'reason'    => 'receipt_reused',
			);
		}

		try {
			$action_id = (int) $schedule();
		} catch ( \Throwable ) {
			$scope->rollback();
			$result['reason'] = 'scheduler_exception';
			return $result;
		}
		if ( $action_id <= 0 ) {
			$scope->rollback();
			$result['reason'] = 'schedule_failed';
			return $result;
		}
		if ( ! $this->recovery_owner_matches( $job, $token, $generation ) ) {
			$scope->rollback();
			$result['reason'] = 'lease_expired_after_schedule';
			return $result;
		}

		$engine['scheduler_recovery']['state']        = 'requeued';
		$engine['scheduler_recovery']['completed_at'] = gmdate( 'c' );
		$engine['scheduler_recovery']['receipt']      = array(
			'generation'   => $generation,
			'action_id'    => $action_id,
			'committed_at' => gmdate( 'c' ),
		);
		$run_lifecycle = is_array( $engine['run_lifecycle'] ?? null ) ? $engine['run_lifecycle'] : array();
		$run_lifecycle['run_id']        = (string) ( $run_lifecycle['run_id'] ?? 'job:' . $job_id );
		$run_lifecycle['job_id']        = $job_id;
		$run_lifecycle['attempt']       = max( 1, (int) ( $run_lifecycle['attempt'] ?? 1 ) );
		$run_lifecycle['replay_events'] = is_array( $run_lifecycle['replay_events'] ?? null ) ? array_values( $run_lifecycle['replay_events'] ) : array();
		$run_lifecycle['artifact_refs'] = is_array( $run_lifecycle['artifact_refs'] ?? null ) ? array_values( $run_lifecycle['artifact_refs'] ) : array();
		$run_lifecycle['updated_at']    = current_time( 'mysql', true );
		$engine['run_lifecycle']        = $run_lifecycle;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $this->wpdb->update(
			$this->table_name,
			array(
				'status'        => JobStatus::PENDING,
				'status_reason' => null,
				'engine_data'   => wp_json_encode( $engine ),
			),
			array(
				'job_id' => $job_id,
				'status' => JobStatus::PROCESSING,
			),
			array( '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( 1 !== (int) $updated ) {
			$scope->rollback();
			$result['reason'] = 'receipt_commit_failed';
			return $result;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! $scope->commit() ) {
			$scope->rollback();
			$result['reason'] = 'transaction_commit_failed';
			return $result;
		}

		wp_cache_delete( $job_id, 'datamachine_engine_data' );
		return array(
			'success'   => true,
			'action_id' => $action_id,
			'reason'    => 'requeued',
		);
	}
	// phpcs:enable Generic.Formatting.MultipleStatementAlignment,WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned

	/**
	 * Transition a job status with compare-and-set/idempotent lifecycle details.
	 *
	 * Non-terminal jobs may move to another non-terminal state or to a terminal
	 * state. Terminal jobs are immutable; repeating the same terminal state is an
	 * idempotent success that replays only missing post-commit accounting stages.
	 *
	 * @param int    $job_id        The job ID.
	 * @param string $status        The new status.
	 * @param bool   $require_final Whether to reject non-final statuses.
	 * @return array{success: bool, changed: bool, current_status: ?string, status: string}
	 */
	public function transition_job_status_result( int $job_id, string $status, bool $require_final = false ): array {

		if ( empty( $job_id ) ) {
			return array(
				'success'        => false,
				'changed'        => false,
				'current_status' => null,
				'status'         => $status,
			);
		}

		$job_status = JobStatus::fromString( $status );
		if ( ! $job_status->isCanonical() ) {
			return $this->status_transition_result( false, false, null, $status );
		}
		$is_final = $job_status->isFinal();
		if ( $require_final && ! $is_final ) {
			return array(
				'success'        => false,
				'changed'        => false,
				'current_status' => null,
				'status'         => $status,
			);
		}
		if ( $is_final ) {
			return $this->transition_terminal_job_status_result( $job_id, $status );
		}

		$scope = TransactionScope::begin( $this->wpdb );
		if ( null === $scope ) {
			return $this->status_transition_result( false, false, null, $status );
		}
		$job = $this->get_job_for_update( $job_id );
		if ( ! is_array( $job ) ) {
			$scope->rollback();
			return $this->status_transition_result( false, false, null, $status );
		}

		$current_status = is_string( $job['status'] ?? null ) ? $job['status'] : '';
		$status         = $job_status->getBaseStatus();
		$current_engine = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
		$current_reason = is_string( $current_engine['job_status_reason'] ?? null ) ? $current_engine['job_status_reason'] : null;
		if ( $current_status === $status && $current_reason === $job_status->getReason() ) {
			$scope->rollback();
			return $this->status_transition_result( true, false, $current_status, $status );
		}

		if ( JobStatus::isStatusFinal( $current_status ) ) {
			$scope->rollback();
			return $this->status_transition_result( false, false, $current_status, $status );
		}

		$engine  = $this->engine_data_with_status_reason( $current_engine, $job_status );
		$storage = $job_status->toStorage();
		$updated = $this->wpdb->update(
			$this->table_name,
			array(
				'status'        => $storage['status'],
				'status_reason' => $storage['status_reason'],
				'engine_data'   => wp_json_encode( $engine ),
			),
			array(
				'job_id' => $job_id,
				'status' => $current_status,
			),
			array( '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);

		if ( 1 !== (int) $updated || ! $scope->commit() ) {
			$scope->rollback();
			return $this->status_transition_result( false, false, $current_status, $status );
		}

		wp_cache_delete( $job_id, 'datamachine_engine_data' );
		( new RunLifecycleStore( $this ) )->mark_job_status( $job_id, $status );

		return array(
			'success'        => true,
			'changed'        => true,
			'current_status' => $current_status,
			'status'         => $status,
		);
	}

	/**
	 * Atomically prepare claim side effects and persist one terminal winner.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $requested_status Requested final status.
	 * @return array{success: bool, changed: bool, current_status: ?string, status: string}
	 */
	private function transition_terminal_job_status_result( int $job_id, string $requested_status, ?array $recovery_owner = null, bool $pending_direct_cancel = false ): array {
		$requested_job_status = JobStatus::fromString( $requested_status );
		if ( ! $requested_job_status->isCanonical() || ! $requested_job_status->isFinal() ) {
			return $this->status_transition_result( false, false, null, $requested_status );
		}
		if ( null === $recovery_owner && isset( self::$recovery_execution_fences[ $job_id ] ) ) {
			$fence_stack    = self::$recovery_execution_fences[ $job_id ];
			$recovery_owner = end( $fence_stack );
			$recovery_owner = is_array( $recovery_owner ) ? $recovery_owner : null;
		}
		if ( null !== self::$terminalizing_job ) {
			$job            = $this->get_job( $job_id );
			$current_status = is_array( $job ) && is_string( $job['status'] ?? null ) ? $job['status'] : null;
			return $this->status_transition_result( false, false, $current_status, $current_status ?? $requested_status );
		}

		self::$terminalizing_job = $job_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$scope = TransactionScope::begin( $this->wpdb );
		if ( null === $scope ) {
			self::$terminalizing_job = null;
			return $this->status_transition_result( false, false, null, $requested_status );
		}

		$job = $this->get_job_for_update( $job_id );
		if ( ! is_array( $job ) ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			return $this->status_transition_result( false, false, null, $requested_status );
		}
		if ( is_array( $recovery_owner ) && ! $this->terminal_recovery_owner_matches( $job, $recovery_owner ) ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			return $this->status_transition_result( false, false, (string) ( $job['status'] ?? '' ), $requested_status );
		}

		$current_status = is_string( $job['status'] ?? null ) ? $job['status'] : '';
		if ( $pending_direct_cancel && ( 'direct' !== (string) ( $job['flow_id'] ?? '' ) || JobStatus::PENDING !== $current_status || ! empty( $job['operation_effects_begun_at'] ) ) ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			return $this->status_transition_result( false, false, $current_status, $current_status );
		}
		if ( $current_status === $requested_job_status->getBaseStatus() ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			$this->reconcile_terminal_accounting( $job_id );
			return $this->status_transition_result( true, false, $current_status, $current_status );
		}
		if ( JobStatus::isStatusFinal( $current_status ) ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			$this->reconcile_terminal_accounting( $job_id );
			return $this->status_transition_result( false, false, $current_status, $current_status );
		}

		$status            = $requested_status;
		$requested_success = JobStatus::isStatusSuccess( $requested_status );
		try {
			/**
			 * Prepare required claim transitions inside the locked job transaction.
			 *
			 * Return WP_Error to roll back all claim and callback changes.
			 *
			 * @param string $status Current terminal status.
			 * @param int    $job_id Job ID.
			 * @param array  $job Locked job row.
			 */
			$prepared_status = apply_filters( 'datamachine_job_terminal_status', $status, $job_id, $job );
		} catch ( \Throwable $exception ) {
			$prepared_status = new \WP_Error(
				'terminal_preparation_exception',
				$exception->getMessage(),
				array( 'status' => JobStatus::failed( 'terminal_preparation_exception' )->toString() )
			);
		}

		if ( is_wp_error( $prepared_status ) ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			if ( ! $requested_success ) {
				return $this->status_transition_result( false, false, $current_status, $current_status );
			}
			$failure_data   = $prepared_status->get_error_data();
			$failure_status = is_array( $failure_data ) && is_string( $failure_data['status'] ?? null )
				? $failure_data['status']
				: JobStatus::failed( 'terminal_preparation_failed' )->toString();
			return $this->transition_job_status_result( $job_id, $failure_status, true );
		}

		$status = $this->normalize_prepared_terminal_status( $prepared_status );
		if ( $requested_success && ! JobStatus::isStatusSuccess( $status ) ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			$failure_status = JobStatus::isStatusFinal( $status )
				? $status
				: JobStatus::failed( 'terminal_preparation_failed' )->toString();
			return $this->transition_job_status_result( $job_id, $failure_status, true );
		}
		if ( ! $requested_success && JobStatus::isStatusSuccess( $status ) ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			return $this->status_transition_result( false, false, $current_status, $current_status );
		}

		if ( ! JobStatus::isStatusFinal( $status ) ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			return $this->status_transition_result( false, false, $current_status, $current_status );
		}
		$prepared_job_status = JobStatus::fromString( $status );
		if ( ! $prepared_job_status->isCanonical() ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			return $this->status_transition_result( false, false, $current_status, $current_status );
		}
		$status = $prepared_job_status->getBaseStatus();

		try {
			$accounting_context = apply_filters( 'datamachine_job_terminal_accounting_context', array(), $job_id, $status );
		} catch ( \Throwable ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			return $this->status_transition_result( false, false, $current_status, $current_status );
		}
		$processed_claim_count = is_array( $accounting_context ) ? max( 0, (int) ( $accounting_context['processed_claim_count'] ?? 0 ) ) : 0;
		if ( is_array( $recovery_owner ) ) {
			$latest_job  = $this->get_job_for_update( $job_id );
			$owner_mode  = (string) ( $recovery_owner['mode'] ?? '' );
			$owner_valid = 'lease' === $owner_mode
				? $this->renew_recovery_owner_on_locked_job( $latest_job, (string) ( $recovery_owner['token'] ?? '' ), (int) ( $recovery_owner['generation'] ?? 0 ) )
				: $this->terminal_recovery_owner_matches( $latest_job, $recovery_owner );
			if ( ! $owner_valid ) {
				$this->rollback_terminal_transition( $job_id, $scope );
				return $this->status_transition_result( false, false, $current_status, $current_status );
			}
			$job = $latest_job;
		}

		// The locked row makes this a non-retrying ownership CAS. Any failure rolls
		// back the whole callback/claim/job unit instead of retrying one statement.
		// phpcs:disable Generic.Formatting.MultipleStatementAlignment,WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned -- Terminal recovery receipt extends the existing update envelope.
		$storage     = $prepared_job_status->toStorage();
		$update_data = array(
			'status'                              => $storage['status'],
			'status_reason'                       => $storage['status_reason'],
			'completed_at'                        => current_time( 'mysql', true ),
			'terminal_accounting_state'           => 0,
			'terminal_accounting_owner'           => null,
			'terminal_accounting_claimed_at'      => null,
			'terminal_accounting_processed_count' => $processed_claim_count,
			'terminal_accounting_projection_failures' => 0,
		);
		$update_formats = array( '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d' );
		$engine = $this->engine_data_with_status_reason( is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array(), $prepared_job_status );
		$engine = WebhookCredentials::strip_from_job( (array) apply_filters( 'datamachine_job_terminal_engine_data', $engine, $job_id, $status ) );
		$update_data['engine_data'] = wp_json_encode( $engine );
		$update_formats[] = '%s';
		$owner_mode         = is_array( $recovery_owner ) ? (string) ( $recovery_owner['mode'] ?? '' ) : '';
		$operation_recovery    = 'operation' === $owner_mode;
		$ai_deferral_recovery  = 'ai_deferral' === $owner_mode;
		$webhook_gate_timeout  = 'webhook_gate_timeout' === $owner_mode;
		$pending_orphan        = 'pending_orphan' === $owner_mode;
		if ( $pending_direct_cancel || $operation_recovery || ( $pending_orphan && '' !== (string) ( $job['operation_state'] ?? '' ) ) ) {
			$update_data['operation_state']       = 'cancelled';
			$update_data['operation_claimed_at']  = null;
			$update_data['operation_claim_token'] = null;
			$update_data['operation_action_id']   = null;
			$update_data['operation_generation']  = max( 0, (int) ( $job['operation_generation'] ?? 0 ) ) + 1;
			array_push( $update_formats, '%s', '%s', '%s', '%d', '%d' );
		}
		if ( $operation_recovery ) {
			$engine['direct_operation_recovery'] = array(
				'schema'                        => 'datamachine.direct-operation-recovery.v1',
				'state'                         => 'terminalized',
				'trigger'                       => (string) ( $recovery_owner['trigger'] ?? '' ),
				'missing_action_id'             => (int) ( $recovery_owner['action_id'] ?? 0 ),
				'previous_operation_generation' => (int) ( $recovery_owner['generation'] ?? 0 ),
				'terminal_status'               => $status,
				'recovered_at'                  => gmdate( 'c' ),
			);
			$update_data['engine_data'] = wp_json_encode( $engine );
		}
		if ( $ai_deferral_recovery ) {
			$throttle = is_array( $engine['ai_concurrency_throttle'] ?? null ) ? $engine['ai_concurrency_throttle'] : array();
			$engine['ai_concurrency_history'] = array_slice(
				array_merge(
					is_array( $engine['ai_concurrency_history'] ?? null ) ? $engine['ai_concurrency_history'] : array(),
					array(
						array_merge(
							$throttle,
							array(
								'state'       => 'stranded',
								'reason'      => 'scheduler_action_missing',
								'recovered_at' => gmdate( 'c' ),
								'trigger'     => (string) ( $recovery_owner['trigger'] ?? '' ),
							)
						),
					)
				),
				-20
			);
			unset( $engine['ai_concurrency_throttle'], $engine['ai_concurrency_resume_ownership'] );
			$update_data['engine_data'] = wp_json_encode( $engine );
		}
		if ( $webhook_gate_timeout ) {
			$engine['webhook_gate']['status']       = 'timed_out';
			$engine['webhook_gate']['timed_out_at'] = gmdate( 'c' );
			$update_data['engine_data']              = wp_json_encode( $engine );
		}
		if ( $pending_orphan ) {
			$engine['pending_orphan_recovery'] = array(
				'schema'                     => 'datamachine.pending-orphan-recovery.v1',
				'verdict'                    => (string) ( $recovery_owner['verdict'] ?? '' ),
				'trigger'                    => (string) ( $recovery_owner['trigger'] ?? '' ),
				'previous_operation_state'   => (string) ( $recovery_owner['operation_state'] ?? '' ),
				'previous_operation_generation' => (int) ( $recovery_owner['generation'] ?? 0 ),
				'grace_seconds'              => (int) ( $recovery_owner['grace_seconds'] ?? 0 ),
				'recovered_at'               => gmdate( 'c' ),
			);
			$update_data['engine_data'] = wp_json_encode( $engine );
		}
		if ( is_array( $recovery_owner ) && ! $operation_recovery && ! $ai_deferral_recovery && ! $webhook_gate_timeout && ! $pending_orphan ) {
			$engine['scheduler_recovery']['state']        = 'terminalized';
			$engine['scheduler_recovery']['completed_at'] = gmdate( 'c' );
			$engine['scheduler_recovery']['receipt']      = array(
				'generation'      => (int) ( $recovery_owner['generation'] ?? 0 ),
				'terminal_status' => $status,
				'committed_at'    => gmdate( 'c' ),
			);
			$update_data['engine_data'] = wp_json_encode( $engine );
		}
		// phpcs:enable Generic.Formatting.MultipleStatementAlignment,WordPress.Arrays.MultipleStatementAlignment.DoubleArrowNotAligned
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $this->wpdb->update(
			$this->table_name,
			$update_data,
			array(
				'job_id' => $job_id,
				'status' => $current_status,
			),
			$update_formats,
			array( '%d', '%s' )
		);
		if ( 1 !== $updated ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			$winner        = $this->get_job( $job_id );
			$winner_status = is_array( $winner ) && is_string( $winner['status'] ?? null ) ? $winner['status'] : $current_status;
			return $this->status_transition_result( false, false, $winner_status, $winner_status );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$committed = $scope->commit();

		self::$terminalizing_job = null;
		if ( ! $committed ) {
			$this->rollback_terminal_transition( $job_id, $scope );
			$winner        = $this->get_job( $job_id );
			$winner_status = is_array( $winner ) && is_string( $winner['status'] ?? null ) ? $winner['status'] : $current_status;
			return $this->status_transition_result( $status === $winner_status, false, $winner_status, $winner_status );
		}
		wp_cache_delete( $job_id, 'datamachine_engine_data' );

		$this->reconcile_terminal_accounting( $job_id );

		return $this->status_transition_result( true, true, $current_status, $status );
	}

	/** Treat non-string terminal status filter results as invalid. */
	private function normalize_prepared_terminal_status( mixed $status ): string {
		return is_string( $status ) ? $status : '';
	}

	/** Keep status detail structured and clear stale detail on later transitions. */
	private function engine_data_with_status_reason( array $engine, JobStatus $status ): array {
		if ( $status->hasReason() ) {
			$engine['job_status_reason'] = $status->getReason();
		} else {
			unset( $engine['job_status_reason'] );
		}
		return $engine;
	}

	/**
	 * Replay missing terminal post-commit accounting stages.
	 *
	 * One leased owner executes each ordered core stage. A process that dies while
	 * owning a stage leaves the state incomplete; another process can reclaim the
	 * lease and safely repeat that idempotent stage. Public extension hooks run
	 * only after all core stages and are best-effort rather than exactly-once.
	 *
	 * @return array{success:bool,job_id:int,status:?string,state:?int,stage:?string,in_progress:bool,complete:bool,errors:array}
	 */
	public function reconcile_terminal_accounting( int $job_id ): array {
		$job    = $this->get_job( $job_id );
		$status = is_array( $job ) && is_string( $job['status'] ?? null ) ? $job['status'] : null;
		$state  = is_array( $job ) && null !== ( $job['terminal_accounting_state'] ?? null ) ? (int) $job['terminal_accounting_state'] : null;

		if ( null === $status || ! JobStatus::isStatusFinal( $status ) || null === $state ) {
			return $this->terminal_accounting_result( false, $job_id, $status, $state, null, false, array( $this->terminal_accounting_error( 'validation', 'invalid_terminal_receipt', 'Job is not a receipted terminal row.' ) ) );
		}

		while ( $state < self::TERMINAL_ACCOUNTING_NOTIFY ) {
			$stage = (string) $this->terminal_accounting_stage_name( $state );
			$token = $this->claim_terminal_accounting_stage( $job_id, $state );
			if ( null === $token ) {
				$current = $this->get_terminal_accounting_state( $job_id );
				if ( null !== $current && $current > $state ) {
					$state = $current;
					continue;
				}
				return $this->terminal_accounting_result( false, $job_id, $status, $current, $stage, true );
			}

			$errors = $this->execute_terminal_accounting_stage( $stage, $job );
			if ( ! empty( $errors ) ) {
				$this->release_terminal_accounting_stage( $job_id, $state, $token );
				return $this->terminal_accounting_result( false, $job_id, $status, $state, $stage, false, $errors );
			}

			if ( ! $this->complete_terminal_accounting_stage( $job_id, $state, $token ) ) {
				$current = $this->get_terminal_accounting_state( $job_id );
				if ( null === $current || $current <= $state ) {
					return $this->terminal_accounting_result( false, $job_id, $status, $current, $stage, true );
				}
			}
			++$state;
		}

		if ( self::TERMINAL_ACCOUNTING_NOTIFY === $state ) {
			$stage = (string) $this->terminal_accounting_stage_name( $state );
			$token = $this->claim_terminal_accounting_stage( $job_id, $state );
			if ( null === $token ) {
				$current = $this->get_terminal_accounting_state( $job_id );
				return self::TERMINAL_ACCOUNTING_COMPLETE === $current
					? $this->terminal_accounting_result( true, $job_id, $status, $current )
					: $this->terminal_accounting_result( false, $job_id, $status, $current, $stage, true );
			}

			if ( ! $this->complete_terminal_accounting_stage( $job_id, $state, $token ) ) {
				return $this->terminal_accounting_result( false, $job_id, $status, $this->get_terminal_accounting_state( $job_id ), $stage, true );
			}

			$errors = array();
			foreach ( array( 'datamachine_job_terminal_committed', 'datamachine_job_complete' ) as $hook ) {
				try {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The bounded literal set contains only Data Machine lifecycle actions.
					do_action( $hook, $job_id, $status );
				} catch ( \Throwable $exception ) {
					$errors[] = $this->terminal_accounting_error( $stage, 'extension_notification_failed', $exception->getMessage(), $hook );
				}
			}
			return $this->terminal_accounting_result( true, $job_id, $status, self::TERMINAL_ACCOUNTING_COMPLETE, null, false, $errors );
		}

		return $this->terminal_accounting_result( true, $job_id, $status, $state );
	}

	/** Execute one safely replayable core accounting stage. */
	private function execute_terminal_accounting_stage( string $stage, array $job ): array {
		$job_id       = (int) $job['job_id'];
		$status       = (string) $job['status'];
		$completed_at = is_string( $job['completed_at'] ?? null ) ? $job['completed_at'] : null;

		$reason         = (string) ( $job['status_reason'] ?? $job['engine_data']['job_status_reason'] ?? '' );
		$display_status = '' === $reason ? $status : $status . ' - ' . $reason;

		if ( 'run_metrics' === $stage ) {
			$completed = RunMetrics::complete( $job_id, $display_status, $completed_at, max( 0, (int) ( $job['terminal_accounting_processed_count'] ?? 0 ) ) );
			return $completed ? array() : array( $this->terminal_accounting_error( $stage, 'run_metrics_failed', 'Run metrics completion failed.' ) );
		}

		if ( 'core_callbacks' === $stage ) {
			try {
				$callbacks = apply_filters( 'datamachine_job_terminal_core_callbacks', array(), $job_id, $status );
			} catch ( \Throwable $exception ) {
				return array( $this->terminal_accounting_error( $stage, 'core_callback_registry_failed', $exception->getMessage() ) );
			}
			$errors = array();
			foreach ( is_array( $callbacks ) ? $callbacks : array() as $callback_id => $callback ) {
				if ( ! is_callable( $callback ) ) {
					$errors[] = $this->terminal_accounting_error( $stage, 'invalid_core_callback', 'Registered core callback is not callable.', (string) $callback_id );
					continue;
				}
				try {
					$result = call_user_func( $callback, $job_id, $status );
					if ( false === $result ) {
						$errors[] = $this->terminal_accounting_error( $stage, 'core_callback_failed', 'Core callback returned false.', (string) $callback_id );
					}
				} catch ( \Throwable $exception ) {
					$errors[] = $this->terminal_accounting_error( $stage, 'core_callback_exception', $exception->getMessage(), (string) $callback_id );
				}
			}
			return $errors;
		}

		if ( 'run_lifecycle' === $stage ) {
			$completed = ( new RunLifecycleStore( $this ) )->mark_job_status( $job_id, $display_status, $completed_at );
			return $completed ? array() : array( $this->terminal_accounting_error( $stage, 'run_lifecycle_failed', 'Run lifecycle completion failed.' ) );
		}

		return array( $this->terminal_accounting_error( $stage, 'unknown_stage', 'Unknown terminal accounting stage.' ) );
	}

	/** Claim the current ordered stage, reclaiming an expired owner lease. */
	private function claim_terminal_accounting_stage( int $job_id, int $state ): ?string {
		$lease_seconds = 30;
		$claimed_at    = current_time( 'mysql', true );
		$lease_cutoff  = gmdate( 'Y-m-d H:i:s', time() - $lease_seconds );
		$token         = bin2hex( random_bytes( 16 ) );
		$query         = $this->wpdb->prepare(
			'UPDATE %i SET terminal_accounting_owner = %s, terminal_accounting_claimed_at = %s WHERE job_id = %d AND terminal_accounting_state = %d AND (terminal_accounting_owner IS NULL OR terminal_accounting_claimed_at IS NULL OR terminal_accounting_claimed_at < %s)',
			$this->table_name,
			$token,
			$claimed_at,
			$job_id,
			$state,
			$lease_cutoff
		);
		// phpcs:disable WordPress.DB.PreparedSQL -- The query variable is fully prepared immediately above.
		$claimed = 1 === (int) $this->wpdb->query( $query );
		// phpcs:enable WordPress.DB.PreparedSQL
		return $claimed ? $token : null;
	}

	/** Advance one stage only when the caller still owns it. */
	private function complete_terminal_accounting_stage( int $job_id, int $state, string $token ): bool {
		$query = $this->wpdb->prepare(
			'UPDATE %i SET terminal_accounting_state = %d, terminal_accounting_owner = NULL, terminal_accounting_claimed_at = NULL, terminal_accounting_projection_failures = 0 WHERE job_id = %d AND terminal_accounting_state = %d AND terminal_accounting_owner = %s',
			$this->table_name,
			$state + 1,
			$job_id,
			$state,
			$token
		);
		// phpcs:disable WordPress.DB.PreparedSQL -- The query variable is fully prepared immediately above.
		$completed = 1 === (int) $this->wpdb->query( $query );
		// phpcs:enable WordPress.DB.PreparedSQL
		return $completed;
	}

	/** Record projection failures without marking unfinished accounting complete. */
	private function release_terminal_accounting_stage( int $job_id, int $state, string $token ): void {
		$is_projection = in_array( $state, array( self::TERMINAL_ACCOUNTING_METRICS, self::TERMINAL_ACCOUNTING_LIFECYCLE ), true );
		$query         = $this->wpdb->prepare(
			'UPDATE %i SET terminal_accounting_owner = NULL, terminal_accounting_claimed_at = NULL, terminal_accounting_projection_failures = CASE WHEN terminal_accounting_projection_failures < %d THEN terminal_accounting_projection_failures + %d ELSE terminal_accounting_projection_failures END WHERE job_id = %d AND terminal_accounting_state = %d AND terminal_accounting_owner = %s',
			$this->table_name,
			self::TERMINAL_PROJECTION_MAX_FAILURES,
			$is_projection ? 1 : 0,
			$job_id,
			$state,
			$token
		);
		// phpcs:disable WordPress.DB.PreparedSQL -- The query variable is fully prepared immediately above.
		$this->wpdb->query( $query );
		// phpcs:enable WordPress.DB.PreparedSQL
	}

	private function get_terminal_accounting_state( int $job_id ): ?int {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The query is prepared immediately below with typed placeholders.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table identifier and job ID use typed placeholders.
		$query = $this->wpdb->prepare( 'SELECT terminal_accounting_state FROM %i WHERE job_id = %d', $this->table_name, $job_id );
		// phpcs:disable WordPress.DB.PreparedSQL -- The query variable is fully prepared immediately above.
		$state = $this->wpdb->get_var( $query );
		// phpcs:enable WordPress.DB.PreparedSQL

		return null === $state ? null : (int) $state;
	}

	private function terminal_accounting_stage_name( int $state ): ?string {
		return array(
			self::TERMINAL_ACCOUNTING_METRICS   => 'run_metrics',
			self::TERMINAL_ACCOUNTING_CORE      => 'core_callbacks',
			self::TERMINAL_ACCOUNTING_LIFECYCLE => 'run_lifecycle',
			self::TERMINAL_ACCOUNTING_NOTIFY    => 'extension_notifications',
		)[ $state ] ?? null;
	}

	private function terminal_accounting_error( string $stage, string $code, string $message, ?string $callback = null ): array {
		return array_filter(
			array(
				'stage'    => $stage,
				'code'     => $code,
				'message'  => $message,
				'callback' => $callback,
			),
			static fn( mixed $value ): bool => null !== $value
		);
	}

	/**
	 * Build a machine-readable terminal accounting result.
	 *
	 * @return array{success: bool, job_id: int, status: string|null, state: int|null, stage: string|null, in_progress: bool, complete: bool, errors: array}
	 */
	private function terminal_accounting_result( bool $success, int $job_id, ?string $status, ?int $state, ?string $stage = null, bool $in_progress = false, array $errors = array() ): array {
		return array(
			'success'     => $success,
			'job_id'      => $job_id,
			'status'      => $status,
			'state'       => $state,
			'stage'       => $stage,
			'in_progress' => $in_progress,
			'complete'    => self::TERMINAL_ACCOUNTING_COMPLETE === $state,
			'errors'      => $errors,
		);
	}

	/**
	 * Read and decode one job while holding its row lock.
	 *
	 * @param int $job_id Job ID.
	 * @return array|null Locked job row.
	 */
	private function get_job_for_update( int $job_id ): ?array {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table identifier uses %i; value uses a typed placeholder.
		$query = $this->wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %d FOR UPDATE', $this->table_name, $job_id );
		// phpcs:disable WordPress.DB.PreparedSQL -- The query variable is fully prepared immediately above.
		$job = $this->wpdb->get_row( $query, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL
		if ( is_array( $job ) && isset( $job['engine_data'] ) && is_string( $job['engine_data'] ) ) {
			$decoded = json_decode( $job['engine_data'], true );
			if ( JSON_ERROR_NONE === json_last_error() ) {
				$job['engine_data'] = is_array( $decoded ) ? WebhookCredentials::strip_from_job( $decoded ) : $decoded;
			}
		}

		return is_array( $job ) ? $job : null;
	}

	/** Check the exact unexpired recovery fence on a locked jobs row. */
	private function recovery_owner_matches( ?array $job, string $token, int $generation ): bool {
		if ( ! is_array( $job ) || '' === $token || $generation <= 0 ) {
			return false;
		}

		$engine = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
		$lease  = is_array( $engine['scheduler_recovery'] ?? null ) ? $engine['scheduler_recovery'] : array();
		$expiry = strtotime( (string) ( $lease['expires_at'] ?? '' ) );

		return 'claimed' === (string) ( $lease['state'] ?? '' )
			&& (int) ( $lease['generation'] ?? 0 ) === $generation
			&& hash_equals( $token, (string) ( $lease['token'] ?? '' ) )
			&& false !== $expiry
			&& time() < $expiry;
	}

	/** Validate either a recovery lease owner or a committed recovery action owner. */
	private function terminal_recovery_owner_matches( ?array $job, array $owner ): bool {
		if ( ! is_array( $job ) ) {
			return false;
		}

		$token      = (string) ( $owner['token'] ?? '' );
		$generation = (int) ( $owner['generation'] ?? 0 );
		$mode       = (string) ( $owner['mode'] ?? '' );
		if ( 'operation' === $mode ) {
			return $this->missing_direct_operation_owner_matches( $job, (int) ( $owner['action_id'] ?? 0 ), $generation, $token );
		}
		if ( 'ai_deferral' === $mode ) {
			return $this->expired_ai_deferral_owner_matches( $job, $owner );
		}
		if ( 'pending_orphan' === $mode ) {
			return $this->pending_orphan_owner_matches( $job, $owner );
		}
		if ( 'webhook_gate_timeout' === $mode ) {
			$engine = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
			$gate   = is_array( $engine['webhook_gate'] ?? null ) ? $engine['webhook_gate'] : array();
			return JobStatus::WAITING === (string) ( $job['status'] ?? '' )
				&& 'waiting' === (string) ( $gate['status'] ?? '' )
				&& '' !== $token
				&& hash_equals( $token, (string) ( $gate['token'] ?? '' ) );
		}
		if ( 'execution' !== $mode ) {
			return $this->recovery_owner_matches( $job, $token, $generation );
		}

		$engine = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
		return ChildJobRecoveryPolicy::recoveryExecutionMatches( $engine, $generation, $token );
	}

	/** Re-verify, on the locked row, the pending-orphan verdict the caller observed. */
	private function pending_orphan_owner_matches( ?array $job, array $owner ): bool {
		if ( ! is_array( $job ) || JobStatus::PENDING !== (string) ( $job['status'] ?? '' ) ) {
			return false;
		}

		$engine = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
		// Live scheduler evidence is checked by the caller; every row-local guard is re-run here.
		$diagnosis = PendingJobRecoveryPolicy::diagnose( $job, $engine, array(), time(), (int) ( $owner['grace_seconds'] ?? 0 ) );

		return (string) ( $owner['verdict'] ?? '' ) === $diagnosis['verdict']
			&& (string) ( $owner['operation_state'] ?? '' ) === (string) ( $job['operation_state'] ?? '' )
			&& (int) ( $owner['generation'] ?? 0 ) === (int) ( $job['operation_generation'] ?? 0 );
	}

	/** Validate an expired AI receipt and prove its exact scheduler action is absent. */
	private function expired_ai_deferral_owner_matches( ?array $job, array $owner ): bool {
		if ( ! is_array( $job ) || JobStatus::PENDING !== (string) ( $job['status'] ?? '' ) ) {
			return false;
		}

		$engine     = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
		$throttle   = is_array( $engine['ai_concurrency_throttle'] ?? null ) ? $engine['ai_concurrency_throttle'] : array();
		$resume     = is_array( $engine['ai_concurrency_resume_ownership'] ?? null ) ? $engine['ai_concurrency_resume_ownership'] : array();
		$action_id  = (int) ( $owner['action_id'] ?? 0 );
		$generation = (int) ( $owner['generation'] ?? 0 );
		$flow_step  = (string) ( $owner['flow_step_id'] ?? '' );
		$retry_at   = (string) ( $owner['next_retry_at'] ?? '' );
		$retry_time = strtotime( $retry_at );

		$throttle_state = (string) ( $throttle['state'] ?? 'deferred' );
		$owner_matches  = 0 < $generation
			&& (int) ( $throttle['resume_generation'] ?? 0 ) === $generation
			&& 'scheduled' === (string) ( $resume['status'] ?? '' )
			&& (int) ( $resume['action_id'] ?? 0 ) === $action_id
			&& (int) ( $resume['generation'] ?? 0 ) === $generation
			&& (string) ( $resume['flow_step_id'] ?? '' ) === $flow_step;

		if ( 'deferred' !== $throttle_state
			|| 0 >= $action_id
			|| (int) ( $throttle['action_id'] ?? 0 ) !== $action_id
			|| (string) ( $throttle['flow_step_id'] ?? '' ) !== $flow_step
			|| (string) ( $throttle['next_retry_at'] ?? '' ) !== $retry_at
			|| false === $retry_time
			|| $retry_time >= time()
			|| ! $owner_matches
		) {
			return false;
		}

		$actions_table          = $this->wpdb->prefix . 'actionscheduler_actions';
		$this->wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Exact receipt absence is the recovery ownership fence.
		$exists = $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT action_id FROM %i WHERE action_id = %d LIMIT 1', $actions_table, $action_id ) );
		return null === $exists && '' === $this->database_error();
	}

	/** Read the error from the most recent database operation. */
	private function database_error(): string {
		return (string) $this->wpdb->last_error;
	}

	/** Validate the exact durable direct-operation receipt on a locked jobs row. */
	private function missing_direct_operation_owner_matches( ?array $job, int $action_id, int $generation, string $token ): bool {
		return is_array( $job )
			&& 'direct' === (string) ( $job['flow_id'] ?? '' )
			&& JobStatus::PROCESSING === (string) ( $job['status'] ?? '' )
			&& 'enqueued' === (string) ( $job['operation_state'] ?? '' )
			&& $action_id > 0
			&& (int) ( $job['operation_action_id'] ?? 0 ) === $action_id
			&& $generation > 0
			&& (int) ( $job['operation_generation'] ?? 0 ) === $generation
			&& '' !== $token
			&& hash_equals( $token, (string) ( $job['operation_claim_token'] ?? '' ) );
	}

	/** Atomically renew an exact recovery owner while its jobs row is locked. */
	private function renew_recovery_owner_on_locked_job( ?array &$job, string $token, int $generation ): bool {
		if ( ! $this->recovery_owner_matches( $job, $token, $generation ) ) {
			return false;
		}

		$engine = is_array( $job['engine_data'] ?? null ) ? $job['engine_data'] : array();
		$now    = time();

		$engine['scheduler_recovery']['renewed_at'] = gmdate( 'c', $now );
		$engine['scheduler_recovery']['expires_at'] = gmdate( 'c', $now + self::RECOVERY_LEASE_TTL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Locked transactional lease renewal.
		$updated = $this->wpdb->update(
			$this->table_name,
			array( 'engine_data' => wp_json_encode( $engine ) ),
			array(
				'job_id' => (int) $job['job_id'],
				'status' => JobStatus::PROCESSING,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		if ( 1 !== (int) $updated ) {
			return false;
		}

		$job['engine_data'] = $engine;
		return true;
	}

	/** Roll back a terminal ownership boundary and clear request-shared state. */
	private function rollback_terminal_transition( int $job_id, TransactionScope $scope ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$scope->rollback();
		wp_cache_delete( $job_id, 'datamachine_engine_data' );
		self::$terminalizing_job = null;
		do_action( 'datamachine_job_terminal_rolled_back', $job_id );
	}

	/**
	 * Build the canonical status transition result envelope.
	 *
	 * @return array{success: bool, changed: bool, current_status: string|null, status: string}
	 */
	private function status_transition_result( bool $success, bool $changed, ?string $current_status, string $status ): array {
		return array(
			'success'        => $success,
			'changed'        => $changed,
			'current_status' => $current_status,
			'status'         => $status,
		);
	}

	// ---------------------------------------------------------------------
	// Flow health
	// ---------------------------------------------------------------------

	/**
	 * Get flows with consecutive failures or no_items above threshold.
	 *
	 * Uses cached flow health data when available.
	 * Only checks database flows (numeric IDs), not direct execution jobs.
	 *
	 * @param int $threshold Minimum consecutive count to flag as problem.
	 * @return array Array of [flow_id => counts_array] for problem flows.
	 */
	public function get_problem_flow_ids( int $threshold = 3 ): array {
		// phpcs:disable WordPress.DB.PreparedSQL -- Query is prepared below with repository table name.
		$query = $this->wpdb->prepare(
			"SELECT DISTINCT flow_id FROM %i WHERE flow_id != 'direct' AND flow_id REGEXP '^[0-9]+$'",
			$this->table_name
		);

		$flow_ids = $this->wpdb->get_col( $query );
		// phpcs:enable WordPress.DB.PreparedSQL

		if ( empty( $flow_ids ) ) {
			return array();
		}

		$problem_flows = array();

		foreach ( $flow_ids as $flow_id ) {
			$counts = $this->get_flow_health( $flow_id );

			if ( $counts['consecutive_failures'] >= $threshold || $counts['consecutive_no_items'] >= $threshold ) {
				$problem_flows[ $flow_id ] = $counts;
			}
		}

		return $problem_flows;
	}

	/**
	 * Get recent jobs for a flow (limited).
	 *
	 * @param int|string $flow_id Flow ID.
	 * @param int        $limit   Max jobs to return.
	 * @return array Recent jobs, newest first.
	 */
	public function get_recent_jobs_for_flow( int|string $flow_id, int $limit = 10 ): array {
		if ( empty( $flow_id ) ) {
			return array();
		}

		if ( is_numeric( $flow_id ) && (int) $flow_id <= 0 ) {
			return array();
		}

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$results = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE flow_id = %s ORDER BY created_at DESC LIMIT %d',
				$this->table_name,
				(string) $flow_id,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		return array_map( $this->redact_raw_job( ... ), $results ? $results : array() );
	}

	/** Keep the JSON column type for callers of the legacy flow-job queries. */
	private function redact_raw_job( array $row ): array {
		if ( is_string( $row['engine_data'] ?? null ) && '' !== $row['engine_data'] ) {
			$engine = json_decode( $row['engine_data'], true );
			if ( ! is_array( $engine ) ) {
				$row['engine_data'] = null;
			} else {
				$safe = WebhookCredentials::strip_from_job( $engine );
				if ( $safe !== $engine ) {
					$row['engine_data'] = wp_json_encode( $safe );
				}
			}
		}
		return $row;
	}

	/**
	 * Get cached flow health or compute if missing.
	 *
	 * @param int|string $flow_id Flow ID.
	 * @return array Counts array.
	 */
	public function get_flow_health( int|string $flow_id ): array {
		$cached = $this->get_flow_health_cache( $flow_id );
		if ( false !== $cached ) {
			return $cached;
		}

		$counts = $this->compute_consecutive_counts( $flow_id );
		$this->set_flow_health_cache( $flow_id, $counts );

		return $counts;
	}

	/**
	 * Update flow health cache when a job completes.
	 *
	 * Called via datamachine_job_complete hook.
	 *
	 * @param int    $job_id Job ID that completed.
	 * @param string $status Final status.
	 */
	public function update_flow_health_cache( int $job_id, string $status ): void {
		$job = $this->get_job( $job_id );
		if ( ! $job ) {
			return;
		}

		$flow_id = $job['flow_id'];

		// Skip direct execution jobs
		if ( ( ! is_string( $flow_id ) && ! is_int( $flow_id ) ) || ! is_numeric( $flow_id ) ) {
			return;
		}

		// Compute fresh counts and cache
		$counts = $this->compute_consecutive_counts( $flow_id );
		$this->set_flow_health_cache( $flow_id, $counts );
	}

	/**
	 * Get flow health from transient cache.
	 *
	 * @param int|string $flow_id Flow ID.
	 * @return array|false Cached counts or false if not cached.
	 */
	private function get_flow_health_cache( int|string $flow_id ): array|false {
		return get_transient( "datamachine_flow_health_{$flow_id}" );
	}

	/**
	 * Set flow health in transient cache.
	 *
	 * @param int|string $flow_id Flow ID.
	 * @param array      $counts  Counts to cache.
	 */
	private function set_flow_health_cache( int|string $flow_id, array $counts ): void {
		set_transient( "datamachine_flow_health_{$flow_id}", $counts, DAY_IN_SECONDS );
	}

	/**
	 * Compute consecutive counts from recent job history.
	 *
	 * @param int|string $flow_id Flow ID.
	 * @return array Counts array.
	 */
	private function compute_consecutive_counts( int|string $flow_id ): array {
		$jobs = $this->get_recent_jobs_for_flow( $flow_id, 10 );

		$result = array(
			'consecutive_failures' => 0,
			'consecutive_no_items' => 0,
			'latest_job'           => $jobs[0] ?? null,
		);

		if ( empty( $jobs ) ) {
			return $result;
		}

		// Count consecutive failures from most recent
		foreach ( $jobs as $job ) {
			if ( JobStatus::isStatusFailure( $job['status'] ) ) {
				++$result['consecutive_failures'];
			} else {
				break;
			}
		}

		// Count consecutive no_items from most recent
		foreach ( $jobs as $job ) {
			if ( str_starts_with( $job['status'], 'completed_no_items' ) ) {
				++$result['consecutive_no_items'];
			} else {
				break;
			}
		}

		return $result;
	}

	// ---------------------------------------------------------------------
	// Schema
	// ---------------------------------------------------------------------

	public static function create_table() {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'datamachine_jobs';
		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// pipeline_id and flow_id are VARCHAR to support multiple execution modes:
		// - Numeric string: database flow execution (e.g. '123')
		// - 'direct': ephemeral workflow execution
		// - NULL: job execution without pipeline/flow context
		// Keep the shipped width during the data migration; values are bounded base states.
		$sql = "CREATE TABLE $table_name (
            job_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            agent_id bigint(20) unsigned DEFAULT NULL,
            pipeline_id varchar(20) NULL DEFAULT NULL,
            flow_id varchar(20) NULL DEFAULT NULL,
            source varchar(50) NOT NULL DEFAULT 'pipeline',
            label varchar(255) NULL DEFAULT NULL,
            parent_job_id bigint(20) unsigned NULL DEFAULT NULL,
            status varchar(255) NOT NULL,
            status_reason longtext NULL,
            engine_data longtext NULL,
            task_type varchar(100) NULL DEFAULT NULL,
            handler_slug varchar(100) NULL DEFAULT NULL,
            idempotency_key varchar(191) NULL DEFAULT NULL,
			request_fingerprint char(64) NULL DEFAULT NULL,
			operation_state varchar(32) NULL DEFAULT NULL,
			operation_step_id varchar(191) NULL DEFAULT NULL,
			operation_claimed_at datetime NULL DEFAULT NULL,
			operation_claim_token varchar(64) NULL DEFAULT NULL,
			operation_generation bigint(20) unsigned NOT NULL DEFAULT 0,
			operation_action_id bigint(20) unsigned NULL DEFAULT NULL,
			operation_ref_hash char(64) NULL DEFAULT NULL,
			operation_effects_begun_at datetime NULL DEFAULT NULL,
			operation_envelope longtext NULL,
			execution_authority longtext NULL,
			terminal_accounting_state tinyint(3) unsigned NULL DEFAULT NULL,
			terminal_accounting_owner varchar(64) NULL DEFAULT NULL,
			terminal_accounting_claimed_at datetime NULL DEFAULT NULL,
			terminal_accounting_processed_count int(10) unsigned NOT NULL DEFAULT 0,
			terminal_accounting_projection_failures tinyint(3) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at datetime NULL DEFAULT NULL,
            PRIMARY KEY  (job_id),
            KEY status (status),
            KEY pipeline_id (pipeline_id),
            KEY flow_id (flow_id),
            KEY source (source),
            KEY parent_job_id (parent_job_id),
            KEY user_id (user_id),
            KEY agent_id (agent_id),
            KEY idx_task_type (task_type, source),
            KEY idx_handler_slug (handler_slug),
            KEY idx_created_at (created_at),
            KEY idx_flow_created (flow_id, created_at),
            KEY idx_status_created (status(50), created_at),
			KEY idx_source_created (source, created_at),
			KEY idx_terminal_accounting (terminal_accounting_state, job_id),
			UNIQUE KEY idx_idempotency_key (idempotency_key),
			UNIQUE KEY idx_operation_ref_hash (operation_ref_hash)
        ) $charset_collate;";

		dbDelta( $sql );

		do_action(
			'datamachine_log',
			'debug',
			'Created jobs database table with pipeline+flow architecture',
			array(
				'table_name' => $table_name,
				'action'     => 'create_table',
			)
		);
	}
}
