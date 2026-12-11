<?php
/**
 * InstagramUpdateAbility Tests
 *
 * @package DataMachineSocials\Tests\Unit\Abilities\Instagram
 */

namespace DataMachineSocials\Tests\Unit\Abilities\Instagram;

use DataMachine\Abilities\AuthAbilities;
use DataMachineSocials\Abilities\Instagram\InstagramUpdateAbility;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\RestApi;
use WP_UnitTestCase;

class InstagramUpdateAbilityTest extends WP_UnitTestCase {

	private const MEDIA_ID = '17891234567890';
	private const TOKEN = 'ig_test_tok';

	private InstagramUpdateAbility $ability;

	public function set_up(): void {
		parent::set_up();
		delete_site_option( 'datamachine_auth_data' );
		AuthAbilities::clearCache();

		$auth = new InstagramAuth();
		$auth->save_account(
			array(
				'access_token'     => self::TOKEN,
				'user_id'          => '12345',
				'username'         => 'extrachill',
				'token_expires_at' => time() + ( 30 * DAY_IN_SECONDS ),
			)
		);

		add_filter( 'datamachine_auth_providers', static function ( $providers ) use ( $auth ) {
			$providers['instagram'] = $auth;
			return $providers;
		} );

		$this->ability = new InstagramUpdateAbility();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'datamachine_auth_providers' );
		AuthAbilities::clearCache();
		delete_site_option( 'datamachine_auth_data' );
		parent::tear_down();
	}

	private function expect_no_http(): void {
		add_filter( 'pre_http_request', function () {
			$this->fail( 'Invalid input must not send an HTTP request.' );
		} );
	}

	private function expect_graph_request( string $method, array $body ): void {
		add_filter( 'pre_http_request', function ( $preempt, $args, $url ) use ( $method, $body ) {
			$this->assertSame( InstagramUpdateAbility::GRAPH_API_URL . '/' . self::MEDIA_ID, $url );
			$this->assertSame( $method, $args['method'] );
			$this->assertSame( array_merge( array( 'access_token' => self::TOKEN ), $body ), $args['body'] );

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( array( 'success' => true ) ),
			);
		}, 10, 3 );
	}

	public function test_unsupported_actions_do_not_send_http_requests(): void {
		$this->expect_no_http();

		foreach ( array( 'edit', 'archive', 'unknown' ) as $action ) {
			$result = $this->ability->execute(
				array(
					'action'   => $action,
					'media_id' => self::MEDIA_ID,
					'caption'  => 'Old caption edit input',
				)
			);

			$this->assertWPError( $result );
			$this->assertSame( 'unsupported_action', $result->get_error_code() );
			$this->assertSame( 400, $result->get_error_data()['status'] );
			if ( 'unknown' !== $action ) {
				$this->assertStringContainsString( 'cannot edit captions or archive published media', $result->get_error_message() );
				$this->assertStringContainsString( 'the only option is to delete it and republish', $result->get_error_message() );
			}
		}
	}

	public function test_comments_can_be_enabled(): void {
		$this->assert_comment_update( true );
	}

	public function test_comments_can_be_disabled(): void {
		$this->assert_comment_update( false );
	}

	private function assert_comment_update( bool $enabled ): void {
		$this->expect_graph_request( 'POST', array( 'comment_enabled' => $enabled ? 'true' : 'false' ) );

		$result = $this->ability->execute(
			array(
				'action'          => 'comments',
				'media_id'        => self::MEDIA_ID,
				'comment_enabled' => $enabled,
			)
		);

		$this->assertNotWPError( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( self::MEDIA_ID, $result['data']['media_id'] );
		$this->assertSame( $enabled, $result['data']['comment_enabled'] );
	}

	public function test_comments_require_a_boolean_before_sending_http(): void {
		$this->expect_no_http();
		$input = array(
			'action'   => 'comments',
			'media_id' => self::MEDIA_ID,
		);

		$missing = $this->ability->execute( $input );
		$this->assertWPError( $missing );
		$this->assertSame( 'missing_param', $missing->get_error_code() );
		$this->assertSame( 400, $missing->get_error_data()['status'] );

		$invalid = $this->ability->execute( $input + array( 'comment_enabled' => 'false' ) );
		$this->assertWPError( $invalid );
		$this->assertSame( 'invalid_param', $invalid->get_error_code() );
		$this->assertSame( 400, $invalid->get_error_data()['status'] );
	}

	public function test_delete_sends_delete_request(): void {
		$this->expect_graph_request( 'DELETE', array() );

		$result = $this->ability->execute(
			array(
				'action'   => 'delete',
				'media_id' => self::MEDIA_ID,
			)
		);

		$this->assertNotWPError( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( self::MEDIA_ID, $result['data']['media_id'] );
		$this->assertTrue( $result['data']['deleted'] );
	}

	public function test_registered_schema_only_advertises_supported_actions(): void {
		$ability = wp_get_ability( 'datamachine/instagram-update' );
		$this->assertInstanceOf( \WP_Ability::class, $ability );
		$properties = $ability->get_input_schema()['properties'];

		$this->assertSame( array( 'comments', 'delete' ), $properties['action']['enum'] );
		$this->assertSame( 'boolean', $properties['comment_enabled']['type'] );
		$this->assertArrayNotHasKey( 'caption', $properties );
	}

	public function test_rest_form_encoded_comment_enabled_is_normalized_to_boolean(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->expect_graph_request( 'POST', array( 'comment_enabled' => 'false' ) );

		$request = new \WP_REST_Request( 'POST', '/datamachine/v1/socials/instagram/update' );
		$request->set_body_params(
			array(
				'action'          => 'comments',
				'media_id'        => self::MEDIA_ID,
				'comment_enabled' => 'false',
			)
		);

		$response = RestApi::platform_update( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $data ) );
		$this->assertTrue( $data['success'] );
		$this->assertFalse( $data['data']['comment_enabled'] );
	}
}
