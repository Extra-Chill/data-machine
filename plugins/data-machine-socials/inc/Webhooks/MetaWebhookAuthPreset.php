<?php
/**
 * Meta webhook auth preset.
 *
 * Registers a `meta` preset on Data Machine core's
 * `datamachine_webhook_auth_presets` filter so an operator can point Meta
 * (Instagram / Facebook / Messenger) webhooks at a standard flow trigger
 * (`/datamachine/v1/trigger/{flow_id}`) without a custom receiver.
 *
 * Meta signs every webhook POST with `X-Hub-Signature-256: sha256=<hex>`,
 * an HMAC-SHA256 of the raw request body keyed with the app secret. There is
 * no signed timestamp. The app secret is supplied per flow as a webhook
 * secret when the trigger is enabled; it is never part of the preset.
 *
 * The preset also carries the GET subscription-verification handshake param
 * names (`hub.mode=subscribe`, `hub.verify_token`, `hub.challenge`). The
 * verify token itself is a per-flow secret stored by core, not here.
 * `WebhookVerifier` ignores the `challenge` key; it is consumed by core's
 * trigger handshake support.
 *
 * This class only describes how Meta signs requests. It never sends,
 * replies to, or otherwise acts on messages.
 *
 * @package DataMachineSocials\Webhooks
 */

namespace DataMachineSocials\Webhooks;

defined( 'ABSPATH' ) || exit;

final class MetaWebhookAuthPreset {

	/** Preset name used with `wp datamachine flows webhook enable --preset=meta`. */
	public const NAME = 'meta';

	/** Register the preset through Data Machine's public filter. */
	public static function register(): void {
		if ( false !== has_filter( 'datamachine_webhook_auth_presets', array( self::class, 'register_preset' ) ) ) {
			return;
		}

		add_filter( 'datamachine_webhook_auth_presets', array( self::class, 'register_preset' ) );
	}

	/**
	 * @param mixed $presets Registered presets.
	 * @return array
	 */
	public static function register_preset( $presets ): array {
		if ( ! is_array( $presets ) ) {
			$presets = array();
		}

		$presets[ self::NAME ] = self::template();

		return $presets;
	}

	/**
	 * Full webhook auth template for Meta-signed webhooks.
	 *
	 * @return array
	 */
	public static function template(): array {
		return array(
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
		);
	}
}
