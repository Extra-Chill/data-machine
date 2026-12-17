<?php
/**
 * Pure-PHP smoke test: agent memory filenames stay inside the memory layer.
 *
 * Exercises the real AgentMemory, DiskAgentMemoryStore and MemoryFileRegistry
 * against a temporary sandbox and asserts that filenames are validated
 * (relative, `.md`, no dot segments, NUL or backslashes), that reads and
 * writes never resolve outside the layer directory (including through
 * symlinks), and that registry classification uses the exact filename.
 *
 * Run with: php tests/agent-memory-filename-containment-smoke.php
 *
 * Refs BET-195.
 *
 * @package DataMachine\Tests
 */

$sandbox = sys_get_temp_dir() . '/dm-memory-containment-' . getmypid() . '-' . bin2hex( random_bytes( 3 ) );
$layer   = $sandbox . '/site/private/agents/sample-agent';
mkdir( $layer, 0777, true );
mkdir( $sandbox . '/site/wp-admin/includes', 0777, true );
touch( $sandbox . '/site/wp-admin/includes/file.php' );
file_put_contents( $sandbox . '/site/wp-config.php', "<?php define( 'DB_PASSWORD', 'sample' );\n" );

define( 'ABSPATH', $sandbox . '/site/' );

$GLOBALS['dm_containment_filters'] = array();

function absint( $value ): int {
	return abs( (int) $value );
}
function sanitize_file_name( string $filename ): string {
	// Mirrors core: strips path separators and trims leading/trailing dots.
	$filename = str_replace( array( '/', '\\', "\0" ), '', $filename );
	$filename = preg_replace( '/\.{2,}/', '.', $filename );
	return trim( (string) $filename, '.-_' );
}
function sanitize_key( $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function sanitize_title( string $value ): string {
	return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $value ) ), '-' );
}
function trailingslashit( string $value ): string {
	return rtrim( $value, '/' ) . '/';
}
function untrailingslashit( string $value ): string {
	return rtrim( $value, '/' );
}
function home_url( string $_path = '/' ): string {
	return 'https://example.test';
}
function is_multisite(): bool {
	return false;
}
function size_format( int $bytes ): string {
	return $bytes . ' B';
}
function wp_mkdir_p( string $dir ): bool {
	return is_dir( $dir ) || mkdir( $dir, 0777, true );
}
function wp_delete_file( string $file ): bool {
	return unlink( $file );
}
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['dm_containment_filters'][ $hook ][] = array( $callback, $accepted_args );
}
function apply_filters( string $hook, $value, ...$args ) {
	foreach ( $GLOBALS['dm_containment_filters'][ $hook ] ?? array() as $filter ) {
		$value = $filter[0]( ...array_slice( array_merge( array( $value ), $args ), 0, $filter[1] ) );
	}
	return $value;
}
function do_action( ...$_args ): void {}

class WP_Filesystem_Base {
	public function get_contents( string $file ) {
		return file_get_contents( $file );
	}
}
function WP_Filesystem(): bool {
	$GLOBALS['wp_filesystem'] = new WP_Filesystem_Base();
	return true;
}

require_once __DIR__ . '/../inc/Engine/AI/MemoryFileRegistry.php';
require_once __DIR__ . '/agents-api-loader.php';
datamachine_tests_require_agents_api();
require_once __DIR__ . '/../inc/Core/Workspace/WordPressWorkspaceScope.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/DirectoryManager.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/FilesystemHelper.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/PrivateFilesStreamWrapper.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/DiskAgentMemoryStore.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/AgentMemory.php';

eval( 'namespace DataMachine\\Abilities\\File; class ScaffoldAbilities { public static function get_ability() { return null; } }' );

final class ContainmentSmokeDirectoryManager extends \DataMachine\Core\FilesRepository\DirectoryManager {
	public function resolve_agent_directory( array $context ): string {
		unset( $context );
		return ABSPATH . 'private/agents/sample-agent';
	}
	public function get_principal_directory( int $user_id, int $agent_id ): string {
		return ABSPATH . 'private/agents/sample-agent/users/' . $user_id;
	}
}

add_filter(
	'wp_agent_memory_store',
	static fn( $store, $context = array() ) => new \DataMachine\Core\FilesRepository\DiskAgentMemoryStore( new ContainmentSmokeDirectoryManager() ),
	10,
	2
);

use DataMachine\Core\FilesRepository\AgentMemory;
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

// 1. Filename validation.
foreach ( array( 'MEMORY.md', 'USER_MEMORY.md', 'contexts/pipeline.md', 'daily/2026/04/17.md' ) as $valid ) {
	$assert( AgentMemory::is_valid_filename( $valid ), "accepts {$valid}" );
}
$invalid = array(
	'../wp-config.php',
	'../../USER_MEMORY.md',
	'contexts/../../SOUL.md',
	'./MEMORY.md',
	'/etc/notes.md',
	"MEMORY.md\0.php",
	'contexts\\notes.md',
	'notes.php',
	'notes.phtml',
	'notes',
	'contexts//notes.md',
	'',
);
foreach ( $invalid as $name ) {
	$assert( ! AgentMemory::is_valid_filename( $name ), 'rejects ' . json_encode( $name ) );
}

add_filter( 'datamachine_agent_memory_file_extensions', static fn( array $ext ) => array_merge( $ext, array( 'php', 'txt' ) ) );
$assert( AgentMemory::is_valid_filename( 'notes.txt' ), 'extension list is filterable' );
$assert( ! AgentMemory::is_valid_filename( 'notes.php' ), 'executable extensions stay refused even when filtered in' );
$GLOBALS['dm_containment_filters']['datamachine_agent_memory_file_extensions'] = array();

// 2. Reads cannot escape the layer directory.
$read = ( new AgentMemory( 1, 5, '../../../wp-config.php' ) )->get_all();
$assert( empty( $read['success'] ) && ! str_contains( (string) ( $read['content'] ?? '' ), 'DB_PASSWORD' ), 'dot-segment read does not reach files above the layer' );

// 3. Writes cannot escape the layer directory or create non-markdown files.
$target = ABSPATH . 'wp-content/mu-plugins/sample.php';
$write  = ( new AgentMemory( 1, 5, '../../../wp-content/mu-plugins/sample.php' ) )->set_section( 'n', '<?php echo 1;' );
$assert( empty( $write['success'] ), 'dot-segment write to a .php target fails' );
$assert( ! file_exists( $target ), 'no file is created outside the layer directory' );
$assert( ! file_exists( $layer . '/wp-content/mu-plugins/sample.php' ), 'no .php file is created inside the layer directory' );

$write = ( new AgentMemory( 1, 5, '../../outside.md' ) )->replace_all( 'x' );
$assert( ! file_exists( $sandbox . '/site/private/outside.md' ), 'dot segments never climb out of the layer directory' );

// 4. Legitimate nested writes still work.
$write = ( new AgentMemory( 1, 5, 'contexts/pipeline.md' ) )->replace_all( "# Pipeline\n" );
$assert( ! empty( $write['success'] ) && file_exists( $layer . '/contexts/pipeline.md' ), 'nested markdown write inside the layer succeeds' );

// 5. Symlinks inside the layer cannot redirect reads or writes outside it.
mkdir( $sandbox . '/elsewhere', 0777, true );
file_put_contents( $sandbox . '/elsewhere/secret.md', 'outside content' );
symlink( $sandbox . '/elsewhere', $layer . '/linked' );
$read = ( new AgentMemory( 1, 5, 'linked/secret.md' ) )->get_all();
$assert( empty( $read['success'] ), 'read through a symlinked directory is refused' );
$write = ( new AgentMemory( 1, 5, 'linked/new.md' ) )->replace_all( 'x' );
$assert( empty( $write['success'] ) && ! file_exists( $sandbox . '/elsewhere/new.md' ), 'write through a symlinked directory is refused' );

// 6. Registry classification uses the exact name.
MemoryFileRegistry::register( 'USER_MEMORY.md', 28, array( 'layer' => MemoryFileRegistry::LAYER_PRINCIPAL ) );
$assert( MemoryFileRegistry::LAYER_PRINCIPAL === MemoryFileRegistry::get_layer( 'USER_MEMORY.md' ), 'registered name resolves its layer' );
$assert( null === MemoryFileRegistry::get_layer( '../../USER_MEMORY.md' ), 'relative path does not borrow a registered layer' );
$assert( MemoryFileRegistry::LAYER_AGENT === AgentMemory::resolve_layer_for( '../../USER_MEMORY.md' ), 'relative path is not classified as user-scoped memory' );
$assert( ! MemoryFileRegistry::is_registered( 'x/USER_MEMORY.md' ), 'nested path is not treated as the registered file' );

// Cleanup.
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $sandbox, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $file ) {
	( $file->isDir() && ! $file->isLink() ) ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
}
rmdir( $sandbox );

if ( $failures ) {
	echo count( $failures ) . " failure(s).\n";
	exit( 1 );
}

echo "Agent memory filename containment smoke passed.\n";
