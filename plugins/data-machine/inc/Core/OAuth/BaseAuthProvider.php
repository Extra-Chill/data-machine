<?php
/**
 * Base Authentication Provider
 *
 * Abstract base class for all authentication providers.
 * Centralizes option storage, retrieval, and common configuration logic.
 *
 * Auth data is stored via get_site_option()/update_site_option() so credentials
 * are shared across all subsites on a multisite network. On single-site installs,
 * these behave identically to get_option()/update_option().
 *
 * Sensitive fields (tokens, secrets) are encrypted at rest using AES-256-GCM with
 * a key derived from wp_salt('auth'). Encrypted values use an envelope format:
 *
 *     dm:enc:v1:{base64(iv)}:{base64(tag)}:{base64(ciphertext)}:{key_fingerprint}
 *
 * The trailing key fingerprint (first 8 bytes of sha256(key), hex) records which
 * key generation encrypted the value. On read it is compared before decryption,
 * so a rotated auth salt is reported as a key mismatch instead of surfacing as a
 * remote HTTP 401. An envelope without the fingerprint is malformed.
 *
 * Decryption failure fails closed: the field is returned as null and the error
 * is exposed via get_last_decryption_error(). The encrypted envelope itself is
 * never returned to consumers, because emitting it has transmitted ciphertext
 * to remote services as if it were the secret.
 *
 * A non-empty encrypted field that does not carry the envelope prefix is not
 * encrypted and fails closed the same way.
 *
 * @package DataMachine
 * @subpackage Core\OAuth
 * @since 0.2.6
 */

namespace DataMachine\Core\OAuth;

use DataMachine\Abilities\PermissionHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class BaseAuthProvider {

	public const AUTH_SCOPE_SITE      = 'site';
	public const AUTH_SCOPE_USER      = 'user';
	public const AUTH_SCOPE_AGENT     = 'agent';
	public const AUTH_SCOPE_PRINCIPAL = 'principal';

	/**
	 * Encryption envelope prefix.
	 *
	 * @since 0.88.0
	 */
	const ENCRYPTION_PREFIX = 'dm:enc:v1:';

	/**
	 * Cipher algorithm for at-rest encryption.
	 *
	 * @since 0.88.0
	 */
	const CIPHER_ALGO = 'aes-256-gcm';

	/**
	 * Authentication tag length for AES-GCM.
	 *
	 * @since 0.88.0
	 */
	const AUTH_TAG_LENGTH = 16;

	/**
	 * Length in bytes of the non-reversible key fingerprint stored in
	 * encrypted envelopes. Serialized as hex (2x this length).
	 *
	 * @since 0.177.0
	 */
	const KEY_FINGERPRINT_LENGTH = 8;

	/**
	 * Fields that should be encrypted when stored.
	 *
	 * Providers can extend this list via the `datamachine_auth_encrypted_fields` filter.
	 *
	 * @since 0.88.0
	 * @var array<string>
	 */
	const ENCRYPTED_FIELDS = array(
		'access_token',
		'refresh_token',
		'oauth_token',
		'oauth_token_secret',
		'app_secret',
		'client_secret',
		'consumer_secret',
		'api_secret',
		'webhook_secret',
		// Service account material. A private key is long-lived and unscoped,
		// so leaving it plaintext while encrypting short-lived access tokens
		// inverts protection relative to risk.
		'private_key',
		'service_account_json',
		'credentials_json',
	);

	/**
	 * @var string Provider slug (e.g., 'twitter', 'facebook')
	 */
	protected $provider_slug;

	/**
	 * Constructor
	 *
	 * @param string $provider_slug Provider identifier
	 */
	public function __construct( string $provider_slug ) {
		$this->provider_slug = $provider_slug;
	}

	/**
	 * Get configuration fields (Abstract)
	 *
	 * @return array Configuration field definitions
	 */
	abstract public function get_config_fields(): array;

	/**
	 * Check if authenticated (Abstract)
	 *
	 * @return bool True if authenticated
	 */
	abstract public function is_authenticated(): bool;

	/**
	 * Get this provider's registered slug.
	 *
	 * @return string Provider slug.
	 */
	public function get_provider_slug(): string {
		return $this->provider_slug;
	}

	/**
	 * Convert an inline handler config to a portable auth_ref.
	 *
	 * Providers that recognize their own credential shape can override this and
	 * return a provider:account handle. The default is intentionally no-op so
	 * unknown handler configs pass through unchanged on export.
	 *
	 * @param array  $handler_config Handler config being exported.
	 * @param string $handler_slug Handler slug that owns the config.
	 * @param array  $context Export/import context.
	 * @return string|null Portable auth_ref or null when not recognized.
	 */
	public function get_auth_ref_for_config( array $handler_config, string $handler_slug = '', array $context = array() ): ?string {
		unset( $handler_config, $handler_slug, $context );
		return null;
	}

	/**
	 * Resolve an auth_ref account id to local handler config values.
	 *
	 * Providers that support portable refs should override this. The default
	 * returns a clear unresolved error without exposing stored credentials.
	 *
	 * @param string $account Auth ref account/id segment.
	 * @param string $handler_slug Handler slug requesting credentials.
	 * @param array  $context Import/runtime context.
	 * @return array|\WP_Error Local handler config fragment or failure.
	 */
	public function resolve_auth_ref( string $account, string $handler_slug = '', array $context = array() ): array|\WP_Error {
		unset( $handler_slug, $context );
		return new \WP_Error(
			'auth_ref_unresolved',
			sprintf(
				/* translators: 1: provider slug, 2: auth ref account id. */
				__( 'No local %1$s auth connection is configured for ref "%2$s".', 'data-machine' ),
				$this->provider_slug,
				$account
			)
		);
	}

	/**
	 * Strip credential-shaped keys from a handler config before export.
	 *
	 * @param array $handler_config Handler config.
	 * @return array Config without token/secret/password/key material.
	 */
	public function strip_auth_config_secrets( array $handler_config ): array {
		$secret_fields = array_fill_keys( $this->get_encrypted_fields(), true );
		$clean         = array();

		foreach ( $handler_config as $key => $value ) {
			$key = (string) $key;
			if ( isset( $secret_fields[ $key ] ) || preg_match( '/(secret|token|password|credential|key)/i', $key ) ) {
				continue;
			}

			$clean[ $key ] = is_array( $value ) ? $this->strip_auth_config_secrets( $value ) : $value;
		}

		return $clean;
	}

	/**
	 * Check if provider is properly configured
	 *
	 * @return bool True if configured
	 */
	public function is_configured(): bool {
		$config = $this->get_config();
		return ! empty( $config );
	}

	/**
	 * Get the callback URL for this provider.
	 *
	 * @since 0.67.0
	 *
	 * @return string Callback URL
	 */
	public function get_callback_url(): string {
		return site_url( "/datamachine-auth/{$this->provider_slug}/" );
	}

	// -------------------------------------------------------------------------
	// Site-wide account API
	//
	// These methods provide explicit top-level account storage access for shared
	// bot credentials, scheduled flows, and other cases where the credential is
	// intentionally not owned by a specific user or agent.
	// -------------------------------------------------------------------------

	/**
	 * Get the site-wide OAuth account for this provider.
	 *
	 * This method reads only the explicitly requested account scope.
	 * scope policy and never resolves to a user or agent principal. It only reads
	 * the provider's top-level account slot.
	 *
	 * @since 0.128.0
	 *
	 * @return array|null Decrypted site-wide account data, or null if no account exists.
	 */
	public function get_site_account(): ?array {
		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$provider_data = $all_auth_data[ $this->provider_slug ] ?? array();
		$account       = $provider_data['account'] ?? null;

		if ( ! is_array( $account ) || empty( $account ) ) {
			return null;
		}

		return $this->decrypt_fields( $account );
	}

	/**
	 * Save the site-wide OAuth account for this provider.
	 *
	 * Sensitive fields are encrypted before storage. The account is stored in the
	 * top-level provider account slot and does not affect principal-scoped user or
	 * agent accounts.
	 *
	 * @since 0.128.0
	 *
	 * @param array $account Account data to store.
	 * @return bool True on successful write, false on storage failure.
	 */
	public function save_site_account( array $account ): bool {
		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		if ( ! isset( $all_auth_data[ $this->provider_slug ] ) || ! is_array( $all_auth_data[ $this->provider_slug ] ) ) {
			$all_auth_data[ $this->provider_slug ] = array();
		}

		$all_auth_data[ $this->provider_slug ]['account'] = $this->encrypt_fields( $account );

		return update_site_option( 'datamachine_auth_data', $all_auth_data );
	}

	/**
	 * Merge partial account data into the site-wide OAuth account.
	 *
	 * Use this for incremental token/profile refreshes where omitted fields should
	 * be preserved. Use `save_site_account()` for initial authorization or
	 * re-consent flows that intentionally replace the complete account payload.
	 *
	 * @since 0.132.0
	 *
	 * @param array $patch Partial account data to merge into the existing account.
	 * @return bool True on successful write, false on storage failure.
	 */
	public function update_site_account( array $patch ): bool {
		$existing = $this->get_stored_account_for_scope( null );
		return $this->store_account_for_scope( array_merge( $existing, $patch ), null );
	}

	/**
	 * Delete the site-wide OAuth account for this provider.
	 *
	 * Principal-scoped user and agent accounts are preserved. The delete is
	 * idempotent: removing a missing site account is successful.
	 *
	 * @since 0.128.0
	 *
	 * @return bool True on success, false on storage failure.
	 */
	public function delete_site_account(): bool {
		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );

		if ( isset( $all_auth_data[ $this->provider_slug ]['account'] ) ) {
			unset( $all_auth_data[ $this->provider_slug ]['account'] );
			return update_site_option( 'datamachine_auth_data', $all_auth_data );
		}

		return true;
	}

	/**
	 * Get an exact named account from a site or principal scope.
	 *
	 * Named account lookups never consult scope policy and never fall back.
	 *
	 * @param string      $account_name Stable account name.
	 * @param string      $owner_type   Built-in or registered owner type.
	 * @param int         $owner_id     Owner ID; ignored for site accounts.
	 * @return array|null Decrypted account data, or null when missing.
	 */
	public function get_named_account( string $account_name, string $owner_type = self::AUTH_SCOPE_SITE, int $owner_id = 0 ): ?array {
		$account_name = $this->normalize_named_account_name( $account_name );
		$scope        = $this->named_account_scope( $owner_type, $owner_id );
		if ( '' === $account_name || false === $scope ) {
			return null;
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$provider_data = $all_auth_data[ $this->provider_slug ] ?? array();
		$account       = null === $scope
			? ( $provider_data['accounts'][ $account_name ] ?? null )
			: ( $provider_data['principals'][ $scope ]['accounts'][ $account_name ] ?? null );

		return is_array( $account ) && ! empty( $account ) ? $this->decrypt_fields( $account ) : null;
	}

	/**
	 * Save an exact named account in a site or principal scope.
	 */
	public function save_named_account( string $account_name, array $account, string $owner_type = self::AUTH_SCOPE_SITE, int $owner_id = 0 ): bool {
		$account_name = $this->normalize_named_account_name( $account_name );
		$scope        = $this->named_account_scope( $owner_type, $owner_id );
		if ( '' === $account_name || false === $scope || empty( $account ) ) {
			return false;
		}
		foreach ( $this->find_named_accounts( $account_name ) as $existing ) {
			if ( $existing['owner_type'] !== $owner_type || (int) $existing['owner_id'] !== $owner_id ) {
				return false;
			}
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		if ( ! isset( $all_auth_data[ $this->provider_slug ] ) || ! is_array( $all_auth_data[ $this->provider_slug ] ) ) {
			$all_auth_data[ $this->provider_slug ] = array();
		}

		if ( null === $scope ) {
			$all_auth_data[ $this->provider_slug ]['accounts'][ $account_name ] = $this->encrypt_fields( $account );
		} else {
			$all_auth_data[ $this->provider_slug ]['principals'][ $scope ]['accounts'][ $account_name ] = $this->encrypt_fields( $account );
		}

		return update_site_option( 'datamachine_auth_data', $all_auth_data );
	}

	/**
	 * Delete one exact named account without affecting sibling accounts.
	 */
	public function delete_named_account( string $account_name, string $owner_type = self::AUTH_SCOPE_SITE, int $owner_id = 0 ): bool {
		$account_name = $this->normalize_named_account_name( $account_name );
		$scope        = $this->named_account_scope( $owner_type, $owner_id );
		if ( '' === $account_name || false === $scope ) {
			return false;
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		if ( null === $scope ) {
			if ( ! isset( $all_auth_data[ $this->provider_slug ]['accounts'][ $account_name ] ) ) {
				return true;
			}
			unset( $all_auth_data[ $this->provider_slug ]['accounts'][ $account_name ] );
		} else {
			if ( ! isset( $all_auth_data[ $this->provider_slug ]['principals'][ $scope ]['accounts'][ $account_name ] ) ) {
				return true;
			}
			unset( $all_auth_data[ $this->provider_slug ]['principals'][ $scope ]['accounts'][ $account_name ] );
		}

		return update_site_option( 'datamachine_auth_data', $all_auth_data );
	}

	/**
	 * List account names in an exact owner scope without reading credentials.
	 *
	 * @return string[] Account names; empty for an invalid or empty scope.
	 */
	public function list_named_accounts( string $owner_type = self::AUTH_SCOPE_SITE, int $owner_id = 0 ): array {
		$scope = $this->named_account_scope( $owner_type, $owner_id );
		if ( false === $scope ) {
			return array();
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$provider_data = $all_auth_data[ $this->provider_slug ] ?? array();
		$accounts      = null === $scope
			? ( $provider_data['accounts'] ?? array() )
			: ( $provider_data['principals'][ $scope ]['accounts'] ?? array() );

		return is_array( $accounts ) ? array_map( 'strval', array_keys( $accounts ) ) : array();
	}

	/**
	 * Check a user's authority to use a custom-owned named account.
	 *
	 * Built-in scopes retain their existing authorization paths. Storage methods
	 * do not perform authorization; consumers must check it before exposing accounts.
	 */
	public function can_use_owner_account( string $owner_type, int $owner_id, string $account_name, int $user_id ): bool {
		$account_name = $this->normalize_named_account_name( $account_name );
		if ( '' === $account_name || $owner_id <= 0 || ! $this->is_registered_auth_owner_type( $owner_type ) ) {
			return false;
		}

		/**
		 * Authorize a user to use a named account owned by a custom entity.
		 *
		 * @param bool   $allowed      Whether use is allowed. Default false.
		 * @param string $owner_type   Registered owner type.
		 * @param int    $owner_id     Owner entity ID.
		 * @param string $account_name Normalized account name.
		 * @param int    $user_id      Acting user ID supplied by the caller.
		 */
		return true === apply_filters( 'datamachine_auth_can_use_owner_account', false, $owner_type, $owner_id, $account_name, $user_id );
	}

	/**
	 * Find every exact owner of a named account. Ambiguity is left to callers.
	 *
	 * @return array<int,array{account_name:string,owner_type:string,owner_id:int,account:array}>
	 */
	public function find_named_accounts( string $account_name ): array {
		$account_name = $this->normalize_named_account_name( $account_name );
		if ( '' === $account_name ) {
			return array();
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$provider_data = $all_auth_data[ $this->provider_slug ] ?? array();
		$matches       = array();

		if ( isset( $provider_data['accounts'][ $account_name ] ) && is_array( $provider_data['accounts'][ $account_name ] ) ) {
			$matches[] = array(
				'account_name' => $account_name,
				'owner_type'   => self::AUTH_SCOPE_SITE,
				'owner_id'     => 0,
				'account'      => $this->decrypt_fields( $provider_data['accounts'][ $account_name ] ),
			);
		}

		foreach ( (array) ( $provider_data['principals'] ?? array() ) as $scope => $principal_data ) {
			if ( ! isset( $principal_data['accounts'][ $account_name ] ) || ! is_array( $principal_data['accounts'][ $account_name ] ) ) {
				continue;
			}
			if ( ! preg_match( '/^([a-z0-9][a-z0-9_-]*):(\d+)$/', (string) $scope, $parts ) ) {
				continue;
			}
			// Preserve legacy user/agent matches; require a valid, registered scope for other owners.
			if ( ! in_array( $parts[1], array( self::AUTH_SCOPE_USER, self::AUTH_SCOPE_AGENT ), true ) && $scope !== $this->named_account_scope( $parts[1], (int) $parts[2] ) ) {
				continue;
			}
			$matches[] = array(
				'account_name' => $account_name,
				'owner_type'   => $parts[1],
				'owner_id'     => (int) $parts[2],
				'account'      => $this->decrypt_fields( $principal_data['accounts'][ $account_name ] ),
			);
		}

		return $matches;
	}

	protected function normalize_named_account_name( string $account_name ): string {
		$account_name = strtolower( trim( $account_name ) );
		return preg_match( '/^[a-z0-9][a-z0-9._-]*$/', $account_name ) ? $account_name : '';
	}

	/**
	 * @return string|null|false Scope key, null for site, or false when invalid.
	 */
	protected function named_account_scope( string $owner_type, int $owner_id ) {
		if ( self::AUTH_SCOPE_SITE === $owner_type ) {
			return null;
		}
		if ( $owner_id <= 0 || ( ! $this->is_builtin_auth_owner_type( $owner_type ) && ! $this->is_registered_auth_owner_type( $owner_type ) ) ) {
			return false;
		}
		return $owner_type . ':' . $owner_id;
	}

	protected function is_builtin_auth_owner_type( string $owner_type ): bool {
		return in_array( $owner_type, array( self::AUTH_SCOPE_SITE, self::AUTH_SCOPE_USER, self::AUTH_SCOPE_AGENT ), true );
	}

	private function is_registered_auth_owner_type( string $owner_type ): bool {
		if ( $this->is_builtin_auth_owner_type( $owner_type ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $owner_type ) ) {
			return false;
		}

		/**
		 * Register custom owner types for named auth accounts.
		 *
		 * @param mixed $owner_types Array of extra owner type slugs; non-arrays and built-ins are ignored.
		 */
		$owner_types = apply_filters( 'datamachine_auth_owner_types', array() );
		return is_array( $owner_types ) && in_array( $owner_type, $owner_types, true );
	}

	/**
	 * Get OAuth account data directly from options.
	 *
	 * Automatically decrypts any encrypted fields from the site account.
	 *
	 * @return array Account data or empty array
	 */
	public function get_account(): array {
		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$provider_data = $all_auth_data[ $this->provider_slug ] ?? array();

		$account = $provider_data['account'] ?? array();
		return $this->decrypt_fields( $account );
	}

	/**
	 * Get the policy-resolved OAuth account for an execution context.
	 *
	 * This method is the explicit opt-in surface for scope-policy resolution with
	 * legacy site-account fallback. Use named scope methods when a missing scoped
	 * account must remain missing instead of falling back to site credentials.
	 *
	 * @since 0.136.0
	 *
	 * @param array $context Optional principal context, e.g. user_id or agent_id.
	 * @return array|null Decrypted account data, or null if no account resolves.
	 */
	public function get_account_for_policy_context( array $context = array() ): ?array {
		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$provider_data = $all_auth_data[ $this->provider_slug ] ?? array();
		$scope         = $this->get_principal_scope( $context, 'account' );

		if ( null !== $scope ) {
			$scoped_account = $provider_data['principals'][ $scope ]['account'] ?? array();
			if ( ! empty( $scoped_account ) && is_array( $scoped_account ) ) {
				return $this->decrypt_fields( $scoped_account );
			}
		}

		$account = $provider_data['account'] ?? array();
		if ( ! is_array( $account ) || empty( $account ) ) {
			return null;
		}

		return $this->decrypt_fields( $account );
	}

	/**
	 * Get OAuth configuration keys directly from options.
	 *
	 * Automatically decrypts any encrypted fields; unencrypted or undecryptable
	 * secret fields are withheld as null.
	 *
	 * @return array Configuration data or empty array
	 */
	public function get_config( array $context = array() ): array {
		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$provider_data = $all_auth_data[ $this->provider_slug ] ?? array();
		$scope         = $this->get_principal_scope( $context, 'config' );

		if ( null !== $scope ) {
			$scoped_config = $provider_data['principals'][ $scope ]['config'] ?? array();
			if ( ! empty( $scoped_config ) && is_array( $scoped_config ) ) {
				return $this->decrypt_fields( $scoped_config );
			}
		}

		$config = $provider_data['config'] ?? array();
		return $this->decrypt_fields( $config );
	}

	/**
	 * Store OAuth account data directly in options.
	 *
	 * Sensitive fields are automatically encrypted before storage.
	 *
	 * @param array $data Account data to store
	 * @return bool True on success
	 */
	public function save_account( array $data ): bool {
		return $this->store_account_for_scope( $data, null );
	}

	/**
	 * Merge partial account data into the policy-resolved OAuth account slot.
	 *
	 * This method preserves omitted fields. It writes to the site/user/agent slot
	 * selected by the supplied context, but reads only that exact slot before
	 * merging so a missing scoped account does not pull
	 * values from the legacy site fallback.
	 *
	 * Use `save_account()` for full replacement, especially initial authorization
	 * or re-consent flows. Use this method for token refreshes and other partial
	 * account updates.
	 *
	 * @since 0.132.0
	 *
	 * @param array $patch Partial account data to merge.
	 * @param array $context Optional principal context, e.g. user_id or agent_id.
	 * @return bool True on successful write, false on storage failure.
	 */
	public function update_account( array $patch, array $context = array() ): bool {
		$scope    = $this->get_principal_scope( $context, 'account' );
		$existing = $this->get_stored_account_for_scope( $scope );

		return $this->store_account_for_scope( array_merge( $existing, $patch ), $scope );
	}

	/**
	 * Store OAuth configuration keys directly in options.
	 *
	 * Sensitive fields are automatically encrypted before storage.
	 *
	 * @param array $data Configuration data to store
	 * @param array $context Optional principal context. Config writes only scope when context is explicit.
	 * @return bool True on success
	 */
	public function save_config( array $data, array $context = array() ): bool {
		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		if ( ! isset( $all_auth_data[ $this->provider_slug ] ) ) {
			$all_auth_data[ $this->provider_slug ] = array();
		}

		$scope = $this->get_principal_scope( $context, 'config' );
		if ( null !== $scope ) {
			if ( ! isset( $all_auth_data[ $this->provider_slug ]['principals'] ) || ! is_array( $all_auth_data[ $this->provider_slug ]['principals'] ) ) {
				$all_auth_data[ $this->provider_slug ]['principals'] = array();
			}
			$all_auth_data[ $this->provider_slug ]['principals'][ $scope ]['config'] = $this->encrypt_fields( $data );
		} else {
			$all_auth_data[ $this->provider_slug ]['config'] = $this->encrypt_fields( $data );
		}

		return update_site_option( 'datamachine_auth_data', $all_auth_data );
	}

	/**
	 * Clear OAuth account data from options.
	 *
	 * @return bool True on success
	 */
	public function clear_account(): bool {
		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );

		if ( isset( $all_auth_data[ $this->provider_slug ]['account'] ) ) {
			unset( $all_auth_data[ $this->provider_slug ]['account'] );
			return update_site_option( 'datamachine_auth_data', $all_auth_data );
		}
		return true;
	}

	/**
	 * Read the exact stored account slot for merge updates.
	 *
	 * This does not fall back from a scoped principal slot to the site account.
	 * Partial updates must not copy site
	 * credentials into a user or agent slot just because the scoped slot is empty.
	 *
	 * @since 0.132.0
	 *
	 * @param string|null $scope Principal scope key (`user:<id>` or `agent:<id>`), or null for site account.
	 * @return array<string,mixed> Decrypted account data, or an empty array when none exists.
	 */
	private function get_stored_account_for_scope( ?string $scope ): array {
		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$provider_data = $all_auth_data[ $this->provider_slug ] ?? array();
		$account       = null === $scope
			? ( $provider_data['account'] ?? array() )
			: ( $provider_data['principals'][ $scope ]['account'] ?? array() );

		if ( ! is_array( $account ) ) {
			return array();
		}

		$decrypted = $this->decrypt_fields( $account );
		if ( null !== $this->last_decryption_error ) {
			// The envelope cannot be read under the current key. Merge updates
			// must not overwrite it with nulls: keep the stored bytes so the
			// credential stays recoverable if the auth salt is ever restored.
			// Encrypted envelopes pass through encrypt_fields() untouched.
			return $account;
		}

		return $decrypted;
	}

	/**
	 * Store account data in the exact site or principal scope slot.
	 *
	 * @since 0.132.0
	 *
	 * @param array<string,mixed> $account Account data to store.
	 * @param string|null         $scope   Principal scope key, or null for the site account.
	 * @return bool True on successful write, false on storage failure.
	 */
	private function store_account_for_scope( array $account, ?string $scope ): bool {
		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		if ( ! isset( $all_auth_data[ $this->provider_slug ] ) || ! is_array( $all_auth_data[ $this->provider_slug ] ) ) {
			$all_auth_data[ $this->provider_slug ] = array();
		}

		if ( null !== $scope ) {
			if ( ! isset( $all_auth_data[ $this->provider_slug ]['principals'] ) || ! is_array( $all_auth_data[ $this->provider_slug ]['principals'] ) ) {
				$all_auth_data[ $this->provider_slug ]['principals'] = array();
			}
			$all_auth_data[ $this->provider_slug ]['principals'][ $scope ]['account'] = $this->encrypt_fields( $account );
		} else {
			$all_auth_data[ $this->provider_slug ]['account'] = $this->encrypt_fields( $account );
		}

		return update_site_option( 'datamachine_auth_data', $all_auth_data );
	}

	// -------------------------------------------------------------------------
	// Per-user account API
	//
	// These methods provide a deliberate, no-fallback per-user storage surface
	// for callers that operate on a specific human user's credentials. They
	// share the same underlying storage layout as the principal-scoped API
	// (`principals[user:<id>][account]`) so an account written via either
	// surface is readable through the other.
	//
	// These methods never consult the
	// provider's scope policy and never fall back to site-wide storage when
	// no per-user account exists. A missing per-user account always returns
	// `null`.
	// -------------------------------------------------------------------------

	/**
	 * Get the OAuth account for a specific user.
	 *
	 * Sensitive fields are decrypted on read. Returns `null` when no per-user
	 * account exists for this provider+user — there is intentionally no
	 * fallback to site-wide storage so callers cannot accidentally cross
	 * user boundaries.
	 *
	 * Resolution order:
	 *   1. `datamachine_resolve_oauth_account_for_user` filter — platform
	 *      plugins return a non-null array to short-circuit with their own
	 *      per-user storage layer (custom table, encrypted blob, etc.).
	 *   2. Default user-meta-equivalent storage at
	 *      `principals[user:<id>][account]`.
	 *   3. Return null if neither yielded an account.
	 *
	 * @since 0.123.0
	 *
	 * @param int $user_id Target user ID. Must be a positive integer.
	 * @return array|null Decrypted account data, or null if no account exists.
	 */
	public function get_account_for_user( int $user_id ): ?array {
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return null;
		}

		/**
		 * Filter the resolution of an OAuth account for a given user.
		 *
		 * Platform plugins can return a non-null array to plug in their own
		 * per-user credential storage (custom table, external KMS, encrypted
		 * blob, etc.) without touching core. Returning null lets the default
		 * storage path run.
		 *
		 * The filter fires BEFORE the default lookup. The filter result is
		 * NOT passed through decrypt_fields() — platform plugins are
		 * responsible for returning already-decrypted account data in the
		 * canonical shape (access_token, refresh_token, scope, expires_at,
		 * etc. as plaintext).
		 *
		 * @since 0.123.0
		 *
		 * @param array|null $account     Resolved account, or null to fall through.
		 * @param string     $provider    Provider slug (e.g. registered handler slug).
		 * @param int        $user_id     Target user ID.
		 */
		$resolved = apply_filters(
			'datamachine_resolve_oauth_account_for_user',
			null,
			$this->provider_slug,
			$user_id
		);

		if ( is_array( $resolved ) && ! empty( $resolved ) ) {
			$this->log_per_user_account_read( $user_id, 'filter' );
			return $resolved;
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$provider_data = $all_auth_data[ $this->provider_slug ] ?? array();
		$scope_key     = 'user:' . $user_id;
		$account       = $provider_data['principals'][ $scope_key ]['account'] ?? null;

		if ( ! is_array( $account ) || empty( $account ) ) {
			return null;
		}

		$this->log_per_user_account_read( $user_id, 'default' );
		return $this->decrypt_fields( $account );
	}

	/**
	 * Emit an audit log entry for a successful per-user account resolution.
	 *
	 * Only successful resolves are logged — failed lookups would dwarf real
	 * signal during normal "no account exists yet" probes. The token itself
	 * is NEVER logged, at any level.
	 *
	 * @since 0.123.0
	 *
	 * @param int    $user_id Resolved user ID.
	 * @param string $source  Resolution source — 'filter' or 'default'.
	 */
	private function log_per_user_account_read( int $user_id, string $source ): void {
		if ( ! function_exists( 'do_action' ) ) {
			return;
		}

		do_action(
			'datamachine_log',
			'debug',
			'OAuth: Per-user account resolved',
			array(
				'provider' => $this->provider_slug,
				'user_id'  => $user_id,
				'source'   => $source,
			)
		);
	}

	/**
	 * Save the OAuth account for a specific user.
	 *
	 * Sensitive fields are encrypted before storage. Stores under the same
	 * `principals[user:<id>][account]` slot used by the scope-aware
	 * `save_account()` path so the two surfaces stay in sync.
	 *
	 * @since 0.123.0
	 *
	 * @param int   $user_id Target user ID. Must be a positive integer.
	 * @param array $account Account data to store. Must include `access_token`
	 *                       for the credential to be useful.
	 * @return bool True on successful write, false on invalid input or storage failure.
	 */
	public function save_account_for_user( int $user_id, array $account ): bool {
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return false;
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		if ( ! isset( $all_auth_data[ $this->provider_slug ] ) || ! is_array( $all_auth_data[ $this->provider_slug ] ) ) {
			$all_auth_data[ $this->provider_slug ] = array();
		}
		if ( ! isset( $all_auth_data[ $this->provider_slug ]['principals'] ) || ! is_array( $all_auth_data[ $this->provider_slug ]['principals'] ) ) {
			$all_auth_data[ $this->provider_slug ]['principals'] = array();
		}

		$scope_key = 'user:' . $user_id;
		$all_auth_data[ $this->provider_slug ]['principals'][ $scope_key ]['account'] = $this->encrypt_fields( $account );

		return update_site_option( 'datamachine_auth_data', $all_auth_data );
	}

	/**
	 * Merge partial account data into a specific user's OAuth account.
	 *
	 * @since 0.132.0
	 *
	 * @param int   $user_id Target user ID. Must be a positive integer.
	 * @param array $patch   Partial account data to merge.
	 * @return bool True on successful write, false on invalid input or storage failure.
	 */
	public function update_account_for_user( int $user_id, array $patch ): bool {
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return false;
		}

		$scope_key = 'user:' . $user_id;
		$existing  = $this->get_stored_account_for_scope( $scope_key );
		return $this->store_account_for_scope( array_merge( $existing, $patch ), $scope_key );
	}

	/**
	 * Delete the OAuth account for a specific user.
	 *
	 * Returns true when the per-user slot existed and was removed, or when
	 * there was nothing to remove (idempotent). Returns false only on
	 * invalid input or a storage failure.
	 *
	 * @since 0.123.0
	 *
	 * @param int $user_id Target user ID. Must be a positive integer.
	 * @return bool True on success (including no-op deletes), false on invalid input or storage failure.
	 */
	public function delete_account_for_user( int $user_id ): bool {
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return false;
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$scope_key     = 'user:' . $user_id;

		if ( ! isset( $all_auth_data[ $this->provider_slug ]['principals'][ $scope_key ] ) ) {
			return true; // Idempotent: nothing to delete.
		}

		unset( $all_auth_data[ $this->provider_slug ]['principals'][ $scope_key ] );

		return update_site_option( 'datamachine_auth_data', $all_auth_data );
	}

	// -------------------------------------------------------------------------
	// Per-agent account API
	//
	// These methods provide a deliberate, no-fallback per-agent storage surface
	// for callers that operate on credentials delegated to a specific agent.
	// They share the same underlying storage layout as the principal-scoped API
	// (`principals[agent:<id>][account]`) so an account written via either
	// surface is readable through the other.
	// -------------------------------------------------------------------------

	/**
	 * Get the OAuth account for a specific agent.
	 *
	 * Sensitive fields are decrypted on read. Returns `null` when no per-agent
	 * account exists for this provider+agent — there is intentionally no fallback
	 * to site-wide storage.
	 *
	 * @since 0.129.0
	 *
	 * @param int $agent_id Target agent ID. Must be a positive integer.
	 * @return array|null Decrypted account data, or null if no account exists.
	 */
	public function get_account_for_agent( int $agent_id ): ?array {
		$agent_id = absint( $agent_id );
		if ( $agent_id <= 0 ) {
			return null;
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$provider_data = $all_auth_data[ $this->provider_slug ] ?? array();
		$scope_key     = 'agent:' . $agent_id;
		$account       = $provider_data['principals'][ $scope_key ]['account'] ?? null;

		if ( ! is_array( $account ) || empty( $account ) ) {
			return null;
		}

		return $this->decrypt_fields( $account );
	}

	/**
	 * Save the OAuth account for a specific agent.
	 *
	 * Sensitive fields are encrypted before storage. Stores under the same
	 * `principals[agent:<id>][account]` slot used by the scope-aware
	 * `save_account()` path so the two surfaces stay in sync.
	 *
	 * @since 0.129.0
	 *
	 * @param int   $agent_id Target agent ID. Must be a positive integer.
	 * @param array $account Account data to store.
	 * @return bool True on successful write, false on invalid input or storage failure.
	 */
	public function save_account_for_agent( int $agent_id, array $account ): bool {
		$agent_id = absint( $agent_id );
		if ( $agent_id <= 0 ) {
			return false;
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		if ( ! isset( $all_auth_data[ $this->provider_slug ] ) || ! is_array( $all_auth_data[ $this->provider_slug ] ) ) {
			$all_auth_data[ $this->provider_slug ] = array();
		}
		if ( ! isset( $all_auth_data[ $this->provider_slug ]['principals'] ) || ! is_array( $all_auth_data[ $this->provider_slug ]['principals'] ) ) {
			$all_auth_data[ $this->provider_slug ]['principals'] = array();
		}

		$scope_key = 'agent:' . $agent_id;
		$all_auth_data[ $this->provider_slug ]['principals'][ $scope_key ]['account'] = $this->encrypt_fields( $account );

		return update_site_option( 'datamachine_auth_data', $all_auth_data );
	}

	/**
	 * Merge partial account data into a specific agent's OAuth account.
	 *
	 * @since 0.132.0
	 *
	 * @param int   $agent_id Target agent ID. Must be a positive integer.
	 * @param array $patch    Partial account data to merge.
	 * @return bool True on successful write, false on invalid input or storage failure.
	 */
	public function update_account_for_agent( int $agent_id, array $patch ): bool {
		$agent_id = absint( $agent_id );
		if ( $agent_id <= 0 ) {
			return false;
		}

		$scope_key = 'agent:' . $agent_id;
		$existing  = $this->get_stored_account_for_scope( $scope_key );
		return $this->store_account_for_scope( array_merge( $existing, $patch ), $scope_key );
	}

	/**
	 * Delete the OAuth account for a specific agent.
	 *
	 * Returns true when the per-agent slot existed and was removed, or when there
	 * was nothing to remove (idempotent). Returns false only on invalid input or a
	 * storage failure.
	 *
	 * @since 0.129.0
	 *
	 * @param int $agent_id Target agent ID. Must be a positive integer.
	 * @return bool True on success (including no-op deletes), false on invalid input or storage failure.
	 */
	public function delete_account_for_agent( int $agent_id ): bool {
		$agent_id = absint( $agent_id );
		if ( $agent_id <= 0 ) {
			return false;
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		$scope_key     = 'agent:' . $agent_id;

		if ( ! isset( $all_auth_data[ $this->provider_slug ]['principals'][ $scope_key ] ) ) {
			return true; // Idempotent: nothing to delete.
		}

		unset( $all_auth_data[ $this->provider_slug ]['principals'][ $scope_key ] );

		return update_site_option( 'datamachine_auth_data', $all_auth_data );
	}

	/**
	 * Get the authenticated username for this provider.
	 *
	 * All providers should store username under the canonical 'username'
	 * key in account data. Override only if the provider stores it
	 * elsewhere (e.g. in config rather than account).
	 *
	 * @since 0.2.7
	 * @return string|null Username or null if not available
	 */
	public function get_username(): ?string {
		$account = $this->get_account();
		return ! empty( $account['username'] ) ? $account['username'] : null;
	}

	/**
	 * Get account details for display (Optional)
	 *
	 * @return array|null Account details or null
	 */
	public function get_account_details(): ?array {
		return $this->get_account();
	}

	/**
	 * Resolve the current credential scope.
	 *
	 * Agent context wins over user context so delegated agent execution cannot
	 * accidentally read a broader owner credential when an agent credential exists.
	 * Returning null intentionally preserves site-level behavior.
	 *
	 * @param array $context Optional explicit principal context.
	 * @param string $credential_type Credential type: account or config.
	 * @return string|null Scope key such as agent:12 or user:34, or null.
	 */
	protected function get_principal_scope( array $context = array(), string $credential_type = 'account' ): ?string {
		$policy = $this->get_auth_scope_policy( $credential_type, $context );
		if ( self::AUTH_SCOPE_SITE === $policy ) {
			return null;
		}

		$agent_id = isset( $context['agent_id'] ) ? absint( $context['agent_id'] ) : 0;
		if ( $agent_id > 0 && in_array( $policy, array( self::AUTH_SCOPE_AGENT, self::AUTH_SCOPE_PRINCIPAL ), true ) ) {
			return 'agent:' . $agent_id;
		}

		$user_id = isset( $context['user_id'] ) ? absint( $context['user_id'] ) : 0;
		if ( $user_id > 0 && in_array( $policy, array( self::AUTH_SCOPE_USER, self::AUTH_SCOPE_PRINCIPAL ), true ) ) {
			return 'user:' . $user_id;
		}

		if ( class_exists( PermissionHelper::class ) ) {
			$agent_id = absint( PermissionHelper::get_acting_agent_id() );
			if ( $agent_id > 0 && in_array( $policy, array( self::AUTH_SCOPE_AGENT, self::AUTH_SCOPE_PRINCIPAL ), true ) ) {
				return 'agent:' . $agent_id;
			}

			$user_id = absint( PermissionHelper::acting_user_id() );
			if ( $user_id > 0 && in_array( $policy, array( self::AUTH_SCOPE_USER, self::AUTH_SCOPE_PRINCIPAL ), true ) ) {
				return 'user:' . $user_id;
			}
		}

		if ( function_exists( 'get_current_user_id' ) ) {
			$user_id = absint( get_current_user_id() );
			if ( $user_id > 0 && in_array( $policy, array( self::AUTH_SCOPE_USER, self::AUTH_SCOPE_PRINCIPAL ), true ) ) {
				return 'user:' . $user_id;
			}
		}

		return null;
	}

	/**
	 * Return the credential scope policy for this provider.
	 *
	 * The default preserves existing site-wide behavior for all providers. Providers
	 * that represent a human browser/session identity can opt into user, agent, or
	 * principal scoping by overriding this method or using the filter.
	 *
	 * @param string $credential_type Credential type: account or config.
	 * @param array  $context Optional explicit principal context.
	 * @return string One of site, user, agent, principal.
	 */
	protected function get_auth_scope_policy( string $credential_type = 'account', array $context = array() ): string {
		$policy = self::AUTH_SCOPE_SITE;

		if ( function_exists( 'apply_filters' ) ) {
			$policy = (string) apply_filters(
				'datamachine_auth_scope_policy',
				$policy,
				$this->provider_slug,
				$credential_type,
				$context,
				$this
			);
		}

		$allowed = array(
			self::AUTH_SCOPE_SITE,
			self::AUTH_SCOPE_USER,
			self::AUTH_SCOPE_AGENT,
			self::AUTH_SCOPE_PRINCIPAL,
		);

		return in_array( $policy, $allowed, true ) ? $policy : self::AUTH_SCOPE_SITE;
	}

	// -------------------------------------------------------------------------
	// Encryption
	// -------------------------------------------------------------------------

	/**
	 * Decryption failure recorded by the most recent decrypt_fields() pass.
	 *
	 * Non-null means at least one stored envelope could not be decrypted — most
	 * commonly because wp_salt('auth') changed after the credential was stored.
	 * Affected fields are returned as null so the envelope is never handed to a
	 * consumer. Callers that surface errors should check this after a read,
	 * before treating a missing credential as simply unconfigured.
	 *
	 * @since 0.177.0
	 * @var \WP_Error|null
	 */
	private ?\WP_Error $last_decryption_error = null;

	/** @var array<string, \WP_Error> Failures by field from the most recent read. */
	private array $decryption_errors = array();

	/**
	 * Get the first decryption failure recorded by the most recent credential read.
	 *
	 * @since 0.177.0
	 * @return \WP_Error|null Error when a stored credential was withheld.
	 */
	public function get_last_decryption_error(): ?\WP_Error {
		return $this->last_decryption_error;
	}

	/**
	 * Get the recorded decryption failure for a specific field.
	 *
	 * @param string $field Field to check.
	 */
	public function get_field_decryption_error( string $field ): ?\WP_Error {
		return $this->decryption_errors[ $field ] ?? null;
	}

	/**
	 * Prepare legacy three-part envelopes for the one-time storage migration.
	 *
	 * @param array $data Stored auth data, including all providers and scopes.
	 * @param bool  $rewrap Whether to replace recoverable envelopes or only count them.
	 * @return array{data: array, legacy_found: int, rewrapped: int, undecryptable: int}
	 */
	public static function upgrade_legacy_envelopes( array $data, bool $rewrap = true ): array {
		$key    = function_exists( 'wp_salt' ) ? self::key_from_salt( wp_salt( 'auth' ) ) : null;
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

	/**
	 * Report which stored credentials can no longer be decrypted.
	 *
	 * Runs across every provider at once, so it derives the key itself rather
	 * than asking an instance: key derivation is provider-independent — the
	 * same wp_salt('auth') for all of them.
	 *
	 * Every envelope is settled by comparing its key fingerprint, with no
	 * decryption attempted. A secret field holding a value that is not an
	 * envelope, or an envelope without a valid fingerprint, is counted as
	 * undecryptable because reads fail closed on it.
	 *
	 * Legacy counts are a subset of the undecryptable counts while readers
	 * refuse unfingerprinted envelopes.
	 *
	 * Reports counts and provider slugs only. No secret material, and no
	 * envelope, is returned.
	 *
	 * @since 0.177.0
	 * @return array{has_credentials: bool, undecryptable_counts: array<string, int>, legacy_counts: array<string, int>}
	 */
	public static function audit_stored_credentials(): array {
		$result = array(
			'has_credentials'      => false,
			'undecryptable_counts' => array(),
			'legacy_counts'        => array(),
		);

		if ( ! function_exists( 'get_site_option' ) || ! function_exists( 'wp_salt' ) ) {
			return $result;
		}

		$all_auth_data = get_site_option( 'datamachine_auth_data', array() );
		if ( ! is_array( $all_auth_data ) ) {
			return $result;
		}

		$fingerprint = self::fingerprint_for_key( self::key_from_salt( wp_salt( 'auth' ) ) );

		foreach ( $all_auth_data as $provider_slug => $provider_data ) {
			if ( ! is_array( $provider_data ) ) {
				continue;
			}

			if ( self::provider_slot_holds_credentials( $provider_data ) ) {
				$result['has_credentials'] = true;
			}

			$undecryptable = 0;
			$legacy        = 0;
			$secret_fields = array_fill_keys( self::audited_secret_fields( (string) $provider_slug ), true );
			self::count_undecryptable_values( $provider_data, '', $secret_fields, $fingerprint, $undecryptable, $legacy );

			if ( $legacy > 0 ) {
				$result['legacy_counts'][ (string) $provider_slug ] = $legacy;
			}

			if ( $undecryptable > 0 ) {
				$result['undecryptable_counts'][ (string) $provider_slug ] = $undecryptable;
			}
		}

		return $result;
	}

	/**
	 * Whether a provider slot holds anything worth auditing.
	 *
	 * @since 0.177.0
	 * @param array $provider_data One provider's stored auth data.
	 * @return bool
	 */
	private static function provider_slot_holds_credentials( array $provider_data ): bool {
		foreach ( array( 'account', 'accounts', 'config' ) as $slot ) {
			if ( ! empty( $provider_data[ $slot ] ) && is_array( $provider_data[ $slot ] ) ) {
				return true;
			}
		}

		foreach ( (array) ( $provider_data['principals'] ?? array() ) as $scoped ) {
			if ( is_array( $scoped ) && self::provider_slot_holds_credentials( $scoped ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Secret field names audited for a provider slot.
	 *
	 * @since 0.177.0
	 * @param string $provider_slug Provider slug.
	 * @return array<string>
	 */
	private static function audited_secret_fields( string $provider_slug ): array {
		$fields = self::ENCRYPTED_FIELDS;
		if ( function_exists( 'apply_filters' ) ) {
			$fields = apply_filters( 'datamachine_auth_encrypted_fields', $fields, $provider_slug );
		}
		return array_map( 'strval', (array) $fields );
	}

	/**
	 * Count stored secrets the current key cannot open, walking nested auth data.
	 *
	 * An envelope counts when its fingerprint is missing, malformed, or belongs
	 * to another key. A non-empty secret field without the envelope prefix
	 * counts too: it is not encrypted, so reads withhold it.
	 *
	 * @since 0.177.0
	 * @param mixed               $value         Node in the stored auth structure.
	 * @param string              $field         Key under which the node is stored.
	 * @param array<string, true> $secret_fields Secret field names, as keys.
	 * @param string              $fingerprint   Fingerprint of the current key.
	 * @param int                 $count         Running total, by reference.
	 * @param int                 $legacy        Legacy subset of the total, by reference.
	 */
	private static function count_undecryptable_values( mixed $value, string $field, array $secret_fields, string $fingerprint, int &$count, int &$legacy ): void {
		if ( is_array( $value ) ) {
			foreach ( $value as $child_field => $child ) {
				self::count_undecryptable_values( $child, (string) $child_field, $secret_fields, $fingerprint, $count, $legacy );
			}
			return;
		}

		if ( ! is_string( $value ) ) {
			return;
		}

		if ( ! str_starts_with( $value, self::ENCRYPTION_PREFIX ) ) {
			if ( '' !== $value && isset( $secret_fields[ $field ] ) ) {
				++$count;
			}
			return;
		}

		$parts = explode( ':', substr( $value, strlen( self::ENCRYPTION_PREFIX ) ), 4 );
		if ( 3 === count( $parts ) ) {
			++$legacy;
		}
		if ( 4 !== count( $parts ) || ! hash_equals( $fingerprint, strtolower( $parts[3] ) ) ) {
			++$count;
		}
	}

	/**
	 * Get the list of field names that should be encrypted at rest.
	 *
	 * Combines the built-in ENCRYPTED_FIELDS constant with any additions
	 * from the `datamachine_auth_encrypted_fields` filter.
	 *
	 * @since 0.88.0
	 * @return array<string> Field names to encrypt.
	 */
	protected function get_encrypted_fields(): array {
		$fields = self::ENCRYPTED_FIELDS;

		/**
		 * Filters the list of auth data fields that are encrypted at rest.
		 *
		 * Providers can add custom field names that contain sensitive data
		 * (e.g. non-standard token field names used by specific OAuth1 flows).
		 *
		 * @since 0.88.0
		 *
		 * @param array  $fields        Default list of field names.
		 * @param string $provider_slug The provider this applies to.
		 */
		if ( function_exists( 'apply_filters' ) ) {
			$fields = apply_filters( 'datamachine_auth_encrypted_fields', $fields, $this->provider_slug );
		}

		return $fields;
	}

	/**
	 * Encrypt sensitive fields in a data array before storage.
	 *
	 * Only encrypts fields listed in get_encrypted_fields() that have
	 * non-empty string values and are not already encrypted.
	 *
	 * @since 0.88.0
	 * @param array $data Raw data array.
	 * @return array Data with sensitive fields encrypted.
	 */
	protected function encrypt_fields( array $data ): array {
		foreach ( $this->get_encrypted_fields() as $field ) {
			if ( isset( $data[ $field ] ) && is_string( $data[ $field ] ) && '' !== $data[ $field ] ) {
				// Don't double-encrypt values that already carry the envelope.
				if ( str_starts_with( $data[ $field ], self::ENCRYPTION_PREFIX ) ) {
					continue;
				}
				$encrypted = $this->encrypt_value( $data[ $field ] );
				if ( null !== $encrypted ) {
					$data[ $field ] = $encrypted;
				}
			}
		}
		return $data;
	}

	/**
	 * Decrypt sensitive fields in a data array after retrieval.
	 *
	 * Every non-empty string in an encrypted field must carry the encryption
	 * envelope. A value without it is not encrypted and fails closed exactly
	 * like an envelope that cannot be decrypted: the field becomes null and the
	 * error is recorded for get_last_decryption_error(). The stored value is
	 * never returned as the field value.
	 *
	 * @since 0.88.0
	 * @param array $data Stored data array.
	 * @return array Data with sensitive fields decrypted, or null where decryption failed.
	 */
	protected function decrypt_fields( array $data ): array {
		$this->last_decryption_error = null;
		$this->decryption_errors     = array();
		foreach ( $this->get_encrypted_fields() as $field ) {
			if ( ! isset( $data[ $field ] ) || ! is_string( $data[ $field ] ) || '' === $data[ $field ] ) {
				continue;
			}

			$this->last_decryption_error = null;
			if ( ! str_starts_with( $data[ $field ], self::ENCRYPTION_PREFIX ) ) {
				$data[ $field ] = null;
				$this->record_decryption_error(
					'datamachine_auth_decrypt_failed',
					__( 'A stored credential is not encrypted and was withheld. Re-authenticate the affected connection to store it encrypted.', 'data-machine' )
				);
			} else {
				// Fail closed: never hand the stored envelope to a consumer.
				$data[ $field ] = $this->decrypt_value( $data[ $field ] );
			}

			if ( null !== $this->last_decryption_error ) {
				$this->decryption_errors[ $field ] = $this->last_decryption_error;
			}
		}
		$this->last_decryption_error = $this->decryption_errors ? reset( $this->decryption_errors ) : null;
		return $data;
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
	private function encrypt_value( string $plaintext ): ?string {
		$key = $this->derive_encryption_key();
		if ( null === $key ) {
			return null;
		}

		$envelope = self::encrypt_with_key( $plaintext, $key );
		if ( null === $envelope ) {
			$this->log_encryption_error( 'Encryption failed' );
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
		$iv_length = openssl_cipher_iv_length( self::CIPHER_ALGO );
		$iv        = openssl_random_pseudo_bytes( $iv_length );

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
	private function decrypt_value( string $envelope ): ?string {
		$key = $this->derive_encryption_key();
		if ( null === $key ) {
			$this->record_decryption_error(
				'datamachine_auth_decrypt_failed',
				__( 'A stored credential could not be decrypted because the encryption key could not be derived.', 'data-machine' )
			);
			return null;
		}

		// Strip prefix and split into iv:tag:ciphertext:fingerprint.
		$payload = substr( $envelope, strlen( self::ENCRYPTION_PREFIX ) );
		$parts   = explode( ':', $payload, 4 );

		if ( 3 === count( $parts ) ) {
			$this->record_decryption_error(
				'datamachine_auth_decrypt_failed',
				__( 'A stored credential uses a legacy envelope and was withheld. Run `wp datamachine migrate run --id=auth.legacy-envelopes` to upgrade it, or re-authenticate if it cannot be recovered.', 'data-machine' )
			);
			return null;
		}

		if ( 4 !== count( $parts ) ) {
			$this->log_encryption_error( 'Malformed encryption envelope: missing key fingerprint' );
			$this->record_decryption_error(
				'datamachine_auth_decrypt_failed',
				__( 'A stored credential envelope is malformed and cannot be decrypted.', 'data-machine' )
			);
			return null;
		}

		$fingerprint = strtolower( $parts[3] );
		if ( ! ctype_xdigit( $fingerprint ) || strlen( $fingerprint ) !== 2 * self::KEY_FINGERPRINT_LENGTH ) {
			$this->log_encryption_error( 'Malformed encryption envelope: invalid key fingerprint' );
			$this->record_decryption_error(
				'datamachine_auth_decrypt_failed',
				__( 'A stored credential envelope is malformed and cannot be decrypted.', 'data-machine' )
			);
			return null;
		}

		if ( ! hash_equals( self::fingerprint_for_key( $key ), $fingerprint ) ) {
			$this->log_encryption_error( 'Key fingerprint mismatch: credential was encrypted under a different key generation' );
			$this->record_decryption_error(
				'datamachine_auth_key_mismatch',
				__( 'A stored credential was encrypted under a different key — the site auth salt may have changed. Re-authenticate the affected connection to restore access.', 'data-machine' )
			);
			// Refuse before attempting decryption: no key under this
			// generation can open the envelope, and trying leaks nothing.
			return null;
		}

		$decoded = self::decode_envelope_payload( $parts );
		if ( null === $decoded ) {
			$this->log_encryption_error( 'Malformed encryption envelope: invalid encoding or field lengths' );
			$this->record_decryption_error(
				'datamachine_auth_decrypt_failed',
				__( 'A stored credential envelope is malformed and cannot be decrypted.', 'data-machine' )
			);
			return null;
		}

		$plaintext = openssl_decrypt( $decoded[2], self::CIPHER_ALGO, $key, OPENSSL_RAW_DATA, $decoded[0], $decoded[1] );
		if ( false === $plaintext ) {
			$this->log_encryption_error( 'Decryption failed (wrong key or corrupted data)' );
			$this->record_decryption_error(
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
	private static function fingerprint_for_key( string $key ): string {
		return substr( bin2hex( hash( 'sha256', $key, true ) ), 0, 2 * self::KEY_FINGERPRINT_LENGTH );
	}

	/**
	 * The WordPress auth salt the encryption key is derived from.
	 *
	 * Exists as a seam so tests can control the salt without redefining the
	 * global wp_salt(). A global function stub cannot be relied on: when this
	 * suite runs with WordPress loaded, the real wp_salt() is already defined,
	 * the stub is skipped, and wp_salt() additionally caches its result for the
	 * process — so salt rotation could not be exercised at all.
	 *
	 * @return string|null The salt, or null when WordPress is unavailable.
	 */
	protected function auth_salt(): ?string {
		return function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : null;
	}

	/**
	 * Record the decryption failure for the field currently being read.
	 *
	 * @since 0.177.0
	 * @param string $code Error code.
	 * @param string $message Error message.
	 */
	private function record_decryption_error( string $code, string $message ): void {
		if ( null === $this->last_decryption_error ) {
			$this->last_decryption_error = new \WP_Error( $code, $message );
		}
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
	private function derive_encryption_key(): ?string {
		$salt = $this->auth_salt();
		if ( null === $salt ) {
			return null;
		}

		// wp_salt() returns resolved material, even when the config uses placeholders.
		$auth_key  = defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '';
		$auth_salt = defined( 'AUTH_SALT' ) ? (string) AUTH_SALT : '';
		if ( '' === $auth_key || '' === $auth_salt || 'put your unique phrase here' === $auth_key || 'put your unique phrase here' === $auth_salt ) {
			$this->log_encryption_error(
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
	private static function key_from_salt( string $salt ): string {
		return hash( 'sha256', $salt . 'datamachine-oauth', true );
	}

	/**
	 * Log an encryption-related error via the datamachine_log action.
	 *
	 * @since 0.88.0
	 * @param string $message Error message.
	 */
	private function log_encryption_error( string $message ): void {
		if ( function_exists( 'do_action' ) ) {
			do_action(
				'datamachine_log',
				'error',
				'OAuth Encryption: ' . $message,
				array( 'provider' => $this->provider_slug )
			);
		}
	}
}
