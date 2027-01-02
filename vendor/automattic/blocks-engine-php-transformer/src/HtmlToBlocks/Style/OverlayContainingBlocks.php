<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use DOMElement;

/** Keep fixed native overlays viewport-sized, without changing closed headers. */
final class OverlayContainingBlocks
{
    private const PROPERTIES = array('backdrop-filter', '-webkit-backdrop-filter', 'filter', 'transform', 'translate', 'rotate', 'scale', 'perspective', 'contain', 'will-change');

    /** @param DOMElement $slot The source element whose place core/navigation renders in. */
    public static function release(HtmlTransformerSession $session, StyleResolver $styleResolver, DOMElement $slot): void
    {
        for ($ancestor = $slot->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            // The overlay opens at phone widths, where a header can differ.
            $author = array(
                $styleResolver->authorViewport->reference($ancestor, self::PROPERTIES),
                $styleResolver->authorViewport->collapsed($ancestor, self::PROPERTIES),
            );
            // An inline value is restated in the theme as an important rule.
            $inline = SourceDeclarations::inline($ancestor);
            $resets = array();
            foreach ($author as $values) {
                foreach ($values as $property => $value) {
                    $value = strtolower(trim($value));
                    if (in_array($value, array('', 'none', 'normal', 'auto', 'initial', 'inherit', 'unset', 'revert', 'revert-layer'), true)) continue;
                    if ('contain' === $property && !preg_match('/\b(?:paint|layout|strict|content)\b/', $value)) continue;
                    if ('will-change' === $property && !array_intersect(preg_split('/[\s,]+/', $value) ?: array(), array_diff(self::PROPERTIES, array('will-change')))) continue;
                    // will-change has no `none` value; auto removes its containing block.
                    $resets[$property] = ('will-change' === $property ? 'auto' : 'none') . (isset($inline[$property]) ? '!important' : '');
                }
            }
            if (array() === $resets) continue;

            $marker = $session->authorSelectorProjectionState()->ensureSemanticMarker($ancestor->getNodePath() ?? '');
            $session->generatedSupportStylesheetState()->registerNativeNavigationOverlay(
                $marker,
                EngineSupportCss::responsiveOverlayContainingBlockRule($marker, $resets)
            );
        }
    }
}
