<?php
/**
 * Plugin Name: Agents API
 * Description: WordPress-shaped agent runtime substrate.
 * Version: 0.107.0
 * Requires at least: 7.0
 * Tested up to: 7.0
 * Requires PHP: 8.3
 * Author: Automattic
 * License: GPL-2.0-or-later
 * Text Domain: agents-api
 *
 * Agents API bootstrap.
 *
 * WordPress-shaped agent substrate.
 *
 * @package AgentsAPI
 */

// Composer may evaluate this file outside WordPress, including during PHPStan
// analysis. Keep the classmap discoverable without registering the runtime.
if ( defined( '__PHPSTAN_RUNNING__' ) || ! defined( 'ABSPATH' ) ) {
	return;
}

if ( ! class_exists( AgentsAPI\Bootstrap\Versions::class, false ) ) {
	require_once __DIR__ . '/bootstrap/versions.php';
}

// Composer deduplicates files by package name and relative path, not by
// installation directory. Let the next host's autoloader register its copy too.
if ( is_array( $GLOBALS['__composer_autoload_files'] ?? null ) ) {
	unset( $GLOBALS['__composer_autoload_files'][ md5( 'wordpress/agents-api:agents-api.php' ) ] );
}

// The plugin header is also the version source used by WordPress and releases.
$agents_api_headers = get_file_data( __FILE__, array( 'version' => 'Version' ) );
$agents_api_version = $agents_api_headers['version'] ?? '';
if ( '' !== $agents_api_version ) {
	AgentsAPI\Bootstrap\Versions::register( $agents_api_version, __FILE__ );
}
