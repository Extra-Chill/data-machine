<?php
/**
 * Webhook credential storage and redaction.
 *
 * @package DataMachine\Core\Flows
 */

namespace DataMachine\Core\Flows;

use DataMachine\Core\Auth\CredentialCipher;

defined( 'ABSPATH' ) || exit;

final class WebhookCredentials {

	private const TOKENS        = array( 'webhook_token', 'webhook_challenge_token', 'webhook_secret' );
	private const ROSTER        = 'webhook_secrets';
	private const INLINE_ROSTER = 'webhook_auth.secrets';

	/** Paths relative to scheduling, including older templates with inline secrets. */
	private static function paths(): array {
		return array_merge( self::TOKENS, array( self::ROSTER, self::INLINE_ROSTER ) );
	}

	public static function strip( array $config ): array {
		foreach ( self::paths() as $path ) {
			if ( self::INLINE_ROSTER === $path ) {
				if ( is_array( $config['webhook_auth'] ?? null ) ) {
					unset( $config['webhook_auth']['secrets'] );
				}
			} else {
				unset( $config[ $path ] );
			}
		}
		return $config;
	}

	public static function strip_from_job( array $engine ): array {
		if ( is_array( $engine['flow']['scheduling'] ?? null ) ) {
			$engine['flow']['scheduling'] = self::strip( $engine['flow']['scheduling'] );
		}
		if ( is_array( $engine['engine_data'] ?? null ) ) {
			$engine['engine_data'] = self::strip_from_job( $engine['engine_data'] );
		}
		return $engine;
	}

	public static function job_json_paths(): array {
		$paths = array();
		foreach ( array( '$.flow.scheduling.', '$.engine_data.flow.scheduling.' ) as $prefix ) {
			foreach ( self::paths() as $path ) {
				$paths[] = $prefix . $path;
			}
		}
		return $paths;
	}

	/** Encrypt a whole scheduling config or report failure without returning a partial result. */
	public static function encrypt( array $config ): ?array {
		foreach ( self::TOKENS as $field ) {
			if ( isset( $config[ $field ] ) && ! self::encrypt_value( $config[ $field ] ) ) {
				return null;
			}
		}
		if ( isset( $config[ self::ROSTER ] ) && ! self::map_roster( $config[ self::ROSTER ], self::encrypt_value( ... ) ) ) {
			return null;
		}
		$auth = $config['webhook_auth'] ?? null;
		if ( $auth instanceof \stdClass ) {
			$auth = clone $auth;
			if ( isset( $auth->secrets ) && ! self::map_roster( $auth->secrets, self::encrypt_value( ... ) ) ) {
				return null;
			}
			$config['webhook_auth'] = $auth;
		} elseif ( is_array( $auth ) && isset( $auth['secrets'] ) && ! self::map_roster( $config['webhook_auth']['secrets'], self::encrypt_value( ... ) ) ) {
			return null;
		}
		return $config;
	}

	private static function encrypt_value( mixed &$value ): bool {
		if ( ! is_string( $value ) || '' === $value || CredentialCipher::is_envelope( $value ) ) {
			return true;
		}
		$envelope = CredentialCipher::encrypt( $value, CredentialCipher::site_salt(), self::log( ... ) );
		if ( null === $envelope ) {
			self::log( 'Could not encrypt stored webhook credential.' );
			return false;
		}
		$value = $envelope;
		return true;
	}

	/** Legacy plaintext remains usable until its flow is migrated. */
	public static function decrypt( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		if ( ! CredentialCipher::is_envelope( $value ) ) {
			return $value;
		}
		return CredentialCipher::decrypt(
			$value,
			CredentialCipher::site_salt(),
			static function (): void {},
			static function ( string $code, string $message ): void {
				self::log( $message );
			}
		);
	}

	/** If any value in the verifier roster cannot be opened, reject the roster. */
	public static function decrypt_roster( mixed $secrets ): mixed {
		$ok = self::map_roster(
			$secrets,
			static function ( mixed &$value ): bool {
				$plaintext = self::decrypt( $value );
				if ( null === $plaintext ) {
					return false;
				}
				$value = $plaintext;
				return true;
			}
		);
		return $ok ? $secrets : null;
	}

	private static function map_roster( mixed &$roster, callable $transform ): bool {
		if ( is_string( $roster ) ) {
			return $transform( $roster );
		}
		if ( ! is_array( $roster ) && ! $roster instanceof \stdClass ) {
			return true;
		}
		$entries = (array) $roster;
		foreach ( $entries as &$entry ) {
			if ( $entry instanceof \stdClass ) {
				$entry = clone $entry;
				if ( isset( $entry->value ) && ! $transform( $entry->value ) ) {
					return false;
				}
			}
			if ( is_string( $entry ) && ! $transform( $entry ) ) {
				return false;
			}
			if ( is_array( $entry ) && isset( $entry['value'] ) && ! $transform( $entry['value'] ) ) {
				return false;
			}
		}
		unset( $entry );
		$roster = is_array( $roster ) ? $entries : (object) $entries;
		return true;
	}

	private static function log( string $message ): void {
		do_action( 'datamachine_log', 'error', 'Webhook credential: ' . $message, array() );
	}
}
