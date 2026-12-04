<?php
/**
 * Regression coverage for publishing scratch-file attachments.
 *
 * @package DataMachine\Tests\Unit\Abilities\Media
 */

namespace DataMachine\Tests\Unit\Abilities\Media;

use DataMachine\Abilities\Publish\PublishWordPressAbility;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FileCleanup;
use WP_UnitTestCase;

class FlowFileAttachmentsTest extends WP_UnitTestCase {

	private string $upload_root;

	public function set_up(): void {
		parent::set_up();
		$this->upload_root = trailingslashit( wp_get_upload_dir()['basedir'] ) . 'dm-flow-attachments-' . wp_generate_uuid4();
		add_filter( 'upload_dir', array( $this, 'isolate_uploads' ) );
		$this->assertTrue( wp_mkdir_p( $this->upload_root ) );
	}

	public function tear_down(): void {
		if ( is_dir( $this->upload_root ) ) {
			$files = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $this->upload_root, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $files as $file ) {
				if ( $file->isDir() ) {
					rmdir( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated test fixtures.
				} else {
					wp_delete_file( $file->getPathname() );
				}
			}
			rmdir( $this->upload_root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated fixture directory.
		}
		remove_filter( 'upload_dir', array( $this, 'isolate_uploads' ) );
		parent::tear_down();
	}

	public function isolate_uploads( array $uploads ): array {
		$uploads['baseurl'] .= '/' . basename( $this->upload_root );
		$uploads['basedir']  = $this->upload_root;
		$uploads['path']     = $this->upload_root . $uploads['subdir'];
		$uploads['url']      = $uploads['baseurl'] . $uploads['subdir'];
		return $uploads;
	}

	public function test_published_featured_image_survives_flow_file_cleanup(): void {
		$source = $this->write_flow_image();
		$result = ( new PublishWordPressAbility() )->execute(
			array(
				'title'               => 'Flow image test',
				'content'             => 'Image retention test post.',
				'post_type'           => 'post',
				'post_author'         => self::factory()->user->create( array( 'role' => 'editor' ) ),
				'featured_image_path' => $source,
			)
		);
		$this->assertNotWPError( $result );
		$attachment_id = $result['featured_image_result']['attachment_id'];
		$this->assertSame( $attachment_id, get_post_thumbnail_id( $result['post_id'] ) );
		$this->assertFileExists( $source );
		$this->assert_durable_attachment( $attachment_id );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Age this fixture past the retention cutoff.
		$this->assertTrue( touch( $source, time() - 8 * DAY_IN_SECONDS ) );
		$this->assertSame( 1, ( new FileCleanup() )->cleanup_old_files() );
		$this->assertFileDoesNotExist( $source );
		$this->assert_durable_attachment( $attachment_id );
	}

	private function write_flow_image(): string {
		$flow_dir = ( new DirectoryManager() )->get_flow_files_directory( 1, 11 );
		$this->assertTrue( wp_mkdir_p( $flow_dir ) );
		$path = $flow_dir . '/fixture.png';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A 1x1 PNG fixture with no dependency on GD or Imagick.
		file_put_contents( $path, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aP1sAAAAASUVORK5CYII=' ) );
		return $path;
	}

	private function assert_durable_attachment( int $attachment_id ): void {
		$path = get_post_meta( $attachment_id, '_wp_attached_file', true );
		$this->assertStringNotContainsString( 'datamachine-files/', $path );
		$this->assertSame( $this->upload_root . '/' . $path, get_attached_file( $attachment_id ) );
		$this->assertFileExists( get_attached_file( $attachment_id ) );
		$this->assertSame( $path, wp_get_attachment_metadata( $attachment_id )['file'] );
		$this->assertStringNotContainsString( 'datamachine-files/', wp_get_attachment_url( $attachment_id ) );
	}
}
