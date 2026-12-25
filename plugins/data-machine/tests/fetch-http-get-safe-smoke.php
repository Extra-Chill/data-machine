<?php
/**
 * Smoke test: fetch abilities' shared HTTP GET uses core's validated
 * request path and keeps response bodies out of error data.
 *
 * Run with: php tests/fetch-http-get-safe-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {
		private $code;
		private $message;
		private $data;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	$GLOBALS['fhg_calls']    = array();
	$GLOBALS['fhg_response'] = null;
	function wp_safe_remote_get( $url, $args = array() ) {
		$GLOBALS['fhg_calls'][] = array( 'safe', $url );
		return $GLOBALS['fhg_response'];
	}
	function wp_remote_get( $url, $args = array() ) {
		$GLOBALS['fhg_calls'][] = array( 'unsafe', $url );
		return $GLOBALS['fhg_response'];
	}
	function wp_remote_retrieve_response_code( $response ) {
		return $response['response']['code'];
	}
	function wp_remote_retrieve_body( $response ) {
		return $response['body'];
	}

	require dirname( __DIR__ ) . '/inc/Abilities/Fetch/FetchHttpGetTrait.php';

	$client = new class() {
		use \DataMachine\Abilities\Fetch\FetchHttpGetTrait;
		public function get( string $url ) {
			return $this->httpGet( $url, array() );
		}
	};

	$failures = 0;
	$check    = static function ( bool $cond, string $msg ) use ( &$failures ): void {
		if ( ! $cond ) {
			++$failures;
			fwrite( STDERR, "FAIL: {$msg}\n" );
		} else {
			echo "ok - {$msg}\n";
		}
	};

	$GLOBALS['fhg_response'] = array(
		'response' => array( 'code' => 200 ),
		'body'     => '<rss/>',
	);
	$result                  = $client->get( 'https://feed.example/rss' );
	$check( array( array( 'safe', 'https://feed.example/rss' ) ) === $GLOBALS['fhg_calls'], 'requests go through wp_safe_remote_get' );
	$check( is_array( $result ) && '<rss/>' === $result['data'], 'successful body is returned' );

	$GLOBALS['fhg_response'] = array(
		'response' => array( 'code' => 500 ),
		'body'     => 'internal-service-response',
	);
	$result                  = $client->get( 'https://feed.example/rss' );
	$check( is_wp_error( $result ) && 500 === $result->get_error_data()['status_code'], 'non-2xx keeps the status code' );
	$check( ! array_key_exists( 'body', $result->get_error_data() ) && false === strpos( serialize( $result ), 'internal-service-response' ), 'non-2xx error carries no response body' );

	$GLOBALS['fhg_response'] = new WP_Error( 'http_request_failed', 'A valid URL was not provided.' );
	$result                  = $client->get( 'http://127.0.0.1/' );
	$check( is_wp_error( $result ) && 'fetch_http_request_failed' === $result->get_error_code(), 'refused URLs surface as request failures' );

	if ( $failures ) {
		fwrite( STDERR, "{$failures} failure(s).\n" );
		exit( 1 );
	}
	echo "Fetch HTTP GET smoke passed.\n";
}
