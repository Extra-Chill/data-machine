<?php
/**
 * Bootstrap for unit tests that don't require WordPress.
 *
 * Defines ABSPATH to prevent the early-exit guards in plugin files,
 * then loads the Composer autoloader.
 *
 * @package DataMachine\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	// The fake web root must not contain private-file fixtures when TMPDIR is unset.
	define( 'ABSPATH', sys_get_temp_dir() . '/datamachine-unit-wordpress/' );
}

if ( ! function_exists( 'did_action' ) ) {
	function did_action( $hook = '' ) {
		return 0;
	}
}

if ( ! function_exists( 'doing_action' ) ) {
	function doing_action( $hook = '' ) {
		return false;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( ...$args ) {
		// no-op
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( ...$args ) {
		// no-op
	}
}

require_once __DIR__ . '/agents-api-loader.php';
datamachine_tests_require_agents_api();
require_once __DIR__ . '/../vendor/autoload.php';
