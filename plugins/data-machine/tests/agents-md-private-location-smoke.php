<?php
/**
 * Pure-PHP smoke test: composed AGENTS.md stays out of the install root by default.
 *
 * The convention path is only honored when the operator configures a
 * convention files directory (DATAMACHINE_CONVENTION_FILES_DIR or the
 * datamachine_convention_files_dir filter). Otherwise the composed file is
 * written to its private layer directory.
 *
 * Run with: php tests/agents-md-private-location-smoke.php
 *
 * Refs BET-213.
 *
 * @package DataMachine\Tests
 */

declare( strict_types=1 );

namespace DataMachine\Abilities\File {
	class ScaffoldAbilities {
		public static function resolve_directory( string $layer, array $context = array() ): ?string {
			unset( $context );
			return '/private/datamachine/' . $layer;
		}
	}
}

namespace {
	define( 'ABSPATH', '/srv/www/site/' );
	define( 'DATAMACHINE_COMPOSE_AGENTS_MD', true );

	$GLOBALS['agents_md_location_filters'] = array();

	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$GLOBALS['agents_md_location_filters'][ $hook ][] = array( $callback, $accepted_args );
	}
	function add_action( ...$_args ): bool {
		return true;
	}
	function apply_filters( string $hook, $value, ...$args ) {
		foreach ( $GLOBALS['agents_md_location_filters'][ $hook ] ?? array() as $filter ) {
			$value = $filter[0]( ...array_slice( array_merge( array( $value ), $args ), 0, $filter[1] ) );
		}
		return $value;
	}
	function sanitize_file_name( string $filename ): string {
		return trim( (string) preg_replace( '/[^a-zA-Z0-9._-]/', '', $filename ), '.-_' );
	}
	function sanitize_key( $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
	function trailingslashit( string $value ): string {
		return rtrim( $value, '/' ) . '/';
	}
	function is_multisite(): bool {
		return false;
	}

	require_once __DIR__ . '/agents-api-loader.php';
	datamachine_tests_require_agents_api();
	require_once __DIR__ . '/../inc/Engine/AI/MemoryFileRegistry.php';
	require_once __DIR__ . '/../inc/Engine/AI/ComposableFileGenerator.php';
	require_once __DIR__ . '/../inc/setup/agents-md.php';

	use DataMachine\Engine\AI\ComposableFileGenerator;
	use DataMachine\Engine\AI\MemoryFileRegistry;

	$failures = array();
	$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
		if ( $condition ) {
			echo "PASS {$label}\n";
			return;
		}
		$failures[] = $label;
		echo "FAIL {$label}\n";
	};

	datamachine_register_agents_md_file();
	$meta = MemoryFileRegistry::get( 'AGENTS.md' );
	$assert( is_array( $meta ) && 'AGENTS.md' === ( $meta['convention_path'] ?? '' ), 'AGENTS.md registers its convention path' );

	$target = new ReflectionMethod( ComposableFileGenerator::class, 'resolve_target' );

	// Default: no convention directory configured.
	$assert( null === MemoryFileRegistry::convention_files_dir(), 'no convention directory is configured by default' );
	$assert( null === MemoryFileRegistry::convention_filepath( $meta ), 'convention path is not honored by default' );
	$path = MemoryFileRegistry::resolve_filepath( 'AGENTS.md', '/private/datamachine/shared' );
	$assert( '/private/datamachine/shared/AGENTS.md' === $path, 'memory reads resolve AGENTS.md in the private layer directory' );
	$resolved = $target->invoke( null, 'AGENTS.md', $meta, array() );
	$assert( '/private/datamachine/shared/AGENTS.md' === ( $resolved['filepath'] ?? '' ), 'composition writes AGENTS.md to the private layer directory' );
	$assert( ! str_starts_with( (string) ( $resolved['filepath'] ?? '' ), ABSPATH ), 'composition target is outside ABSPATH by default' );

	// Explicit opt-in: install root.
	add_filter( 'datamachine_convention_files_dir', static fn() => ABSPATH );
	$assert( '/srv/www/site/AGENTS.md' === MemoryFileRegistry::convention_filepath( $meta ), 'opt-in directory places AGENTS.md at the configured root' );
	$resolved = $target->invoke( null, 'AGENTS.md', $meta, array() );
	$assert( '/srv/www/site/AGENTS.md' === ( $resolved['filepath'] ?? '' ), 'composition honors the opt-in directory' );

	// Convention paths cannot climb out of the configured directory.
	$assert( null === MemoryFileRegistry::convention_filepath( array( 'convention_path' => '../AGENTS.md' ) ), 'dot-segment convention path is refused' );
	$assert( null === MemoryFileRegistry::convention_filepath( array( 'convention_path' => 'a\\AGENTS.md' ) ), 'backslash convention path is refused' );

	if ( $failures ) {
		echo count( $failures ) . " failure(s).\n";
		exit( 1 );
	}

	echo "AGENTS.md private location smoke passed.\n";
}
