<?php
/**
 * QuickBooks Online OAuth 2.0 for explicitly named, site-owned companies.
 *
 * @package DataMachineBusiness
 */

namespace DataMachineBusiness\OAuth\Providers;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\HttpClient;
use DataMachine\Core\OAuth\BaseOAuth2Provider;
use DataMachine\Core\OAuth\OAuthRedirects;

defined( 'ABSPATH' ) || exit;

final class QuickBooksAuth extends BaseOAuth2Provider {

	use OAuthRedirects;

	public const SLUG       = 'quickbooks';
	private const TOKEN_URL = 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer';
	private const HOSTS     = array(
		'sandbox'    => 'https://sandbox-quickbooks.api.intuit.com',
		'production' => 'https://quickbooks.api.intuit.com',
	);

	public function __construct() {
		parent::__construct( self::SLUG );
	}

	public function get_config_fields(): array {
		return array(
			'client_id'     => array(
				'label'    => __( 'Client ID', 'data-machine-business' ),
				'type'     => 'text',
				'required' => true,
			),
			'client_secret' => array(
				'label'    => __( 'Client Secret', 'data-machine-business' ),
				'type'     => 'text',
				'required' => true,
			),
			'environment'   => array(
				'label'    => __( 'Environment (sandbox or production)', 'data-machine-business' ),
				'type'     => 'text',
				'required' => true,
			),
		);
	}

	protected function get_auth_scope_policy( string $credential_type = 'account', array $context = array() ): string {
		return self::AUTH_SCOPE_SITE;
	}

	public function is_configured(): bool {
		return $this->valid_config( $this->get_config() );
	}

	private function valid_config( array $config ): bool {
		return is_string( $config['client_id'] ?? null ) && '' !== $config['client_id']
			&& is_string( $config['client_secret'] ?? null ) && '' !== $config['client_secret']
			&& is_string( $config['environment'] ?? null ) && isset( self::HOSTS[ $config['environment'] ] );
	}

	public function save_config( array $data, array $context = array() ): bool {
		return ! PermissionHelper::get_acting_agent_id() && $this->valid_config( $data )
			&& true === $this->with_named_account_lock( fn() => parent::save_config( $data, $context ) );
	}

	public static function valid_company( string $company ): bool {
		return 1 === preg_match( '/\A[0-9]{1,32}\z/', $company );
	}

	public function get_authorization_url(): string {
		$config = $this->get_config();
		if ( ! $this->valid_config( $config ) || PermissionHelper::get_acting_agent_id() ) {
			return '';
		}
		return $this->oauth2->get_authorization_url(
			'https://appcenter.intuit.com/connect/oauth2',
			array(
				'client_id'     => $config['client_id'],
				'redirect_uri'  => $this->get_callback_url(),
				'response_type' => 'code',
				'scope'         => 'com.intuit.quickbooks.accounting',
				'state'         => $this->oauth2->create_state( self::SLUG, array( 'connection' => $this->connection_key( $config ) ) ),
			)
		);
	}

	public function handle_oauth_callback( bool $redirect = true ) {
		$result = $this->with_named_account_lock( fn() => $this->connect_company() );
		if ( $redirect ) {
			if ( is_wp_error( $result ) ) {
				$this->redirect_with_error( self::SLUG, (string) $result->get_error_code() );
			}
			$this->redirect_with_success( self::SLUG );
		}
		return $result;
	}

	private function connect_company(): bool|\WP_Error {
		$config = $this->get_config();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The OAuth handler verifies and consumes state.
		$realm = isset( $_GET['realmId'] ) && is_string( $_GET['realmId'] ) ? sanitize_text_field( wp_unslash( $_GET['realmId'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Peek at verified state to reject changed configuration before exchanging a code.
		$state   = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$payload = $this->oauth2->peek_state( self::SLUG, $state );
		$key     = $this->connection_key( $config );
		if ( ! $this->valid_config( $config ) || ( $payload['connection'] ?? null ) !== $key || ! current_user_can( 'manage_options' ) || PermissionHelper::get_acting_agent_id() ) {
			return new \WP_Error( 'quickbooks_oauth_invalid', __( 'Restart QuickBooks authorization as a site administrator.', 'data-machine-business' ) );
		}

		if ( ! self::valid_company( $realm ) ) {
			$this->oauth2->verify_state( self::SLUG, $state );
			return new \WP_Error( 'quickbooks_realm_invalid', __( 'Intuit did not return a valid company ID.', 'data-machine-business' ) );
		}

		return $this->oauth2->handle_callback(
			self::SLUG,
			self::TOKEN_URL,
			array(
				'headers'      => $this->token_headers( $config ),
				'grant_type'   => 'authorization_code',
				'redirect_uri' => $this->get_callback_url(),
			),
			function ( array $token ) use ( $realm, $key ) {
				$patch = self::token_patch( $token );
				return is_wp_error( $patch ) ? $patch : $patch + array(
					'realm_id'   => $realm,
					'connection' => $key,
				);
			},
			null,
			function ( array $account ) use ( $realm, $key ): bool {
				if ( $key !== $this->connection_key( $this->get_config() ) ) {
					return false;
				}
				$existing = $this->get_named_account( $realm );
				if ( ( $existing['connection'] ?? null ) === $key ) {
					$account['agent_grants'] = $existing['agent_grants'] ?? array();
				}
				return $this->save_named_account( $realm, $account );
			},
			false,
			array(
				'timeout'     => 15,
				'redirection' => 0,
			)
		);
	}

	public function can_read_company( string $company ): bool {
		return self::valid_company( $company ) && $this->can_read_account( $company, $this->get_named_account( $company ), $this->get_config() );
	}

	/** @return array{host:string,token:string}|\WP_Error */
	public function get_company_connection( string $company ): array|\WP_Error {
		$config = $this->get_config();
		$token  = $this->get_valid_named_access_token(
			$company,
			self::AUTH_SCOPE_SITE,
			0,
			fn( ?array $account ): bool => $this->can_read_account( $company, $account, $config ),
			fn( array $account ) => $this->refresh_company_token( $account, $config )
		);
		return is_wp_error( $token ) ? $token : array(
			'host'  => self::HOSTS[ $config['environment'] ],
			'token' => $token,
		);
	}

	protected function get_refresh_buffer_seconds(): int {
		return 60;
	}

	private function can_read_account( string $company, ?array $account, array $config ): bool {
		if ( null === $account || ! self::valid_company( $company ) || ! $this->matches_connection( $company, $account, $config ) ) {
			return false;
		}
		$agent = PermissionHelper::get_acting_agent_id();
		if ( $agent ) {
			return PermissionHelper::can( 'use_tools' ) && $this->has_named_account_agent_grant( $account, $agent, 'read' );
		}
		return self::can_manage_companies();
	}

	public static function can_manage_companies(): bool {
		return ! PermissionHelper::get_acting_agent_id() && PermissionHelper::acting_user_id() > 0 && PermissionHelper::can_manage_settings();
	}

	public function set_agent_grant( string $company, int $agent_id, bool $grant ): bool|\WP_Error {
		if ( ! self::can_manage_companies() || ! self::valid_company( $company ) || $agent_id <= 0 ) {
			return false;
		}
		return $this->with_named_account_lock( function () use ( $company, $agent_id, $grant ): bool {
			$account = $this->get_named_account( $company );
			if ( null === $account || ! $this->matches_connection( $company, $account, $this->get_config() ) ) {
				return false;
			}
			$updated = $this->with_named_account_agent_grant( $account, $agent_id, 'read', $grant );
			return $updated === $account || $this->save_named_account( $company, $updated );
		} );
	}

	private function matches_connection( string $company, ?array $account, array $config ): bool {
		return ( $account['realm_id'] ?? null ) === $company && $this->valid_config( $config )
			&& $this->connection_key( $config ) === ( $account['connection'] ?? null );
	}

	private function connection_key( array $config ): string {
		return hash( 'sha256', ( $config['environment'] ?? '' ) . ':' . ( $config['client_id'] ?? '' ) );
	}

	private function refresh_company_token( array $account, array $config ): array|\WP_Error {
		if ( empty( $account['refresh_token'] ) || $config !== $this->get_config() ) {
			return new \WP_Error( 'quickbooks_refresh_missing', __( 'Reconnect this QuickBooks company to renew access.', 'data-machine-business' ) );
		}

		$result = HttpClient::post(
			self::TOKEN_URL,
			array(
				'headers'                   => $this->token_headers( $config ),
				'body'                      => array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => $account['refresh_token'],
				),
				'timeout'                   => 15,
				'redirection'               => 0,
				'context'                   => 'QuickBooks OAuth refresh',
				'log_response_body_preview' => false,
			)
		);
		if ( ! $result['success'] ) {
			return new \WP_Error( 'quickbooks_refresh_failed', __( 'QuickBooks could not renew access. Reconnect this company if the problem persists.', 'data-machine-business' ) );
		}
		return self::token_patch( json_decode( $result['data'], true ) );
	}

	private function token_headers( array $config ): array {
		return array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Intuit uses HTTP Basic client authentication.
			'Authorization' => 'Basic ' . base64_encode( $config['client_id'] . ':' . $config['client_secret'] ),
			'Accept'        => 'application/json',
			'Content-Type'  => 'application/x-www-form-urlencoded',
		);
	}

	private static function token_patch( mixed $token ): array|\WP_Error {
		if ( ! is_array( $token ) || ! is_string( $token['access_token'] ?? null ) || ! is_string( $token['refresh_token'] ?? null )
			|| '' === $token['access_token'] || '' === $token['refresh_token'] || (int) ( $token['expires_in'] ?? 0 ) <= 0 ) {
			return new \WP_Error( 'quickbooks_token_invalid', __( 'Intuit did not return valid access and refresh tokens.', 'data-machine-business' ) );
		}
		return array(
			'access_token'     => $token['access_token'],
			'refresh_token'    => $token['refresh_token'],
			'token_expires_at' => time() + (int) $token['expires_in'],
		);
	}
}
