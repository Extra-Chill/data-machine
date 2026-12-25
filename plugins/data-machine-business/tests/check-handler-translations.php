<?php
/**
 * Run in a fresh process against a disposable WordPress install with both
 * plugins in wp-content/plugins:
 * WP_PATH=/path/to/wordpress php tests/check-handler-translations.php
 *
 * @package DataMachineBusiness
 */

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI diagnostics to STDERR, not file writes.
$wp_path = getenv( 'WP_PATH' );
if ( ! $wp_path || ! is_readable( $wp_path . '/wp-load.php' ) || defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "WP_PATH must point to a WordPress installation that has not booted yet.\n" );
	exit( 2 );
}

require_once $wp_path . '/wp-includes/plugin.php';

// Load both plugins through WordPress's normal lifecycle without persisting activation.
add_filter( 'pre_option_active_plugins', static fn() => array( 'data-machine/data-machine.php', 'data-machine-business/data-machine-business.php' ) );

// Point just-in-time loading at a real catalog without writing to the WordPress installation.
add_filter( 'pre_determine_locale', static fn() => 'en_US' );
add_filter(
	'lang_dir_for_domain',
	static fn( $path, $domain ) => 'data-machine-business' === $domain ? __DIR__ . '/fixtures/' : $path,
	10,
	2
);

$early_notices = array();
add_action(
	'doing_it_wrong_run',
	static function ( $function_name, $message ) use ( &$early_notices ): void {
		if ( ! did_action( 'init' ) && str_contains( $message, '<code>data-machine-business</code>' ) ) {
			$early_notices[] = $function_name . ': ' . $message;
		}
	},
	10,
	2
);

require_once $wp_path . '/wp-load.php';

if ( $early_notices ) {
	fwrite( STDERR, implode( "\n", $early_notices ) . "\n" );
	exit( 1 );
}

$handlers = apply_filters( 'datamachine_handlers', array() );
foreach ( array( 'googlesheets_fetch', 'googlesheets_publish', 'google_drive_fetch', 'slack_fetch', 'slack_publish', 'discord_fetch', 'discord_publish', 'github' ) as $slug ) {
	if ( ! isset( $handlers[ $slug ] ) ) {
		fwrite( STDERR, "Business handler {$slug} was not registered.\n" );
		exit( 1 );
	}
}

$sheets = $handlers['googlesheets_fetch'];
if ( 'Hojas de cálculo de Google' !== $sheets['label'] || 'Obtén datos de hojas de cálculo de Google' !== $sheets['description'] ) {
	fwrite( STDERR, "Google Sheets handler metadata was not translated.\n" );
	exit( 1 );
}

echo "Business handlers registered with translated metadata and no pre-init notices.\n";
