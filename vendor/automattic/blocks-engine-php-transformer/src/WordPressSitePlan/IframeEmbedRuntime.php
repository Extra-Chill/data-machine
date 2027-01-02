<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\EmbeddedDocument;
use Automattic\BlocksEngine\PhpTransformer\WordPress\EmbedFrameMetadata;

/**
 * Frontend frame for a core/embed whose URL no oEmbed provider serves.
 *
 * The transformer keeps such a source iframe as an editable core/embed of its
 * URL and records the frame's bounded attributes in block metadata. Core would
 * render the URL as a link, so the theme renders the source's own bare iframe
 * only for recorded URLs and with recorded attributes, and registers an embed
 * handler for the imported URLs so the editor previews them without a fetch.
 * The preview is the same recorded frame, not WordPress's default embed box
 * (content width by 1.5x its height), so the editor canvas keeps the source's
 * frame geometry around the blocks beside it.
 */
final class IframeEmbedRuntime
{
    /** @param array<int,array<string,mixed>> $documents @param array<int,array<string,string>> $tokens */
    public static function source(array $documents, array $tokens = array()): string
    {
        $frames = self::frames($documents);
        if (array() === $frames) return '';
        // One address can be framed at several sizes, one for each device. Each
        // block then renders the recorded frame it carries.
        $others = self::otherFrames($documents, $frames);
        $embedded = array();
        foreach ($tokens as $token) {
            $url = WordPressSitePlan::TOKEN_PREFIX . $token['token'] . '}}';
            if (isset($frames[$url]) && null !== EmbeddedDocument::hashAtPath($token['target_path'], EmbeddedDocument::TARGET_DIRECTORY)) {
                $embedded[$url] = $token['target_path'];
                $sandbox = $frames[$url]['sandbox'] ?? '';
                $frames[$url]['sandbox'] = EmbeddedDocument::sandbox(is_string($sandbox) ? $sandbox : '');
            }
        }
        $pattern = '#^(?:' . implode('|', array_map(static fn(string $url): string => preg_quote($url, '#'), array_keys($frames))) . ')$#';
        $key = EmbedFrameMetadata::KEY;

        // Resolve declared theme assets on the current host, not at plan time.
        $embeddedSetup = array() === $embedded ? '' : "\n" . strtr(<<<'PHP'
$blocks_engine_embedded_urls = $blocks_engine_embedded_files = array();
foreach ( __EMBEDDED_PATHS__ as $token => $path ) {
    $url = get_theme_file_uri( $path );
    $document = basename( $path, '.txt' );
    $blocks_engine_embedded_files[$document] = $path;
    $blocks_engine_embedded_urls[$url] = $blocks_engine_embedded_urls[$token] = home_url( '/?__QUERY_VAR__=' . $document );
    $frames[$url] = $frames[$token];
}
// The framed documents carry their own scripts. The theme stores them as plain
// text and serves them only under a sandbox policy, so they get an origin of
// their own even when their address is opened outside the frame.
add_action( 'init', static function () use ( $blocks_engine_embedded_files ): void {
    $document = $_GET['__QUERY_VAR__'] ?? null;
    if ( ! is_string( $document ) || ! isset( $blocks_engine_embedded_files[$document] ) ) return;
    $file = get_theme_file_path( $blocks_engine_embedded_files[$document] );
    if ( ! is_readable( $file ) ) return;
    // PHP would otherwise add a charset that overrides the document's own.
    ini_set( 'default_charset', '' );
    header( 'Content-Type: text/html' );
    header( 'Content-Security-Policy: sandbox __SANDBOX__' );
    header( 'X-Content-Type-Options: nosniff' );
    header( 'X-Robots-Tag: noindex' );
    header( 'Cache-Control: public, max-age=31536000, immutable' );
    while ( ob_get_level() > 0 && ob_end_clean() );
    readfile( $file );
    exit;
}, 0 );
PHP, array('__EMBEDDED_PATHS__' => var_export($embedded, true), '__QUERY_VAR__' => EmbeddedDocument::QUERY_VAR, '__SANDBOX__' => implode(' ', EmbeddedDocument::SANDBOX_PERMISSIONS)));
        $renderEmbedded = array() === $embedded ? '' : <<<'PHP'
    if ( is_array( $marker ) && is_string( $url ) && isset( $blocks_engine_embedded_urls[$url] ) ) {
        $sandbox = is_string( $marker['sandbox'] ?? null ) ? $marker['sandbox'] : '';
        $permissions = preg_split( '/[ \t\r\n\f]+/', $sandbox, -1, PREG_SPLIT_NO_EMPTY ) ?: array();
        $marker['sandbox'] = implode( ' ', array_intersect( __SANDBOX_PERMISSIONS__, $permissions ) );
        $class = is_string( $block['attrs']['className'] ?? null ) ? $block['attrs']['className'] : '';
        return $blocks_engine_frame_html( $blocks_engine_embedded_urls[$url], $marker, $class );
    }
PHP;
        return strtr(<<<'PHP'
$blocks_engine_safe_frame_url = static function ( $url ): bool {
    // A site route: the frame shows a page the import created.
    if ( is_string( $url ) && 1 === preg_match( '#^/(?![/\\\\])[^\\\\\x00-\x20]*$#', $url ) ) return true;
    $parts = is_string( $url ) ? wp_parse_url( $url ) : false;
    return is_array( $parts ) && 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) && '' !== (string) ( $parts['host'] ?? '' ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] );
};
$blocks_engine_frame_html = static function ( string $url, $frame, string $class ): string {
    $frame = is_array( $frame ) ? $frame : array();
    $attributes = array( 'class' => $class, 'src' => $url );
    foreach ( array( 'title' => 'title', 'width' => 'width', 'height' => 'height', 'allow' => 'allow', 'loading' => 'loading', 'sandbox' => 'sandbox', 'referrerPolicy' => 'referrerpolicy', 'frameBorder' => 'frameborder' ) as $key => $name ) $attributes[ $name ] = is_string( $frame[ $key ] ?? null ) ? $frame[ $key ] : '';
    if ( is_string( $frame['sandbox'] ?? null ) && '' === trim( $frame['sandbox'] ) ) $attributes['sandbox'] = true;
    $attributes['allowfullscreen'] = true === ( $frame['allowFullScreen'] ?? false );
    $attributes['style'] = 'max-width:100%';
    $html = '<iframe';
    foreach ( $attributes as $name => $value ) {
        if ( true === $value ) $html .= ' ' . $name . '=""';
        elseif ( is_string( $value ) && '' !== trim( $value ) ) $html .= ' ' . $name . '="' . ( 'src' === $name ? esc_url( $value ) : esc_attr( trim( $value ) ) ) . '"';
    }
    return $html . '></iframe>';
};
// The editor shows the frame in a document of its own, which has no height.
// A frame sized by a rule or its container fills that document instead.
$blocks_engine_frame_preview = static function ( string $url, array $frame ) use ( $blocks_engine_frame_html ): string {
    $height = trim( (string) ( $frame['height'] ?? '' ) );
    $fill = '' === $height || str_ends_with( $height, '%' );
    return ( $fill ? '<style>html,body,body>div{height:100%}iframe{display:block;box-sizing:border-box;width:100%;height:100%;border:0}</style>' : '' ) . $blocks_engine_frame_html( $url, $frame, '' );
};
$frames = __FRAMES__;__OTHER_FRAMES____EMBEDDED_SETUP__
add_action( 'init', static function () use ( $blocks_engine_safe_frame_url, $blocks_engine_frame_preview, $frames__EMBEDDED_CAPTURE__ ): void {
    // The editor preview of an imported frame URL is the recorded source frame.
    wp_embed_register_handler( 'blocks-engine-iframe', __PATTERN__, static function ( array $matches, array $attr, string $url ) use ( $blocks_engine_safe_frame_url, $blocks_engine_frame_preview, $frames__EMBEDDED_CAPTURE__ ) {
__PREVIEW_URL__        if ( ! $blocks_engine_safe_frame_url( $url ) || ! isset( $frames[ $url ] ) ) return false;
        return $blocks_engine_frame_preview( $url, $frames[ $url ] );
    } );
} );
add_filter( 'render_block_core/embed', static function ( string $content, array $block ) use ( $blocks_engine_safe_frame_url, $blocks_engine_frame_html, $frames__OTHER_CAPTURE____EMBEDDED_CAPTURE__ ): string {
    $marker = $block['attrs']['metadata'][ __KEY__ ] ?? null;
    $url = $block['attrs']['url'] ?? '';
__RENDER_EMBEDDED__    if ( ! is_array( $marker ) || ! $blocks_engine_safe_frame_url( $url ) || ! isset( $frames[ $url ] ) ) return $content;
    // The source frame itself, not Core's figure: a wrapper would change the
    // containing block and the selectors that size the frame.
__PICK_FRAME__    return $blocks_engine_frame_html( $url, $frames[ $url ], is_string( $block['attrs']['className'] ?? null ) ? $block['attrs']['className'] : '' );
}, 10, 2 );
PHP, array(
            '__PATTERN__' => array() === $embedded ? var_export($pattern, true) : "('#^(?:' . implode( '|', array_map( static fn( string \$url ): string => preg_quote( \$url, '#' ), array_keys( \$frames ) ) ) . ')$#')",
            '__KEY__' => var_export($key, true),
            '__FRAMES__' => var_export($frames, true),
            '__OTHER_FRAMES__' => array() === $others ? '' : "\n" . '$other_frames = ' . var_export($others, true) . ';',
            '__OTHER_CAPTURE__' => array() === $others ? '' : ', $other_frames',
            '__PICK_FRAME__' => array() === $others ? '' : "    foreach ( \$other_frames[ \$url ] ?? array() as \$recorded ) if ( \$recorded == \$marker ) \$frames[ \$url ] = \$recorded;\n",
            '__EMBEDDED_SETUP__' => $embeddedSetup,
            '__EMBEDDED_CAPTURE__' => array() === $embedded ? '' : ', $blocks_engine_embedded_urls',
            '__PREVIEW_URL__' => array() === $embedded ? '' : '        if ( isset( $blocks_engine_embedded_urls[$url] ) ) return $blocks_engine_frame_preview( $blocks_engine_embedded_urls[$url], $frames[$url] );' . "\n",
            '__RENDER_EMBEDDED__' => '' === $renderEmbedded ? '' : str_replace('__SANDBOX_PERMISSIONS__', var_export(EmbeddedDocument::SANDBOX_PERMISSIONS, true), $renderEmbedded) . "\n",
        ));
    }

    /**
     * Recorded frame attributes of the core/embed frames the documents carry,
     * keyed by URL; the first recording of a URL wins.
     *
     * @param array<int,array<string,mixed>> $documents
     * @return array<string,array<string,string|bool>>
     */
    private static function frames(array $documents): array
    {
        $frames = array();
        foreach (self::recordings($documents) as [$url, $frame]) $frames[$url] ??= $frame;
        ksort($frames, SORT_STRING);
        return $frames;
    }

    /**
     * The other frames recorded for a URL, such as another device's size.
     *
     * @param array<int,array<string,mixed>> $documents
     * @param array<string,array<string,string|bool>> $frames
     * @return array<string,list<array<string,string|bool>>>
     */
    private static function otherFrames(array $documents, array $frames): array
    {
        $others = array();
        foreach (self::recordings($documents) as [$url, $frame]) {
            if ($frame != $frames[$url] && !in_array($frame, $others[$url] ?? array(), false)) $others[$url][] = $frame;
        }
        ksort($others, SORT_STRING);
        return $others;
    }

    /**
     * @param array<int,array<string,mixed>> $documents
     * @return iterable<array{string,array<string,string|bool>}>
     */
    private static function recordings(array $documents): iterable
    {
        foreach ($documents as $document) {
            $markup = (string) ($document['canonical_block_markup'] ?? $document['block_markup'] ?? '');
            if (!str_contains($markup, EmbedFrameMetadata::KEY)) continue;
            preg_match_all('/<!--\s+wp:embed\s+(\{.*?\})\s+\/?-->/s', $markup, $matches);
            foreach ($matches[1] as $json) {
                $attrs = json_decode($json, true);
                $frame = is_array($attrs) ? ($attrs['metadata'][EmbedFrameMetadata::KEY] ?? null) : null;
                $url = is_array($attrs) ? ($attrs['url'] ?? null) : null;
                if (!is_array($frame) || !is_string($url) || '' === $url) continue;
                yield array($url, array_filter($frame, static fn(mixed $value): bool => is_string($value) || is_bool($value)));
            }
        }
    }
}
