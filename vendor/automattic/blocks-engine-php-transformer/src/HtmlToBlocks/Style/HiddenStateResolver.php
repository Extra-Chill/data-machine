<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;

/**
 * Resolves source hidden and revealed states and repairs frozen states for the editor.
 */
final class HiddenStateResolver
{
    private ?ClosedStateNormalizer $closedStateNormalizer = null;

    /** @var \WeakMap<\DOMDocument, list<DOMElement>>|null */
    private ?\WeakMap $unrepairableElements = null;

    /**
     * @param Closure(): ConditionalStyleResolver $conditionalStyle
     * @param Closure(): InlineStyleResolver $inlineStyle
     * @param Closure(string): bool $isSupportedCssSelector
     */
    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolutionContext $context,
        private readonly SourceCascade $cascade,
        private readonly Closure $conditionalStyle,
        private readonly Closure $inlineStyle,
        private readonly Closure $isSupportedCssSelector
    ) {
    }

    /**
     * Carry a replaced counter's viewport visibility without removing its live
     * announcements from the accessibility tree. The marker belongs to its owner.
     */
    public function liveRegionVisibilityClassName(DOMElement $element): string
    {
        $display = ($this->conditionalStyle)()->declaredPresentation($element, 'display');
        $inline = SourceDeclarations::inline($element);
        $rules = array('' => $inline['display'] ?? $display->base());
        if (!isset($inline['display'])) $rules += $display->conditional();
        if (array('' => '') === $rules) return '';

        $marker = $this->session->layoutGeometryState()->allocateCarrier('live-region-visibility' . serialize($rules));
        $stylesheet = '';
        foreach ($rules as $conditions => $value) {
            $hidden = 'none' === CssValueInspector::comparable($value);
            $css = '.' . $marker . '>[aria-live]{' . ($hidden
                ? 'position:absolute!important;width:1px!important;height:1px!important;margin:-1px!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important'
                : 'position:static!important;width:auto!important;height:auto!important;margin:0!important;overflow:visible!important;clip:auto!important;white-space:normal!important') . '}';
            if ('' !== $conditions) $css = $conditions . '{' . $css . str_repeat('}', substr_count($conditions, '{') + 1);
            $stylesheet .= $css;
        }
        $this->session->layoutGeometryState()->registerRule($marker, $stylesheet);
        return $marker;
    }

    /**
     * Whether the author clips the element's box out of sight, as a
     * screen-reader-only label is, judged by the last value the author states
     * for each clipping property.
     */
    public function isVisuallyClippedBox(DOMElement $element): bool
    {
        return CssValueInspector::isVisuallyClippedBox(array_map(
            static fn (array $values): string => (string) end($values),
            ($this->conditionalStyle)()->authorDeclaredValuesAtAnyViewport($element, array( 'position', 'overflow', 'width', 'height', 'clip', 'clip-path' ))
        ));
    }

    /**
     * Remove JS-gated closed states from content-bearing or interactive
     * elements so they are not frozen permanently invisible (#259, #1353, #1354).
     * Decorative nodes keep their hidden declarations.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    public function stripFrozenHiddenState(DOMElement $element, array $declarations): array
    {
        if (
            array() === $declarations
            || $this->isDecorativeHiddenElement($element)
            || $this->isExplicitlyInactiveState($element)
            || $this->isHiddenPositionedLayer($element, $declarations)
            || $this->isInactiveCrossFadeFrame($element, $declarations)
            || $this->hasKeyboardFocusReveal($element, $declarations)
            || $this->session->authorSelectorProjectionState()->isRuntimeAttributePath(SourceDom::sourceElementIdentity($element))
            || $this->hasRetainedCaptureDialogTrigger($element)
            || $this->isNativeNavigationDropdownPanel($element)
            || ($this->declaresHiddenState($declarations) && $this->hasRevealedTwin($element))
        ) {
            return $declarations;
        }

        $responsiveDisplay = null;
        if (
            'none' === CssValueInspector::declared($declarations, 'display')
            && ($this->conditionalStyle)()->hasConditionalVisibleDisplay($element)
        ) {
            $responsiveDisplay = $declarations['display'];
            unset($declarations['display']);
        }

        // CSS state reveals survive import; only settle opacity when that
        // interaction is absent (for example, a script-driven entrance).
        $retainedOpacity = null;
        if ($this->hasCssOpacityReveal($element, $declarations)) {
            $retainedOpacity = $declarations['opacity'];
            unset($declarations['opacity']);
        }
        $normalized = $this->closedStateNormalizer()->strip($declarations, $this->sourceRevealProperties($element, $declarations));
        if (null !== $retainedOpacity) {
            $normalized['declarations']['opacity'] = $retainedOpacity;
        }
        if ( null !== $responsiveDisplay ) {
            $normalized['declarations']['display'] = $responsiveDisplay;
        }
        if ( array() !== $normalized['stripped'] ) {
            $this->session->transformationEvidenceState()->recordFrozenHiddenState(array(
                'tag'          => strtolower($element->tagName),
                'selector'     => SourceDom::elementSelector($element),
                'editor_selector' => $this->repairSelector($element),
                'declarations' => $normalized['stripped'],
                'placed'       => ($this->inlineStyle)()->hasInlinePlacementTransform($element),
                'offset'       => ! in_array(CssValueInspector::declared($declarations, 'transform'), array( '', 'none' ), true),
            ));
        }

        return $normalized['declarations'];
    }

    /** @param array<string, string> $declarations */
    private function declaresHiddenState(array $declarations): bool
    {
        $opacity = CssValueInspector::comparable((string) ($declarations['opacity'] ?? '1'));

        return 'none' === CssValueInspector::declared($declarations, 'display')
            || 'hidden' === CssValueInspector::declared($declarations, 'visibility')
            || (is_numeric($opacity) && 0.0 === (float) $opacity);
    }

    /**
     * A sibling with the same tag and text, whose classes add tokens to this
     * element's, is the copy the source revealed: carousel loop clones are the
     * common case. The source left this duplicate hidden, and showing it adds
     * no content, only a second paint of its twin.
     */
    private function hasRevealedTwin(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }
        $tokens = array_unique(SourceDom::tokens(SourceDom::attr($element, 'class')));
        $text = null;
        foreach ( SourceDom::elementElementChildren($parent) as $sibling ) {
            if ( $sibling->isSameNode($element) || $sibling->tagName !== $element->tagName ) {
                continue;
            }
            $siblingTokens = array_unique(SourceDom::tokens(SourceDom::attr($sibling, 'class')));
            if ( count($siblingTokens) <= count($tokens) || array() !== array_diff($tokens, $siblingTokens) ) {
                continue;
            }
            $text ??= (string) preg_replace('/\s+/', ' ', trim($element->textContent ?? ''));
            if ( '' !== $text && $text === preg_replace('/\s+/', ' ', trim($sibling->textContent ?? '')) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * One repair serves every element its selector matches. A class compound
     * that also matches an element the source keeps hidden, or one whose
     * viewport entrance replays from its hidden pose, would reveal that element
     * too, so such a repair targets this element alone.
     */
    private function repairSelector(DOMElement $element): string
    {
        $selector = $this->editorStaticStateSelector($element);
        if ( ! str_starts_with($selector, '.') ) {
            return $selector;
        }
        foreach ( $this->unrepairableElements($element) as $candidate ) {
            if ( ! $candidate->isSameNode($element) && $this->session->sourceStyleResolutionState()->matches($candidate, $selector) ) {
                return '.' . $this->session->authorSelectorProjectionState()->ensureSemanticMarker($element->getNodePath() ?? '');
            }
        }

        return $selector;
    }

    /** @return list<DOMElement> */
    private function unrepairableElements(DOMElement $element): array
    {
        $document = $element->ownerDocument;
        if ( null === $document ) {
            return array();
        }
        $this->unrepairableElements ??= new \WeakMap();
        if ( ! isset($this->unrepairableElements[$document]) ) {
            $elements = array();
            foreach ( $document->getElementsByTagName('*') as $candidate ) {
                if ( $candidate->hasAttribute(CaptureEvidence::VIEWPORT_ENTRANCE) || $this->hasRevealedTwin($candidate) ) {
                    $elements[] = $candidate;
                }
            }
            $this->unrepairableElements[$document] = $elements;
        }

        return $this->unrepairableElements[$document];
    }

    /** Source-wired capture panels remain reachable without dialog projection. */
    private function hasRetainedCaptureDialogTrigger(DOMElement $element): bool
    {
        $key = trim(SourceDom::attr($element, CaptureEvidence::DIALOG_PANEL));
        if ('' === $key || $key !== SourceDom::attr($element, 'id')) {
            return false;
        }

        foreach ($element->ownerDocument?->getElementsByTagName('*') ?? array() as $trigger) {
            if (
                $trigger instanceof DOMElement
                && $key === trim(SourceDom::attr($trigger, CaptureEvidence::DIALOG_TRIGGER))
                && $key === trim(SourceDom::attr($trigger, 'aria-controls'))
            ) {
                return true;
            }
        }

        return false;
    }

    private function isNativeNavigationDropdownPanel(DOMElement $element): bool
    {
        if (
            'nav' !== strtolower($element->tagName)
            || ! SourceDom::hasClass($element, CaptureEvidence::DROPDOWN_CLASS)
        ) {
            return false;
        }

        for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            if ('nav' === strtolower($ancestor->tagName)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $declarations */
    private function hasKeyboardFocusReveal(DOMElement $element, array $declarations): bool
    {
        foreach ($this->session->sourceStyleResolutionState()->matchingRevealStateRules($element) as $rule) {
            if (
                ! in_array((string) ($rule['state'] ?? ''), array('focus', 'focus-visible', 'focus-within'), true)
                || ! $this->session->sourceStyleResolutionState()->matches($element, (string) ($rule['state_subject_selector'] ?? ''))
            ) {
                continue;
            }

            $revealed = (array) ($rule['declarations'] ?? array());
            $opacity = CssValueInspector::declared($declarations, 'opacity');
            $revealedOpacity = CssValueInspector::declared($revealed, 'opacity');
            if (is_numeric($opacity) && 0.0 === (float) $opacity && is_numeric($revealedOpacity) && 0.0 < (float) $revealedOpacity) {
                return true;
            }
            if ('none' === CssValueInspector::declared($declarations, 'display') && $this->isVisibleDisplay((string) ($revealed['display'] ?? ''))) {
                return true;
            }
            if ('hidden' === CssValueInspector::declared($declarations, 'visibility') && 'visible' === CssValueInspector::declared($revealed, 'visibility')) {
                return true;
            }
            // A zero-height control can still receive focus and expand. Do not
            // emit a static height reset that would override the live reveal.
            foreach (array('height', 'max-height') as $property) {
                if (CssValueInspector::isZeroLength((string) ($declarations[$property] ?? '')) && $this->isExpandedLength($property, (string) ($revealed[$property] ?? ''))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string, string> $declarations */
    private function hasCssOpacityReveal(DOMElement $element, array $declarations): bool
    {
        $opacity = CssValueInspector::declared($declarations, 'opacity');
        if (! is_numeric($opacity) || 0.0 !== (float) $opacity) {
            return false;
        }

        foreach ($this->session->sourceStyleResolutionState()->revealStateRules() as $rule) {
            $revealedOpacity = CssValueInspector::declared((array) ($rule['declarations'] ?? array()), 'opacity');
            if (
                is_numeric($revealedOpacity)
                && 0.0 < (float) $revealedOpacity
                && $this->session->sourceStyleResolutionState()->matches($element, (string) $rule['base_selector'])
            ) {
                return true;
            }

            // An additional class/attribute gate on an anchored ancestor is also
            // CSS reveal evidence. Subject-only toggles remain script entrances.
            if (! is_numeric($revealedOpacity) || 0.0 >= (float) $revealedOpacity) {
                continue;
            }
            $reveal = CssSelectorMatcher::parse((string) $rule['base_selector']);
            if (! ($reveal['supported'] ?? false)) {
                continue;
            }
            // Keep the subject and ancestor structure intact. Removing one
            // additional condition must leave an anchored, matching selector.
            $last = count($reveal['compounds']) - 1;
            foreach ($reveal['compounds'] as $index => $compound) {
                if ($index === $last) {
                    continue;
                }
                foreach (array('classes', 'attributes') as $kind) {
                    foreach (array_keys($compound[$kind]) as $key) {
                        $candidate = $reveal;
                        unset($candidate['compounds'][$index][$kind][$key]);
                        $anchor = $candidate['compounds'][$index];
                        if (null === $anchor['type'] && array() === $anchor['classes'] && array() === $anchor['ids'] && array() === $anchor['attributes']) {
                            continue;
                        }
                        if (CssSelectorMatcher::matches($element, $candidate)['matches']) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /** @param array<string, string> $declarations @return array<string, true> */
    private function sourceRevealProperties(DOMElement $element, array $declarations): array
    {
        if ($this->session->sourceStyleResolutionState()->isAriaControlledTarget($element)) {
            return array(
                'display' => true,
                'visibility' => true,
                'height' => true,
                'max-height' => true,
                'overflow' => true,
            );
        }

        $revealed = array();
        foreach ($this->session->sourceStyleResolutionState()->matchingRevealStateRules($element) as $rule) {
            $state = (array) ($rule['declarations'] ?? array());
            if ('none' === CssValueInspector::declared($declarations, 'display') && $this->isVisibleDisplay((string) ($state['display'] ?? ''))) {
                $revealed['display'] = true;
            }
            if ('hidden' === CssValueInspector::declared($declarations, 'visibility') && 'visible' === CssValueInspector::declared($state, 'visibility')) {
                $revealed['visibility'] = true;
            }
            $revealsGeometry = false;
            foreach (array('height', 'max-height') as $property) {
                if (CssValueInspector::isZeroLength((string) ($declarations[$property] ?? '')) && $this->isExpandedLength($property, (string) ($state[$property] ?? ''))) {
                    $revealed[$property] = true;
                    $revealsGeometry = true;
                }
            }
            if (
                $revealsGeometry
                && 'visible' === CssValueInspector::declared($state, 'overflow')
            ) {
                $revealed['overflow'] = true;
            }
        }

        return $revealed;
    }

    private function isVisibleDisplay(string $value): bool
    {
        return in_array(CssValueInspector::comparable($value), array('block', 'contents', 'flex', 'grid', 'inline', 'inline-block', 'inline-flex', 'inline-grid', 'list-item', 'table'), true);
    }

    private function isExpandedLength(string $property, string $value): bool
    {
        $value = CssValueInspector::comparable($value);
        if ('' === $value || CssValueInspector::isZeroLength($value)) {
            return false;
        }

        return ('height' === $property && in_array($value, array('auto', 'fit-content', 'max-content', 'min-content'), true))
            || ('max-height' === $property && 'none' === $value)
            || 1 === preg_match('/^(?:\d*\.\d+|\d+)(?:px|em|rem|%|vh|vw)$/', $value);
    }

    private function isExplicitlyInactiveState(DOMElement $element): bool
    {
        if (
            'false' === strtolower(trim(SourceDom::attr($element, 'data-visible')))
            || 'dialog' === SourceDom::role($element)
            || 'true' === strtolower(trim(SourceDom::attr($element, 'aria-modal')))
        ) {
            return true;
        }

        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if (
                $descendant instanceof DOMElement
                && (
                    'dialog' === SourceDom::role($descendant)
                    || 'true' === strtolower(trim(SourceDom::attr($descendant, 'aria-modal')))
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $declarations */
    private function isHiddenPositionedLayer(DOMElement $element, array $declarations): bool
    {
        $opacity = CssValueInspector::comparable((string) ($declarations['opacity'] ?? '1'));
        $hidden = 'none' === CssValueInspector::declared($declarations, 'display')
            || 'hidden' === CssValueInspector::declared($declarations, 'visibility')
            || (is_numeric($opacity) && 0.0 === (float) $opacity);
        if ( ! $hidden ) {
            return false;
        }

        $resolved = array();
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            $resolved = SourceDeclarations::merge($resolved, $rule['declarations']);
        }
        $resolved = SourceDeclarations::merge($resolved, SourceDeclarations::inline($element));
        $resolved = SourceDeclarations::merge($resolved, $declarations);
        $position = CssValueInspector::declared($resolved, 'position');
        return in_array($position, array( 'absolute', 'fixed' ), true);
    }

    /**
     * An inactive frame of a cross-faded slideshow (Swiper's or FlexSlider's
     * fade effect): the script writes an inline opacity on every frame and
     * exactly one is opaque. The frames share one stage, so revealing an
     * inactive frame adds no reachable content and only paints it over the
     * active one.
     *
     * @param array<string, string> $declarations
     */
    private function isInactiveCrossFadeFrame(DOMElement $element, array $declarations): bool
    {
        $parent = $element->parentNode;
        $opacity = CssValueInspector::declared($declarations, 'opacity');
        if ( ! $parent instanceof DOMElement || ! is_numeric($opacity) || 0.0 !== (float) $opacity ) {
            return false;
        }

        $frames = 0;
        $opaque = 0;
        foreach ( SourceDom::elementElementChildren($parent) as $frame ) {
            if ( $frame->tagName !== $element->tagName ) {
                continue;
            }
            $frameOpacity = CssValueInspector::declared(SourceDeclarations::inline($frame), 'opacity');
            if ( ! is_numeric($frameOpacity) ) {
                return false;
            }
            ++$frames;
            if ( 0.0 < (float) $frameOpacity ) {
                ++$opaque;
            }
        }

        return 1 < $frames && 1 === $opaque;
    }

    /** @return list<string> */
    public function closedStateRepairCssRules(): array
    {
        return $this->closedStateNormalizer()->repairRules(
            $this->session->transformationEvidenceState()->frozenHiddenStateFindings()
        );
    }

    public function collectEditorHiddenStateFindings(DOMElement $body): void
    {
        foreach ( $body->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement ) {
                continue;
            }
            $declarations = array();
            foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'hidden-state') as $rule ) {
                $declarations = SourceDeclarations::merge($declarations, $rule['declarations']);
            }
            $declarations = SourceDeclarations::merge($declarations, SourceDeclarations::inline($element));
            $this->stripFrozenHiddenState($element, $declarations);
        }
    }

    /** @return array<int, array{selector:string,declarations:array<string,string>}> */
    public function hiddenStateStyleRules(): array
    {
        $rules = array();
        (new CssStylesheetTransformer())->visitStyleRules(
            $this->session->authorStyleAnalysis()->combinedCss(),
            function (string $prelude, string $body, array $conditions) use (&$rules): void {
                if (array() !== $conditions) {
                    return;
                }
                // Projected stylesheets may not be in the static rule analysis.
                // Keep positioning alongside visibility for the overlay guard.
                $parsed = SourceDeclarations::parse($body);
                $declarations = array_intersect_key($parsed, $this->closedStateNormalizer()->hiddenStateProperties() + array('position' => true));
                // A transform declared with the hidden state is its entrance offset.
                if (array() !== $declarations && isset($parsed['transform'])) {
                    $declarations['transform'] = $parsed['transform'];
                }
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                    $selector = trim($selector);
                    if (array() !== $declarations && '' !== $selector && ! StyleResolver::selectorCarriesPseudoState($selector) && ($this->isSupportedCssSelector)($selector)) {
                        $rules[] = array('selector' => $selector, 'declarations' => $declarations);
                    }
                }
            }
        );

        return $rules;
    }

    private function editorStaticStateSelector(DOMElement $element): string
    {
        $id = trim(SourceDom::attr($element, 'id'));
        if ( preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $id) ) {
            return '#' . $id;
        }

        $classes = SourceDom::boundedClassTokens(SourceDom::attr($element, 'class'));

        $selector = array() === $classes ? '' : CssIdent::compoundClassSelector($classes);
        if ( '' !== $selector && ! (new CoreSelectorScoping())->selectorIsScoped($selector) ) {
            // Authored core-shaped classes are not an imported-element scope.
            // Reuse the semantic carrier emitted by source attribute projection
            // so repairs cannot reveal blocks an owner adds after import.
            return '.' . $this->session->authorSelectorProjectionState()->ensureSemanticMarker($element->getNodePath() ?? '');
        }

        return $selector;
    }

    /**
     * An element is treated as genuinely (decoratively) hidden when it carries
     * no real content or interactivity, or it is presentational. Collapsible
     * regions that still hold content stay content-bearing even when the source
     * marked them `aria-hidden` in the closed capture.
     */
    private function isDecorativeHiddenElement(DOMElement $element): bool
    {
        return $this->closedStateNormalizer()->isDecorativeHiddenElement(
            $element,
            fn (DOMElement $source, string $name): string => SourceDom::attr($source, $name)
        );
    }

    private function closedStateNormalizer(): ClosedStateNormalizer
    {
        return $this->closedStateNormalizer ??= new ClosedStateNormalizer();
    }

    /**
     * The open-state values a captured modal dialog needs over its rest state.
     *
     * A projected dialog is the panel's captured open state. Its source panel
     * is often hidden or slid out of view at rest (`#panel{display:none;
     * transform:translateX(-100%)}`) and shown by a rule that only matches once
     * script marks an ancestor (`body.nav-open #panel{display:block;
     * transform:none}`). When that ancestor state was not captured, the rest
     * rule wins on the open dialog and it opens invisible.
     *
     * A state rule is an unconditioned rule whose rightmost compound matches
     * the dialog but whose full selector does not. Several can exist
     * (`.dark-theme #panel`, `.no-js #panel`), so the one to trust is chosen:
     * - when the capture recorded classes on an opened ancestor
     *   (`data-blocks-engine-ancestor-state`), only rules naming one of them
     *   are the open state (none naming one: nothing is carried);
     * - otherwise every state rule is a candidate.
     * A property is carried only when the rest cascade hides it, or moves the
     * panel a full panel or viewport out of view, and every chosen candidate
     * that declares it agrees on one value that shows it. Anything else is
     * left to the source rules.
     *
     * @return array<string, string>
     */
    public function capturedDialogOpenStateValues(DOMElement $dialog): array
    {
        $hidden = array(
            'display' => static fn (string $value): bool => 'none' === $value,
            'visibility' => static fn (string $value): bool => 'hidden' === $value,
            'opacity' => static fn (string $value): bool => is_numeric($value) && 0.0 === (float) $value,
            'transform' => static fn (string $value): bool => self::isOutOfViewTransform($value),
        );
        $openedClasses = self::openedAncestorClasses($dialog);
        $rest = array();
        $state = array();
        $order = 0;
        // Raw author rules: the static analysis keeps neither `transform` nor
        // rules that match no source element, and a state rule matches none
        // until script adds its ancestor class.
        (new CssStylesheetTransformer())->visitStyleRules(
            $this->session->authorStyleAnalysis()->combinedCss(),
            function (string $prelude, string $body, array $conditions) use ($dialog, $hidden, $openedClasses, &$rest, &$state, &$order): void {
                if ( array() !== $conditions ) {
                    return;
                }
                $declarations = array_intersect_key(SourceDeclarations::parse($body), $hidden);
                if ( array() === $declarations ) {
                    return;
                }
                foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                    $selector = trim($selector);
                    $parsed = $this->context->parsedCssSelector($selector);
                    $span = $parsed['rightmost_compound_span'] ?? null;
                    if ( ! ($parsed['supported'] ?? false) || ! is_array($span) ) {
                        continue;
                    }
                    if ( $this->session->sourceStyleResolutionState()->matches($dialog, $selector) ) {
                        $rest[] = array('specificity' => $this->cascade->specificity($selector), 'order' => $order++, 'declarations' => $declarations);
                        continue;
                    }
                    $subject = substr($selector, (int) $span['start'], (int) $span['end'] - (int) $span['start']);
                    if ( 0 < (int) $span['start'] && $this->session->sourceStyleResolutionState()->matches($dialog, $subject) ) {
                        $context = substr($selector, 0, (int) $span['start']);
                        $state[] = array(
                            'recorded' => array() !== array_filter($openedClasses, static fn (string $class): bool => 1 === preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', $context)),
                            'declarations' => $declarations,
                        );
                    }
                }
            }
        );
        usort($rest, static fn (array $left, array $right): int => array($left['specificity'], $left['order']) <=> array($right['specificity'], $right['order']));
        $resting = array();
        foreach ( $rest as $rule ) {
            $resting = array_merge($resting, $rule['declarations']);
        }
        // A recorded open state names the rules to trust; with none recorded,
        // every state rule is a candidate and they must agree.
        $candidates = array() !== $openedClasses
            ? array_values(array_filter($state, static fn (array $rule): bool => $rule['recorded']))
            : $state;

        $open = array();
        foreach ( $hidden as $property => $isHidden ) {
            $restValue = CssValueInspector::comparable((string) ( $resting[$property] ?? '' ));
            if ( '' === $restValue || ! $isHidden($restValue) ) {
                continue;
            }
            $values = array();
            foreach ( $candidates as $rule ) {
                $value = trim((string) preg_replace('/\s*!important\s*$/i', '', (string) ( $rule['declarations'][$property] ?? '' )));
                if ( '' !== $value ) {
                    $values[CssValueInspector::comparable($value)] = $value;
                }
            }
            if ( 1 === count($values) && ! $isHidden((string) array_key_first($values)) ) {
                $open[$property] = (string) reset($values);
            }
        }

        return $open;
    }

    /**
     * Class tokens the capture recorded on an ancestor only while the dialog
     * was open (`data-blocks-engine-ancestor-state`).
     *
     * @return list<string>
     */
    private static function openedAncestorClasses(DOMElement $dialog): array
    {
        $rows = json_decode($dialog->getAttribute('data-blocks-engine-ancestor-state'), true);
        $classes = array();
        foreach ( is_array($rows) ? $rows : array() as $row ) {
            $opened = SourceDom::tokens((string) ( $row['opened']['class'] ?? '' ));
            $closed = SourceDom::tokens((string) ( $row['closed']['class'] ?? '' ));
            foreach ( array_diff($opened, $closed) as $class ) {
                if ( 1 === preg_match('/^-?[_a-zA-Z][\w-]*$/', $class) ) {
                    $classes[] = $class;
                }
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * Whether a transform moves the panel out of view: a translation of a full
     * panel size (100%) or a full viewport (100vw, 100vh) or more along an
     * axis. A centring `translate(-50%,-50%)` or a small nudge keeps it in view.
     */
    private static function isOutOfViewTransform(string $value): bool
    {
        $value = strtolower(trim($value));
        if ( 0 === preg_match_all('/\btranslate(?:x|y|3d)?\(([^)]*)\)/', $value, $calls) ) {
            return false;
        }
        foreach ( $calls[1] as $arguments ) {
            foreach ( preg_split('/\s*,\s*|\s+/', trim($arguments)) ?: array() as $argument ) {
                if ( 1 === preg_match('/^-?(\d+(?:\.\d+)?)(%|vw|vh)$/', $argument, $length) && 100.0 <= (float) $length[1] ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A source-only keyboard shortcut, with no painted content at rest. */
    public function isFocusRevealedSkipLink(DOMElement $element, string $sourcePath = ''): bool
    {
        if ( ! SourceDom::isMainSkipLink($element, $sourcePath) || ! $this->isVisuallyHiddenAtRest($element) ) return false;
        $authorStyles = $this->session->authorStyleAnalysis();
        $cache = $authorStyles->selectorMatchCache();
        $focused = array();
        $hasFocusRule = false;
        foreach ( $cache->styleRuleCandidates($element, 'author-structural', $authorStyles->styleRuleCandidateIndex()) as $rule ) {
            $selector = (string) ($rule['selector'] ?? '');
            // A negated focus rule matches at rest, not in the focused set.
            // Test it without ignoring pseudo states (which negates the match).
            if ( 1 === preg_match('/:not\\(\\s*:focus(?:-visible|-within)?\\s*\\)/', $selector) ) {
                if ( $cache->matches($element, $selector, $rule['parsed'] ?? array())['matches'] ) $hasFocusRule = true;
                continue;
            }
            if ( ! $cache->matches($element, $selector, $rule['parsed'] ?? array(), true)['matches'] ) continue;
            if ( 1 === preg_match('/:focus(?:-visible|-within)?\\b/', $selector) ) $hasFocusRule = true;
            $focused = SourceDeclarations::merge($focused, $rule['declarations'] ?? array());
        }
        $focused = SourceDeclarations::merge($focused, SourceDeclarations::inline($element));
        return $hasFocusRule && ! self::visuallyHidden($focused);
    }

    /** Whether the source paints nothing for this element at rest: not displayed, transparent, off-screen, translated out of its own box, or clipped away. */
    public function isVisuallyHiddenAtRest(DOMElement $element): bool
    {
        return self::visuallyHidden(array_map(static fn (array $values): string => (string) end($values), ($this->conditionalStyle)()->authorDeclaredValuesAtAnyViewport(
            $element, array('position', 'left', 'right', 'top', 'bottom', 'display', 'visibility', 'opacity', 'clip', 'clip-path', 'transform')
        )));
    }

    /** @param array<string, string> $declarations */
    private static function visuallyHidden(array $declarations): bool
    {
        $value = static fn (string $property): string => CssValueInspector::comparable($declarations[$property] ?? '');
        if ( 'none' === $value('display') || in_array($value('visibility'), array('hidden', 'collapse'), true) || '0' === $value('opacity') ) return true;
        if ( in_array($value('position'), array('absolute', 'fixed'), true) ) {
            foreach ( array('left', 'top', 'right', 'bottom') as $edge ) {
                if ( 1 === preg_match('/^(-[0-9.]+)px$/', $value($edge), $match) && (float) $match[1] <= -40 ) return true;
            }
            if ( self::isOutOfViewTransform($value('transform')) ) return true;
        }
        return 1 === preg_match('/^rect\\(\\s*0(?:px)?[ ,]+0(?:px)?[ ,]+0(?:px)?[ ,]+0(?:px)?\\s*\\)$/', $value('clip'))
            || in_array($value('clip-path'), array('inset(50%)', 'inset(100%)'), true);
    }
}
