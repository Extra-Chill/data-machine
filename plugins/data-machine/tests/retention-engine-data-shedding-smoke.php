<?php
/**
 * Smoke coverage for successful-job engine_data shedding (#2622, #4500, #4661).
 *
 * Run with: php tests/retention-engine-data-shedding-smoke.php
 * Uses an in-memory SQLite database and shims MySQL's JSON_CONTAINS_PATH
 * and byte-length semantics to exercise the MySQL-shaped queries as well.
 *
 * @package DataMachine\Tests
 */

declare( strict_types=1 );

// phpcs:ignore Universal.Namespaces.DisallowCurlyBraceSyntax.Forbidden, Universal.Namespaces.DisallowDeclarationWithoutName.Forbidden -- Standalone WordPress stubs must be global.
namespace {

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.DB.RestrictedClasses.mysql__PDO, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- CLI-only test with an in-memory database and no WordPress bootstrap.

	use DataMachine\Core\Database\Jobs\Jobs;
	use DataMachine\Engine\AI\System\SystemAgentServiceProvider;
	use DataMachine\Engine\AI\System\Tasks\Retention\RetentionCleanup;
	use DataMachine\Engine\AI\System\Tasks\Retention\RetentionEngineDataTask;

	define( 'ABSPATH', __DIR__ . '/../' );
	define( 'DAY_IN_SECONDS', 86400 );

	$root = dirname( __DIR__ );
	require_once $root . '/inc/Core/Database/BaseRepository.php';
	require_once $root . '/inc/Core/Flows/WebhookCredentials.php';
	require_once $root . '/inc/Core/Database/Jobs/Jobs.php';
	require_once $root . '/inc/Core/EngineStateLedger.php';
	require_once $root . '/inc/Core/JobStatus.php';
	require_once $root . '/inc/Core/PacketEngineData.php';
	require_once $root . '/inc/Engine/AI/System/Tasks/SystemTask.php';
	require_once $root . '/inc/Engine/AI/System/Tasks/JobReaperTask.php';
	require_once $root . '/inc/Engine/AI/System/Tasks/Retention/RetentionTask.php';
	require_once $root . '/inc/Engine/AI/System/Tasks/Retention/RetentionEngineDataTask.php';
	require_once $root . '/inc/Engine/AI/System/Tasks/Retention/RetentionCleanup.php';
	require_once $root . '/inc/Engine/AI/System/SystemAgentServiceProvider.php';

	function wp_cache_delete( int $key, string $group ): bool {
		$GLOBALS['eds_cache_deletes'][ $group ][] = $key;
		return true;
	}

	function do_action( ...$args ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Stub signature.

	function sanitize_key( string $key ): string {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) );
	}

	$failed = 0;
	$total  = 0;

	function assert_eds( string $name, bool $condition ): void {
		global $failed, $total;
		++$total;
		if ( $condition ) {
			echo "  [PASS] {$name}\n";
			return;
		}

		++$failed;
		echo "  [FAIL] {$name}\n";
	}

	echo "=== retention-engine-data-shedding-smoke ===\n";

	// Call the provider without booting WordPress hooks.
	$provider = ( new \ReflectionClass( SystemAgentServiceProvider::class ) )->newInstanceWithoutConstructor();
	$schedule = $provider->getBuiltInSchedules( array() )[ RetentionCleanup::TASK_ENGINE_DATA ];
	assert_eds( 'sweep uses the hourly interval, including its first run', 'hourly' === $schedule['interval'] && '+1 hour' === $schedule['first_run_arg'] );
	assert_eds( 'shedding is registered and still supports a manual run', RetentionEngineDataTask::class === $provider->getBuiltInTasks( array() )[ RetentionCleanup::TASK_ENGINE_DATA ] && RetentionEngineDataTask::getTaskMeta()['supports_run'] );
	assert_eds( 'window is one hour', 3600 === (int) round( RetentionCleanup::engineDataTerminalMaxAgeDays() * DAY_IN_SECONDS ) );

	// handler_slug extraction matches the legacy REGEXP_SUBSTR slice.
	$ref = new \ReflectionMethod( Jobs::class, 'extract_handler_slug' );
	$ref->setAccessible( true );
	assert_eds( 'extract_handler_slug pulls the first handler_slug from the blob', 'rss' === $ref->invoke( null, '{"x":1,"handler_slug":"rss","more":"y"}' ) );
	assert_eds( 'extract_handler_slug returns empty when no handler_slug present', '' === $ref->invoke( null, '{"x":1,"task_type":"foo"}' ) );

	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install the standalone database adapter.
	$GLOBALS['wpdb'] = new class() {
		public string $prefix = 'wp_';
		public \PDO $pdo;
		public array $batch_sizes     = array();
		public array $selects         = array();
		public bool $reopen_on_update = true;

		public function __construct() {
			$this->pdo = new \PDO( 'sqlite::memory:' );
			$this->pdo->exec( 'CREATE TABLE wp_datamachine_jobs (job_id INTEGER PRIMARY KEY, status TEXT, created_at TEXT NOT NULL, completed_at TEXT, terminal_accounting_state INTEGER, engine_data TEXT, handler_slug TEXT)' );
			$this->pdo->sqliteCreateFunction( 'JSON_CONTAINS_PATH', static function ( string $json, string $mode, string ...$paths ): int {
				if ( 'one' !== $mode ) {
					throw new \LogicException( 'Expected one matching JSON path' );
				}
				$data = json_decode( $json, true );
				foreach ( $paths as $path ) {
					if ( is_array( $data ) && array_key_exists( substr( $path, 2 ), $data ) ) {
						return 1;
					}
				}
				return 0;
			} );
			$this->pdo->sqliteCreateFunction( 'LENGTH', 'strlen', 1 );
			$this->pdo->sqliteCreateFunction( 'GREATEST', 'max' );
		}

		public function prepare( string $query, array $args ): string {
			$index = 0;
			$sql   = preg_replace_callback( '/%[ids]/', function ( array $token ) use ( $args, &$index ): string {
				$value = $args[ $index++ ];
				return match ( $token[0] ) {
					'%i' => '"' . str_replace( '"', '""', $value ) . '"',
					'%d' => (string) (int) $value,
					'%s' => $this->pdo->quote( $value ),
				};
			}, $query );
			if ( count( $args ) !== $index ) {
				throw new \LogicException( 'Unexpected prepare arguments' );
			}
			return $sql;
		}

		public function get_var( string $query ): mixed {
			return $this->pdo->query( $query )->fetchColumn();
		}

		public function get_col( string $query ): array {
			$this->selects[] = $query;
			return $this->pdo->query( $query )->fetchAll( \PDO::FETCH_COLUMN );
		}

		public function query( string $query ): int {
			if ( ! preg_match( '/^UPDATE .* WHERE job_id IN \(([\d, ]+)\)/', $query, $match ) ) {
				throw new \LogicException( 'Shedding must use bounded updates, not rebuild tables' );
			}
			$this->batch_sizes[] = count( explode( ',', $match[1] ) );
			if ( $this->reopen_on_update ) {
				$this->reopen_on_update = false;
				$this->pdo->exec( "UPDATE wp_datamachine_jobs SET status = 'processing', completed_at = NULL WHERE job_id = 1" );
			}
			return $this->pdo->exec( $query );
		}
	};

	$now      = time();
	$old      = gmdate( 'Y-m-d H:i:s', $now - 3660 );
	$fresh    = gmdate( 'Y-m-d H:i:s', $now - 3540 );
	$retained = array(
		'job_summary'              => array( 'headline' => 'Imported café' ),
		'artifact_files'           => array( array( 'artifact_ref' => 'job-1:report' ) ),
		'run_metrics'              => array( 'counts' => array( 'processed' => 1 ) ),
		'batch'                    => true,
		'flow_config'              => array( 'ai-step' => array( 'step_type' => 'ai' ) ),
		'direct_step_data_packets' => array( 'ai-step' => array( 'input' ) ),
	);
	$compact  = json_encode( $retained, JSON_UNESCAPED_UNICODE );
	$original = json_encode(
		$retained + array(
			'_engine_state_ledger'      => array( array( 'patch' => str_repeat( 'x', 4096 ) ) ),
			'packet_seed_restore'       => null,
			'batch_state'               => array( 'offset' => 1 ),
			'packet_fanout_transfer'    => array( 'state' => 'adopted' ),
			'sync_runner_input_packets' => array( 'input' ),
		),
		JSON_UNESCAPED_UNICODE
	);

	// Leave a minute of slack on either side of the lookback to avoid timing races.
	$recent  = gmdate( 'Y-m-d H:i:s', $now - 7200 );
	$inside  = gmdate( 'Y-m-d H:i:s', $now - 2 * DAY_IN_SECONDS + 60 );
	$outside = gmdate( 'Y-m-d H:i:s', $now - 2 * DAY_IN_SECONDS - 60 );
	$insert  = $wpdb->pdo->prepare( 'INSERT INTO wp_datamachine_jobs (status, completed_at, terminal_accounting_state, engine_data, created_at, handler_slug) VALUES (?, ?, ?, ?, ?, ?)' );
	for ( $i = 0; $i < 2001; ++$i ) {
		$job_status = array( 'completed', 'completed_no_items', 'agent_skipped' )[ $i % 3 ];
		$insert->execute( array( $job_status, $old, 0 === $i % 2 ? Jobs::TERMINAL_ACCOUNTING_COMPLETE : null, $original, 2000 === $i ? $inside : $recent, 'rss' ) );
	}

	$protected = array(
		'fresh success'         => array( 'completed', $fresh, null, $original, $recent ),
		'failed job'            => array( 'failed', $old, null, $original, $recent ),
		'legacy failed job'     => array( 'failed - timeout', $old, null, $original, $recent ),
		'cancelled job'         => array( 'cancelled', $old, null, $original, $recent ),
		'live job'              => array( 'processing', null, null, $original, $recent ),
		'success without date'  => array( 'completed', null, null, $original, $recent ),
		'pending accounting'    => array( 'completed', $old, 0, $original, $recent ),
		'already compact'       => array( 'completed', $old, null, $compact, $recent ),
		'malformed JSON'        => array( 'completed', $old, null, '{', $recent ),
		'just outside lookback' => array( 'agent_skipped', $old, Jobs::TERMINAL_ACCOUNTING_COMPLETE, $original, $outside ),
	);
	foreach ( $protected as $row ) {
		$insert->execute( array_merge( $row, array( 'rss' ) ) );
	}

	assert_eds( 'dry-run count includes the job just inside the lookback but not the one just outside', 2001 === RetentionCleanup::countEngineDataTerminalJobs() );
	assert_eds( 'dry-run bytes count only runtime data and exclude the job just outside the lookback', 2001 * ( strlen( $original ) - strlen( $compact ) ) === RetentionCleanup::countEngineDataReclaimableBytes() );
	assert_eds( 'dry run does not update rows', array() === $wpdb->batch_sizes );

	$result = RetentionCleanup::cleanupEngineData();
	assert_eds( 'cleanup uses multiple bounded updates', array( 1000, 1000, 1 ) === $wpdb->batch_sizes && 2000 === $result['updated'] && ! $result['hit_limit'] );
	assert_eds( 'compacted rows invalidate the engine-data cache', in_array( 2, $GLOBALS['eds_cache_deletes']['datamachine_engine_data'], true ) );
	assert_eds( 'job reopened after selection kept its blob', $original === $wpdb->get_var( 'SELECT engine_data FROM wp_datamachine_jobs WHERE job_id = 1' ) );
	$compacted = $wpdb->get_col( 'SELECT engine_data FROM wp_datamachine_jobs WHERE job_id BETWEEN 2 AND 2001' );
	assert_eds( 'all three success statuses shed only their working state', array( $compact ) === array_values( array_unique( $compacted ) ) );
	assert_eds( 'job just inside the lookback shed its working state', $compact === $wpdb->get_var( 'SELECT engine_data FROM wp_datamachine_jobs WHERE job_id = 2001' ) );
	assert_eds( 'cleanup keeps job rows and promoted handler slug', 2001 + count( $protected ) === (int) $wpdb->get_var( "SELECT COUNT(*) FROM wp_datamachine_jobs WHERE handler_slug = 'rss'" ) );

	$job_id = 2002;
	foreach ( $protected as $name => $row ) {
		assert_eds( $name . ' kept its engine_data unchanged', $row[3] === $wpdb->get_var( $wpdb->prepare( 'SELECT engine_data FROM wp_datamachine_jobs WHERE job_id = %d', array( $job_id ) ) ) );
		++$job_id;
	}

	$wpdb->batch_sizes = array();
	assert_eds( 'a second pass finds nothing left to shed', 0 === RetentionCleanup::cleanupEngineData()['updated'] && array() === $wpdb->batch_sizes );

	// The primary-key scan must begin at the first job inside the lookback.
	$age_jobs = $wpdb->pdo->prepare( 'UPDATE wp_datamachine_jobs SET created_at = ? WHERE job_id <= ?' );
	$age_jobs->execute( array( $outside, 2001 ) );
	$wpdb->selects = array();
	RetentionCleanup::cleanupEngineData();
	assert_eds( 'sweep starts at the first recent job, not the first retained one', 1 === count( $wpdb->selects ) && str_contains( $wpdb->selects[0], 'job_id > 2001 ' ) );
	$age_jobs->execute( array( $outside, PHP_INT_MAX ) );
	$wpdb->selects = array();
	assert_eds( 'sweep skips the scan when no job is recent', 0 === RetentionCleanup::cleanupEngineData()['updated'] && array() === $wpdb->selects );

	// Exercise the native SQLite eligibility expression, including a JSON null key.
	define( 'DB_ENGINE', 'sqlite' );
	$insert->execute( array( 'completed', $old, null, '{"batch_state":null}', $recent, 'rss' ) );
	assert_eds( 'SQLite selects and sheds runtime keys without JSON_CONTAINS_PATH', 1 === RetentionCleanup::countEngineDataTerminalJobs() && 1 === RetentionCleanup::cleanupEngineData()['updated'] && 0 === RetentionCleanup::countEngineDataTerminalJobs() );

	if ( $failed > 0 ) {
		echo "\nretention-engine-data-shedding-smoke failed: {$failed}/{$total} assertions failed.\n";
		exit( 1 );
	}

	echo "\nretention-engine-data-shedding-smoke passed: {$total} assertions.\n";
}
