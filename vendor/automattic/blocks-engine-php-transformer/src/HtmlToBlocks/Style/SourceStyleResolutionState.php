<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use DOMDocument;
use Closure;
use DOMElement;

/** Per-transform source stylesheet matching and declaration state. */
final class SourceStyleResolutionState
{
    public readonly CssSelectorMatchCache $selectorMatchCache;
    private ?DeviceDocumentCopies $deviceCopies = null;

    public function deviceCopies(): DeviceDocumentCopies
    {
        return $this->deviceCopies ??= new DeviceDocumentCopies();
    }

    /** @var array<string, array<string, mixed>> */
    public array $ruleCandidateIndexes = array();

    /** @var array<string, array<string, array<int, string>>> */
    public array $authorDeclaredPropertyValues = array();

    /** @var array<string, array<string, string>> */
    public array $structuralDeclarations = array();

    /** @var array<string, array<int, string>> */
    private array $classPromotions = array();

    /** @var array<int, array<string, mixed>> */
    private array $staticRules = array();

    /** @var array<int, array<string, mixed>> */
    private array $conditionalRules = array();
    /** @var array<int, array<string, mixed>>|null */
    private ?array $functionalConditionalRules = null;

    /** @var array<int, array<string, mixed>> */
    private array $navigationStateRules = array();

    /** @var array<int, array<string, mixed>> */
    private array $revealStateRules = array();

    /** @var array<int, array<string, mixed>> */
    private array $imageShapeRules = array();

    /** @var array<int, array<string, mixed>> */
    private array $pseudoElementRules = array();

    /** @var list<array{string, list<string>}>|null */
    private ?array $generatedContentAttributeRules = null;

    /** @var array<int, array<string, mixed>> */
    private array $cascadedValueRules = array();

    /**
     * Interaction-state rules that read custom properties, keyed by their
     * resting selector (state pseudo-classes removed).
     *
     * @var array<int, array<string, mixed>>
     */
    private array $stateCustomPropertyReaderRules = array();

    /** @var array<string, string> */
    private array $customProperties = array();

    /** @var list<string> */
    private array $layerNames = array();

    /** @var array<string, array<string, mixed>|null> */
    private array $parsedSelectors = array();

    /** @var array<int, array<string, true>> */
    private array $ariaControlledTargetIds = array();

    /**
     * Each source element's interaction-state families, keyed by element identity and
     * reused only for the same node; dropped with the selector match cache
     * that decided them.
     *
     * @var array<string, array{node: DOMElement, families: array<string, true>}>
     */
    private array $stateStyleFamilies = array();

    /**
     * Each source element's matched cascaded-value declarations, keyed by element
     * identity. An entry is reused only for the same node with the same inline
     * style, so a node replaced at that path or restyled in place is
     * recomputed; the selector matches behind it are dropped with the
     * selector match cache.
     *
     * @var array<string, array{node: DOMElement, style: string, declarations: array<string, string>, custom: array<string, string>}>
     */
    private array $cascadedDeclarations = array();

    /**
     * Each element's matching rules per collection, while it is in its
     * document. The selector match cache retains these elements, and its
     * invalidation drops the map.
     *
     * @var \WeakMap<DOMElement, array<string, list<array<string, mixed>>>>
     */
    private \WeakMap $matchedRules;

    /**
     * The same for elements outside their document, as long as the caller
     * keeps them: a detached clone is transient, and is not retained here.
     *
     * @var \WeakMap<DOMElement, array<string, list<array<string, mixed>>>>
     */
    private \WeakMap $detachedMatchedRules;

    /**
     * Values derived from exactly those rules, per element, collection and
     * derivation.
     *
     * @var \WeakMap<DOMElement, array<string, array<string, string>>>
     */
    private \WeakMap $derivedValues;

    /**
     * Each source element's inherited custom properties, keyed by resting flag
     * and element identity, with the ancestor chain and style attributes they were
     * cascaded from.
     *
     * @var array<string, array{chain: list<DOMElement>, styles: list<string>, properties: array<string, string>}>
     */
    private array $cascadedCustomProperties = array();

    /** @var array<string, array{node: DOMElement, declarations: array<string, string>}> */
    private array $authoredInheritedDeclarations = array();

    /** @var \WeakMap<DOMElement, array<string, true>>|null */
    private ?\WeakMap $liveColorSchemeProperties = null;
    /** Local conditional rule lists read to derive inherited color-scheme facts. */
    public int $colorSchemePropertyReads = 0;
    /** Candidate state rules checked when deciding whether a block restates its source. */
    public int $importantStateRuleChecks = 0;

    /**
     * Color-scheme tokens inherited by this node, including its own declarations.
     * The facts have the same DOM lifetime as the matched conditional rules.
     *
     * @return array<string, true>
     */
    public function liveColorSchemeProperties(DOMElement $element): array
    {
        if (array() === $this->conditionalRules) {
            return array();
        }
        $this->liveColorSchemeProperties ??= new \WeakMap();
        if (isset($this->liveColorSchemeProperties[$element])) {
            return $this->liveColorSchemeProperties[$element];
        }
        $parent = $element->parentNode;
        $live = $parent instanceof DOMElement ? $this->liveColorSchemeProperties($parent) : array();
        ++$this->colorSchemePropertyReads;
        foreach ($this->matchingRules($element, 'conditional') as $rule) {
            if (!str_contains(implode(' ', $rule['conditions'] ?? array()), 'prefers-color-scheme')) {
                continue;
            }
            foreach ($rule['cascadedDeclarations'] ?? array() as $name => $_declared) {
                if (str_starts_with((string) $name, '--')) {
                    $live[$name] = true;
                }
            }
        }
        if ($element->isConnected) {
            $this->liveColorSchemeProperties[$element] = $live;
        }
        return $live;
    }

    /** @var (Closure(): list<array<string, mixed>>)|null */
    private ?Closure $hiddenStateRules = null;

    private string $formLayoutCss = '';
    private ?ContainerStyleQueries $containerStyleQueries = null;

    public function __construct()
    {
        $this->selectorMatchCache = new CssSelectorMatchCache();
        $this->forgetMatchedRules();
    }

    private function forgetMatchedRules(): void
    {
        $this->matchedRules = new \WeakMap();
        $this->detachedMatchedRules = new \WeakMap();
        $this->derivedValues = new \WeakMap();
    }

    public function invalidateSelectorMatches(): void
    {
        $this->selectorMatchCache->clear();
        $this->deviceCopies = null;
        $this->structuralDeclarations = array();
        $this->stateStyleFamilies = array();
        $this->cascadedDeclarations = array();
        $this->forgetMatchedRules();
        $this->cascadedCustomProperties = array();
        $this->authoredInheritedDeclarations = array();
        $this->ariaControlledTargetIds = array();
        $this->liveColorSchemeProperties = null;
    }

    /**
     * @param array<string, array<int, string>> $classPromotions
     * @param array<string, mixed> $analysis
     * @param (Closure(): list<array<string, mixed>>)|null $hiddenStateRules Builds the
     *        `hidden-state` collection on its first match.
     */
    public function installStylesheetAnalysis(array $classPromotions, array $analysis, ?Closure $hiddenStateRules = null): void
    {
        $this->hiddenStateRules = $hiddenStateRules;
        $this->classPromotions = $classPromotions;
        $this->staticRules = $analysis['static'];
        $this->conditionalRules = $analysis['conditional'];
        $this->liveColorSchemeProperties = null;
        $this->functionalConditionalRules = null;
        $this->navigationStateRules = $analysis['navigation_state'];
        $this->ruleCandidateIndexes = array();
        $this->stateStyleFamilies = array();
        $this->revealStateRules = $analysis['reveal_state'];
        $this->imageShapeRules = $analysis['image_shape'];
        $this->pseudoElementRules = $analysis['pseudo'];
        $this->generatedContentAttributeRules = null;
        $this->cascadedValueRules = $analysis['cascaded_values'] ?? array();
        $this->stateCustomPropertyReaderRules = $analysis['state_custom_property_readers'] ?? array();
        $this->cascadedDeclarations = array();
        $this->forgetMatchedRules();
        $this->cascadedCustomProperties = array();
        $this->authoredInheritedDeclarations = array();
        $this->customProperties = $analysis['custom_properties'];
        $this->layerNames = array_values(array_map('strval', $analysis['layer_names'] ?? array()));
    }

    /**
     * Retain only the rules whose selectors can match this source document.
     *
     * @param callable(array<string, mixed>): bool $isMatchable
     */
    public function retainMatchableRules(callable $isMatchable): void
    {
        // Rule keys carry source order, so filtering preserves them.
        $this->staticRules = array_filter($this->staticRules, $isMatchable);
        $this->conditionalRules = array_filter($this->conditionalRules, $isMatchable);
        $this->liveColorSchemeProperties = null;
        $this->functionalConditionalRules = null;
        $this->pseudoElementRules = array_filter($this->pseudoElementRules, $isMatchable);
        $this->generatedContentAttributeRules = null;
        $this->ruleCandidateIndexes = array();
        $this->forgetMatchedRules();
        $this->cascadedCustomProperties = array();
        $this->authoredInheritedDeclarations = array();
    }

    /**
     * Remember an element's authored inherited cascade for all of its inputs.
     * Selector invalidation owns the lifetime; detached nodes are never retained.
     *
     * @param list<string> $conditions
     * @param callable(DOMElement): array<string, string> $compute
     * @return array<string, string>
     */
    public function authoredInheritedDeclarations(DOMElement $element, bool $navigationEditor, array $conditions, bool $skipForeignConditions, callable $compute): array
    {
        if ( ! $element->isConnected ) {
            return $compute($element);
        }
        $key = $this->selectorMatchCache->elementKey($element) . "\0" . serialize(array($navigationEditor, $conditions, $skipForeignConditions, $element->getAttribute('style')));
        $entry = $this->authoredInheritedDeclarations[$key] ?? null;
        if ( null === $entry || ! $entry['node']->isSameNode($element) ) {
            $entry = $this->authoredInheritedDeclarations[$key] = array('node' => $element, 'declarations' => $compute($element));
        }
        return $entry['declarations'];
    }

    /**
     * The element's remembered cascaded-value declarations and their custom
     * properties, computing and remembering them on a miss.
     *
     * @param callable(DOMElement): array<string, string> $compute
     * @return array{declarations: array<string, string>, custom: array<string, string>}
     */
    public function cascadedDeclarations(DOMElement $element, callable $compute): array
    {
        if ( ! self::isInDocument($element) ) {
            $declarations = $compute($element);
            return array( 'node' => $element, 'style' => $element->getAttribute('style'), 'declarations' => $declarations, 'custom' => self::customDeclarations($declarations) );
        }
        $path = $this->selectorMatchCache->elementKey($element);
        $style = $element->getAttribute('style');
        $entry = $this->cascadedDeclarations[$path] ?? null;
        if ( null === $entry || $entry['style'] !== $style || ! $entry['node']->isSameNode($element) ) {
            $declarations = $compute($element);
            $entry = $this->cascadedDeclarations[$path] = array( 'node' => $element, 'style' => $style, 'declarations' => $declarations, 'custom' => self::customDeclarations($declarations) );
        }
        return $entry;
    }

    /** Whether `$selector` matches `$element`, remembered by the selector match cache. */
    public function matches(DOMElement $element, string $selector): bool
    {
        $match = $this->selectorMatchCache->matches($element, $selector, $this->parsedSelector($selector));
        return $match['supported'] && $match['matches'];
    }

    /**
     * Rules from a collection that actually match an element.
     *
     * The candidate index returns a *superset* (everything sharing a tag,
     * class, id or attribute with the element) that still has to be confirmed
     * against the real selector. It stays private: every reader takes matched
     * rules here. A rule of a sheet the capture limits to another device than
     * the one the element is read on does not match: the browser never applies
     * it there. Each element's matches per collection are found once and
     * remembered with the selector match cache that decided them.
     *
     * @return list<array<string, mixed>>
     */
    public function matchingRules(DOMElement $element, string $collection): array
    {
        $matched = $element->isConnected ? $this->matchedRules : $this->detachedMatchedRules;
        if ( isset($matched[$element][$collection]) ) {
            return $matched[$element][$collection];
        }
        // This collection is the two others, in their order.
        if ( 'static-conditional' === $collection ) {
            return self::remember($matched, $element, $collection, array_merge($this->matchingRules($element, 'static'), $this->matchingRules($element, 'conditional')));
        }
        $rules = array();
        $reading = null;
        foreach ( $this->candidateRules($element, $collection) as $rule ) {
            $selector = (string) ( $rule['selector'] ?? '' );
            $sheetDevices = $rule['capture_devices'] ?? $rule['rule']['capture_devices'] ?? array();
            // A panel's content keeps living under the visitor's state: a
            // value read from the captured one would be frozen into it.
            if ( $this->selectorMatchCache->matches($element, $selector, $rule['parsed_selector'])['matches']
                && ( array() === $sheetDevices || array() !== array_intersect($reading ??= $this->deviceCopies()->devicesReading($element), $sheetDevices) )
                && ! ( SourceDisclosureState::readsOpen($selector) && SourceDisclosureState::isPanelContent($element) ) ) {
                $rules[] = $rule;
            }
        }
        return self::remember($matched, $element, $collection, $rules);
    }

    /**
     * @template T of array
     * @param \WeakMap<DOMElement, array<string, T>> $memo
     * @param T $value
     * @return T
     */
    private static function remember(\WeakMap $memo, DOMElement $element, string $key, array $value): array
    {
        $memo[$element] ??= array();
        return $memo[$element][$key] = $value;
    }

    /**
     * The rules that match an element on one captured device: those of every
     * sheet the capture does not limit to other devices.
     *
     * @return list<array<string, mixed>>
     */
    public function matchingRulesOnDevice(DOMElement $element, string $collection, string $device): array
    {
        return array_values(array_filter($this->candidateRules($element, $collection), function (array $rule) use ($element, $device): bool {
            $sheetDevices = $rule['capture_devices'] ?? $rule['rule']['capture_devices'] ?? array();

            return ( array() === $sheetDevices || in_array($device, $sheetDevices, true) ) && $this->matches($element, (string) ( $rule['selector'] ?? '' ));
        }));
    }

    /**
     * A value derived only from the element's matching rules in a collection
     * and `$derivation` (which must name every other input), remembered with
     * those matched rules: it is recomputed whenever they are, so it is
     * exactly what `$derive` would return from a fresh read.
     *
     * @param Closure(list<array<string, mixed>>): array<string, string> $derive
     * @return array<string, string>
     */
    public function derivedFromMatchingRules(DOMElement $element, string $collection, string $derivation, Closure $derive): array
    {
        if ( ! $element->isConnected ) {
            return $derive($this->matchingRules($element, $collection));
        }
        $key = $collection . "\0" . $derivation;
        return $this->derivedValues[$element][$key] ?? self::remember($this->derivedValues, $element, $key, $derive($this->matchingRules($element, $collection)));
    }

    /**
     * Matching rules sorted once per element and collection by cascade
     * order, sharing the matching-rule memo's node identity checks and
     * invalidation.
     *
     * @return list<array<string, mixed>>
     */
    public function matchingRulesInCascadeOrder(DOMElement $element, string $collection): array
    {
        $matched = $element->isConnected ? $this->matchedRules : $this->detachedMatchedRules;
        $key = $collection . "\0cascade";
        return $matched[$element][$key] ?? self::remember($matched, $element, $key, self::inCascadeOrder($this->matchingRules($element, $collection)));
    }

    /** Add this document's selector-matching work to the shared analysis counters. */
    public function recordMatchWork(HtmlTransformerAnalysisCache $analysisCache): void
    {
        $analysisCache->importantStateRuleChecks += $this->importantStateRuleChecks;
        $analysisCache->sourceSelectorMatchExecutions += $this->selectorMatchCache->matchExecutions;
        $analysisCache->sourceSelectorMatchHits += $this->selectorMatchCache->matchHits;
        $analysisCache->sourceSelectorMatchMisses += $this->selectorMatchCache->matchMisses;
        $analysisCache->sourceSelectorMatchEvictions += $this->selectorMatchCache->matchEvictions;
        $analysisCache->sourceSelectorMatchPeakEntries = max($analysisCache->sourceSelectorMatchPeakEntries, $this->selectorMatchCache->matchPeakEntries);
        $analysisCache->sourceSelectorClassTokenBuilds += $this->selectorMatchCache->classTokenBuilds;
        $analysisCache->sourceSelectorClassTokenHits += $this->selectorMatchCache->classTokenHits;
        $analysisCache->sourceSelectorAttributeReads += $this->selectorMatchCache->attributeReads;
        $analysisCache->sourceStyleCandidateRuleChecks += $this->selectorMatchCache->candidateRuleChecks;
        $analysisCache->sourceStyleCandidateRulesSkipped += $this->selectorMatchCache->candidateRulesSkipped;
        $analysisCache->sourceStyleCandidateRuleHits += $this->selectorMatchCache->candidateRuleHits;
        $analysisCache->sourceStyleCandidateRuleMisses += $this->selectorMatchCache->candidateRuleMisses;
        $analysisCache->sourceStyleCandidateRuleEvictions += $this->selectorMatchCache->candidateRuleEvictions;
        $analysisCache->sourceStyleCandidateRulePeakEntries = max($analysisCache->sourceStyleCandidateRulePeakEntries, $this->selectorMatchCache->candidateRulePeakEntries);
        $analysisCache->sourceStyleCandidateRulePeakRetained = max($analysisCache->sourceStyleCandidateRulePeakRetained, $this->selectorMatchCache->candidateRulePeakRetained);
    }

    /**
     * Rules of a collection whose selector subject names the element by tag,
     * id, class or attribute: a superset of the matching rules. Only for a
     * reader that also weighs rules the matcher cannot evaluate; every other
     * reader takes {@see matchingRules()}.
     *
     * @return list<array<string, mixed>>
     */
    public function candidateRules(DOMElement $element, string $collection): array
    {
        $index = $this->ruleCandidateIndexes[$collection] ??= $this->ruleCandidateIndex($collection);
        return $this->selectorMatchCache->styleRuleCandidates($element, $collection, $index);
    }

    /** @return array{universal: list<array{order: int, rule: array<string, mixed>}>, ids: array<string, list<array{order: int, rule: array<string, mixed>}>>, classes: array<string, list<array{order: int, rule: array<string, mixed>}>>, tags: array<string, list<array{order: int, rule: array<string, mixed>}>>, attributes: array<string, list<array{order: int, rule: array<string, mixed>}>>, total: int} */
    private function ruleCandidateIndex(string $collection): array
    {
        $rules = match ($collection) {
            'static' => $this->staticRules,
            'conditional' => $this->conditionalRules,
            'hidden-state' => null === $this->hiddenStateRules ? array() : ($this->hiddenStateRules)(),
            'static-conditional' => array_merge($this->staticRules, $this->conditionalRules),
            'static-conditional-pseudo-readers' => array_filter(
                array_merge($this->staticRules, $this->conditionalRules, $this->pseudoElementRules),
                static fn (array $rule): bool => array() !== ($rule['customPropertyReferences'] ?? array())
            ),
            'cascaded-values' => $this->cascadedValueRules,
            'state-custom-property-readers' => $this->stateCustomPropertyReaderRules,
            'image-shape' => $this->imageShapeRules,
            // Interaction-state rules indexed by their resting selector, each
            // carrying the property families it declares.
            // Reveal-state rules indexed by their resting selector, each
            // carrying its source rule.
            'reveal-state' => array_map(static fn (array $rule): array => array(
                'selector' => (string) ($rule['base_selector'] ?? ''),
                'rule' => $rule,
            ), $this->revealStateRules),
            'state-families' => array_map(static fn (array $rule): array => array(
                'selector' => (string) ($rule['base_selector'] ?? ''),
                'families' => array_fill_keys(array_map(static fn (int|string $property): string => ResponsivePropertyFamily::of((string) $property), array_keys($rule['declarations'] ?? array())), true),
                'declarations' => $rule['declarations'] ?? array(),
                'checked' => 1 === preg_match('/:checked\b/i', (string) ($rule['selector'] ?? '')),
            ), $this->navigationStateRules),
        };
        // Every reader confirms these candidates with the matcher, or (for
        // selectors it cannot evaluate, which stay universal) by name.
        return CssSubjectIndex::build(array_map(
            fn (array $rule): array => array_merge($rule, array('parsed_selector' => $this->parsedSelector((string) ($rule['selector'] ?? '')))), $rules
        ), true);
    }

    /**
     * @param array<int, array<string, mixed>> $rules
     * @return list<array<string, mixed>>
     */
    private static function inCascadeOrder(array $rules): array
    {
        $indexed = array();
        foreach ($rules as $index => $rule) {
            $indexed[] = array('index' => $index, 'rule' => $rule);
        }
        usort($indexed, static function (array $left, array $right): int {
            $order = ($left['rule']['cascadeOrder'] ?? $left['index']) <=> ($right['rule']['cascadeOrder'] ?? $right['index']);

            return 0 !== $order ? $order : $left['index'] <=> $right['index'];
        });

        return array_column($indexed, 'rule');
    }

    /**
     * The element's remembered inherited custom properties, computing and
     * remembering them on a miss. An entry is reused only while the element
     * and every ancestor are the same attached nodes with the same style
     * attributes: the conditions under which the per-element declaration and
     * rule memos it is cascaded from would be reused.
     *
     * @param callable(list<DOMElement>): array<string, string> $compute Receives
     *        the element followed by its ancestors, nearest first.
     * @return array<string, string>
     */
    public function cascadedCustomProperties(DOMElement $element, bool $resting, callable $compute): array
    {
        $chain = array();
        $styles = array();
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $chain[] = $node;
            $styles[] = $node->getAttribute('style');
        }
        if ( ! $node instanceof DOMDocument ) {
            return $compute($chain);
        }
        $key = ( $resting ? 'resting' : 'desktop' ) . "\0" . $this->selectorMatchCache->elementKey($element);
        $entry = $this->cascadedCustomProperties[$key] ?? null;
        if ( null !== $entry && $entry['styles'] === $styles && self::sameNodes($entry['chain'], $chain) ) {
            return $entry['properties'];
        }
        $properties = $compute($chain);
        $this->cascadedCustomProperties[$key] = array( 'chain' => $chain, 'styles' => $styles, 'properties' => $properties );
        return $properties;
    }

    /**
     * @param list<DOMElement> $remembered
     * @param list<DOMElement> $current
     */
    private static function sameNodes(array $remembered, array $current): bool
    {
        if ( count($remembered) !== count($current) ) {
            return false;
        }
        foreach ( $remembered as $index => $node ) {
            if ( ! $node->isSameNode($current[$index]) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether the element is attached to its document. Per-element memos
     * remember only attached elements: a detached clone is transient, and
     * PHP 8.2 frees its subtree with the clone even while a remembered
     * wrapper still refers to it.
     */
    private static function isInDocument(DOMElement $element): bool
    {
        // Whether the root of the element's tree is its document.
        return $element->isConnected;
    }

    /**
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private static function customDeclarations(array $declarations): array
    {
        $custom = array();
        foreach ( $declarations as $name => $value ) {
            if ( str_starts_with((string) $name, '--') ) {
                $custom[$name] = $value;
            }
        }
        return $custom;
    }

    /**
     * @param callable(DOMElement): array<string, true> $compute
     * @return array<string, true>
     */
    public function stateStyleFamilies(DOMElement $element, callable $compute): array
    {
        if ( ! self::isInDocument($element) ) {
            return $compute($element);
        }
        $path = $this->selectorMatchCache->elementKey($element);
        $entry = $this->stateStyleFamilies[$path] ?? null;
        if ( null === $entry || ! $entry['node']->isSameNode($element) ) {
            $entry = $this->stateStyleFamilies[$path] = array( 'node' => $element, 'families' => $compute($element) );
        }
        return $entry['families'];
    }

    /** @return array<int, string> */
    public function classPromotions(string $className): array
    {
        return $this->classPromotions[$className] ?? array();
    }

    public function hasClassPromotions(): bool
    {
        return array() !== $this->classPromotions;
    }

    /** @return array<int, array<string, mixed>> */
    public function staticRules(): array
    {
        return $this->staticRules;
    }

    /** @return array<int, array<string, mixed>> */
    public function conditionalRules(): array
    {
        return $this->conditionalRules;
    }

    /**
     * Conditional rules, in source order, whose functional `:is()`,
     * `:where()`, `:not()` or `:has()` selector the candidate index cannot
     * settle: unsupported selectors, and supported ones carrying `:is()`,
     * `:where()` or `:has()`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function functionalConditionalRules(): array
    {
        return $this->functionalConditionalRules ??= array_filter($this->conditionalRules, function (array $rule): bool {
            $selector = (string) ($rule['selector'] ?? '');
            if (1 !== preg_match('/:(?:is|where|not|has)\s*\(/i', $selector)) return false;
            return ! (($this->parsedSelector($selector)['supported'] ?? false) && ! preg_match('/:(?:is|where|has)\s*\(/i', $selector));
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function navigationStateRules(): array
    {
        return $this->navigationStateRules;
    }

    /** @return array<int, array<string, mixed>> */
    public function revealStateRules(): array
    {
        return $this->revealStateRules;
    }

    /**
     * The reveal-state rules whose resting selector matches the element, in
     * source order: what a walk of {@see revealStateRules()} that matches each
     * `base_selector` keeps, read through the candidate index instead.
     *
     * @return list<array<string, mixed>>
     */
    public function matchingRevealStateRules(DOMElement $element): array
    {
        if ( array() === $this->revealStateRules ) {
            return array();
        }
        return array_map(static fn (array $entry): array => $entry['rule'], $this->matchingRules($element, 'reveal-state'));
    }

    public function isAriaControlledTarget(DOMElement $element): bool
    {
        $id = trim($element->getAttribute('id'));
        $document = $element->ownerDocument;
        if ('' === $id || ! $document instanceof DOMDocument) {
            return false;
        }

        $key = spl_object_id($document);
        if (! isset($this->ariaControlledTargetIds[$key])) {
            $controlled = array();
            foreach ($document->getElementsByTagName('*') as $control) {
                if (! $control instanceof DOMElement || ! $control->hasAttribute('aria-expanded')) {
                    continue;
                }
                foreach (SourceDom::tokens($control->getAttribute('aria-controls')) as $controlledId) {
                    if ('' !== $controlledId) {
                        $controlled[$controlledId] = true;
                    }
                }
            }
            $this->ariaControlledTargetIds[$key] = $controlled;
        }

        return isset($this->ariaControlledTargetIds[$key][$id]);
    }

    /** @return array<int, array<string, mixed>> */
    public function pseudoElementRules(): array
    {
        return $this->pseudoElementRules;
    }

    /**
     * The `data-*` attributes this element's `::before`/`::after` generated
     * content reads through `attr()`, in any viewport.
     *
     * @return list<string> Lowercase attribute names the element carries.
     */
    public function generatedContentDataAttributes(DOMElement $element): array
    {
        $names = array();
        foreach ($this->generatedContentAttributeRules() as [$selector, $read]) {
            $carried = array_filter($read, static fn (string $name): bool => $element->hasAttribute($name));
            if (array() !== $carried && $this->matches($element, $selector)) $names += array_fill_keys($carried, true);
        }
        return array_keys($names);
    }

    /** @return list<array{string, list<string>}> Each reading rule's selector and the `data-*` names it reads. */
    private function generatedContentAttributeRules(): array
    {
        if (null !== $this->generatedContentAttributeRules) return $this->generatedContentAttributeRules;
        $rules = array();
        foreach ($this->pseudoElementRules as $rule) {
            $content = $rule['declarations']['content'] ?? null;
            if (!is_string($content) || !in_array((string) ($rule['pseudo'] ?? ''), array('before', 'after'), true)
                || !preg_match_all('/\battr\(\s*(data-[a-z0-9_.-]+)/i', $content, $matches)) continue;
            $rules[] = array((string) $rule['selector'], array_values(array_unique(array_map('strtolower', $matches[1]))));
        }
        return $this->generatedContentAttributeRules = $rules;
    }

    /** @return array<string, string> */
    public function customProperties(): array
    {
        return $this->customProperties;
    }

    /** Whether any source rule is scoped to a cascade `@layer`. */
    public function hasLayeredRules(): bool
    {
        return array() !== $this->layerNames;
    }

    /** @return array<string, mixed> */
    public function parsedSelector(string $selector): array
    {
        return $this->parsedSelectors[$selector] ??= CssSelectorMatcher::parse($selector);
    }

    public function setFormLayoutCss(string $css): void
    {
        $this->authoredInheritedDeclarations = array();
        $this->formLayoutCss = $css;
        $this->containerStyleQueries = null;
        // Derived cascades evaluated `@container` style queries against the
        // previous stylesheet; the matched rules themselves still hold.
        $this->derivedValues = new \WeakMap();
    }

    /** Viewport truth of the combined author stylesheet's container style queries. */
    public function containerStyleQueries(): ContainerStyleQueries
    {
        return $this->containerStyleQueries ??= new ContainerStyleQueries($this->formLayoutCss);
    }

    public function formLayoutCss(): string
    {
        return $this->formLayoutCss;
    }
}
