<?php
/**
 * Pure-PHP smoke test for the wp-ai-client runtime gate.
 *
 * Run with: php tests/wp-ai-client-runtime-gate-smoke.php
 *
 * @package DataMachine\Tests
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

$GLOBALS['datamachine_test_filters'] = array();
$GLOBALS['datamachine_test_logs']    = array();

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $message;

		public function __construct( string $code = '', string $message = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}
	}
}

if ( ! class_exists( 'WordPress\\AiClient\\Messages\\DTO\\MessagePart' ) ) {
	class Datamachine_Runtime_Gate_Message_Part {
		public function __construct( private $content = null ) {}

		public function getText(): ?string {
			return is_string( $this->content ) ? $this->content : null;
		}
	}

	class_alias( Datamachine_Runtime_Gate_Message_Part::class, 'WordPress\\AiClient\\Messages\\DTO\\MessagePart' );
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ): bool {
    	return $thing instanceof WP_Error;
    }
}

if ( ! function_exists( 'add_filter' ) ) {
    function add_filter( string $tag, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
    	$GLOBALS['datamachine_test_filters'][ $tag ][ $priority ][] = array( $callback, $accepted_args );
    }
}

if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( string $tag, $value, ...$args ) {
    	$callbacks = $GLOBALS['datamachine_test_filters'][ $tag ] ?? array();
    	ksort( $callbacks );
    	foreach ( $callbacks as $priority_callbacks ) {
    		foreach ( $priority_callbacks as $entry ) {
    			$callback      = $entry[0];
    			$accepted_args = $entry[1];
    			$value         = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted_args ) );
    		}
    	}
    	return $value;
    }
}

if ( ! function_exists( 'do_action' ) ) {
    function do_action( string $tag, ...$args ): void {
    	if ( 'datamachine_log' === $tag ) {
    		$GLOBALS['datamachine_test_logs'][] = $args;
    	}
    }
}

function did_action( string $hook = '' ): int {
	return 0;
}

function doing_action( string $hook = '' ): bool {
	return false;
}

if ( ! function_exists( 'add_action' ) ) {
    function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
    	// no-op
    }
}

if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $data, int $flags = 0 ) {
    	return json_encode( $data, $flags );
    }
}

if ( ! function_exists( 'size_format' ) ) {
    function size_format( $bytes ): string {
    	return $bytes . ' B';
    }
}

require_once __DIR__ . '/agents-api-loader.php';
datamachine_tests_require_agents_api();
require_once dirname( __DIR__ ) . '/inc/Engine/AI/Directives/DirectiveInterface.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/Directives/DirectiveOutputValidator.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/Directives/DirectiveRenderer.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/Directives/DirectivePolicyResolver.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/PromptBuilder.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/ToolSchemaNormalizer.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/RequestMetadata.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/WpAiClientCache.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/WpAiClientProviderAdmin.php';
require_once dirname( __DIR__ ) . '/inc/Engine/AI/RequestBuilder.php';

use DataMachine\Engine\AI\RequestBuilder;

$failures = array();

function assert_smoke( bool $condition, string $label, string $detail = '' ): void {
	global $failures;
	if ( $condition ) {
		echo "PASS: {$label}\n";
		return;
	}

	echo 'FAIL: ' . $label . ( '' !== $detail ? ' - ' . $detail : '' ) . "\n";
	$failures[] = $label;
}

function smoke_failure_count(): int {
	global $failures;
	return count( $failures );
}

$dispatches = 0;
add_filter(
	'chubes_ai_request',
	function ( array $request ) use ( &$dispatches ): array {
		++$dispatches;
		return array(
			'success' => true,
			'data'    => array(
				'content'    => 'removed provider fallback should not run',
				'tool_calls' => array(),
			),
		);
	},
	10,
	1
);

$reason = RequestBuilder::wpAiClientUnavailableReason( 'openai' );
assert_smoke( is_string( $reason ) && str_contains( $reason, 'wp-ai-client is unavailable' ), 'missing wp-ai-client produces a capability-gate reason', (string) $reason );
assert_smoke( is_string( RequestBuilder::wpAiClientUnavailableReason( 'openai' ) ), 'gate reason remains stable on repeated calls' );

$response = RequestBuilder::build(
	array(
		array(
			'role'    => 'user',
			'content' => 'hello',
		),
	),
	'openai',
	'gpt-smoke',
	array(),
	array( 'pipeline' ),
	array( 'job_id' => 1633 )
);

assert_smoke( 0 === $dispatches, 'RequestBuilder does not dispatch chubes_ai_request fallback' );
assert_smoke( $response instanceof WP_Error, 'RequestBuilder returns WP_Error when wp-ai-client is missing' );
assert_smoke( str_contains( $response->get_error_message(), 'wp-ai-client is unavailable' ), 'blocked request error names wp-ai-client gate', $response->get_error_message() );

$request_builder_source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Engine/AI/RequestBuilder.php' );

assert_smoke( false === str_contains( $request_builder_source, "'chubes_ai_request'" ), 'RequestBuilder source has no chubes_ai_request dispatch' );
assert_smoke( false === str_contains( $request_builder_source, 'Legacy path: ai-http-client' ), 'RequestBuilder source has no legacy provider path comment' );
assert_smoke( str_contains( $request_builder_source, 'wpAiClientUnavailableReason' ), 'RequestBuilder owns product-level wp-ai-client gate' );
assert_smoke( str_contains( $request_builder_source, 'wp_ai_client_prompt()' ), 'RequestBuilder calls wp_ai_client_prompt directly' );

assert_smoke( ! is_file( AGENTS_API_PATH . 'inc/AI/WpAiClient.php' ), 'Agents API carries no low-level wp-ai-client execution wrapper' );

echo "\n" . smoke_failure_count() . " failures\n";
if ( smoke_failure_count() > 0 ) {
	exit( 1 );
}
