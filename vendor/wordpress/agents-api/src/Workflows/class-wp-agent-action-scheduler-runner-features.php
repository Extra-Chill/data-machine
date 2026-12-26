<?php
/**
 * Opt-in Action Scheduler queue-runner features.
 *
 * Generic runner concerns that consumers previously patched in their own
 * plugins, enabled per blog through boolean keys of the
 * `agents_api_action_scheduler_runner_policy` base policy
 * ({@see WP_Agent_Action_Scheduler_Runner_Policy}). All default to OFF, in
 * which case nothing here touches Action Scheduler's callbacks.
 *
 *   - `async_dispatch_outside_admin`: Action Scheduler only dispatches its
 *     async queue-runner loopback from `is_admin()` requests, so a system-cron
 *     site that rarely visits wp-admin drains about one batch per cron tick.
 *     When enabled, a `shutdown` callback on non-admin requests dispatches the
 *     async runner through Action Scheduler's public
 *     `ActionScheduler_AsyncRequest_QueueRunner` API when due pending actions
 *     exist and the runner is below its concurrent-batch ceiling, throttled by
 *     Action Scheduler's own `async-request-runner` lock. No reflection.
 *     It also refuses any async dispatch, including Action Scheduler's own
 *     self-dispatching chain, while every due pending action is already claimed
 *     by another batch ({@see self::allow_async_runner()}).
 *
 *   - `retry_transient_claim_deadlocks`: under concurrent batches,
 *     `ActionScheduler_DBStore::claim_actions()` can hit MySQL deadlocks / lock
 *     wait timeouts and throw an uncaught RuntimeException. When enabled, the
 *     default `action_scheduler_run_queue` callback is swapped for
 *     {@see self::run_queue_with_retry()}, which retries `run()` up to
 *     MAX_ATTEMPTS times with exponential backoff plus jitter for those two
 *     transient errors only, and rethrows everything else.
 *
 *   - `recover_dead_process_claims`: recovers claims whose process has certainly
 *     died at the start of the next queue run. Implemented by
 *     {@see WP_Agent_Action_Scheduler_Claim_Recovery}.
 *
 * All are (re-)evaluated on every `action_scheduler_init` for the current
 * blog, so multisite blogs may differ. Registration is idempotent: callbacks
 * are named static callables, so repeated inits never stack wrappers.
 *
 * @package AgentsAPI
 * @since   0.19.0
 */

namespace AgentsAPI\AI\Workflows;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the opt-in Action Scheduler runner features for the current blog.
 */
final class WP_Agent_Action_Scheduler_Runner_Features {

	/** Action Scheduler's queue-runner cron / async hook. */
	public const RUN_QUEUE_HOOK = 'action_scheduler_run_queue';

	/** Action Scheduler's async-request throttle lock type. */
	public const ASYNC_LOCK = 'async-request-runner';

	/** Action Scheduler's allow filter for every async queue-runner dispatch. */
	public const ALLOW_ASYNC_HOOK = 'action_scheduler_allow_async_request_runner';

	/** Priority of the allow callback: late, so earlier refusals cost no query. */
	public const ALLOW_ASYNC_PRIORITY = 100;

	/** Maximum `run()` attempts for a transient claim deadlock. */
	public const MAX_ATTEMPTS = 5;

	/** Base backoff delay, in milliseconds (doubled per retry, plus jitter). */
	public const BASE_DELAY_MS = 100;

	/** Transient MySQL error fragments that are safe to retry. */
	public const TRANSIENT_MESSAGES = array(
		'Deadlock found when trying to get lock',
		'Lock wait timeout exceeded',
	);

	/**
	 * Re-evaluate all features for the current blog. Hooked on
	 * `action_scheduler_init`; safe to call repeatedly.
	 *
	 * @return void
	 */
	public static function apply(): void {
		self::apply_deadlock_retry( WP_Agent_Action_Scheduler_Runner_Policy::retry_transient_claim_deadlocks() );
		self::apply_async_dispatch( WP_Agent_Action_Scheduler_Runner_Policy::async_dispatch_outside_admin() );
		WP_Agent_Action_Scheduler_Claim_Recovery::apply( WP_Agent_Action_Scheduler_Runner_Policy::recover_dead_process_claims() );
	}

	/**
	 * Swap the default queue-runner callback for the retry wrapper (or restore it).
	 *
	 * @param bool $enabled Whether the feature is enabled for the current blog.
	 * @return void
	 */
	public static function apply_deadlock_retry( bool $enabled ): void {
		$wrapper = array( self::class, 'run_queue_with_retry' );
		$default = self::default_run_callback();

		if ( $enabled ) {
			if ( null !== $default ) {
				remove_action( self::RUN_QUEUE_HOOK, $default );
			}
			if ( false === has_action( self::RUN_QUEUE_HOOK, $wrapper ) ) {
				add_action( self::RUN_QUEUE_HOOK, $wrapper, 10, 1 );
			}
			return;
		}

		// Disabled: only undo our own swap, never touch an untouched default.
		if ( false !== has_action( self::RUN_QUEUE_HOOK, $wrapper ) ) {
			remove_action( self::RUN_QUEUE_HOOK, $wrapper );
			if ( null !== $default && false === has_action( self::RUN_QUEUE_HOOK, $default ) ) {
				add_action( self::RUN_QUEUE_HOOK, $default, 10, 1 );
			}
		}
	}

	/**
	 * Register (or remove) the shutdown async-dispatch and allow callbacks.
	 *
	 * @param bool $enabled Whether the feature is enabled for the current blog.
	 * @return void
	 */
	public static function apply_async_dispatch( bool $enabled ): void {
		$callback = array( self::class, 'dispatch_on_shutdown' );
		$hooked   = false !== has_action( 'shutdown', $callback );
		if ( $enabled && ! $hooked ) {
			add_action( 'shutdown', $callback, 10, 0 );
		} elseif ( ! $enabled && $hooked ) {
			remove_action( 'shutdown', $callback );
		}

		$allow  = array( self::class, 'allow_async_runner' );
		$hooked = false !== has_filter( self::ALLOW_ASYNC_HOOK, $allow );
		if ( $enabled && ! $hooked ) {
			add_filter( self::ALLOW_ASYNC_HOOK, $allow, self::ALLOW_ASYNC_PRIORITY, 1 );
		} elseif ( ! $enabled && $hooked ) {
			remove_filter( self::ALLOW_ASYNC_HOOK, $allow, self::ALLOW_ASYNC_PRIORITY );
		}
	}

	/**
	 * Refuse an async dispatch when no due pending action is unclaimed.
	 *
	 * Action Scheduler's `has_pending_actions_due()` also counts pending actions
	 * claimed by another batch, which no other runner can take. While such a
	 * batch is stuck, each async runner would claim nothing, sleep and dispatch
	 * a successor, and every new dispatch would add another endless chain.
	 *
	 * Only ever turns an allowed dispatch into a refused one. The feature is
	 * checked again here because the current blog may have been switched since
	 * registration.
	 *
	 * @param mixed $allow Whether the dispatch is allowed so far.
	 * @return mixed False when there is nothing to claim, otherwise the incoming value.
	 */
	public static function allow_async_runner( $allow ) {
		if ( ! $allow || ! WP_Agent_Action_Scheduler_Runner_Policy::async_dispatch_outside_admin() ) {
			return $allow;
		}
		if ( ! class_exists( '\ActionScheduler' ) || ! function_exists( 'as_get_datetime_object' ) || ! \ActionScheduler::is_initialized() ) {
			return $allow;
		}

		// The has_pending_actions_due() query, restricted to unclaimed actions.
		$claimable = \ActionScheduler::store()->query_actions(
			array(
				'per_page' => 1,
				'date'     => as_get_datetime_object(),
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'claimed'  => false,
				'orderby'  => 'none',
			)
		);
		return empty( $claimable ) ? false : $allow;
	}

	/**
	 * Queue-runner callback that retries transient claim deadlocks.
	 *
	 * @param mixed $context Run context passed by Action Scheduler (e.g. 'WP Cron').
	 * @return void
	 * @throws \Throwable Non-transient errors immediately, or the last transient error once attempts are exhausted.
	 */
	public static function run_queue_with_retry( $context = 'WP Cron' ): void {
		$runner = self::queue_runner();
		if ( null === $runner ) {
			return;
		}
		$context = is_string( $context ) && '' !== $context ? $context : 'WP Cron';

		$attempt = 1;
		while ( true ) {
			try {
				$runner->run( $context );
				return;
			} catch ( \Throwable $error ) {
				if ( $attempt >= self::MAX_ATTEMPTS || ! self::is_transient_claim_error( $error ) ) {
					throw $error;
				}
				usleep( self::backoff_delay_ms( $attempt ) * 1000 );
				++$attempt;
			}
		}
	}

	/**
	 * Whether an error is a retryable transient claim error.
	 *
	 * @param \Throwable $error Error thrown by the queue runner.
	 * @return bool
	 */
	public static function is_transient_claim_error( \Throwable $error ): bool {
		if ( ! $error instanceof \RuntimeException ) {
			return false;
		}
		$message = $error->getMessage();
		foreach ( self::TRANSIENT_MESSAGES as $fragment ) {
			if ( false !== strpos( $message, $fragment ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Exponential backoff with jitter for a failed attempt.
	 *
	 * @param int $attempt The 1-based attempt that just failed.
	 * @return int Delay in milliseconds.
	 */
	public static function backoff_delay_ms( int $attempt ): int {
		$base = self::BASE_DELAY_MS * ( 2 ** max( 0, $attempt - 1 ) );
		return $base + random_int( 0, self::BASE_DELAY_MS );
	}

	/**
	 * `shutdown` hook callback for {@see self::maybe_dispatch_async_runner()}.
	 *
	 * @return void
	 */
	public static function dispatch_on_shutdown(): void {
		self::maybe_dispatch_async_runner();
	}

	/**
	 * Dispatch the async queue runner outside wp-admin.
	 *
	 * Mirrors Action Scheduler's admin-only dispatch: skip when the
	 * `async-request-runner` lock is held, otherwise set it and dispatch through
	 * `ActionScheduler_AsyncRequest_QueueRunner::maybe_dispatch()`, which keeps
	 * Action Scheduler's own allow checks and filter. The due-actions and
	 * concurrent-batch checks run first so the lock is not consumed for nothing.
	 *
	 * @return bool Whether a dispatch was fired.
	 */
	public static function maybe_dispatch_async_runner(): bool {
		// Admin requests are already covered by Action Scheduler itself.
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return false;
		}
		if ( ! WP_Agent_Action_Scheduler_Runner_Policy::async_dispatch_outside_admin() ) {
			return false;
		}
		if ( ! class_exists( '\ActionScheduler' ) || ! class_exists( '\ActionScheduler_AsyncRequest_QueueRunner' ) ) {
			return false;
		}
		if ( ! \ActionScheduler::is_initialized() ) {
			return false;
		}

		// Same order as Action Scheduler's own admin dispatch: the 60-second lock
		// (one option read) gates everything, so at most one request per window
		// pays for the due-actions and concurrent-batch queries in maybe_dispatch().
		$lock = \ActionScheduler::lock();
		if ( $lock->is_locked( self::ASYNC_LOCK ) || ! $lock->set( self::ASYNC_LOCK ) ) {
			return false;
		}

		$request = new \ActionScheduler_AsyncRequest_QueueRunner( \ActionScheduler::store() );
		$request->maybe_dispatch();
		return true;
	}

	/**
	 * Action Scheduler's queue runner, when available.
	 *
	 * @return \ActionScheduler_QueueRunner|null
	 */
	private static function queue_runner(): ?\ActionScheduler_QueueRunner {
		if ( ! class_exists( '\ActionScheduler_QueueRunner' ) ) {
			return null;
		}
		return \ActionScheduler_QueueRunner::instance();
	}

	/**
	 * The default queue-runner callback Action Scheduler registers.
	 *
	 * @return callable|null
	 */
	private static function default_run_callback(): ?callable {
		$runner = self::queue_runner();
		return null === $runner ? null : array( $runner, 'run' );
	}
}
