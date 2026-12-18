<?php
/**
 * Webhook payload fetch handler settings.
 *
 * @package DataMachine\Core\Steps\Fetch\Handlers\WebhookPayload
 */

namespace DataMachine\Core\Steps\Fetch\Handlers\WebhookPayload;

use DataMachine\Core\Steps\Fetch\Handlers\FetchHandlerSettings;

defined( 'ABSPATH' ) || exit;

class WebhookPayloadSettings extends FetchHandlerSettings {

	/**
	 * Get settings fields for Webhook Payload fetch handler.
	 *
	 * @return array Settings fields.
	 */
	public static function get_fields(): array {
		return array_merge(
			array(
				'source_type'              => array(
					'type'        => 'text',
					'label'       => __( 'Source Type', 'data-machine' ),
					'description' => __( 'Packet source_type metadata value, e.g. github_webhook.', 'data-machine' ),
					'default'     => 'webhook_payload',
				),
				'items_path'               => array(
					'type'        => 'text',
					'label'       => __( 'Items Path', 'data-machine' ),
					'description' => __( 'Optional dot path to a list of items inside the payload. Use * to flatten nested lists, e.g. entry.*.events.*. Each element becomes its own item and the other paths resolve relative to it; prefix a path with $root. to read from the whole payload. Leave empty to map the whole payload as one item.', 'data-machine' ),
				),
				'title_path'               => array(
					'type'        => 'text',
					'label'       => __( 'Title Path', 'data-machine' ),
					'description' => __( 'Dot path inside webhook payload for packet title, e.g. pull_request.title.', 'data-machine' ),
				),
				'content_path'             => array(
					'type'        => 'text',
					'label'       => __( 'Content Path', 'data-machine' ),
					'description' => __( 'Dot path inside webhook payload for packet body, e.g. pull_request.body.', 'data-machine' ),
				),
				'metadata'                 => array(
					'type'        => 'textarea',
					'label'       => __( 'Metadata Mapping', 'data-machine' ),
					'description' => __( 'JSON object mapping metadata keys to webhook payload dot paths.', 'data-machine' ),
				),
				'item_identifier_template' => array(
					'type'        => 'text',
					'label'       => __( 'Item Identifier Template', 'data-machine' ),
					'description' => __( 'Template for processed-items dedupe, e.g. {repository.full_name}#{pull_request.number}@{pull_request.head.sha}.', 'data-machine' ),
				),
				'image_url_path'           => array(
					'type'        => 'text',
					'label'       => __( 'Image URL Path', 'data-machine' ),
					'description' => __( 'Optional dot path (relative to the item) to an image URL. When it resolves to an http(s) URL the image is downloaded into the flow file bucket and handed to downstream steps as the job image. Failed downloads keep the item without an image.', 'data-machine' ),
				),
				'ignore_missing_paths'     => array(
					'type'        => 'checkbox',
					'label'       => __( 'Ignore Missing Paths', 'data-machine' ),
					'description' => __( 'Skip the tick when a mapped path is missing. With Items Path, skips only the elements missing a mapped path and keeps the rest. Leave off to fail loudly for bad config.', 'data-machine' ),
				),
			),
			self::get_webhook_common_fields()
		);
	}

	/**
	 * Common fetch fields, with max_items defaulting to unlimited.
	 *
	 * A webhook payload is consumed once per job, so items cut by a cap are
	 * never fetched again. A single-item mapping is unaffected by the cap.
	 *
	 * @return array Common field definitions.
	 */
	private static function get_webhook_common_fields(): array {
		$fields = parent::get_common_fields();
		if ( isset( $fields['max_items'] ) ) {
			$fields['max_items']['default']     = 0;
			$fields['max_items']['description'] = __( 'Maximum number of fanned-out items to process per delivery. 0 = unlimited (recommended: items over the cap are not fetched again).', 'data-machine' );
		}

		return $fields;
	}

	/**
	 * Sanitize webhook payload settings.
	 *
	 * @param array $raw_settings Raw settings input.
	 * @return array Sanitized settings.
	 */
	public static function sanitize( array $raw_settings ): array {
		$sanitized = parent::sanitize( $raw_settings );
		$metadata  = $raw_settings['metadata'] ?? '';
		$decoded   = is_array( $metadata ) ? $metadata : json_decode( (string) $metadata, true );

		$sanitized['metadata'] = is_array( $decoded ) ? $decoded : array();

		return $sanitized;
	}
}
