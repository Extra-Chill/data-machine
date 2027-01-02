<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Closure;

/** Classifies author stylesheet rules into source cascade streams. */
final class StylesheetRuleAnalyzer
{
    /**
     * @param Closure(): ImageBoxResolver $imageBox
     * @param Closure(): MediaTextPresentationResolver $mediaTextPresentation
     * @param Closure(array<string, string>): array<string, true> $customPropertiesReferencedByValues
     */
    public function __construct(
        private readonly StyleResolutionContext $context,
        private readonly SourceCascade $cascade,
        private readonly Closure $imageBox,
        private readonly Closure $mediaTextPresentation,
        private readonly Closure $customPropertiesReferencedByValues
    ) {}

    /** Build every immutable source-style rule stream in one stylesheet traversal. */
    public function stylesheetAnalysis(string $css): array
    {
        $analysis = array(
            'static' => array(),
            'conditional' => array(),
            'navigation_state' => array(),
            'reveal_state' => array(),
            'image_shape' => array(),
            'pseudo' => array(),
            'cascaded_values' => array(),
            'state_custom_property_readers' => array(),
        );
        $imageOrder = 0;
        $cascadeOrder = 0;
        $layers = array();
        if (preg_match_all('/@layer\s+([a-z0-9_-]+(?:\.[a-z0-9_-]+)?(?:\s*,\s*[a-z0-9_-]+(?:\.[a-z0-9_-]+)?)*)\s*;/i', $css, $layerStatements)) {
            foreach ($layerStatements[1] as $statement) foreach (explode(',', $statement) as $name) $layers[strtolower(trim($name))] ??= count($layers);
        }
        (new CssStylesheetTransformer())->visitStyleRules(
            $css,
            function (string $prelude, string $body, array $conditions) use (&$analysis, &$imageOrder, &$cascadeOrder, &$layers): void {
                $this->analyzeStyleRule($prelude, $body, $conditions, $analysis, $imageOrder, $cascadeOrder, $layers);
            }
        );

        $analysis['layer_names'] = array_keys($layers);
        return $analysis;
    }

    /**
     * @param array<int, array<string, mixed>> $analysis
     * @param list<string> $conditions
     * @param array<string, int> $layers
     */
    private function analyzeStyleRule(string $prelude, string $body, array $conditions, array &$analysis, int &$imageOrder, int &$cascadeOrder, array &$layers): void
    {
        $transformer = new CssStylesheetTransformer();
        $parts = str_contains($body, '{') ? $transformer->splitStyleRuleBody($body) : array();
        $nests = false;
        foreach ($parts as $part) {
            if (isset($part['prelude']) && $transformer->nestsStyleRules((string) $part['prelude'])) {
                $nests = true;
                break;
            }
        }
        if (!$nests) {
            $this->recordStyleRuleDeclarations($prelude, $body, $conditions, $analysis, $imageOrder, $cascadeOrder, $layers);
            return;
        }
        foreach ($parts as $part) {
            if (isset($part['declarations'])) {
                if ('' !== trim($part['declarations'])) {
                    $this->recordStyleRuleDeclarations($prelude, $part['declarations'], $conditions, $analysis, $imageOrder, $cascadeOrder, $layers);
                }
                continue;
            }
            if (!$transformer->nestsStyleRules((string) $part['prelude'])) {
                continue;
            }
            $nested = $conditions;
            $nested[] = trim((string) $part['prelude']);
            $this->analyzeStyleRule($prelude, (string) $part['body'], $nested, $analysis, $imageOrder, $cascadeOrder, $layers);
        }
    }

    /**
     * Record one (possibly condition-scoped) style rule into the analysis
     * streams.
     *
     * @param array<int, array<string, mixed>> $analysis
     * @param list<string> $conditions
     * @param array<string, int> $layers
     */
    private function recordStyleRuleDeclarations(string $prelude, string $body, array $conditions, array &$analysis, int &$imageOrder, int &$cascadeOrder, array &$layers): void
    {
        $rawDeclarations = SourceDeclarations::parse($body);
        $declarations = $this->safeVisualDeclarations($rawDeclarations);
        // A materialized SVG asset is an isolated document: it cannot
        // inherit `fill`/`stroke`/`color` (or the custom properties they
        // reference) from the host stylesheet the way the inline source
        // could. This unfiltered stream — kept separate from the finite
        // `safeVisualDeclarations()` allow-list used for classification —
        // lets paint materialization resolve the same cascade a browser
        // would, including id/class-scoped custom-property indirection.
        $cascadedValueDeclarations = SourceCascade::relevantDeclarations($rawDeclarations);
        // Which custom properties this rule READS, taken from the same
        // unfiltered stream. Consumption is not confined to the
        // classification allow-list — `opacity`, `transform`, `filter`
        // and `transition` all read `var()` — and an inline definition
        // an ancestor declares is only carried when the engine can see
        // a reader for it. Names only: this rides every rule record.
        $customPropertyReferences = array_keys(($this->customPropertiesReferencedByValues)($rawDeclarations));
        // cssDeclarations() expands every `font` shorthand it can; one left
        // whole is a pending substitution (`font: var(--type)`) or a system
        // font. It still resets the family and size the element inherits,
        // so its readers need it although no classified longhand carries it.
        $pendingFont = array();
        if ( isset($rawDeclarations['font']) ) {
            $order = array_flip(array_keys($rawDeclarations));
            $pendingFont['pendingFont'] = (string) $rawDeclarations['font'];
            $pendingFont['pendingFontFollowingProperties'] = array_slice(array_keys($rawDeclarations), $order['font'] + 1);
        }
        // Image leaf classification needs source alignment, but adding it to
        // safeVisualDeclarations would change unrelated box/style ownership.
        $readingCustomProperties = static fn (array $rule): array => (array() === $customPropertyReferences
            ? $rule
            : $rule + array( 'customPropertyReferences' => $customPropertyReferences )) + $pendingFont
                + array('sourceSpacingDeclarations' => array_filter($rawDeclarations, static fn(string $property): bool => 'all' === $property || 1 === preg_match('/^(margin|padding)(-|$)/', $property), ARRAY_FILTER_USE_KEY))
                + (isset($rawDeclarations['vertical-align']) ? array('sourceVerticalAlign' => $rawDeclarations['vertical-align']) : array());
        $mediaTextDeclarations = array() === $conditions
            ? array_values(array_filter(
                ($this->mediaTextPresentation)()->mediaTextInlineDeclarationEntries($body),
                static fn (array $entry): bool => in_array($entry['property'], array(
                    'align-items',
                    'direction',
                    'display',
                    'flex',
                    'flex-basis',
                    'flex-direction',
                    'flex-flow',
                    'flex-grow',
                    'float',
                    'grid-template-columns',
                    'gap',
                    'column-gap',
                    'justify-content',
                    'min-width',
                    'max-width',
                    'perspective',
                    'transform',
                    'filter',
                    'box-shadow',
                    'background',
                    'background-color',
                    'background-image',
                    'order',
                    'width',
                ), true)
            ))
            : array();
        $imageEntries = ($this->imageBox)()->imageShapeDeclarationEntries($body);
        $layer = null;
        foreach ($conditions as $condition) if (preg_match('/^@layer\s+([a-z0-9_-]+(?:\.[a-z0-9_-]+)*)\b/i', trim($condition), $match)) {
            $name = strtolower($match[1]);
            $layers[$name] ??= count($layers);
            $layer = $name;
        }
        // A rule is static when every condition wrapping it resolves the
        // same way for every reader. `@layer` always does. So does an
        // `@supports` condition the engine knows to be true: the browser
        // rendering the output will take that branch unconditionally, so
        // the resting cascade has to see it too.
        //
        // Tailwind v4 writes each opacity-modified colour as an opaque
        // fallback plus the real translucent value behind
        // `@supports (color: color-mix(...))`. Leaving that branch out of
        // the resting rules resolved every such colour to the fallback
        // the framework only emits for browsers without the feature.
        //
        // `@media` stays conditional: it depends on the viewport, which
        // is exactly what the conditional stream exists to model.
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? explode(',', $prelude) as $selector) {
            $selector = trim($selector);
            if ('' === $selector || str_starts_with($selector, '@')) {
                continue;
            }
            $lifted = ColorSchemeVariant::liftSelector($selector);
            $selector = trim($lifted['prelude']);
            $selectorConditions = $conditions;
            if (null !== $lifted['scheme']) {
                $selectorConditions[] = '@media (prefers-color-scheme: ' . $lifted['scheme'] . ')';
            }
            $selectorIsStaticLayerRule = array() !== $selectorConditions
                && array_reduce($selectorConditions, fn (bool $static, string $condition): bool => $static && ConditionalStyleResolver::conditionResolvesStatically($condition), true);
            $supportedRestingSelector = ! StyleResolver::selectorCarriesPseudoState($selector) && $this->isSupportedCssSelector($selector);
            // A print or speech rule never draws a screen box, so its values are
            // no viewport variant. Only the custom properties it reads count.
            $paintsScreen = MediaCondition::allTargetScreen($selectorConditions);
            if ($supportedRestingSelector && (array() === $selectorConditions || $selectorIsStaticLayerRule) && (array() !== $declarations || array() !== $mediaTextDeclarations || array() !== $customPropertyReferences || isset($rawDeclarations['vertical-align']))) {
                $staticRule = $readingCustomProperties(array(
                    'selector' => $selector,
                    'declarations' => $declarations,
                    'mediaTextDeclarations' => $mediaTextDeclarations,
                    'mediaTextSpecificity' => $this->cascade->specificity($selector),
                    'layer' => $layer,
                    'layerRank' => null === $layer ? null : ($layers[$layer] ?? null),
                ));
                $staticRule['cascadeOrder'] = $cascadeOrder++;
                $analysis['static'][] = $staticRule;
            }
            if (! StyleResolver::selectorCarriesPseudoState($selector) && array() !== $selectorConditions && ! $selectorIsStaticLayerRule && (array() !== $declarations || array() !== $cascadedValueDeclarations || array() !== $customPropertyReferences || isset($rawDeclarations['vertical-align']))) {
                $conditionalRule = $readingCustomProperties(array(
                    'selector' => $selector,
                    'declarations' => $paintsScreen ? $declarations : array(),
                    'cascadedDeclarations' => $paintsScreen ? $cascadedValueDeclarations : array(),
                    'conditions' => $selectorConditions,
                    'layer' => $layer,
                    'layerRank' => null === $layer ? null : ($layers[$layer] ?? null),
                ));
                $conditionalRule['cascadeOrder'] = $cascadeOrder++;
                $analysis['conditional'][] = $conditionalRule;
            }
            if ($supportedRestingSelector && $paintsScreen) {
                foreach ($imageEntries as $entry) {
                    $analysis['image_shape'][] = array(
                        'selector' => $selector,
                        'property' => $entry['property'],
                        'value' => $entry['value'],
                        'conditions' => $selectorConditions,
                        'order' => $imageOrder++,
                        'layer' => $layer,
                    );
                }
            }
            if ($supportedRestingSelector && (array() === $selectorConditions || $selectorIsStaticLayerRule) && array() !== $cascadedValueDeclarations) {
                $analysis['cascaded_values'][] = array('selector' => $selector, 'declarations' => $cascadedValueDeclarations);
            }
            // A `content`-only pseudo-element rule draws generated
            // content while declaring no classified property, so it is
            // collected before the empty-declaration guard below.
            if (preg_match('/::?(before|after)\b/i', $selector, $pseudoMatch)) {
                $baseSelector = trim((string) preg_replace('/::?(?:before|after)\b/i', '', $selector));
                if ('' !== $baseSelector && ! StyleResolver::selectorCarriesPseudoState($baseSelector) && (array() !== $declarations || isset($rawDeclarations['content']))) {
                    $pseudoDeclarations = $declarations;
                    foreach (array('content', 'margin', 'margin-left', 'margin-right', 'opacity', 'mask', 'mask-image', '-webkit-mask', '-webkit-mask-image') as $property) {
                        if (isset($rawDeclarations[$property])) {
                            $pseudoDeclarations[$property] = $rawDeclarations[$property];
                        }
                    }
                    $analysis['pseudo'][] = $readingCustomProperties(array('selector' => $baseSelector, 'pseudo' => strtolower($pseudoMatch[1]), 'declarations' => $pseudoDeclarations, 'conditions' => $selectorConditions));
                }
            }
            // An interaction-state rule reads custom properties too: a
            // `:hover` / `:focus-within` / `:has(:hover)` selector that
            // paints `rgb(var(--x-rgb) / .8)` needs the inline `--x-rgb` an
            // ancestor declares, even though no resting reader matches. The
            // state is evaluated live by the browser, so the carrier must
            // keep the definition whichever branch is active at rest.
            if (array() !== $customPropertyReferences && StyleResolver::selectorCarriesPseudoState($selector) && ! preg_match('/::?(?:before|after)\b/i', $selector)) {
                $restingSelector = trim((string) preg_replace('/:(?:hover|focus-within|focus-visible|focus|active|visited)\b/i', '', $selector));
                if ('' !== $restingSelector && ! StyleResolver::selectorCarriesPseudoState($restingSelector) && $this->isSupportedCssSelector($restingSelector)) {
                    $analysis['state_custom_property_readers'][] = array('selector' => $restingSelector, 'customPropertyReferences' => $customPropertyReferences);
                }
            }
            $positiveOpacity = CssValueInspector::declared($rawDeclarations, 'opacity');
            if ($supportedRestingSelector && (array() === $selectorConditions || $selectorIsStaticLayerRule) && is_numeric($positiveOpacity) && 0.0 < (float) $positiveOpacity) {
                $analysis['reveal_state'][] = array('base_selector' => $selector, 'state' => '', 'state_subject_selector' => '', 'declarations' => array('opacity' => $rawDeclarations['opacity']));
            }
            if (array() === $declarations && ! isset($rawDeclarations['opacity']) && array() === array_filter(array_keys($rawDeclarations), static fn(string $name): bool => str_starts_with($name, '--'))) {
                continue;
            }
            $navigationStateConditions = array_filter(
                $selectorConditions,
                static fn (string $condition): bool => 1 !== preg_match('/^@layer\b/i', trim($condition))
            );
            $navigationStateConditionsSupported = array() === array_filter(
                $navigationStateConditions,
                static fn (string $condition): bool => 1 !== preg_match('/^@media\b/i', trim($condition))
            );
            if (($selectorConditions === array() || $selectorIsStaticLayerRule || $navigationStateConditionsSupported) && 0 < preg_match_all('/:(hover|focus-within|focus-visible|focus|active|checked)\b/i', $selector, $stateMatches, PREG_OFFSET_CAPTURE)) {
                $state = strtolower((string) $stateMatches[1][0][0]);
                $offset = (int) $stateMatches[0][0][1];
                $baseSelector = trim((string) preg_replace('/:(hover|focus-within|focus-visible|focus|active|checked)\b/i', '', $selector));
                // Disabled gates on authored button states are resting
                // attribute constraints, not interaction states themselves.
                $baseSelector = str_ireplace(':not(:disabled)', ':not([disabled])', $baseSelector);
                if ('' !== $baseSelector && ! StyleResolver::selectorCarriesPseudoState($baseSelector) && $this->isSupportedCssSelector($baseSelector)) {
                    $analysis['navigation_state'][] = array('selector' => $selector, 'base_selector' => $baseSelector, 'state' => $state, 'declarations' => $declarations, 'customProperties' => array_filter($rawDeclarations, static fn(string $name): bool => str_starts_with($name, '--'), ARRAY_FILTER_USE_KEY));
                    $analysis['reveal_state'][] = array('base_selector' => $baseSelector, 'state' => $state, 'state_subject_selector' => trim(substr($selector, 0, $offset)), 'declarations' => $rawDeclarations);
                }
            }
        }
    }

    /**
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    public function safeVisualDeclarations(array $declarations): array
    {
        $safe = array_flip(array(
            'white-space',
            'text-wrap',
            'text-wrap-mode',
            'text-wrap-style',
            'white-space-collapse',
            '-webkit-background-clip',
            '-webkit-text-fill-color',
            'alignment-baseline',
            'background',
            'background-attachment',
            'background-clip',
            'background-color',
            'background-image',
            'background-origin',
            'background-position',
            'background-repeat',
            'background-size',
            'aspect-ratio',
            'baseline-shift',
            'border',
            'border-bottom',
            'border-bottom-color',
            'border-bottom-left-radius',
            'border-bottom-right-radius',
            'border-bottom-style',
            'border-color',
            'border-left',
            'border-left-color',
            'border-left-style',
            'border-radius',
            'border-start-start-radius',
            'border-start-end-radius',
            'border-end-start-radius',
            'border-end-end-radius',
            'border-right',
            'border-right-color',
            'border-right-style',
            'border-style',
            'border-bottom-width',
            'border-collapse',
            'border-left-width',
            'border-right-width',
            'border-spacing',
            'caption-side',
            'border-top',
            'border-top-color',
            'border-top-left-radius',
            'border-top-right-radius',
            'border-top-style',
            'border-top-width',
            'border-width',
            'box-shadow',
            'color',
            'align-items',
            'align-self',
            'column-gap',
            'direction',
            'display',
            'dominant-baseline',
            'flex-direction',
            'flex-flow',
            'flex',
            'flex-basis',
            'flex-grow',
            'flex-wrap',
            // Unexpanded variable/system shorthands still own typography.
            'font',
            'font-family',
            'font-size',
            'font-style',
            'font-variant',
            'font-weight',
            'letter-spacing',
            'gap',
            'grid-template-columns',
            'grid-template-rows',
            'height',
            'inset',
            'justify-content',
            'line-height',
            'margin',
            'margin-block',
            'margin-inline',
            'margin-bottom',
            'margin-left',
            'margin-right',
            'margin-top',
            'max-height',
            'max-width',
            'min-height',
            'min-width',
            'object-fit',
            'object-position',
            'order',
            'padding',
            'padding-block',
            'padding-inline',
            'padding-bottom',
            'padding-left',
            'padding-right',
            'padding-top',
            'place-items',
            'pointer-events',
            'position',
            'top',
            'right',
            'bottom',
            'left',
            'row-gap',
            'text-align',
            'text-decoration',
            'text-decoration-line',
            'text-transform',
            'transition',
            'transition-delay',
            'transition-duration',
            'transition-property',
            'transition-timing-function',
            'table-layout',
            'width',
            'z-index',
        ));

        return array_intersect_key($declarations, $safe);
    }

    /**
     * @param array<string, string> $declarations
     */
    public function cssDeclarationString(array $declarations): string
    {
        $parts = array();
        foreach ( $declarations as $name => $value ) {
            $parts[] = $name . ':' . $value;
        }

        return implode(';', $parts);
    }

    public function isSupportedCssSelector(string $selector): bool
    {
        return (bool) ($this->context->parsedCssSelector($selector)['supported'] ?? false);
    }
}
