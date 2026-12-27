<?php
/**
 * Pure-PHP smoke for the external agent auth callback pending-state flow.
 *
 *   php tests/agent-auth-callback-state-smoke.php
 *
 * The callback handler exits after rendering, so each callback request runs
 * in a child process (see the `--child` branch below).
 *
 * Refs BET-205.
 *
 * @package DataMachine\Tests
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	$GLOBALS['datamachine_test_store_file'] = getenv( 'DM_STATE_STORE' ) ? getenv( 'DM_STATE_STORE' ) : sys_get_temp_dir() . '/dm-auth-state-' . getmypid() . '.json';
	$GLOBALS['datamachine_test_blog_id']    = 1;

	function datamachine_test_store_read(): array {
		$file = $GLOBALS['datamachine_test_store_file'];
		return is_file( $file ) ? (array) json_decode( (string) file_get_contents( $file ), true ) : array();
	}

	function datamachine_test_store_write( array $data ): void {
		file_put_contents( $GLOBALS['datamachine_test_store_file'], json_encode( $data ) );
	}

	function set_site_transient( $key, $value, $ttl = 0 ) {
		unset( $ttl );
		$data                       = datamachine_test_store_read();
		$data['transients'][ $key ] = $value;
		datamachine_test_store_write( $data );
		return true;
	}

	function get_site_transient( $key ) {
		return datamachine_test_store_read()['transients'][ $key ] ?? false;
	}

	function delete_site_transient( $key ) {
		$data = datamachine_test_store_read();
		unset( $data['transients'][ $key ] );
		datamachine_test_store_write( $data );
		return true;
	}

	function get_option( $key, $default_value = false ) {
		return datamachine_test_store_read()['options'][ $key ] ?? $default_value;
	}

	function update_option( $key, $value, $autoload = null ) {
		unset( $autoload );
		$data                    = datamachine_test_store_read();
		$data['options'][ $key ] = $value;
		datamachine_test_store_write( $data );
		return true;
	}

	function get_current_user_id(): int {
		return 1;
	}

	function get_current_blog_id(): int {
		return (int) $GLOBALS['datamachine_test_blog_id'];
	}

	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}

	function esc_html( $value ) {
		return htmlspecialchars( (string) $value, ENT_QUOTES );
	}

	function esc_attr( $value ) {
		return esc_html( $value );
	}

	function wp_kses_post( $value ) {
		return (string) $value;
	}

	function get_bloginfo( $key ) {
		unset( $key );
		return 'Test';
	}

	function add_action( ...$args ) {
		unset( $args );
	}

	function do_action( ...$args ) {
		unset( $args );
	}

	function add_query_arg( array $args, string $url ): string {
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
	}

	function rest_url( $path = '' ) {
		return 'https://local.test/wp-json/' . ltrim( (string) $path, '/' );
	}

	class WP_REST_Request {
		public function __construct( private array $params = array(), private array $headers = array() ) {}
		public function get_param( $key ) {
			return $this->params[ $key ] ?? null;
		}
		public function get_header( $key ) {
			return $this->headers[ $key ] ?? null;
		}
	}

	require_once __DIR__ . '/../inc/Core/Auth/AgentAuthCallback.php';
	require_once __DIR__ . '/../inc/Core/Auth/RemoteAgentClient.php';

	use DataMachine\Core\Auth\AgentAuthCallback;
	use DataMachine\Core\Auth\RemoteAgentClient;

	// Child process: run one callback request and exit (the handler exits).
	if ( in_array( '--child', $argv, true ) ) {
		$params  = json_decode( (string) getenv( 'DM_CALLBACK_PARAMS' ), true );
		$headers = json_decode( (string) getenv( 'DM_CALLBACK_HEADERS' ), true );
		ob_start();
		register_shutdown_function(
			static function () {
				$html = (string) ob_get_clean();
				echo str_contains( $html, 'Authorization Complete' ) ? 'OK' : 'REJECTED';
			}
		);
		( new AgentAuthCallback() )->handle_callback( new WP_REST_Request( (array) $params, (array) $headers ) );
		exit;
	}

	$failures = 0;
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		echo ( $condition ? 'PASS' : 'FAIL' ) . ": {$message}\n";
		if ( ! $condition ) {
			++$failures;
		}
	};

	$callback = static function ( array $params, array $headers = array() ): string {
		$env = sprintf(
			'DM_STATE_STORE=%s DM_CALLBACK_PARAMS=%s DM_CALLBACK_HEADERS=%s',
			escapeshellarg( $GLOBALS['datamachine_test_store_file'] ),
			escapeshellarg( (string) json_encode( $params ) ),
			escapeshellarg( (string) json_encode( $headers ) )
		);
		return trim( (string) shell_exec( $env . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --child 2>&1' ) );
	};

	$tokens = static fn() => (array) get_option( AgentAuthCallback::OPTION_KEY, array() );

	@unlink( $GLOBALS['datamachine_test_store_file'] );
	update_option(
		AgentAuthCallback::OPTION_KEY,
		array(
			'remote.example/content-agent' => array(
				'remote_site' => 'remote.example',
				'agent_slug'  => 'content-agent',
				'agent_id'    => 3,
				'token'       => 'datamachine_content-agent_original',
			),
		)
	);

	echo "[1] Authorize URL carries state\n";
	$url = RemoteAgentClient::build_authorize_url( 'remote.example', 'content-agent', '', '', 'abc' );
	$assert( str_contains( $url, 'state=abc' ), 'authorize URL includes state' );
	$assert( ! str_contains( RemoteAgentClient::build_authorize_url( 'remote.example', 'content-agent' ), 'state=' ), 'state is optional' );

	echo "\n[2] Unsolicited callbacks are rejected\n";
	$token = 'datamachine_content-agent_' . str_repeat( 'b', 64 );
	$assert(
		'REJECTED' === $callback(
			array(
				'token'      => $token,
				'agent_slug' => 'content-agent',
			),
			array( 'referer' => 'https://remote.example/' )
		),
		'callback without state is rejected'
	);
	$assert(
		'REJECTED' === $callback(
			array(
				'token'      => $token,
				'agent_slug' => 'content-agent',
				'state'      => str_repeat( 'a', 48 ),
			)
		),
		'callback with unknown state is rejected'
	);
	$assert( 'datamachine_content-agent_original' === ( $tokens()['remote.example/content-agent']['token'] ?? '' ), 'stored token is unchanged after rejected callbacks' );
	$assert( 1 === count( $tokens() ), 'rejected callbacks add no entries' );

	echo "\n[3] Pending state is single-use and bound to the agent\n";
	$state = AgentAuthCallback::create_pending_state( 'remote.example', 'content-agent' );
	$assert( (bool) preg_match( '/^[a-f0-9]{48}$/', $state ), 'state is 48 hex characters' );
	$assert(
		'REJECTED' === $callback(
			array(
				'token'      => $token,
				'agent_slug' => 'other-agent',
				'state'      => $state,
			)
		),
		'callback for a different agent is rejected'
	);
	$assert(
		'REJECTED' === $callback(
			array(
				'token'      => $token,
				'agent_slug' => 'content-agent',
				'state'      => $state,
			)
		),
		'state is consumed even by a mismatched callback'
	);

	$state = AgentAuthCallback::create_pending_state( 'remote.example', 'content-agent' );
	$assert(
		'OK' === $callback(
			array(
				'token'      => $token,
				'agent_slug' => 'content-agent',
				'agent_id'   => 3,
				'state'      => $state,
			),
			array( 'referer' => 'https://elsewhere.example/' )
		),
		'callback with matching state is accepted'
	);
	$stored = $tokens();
	$assert( $token === ( $stored['remote.example/content-agent']['token'] ?? '' ), 'token is stored under the site recorded at connect time' );
	$assert( ! isset( $stored['elsewhere.example/content-agent'] ), 'request headers do not choose the storage key' );
	$assert(
		'REJECTED' === $callback(
			array(
				'token'      => 'datamachine_content-agent_' . str_repeat( 'c', 64 ),
				'agent_slug' => 'content-agent',
				'state'      => $state,
			)
		),
		'state cannot be replayed'
	);
	$assert( $token === ( $tokens()['remote.example/content-agent']['token'] ?? '' ), 'replay does not overwrite the stored token' );

	echo "\n[4] Error callbacks consume the state without storing\n";
	$state = AgentAuthCallback::create_pending_state( 'remote.example', 'content-agent' );
	$assert(
		'REJECTED' === $callback(
			array(
				'error' => 'access_denied',
				'state' => $state,
			)
		),
		'error callback renders failure'
	);
	$assert( null === AgentAuthCallback::consume_pending_state( $state ), 'error callback consumes the state' );

	echo "\n[5] State validation\n";
	$state = AgentAuthCallback::create_pending_state( 'remote.example', 'content-agent' );
	$GLOBALS['datamachine_test_blog_id'] = 2;
	$assert( null === AgentAuthCallback::consume_pending_state( $state ), 'state from another site is not accepted' );
	$GLOBALS['datamachine_test_blog_id'] = 1;
	$assert( null === AgentAuthCallback::consume_pending_state( '../../etc' ), 'malformed state is ignored' );

	echo "\n[6] Token validation\n";
	$assert( AgentAuthCallback::is_valid_token( $token ), 'agent token format is accepted' );
	$assert( ! AgentAuthCallback::is_valid_token( 'not-a-token' ), 'non agent token is refused' );
	$assert( ! AgentAuthCallback::is_valid_token( 'datamachine_' . str_repeat( 'a', 600 ) ), 'oversized token is refused' );
	$assert( ! AgentAuthCallback::is_valid_token( '' ), 'empty token is refused' );

	@unlink( $GLOBALS['datamachine_test_store_file'] );

	echo "\n" . ( 0 === $failures ? 'All assertions passed.' : "{$failures} assertion(s) failed." ) . "\n";
	exit( $failures > 0 ? 1 : 0 );
}
