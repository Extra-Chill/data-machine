<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use InvalidArgumentException;

/** Keep linked metadata and plain card labels on their own post through native block bindings. */
final class ListingFieldProjection
{
    /** Set to 'missing' on a post whose listed picture the source could not load. */
    public const PICTURE_KEY = 'blocks_engine_listing_picture';

    /** The comments a listing counted for a post. */
    public const COMMENTS_KEY = 'blocks_engine_listing_comments';

    /** @param array<string,mixed> $metadata */
    public static function assertMetadata(array $metadata): void
    {
        if (array_key_exists('excerpt', $metadata) && !is_string($metadata['excerpt'])) throw new InvalidArgumentException('Source-backed excerpts must be strings.');
        if (array_key_exists('featured_image', $metadata)) {
            $image = $metadata['featured_image'];
            $valid = is_array($image) && is_string($image['alt'] ?? null) && (array_key_exists('source_url', $image)
                ? PostBlocks::isRemoteImageUrl($image['source_url']) && !array_key_exists('asset_token', $image) && !array_key_exists('target_path', $image)
                : is_string($image['asset_token'] ?? null) && '' !== $image['asset_token'] && (!array_key_exists('target_path', $image) || (is_string($image['target_path']) && '' !== $image['target_path'])));
            if (!$valid) throw new InvalidArgumentException('A featured image handoff names its alt text and either a plan asset token, with its theme target path once resolved, or only an absolute http(s) source URL.');
        }
        if (!array_key_exists('post_meta', $metadata)) return;
        if (!is_array($metadata['post_meta'])) throw new InvalidArgumentException('Source-backed post metadata must be a string map.');
        foreach ($metadata['post_meta'] as $key => $value) if (!is_string($key) || '' === $key || !is_string($value)) throw new InvalidArgumentException('Source-backed post metadata must be a string map.');
    }

    /**
     * Name each featured-image handoff by its declared theme write, so the
     * consumer attaches the same file the plan materializes. A remote image
     * has no theme write and keeps its source URL.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array{token:string,source_path:string,target_path:string}> $tokens
     * @return array<int,array<string,mixed>>
     */
    public static function resolveFeaturedImageTargets(array $pages, array $tokens): array
    {
        $targets = array_column($tokens, 'target_path', 'token');
        foreach ($pages as &$page) {
            $image = $page['metadata']['featured_image'] ?? null;
            if (!is_array($image) || isset($image['source_url'])) continue;
            $target = $targets[$image['asset_token'] ?? ''] ?? null;
            if (is_string($target)) $page['metadata']['featured_image']['target_path'] = $target;
            else unset($page['metadata']['featured_image']);
        }
        unset($page);
        return $pages;
    }

    public static function isLinkedMetadata(string $markup): bool
    {
        if (str_contains($markup, WordPressSitePlan::TOKEN_PREFIX) || preg_match('/<(?:img|svg|video|audio|iframe|input|button|select|textarea)\b/i', $markup)) return false;
        $document = HtmlSerialization::parseDocument('<body>' . $markup . '</body>');
        $paragraph = $document->getElementsByTagName('p')->item(0);
        if (null === $paragraph) return false;
        $links = 0;
        foreach ($paragraph->childNodes as $child) {
            if ($child instanceof \DOMElement && 'a' === strtolower($child->tagName)) { ++$links; continue; }
            if (!preg_match('/^[\s·|,\/;•—–]*$/u', $child->textContent ?? '')) return false;
        }
        return $links > 0;
    }

    /**
     * A card paragraph made of separate inline parts that each repeat a whole
     * line of the post (its date, reading time or byline), joined only by
     * separators. Its whole text never equals a single post line, so an
     * excerpt or body paragraph does not qualify.
     *
     * @param array<string,true> $postTexts Visible texts of the post's leaf blocks.
     */
    public static function isPostMetadataLine(string $markup, array $postTexts): bool
    {
        if (str_contains($markup, WordPressSitePlan::TOKEN_PREFIX) || preg_match('/<(?:a|img|svg|video|audio|iframe|input|button|select|textarea)\b/i', $markup)) return false;
        $document = HtmlSerialization::parseDocument('<body>' . $markup . '</body>');
        $paragraph = $document->getElementsByTagName('p')->item(0);
        if (null === $paragraph) return false;
        $parts = 0;
        foreach ($paragraph->childNodes as $child) {
            $text = ListingExcerptProjection::text((string) $child->textContent);
            if (!$child instanceof \DOMElement) {
                if (!preg_match('/^[\s·|,\/;•—–]*$/u', $text)) return false;
                continue;
            }
            if ('' === $text || preg_match('/^[·|,\/;•—–]+$/u', $text)) continue;
            if (!isset($postTexts[$text])) return false;
            ++$parts;
        }
        return $parts > 1 && !isset($postTexts[ListingExcerptProjection::text($markup)]);
    }

    /** @param list<string> $paragraphs */
    public static function content(array $paragraphs): string
    {
        $content = '';
        // Slice the authored inner markup rather than reserializing it: libxml
        // percent-encodes URL attributes on some versions, which would corrupt
        // reference tokens such as image sources.
        foreach ($paragraphs as $markup) {
            if (preg_match('/<p\b[^>]*>(.*)<\/p>/s', $markup, $match)) $content .= $match[1];
        }
        return $content;
    }

    /** @param array<string,mixed> $attrs */
    public static function paragraph(string $source, array $attrs, string $key, string $content): string
    {
        $document = HtmlSerialization::parseDocument('<body>' . $source . '</body>');
        $paragraph = $document->getElementsByTagName('p')->item(0);
        if (null === $paragraph) return $source;
        $marker = 'blocks-engine-listing-bound-meta';
        $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' ' . $marker);
        $paragraph->setAttribute('class', trim($paragraph->getAttribute('class') . ' ' . $marker));
        $opening = strstr($document->saveHTML($paragraph), '>', true) . '>';
        $attrs['metadata']['bindings']['content'] = array('source' => 'core/post-meta', 'args' => array('key' => $key));
        return '<!-- wp:paragraph ' . BlockAttributes::encode($attrs) . ' -->' . $opening . $content . '</p><!-- /wp:paragraph -->';
    }

    /**
     * A card button that names something else on every post (its category)
     * binds its label and address. A post without them renders no button.
     *
     * @param list<string> $buttons Each card's button in the same slot.
     * @param list<string> $routes Each card's own post route.
     * @return array{markup:string,values:list<array<string,string>>}|null
     */
    public static function button(array $buttons, array $routes): ?array
    {
        $parts = array();
        foreach ($buttons as $index => $button) {
            if ('button' !== PostBlocks::sourceBlockName($button) || !preg_match('~<a\b[^>]*\shref="([^"]*)"[^>]*>([^<]+)</a>~', $button, $match)) return null;
            // A link to the post itself is the card's permalink.
            if (ListingQueryLoops::hrefMatchesRoute(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $routes[$index])) return null;
            $parts[] = array('text' => $match[2], 'url' => html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if (2 > count(array_unique($parts, SORT_REGULAR))) return null;
        $key = 'blocks_engine_listing_labels_' . substr(hash('sha256', $buttons[0]), 0, 12);
        $markup = preg_replace_callback('/^<!-- wp:button(?: (\{.*?\}))? -->/s', static function (array $match) use ($key): string {
            $attrs = isset($match[1]) ? (BlockAttributes::decodeComment('wp:button ' . $match[1]) ?? array()) : array();
            foreach (array('text', 'url') as $name) $attrs['metadata']['bindings'][$name] = array('source' => 'core/post-meta', 'args' => array('key' => $key . '_' . $name));
            return '<!-- wp:button ' . BlockAttributes::encode($attrs) . ' -->';
        }, ltrim($buttons[0])) ?? $buttons[0];
        return array('markup' => $markup, 'values' => array_map(static fn(array $part): array => array($key . '_text' => $part['text'], $key . '_url' => $part['url']), $parts));
    }

    /**
     * A card's link to its post's comments, with their number. The link and
     * the number are the listed post's when the loop renders.
     *
     * @param list<string> $links Each card's block in the same slot.
     * @param list<string> $routes Each card's own post route.
     * @return array{markup:string,counts:list<string>}|null
     */
    public static function comments(array $links, array $routes): ?array
    {
        $counts = array();
        $markup = null;
        foreach ($links as $index => $link) {
            if (!preg_match_all('~<a\b[^>]*\shref="([^"]*)#comments"[^>]*>(.*?)</a>~s', $link, $match) || 1 !== count($match[0])
                || !ListingQueryLoops::hrefMatchesRoute(html_entity_decode($match[1][0], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $routes[$index])
                || !preg_match('/^\d+$/', ListingExcerptProjection::text($match[2][0]))) return null;
            $counts[] = ListingExcerptProjection::text($match[2][0]);
            $markup ??= str_replace('href="' . $match[1][0] . '#comments"', 'href="#blocks-engine-archive-post-comments"', $link);
        }
        return null === $markup ? null : array('markup' => $markup, 'counts' => $counts);
    }

    /** Give a card box the class list it has on a post without a picture. */
    public static function withoutPicture(string $markup, string $classes): string
    {
        return preg_replace_callback('/^<!-- wp:([^ ]+) (\{.*?\}) -->/s', static function (array $match) use ($classes): string {
            $attrs = BlockAttributes::decodeComment('wp:' . $match[1] . ' ' . $match[2]);
            // Class lists under this key follow every rename of the site's classes.
            $attrs['metadata']['blocksEngineWithoutPicture'] = array('class' => $classes);
            return '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($attrs) . ' -->';
        }, $markup) ?? $markup;
    }

    public static function withoutPictureBootstrap(): string
    {
        return str_replace('PICTURE_KEY', self::PICTURE_KEY, <<<'PHP'
add_filter( 'render_block', static function ( string $html, array $block, WP_Block $instance ): string {
    $classes = $block['attrs']['metadata']['blocksEngineWithoutPicture']['class'] ?? null;
    if ( ! is_string( $classes ) ) return $html;
    $post_id = (int) ( $instance->context['postId'] ?? get_the_ID() );
    if ( has_post_thumbnail( $post_id ) || 'missing' === get_post_meta( $post_id, 'PICTURE_KEY', true ) ) return $html;
    $saved = new WP_HTML_Tag_Processor( $block['innerHTML'] );
    $tag = new WP_HTML_Tag_Processor( $html );
    if ( ! $saved->next_tag() || ! $tag->next_tag() ) return $html;
    $classes = preg_split( '/\s+/', $classes, -1, PREG_SPLIT_NO_EMPTY );
    foreach ( array_diff( preg_split( '/\s+/', (string) $saved->get_attribute( 'class' ), -1, PREG_SPLIT_NO_EMPTY ), $classes ) as $class ) $tag->remove_class( $class );
    foreach ( $classes as $class ) $tag->add_class( $class );
    return $tag->get_updated_html();
}, 10, 3 );
PHP);
    }

    public static function optional(string $markup, string $key): string
    {
        return preg_replace_callback('/^<!-- wp:([^ ]+) (\{.*?\}) (\/?)-->/s', static function (array $match) use ($key): string {
            $attrs = BlockAttributes::decodeComment('wp:' . $match[1] . ' ' . $match[2]);
            $attrs['metadata']['blocksEngineOptionalListingField'] = $key;
            return '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($attrs) . ' ' . $match[3] . '-->';
        }, $markup) ?? $markup;
    }

    /**
     * The featured attachment is the fallback for new posts, not a replacement
     * for a known device's authored renditions. Keep both in the same image box.
     */
    public static function capturedImage(string $source, string $fallback, string $key): ?string
    {
        $sourceIndex = new BlockMarkupIndex($source);
        foreach ($sourceIndex->ranges() as $range) {
            $image = substr($source, $range['offset'], $range['length']);
            if ('image' !== PostBlocks::sourceBlockName($image)) continue;
            $selection = PostBlocks::sourceAttributes($image)['metadata']['blocksEngineImageSelection'] ?? array();
            if (empty($selection['srcset']) && empty($selection['sources'])) return null;
            $captured = self::whenCaptured($image, $key, true);
            $markup = preg_replace_callback('/<!-- wp:post-featured-image \{.*?\} \/-->/s', static fn(array $match): string => $captured . self::whenCaptured($match[0], $key, false), $fallback, 1, $count);
            return 1 === $count ? $markup : null;
        }
        return null;
    }

    /** Keep the native featured-image box and link, changing only the captured post's rendition. */
    public static function nativeImageSelection(string $source, string $fallback, string $key): ?string
    {
        foreach ((new BlockMarkupIndex($source))->ranges() as $range) {
            $image = substr($source, $range['offset'], $range['length']);
            if ('image' !== PostBlocks::sourceBlockName($image)) continue;
            $selection = PostBlocks::sourceAttributes($image)['metadata']['blocksEngineImageSelection'] ?? array();
            // A picture with its own sources needs its own markup. A plain
            // responsive img can keep the featured block's existing box.
            if (isset($selection['sources']) || empty($selection['src']) || empty($selection['srcset'])) return null;
            $selection = array_intersect_key($selection, array('src' => true, 'srcset' => true, 'sizes' => true));
            $markup = preg_replace_callback('/<!-- wp:post-featured-image \{.*?\} \/-->/s', static function (array $match) use ($key, $selection): string {
                $attrs = PostBlocks::sourceAttributes($match[0]);
                $attrs['metadata']['blocksEngineListingImageSelection'] = array('key' => $key) + $selection;
                return '<!-- wp:post-featured-image ' . BlockAttributes::encode($attrs) . ' /-->';
            }, $fallback, 1, $count);
            return 1 === $count ? $markup : null;
        }
        return null;
    }

    public const NATIVE_IMAGE_SELECTION_RENDERER = <<<'PHP'
add_filter( 'render_block_core/post-featured-image', static function ( string $html, array $block, WP_Block $instance ): string {
    $selection = $block['attrs']['metadata']['blocksEngineListingImageSelection'] ?? null;
    if ( ! is_string( $selection['key'] ?? null ) || ! is_string( $selection['src'] ?? null ) || ! is_string( $selection['srcset'] ?? null ) ) return $html;
    $post_id = (int) ( $instance->context['postId'] ?? get_the_ID() );
    if ( '1' !== get_post_meta( $post_id, $selection['key'], true ) ) return $html;
    $tag = new WP_HTML_Tag_Processor( $html );
    if ( ! $tag->next_tag( 'IMG' ) ) return $html;
    $tag->set_attribute( 'src', $selection['src'] );
    $tag->set_attribute( 'srcset', $selection['srcset'] );
    if ( is_string( $selection['sizes'] ?? null ) && '' !== $selection['sizes'] ) $tag->set_attribute( 'sizes', $selection['sizes'] );
    else $tag->remove_attribute( 'sizes' );
    return $tag->get_updated_html();
}, 10, 3 );
PHP;

    private static function whenCaptured(string $markup, string $key, bool $captured): string
    {
        return preg_replace_callback('/^<!-- wp:(image|post-featured-image) (\{.*?\}) (\/?)-->/s', static function (array $match) use ($key, $captured): string {
            $attrs = BlockAttributes::decodeComment('wp:' . $match[1] . ' ' . $match[2]);
            $attrs['metadata']['blocksEngineCapturedListingImage'] = array('key' => $key, 'captured' => $captured);
            return '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($attrs) . ' ' . $match[3] . '-->';
        }, $markup, 1) ?? $markup;
    }

    public static function optionalBootstrap(): string
    {
        return <<<'PHP'
add_filter( 'render_block', static function ( string $html, array $block, WP_Block $instance ): string {
    $metadata = $block['attrs']['metadata'] ?? array();
    $capture = $metadata['blocksEngineCapturedListingImage'] ?? null;
    $key = $metadata['blocksEngineOptionalListingField'] ?? null;
    if ( null === $capture && ! is_string( $key ) ) return $html;
    // core/image and core/group do not request postId; the post template sets the global post.
    $post_id = (int) ( $instance->context['postId'] ?? get_the_ID() );
    if ( is_string( $capture['key'] ?? null ) && is_bool( $capture['captured'] ?? null ) ) {
        $captured = '1' === get_post_meta( $post_id, $capture['key'], true );
        return $capture['captured'] === $captured ? $html : '';
    }
    return is_string( $key ) && '0' === get_post_meta( $post_id, $key, true ) ? '' : $html;
}, 10, 3 );
PHP;
    }

    /**
     * Registers the fields core/post-meta bindings read. Protected keys
     * (`_wp_page_template` template assignments) are persisted with the page
     * but never bound: registering one for REST without an auth callback makes
     * WordPress refuse every editor save whose meta includes it.
     *
     * @param list<array<string,mixed>> $pages
     */
    public static function bootstrap(array $pages): string
    {
        $keys = array();
        foreach ($pages as $page) {
            self::assertMetadata($page['metadata']);
            foreach (array_keys($page['metadata']['post_meta'] ?? array()) as $key) if (!str_starts_with($key, '_')) $keys[$page['post_type']][$key] = true;
        }
        $lines = array();
        foreach ($keys as $type => $fields) foreach (array_keys($fields) as $key) {
            $lines[] = "add_action( 'init', static function (): void { register_post_meta( " . var_export($type, true) . ', ' . var_export($key, true) . ", array( 'type' => 'string', 'single' => true, 'show_in_rest' => true, 'sanitize_callback' => 'wp_kses_post' ) ); } );";
        }
        return implode("\n", $lines);
    }
}
