<?php
/**
 * Pure-PHP smoke test for registrant-owned AGENTS.md composition targets.
 *
 * Run with: php tests/agents-md-private-location-smoke.php
 *
 * @package DataMachine\Tests
 */

declare( strict_types=1 );

namespace DataMachine\Abilities\File {
	class ScaffoldAbilities {
		public static function resolve_directory( string $layer, array $context = array() ): ?string {
			return dirname( ABSPATH ) . '/private/' . $layer;
		}
	}
}

namespace DataMachine\Core\FilesRepository {
	class DirectoryManager {
		public function ensure_directory_exists( string $directory ): bool {
			return is_dir( $directory ) || mkdir( $directory, 0700, true );
		}
	}

	class FilesystemHelper {
		public static function inherit_shared_group( string $filepath, string $directory ): bool {
			return true;
		}

		public static function make_group_writable( string $filepath ): bool {
			return true;
		}
	}
}

namespace {
	use DataMachine\Engine\AI\ComposableFileGenerator;
	use DataMachine\Engine\AI\MemoryFileRegistry;

	$root = sys_get_temp_dir() . '/dm-agents-md-' . bin2hex( random_bytes( 8 ) );
	define( 'ABSPATH', $root . '/site/' );
	mkdir( ABSPATH, 0700, true );
	register_shutdown_function( static function () use ( $root ): void {
		$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $files as $file ) {
			if ( $file->isDir() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}
		rmdir( $root );
	} );

	function sanitize_key( string $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
	}
	function trailingslashit( string $value ): string {
		return rtrim( $value, '/' ) . '/';
	}
	function is_multisite(): bool {
		return false;
	}

	require_once __DIR__ . '/agents-api-smoke-helpers.php';
	require_once __DIR__ . '/../inc/Core/ActionScheduler/GroupRegistrar.php';
	require_once __DIR__ . '/../inc/Core/FilesRepository/PrivateFilesStreamWrapper.php';
	require_once __DIR__ . '/../inc/Engine/AI/MemoryFileRegistry.php';
	require_once __DIR__ . '/../inc/Engine/AI/SectionRegistry.php';
	require_once __DIR__ . '/../inc/Engine/AI/RecurringAgentTasksSection.php';
	require_once __DIR__ . '/../inc/Engine/AI/ComposableFileLock.php';
	require_once __DIR__ . '/../inc/Engine/AI/ComposableFileGenerator.php';
	require_once __DIR__ . '/../inc/setup/agents-md.php';

	$failures = array();
	$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
		if ( $condition ) {
			echo "PASS {$label}\n";
			return;
		}
		$failures[] = $label;
		echo "FAIL {$label}\n";
	};

	$args         = array(
		'layer'           => MemoryFileRegistry::LAYER_SHARED,
		'composable'      => true,
		'convention_path' => 'AGENTS.md',
	);
	$private_dir  = $root . '/private/shared';
	$private_file = $private_dir . '/AGENTS.md';
	$site_file    = ABSPATH . 'AGENTS.md';

	add_action( 'agents_api_loaded', static function () use ( $args, $assert, $site_file, $private_file ): void {
		$result = ComposableFileGenerator::regenerate( 'AGENTS.md' );
		$assert( ! $result['success'] && ! is_file( $site_file ) && ! is_file( $private_file ), 'nothing is written before AGENTS.md is registered' );
		MemoryFileRegistry::register( 'AGENTS.md', 5, $args );
	}, 20 );
	agents_api_smoke_require_module();
	$assert( datamachine_agents_md_enabled(), 'registration enables AGENTS.md with no legacy constant' );
	$assert( null === MemoryFileRegistry::convention_files_dir(), 'no global convention directory is configured by default' );
	$assert( $private_file === MemoryFileRegistry::resolve_filepath( 'AGENTS.md', $private_dir ), 'reads resolve to the private layer by default' );
	$result = ComposableFileGenerator::regenerate( 'AGENTS.md' );
	$assert( $result['success'] && $private_file === $result['filepath'] && is_file( $private_file ) && ! is_file( $site_file ), 'composition writes to the private layer when neither directory is set' );

	define( 'DATAMACHINE_CONVENTION_FILES_DIR', $root );
	MemoryFileRegistry::register( 'OTHER.md', 10, array( 'convention_path' => 'OTHER.md' ) );
	$other = MemoryFileRegistry::get( 'OTHER.md' );
	$assert( $root . '/OTHER.md' === MemoryFileRegistry::convention_filepath( $other ), 'other files still use the global constant' );
	add_filter( 'datamachine_convention_files_dir', static fn() => $private_dir . '/' );
	$assert( $private_dir . '/OTHER.md' === MemoryFileRegistry::convention_filepath( $other ), 'the global directory is still filterable' );

	MemoryFileRegistry::register( 'AGENTS.md', 5, $args + array( 'convention_dir' => '  ' . ABSPATH . '/  ' ) );
	$meta = MemoryFileRegistry::get( 'AGENTS.md' );
	$assert( rtrim( ABSPATH, '/' ) === $meta['convention_dir'], 'per-file directory is trimmed and trailing slashes are removed' );
	$assert( $site_file === MemoryFileRegistry::resolve_filepath( 'AGENTS.md', $private_dir ), 'per-file directory overrides the global directory for reads' );
	$result = ComposableFileGenerator::regenerate( 'AGENTS.md' );
	$assert( $result['success'] && $site_file === $result['filepath'] && is_file( $site_file ), 'composition writes to the registrant directory' );
	$assert( is_file( $site_file ) && str_contains( (string) file_get_contents( $site_file ), '## Data Machine' ), 'the composed file includes the core section' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read the local smoke output.

	foreach ( array( 'relative/path', "\0" . ABSPATH, true, '  ' ) as $invalid_dir ) {
		MemoryFileRegistry::register( 'AGENTS.md', 5, $args + array( 'convention_dir' => $invalid_dir ) );
		$meta = MemoryFileRegistry::get( 'AGENTS.md' );
		$assert( null === $meta['convention_dir'] && $private_file === MemoryFileRegistry::convention_filepath( $meta ), 'invalid per-file directories fall back to the global directory' );
	}
	$assert( null === MemoryFileRegistry::convention_filepath( array( 'convention_path' => '../AGENTS.md' ) ), 'dot-segment convention path is refused' );
	$assert( null === MemoryFileRegistry::convention_filepath( array( 'convention_path' => 'a\\AGENTS.md' ) ), 'backslash convention path is refused' );

	if ( $failures ) {
		echo count( $failures ) . " failure(s).\n";
		exit( 1 );
	}

	echo "AGENTS.md private location smoke passed.\n";
}
