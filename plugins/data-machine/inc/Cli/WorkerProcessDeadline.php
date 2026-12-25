<?php
/**
 * CLI worker process deadline guard.
 *
 * @package DataMachine\Cli
 */

namespace DataMachine\Cli;

defined( 'ABSPATH' ) || exit;

/**
 * Terminate a worker process that exceeds its wall-clock budget.
 *
 * The worker loop already stops at its time limit, but operators schedule
 * `worker run --once` under "skip if the previous run is still going"
 * supervisors, which need a process-level bound: a drain pass, output step, or
 * shutdown callback that never returns must not keep the process resident and
 * burning CPU. This guard arms a SIGALRM watchdog for the full budget; when it
 * fires the process emits a warning and exits with the conventional timeout
 * status 124. If that exit is trapped by a hung shutdown path, a short
 * follow-up alarm escalates to SIGKILL so the bound still holds.
 *
 * The guard also tracks the Action Scheduler action (and Data Machine job)
 * executing in this process. When the deadline fires mid-action it makes one
 * bounded best-effort attempt to settle that work before exiting — the
 * follow-up SIGKILL alarm is armed first, so a hung settle cannot outlive the
 * grace window (#4301). Without this the action stayed `in-progress` with no
 * process behind it until Action Scheduler's one-hour stale-claim timeout.
 *
 * The exit, settle, and clock behaviors are injectable so the handler can be
 * exercised without real signals or a real exit(). Hosts without pcntl keep
 * the loop-level bounds; {@see self::armClockOnly()} still records the budget
 * so claim loops can read the remaining time.
 */
class WorkerProcessDeadline {

	/** Follow-up grace in seconds before escalating to SIGKILL. */
	private const HARD_KILL_GRACE_SECONDS = 30;

	/** Exit status reported when the deadline fires. */
	public const TIMEOUT_EXIT_CODE = 124;

	/** Job status reason recorded when the deadline interrupts a job. */
	public const STATUS_REASON = 'worker_deadline_exceeded';

	/**
	 * Whether the watchdog is armed.
	 *
	 * @var bool
	 */
	private static bool $armed = false;

	/**
	 * Whether a SIGALRM handler was installed by arm().
	 *
	 * @var bool
	 */
	private static bool $signal_installed = false;

	/**
	 * Whether the deadline fired and termination started.
	 *
	 * @var bool
	 */
	private static bool $terminating = false;

	/**
	 * Armed budget in seconds.
	 *
	 * @var int
	 */
	private static int $deadline_seconds = 0;

	/**
	 * Clock reading (Unix seconds) when the budget was armed.
	 *
	 * @var int
	 */
	private static int $armed_at = 0;

	/**
	 * Grace in seconds before escalating to SIGKILL.
	 *
	 * @var int
	 */
	private static int $grace_seconds = self::HARD_KILL_GRACE_SECONDS;

	/**
	 * Previous SIGALRM handler.
	 *
	 * @var mixed
	 */
	private static mixed $previous_handler = null;

	/**
	 * Previous asynchronous-signal mode.
	 *
	 * @var bool
	 */
	private static bool $previous_async_signals = false;

	/**
	 * Action Scheduler action currently executing, 0 when idle.
	 *
	 * @var int
	 */
	private static int $in_flight_action_id = 0;

	/**
	 * Data Machine job owning the in-flight action, 0 when unknown.
	 *
	 * @var int
	 */
	private static int $in_flight_job_id = 0;

	/**
	 * Injected clock returning Unix seconds; null uses time().
	 *
	 * @var \Closure|null
	 */
	private static ?\Closure $clock = null;

	/**
	 * Injected exit handler receiving the exit status; null calls exit().
	 *
	 * @var \Closure|null
	 */
	private static ?\Closure $exit_handler = null;

	/**
	 * Injected settler receiving (action_id, job_id, message); null uses the default settler.
	 *
	 * @var \Closure|null
	 */
	private static ?\Closure $settler = null;

	/**
	 * Arm the watchdog for a wall-clock budget.
	 *
	 * @param int $seconds       Deadline in seconds.
	 * @param int $grace_seconds Grace in seconds before escalating to SIGKILL.
	 * @return bool True when the watchdog is armed.
	 */
	public static function arm( int $seconds, int $grace_seconds = self::HARD_KILL_GRACE_SECONDS ): bool {
		if ( self::$armed || $seconds <= 0 ) {
			return false;
		}

		if ( ! function_exists( 'pcntl_alarm' ) || ! function_exists( 'pcntl_signal' ) || ! function_exists( 'pcntl_async_signals' ) ) {
			return false;
		}

		$pending_alarm = pcntl_alarm( 0 );
		if ( $pending_alarm > 0 ) {
			pcntl_alarm( $pending_alarm );
			return false;
		}

		self::armClockOnly( $seconds, $grace_seconds );
		self::$previous_handler       = function_exists( 'pcntl_signal_get_handler' ) ? pcntl_signal_get_handler( SIGALRM ) : SIG_DFL;
		self::$previous_async_signals = pcntl_async_signals();
		self::$signal_installed       = true;

		pcntl_async_signals( true );
		pcntl_signal( SIGALRM, array( self::class, 'check' ) );
		pcntl_alarm( $seconds );

		return true;
	}

	/**
	 * Record a wall-clock budget without installing a signal handler.
	 *
	 * Used on hosts without pcntl (so claim loops can still read the remaining
	 * budget) and by tests that drive {@see self::check()} directly.
	 *
	 * @param int $seconds       Deadline in seconds.
	 * @param int $grace_seconds Grace in seconds before escalating to SIGKILL.
	 * @return bool True when the budget was recorded.
	 */
	public static function armClockOnly( int $seconds, int $grace_seconds = self::HARD_KILL_GRACE_SECONDS ): bool {
		if ( self::$armed || $seconds <= 0 ) {
			return false;
		}

		self::$deadline_seconds = $seconds;
		self::$grace_seconds    = max( 1, $grace_seconds );
		self::$armed_at         = self::now();
		self::$armed            = true;

		return true;
	}

	/**
	 * Whether a deadline budget is armed.
	 */
	public static function isArmed(): bool {
		return self::$armed;
	}

	/**
	 * Seconds left before the deadline fires, or null when no budget is armed.
	 */
	public static function remainingSeconds(): ?int {
		if ( ! self::$armed ) {
			return null;
		}

		return max( 0, self::$deadline_seconds - ( self::now() - self::$armed_at ) );
	}

	/**
	 * Unix timestamp at which the armed deadline fires, or null when unarmed.
	 */
	public static function deadlineAt(): ?int {
		return self::$armed ? self::$armed_at + self::$deadline_seconds : null;
	}

	/**
	 * Register the Action Scheduler action now executing in this process.
	 *
	 * @param int $action_id Action Scheduler action ID.
	 * @param int $job_id    Owning Data Machine job ID, 0 when unknown.
	 */
	public static function beginAction( int $action_id, int $job_id = 0 ): void {
		self::$in_flight_action_id = max( 0, $action_id );
		self::$in_flight_job_id    = max( 0, $job_id );
	}

	/**
	 * Clear the in-flight action once it finished (or failed) normally.
	 *
	 * @param int $action_id Action ID that finished; 0 clears unconditionally.
	 */
	public static function endAction( int $action_id = 0 ): void {
		if ( 0 !== $action_id && $action_id !== self::$in_flight_action_id ) {
			return;
		}

		self::$in_flight_action_id = 0;
		self::$in_flight_job_id    = 0;
	}

	/**
	 * Return the in-flight action and job IDs.
	 *
	 * @return array{action_id:int,job_id:int}
	 */
	public static function inFlight(): array {
		return array(
			'action_id' => self::$in_flight_action_id,
			'job_id'    => self::$in_flight_job_id,
		);
	}

	/**
	 * Inject a clock returning Unix seconds; null restores time().
	 *
	 * @param \Closure|null $clock Clock closure.
	 */
	public static function useClock( ?\Closure $clock ): void {
		self::$clock = $clock;
	}

	/**
	 * Inject the exit behavior (receives the exit status); null restores exit().
	 *
	 * @param \Closure|null $exit_handler Exit closure.
	 */
	public static function useExitHandler( ?\Closure $exit_handler ): void {
		self::$exit_handler = $exit_handler;
	}

	/**
	 * Inject the settle behavior (receives action ID, job ID and message);
	 * null restores {@see WorkerDeadlineSettler::settle()}.
	 *
	 * @param \Closure|null $settler Settle closure.
	 */
	public static function useSettler( ?\Closure $settler ): void {
		self::$settler = $settler;
	}

	/**
	 * Alarm callback. The first fire settles in-flight work and terminates with
	 * the timeout status; a later fire during a trapped exit or hung settle
	 * escalates to SIGKILL.
	 */
	public static function check(): void {
		if ( ! self::$armed ) {
			return;
		}

		if ( ! self::$terminating ) {
			self::$terminating = true;
			if ( self::$signal_installed ) {
				// Arm the SIGKILL backstop before settling so the settle is bounded.
				pcntl_alarm( self::$grace_seconds );
			}

			self::warn(
				sprintf(
					'Data Machine worker exceeded its %d second time limit; forcing process exit.',
					self::$deadline_seconds
				)
			);

			self::settleInFlight();
			self::terminate( self::TIMEOUT_EXIT_CODE );
			return;
		}

		$pid = getmypid();
		if ( null === self::$exit_handler && function_exists( 'posix_kill' ) && false !== $pid ) {
			posix_kill( $pid, SIGKILL );
		}

		self::terminate( self::TIMEOUT_EXIT_CODE + 1 );
	}

	/**
	 * Disarm the watchdog and restore the caller's signal state.
	 */
	public static function disarm(): void {
		if ( ! self::$armed ) {
			return;
		}

		if ( self::$signal_installed ) {
			pcntl_alarm( 0 );
			pcntl_signal( SIGALRM, self::$previous_handler ?? SIG_DFL );
			pcntl_async_signals( self::$previous_async_signals );
		}

		self::$armed                  = false;
		self::$signal_installed       = false;
		self::$terminating            = false;
		self::$deadline_seconds       = 0;
		self::$armed_at               = 0;
		self::$grace_seconds          = self::HARD_KILL_GRACE_SECONDS;
		self::$previous_handler       = null;
		self::$previous_async_signals = false;
		self::$in_flight_action_id    = 0;
		self::$in_flight_job_id       = 0;
	}

	/**
	 * Disarm and drop every injected behavior. Intended for test teardown.
	 */
	public static function reset(): void {
		self::disarm();
		self::$clock        = null;
		self::$exit_handler = null;
		self::$settler      = null;
	}

	/**
	 * Best-effort settle of the in-flight action/job. Never throws.
	 */
	private static function settleInFlight(): void {
		$action_id = self::$in_flight_action_id;
		$job_id    = self::$in_flight_job_id;
		if ( $action_id <= 0 && $job_id <= 0 ) {
			return;
		}

		$message = sprintf(
			'worker deadline exceeded: Data Machine worker hit its %d second time limit while this action was running; the process was terminated.',
			self::$deadline_seconds
		);

		try {
			if ( null !== self::$settler ) {
				( self::$settler )( $action_id, $job_id, $message );
			} elseif ( class_exists( WorkerDeadlineSettler::class ) ) {
				WorkerDeadlineSettler::settle( $action_id, $job_id, $message );
			}
		} catch ( \Throwable $throwable ) {
			self::warn( 'Data Machine worker could not settle its in-flight action: ' . $throwable->getMessage() );
		}

		self::$in_flight_action_id = 0;
		self::$in_flight_job_id    = 0;
	}

	/**
	 * Exit the process, or hand the status to the injected exit handler.
	 *
	 * @param int $code Exit status.
	 */
	private static function terminate( int $code ): void {
		if ( null !== self::$exit_handler ) {
			( self::$exit_handler )( $code );
			return;
		}

		exit( $code ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Integer process exit status.
	}

	/**
	 * Emit a diagnostic warning.
	 *
	 * @param string $message Warning text.
	 */
	private static function warn( string $message ): void {
		if ( class_exists( 'WP_CLI' ) ) {
			\WP_CLI::warning( $message );
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- STDERR is the process diagnostic stream, not a filesystem path; WP_Filesystem cannot write to it, and this runs from a signal handler where WP_CLI is unavailable.
		fwrite( STDERR, 'Warning: ' . $message . PHP_EOL );
	}

	/**
	 * Current Unix time from the injected clock or time().
	 */
	private static function now(): int {
		if ( null !== self::$clock ) {
			return (int) ( self::$clock )();
		}

		return time();
	}
}
