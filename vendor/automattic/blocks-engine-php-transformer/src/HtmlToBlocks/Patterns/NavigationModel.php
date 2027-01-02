<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleRecognition;
use DOMElement;

/**
 * Read-only source facts shared by the inline menu and its projections.
 * The DOM nodes are source references, not owned copies. The mirror can use
 * a different opener and breakpoint without building a second model.
 */
final readonly class NavigationModel
{
    /**
     * @param list<DOMElement> $rows Source list rows in document order, or the root for a listless menu.
     * @param list<DOMElement> $items Source destination anchors, in document order.
     * @param list<DOMElement> $controlledPanelBoxes Outer to inner, excluding the root.
     * @param list<DOMElement> $mirrorPanelBoxes
     * @param array<string, array{panel: ?DOMElement, breakpoint: ?float}> $mirrorSlots Keyed by source control path.
     * @param 'never'|'mobile' $mirrorOverlayMode
     * @param array<string, 'mobile'|'always'> $projectedOverlayModes Keyed by source control path.
     * @param 'never'|'mobile' $overlayMode Inline overlay policy before the retained-panel guard.
     * @param array{source: DOMElement, breakpoint: float}|null $expandedMobile
     * @param array{source: DOMElement, breakpoint: float}|null $mirrorExpandedMobile
     */
    public function __construct(
        public DOMElement $landmark,
        public ?DOMElement $listSource,
        public array $rows,
        public array $items,
        public ?NavigationToggleRecognition $toggle,
        public ?NavigationToggleRecognition $mirrorToggle,
        public ?DOMElement $panel,
        public array $mirrorSlots,
        public array $controlledPanelBoxes,
        public array $mirrorPanelBoxes,
        public string $overlayMode,
        public string $mirrorOverlayMode,
        public array $projectedOverlayModes,
        public ?float $collapseBreakpoint,
        public ?float $mirrorToggleBreakpoint,
        public ?float $mirrorBreakpoint,
        public bool $hasEquivalentVariant,
        public bool $keepsSourcePanel,
        public ?array $expandedMobile,
        public ?array $mirrorExpandedMobile
    ) {
    }
}
