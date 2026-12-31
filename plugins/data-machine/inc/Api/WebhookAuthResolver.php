<?php
/**
 * Webhook auth config resolver.
 *
 * Produces a canonical verifier config for an HMAC flow from its
 * scheduling_config. Stored shape (post-migration) is always:
 *
 *   scheduling_config[ 'webhook_auth_mode' ] = 'hmac'        // or 'bearer'
 *   scheduling_config[ 'webhook_auth' ]      = <template config>
 *   scheduling_config[ 'webhook_secrets' ]   = [ [...], ... ]
 *
 * Optional subscription-verification handshake (GET challenge echo):
 *
 *   scheduling_config[ 'webhook_auth' ][ 'challenge' ] = [
 *       'mode_param'      => string, // query param carrying the handshake mode
 *       'mode_value'      => string, // expected value of mode_param
 *       'token_param'     => string, // query param carrying the verify token
 *       'challenge_param' => string, // query param whose value is echoed back
 *   ]
 *   scheduling_config[ 'webhook_challenge_token' ] = <secret verify token>
 *
 * The param names live inside the template so presets can ship them; the
 * verify token is a per-flow secret and is never part of a preset.
 *
 * No provider names live in this file.
 *
 * @package DataMachine\Api
 * @since 0.79.0
 * @see https://github.com/Extra-Chill/data-machine/issues/1179
 */

namespace DataMachine\Api;

use DataMachine\Core\Flows\WebhookCredentials;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WebhookAuthResolver {

	/**
	 * Required keys of the `webhook_auth.challenge` param config.
	 *
	 * @var string[]
	 */
	const CHALLENGE_KEYS = array( 'mode_param', 'mode_value', 'token_param', 'challenge_param' );

	/**
	 * Resolve a scheduling_config into a canonical mode + verifier config.
	 *
	 * @param array $scheduling_config
	 * @return array{mode:string, verifier:?array, token:?string, challenge:?array}
	 */
	public static function resolve( array $scheduling_config, bool $include_challenge = true ): array {
		$mode      = $scheduling_config['webhook_auth_mode'] ?? 'bearer';
		$challenge = $include_challenge ? self::resolve_challenge( $scheduling_config ) : null;

		if ( 'bearer' === $mode ) {
			return array(
				'mode'      => 'bearer',
				'verifier'  => null,
				'token'     => WebhookCredentials::decrypt( $scheduling_config['webhook_token'] ?? '' ),
				'challenge' => $challenge,
			);
		}

		// 'hmac' (or any non-bearer mode): require a fully-specified template.
		$verifier = $scheduling_config['webhook_auth'] ?? null;
		if ( ! is_array( $verifier ) ) {
			return array(
				'mode'      => $mode,
				'verifier'  => null,
				'token'     => null,
				'challenge' => $challenge,
			);
		}

		// Attach secrets from the flow if the template didn't ship its own.
		if ( empty( $verifier['secrets'] ) && ! empty( $scheduling_config['webhook_secrets'] ) ) {
			$verifier['secrets'] = $scheduling_config['webhook_secrets'];
		}

		if ( isset( $verifier['secrets'] ) ) {
			$verifier['secrets'] = WebhookCredentials::decrypt_roster( $verifier['secrets'] );
			if ( null === $verifier['secrets'] ) {
				$verifier = null;
			}
		}

		return array(
			'mode'      => $verifier['mode'] ?? $mode,
			'verifier'  => $verifier,
			'token'     => null,
			'challenge' => $challenge,
		);
	}

	/**
	 * Resolve the optional GET handshake config.
	 *
	 * Returns the param config from `webhook_auth.challenge` merged with the
	 * flow's verify token as `verify_token`, or null when either the param
	 * config is incomplete or the token is missing.
	 *
	 * @param array $scheduling_config
	 * @return array{mode_param:string, mode_value:string, token_param:string, challenge_param:string, verify_token:string}|null
	 */
	public static function resolve_challenge( array $scheduling_config, bool $check_only = false ): ?array {
		$auth   = $scheduling_config['webhook_auth'] ?? null;
		$config = is_array( $auth ) ? ( $auth['challenge'] ?? null ) : null;
		if ( ! is_array( $config ) ) {
			return null;
		}

		$values = array();
		foreach ( self::CHALLENGE_KEYS as $key ) {
			$value = $config[ $key ] ?? '';
			if ( ! is_scalar( $value ) || '' === (string) $value ) {
				return null;
			}
			$values[ $key ] = (string) $value;
		}

		$stored = $scheduling_config['webhook_challenge_token'] ?? '';
		$token  = $check_only ? ( is_string( $stored ) && '' !== $stored ? '[configured]' : '' ) : WebhookCredentials::decrypt( $stored );
		if ( null === $token || '' === $token ) {
			return null;
		}

		return array(
			'mode_param'      => $values['mode_param'],
			'mode_value'      => $values['mode_value'],
			'token_param'     => $values['token_param'],
			'challenge_param' => $values['challenge_param'],
			'verify_token'    => $token,
		);
	}

	/**
	 * Presets are filter-registered v2 templates. Core ships zero presets.
	 * Third parties call:
	 *
	 * ```php
	 * add_filter( 'datamachine_webhook_auth_presets', function ( $p ) {
	 *     $p['<name>'] = [ full template config ];
	 *     return $p;
	 * } );
	 * ```
	 *
	 * Presets are expanded into a full `webhook_auth` block at enable-time
	 * and then the preset name is gone — the stored flow row contains only
	 * the resolved template. This guarantees preset registrations can change
	 * without silently altering already-configured flows.
	 *
	 * @return array<string,array>
	 */
	public static function get_presets(): array {
		$presets = apply_filters( 'datamachine_webhook_auth_presets', array() );
		return is_array( $presets ) ? $presets : array();
	}

	/**
	 * Recursive array merge: overrides replace scalars, sub-arrays merge deeply.
	 *
	 * @param array $base
	 * @param array $overrides
	 * @return array
	 */
	public static function deep_merge( array $base, array $overrides ): array {
		foreach ( $overrides as $k => $v ) {
			if ( is_array( $v ) && isset( $base[ $k ] ) && is_array( $base[ $k ] ) ) {
				$base[ $k ] = self::deep_merge( $base[ $k ], $v );
			} else {
				$base[ $k ] = $v;
			}
		}
		return $base;
	}
}
