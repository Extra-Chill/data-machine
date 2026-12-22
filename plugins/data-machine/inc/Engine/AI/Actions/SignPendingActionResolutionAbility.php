<?php
/**
 * Signed pending-action approval URLs.
 *
 * @package DataMachine\Engine\AI\Actions
 */

namespace DataMachine\Engine\AI\Actions;

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Status;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Auth\UserSessionAgentContext;

use function AgentsAPI\AI\Approvals\agents_pending_action_execution_principal;
use function AgentsAPI\AI\Approvals\agents_pending_action_model_caller;
use function AgentsAPI\AI\Approvals\agents_pending_action_model_self_resolution_error;
use function AgentsAPI\AI\Approvals\agents_resolve_pending_action_permission;

defined( 'ABSPATH' ) || exit;

final class SignPendingActionResolutionAbility {

	public const AUTH_SOURCE = 'datamachine_signed_pending_action';

	private const OPTION_SECRET        = 'datamachine_pending_action_resolution_secret';
	private const DEFAULT_LIFETIME     = 604800;
	private const MAX_TOKEN_LIFETIME   = 2592000;
	private const TOKEN_VERSION        = 1;
	private const RESOLVE_ROUTE        = '/actions/resolve-by-token';
	private const TOKEN_QUERY_ARG      = 't';
	private const CONFIRM_FIELD        = 'confirm';
	private const HTML_RESPONSE_FILTER = 'datamachine_pending_action_resolution_token_html';

	/** @var bool */
	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->register_ability();
		$this->register_rest_route();
		$this->register_html_response_sender();
		self::$registered = true;
	}

	/**
	 * Register the signing ability.
	 */
	private function register_ability(): void {
		$register = function () {
			wp_register_ability(
				'datamachine/sign-pending-action-resolution',
				array(
					'label'               => __( 'Sign Pending Action Resolution', 'data-machine' ),
					'description'         => __( 'Create signed approve and reject URLs for a pending action.', 'data-machine' ),
					'category'            => 'datamachine-actions',
					'input_schema'        => self::input_schema(),
					'output_schema'       => self::output_schema(),
					'execute_callback'    => array( self::class, 'execute_for_caller' ),
					'permission_callback' => array( self::class, 'check_permission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- External WordPress Abilities API registration hook.
		if ( doing_action( 'wp_abilities_api_init' ) ) {
			$register();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- External WordPress Abilities API registration hook.
		} elseif ( ! did_action( 'wp_abilities_api_init' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- External WordPress Abilities API registration hook.
			add_action( 'wp_abilities_api_init', $register );
		}
	}

	/**
	 * Register the public resolution endpoint.
	 */
	private function register_rest_route(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core REST API registration hook.
		add_action(
			'rest_api_init',
			function () {
				register_rest_route(
					'datamachine/v1',
					self::RESOLVE_ROUTE,
					array(
						// GET only previews (link unfurlers and mail scanners fetch it);
						// the decision is a POST from the rendered confirmation page.
						'methods'             => array( 'GET', 'POST' ),
						'callback'            => array( self::class, 'handle_rest' ),
						'permission_callback' => '__return_true',
						'args'                => array(
							self::TOKEN_QUERY_ARG => array(
								'required'          => true,
								'type'              => 'string',
								'sanitize_callback' => 'sanitize_text_field',
							),
						),
					)
				);
			}
		);
	}

	/**
	 * Serve browser confirmation responses as raw HTML instead of JSON strings.
	 */
	private function register_html_response_sender(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core REST response filter.
		add_filter(
			'rest_pre_serve_request',
			static function ( bool $served, $result, \WP_REST_Request $request ): bool {
				if ( '/datamachine/v1' . self::RESOLVE_ROUTE !== $request->get_route() || ! $result instanceof \WP_REST_Response ) {
					return $served;
				}

				$data = $result->get_data();
				if ( ! is_string( $data ) ) {
					return $served;
				}

				$headers      = $result->get_headers();
				$content_type = (string) ( $headers['Content-Type'] ?? $headers['content-type'] ?? '' );
				if ( ! str_contains( strtolower( $content_type ), 'text/html' ) ) {
					return $served;
				}

				status_header( $result->get_status() );
				foreach ( $headers as $header => $value ) {
					header( $header . ': ' . $value );
				}

				echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped HTML is assembled in html_response().
				return true;
			},
			10,
			3
		);
	}

	/**
	 * Ability permission: a model-driven call needs the same opt-in as resolving.
	 *
	 * @param mixed $input Ability input.
	 */
	public static function check_permission( $input = array() ): bool {
		if ( ! PermissionHelper::can( 'use_tools' ) && ! PermissionHelper::can_manage() ) {
			return false;
		}

		return null === agents_pending_action_model_caller()
			|| agents_resolve_pending_action_permission( is_array( $input ) ? $input : array() );
	}

	/**
	 * Ability callback: sign only for callers that could resolve the action themselves.
	 *
	 * @param array $input Ability input.
	 */
	public static function execute_for_caller( array $input ): array {
		$action_id = isset( $input['action_id'] ) ? sanitize_text_field( (string) $input['action_id'] ) : '';
		$action    = '' === $action_id ? null : PendingActionStore::get( $action_id );

		// Missing IDs and actions are reported by execute().
		if ( null !== $action && ! self::caller_can_resolve( $action_id, $action ) ) {
			return array(
				'success'   => false,
				'error'     => 'You do not have permission to sign a resolution for this pending action.',
				'action_id' => $action_id,
			);
		}

		return self::execute( $input );
	}

	/**
	 * Whether the current caller holds the authority a signed URL would carry.
	 *
	 * @param string $action_id Pending action ID.
	 * @param array  $action    Stored pending action payload.
	 */
	private static function caller_can_resolve( string $action_id, array $action ): bool {
		if ( null !== agents_pending_action_model_self_resolution_error( $action_id, array( 'action_id' => $action_id ) ) ) {
			return false;
		}
		if ( PermissionHelper::is_trusted_runtime() ) {
			return true;
		}

		$principal = agents_pending_action_execution_principal() ?? PermissionHelper::get_execution_principal();
		if ( null === $principal ) {
			// Server-side code running for a logged-in user, outside REST.
			$user_id = get_current_user_id();
			if ( $user_id <= 0 || PermissionHelper::in_agent_context() ) {
				return false;
			}
			$principal = WP_Agent_Execution_Principal::user_session( $user_id, WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID );
		}

		return ResolvePendingActionAbility::actor_can_resolve( $action, WP_Agent_Resolution_Actor::from_principal( $principal ) );
	}

	/**
	 * Create signed approve/reject URLs for host code that delivers them to a person.
	 *
	 * The registered ability goes through execute_for_caller().
	 */
	public static function execute( array $input ): array {
		$action_id = isset( $input['action_id'] ) ? sanitize_text_field( (string) $input['action_id'] ) : '';
		if ( '' === $action_id ) {
			return array(
				'success' => false,
				'error'   => 'action_id is required.',
			);
		}

		$action = PendingActionStore::get( $action_id );
		if ( null === $action ) {
			return array(
				'success'   => false,
				'error'     => 'Pending action not found or already resolved.',
				'action_id' => $action_id,
			);
		}

		// A signed URL carries the resolution authority on its own, so only a
		// caller already allowed to resolve this action may mint one. Managers
		// keep operator-wide reach, matching the resolve surface.
		$scope_input = PermissionHelper::can_manage() ? array( 'operator_wide' => true ) : array();
		if ( ! PendingActionScope::can_access_payload( $action, $scope_input ) ) {
			return array(
				'success'   => false,
				'error'     => 'Pending action not found or already resolved.',
				'action_id' => $action_id,
			);
		}

		$lifetime   = self::normalize_lifetime( $input['lifetime'] ?? self::DEFAULT_LIFETIME );
		$expires_at = time() + $lifetime;

		return array(
			'success'     => true,
			'action_id'   => $action_id,
			'approve_url' => self::url_for_decision( $action_id, WP_Agent_Approval_Decision::ACCEPTED, $expires_at ),
			'reject_url'  => self::url_for_decision( $action_id, WP_Agent_Approval_Decision::REJECTED, $expires_at ),
			'expires_at'  => gmdate( 'c', $expires_at ),
		);
	}

	/**
	 * Public REST callback for signed URL resolution.
	 */
	public static function handle_rest( \WP_REST_Request $request ): \WP_REST_Response {
		$token = (string) $request->get_param( self::TOKEN_QUERY_ARG );

		if ( 'POST' === strtoupper( $request->get_method() ) ) {
			$result = hash_equals( self::confirm_signature( $token ), (string) $request->get_param( self::CONFIRM_FIELD ) )
				? self::resolve_token( $token )
				: array(
					'success'     => false,
					'error'       => 'Confirmation is missing or invalid. Open the link again and use the button on that page.',
					'status_code' => 400,
				);
		} else {
			$result = self::preview_token( $token );
		}

		$status = (int) ( $result['status_code'] ?? ( ! empty( $result['success'] ) ? 200 : 400 ) );
		unset( $result['status_code'] );

		if ( self::request_wants_json( $request ) ) {
			return new \WP_REST_Response( $result, $status );
		}

		$html     = ! empty( $result['requires_confirmation'] )
			? self::confirmation_page( $result, $token )
			: self::html_response( $result, $status );
		$response = new \WP_REST_Response( $html, $status );
		$response->header( 'Content-Type', 'text/html; charset=' . get_option( 'blog_charset', 'UTF-8' ) );
		return $response;
	}

	/**
	 * Verify a signed token and describe the action WITHOUT resolving it.
	 *
	 * Safe for GET: link previewers (chat apps, messaging clients), mail
	 * security scanners and prefetchers fetch URLs automatically, so a GET
	 * must never change state (#3604).
	 */
	public static function preview_token( string $token ): array {
		$payload = self::verify_token( $token );
		if ( is_wp_error( $payload ) ) {
			return array(
				'success'     => false,
				'error'       => $payload->get_error_message(),
				'status_code' => 'expired_token' === $payload->get_error_code() ? 410 : 400,
			);
		}

		$action_id = sanitize_text_field( (string) ( $payload['action_id'] ?? '' ) );
		$existing  = PendingActionStore::inspect( $action_id );
		if ( null === $existing ) {
			return array(
				'success'     => false,
				'error'       => 'Pending action not found or expired.',
				'action_id'   => $action_id,
				'status_code' => 410,
			);
		}

		$status = (string) ( $existing['status'] ?? WP_Agent_Pending_Action_Status::PENDING );
		if ( WP_Agent_Pending_Action_Status::PENDING !== $status ) {
			return array(
				'success'          => in_array( $status, array( WP_Agent_Approval_Decision::ACCEPTED, WP_Agent_Approval_Decision::REJECTED ), true ),
				'already_resolved' => true,
				'decision'         => $status,
				'action_id'        => $action_id,
				'kind'             => (string) ( $existing['kind'] ?? '' ),
				'status_code'      => 200,
			);
		}

		return array(
			'success'               => true,
			'requires_confirmation' => true,
			'decision'              => (string) $payload['decision'],
			'action_id'             => $action_id,
			'kind'                  => (string) ( $existing['kind'] ?? '' ),
			'summary'               => (string) ( $existing['summary'] ?? '' ),
			'preview'               => $existing['preview_data'] ?? ( $existing['preview'] ?? array() ),
			'confirm'               => array(
				'method'              => 'POST',
				self::TOKEN_QUERY_ARG => $token,
				self::CONFIRM_FIELD   => self::confirm_signature( $token ),
			),
			'status_code'           => 200,
		);
	}

	/**
	 * Confirmation signature carried only by the rendered confirmation page.
	 *
	 * Derived from the token with the resolution secret, so a POST must have
	 * come from a page this site rendered for that exact link.
	 */
	public static function confirm_signature( string $token ): string {
		return self::base64url_encode( hash_hmac( 'sha256', 'confirm|' . trim( $token ), self::secret(), true ) );
	}

	/**
	 * Resolve a signed token and return a structured result.
	 *
	 * Callers on the HTTP surface must reach this only from a confirmed POST.
	 */
	public static function resolve_token( string $token ): array {
		$payload = self::verify_token( $token );
		if ( is_wp_error( $payload ) ) {
			return array(
				'success'     => false,
				'error'       => $payload->get_error_message(),
				'status_code' => 'expired_token' === $payload->get_error_code() ? 410 : 400,
			);
		}

		$action_id = sanitize_text_field( (string) ( $payload['action_id'] ?? '' ) );
		$decision  = sanitize_text_field( (string) ( $payload['decision'] ?? '' ) );

		$existing = PendingActionStore::inspect( $action_id );
		if ( null === $existing ) {
			return array(
				'success'     => false,
				'error'       => 'Pending action not found or expired.',
				'action_id'   => $action_id,
				'status_code' => 410,
			);
		}

		$status = (string) ( $existing['status'] ?? WP_Agent_Pending_Action_Status::PENDING );
		if ( WP_Agent_Pending_Action_Status::PENDING !== $status ) {
			if ( in_array( $status, array( WP_Agent_Approval_Decision::ACCEPTED, WP_Agent_Approval_Decision::REJECTED ), true ) ) {
				return array(
					'success'          => true,
					'already_resolved' => true,
					'decision'         => $status,
					'action_id'        => $action_id,
					'kind'             => (string) ( $existing['kind'] ?? '' ),
					'status_code'      => 200,
				);
			}

			return array(
				'success'     => false,
				'error'       => 'Pending action is no longer resolvable.',
				'action_id'   => $action_id,
				'decision'    => $status,
				'status_code' => 410,
			);
		}

		// The verified link authenticates its bearer, not a WordPress user.
		$allow_auth_source = static fn( array $sources ): array => array_merge( $sources, array( self::AUTH_SOURCE ) );
		add_filter( 'wp_agent_known_auth_sources', $allow_auth_source );
		try {
			$principal = new WP_Agent_Execution_Principal(
				0,
				WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID,
				self::AUTH_SOURCE,
				WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST,
				actor_type: 'signed_url',
				actor_key: $payload['nonce']
			);

			$result = UserSessionAgentContext::with_principal(
				$principal,
				static fn() => ResolvePendingActionAbility::execute(
					array(
						'action_id' => $action_id,
						'decision'  => $decision,
					)
				)
			);
		} finally {
			remove_filter( 'wp_agent_known_auth_sources', $allow_auth_source );
		}
		if ( is_wp_error( $result ) ) {
			return ResolvePendingActionAbility::error_result( $result );
		}
		$result['status_code'] = ! empty( $result['success'] ) ? 200 : 400;

		return $result;
	}

	/**
	 * Rotate the HMAC secret. Existing signed URLs become invalid.
	 */
	public static function rotate_secret(): string {
		$secret = self::new_secret();
		update_option( self::OPTION_SECRET, $secret, false );
		return $secret;
	}

	private static function url_for_decision( string $action_id, string $decision, int $expires_at ): string {
		return add_query_arg(
			self::TOKEN_QUERY_ARG,
			self::sign_payload(
				array(
					'v'          => self::TOKEN_VERSION,
					'action_id'  => $action_id,
					'decision'   => $decision,
					'expires_at' => $expires_at,
					'nonce'      => wp_generate_uuid4(),
				)
			),
			rest_url( 'datamachine/v1' . self::RESOLVE_ROUTE )
		);
	}

	private static function sign_payload( array $payload ): string {
		$encoded_payload = self::base64url_encode( (string) wp_json_encode( $payload ) );
		$signature       = hash_hmac( 'sha256', $encoded_payload, self::secret(), true );

		return $encoded_payload . '.' . self::base64url_encode( $signature );
	}

	/**
	 * @return array|\WP_Error
	 */
	private static function verify_token( string $token ) {
		$token = trim( $token );
		if ( '' === $token || ! str_contains( $token, '.' ) ) {
			return new \WP_Error( 'invalid_token', 'Resolution token is invalid.' );
		}

		list( $encoded_payload, $encoded_signature ) = explode( '.', $token, 2 );
		$expected_signature                          = self::base64url_encode( hash_hmac( 'sha256', $encoded_payload, self::secret(), true ) );
		if ( ! hash_equals( $expected_signature, $encoded_signature ) ) {
			return new \WP_Error( 'invalid_token', 'Resolution token signature is invalid.' );
		}

		$decoded = self::base64url_decode( $encoded_payload );
		$payload = json_decode( $decoded, true );
		if ( ! is_array( $payload ) ) {
			return new \WP_Error( 'invalid_token', 'Resolution token payload is invalid.' );
		}

		if ( self::TOKEN_VERSION !== (int) ( $payload['v'] ?? 0 ) ) {
			return new \WP_Error( 'invalid_token', 'Resolution token version is unsupported.' );
		}

		if ( time() > (int) ( $payload['expires_at'] ?? 0 ) ) {
			return new \WP_Error( 'expired_token', 'Resolution token has expired.' );
		}

		$decision = (string) ( $payload['decision'] ?? '' );
		if ( ! in_array( $decision, array( WP_Agent_Approval_Decision::ACCEPTED, WP_Agent_Approval_Decision::REJECTED ), true ) ) {
			return new \WP_Error( 'invalid_token', 'Resolution token decision is invalid.' );
		}

		if ( '' === (string) ( $payload['action_id'] ?? '' ) ) {
			return new \WP_Error( 'invalid_token', 'Resolution token action is invalid.' );
		}
		if ( ! is_string( $payload['nonce'] ?? null ) || '' === trim( $payload['nonce'] ) ) {
			return new \WP_Error( 'invalid_token', 'Resolution token nonce is invalid.' );
		}

		return $payload;
	}

	private static function secret(): string {
		$secret = get_option( self::OPTION_SECRET, '' );
		if ( is_string( $secret ) && '' !== $secret ) {
			return $secret;
		}

		return self::rotate_secret();
	}

	private static function new_secret(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	private static function normalize_lifetime( $lifetime ): int {
		$lifetime = (int) $lifetime;
		if ( $lifetime <= 0 ) {
			$lifetime = self::DEFAULT_LIFETIME;
		}

		return min( $lifetime, self::MAX_TOKEN_LIFETIME );
	}

	private static function request_wants_json( \WP_REST_Request $request ): bool {
		$accept = (string) $request->get_header( 'accept' );
		return str_contains( strtolower( $accept ), 'application/json' );
	}

	/**
	 * Confirmation page: describes the action and posts the decision.
	 */
	private static function confirmation_page( array $result, string $token ): string {
		$accept  = WP_Agent_Approval_Decision::ACCEPTED === ( $result['decision'] ?? '' );
		$title   = $accept ? __( 'Approve this action?', 'data-machine' ) : __( 'Reject this action?', 'data-machine' );
		$button  = $accept ? __( 'Approve', 'data-machine' ) : __( 'Reject', 'data-machine' );
		$preview = $result['preview'] ?? array();
		$details = is_array( $preview ) && $preview ? '<pre style="white-space:pre-wrap">' . esc_html( (string) wp_json_encode( $preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) . '</pre>' : '';
		$action  = rest_url( 'datamachine/v1' . self::RESOLVE_ROUTE );

		$html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . esc_html( $title ) . '</title></head><body><main>'
			. '<h1>' . esc_html( $title ) . '</h1>'
			. '<p>' . esc_html( (string) ( $result['summary'] ?? '' ) ) . '</p>'
			. $details
			. '<form method="post" action="' . esc_url( $action ) . '">'
			. '<input type="hidden" name="' . esc_attr( self::TOKEN_QUERY_ARG ) . '" value="' . esc_attr( $token ) . '">'
			. '<input type="hidden" name="' . esc_attr( self::CONFIRM_FIELD ) . '" value="' . esc_attr( self::confirm_signature( $token ) ) . '">'
			. '<button type="submit">' . esc_html( $button ) . '</button>'
			. '</form></main></body></html>';

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The constant is the canonical Data Machine HTML response hook.
		return (string) apply_filters( self::HTML_RESPONSE_FILTER, $html, $result, 200 );
	}

	private static function html_response( array $result, int $status ): string {
		$title   = ! empty( $result['success'] ) ? __( 'Pending action resolved', 'data-machine' ) : __( 'Pending action not resolved', 'data-machine' );
		$message = ! empty( $result['success'] )
			? sprintf( 'Action %s was %s.', (string) ( $result['action_id'] ?? '' ), (string) ( $result['decision'] ?? 'resolved' ) )
			: (string) ( $result['error'] ?? 'The pending action could not be resolved.' );

		$html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $title ) . '</title></head><body><main><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $message ) . '</p></main></body></html>';

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The constant is the canonical Data Machine HTML response hook.
		return (string) apply_filters( self::HTML_RESPONSE_FILTER, $html, $result, $status );
	}

	private static function base64url_encode( string $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Token payloads use standard base64url encoding.
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}

	private static function base64url_decode( string $value ): string {
		$padding = strlen( $value ) % 4;
		if ( $padding > 0 ) {
			$value .= str_repeat( '=', 4 - $padding );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Token payloads use standard base64url decoding.
		$decoded = base64_decode( strtr( $value, '-_', '+/' ), true );
		return false === $decoded ? '' : $decoded;
	}

	private static function input_schema(): array {
		return array(
			'type'       => 'object',
			'required'   => array( 'action_id' ),
			'properties' => array(
				'action_id' => array(
					'type'        => 'string',
					'description' => __( 'The pending action identifier.', 'data-machine' ),
				),
				'lifetime'  => array(
					'type'        => 'integer',
					'description' => __( 'Signed URL lifetime in seconds. Defaults to 7 days and is capped at 30 days.', 'data-machine' ),
				),
			),
		);
	}

	private static function output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'success'     => array( 'type' => 'boolean' ),
				'action_id'   => array( 'type' => 'string' ),
				'approve_url' => array( 'type' => 'string' ),
				'reject_url'  => array( 'type' => 'string' ),
				'expires_at'  => array( 'type' => 'string' ),
				'error'       => array( 'type' => 'string' ),
			),
		);
	}
}
