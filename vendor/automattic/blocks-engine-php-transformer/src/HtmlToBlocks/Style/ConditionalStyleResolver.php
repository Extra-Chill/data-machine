<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\AuthorCascadeLayerOrder;
use Automattic\BlocksEngine\PhpTransformer\Css\CssBackgroundShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Closure;
use DOMElement;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_string;

/**
 * Resolves source declarations across viewports and author condition stacks.
 * StyleResolver supplies shared resting-cascade and selector lookups as closures.
 */
final class ConditionalStyleResolver implements ConditionalPresentation
{
    /**
     * @param Closure(): InlineGeometry $inlineGeometry
     * @param Closure(): InlineStyleResolver $inlineStyle
     * @param Closure(DOMElement): array<string, string> $presentationDeclarations
     * @param Closure(DOMElement): array<string, string> $structuralPresentationDeclarations
     * @param Closure(DOMElement): string $specificityResolvedPresentationStyle
     * @param Closure(DOMElement, string, float=): string $resolvedCascadeStyle
     * @param Closure(string): bool $isSupportedCssSelector
     * @param Closure(string, DOMElement): bool $unsupportedSelectorReferencesElement
     */
    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolutionContext $context,
        private readonly SourceCascade $cascade,
        private readonly AuthorViewportDeclarations $authorViewport,
        private readonly CustomPropertyResolver $customProperties,
        private readonly Closure $inlineGeometry,
        private readonly Closure $inlineStyle,
        private readonly Closure $presentationDeclarations,
        private readonly Closure $structuralPresentationDeclarations,
        private readonly Closure $specificityResolvedPresentationStyle,
        private readonly Closure $resolvedCascadeStyle,
        private readonly Closure $isSupportedCssSelector,
        private readonly Closure $unsupportedSelectorReferencesElement
    ) {
    }

    /**
     * Whether a media-conditional author rule restates this element's grid
     * placement, so the placement is viewport-dependent in the source.
     */
    public function hasConditionalGridPlacement(DOMElement $element): bool
    {
        return $this->hasConditionalDeclarationForProperties($element, ($this->inlineGeometry)()->gridItemPlacementProperties());
    }

    /**
     * Whether the author places this element inside a flex or grid parent, at
     * any viewport. A generated box around it would be the layout's item
     * instead, and the placement would do nothing.
     */
    public function isPlacedLayoutItem(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement
            || array() === array_intersect($this->valuesAtAnyViewport($parent, array( 'display' )), array( 'flex', 'inline-flex', 'grid', 'inline-grid' )) ) {
            return false;
        }

        return array() !== $this->valuesAtAnyViewport($element, array_merge(
            ($this->inlineGeometry)()->gridItemPlacementProperties(),
            array( 'align-self', 'justify-self', 'place-self', 'order' )
        )) || in_array('auto', $this->valuesAtAnyViewport($element, array( 'margin-top', 'margin-right', 'margin-bottom', 'margin-left' )), true);
    }

    /**
     * @param list<string> $properties
     * @return list<string>
     */
    private function valuesAtAnyViewport(DOMElement $element, array $properties): array
    {
        $values = array_merge(array(), ...array_values($this->authorDeclaredValuesAtAnyViewport($element, $properties)));
        $values = array_merge($values, array_values(array_intersect_key(($this->structuralPresentationDeclarations)($element), array_flip($properties))));

        return array_values(array_filter(array_map(static fn ($value): string => CssValueInspector::comparable((string) $value), $values)));
    }

    /**
     * Whether a media-conditional author rule restates this element's
     * `grid-template-columns`, so a track list otherwise exactly expressible
     * as native `columnCount` grid layout (issue #2139 step 1) has a
     * viewport-dependent variant the transformer has no breakpoint mapping
     * for. The element keeps its base track list under CSS ownership instead
     * of losing the responsive variant to a native attribute the transformer
     * cannot make responsive.
     */
    public function hasConditionalGridTemplateColumns(DOMElement $element): bool
    {
        return $this->hasConditionalDeclarationForProperties($element, array( 'grid-template-columns' ));
    }

    /**
     * Whether a media-conditional author rule matching this element declares
     * any of the given properties.
     *
     * @param list<string> $properties
     */
    public function hasConditionalDeclarationForProperties(DOMElement $element, array $properties): bool
    {
        $wanted = array_fill_keys(array_map('strtolower', $properties), true);
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'conditional') as $rule ) {
            // Classification properties live in `declarations`; properties
            // outside that allow-list (grid-item placement) ride the
            // conditional rule's `cascadedDeclarations` stream.
            foreach ( array( $rule['declarations'] ?? array(), $rule['cascadedDeclarations'] ?? array() ) as $declarations ) {
                foreach ( array_keys($declarations) as $property ) {
                    if ( isset($wanted[ strtolower(trim((string) $property)) ]) ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Box declarations that classOwnedResponsiveDeclarations() withholds from
     * block supports. The author stylesheet still paints them, so a wrapper
     * whose only presentation is responsive keeps its box (#6346).
     *
     * @return array<string, string>
     */
    public function responsiveStylesheetOwnedBoxDeclarations(DOMElement $element): array
    {
        $declarations = ($this->presentationDeclarations)($element);
        $withheld = array_diff_key($declarations, $this->classOwnedResponsiveDeclarations($element, $declarations));
        return array_filter(
            $withheld,
            static fn (string $value, string $property): bool => 1 === preg_match('/^(?:padding|border|background|margin|width|height|min-|max-|inset|box-shadow|outline)/', $property)
                && CssValueInspector::isNonZero($value),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Keep declarations with conditional variants under author stylesheet
     * ownership. Promoting their base values to block supports would serialize
     * them inline and prevent media/container queries from winning the cascade.
     * Explicit source inline declarations retain their normal priority.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    public function classOwnedResponsiveDeclarations(DOMElement $element, array $declarations): array
    {
        if (array() === $declarations) {
            return $declarations;
        }

        // Inline variable reads retain their source declaration; stylesheet
        // winners stay in the stylesheet when replay can change them.
        $sourceInline = SourceDeclarations::inline($element);
        foreach ($declarations as $property => $value) {
            if ($this->authorViewport->overlayChanges($element, $property) && !isset($sourceInline[$property])) {
                unset($declarations[$property]);
            }
        }
        $conditionalFamilies = array() === $this->session->sourceStyleResolutionState()->conditionalRules()
            ? array()
            : $this->conditionalFamiliesInPlay($element);
        // A sheet the capture limits to one device is conditional too, although
        // its rules carry no condition of their own. Margins and paddings are
        // read per side, so a side every device agrees on stays native.
        foreach ($this->authorViewport->propertiesDifferingByCaptureDevice($element, array_keys($declarations)) as $property) {
            if (1 === preg_match('/^(margin|padding)-(?:top|right|bottom|left)$/', $property, $box)) {
                // The capture swaps the whole style attribute per device, so a
                // side it states here stays native and leaves with it.
                if (SourceDeclarations::declares($sourceInline, $property)) continue;
                // Keep only the invariant sides of a shorthand. Otherwise the
                // block mapper expands it and puts the withheld side back inline.
                $declarations = self::splitBoxForDeviceSide($declarations, $box[1]);
                unset($declarations[$property]);
            } else {
                $conditionalFamilies[ResponsivePropertyFamily::of($property)] = true;
            }
        }

        if (array() === $conditionalFamilies) {
            return $declarations;
        }

        $inline = SourceDeclarations::inline($element);
        foreach (array_keys($declarations) as $property) {
            $family = ResponsivePropertyFamily::of($property);
            if (! ResponsivePropertyFamily::inPlay($property, $conditionalFamilies) || ($this->inlineStyle)()->inlineOwnsResponsiveProperty($property, $family, $inline)) {
                continue;
            }
            unset($declarations[$property]);
        }

        return $declarations;
    }

    /**
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private static function splitBoxForDeviceSide(array $declarations, string $box): array
    {
        if (!isset($declarations[$box])) {
            return $declarations;
        }
        $value = CssValueInspector::withoutImportant($declarations[$box]);
        $sides = CssValueInspector::hasPositionalSides($value)
            ? array_combine(array('top', 'right', 'bottom', 'left'), CssValueInspector::expandBoxShorthand($value))
            : array();
        $important = CssValueInspector::isImportant($declarations[$box]) ? ' !important' : '';
        $split = array();
        foreach ($declarations as $property => $declaration) {
            if ($property !== $box) {
                $split[$property] = $declaration;
                continue;
            }
            foreach ($sides as $side => $length) {
                $longhand = $box . '-' . $side;
                if (!isset($declarations[$longhand])) {
                    $split[$longhand] = $length . $important;
                }
            }
        }
        return $split;
    }

    /**
     * The inline projection a hook-retaining rich-text carrier may keep.
     *
     * A rich-text carrier keeps the author's classes, id, and assigned
     * rich-text marker as selector hooks, so a media-conditional rule continues
     * to address it after conversion — but an inline declaration out-ranks
     * every stylesheet rule. Projecting the static cascade winner inline would
     * freeze the base breakpoint's value onto the carrier and silence that
     * responsive rule at every other width. The same demotion
     * `classOwnedResponsiveDeclarations()` applies to block wrappers, scoped to
     * conditional rules the carrier will still answer after the transform:
     * class tokens it retains, an authored id, or a marker assigned so id
     * selectors can be rewritten onto the carrier.
     *
     * When the source tag and descendant topology are retained too, matching
     * conditional selectors need no local class/id hook (for example `.brand b`).
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    public function stripResponsiveClassOwnedDeclarations(DOMElement $element, array $declarations, bool $retainsSourceSelector = false): array
    {
        if (array() === $declarations || array() === $this->session->sourceStyleResolutionState()->conditionalRules()) {
            return $declarations;
        }

        $classes = SourceDom::boundedClassTokens(SourceDom::attr($element, 'class'));
        $id = SourceDom::safeAnchor(SourceDom::attr($element, 'id'));
        $marker = trim(SourceDom::attr($element, 'data-blocks-engine-richtext-marker'));
        if (! $retainsSourceSelector && array() === $classes && '' === $id && '' === $marker) {
            return $declarations;
        }

        $responsiveFamilies = array() === $classes ? array() : $this->responsiveClassFamiliesInPlay($element, $classes);
        if ($retainsSourceSelector || '' !== $id || '' !== $marker) {
            $responsiveFamilies += $this->conditionalFamiliesInPlay($element);
        }
        if (array() === $responsiveFamilies) {
            return $declarations;
        }

        $inline = SourceDeclarations::inline($element);
        foreach (array_keys($declarations) as $property) {
            $family = ResponsivePropertyFamily::of($property);
            if (! ResponsivePropertyFamily::inPlay($property, $responsiveFamilies) || ($this->inlineStyle)()->inlineOwnsResponsiveProperty($property, $family, $inline)) {
                continue;
            }
            unset($declarations[$property]);
        }

        return $declarations;
    }

    /**
     * Property families the media-conditional rules put in play for this
     * element through a selector naming one of its class tokens — the rules a
     * class-retaining carrier keeps answering after conversion.
     *
     * @param list<string> $classes
     * @return array<string, true>
     */
    private function responsiveClassFamiliesInPlay(DOMElement $element, array $classes): array
    {
        $families = array();
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($element, 'conditional') as $rule) {
            $selector = (string) ($rule['selector'] ?? '');
            if (! $this->selectorNamesAnyRetainedClass($selector, $classes)) {
                continue;
            }
            foreach ($rule['declarations'] as $property => $value) {
                if (!$this->conditionalRuleCanOverrideRestingValue($element, $rule, $property, $value)
                    || $this->conditionalValueMatchesRestingValue($element, $property, $value)) {
                    continue;
                }
                $families[ResponsivePropertyFamily::of($property)] = true;
            }
        }

        return $families;
    }

    /** @param list<string> $classes */
    private function selectorNamesAnyRetainedClass(string $selector, array $classes): bool
    {
        foreach ($classes as $class) {
            if (1 === preg_match('/' . CssIdent::classSelectorRegex($class) . '(?![a-zA-Z0-9_-])/', $selector)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Property families a conditional (media-scoped) rule puts in play for
     * this element: rules the matcher evaluates as matching, plus rules whose
     * selectors the matcher cannot evaluate but which name the element by id
     * or class.
     *
     * @return array<string, true>
     */
    private function conditionalFamiliesInPlay(DOMElement $element): array
    {
        $conditionalFamilies = array();
        $matchingSelectors = array();
        foreach ($this->session->sourceStyleResolutionState()->candidateRules($element, 'conditional') as $rule) {
            $selector = (string) ($rule['selector'] ?? '');
            $matches = $this->session->sourceStyleResolutionState()->matches($element, $selector);
            if ($matches) $matchingSelectors[$selector] = true;
            // A shared class token is only a fallback for selectors we cannot
            // evaluate. A supported non-match (for example a.label against
            // p.label) cannot give this element conditional style ownership.
            if (! $matches
                && (($this->isSupportedCssSelector)($selector)
                    || ! ($this->unsupportedSelectorReferencesElement)($selector, $element))
            ) {
                continue;
            }
            foreach ($rule['declarations'] as $property => $value) {
                if ($matches
                    && (!$this->conditionalRuleCanOverrideRestingValue($element, $rule, $property, $value)
                        || $this->conditionalValueMatchesRestingValue($element, $property, $value))
                ) {
                    continue;
                }
                $conditionalFamilies[ResponsivePropertyFamily::of($property)] = true;
            }
        }
        foreach ($this->functionalConditionalRuleCandidates($element) as $rule) {
            $selector = (string) ($rule['selector'] ?? '');
            // Matching candidates already use the shared equal-value decision.
            // Functional selectors may evade the candidate index. Keep their
            // conservative class/id fallback unless the subject itself proves
            // a non-match (for example a different data-id).
            if ( isset($matchingSelectors[$selector])
                || $this->selectorSubjectProvesNonMatch($selector, $element)
                // The index can miss a functional selector; the matcher cannot.
                // A supported selector that does not match the element (a
                // `.label` inside another component) proves a non-match.
                || ( ($this->isSupportedCssSelector)($selector) && ! $this->session->sourceStyleResolutionState()->matches($element, $selector) )
                || ! ($this->unsupportedSelectorReferencesElement)($selector, $element)
            ) {
                continue;
            }
            foreach (array_keys($rule['declarations']) as $property) {
                $conditionalFamilies[ResponsivePropertyFamily::of($property)] = true;
            }
        }

        return $conditionalFamilies;
    }

    /**
     * The functional conditional rules, in source order, whose selectors can
     * name the element's id or one of its classes. A rule naming neither
     * fails conditionalFamiliesInPlay()'s
     * `unsupportedSelectorReferencesElement` gate, so it is never weighed:
     * each element reads its own few rules instead of every functional rule.
     *
     * @return array<int, array<string, mixed>>
     */
    private function functionalConditionalRuleCandidates(DOMElement $element): array
    {
        $state = $this->session->sourceStyleResolutionState();
        $rules = $state->functionalConditionalRules();
        $runs = SelectorNameRuns::naming($element);
        if (null === $runs) {
            return $rules;
        }
        $index = $state->ruleCandidateIndexes['functional-conditional-names'] ??= self::selectorNameRunIndex($rules);
        $keys = array();
        foreach ($runs as $run) {
            $keys += $index[$run] ?? array();
        }

        // The index keys are positions in the source rule list. Read only
        // those positions instead of scanning the entire list for each element.
        ksort($keys, SORT_NUMERIC);
        $candidates = array();
        foreach ($keys as $key => $_) $candidates[$key] = $rules[$key];
        return $candidates;
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     * @return array<string, array<int, true>>
     */
    private static function selectorNameRunIndex(array $rules): array
    {
        $index = array();
        foreach ($rules as $key => $rule) {
            foreach (SelectorNameRuns::spelled((string) ($rule['selector'] ?? '')) as $run) {
                $index[$run][$key] = true;
            }
        }

        return $index;
    }

    /**
     * Conditional membership gates applicability, not cascade priority. Only
     * potential winners need stylesheet ownership; losing rules must not strip
     * the base value from native supports. Unknown conditions stay in CSS.
     *
     * @param array<string, mixed> $rule
     */
    private function conditionalRuleCanOverrideRestingValue(DOMElement $element, array $rule, string $property, string $value): bool
    {
        $candidate = SourceCascade::entry($property, $value, false, $this->cascade->specificity((string) $rule['selector']), (int) ($rule['cascadeOrder'] ?? 0), $rule['layerRank'] ?? null);
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $base) {
            if (!isset($base['declarations'][$property])) continue;
            $current = SourceCascade::entry($property, $base['declarations'][$property], false, $this->cascade->specificity((string) $base['selector']), (int) ($base['cascadeOrder'] ?? 0), $base['layerRank'] ?? null);
            if (!CssCascade::wins($candidate, $current)) return false;
        }
        return true;
    }

    /**
     * A matching conditional restatement is not a variant when both values
     * compute identically in this element's scope. Unresolved references and
     * conditionally redefined tokens remain conservative: a capture-time
     * equality is not proof of equality in every condition.
     */
    private function conditionalValueMatchesRestingValue(DOMElement $element, string $property, string $value): bool
    {
        $resting = $this->cascade->declarations($element)[$property] ?? '';
        if ('' === $resting || str_starts_with($property, '--')) {
            return false;
        }

        $live = array();
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null) {
            foreach ($this->session->sourceStyleResolutionState()->matchingRules($node, 'conditional') as $rule) {
                foreach (($rule['cascadedDeclarations'] ?? array()) + $rule['declarations'] as $name => $_value) {
                    if (str_starts_with((string) $name, '--')) $live[$name] = true;
                }
            }
        }
        $customProperties = $this->cascade->customProperties($element, true);
        $resolve = function (string $declared) use ($customProperties, $live): string {
            $declared = preg_replace('/\s*!\s*important\s*$/i', '', $declared) ?? $declared;
            return trim($this->customProperties->expand($declared, $customProperties, $live));
        };
        $base = $resolve($resting);
        $conditional = $resolve($value);

        return '' !== $base && !str_contains($base, 'var(') && !str_contains($conditional, 'var(') && $base === $conditional;
    }

    /**
     * Whether the element is still one horizontal, non-wrapping flex row at
     * the mobile reference viewport. Such a row never stacks its items, so a
     * core/columns standing in for it must not stack below core's breakpoint.
     */
    public function isSingleFlexRowAtMobile(DOMElement $element): bool
    {
        $direction = 'row';
        $wrap = 'nowrap';
        $display = '';
        foreach ( $this->authorViewport->collapsed($element, array( 'display', 'flex-direction', 'flex-wrap', 'flex-flow' )) as $property => $value ) {
            $value = CssValueInspector::comparable($value);
            if ( 'display' === $property ) {
                $display = $value;
                continue;
            }
            if ( 'flex-flow' === $property ) {
                // The shorthand resets the longhand it leaves unstated.
                $direction = 'row';
                $wrap = 'nowrap';
            }
            foreach ( preg_split('/\s+/', $value) ?: array() as $token ) {
                if ( in_array($token, array( 'row', 'row-reverse', 'column', 'column-reverse' ), true) ) {
                    $direction = $token;
                } elseif ( in_array($token, array( 'nowrap', 'wrap', 'wrap-reverse' ), true) ) {
                    $wrap = $token;
                }
            }
        }

        return in_array($display, array( 'flex', 'inline-flex' ), true)
            && str_starts_with($direction, 'row')
            && 'nowrap' === $wrap;
    }

    /** Authored control correspondence, retaining query stacks and cascade winners.
     * Unlike the resting classification collection, author analysis includes
     * transforms and logical margins. Values stay conditional when the source
     * control is replaced by a native control with different markup.
     * @param list<string> $properties
     * @param bool $typeRulesOnly Keep only what unlayered rules without a class or id decide.
     * @param string $state Interaction state the element itself is in, such as `hover`.
     * @param ?callable(string): bool $excludeSelector Rules whose selector it accepts do not apply.
     * @param bool $complete Rank cascade layers, and state a base longhand again beside a conditional shorthand it outranks.
     * @return array<string, array<string, string>> Empty key is the base rule.
     */
    public function authoredControlPresentation(DOMElement $element, array $properties, bool $typeRulesOnly = false, string $state = '', ?callable $excludeSelector = null, bool $complete = false): array
    {
        $groups = array('' => array());
        $requested = array_flip($properties);
        $author = $this->session->authorStyleAnalysis();
        $order = 0;
        foreach ($author->subjectRuleCandidates($element, attributeValues: true) as $rule) {
            $layer = $rule['layer'] ?? ($complete ? $this->conditionLayer($rule['conditions'] ?? array()) : null);
            $key = self::conditionKey($rule['conditions'] ?? array());
            $declarations = array_intersect_key($rule['declarations'] ?? array(), $requested);
            // A matching rule can establish the order of a condition even
            // when only a later rule in that condition declares these properties.
            if (array() === $declarations && isset($groups[$key])) continue;
            $specificity = null;
            foreach ($rule['selectors'] ?? array() as $record) {
                // The source's own spacing stays on a selector (`.button {`).
                $selector = trim((string) ($record['selector'] ?? ''));
                if ('' === $selector || (null !== $excludeSelector && $excludeSelector($selector))) continue;
                $atRest = '' === $state ? $selector : (string) preg_replace('/:' . $state . '(?![\w-])(?=[^\s>+~]*$)/i', '', $selector);
                if (StyleResolver::selectorCarriesPseudoState($atRest)) continue;
                if (1 === preg_match('/(?:^|[\s>+~])$/D', $atRest)) $atRest .= '*';
                $match = $author->selectorMatchCache()->matches($element, $atRest, $atRest === $selector ? $record['parsed'] ?? array() : $this->session->sourceStyleResolutionState()->parsedSelector($atRest));
                if (!($match['supported'] ?? false) || !($match['matches'] ?? false)) continue;
                // The parser weighs every state but `:focus-visible`, which weighs the same.
                $candidate = $this->cascade->specificity('' === $state ? $selector : str_ireplace(':focus-visible', ':focus', $selector));
                if (null === $specificity || $candidate > $specificity) $specificity = $candidate;
            }
            if (null === $specificity) continue;
            $groups[$key] ??= array();
            foreach ($declarations as $property => $value) {
                CssCascade::apply($groups[$key], $property, array('value' => $value, 'important' => CssValueInspector::isImportant($value), 'specificity' => $specificity, 'layer' => $layer, 'order' => $order++, 'inline' => false));
            }
        }
        foreach (SourceDeclarations::inline($element) as $property => $value) {
            if (isset($requested[$property])) CssCascade::apply($groups[''], $property, array('value' => $value, 'important' => CssValueInspector::isImportant($value), 'specificity' => array(0, 0, 0), 'layer' => null, 'order' => $order++, 'inline' => true));
        }
        $result = array();
        foreach ($groups as $condition => $facts) {
            foreach ($facts as $property => $fact) {
                if ('' !== $condition && isset($groups[''][$property]) && !CssCascade::wins($fact, $groups[''][$property])) unset($facts[$property]);
            }
            foreach ('' !== $condition && $complete ? self::BOX_LONGHANDS : array() as $shorthand => $longhands) {
                foreach (isset($facts[$shorthand]) ? $longhands : array() as $longhand) {
                    $stated = $groups[''][$longhand] ?? null;
                    if (null !== $stated && !isset($facts[$longhand]) && !CssCascade::wins($facts[$shorthand], $stated)) $facts[$longhand] = $stated;
                }
            }
            if ($typeRulesOnly) {
                $facts = array_filter($facts, static fn(array $fact): bool => !$fact['inline'] && null === $fact['layer'] && 0 === $fact['specificity'][0] && 0 === $fact['specificity'][1]);
            }
            // A conditional group stating nothing, or behind a style query
            // no ancestor can satisfy, carries no presentation.
            if ('' !== $condition && (array() === $facts || !$this->styleQueriesCanHold($element, $condition))) continue;
            uasort($facts, static fn(array $left, array $right): int => CssCascade::wins($left, $right) ? 1 : -1);
            $result[$condition] = array_map(static fn(array $fact): string => $fact['value'], $facts);
        }
        return $result;
    }

    /**
     * Keep paint that the author varies by control state in the stylesheet.
     * A saved inline base border/color would otherwise beat the projected rule.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    public function withoutControlStateOwnedDeclarations(DOMElement $element, array $declarations): array
    {
        $families = $this->controlStateFamilies($element);
        if (array() === $families) return $declarations;
        $inline = SourceDeclarations::inline($element);
        return array_filter($declarations, static fn (string $property): bool => isset($inline[$property]) || !ResponsivePropertyFamily::inPlay($property, $families), ARRAY_FILTER_USE_KEY);
    }

    public function controlStateOwnsProperty(DOMElement $element, string $property): bool
    {
        return ResponsivePropertyFamily::inPlay($property, $this->controlStateFamilies($element));
    }

    /** @return array<string, true> */
    private function controlStateFamilies(DOMElement $element): array
    {
        $author = $this->session->authorStyleAnalysis();
        $families = array();
        foreach ($author->subjectRuleCandidates($element, attributeValues: true) as $rule) {
            foreach ($rule['selectors'] ?? array() as $record) {
                $selector = (string) ($record['selector'] ?? '');
                $parsed = $record['parsed'] ?? array();
                $span = $parsed['pseudo_state_suffix_span'] ?? null;
                if (null === $span || !preg_match('/:(?:disabled|enabled)\b/i', substr($selector, $span['start']))) continue;
                if (!$author->selectorMatchCache()->matches($element, $selector, $parsed, true)['matches']) continue;
                foreach (array_keys($rule['declarations'] ?? array()) as $property) {
                    $families[ResponsivePropertyFamily::of($property)] = true;
                }
                break;
            }
        }
        return $families;
    }

    private const BOX_LONGHANDS = array(
        'background' => array('background-color'),
        'border-radius' => array('border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius'),
        'padding' => array('padding-top', 'padding-right', 'padding-bottom', 'padding-left'),
    );

    /** @var array<string, int>|null Position of each top-level cascade layer, in the order the page registers them. */
    private ?array $layerPositions = null;

    /** @param array<int, mixed> $conditions */
    private function conditionLayer(array $conditions): ?int
    {
        foreach ($conditions as $condition) {
            if (1 !== preg_match('/^@layer\b\s*([^.]*)/i', trim((string) $condition), $name)) continue;
            $this->layerPositions ??= array_flip((new AuthorCascadeLayerOrder())->names($this->session->sourceStyleResolutionState()->formLayoutCss()));

            return $this->layerPositions[trim($name[1])] ??= count($this->layerPositions);
        }

        return null;
    }

    /**
     * The at-rule stack a declaration sits in, as one key. A cascade layer
     * orders declarations without conditioning them, so it is left out.
     *
     * @param array<int, mixed> $conditions
     */
    private static function conditionKey(array $conditions): string
    {
        $queries = array();
        foreach ($conditions as $condition) {
            $condition = trim((string) preg_replace('#/\*.*?\*/#s', '', (string) $condition));
            if ('' !== $condition && !preg_match('/^@layer\b/i', $condition)) $queries[] = $condition;
        }

        return implode('{', $queries);
    }

    /**
     * Whether every unnamed custom-property style query in a condition stack
     * can hold for an element. Such a query reads the property on the
     * element's parent, which inherits it; when neither a rule matching an
     * ancestor nor an ancestor's inline style declares it, and no `@property`
     * registers an initial value, the property is unset and the query fails.
     */
    private function styleQueriesCanHold(DOMElement $element, string $conditions): bool
    {
        if (!str_contains($conditions, 'style(')) return true;
        $author = $this->session->authorStyleAnalysis();
        foreach (explode('{', $conditions) as $condition) {
            if (1 !== preg_match('/^@container\s+style\(\s*(--[A-Za-z0-9_-]+)\s*:[^()]*\)\s*$/i', trim($condition), $query)) continue;
            $name = $query[1];
            if (preg_match('/@property\s+' . preg_quote($name, '/') . '(?![A-Za-z0-9_-])/', $this->session->sourceStyleResolutionState()->formLayoutCss())) continue;
            $ancestors = array();
            for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
                if (array_key_exists($name, SourceDeclarations::inline($node))) continue 2;
                $ancestors[] = $node;
            }
            foreach ($author->styleRules() as $rule) {
                if (!array_key_exists($name, $rule['declarations'] ?? array())) continue;
                foreach ($rule['selectors'] ?? array() as $record) {
                    $selector = (string) ($record['selector'] ?? '');
                    if ('' === $selector) continue;
                    foreach ($ancestors as $ancestor) {
                        $match = $author->selectorMatchCache()->matches($ancestor, $selector, $record['parsed'] ?? array());
                        // A selector the matcher cannot read may still declare it.
                        if (!($match['supported'] ?? false) || ($match['matches'] ?? false)) continue 4;
                    }
                }
            }
            return false;
        }
        return true;
    }

    /**
     * Value stated for this element by media-conditional rules.
     *
     * `specificityResolvedPresentationStyle()` reads the static collection
     * only. A capture serialises its desktop stylesheet behind a width query,
     * so properties a builder states there are absent from that view even
     * though they are what the document renders with. Later rules win, matching
     * declaration order within the collection.
     */
    public function conditionalDeclaration(DOMElement $element, string $property): string
    {
        $value = '';
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') as $rule ) {
            $declared = trim((string) ( $rule['declarations'][$property] ?? '' ));
            if ( '' === $declared ) {
                continue;
            }
            // A condition that never holds at the reference viewport (`@media
            // print` hiding nav chrome) is not the value the document renders
            // with; letting it through turns an anchored conditional winner
            // into a resting one.
            if ( ! $this->conditionsApplyAtReferenceViewport(ArrayField::array($rule, 'conditions')) ) {
                continue;
            }
            $value = $declared;
        }

        return $value;
    }

    /**
     * Viewport-scoped `display` values the source states for an element.
     *
     * A control that a responsive utility hides (`md:hidden`) states `display`
     * only inside a media condition. Resolving that element's box at one
     * reference viewport flattens the set to whichever value happened to apply
     * there, so the conditions have to travel with the values.
     *
     * Keyed by condition text, so a condition restated later keeps the value
     * that wins in source order.
     *
     * @return array<string, string>
     */
    public function conditionalDisplayRules(DOMElement $element): array
    {
        return $this->declaredPresentation($element, 'display')->conditional();
    }

    /**
     * Whether the element's own `display` draws a box at a viewport width.
     */
    public function displaysAtWidth(DOMElement $element, float $width): bool
    {
        $display = SourceDeclarations::inline($element)['display']
            ?? $this->declaredPresentation($element, 'display')->resolvedValueWhere(fn (array $conditions): bool => $this->cascade->conditionsApplyAtViewport($conditions, $width));

        return 'none' !== CssValueInspector::comparable($display);
    }

    /**
     * The element's resolved author declarations (inline included) at a
     * viewport width.
     *
     * @return array<string, string>
     */
    public function resolvedDeclarationsAtWidth(DOMElement $element, float $width): array
    {
        return SourceDeclarations::parse(($this->resolvedCascadeStyle)($element, 'static-conditional', $width));
    }

    /**
     * Everything the source stylesheet declares for one property on one element.
     *
     * Carriers used to walk the candidate rules themselves and resolve straight
     * to a scalar, each with its own copy of the selector match, the condition
     * filter and the layer check. That is why the same flattening defect kept
     * reappearing in unrelated features: a responsive `font-size` frozen at the
     * desktop breakpoint, a `md:hidden` control frozen visible. Collecting the
     * whole declared set once means a carrier that wants one value has to say
     * which one it means.
     */
    public function declaredPresentation(DOMElement $element, string $property): DeclaredPresentation
    {
        return $this->collectDeclaredPresentation($element, $property, array());
    }

    /**
     * The values a carrier has to restate per condition for one property.
     *
     * Unlike `declaredPresentation()->conditional()`, a longhand also loses to
     * a shorthand that resets it: `.b{padding:0}` ends an earlier media rule's
     * `padding-left` just as `.b{padding-left:0}` does. Only shorthands among
     * `$carried`, the properties the caller restates, count: dropping a
     * longhand for one the caller leaves out would lose the value.
     *
     * @param list<string> $carried
     * @param ?callable(string): bool $excludeSelector Selectors that do not count, as current-item rules do not at rest.
     * @return array<string, string>
     */
    public function restatableConditionalValues(DOMElement $element, string $property, array $carried, ?callable $excludeSelector = null): array
    {
        $shorthands = StyleResolver::BOX_SHORTHAND_LONGHANDS + array('gap' => array('row-gap', 'column-gap'));
        $resets = array_keys(array_filter(
            array_intersect_key($shorthands, array_flip($carried)),
            static fn (array $longhands): bool => in_array($property, $longhands, true)
        ));

        return array_filter(
            $this->collectDeclaredPresentation($element, $property, $resets, $excludeSelector)->conditional(),
            static fn (string $value): bool => '' !== $value
        );
    }

    /**
     * The text colours the source gives an element per condition, in cascade
     * order, as values a generated rule can restate: custom properties are
     * substituted, and a value that is unsafe or cannot be substituted is
     * left out. A colour read from a custom property also changes where a
     * condition redefines that property.
     *
     * `base` is the unconditional colour those conditions apply over, or ''
     * when the colour has no conditions: the caller's own value then stands.
     *
     * @param ?callable(string): bool $excludeSelector Selectors that do not count.
     * @param bool $inline Whether the element's inline style counts.
     * @return array{base: string, conditional: array<string, string>}
     */
    public function restatableTextColor(DOMElement $element, string $declared, ?callable $excludeSelector = null, bool $inline = true): array
    {
        $inlineColor = $inline ? (SourceDeclarations::inline($element)['color'] ?? null) : null;
        // The caller's value may have its custom properties substituted
        // already; the declaration still names the ones it reads.
        $source = $inlineColor ?? $this->alwaysDeclaredValue($this->collectDeclaredPresentation($element, 'color', array(), $excludeSelector));
        $base = $this->substitutedVariants(CssValueInspector::withoutImportant(str_contains($source, 'var(') ? $source : $declared), $element);
        $conditional = $base['conditional'];
        foreach ( $this->restatableConditionalValues($element, 'color', array( 'color' ), $excludeSelector) as $condition => $value ) {
            // An inline colour beats every normal stylesheet rule.
            if ( null !== $inlineColor && ( CssValueInspector::isImportant($inlineColor) || ! CssValueInspector::isImportant($value) ) ) {
                continue;
            }
            $variants = $this->substitutedVariants(CssValueInspector::withoutImportant($value), $element);
            if ( '' === $variants['base'] ) {
                continue;
            }
            // A condition stated again wins from its last position.
            unset($conditional[$condition]);
            $conditional[$condition] = $variants['base'];
            foreach ( $variants['conditional'] as $nested => $nestedValue ) {
                $key = $nested === $condition ? $condition : $condition . '{' . $nested;
                unset($conditional[$key]);
                $conditional[$key] = $nestedValue;
            }
        }
        $conditional = array_filter(
            $conditional,
            static fn (string $value, string $condition): bool => 1 !== preg_match('~[{}<>;]|/\*|(?:expression|url)\s*\(|javascript\s*:~i', $value)
                && 'revert-layer' !== strtolower($value)
                && array() !== SourceDeclarations::parse('color:' . $value)
                && 1 !== preg_match('~[};]|</|/\*~', $condition),
            ARRAY_FILTER_USE_BOTH
        );
        // Conditions that all restate the unconditional colour change nothing.
        if ( '' === $base['base'] || array() === array_filter($conditional, static fn (string $value): bool => $value !== $base['base']) ) {
            return array( 'base' => '', 'conditional' => array() );
        }

        return array( 'base' => $base['base'], 'conditional' => $conditional );
    }

    /**
     * The padding the source gives an element, as declaration lists a generated
     * rule can restate in order: the last list whose condition holds wins, so
     * shorthands and longhands reset each other as they do in the source.
     * Custom properties are substituted like {@see self::restatableTextColor()}.
     *
     * Empty when no list pads the element, and when one cannot be restated: a
     * value that is unsafe or needs the source's parent or layers, or a padding
     * a captured device's own sheet sets, which no condition can state.
     *
     * @param ?callable(string): bool $excludeSelector Selectors that do not count.
     * @param bool $inline Whether the element's inline style counts.
     * @return list<array{condition: string, declarations: array<string, string>}>
     */
    public function restatablePadding(DOMElement $element, ?callable $excludeSelector = null, bool $inline = true): array
    {
        return $this->paddingLists($element, $this->spacingEntries($element, static fn (string $property): bool => 1 === preg_match('/^padding(?:-|$)/', $property), $excludeSelector, $inline));
    }

    /**
     * Replay a spacing axis after native markup replaces its source box.
     * Read shorthand and longhand together so their relative cascade survives.
     *
     * @return array{base: string, conditional: array<string, string>}
     */
    public function responsiveSpacing(DOMElement $element, string $axis, string $default = '0'): array
    {
        $gap = in_array($axis, array('row-gap', 'column-gap'), true);
        $shorthand = $gap ? 'gap' : 'margin';
        $entries = $this->spacingEntries($element, static fn (string $property): bool => $property === $axis || $property === $shorthand);
        $base = $default;
        $conditional = array();
        foreach ( $entries as $entry ) {
            $variants = $this->substitutedVariants($entry['value'], $element);
            $values = array($entry['condition'] => $variants['base'] ?: $entry['value']);
            foreach ( $variants['conditional'] as $query => $value ) {
                $values['' === $entry['condition'] || $query === $entry['condition'] ? $query : $entry['condition'] . '{' . $query] = $value;
            }
            foreach ( $values as $query => $value ) {
                if ( preg_match('~[{}<>;]|/\*|(?:expression|url)\s*\(~i', $value) || preg_match('~[};]|</|/\*~', $query) ) {
                    continue;
                }
                if ( $shorthand === $entry['property'] ) {
                    $parts = CssValueSplitter::splitTopLevelWhitespace($value);
                    $index = match ($axis) {
                        'column-gap', 'margin-right' => 1,
                        'margin-left' => isset($parts[3]) ? 3 : 1,
                        default => 0,
                    };
                    $value = $parts[$index] ?? $parts[0] ?? $default;
                }
                if ( in_array(strtolower($value), array('normal', 'auto', 'initial', 'unset', 'revert', 'revert-layer'), true) ) {
                    $value = $default;
                }
                if ( '' === $query ) {
                    $base = $value;
                    $conditional = array();
                } else {
                    unset($conditional[$query]);
                    $conditional[$query] = $value;
                }
            }
        }
        if ( array() === array_filter($conditional, static fn (string $value): bool => CssValueInspector::comparable($value) !== CssValueInspector::comparable($base)) ) {
            $conditional = array();
        }
        return array('base' => $base, 'conditional' => $conditional);
    }

    /**
     * @param callable(string): bool $accept
     * @param ?callable(string): bool $excludeSelector
     * @return list<array{condition:string, property:string, value:string}>
     */
    private function spacingEntries(DOMElement $element, callable $accept, ?callable $excludeSelector = null, bool $inline = true): array
    {
        $entries = array();
        $collect = static function (array $declarations, array $fact) use (&$entries, $accept): void {
            foreach ( array_filter($declarations, $accept, ARRAY_FILTER_USE_KEY) as $property => $value ) {
                $entries[] = $fact + array(
                    'property' => $property,
                    'value' => CssValueInspector::withoutImportant((string) $value),
                    'important' => CssValueInspector::isImportant((string) $value),
                );
            }
        };
        foreach ( $this->session->sourceStyleResolutionState()->matchingRulesInCascadeOrder($element, 'static-conditional') as $index => $rule ) {
            $selector = (string) ($rule['selector'] ?? '');
            if ( null !== $excludeSelector && $excludeSelector($selector) ) {
                continue;
            }
            $queries = array_values(preg_grep('/^@layer\b/i', array_map('trim', $rule['conditions'] ?? array()), PREG_GREP_INVERT));
            foreach ( $queries as $query ) {
                if ( preg_match('/^@media\s*(.*)$/is', $query, $media) && ! MediaCondition::targetsScreen($media[1]) ) {
                    continue 2;
                }
            }
            $collect($rule['declarations'], array(
                'condition' => implode('{', $queries),
                'layer' => $rule['layerRank'] ?? null,
                'specificity' => $this->cascade->specificity($selector),
                'order' => (int) ($rule['cascadeOrder'] ?? $index),
            ));
        }
        if ( $inline ) {
            $collect(SourceDeclarations::inline($element), array( 'condition' => '', 'layer' => null, 'specificity' => array( 0, 0, 0 ), 'order' => PHP_INT_MAX, 'inline' => true ));
        }
        if ( array() === $entries || array() !== $this->authorViewport->propertiesDifferingByCaptureDevice($element, array_values(array_unique(array_column($entries, 'property')))) ) {
            return array();
        }
        usort($entries, static fn (array $left, array $right): int => CssCascade::wins($left, $right)
            ? (CssCascade::wins($right, $left) ? 0 : 1) : -1);

        return $entries;
    }

    /**
     * @param list<array{condition:string, property:string, value:string}> $entries
     * @return list<array{condition:string, declarations:array<string,string>}>
     */
    private function paddingLists(DOMElement $element, array $entries): array
    {
        $lists = array();
        $add = static function (string $condition, string $property, string $value) use (&$lists): void {
            // An unconditional shorthand replaces everything stated before it.
            if ( '' === $condition && 'padding' === $property ) {
                $lists = array();
            }
            $last = array_key_last($lists);
            if ( null === $last || $condition !== $lists[$last]['condition'] ) {
                $lists[] = array( 'condition' => $condition, 'declarations' => array() );
                $last = array_key_last($lists);
            }
            if ( 'padding' === $property ) {
                $lists[$last]['declarations'] = array();
            }
            unset($lists[$last]['declarations'][$property]);
            $lists[$last]['declarations'][$property] = $value;
        };
        foreach ( $entries as $entry ) {
            $variants = $this->substitutedVariants($entry['value'], $element);
            $values = array( $entry['condition'] => '' === $variants['base'] ? $entry['value'] : $variants['base'] );
            foreach ( $variants['conditional'] as $nested => $value ) {
                $values['' === $entry['condition'] || $nested === $entry['condition'] ? $nested : $entry['condition'] . '{' . $nested] = $value;
            }
            foreach ( $values as $condition => $value ) {
                $keyword = strtolower(trim($value));
                if ( in_array($keyword, array( 'inherit', 'revert-layer' ), true)
                    || 1 === preg_match('~[{}<>;]|/\*|(?:expression|url)\s*\(|javascript\s*:~i', $value)
                    || 1 === preg_match('~[};]|</|/\*~', (string) $condition)
                ) {
                    return array();
                }
                // A link has no padding of its own to go back to.
                $add((string) $condition, $entry['property'], in_array($keyword, array( 'unset', 'initial', 'revert' ), true) ? '0' : trim($value));
            }
        }
        foreach ( $lists as $list ) {
            if ( array() !== array_filter($list['declarations'], CssValueInspector::isNonZero(...)) ) {
                return $lists;
            }
        }

        return array();
    }

    /** The value that wins under no condition; a cascade layer is not one. */
    private function alwaysDeclaredValue(DeclaredPresentation $declared): string
    {
        return $declared->resolvedValueWhere(static fn (array $conditions): bool => array() === preg_grep('/^@layer\b/i', $conditions, PREG_GREP_INVERT));
    }

    /**
     * A value with its custom properties substituted: once with their
     * unconditional definitions, and once per condition that redefines one of
     * them. `base` is '' when a property it reads has no value.
     *
     * @return array{base: string, conditional: array<string, string>}
     */
    private function substitutedVariants(string $value, DOMElement $element): array
    {
        if ( ! str_contains($value, 'var(') ) {
            return array( 'base' => $value, 'conditional' => array() );
        }
        $resolved = $this->customProperties->resolve($value, $element);
        $static = str_contains($this->customProperties->resolveCascaded($resolved, $element), 'var(') ? '' : $resolved;
        // A palette the colour scheme switches stays a live reference, which
        // follows every condition on its own.
        if ( str_contains($resolved, 'var(') ) {
            return array( 'base' => $static, 'conditional' => array() );
        }
        $properties = $this->cascade->customProperties($element, true);
        $definitions = $this->conditionalCustomProperties($value, $properties, $element);
        $base = $this->customProperties->expand($value, $properties);
        if ( array() === $definitions || str_contains($base, 'var(') ) {
            return array( 'base' => $static, 'conditional' => array() );
        }
        $conditional = array();
        foreach ( $definitions as $condition => $redefined ) {
            $variant = $this->customProperties->expand($value, array_replace($properties, $redefined));
            if ( ! str_contains($variant, 'var(') ) {
                $conditional[$condition] = $variant;
            }
        }

        return array( 'base' => $base, 'conditional' => $conditional );
    }

    /**
     * The background colour the source gives an element, as values a generated
     * rule can restate in order: the last one whose condition holds wins. A
     * `background` shorthand states its colour layer, which is transparent
     * when it names none. Custom properties are substituted like
     * {@see self::restatableTextColor()}.
     *
     * Empty when no value paints, and when one cannot be restated: it is
     * unsafe or needs the source's parent, layers or text colour, or a captured
     * device's own sheet sets it, which no condition can state.
     *
     * @param ?callable(string): bool $excludeSelector Selectors that do not count.
     * @param bool $inline Whether the element's inline style counts.
     * @return list<array{condition: string, value: string}>
     */
    public function restatableBackgroundColor(DOMElement $element, ?callable $excludeSelector = null, bool $inline = true): array
    {
        $entries = array();
        $collect = static function (array $declarations, array $fact) use (&$entries): void {
            foreach ( $declarations as $property => $value ) {
                if ( 'background' === $property || 'background-color' === $property ) {
                    $entries[] = $fact + array(
                        'property' => $property,
                        'value' => trim(CssValueInspector::withoutImportant((string) $value)),
                        'important' => CssValueInspector::isImportant((string) $value),
                    );
                }
            }
        };
        foreach ( $this->session->sourceStyleResolutionState()->matchingRulesInCascadeOrder($element, 'static-conditional') as $index => $rule ) {
            $selector = (string) ($rule['selector'] ?? '');
            if ( null !== $excludeSelector && $excludeSelector($selector) ) {
                continue;
            }
            $queries = array_values(preg_grep('/^@layer\b/i', array_map('trim', $rule['conditions'] ?? array()), PREG_GREP_INVERT) ?: array());
            foreach ( $queries as $query ) {
                if ( preg_match('/^@media\s*(.*)$/is', $query, $media) && ! MediaCondition::targetsScreen($media[1]) ) {
                    continue 2;
                }
            }
            $collect($rule['declarations'], array(
                'condition' => implode('{', $queries),
                'layer' => $rule['layerRank'] ?? null,
                'specificity' => $this->cascade->specificity($selector),
                'order' => (int) ($rule['cascadeOrder'] ?? $index),
            ));
        }
        if ( $inline ) {
            $collect(SourceDeclarations::inline($element), array( 'condition' => '', 'layer' => null, 'specificity' => array( 0, 0, 0 ), 'order' => PHP_INT_MAX, 'inline' => true ));
        }
        if ( array() === $entries || array() !== $this->authorViewport->propertiesDifferingByCaptureDevice($element, array( 'background', 'background-color' )) ) {
            return array();
        }
        usort($entries, static fn (array $left, array $right): int => CssCascade::wins($left, $right)
            ? (CssCascade::wins($right, $left) ? 0 : 1) : -1);

        $values = array();
        foreach ( $entries as $entry ) {
            $variants = $this->substitutedVariants($entry['value'], $element);
            $stated = array( $entry['condition'] => '' === $variants['base'] ? $entry['value'] : $variants['base'] );
            foreach ( $variants['conditional'] as $nested => $value ) {
                $stated['' === $entry['condition'] || $nested === $entry['condition'] ? $nested : $entry['condition'] . '{' . $nested] = $value;
            }
            foreach ( $stated as $condition => $value ) {
                $condition = (string) $condition;
                $color = 'background' === $entry['property'] ? CssBackgroundShorthand::color($value) : trim($value);
                $keyword = strtolower($color);
                if ( in_array($keyword, array( '', 'inherit', 'revert-layer', 'currentcolor' ), true)
                    || 1 === preg_match('~[{}<>;]|/\*|(?:expression|url)\s*\(|javascript\s*:~i', $color)
                    || 1 === preg_match('~[};]|</|/\*~', $condition)
                ) {
                    return array();
                }
                // An unconditional value replaces everything stated before it.
                if ( '' === $condition ) {
                    $values = array();
                }
                $values[] = array( 'condition' => $condition, 'value' => in_array($keyword, array( 'initial', 'unset', 'revert' ), true) ? 'transparent' : $color );
            }
        }
        foreach ( $values as $value ) {
            if ( ! CssValueInspector::isTransparentColor($value['value']) ) {
                return $values;
            }
        }

        return array();
    }

    /**
     * The definitions screen conditions give the custom properties a value
     * reads, directly or through one another, on the element or the nearest
     * ancestors that declare them.
     *
     * @param array<string, string> $properties The unconditional definitions.
     * @return array<string, array<string, string>>
     */
    private function conditionalCustomProperties(string $value, array $properties, DOMElement $element): array
    {
        $names = array();
        $stated = array();
        $pending = array( $value );
        while ( null !== ( $text = array_pop($pending) ) ) {
            preg_match_all('/var\(\s*(--[A-Za-z0-9_-]+)/', $text, $references);
            foreach ( $references[1] as $name ) {
                if ( isset($names[$name]) ) {
                    continue;
                }
                $names[$name] = true;
                $pending[] = $properties[$name] ?? '';
                foreach ( $this->session->authorStyleAnalysis()->styleRules() as $index => $rule ) {
                    if ( array() !== ( $rule['conditions'] ?? array() ) && isset($rule['declarations'][$name]) ) {
                        $condition = self::conditionKey($rule['conditions']);
                        $stated[$condition] = max($stated[$condition] ?? 0, $index);
                        $pending[] = (string) $rule['declarations'][$name];
                    }
                }
            }
        }
        $definitions = array();
        for ( $node = $element; array() !== $stated && array() !== $names && $node instanceof DOMElement; $node = $node->parentNode ) {
            $groups = $this->authoredControlPresentation($node, array_keys($names));
            // An ancestor's definition stops at one that always applies.
            $names = array_diff_key($names, $groups[''] ?? array());
            unset($groups['']);
            $groups = array_filter($groups, static fn (string $condition): bool => array() === array_filter(
                explode('{', $condition),
                static fn (string $query): bool => 1 === preg_match('/^@media\s*(.*)$/is', trim($query), $media) && ! MediaCondition::targetsScreen($media[1])
            ), ARRAY_FILTER_USE_KEY);
            // The condition stated last in the source wins where several hold.
            uksort($groups, static fn (string $left, string $right): int => ( $stated[$left] ?? 0 ) <=> ( $stated[$right] ?? 0 ));
            // The nearest definition wins, so it is stated last.
            foreach ( $groups as $condition => $group ) {
                $farther = $definitions[$condition] ?? array();
                unset($definitions[$condition]);
                $definitions[$condition] = array_replace($farther, array_map(CssValueInspector::withoutImportant(...), $group));
            }
        }

        return $definitions;
    }

    /**
     * @param list<string> $resets Shorthands that end `$property` where they follow it, entered with an empty value.
     * @param ?callable(string): bool $excludeSelector
     */
    private function collectDeclaredPresentation(DOMElement $element, string $property, array $resets, ?callable $excludeSelector = null): DeclaredPresentation
    {
        $entries = array();
        foreach ( $this->session->sourceStyleResolutionState()->matchingRulesInCascadeOrder($element, 'static-conditional') as $index => $rule ) {
            if ( null !== $excludeSelector && $excludeSelector((string) $rule['selector']) ) {
                continue;
            }
            $declared = trim((string) ( $rule['declarations'][ $property ] ?? ('vertical-align' === $property ? ($rule['sourceVerticalAlign'] ?? '') : '') ));
            $important = CssValueInspector::isImportant($declared);
            $reset = null;
            // A `font` shorthand left whole at parse time (a fluid or var()
            // size) still declares every font longhand, and beats the rule's
            // own longhand unless that longhand follows it. Skipping it let a
            // layered `h2{font-size:inherit}` preflight look like the only
            // declared size, which was then baked inline over the author's
            // `.section h2{font:500 clamp(…)/1.05 serif}`.
            $font = $rule['pendingFont'] ?? null;
            if ( is_string($font) && in_array($property, StyleResolver::FONT_SHORTHAND_LONGHANDS, true)
                && ( '' === $declared || ! in_array($property, $rule['pendingFontFollowingProperties'] ?? array(), true) ) ) {
                $expanded = trim(CssFontShorthand::expand($this->customProperties->resolve($font, $element), true)[ $property ] ?? '');
                if ( '' !== $expanded ) {
                    $declared  = CssValueInspector::withoutImportant($expanded);
                    $important = CssValueInspector::isImportant($font);
                    $declared .= $important ? ' !important' : '';
                }
            }
            foreach ( $rule['declarations'] as $name => $value ) {
                if ( $name === $property ) {
                    $reset = null;
                } elseif ( in_array($name, $resets, true) ) {
                    $reset = CssValueInspector::isImportant((string) $value);
                }
            }
            if ( null !== $reset && ( $reset || ! $important ) ) {
                $declared  = '';
                $important = $reset;
            } elseif ( '' === $declared ) {
                continue;
            }

            $conditions = array_map('trim', $rule['conditions'] ?? array());
            // `@layer` scopes a declaration without conditioning it on the
            // viewport, so it is carried as the entry's layer rather than as a
            // condition the author could restate.
            $queries = array_values(array_filter(
                $conditions,
                static fn (string $condition): bool => 1 !== preg_match('/^@layer\b/i', $condition)
            ));

            $entries[] = array(
                'value' => $declared,
                'conditions' => $conditions,
                'queries' => $queries,
                'layer' => $rule['layer'] ?? null,
                'applies' => array() === $conditions || $this->conditionsApplyAtReferenceViewport($conditions),
                'important' => $important,
                'layerRank' => $rule['layerRank'] ?? null,
                'specificity' => $this->cascade->specificity((string) $rule['selector']),
                'order' => (int) ($rule['cascadeOrder'] ?? $index),
            );
        }

        // Candidate selectors are individual selector-list arms. Rank only the
        // matching arm, using the same author cascade as the static resolver.
        $fact = static fn (array $entry): array => array_replace($entry, array('layer' => $entry['layerRank']));
        usort($entries, static fn (array $left, array $right): int => CssCascade::wins($fact($left), $fact($right))
            ? (CssCascade::wins($fact($right), $fact($left)) ? 0 : 1) : -1);

        return DeclaredPresentation::fromEntries($entries);
    }

    /**
     * The screen rules that declare `$property` on `$element`, in cascade
     * order (the winner last), each with the selector arm that matched. Print
     * and speech rules never paint a screen and are left out; a caller that
     * needs one resting value reads `queries` to refuse a viewport variant.
     *
     * @return list<array{selector: string, value: string, queries: list<string>, important: bool, layer: int|null}>
     */
    public function declaringRules(DOMElement $element, string $property): array
    {
        $entries = array();
        foreach ( $this->session->sourceStyleResolutionState()->matchingRulesInCascadeOrder($element, 'static-conditional') as $index => $rule ) {
            $declared = trim((string) ($rule['declarations'][ $property ] ?? ''));
            if ( '' === $declared ) {
                continue;
            }
            $conditions = array_map('trim', $rule['conditions'] ?? array());
            foreach ( $conditions as $condition ) {
                if ( preg_match('/^@media\s*(.*)$/is', $condition, $media) && ! MediaCondition::targetsScreen($media[1]) ) {
                    continue 2;
                }
            }
            $selector = (string) ($rule['selector'] ?? '');
            $entries[] = array(
                'selector' => $selector,
                'value' => CssValueInspector::withoutImportant($declared),
                'queries' => array_values(array_filter($conditions, static fn (string $condition): bool => 1 !== preg_match('/^@layer\b/i', $condition))),
                'important' => CssValueInspector::isImportant($declared),
                'layer' => $rule['layerRank'] ?? null,
                'specificity' => $this->cascade->specificity($selector),
                'order' => (int) ($rule['cascadeOrder'] ?? $index),
            );
        }
        usort($entries, static fn (array $left, array $right): int => CssCascade::wins($left, $right)
            ? (CssCascade::wins($right, $left) ? 0 : 1) : -1);

        return array_map(static fn (array $entry): array => array(
            'selector' => $entry['selector'],
            'value' => $entry['value'],
            'queries' => $entry['queries'],
            'important' => $entry['important'],
            'layer' => $entry['layer'],
        ), $entries);
    }

    /** @return list<array{value:string,queries:list<string>,layer:string|null,layerRank:int|null,important:bool,order:int,specificity:array<int,int>}> */
    public function declarationSequence(DOMElement $element, string $property): array
    {
        $entries = array();
        foreach ($this->session->sourceStyleResolutionState()->matchingRulesInCascadeOrder($element, 'static-conditional') as $index => $rule) {
            $declared = trim((string) ($rule['declarations'][$property] ?? ''));
            $selector = (string) ($rule['selector'] ?? '');
            if ('' === $declared) continue;
            $conditions = array_map('trim', $rule['conditions'] ?? array());
            $entries[] = array(
                'value' => $declared,
                'queries' => array_values(array_filter($conditions, static fn (string $condition): bool => 1 !== preg_match('/^@layer\b/i', $condition))),
                'layer' => $rule['layer'] ?? null,
                'layerRank' => $rule['layerRank'] ?? null,
                'important' => CssValueInspector::isImportant($declared),
                'order' => (int) ($rule['cascadeOrder'] ?? $index),
                'specificity' => $this->cascade->specificity($selector),
            );
        }

        return $entries;
    }

    /**
     * Resolve a source display declaration with the conditional custom-property
     * scope that a responsive capture applies to the rendered element.
     */
    public function resolvedConditionalDisplay(DOMElement $element): string
    {
        $display = $this->conditionalDeclaration($element, 'display');
        if ( '' === $display ) {
            $display = (string) (SourceDeclarations::parse(($this->specificityResolvedPresentationStyle)($element))['display'] ?? '');
        }

        $display = trim(preg_replace('/\s*!important\s*$/i', '', $display) ?? $display);
        return $this->customProperties->expand($display, $this->customProperties->conditionalCascaded($element));
    }

    /** A supported subject can reject a rule even when its ancestor hooks are uncertain. */
    private function selectorSubjectProvesNonMatch(string $selector, DOMElement $element): bool
    {
        $parsed = $this->context->parsedCssSelector($selector);
        $span = $parsed['rightmost_compound_span'] ?? null;
        if (! is_array($span)) {
            return false;
        }
        $subject = substr($selector, (int) $span['start'], (int) $span['end'] - (int) $span['start']);
        // Preserve the conservative fallback for relational/alternative subjects.
        return ! preg_match('/:(?:is|where|has)\s*\(/i', $subject)
            && ($this->isSupportedCssSelector)($subject)
            && ! $this->session->sourceStyleResolutionState()->matches($element, $subject);
    }

    /**
     * Declarations the source stylesheet authors for an element, in any
     * condition: the resting cascade, or else every matched conditional rule.
     * A control styled only inside a media query or a device-gated stylesheet
     * is still an authored control, not an unstyled one.
     *
     * @return array<string, string>
     */
    public function authoredPresentationDeclarations(DOMElement $element): array
    {
        $declarations = ($this->structuralPresentationDeclarations)($element);
        if ( array() !== $declarations ) {
            return $declarations;
        }
        foreach ( $this->session->sourceStyleResolutionState()->matchingRulesInCascadeOrder($element, 'conditional') as $rule ) {
            $declarations = SourceDeclarations::merge($declarations, $rule['declarations']);
        }

        return $declarations;
    }

    /**
     * Like hasConditionalStyleFamily(), but a print or speech rule
     * (`@media print{body{color:black}}`) never renders on screen, so it does
     * not vary the screen value of a root default.
     */
    public function hasScreenConditionalStyleFamily(DOMElement $element, string $family): bool
    {
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'conditional') as $rule ) {
            foreach ( $rule['conditions'] ?? array() as $condition ) {
                if ( preg_match('/^@media\s*(.*)$/is', trim((string) $condition), $media) && ! MediaCondition::targetsScreen($media[1]) ) {
                    continue 2;
                }
            }
            foreach (array_keys($rule['declarations']) as $property) {
                if ($family === ResponsivePropertyFamily::of($property)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function hasConditionalStyleFamily(DOMElement $element, string $family): bool
    {
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'conditional') as $rule ) {
            foreach (array_keys($rule['declarations']) as $property) {
                if ($family === ResponsivePropertyFamily::of($property)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether every media-conditional rule that styles the family repeats the
     * resting rules' own declarations, as a capture that keeps one stylesheet
     * per device does. The family then renders the same under each condition.
     */
    public function conditionalStyleFamilyRepeatsResting(DOMElement $element, string $family): bool
    {
        $state = $this->session->sourceStyleResolutionState();
        $inFamily = static function (array $rule) use ($family): array {
            $declared = array_filter($rule['declarations'], static fn (string $property): bool => $family === ResponsivePropertyFamily::of($property), ARRAY_FILTER_USE_KEY);
            ksort($declared);
            return $declared;
        };
        $resting = array_unique(array_filter(array_map($inFamily, $state->matchingRules($element, 'static'))), SORT_REGULAR);
        $conditional = array_filter(array_map($inFamily, $state->matchingRules($element, 'conditional')));

        return 1 === count($resting) && array() === array_filter($conditional, static fn (array $declared): bool => $declared !== reset($resting));
    }

    /**
     * Whether a conditional rule, or another captured device's sheet, gives
     * the element another font than its resting family. A breakpoint that
     * scales a heading often restates the whole shorthand
     * (`@media(min-width:700px){.brand h1{font:700 62px serif}}`), which
     * leaves the family as it was.
     */
    public function variesFontFamily(DOMElement $element, ?string $family): bool
    {
        if ( array() !== $this->authorViewport->propertiesDifferingByCaptureDevice($element, array( 'font-family' ))
            && ( null === $family || ! $this->authorViewport->keepsFontFamilyAcrossSwappedClasses($element, $family) ) ) return true;
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'conditional') as $rule ) {
            $families = array();
            if ( isset($rule['declarations']['font-family']) ) {
                $families[] = $this->customProperties->resolve((string) $rule['declarations']['font-family'], $element);
            }
            $shorthand = $rule['pendingFont'] ?? $rule['declarations']['font'] ?? null;
            if ( null !== $shorthand ) {
                $families[] = $this->viewportInvariantFontFamily($element, (string) $shorthand);
            }
            foreach ( $families as $restated ) {
                if ( null === $family || null === $restated || CssValueInspector::comparable($restated) !== CssValueInspector::comparable($family) ) return true;
            }
        }

        return false;
    }

    /**
     * Whether a resting rule that sets one of the properties on the element
     * reads a custom property that a media-conditional rule redefines on the
     * element or an ancestor (`@media (prefers-color-scheme:dark){:root{
     * --fg:…}}`). The property then renders differently under that condition
     * although no conditional rule restyles the element itself.
     *
     * @param list<string> $properties
     */
    public function readsConditionalCustomProperty(DOMElement $element, array $properties): bool
    {
        $properties = array_map('strtolower', $properties);
        $readers = array();
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            // Only a rule that reads a custom property can add a reader.
            if ( array() === ($rule['customPropertyReferences'] ?? array()) ) continue;
            $declared = array_map('strtolower', array_map('strval', array_keys($rule['declarations'] ?? array())));
            if ( isset($rule['pendingFont']) ) array_push($declared, ...StyleResolver::FONT_SHORTHAND_LONGHANDS);
            if ( array() !== array_intersect($properties, $declared) ) {
                foreach ( $rule['customPropertyReferences'] ?? array() as $name ) $readers[(string) $name] = true;
            }
        }
        return $this->hasCustomPropertyOverride($element, $readers);
    }

    /** Check the winning value's variable dependencies for conditional or interaction-state overrides. */
    public function valueReadsDynamicCustomProperty(DOMElement $element, string $value): bool
    {
        if ( ! str_contains($value, 'var(') ) return false;
        $definitions = $this->cascade->customProperties($element, true);
        $readers = array();
        CssVariableExpander::expand($value, static function (string $name) use ($definitions, &$readers): ?string {
            $readers[$name] = trim((string) ($definitions[$name] ?? ''));
            return $definitions[$name] ?? null;
        });
        return $this->hasCustomPropertyOverride($element, $readers, true);
    }

    /**
     * The family a resting `font` shorthand renders on the element at every
     * viewport, or null when it cannot be stated. A shorthand that reads a
     * design token (`font:var(--paragraph-font)`) often has its token
     * redefined per breakpoint only to scale the size; the family is then
     * still one value, which native typography support can own. A token an
     * interaction state redefines, or a family that differs under any
     * condition that redefines a token the value reads, keeps the family in
     * the stylesheet.
     */
    public function viewportInvariantFontFamily(DOMElement $element, string $font): ?string
    {
        if ( '' === trim($font) || CssValueInspector::isImportant($font) ) return null;
        $family = self::shorthandFamily($this->customProperties->resolveCascaded($font, $element));
        if ( null === $family || ! str_contains($font, 'var(') ) return $family;
        $definitions = $this->cascade->customProperties($element, true);
        $readers = array();
        CssVariableExpander::expand($font, static function (string $name) use ($definitions, &$readers): ?string {
            $readers[$name] = true;
            return $definitions[$name] ?? null;
        });
        for ( $current = $element; $current instanceof DOMElement; $current = $current->parentNode instanceof DOMElement ? $current->parentNode : null ) {
            foreach ( $this->session->sourceStyleResolutionState()->matchingRules($current, 'reveal-state') as $match ) {
                $rule = $match['rule'];
                if ( '' !== ($rule['state'] ?? '') && array_intersect_key($readers, $rule['declarations'] ?? array()) !== array() ) return null;
            }
        }
        $names = implode(' ', array_map(static fn (string $name): string => 'var(' . $name . ')', array_keys($readers)));
        foreach ( $this->customProperties->conditionStacks($names) as $conditions ) {
            $value = $this->customProperties->expand($font, $this->conditionedCustomProperties($names, $element, $conditions));
            if ( $family !== self::shorthandFamily($value) ) return null;
        }
        return $family;
    }

    private static function shorthandFamily(string $font): ?string
    {
        $family = trim(CssFontShorthand::expand($font, true)['font-family'] ?? '');
        return '' === $family || str_contains($family, 'var(') ? null : $family;
    }

    /** @param array<string, true|string> $readers Property names; a string is the resting value, which a rule may restate. */
    private function hasCustomPropertyOverride(DOMElement $element, array $readers, bool $includeStates = false): bool
    {
        if ( array() === $readers ) return false;
        for ( $current = $element; $current instanceof DOMElement; $current = $current->parentNode instanceof DOMElement ? $current->parentNode : null ) {
            foreach ( $this->session->sourceStyleResolutionState()->matchingRules($current, 'conditional') as $rule ) {
                foreach ( ($rule['declarations'] ?? array()) + ($rule['cascadedDeclarations'] ?? array()) as $property => $value ) {
                    if ( isset($readers[(string) $property]) && $readers[(string) $property] !== trim((string) $value) ) return true;
                }
            }
            if ( $includeStates ) {
                foreach ( $this->session->sourceStyleResolutionState()->matchingRules($current, 'reveal-state') as $match ) {
                    $rule = $match['rule'];
                    if ( '' !== ($rule['state'] ?? '') && array_intersect_key($readers, $rule['declarations'] ?? array()) !== array() ) return true;
                }
            }
        }
        return false;
    }

    /**
     * Author-declared values from conditional rules, such as media queries.
     *
     * @param array<int, string> $properties
     * @return array<string, array<int, string>>
     */
    public function conditionalAuthorDeclaredPropertyValues(DOMElement $element, array $properties): array
    {
        sort($properties, SORT_STRING);
        $wanted = array_fill_keys($properties, true);
        $declared = array();
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'conditional') as $rule ) {
            foreach ( $rule['declarations'] as $property => $value ) {
                if ( isset($wanted[ strtolower((string) $property) ]) ) {
                    $declared[ strtolower((string) $property) ][] = CssValueInspector::comparable((string) $value);
                }
            }
        }
        return $declared;
    }

    /**
     * Every value the author stylesheet states for these properties on this
     * element in its resting state, at any viewport, in source order with the
     * inline style last.
     *
     * The source-style collections keep only the classification allow-list, so
     * a property such as `text-indent` or `clip` never reaches them; the author
     * analysis keeps every declaration together with its condition stack. This
     * answers "does the source ever state X here" for recognition, not which
     * value wins, so callers must not project it.
     *
     * A null property list answers for every property the source states.
     * With `$accepts`, only the stylesheet rules it accepts answer.
     *
     * @param array<int, string>|null $properties
     * @param (callable(array<string, mixed>): bool)|null $accepts
     * @return array<string, list<string>>
     */
    public function authorDeclaredValuesAtAnyViewport(DOMElement $element, ?array $properties, ?callable $accepts = null): array
    {
        $wanted = null === $properties ? null : array_fill_keys(array_map('strtolower', $properties), true);
        $authorStyles = $this->session->authorStyleAnalysis();
        $selectorCache = $authorStyles->selectorMatchCache();
        $rules = $selectorCache->styleRuleCandidates($element, 'author-structural', $authorStyles->styleRuleMatchIndex());
        $declarationSets = array();
        foreach ( $selectorCache->matchingCandidates($element, 'author-structural', $rules) as $rule ) {
            if ( null === ($rule['parsed']['pseudo_state_suffix_span'] ?? null) && ( null === $accepts || $accepts($rule) ) ) {
                $declarationSets[] = $rule['declarations'] ?? array();
            }
        }
        if ( null === $accepts ) {
            $declarationSets[] = SourceDeclarations::inline($element);
        }

        $declared = array();
        foreach ( $declarationSets as $declarations ) {
            foreach ( $declarations as $property => $value ) {
                $property = strtolower((string) $property);
                if ( null === $wanted || isset($wanted[ $property ]) ) {
                    $declared[ $property ][] = (string) $value;
                }
            }
        }

        return $declared;
    }

    /**
     * What author rules declare for the element's states (`:hover`) and its
     * generated boxes (`::before`), keyed by selector and conditions. The
     * resolved declarations of an element never include these.
     *
     * @return array<string, array<string, string>>
     */
    public function stateAndPseudoElementDeclarations(DOMElement $element): array
    {
        $sourceStyles = $this->session->sourceStyleResolutionState();
        $declared = array();
        foreach ( $sourceStyles->pseudoElementRules() as $rule ) {
            if ( $sourceStyles->matches($element, $rule['selector']) ) {
                $declared[ (string) json_encode(array( $rule['selector'], $rule['pseudo'] ?? '', $rule['conditions'] ?? array() )) ] = $rule['declarations'] ?? array();
            }
        }
        foreach ( $this->session->authorStyleRuleCandidates($element) as $rule ) {
            if ( isset($rule['parsed']['pseudo_state_suffix_span'])
                && $sourceStyles->selectorMatchCache->matches($element, $rule['selector'], $rule['parsed'], true)['matches'] ) {
                $declared[ (string) json_encode(array( $rule['selector'], $rule['conditions'] ?? array() )) ] = $rule['declarations'] ?? array();
            }
        }

        return $declared;
    }

    public function hasConditionalVisibleDisplay(DOMElement $element): bool
    {
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'conditional') as $rule ) {
            $display = CssValueInspector::comparable((string) ($rule['declarations']['display'] ?? ''));
            if ( '' !== $display && 'none' !== $display ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the authored resting cascade across static AND media-conditional
     * rules that apply at the desktop reference viewport.
     *
     * `specificityResolvedPresentationStyle()` reads the static collection only,
     * which is right for carrying presentation: class-owned conditional values
     * must stay under author-stylesheet ownership so media queries keep winning
     * the cascade. Recognition, however, needs to SEE those values — a capture
     * serialises a builder's desktop styles behind a width query, so an explicit
     * control surface can be invisible to the static view even though it is what
     * the document renders with. Consumers must use this for classification
     * signals only, never for presentation projection.
     */
    public function controlSurfaceResolvedStyle(DOMElement $element): string
    {
        return ($this->resolvedCascadeStyle)($element, 'static-conditional');
    }

    /**
     * Whether the element's own resolved author cascade is `display:none` at
     * every viewport its `display` rules distinguish, the reference one
     * included. A `hidden md:block` element is visible at some width and so
     * is not hidden here.
     */
    public function isDisplayNoneAtEveryViewport(DOMElement $element): bool
    {
        return $this->hasPropertyValueAtEveryViewport($element, 'display', 'none');
    }

    /**
     * {@see isDisplayNoneAtEveryViewport()}, also reading a `display` stated
     * through a custom property (`display:var(--submit-display)`). A property
     * that a condition or an interaction state redefines proves nothing.
     */
    public function computesDisplayNoneAtEveryViewport(DOMElement $element): bool
    {
        foreach ( $this->propertyViewportWidths($element, array( 'display' )) as $width ) {
            $display = (string) ( SourceDeclarations::parse(($this->resolvedCascadeStyle)($element, 'static-conditional', $width))['display'] ?? '' );
            if ( str_contains($display, 'var(') ) {
                if ( $this->valueReadsDynamicCustomProperty($element, $display) ) {
                    return false;
                }
                $display = $this->customProperties->resolveCascaded($display, $element);
            }
            if ( 'none' !== CssValueInspector::comparable($display) ) {
                return false;
            }
        }

        return true;
    }

    /** Recognition only: the resolved author value must match across every viewport partition. */
    public function hasPropertyValueAtEveryViewport(DOMElement $element, string $property, string $value): bool
    {
        foreach ( $this->propertyViewportWidths($element, array( $property )) as $width ) {
            $resolved = (string) ( SourceDeclarations::parse(($this->resolvedCascadeStyle)($element, 'static-conditional', $width))[$property] ?? '' );
            if ( CssValueInspector::comparable($value) !== CssValueInspector::comparable($resolved) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The value media rules alone give the property on a screen when they all
     * agree and one of them applies at every width (`@media (max-width:
     * 576px){.intro p{color:#345}}` beside its `min-width: 577px` twin), or
     * ''. No resting rule sets it, yet it varies no more than one that does.
     * A rule that a stronger one overrides under the same conditions
     * (`.list li` beside `.list li.active`) paints nothing and is not compared.
     */
    public function viewportInvariantConditionalValue(DOMElement $element, string $property): string
    {
        $winners = array();
        foreach ( $this->declaringRules($element, $property) as $rule ) {
            if ( array() === $rule['queries'] || $rule['important'] || str_contains($rule['value'], 'var(') ) {
                return '';
            }
            $winners[ (string) json_encode($rule['queries']) ] = $rule['value'];
        }
        $value = (string) reset($winners);
        foreach ( $winners as $winner ) {
            if ( CssValueInspector::comparable($value) !== CssValueInspector::comparable($winner) ) {
                return '';
            }
        }

        return '' !== $value && $this->hasPropertyValueAtEveryViewport($element, $property, $value) ? $value : '';
    }

    /** First displayed pixel after a responsive narrow-screen display:none. */
    public function displayHiddenBelow(DOMElement $element): ?int
    {
        $display = fn (float $width): string => CssValueInspector::comparable((string) (
            SourceDeclarations::parse(($this->resolvedCascadeStyle)($element, 'static-conditional', $width))['display'] ?? ''
        ));
        $breakpoint = null;
        foreach ( $this->propertyViewportWidths($element, array('display')) as $width ) {
            $pixel = (int) ceil($width);
            if ( $pixel > 1 && 'none' === $display($pixel - 1) && 'none' !== $display($pixel) ) {
                $breakpoint = max($breakpoint ?? 0, $pixel);
            }
        }

        return $breakpoint;
    }

    /** @param list<string> $properties
     * @return list<float>
     */
    public function propertyViewportWidths(DOMElement $element, array $properties): array
    {
        $widths = array( (float) StyleResolver::DESKTOP_REFERENCE_WIDTH );
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') as $rule ) {
            if ( array() === array_intersect_key($rule['declarations'], array_flip($properties)) ) {
                continue;
            }
            foreach ( $rule['conditions'] ?? array() as $condition ) {
                if ( 1 !== preg_match('/^@media\b/i', trim((string) $condition)) || ! preg_match_all('/(\d*\.?\d+)\s*(px|r?em)\b/i', (string) $condition, $matches, PREG_SET_ORDER) ) {
                    continue;
                }
                foreach ( $matches as $match ) {
                    $px = (float) $match[1] * ( 'px' === strtolower($match[2]) ? 1.0 : 16.0 );
                    array_push($widths, $px, max(1.0, $px - 1.0), $px + 1.0);
                }
            }
        }
        $widths = array_values(array_unique($widths, SORT_REGULAR));
        sort($widths, SORT_NUMERIC);
        return $widths;
    }

    /**
     * Box declarations that author rules give this element only under a media
     * query, resolved per condition stack.
     *
     * A materialized SVG becomes an `<img>` that no `svg` selector reaches, and
     * the wrappers such rules go through are often flattened, so the projected
     * stylesheet cannot size it. The resting cascade
     * ({@see StyleResolver::presentationDeclarations()}) leaves media rules out. Each entry is
     * one property's winner inside one condition stack (with `@layer` dropped,
     * since the carrier is unlayered), ordered so that emitting them in order
     * at equal specificity resolves overlapping stacks the way the source
     * cascade does. Custom properties the value reads are re-rooted from the
     * nearest source element defining them under the same conditions.
     *
     * @param list<string> $properties
     * @return list<array{conditions: list<string>, property: string, value: string, customProperties: array<string, string>}>
     */
    public function mediaConditionedBoxDeclarations(DOMElement $element, array $properties): array
    {
        return $this->boxDeclarationsByCondition($element, $this->session->sourceStyleResolutionState()->matchingRules($element, 'image-shape'), $properties, false);
    }

    /**
     * Box declarations that another captured device's sheets give this element
     * instead of the ones its static cascade is read from. The capture limits
     * such a sheet to a device by attribute, so no condition states it.
     *
     * Entries have the shape of {@see mediaConditionedBoxDeclarations()}, with
     * no conditions for a rule that holds at every width of the device.
     *
     * @return array<string, list<array{conditions: list<string>, property: string, value: string, customProperties: array<string, string>}>> Device to entries.
     */
    public function deviceBoxDeclarations(DOMElement $element, string $property): array
    {
        $devices = $this->session->authorStyleAnalysis()->captureDevices();
        if ( array() === $devices ) {
            return array();
        }
        $state = $this->session->sourceStyleResolutionState();
        $reading = $state->deviceCopies()->devicesReading($element);
        $resting = $this->boxDeclarationsByCondition($element, $state->matchingRules($element, 'image-shape'), array( $property ), true);
        $differing = array();
        foreach ( array_diff($state->deviceCopies()->showing($element, $devices), $reading) as $device ) {
            $entries = $this->boxDeclarationsByCondition($element, $state->matchingRulesOnDevice($element, 'image-shape', $device), array( $property ), true);
            if ( $entries !== $resting && array() !== $entries ) {
                $differing[$device] = $entries;
            }
        }

        return $differing;
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @param list<string> $properties
     * @param bool $unconditioned Whether rules without a media query count too.
     * @return list<array{conditions: list<string>, property: string, value: string, customProperties: array<string, string>}>
     */
    private function boxDeclarationsByCondition(DOMElement $element, array $rules, array $properties, bool $unconditioned): array
    {
        $wanted = array_fill_keys($properties, true);
        $groups = array();
        foreach ( $rules as $rule ) {
            $property = (string) ($rule['property'] ?? '');
            $conditions = ArrayField::array($rule, 'conditions');
            if ( ! isset($wanted[$property]) || ( array() === $conditions && ! $unconditioned ) ) {
                continue;
            }
            $media = array();
            $hasMedia = false;
            foreach ( $conditions as $condition ) {
                $condition = trim((string) $condition);
                if ( preg_match('/^@layer\b/i', $condition) ) {
                    continue;
                }
                if ( preg_match('/^@media\b/i', $condition) ) {
                    $hasMedia = true;
                } elseif ( ! self::conditionResolvesStatically($condition) ) {
                    // Container queries and unknown @supports terms depend on
                    // context the carrier cannot restate.
                    continue 2;
                }
                $media[] = $condition;
            }
            if ( ! $hasMedia && ! $unconditioned ) {
                continue;
            }
            $key = implode("\n", $media);
            $groups[$key]['conditions'] = $media;
            $groups[$key]['raw'] = $conditions;
            $groups[$key]['facts'] ??= array();
            CssCascade::apply($groups[$key]['facts'], $property, array(
                'value' => (string) $rule['value'],
                'important' => CssValueInspector::isImportant((string) $rule['value']),
                'specificity' => $this->cascade->specificity((string) $rule['selector']),
                'order' => (int) $rule['order'],
                'inline' => false,
                'layer' => $rule['layer'] ?? null,
            ));
        }
        if ( array() === $groups ) {
            return array();
        }

        $entries = array();
        foreach ( $groups as $group ) {
            foreach ( $group['facts'] ?? array() as $property => $winner ) {
                $value = trim((string) $winner['value']);
                if ( '' === $value || preg_match('~[{}<>;]|/\*~', $value) ) {
                    continue;
                }
                $entries[] = array(
                    'conditions' => $group['conditions'],
                    'property' => (string) $property,
                    'value' => $value,
                    'customProperties' => $this->conditionedCustomProperties($value, $element, $group['raw']),
                    'cascade' => $winner,
                );
            }
        }
        usort($entries, static fn (array $a, array $b): int => CssCascade::wins($a['cascade'], $b['cascade']) ? (CssCascade::wins($b['cascade'], $a['cascade']) ? 0 : 1) : -1);

        return array_map(static function (array $entry): array {
            unset($entry['cascade']);
            return $entry;
        }, $entries);
    }

    /**
     * Media stacks that can change an element's box, including inherited
     * custom properties on wrappers which native lowering may discard.
     *
     * @return list<list<string>>
     */
    public function inheritedBoxMediaConditions(DOMElement $element): array
    {
        $stacks = array();
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            foreach ($this->session->sourceStyleResolutionState()->matchingRules($node, 'conditional') as $rule) {
                $conditions = $rule['conditions'] ?? array();
                if (!preg_grep('/^@media\\b/i', $conditions)) continue;
                $stacks[implode("\n", $conditions)] = $conditions;
            }
        }
        return array_values($stacks);
    }

    /**
     * Resolve a source box under one author condition stack, keeping variable
     * substitution in the source scope rather than the replacement's scope.
     *
     * @param list<string> $conditions
     * @return array<string,string>
     */
    public function conditionedBoxPresentation(DOMElement $element, array $conditions): array
    {
        $declarations = SourceDeclarations::parse(($this->specificityResolvedPresentationStyle)($element));
        foreach ($this->mediaConditionedBoxDeclarations($element, array('width', 'height', 'display')) as $entry) {
            if ($entry['conditions'] === $conditions) $declarations[$entry['property']] = $entry['value'];
        }
        foreach ($declarations as $property => $value) {
            $declarations[$property] = $this->customProperties->expand($value, $this->conditionedCustomProperties($value, $element, $conditions));
        }
        return $declarations;
    }

    /**
     * Custom properties a value reads, defined on the element or an ancestor
     * by a rule under exactly these conditions, nearest definition first.
     *
     * @param list<string> $conditions
     * @return array<string, string>
     */
    public function conditionedCustomProperties(string $value, DOMElement $element, array $conditions): array
    {
        if ( ! str_contains($value, 'var(') || ! preg_match_all('/var\(\s*(--[A-Za-z0-9_-]+)/', $value, $matches) ) {
            return array();
        }
        $pending = array_fill_keys(array_unique($matches[1]), true);
        $carried = array();
        // A property no rule under these conditions defines falls back to the
        // resting cascade only, never to a value another viewport defines.
        $static = $this->cascade->customProperties($element, true);
        $visited = array();
        // Resolve dependencies through the same source scope, with a bound
        // that also terminates cyclic custom-property references.
        for ( $depth = 0; $depth < 32 && array() !== $pending; ++$depth ) {
            $name = (string) array_key_first($pending);
            unset($pending[$name]);
            if (isset($visited[$name])) continue;
            $visited[$name] = true;
            $declared = '';
            for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null ) {
                $facts = array();
                foreach ( $this->session->sourceStyleResolutionState()->matchingRules($node, 'conditional') as $order => $rule ) {
                    $value = trim((string) ($rule['cascadedDeclarations'][$name] ?? ''));
                    if ( ($rule['conditions'] ?? array()) === $conditions && '' !== $value ) {
                        CssCascade::apply($facts, $name, array(
                            'value' => $value, 'important' => CssValueInspector::isImportant($value),
                            'specificity' => $this->cascade->specificity((string) $rule['selector']),
                            'order' => (int) ($rule['cascadeOrder'] ?? $order),
                            'inline' => false, 'layer' => $rule['layerRank'] ?? null,
                        ));
                    }
                }
                $inline = trim((string) (SourceDeclarations::inline($node)[$name] ?? ''));
                if ('' !== $inline) CssCascade::apply($facts, $name, array('value' => $inline, 'important' => CssValueInspector::isImportant($inline), 'specificity' => array(0, 0, 0), 'order' => PHP_INT_MAX, 'inline' => true, 'layer' => null));
                if (isset($facts[$name])) { $declared = $facts[$name]['value']; break; }
            }
            if ('' === $declared) $declared = trim((string) ($static[$name] ?? ''));
            if ('' !== $declared && !preg_match('~[{}<>;]|/\*~', $declared)) {
                $carried[$name] = $declared;
                if (preg_match_all('/var\(\s*(--[A-Za-z0-9_-]+)/', $declared, $references)) {
                    foreach ($references[1] as $reference) if (!isset($visited[$reference])) $pending[$reference] = true;
                }
            }
        }

        return $carried;
    }

    /**
     * Whether one at-rule condition holds identically for every reader.
     *
     * `@layer` only orders the cascade, so a layered rule is always resting.
     * An `@supports` condition the allowlist knows to be true is resting too —
     * the browser takes that branch unconditionally. An unknown `@supports`
     * term, or any `@media` query, stays conditional.
     */
    public static function conditionResolvesStatically(string $condition): bool
    {
        $condition = trim($condition);
        if (1 === preg_match('/^@layer\b/i', $condition)) {
            return true;
        }
        // A media query made only of media types (`screen`, `all`,
        // `only screen`; also what `<link media="screen">` wraps a sheet in)
        // tests no viewport feature, so it holds at every screen width.
        if (1 === preg_match('/^@media\s+([^(]*)$/i', $condition, $media)) {
            return CssCascade::mediaConditionApplies($media[1], StyleResolver::DESKTOP_REFERENCE_WIDTH);
        }

        return 1 === preg_match('/^@supports\b/i', $condition)
            && CssCascade::supportsConditionApplies((string) preg_replace('/^@supports\s*/i', '', $condition));
    }

    /** @param list<string> $conditions */
    public function conditionsApplyAtReferenceViewport(array $conditions): bool
    {
        return $this->cascade->conditionsApplyAtViewport($conditions, StyleResolver::DESKTOP_REFERENCE_WIDTH);
    }
}
