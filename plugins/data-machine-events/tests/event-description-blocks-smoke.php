<?php
/**
 * Smoke test: event descriptions convert block-level HTML without nesting it in paragraphs.
 *
 * Run: php tests/event-description-blocks-smoke.php
 * Requires the sibling data-machine plugin. With its Composer dependencies installed,
 * also exercises the real Blocks Engine conversion.
 *
 * @package DataMachineEvents\Tests
 */

use DataMachine\Core\Content\ContentFormat;
use DataMachineEvents\Steps\Upsert\Events\EventBlockContentBuilder;

define( 'ABSPATH', __DIR__ . '/' );

// Minimal WordPress shims for exercising the real ContentFormat API without WordPress.
class WP_Error {
	public function __construct( $code, $message ) {}
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) );
}

function apply_filters( $hook, $value, ...$args ) {
	if ( 'datamachine_content_format_convert' === $hook ) {
		$GLOBALS['conversion_calls'][] = $args;
		return $GLOBALS['conversion_override'];
	}

	return $value;
}

require_once dirname( __DIR__ ) . '/inc/Steps/Upsert/Events/EventBlockContentBuilder.php';

$failures = 0;
$assert   = static function ( $ok, $msg ) use ( &$failures ) {
	if ( ! $ok ) {
		fwrite( STDERR, 'FAIL: ' . $msg . PHP_EOL );
		++$failures;
		return;
	}
	echo 'ok - ' . $msg . PHP_EOL;
};

$builder = new EventBlockContentBuilder();
$method  = new ReflectionMethod( EventBlockContentBuilder::class, 'generate_description_blocks' );
$gen     = static function ( $html ) use ( $builder, $method ) {
	return $method->invoke( $builder, $html );
};

$no_nested_block_in_p = static function ( $out ) {
	return 0 === preg_match( '#<p[^>]*>(?:(?!</p>).)*<(?:figure|h[1-6]|ul|ol|div|blockquote|table|pre|hr)[\s>/]#is', $out );
};
$fallback = static function ( $html ) {
	return "<!-- wp:html -->\n" . $html . "\n<!-- /wp:html -->";
};

$heading = "<h2>Lineup</h2>\n\n<p>Doors at 7.</p>";
$list    = "<p>Bring:</p>\n<ul>\n<li>ID</li>\n\n<li>Earplugs</li>\n</ul>";
$figure  = '<figure class="wp-block-image size-large"><img src="https://example.com/a.jpg" alt=""/><figcaption>Live</figcaption></figure><p>Great show.</p>';
$buttons = '<div class="wp-block-buttons"><div class="wp-block-button"><a class="wp-block-button__link" href="https://example.com/t">Tickets</a></div></div>';
$img     = '<img src="https://example.com/b.jpg" alt=""/>';

$assert( ! class_exists( ContentFormat::class ), 'ContentFormat is absent for the fallback phase' );
foreach ( array( 'heading' => $heading, 'list' => $list, 'figure' => $figure, 'buttons' => $buttons, 'standalone img' => $img ) as $label => $html ) {
	$out = $gen( $html );
	$assert( $fallback( $html ) === $out, "missing ContentFormat preserves $label intact in core/html" );
	$assert( $no_nested_block_in_p( $out ), "fallback does not paragraph-wrap $label" );
}

$core = dirname( __DIR__, 2 ) . '/data-machine';
require_once $core . '/inc/Core/Content/ContentFormat.php';
require_once $core . '/inc/setup/blocks-engine-php-transformer.php';

$assert( class_exists( ContentFormat::class ), 'ContentFormat is loaded for the conversion phase' );
$GLOBALS['conversion_calls']    = array();
$GLOBALS['conversion_override'] = null;

$cases = array(
	'heading'        => array( $heading, '<!-- wp:heading ' ),
	'list'           => array( $list, '<!-- wp:list' ),
	'figure'         => array( $figure, '<!-- wp:image ' ),
	'buttons'        => array( $buttons, 'href="https://example.com/t"' ),
	'standalone img' => array( $img, '<!-- wp:image' ),
);
$has_transformer = function_exists( 'blocks_engine_php_transformer_convert_format' );
if ( ! $has_transformer ) {
	echo "SKIP: real Blocks Engine conversion (sibling Composer dependencies not installed); testing fallback instead.\n";
}
foreach ( $cases as $label => list( $html, $expected ) ) {
	$GLOBALS['conversion_calls'] = array();
	$out                         = $gen( $html );
	$assert( array( array( $html, 'html', 'blocks', array() ) ) === $GLOBALS['conversion_calls'], "ContentFormat receives whole $label HTML unsplit" );
	if ( $has_transformer ) {
		$assert( str_contains( $out, $expected ) && $fallback( $html ) !== $out, "Blocks Engine converts $label" );
	} else {
		$assert( $fallback( $html ) === $out, "missing Blocks Engine preserves $label intact in core/html" );
	}
	// Includes the figure-in-paragraph regression from event 714188.
	$assert( $no_nested_block_in_p( $out ), "$label output has no block-level HTML nested in <p>" );
}

foreach ( array( 'WP_Error' => new WP_Error( 'conversion_failed', 'Conversion failed.' ), 'empty' => '', 'whitespace-only' => " \n\t" ) as $label => $result ) {
	$GLOBALS['conversion_override'] = $result;
	$assert( $fallback( $heading ) === $gen( $heading ), "$label conversion result falls back to core/html" );
}

// These descriptions must bypass ContentFormat even when it is available.
$GLOBALS['conversion_calls'] = array();
$blocked = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Hi</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Text</p>\n<!-- /wp:paragraph -->";
$assert( $blocked === $gen( "\n  " . $blocked . "\n\n" ), 'pre-blocked content passes through unchanged' );
$plain = $gen( "First line.\n\nSecond <strong>bold</strong> line.\n\n\nThird." );
$assert( 3 === substr_count( $plain, '<!-- wp:paragraph -->' ), 'plain text splits into three paragraphs' );
$assert( str_contains( $plain, '<p>Second <strong>bold</strong> line.</p>' ), 'inline HTML kept inside paragraph' );
$inline = $gen( '<p>One <a href="https://x.test">link</a></p><p>Two <img src="https://x.test/i.png" alt=""/></p>' );
$assert( 2 === substr_count( $inline, '<!-- wp:paragraph -->' ) && ! str_contains( $inline, 'wp:html' ), 'inline-only <p> HTML (incl. inline img) stays paragraphs' );
$assert( '' === $gen( "  \n " ), 'empty description yields no blocks' );
$assert( array() === $GLOBALS['conversion_calls'], 'pre-blocked, plain, inline-only, and empty descriptions bypass ContentFormat' );

if ( $failures > 0 ) {
	fwrite( STDERR, "event-description-blocks-smoke: $failures failure(s)\n" );
	exit( 1 );
}
echo "event-description-blocks-smoke: ok\n";
