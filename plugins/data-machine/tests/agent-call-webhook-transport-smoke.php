<?php
/**
 * Pure-PHP smoke test: agent-call webhook transport policy.
 *
 * Verifies agent-call delivers through wp_safe_remote_post(), caps the
 * request timeout, and keeps remote response bodies out of log context.
 *
 * Run with: php tests/agent-call-webhook-transport-smoke.php
 *
 * Refs BET-214.
 *
 * @package DataMachine\Tests
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}

	$GLOBALS['agent_call_smoke'] = array(
		'safe_calls'   => array(),
		'unsafe_calls' => 0,
		'logs'         => array(),
		'status'       => 200,
		'max_timeout'  => null,
	);

	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
	function __( $text, $domain = '' ) {
		unset( $domain );
		return $text;
	}
	function wp_json_encode( $value ) {
		return json_encode( $value );
	}
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
	function site_url( $path = '' ) {
		return 'https://site.example' . $path;
	}
	function apply_filters( string $hook, $value, ...$args ) {
		unset( $args );
		if ( 'datamachine_agent_call_max_timeout' === $hook && null !== $GLOBALS['agent_call_smoke']['max_timeout'] ) {
			return $GLOBALS['agent_call_smoke']['max_timeout'];
		}
		return $value;
	}
	function do_action( string $hook, ...$args ): void {
		if ( 'datamachine_log' === $hook ) {
			$GLOBALS['agent_call_smoke']['logs'][] = $args;
		}
	}
	function wp_remote_post( $url, $args = array() ) {
		unset( $url, $args );
		++$GLOBALS['agent_call_smoke']['unsafe_calls'];
		return array();
	}
	function wp_safe_remote_post( $url, $args = array() ) {
		$GLOBALS['agent_call_smoke']['safe_calls'][] = array( 'url' => $url, 'args' => $args );
		if ( str_contains( $url, '127.0.0.1' ) ) {
			return new WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
		}
		return array(
			'response' => array( 'code' => $GLOBALS['agent_call_smoke']['status'] ),
			'body'     => 'internal diagnostic body with token=abc123',
		);
	}
	function wp_remote_retrieve_response_code( $response ) {
		return (int) ( $response['response']['code'] ?? 0 );
	}
	function wp_remote_retrieve_body( $response ) {
		return (string) ( $response['body'] ?? '' );
	}
}

namespace DataMachine\Abilities {
	class PermissionHelper {
		public static function is_limited_to_site(): bool {
			return false;
		}
		public static function can_manage(): bool {
			return true;
		}
	}
}

namespace DataMachine\Tests\AgentCallTransportSmoke {
	use DataMachine\Abilities\AgentCall\AgentCallAbility;

	require_once dirname( __DIR__ ) . '/inc/Abilities/AgentCall/AgentCallAbility.php';

	$failures = array();
	$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
		echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . "\n";
		if ( ! $condition ) {
			$failures[] = $label;
		}
	};

	$ability = ( new \ReflectionClass( AgentCallAbility::class ) )->newInstanceWithoutConstructor();
	$call    = static function ( string $url, array $delivery = array() ) use ( $ability ) {
		$GLOBALS['agent_call_smoke']['safe_calls'] = array();
		$GLOBALS['agent_call_smoke']['logs']       = array();
		return $ability->execute(
			array(
				'target'   => array( 'type' => 'webhook', 'id' => $url ),
				'input'    => array( 'task' => 'hello' ),
				'delivery' => array_merge( array( 'mode' => 'fire_and_forget' ), $delivery ),
			)
		);
	};

	$result = $call( 'https://agent.example.com/hook', array( 'timeout' => 3600 ) );
	$sent   = $GLOBALS['agent_call_smoke']['safe_calls'][0] ?? array();
	$assert( 'pending' === ( $result['status'] ?? '' ), 'public webhook delivery succeeds' );
	$assert( 0 === $GLOBALS['agent_call_smoke']['unsafe_calls'], 'unguarded wp_remote_post is not used' );
	$assert( 30 === (int) ( $sent['args']['timeout'] ?? 0 ), 'requested timeout is capped at 30 seconds' );

	$call( 'https://agent.example.com/hook', array( 'timeout' => 0 ) );
	$assert( 1 === (int) ( $GLOBALS['agent_call_smoke']['safe_calls'][0]['args']['timeout'] ?? 0 ), 'timeout has a floor of 1 second' );

	$call( 'https://agent.example.com/hook' );
	$assert( 30 === (int) ( $GLOBALS['agent_call_smoke']['safe_calls'][0]['args']['timeout'] ?? 0 ), 'default timeout is 30 seconds' );

	$GLOBALS['agent_call_smoke']['max_timeout'] = 90;
	$call( 'https://agent.example.com/hook', array( 'timeout' => 60 ) );
	$assert( 60 === (int) ( $GLOBALS['agent_call_smoke']['safe_calls'][0]['args']['timeout'] ?? 0 ), 'timeout cap is filterable' );
	$GLOBALS['agent_call_smoke']['max_timeout'] = null;

	$result = $call( 'http://127.0.0.1:8080/hook' );
	$assert( is_wp_error( $result ) || 'failed' === ( $result['status'] ?? '' ) || isset( $result['error'] ), 'loopback target refused by the guarded transport is reported as a failure' );

	$GLOBALS['agent_call_smoke']['status'] = 500;
	$call( 'https://agent.example.com/hook' );
	$logged = wp_json_encode( $GLOBALS['agent_call_smoke']['logs'] );
	$assert( ! str_contains( (string) $logged, 'abc123' ), 'non-success response body is not logged' );
	$assert( str_contains( (string) $logged, 'response_bytes' ), 'non-success log records the response size instead' );

	if ( $failures ) {
		echo count( $failures ) . " failure(s).\n";
		exit( 1 );
	}

	echo "Agent call webhook transport smoke passed.\n";
}
