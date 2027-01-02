<?php
declare(strict_types=1);
namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

use function count;
use function in_array;
use function strlen;

/** Native image leaves and the placement facts whose reference box stays there. */
final class NativeImageLeafPresentation
{
    public const LEAF_PATHS = array( ' > img', ' > a > img' );

    public static function selectors(string $wrapper, string $suffix = ''): string
    {
        return implode(',', array_map(static fn (string $path): string => $wrapper . $path . $suffix, self::LEAF_PATHS));
    }

    /**
     * Restate the image leaves of a selector list for a replayed `<picture>`.
     *
     * core/image saves `figure > img`. When it stands for an art-directed
     * picture, the theme puts the `<picture>` and its sources back around that
     * image at render, so the leaf is no longer the figure's (or its link's)
     * child. The saved path stays beside the replayed one for the editor, and
     * the picture adds no specificity, so the source cascade keeps its order.
     *
     * @param list<string> $arms
     * @return list<string>
     */
    public static function withReplayedPictureLeaves(array $arms): array
    {
        // `:not(:where(<figure> > img,<figure> > a > img))`: the images of a figure that has the rule itself.
        $exclusion = '/(?<=[(,])((?:[^,()]|\([^()]*\))*\.wp-block-image)' . preg_quote(self::LEAF_PATHS[0], '/') . ',\1' . preg_quote(self::LEAF_PATHS[1], '/') . '/';
        $restated = array();
        foreach ( $arms as $arm ) {
            $arm = preg_replace_callback(
                $exclusion,
                static fn (array $match): string => $match[0] . ',' . str_replace('> img', '> :where(picture) > img', $match[0]),
                $arm
            ) ?? $arm;
            $restated[] = $arm;
            $leaf = self::leafOffset($arm);
            if ( null !== $leaf ) {
                $restated[] = substr($arm, 0, $leaf) . ':where(picture) > ' . substr($arm, $leaf);
            }
        }
        return $restated;
    }

    /**
     * Let engine rules for the image leaf reach it inside a replayed `<picture>`.
     *
     * Every `figure > img` also gets its `figure > picture > img` form, which
     * weighs the same, so the cascade between these rules stays as it was.
     */
    public static function reachingReplayedPictures(string $css): string
    {
        if ( 1 !== preg_match('/>\s*img(?![\w-])/', $css) ) {
            return $css;
        }
        return (new CssStylesheetTransformer())->transformStyleRules($css, static function (string $prelude, string $body): string {
            $arms = 1 === preg_match('/>\s*img(?![\w-])/', $prelude) ? CssStylesheetTransformer::splitSelectorList($prelude) : null;
            $restated = array();
            foreach ( $arms ?? array() as $arm ) {
                $restated[] = $arm;
                // A negated leaf would exclude less here, not reach more.
                if ( 1 !== preg_match('/:not\([^)]*>\s*img(?![\w-])/', $arm) ) {
                    $restated[] = preg_replace('/>\s*img(?![\w-])/', '>:where(picture)>img', $arm) ?? $arm;
                }
            }
            return (null === $arms ? $prelude : implode(',', array_unique($restated))) . '{' . $body . '}';
        });
    }

    /**
     * Hand what the figure, or its link, leaves to the image through the
     * replayed `<picture>` between them. An image reads `inherit` from its
     * parent, and none of these properties is inherited by default. That
     * picture has no box, so it draws nothing of what it hands on.
     */
    public static function replayedPictureRelayCss(): string
    {
        $properties = array( 'object-fit', 'object-position', 'border-radius', 'width', 'height', 'vertical-align', 'position', 'inset', 'z-index', ...EngineSupportCss::BOXLESS_FIGURE_RELAYED_PAINT );

        return ':where(.blocks-engine-image picture[style*="display:contents"]){' . implode(';', array_map(static fn (string $property): string => $property . ':inherit', $properties)) . '}';
    }

    /**
     * The same for a `<picture>` of the source, which has a box of its own: a
     * rule for its image can have moved to the figure, and the image reads the
     * crop from there. These properties draw nothing on the picture itself.
     */
    public static function authoredPictureRelayCss(): string
    {
        return ':where(.blocks-engine-image picture){object-fit:inherit;object-position:inherit;border-radius:inherit}';
    }

    /**
     * Whether the theme puts a boxless `<picture>` around an image that had
     * none in the source ({@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DeviceImageSources}).
     * The image was lowered as a plain one: its figure holds its look. Around an
     * authored picture the image keeps its own box.
     */
    public static function addsPicture(string $serializedBlocks): bool
    {
        return str_contains($serializedBlocks, '"picture":{"style":"display:contents"}');
    }

    /** Whether the theme replays a `<picture>` around an image of this serialized markup. */
    public static function replaysPicture(string $serializedBlocks): bool
    {
        return str_contains($serializedBlocks, '"blocksEngineImageSelection"')
            && 1 === preg_match('/"picture":[\[{]/', $serializedBlocks);
    }

    /** Offset of an `img` subject that is the child of a core/image figure, or of its link. */
    private static function leafOffset(string $arm): ?int
    {
        $tokens = CssSelectorTokenizer::tokenize($arm);
        $last = count($tokens['compounds']) - 1;
        if ( ! $tokens['supported'] || $last < 1 || '>' !== $tokens['combinators'][$last - 1]
            || 1 !== preg_match('/^img(?![\w-])/i', $tokens['compounds'][$last]) ) {
            return null;
        }
        $figure = $last - 1;
        if ( $figure > 0 && '>' === $tokens['combinators'][$figure - 1] && ! self::isFigure($tokens['compounds'][$figure]) ) {
            --$figure;
        }
        return self::isFigure($tokens['compounds'][$figure]) ? $tokens['compound_spans'][$last]['start'] : null;
    }

    /**
     * The core/image figure of a selector whose subject is its leaf. A state
     * or weight written after `img` stays, and a link that is more than a bare
     * `a` becomes a condition on the figure.
     */
    public static function figureSelector(string $leaf): ?string
    {
        $offset = self::leafOffset($leaf);
        if ( null === $offset ) {
            return null;
        }
        $tokens = CssSelectorTokenizer::tokenize($leaf);
        $figure = count($tokens['compounds']) - 2;
        $link = '';
        if ( ! self::isFigure($tokens['compounds'][$figure]) ) {
            $link = 'a' === $tokens['compounds'][$figure] ? '' : ':has(> ' . $tokens['compounds'][$figure] . ')';
            --$figure;
        }
        return substr($leaf, 0, $tokens['compound_spans'][$figure]['end']) . $link . substr($leaf, $offset + strlen('img'));
    }

    private static function isFigure(string $compound): bool
    {
        return 1 === preg_match('/\.wp-block-image(?![\w-])/', $compound);
    }

    /** Properties ignored by a synthetic display:contents figure. */
    public static function isBoxProperty(string $property): bool
    {
        return in_array($property, array(
            'width', 'height', 'min-width', 'max-width', 'min-height', 'max-height',
            'aspect-ratio', 'box-sizing', 'flex', 'flex-grow', 'flex-shrink', 'flex-basis',
            'align-self', 'justify-self', 'place-self', 'order',
            'grid-area', 'grid-row', 'grid-row-start', 'grid-row-end',
            'grid-column', 'grid-column-start', 'grid-column-end',
            'margin', 'padding', 'border',
        ), true)
            || str_starts_with($property, 'margin-')
            || str_starts_with($property, 'padding-')
            || str_starts_with($property, 'border-');
    }

    /** Properties that position a box out of, or offset from, its flow. */
    public static function isPositioningProperty(string $property): bool
    {
        return in_array($property, array( 'position', 'inset', 'inset-inline', 'inset-block', 'inset-inline-start', 'inset-inline-end', 'inset-block-start', 'inset-block-end', 'top', 'right', 'bottom', 'left', 'z-index' ), true);
    }

    public static function isPlacementProperty(string $property): bool
    {
        // Margins position the sized image, not its full-width synthetic figure.
        return in_array($property, array('margin', 'translate', 'rotate', 'scale', 'transform', '-webkit-transform', 'transform-origin', 'offset'), true)
            || str_starts_with($property, 'margin-')
            || str_starts_with($property, 'offset-');
    }
}
