<?php
/**
 * Process-level exit coverage for the Data Machine worker deadline guard.
 *
 * Run with: php tests/worker-process-exit-smoke.php
 *
 * `worker run` already bounds its work loop, but `--once` and `--time-limit`
 * are process-level promises (see issue #3431): after a terminal pass the
 * process must exit, and the wall-clock budget must terminate a hung pass or
 * shutdown path without an external kill. This smoke test arms the same
 * WorkerProcessDeadline guard the CLI command arms, models both failure shapes
 * in child processes, and asserts each child terminates within a bound.
 *
 * @package DataMachine\Tests
 */

namespace {
	$worker_command_file = __DIR__ . '/../inc/Cli/Commands/WorkerCommand.php';
	$deadline_file       = __DIR__ . '/../inc/Cli/WorkerProcessDeadline.php';
	$worker_src          = file_get_contents( $worker_command_file ) ?: '';
	$deadline_src        = file_get_contents( $deadline_file ) ?: '';

	$assertions = 0;

	$assert_true = static function ( bool $condition, string $message ): void {
		global $assertions;
		++$assertions;
		if ( ! $condition ) {
			fwrite( STDERR, "FAIL: {$message}\n" );
			exit( 1 );
		}
	};

	$assert_contains = static function ( string $needle, string $haystack, string $message ) use ( $assert_true ): void {
		$assert_true( false !== strpos( $haystack, $needle ), $message );
	};

	$assert_contains( 'WorkerProcessDeadline::arm( $time_limit )', $worker_src, 'worker arms the process deadline for its time limit' );
	$assert_contains( 'if ( $time_limit > 0 )', $worker_src, 'worker only arms the deadline when a time limit is configured' );
	$assert_contains( 'pcntl_alarm', $deadline_src, 'deadline guard enforces its bound with a process alarm' );
	$assert_contains( 'SIGKILL', $deadline_src, 'deadline guard escalates when its first exit is trapped' );

	$mode = $argv[1] ?? '';
	$assert_contains( 'self::runDeadlineCallbacks();', $deadline_src, 'deadline guard runs attribution callbacks before exiting' );
	$assert_contains( "WorkerProcessDeadline::onDeadline( array( InFlightStep::class, 'recordDeadlineFailure' ) )", $worker_src, 'worker attributes deadline kills to the in-flight job' );

	if ( ! in_array( $mode, array( 'once', 'time-limit', 'normal', 'callback' ), true ) ) {
		$run_child = static function ( string $child_mode, int $expected_exit, float $bound_seconds ) use ( $assert_true ): string {
			$started_at = microtime( true );
			$process    = proc_open(
				array( PHP_BINARY, __FILE__, $child_mode ),
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes
			);
			$assert_true( is_resource( $process ), "child process {$child_mode} started." );

			$status = array( 'running' => true );
			while ( $status['running'] ) {
				$status = proc_get_status( $process );
				if ( $status['running'] ) {
					$assert_true( microtime( true ) - $started_at <= $bound_seconds, "child process {$child_mode} terminated within {$bound_seconds} seconds without an external kill." );
					usleep( 50000 );
				}
			}

			$assert_true( $expected_exit === $status['exitcode'], "child process {$child_mode} exited with status {$expected_exit}." );
			$stdout = (string) stream_get_contents( $pipes[1] );
			stream_get_contents( $pipes[2] );
			fclose( $pipes[1] );
			fclose( $pipes[2] );
			proc_close( $process );
			return $stdout;
		};

		if ( ! function_exists( 'pcntl_alarm' ) ) {
			echo "SKIP ({$assertions} assertions; pcntl unavailable, loop-level bounds unchanged)\n";
			exit( 0 );
		}

		$run_child( 'once', 124, 8.0 );
		$run_child( 'time-limit', 124, 8.0 );
		$run_child( 'normal', 0, 8.0 );
		$callback_out = $run_child( 'callback', 124, 8.0 );
		$assert_contains( 'deadline-callback:1', $callback_out, 'deadline callback received the armed seconds before the forced exit' );
		$assert_true( false === strpos( $callback_out, 'after-throw' ), 'a throwing deadline callback does not resume the hung work' );

		echo "OK ({$assertions} assertions)\n";
		exit( 0 );
	}

	define( 'ABSPATH', __DIR__ . '/../' );
	require_once __DIR__ . '/../inc/Cli/WorkerProcessDeadline.php';

	if ( 'once' === $mode ) {
		// The observed #3431 failure: the terminal summary is printed, then the
		// shutdown path never returns.
		\DataMachine\Cli\WorkerProcessDeadline::arm( 1, 2 );
		echo "passes 1 stop_reason once\n";
		register_shutdown_function(
			static function (): void {
				$started_at = microtime( true );
				while ( microtime( true ) - $started_at < 60 ) {
					// Model the unreleased shutdown-path handle.
				}
			}
		);
		exit( 0 );
	}

	if ( 'time-limit' === $mode ) {
		// A pass that ignores every cooperative bound and burns CPU.
		\DataMachine\Cli\WorkerProcessDeadline::arm( 1, 2 );
		echo "pass\n";
		while ( true ) {
			// Model a non-terminating work loop.
		}
	}

	if ( 'callback' === $mode ) {
		// Attribution callbacks run once before exit; a throwing one cannot block it.
		\DataMachine\Cli\WorkerProcessDeadline::onDeadline(
			static function ( int $seconds ): void {
				echo 'deadline-callback:' . $seconds . "\n";
			}
		);
		\DataMachine\Cli\WorkerProcessDeadline::onDeadline(
			static function (): void {
				throw new \RuntimeException( 'attribution failed' );
			}
		);
		\DataMachine\Cli\WorkerProcessDeadline::arm( 1, 2 );
		while ( true ) {
			// Model a step that never returns.
		}
		echo "after-throw\n";
	}

	\DataMachine\Cli\WorkerProcessDeadline::arm( 30, 2 );
	echo "ok\n";
	exit( 0 );
}
