<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;

/**
 * A Group whose background image is the viewed post's featured image.
 *
 * Core has no block for this: post-featured-image adds an element, which cannot
 * follow the box's authored background CSS (a fixed attachment, for example).
 * The Group keeps its native background support, and only the image is read
 * from the post when it renders. A post without a featured image shows none.
 */
final class FeaturedBackground
{
    public const MARKER = 'blocksEngineFeaturedBackground';

    /** The plan asset a Group paints as its own background, if any. */
    public static function assetToken(string $slice): ?string
    {
        if ('group' !== PostBlocks::sourceBlockName($slice)) return null;
        $url = PostBlocks::sourceAttributes($slice)['style']['background']['backgroundImage']['url'] ?? null;
        return is_string($url) && 1 === preg_match('/^' . preg_quote(WordPressSitePlan::TOKEN_PREFIX, '/') . '(asset-[0-9a-f]{16})\}\}$/', $url, $match) ? $match[1] : null;
    }

    /**
     * The block's opening comment without the literal image, which background
     * support never saves into the block's HTML.
     *
     * @return array{length:int,markup:string}
     */
    public static function opening(string $slice, bool $bind): array
    {
        $attrs = PostBlocks::sourceAttributes($slice);
        unset($attrs['style']['background']['backgroundImage']);
        if (array() === $attrs['style']['background']) unset($attrs['style']['background']);
        if (array() === $attrs['style']) unset($attrs['style']);
        if ($bind) $attrs['metadata'][self::MARKER] = true;
        return array(
            'length' => (int) strpos($slice, '-->') + 3,
            'markup' => '<!-- wp:group ' . (array() === $attrs ? '' : BlockAttributes::encode($attrs) . ' ') . '-->',
        );
    }

    public static function bootstrap(): string
    {
        return strtr(<<<'PHP'
add_filter( 'render_block_data', static function ( array $block ): array {
    if ( 'core/group' !== ( $block['blockName'] ?? null ) || empty( $block['attrs']['metadata']['__MARKER__'] ) ) return $block;
    $id = (int) get_post_thumbnail_id();
    $url = $id ? wp_get_attachment_image_url( $id, 'full' ) : false;
    if ( $url ) $block['attrs']['style']['background']['backgroundImage'] = array( 'url' => $url, 'id' => $id, 'source' => 'file' );
    return $block;
}, 10, 1 );
PHP, array('__MARKER__' => self::MARKER));
    }
}
