<?php
/**
 * Regression coverage for publishing and repairing scratch-file attachments.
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

	public function test_repair_previews_then_preserves_surviving_ids_and_detaches_missing_images(): void {
		$source     = $this->write_flow_image();
		$parent     = self::factory()->post->create();
		$other_post = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$third_post = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$surviving  = wp_insert_attachment( array( 'post_mime_type' => 'image/png' ), $source, $parent, true );
		$missing    = wp_insert_attachment( array( 'post_mime_type' => 'image/png' ), dirname( $source ) . '/missing.png', $parent, true );
		$this->assertNotWPError( $surviving );
		$this->assertNotWPError( $missing );
		update_post_meta( $parent, '_thumbnail_id', $surviving );
		update_post_meta( $other_post, '_thumbnail_id', $missing );
		update_post_meta( $third_post, '_thumbnail_id', $missing );

		$ability = wp_get_ability( 'datamachine/repair-flow-file-attachments' );
		$this->assertNotNull( $ability );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$preview = $ability->execute( array() );
		$this->assertNotWPError( $preview );
		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame( array( 'would_rehome', 'missing' ), array_column( $preview['items'], 'status' ) );
		$this->assertSame( array( $other_post, $third_post ), $preview['items'][1]['post_ids'] );
		$this->assertSame( $source, get_attached_file( $surviving ) );
		$this->assertSame( $missing, get_post_thumbnail_id( $other_post ) );

		$applied = $ability->execute( array( 'apply' => true ) );
		$this->assertNotWPError( $applied );
		$this->assertFalse( $applied['dry_run'] );
		$this->assertSame( array( 'rehomed', 'missing' ), array_column( $applied['items'], 'status' ) );
		$this->assertSame( $surviving, get_post_thumbnail_id( $parent ) );
		$this->assert_durable_attachment( $surviving );
		$this->assertFileExists( $source );
		$this->assertSame( 0, get_post_thumbnail_id( $other_post ) );
		$this->assertSame( 0, get_post_thumbnail_id( $third_post ) );
		$this->assertSame( 'attachment', get_post_type( $missing ) );

		$rerun = $ability->execute( array( 'apply' => true ) );
		$this->assertSame( array( $missing ), array_column( $rerun['items'], 'attachment_id' ) );
		$this->assertSame( array(), $rerun['items'][0]['post_ids'] );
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
