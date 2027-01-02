<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ResolvedPatternStyle;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EmptyElementFootprint;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Closure;
use DOMElement;

/** Explicit transformer collaborator surface for {@see ButtonElementConverter}. */
final class ButtonElementContext
{
    use ResolvedPatternStyle;

    public function __construct(
        private readonly Closure $isReplacedSearchClusterControl,
        private readonly PatternTreeConverter $tree,
        private readonly Closure $convertButton,
        private readonly ?RuntimeDomTargets $runtimeDomTargets = null,
        private readonly ?Closure $runtimeButton = null,
        private readonly ?Closure $convertButtonWrapperGroup = null,
        private readonly ?Closure $imageMinimumPixelSize = null,
        private readonly ?StyleResolver $styleResolver = null,
        private readonly ?EmptyElementFootprint $emptyElementFootprint = null
    ) {
    }

    public function isReplacedSearchClusterControl(DOMElement $element): bool
    {
        return ($this->isReplacedSearchClusterControl)($element);
    }

    /** @param array<int, array<string, mixed>> $fallbacks @return array<string, mixed>|null */
    public function convertButtonWrapperGroup(DOMElement $element, array &$fallbacks): ?array
    {
        return $this->convertButtonWrapperGroup instanceof Closure ? ($this->convertButtonWrapperGroup)($element, $fallbacks) : null;
    }

    /** @param array<int, array<string, mixed>> $fallbacks @return array<int, array<string, mixed>> */
    public function convertChildren(DOMElement $element, array &$fallbacks, bool $captureUnsupported): array
    {
        return $this->tree->children($element, $fallbacks, $captureUnsupported);
    }

    /** @return array<string, mixed>|null */
    public function convertButton(DOMElement $element): ?array
    {
        return ($this->convertButton)($element);
    }

    /** Whether a textless subtree is drawn by its own boxes or generated boxes. */
    public function isDrawnByStyles(DOMElement $element): bool
    {
        return true === $this->emptyElementFootprint?->subtreeIsDrawnByStyles($element);
    }

    public function isRuntimeDomTarget(DOMElement $element): bool
    {
        return true === $this->runtimeDomTargets?->isRuntimeDomTarget($element);
    }

    /** @return array<string, mixed>|null */
    public function runtimeButton(DOMElement $element, bool $iconOnlyArtwork = false): ?array
    {
        return $this->runtimeButton instanceof Closure ? ($this->runtimeButton)($element, $iconOnlyArtwork) : null;
    }

    /**
     * The image's guaranteed minimum used size in CSS pixels per bounded axis,
     * or null when the transformer supplies no style resolution.
     *
     * @return array{width: ?float, height: ?float}|null
     */
    public function imageMinimumPixelSize(DOMElement $image): ?array
    {
        return $this->imageMinimumPixelSize instanceof Closure ? ($this->imageMinimumPixelSize)($image) : null;
    }
}
