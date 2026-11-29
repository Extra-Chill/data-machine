<?php
/**
 * Copy local files into durable WordPress media storage.
 *
 * @package DataMachine\Core\WordPress
 */

namespace DataMachine\Core\WordPress;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class MediaLibraryImporter {

	/** Sideload a local image without moving the source file. */
	public static function sideloadLocalFile( string $source, int $post_id ): int|WP_Error {
		if ( ! is_file( $source ) || ! is_readable( $source ) || ! wp_get_image_mime( $source ) ) {
			return new WP_Error( 'invalid_image', 'The source must be a readable image.' );
		}

		// WordPress creates the attachment and generates its metadata and sub-sizes.
		$result = self::withTemporaryCopy(
			$source,
			static fn( array $file ) => media_handle_sideload( $file, $post_id )
		);

		return is_wp_error( $result ) ? $result : (int) $result;
	}

	/** Copy a legacy attachment's file into uploads, keeping its ID and references. */
	public static function rehomeAttachment( int $attachment_id, string $source ): true|WP_Error {
		$result = self::withTemporaryCopy(
			$source,
			static function ( array $file ) use ( $attachment_id ): true|WP_Error {
				$upload = wp_handle_sideload( $file, array( 'test_form' => false ) );
				if ( isset( $upload['error'] ) ) {
					return new WP_Error( 'upload_error', $upload['error'] );
				}

				if ( ! update_attached_file( $attachment_id, $upload['file'] ) ) {
					wp_delete_file( $upload['file'] );
					return new WP_Error( 'attachment_update_failed', 'Could not update the attached file path.' );
				}

				wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $upload['file'] ) );
				return true;
			}
		);

		return is_wp_error( $result ) ? $result : true;
	}

	/** Run a sideload on a unique temporary copy, cleaning up on success or failure. */
	private static function withTemporaryCopy( string $source, callable $sideload ): int|true|WP_Error {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$name = wp_basename( $source );
		$temp = wp_tempnam( $name );
		if ( ! $temp ) {
			return new WP_Error( 'temp_file_failed', 'Could not create a temporary media file.' );
		}

		try {
			if ( ! copy( $source, $temp ) ) {
				return new WP_Error( 'temp_copy_failed', 'Could not copy the source media file.' );
			}

			return $sideload(
				array(
					'name'     => $name,
					'tmp_name' => $temp,
				)
			);
		} finally {
			if ( file_exists( $temp ) ) {
				wp_delete_file( $temp );
			}
		}
	}
}
