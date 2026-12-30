<?php
/**
 * Exercise the registered document ability with real DOCX packages.
 *
 * @package DataMachineBusiness\Tests
 */

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Email\AttachmentPathPolicy;
use DataMachine\Core\FilesRepository\FileCleanup;
use DataMachineBusiness\Bootstrap\ProviderModules;

$root = sys_get_temp_dir() . '/fill-document-smoke-' . bin2hex( random_bytes( 8 ) );
mkdir( $root );
define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'DATAMACHINE_PRIVATE_FILES_DIR', $root . '/private' );
register_shutdown_function( static function () use ( $root ): void {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $file ) {
		$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
	}
	rmdir( $root );
} );

require dirname( __DIR__, 2 ) . '/data-machine/tests/smoke-bootstrap.php';
spl_autoload_register( static function ( string $class ): void {
	$prefix = 'DataMachineBusiness\\';
	if ( str_starts_with( $class, $prefix ) ) {
		require dirname( __DIR__ ) . '/inc/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	}
} );

class WP_Error {
	public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
}
class WP_Filesystem_Base {
	public function delete( $path ): bool { return unlink( $path ); }
	public function rmdir( $path ): bool { return rmdir( $path ); }
}
function WP_Filesystem(): bool { $GLOBALS['wp_filesystem'] = new WP_Filesystem_Base(); return true; }
function __( $text, $domain = '' ): string { return $text; }
function wp_json_encode( $value ): string { return json_encode( $value ); }
function wp_delete_file( $path ): bool { return ! file_exists( $path ) || unlink( $path ); }
function wp_mkdir_p( $path ): bool { return is_dir( $path ) || mkdir( $path, 0770, true ); }
function wp_upload_dir( ...$args ): array { return array( 'basedir' => $GLOBALS['root'] . '/uploads' ); }
function trailingslashit( $path ): string { return rtrim( $path, '/\\' ) . '/'; }
function is_multisite(): bool { return false; }
function site_url( $path = '' ): string { return 'https://example.test' . $path; }
function home_url( $path = '' ): string { return site_url( $path ); }
function wp_parse_url( $url, $component = -1 ): mixed { return parse_url( $url, $component ); }
function wp_unslash( $value ): string { return stripslashes( $value ); }
function sanitize_text_field( $value ): string { return trim( $value ); }
function get_current_blog_id(): int { return 1; }
function get_option( $name, $default = false ) { return $default; }
function get_site_option( $name, $default = false ) { return $default; }
function apply_filters( $name, $value, ...$args ) { return $value; }
function get_current_user_id(): int { return 1; }
function is_user_logged_in(): bool { return true; }
function user_can( $id, $cap, ...$args ): bool { return 1 === $id && 'read_post' === $cap && 42 === $args[0]; }
function get_post_type( $id ): string { return 'attachment'; }
function get_attached_file( $id ): string { return $GLOBALS['source']; }
function doing_action( $name ): bool { return false; }
function did_action( $name ): int { return 0; }
function add_action( $name, $callback ): void { $GLOBALS['hooks'][ $name ][] = $callback; }
function do_action( $name, ...$args ): void {
	foreach ( $GLOBALS['hooks'][ $name ] ?? array() as $callback ) {
		$callback( ...$args );
	}
}
function wp_register_ability( $name, $definition ): void { $GLOBALS['abilities'][ $name ] = $definition; }

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}
function run_fill( array $input ): array|WP_Error {
	$ability = $GLOBALS['abilities']['datamachine/fill-document'];
	return $ability['permission_callback']( $input ) ? $ability['execute_callback']( $input ) : new WP_Error( 'forbidden' );
}

foreach ( ProviderModules::all() as $module ) {
	if ( 'documents' === $module->id() ) {
		$module->register();
	}
}
do_action( 'wp_abilities_api_init' );

$ns     = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
$rel    = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
$pkg    = 'http://schemas.openxmlformats.org/package/2006';
$mime   = 'application/vnd.openxmlformats-officedocument.wordprocessingml.';
$p      = static fn( string $text ): string => '<w:p><w:r><w:t>' . $text . '</w:t></w:r></w:p>';
$fixed  = "<w:p  ><w:r><w:t xml:space='preserve'> Approved &#x26; exact. </w:t></w:r></w:p>";
$split  = '<w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Before &amp; {{cl</w:t></w:r><w:r><w:rPr><w:i/></w:rPr><w:t xml:space="preserve">ient}} after</w:t></w:r></w:p>';
$row    = '<w:tr><w:tc>' . $p( '{{#items}}{{service}}' ) . '</w:tc><w:tc>' . $p( '{{price}}{{/items}}' ) . '</w:tc></w:tr>';
$opt    = $p( 'Optional approved wording.' );
$sect   = '<w:sectPr><w:headerReference w:type="default" r:id="h"/><w:footerReference w:type="default" r:id="f"/></w:sectPr>';
$head   = "<w:document xmlns:w='$ns' xmlns:r='$rel'><w:body>";
$tail   = $sect . '</w:body></w:document>';
$types  = "<Types xmlns='$pkg/content-types'><Default Extension='rels' ContentType='application/vnd.openxmlformats-package.relationships+xml'/><Override PartName='/word/document.xml' ContentType='{$mime}document.main+xml'/><Override PartName='/word/header1.xml' ContentType='{$mime}header+xml'/><Override PartName='/word/footer1.xml' ContentType='{$mime}footer+xml'/></Types>";
$parts  = array(
	'[Content_Types].xml'          => $types,
	'_rels/.rels'                  => "<Relationships xmlns='$pkg/relationships'><Relationship Id='d' Type='$rel/officeDocument' Target='word/document.xml'/></Relationships>",
	'word/_rels/document.xml.rels' => "<Relationships xmlns='$pkg/relationships'><Relationship Id='h' Type='$rel/header' Target='header1.xml'/><Relationship Id='f' Type='$rel/footer' Target='footer1.xml'/></Relationships>",
	'word/document.xml'            => $head . $fixed . $split . $p( '{{#details}}' ) . $opt . $p( '{{/details}}' ) . '<w:tbl><w:tblPr/><w:tblGrid><w:gridCol/><w:gridCol/></w:tblGrid>' . $row . '</w:tbl>' . $tail,
	'word/header1.xml'             => "<w:hdr xmlns:w='$ns'>" . $p( 'To {{client}}' ) . '</w:hdr>',
	'word/footer1.xml'             => "<w:ftr xmlns:w='$ns'>" . $p( 'Ref {{reference}}' ) . '</w:ftr>',
);
$make   = static function ( string $name, array $members ) use ( $root ): string {
	$path = $root . '/' . $name . '.docx';
	$zip  = new ZipArchive();
	check( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ), 'create DOCX fixture' );
	foreach ( $members as $member => $data ) {
		check( $zip->addFromString( $member, $data ), 'write DOCX member' );
	}
	check( $zip->close(), 'close DOCX fixture' );
	return $path;
};
$source = $make( 'template', $parts );
$values = array(
'client' => 'A < B & C > D {{literal}}',
'reference' => "R-123\nPage 1",
'details' => true,
'items' => array(
array(
'service' => 'Advice',
'price' => 25
),
array(
'service' => 'Review',
'price' => 50
) )
);
$input  = array(
'attachment_id' => 42,
'values' => $values,
'filename' => 'proposal.docx'
);

PermissionHelper::set_agent_context( 7, 2 );
check( 'forbidden' === run_fill( $input )->code, 'caller cannot lend the acting agent access' );
PermissionHelper::set_agent_context( 7, 1 );
$paths = array();
foreach ( array( true, false ) as $keep ) {
	$input['values']['details'] = $keep;
	$result                     = run_fill( $input );
	check( is_array( $result ), 'fill through the registered ability: ' . ( $result->message ?? '' ) );
	check( $result['values'] === $input['values'] && hash_file( 'sha256', $source ) === $result['template_sha256'], 'return exact values and source hash' );
	check( realpath( $result['path'] ) === AttachmentPathPolicy::resolve( $result['path'] ), 'email draft attachment policy accepts the output' );
	$paths[] = $result['path'];
	$zip     = new ZipArchive();
	check( true === $zip->open( $result['path'], ZipArchive::CHECKCONS ), 'reopen result archive' );
	$escaped  = 'A &lt; B &amp; C &gt; D {{literal}}';
	$expected = $head . $fixed . str_replace( array( '{{cl', 'ient}}' ), array( $escaped, '' ), $split ) . ( $keep ? $opt : '' )
		. '<w:tbl><w:tblPr/><w:tblGrid><w:gridCol/><w:gridCol/></w:tblGrid>'
		. str_replace( array( '{{#items}}{{service}}', '{{price}}{{/items}}' ), array( 'Advice', '25' ), $row )
		. str_replace( array( '{{#items}}{{service}}', '{{price}}{{/items}}' ), array( 'Review', '50' ), $row ) . '</w:tbl>' . $tail;
	check( $expected === $zip->getFromName( 'word/document.xml' ), 'body bytes, split-run formatting, optional paragraphs and repeated rows' );
	check( str_replace( '{{client}}', $escaped, $parts['word/header1.xml'] ) === $zip->getFromName( 'word/header1.xml' ), 'literal text in header' );
	check( str_replace( '{{reference}}', 'R-123</w:t><w:br/><w:t xml:space="preserve">Page 1', $parts['word/footer1.xml'] ) === $zip->getFromName( 'word/footer1.xml' ), 'field with a line break in footer' );
	foreach ( array( '[Content_Types].xml', '_rels/.rels', 'word/_rels/document.xml.rels' ) as $name ) {
		check( $parts[ $name ] === $zip->getFromName( $name ), 'untouched package member bytes' );
	}
	$zip->close();
}
check( $paths[0] !== $paths[1], 'invocations get unique directories' );
PermissionHelper::clear_agent_context();
$error = run_fill( array( 'values' => array() ) + $input );
check( 'document_invalid_values' === $error->code && isset( $error->data['fields']['items']['list_of']['service'] ) && str_contains( $error->message, 'Missing field: client' ), 'missing fields describe the schema' );
$error = run_fill( array( 'values' => $values + array( 'unused' => 'not for logs' ) ) + $input );
check( 'document_invalid_values' === $error->code && str_contains( $error->message, 'Unknown field' ) && ! str_contains( $error->message, 'not for logs' ), 'unknown fields fail without echoing values' );
$source = $make( 'typo', array( 'word/header1.xml' => str_replace( '{{client}}', '{{client name}}', $parts['word/header1.xml'] ) ) + $parts );
check( str_contains( run_fill( $input )->message, '{{client name}}' ), 'a mistyped field is refused, not left in the document' );
$source = $make( 'macros', $parts + array( 'word/vbaProject.bin' => 'fake macro binary' ) );
check( str_contains( run_fill( $input )->message, 'macros' ), 'macro-bearing package refused even with a .docx extension' );
$source = $make( 'entity', array( 'word/document.xml' => '<!DOCTYPE w:document [<!ENTITY x SYSTEM "file:///no-read">]>' . $parts['word/document.xml'] ) + $parts );
check( str_contains( run_fill( $input )->message, 'DTD' ), 'external entity declarations refused' );
$source = $make( 'oversized', $parts + array( 'word/large.xml' => str_repeat( ' ', 4 * 1024 * 1024 + 1 ) ) );
check( str_contains( run_fill( $input )->message, 'size limit' ), 'oversized expanded archive refused' );
file_put_contents( $source, 'broken ZIP' );
check( str_contains( run_fill( $input )->message, 'damaged' ), 'damaged archive refused' );

// The normal retention walk reports and removes only the expired invocation.
touch( dirname( $paths[0] ), time() - 8 * DAY_IN_SECONDS );
$cleanup = new FileCleanup();
check( 1 === $cleanup->count_old_files() && 1 === $cleanup->cleanup_old_files(), 'existing file retention covers generated documents' );
check( ! is_file( $paths[0] ) && is_file( $paths[1] ), 'expired output removed; fresh output retained' );
echo "fill-document smoke passed\n";
