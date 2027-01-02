<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\DeclarationCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use DOMElement;

use function array_key_exists;
use function in_array;

/**
 * The source document's cascade: which declarations win on an element, which
 * custom properties it sees, how specific a selector is, and whether at-rule
 * conditions hold at a viewport. Results are remembered on the
 * {@see SourceStyleResolutionState} the cascade reads.
 */
final class SourceCascade
{
    public function __construct(private readonly SourceStyleResolutionState $state)
    {
    }

    /**
     * Matched CSS and inline declarations from the generic cascaded-value
     * stream. Unlike {@see StyleResolver::presentationDeclarations()}, this is not limited to
     * classification properties, so callers can resolve custom properties at
     * an element's actual cascade scope.
     *
     * @return array<string, string>
     */
    public function declarations(DOMElement $element): array
    {
        return $this->state->cascadedDeclarations($element, $this->computeDeclarations(...))['declarations'];
    }

    /**
     * Custom properties visible to `$element` through the unfiltered cascade,
     * scoped by ancestry rather than limited to `:root`/`html`. An id- or
     * class-scoped `--token` an ancestor declares is a legitimate source.
     * This supports any property that needs an element-scoped `var()` value,
     * including SVG paint and structural layout declarations.
     *
     * Values resolve at the desktop reference viewport: a token an ancestor
     * declares only under a media query that applies there (for example
     * `@media (min-width:981px)`) fills in where no resting rule on that
     * ancestor declares it. Pass `$resting = true` for the resting cascade
     * alone, so a value conditioned on another viewport stays out of it.
     *
     * @return array<string, string>
     */
    public function customProperties(DOMElement $element, bool $resting = false): array
    {
        return $this->state->cascadedCustomProperties(
            $element,
            $resting,
            fn(array $ancestors): array => $this->computeCustomProperties($ancestors, $resting)
        );
    }

    /**
     * @return array{int, int, int}
     */
    public function specificity(string $selector): array
    {
        // A pure function of the selector text, asked once per matched rule
        // per element; remember it per selector (#6789).
        return $this->specificities[$selector] ??= array_values(CssSelectorMatcher::specificityCounts($this->state->parsedSelector($selector)));
    }

    /** @var array<string, array{int, int, int}> Selector text to its specificity. */
    private array $specificities = array();

    /**
     * Whether a declaration's at-rule conditions all hold at one viewport width.
     *
     * `@layer` only orders the cascade and never conditions. `@supports` holds
     * when the allowlist knows the feature to be true. `@media` is evaluated
     * at the given width, with `em`/`rem` read against the 16px media-query
     * base. Any other at-rule, and any media feature the evaluator does not
     * know, does not hold.
     *
     * @param list<string> $conditions
     */
    public function conditionsApplyAtViewport(array $conditions, float $viewportWidth, ?float $viewportHeight = null): bool
    {
        if (array() === $conditions) return true;
        $viewport = $viewportWidth . 'x' . $viewportHeight;
        foreach ($conditions as $condition) {
            // Null for a container query, whose answer the document's own
            // rules decide: it is asked afresh every time.
            if (! isset($this->conditionAnswers[$viewport]) || ! array_key_exists($condition, $this->conditionAnswers[$viewport])) {
                $this->conditionAnswers[$viewport][$condition] = self::conditionAppliesAtViewport(trim($condition), $viewportWidth, $viewportHeight);
            }
            // A style query on a viewport-switched custom property holds
            // wherever the viewport sets the queried value.
            $applies = $this->conditionAnswers[$viewport][$condition] ?? $this->state->containerStyleQueries()->applies(
                trim($condition),
                fn (array $own): bool => $this->conditionsApplyAtViewport($own, $viewportWidth, $viewportHeight)
            );
            if (true !== $applies) return false;
        }
        return true;
    }

    /** @var array<string, array<string, bool|null>> Whether a condition holds, by viewport and condition text. */
    private array $conditionAnswers = array();

    /** Conditions evaluated rather than remembered, for tests. */
    public static int $conditionsEvaluated = 0;

    /** Whether one condition holds at a viewport, or null when it is a container query. */
    private static function conditionAppliesAtViewport(string $condition, float $viewportWidth, ?float $viewportHeight): ?bool
    {
        ++self::$conditionsEvaluated;
        if (preg_match('/^@layer\b/i', $condition)) return true;
        if (preg_match('/^@supports\b/i', $condition)) {
            return CssCascade::supportsConditionApplies((string) preg_replace('/^@supports\s*/i', '', $condition));
        }
        if (preg_match('/^@media\b/i', $condition)) {
            return CssCascade::mediaConditionApplies((string) preg_replace('/^@media\s*/i', '', $condition), $viewportWidth, 16.0, $viewportHeight);
        }
        return 1 === preg_match('/^@container\b/i', $condition) ? null : false;
    }

    /** @param array{0:int,1:int,2:int} $specificity @return array<string, mixed> */
    public static function entry(string $property, string $value, bool $inline, array $specificity, int $order, ?int $layer): array
    {
        return array(
            'property'    => $property,
            'value'       => $value,
            'important'   => 1 === preg_match('/!\s*important\s*$/i', $value),
            'inline'      => $inline,
            'specificity' => $specificity,
            'order'       => $order,
            'layer'       => $layer,
        );
    }

    /**
     * The subset of a declaration map needed to resolve values outside the
     * classification allow-list: SVG paint/layout, animation identity, and
     * custom properties. Keeping this stream separate lets SVG materialization
     * and structural `var()` resolution share the real matched cascade without
     * changing general classification.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    public static function relevantDeclarations(array $declarations): array
    {
        static $cascadeProperties = array(
            'box-sizing' => true,
            'color' => true,
            // Keep paint readers before substitution for state-local token swaps.
            'background-color' => true,
            'background' => true,
            // Anchor carriers must resolve authored decoration even when the
            // general presentation demand filter skips an ordinary text link.
            'text-decoration' => true,
            'text-decoration-line' => true,
            'fill' => true,
            'fill-opacity' => true,
            'stroke' => true,
            'stroke-opacity' => true,
            'stroke-width' => true,
            'vector-effect' => true,
            // An inline marker's carrier must outrank each rule for the marker.
            'list-style' => true,
            'list-style-type' => true,
            'list-style-position' => true,
            'list-style-image' => true,
            'animation' => true,
            'animation-name' => true,
            'opacity' => true,
            'transform' => true,
            'transform-origin' => true,
            'rotate' => true,
            'scale' => true,
            'translate' => true,
            'transition-property' => true,
            'transition-duration' => true,
            'transition-timing-function' => true,
            'transition-delay' => true,
            // Grid-item placement: resolved for native core grid child
            // layout (Automattic/blocks-engine#2139).
            'grid-area' => true,
            'grid-column' => true,
            'grid-column-start' => true,
            'grid-column-end' => true,
            'grid-row' => true,
            'grid-row-start' => true,
            'grid-row-end' => true,
        );

        $filtered = array();
        foreach ( $declarations as $name => $value ) {
            if ( str_starts_with($name, '--') || isset($cascadeProperties[$name]) ) {
                $filtered[$name] = $value;
            }
        }

        return $filtered;
    }

    /**
     * HTML presentational hints have zero specificity and precede every author
     * rule (including layered rules). Merge them underneath the resolved author
     * cascade, never as inline declarations, so ordinary inheritance applies.
     *
     * @return array<string, string>
     */
    public static function presentationalHints(DOMElement $element): array
    {
        $tag = strtolower($element->tagName);
        $declarations = array();
        // HTML maps the obsolete <center> element to centered, inherited text alignment.
        if ('center' === $tag) {
            $declarations['text-align'] = 'center';
        }
        if (in_array($tag, array('div', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'td', 'th'), true)) {
            $align = strtolower(trim(SourceDom::attr($element, 'align')));
            if (in_array($align, array('left', 'center', 'right', 'justify'), true)) {
                $declarations['text-align'] = $align;
            }
        }
        if (in_array($tag, array('td', 'th', 'tr'), true)) {
            $valign = strtolower(trim(SourceDom::attr($element, 'valign')));
            if (in_array($valign, array('top', 'middle', 'bottom', 'baseline'), true)) {
                $declarations['vertical-align'] = $valign;
            }
        }
        return $declarations;
    }

    /** @return array<string, string> */
    private function computeDeclarations(DOMElement $element): array
    {
        // Fold declarations weakest first, in the shared cascade order
        // (importance, inline, layer, specificity, source order), so the merge
        // keeps the value a browser computes rather than the last one written.
        $entries = array();
        $order = 0;
        foreach ( $this->state->matchingRules($element, 'cascaded-values') as $rule ) {
            $specificity = $this->specificity($rule['selector']);
            foreach ( $rule['declarations'] as $property => $value ) {
                $entries[] = self::entry((string) $property, (string) $value, false, $specificity, ++$order, $rule['layerRank'] ?? null);
            }
        }
        foreach ( self::relevantDeclarations(SourceDeclarations::inline($element)) as $property => $value ) {
            $entries[] = self::entry((string) $property, (string) $value, true, array( 0, 0, 0 ), ++$order, null);
        }
        usort($entries, static fn (array $left, array $right): int => CssCascade::wins($left, $right) ? 1 : -1);

        // Presentational hints sit beneath every author declaration.
        $declarations = self::presentationalHints($element);
        foreach ( $entries as $entry ) {
            $declarations = SourceDeclarations::merge($declarations, array( $entry['property'] => $entry['value'] ));
        }

        return $declarations;
    }

    /**
     * @param list<DOMElement> $ancestors The element followed by its ancestors, nearest first.
     * @return array<string, string>
     */
    private function computeCustomProperties(array $ancestors, bool $resting): array
    {
        // The parent's remembered result is what this element inherits, so
        // each element folds in only its own declarations, not the whole
        // chain's again.
        $customProperties = isset($ancestors[1])
            ? $this->customProperties($ancestors[1], $resting)
            : $this->state->customProperties();
        $declared = $this->state->cascadedDeclarations($ancestors[0], $this->computeDeclarations(...))['custom'];
        if ( ! $resting ) {
            $declared += $this->desktopConditionedCustomProperties($ancestors[0]);
        }
        $customProperties = self::withShadowedReferencesSubstituted($customProperties, $declared);
        foreach ( $declared as $name => $propertyValue ) {
            $customProperties[$name] = $propertyValue;
        }

        return $customProperties;
    }

    /**
     * Substitute, at their declaring scope, the inherited custom properties
     * whose `var()` references an element is about to redefine.
     *
     * A custom property's computed value has its `var()` references already
     * substituted on the element that declares it; descendants inherit that
     * result, not the reference. `--menu-color: var(--fg)` declared on a nav
     * stays the nav's `--fg` even below a panel that sets its own `--fg`.
     * Keeping the raw reference and expanding it at the reader would read
     * the panel's `--fg` instead. A property is substituted only when a
     * reference it makes is shadowed here, so a reference nothing redefines
     * stays live for the readers that carry it on. A value that cannot be
     * substituted (an unknown name, a cycle) also stays as written.
     *
     * @param array<string, string> $inherited The parent's custom properties.
     * @param array<string, string> $declared  What this element declares.
     * @return array<string, string>
     */
    private static function withShadowedReferencesSubstituted(array $inherited, array $declared): array
    {
        if ( array() === $declared ) {
            return $inherited;
        }
        $resolve = static function (string $name) use ($inherited): ?string {
            $value = trim((string) ($inherited[$name] ?? ''));

            return '' === $value || in_array(strtolower($value), array( 'unset', 'initial', 'inherit', 'revert', 'revert-layer' ), true) ? null : $value;
        };
        $substituted = $inherited;
        foreach ( $inherited as $name => $value ) {
            if ( isset($declared[$name]) || ! str_contains($value, 'var(') ) {
                continue;
            }
            $shadowed = false;
            foreach ( self::references($value) as $reference ) {
                if ( isset($declared[$reference]) && trim($declared[$reference]) !== trim((string) ($inherited[$reference] ?? '')) ) {
                    $shadowed = true;
                    break;
                }
            }
            if ( ! $shadowed ) {
                continue;
            }
            $expanded = CssVariableExpander::expand($value, $resolve);
            if ( null !== $expanded ) {
                $substituted[$name] = $expanded;
            }
        }

        return $substituted;
    }

    /**
     * The custom properties a value reads. Every element that declares one
     * asks about the same inherited values.
     *
     * @return list<string>
     */
    private static function references(string $value): array
    {
        static $known = array();
        if ( isset($known[$value]) ) {
            return $known[$value];
        }
        if ( count($known) >= 4096 ) {
            $known = array();
        }
        preg_match_all('/var\(\s*(--[A-Za-z0-9_-]+)/', $value, $references);

        return $known[$value] = $references[1];
    }

    /**
     * Custom properties the element's own media-conditioned rules declare at
     * the desktop reference viewport, cascade winner per name.
     *
     * @return array<string, string>
     */
    private function desktopConditionedCustomProperties(DOMElement $element): array
    {
        $facts = array();
        foreach ( $this->state->matchingRules($element, 'conditional') as $order => $rule ) {
            $conditions = $rule['conditions'] ?? array();
            if ( array() === $conditions || ! $this->conditionsApplyAtViewport($conditions, StyleResolver::DESKTOP_REFERENCE_WIDTH) ) {
                continue;
            }
            foreach ( $rule['cascadedDeclarations'] ?? array() as $name => $value ) {
                $value = trim((string) $value);
                if ( ! str_starts_with((string) $name, '--') || '' === $value ) {
                    continue;
                }
                CssCascade::apply($facts, (string) $name, array(
                    'value' => $value, 'important' => CssValueInspector::isImportant($value),
                    'specificity' => $this->specificity((string) $rule['selector']),
                    'order' => (int) ($rule['cascadeOrder'] ?? $order),
                    'inline' => false, 'layer' => $rule['layerRank'] ?? null,
                ));
            }
        }

        return array_map(static fn (array $fact): string => $fact['value'], $facts);
    }

    /**
     * What the cascade declares for a family of properties at the mobile
     * reference viewport, in the order the cascade last stated them.
     *
     * The desktop-anchored resolvers read the element as the capture rendered
     * it at {@see self::DESKTOP_REFERENCE_WIDTH}; a menu's collapsed panel is
     * painted only below the source breakpoint, so those resolvers never see
     * it. This walks the same candidate rules but keeps every unconditional
     * declaration plus the media/feature conditions that hold at
     * {@see StyleResolver::MOBILE_REFERENCE_WIDTH}, with a source inline declaration
     * last. Shared cascade priority resolves importance, layers and specificity.
     * The returned map is keyed by property and ordered by winning priority,
     * so a caller resolving a shorthand against its longhand
     * (`background` after `background-color`) takes the final key.
     *
     * @param list<string> $properties
     * @return array<string, string>
     */
    public function collapsedViewportDeclarations(DOMElement $element, array $properties): array
    {
        $rules = ( function () use ($element): iterable {
            foreach ( $this->state->matchingRulesInCascadeOrder($element, 'static-conditional') as $rule ) {
                yield array(
                    'selectors' => array( (string) ( $rule['selector'] ?? '' ) ),
                    'declarations' => ArrayField::array($rule, 'declarations'),
                    'conditions' => ArrayField::array($rule, 'conditions'),
                    'layer' => $rule['layerRank'] ?? null,
                );
            }
        } )();

        return $this->declarationsAtViewport($element, $properties, $rules, static fn (string $selector): bool => true);
    }

    /**
     * The shared walk behind the collapsed-viewport readers: every rule whose
     * selector matches and whose conditions hold at the given viewport (the
     * mobile reference unless a caller names another) records its
     * declarations in order, the inline style last.
     *
     * @param list<string>|null $properties Null reads all properties.
     * @param iterable<array{selectors: list<string>, declarations: array<string, string>, conditions: list<string>, layer?:int|null}> $rules
     * @param callable(string): bool $matches Whether one selector matches the element.
     * @param bool $elementStyles Whether the element's inline style and presentational hints apply (not to its pseudo-elements).
     * @param array<string,string>|null $inlineOverride Replayed inline declarations, including an empty replacement.
     * @return array<string, string>
     */
    public function declarationsAtViewport(DOMElement $element, ?array $properties, iterable $rules, callable $matches, float $viewportWidth = StyleResolver::MOBILE_REFERENCE_WIDTH, bool $elementStyles = true, ?float $viewportHeight = null, ?array $inlineOverride = null): array
    {
        $facts = array();
        $requested = null === $properties ? null : array_flip($properties);
        $order = 0;
        foreach ( $rules as $rule ) {
            if ( array() !== $rule['conditions'] && ! $this->conditionsApplyAtViewport($rule['conditions'], $viewportWidth, $viewportHeight) ) continue;
            $specificity = null;
            foreach ( $rule['selectors'] as $selector ) {
                if ( $matches($selector) ) {
                    $candidate = $this->specificity($selector);
                    if ( null === $specificity || $candidate > $specificity ) $specificity = $candidate;
                }
            }
            if ( null === $specificity ) continue;
            // Declaration order, not requested-property order, determines
            // which shorthand or longhand must be restated last.
            foreach ( $rule['declarations'] as $property => $value ) {
                $value = trim((string) $value);
                if ( (null !== $requested && ! isset($requested[$property])) || '' === $value ) continue;
                DeclarationCascade::apply($facts, $property, array(
                    'value' => $value, 'important' => CssValueInspector::isImportant($value),
                    'specificity' => $specificity, 'layer' => $rule['layer'] ?? null,
                    'order' => $order++, 'inline' => false,
                ));
            }
        }
        $inline = $elementStyles ? ($inlineOverride ?? SourceDeclarations::inline($element)) : array();
        foreach ( $inline as $property => $value ) {
            if ( (null !== $requested && ! isset($requested[$property])) || '' === trim($value) ) continue;
            DeclarationCascade::apply($facts, $property, array(
                'value' => trim($value), 'important' => CssValueInspector::isImportant($value),
                'specificity' => array(0, 0, 0), 'layer' => null,
                'order' => $order++, 'inline' => true,
            ));
        }
        uasort($facts, static fn(array $left, array $right): int => DeclarationCascade::wins($left, $right) ? 1 : -1);
        $hints = $elementStyles ? self::presentationalHints($element) : array();
        return array_replace(
            null === $requested ? $hints : array_intersect_key($hints, $requested),
            array_map(static fn(array $fact): string => $fact['value'], $facts)
        );
    }
}
