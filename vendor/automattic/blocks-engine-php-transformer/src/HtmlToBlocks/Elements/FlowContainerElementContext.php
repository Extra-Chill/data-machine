<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorLayoutOwnership;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Closure;
use DOMElement;

/** Explicit transformer collaborator surface for {@see FlowContainerElementConverter}. */
final class FlowContainerElementContext
{
    public function __construct(
        private readonly Closure $runtimeAppShellBlock,
        private readonly PatternTreeConverter $tree,
        public readonly AuthorLayoutOwnership $authorLayoutOwnership,
        private readonly RuntimeDomTargets $runtimeDomTargets,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly Closure $paragraphBlockFromInlineContentWrapper,
        private readonly Closure $iconLabelRowParagraph,
        private readonly Closure $inlineAddressableRunGroupBlock,
        private readonly Closure $proofBackedWrapperCoalescing,
        private readonly Closure $isInertEmptyElement,
        private readonly PatternContext $patternContext,
        private readonly Closure $visualTextWrapperBlock,
        private readonly Closure $coalescedSingleGroupWrapper,
        private readonly Closure $withImageLine,
        private readonly Closure $wrapperDisposition,
        private readonly Closure $wrapperRetentionRefusals
    ) {
    }

    /** @param array<int, array<string, mixed>> $fallbacks @return array<string, mixed>|null */
    public function runtimeAppShellBlock(DOMElement $element, array &$fallbacks): ?array { return ($this->runtimeAppShellBlock)($element, $fallbacks); }
    /** @param array<int, array<string, mixed>> $fallbacks @param array<int, class-string> $patterns @return array<string, mixed>|null */
    public function recognizePatterns(DOMElement $element, array &$fallbacks, array $patterns): ?array { return $this->tree->patterns($element, $fallbacks, $patterns); }

    public function hasMultipleRuntimeInlineTextTargets(DOMElement $element): bool
    {
        if ( ! ShellLandmarkPolicy::isInlineContentWrapperTag($element->tagName) || ! $this->sourceElementClassifier->hasOnlyPhrasingChildren($element) ) {
            return false;
        }

        $targets = 0;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( $this->runtimeDomTargets->isRuntimeDomTarget($child) ) {
                ++$targets;
            }
        }

        return 1 < $targets;
    }

    /** @return array<string, mixed>|null */
    public function paragraphBlockFromInlineContentWrapper(DOMElement $element): ?array { return ($this->paragraphBlockFromInlineContentWrapper)($element); }
    /** @return array<string, mixed>|null */
    public function iconLabelRowParagraph(DOMElement $element): ?array { return ($this->iconLabelRowParagraph)($element); }
    /** @return array<string, mixed>|null */
    public function inlineAddressableRunGroupBlock(DOMElement $element): ?array { return ($this->inlineAddressableRunGroupBlock)($element); }
    /** @param array<int, array<string, mixed>> $fallbacks @return array<string, mixed>|null */
    public function proofBackedWrapperCoalescing(DOMElement $element, array &$fallbacks): ?array { return ($this->proofBackedWrapperCoalescing)($element, $fallbacks); }
    public function isInertEmptyElement(DOMElement $element): bool { return ($this->isInertEmptyElement)($element); }

    public function patternContext(): PatternContext { return $this->patternContext; }
    /** @return array<string, mixed>|null */
    public function visualTextWrapperBlock(DOMElement $element): ?array { return ($this->visualTextWrapperBlock)($element); }
    /** @param array<int, array<string, mixed>> $fallbacks @return array<int, array<string, mixed>> */
    public function convertChildren(DOMElement $element, array &$fallbacks): array { return $this->tree->children($element, $fallbacks, true); }

    /** @param array<string, mixed> $child @return array<string, mixed>|null */
    public function coalescedSingleGroupWrapper(DOMElement $element, array $child): ?array { return ($this->coalescedSingleGroupWrapper)($element, $child); }
    /** @param array<string, mixed> $block @return array<string, mixed> */
    public function withImageLine(DOMElement $wrapper, array $block): array { return ($this->withImageLine)($wrapper, $block); }
    public function wrapperDisposition(DOMElement $element, ?string $asTag = null): WrapperDisposition { return ($this->wrapperDisposition)($element, $asTag); }
    /** @param Closure(): bool $isAuthorOwnedLayoutChild @return list<string> */
    public function wrapperRetentionRefusals(DOMElement $element, Closure $isAuthorOwnedLayoutChild): array { return ($this->wrapperRetentionRefusals)($element, $isAuthorOwnedLayoutChild); }

}
