<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Closure;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

/**
 * Final identity of generated control classes, after all support families have
 * contributed their rules. Source-selector markers are provisional bindings,
 * not the identity of the CSS we publish.
 *
 * A declaration address includes the selector surface (wrapper, descendant,
 * pseudo state), enclosing conditions and rule order. Equal base declarations
 * alone must not alias controls with different hover or responsive rules.
 */
final class DeclarationAddressedClasses
{
    /**
     * Control, semantic and RichText markers stand for one carrier each, so a
     * repeated source element under a positional or descendant author rule
     * otherwise enumerates one arm per carrier. Carriers whose every rule
     * arm, declaration, condition and order agree match exactly the same
     * rules, so they share one address and each rule keeps one arm for them.
     * A marker inside JSON-escaped label HTML follows `\u0022`, so the leading
     * boundary admits a digit before it.
     */
    private const PATTERN = '/(?<![A-Za-z_-])blocks-engine-(?:control|native-button|richtext|semantic)-[a-f0-9]{12}-[0-9]+\b/';

    /** @param list<array<string, mixed>> $stylesheets @return array<string, string> */
    public function replacements(array $stylesheets): array
    {
        $records = array();
        // Sheets restate the same arm for other declarations, conditions and
        // surfaces, and an arm can list many carriers: derive each arm once.
        $surfaces = array();
        /** @var array<string, list<string>> $arms The arms of each selector list, which sheets repeat too. */
        $arms = array();
        // Peers in one list share their record text; hold each text once.
        $texts = array();
        $transformer = new CssStylesheetTransformer();
        foreach ($stylesheets as $stylesheet) {
            $context = array(
                (string) ($stylesheet['stylesheet_placement'] ?? 'author'),
                (string) ($stylesheet['stylesheet_target'] ?? 'both'),
                (string) ($stylesheet['media'] ?? ''),
                (string) ($stylesheet['type'] ?? ''),
            );
            $transformer->visitStyleRules((string) $stylesheet['content'], static function (string $selector, string $body, array $parents) use (&$records, &$surfaces, &$arms, &$texts, $context): void {
                // Only a rule naming a provisional identity contributes one. The
                // capture's own attributes start with the same words.
                if (!str_contains($selector, 'blocks-engine-') || 1 !== preg_match(self::PATTERN, $selector)) return;
                $declarations = self::declarations($body);
                // Expand cascade-equivalent marker alternatives only for identity;
                // published selectors and their specificity remain untouched.
                if (!isset($arms[$selector])) {
                    $expanded = CssSelectorListCompactor::expand($selector);
                    $arms[$selector] = array_map('trim', CssStylesheetTransformer::splitSelectorList($expanded) ?? array($expanded));
                }
                foreach ($arms[$selector] as $arm) {
                    foreach ($surfaces[$arm] ??= self::surfaces($arm, $texts) as $marker => $surface) {
                        $record = json_encode(array($context, $parents, $surface, $declarations), JSON_THROW_ON_ERROR);
                        $records[$marker][] = $texts[$record] ??= $record;
                    }
                }
            });
        }
        $replacements = array();
        foreach ($records as $marker => $rules) {
            // Keep competing rule order, including A/B/A overrides. Sorting
            // or treating these records as an unordered set changes CSS. An
            // earlier copy of a rule restated verbatim later (same context,
            // surface and declarations) never wins against that copy, so only
            // the last copy is identity: a route stylesheet repeating a shared
            // rule otherwise renames the same carrier on that route alone.
            $signature = implode("\n", array_intersect_key($rules, array_flip(array_flip($rules))));
            preg_match('/^blocks-engine-(control|native-button|richtext|semantic)-/', $marker, $kind);
            $replacements[$marker] = 'blocks-engine-' . $kind[1] . '-' . substr(hash('sha256', $signature), 0, 12) . '-0';
        }
        return $replacements;
    }

    /**
     * Each provisional identity the arm names, with the arm as that control's
     * surface.
     *
     * @param array<string, string> $texts
     * @return array<string, string>
     */
    private static function surfaces(string $arm, array &$texts): array
    {
        preg_match_all(self::PATTERN, $arm, $matches);
        $surfaces = array();
        foreach (array_unique($matches[0]) as $marker) {
            $surface = self::peerNeutral(str_replace($marker, '__control__', $arm));
            $surfaces[$marker] = $texts[$surface] ??= $surface;
        }
        return $surfaces;
    }

    /**
     * The surface with every `:is()`/`:where()` list on the control's path
     * reduced to the control's own alternatives and any added specificity.
     * If the weight cannot be read, keep the sibling text, with provisional
     * sibling carriers named by kind only.
     *
     * A carrier inside a nested list the compactor cannot expand (an outer
     * list mixes specificities) otherwise takes every sibling alternative's
     * provisional name, count and position into its address. One
     * route-specific sibling then renames every carrier in the list, so the
     * same control gets a new class on every page and every rule naming it is
     * repeated per page. An element matching its own alternative matches the
     * list whatever its siblings are named, how often they repeat or in what
     * order, and a list weighs as its most specific alternative, which
     * neither names nor duplicates change. Only lists reached through other
     * lists are reduced: under `:not()`, `:has()` or any other function a
     * sibling decides which elements match, so that text is kept verbatim, as
     * are carriers in the control's own branch.
     */
    private static function peerNeutral(string $surface): string
    {
        if (!str_contains($surface, ',') || !preg_match('/:(?:is|where|matches|-webkit-any|-moz-any)\(/i', $surface)) return $surface;
        return self::reduceAlternatives($surface) ?? $surface;
    }

    private static function reduceAlternatives(string $selector): ?string
    {
        $groups = self::alternativeGroups($selector);
        if (null === $groups) return null;
        // Outermost lists first; rewrite right to left so offsets hold.
        $outer = array_filter($groups, static fn (array $group): bool => 0 === $group['depth']);
        foreach (array_reverse($outer) as $group) {
            $content = substr($selector, $group['start'] + 1, $group['end'] - $group['start'] - 1);
            if (!$group['list'] || !str_contains($content, '__control__')) continue;
            $own = array();
            $originalOwn = array();
            $siblings = array();
            $from = 0;
            foreach (array_merge($group['commas'], array($group['end'])) as $comma) {
                $alternative = substr($content, $from, $comma - $group['start'] - 1 - $from);
                $from = $comma - $group['start'];
                if (str_contains($alternative, '__control__')) {
                    $reduced = self::reduceAlternatives($alternative);
                    if (null === $reduced) return null;
                    $own[] = $reduced;
                    $originalOwn[] = trim($alternative);
                    continue;
                }
                $siblings[] = trim($alternative);
            }
            // Weigh original alternatives, not identity strings that may
            // already contain an inner list's synthetic specificity token.
            $weight = self::siblingWeight(substr($selector, max(0, $group['start'] - 6), min(6, $group['start'])), $originalOwn, $siblings);
            if (null !== $weight) {
                $siblings = $weight;
            } else {
                $siblings = array_map(static fn (string $alternative): string => preg_replace_callback(
                    self::PATTERN,
                    static fn (array $match): string => preg_replace('/-[a-f0-9]{12}-[0-9]+$/', '-__peer__', $match[0]) ?? $match[0],
                    $alternative
                ) ?? $alternative, $siblings);
                $siblings = array_values(array_unique($siblings));
                sort($siblings, SORT_STRING);
            }
            $selector = substr_replace($selector, implode(',', array_merge($own, $siblings)), $group['start'] + 1, $group['end'] - $group['start'] - 1);
        }
        return $selector;
    }

    /**
     * What sibling alternatives add to a list the control already matches
     * through its own: nothing under `:where()`, and under `:is()` only the
     * specificity of the list's most specific alternative. A route that
     * gathers a different set of other selectors into the same generated
     * list (an editor restatement of every rule that hides an element) then
     * leaves the control's address alone unless it changes that weight.
     * Null keeps the siblings' text when an alternative cannot be weighed.
     *
     * @param list<string> $own
     * @param list<string> $siblings
     * @return list<string>|null
     */
    private static function siblingWeight(string $before, array $own, array $siblings): ?array
    {
        if (array() === $siblings || ':where' === strtolower($before)) return array();
        $ownWeight = self::listWeight($own);
        $siblingWeight = self::listWeight($siblings);
        if (null === $ownWeight || null === $siblingWeight) return null;
        return $siblingWeight > $ownWeight ? array('__specificity(' . implode(',', $siblingWeight) . ')__') : array();
    }

    /** @param list<string> $alternatives @return array{int, int, int}|null */
    private static function listWeight(array $alternatives): ?array
    {
        $weight = array(0, 0, 0);
        foreach ($alternatives as $alternative) {
            // A bare pseudo-class weighs as a class even if the matcher cannot
            // evaluate it. Count consecutive states separately rather than as
            // one matcher suffix, and leave quoted attributes and comments alone.
            if (str_contains($alternative, '\\')) return null;
            $normalized = preg_replace(
                '~(?:"[^"]*"|\'[^\']*\'|/\*.*?\*/)(*SKIP)(*F)|(?<!:):(?!before\b|after\b|first-line\b|first-letter\b)[a-z-][a-z0-9_-]*+(?![\w(\x80-\xff-])~is',
                '.blocks-engine-pseudo-class',
                $alternative
            );
            if (null === $normalized) return null;
            $parsed = CssSelectorMatcher::parse($normalized);
            if (!$parsed['supported']) return null;
            $weight = max($weight, array_values(CssSelectorMatcher::specificityCounts($parsed)));
        }
        return $weight;
    }

    /**
     * Parenthesized groups in opening order, each with its nesting depth,
     * top-level comma offsets and whether its alternatives are interchangeable
     * (`:is()`, `:where()`). Quoted strings and escapes are not structure.
     * @return list<array{start: int, end: int, depth: int, list: bool, commas: list<int>}>|null
     */
    private static function alternativeGroups(string $selector): ?array
    {
        $groups = array();
        $stack = array();
        $quote = '';
        $length = strlen($selector);
        for ($offset = 0; $offset < $length; ++$offset) {
            // Only these bytes are structure; skip the run before the next one.
            $offset += strcspn($selector, '' === $quote ? '\\"\'(),' : '\\' . $quote, $offset);
            if ($offset >= $length) break;
            $character = $selector[$offset];
            if ('\\' === $character) {
                ++$offset;
                continue;
            }
            if ('' !== $quote) {
                $quote = '';
                continue;
            }
            if ('"' === $character || "'" === $character) {
                $quote = $character;
            } elseif ('(' === $character) {
                $list = (bool) preg_match('/:(?:is|where|matches|-webkit-any|-moz-any)$/i', substr($selector, max(0, $offset - 12), min($offset, 12)));
                $groups[] = array('start' => $offset, 'end' => $length, 'depth' => count($stack), 'list' => $list, 'commas' => array());
                $stack[] = count($groups) - 1;
            } elseif (')' === $character) {
                if (array() === $stack) return null;
                $groups[array_pop($stack)]['end'] = $offset;
            } elseif (',' === $character && array() !== $stack) {
                $groups[end($stack)]['commas'][] = $offset;
            }
        }
        return '' === $quote && array() === $stack ? $groups : null;
    }

    /**
     * Rebase exact binding positions and occurrences after formerly distinct
     * controls coalesce. Use the original position, never a first-match search.
     * @param array<string|int, mixed> $value
     * @param array<string, string> $replacements
     * @return array<string|int, mixed>
     */
    public function rewriteBindings(array $value, string $markup, array $replacements): array
    {
        $rewritten = $this->rewrite($value, $replacements);
        $finalMarkup = $this->rewrite($markup, $replacements);
        $rewriteMarkup = $this->rewriter($replacements);
        $rebase = function (array &$item, array $original) use (&$rebase, $markup, $finalMarkup, $rewriteMarkup): void {
            $position = $original['position'] ?? null;
            if ('generic/block-binding/v1' === ($original['schema'] ?? null) && is_array($position) && isset($original['search_block_markup'])) {
                $offset = strlen($rewriteMarkup(substr($markup, 0, $position['offset'])));
                $search = $item['search_block_markup'];
                $item['position']['offset'] = $offset;
                $item['position']['length'] = strlen($search);
                $item['occurrence'] = substr_count(substr($finalMarkup, 0, $offset + strlen($search)), $search);
            }
            foreach ($original as $key => $child) {
                if (is_array($child) && is_array($item[$key] ?? null)) $rebase($item[$key], $child);
            }
        };
        $rebase($rewritten, $value);
        return $rewritten;
    }

    /**
     * Generated stylesheet paths address the published bytes, not provisional
     * control bindings. Include paths in the same rewrite as all their users.
     * @param array<string, array<string, mixed>> $assets
     * @param array<string, string> $replacements
     * @return array<string, string>
     */
    public function assetPathReplacements(array $assets, array $replacements): array
    {
        $paths = array();
        foreach ($assets as $asset) {
            if (!self::isContentAddressedStylesheet($asset)) continue;
            $content = $this->deduplicateMarkerArms($this->rewrite($asset['content'], $replacements));
            $path = $asset['path'];
            $paths[$path] = substr($path, 0, -20) . substr(hash('sha256', $content), 0, 16) . '.css';
        }
        return $paths;
    }

    /** @param array<string, mixed> $asset */
    private static function isContentAddressedStylesheet(array $asset): bool
    {
        return 'css' === ($asset['kind'] ?? '')
            && '' === ($asset['source_path'] ?? '')
            && is_string($asset['content'] ?? null)
            && str_ends_with((string) ($asset['path'] ?? ''), '-' . substr(hash('sha256', $asset['content']), 0, 16) . '.css');
    }

    /**
     * Normalize declaration syntax, not semantics: preserve fallback and
     * shorthand order, custom-property case, strings and !important.
     * @return list<string>
     */
    private static function declarations(string $body): array
    {
        $result = array();
        $properties = array();
        $ordered = false;
        foreach (CssValueSplitter::splitTopLevel($body, array(';')) as $declaration) {
            $colon = strpos($declaration, ':');
            if (false === $colon) {
                $result[] = $declaration;
                $ordered = true;
                continue;
            }
            $property = trim(substr($declaration, 0, $colon));
            if (!str_starts_with($property, '--')) $property = strtolower($property);
            $normalized = $property . ':' . trim(substr($declaration, $colon + 1));
            $result[] = $normalized;
            // Only these independent longhands are known to commute. Do not
            // sort arbitrary CSS: shorthands, logical sides and fallbacks can
            // override each other even when their property names differ.
            if (!in_array($property, array('color', 'background-color', 'opacity', 'border-radius', 'padding', 'margin'), true) || isset($properties[$property])) $ordered = true;
            $properties[$property] = $normalized;
        }
        if ($ordered) return $result;
        ksort($properties, SORT_STRING);
        return array_values($properties);
    }

    /**
     * Rewrite all compilation facts together: markup, block attributes,
     * provenance, projections and assets must never disagree about identity.
     * @param array<string, string> $replacements
     */
    public function rewrite(mixed $value, array $replacements): mixed
    {
        return $this->rewriter($replacements)($value);
    }

    /**
     * {@see rewrite()} with the replacement map partitioned once, for a
     * caller that rewrites many values against the same map.
     *
     * @param array<string, string> $replacements
     * @return Closure(mixed): mixed
     */
    private function rewriter(array $replacements): Closure
    {
        $paths = array_filter($replacements, static fn (string $key): bool => str_starts_with($key, 'assets/css/'), ARRAY_FILTER_USE_KEY);
        // Replacement keys are provisional identities and stylesheet paths;
        // a key without either prefix cannot change and skips strtr().
        $prefixedKeys = array() === array_filter(array_keys($replacements), static fn (int|string $key): bool => ! str_contains((string) $key, 'blocks-engine-') && ! str_contains((string) $key, 'be-inline-geometry-') && ! str_contains((string) $key, 'assets/css/'));
        return fn (mixed $value): mixed => $this->rewriteValue($value, $replacements, $paths, $prefixedKeys);
    }

    /** @param array<string, string> $replacements */
    private static function rewriteKey(string $key, array $replacements, bool $prefixedKeys): string
    {
        if (array() === $replacements || ($prefixedKeys && ! str_contains($key, 'blocks-engine-') && ! str_contains($key, 'be-inline-geometry-') && ! str_contains($key, 'assets/css/'))) {
            return $key;
        }
        return strtr($key, $replacements);
    }

    /** Coalesced identities must not leave repeated alternatives in published CSS. */
    private function deduplicateMarkerArms(string $css): string
    {
        if (!str_contains($css, 'blocks-engine-control-')) return $css;
        return (new CssStylesheetTransformer())->transformStyleRules($css, static function (string $selector, string $body): string {
            if (!str_contains($selector, 'blocks-engine-control-')) return $selector . '{' . $body . '}';
            $arms = CssStylesheetTransformer::splitSelectorList(CssSelectorListCompactor::expand($selector));
            return CssSelectorListCompactor::compact(implode(',', array_values(array_unique($arms ?? array($selector))))) . '{' . $body . '}';
        });
    }

    /**
     * Partition the replacement map once, not once per scalar compilation fact.
     * @param array<string, string> $replacements
     * @param array<string, string> $paths
     */
    private function rewriteValue(mixed $value, array $replacements, array $paths, bool $prefixedKeys): mixed
    {
        if (is_string($value)) {
            // Every provisional identity contains the literal prefix.
            if (array() !== $replacements && str_contains($value, 'blocks-engine-')) {
                $value = preg_replace_callback(self::PATTERN, static fn (array $match): string => $replacements[$match[0]] ?? $match[0], $value) ?? $value;
            }
            if (array() !== $replacements && str_contains($value, 'be-inline-geometry-')) {
                $value = preg_replace_callback('/be-inline-geometry-[a-f0-9]{16}\b/', static fn (array $match): string => $replacements[$match[0]] ?? $match[0], $value) ?? $value;
                // Two carriers of one element can publish one address, as when a
                // link and its image state the same display.
                do {
                    $value = preg_replace('/(?<![\w-])(be-inline-geometry-[a-f0-9]{16})(?![\w-])((?:\s+[^\s"\'<>{}\\\\]+)*?)\s+\1(?![\w-])/', '$1$2', $value, -1, $repeated) ?? $value;
                } while ($repeated > 0);
            }
            return str_contains($value, 'assets/css/') ? strtr($value, $paths) : $value;
        }
        if (!is_array($value)) return $value;
        $originalContent = $value['content'] ?? null;
        $contentAddressed = self::isContentAddressedStylesheet($value);
        $rewritten = array();
        foreach ($value as $key => $item) {
            $rewritten[is_string($key) ? self::rewriteKey($key, $replacements, $prefixedKeys) : $key] = $this->rewriteValue($item, $replacements, $paths, $prefixedKeys);
        }
        $value = $rewritten;
        if ('css' === ($value['kind'] ?? '') && is_string($value['content'] ?? null)) {
            $value['content'] = $this->deduplicateMarkerArms($value['content']);
        }
        if (is_string($originalContent) && $originalContent !== $value['content']) {
            if (isset($value['bytes'])) $value['bytes'] = strlen($value['content']);
            foreach (array('hash', 'content_hash') as $key) {
                if (isset($value[$key])) $value[$key] = hash('sha256', $value['content']);
            }
            if ($contentAddressed) $value['source_hash'] = hash('sha256', $value['content']);
        }
        return $value;
    }
}
