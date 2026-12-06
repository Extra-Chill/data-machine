<?php
/**
 * Pure-PHP smoke for the private files root and its files.private-root migration.
 *
 * Run with: php tests/private-files-migration-smoke.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/../' );
}

$GLOBALS['pfm_uploads'] = sys_get_temp_dir() . '/datamachine-private-files-migration-' . getmypid();
$GLOBALS['pfm_options'] = array();
$GLOBALS['pfm_logs']    = array();

function trailingslashit( string $value ): string {
	return rtrim( $value, '/' ) . '/';
}

function wp_upload_dir(): array {
	return array(
		'basedir' => $GLOBALS['pfm_uploads'],
		'baseurl' => 'https://example.test/wp-content/uploads',
	);
}

function get_option( $name, $default_value = false ) {
	return $GLOBALS['pfm_options'][ $name ] ?? $default_value;
}

function update_option( $name, $value, $autoload = null ): bool {
	unset( $autoload );
	$GLOBALS['pfm_options'][ $name ] = $value;
	return true;
}

function delete_option( $name ): bool {
	unset( $GLOBALS['pfm_options'][ $name ] );
	return true;
}

function do_action( $hook, ...$args ): void {
	if ( 'datamachine_log' === $hook ) {
		$GLOBALS['pfm_logs'][] = $args;
	}
}

function sanitize_title( string $value ): string {
	return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $value ) ), '-' );
}

function absint( $value ): int {
	return abs( (int) $value );
}

require_once __DIR__ . '/private-files-stubs.php';
function wp_delete_file( $file ): void {
	@unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged
}

require_once __DIR__ . '/../inc/Core/FilesRepository/DirectoryManager.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/FilesystemHelper.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/PrivateFilesMigration.php';

use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\PrivateFilesMigration;

$failures = array();
$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( $condition ) {
		fwrite( STDOUT, "PASS {$label}\n" );
		return;
	}
	$failures[] = $label;
	fwrite( STDERR, "FAIL {$label}\n" );
};

$rrmdir = static function ( string $dir ) use ( &$rrmdir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $entry ) {
		$path = $dir . '/' . $entry;
		is_dir( $path ) && ! is_link( $path ) ? $rrmdir( $path ) : unlink( $path );
	}
	rmdir( $dir );
};

$put = static function ( string $path, string $content ): void {
	if ( ! is_dir( dirname( $path ) ) ) {
		mkdir( dirname( $path ), 0777, true );
	}
	file_put_contents( $path, $content );
};

$uploads = $GLOBALS['pfm_uploads'];
$public  = $uploads . '/datamachine-files';
$rrmdir( $uploads );

try {
	// Old (pre-#4289) layout: private layers directly under public uploads.
	$put( "$public/agents/north/MEMORY.md", "# Memory\nold-agent-memory\n" );
	$put( "$public/shared/SITE.md", "# Site\n" );
	$put( "$public/users/7/USER.md", "# User\nold-user\n" );
	$put( "$public/network/NETWORK.md", "# Network\n" );
	$put( "$public/data-packets/v1/ab/abc.json", '{"packet":[]}' );
	$put( "$public/email-attachments/invoice.pdf", 'pdf' );
	$put( "$uploads/datamachine-artifacts/jobs/9/trace.json", '{}' );
	$put( "$public/pipeline-3/flow-4/flow-4-files/photo.png", 'public-media' );

	// 0.229.x keyed root under uploads, web-served where .htaccess is ignored.
	$key = str_repeat( 'k', 40 );
	update_site_option( DirectoryManager::PRIVATE_KEY_OPTION, $key );
	$put( "$public/private-$key/agents/keyed/MEMORY.md", "keyed-memory\n" );
	$put( "$public/private-$key/.htaccess", "Require all denied\n" );
	$put( "$public/private-$key/index.php", "<?php\n" );

	$directories = new DirectoryManager();
	$private     = $directories->get_private_base_directory();

	// Private root resolution and protection.
	$assert( ! str_starts_with( $private . '/', $uploads . '/' ), 'private root is not under uploads' );
	$assert( "$public/private-$key" === $directories->get_legacy_private_directory(), 'legacy keyed root is only a migration source' );
	$assert( is_file( "$private/index.php" ), 'private root has index.php' );
	$assert( str_contains( (string) file_get_contents( "$private/.htaccess" ), 'Require all denied' ), 'private root has a deny-all .htaccess' );
	DirectoryManager::reset_private_base_cache();
	$assert( $private === ( new DirectoryManager() )->get_private_base_directory(), 'private root is stable across requests' );

	// Layer resolution.
	$assert( "$private/shared" === $directories->get_shared_directory(), 'shared layer resolves under the private root' );
	$assert( "$private/agents/north" === $directories->get_agent_identity_directory( 'north' ), 'agent layer resolves under the private root' );
	$assert( "$private/users/7" === $directories->get_user_directory( 7 ), 'user layer resolves under the private root' );
	$assert( "$private/network" === $directories->get_network_directory(), 'network layer resolves under the private root' );
	$assert( "$private/email-attachments" === $directories->get_email_attachments_directory(), 'email attachments resolve under the private root' );
	$assert( "$private/data-packets" === $directories->get_data_packet_store_root(), 'data packets resolve under the private root' );
	$assert( "$private/datamachine-artifacts/jobs" === $directories->get_job_artifacts_directory(), 'job artifacts resolve under the private root' );
	$assert( "$public/pipeline-3/flow-4/flow-4-files" === $directories->get_flow_files_directory( 3, 4 ), 'pipeline files stay public' );

	// Migration, in small batches so the cursor resumes across calls.
	$migration = new PrivateFilesMigration();
	$assert( false === $migration->isComplete(), 'legacy roots make the migration incomplete' );
	$first = $migration->apply( 2 );
	$assert( false === $first['complete'] && $first['progress'] <= 2, 'one batch moves at most its limit' );
	$assert( true === datamachine_smoke_drive_private_files_migration( 2 ), 'repeated batches complete the migration' );
	$assert( true === $migration->isComplete(), 'every legacy source root is gone' );
	$assert( false === get_option( PrivateFilesMigration::STATE_OPTION ), 'cursor state is cleared on completion' );
	$assert( "keyed-memory\n" === @file_get_contents( "$private/agents/keyed/MEMORY.md" ), 'legacy keyed root drained into the private root' );
	$assert( ! file_exists( "$public/private-$key" ), 'legacy keyed root is removed' );

	foreach ( array( 'agents', 'shared', 'users', 'network', 'data-packets', 'email-attachments' ) as $layer ) {
		$assert( ! file_exists( "$public/$layer" ), "old public $layer/ is gone" );
	}
	$assert( ! file_exists( "$uploads/datamachine-artifacts" ), 'old public datamachine-artifacts/ is gone' );

	$assert( str_contains( (string) @file_get_contents( "$private/agents/north/MEMORY.md" ), 'old-agent-memory' ), 'agent memory moved into the private root' );
	$assert( is_file( "$private/shared/SITE.md" ), 'shared memory moved' );
	$assert( str_contains( (string) @file_get_contents( "$private/users/7/USER.md" ), 'old-user' ), 'user memory moved' );
	$assert( is_file( "$private/network/NETWORK.md" ), 'network memory moved' );
	$assert( is_file( "$private/data-packets/v1/ab/abc.json" ), 'data packets moved' );
	$assert( is_file( "$private/email-attachments/invoice.pdf" ), 'email attachments moved' );
	$assert( is_file( "$private/datamachine-artifacts/jobs/9/trace.json" ), 'job artifacts moved' );
	$assert( 'public-media' === @file_get_contents( "$public/pipeline-3/flow-4/flow-4-files/photo.png" ), 'public pipeline media is untouched' );

	// Idempotence: re-running is a no-op.
	$snapshot = static function () use ( $uploads, $private ): string {
		$paths = array();
		foreach ( array( $uploads, $private ) as $tree ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tree, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				$paths[] = $file->getPathname() . ':' . md5_file( $file->getPathname() );
			}
		}
		sort( $paths );
		return implode( "\n", $paths );
	};
	$before   = $snapshot();
	$again    = $migration->apply( 100 );
	$assert( true === $again['complete'] && 0 === $again['progress'], 'second run is a successful no-op' );
	$after = $snapshot();
	$assert( $before === $after, 'second run changes nothing on disk' );

	// Merge with conflicts: a stray old file reappears (e.g. a restored backup).
	$put( "$public/agents/north/MEMORY.md", "stale-copy\n" );
	$put( "$public/agents/north/daily/2026/01/01.md", "old-daily\n" );
	$put( "$public/agents/north/SAME.md", "same\n" );
	$put( "$private/agents/north/SAME.md", "same\n" );
	$GLOBALS['pfm_options'] = array();
	$assert( true === datamachine_smoke_drive_private_files_migration(), 'merge run completes' );
	$assert( ! file_exists( "$public/agents" ), 'merge leaves nothing at the old path' );
	$assert( str_contains( (string) file_get_contents( "$private/agents/north/MEMORY.md" ), 'old-agent-memory' ), 'existing private file wins on conflict' );
	$assert( "stale-copy\n" === @file_get_contents( "$private/agents/north/MEMORY.md" . PrivateFilesMigration::CONFLICT_SUFFIX ), 'conflicting old file is preserved beside it inside the private root' );
	$assert( is_file( "$private/agents/north/daily/2026/01/01.md" ), 'non-conflicting files are merged' );
	$assert( ! file_exists( "$private/agents/north/SAME.md" . PrivateFilesMigration::CONFLICT_SUFFIX ), 'identical content is deduplicated, not copied beside it' );

	// A third, different copy gets a content-addressed name without a stat walk.
	$put( "$public/agents/north/MEMORY.md", "another-copy\n" );
	$assert( true === datamachine_smoke_drive_private_files_migration(), 'third run completes' );
	$hashed = "$private/agents/north/MEMORY.md" . PrivateFilesMigration::CONFLICT_SUFFIX . '-' . substr( hash( 'sha256', "another-copy\n" ), 0, 12 );
	$assert( "another-copy\n" === @file_get_contents( $hashed ), 'second different copy lands under a content-hash suffix' );
} finally {
	$rrmdir( $uploads );
}

if ( $failures ) {
	fwrite( STDERR, count( $failures ) . " failure(s)\n" );
	exit( 1 );
}

fwrite( STDOUT, "All private files migration assertions passed.\n" );
