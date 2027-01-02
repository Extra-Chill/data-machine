<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

use function count;
use function in_array;
use function is_array;
use function is_string;

/** Context-free rightmost-compound prefilter; candidates still need selector matching. */
final class CssSubjectIndex
{
    /**
     * Rules carry parsed_selector; their input positions preserve cascade order.
     *
     * With $attributeValues, an `[name="value"]` subject is filed under its
     * value rather than every element carrying the attribute: generated
     * stylesheets that address each element by its own attribute value
     * (`[data-segment="a-17"]`) would otherwise make every such element a
     * candidate for every such rule. Only an index whose readers confirm each
     * candidate with the matcher may opt in; a reader that budgets or reports
     * the candidates themselves keeps the name-keyed superset.
     */
    public static function build(array $rules, bool $attributeValues = false): array
    {
        $index = array('universal' => array(), 'ids' => array(), 'classes' => array(), 'tags' => array(), 'attributes' => array(), 'total' => count($rules));
        foreach ($rules as $order => $rule) self::insert($index, self::buckets($rule['parsed_selector'], false, $attributeValues), array('order' => (int) $order, 'rule' => $rule));
        return $index;
    }
    /**
     * Index rules that each carry a selector list. A rule is filed under the
     * subject keys of every selector in its list, and stays universal when
     * any one of them has no key, so an element is a candidate for every rule
     * one of whose selectors could match it. Input positions keep cascade
     * order.
     *
     * @param list<array<string, mixed>> $rules
     * @param callable(array<string, mixed>): list<array<string, mixed>> $parsedSelectors The rule's parsed selectors.
     */
    public static function buildForSelectorLists(array $rules, callable $parsedSelectors, bool $attributeValues = false): array
    {
        $index = array('universal' => array(), 'ids' => array(), 'classes' => array(), 'tags' => array(), 'attributes' => array(), 'total' => count($rules));
        foreach ($rules as $order => $rule) {
            self::insert($index, self::listBuckets($parsedSelectors($rule), $attributeValues), array('order' => (int) $order, 'rule' => $rule));
        }
        return $index;
    }
    /**
     * The subject keys {@see buildForSelectorLists()} files a selector list under.
     *
     * @param list<array<string, mixed>> $selectors The list's parsed selectors.
     * @return list<array{0:string,1:string}>
     */
    public static function listBuckets(array $selectors, bool $attributeValues = false): array
    {
        $buckets = array();
        foreach ($selectors as $parsed) {
            foreach (self::buckets($parsed, false, $attributeValues) as $bucket) {
                if ('universal' === $bucket[0]) return array(array('universal', ''));
                $buckets[$bucket[0] . "\0" . $bucket[1]] = $bucket;
            }
        }
        return array() === $buckets ? array(array('universal', '')) : array_values($buckets);
    }
    /** Files one entry under every subject key; entries() returns it once. */
    public static function insert(array &$index, array $buckets, array $entry): void
    {
        foreach ($buckets as [$target, $key]) {
            if ('universal' === $target) $index['universal'][] = $entry;
            else $index[$target][$key][] = $entry;
            if ('attribute_values' === $target) $index['attribute_value_names'][strstr($key, "\0", true)] = true;
        }
    }
    /**
     * Subject keys an element must carry to match. An `:is()`/`:where()` subject
     * matches only through one of its alternatives, so it is filed under each
     * alternative's key; a subject with no key anywhere stays universal.
     *
     * Author structural selectors can also be matched without their state suffix.
     *
     * @return list<array{0:string,1:string}>
     */
    public static function buckets(array $parsed, bool $allowStateSuffix = false, bool $attributeValues = false): array
    {
        $compounds = $parsed['compounds'] ?? array();
        $subject = array() === $compounds ? null : $compounds[array_key_last($compounds)];
        if (($parsed['supported'] ?? false) && ($allowStateSuffix || null === ($parsed['pseudo_state_suffix_span'] ?? null)) && is_array($subject)) {
            return self::compoundBuckets($subject, $attributeValues) ?? array(array('universal', ''));
        }
        return array(array('universal', ''));
    }
    /** @return list<array{0:string,1:string}>|null */
    private static function compoundBuckets(array $subject, bool $attributeValues): ?array
    {
        if (array() !== ($subject['ids'] ?? array())) return array(array('ids', (string) $subject['ids'][0]));
        if ($attributeValues) {
            foreach ($subject['attributes'] ?? array() as $attribute) {
                $name = (string) ($attribute['name'] ?? '');
                if ('=' === ($attribute['operator'] ?? null) && 1 === preg_match('/^[a-z][a-z0-9_-]*$/', $name)) {
                    return array(array('attribute_values', self::attributeValueKey($name, (string) $attribute['value'])));
                }
            }
        }
        if (array() !== ($subject['classes'] ?? array())) return array(array('classes', (string) $subject['classes'][0]));
        if (is_string($subject['type'] ?? null) && '' !== $subject['type']) return array(array('tags', strtolower($subject['type'])));
        $name = (string) ($subject['attributes'][0]['name'] ?? '');
        if (1 === preg_match('/^[a-z][a-z0-9_-]*$/', $name)) return array(array('attributes', $name));
        foreach ($subject['any'] ?? array() as $group) {
            $buckets = array();
            foreach ($group['alternatives'] ?? array(null) as $alternative) {
                // The parser keeps only alternatives it can match.
                $compounds = is_array($alternative) ? ($alternative['compounds'] ?? array()) : array();
                $keys = array() === $compounds ? null : self::compoundBuckets($compounds[array_key_last($compounds)], $attributeValues);
                if (null === $keys) continue 2;
                foreach ($keys as $key) $buckets[implode("\0", $key)] = $key;
            }
            if (array() !== $buckets) return array_values($buckets);
        }
        return null;
    }
    /**
     * An `[name="value"]` subject key. The value is ASCII-case-folded on both
     * sides, so the key holds whether the matcher compares it case-sensitively
     * or (an `i` flag, an HTML enumerated attribute) insensitively.
     */
    public static function attributeValueKey(string $name, string $value): string
    {
        return $name . "\0" . strtolower($value);
    }

    /**
     * The element's values of the attributes an index files by value: elements
     * sharing a candidate signature can still differ in them.
     */
    public static function attributeValueSignature(DOMElement $element, array $index, CssSelectorMatchCache $cache): string
    {
        if (! isset($index['attribute_value_names'])) return '';
        $keys = array();
        foreach ($cache->attributeNames($element) as $name) {
            if (isset($index['attribute_value_names'][$name])) $keys[] = self::attributeValueKey($name, (string) $cache->attribute($element, $name));
        }
        sort($keys, SORT_STRING);
        return array() === $keys ? '' : "\0" . implode("\0", $keys);
    }

    /**
     * Whether the element carries any of the name-based subject keys.
     *
     * @param list<array{0: string, 1: string}> $buckets From buckets() without value keys.
     */
    public static function carriesAnyBucket(DOMElement $element, array $buckets, CssSelectorMatchCache $cache): bool
    {
        foreach ($buckets as [$bucket, $key]) {
            $carries = match ($bucket) {
                'universal' => true,
                'ids' => $key === $cache->attribute($element, 'id') || in_array(EngineMarker::editorAnchorClass($key), $cache->classTokens($element), true),
                'classes' => in_array($key, $cache->classTokens($element), true),
                'tags' => $key === strtolower($element->tagName),
                'attributes' => in_array($key, $cache->attributeNames($element), true),
                default => false,
            };
            if ($carries) return true;
        }
        return false;
    }

    /** Ordered entries, including sequence ties used by author-style indexes. */
    public static function entries(DOMElement $element, array $index, ?CssSelectorMatchCache $cache = null): array
    {
        $candidates = $index['universal'];
        $id = null !== $cache ? $cache->attribute($element, 'id') : ($element->hasAttribute('id') ? $element->getAttribute('id') : null);
        if (null !== $id && isset($index['ids'][$id])) $candidates = array_merge($candidates, $index['ids'][$id]);
        $classes = null !== $cache ? $cache->classTokens($element) : (preg_split('/[\x09\x0A\x0C\x0D\x20]+/', trim($element->getAttribute('class'))) ?: array());
        foreach ($classes as $class) {
            if (isset($index['classes'][$class])) $candidates = array_merge($candidates, $index['classes'][$class]);
            $anchoredId = EngineMarker::editorAnchorId($class);
            if (null !== $anchoredId && $anchoredId !== $id && isset($index['ids'][$anchoredId])) $candidates = array_merge($candidates, $index['ids'][$anchoredId]);
        }
        $tag = strtolower($element->tagName);
        if (isset($index['tags'][$tag])) $candidates = array_merge($candidates, $index['tags'][$tag]);
        $names = null !== $cache ? $cache->attributeNames($element) : array_map(static fn (\DOMAttr $attribute): string => strtolower($attribute->nodeName), iterator_to_array($element->attributes));
        foreach ($names as $name) {
            if (isset($index['attributes'][$name])) $candidates = array_merge($candidates, $index['attributes'][$name]);
            if (isset($index['attribute_value_names'][$name])) {
                $value = null !== $cache ? (string) $cache->attribute($element, $name) : $element->getAttribute($name);
                $key = self::attributeValueKey($name, $value);
                if (isset($index['attribute_values'][$key])) $candidates = array_merge($candidates, $index['attribute_values'][$key]);
            }
        }
        // One integer per entry sorts without a callback. Entries of one index
        // either all carry a sequence or none do; a mix keeps the full compare.
        if (array() === array_column($candidates, 'sequence')) {
            $unique = array_column($candidates, null, 'order');
            ksort($unique, SORT_NUMERIC);
            return $unique;
        }
        $unique = array();
        $sequenced = isset($candidates[0]['sequence']);
        foreach ($candidates as $candidate) {
            $sequence = $candidate['sequence'] ?? null;
            if ($sequenced !== (null !== $sequence)) return self::compared($candidates);
            $unique[$sequenced ? ($candidate['order'] << 32) + $sequence : $candidate['order']] = $candidate;
        }
        ksort($unique, SORT_NUMERIC);
        return $unique;
    }

    /** @param list<array<string, mixed>> $candidates */
    private static function compared(array $candidates): array
    {
        $unique = array();
        foreach ($candidates as $candidate) $unique[$candidate['order'] . ':' . ($candidate['sequence'] ?? '')] = $candidate;
        $candidates = $unique;
        uasort($candidates, static fn (array $left, array $right): int => $left['order'] <=> $right['order'] ?: (($left['sequence'] ?? $left['order']) <=> ($right['sequence'] ?? $right['order'])));
        return $candidates;
    }
}
