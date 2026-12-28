<?php
/**
 * Pinterest OAuth scope contract.
 *
 * @package DataMachineSocials\Tests\Unit\Handlers\Pinterest
 */

namespace DataMachineSocials\Tests\Unit\Handlers\Pinterest;

use DataMachineSocials\Handlers\Pinterest\PinterestAuth;
use WP_UnitTestCase;

class PinterestAuthScopesTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_site_option( 'datamachine_auth_data' );
		parent::tear_down();
	}

	public function test_authorization_requests_the_scopes_pin_creation_needs(): void {
		$auth = $this->configured_auth();

		wp_parse_str( (string) wp_parse_url( $auth->get_authorization_url(), PHP_URL_QUERY ), $query );
		$scopes = explode( ',', $query['scope'] );

		$this->assertContains( 'boards:write', $scopes );
		$this->assertContains( 'pins:write', $scopes );
	}

	public function test_refresh_requests_only_the_granted_scopes(): void {
		$auth = $this->configured_auth();
		$auth->save_account(
			array(
				'access_token'  => 'old',
				'refresh_token' => 'refresh',
				'scope'         => 'boards:read pins:read pins:write',
			)
		);

		$body   = null;
		$filter = static function ( $response, $args ) use ( &$body ) {
			$body = $args['body'];
			return array(
				'headers'  => array(),
				'body'     => '{"access_token":"new","expires_in":3600}',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $filter, 10, 2 );

		$method = new \ReflectionMethod( $auth, 'do_refresh_token' );
		$result = $method->invoke( $auth, 'old' );

		remove_filter( 'pre_http_request', $filter, 10 );

		$this->assertIsArray( $result );
		wp_parse_str( is_array( $body ) ? http_build_query( $body ) : (string) $body, $sent );
		$this->assertSame( 'boards:read,pins:read,pins:write', $sent['scope'] );
	}

	private function configured_auth(): PinterestAuth {
		$auth = new PinterestAuth();
		$auth->save_config(
			array(
				'client_id'     => 'test-client',
				'client_secret' => 'test-secret',
			)
		);
		return $auth;
	}
}
