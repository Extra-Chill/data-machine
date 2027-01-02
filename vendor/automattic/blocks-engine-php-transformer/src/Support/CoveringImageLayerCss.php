<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/** Editor interaction and the inert bytes retained in an unsplit published sheet. */
final class CoveringImageLayerCss
{
    public const CLICK_THROUGH = ':root .editor-styles-wrapper :is(.blocks-engine-image-covering-layer,.blocks-engine-image-covering-layer .block-editor-block-list__layout:not(.has-background)){pointer-events:none}';

    // A short canvas rule can be below the extraction threshold. Preserve its
    // original bytes in that published sheet, but never load it in the canvas.
    public const PUBLISHED_BYTES = ':root .editor-styles-wrapper figure.blocks-engine-covered-fill-image~.block-editor-block-list__block.blocks-engine-image-covering-layer{position:static!important;inset:auto!important}';
}
