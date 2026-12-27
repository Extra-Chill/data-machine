<?php
/** Instagram Login OAuth and Meta privacy callback coverage. */

namespace DataMachineSocials\Tests\Unit\Handlers\Instagram;

use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\Handlers\Instagram\InstagramPrivacyCallbacks;
use WP_UnitTestCase;

class InstagramLoginTest extends WP_UnitTestCase {

	private InstagramAuth $auth;

	public function set_up(): void {
		parent::set_up();
		$this->auth = new InstagramAuth();
	}

	public function tear_down(): void {
		$this->auth->clear_proactive_refresh();
		delete_site_option( 'datamachine_auth_data' );
		parent::tear_down();
	}

	public function test_facebook_authorization_stays_the_default(): void {
		$this->auth->save_config( array( 'app_id' => 'facebook-id', 'app_secret' => 'facebook-secret' ) );
		$url = $this->auth->get_authorization_url();
		$this->assertStringStartsWith( 'https://www.facebook.com/v23.0/dialog/oauth?', $url );
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $params );
		$this->assertSame( 'facebook-id', $params['client_id'] );
		$this->assertSame( 'instagram_basic,instagram_content_publish,instagram_manage_insights,instagram_manage_messages,instagram_manage_comments,pages_read_engagement,pages_manage_metadata,pages_messaging', $params['scope'] );
	}

	public function test_instagram_connect_and_refresh(): void {
		$config = array(
			'auth_method'          => 'instagram_login',
			'app_id'               => 'facebook-id',
			'app_secret'           => 'facebook-secret',
			'instagram_app_id'     => 'instagram-id',
			'instagram_app_secret' => 'instagram-secret',
		);
		$this->auth->save_config( $config );
		$this->assertTrue( $this->auth->is_configured() );
		$this->assertStringNotContainsString( 'instagram-secret', wp_json_encode( get_site_option( 'datamachine_auth_data' ) ) );
		$url = $this->auth->get_authorization_url();
		$this->assertStringStartsWith( 'https://www.instagram.com/oauth/authorize?', $url );
		parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $params );
		$this->assertSame( 'instagram-id', $params['client_id'] );
		$this->assertSame( 'instagram_business_basic,instagram_business_content_publish,instagram_business_manage_comments,instagram_business_manage_messages,instagram_business_manage_insights', $params['scope'] );
		$this->assertSame( '0', $params['enable_fb_login'] );

		// Switching the preference mid-flow must not change the token exchange or refresh host.
		$this->auth->save_config( array_merge( $config, array( 'auth_method' => 'facebook_login' ) ) );
		$requests = array();
		$http = static function ( $pre, $args, $url ) use ( &$requests ) {
			$requests[] = array( $url, $args );
			$payload = match ( wp_parse_url( $url, PHP_URL_PATH ) ) {
				'/oauth/access_token'         => array( 'access_token' => 'short', 'user_id' => '123' ),
				'/access_token'               => array( 'access_token' => 'long', 'expires_in' => 60 * DAY_IN_SECONDS ),
				'/v23.0/me'                   => array( 'user_id' => '456', 'username' => 'example' ),
				'/v23.0/456/subscribed_apps'   => array( 'success' => false ),
				'/refresh_access_token'       => array( 'access_token' => 'refreshed', 'expires_in' => 60 * DAY_IN_SECONDS ),
				default                       => array(),
			};
			return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $payload ) );
		};
		$redirect = static function ( $location ) {
			throw new \RuntimeException( $location );
		};
		add_filter( 'pre_http_request', $http, 10, 3 );
		add_filter( 'wp_redirect', $redirect );
		$previous_get = $_GET;
		$_GET = array( 'code' => 'auth-code', 'state' => $params['state'] );
		try {
			try {
				$this->auth->handle_oauth_callback();
				$this->fail( 'Expected OAuth callback redirect.' );
			} catch ( \RuntimeException $e ) {
				$this->assertStringContainsString( 'auth_success=1', $e->getMessage() );
			}
			$this->assertCount( 4, $requests );
			$this->assertSame( 'https://api.instagram.com/oauth/access_token', $requests[0][0] );
			$this->assertSame( 'POST', $requests[0][1]['method'] );
			$this->assertSame( array(
				'client_id'     => 'instagram-id',
				'client_secret' => 'instagram-secret',
				'grant_type'    => 'authorization_code',
				'redirect_uri'  => $this->auth->get_callback_url(),
				'code'          => 'auth-code',
			), $requests[0][1]['body'] );
			$this->assertSame( 'https://graph.instagram.com/access_token?grant_type=ig_exchange_token&client_secret=instagram-secret&access_token=short', $requests[1][0] );
			$this->assertSame( 'GET', $requests[1][1]['method'] );
			$this->assertSame( 'https://graph.instagram.com/v23.0/456/subscribed_apps?subscribed_fields=comments,messages', $requests[3][0] );
			$this->assertSame( 'POST', $requests[3][1]['method'] );
			$account = $this->auth->get_account();
			$this->assertSame( 'instagram_login', $account['auth_method'] );
			$this->assertSame( '456', $account['user_id'] );
			$this->assertFalse( $account['subscribed'] );
			$this->assertArrayNotHasKey( 'page_id', $account );
			$this->assertNotFalse( wp_next_scheduled( $this->auth->get_cron_hook_name() ) );

			$this->auth->update_account( array( 'token_expires_at' => time() + 100 ) );
			$this->assertSame( 'refreshed', $this->auth->get_valid_access_token() );
			$this->assertSame( 'https://graph.instagram.com/refresh_access_token?grant_type=ig_refresh_token&access_token=long', $requests[4][0] );
			$this->assertSame( 'GET', $requests[4][1]['method'] );
		} finally {
			$_GET = $previous_get;
			remove_filter( 'pre_http_request', $http, 10 );
			remove_filter( 'wp_redirect', $redirect );
		}
	}

	public function test_signed_deletion_only_removes_the_matching_instagram_account(): void {
		$this->auth->save_config( array( 'instagram_app_secret' => 'ig-secret' ) );
		$account = array( 'auth_method' => 'instagram_login', 'user_id' => '456', 'login_user_id' => '123', 'access_token' => 'token' );
		$this->auth->save_site_account( $account );
		$encode = static fn ( string $bytes ) => rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
		$payload = $encode( wp_json_encode( array( 'algorithm' => 'HMAC-SHA256', 'user_id' => '123' ) ) );
		$signature = $encode( hash_hmac( 'sha256', $payload, 'ig-secret', true ) );
		$this->assertWPError( InstagramPrivacyCallbacks::process( $this->auth, 'delete_data', $signature . '.' . $payload . 'x' ) );
		$this->assertSame( '456', $this->auth->get_site_account()['user_id'] );

		$result = InstagramPrivacyCallbacks::process( $this->auth, 'delete_data', $signature . '.' . $payload );
		$this->assertNotWPError( $result );
		$this->assertNull( $this->auth->get_site_account() );
		$this->assertStringContainsString( 'instagram_action=deletion_status&code=' . $result['confirmation_code'], $result['url'] );
		$this->assertTrue( get_transient( 'dm_instagram_deletion_' . $result['confirmation_code'] ) );
		$this->auth->save_site_account( array_merge( $account, array( 'auth_method' => 'facebook_login' ) ) );
		$this->assertSame( array( 'success' => true ), InstagramPrivacyCallbacks::process( $this->auth, 'deauthorize', $signature . '.' . $payload ) );
		$this->assertSame( 'facebook_login', $this->auth->get_site_account()['auth_method'] );
	}
}
