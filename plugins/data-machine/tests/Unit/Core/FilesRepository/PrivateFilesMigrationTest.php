<?php
/**
 * files.private-root and files.private-conflict-dedupe on the migrations API (#4304).
 *
 * The private files migration must never run in a web request, must converge
 * through bounded, leased batches, must land every file exactly once (no
 * conflict copies for content that already arrived), and the dedupe
 * migration must repair the copies the unlocked 0.229.2 migration wrote.
 *
 * @package DataMachine\Tests\Unit\Core\FilesRepository
 */

namespace DataMachine\Tests\Unit\Core\FilesRepository;

use DataMachine\Core\Database\Migrations\MigrationRunner;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\PrivateFilesBackend;
use DataMachine\Core\FilesRepository\PrivateFilesConflictDedupeMigration;
use DataMachine\Core\FilesRepository\PrivateFilesMigration;
use DataMachine\Core\FilesRepository\PrivateFilesStreamWrapper;
use DataMachine\Core\FilesRepository\PrivateFilesTable;
use WP_UnitTestCase;

class PrivateFilesMigrationTest extends WP_UnitTestCase {

	/** @var callable|null */
	private $backend_filter = null;

	private string $legacy = '';

	private bool $was_installing = false;

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_uploads();
		PrivateFilesTable::create_table();

		// Earlier suites can leave the global installing flag set; request-time scheduling skips while installing.
		$this->was_installing = wp_installing( false );

		delete_option( MigrationRunner::LEASE_OPTION );
		delete_option( MigrationRunner::COMPLETED_OPTION );
		delete_option( PrivateFilesMigration::STATE_OPTION );
		delete_option( PrivateFilesMigration::SIZING_OPTION );
		delete_option( PrivateFilesConflictDedupeMigration::STATE_OPTION );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( MigrationRunner::ACTION_HOOK );
		}

		$this->backend_filter = static fn() => array(
			'type' => PrivateFilesBackend::TYPE_DATABASE,
			'path' => '',
		);
		add_filter( 'datamachine_private_files_backend', $this->backend_filter );
		DirectoryManager::reset_private_base_cache();

		$key = str_repeat( 'b', 40 );
		update_site_option( DirectoryManager::PRIVATE_KEY_OPTION, $key );
		$this->legacy = ( new DirectoryManager() )->get_public_base_directory() . '/private-' . $key;
	}

	public function tear_down(): void {
		wp_installing( $this->was_installing );
		remove_filter( 'datamachine_private_files_backend', $this->backend_filter );
		DirectoryManager::reset_private_base_cache();
		$this->remove_tree( $this->legacy );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( MigrationRunner::ACTION_HOOK );
		}
		delete_option( MigrationRunner::LEASE_OPTION );
		parent::tear_down();
	}

	public function test_large_legacy_root_converges_into_the_database_through_run_next(): void {
		$root   = ( new DirectoryManager() )->get_private_base_directory();
		$prefix = 'data-packets/e2e-' . strtolower( wp_generate_password( 8, false, false ) );
		$this->assertTrue( PrivateFilesStreamWrapper::owns( $root ) );

		$files = array();
		for ( $shard = 0; $shard < 6; $shard++ ) {
			for ( $i = 0; $i < 25; $i++ ) {
				$files[ sprintf( '%s/s%02d/f%03d.json', $prefix, $shard, $i ) ] = wp_json_encode(
					array(
						'shard' => $shard,
						'i'     => $i,
						'pad'   => str_repeat( 'x', $i ),
					)
				);
			}
		}
		foreach ( $files as $relative => $content ) {
			wp_mkdir_p( dirname( $this->legacy . '/' . $relative ) );
			file_put_contents( $this->legacy . '/' . $relative, $content );
		}
		file_put_contents( $this->legacy . '/.htaccess', "Require all denied\n" );
		file_put_contents( $this->legacy . '/index.php', "<?php\n" );

		// 0.229.2 already copied some files before its racing runners could
		// delete the sources: identical content must not produce a copy.
		$blog_id = (int) get_current_blog_id();
		foreach ( array_slice( $files, 0, 20, true ) as $relative => $content ) {
			$this->assertTrue( PrivateFilesTable::put_file( $blog_id, $relative, $content ) );
		}

		$migration = new PrivateFilesMigration();
		$this->assertFalse( $migration->isComplete() );
		$inspect = $migration->inspect();
		$this->assertGreaterThanOrEqual( count( $files ), $inspect['remaining'] );
		$this->assertGreaterThan( 0, $inspect['remaining_bytes'] );

		$batches = 0;
		$locked  = 0;
		for ( $call = 0; $call < 200; $call++ ) {
			if ( 3 === $call ) {
				// An overlapping invocation (a second worker, cron, or WP-CLI)
				// while a batch holds the lease does nothing.
				$rows_before = $this->count_rows( $prefix );
				update_option(
					MigrationRunner::LEASE_OPTION,
					array(
						'token'      => 'other-worker',
						'owner'      => PrivateFilesMigration::ID,
						'started_at' => time(),
						'expires_at' => time() + 120,
						'ttl'        => 120,
					),
					false
				);
				$overlap = MigrationRunner::runNext( 25, true );
				$this->assertSame( 'locked', $overlap['code'] );
				$this->assertSame( $rows_before, $this->count_rows( $prefix ), 'the locked invocation moved nothing' );
				delete_option( MigrationRunner::LEASE_OPTION );
				++$locked;
				continue;
			}

			$result = MigrationRunner::runNext( 25, true );
			if ( 'all_complete' === $result['code'] ) {
				break;
			}
			$this->assertTrue( $result['success'], (string) wp_json_encode( $result ) );
			if ( PrivateFilesMigration::ID === ( $result['id'] ?? '' ) ) {
				++$batches;
				$this->assertLessThanOrEqual( 25, $result['moved'] + $result['deduped'] + $result['conflicts'] + $result['failed'], 'one batch touches at most its limit of files' );
				$this->assertSame( 0, $result['failed'] );
			}
		}

		$this->assertSame( 1, $locked );
		$this->assertGreaterThanOrEqual( 6, $batches, 'the tree drained across many bounded batches' );
		$this->assertSame( 'all_complete', MigrationRunner::runNext( 25, true )['code'] );
		$this->assertTrue( MigrationRunner::isRecordedComplete( $migration ) );
		$this->assertFileDoesNotExist( $this->legacy, 'the legacy root is gone, protection files included' );

		foreach ( $files as $relative => $content ) {
			$row = PrivateFilesTable::get( $blog_id, $relative, true );
			$this->assertNotNull( $row, $relative );
			$this->assertSame( $content, $row['content'], $relative );
		}
		$this->assertSame( count( $files ), $this->count_rows( $prefix ), 'every file landed exactly once' );
		$this->assertSame( 0, $this->count_rows( $prefix, '%' . PrivateFilesMigration::CONFLICT_SUFFIX . '%' ), 'no conflict copies' );
		$this->assertSame( 0, $this->count_rows( $prefix, '%.dm-migrating' ), 'no temporary copies remain' );
		$this->assertFalse( get_option( PrivateFilesMigration::STATE_OPTION ), 'the cursor is cleared on completion' );
	}

	public function test_different_content_is_preserved_once_beside_the_destination(): void {
		$blog_id  = (int) get_current_blog_id();
		$relative = 'agents/conflict-' . strtolower( wp_generate_password( 6, false, false ) ) . '/MEMORY.md';
		wp_mkdir_p( dirname( $this->legacy . '/' . $relative ) );
		file_put_contents( $this->legacy . '/' . $relative, "old\n" );
		PrivateFilesTable::put_file( $blog_id, $relative, "new\n" );

		$result = MigrationRunner::run( PrivateFilesMigration::ID, 100, true );

		$this->assertSame( 'complete', $result['code'] );
		$this->assertSame( 1, $result['conflicts'] );
		$this->assertSame( "new\n", PrivateFilesTable::get( $blog_id, $relative, true )['content'] );
		$this->assertSame( "old\n", PrivateFilesTable::get( $blog_id, $relative . PrivateFilesMigration::CONFLICT_SUFFIX, true )['content'] );
	}

	public function test_bookkeeping_only_batch_is_rescheduled_immediately(): void {
		$relative = 'agents/bookkeeping-' . strtolower( wp_generate_password( 6, false, false ) ) . '/MEMORY.md';
		wp_mkdir_p( dirname( $this->legacy . '/' . $relative ) );
		file_put_contents( $this->legacy . '/' . $relative, 'still-here' );

		// The time budget runs out at once: the batch only marks the missing
		// source done and stops at the legacy root without moving files.
		$migration = new class( $this->legacy ) extends PrivateFilesMigration {
			public function __construct( private string $legacy ) {}

			public function sources(): array {
				$private = ( new DirectoryManager() )->get_private_base_directory();

				return array(
					array(
						'from'  => $this->legacy . '-missing',
						'to'    => $private . '/missing',
						'skip'  => array(),
						'drain' => false,
					),
					array(
						'from'  => $this->legacy,
						'to'    => $private,
						'skip'  => array(),
						'drain' => true,
					),
				);
			}

			protected function time_budget(): float {
				return 0.0;
			}
		};
		$filter    = static fn() => array( $migration );
		add_filter( 'datamachine_migrations', $filter );
		try {
			$result = MigrationRunner::runScheduled();
		} finally {
			remove_filter( 'datamachine_migrations', $filter );
		}

		$this->assertSame( 'in_progress', $result['code'] ?? null );
		$this->assertSame( 0, $result['moved'] + $result['deduped'] + $result['conflicts'] + $result['removed'], 'no file changed' );
		$this->assertGreaterThan( 0, $result['progress'], 'finishing sources counts as progress' );
		$this->assertFileExists( $this->legacy . '/' . $relative );

		$next = as_next_scheduled_action( MigrationRunner::ACTION_HOOK, null, MigrationRunner::ACTION_GROUP );
		$this->assertIsInt( $next );
		$this->assertLessThanOrEqual( time() + 5, $next, 'rescheduled immediately, not after the stalled backoff' );
	}

	public function test_web_request_with_stale_record_only_schedules_the_action(): void {
		$relative = 'agents/web-' . strtolower( wp_generate_password( 6, false, false ) ) . '/MEMORY.md';
		wp_mkdir_p( dirname( $this->legacy . '/' . $relative ) );
		file_put_contents( $this->legacy . '/' . $relative, 'still-here' );

		datamachine_maybe_schedule_private_files_self_check();
		$this->assertTrue( MigrationRunner::maybeSchedule() );

		$this->assertFileExists( $this->legacy . '/' . $relative, 'no request-time file I/O moved the file' );
		$this->assertNull( PrivateFilesTable::get( (int) get_current_blog_id(), $relative ) );
		$this->assertTrue( as_has_scheduled_action( MigrationRunner::ACTION_HOOK, null, MigrationRunner::ACTION_GROUP ) );

		$refused = MigrationRunner::run( PrivateFilesMigration::ID, 100, false );
		$this->assertSame( 'web_context', $refused['code'] );
		$this->assertFileExists( $this->legacy . '/' . $relative );
	}

	public function test_schema_and_bootstrap_never_call_a_migration(): void {
		$plugin = dirname( __DIR__, 4 );
		foreach ( array( 'data-machine.php', 'inc/bootstrap.php', 'inc/setup/schema.php', 'inc/Core/Bootstrap/ActivationServiceProvider.php' ) as $file ) {
			$source = (string) file_get_contents( $plugin . '/' . $file );
			$this->assertDoesNotMatchRegularExpression( '/PrivateFilesMigration|MigrationRunner::run|->apply\(|maybe_run\(/', $source, $file );
		}
	}

	public function test_large_tree_bound_for_the_database_raises_a_health_warning(): void {
		update_option(
			PrivateFilesMigration::SIZING_OPTION,
			array(
				'files'       => PrivateFilesMigration::LARGE_TREE_FILES + 1,
				'bytes'       => 2048,
				'measured_at' => time(),
			),
			false
		);

		$result = \DataMachine\Core\FilesRepository\PrivateFilesHealth::check( false );

		$this->assertStringContainsString( 'DATAMACHINE_PRIVATE_FILES_DIR', (string) ( $result['migration_warning'] ?? '' ) );
		$this->assertNotNull( \DataMachine\Core\FilesRepository\PrivateFilesHealth::attention_needed() );
	}

	public function test_dedupe_removes_identical_and_partial_copies_and_keeps_different_content(): void {
		$blog_id   = (int) get_current_blog_id();
		$base      = 'data-packets/dedupe-' . strtolower( wp_generate_password( 8, false, false ) );
		$canonical = $base . '/packet.json';
		$suffix    = PrivateFilesMigration::CONFLICT_SUFFIX;
		$content   = '{"packet":"complete-content"}';

		PrivateFilesTable::put_file( $blog_id, $canonical, $content );
		$copies = array(
			$canonical . $suffix          => $content,
			$canonical . $suffix . '-2'   => '',
			$canonical . $suffix . '-3'   => substr( $content, 0, 9 ),
			$canonical . $suffix . '-4'   => '{"packet":"edited-by-hand"}',
			$base . '/orphan.json' . $suffix => 'no canonical row',
		);
		foreach ( $copies as $path => $bytes ) {
			$this->assertTrue( PrivateFilesTable::put_file( $blog_id, $path, $bytes ) );
		}

		$dedupe = new PrivateFilesConflictDedupeMigration();
		$this->assertFalse( $dedupe->isComplete() );
		for ( $i = 0; $i < 50 && ! $dedupe->isComplete(); $i++ ) {
			$result = MigrationRunner::run( PrivateFilesConflictDedupeMigration::ID, 2, true );
			$this->assertTrue( $result['success'] );
		}
		$this->assertTrue( $dedupe->isComplete() );
		$this->assertTrue( MigrationRunner::isRecordedComplete( $dedupe ) );

		$this->assertSame( $content, PrivateFilesTable::get( $blog_id, $canonical, true )['content'], 'canonical row is untouched' );
		$this->assertNull( PrivateFilesTable::get( $blog_id, $canonical . $suffix ), 'identical copy deleted' );
		$this->assertNull( PrivateFilesTable::get( $blog_id, $canonical . $suffix . '-2' ), 'zero-byte copy deleted' );
		$this->assertNull( PrivateFilesTable::get( $blog_id, $canonical . $suffix . '-3' ), 'truncated copy deleted' );
		$this->assertSame( '{"packet":"edited-by-hand"}', PrivateFilesTable::get( $blog_id, $canonical . $suffix . '-4', true )['content'], 'different content kept' );
		$this->assertNotNull( PrivateFilesTable::get( $blog_id, $base . '/orphan.json' . $suffix ), 'copy without a canonical row kept' );
	}

	public function test_redundancy_rules(): void {
		$this->assertTrue( PrivateFilesConflictDedupeMigration::is_redundant( 'abc', 'abc' ) );
		$this->assertTrue( PrivateFilesConflictDedupeMigration::is_redundant( '', 'abc' ) );
		$this->assertTrue( PrivateFilesConflictDedupeMigration::is_redundant( 'ab', 'abc' ) );
		$this->assertFalse( PrivateFilesConflictDedupeMigration::is_redundant( 'abd', 'abc' ) );
		$this->assertFalse( PrivateFilesConflictDedupeMigration::is_redundant( 'abcd', 'abc' ) );
	}

	/**
	 * File rows for the current site under a path prefix.
	 *
	 * @param string      $prefix Relative path prefix.
	 * @param string|null $like   Optional extra LIKE pattern on the path.
	 */
	private function count_rows( string $prefix, ?string $like = null ): int {
		global $wpdb;

		$sql  = 'SELECT COUNT(*) FROM %i WHERE blog_id = %d AND type = %s AND path LIKE %s';
		$args = array( PrivateFilesTable::table_name(), (int) get_current_blog_id(), PrivateFilesTable::TYPE_FILE, $wpdb->esc_like( $prefix . '/' ) . '%' );
		if ( null !== $like ) {
			$sql   .= ' AND path LIKE %s';
			$args[] = $like;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
	}

	private function remove_tree( string $dir ): void {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $dir );
	}
}
