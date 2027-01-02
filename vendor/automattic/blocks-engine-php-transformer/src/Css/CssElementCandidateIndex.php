<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/** An element snapshot for matching many rule subjects against the same DOM. */
final class CssElementCandidateIndex
{
    /** @var array<string, list<DOMElement>> */
    private array $ids = array();
    /** @var array<string, list<DOMElement>> */
    private array $classes = array();
    /** @var array<string, list<DOMElement>> */
    private array $tags = array();
    /** @var array<string, list<DOMElement>> */
    private array $attributes = array();
    private bool $attributeBucketsComplete = true;
    /** @var list<DOMElement> */
    private array $elements = array();
    /** @var array<int, int> */
    private array $order = array();

    public readonly CssSelectorMatchCache $cache;

    /** @param iterable<DOMElement> $elements */
    public function __construct(iterable $elements)
    {
        $this->cache = $cache = new CssSelectorMatchCache();
        $documents = new \WeakMap();
        foreach ($elements as $element) {
            $key = spl_object_id($element);
            if (isset($this->order[$key])) continue;
            $this->order[$key] = count($this->elements);
            $this->elements[] = $element;
            // The snapshot retains each wrapper. Avoid deriving sibling-based
            // DOM paths while walking a wide document to build its index.
            $cache->bindElementKey($element, 'candidate:' . $key);
            $this->tags[strtolower($element->tagName)][] = $element;
            $document = $element->ownerDocument;
            if (null !== $document && !isset($documents[$document])) {
                $documents[$document] = true;
                // XML DTD defaults can satisfy hasAttribute() without
                // appearing in the element's attribute map.
                $doctype = $document->doctype;
                if (null !== $doctype && ('' !== ($doctype->internalSubset ?? '') || '' !== $doctype->systemId)) {
                    $this->attributeBucketsComplete = false;
                    $this->attributes = array();
                }
            }
            if ($this->attributeBucketsComplete) {
                $names = array();
                foreach ($element->attributes as $attribute) $names[strtolower($attribute->nodeName)] = true;
                foreach (array_keys($names) as $name) $this->attributes[$name][] = $element;
            }
            $id = $cache->attribute($element, 'id');
            if (null !== $id) $this->ids[$id][] = $element;
            foreach (array_unique($cache->classTokens($element)) as $class) {
                $this->classes[$class][] = $element;
                $anchor = EngineMarker::editorAnchorId($class);
                if (null !== $anchor && $anchor !== $id) $this->ids[$anchor][] = $element;
            }
        }
    }

    /** @param array<string, mixed> $parsed @return list<DOMElement> */
    public function candidates(array $parsed): array
    {
        return $this->compoundCandidates(CssSelectorCompoundInspector::rightmost($parsed['compounds'] ?? array())) ?? $this->elements;
    }

    /** @param array<string, mixed> $parsed @return list<DOMElement> */
    public function matching(array $parsed, bool $accountForPseudoStateSuffix = false): array
    {
        return CssSelectorMatcher::filterMatching($this->candidates($parsed), $parsed, $accountForPseudoStateSuffix, $this->cache);
    }

    /** @param array<string, mixed> $compound @return list<DOMElement>|null */
    private function compoundCandidates(array $compound): ?array
    {
        $buckets = array();
        foreach ($compound['ids'] ?? array() as $id) $buckets[] = $this->ids[$id] ?? array();
        foreach ($compound['classes'] ?? array() as $class) $buckets[] = $this->classes[$class] ?? array();
        if (is_string($compound['type'] ?? null) && '' !== $compound['type']) $buckets[] = $this->tags[strtolower($compound['type'])] ?? array();
        foreach ($compound['attributes'] ?? array() as $attribute) {
            // Namespace declarations are not enumerated in the map either.
            $name = $attribute['name'];
            if ($this->attributeBucketsComplete && 'xmlns' !== $name && !str_starts_with($name, 'xmlns:')) {
                $buckets[] = $this->attributes[$name] ?? array();
            }
        }
        $smallest = null;
        foreach ($buckets as $bucket) {
            if (null === $smallest || count($bucket) < count($smallest)) $smallest = $bucket;
        }
        if (array() === $smallest) return $smallest;

        // Each arm must reject excluded subjects in its rightmost compound,
        // before walking any relationships. Only the first positive list can
        // provide this guarantee: preceding relational or positional
        // negations might exhaust the budget and invalidate the whole batch.
        $alternatives = $compound['any'][0]['alternatives'] ?? array();
        if (array() === $alternatives) return $smallest;
        foreach ($compound['not'] ?? array() as $negated) {
            if (!CssSelectorMatcher::dependsOnlyOnSubject($negated + array('supported' => true))) return $smallest;
        }
        $lists = array();
        foreach ($alternatives as $alternative) {
            $list = $this->compoundCandidates(CssSelectorCompoundInspector::rightmost($alternative['compounds']));
            // One unkeyed arm can still match any element. Don't narrow.
            if (null === $list || (null !== $smallest && count($list) >= count($smallest))) return $smallest;
            if (array() !== $list) $lists[] = $list;
        }
        if (count($lists) <= 1) return $lists[0] ?? array();
        $union = array();
        foreach ($lists as $list) {
            foreach ($list as $element) $union[$this->order[spl_object_id($element)]] = $element;
        }
        if (count($union) >= count($smallest ?? $this->elements)) return $smallest;
        ksort($union);
        return array_values($union);
    }
}
