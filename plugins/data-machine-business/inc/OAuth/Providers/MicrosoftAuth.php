<?php
/** Delegated Microsoft identity platform connections owned by WordPress users. @package DataMachineBusiness */

namespace DataMachineBusiness\OAuth\Providers;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\OAuth\BaseOAuth2Provider;
use DataMachine\Core\OAuth\OAuthRedirects;
use DataMachineBusiness\Microsoft\Calendar;
use DataMachineBusiness\Microsoft\GraphClient;
use DataMachineBusiness\OAuth\MailCalendarConnections;

defined( 'ABSPATH' ) || exit;

final class MicrosoftAuth extends BaseOAuth2Provider {

	use OAuthRedirects;
	use MailCalendarConnections;

	public const SLUG            = 'microsoft';
	private const LABEL          = 'Microsoft';
	private const FEATURE_SCOPES = array(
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

	private function app_configured( array $config ): bool {
		return ! empty( $config['client_id'] ) && is_string( $config['client_id'] )
			&& ! empty( $config['client_secret'] ) && is_string( $config['client_secret'] )
			&& is_string( $config['tenant'] ?? null ) && preg_match( '/\A[a-z0-9]+(?:[.-][a-z0-9]+)*\z/i', $config['tenant'] );
	}

	public function is_configured(): bool {
		return $this->app_configured( $this->get_config() );
	}

	public function save_config( array $data, array $context = array() ): bool {
		return current_user_can( 'manage_options' ) && ! PermissionHelper::get_acting_agent_id() && $this->app_configured( $data )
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

	public function begin_connection( string $name, array $features, string $email ): array|\WP_Error {
		$config = $this->get_config();
		if ( ! self::can_connect() || ! $this->app_configured( $config ) ) {
			return new \WP_Error( 'microsoft_connect_unavailable', 'Configure Microsoft OAuth and sign in as the WordPress user who will own this connection.' );
		}
		if ( ! self::valid_name( $name ) || empty( $features ) || array_diff( $features, array_keys( self::FEATURE_SCOPES ) )
			|| ( in_array( 'mail', $features, true ) && ! is_email( $email ) ) ) {
			return new \WP_Error( 'microsoft_connect_invalid', 'Provide a name, choose mail and/or calendar, and provide your Outlook email address for mail.' );
		}
		$scopes = array( 'offline_access' );
		foreach ( array_unique( $features ) as $feature ) {
			$scopes = array_merge( $scopes, self::FEATURE_SCOPES[ $feature ] );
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
		return $this->handle_named_callback( $redirect );
	}

	public function mailbox_client( array $mailbox ): GraphClient {
		return new GraphClient( $this->mailbox_token( $mailbox ) );
	}

	public function calendar_reader( string $name ): Calendar|\WP_Error {
		$token = $this->calendar_token( $name );
		return is_wp_error( $token ) ? $token : new Calendar( new GraphClient( $token ) );
	}


	private function endpoint( array $config, string $action ): string {
		return 'https://login.microsoftonline.com/' . rawurlencode( $config['tenant'] ) . '/oauth2/v2.0/' . $action;
	}

	private function app_key( array $config ): string {
		return hash( 'sha256', strtolower( $config['tenant'] ) . ':' . $config['client_id'] );
	}

	private function token_endpoint( array $config ): string {
		return $this->endpoint( $config, 'token' );
	}

	private function token_scope( array $scopes ): array {
		return array( 'scope' => implode( ' ', array_unique( array_merge( array( 'offline_access' ), $scopes ) ) ) );
	}

	private function granted_scopes( string $scopes ): array {
		return (array) preg_split( '/\s+/', (string) preg_replace( '#(?<!\S)https://graph\.microsoft\.com/#i', '', $scopes ) );
	}

	private function connected_email( array $account, array $state ): string {
		unset( $account ); // The user gave the address when connecting.
		return $state['email'];
	}

	private function reconnect_error(): \WP_Error {
		return GraphClient::reconnect_error();
	}
}
