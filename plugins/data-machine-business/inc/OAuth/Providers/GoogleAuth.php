<?php
/**
 * Handles Google OAuth 2.0 authentication.
 *
 * Sheets and Drive share the existing site credential and scope filter.
 * Gmail and Calendar use separately stored, user-owned named connections
 * with explicit feature selection at consent time.
 *
 * Uses the centralized OAuth2Handler for the standard authorization-code
 * flow and keeps the Google-specific bits (offline access type, forced
 * consent prompt, refresh-token grant) here.
 *
 * @package DataMachineBusiness
 * @subpackage OAuth\Providers
 * @since 0.1.0
 */

namespace DataMachineBusiness\OAuth\Providers;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\HttpClient;
use DataMachine\Core\OAuth\OAuthRedirects;
use DataMachineBusiness\Google\Calendar;
use DataMachineBusiness\Google\GoogleClient;
use DataMachineBusiness\OAuth\MailCalendarConnections;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GoogleAuth extends \DataMachine\Core\OAuth\BaseOAuth2Provider {

	use OAuthRedirects;
	use MailCalendarConnections;

	public const SLUG            = 'google';
	private const LABEL          = 'Google';
	private const AUTH_ENDPOINT  = 'https://accounts.google.com/o/oauth2/v2/auth';
	private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
	private const FEATURE_SCOPES = array(
		'mail'     => array( 'https://www.googleapis.com/auth/gmail.modify' ),
		'calendar' => array(
			'https://www.googleapis.com/auth/calendar.events.owned.readonly',
			'https://www.googleapis.com/auth/calendar.freebusy',
		),
	);

	/**
	 * Default base scope. Handler families add their own scopes via the
	 * `datamachine_google_oauth_scopes` filter and get_scopes() unions them.
	 *
	 * Defaulting to the Sheets scope keeps the legacy single-handler install
	 * working unchanged when no Drive/other handlers are loaded.
	 */
	const SCOPES = 'https://www.googleapis.com/auth/spreadsheets';

	public function __construct() {
		parent::__construct( self::SLUG );
	}

	/**
	 * Get the full space-separated scope string for the authorization request.
	 *
	 * Unions the base scope with anything contributed by sibling Google
	 * handlers via the `datamachine_google_oauth_scopes` filter. Handlers
	 * should add scopes like:
	 *
	 *     add_filter( 'datamachine_google_oauth_scopes', function( $scopes ) {
	 *         $scopes[] = 'https://www.googleapis.com/auth/drive.readonly';
	 *         return $scopes;
	 *     } );
	 *
	 * Existing tokens issued before a new scope was added will not have
	 * that scope. Callers must check granted scopes (account['scope']) and
	 * surface a re-consent error when a required scope is missing — do not
	 * silently fall back.
	 *
	 * @since 0.3.0
	 * @return string Space-separated scope string.
	 */
	public function get_scopes(): string {
		$scopes = array_filter( array_map( 'trim', explode( ' ', self::SCOPES ) ) );

		/**
		 * Filters the OAuth scopes requested for the unified Google provider.
		 *
		 * Sibling handlers sharing the site connection (such as Sheets and Drive) add
		 * their required scopes here. The provider unions and de-duplicates
		 * them at consent time.
		 *
		 * @since 0.3.0
		 * @param string[] $scopes Array of scope URLs.
		 */
		$scopes = apply_filters( 'datamachine_google_oauth_scopes', $scopes );

		// Normalize: trim, drop empties, de-duplicate, preserve order.
		$normalized = array();
		foreach ( (array) $scopes as $scope ) {
			$scope = trim( $scope );
			if ( '' === $scope ) {
				continue;
			}
			if ( ! in_array( $scope, $normalized, true ) ) {
				$normalized[] = $scope;
			}
		}

		return implode( ' ', $normalized );
	}

	/**
	 * Check whether the granted token covers a specific scope.
	 *
	 * Use this from handlers before making a scoped API call so you can
	 * surface a clear re-consent error instead of letting the upstream
	 * API return a vague 403.
	 *
	 * @since 0.3.0
	 * @param string $required_scope Scope URL to check for.
	 * @return bool True when the granted scope string includes the scope.
	 */
	public function has_scope( string $required_scope ): bool {
		$account = $this->get_account();
		if ( empty( $account['scope'] ) || ! is_string( $account['scope'] ) ) {
			return false;
		}

		$granted = array_filter( array_map( 'trim', explode( ' ', $account['scope'] ) ) );
		return in_array( $required_scope, $granted, true );
	}

	/**
	 * Check if admin has valid Google authentication.
	 *
	 * @return bool True if authenticated
	 */
	public function is_authenticated(): bool {
		$account = $this->get_account();
		return ! empty( $account ) &&
			! empty( $account['access_token'] ) &&
			! empty( $account['refresh_token'] );
	}

	/**
	 * Get configuration fields required for Google OAuth.
	 *
	 * @return array Configuration field definitions
	 */
	public function get_config_fields(): array {
		return array(
			'client_id'     => array(
				'label'       => __( 'Client ID', 'data-machine-business' ),
				'type'        => 'text',
				'required'    => true,
				'description' => __( 'Your Google application Client ID from console.cloud.google.com', 'data-machine-business' ),
			),
			'client_secret' => array(
				'label'       => __( 'Client Secret', 'data-machine-business' ),
				'type'        => 'text',
				'required'    => true,
				'description' => __( 'Your Google application Client Secret from console.cloud.google.com', 'data-machine-business' ),
			),
		);
	}

	/**
	 * Check if Google OAuth is properly configured.
	 *
	 * @return bool True if OAuth credentials are configured
	 */
	public function is_configured(): bool {
		$config = $this->get_config();
		return ! empty( $config['client_id'] ) && ! empty( $config['client_secret'] );
	}

	/**
	 * Get a valid Google access token, refreshing if expired.
	 *
	 * @return string|\WP_Error Access token or error
	 */
	public function get_service() {
		do_action( 'datamachine_log', 'debug', 'Attempting to get authenticated Google access token.', array() );

		$credentials = $this->get_account();
		if ( empty( $credentials ) || empty( $credentials['access_token'] ) || empty( $credentials['refresh_token'] ) ) {
			do_action( 'datamachine_log', 'error', 'Missing Google credentials in options.', array() );
			return new \WP_Error( 'google_missing_credentials', __( 'Google credentials not found. Please authenticate.', 'data-machine-business' ) );
		}

		$access_token  = $credentials['access_token'];
		$refresh_token = $credentials['refresh_token'];

		// Check if access token needs refreshing.
		$expires_at = $credentials['expires_at'] ?? 0;
		if ( time() >= $expires_at - 300 ) { // Refresh 5 minutes before expiry
			do_action( 'datamachine_log', 'debug', 'Google access token expired, attempting refresh.', array() );

			$refreshed_token = $this->refresh_access_token( $refresh_token );
			if ( is_wp_error( $refreshed_token ) ) {
				return $refreshed_token;
			}

			return $refreshed_token;
		}

		do_action( 'datamachine_log', 'debug', 'Successfully retrieved valid Google access token.', array() );
		return $access_token;
	}

	/**
	 * Refresh expired access token via the Google refresh_token grant.
	 *
	 * @param string $refresh_token Refresh token
	 * @return string|\WP_Error New access token or error
	 */
	private function refresh_access_token( string $refresh_token ) {
		$config        = $this->get_config();
		$client_id     = $config['client_id'] ?? '';
		$client_secret = $config['client_secret'] ?? '';

		if ( empty( $client_id ) || empty( $client_secret ) ) {
			do_action( 'datamachine_log', 'error', 'Missing Google OAuth client credentials.', array() );
			return new \WP_Error( 'google_missing_oauth_config', __( 'Google OAuth configuration is incomplete.', 'data-machine-business' ) );
		}

		$result = HttpClient::post(
			self::TOKEN_ENDPOINT,
			array(
				'body'    => array(
					'client_id'     => $client_id,
					'client_secret' => $client_secret,
					'refresh_token' => $refresh_token,
					'grant_type'    => 'refresh_token',
				),
				'context' => 'Google OAuth',
			)
		);

		if ( ! $result['success'] ) {
			do_action(
				'datamachine_log',
				'error',
				'Google token refresh request failed.',
				array(
					'error' => $result['error'],
				)
			);
			return new \WP_Error( 'google_refresh_failed', __( 'Failed to refresh Google access token.', 'data-machine-business' ) );
		}

		$response_code = $result['status_code'];
		$response_body = $result['data'];

		if ( 200 !== $response_code ) {
			do_action(
				'datamachine_log',
				'error',
				'Google token refresh failed.',
				array(
					'response_code' => $response_code,
					'response_body' => $response_body,
				)
			);
			return new \WP_Error( 'google_refresh_error', __( 'Google token refresh failed. Please re-authenticate.', 'data-machine-business' ) );
		}

		$token_data = json_decode( $response_body, true );
		if ( empty( $token_data['access_token'] ) ) {
			do_action( 'datamachine_log', 'error', 'Invalid token refresh response from Google.', array() );
			return new \WP_Error( 'google_invalid_refresh_response', __( 'Invalid response from Google during token refresh.', 'data-machine-business' ) );
		}

		// Update stored credentials
		$this->update_credentials( $token_data['access_token'], $refresh_token, $token_data['expires_in'] ?? 3600 );

		do_action( 'datamachine_log', 'debug', 'Successfully refreshed Google access token.', array() );
		return $token_data['access_token'];
	}

	/**
	 * Update credentials with new tokens.
	 *
	 * Merges the refreshed token fields into the existing stored account so
	 * non-refresh fields (notably `scope` and `last_verified_at`, set at initial
	 * consent) survive a refresh_token grant. Google's refresh-token grant
	 * response does NOT echo `scope` back — only the initial authorization-code
	 * exchange does — so rebuilding the account dict from scratch silently
	 * dropped scope and any other previously-stored fields, making downstream
	 * `has_scope()` checks return false and surfacing a misleading
	 * "re-authenticate" error until the next refresh wiped scope again.
	 *
	 * See data-machine#2167. This is the per-provider (Option A) fix; the
	 * storage-layer merge-semantics fix that would protect every OAuth
	 * provider from the same footgun is tracked separately.
	 *
	 * @param string $access_token New access token
	 * @param string $refresh_token Refresh token
	 * @param int $expires_in Token expiry time in seconds
	 */
	private function update_credentials( string $access_token, string $refresh_token, int $expires_in ) {
		$existing = $this->get_account();

		$account_data = array_merge(
			$existing,
			array(
				'access_token'      => $access_token,
				'refresh_token'     => $refresh_token,
				'expires_at'        => time() + $expires_in,
				'last_refreshed_at' => time(),
			)
		);

		$this->save_account( $account_data );
	}

	/**
	 * Get authorization URL for Google OAuth.
	 *
	 * @return string Authorization URL
	 */
	public function get_authorization_url(): string {
		$config    = $this->get_config();
		$client_id = $config['client_id'] ?? '';

		if ( empty( $client_id ) ) {
			do_action(
				'datamachine_log',
				'error',
				'Google OAuth Error: Client ID not configured.',
				array(
					'provider'  => 'google',
					'operation' => 'get_authorization_url',
				)
			);
			return '';
		}

		// Create state via OAuth2Handler
		$state = $this->oauth2->create_state( 'google' );

		// Build authorization URL with Google-specific parameters
		$params = array(
			'client_id'     => $client_id,
			'redirect_uri'  => $this->get_callback_url(),
			'scope'         => $this->get_scopes(),
			'response_type' => 'code',
			'access_type'   => 'offline', // Google-specific: request refresh token
			'prompt'        => 'consent', // Google-specific: force consent to ensure refresh token
			'state'         => $state,
		);

		return $this->oauth2->get_authorization_url( self::AUTH_ENDPOINT, $params );
	}

	/**
	 * Handle OAuth callback from Google
	 */
	public function handle_oauth_callback( bool $redirect = true ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state is validated before exchanging a code.
		$state   = is_string( $_GET['state'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$payload = $this->oauth2->peek_state( self::SLUG, $state );
		if ( array() !== $payload ) {
			return $this->handle_named_callback( $redirect );
		}
		if ( ! current_user_can( 'manage_options' ) || PermissionHelper::get_acting_agent_id() ) {
			$error = $this->forbidden();
			if ( $redirect ) {
				$this->redirect_with_error( self::SLUG, (string) $error->get_error_code() );
			}
			return $error;
		}
		return $this->handle_legacy_callback();
	}

	private function handle_legacy_callback() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state parameter provides CSRF protection via OAuth2Handler
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';

		// Get configuration
		$config        = $this->get_config();
		$client_id     = $config['client_id'] ?? '';
		$client_secret = $config['client_secret'] ?? '';

		if ( empty( $client_id ) || empty( $client_secret ) ) {
			do_action( 'datamachine_log', 'error', 'Google OAuth Error: Missing configuration', array() );
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'       => 'datamachine-settings',
						'auth_error' => 'missing_config',
						'provider'   => 'google',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		// Prepare token exchange parameters (Google-specific)
		$token_params = array(
			'client_id'     => $client_id,
			'client_secret' => $client_secret,
			'code'          => $code,
			'grant_type'    => 'authorization_code',
			'redirect_uri'  => $this->get_callback_url(),
		);

		// Use OAuth2Handler for token exchange and callback handling
		$this->oauth2->handle_callback(
			'google',
			self::TOKEN_ENDPOINT,
			$token_params,
			function ( $token_data ) {
				return array(
					'access_token'     => $token_data['access_token'],
					'refresh_token'    => $token_data['refresh_token'] ?? null,
					'expires_at'       => time() + ( $token_data['expires_in'] ?? 3600 ),
					'scope'            => $token_data['scope'] ?? $this->get_scopes(),
					'last_verified_at' => time(),
				);
			},
			null,
			array( $this, 'save_account' )
		);
	}

	/**
	 * Get stored Google account details.
	 *
	 * @return array|null Account details or null
	 */
	public function get_account_details(): ?array {
		$account = $this->get_account();
		if ( empty( $account ) || empty( $account['access_token'] ) || empty( $account['refresh_token'] ) ) {
			return null;
		}
		return $account;
	}

	/**
	 * Remove stored Google account details.
	 *
	 * @return bool Success status
	 */
	public function remove_account(): bool {
		return $this->clear_account();
	}

	public function supports_user_scoped_oauth_callback(): bool {
		return true;
	}

	public function can_handle_user_scoped_oauth_callback( array $payload ): bool {
		// Legacy Sheets/Drive uses the site connection and must remain admin-only.
		return array() === $payload ? current_user_can( 'manage_options' ) : parent::can_handle_user_scoped_oauth_callback( $payload );
	}

	public function begin_connection( string $name, array $features, string $email = '' ): array|\WP_Error {
		$config = $this->get_config();
		if ( ! self::can_connect() || ! $this->app_configured( $config ) ) {
			return new \WP_Error( 'google_connect_unavailable', 'Configure Google OAuth in Settings and sign in as the WordPress user who will own this connection.' );
		}
		if ( ! self::valid_name( $name ) || empty( $features ) || array_diff( $features, array_keys( self::FEATURE_SCOPES ) )
			|| ( '' !== $email && ! is_email( $email ) ) ) {
			return new \WP_Error( 'google_connect_invalid', 'Provide a name, choose mail and/or calendar.' );
		}
		$scopes = array();
		foreach ( array_unique( $features ) as $feature ) {
			$scopes = array_merge( $scopes, self::FEATURE_SCOPES[ $feature ] );
		}
		$params                          = $this->build_auth_url_params( array(
			'user_id' => get_current_user_id(),
			'name'    => $name,
			'scopes'  => $scopes,
			'app'     => $this->app_key( $config ),
		) );
		$pkce                            = $this->oauth2->create_pkce( self::SLUG, $params['state'] );
		$params['code_challenge']        = $pkce['challenge'];
		$params['code_challenge_method'] = $pkce['method'];
		return array(
			'oauth_url' => self::AUTH_ENDPOINT . '?' . http_build_query( $params + array(
				'client_id'              => $config['client_id'],
				'scope'                  => implode( ' ', $scopes ),
				'prompt'                 => 'consent select_account',
				'access_type'            => 'offline',
				'include_granted_scopes' => 'false',
			) + ( '' === $email ? array() : array( 'login_hint' => $email ) ), '', '&', PHP_QUERY_RFC3986 ),
		);
	}

	private function app_key( array $config ): string {
		return hash( 'sha256', $config['client_id'] );
	}

	public function mailbox_client( array $mailbox ): GoogleClient {
		return new GoogleClient( $this->mailbox_token( $mailbox ) );
	}

	public function calendar_reader( string $name ): Calendar|\WP_Error {
		$token = $this->calendar_token( $name );
		return is_wp_error( $token ) ? $token : new Calendar( new GoogleClient( $token ) );
	}

	private function app_configured( array $config ): bool {
		return ! empty( $config['client_id'] ) && ! empty( $config['client_secret'] );
	}

	private function token_endpoint( array $config ): string {
		unset( $config );
		return self::TOKEN_ENDPOINT;
	}

	private function token_scope( array $scopes ): array {
		unset( $scopes ); // Google's token endpoint takes none.
		return array();
	}

	private function granted_scopes( string $scopes ): array {
		return (array) preg_split( '/\s+/', $scopes );
	}

	private function connected_email( array $account, array $state ): string|\WP_Error {
		unset( $state );
		$profile = ( new GoogleClient( static fn(): string => $account['access_token'] ) )->request( 'GET', GoogleClient::MAIL . '/profile' );
		if ( is_wp_error( $profile ) ) {
			return $profile;
		}
		$email = $profile['emailAddress'] ?? '';
		return is_string( $email ) && is_email( $email ) ? $email : new \WP_Error( 'google_mailbox_address_missing', 'Gmail did not return the connected mailbox address.' );
	}

	private function reconnect_error(): \WP_Error {
		return GoogleClient::reconnect_error();
	}
}
