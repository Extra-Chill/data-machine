<?php
/**
 * Handles Instagram OAuth 2.0 authentication for the Instagram publish handler.
 *
 * Uses OAuth2Handler for centralized OAuth flow with Instagram-specific two-stage token exchange.
 * Ported from post-to-instagram plugin to data-machine-socials.
 *
 * @package DataMachineSocials
 * @subpackage Handlers\Instagram
 * @since 0.2.0
 */

namespace DataMachineSocials\Handlers\Instagram;

use DataMachine\Core\HttpClient;
use DataMachineSocials\Auth\CredentialResolver;
use DataMachineSocials\Handlers\Facebook\FacebookAuth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class InstagramAuth extends \DataMachine\Core\OAuth\BaseOAuth2Provider {

	const AUTH_URL            = 'https://www.facebook.com/' . FacebookAuth::GRAPH_API_VERSION . '/dialog/oauth';
	const TOKEN_URL           = 'https://graph.facebook.com/' . FacebookAuth::GRAPH_API_VERSION . '/oauth/access_token';
	const GRAPH_API_URL       = 'https://graph.instagram.com';
	const INSTAGRAM_API_URL   = self::GRAPH_API_URL . '/' . FacebookAuth::GRAPH_API_VERSION;
	const INSTAGRAM_AUTH_URL  = 'https://www.instagram.com/oauth/authorize';
	const INSTAGRAM_TOKEN_URL = 'https://api.instagram.com/oauth/access_token';
	const INSTAGRAM_SCOPES    = 'instagram_business_basic,instagram_business_content_publish,instagram_business_manage_comments,instagram_business_manage_messages,instagram_business_manage_insights';
	const FACEBOOK_LOGIN      = 'facebook_login';
	const INSTAGRAM_LOGIN     = 'instagram_login';
	const FB_API_URL          = 'https://graph.facebook.com/' . FacebookAuth::GRAPH_API_VERSION;
	const SCOPES              = 'instagram_basic,instagram_content_publish,instagram_manage_insights,instagram_manage_messages,instagram_manage_comments,pages_read_engagement,pages_manage_metadata,pages_messaging';

	/**
	 * Page fields subscribed to during OAuth so the Conversations API can
	 * deliver Instagram/Messenger messaging events to this app.
	 *
	 * @since 0.21.1
	 */
	const PAGE_SUBSCRIBED_FIELDS = array( 'messages', 'messaging_postbacks', 'messaging_seen', 'message_reactions' );

	public function __construct() {
		parent::__construct( 'instagram' );
	}

	/**
	 * Get configuration fields required for Instagram authentication
	 *
	 * @return array Configuration field definitions
	 */
	public function get_config_fields(): array {
		return array(
			'auth_method'          => array(
				'label'       => __( 'Login method for new connections', 'data-machine-socials' ),
				'type'        => 'select',
				'options'     => array(
					self::FACEBOOK_LOGIN  => __( 'Facebook Login', 'data-machine-socials' ),
					self::INSTAGRAM_LOGIN => __( 'Instagram Login', 'data-machine-socials' ),
				),
				'description' => __( 'Defaults to Facebook Login. Does not change the connected account.', 'data-machine-socials' ),
			),
			'app_id'               => array(
				'label' => __( 'Facebook App ID', 'data-machine-socials' ),
				'type'  => 'text',
			),
			'app_secret'           => array(
				'label' => __( 'Facebook App Secret', 'data-machine-socials' ),
				'type'  => 'password',
			),
			'instagram_app_id'     => array(
				'label' => __( 'Instagram App ID (from the Instagram product)', 'data-machine-socials' ),
				'type'  => 'text',
			),
			'instagram_app_secret' => array(
				'label' => __( 'Instagram App Secret (from the Instagram product)', 'data-machine-socials' ),
				'type'  => 'password',
			),
		);
	}

	/**
	 * Check if Instagram authentication is properly configured
	 *
	 * @return bool True if OAuth credentials are configured
	 */
	public function is_configured(): bool {
		$config = $this->get_config();
		$prefix = self::INSTAGRAM_LOGIN === ( $config['auth_method'] ?? '' ) ? 'instagram_' : '';
		return ! empty( $config[ $prefix . 'app_id' ] ) && ! empty( $config[ $prefix . 'app_secret' ] );
	}

	/** Register this secret for credential encryption and audit. */
	public static function encrypted_fields( array $fields, string $provider ): array {
		if ( 'instagram' === $provider ) {
			$fields[] = 'instagram_app_secret';
		}
		return $fields;
	}

	public function get_auth_method(): string {
		return self::INSTAGRAM_LOGIN === ( $this->get_account()['auth_method'] ?? '' ) ? self::INSTAGRAM_LOGIN : self::FACEBOOK_LOGIN;
	}

	/** Resolve the connected account's API host, media identity and messaging credentials. */
	public function get_graph_context(): array {
		$method = $this->get_auth_method();
		$token  = trim( (string) $this->get_valid_access_token() );
		$id     = (string) $this->get_user_id();
		$is_ig  = self::INSTAGRAM_LOGIN === $method;
		$page   = $is_ig ? array() : $this->get_page_context();

		return array(
			'auth_method'       => $method,
			'base_url'          => $is_ig ? self::INSTAGRAM_API_URL : self::FB_API_URL,
			'access_token'      => $token,
			'ig_user_id'        => $id,
			'messaging_node_id' => $is_ig ? $id : ( is_wp_error( $page ) ? '' : $page['id'] ),
			'messaging_token'   => $is_ig ? $token : ( is_wp_error( $page ) ? '' : $page['access_token'] ),
		);
	}

	/** Resolve the provider through the registry, then validate the media API token. */
	public static function resolve_media_graph( bool $require_business_discovery = false ): array|\WP_Error {
		$auth = CredentialResolver::provider( 'instagram', 'Instagram', false, self::class );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		if ( $require_business_discovery && self::INSTAGRAM_LOGIN === $auth->get_auth_method() ) {
			return new \WP_Error( 'instagram_business_discovery_unavailable', __( 'Instagram Business Discovery requires Facebook Login with a linked Page.', 'data-machine-socials' ), array( 'status' => 400 ) );
		}
		$graph = $auth->get_graph_context();
		return '' !== $graph['access_token'] ? $graph : new \WP_Error( 'missing_auth', __( 'Instagram access token is missing or expired. Re-authorize in WP Admin > Data Machine > Settings.', 'data-machine-socials' ), array( 'status' => 401 ) );
	}

	/** Validate the messaging portion of the graph context. */
	public function get_messaging_context(): array|\WP_Error {
		$graph = $this->get_graph_context();
		if ( '' === $graph['messaging_node_id'] || '' === $graph['messaging_token'] ) {
			return self::INSTAGRAM_LOGIN === $graph['auth_method']
				? new \WP_Error( 'instagram_credentials_missing', __( 'Reconnect Instagram to restore messaging access.', 'data-machine-socials' ), array( 'status' => 401 ) )
				: $this->missing_page_token_error();
		}
		return $graph;
	}

	/**
	 * Perform Instagram-specific token refresh.
	 *
	 * Tokens obtained via Facebook Login are Facebook-flavored long-lived User
	 * tokens, which graph.instagram.com rejects ("Cannot parse access token").
	 * They are refreshed via the fb_exchange_token grant on graph.facebook.com.
	 * Legacy Instagram Basic Display tokens (IG-flavored) are refreshed via the
	 * ig_refresh_token grant on graph.instagram.com, kept here as a fallback
	 * for when the Facebook exchange fails.
	 *
	 * Accounts with a stored Page token never reach this method —
	 * get_valid_access_token() returns the Page token directly and
	 * schedule_proactive_refresh() is a no-op for them.
	 *
	 * Delegates to BaseOAuth2Provider::get_valid_access_token() for on-demand
	 * refresh with 7-day buffer (inherited default).
	 *
	 * @since 0.3.0
	 * @param string $current_token The current access token to refresh.
	 * @return array|\WP_Error|null Token data on success, WP_Error on failure.
	 */
	protected function do_refresh_token( string $current_token ): array|\WP_Error|null {
		$config = $this->get_config();

		if ( self::FACEBOOK_LOGIN === $this->get_auth_method() && ! empty( $config['app_id'] ) && ! empty( $config['app_secret'] ) ) {
			$params = array(
				'grant_type'        => 'fb_exchange_token',
				'client_id'         => $config['app_id'],
				'client_secret'     => $config['app_secret'],
				'fb_exchange_token' => $current_token,
			);
			$url    = self::FB_API_URL . '/oauth/access_token?' . http_build_query( $params );

			$result = HttpClient::get( $url, array( 'context' => 'Instagram OAuth' ) );

			if ( $result['success'] ) {
				$data = json_decode( $result['data'], true );

				if ( 200 === $result['status_code'] && ! empty( $data['access_token'] ) ) {
					$expires_in = $data['expires_in'] ?? 3600 * 24 * 60;

					return array(
						'access_token' => $data['access_token'],
						'expires_at'   => time() + intval( $expires_in ),
					);
				}
			}
			// Fall through to the Instagram refresh fallback (legacy IG tokens).
		}

		$url    = self::GRAPH_API_URL . '/refresh_access_token';
		$params = array(
			'grant_type'   => 'ig_refresh_token',
			'access_token' => $current_token,
		);

		$result = HttpClient::get( $url . '?' . http_build_query( $params ), array( 'context' => 'Instagram OAuth' ) );

		if ( ! $result['success'] ) {
			return new \WP_Error( 'instagram_refresh_http_error', $result['error'] );
		}

		$body      = $result['data'];
		$data      = json_decode( $body, true );
		$http_code = $result['status_code'];

		if ( 200 !== $http_code || empty( $data['access_token'] ) ) {
			$error_message = $data['error']['message'] ?? $data['error_description'] ?? 'Failed to refresh Instagram access token.';
			return new \WP_Error( 'instagram_refresh_api_error', $error_message, $data );
		}

		$expires_in = $data['expires_in'] ?? 3600 * 24 * 60;
		$expires_at = time() + intval( $expires_in );

		return array(
			'access_token' => $data['access_token'],
			'expires_at'   => $expires_at,
		);
	}

	/**
	 * Get a valid access token for Instagram API calls.
	 *
	 * When a Page access token is stored (accounts connected via Facebook
	 * Login after this fix), it is returned directly. Page tokens derived
	 * from a long-lived User token never expire, so the expiry/refresh
	 * lifecycle in BaseOAuth2Provider::get_valid_access_token() is skipped.
	 *
	 * Legacy accounts without a Page token fall back to the parent
	 * implementation (expiry check + do_refresh_token()).
	 *
	 * @since 0.20.3
	 * @return string|null Valid access token, or null if unavailable/expired.
	 */
	public function get_valid_access_token(): ?string {
		$account = $this->get_account();
		if ( self::INSTAGRAM_LOGIN !== ( $account['auth_method'] ?? '' ) && ! empty( $account['page_access_token'] ) ) {
			return $account['page_access_token'];
		}

		return parent::get_valid_access_token();
	}

	/**
	 * Check if Instagram authentication is valid.
	 *
	 * Accounts with a stored Page token remain authenticated even after the
	 * underlying User token expires — every Instagram API call uses the
	 * non-expiring Page token (see get_valid_access_token()).
	 *
	 * @since 0.20.3
	 * @return bool True if authenticated
	 */
	public function is_authenticated(): bool {
		$account = $this->get_account();
		if ( empty( $account ) || ! is_array( $account ) || empty( $account['access_token'] ) ) {
			return false;
		}

		if ( self::INSTAGRAM_LOGIN !== ( $account['auth_method'] ?? '' ) && ! empty( $account['page_access_token'] ) ) {
			return true;
		}

		if ( isset( $account['token_expires_at'] ) && time() > intval( $account['token_expires_at'] ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Schedule a proactive WP-Cron token refresh.
	 *
	 * No-op when a Page token is stored — Page tokens never expire, so there
	 * is nothing to refresh and any scheduled event would only produce
	 * refresh failures. Any existing scheduled event is cleared.
	 *
	 * @since 0.20.3
	 * @return bool True if an event was scheduled, false otherwise.
	 */
	public function schedule_proactive_refresh(): bool {
		$account = $this->get_account();
		if ( self::INSTAGRAM_LOGIN !== ( $account['auth_method'] ?? '' ) && ! empty( $account['page_access_token'] ) ) {
			wp_clear_scheduled_hook( $this->get_cron_hook_name() );
			return false;
		}

		return parent::schedule_proactive_refresh();
	}

	/**
	 * Get stored Facebook Page ID linked to the Instagram Business account.
	 *
	 * @since 0.20.3
	 * @return string|null Page ID or null
	 */
	public function get_page_id(): ?string {
		$account = $this->get_account();
		if ( empty( $account ) || ! is_array( $account ) || empty( $account['page_id'] ) ) {
			return null;
		}
		return $account['page_id'];
	}

	/**
	 * Get stored Page access token.
	 *
	 * Non-expiring when derived from a long-lived User token during OAuth.
	 *
	 * @since 0.20.3
	 * @return string|null Page access token or null
	 */
	public function get_page_access_token(): ?string {
		$account = $this->get_account();
		if ( empty( $account ) || ! is_array( $account ) || empty( $account['page_access_token'] ) ) {
			return null;
		}
		return $account['page_access_token'];
	}

	/**
	 * WP_Error code returned when the Page access token required by the
	 * Messaging API is not stored on the account (requires re-auth).
	 */
	const PAGE_TOKEN_ERROR_CODE = 'instagram_page_token_required';

	/**
	 * Resolve the Page ID and Page access token required by the Messaging API.
	 *
	 * When either value is absent (account connected before Page tokens were
	 * stored), callers get a clear reconnect instruction instead of a raw
	 * Graph authorization error.
	 *
	 * @since 0.21.0
	 * @return array{id: string, access_token: string}|\WP_Error
	 */
	public function get_page_context(): array|\WP_Error {
		$page_id    = $this->get_page_id();
		$page_token = $this->get_page_access_token();

		if ( empty( $page_id ) || empty( $page_token ) ) {
			return $this->missing_page_token_error();
		}

		return array(
			'id'           => $page_id,
			'access_token' => $page_token,
		);
	}

	private function missing_page_token_error(): \WP_Error {
		return new \WP_Error(
			self::PAGE_TOKEN_ERROR_CODE,
			__( 'Instagram messaging requires a Page access token. Reconnect Instagram to grant one.', 'data-machine-socials' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * Subscribe the app to the Facebook Page's messaging fields.
	 *
	 * `GET /{page-id}/subscribed_apps` returns an empty list until an app
	 * explicitly subscribes to the Page, which is why the Conversations API
	 * refuses fully-granted Page tokens with "Requires permission:
	 * pages_messaging" / "Application does not have the capability". This
	 * call is what wires the app into the Page so messaging endpoints work.
	 *
	 * Non-fatal by design: called during handle_oauth_callback() after the
	 * account is otherwise resolved. A subscription failure here must never
	 * break a connect that is already valid for publishing and comments —
	 * it is logged and the outcome is stored so `instagram status` can
	 * surface it instead.
	 *
	 * @since 0.21.1
	 * @param string $page_id           Facebook Page ID.
	 * @param string $page_access_token Page access token (requires pages_manage_metadata, already granted).
	 * @return array{subscribed: bool, fields: array} Outcome to store on the account.
	 */
	private function subscribe_app_to_page( string $page_id, string $page_access_token ): array {
		$result = HttpClient::post(
			self::FB_API_URL . '/' . rawurlencode( $page_id ) . '/subscribed_apps',
			array(
				'context' => 'Instagram OAuth - Subscribe App to Page',
				'timeout' => 30,
				'body'    => array(
					'subscribed_fields' => implode( ',', self::PAGE_SUBSCRIBED_FIELDS ),
					'access_token'      => $page_access_token,
				),
			)
		);

		$body    = ! empty( $result['success'] ) ? json_decode( $result['data'], true ) : null;
		$success = ! empty( $result['success'] ) && ! empty( $body['success'] );

		if ( ! $success ) {
			do_action(
				'datamachine_log',
				'warning',
				'Instagram OAuth: failed to subscribe app to Page for messaging. Messaging endpoints will remain unavailable until this succeeds. Connect otherwise proceeded normally.',
				array(
					'page_id' => $page_id,
					'error'   => $result['error'] ?? ( $body['error']['message'] ?? 'Unknown error' ),
				)
			);
		}

		return array(
			'subscribed' => $success,
			'fields'     => $success ? self::PAGE_SUBSCRIBED_FIELDS : array(),
		);
	}

	/**
	 * Check the Page's live subscribed_apps state via the Graph API.
	 *
	 * Used by `wp datamachine-socials instagram status` to report the real
	 * subscription state rather than the value stored at connect time, which
	 * can drift if the subscription is later revoked or fails after storage.
	 *
	 * @since 0.21.1
	 * @return array{subscribed: bool, fields: array}|null Live status, or null if the account has no Page context or the check failed.
	 */
	public function get_live_page_subscription_status(): ?array {
		$page_id    = $this->get_page_id();
		$page_token = $this->get_page_access_token();

		if ( empty( $page_id ) || empty( $page_token ) ) {
			return null;
		}

		$result = HttpClient::get(
			self::FB_API_URL . '/' . rawurlencode( $page_id ) . '/subscribed_apps?access_token=' . rawurlencode( $page_token ),
			array( 'context' => 'Instagram OAuth - Check Page Subscription' )
		);

		if ( empty( $result['success'] ) ) {
			return null;
		}

		$data = json_decode( $result['data'], true );
		if ( ! is_array( $data ) || ! isset( $data['data'] ) || ! is_array( $data['data'] ) ) {
			return null;
		}

		$fields = array();
		foreach ( $data['data'] as $app ) {
			if ( ! empty( $app['subscribed_fields'] ) && is_array( $app['subscribed_fields'] ) ) {
				$fields = array_unique( array_merge( $fields, $app['subscribed_fields'] ) );
			}
		}

		return array(
			'subscribed' => ! empty( $data['data'] ),
			'fields'     => array_values( $fields ),
		);
	}

	/**
	 * Get stored Instagram User ID
	 *
	 * @return string|null User ID or null
	 */
	public function get_user_id(): ?string {
		$account = $this->get_account();
		if ( empty( $account ) || ! is_array( $account ) || empty( $account['user_id'] ) ) {
			return null;
		}
		return $account['user_id'];
	}

	/*
	 * get_username() is inherited from BaseAuthProvider.
	 * Instagram already stores username under the canonical 'username' key.
	 */

	/**
	 * Get authorization URL for Instagram OAuth
	 *
	 * @return string Authorization URL
	 */
	public function get_authorization_url(): string {
		$config = $this->get_config();
		$is_ig  = self::INSTAGRAM_LOGIN === ( $config['auth_method'] ?? '' );
		$state  = $this->oauth2->create_state( 'instagram', array( 'auth_method' => $is_ig ? self::INSTAGRAM_LOGIN : self::FACEBOOK_LOGIN ) );
		$params = array(
			'client_id'            => $config[ $is_ig ? 'instagram_app_id' : 'app_id' ] ?? '',
			'redirect_uri'         => $this->get_callback_url(),
			'scope'                => $is_ig ? self::INSTAGRAM_SCOPES : self::SCOPES,
			'response_type'        => 'code',
			'state'                => $state,
			'force_authentication' => '1',
		);

		if ( $is_ig ) {
			$params['enable_fb_login'] = '0';
		}

		return $this->oauth2->get_authorization_url( $is_ig ? self::INSTAGRAM_AUTH_URL : self::AUTH_URL, $params );
	}

	/**
	 * Handle OAuth callback from Instagram
	 */
	public function handle_oauth_callback() {
		$config = $this->get_config();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth2Handler consumes and verifies state before exchanging the code.
		$state   = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$payload = $this->oauth2->peek_state( 'instagram', $state );
		$is_ig   = self::INSTAGRAM_LOGIN === ( $payload['auth_method'] ?? '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state parameter provides CSRF protection via OAuth2Handler
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';

		return $this->oauth2->handle_callback(
			'instagram',
			$is_ig ? self::INSTAGRAM_TOKEN_URL : self::TOKEN_URL,
			array(
				'client_id'     => $config[ $is_ig ? 'instagram_app_id' : 'app_id' ] ?? '',
				'client_secret' => $config[ $is_ig ? 'instagram_app_secret' : 'app_secret' ] ?? '',
				'grant_type'    => 'authorization_code',
				'redirect_uri'  => $this->get_callback_url(),
				'code'          => $code,
			),
			function ( $short_lived_token_data ) use ( $config, $is_ig ) {
				if ( $is_ig ) {
					return $this->resolve_instagram_login_account( $short_lived_token_data, $config );
				}

				$access_token = $short_lived_token_data['access_token'];

				/*
				 * Facebook Login doesn't return user_id in token response.
				 * Fetch Instagram Business Account ID from Facebook Graph API.
				 * resolve_instagram_account_from_facebook_token() returns both id and
				 * username in one call, so we capture both up front and avoid a second
				 * round trip below. It also returns the linked Page's id and
				 * access_token — a Page token derived from the long-lived User token
				 * never expires and is what all Instagram API calls should use.
				 */
				$resolved_username = '';
				$page_id           = '';
				$page_access_token = '';
				$user_id           = $short_lived_token_data['user_id'] ?? null;
				if ( empty( $user_id ) ) {
					$resolved = $this->resolve_instagram_account_from_facebook_token( $access_token );
					if ( is_wp_error( $resolved ) ) {
						return new \WP_Error( 'instagram_missing_user_id', $resolved->get_error_message() );
					}
					$user_id           = $resolved['id'];
					$resolved_username = $resolved['username'] ?? '';
					$page_id           = $resolved['page_id'] ?? '';
					$page_access_token = $resolved['page_access_token'] ?? '';
				}

				if ( empty( $user_id ) ) {
					return new \WP_Error( 'instagram_missing_user_id', 'Could not determine Instagram user ID.' );
				}

				/*
				 * Try Facebook token extension (fb_exchange_token) for Facebook Login tokens.
				 * Falls back to Instagram ig_exchange_token for backward compatibility.
				 */
				$long_lived = $this->exchange_for_long_lived_token_fb( $access_token, $config );
				if ( is_wp_error( $long_lived ) ) {
					// Fallback: try Instagram endpoint (legacy Basic Display tokens).
					$long_lived = $this->exchange_for_long_lived_token( $access_token, $user_id, $config );
				}

				if ( is_wp_error( $long_lived ) ) {
					return $long_lived;
				}

				$long_lived['user_id']     = $user_id;
				$long_lived['auth_method'] = self::FACEBOOK_LOGIN;

				if ( '' !== $page_id ) {
					$long_lived['page_id'] = $page_id;
				}
				if ( '' !== $page_access_token ) {
					$long_lived['page_access_token'] = $page_access_token;
				}

				/*
				 * Subscribe the app to the Page so the Conversations API can deliver
				 * Instagram/Messenger messaging events. Without this, subscribed_apps
				 * stays empty and messaging endpoints refuse even fully-granted tokens.
				 * Non-fatal: a subscription failure must never break a connect that is
				 * otherwise valid for publishing and comments.
				 */
				if ( '' !== $page_id && '' !== $page_access_token ) {
					$subscription                         = $this->subscribe_app_to_page( $page_id, $page_access_token );
					$long_lived['page_subscribed']        = $subscription['subscribed'];
					$long_lived['page_subscribed_fields'] = $subscription['fields'];
				}

				/*
				 * Username preference: use the value already resolved from /me/accounts
				 * when present (Facebook Login path). Only hit the username-only endpoint
				 * as a fallback for legacy Instagram Basic Display tokens.
				 */
				$username = $resolved_username;
				if ( '' === $username ) {
					$looked_up = $this->get_username_from_token( $long_lived['access_token'], $user_id );
					if ( is_wp_error( $looked_up ) ) {
						do_action(
							'datamachine_log',
							'warning',
							'Instagram OAuth: username lookup failed, storing empty value. ' . $looked_up->get_error_message(),
							array( 'user_id' => $user_id )
						);
						$username = '';
					} else {
						$username = $looked_up;
					}
				}
				$long_lived['username'] = $username;

				return $long_lived;
			},
			null, // No token transform needed after exchange
			function ( $account_data ) {
				$saved = $this->save_account( $account_data );
				if ( $saved ) {
					$this->schedule_proactive_refresh();
				}
				return $saved;
			}
		);
	}

	/** Exchange the Instagram token and resolve the professional account without a Page. */
	private function resolve_instagram_login_account( array $short_lived, array $config ): array|\WP_Error {
		$user_id = (string) ( $short_lived['user_id'] ?? '' );
		$account = $this->exchange_for_long_lived_token(
			$short_lived['access_token'],
			$user_id,
			array( 'app_secret' => $config['instagram_app_secret'] ?? '' )
		);
		if ( is_wp_error( $account ) ) {
			return $account;
		}

		$result  = HttpClient::get(
			self::INSTAGRAM_API_URL . '/me?' . http_build_query( array(
				'fields'       => 'user_id,username',
				'access_token' => $account['access_token'],
			) ),
			array( 'context' => 'Instagram Login - Resolve Account' )
		);
		$profile = $result['success'] ? json_decode( $result['data'], true, 512, JSON_BIGINT_AS_STRING ) : array();
		if ( empty( $profile['user_id'] ) || empty( $profile['username'] ) ) {
			return new \WP_Error( 'instagram_profile_unavailable', __( 'Could not resolve the Instagram professional account.', 'data-machine-socials' ) );
		}

		$account['auth_method']       = self::INSTAGRAM_LOGIN;
		$account['login_user_id']     = $user_id;
		$account['user_id']           = (string) $profile['user_id'];
		$account['username']          = $profile['username'];
		$fields                       = array( 'comments', 'messages' );
		$result                       = HttpClient::post(
			self::INSTAGRAM_API_URL . '/' . rawurlencode( $account['user_id'] ) . '/subscribed_apps?subscribed_fields=' . implode( ',', $fields ),
			array(
				'context' => 'Instagram Login - Subscribe App',
				'headers' => array( 'Authorization' => 'Bearer ' . $account['access_token'] ),
			)
		);
		$body                         = $result['success'] ? json_decode( $result['data'], true ) : array();
		$account['subscribed']        = ! empty( $body['success'] );
		$account['subscribed_fields'] = $account['subscribed'] ? $fields : array();
		if ( ! $account['subscribed'] ) {
			do_action( 'datamachine_log', 'warning', 'Instagram Login: webhook subscription failed. Connection proceeded normally.', array( 'user_id' => $account['user_id'] ) );
		}
		return $account;
	}

	/**
	 * Resolve the Instagram Business Account from a Facebook User Access Token.
	 *
	 * Queries the user's Facebook Pages and extracts the first connected
	 * Instagram Business Account, returning its id and username plus the
	 * owning Page's id and access_token so callers can store a non-expiring
	 * Page token in the same round trip.
	 *
	 * @param string $access_token Facebook User Access Token.
	 * @return array{id: string, username: string, page_id: string, page_access_token: string}|\WP_Error Account data or error.
	 */
	private function resolve_instagram_account_from_facebook_token( string $access_token ): array|\WP_Error {
		$url = self::FB_API_URL . '/me/accounts?fields=access_token,id,instagram_business_account{id,username}&access_token=' . $access_token;

		$result = HttpClient::get( $url, array( 'context' => 'Instagram OAuth - Resolve IG Account' ) );

		if ( ! $result['success'] ) {
			return new \WP_Error( 'instagram_fb_resolve_failed', 'Failed to resolve Instagram account from Facebook token: ' . $result['error'] );
		}

		$body      = $result['data'];
		$data      = json_decode( $body, true );
		$http_code = $result['status_code'];

		if ( 200 !== $http_code || isset( $data['error'] ) ) {
			$error_message = $data['error']['message'] ?? 'Failed to resolve Instagram account.';
			return new \WP_Error( 'instagram_fb_resolve_error', $error_message, $data );
		}

		if ( empty( $data['data'] ) || ! is_array( $data['data'] ) ) {
			return new \WP_Error( 'instagram_no_pages', 'No Facebook Pages found. Link your Instagram Business account to a Facebook Page.' );
		}

		foreach ( $data['data'] as $page ) {
			if ( ! empty( $page['instagram_business_account']['id'] ) ) {
				return array(
					'id'                => (string) $page['instagram_business_account']['id'],
					'username'          => (string) ( $page['instagram_business_account']['username'] ?? '' ),
					'page_id'           => (string) ( $page['id'] ?? '' ),
					'page_access_token' => (string) ( $page['access_token'] ?? '' ),
				);
			}
		}

		return new \WP_Error( 'instagram_no_linked_account', 'No Instagram Business Account linked to any Facebook Page.' );
	}

	/**
	 * Exchange short-lived Facebook token for long-lived token.
	 *
	 * Uses Facebook's fb_exchange_token grant for tokens obtained via Facebook Login.
	 *
	 * @param string $short_lived_token Short-lived Facebook access token.
	 * @param array  $config OAuth configuration.
	 * @return array|\WP_Error Token data or error.
	 */
	private function exchange_for_long_lived_token_fb( string $short_lived_token, array $config ): array|\WP_Error {
		do_action( 'datamachine_log', 'debug', 'Instagram OAuth: Exchanging short-lived Facebook token for long-lived token' );

		$params = array(
			'grant_type'        => 'fb_exchange_token',
			'client_id'         => $config['app_id'] ?? '',
			'client_secret'     => $config['app_secret'] ?? '',
			'fb_exchange_token' => $short_lived_token,
		);
		$url    = self::FB_API_URL . '/oauth/access_token?' . http_build_query( $params );

		$result = HttpClient::get( $url, array( 'context' => 'Instagram OAuth' ) );

		if ( ! $result['success'] ) {
			return new \WP_Error( 'instagram_fb_exchange_request_failed', $result['error'] );
		}

		$body      = $result['data'];
		$data      = json_decode( $body, true );
		$http_code = $result['status_code'];

		if ( 200 !== $http_code || empty( $data['access_token'] ) ) {
			$error_message = $data['error']['message'] ?? $data['error_description'] ?? 'Failed to exchange Facebook token.';
			return new \WP_Error( 'instagram_fb_exchange_failed', $error_message, $data );
		}

		$expires_in = $data['expires_in'] ?? 3600 * 24 * 60;
		$expires_at = time() + intval( $expires_in );

		return array(
			'access_token'     => $data['access_token'],
			'token_expires_at' => $expires_at,
		);
	}

	/**
	 * Exchange short-lived token for long-lived token (Instagram-specific, legacy).
	 *
	 * Uses Instagram's ig_exchange_token grant for Basic Display tokens.
	 *
	 * @param string $short_lived_token Short-lived access token.
	 * @param string $user_id Instagram user ID.
	 * @param array  $config OAuth configuration.
	 * @return array|\WP_Error Token data or error.
	 */
	private function exchange_for_long_lived_token( string $short_lived_token, string $user_id, array $config ): array|\WP_Error {
		do_action( 'datamachine_log', 'debug', 'Instagram OAuth: Exchanging short-lived token for long-lived token' );

		$params = array(
			'grant_type'    => 'ig_exchange_token',
			'client_secret' => $config['app_secret'] ?? '',
			'access_token'  => $short_lived_token,
		);
		$url    = self::GRAPH_API_URL . '/access_token?' . http_build_query( $params );

		$result = HttpClient::get( $url, array( 'context' => 'Instagram OAuth' ) );

		if ( ! $result['success'] ) {
			return new \WP_Error( 'instagram_oauth_exchange_request_failed', $result['error'] );
		}

		$body      = $result['data'];
		$data      = json_decode( $body, true );
		$http_code = $result['status_code'];

		if ( 200 !== $http_code || empty( $data['access_token'] ) ) {
			$error_message = $data['error']['message'] ?? $data['error_description'] ?? 'Failed to retrieve long-lived access token from Instagram.';
			return new \WP_Error( 'instagram_oauth_exchange_failed', $error_message, $data );
		}

		$long_lived_token = $data['access_token'];
		$expires_in       = $data['expires_in'] ?? 3600 * 24 * 60;
		$expires_at       = time() + intval( $expires_in );

		return array(
			'access_token'     => $long_lived_token,
			'user_id'          => $user_id,
			'token_expires_at' => $expires_at,
		);
	}

	/**
	 * Get the Instagram username for a given user ID.
	 *
	 * Used as the fallback path when an OAuth flow does not surface the
	 * username up front (e.g. legacy Instagram Basic Display tokens, or
	 * out-of-band backfills). Hits the Facebook Graph API because all
	 * tokens issued by this provider — including IG Basic Display — are
	 * accepted there, while graph.instagram.com rejects FB-flavored tokens
	 * with "Cannot parse access token".
	 *
	 * @param string $access_token Access token (FB-flavored or IG-flavored).
	 * @param string $user_id      Instagram Business Account ID.
	 * @return string|\WP_Error Username or error.
	 */
	private function get_username_from_token( string $access_token, string $user_id ): string|\WP_Error {
		$url = self::FB_API_URL . "/{$user_id}?fields=username&access_token={$access_token}";

		$result = HttpClient::get(
			$url,
			array(
				'context' => 'Instagram Authentication',
			)
		);

		if ( ! $result['success'] ) {
			return new \WP_Error( 'instagram_username_fetch_failed', $result['error'] );
		}

		$body      = $result['data'];
		$data      = json_decode( $body, true );
		$http_code = $result['status_code'];

		if ( 200 !== $http_code || isset( $data['error'] ) ) {
			$error_message = $data['error']['message'] ?? 'Failed to fetch Instagram username.';
			return new \WP_Error( 'instagram_username_fetch_failed', $error_message, $data );
		}

		return $data['username'] ?? '';
	}

	/**
	 * Get stored Instagram account details
	 *
	 * @return array|null Account details or null
	 */
	public function get_account_details(): ?array {
		$account = $this->get_account();
		if ( empty( $account ) || ! is_array( $account ) ) {
			return null;
		}
		return $account;
	}

	/**
	 * Remove stored Instagram account details
	 *
	 * @return bool Success status
	 */
	public function remove_account(): bool {
		return $this->clear_account();
	}
}
