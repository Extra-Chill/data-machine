<?php
/**
 * Instagram Update Ability
 *
 * Abilities API primitive for toggling comments or deleting Instagram media.
 *
 * @package    DataMachineSocials
 * @subpackage Abilities\Instagram
 * @since      0.3.0
 */

namespace DataMachineSocials\Abilities\Instagram;

use DataMachine\Core\HttpClient;
use DataMachineSocials\Handlers\Facebook\FacebookAuth;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\Abilities\AbstractSocialAbility;
use DataMachineSocials\PublishAuthorization;

defined( 'ABSPATH' ) || exit;

class InstagramUpdateAbility extends AbstractSocialAbility {

	/**
	 * Uses Facebook Graph API because our OAuth flow issues FB-flavored tokens.
	 * graph.instagram.com rejects these with "Cannot parse access token" (code 190).
	 *
	 * @see InstagramPublishAbility::GRAPH_API_URL for full rationale.
	 */
	const GRAPH_API_URL = 'https://graph.facebook.com/' . FacebookAuth::GRAPH_API_VERSION;

	public function __construct() {
		$this->registerAbility( $this->registerCallback(), true );
	}

	private function registerCallback(): callable {
		return function () {
			wp_register_ability(
				'datamachine/instagram-update',
				array(
					'label'               => __( 'Manage Instagram Media Comments or Delete Media', 'data-machine-socials' ),
					'description'         => __( 'Enable or disable comments, or delete Instagram media. The Instagram Graph API cannot edit captions, archive media, or add collaborators after publishing.', 'data-machine-socials' ),
					'category'            => 'datamachine-socials',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'action'          => array(
								'type'        => 'string',
								'enum'        => array( 'comments', 'delete' ),
								'description' => __( 'Action: comments (enable or disable comments) or delete (remove media)', 'data-machine-socials' ),
							),
							'media_id'        => array(
								'type'        => 'string',
								'description' => __( 'Instagram media ID', 'data-machine-socials' ),
							),
							'comment_enabled' => array(
								'type'        => 'boolean',
								'description' => __( 'Whether to enable comments. Required for the comments action.', 'data-machine-socials' ),
							),
						),
						'required'   => array( 'action', 'media_id' ),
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

	/**
	 * Permission callback.
	 *
	 * @return bool
	 */
	public function checkPermission(): bool {
		return PublishAuthorization::can_publish();
	}

	/**
	 * Execute the update ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error Result or error.
	 */
	public function execute( array $input ): array|\WP_Error {
		$action = $input['action'] ?? '';

		if ( ! in_array( $action, array( 'comments', 'delete' ), true ) ) {
			$message = in_array( $action, array( 'edit', 'archive' ), true )
				? __( 'Instagram’s Graph API cannot edit captions or archive published media. To replace a published post through the API, the only option is to delete it and republish.', 'data-machine-socials' )
				: __( 'Unsupported Instagram update action. Use comments or delete.', 'data-machine-socials' );

			return new \WP_Error( 'unsupported_action', $message, array( 'status' => 400 ) );
		}

		if ( empty( $input['media_id'] ) ) {
			return new \WP_Error( 'missing_param', 'media_id is required', array( 'status' => 400 ) );
		}

		if ( 'delete' === $action ) {
			return ( new InstagramDeleteAbility() )->execute( array( 'media_id' => $input['media_id'] ) );
		}

		if ( ! isset( $input['comment_enabled'] ) ) {
			return new \WP_Error( 'missing_param', 'comment_enabled is required for the comments action', array( 'status' => 400 ) );
		}

		if ( ! is_bool( $input['comment_enabled'] ) ) {
			return new \WP_Error( 'invalid_param', 'comment_enabled must be a boolean', array( 'status' => 400 ) );
		}

		$credentials = $this->resolveCredentials( 'instagram', 'Instagram', false, InstagramAuth::class );
		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}

		return $this->updateComments( $credentials['token'], $input['media_id'], $input['comment_enabled'] );
	}

	/**
	 * Enable or disable comments on a media item.
	 *
	 * @param string $access_token    Valid access token.
	 * @param string $media_id        Media ID.
	 * @param bool   $comment_enabled Whether to enable comments.
	 * @return array|\WP_Error Result or error.
	 */
	private function updateComments( string $access_token, string $media_id, bool $comment_enabled ): array|\WP_Error {
		$url = self::GRAPH_API_URL . '/' . rawurlencode( $media_id );

		$result = HttpClient::post(
			$url,
			array(
				'context' => 'Instagram Update Comments',
				'timeout' => 30,
				'body'    => array(
					'access_token'    => $access_token,
					'comment_enabled' => $comment_enabled ? 'true' : 'false',
				),
			)
		);

		if ( empty( $result['success'] ) ) {
			return $this->apiError( $result['error'] ?? 'Failed to update Instagram comments' );
		}

		return array(
			'success' => true,
			'data'    => array(
				'media_id'        => $media_id,
				'comment_enabled' => $comment_enabled,
			),
		);
	}
}
