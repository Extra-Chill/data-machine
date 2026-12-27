<?php
/**
 * End-to-end smoke: private files cannot be fetched over HTTP (#4293).
 *
 * Starts PHP's built-in web server over a fake WordPress document root. Like
 * nginx/Caddy/LiteSpeed without rules, it serves every file under uploads and
 * ignores `.htaccess`. The smoke then:
 *
 * 1. Proves the 0.229.x `uploads/datamachine-files/private-<key>/` layout and
 *    the pre-0.229 public layout are fetchable on this host.
 * 2. Runs the upgrade (backend detection + the files.private-root migration,
 *    batch by batch as MigrationRunner drives it) with no host config and
 *    proves every private memory/user/shared/network file now 404s, while
 *    public job media still resolves.
 * 3. Re-runs the migration and proves it is idempotent.
 * 4. Points the private root at a web-served directory (as a mis-detected
 *    host would) and proves the canary self-check fetches its canary, reports
 *    `exposed`, falls back, and the background migration moves the files out
 *    of reach.
 * 5. Repeats the upgrade with no usable directory outside the web root and
 *    proves the database backend takes over: files 404, and reads/writes
 *    through the private root still work.
 *
 * Run with: php tests/private-files-http-e2e-smoke.php
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.DB, WordPress.Security, WordPress.PHP.NoSilencedErrors

$e2e_root = sys_get_temp_dir() . '/datamachine-private-e2e-' . getmypid() . '-' . bin2hex( random_bytes( 3 ) );
$docroot  = $e2e_root . '/site';
$uploads  = $docroot . '/wp-content/uploads';

define( 'ABSPATH', $docroot . '/' );
define( 'WP_CONTENT_DIR', $docroot . '/wp-content' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DATAMACHINE_VERSION', 'e2e' );
$_SERVER['DOCUMENT_ROOT'] = $docroot;

$GLOBALS['e2e_options']                    = array();
$GLOBALS['datamachine_smoke_site_options'] = array();
$GLOBALS['datamachine_smoke_filters']      = array();

// Exercise real backend detection instead of the stubs' temp-dir shortcut.
$GLOBALS['datamachine_smoke_detect_private_root'] = true;

/* ---------------------------------------------------------------- WP stubs */

function trailingslashit( $value ) {
	return rtrim( (string) $value, '/' ) . '/';
}
function wp_upload_dir( $time = null, $create = true ) {
	unset( $time, $create );
	return array(
		'basedir' => $GLOBALS['e2e_uploads'],
		'baseurl' => $GLOBALS['e2e_base_url'] . '/wp-content/uploads',
		'error'   => false,
	);
}
function site_url( $path = '' ) {
	return $GLOBALS['e2e_base_url'] . $path;
}
function home_url( $path = '' ) {
	return $GLOBALS['e2e_base_url'] . $path;
}
function content_url( $path = '' ) {
	return $GLOBALS['e2e_base_url'] . '/wp-content' . $path;
}
function get_option( $name, $default_value = false ) {
	return $GLOBALS['e2e_options'][ $name ] ?? $default_value;
}
function update_option( $name, $value, $autoload = null ) {
	unset( $autoload );
	$GLOBALS['e2e_options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	unset( $GLOBALS['e2e_options'][ $name ] );
	return true;
}
function do_action( ...$args ) {
	unset( $args );
}
function sanitize_title( $value ) {
	return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $value ) ), '-' );
}
function absint( $value ) {
	return abs( (int) $value );
}
function wp_normalize_path( $path ) {
	return str_replace( '\\', '/', (string) $path );
}
function wp_delete_file( $file ) {
	@unlink( $file );
}
function wp_generate_password( $length = 12, $special = true, $extra = false ) {
	unset( $special, $extra );
	return substr( bin2hex( random_bytes( $length ) ), 0, $length );
}
function is_wp_error( $thing ) {
	return $thing instanceof E2E_Error;
}
function wp_remote_get( $url, $args = array() ) {
	unset( $args );
	return e2e_http_get( $url );
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['code'];
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}
function esc_html( $text ) {
	return $text;
}

class E2E_Error {
}

require_once __DIR__ . '/private-files-stubs.php';

/* ----------------------------------------------- SQLite-backed $wpdb fake */

class E2E_Wpdb {
	public $base_prefix = 'wp_';
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_datamachine_private_files (id INTEGER PRIMARY KEY AUTOINCREMENT, blog_id INT, path_hash TEXT, parent_hash TEXT, path TEXT, name TEXT, type TEXT, encoding TEXT, content TEXT, size INT, mtime INT, UNIQUE(blog_id, path_hash))' );
	}
	public function esc_like( $text ) {
		return $text;
	}
	public function prepare( $query, ...$args ) {
		$i = 0;
		return preg_replace_callback(
			'/%[ids]/',
			function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ];
				if ( '%i' === $m[0] ) {
					return '"' . $v . '"';
				}
				return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v );
			},
			$query
		);
	}
	public function get_row( $query, $output = null ) {
		unset( $output );
		$row = $this->pdo->query( $query )->fetch( PDO::FETCH_ASSOC );
		return $row ? $row : null;
	}
	public function get_col( $query ) {
		return $this->pdo->query( $query )->fetchAll( PDO::FETCH_COLUMN );
	}
	public function get_results( $query, $output = null ) {
		unset( $output );
		return $this->pdo->query( $query )->fetchAll( PDO::FETCH_ASSOC );
	}
	public function get_var( $query ) {
		return $this->pdo->query( $query )->fetchColumn();
	}
	public function insert( $table, $data ) {
		$stmt = $this->pdo->prepare( "INSERT INTO $table (" . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_fill( 0, count( $data ), '?' ) ) . ')' );
		try {
			$stmt->execute( array_values( $data ) );
		} catch ( PDOException $e ) {
			return false;
		}
		return 1;
	}
	public function update( $table, $data, $where ) {
		$set  = implode( ',', array_map( static fn( $k ) => "$k = ?", array_keys( $data ) ) );
		$cond = implode( ' AND ', array_map( static fn( $k ) => "$k = ?", array_keys( $where ) ) );
		$stmt = $this->pdo->prepare( "UPDATE $table SET $set WHERE $cond" );
		$stmt->execute( array_merge( array_values( $data ), array_values( $where ) ) );
		return $stmt->rowCount();
	}
	public function delete( $table, $where ) {
		$cond = implode( ' AND ', array_map( static fn( $k ) => "$k = ?", array_keys( $where ) ) );
		$stmt = $this->pdo->prepare( "DELETE FROM $table WHERE $cond" );
		$stmt->execute( array_values( $where ) );
		return $stmt->rowCount();
	}
}

if ( ! class_exists( 'DataMachine\\Core\\Database\\BaseRepository' ) ) {
	eval( 'namespace DataMachine\\Core\\Database; class BaseRepository { public static function is_sqlite(): bool { return true; } public static function database_table_exists( string $t, $w = null ): bool { return true; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only stub.
}

$GLOBALS['wpdb'] = new E2E_Wpdb();

require_once __DIR__ . '/../inc/Core/FilesRepository/DirectoryManager.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/FilesystemHelper.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/PrivateFilesMigration.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/PrivateFilesBackendDrainMigration.php';
require_once __DIR__ . '/../inc/Core/Database/Migrations/WebhookCredentialsMigration.php';
require_once __DIR__ . '/../inc/Core/Database/Migrations/MigrationRunner.php';
require_once __DIR__ . '/../inc/Core/FilesRepository/PrivateFilesHealth.php';

use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\PrivateFilesBackend;
use DataMachine\Core\FilesRepository\PrivateFilesHealth;
use DataMachine\Core\FilesRepository\PrivateFilesMigration;
use DataMachine\Core\FilesRepository\PrivateFilesStreamWrapper;

/* ---------------------------------------------------------------- helpers */

$failures = array();
$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
	if ( $condition ) {
		fwrite( STDOUT, "PASS {$label}\n" );
		return;
	}
	$failures[] = $label;
	fwrite( STDERR, "FAIL {$label}\n" );
};

function e2e_http_get( string $url ) {
	$context = stream_context_create(
		array(
			'http' => array(
				'ignore_errors'   => true,
				'timeout'         => 5,
				'follow_location' => 0,
			),
		)
	);
	$body = @file_get_contents( $url, false, $context );
	if ( false === $body || empty( $http_response_header ) ) {
		return new E2E_Error();
	}
	preg_match( '#^HTTP/\S+\s+(\d{3})#', $http_response_header[0], $m );
	return array(
		'code' => (int) ( $m[1] ?? 0 ),
		'body' => $body,
	);
}

/** Whether `$url` serves a body containing `$needle`. */
function e2e_served( string $url, string $needle ): bool {
	$response = e2e_http_get( $url );
	return ! is_wp_error( $response ) && 200 === $response['code'] && str_contains( $response['body'], $needle );
}

/** URL for a path under the docroot. */
function e2e_url( string $path ): string {
	return $GLOBALS['e2e_base_url'] . '/' . ltrim( substr( $path, strlen( $GLOBALS['e2e_docroot'] ) ), '/' );
}

function e2e_put( string $path, string $content ): void {
	if ( ! is_dir( dirname( $path ) ) ) {
		mkdir( dirname( $path ), 0777, true );
	}
	file_put_contents( $path, $content );
}

function e2e_rrmdir( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( array_diff( scandir( $dir ), array( '.', '..' ) ) as $entry ) {
		$path = $dir . '/' . $entry;
		is_dir( $path ) && ! is_link( $path ) ? e2e_rrmdir( $path ) : unlink( $path );
	}
	rmdir( $dir );
}

/** Forget all state, as on a fresh site. */
function e2e_reset_site(): void {
	$GLOBALS['e2e_options']                    = array();
	$GLOBALS['datamachine_smoke_site_options'] = array();
	$GLOBALS['datamachine_smoke_filters']      = array();
	$GLOBALS['wpdb']                           = new E2E_Wpdb();
	DirectoryManager::reset_private_base_cache();
}

/**
 * Lay down the 0.229.x layout (keyed private root under uploads) plus a
 * pre-0.229 public layer and public job media. Returns the secrets by
 * relative path and the URLs that serve them before the upgrade.
 *
 * @return array{secrets:array<string,string>,urls:array<string,string>,media_url:string}
 */
function e2e_seed_legacy_site(): array {
	$public  = $GLOBALS['e2e_uploads'] . '/datamachine-files';
	$key     = bin2hex( random_bytes( 20 ) );
	$legacy  = "$public/private-$key";
	$secrets = array(
		'agents/north/MEMORY.md'           => 'agent-memory-' . bin2hex( random_bytes( 6 ) ),
		'agents/north/daily/2026/04/17.md' => 'daily-memory-' . bin2hex( random_bytes( 6 ) ),
		'users/7/USER.md'                  => 'user-profile-' . bin2hex( random_bytes( 6 ) ),
		'shared/SITE.md'                   => 'shared-site-' . bin2hex( random_bytes( 6 ) ),
		'network/NETWORK.md'               => 'network-ctx-' . bin2hex( random_bytes( 6 ) ),
		'data-packets/v1/ab/abc.json'      => 'packet-' . bin2hex( random_bytes( 6 ) ),
	);

	update_site_option( DirectoryManager::PRIVATE_KEY_OPTION, $key );
	$urls = array();
	foreach ( $secrets as $relative => $secret ) {
		e2e_put( "$legacy/$relative", $secret );
		$urls[ $relative ] = e2e_url( "$legacy/$relative" );
	}
	e2e_put( "$legacy/.htaccess", "Require all denied\n" );
	e2e_put( "$legacy/index.php", "<?php\n// Silence is golden.\n" );

	// Pre-0.229 public layer that was never migrated.
	$secrets['agents/legacy-public/MEMORY.md'] = 'pre-229-memory-' . bin2hex( random_bytes( 6 ) );
	e2e_put( "$public/agents/legacy-public/MEMORY.md", $secrets['agents/legacy-public/MEMORY.md'] );
	$urls['agents/legacy-public/MEMORY.md'] = e2e_url( "$public/agents/legacy-public/MEMORY.md" );

	e2e_put( "$public/pipeline-3/flow-4/flow-4-files/photo.png", 'public-media' );

	return array(
		'secrets'   => $secrets,
		'urls'      => $urls,
		'media_url' => e2e_url( "$public/pipeline-3/flow-4/flow-4-files/photo.png" ),
	);
}

/** Every file under a directory tree, relative path => contents. */
function e2e_tree( string $root ): array {
	$files = array();
	if ( ! is_dir( $root ) ) {
		return $files;
	}
	$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $iterator as $file ) {
		if ( $file->isFile() ) {
			$files[ ltrim( substr( $file->getPathname(), strlen( $root ) ), '/' ) ] = file_get_contents( $file->getPathname() );
		}
	}
	ksort( $files );
	return $files;
}

/* ------------------------------------------------------------ web server */

mkdir( $uploads, 0777, true );
$GLOBALS['e2e_uploads'] = $uploads;
$GLOBALS['e2e_docroot'] = $docroot;

$probe = stream_socket_server( 'tcp://127.0.0.1:0' );
$port  = (int) substr( strrchr( stream_socket_get_name( $probe, false ), ':' ), 1 );
fclose( $probe );
$GLOBALS['e2e_base_url'] = "http://127.0.0.1:{$port}";

$server = proc_open(
	array( PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $docroot ),
	array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'file', '/dev/null', 'w' ),
		2 => array( 'file', '/dev/null', 'w' ),
	),
	$server_pipes
);

try {
	$ready = false;
	for ( $i = 0; $i < 50 && ! $ready; $i++ ) {
		usleep( 100000 );
		$ready = ! is_wp_error( e2e_http_get( $GLOBALS['e2e_base_url'] . '/' ) );
	}
	$assert( $ready, 'built-in web server is up (serves all files, ignores .htaccess)' );

	/* ---------------- 1. Directory backend, upgrade from 0.229.x layout */

	e2e_reset_site();
	$seed = e2e_seed_legacy_site();

	$exposed_before = 0;
	foreach ( $seed['urls'] as $relative => $url ) {
		$exposed_before += e2e_served( $url, $seed['secrets'][ $relative ] ) ? 1 : 0;
	}
	$assert( count( $seed['urls'] ) === $exposed_before, 'before upgrade: every private file is fetchable over HTTP despite .htaccess (' . $exposed_before . '/' . count( $seed['urls'] ) . ')' );

	$assert( datamachine_smoke_drive_private_files_migration( 3 ), 'directory backend: migration completes in bounded batches' );

	$backend      = PrivateFilesBackend::resolve();
	$private_root = ( new DirectoryManager() )->get_private_base_directory();
	$assert( PrivateFilesBackend::TYPE_DIRECTORY === $backend['type'], 'upgrade with no host config picks a directory backend' );
	$assert( ! str_starts_with( $private_root . '/', $docroot . '/' ), 'private root is outside DOCUMENT_ROOT: ' . $private_root );
	$assert( array() === PrivateFilesHealth::urls_for( $private_root ), 'no URL maps to the private root' );

	$served_after = array();
	foreach ( $seed['urls'] as $relative => $url ) {
		if ( e2e_served( $url, $seed['secrets'][ $relative ] ) ) {
			$served_after[] = $relative;
		}
	}
	$assert( array() === $served_after, 'after upgrade: no private file is fetchable at its old URL' );

	$moved = e2e_tree( $private_root );
	$all   = true;
	foreach ( $seed['secrets'] as $relative => $secret ) {
		$all = $all && ( $moved[ $relative ] ?? null ) === $secret;
	}
	$assert( $all, 'every private file moved intact into the private root' );

	// Brute force: any URL on the host serving any private secret?
	$leaks = 0;
	foreach ( array_keys( $moved ) as $relative ) {
		foreach ( array( $relative, '../' . basename( $private_root ) . '/' . $relative, 'wp-content/uploads/datamachine-files/' . $relative ) as $guess ) {
			$leaks += e2e_served( $GLOBALS['e2e_base_url'] . '/' . $guess, $moved[ $relative ] ) ? 1 : 0;
		}
	}
	$assert( 0 === $leaks, 'no guessed URL serves any private file' );

	$public = $uploads . '/datamachine-files';
	$assert( ! glob( "$public/private-*" ) && ! is_dir( "$public/agents" ), 'nothing private is left under uploads' );
	$assert( e2e_served( $seed['media_url'], 'public-media' ), 'public job media URL still resolves' );

	// Memory read/write through the layer paths.
	$directories = new DirectoryManager();
	$memory_path = $directories->get_agent_identity_directory( 'north' ) . '/MEMORY.md';
	file_put_contents( $memory_path, "# Memory\nupdated\n" );
	$assert( "# Memory\nupdated\n" === file_get_contents( $memory_path ) && str_starts_with( $memory_path, $private_root . '/' ), 'directory backend: memory write/read round-trips in the private root' );

	$health = PrivateFilesHealth::check( true );
	$assert( PrivateFilesHealth::STATUS_UNMAPPED === $health['status'] && false === $health['fell_back'], 'canary self-check reports the real state: unmapped, no fallback' );

	/* ------------------------------------------------- 2. Idempotent re-run */

	$before = e2e_tree( $e2e_root );
	$rerun  = ( new PrivateFilesMigration() )->apply( 100 );
	$assert( true === $rerun['complete'] && 0 === $rerun['progress'], 'migration re-run reports success and does nothing' );
	DirectoryManager::reset_private_base_cache();
	datamachine_smoke_drive_private_files_migration();
	$assert( e2e_tree( $e2e_root ) === $before, 'migration re-runs change nothing on disk' );
	$assert( $private_root === ( new DirectoryManager() )->get_private_base_directory(), 'private root is stable across requests' );

	/* ----------------- 3. Canary catches a web-served root and falls back */

	$served_dir = WP_CONTENT_DIR . '/dm-private-misdetected';
	mkdir( $served_dir, 0777, true );
	$GLOBALS['datamachine_smoke_filters']['datamachine_private_files_backend'] = static function ( $backend ) use ( $served_dir ) {
		// A host where detection was fooled: e.g. a symlinked docroot.
		return in_array( PrivateFilesBackend::normalize( $served_dir ), PrivateFilesBackend::exposed_paths(), true ) ? $backend : array(
			'type' => PrivateFilesBackend::TYPE_DIRECTORY,
			'path' => $served_dir,
		);
	};
	DirectoryManager::reset_private_base_cache();
	$exposed_root = ( new DirectoryManager() )->get_private_base_directory();
	$assert( $served_dir === $exposed_root, 'forced private root is the web-served directory' );

	$secret = 'misdetected-memory-' . bin2hex( random_bytes( 6 ) );
	e2e_put( "$exposed_root/agents/south/MEMORY.md", $secret );
	$assert( e2e_served( e2e_url( "$exposed_root/agents/south/MEMORY.md" ), $secret ), 'mis-detected root really is fetchable' );

	$health = PrivateFilesHealth::check( true );
	$assert( PrivateFilesHealth::STATUS_EXPOSED === $health['status'] && $health['served_urls'] > 0, 'canary self-check fetches the canary and reports exposed' );
	$assert( true === $health['fell_back'] && PrivateFilesHealth::STATUS_UNMAPPED === ( $health['status_after'] ?? '' ), 'canary self-check falls back to a root no URL maps to' );
	$assert( null === PrivateFilesHealth::attention_needed(), 'no warning remains after a successful fallback' );

	$assert( datamachine_smoke_drive_private_files_migration(), 'background migration drains the exposed root' );
	$new_root = ( new DirectoryManager() )->get_private_base_directory();
	$assert( $new_root !== $exposed_root && $secret === @file_get_contents( "$new_root/agents/south/MEMORY.md" ), 'files from the exposed root moved into the new root' );
	$assert( ! e2e_served( e2e_url( "$exposed_root/agents/south/MEMORY.md" ), $secret ), 'exposed URL no longer serves the file' );
	$assert( ! glob( "$exposed_root/.datamachine-canary-*" ), 'canary file is cleaned up' );

	/* --- 4. Canary warns when it cannot fall back (no-fallback report mode) */

	$GLOBALS['datamachine_smoke_filters']['datamachine_private_files_backend'] = static fn() => array(
		'type' => PrivateFilesBackend::TYPE_DIRECTORY,
		'path' => $uploads . '/forced-by-filter',
	);
	mkdir( $uploads . '/forced-by-filter', 0777, true );
	DirectoryManager::reset_private_base_cache();
	$health = PrivateFilesHealth::check( false );
	$assert( PrivateFilesHealth::STATUS_EXPOSED === $health['status'] && false === $health['fell_back'], 'report-only check reports exposed without switching' );
	$assert( null !== PrivateFilesHealth::attention_needed(), 'exposed state raises the admin warning' );
	unset( $GLOBALS['datamachine_smoke_filters']['datamachine_private_files_backend'] );

	/* ------------------- 5. Database backend: no usable dir outside webroot */

	e2e_rrmdir( $e2e_root );
	mkdir( $uploads, 0777, true );
	e2e_reset_site();
	$GLOBALS['datamachine_smoke_filters']['datamachine_private_files_dir_candidates'] = static fn() => array( $docroot . '/inside-docroot', $uploads . '/inside-uploads' );
	$seed = e2e_seed_legacy_site();

	$assert( datamachine_smoke_drive_private_files_migration( 3 ), 'database backend: migration completes in bounded batches' );
	$db_root = ( new DirectoryManager() )->get_private_base_directory();
	$assert( PrivateFilesBackend::uses_database() && PrivateFilesStreamWrapper::owns( $db_root ), 'candidates under the web root are rejected; database backend is used' );
	$assert( ! is_dir( $docroot . '/inside-docroot' ) && ! is_dir( $uploads . '/inside-uploads' ), 'rejected candidates are never created' );

	$served_after = 0;
	foreach ( $seed['urls'] as $relative => $url ) {
		$served_after += e2e_served( $url, $seed['secrets'][ $relative ] ) ? 1 : 0;
	}
	$assert( 0 === $served_after, 'database backend: no private file is fetchable at its old URL' );
	$assert( array() === e2e_tree( $uploads . '/datamachine-files/' . 'agents' ) && ! glob( $uploads . '/datamachine-files/private-*' ), 'database backend: nothing private left under uploads' );
	$assert( e2e_served( $seed['media_url'], 'public-media' ), 'database backend: public job media URL still resolves' );

	$all = true;
	foreach ( $seed['secrets'] as $relative => $secret ) {
		$all = $all && @file_get_contents( "$db_root/$relative" ) === $secret;
	}
	$assert( $all, 'database backend: every private file moved intact into the database' );

	$memory_path = ( new DirectoryManager() )->get_agent_identity_directory( 'north' ) . '/MEMORY.md';
	file_put_contents( $memory_path, "# Memory\ndb-updated\n" );
	$assert( "# Memory\ndb-updated\n" === file_get_contents( $memory_path ), 'database backend: memory write/read round-trips' );
	$assert( in_array( '17.md', (array) scandir( "$db_root/agents/north/daily/2026/04" ), true ), 'database backend: directory listing works' );

	$before = $GLOBALS['wpdb']->get_results( 'SELECT path, content FROM wp_datamachine_private_files ORDER BY path' );
	$rerun  = ( new PrivateFilesMigration() )->apply( 100 );
	$assert( true === $rerun['complete'] && 0 === $rerun['progress'], 'database backend: migration re-run reports success' );
	$assert( $GLOBALS['wpdb']->get_results( 'SELECT path, content FROM wp_datamachine_private_files ORDER BY path' ) === $before, 'database backend: migration re-run changes nothing' );

	$health = PrivateFilesHealth::check( true );
	$assert( PrivateFilesHealth::STATUS_DATABASE === $health['status'], 'canary self-check reports the database backend' );
} finally {
	proc_terminate( $server );
	proc_close( $server );
	e2e_rrmdir( $e2e_root );
}

if ( $failures ) {
	fwrite( STDERR, count( $failures ) . " failure(s)\n" );
	exit( 1 );
}

fwrite( STDOUT, "All private files HTTP end-to-end assertions passed.\n" );
