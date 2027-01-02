<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/** Editor defaults of an image that fills its box, and the inert bytes a published sheet keeps for them. */
final class FillImageFigureCss
{
    public const FIGURE_CLASS = 'blocks-engine-synthetic-image-figure-fill';

    private const FILL_FIGURE = 'figure.' . self::FIGURE_CLASS . '.wp-block-image';

    // Retain the original bytes where a published sheet still carries inert
    // editor selectors. The canvas uses the lower-specificity version instead.
    public const PUBLISHED_BYTES = ':root .editor-styles-wrapper ' . self::FILL_FIGURE . '{position:static}'
        . ':root .editor-styles-wrapper ' . self::FILL_FIGURE . '{display:block;height:100%}';

    // Match core's two-class position rule, which loads earlier. Later author
    // copies add their selector to this scope. Height needs even less weight.
    public const CANVAS_DEFAULTS = ':root .editor-styles-wrapper :where(' . self::FILL_FIGURE . '){position:static}'
        . ':root .editor-styles-wrapper ' . self::FILL_FIGURE . '{display:block}'
        . '.editor-styles-wrapper :where(' . self::FILL_FIGURE . '){height:100%}';
}
