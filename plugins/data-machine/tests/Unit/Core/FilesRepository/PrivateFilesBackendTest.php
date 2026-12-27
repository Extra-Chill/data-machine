<?php
/**
 * Private files backends: directory outside the web root and database (#4293).
 *
 * Memory read/write through the abilities (and the scoping the memory CLI
 * uses) must work on both backends; migration into either backend must be
 * idempotent; the canary self-check must report what it observes and fall
 * back when the root is served.
 *
 * @package DataMachine\Tests\Unit\Core\FilesRepository
 */

namespace DataMachine\Tests\Unit\Core\FilesRepository;

use DataMachine\Abilities\AgentAbilities;
use DataMachine\Abilities\AgentMemoryAbilities;
use DataMachine\Abilities\File\AgentFileAbilities;
use DataMachine\Cli\Commands\MemoryCommand;
use DataMachine\Core\DataPacketStore;
use DataMachine\Core\Database\Migrations\MigrationRunner;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\FilesRepository\AgentMemory;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FileStorage;
use DataMachine\Core\FilesRepository\PrivateFilesBackend;
use DataMachine\Core\FilesRepository\PrivateFilesHealth;
use DataMachine\Core\FilesRepository\PrivateFilesMigration;
use DataMachine\Core\FilesRepository\PrivateFilesStreamWrapper;
use DataMachine\Core\FilesRepository\PrivateFilesTable;
use ReflectionMethod;
use WP_UnitTestCase;

class PrivateFilesBackendTest extends WP_UnitTestCase {

	private string $directory_root = '';
	private int $user_id;

	/** @var callable|null */
	private $backend_filter = null;

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_uploads();
		PrivateFilesTable::create_table();

		$this->user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->user_id );

		$this->directory_root = trailingslashit( get_temp_dir() ) . 'datamachine-private-test-' . wp_generate_password( 8, false, false );
	}

	public function tear_down(): void {
		if ( null !== $this->backend_filter ) {
			remove_filter( 'datamachine_private_files_backend', $this->backend_filter );
		}
		DirectoryManager::reset_private_base_cache();
		$this->remove_tree( $this->directory_root );
		parent::tear_down();
	}

	/** @return array<string,array{0:string}> */
	public static function backend_provider(): array {
		return array(
			'directory' => array( PrivateFilesBackend::TYPE_DIRECTORY ),
			'database'  => array( PrivateFilesBackend::TYPE_DATABASE ),
		);
	}

	/**
	 * @dataProvider backend_provider
	 */
	public function test_memory_read_write_through_abilities_and_cli_scoping( string $type ): void {
		$root = $this->use_backend( $type );

		// Agent file abilities (REST/chat tools).
		$files  = new AgentFileAbilities();
		$marker = 'backend-' . $type . '-' . wp_generate_password( 8, false, false );
		$write  = $files->executeWriteAgentFile(
			array(
				'filename' => 'backend-check.md',
				'content'  => "# Check\n{$marker}\n",
				'user_id'  => $this->user_id,
			)
		);
		$this->assertIsArray( $write );
		$this->assertTrue( $write['success'] );

		$read = $files->executeGetAgentFile(
			array(
				'filename' => 'backend-check.md',
				'user_id'  => $this->user_id,
			)
		);
		$this->assertIsArray( $read );
		$this->assertStringContainsString( $marker, wp_json_encode( $read ) );

		$agent_dir = ( new DirectoryManager() )->get_agent_identity_directory_for_user( $this->user_id );
		$this->assertStringStartsWith( $root . '/', $agent_dir );
		$this->assertFileExists( $agent_dir . '/backend-check.md' );

		// Section memory abilities with the scoping `wp datamachine memory` resolves.
		$agent_slug = 'backend-' . $type . '-' . wp_generate_password( 6, false, false );
		$agent_id   = ( new Agents() )->create_if_missing( $agent_slug, 'Backend ' . $type, $this->user_id );
		$scoping    = $this->cli_scoping( array( 'agent' => $agent_slug ), $agent_id );
		$section    = 'section-' . wp_generate_password( 8, false, false );

		$update = AgentMemoryAbilities::updateMemory(
			array_merge(
				$scoping,
				array(
					'file'    => 'MEMORY.md',
					'section' => 'Backend',
					'content' => $section,
					'mode'    => 'set',
				)
			)
		);
		$this->assertIsArray( $update );
		$this->assertTrue( $update['success'] );

		$memory = AgentMemoryAbilities::getMemory(
			array_merge(
				$scoping,
				array(
					'file'    => 'MEMORY.md',
					'section' => 'Backend',
				)
			)
		);
		$this->assertIsArray( $memory );
		$this->assertStringContainsString( $section, (string) ( $memory['content'] ?? '' ) );

		$path = ( new AgentMemory( $this->user_id, $agent_id, 'MEMORY.md' ) )->get_file_path();
		$this->assertStringStartsWith( $root . '/', $path );
		$this->assertStringContainsString( $section, (string) file_get_contents( $path ) );

		// DataPacket store and job artifacts share the private root.
		$ref = DataPacketStore::store( array( array( 'type' => 'backend-test', 'data' => array( 'body' => $marker ) ) ) );
		$this->assertIsArray( $ref );
		$this->assertStringStartsWith( $root . '/data-packets/', $ref['file_path'] );
		$this->assertStringContainsString( $marker, (string) file_get_contents( $ref['file_path'] ) );
	}

	/**
	 * @dataProvider backend_provider
	 */
	public function test_deleting_an_agent_removes_its_files( string $type ): void {
		$this->use_backend( $type );
		$created = AgentAbilities::createAgent(
			array(
				'agent_slug' => 'delete-me-' . $type,
				'owner_id'   => $this->user_id,
			)
		);
		$this->assertIsArray( $created );
		$dir = ( new DirectoryManager() )->get_agent_identity_directory( 'delete-me-' . $type );
		$this->assertFileExists( $dir . '/SOUL.md' );

		$deleted = AgentAbilities::deleteAgent(
			array(
				'agent_id'     => $created['agent_id'],
				'delete_files' => true,
			)
		);

		$this->assertTrue( $deleted['files_deleted'] );
		clearstatcache();
		$this->assertDirectoryDoesNotExist( $dir );
	}

	/**
	 * @dataProvider backend_provider
	 */
	public function test_migration_into_backend_is_idempotent_and_public_media_stays( string $type ): void {
		$root        = $this->use_backend( $type );
		$directories = new DirectoryManager();
		$public      = $directories->get_public_base_directory();
		$key         = str_repeat( 'a', 40 );
		$token       = wp_generate_password( 12, false, false );

		update_site_option( DirectoryManager::PRIVATE_KEY_OPTION, $key );
		$legacy = "{$public}/private-{$key}";
		wp_mkdir_p( "{$legacy}/agents/legacy-agent" );
		file_put_contents( "{$legacy}/agents/legacy-agent/MEMORY.md", $token );
		file_put_contents( "{$legacy}/.htaccess", "Require all denied\n" );
		wp_mkdir_p( "{$public}/shared" );
		file_put_contents( "{$public}/shared/LEGACY.md", $token );

		$storage = new FileStorage();
		$media   = $directories->get_flow_files_directory( 5, 6 ) . '/photo.png';
		wp_mkdir_p( dirname( $media ) );
		file_put_contents( $media, 'media' );
		$url_before = $storage->get_public_url( $media );

		delete_option( PrivateFilesMigration::STATE_OPTION );
		delete_option( MigrationRunner::COMPLETED_OPTION );
		delete_option( MigrationRunner::LEASE_OPTION );

		$result = MigrationRunner::run( PrivateFilesMigration::ID, 1000, true );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'complete', $result['code'] );
		$this->assertSame( $token, file_get_contents( "{$root}/agents/legacy-agent/MEMORY.md" ) );
		$this->assertSame( $token, file_get_contents( "{$root}/shared/LEGACY.md" ) );
		$this->assertFileDoesNotExist( $legacy );
		$this->assertFileDoesNotExist( "{$public}/shared" );

		$again = MigrationRunner::run( PrivateFilesMigration::ID, 1000, true );
		$this->assertSame( 'already_complete', $again['code'], 'second run is a no-op success' );
		$this->assertSame( $token, file_get_contents( "{$root}/agents/legacy-agent/MEMORY.md" ) );
		$this->assertFileDoesNotExist( "{$root}/agents/legacy-agent/MEMORY.md" . PrivateFilesMigration::CONFLICT_SUFFIX );
		$this->assertTrue( MigrationRunner::isRecordedComplete( new PrivateFilesMigration() ) );

		$this->assertFileExists( $media );
		$this->assertSame( $url_before, $storage->get_public_url( $media ) );
		$this->assertStringStartsWith( trailingslashit( wp_upload_dir()['baseurl'] ) . 'datamachine-files/pipeline-5/flow-6/', $url_before );

		wp_delete_file( $media );
	}

	public function test_canary_reports_database_backend(): void {
		$this->use_backend( PrivateFilesBackend::TYPE_DATABASE );

		$result = PrivateFilesHealth::check( false );

		$this->assertSame( PrivateFilesHealth::STATUS_DATABASE, $result['status'] );
		$this->assertNull( PrivateFilesHealth::attention_needed() );
	}

	public function test_canary_detects_served_root_and_falls_back(): void {
		$served = trailingslashit( wp_upload_dir()['basedir'] ) . 'datamachine-served-' . wp_generate_password( 6, false, false );
		wp_mkdir_p( $served . '/agents/exposed' );
		file_put_contents( $served . '/agents/exposed/MEMORY.md', 'exposed-secret' );

		$this->backend_filter = static function ( $backend ) use ( $served ) {
			if ( in_array( PrivateFilesBackend::normalize( $served ), PrivateFilesBackend::exposed_paths(), true ) ) {
				return array(
					'type' => PrivateFilesBackend::TYPE_DATABASE,
					'path' => '',
				);
			}
			return array(
				'type' => PrivateFilesBackend::TYPE_DIRECTORY,
				'path' => $served,
			);
		};
		add_filter( 'datamachine_private_files_backend', $this->backend_filter );
		DirectoryManager::reset_private_base_cache();

		// A host that serves every file under uploads: answer canary requests from disk.
		$serve_uploads = static function ( $pre, $args, $url ) {
			unset( $pre, $args );
			$uploads = wp_upload_dir();
			$body    = '';
			if ( str_starts_with( $url, $uploads['baseurl'] . '/' ) ) {
				$path = $uploads['basedir'] . '/' . rawurldecode( substr( $url, strlen( $uploads['baseurl'] ) + 1 ) );
				$body = is_file( $path ) ? (string) file_get_contents( $path ) : '';
			}
			return array(
				'headers'  => array(),
				'body'     => $body,
				'response' => array(
					'code'    => '' === $body ? 404 : 200,
					'message' => '',
				),
				'cookies'  => array(),
			);
		};
		add_filter( 'pre_http_request', $serve_uploads, 10, 3 );

		try {
			$report = PrivateFilesHealth::check( false );
			$this->assertSame( PrivateFilesHealth::STATUS_EXPOSED, $report['status'] );
			$this->assertFalse( $report['fell_back'] );
			$this->assertNotNull( PrivateFilesHealth::attention_needed(), 'exposed root raises a warning' );

			$result = PrivateFilesHealth::check( true );
			$this->assertSame( PrivateFilesHealth::STATUS_EXPOSED, $result['status'] );
			$this->assertTrue( $result['fell_back'] );
			$this->assertSame( PrivateFilesHealth::STATUS_DATABASE, $result['status_after'] ?? null );
			$this->assertNull( PrivateFilesHealth::attention_needed() );
		} finally {
			remove_filter( 'pre_http_request', $serve_uploads, 10 );
		}

		// The fallback never moves files inline; the background migration drains the exposed root.
		$this->assertFileExists( $served . '/agents/exposed/MEMORY.md' );
		delete_option( MigrationRunner::LEASE_OPTION );
		$migrated = MigrationRunner::run( PrivateFilesMigration::ID, 1000, true );
		$this->assertSame( 'complete', $migrated['code'] );

		$root = ( new DirectoryManager() )->get_private_base_directory();
		$this->assertTrue( PrivateFilesStreamWrapper::owns( $root ) );
		$this->assertSame( 'exposed-secret', file_get_contents( $root . '/agents/exposed/MEMORY.md' ) );
		$this->assertFileDoesNotExist( $served . '/agents/exposed/MEMORY.md' );
	}

	public function test_candidates_under_web_roots_are_rejected(): void {
		$uploads = wp_upload_dir()['basedir'];

		$this->assertFalse( PrivateFilesBackend::is_outside_web_roots( $uploads . '/datamachine-files/private-x' ) );
		$this->assertFalse( PrivateFilesBackend::is_outside_web_roots( ABSPATH . 'datamachine-private' ) );
		$this->assertFalse( PrivateFilesBackend::is_outside_web_roots( WP_CONTENT_DIR . '/datamachine-private' ) );

		$_SERVER['DOCUMENT_ROOT'] = dirname( rtrim( ABSPATH, '/' ) );
		try {
			$this->assertFalse( PrivateFilesBackend::is_outside_web_roots( dirname( rtrim( ABSPATH, '/' ) ) . '/datamachine-private-x' ) );
		} finally {
			unset( $_SERVER['DOCUMENT_ROOT'] );
		}
	}

	public function test_stored_directory_is_kept_when_this_process_cannot_write_it(): void {
		// A directory chosen earlier stays the backend even if the current
		// process can't write it. Switching to the database here would split
		// memory across two backends without migrating anything.
		$missing = $this->directory_root . '/not-writable-here';
		update_site_option(
			PrivateFilesBackend::BACKEND_OPTION,
			array(
				'type' => PrivateFilesBackend::TYPE_DIRECTORY,
				'path' => $missing,
			)
		);
		DirectoryManager::reset_private_base_cache();

		$backend = PrivateFilesBackend::resolve();

		$this->assertSame( PrivateFilesBackend::TYPE_DIRECTORY, $backend['type'] );
		$this->assertSame( $missing, $backend['path'] );
		$stored = get_site_option( PrivateFilesBackend::BACKEND_OPTION );
		$this->assertSame( PrivateFilesBackend::TYPE_DIRECTORY, $stored['type'] );
	}

	public function test_directory_the_web_user_cannot_write_is_not_usable(): void {
		$web = PrivateFilesBackend::web_user();
		if ( null === $web || ! function_exists( 'posix_geteuid' ) || posix_geteuid() === $web['uid'] ) {
			// The test runner is the uploads owner, so every directory it can
			// write is writable by the "web user" by definition.
			$this->assertTrue( PrivateFilesBackend::web_user_can_write( get_temp_dir() ) );
			return;
		}

		wp_mkdir_p( $this->directory_root );
		chmod( $this->directory_root, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Test fixture.
		$this->assertFalse( PrivateFilesBackend::web_user_can_write( $this->directory_root ) );
	}

	/**
	 * Force a backend and return the current site's private root.
	 *
	 * @param string $type Backend type.
	 */
	private function use_backend( string $type ): string {
		$directory            = $this->directory_root;
		$this->backend_filter = static function () use ( $type, $directory ) {
			return array(
				'type' => $type,
				'path' => PrivateFilesBackend::TYPE_DATABASE === $type ? '' : $directory,
			);
		};
		if ( PrivateFilesBackend::TYPE_DIRECTORY === $type ) {
			wp_mkdir_p( $directory );
		}
		add_filter( 'datamachine_private_files_backend', $this->backend_filter );
		DirectoryManager::reset_private_base_cache();

		$root = ( new DirectoryManager() )->get_private_base_directory();
		if ( PrivateFilesBackend::TYPE_DATABASE === $type ) {
			$this->assertTrue( PrivateFilesStreamWrapper::owns( $root ) );
		} else {
			$this->assertStringStartsWith( $directory, $root );
		}

		return $root;
	}

	/**
	 * Memory scoping as `wp datamachine memory --agent=<slug>` resolves it.
	 *
	 * @param array<string,string> $assoc_args CLI flags.
	 * @param int                  $agent_id   Expected agent.
	 * @return array<string,mixed>
	 */
	private function cli_scoping( array $assoc_args, int $agent_id ): array {
		if ( class_exists( 'WP_CLI_Command' ) && class_exists( MemoryCommand::class ) ) {
			$method = new ReflectionMethod( MemoryCommand::class, 'resolveMemoryScoping' );
			$method->setAccessible( true );
			$scoping = $method->invoke( new MemoryCommand(), $assoc_args );
			$this->assertSame( $agent_id, $scoping['agent_id'] ?? null );
			return $scoping;
		}

		return array(
			'agent_id' => $agent_id,
			'user_id'  => $this->user_id,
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
