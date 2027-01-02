<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/**
 * A template's featured image that states no size: each post's image shows at
 * its own width, where core stretches it to the block.
 */
final class IntrinsicFeaturedImage
{
    public const CLASS_NAME = 'blocks-engine-intrinsic-featured-image';

    /** The source image had no link: core's passes the figure's shape through. */
    public const CSS = '.' . self::CLASS_NAME . ' img{width:auto}.' . self::CLASS_NAME . '>a{border-radius:inherit;object-fit:inherit;object-position:inherit}';

    /**
     * State the attachment's width on the image: `sizes="auto"` on a lazy image
     * makes `width:auto` resolve to a placeholder width instead.
     */
    public const RENDERER = <<<'PHP'
add_filter( 'render_block_core/post-featured-image', static function ( string $content, array $block ): string {
    if ( ! in_array( 'blocks-engine-intrinsic-featured-image', explode( ' ', (string) ( $block['attrs']['className'] ?? '' ) ), true ) ) return $content;
    $tag = new WP_HTML_Tag_Processor( $content );
    if ( ! $tag->next_tag( 'IMG' ) || (int) $tag->get_attribute( 'width' ) < 1 ) return $content;
    $tag->set_attribute( 'style', 'width:' . (int) $tag->get_attribute( 'width' ) . 'px;' . (string) $tag->get_attribute( 'style' ) );
    return $tag->get_updated_html();
}, 10, 2 );
PHP;

    /** The linked image of a core/image figure, as projected author rules select it. */
    private const LINKED_IMAGE = '/\.wp-block-image(?=(?::where\([^()]*\))?\s*>\s*a\s*>\s*img(?![\w-]))/';

    /**
     * Author rules for the image reach a core/image figure's leaf. Restate
     * those arms, at the same weight, for a marked featured image.
     *
     * @param list<array<string,mixed>> $assets
     * @return list<array<string,mixed>>
     */
    public static function project(array $assets, string $markup): array
    {
        if (!str_contains($markup, self::CLASS_NAME)) return $assets;
        $transformer = new CssStylesheetTransformer();
        foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || isset($asset['payload_reference'])) continue;
            $content = $transformer->transformStyleRules($asset['content'], static function (string $prelude, string $body): string {
                $added = array();
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
                    $restated = preg_replace(self::LINKED_IMAGE, '.wp-block-post-featured-image:where(.' . self::CLASS_NAME . ')', trim($arm)) ?? $arm;
                    if ($restated !== trim($arm)) $added[] = $restated;
                }
                return implode(',', array($prelude, ...$added)) . '{' . $body . '}';
            });
            if ($content !== $asset['content']) $asset = CompiledAssets::withRewrittenTextContent($asset, $content);
        }
        unset($asset);
        return $assets;
    }
}
