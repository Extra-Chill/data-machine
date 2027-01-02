<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/**
 * Leaves the ids core/post-comments-form prints to that block.
 *
 * A block around the form that kept one of them as its anchor would put the id
 * on the page twice, ahead of the form that reply links and the comment-reply
 * script look for. It keeps the id's editor anchor class instead, and the
 * author rules naming the id are projected onto that class as well
 * ({@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ScopedAnchorSelectorProjection}).
 */
final class CommentFormIds
{
    private const PRINTED = array( 'respond', 'commentform' );

    /**
     * @param array<int, array<string, mixed>> $blocks The final block tree.
     * @return array<int, array<string, mixed>>
     */
    public static function release(array $blocks, AuthorSelectorProjectionState $projections): array
    {
        foreach ( $blocks as $index => $block ) {
            if ( ! is_array($block) || ! self::holdsForm($block) ) {
                continue;
            }
            $block['innerBlocks'] = self::release(ArrayField::array($block, 'innerBlocks'), $projections);
            foreach ( self::PRINTED as $id ) {
                $released = self::withoutId($block, $id);
                if ( $released !== $block ) {
                    $block = $released;
                    $projections->releaseId($id);
                }
            }
            $blocks[$index] = $block;
        }

        return $blocks;
    }

    /** @param array<string, mixed> $block */
    private static function holdsForm(array $block): bool
    {
        foreach ( ArrayField::array($block, 'innerBlocks') as $child ) {
            if ( is_array($child) && ( 'core/post-comments-form' === ($child['blockName'] ?? null) || self::holdsForm($child) ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The block with an anchor of this id turned into the id's class. Its saved
     * tag is edited: not every container can be rebuilt from its attributes.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private static function withoutId(array $block, string $id): array
    {
        $class = EngineMarker::editorAnchorClass($id);
        if ( $id === ($block['attrs']['anchor'] ?? null) ) {
            unset($block['attrs']['anchor']);
            $block['attrs']['className'] = SourceDom::mergeClassNames((string) ($block['attrs']['className'] ?? ''), $class);
        }
        // A layout shell saves its boxes' attributes instead of an anchor.
        foreach ( ArrayField::array(ArrayField::array($block, 'attrs'), 'wrappers') as $index => $wrapper ) {
            if ( $id === ($wrapper['attributes']['id'] ?? null) ) {
                unset($wrapper['attributes']['id']);
                $wrapper['attributes']['class'] = SourceDom::mergeClassNames((string) ($wrapper['attributes']['class'] ?? ''), $class);
                $block['attrs']['wrappers'][$index] = $wrapper;
            }
        }
        $edit = static fn (mixed $html): mixed => ! is_string($html) ? $html : preg_replace_callback(
            '/<[a-z](?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>/i',
            static function (array $match) use ($id, $class): string {
                $tag = str_replace(' id="' . $id . '"', '', $match[0]);
                if ( $tag === $match[0] ) {
                    return $tag;
                }
                $classes = SourceDom::mergeClassNames(HtmlTagScanner::attribute($tag, 'class'), $class);
                $tag = preg_replace('/\sclass="[^"]*"/i', '', $tag) ?? $tag;
                return preg_replace('/^<[a-z][a-z0-9-]*/i', '$0 class="' . $classes . '"', $tag) ?? $tag;
            },
            $html
        ) ?? $html;
        if ( isset($block['innerHTML']) ) {
            $block['innerHTML'] = $edit($block['innerHTML']);
        }
        $block['innerContent'] = array_map($edit, ArrayField::array($block, 'innerContent'));

        return $block;
    }
}
