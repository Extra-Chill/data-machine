<?php
/**
 * Smoke coverage for HttpClient error response metadata.
 *
 * Run with: php tests/http-client-error-response-contract-smoke.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/../' );
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url(): string {
		return 'https://example.test';
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct(
			private string $code = '',
			private string $message = '',
			private mixed $data = null
		) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		public function get_error_data(): mixed {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( string $url, array $args = array() ): array|WP_Error {
		unset( $url, $args );
		return array_shift( $GLOBALS['datamachine_http_client_responses'] );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( array $response ): int {
		return (int) ( $response['response']['code'] ?? 0 );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( array $response ): string {
		return (string) ( $response['body'] ?? '' );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_headers' ) ) {
	function wp_remote_retrieve_headers( array $response ): array {
		return $response['headers'] ?? array();
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( string $hook, mixed ...$args ): void {
		if ( 'datamachine_log' === $hook ) {
			$GLOBALS['datamachine_http_client_logs'][] = $args;
		}
	}
}

require_once __DIR__ . '/../inc/Core/HttpClient.php';

use DataMachine\Core\HttpClient;

$failed = 0;
$total  = 0;

function http_client_error_contract_assert( string $label, bool $condition ): void {
	global $failed, $total;
	++$total;
	if ( $condition ) {
		echo "PASS: {$label}\n";
		return;
	}

	++$failed;
	echo "FAIL: {$label}\n";
}

$normal_response = array(
	'headers'  => array( 'Content-Type' => 'application/json' ),
	'body'     => '{"message":"Invalid request","detail":"' . str_repeat( 'a', 250 ) . '"}',
	'response' => array( 'code' => 400, 'message' => 'Bad Request' ),
);

$rate_limit_response = array(
	'headers'  => array(
		'Retry-After' => '120',
		'Set-Cookie'  => 'session=secret',
	),
	'body'     => '{"error":"Rate limited"}',
	'response' => array( 'code' => 429, 'message' => 'Too Many Requests' ),
);

$GLOBALS['datamachine_http_client_responses'] = array(
	$normal_response,
	$normal_response,
	$rate_limit_response,
	new WP_Error( 'http_request_failed', 'Connection timed out' ),
	new WP_Error( 'test_policy_refusal', 'Do not retry this URL.', array( 'datamachine_http_policy_blocked' => true ) ),
);
$GLOBALS['datamachine_http_client_logs'] = array();

echo "\n[1] Invalid response-body preview options\n";
$responses_before_invalid_options = count( $GLOBALS['datamachine_http_client_responses'] );
$string_option_result            = HttpClient::get( 'https://example.test/invalid-option', array( 'log_response_body_preview' => 'false' ) );
$array_option_result             = HttpClient::get( 'https://example.test/invalid-option', array( 'log_response_body_preview' => array( false ) ) );

http_client_error_contract_assert( 'string response-body preview option is rejected', 'Invalid log_response_body_preview option; expected bool' === ( $string_option_result['error'] ?? null ) );
http_client_error_contract_assert( 'array response-body preview option is rejected', 'Invalid log_response_body_preview option; expected bool' === ( $array_option_result['error'] ?? null ) );
http_client_error_contract_assert( 'invalid response-body preview options do not dispatch requests', $responses_before_invalid_options === count( $GLOBALS['datamachine_http_client_responses'] ) );
http_client_error_contract_assert( 'invalid response-body preview options do not log', array() === $GLOBALS['datamachine_http_client_logs'] );

echo "\n[2] Received non-2xx response\n";
$normal_result = HttpClient::get( 'https://example.test/invalid', array( 'context' => 'Contract Test' ) );

http_client_error_contract_assert( 'non-2xx response fails', false === $normal_result['success'] );
http_client_error_contract_assert( 'non-2xx response preserves status code', 400 === $normal_result['status_code'] );
http_client_error_contract_assert( 'non-2xx response preserves headers', 'application/json' === ( $normal_result['headers']['Content-Type'] ?? null ) );
http_client_error_contract_assert( 'non-2xx response preserves body as data', $normal_response['body'] === $normal_result['data'] );
http_client_error_contract_assert( 'non-2xx response preserves raw response', $normal_response === $normal_result['response'] );
http_client_error_contract_assert( 'non-2xx response retains normalized error', str_contains( $normal_result['error'], 'Invalid request' ) );
$normal_log_context = $GLOBALS['datamachine_http_client_logs'][0][2] ?? array();
http_client_error_contract_assert( 'default error log includes a bounded body preview', substr( $normal_response['body'], 0, 200 ) === ( $normal_log_context['body_preview'] ?? null ) );

echo "\n[3] Explicit response body preview\n";
$explicit_preview_result = HttpClient::get(
	'https://example.test/explicit-preview',
	array(
		'context'                   => 'Contract Test',
		'log_response_body_preview' => true,
	)
);

http_client_error_contract_assert( 'explicit true response-body preview option preserves the response failure', false === $explicit_preview_result['success'] );
$explicit_preview_log_context = $GLOBALS['datamachine_http_client_logs'][1][2] ?? array();
http_client_error_contract_assert( 'explicit true response-body preview option includes a bounded preview', substr( $normal_response['body'], 0, 200 ) === ( $explicit_preview_log_context['body_preview'] ?? null ) );

echo "\n[4] Suppressed error body preview\n";
$rate_limit_result = HttpClient::get(
	'https://example.test/limited',
	array(
		'context'                   => 'Contract Test',
		'log_response_body_preview' => false,
	)
);

http_client_error_contract_assert( '429 response preserves status code', 429 === $rate_limit_result['status_code'] );
http_client_error_contract_assert( '429 response preserves Retry-After', '120' === ( $rate_limit_result['headers']['Retry-After'] ?? null ) );
http_client_error_contract_assert( 'response headers are not copied into logs', ! str_contains( serialize( $GLOBALS['datamachine_http_client_logs'] ), 'session=secret' ) );
$suppressed_log_context = $GLOBALS['datamachine_http_client_logs'][2][2] ?? array();
http_client_error_contract_assert( 'suppressed error log omits body preview', ! array_key_exists( 'body_preview', $suppressed_log_context ) );
http_client_error_contract_assert( 'suppressed error log preserves context', 'Contract Test' === ( $suppressed_log_context['context'] ?? null ) );
http_client_error_contract_assert( 'suppressed error log preserves URL', 'https://example.test/limited' === ( $suppressed_log_context['url'] ?? null ) );
http_client_error_contract_assert( 'suppressed error log preserves method', 'GET' === ( $suppressed_log_context['method'] ?? null ) );
http_client_error_contract_assert( 'suppressed error log preserves status', 429 === ( $suppressed_log_context['status_code'] ?? null ) );

echo "\n[5] Transport failure distinction\n";
$transport_result = HttpClient::get( 'https://example.test/unreachable', array( 'context' => 'Contract Test' ) );

http_client_error_contract_assert( 'transport failure fails', false === $transport_result['success'] );
http_client_error_contract_assert( 'transport failure has a non-empty error', '' !== $transport_result['error'] );
http_client_error_contract_assert( 'transport failure has no status code', ! array_key_exists( 'status_code', $transport_result ) );
http_client_error_contract_assert( 'transport failure has no response headers', ! array_key_exists( 'headers', $transport_result ) );
http_client_error_contract_assert( 'transport failure has no raw response', ! array_key_exists( 'response', $transport_result ) );

$transport_log = $GLOBALS['datamachine_http_client_logs'][3];
http_client_error_contract_assert( 'transport failure logs a connection error', array( 'error', 'HTTP Request: Connection failed' ) === array_slice( $transport_log, 0, 2 ) );

echo "\n[6] Local policy refusal\n";
$logs_before_policy = count( $GLOBALS['datamachine_http_client_logs'] );
$policy_result      = HttpClient::get( 'https://example.test/policy-blocked' );
$policy_logs        = array_slice( $GLOBALS['datamachine_http_client_logs'], $logs_before_policy );
http_client_error_contract_assert( 'policy refusal returns its guidance without a connection failure or HTTP status', array( 'success' => false, 'error' => 'Do not retry this URL.' ) === $policy_result );
http_client_error_contract_assert( 'policy refusal emits one distinct info log', 1 === count( $policy_logs ) && array( 'info', 'HTTP Request: Blocked by policy before dispatch' ) === array_slice( $policy_logs[0], 0, 2 ) );

echo "\n{$total} assertions, {$failed} failures\n";
exit( $failed > 0 ? 1 : 0 );
