<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function strlen;

/**
 * Safely visits style-rule selector preludes without parsing or reserializing CSS.
 */
final class CssStylesheetTransformer
{
    private CssRuleTreeCache $localTrees;

    /** @var \WeakMap<CssRuleTree, array<int, list<array{start: int, boundary: int, end: int, prelude: string, body: string, kind: int}>>> */
    private \WeakMap $renderScopes;

    public function __construct()
    {
        $this->localTrees = new CssRuleTreeCache();
        $this->renderScopes = new \WeakMap();
    }

    private function tree(string $css): CssRuleTree
    {
        return CssRuleTreeCache::parse($css, $this->localTrees);
    }

    /**
     * Transform selector preludes in style rules, retaining all other source bytes.
     *
     * The callback receives the complete prelude, including its original whitespace
     * and comments, and must return its replacement. It may optionally return a
     * list of prelude/body pairs when a caller needs to split one source rule.
     * Ancestor at-rule preludes carry no author comments, as in
     * {@see self::visitStyleRules()}: a comment before an at-rule is not part
     * of its condition.
     *
     * @param callable(string, string, list<string>): string|list<array{prelude: string, body: string}> $transformSelectorPrelude
     */
    public function transform(string $stylesheet, callable $transformSelectorPrelude): string
    {
        $tree = $this->tree($stylesheet);
        if ( ! $tree->recoverable ) {
            return $stylesheet;
        }
        return $this->renderTree($tree, -1, $transformSelectorPrelude, null, array());
    }

    /**
     * Transform complete style rules while retaining at-rule nesting.
     * Ancestor at-rule preludes carry no author comments, as in
     * {@see self::visitStyleRules()}.
     *
     * @param callable(string, string): string $transformStyleRule
     */
    public function transformStyleRules(string $stylesheet, callable $transformStyleRule): string
    {
        $tree = $this->tree($stylesheet);
        if ( ! $tree->recoverable ) {
            return $stylesheet;
        }
        return $this->renderTree($tree, -1, static fn (string $prelude): string => $prelude, $transformStyleRule, array());
    }

    /**
     * Separate declaration runs from nested rules without interpreting values.
     * Custom-property blocks belong to their declaration, not CSS nesting.
     *
     * @return list<array{declarations: string}|array{prelude: string, body: string, at_rule: string}>
     */
    public function splitStyleRuleBody(string $body): array
    {
        $tree = $this->tree($body);
        if ( ! $tree->wellFormed ) {
            return array(array('declarations' => $body));
        }
        $parts = array();
        $start = 0;
        foreach ($tree->rules() as $rule) {
            ['start' => $offset, 'boundary' => $boundary, 'end' => $end] = $rule;
            if (';' === $body[$boundary]) continue;
            $prelude = substr($body, $offset, $boundary - $offset);
            if ( preg_match('/^(?:\s|\/\*.*?\*\/)*--[^\s:]+\s*:/s', $prelude) ) {
                continue;
            }
            $declarations = substr($body, $start, $offset - $start);
            if ( '' !== trim($declarations) ) {
                $parts[] = array('declarations' => $declarations);
            }
            $parts[] = array(
                'prelude' => $prelude,
                'body' => substr($body, $boundary + 1, $end - $boundary - 1),
                'at_rule' => $this->isAtRule($prelude) ? self::atRuleName($prelude) : '',
            );
            $start = $end + 1;
        }
        if ( $start < strlen($body) ) {
            $parts[] = array('declarations' => substr($body, $start));
        }
        return $parts;
    }

    /**
     * Visit every style rule with its enclosing safe-to-walk at-rules.
     *
     * Visited preludes and ancestor at-rule preludes carry no author comments:
     * a comment before a rule, between rules or inside a selector list is not
     * part of any selector, so a consumer that writes a selector or condition
     * back into a stylesheet never copies one.
     *
     * @param callable(string, string, list<string>): void $visitStyleRule
     */
    public function visitStyleRules(string $stylesheet, callable $visitStyleRule): void
    {
        $this->visitRules($stylesheet, $visitStyleRule, null, array());
    }

    /**
     * Visit style rules and keyframes during one stylesheet traversal.
     *
     * @param callable(string, string, list<string>): void $visitStyleRule
     * @param callable(string, string): void $visitKeyframes
     */
    public function visitStyleAndKeyframeRules(string $stylesheet, callable $visitStyleRule, callable $visitKeyframes): void
    {
        $this->visitRules($stylesheet, $visitStyleRule, $visitKeyframes, array());
    }

    /**
     * Visit every `@keyframes` rule with its animation name and its raw body.
     *
     * `visitStyleRules()` deliberately stops at `@keyframes`: its children are
     * offsets, not selectors. A caller that needs to know what state an
     * animation starts and ends in has to read them, so they are surfaced here
     * rather than by re-scanning the stylesheet with a regular expression.
     * Prefixed variants (`@-webkit-keyframes`) report the same name.
     *
     * @param callable(string, string): void $visitKeyframes
     */
    public function visitKeyframeRules(string $stylesheet, callable $visitKeyframes): void
    {
        $this->visitRules($stylesheet, null, $visitKeyframes, array());
    }

    /**
     * The stylesheet without rules a later identical rule in the same
     * conditional groups repeats: the later copy wins wherever the earlier
     * one would, so the cascade is unchanged. Nor does it keep a style rule
     * a later one restates in full ({@see withoutDominatedUnits()}), nor a
     * style rule that declares nothing ({@see withoutEmptyStyleRules()}), nor a
     * layer statement that orders nothing ({@see withoutRepeatedLayerStatements()}).
     * Malformed input is returned unchanged.
     */
    public function compactStylesheet(string $css): string
    {
        $tree = $this->tree($css);
        if ( ! $tree->wellFormed ) {
            return $css;
        }
        $units = array();
        $this->collectTreeUnits($tree, -1, array(), $units);
        unset($tree);
        return $this->serializeRuleUnits($this->withoutDominatedUnits($this->withoutEarlierDuplicates(array($this->withoutRepeatedLayerStatements($this->withoutEmptyStyleRules($units))))));
    }

    /**
     * The units without `@layer a, b;` statements whose every layer an earlier
     * unit already named: a layer takes its order from its first name, so the
     * statement changes nothing. Sheets joined from many sources each bring
     * one. A name inside a conditional group may never be reached, so it does
     * not stand in for a later statement.
     *
     * @param list<array{context: list<string>, text: string, dedupable: bool}> $units
     * @return list<array{context: list<string>, text: string, dedupable: bool}>
     */
    private function withoutRepeatedLayerStatements(array $units): array
    {
        $ordered = array();
        $kept = array();
        foreach ( $units as $unit ) {
            $names = self::layerNames($unit);
            if ( array() !== $names ) {
                if ( 1 === preg_match('/^\s*@layer\s[^{}\/]+;\s*$/i', $unit['text']) && array() === array_diff($names, $ordered) ) {
                    continue;
                }
                if ( array() === array_filter($unit['context'], static fn(string $prelude): bool => 'layer' !== self::atRuleName($prelude)) ) {
                    array_push($ordered, ...$names);
                }
            }
            $kept[] = $unit;
        }
        return $kept;
    }

    /**
     * The units without style rules whose block declares nothing. Projection
     * empties a rule when it routes every declaration to another carrier (an
     * inline-style guard, a native attribute); the empty rule styles no
     * element, yet ships its selector. A rule that first names a cascade
     * layer keeps the layer's order, and a leading comment (a license) stays.
     *
     * @param list<array{context: list<string>, text: string, dedupable: bool}> $units
     * @return list<array{context: list<string>, text: string, dedupable: bool}>
     */
    private function withoutEmptyStyleRules(array $units): array
    {
        $named = array();
        $kept = array();
        foreach ( $units as $unit ) {
            $origin = false;
            foreach ( self::layerNames($unit) as $name ) {
                if ( ! isset($named[ $name ]) ) {
                    $named[ $name ] = true;
                    $origin = true;
                }
            }
            if ( ! $origin && ! str_contains($unit['text'], '/*') && 1 === preg_match('/^\s*[^{}@\s][^{}]*\{\s*\}\s*$/', $unit['text']) ) {
                continue;
            }
            $kept[] = $unit;
        }
        return $kept;
    }

    /**
     * The units without each style rule a later rule in the same conditional
     * groups makes inert: the later rule selects at least every arm of the
     * earlier one and repeats each of its declarations. For any element the
     * earlier rule matches, the later one matches with at least the same
     * specificity, later in the cascade, setting every property the earlier
     * one sets, so the earlier rule never decides a computed value.
     * Projection emits such pairs when a source rule's subjects are restated
     * for several native carriers (a reset's image arms, say). A later rule
     * whose extra arms a browser could reject as a whole (vendor pseudos,
     * `:has()`) does not stand in for the earlier one.
     *
     * @param list<array{context: list<string>, text: string, dedupable: bool}> $units
     * @return list<array{context: list<string>, text: string, dedupable: bool}>
     */
    private function withoutDominatedUnits(array $units): array
    {
        $rules = array();
        $byArm = array();
        foreach ( $units as $index => $unit ) {
            $rule = $this->dominanceRule($unit);
            if ( null === $rule ) {
                continue;
            }
            $rules[ $index ] = $rule;
            foreach ( array_keys($rule['arms']) as $arm ) {
                $byArm[ $rule['context'] . "\0" . $arm ][] = $index;
            }
        }
        $dropped = false;
        foreach ( $rules as $index => $rule ) {
            $first = (string) array_key_first($rule['arms']);
            foreach ( $byArm[ $rule['context'] . "\0" . $first ] ?? array() as $later ) {
                if ( $later <= $index ) {
                    continue;
                }
                $other = $rules[ $later ];
                if ( array() !== array_diff_key($rule['arms'], $other['arms']) || array() !== array_diff_key($rule['declarations'], $other['declarations']) ) {
                    continue;
                }
                foreach ( array_keys(array_diff_key($other['arms'], $rule['arms'])) as $extra ) {
                    if ( preg_match('/::?-|:has\(/i', (string) $extra) ) {
                        continue 2;
                    }
                }
                unset($units[ $index ]);
                $dropped = true;
                break;
            }
        }
        return $dropped ? array_values($units) : $units;
    }

    /**
     * The stylesheet without each selector arm a later rule in the same
     * conditional groups restates: the later rule has that arm, or a form
     * of it with one or all of its zero-weight restrictions removed
     * ({@see CssSelectorListCompactor::coveringForms()}), and repeats every
     * declaration of the earlier rule. For any element the dropped arm
     * matches, the later rule matches with the same specificity, later in
     * the cascade, setting every property the earlier rule sets, so that arm
     * never decides a computed value. A rule left with no arm is dropped.
     * {@see withoutDominatedUnits()} only drops a whole rule; this drops the
     * arms a later rule restates even when the rest of the list stays, as it
     * does once a route's decided gates leave two route variants of one
     * source rule spelling the same arm. A later rule a browser could reject
     * as a whole (vendor pseudos, `:has()`) stands in for nothing, and an
     * arm a browser could reject is never dropped, so no list changes
     * validity. Malformed input is returned unchanged.
     *
     * $later holds what stylesheets that always follow this one state
     * ({@see statedArms()}): an arm they restate is as dead as one restated here.
     *
     * @param array<string, list<array<string, true>>> $later
     */
    public function withoutRestatedArms(string $css, array $later = array()): string
    {
        if ( ( ! str_contains($css, ',') && array() === $later ) || ! $this->isWellFormedStylesheet($css) ) {
            return $css;
        }
        $units = array();
        $this->collectRuleUnits($css, array(), $units);
        $changed = false;
        for ( $index = count($units) - 1; $index >= 0; --$index ) {
            $rule = $this->restatableRule($units[ $index ]);
            if ( null === $rule ) {
                continue;
            }
            $kept = array();
            foreach ( $rule['arms'] as $arm ) {
                $restated = false;
                if ( 1 !== preg_match('/::?-|:has\(/i', $arm) ) {
                    foreach ( CssSelectorListCompactor::coveringForms($arm) as $form ) {
                        foreach ( $later[ $rule['context'] . "\0" . $form ] ?? array() as $declarations ) {
                            if ( array() === array_diff_key($rule['declarations'], $declarations) ) {
                                $restated = true;
                                break 2;
                            }
                        }
                    }
                }
                if ( ! $restated ) {
                    $kept[] = $arm;
                }
            }
            if ( count($kept) !== count($rule['arms']) ) {
                $changed = true;
                $units[ $index ]['text'] = array() === $kept ? '' : $rule['lead'] . implode(',', $kept) . $rule['block'];
            }
            if ( $rule['safe'] ) {
                foreach ( $kept as $arm ) {
                    $canonical = CssSelectorListCompactor::coveringForms($arm)[0] ?? null;
                    if ( null !== $canonical ) {
                        $later[ $rule['context'] . "\0" . $canonical ][] = $rule['declarations'];
                    }
                }
            }
        }
        if ( ! $changed ) {
            return $css;
        }
        return $this->serializeRuleUnits(array_values(array_filter($units, static fn(array $unit): bool => '' !== $unit['text'])));
    }

    /**
     * The stylesheet without the declarations later rules always override:
     * for every arm of the rule, a later rule in conditional groups that hold
     * wherever its own do has that arm and sets the same property to a value
     * no browser drops ({@see ShadowedDeclarationPruner::alwaysAccepted()}),
     * at no lower importance. Any element the arm matches takes the later
     * value first, at the same specificity, so the earlier one never decides
     * a computed value, whatever other rules say. A later rule a browser
     * could reject as a whole for a pseudo the earlier rule does not use
     * overrides nothing. A rule left without declarations goes too.
     * Malformed input is returned unchanged.
     */
    public function withoutOverriddenDeclarations(string $css): string
    {
        if ( ! $this->isWellFormedStylesheet($css) ) {
            return $css;
        }
        $units = array();
        $this->collectRuleUnits($css, array(), $units);
        // arm, property, conditional groups => the later rules' groups, uncommon
        // pseudos, and the values they set by importance ('' for always accepted).
        $later = array();
        $changed = false;
        for ( $index = count($units) - 1; $index >= 0; --$index ) {
            $unit = $units[ $index ];
            $parts = $this->repeatableDeclarationRuleParts($unit, true);
            if ( null === $parts ) {
                continue;
            }
            [$lead, $prelude, $body] = $parts;
            $arms = array_map(self::normalizedCss(...), self::splitSelectorList($prelude) ?? array());
            $pseudos = self::uncommonPseudoNames($prelude);
            $kept = array();
            $stated = array();
            $declarations = CssValueSplitter::splitTopLevel($body, array( ';' ));
            foreach ( $declarations as $declaration ) {
                $parsed = ShadowedDeclarationPruner::parsed($declaration);
                if ( null !== $parsed ) {
                    foreach ( $arms as $arm ) {
                        if ( ! self::overriddenBy($later[ $arm ][ $parsed['property'] ] ?? array(), $parsed, $unit['context'], $pseudos) ) {
                            $stated[] = $parsed;
                            $kept[] = $declaration;
                            continue 2;
                        }
                    }
                    continue;
                }
                $kept[] = $declaration;
            }
            if ( count($kept) !== count($declarations) ) {
                $changed = true;
                $units[ $index ]['text'] = array() === $kept ? $lead : $lead . $prelude . '{' . implode(';', $kept) . '}';
            }
            $group = implode("\0", $unit['context']) . "\0\0" . implode(',', $pseudos);
            foreach ( $stated as $parsed ) {
                $value = ShadowedDeclarationPruner::alwaysAccepted($parsed) ? '' : $parsed['value'];
                foreach ( $arms as $arm ) {
                    $entry = &$later[ $arm ][ $parsed['property'] ][ $group ];
                    $entry ??= array( 'context' => $unit['context'], 'pseudos' => $pseudos, 'values' => array() );
                    $entry['values'][ $value ] = ( $entry['values'][ $value ] ?? false ) || $parsed['important'];
                    unset($entry);
                }
            }
        }
        return $changed ? $this->serializeRuleUnits(array_values(array_filter($units, static fn (array $unit): bool => '' !== $unit['text']))) : $css;
    }

    /**
     * @param array<string, array{context: list<string>, pseudos: list<string>, values: array<string, bool>}> $later
     * @param array{property: string, value: string, important: bool} $declaration
     * @param list<string> $context
     * @param list<string> $pseudos
     */
    private static function overriddenBy(array $later, array $declaration, array $context, array $pseudos): bool
    {
        foreach ( $later as $entry ) {
            $important = $entry['values'][''] ?? null;
            if ( null === $important || ( $declaration['important'] && ! $important ) ) {
                $important = $entry['values'][ $declaration['value'] ] ?? null;
            }
            if ( null === $important || ( $declaration['important'] && ! $important ) || array() !== array_diff($entry['pseudos'], $pseudos) ) {
                continue;
            }
            if ( $entry['context'] === $context || ( self::onlyConditional($context) && self::onlyConditional($entry['context']) && self::contextImplies($context, $entry['context']) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The declaration sets a stylesheet states for each selector arm, by
     * conditional groups and canonical arm. Empty for a stylesheet with
     * layers, whose rules do not win by coming later, or malformed input.
     *
     * @return array<string, list<array<string, true>>>
     */
    public function statedArms(string $css): array
    {
        if ( 1 === preg_match('/@(?:layer|scope|namespace)\b/i', $css) || ! $this->isWellFormedStylesheet($css) ) {
            return array();
        }
        $units = array();
        $this->collectRuleUnits($css, array(), $units);
        $stated = array();
        foreach ( $units as $unit ) {
            $rule = $this->restatableRule($unit);
            foreach ( null === $rule || ! $rule['safe'] ? array() : $rule['arms'] as $arm ) {
                $canonical = CssSelectorListCompactor::coveringForms($arm)[0] ?? null;
                if ( null !== $canonical ) {
                    $stated[ $rule['context'] . "\0" . $canonical ][] = $rule['declarations'];
                }
            }
        }
        return $stated;
    }

    /**
     * A plain style rule's context key, leading comments, arms, declaration
     * block and declaration set, and whether a browser accepts its list
     * wherever it accepts each arm; null for anything else.
     *
     * @param array{context: list<string>, text: string, dedupable: bool} $unit
     * @return array{context: string, lead: string, arms: list<string>, block: string, declarations: array<string, true>, safe: bool}|null
     */
    private function restatableRule(array $unit): ?array
    {
        if ( null === $this->repeatableSelectorRuleKey($unit) ) {
            return null;
        }
        [$lead, $rule] = self::splitLeadingComments($unit['text']);
        if ( str_contains($rule, '/*') ) {
            return null;
        }
        $brace = (int) self::blockStart($rule);
        $arms = self::splitSelectorList(trim(substr($rule, 0, $brace)));
        if ( null === $arms || array() === $arms ) {
            return null;
        }
        $declarations = array();
        foreach ( CssValueSplitter::splitTopLevel(substr(rtrim($rule), $brace + 1, -1), array( ';' )) as $declaration ) {
            $declaration = self::normalizedCss($declaration);
            if ( '' !== $declaration ) {
                $declarations[ $declaration ] = true;
            }
        }
        if ( array() === $declarations ) {
            return null;
        }
        $arms = array_map('trim', $arms);
        return array(
            'context' => implode("\0", array_map(self::normalizedCss(...), $unit['context'])),
            'lead' => $lead,
            'arms' => $arms,
            'block' => substr($rule, $brace),
            'declarations' => $declarations,
            'safe' => 1 !== preg_match('/::?-|:has\(/i', implode(',', $arms)),
        );
    }

    /**
     * The rules two stylesheets state alike, and what is left of each, such
     * that the shared rules followed by either remainder give every element
     * the values that whole stylesheet gave it. A rule is shared only when
     * both state it in the same conditional groups and no rule it would move
     * ahead of, in either stylesheet, competes with it by source order alone. Null when nothing is shared, or when a stylesheet's
     * statements or layers tie its rules to their place.
     *
     * @return array{shared: string, first: string, second: string}|null
     */
    public function separateSharedRules(string $first, string $second): ?array
    {
        $sheets = array();
        foreach ( array( $first, $second ) as $side => $css ) {
            if ( 1 === preg_match('/@(?:charset|import|layer|namespace|scope)\b/i', $css) || ! $this->isWellFormedStylesheet($css) ) {
                return null;
            }
            $sheets[ $side ] = array();
            $this->collectRuleUnits($css, array(), $sheets[ $side ]);
            foreach ( $sheets[ $side ] as $unit ) {
                if ( ! $unit['dedupable'] ) {
                    return null;
                }
            }
        }
        $sheets = $this->withSharedArmsApart($sheets[0], $sheets[1]);
        $positions = array( array(), array() );
        foreach ( $sheets as $side => $units ) {
            $seen = array();
            foreach ( $units as $index => $unit ) {
                $key = self::statedRuleKey($unit);
                $seen[ $key ] = ( $seen[ $key ] ?? 0 ) + 1;
                $positions[ $side ][ $key . "\0" . $seen[ $key ] ] = $index;
            }
        }
        $twins = array();
        foreach ( $positions[0] as $key => $index ) {
            if ( isset($positions[1][ $key ]) ) {
                $twins[ $index ] = $positions[1][ $key ];
            }
        }
        // A rule restated for another carrier in both stylesheets leaves its
        // block behind in each: moving a short selector alone saves nothing.
        $restated = array( array(), array() );
        foreach ( $sheets as $side => $units ) {
            foreach ( array_diff_key($units, 0 === $side ? $twins : array_flip($twins)) as $unit ) {
                $restated[ $side ][ self::statedBlockKey($unit)[0] ] = true;
            }
        }
        $twins = array_filter($twins, static function (int $index) use ($sheets, $restated): bool {
            [$block, $longer] = self::statedBlockKey($sheets[0][ $index ]);
            return ! $longer || ! isset($restated[0][ $block ], $restated[1][ $block ]);
        }, ARRAY_FILTER_USE_KEY);
        if ( array() === $twins ) {
            return null;
        }

        // Where the second stylesheet weighs in on each cascade family.
        $facts = array_map($this->placeFacts(...), $sheets[1]);
        $unread = array_search(null, $facts, true);
        $places = array();
        foreach ( $facts as $index => $own ) {
            foreach ( $own['weights'] ?? array() as $weight => $true ) {
                foreach ( $own['declarations'] as $family => $values ) {
                    $places[ $weight . "\0" . $family ][ $index ] = $values;
                }
            }
        }
        $shared = $left = $competing = array();
        foreach ( $sheets[0] as $index => $unit ) {
            $own = $this->placeFacts($unit);
            if ( null === $own ) {
                // Nothing moves ahead of a rule whose place is not read.
                array_push($left, ...array_slice($sheets[0], $index));
                break;
            }
            $twin = $twins[ $index ] ?? null;
            $tied = null === $twin || ( false !== $unread && $unread < $twin );
            $keys = array();
            foreach ( $own['weights'] as $weight => $true ) {
                foreach ( $own['declarations'] as $family => $values ) {
                    $keys[ $weight . "\0" . $family ] = $values;
                }
            }
            foreach ( $tied ? array() : $keys as $key => $values ) {
                $tied = isset($competing[ $key ]) && self::valuesCompete($competing[ $key ], $values);
                foreach ( $tied ? array() : $places[ $key ] as $place => $others ) {
                    if ( $place >= $twin ) {
                        break;
                    }
                    if ( self::valuesCompete($others, $values) ) {
                        $tied = true;
                        break;
                    }
                }
                if ( $tied ) {
                    break;
                }
            }
            if ( $tied ) {
                $left[] = $unit;
                foreach ( $keys as $key => $values ) {
                    $competing[ $key ] = ( $competing[ $key ] ?? array() ) + $values;
                }
                continue;
            }
            $shared[] = $unit;
            unset($sheets[1][ $twin ]);
            foreach ( $keys as $key => $values ) {
                unset($places[ $key ][ $twin ]);
            }
        }
        if ( array() === $shared ) {
            return null;
        }
        return array( 'shared' => $this->serializeRuleUnits($shared), 'first' => $this->serializeRuleUnits($left), 'second' => $this->serializeRuleUnits(array_values($sheets[1])) );
    }

    /**
     * Whether the order of two rules that weigh the same decides a value of
     * one cascade family. One identical declaration each never does.
     *
     * @param array<string, true> $first
     * @param array<string, true> $second
     */
    private static function valuesCompete(array $first, array $second): bool
    {
        return 1 !== count($first) || $first !== $second;
    }

    /** @param array{context: list<string>, text: string, dedupable: bool} $unit */
    private static function statedRuleKey(array $unit): string
    {
        return implode("\0", array_map(self::normalizedCss(...), $unit['context'])) . "\0" . self::normalizedCss($unit['text']);
    }

    /**
     * A rule's block in its conditional groups, and whether the block is
     * longer than the selector list ahead of it.
     *
     * @param array{context: list<string>, text: string, dedupable: bool} $unit
     * @return array{0: string, 1: bool}
     */
    private static function statedBlockKey(array $unit): array
    {
        $rule = self::splitLeadingComments($unit['text'])[1];
        $brace = (int) self::blockStart($rule);
        return array( implode("\0", array_map(self::normalizedCss(...), $unit['context'])) . "\0" . self::normalizedCss(substr($rule, $brace)), strlen($rule) > 2 * $brace );
    }

    /**
     * Both stylesheets' units with each pair of rules that share a block and
     * part of their selector lists written as two neighbours each: the arms
     * both list, then the others. Only lists every browser reads whole split.
     *
     * @param list<array{context: list<string>, text: string, dedupable: bool}> $first
     * @param list<array{context: list<string>, text: string, dedupable: bool}> $second
     * @return array{0: list<array{context: list<string>, text: string, dedupable: bool}>, 1: list<array{context: list<string>, text: string, dedupable: bool}>}
     */
    private function withSharedArmsApart(array $first, array $second): array
    {
        $stated = array_intersect_key(array_fill_keys(array_map(self::statedRuleKey(...), $first), true), array_fill_keys(array_map(self::statedRuleKey(...), $second), true));
        $sheets = array( $first, $second );
        $rules = array( array(), array() );
        foreach ( $sheets as $side => $units ) {
            foreach ( $units as $index => $unit ) {
                $rule = isset($stated[ self::statedRuleKey($unit) ]) ? null : $this->restatableRule($unit);
                if ( null !== $rule && $rule['safe'] && '' === trim($rule['lead']) ) {
                    $rules[ $side ][ $rule['context'] . "\0" . self::normalizedCss($rule['block']) ][ $index ] = $rule;
                }
            }
        }
        $apart = array( array(), array() );
        foreach ( $rules[0] as $block => $candidates ) {
            foreach ( $candidates as $index => $rule ) {
                $best = null;
                $saved = 0;
                foreach ( $rules[1][ $block ] ?? array() as $twin => $other ) {
                    $arms = array_values(array_intersect($rule['arms'], $other['arms']));
                    // A split writes the block, and separators, once more.
                    $gain = strlen(implode(',', $arms)) - strlen($rule['block']);
                    if ( $gain > $saved ) {
                        [$best, $saved, $common] = array( $twin, $gain, $arms );
                    }
                }
                if ( null === $best ) {
                    continue;
                }
                foreach ( array( array( 0, $index, $rule ), array( 1, $best, $rules[1][ $block ][ $best ] ) ) as [$side, $position, $own] ) {
                    foreach ( array( $common, array_values(array_diff($own['arms'], $common)) ) as $arms ) {
                        if ( array() !== $arms ) {
                            $apart[ $side ][ $position ][] = array( 'text' => implode(',', $arms) . $rule['block'] ) + $sheets[ $side ][ $position ];
                        }
                    }
                }
                unset($rules[1][ $block ][ $best ]);
            }
        }
        foreach ( $sheets as $side => $units ) {
            $sheets[ $side ] = array();
            foreach ( $units as $index => $unit ) {
                array_push($sheets[ $side ], ...( $apart[ $side ][ $index ] ?? array( $unit ) ));
            }
        }
        return $sheets;
    }

    /**
     * {@see orderFacts()}, and for an at-rule that defines a name (keyframes,
     * a font face, a property) the definitions it competes with instead:
     * those never compete with a style rule.
     *
     * @param array{context: list<string>, text: string, dedupable: bool} $unit
     * @return array{weights: array<string, true>, declarations: array<string, array<string, true>>}|null
     */
    private function placeFacts(array $unit): ?array
    {
        $rule = self::splitLeadingComments($unit['text'])[1];
        if ( ! $this->isAtRule($rule) ) {
            return $this->orderFacts($unit);
        }
        $name = self::atRuleName($rule);
        if ( ! self::onlyConditional($unit['context']) || 1 !== preg_match('/^(?:(?:-[a-z]+-)?keyframes|font-face|property)$/', $name) ) {
            return null;
        }
        // Any two faces may describe one family.
        $defined = 'font-face' === $name ? '' : trim(substr($rule, 0, (int) self::blockStart($rule)));
        return array( 'weights' => array( '@' . $name => true ), 'declarations' => array( '@' . $name . $defined => array( self::normalizedCss($rule) => true ) ) );
    }

    /**
     * The stylesheet with each later rule whose selector list repeats an
     * earlier rule's, in the same conditional groups, folded into that
     * earlier rule. Projection can give several source rules one long
     * selector list (a reset's `*` and its pseudo-element twins), which then
     * ships once per rule. The folded declarations keep their order after
     * the earlier ones, and are only moved when no rule between the two
     * declares a property of the same cascade family, so every element keeps
     * its computed values. Malformed input is returned unchanged.
     *
     * With $projectedOnly, only selector lists that carry engine projection
     * tokens (`blocks-engine-*` carriers, `be-*` specificity shims) fold:
     * projection restates one long list per source rule, while rules the
     * author wrote twice under their own selector stay as authored.
     */
    public function mergeRepeatedSelectorRules(string $css, bool $projectedOnly = false): string
    {
        if ( ! str_contains($css, '{') || ! $this->isWellFormedStylesheet($css) ) {
            return $css;
        }
        $units = array();
        $this->collectRuleUnits($css, array(), $units);
        $anchors = array();
        $families = array();
        $merged = false;
        foreach ( $units as $index => $unit ) {
            // Families are read lazily: only units between two candidates matter.
            $key = $this->repeatableSelectorRuleKey($unit);
            if ( null === $key || ( $projectedOnly && 1 !== preg_match('/blocks-engine-|[.(]be-[ctia]-\d/', $key) ) ) {
                continue;
            }
            if ( isset($anchors[ $key ]) ) {
                $anchor = $anchors[ $key ];
                [$lead, $rule] = self::splitLeadingComments($unit['text']);
                // Never drop a comment (a license, say) with the folded rule.
                $own = str_contains($lead, '/*') ? array( '*' => true ) : null;
                $own ??= self::cascadePropertyFamilies($rule);
                $blocked = isset($own['*']);
                for ( $between = $anchor + 1; $between < $index && ! $blocked; ++$between ) {
                    if ( ! isset($units[ $between ]) ) {
                        continue;
                    }
                    // Unparsed trailing text could hide anything.
                    $families[ $between ] ??= $units[ $between ]['dedupable'] || str_contains($units[ $between ]['text'], '{') ? self::cascadePropertyFamilies(self::splitLeadingComments($units[ $between ]['text'])[1]) : array( '*' => true );
                    $blocked = self::cascadeFamiliesOverlap($own, $families[ $between ]);
                }
                if ( ! $blocked ) {
                    $target = $units[ $anchor ]['text'];
                    $close = strrpos($target, '}');
                    $brace = self::blockStart($rule);
                    $units[ $anchor ]['text'] = rtrim(substr($target, 0, (int) $close), " \t\n\r\f;") . ';' . substr($rule, (int) $brace + 1);
                    unset($units[ $index ], $families[ $anchor ]);
                    $merged = true;
                    continue;
                }
            }
            $anchors[ $key ] = $index;
        }
        return $merged ? $this->serializeRuleUnits(array_values($units)) : $css;
    }

    /**
     * The stylesheet with each later rule whose declaration block repeats an
     * earlier rule's, in the same conditional groups, folded into that
     * earlier rule's selector list. Projection restates one source rule for
     * each carrier it reaches (a class, its control twin, the editor canvas),
     * and each restatement otherwise ships the same declarations again. The
     * folded selectors move to the earlier rule only when every rule between
     * the two either declares no property of the same cascade family or
     * selects no element (or pseudo-element box) the folded selectors do
     * ({@see selectorListsDisjoint()}), so every element keeps its computed
     * values. Each selector joins the list as it is, never inside `:is()`,
     * so it keeps its own specificity. Two lists join only when the pseudo-classes
     * and pseudo-elements outside the universally supported set are the same
     * in both: a browser that drops one list for an unknown pseudo drops the
     * other too, so joining them never discards a rule that used to apply.
     * Malformed input is returned unchanged.
     */
    public function mergeRepeatedDeclarationRules(string $css, bool $includeDocumentRules = false, bool $classCarriersOnly = false): string
    {
        if ( ! str_contains($css, '{') ) {
            return $css;
        }
        $tree = $this->tree($css);
        if ( ! $tree->wellFormed ) {
            return $css;
        }
        $units = array();
        $this->collectTreeUnits($tree, -1, array(), $units);
        unset($tree);
        $anchors = array();
        $families = array();
        $subjects = array();
        $merged = false;
        foreach ( $units as $index => $unit ) {
            $parts = $this->repeatableDeclarationRuleParts($unit, $includeDocumentRules);
            if ( null === $parts ) {
                continue;
            }
            [$lead, $prelude, $body] = $parts;
            // Support rules also own structural roots. Only independent class
            // carriers, and the saved parts of a carrier's native block, may
            // share a declaration body; keep structural rules standalone for
            // later consumers.
            if ($classCarriersOnly && 1 !== preg_match('/^\.[a-zA-Z_][a-zA-Z0-9_-]*(?:\s*,\s*\.[a-zA-Z_][a-zA-Z0-9_-]*)*$/D', $prelude)
                && 1 !== preg_match('/^(?!:root)(?=[.:])[^\s#]*\.wp-block-[^\s#]*$/D', $prelude)) {
                continue;
            }
            $key = implode("\0", array_map(self::normalizedCss(...), $unit['context'])) . "\0" . self::normalizedCss($body) . "\0" . implode(',', self::uncommonPseudoNames($prelude));
            if ( isset($anchors[ $key ]) ) {
                $anchor = $anchors[ $key ];
                // Never drop a comment (a license, say) with the folded rule.
                $own = str_contains($lead, '/*') ? array( '*' => true ) : self::cascadePropertyFamilies($prelude . '{' . $body . '}');
                $blocked = isset($own['*']);
                for ( $between = $anchor + 1; $between < $index && ! $blocked; ++$between ) {
                    if ( ! isset($units[ $between ]) ) {
                        continue;
                    }
                    $families[ $between ] ??= $units[ $between ]['dedupable'] || str_contains($units[ $between ]['text'], '{') ? self::cascadePropertyFamilies(self::splitLeadingComments($units[ $between ]['text'])[1]) : array( '*' => true );
                    $blocked = self::cascadeFamiliesOverlap($own, $families[ $between ])
                        && ( isset($families[ $between ]['*']) || ! self::selectorListsDisjoint($prelude, $this->styleRulePrelude($units[ $between ]), $subjects)
                            && ! ( $classCarriersOnly && self::selectDistinctButtonParts($prelude, $this->styleRulePrelude($units[ $between ])) ) );
                }
                if ( ! $blocked ) {
                    // The anchor and each appended list already passed the
                    // eligibility checks. Recover its spelling without
                    // re-splitting the increasingly long selector list.
                    [$anchorLead, $anchorRule] = self::splitLeadingComments($units[ $anchor ]['text']);
                    $brace = (int) self::blockStart($anchorRule);
                    $units[ $anchor ]['text'] = $anchorLead . trim(substr($anchorRule, 0, $brace)) . ',' . $prelude . rtrim(substr($anchorRule, $brace));
                    unset($units[ $index ], $families[ $anchor ]);
                    $merged = true;
                    continue;
                }
            }
            $anchors[ $key ] = $index;
        }
        return $merged ? $this->serializeRuleUnits(array_values($units)) : $css;
    }

    /**
     * The stylesheet with neighbouring rules that repeat one guard and one
     * declaration block for different subjects folded into one rule
     * ({@see CssGuardedSubjectFolder}). Only an unbroken run of rules with
     * the same block and conditional group folds, so no rule crosses one
     * that could decide a value differently. Malformed input is returned
     * unchanged.
     */
    public function foldGuardedSubjects(string $css): string
    {
        if ( ! str_contains($css, ':') || ! str_contains($css, '{') ) {
            return $css;
        }
        $tree = $this->tree($css);
        if ( ! $tree->wellFormed ) {
            return $css;
        }
        $units = array();
        $this->collectTreeUnits($tree, -1, array(), $units);
        unset($tree);
        $run = null;
        $groups = array();
        $folded = false;
        $flush = static function () use (&$groups, &$units, &$folded): void {
            foreach ( $groups as $group ) {
                $first = array_key_first($group);
                if ( count($group) > 1 ) {
                    $rule = CssGuardedSubjectFolder::joined($group) . '{' . $group[ $first ]['body'] . '}';
                    $members = array_intersect_key($units, $group);
                    if ( strlen($rule) < array_sum(array_map('strlen', array_column($members, 'text'))) ) {
                        $units = array_diff_key($units, $group);
                        $units[ $first ] = array( 'text' => $rule ) + $members[ $first ];
                        $folded = true;
                    }
                }
            }
            $groups = array();
        };
        $count = count($units);
        for ( $index = 0; $index < $count; ++$index ) {
            $parts = $this->repeatableDeclarationRuleParts($units[ $index ], true);
            // A comment (a license, say) stays with its own rule.
            if ( null === $parts || str_contains($parts[0], '/*') ) {
                $flush();
                $run = null;
                continue;
            }
            [, $prelude, $body] = $parts;
            $key = array( $units[ $index ]['context'], trim($body) );
            if ( $key !== $run ) {
                $flush();
                $run = $key;
            }
            $arms = self::splitSelectorList($prelude) ?? array();
            if ( count($arms) > 1 ) {
                $list = CssGuardedSubjectFolder::selectorList($prelude);
                if ( $list !== $prelude ) {
                    $units[ $index ]['text'] = $list . '{' . $body . '}';
                    $folded = true;
                }
                continue;
            }
            $guarded = CssGuardedSubjectFolder::parts($prelude);
            if ( null !== $guarded ) {
                $groups[ $guarded['key'] ][ $index ] = $guarded + array( 'body' => $body );
            }
        }
        $flush();
        ksort($units);

        return $folded ? $this->serializeRuleUnits(array_values($units)) : $css;
    }

    /**
     * The stylesheet without each rule an identical earlier rule already
     * applies wherever this one does. A source that writes its breakpoints
     * from one mixin restates the same rule under `(min-width:577px)`,
     * `(min-width:768px)` and `(min-width:992px)`; the first of them holds at
     * every width the others hold.
     *
     * Dropping the later rule leaves its weight and values in place and only
     * moves them earlier in source order. Order decides nothing unless a rule
     * between the two has the same importance and exactly the same
     * specificity, sets a property of the same family to something else, and
     * can apply in the same viewport. Even then the repeat decides nothing
     * when that rule is itself restated after it (`a b | a b | a b`), because
     * the restatement wins either way. Any other such rule, or one this
     * cannot read, keeps the repeat. Malformed input is returned unchanged.
     */
    public function withoutRulesImpliedByWiderMedia(string $css): string
    {
        if ( false === stripos($css, '@media') || ! $this->isWellFormedStylesheet($css) ) {
            return $css;
        }
        $units = array();
        $this->collectRuleUnits($css, array(), $units);
        $keys = array();
        $repeats = array();
        $facts = array();
        $disjoint = array();
        $dropped = false;
        foreach ( $units as $index => $unit ) {
            $parts = $this->repeatableDeclarationRuleParts($unit, true);
            if ( null !== $parts && self::onlyConditional($unit['context']) ) {
                $keys[ $index ] = md5(self::normalizedCss($parts[1]) . "\0" . self::normalizedCss($parts[2]), true);
                $repeats[ $keys[ $index ] ][] = $index;
            }
        }
        foreach ( $keys as $index => $key ) {
            $first = $repeats[ $key ][0];
            $unit = $units[ $index ];
            // Never drop a comment (a license, say) with the rule.
            if ( $first === $index || str_contains(self::splitLeadingComments($unit['text'])[0], '/*') ) {
                continue;
            }
            for ( $earlier = $index - 1; $earlier >= $first; --$earlier ) {
                if ( ! isset($units[ $earlier ]) ) {
                    continue;
                }
                if ( ( $keys[ $earlier ] ?? null ) === $key ) {
                    if ( self::contextImplies($unit['context'], $units[ $earlier ]['context']) ) {
                        unset($units[ $index ]);
                        $dropped = true;
                        break;
                    }
                    continue;
                }
                $pair = implode("\0", $unit['context']) . "\0\0" . implode("\0", $units[ $earlier ]['context']);
                if ( $disjoint[ $pair ] ??= self::contextsDisjoint($unit['context'], $units[ $earlier ]['context']) ) {
                    continue;
                }
                $facts[ $index ] ??= $this->orderFacts($unit);
                $facts[ $earlier ] ??= $this->orderFacts($units[ $earlier ]);
                if ( self::orderDecides($facts[ $index ], $facts[ $earlier ]) ) {
                    $both = array_merge($unit['context'], $units[ $earlier ]['context']);
                    foreach ( $repeats[ $keys[ $earlier ] ?? '' ] ?? array() as $later ) {
                        if ( $later > $index && self::contextImplies($both, $units[ $later ]['context']) ) {
                            continue 2;
                        }
                    }
                    break;
                }
            }
        }
        return $dropped ? $this->serializeRuleUnits(array_values($units)) : $css;
    }

    /** @param list<string> $context */
    private static function onlyConditional(array $context): bool
    {
        foreach ( $context as $group ) {
            if ( ! preg_match('/^@(?:media|supports|container)\b/i', $group) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether the wide conditional groups all hold wherever the narrow ones do.
     *
     * @param list<string> $narrow @param list<string> $wide
     */
    private static function contextImplies(array $narrow, array $wide): bool
    {
        foreach ( $wide as $group ) {
            if ( in_array($group, $narrow, true) ) {
                continue;
            }
            $condition = self::mediaCondition($group);
            if ( null === $condition ) {
                return false;
            }
            foreach ( $narrow as $own ) {
                $own = self::mediaCondition($own);
                if ( null !== $own && MediaCondition::implies($own, $condition) ) {
                    continue 2;
                }
            }
            return false;
        }
        return true;
    }

    /** @param list<string> $first @param list<string> $second */
    private static function contextsDisjoint(array $first, array $second): bool
    {
        foreach ( $first as $group ) {
            $condition = self::mediaCondition($group);
            foreach ( null === $condition ? array() : $second as $other ) {
                $other = self::mediaCondition($other);
                if ( null !== $other && MediaCondition::disjoint($condition, $other) ) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function mediaCondition(string $group): ?string
    {
        return preg_match('/^@media\b\s*(.+)$/is', CssSyntaxScanner::withoutComments($group), $match) ? trim($match[1]) : null;
    }

    /**
     * What source order can decide for a unit: the specificities of its arms
     * and its declarations by cascade family and importance. Null for a unit
     * whose place in the cascade is not read.
     *
     * @param array{context: list<string>, text: string, dedupable: bool} $unit
     * @return array{weights: array<string, true>, declarations: array<string, array<string, true>>}|null
     */
    private function orderFacts(array $unit): ?array
    {
        $parts = self::onlyConditional($unit['context']) ? $this->repeatableDeclarationRuleParts($unit, true) : null;
        if ( null === $parts ) {
            return null;
        }
        $weights = array();
        foreach ( self::splitSelectorList($parts[1]) ?? array() as $arm ) {
            $weight = CssSpecificity::of(trim($arm));
            if ( null === $weight ) {
                return null;
            }
            $weights[ implode(',', $weight) ] = true;
        }
        $declarations = array();
        foreach ( CssValueSplitter::splitTopLevel($parts[2], array( ';' )) as $declaration ) {
            $declaration = self::normalizedCss($declaration);
            if ( '' === $declaration ) {
                continue;
            }
            $important = preg_match('/!\s*important$/i', $declaration) ? '!' : '';
            foreach ( self::cascadePropertyFamilies('x{' . $declaration . '}') as $family => $true ) {
                if ( '*' === $family ) {
                    return null;
                }
                $declarations[ $important . $family ][ $declaration ] = true;
            }
        }
        return array( 'weights' => $weights, 'declarations' => $declarations );
    }

    /**
     * Whether the order of two rules can decide a value: they weigh the same
     * and set one cascade family differently. One identical declaration
     * each is the same value in either order.
     *
     * @param array{weights: array<string, true>, declarations: array<string, array<string, true>>}|null $first
     * @param array{weights: array<string, true>, declarations: array<string, array<string, true>>}|null $second
     */
    private static function orderDecides(?array $first, ?array $second): bool
    {
        if ( null === $first || null === $second ) {
            return true;
        }
        if ( array() === array_intersect_key($first['weights'], $second['weights']) ) {
            return false;
        }
        foreach ( array_intersect_key($first['declarations'], $second['declarations']) as $family => $own ) {
            if ( self::valuesCompete($own, $second['declarations'][ $family ]) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The selector list of a plain style rule unit, or null for anything else
     * (at-rules, nested rules, statements, comments inside the selector).
     *
     * @param array{context: list<string>, text: string, dedupable: bool} $unit
     */
    private function styleRulePrelude(array $unit): ?string
    {
        if ( ! $unit['dedupable'] ) {
            return null;
        }
        $rule = rtrim(self::splitLeadingComments($unit['text'])[1]);
        $brace = self::blockStart($rule);
        if ( false === $brace || $this->isAtRule($rule) || ! str_ends_with($rule, '}') || str_contains(substr($rule, $brace + 1, -1), '{') ) {
            return null;
        }
        $prelude = trim(substr($rule, 0, $brace));
        return '' === $prelude || str_contains($prelude, '/*') ? null : $prelude;
    }

    /**
     * Whether no element, nor any pseudo-element box, can be selected by an
     * arm of each list. Two arms are disjoint when their subject compounds
     * select different pseudo-elements (or one the element itself and the
     * other a pseudo-element of it), or require two different ids: an
     * element has one id. Ids count where they constrain the subject: as a
     * simple selector, or as the only compound inside `:is()`/`:where()`
     * (specificity markers and carriers write `:where(#id)`); never inside
     * `:not()` or `:has()`. Ids compare case-insensitively, which also holds
     * for documents in quirks mode. Anything this cannot read is not proven
     * disjoint.
     *
     * @param array<string, array{ids: array<string, true>, pseudo: string}|null> $cache
     */
    private static function selectorListsDisjoint(string $first, ?string $second, array &$cache = array()): bool
    {
        if ( null === $second ) {
            return false;
        }
        $read = static function (string $list) use (&$cache): ?array {
            if ( array_key_exists($list, $cache) ) {
                return $cache[ $list ];
            }
            $arms = self::splitSelectorList($list);
            $subjects = null === $arms || array() === $arms ? null : array();
            foreach ( $arms ?? array() as $arm ) {
                $subject = self::subjectConstraints(trim($arm));
                if ( null === $subject ) {
                    $subjects = null;
                    break;
                }
                $subjects[] = $subject;
            }
            if ( count($cache) >= 4096 ) {
                $cache = array();
            }
            return $cache[ $list ] = $subjects;
        };
        $left = $read($first);
        $right = $read($second);
        if ( null === $left || null === $right ) {
            return false;
        }
        foreach ( $left as $a ) {
            foreach ( $right as $b ) {
                if ( $a['pseudo'] === $b['pseudo'] && count($a['ids'] + $b['ids']) < 2 ) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Whether every arm of each list selects a part of core's saved button
     * markup, and no part is in both. Core saves the group, the button and
     * its link as three elements, so a rule for one never styles another.
     * Only true of markup the engine emitted, not of author stylesheets.
     */
    private static function selectDistinctButtonParts(string $first, ?string $second): bool
    {
        $parts = array();
        foreach ( array( $first, $second ?? '' ) as $list ) {
            $found = array();
            foreach ( self::splitSelectorList($list) ?? array( '' ) as $arm ) {
                $tokens = CssSelectorTokenizer::tokenize(trim($arm));
                $subject = (string) preg_replace('/:(?:not|has)\((?:[^()]|\([^()]*\))*\)|\[[^\]]*\]/', '', $tokens['supported'] ? $tokens['rightmost_compound'] : '');
                // Every alternative of an `:is()` list has to name its part.
                foreach ( explode(',', $subject) as $alternative ) {
                    if ( ! preg_match_all('/\.(wp-block-button(?:s|__link)?)(?![\w-])/', $alternative, $matches) ) {
                        return false;
                    }
                    $found += array_flip($matches[1]);
                }
            }
            $parts[] = $found;
        }
        return array() === array_intersect_key($parts[0], $parts[1]);
    }

    /**
     * The ids an arm's subject compound requires and the pseudo-element it
     * selects ('' for the element itself), or null when the arm cannot be
     * read safely.
     *
     * @return array{ids: array<string, true>, pseudo: string}|null
     */
    private static function subjectConstraints(string $arm): ?array
    {
        if ( '' === $arm || str_contains($arm, '/*') || false !== strpbrk($arm, '\\&|"\'') ) {
            return null;
        }
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if ( ! $tokens['supported'] || '' === $tokens['rightmost_compound'] ) {
            return null;
        }
        $ids = array();
        $pseudo = '';
        return self::compoundConstraints($tokens['rightmost_compound'], $ids, $pseudo) ? array( 'ids' => $ids, 'pseudo' => $pseudo ) : null;
    }

    /** @param array<string, true> $ids */
    private static function compoundConstraints(string $compound, array &$ids, string &$pseudo, bool $nested = false): bool
    {
        $identifier = '-?[a-zA-Z_][a-zA-Z0-9_-]*|--[a-zA-Z0-9_-]*';
        for ( $i = 0, $length = strlen($compound); $i < $length; ) {
            $char = $compound[ $i ];
            if ( '[' === $char ) {
                $close = CssSyntaxScanner::matchingClose($compound, $i);
                if ( null === $close ) {
                    return false;
                }
                $i = $close + 1;
                continue;
            }
            if ( '#' === $char ) {
                if ( ! preg_match('/\G#(' . $identifier . ')/', $compound, $match, 0, $i) ) {
                    return false;
                }
                $ids[ strtolower($match[1]) ] = true;
                $i += strlen($match[0]);
                continue;
            }
            if ( ':' === $char ) {
                if ( ! preg_match('/\G(::?)(' . $identifier . ')(\()?/', $compound, $match, 0, $i) ) {
                    return false;
                }
                $name = strtolower($match[2]);
                $element = '::' === $match[1] || in_array($name, array( 'before', 'after', 'first-line', 'first-letter' ), true);
                if ( $element ) {
                    // A pseudo-element ends the subject; a functional one
                    // (`::part()`, `::slotted()`) or one inside `:is()` is not read.
                    if ( $nested || isset($match[3]) || '' !== $pseudo ) {
                        return false;
                    }
                    $pseudo = $name;
                    $i += strlen($match[0]);
                    continue;
                }
                $i += strlen($match[0]);
                if ( ! isset($match[3]) ) {
                    continue;
                }
                $close = CssSyntaxScanner::matchingClose($compound, $i - 1);
                if ( null === $close ) {
                    return false;
                }
                $argument = trim(substr($compound, $i, $close - $i));
                $i = $close + 1;
                if ( ! in_array($name, array( 'is', 'where' ), true) ) {
                    continue;
                }
                // Only a lone compound constrains the subject itself.
                $inner = CssSelectorTokenizer::tokenize($argument);
                if ( '' === $argument || str_contains($argument, ',') || ! $inner['supported'] || 1 !== count($inner['compounds']) ) {
                    continue;
                }
                $innerPseudo = '';
                $innerIds = array();
                if ( self::compoundConstraints($argument, $innerIds, $innerPseudo, true) ) {
                    $ids += $innerIds;
                }
                continue;
            }
            if ( '(' === $char || ')' === $char ) {
                return false;
            }
            ++$i;
        }
        return true;
    }

    /**
     * A plain style rule's leading comments, selector list and declaration
     * block, or null for at-rules, nested rules, comments inside the
     * selector and empty blocks.
     *
     * @param array{context: list<string>, text: string, dedupable: bool} $unit
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function repeatableDeclarationRuleParts(array $unit, bool $includeDocumentRules = false): ?array
    {
        if ( ! $unit['dedupable'] ) {
            return null;
        }
        [$lead, $rule] = self::splitLeadingComments($unit['text']);
        $rule = rtrim($rule);
        $brace = self::blockStart($rule);
        if ( false === $brace || $this->isAtRule($rule) || ! str_ends_with($rule, '}') ) {
            return null;
        }
        $prelude = trim(substr($rule, 0, $brace));
        $body = substr($rule, $brace + 1, -1);
        if ( '' === $prelude || str_contains($prelude, '/*') || str_contains($body, '{') || str_contains($body, '}') || str_contains($body, '/*') || '' === trim($body) ) {
            return null;
        }
        $arms = self::splitSelectorList($prelude);
        if ( null === $arms || (!$includeDocumentRules && self::namesDocumentOrEveryElement($arms)) ) {
            return null;
        }
        return array( $lead, $prelude, $body );
    }

    /**
     * Whether an arm of a selector list selects the document (`:root`,
     * `html`, `body`, the editor canvas body) or every element (`*`). Those
     * rules are not restatements of one author block across carriers: they
     * are the document-context and reset surfaces that Global Styles, the
     * editor canvas and route-scoped resets each own by their own selector,
     * so they stay standalone.
     *
     * Only an arm's subject compound decides, outside functional
     * pseudo-class arguments; an editor-canvas restatement keeps its own
     * selector for the editor extract wherever it names the canvas. A route gate (`:where(:root.be-rs-…) a`,
     * `X:where(:root:not(.be-rs-…),:root:not(.be-rs-…) *)`) or a specificity
     * shim (`:root:root:root :is(…)`) names the root only to condition or
     * weigh a carrier rule; the rule still styles that carrier, and its
     * restatements for other carriers ship their shared block once.
     *
     * @param list<string> $arms
     */
    private static function namesDocumentOrEveryElement(array $arms): bool
    {
        $strip = static fn (string $selector): string => preg_replace(array( '/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/s', '/\\\\./s', '/\\[[^\\]]*\\]/' ), '', $selector) ?? $selector;
        $document = '/(?:^|[\\s,>+~(])(?:\\*|html|body|:root)(?![\\w-])/i';
        foreach ( $arms as $arm ) {
            if ( 1 === preg_match('/\\.editor-styles-wrapper(?![\\w-])/', $arm) ) {
                return true;
            }
            $tokens = CssSelectorTokenizer::tokenize(trim($arm));
            // An arm this cannot read keeps the whole-arm reading.
            if ( ! $tokens['supported'] || '' === $tokens['rightmost_compound'] ) {
                if ( 1 === preg_match($document, $strip($arm)) ) {
                    return true;
                }
                continue;
            }
            $subject = $strip($tokens['rightmost_compound']);
            do {
                $subject = preg_replace('/\\([^()]*\\)/', '', $subject, -1, $count) ?? $subject;
            } while ( $count > 0 );
            if ( 1 === preg_match('/^(?:\\*|html|body)(?![\\w-])|:root(?![\\w-])/i', trim($subject)) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The sorted pseudo-class and pseudo-element names in a selector list
     * that not every engine parses (vendor-prefixed and recent ones).
     *
     * @return list<string>
     */
    private static function uncommonPseudoNames(string $prelude): array
    {
        static $common = array(
            'active', 'after', 'before', 'checked', 'default', 'disabled', 'empty', 'enabled', 'first-child', 'first-letter', 'first-line',
            'first-of-type', 'focus', 'focus-visible', 'focus-within', 'hover', 'in-range', 'indeterminate', 'invalid', 'is', 'lang', 'last-child',
            'last-of-type', 'link', 'marker', 'not', 'nth-child', 'nth-last-child', 'nth-last-of-type', 'nth-of-type', 'only-child', 'only-of-type',
            'optional', 'out-of-range', 'placeholder', 'placeholder-shown', 'read-only', 'read-write', 'required', 'root', 'selection', 'target',
            'valid', 'visited', 'where',
        );
        // Strings and attribute values can hold colons that name no pseudo.
        $bare = preg_replace(array( '/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/s', '/\\\\./s' ), '', $prelude) ?? $prelude;
        preg_match_all('/::?(-?[a-zA-Z][a-zA-Z0-9-]*)/', $bare, $matches);
        $names = array_values(array_unique(array_diff(array_map('strtolower', $matches[1]), $common)));
        sort($names);
        return $names;
    }

    /**
     * A plain style rule's context key, arm set and declaration set, or null
     * for anything {@see repeatableSelectorRuleKey()} does not fold and for a
     * rule led by a comment.
     *
     * @param array{context: list<string>, text: string, dedupable: bool} $unit
     * @return array{context: string, arms: array<string, true>, declarations: array<string, true>}|null
     */
    private function dominanceRule(array $unit): ?array
    {
        if ( null === $this->repeatableSelectorRuleKey($unit) ) {
            return null;
        }
        [$lead, $rule] = self::splitLeadingComments($unit['text']);
        if ( '' !== trim($lead) || str_contains($rule, '/*') ) {
            return null;
        }
        $brace = (int) self::blockStart($rule);
        $arms = self::splitSelectorList(trim(substr($rule, 0, $brace)));
        if ( null === $arms || array() === $arms ) {
            return null;
        }
        $declarations = array();
        foreach ( CssValueSplitter::splitTopLevel(substr(rtrim($rule), $brace + 1, -1), array( ';' )) as $declaration ) {
            $declaration = self::normalizedCss($declaration);
            if ( '' !== $declaration ) {
                $declarations[ $declaration ] = true;
            }
        }
        if ( array() === $declarations ) {
            return null;
        }
        return array(
            'context' => implode("\0", array_map(self::normalizedCss(...), $unit['context'])),
            'arms' => array_fill_keys(array_map(self::normalizedCss(...), $arms), true),
            'declarations' => $declarations,
        );
    }

    /**
     * A plain style rule's conditional groups and selector list, or null for
     * at-rules, nested rules, comments inside the selector and empty blocks.
     *
     * @param array{context: list<string>, text: string, dedupable: bool} $unit
     */
    private function repeatableSelectorRuleKey(array $unit): ?string
    {
        if ( ! $unit['dedupable'] ) {
            return null;
        }
        [, $rule] = self::splitLeadingComments($unit['text']);
        $brace = self::blockStart($rule);
        if ( false === $brace || $this->isAtRule($rule) || ! str_ends_with(rtrim($rule), '}') ) {
            return null;
        }
        $prelude = trim(substr($rule, 0, $brace));
        $body = substr(rtrim($rule), $brace + 1, -1);
        if ( '' === $prelude || str_contains($prelude, '/*') || str_contains($body, '{') || str_contains($body, '}') || '' === trim($body) ) {
            return null;
        }
        return implode("\0", array_map(self::normalizedCss(...), $unit['context'])) . "\0" . self::normalizedCss($prelude);
    }

    /**
     * CSS with insignificant whitespace collapsed; quoted strings are kept
     * verbatim. Space before a colon is a descendant combinator, so only the
     * space after one goes.
     */
    private static function normalizedCss(string $css): string
    {
        $parts = preg_split('/("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')/s', trim($css), -1, PREG_SPLIT_DELIM_CAPTURE) ?: array( $css );
        foreach ( $parts as $index => $part ) {
            if ( 0 === $index % 2 ) {
                $parts[ $index ] = preg_replace(array('/\s+/', '/\s*([{};,>])\s*/', '/:\s+/'), array(' ', '$1', ':'), $part) ?? $part;
            }
        }
        return rtrim(str_replace(';}', '}', implode('', $parts)), ';');
    }

    /**
     * Units in order, without any dedupable unit a later one repeats in the
     * same conditional groups. A layer's first appearance fixes its order, so
     * the unit that first names a layer stays in place.
     *
     * @param list<list<array{context: list<string>, text: string, dedupable: bool}>> $stylesheetUnits
     * @return list<array{context: list<string>, text: string, dedupable: bool}>
     */
    private function withoutEarlierDuplicates(array $stylesheetUnits): array
    {
        $layerOrigins = array();
        $named = array();
        foreach ( $stylesheetUnits as $sheet => $units ) {
            foreach ( $units as $index => $unit ) {
                foreach ( self::layerNames($unit) as $name ) {
                    if ( ! isset($named[ $name ]) ) {
                        $named[ $name ] = true;
                        $layerOrigins[ $sheet ][ $index ] = true;
                    }
                }
            }
        }
        $kept = array();
        $seen = array();
        foreach ( array_reverse($stylesheetUnits, true) as $sheet => $units ) {
            foreach ( array_reverse($units, true) as $index => $unit ) {
                if ( $unit['dedupable'] ) {
                    $key = self::ruleUnitKey($unit);
                    if ( isset($seen[ $key ]) && ! isset($layerOrigins[ $sheet ][ $index ]) ) {
                        continue;
                    }
                    $seen[ $key ] = true;
                }
                $kept[] = $unit;
            }
        }
        return array_reverse($kept);
    }

    public function concatenateWithoutRedundantRules(array $stylesheets): string
    {
        foreach ( $stylesheets as $stylesheet ) {
            if ( ! $this->isWellFormedStylesheet($stylesheet) ) {
                return implode("\n", $stylesheets);
            }
        }

        $stylesheetUnits = array();
        foreach ( $stylesheets as $stylesheet ) {
            $units = array();
            $this->collectRuleUnits($stylesheet, array(), $units);
            $stylesheetUnits[] = $units;
        }
        return $this->serializeRuleUnits($this->withoutEarlierDuplicates($stylesheetUnits));
    }

    /**
     * The qualified layer names a unit declares, outermost first: each named
     * block layer around it, then the names of a layer statement it is.
     *
     * @param array{context: list<string>, text: string, dedupable: bool} $unit
     * @return list<string>
     */
    private static function layerNames(array $unit): array
    {
        // Most units name no layer; skip their comment-stripping scans.
        if ( false === stripos($unit['text'] . implode('', $unit['context']), 'layer') ) {
            return array();
        }
        $path = array();
        $names = array();
        foreach ( $unit['context'] as $prelude ) {
            if ( 'layer' === self::atRuleName($prelude) ) {
                $path[] = trim(substr(trim(CssSyntaxScanner::withoutComments($prelude)), strlen('@layer')));
                $names[] = implode('.', $path);
            }
        }
        $statement = trim(CssSyntaxScanner::withoutComments($unit['text']));
        if ( 'layer' === self::atRuleName($statement) && str_ends_with($statement, ';') ) {
            foreach ( explode(',', substr($statement, strlen('@layer'), -1)) as $name ) {
                $names[] = implode('.', array_merge($path, array( trim($name) )));
            }
        }
        return $names;
    }

    /**
     * The rules of `$stylesheets`, in order and each once, that do not occur
     * with the same text inside the same conditional group rules in `$present`.
     * Malformed input yields the stylesheets unchanged.
     * When preserving cascade for a later-loaded page projection, also keep
     * every later shared rule that may set a property an already kept rule
     * sets: the page stylesheet loads after the shared one, so a kept rule
     * would otherwise outrank the later shared rule it originally lost to.
     * Kept shared rules count too, since re-emitting one moves it later.
     * With a route match index and owner, a shared rule is only re-emitted
     * when it may style an element of that page's document that an already
     * kept rule styles too: family overlap alone does not prove two rules
     * compete. Unreadable selectors and missing documents keep the rule,
     * they never drop it.
     *
     * @param list<string> $stylesheets
     * @param list<string> $present
     */
    public function rulesAbsentFrom(array $stylesheets, array $present, bool $preserveCascade = false, ?RouteSelectorMatchIndex $matchIndex = null, ?string $owner = null): string
    {
        foreach ( array_merge($stylesheets, $present) as $stylesheet ) {
            if ( ! $this->isWellFormedStylesheet($stylesheet) ) {
                return implode("\n", $stylesheets);
            }
        }
        $seen = array();
        // Every route reconciles against the same shared stylesheet: its
        // rule keys are derived once per compose pass, keyed on its bytes.
        foreach ( $present as $stylesheet ) {
            $seen += CssRuleTreeCache::memo('present-rule-unit-keys', $stylesheet, function () use ($stylesheet): array {
                $units = $keys = array();
                $this->collectRuleUnits($stylesheet, array(), $units);
                foreach ( $units as $unit ) {
                    $keys[ self::ruleUnitKey($unit) ] = 1;
                }
                return $keys;
            });
        }
        $kept = array();
        $keptProperties = array();
        // With page markup available, kept rules are indexed by the document
        // elements they style, so a later shared rule is re-emitted only when
        // it styles an element a kept rule styles with an overlapping family.
        $selectorProof = $preserveCascade && null !== $matchIndex && null !== $owner && '' !== $owner;
        $elementFamilies = array();
        $unknownFamilies = array();
        foreach ( $stylesheets as $stylesheet ) {
            $units = array();
            $this->collectRuleUnits($stylesheet, array(), $units);
            foreach ( $units as $unit ) {
                $key = self::ruleUnitKey($unit);
                $properties = $preserveCascade ? self::cascadePropertyFamilies($unit['text']) : array();
                $duplicate = $unit['dedupable'] && isset($seen[ $key ]);
                $targets = $selectorProof && ( ! $duplicate || self::cascadeFamiliesOverlap($properties, $keptProperties) )
                    ? self::cascadeTargets($matchIndex, (string) $owner, $unit['text'])
                    : null;
                $keep = ! $duplicate || self::cascadeFamiliesOverlap($properties, $keptProperties);
                if ( $keep && $duplicate && $selectorProof ) {
                    if ( null === $targets || self::cascadeFamiliesOverlap($properties, $unknownFamilies) ) {
                        // An unprovable match set may meet any kept rule.
                        $keep = true;
                    } else {
                        $keep = false;
                        foreach ( $targets as $id => $_ ) {
                            if ( isset($elementFamilies[ $id ]) && self::cascadeFamiliesOverlap($properties, $elementFamilies[ $id ]) ) {
                                $keep = true;
                                break;
                            }
                        }
                    }
                }
                if ( $keep ) {
                    $kept[] = $unit;
                    $keptProperties += $properties;
                    if ( $selectorProof ) {
                        if ( null === $targets ) {
                            $unknownFamilies += $properties;
                        } else {
                            foreach ( array_keys($targets) as $id ) {
                                $elementFamilies[ $id ] = ( $elementFamilies[ $id ] ?? array() ) + $properties;
                            }
                        }
                    }
                }
                $seen[ $key ] = true;
            }
        }
        return $this->serializeRuleUnits($kept);
    }

    /**
     * Prepare the rule units for cascade proofs. A malformed sheet is opaque.
     *
     * @return list<array{arms:array<string|int,string>, families:array<string,true>}>|null
     */
    public function cascadeFootprintRules(string $css): ?array
    {
        if ( ! $this->isWellFormedStylesheet($css) ) {
            return null;
        }
        $units = array();
        $this->collectRuleUnits($css, array(), $units);
        $rules = array();
        foreach ( $units as $unit ) {
            $families = self::cascadePropertyFamilies($unit['text']);
            if (array() === $families) continue;
            $arms = self::cascadeArms($unit['text']);
            if (is_int($arms)) return null;
            $rules[] = array('arms' => $arms, 'families' => $families);
        }
        return $rules;
    }

    /**
     * The page-document elements a rule unit may style, or null when that set
     * cannot be proven — an unreadable selector list or an arm the index
     * cannot evaluate — meaning cascade interaction cannot be disproved.
     *
     * @return array<int|string, true>|null
     */
    private static function cascadeTargets(RouteSelectorMatchIndex $matchIndex, string $owner, string $rule): ?array
    {
        $arms = self::cascadeArms($rule);
        return is_int($arms) ? null : self::cascadeArmTargets($matchIndex, $owner, $arms);
    }

    /** @return array<string|int,string>|int */
    private static function cascadeArms(string $rule): array|int
    {
        // A shared rule recurs on every route: read its arms once per pass.
        /** @var array<string|int,string>|int $arms */
        $arms = CssRuleTreeCache::memo('cascade-target-arms', $rule, static function () use ($rule): array|int {
            // Keyframes compete only with keyframes of the same name.
            if ( 1 === preg_match('/^@(?:-[a-z]+-)?keyframes\s+([^\s{]+)\s*\{/i', ltrim(CssSyntaxScanner::withoutComments($rule)), $keyframes) ) {
                return array( 'keyframes' => '@keyframes ' . trim($keyframes[1], '"\'') );
            }
            return self::cascadeSelectorArms($rule) ?? 0;
        });
        return $arms;
    }

    /** @param array<string|int,string> $arms @return array<int|string,true>|null */
    public static function cascadeArmTargets(RouteSelectorMatchIndex $matchIndex, string $owner, array $arms): ?array
    {
        if ( isset($arms['keyframes']) ) {
            return array( $arms['keyframes'] => true );
        }
        if (1 === count($arms)) return $matchIndex->matchedElements(reset($arms), $owner);
        $targets = array();
        foreach ( $arms as $arm ) {
            $matched = $matchIndex->matchedElements($arm, $owner);
            if ( null === $matched ) {
                return null;
            }
            $targets += $matched;
        }
        return $targets;
    }

    /**
     * The comment-free selector arms of a rule unit, or null when the rule's
     * selector list cannot be read, meaning interaction cannot be disproved.
     *
     * @return list<string>|null
     */
    private static function cascadeSelectorArms(string $rule): ?array
    {
        [, $rule] = self::splitLeadingComments($rule);
        $brace = self::blockStart($rule);
        if ( false === $brace ) {
            return null;
        }
        return self::splitSelectorList(trim(CssSyntaxScanner::withoutComments(substr($rule, 0, $brace))));
    }

    /**
     * Owners whose markup carries each page-local marker.
     *
     * @param array<string,string> $markup
     * @return array<string,array<string,true>>
     */
    private static function markerCarriers(array $markup): array
    {
        $carriers = array();
        foreach ($markup as $owner => $html) {
            // Each stylesheet path reads the same route markup.
            $markers = CssRuleTreeCache::memo('page-markers', $html, static function () use ($html): array {
                preg_match_all(CssSelectorListCompactor::PAGE_MARKER, $html, $matches);
                return array_values(array_unique($matches[0]));
            });
            foreach ($markers as $marker) $carriers[$marker][$owner] = true;
        }
        return $carriers;
    }

    /**
     * The page-local marker an arm requires: a literal `:where(.marker)` at
     * selector top level, outside every `:not()`/`:is()`/`:has()` argument.
     * Also accepts the literal richtext-marker style attribute form. Nested
     * alternatives, negations, comments and escapes do not prove a carrier.
     */
    private static function positiveMarker(string $arm): ?string
    {
        if (str_contains($arm, '/*') || str_contains($arm, '\\')) return null;
        $marker = '(blocks-engine-[a-z-]+-[a-f0-9]{12}-[0-9]+)';
        $pattern = '/:where\((?:\.' . $marker . '|mark\[style\*="--blocks-engine-richtext-marker:' . $marker . ';"\]|mark\[style\$="--blocks-engine-richtext-marker:' . $marker . '"\]|(?:span)?\[data-blocks-engine-richtext-marker="' . $marker . '"\])\)/';
        if (!preg_match_all($pattern, $arm, $matches, PREG_OFFSET_CAPTURE)) return null;
        foreach ($matches[0] as $index => [, $offset]) {
            $before = substr($arm, 0, $offset);
            if (0 !== self::parenDepth($before) || substr_count($before, '[') !== substr_count($before, ']')) continue;
            foreach (array_slice($matches, 1) as $captures) if ('' !== ($captures[$index][0] ?? '')) return $captures[$index][0];
        }
        return null;
    }

    /** Required literal classes, never alternatives, negations or attributes. */
    private static function requiredPageMarkers(string $arm): array
    {
        $markers = array();
        if (str_contains($arm, '/*') || str_contains($arm, '\\')) return $markers;
        $positive = self::positiveMarker($arm);
        if (null !== $positive) $markers[$positive] = true;
        preg_match_all('/\.(blocks-engine-[a-z-]+-[a-f0-9]{12}-[0-9]+)(?![a-zA-Z0-9_-])/', $arm, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[1] as [$marker, $offset]) {
            $before = substr($arm, 0, $offset - 1);
            if (0 === self::parenDepth($before) && substr_count($before, '[') === substr_count($before, ']')) $markers[$marker] = true;
        }
        return array_keys($markers);
    }

    /**
     * Reconcile ordered page projections at the source cascade position.
     * Unsupported pages are returned separately for the legacy copy path.
     *
     * Definition at-rules (`@keyframes`, `@font-face`, …) are inert unless a
     * declaration references them, so the ones only some routes keep or add
     * stay site-wide, once each. Two routes that define the same name with
     * different bodies would see each other's definition, so they fall back.
     * Leading @imports stay shared only when every route retains the exact
     * same ordered text; differing import lists use the copy fallback.
     *
     * @param list<string> $shared
     * @param array<string,list<string>> $pages
     * Aligned rules are expanded into arms, each with its own route set.
     * Arms proven inert outside that set stay unscoped; all others use a
     * base-excluding scope for variant-only arms, or a complementary negative
     * scope for arms retained by the virtual base document. Only validated lists
     * are split, preserving invalid-selector isolation and source order.
     *
     * @param array<string,string> $routeIdentities Route identities by compilation owner.
     * @param array<string,string> $markup Canonical markup by compilation owner, without the shared parts every owner may render.
     * @param array<string,string> $routeClasses Site-wide collision-free classes by route identity.
     * @param ?string $sharedMarkup Shared template-part markup; null means no carrier evidence.
     * @param ?callable(list<string>):string $routeSetClass Registers a set of route classes and returns its root class. Callers must materialize membership on every member root. Without it, standalone callers retain enumerated guards.
     * @param ?array<string,true> $rootTokens Every class and id some document root of the site can carry, captured or named by a script. A class- or pseudo-led arm is then forked into a root alternative only when its leading compound can match a root. Null keeps every root alternative.
     * `route_bytes` counts shipped growth after serialization and recompaction
     * over the unscoped arm-union sheet (including inserted arms).
     *
     * @param ?int $routeByteLimit Stop rendering once a prefix alone proves the sheet is over budget.
     * @return array{stylesheet:string, scoped:list<string>, reasons:array<string,string>, route_bytes:int, stopped_early?:true}
     *     On early stop, stylesheet is the shared fallback and route_bytes is the growth provable at the stopping point.
     */
    public function scopeRouteVariants(array $shared, array $pages, array $routeIdentities = array(), ?string $unsafeReason = null, array $markup = array(), ?RouteSelectorMatchIndex $matchIndex = null, array $routeClasses = array(), ?string $sharedMarkup = null, ?callable $routeSetClass = null, ?array $rootTokens = null, ?int $routeByteLimit = null): array
    {
        $base = array();
        foreach ($shared as $css) $this->collectRuleUnits($css, array(), $base);
        $base = self::withoutIgnoredImports($base);
        $baseImports = self::routeImports($base);
        // Byte-dependent facts live only for this reconciliation, not per route.
        $normals = $keys = $probes = $armLists = $parsedArms = array();
        $normal = static function (array $unit) use (&$normals): string {
            return $normals[$unit['text']] ??= trim(CssSyntaxScanner::withoutComments($unit['text']));
        };
        $key = function (array $unit) use ($normal, &$keys): string {
            $id = serialize(array($unit['context'], $unit['text']));
            if (isset($keys[$id])) return $keys[$id];
            $rule = self::splitLeadingComments($unit['text'])[1];
            $brace = $this->nextRuleBoundary($rule, 0);
            $selector = null !== $brace && '{' === $rule[$brace] && !$this->isAtRule($rule);
            return $keys[$id] = serialize(array($unit['context'], $selector ? substr($rule, $brace) : $normal($unit)));
        };
        $value = static fn (array $unit): string => serialize(array($unit['context'], $normal($unit)));
        $baseDefinitions = $defined = $baseValues = array();
        $baseKeys = array_map($key, $base);
        foreach ($base as $i => $unit) {
            $baseDefinitions[$i] = $this->routeIndependentDefinition($unit);
            if (null === $baseDefinitions[$i]) continue;
            $defined[$baseDefinitions[$i]][$value($unit)] = true;
            $baseValues[$value($unit)] = true;
        }
        $probe = function (array $unit, ?string &$reason) use (&$probes, &$parsedArms): void {
            // A prior failure affects functional-root validation's early exit.
            if (null !== $reason) { $this->probeRouteUnit($unit, $reason, $parsedArms); return; }
            $id = serialize(array($unit['text'], $unit['dedupable']));
            if (!array_key_exists($id, $probes)) {
                $failure = null;
                $this->probeRouteUnit($unit, $failure, $parsedArms);
                $probes[$id] = $failure;
            }
            if (null !== $probes[$id]) $reason = $probes[$id];
        };
        $sheetReasons = array();
        $checkSheet = function (string $css, ?string &$reason) use (&$sheetReasons): void {
            if (!array_key_exists($css, $sheetReasons)) {
                $sheetReasons[$css] = $this->isWellFormedStylesheet($css) ? null : 'malformed stylesheet';
                if (preg_match('/@namespace\b/i', $css)) $sheetReasons[$css] = '@namespace';
            }
            if (null !== $sheetReasons[$css]) $reason = $sheetReasons[$css];
        };
        $sharedReason = $unsafeReason;
        foreach ($shared as $css) $checkSheet($css, $sharedReason);
        $changes = $insertions = $siteInsertions = $reasons = array();
        $scoped = array();
        foreach ($pages as $owner => $sheets) {
            $units = array();
            $reason = $sharedReason;
            foreach ($sheets as $css) $checkSheet($css, $reason);
            if (null !== $reason) { $reasons[$owner] = $reason; continue; }
            foreach ($sheets as $css) $this->collectRuleUnits($css, array(), $units);
            $units = self::withoutIgnoredImports($units);
            if (null === $baseImports || self::routeImports($units) !== $baseImports) {
                $reasons[$owner] = 'different or non-leading @import rules';
                continue;
            }
            $cursor = 0;
            $localChanges = $localInsertions = $localSite = array();
            $matches = array();
            // Anchor unchanged rules before aligning declaration-only keys.
            // Otherwise an inserted rule with a common body (outline:none,
            // for example) consumes the next unchanged root/body rule and
            // shifts the whole run into complementary route forks.
            $exact = array();
            $unitKeys = array_map($key, $units);
            self::alignKeys(array_map($value, $units), array_map($value, $base), 0, count($units), 0, count($base), $exact);
            ksort($exact);
            $routeCursor = $baseCursor = 0;
            foreach ($exact + array(count($units) => count($base)) as $j => $i) {
                self::alignKeys($unitKeys, $baseKeys, $routeCursor, $j, $baseCursor, $i, $matches);
                if ($j < count($units)) $matches[$j] = $i;
                $routeCursor = $j + 1;
                $baseCursor = $i + 1;
            }
            foreach ($units as $j => $unit) {
                $match = $matches[$j] ?? null;
                if (null === $match) {
                    if (null !== $this->routeIndependentDefinition($unit)) $localSite[$cursor][] = $unit;
                    else $localInsertions[$cursor][] = $unit;
                    continue;
                }
                while ($cursor < $match) $localChanges[$cursor++] = null;
                if ($normal($unit) !== $normal($base[$match])) $localChanges[$match] = $unit;
                $cursor = $match + 1;
            }
            while ($cursor < count($base)) $localChanges[$cursor++] = null;
            // A definition the route drops or adds stays site-wide, unless the
            // route would then see a different body under the same name.
            $pageDefined = $defined;
            $touched = array();
            foreach ($localChanges as $i => $variant) {
                if (null === $baseDefinitions[$i]) continue;
                $touched[$baseDefinitions[$i]] = true;
                unset($localChanges[$i]);
            }
            foreach ($localSite as $list) foreach ($list as $unit) {
                $name = (string) $this->routeIndependentDefinition($unit);
                $touched[$name] = true;
                $pageDefined[$name][$value($unit)] = true;
            }
            foreach (array_keys($touched) as $name) {
                if (count($pageDefined[$name] ?? array()) > 1) { $reason = 'conflicting ' . $name; break; }
            }
            // Validate every affected selector before committing any route edits.
            foreach ($localChanges as $i => $variant) {
                foreach (array_filter(array($base[$i], $variant)) as $unit) {
                    $probe($unit, $reason);
                }
            }
            foreach ($localInsertions as $list) foreach ($list as $unit) {
                $probe($unit, $reason);
            }
            if (null !== $reason) { $reasons[$owner] = $reason; continue; }
            $scoped[] = (string) $owner;
            $defined = $pageDefined;
            foreach ($localChanges as $i => $variant) $changes[$i][$owner] = $variant;
            foreach ($localInsertions as $i => $list) $insertions[$i][$owner] = $list;
            foreach ($localSite as $i => $list) foreach ($list as $unit) {
                if (isset($baseValues[$value($unit)])) continue;
                $baseValues[$value($unit)] = true;
                $siteInsertions[$i][] = $unit;
            }
        }
        $renderPlan = array();
        $identities = array();
        foreach (array_keys($pages) as $owner) $identities[] = $routeIdentities[$owner] ?? (string) $owner;
        $routeClasses = $routeClasses ?: \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext::routeClasses($identities);
        $routeClass = static fn ($owner): string => $routeClasses[$routeIdentities[$owner] ?? (string) $owner];
        $unionOutput = array();
        $allRoutes = array_fill_keys(array_keys($pages), true);
        // Non-plan content is unknown, but imported engine classes can only
        // come from shared template parts. Never run a full matcher here.
        $baseOwner = '';
        while (isset($allRoutes[$baseOwner])) $baseOwner .= '#';
        $allRoutes[$baseOwner] = true;
        if (null !== $sharedMarkup) $markup[$baseOwner] = $sharedMarkup;
        $carriers = self::markerCarriers($markup);
        // Adjacent contributions with one context and byte-identical
        // declarations are scoped together: an arm's gate is the union of
        // the routes that carry it across the run, so complementary route
        // sets collapse to one ungated arm. Order within such a run cannot
        // change any cascade result. Lists that name different vendor pseudos
        // stay separate rules: a browser drops a whole list for one unknown name.
        $pending = null;
        $renderArms = function (array $members, array $prototype, string $lead, string $body) use (&$renderPlan, $routeClass, $routeSetClass, $allRoutes, $baseOwner, $carriers, $markup, $matchIndex): void {
            $groups = array();
            foreach ($members as $arm => $routes) {
                $outside = array_diff_key($allRoutes, $routes);
                $inert = !$outside;
                if (!$inert) {
                    $unproven = $outside;
                    foreach (self::requiredPageMarkers($arm) as $marker) {
                        // A missing required carrier disproves the arm on that
                        // document, including required ancestors and subjects,
                        // whatever state WordPress restores there: a state
                        // class or attribute never brings the marker back.
                        foreach ($unproven as $owner => $_) {
                            if (isset($markup[$owner]) && !isset($carriers[$marker][$owner]) && !isset($carriers[$marker][$baseOwner])) unset($unproven[$owner]);
                        }
                    }
                    $inert = !$unproven;
                    if (!$inert && !isset($unproven[$baseOwner]) && null !== $matchIndex) $inert = $matchIndex->inertOutside($arm, $unproven);
                    // Exclude only the routes that may match. One without the
                    // marker cannot, until it adopts the shared part that carries
                    // it, and then it needs this arm like the part's own routes.
                    if (isset($outside[$baseOwner])) $unproven[$baseOwner] = true;
                    $routes = array_diff_key($allRoutes, $unproven);
                    $outside = $unproven;
                }
                $scope = '';
                if (!$inert) {
                    if (null !== $routeSetClass) {
                        // The virtual base includes unknown, non-plan documents.
                        // Preserve that open-world complement with a negative set.
                        $negative = isset($routes[$baseOwner]);
                        $owners = array_keys($negative ? $outside : $routes);
                        $classes = array_map($routeClass, $owners);
                        // Singleton sets already have a materialized identity.
                        // Retain the compact legacy form for their complements too.
                        $class = 1 === count($classes) ? $classes[0] : $routeSetClass($classes);
                        $scope = ':where(:root' . ($negative ? ':not(.' . $class . ')' : (1 === count($classes) ? ':is(.' . $class . ')' : '.' . $class)) . ')';
                    } elseif (isset($routes[$baseOwner])) {
                        $scope = ':where(:root:not(' . implode(',', array_map(static fn ($owner): string => '.' . $routeClass($owner), array_keys($outside))) . '))';
                    } else {
                        $positive = ':where(:root:is(' . implode(',', array_map(static fn ($owner): string => '.' . $routeClass($owner), array_keys($routes))) . '))';
                        unset($outside[$baseOwner]);
                        // The exact marker excludes non-plan documents even when
                        // every plan route keeps this variant-only arm.
                        $negative = ':where(:root.be-r' . ($outside ? ':not(' . implode(',', array_map(static fn ($owner): string => '.' . $routeClass($owner), array_keys($outside))) . ')' : '') . ')';
                        $scope = strlen($positive) <= strlen($negative) ? $positive : $negative;
                    }
                }
                $groups[$scope][] = $arm;
            }
            // A gated arm that differs from an ungated arm of this run only
            // by a zero-weight exclusion matches a subset of it with the same
            // declarations and weight, so it changes nothing.
            $ungated = array_fill_keys($groups[''] ?? array(), true);
            foreach ($groups as $scope => $arms) {
                if ('' === $scope || array() === $ungated) continue;
                $groups[$scope] = array_values(array_filter($arms, static fn (string $arm): bool => !isset($ungated[self::withoutTrailingZeroWeightExclusion($arm)])));
                if (array() === $groups[$scope]) unset($groups[$scope]);
            }
            foreach ($groups as $scope => $arms) {
                $unit = $prototype;
                $unit['text'] = $lead . $body;
                $renderPlan[] = $unit + array('scope' => $scope, 'arms' => $arms, 'lead_bytes' => strlen($lead));
                $lead = '';
            }
        };
        $flush = static function () use (&$pending, $renderArms): void {
            if (null === $pending) return;
            ['lists' => $lists, 'prototype' => $prototype, 'lead' => $lead, 'body' => $body] = $pending;
            $pending = null;
            foreach ($lists as $members) {
                $renderArms($members, $prototype, $lead, $body);
                $lead = '';
            }
        };
        $emitArms = function (array $units, array $prototype) use (&$pending, &$unionOutput, &$armLists, $flush): void {
            [$lead, $rule] = self::splitLeadingComments($prototype['text']);
            $brace = (int) $this->nextRuleBoundary($rule, 0);
            $body = substr($rule, $brace);
            $lists = array();
            foreach ($units as $owner => $unit) {
                if (null === $unit) continue;
                $text = $unit['text'];
                if (!isset($armLists[$text])) {
                    [, $rule] = self::splitLeadingComments($text);
                    $start = (int) $this->nextRuleBoundary($rule, 0);
                    $armLists[$text] = (array) self::splitSelectorList(CssSelectorListCompactor::expand(CssSyntaxScanner::withoutComments(substr($rule, 0, $start))));
                }
                $pseudos = implode(',', self::uncommonPseudoNames(implode(',', $armLists[$text])));
                foreach ($armLists[$text] as $arm) {
                    $lists[$pseudos][trim($arm)][$owner] = true;
                }
            }
            $unionLead = $lead;
            foreach ($lists as $members) {
                $unionOutput[] = array('text' => $unionLead . implode(',', array_keys($members)) . $body) + $prototype;
                $unionLead = '';
            }
            if (null !== $pending && '' === $lead && $pending['prototype']['context'] === $prototype['context'] && $pending['body'] === $body) {
                foreach ($lists as $pseudos => $members) foreach ($members as $arm => $routes) {
                    $pending['lists'][$pseudos][$arm] = ($pending['lists'][$pseudos][$arm] ?? array()) + $routes;
                }
                return;
            }
            $flush();
            $pending = array('lists' => $lists, 'prototype' => $prototype, 'lead' => $lead, 'body' => $body);
        };
        for ($i = 0; $i <= count($base); ++$i) {
            if (isset($siteInsertions[$i])) $flush();
            foreach ($siteInsertions[$i] ?? array() as $unit) { $renderPlan[] = $unit; $unionOutput[] = $unit; }
            $groups = array();
            foreach ($insertions[$i] ?? array() as $owner => $units) foreach ($units as $ordinal => $unit) {
                $groupKey = serialize(array($ordinal, $key($unit)));
                $groups[$groupKey]['ordinal'] = $ordinal;
                $groups[$groupKey]['unit'] = $unit;
                $groups[$groupKey]['routes'][$owner] = $unit;
            }
            uasort($groups, static fn (array $a, array $b): int => $a['ordinal'] <=> $b['ordinal']);
            foreach ($groups as $group) $emitArms($group['routes'], $group['unit']);
            if ($i === count($base)) break;
            if (empty($changes[$i])) { $flush(); $renderPlan[] = $base[$i]; $unionOutput[] = $base[$i]; continue; }
            $units = array();
            foreach ($allRoutes as $owner => $_) $units[$owner] = array_key_exists($owner, $changes[$i]) ? $changes[$i][$owner] : $base[$i];
            $emitArms($units, $base[$i]);
        }
        $flush();
        // Match ArtifactCompiler's final serialization, not the expanded arms:
        // identical scope prefixes can ship once for an entire selector group.
        $recompact = static fn (string $css): string => count($pages) > 1 ? CssSelectorListCompactor::stylesheet($css, true) : $css;
        $unionBytes = strlen($recompact($this->serializeRuleUnits($unionOutput)));
        $output = array();
        $renderedBytes = 0;
        $checkAt = null === $routeByteLimit ? 0 : $unionBytes + $routeByteLimit;
        // Plan every group before rendering so fallback still registers the
        // same root classes and keeps every unsupported owner's diagnostic.
        $last = array_key_last($renderPlan);
        foreach ($renderPlan as $index => $unit) {
            if (isset($unit['scope'])) {
                ['scope' => $scope, 'arms' => $arms, 'lead_bytes' => $leadBytes] = $unit;
                if ('' !== $scope) {
                    $reason = null;
                    $arms = null === $routeSetClass || !str_contains($scope, '.be-rs-')
                        ? self::scopeRouteArms($arms, $scope, $reason, $parsedArms, $rootTokens)
                        : self::scopeRouteSubjects($arms, $scope, $reason, $parsedArms, $rootTokens);
                }
                $unit = array('context' => $unit['context'], 'dedupable' => $unit['dedupable'], 'text' => substr_replace($unit['text'], implode(',', $arms), $leadBytes, 0));
            }
            $output[] = $unit;
            if (null === $routeByteLimit) continue;
            $renderedBytes += strlen($unit['text']);
            if ($index === $last || $renderedBytes <= $checkAt || !$scoped || !str_ends_with($unit['text'], '}')) continue;
            // Appending complete rules cannot shrink the compacted prefix.
            // Subtract the entire unscoped union, not just the prefix:
            // later run merges can have negative growth.
            $prefix = $this->serializeRuleUnits($output);
            // The complete sheet might bypass compaction (e.g. @namespace).
            $routeBytes = min(strlen($prefix), strlen($recompact($prefix))) - $unionBytes;
            if ($routeBytes > $routeByteLimit) {
                return array('stylesheet' => implode("\n", $shared), 'scoped' => $scoped, 'reasons' => $reasons, 'route_bytes' => $routeBytes, 'stopped_early' => true);
            }
            // Do not repeatedly compact almost identical prefixes.
            $checkAt = $renderedBytes + max($renderedBytes >> 2, $routeByteLimit - $routeBytes);
        }
        $stylesheet = $this->serializeRuleUnits($output);
        $routeBytes = max(0, strlen($recompact($stylesheet)) - $unionBytes);
        return array('stylesheet' => $stylesheet, 'scoped' => $scoped, 'reasons' => $reasons, 'route_bytes' => $routeBytes);
    }

    /**
     * Imports must match byte-for-byte, in order, at the sheet top. Unlike
     * definitions they cannot be added or dropped independently by a route.
     *
     * @param list<array{context:list<string>,text:string,dedupable:bool}> $units
     * @return list<string>|null
     */
    private static function routeImports(array $units): ?array
    {
        $imports = array();
        $top = true;
        foreach ($units as $unit) {
            [, $rule] = self::splitLeadingComments($unit['text']);
            if (preg_match('/^@import\b/i', $rule)) {
                if (!$top || $unit['context']) return null;
                $imports[] = $unit['text'];
            } elseif ('' !== trim($rule) && !preg_match('/^@charset\b/i', $rule)) {
                $top = false;
            }
        }
        return $imports;
    }

    /**
     * Align a route's unit keys with the shared ones by patience diff: match the
     * common prefix and suffix, anchor on the longest ordered run of keys unique
     * to both windows, and recurse between anchors. A key repeated later in the
     * shared sheet can no longer pull every intervening unit out of alignment.
     *
     * @param list<string>     $route
     * @param list<string>     $base
     * @param array<int, int>  $matches Route index => shared index.
     */
    private static function alignKeys(array $route, array $base, int $from, int $to, int $baseFrom, int $baseTo, array &$matches): void
    {
        while ($from < $to && $baseFrom < $baseTo && $route[$from] === $base[$baseFrom]) $matches[$from++] = $baseFrom++;
        while ($from < $to && $baseFrom < $baseTo && $route[$to - 1] === $base[$baseTo - 1]) $matches[--$to] = --$baseTo;
        if ($from >= $to || $baseFrom >= $baseTo) return;
        $routeCounts = $baseCounts = $basePositions = array();
        for ($j = $from; $j < $to; $j++) $routeCounts[$route[$j]] = ($routeCounts[$route[$j]] ?? 0) + 1;
        for ($i = $baseFrom; $i < $baseTo; $i++) {
            $baseCounts[$base[$i]] = ($baseCounts[$base[$i]] ?? 0) + 1;
            $basePositions[$base[$i]] = $i;
        }
        $anchors = array();
        for ($j = $from; $j < $to; $j++) {
            if (1 === $routeCounts[$route[$j]] && 1 === ($baseCounts[$route[$j]] ?? 0)) $anchors[] = array($j, $basePositions[$route[$j]]);
        }
        if (!$anchors) {
            $cursor = $baseFrom;
            for ($j = $from; $j < $to; $j++) {
                for ($i = $cursor; $i < $baseTo; $i++) {
                    if ($route[$j] === $base[$i]) { $matches[$j] = $i; $cursor = $i + 1; break; }
                }
            }
            return;
        }
        // Longest increasing run of shared positions (patience sorting).
        $tails = $previous = array();
        foreach ($anchors as $a => [, $position]) {
            $low = 0;
            $high = count($tails);
            while ($low < $high) {
                $middle = ($low + $high) >> 1;
                if ($anchors[$tails[$middle]][1] < $position) $low = $middle + 1;
                else $high = $middle;
            }
            $previous[$a] = $low > 0 ? $tails[$low - 1] : -1;
            $tails[$low] = $a;
        }
        $chain = array();
        for ($a = (int) end($tails); $a >= 0; $a = $previous[$a]) $chain[] = $anchors[$a];
        foreach (array_reverse($chain) as [$j, $i]) {
            self::alignKeys($route, $base, $from, $j, $baseFrom, $i, $matches);
            $matches[$j] = $i;
            $from = $j + 1;
            $baseFrom = $i + 1;
        }
        self::alignKeys($route, $base, $from, $to, $baseFrom, $baseTo, $matches);
    }

    private static function withoutIgnoredImports(array $units): array
    {
        $top = true;
        $kept = array();
        foreach ($units as $unit) {
            [, $rule] = self::splitLeadingComments($unit['text']);
            if (preg_match('/^@import\b/i', $rule) && !$unit['context']) {
                if ($top) $kept[] = $unit;
                continue;
            }
            if ('' !== trim($rule) && !preg_match('/^@charset\b/i', $rule)) $top = false;
            $kept[] = $unit;
        }
        return $kept;
    }

    /**
     * The name a route-independent definition at-rule binds, or null for any
     * other unit. Same-name definitions with different bodies conflict.
     *
     * @param array{context:list<string>,text:string,dedupable:bool} $unit
     */
    private function routeIndependentDefinition(array $unit): ?string
    {
        $rule = trim(CssSyntaxScanner::withoutComments($unit['text']));
        if (!$this->isAtRule($rule)) return null;
        $name = self::atRuleName($rule);
        // A late @charset is ignored; dedupe it by text, never conflict.
        if ('charset' === $name) return '@charset ' . $rule;
        // A layer order statement names layers the same way on every route.
        if ('layer' === $name && str_ends_with($rule, ';')) return '@layer ' . $rule;
        $brace = $this->nextRuleBoundary($rule, 0);
        if (null === $brace || '{' !== $rule[$brace] || !str_ends_with($rule, '}')) return null;
        $prelude = trim(substr($rule, strlen($name) + 1, $brace - strlen($name) - 1));
        if (preg_match('/^(?:-[a-z]+-)?keyframes$/', $name)) return '@keyframes ' . trim($prelude, '"\'');
        if (in_array($name, array('counter-style', 'property', 'font-palette-values'), true)) return '@' . $name . ' ' . $prelude;
        if ('font-face' !== $name) return null;
        $descriptors = array();
        foreach (CssRuleAnalyzer::declarations(substr($rule, $brace + 1, -1), array('font-family', 'font-style', 'font-weight', 'font-stretch', 'unicode-range')) as $declaration) {
            $descriptors[$declaration['name']] = strtolower(trim($declaration['value'], '"\' '));
        }
        ksort($descriptors);
        return '@font-face ' . json_encode($descriptors);
    }

    /**
     * Split a unit into the comments before it and the rule itself.
     *
     * @return array{0:string,1:string}
     */
    private static function splitLeadingComments(string $text): array
    {
        $offset = 0;
        $length = strlen($text);
        while (true) {
            while ($offset < $length && CssSyntaxScanner::isCssWhitespace($text[$offset])) ++$offset;
            if (!str_starts_with(substr($text, $offset, 2), '/*')) break;
            $close = strpos($text, '*/', $offset + 2);
            if (false === $close) break;
            $offset = $close + 2;
        }
        return array(substr($text, 0, $offset), substr($text, $offset));
    }

    /** @param array{context:list<string>,text:string,dedupable:bool} $unit */
    private function probeRouteUnit(array $unit, ?string &$reason, array &$parsedArms): void
    {
        [, $rule] = self::splitLeadingComments($unit['text']);
        $brace = $this->nextRuleBoundary($rule, 0);
        if (null === $brace || '{' !== $rule[$brace] || $this->isAtRule($rule) || !$unit['dedupable']) { $reason = 'non-selector rule cannot be route scoped'; return; }
        $arms = self::splitSelectorList(trim(CssSyntaxScanner::withoutComments(substr($rule, 0, $brace))));
        if (null === $arms) { $reason = 'unparseable selector list'; return; }
        self::scopeRouteArms($arms, ':where(:root:is(.be-route-probe))', $reason, $parsedArms);
    }

    /**
     * @param list<string> $arms
     * @param array<string,true>|null $rootTokens Classes and ids any document root can carry; null when unknown.
     * @return list<string>
     */
    private static function scopeRouteSubjects(array $arms, string $scope, ?string &$reason, array &$parsedArms, ?array $rootTokens = null): array
    {
        // Test document membership on the subject, not on an assumed ancestor.
        // A class-led first compound can be either the root or a descendant;
        // prefixing the scope forks it into two arms for no semantic reason.
        // This zero-weight predicate covers both cases once, retaining every
        // authored compound, combinator and specificity (including :is()).
        $root = substr($scope, strlen(':where('), -1);
        $guard = ':where(' . $root . ',' . $root . ' *)';
        foreach ($arms as &$arm) {
            $tokens = CssSelectorTokenizer::tokenize($arm);
            $first = $tokens['compounds'][0];
            // Definite root anchors can merge the scope (including inside a
            // functional root arm); definite non-root types use an ancestor.
            // Both forms retain prefix factoring across selector groups.
            if (!preg_match('/^[*.#\[:]/', $first) || preg_match('/(?<![\w-])(?:html|:root)\b/i', $first)) {
                $scoped = self::scopeRouteArms(array($arm), $scope, $reason, $parsedArms);
                if (null !== $scoped) {
                    $arm = implode(',', $scoped);
                    continue;
                }
            }
            $last = count($tokens['compounds']) - 1;
            $span = $tokens['compound_spans'][$last];
            $pseudo = self::pseudoElementOffset($tokens['compounds'][$last]);
            $insert = null === $pseudo ? $span['end'] : $span['start'] + $pseudo;
            // A subject after a combinator has a parent or a previous sibling,
            // so it is never the root, and neither is a lone compound that
            // requires a type, class or id no document root carries: only the
            // descendant alternative can hold.
            $descendant = $tokens['supported'] && ($last > 0 || (null !== $rootTokens && !self::compoundMayMatchRoot($tokens['compounds'][0], $rootTokens)));
            $subjectGuard = $descendant ? ':where(' . $root . ' *)' : $guard;
            $arm = substr($arm, 0, $insert) . $subjectGuard . substr($arm, $insert);
        }
        unset($arm);
        return $arms;
    }

    /** @param array<string,true>|null $rootTokens Classes and ids any document root can carry; null when unknown. */
    private static function scopeRouteArms(array $arms, string $scope, ?string &$reason, array &$parsedArms, ?array $rootTokens = null): ?array
    {
        $rootAlternatives = array();
        foreach ($arms as &$arm) {
            $arm = trim($arm);
            if (!array_key_exists($arm, $parsedArms)) {
                $tokens = CssSelectorTokenizer::tokenize($arm);
                $structural = preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\[[^\]]*\]/s', '', $arm) ?? $arm;
                $parsedArms[$arm] = null;
                if ($tokens['supported'] && !str_contains($structural, '&') && !preg_match('/(?<!\|)\|(?!\|)/', $structural)) {
                    $first = $tokens['compounds'][0];
                    $end = $tokens['compound_spans'][0]['end'];
                    // A pseudo-element ends its compound: merge before it.
                    $insert = 1 === count($tokens['compounds']) ? (self::pseudoElementOffset($first) ?? $end) : $end;
                    $parsedArms[$arm] = array($first, $end, $insert);
                }
            }
            if (null === $parsedArms[$arm]) { $reason = 'unparseable or relative selector'; return null; }
            [$first, $end, $insert] = $parsedArms[$arm];
            if (preg_match('/^(?:html(?=[.#:\[]|$)|:root(?=[.#:\[]|$))/i', $first)) {
                $arm = substr($arm, 0, $insert) . $scope . substr($arm, $insert);
                continue;
            }
            $functional = preg_match('/(?<![\w-])(?:html|:root)\b/i', $first) ? self::scopeFunctionalRoot($first, $scope, $reason, $parsedArms, $rootTokens) : null;
            if (null !== $reason) return null;
            if (null !== $functional) {
                $arm = $functional . substr($arm, $end);
                continue;
            }
            // Class/universal/attribute/pseudo arms may themselves match html.
            // Retain that match as well as descendants without adding weight,
            // unless the leading compound requires a type, class or id no
            // document root carries: that alternative can never match.
            if (preg_match('/^[*.#\[:]/', $first) && (null === $rootTokens || self::compoundMayMatchRoot($first, $rootTokens))) {
                $rootAlternatives[] = substr($arm, 0, $insert) . $scope . substr($arm, $insert);
            }
            $arm = $scope . ' ' . $arm;
        }
        unset($arm);
        return array_merge($arms, $rootAlternatives);
    }

    /**
     * Scope the first `:is()`/`:where()` argument list in $compound that
     * tests the root, or null when the root test sits elsewhere (`:not()`,
     * `:has()`), where an ancestor scope is already exact.
     */
    private static function scopeFunctionalRoot(string $compound, string $scope, ?string &$reason, array &$parsedArms, ?array $rootTokens = null): ?string
    {
        if (!preg_match_all('/:(?:is|where|matches|-webkit-any|-moz-any)\(/i', $compound, $matches, PREG_OFFSET_CAPTURE)) return null;
        foreach ($matches[0] as [$open, $offset]) {
            $start = $offset + strlen($open);
            if (0 !== self::parenDepth(substr($compound, 0, $offset))) continue;
            $close = self::closingParen($compound, $start - 1);
            if (null === $close) continue;
            $argument = substr($compound, $start, $close - $start);
            if (!preg_match('/(?<![\w-])(?:html|:root)\b/i', $argument)) continue;
            $alternatives = self::splitSelectorList($argument);
            if (null === $alternatives) { $reason = 'unparseable functional root selector'; return null; }
            $scoped = self::scopeRouteArms($alternatives, $scope, $reason, $parsedArms, $rootTokens);
            if (null === $scoped) return null;
            return substr($compound, 0, $start) . implode(',', $scoped) . substr($compound, $close);
        }
        return null;
    }

    /** Class names WordPress, its editor or the engine may put on a document root. */
    private const ROOT_MINTED_CLASS = '/^(?:wp-|is-|has-|blocks-engine-|be-|route-class-|editor-|block-editor-|components-)/';

    /**
     * Engine classes only a block carrier wears: a marker's role class and the
     * subject classes restating a carrier's source tag and class tokens
     * ({@see \Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker}).
     * The document root receives route classes and attribute-state markers,
     * never a carrier's role or subject, so these mint nothing on a root.
     */
    private const CARRIER_ONLY_CLASS = '/^blocks-engine-(?:role-|subject(?:$|-tag-|-class-))/';

    /**
     * Whether a compound could match a document root, given every class and
     * id some root carries. Classes WordPress, the editor or the engine mint
     * (route classes and root-owned state markers among them) may sit on any
     * root. A leading type other than html, a required class or id absent
     * from every root, or a positive `:is()`/`:where()` whose every alternative is such
     * a compound disproves the match. Negations, `:has()`, attributes,
     * escapes and complex alternatives prove nothing and keep it possible.
     *
     * @param array<string,true> $rootTokens
     */
    public static function compoundMayMatchRoot(string $compound, array $rootTokens): bool
    {
        if (str_contains($compound, '|') || 1 === preg_match('/[^\x20-\x7E]/', $compound)) return true;
        $length = strlen($compound);
        if (preg_match('/^[A-Za-z][\w-]*/', $compound, $type) && 'html' !== strtolower($type[0])) return false;
        for ($i = 0; $i < $length; ++$i) {
            $char = $compound[$i];
            if ('"' === $char || "'" === $char) {
                $close = strpos($compound, $char, $i + 1);
                if (false === $close) return true;
                $i = $close;
            } elseif ('[' === $char || '(' === $char) {
                $close = self::closingBracket($compound, $i);
                if (null === $close) return true;
                $i = $close;
            } elseif (('.' === $char || '#' === $char) && preg_match('/\G(?:[\w-]|\\\\[0-9a-fA-F]{1,6} ?|\\\\[^\n\r\f0-9a-fA-F])+/', $compound, $name, 0, $i + 1)) {
                if (!self::rootMayCarry(CssIdent::unescape($name[0]), '.' === $char, $rootTokens)) return false;
                $i += strlen($name[0]);
            } elseif (':' === $char && preg_match('/\G:(?:is|where|matches|-webkit-any|-moz-any)\(/i', $compound, $open, 0, $i)) {
                $start = $i + strlen($open[0]);
                $close = self::closingBracket($compound, $start - 1);
                if (null === $close) return true;
                $alternatives = self::splitSelectorList(substr($compound, $start, $close - $start));
                if (null !== $alternatives && array() !== $alternatives) {
                    $possible = false;
                    foreach ($alternatives as $alternative) {
                        $tokens = CssSelectorTokenizer::tokenize(trim($alternative));
                        if (!$tokens['supported'] || 1 !== count($tokens['compounds']) || self::compoundMayMatchRoot($tokens['compounds'][0], $rootTokens)) { $possible = true; break; }
                    }
                    if (!$possible) return false;
                }
                $i = $close;
            } elseif (':' === $char && preg_match('/\G::?[\w-]+/', $compound, $pseudo, 0, $i)) {
                $i += strlen($pseudo[0]) - 1;
            }
        }
        return true;
    }

    /**
     * Root tokens are the `[\w-]+` runs of root class/id attributes and of
     * scripts, so a root carrying a name yields every run of that name. One
     * missing run proves no document root carries it (an escaped utility like
     * `hover:bg-primary/90` included).
     *
     * @param array<string,true> $rootTokens
     */
    private static function rootMayCarry(string $name, bool $class, array $rootTokens): bool
    {
        if ($class && 1 === preg_match(self::ROOT_MINTED_CLASS, $name) && 1 !== preg_match(self::CARRIER_ONLY_CLASS, $name)) return true;
        preg_match_all('/[\w-]+/', $name, $runs);
        if (array() === $runs[0]) return true;
        foreach ($runs[0] as $run) {
            if (!isset($rootTokens[$run])) return false;
        }
        return true;
    }

    /** Offset of the bracket or parenthesis closing the one at $open, outside strings. */
    private static function closingBracket(string $text, int $open): ?int
    {
        $stack = array();
        $quote = null;
        for ($i = $open, $length = strlen($text); $i < $length; ++$i) {
            $char = $text[$i];
            if (null !== $quote) {
                if ('\\' === $char) ++$i;
                elseif ($char === $quote) $quote = null;
                continue;
            }
            if ('"' === $char || "'" === $char) $quote = $char;
            elseif ('(' === $char) $stack[] = ')';
            elseif ('[' === $char) $stack[] = ']';
            elseif (')' === $char || ']' === $char) {
                if (array_pop($stack) !== $char) return null;
                if (array() === $stack) return $i;
            }
        }
        return null;
    }

    /**
     * Whether any compound of a complex selector names a pseudo-element. Such
     * a selector is not valid inside `:is()`/`:where()`, where it matches
     * nothing. An unreadable selector is reported as naming none.
     */
    public static function namesPseudoElement(string $selector): bool
    {
        $tokens = CssSelectorTokenizer::tokenize(trim($selector));
        if (!$tokens['supported']) return false;
        foreach ($tokens['compounds'] as $compound) {
            if (null !== self::pseudoElementOffset($compound)) return true;
        }
        return false;
    }

    /** Byte offset of a top-level pseudo-element in a compound, if any. */
    public static function pseudoElementOffset(string $compound): ?int
    {
        $state = CssSyntaxScanner::state();
        $length = strlen($compound);
        for ($offset = 0; $offset < $length; ) {
            $topLevel = CssSyntaxScanner::isTopLevel($state);
            $next = CssSyntaxScanner::consume($compound, $offset, $state);
            if (null === $next) return null;
            if ($topLevel && $next === $offset + 1 && ':' === $compound[$offset]) {
                if (':' === ($compound[$offset + 1] ?? '') || preg_match('/\G:(?:before|after|first-line|first-letter)(?![\w-])/i', $compound, $_, 0, $offset)) return $offset;
            }
            $offset = $next;
        }
        return null;
    }

    private static function parenDepth(string $value): int
    {
        $state = CssSyntaxScanner::state();
        $length = strlen($value);
        for ($offset = 0; $offset < $length; ) {
            $next = CssSyntaxScanner::consume($value, $offset, $state);
            if (null === $next) return -1;
            $offset = $next;
        }
        return $state['parens'];
    }

    private static function closingParen(string $value, int $open): ?int
    {
        $state = CssSyntaxScanner::state();
        $length = strlen($value);
        for ($offset = $open; $offset < $length; ) {
            $next = CssSyntaxScanner::consume($value, $offset, $state);
            if (null === $next) return null;
            if ($next === $offset + 1 && ')' === $value[$offset] && 0 === $state['parens'] && '' === $state['quote'] && !$state['comment']) return $offset;
            $offset = $next;
        }
        return null;
    }

    /**
     * The cascade families a rule unit declares: a property, without vendor
     * prefix, reduced to the shorthand that also sets it, so a shorthand and
     * its longhands share a family. Custom properties are their own family.
     * A statement without a block declares nothing. A rule whose declarations
     * cannot be read (or that sets `all`) reports the wildcard family, which
     * overlaps every other.
     *
     * @return array<string, true>
     */
    private static function cascadePropertyFamilies(string $rule): array
    {
        return array_fill_keys(CssRuleTreeCache::memo('cascade-property-families', $rule, static fn (): array => array_map('strval', array_keys(self::parseCascadePropertyFamilies($rule)))), true);
    }

    /** @return array<string, true> */
    private static function parseCascadePropertyFamilies(string $rule): array
    {
        $brace = self::blockStart($rule);
        if ( false !== $brace && '' === trim(substr(trim($rule), $brace + 1, -1)) ) {
            return array();
        }
        if ( false === $brace ) {
            // A statement — @charset, @import, @namespace, a layer list —
            // declares no property, so it competes with no rule.
            return array();
        }
        if ( ! str_ends_with(trim($rule), '}') || ! preg_match_all('/(?:^|[;{}])\\s*(-{0,2}[a-zA-Z_][a-zA-Z0-9_-]*)\\s*:/', substr($rule, $brace + 1), $matches) ) {
            return array( '*' => true );
        }
        $aliases = array( 'top' => 'inset', 'right' => 'inset', 'bottom' => 'inset', 'left' => 'inset', 'row' => 'gap', 'column' => 'gap', 'align' => 'place', 'justify' => 'place', 'inline' => 'size', 'block' => 'size', 'width' => 'size', 'height' => 'size', 'min' => 'size', 'max' => 'size', 'line' => 'font', 'columns' => 'gap' );
        $families = array();
        foreach ( $matches[1] as $property ) {
            $property = strtolower($property);
            if ( str_starts_with($property, '--') ) {
                $families[ $property ] = true;
                continue;
            }
            $root = explode('-', CssPropertyName::unprefixed($property))[0];
            $families[ 'all' === $root ? '*' : ( $aliases[ $root ] ?? $root ) ] = true;
        }
        return $families;
    }

    /** @param array<string, true> $families @param array<string, true> $kept */
    private static function cascadeFamiliesOverlap(array $families, array $kept): bool
    {
        return array() !== $families && array() !== $kept && ( isset($families['*']) || isset($kept['*']) || array() !== array_intersect_key($families, $kept) );
    }

    /** @param array{context: list<string>, text: string, dedupable: bool} $unit */
    private static function ruleUnitKey(array $unit): string
    {
        $source = serialize(array( $unit['context'], $unit['text'] ));
        return (string) CssRuleTreeCache::memo('rule-unit-key', $source, static fn (): array => array( self::parseRuleUnitKey($unit) ))[0];
    }

    /** @param array{context: list<string>, text: string, dedupable: bool} $unit */
    private static function parseRuleUnitKey(array $unit): string
    {
        return md5(implode("\0", array_map(self::normalizedCss(...), $unit['context'])) . "\0" . self::normalizedCss($unit['text']), true);
    }

    /**
     * Where a rule's block opens. A quoted attribute value may hold a brace
     * of its own (`[data-state*='"pose":{']`), which opens nothing.
     */
    private static function blockStart(string $rule): int|false
    {
        $brace = strpos($rule, '{');
        if ( false === $brace || strcspn($rule, "\"'\\", 0, $brace) === $brace ) {
            return $brace;
        }
        return preg_match('~^(?:[^"\'\\\\{/]++|\\\\.|"(?:[^"\\\\]++|\\\\.)*+"|\'(?:[^\'\\\\]++|\\\\.)*+\'|/\*.*?\*/|/)*+\{~s', $rule, $match) ? strlen($match[0]) - 1 : false;
    }

    /** The arm without a final `:not(:where(...))` (zero specificity), or the arm itself. */
    private static function withoutTrailingZeroWeightExclusion(string $arm): string
    {
        if (!str_ends_with($arm, '))')) return $arm;
        $depth = 0;
        for ($index = strlen($arm) - 1; $index >= 0; --$index) {
            if (')' === $arm[$index]) ++$depth;
            elseif ('(' === $arm[$index] && 0 === --$depth) {
                $start = $index - 4;
                return $start > 0 && str_starts_with(substr($arm, $start), ':not(:where(') ? substr($arm, 0, $start) : $arm;
            }
        }
        return $arm;
    }

    private function serializeRuleUnits(array $units): string
    {
        $output = '';
        $open = array();
        foreach ( $units as $unit ) {
            $shared = 0;
            while ( $shared < count($open) && $shared < count($unit['context']) && $open[ $shared ] === $unit['context'][ $shared ] ) {
                ++$shared;
            }
            $output .= str_repeat('}', count($open) - $shared);
            foreach ( array_slice($unit['context'], $shared) as $prelude ) {
                $output .= $prelude . '{';
            }
            $open = $unit['context'];
            $output .= $unit['text'];
        }

        return $output . str_repeat('}', count($open));
    }

    /**
     * Flatten a stylesheet into rules keyed by their enclosing conditional groups.
     *
     * @param list<string> $context
     * @param list<array{context: list<string>, text: string, dedupable: bool}> $units
     */
    private function collectRuleUnits(string $css, array $context, array &$units): void
    {
        $this->collectTreeUnits($this->tree($css), -1, $context, $units);
    }

    private function collectTreeUnits(CssRuleTree $tree, int $scope, array $context, array &$units): void
    {
        $css = $tree->source;
        $offset = $scope + 1;
        foreach ($tree->rules($scope) as $rule) {
            ['start' => $start, 'boundary' => $boundary, 'end' => $end] = $rule;
            $prelude = substr($css, $start, $boundary - $start);
            $atRule = $this->isAtRule($prelude) ? self::atRuleName($prelude) : '';
            $layerPrelude = 'layer' === $atRule ? trim(CssSyntaxScanner::withoutComments($prelude)) : '';
            $anonymousLayer = 'layer' === $atRule && '' === trim(substr($layerPrelude, strlen('@layer')));
            if ('{' === $css[$boundary] && '' !== $atRule && $this->walksNestedRules($prelude) && !$anonymousLayer) {
                $nested = $context;
                $nested[] = trim($prelude);
                $this->collectTreeUnits($tree, $boundary, $nested, $units);
            } else {
                $units[] = array('context' => $context, 'text' => substr($css, $start, $end - $start + 1), 'dedupable' => !in_array($atRule, array('charset', 'import', 'layer', 'namespace'), true));
            }
            $offset = $end + 1;
        }
        $limit = -1 === $scope ? strlen($css) : $tree->blockEnd($scope);
        $tail = substr($css, $offset, $limit - $offset);
        // Commented-out rules inside a group carry nothing a route could scope.
        if ('' !== trim(array() === $context ? $tail : CssSyntaxScanner::withoutComments($tail))) $units[] = array('context' => $context, 'text' => $tail, 'dedupable' => false);
    }

    /**
     * Drop the top-level `@import` and `@namespace` statements a browser
     * ignores because of where they stand.
     *
     * `@import` is valid only before every rule other than `@charset` and
     * `@layer` statements; `@namespace` only after those and before every
     * other rule (CSS Cascade 5 §6.1, CSS Namespaces 3 §2). A misplaced one
     * is not part of the source cascade. Kept, it becomes valid as soon as
     * pruning removes the rules before it or a split moves it into another
     * sheet's preamble: an `@import` would then load a stylesheet the source
     * never applied, and a default `@namespace` would stop every untyped
     * selector in the sheet from matching HTML elements.
     */
    public function withoutIgnoredStatements(string $stylesheet): string
    {
        if ( ! str_contains($stylesheet, '@') || ! preg_match('/@(?:import|namespace)\b/i', $stylesheet) ) {
            return $stylesheet;
        }
        $tree = $this->tree($stylesheet);
        if ( ! $tree->recoverable ) {
            return $stylesheet;
        }
        // 0: @import allowed, 1: @namespace allowed, 2: neither.
        $phase = 0;
        $ignored = array();
        foreach ( $tree->rules() as $rule ) {
            ['start' => $start, 'boundary' => $boundary, 'end' => $end] = $rule;
            $prelude = substr($stylesheet, $start, $boundary - $start);
            $name = $this->isAtRule($prelude) ? self::atRuleName($prelude) : '';
            $statement = ';' === $stylesheet[ $boundary ];
            if ( $statement && 'import' === $name ) {
                if ( 0 !== $phase ) $ignored[] = array( $start, $end );
                continue;
            }
            if ( $statement && 'namespace' === $name ) {
                if ( 2 === $phase ) $ignored[] = array( $start, $end );
                else $phase = 1;
                continue;
            }
            if ( $statement && 'charset' === $name ) {
                continue;
            }
            if ( $statement && 'layer' === $name && 0 === $phase ) {
                continue;
            }
            $phase = 2;
        }
        foreach ( array_reverse($ignored) as [ $start, $end ] ) {
            $stylesheet = substr($stylesheet, 0, $start) . substr($stylesheet, $end + 1);
        }

        return $stylesheet;
    }

    /**
     * @return array{preamble: string, stylesheet: string, statements: list<string>}
     */
    public function splitLeadingAtRulePreamble(string $stylesheet): array
    {
        $offset = 0;
        $length = strlen($stylesheet);
        $statements = array();
        while ( $offset < $length ) {
            $boundary = $this->nextRuleBoundary($stylesheet, $offset);
            if ( null === $boundary || ';' !== $stylesheet[ $boundary ] ) {
                break;
            }

            $statement = substr($stylesheet, $offset, $boundary - $offset + 1);
            if ( ! in_array(self::atRuleName($statement), array( 'charset', 'import', 'namespace', 'layer' ), true) ) {
                break;
            }
            $statements[] = $statement;
            $offset = $boundary + 1;
        }

        return array(
            'preamble'   => substr($stylesheet, 0, $offset),
            'stylesheet' => substr($stylesheet, $offset),
            'statements' => $statements,
        );
    }

    /**
     * Split a selector list only at top-level commas. Null indicates malformed CSS.
     *
     * @return list<string>|null
     */
    public static function splitSelectorList(string $prelude): ?array
    {
        // Without lexical delimiters, every comma is structural. Do not let
        // these cheap lists displace syntax that actually needs to be cached.
        if (strlen($prelude) === strcspn($prelude, "\\\"'/()[]")) {
            return explode(',', $prelude);
        }
        $result = CssRuleTreeCache::memo('selectors', $prelude, static fn (): array|int => self::splitSelectorListUncached($prelude) ?? 0);
        return is_array($result) ? $result : null;
    }

    /** A string, a parenthesized group or an attribute block. */
    private const SELECTOR_GROUP = '(?:"[^"]*+"|\'[^\']*+\'|(?<group>\((?:[^()\[\]"\']++|"[^"]*+"|\'[^\']*+\'|\[(?:[^()\[\]"\']++|"[^"]*+"|\'[^\']*+\')*+\]|(?&group))*+\))|\[(?:[^()\[\]"\']++|"[^"]*+"|\'[^\']*+\')*+\])';

    private static function splitSelectorListUncached(string $prelude): ?array
    {
        // Balanced groups and plain strings, without escapes, comments or an
        // unquoted url(): the regular expression engine skips them as a whole.
        if ( strlen($prelude) === strcspn($prelude, "\\/{};\r\n\f\0") && false === stripos($prelude, 'url(')
            && 1 === preg_match('~^(?:[^()\[\]"\']++|' . self::SELECTOR_GROUP . ')*+$~D', $prelude) ) {
            $parts = preg_split('~' . self::SELECTOR_GROUP . '(*SKIP)(*FAIL)|,~', $prelude);
            if ( is_array($parts) ) {
                return $parts;
            }
        }
        $parts  = array();
        $start  = 0;
        $state  = CssSyntaxScanner::state();
        $length = strlen($prelude);

        for ( $index = 0; $index < $length; ) {
            // Grouped and literal commas cannot end the inert run.
            $stops = 0 === $state['parens'] && 0 === $state['brackets'] ? ',' : '';
            $index = CssSyntaxScanner::inertEnd($prelude, $index, $state, $stops);
            if ( $index >= $length ) break;
            if ( ',' === $prelude[ $index ] ) {
                $parts[] = substr($prelude, $start, $index - $start);
                $start   = ++$index;
                continue;
            }
            $next = CssSyntaxScanner::consume($prelude, $index, $state);
            if ( null === $next ) {
                return null;
            }
            $index = $next;
        }

        if ( ! CssSyntaxScanner::isComplete($state) ) {
            return null;
        }

        $parts[] = substr($prelude, $start);
        return $parts;
    }

    /**
     * Cache syntax only, never callback results: projection callbacks record
     * bindings and depend on the current emitted markup and ancestor context.
     *
     * @return list<array{start: int, boundary: int, end: int, prelude: string, body: string, kind: int}>
     */
    private function renderScope(CssRuleTree $tree, int $scope): array
    {
        $scopes = $this->renderScopes[$tree] ?? array();
        if (isset($scopes[$scope])) return $scopes[$scope];
        $records = array();
        $doubtful = $tree->hasDoubtfulPreludes();
        foreach ($tree->rules($scope) as $rule) {
            ['start' => $start, 'boundary' => $boundary, 'end' => $end] = $rule;
            if (';' === $tree->source[$boundary] || ($doubtful && $tree->hasInvalidPrelude($start))) continue;
            $prelude = substr($tree->source, $start, $boundary - $start);
            $body = substr($tree->source, $boundary + 1, $end - $boundary - 1);
            $first = self::firstSignificantCharacter($prelude);
            $kind = '@' === $first ? ($this->walksNestedRules($prelude) ? 2 : 0) : ('' !== $first && !($doubtful && $tree->hasUnbalancedPrelude($start)) ? 1 : 0);
            $records[] = array_merge($rule, array('prelude' => $prelude, 'body' => $body, 'kind' => $kind));
        }
        $scopes[$scope] = $records;
        $this->renderScopes[$tree] = $scopes;
        return $records;
    }

    private function renderTree(CssRuleTree $tree, int $scope, callable $selector, ?callable $style, array $ancestors): string
    {
        $css = $tree->source;
        $offset = $scope + 1;
        $limit = -1 === $scope ? strlen($css) : $tree->blockEnd($scope);
        $output = '';
        foreach ($this->renderScope($tree, $scope) as $rule) {
            ['start' => $start, 'boundary' => $boundary, 'end' => $end, 'prelude' => $prelude, 'body' => $body, 'kind' => $kind] = $rule;
            $replacement = null;
            if (2 === $kind) {
                $nested = $ancestors;
                $nested[] = trim(CssSyntaxScanner::withoutComments($prelude));
                $changed = $this->renderTree($tree, $boundary, $selector, $style, $nested);
                if ($changed !== $body) $replacement = $prelude . '{' . $changed . '}';
            } elseif (1 === $kind) {
                if (null !== $style) $replacement = $style($prelude, $body, $ancestors);
                else {
                    $changed = $selector($prelude, $body, $ancestors);
                    if (is_array($changed)) {
                        $replacement = '';
                        foreach ($changed as $part) $replacement .= $part['prelude'] . '{' . $part['body'] . '}';
                    } elseif ($changed !== $prelude) $replacement = $changed . '{' . $body . '}';
                }
            }
            if (null !== $replacement) {
                $output .= substr($css, $offset, $start - $offset) . $replacement;
                $offset = $end + 1;
            }
        }
        return $output . substr($css, $offset, $limit - $offset);
    }

    /** @param callable(string, string, list<string>): void $visitStyleRule @param callable(string, string): void|null $visitKeyframes @param list<string> $ancestors */
    private function visitRules(string $css, ?callable $visitStyleRule, ?callable $visitKeyframes, array $ancestors): void
    {
        $this->visitTree($this->tree($css), -1, $visitStyleRule, $visitKeyframes, $ancestors);
    }

    private function visitTree(CssRuleTree $tree, int $scope, ?callable $visitStyleRule, ?callable $visitKeyframes, array $ancestors): void
    {
        $doubtful = $tree->hasDoubtfulPreludes();
        foreach ($tree->rules($scope) as $rule) {
            ['start' => $start, 'boundary' => $boundary, 'end' => $end] = $rule;
            if (';' === $tree->source[$boundary] || ($doubtful && $tree->hasInvalidPrelude($start))) continue;
            $rawPrelude = substr($tree->source, $start, $boundary - $start);
            $prelude = CssSyntaxScanner::withoutComments($rawPrelude);
            $first = self::firstSignificantCharacter($prelude);
            if ('@' === $first) {
                $name = self::atRuleName($prelude);
                if (null !== $visitKeyframes && ('keyframes' === $name || str_ends_with($name, '-keyframes'))) {
                    $animationName = self::keyframesAnimationName($prelude);
                    if ('' !== $animationName) $visitKeyframes($animationName, substr($tree->source, $boundary + 1, $end - $boundary - 1));
                } elseif ($this->walksNestedRules($prelude)) {
                    $nested = $ancestors;
                    $nested[] = trim($prelude);
                    $this->visitTree($tree, $boundary, $visitStyleRule, $visitKeyframes, $nested);
                }
            } elseif (null !== $visitStyleRule && '' !== $first) {
                // The tree already checked lexical balance. Revalidate only
                // when comment removal changed the token stream (e.g. a slash
                // and a star on either side can form a new comment opener).
                $valid = $rawPrelude === $prelude
                    ? !($doubtful && $tree->hasUnbalancedPrelude($start))
                    : null !== self::splitSelectorList($prelude);
                if ($valid) $visitStyleRule($prelude, substr($tree->source, $boundary + 1, $end - $boundary - 1), $ancestors);
            }
        }
    }

    private static function keyframesAnimationName(string $prelude): string
    {
        $name = trim((string) preg_replace('#/\\*.*?\\*/#s', ' ', $prelude));
        $name = trim((string) preg_replace('/^@[A-Za-z-]+/', '', $name));
        if ( 2 <= strlen($name) && ( ('"' === $name[0] && '"' === substr($name, -1)) || ("'" === $name[0] && "'" === substr($name, -1)) ) ) {
            $name = substr($name, 1, -1);
        }

        return trim($name);
    }

    private function nextRuleBoundary(string $css, int $offset): ?int
    {
        return $this->tree($css)->nextBoundary($offset);
    }

    private function isAtRule(string $prelude): bool
    {
        return '@' === self::firstSignificantCharacter($prelude);
    }

    public function nestsStyleRules(string $prelude): bool
    {
        return $this->isAtRule($prelude) && $this->walksNestedRules($prelude);
    }

    private function walksNestedRules(string $prelude): bool
    {
        return in_array(self::atRuleName($prelude), array( 'container', 'layer', 'media', 'scope', 'starting-style', 'supports' ), true);
    }

    private function isWellFormedStylesheet(string $css): bool
    {
        return $this->tree($css)->wellFormed;
    }

    private static function firstSignificantCharacter(string $value): string
    {
        if ( str_contains($value, '/*') ) $value = CssSyntaxScanner::withoutComments($value);
        return $value[ strspn($value, " \t\n\r\f") ] ?? '';
    }

    private static function atRuleName(string $prelude): string
    {
        return preg_match('/^\s*@([a-z-]+)/i', CssSyntaxScanner::withoutComments($prelude), $match) ? strtolower($match[1]) : '';
    }
}
