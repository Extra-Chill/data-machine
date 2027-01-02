<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use DOMElement;

use function array_key_exists;
use function count;
use function in_array;

/**
 * Resolves bounded custom-property rules at a form element's cascade scope.
 *
 * An instance lives as long as its selector match cache and assumes the same
 * stable source DOM. Every value a form resolves walks the same ancestors
 * against the same rules, so each ancestor's computed custom properties are
 * kept per rule set and condition and shared by its descendants. Entries are
 * filed under the element's object id and hold the element, so PHP cannot give
 * that id to another one: `===` proves an entry belongs to the element asked.
 */
final class FormCustomPropertyResolver
{
    private const MAX_EXPANSION_DEPTH = 5;
    private const DEFAULT_VIEWPORT_PX = 1280;
    private const MAX_REMEMBERED_RULE_SETS = 8;

    /** @var array<string, array<int, array{node: DOMElement, properties: array<string, string>, state: string}>> Scope key, then object id. */
    private array $computedAt = array();

    /** @var array<string, array<string, array<string, string>>> Computed properties by rule set key, then cascade state. */
    private array $computedStates = array();

    /** @var array<string, array<int, array{node: DOMElement, rules: list<int|string>}>> Rule set key, then object id. */
    private array $matchingRules = array();

    /** @var array<string, array<string, mixed>> {@see CssSubjectIndex} by rule set key. */
    private array $ruleSubjects = array();

    /** @var array<string, array<int, array{node: DOMElement, conditions: array<string, array<string, mixed>>}>> Rule set key, then object id. */
    private array $matchingConditions = array();

    /** @var list<array{0: list<array<string, mixed>>, 1: string}> Rule lists already keyed, oldest first. */
    private array $ruleSetKeys = array();

    private static int $computedDeclarations = 0;

    private static int $expansions = 0;

    public function __construct(private readonly ?CssSelectorMatchCache $cache = null)
    {
    }

    /**
     * Custom-property declarations computed since process start; observable
     * for tests. Each media condition is its own scope, so this must not grow
     * with conditions times the properties every scope inherits.
     */
    public static function computedDeclarations(): int
    {
        return self::$computedDeclarations;
    }

    /**
     * Values expanded since process start; observable for tests. A condition
     * that leaves an element's custom properties alone must not add to it.
     */
    public static function expansions(): int
    {
        return self::$expansions;
    }

    /** @param list<array<string, mixed>> $rules */
    public function resolve(string $value, DOMElement $element, ?array $condition, array $rules, bool $unconditionalBase = false): string
    {
        if ( ! str_contains($value, 'var(') ) {
            return trim($value);
        }
        return self::expand($value, $this->propertiesAt($element, $condition, $rules, $unconditionalBase));
    }

    /** @param array<string, string> $customProperties */
    private static function expand(string $value, array $customProperties): string
    {
        ++self::$expansions;
        return CssVariableExpander::expand($value, static fn (string $name): ?string => $customProperties[$name] ?? null) ?? trim($value);
    }

    /** @param list<array<string, mixed>> $rules @return list<array<string, mixed>> */
    public function conditionsChanging(string $value, DOMElement $element, array $rules, bool $unconditionalBase = false): array
    {
        if ( ! str_contains($value, 'var(') ) {
            return array();
        }
        $baseProperties = $this->propertiesAt($element, null, $rules, $unconditionalBase);
        $base = self::expand($value, $baseProperties);
        $conditions = array();
        foreach ( $this->conditionsMatching($element, $rules) as $key => $condition ) {
            // Equal properties expand to the same value.
            $properties = $this->propertiesAt($element, $condition, $rules, false);
            if ( $properties !== $baseProperties && self::expand($value, $properties) !== $base ) {
                $conditions[$key] = $condition;
            }
        }
        return array_values($conditions);
    }

    /**
     * The distinct conditions of the rules that match the element or one of
     * its ancestors, in rule order. They do not depend on the value being
     * resolved, so the ancestors are walked once per element and rule set
     * instead of once per value.
     *
     * @param list<array<string, mixed>> $rules
     * @return array<string, array<string, mixed>> Encoded condition to condition.
     */
    private function conditionsMatching(DOMElement $element, array $rules): array
    {
        $ruleSet = $this->ruleSetKey($rules);
        $id = spl_object_id($element);
        $known = $this->matchingConditions[$ruleSet][$id] ?? null;
        if ( null !== $known && $known['node'] === $element ) {
            return $known['conditions'];
        }
        // From the per-node match lists propertiesAt() already keeps.
        $matchedRules = array();
        for ( $ancestor = $element; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode instanceof DOMElement ? $ancestor->parentNode : null ) {
            foreach ( $this->rulesMatching($ancestor, $rules, $ruleSet) as $index ) {
                $matchedRules[$index] = true;
            }
        }
        $conditions = array();
        foreach ( $rules as $index => $rule ) {
            $condition = $rule['condition'] ?? null;
            if ( null !== $condition && isset($matchedRules[$index]) ) {
                $conditions[json_encode($condition)] ??= $condition;
            }
        }
        $this->matchingConditions[$ruleSet][$id] = array( 'node' => $element, 'conditions' => $conditions );
        return $conditions;
    }

    /**
     * $value with a live reference to each custom property that another
     * captured device's own stylesheets set to another value, falling back to
     * the desktop value: `var(--label-font,14px/1.4 serif)`. Null when every
     * device resolves $value alike.
     *
     * The capture limits such a sheet to a device by attribute, not by media,
     * so no condition can state the other value. The device's sheet still
     * declares the property on the source element, which the reference reads.
     * A property that several ancestors declare stays resolved: if output drops
     * the nearest one, the reference would read a value the source never used.
     *
     * @param list<array<string, mixed>> $rules
     */
    public function deviceReference(string $value, DOMElement $element, array $rules): ?string
    {
        $devices = array_unique(array_merge(...array_column($rules, 'capture_devices')));
        if ( array() === $devices || ! str_contains($value, 'var(') ) {
            return null;
        }
        $at = fn (string $device): array => $this->propertiesAt($element, null, array_values(array_filter(
            $rules,
            static fn (array $rule): bool => ! isset($rule['capture_devices']) || in_array($device, $rule['capture_devices'], true)
        )), true);
        $desktop = $at('desktop');
        $differing = array();
        foreach ( array_diff($devices, array( 'desktop' )) as $device ) {
            $differing += array_diff_assoc($desktop, $at($device));
        }
        $live = array();
        $reference = CssVariableExpander::expand($value, function (string $name) use ($desktop, $differing, $element, $rules, &$live): ?string {
            if ( ! isset($differing[$name]) || ! $this->isDeclaredOnce($name, $element, $rules) ) {
                return $desktop[$name] ?? null;
            }
            $live['{' . $name . '}'] = 'var(' . $name . ',' . $differing[$name] . ')';
            return '{' . $name . '}';
        });
        return null === $reference || array() === $live ? null : strtr($reference, $live);
    }

    /** @param list<array<string, mixed>> $rules */
    private function isDeclaredOnce(string $name, DOMElement $element, array $rules): bool
    {
        $ruleSet = $this->ruleSetKey($rules);
        $declaring = 0;
        for ( $ancestor = $element; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode instanceof DOMElement ? $ancestor->parentNode : null ) {
            $names = array_column(CssRuleAnalyzer::declarations($ancestor->getAttribute('style'), array( '--*' )), 'name');
            foreach ( $this->rulesMatching($ancestor, $rules, $ruleSet) as $index ) {
                $names = array_merge($names, array_column($rules[$index]['declarations'], 'name'));
            }
            $declaring += in_array($name, $names, true) ? 1 : 0;
        }
        return 1 === $declaring;
    }

    /**
     * The computed custom properties at $element: each ancestor's cascaded
     * declarations, computed where declared and inherited downward.
     *
     * Every condition is its own scope, but most conditions change nothing on
     * most ancestors, and a rule such as `*` reaches elements that inherit
     * alike. An element whose applying rules, inline style and inherited
     * state equal those of one already computed, in any scope, shares that
     * result instead of expanding every declared property again.
     *
     * @param list<array<string, mixed>> $rules
     * @return array<string, string>
     */
    private function propertiesAt(DOMElement $element, ?array $condition, array $rules, bool $unconditionalBase): array
    {
        $ruleSet = $this->ruleSetKey($rules);
        $scope = $this->scopeKey($condition, $ruleSet, $unconditionalBase);
        $properties = array();
        $state = '';
        $pending = array();
        for ( $current = $element; $current instanceof DOMElement; $current = $current->parentNode instanceof DOMElement ? $current->parentNode : null ) {
            $id = spl_object_id($current);
            $known = $this->computedAt[$scope][$id] ?? null;
            if ( null !== $known && $known['node'] === $current ) {
                $properties = $known['properties'];
                $state = $known['state'];
                break;
            }
            $pending[] = array( $current, $id );
        }
        foreach ( array_reverse($pending) as [$ancestor, $id] ) {
            $applying = array();
            foreach ( $this->rulesMatching($ancestor, $rules, $ruleSet) as $index ) {
                $ruleCondition = $rules[$index]['condition'] ?? null;
                if ( ($unconditionalBase && null === $condition && null !== $ruleCondition) || ! self::ruleConditionApplies($ruleCondition, $condition) ) {
                    continue;
                }
                $applying[] = $index;
            }
            $inline = $ancestor->getAttribute('style');
            if ( array() === $applying && ! str_contains($inline, '--') ) {
                // Nothing is declared here: the inherited values stand.
                $this->computedAt[$scope][$id] = array( 'node' => $ancestor, 'properties' => $properties, 'state' => $state );
                continue;
            }
            // The inherited state, the applying rules and the inline
            // declarations decide the result, on whichever element.
            $state = hash('xxh128', $state . "\0" . implode(',', $applying) . "\0" . $inline);
            $known = $this->computedStates[$ruleSet][$state] ?? null;
            if ( null !== $known ) {
                $properties = $known;
                $this->computedAt[$scope][$id] = array( 'node' => $ancestor, 'properties' => $properties, 'state' => $state );
                continue;
            }
            // Cascade each element before applying its declarations over inherited values.
            $declared = array();
            foreach ( $applying as $index ) {
                $rule = $rules[$index];
                foreach ( $rule['declarations'] as $declaration ) {
                    if ( ! str_starts_with($declaration['name'], '--') ) {
                        continue;
                    }
                    $declarationValue = preg_replace('/\s*!important\s*$/i', '', $declaration['value']) ?? $declaration['value'];
                    CssCascade::apply($declared, $declaration['name'], array( 'value' => $declarationValue, 'order' => $rule['order'], 'specificity' => $rule['specificity'], 'important' => 1 === preg_match('/\s*!important\s*$/i', $declaration['value']) ));
                }
            }
            if ( '' !== $inline ) {
                foreach ( CssRuleAnalyzer::declarations($inline, array('--*')) as $declaration ) {
                    $declarationValue = preg_replace('/\s*!important\s*$/i', '', $declaration['value']) ?? $declaration['value'];
                    CssCascade::apply($declared, $declaration['name'], array( 'value' => $declarationValue, 'order' => PHP_INT_MAX, 'specificity' => PHP_INT_MAX, 'important' => 1 === preg_match('/\s*!important\s*$/i', $declaration['value']) ));
                }
            }
            // Custom-property values are computed where they are declared. A
            // descendant override must not alter an already inherited value.
            self::$computedDeclarations += count($declared);
            foreach ( self::computed($declared, $properties) as $name => $computedValue ) {
                if ( null === $computedValue ) {
                    unset($properties[$name]);
                    continue;
                }
                $properties[$name] = $computedValue;
            }
            $this->computedStates[$ruleSet][$state] = $properties;
            $this->computedAt[$scope][$id] = array( 'node' => $ancestor, 'properties' => $properties, 'state' => $state );
        }
        return $properties;
    }

    /**
     * Keys of the rules whose selector matches $element, in rule order,
     * whatever their condition. Matching does not depend on the condition,
     * so every scope reads one list per element.
     *
     * @param list<array<string, mixed>> $rules
     * @return list<int|string>
     */
    private function rulesMatching(DOMElement $element, array $rules, string $ruleSet): array
    {
        $id = spl_object_id($element);
        $known = $this->matchingRules[$ruleSet][$id] ?? null;
        if ( null !== $known && $known['node'] === $element ) {
            return $known['rules'];
        }
        // Only a rule whose subject compound names something the element
        // carries can match it; the others are never asked.
        $candidates = array_keys($rules);
        if ( null !== $this->cache && array_is_list($rules) ) {
            $this->ruleSubjects[$ruleSet] ??= CssSubjectIndex::build($rules);
            $candidates = array_column(CssSubjectIndex::entries($element, $this->ruleSubjects[$ruleSet], $this->cache), 'order');
        }
        $matching = array();
        foreach ( $candidates as $index ) {
            if ( $this->matches($element, $rules[$index]) ) {
                $matching[] = $index;
            }
        }
        $this->matchingRules[$ruleSet][$id] = array( 'node' => $element, 'rules' => $matching );
        return $matching;
    }

    private function scopeKey(?array $condition, string $ruleSet, bool $unconditionalBase): string
    {
        return hash('xxh128', serialize(array( $condition, $unconditionalBase, $ruleSet )));
    }

    /**
     * The identity of a rule set. Every value a form resolves passes the same
     * rule list, so the key is remembered for that list instead of
     * serializing every rule again on each call. `===` on the list a caller
     * passes again is a pointer comparison.
     *
     * @param list<array<string, mixed>> $rules
     */
    private function ruleSetKey(array $rules): string
    {
        foreach ( $this->ruleSetKeys as [$known, $key] ) {
            if ( $known === $rules ) {
                return $key;
            }
        }
        $identity = array();
        foreach ( $rules as $rule ) {
            $identity[] = array( $rule['selector'] ?? $rule['parsed_selector'], $rule['condition'] ?? null, $rule['declarations'], $rule['order'], $rule['specificity'] );
        }
        $key = hash('xxh128', serialize($identity));
        if ( count($this->ruleSetKeys) >= self::MAX_REMEMBERED_RULE_SETS ) {
            array_shift($this->ruleSetKeys);
        }
        $this->ruleSetKeys[] = array( $rules, $key );
        return $key;
    }

    /** @param array<string, mixed> $rule */
    private function matches(DOMElement $element, array $rule): bool
    {
        return null !== $this->cache && isset($rule['selector'])
            ? $this->cache->matches($element, (string) $rule['selector'], $rule['parsed_selector'])['matches']
            : CssSelectorMatcher::matches($element, $rule['parsed_selector'])['matches'];
    }

    /** @param array<string, mixed>|null $ruleCondition @param array<string, mixed>|null $requested */
    private static function ruleConditionApplies(?array $ruleCondition, ?array $requested): bool
    {
        if ( null === $ruleCondition ) {
            return true;
        }
        if ( null !== $requested ) {
            return $ruleCondition === $requested;
        }

        return self::mediaMatchesDefaultViewport($ruleCondition);
    }

    /** @param array<string, mixed> $condition */
    private static function mediaMatchesDefaultViewport(array $condition): bool
    {
        if ( 'media' !== ( $condition['kind'] ?? null ) ) {
            return false;
        }
        $query = strtolower(trim((string) ( $condition['query'] ?? '' )));
        if ( 1 === preg_match('/^\(\s*min-width\s*:\s*([0-9]+)px\s*\)$/', $query, $match) ) {
            return self::DEFAULT_VIEWPORT_PX >= (int) $match[1];
        }
        if ( 1 === preg_match('/^\(\s*max-width\s*:\s*([0-9]+)px\s*\)$/', $query, $match) ) {
            return self::DEFAULT_VIEWPORT_PX <= (int) $match[1];
        }

        return false;
    }

    /** @param array<string, array<string, mixed>> $declared @param array<string, string> $inherited @return array<string, string|null> */
    private static function computed(array $declared, array $inherited): array
    {
        $computed = array();
        $resolving = array();
        $invalid = array();
        $resolve = null;
        $resolve = static function (string $name, int $depth = 0) use (&$resolve, &$computed, &$resolving, &$invalid, $declared, $inherited): ?string {
            if ( array_key_exists($name, $computed) ) return $computed[$name];
            if ( ! isset($declared[$name]) ) return $inherited[$name] ?? null;
            if ( $depth >= self::MAX_EXPANSION_DEPTH || isset($resolving[$name]) ) {
                foreach ( array_keys($resolving) as $resolvingName ) $invalid[$resolvingName] = true;
                $invalid[$name] = true;
                return null;
            }
            $resolving[$name] = true;
            $value = CssVariableExpander::expand($declared[$name]['value'], static fn (string $reference): ?string => $resolve($reference, $depth + 1));
            unset($resolving[$name]);
            if ( isset($invalid[$name]) ) $value = null;
            $computed[$name] = $value;
            return $value;
        };
        foreach ( array_keys($declared) as $name ) $resolve($name);
        return $computed;
    }

}
