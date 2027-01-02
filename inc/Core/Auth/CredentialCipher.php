<?php
/**
 * Shared cipher for credentials stored in Data Machine.
 *
 * @package DataMachine\Core\Auth
 */

namespace DataMachine\Core\Auth;

defined( 'ABSPATH' ) || exit;

final class CredentialCipher {

	public const ENCRYPTION_PREFIX      = 'dm:enc:v1:';
	public const CIPHER_ALGO            = 'aes-256-gcm';
	public const AUTH_TAG_LENGTH        = 16;
	public const KEY_FINGERPRINT_LENGTH = 8;

	public static function site_salt(): ?string {
		return function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : null;
	}

	public static function is_envelope( string $value ): bool {
		return str_starts_with( $value, self::ENCRYPTION_PREFIX );
	}

	/**
	 * Encrypt a single value using AES-256-GCM.
	 *
	 * Returns the encrypted value in envelope format:
	 *     dm:enc:v1:{base64(iv)}:{base64(tag)}:{base64(ciphertext)}:{key_fingerprint}
	 *
	 * @since 0.88.0
	 * @param string $plaintext The value to encrypt.
	 * @return string|null Encrypted envelope string, or null on failure.
	 */
	public static function encrypt( string $plaintext, ?string $salt, callable $log ): ?string {
		$key = self::derive_encryption_key( $salt, $log );
		if ( null === $key ) {
			return null;
		}

		$envelope = self::encrypt_with_key( $plaintext, $key );
		if ( null === $envelope ) {
			$log( 'Encryption failed' );
		}
		return $envelope;
	}

	/**
	 * Build a fresh fingerprinted envelope for the supplied key.
	 *
	 * @param string $plaintext Value to encrypt.
	 * @param string $key       Binary encryption key.
	 */
	private static function encrypt_with_key( string $plaintext, string $key ): ?string {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return null;
		}
		$iv_length = (int) openssl_cipher_iv_length( self::CIPHER_ALGO );
		if ( $iv_length < 1 ) {
			return null;
		}
		try {
			$iv = random_bytes( $iv_length );
		} catch ( \Exception $e ) {
			return null;
		}

		$tag        = '';
		$ciphertext = openssl_encrypt( $plaintext, self::CIPHER_ALGO, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::AUTH_TAG_LENGTH );

		// $tag is filled by reference by openssl_encrypt(), so static analysis
		// infers it as non-empty and narrows any emptiness check away. The
		// check is real - an empty auth tag produces an envelope that cannot
		// be decrypted - so it is expressed with empty(), which PHPStan does
		// not fold for by-reference output.
		if ( false === $ciphertext || empty( $tag ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding binary crypto envelope fields, not obfuscation.
		return self::ENCRYPTION_PREFIX . base64_encode( $iv ) . ':' . base64_encode( $tag ) . ':' . base64_encode( $ciphertext ) . ':' . self::fingerprint_for_key( $key );
	}

	/**
	 * Decrypt a single value from the encryption envelope format.
	 *
	 * Expects input in format: dm:enc:v1:{base64(iv)}:{base64(tag)}:{base64(ciphertext)}:{key_fingerprint}
	 *
	 * Any other shape is malformed. The key fingerprint is compared before any
	 * decryption is attempted, so a credential encrypted under a different key
	 * generation fails fast with `datamachine_auth_key_mismatch` instead of a
	 * wrong-key GCM failure that reads as remote authentication rejection.
	 *
	 * @since 0.88.0
	 * @param string $envelope The encrypted envelope string.
	 * @return string|null Decrypted plaintext, or null on failure.
	 */
	public static function decrypt( string $envelope, ?string $salt, callable $log, callable $record_error ): ?string {
		$key = self::derive_encryption_key( $salt, $log );
		if ( null === $key ) {
			$record_error(
				'datamachine_auth_decrypt_failed',
				__( 'A stored credential could not be decrypted because the encryption key could not be derived.', 'data-machine' )
			);
			return null;
		}

		// Strip prefix and split into iv:tag:ciphertext:fingerprint.
		$payload = substr( $envelope, strlen( self::ENCRYPTION_PREFIX ) );
		$parts   = explode( ':', $payload, 4 );

		if ( 3 === count( $parts ) ) {
			$record_error(
				'datamachine_auth_decrypt_failed',
				__( 'A stored credential uses a legacy envelope and was withheld. Run `wp datamachine migrate run --id=auth.legacy-envelopes` to upgrade it, or re-authenticate if it cannot be recovered.', 'data-machine' )
			);
			return null;
		}

		if ( 4 !== count( $parts ) ) {
			$log( 'Malformed encryption envelope: missing key fingerprint' );
			$record_error(
				'datamachine_auth_decrypt_failed',
				__( 'A stored credential envelope is malformed and cannot be decrypted.', 'data-machine' )
			);
			return null;
		}

		$fingerprint = strtolower( $parts[3] );
		if ( ! ctype_xdigit( $fingerprint ) || strlen( $fingerprint ) !== 2 * self::KEY_FINGERPRINT_LENGTH ) {
			$log( 'Malformed encryption envelope: invalid key fingerprint' );
			$record_error(
				'datamachine_auth_decrypt_failed',
				__( 'A stored credential envelope is malformed and cannot be decrypted.', 'data-machine' )
			);
			return null;
		}

		if ( ! hash_equals( self::fingerprint_for_key( $key ), $fingerprint ) ) {
			$log( 'Key fingerprint mismatch: credential was encrypted under a different key generation' );
			$record_error(
				'datamachine_auth_key_mismatch',
				__( 'A stored credential was encrypted under a different key — the site auth salt may have changed. Re-authenticate the affected connection to restore access.', 'data-machine' )
			);
			// Refuse before attempting decryption: no key under this
			// generation can open the envelope, and trying leaks nothing.
			return null;
		}

		$decoded = self::decode_envelope_payload( $parts );
		if ( null === $decoded ) {
			$log( 'Malformed encryption envelope: invalid encoding or field lengths' );
			$record_error(
				'datamachine_auth_decrypt_failed',
				__( 'A stored credential envelope is malformed and cannot be decrypted.', 'data-machine' )
			);
			return null;
		}

		$plaintext = openssl_decrypt( $decoded[2], self::CIPHER_ALGO, $key, OPENSSL_RAW_DATA, $decoded[0], $decoded[1] );
		if ( false === $plaintext ) {
			$log( 'Decryption failed (wrong key or corrupted data)' );
			$record_error(
				'datamachine_auth_decrypt_failed',
				__( 'A stored credential could not be decrypted — the site auth salt may have changed since it was saved, or the data is corrupted. Re-authenticate the affected connection.', 'data-machine' )
			);
			return null;
		}

		return $plaintext;
	}

	/**
	 * Decode and validate the AES-GCM fields shared by both envelope formats.
	 *
	 * @param list<string> $parts Envelope components after the prefix.
	 * @return array{string, string, string}|null
	 */
	private static function decode_envelope_payload( array $parts ): ?array {
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding binary crypto envelope fields, not obfuscation.
		$iv = base64_decode( $parts[0], true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding binary crypto envelope fields, not obfuscation.
		$tag = base64_decode( $parts[1], true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding binary crypto envelope fields, not obfuscation.
		$ciphertext = base64_decode( $parts[2], true );

		if ( false === $iv || false === $tag || false === $ciphertext ||
			strlen( $iv ) !== openssl_cipher_iv_length( self::CIPHER_ALGO ) || strlen( $tag ) !== self::AUTH_TAG_LENGTH ) {
			return null;
		}

		return array( $iv, $tag, $ciphertext );
	}

	/**
	 * Compute the non-reversible fingerprint of an encryption key.
	 *
	 * @since 0.177.0
	 * @param string $key Binary encryption key.
	 * @return string Hex key fingerprint.
	 */
	public static function fingerprint_for_key( string $key ): string {
		return substr( bin2hex( hash( 'sha256', $key, true ) ), 0, 2 * self::KEY_FINGERPRINT_LENGTH );
	}

	/**
	 * Derive the encryption key from WordPress auth salts.
	 *
	 * Uses hash('sha256', wp_salt('auth') . 'datamachine-oauth') to produce
	 * a 32-byte key suitable for AES-256-GCM. The 'datamachine-oauth' suffix
	 * ensures key isolation from other WordPress subsystems.
	 *
	 * @since 0.88.0
	 * @return string|null 32-byte binary key, or null if derivation fails.
	 */
	private static function derive_encryption_key( ?string $salt, callable $log ): ?string {
		if ( null === $salt ) {
			return null;
		}

		// wp_salt() returns resolved material, even when the config uses placeholders.
		$auth_key  = defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '';
		$auth_salt = defined( 'AUTH_SALT' ) ? (string) AUTH_SALT : '';
		if ( '' === $auth_key || '' === $auth_salt || 'put your unique phrase here' === $auth_key || 'put your unique phrase here' === $auth_salt ) {
			$log(
				'AUTH_KEY or AUTH_SALT is missing, empty, or still set to the WordPress placeholder. '
				. 'Encryption keys can depend on database-stored salts, and database restores that change those salts can make stored credentials unreadable. '
				. 'Set unique AUTH_KEY and AUTH_SALT in wp-config.php and re-authenticate affected connections after changing them.'
			);
		}

		return self::key_from_salt( $salt );
	}

	/**
	 * Derive the 32-byte binary key from the resolved WordPress auth salt.
	 *
	 * @param string $salt Resolved WordPress auth salt.
	 */
	public static function key_from_salt( string $salt ): string {
		return hash( 'sha256', $salt . 'datamachine-oauth', true );
	}

	/**
	 * Prepare legacy three-part envelopes for the one-time storage migration.
	 *
	 * @param array $data Stored auth data, including all providers and scopes.
	 * @param bool  $rewrap Whether to replace recoverable envelopes or only count them.
	 * @return array{data: array, legacy_found: int, rewrapped: int, undecryptable: int}
	 */
	public static function upgrade_legacy_envelopes( array $data, bool $rewrap = true ): array {
		$salt   = self::site_salt();
		$key    = null === $salt ? null : self::key_from_salt( $salt );
		$counts = array(
			'legacy_found'  => 0,
			'rewrapped'     => 0,
			'undecryptable' => 0,
		);

		array_walk_recursive(
			$data,
			static function ( mixed &$value ) use ( $key, $rewrap, &$counts ): void {
				$parts = self::legacy_envelope_parts( $value );
				if ( null === $parts ) {
					return;
				}

				++$counts['legacy_found'];
				$decoded = self::decode_envelope_payload( $parts );
				if ( null === $key || null === $decoded ) {
					++$counts['undecryptable'];
					return;
				}

				$plaintext = openssl_decrypt( $decoded[2], self::CIPHER_ALGO, $key, OPENSSL_RAW_DATA, $decoded[0], $decoded[1] );
				if ( false === $plaintext ) {
					++$counts['undecryptable'];
					return;
				}

				if ( $rewrap ) {
					$envelope = self::encrypt_with_key( $plaintext, $key );
					if ( null !== $envelope ) {
						$value = $envelope;
						++$counts['rewrapped'];
					}
				}
			}
		);

		return array( 'data' => $data ) + $counts;
	}

	/**
	 * Recognize the old envelope shape without attempting to decrypt it.
	 *
	 * @param mixed $value Stored value.
	 * @return list<string>|null
	 */
	private static function legacy_envelope_parts( mixed $value ): ?array {
		if ( ! is_string( $value ) || ! str_starts_with( $value, self::ENCRYPTION_PREFIX ) ) {
			return null;
		}

		$parts = explode( ':', substr( $value, strlen( self::ENCRYPTION_PREFIX ) ), 4 );
		return 3 === count( $parts ) ? $parts : null;
	}
}
