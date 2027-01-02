<?php
/** Render the stack documentation examples with PHP/GD, without a WordPress install.
 *
 * @package DataMachine\Documentation
 */

use DataMachine\Abilities\Media\GDRenderer;
use DataMachine\Abilities\Media\Templates\StackTemplate;

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

// Minimal WordPress shim for the self-contained examples (no media or QR assets).
define( 'ABSPATH', __DIR__ . '/' );
function apply_filters( $hook, $value, ...$args ) {
	unset( $hook, $args );
	return $value;
}
function get_option( $name, $default_value = false ) {
	unset( $name );
	return $default_value;
}
function wp_delete_file( $path ) {
	unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- This CLI script runs without WordPress.
}

spl_autoload_register( static function ( string $class_name ): void {
	$prefix = 'DataMachine\\Abilities\\Media\\';
	if ( str_starts_with( $class_name, $prefix ) ) {
		require dirname( __DIR__, 4 ) . '/inc/Abilities/Media/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
	}
} );

$name = $argv[1] ?? '';
if ( ! in_array( $name, array( 'weekly', 'cumulative' ), true ) ) {
	throw new InvalidArgumentException( 'Usage: php render.php weekly|cumulative' );
}

$json = file_get_contents( __DIR__ . '/' . $name . '.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a local example payload.
if ( false === $json ) {
	throw new RuntimeException( 'Could not read the example payload.' );
}
$data     = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
$template = new StackTemplate();
$paths    = $template->render( $data, new GDRenderer() );
$rendered = $paths[0] ?? null;
try {
	if ( ! $rendered || $template->get_warnings() ) {
		throw new RuntimeException( 'Example render failed: ' . implode( '; ', $template->get_warnings() ) );
	}
	if ( ! copy( $rendered, __DIR__ . '/' . $name . '.png' ) ) {
		throw new RuntimeException( 'Could not write the example PNG.' );
	}
} finally {
	if ( $rendered ) {
		wp_delete_file( $rendered );
	}
}
