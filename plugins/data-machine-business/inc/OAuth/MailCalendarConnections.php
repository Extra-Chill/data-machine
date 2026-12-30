<?php
/** Named mail and calendar connections owned by WordPress users. @package DataMachineBusiness */

namespace DataMachineBusiness\OAuth;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;

defined( 'ABSPATH' ) || exit;

/**
 * For a BaseOAuth2Provider that uses OAuthRedirects and has the constants SLUG, LABEL and
 * FEATURE_SCOPES, which lists the scopes of `mail` and `calendar`.
 */
trait MailCalendarConnections {

	/** Whether the app registration is complete. */
	abstract private function app_configured( array $config ): bool;

	/** Identifies the app registration, so its tokens aren't used with another. */
	abstract private function app_key( array $config ): string;

	abstract private function token_endpoint( array $config ): string;

	/** Scope parameter of a token request, if the provider takes one. */
	abstract private function token_scope( array $scopes ): array;

	/** Scopes in a token response, named as in FEATURE_SCOPES. */
	abstract private function granted_scopes( string $scopes ): array;

	/** Address of the mailbox that was just connected. */
	abstract private function connected_email( array $account, array $state ): string|\WP_Error;

	abstract private function reconnect_error(): \WP_Error;

	public static function valid_name( string $name ): bool {
		return 'default' !== $name && 1 === preg_match( '/\A[a-z0-9][a-z0-9._-]{0,63}\z/', $name );
	}

	public static function can_connect(): bool {
		return ConnectionOwner::can_connect();
	}

	private function handle_named_callback( bool $redirect ) {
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
		if ( ! self::can_connect() || ! $this->app_configured( $config ) || false === $state_data || ( $state_data['user_id'] ?? 0 ) !== $owner
			|| ( $state_data['app'] ?? '' ) !== $this->app_key( $config ) || false === $this->oauth2->verify_state( self::SLUG, $state ) ) {
			return new \WP_Error( self::SLUG . '_invalid_state', 'Restart ' . self::LABEL . ' authorization as the user who owns this connection.' );
		}
		$verifier = $this->oauth2->get_pkce_verifier( self::SLUG, $state );
		if ( '' === $code || null === $verifier ) {
			return new \WP_Error( self::SLUG . '_consent_incomplete', self::LABEL . ' authorization was not completed. Reconnect to try again.' );
		}
		$name = $state_data['name'];
		foreach ( $this->find_named_accounts( $name ) as $entry ) {
			if ( self::AUTH_SCOPE_USER !== $entry['owner_type'] || $owner !== $entry['owner_id'] ) {
				return new \WP_Error( self::SLUG . '_connection_name_taken', 'That ' . self::LABEL . ' connection name is already in use. Reconnect with a different name.' );
			}
		}
		$mail       = new EmailAuth();
		$existing   = $mail->get_named_account( $name, self::AUTH_SCOPE_USER, $owner );
		$wants_mail = ! array_diff( self::FEATURE_SCOPES['mail'], $state_data['scopes'] );
		if ( $wants_mail && ( ( null === $existing && $mail->find_named_accounts( $name ) )
			|| ( null !== $existing && self::SLUG !== ( $existing['mailbox_provider'] ?? '' ) ) ) ) {
			return new \WP_Error( self::SLUG . '_mailbox_name_taken', 'That mailbox name is already in use. Reconnect with a different name.' );
		}
		$account = $this->exchange( $config, array(
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'code_verifier' => $verifier,
			'redirect_uri'  => $this->get_callback_url(),
		), $state_data['scopes'] );
		if ( is_wp_error( $account ) ) {
			return $account;
		}
		foreach ( self::FEATURE_SCOPES as $feature => $required ) {
			if ( ! array_diff( $required, $state_data['scopes'] ) && ! $this->has_feature( $account, $feature ) ) {
				return $this->missing_feature( $feature );
			}
		}
		$email = $existing['email'] ?? '';
		if ( $wants_mail ) {
			$email = $this->connected_email( $account, $state_data );
			if ( is_wp_error( $email ) ) {
				return $email;
			}
		}
		// Consent can switch accounts. Never carry any grants into a new sign-in.
		$account['binding'] = wp_generate_uuid4();
		$account['app']     = $state_data['app'];
		if ( self::SLUG === ( $existing['mailbox_provider'] ?? '' ) && ! $mail->delete_named_account( $name, self::AUTH_SCOPE_USER, $owner ) ) {
			return new \WP_Error( self::SLUG . '_storage_failed', 'Could not replace the ' . self::LABEL . ' mailbox.' );
		}
		if ( ! $this->save_named_account( $name, $account, self::AUTH_SCOPE_USER, $owner ) ) {
			return new \WP_Error( self::SLUG . '_storage_failed', 'Could not save the ' . self::LABEL . ' connection.' );
		}
		if ( ( $wants_mail || self::SLUG === ( $existing['mailbox_provider'] ?? '' ) ) && ! $mail->save_named_account( $name, array(
			'mailbox_provider' => self::SLUG,
			'email'            => $email,
			'connection_id'    => $name,
			'binding'          => $account['binding'],
		), self::AUTH_SCOPE_USER, $owner ) ) {
			return new \WP_Error( self::SLUG . '_storage_failed', 'Could not save the ' . self::LABEL . ' mailbox. Reconnect to try again.' );
		}
		return true;
	}

	/** The mailbox envelope was authorized by core (including queued and trusted calls). */
	private function mailbox_token( array $mailbox ): \Closure {
		$name    = (string) ( $mailbox['credentials']['connection_id'] ?? '' );
		$binding = $mailbox['credentials']['binding'] ?? null;
		return fn() => $this->access_token( $name, (int) $mailbox['owner']['id'], 'mail',
			static fn( array $account ): bool => self::AUTH_SCOPE_USER === $mailbox['owner']['type'] && is_string( $binding ) && ( $account['binding'] ?? null ) === $binding
		);
	}

	/** Whether the connection has a calendar, or null if this caller has no such connection. Fetches no token. */
	public function calendar_connection( string $name ): ?bool {
		$owner = $this->calendar_owner( $name );
		return null === $owner ? null : $this->has_feature( $this->get_named_account( $name, self::AUTH_SCOPE_USER, $owner ) ?? array(), 'calendar' );
	}

	private function calendar_owner( string $name ): ?int {
		if ( ! self::valid_name( $name ) ) {
			return null;
		}
		$agent = PermissionHelper::get_acting_agent_id();
		if ( $agent ) {
			$matches = array_values( array_filter( $this->find_named_accounts( $name ), fn( array $entry ): bool => self::AUTH_SCOPE_USER === $entry['owner_type']
				&& $this->has_named_account_agent_grant( $entry['account'], $agent, 'calendar' ) ) );
			return 1 === count( $matches ) ? $matches[0]['owner_id'] : null;
		}
		$user = PermissionHelper::acting_user_id();
		return $user > 0 && null !== $this->get_named_account( $name, self::AUTH_SCOPE_USER, $user ) ? $user : null;
	}

	private function calendar_token( string $name ): \Closure|\WP_Error {
		$user = $this->calendar_owner( $name );
		if ( null === $user ) {
			return $this->forbidden();
		}
		$agent = PermissionHelper::get_acting_agent_id();
		return fn() => $this->access_token( $name, $user, 'calendar',
			fn( array $account ): bool => ! $agent || $this->has_named_account_agent_grant( $account, $agent, 'calendar' )
		);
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
		if ( ! $this->app_configured( $config ) || $this->app_key( $config ) !== ( $account['app'] ?? '' ) ) {
			return $this->reconnect_error();
		}
		if ( ! $this->has_feature( $account, $feature ) ) {
			return $this->missing_feature( $feature );
		}
		$token = $this->get_valid_named_access_token(
			$name,
			self::AUTH_SCOPE_USER,
			$owner,
			fn( array $current ): bool => $authorize( $current ) && $this->has_feature( $current, $feature )
				&& ( $current['binding'] ?? '' ) === ( $account['binding'] ?? '' ) && $config === $this->get_config(),
			fn( array $current ) => empty( $current['refresh_token'] ) ? $this->reconnect_error() : $this->exchange( $config, array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $current['refresh_token'],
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
		return ! array_diff( self::FEATURE_SCOPES[ $feature ], $account['scopes'] ?? array() );
	}

	private function missing_feature( string $feature ): \WP_Error {
		return new \WP_Error( self::SLUG . '_permission_missing', sprintf( 'Reconnect this %s account with %s permission.', self::LABEL, $feature ), array( 'status' => 403 ) );
	}

	private function forbidden(): \WP_Error {
		return new \WP_Error( self::SLUG . '_account_forbidden', 'This ' . self::LABEL . ' account is not available to the caller.', array( 'status' => 403 ) );
	}

	private function exchange( array $config, array $form, array $allowed_scopes, string $previous_refresh = '' ): array|\WP_Error {
		// Do not log or propagate token endpoint response bodies or transport errors.
		$response = wp_remote_post( $this->token_endpoint( $config ), array(
			'timeout'     => 15,
			'redirection' => 0,
			'body'        => $form + $this->token_scope( $allowed_scopes ) + array(
				'client_id'     => $config['client_id'],
				'client_secret' => $config['client_secret'],
			),
		) );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( self::SLUG . '_oauth_unavailable', self::LABEL . ' sign-in is temporarily unavailable. Try again shortly.', array( 'status' => 502 ) );
		}
		$token  = json_decode( wp_remote_retrieve_body( $response ), true );
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return $status >= 500 || 429 === $status
				? new \WP_Error( self::SLUG . '_oauth_unavailable', self::LABEL . ' sign-in is temporarily unavailable. Try again shortly.', array( 'status' => 502 ) )
				: $this->reconnect_error();
		}
		$refresh = $token['refresh_token'] ?? $previous_refresh;
		if ( ! is_string( $token['access_token'] ?? null ) || '' === $token['access_token'] || ! is_string( $refresh ) || '' === $refresh
			|| ( ( '' === $previous_refresh || isset( $token['scope'] ) ) && ! is_string( $token['scope'] ?? null ) ) || (int) ( $token['expires_in'] ?? 0 ) <= 0 ) {
			return $this->reconnect_error();
		}
		// A refresh can omit scopes that didn't change.
		$scopes = isset( $token['scope'] ) ? $this->granted_scopes( trim( $token['scope'] ) ) : $allowed_scopes;
		return array(
			'access_token'     => $token['access_token'],
			'refresh_token'    => $refresh,
			'token_expires_at' => time() + (int) $token['expires_in'],
			'scopes'           => array_values( array_intersect( $allowed_scopes, $scopes ) ),
		);
	}
}
