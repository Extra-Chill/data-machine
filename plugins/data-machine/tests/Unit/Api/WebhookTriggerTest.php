<?php
/**
 * WebhookTrigger + WebhookTriggerAbility integration tests.
 *
 * Exercises the full end-to-end flow through the REST handler using the
 * template-based verifier. Includes:
 * - Bearer regression (unchanged from v1).
 * - HMAC via preset (core ships zero presets; we register one in test setup).
 * - HMAC via explicit template.
 * - Silent v1→v2 migration for legacy flows.
 * - Rotation lifecycle.
 * - Status never leaks secrets.
 *
 * @package DataMachine\Tests\Unit\Api
 */

namespace DataMachine\Tests\Unit\Api;

use DataMachine\Abilities\Flow\WebhookTriggerAbility;
use DataMachine\Api\WebhookTrigger;
use DataMachine\Core\Auth\CredentialCipher;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\EngineData;
use DataMachine\Core\Steps\SystemTask\SystemTaskStep;
use DataMachine\Core\Steps\WorkflowConfigFactory;
use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DataMachine\Engine\Tasks\TaskRegistry;
use WP_REST_Request;
use WP_UnitTestCase;

class WebhookTriggerTest extends WP_UnitTestCase {

	private int $flow_id;
	private WebhookTriggerAbility $ability;

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_site();

		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$pipeline      = wp_get_ability( 'datamachine/create-pipeline' )->execute( array( 'pipeline_name' => 'Test Pipeline' ) );
		$flow          = wp_get_ability( 'datamachine/create-flow' )->execute( array(
			'pipeline_id' => (int) $pipeline['pipeline_id'],
			'flow_name'   => 'Test Flow',
		) );
		$this->flow_id = (int) $flow['flow_id'];
		$this->ability = new WebhookTriggerAbility();
	}

	public function tear_down(): void {
		remove_all_filters( 'datamachine_webhook_auth_presets' );
		delete_transient( WebhookTrigger::rate_limit_transient_key( $this->flow_id ) );
		parent::tear_down();
	}

	/* =================================================================
	 * Ability surface
	 * =================================================================
	 */

	public function test_enable_defaults_to_bearer(): void {
		$result = $this->ability->executeEnable( array( 'flow_id' => $this->flow_id ) );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'bearer', $result['auth_mode'] );
		$this->assertNotEmpty( $result['token'] );
	}

	public function test_bearer_token_is_only_returned_on_creation_and_regeneration(): void {
		$input   = array( 'flow_id' => $this->flow_id );
		$created = $this->ability->executeEnable( $input );
		$this->assertTrue( $created['token_set'] );
		$this->assertNotEmpty( $created['token'] );

		$stored = $this->get_scheduling_config();
		$again  = $this->ability->executeEnable( $input );
		$this->assertTrue( $again['token_set'] );
		$this->assertArrayNotHasKey( 'token', $again );
		$this->assertStringContainsString( 'webhook-trigger-regenerate', $again['message'] );

		// Also exercise writing an enable update while reusing a stored token.
		$stored['webhook_enabled'] = false;
		$this->write_raw_schedule( $stored );
		$reenabled = $this->ability->executeEnable( $input );
		$this->assertTrue( $reenabled['token_set'] );
		$this->assertArrayNotHasKey( 'token', $reenabled );
		$this->assertSame( $stored['webhook_token'], $this->get_scheduling_config()['webhook_token'] );

		$rotated = $this->ability->executeRegenerate( $input );
		$this->assertTrue( $rotated['success'] );
		$this->assertNotSame( $created['token'], $rotated['token'] );
		$this->assert_is_unauthorized( WebhookTrigger::handle_trigger( $this->make_request( '', array( 'authorization' => 'Bearer ' . $created['token'] ) ) ) );
		$this->assert_not_unauthorized( WebhookTrigger::handle_trigger( $this->make_request( '', array( 'authorization' => 'Bearer ' . $rotated['token'] ) ) ) );
	}

	public function test_enable_hmac_requires_preset_or_template(): void {
		$result = $this->ability->executeEnable( array(
			'flow_id'   => $this->flow_id,
			'auth_mode' => 'hmac',
		) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'webhook_template_required', $result->get_error_code() );
		$this->assertStringContainsString( 'preset', $result->get_error_message() );
	}

	public function test_enable_hmac_with_unknown_preset_errors(): void {
		$result = $this->ability->executeEnable( array(
			'flow_id' => $this->flow_id,
			'preset'  => 'does-not-exist',
		) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_webhook_preset', $result->get_error_code() );
		$this->assertStringContainsString( 'Unknown preset', $result->get_error_message() );
	}

	public function test_enable_hmac_with_preset_generates_secret(): void {
		$this->register_example_preset();
		$result = $this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'preset'          => 'example',
			'generate_secret' => true,
		) );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'hmac', $result['auth_mode'] );
		$this->assertNotEmpty( $result['secret'] );

		// The stored config carries the full resolved template (no preset name leaks in).
		$config = $this->get_scheduling_config();
		$this->assertSame( 'hmac', $config['webhook_auth_mode'] );
		$this->assertSame( '{body}', $config['webhook_auth']['signed_template'] );
		$this->assertArrayNotHasKey( 'webhook_auth_preset', $config, 'preset name must not leak into stored config' );
	}

	public function test_enable_hmac_with_explicit_template(): void {
		$template = array(
			'mode'             => 'hmac',
			'algo'             => 'sha256',
			'signed_template'  => '{body}',
			'signature_source' => array(
				'header'   => 'X-Sig',
				'extract'  => array( 'kind' => 'raw' ),
				'encoding' => 'hex',
			),
		);
		$result = $this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'template'        => $template,
			'generate_secret' => true,
		) );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 'hmac', $result['auth_mode'] );
	}

	public function test_enable_hmac_template_overrides_deep_merge(): void {
		$this->register_example_preset();
		$result = $this->ability->executeEnable( array(
			'flow_id'            => $this->flow_id,
			'preset'             => 'example',
			'generate_secret'    => true,
			'template_overrides' => array(
				'tolerance_seconds' => 60,
			),
		) );
		$this->assertTrue( $result['success'] );
		$config = $this->get_scheduling_config();
		$this->assertSame( 60, $config['webhook_auth']['tolerance_seconds'] );
	}

	public function test_status_never_returns_secret_values(): void {
		$this->register_example_preset();
		$this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'preset'          => 'example',
			'generate_secret' => true,
		) );
		$status = $this->ability->executeStatus( array( 'flow_id' => $this->flow_id ) );

		$this->assertTrue( $status['success'] );
		$this->assertSame( 'hmac', $status['auth_mode'] );
		$this->assertArrayHasKey( 'template', $status );
		$this->assertArrayHasKey( 'secret_ids', $status );
		$this->assertArrayNotHasKey( 'secret', $status );
		$this->assertArrayNotHasKey( 'webhook_secret', $status );

		$encoded = wp_json_encode( $status );
		$this->assertStringNotContainsString( '"value"', $encoded );
	}

	public function test_set_secret_rejects_flow_without_template(): void {
		// Enable in bearer mode so there's no HMAC template yet.
		$this->ability->executeEnable( array( 'flow_id' => $this->flow_id ) );

		$result = $this->ability->executeSetSecret( array(
			'flow_id'  => $this->flow_id,
			'generate' => true,
		) );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'webhook_template_required', $result->get_error_code() );
		$this->assertStringContainsString( 'template', $result->get_error_message() );
	}

	public function test_rotate_keeps_previous_secret_verifying(): void {
		$this->register_example_preset();
		$enable     = $this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'preset'          => 'example',
			'generate_secret' => true,
		) );
		$old_secret = $enable['secret'];

		$rotated = $this->ability->executeRotateSecret( array(
			'flow_id'              => $this->flow_id,
			'generate'             => true,
			'previous_ttl_seconds' => 3600,
		) );
		$this->assertTrue( $rotated['success'] );

		// A request signed with the OLD secret still verifies during the grace window.
		$body = '{"x":1}';
		$sig  = 'sha256=' . hash_hmac( 'sha256', $body, $old_secret );
		$res  = WebhookTrigger::handle_trigger( $this->make_request( $body, array( 'x-hub-signature-256' => $sig ) ) );
		$this->assert_not_unauthorized( $res );

		// And one signed with the NEW secret also verifies.
		$new_sig = 'sha256=' . hash_hmac( 'sha256', $body, $rotated['new_secret'] );
		$res     = WebhookTrigger::handle_trigger( $this->make_request( $body, array( 'x-hub-signature-256' => $new_sig ) ) );
		$this->assert_not_unauthorized( $res );
	}

	public function test_forget_previous_immediately_invalidates(): void {
		$this->register_example_preset();
		$enable     = $this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'preset'          => 'example',
			'generate_secret' => true,
		) );
		$old_secret = $enable['secret'];

		$this->ability->executeRotateSecret( array(
			'flow_id'              => $this->flow_id,
			'generate'             => true,
			'previous_ttl_seconds' => 3600,
		) );

		$this->ability->executeForgetSecret( array(
			'flow_id'   => $this->flow_id,
			'secret_id' => 'previous',
		) );

		$body = '{"x":1}';
		$sig  = 'sha256=' . hash_hmac( 'sha256', $body, $old_secret );
		$res  = WebhookTrigger::handle_trigger( $this->make_request( $body, array( 'x-hub-signature-256' => $sig ) ) );
		$this->assert_is_unauthorized( $res );
	}

	/* =================================================================
	 * REST handler — end to end
	 * =================================================================
	 */

	public function test_bearer_flow_still_works(): void {
		$enable = $this->ability->executeEnable( array( 'flow_id' => $this->flow_id ) );
		$token  = $enable['token'];

		$res = WebhookTrigger::handle_trigger( $this->make_request( '', array( 'authorization' => 'Bearer ' . $token ) ) );
		$this->assert_not_unauthorized( $res );
	}

	public function test_webhook_does_not_run_a_paused_flow_or_one_whose_owner_left(): void {
		$flows = new Flows();
		$owner = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$flows->update_flow( $this->flow_id, array( 'user_id' => $owner, 'agent_id' => null, 'scheduling_config' => array( 'interval' => 'manual', 'enabled' => false ) ) );
		// Imported this way, it takes calls once its webhook is on.
		$token = $this->ability->executeEnable( array( 'flow_id' => $this->flow_id ) )['token'];
		$call  = fn() => WebhookTrigger::handle_trigger( $this->make_request( '', array( 'authorization' => 'Bearer ' . $token ) ) )->get_error_code();
		$set   = fn( string $change ) => wp_get_ability( "datamachine/{$change}-flow" )->execute( array( 'flow_id' => $this->flow_id ) );

		$this->assertSame( 'no_first_step', $call() );
		$set( 'pause' );
		$this->assertSame( 'flow_paused', $call() );
		$set( 'resume' );
		$this->assertSame( 'no_first_step', $call() );

		is_multisite() ? remove_user_from_blog( $owner, get_current_blog_id() ) : self::delete_user( $owner );
		$this->assertSame( 'flow_owner_left', $call() );
		$set( 'resume' );
		$this->assertSame( 'no_first_step', $call() );
	}

	public function test_bearer_wrong_token_returns_401(): void {
		$this->ability->executeEnable( array( 'flow_id' => $this->flow_id ) );
		$res = WebhookTrigger::handle_trigger( $this->make_request( '', array( 'authorization' => 'Bearer ' . str_repeat( 'a', 64 ) ) ) );
		$this->assert_is_unauthorized( $res );
	}

	public function test_native_run_flow_error_preserves_code_status_and_retry_metadata(): void {
		$enable   = $this->ability->executeEnable( array( 'flow_id' => $this->flow_id ) );
		$registry = \WP_Abilities_Registry::get_instance();
		$property = ( new \ReflectionClass( $registry ) )->getProperty( 'registered_abilities' );
		$abilities = $property->getValue( $registry );
		$original  = $abilities['datamachine/run-flow'];
		$abilities['datamachine/run-flow'] = new class() extends \WP_Ability {
			public function __construct() {}
			public function execute( $input = null ) {
				unset( $input );
				return new \WP_Error(
					'run_flow_busy',
					'Run flow is temporarily unavailable.',
					array(
						'status'        => 503,
						'retryable'     => true,
						'enqueue_state' => 'capacity_wait',
					)
				);
			}
		};
		$property->setValue( $registry, $abilities );

		try {
			$result = WebhookTrigger::handle_trigger( $this->make_request( '', array( 'authorization' => 'Bearer ' . $enable['token'] ) ) );
		} finally {
			$abilities['datamachine/run-flow'] = $original;
			$property->setValue( $registry, $abilities );
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'run_flow_busy', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertTrue( $result->get_error_data()['retryable'] );
		$this->assertSame( 'capacity_wait', $result->get_error_data()['enqueue_state'] );
	}

	public function test_hmac_valid_signature_passes(): void {
		$this->register_example_preset();
		$enable = $this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'preset'          => 'example',
			'generate_secret' => true,
		) );
		$secret = $enable['secret'];

		$body = '{"action":"opened"}';
		$sig  = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
		$res  = WebhookTrigger::handle_trigger( $this->make_request( $body, array( 'x-hub-signature-256' => $sig ) ) );
		$this->assert_not_unauthorized( $res );
	}

	public function test_hmac_invalid_signature_returns_401(): void {
		$this->register_example_preset();
		$this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'preset'          => 'example',
			'generate_secret' => true,
		) );
		$res = WebhookTrigger::handle_trigger( $this->make_request(
			'{"x":1}',
			array( 'x-hub-signature-256' => 'sha256=' . str_repeat( '0', 64 ) )
		) );
		$this->assert_is_unauthorized( $res );
	}

	public function test_hmac_missing_signature_header_returns_401(): void {
		$this->register_example_preset();
		$this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'preset'          => 'example',
			'generate_secret' => true,
		) );
		$res = WebhookTrigger::handle_trigger( $this->make_request( '{"x":1}', array() ) );
		$this->assert_is_unauthorized( $res );
	}

	public function test_hmac_without_template_returns_401_not_github_default(): void {
		// Simulate a flow that claims HMAC mode but has no template — should
		// NOT silently fall back to GitHub-style defaults; should cleanly 401.
		$db     = new Flows();
		$config = array(
			'webhook_enabled'   => true,
			'webhook_auth_mode' => 'hmac',
			'webhook_secrets'   => array( array( 'id' => 'current', 'value' => 'x' ) ),
		);
		$db->update_flow( $this->flow_id, array( 'scheduling_config' => $config ) );

		$body = '{"x":1}';
		$sig  = 'sha256=' . hash_hmac( 'sha256', $body, 'x' );
		$res  = WebhookTrigger::handle_trigger( $this->make_request( $body, array( 'x-hub-signature-256' => $sig ) ) );
		$this->assert_is_unauthorized( $res );
	}

	/* =================================================================
	 * GET subscription-verification handshake (challenge echo)
	 * =================================================================
	 */

	public function test_challenge_route_registers_get_and_post(): void {
		$routes = rest_get_server()->get_routes();
		$route  = '/datamachine/v1/trigger/(?P<flow_id>\d+)';
		$this->assertArrayHasKey( $route, $routes );
		$methods = array();
		foreach ( $routes[ $route ] as $handler ) {
			$methods = array_merge( $methods, array_keys( $handler['methods'] ) );
		}
		$this->assertContains( 'GET', $methods );
		$this->assertContains( 'POST', $methods );
	}

	public function test_challenge_success_echoes_raw_value(): void {
		$this->enable_challenge_flow( 'verify-me' );
		$request  = $this->make_challenge_request( array(
			'challenge_mode'         => 'subscribe',
			'challenge_verify_token' => 'verify-me',
			'challenge_value'        => '1158201444',
		) );
		$response = WebhookTrigger::handle_challenge( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '1158201444', $response->get_data() );
		$this->assertStringStartsWith( 'text/plain', $response->get_headers()['Content-Type'] );

		// The scoped rest_pre_serve_request filter emits the raw body (no JSON quotes).
		ob_start();
		$served = apply_filters( 'rest_pre_serve_request', false, $response, $request, rest_get_server() );
		$body   = ob_get_clean();
		$this->assertTrue( $served );
		$this->assertSame( '1158201444', $body );

		// One-shot: the filter does not leak into other requests.
		$other = new WP_REST_Request( 'GET', '/datamachine/v1/trigger/' . $this->flow_id );
		ob_start();
		$served = apply_filters( 'rest_pre_serve_request', false, $response, $other, rest_get_server() );
		$body   = ob_get_clean();
		$this->assertFalse( $served );
		$this->assertSame( '', $body );
	}

	public function test_challenge_full_dispatch_serves_plain_text(): void {
		$this->enable_challenge_flow( 'verify-me' );
		$request = $this->make_challenge_request( array(
			'challenge.mode'         => 'subscribe',
			'challenge.verify_token' => 'verify-me',
			'challenge.value'        => 'abc123',
		) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'abc123', $response->get_data() );
	}

	public function test_challenge_accepts_dotted_param_names(): void {
		$this->enable_challenge_flow( 'verify-me' );
		$response = WebhookTrigger::handle_challenge( $this->make_challenge_request( array(
			'challenge.mode'         => 'subscribe',
			'challenge.verify_token' => 'verify-me',
			'challenge.value'        => 'dotted',
		) ) );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 'dotted', $response->get_data() );
	}

	public function test_challenge_accepts_underscored_param_names(): void {
		$this->enable_challenge_flow( 'verify-me' );
		$response = WebhookTrigger::handle_challenge( $this->make_challenge_request( array(
			'challenge_mode'         => 'subscribe',
			'challenge_verify_token' => 'verify-me',
			'challenge_value'        => 'underscored',
		) ) );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 'underscored', $response->get_data() );
	}

	public function test_challenge_wrong_token_returns_403(): void {
		$this->enable_challenge_flow( 'verify-me' );
		$response = WebhookTrigger::handle_challenge( $this->make_challenge_request( array(
			'challenge_mode'         => 'subscribe',
			'challenge_verify_token' => 'wrong',
			'challenge_value'        => 'x',
		) ) );
		$this->assert_status( 403, $response );
	}

	public function test_challenge_wrong_mode_returns_403(): void {
		$this->enable_challenge_flow( 'verify-me' );
		$response = WebhookTrigger::handle_challenge( $this->make_challenge_request( array(
			'challenge_mode'         => 'unsubscribe',
			'challenge_verify_token' => 'verify-me',
			'challenge_value'        => 'x',
		) ) );
		$this->assert_status( 403, $response );
	}

	public function test_challenge_rejects_oversized_or_control_char_value(): void {
		$this->enable_challenge_flow( 'verify-me' );
		foreach ( array( str_repeat( 'a', WebhookTrigger::MAX_CHALLENGE_LENGTH + 1 ), "a\nb", '' ) as $value ) {
			$response = WebhookTrigger::handle_challenge( $this->make_challenge_request( array(
				'challenge_mode'         => 'subscribe',
				'challenge_verify_token' => 'verify-me',
				'challenge_value'        => $value,
			) ) );
			$this->assert_status( 403, $response );
		}
	}

	public function test_challenge_missing_token_returns_403(): void {
		// Params configured via preset, but no verify token stored.
		$this->register_challenge_preset();
		$this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'preset'          => 'example-challenge',
			'generate_secret' => true,
		) );
		$response = WebhookTrigger::handle_challenge( $this->make_challenge_request( array(
			'challenge_mode'         => 'subscribe',
			'challenge_verify_token' => '',
			'challenge_value'        => 'x',
		) ) );
		$this->assert_status( 403, $response );
	}

	public function test_challenge_missing_config_returns_403(): void {
		// Token stored, but the template has no challenge block.
		$this->register_example_preset();
		$this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'preset'          => 'example',
			'generate_secret' => true,
			'challenge_token' => 'verify-me',
		) );
		$response = WebhookTrigger::handle_challenge( $this->make_challenge_request( array(
			'challenge_mode'         => 'subscribe',
			'challenge_verify_token' => 'verify-me',
			'challenge_value'        => 'x',
		) ) );
		$this->assert_status( 403, $response );
	}

	public function test_challenge_disabled_flow_returns_401(): void {
		$response = WebhookTrigger::handle_challenge( $this->make_challenge_request( array() ) );
		$this->assert_status( 401, $response );
	}

	public function test_challenge_unknown_flow_returns_401(): void {
		$request = new WP_REST_Request( 'GET', '/datamachine/v1/trigger/999999' );
		$request->set_param( 'flow_id', 999999 );
		$this->assert_status( 401, WebhookTrigger::handle_challenge( $request ) );
	}

	public function test_challenge_never_runs_flow(): void {
		$this->enable_challenge_flow( 'verify-me' );
		$registry  = \WP_Abilities_Registry::get_instance();
		$property  = ( new \ReflectionClass( $registry ) )->getProperty( 'registered_abilities' );
		$abilities = $property->getValue( $registry );
		$original  = $abilities['datamachine/run-flow'];
		$spy       = new class() extends \WP_Ability {
			public bool $ran = false;
			public function __construct() {}
			public function execute( $input = null ) {
				unset( $input );
				$this->ran = true;
				return array( 'success' => true );
			}
		};
		$abilities['datamachine/run-flow'] = $spy;
		$property->setValue( $registry, $abilities );

		try {
			$response = WebhookTrigger::handle_challenge( $this->make_challenge_request( array(
				'challenge_mode'         => 'subscribe',
				'challenge_verify_token' => 'verify-me',
				'challenge_value'        => 'x',
			) ) );
		} finally {
			$abilities['datamachine/run-flow'] = $original;
			$property->setValue( $registry, $abilities );
		}
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$ran = $spy->ran;
		$this->assertFalse( $ran );
		$this->assertFalse( (bool) get_transient( WebhookTrigger::rate_limit_transient_key( $this->flow_id ) ) );
	}

	public function test_preset_challenge_config_survives_enable_and_resolve(): void {
		$this->enable_challenge_flow( 'verify-me' );
		$config = $this->get_scheduling_config();
		$this->assertSame( 'challenge.mode', $config['webhook_auth']['challenge']['mode_param'] );
		$this->assertStringStartsWith( CredentialCipher::ENCRYPTION_PREFIX, $config['webhook_challenge_token'] );
		$this->assertStringNotContainsString( 'verify-me', wp_json_encode( $config ) );

		$resolved = \DataMachine\Api\WebhookAuthResolver::resolve( $config );
		$this->assertSame( 'verify-me', $resolved['challenge']['verify_token'] );
		$this->assertSame( 'challenge.value', $resolved['challenge']['challenge_param'] );
	}

	public function test_challenge_token_redacted_in_enable_and_status(): void {
		$enable = $this->enable_challenge_flow( 'super-secret-verify' );
		$this->assertStringNotContainsString( 'super-secret-verify', (string) wp_json_encode( $enable ) );
		$this->assertTrue( $enable['challenge']['enabled'] );

		$status = $this->ability->executeStatus( array( 'flow_id' => $this->flow_id ) );
		$this->assertStringNotContainsString( 'super-secret-verify', (string) wp_json_encode( $status ) );
		$this->assertTrue( $status['challenge']['token_set'] );
		$this->assertTrue( $status['challenge']['configured'] );
	}

	public function test_challenge_token_can_be_set_later_and_cleared(): void {
		$this->register_challenge_preset();
		$this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'preset'          => 'example-challenge',
			'generate_secret' => true,
		) );
		$secrets_before = $this->get_scheduling_config()['webhook_secrets'];

		// Re-enable with only a token: not short-circuited, template + secrets kept.
		$set = $this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'challenge_token' => 'later',
		) );
		$this->assertTrue( $set['success'] );
		$config = $this->get_scheduling_config();
		$this->assertStringStartsWith( CredentialCipher::ENCRYPTION_PREFIX, $config['webhook_challenge_token'] );
		$this->assertSame( $secrets_before, $config['webhook_secrets'] );

		$cleared = $this->ability->executeEnable( array(
			'flow_id'               => $this->flow_id,
			'clear_challenge_token' => true,
		) );
		$this->assertTrue( $cleared['success'] );
		$this->assertFalse( $cleared['challenge']['token_set'] );
		$this->assertArrayNotHasKey( 'webhook_challenge_token', $this->get_scheduling_config() );

		$both = $this->ability->executeEnable( array(
			'flow_id'               => $this->flow_id,
			'challenge_token'       => 'x',
			'clear_challenge_token' => true,
		) );
		$this->assertWPError( $both );
		$this->assertSame( 'invalid_webhook_challenge', $both->get_error_code() );
		$this->assertSame( 400, $both->get_error_data()['status'] );
	}

	public function test_disable_removes_challenge_token(): void {
		$this->enable_challenge_flow( 'verify-me' );
		$this->ability->executeDisable( array( 'flow_id' => $this->flow_id ) );
		$this->assertArrayNotHasKey( 'webhook_challenge_token', $this->get_scheduling_config() );
	}

	public function test_post_unaffected_by_challenge_config(): void {
		$enable = $this->enable_challenge_flow( 'verify-me' );
		$secret = $enable['secret'];

		// Valid signed POST still passes auth.
		$body = '{"x":1}';
		$sig  = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
		$res  = WebhookTrigger::handle_trigger( $this->make_request( $body, array( 'x-signature' => $sig ) ) );
		$this->assert_not_unauthorized( $res );

		// A POST carrying a valid handshake query but no signature is still rejected.
		$request = $this->make_request( $body, array() );
		$request->set_query_params( array(
			'challenge_mode'         => 'subscribe',
			'challenge_verify_token' => 'verify-me',
			'challenge_value'        => 'x',
		) );
		$this->assert_is_unauthorized( WebhookTrigger::handle_trigger( $request ) );
	}

	/* =================================================================
	 * Safe headers — pattern-based deny-list, no provider names
	 * =================================================================
	 */

	public function test_safe_headers_strip_known_sensitive_patterns(): void {
		$this->ability->executeEnable( array( 'flow_id' => $this->flow_id ) );
		// Bearer flow — get safe headers to verify the deny-list is pattern based.
		$request = new WP_REST_Request( 'POST', '/datamachine/v1/trigger/' . $this->flow_id );
		$request->set_param( 'flow_id', $this->flow_id );
		$request->set_header( 'authorization', 'Bearer x' );
		$request->set_header( 'cookie', 'session=abc' );
		$request->set_header( 'x-my-secret', 'hush' );
		$request->set_header( 'x-random-signature', 'hush' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'x-github-event', 'push' );
		// Set the body so that the v2 path runs through the handler.
		$request->set_body( '' );

		$reflect = new \ReflectionClass( WebhookTrigger::class );
		$method  = $reflect->getMethod( 'get_safe_headers' );
		$method->setAccessible( true );
		$out = $method->invoke( null, $request );

		// Sensitive headers: filtered out.
		$this->assertArrayNotHasKey( 'authorization', $out );
		$this->assertArrayNotHasKey( 'cookie', $out );
		$this->assertArrayNotHasKey( 'x-my-secret', $out );
		$this->assertArrayNotHasKey( 'x-random-signature', $out );

		// Non-sensitive headers: kept. Provider-specific names like x-github-event
		// are kept because they don't match the deny pattern — not because we
		// hardcoded their names anywhere.
		$this->assertArrayHasKey( 'content-type', $out );
		$this->assertArrayHasKey( 'x-github-event', $out );
	}

	/* =================================================================
	 * Helpers
	 * =================================================================
	 */

	/**
	 * Register an example preset used by multiple tests. The preset is named
	 * `example` — deliberately generic — because DM core doesn't know about
	 * any particular provider.
	 */
	private function register_example_preset(): void {
		add_filter( 'datamachine_webhook_auth_presets', function ( $p ) {
			$p['example'] = array(
				'mode'             => 'hmac',
				'algo'             => 'sha256',
				'signed_template'  => '{body}',
				'signature_source' => array(
					'header'   => 'X-Hub-Signature-256',
					'extract'  => array( 'kind' => 'prefix', 'key' => 'sha256=' ),
					'encoding' => 'hex',
				),
				'tolerance_seconds' => 300,
			);
			return $p;
		} );
	}

	/**
	 * Preset that ships HMAC + handshake param names (never the token).
	 * Neutral names only — core knows no providers.
	 */
	private function register_challenge_preset(): void {
		add_filter( 'datamachine_webhook_auth_presets', function ( $p ) {
			$p['example-challenge'] = array(
				'mode'             => 'hmac',
				'algo'             => 'sha256',
				'signed_template'  => '{body}',
				'signature_source' => array(
					'header'   => 'X-Signature',
					'extract'  => array( 'kind' => 'prefix', 'key' => 'sha256=' ),
					'encoding' => 'hex',
				),
				'challenge'        => array(
					'mode_param'      => 'challenge.mode',
					'mode_value'      => 'subscribe',
					'token_param'     => 'challenge.verify_token',
					'challenge_param' => 'challenge.value',
				),
			);
			return $p;
		} );
	}

	private function enable_challenge_flow( string $token ): array {
		$this->register_challenge_preset();
		$result = $this->ability->executeEnable( array(
			'flow_id'         => $this->flow_id,
			'preset'          => 'example-challenge',
			'generate_secret' => true,
			'challenge_token' => $token,
		) );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		return $result;
	}

	private function make_challenge_request( array $query ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', '/datamachine/v1/trigger/' . $this->flow_id );
		$request->set_url_params( array( 'flow_id' => $this->flow_id ) );
		$request->set_param( 'flow_id', $this->flow_id );
		$request->set_query_params( $query );
		return $request;
	}

	private function assert_status( int $status, $response ): void {
		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( $status, $response->get_error_data()['status'] );
	}

	private function make_request( string $body, array $headers ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/datamachine/v1/trigger/' . $this->flow_id );
		$request->set_url_params( array( 'flow_id' => $this->flow_id ) );
		$request->set_param( 'flow_id', $this->flow_id );
		$request->set_header( 'content-type', 'application/json' );
		foreach ( $headers as $k => $v ) {
			$request->set_header( $k, $v );
		}
		$request->set_body( $body );
		return $request;
	}

	public function test_encrypted_and_legacy_credentials_verify_and_corrupted_values_fail_closed(): void {
		$this->enable_challenge_flow( 'fake-verify-token' );
		$set = $this->ability->executeSetSecret( array(
			'flow_id' => $this->flow_id,
			'secret'  => 'fake-old-app-secret',
		) );
		$this->assertTrue( $set['success'] );
		$this->assertStringNotContainsString( 'fake-old-app-secret', wp_json_encode( $this->get_scheduling_config() ) );
		$rotate = $this->ability->executeRotateSecret( array(
			'flow_id' => $this->flow_id,
			'secret'  => 'fake-new-app-secret',
		) );
		$this->assertTrue( $rotate['success'] );
		$config = $this->get_scheduling_config();
		foreach ( $config['webhook_secrets'] as $entry ) {
			$this->assertStringStartsWith( CredentialCipher::ENCRYPTION_PREFIX, $entry['value'] );
		}
		$this->assertStringNotContainsString( 'fake-new-app-secret', wp_json_encode( $config ) );

		$body      = '{"event":"fixture"}';
		$request   = $this->make_request( $body, array( 'x-signature' => 'sha256=' . hash_hmac( 'sha256', $body, 'fake-new-app-secret' ) ) );
		$challenge = $this->make_challenge_request( array(
			'challenge_mode'         => 'subscribe',
			'challenge_verify_token' => 'fake-verify-token',
			'challenge_value'        => 'fake-challenge',
		) );
		$this->round_trip_flow_read();
		$this->assertSame( $config, $this->get_scheduling_config() );
		$this->assert_not_unauthorized( WebhookTrigger::handle_trigger( $request ) );
		$this->assertInstanceOf( \WP_REST_Response::class, WebhookTrigger::handle_challenge( $challenge ) );

		$config['webhook_secrets']         = array(
			array(
				'id'    => 'current',
				'value' => 'fake-new-app-secret',
			),
		);
		$config['webhook_challenge_token'] = 'fake-verify-token';
		$this->write_raw_schedule( $config );
		$this->round_trip_flow_read();
		$this->assertSame( $config, $this->get_scheduling_config() );
		$this->assert_not_unauthorized( WebhookTrigger::handle_trigger( $request ) );
		$this->assertInstanceOf( \WP_REST_Response::class, WebhookTrigger::handle_challenge( $challenge ) );

		$broken                                = CredentialCipher::ENCRYPTION_PREFIX . 'fake-corrupt-envelope';
		$config['webhook_secrets'][0]['value'] = $broken;
		$config['webhook_challenge_token']     = $broken;
		$this->write_raw_schedule( $config );
		$this->assert_is_unauthorized( WebhookTrigger::handle_trigger( $request ) );
		$this->assert_status( 403, WebhookTrigger::handle_challenge( $challenge ) );

		$token  = str_repeat( 'a', 64 );
		$bearer = $this->make_request( $body, array( 'authorization' => 'Bearer ' . $token ) );
		$config = array(
			'webhook_enabled' => true,
			'webhook_token'   => $token,
			'interval'        => 'manual',
		);
		$this->write_raw_schedule( $config );
		$this->round_trip_flow_read();
		$this->assertSame( $config, $this->get_scheduling_config() );
		$this->assert_not_unauthorized( WebhookTrigger::handle_trigger( $bearer ) );
		$config['webhook_token'] = $broken;
		$this->write_raw_schedule( $config );
		$this->assert_is_unauthorized( WebhookTrigger::handle_trigger( $bearer ) );
	}

	private function round_trip_flow_read(): void {
		$read   = wp_get_ability( 'datamachine/get-flows' )->execute( array( 'flow_id' => $this->flow_id ) );
		$result = wp_get_ability( 'datamachine/update-flow' )->execute(
			array(
				'flow_id'           => $this->flow_id,
				'scheduling_config' => $read['flows'][0]['scheduling_config'],
			)
		);
		$this->assertTrue( $result['success'] );
	}

	public function test_webhook_runs_and_system_task_children_omit_credentials(): void {
		global $wpdb;

		$task     = new class() extends SystemTask {
			public function getTaskType(): string {
				return 'webhook_snapshot_fixture';
			}

			public function requiresAgentContext(): bool {
				return false;
			}

			public function needsPipelineContext(): bool {
				return true;
			}

			public function executeTask( int $jobId, array $params ): void {
				$this->completeJob( $jobId, array() );
			}
		};
		$register = static function ( array $tasks ) use ( $task ): array {
			$tasks[ $task->getTaskType() ] = get_class( $task );
			return $tasks;
		};
		add_filter( 'datamachine_tasks', $register );
		TaskRegistry::reset();
		try {
			$configs = WorkflowConfigFactory::buildEphemeralConfigs( $task->getWorkflow( array() ) );
			$this->assertTrue( ( new Flows() )->update_flow( $this->flow_id, array( 'flow_config' => $configs['flow_config'] ) ) );
			$this->register_example_preset();
			$jobs = new Jobs();
			foreach ( array( 'hmac', 'bearer' ) as $mode ) {
				$body  = '{"event":"fixture"}';
				$input = array( 'flow_id' => $this->flow_id );
				if ( 'hmac' === $mode ) {
					$input['preset']          = 'example';
					$input['secret']          = 'fake-hmac-secret';
					$input['challenge_token'] = 'fake-verify-token';
				} else {
					$input['auth_mode'] = 'bearer';
				}
				$enable = $this->ability->executeEnable( $input );
				$this->assertTrue( $enable['success'] );
				$secret  = $enable['secret'] ?? $enable['token'];
				$headers = 'hmac' === $mode
					? array( 'x-hub-signature-256' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ) )
					: array( 'authorization' => 'Bearer ' . $secret );
				$this->assertStringNotContainsString( $secret, wp_json_encode( $this->get_scheduling_config() ) );

				$response = WebhookTrigger::handle_trigger( $this->make_request( $body, $headers ) );
				$this->assertInstanceOf( \WP_REST_Response::class, $response );
				$parent = (int) $response->get_data()['job_id'];
				( new SystemTaskStep() )->execute( array(
					'job_id'       => $parent,
					'flow_step_id' => (string) array_key_first( $configs['flow_config'] ),
					'data'         => array(),
					'engine'       => EngineData::forJob( $parent ),
				) );
				$children = $jobs->get_children( $parent );
				$this->assertCount( 1, $children );
				$this->assertSame( $mode, $children[0]['engine_data']['engine_data']['flow']['scheduling']['webhook_auth_mode'] );
				foreach ( array( $parent, (int) $children[0]['job_id'] ) as $id ) {
					$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT engine_data FROM %i WHERE job_id = %d', $jobs->get_table_name(), $id ) );
					$this->assertStringNotContainsString( $secret, $raw );
					$this->assertStringNotContainsString( 'fake-verify-token', $raw );
					$this->assertStringNotContainsString( CredentialCipher::ENCRYPTION_PREFIX, $raw );
					foreach ( array( 'webhook_token', 'webhook_secrets', 'webhook_challenge_token' ) as $field ) {
						$this->assertStringNotContainsString( '"' . $field . '"', $raw );
					}
				}
			}
		} finally {
			remove_filter( 'datamachine_tasks', $register );
			TaskRegistry::reset();
		}
	}

	private function write_raw_schedule( array $config ): void {
		global $wpdb;
		$updated = $wpdb->update( ( new Flows() )->get_table_name(), array( 'scheduling_config' => wp_json_encode( $config ) ), array( 'flow_id' => $this->flow_id ) );
		$this->assertSame( 1, $updated );
	}

	private function get_scheduling_config(): array {
		$db   = new Flows();
		$flow = $db->get_flow( $this->flow_id );
		return $flow['scheduling_config'] ?? array();
	}

	private function assert_is_unauthorized( $response ): void {
		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 401, $response->get_error_data()['status'] );
	}

	private function assert_not_unauthorized( $response ): void {
		if ( $response instanceof \WP_Error ) {
			$this->assertNotSame(
				401,
				$response->get_error_data()['status'] ?? null,
				'Expected auth pass, got: ' . $response->get_error_message()
			);
		} else {
			$this->assertTrue( true );
		}
	}
}
