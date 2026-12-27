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
	private const SUMMARY       = 'webhook_credentials';

	/** Paths relative to scheduling, including older templates with inline secrets. */
	private static function paths(): array {
		return array_merge( self::TOKENS, array( self::ROSTER, self::INLINE_ROSTER ) );
	}

	public static function strip( array $config ): array {
		unset( $config[ self::SUMMARY ] );
		foreach ( self::paths() as $path ) {
			if ( self::INLINE_ROSTER === $path ) {
				if ( is_array( $config['webhook_auth'] ?? null ) ) {
					unset( $config['webhook_auth']['secrets'] );
				} elseif ( ( $config['webhook_auth'] ?? null ) instanceof \stdClass ) {
					$config['webhook_auth'] = clone $config['webhook_auth'];
					unset( $config['webhook_auth']->secrets );
				}
			} else {
				unset( $config[ $path ] );
			}
		}
		return $config;
	}

	/** Project a stored row at a flow response boundary, without decrypting it. */
	public static function for_flow_read( array $flow ): array {
		$config = $flow['scheduling_config'] ?? array();
		$config = is_array( $config ) ? $config : array();
		$auth   = (array) ( $config['webhook_auth'] ?? array() );

		$summary = array(
			'token_set'           => self::is_set( $config['webhook_token'] ?? null ),
			'challenge_token_set' => self::is_set( $config['webhook_challenge_token'] ?? null ),
			'legacy_secret_set'   => self::is_set( $config['webhook_secret'] ?? null ),
			'secrets'             => self::summarize_roster( $config[ self::ROSTER ] ?? null ),
			'inline_secrets'      => self::summarize_roster( $auth['secrets'] ?? null ),
		);

		$flow['scheduling_config']                  = self::strip( $config );
		$flow['scheduling_config'][ self::SUMMARY ] = $summary;
		return $flow;
	}

	/** Presence only; an unreadable envelope is still stored. */
	public static function is_set( mixed $value ): bool {
		return is_string( $value ) && '' !== $value;
	}

	private static function summarize_roster( mixed $roster ): array {
		if ( is_string( $roster ) ) {
			$roster = array( $roster );
		}
		if ( ! is_array( $roster ) && ! $roster instanceof \stdClass ) {
			return array();
		}

		$summary = array();
		foreach ( (array) $roster as $key => $entry ) {
			$fields    = is_string( $entry ) ? array( 'value' => $entry ) : (array) $entry;
			$id        = $fields['id'] ?? $key;
			$summary[] = array(
				'id'  => is_string( $id ) && '' !== $id ? $id : 'secret_' . count( $summary ),
				'set' => self::is_set( $fields['value'] ?? null ),
			);
		}
		return $summary;
	}

	public static function is_read_config( array $config ): bool {
		return array_key_exists( self::SUMMARY, $config );
	}

	/** Restore omitted credential paths from storage, never from the summary. */
	public static function restore_for_update( array $config, array $stored ): array {
		if ( ! self::is_read_config( $config ) ) {
			return $config;
		}
		unset( $config[ self::SUMMARY ] );
		foreach ( array_merge( self::TOKENS, array( self::ROSTER ) ) as $field ) {
			if ( ! array_key_exists( $field, $config ) && array_key_exists( $field, $stored ) ) {
				$config[ $field ] = $stored[ $field ];
			}
		}

		$stored_auth = (array) ( $stored['webhook_auth'] ?? array() );
		$auth        = (array) ( $config['webhook_auth'] ?? array() );
		if ( ! array_key_exists( 'secrets', $auth ) && array_key_exists( 'secrets', $stored_auth ) ) {
			$auth['secrets']        = $stored_auth['secrets'];
			$config['webhook_auth'] = $auth;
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
		unset( $config[ self::SUMMARY ] );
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
