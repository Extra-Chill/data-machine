<?php
/**
 * Repair Media Library attachments that were registered in flow scratch storage.
 *
 * @package DataMachine\Abilities\Media
 */

namespace DataMachine\Abilities\Media;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\WordPress\MediaLibraryImporter;
use WP_Error;

defined( 'ABSPATH' ) || exit;

class RepairFlowFileAttachmentsAbility {

	private const PREFIX = 'datamachine-files/';

	public static function register(): void {
		wp_register_ability(
			'datamachine/repair-flow-file-attachments',
			array(
				'label'               => 'Repair Flow File Attachments',
				'description'         => 'Preview or repair this site\'s attachments stored under datamachine-files/. Copy surviving files into durable uploads and detach featured images whose files are missing.',
				'category'            => 'datamachine-media',
				'input_schema'        => array(
					'type'       => 'object',
					'default'    => array( 'apply' => false ),
					'properties' => array( 'apply' => array( 'type' => 'boolean' ) ),
				),
				'execute_callback'    => array( self::class, 'execute' ),
				'permission_callback' => static fn() => PermissionHelper::can_wp_capability( 'manage_options' ),
			)
		);
	}

	/** Preview by default; only an explicit boolean true allows writes. */
	public static function execute( array $input = array() ): array|WP_Error {
		global $wpdb;

		$apply    = true === ( $input['apply'] ?? false );
		$uploads  = wp_get_upload_dir();
		$base_dir = $uploads['basedir'];
		// Match only legacy relative paths. Use the current site's posts and postmeta tables.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time repair needs fresh prefix matches; WP_Meta_Query only supports substring LIKE.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
				WHERE p.post_type = 'attachment' AND pm.meta_key = '_wp_attached_file' AND pm.meta_value LIKE %s
				ORDER BY p.ID",
				$wpdb->esc_like( self::PREFIX ) . '%'
			)
		);
		if ( $wpdb->last_error ) {
			return new WP_Error( 'attachment_query_failed', 'Could not look up flow file attachments.' );
		}
		if ( $ids && ( ! is_dir( $base_dir ) || ! is_readable( $base_dir ) ) ) {
			return new WP_Error( 'uploads_unavailable', 'The site uploads directory is not accessible.' );
		}

		$items = array();
		foreach ( $ids as $id ) {
			$id   = (int) $id;
			$path = (string) get_post_meta( $id, '_wp_attached_file', true );
			if ( ! str_starts_with( $path, self::PREFIX ) ) {
				continue;
			}

			$items[] = self::repairAttachment( $id, $path, $base_dir, $apply );
		}

		return array(
			'success' => true,
			'dry_run' => ! $apply,
			'items'   => $items,
		);
	}

	private static function repairAttachment( int $id, string $path, string $base_dir, bool $apply ): array {
		$item   = array(
			'attachment_id' => $id,
			'path'          => $path,
			'status'        => '',
			'post_ids'      => array(),
			'error'         => '',
		);
		$source = trailingslashit( $base_dir ) . $path;

		if ( validate_file( $path ) || str_contains( $path, '\\' ) || str_contains( $path, "\0" ) ) {
			$item['error'] = 'Invalid attachment path.';
		} elseif ( file_exists( $source ) || is_link( $source ) ) {
			$root = realpath( trailingslashit( $base_dir ) . self::PREFIX );
			$file = realpath( $source );
			if ( ! $root || ! $file || ! str_starts_with( wp_normalize_path( $file ), trailingslashit( wp_normalize_path( $root ) ) ) || ! is_file( $source ) || ! is_readable( $source ) ) {
				$item['error'] = 'Attachment path is not a readable file inside the repository.';
			} elseif ( ! $apply ) {
				$item['status'] = 'would_rehome';
			} else {
				$result = MediaLibraryImporter::rehomeAttachment( $id, $source );
				if ( is_wp_error( $result ) ) {
					$item['error'] = $result->get_error_message();
				} else {
					$item['status'] = 'rehomed';
				}
			}
		} else {
			$item['status'] = 'missing';
			$result         = self::detachMissingThumbnail( $id, $apply );
			if ( is_wp_error( $result ) ) {
				$item['error']    = $result->get_error_message();
				$item['post_ids'] = $result->get_error_data() ?? array();
			} else {
				$item['post_ids'] = $result;
			}
		}

		if ( '' !== $item['error'] && '' === $item['status'] ) {
			$item['status'] = 'failed';
		}
		return $item;
	}

	/** Find every post using the attachment, not just the attachment's parent. */
	private static function detachMissingThumbnail( int $id, bool $apply ): array|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Include all post types and statuses in this one-time repair.
		$posts = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
				WHERE pm.meta_key = '_thumbnail_id' AND pm.meta_value = %s ORDER BY p.ID",
				(string) $id
			)
		);
		if ( $wpdb->last_error ) {
			return new WP_Error( 'thumbnail_query_failed', 'Could not look up featured image references.' );
		}

		$post_ids = array();
		$failed   = array();
		foreach ( $posts as $post_id ) {
			$post_id      = (int) $post_id;
			$thumbnail_id = (int) get_post_meta( $post_id, '_thumbnail_id', true );
			if ( $id !== $thumbnail_id ) {
				continue;
			}
			if ( ! $apply || delete_post_thumbnail( $post_id ) ) {
				$post_ids[] = $post_id;
			} else {
				$failed[] = $post_id;
			}
		}

		return $failed ? new WP_Error( 'thumbnail_delete_failed', 'Could not detach featured images from posts: ' . implode( ', ', $failed ), $post_ids ) : $post_ids;
	}
}
