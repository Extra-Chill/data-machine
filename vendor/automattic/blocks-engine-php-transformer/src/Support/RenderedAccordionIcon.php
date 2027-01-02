<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/**
 * The source artwork of an accordion heading's icon slot, painted as a
 * background wherever no SVG was rendered into the slot.
 *
 * A generated theme renders the SVG on every page a visitor sees, so there the
 * artwork is only needed in the editor, which shows core's saved slot.
 */
final class RenderedAccordionIcon
{
    /** Follows the heading's toggle in a selector. */
    public const EMPTY_SLOT = '>.wp-block-accordion-heading__toggle-icon:not(:has(>svg))';

    /** The stylesheet with every empty-slot rule limited to the editor canvas. */
    public static function paintedInEditorOnly(string $css): string
    {
        if (! str_contains($css, self::EMPTY_SLOT)) return $css;

        return (new CssStylesheetTransformer())->transform($css, static function (string $prelude): string {
            $arms = CssStylesheetTransformer::splitSelectorList($prelude);
            if (null === $arms || ! str_contains($prelude, self::EMPTY_SLOT)) return $prelude;
            return implode(',', array_map(static fn (string $arm): string => str_ends_with(trim($arm), self::EMPTY_SLOT) ? '.editor-styles-wrapper ' . trim($arm) : $arm, $arms));
        });
    }
}
