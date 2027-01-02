<?php
/**
 * Agent Call Ability.
 *
 * Calls an agent target through a structured target/input/delivery contract.
 * The first supported target is webhook fire-and-forget delivery.
 *
 * @package DataMachine\Abilities\AgentCall
 */

namespace DataMachine\Abilities\AgentCall;

use DataMachine\Abilities\PermissionHelper;

defined( 'ABSPATH' ) || exit;

class AgentCallAbility {

	/**
	 * Default upper bound for a webhook request timeout, in seconds.
	 */
	public const MAX_TIMEOUT_SECONDS = 30;

	public function __construct() {
		$this->registerAbility();
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability(
				'datamachine/agent-call',
				array(
					'label'               => __( 'Agent Call', 'data-machine' ),
					'description'         => __( 'Call an agent target through a structured invocation contract. Supports webhook fire-and-forget delivery.', 'data-machine' ),
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'target', 'delivery' ),
						'properties' => array(
							'target'   => array(
								'type'       => 'object',
								'required'   => array( 'type', 'id' ),
								'properties' => array(
									'type' => array(
										'type'        => 'string',
										'enum'        => array( 'webhook' ),
										'description' => __( 'Target transport type. Only webhook is supported now.', 'data-machine' ),
									),
									'id'   => array(
										'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'array' ) ),
										'description' => __( 'Target identifier. For webhook targets this is one URL, an array of URLs, or newline-separated URLs.', 'data-machine' ),
									),
									'auth' => array(
										'type'        => 'object',
										'description' => __( 'Optional transport authentication metadata.', 'data-machine' ),
									),
								),
							),
							'input'    => array(
								'type'       => 'object',
								'properties' => array(
									'task'     => array( 'type' => 'string' ),
									'messages' => array( 'type' => 'array' ),
									'context'  => array( 'type' => 'object' ),
								),
							),
							'delivery' => array(
								'type'       => 'object',
								'required'   => array( 'mode' ),
								'properties' => array(
									'mode'     => array(
										'type'        => 'string',
										'enum'        => array( 'fire_and_forget' ),
										'description' => __( 'Delivery mode. Only fire_and_forget is supported now.', 'data-machine' ),
									),
									'timeout'  => array(
										'type'        => 'integer',
										'description' => __( 'Request timeout in seconds, capped at 30 by default.', 'data-machine' ),
									),
									'reply_to' => array( 'type' => 'string' ),
								),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'status'        => array( 'type' => 'string' ),
							'output'        => array( 'type' => 'object' ),
							'messages'      => array( 'type' => 'array' ),
							'remote_run_id' => array( 'type' => 'string' ),
							'resume_token'  => array( 'type' => 'string' ),
							'error'         => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Check permission for ability execution.
	 *
	 * @return bool True if user has permission.
	 */
	public function checkPermission(): bool {
		return PermissionHelper::can_manage();
	}

	/**
	 * Execute an agent call.
	 *
	 * @param array $input Canonical target/input/delivery payload.
	 * @return array Agent-call result envelope.
	 */
	public function execute( array $input ): array|\WP_Error {
		$target   = is_array( $input['target'] ?? null ) ? $input['target'] : array();
		$delivery = is_array( $input['delivery'] ?? null ) ? $input['delivery'] : array();

		if ( 'webhook' !== ( $target['type'] ?? '' ) ) {
			return $this->failure( 'invalid_agent_call_target', 'Unsupported agent_call target type: ' . (string) ( $target['type'] ?? '' ), array(), 400 );
		}

		if ( 'fire_and_forget' !== ( $delivery['mode'] ?? '' ) ) {
			return $this->failure( 'invalid_agent_call_delivery', 'Unsupported agent_call delivery mode: ' . (string) ( $delivery['mode'] ?? '' ), array(), 400 );
		}

		return $this->executeWebhookFireAndForget( $input );
	}

	/**
	 * Execute webhook fire-and-forget delivery.
	 *
	 * @param array $input Canonical call input.
	 * @return array Agent-call result envelope.
	 */
	private function executeWebhookFireAndForget( array $input ): array|\WP_Error {
		$target   = $input['target'];
		$call     = is_array( $input['input'] ?? null ) ? $input['input'] : array();
		$delivery = $input['delivery'];

		$webhook_urls = $this->normalizeWebhookUrls( $target['id'] ?? '' );
		if ( empty( $webhook_urls ) ) {
			return $this->failure( 'invalid_agent_call_target', 'target.id is required for webhook agent_call targets', array(), 400 );
		}

		$context          = is_array( $call['context'] ?? null ) ? $call['context'] : array();
		$transport_auth   = is_array( $target['auth'] ?? null ) ? $target['auth'] : array();
		$auth_header_name = (string) ( $transport_auth['header_name'] ?? '' );
		$auth_token       = (string) ( $transport_auth['token'] ?? '' );
		$timeout          = self::clampTimeout( $delivery['timeout'] ?? self::MAX_TIMEOUT_SECONDS );
		$results          = array();
		$errors           = array();

		foreach ( $webhook_urls as $webhook_url ) {
			$result = $this->sendWebhook(
				$webhook_url,
				(string) ( $call['task'] ?? '' ),
				$context,
				(string) ( $delivery['reply_to'] ?? '' ),
				$auth_header_name,
				$auth_token,
				$timeout
			);
			if ( is_wp_error( $result ) ) {
				$errors[]  = $this->sanitizeUrlForLog( $webhook_url ) . ': ' . $result->get_error_message();
				$results[] = array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
					'data'    => $result->get_error_data(),
				);
				continue;
			}

			$results[] = $result;
		}

		if ( empty( $errors ) ) {
			return array(
				'status'        => 'pending',
				'output'        => array( 'results' => $results ),
				'messages'      => array(),
				'remote_run_id' => '',
				'resume_token'  => '',
			);
		}

		return $this->failure( 'agent_call_delivery_failed', implode( '; ', $errors ), array( 'results' => $results ), 502 );
	}

	/**
	 * Clamp a requested webhook timeout to [1, max] seconds.
	 *
	 * @param mixed $requested Requested timeout.
	 * @return int
	 */
	public static function clampTimeout( $requested ): int {
		/**
		 * Filter the maximum agent_call webhook timeout, in seconds.
		 *
		 * @param int $max Default 30.
		 */
		$max = (int) apply_filters( 'datamachine_agent_call_max_timeout', self::MAX_TIMEOUT_SECONDS );
		$max = max( 1, $max );

		return min( $max, max( 1, (int) $requested ) );
	}

	/**
	 * Normalize one URL, newline-separated URLs, or URL arrays.
	 *
	 * @param mixed $webhook_urls_input Target ID value.
	 * @return array<int, string>
	 */
	private function normalizeWebhookUrls( $webhook_urls_input ): array {
		if ( is_array( $webhook_urls_input ) ) {
			return array_values( array_filter( array_map( 'trim', $webhook_urls_input ) ) );
		}

		return array_values( array_filter(
			array_map( 'trim', preg_split( '/[\r\n]+/', trim( (string) $webhook_urls_input ) ) )
		) );
	}

	/**
	 * Send one webhook call.
	 *
	 * @return array|\WP_Error Webhook result.
	 */
	private function sendWebhook( string $url, string $task, array $context, string $reply_to, string $auth_header_name, string $auth_token, int $timeout ): array|\WP_Error {
		$payload = $this->buildWebhookPayload( $task, $context, $reply_to );
		$headers = array( 'Content-Type' => 'application/json' );
		if ( '' !== $auth_header_name && '' !== $auth_token ) {
			$headers[ $auth_header_name ] = $auth_token;
		}

		// wp_safe_remote_post() applies core's reject_unsafe_urls policy:
		// http(s) only, ports 80/443/8080, and no loopback or private-range
		// hosts (redirect targets included). Operators that deliver to an
		// internal agent can allow its host with the core
		// http_request_host_is_external filter.
		$response = wp_safe_remote_post(
			$url,
			array(
				'headers' => $headers,
				'body'    => (string) wp_json_encode( $payload ),
				'timeout' => (float) $timeout,
			)
		);

		if ( is_wp_error( $response ) ) {
			do_action(
				'datamachine_log',
				'error',
				'Agent call webhook request failed',
				array(
					'url'   => $this->sanitizeUrlForLog( $url ),
					'error' => $response->get_error_message(),
				)
			);
			return new \WP_Error(
				'agent_call_webhook_request_failed',
				$response->get_error_message(),
				array(
					'status' => 502,
					'url'    => $this->sanitizeUrlForLog( $url ),
				)
			);
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( $status_code >= 200 && $status_code < 300 ) {
			do_action(
				'datamachine_log',
				'info',
				'Agent call webhook sent successfully',
				array(
					'url'         => $this->sanitizeUrlForLog( $url ),
					'status_code' => $status_code,
				)
			);
			return array(
				'success'     => true,
				'url'         => $this->sanitizeUrlForLog( $url ),
				'status_code' => $status_code,
			);
		}

		do_action(
			'datamachine_log',
			'warning',
			'Agent call webhook received non-success response',
			array(
				'url'            => $this->sanitizeUrlForLog( $url ),
				'status_code'    => $status_code,
				'response_bytes' => strlen( (string) wp_remote_retrieve_body( $response ) ),
			)
		);
		return new \WP_Error(
			'agent_call_webhook_http_error',
			'Webhook returned non-success status code: ' . $status_code,
			array(
				'status'      => 502,
				'url'         => $this->sanitizeUrlForLog( $url ),
				'status_code' => $status_code,
			)
		);
	}

	/**
	 * Build the webhook payload.
	 *
	 * The canonical envelope includes task, messages, context, and timestamp.
	 *
	 * @param string $task     Task string.
	 * @param array  $context  Call context.
	 * @param string $reply_to Optional reply-to identifier.
	 * @return array Payload to encode as the webhook JSON body.
	 */
	private function buildWebhookPayload( string $task, array $context, string $reply_to ): array {
		$engine_data = is_array( $context['engine_data'] ?? null ) ? $context['engine_data'] : array();
		$payload     = array(
			'task'      => $task,
			'messages'  => array(),
			'context'   => array_merge(
				$context,
				array(
					'post_id'       => $engine_data['post_id'] ?? null,
					'post_type'     => $engine_data['post_type'] ?? null,
					'published_url' => $engine_data['published_url'] ?? null,
					'site_url'      => site_url(),
					'wp_path'       => ABSPATH,
				)
			),
			'timestamp' => gmdate( 'c' ),
		);

		if ( '' !== $reply_to ) {
			$payload['reply_to'] = $reply_to;
		}

		return $payload;
	}

	/**
	 * Mask credentials in a webhook URL before logging.
	 *
	 * Generic credential-stripping: webhook providers commonly embed a secret
	 * as the final path segment (e.g. /api/webhooks/<id>/<token>). Core does not
	 * know any vendor's URL shape, so it redacts the last path segment of every
	 * webhook URL while preserving scheme, host, and the leading path for
	 * debuggability. The query string and fragment are dropped entirely since
	 * they frequently carry tokens.
	 *
	 * @param string $url Webhook URL.
	 * @return string URL with the trailing path segment masked.
	 */
	private function sanitizeUrlForLog( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '[MASKED]';
		}

		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
		$host   = $parts['host'];
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path   = isset( $parts['path'] ) ? $parts['path'] : '';

		$base = $scheme . $host . $port;

		if ( '' === $path || '/' === $path ) {
			return $base . $path;
		}

		$trimmed  = rtrim( $path, '/' );
		$segments = explode( '/', $trimmed );
		if ( count( $segments ) > 1 ) {
			$segments[ count( $segments ) - 1 ] = '[MASKED]';
		} else {
			$segments = array( '', '[MASKED]' );
		}

		return $base . implode( '/', $segments );
	}

	private function failure( string $code, string $message, array $output = array(), int $status = 500 ): \WP_Error {
		return new \WP_Error(
			$code,
			$message,
			array(
				'status'        => $status,
				'output'        => $output,
				'messages'      => array(),
				'remote_run_id' => '',
				'resume_token'  => '',
			)
		);
	}
}
