<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontFamily;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\AuthorCascadeLayerOrder;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssPropertyName;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;

/** Projects source CSS that has an exact Global Styles equivalent. */
final class ThemeJsonProjection
{
    /**
     * Source typography is routinely applied through custom properties
     * (`h1,h2{font-family:var(--font-serif)}` defined by
     * `:root{--font-serif:"Cormorant Garamond",serif}`), including class-scoped
     * utilities (`.font-mono{font-family:var(--font-mono)}`). Those declarations
     * are resolved before representability so every distinct used stack reaches
     * settings.typography.fontFamilies; only global element selectors also
     * project into styles.typography. Every other property keeps its
     * literal-only representability because a resolved color or spacing token
     * still cannot prove cascade independence.
     *
     * @var list<string>
     */
    private const VARIABLE_REFERENCED_PROPERTIES = array('font-family', 'font-size', 'line-height', 'font-weight', 'letter-spacing', 'text-transform', 'font-style');

    /**
     * A CSS-wide keyword describes cascade resolution, not a design token, so it
     * may carry a style value but never becomes an editor-facing preset.
     *
     * @var list<string>
     */
    private const CSS_WIDE_KEYWORDS = array('inherit', 'initial', 'revert', 'revert-layer', 'unset');

    /** Whether some document retires the author stylesheets, and with them their custom-property definitions. */
    private bool $authorDefinitionsRetired = false;

    /**
     * Source CSS remains intact. Global element defaults project only when
     * their applicability and values agree across the document inventory;
     * class, state, and responsive selectors remain source-owned.
     *
     * @param array<int,array<string,mixed>> $assets
     * With a usage-derived design system, presets are its role-named tokens
     * instead of every literal the stylesheets mention, and root and element
     * styles the documents render unanimously are projected as preset
     * references (see DesignSystem). Without one, presets are the hashed
     * literals of the projected selector-gated declarations.
     *
     * @param list<string> $documentPaths All documents to which site-wide styles apply.
     * @param list<string> $evidenceDocumentPaths Documents that retire author stylesheets.
     * @param list<string> $syntheticDocumentPaths Generated route parents among $documentPaths: they have no source rendering to preserve, so they never veto a shared default.
     * @param list<string> $unstyledDocumentPaths Documents that author no styles: their routes restore the browser's root, link and heading typography and colour (UnstyledDocuments), so they do not veto those.
     * @param list<string> $markups Markup whose inline styles can request font weights.
     * @return array{assets:array<int,array<string,mixed>>,theme:array<string,mixed>,provenance:array<int,array<string,mixed>>,presets:array<string,array<string,string>>,responsive_breakpoints:array<string,mixed>|null}
     */
    public function project(array $assets, array $documentPaths = array(), ?DesignSystem $system = null, array $evidenceDocumentPaths = array(), array $syntheticDocumentPaths = array(), array $unstyledDocumentPaths = array(), array $markups = array()): array
    {
        $this->authorDefinitionsRetired = array() !== $evidenceDocumentPaths;
        $deliveryAssets = $assets;
        // A selectable set owns its declarations for its entire lifetime.
        // Projecting the initially preferred set into permanent Global Styles
        // would keep its values active after the source selects another set.
        $assets = array_filter($assets, static fn(array $asset): bool => StylesheetActivation::active($asset) && '' === ($asset['stylesheet_activation']['title'] ?? ''));
        $colorVariables = array();
        $variables = $this->customProperties($assets, array_values(array_diff($documentPaths, $unstyledDocumentPaths)), $colorVariables);
        // Registration order, including order-only statements, precedes rule order.
        $layerRanks = array();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            foreach ((new AuthorCascadeLayerOrder())->names($asset['content']) as $name) {
                if (!isset($layerRanks[$name])) $layerRanks[$name] = count($layerRanks);
            }
        }
        $contenders = array();
        $candidates = array();
        $conditionalProperties = array();
        $unrepresentableProperties = array();
        $fontFamilyStacks = array();
        $visitor = new CssStylesheetTransformer();
        foreach ($assets as $assetIndex => $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $path = (string) ($asset['source_path'] ?? $asset['path'] ?? '');
            $hash = (string) ($asset['content_hash'] ?? $asset['hash'] ?? hash('sha256', $asset['content']));
            $visitor->visitStyleRules($asset['content'], function (string $prelude, string $body, array $ancestors) use (&$candidates, &$contenders, &$conditionalProperties, &$unrepresentableProperties, &$fontFamilyStacks, $assetIndex, $path, $hash, $variables, $colorVariables, $layerRanks): void {
                // Cascade layers qualify where a declaration sits in the source
                // cascade but leave it unconditional; media, supports, container,
                // scope, and starting-style ancestors make it cascade-conditional.
                $layer = array();
                $conditional = false;
                foreach ($ancestors as $ancestor) {
                    if (1 === preg_match('/^@layer(?:\s|$)/', $ancestor)) { $layer[] = $ancestor; continue; }
                    // A print or speech rule (`@media print{a{color:black}}`)
                    // never renders on screen, so it neither varies nor
                    // supplies a screen element default; it stays in the
                    // source stylesheet, which still wins in print.
                    if (1 === preg_match('/^@media\s*(.*)$/is', $ancestor, $media) && !MediaCondition::targetsScreen($media[1])) return;
                    $conditional = true;
                }
                $rank = $this->layerRank($layer, $layerRanks);
                // Index every rule, not just global projection targets. A class,
                // state or responsive rule may win on some of the same elements.
                $properties = $this->contendingProperties($body);
                if (array() !== $properties) {
                    $subjects = $this->subjectTypes($prelude);
                    foreach ($properties as $property) foreach ($subjects as $subject) {
                        $contenders[$property][$subject] = max($contenders[$property][$subject] ?? -1, $rank);
                    }
                }
                $resolved = array();
                foreach ($this->nonImportantDeclarationMap($body) as $name => $value) {
                    if (in_array($name, self::VARIABLE_REFERENCED_PROPERTIES, true) || in_array($name, array('color', 'background-color'), true)) $value = $this->resolveVariableReferences($value, $variables);
                    // `background: var(--ground)` is a background colour when every
                    // definition of the variable is one. Where pages define it
                    // differently the root reads the variable, not one page's colour.
                    if ('background' === $name && 'body' === strtolower(trim($prelude)) && 1 === preg_match('/^var\(\s*(--[A-Za-z0-9_-]+)\s*\)$/', $value, $reference)
                        && isset($colorVariables[$reference[1]]) && str_contains($variables[$reference[1]] ?? '', 'var(')) $name = 'background-color';
                    $resolved[$name] = $value;
                    if ('font-family' === $name && $this->representable('body', 'font-family', $value) && !in_array(strtolower($value), self::CSS_WIDE_KEYWORDS, true)) $fontFamilyStacks[$value] = true;
                }
                $targets = $this->targets($prelude);
                if (null === $targets) return;
                // Global Styles cannot reproduce a declaration that source CSS varies
                // inside a conditional cascade, so keep that property source-owned.
                if ($conditional) {
                    foreach ($resolved as $name => $value) {
                        foreach (array_keys($targets) as $target) {
                            $key = $target . "\n" . $name;
                            if ($this->representable($target, $name, $value)) $conditionalProperties[$key] = true;
                            else $unrepresentableProperties[$key] = true;
                        }
                    }
                    return;
                }
                foreach ($resolved as $name => $value) {
                    // A CSS-wide keyword inside a cascade layer defers to whatever
                    // else the cascade supplies; a reset layer states `inherit` so
                    // a later layer can win. Global Styles is unlayered, so
                    // projecting that deferral would outrank every author layer and
                    // invert the source cascade — turning "defer" into "override".
                    // The deferral stays source-owned.
                    if (array() !== $layer && in_array(strtolower($value), self::CSS_WIDE_KEYWORDS, true)) continue;
                    foreach ($targets as $target => $gates) {
                        if (!$this->representable($target, $name, $value)) {
                            $unrepresentableProperties[$target . "\n" . $name] = true;
                            continue;
                        }
                        $candidates[] = array('asset' => $assetIndex, 'path' => $path, 'hash' => $hash, 'selector' => strtolower(trim($prelude)), 'target' => $target, 'property' => $name, 'value' => $value, 'layer' => implode('>', $layer), 'rank' => $rank, 'gates' => $gates);
                    }
                }
            });
        }

        // A target and property declared under more than one cascade layer has a
        // winner decided by layer priority, which theme.json cannot reproduce, so
        // the property stays source-owned instead of projecting one contender.
        $layers = array();
        foreach ($candidates as $candidate) $layers[$candidate['target'] . "\n" . $candidate['property']][$candidate['layer']] = true;
        $candidates = array_values(array_filter($candidates, static fn(array $candidate): bool => 1 === count($layers[$candidate['target'] . "\n" . $candidate['property']])));
        $candidates = self::withRouteCoveredCandidates($candidates, $unrepresentableProperties);

        // Constant-time lookups per candidate: never rescan or retokenize the
        // stylesheet for each projected declaration (large galleries depend on it).
        $contestedProperties = array();
        $candidates = array_values(array_filter($candidates, static function (array $candidate) use ($contenders, &$contestedProperties): bool {
            if ('' === $candidate['layer']) return true;
            $tag = match ($candidate['target']) {
                'body' => 'body', 'layout' => 'main', default => substr($candidate['target'], 8),
            };
            $ranks = $contenders[$candidate['property']] ?? array();
            $safe = max($ranks[$tag] ?? -1, $ranks['*'] ?? -1) <= $candidate['rank'];
            if (!$safe) $contestedProperties[$candidate['target'] . "\n" . $candidate['property']] = array('var(--source-owned)');
            return $safe;
        }));

        $counts = array_count_values(array_map(static fn(array $candidate): string => $candidate['property'] . "\n" . strtolower($candidate['value']), $candidates));
        $selected = array_values(array_filter($candidates, static fn(array $candidate): bool => !isset($conditionalProperties[$candidate['target'] . "\n" . $candidate['property']]) && !isset($unrepresentableProperties[$candidate['target'] . "\n" . $candidate['property']]) && (1 < $counts[$candidate['property'] . "\n" . strtolower($candidate['value'])] || 'body' === $candidate['target'] || 'layout' === $candidate['target'] || str_starts_with($candidate['target'], 'element:'))));
        $presets = null === $system ? $this->presets($selected, $fontFamilyStacks) : $this->systemPresets($system);
        // Unlayered type selectors have equal specificity: within the same
        // stylesheet applicability, the last body or heading family wins.
        // Keep different route scopes separate for sharedDefaults() to veto.
        $elementFamilies = array();
        foreach ($selected as $index => $candidate) {
            if ('font-family' !== $candidate['property'] || '' !== $candidate['layer'] || !preg_match('/^(?:body|element:h[1-6])$/', $candidate['target'])) continue;
            // Only bare body selectors have this equal-specificity guarantee.
            if ('body' === $candidate['target'] && 'body' !== $candidate['selector']) continue;
            $key = $candidate['target'] . "\n" . json_encode($assets[$candidate['asset']]['scopes'] ?? array(array('kind' => 'global')));
            if (isset($elementFamilies[$key])) unset($selected[$elementFamilies[$key]]);
            $elementFamilies[$key] = $index;
        }
        $selected = $this->sharedDefaults(array_values($selected), $assets, array_values(array_diff($documentPaths, $syntheticDocumentPaths)), array('element:a' . "\n" . 'color' => is_array($system?->root['raised']['link_color'] ?? null) ? $system->root['raised']['link_color'] : array()), $unstyledDocumentPaths);
        $responsiveBreakpoints = ResponsiveBreakpoints::fromAssets($assets);
        $theme = $this->theme($selected, $presets, $this->fontFaces($assets, $documentPaths), $responsiveBreakpoints['viewport'], $system);
        if (null !== $system) $theme = $this->withSystem($theme, $system, $presets, array_replace($this->authoredElementProperties($deliveryAssets, $variables), $contestedProperties));
        $deliveryAssets = $this->withoutRegisteredFontFaces($deliveryAssets, $assets, $theme);
        $theme = self::withCollapsedFontFaceWeights($theme, static fn(): ?array => RequestedFontWeights::find(
            array_values(array_filter(array_map(static fn(array $asset): mixed => 'css' === ($asset['kind'] ?? null) ? $asset['content'] ?? null : null, $deliveryAssets), 'is_string')),
            $markups
        ));

        return array('assets' => $deliveryAssets, 'theme' => $theme, 'provenance' => array_values(array_map(static fn(array $candidate): array => array('source_path' => $candidate['path'], 'source_hash' => $candidate['hash'], 'selector' => $candidate['selector'], 'property' => $candidate['property'], 'value' => $candidate['value']), $selected)), 'presets' => $presets, 'responsive_breakpoints' => $responsiveBreakpoints['report']);
    }

    /** @param list<string> $layers @param array<string,int> $ranks */
    private function layerRank(array $layers, array $ranks): int
    {
        if (array() === $layers) return PHP_INT_MAX;
        $name = trim(substr($layers[0], 6));
        $top = explode('.', $name)[0];
        // An anonymous or otherwise undecidable layer must not be assumed below
        // a named layer. Conservatively let it contest any named candidate.
        return $ranks[$top] ?? PHP_INT_MAX;
    }

    /**
     * Possible rightmost subject types, with * for an unconstrained/unknown
     * subject. Ancestor types do not constrain the element a rule styles.
     * Functional selectors without an explicit type stay conservative.
     *
     * @return list<string>
     */
    private function subjectTypes(string $prelude): array
    {
        $subjects = array();
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
            $tokens = CssSelectorTokenizer::tokenize($selector);
            $subject = '*';
            if ($tokens['supported'] && preg_match('/^([a-zA-Z][a-zA-Z0-9-]*)(?=[.#:\\[\\s]|$)/', $tokens['rightmost_compound'], $match)) $subject = strtolower($match[1]);
            $subjects[$subject] = true;
        }
        return array_keys($subjects);
    }

    /**
     * A shorthand contests every projected longhand it resets, even when its
     * value cannot be represented by theme.json. Important declarations also
     * contest: ignoring them here would let a normal reset be promoted.
     *
     * @return list<string>
     */
    private function contendingProperties(string $body): array
    {
        $properties = array();
        foreach (CssRuleAnalyzer::declarationList($body) as ['name' => $name, 'value' => $value]) {
            if ('' === $value) continue;
            $expanded = match ($name) {
                'all' => array('color', 'background-color', 'font-family', 'font-size', 'line-height', 'font-weight', 'letter-spacing', 'text-transform', 'font-style', 'padding', 'margin', 'gap', 'max-width'),
                'font' => array('font-family', 'font-size', 'line-height', 'font-weight', 'font-style'),
                'background' => array('background-color'),
                'grid-gap' => array('gap'),
                'row-gap', 'column-gap' => array('gap'),
                default => array($name),
            };
            // Partial spacing overrides also make projecting the whole shorthand
            // unsafe: Global Styles writes all four sides at once.
            if (preg_match('/^(padding|margin)-(?:top|right|bottom|left|block(?:-start|-end)?|inline(?:-start|-end)?)$/', $name, $match)) $expanded[] = $match[1];
            foreach ($expanded as $property) $properties[$property] = true;
        }
        return array_keys($properties);
    }

    /**
     * Global Styles applies to every document, even those that never load a
     * candidate's stylesheet. Only unanimous values with complete applicability
     * can be promoted. Conflicting contenders stay in source CSS: asset order
     * alone cannot prove the winner of a document's specificity/layer cascade.
     * Presets are collected before this gate because they do not apply styles.
     * A document that keeps its own value above the default
     * (DesignSystem::dominantRoot() `raised`) neither needs nor contests
     * it: its own stylesheets drop out, and the rest must reach every other
     * document.
     *
     * @param array<int,array<string,mixed>> $candidates
     * @param array<int,array<string,mixed>> $assets
     * @param list<string> $documentPaths
     * @param array<string,list<string>> $raised Per target and property, the documents raising their own value.
     * @param list<string> $unstyledDocumentPaths Documents that restore the browser's own value of a restorable property.
     * @return array<int,array<string,mixed>>
     */
    private function sharedDefaults(array $candidates, array $assets, array $documentPaths, array $raised = array(), array $unstyledDocumentPaths = array()): array
    {
        $unstyled = array_fill_keys($unstyledDocumentPaths, true);
        $raised = array_map(static fn(array $sources): array => array_fill_keys($sources, true), array_filter($raised));
        $candidates = array_values(array_filter($candidates, static function (array $candidate) use ($raised, $assets): bool {
            $own = $raised[$candidate['target'] . "\n" . $candidate['property']] ?? null;
            if (null === $own) return true;
            $scopes = $assets[$candidate['asset']]['scopes'] ?? array(array('kind' => 'global'));
            foreach ($scopes as $scope) if (!is_string($scope['source_path'] ?? null) || !isset($own[$scope['source_path']])) return true;
            return array() === $scopes;
        }));
        $evidence = array();
        foreach ($candidates as $candidate) {
            $key = $candidate['target'] . "\n" . $candidate['property'];
            $evidence[$key]['values'][$candidate['value']] = true;
            // Unscoped callers supply one stylesheet context; site plans always
            // supply explicit scopes and their complete document inventory.
            foreach ($assets[$candidate['asset']]['scopes'] ?? array(array('kind' => 'global')) as $scope) {
                if ('global' === ($scope['kind'] ?? null)) $evidence[$key]['global'] = true;
                elseif (is_string($scope['source_path'] ?? null)) $evidence[$key]['documents'][$scope['source_path']] = true;
            }
        }
        return array_values(array_filter($candidates, static function (array $candidate) use ($evidence, $documentPaths, $raised, $unstyled): bool {
            $entry = $evidence[$candidate['target'] . "\n" . $candidate['property']];
            if (1 !== count($entry['values'])) return false;
            if (!empty($entry['global'])) return true;
            if (array() === $documentPaths) return false;
            $restorable = in_array($candidate['property'], UnstyledDocuments::PROPERTIES, true) && !in_array($candidate['target'], array('layout', 'element:button'), true);
            foreach ($documentPaths as $path) if (!isset($entry['documents'][$path]) && !($restorable && isset($unstyled[$path])) && !isset($raised[$candidate['target'] . "\n" . $candidate['property']][$path])) return false;
            return true;
        }));
    }

    /**
     * The theme.json targets a source selector list styles, or null when it
     * targets none. Comma-separated global rules (`h1,h2,h3,h4,h5,h6{…}`)
     * project onto every element they style; a malformed selector list falls
     * back to a single exact-match attempt. Each target lists the route gate
     * of every arm that styles it (DocumentRootContext::routeGate()), null for
     * an ungated arm: route-variant scoping splits one element rule into
     * complementary gated arms, which state the element default only
     * together (see withRouteCoveredCandidates()).
     *
     * @return array<string,list<array{negated:bool,classes:list<string>,selector:string}|null>>|null
     */
    private function targets(string $prelude): ?array
    {
        $selectors = CssStylesheetTransformer::splitSelectorList(strtolower(trim($prelude))) ?? array(strtolower(trim($prelude)));
        $targets = array();
        foreach ($selectors as $selector) {
            $gate = DocumentRootContext::routeGate($selector);
            $target = $this->target(trim($gate['selector'] ?? $selector));
            if (null !== $target) $targets[$target][] = $gate;
        }
        return array() === $targets ? null : $targets;
    }

    /**
     * Keeps a target and property declared only in route-gated arms when, in
     * every stylesheet declaring it, those arms together reach every document
     * (DocumentRootContext::gatesCoverEveryRoute()). Otherwise the gated arms
     * style some routes only, which Global Styles cannot state, and the
     * property stays source-owned.
     *
     * @param list<array<string,mixed>> $candidates
     * @param array<string,true> $unrepresentable
     * @return list<array<string,mixed>>
     */
    private static function withRouteCoveredCandidates(array $candidates, array &$unrepresentable): array
    {
        $gates = array();
        foreach ($candidates as $candidate) {
            $key = $candidate['target'] . "\n" . $candidate['property'];
            foreach ($candidate['gates'] as $gate) $gates[$key][$candidate['asset']][] = $gate;
        }
        $covered = array();
        foreach ($gates as $key => $byAsset) {
            $covered[$key] = array() === array_filter($byAsset, static fn(array $assetGates): bool => !DocumentRootContext::gatesCoverEveryRoute($assetGates));
            if (!$covered[$key]) $unrepresentable[$key] = true;
        }
        return array_values(array_filter($candidates, static fn(array $candidate): bool => $covered[$candidate['target'] . "\n" . $candidate['property']]));
    }

    /**
     * Custom-property declarations across every projected stylesheet. Source
     * typography resolves its typefaces through them, and the cascade they
     * depend on is resolved before a value may be projected.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param list<string> $documentPaths
     * @param array<string,true> $colors Receives the properties every definition of which is a colour.
     * @return array<string,string>
     */
    private function customProperties(array $assets, array $documentPaths, array &$colors = array()): array
    {
        $variables = array();
        $definitions = array();
        $conflicts = array();
        $coverage = array();
        $scoped = array();
        $visitor = new CssStylesheetTransformer();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $visitor->visitStyleRules($asset['content'], static function (string $prelude, string $body, array $ancestors) use (&$variables, &$definitions, &$conflicts, &$coverage, &$scoped, $asset): void {
                if (str_starts_with(ltrim($prelude), '@')) return;
                foreach (CssRuleAnalyzer::customProperties($body) as ['name' => $name, 'value' => $value]) {
                    // Identical scoped copies (including editor mirrors) do
                    // not change a root value. Different copies still veto it.
                    if (!in_array(strtolower(trim($prelude)), array(':root', 'html'), true)) {
                        $scoped[$name][$value] = true;
                        continue;
                    }
                    if (str_contains(strtolower($value), '!important')) $conflicts[$name] = true;
                    // Only unconditional copies of the same selector in the same
                    // stylesheet scope can supersede each other by source order.
                    $context = strtolower(trim($prelude)) . "\n" . json_encode($asset['scopes'] ?? array(array('kind' => 'global')));
                    if (array() === $ancestors) $definitions[$name][$context] = $value;
                    else $definitions[$name][$context . "\n" . json_encode($ancestors) . "\n" . $value] = $value;
                    $variables[$name] = $value;
                    foreach ($ancestors as $ancestor) if (1 !== preg_match('/^@layer(?:\s|$)/', $ancestor)) $conflicts[$name] = true;
                    foreach ($asset['scopes'] ?? array(array('kind' => 'global')) as $scope) {
                        if ('global' === ($scope['kind'] ?? null)) $coverage[$name]['global'] = true;
                        elseif (is_string($scope['source_path'] ?? null)) $coverage[$name]['documents'][$scope['source_path']] = true;
                    }
                }
            });
        }
        foreach ($variables as $name => $value) {
            foreach ($definitions[$name] as $other) if ($other !== $value) $conflicts[$name] = true;
            foreach ($scoped[$name] ?? array() as $other => $_) if ($other !== $value) $conflicts[$name] = true;
            if (!empty($coverage[$name]['global'])) continue;
            if (array() === $documentPaths) $conflicts[$name] = true;
            foreach ($documentPaths as $path) if (!isset($coverage[$name]['documents'][$path])) $conflicts[$name] = true;
        }
        foreach ($scoped as $name => $_) if (!isset($variables[$name])) $conflicts[$name] = true;
        foreach ($definitions as $name => $values) {
            $values = array_merge(array_values($values), array_keys($scoped[$name] ?? array()));
            if (array() === array_filter($values, static fn(int|string $value): bool => null === CssColor::hex((string) $value))) $colors[$name] = true;
        }
        // A route-dependent variable is unresolved, including when a use has a
        // fallback: that fallback does not win where the variable is defined.
        foreach ($conflicts as $name => $_) $variables[$name] = 'var(' . $name . ')';
        return $variables;
    }

    /**
     * Expand `var(--name[, fallback])` references against the source custom
     * properties. Bounded passes resolve variables that reference other
     * variables; an unresolvable reference stays in the value and the value is
     * rejected by representability, never projected as a literal var() token.
     *
     * @param array<string,string> $variables
     */
    private function resolveVariableReferences(string $value, array $variables): string
    {
        for ($pass = 0; $pass < 5 && str_contains($value, 'var('); $pass++) {
            $expanded = preg_replace_callback('/var\(\s*(--[A-Za-z0-9_-]+)\s*(?:,\s*([^()]*))?\)/', static function (array $match) use ($variables): string {
                if (isset($variables[(string) $match[1]]) && '' !== $variables[(string) $match[1]]) return $variables[(string) $match[1]];
                return isset($match[2]) && '' !== trim((string) $match[2]) ? trim((string) $match[2]) : (string) $match[0];
            }, $value);
            if (null === $expanded || $expanded === $value) break;
            $value = $expanded;
        }
        return $value;
    }

    /**
     * Typed @font-face records whose source file the plan already materializes.
     * Only faces backed by a font asset survive; remote or data URLs stay
     * authored-CSS owned because theme.json cannot carry their payload.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param list<string> $documentPaths
     * @return array<int,array<string,mixed>>
     */
    private function fontFaces(array $assets, array $documentPaths): array
    {
        $rules = $this->fontFaceRules($assets);
        $conditional = self::conditionalFontFamilies($rules, $assets);
        $rules = array_values(array_filter($rules, static fn(array $rule): bool => !isset($conditional[strtolower($rule['face']['family'])])));
        $faces = array();
        $rulesByAsset = array();
        foreach ($rules as $rule) {
            $key = self::fontFaceKey($rule['face']);
            // An exact repeated face must keep its last, not first, position.
            unset($faces[$key]);
            $faces[$key] = $rule['face'];
            $rulesByAsset[$rule['asset']][] = $key;
        }
        // Resource inventory order is not cascade order (notably A,B,A), and
        // documents can state one face in different stylesheets. So replay each
        // document's own source sequence, the first document last: documents
        // that agree on a winner keep it, and the first one that states a face
        // decides when they do not. Faces without instances keep their slots.
        $sheets = array();
        foreach (array_keys($rulesByAsset) as $asset) foreach ($assets[$asset]['stylesheet_instances'] ?? array() as $instance) {
            $sheets[$instance['source_path']][$asset] = max($sheets[$instance['source_path']][$asset] ?? -1, $instance['order']);
        }
        $ordered = array();
        foreach (array_reverse($documentPaths) as $source) {
            $positions = $sheets[$source] ?? array();
            asort($positions);
            foreach (array_keys($positions) as $asset) foreach ($rulesByAsset[$asset] as $key) {
                unset($ordered[$key]);
                $ordered[$key] = $faces[$key];
            }
        }
        $replayed = array_values($ordered);
        foreach ($faces as $key => $face) if (isset($ordered[$key])) $faces[$key] = array_shift($replayed);
        return array_values($faces);
    }

    /**
     * Lowercase families with a face in a stylesheet some document loads under
     * a media condition. WordPress prints theme.json faces at every width and
     * after the stylesheets, so such a family stays whole in its source CSS.
     * Stylesheets that split all widths in two and end up with the same file
     * for every face are not a condition.
     *
     * @param list<array{asset:int,start:int,end:int,top_level:bool,complete:bool,face:array<string,mixed>}> $rules
     * @param array<int,array<string,mixed>> $assets
     * @return array<string,true>
     */
    private static function conditionalFontFamilies(array $rules, array $assets): array
    {
        $faces = array();
        foreach ($rules as $position => $rule) {
            $asset = $assets[$rule['asset']];
            $slot = self::fontFaceKey(array('src' => '') + $rule['face']);
            foreach ($asset['stylesheet_instances'] ?? array(array('media' => $asset['media'] ?? '')) as $instance) {
                $media = strtolower(trim((string) ($instance[CaptureEvidence::SOURCE_MEDIA] ?? $instance['media'] ?? '')));
                if (in_array($media, array('', 'all', 'screen'), true)) continue;
                $faces[strtolower($rule['face']['family'])][$instance['source_path'] ?? ''][$media][] = array($instance['order'] ?? 0, $position, $slot, $rule['face']['src']);
            }
        }
        // A later face replaces an earlier one with the same descriptors, so
        // the order stylesheets list different faces in decides nothing.
        $winners = static function (array $stated): array {
            sort($stated);
            return array_column($stated, 3, 2);
        };
        $conditional = array();
        foreach ($faces as $family => $documents) foreach ($documents as $byMedia) {
            $conditions = array_keys($byMedia);
            if (2 === count($conditions) && MediaCondition::splitEveryWidth($conditions[0], $conditions[1]) && $winners($byMedia[$conditions[0]]) == $winners($byMedia[$conditions[1]])) continue;
            $conditional[$family] = true;
        }
        return $conditional;
    }

    /**
     * Every @font-face rule whose face theme.json can register, with the
     * asset and byte span it occupies and whether theme.json states all of it.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return list<array{asset:int,start:int,end:int,top_level:bool,complete:bool,face:array<string,mixed>}>
     */
    private function fontFaceRules(array $assets): array
    {
        $materialized = array();
        foreach ($assets as $asset) {
            if (!is_array($asset) || !str_starts_with(strtolower((string) ($asset['mime_type'] ?? '')), 'font/')) continue;
            $sourcePath = (string) ($asset['source_path'] ?? '');
            $targetPath = (string) ($asset['target_path'] ?? '');
            if ('' === $sourcePath || '' === $targetPath) continue;
            $materialized[$sourcePath] = $targetPath;
        }
        if (array() === $materialized) return array();
        $rules = array();
        foreach ($assets as $assetIndex => $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || !preg_match_all('/@font-face\s*\{([^{}]{1,16384})\}/i', $asset['content'], $matches, PREG_OFFSET_CAPTURE)) continue;
            $cssPath = (string) ($asset['source_path'] ?? $asset['path'] ?? '');
            $topLevel = self::topLevelFontFaceSpans($asset['content']);
            foreach ($matches[1] as $index => [$body]) {
                $properties = array();
                foreach (CssRuleAnalyzer::declarationList($body) as ['name' => $name, 'value' => $value]) {
                    if (!CssPropertyName::startsLikeNumber($name)) $properties[strtolower($name)] = $value;
                }
                // Browsers ignore a face whose family is not valid CSS.
                $family = CssFontFamily::isValid($properties['font-family'] ?? '') ? CssFontFamily::name($properties['font-family']) : '';
                if ('' === $family || !isset($properties['src'])) continue;
                $src = null;
                $urls = preg_match_all('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', $properties['src'], $found) ? $found[2] : array();
                foreach ($urls as $url) {
                    $target = $this->materializedFontTarget((string) $url, $cssPath, $materialized);
                    if (null !== $target) { $src = 'file:./' . $target; break; }
                }
                if (null === $src) continue;
                $style = isset($properties['font-style']) && '' !== $properties['font-style'] ? $properties['font-style'] : null;
                $weight = isset($properties['font-weight']) && '' !== $properties['font-weight'] ? $properties['font-weight'] : 'auto';
                $display = strtolower(trim((string) ($properties['font-display'] ?? '')));
                $display = in_array($display, array('auto', 'block', 'swap', 'fallback', 'optional'), true) ? $display : null;
                $range = trim((string) ($properties['unicode-range'] ?? ''));
                $range = strlen($range) <= 1024 && preg_match('/^U\+[0-9A-F?]{1,6}(?:-[0-9A-F]{1,6})?(?:\s*,\s*U\+[0-9A-F?]{1,6}(?:-[0-9A-F]{1,6})?)*$/i', $range)
                    ? strtoupper(preg_replace('/\s*,\s*/', ', ', $range) ?? $range)
                    : null;
                $face = array('family' => $family, 'src' => $src);
                if (null !== $style) $face['fontStyle'] = $style;
                $face['fontWeight'] = $weight;
                if (null !== $display) $face['fontDisplay'] = $display;
                if (null !== $range) $face['unicodeRange'] = $range;
                $start = (int) $matches[0][$index][1];
                $end = $start + strlen($matches[0][$index][0]);
                // theme.json restates the face exactly when it carries every
                // descriptor the rule declares and the rule names one file.
                $complete = 1 === count($urls) && 1 !== preg_match('/\blocal\s*\(/i', $properties['src'])
                    && array() === array_diff(array_keys($properties), array('font-family', 'src', 'font-style', 'font-weight', 'font-display', 'unicode-range'))
                    && (!isset($properties['font-display']) || null !== $display)
                    && (!isset($properties['unicode-range']) || null !== $range);
                $rules[] = array('asset' => $assetIndex, 'start' => $start, 'end' => $end, 'top_level' => isset($topLevel[$start]), 'complete' => $complete, 'face' => $face);
            }
        }
        return $rules;
    }

    /** @param array<string,mixed> $face */
    private static function fontFaceKey(array $face): string
    {
        return strtolower((string) $face['family']) . "\n" . (string) ($face['fontStyle'] ?? '') . "\n" . (string) $face['fontWeight'] . "\n" . (string) $face['src'] . "\n" . (string) ($face['unicodeRange'] ?? '');
    }

    /**
     * Start offsets of the @font-face rules outside any conditional or
     * grouping block: only those apply unconditionally, as theme.json faces do.
     *
     * @return array<int,true>
     */
    private static function topLevelFontFaceSpans(string $css): array
    {
        $spans = array();
        $state = CssSyntaxScanner::state();
        $length = strlen($css);
        $prelude = 0;
        for ($offset = 0; $offset < $length;) {
            $offset = CssSyntaxScanner::inertEnd($css, $offset, $state, '{};');
            if ($offset >= $length) break;
            $character = $css[$offset];
            if (CssSyntaxScanner::isTopLevel($state) && ('{' === $character || '}' === $character || ';' === $character)) {
                if ('{' === $character) {
                    $close = CssSyntaxScanner::matchingBrace($css, $offset);
                    if (null === $close) break;
                    $head = ltrim(substr($css, $prelude, $offset - $prelude));
                    if (1 === preg_match('/^@font-face\s*$/i', $head)) $spans[$offset - strlen($head)] = true;
                    $offset = $close + 1;
                } else {
                    ++$offset;
                }
                $prelude = $offset;
                continue;
            }
            $offset = CssSyntaxScanner::consume($css, $offset, $state) ?? ($offset + 1);
        }
        return $spans;
    }

    /**
     * Drop the @font-face rules theme.json now registers. WordPress prints
     * those faces on every front-end and editor document, so a stylesheet copy
     * only declares the same face again and adds its bytes to the theme.
     *
     * @param array<int,array<string,mixed>> $deliveryAssets
     * @param array<int,array<string,mixed>> $assets Projected (active) assets, keyed as $deliveryAssets.
     * @param array<string,mixed> $theme
     * @return array<int,array<string,mixed>>
     */
    private function withoutRegisteredFontFaces(array $deliveryAssets, array $assets, array $theme): array
    {
        $registered = array();
        foreach ($theme['settings']['typography']['fontFamilies'] ?? array() as $family) {
            foreach (is_array($family['fontFace'] ?? null) ? $family['fontFace'] : array() as $face) {
                if (is_array($face)) $registered[self::fontFaceKey($face) . "\n" . (string) ($face['fontDisplay'] ?? '')] = true;
            }
        }
        if (array() === $registered) return $deliveryAssets;
        $removals = array();
        foreach ($this->fontFaceRules($assets) as $rule) {
            if (!$rule['top_level'] || !$rule['complete'] || !isset($registered[self::fontFaceKey($rule['face']) . "\n" . (string) ($rule['face']['fontDisplay'] ?? '')])) continue;
            $removals[$rule['asset']][] = array($rule['start'], $rule['end']);
        }
        foreach ($removals as $assetIndex => $spans) {
            $content = (string) $deliveryAssets[$assetIndex]['content'];
            foreach (array_reverse($spans) as [$start, $end]) $content = substr_replace($content, '', $start, $end - $start);
            $deliveryAssets[$assetIndex] = CompiledAssets::withRewrittenTextContent($deliveryAssets[$assetIndex], $content);
        }
        return $deliveryAssets;
    }

    /**
     * Restate each family's per-weight faces of one file as a single weight
     * range. Variable-font services (Google Fonts) list one @font-face per
     * weight, all naming the same file and subset; WordPress prints every
     * theme.json face on every document, so each extra face is only bytes.
     *
     * A typeface (family and style) collapses only when every face it has is
     * a whole-hundred weight and every file/subset variant of it lists the
     * same unbroken run of weights. For any whole-hundred requested weight,
     * font matching then picks the same file at the same used weight as the
     * separate faces did, including the clamped weight outside the run. A
     * requested weight between two hundreds of the run (560) would render
     * as itself instead of as one of those faces, so the run then stays
     * separate, as it does when some requested weight is unknown.
     *
     * @param array<string,mixed> $theme
     * @param callable(): (list<float>|null) $requestedWeights Read only when a run could collapse.
     * @return array<string,mixed>
     */
    private static function withCollapsedFontFaceWeights(array $theme, callable $requestedWeights): array
    {
        $requested = false;
        foreach ($theme['settings']['typography']['fontFamilies'] ?? array() as $index => $family) {
            if (!is_array($family) || !is_array($family['fontFace'] ?? null) || count($family['fontFace']) < 2) continue;
            $typefaces = array();
            foreach ($family['fontFace'] as $position => $face) {
                if (!is_array($face)) continue 2;
                $typeface = strtolower((string) ($face['family'] ?? '')) . "\n" . strtolower((string) ($face['fontStyle'] ?? 'normal'));
                $variant = $face;
                unset($variant['fontWeight']);
                $typefaces[$typeface][json_encode($variant)][$position] = (string) ($face['fontWeight'] ?? '');
            }
            $collapsed = array();
            foreach ($typefaces as $variants) {
                $run = null;
                foreach ($variants as $weights) {
                    $values = array_values($weights);
                    if (count($values) !== count(array_unique($values))) continue 2;
                    foreach ($values as $weight) if (1 !== preg_match('/^[1-9]00$/D', $weight)) continue 3;
                    $numbers = array_map('intval', $values);
                    sort($numbers);
                    if ($numbers !== range($numbers[0], $numbers[0] + 100 * (count($numbers) - 1), 100)) continue 2;
                    if (null !== $run && $run !== $numbers) continue 2;
                    $run = $numbers;
                }
                if (null === $run || count($run) < 2) continue;
                if (false === $requested) $requested = $requestedWeights();
                if (null === $requested) return $theme;
                foreach ($requested as $weight) if ($weight > $run[0] && $weight < $run[count($run) - 1] && 0.0 !== fmod($weight, 100)) continue 2;
                foreach ($variants as $weights) {
                    $positions = array_keys($weights);
                    $collapsed[$positions[0]] = $run[0] . ' ' . $run[count($run) - 1];
                    foreach (array_slice($positions, 1) as $position) $collapsed[$position] = null;
                }
            }
            if (array() === $collapsed) continue;
            $faces = array();
            foreach ($family['fontFace'] as $position => $face) {
                if (!array_key_exists($position, $collapsed)) { $faces[] = $face; continue; }
                if (null === $collapsed[$position]) continue;
                $face['fontWeight'] = $collapsed[$position];
                $faces[] = $face;
            }
            $theme['settings']['typography']['fontFamilies'][$index]['fontFace'] = $faces;
        }
        return $theme;
    }

    /** @param array<string,string> $materialized */
    private function materializedFontTarget(string $url, string $cssPath, array $materialized): ?string
    {
        foreach (array(ArtifactPath::resolveRelativePath($url, $cssPath), ltrim($url, '/')) as $candidate) {
            if ('' === $candidate) continue;
            if (isset($materialized[$candidate])) return $materialized[$candidate];
            foreach ($materialized as $sourcePath => $targetPath) {
                if (str_ends_with('/' . $sourcePath, '/' . $candidate) || str_ends_with('/' . $candidate, '/' . $sourcePath)) return $targetPath;
            }
        }
        return null;
    }

    /** @return array<string,string>|null */
    private function target(string $selector): ?string
    {
        // Control projection splits an authored type rule into carrier arms
        // and a retained arm that excludes carriers by role class. That
        // exclusion is engine-owned, not author scoping, so the retained arm
        // still states the element default; carrier arms never do.
        $selector = (string) preg_replace('/:not\(:where\(\.blocks-engine-role-[a-z]+(?:,\.blocks-engine-role-[a-z]+)*\)\)$/', '', $selector);
        if ('body' === $selector) return 'body';
        if ('main' === $selector) return 'layout';
        if (preg_match('/^h([1-6])$/', $selector, $match)) return 'element:h' . $match[1];
        return in_array($selector, array('a', 'button'), true) ? 'element:' . $selector : null;
    }

    /**
     * Unimportant declarations in source order. An expandable `font`
     * shorthand counts as the longhands it sets, so an element typeface
     * authored through it is projected and recorded like `font-family`.
     *
     * @return array<string,string>
     */
    private function nonImportantDeclarationMap(string $body): array
    {
        $declarations = array();
        foreach (CssRuleAnalyzer::declarationList($body) as ['name' => $name, 'value' => $value]) {
            if ('' === $name || '' === $value || CssPropertyName::startsLikeNumber($name) || str_contains(strtolower($value), '!important')) continue;
            // Fluid sizes follow the same projection path as authored font-size;
            // they must not prevent the shorthand's family from being recorded.
            $longhands = 'font' === strtolower($name) ? CssFontShorthand::expand($value, true) : array();
            if (array() === $longhands) { $declarations[$name] = $value; continue; }
            unset($declarations[$name]);
            foreach ($longhands as $longhand => $longhandValue) {
                unset($declarations[$longhand]);
                $declarations[$longhand] = $longhandValue;
            }
        }
        return $declarations;
    }

    private function representable(string $target, string $property, string $value): bool
    {
        // Palette expressions must remain live in Global Styles, including
        // the editor canvas. Never resolve a scheme-dependent colour to the
        // reference viewport's literal.
        // A variable reference is only representable when its author
        // definition is retained. Default compilation keeps author stylesheets.
        if (in_array($property, array('color', 'background-color'), true) && preg_match('/^var\(\s*--[A-Za-z0-9_-]+\s*(?:,[^;{}]+)?\)$/', $value)) return !$this->authorDefinitionsRetired;
        if (str_contains($value, 'var(') || str_contains($value, 'calc(')) return false;
        if (in_array($property, array('color', 'background-color'), true)) {
            // The button element style reaches every button block's link, and
            // WordPress paints those links with white text: a transparent
            // element background (a framework reset such as Tailwind preflight
            // declares `button{background-color:transparent}`) would hide that
            // text instead of the platform default it clears. The reset stays
            // source-owned; the theme states no element button fill.
            if (str_starts_with($target, 'element:') && 'background-color' === $property && self::isTransparentColor($value)) return false;
            return (bool) preg_match('/^(?:#[0-9a-f]{3,8}|(?:rgb|rgba|hsl|hsla|hwb|lab|lch|oklab|oklch)\([^;]+\)|[a-z]+)$/i', $value);
        }
        // The same reach makes a normalize reset (`button{text-transform:none}`)
        // unsafe: a source link that became a button block inherits its case and
        // tracking, which the reset never touched. WordPress lets button links
        // inherit both, and the source rule still styles real buttons.
        if ('element:button' === $target && (array('letter-spacing' => 'normal', 'text-transform' => 'none')[$property] ?? null) === strtolower(trim($value))) return false;
        if (in_array($property, array('font-family', 'font-size', 'line-height', 'font-weight', 'letter-spacing', 'text-transform', 'font-style'), true)) return true;
        if ('body' === $target && in_array($property, array('padding', 'margin', 'gap'), true)) return (bool) preg_match('/^[0-9.]+(?:px|rem|em|%|vw|vh)$/i', $value);
        if ('layout' === $target && 'max-width' === $property) return (bool) preg_match('/^[0-9.]+(?:px|rem|em|%|vw|vh)$/i', $value);
        return false;
    }

    /** Whether a colour paints nothing: the `transparent` keyword or a colour with a zero alpha channel. */
    private static function isTransparentColor(string $value): bool
    {
        $value = strtolower(trim($value));
        if ('transparent' === $value) return true;
        if (1 === preg_match('/^#(?:[0-9a-f]{4}|[0-9a-f]{8})$/', $value)) {
            $alpha = 5 === strlen($value) ? $value[4] : substr($value, 7, 2);
            return 1 === preg_match('/^0{1,2}$/', $alpha);
        }
        if (1 === preg_match('/^(?:rgba?|hsla?)\(([^()]*)\)$/', $value, $match)) {
            $body = str_replace(' ', '', $match[1]);
            $alpha = str_contains($body, '/')
                ? substr($body, (int) strrpos($body, '/') + 1)
                : (explode(',', $body)[3] ?? '');
            return 1 === preg_match('/^0(?:%)?(?:\.0+)?$/', trim($alpha));
        }
        return false;
    }

    /**
     * @param array<int,array<string,mixed>> $selected
     * @param array<string,true> $fontFamilyStacks
     * @return array<string,array<string,string>>
     */
    private function presets(array $selected, array $fontFamilyStacks = array()): array
    {
        $presets = array('color' => array(), 'font-family' => array(), 'font-size' => array(), 'spacing' => array());
        foreach ($selected as $candidate) {
            $group = match ($candidate['property']) {
                'color', 'background-color' => 'color', 'font-family' => 'font-family', 'font-size' => 'font-size', 'padding', 'margin', 'gap' => 'spacing', default => '',
            };
            if ('' !== $group && !in_array(strtolower($candidate['value']), self::CSS_WIDE_KEYWORDS, true)) $presets[$group][$candidate['value']] = $this->hashedPresetSlug($group, $candidate['value']);
        }
        foreach (array_keys($fontFamilyStacks) as $stack) {
            if (is_string($stack) && '' !== $stack) $presets['font-family'][$stack] = $this->hashedPresetSlug('font-family', $stack);
        }
        foreach ($presets as &$values) ksort($values, SORT_STRING); unset($values);
        return $presets;
    }

    /**
     * Design-system tokens keyed by their literal value, in the same shape as
     * presets(). Display names ride in `names`.
     *
     * @return array<string,array<string,string>>
     */
    private function systemPresets(DesignSystem $system): array
    {
        $presets = array('color' => array(), 'font-family' => array(), 'font-size' => array(), 'spacing' => array(), 'names' => array());
        foreach ($system->colors as $color) { $presets['color'][$color['color']] = $color['slug']; $presets['names']['color|' . $color['slug']] = $color['name']; }
        foreach ($system->fontFamilies as $family) { $presets['font-family'][$family['fontFamily']] = $family['slug']; $presets['names']['font-family|' . $family['slug']] = $family['name']; }
        foreach ($system->fontSizes as $size) { $presets['font-size'][$size['size']] = $size['slug']; $presets['names']['font-size|' . $size['slug']] = $size['name']; }
        foreach ($system->spacing as $step) { $presets['spacing'][$step['size']] = $step['slug']; $presets['names']['spacing|' . $step['slug']] = $step['name']; }
        foreach ($system->gradients as $gradient) { $presets['gradient'][$gradient['gradient']] = $gradient['slug']; $presets['names']['gradient|' . $gradient['slug']] = $gradient['name']; }
        return $presets;
    }

    /**
     * Values author CSS declares for element properties, keyed
     * `element:<tag>\n<property>`, across every stylesheet: selectable sets,
     * conditional rules and layers included. Global Styles emits element
     * styles as `:root :where(h1)`, which outranks an author `h1` rule, so a
     * usage-derived element value may only fill a property where every
     * authored value for that element renders the same (see
     * sameElementValue()); otherwise the property stays source-owned.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<string,string> $variables Unambiguous source root values.
     * @return array<string,list<string>>
     */
    private function authoredElementProperties(array $assets, array $variables): array
    {
        $authored = array();
        $visitor = new CssStylesheetTransformer();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $visitor->visitStyleRules($asset['content'], function (string $prelude, string $body) use (&$authored, $variables): void {
                $targets = $this->targets($prelude);
                if (null === $targets) return;
                foreach ($this->nonImportantDeclarationMap($body) as $name => $value) {
                    if ('font-family' === $name) $value = $this->resolveVariableReferences($value, $variables);
                    foreach (array_keys($targets) as $target) $authored[$target . "\n" . $name][] = $value;
                }
            });
        }
        return $authored;
    }

    /**
     * Whether an authored element declaration renders the usage-derived
     * value. Undecidable values (shorthands, `var()`, keywords other than the
     * weight names) count as different, so the property stays source-owned.
     */
    private static function sameElementValue(string $property, string $declared, string $value): bool
    {
        $declared = strtolower(trim((string) preg_replace('/\s*!important\s*$/i', '', $declared)));
        if (str_contains($declared, 'var(')) return false;
        return match ($property) {
            'color', 'background-color' => null !== CssColor::hex($declared) && CssColor::hex($declared) === CssColor::hex($value),
            'font-family' => '' !== DesignSystem::familyKey($declared) && DesignSystem::familyKey($declared) === DesignSystem::familyKey($value),
            'font-size' => null !== ($px = CssLength::toPx($declared, 16.0)) && abs($px - (CssLength::toPx($value, 16.0) ?? -1.0)) < 0.001,
            'line-height' => $declared === strtolower($value),
            'font-weight' => (array('normal' => '400', 'bold' => '700')[$declared] ?? $declared) === (array('normal' => '400', 'bold' => '700')[strtolower($value)] ?? strtolower($value)),
            default => false,
        };
    }

    /**
     * Adds what the documents render unanimously to the projected styles:
     * the root background, text colour and family, and the element styles
     * of DesignSystem::unanimousElements() (link, button, heading and
     * `h1`–`h6`, with link and button `:hover` colours), as preset
     * references. A value the source
     * stylesheets already project for the same target is kept. A heading
     * colour equal to the root text colour is not emitted: it is the colour
     * headings inherit, and an element style would override that inheritance
     * wherever a section paints its own text (see the root-text guard
     * below). Also adds the
     * content and wide widths when no `main` rule supplied them, and turns
     * off core's default presets so the editor offers the source's tokens.
     *
     * @param array<string,mixed> $theme
     * @param array<string,array<string,string>> $presets
     * @return array<string,mixed>
     */
    private function withSystem(array $theme, DesignSystem $system, array $presets, array $authored = array()): array
    {
        $styles = $theme['styles'];
        $color = fn(string $value): string => null !== ($slug = $system->colorSlug($value)) ? 'var:preset|color|' . $slug : $value;
        $family = fn(string $value): string => null !== ($slug = $system->fontFamilySlug($value)) ? 'var:preset|font-family|' . $slug : $value;
        if (isset($system->root['background'])) $styles['color']['background'] ??= $color($system->root['background']);
        if (isset($system->root['color'])) $styles['color']['text'] ??= $color($system->root['color']);
        if (!empty($system->root['font_family'])) $styles['typography']['fontFamily'] = $family($system->root['font_family']);
        if (isset($system->root['font_size'])) $styles['typography']['fontSize'] = $this->systemValue($system, 'font-size', $system->root['font_size']);
        if (isset($system->root['line_height'])) $styles['typography']['lineHeight'] = $system->root['line_height'];
        // A heading colour equal to the root text colour is the colour
        // headings inherit, not one the source styles them with: as an
        // element style it is a no-op at the root, while WordPress's
        // `h1..h6 { color: … }` output overrides the inherited colour inside
        // every section that paints its own text, leaving headings on a dark
        // band invisible. Such an element colour is not emitted, however it
        // was derived; the headings keep inheriting (see the guard after the
        // element loop).
        $rootText = null;
        $projectedText = $styles['color']['text'] ?? null;
        if (is_string($projectedText)) {
            if (1 === preg_match('/^var:preset\\|color\\|([A-Za-z0-9_-]+)$/', $projectedText, $textMatch)) $projectedText = (string) $system->color($textMatch[1]);
            $rootText = CssColor::hex($projectedText);
        } elseif (is_string($system->root['color'] ?? null)) $rootText = CssColor::hex($system->root['color']);
        // A link or heading colour becomes an element default only when it
        // reads on the background just chosen for the theme root.
        $system = $system->withElementColorsReadableOn(self::rootBackground($styles, $system));
        $size = fn(string $value): string => null !== ($slug = $system->fontSizeSlug($value)) ? 'var:preset|font-size|' . $slug : $value;
        $paths = array(
            'color' => array(array('color', 'text'), $color),
            'background' => array(array('color', 'background'), $color),
            'font_family' => array(array('typography', 'fontFamily'), $family),
            'font_size' => array(array('typography', 'fontSize'), $size),
            'font_weight' => array(array('typography', 'fontWeight'), static fn(string $value): string => $value),
            'line_height' => array(array('typography', 'lineHeight'), static fn(string $value): string => $value),
            'border_color' => array(array('border', 'color'), $color),
            'hover_color' => array(array(':hover', 'color', 'text'), $color),
            'hover_background' => array(array(':hover', 'color', 'background'), $color),
        );
        foreach (array('focus', 'focus-visible', 'focus-within', 'active') as $state) {
            $paths[$state . '_color'] = array(array(':' . $state, 'color', 'text'), $color);
            $paths[$state . '_background'] = array(array(':' . $state, 'color', 'background'), $color);
        }
        foreach (array('text_transform' => array('typography', 'textTransform'), 'letter_spacing' => array('typography', 'letterSpacing'), 'radius' => array('border', 'radius'), 'border_width' => array('border', 'width'), 'border_style' => array('border', 'style'), 'padding' => array('spacing', 'padding')) as $field => $path) $paths[$field] = array($path, static fn(string $value): string => $value);
        $paths['padding'] = array(array('spacing', 'padding'), static function (string $value) use ($system): array|string {
            $padding = $system->buttonPadding($value);
            // Preserve the shorthand when no side has a matching spacing preset.
            return array() === array_filter($padding, static fn(string $side): bool => str_starts_with($side, 'var:preset|spacing|')) ? $value : $padding;
        });
        $properties = array('color' => array('color'), 'background' => array('background', 'background-color'), 'font_family' => array('font-family', 'font'), 'font_size' => array('font-size', 'font'), 'font_weight' => array('font-weight', 'font'), 'line_height' => array('line-height', 'font'), 'letter_spacing' => array('letter-spacing'), 'text_transform' => array('text-transform'));
        $elements = $system->elements;
        if (null !== $system->buttonVariationSlug()) $elements['button'] = $system->buttonVariation;
        foreach ($elements as $element => $values) {
            $tags = 'heading' === $element ? array('h1', 'h2', 'h3', 'h4', 'h5', 'h6') : array($element);
            $element = 'a' === $element ? 'link' : $element;
            foreach ($values as $field => $value) {
                if (!isset($paths[$field])) continue;
                $differs = false;
                foreach ($tags as $tag) foreach ($properties[$field] ?? array() as $property) foreach ($authored['element:' . $tag . "\n" . $property] ?? array() as $declared) $differs = $differs || !(self::sameElementValue($property, $declared, $value) || (1 === preg_match('/^h[1-6]$/', $element) && in_array($field, array('font_size', 'font_weight', 'line_height'), true) && in_array(trim($declared), array('inherit', 'unset'), true)));
                $dominantButton = 'button' === $element;
                // A minority route's global heading rule must not veto the
                // rendered majority. Its source CSS and block styles remain
                // responsible for that route's different look.
                $dominantHeading = 'heading' === $element && 'font_family' === $field;
                if ($differs && !$dominantButton && !$dominantHeading && !('button' === $element && 'color' === $field)) continue;
                [$path, $reference] = $paths[$field];
                if ('button' === $element && null !== ($slug = $system->buttonVariationSlug())) $target = &$styles['blocks']['core/button']['variations'][$slug];
                else $target = &$styles['elements'][$element];
                foreach ($path as $key) $target = &$target[$key];
                // A button colour is what binding relies on when it drops a
                // button's literal (PresetBlockBinding::rendersThroughElement()),
                // and every button block carried it (DesignSystem::withButtonElementsOwnedBy()),
                // so it replaces a colour projected from an authored `button` rule.
                if ($dominantButton || ('button' === $element && 'color' === $path[0]) || ':hover' === $path[0]) $target = $reference($value);
                elseif (1 === preg_match('/^h[1-6]$/', $element) && in_array($field, array('font_size', 'font_weight', 'line_height'), true) && in_array($target, array(null, 'inherit', 'unset'), true)) $target = $reference($value);
                else $target ??= $reference($value);
                unset($target);
            }
        }
        // A heading element colour the root text colour already renders is
        // inherited, never stated: drop it (also where an authored rule
        // projected it first) so `h1..h6` keep following the section they sit
        // in, and prune what the drop leaves empty.
        if (null !== $rootText) foreach (array('heading', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $level) {
            $written = $styles['elements'][$level]['color']['text'] ?? null;
            if (!is_string($written)) continue;
            if (1 === preg_match('/^var:preset\\|color\\|([A-Za-z0-9_-]+)$/', $written, $writtenMatch)) $written = (string) $system->color($writtenMatch[1]);
            if (null === $written || CssColor::hex($written) !== $rootText) continue;
            unset($styles['elements'][$level]['color']['text']);
            if (array() === ($styles['elements'][$level]['color'] ?? array())) unset($styles['elements'][$level]['color']);
            if (array() === ($styles['elements'][$level] ?? array())) unset($styles['elements'][$level]);
        }
        // A heading level restating the heading element's typeface renders
        // nothing the `heading` element does not, but Global Styles prints
        // the level rule after it, so the level copy would pin that typeface
        // against every later edit of the heading element. Drop the
        // restatement and let the level follow the heading element. Level
        // colours stay: authored CSS restates them as the level's own paint.
        $styles = self::withoutRestatedHeadingLevels($styles);
        // A button typeface restating the root typeface is the family every
        // button already inherits from the text around it. Stated on the
        // button element (or its block style variation), it pins buttons to
        // that preset, so a Global Styles edit of the site typeface leaves
        // every button behind. Let buttons inherit, as links do, but only
        // where every source button sits in root-family text: inside a
        // section set in another face, `inherit` would repaint the button.
        if (true === ($system->root['button_family_inherited'] ?? false)) $styles = self::withInheritedRootButtonFamily($styles);
        // Absence of a unanimous element look means inheritance, not absence
        // of an editable element in Global Styles. Keep that default explicit
        // without promoting a section's colour or a heading level's typeface
        // to the whole site. Authored and derived element families still win.
        foreach (array('link', 'heading') as $element) {
            // A source-owned heading family must not be reset to the body font
            // by the later Global Styles stylesheet, even if it cannot project.
            if ('heading' === $element) {
                $hasAuthoredFamily = false;
                foreach (array('h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $tag) $hasAuthoredFamily = $hasAuthoredFamily || isset($authored['element:' . $tag . "\nfont-family"]);
                if ($hasAuthoredFamily) continue;
            }
            $styles['elements'][$element]['typography']['fontFamily'] ??= 'inherit';
        }
        $settings = $theme['settings'];
        if (!isset($settings['layout']['contentSize']) && isset($system->layout['content'])) {
            $settings['layout']['contentSize'] = $system->layout['content']['value'];
            if (isset($system->layout['wide'])) $settings['layout']['wideSize'] = $system->layout['wide']['value'];
        }
        if (array() !== $presets['color']) $settings['color']['defaultPalette'] = false;
        if (array() !== $presets['font-size']) $settings['typography']['defaultFontSizes'] = false;
        if (array() !== $presets['spacing']) $settings['spacing']['defaultSpacingSizes'] = false;
        $theme['settings'] = $settings;
        $theme['styles'] = $styles;
        return $theme;
    }

    /**
     * Drops `h1`–`h6` element typefaces equal to the `heading` element's,
     * pruning what the drop leaves empty.
     *
     * @param array<string,mixed> $styles
     * @return array<string,mixed>
     */
    private static function withoutRestatedHeadingLevels(array $styles): array
    {
        $heading = $styles['elements']['heading'] ?? null;
        if (!is_array($heading)) return $styles;
        foreach (array(array('typography', 'fontFamily')) as [$group, $key]) {
            $value = $heading[$group][$key] ?? null;
            if (!is_string($value) || '' === trim($value)) continue;
            foreach (array('h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $level) {
                $written = $styles['elements'][$level][$group][$key] ?? null;
                if (!is_string($written) || strtolower(trim($written)) !== strtolower(trim($value))) continue;
                unset($styles['elements'][$level][$group][$key]);
                if (array() === ($styles['elements'][$level][$group] ?? array())) unset($styles['elements'][$level][$group]);
                if (array() === ($styles['elements'][$level] ?? array())) unset($styles['elements'][$level]);
            }
        }
        return $styles;
    }

    /**
     * Replaces a button element or button variation typeface equal to the
     * root typeface with `inherit`. The caller applies it only when every
     * source button inherits the root typeface from the text around it
     * (DesignSystem root `button_family_inherited`).
     *
     * @param array<string,mixed> $styles
     * @return array<string,mixed>
     */
    private static function withInheritedRootButtonFamily(array $styles): array
    {
        $root = $styles['typography']['fontFamily'] ?? null;
        if (!is_string($root) || '' === trim($root) || 'inherit' === strtolower(trim($root))) return $styles;
        $restates = static fn(mixed $value): bool => is_string($value) && strtolower(trim($value)) === strtolower(trim($root));
        if ($restates($styles['elements']['button']['typography']['fontFamily'] ?? null)) $styles['elements']['button']['typography']['fontFamily'] = 'inherit';
        foreach (array_keys(is_array($styles['blocks']['core/button']['variations'] ?? null) ? $styles['blocks']['core/button']['variations'] : array()) as $slug) {
            if ($restates($styles['blocks']['core/button']['variations'][$slug]['typography']['fontFamily'] ?? null)) $styles['blocks']['core/button']['variations'][$slug]['typography']['fontFamily'] = 'inherit';
        }
        return $styles;
    }

    /**
     * The colour the projected `styles.color.background` paints: its preset's
     * value or its literal colour, or the user agent's white canvas when the
     * theme states none (as DesignUsageCollector measures it). Null when the
     * value is not an opaque colour this can resolve.
     *
     * @param array<string,mixed> $styles
     */
    private static function rootBackground(array $styles, DesignSystem $system): ?string
    {
        $value = $styles['color']['background'] ?? null;
        if (null === $value) return '#ffffff';
        if (!is_string($value)) return null;
        if (1 === preg_match('/^var:preset\|color\|([A-Za-z0-9_-]+)$/', $value, $match)) $value = (string) $system->color($match[1]);
        return CssColor::opaque($value) ? CssColor::hex($value) : null;
    }

    /**
     * @param array<int,array<string,mixed>> $selected
     * @param array<string,array<string,string>> $presets
     * @param array<int,array<string,mixed>> $faces
     * @param array<string,string> $viewport
     * @return array<string,mixed>
     */
    private function theme(array $selected, array $presets, array $faces = array(), array $viewport = array(), ?DesignSystem $system = null): array
    {
        $settings = array();
        $names = $presets['names'] ?? array();
        if (array() !== $presets['color']) $settings['color']['palette'] = array_map(static fn(string $value, string $slug): array => array('slug' => $slug, 'name' => $names['color|' . $slug] ?? $slug, 'color' => $value), array_keys($presets['color']), $presets['color']);
        if (null !== $system && array() !== $system->derivedColors) $settings['custom']['color'] = $system->derivedColors;
        if (array() !== ($presets['gradient'] ?? array())) $settings['color']['gradients'] = array_map(static fn(string $value, string $slug): array => array('slug' => $slug, 'name' => $names['gradient|' . $slug] ?? $slug, 'gradient' => $value), array_keys($presets['gradient']), $presets['gradient']);
        if (array() !== $presets['font-family']) {
            $families = array_map(static fn(string $value, string $slug): array => array('slug' => $slug, 'name' => $names['font-family|' . $slug] ?? $slug, 'fontFamily' => $value), array_keys($presets['font-family']), $presets['font-family']);
            foreach ($families as $index => $family) {
                $stack = (string) $family['fontFamily'];
                foreach (CssFontFamily::names($stack) as $token) {
                    if (!isset($names['font-family|' . $family['slug']]) && 1 === preg_match('/^[A-Za-z][A-Za-z0-9 _.\'-]*$/', $token)) { $families[$index]['name'] = $token; break; }
                }
                $familyFaces = array_values(array_filter($faces, static fn(array $face): bool => self::stackLeadsWithFamily($stack, (string) ($face['family'] ?? ''))));
                // Supplemental block-only families already load through their
                // source stylesheets. Do not register a second global copy of
                // those faces merely to expose the stack as an editable token.
                $blockOnly = false;
                foreach ($system?->fontFamilies ?? array() as $preset) if ($preset['slug'] === $family['slug'] && 0 === $preset['weight']) $blockOnly = true;
                $faceStack = $blockOnly || array() === $familyFaces ? null : FontFacePresetFamily::stack($stack);
                if (null !== $faceStack) {
                    $families[$index]['fontFamily'] = $faceStack;
                    $families[$index]['fontFace'] = $familyFaces;
                }
            }
            $settings['typography']['fontFamilies'] = $families;
        }
        if (array() !== $presets['font-size']) $settings['typography']['fontSizes'] = array_map(static fn(string $value, string $slug): array => array('slug' => $slug, 'name' => $names['font-size|' . $slug] ?? $slug, 'size' => $value), array_keys($presets['font-size']), $presets['font-size']);
        if (array() !== $presets['spacing']) $settings['spacing']['spacingSizes'] = array_map(static fn(string $value, string $slug): array => array('slug' => $slug, 'name' => $names['spacing|' . $slug] ?? $slug, 'size' => $value), array_keys($presets['spacing']), $presets['spacing']);
        $presetValue = fn(string $type, string $value): string => null === $system ? $this->presetValue($presets[$type], $value, $type) : $this->systemValue($system, $type, $value);
        $styles = array();
        foreach ($selected as $candidate) {
            $target = $candidate['target']; $property = $candidate['property']; $value = $candidate['value'];
            if ('layout' === $target) { $settings['layout']['contentSize'] = $value; continue; }
            // theme.json names the `a` element `link`; core ignores `elements.a`.
            $element = 'element:a' === $target ? 'link' : substr($target, 8);
            $destination = 'body' === $target ? $styles : ($styles['elements'][$element] ?? array());
            if ('color' === $property) $destination['color']['text'] = $presetValue('color', $value);
            elseif ('background-color' === $property) $destination['color']['background'] = $presetValue('color', $value);
            elseif ('font-family' === $property) $destination['typography']['fontFamily'] = $presetValue('font-family', $value);
            elseif ('font-size' === $property) $destination['typography']['fontSize'] = $presetValue('font-size', $value);
            elseif (in_array($property, array('line-height', 'font-weight', 'letter-spacing', 'text-transform', 'font-style'), true)) $destination['typography'][str_replace(array('line-height', 'font-weight', 'letter-spacing', 'text-transform', 'font-style'), array('lineHeight', 'fontWeight', 'letterSpacing', 'textTransform', 'fontStyle'), $property)] = $value;
            elseif ('body' === $target) $destination['spacing'][('gap' === $property ? 'blockGap' : $property)] = $presetValue('spacing', $value);
            if ('body' === $target) $styles = $destination; else $styles['elements'][$element] = $destination;
        }
        // Authored CSS owns every gap in a materialized static site. Without an
        // explicit blockGap the block editor inherits WordPress's default 24px
        // layout gap (`:root :where(.is-layout-flow) > *`), which the frontend
        // never emits, so the same markup renders taller in the editor canvas.
        // The explicit boolean false (not a length) is load-bearing: WordPress
        // core only emits layout gap CSS when
        // `isset( $this->theme_json['settings']['spacing']['blockGap'] )`
        // (WP_Theme_JSON::get_layout_styles() and
        // wp_render_layout_support_flag()), and without the setting it falls
        // back to a 0.5em gap, silently discarding every per-block
        // style.spacing.blockGap value the blocks already carry. A string
        // styles value would additionally make core serialize
        // `:root :where(.is-layout-flow) > *` margin rules at 0-1-0
        // specificity that clobber authored element-level child spacing, so
        // the styles default stays a false that suppresses global gap output
        // while the settings opt-in below keeps per-block gap serialization
        // and the editor gap control enabled.
        if (!isset($styles['spacing']['blockGap'])) $styles['spacing']['blockGap'] = false;
        $settings['spacing']['blockGap'] = true;
        // Core leaves the margin, padding, border, line height, link color and
        // position controls off unless a theme opts in, so an imported page
        // could not be restyled in the editor. The opt-in only fills settings
        // the theme has not set: blockGap above is already explicit, so it
        // does not change which layout gap CSS core emits.
        $settings['appearanceTools'] = true;
        // Authored CSS also owns root padding that is not projected (a
        // shorthand, a responsive override, a calc()). WordPress's own
        // theme.json sets `styles.spacing.padding` to 0px on every side, and
        // core prints it as `body{padding-top:0px;…}` in the global styles
        // stylesheet, after the source stylesheet and at the same 0-0-1
        // specificity as an authored `body` rule, so it silently replaces the
        // source's padding. Root styles have no responsive states, so the
        // source value cannot move into Global Styles faithfully. Empty sides
        // override core's default in the theme.json merge, and core
        // (WP_Theme_JSON::compute_style_properties()) and the editor's style
        // engine skip empty values, so no root padding rule is printed and
        // the source cascade stands.
        if (!isset($styles['spacing']['padding'])) $styles['spacing']['padding'] = array('top' => '', 'right' => '', 'bottom' => '', 'left' => '');
        // The source's dominant responsive breakpoints ride alongside the other
        // projected settings. WordPress 7.1 turns them into the `@mobile` and
        // `@tablet` style-state media queries
        // (WP_Theme_JSON::get_viewport_media_queries()), so core layout states
        // and viewport-scoped block styles switch where the source's layouts
        // switch instead of at the stock 480px/782px defaults. Absent keys keep
        // those defaults: sanitize_viewport_settings() falls back per key and
        // drops a tablet that is not larger than mobile.
        if (array() !== $viewport) $settings['viewport'] = $viewport;
        return array('version' => 3, 'settings' => $settings, 'styles' => $styles);
    }

    private function systemValue(DesignSystem $system, string $type, string $value): string
    {
        $slug = match ($type) {
            'color' => $system->colorSlug($value),
            'font-family' => $system->fontFamilySlug($value),
            'font-size' => $system->fontSizeSlug($value),
            default => $system->spacingSlug($value),
        };
        return null === $slug ? $value : 'var:preset|' . $type . '|' . $slug;
    }

    /** @param array<string,string> $presets */
    private function presetValue(array $presets, string $value, string $type): string { return isset($presets[$value]) ? 'var:preset|' . $type . '|' . $presets[$value] : $value; }
    /**
     * Whether a font-family stack leads with a typeface, quote-, escape-
     * and case-insensitively. WordPress registers every fontFace of a preset under
     * its stack's first family, so only that family's faces may attach.
     */
    private static function stackLeadsWithFamily(string $stack, string $family): bool
    {
        return '' !== $family && 0 === strcasecmp(CssFontFamily::names($stack)[0] ?? '', $family);
    }
    private function hashedPresetSlug(string $group, string $value): string
    {
        $digest = substr(hash('sha256', strtolower($value)), 0, 10);
        return $group . '-' . (preg_replace('/(?<=\d)(?=[a-f])|(?<=[a-f])(?=\d)/', '-', $digest) ?? $digest);
    }
}
