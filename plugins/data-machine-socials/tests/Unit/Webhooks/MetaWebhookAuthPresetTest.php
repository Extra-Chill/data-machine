<?php
/**
 * Meta webhook auth preset tests.
 *
 * @package DataMachineSocials\Tests\Unit\Webhooks
 */

namespace DataMachineSocials\Tests\Unit\Webhooks;

use DataMachine\Api\WebhookAuthResolver;
use DataMachine\Api\WebhookVerificationResult;
use DataMachine\Api\WebhookVerifier;
use DataMachineSocials\Webhooks\MetaWebhookAuthPreset;
use WP_UnitTestCase;

final class MetaWebhookAuthPresetTest extends WP_UnitTestCase {

	private const SECRET = 'instagram-app-secret';
	private const BODY   = '{"object":"instagram","entry":[{"id":"1784","time":1767225600,"messaging":[{"sender":{"id":"123"},"recipient":{"id":"1784"},"timestamp":1767225600000,"message":{"mid":"aWdfZAG1","attachments":[{"type":"ig_post","payload":{"url":"https://lookaside.fbsbx.com/ig_messaging_cdn/?asset_id=1","title":"Flyer"}}]}}]}]}';

	public function set_up(): void {
		parent::set_up();
		MetaWebhookAuthPreset::register();
	}

	public function test_meta_preset_is_registered_with_expected_shape(): void {
		$presets = WebhookAuthResolver::get_presets();

		$this->assertArrayHasKey( 'meta', $presets );
		$this->assertSame(
			array(
				'mode'             => 'hmac',
				'algo'             => 'sha256',
				'signed_template'  => '{body}',
				'signature_source' => array(
					'header'   => 'x-hub-signature-256',
					'extract'  => array(
						'kind' => 'prefix',
						'key'  => 'sha256=',
					),
					'encoding' => 'hex',
				),
				'challenge'        => array(
					'mode_param'      => 'hub.mode',
					'mode_value'      => 'subscribe',
					'token_param'     => 'hub.verify_token',
					'challenge_param' => 'hub.challenge',
				),
			),
			$presets['meta']
		);
		$this->assertArrayNotHasKey( 'timestamp_source', $presets['meta'] );
		$this->assertArrayNotHasKey( 'secrets', $presets['meta'] );
	}

	public function test_register_is_idempotent_and_preserves_other_presets(): void {
		MetaWebhookAuthPreset::register();
		add_filter( 'datamachine_webhook_auth_presets', array( $this, 'add_other_preset' ), 5 );

		$presets = WebhookAuthResolver::get_presets();

		$this->assertArrayHasKey( 'other', $presets );
		$this->assertArrayHasKey( 'meta', $presets );
		remove_filter( 'datamachine_webhook_auth_presets', array( $this, 'add_other_preset' ), 5 );
	}

	public function add_other_preset( array $presets ): array {
		$presets['other'] = array( 'mode' => 'hmac' );
		return $presets;
	}

	public function test_verifier_accepts_correctly_signed_meta_body(): void {
		$result = $this->verify( self::BODY, $this->signed_headers( self::BODY, self::SECRET ), self::SECRET );

		$this->assertTrue( $result->ok, 'reason=' . (string) $result->reason . ' detail=' . (string) $result->detail );
		$this->assertSame( 'current', $result->secret_id );
	}

	public function test_verifier_rejects_tampered_body(): void {
		$result = $this->verify( self::BODY . ' ', $this->signed_headers( self::BODY, self::SECRET ), self::SECRET );

		$this->assertFalse( $result->ok );
		$this->assertSame( WebhookVerificationResult::BAD_SIGNATURE, $result->reason );
	}

	public function test_verifier_rejects_wrong_secret(): void {
		$result = $this->verify( self::BODY, $this->signed_headers( self::BODY, 'not-the-app-secret' ), self::SECRET );

		$this->assertFalse( $result->ok );
		$this->assertSame( WebhookVerificationResult::BAD_SIGNATURE, $result->reason );
	}

	public function test_verifier_rejects_missing_signature_header(): void {
		$result = $this->verify( self::BODY, array( 'content-type' => 'application/json' ), self::SECRET );

		$this->assertFalse( $result->ok );
		$this->assertSame( WebhookVerificationResult::MISSING_HEADER, $result->reason );
	}

	public function test_verifier_rejects_signature_without_sha256_prefix(): void {
		$headers = array( 'X-Hub-Signature-256' => hash_hmac( 'sha256', self::BODY, self::SECRET ) );
		$result  = $this->verify( self::BODY, $headers, self::SECRET );

		$this->assertFalse( $result->ok );
		$this->assertSame( WebhookVerificationResult::MISSING_SIGNATURE, $result->reason );
	}

	private function signed_headers( string $body, string $secret ): array {
		return array(
			'X-Hub-Signature-256' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ),
			'Content-Type'        => 'application/json',
		);
	}

	/**
	 * Verify using the preset resolved the same way a flow trigger does:
	 * stored template + flow-level webhook_secrets.
	 */
	private function verify( string $body, array $headers, string $secret ): WebhookVerificationResult {
		$presets  = WebhookAuthResolver::get_presets();
		$resolved = WebhookAuthResolver::resolve(
			array(
				'webhook_auth_mode' => 'hmac',
				'webhook_auth'      => $presets['meta'],
				'webhook_secrets'   => array(
					array(
						'id'    => 'current',
						'value' => $secret,
					),
				),
			)
		);

		$this->assertSame( 'hmac', $resolved['mode'] );

		return WebhookVerifier::verify(
			$body,
			$headers,
			array(),
			array(),
			'https://example.com/wp-json/datamachine/v1/trigger/42',
			$resolved['verifier']
		);
	}
}
