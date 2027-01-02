<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;

/** Carries lowered RichText links into dynamic listing blocks with their CSS ownership intact. */
final class ListingReadMoreProjection
{
    public const CARRIER = 'blocksEngineReadMoreCarrier';
    public const DATE_CARRIER = 'blocksEngineDateCarrier';
    public const LOWERCASE_DATE = 'blocksEngineLowercaseDate';
    private const INHERITED_TEXT_STYLE = 'font:inherit;color:inherit;letter-spacing:inherit;text-transform:inherit';

    /**
     * @param array<string,string> $paragraph
     * @param array<string,string> $anchor
     * @param array<string,mixed> $source
     */
    public static function block(string $content, array $paragraph, array $anchor, array $source): string
    {
        $attrs = array('content' => $content);
        $link = self::paintAttributes($anchor);
        $classes = preg_split('/\s+/', trim($link['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        // Generated hooks can be shared by several card slots and published
        // under a sibling's name. Keep them for CSS, not as editor className.
        $authored = array_filter($classes, static fn(string $class): bool => !str_starts_with($class, 'blocks-engine-') && !str_starts_with($class, 'be-'));
        if (array() !== $authored) $attrs['className'] = implode(' ', $authored);
        $hooks = array_diff($classes, $authored);
        if (array() === $hooks) unset($link['class']);
        else $link['class'] = implode(' ', $hooks);
        $attrs['metadata'][self::CARRIER] = self::paintAttributes($paragraph);
        if (array() !== $link) $attrs['metadata'][self::CARRIER]['link'] = $link;
        $color = $source['style']['elements']['link']['color']['text'] ?? null;
        if (is_string($color)) $attrs['metadata'][self::CARRIER]['linkColor'] = $color;
        if (isset($source['metadata']['blockVisibility'])) $attrs['metadata']['blockVisibility'] = $source['metadata']['blockVisibility'];
        return '<!-- wp:read-more ' . BlockAttributes::encode($attrs) . ' /-->';
    }

    /** @return array<string,array<string,mixed>> */
    public static function dateCarrier(string $slice, bool $linked = true): array
    {
        // Restore the saved paragraph and the inline carriers around a lone
        // date link, or around an unlinked date whose wrappers carry paint
        // (relocated author typography lives on them). Mixed content and
        // other dates keep their native path.
        if ('paragraph' !== PostBlocks::sourceBlockName($slice)) return array();
        $document = PostBlocks::document($slice);
        $paragraph = $document->documentElement;
        if (null === $paragraph || 'p' !== $paragraph->tagName) return array();
        $paint = static function (\DOMElement $element): array {
            $attrs = array();
            foreach (array('class', 'style') as $name) if ($element->hasAttribute($name)) $attrs[$name] = $element->getAttribute($name);
            return $attrs;
        };
        $carrier = $paint($paragraph);
        $node = self::soleElement($paragraph);
        $wrappers = array();
        $holder = $paragraph;
        while (null !== $node && in_array($node->tagName, array('mark', 'span'), true)) {
            $wrapper = array('tag' => $node->tagName) + $paint($node);
            if ('none' === $node->getAttribute('role')) $wrapper['role'] = 'none';
            $wrappers[] = $wrapper;
            $holder = $node;
            $node = self::soleElement($node);
        }
        if (!$linked) {
            // core/post-date renders the date as a <time>; only a text date
            // or a bare <time> inside painted wrappers maps onto it.
            if (array() === array_filter($wrappers, static fn(array $wrapper): bool => isset($wrapper['class']) || isset($wrapper['style']))) return array();
            if (null === $node && $holder->childElementCount > 0) return array();
            if (null !== $node && ('time' !== $node->tagName || $node->childElementCount > 0)) return array();
            $carrier['wrappers'] = $wrappers;
            // A text date has no <time> of its own. The one core adds takes its
            // text style from the wrappers, not from rules for any descendant.
            $timePaint = null === $node ? array('style' => self::INHERITED_TEXT_STYLE) : $paint($node);
            if (array() !== $timePaint) $carrier['time'] = $timePaint;
            return array(self::DATE_CARRIER => $carrier);
        }
        if (null === $node || 'a' !== $node->tagName) return array();
        $time = self::soleElement($node);
        if (null !== $time && ('time' !== $time->tagName || $time->childElementCount > 0)) return array();
        if (null === $time && $node->childElementCount > 0) return array();
        if (array() !== $wrappers) $carrier['wrappers'] = $wrappers;
        if (array() !== ($link = $paint($node))) $carrier['link'] = $link;
        if (null !== $time && array() !== ($timePaint = $paint($time))) $carrier['time'] = $timePaint;
        return array(self::DATE_CARRIER => $carrier);
    }

    private static function soleElement(\DOMElement $parent): ?\DOMElement
    {
        if (1 !== $parent->childElementCount) return null;
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMText && '' !== trim($child->textContent)) return null;
        }
        return $parent->firstElementChild;
    }

    /** @param array<string,string> $attrs @return array<string,string> */
    private static function paintAttributes(array $attrs): array
    {
        return array_map(static fn(string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), array_intersect_key($attrs, array('class' => true, 'style' => true)));
    }

    public static function bootstrap(bool $hasReadMore, bool $hasDate, bool $hasLowercaseDate = false): string
    {
        $source = !$hasReadMore && !$hasDate ? '' : <<<'PHP'
$blocks_engine_listing_link_paint = static function ( WP_HTML_Tag_Processor $tag, array $paint ): void {
    if ( is_string( $paint['class'] ?? null ) ) {
        foreach ( preg_split( '/\s+/', trim( $paint['class'] ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $class ) $tag->add_class( $class );
    }
    if ( is_string( $paint['style'] ?? null ) && '' !== ( $style = safecss_filter_attr( $paint['style'] ) ) ) {
        $existing = $tag->get_attribute( 'style' );
        $tag->set_attribute( 'style', ( is_string( $existing ) ? $existing . ';' : '' ) . $style );
    }
};
$blocks_engine_listing_carrier_open = static function ( string $tag, array $attrs ): string {
    $opening = '<' . $tag;
    foreach ( array( 'class', 'style', 'role' ) as $name ) {
        if ( ! is_string( $attrs[$name] ?? null ) ) continue;
        $value = 'style' === $name ? safecss_filter_attr( $attrs[$name] ) : $attrs[$name];
        $opening .= ' ' . $name . '="' . esc_attr( $value ) . '"';
    }
    return $opening . '>';
};
PHP;
        if ($hasReadMore) $source .= "\n" . <<<'PHP'
add_filter( 'render_block_core/read-more', static function ( string $html, array $block ) use ( $blocks_engine_listing_link_paint, $blocks_engine_listing_carrier_open ): string {
    $metadata = $block['attrs']['metadata'] ?? array();
    $carrier = $metadata['blocksEngineReadMoreCarrier'] ?? null;
    if ( '' === $html || ! is_array( $carrier ) ) return $html;
    $link = is_array( $carrier['link'] ?? null ) ? $carrier['link'] : array();
    // Older templates stored the inline style separately.
    if ( is_string( $metadata['blocksEngineReadMoreLinkStyle'] ?? null ) ) $link['style'] ??= $metadata['blocksEngineReadMoreLinkStyle'];
    if ( ! empty( $link ) ) {
        $tag = new WP_HTML_Tag_Processor( $html );
        if ( $tag->next_tag( 'A' ) ) $blocks_engine_listing_link_paint( $tag, $link );
        $html = $tag->get_updated_html();
    }
    // Core's read-more wrapper is the anchor itself. Restore the paragraph's
    // link rule on its recreated wrapper, at the same specificity as core's.
    if ( is_string( $carrier['linkColor'] ?? null ) ) {
        $class = wp_unique_prefixed_id( 'wp-elements-' );
        wp_style_engine_get_styles(
            array( 'color' => array( 'text' => $carrier['linkColor'] ) ),
            array( 'selector' => ".$class a:where(:not(.wp-element-button))", 'context' => 'block-supports' )
        );
        $carrier['class'] = trim( ( $carrier['class'] ?? '' ) . ' ' . $class );
    }
    return $blocks_engine_listing_carrier_open( 'p', $carrier ) . $html . '</p>';
}, 10, 2 );
PHP;
        if ($hasDate) $source .= "\n" . <<<'PHP'
add_filter( 'render_block_core/post-date', static function ( string $html, array $block ) use ( $blocks_engine_listing_link_paint, $blocks_engine_listing_carrier_open ): string {
    $carrier = $block['attrs']['metadata']['blocksEngineDateCarrier'] ?? null;
    if ( ! is_array( $carrier ) || ! preg_match( '~^\s*<div\b.*</div>\s*$~s', $html ) ) return $html;
    $tag = new WP_HTML_Tag_Processor( $html );
    if ( ! $tag->next_tag( 'DIV' ) ) return $html;
    $blocks_engine_listing_link_paint( $tag, $carrier );
    // A linked date renders <a><time>, an unlinked one a bare <time>.
    if ( ! empty( $block['attrs']['isLink'] ) ) {
        if ( ! $tag->next_tag( 'A' ) ) return $html;
        if ( is_array( $carrier['link'] ?? null ) ) $blocks_engine_listing_link_paint( $tag, $carrier['link'] );
    }
    if ( is_array( $carrier['time'] ?? null ) && $tag->next_tag( 'TIME' ) ) $blocks_engine_listing_link_paint( $tag, $carrier['time'] );
    $opening = $closing = '';
    foreach ( (array) ( $carrier['wrappers'] ?? array() ) as $wrapper ) {
        $name = $wrapper['tag'] ?? '';
        if ( ! in_array( $name, array( 'mark', 'span' ), true ) ) continue;
        $opening .= $blocks_engine_listing_carrier_open( $name, $wrapper );
        $closing = '</' . $name . '>' . $closing;
    }
    // Keep core's wrapper attributes and per-post link and time values.
    return preg_replace_callback( '~^(\s*)<div\b(.*?)>(\s*<(a|time)\b.*</\4>\s*)</div>(\s*)$~s',
        static fn ( array $match ): string => $match[1] . '<p' . $match[2] . '>' . $opening . $match[3] . $closing . '</p>' . $match[5],
        $tag->get_updated_html() ) ?? $html;
}, 10, 2 );
PHP;
        if ($hasLowercaseDate) $source .= "\n" . <<<'PHP'
add_filter( 'render_block_core/post-date', static function ( string $html, array $block ): string {
    if ( empty( $block['attrs']['metadata']['blocksEngineLowercaseDate'] ) ) return $html;
    return preg_replace_callback( '~(<time\b[^>]*>)([^<]*)~', static fn ( array $match ): string => $match[1] . mb_strtolower( $match[2], 'UTF-8' ), $html ) ?? $html;
}, 10, 2 );
PHP;
        return $source;
    }
}
