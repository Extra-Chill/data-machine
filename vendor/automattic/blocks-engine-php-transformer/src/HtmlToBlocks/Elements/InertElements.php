<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceElementVisibility;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMDocument;
use DOMElement;

/**
 * Recognizes source elements that are inert on the page: runtime media
 * placeholders that never paint, and hidden SVG sprite stores that only
 * other SVG content consumes.
 */
final class InertElements implements ElementConverter
{
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly SourceElementVisibility $sourceVisibility,
        private readonly RuntimeIslandAnalyzer $runtimeIslands
    ) {
    }

    /**
     * Omits an inert runtime media placeholder: it renders nothing until a script fills it.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        return $this->isInertRuntimeMediaPlaceholder($element) ? ConversionOutcome::handled(null) : ConversionOutcome::unhandled();
    }

    public function isInertRuntimeMediaPlaceholder(DOMElement $element): bool
    {
        if ( ! $this->sourceElementClassifier->isRuntimeMediaSurfaceElement($element)
            || ! str_contains(strtolower($element->tagName), '-')
            || '' !== trim($element->textContent ?? '')
        ) {
            return false;
        }

        foreach ( SourceDom::subtreeElements($element) as $candidate ) {
            if ( ! $candidate instanceof DOMElement
                || ! $this->runtimeIslands->isSafeTransparentCustomElement($candidate)
                || '' !== trim(SourceDom::attr($candidate, 'role'))
                || '' !== trim(SourceDom::attr($candidate, 'aria-label'))
            ) {
                return false;
            }

            foreach ( array( 'src', 'srcset', 'href', 'data-src', 'data-url' ) as $attribute ) {
                if ( '' !== trim(SourceDom::attr($candidate, $attribute)) ) {
                    return false;
                }
            }

            foreach ( $candidate->attributes as $attribute ) {
                // Capture evidence (box-tree node ids, geometry ids) is not source runtime configuration.
                $name = strtolower($attribute->name);
                if ( BoxTree::isEvidenceAttribute($name) || str_starts_with($name, CaptureEvidence::ATTRIBUTE_PREFIX) ) {
                    continue;
                }
                if ( str_starts_with($name, 'data-') && '' !== trim($attribute->value) ) {
                    return false;
                }
            }

            if ( $candidate !== $element && ! $this->sourceElementClassifier->isStructuralTransparentCustomWrapperChild($candidate) ) {
                return false;
            }
        }

        return true;
    }

    public function isInertHiddenSvgStorage(DOMElement $element): bool
    {
        if (SourceDom::isDefinitionsOnlySvg($element) && $this->isClippedOutOfFlowStore($element)
            && !$this->runtimeIslands->isRuntimeDomTarget($element)
            && SourceDom::isUnreferencedDefinitionsSvg($element, true)) {
            return true;
        }

        $isDomStore = $element->hasAttribute('data-dom-store');
        if ( ! $this->sourceVisibility->startsHidden($element)
            || (! $isDomStore && (
                $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, 'layout')
                || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, 'visibility')
                || $this->styleResolver->conditionalStyle()->hasConditionalStyleFamily($element, 'opacity')
            ))
            || '' !== trim(SourceDom::attr($element, 'aria-label'))
            || '' !== trim(SourceDom::attr($element, 'aria-labelledby'))
            || '' !== trim(SourceDom::attr($element, 'title'))
            || ! $this->sourceElementClassifier->hasOnlySvgDefinitions($element)
            || $this->hiddenSvgStoreHasNonSvgConsumer($element) ) {
            return false;
        }

        return true;
    }

    /** A definition library hidden by author CSS, not by inline dimensions. */
    private function isClippedOutOfFlowStore(DOMElement $element): bool
    {
        $declarations = $this->styleResolver->authorViewport->reference($element, array('position', 'clip-path', 'animation', 'animation-name'));
        if (!in_array(CssValueInspector::comparable($declarations['position'] ?? ''), array('absolute', 'fixed'), true)
            || !in_array(CssValueInspector::comparable($declarations['clip-path'] ?? ''), array('inset(50%)', 'inset(100%)'), true)) {
            return false;
        }

        $properties = array('position', 'clip-path', 'all', 'animation', 'animation-name');
        if ($this->styleResolver->conditionalStyle()->hasConditionalDeclarationForProperties($element, $properties)
            || 'none' !== CssValueInspector::comparable($declarations['animation-name'] ?? $declarations['animation'] ?? 'none')) {
            return false;
        }
        foreach ($properties as $property) {
            if ($this->styleResolver->hasStateStyleFamily($element, $property)) {
                return false;
            }
        }

        return true;
    }

    /** @var \SplObjectStorage<DOMDocument,array{array<string|int,array{int,int}>,\SplObjectStorage<DOMElement,array{int,int}>}>|null */
    private ?\SplObjectStorage $fragmentConsumers = null;

    /** @var \SplObjectStorage<DOMElement,bool>|null */
    private ?\SplObjectStorage $storeConsumers = null;

    private function hiddenSvgStoreHasNonSvgConsumer(DOMElement $store): bool
    {
        $memo = $this->storeConsumers ??= new \SplObjectStorage();
        if (isset($memo[$store])) return $memo[$store];
        $document = $store->ownerDocument;
        if (!$document instanceof DOMDocument) return false;
        $cache = $this->fragmentConsumers ??= new \SplObjectStorage();
        if (!isset($cache[$document])) $cache[$document] = $this->fragmentConsumerIndex($document);
        [$index, $svgRanges] = $cache[$document];
        if (!isset($svgRanges[$store])) return $memo[$store] = false;
        [$first, $last] = $svgRanges[$store];
        foreach ($store->getElementsByTagName('*') as $definition) {
            $id = trim(SourceDom::attr($definition, 'id'));
            if ('' !== $id && isset($index[$id]) && ($index[$id][0] < $first || $index[$id][1] > $last)) {
                return $memo[$store] = true;
            }
        }
        return $memo[$store] = false;
    }

    /** @return array{array<string|int,array{int,int}>,\SplObjectStorage<DOMElement,array{int,int}>} */
    private function fragmentConsumerIndex(DOMDocument $document): array
    {
        // A subtree is one contiguous interval in document order. Only the
        // first and last occurrence of each reference matter for containment.
        $index = array();
        $svgRanges = new \SplObjectStorage();
        $position = 0;
        $url = 'url\(\s*["\']?#([^\s"\'()]+)["\']?\s*\)';
        $walk = static function (DOMElement $node, bool $svg) use (&$walk, &$index, &$position, $svgRanges, $url): void {
            $tag = strtolower($node->tagName);
            $svg = $svg || 'svg' === $tag;
            $start = ++$position;
            $record = static function (string $value, string $pattern) use (&$index, $start): void {
                if (!preg_match_all($pattern, $value, $matches, PREG_SET_ORDER)) return;
                foreach ($matches as $match) {
                    $id = '' !== $match[1] ? $match[1] : $match[2];
                    $index[$id] = array($index[$id][0] ?? $start, $start);
                }
            };
            if (!$svg) foreach ($node->attributes as $attribute) {
                $record($attribute->value, '/(?:^|[\s,(])(?:' . $url . '|#([^\s,)]+)(?=$|[\s,)]))/');
            }
            if ('style' === $tag) $record($node->textContent ?? '', '/' . $url . '/');
            for ($child = $node->firstElementChild; null !== $child; $child = $child->nextElementSibling) $walk($child, $svg);
            if ('svg' === $tag) $svgRanges[$node] = array($start, $position);
        };
        foreach ($document->childNodes as $root) {
            if ($root instanceof DOMElement) $walk($root, false);
        }
        return array($index, $svgRanges);
    }
}
