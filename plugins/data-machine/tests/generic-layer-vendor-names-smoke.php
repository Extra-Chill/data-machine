<?php
/**
 * Pure-PHP smoke test: the generic Data Machine layer names no specific
 * site, product, or chat transport (#3357, #3508).
 *
 * Run with: php tests/generic-layer-vendor-names-smoke.php
 *
 * Mirrors:
 *   grep -rniE "kimaki|roadie|discord|telegram|slack|whatsapp|cc-connect|extrachill" \
 *     --include="*.php" inc data-machine.php
 *
 * @package DataMachine\Tests
 */

$root    = dirname( __DIR__ );
$pattern = '/kimaki|roadie|discord|telegram|slack|whatsapp|cc-connect|extrachill/i';

$files = array( $root . '/data-machine.php' );

$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $root . '/inc', FilesystemIterator::SKIP_DOTS )
);
foreach ( $iterator as $file ) {
	if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
		$files[] = $file->getPathname();
	}
}

$matches = array();
foreach ( $files as $path ) {
	$lines = file( $path );
	if ( false === $lines ) {
		fwrite( STDERR, "FAIL: unable to read {$path}\n" );
		exit( 1 );
	}
	foreach ( $lines as $index => $line ) {
		if ( preg_match( $pattern, $line ) ) {
			$matches[] = substr( $path, strlen( $root ) + 1 ) . ':' . ( $index + 1 ) . ': ' . trim( $line );
		}
	}
}

if ( count( $files ) < 2 ) {
	fwrite( STDERR, "FAIL: no PHP files found under inc/\n" );
	exit( 1 );
}

if ( ! empty( $matches ) ) {
	fwrite( STDERR, 'FAIL: vendor/site names found in generic layer (' . count( $matches ) . "):\n" );
	foreach ( $matches as $match ) {
		fwrite( STDERR, '  ' . $match . "\n" );
	}
	exit( 1 );
}

echo 'PASS: scanned ' . count( $files ) . " PHP files; no vendor/site names in generic layer.\n";
exit( 0 );
