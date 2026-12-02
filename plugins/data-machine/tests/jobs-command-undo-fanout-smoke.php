<?php
/** Smoke test for the registered jobs undo path with fan-out effects. */

namespace DataMachine\Core\Database\Jobs {
	class Jobs {
		public static array $jobs = array();
		public static array $children = array();

		public function get_job( int $id ): ?array {
			return self::$jobs[ $id ] ?? null;
		}

		public function get_children( int $id ): array {
			return self::$children[ $id ] ?? array();
		}

		public function store_engine_data( int $id, array $data ): bool {
			self::$jobs[ $id ]['engine_data'] = $data;
			return true;
		}
	}
}

namespace {
	use DataMachine\Abilities\Job\UndoJobsAbility;
	use DataMachine\Core\Database\Jobs\Jobs;
	use DataMachine\Engine\AI\System\Tasks\SystemTask;

	define( 'ABSPATH', __DIR__ . '/' );
	require_once __DIR__ . '/../vendor/composer/ClassLoader.php';
	$loader = new \Composer\Autoload\ClassLoader();
	$loader->addPsr4( 'DataMachine\\', __DIR__ . '/../inc/' );
	$loader->register();

	function add_action( string $hook, callable $callback ): void {}
	function doing_action( string $hook ): bool { return false; }
	function did_action( string $hook ): int { return 0; }
	function is_wp_error( $value ): bool { return $value instanceof \WP_Error; }
	function current_time( string $type ): string { return '2026-04-26 00:00:00'; }
	function do_action( string $hook, ...$args ): void {}
	function apply_filters( string $hook, $value ) {
		return 'datamachine_tasks' === $hook ? array( 'fixture' => UndoFixtureTask::class ) : $value;
	}

	class UndoFixtureTask extends SystemTask {
		public static array $reverted = array();
		public function getTaskType(): string { return 'fixture'; }
		public function executeTask( int $jobId, array $params ): void {}
		public function supportsUndo(): bool { return true; }
		protected function undoEffect( array $effect ): array {
			self::$reverted[] = $effect['target']['post_id'];
			return array( 'status' => 'reverted', 'type' => $effect['type'] );
		}
	}

	function check_undo( bool $condition, string $label ): void {
		echo ( $condition ? 'PASS: ' : 'FAIL: ' ) . $label . PHP_EOL;
		if ( ! $condition ) {
			exit( 1 );
		}
	}

	Jobs::$jobs[64] = array( 'job_id' => 64, 'engine_data' => array( 'task_type' => 'fixture' ) );
	foreach ( array( 100, 101 ) as $post_id ) {
		Jobs::$children[64][] = array(
			'engine_data' => array( 'effects' => array( array( 'type' => 'post_meta_set', 'target' => array( 'post_id' => $post_id ) ) ) ),
		);
	}
	$ability = new UndoJobsAbility();
	$result  = $ability->execute( array( 'job_id' => 64, 'dry_run' => true ) );
	check_undo( 'preview' === $result['jobs'][0]['status'] && 2 === count( $result['jobs'][0]['effects'] ), 'dry run previews effects from both children' );
	check_undo( array() === UndoFixtureTask::$reverted && ! isset( Jobs::$jobs[64]['engine_data']['undo'] ), 'dry run makes no changes' );

	$result = $ability->execute( array( 'job_id' => 64 ) );
	check_undo( array( 101, 100 ) === UndoFixtureTask::$reverted && 2 === $result['summary']['reverted'], 'apply reverts child effects in reverse order' );
	check_undo( 2 === Jobs::$jobs[64]['engine_data']['undo']['effects_reverted'], 'apply persists undo metadata on the parent' );

	$result = $ability->execute( array( 'job_id' => 64 ) );
	check_undo( 'already_undone' === $result['jobs'][0]['status'] && 2 === count( UndoFixtureTask::$reverted ), 'undo marker prevents repeat apply' );
	$result = $ability->execute( array( 'job_id' => 64, 'force' => true ) );
	check_undo( 'applied' === $result['jobs'][0]['status'] && 4 === count( UndoFixtureTask::$reverted ), 'force reapplies undo' );

	Jobs::$jobs[70] = array( 'job_id' => 70, 'engine_data' => array( 'task_type' => 'fixture' ) );
	$result = $ability->execute( array( 'job_id' => 70 ) );
	check_undo( 'no_effects' === $result['jobs'][0]['status'] && ! isset( Jobs::$jobs[70]['engine_data']['undo'] ), 'no effects leaves the job unstamped' );
}
