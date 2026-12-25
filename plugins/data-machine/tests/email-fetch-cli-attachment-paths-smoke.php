<?php
/**
 * `wp datamachine email fetch` must tell the caller where attachments landed.
 *
 * Before this contract, --download-attachments stored files and printed no path.
 *
 * Run with: php tests/email-fetch-cli-attachment-paths-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace {
	define( 'ABSPATH', '/' );

	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static array $warnings = array();
			public static function warning( string $m ): void { self::$warnings[] = $m; }
			public static function error( string $m ): void { throw new RuntimeException( $m ); }
			public static function line( string $m = '' ): void {}
		}
	}

	function sanitize_file_name( string $n ): string { return preg_replace( '/[^A-Za-z0-9._-]/', '-', $n ); }
	function wp_unique_filename( string $dir, string $name ): string {
		$candidate = $name;
		$i         = 1;
		while ( file_exists( $dir . '/' . $candidate ) ) {
			$candidate = pathinfo( $name, PATHINFO_FILENAME ) . '-' . $i++ . '.' . pathinfo( $name, PATHINFO_EXTENSION );
		}
		return $candidate;
	}
}

namespace DataMachine\Cli {
	if ( ! class_exists( BaseCommand::class ) ) {
		class BaseCommand {}
	}
}

namespace {
	$root = dirname( __DIR__ );
	$src  = (string) file_get_contents( $root . '/inc/Cli/Commands/EmailCommand.php' );

	// BaseCommand is stubbed above; nothing else is touched at load time.
	require $root . '/inc/Cli/Commands/EmailCommand.php';

	$failures = array();
	$assert   = static function ( bool $ok, string $msg ) use ( &$failures ): void {
		echo ( $ok ? 'PASS' : 'FAIL' ) . ": {$msg}\n";
		if ( ! $ok ) {
			$failures[] = $msg;
		}
	};

	$cls  = '\\DataMachine\\Cli\\Commands\\EmailCommand';
	$tmp  = sys_get_temp_dir() . '/dm-email-smoke-' . getmypid();
	$out  = $tmp . '/out';
	mkdir( $out, 0777, true );
	file_put_contents( $tmp . '/a.pdf', 'PDF-A' );
	file_put_contents( $tmp . '/b.jpg', 'JPG-B' );

	$meta = array(
		'files' => array(
			array( 'file_path' => $tmp . '/a.pdf', 'filename' => 'manual one.pdf' ),
			array( 'file_path' => $tmp . '/b.jpg', 'filename' => 'b.jpg' ),
		),
	);

	$assert( array( $tmp . '/a.pdf', $tmp . '/b.jpg' ) === $cls::attachmentPaths( $meta ), 'reports every stored attachment path' );
	$assert( array( $tmp . '/a.pdf' ) === $cls::attachmentPaths( array( 'file_info' => array( 'file_path' => $tmp . '/a.pdf' ) ) ), 'falls back to legacy file_info' );
	$assert( array() === $cls::attachmentPaths( array() ), 'no attachments yields no paths' );

	$copied = $cls::attachmentPaths( $meta, $out );
	$assert( array( $out . '/manual-one.pdf', $out . '/b.jpg' ) === $copied, '--save-to returns copied paths with sanitized names' );
	$assert( 'PDF-A' === @file_get_contents( $out . '/manual-one.pdf' ), '--save-to copies file contents' );
	$again = $cls::attachmentPaths( $meta, $out );
	$assert( $out . '/manual-one-1.pdf' === $again[0], '--save-to never overwrites an existing file' );

	$assert( str_contains( $src, "'files'       => implode(" ), 'files is an output column' );
	$assert( str_contains( $src, "\$download ? 'uid,from,subject,date,files'" ), 'files is shown by default when downloading' );

	array_map( 'unlink', glob( $out . '/*' ) );
	array_map( 'unlink', glob( $tmp . '/*.*' ) );
	rmdir( $out );
	rmdir( $tmp );

	if ( $failures ) {
		exit( 1 );
	}
	echo "OK\n";
}
