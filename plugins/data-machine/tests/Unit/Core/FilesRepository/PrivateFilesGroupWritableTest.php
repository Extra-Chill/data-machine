<?php
/**
 * Private files stay writable by the CLI agent user (#4319).
 *
 * The private-files migrations used to leave moved files 0644, so the CLI
 * agent user (a member of the web user's group) could not overwrite them and
 * agent memory writes failed with `io`. Moves now leave files group-writable,
 * files.private-group-writable repairs existing ones, and the memory store
 * replaces a file it cannot write in place when its directory is writable.
 *
 * @package DataMachine\Tests\Unit\Core\FilesRepository
 */

namespace DataMachine\Tests\Unit\Core\FilesRepository;

use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Migrations\MigrationRunner;
use DataMachine\Core\FilesRepository\AgentMemory;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\PrivateFilesBackend;
use DataMachine\Core\FilesRepository\PrivateFilesBackendDrainMigration;
use DataMachine\Core\FilesRepository\PrivateFilesGroupWritableMigration;
use DataMachine\Core\FilesRepository\PrivateFilesTable;
use WP_UnitTestCase;

class PrivateFilesGroupWritableTest extends WP_UnitTestCase {

	/** @var callable|null */
	private $backend_filter = null;

	private string $directory_root = '';

	private int $user_id = 0;

	private int $umask = 0;

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_uploads();
		PrivateFilesTable::create_table();

		delete_option( MigrationRunner::LEASE_OPTION );
		delete_option( MigrationRunner::COMPLETED_OPTION );
		delete_option( PrivateFilesBackendDrainMigration::STATE_OPTION );
		delete_option( PrivateFilesGroupWritableMigration::STATE_OPTION );

		$this->user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->user_id );

		// The web user's usual umask: new files land 0644 unless chmod'd.
		$this->umask          = umask( 0022 );
		$this->directory_root = trailingslashit( get_temp_dir() ) . 'datamachine-group-writable-test-' . strtolower( wp_generate_password( 8, false, false ) );
	}

	public function tear_down(): void {
		umask( $this->umask );
		if ( null !== $this->backend_filter ) {
			remove_filter( 'datamachine_private_files_backend', $this->backend_filter );
		}
		DirectoryManager::reset_private_base_cache();
		$this->remove_tree( $this->directory_root );
		delete_option( MigrationRunner::LEASE_OPTION );
		delete_option( PrivateFilesGroupWritableMigration::STATE_OPTION );
		parent::tear_down();
	}

	public function test_memory_file_not_writable_in_place_is_still_appended_and_replaced(): void {
		$root     = $this->use_backend( PrivateFilesBackend::TYPE_DIRECTORY );
		$agent_id = ( new Agents() )->create_if_missing( 'gw-agent-' . strtolower( wp_generate_password( 6, false, false ) ), 'Group writable', $this->user_id );
		$memory   = new AgentMemory( $this->user_id, $agent_id, 'NOTES.md' );
		$path     = $memory->get_file_path();
		$this->assertStringStartsWith( $root . '/', $path );

		$this->assertTrue( $memory->set_section( 'Facts', 'first fact' )['success'] );
		$this->assertFileExists( $path );

		// Simulate a file this process cannot overwrite in place (the CLI user
		// facing a 0644 www-data file); its directory stays writable.
		chmod( $path, 0444 );
		clearstatcache();
		$this->assertTrue( is_writable( dirname( $path ) ) );

		$append = $memory->append_to_section( 'Facts', 'second fact' );
		$this->assertTrue( $append['success'], (string) wp_json_encode( $append ) );
		$section = $memory->get_section( 'Facts' );
		$this->assertStringContainsString( 'first fact', (string) ( $section['content'] ?? '' ) );
		$this->assertStringContainsString( 'second fact', (string) ( $section['content'] ?? '' ) );

		chmod( $path, 0444 );
		clearstatcache();

		$replace = $memory->set_section( 'Facts', 'replaced fact' );
		$this->assertTrue( $replace['success'], (string) wp_json_encode( $replace ) );
		$this->assertStringContainsString( 'replaced fact', (string) file_get_contents( $path ) );
		$this->assertStringNotContainsString( 'second fact', (string) file_get_contents( $path ) );

		clearstatcache();
		$this->assertSame( 0060, fileperms( $path ) & 0060, 'the replaced file is group-writable' );
		$this->assertSame( array(), glob( dirname( $path ) . '/.NOTES.md.*.tmp' ), 'no temporary files remain' );
	}

	public function test_drain_migration_leaves_moved_files_group_writable(): void {
		$blog_id  = (int) get_current_blog_id();
		$relative = 'agents/gw-drain/MEMORY.md';
		$this->assertTrue( PrivateFilesTable::put_file( $blog_id, $relative, "# Memory\ndrained\n" ) );

		$root   = $this->use_backend( PrivateFilesBackend::TYPE_DIRECTORY );
		$result = MigrationRunner::run( PrivateFilesBackendDrainMigration::ID, 50, true );

		$this->assertSame( 'complete', $result['code'], (string) wp_json_encode( $result ) );
		$this->assertSame( 1, $result['moved'] );
		$this->assertSame( "# Memory\ndrained\n", file_get_contents( $root . '/' . $relative ) );

		clearstatcache();
		$this->assertSame( 0060, fileperms( $root . '/' . $relative ) & 0060, 'the drained file is group-writable' );
	}

	public function test_repair_migration_adds_group_write_in_bounded_batches(): void {
		$root  = $this->use_backend( PrivateFilesBackend::TYPE_DIRECTORY );
		$files = array(
			'agents/gw-repair/MEMORY.md'  => 0644,
			'agents/gw-repair/SOUL.md'    => 0644,
			'shared/SITE.md'              => 0600,
			'users/7/USER.md'             => 0644,
			'data-packets/v1/aa/one.json' => 0664,
		);
		foreach ( $files as $relative => $mode ) {
			wp_mkdir_p( dirname( $root . '/' . $relative ) );
			file_put_contents( $root . '/' . $relative, $relative );
			chmod( $root . '/' . $relative, $mode );
		}

		$migration = new PrivateFilesGroupWritableMigration();
		$this->assertFalse( $migration->isComplete() );

		$batches = 0;
		$scanned = 0;
		for ( $call = 0; $call < 50; $call++ ) {
			$result = MigrationRunner::run( PrivateFilesGroupWritableMigration::ID, 2, true );
			$this->assertTrue( $result['success'], (string) wp_json_encode( $result ) );
			if ( 'already_complete' === $result['code'] ) {
				break;
			}
			++$batches;
			$this->assertLessThanOrEqual( 2, $result['scanned'], 'one batch visits at most its limit of files' );
			$scanned += $result['scanned'];
			if ( 'complete' === $result['code'] ) {
				break;
			}
		}

		$this->assertGreaterThanOrEqual( 2, $batches, 'the walk resumed across bounded batches' );
		$this->assertGreaterThanOrEqual( count( $files ), $scanned, 'every file was visited' );
		$this->assertTrue( MigrationRunner::isRecordedComplete( $migration ) );

		clearstatcache();
		foreach ( $files as $relative => $mode ) {
			$perms = fileperms( $root . '/' . $relative ) & 07777;
			$this->assertSame( 0060, $perms & 0060, $relative . ' is group-writable' );
			$this->assertSame( $mode & 0707, $perms & 0707, $relative . ' keeps its owner and other bits' );
		}

		$this->assertSame( 'already_complete', MigrationRunner::run( PrivateFilesGroupWritableMigration::ID, 2, true )['code'] );
	}

	public function test_repair_migration_skips_the_database_backend(): void {
		$this->use_backend( PrivateFilesBackend::TYPE_DATABASE );

		$migration = new PrivateFilesGroupWritableMigration();
		$this->assertTrue( $migration->isComplete() );

		$result = $migration->apply( 10 );
		$this->assertTrue( $result['complete'] );
		$this->assertSame( 0, $result['scanned'] );
	}

	/**
	 * Force a backend and return the current site's private root.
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
		if ( '' !== $path ) {
			wp_mkdir_p( $path );
		}
		add_filter( 'datamachine_private_files_backend', $this->backend_filter );
		DirectoryManager::reset_private_base_cache();

		return rtrim( ( new DirectoryManager() )->get_private_base_directory(), '/' );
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
