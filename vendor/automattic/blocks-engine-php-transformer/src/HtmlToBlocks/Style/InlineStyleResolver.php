<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\CssUrlRewriter;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;

/**
 * Source inline styles: inline geometry and positioning carriers, inline
 * display against the author layout, inline declarations an author rule
 * overrides, and the inline custom properties something still reads.
 *
 * StyleResolver composes this class. The cascade and declaration lookups it
 * shares with StyleResolver are explicit constructor closures.
 */
final class InlineStyleResolver
{
    private ?string $keyframeCustomPropertiesCss = null;

    /** @var array<string, true> */
    private array $keyframeCustomProperties = array();

    /**
     * @param Closure(): InlineGeometry $inlineGeometry
     * @param Closure(): StyleAttributeMapper $styleAttributeMapper
     * @param Closure(array<string, mixed>): array<string, mixed> $stylesheetCascadeFact
     * @param Closure(DOMElement, string): list<array{value:string,queries:list<string>,layer:string|null,layerRank:int|null,important:bool,order:int,specificity:array<int,int>}> $declarationSequence
     * @param Closure(DOMElement): string $geometryStructuralPath
     * @param Closure(DOMElement): string $defaultTagDisplay
     * @param Closure(DOMElement): array<string, string> $structuralPresentationDeclarations
     * @param Closure(DOMElement, array<int, string>): array<string, array<int, string>> $authorDeclaredPropertyValues
     * @param Closure(array<string|int, string>): array<string, true> $customPropertiesReferencedByValues
     * @param Closure(DOMElement, array<int, string>, array<int, string>): array<string, mixed> $presentationAttributes
     */
    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolutionContext $context,
        private readonly CustomPropertyResolver $customProperties,
        private readonly Closure $inlineGeometry,
        private readonly Closure $styleAttributeMapper,
        private readonly Closure $stylesheetCascadeFact,
        private readonly Closure $declarationSequence,
        private readonly Closure $geometryStructuralPath,
        private readonly Closure $defaultTagDisplay,
        private readonly Closure $structuralPresentationDeclarations,
        private readonly Closure $authorDeclaredPropertyValues,
        private readonly Closure $customPropertiesReferencedByValues,
        private readonly Closure $presentationAttributes
    ) {
    }

    /**
     * Properties carried when NO author rule declares them at all.
     *
     * Deliberately NOT general. Decorative paint is safe to preserve without
     * layout or animation side effects. Color declarations also land here when
     * their custom properties cannot be proven compatible with Gutenberg color
     * support; carrying the authored CSS avoids activating destructive support
     * classes without discarding the source declaration. A general "carry every
     * leftover inline declaration" rule would also carry `animation`, `filter`
     * and `counter-reset`, which have side effects. Conflicting declarations do
     * not need to be on this list — a conflict is self-evidence that the author
     * rule would otherwise reassert the opposite value.
     *
     * @return list<string>
     */
    private function inlineUnmatchedCarrierProperties(): array
    {
        return array(
            'box-shadow',
            'color',
            'background-color',
            'border-color',
            'border',
            'border-top',
            'border-right',
            'border-bottom',
            'border-left',
            'border-top-color',
            'border-right-color',
            'border-bottom-color',
            'border-left-color',
        );
    }

    /**
     * @return list<string>
     */
    public function inlineGeometryProperties(): array
    {
        return ($this->inlineGeometry)()->geometryProperties();
    }

    public function hasChildOwnedPositionedOffsets(DOMElement $element): bool
    {
        return ($this->inlineGeometry)()->hasChildOwnedPositionedOffsets($element);
    }

    /**
     * @param array<string, string> $inline
     */
    public function inlineOwnsResponsiveProperty(string $property, string $family, array $inline): bool
    {
        if (isset($inline[$property])) {
            return true;
        }

        return $property !== $family && isset($inline[$family]);
    }

    /**
     * Core supports cannot serialize arbitrary box dimensions. Keep only source
     * inline geometry in a generated stylesheet; class-owned declarations are
     * already retained by author stylesheet materialization.
     */
    public function inlineGeometryClassName(
        DOMElement $element,
        array $excludedProperties = array(),
        array $forcedProperties = array(),
        array $forcedDeclarations = array(),
        bool $carrierOwnsInlineGeometry = false,
        bool $buttonLinkShadow = false,
        bool $imageLeaf = false
    ): string {
        $carrier = ($this->inlineGeometry)()->className(
            $element,
            $excludedProperties,
            $forcedProperties,
            $forcedDeclarations,
            $carrierOwnsInlineGeometry,
            $imageLeaf,
            $buttonLinkShadow
        );

        return SourceDom::mergeClassNames(
            $carrier,
            $this->conditionalInlinePositioningClassName($element, $excludedProperties, $forcedProperties)
        );
    }

    /**
     * A media-owned containing block proves inline absolute placement only in
     * that condition. Keep those source conditions with the child's offsets;
     * never turn a reference-width observation into an unconditional layer.
     *
     * @param array<int, string> $excludedProperties
     * @param array<int, string> $forcedProperties
     */
    private function conditionalInlinePositioningClassName(DOMElement $element, array $excludedProperties, array $forcedProperties): string
    {
        if (array() === $this->session->sourceStyleResolutionState()->conditionalRules()) return '';
        $inline = SourceDeclarations::parse(SourceDom::attr($element, 'style'));
        if ('absolute' !== CssValueInspector::comparable((string) ($inline['position'] ?? ''))
            || in_array('position', array_merge($excludedProperties, $forcedProperties), true)
            || ($this->inlineGeometry)()->inlineDeclaresPositioning($element, $inline)
        ) return '';
        if (!CssValueInspector::isImportant((string) $inline['position'])) {
            foreach (($this->declarationSequence)($element, 'position') as $entry) {
                if ($entry['important'] && 'absolute' !== CssValueInspector::comparable($entry['value'])) return '';
            }
        }

        $placement = array();
        foreach (array('position', 'top', 'right', 'bottom', 'left', 'inset', 'z-index') as $property) {
            if (in_array($property, $excludedProperties, true)) continue;
            $value = CssValueInspector::carriableDeclarationValue((string) ($inline[$property] ?? ''));
            if ('' !== $value) $placement[$property] = $value;
        }
        $fact = $this->stylesheetCascadeFact;
        $positionedValues = array('relative', 'absolute', 'fixed', 'sticky');
        for ($parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            if (in_array(strtolower($parent->tagName), array('body', 'html'), true)) break;
            // Inline ancestor positioning already owns its cascade. Do not
            // infer a replacement winner from stylesheet conditions alone.
            if (isset(SourceDeclarations::parse(SourceDom::attr($parent, 'style'))['position'])) continue;
            $base = null;
            $conditional = array();
            foreach (($this->declarationSequence)($parent, 'position') as $entry) {
                if (array() === $entry['queries']) {
                    if (null === $base || CssCascade::wins($fact($entry), $fact($base))) $base = $entry;
                    continue;
                }
                $key = serialize($entry['queries']);
                if (!isset($conditional[$key]) || CssCascade::wins($fact($entry), $fact($conditional[$key]))) $conditional[$key] = $entry;
            }
            $conditional = array_values(array_filter($conditional, static fn (array $entry): bool => null === $base || CssCascade::wins($fact($entry), $fact($base))));
            $positioned = array_filter($conditional, static fn (array $entry): bool => in_array(CssValueInspector::comparable($entry['value']), $positionedValues, true));
            if (array() === $positioned) continue;
            // Same generated selector for every condition: replay cascade
            // losers first so overlapping conditions retain the source winner.
            usort($conditional, static function (array $left, array $right) use ($fact): int {
                $leftWins = CssCascade::wins($fact($left), $fact($right));
                $rightWins = CssCascade::wins($fact($right), $fact($left));
                return $leftWins === $rightWins ? $left['order'] <=> $right['order'] : ($leftWins ? 1 : -1);
            });
            $className = 'blocks-engine-conditional-inline-position-' . substr(hash('sha256', ($this->geometryStructuralPath)($element) . serialize($placement) . serialize($conditional)), 0, 12);
            $rules = array();
            foreach ($conditional as $entry) {
                $isPositioned = in_array(CssValueInspector::comparable($entry['value']), $positionedValues, true);
                $declarations = $isPositioned ? $placement : array('position' => 'static', 'inset' => 'auto');
                $body = array();
                foreach ($declarations as $property => $value) $body[] = $property . ':' . $value . ' !important';
                $rule = '.' . $className . '{' . implode(';', $body) . '}';
                foreach (array_reverse($entry['queries']) as $query) $rule = $query . '{' . $rule . '}';
                $rules[] = $rule;
            }
            $this->session->layoutGeometryState()->registerRule($className, implode("\n", $rules));
            return $className;
        }
        return '';
    }

    /**
     * A generated carrier class restating only the element's inline background
     * paint, for empty source containers kept as visual boundaries. '' when the
     * inline style paints no image.
     */
    public function emptyElementBackgroundCarrierClassName(DOMElement $element, bool $nativeBackgroundColor = false, bool $preserveCascade = false): string
    {
        return ($this->inlineGeometry)()->emptyElementBackgroundCarrierClassName($element, $nativeBackgroundColor, $preserveCascade);
    }

    /**
     * An inline display needs a carrier when materialized author CSS would
     * otherwise reassert a different layout mode on the transformed element, OR
     * when no author rule supplies `display` at all and the inline value differs
     * from the transformed tag's own default. Conditional variants count because
     * the inline declaration owns every viewport in the source document.
     *
     * The second case is not optional. A `.badge` reused for its paint declares
     * no `display`, so restoring its inline `position:static` without its inline
     * `display:inline-block` turns the pill into a flow-level block box at the
     * container's full content width, with a solid background and a 999px
     * radius — a worse regression than the overlap being fixed.
     *
     * This predicate governs the CARRIER only. It must not be used to choose a
     * priority tier: `cssOwnedFlexAttributes()` keys its forced-property branch
     * off the narrower `inlineDisplayConflictsWithAuthorLayout()`, because the
     * non-important tier is only sound for the CONFLICT case. Widening the tier
     * to the differs-from-tag-default population demotes a carrier from
     * `!important` to `:root .x` at (0,2,0), where any author selector with three
     * or more weighted tokens on the same element wins and the source's own
     * inline value stops rendering.
     *
     * @param array<string, string> $inlineDeclarations
     */
    public function inlineDisplayOverridesAuthorLayout(DOMElement $element, array $inlineDeclarations): bool
    {
        $inlineDisplay = $this->inlineDisplayValue($inlineDeclarations);
        if ( '' === $inlineDisplay ) {
            return false;
        }

        if ( $this->inlineDisplayConflictsWithAuthorLayout($element, $inlineDeclarations) ) {
            return true;
        }

        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') as $rule ) {
            if ( empty($rule['conditions']) && '' !== $this->authorDisplayValue($rule) ) {
                // An unconditional author rule supplies `display` and agrees with
                // the inline value, so the stylesheet carries it at every viewport.
                return false;
            }
        }

        return $inlineDisplay !== ($this->defaultTagDisplay)($element);
    }

    /**
     * Whether materialized author CSS would reassert a DIFFERENT layout mode on
     * the transformed element. This is the original, narrower question, and the
     * only one that may drive a priority-tier choice.
     *
     * @param array<string, string> $inlineDeclarations
     */
    public function inlineDisplayConflictsWithAuthorLayout(DOMElement $element, array $inlineDeclarations): bool
    {
        $inlineDisplay = $this->inlineDisplayValue($inlineDeclarations);
        if ( '' === $inlineDisplay ) {
            return false;
        }

        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') as $rule ) {
            $authorDisplay = $this->authorDisplayValue($rule);
            if ( '' !== $authorDisplay && $inlineDisplay !== $authorDisplay ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $inlineDeclarations */
    private function inlineDisplayValue(array $inlineDeclarations): string
    {
        return strtolower(trim((string) preg_replace(
            '/\s*!\s*important\s*$/i',
            '',
            (string) ($inlineDeclarations['display'] ?? '')
        )));
    }

    /** @param array<string, mixed> $rule */
    private function authorDisplayValue(array $rule): string
    {
        return strtolower(trim((string) preg_replace(
            '/\s*!\s*important\s*$/i',
            '',
            (string) ($rule['declarations']['display'] ?? '')
        )));
    }

    public function authorResolvedDisplayEstablishesFlexOrGrid(DOMElement $element): bool
    {
        $display = strtolower(trim((string) preg_replace(
            '/\s*!\s*important\s*$/i',
            '',
            (string) (($this->structuralPresentationDeclarations)($element)['display'] ?? '')
        )));

        return in_array($display, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true);
    }

    /**
     * Inline declarations which map to no block support and would otherwise be
     * dropped, in the two cases where dropping them changes the rendering:
     * a matching author rule declares the same property with a DIFFERENT value,
     * or no author rule declares it at all and it is on the narrow unmatched
     * allowlist.
     *
     * @param array<string, string> $inlineDeclarations
     * @param array<string, string> $carried already-selected geometry declarations
     * @param array<int, string> $excludedProperties
     * @return array<string, string>
     */
    public function inlineAuthorOverrideDeclarations(
        DOMElement $element,
        array $inlineDeclarations,
        array $carried,
        array $excludedProperties
    ): array {
        $candidates = ($this->styleAttributeMapper)()->map(
            $inlineDeclarations,
            fn (string $value): string => $this->customProperties->resolve($value, $element)
        )['leftover'] ?? array();
        if ( isset($inlineDeclarations['box-shadow']) ) {
            $candidates['box-shadow'] = $inlineDeclarations['box-shadow'];
        }
        foreach ( array_keys($candidates) as $property ) {
            if ( isset($carried[ $property ])
                || in_array($property, $excludedProperties, true)
                || str_starts_with($property, '--')
                // `text-align` has its own inherited-value gate below; carrying
                // it here would bypass that gate.
                || 'text-align' === $property
            ) {
                unset($candidates[ $property ]);
            }
        }
        if ( array() === $candidates ) {
            return array();
        }

        $authorDeclared = ($this->authorDeclaredPropertyValues)($element, array_keys($candidates));
        $unmatchedCarrier = $this->inlineUnmatchedCarrierProperties();
        $overrides = array();
        foreach ( $candidates as $property => $rawValue ) {
            $value = CssValueInspector::carriableDeclarationValue($rawValue);
            if ( '' === $value ) {
                continue;
            }
            if ( ! isset($authorDeclared[ $property ]) ) {
                if ( in_array($property, $unmatchedCarrier, true) ) {
                    $overrides[ $property ] = $value;
                }
                continue;
            }
            if ( ! in_array(CssValueInspector::comparable($value), $authorDeclared[ $property ], true) ) {
                $overrides[ $property ] = $value;
            }
        }

        return $overrides;
    }

    /**
     * Drop inline declarations an unconditional author `!important` rule
     * overrides on this element. They never render, so reading them as the
     * element's authored presentation (block attributes, geometry carriers)
     * would project a value the source never showed.
     *
     * Applies to every styled descendant of $root, collected up front so the
     * style rewrites never disturb the iteration. Preparation already read some
     * elements' presentation, so those results are forgotten.
     */
    public function dropAuthorOverriddenInlineDeclarations(DOMElement $root): void
    {
        foreach ( iterator_to_array((new \DOMXPath($root->ownerDocument))->query('.//*[@style]', $root)) as $element ) {
            $this->dropAuthorOverriddenInlineDeclarationsOn($element);
        }
        $this->session->presentationResolutionCache()->clear();
    }

    private function dropAuthorOverriddenInlineDeclarationsOn(DOMElement $element): void
    {
        $inline = SourceDeclarations::verbatim(SourceDom::attr($element, 'style'));
        if ( array() === $inline ) {
            return;
        }
        $overridden = array();
        $captureOnly = $this->session->authorStyleAnalysis()->captureOnlySelectors();
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            // A capture's replay stylesheet forces its opened state; that is
            // no author rule, so the element's own inline value still stands.
            if ( isset($captureOnly[ trim((string) ( $rule['selector'] ?? '' )) ]) ) continue;
            foreach ( $rule['declarations'] as $property => $value ) {
                $property = strtolower((string) $property);
                // A rule repeating the inline value hides nothing. It may sit in
                // a sheet only one captured device loads, where the inline value
                // is all the other devices have.
                if ( CssValueInspector::isImportant((string) $value)
                    && CssValueInspector::comparable((string) $value) !== CssValueInspector::declared($inline, $property) ) {
                    $overridden[ $property ] = true;
                }
            }
        }
        $overridden += $this->unpaintedInlineBorderWidths($element, $inline);
        $kept = array();
        foreach ( $inline as $property => $value ) {
            if ( ! isset($overridden[ $property ]) || CssValueInspector::isImportant((string) $value) ) {
                $kept[] = $property . ': ' . $value;
            }
        }
        if ( count($kept) !== count($inline) ) {
            $element->setAttribute('style', array() === $kept ? '' : implode(';', $kept) . ';');
        }
    }

    /**
     * Inline border widths on an element no declaration ever gives a border
     * style. CSS starts at `none`, so they draw nothing, but WordPress core
     * makes every element with an inline `border-width` solid.
     *
     * @param array<string, string> $inline
     * @return array<string, true>
     */
    private function unpaintedInlineBorderWidths(DOMElement $element, array $inline): array
    {
        $widths = array_filter(
            array_keys($inline),
            static fn (string $property): bool => 1 === preg_match('/^border(?:-[a-z]+)*-width$/', $property)
        );
        // The browser itself draws a border on these.
        if ( array() === $widths
            || in_array(strtolower($element->tagName), array( 'button', 'fieldset', 'hr', 'iframe', 'input', 'select', 'textarea' ), true) ) {
            return array();
        }

        $sources = array( $inline );
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') as $rule ) {
            $sources[] = $rule['declarations'];
        }
        foreach ( $sources as $declarations ) {
            foreach ( $declarations as $property => $value ) {
                if ( str_starts_with(strtolower((string) $property), 'border')
                    && 1 === preg_match('/\b(?:solid|dotted|dashed|double|groove|ridge|inset|outset|inherit)\b|var\(/i', (string) $value)
                    && 1 !== preg_match('/-(?:width|color|radius)$/i', (string) $property) ) {
                    return array();
                }
            }
        }

        return array_fill_keys($widths, true);
    }

    public function inlineGeometryStyle(DOMElement $element, array $excludedProperties = array(), array $forcedProperties = array()): string
    {
        $declarations = SourceDeclarations::inline($element);
        $style = array();
        $geometryValues = array();
        $geometry = ($this->inlineGeometry)();
        $properties = $geometry->geometryProperties();
        if ( $geometry->isNamedFragmentTarget($element) ) {
            $properties = array_merge($properties, $geometry->namedFragmentTargetProperties());
        }
        $properties = array_merge($properties, $geometry->positioningPropertiesFor($element, $declarations));
        foreach (array_values(array_unique(array_merge($properties, $forcedProperties))) as $property) {
            if (in_array($property, $excludedProperties, true)) {
                continue;
            }
            $value = trim((string) ($declarations[$property] ?? ''));
            $geometryValues[] = $value;
            if (1 === preg_match('/\s*!important\s*$/i', $value)) {
                $style[] = $property . ':' . $value;
            }
        }

        return implode(';', $style);
    }

    /**
     * The custom properties an element's inline style defines that something
     * still reads: an author rule matching it or a descendant, a descendant's
     * own inline declaration, or one of `$carriedValues`. A carrier that
     * replaces the element's inline style must keep these, or every reader
     * falls back to its default.
     *
     * @param array<int|string, string> $carriedValues
     * @return array<string, string>
     */
    public function consumedInlineCustomProperties(DOMElement $element, array $carriedValues = array()): array
    {
        return $this->inlineCustomPropertyDeclarations($element, SourceDeclarations::inline($element), array_values($carriedValues));
    }

    /**
     * A generated carrier class restating the inline custom properties this
     * element declares and something still reads: an author rule matching it
     * or a descendant, a descendant's own inline declaration, or one of the
     * values the caller carries. '' when nothing reads one.
     *
     * A carrier that rebuilds an element without its inline style must define
     * these again in the element's own cascade scope, or every surviving
     * `var()` reader resolves to its initial value. core/image with a link is
     * such a carrier: the source anchor is rebuilt from the block's link
     * attributes alone (`linkClass`), so the class rides the rebuilt anchor
     * and the reader rules the author stylesheet keeps still match it. The
     * declarations sit at the important tier, like the inline geometry
     * carrier's, because the inline declarations they restate outrank any
     * authored normal rule whatever its specificity.
     *
     * @param array<int|string, string> $carriedValues
     */
    public function inlineCustomPropertyCarrierClassName(DOMElement $element, array $carriedValues = array()): string
    {
        $declarations = array();
        foreach ( $this->consumedInlineCustomProperties($element, $carriedValues) as $name => $value ) {
            if ( '' !== $value && ! preg_match('/[{}<>;]/', $value) ) {
                $declarations[] = $name . ':' . $value;
            }
        }
        if ( array() === $declarations ) {
            return '';
        }

        $className = $this->session->layoutGeometryState()->allocateCarrier(
            ($this->geometryStructuralPath)($element) . "\ninline-custom-properties\n" . implode(';', $declarations)
        );
        $this->session->layoutGeometryState()->registerRule(
            $className,
            '.' . $className . '{' . implode(' !important;', $declarations) . ' !important}'
        );

        return $className;
    }

    /**
     * @param array<string, string> $declarations
     * @param array<int, string> $geometryValues
     * @return array<string, string>
     */
    public function inlineCustomPropertyDeclarations(DOMElement $element, array $declarations, array $geometryValues): array
    {
        $required = $this->inlineCustomPropertiesRequired(
            $declarations,
            $this->inlineCustomPropertiesConsumedByStyles($element, $declarations) + ($this->customPropertiesReferencedByValues)($geometryValues)
        );
        // Most callers case-fold declaration keys for matching, but custom
        // property names are case-sensitive: `--headerBg` and `--headerbg` are
        // different properties, so the carrier must declare the name the
        // author wrote or every `var(--headerBg)` reader falls back to its
        // :root default. A key that already is an authored name stays as is.
        $authoredNames = array();
        foreach (CssValueSplitter::splitTopLevel(SourceDom::attr($element, 'style'), array(';')) as $declaration) {
            $name = trim(explode(':', $declaration, 2)[0]);
            if (str_starts_with($name, '--')) {
                $authoredNames[$name] = $name;
                $authoredNames[strtolower($name)] ??= $name;
            }
        }
        // Keyframes are not ordinary selector consumers. Preserve their
        // variables and entrance motion parameters (including on folded text
        // children), not unrelated capture layout variables.
        if ($element->hasAttribute(CaptureEvidence::VIEWPORT_ENTRANCE)) {
            $entrance = json_decode($element->getAttribute(CaptureEvidence::VIEWPORT_ENTRANCE), true);
            if (is_array($entrance) && array_key_exists('customProperties', $entrance)) {
                $named = array();
                foreach (is_array($entrance['customProperties']) ? $entrance['customProperties'] : array() as $property) {
                    if (is_string($property) && str_starts_with($property, '--')) $named[$property] = true;
                }
                foreach ($declarations as $property => $value) {
                    if (isset($named[$authoredNames[$property] ?? $property])) $required[$property] = true;
                }
            } else {
                foreach ($declarations as $property => $value) {
                    if (preg_match('/^--motion-/i', $property)) $required[$property] = true;
                }
            }
            $required = $this->inlineCustomPropertiesRequired(
                $declarations,
                $required + $this->keyframeCustomProperties($this->session->authorStyleAnalysis()->combinedCss())
            );
        }
        $customProperties = array();
        foreach ($declarations as $property => $value) {
            if (str_starts_with($property, '--') && isset($required[$property])) {
                $customProperties[$authoredNames[$property] ?? $property] = CssUrlRewriter::rewrite($value, fn (string $url): string => $this->context->resolvedAssetImageUrl($url));
            }
        }
        ksort($customProperties, SORT_STRING);

        return $customProperties;
    }

    /**
     * Custom properties the page's keyframes read. Every entrance element on
     * a page asks the same question of the same stylesheet, so the answer is
     * kept for as long as the combined CSS is unchanged.
     *
     * @return array<string, true>
     */
    private function keyframeCustomProperties(string $css): array
    {
        if ($css !== $this->keyframeCustomPropertiesCss) {
            $readers = array();
            (new \Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer())->visitKeyframeRules(
                $css,
                static function (string $name, string $body) use (&$readers): void { $readers[] = $body; }
            );
            $this->keyframeCustomPropertiesCss = $css;
            $this->keyframeCustomProperties = ($this->customPropertiesReferencedByValues)($readers);
        }

        return $this->keyframeCustomProperties;
    }

    /**
     * @param array<string, string> $declarations
     * @return array<string, true>
     */
    private function inlineCustomPropertiesConsumedByStyles(DOMElement $element, array $declarations): array
    {
        $declared = array_fill_keys(array_filter(array_keys($declarations), static fn (string $property): bool => str_starts_with($property, '--')), true);
        if (array() === $declared) {
            return array();
        }

        $consumed = array();
        $inspect = function (DOMElement $target) use (&$consumed, $declared, $element): void {
            // A descendant's inline declarations ride on its own carrier and
            // read the definitions this element provides through inheritance.
            if ($target !== $element) {
                $consumed += array_intersect_key(($this->customPropertiesReferencedByValues)(array(SourceDom::attr($target, 'style'))), $declared);
            }
            foreach ( $this->session->sourceStyleResolutionState()->matchingRules($target, 'static-conditional-pseudo-readers') as $rule ) {
                // Read the rule's UNFILTERED `var()` references. `declarations`
                // is the `safeVisualDeclarations()` classification allow-list,
                // which omits `opacity`, `transform`, `filter` and friends — a
                // reference from one of those was invisible here, so the inline
                // definition an ancestor declared was judged unused and dropped,
                // leaving the reader invalid at computed-value time.
                $consumed += array_intersect_key(array_fill_keys($rule['customPropertyReferences'] ?? array(), true), $declared);
            }
            // Interaction-state readers (`:hover`, `:focus-within`, and the
            // `:has(:hover)` family) match their resting selector here: the
            // browser applies them live, so the definition must survive.
            foreach ( $this->session->sourceStyleResolutionState()->matchingRules($target, 'state-custom-property-readers') as $rule ) {
                $consumed += array_intersect_key(array_fill_keys($rule['customPropertyReferences'] ?? array(), true), $declared);
            }
        };
        $inspect($element);
        if (count($consumed) < count($declared)) {
            foreach ($element->getElementsByTagName('*') as $descendant) {
                $inspect($descendant);
                if (count($consumed) === count($declared)) {
                    break;
                }
            }
        }

        return $consumed;
    }

    /**
     * @param array<string, string> $declarations
     * @param array<string, true> $required
     * @return array<string, true>
     */
    private function inlineCustomPropertiesRequired(array $declarations, array $required): array
    {
        $pending = array_keys($required);
        while (array() !== $pending) {
            $property = array_pop($pending);
            if (! isset($declarations[$property])) {
                continue;
            }
            foreach (array_keys(($this->customPropertiesReferencedByValues)(array($declarations[$property]))) as $dependency) {
                if (! isset($required[$dependency])) {
                    $required[$dependency] = true;
                    $pending[] = $dependency;
                }
            }
        }

        return $required;
    }

    /**
     * An inline `all` reset is the author's explicit opt-out of every
     * class-owned recipe on this element. The reset itself cannot ride to the
     * block, so the source classes must not either: the materialized author
     * stylesheet would reassert the very declarations the reset removed.
     */
    public function inlineStyleDeclaresAllReset(DOMElement $element): bool
    {
        return SourceDeclarations::isAllReset((string) (SourceDeclarations::inline($element)['all'] ?? ''));
    }

    /** An element's own inline transform is authored placement, such as a carousel slide's track offset. */
    public function hasInlinePlacementTransform(DOMElement $element): bool
    {
        $transform = CssValueInspector::declared(SourceDeclarations::inline($element), 'transform');

        return '' !== $transform && 'none' !== $transform;
    }

    /** @return array<string, mixed> */
    public function positionedInlineCarrierAttributes(DOMElement $element): array
    {
        return ($this->presentationAttributes)($element, array(), array(
            'position', 'z-index', 'inset', 'inset-block', 'inset-inline',
            'inset-block-start', 'inset-block-end', 'inset-inline-start',
            'inset-inline-end', 'top', 'right', 'bottom', 'left',
        ));
    }
}
