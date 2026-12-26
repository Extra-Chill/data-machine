<?php
/**
 * Agent Auth Callback Handler
 *
 * Receives bearer tokens from external Data Machine authorize flows.
 * When another DM instance redirects back with ?token=datamachine_...,
 * this endpoint captures the token and stores it securely.
 *
 * Flow (from this site's perspective — we are the RECEIVING side):
 * 1. `wp datamachine external connect` records a single-use pending
 *    authorization (state) for a remote site + agent and opens the remote
 *    authorize URL with that state.
 * 2. Human approves on remote site
 * 3. Remote site redirects to: our-site.com/wp-json/datamachine/v1/agent/auth/callback?token=X&agent_slug=Y&state=S
 * 4. This handler accepts the token only for a matching, unexpired pending
 *    state, consumes the state, and stores the token under the remote site
 *    recorded at connect time.
 *
 * Storage: tokens are stored in a network option keyed by remote site + agent slug.
 * Format: datamachine_external_tokens = { "remote.example/content-agent": { token, agent_slug, agent_id, received_at } }
 *
 * @package DataMachine\Core\Auth
 * @since 0.56.0
 */

namespace DataMachine\Core\Auth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AgentAuthCallback {

	/**
	 * Option key for storing received external tokens.
	 */
	const OPTION_KEY = 'datamachine_external_tokens';

	/**
	 * Site transient prefix for pending authorizations.
	 */
	const STATE_TRANSIENT_PREFIX = 'datamachine_ext_auth_';

	/**
	 * Lifetime of a pending authorization, in seconds.
	 */
	const STATE_TTL = 900;

	/**
	 * Maximum accepted bearer token length.
	 */
	const MAX_TOKEN_LENGTH = 512;

	/**
	 * Register hooks.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the callback route.
	 */
	public function register_routes(): void {
		register_rest_route(
			'datamachine/v1',
			'/agent/auth/callback',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_callback' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'token'      => array(
						'required' => false,
						'type'     => 'string',
					),
					'agent_slug' => array(
						'required' => false,
						'type'     => 'string',
					),
					'agent_id'   => array(
						'required' => false,
						'type'     => 'integer',
					),
					'error'      => array(
						'required' => false,
						'type'     => 'string',
					),
					'state'      => array(
						'required' => false,
						'type'     => 'string',
					),
				),
			)
		);
	}

	/**
	 * Handle the OAuth callback — store token or show error.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return void Renders HTML result page.
	 */
	public function handle_callback( \WP_REST_Request $request ) {
		$pending = self::consume_pending_state( (string) $request->get_param( 'state' ) );
		$error   = sanitize_text_field( (string) $request->get_param( 'error' ) );

		if ( null === $pending ) {
			$this->render_result_page( false, 'This authorization request was not started from this site or has expired. Run <code>wp datamachine external connect</code> again.' );
			exit;
		}

		if ( ! empty( $error ) ) {
			$this->render_result_page( false, $this->get_error_message( $error ) );
			exit;
		}

		$token      = sanitize_text_field( (string) $request->get_param( 'token' ) );
		$agent_slug = sanitize_text_field( (string) $request->get_param( 'agent_slug' ) );
		$agent_id   = (int) $request->get_param( 'agent_id' );

		if ( ! self::is_valid_token( $token ) ) {
			$this->render_result_page( false, 'No valid token received in callback.' );
			exit;
		}

		if ( '' === $agent_slug || $agent_slug !== $pending['agent_slug'] ) {
			$this->render_result_page( false, 'The callback agent does not match the pending authorization.' );
			exit;
		}

		// The remote site comes from the pending authorization, not request headers.
		$remote_site = $pending['remote_site'];

		// Store the token.
		$storage_key = $this->store_token( $remote_site, $agent_slug, $token, $agent_id );

		do_action(
			'datamachine_log',
			'info',
			'External agent token received via callback',
			array(
				'remote_site'  => $remote_site,
				'agent_slug'   => $agent_slug,
				'agent_id'     => $agent_id,
				'storage_key'  => $storage_key,
				'initiated_by' => $pending['user_id'],
			)
		);

		$this->render_result_page(
			true,
			sprintf(
				'Token received for agent <strong>%s</strong> from <strong>%s</strong>. Stored as <code>%s</code>.',
				esc_html( $agent_slug ),
				esc_html( $remote_site ),
				esc_html( $storage_key )
			)
		);
		exit;
	}

	/**
	 * Record a single-use pending authorization for a remote site + agent.
	 *
	 * @param string $remote_site Normalized remote site host.
	 * @param string $agent_slug  Agent slug on the remote site.
	 * @return string Opaque state value to send with the authorize request.
	 */
	public static function create_pending_state( string $remote_site, string $agent_slug ): string {
		$state = bin2hex( random_bytes( 24 ) );

		set_site_transient(
			self::state_transient_key( $state ),
			array(
				'remote_site' => $remote_site,
				'agent_slug'  => $agent_slug,
				'user_id'     => get_current_user_id(),
				'blog_id'     => get_current_blog_id(),
				'expires'     => time() + self::STATE_TTL,
			),
			self::STATE_TTL
		);

		return $state;
	}

	/**
	 * Look up and consume a pending authorization.
	 *
	 * @param string $state State value from the callback.
	 * @return array|null Pending record, or null when absent, expired, or for another site.
	 */
	public static function consume_pending_state( string $state ): ?array {
		if ( ! preg_match( '/^[a-f0-9]{48}$/', $state ) ) {
			return null;
		}

		$key     = self::state_transient_key( $state );
		$pending = get_site_transient( $key );
		if ( ! is_array( $pending ) ) {
			return null;
		}

		delete_site_transient( $key );

		if ( (int) ( $pending['expires'] ?? 0 ) < time()
			|| (int) ( $pending['blog_id'] ?? 0 ) !== get_current_blog_id()
			|| '' === (string) ( $pending['remote_site'] ?? '' )
			|| '' === (string) ( $pending['agent_slug'] ?? '' ) ) {
			return null;
		}

		return array(
			'remote_site' => (string) $pending['remote_site'],
			'agent_slug'  => (string) $pending['agent_slug'],
			'user_id'     => (int) ( $pending['user_id'] ?? 0 ),
		);
	}

	/**
	 * Whether a value looks like a Data Machine agent bearer token.
	 *
	 * @param string $token Candidate token.
	 * @return bool
	 */
	public static function is_valid_token( string $token ): bool {
		return strlen( $token ) <= self::MAX_TOKEN_LENGTH
			&& (bool) preg_match( '/^datamachine_[A-Za-z0-9_%\-]+$/', $token );
	}

	/**
	 * Transient key for a state value.
	 *
	 * @param string $state State value.
	 * @return string
	 */
	private static function state_transient_key( string $state ): string {
		return self::STATE_TRANSIENT_PREFIX . substr( hash( 'sha256', $state ), 0, 32 );
	}

	/**
	 * Store an external token.
	 *
	 * @param string $remote_site Remote site domain.
	 * @param string $agent_slug  Agent slug on the remote site.
	 * @param string $token       Raw bearer token.
	 * @param int    $agent_id    Agent ID on the remote site.
	 * @return string Storage key.
	 */
	private function store_token( string $remote_site, string $agent_slug, string $token, int $agent_id ): string {
		$key    = $remote_site . '/' . $agent_slug;
		$tokens = get_option( self::OPTION_KEY, array() );

		$tokens[ $key ] = array(
			'remote_site' => $remote_site,
			'agent_slug'  => $agent_slug,
			'agent_id'    => $agent_id,
			'token'       => $token,
			'received_at' => gmdate( 'Y-m-d H:i:s' ),
		);

		update_option( self::OPTION_KEY, $tokens, false );

		return $key;
	}

	/**
	 * Get human-readable error message.
	 *
	 * @param string $error Error code.
	 * @return string
	 */
	private function get_error_message( string $error ): string {
		$messages = array(
			'access_denied'         => 'Authorization was denied by the user.',
			'not_authenticated'     => 'User was not logged in on the remote site.',
			'agent_not_found'       => 'The requested agent was not found on the remote site.',
			'token_creation_failed' => 'The remote site failed to create a token.',
			'invalid_nonce'         => 'Security validation failed. Please try again.',
			'invalid_scope'         => 'The requested token scope is not available on the remote site.',
		);

		return $messages[ $error ] ?? sprintf( 'Authorization failed: %s', esc_html( $error ) );
	}

	/**
	 * Render a simple result page.
	 *
	 * @param bool   $success Whether the operation succeeded.
	 * @param string $message HTML message to display.
	 */
	private function render_result_page( bool $success, string $message ): void {
		$site_name = get_bloginfo( 'name' );
		$icon      = $success ? '&#10003;' : '&#10007;';
		$color     = $success ? '#00a32a' : '#d63638';
		$title     = $success ? 'Authorization Complete' : 'Authorization Failed';
		$bg_color  = $success ? '#edfaef' : '#fcf0f1';

		header( 'Content-Type: text/html; charset=utf-8' );

		echo '<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title>' . esc_html( $title ) . ' &mdash; ' . esc_html( $site_name ) . '</title>
	<style>
		* { margin: 0; padding: 0; box-sizing: border-box; }
		body {
			font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
			background: #f0f0f1;
			color: #1d2327;
			min-height: 100vh;
			display: flex;
			align-items: center;
			justify-content: center;
			padding: 2rem;
		}
		.result-container {
			background: #fff;
			border-radius: 8px;
			box-shadow: 0 1px 3px rgba(0,0,0,0.1);
			max-width: 480px;
			width: 100%;
			padding: 2rem;
			text-align: center;
		}
		.result-icon {
			width: 48px;
			height: 48px;
			border-radius: 50%;
			background: ' . esc_attr( $bg_color ) . ';
			color: ' . esc_attr( $color ) . ';
			font-size: 1.5rem;
			line-height: 48px;
			margin: 0 auto 1rem;
		}
		h1 {
			font-size: 1.25rem;
			font-weight: 600;
			margin-bottom: 0.75rem;
		}
		.message {
			font-size: 0.9375rem;
			color: #50575e;
			line-height: 1.5;
		}
		.message code {
			background: #f6f7f7;
			padding: 0.125rem 0.375rem;
			border-radius: 3px;
			font-size: 0.8125rem;
		}
		.close-hint {
			margin-top: 1.5rem;
			font-size: 0.8125rem;
			color: #a7aaad;
		}
	</style>
</head>
<body>
	<div class="result-container">
		<div class="result-icon">' . esc_html( $icon ) . '</div>
		<h1>' . esc_html( $title ) . '</h1>
		<p class="message">' . wp_kses_post( $message ) . '</p>
		<p class="close-hint">You can close this window.</p>
	</div>
</body>
</html>';
	}

	/**
	 * Get a stored external token programmatically.
	 *
	 * @param string $remote_site Remote site domain (e.g., "remote.example").
	 * @param string $agent_slug  Agent slug on the remote site.
	 * @return string|null Raw token or null if not stored.
	 */
	public static function get_token( string $remote_site, string $agent_slug ): ?string {
		$key    = $remote_site . '/' . $agent_slug;
		$tokens = get_option( self::OPTION_KEY, array() );

		if ( isset( $tokens[ $key ] ) && ! empty( $tokens[ $key ]['token'] ) ) {
			return $tokens[ $key ]['token'];
		}

		return null;
	}
}
