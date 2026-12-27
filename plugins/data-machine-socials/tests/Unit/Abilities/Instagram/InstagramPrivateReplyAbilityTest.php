<?php
/**
 * InstagramPrivateReplyAbility tests.
 *
 * @package DataMachineSocials\Tests\Unit\Abilities\Instagram
 */

namespace DataMachineSocials\Tests\Unit\Abilities\Instagram;

use DataMachineSocials\Abilities\Instagram\InstagramPrivateReplyAbility;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use WP_UnitTestCase;

class InstagramPrivateReplyAbilityTest extends WP_UnitTestCase {

	private InstagramPrivateReplyAbility $ability;
	private InstagramAuth $auth;

	public function set_up(): void {
		parent::set_up();
		delete_site_option( 'datamachine_auth_data' );

		$this->auth = new InstagramAuth();

		\DataMachine\Abilities\AuthAbilities::clearCache();
		add_filter( 'datamachine_auth_providers', function ( $providers ) {
			$providers['instagram'] = $this->auth;
			return $providers;
		} );

		$this->ability = new InstagramPrivateReplyAbility();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'datamachine_auth_providers' );
		\DataMachine\Abilities\AuthAbilities::clearCache();
		delete_site_option( 'datamachine_auth_data' );
		parent::tear_down();
	}

	private function authenticate(): void {
		$this->auth->save_account( array(
			'access_token'      => 'ig_user_tok',
			'user_id'           => '12345',
			'username'          => 'example_account',
			'page_id'           => 'page_1',
			'page_access_token' => 'page_tok',
			'token_expires_at'  => time() + ( 30 * DAY_IN_SECONDS ),
		) );
	}

	public function test_sends_private_reply_addressed_to_comment(): void {
		$this->authenticate();
		$captured = array();
		$message  = "Love you <3 Tickets: https://venmo.com/x?note=a%20b&ref=ig\nThanks! 💜\n";

		add_filter( 'pre_http_request', function ( $preempt, $args, $url ) use ( &$captured ) {
			$captured = array(
				'url'  => $url,
				'body' => json_decode( $args['body'], true ),
			);

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( array( 'recipient_id' => 'igsid_9', 'message_id' => 'mid_1' ) ),
			);
		}, 10, 3 );

		$result = $this->ability->execute( array(
			'comment_id'        => 'comment_1',
			'message'           => $message,
			'comment_timestamp' => gmdate( 'c', time() - HOUR_IN_SECONDS ),
		) );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'mid_1', $result['data']['message_id'] );
		$this->assertStringContainsString( '/page_1/messages', $captured['url'] );
		$this->assertSame( array( 'comment_id' => 'comment_1' ), $captured['body']['recipient'] );
		$this->assertSame( $message, $captured['body']['message']['text'] );
		$this->assertSame( 'page_tok', $captured['body']['access_token'] );
		$this->assertArrayNotHasKey( 'id', $captured['body']['recipient'] );
	}

	public function test_rejects_comment_older_than_seven_days_without_calling_graph(): void {
		$this->authenticate();
		$calls = 0;
		add_filter( 'pre_http_request', function () use ( &$calls ) {
			++$calls;
			return array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
		} );

		$result = $this->ability->execute( array(
			'comment_id'        => 'comment_1',
			'message'           => 'Hi',
			'comment_timestamp' => time() - ( 8 * DAY_IN_SECONDS ),
		) );

		$this->assertWPError( $result );
		$this->assertSame( 'instagram_private_reply_window_closed', $result->get_error_code() );
		$this->assertStringContainsString( '7 days', $result->get_error_message() );
		$this->assertSame( 0, $calls );
	}

	public function test_rejects_multibyte_message_over_byte_limit_without_sending(): void {
		$this->authenticate();
		add_filter( 'pre_http_request', function () {
			$this->fail( 'An oversized message must not reach Graph.' );
		} );
		$result = $this->ability->execute( array(
			'comment_id'        => 'comment_1',
			'message'           => '<3 ' . str_repeat( '🥶', 250 ),
			'comment_timestamp' => time() - HOUR_IN_SECONDS,
		) );
		$this->assertWPError( $result );
		$this->assertSame( 'message_too_long', $result->get_error_code() );
	}

	public function test_window_boundary(): void {
		$now = 1_700_000_000;
		$this->assertTrue( InstagramPrivateReplyAbility::isWithinWindow( $now - ( 7 * DAY_IN_SECONDS ), $now ) );
		$this->assertFalse( InstagramPrivateReplyAbility::isWithinWindow( $now - ( 7 * DAY_IN_SECONDS ) - 1, $now ) );
	}

	public function test_looks_up_comment_timestamp_when_not_provided(): void {
		$this->authenticate();
		add_filter( 'pre_http_request', function ( $preempt, $args, $url ) {
			if ( str_contains( $url, '/comment_old?' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( array( 'id' => 'comment_old', 'timestamp' => gmdate( 'Y-m-d\TH:i:sO', time() - ( 10 * DAY_IN_SECONDS ) ) ) ),
				);
			}
			$this->fail( 'Expired comment must not be sent: ' . $url );
		}, 10, 3 );

		$result = $this->ability->execute( array(
			'comment_id' => 'comment_old',
			'message'    => 'Hi',
		) );

		$this->assertWPError( $result );
		$this->assertSame( 'instagram_private_reply_window_closed', $result->get_error_code() );
	}

	public function test_parse_timestamp_formats(): void {
		$this->assertSame( 1_700_000_000, InstagramPrivateReplyAbility::parseTimestamp( 1_700_000_000 ) );
		$this->assertSame( 1_700_000_000, InstagramPrivateReplyAbility::parseTimestamp( '1700000000' ) );
		$this->assertSame( 1_700_000_000, InstagramPrivateReplyAbility::parseTimestamp( 1_700_000_000_000 ) );
		$this->assertSame( 1_700_000_000, InstagramPrivateReplyAbility::parseTimestamp( '2023-11-14T22:13:20+0000' ) );
		$this->assertNull( InstagramPrivateReplyAbility::parseTimestamp( '' ) );
		$this->assertNull( InstagramPrivateReplyAbility::parseTimestamp( null ) );
	}

	public function test_requires_comment_id_and_message(): void {
		$this->authenticate();

		$this->assertSame( 'missing_param', $this->ability->execute( array( 'message' => 'Hi' ) )->get_error_code() );
		$this->assertSame( 'missing_param', $this->ability->execute( array( 'comment_id' => 'c' ) )->get_error_code() );
	}

	public function test_requires_page_token(): void {
		$this->auth->save_account( array(
			'access_token'     => 'ig_user_tok',
			'user_id'          => '12345',
			'token_expires_at' => time() + ( 30 * DAY_IN_SECONDS ),
		) );

		$result = $this->ability->execute( array(
			'comment_id'        => 'comment_1',
			'message'           => 'Hi',
			'comment_timestamp' => time(),
		) );

		$this->assertWPError( $result );
		$this->assertSame( InstagramAuth::PAGE_TOKEN_ERROR_CODE, $result->get_error_code() );
	}

	public function test_surfaces_graph_error(): void {
		$this->authenticate();
		add_filter( 'pre_http_request', function () {
			return array(
				'response' => array( 'code' => 400 ),
				'body'     => wp_json_encode( array( 'error' => array( 'message' => 'Comment already has a private reply.' ) ) ),
			);
		} );

		$result = $this->ability->execute( array(
			'comment_id'        => 'comment_1',
			'message'           => 'Hi',
			'comment_timestamp' => time(),
		) );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'already has a private reply', $result->get_error_message() );
	}
}
