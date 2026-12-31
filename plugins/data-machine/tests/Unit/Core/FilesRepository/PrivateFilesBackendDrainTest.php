<?php
/**
 * files.private-backend-drain: database rows move to a configured directory (#4304).
 *
 * Rows that reached the private files table while the database backend was
 * active must move to disk once a directory backend is in force: bounded,
 * leased batches; every file lands exactly once; identical content already
 * on disk deletes the row; redundant conflict copies are deduped before the
 * drain; and the table holds no rows for the site afterwards.
 *
 * @package DataMachine\Tests\Unit\Core\FilesRepository
 */

namespace DataMachine\Tests\Unit\Core\FilesRepository;

use DataMachine\Core\Database\Migrations\MigrationRunner;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\PrivateFilesBackend;
use DataMachine\Core\FilesRepository\PrivateFilesBackendDrainMigration;
use DataMachine\Core\FilesRepository\PrivateFilesConflictDedupeMigration;
use DataMachine\Core\FilesRepository\PrivateFilesHealth;
use DataMachine\Core\FilesRepository\PrivateFilesMigration;
use DataMachine\Core\FilesRepository\PrivateFilesTable;
use WP_UnitTestCase;

class PrivateFilesBackendDrainTest extends WP_UnitTestCase {

	/** @var callable|null */
	private $backend_filter = null;

	private string $directory_root = '';

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_uploads();
		PrivateFilesTable::create_table();

		delete_option( MigrationRunner::LEASE_OPTION );
		delete_option( MigrationRunner::COMPLETED_OPTION );
		delete_option( PrivateFilesMigration::STATE_OPTION );
		delete_option( PrivateFilesMigration::SIZING_OPTION );
		delete_option( PrivateFilesConflictDedupeMigration::STATE_OPTION );
		delete_option( PrivateFilesBackendDrainMigration::STATE_OPTION );

		$this->directory_root = trailingslashit( get_temp_dir() ) . 'datamachine-drain-test-' . strtolower( wp_generate_password( 8, false, false ) );
		$this->use_backend( PrivateFilesBackend::TYPE_DATABASE );
	}

	public function tear_down(): void {
		if ( null !== $this->backend_filter ) {
			remove_filter( 'datamachine_private_files_backend', $this->backend_filter );
		}
		DirectoryManager::reset_private_base_cache();
		$this->remove_tree( $this->directory_root );
		delete_option( MigrationRunner::LEASE_OPTION );
		parent::tear_down();
	}

	public function test_database_rows_drain_into_the_directory_backend_through_run_next(): void {
		$blog_id = (int) get_current_blog_id();
		$prefix  = 'data-packets/drain-' . strtolower( wp_generate_password( 8, false, false ) );

		$files = array();
		for ( $shard = 0; $shard < 4; $shard++ ) {
			for ( $i = 0; $i < 20; $i++ ) {
				$files[ sprintf( '%s/s%02d/f%03d.json', $prefix, $shard, $i ) ] = (string) wp_json_encode(
					array(
						'shard' => $shard,
						'i'     => $i,
						'pad'   => str_repeat( 'y', $i ),
					)
				);
			}
		}
		$files['agents/drain-agent/MEMORY.md'] = "# Memory\nkept on disk\n";
		$files['email-attachments/raw.bin']    = "\0\x01binary\xff";
		foreach ( $files as $relative => $content ) {
			$this->assertTrue( PrivateFilesTable::put_file( $blog_id, $relative, $content ) );
		}

		// A redundant copy left by 0.229.2: dedupe must delete it, not the drain copy it out.
		$redundant = $prefix . '/s00/f000.json' . PrivateFilesMigration::CONFLICT_SUFFIX;
		$this->assertTrue( PrivateFilesTable::put_file( $blog_id, $redundant, $files[ $prefix . '/s00/f000.json' ] ) );

		// The database backend owns these rows: nothing to drain yet.
		$drain = new PrivateFilesBackendDrainMigration();
		$this->assertTrue( $drain->isComplete() );

		$root = $this->use_backend( PrivateFilesBackend::TYPE_CONFIGURED );
		$this->assertSame( rtrim( $this->directory_root, '/' ), $root );

		// One file already landed on disk with identical content: no copy.
		$landed = $prefix . '/s01/f005.json';
		wp_mkdir_p( dirname( $root . '/' . $landed ) );
		file_put_contents( $root . '/' . $landed, $files[ $landed ] );

		$this->assertFalse( $drain->isComplete() );
		$inspect = $drain->inspect();
		$this->assertGreaterThanOrEqual( count( $files ) + 1, $inspect['remaining'] );
		$this->assertGreaterThan( 0, $inspect['remaining_bytes'] );

		$order   = array();
		$batches = 0;
		$locked  = 0;
		for ( $call = 0; $call < 200; $call++ ) {
			if ( 2 === $call ) {
				// An overlapping invocation while a batch holds the lease does nothing.
				$rows_before = PrivateFilesTable::count_files( $blog_id );
				update_option(
					MigrationRunner::LEASE_OPTION,
					array(
						'token'      => 'other-worker',
						'owner'      => PrivateFilesBackendDrainMigration::ID,
						'started_at' => time(),
						'expires_at' => time() + 120,
						'ttl'        => 120,
					),
					false
				);
				$overlap = MigrationRunner::runNext( 15, true );
				$this->assertSame( 'locked', $overlap['code'] );
				$this->assertSame( $rows_before, PrivateFilesTable::count_files( $blog_id ), 'the locked invocation moved nothing' );
				delete_option( MigrationRunner::LEASE_OPTION );
				++$locked;
				continue;
			}

			$result = MigrationRunner::runNext( 15, true );
			if ( 'all_complete' === $result['code'] ) {
				break;
			}
			$this->assertTrue( $result['success'], (string) wp_json_encode( $result ) );
			$order[] = (string) ( $result['id'] ?? '' );
			if ( PrivateFilesBackendDrainMigration::ID === ( $result['id'] ?? '' ) ) {
				++$batches;
				$this->assertLessThanOrEqual( 15, $result['moved'] + $result['deduped'] + $result['conflicts'] + $result['failed'], 'one batch touches at most its limit of rows' );
				$this->assertSame( 0, $result['failed'] );
				$this->assertSame( 0, $result['conflicts'], 'no conflict copies for identical content' );
			}
		}

		$this->assertSame( 1, $locked );
		$dedupe_position = array_search( PrivateFilesConflictDedupeMigration::ID, $order, true );
		$drain_position  = array_search( PrivateFilesBackendDrainMigration::ID, $order, true );
		$this->assertNotFalse( $dedupe_position, 'dedupe ran' );
		$this->assertNotFalse( $drain_position, 'the drain ran' );
		$this->assertLessThan( $drain_position, $dedupe_position, 'dedupe runs before the drain' );
		$this->assertGreaterThanOrEqual( 6, $batches, 'the rows drained across many bounded batches' );
		$this->assertSame( 'all_complete', MigrationRunner::runNext( 15, true )['code'] );
		$this->assertTrue( MigrationRunner::isRecordedComplete( $drain ) );

		foreach ( $files as $relative => $content ) {
			$this->assertFileExists( $root . '/' . $relative );
			$this->assertSame( $content, file_get_contents( $root . '/' . $relative ), $relative );
		}
		$this->assertFileDoesNotExist( $root . '/' . $redundant, 'the redundant copy was deduped, not drained' );
		$this->assertSame( array(), $this->conflict_and_temp_files( $root ), 'no conflict or temporary copies on disk' );
		$this->assertSame( 0, $this->count_site_rows(), 'every row for the site is gone, directories included' );
		$this->assertFalse( get_option( PrivateFilesBackendDrainMigration::STATE_OPTION ), 'the cursor is cleared on completion' );
	}

	public function test_different_content_on_disk_is_preserved_once(): void {
		$blog_id  = (int) get_current_blog_id();
		$relative = 'agents/drain-conflict/MEMORY.md';
		PrivateFilesTable::put_file( $blog_id, $relative, "from-database\n" );

		$root = $this->use_backend( PrivateFilesBackend::TYPE_CONFIGURED );
		wp_mkdir_p( dirname( $root . '/' . $relative ) );
		file_put_contents( $root . '/' . $relative, "on-disk\n" );

		$result = MigrationRunner::run( PrivateFilesBackendDrainMigration::ID, 50, true );

		$this->assertSame( 'complete', $result['code'], (string) wp_json_encode( $result ) );
		$this->assertSame( 1, $result['conflicts'] );
		$this->assertSame( "on-disk\n", file_get_contents( $root . '/' . $relative ) );
		$this->assertSame( "from-database\n", file_get_contents( $root . '/' . $relative . PrivateFilesMigration::CONFLICT_SUFFIX ) );
		$this->assertNull( PrivateFilesTable::get( $blog_id, $relative ) );
	}

	public function test_web_context_is_refused(): void {
		PrivateFilesTable::put_file( (int) get_current_blog_id(), 'shared/SITE.md', 'site' );
		$this->use_backend( PrivateFilesBackend::TYPE_CONFIGURED );

		$refused = MigrationRunner::run( PrivateFilesBackendDrainMigration::ID, 50, false );

		$this->assertSame( 'web_context', $refused['code'] );
		$this->assertNotNull( PrivateFilesTable::get( (int) get_current_blog_id(), 'shared/SITE.md' ) );
	}

	public function test_health_warns_when_the_database_holds_many_packet_and_artifact_bytes(): void {
		$blog_id = (int) get_current_blog_id();
		PrivateFilesTable::put_file( $blog_id, 'data-packets/v1/aa/volume.json', str_repeat( 'p', 2048 ) );
		PrivateFilesTable::put_file( $blog_id, DirectoryManager::JOB_ARTIFACTS_DIR . '/jobs/1/trace.json', str_repeat( 'a', 2048 ) );
		PrivateFilesTable::put_file( $blog_id, 'agents/volume/MEMORY.md', str_repeat( 'm', 8192 ) );

		$threshold = static fn() => 3000;
		add_filter( 'datamachine_private_files_database_volume_threshold', $threshold );
		try {
			$warning = PrivateFilesHealth::database_volume_warning();
			$this->assertStringContainsString( 'DATAMACHINE_PRIVATE_FILES_DIR', (string) $warning );

			$result = PrivateFilesHealth::check( false );
			$this->assertNotEmpty( $result['database_warning'] ?? '' );
			$this->assertNotNull( PrivateFilesHealth::attention_needed() );

			// Memory bytes alone don't count toward the threshold.
			remove_filter( 'datamachine_private_files_database_volume_threshold', $threshold );
			$high = static fn() => 1000000;
			add_filter( 'datamachine_private_files_database_volume_threshold', $high );
			$this->assertNull( PrivateFilesHealth::database_volume_warning() );
			remove_filter( 'datamachine_private_files_database_volume_threshold', $high );

			// A directory backend never warns about database volume.
			add_filter( 'datamachine_private_files_database_volume_threshold', $threshold );
			$this->use_backend( PrivateFilesBackend::TYPE_CONFIGURED );
			$this->assertNull( PrivateFilesHealth::database_volume_warning() );
		} finally {
			remove_filter( 'datamachine_private_files_database_volume_threshold', $threshold );
		}
	}

	/**
	 * Switch the active backend and return the site's private root.
	 *
	 * @param string $type Backend type.
	 */
	private function use_backend( string $type ): string {
		if ( null !== $this->backend_filter ) {
			remove_filter( 'datamachine_private_files_backend', $this->backend_filter );
		}

		$path                 = PrivateFilesBackend::TYPE_DATABASE === $type ? '' : $this->directory_root;
		$this->backend_filter = static fn() => array(
			'type' => $type,
			'path' => $path,
		);
		add_filter( 'datamachine_private_files_backend', $this->backend_filter );
		DirectoryManager::reset_private_base_cache();

		return ( new DirectoryManager() )->get_private_base_directory();
	}

	/** Rows of any type for the current site. */
	private function count_site_rows(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE blog_id = %d', PrivateFilesTable::table_name(), (int) get_current_blog_id() ) );
	}

	/**
	 * Conflict copies and temporary files under a directory.
	 *
	 * @param string $root Directory.
	 * @return string[]
	 */
	private function conflict_and_temp_files( string $root ): array {
		$found = array();
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $items as $item ) {
			$name = $item->getFilename();
			if ( str_contains( $name, PrivateFilesMigration::CONFLICT_SUFFIX ) || str_ends_with( $name, '.dm-migrating' ) ) {
				$found[] = $item->getPathname();
			}
		}

		return $found;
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
