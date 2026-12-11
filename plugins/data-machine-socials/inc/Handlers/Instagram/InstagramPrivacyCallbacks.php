<?php
/** Meta deauthorization and data deletion callbacks for Instagram Login. */

namespace DataMachineSocials\Handlers\Instagram;

defined( 'ABSPATH' ) || exit;

final class InstagramPrivacyCallbacks {

	public static function register(): void {
		// Intercept only privacy actions on the core OAuth rewrite, before its admin-only dispatcher.
		add_action( 'template_redirect', array( self::class, 'dispatch' ), 4 );
	}

	public static function dispatch(): void {
		if ( 'instagram' !== get_query_var( 'datamachine_oauth_provider' ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification -- POSTs are authenticated by Meta's HMAC; the GET status is read-only.
		$action = isset( $_GET['instagram_action'] ) && is_string( $_GET['instagram_action'] ) ? sanitize_key( wp_unslash( $_GET['instagram_action'] ) ) : '';
		if ( ! in_array( $action, array( 'deauthorize', 'delete_data', 'deletion_status' ), true ) ) {
			return;
		}

		nocache_headers();
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'deletion_status' === $action && 'GET' === $method ) {
			$code = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
			if ( preg_match( '/\A[A-Za-z0-9]{32}\z/', $code ) && get_transient( 'dm_instagram_deletion_' . $code ) ) {
				wp_send_json( array( 'status' => 'complete' ) );
			}
			wp_send_json( array( 'status' => 'unknown' ), 404 );
		}
		if ( 'POST' !== $method || 'deletion_status' === $action ) {
			wp_send_json( array( 'error' => 'method_not_allowed' ), 405 );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verify the original base64url segments, without rewriting the signed bytes.
		$signed_request = isset( $_POST['signed_request'] ) && is_string( $_POST['signed_request'] ) ? wp_unslash( $_POST['signed_request'] ) : '';
		// phpcs:enable WordPress.Security.NonceVerification
		$result = self::process( new InstagramAuth(), $action, $signed_request );
		if ( is_wp_error( $result ) ) {
			wp_send_json( array( 'error' => $result->get_error_code() ), $result->get_error_data()['status'] );
		}
		wp_send_json( $result );
	}

	/** Remove only the site account that matches the signed Instagram identity. */
	public static function process( InstagramAuth $auth, string $action, string $signed_request ): array|\WP_Error {
		$user_id = self::verify_signed_request( $signed_request, (string) ( $auth->get_config()['instagram_app_secret'] ?? '' ) );
		if ( null === $user_id ) {
			return new \WP_Error( 'invalid_signed_request', 'Invalid Instagram signature.', array( 'status' => 403 ) );
		}

		$account = $auth->get_site_account();
		if ( InstagramAuth::INSTAGRAM_LOGIN === ( $account['auth_method'] ?? '' ) && in_array( $user_id, array( (string) ( $account['user_id'] ?? '' ), (string) ( $account['login_user_id'] ?? '' ) ), true ) ) {
			if ( ! $auth->delete_site_account() ) {
				return new \WP_Error( 'instagram_deletion_failed', 'Could not remove the Instagram account.', array( 'status' => 500 ) );
			}
			$auth->clear_proactive_refresh();
		}

		if ( 'delete_data' !== $action ) {
			return array( 'success' => true );
		}

		$code = wp_generate_password( 32, false, false );
		if ( ! set_transient( 'dm_instagram_deletion_' . $code, true, 30 * DAY_IN_SECONDS ) ) {
			return new \WP_Error( 'instagram_receipt_failed', 'Could not save the deletion receipt.', array( 'status' => 500 ) );
		}
		return array(
			'url'               => add_query_arg( array(
				'instagram_action' => 'deletion_status',
				'code'             => $code,
			), $auth->get_callback_url() ),
			'confirmation_code' => $code,
		);
	}

	/** Verify before trusting any fields in the payload. */
	private static function verify_signed_request( string $request, string $secret ): ?string {
		if ( '' === $secret || strlen( $request ) > 8192 || ! preg_match( '/\A([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\z/', $request, $matches ) ) {
			return null;
		}

		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Meta uses base64url for signed requests.
		$signature = base64_decode( strtr( $matches[1], '-_', '+/' ), true );
		if ( false === $signature || ! hash_equals( hash_hmac( 'sha256', $matches[2], $secret, true ), $signature ) ) {
			return null;
		}
		$payload = base64_decode( strtr( $matches[2], '-_', '+/' ), true );
		// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$data    = false === $payload ? null : json_decode( $payload, true, 512, JSON_BIGINT_AS_STRING );
		$user_id = $data['user_id'] ?? null;
		if ( 'HMAC-SHA256' !== ( $data['algorithm'] ?? '' ) || ( ! is_string( $user_id ) && ! is_int( $user_id ) ) || ! preg_match( '/\A[0-9]+\z/', (string) $user_id ) ) {
			return null;
		}
		return (string) $user_id;
	}
}
