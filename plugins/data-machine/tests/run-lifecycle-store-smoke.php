<?php
/**
 * Smoke test for generic run lifecycle storage.
 *
 * Run with: php tests/run-lifecycle-store-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Core {
	class RunMetrics {
		public static function start( int $job_id, array $metadata = array() ): bool {
			return true;
		}

		public static function complete( int $job_id, string $status ): bool {
			return true;
		}
	}
}

namespace DataMachine\Core\Database\RunMetadata {
	class RunMetadata {
		public function replace_for_engine_data( int $job_id, array $data ): void {
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}
	if ( ! defined( 'OBJECT' ) ) {
		define( 'OBJECT', 'OBJECT' );
	}

	if ( ! function_exists( 'absint' ) ) {
		function absint( $value ): int {
			return abs( (int) $value );
		}
	}

	if ( ! function_exists( 'sanitize_key' ) ) {
		function sanitize_key( $key ): string {
			return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
		}
	}

	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( $value ): string {
			return trim( strip_tags( (string) $value ) );
		}
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data, int $flags = 0, int $depth = 512 ) {
			return json_encode( $data, $flags, $depth );
		}
	}

	if ( ! function_exists( 'current_time' ) ) {
		function current_time( string $type, bool $gmt = false ): string {
			return gmdate( 'Y-m-d H:i:s' );
		}
	}

	if ( ! function_exists( 'do_action' ) ) {
		function do_action( string $hook, ...$args ): void {}
	}

	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook, $value, ...$args ) {
			return $value;
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $value ): bool {
			return $value instanceof WP_Error;
		}
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
		}
	}

	if ( ! function_exists( 'wp_cache_get' ) ) {
		function wp_cache_get( $key, string $group = '' ) {
			return $GLOBALS['datamachine_run_lifecycle_cache'][ $group ][ $key ] ?? false;
		}
	}

	if ( ! function_exists( 'wp_cache_set' ) ) {
		function wp_cache_set( $key, $value, string $group = '' ): bool {
			$GLOBALS['datamachine_run_lifecycle_cache'][ $group ][ $key ] = $value;
			return true;
		}
	}

	if ( ! function_exists( 'wp_cache_delete' ) ) {
		function wp_cache_delete( $key, string $group = '' ): bool {
			unset( $GLOBALS['datamachine_run_lifecycle_cache'][ $group ][ $key ] );
			return true;
		}
	}

	if ( ! class_exists( 'wpdb' ) ) {
		class wpdb {
			public $prefix;
			public $insert_id;
			public $last_error;
		}
	}

	class Datamachine_Run_Lifecycle_Smoke_Wpdb extends wpdb {
		public function __construct() {
			$this->prefix     = 'wp_';
			$this->insert_id  = 0;
			$this->last_error = '';
		}

		/** @var array<int,array<string,mixed>> */
		public array $rows = array();

		public function insert( $table, $data, $format = null ) {
			++$this->insert_id;
			$this->rows[ $this->insert_id ] = array_merge(
				array(
					'job_id'       => $this->insert_id,
					'engine_data'  => null,
					'task_type'    => null,
					'handler_slug' => null,
					'created_at'   => '2026-06-19 11:59:00',
					'completed_at' => null,
				),
				$data
			);
			return 1;
		}

		public function update( $table, $data, $where, $format = null, $where_format = null ) {
			$job_id = (int) ( $where['job_id'] ?? 0 );
			if ( ! isset( $this->rows[ $job_id ] ) ) {
				return 0;
			}

			foreach ( $where as $column => $expected ) {
				if ( 'job_id' === $column ) {
					continue;
				}

				$current = $this->rows[ $job_id ][ $column ] ?? null;
				if ( null === $expected ) {
					if ( null !== $current ) {
						return 0;
					}
					continue;
				}

				if ( (string) $current !== (string) $expected ) {
					return 0;
				}
			}

			$this->rows[ $job_id ] = array_merge( $this->rows[ $job_id ], $data );
			return 1;
		}

		public function prepare( $query, ...$args ) {
			return array( $query, $args );
		}

		public bool $interrupt_accounting = false;

		public function query( $query ) {
			if ( is_array( $query ) ) {
				list( $sql, $args ) = $query;
				if ( str_starts_with( $sql, 'UPDATE %i SET %i = %s' ) ) {
					// Engine-data CAS binds column/value pairs, then the job ID and (for non-NULL snapshots) the old bytes in hex.
					$expected = str_contains( $sql, 'HEX(engine_data) = %s' ) ? hex2bin( array_pop( $args ) ) : null;
					$job_id   = (int) array_pop( $args );
					$data     = array();
					for ( $i = 1; $i < count( $args ); $i += 2 ) {
						$data[ $args[ $i ] ] = $args[ $i + 1 ];
					}
					return $this->update( $args[0], $data, array( 'job_id' => $job_id, 'engine_data' => $expected ) );
				} elseif ( str_contains( $sql, 'SET terminal_accounting_owner = %s' ) ) {
					list( , $owner, $claimed_at, $job_id, $state, $cutoff ) = $args;
					$row = $this->rows[ $job_id ];
					if ( $state !== $row['terminal_accounting_state'] || ( null !== $row['terminal_accounting_owner'] && $row['terminal_accounting_claimed_at'] >= $cutoff ) ) {
						return 0;
					}
					$this->rows[ $job_id ]['terminal_accounting_owner']      = $owner;
					$this->rows[ $job_id ]['terminal_accounting_claimed_at'] = $claimed_at;
					if ( $this->interrupt_accounting ) {
						throw new \RuntimeException( 'Interrupted after accounting lease acquisition' );
					}
				} elseif ( str_contains( $sql, 'SET terminal_accounting_state = %d' ) ) {
					list( , $next_state, $job_id, $state, $owner ) = $args;
					$row = $this->rows[ $job_id ];
					if ( $state !== $row['terminal_accounting_state'] || $owner !== $row['terminal_accounting_owner'] ) {
						return 0;
					}
					$this->rows[ $job_id ]['terminal_accounting_state']      = $next_state;
					$this->rows[ $job_id ]['terminal_accounting_owner']      = null;
					$this->rows[ $job_id ]['terminal_accounting_claimed_at'] = null;
				}
			}
			return 1;
		}

		public function get_results( array $query ): array {
			list( , $args ) = $query;
			return array_slice( $this->incomplete_rows( $args[1] ), 0, $args[2] );
		}

		private function incomplete_rows( int $complete_state ): array {
			return array_values( array_filter( $this->rows, static fn( array $row ): bool => isset( $row['terminal_accounting_state'] ) && $row['terminal_accounting_state'] < $complete_state ) );
		}

		public function get_var( $query = null ) {
			if ( is_array( $query ) ) {
				list( $sql, $args ) = $query;
				if ( str_contains( $sql, 'COUNT(j.job_id)' ) ) {
					return count( $this->incomplete_rows( $args[1] ) );
				}
				if ( str_contains( $sql, 'SELECT terminal_accounting_state' ) ) {
					return $this->rows[ $args[1] ]['terminal_accounting_state'] ?? null;
				}
			}
			return is_string( $query ) && str_contains( $query, 'max_allowed_packet' ) ? 67108864 : null;
		}

		public function get_row( $query = null, $output = OBJECT, $y = 0 ) {
			$args   = is_array( $query ) ? ( $query[1] ?? array() ) : array();
			$job_id = (int) end( $args );
			$row    = $this->rows[ $job_id ] ?? null;
			return $row ?: null;
		}
	}

	$wpdb = new Datamachine_Run_Lifecycle_Smoke_Wpdb();

	require_once __DIR__ . '/../inc/Core/JobStatus.php';
	require_once __DIR__ . '/../inc/Core/Database/BaseRepository.php';
	require_once __DIR__ . '/../inc/Core/Database/LifecycleStateTransition.php';
	require_once __DIR__ . '/../inc/Core/Database/TransactionScope.php';
	require_once __DIR__ . '/../inc/Core/EngineData.php';
	require_once __DIR__ . '/../inc/Core/RunLifecycleStore.php';
	require_once __DIR__ . '/../inc/Core/Database/Jobs/Jobs.php';

	require_once __DIR__ . '/../inc/Abilities/Job/ReconcileTerminalAccountingAbility.php';

	use DataMachine\Abilities\Job\ReconcileTerminalAccountingAbility;
	use DataMachine\Core\Database\Jobs\Jobs;
	use DataMachine\Core\RunLifecycleStore;

	$failures = array();
	$passes   = 0;

	$assert = static function ( bool $condition, string $label ) use ( &$failures, &$passes ): void {
		if ( $condition ) {
			++$passes;
			return;
		}

		$failures[] = $label;
	};

	$store = new RunLifecycleStore();
	$run   = $store->create_run( 'deterministic_loop', array( 'label' => 'Generic lifecycle proof' ) );

	$assert( is_array( $run ) && 'job:1' === ( $run['run_id'] ?? '' ), 'create_run returns stable job-backed run_id' );
	$assert( 'deterministic_loop' === ( $run['run_type'] ?? '' ), 'create_run records generic run_type' );
	$assert( 'pending' === ( $run['status'] ?? '' ), 'create_run records pending status' );
	$assert( 1 === ( $run['attempt'] ?? 0 ), 'create_run initializes attempt' );

	$stored_lifecycle = json_decode( (string) $wpdb->rows[1]['engine_data'], true )[ RunLifecycleStore::META_KEY ] ?? array();
	$assert( ! array_key_exists( 'status', $stored_lifecycle ), 'create_run does not mirror status into engine_data.run_lifecycle' );

	$started = $store->start_run( 'job:1' );
	$assert( 'processing' === ( $started['status'] ?? '' ), 'start_run transitions to processing' );

	$stored_lifecycle = json_decode( (string) $wpdb->rows[1]['engine_data'], true )[ RunLifecycleStore::META_KEY ] ?? array();
	$assert( ! array_key_exists( 'status', $stored_lifecycle ) && 'processing' === $wpdb->rows[1]['status'], 'transitions write status to the job row only' );

	$waiting = $store->wait_run( 'job:1', array( 'gate' => 'manual' ) );
	$assert( 'waiting' === ( $waiting['status'] ?? '' ), 'wait_run transitions to waiting' );

	$resumed = $store->resume_run( 'job:1' );
	$assert( 'processing' === ( $resumed['status'] ?? '' ) && 2 === ( $resumed['attempt'] ?? 0 ), 'resume_run transitions to processing and increments attempt' );

	$with_replay = $store->append_replay_event( 'job:1', 'step_completed', array( 'step' => 'fetch' ) );
	$assert( 1 === count( $with_replay['replay_events'] ?? array() ), 'append_replay_event stores replay ledger entries' );

	$with_artifact = $store->add_artifact_ref( 'job:1', 'datamachine://jobs/1/artifacts/result' );
	$assert( array( 'datamachine://jobs/1/artifacts/result' ) === ( $with_artifact['artifact_refs'] ?? array() ), 'add_artifact_ref stores portable artifact refs' );

	$completed = $store->complete_run( 'job:1' );
	$assert( 'completed' === ( $completed['status'] ?? '' ), 'complete_run transitions to completed' );

	$failed_after_final = $store->fail_run( 'job:1', 'too late' );
	$assert( false === $failed_after_final, 'terminal runs are immutable through fail_run' );

	$stored_lifecycle = json_decode( (string) $wpdb->rows[1]['engine_data'], true )[ RunLifecycleStore::META_KEY ] ?? array();
	$assert( ! array_key_exists( 'status', $stored_lifecycle ) && ! empty( $stored_lifecycle['completed_at'] ), 'terminal transition keeps timestamps but not a status mirror' );

	// Legacy rows carrying a stale mirror never override the job row and are cleaned on next write.
	$wpdb->rows[1]['engine_data'] = json_encode( array( RunLifecycleStore::META_KEY => array_merge( $stored_lifecycle, array( 'status' => 'pending' ) ) ) );
	$legacy                       = $store->get_run( 'job:1' );
	$assert( 'completed' === ( $legacy['status'] ?? '' ), 'get_run ignores a stale legacy run_lifecycle.status and reads the job row' );
	$store->append_replay_event( 'job:1', 'legacy_cleanup' );
	$cleaned = json_decode( (string) $wpdb->rows[1]['engine_data'], true )[ RunLifecycleStore::META_KEY ] ?? array();
	$assert( ! array_key_exists( 'status', $cleaned ), 'next lifecycle write drops the legacy status mirror' );

	$cancel_candidate = $store->create_run( 'deterministic_loop' );
	$cancelled        = $store->cancel_run( $cancel_candidate['run_id'] ?? '' );
	$assert( 'cancelled' === ( $cancelled['status'] ?? '' ), 'cancel_run transitions to cancelled' );

	$jobs   = new Jobs();
	$job_id = $jobs->create_job( array( 'label' => 'Interrupted accounting' ) );

	$wpdb->interrupt_accounting = true;
	try {
		$jobs->complete_job( $job_id, 'completed' );
		$assert( false, 'the database operation is interrupted after the terminal commit' );
	} catch ( RuntimeException $exception ) {
		$assert( 'Interrupted after accounting lease acquisition' === $exception->getMessage(), 'the database operation is interrupted after the terminal commit' );
	} finally {
		$wpdb->interrupt_accounting = false;
	}
	$incomplete = $jobs->get_job( $job_id );
	$assert( 'completed' === $incomplete['status'] && 0 === $incomplete['terminal_accounting_state'], 'job is completed but accounting is incomplete' );
	$ability = ( new ReflectionClass( ReconcileTerminalAccountingAbility::class ) )->newInstanceWithoutConstructor();
	$live    = $ability->execute( array( 'limit' => 1 ) );
	$assert( 1 === $live['summary']['in_progress'] && $incomplete['terminal_accounting_owner'] === $jobs->get_job( $job_id )['terminal_accounting_owner'], 'recovery leaves the live owner alone' );

	$wpdb->rows[ $job_id ]['terminal_accounting_claimed_at'] = '2000-01-01 00:00:00';
	$recovered = $ability->execute( array( 'limit' => 1 ) );
	$finished  = $jobs->get_job( $job_id );
	$assert( 1 === $recovered['summary']['reconciled'] && Jobs::TERMINAL_ACCOUNTING_COMPLETE === $finished['terminal_accounting_state'], 'recovery completes the receipt after the lease expires' );
	$assert( $incomplete['completed_at'] === $finished['engine_data'][ RunLifecycleStore::META_KEY ]['completed_at'], 'replay preserves the completion timestamp' );

	if ( $failures ) {
		echo '=== run-lifecycle-store-smoke: ' . count( $failures ) . " FAILURE(S) ===\n";
		foreach ( $failures as $failure ) {
			echo "  [FAIL] {$failure}\n";
		}
		exit( 1 );
	}

	echo "=== run-lifecycle-store-smoke: ALL PASS ({$passes} assertions) ===\n";
}
