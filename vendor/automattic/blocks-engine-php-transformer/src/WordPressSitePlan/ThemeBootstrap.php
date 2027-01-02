<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedChoiceGroupProjector;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/**
 * Writes the generated theme's `functions.php` and answers which stylesheets
 * WordPress loads for a document.
 *
 * The plan's assets, parts, templates and pages become one PHP bootstrap:
 * stylesheet enqueues scoped to the documents and devices that load them,
 * editor styles, script registrations, and the render filters that restore
 * captured behavior core blocks cannot save. `documentStylesheets()` reads
 * the same enqueue table, so tests and tools see exactly what WordPress loads.
 *
 * Stateless: every method is a pure function of its inputs.
 */
final class ThemeBootstrap
{
    /** Every stylesheet handle this bootstrap enqueues starts with it. */
    private const HANDLE_PREFIX = 'blocks-engine-';
    private const INSTANCE_HANDLE_PREFIX = self::HANDLE_PREFIX . 'instance-';

    public const EDITOR_CORE_IMAGE_INTERACTION_CSS = ':root .block-editor-block-list__block.wp-block-image img{pointer-events:auto!important}';

    public const EDITOR_POST_TITLE_INTERACTION_CSS = ':root .editor-post-title{position:relative;z-index:100000;pointer-events:auto!important}';

    // Like the published button, the editor's div must auto-size in its grid
    // area, even if its only content is an absolutely positioned image.
    public const EDITOR_GRID_BUTTON_CSS = ':where(.editor-styles-wrapper .' . EngineMarker::CSS_OWNED_GRID_CLASS . '>.' . EngineMarker::KEPT_BUTTON_CLASS . '){width:auto}';

    // In a structural list item this is content in its own slot, not a
    // click-through decorative layer. Leave the front-end guard alone.
    public const EDITOR_LIST_VISUAL_BOX_CSS = ':root .editor-styles-wrapper li.wp-block-group>.' . EngineMarker::EMPTY_VISUAL_GROUP_CLASS . '[data-block],:root .editor-styles-wrapper li.wp-block-group>div:not([class])>.' . EngineMarker::EMPTY_VISUAL_GROUP_CLASS . '[data-block]{pointer-events:auto!important}';

    public const EDITOR_LINK_INTERACTION_CSS = ':root .editor-styles-wrapper a[href]{pointer-events:none!important}';

    /**
     * The editor canvas renders imported blocks before Gutenberg injects the
     * theme's styles into its iframe, so every block is restyled once after it
     * first paints. A captured transition (a `transition-colors` hover effect
     * kept in instance CSS) animates that restyle: for its duration the canvas
     * paints an interpolated colour the front end never shows.
     * The canvas has no hover or interaction state to animate (links are
     * inert, above), so it renders the resting style at once. Front-end
     * transitions stay as captured.
     */
    public const EDITOR_TRANSITION_CSS = ':root .editor-styles-wrapper *{transition:none!important}';

    /**
     * The shell transport is boxless on the frontend (display:contents), but
     * the editor keeps its box for selection, and Gutenberg gives every block
     * pointer-events:auto. As a grid or flex item that box stretches across
     * its track, so a transport inside a fixed overlay (a pinned header layer
     * whose authored pointer-events:none lets clicks through) covers the whole
     * canvas and swallows clicks meant for the content beneath. Only the
     * transport's own box lets pointers through; its blocks still take them,
     * so clicking the part's content still selects the part
     * ({@see EditorShellTransportRuntime} where Core makes them inert). The
     * second rule outranks Core's rule for blocks it does not let the owner
     * edit, but not an authored `pointer-events:none`: a part whose own block
     * is the click-through layer stays click-through.
     *
     * A part that holds only what some devices show (a carousel slide the
     * phone alone has) gives up its box in the editor too: where the content
     * is hidden, the empty box would still take a place in a grid.
     */
    public const EDITOR_SHELL_TRANSPORT_INTERACTION_CSS = ':root .block-editor-block-list__block.wp-block-template-part.blocks-engine-shell-transport{pointer-events:none}:root .blocks-engine-shell-transport>.block-editor-block-list__block{pointer-events:auto}'
        . ':root .block-editor-block-list__block.wp-block-template-part.blocks-engine-shell-transport:where(:has(>' . self::DEVICE_VARIANT . '):not(:has(>:not(' . self::DEVICE_VARIANT . ')))){display:contents}'
        . EditorShellTransportRuntime::CSS;

    /** A block the capture shows on some devices only. A published theme gives the device classes its own prefix. */
    private const DEVICE_VARIANT = ':is([' . CaptureEvidence::DEVICE_ONLY . '],[' . CaptureEvidence::DEVICE_HIDE . '],[class*="-device-only-"],[class*="-device-hide-"])';

    /** Keeps the shell transport and synthetic landmarks boxless on the frontend only. */
    public const FRONTEND_SHELL_TRANSPORT_CSS = ':where(body:not(.editor-styles-wrapper):not(.wp-admin)) :where(.blocks-engine-shell-transport){display:contents}:where(body:not(.editor-styles-wrapper):not(.wp-admin)) :where(.blocks-engine-shell-landmark){display:contents}';

    /**
     * Gutenberg's query-template editor can expose a core/post-meta key
     * before its post context resolves; the frontend binding remains live.
     */
    private const EDITOR_UNCAPTURED_LISTING_CSS = ':root .editor-styles-wrapper .' . WordPressSitePlan::UNCAPTURED_LISTING_CLASS . ' p.wp-block-post-template{display:none}';

    public const EDITOR_LISTING_QUERY_CSS = ':root .editor-styles-wrapper .blocks-engine-listing-overlay{display:none}:root .editor-styles-wrapper .blocks-engine-listing-bound-meta{display:none}';

    /**
     * Native listing transport. An authored excerpt was a source paragraph
     * whose margins only the author's cascade set; Core's unlayered
     * `:where(.wp-block-post-excerpt)` block-gap margins would otherwise beat
     * a layered author margin. `div:where()` outranks Core's zero-specificity
     * default but not an unlayered author class, and `revert-layer` rolls
     * the wrapper back to the author's layered value.
     */
    public const LISTING_QUERY_CSS = '.wp-block-query.blocks-engine-listing-query,.wp-block-query.blocks-engine-listing-query .wp-block-post-template:not(.is-layout-grid),.wp-block-query.blocks-engine-listing-query :not(.is-layout-grid)>.wp-block-post,.wp-block-query.blocks-engine-listing-query .wp-block-post-content{display:contents;list-style:none;margin:0;padding:0}div:where(.blocks-engine-authored-excerpt){margin-top:revert-layer;margin-bottom:revert-layer}.blocks-engine-listing-query .blocks-engine-authored-excerpt>p{margin:0}.blocks-engine-listing-overlay{width:auto}.blocks-engine-listing-card{position:relative}.blocks-engine-listing-card>.blocks-engine-listing-overlay{position:absolute;inset:0;z-index:2}.blocks-engine-listing-card>.blocks-engine-listing-background{position:absolute;inset:0;margin:0;pointer-events:none;z-index:0}.blocks-engine-listing-background img{width:100%;height:100%;object-fit:cover}.blocks-engine-listing-card>:not(.blocks-engine-listing-background):not(.blocks-engine-listing-overlay){position:relative;z-index:1}.blocks-engine-listing-flow:not(#be-i-0):not(#be-i-0){height:auto!important}'
        // Only an actual featured image takes over sizing the row. Otherwise a
        // float with positioned text inside can collapse and clip its title.
        . '.blocks-engine-listing-query .is-layout-grid>.wp-block-post:has(.wp-block-post-featured-image.blocks-engine-listing-flow img) .blocks-engine-listing-flow-height:not(#be-i-0):not(#be-i-0){height:auto!important}'
        . '.blocks-engine-listing-query .is-layout-grid .blocks-engine-listing-flow:not(#be-i-0):not(#be-i-0){position:relative!important;inset:auto!important;width:auto!important}';

    /**
     * A generated theme reproduces captured text, so WordPress typographic
     * rewriting stays off while it is active. Static block content survives
     * texturization only because its punctuation is entity encoded; text that a
     * dynamic block decodes and prints is rewritten, so the guarantee belongs to
     * the theme rather than to any one block.
     */
    public const SOURCE_TEXT_TYPOGRAPHY = <<<'PHP'
add_filter( 'run_wptexturize', '__return_false' );
PHP;

    /** Keep native emoji unless capture proves the source used core's runtime. */
    public const SOURCE_NATIVE_EMOJI = <<<'PHP'
remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
remove_action( 'embed_head', 'print_emoji_detection_script' );
add_action( 'admin_init', static function (): void { remove_action( 'admin_print_scripts', 'print_emoji_detection_script' ); } );
add_filter( 'tiny_mce_plugins', static function ( array $plugins ): array { return array_values( array_diff( $plugins, array( 'wpemoji' ) ) ); } );
PHP;

    /**
     * core/accordion-heading saves a fixed `+` icon slot with no artwork field.
     * A source-proved SVG rides in the heading's block metadata and is rendered
     * into that slot here, so saved markup stays core's exact shape while the
     * page paints the actual vector. Metadata is author-editable post content,
     * so the markup is sanitized to passive SVG on every render.
     */
    public const ACCORDION_ICON_RENDERER = <<<'PHP'
add_filter( 'render_block_core/accordion-heading', static function ( string $content, array $block ): string {
    $svg = $block['attrs']['metadata']['blocksEngineIcon'] ?? '';
    if ( ! is_string( $svg ) || '' === $svg ) return $content;
    $paint = array( 'fill' => true, 'fill-rule' => true, 'clip-rule' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'stroke-miterlimit' => true, 'stroke-dasharray' => true, 'stroke-dashoffset' => true, 'opacity' => true, 'fill-opacity' => true, 'stroke-opacity' => true, 'transform' => true, 'class' => true, 'style' => true );
    $shape = static fn ( array $geometry ): array => array_merge( $paint, array_fill_keys( $geometry, true ) );
    $svg = trim( wp_kses( $svg, array(
        'svg' => array_merge( $paint, array( 'xmlns' => true, 'width' => true, 'height' => true, 'viewbox' => true, 'preserveaspectratio' => true, 'aria-hidden' => true, 'focusable' => true, 'role' => true ) ),
        'g' => $paint,
        'path' => $shape( array( 'd' ) ),
        'circle' => $shape( array( 'cx', 'cy', 'r' ) ),
        'ellipse' => $shape( array( 'cx', 'cy', 'rx', 'ry' ) ),
        'line' => $shape( array( 'x1', 'y1', 'x2', 'y2' ) ),
        'polyline' => $shape( array( 'points' ) ),
        'polygon' => $shape( array( 'points' ) ),
        'rect' => $shape( array( 'x', 'y', 'width', 'height', 'rx', 'ry' ) ),
    ) ) );
    if ( ! str_starts_with( $svg, '<svg' ) ) return $content;
    return (string) preg_replace_callback( '/(<span\b[^>]*\bwp-block-accordion-heading__toggle-icon\b[^>]*>)[^<]*(<\/span>)/', static fn ( array $match ): string => $match[1] . $svg . $match[2], $content, 1 );
}, 10, 2 );
PHP;

    /**
     * A lowered srcset family keeps its authored candidates, slot sizes and
     * loading in core/image metadata; a src-only image keeps only its authored
     * loading and fetchpriority, and its srcset and sizes are left alone.
     * They describe the source `src`; once the image is replaced, the new
     * attachment's own candidates apply.
     */
    public const IMAGE_SELECTION_RENDERER = <<<'PHP'
add_filter( 'render_block_core/image', static function ( string $content, array $block ): string {
    $selection = $block['attrs']['metadata']['blocksEngineImageSelection'] ?? null;
    if ( ! is_array( $selection ) || ! is_string( $selection['src'] ?? null ) ) return $content;
    $picture = is_array( $selection['picture'] ?? null ) && is_array( $selection['sources'] ?? null );
    $family = $picture || ! empty( $selection['srcset'] );
    $loading = in_array( $selection['loading'] ?? null, array( 'lazy', 'eager' ), true ) ? $selection['loading'] : null;
    $priority = in_array( $selection['fetchpriority'] ?? null, array( 'high', 'low', 'auto' ), true ) ? $selection['fetchpriority'] : null;
    $devices = is_string( $selection['deviceInline'] ?? null ) ? $selection['deviceInline'] : null;
    if ( ! $family && null === $loading && null === $priority && null === $devices ) return $content;
    $tag = new WP_HTML_Tag_Processor( $content );
    if ( ! $tag->next_tag( 'IMG' ) || $tag->get_attribute( 'src' ) !== $selection['src'] ) return $content;
    if ( null !== $priority ) $tag->set_attribute( 'fetchpriority', $priority );
    // The capture overlay reads it from the element whose style it replaces.
    if ( null !== $devices ) $tag->set_attribute( '
PHP . CaptureEvidence::DEVICE_INLINE . <<<'PHP'
', $devices );
    if ( ! $family ) {
        if ( null !== $loading ) $tag->set_attribute( 'loading', $loading );
        return $tag->get_updated_html();
    }
    if ( is_string( $selection['srcset'] ?? null ) && '' !== $selection['srcset'] ) $tag->set_attribute( 'srcset', $selection['srcset'] );
    else $tag->remove_attribute( 'srcset' );
    if ( is_string( $selection['sizes'] ?? null ) && '' !== $selection['sizes'] ) $tag->set_attribute( 'sizes', $selection['sizes'] );
    else $tag->remove_attribute( 'sizes' );
    if ( null !== $loading ) $tag->set_attribute( 'loading', $loading );
    if ( $picture && is_array( $selection['image'] ?? null ) ) {
        foreach ( array( 'class', 'style', 'id' ) as $name ) {
            if ( ! is_string( $selection['image'][$name] ?? null ) ) continue;
            $value = $selection['image'][$name];
            if ( 'class' === $name ) $value = trim( (string) $tag->get_attribute( $name ) . ' ' . $value );
            $tag->set_attribute( $name, $value );
        }
    }
    $content = $tag->get_updated_html();
    if ( ! $picture ) return $content;
    $attributes = static function ( array $values, bool $source = false ): string {
        $html = '';
        foreach ( $values as $name => $value ) {
            $allowed = $source ? in_array( $name, array( 'media', 'type', 'srcset', 'sizes' ), true ) : ( in_array( $name, array( 'class', 'style', 'id', 'title', 'dir', 'lang', 'hidden', 'role' ), true ) || preg_match( '/^(?:aria|data)-[a-z0-9_-]+$/', $name ) );
            if ( $allowed && is_string( $value ) ) $html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
        }
        return $html;
    };
    $open = '<picture' . $attributes( $selection['picture'] ) . '>';
    foreach ( $selection['sources'] as $source ) {
        if ( is_array( $source ) ) $open .= '<source' . $attributes( $source, true ) . '>';
    }
    return preg_replace_callback( '/<img\\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', static fn ( array $match ): string => $open . $match[0] . '</picture>', $content, 1 ) ?? $content;
}, 10, 2 );
PHP;

    /**
     * A lowered image without an authored srcset family decoded its one `src`
     * at every source width. Core's content filter would offer the materialized
     * attachment's generated renditions as srcset candidates, so a narrow
     * viewport decodes resized bytes the source never served. Such an image
     * keeps its single `src`, also when metadata records its loading hints or
     * the sources of a picture around it, whose image has one file of its own;
     * images the importer did not lower (no `blocks-engine-image` figure),
     * replaced images and authored families keep core behavior.
     */
    public const SINGLE_SOURCE_IMAGE_RUNTIME = <<<'PHP'
$blocks_engine_single_source_images = new ArrayObject();
add_filter( 'render_block_core/image', static function ( string $content, array $block ) use ( $blocks_engine_single_source_images ): string {
    $selection = $block['attrs']['metadata']['blocksEngineImageSelection'] ?? null;
    if ( is_array( $selection ) && ( ! isset( $selection['src'] ) || array_intersect_key( $selection, array( 'srcset' => 1, 'generatedCandidates' => 1 ) ) ) ) return $content;
    $tag = new WP_HTML_Tag_Processor( $content );
    if ( ! $tag->next_tag( 'FIGURE' ) || ! $tag->has_class( 'blocks-engine-image' ) ) return $content;
    if ( ! $tag->next_tag( 'IMG' ) || null !== $tag->get_attribute( 'srcset' ) ) return $content;
    $src = $tag->get_attribute( 'src' );
    if ( is_array( $selection ) && $src !== $selection['src'] ) return $content;
    if ( is_string( $src ) && '' !== $src ) $blocks_engine_single_source_images[ $src ] = true;
    return $content;
}, 10, 2 );
add_filter( 'wp_img_tag_add_srcset_and_sizes_attr', static function ( $add, $image ) use ( $blocks_engine_single_source_images ) {
    if ( true !== $add || ! is_string( $image ) || 0 === count( $blocks_engine_single_source_images ) ) return $add;
    $tag = new WP_HTML_Tag_Processor( $image );
    return ! ( $tag->next_tag( 'IMG' ) && isset( $blocks_engine_single_source_images[ (string) $tag->get_attribute( 'src' ) ] ) );
}, 10, 2 );
PHP;

    /**
     * The post the current request renders as a document: the queried post on
     * a singular view. A provider that renders an imported page's design on
     * another view (an archive of its own content type, for instance) names
     * that page through the `blocks_engine_document_id` filter, and the page's
     * route styles, document attributes, head, and current-navigation state
     * follow it there.
     */
    public const DOCUMENT_ID_EXPRESSION = "(int) apply_filters( 'blocks_engine_document_id', is_singular() ? get_queried_object_id() : 0 )";

    /**
     * The front end renders a framed Post Content block without its element, so
     * the page's blocks are the frame's own grid or flex items. The editor
     * needs that element, which would otherwise be the frame's only item.
     */
    public const EDITOR_FRAME_CONTENT_CSS = ':root .editor-styles-wrapper .wp-block-post-content.' . WordPressSitePlan::FRAME_CONTENT_CLASS . '{display:contents}';

    /**
     * Every stylesheet functionsPhp() can inline for the frontend or the
     * editor canvas, whichever of them a given theme ends up enqueuing.
     */
    public static function inlineStylesheets(): string
    {
        return implode("\n", array(
            self::EDITOR_CORE_IMAGE_INTERACTION_CSS,
            self::EDITOR_POST_TITLE_INTERACTION_CSS,
            self::EDITOR_LINK_INTERACTION_CSS,
            self::EDITOR_GRID_BUTTON_CSS,
            self::EDITOR_LIST_VISUAL_BOX_CSS,
            self::EDITOR_SHELL_TRANSPORT_INTERACTION_CSS,
            self::EDITOR_FRAME_CONTENT_CSS,
            self::FRONTEND_SHELL_TRANSPORT_CSS,
            WholePageWrappers::FRONTEND_CSS,
            self::LISTING_QUERY_CSS,
            self::EDITOR_LISTING_QUERY_CSS,
            self::EDITOR_UNCAPTURED_LISTING_CSS,
            IntrinsicFeaturedImage::CSS,
            CommentAreaRuntime::CSS,
            CommentAreaRuntime::EDITOR_CSS,
            SyncedPatternProjection::EDITOR_CONTAINER_CSS,
        ));
    }

    /**
     * Served route of each source document a navigation item records as
     * marking it current.
     *
     * @param array<int,array<string,mixed>> $documents
     * @param array<int,array<string,mixed>> $pages
     * @return array<string,string>
     */
    private static function navigationCurrentSourceRoutes(array $documents, array $pages): array
    {
        $sources = array();
        foreach ($documents as $document) {
            preg_match_all('/"blocksEngineCurrentSources":(\[[^\]]*\])/', (string) ($document['canonical_block_markup'] ?? $document['block_markup'] ?? ''), $matches);
            foreach ($matches[1] as $list) foreach ((array) json_decode($list, true) as $source) if (is_string($source)) $sources[$source] = true;
        }
        $routes = array();
        foreach ($pages as $page) {
            $source = (string) ($page['source_path'] ?? '');
            if (isset($sources[$source]) && is_string($page['route']['path'] ?? null)) $routes[$source] = '/' . trim($page['route']['path'], '/');
        }
        ksort($routes, SORT_STRING);
        return $routes;
    }

    /**
     * PHP expression for the served document's route. A page serves its page
     * URI; a post or other non-page document the plan materialized serves its
     * planned route, found by reconciliation identity, so its recorded current
     * sources and section ancestry resolve as they do on pages.
     *
     * @param array<int,array<string,mixed>> $pages
     */
    private static function servedRouteExpression(array $pages): string
    {
        $routes = array();
        foreach ($pages as $page) {
            if ('page' !== ($page['post_type'] ?? 'page') && is_string($page['reconciliation_identity'] ?? null) && is_string($page['route']['path'] ?? null)) $routes[$page['reconciliation_identity']] = '/' . trim($page['route']['path'], '/');
        }
        ksort($routes, SORT_STRING);
        $page = "'/' . trim( (string) get_page_uri( \$document ), '/' )";
        if (array() === $routes) return "is_front_page() ? '/' : ( 0 !== \$document && 'page' === get_post_type( \$document ) ? {$page} : null )";
        return "is_front_page() ? '/' : ( 0 === \$document ? null : ( 'page' === get_post_type( \$document ) ? {$page} : ( " . BootstrapData::literal($routes) . "[ (string) get_post_meta( \$document, '_blocks_engine_reconciliation_identity', true ) ] ?? null ) ) )";
    }

    /**
     * The route stylesheet table in two parts. `selection` picks the request's
     * route sequences and sets the route flag; it runs before the first flag-guarded
     * enqueue and the route sequences, so
     * every fallback guarded by the flag (before-author ones included) reads
     * the request's final answer. `enqueue` loads the selected sequences at
     * their cascade position.
     *
     * @param array<string,array<string,mixed>> $routes
     * @return array{selection:list<string>,enqueue:list<string>}
     */
    private static function routeStylesheetTable(array $routes, bool $leads = false): array
    {
        $sequences = $indices = $matches = $files = $borrowed = array();
        foreach ($routes as $route) {
            // A style is its file's number, with its media unless it is `all`.
            $styles = array();
            foreach ($route['styles'] as [$path, $media, $copy]) {
                $file = $files[$path] ??= count($files);
                if (null !== $copy) $borrowed[$file] = array(self::encodedAssetUrlPath($copy['target_path']), implode(' ', $copy['classes']));
                $styles[] = in_array($media, array('', 'all'), true) ? $file : array($file, $media);
            }
            $key = serialize($styles);
            if (!isset($indices[$key])) { $indices[$key] = count($sequences); $sequences[] = $styles; }
            // Handles belong to occurrences, not resources: never intern them
            // into a sequence shared by different source documents.
            $handles = array_map(static fn(string $handle): string => substr($handle, strlen(self::INSTANCE_HANDLE_PREFIX)), $route['handles']);
            $matches[] = '    if ( ' . $route['condition'] . ' ) $blocks_engine_style_routes[] = [' . $indices[$key] . ',' . BootstrapData::literal(implode(' ', $handles)) . '];';
        }
        return array(
            'selection' => array_merge(array(
                '    $blocks_engine_style_files = ' . BootstrapData::literal(array_map('strval', array_keys($files))) . ';',
                '    $blocks_engine_style_sequences = ' . BootstrapData::literal($sequences) . ';',
                '    $blocks_engine_style_routes = [];',
            ), $matches, array(
                '    $blocks_engine_route_styles = array() !== $blocks_engine_style_routes;',
            )),
            'enqueue' => array_merge(array() === $borrowed ? array() : array(
                // Another entry's view selected this route: it borrows the
                // identity, and loads a lighter copy where it renders nothing
                // the copy leaves out.
                '    if ( is_singular() && get_queried_object_id() !== $blocks_engine_page_id ) foreach ( ' . BootstrapData::literal($borrowed) . ' as $file => [$copy, $classes] ) if ( $blocks_engine_renders_none_of( $classes ) ) $blocks_engine_style_files[$file] = $copy;',
            ), array(
                '    foreach ( $blocks_engine_style_routes as [$sequence, $handles] ) {',
                '        $handles = explode( \' \', $handles );',
                '        foreach ( $blocks_engine_style_sequences[$sequence] as $position => $style ) ' . ($leads ? '$blocks_engine_enqueue_style' : 'wp_enqueue_style') . '( \'' . self::INSTANCE_HANDLE_PREFIX . '\' . $handles[$position], ' . ($leads ? '$blocks_engine_style_files[ is_array( $style ) ? $style[0] : $style ]' : 'get_theme_file_uri( $blocks_engine_style_files[ is_array( $style ) ? $style[0] : $style ] ), array()') . ', null, is_array( $style ) ? $style[1] : \'all\' );',
                '    }',
            )),
        );
    }

    /** @param array<int,array<string,mixed>> $assets */
    public static function functionsPhp(array $assets, array $scripts = array(), array $parts = array(), array $tokens = array(), array $templates = array(), array $pages = array(), array $menus = array(), bool $runtimeEmoji = false, array $rootDocuments = array(), array $fallbacks = array(), string $collectionCss = '', array $postDateMonths = array()): string
    {
        return self::bootstrap($assets, $scripts, $parts, $tokens, $templates, $pages, $menus, $runtimeEmoji, $rootDocuments, $fallbacks, $collectionCss, $postDateMonths)['source'];
    }

    /**
     * The asset tokens the theme resolves at render time, keyed by token, each
     * mapped to its theme file.
     *
     * Pages count too: a consumer may publish a theme template from a page's
     * canonical markup (a store's product archive keeps its asset tokens),
     * and only this resolver turns those tokens into theme URLs on render.
     * So do the readable blocks of the plan's fallbacks: a form provider
     * renders them in place of the page's form, so a template published from
     * that page carries their tokens (an inline icon kept as an image asset)
     * even though no document references them.
     * Map only the tokens these reference: every entry ships in functions.php
     * and keeps its theme file reachable.
     *
     * @param array<int,array<string,mixed>> $tokens    The plan's reference tokens.
     * @param array<int,array<string,mixed>> $documents Templates, parts and pages.
     * @param array<int,mixed>               $fallbacks The plan's `quality.fallbacks`.
     * @return array<string,string>
     */
    public static function templateAssetTokens(array $tokens, array $documents, array $fallbacks = array()): array
    {
        $markup = array_map(static fn(array $document): string => (string) ($document['canonical_block_markup'] ?? ''), array_merge($documents, self::fallbackDocuments($fallbacks)));
        $referenced = array();
        foreach ($markup as $content) if (preg_match_all('/' . preg_quote(WordPressSitePlan::TOKEN_PREFIX, '/') . '([^}]+)\}\}/', $content, $matches)) $referenced += array_fill_keys($matches[1], true);
        $covered = array();
        foreach ($tokens as $token) if (isset($referenced[$token['token'] ?? null]) && is_string($token['target_path'] ?? null)) $covered[WordPressSitePlan::TOKEN_PREFIX . $token['token'] . '}}'] = $token['target_path'];
        return $covered;
    }

    /**
     * The readable blocks a form provider renders in place of the page's form,
     * as documents to search for the markers their render filters depend on.
     *
     * @param array<int,mixed> $fallbacks The plan's `quality.fallbacks`.
     * @return list<array{canonical_block_markup:string}>
     */
    private static function fallbackDocuments(array $fallbacks): array
    {
        $documents = array();
        foreach ($fallbacks as $fallback) {
            if (!is_array($fallback) || !is_array($fallback['readable_blocks'] ?? null) || array() === $fallback['readable_blocks']) continue;
            $documents[] = array('canonical_block_markup' => (string) json_encode(array($fallback['readable_blocks'], array_column(ArrayField::array($fallback, 'controls'), 'image')), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        return $documents;
    }

    /**
     * The device document each part's references sit in, for the parts whose
     * references all sit in a document of one device. A site that also has
     * another device's document hides one of them, and a template must never
     * sit in the hidden one, so such a site gets none.
     *
     * @param array<int,array<string,mixed>> $templates
     * @param array<int,array<string,mixed>> $documents
     * @return array<string,string>
     */
    private static function partDevices(array $templates, array $documents): array
    {
        $attribute = '/"(?:' . preg_quote(EngineMarker::DEVICE_SCOPE_ATTRIBUTE, '/') . '|' . preg_quote(CaptureEvidence::DEVICE_DOCUMENT, '/') . ')":"([a-z]+)"/';
        $devices = $all = array();
        foreach ($documents as $document) if (preg_match_all($attribute, (string) ($document['canonical_block_markup'] ?? ''), $matches)) $all += array_flip($matches[1]);
        if (1 !== count($all)) return array();
        foreach ($templates as $template) {
            $markup = (string) ($template['canonical_block_markup'] ?? '');
            if (!str_contains($markup, 'wp:template-part ')) continue;
            $index = new BlockMarkupIndex($markup);
            $tokens = array_column($index->tokens(), null, 'offset');
            foreach ($index->ranges() as $range) {
                if ('template-part' !== $tokens[$range['offset']]['name']) continue;
                $slug = json_decode($tokens[$range['offset']]['attributes'], true)['slug'] ?? null;
                if (!is_string($slug)) continue;
                $device = '';
                for ($parent = $index->parent($range); null !== $parent && '' === $device; $parent = $index->parent($parent)) {
                    if (preg_match($attribute, $tokens[$parent['offset']]['attributes'], $match)) $device = $match[1];
                }
                $devices[$slug][$device] = true;
            }
        }
        $single = array();
        foreach ($devices as $slug => $found) if (1 === count($found) && !isset($found[''])) $single[$slug] = (string) array_key_first($found);
        return $single;
    }

    /**
     * The bootstrap source and the units it emits. Each unit is one top-level
     * hook registration, labelled with the plan feature it serves; a feature
     * contributes units only when the plan contains something it acts on.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array{source:string,units:list<array{hook:string,feature:string}>}
     */
    public static function bootstrap(array $assets, array $scripts = array(), array $parts = array(), array $tokens = array(), array $templates = array(), array $pages = array(), array $menus = array(), bool $runtimeEmoji = false, array $rootDocuments = array(), array $fallbacks = array(), string $collectionCss = '', array $postDateMonths = array(), array $patterns = array()): array
    {
        $units = array();
        $served = 0;
        $lines = array(self::SOURCE_TEXT_TYPOGRAPHY);
        $documents = array_merge($templates, $parts, $pages);
        $documentsWithMenus = array_merge($documents, $menus);
        self::serve($lines, $served, $units, 'source_text');
        if (self::markupContains(array_merge($documents, $menus, $patterns), \Automattic\BlocksEngine\PhpTransformer\Support\AuthorProfileReference::PREFIX)) {
            $lines[] = AuthorProfileLinks::bootstrap();
        }
        self::serve($lines, $served, $units, 'author_profiles');
        if (!$runtimeEmoji) $lines[] = self::SOURCE_NATIVE_EMOJI;
        self::serve($lines, $served, $units, 'native_emoji');
        // Core only retains theme.json variations registered for the block.
        // Styles stated in a block's `css` (RepeatedBlockStyles) are registered
        // so that the editor offers them by name.
        $lines[] = <<<'PHP'
add_action( 'init', static function (): void {
    $theme = wp_json_file_decode( get_theme_file_path( 'theme.json' ), array( 'associative' => true ) );
    foreach ( $theme['styles']['blocks'] ?? array() as $block => $styles ) {
        preg_match_all( '/&\.is-style-([a-z0-9-]+)\{/', $styles['css'] ?? '', $named );
        foreach ( array_merge( array_keys( $styles['variations'] ?? array() ), $named[1] ) as $slug ) {
            register_block_style( $block, array( 'name' => $slug, 'label' => ucwords( str_replace( '-', ' ', $slug ) ) ) );
        }
    }
} );
PHP;
        self::serve($lines, $served, $units, 'button_variations');
        $rootPages = array_merge($pages, $rootDocuments);
        // Prune only against the complete published CSS.
        $css = array_filter($assets, static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null));
        if (array() === array_filter($css, static fn(array $asset): bool => !is_string($asset['content'] ?? null))) {
            $rootPages = DocumentRootContext::withoutUnreferencedRouteClasses($rootPages, array_merge(array_column($css, 'content'), array_map(static fn(array $document): string => (string) ($document['canonical_block_markup'] ?? $document['block_markup'] ?? ''), array_merge($templates, $parts, $pages))));
        }
        $sharedTag = array_column($templates, null, 'slug')['tag']['shared_tag_archives'][0]['source_path'] ?? null;
        $donors = PresentationDonors::identities($assets, $templates, $parts, $pages);
        $rootContext = DocumentRootContext::bootstrap($rootPages, $sharedTag, $donors);
        if (self::markupContains(array_merge($templates, $parts), 'blocksEngineArchiveTitleCarrier')) $lines[] = SharedTagTemplate::titleBootstrap();
        if (self::markupContains(array_merge($templates, $parts), 'href="#blocks-engine-archive-')) $lines[] = SharedTagTemplate::linksBootstrap();
        if ('' !== $rootContext) $lines[] = $rootContext;
        self::serve($lines, $served, $units, 'document_attributes');
        if (self::markupContains($documents, 'blocksEngineListingExcerpt')) $lines[] = ListingExcerptProjection::bootstrap();
        if (self::markupContains($documents, 'blocksEngineOptionalListingField') || self::markupContains($documents, 'blocksEngineCapturedListingImage')) $lines[] = ListingFieldProjection::optionalBootstrap();
        if (self::markupContains($documents, 'blocksEngineListingImageSelection')) $lines[] = ListingFieldProjection::NATIVE_IMAGE_SELECTION_RENDERER;
        if (self::markupContains($documents, 'blocksEngineWithoutPicture')) $lines[] = ListingFieldProjection::withoutPictureBootstrap();
        $fields = ListingFieldProjection::bootstrap($pages);
        if ('' !== $fields) $lines[] = $fields;
        self::serve($lines, $served, $units, 'listing_fields');
        if (self::markupContains($documents, 'blocksEngineSocialAnchor')) $lines[] = SocialLinkSourceAttribution::bootstrap();
        self::serve($lines, $served, $units, 'social_link_attribution');
        if (self::markupContains($documents, 'blocksEngineLinkClass')) {
            $lines[] = "add_filter( 'render_block_core/post-title', static function ( string \$content, array \$block ): string { \$classes = \$block['attrs']['metadata']['blocksEngineLinkClass'] ?? ''; if ( ! is_string( \$classes ) || '' === \$classes ) return \$content; \$tag = new WP_HTML_Tag_Processor( \$content ); if ( \$tag->next_tag( 'A' ) ) foreach ( preg_split( '/\\s+/', \$classes ) ?: array() as \$class ) \$tag->add_class( \$class ); return \$tag->get_updated_html(); }, 10, 2 );";
        }
        if (self::markupContains($documents, 'blocksEngineTitleWrappers')) {
            $lines[] = "add_filter( 'render_block_core/post-title', static function ( string \$content, array \$block ): string { \$wrappers = \$block['attrs']['metadata']['blocksEngineTitleWrappers'] ?? null; if ( ! is_array( \$wrappers ) || ! is_string( \$wrappers[0] ?? null ) || ! is_string( \$wrappers[1] ?? null ) ) return \$content; return preg_replace_callback( '~(<a\\b[^>]*>)(.*)(</a>)~s', static fn ( array \$link ): string => \$link[1] . wp_kses_post( \$wrappers[0] . \$link[2] . \$wrappers[1] ) . \$link[3], \$content, 1 ) ?? \$content; }, 10, 2 );";
        }
        self::serve($lines, $served, $units, 'post_title_link_class');
        if (self::rendersAccordionIcons($documents)) {
            $lines[] = self::ACCORDION_ICON_RENDERER;
        }
        self::serve($lines, $served, $units, 'accordion_icons');
        if (self::markupContains($documents, RenderMetadataVocabulary::DEVICE_DISCLOSURE)) {
            $lines[] = DeviceDisclosureRuntime::source();
        }
        self::serve($lines, $served, $units, 'device_disclosures');
        if (self::markupContains($documents, 'blocksEngineInlineSvg')) {
            $lines[] = InlineSvgImageRuntime::source();
        }
        self::serve($lines, $served, $units, 'inline_svg_images');
        if (self::markupContains($documents, 'blocksEngineImageSelection')) {
            $lines[] = self::IMAGE_SELECTION_RENDERER;
        }
        // An image map is render state core/image cannot save, like a selection.
        if (self::markupContains($documents, 'blocksEngineImageMap')) {
            $lines[] = ImageMapRuntime::source();
        }
        if (self::markupContains($documentsWithMenus, RenderMetadataVocabulary::INLINE_IMAGE_SOURCES)) {
            $lines[] = InlineImageSourcesRuntime::source();
        }
        self::serve($lines, $served, $units, 'image_selection');
        $iframeEmbeds = IframeEmbedRuntime::source($documents, $tokens);
        if ('' !== $iframeEmbeds) $lines[] = $iframeEmbeds;
        self::serve($lines, $served, $units, 'iframe_embeds');
        if (self::markupContains($documents, 'blocks-engine-image')) {
            $lines[] = self::SINGLE_SOURCE_IMAGE_RUNTIME;
        }
        self::serve($lines, $served, $units, 'single_source_images');
        if (array_filter($pages, static fn(array $page): bool => str_contains($page['canonical_block_markup'], 'blocks-engine-listing-overlay'))) {
            $lines[] = "add_filter( 'render_block_core/read-more', static function ( string \$content, array \$block ): string { if ( ! in_array( 'blocks-engine-listing-overlay', preg_split( '/\\s+/', (string) ( \$block['attrs']['className'] ?? '' ) ) ?: array(), true ) ) return \$content; \$tag = new WP_HTML_Tag_Processor( \$content ); if ( \$tag->next_tag( 'A' ) ) { \$tag->set_attribute( 'aria-hidden', 'true' ); \$tag->set_attribute( 'tabindex', '-1' ); } return \$tag->get_updated_html(); }, 10, 2 );";
        }
        self::serve($lines, $served, $units, 'listing_overlay');
        $hasReadMoreCarrier = self::markupContains($documents, ListingReadMoreProjection::CARRIER);
        $hasDateCarrier = self::markupContains($documents, ListingReadMoreProjection::DATE_CARRIER);
        $hasLowercaseDate = self::markupContains($documents, ListingReadMoreProjection::LOWERCASE_DATE);
        if ($hasReadMoreCarrier || $hasDateCarrier || $hasLowercaseDate) $lines[] = ListingReadMoreProjection::bootstrap($hasReadMoreCarrier, $hasDateCarrier, $hasLowercaseDate);
        self::serve($lines, $served, $units, 'listing_read_more');
        // Core enqueues the block style variation sheet ahead of the theme's
        // sheets, and that sheet depends on Global Styles. A view holding one
        // styled block would so print Global Styles before the source CSS, and
        // a source reset would outrank the site's edits on that view alone.
        // Enqueued after Global Styles, it leaves them where every other view
        // prints them.
        $lines[] = "if ( remove_action( 'wp_enqueue_scripts', 'wp_enqueue_block_style_variation_styles', 1 ) ) add_action( 'wp_enqueue_scripts', 'wp_enqueue_block_style_variation_styles', 11 );";
        $stylesheetEnqueues = self::withSharedFiles(self::stylesheetEnqueues($assets, $pages, $rootDocuments));
        $unownedViews = UnownedViewStylesheets::runtime($stylesheetEnqueues);
        if (null !== $unownedViews) $lines[] = $unownedViews;
        // A sheet's lead loads directly ahead of it, whichever copy a view picks.
        $leads = array();
        foreach (RouteSharedRules::leads($assets) as $target => $lead) $leads[self::encodedAssetUrlPath($target)] = $leads[$target] = array(self::encodedAssetUrlPath($lead['target_path']), $lead['content_hash']);
        if (array() !== $leads) {
            $lines[] = '$blocks_engine_style_leads = ' . BootstrapData::literal($leads) . ';';
            $lines[] = '$blocks_engine_enqueue_style = static function ( string $handle, string $file, ?string $version, string $media = \'all\' ) use ( $blocks_engine_style_leads ): void {';
            $lines[] = '    [ $lead, $hash ] = $blocks_engine_style_leads[ $file ] ?? array( null, null );';
            $lines[] = '    if ( null !== $lead ) wp_enqueue_style( $handle . \'-lead\', get_theme_file_uri( $lead ), array(), null === $version ? null : $hash, $media );';
            $lines[] = '    wp_enqueue_style( $handle, get_theme_file_uri( $file ), array(), $version, $media );';
            $lines[] = '};';
        }
        $captured = array_merge(null === $unownedViews ? array() : array('$blocks_engine_renders_none_of'), array() === $leads ? array() : array('$blocks_engine_enqueue_style'));
        $lines[] = "add_action( 'wp_enqueue_scripts', static function ()" . (array() === $captured ? '' : ' use ( ' . implode(', ', $captured) . ' )') . ": void {";
        $lines[] = '    $blocks_engine_page_id = ' . self::DOCUMENT_ID_EXPRESSION . ';';
        $lines[] = "    \$blocks_engine_page_identity = \$blocks_engine_page_id ? get_post_meta( \$blocks_engine_page_id, '_blocks_engine_reconciliation_identity', true ) : '';";
        $lines[] = "    \$blocks_engine_page_uri = \$blocks_engine_page_id && '' === \$blocks_engine_page_identity && 'page' === get_post_type( \$blocks_engine_page_id ) ? trim( get_page_uri( \$blocks_engine_page_id ), '/' ) : null;";
        // Local to this callback: a view no captured document owns selects its
        // donor's sheets, while scripts keep reading the entry's own identity.
        if (array() !== $donors) $lines[] = "    \$blocks_engine_donor = blocks_engine_presentation_donor(); if ( '' !== \$blocks_engine_donor ) [ \$blocks_engine_page_id, \$blocks_engine_page_identity ] = array( -1, \$blocks_engine_donor );";
        $importLoaded = self::importLoadedStylesheets($assets);
        $stylesheetAttributes = array();
        $hasDefaultDeviceMedia = false;
        // A shared sheet names many pages and post designs. Number them once
        // per request, so each sheet's condition lists numbers rather than
        // restating every page's identity and every design's template test.
        $lookup = self::scopeLookup($stylesheetEnqueues);
        if (array() !== $lookup['identities']) $lines[] = '    $blocks_engine_page_scope = 0 === $blocks_engine_page_id ? -1 : ( \'\' !== $blocks_engine_page_identity ? ( ' . BootstrapData::literal($lookup['identities']) . '[ $blocks_engine_page_identity ] ?? -1 ) : ( null === $blocks_engine_page_uri ? -1 : ( ' . BootstrapData::literal($lookup['paths']) . '[ $blocks_engine_page_uri ] ?? -1 ) ) );';
        if (array() !== $lookup['templates']) $lines[] = "    \$blocks_engine_design_scope = is_singular( 'post' ) && is_string( \$blocks_engine_design_template = get_page_template_slug( get_queried_object_id() ) ) ? ( " . BootstrapData::literal($lookup['templates']) . '[ $blocks_engine_design_template ] ?? -1 ) : -1;';
        // Each source document's ordered stylesheet instances form one route
        // block; a repeated resource gets one handle per instance, same URI.
        if (array_filter($stylesheetEnqueues, static fn(array $enqueue): bool => isset($enqueue['route']))) $lines[] = '    $blocks_engine_route_styles = false;';
        $routeRows = $routeKeys = array();
        // The route table sits where the first route instance falls in the
        // stylesheet order, so sheets ordered ahead of the author CSS (the
        // engine reset sheets that also declare the cascade layer order) keep
        // their place in the document. Pinning the table at the top would let
        // a route's author sheet name its layers first and invert that order.
        $routePosition = $fallbackPosition = null;
        foreach ($stylesheetEnqueues as $enqueue) {
            $asset = $enqueue['asset'];
            if ('editor' === ($asset['stylesheet_target'] ?? 'both') || isset($importLoaded[$asset['target_path']])) continue;
            // Stylesheet-set membership travels on every instance's link.
            if (isset($asset['stylesheet_activation'])) {
                $state = $asset['stylesheet_activation'];
                $stylesheetAttributes[$enqueue['handle']] = array('rel' => $state['rel']);
                if ('' !== $state['title']) $stylesheetAttributes[$enqueue['handle']]['title'] = $state['title'];
                if ($state['disabled']) $stylesheetAttributes[$enqueue['handle']]['disabled'] = true;
            }
            $deviceAttributes = PageStylesheets::deviceAttributes($enqueue);
            if (isset($deviceAttributes[CaptureEvidence::DEVICE_STYLE])) $stylesheetAttributes[$enqueue['handle']] = ($stylesheetAttributes[$enqueue['handle']] ?? array()) + $deviceAttributes;
            $hasDefaultDeviceMedia = $hasDefaultDeviceMedia || !empty($enqueue['default_device_media']);
            $media = '' !== $enqueue['media'] ? ', ' . var_export($enqueue['media'], true) : '';
            $file = UnownedViewStylesheets::file($enqueue, self::encodedAssetUrlPath(...));
            $call = array() === $leads ? "wp_enqueue_style( " . var_export($enqueue['handle'], true) . ", get_theme_file_uri( {$file} ), array(), null{$media} );" : "\$blocks_engine_enqueue_style( " . var_export($enqueue['handle'], true) . ", {$file}, null{$media} );";
            if (array() !== $leads && isset($stylesheetAttributes[$enqueue['handle']])) $stylesheetAttributes[$enqueue['handle'] . '-lead'] = $stylesheetAttributes[$enqueue['handle']];
            if (isset($enqueue['route'])) {
                if (null === $routePosition) $routePosition = count($lines);
                $key = $routeKeys[$enqueue['route']] ?? $enqueue['route'];
                $routeRows[$key]['condition'] = null === $sharedTag ? $enqueue['condition'] : str_replace('blocks_engine_archive_path()', 'blocks_engine_archive_path( true )', $enqueue['condition']);
                $routeRows[$key]['styles'][] = array(self::encodedAssetUrlPath($asset['target_path']), $enqueue['media'], $enqueue['borrowed'] ?? null);
                $routeRows[$key]['handles'][] = $enqueue['handle'];
                continue;
            }
            // A fallback reads the flag the route table sets: the table goes first.
            if (!empty($enqueue['fallback']) && null === $routePosition && array() !== $routeRows) $routePosition = count($lines);
            if (!empty($enqueue['fallback']) && null === $fallbackPosition) $fallbackPosition = count($lines);
            $condition = empty($enqueue['fallback']) ? (count($enqueue['scopes'] ?? array()) > 1 ? self::indexedStylesheetCondition($enqueue['scopes'], $lookup) : $enqueue['condition']) : '! $blocks_engine_route_styles';
            if (null !== $sharedTag) $condition = str_replace('blocks_engine_archive_path()', 'blocks_engine_archive_path( true )', $condition);
            if (PrevailingTextStyles::owns($asset)) $condition = PrevailingTextStyles::ownPageCondition($condition, $asset);
            if (!empty($asset[AdminBarStylesheets::FIELD])) $condition = 'is_admin_bar_showing()' . ('true' === $condition ? '' : " && ( {$condition} )");
            $lines[] = "    if ( {$condition} ) {$call}";
        }
        if (null === $routePosition && array() !== $routeRows) $routePosition = count($lines);
        if (null !== $routePosition) {
            $table = self::routeStylesheetTable($routeRows, array() !== $leads);
            array_splice($lines, $routePosition, 0, $table['enqueue']);
            // The selection sets the route flag ahead of the first fallback
            // that reads it, even one ordered before every route instance.
            array_splice($lines, min($routePosition, $fallbackPosition ?? $routePosition), 0, $table['selection']);
        }
        $attributes = array();
        foreach ($scripts as $script) {
            $handle = 'blocks-engine-script-' . substr(hash('sha256', $script['identity']), 0, 12);
            $source = null !== $script['local_target'] ? "get_theme_file_uri( " . var_export(self::encodedAssetUrlPath($script['local_target']), true) . " ) . " . var_export($script['suffix'], true) : var_export($script['url'], true);
            $args = array('in_footer' => 'body' === $script['placement']);
            if ($script['async'] && !$script['module']) $args['strategy'] = 'async';
            if ($script['defer'] && !$script['async'] && !$script['module']) $args['strategy'] = 'defer';
            $lines[] = "    wp_register_script( " . var_export($handle, true) . ", {$source}, array(), null, " . var_export($args, true) . " );";
            $attributes[$handle] = array_filter(array('type' => $script['type'], 'nomodule' => $script['nomodule'], 'integrity' => $script['integrity'], 'crossorigin' => $script['crossorigin'], 'referrerpolicy' => $script['referrerpolicy'], 'fetchpriority' => $script['fetchpriority'], 'async' => $script['async'] && $script['module'], 'defer' => $script['defer'] && ($script['async'] || $script['module'])), static fn(mixed $value): bool => false !== $value && null !== $value);
        }
        if (array_filter($stylesheetEnqueues, static fn(array $enqueue): bool => !empty($enqueue['fallback']) && !empty($enqueue['default_device_media'])) && array() !== $routeRows) {
            foreach (self::fallbackDeviceScripts($scripts, $assets) as $identity) $lines[] = "    if ( ! \$blocks_engine_route_styles ) wp_enqueue_script( " . var_export('blocks-engine-script-' . substr(hash('sha256', $identity), 0, 12), true) . " );";
        }
        $lines[] = "}, 1 );";
        $borrowedSelection = self::borrowedDeviceSelection($scripts, $assets);
        if (null !== $borrowedSelection) $lines[] = $borrowedSelection;
        self::serve($lines, $served, $units, 'stylesheets');
        $stylesheetAttributes = array_filter($stylesheetAttributes, static fn(array $state): bool => array('rel' => 'stylesheet') !== $state);
        if (array() !== $stylesheetAttributes) {
            $bodies = array_values(array_unique($stylesheetAttributes, SORT_REGULAR));
            $indices = array_map(static fn(array $state): int => array_search($state, $bodies, true), $stylesheetAttributes);
            // Read by the first stylesheet link a request prints.
            $lines[] = '$blocks_engine_stylesheet_attribute_tables = static function (): array {';
            $lines[] = '$blocks_engine_stylesheet_attribute_bodies = ' . var_export($bodies, true) . ';';
            $lines[] = '$blocks_engine_stylesheet_attributes = ' . var_export($indices, true) . ';';
            $lines[] = 'return array( $blocks_engine_stylesheet_attributes, $blocks_engine_stylesheet_attribute_bodies );';
            $lines[] = '};';
            $lines[] = "add_filter( 'style_loader_tag', static function ( string \$html, string \$handle ) use ( \$blocks_engine_stylesheet_attribute_tables ): string {";
            $lines[] = '    static $tables; [ $blocks_engine_stylesheet_attributes, $blocks_engine_stylesheet_attribute_bodies ] = $tables ??= $blocks_engine_stylesheet_attribute_tables();';
            $lines[] = "    \$index = \$blocks_engine_stylesheet_attributes[ \$handle ] ?? null; if ( null === \$index ) return \$html; \$state = \$blocks_engine_stylesheet_attribute_bodies[ \$index ]; \$tag = new WP_HTML_Tag_Processor( \$html ); if ( \$tag->next_tag( 'LINK' ) ) { foreach ( \$state as \$attribute => \$value ) \$tag->set_attribute( \$attribute, \$value ); } return \$tag->get_updated_html();";
            $lines[] = "}, 10, 2 );";
            // Concatenating hosts print one combined link per media group and
            // skip style_loader_tag, which would drop the attributes above:
            // device markers, stylesheet-set titles and disabled states.
            $lines[] = "add_filter( 'css_do_concat', static function ( \$do_concat, \$handle ) use ( \$blocks_engine_stylesheet_attribute_tables ) { static \$tables; [ \$blocks_engine_stylesheet_attributes ] = \$tables ??= \$blocks_engine_stylesheet_attribute_tables(); return isset( \$blocks_engine_stylesheet_attributes[ \$handle ] ) ? false : \$do_concat; }, 10, 2 );";
        }
        self::serve($lines, $served, $units, 'stylesheet_attributes');
        $sourceText = PrevailingTextStyles::restyleRuntime($stylesheetEnqueues);
        if ('' !== $sourceText) $lines[] = $sourceText;
        self::serve($lines, $served, $units, 'source_text_restyle');
        if ($hasDefaultDeviceMedia) $lines[] = self::deviceStylesheetFallbackGuard();
        self::serve($lines, $served, $units, 'device_stylesheet_fallback');
        $templateAssetTokens = self::templateAssetTokens($tokens, $documents, $fallbacks);
        if (array() !== $templateAssetTokens) {
            // Read by the first template or part that holds a token.
            $lines[] = '$blocks_engine_template_asset_tables = static function (): array {';
            $lines[] = '$blocks_engine_template_asset_tokens = ' . var_export($templateAssetTokens, true) . ';';
            $lines[] = '$blocks_engine_template_attachment_ids = array();';
            $lines[] = 'return array( $blocks_engine_template_asset_tokens, $blocks_engine_template_attachment_ids );';
            $lines[] = '};';
            $lines[] = '$blocks_engine_resolve_template_assets = static function ( string $content ) use ( $blocks_engine_template_asset_tables ): string {';
            // Not the whole prefix: a host refuses a theme file that holds a token without a file.
            $lines[] = "    if ( ! str_contains( \$content, '{{' ) ) return \$content;";
            $lines[] = '    static $tables; [ $blocks_engine_template_asset_tokens, $blocks_engine_template_attachment_ids ] = $tables ??= $blocks_engine_template_asset_tables();';
            // A file-system path and a URL path are different encodings of the
            // same name: a literal `%` (or a `+`, which some serving layers
            // decode to a space) in a captured file name resolves on some hosts
            // and 404s on others once the server URL-decodes the request path.
            // Percent-encode every segment in the emitted URL only, leaving the
            // on-disk path -- and therefore the theme-file lookup -- untouched.
            // Look up only the tokens this content holds: an attachment URL costs
            // queries, and this runs for every template and rendered part.
            $lines[] = "    \$references = array(); foreach ( \$blocks_engine_template_asset_tokens as \$token => \$path ) { if ( ! str_contains( \$content, \$token ) ) continue; if ( isset( \$blocks_engine_template_attachment_ids[ \$token ] ) ) { \$references[ \$token ] = wp_get_attachment_url( \$blocks_engine_template_attachment_ids[ \$token ] ) ?: ''; continue; } \$uri = get_theme_file_uri( \$path ); \$references[ \$token ] = str_ends_with( \$uri, \$path ) ? substr( \$uri, 0, -strlen( \$path ) ) . implode( '/', array_map( 'rawurlencode', explode( '/', \$path ) ) ) : \$uri; }";
            $lines[] = '    return strtr( $content, $references );';
            $lines[] = '};';
            $lines[] = "add_filter( 'get_block_file_template', static function ( \$template, string \$id, string \$type ) use ( \$blocks_engine_resolve_template_assets ) { if ( \$template instanceof WP_Block_Template && \$template->has_theme_file && get_stylesheet() === \$template->theme ) \$template->content = \$blocks_engine_resolve_template_assets( \$template->content ); return \$template; }, 10, 3 );";
            $lines[] = "add_filter( 'get_block_templates', static function ( array \$templates ) use ( \$blocks_engine_resolve_template_assets ): array { foreach ( \$templates as \$template ) if ( \$template instanceof WP_Block_Template && 'theme' === \$template->source && get_stylesheet() === \$template->theme ) \$template->content = \$blocks_engine_resolve_template_assets( \$template->content ); return \$templates; }, 10, 1 );";
            // Rendered template parts resolve their own tokens, so the part
            // renderer is filtered only when a part references one.
            if (array_filter($parts, static fn(array $part): bool => str_contains((string) ($part['canonical_block_markup'] ?? ''), WordPressSitePlan::TOKEN_PREFIX))) $lines[] = "add_filter( 'render_block_core/template-part', static function ( string \$content ) use ( \$blocks_engine_resolve_template_assets ): string { return \$blocks_engine_resolve_template_assets( \$content ); }, 10, 1 );";
        }
        self::serve($lines, $served, $units, 'template_assets');
        $editorStyles = $editorStyleKeys = array();
        $partSlugsBySource = array();
        foreach ($parts as $part) {
            $sourcePaths = is_array($part['placement']['source_paths'] ?? null) ? $part['placement']['source_paths'] : array((string) ($part['placement']['source_path'] ?? preg_replace('/#.*$/', '', (string) ($part['source_path'] ?? ''))));
            foreach ($sourcePaths as $sourcePath) if (is_string($sourcePath) && '' !== $sourcePath && '' !== (string) ($part['slug'] ?? '')) $partSlugsBySource[$sourcePath][] = (string) $part['slug'];
        }
        $editorCopies = EditorCanvasStylesheets::copies($assets);
        foreach ($stylesheetEnqueues as $enqueue) {
            $asset = $enqueue['asset'];
            if (!StylesheetActivation::active($asset) || 'frontend' === ($asset['stylesheet_target'] ?? 'both') || isset($importLoaded[$asset['target_path']])) continue;
            $asset = array_replace($asset, array_intersect_key($editorCopies[$asset['target_path']] ?? array(), array('target_path' => true, 'content_hash' => true)));
            $partSlugs = array();
            foreach ($enqueue['scopes'] ?? array($enqueue['scope']) as $owner) foreach ($partSlugsBySource[(string) ($owner['source_path'] ?? '')] ?? array() as $slug) $partSlugs[$slug] = true;
            foreach ($enqueue['scopes'] ?? array($enqueue['scope']) as $editorScope) {
                // The editor matches a post design by its template alone, so
                // that design's member posts share one scope and one entry.
                if ('post_template' === ($editorScope['kind'] ?? null)) unset($editorScope['source_path']);
                $style = array_filter(array('target_path' => $asset['target_path'], 'handle' => $enqueue['handle'], 'content_hash' => $asset['content_hash'], 'scopes' => array($editorScope), 'template_part_slugs' => array_keys($partSlugs), 'media' => isset($enqueue[CaptureEvidence::DEVICE_STYLE]) ? self::defaultDeviceStylesheetMedia($enqueue) : $asset['source_media'] ?? (string) $enqueue['media'], 'author_css' => 'engine-support' !== ($asset['source'] ?? '') || PrevailingTextStyles::owns($asset), 'captured_base' => PrevailingTextStyles::isCapturedBase($asset), 'editor_only' => 'editor' === ($asset['stylesheet_target'] ?? 'both'), 'fallback' => empty($enqueue['fallback']) ? null : true), static fn(mixed $value): bool => null !== $value);
                if (isset($editorStyleKeys[$key = serialize($style)])) continue;
                $editorStyleKeys[$key] = true;
                $editorStyles[] = $style;
            }
        }
        if (array() !== $editorStyles) {
            // Files and scopes own shared data; replay owns occurrence order,
            // scope, template parts, handles, media and fallback semantics
            // (including repeated links). The replay loop sets each style's
            // scope and template parts from its entry, so a file row carries
            // only what every occurrence of that file shares.
            $files = $fileIndices = $scopes = $scopeIndices = $replay = array();
            foreach ($editorStyles as $style) {
                $path = $style['target_path'];
                if (!isset($fileIndices[$path])) {
                    $fileIndices[$path] = count($files);
                    $files[] = array_diff_key($style, array_flip(array('handle', 'scopes', 'template_part_slugs', 'media', 'fallback')));
                }
                $file = $fileIndices[$path];
                $scope = $style['scopes'][0];
                $key = serialize($scope);
                if (!isset($scopeIndices[$key])) { $scopeIndices[$key] = count($scopes); $scopes[] = $scope; }
                $scopeIndex = $scopeIndices[$key];
                $entry = array($file, $scopeIndex, $style['handle'], $style['media'], !empty($style['fallback']), $style['template_part_slugs']);
                foreach (array(5 => array(), 4 => false, 3 => '') as $field => $default) {
                    if ($entry[$field] !== $default) break;
                    array_pop($entry);
                }
                // A run of entries that differ only by scope (one resource
                // delivered to many designs and pages in a row) is one entry
                // with a scope list; the replay loop expands it in place.
                $last = array_key_last($replay);
                if (null !== $last && array_slice($replay[$last], 2) === array_slice($entry, 2) && $replay[$last][0] === $entry[0]) {
                    $replay[$last][1] = array_merge((array) $replay[$last][1], array($scopeIndex));
                    continue;
                }
                $replay[] = $entry;
            }
            // Consecutive entries that differ only by file and handle (one
            // document's sheets) are one run; it lists file, handle, file, …
            $runs = $slugSets = array();
            foreach ($replay as $entry) {
                $entry += array(3 => '', 4 => false, 5 => array());
                $slugs = array_search($entry[5], $slugSets, true);
                if (false === $slugs) { $slugs = count($slugSets); $slugSets[] = $entry[5]; }
                $context = array($entry[1], $slugs, $entry[3], $entry[4]);
                $style = array($entry[0], substr($entry[2], strlen(self::HANDLE_PREFIX)));
                $last = array_key_last($runs);
                if (null !== $last && array_slice($runs[$last], 1) === $context) array_push($runs[$last][0], ...$style);
                else $runs[] = array($style, ...$context);
            }
            // The enqueue's version is the whole content hash: editor evidence
            // identifies each generated sheet by that hash in its URL.
            $capturedBase = in_array(true, array_column($files, 'captured_base'), true);
            $files = array_map(static fn(array $file): array => array($file['target_path'], $file['content_hash'], ($file['author_css'] ? 1 : 0) | ($file['editor_only'] ? 2 : 0) | ($file['captured_base'] ? 4 : 0)), $files);
            // Read only where the editor asks for a document's styles.
            $lines[] = '$blocks_engine_presentation_styles = static function (): array {';
            $lines[] = BootstrapData::table('blocks_engine_presentation_scopes', $scopes);
            $lines[] = '$blocks_engine_presentation_files = ' . BootstrapData::literal($files) . ';';
            $lines[] = '$blocks_engine_presentation_slugs = ' . BootstrapData::literal($slugSets) . ';';
            $lines[] = '$blocks_engine_presentation_replay = ' . BootstrapData::literal($runs) . ';';
            $lines[] = '$blocks_engine_presentation_sequence = array();';
            $lines[] = 'foreach ( $blocks_engine_presentation_replay as $entry ) foreach ( array_chunk( $entry[0], 2 ) as $style ) foreach ( (array) $entry[1] as $scope ) {';
            $lines[] = "    \$blocks_engine_presentation_sequence[] = array( 'target_path' => \$blocks_engine_presentation_files[ \$style[0] ][0], 'content_hash' => \$blocks_engine_presentation_files[ \$style[0] ][1], 'author_css' => (bool) ( \$blocks_engine_presentation_files[ \$style[0] ][2] & 1 ), 'editor_only' => (bool) ( \$blocks_engine_presentation_files[ \$style[0] ][2] & 2 )" . ($capturedBase ? ", 'captured_base' => (bool) ( \$blocks_engine_presentation_files[ \$style[0] ][2] & 4 )" : '') . ", 'scopes' => array( \$blocks_engine_presentation_scopes[ \$scope ] ), 'handle' => '" . self::HANDLE_PREFIX . "' . \$style[1], 'media' => \$entry[3], 'fallback' => \$entry[4], 'template_part_slugs' => \$blocks_engine_presentation_slugs[ \$entry[2] ] );";
            $lines[] = '}';
            $lines[] = 'return $blocks_engine_presentation_sequence;';
            $lines[] = '};';
            $lines[] = "\$blocks_engine_presentation_matches = static function ( array \$style, ?WP_Post \$post, bool \$site_editor, string \$donor = '' ): bool {";
            if ($capturedBase && array() !== $donors) $lines[] = "    if ( '' !== \$donor && \$style['captured_base'] ) return false;";
            $lines[] = "    \$matches = \$site_editor; if ( ! \$matches && \$post instanceof WP_Post ) foreach ( \$style['scopes'] as \$scope ) {";
            $lines[] = "        if ( 'wp_template_part' === \$post->post_type && in_array( basename( (string) \$post->post_name ), \$style['template_part_slugs'], true ) ) { \$matches = true; break; }";
            $lines[] = "        if ( 'global' === \$scope['kind'] ) { \$matches = true; break; }";
            if (array() !== $donors) $lines[] = "        if ( '' !== \$donor && \$donor === ( \$scope['reconciliation_identity'] ?? '' ) ) { \$matches = true; break; }";
            $lines[] = "        if ( 'post_template' === \$scope['kind'] && 'post' === \$post->post_type && ( 'single' === \$scope['template'] ? '' === get_page_template_slug( \$post->ID ) : \$scope['template'] === get_page_template_slug( \$post->ID ) ) ) { \$matches = true; break; }";
            if (in_array('post', array_column($scopes, 'kind'), true)) {
                $lines[] = "        if ( 'post' === \$scope['kind'] && 'post' === \$post->post_type && \$scope['reconciliation_identity'] === get_post_meta( \$post->ID, '_blocks_engine_reconciliation_identity', true ) ) { \$matches = true; break; }";
            }
            // The front page's path is empty, and so is the URI of a page that
            // was never saved: only page_on_front names the front page.
            $lines[] = "        if ( 'page' === \$scope['kind'] ) { \$identity = get_post_meta( \$post->ID, '_blocks_engine_reconciliation_identity', true ); if ( '' !== \$identity ? \$scope['reconciliation_identity'] === \$identity : 'page' === \$post->post_type && ( ( \$scope['front_page'] && (int) get_option( 'page_on_front' ) === (int) \$post->ID ) || ( '' !== \$scope['route_path'] && \$scope['route_path'] === trim( get_page_uri( \$post ), '/' ) ) ) ) { \$matches = true; break; } }";
            $lines[] = "    }";
            $lines[] = "    return \$matches;";
            $lines[] = "};";
            // Core collects the editor canvas iframe's stylesheets by firing
            // enqueue_block_assets with should_load_block_editor_scripts_and_styles
            // forced false (_wp_get_iframed_editor_assets()); the iframe then
            // loads them by URL. Authored CSS, the source's base text and
            // editor-only CSS are enqueued only on that pass, so they never
            // style the outer admin document and are never inlined into the
            // editor settings payload.
            $lines[] = "add_action( 'enqueue_block_assets', static function () use ( \$blocks_engine_presentation_styles, \$blocks_engine_presentation_matches" . (array() === $leads ? '' : ', $blocks_engine_enqueue_style') . " ): void {";
            $lines[] = "    \$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null; \$site_editor = \$screen instanceof WP_Screen && 'site-editor' === \$screen->base; if ( ! \$site_editor && ( ! \$screen instanceof WP_Screen || ! in_array( \$screen->base, array( 'post', 'post-new' ), true ) ) ) return; \$post = \$GLOBALS['post'] ?? null;";
            $lines[] = '    $blocks_engine_presentation_sequence = $blocks_engine_presentation_styles();';
            $lines[] = "    \$canvas = ! wp_should_load_block_editor_scripts_and_styles();";
            // One document's canvas replays its ordered instances. The site
            // editor and shared template parts span routes, so they load each
            // resource/condition once instead of once per source document. Like
            // the front end, global resources outside a route's sequence (a
            // post no source document owns) load from their fallback entry.
            $lines[] = "    \$route_canvas = ! \$site_editor && \$post instanceof WP_Post && 'wp_template_part' !== \$post->post_type; \$loaded = array(); \$routed = false; \$donor = '';";
            // A new entry replays the donor sequence its front end loads.
            if (array() !== $donors) $lines[] = "    if ( \$route_canvas ) \$donor = blocks_engine_presentation_donor( (int) \$post->ID );";
            $lines[] = "    if ( \$route_canvas ) foreach ( \$blocks_engine_presentation_sequence as \$style ) if ( empty( \$style['fallback'] ) && 'global' !== \$style['scopes'][0]['kind'] && \$blocks_engine_presentation_matches( \$style, \$post, false, \$donor ) ) { \$routed = true; break; }";
            $lines[] = "    foreach ( \$blocks_engine_presentation_sequence as \$style ) if ( ( empty( \$style['fallback'] ) || ( \$route_canvas && ! \$routed ) ) && ( \$canvas || ( empty( \$style['author_css'] ) && empty( \$style['editor_only'] ) ) ) && \$blocks_engine_presentation_matches( \$style, \$post instanceof WP_Post ? \$post : null, \$site_editor, \$donor ) ) {";
            $lines[] = "        \$resource = \$style['target_path'] . \"\\0\" . ( \$style['media'] ?? 'all' ); if ( ! \$route_canvas && isset( \$loaded[ \$resource ] ) ) continue; \$loaded[ \$resource ] = true;";
            $lines[] = '        ' . (array() === $leads ? "wp_enqueue_style( 'blocks-engine-editor-' . \$style['handle'], get_theme_file_uri( \$style['target_path'] ), array()" : "\$blocks_engine_enqueue_style( 'blocks-engine-editor-' . \$style['handle'], \$style['target_path']") . ", \$style['content_hash'], \$style['media'] ?? 'all' );";
            $lines[] = "    }";
            $lines[] = "} );";
        }
        // Keep the source landmark intact. The marked Core transport contributes
        // no layout box on the frontend; the editor retains its selection box.
        // Synthetic landmarks likewise must not replace source flex/grid items.
        // Authored landmark boxes remain intact.
        self::serve($lines, $served, $units, 'editor_stylesheets');
        if (array() !== $parts) {
            $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_style( 'blocks-engine-shell-transport', false, array(), null ); wp_enqueue_style( 'blocks-engine-shell-transport' ); wp_add_inline_style( 'blocks-engine-shell-transport', " . var_export(self::FRONTEND_SHELL_TRANSPORT_CSS . (self::markupContains($pages, WholePageWrappers::MARKER) ? WholePageWrappers::FRONTEND_CSS : ''), true) . " ); } );";
        }
        // Decorative boxes, and chrome the source styles through its frame,
        // must remain direct DOM children of that frame: display:contents
        // alone cannot preserve child or sibling selectors.
        $unwrapped = array_column(array_filter($parts, static fn(array $part): bool => !empty($part['placement']['unwrap_frontend'])), 'slug');
        $framed = array_values(array_diff(FrameChildParts::slugs($assets, $parts, $documents), $unwrapped));
        array_push($unwrapped, ...$framed);
        if (array() !== $unwrapped) {
            $slugs = var_export($unwrapped, true);
            $lines[] = "add_filter( 'render_block_core/template-part', static function ( string \$content, array \$block ): string {";
            $lines[] = "    \$attrs = \$block['attrs'] ?? array();";
            $lines[] = "    if ( ! is_array( \$attrs ) || ! in_array( \$attrs['slug'] ?? '', {$slugs}, true ) || 'blocks-engine-shell-transport' !== ( \$attrs['className'] ?? '' ) || 'div' !== ( \$attrs['tagName'] ?? '' ) ) return \$content;";
            $lines[] = "    if ( isset( \$attrs['theme'] ) && get_stylesheet() !== \$attrs['theme'] ) return \$content;";
            if (array() === $framed) {
                $lines[] = '    return preg_match( \'~^<div\\s[^>]*>(.*)</div>\\s*$~sD\', $content, $match ) ? $match[1] : $content;';
            } else {
                // An added landmark element is a wrapper too. The source's own
                // box takes over its role.
                $lines[] = '    if ( ! preg_match( \'~^<div\\s[^>]*>(.*)</div>\\s*$~sD\', $content, $match ) ) return $content;';
                $lines[] = '    if ( ! preg_match( \'~^\\s*<(header|footer)\\s[^>]*\\bblocks-engine-shell-landmark\\b[^>]*>(.*)</\\1>\\s*$~sD\', $match[1], $landmark ) ) return $match[1];';
                $lines[] = '    return preg_replace( \'~^\s*<div\b(?![^>]*\srole=)~\', \'$0 role="\' . ( \'header\' === $landmark[1] ? \'banner\' : \'contentinfo\' ) . \'"\', $landmark[2], 1 );';
            }
            $lines[] = "}, 10, 2 );";
        }
        // A capture scopes a part's rules to the device document around it,
        // which the theme's templates render. A template the theme did not
        // write (a plugin's, or one made in the Site Editor) has no such
        // document, so one goes around the whole template: the capture's
        // device script finds it there and gives it the device's classes.
        $devices = self::partDevices($templates, array_merge($templates, $parts, $pages));
        if (array() !== $devices) {
            $attribute = EngineMarker::DEVICE_SCOPE_ATTRIBUTE;
            $document = CaptureEvidence::DEVICE_DOCUMENT;
            $lines[] = "add_filter( 'template_include', static function ( \$template ) {";
            $lines[] = '    global $_wp_current_template_content;';
            $lines[] = '    $content = $_wp_current_template_content; $devices = ' . BootstrapData::literal($devices) . '; $found = array();';
            $lines[] = "    if ( ! is_string( \$content ) || str_contains( \$content, '{$attribute}' ) || str_contains( \$content, '{$document}' ) ) return \$template;";
            $lines[] = "    preg_match_all( '/<!--\s+wp:template-part\s+(\{.*?\})\s+\/-->/s', \$content, \$references );";
            $lines[] = '    foreach ( $references[1] as $json ) {';
            $lines[] = '        $attrs = json_decode( $json, true ); $slug = $attrs[\'slug\'] ?? null;';
            $lines[] = "        if ( is_string( \$slug ) && isset( \$devices[ \$slug ] ) && get_stylesheet() === ( \$attrs['theme'] ?? get_stylesheet() ) ) \$found[ \$devices[ \$slug ] ] = true;";
            $lines[] = '    }';
            $lines[] = "    if ( 1 === count( \$found ) ) \$_wp_current_template_content = sprintf( '<div class=\"blocks-engine-shell-transport\" {$attribute}=\"%1\$s\" {$document}=\"%1\$s\">', key( \$found ) ) . \$content . '</div>';";
            $lines[] = '    return $template;';
            $lines[] = '}, 20 );';
        }
        // A page's layout frame sits in its template around post-content. Core's
        // post-content element would be an extra box in that layout, so the
        // marked block renders only its content.
        self::serve($lines, $served, $units, 'template_parts');
        if (ThemeTemplates::frameContent($templates)) {
            $lines[] = strtr(<<<'PHP'
add_filter( 'render_block_core/post-content', static function ( string $content, array $block ): string {
    if ( ! in_array( '__FRAME_CONTENT__', preg_split( '/\s+/', (string) ( $block['attrs']['className'] ?? '' ) ), true ) || ! preg_match( '/^<([a-z][a-z0-9-]*)\b[^>]*>(.*)<\/\1>\s*$/s', $content, $match ) ) return $content;
    $body = $match[2];
    $suffix = $block['attrs']['metadata']['__SLOT_ID_SUFFIX__'] ?? '';
    if ( ! is_string( $suffix ) || ! preg_match( '/^__VARIANT_PREFIX__[a-z][a-z0-9_-]{0,63}$/D', $suffix ) ) return $body;
    // Keep authored hrefs and responsive-fragment keys shared between copies.
    $tags = new WP_HTML_Tag_Processor( $body );
    while ( $tags->next_tag() ) {
        $id = $tags->get_attribute( 'id' );
        if ( is_string( $id ) && '' !== $id && ! str_ends_with( $id, $suffix ) ) $tags->set_attribute( 'id', $id . $suffix );
    }
    return $tags->get_updated_html();
}, 10, 2 );
PHP, array(
                '__FRAME_CONTENT__' => WordPressSitePlan::FRAME_CONTENT_CLASS,
                '__SLOT_ID_SUFFIX__' => PostDeviceDocuments::SLOT_ID_SUFFIX,
                '__VARIANT_PREFIX__' => preg_quote(CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX, '/'),
            ));
        }
        // Captured pages share page.html with their content-owned layout. A page
        // authored after the import, carrying no captured identity and no
        // assigned template, renders through the new-page template instead;
        // page-<slug> and page-<id> templates still outrank it. A captured page
        // whose identity was not kept is still known by its captured route.
        // A post authored after the import renders through that template where
        // single.html sits, unless captured posts gave that one a layout;
        // single-<type> templates still outrank it.
        if (in_array(ThemeTemplates::AUTHORED_PAGE, array_column($templates, 'slug'), true)) {
            $captured = array('page' => array(), 'post' => array());
            foreach ($pages as $page) if (isset($captured[$page['post_type'] ?? 'page'], $page['route']['path'])) $captured[$page['post_type'] ?? 'page'][trim((string) $page['route']['path'], '/')] = true;
            $lines[] = strtr(<<<'PHP'
$blocks_engine_new_entry = static fn( int $id, bool $captured ): bool => ! $captured && '' === get_page_template_slug( $id ) && '' === (string) get_post_meta( $id, '_blocks_engine_reconciliation_identity', true );
$blocks_engine_new_entry_template = static function ( array $templates, string $generic, callable $is_new ): array {
    $id = get_queried_object_id();
    $suffix = $id ? '.php' : '';
    $position = array_search( $generic . $suffix, $templates, true );
    if ( false === $position ) return $templates;
    $ids = array( $id );
    if ( ! $id ) {
        // The editor names the template it wants: page[-<slug>] or
        // single-<type>[-<slug>], without a slug before the first save.
        $base = 'page' === $generic ? $generic : ( $templates[ $position - 1 ] ?? '' );
        if ( '' === $base ) return $templates;
        $name = substr( $templates[0], strlen( $base ) + 1 );
        $ids = '' === $name ? array() : get_posts( array( 'name' => $name, 'post_type' => 'page' === $generic ? $generic : substr( $base, strlen( 'single-' ) ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) );
    }
    foreach ( $ids as $id ) if ( ! $is_new( $id ) ) return $templates;
    array_splice( $templates, $position, 0, array( '__TEMPLATE__' . $suffix ) );
    return $templates;
};
add_filter( 'page_template_hierarchy', static fn( array $templates ): array => $blocks_engine_new_entry_template( $templates, 'page', static fn( int $id ): bool => $blocks_engine_new_entry( $id, isset( __PAGES__[ trim( (string) get_page_uri( $id ), '/' ) ] ) ) ) );
PHP, array('__TEMPLATE__' => ThemeTemplates::AUTHORED_PAGE, '__PAGES__' => BootstrapData::literal($captured['page'])));
            // The editor shows a post without its template, so without the
            // column's gutters and box. A new one opens inside its template.
            if (ThemeTemplates::authoredPageServesPosts($templates)) $lines[] = strtr(<<<'PHP'
$blocks_engine_new_post = static fn( int $id ): bool => $blocks_engine_new_entry( $id, __CAPTURED__ );
add_filter( 'single_template_hierarchy', static fn( array $templates ): array => $blocks_engine_new_entry_template( $templates, 'single', $blocks_engine_new_post ) );
add_filter( 'block_editor_settings_all', static function ( array $settings, $context ) use ( $blocks_engine_new_post ): array {
    if ( 'post' === ( $context->post->post_type ?? '' ) && $blocks_engine_new_post( (int) $context->post->ID ) ) $settings['defaultRenderingMode'] = 'template-locked';
    return $settings;
}, 10, 2 );
PHP, array('__CAPTURED__' => array() === $captured['post'] ? 'false' : 'isset( ' . BootstrapData::literal($captured['post']) . "[ trim( (string) wp_parse_url( (string) get_permalink( \$id ), PHP_URL_PATH ), '/' ) ] )"));
        }
        if (self::markupContains($templates, AuthoredPostColumn::MARKER)) $lines[] = AuthoredPostColumn::bootstrap($pages);
        if (array() !== $postDateMonths && self::markupContains($documents, '<!-- wp:post-date ')) $lines[] = PostDateMonths::bootstrap($postDateMonths);
        $dateHierarchy = DateArchives::templateHierarchy($templates);
        if ('' !== $dateHierarchy) $lines[] = $dateHierarchy;
        $archivePageSizes = ArchivePageSizes::bootstrap($templates);
        if ('' !== $archivePageSizes) $lines[] = $archivePageSizes;
        // Route-owned single chrome fills slots in the shared template frame.
        if (self::markupContains($templates, 'blocksEngineSingleChrome')) $lines[] = EntryContentTemplates::bootstrap();
        if (self::markupContains($documents, SelfExcludingChrome::MARKER)) $lines[] = SelfExcludingChrome::bootstrap();
        if (self::markupContains(array_merge($templates, $parts), FeaturedBackground::MARKER)) $lines[] = FeaturedBackground::bootstrap();
        self::serve($lines, $served, $units, 'template_frame');
        if (self::markupContains($documentsWithMenus, 'data-blocks-engine-route-state')) {
            $lines[] = NavigationAnchorRuntime::retainedLabelSource();
        }
        self::serve($lines, $served, $units, 'navigation_route_state');
        if (self::markupContains($documents, 'blocksEngineWordmark')) {
            // Resolve before Core renders site-title, retaining one editable part
            // and Core's live site name/home URL rather than rewriting saved HTML.
            $lines[] = "add_filter( 'render_block_data', static function ( array \$block ): array {";
            $lines[] = "    if ( 'core/site-title' === ( \$block['blockName'] ?? null ) && ! empty( \$block['attrs']['metadata']['blocksEngineWordmark'] ) ) \$block['attrs']['level'] = ! empty( \$block['attrs']['metadata']['blocksEngineWordmarkHeading'] ) && is_front_page() ? 1 : 0;";
            $lines[] = "    return \$block;";
            $lines[] = "}, 10, 1 );";
        }
        self::serve($lines, $served, $units, 'wordmark');
        if (self::markupContains($documents, 'blocksEngineNavigationContainer')) {
            $lines[] = NavigationContainerRuntime::source();
        }
        self::serve($lines, $served, $units, 'navigation_container');
        if (self::markupContains($documents, NavigationOverlaySubmenuRuntime::MARKER)) {
            $lines[] = NavigationOverlaySubmenuRuntime::source();
        }
        self::serve($lines, $served, $units, 'navigation_overlay_submenus');
        if (self::markupContains($documentsWithMenus, 'blocks-engine-navigation-space-after')) {
            $lines[] = NavigationItemWhitespaceRuntime::source();
        }
        self::serve($lines, $served, $units, 'navigation_item_whitespace');
        $navigationBlocks = array();
        if (self::markupContains($documents, 'blocksEngineNavigationOpener')) {
            $lines[] = NavigationOpenerRuntime::source();
            if (self::markupContains($documents, '"capturedArtwork":')) {
                $lines[] = NavigationOpenerRuntime::capturedArtworkSource();
            }
        }
        self::serve($lines, $served, $units, 'navigation_opener');
        if (self::markupContains($documents, 'blocksEngineNavigationScrollControls')) {
            $lines[] = NavigationScrollControlsRuntime::source();
        }
        self::serve($lines, $served, $units, 'navigation_scroll_controls');
        foreach ($documentsWithMenus as $document) {
            $markup = (string) ($document['canonical_block_markup'] ?? $document['block_markup'] ?? '');
            // Require the navigation container alongside a link, not merely the
            // link comment text, so the filter is only emitted where core/navigation
            // actually renders a native navigation item: bare block-name
            // substrings can appear in unrelated JSON/attribute contexts that never
            // reach the core navigation renderers. Entity inner markup is
            // the link list for a referencing navigation block. Each item
            // renderer is filtered only when its own item block is present.
            if (!str_contains($markup, 'wp:navigation ') && !isset($document['token'])) continue;
            foreach (array('navigation-link', 'navigation-submenu') as $navigationBlock) if (str_contains($markup, 'wp:' . $navigationBlock)) $navigationBlocks[$navigationBlock] = true;
        }
        $fragmentEntries = self::markupContains($documentsWithMenus, 'blocksEngineCurrentFragmentEntry');
        if (array() !== $navigationBlocks) {
            // Core's navigation-link and navigation-submenu renderers only add
            // aria-current="page" when their own
            // id/kind match the queried object, which never happens for the "custom"
            // kind links this engine emits. When navigation is inlined per page, the
            // current item is already marked with the blocks-engine-current-navigation-item
            // class (a respected className block support). That marker cannot work once
            // navigation is hoisted into a shared template part, because one rendered
            // part serves every route, so also recover aria-current by comparing the
            // link's own canonical route URL against the page currently being served.
            // Either signal recovers the semantic and the source's/engine's own
            // [aria-current] styling hook at render time.
            // Both native item blocks use the same URL resolution. A submenu's
            // descendants can already be current; inspect only its own first anchor.
            // Where the source marked an item current on routes its URL does not
            // name (a URL-less dropdown parent), the item records those source
            // documents and that evidence decides; URL matching is the fallback.
            $currentSourceRoutes = self::navigationCurrentSourceRoutes($documentsWithMenus, $pages);
            $servedRoute = self::servedRouteExpression($pages);
            foreach (array_keys(array_intersect_key(array('navigation-link' => true, 'navigation-submenu' => true), $navigationBlocks)) as $navigationBlock) {
            $lines[] = "add_filter( 'render_block_core/{$navigationBlock}', static function ( string \$content, array \$block ): string {";
            $lines[] = "    if ( ! preg_match( '/<(a|button)\\b[^>]*\\bclass=\"[^\"]*\\bwp-block-navigation-item__content\\b[^>]*>/', \$content, \$anchor ) || str_contains( \$anchor[0], 'aria-current' ) ) return \$content;";
            if ($fragmentEntries) {
                // The projected current-item selectors use Core's page token.
                $lines[] = "    if ( true === ( \$block['attrs']['metadata']['blocksEngineCurrentFragmentEntry'] ?? false ) && 'a' === \$anchor[1] ) return preg_replace( '/(<a\\b[^>]*\\bclass=\"[^\"]*\\bwp-block-navigation-item__content\\b[^\"]*\")/', '\$1 aria-current=\"page\"', \$content, 1 ) ?? \$content;";
            }
            $lines[] = "    \$current = str_contains( (string) ( \$block['attrs']['className'] ?? '' ), 'blocks-engine-current-navigation-item' );";
            $lines[] = "    \$sources = \$block['attrs']['metadata']['blocksEngineCurrentSources'] ?? null;";
            $lines[] = "    \$url = is_string( \$block['attrs']['url'] ?? null ) ? trim( (string) \$block['attrs']['url'] ) : '';";
            $lines[] = "    if ( ! \$current && ( is_array( \$sources ) || ( '' !== \$url && '/' === \$url[0] && ( 1 === strlen( \$url ) || '/' !== \$url[1] ) && ! str_contains( \$url, '#' ) ) ) ) {";
            $lines[] = "        \$document = " . self::DOCUMENT_ID_EXPRESSION . ";";
            $lines[] = "        \$served = {$servedRoute};";
            $lines[] = "        \$served = apply_filters( 'blocks_engine_served_route', \$served, \$document );";
            $lines[] = "        \$routes = array( " . implode(', ', array_map(static fn(string $source, string $route): string => var_export($source, true) . ' => ' . var_export($route, true), array_keys($currentSourceRoutes), $currentSourceRoutes)) . " );";
            // A link to the served document's own permalink is current, as core
            // marks a post-type link by ID; the served route may name the source
            // route instead (an imported product), which the URL no longer carries.
            // The query counts too: a plain permalink (/?page_id=7) is not '/'.
            $lines[] = "        \$path = '/' . trim( (string) parse_url( \$url, PHP_URL_PATH ), '/' );";
            $lines[] = "        \$current = is_array( \$sources ) ? null !== \$served && in_array( \$served, array_map( static fn ( \$source ) => is_string( \$source ) ? ( \$routes[ \$source ] ?? null ) : null, \$sources ), true ) : ( null !== \$served && \$path === \$served ) || ( 0 !== \$document && \$path === '/' . trim( (string) parse_url( \$permalink = (string) get_permalink( \$document ), PHP_URL_PATH ), '/' ) && (string) parse_url( \$url, PHP_URL_QUERY ) === (string) parse_url( \$permalink, PHP_URL_QUERY ) );";
            $lines[] = "    }";
            if ('navigation-submenu' === $navigationBlock) {
                // A section parent is current while its submenu displays the
                // served item; an item the submenu keeps hidden is shown elsewhere.
                $lines[] = '    $section = false;';
                $lines[] = '    if ( ! $current && ! empty( $block[\'attrs\'][\'metadata\'][\'blocksEngineCurrentSection\'] ) && false !== ( $menu = strpos( $content, \'<ul\' ) ) && preg_match_all( \'/<li\\b([^>]*)>(?:(?!<li\\b).)*?<a\\b[^>]*\\baria-current="page"/s\', substr( $content, $menu ), $items ) ) {';
                $lines[] = '        foreach ( $items[1] as $item ) $current = $section = $current || ! preg_match( \'/\\bstyle="[^"]*\\bdisplay\\s*:\\s*none\\b/i\', $item );';
                $lines[] = '    }';
            }
            $lines[] = "    if ( ! \$current ) return \$content;";
            if ('navigation-submenu' === $navigationBlock) {
                // Only the outer item is current, never a descendant or ancestor.
                $lines[] = "    \$content = preg_replace_callback( '/^<li\\b[^>]*\\bclass=\"([^\"]*)\"/', static function ( array \$match ): string { return in_array( 'current-menu-item', preg_split( '/\\s+/', \$match[1] ), true ) ? \$match[0] : substr( \$match[0], 0, -1 ) . ' current-menu-item\"'; }, \$content, 1 ) ?? \$content;";
                // A section parent is current, but its link does not name the page.
                $lines[] = "    if ( \$section || 'a' !== \$anchor[1] || '' === \$url || '#' === \$url[0] ) return \$content;";
            }
            $lines[] = "    return preg_replace( '/(<a\\b[^>]*\\bclass=\"[^\"]*\\bwp-block-navigation-item__content\\b[^\"]*\")/', '\$1 aria-current=\"page\"', \$content, 1 ) ?? \$content;";
            $lines[] = "}, 10, 2 );";
            self::serve($lines, $served, $units, 'navigation-link' === $navigationBlock ? 'navigation_links' : 'navigation_submenus');
            }
            // Resolve ancestry only after every item has had its exact/source
            // evidence pass. At the container boundary we can choose one longest
            // segment prefix, independent of item render order or submenu depth.
            $lines[] = "add_filter( 'render_block_core/navigation', static function ( string \$content ): string {";
            $lines[] = "    if ( preg_match( '/\\baria-current=[\"\\\x27]page[\"\\\x27]|\\bcurrent-menu-item\\b|\\bblocks-engine-current-navigation-item\\b/', \$content ) ) return \$content;";
            $lines[] = "    \$document = " . self::DOCUMENT_ID_EXPRESSION . ";";
            $lines[] = "    \$served = {$servedRoute};";
            $lines[] = "    \$served = apply_filters( 'blocks_engine_served_route', \$served, \$document );";
            $lines[] = "    if ( ! is_string( \$served ) || ! str_starts_with( \$served, '/' ) ) return \$content;";
            $lines[] = "    \$best = null; \$length = 0;";
            $lines[] = '    preg_match_all( \'/<li\\b[^>]*>(?:(?!<li\\b|<a\\b|<button\\b).)*<a\\b[^>]*>/s\', $content, $items, PREG_OFFSET_CAPTURE );';
            $lines[] = '    foreach ( $items[0] as $item ) {';
            $lines[] = '        if ( ! preg_match( \'/\\bhref="([^"]*)"/\', $item[0], $href ) || ! preg_match( \'/\\bclass="[^"]*\\bwp-block-navigation-item__content\\b/\', $item[0] ) ) continue;';
            $lines[] = '        $url = html_entity_decode( $href[1], ENT_QUOTES, \'UTF-8\' );';
            $lines[] = '        if ( ! str_starts_with( $url, \'/\' ) || str_starts_with( $url, \'//\' ) ) continue;';
            $lines[] = '        $path = \'/\' . trim( (string) parse_url( $url, PHP_URL_PATH ), \'/\' );';
            $lines[] = '        if ( \'/\' !== $path && strlen( $path ) > $length && str_starts_with( $served, $path . \'/\' ) ) { $best = $item; $length = strlen( $path ); }';
            $lines[] = '    }';
            $lines[] = '    if ( null === $best ) return $content;';
            $lines[] = '    $item = preg_replace( \'/<a\\b/\', \'<a aria-current="page"\', $best[0], 1 );';
            $lines[] = '    $item = preg_replace_callback( \'/^<li\\b[^>]*>/\', static function ( array $match ): string { return str_contains( $match[0], \'class="\' ) ? preg_replace( \'/class="/\', \'class="current-menu-ancestor \', $match[0], 1 ) : substr( $match[0], 0, -1 ) . \' class="current-menu-ancestor">\'; }, $item, 1 );';
            $lines[] = '    return substr_replace( $content, $item, $best[1], strlen( $best[0] ) );';
            $lines[] = "}, 10, 1 );";
            self::serve($lines, $served, $units, 'navigation_ancestors');
        }
        // Reads which items the filters above marked current.
        if (self::markupContains($documentsWithMenus, RenderMetadataVocabulary::NAVIGATION_IN_FLOW_SUBMENU)) {
            $lines[] = NavigationInFlowSubmenuRuntime::source();
        }
        self::serve($lines, $served, $units, 'navigation_in_flow_submenus');
        if (self::markupContains($documents, CaptureEvidence::VIEWPORT_ENTRANCE)) {
            // Device-scoped entrances resolve through the site's live core
            // viewport queries, so they follow block visibility breakpoints.
            $entranceScript = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\ViewportEntranceRuntime::script('__BLOCKS_ENGINE_VIEWPORT_QUERIES__');
            $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { \$queries = array(); if ( method_exists( 'WP_Theme_JSON', 'get_viewport_media_queries' ) ) { foreach ( WP_Theme_JSON::get_viewport_media_queries( wp_get_global_settings( array( 'viewport' ) ), array( 'include_desktop' => true ) ) as \$state => \$query ) { \$queries[ ltrim( \$state, '@' ) ] = preg_replace( '/^@media\\s+/', '', \$query ); } } wp_register_script( 'blocks-engine-viewport-entrances', false, array(), null, true ); wp_enqueue_script( 'blocks-engine-viewport-entrances' ); wp_add_inline_script( 'blocks-engine-viewport-entrances', str_replace( '__BLOCKS_ENGINE_VIEWPORT_QUERIES__', (string) wp_json_encode( (object) \$queries ), " . var_export($entranceScript, true) . " ) ); } );";
        }
        self::serve($lines, $served, $units, 'viewport_entrances');
        if (self::markupContains($documents, CaptureEvidence::TRANSFORM_TOGGLE_TRIGGER)) {
            $toggleScript = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\TransformToggleRuntime::script();
            $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_script( 'blocks-engine-transform-toggles', false, array(), null, true ); wp_enqueue_script( 'blocks-engine-transform-toggles' ); wp_add_inline_script( 'blocks-engine-transform-toggles', " . var_export($toggleScript, true) . " ); } );";
        }
        if (self::markupContains($documents, CaptureEvidence::FIELD_REVEAL_TRIGGER)) {
            $lines[] = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\FieldRevealRuntime::bootstrap();
        }
        if (self::markupContains($documents, \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedPanelClassProjector::ATTRIBUTE)) {
            $lines[] = PanelClassToggleRuntime::bootstrap();
        }
        self::serve($lines, $served, $units, 'transform_toggles');
        if (self::markupContains($documents, 'blocksEngineScrollState')) {
            $lines[] = ScrollStateRuntime::bootstrap();
        }
        self::serve($lines, $served, $units, 'scroll_state');
        if (self::markupContains($documents, 'blocksEngineChoiceGroup')) {
            $lines[] = CapturedChoiceGroupRuntime::bootstrap();
            if (self::markupContains($documents, CapturedChoiceGroupProjector::RESTS_HIDDEN_CLASS)) $lines[] = CapturedChoiceGroupRuntime::restingHidden();
        }
        self::serve($lines, $served, $units, 'choice_groups');
        if (self::markupContains($documents, 'blocksEngineDialog')) {
            $lines[] = CapturedDialogRuntime::bootstrap();
        }
        self::serve($lines, $served, $units, 'dialogs');
        if (self::markupContains($documents, CaptureEvidence::RESPONSIVE_FRAGMENT)) {
            $fragmentScript = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\ResponsiveFragmentRuntime::script();
            $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_script( 'blocks-engine-responsive-fragments', false, array(), null, true ); wp_enqueue_script( 'blocks-engine-responsive-fragments' ); wp_add_inline_script( 'blocks-engine-responsive-fragments', " . var_export($fragmentScript, true) . " ); } );";
        }
        self::serve($lines, $served, $units, 'responsive_fragments');
        if (self::markupContains($documents, 'blocks-engine-navigation-header-offset')) {
            $headerOffsetScript = NavigationHeaderOffsetRuntime::script();
            $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_script( 'blocks-engine-navigation-header-offset', false, array(), null, true ); wp_enqueue_script( 'blocks-engine-navigation-header-offset' ); wp_add_inline_script( 'blocks-engine-navigation-header-offset', " . var_export($headerOffsetScript, true) . " ); } );";
        }
        self::serve($lines, $served, $units, 'navigation_header_offset');
        if (self::markupContains($documentsWithMenus, 'blocksEngineSelect')) {
            $lines[] = NativeSelectRuntime::source($documentsWithMenus);
            // Registered here; the control that carries captured state enqueues it.
            $selectStateScript = \Automattic\BlocksEngine\PhpTransformer\WordPress\AuthoredControlStateScript::viewScript();
            $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_script( 'blocks-engine-select-state', false, array(), null, true ); wp_add_inline_script( 'blocks-engine-select-state', " . var_export($selectStateScript, true) . " ); } );";
            $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_style( 'blocks-engine-select-wrapper', false ); wp_enqueue_style( 'blocks-engine-select-wrapper' ); wp_add_inline_style( 'blocks-engine-select-wrapper', '.wp-block-group.blocks-engine-authored-select-wrapper{display:contents}' ); } );";
        }
        self::serve($lines, $served, $units, 'native_select');
        if (self::markupContains($documentsWithMenus, 'blocksEngineTextarea')) {
            $lines[] = NativeTextareaRuntime::source($documentsWithMenus);
            if (!self::markupContains($documentsWithMenus, 'blocksEngineSelect')) {
                $textareaStateScript = \Automattic\BlocksEngine\PhpTransformer\WordPress\AuthoredControlStateScript::viewScript();
                $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_script( 'blocks-engine-select-state', false, array(), null, true ); wp_add_inline_script( 'blocks-engine-select-state', " . var_export($textareaStateScript, true) . " ); } );";
            }
        }
        self::serve($lines, $served, $units, 'native_textarea');
        if (self::markupContains($documentsWithMenus, 'blocksEngineInput')) {
            $lines[] = NativeInputRuntime::source($documentsWithMenus);
        }
        self::serve($lines, $served, $units, 'native_input');
        $breadcrumbLabels = BreadcrumbLabelRuntime::labels($documents, $pages);
        $breadcrumbPostTrails = BreadcrumbLabelRuntime::postTrails($pages);
        $commerceBreadcrumbTrails = BreadcrumbLabelRuntime::commerceTrails($pages);
        if ($breadcrumbLabels || $breadcrumbPostTrails || $commerceBreadcrumbTrails) $lines[] = BreadcrumbLabelRuntime::source($breadcrumbLabels, $breadcrumbPostTrails, $commerceBreadcrumbTrails);
        self::serve($lines, $served, $units, 'breadcrumb_labels');
        $documentsWithForms = array_merge($documentsWithMenus, self::fallbackDocuments($fallbacks));
        if (self::markupContains($documentsWithForms, 'blocksEngineRuntimeAttributes') || self::markupContains($documentsWithMenus, 'blocksEngineControlBox') || self::markupContains($documentsWithMenus, RenderMetadataVocabulary::LABEL_FOR) || self::markupContains($documentsWithMenus, RenderMetadataVocabulary::TAB_ATTRIBUTES)) {
            $lines[] = RuntimeAttributesRuntime::source();
        }
        // A copy button is core/button metadata the theme publishes as runtime attributes.
        if (self::markupContains($documents, RenderMetadataVocabulary::COPY_TO_CLIPBOARD)) {
            $lines[] = CopyToClipboardRuntime::bootstrap();
        } elseif (self::markupContains($documentsWithMenus, '"data-blocks-engine-button-action":"play-media"')) {
            $lines[] = CopyToClipboardRuntime::assets();
        }
        self::serve($lines, $served, $units, 'runtime_attributes');
        if (self::markupContains($documents, RenderMetadataVocabulary::COMMENT_REPLY_TITLE)) {
            $lines[] = CommentReplyTitleRuntime::source();
        }
        if (self::markupContains($documents, RenderMetadataVocabulary::COMMENT_AREA)) {
            $lines[] = CommentAreaRuntime::bootstrap();
        }
        self::serve($lines, $served, $units, 'comment_reply_title');
        foreach (array_merge(EditorRestingStateRuntime::MARKERS, ($fragmentEntries || self::stylesCurrentItem($css)) ? EditorRestingStateRuntime::MENU_ITEM_MARKERS : array()) as $marker) {
            if (!self::markupContains($documentsWithForms, $marker)) continue;
            $lines[] = EditorRestingStateRuntime::source($fragmentEntries);
            break;
        }
        self::serve($lines, $served, $units, 'editor_resting_state');
        if (self::markupContains($documents, NavigationEntityProjection::ITEMS_KEY)) {
            $lines[] = NavigationReferenceItemsRuntime::source();
        }
        self::serve($lines, $served, $units, 'navigation_reference_items');
        if (self::markupContains($documentsWithMenus, AlternateLanguageLinks::LINKS_KEY)) {
            $lines[] = AlternateLanguageLinks::source($pages, self::servedRouteExpression($pages));
        }
        self::serve($lines, $served, $units, 'alternate_language_links');
        if (self::markupContains($documentsWithMenus, 'blocksEngineNavigationAnchor')) {
            $lines[] = NavigationAnchorRuntime::source(
                self::markupContains($documentsWithMenus, '"decorations":['),
                self::markupContains($documentsWithMenus, '"submenuIcon":')
            );
        }
        // Gutenberg pads every saved block with newlines. Imported presentation can
        // set `white-space: break-spaces` on rich text, so that padding
        // renders as blank lines once a page is saved. Drop serializer newline runs
        // at block edges and between inner blocks; text inside blocks is untouched.
        self::serve($lines, $served, $units, 'navigation_anchor');
        $lines[] = "add_filter( 'render_block_data', static function ( array \$block ): array {";
        $lines[] = "    \$content = \$block['innerContent'] ?? null; if ( ! is_array( \$content ) ) return \$block;";
        $lines[] = "    if ( null === ( \$block['blockName'] ?? null ) ) { if ( '' === trim( (string) ( \$block['innerHTML'] ?? '' ) ) ) { \$block['innerHTML'] = ''; \$block['innerContent'] = array(); } return \$block; }";
        $lines[] = "    \$last = count( \$content ) - 1;";
        $lines[] = "    foreach ( \$content as \$index => \$chunk ) {";
        $lines[] = "        if ( ! is_string( \$chunk ) ) continue;";
        $lines[] = "        if ( 0 === \$index || null === \$content[ \$index - 1 ] ) \$chunk = preg_replace( '/^\\s*\\n[ \\t\\r\\f]*/', '', \$chunk ) ?? \$chunk;";
        $lines[] = "        if ( \$last === \$index || null === \$content[ \$index + 1 ] ) \$chunk = preg_replace( '/[ \\t\\r\\f]*\\n\\s*\$/', '', \$chunk ) ?? \$chunk;";
        $lines[] = "        \$content[ \$index ] = \$chunk;";
        $lines[] = "    }";
        $lines[] = "    \$block['innerContent'] = \$content; return \$block;";
        $lines[] = "}, 10, 1 );";
        self::serve($lines, $served, $units, 'block_whitespace');
        $hasListingQuery = self::markupContains(array_merge($pages, $templates, $parts), WordPressSitePlan::LISTING_QUERY_CLASS);
        $editorCss = self::EDITOR_CORE_IMAGE_INTERACTION_CSS . self::EDITOR_POST_TITLE_INTERACTION_CSS . self::EDITOR_LINK_INTERACTION_CSS . self::EDITOR_TRANSITION_CSS;
        if (self::markupContains($documents, EngineMarker::KEPT_BUTTON_CLASS) && self::markupContains($documents, EngineMarker::CSS_OWNED_GRID_CLASS)) $editorCss .= self::EDITOR_GRID_BUTTON_CSS;
        if (self::markupContains($documents, EngineMarker::LIST_VISUAL_BOX_METADATA)) $editorCss .= self::EDITOR_LIST_VISUAL_BOX_CSS;
        if (array() !== $parts) $editorCss .= self::EDITOR_SHELL_TRANSPORT_INTERACTION_CSS;
        if (ThemeTemplates::frameContent($templates)) $editorCss .= self::EDITOR_FRAME_CONTENT_CSS;
        if (self::markupContains($documents, RenderMetadataVocabulary::COMMENT_LAUNCHER_CLASS)) $editorCss .= CommentAreaRuntime::EDITOR_CSS;
        foreach ($pages as $page) if (str_contains((string) ($page['canonical_block_markup'] ?? ''), WordPressSitePlan::SYNCED_PATTERN_TOKEN_PREFIX)) {
            $editorCss .= SyncedPatternProjection::EDITOR_CONTAINER_CSS;
            break;
        }
        if ($hasListingQuery) {
            $listingCss = self::LISTING_QUERY_CSS;
            // The summary stands for a <button>, which does not inherit its line height.
            if (self::markupContains($documents, 'blocks-engine-listing-share')) {
                $listingCss .= '.wp-block-details.blocks-engine-listing-share>summary{list-style:none}.wp-block-details.blocks-engine-listing-share>summary{line-height:normal}.wp-block-details.blocks-engine-listing-share>summary::-webkit-details-marker{display:none}';
            }
            $editorCss .= $listingCss . self::EDITOR_LISTING_QUERY_CSS;
            // Core's title sheet resets a title link's font, spacing and
            // underline at class weight, over the source's own `a` rules.
            $lines[] = "add_action( 'init', static function (): void { \$style = wp_styles()->query( 'wp-block-post-title' ); if ( \$style ) \$style->src = false; }, 20 );";
            $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_style( 'blocks-engine-listing-query', false, array(), null ); wp_enqueue_style( 'blocks-engine-listing-query' ); wp_add_inline_style( 'blocks-engine-listing-query', " . var_export($listingCss, true) . " ); } );";
        }
        if (self::markupContains($documents, WordPressSitePlan::UNCAPTURED_LISTING_CLASS)) {
            // Core uses a paragraph for the empty preview and a list for results.
            $editorCss .= self::EDITOR_UNCAPTURED_LISTING_CSS;
            $lines[] = <<<'PHP'
// The captured cards are already on the page. Only uncaptured posts belong
// in this companion loop, including in the editor's REST preview.
$blocks_engine_uncaptured_posts = static function ( array $args ): array {
    $uncaptured = array( 'key' => '_blocks_engine_reconciliation_identity', 'compare' => 'NOT EXISTS' );
    $args['meta_query'] = empty( $args['meta_query'] ) ? array( $uncaptured ) : array( 'relation' => 'AND', $args['meta_query'], $uncaptured );
    return $args;
};
add_filter( 'query_loop_block_query_vars', static function ( array $args, WP_Block $block ) use ( $blocks_engine_uncaptured_posts ): array {
    return true === ( $block->context['query']['blocksEngineUncapturedOnly'] ?? false ) ? $blocks_engine_uncaptured_posts( $args ) : $args;
}, 10, 2 );
add_filter( 'rest_post_collection_params', static function ( array $params ): array {
    $params['blocksEngineUncapturedOnly'] = array( 'type' => 'boolean' );
    return $params;
} );
add_filter( 'rest_post_query', static function ( array $args, WP_REST_Request $request ) use ( $blocks_engine_uncaptured_posts ): array {
    return true === $request->get_param( 'blocksEngineUncapturedOnly' ) ? $blocks_engine_uncaptured_posts( $args ) : $args;
}, 10, 2 );
add_filter( 'render_block_core/query', static function ( string $html, array $block ): string {
    if ( true !== ( $block['attrs']['query']['blocksEngineUncapturedOnly'] ?? false ) ) return $html;
    return preg_match( '/^\s*<div\b[^>]*>\s*<\/div>\s*$/D', $html ) ? '' : $html;
}, 10, 2 );
PHP;
        }
        if ('' !== $collectionCss) {
            $editorCss .= $collectionCss;
            $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_style( 'blocks-engine-collection-transport', false, array(), null ); wp_enqueue_style( 'blocks-engine-collection-transport' ); wp_add_inline_style( 'blocks-engine-collection-transport', " . var_export($collectionCss, true) . " ); } );";
        }
        self::serve($lines, $served, $units, 'listing_query');
        if (self::markupContains(array_merge($pages, $templates, $parts), IntrinsicFeaturedImage::CLASS_NAME)) {
            $editorCss .= IntrinsicFeaturedImage::CSS;
            $lines[] = IntrinsicFeaturedImage::RENDERER;
            $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { wp_register_style( 'blocks-engine-intrinsic-featured-image', false, array(), null ); wp_enqueue_style( 'blocks-engine-intrinsic-featured-image' ); wp_add_inline_style( 'blocks-engine-intrinsic-featured-image', " . var_export(IntrinsicFeaturedImage::CSS, true) . " ); } );";
        }
        self::serve($lines, $served, $units, 'intrinsic_featured_image');
        $lines[] = "add_filter( 'block_editor_settings_all', static function ( array \$settings ): array { \$settings['styles'][] = array( 'css' => " . var_export($editorCss, true) . ", '__unstableType' => 'theme' ); return \$settings; }, 20 );";
        if (array() !== $parts) $lines[] = EditorShellTransportRuntime::source();
        self::serve($lines, $served, $units, 'editor_interaction');
        foreach ($scripts as $script) {
            $handle = 'blocks-engine-script-' . substr(hash('sha256', $script['identity']), 0, 12);
            foreach ($script['scopes'] as $scope) {
                $condition = self::bootstrapScopeCondition($scope);
                $lines[] = "add_action( 'wp_enqueue_scripts', static function (): void { if ( {$condition} ) wp_enqueue_script( " . var_export($handle, true) . " ); }, " . (10 + $scope['order']) . " );";
            }
        }
        self::serve($lines, $served, $units, 'scripts');
        if (array() !== $attributes) {
            $lines[] = "add_filter( 'script_loader_tag', static function ( string \$tag, string \$handle ): string {";
            $lines[] = '    $attributes = ' . var_export($attributes, true) . ';';
            $lines[] = "    if ( ! isset( \$attributes[\$handle] ) ) return \$tag;";
            $lines[] = "    \$rendered = ''; foreach ( \$attributes[\$handle] as \$name => \$value ) \$rendered .= true === \$value ? ' ' . \$name : ' ' . \$name . '=\"' . esc_attr( (string) \$value ) . '\"';";
            $lines[] = "    return preg_replace( '/<script\\b/', '<script' . \$rendered, \$tag, 1 ) ?? \$tag;";
            $lines[] = "}, 10, 2 );";
        }
        self::serve($lines, $served, $units, 'script_attributes');
        $source = implode('', array_column($units, 'source'));
        $policy = preg_match('/\$blocks_engine_(?:group_tag|attribute|route_attribute)\b/', $source) ? RenderMetadataPolicy::source() . "\n" : '';
        return array(
            'source' => "<?php\n" . $policy . $source,
            'units' => array_merge(array(), ...array_column($units, 'report')),
        );
    }

    /**
     * Collect one emitted feature unit, including its source and hook report.
     * Rendering and reporting both consume this list, not a second bootstrap.
     * Empty features contribute neither source nor report entries.
     *
     * @param list<string> $lines
     * @param list<array{source:string,report:list<array{hook:string,feature:string}>}> $units
     */
    private static function serve(array $lines, int &$served, array &$units, string $feature): void
    {
        $source = implode("\n", array_slice($lines, $served));
        $served = count($lines);
        if ('' === $source) return;
        preg_match_all("/^(?:add_filter|add_action|remove_action|remove_filter)\\( '([^']+)'/m", $source, $hooks);
        $report = array();
        foreach ($hooks[1] as $hook) $report[] = array('hook' => $hook, 'feature' => $feature);
        // The heading names the feature for a reader, and for a host that keeps
        // each part of the bootstrap in a file of its own.
        $units[] = array('source' => '/* Theme runtime: ' . str_replace('_', ' ', $feature) . ". */\n" . $source . "\n", 'report' => $report);
    }

    /** @param array<int,array<string,mixed>> ...$documents Templates, parts and pages. */
    public static function rendersAccordionIcons(array ...$documents): bool
    {
        return self::markupContains(array_merge(...$documents), 'blocksEngineIcon');
    }

    /** @param list<array<string,mixed>> $documents */
    /**
     * Whether a stylesheet may paint a menu's current item. One whose content
     * the plan does not hold may.
     *
     * @param array<int,array<string,mixed>> $css
     */
    private static function stylesCurrentItem(array $css): bool
    {
        foreach ($css as $asset) if (!is_string($asset['content'] ?? null) || str_contains($asset['content'], 'aria-current')) return true;
        return false;
    }

    private static function markupContains(array $documents, string $marker): bool
    {
        foreach ($documents as $document) if (str_contains((string) ($document['canonical_block_markup'] ?? $document['block_markup'] ?? ''), $marker)) return true;
        return false;
    }

    // A file-system path and a URL path are different encodings of the same
    // name: browsers request exactly what the bootstrap emits and the server
    // URL-decodes the request path before touching the filesystem, so a
    // literal `%24` in an on-disk name must be emitted as `%2524` to round-trip
    // back onto the materialized file. Encode every segment, preserving the
    // `/` separators.
    private static function encodedAssetUrlPath(string $path): string { return implode('/', array_map('rawurlencode', explode('/', $path))); }

    /**
     * Start the editor and front end with the default device's styles even
     * when the capture's device-selection script is missing or does not run.
     */
    private static function defaultDeviceStylesheetMedia(array $enqueue): string
    {
        $device = PageStylesheets::deviceAttributes($enqueue);
        if (!isset($device[CaptureEvidence::DEVICE_STYLE], $device[CaptureEvidence::SOURCE_MEDIA]) || !in_array('desktop', preg_split('/\s+/', trim((string) $device[CaptureEvidence::DEVICE_STYLE])) ?: array(), true)) return (string) $enqueue['media'];
        return (string) $device[CaptureEvidence::SOURCE_MEDIA];
    }

    /**
     * The media and device markers of a sheet lent to views no captured
     * document owns, such as a page made after the import. The capture keeps
     * device sheets inert, so the asset's own media would never apply.
     *
     * @param array<string,mixed> $asset
     * @param array<int,array<string,mixed>> $occurrences
     * @return array<string,mixed>
     */
    private static function fallbackMedia(array $asset, array $occurrences): array
    {
        $devices = array();
        $delivery = $everyDevice = null;
        foreach ($occurrences as $occurrence) {
            $device = PageStylesheets::deviceAttributes($occurrence);
            if (!isset($device[CaptureEvidence::DEVICE_STYLE], $device[CaptureEvidence::SOURCE_MEDIA])) { $everyDevice ??= $occurrence; continue; }
            $delivery ??= $device + array('media' => (string) $occurrence['media']);
            $devices += array_flip(preg_split('/\s+/', trim((string) $device[CaptureEvidence::DEVICE_STYLE]), -1, PREG_SPLIT_NO_EMPTY) ?: array());
        }
        if (null === $delivery) return array('media' => (string) ($asset['media'] ?? ''));
        if (null !== $everyDevice) return array('media' => (string) $everyDevice['media']);
        ksort($devices);
        $delivery[CaptureEvidence::DEVICE_STYLE] = implode(' ', array_keys($devices));
        $media = self::defaultDeviceStylesheetMedia($delivery);
        return array('media' => $media, 'default_device_media' => $media !== $delivery['media']) + $delivery;
    }

    /**
     * The capture's device-selection scripts most documents of each placement
     * load. A view no captured document owns borrows them with the sheets.
     *
     * @param array<int,array<string,mixed>> $scripts
     * @param array<int,array<string,mixed>> $assets
     * @param string|null $kind Count only documents of this scope kind, when any of them loads one.
     * @return list<string> Script identities, in loading order.
     */
    private static function fallbackDeviceScripts(array $scripts, array $assets, ?string $kind = null): array
    {
        $shared = array();
        foreach (self::deviceSelectionScripts($scripts, $assets) as $script) {
            $scopes = null === $kind ? $script['scopes'] : array_filter($script['scopes'], static fn(array $scope): bool => $kind === ($scope['kind'] ?? null));
            if (count($scopes) > ($shared[$script['placement']]['count'] ?? 0)) $shared[$script['placement']] = array('count' => count($scopes), 'order' => min(array_column($script['scopes'], 'order')), 'identity' => $script['identity']);
        }
        if (array() === $shared && null !== $kind) return self::fallbackDeviceScripts($scripts, $assets);
        usort($shared, static fn(array $a, array $b): int => $a['order'] <=> $b['order']);
        return array_column($shared, 'identity');
    }

    /**
     * @param array<int,array<string,mixed>> $scripts
     * @param array<int,array<string,mixed>> $assets
     * @return list<array<string,mixed>> The scripts that select a captured page's device document.
     */
    private static function deviceSelectionScripts(array $scripts, array $assets): array
    {
        $contents = array_column($assets, 'content', 'target_path');
        return array_values(array_filter($scripts, static function (array $script) use ($contents): bool {
            $content = (string) ($contents[$script['local_target'] ?? ''] ?? '');
            return str_contains($content, CaptureEvidence::SELECTED_DOCUMENT) && !CaptureEvidence::isRecognizedRuntime($content);
        }));
    }

    /**
     * A view that borrows a captured design, such as a post written after the
     * import, can load the sheet that hides the other device's copy. That
     * sheet waits for a selection script, which only captured documents name.
     *
     * @param array<int,array<string,mixed>> $scripts
     * @param array<int,array<string,mixed>> $assets
     */
    private static function borrowedDeviceSelection(array $scripts, array $assets): ?string
    {
        $handle = static fn(string $identity): string => 'blocks-engine-script-' . substr(hash('sha256', $identity), 0, 12);
        $selectors = array_map($handle, array_column(self::deviceSelectionScripts($scripts, $assets), 'identity'));
        $sheets = array();
        foreach ($assets as $asset) if ('css' === ($asset['kind'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? 'both') && str_contains((string) ($asset['content'] ?? ''), CaptureEvidence::SELECTED_DOCUMENT)) $sheets[] = self::encodedAssetUrlPath($asset['target_path']);
        if (array() === $selectors || array() === $sheets) return null;
        return strtr(<<<'PHP'
add_action( 'wp_enqueue_scripts', static function (): void {
    foreach ( __SELECTORS__ as $handle ) if ( wp_script_is( $handle, 'enqueued' ) ) return;
    $styles = wp_styles();
    foreach ( $styles->queue as $style ) foreach ( __SHEETS__ as $sheet ) {
        if ( ! str_ends_with( (string) ( $styles->registered[ $style ]->src ?? '' ), $sheet ) ) continue;
        foreach ( is_singular( 'post' ) ? __POST__ : __ANY__ as $handle ) wp_enqueue_script( $handle );
        return;
    }
}, PHP_INT_MAX );
PHP, array(
            '__SELECTORS__' => BootstrapData::literal(array_values(array_unique($selectors))),
            '__SHEETS__' => BootstrapData::literal(array_values(array_unique($sheets))),
            '__POST__' => BootstrapData::literal(array_map($handle, self::fallbackDeviceScripts($scripts, $assets, 'post'))),
            '__ANY__' => BootstrapData::literal(array_map($handle, self::fallbackDeviceScripts($scripts, $assets))),
        ));
    }

    /** Keep an active capture selector authoritative over the desktop fallback. */
    private static function deviceStylesheetFallbackGuard(): string
    {
        $script = strtr(<<<'JS'
(() => {
    const root = document.documentElement;
    const apply = () => {
        const selected = root.getAttribute('__SELECTED__');
        if (!selected) return;
        for (const link of document.head.querySelectorAll('link[__DEVICE__~="desktop"][__SOURCE_MEDIA__]')) {
            if (!link.getAttribute('__DEVICE__').split(/\s+/).includes(selected)) link.media = 'not all';
        }
    };
    new MutationObserver(apply).observe(root, { attributes: true, attributeFilter: ['__SELECTED__'] });
    document.addEventListener('DOMContentLoaded', apply);
    apply();
})();
JS, array('__SELECTED__' => CaptureEvidence::SELECTED_DOCUMENT, '__DEVICE__' => CaptureEvidence::DEVICE_STYLE, '__SOURCE_MEDIA__' => CaptureEvidence::SOURCE_MEDIA));
        return "add_action( 'wp_head', static function (): void { wp_print_inline_script_tag( " . var_export($script, true) . " ); }, 1 );";
    }

    /**
     * What the front-end bootstrap delivers, without the bytes: the documents
     * its route table selects (a routed document loads only its own
     * occurrences, any other falls back to the global resources) and each
     * enqueue in order. Two asset sets with equal delivery render alike.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $rootDocuments
     * @return array{routes:list<string>,enqueues:list<array{target_path:string,handle:string,route:?string,condition:string,media:string,fallback:bool}>}
     */
    public static function stylesheetDelivery(array $assets, array $pages, array $rootDocuments = array()): array
    {
        $routes = array();
        $importLoaded = self::importLoadedStylesheets($assets);
        $enqueues = array();
        foreach (self::withSharedFiles(self::stylesheetEnqueues($assets, $pages, $rootDocuments)) as $enqueue) {
            if ('editor' === ($enqueue['asset']['stylesheet_target'] ?? 'both') || isset($importLoaded[$enqueue['asset']['target_path']])) continue;
            if (isset($enqueue['route'])) $routes[(string) $enqueue['route']] = true;
            $enqueues[] = array('target_path' => (string) $enqueue['asset']['target_path'], 'handle' => (string) $enqueue['handle'], 'route' => isset($enqueue['route']) ? (string) $enqueue['route'] : null, 'condition' => (string) $enqueue['condition'], 'media' => (string) $enqueue['media'], 'fallback' => !empty($enqueue['fallback']));
        }
        $routes = array_keys($routes);
        sort($routes, SORT_STRING);
        return array('routes' => $routes, 'enqueues' => $enqueues);
    }

    /**
     * Documents whose request can load the frame fallback while their root
     * classes are on the page: those without a stylesheet sequence, and posts
     * whose sequence is chosen by their template, which its owner can change.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $rootDocuments
     * @return array<string,true> By source path.
     */
    public static function documentsWithoutOwnSequence(array $assets, array $pages, array $rootDocuments = array()): array
    {
        $documents = array_fill_keys(array_keys(StylesheetScopes::documentsBySource($pages, $rootDocuments)), true);
        foreach (self::stylesheetEnqueues($assets, $pages, $rootDocuments) as $enqueue) {
            if (!isset($enqueue['route'])) continue;
            foreach ($enqueue['scopes'] ?? array($enqueue['scope']) as $scope) if ('post_template' !== $scope['kind']) unset($documents[$enqueue['route']]);
        }
        return $documents;
    }

    /**
     * Resource identity owns bytes; a document occurrence owns an enqueue handle.
     * Keep generated support on its existing side of the authored sequence and
     * join projected slices at their source occurrence, including repeated links.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $rootDocuments Captured documents omitted from pages.
     * @return array<int,array<string,mixed>>
     */
    private static function stylesheetEnqueues(array $assets, array $pages, array $rootDocuments = array()): array
    {
        $documentsBySource = StylesheetScopes::documentsBySource($pages, $rootDocuments);
        // Replay owners are delivery metadata, not empty stylesheet resources.
        $deliveryAssets = array();
        foreach ($assets as $asset) {
            if (!isset($asset['stylesheet_replays'])) { $deliveryAssets[] = $asset; continue; }
            foreach ($asset['stylesheet_replays'] as $replay) $deliveryAssets[] = array_replace($asset, $replay);
            $resource = $asset;
            unset($resource['stylesheet_replays']);
            $deliveryAssets[] = $resource;
        }
        $assets = $deliveryAssets;
        $assetsBySource = array_column($assets, null, 'source_path');
        $before = $after = $instances = array();
        $firstManaged = count($assets);
        foreach ($assets as $index => $asset) if (!empty($asset['stylesheet_instances'])) $firstManaged = min($firstManaged, $index);
        $partTargets = array();
        foreach ($assets as $asset) foreach ($asset['stylesheet_parts'] ?? array() as $path) $partTargets[$path] = true;
        // A route's copy of a shared sheet loads only in that sheet's place.
        $partTargets += RouteStylesheetDeliveries::deliveryTargets($assets);
        // A lead loads only ahead of the sheets it was taken from.
        $partTargets += array_fill_keys(array_column($assets, RouteSharedRules::FIELD), true);
        // An editor copy loads only where the editor would load its original.
        foreach (EditorCanvasStylesheets::copies($assets) as $copy) $partTargets[$copy['target_path']] = true;
        $byTarget = array_column($assets, null, 'target_path');
        foreach ($assets as $index => $asset) {
            // For the routes the source has no document for, such as search.
            if (isset($asset['except_scopes'])) {
                $after[] = array('asset' => $asset, 'scope' => array('kind' => 'global'), 'condition' => 'true', 'handle' => 'blocks-engine-' . substr(hash('sha256', $asset['target_path']), 0, 12), 'media' => '');
                continue;
            }
            // Empty CSS still owns ordered occurrences and route selection;
            // dropping it can incorrectly activate the global fallback.
            if ('css' !== ($asset['kind'] ?? null) || isset($partTargets[$asset['target_path']])) continue;
            $occurrences = $asset['stylesheet_instances'] ?? array();
            $parent = $asset['stylesheet_parent'] ?? null;
            if (array() === $occurrences && is_string($parent)) $occurrences = $assetsBySource[$parent]['stylesheet_instances'] ?? array();
            foreach ($occurrences as $occurrence) {
                $source = $occurrence['source_path'];
                if (!isset($documentsBySource[$source])) continue;
                if (!array_filter($asset['scopes'], static fn(array $scope): bool => 'global' === $scope['kind'] || ($scope['source_path'] ?? null) === $source)) continue;
                $scope = PageStylesheets::documentScope($documentsBySource[$source]);
                // The handle stays the shared sheet's occurrence; the bytes are
                // that route's copy without other routes' gated arms.
                $delivered = $byTarget[$asset[RouteStylesheetDeliveries::FIELD][$source] ?? ''] ?? null;
                $instanceAsset = null === $delivered ? $asset : array_replace($asset, array_intersect_key($delivered, array_flip(array('source_path', 'target_path', 'token', 'reconciliation_identity', 'content', 'content_hash', 'size_bytes'))));
                $media = self::defaultDeviceStylesheetMedia($occurrence);
                $borrowed = RouteStylesheetDeliveries::borrowedCopy($asset, $source, $byTarget);
                $instances[$source][] = (null === $borrowed ? array() : array('borrowed' => $borrowed)) + array('asset' => $instanceAsset, 'scope' => $scope, 'route' => $source, 'condition' => self::bootstrapScopeCondition($scope, true), 'media' => $media, 'default_device_media' => $media !== $occurrence['media'], 'handle' => self::INSTANCE_HANDLE_PREFIX . substr(hash('sha256', $asset['target_path'] . "\0" . $source . "\0" . $occurrence['order']), 0, 16), 'order' => $occurrence['order'], 'resource_order' => $index) + PageStylesheets::deviceAttributes($occurrence);
            }
            // A global resource without document instances already loads on
            // every view, so lending it as a frame fallback would load it twice.
            $everywhere = array() === $occurrences && array() !== array_filter($asset['scopes'], static fn(array $scope): bool => 'global' === $scope['kind']);
            if (!empty($asset['frame_fallback']) && !$everywhere) {
                $row = array('asset' => $asset, 'scope' => array('kind' => 'global'), 'condition' => 'true', 'handle' => 'blocks-engine-frame-fallback-' . substr(hash('sha256', $asset['target_path']), 0, 12), 'fallback' => true) + self::fallbackMedia($asset, $occurrences);
                if ('before-author' === ($asset['stylesheet_placement'] ?? '')) $before[] = $row; else $after[] = $row;
            }
            foreach ($asset['scopes'] as $scopeIndex => $scope) {
                if (array() === $occurrences && 0 !== $scopeIndex) continue;
                if (array() !== $occurrences && 'global' !== $scope['kind']) continue;
                // A global resource with document instances still styles
                // WordPress-native routes (archives, search) that no source
                // document owns; the bootstrap guards it with the route flag.
                $fallback = array() !== $occurrences;
                $row = array('asset' => $asset, 'scope' => $scope, 'condition' => self::bootstrapScopeCondition($scope, true), 'handle' => 'blocks-engine-' . substr(hash('sha256', $asset['target_path']), 0, 12), 'fallback' => $fallback) + self::fallbackMedia($asset, $occurrences);
                if (!$fallback) {
                    $row['scopes'] = $asset['scopes'];
                    $row['condition'] = self::compactStylesheetCondition($asset['scopes']);
                }
                if (!$fallback && ('before-author' === ($asset['stylesheet_placement'] ?? '') || ($index < $firstManaged && 'after-author' !== ($asset['stylesheet_placement'] ?? '') && 'wordpress-compat' !== ($asset['source'] ?? '')))) $before[] = $row;
                else $after[] = $row;
            }
        }
        $ordered = $before;
        foreach ($instances as $rows) {
            usort($rows, static fn(array $left, array $right): int => $left['order'] <=> $right['order'] ?: $left['resource_order'] <=> $right['resource_order']);
            array_push($ordered, ...$rows);
        }
        $expanded = array();
        foreach (array_merge($ordered, $after) as $row) {
            if (!isset($row['asset']['stylesheet_parts'])) { $expanded[] = $row; continue; }
            foreach ($row['asset']['stylesheet_parts'] as $position => $path) {
                $part = $row;
                // Bytes are shared; delivery remains owned by this occurrence.
                $part['asset'] = array_replace($row['asset'], array_intersect_key($byTarget[$path], array_flip(array('source_path', 'target_path', 'token', 'reconciliation_identity', 'content', 'content_hash', 'size_bytes'))));
                unset($part['asset']['stylesheet_parts']);
                $part['handle'] .= '-part-' . $position;
                $expanded[] = $part;
            }
        }
        // Replay a design's sequence once, rather than testing the identities
        // of every imported post. Keep source ownership for publication clients.
        $postTemplates = self::sharedPostStylesheetTemplates($expanded, $pages);
        $representatives = array();
        foreach ($postTemplates as $source => $templates) foreach ($templates as $template) $representatives[$template] ??= $source;
        $ownTemplates = array();
        foreach ($pages as $page) if ('post' === ($page['post_type'] ?? null)) $ownTemplates[$page['source_path']] = $page['route_template'] ?? 'single';
        $designScope = static function (array $scope, ?string $route) use ($postTemplates, $representatives, $ownTemplates): array {
            if ('post' !== $scope['kind'] || !isset($postTemplates[$scope['source_path']])) return array($scope);
            // A post whose own template is not shared (only the authored one
            // borrows its CSS) still selects its sequence by identity.
            $scopes = in_array($ownTemplates[$scope['source_path']] ?? 'single', $postTemplates[$scope['source_path']], true) ? array() : array($scope);
            foreach ($postTemplates[$scope['source_path']] as $template) {
                if (null !== $route && $representatives[$template] !== $route) continue;
                $scopes[] = array('kind' => 'post_template', 'template' => $template, 'source_path' => $scope['source_path']);
            }
            return $scopes;
        };
        $result = array();
        foreach ($expanded as $row) {
            $scopes = array();
            foreach ($row['scopes'] ?? array($row['scope']) as $scope) array_push($scopes, ...$designScope($scope, $row['route'] ?? null));
            if (array() === $scopes) continue;
            $row['scope'] = $scopes[0];
            if (isset($row['scopes']) || count($scopes) > 1) $row['scopes'] = $scopes;
            $row['condition'] = self::compactStylesheetCondition($scopes);
            if (isset($row['asset']['except_scopes'])) $row['condition'] = '! ( ' . self::compactStylesheetCondition(array_merge(...array_map(static fn(array $scope): array => $designScope($scope, null), $row['asset']['except_scopes']))) . ' )';
            $result[] = $row;
        }
        return DeviceStylesheetTwins::fold($result);
    }

    /**
     * The enqueues with every author sheet that repeats another one's bytes in
     * the same directory loaded from that one's file, where its relative
     * addresses mean the same. A capture stores such copies when a desktop and
     * a phone document each bring a widget's style. Each link keeps its place,
     * handle and media, so no cascade changes; browsers load the file once.
     *
     * @param array<int,array<string,mixed>> $enqueues
     * @return array<int,array<string,mixed>>
     */
    private static function withSharedFiles(array $enqueues): array
    {
        $files = array();
        foreach ($enqueues as &$enqueue) {
            $asset = $enqueue['asset'];
            if (!isset($enqueue['route']) || !in_array($asset['source'] ?? null, array('files', 'inline-style'), true) || !is_string($asset['content_hash'] ?? null) || isset($asset[RouteSharedRules::FIELD])) continue;
            $target = (string) $asset['target_path'];
            $enqueue['asset']['target_path'] = $files[ArtifactPath::directory($target) . "\0" . ($asset['stylesheet_target'] ?? 'both') . "\0" . $asset['content_hash']] ??= $target;
        }
        unset($enqueue);
        return $enqueues;
    }

    /**
     * A template can lend one post's stylesheet sequence only when every member
     * agrees on the ordered resources and their delivery conditions. Template
     * identity alone says nothing about captured route-local presentation.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<array<string,mixed>> $pages
     * @return array<string,list<string>> Templates that can share each post's CSS.
     */
    private static function sharedPostStylesheetTemplates(array $rows, array $pages): array
    {
        $templates = $sequences = array();
        foreach ($pages as $page) {
            if ('post' !== ($page['post_type'] ?? null)) continue;
            $source = $page['source_path'];
            $template = $page['route_template'] ?? 'single';
            $templates[$template][] = $source;
            // Authored chrome can borrow this source's CSS without changing
            // the template used by the imported post.
            $authored = $page['authored_stylesheet_template'] ?? $template;
            if ($authored !== $template) $templates[$authored][] = $source;
            $sequences[$source] = array();
            foreach ($rows as $row) {
                if (!empty($row['fallback'])) continue;
                $scopes = $row['scopes'] ?? array($row['scope']);
                $owned = isset($row['route']) ? $source === $row['route'] : in_array('global', array_column($scopes, 'kind'), true) || in_array($source, array_column($scopes, 'source_path'), true);
                if (!$owned) continue;
                $sequences[$source][] = array($row['asset']['target_path'], $row['media'], $row['asset']['stylesheet_target'] ?? 'both', PageStylesheets::deviceAttributes($row));
            }
        }
        $shared = array();
        foreach ($templates as $template => $sources) {
            foreach ($sources as $source) if ($sequences[$source] !== $sequences[$sources[0]]) continue 2;
            foreach ($sources as $source) $shared[$source][] = (string) $template;
        }
        return $shared;
    }

    /**
     * The ordered stylesheet enqueues the generated bootstrap publishes for one
     * canonical document's route: before-author globals, the document's
     * instances (one handle per occurrence, shared resource URI), then
     * after-author globals. A host that publishes plan assets without that
     * bootstrap (a companion plugin inside an existing theme) replays this
     * sequence instead of re-deriving it from asset fields.
     *
     * @param array<string,mixed> $plan
     * @return list<array{target_path:string,handle:string,media:string,stylesheet_target:string}>
     */
    public static function documentStylesheets(array $plan, string $sourcePath): array
    {
        $assets = ArrayField::array($plan, 'assets');
        $importLoaded = self::importLoadedStylesheets($assets);
        $pages = ArrayField::array($plan, 'pages');
        $bySource = array_column($pages, null, 'source_path');
        $sequence = array();
        $leads = RouteSharedRules::leads($assets);
        $editorCopies = EditorCanvasStylesheets::copies($assets);
        foreach (self::withSharedFiles(self::stylesheetEnqueues($assets, ArrayField::array($plan, 'pages'), $plan['theme']['document_roots'] ?? array())) as $enqueue) {
            $asset = $enqueue['asset'];
            if (!empty($enqueue['fallback']) || isset($importLoaded[$asset['target_path']])) continue;
            if (!self::loadsEnqueue($enqueue, $sourcePath, $bySource[$sourcePath] ?? array())) continue;
            $sheet = array('target_path' => (string) $asset['target_path'], 'handle' => (string) $enqueue['handle'], 'media' => (string) $enqueue['media'], 'stylesheet_target' => (string) ($asset['stylesheet_target'] ?? 'both'));
            if (isset($leads[$sheet['target_path']])) $sequence[] = array_replace($sheet, array('target_path' => (string) $leads[$sheet['target_path']]['target_path'], 'handle' => $sheet['handle'] . '-lead'));
            $copy = $editorCopies[$sheet['target_path']] ?? null;
            if (null !== $copy && 'both' === $sheet['stylesheet_target']) {
                $sequence[] = array_replace($sheet, array('stylesheet_target' => 'frontend'));
                $sequence[] = array_replace($sheet, array('target_path' => $copy['target_path'], 'stylesheet_target' => 'editor'));
            } else {
                $sequence[] = $sheet;
            }
        }
        return $sequence;
    }

    /**
     * Which of $sources load each of the $targets stylesheets on the front
     * end, directly, through a sheet that imports it, or as the fallback of a
     * document without a sequence of its own.
     *
     * @param list<array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $rootDocuments
     * @param array<string,string> $written Written stylesheet bytes by target path.
     * @param list<string> $targets
     * @param list<string> $sources
     * @return array<string,array<string,true>> Source paths by target path.
     */
    public static function stylesheetDocuments(array $assets, array $pages, array $rootDocuments, array $written, array $targets, array $sources): array
    {
        $tokens = array_column($assets, 'token', 'target_path');
        $importers = array_filter($written, static fn(string $css): bool => false !== stripos($css, '@import'));
        // Each stylesheet whose request loads a target, by that target.
        $loads = array();
        foreach ($targets as $target) {
            $seen = array();
            for ($queue = array($target); array() !== $queue;) {
                $path = array_pop($queue);
                if (isset($seen[$path])) continue;
                $seen[$path] = $loads[$path][$target] = true;
                foreach ($importers as $importer => $css) if (str_contains($css, WordPressSitePlan::TOKEN_PREFIX . $tokens[$path] . '}}')) $queue[] = (string) $importer;
            }
        }
        $importLoaded = self::importLoadedStylesheets($assets);
        $bySource = array_column($pages, null, 'source_path');
        $fallback = self::documentsWithoutOwnSequence($assets, $pages, $rootDocuments);
        $documents = array_fill_keys($targets, array());
        foreach (self::stylesheetEnqueues($assets, $pages, $rootDocuments) as $enqueue) {
            $path = $enqueue['asset']['target_path'];
            if (!isset($loads[$path]) || isset($importLoaded[$path])) continue;
            foreach ($sources as $source) {
                if (empty($enqueue['fallback']) ? !self::loadsEnqueue($enqueue, $source, $bySource[$source] ?? array()) : !isset($fallback[$source])) continue;
                foreach ($loads[$path] as $target => $_) $documents[$target][$source] = true;
            }
        }
        return $documents;
    }

    /**
     * Whether a document's own request makes this enqueue.
     *
     * @param array<string,mixed> $enqueue
     * @param array<string,mixed> $page The document, when it is a page or post.
     */
    private static function loadsEnqueue(array $enqueue, string $sourcePath, array $page): bool
    {
        $scopes = $enqueue['scopes'] ?? array($enqueue['scope']);
        foreach ($scopes as $scope) if ('post_template' === $scope['kind'] && 'post' === ($page['post_type'] ?? null) && $scope['template'] === ($page['route_template'] ?? 'single')) return true;
        if (!isset($enqueue['scopes']) && isset($enqueue['route'])) return $sourcePath === $enqueue['route'];
        return in_array('global', array_column($scopes, 'kind'), true) || in_array($sourcePath, array_column($scopes, 'source_path'), true);
    }

    /**
     * A stylesheet that another stylesheet loads through `@import` (a chunked
     * stylesheet's loader, or an authored import) already loads at its
     * importer's cascade position. Enqueueing it as well adds a second copy at
     * an unrelated position, which inverts the source cascade.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<string,true> Target paths that load only through an importing stylesheet.
     */
    private static function importLoadedStylesheets(array $assets): array
    {
        $stylesheets = array();
        foreach ($assets as $asset) if ('css' === ($asset['kind'] ?? null)) $stylesheets[(string) $asset['source_path']] = true;
        $importLoaded = array();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null)) continue;
            $linked = false;
            $imported = false;
            foreach (ArrayField::array($asset, 'references') as $reference) {
                if (!is_array($reference)) continue;
                // A preload hint fetches the sheet early but does not apply it.
                if ('link' === ($reference['element'] ?? null) && StyleTagScanner::isStylesheetRel((string) ($reference['rel'] ?? ''))) $linked = true;
                $importer = (string) ($reference['source_path'] ?? '');
                if ('css-import' === ($reference['context'] ?? null) && isset($stylesheets[$importer]) && $importer !== $asset['source_path'] && self::importResolvesTo((string) ($reference['url'] ?? ''), $importer, (string) $asset['source_path'])) $imported = true;
            }
            if ($imported && !$linked) $importLoaded[(string) $asset['target_path']] = true;
        }
        return $importLoaded;
    }

    /**
     * A root-relative import names a path under the artifact root, not under
     * its importer: an inline `<style>` asset lives at a virtual `inline/`
     * path, so `@import "/en.css"` reaches a capture's `website/en.css`.
     * Match it the way root-relative stylesheet links resolve, by suffix.
     */
    private static function importResolvesTo(string $url, string $importer, string $sourcePath): bool
    {
        $url = ArtifactPath::stripQueryAndFragment($url);
        if (!str_starts_with($url, '/') || str_starts_with($url, '//')) return $sourcePath === ArtifactPath::resolveRelativePath($url, $importer);
        $relative = ArtifactPath::resolveRelativePath(ltrim($url, '/'));
        return '' !== $relative && ($sourcePath === $relative || str_ends_with($sourcePath, '/' . $relative));
    }

    /**
     * Numbers for the pages and post designs that multi-scope sheets name:
     * page identities and URIs (for pages without one) share a page's number,
     * and a design's template slug (`''` for the default) its design number.
     *
     * @param list<array<string,mixed>> $enqueues
     * @return array{identities:array<string,int>,paths:array<string,int>,templates:array<string,int>}
     */
    private static function scopeLookup(array $enqueues): array
    {
        $lookup = array('identities' => array(), 'paths' => array(), 'templates' => array());
        $pages = 0;
        foreach ($enqueues as $enqueue) {
            if (!empty($enqueue['fallback']) || count($enqueue['scopes'] ?? array()) < 2) continue;
            foreach ($enqueue['scopes'] as $scope) {
                if ('page' === $scope['kind'] && empty($scope['front_page']) && !isset($lookup['identities'][$scope['reconciliation_identity']])) {
                    $lookup['identities'][$scope['reconciliation_identity']] = $pages;
                    $lookup['paths'][$scope['route_path']] ??= $pages;
                    ++$pages;
                } elseif ('post_template' === $scope['kind']) {
                    $slug = 'single' === $scope['template'] ? '' : (string) $scope['template'];
                    $lookup['templates'][$slug] ??= count($lookup['templates']);
                }
            }
        }
        return $lookup;
    }

    /**
     * The condition of a sheet with several scopes, read from the request's
     * page and design numbers.
     *
     * @param list<array<string,mixed>> $scopes
     * @param array{identities:array<string,int>,paths:array<string,int>,templates:array<string,int>} $lookup
     */
    private static function indexedStylesheetCondition(array $scopes, array $lookup): string
    {
        $conditions = $pages = $designs = array();
        foreach ($scopes as $scope) {
            if ('page' === $scope['kind'] && empty($scope['front_page'])) $pages[$lookup['identities'][$scope['reconciliation_identity']]] = true;
            elseif ('post_template' === $scope['kind']) $designs[$lookup['templates']['single' === $scope['template'] ? '' : (string) $scope['template']]] = true;
            else $conditions[] = '(' . self::bootstrapScopeCondition($scope, true) . ')';
        }
        $conditions = array_values(array_unique($conditions));
        if (array() !== $designs) $conditions[] = 'in_array( $blocks_engine_design_scope, ' . BootstrapData::literal(array_keys($designs)) . ', true )';
        if (array() !== $pages) $conditions[] = 'in_array( $blocks_engine_page_scope, ' . BootstrapData::literal(array_keys($pages)) . ', true )';
        return implode(' || ', $conditions);
    }

    /** @param list<array<string,mixed>> $scopes */
    private static function compactStylesheetCondition(array $scopes): string
    {
        if (1 === count($scopes)) return self::bootstrapScopeCondition($scopes[0], true);
        $conditions = $identities = $paths = array();
        foreach ($scopes as $scope) {
            if ('page' === $scope['kind'] && empty($scope['front_page'])) {
                $identities[] = $scope['reconciliation_identity'];
                $paths[] = $scope['route_path'];
            } else $conditions[] = '(' . self::bootstrapScopeCondition($scope, true) . ')';
        }
        // Every post of one design has the same template condition; test it once.
        $conditions = array_values(array_unique($conditions));
        if (array() !== $identities) $conditions[] = "( 0 !== \$blocks_engine_page_id && ( '' !== \$blocks_engine_page_identity ? in_array( \$blocks_engine_page_identity, " . BootstrapData::literal($identities) . ", true ) : in_array( \$blocks_engine_page_uri, " . BootstrapData::literal($paths) . ", true ) ) )";
        return implode(' || ', $conditions);
    }

    /** @param array<string,mixed> $scope */
    private static function bootstrapScopeCondition(array $scope, bool $compact = false): string
    {
        if ('global' === ($scope['kind'] ?? null)) return 'true';
        if ('archive' === ($scope['kind'] ?? null)) return var_export($scope['route_path'], true) . ' === blocks_engine_archive_path()';
        if (!empty($scope['front_page'])) return 'is_front_page()';
        if ($compact && 'post' === ($scope['kind'] ?? null)) return var_export($scope['reconciliation_identity'], true) . ' === $blocks_engine_page_identity';
        if ('post' === ($scope['kind'] ?? null)) return "is_singular( 'post' ) && " . var_export($scope['reconciliation_identity'], true) . " === get_post_meta( get_queried_object_id(), '_blocks_engine_reconciliation_identity', true )";
        if ('post_template' === ($scope['kind'] ?? null)) return "is_singular( 'post' ) && " . ('single' === $scope['template'] ? "'' === get_page_template_slug( get_queried_object_id() )" : var_export($scope['template'], true) . " === get_page_template_slug( get_queried_object_id() )");
        if ($compact) return "0 !== \$blocks_engine_page_id && ( '' !== \$blocks_engine_page_identity ? " . var_export($scope['reconciliation_identity'], true) . " === \$blocks_engine_page_identity : " . var_export($scope['route_path'], true) . " === \$blocks_engine_page_uri )";
        return "0 !== ( \$blocks_engine_page_id = " . self::DOCUMENT_ID_EXPRESSION . " ) && ( '' !== ( \$blocks_engine_page_identity = get_post_meta( \$blocks_engine_page_id, '_blocks_engine_reconciliation_identity', true ) ) ? " . var_export($scope['reconciliation_identity'], true) . " === \$blocks_engine_page_identity : 'page' === get_post_type( \$blocks_engine_page_id ) && " . var_export($scope['route_path'], true) . " === trim( get_page_uri( \$blocks_engine_page_id ), '/' ) )";
    }
}
