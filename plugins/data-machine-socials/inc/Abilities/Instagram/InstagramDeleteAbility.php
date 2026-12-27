<?php
/**
 * Instagram Delete Ability
 *
 * Abilities API primitive for deleting Instagram media.
 *
 * @package    DataMachineSocials
 * @subpackage Abilities\Instagram
 * @since      0.3.0
 */

namespace DataMachineSocials\Abilities\Instagram;

use DataMachine\Core\HttpClient;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\Abilities\AbstractSocialAbility;
use DataMachineSocials\PublishAuthorization;

defined( 'ABSPATH' ) || exit;

class InstagramDeleteAbility extends AbstractSocialAbility {


	public function __construct() {
		$this->registerAbility( $this->registerCallback(), true );
	}

	private function registerCallback(): callable {
		return function () {
			wp_register_ability(
				'datamachine/instagram-delete',
				array(
					'label'               => __( 'Delete Instagram Media', 'data-machine-socials' ),
					'description'         => __( 'Delete Instagram posts', 'data-machine-socials' ),
					'category'            => 'datamachine-socials',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'media_id' => array(
								'type'        => 'string',
								'description' => __( 'Instagram media ID to delete', 'data-machine-socials' ),
							),
						),
						'required'   => array( 'media_id' ),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'data'    => array( 'type' => 'object' ),
							'error'   => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};
	}

	public function checkPermission(): bool {
		return PublishAuthorization::can_publish();
	}

	public function execute( array $input ): array|\WP_Error {
		$graph = InstagramAuth::resolve_media_graph();
		if ( is_wp_error( $graph ) ) {
			return $graph;
		}
		if ( InstagramAuth::INSTAGRAM_LOGIN === $graph['auth_method'] ) {
			return new \WP_Error( 'instagram_media_delete_unavailable', __( 'Delete published media in the Instagram app. Instagram Login does not expose media deletion.', 'data-machine-socials' ), array( 'status' => 400 ) );
		}

		if ( empty( $input['media_id'] ) ) {
			return new \WP_Error( 'missing_param', 'media_id is required', array( 'status' => 400 ) );
		}

		return $this->deleteMedia( $graph, $input['media_id'] );
	}

	/**
	 * Delete a media item via the Instagram Graph API.
	 *
	 * Note: The Instagram API may not support deletion for all media types.
	 * If deletion fails, consider archiving instead (datamachine/instagram-update with action: archive).
	 *
	 * @param string $access_token Valid access token.
	 * @param string $media_id     Media ID to delete.
	 * @return array Result.
	 */
	private function deleteMedia( array $graph, string $media_id ): array|\WP_Error {
		$url = $graph['base_url'] . '/' . rawurlencode( $media_id );

		$result = HttpClient::delete(
			$url,
			array(
				'context' => 'Instagram Delete',
				'timeout' => 30,
				'body'    => array(
					'access_token' => $graph['access_token'],
				),
			)
		);

		if ( ! empty( $result['success'] ) ) {
			return array(
				'success' => true,
				'data'    => array(
					'media_id' => $media_id,
					'deleted'  => true,
				),
			);
		}

		return $this->apiError( $result['error'] ?? 'Delete failed. The Instagram API may not support deletion for this media type. Consider archiving instead.' );
	}
}
