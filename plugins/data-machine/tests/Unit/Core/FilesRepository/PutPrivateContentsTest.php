<?php
/**
 * Private-root writers leave files group-writable under umask 022 (#4333).
 *
 * WP_Filesystem_Direct::put_contents() chmods to FS_CHMOD_FILE, which
 * production defines as `0664 & ~umask()`. Under the web/cron umask 022 that
 * produced 0644 files the CLI agent user could not overwrite. Every writer
 * into the private root now goes through FilesystemHelper::put_private_contents(),
 * which applies an explicit group-writable mode.
 *
 * @package DataMachine\Tests\Unit\Core\FilesRepository
 */

namespace DataMachine\Tests\Unit\Core\FilesRepository;

use DataMachine\Core\DataPacketStore;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FileStorage;
use DataMachine\Core\FilesRepository\FilesystemHelper;
use DataMachine\Core\FilesRepository\PrivateFilesBackend;
use DataMachine\Core\FilesRepository\PrivateFilesGroupWritableMigration;
use WP_UnitTestCase;

class PutPrivateContentsTest extends WP_UnitTestCase {

	/** @var callable|null */
	private $backend_filter = null;

	private string $directory_root = '';

	private int $umask = 0;

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_uploads();

		// The web/cron umask: files land 0644 unless explicitly chmod'd.
		$this->umask          = umask( 0022 );
		$this->directory_root = trailingslashit( get_temp_dir() ) . 'datamachine-put-private-' . strtolower( wp_generate_password( 8, false, false ) );
		wp_mkdir_p( $this->directory_root );

		$path                 = $this->directory_root;
		$this->backend_filter = static fn() => array(
			'type' => PrivateFilesBackend::TYPE_DIRECTORY,
			'path' => $path,
		);
		add_filter( 'datamachine_private_files_backend', $this->backend_filter );
		DirectoryManager::reset_private_base_cache();
	}

	public function tear_down(): void {
		umask( $this->umask );
		remove_filter( 'datamachine_private_files_backend', $this->backend_filter );
		DirectoryManager::reset_private_base_cache();
		$this->remove_tree( $this->directory_root );
		parent::tear_down();
	}

	public function test_helper_writes_content_and_makes_file_group_writable(): void {
		$path = $this->directory_root . '/helper.txt';

		$this->assertTrue( FilesystemHelper::put_private_contents( $path, 'hello' ) );
		$this->assertSame( 'hello', file_get_contents( $path ) );

		clearstatcache();
		$this->assertSame( 0060, fileperms( $path ) & 0060, 'new file is group-writable under umask 022' );

		// Overwriting a 0644 file restores group write.
		chmod( $path, 0644 );
		$this->assertTrue( FilesystemHelper::put_private_contents( $path, 'again' ) );
		$this->assertSame( 'again', file_get_contents( $path ) );
		clearstatcache();
		$this->assertSame( 0060, fileperms( $path ) & 0060, 'rewritten file is group-writable' );
	}

	public function test_helper_writes_empty_content(): void {
		$path = $this->directory_root . '/empty.txt';

		$this->assertTrue( FilesystemHelper::put_private_contents( $path, '' ) );
		$this->assertSame( '', file_get_contents( $path ) );
	}

	public function test_helper_reports_failure_without_warning(): void {
		$path = $this->directory_root . '/missing-dir/file.txt';

		$this->assertFalse( FilesystemHelper::put_private_contents( $path, 'nope' ) );
		$this->assertFileDoesNotExist( $path );
	}

	public function test_data_packet_store_writes_group_writable_files(): void {
		$ref = DataPacketStore::store( $this->packet( 'store' ) );

		$this->assertIsArray( $ref );
		$this->assertFileExists( $ref['file_path'] );
		$this->assertStringStartsWith( $this->directory_root . '/', $ref['file_path'] );

		clearstatcache();
		$this->assertSame( 0060, fileperms( $ref['file_path'] ) & 0060, 'data packet file is group-writable' );
	}

	public function test_file_storage_writes_group_writable_job_data(): void {
		$stored = ( new FileStorage() )->store_data_packet(
			array( $this->packet( 'file-storage' ) ),
			424242,
			array(
				'pipeline_id' => 4242,
				'flow_id'     => 4243,
			)
		);

		$this->assertIsArray( $stored );
		$this->assertFileExists( $stored['file_path'] );

		clearstatcache();
		$this->assertSame( 0060, fileperms( $stored['file_path'] ) & 0060, 'job data file is group-writable' );

		foreach ( $stored['packet_refs'] ?? array() as $ref ) {
			$this->assertSame( 0060, fileperms( $ref['file_path'] ) & 0060, 'referenced packet file is group-writable' );
		}

		$this->remove_tree( dirname( $stored['file_path'] ) );
	}

	public function test_repair_migration_version_is_bumped(): void {
		$this->assertSame( 2, PrivateFilesGroupWritableMigration::VERSION );
	}

	private function packet( string $title ): array {
		return array(
			'type'     => 'fetch',
			'data'     => array(
				'title' => $title . '-' . wp_generate_password( 8, false, false ),
				'body'  => 'content',
			),
			'metadata' => array( 'source_type' => 'test' ),
		);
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
