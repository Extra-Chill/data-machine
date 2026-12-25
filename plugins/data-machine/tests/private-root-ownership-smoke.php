<?php
/**
 * Pure-PHP smoke: uninstall only removes a private root Data Machine owns.
 *
 * Run with: php tests/private-root-ownership-smoke.php
 *
 * @package DataMachine\Tests
 */

$pro_base = sys_get_temp_dir() . '/datamachine-pro-smoke-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $pro_base . '/wp/wp-content/uploads', 0777, true );
$pro_base = realpath( $pro_base );

define( 'ABSPATH', $pro_base . '/wp/' );
define( 'WP_CONTENT_DIR', $pro_base . '/wp/wp-content' );
$GLOBALS['pro_uploads'] = $pro_base . '/wp/wp-content/uploads';

function wp_upload_dir(): array {
	return array(
		'basedir' => $GLOBALS['pro_uploads'],
		'baseurl' => 'https://example.test/wp-content/uploads',
	);
}

function trailingslashit( string $value ): string {
	return rtrim( $value, '/' ) . '/';
}

// Configured private root that does not exist yet: Data Machine creates it.
define( 'DATAMACHINE_PRIVATE_FILES_DIR', $pro_base . '/configured-new' );

require_once __DIR__ . '/private-files-stubs.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/DirectoryManager.php';

use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\PrivateRootOwnership;

$failures = array();
$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( $condition ) {
		fwrite( STDOUT, "PASS {$label}\n" );
		return;
	}
	$failures[] = $label;
	fwrite( STDERR, "FAIL {$label}\n" );
};

register_shutdown_function(
	static function () use ( $pro_base ): void {
		$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $pro_base, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $pro_base );
	}
);

$marker = PrivateRootOwnership::MARKER_FILE;

// A root Data Machine creates carries the marker and is owned.
$created_root = ( new DirectoryManager() )->get_private_base_directory();
$assert( $pro_base . '/configured-new' === $created_root, 'configured root resolves verbatim' );
$assert( is_file( $created_root . '/' . $marker ), 'root created by Data Machine carries the ownership marker' );
$assert( PrivateRootOwnership::is_owned( $created_root ), 'root created by Data Machine is owned' );

// Default detected root name is owned even without a marker.
$default_root = $pro_base . '/datamachine-private-0123456789ab';
mkdir( $default_root );
file_put_contents( $default_root . '/notes.txt', 'x' );
$assert( PrivateRootOwnership::is_owned( $default_root ), 'default datamachine-private-<hash> root is owned' );

// A pre-existing shared directory with foreign content is never claimed or owned.
$shared = $pro_base . '/srv-data';
mkdir( $shared . '/other-app', 0777, true );
file_put_contents( $shared . '/other-app/db.sqlite', 'x' );
mkdir( $shared . '/agents' );
$assert( ! PrivateRootOwnership::claim( $shared ), 'directory with foreign entries is not claimed' );
$assert( ! is_file( $shared . '/' . $marker ), 'no marker written into a foreign directory' );
$assert( ! PrivateRootOwnership::is_owned( $shared ), 'foreign directory is not owned' );

// An empty pre-created directory, or one holding only Data Machine entries, is claimed.
$precreated = $pro_base . '/precreated';
mkdir( $precreated . '/agents/default', 0777, true );
file_put_contents( $precreated . '/index.php', "<?php\n" );
$assert( ! PrivateRootOwnership::is_owned( $precreated ), 'unclaimed configured directory is not owned yet' );
$assert( PrivateRootOwnership::claim( $precreated ), 'directory holding only Data Machine entries is claimed' );
$assert( PrivateRootOwnership::is_owned( $precreated ), 'claimed directory is owned' );

// Subsite roots under an owned network root are owned.
mkdir( $default_root . '/sites/3', 0777, true );
$assert( PrivateRootOwnership::is_owned( $default_root . '/sites/3' ), 'subsite root under an owned network root is owned' );
mkdir( $shared . '/sites/3', 0777, true );
$assert( ! PrivateRootOwnership::is_owned( $shared . '/sites/3' ), 'subsite root under a foreign network root is not owned' );

// Core, content, uploads, home and filesystem roots are protected even with a marker.
foreach ( array( ABSPATH, WP_CONTENT_DIR, $GLOBALS['pro_uploads'] ) as $protected ) {
	file_put_contents( rtrim( $protected, '/' ) . '/' . $marker, 'x' );
	$assert( PrivateRootOwnership::is_protected_path( $protected ), "protected: {$protected}" );
	$assert( ! PrivateRootOwnership::is_owned( $protected ), "never owned: {$protected}" );
}
$assert( PrivateRootOwnership::is_protected_path( $pro_base ), 'ancestor of the WordPress install is protected' );
$assert( PrivateRootOwnership::is_protected_path( '/' ), 'filesystem root is protected' );
$assert( PrivateRootOwnership::is_protected_path( '/home/someone' ), 'home directories are protected' );
$assert( PrivateRootOwnership::is_protected_path( '/Users/someone' ), 'macOS home directories are protected' );
$home = getenv( 'HOME' );
if ( is_string( $home ) && '' !== $home ) {
	$assert( PrivateRootOwnership::is_protected_path( $home ), 'current user home is protected' );
}
$assert( ! PrivateRootOwnership::is_protected_path( $default_root ), 'dedicated sibling root is not protected' );

// Draining an old private root drops the marker like the other protection files.
require_once __DIR__ . '/../inc/Core/FilesRepository/PrivateFilesMigration.php';
$protection = ( new ReflectionClassConstant( \DataMachine\Core\FilesRepository\PrivateFilesMigration::class, 'PROTECTION_FILES' ) )->getValue();
$assert( in_array( $marker, $protection, true ), 'drained roots drop the ownership marker' );

// Uninstall consults the ownership check before the recursive delete.
$uninstall = (string) file_get_contents( __DIR__ . '/../uninstall.php' );
$assert( str_contains( $uninstall, 'datamachine_uninstall_may_delete_private_root( $datamachine_private_dir )' ), 'uninstall gates the private root delete' );
$assert( str_contains( $uninstall, 'PrivateRootOwnership::is_protected_path( $dir )' ) && str_contains( $uninstall, 'PrivateRootOwnership::is_owned( $dir )' ), 'uninstall gate checks protected paths and ownership' );
$assert( strpos( $uninstall, 'is_protected_path( $dir )' ) < strpos( $uninstall, "'datamachine_uninstall_delete_private_root'" ), 'protected paths are rejected before the override filter' );

if ( $failures ) {
	fwrite( STDERR, count( $failures ) . " failure(s)\n" );
	exit( 1 );
}
fwrite( STDOUT, "All private root ownership checks passed.\n" );
