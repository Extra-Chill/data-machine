<?php
/** Graph routing for Instagram Login, Facebook Login, and legacy Page records. */
namespace DataMachineSocials\Tests\Unit\Abilities\Instagram;

use DataMachine\Abilities\AuthAbilities;
use DataMachineSocials\Abilities\Instagram\FetchInstagramAccountAbility;
use DataMachineSocials\Abilities\Instagram\InstagramMessageSendAbility;
use DataMachineSocials\Abilities\Instagram\InstagramPrivateReplyAbility;
use DataMachineSocials\Abilities\Instagram\InstagramPublishAbility;
use DataMachineSocials\Abilities\Instagram\InstagramReadAbility;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use WP_UnitTestCase;

class InstagramGraphRoutingTest extends WP_UnitTestCase {

	public function test_core_abilities_use_the_connected_host_token_and_node(): void {
		$auth = new InstagramAuth();
		$providers = static function ( $providers ) use ( $auth ) {
			$providers['instagram'] = $auth;
			return $providers;
		};
		$requests = array();
		$http = static function ( $pre, $args, $url ) use ( &$requests ) {
			$requests[] = array( $url, $args );
			$body = match ( wp_parse_url( $url, PHP_URL_PATH ) ) {
				'/v23.0/123/media'                     => array( 'id' => 'container' ),
				'/v23.0/container'                     => array( 'status_code' => 'FINISHED' ),
				'/v23.0/123/media_publish'             => array( 'id' => '18156940360540724' ),
				'/v23.0/18156940360540724'             => array( 'id' => '18156940360540724', 'permalink' => 'https://www.instagram.com/p/example/' ),
				'/v23.0/18156940360540724/comments'    => array( 'data' => array() ),
				'/v23.0/123/messages', '/v23.0/456/messages' => array( 'message_id' => 'sent' ),
				default => array( 'error' => array( 'message' => 'Unexpected request' ) ),
			};
			return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $body ) );
		};
		add_filter( 'datamachine_auth_providers', $providers, 99 );
		AuthAbilities::clearCache();
		add_filter( 'pre_http_request', $http, 10, 3 );
		try {
			foreach ( array( null, 'facebook_login', 'instagram_login' ) as $method ) {
				$requests = array();
				$is_ig = 'instagram_login' === $method;
				$account = array( 'user_id' => '123', 'access_token' => 'user-token' );
				if ( null !== $method ) {
					$account['auth_method'] = $method;
				}
				if ( ! $is_ig ) {
					$account += array( 'page_id' => '456', 'page_access_token' => 'page-token', 'token_expires_at' => time() - 1 );
				}
				$auth->save_account( $account );
				$base = $is_ig ? 'https://graph.instagram.com/v23.0' : 'https://graph.facebook.com/v23.0';
				$node = $is_ig ? '123' : '456';
				$token = $is_ig ? 'user-token' : 'page-token';
				$this->assertSame( array(
					'auth_method'       => $method ?? 'facebook_login',
					'base_url'          => $base,
					'access_token'      => $token,
					'ig_user_id'        => '123',
					'messaging_node_id' => $node,
					'messaging_token'   => $token,
				), $auth->get_graph_context() );

				$this->assertNotWPError( InstagramPublishAbility::execute_publish( array( 'content' => 'Caption', 'image_urls' => array( 'https://example.com/photo.jpg' ) ) ) );
				$this->assertSame( $base . '/123/media', $requests[0][0] );
				$this->assertSame( $token, $requests[0][1]['body']['access_token'] );
				foreach ( $requests as $request ) {
					$this->assertStringStartsWith( $base . '/', $request[0] );
				}
				$requests = array();
				$this->assertNotWPError( ( new InstagramReadAbility() )->execute( array( 'action' => 'comments', 'media_id' => '18156940360540724' ) ) );
				$this->assertStringStartsWith( $base . '/18156940360540724/comments?', $requests[0][0] );
				parse_str( wp_parse_url( $requests[0][0], PHP_URL_QUERY ), $query );
				$this->assertSame( $token, $query['access_token'] );

				$this->assertNotWPError( ( new InstagramPrivateReplyAbility() )->execute( array( 'comment_id' => 'comment', 'comment_timestamp' => gmdate( 'c' ), 'message' => 'Private reply' ) ) );
				$this->assertNotWPError( ( new InstagramMessageSendAbility() )->execute( array( 'recipient_id' => 'fan', 'message' => 'DM' ) ) );
				foreach ( array( 1 => array( 'comment_id' => 'comment' ), 2 => array( 'id' => 'fan' ) ) as $index => $recipient ) {
					$this->assertSame( $base . '/' . $node . '/messages', $requests[ $index ][0] );
					$body = json_decode( $requests[ $index ][1]['body'], true );
					if ( $is_ig ) {
						$this->assertSame( 'Bearer ' . $token, $requests[ $index ][1]['headers']['Authorization'] );
						$this->assertArrayNotHasKey( 'access_token', $body );
					} else {
						$this->assertSame( $token, $body['access_token'] );
					}
					$this->assertSame( $recipient, $body['recipient'] );
				}
				$this->assertSame( ! $is_ig, isset( $body['messaging_type'] ) );
				if ( $is_ig ) {
					$result = ( new FetchInstagramAccountAbility() )->execute( array( 'username' => 'example' ) );
					$this->assertWPError( $result );
					$this->assertSame( 'instagram_business_discovery_unavailable', $result->get_error_code() );
					$this->assertCount( 3, $requests );
				}
			}
		} finally {
			remove_filter( 'datamachine_auth_providers', $providers, 99 );
			remove_filter( 'pre_http_request', $http, 10 );
			$auth->clear_account();
			AuthAbilities::clearCache();
		}
	}
}
