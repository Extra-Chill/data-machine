<?php
/**
 * Graph API operations for the connected Instagram app and Facebook Page.
 *
 * @package DataMachineSocials\Webhooks
 */

namespace DataMachineSocials\Webhooks;

use DataMachine\Core\HttpClient;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class InstagramWebhookSubscriptions {

	public function __construct( private string $app_id, private string $app_secret ) {}

	/** Read the app's subscriptions or update the Instagram object in place. */
	public function app( array $body = array() ): array|WP_Error {
		return $this->request( $this->app_id, 'subscriptions', $this->app_id . '|' . $this->app_secret, $body );
	}

	/** Read the Page's subscribed apps or subscribe this app to Page fields. */
	public function page( array $page, array $fields = array() ): array|WP_Error {
		return $this->request(
			$page['id'],
			'subscribed_apps',
			$page['access_token'],
			$fields ? array( 'subscribed_fields' => implode( ',', $fields ) ) : array()
		);
	}

	/** Normalize Graph's app field objects and Page field strings. */
	public static function fields( array $fields ): array {
		$names = array();
		foreach ( $fields as $field ) {
			$name = is_array( $field ) ? ( $field['name'] ?? null ) : $field;
			if ( is_string( $name ) && preg_match( '/^[a-z][a-z0-9_]*$/D', $name ) ) {
				$names[] = $name;
			}
		}
		return array_values( array_unique( $names ) );
	}

	private function request( string $id, string $edge, string $token, array $body ): array|WP_Error {
		$url     = InstagramAuth::FB_API_URL . '/' . rawurlencode( $id ) . '/' . $edge;
		$options = array(
			'headers'                   => array( 'Authorization' => 'Bearer ' . $token ),
			'context'                   => 'Instagram Webhook Subscriptions',
			'timeout'                   => 30,
			'log_response_body_preview' => false,
		);
		if ( $body ) {
			$options['body'] = $body;
		}
		$result = HttpClient::request( $body ? 'POST' : 'GET', $url, $options );
		$data   = json_decode( $result['data'] ?? '', true );
		if ( empty( $result['success'] ) || ! is_array( $data ) || isset( $data['error'] ) || ( $body ? true !== ( $data['success'] ?? false ) : ! is_array( $data['data'] ?? null ) ) ) {
			// Never relay a Graph response, which may echo credentials or a verify token.
			return new WP_Error(
				'instagram_webhook_graph_error',
				sprintf(
					/* translators: 1: Graph API edge; 2: HTTP status; 3: Graph error code. */
					__( 'Instagram Graph request to %1$s failed (HTTP %2$d, Graph code %3$d).', 'data-machine-socials' ),
					$edge,
					(int) ( $result['status_code'] ?? 0 ),
					(int) ( $data['error']['code'] ?? 0 )
				)
			);
		}

		return $body ? array() : $data['data'];
	}
}
