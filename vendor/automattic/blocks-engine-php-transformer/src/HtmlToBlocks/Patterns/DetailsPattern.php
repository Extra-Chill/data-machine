<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedPanelClassProjector;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DisclosureControlPresentation;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use DOMElement;

final class DetailsPattern implements PatternRecognizerInterface
{
    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock
    ) {
    }

    use PatternDomHelpersTrait;

    public function recognize(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
    {
        $converter = $context->recursiveConverter();
        if ( ! $converter instanceof PatternTreeConverter ) {
            return null;
        }

        $fallbacks = array();
        if ( 'details' === strtolower($element->tagName) ) {
            $block = $this->match(
                $element,
                $fallbacks,
                function (DOMElement $sourceElement, array &$sourceFallbacks, array $excludedTags) use ($converter): array {
                    return $converter->childrenWithoutTags($sourceElement, $sourceFallbacks, $excludedTags);
                },
                $context->presentationAttributes(...),
                $context->richTextContent(...),
                $this->createBlock->createBlock(...),
                $this->summaryMarker($element, $context)
            );
        } else {
            $block = $this->matchDisclosure(
                $element,
                function (DOMElement $sourceElement) use ($converter, &$fallbacks): array {
                    return $converter->children($sourceElement, $fallbacks, true);
                },
                $context->presentationAttributes(...),
                // The toggle's markup becomes the summary; its icons keep their sprite symbols.
                fn (DOMElement $toggle): string => SourceDom::innerHtml(SourceDom::copyReferencedSvgDefinitions($this->copyWithImages($toggle, $context->replacedIconImages($toggle)))),
                $this->createBlock->createBlock(...),
                $context->disclosureSummaryMarker(...),
                static function (\DOMNode $sibling) use ($converter, &$fallbacks): array {
                    return $sibling instanceof DOMElement
                        ? array_filter(array( $converter->element($sibling, $fallbacks, true) ))
                        : $converter->text(trim($sibling->textContent ?? ''));
                },
                $context->renderedWithControl(...),
                $context->sourceElementStartsHidden(...)
            );
        }

        return null === $block ? null : new PatternRecognitionResult($block, $fallbacks);
    }

    /**
     * The source toggle's own box, resolved once so core/details can carry it.
     *
     * core's `<summary>` is emitted with no attributes, so the source element's
     * classes cannot ride along and the author rules that address them would
     * match nothing.
     */
    private function summaryMarker(DOMElement $element, PatternContext $context): string
    {
        $summary = SourceDom::firstChildElement($element, 'summary');

        return $summary instanceof DOMElement ? $context->disclosureSummaryMarker($summary) : '';
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @param callable(DOMElement, array<int, array<string, mixed>>&, array<int, string>): array<int, array<string, mixed>> $convertChildrenWithoutTags
     * @param callable(DOMElement): array<string, mixed> $presentationAttributes
     * @param callable(DOMElement): string $innerHtml
     * @param callable(string, array<string, mixed>, array<int, array<string, mixed>>, DOMElement|null): array<string, mixed> $createBlock
     * @return array<string, mixed>|null
     */
    public function match(DOMElement $element, array &$fallbacks, callable $convertChildrenWithoutTags, callable $presentationAttributes, callable $innerHtml, callable $createBlock, string $summaryMarker = ''): ?array
    {
        $summary = SourceDom::firstChildElement($element, 'summary');
        $children = $convertChildrenWithoutTags($element, $fallbacks, array( 'summary' ));
        if ( null === $summary && array() === $children ) {
            return null;
        }

        $summaryHtml = $summary instanceof DOMElement ? $innerHtml($summary) : '';
        if ($summary instanceof DOMElement && '' === trim(strip_tags($summaryHtml))) {
            $label = $this->summaryLabel($element, $summary);
            if ('' !== $label) {
                $summaryHtml .= SourceDom::visuallyHiddenLabel($label);
            }
        }
        if ($summary instanceof DOMElement) {
            $summaryHtml = $this->summaryContentCarrier($summary, $summaryHtml, '' !== $summaryMarker);
        }

        $attrs = array_merge($presentationAttributes($element), array(
            'summary'     => $summaryHtml,
            'showContent' => $element->hasAttribute('open') ? true : '',
        ));
        if ( '' !== $summaryMarker ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $summaryMarker);
        }

        return $createBlock('core/details', array_filter($attrs, static fn ($value): bool => '' !== $value), $children, $element);
    }

    /** Accessible names are source evidence; never invent a generic toggle label. */
    private function summaryLabel(DOMElement $details, DOMElement $summary): string
    {
        $label = $this->accessibleName($summary);
        if ('' !== $label) return $label;
        $label = trim($summary->getAttribute(CaptureEvidence::DISCLOSURE_LABEL));
        if ('' !== $label) return $label;

        $panels = array();
        foreach (SourceDom::tokens($summary->getAttribute('aria-controls')) as $id) {
            $panel = $summary->ownerDocument?->getElementById($id);
            if ($panel instanceof DOMElement) $panels[] = $panel;
        }
        foreach ($details->childNodes as $child) {
            if ($child instanceof DOMElement && !$child->isSameNode($summary)) $panels[] = $child;
        }
        foreach ($panels as $panel) {
            if (!in_array(SourceDom::role($panel), array('dialog', 'region'), true)) continue;
            $label = $this->accessibleName($panel);
            if ('' !== $label) return $label;
        }
        return '';
    }

    private function accessibleName(DOMElement $element): string
    {
        $label = trim($element->getAttribute('aria-label'));
        if ('' !== $label) return $label;
        $parts = array();
        foreach (SourceDom::tokens($element->getAttribute('aria-labelledby')) as $id) {
            $target = $element->ownerDocument?->getElementById($id);
            $text = trim($target?->textContent ?? '');
            if ('' !== $text) $parts[] = $text;
        }
        return implode(' ', $parts);
    }

    /**
     * core/details saves a bare summary, but source CSS often addresses the
     * summary's classes and responsive data attributes. Keep those safe styling
     * hooks on its content rather than changing core's saved summary shape.
     */
    private function summaryContentCarrier(DOMElement $summary, string $html, bool $hasPresentationMarker): string
    {
        $attributes = array();
        foreach (SourceDom::htmlAttributes($summary) as $name => $value) {
            $lowerName = strtolower($name);
            if ('class' === $lowerName || 'style' === $lowerName || 'title' === $lowerName || (str_starts_with($lowerName, 'data-') && !str_starts_with($lowerName, 'data-wp-'))) {
                $attributes[$name] = $value;
            }
        }

        if ( array() === $attributes || '' === $html ) {
            return $html;
        }
        // Keep the source control's styling hooks and interactive paint on one
        // carrier. The native summary retains semantic/click ownership and its
        // list-item box; generated presentation keeps native marker labels inline.
        // Button/flex-like controls retain their authored carrier layout instead.
        if ( $hasPresentationMarker ) {
            $attributes['class'] = SourceDom::mergeClassNames((string) ($attributes['class'] ?? ''), DisclosureControlPresentation::SUMMARY_CONTENT_CARRIER_CLASS);
        }
        // An icon-only carrier must itself be a registered RichText format.
        $tag = '' === strip_tags($html) ? 'mark' : 'span';
        if ('mark' === $tag) $attributes['role'] = 'none';
        return '<' . $tag . SourceDom::htmlAttributeString($attributes) . '>' . $html . '</' . $tag . '>';
    }

    /**
     * Recognize a generic accordion/disclosure widget that is NOT a native
     * `<details>` in the source and convert it to `core/details` so the
     * show/hide behavior is carried by the native disclosure block instead of
     * being lost as dead JavaScript.
     *
     * Recognition is purely STRUCTURAL/semantic — it keys off the WAI-ARIA
     * disclosure shape (a single toggle control carrying `aria-expanded` and/or
     * `aria-controls`, plus an associated collapsible region) and never off any
     * class string such as `faq-*`. A plain heading followed by text — with no
     * toggle control, aria-expanded, or aria-controls — is not a disclosure and
     * is intentionally left untouched. Multi-item accordions are handled earlier
     * by the dedicated accordion recognizer (`core/accordion`); this only fires
     * for a single leftover disclosure widget.
     *
     * @param callable(DOMElement): array<int, array<string, mixed>> $convertChildren
     * @param callable(DOMElement): array<string, mixed> $presentationAttributes
     * @param callable(DOMElement): string $innerHtml
     * @param callable(string, array<string, mixed>, array<int, array<string, mixed>>, DOMElement|null): array<string, mixed> $createBlock
     * @param (callable(DOMElement, DOMElement, bool): string)|null $summaryMarker The marker of the toggle, its header, and whether the panel precedes them.
     * @param (callable(\DOMNode): array<int, array<string, mixed>>)|null $convertSibling Lowers content beside the disclosure.
     * @param (callable(DOMElement, DOMElement, DOMElement): bool)|null $panelRendered Whether the capture painted the panel wherever it painted its toggle.
     * @param (callable(DOMElement): bool)|null $startsHidden Whether the source keeps an element undisplayed.
     * @return array<string, mixed>|null
     */
    public function matchDisclosure(DOMElement $element, callable $convertChildren, callable $presentationAttributes, callable $innerHtml, callable $createBlock, ?callable $summaryMarker = null, ?callable $convertSibling = null, ?callable $panelRendered = null, ?callable $startsHidden = null): ?array
    {
        if ( $this->hasRuntimeHeavyDescendant($element) ) {
            return null;
        }

        $toggles = $this->disclosureToggles($element);
        $standIn = null === $startsHidden ? null : $this->standInToggle($toggles, $startsHidden);
        if ( $standIn instanceof DOMElement ) {
            $toggles = array_values(array_filter($toggles, static fn (DOMElement $candidate): bool => ! $candidate->isSameNode($standIn)));
        }
        if ( 1 !== count($toggles) ) {
            return null;
        }

        $toggle = $toggles[0];

        $summaryHtml = $innerHtml($toggle);
        if ( '' === trim(strip_tags($summaryHtml)) ) {
            // The stand-in proves what an icon-only toggle opens; its own
            // accessible name is then the summary's label.
            $label = $standIn instanceof DOMElement ? $this->accessibleName($toggle) : '';
            if ( '' === $label ) {
                return null;
            }
            $summaryHtml .= SourceDom::visuallyHiddenLabel($label);
        }

        $header = $this->headerForToggle($element, $toggle);
        if ( ! $header instanceof DOMElement || ! $this->isBoundedDisclosureHeader($header, $toggle) ) {
            return null;
        }

        $panel = $standIn instanceof DOMElement
            ? SourceDom::controlledPanel($standIn, $element)
            : $this->disclosurePanel($element, $toggle, $header);
        if ( ! $panel instanceof DOMElement || $this->isNavigationLandmark($panel) ) {
            return null;
        }
        // A projected captured dialog replaces the capture's disclosure
        // runtime, which also closes on Escape, keeps aria-expanded and
        // replays ancestor bindings. core/details expresses none of that, so
        // the native dialog block keeps the panel.
        if ( 'true' === $panel->getAttribute('data-blocks-engine-captured-dialog') ) {
            return null;
        }
        // A modal has a distinct focus/close contract. Native details cannot
        // replace that behavior or consume the source's runtime binding.
        if ( $this->opensDialog($toggle, $panel) ) {
            return null;
        }

        // A toggle one device alone has folds content every device stores once.
        $device = EngineMarker::onlyDeviceWithin($toggle, $element);
        if ( '' !== $device && '' !== EngineMarker::onlyDeviceWithin($panel, $element) ) {
            $device = '';
        }

        $panelBranch = $this->headerForToggle($element, $panel);
        if ( ! $panelBranch instanceof DOMElement || $this->hasContentBesides($panelBranch, $panel) ) {
            return null;
        }

        $concealed = 'false' === strtolower($this->trimmedAttribute($toggle, 'aria-expanded')) ? $this->revealPanelContent($panel) : array();
        $panelBlocks = $convertChildren($panel);
        if ( array() === $panelBlocks ) {
            foreach ( $concealed as list($wrapper, $style) ) {
                $wrapper->setAttribute('style', $style);
            }
            return null;
        }

        // Content beside the toggle and its panel is not part of the
        // disclosure. It stays at its source position around the details.
        $before = array();
        $after = array();
        $passedHeader = false;
        foreach ( null === $convertSibling ? array() : iterator_to_array($element->childNodes, false) as $sibling ) {
            if ( $sibling->isSameNode($header) ) {
                $passedHeader = true;
            } elseif ( ! $sibling->isSameNode($panelBranch) && $this->isSiblingContent($sibling) ) {
                if ( $passedHeader ) {
                    array_push($after, ...$convertSibling($sibling));
                } else {
                    array_push($before, ...$convertSibling($sibling));
                }
            }
        }
        $hasSiblings = array() !== $before || array() !== $after;

        // Unlike an accordion heading, details has no separate icon slot. Keep
        // the whole trigger, with safe styling hooks on core's content carrier.
        // core/details always saves its summary first. A toggle the source
        // places after its panel is put back below it by the marker's rules.
        $marker = null !== $summaryMarker ? $summaryMarker($toggle, $header, self::precedes($panelBranch, $header)) : '';
        $attrs = $hasSiblings ? array() : $presentationAttributes($element);
        $attrs['summary'] = $this->summaryContentCarrier($toggle, $summaryHtml, '' !== $marker);
        if ( '' !== $marker ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $marker);
        }
        // `aria-expanded` is what the page says; the captured box is what the
        // reader saw. A panel that starts open under a toggle still saying
        // "false" must not become a closed block that hides its content.
        if ( null !== $panelRendered && $panelRendered($panel, $toggle, $element) ) {
            $attrs['showContent'] = true;
        }
        if ( '' !== $device ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), EngineMarker::DEVICE_DISCLOSURE_CLASS_PREFIX . $device);
            // The block states what the default document shows. The theme
            // closes it on the device whose toggle says it starts closed.
            if ( ! isset($attrs['showContent']) ) {
                $attrs['showContent'] = 'desktop' !== $device ? true : '';
                $attrs['metadata'] = array_merge(ArrayField::array($attrs, 'metadata'), array( RenderMetadataVocabulary::DEVICE_DISCLOSURE => $device ));
            }
        }

        $details = $createBlock('core/details', array_filter($attrs, static fn ($value): bool => '' !== $value), $panelBlocks, $hasSiblings ? null : $element);

        return $hasSiblings
            ? $createBlock('core/group', $presentationAttributes($element), array( ...$before, $details, ...$after ), $element)
            : $details;
    }

    /** Whether an element comes before one of its siblings. */
    private static function precedes(DOMElement $element, DOMElement $sibling): bool
    {
        for ( $node = $element->nextSibling; null !== $node; $node = $node->nextSibling ) {
            if ( $node->isSameNode($sibling) ) return true;
        }

        return false;
    }

    /** Whether a wrapper around the panel also holds content the panel does not. */
    private function hasContentBesides(DOMElement $wrapper, DOMElement $panel): bool
    {
        for ( $node = $panel; ! $node->isSameNode($wrapper) && $node->parentNode instanceof DOMElement; $node = $node->parentNode ) {
            foreach ( $node->parentNode->childNodes as $sibling ) {
                if ( ! $sibling->isSameNode($node) && $this->isSiblingContent($sibling) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, DOMElement>
     */
    private function disclosureToggles(DOMElement $element): array
    {
        $toggles = array();
        foreach ( $element->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && $this->isDisclosureToggle($candidate) ) {
                $toggles[] = $candidate;
            }
        }

        return $toggles;
    }

    /**
     * The empty, undisplayed trigger a collapse library renders when the page
     * supplies its own button. It names the panel; the page's button, which
     * names none, is the control the reader sees.
     *
     * @param array<int, DOMElement> $toggles
     * @param callable(DOMElement): bool $startsHidden
     */
    private function standInToggle(array $toggles, callable $startsHidden): ?DOMElement
    {
        if ( 2 !== count($toggles) ) {
            return null;
        }
        foreach ( array( $toggles, array_reverse($toggles) ) as [$standIn, $control] ) {
            if (
                '' !== $this->trimmedAttribute($standIn, 'aria-controls')
                && '' === $this->trimmedAttribute($control, 'aria-controls')
                && ! $this->isSiblingContent($standIn)
                && $startsHidden($standIn)
                && ! $startsHidden($control)
            ) {
                return $standIn;
            }
        }

        return null;
    }

    /**
     * A toggle control carries explicit disclosure semantics: an
     * `aria-expanded` state, or a button-like control that points at the region
     * it reveals via `aria-controls`.
     */
    private function isDisclosureToggle(DOMElement $element): bool
    {
        // Its panel shows some content at rest, which a closed details would hide.
        if ( CapturedPanelClassProjector::keepsPanelVisible($element) ) {
            return false;
        }

        if ( $element->hasAttribute('aria-expanded') ) {
            return true;
        }

        if ( ! $element->hasAttribute('aria-controls') ) {
            return false;
        }

        $tagName = strtolower($element->tagName);
        $role = strtolower($this->trimmedAttribute($element, 'role'));

        return 'button' === $tagName || 'summary' === $tagName || 'button' === $role
            || ( 'a' === $tagName && 'button' === $role );
    }

    /**
     * The collapsible region the toggle reveals: the element the toggle
     * names, otherwise the toggle header's next sibling region.
     */
    private function disclosurePanel(DOMElement $element, DOMElement $toggle, DOMElement $header): ?DOMElement
    {
        $controlled = SourceDom::controlledPanel($toggle, $element);
        if ( $controlled instanceof DOMElement && ! SourceDom::elementContains($header, $controlled) ) {
            return $controlled;
        }

        for ( $node = $header->nextSibling; null !== $node; $node = $node->nextSibling ) {
            if ( $node instanceof DOMElement && $this->isCollapsibleRegion($node) ) {
                return $node;
            }
        }

        return null;
    }

    private function isCollapsibleRegion(DOMElement $element): bool
    {
        return $element->hasAttribute('hidden') || 'region' === strtolower($this->trimmedAttribute($element, 'role'));
    }

    /**
     * The ancestor-or-self of the toggle that is a direct child of the widget
     * container — the clickable header whose text becomes the summary. Also
     * finds the direct child holding the panel.
     */
    private function headerForToggle(DOMElement $element, DOMElement $toggle): ?DOMElement
    {
        for ( $node = $toggle; $node instanceof DOMElement; $node = $node->parentNode ) {
            $parent = $node->parentNode;
            if ( $parent instanceof DOMElement && $parent->isSameNode($element) ) {
                return $node;
            }
        }

        return null;
    }

    /**
     * A disclosure header may wrap its toggle (for example in a heading), but
     * must not also contain unrelated page-content branches that would be lost
     * when the widget is folded into one details block.
     */
    private function isBoundedDisclosureHeader(DOMElement $header, DOMElement $toggle): bool
    {
        foreach ( $header->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && ! SourceDom::elementContains($candidate, $toggle) && ! SourceDom::elementContains($toggle, $candidate) ) {
                return false;
            }
        }

        return true;
    }

    private function isNavigationLandmark(DOMElement $element): bool
    {
        return 'nav' === strtolower($element->tagName) || 'navigation' === strtolower($this->trimmedAttribute($element, 'role'));
    }

}
