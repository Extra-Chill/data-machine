<?php
/**
 * Instagram webhook setup and live Graph status tests.
 *
 * @package DataMachineSocials\Tests\Unit
 */

namespace DataMachineSocials\Tests\Unit\Abilities\Instagram;

use DataMachine\Core\Database\Flows\Flows;
use DataMachineSocials\Abilities\Instagram\InstagramWebhookAbility;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\Webhooks\MetaWebhookAuthPreset;
use WP_UnitTestCase;

class InstagramWebhookAbilityTest extends WP_UnitTestCase {

	private array $requests  = array();
	private array $responses = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', array( $this, 'mock_graph' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'mock_graph' ), 10 );
		parent::tear_down();
	}

	public function mock_graph( $preempt, array $args, string $url ): array {
		$this->requests[] = array( $args['method'], $url, $args['headers']['Authorization'], $args['body'] );
		$this->assertNotEmpty( $this->responses, 'Unexpected Graph API request.' );
		return array_shift( $this->responses );
	}

	private function response( array $body, int $code = 200 ): array {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => wp_json_encode( $body ),
		);
	}

	private function ability( string $secret = 'app-secret', bool $has_page = true ): InstagramWebhookAbility {
		$flows = $this->createMock( Flows::class );
		$flows->method( 'get_flow' )->with( 42 )->willReturn(
			array(
				'scheduling_config' => array(
					'webhook_enabled'         => true,
					'webhook_auth_mode'       => 'hmac',
					'webhook_auth'            => MetaWebhookAuthPreset::template(),
					'webhook_secrets'         => array(
						array(
							'id'    => 'current',
							'value' => $secret,
						),
					),
					'webhook_challenge_token' => 'verify-token',
				),
			)
		);
		$provider = $this->createMock( InstagramAuth::class );
		$provider->method( 'get_config' )->willReturn( array(
			'app_id'     => '123',
			'app_secret' => 'app-secret',
		) );
		$provider->method( 'get_page_context' )->willReturn( $has_page ? array(
			'id'           => '456',
			'access_token' => 'page-token',
		) : new \WP_Error( InstagramAuth::PAGE_TOKEN_ERROR_CODE ) );
		return new class( $flows, $provider ) extends InstagramWebhookAbility {
			public function __construct( Flows $flows, private InstagramAuth $provider ) {
				parent::__construct( $flows );
			}

			protected function resolveProvider( string $platform, string $label, bool $require_authenticated = true, ?string $expected_class = null ): object {
				return $this->provider;
			}
		};
	}

	public function test_webhook_abilities_are_registered_and_require_an_operator(): void {
		$subscribe = wp_get_ability( 'datamachine/instagram-webhook-subscribe' );
		$status    = wp_get_ability( 'datamachine/instagram-webhook-status' );
		$this->assertInstanceOf( \WP_Ability::class, $subscribe );
		$this->assertInstanceOf( \WP_Ability::class, $status );
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			wp_set_current_user( 0 );
			$this->assertWPError( $subscribe->execute( array( 'flow_id' => 42 ) ) );
			$this->assertWPError( $status->execute() );
		}
		$this->assertEmpty( $this->requests );
	}

	public function test_subscribe_keeps_existing_fields_and_uses_distinct_tokens(): void {
		$url             = rest_url( 'datamachine/v1/trigger/42' );
		$this->responses = array(
			$this->response( array(
				'data' => array(
					array(
						'object'       => 'instagram',
						'callback_url' => $url,
						'fields'       => array( array( 'name' => 'messages' ) ),
					),
				),
			) ),
			$this->response( array(
				'data' => array(
					array(
						'id'                => '123',
						'subscribed_fields' => array( 'feed' ),
					),
					array(
						'id'                => 'other',
						'subscribed_fields' => array( 'mention' ),
					),
				),
			) ),
			$this->response( array( 'success' => true ) ),
			$this->response( array( 'success' => true ) ),
		);

		$result = $this->ability()->subscribe( array( 'flow_id' => 42 ) );
		$this->assertIsArray( $result );
		$this->assertSame( array( 'comments', 'messages' ), $result['fields'] );
		$graph = InstagramAuth::FB_API_URL;
		$this->assertSame(
			array(
				array( 'GET', "$graph/123/subscriptions", 'Bearer 123|app-secret', null ),
				array( 'GET', "$graph/456/subscribed_apps", 'Bearer page-token', null ),
				array( 'POST', "$graph/456/subscribed_apps", 'Bearer page-token', array( 'subscribed_fields' => 'messages,messaging_postbacks,message_reads,message_reactions,feed' ) ),
				array(
					'POST',
					"$graph/123/subscriptions",
					'Bearer 123|app-secret',
					array(
						'object'       => 'instagram',
						'callback_url' => $url,
						'fields'       => 'comments,messages',
						'verify_token' => 'verify-token',
					),
				),
			),
			$this->requests
		);
		$this->assertStringNotContainsString( 'verify-token', wp_json_encode( $result ) );
	}

	public function test_different_callback_is_not_overwritten_by_default(): void {
		$this->responses = array(
			$this->response( array(
				'data' => array(
					array(
						'object'       => 'instagram',
						'callback_url' => 'https://example.net/old',
					),
				),
			) ),
		);
		$result          = $this->ability()->subscribe( array( 'flow_id' => 42 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'instagram_webhook_callback_conflict', $result->get_error_code() );
		$this->assertCount( 1, $this->requests );
	}

	public function test_explicit_callback_move_keeps_all_instagram_fields(): void {
		$this->responses = array(
			$this->response( array(
				'data' => array(
					array(
						'object'       => 'instagram',
						'callback_url' => 'https://example.net/old',
						'fields'       => array( array( 'name' => 'mentions' ) ),
					),
				),
			) ),
			$this->response( array( 'data' => array() ) ),
			$this->response( array( 'success' => true ) ),
			$this->response( array( 'success' => true ) ),
		);
		$result          = $this->ability()->subscribe( array(
			'flow_id'          => 42,
			'fields'           => array( 'messages', 'comments' ),
			'replace_callback' => true,
		) );
		$this->assertIsArray( $result );
		$this->assertSame( 'messages,comments,mentions', $this->requests[3][3]['fields'] );
		$this->assertSame( rest_url( 'datamachine/v1/trigger/42' ), $this->requests[3][3]['callback_url'] );
	}

	public function test_wrong_trigger_secret_and_missing_page_do_not_call_graph(): void {
		$result = $this->ability( 'wrong-secret' )->subscribe( array( 'flow_id' => 42 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'instagram_webhook_trigger_required', $result->get_error_code() );
		$result = $this->ability( 'app-secret', false )->status();
		$this->assertWPError( $result );
		$this->assertSame( InstagramAuth::PAGE_TOKEN_ERROR_CODE, $result->get_error_code() );
		$this->assertEmpty( $this->requests );
	}

	public function test_status_reports_both_live_edges_without_raw_responses(): void {
		$this->responses = array(
			$this->response( array(
				'data' => array(
					array(
						'object'       => 'instagram',
						'fields'       => array( array( 'name' => 'comments' ) ),
						'verify_token' => 'hidden',
					),
				),
			) ),
			$this->response( array(
				'data'   => array(
					array(
						'id'                => 123,
						'subscribed_fields' => array( 'messages' ),
					),
				),
				'paging' => array( 'next' => 'hidden' ),
			) ),
		);
		$result          = $this->ability()->status();
		$this->assertIsArray( $result );
		$this->assertSame( array( 'comments' ), $result['app_subscriptions'][0]['fields'] );
		$this->assertSame( '123', $result['page_apps'][0]['id'] );
		$this->assertSame( array( 'messages' ), $result['page_apps'][0]['fields'] );
		$this->assertStringNotContainsString( 'hidden', wp_json_encode( $result ) );
		$this->assertSame( array( 'GET', 'GET' ), array_column( $this->requests, 0 ) );
	}

	public function test_app_handshake_failure_reports_partial_setup_without_echoing_graph_message(): void {
		$this->responses = array(
			$this->response( array( 'data' => array() ) ),
			$this->response( array( 'data' => array() ) ),
			$this->response( array( 'success' => true ) ),
			$this->response( array(
				'error' => array(
					'message' => 'Bad verify-token',
					'code'    => 100,
				),
			), 400 ),
		);
		$result          = $this->ability()->subscribe( array( 'flow_id' => 42 ) );
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'Page subscription succeeded', $result->get_error_message() );
		$this->assertStringContainsString( 'Graph code 100', $result->get_error_message() );
		$this->assertStringNotContainsString( 'verify-token', $result->get_error_message() );
	}
}
