<?php
/** Load Data Machine classes in standalone email smokes without booting WordPress. */

spl_autoload_register( static function ( string $class ): void {
	$prefix = 'DataMachine\\';
	if ( ! str_starts_with( $class, $prefix ) ) {
		return;
	}
	$file = dirname( __DIR__, 2 ) . '/inc/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	if ( is_file( $file ) ) {
		require_once $file;
	}
} );
