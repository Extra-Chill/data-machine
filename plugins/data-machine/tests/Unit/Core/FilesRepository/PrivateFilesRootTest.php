<?php
/**
 * Private files root resolution and migration out of public uploads (#4289, #4293).
 *
 * @package DataMachine\Tests\Unit\Core\FilesRepository
 */

namespace DataMachine\Tests\Unit\Core\FilesRepository;

use DataMachine\Abilities\File\AgentFileAbilities;
use DataMachine\Core\DataPacketStore;
use DataMachine\Core\Database\Migrations\MigrationRunner;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FileStorage;
use DataMachine\Core\FilesRepository\PrivateFilesBackend;
use DataMachine\Core\FilesRepository\PrivateFilesHealth;
use DataMachine\Core\FilesRepository\PrivateFilesStreamWrapper;
use DataMachine\Core\FilesRepository\PrivateFilesMigration;
use WP_UnitTestCase;

class PrivateFilesRootTest extends WP_UnitTestCase {

	private DirectoryManager $directories;
	private string $public_base;
	private string $private_base;
	private int $user_id;

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_uploads();

		$this->user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->user_id );

		$this->directories  = new DirectoryManager();
		$this->public_base  = trailingslashit( wp_upload_dir()['basedir'] ) . 'datamachine-files';
		$this->private_base = $this->directories->get_private_base_directory();
	}

	public function test_private_root_is_never_under_a_web_root(): void {
		$backend = PrivateFilesBackend::resolve();

		$this->assertStringStartsNotWith( $this->public_base . '/', $this->private_base . '/' );
		if ( PrivateFilesBackend::TYPE_DATABASE === $backend['type'] ) {
			$this->assertTrue( PrivateFilesStreamWrapper::owns( $this->private_base ) );
			return;
		}

		$this->assertContains( $backend['type'], array( PrivateFilesBackend::TYPE_DIRECTORY, PrivateFilesBackend::TYPE_CONFIGURED ) );
		if ( PrivateFilesBackend::TYPE_DIRECTORY === $backend['type'] ) {
			$this->assertTrue( PrivateFilesBackend::is_outside_web_roots( $this->private_base ) );
			$this->assertSame( array(), PrivateFilesHealth::urls_for( $this->private_base ) );
		}
		$this->assertFileExists( $this->private_base . '/index.php' );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $this->private_base . '/.htaccess' ) );
	}

	public function test_private_layers_resolve_under_private_root_and_job_storage_stays_public(): void {
		$private = $this->private_base . '/';

		$this->assertStringStartsWith( $private, $this->directories->get_shared_directory() );
		$this->assertStringStartsWith( $private, $this->directories->get_agent_identity_directory_for_user( $this->user_id ) );
		$this->assertStringStartsWith( $private, $this->directories->get_user_directory( $this->user_id ) );
		$this->assertStringStartsWith( $private, $this->directories->get_network_directory() );
		$this->assertStringStartsWith( $private, $this->directories->get_data_packet_store_root() );
		$this->assertStringStartsWith( $private, $this->directories->get_email_attachments_directory() );
		$this->assertStringStartsWith( $private, $this->directories->get_job_artifacts_directory() );

		$this->assertSame( $this->public_base . '/pipeline-7/flow-12/flow-12-files', $this->directories->get_flow_files_directory( 7, 12 ) );
	}

	public function test_new_writes_land_in_private_root(): void {
		$result = ( new AgentFileAbilities() )->executeWriteAgentFile(
			array(
				'filename' => 'private-root-check.md',
				'content'  => '# Private',
				'user_id'  => $this->user_id,
			)
		);
		$this->assertTrue( $result['success'] );

		$agent_dir = $this->directories->get_agent_identity_directory_for_user( $this->user_id );
		$this->assertStringStartsWith( $this->private_base . '/', $agent_dir );
		$this->assertFileExists( $agent_dir . '/private-root-check.md' );

		$ref = DataPacketStore::store( array( array( 'type' => 'private-root-test', 'data' => array( 'body' => uniqid( 'p', true ) ) ) ) );
		$this->assertIsArray( $ref );
		$this->assertStringStartsWith( $this->private_base . '/data-packets/', $ref['file_path'] );

		wp_delete_file( $agent_dir . '/private-root-check.md' );
		wp_delete_file( $ref['file_path'] );
	}

	public function test_migration_moves_old_public_layout_and_is_idempotent(): void {
		$uploads = trailingslashit( wp_upload_dir()['basedir'] );
		$token   = uniqid( 'm', true );
		$files   = array(
			"agents/migration-agent/MEMORY.md"   => "# Memory\n{$token}\n",
			"shared/MIGRATION.md"                => $token,
			"users/{$this->user_id}/MIGRATE.md"  => $token,
			'network/MIGRATE.md'                 => $token,
			'data-packets/v1/zz/migrate.json'    => $token,
			'email-attachments/migrate.eml'      => $token,
		);
		foreach ( $files as $relative => $content ) {
			wp_mkdir_p( dirname( $this->public_base . '/' . $relative ) );
			file_put_contents( $this->public_base . '/' . $relative, $content );
		}
		wp_mkdir_p( $uploads . 'datamachine-artifacts/jobs/77' );
		file_put_contents( $uploads . 'datamachine-artifacts/jobs/77/trace.json', $token );

		$storage      = new FileStorage();
		$public_media = $this->directories->get_flow_files_directory( 3, 4 ) . '/media.png';
		wp_mkdir_p( dirname( $public_media ) );
		file_put_contents( $public_media, 'media' );
		$url_before = $storage->get_public_url( $public_media );

		delete_option( PrivateFilesMigration::STATE_OPTION );
		delete_option( MigrationRunner::COMPLETED_OPTION );
		delete_option( MigrationRunner::LEASE_OPTION );

		$result = MigrationRunner::run( PrivateFilesMigration::ID, 1000, true );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'complete', $result['code'] );
		$again = MigrationRunner::run( PrivateFilesMigration::ID, 1000, true );
		$this->assertSame( 'already_complete', $again['code'], 'second run is a no-op success' );

		foreach ( $files as $relative => $content ) {
			$this->assertFileDoesNotExist( $this->public_base . '/' . $relative );
			$this->assertSame( $content, file_get_contents( $this->private_base . '/' . $relative ) );
		}
		foreach ( PrivateFilesMigration::SITE_LAYERS as $layer ) {
			$this->assertFileDoesNotExist( $this->public_base . '/' . $layer );
		}
		$this->assertFileDoesNotExist( $uploads . 'datamachine-artifacts' );
		$this->assertSame( $token, file_get_contents( $this->directories->get_job_artifacts_directory() . '/77/trace.json' ) );

		$this->assertFileExists( $public_media );
		$this->assertSame( $url_before, $storage->get_public_url( $public_media ) );
		$this->assertStringStartsWith( trailingslashit( wp_upload_dir()['baseurl'] ) . 'datamachine-files/pipeline-3/flow-4/', $url_before );

		foreach ( array_keys( $files ) as $relative ) {
			wp_delete_file( $this->private_base . '/' . $relative );
		}
		wp_delete_file( $this->directories->get_job_artifacts_directory() . '/77/trace.json' );
		wp_delete_file( $public_media );
	}
}
