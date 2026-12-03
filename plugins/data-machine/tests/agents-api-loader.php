<?php
/**
 * Test helper for loading the standalone Agents API dependency.
 *
 * @package DataMachine\Tests
 */

function datamachine_tests_agents_api_bootstrap_path(): string {
	$override = getenv( 'DATAMACHINE_TESTS_AGENTS_API_PATH' );
	if ( is_string( $override ) && '' !== $override ) {
		$override_path = rtrim( $override, '/\\' ) . '/agents-api.php';
		if ( file_exists( $override_path ) ) {
			return $override_path;
		}
	}

	$path = dirname( __DIR__ ) . '/vendor/wordpress/agents-api/agents-api.php';
	if ( ! file_exists( $path ) ) {
		throw new RuntimeException( 'Agents API dependency is missing. Run composer install before this smoke.' );
	}

	return $path;
}

// WordPress reads the plugin header when a copy registers with the loader.
if ( ! function_exists( 'get_file_data' ) ) {
	function get_file_data( string $file, array $headers, string $context = '' ): array {
		unset( $context );
		$source = file_get_contents( $file, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a local plugin fixture.
		foreach ( $headers as $key => $header ) {
			preg_match( '/^[ \t\/*#@]*' . preg_quote( $header, '/' ) . ':(.*)$/mi', $source, $matches );
			$headers[ $key ] = trim( $matches[1] ?? '' );
		}
		return $headers;
	}
}

function datamachine_tests_stub_resolution_request(): void {
	if ( ! function_exists( 'wp_is_serving_rest_request' ) ) {
		function wp_is_serving_rest_request(): bool {
			return ! empty( $GLOBALS['datamachine_tests_rest_request'] );
		}
	}
	if ( ! function_exists( 'wp_doing_cron' ) ) {
		function wp_doing_cron(): bool {
			return false;
		}
	}
	if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
		function rest_get_authenticated_app_password(): ?string {
			return $GLOBALS['datamachine_tests_app_password'] ?? null;
		}
	}
}

function datamachine_tests_require_agents_api(): void {
	if ( ! function_exists( 'did_action' ) ) {
		function did_action( string $_hook ): int {
			unset( $_hook );
			return 0;
		}
	}
	if ( ! function_exists( 'do_action' ) ) {
		function do_action( string $_hook, ...$_args ): void {
			unset( $_hook, $_args );
		}
	}
	if ( ! function_exists( 'add_action' ) ) {
		function add_action( string $_hook, callable $_callback, int $_priority = 10, int $_accepted_args = 1 ): void {}
	}
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( string $_hook, callable $_callback, int $_priority = 10, int $_accepted_args = 1 ): void {}
	}
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $_hook, $value, ...$_args ) {
			return $value;
		}
	}

	require_once datamachine_tests_agents_api_bootstrap_path();
	// Unit smokes may stub hook registration, so invoke the priority-0 callback directly.
	\AgentsAPI\Bootstrap\Versions::boot();
}
