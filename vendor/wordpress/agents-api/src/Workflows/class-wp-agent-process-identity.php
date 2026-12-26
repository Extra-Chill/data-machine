<?php
/**
 * Identifies the operating-system process behind the current request, and tells
 * whether a previously recorded process is certainly gone.
 *
 * Certainty is the whole contract: every value that cannot be read, or that was
 * recorded somewhere this process cannot inspect, yields STATE_UNKNOWN.
 *
 * @package AgentsAPI
 * @since   0.65.0
 */

namespace AgentsAPI\AI\Workflows;

defined( 'ABSPATH' ) || exit;

/**
 * Process identity built from the host, kernel, process id and start time.
 */
final class WP_Agent_Process_Identity {

	/** The process still exists and may still be running the recorded request. */
	public const STATE_ALIVE = 'alive';

	/** The process no longer exists (absent, or its id now belongs to another process). */
	public const STATE_GONE = 'gone';

	/** The process still exists but has moved on to a different request. */
	public const STATE_FINISHED = 'finished';

	/** Nothing certain can be said. */
	public const STATE_UNKNOWN = 'unknown';

	/** Linux `ESRCH`: no such process. */
	private const ESRCH = 3;

	/**
	 * Mount point of procfs. Only tests change it.
	 *
	 * @internal
	 * @var string
	 */
	public static string $proc_dir = '/proc';

	/**
	 * Random token of the current request. PHP resets statics between requests,
	 * so a surviving PHP-FPM worker gets a new token for each one.
	 *
	 * @var string
	 */
	private static string $request = '';

	/**
	 * Identity of the current process and request.
	 *
	 * @return array{host:string, kernel:string, pid:int, start:string, request:string}|null Null when it cannot be fully established.
	 */
	public static function current(): ?array {
		$host = gethostname();
		$pid  = getmypid();
		if ( ! is_string( $host ) || '' === $host || ! is_int( $pid ) || $pid <= 0 ) {
			return null;
		}

		// A procfs mounted for another PID namespace numbers processes differently.
		if ( self::link( 'self' ) !== (string) $pid ) {
			return null;
		}

		$kernel = self::kernel();
		$start  = self::start_time( $pid );
		if ( null === $kernel || null === $start ) {
			return null;
		}

		if ( '' === self::$request ) {
			self::$request = bin2hex( random_bytes( 8 ) );
		}

		return array(
			'host'    => $host,
			'kernel'  => $kernel,
			'pid'     => $pid,
			'start'   => $start,
			'request' => self::$request,
		);
	}

	/**
	 * State of a recorded process, as far as the current process can prove it.
	 *
	 * @param array<mixed> $recorded Identity previously returned by {@see self::current()}.
	 * @return string One of the STATE_* constants.
	 */
	public static function state( array $recorded ): string {
		$pid     = $recorded['pid'] ?? null;
		$start   = $recorded['start'] ?? null;
		$request = $recorded['request'] ?? null;
		if ( ! is_int( $pid ) || $pid <= 0 || ! is_string( $start ) || ! ctype_digit( $start ) || ! is_string( $request ) || '' === $request ) {
			return self::STATE_UNKNOWN;
		}

		$current = self::current();
		if ( null === $current || ( $recorded['host'] ?? null ) !== $current['host'] || ( $recorded['kernel'] ?? null ) !== $current['kernel'] ) {
			return self::STATE_UNKNOWN;
		}

		$running_start = self::start_time( $pid );
		if ( null === $running_start ) {
			// Not proof by itself: procfs can hide other users' processes (hidepid).
			return self::is_absent( $pid ) ? self::STATE_GONE : self::STATE_UNKNOWN;
		}
		if ( $running_start !== $start ) {
			return self::STATE_GONE;
		}

		// A non-threaded PHP process serves one request at a time, so if this very
		// process is on another request now, the recorded one has ended. What other
		// live processes are doing cannot be seen from here.
		if ( ! PHP_ZTS && $pid === $current['pid'] && $request !== $current['request'] ) {
			return self::STATE_FINISHED;
		}

		return self::STATE_ALIVE;
	}

	/**
	 * Whether the kernel says that no process has this id. A permission error
	 * means that one exists.
	 *
	 * @param int $pid Process id.
	 * @return bool
	 */
	private static function is_absent( int $pid ): bool {
		if ( ! function_exists( 'posix_kill' ) || ! function_exists( 'posix_get_last_error' ) ) {
			return false;
		}
		return ! posix_kill( $pid, 0 ) && self::ESRCH === posix_get_last_error();
	}

	/**
	 * Start time of a process, in clock ticks since boot (field 22 of its stat).
	 *
	 * @param int $pid Process id.
	 * @return string|null
	 */
	private static function start_time( int $pid ): ?string {
		$stat = self::read( $pid . '/stat' );
		// The second field is the command name in parentheses and may itself
		// contain spaces and parentheses, so count from the last one.
		$end = null === $stat ? false : strrpos( $stat, ')' );
		if ( null === $stat || false === $end ) {
			return null;
		}
		$fields = explode( ' ', trim( substr( $stat, $end + 1 ) ) );
		$start  = $fields[19] ?? '';
		return ctype_digit( $start ) ? $start : null;
	}

	/**
	 * The scope in which process ids and start times are comparable: this boot
	 * of this kernel, and its PID and time namespaces. Containers and cloned
	 * machines can share a host name, so the host name alone is not enough.
	 *
	 * @return string|null
	 */
	private static function kernel(): ?string {
		$boot = trim( (string) self::read( 'sys/kernel/random/boot_id' ) );
		$pids = self::link( 'self/ns/pid' );
		if ( '' === $boot || null === $pids ) {
			return null;
		}
		// Kernels before 5.6 have no time namespaces.
		return $boot . ' ' . $pids . ' ' . (string) self::link( 'self/ns/time' );
	}

	/**
	 * Read a procfs file.
	 *
	 * @param string $path Path below the procfs mount point.
	 * @return string|null
	 */
	private static function read( string $path ): ?string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A vanished process or open_basedir is an expected outcome.
		$contents = @file_get_contents( self::$proc_dir . '/' . $path );
		return is_string( $contents ) && '' !== $contents ? $contents : null;
	}

	/**
	 * Read a procfs symbolic link.
	 *
	 * @param string $path Path below the procfs mount point.
	 * @return string|null
	 */
	private static function link( string $path ): ?string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing procfs or open_basedir is an expected outcome.
		$target = @readlink( self::$proc_dir . '/' . $path );
		return is_string( $target ) ? $target : null;
	}
}
