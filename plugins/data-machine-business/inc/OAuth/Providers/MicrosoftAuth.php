<?php
/** Delegated Microsoft identity platform connections owned by WordPress users. @package DataMachineBusiness */

namespace DataMachineBusiness\OAuth\Providers;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\OAuth\BaseOAuth2Provider;
use DataMachine\Core\OAuth\OAuthRedirects;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;
use DataMachineBusiness\Microsoft\GraphClient;

defined( 'ABSPATH' ) || exit;

final class MicrosoftAuth extends BaseOAuth2Provider {

	use OAuthRedirects;

	public const SLUG    = 'microsoft';
	private const SCOPES = array(
		'mail'     => array( 'Mail.ReadWrite', 'Mail.Send' ),
		'calendar' => array( 'Calendars.ReadBasic' ),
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
			'tenant'        => array(
				'label'    => __( 'Tenant ID, domain, or common/organizations/consumers', 'data-machine-business' ),
				'type'     => 'text',
				'required' => true,
			),
		);
	}

	protected function get_auth_scope_policy( string $credential_type = 'account', array $context = array() ): string {
		return self::AUTH_SCOPE_SITE; // App registration only; tokens are always named and user-owned.
	}

	private function valid_config( array $config ): bool {
		return ! empty( $config['client_id'] ) && is_string( $config['client_id'] )
			&& ! empty( $config['client_secret'] ) && is_string( $config['client_secret'] )
			&& is_string( $config['tenant'] ?? null ) && preg_match( '/\A[a-z0-9]+(?:[.-][a-z0-9]+)*\z/i', $config['tenant'] );
	}

	public function is_configured(): bool {
		return $this->valid_config( $this->get_config() );
	}

	public function save_config( array $data, array $context = array() ): bool {
		return current_user_can( 'manage_options' ) && ! PermissionHelper::get_acting_agent_id() && $this->valid_config( $data )
			&& true === $this->with_named_account_lock( fn() => parent::save_config( $data, $context ) );
	}

	public function get_authorization_url(): string {
		// No implicit/default connection; use microsoft-connect to select features.
		return '';
	}

	public function supports_user_scoped_oauth_callback(): bool {
		return true;
	}

	public function uses_pkce(): bool {
		return true;
	}

	public static function valid_name( string $name ): bool {
		return 'default' !== $name && 1 === preg_match( '/\A[a-z0-9][a-z0-9._-]{0,63}\z/', $name );
	}

	public static function can_connect(): bool {
		return ! PermissionHelper::get_acting_agent_id() && get_current_user_id() > 0
			&& get_current_user_id() === PermissionHelper::acting_user_id()
			&& ( PermissionHelper::can( 'use_tools' ) || PermissionHelper::can_manage() );
	}

	public function begin_connection( string $name, array $features, string $email ): array|\WP_Error {
		$config = $this->get_config();
		if ( ! self::can_connect() || ! $this->valid_config( $config ) ) {
			return new \WP_Error( 'microsoft_connect_unavailable', 'Configure Microsoft OAuth and sign in as the WordPress user who will own this connection.' );
		}
		if ( ! self::valid_name( $name ) || empty( $features ) || array_diff( $features, array_keys( self::SCOPES ) )
			|| ( in_array( 'mail', $features, true ) && ! is_email( $email ) ) ) {
			return new \WP_Error( 'microsoft_connect_invalid', 'Provide a name, choose mail and/or calendar, and provide your Outlook email address for mail.' );
		}
		$scopes = array( 'offline_access' );
		foreach ( array_unique( $features ) as $feature ) {
			$scopes = array_merge( $scopes, self::SCOPES[ $feature ] );
			if ( 'mail' === $feature ) {
				// Existing mail connections still work; category management needs fresh consent.
				$scopes[] = 'MailboxSettings.ReadWrite';
			}
		}
		$params = $this->build_auth_url_params( array(
			'user_id' => get_current_user_id(),
			'name'    => $name,
			'email'   => $email,
			'scopes'  => $scopes,
			'app'     => $this->app_key( $config ),
		) );
		return array(
			'oauth_url' => $this->endpoint( $config, 'authorize' ) . '?' . http_build_query( $params + array(
				'client_id' => $config['client_id'],
				'scope'     => implode( ' ', $scopes ),
				'prompt'    => 'select_account',
			), '', '&', PHP_QUERY_RFC3986 ),
		);
	}

	public function handle_oauth_callback( bool $redirect = true ) {
		$result = $this->with_named_account_lock( fn() => $this->complete_connection() );
		if ( $redirect ) {
			if ( is_wp_error( $result ) ) {
				$this->redirect_with_error( self::SLUG, (string) $result->get_error_code() );
			}
			$this->redirect_with_success( self::SLUG );
		}
		return $result;
	}

	private function complete_connection(): bool|\WP_Error {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The one-time OAuth state below protects this callback.
		$state = is_string( $_GET['state'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = is_string( $_GET['code'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$config     = $this->get_config();
		$owner      = get_current_user_id();
		$state_data = $this->oauth2->peek_state( self::SLUG, $state );
		if ( ! self::can_connect() || ! $this->valid_config( $config ) || false === $state_data || ( $state_data['user_id'] ?? 0 ) !== $owner
			|| ( $state_data['app'] ?? '' ) !== $this->app_key( $config ) || false === $this->oauth2->verify_state( self::SLUG, $state ) ) {
			return new \WP_Error( 'microsoft_invalid_state', 'Restart Microsoft authorization as the user who owns this connection.' );
		}
		$verifier = $this->oauth2->get_pkce_verifier( self::SLUG, $state );
		if ( '' === $code || null === $verifier ) {
			return new \WP_Error( 'microsoft_consent_incomplete', 'Microsoft authorization was not completed. Reconnect to try again.' );
		}
		$name = $state_data['name'];
		foreach ( $this->find_named_accounts( $name ) as $entry ) {
			if ( self::AUTH_SCOPE_USER !== $entry['owner_type'] || $owner !== $entry['owner_id'] ) {
				return new \WP_Error( 'microsoft_connection_name_taken', 'That Microsoft connection name is already in use. Reconnect with a different name.' );
			}
		}
		$mail       = new EmailAuth();
		$existing   = $mail->get_named_account( $name, self::AUTH_SCOPE_USER, $owner );
		$wants_mail = in_array( 'Mail.Send', $state_data['scopes'], true );
		if ( $wants_mail && ( ( null === $existing && $mail->find_named_accounts( $name ) )
			|| ( null !== $existing && self::SLUG !== ( $existing['mailbox_provider'] ?? '' ) ) ) ) {
			return new \WP_Error( 'microsoft_mailbox_name_taken', 'That mailbox name is already in use. Reconnect with a different name.' );
		}
		$account = $this->exchange( $config, array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'code_verifier' => $verifier,
			'redirect_uri'  => $this->get_callback_url(),
			'scope'         => implode( ' ', $state_data['scopes'] ),
		), $state_data['scopes'] );
		if ( is_wp_error( $account ) ) {
			return $account;
		}
		foreach ( self::SCOPES as $feature => $required ) {
			if ( ! array_diff( $required, $state_data['scopes'] ) && ! $this->has_feature( $account, $feature ) ) {
				return $this->missing_feature( $feature );
			}
		}
		// Consent can switch Microsoft identities. Never carry any grants into a new sign-in.
		$account['binding'] = wp_generate_uuid4();
		$account['app']     = $state_data['app'];
		if ( self::SLUG === ( $existing['mailbox_provider'] ?? '' ) && ! $mail->delete_named_account( $name, self::AUTH_SCOPE_USER, $owner ) ) {
			return new \WP_Error( 'microsoft_storage_failed', 'Could not replace the Microsoft mailbox.' );
		}
		if ( ! $this->save_named_account( $name, $account, self::AUTH_SCOPE_USER, $owner ) ) {
			return new \WP_Error( 'microsoft_storage_failed', 'Could not save the Microsoft connection.' );
		}
		if ( ( $wants_mail || self::SLUG === ( $existing['mailbox_provider'] ?? '' ) ) && ! $mail->save_named_account( $name, array(
			'mailbox_provider' => self::SLUG,
			'email'            => $wants_mail ? $state_data['email'] : $existing['email'],
			'connection_id'    => $name,
			'binding'          => $account['binding'],
		), self::AUTH_SCOPE_USER, $owner ) ) {
			return new \WP_Error( 'microsoft_storage_failed', 'Could not save the Microsoft mailbox. Reconnect to try again.' );
		}
		return true;
	}

	/** The mailbox envelope was authorized by core (including queued and trusted calls). */
	public function mailbox_client( array $mailbox ): GraphClient {
		$name    = (string) ( $mailbox['credentials']['connection_id'] ?? '' );
		$binding = $mailbox['credentials']['binding'] ?? null;
		return new GraphClient( fn() => $this->access_token( $name, (int) $mailbox['owner']['id'], 'mail',
			static fn( array $account ): bool => self::AUTH_SCOPE_USER === $mailbox['owner']['type'] && is_string( $binding ) && ( $account['binding'] ?? null ) === $binding
		) );
	}

	public function calendar_client( string $name ): GraphClient|\WP_Error {
		if ( ! self::valid_name( $name ) ) {
			return $this->forbidden();
		}
		$agent = PermissionHelper::get_acting_agent_id();
		$user  = PermissionHelper::acting_user_id();
		$check = fn( array $account ): bool => ! $agent || $this->has_named_account_agent_grant( $account, $agent, 'calendar' );
		if ( $agent ) {
			$matches = array_values( array_filter( $this->find_named_accounts( $name ), static fn( array $entry ): bool => self::AUTH_SCOPE_USER === $entry['owner_type'] && $check( $entry['account'] ) ) );
			if ( 1 !== count( $matches ) ) {
				return $this->forbidden();
			}
			$user = $matches[0]['owner_id'];
		}
		if ( $user <= 0 || null === $this->get_named_account( $name, self::AUTH_SCOPE_USER, $user ) ) {
			return $this->forbidden();
		}
		return new GraphClient( fn() => $this->access_token( $name, $user, 'calendar', $check ) );
	}

	public function set_calendar_grant( string $name, int $agent, bool $grant ): bool|\WP_Error {
		if ( ! self::can_connect() || ! self::valid_name( $name ) || $agent <= 0 ) {
			return $this->forbidden();
		}
		$user = get_current_user_id();
		return $this->with_named_account_lock( function () use ( $name, $user, $agent, $grant ) {
			$account = $this->get_named_account( $name, self::AUTH_SCOPE_USER, $user );
			if ( null === $account ) {
				return $this->forbidden();
			}
			if ( $grant && ! $this->has_feature( $account, 'calendar' ) ) {
				return $this->missing_feature( 'calendar' );
			}
			$updated = $this->with_named_account_agent_grant( $account, $agent, 'calendar', $grant );
			return $updated === $account || $this->save_named_account( $name, $updated, self::AUTH_SCOPE_USER, $user );
		} );
	}

	private function access_token( string $name, int $owner, string $feature, callable $authorize ): string|\WP_Error {
		$account = $this->get_named_account( $name, self::AUTH_SCOPE_USER, $owner );
		if ( null === $account || ! $authorize( $account ) ) {
			return $this->forbidden();
		}
		$config = $this->get_config();
		if ( ! $this->valid_config( $config ) || $this->app_key( $config ) !== ( $account['app'] ?? '' ) ) {
			return GraphClient::reconnect_error();
		}
		if ( ! $this->has_feature( $account, $feature ) ) {
			return $this->missing_feature( $feature );
		}
		$token = $this->get_valid_named_access_token(
			$name,
			self::AUTH_SCOPE_USER,
			$owner,
			fn( array $current ): bool => $authorize( $current ) && $this->has_feature( $current, $feature )
				&& $current['binding'] === $account['binding'] && $config === $this->get_config(),
			fn( array $current ) => empty( $current['refresh_token'] ) ? GraphClient::reconnect_error() : $this->exchange( $config, array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $current['refresh_token'],
				'scope'         => implode( ' ', array_unique( array_merge( array( 'offline_access' ), $current['scopes'] ) ) ),
			), $current['scopes'], $current['refresh_token'] )
		);
		if ( ! is_wp_error( $token ) && ! $this->has_feature( $this->get_named_account( $name, self::AUTH_SCOPE_USER, $owner ) ?? array(), $feature ) ) {
			return $this->missing_feature( $feature );
		}
		return $token;
	}

	protected function get_refresh_buffer_seconds(): int {
		return 60;
	}

	private function has_feature( array $account, string $feature ): bool {
		return ! array_diff( self::SCOPES[ $feature ], $account['scopes'] ?? array() );
	}

	private function missing_feature( string $feature ): \WP_Error {
		return new \WP_Error( 'microsoft_permission_missing', sprintf( 'Reconnect this Microsoft account with %s permission.', $feature ), array( 'status' => 403 ) );
	}

	private function forbidden(): \WP_Error {
		return new \WP_Error( 'microsoft_account_forbidden', 'This Microsoft account is not available to the caller.', array( 'status' => 403 ) );
	}

	private function endpoint( array $config, string $action ): string {
		return 'https://login.microsoftonline.com/' . rawurlencode( $config['tenant'] ) . '/oauth2/v2.0/' . $action;
	}

	private function app_key( array $config ): string {
		return hash( 'sha256', strtolower( $config['tenant'] ) . ':' . $config['client_id'] );
	}

	private function exchange( array $config, array $form, array $allowed_scopes, string $previous_refresh = '' ): array|\WP_Error {
		// Do not log or propagate token endpoint response bodies or transport errors.
		$response = wp_remote_post( $this->endpoint( $config, 'token' ), array(
			'timeout'     => 15,
			'redirection' => 0,
			'body'        => $form + array(
				'client_id'     => $config['client_id'],
				'client_secret' => $config['client_secret'],
			),
		) );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'microsoft_oauth_unavailable', 'Microsoft sign-in is temporarily unavailable. Try again shortly.', array( 'status' => 502 ) );
		}
		$token  = json_decode( wp_remote_retrieve_body( $response ), true );
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return $status >= 500 || 429 === $status
				? new \WP_Error( 'microsoft_oauth_unavailable', 'Microsoft sign-in is temporarily unavailable. Try again shortly.', array( 'status' => 502 ) )
				: GraphClient::reconnect_error();
		}
		$refresh = $token['refresh_token'] ?? $previous_refresh;
		if ( ! is_string( $token['access_token'] ?? null ) || '' === $token['access_token'] || ! is_string( $refresh ) || '' === $refresh
			|| ! is_string( $token['scope'] ?? null ) || (int) ( $token['expires_in'] ?? 0 ) <= 0 ) {
			return GraphClient::reconnect_error();
		}
		$granted = preg_split( '/\s+/', trim( $token['scope'] ) );
		$scopes  = array_map( static fn( string $scope ): string => preg_replace( '#\Ahttps://graph\.microsoft\.com/#i', '', $scope ), $granted ? $granted : array() );
		return array(
			'access_token'     => $token['access_token'],
			'refresh_token'    => $refresh,
			'token_expires_at' => time() + (int) $token['expires_in'],
			'scopes'           => array_values( array_intersect( $allowed_scopes, $scopes ) ),
		);
	}
}
