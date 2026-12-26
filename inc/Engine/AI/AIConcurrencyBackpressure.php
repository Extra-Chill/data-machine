<?php
/**
 * Pure policy for pipeline AI concurrency backpressure.
 *
 * @package DataMachine\Engine\AI
 */

namespace DataMachine\Engine\AI;

use DataMachine\Core\EngineData;

defined( 'ABSPATH' ) || exit;

class AIConcurrencyBackpressure {
	public const RESUME_HOOK = 'datamachine_resume_ai_step';

	/**
	 * Stable Action Scheduler group shared by every resume continuation.
	 *
	 * Job/step/generation identity lives in the action args (and in the
	 * OWNERSHIP_KEY engine-data projection), never in the group slug: Action
	 * Scheduler never deletes group rows, so a per-generation group leaked one
	 * permanent `actionscheduler_groups` row per resumed job (#3943).
	 */
	public const RESUME_GROUP = 'data-machine-ai-resume';

	/** Engine-data key holding the live resume generation's ownership state. */
	public const OWNERSHIP_KEY = 'ai_concurrency_resume_ownership';

	/**
	 * Action Scheduler priority of a woken continuation (lower runs first).
	 *
	 * Only woken actions get it: at most one is created per released slot, so
	 * they jump the overdue backlog without starving other work. It also marks
	 * the row as woken for the selection and slot-hold queries.
	 */
	public const WOKEN_PRIORITY = 5;

	/**
	 * How long (seconds) after its due time a pending woken action may still
	 * hold a free slot. Bounds the idle capacity a lost or slow wake can cost.
	 */
	public const WOKEN_HOLD_SECONDS = 120;

	/**
	 * Fallback retry delay (seconds) added per waiting step, which keeps the
	 * site-wide retry rate near one per this many seconds at any queue length.
	 */
	public const FALLBACK_SECONDS_PER_WAITER = 2;

	/** Ceiling (seconds) for the queue-scaled fallback retry delay. */
	public const MAX_FALLBACK_DELAY_SECONDS = 3600;

	private const SCHEDULE_ATTEMPTS = 3;
	private const WAKE_ATTEMPTS     = 3;
	private const WAKE_CANDIDATES   = 5;

	/**
	 * Resolve the next durable contention state.
	 *
	 * @param array  $existing     Existing throttle state.
	 * @param string $flow_step_id Current flow step ID.
	 * @param int    $now          Current Unix timestamp.
	 * @param int    $max_age      Maximum contention age in seconds.
	 * @return array<string,mixed>
	 */
	public static function nextState( array $existing, string $flow_step_id, int $now, int $max_age ): array {
		$same_step = (string) ( $existing['flow_step_id'] ?? '' ) === $flow_step_id;
		$attempts  = $same_step ? max( 0, (int) ( $existing['attempts'] ?? 0 ) ) + 1 : 1;

		$first_deferred_at = $same_step ? strtotime( (string) ( $existing['first_deferred_at'] ?? '' ) ) : false;
		if ( false === $first_deferred_at || $first_deferred_at > $now ) {
			$first_deferred_at = $now;
		}

		$age_seconds = max( 0, $now - $first_deferred_at );

		return array(
			'state'                 => $age_seconds >= $max_age ? 'stranded' : 'deferred',
			'flow_step_id'          => $flow_step_id,
			'attempts'              => $attempts,
			'first_deferred_at'     => gmdate( 'c', $first_deferred_at ),
			'last_deferred_at'      => gmdate( 'c', $now ),
			'defer_age_seconds'     => $age_seconds,
			'max_defer_age_seconds' => $max_age,
		);
	}

	/**
	 * Calculate capped exponential contention backoff.
	 */
	public static function delaySeconds( int $base_delay, int $prior_attempts, int $max_delay ): int {
		return min(
			max( 1, $max_delay ),
			max( 1, $base_delay ) * ( 2 ** min( max( 0, $prior_attempts ), 16 ) )
		);
	}

	/**
	 * Stretch the contention backoff to the length of the waiting queue.
	 *
	 * @param int      $backoff_seconds Capped exponential backoff.
	 * @param int|null $waiting_steps   Waiting steps, or null when unknown.
	 */
	public static function fallbackDelaySeconds( int $backoff_seconds, ?int $waiting_steps ): int {
		return min(
			self::MAX_FALLBACK_DELAY_SECONDS,
			max( $backoff_seconds, (int) $waiting_steps * self::FALLBACK_SECONDS_PER_WAITER )
		);
	}

	/**
	 * Schedule one unique continuation per job/step/generation.
	 *
	 * Uniqueness is keyed on the exact action args (job, step, operation
	 * fence, resume generation) rather than on Action Scheduler's native
	 * hook+group uniqueness, which would require a throwaway group per
	 * generation. Concurrent schedulers for the same generation are already
	 * excluded upstream: claimNextGeneration() atomically hands exactly one
	 * caller the owner token, and only the owner schedules. The args lookup
	 * here collapses owner retries and replays onto the existing action, and
	 * beginGeneration() execution-fences any residual duplicate.
	 *
	 * @return array{success:bool,action_id:int,action_status:string,reused:bool,attempts:int,retryable:bool,error_message:string}
	 */
	public static function scheduleContinuation( int $timestamp, array $args ): array {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return self::scheduleFailure( 0, 'Action Scheduler is unavailable.' );
		}

		$group         = self::continuationGroup();
		$error_message = '';
		for ( $attempt = 1; $attempt <= self::SCHEDULE_ATTEMPTS; ++$attempt ) {
			$active = self::activeContinuation( $args );
			if ( $active['action_id'] > 0 ) {
				return self::reusedContinuation( $active, $attempt, $error_message );
			}

			$action_id = 0;
			try {
				$action_id = (int) as_schedule_single_action(
					$timestamp,
					self::RESUME_HOOK,
					$args,
					$group,
					false
				);
			} catch ( \Throwable $schedule_error ) {
				$error_message = $schedule_error->getMessage();
			}
			if ( $action_id > 0 ) {
				return array(
					'success'       => true,
					'action_id'     => $action_id,
					'action_status' => 'pending',
					'reused'        => false,
					'attempts'      => $attempt,
					'retryable'     => false,
					'error_message' => '',
				);
			}

			global $wpdb;
			if ( isset( $wpdb ) && is_string( $wpdb->last_error ?? null ) && '' !== $wpdb->last_error ) {
				$error_message = $wpdb->last_error;
			}

			$active = self::activeContinuation( $args );
			if ( $active['action_id'] > 0 ) {
				return self::reusedContinuation( $active, $attempt, $error_message );
			}

			if ( $attempt < self::SCHEDULE_ATTEMPTS ) {
				usleep( random_int( 10000, 50000 ) );
			}
		}

		return self::scheduleFailure(
			self::SCHEDULE_ATTEMPTS,
			'' !== $error_message ? $error_message : 'Action Scheduler returned no action ID.'
		);
	}

	/**
	 * Resolve the Action Scheduler group for a resume continuation.
	 *
	 * Always the single stable RESUME_GROUP. Identity is carried by the
	 * action args.
	 */
	public static function continuationGroup(): string {
		return self::RESUME_GROUP;
	}

	/**
	 * Atomically claim or reuse the next resume generation.
	 *
	 * @return array{success:bool,owned:bool,generation:int,action_id:int,token:string}
	 */
	public static function claimNextGeneration( int $job_id, string $flow_step_id, int $source_generation, int $now ): array {
		$token  = bin2hex( random_bytes( 16 ) );
		$result = EngineData::mutate(
			$job_id,
			static function ( array $engine ) use ( $flow_step_id, $source_generation, $token, $now ): ?array {
				$current = is_array( $engine[ self::OWNERSHIP_KEY ] ?? null ) ? $engine[ self::OWNERSHIP_KEY ] : array();
				$next    = self::nextGenerationState( $current, $flow_step_id, $source_generation, $token, $now );
				if ( null === $next ) {
					return null;
				}

				$engine[ self::OWNERSHIP_KEY ] = $next;
				return $engine;
			},
			'ai_resume_generation_claim'
		);

		$state      = is_array( $result['snapshot'][ self::OWNERSHIP_KEY ] ?? null ) ? $result['snapshot'][ self::OWNERSHIP_KEY ] : array();
		$generation = max( 0, (int) ( $state['generation'] ?? 0 ) );
		$valid      = ! empty( $result['success'] )
			&& (string) ( $state['flow_step_id'] ?? '' ) === $flow_step_id
			&& (int) ( $state['source_generation'] ?? -1 ) === $source_generation
			&& 'scheduled' === (string) ( $state['status'] ?? '' );

		return array(
			'success'    => $valid,
			'owned'      => $valid && (string) ( $state['token'] ?? '' ) === $token,
			'generation' => $generation,
			'action_id'  => max( 0, (int) ( $state['action_id'] ?? 0 ) ),
			'token'      => $token,
		);
	}

	/**
	 * Resolve the next ownership projection without persistence.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function nextGenerationState( array $state, string $flow_step_id, int $source_generation, string $token, int $now ): ?array {
		$source_generation = max( 0, $source_generation );
		if ( empty( $state ) || (string) ( $state['flow_step_id'] ?? '' ) !== $flow_step_id ) {
			if ( 0 !== $source_generation ) {
				return null;
			}
			return self::newGenerationState( $flow_step_id, 0, $token, $now );
		}

		$current_generation = max( 0, (int) ( $state['generation'] ?? 0 ) );
		if ( $source_generation < $current_generation ) {
			$is_existing_next = (int) ( $state['source_generation'] ?? -1 ) === $source_generation
				&& 'scheduled' === (string) ( $state['status'] ?? '' );
			return $is_existing_next ? $state : null;
		}
		if ( 0 !== $current_generation - $source_generation || 'running' !== (string) ( $state['status'] ?? '' ) ) {
			return null;
		}

		return self::newGenerationState( $flow_step_id, $source_generation, $token, $now );
	}

	/** Mark an exact scheduled generation as running before executing it. */
	public static function beginGeneration( int $job_id, string $flow_step_id, int $generation, int $now ): bool {
		$result = EngineData::mutate(
			$job_id,
			static function ( array $engine ) use ( $flow_step_id, $generation, $now ): ?array {
				$current = is_array( $engine[ self::OWNERSHIP_KEY ] ?? null ) ? $engine[ self::OWNERSHIP_KEY ] : array();
				$next    = self::beginGenerationState( $current, $flow_step_id, $generation, $now );
				if ( null === $next ) {
					return null;
				}

				$engine[ self::OWNERSHIP_KEY ] = $next;
				return $engine;
			},
			'ai_resume_generation_begin'
		);

		return ! empty( $result['success'] );
	}

	/** @return array<string,mixed>|null */
	public static function beginGenerationState( array $state, string $flow_step_id, int $generation, int $now ): ?array {
		if ( 0 >= $generation
			|| (string) ( $state['flow_step_id'] ?? '' ) !== $flow_step_id
			|| (int) ( $state['generation'] ?? 0 ) !== $generation
			|| 'scheduled' !== (string) ( $state['status'] ?? '' )
		) {
			return null;
		}

		$state['status']     = 'running';
		$state['started_at'] = gmdate( 'c', $now );
		return $state;
	}

	/** Persist the Action Scheduler ID for the generation owned by this token. */
	public static function recordScheduledAction( int $job_id, string $flow_step_id, int $generation, string $token, int $action_id ): bool {
		$result = EngineData::mutate(
			$job_id,
			static function ( array $engine ) use ( $flow_step_id, $generation, $token, $action_id ): ?array {
				$state = is_array( $engine[ self::OWNERSHIP_KEY ] ?? null ) ? $engine[ self::OWNERSHIP_KEY ] : array();
				if ( (string) ( $state['flow_step_id'] ?? '' ) !== $flow_step_id
					|| (int) ( $state['generation'] ?? 0 ) !== $generation
					|| (string) ( $state['token'] ?? '' ) !== $token
					|| 'scheduled' !== (string) ( $state['status'] ?? '' )
				) {
					return null;
				}

				// A release can wake this action before its ID is recorded here.
				if ( ! empty( $state['woken'] ) && (int) ( $state['action_id'] ?? 0 ) > 0 ) {
					return $engine;
				}

				$state['action_id']            = $action_id;
				$engine[ self::OWNERSHIP_KEY ] = $state;
				return $engine;
			},
			'ai_resume_action_recorded'
		);

		return ! empty( $result['success'] );
	}

	/** Repoint the recorded Action Scheduler ID after a wake-up reschedule and mark the generation woken. */
	public static function repointScheduledAction( int $job_id, string $flow_step_id, int $generation, int $previous_action_id, int $next_action_id ): bool {
		if ( $previous_action_id <= 0 || $next_action_id <= 0 || $previous_action_id === $next_action_id ) {
			return false;
		}

		$result = self::repointOwnership( $job_id, $flow_step_id, $generation, $previous_action_id, $next_action_id );
		return ! empty( $result['success'] );
	}

	/**
	 * Move ownership of an exact generation to its woken replacement action.
	 *
	 * An unrecorded action ID (0) is accepted: the deferring step schedules its
	 * action before recording it, and a release can wake it in between.
	 *
	 * @return array<string,mixed> EngineData mutation result.
	 */
	private static function repointOwnership( int $job_id, string $flow_step_id, int $generation, int $previous_action_id, int $next_action_id ): array {
		return EngineData::mutate(
			$job_id,
			static function ( array $engine ) use ( $flow_step_id, $generation, $previous_action_id, $next_action_id ): ?array {
				$state = is_array( $engine[ self::OWNERSHIP_KEY ] ?? null ) ? $engine[ self::OWNERSHIP_KEY ] : array();
				if ( (string) ( $state['flow_step_id'] ?? '' ) !== $flow_step_id
					|| (int) ( $state['generation'] ?? 0 ) !== $generation
					|| ! in_array( (int) ( $state['action_id'] ?? 0 ), array( 0, $previous_action_id ), true )
					|| 'scheduled' !== (string) ( $state['status'] ?? '' )
				) {
					return null;
				}

				$state['action_id']            = $next_action_id;
				$state['woken']                = true;
				$engine[ self::OWNERSHIP_KEY ] = $state;
				return $engine;
			},
			'ai_resume_action_repointed'
		);
	}

	/**
	 * Whether ownership state belongs to a running generation that was woken.
	 *
	 * @param mixed  $state        Ownership state from engine data.
	 * @param string $flow_step_id Current flow step ID.
	 */
	public static function isWokenGeneration( $state, string $flow_step_id ): bool {
		return is_array( $state )
			&& ! empty( $state['woken'] )
			&& 'running' === (string) ( $state['status'] ?? '' )
			&& (string) ( $state['flow_step_id'] ?? '' ) === $flow_step_id;
	}

	/**
	 * Count woken continuations still waiting to run, ignoring expired holds.
	 */
	public static function pendingWokenCount( int $now ): int {
		if ( ! self::isSchedulerReady() ) {
			return 0;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Slot holds need the live queue; bounded by the hook/status/date index.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE hook = %s AND status = %s AND scheduled_date_gmt BETWEEN %s AND %s AND priority = %d',
				$wpdb->prefix . 'actionscheduler_actions',
				self::RESUME_HOOK,
				'pending',
				gmdate( 'Y-m-d H:i:s', $now - self::WOKEN_HOLD_SECONDS ),
				gmdate( 'Y-m-d H:i:s', $now ),
				self::WOKEN_PRIORITY
			)
		);
	}

	/**
	 * Count every pending continuation, or null when the count is unavailable.
	 */
	public static function waitingCount(): ?int {
		if ( ! self::isSchedulerReady() ) {
			return null;
		}

		global $wpdb;
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Retry spacing needs the live queue; one count on the hook/status index.
			$count = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE hook = %s AND status = %s',
					$wpdb->prefix . 'actionscheduler_actions',
					self::RESUME_HOOK,
					'pending'
				)
			);
		} catch ( \Throwable ) {
			return null;
		}

		return null === $count ? null : (int) $count;
	}

	/**
	 * Find the unclaimed, not yet woken continuation that has waited longest.
	 *
	 * Job ID is the measure of age: every defer schedules a fresh action, so
	 * neither the action ID nor its date survives a retry. The ID is read from
	 * the leading `{"job_id":N` of the args JSON, which Action Scheduler moves
	 * to extended_args when it is too long to index. The newest action wins
	 * within a job because older generations are fenced off.
	 *
	 * @return array{action_id:int,args:array<string,mixed>}|null
	 */
	private static function longestWaiting(): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded read; the Action Scheduler API cannot order by job or exclude claimed rows.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT action_id, COALESCE( NULLIF( extended_args, '' ), args ) AS action_args
				FROM %i
				WHERE hook = %s AND status = %s AND claim_id = 0 AND priority <> %d
				AND CAST( SUBSTR( COALESCE( NULLIF( extended_args, '' ), args ), 11 ) AS UNSIGNED ) > 0
				ORDER BY CAST( SUBSTR( COALESCE( NULLIF( extended_args, '' ), args ), 11 ) AS UNSIGNED ) ASC, action_id DESC
				LIMIT %d",
				$wpdb->prefix . 'actionscheduler_actions',
				self::RESUME_HOOK,
				'pending',
				self::WOKEN_PRIORITY,
				self::WAKE_CANDIDATES
			),
			ARRAY_A
		);

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$args = json_decode( (string) ( $row['action_args'] ?? '' ), true );
			if ( is_array( $args )
				&& (int) ( $args['job_id'] ?? 0 ) > 0
				&& '' !== (string) ( $args['flow_step_id'] ?? '' )
				&& (int) ( $args['ai_resume_generation'] ?? 0 ) > 0
			) {
				return array(
					'action_id' => (int) $row['action_id'],
					'args'      => $args,
				);
			}
		}

		return null;
	}

	/**
	 * Wake the longest-waiting deferred continuation, overdue or not.
	 *
	 * Called on the release side of an AI concurrency lease. Best-effort —
	 * every failure mode resolves to a report array, never an exception, so a
	 * failed wake-up cannot break the releasing job.
	 *
	 * The wake replaces the waiter's pending action (schedule first, then
	 * cancel the predecessor, then repoint ownership) instead of mutating the
	 * existing action, because the Action Scheduler store has no update API.
	 * The replacement is due now with WOKEN_PRIORITY, so the next claim takes
	 * it ahead of the overdue backlog. It reuses the exact same args in the
	 * stable continuation group, ownership is fenced by the previous action
	 * ID, and even a transient two-live-actions window is execution-fenced by
	 * beginGeneration().
	 *
	 * Two simultaneous releases can pick the same waiter. The one that loses
	 * the ownership repoint cancels its own replacement and picks again.
	 *
	 * @return array{woke:bool,previous_action_id:int,action_id:int,job_id:int,flow_step_id:string,generation:int,reason:string}
	 */
	public static function wakeEarliestDeferred( int $now = 0 ): array {
		$now    = $now > 0 ? $now : time();
		$result = array(
			'woke'               => false,
			'previous_action_id' => 0,
			'action_id'          => 0,
			'job_id'             => 0,
			'flow_step_id'       => '',
			'generation'         => 0,
			'reason'             => '',
		);

		try {
			if ( ! self::isSchedulerReady() ) {
				$result['reason'] = 'scheduler_unavailable';
				return $result;
			}

			for ( $attempt = 1; $attempt <= self::WAKE_ATTEMPTS; ++$attempt ) {
				$waiter = self::longestWaiting();
				if ( null === $waiter ) {
					$result['reason'] = 'no_deferred_waiter';
					return $result;
				}

				$args               = $waiter['args'];
				$previous_action_id = $waiter['action_id'];
				$job_id             = (int) $args['job_id'];
				$flow_step_id       = (string) $args['flow_step_id'];
				$generation         = (int) $args['ai_resume_generation'];

				$result['previous_action_id'] = $previous_action_id;
				$result['job_id']             = $job_id;
				$result['flow_step_id']       = $flow_step_id;
				$result['generation']         = $generation;

				// Schedule the replacement first (unique=false: the still-pending
				// predecessor would block a unique schedule), then cancel the
				// predecessor so the waiter never loses its continuation.
				$next_action_id = (int) as_schedule_single_action(
					$now,
					self::RESUME_HOOK,
					$args,
					self::continuationGroup(),
					false,
					self::WOKEN_PRIORITY
				);
				if ( $next_action_id <= 0 ) {
					$result['reason'] = 'reschedule_failed';
					return $result;
				}

				$store = \ActionScheduler_Store::instance();
				$store->cancel_action( (string) $previous_action_id );
				$repoint = self::repointOwnership( $job_id, $flow_step_id, $generation, $previous_action_id, $next_action_id );

				if ( empty( $repoint['success'] ) ) {
					$owner           = is_array( $repoint['snapshot'][ self::OWNERSHIP_KEY ] ?? null ) ? $repoint['snapshot'][ self::OWNERSHIP_KEY ] : array();
					$owner_action_id = (int) ( $owner['action_id'] ?? 0 );
					if ( 'scheduled' === (string) ( $owner['status'] ?? '' )
						&& (string) ( $owner['flow_step_id'] ?? '' ) === $flow_step_id
						&& (int) ( $owner['generation'] ?? 0 ) === $generation
						&& ! in_array( $owner_action_id, array( 0, $previous_action_id, $next_action_id ), true )
					) {
						$store->cancel_action( (string) $next_action_id );
						$result['reason'] = 'lost_wake_race';
						continue;
					}
				}

				$result['woke']      = true;
				$result['action_id'] = $next_action_id;
				$result['reason']    = '';

				do_action(
					'datamachine_log',
					'info',
					'AI concurrency lease release woke the longest-waiting deferred AI step',
					array(
						'job_id'             => $job_id,
						'flow_step_id'       => $flow_step_id,
						'resume_generation'  => $generation,
						'previous_action_id' => $previous_action_id,
						'action_id'          => $next_action_id,
					)
				);

				return $result;
			}

			return $result;
		} catch ( \Throwable $wake_error ) {
			$result['reason'] = 'wake_failed: ' . $wake_error->getMessage();
			return $result;
		}
	}

	/**
	 * Snapshot the deferred AI continuation queue for operator status.
	 *
	 * @param int $sample_limit Maximum actions sampled for generation stats.
	 * @return array{available:bool,pending:int,sampled:int,sample_capped:bool,generation_median:?float,generation_max:?int}
	 */
	public static function deferredSnapshot( int $sample_limit = 500 ): array {
		$empty = array(
			'available'         => false,
			'pending'           => 0,
			'sampled'           => 0,
			'sample_capped'     => false,
			'generation_median' => null,
			'generation_max'    => null,
		);

		if ( ! self::isSchedulerReady() ) {
			return $empty;
		}

		try {
			$query   = array(
				'hook'   => self::RESUME_HOOK,
				'status' => 'pending',
			);
			$pending = (int) \ActionScheduler_Store::instance()->query_actions( $query, 'count' );
			if ( $pending <= 0 ) {
				return array( 'available' => true ) + $empty;
			}

			$sample_limit = max( 1, $sample_limit );
			$actions      = as_get_scheduled_actions(
				$query + array(
					'orderby'  => 'date',
					'order'    => 'ASC',
					'per_page' => $sample_limit,
				),
				'OBJECT'
			);

			$generations = array();
			foreach ( $actions as $action ) {
				$args = is_object( $action ) && method_exists( $action, 'get_args' ) ? (array) $action->get_args() : array();
				if ( (int) ( $args['ai_resume_generation'] ?? 0 ) > 0 ) {
					$generations[] = (int) $args['ai_resume_generation'];
				}
			}

			$median = null;
			$max    = null;
			if ( ! empty( $generations ) ) {
				sort( $generations );
				$count  = count( $generations );
				$middle = intdiv( $count, 2 );
				$median = 1 === $count % 2 ? (float) $generations[ $middle ] : ( $generations[ $middle - 1 ] + $generations[ $middle ] ) / 2;
				$max    = (int) end( $generations );
			}

			return array(
				'available'         => true,
				'pending'           => $pending,
				'sampled'           => count( $generations ),
				'sample_capped'     => $pending > $sample_limit,
				'generation_median' => $median,
				'generation_max'    => $max,
			);
		} catch ( \Throwable ) {
			return $empty;
		}
	}

	/** Check whether Action Scheduler can safely answer scheduled-action queries. */
	private static function isSchedulerReady(): bool {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		if ( function_exists( 'did_action' ) && 0 === did_action( 'action_scheduler_init' ) ) {
			return false;
		}

		if ( ! class_exists( '\ActionScheduler_Store' ) ) {
			return false;
		}

		if ( class_exists( '\ActionScheduler' ) && ! \ActionScheduler::is_initialized() ) {
			return false;
		}

		return true;
	}

	/** Release an exact generation that never acquired scheduler ownership. */
	public static function releaseUnscheduledGeneration( int $job_id, string $flow_step_id, int $generation, string $token ): bool {
		$result = EngineData::mutate(
			$job_id,
			static function ( array $engine ) use ( $flow_step_id, $generation, $token ): ?array {
				$state = is_array( $engine[ self::OWNERSHIP_KEY ] ?? null ) ? $engine[ self::OWNERSHIP_KEY ] : array();
				if ( ! self::isReleasableUnscheduledGeneration( $state, $flow_step_id, $generation, $token ) ) {
					return null;
				}

				unset( $engine[ self::OWNERSHIP_KEY ] );
				return $engine;
			},
			'ai_resume_generation_schedule_failed'
		);

		return ! empty( $result['success'] );
	}

	/** Determine whether the caller owns an exact actionless scheduled generation. */
	public static function isReleasableUnscheduledGeneration( array $state, string $flow_step_id, int $generation, string $token ): bool {
		return (string) ( $state['flow_step_id'] ?? '' ) === $flow_step_id
			&& (int) ( $state['generation'] ?? 0 ) === $generation
			&& (string) ( $state['token'] ?? '' ) === $token
			&& 'scheduled' === (string) ( $state['status'] ?? '' )
			&& 0 === (int) ( $state['action_id'] ?? 0 );
	}

	/** Resolve scheduler or runner ownership after an ambiguous release. */
	public static function generationExecutionState( int $job_id, string $flow_step_id, int $generation, string $token ): string {
		$engine = EngineData::retrieve( $job_id );
		$state  = is_array( $engine[ self::OWNERSHIP_KEY ] ?? null ) ? $engine[ self::OWNERSHIP_KEY ] : array();

		if ( (string) ( $state['flow_step_id'] ?? '' ) !== $flow_step_id
			|| (int) ( $state['generation'] ?? 0 ) !== $generation
			|| (string) ( $state['token'] ?? '' ) !== $token
		) {
			return '';
		}

		if ( 'running' === (string) ( $state['status'] ?? '' ) ) {
			return 'running';
		}

		return (int) ( $state['action_id'] ?? 0 ) > 0 ? 'scheduled' : '';
	}

	private static function newGenerationState( string $flow_step_id, int $source_generation, string $token, int $now ): array {
		return array(
			'flow_step_id'      => $flow_step_id,
			'generation'        => $source_generation + 1,
			'source_generation' => $source_generation,
			'status'            => 'scheduled',
			'token'             => $token,
			'action_id'         => 0,
			'claimed_at'        => gmdate( 'c', $now ),
		);
	}

	/**
	 * Convert active contention into bounded historical evidence.
	 *
	 * @return array<string,mixed>
	 */
	public static function resolvedState( array $throttle, int $now ): array {
		$first_deferred = strtotime( (string) ( $throttle['first_deferred_at'] ?? '' ) );
		$age_seconds    = false === $first_deferred ? max( 0, (int) ( $throttle['defer_age_seconds'] ?? 0 ) ) : max( 0, $now - $first_deferred );

		return array(
			'state'             => 'resolved',
			'reason'            => (string) ( $throttle['reason'] ?? 'ai_concurrency_limit' ),
			'provider'          => (string) ( $throttle['provider'] ?? '' ),
			'flow_step_id'      => (string) ( $throttle['flow_step_id'] ?? '' ),
			'defer_count'       => max( 0, (int) ( $throttle['attempts'] ?? 0 ) ),
			'defer_age_seconds' => $age_seconds,
			'first_deferred_at' => $throttle['first_deferred_at'] ?? null,
			'last_deferred_at'  => $throttle['last_deferred_at'] ?? null,
			'resolved_at'       => gmdate( 'c', $now ),
		);
	}

	/**
	 * Find a pending or running continuation with these exact args.
	 *
	 * Scoped to the stable RESUME_GROUP.
	 *
	 * @return array{action_id:int,status:string}
	 */
	private static function activeContinuation( array $args ): array {
		foreach ( array( 'pending', 'in-progress' ) as $status ) {
			$action_ids = as_get_scheduled_actions(
				array(
					'hook'     => self::RESUME_HOOK,
					'args'     => $args,
					'group'    => self::RESUME_GROUP,
					'status'   => $status,
					'per_page' => 1,
				),
				'ids'
			);
			$action_id  = (int) reset( $action_ids );
			if ( $action_id > 0 ) {
				return array(
					'action_id' => $action_id,
					'status'    => $status,
				);
			}
		}

		return array(
			'action_id' => 0,
			'status'    => '',
		);
	}

	/**
	 * @param array{action_id:int,status:string} $active
	 * @return array{success:bool,action_id:int,action_status:string,reused:bool,attempts:int,retryable:bool,error_message:string}
	 */
	private static function reusedContinuation( array $active, int $attempt, string $error_message ): array {
		return array(
			'success'       => true,
			'action_id'     => $active['action_id'],
			'action_status' => $active['status'],
			'reused'        => true,
			'attempts'      => $attempt,
			'retryable'     => false,
			'error_message' => $error_message,
		);
	}

	/** @return array{success:bool,action_id:int,action_status:string,reused:bool,attempts:int,retryable:bool,error_message:string} */
	private static function scheduleFailure( int $attempts, string $error_message ): array {
		return array(
			'success'       => false,
			'action_id'     => 0,
			'action_status' => '',
			'reused'        => false,
			'attempts'      => $attempts,
			'retryable'     => true,
			'error_message' => $error_message,
		);
	}
}
