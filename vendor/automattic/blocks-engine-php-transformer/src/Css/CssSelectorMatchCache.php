<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;
use WeakMap;

// Compiled to opcodes only when named: matching calls these millions of times a page.
use function array_key_exists;
use function chr;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function ord;
use function strlen;

/** Caches immutable-DOM selector inputs for one author-selector discovery pass. */
final class CssSelectorMatchCache
{
    /**
     * Byte bound for retained selector results.
     *
     * A result is two bits in a per-selector row indexed by interned element
     * id, so a selector checked against every element of a 10,000-element
     * page costs about 2.5 KB (5 KB with growth slack) plus ROW_OVERHEAD_BYTES.
     * A large site-builder page measured about 6.5 million distinct results
     * (Automattic/blocks-engine#3126); evicting them only to recompute them
     * doubled compile CPU. 64 MiB retains every row of such a page with
     * thousands of selectors to spare, while a pathological stylesheet still
     * cannot grow one cache instance past it.
     *
     * The bound is per instance so a test can prove eviction behaviour at a
     * small capacity instead of building a document large enough to overflow
     * the production bound.
     */
    public const MAX_MATCH_BYTES = 67108864;

    /**
     * Estimated fixed cost of one selector row beyond its packed bytes: the
     * row string header, its slots in the row, base, recency and count
     * tables, and the selector's intern entry. Accounting it keeps a bound
     * honest for stylesheets with many selectors that each see few elements.
     */
    public const ROW_OVERHEAD_BYTES = 192;

    /** Smallest row allocation, in bytes (four results per byte). */
    private const MIN_ROW_BYTES = 16;

    /**
     * Shared results indexed by their two-bit state. State 0 means unknown.
     * Returning these constants means a hit allocates nothing.
     */
    private const RESULTS = array(
        1 => array( 'supported' => true, 'matches' => false ),
        2 => array( 'supported' => true, 'matches' => true ),
        3 => array( 'supported' => false, 'matches' => false ),
    );

    /**
     * Candidate lists are keyed by the element's selector signature (see
     * styleRuleCandidates()), so the number of lists a document needs is its
     * number of distinct signatures per collection, not its element count. A
     * large site-builder page measured 7,497 elements but 1,115 signatures,
     * and a 9,649-element homepage 2,253; a resolver asks for several
     * collections per element. The list bound leaves room for a few thousand
     * signatures in each of the hot collections at once.
     *
     * Retained lists hold the index's own rule arrays, which PHP shares by
     * reference count, so a retained entry costs one array slot. The entry
     * bound caps that at 16 megabytes. Site-builder pages whose rules mostly
     * have a universal subject average 466 candidates per list, and a bound of
     * 262,144 evicted 25,160 lists on one such page.
     */
    public const MAX_CANDIDATE_RULES = 1048576;

    public const MAX_CANDIDATE_LISTS = 16384;

    /**
     * Bound for remembered ancestor-walk answers. Reaching it drops them all.
     * They are cheap to find again, so the bound is small enough to keep the
     * memory they take a fraction of what the retained results take.
     */
    public const MAX_ANCESTOR_WALKS = 16384;

    /** @var array<string, list<string>> */
    private array $classTokens = array();

    /** @var array<string, array<string, string|null>> */
    private array $attributes = array();

    /**
     * One copy of each attribute value and class token list. Routes that
     * repeat the same chrome repeat its attribute values exactly, so their
     * elements share one string and one list instead of a copy each.
     *
     * @var array<string, string>
     */
    private array $attributeValues = array();

    /** @var array<string, list<string>> Class attribute value to its token list. */
    private array $classTokenLists = array();

    /** @var array<string, list<string>> */
    private array $attributeNames = array();

    /** @var array<int, string> Selector id to its packed two-bit results, four per byte. */
    private array $matchRows = array();

    /** @var array<int, int> Selector id to the element-id byte its row starts at. */
    private array $matchRowBases = array();

    /** @var array<int, int> Selector id to the number of results its row holds. */
    private array $matchRowResults = array();

    /**
     * Rows in eviction order. The value is the row's reference bit: a hit
     * sets it, and eviction gives a referenced row a second chance by moving
     * it to the back instead of dropping it (a CLOCK approximation of LRU).
     *
     * @var array<int, bool>
     */
    private array $matchRowOrder = array();

    /** @var array<string, int> Selector text to its interned id, without pseudo-state suffix accounting. */
    private array $selectorIds = array();

    /** @var array<string, int> Selector text to its interned id, with pseudo-state suffix accounting. */
    private array $suffixSelectorIds = array();

    /** @var array<int, bool> Selector id to whether its result depends only on the subject. */
    private array $subjectOnlySelectors = array();

    /** @var array<int, bool> Selector id to whether its result depends only on the subject and its ancestors. */
    private array $ancestorOnlySelectors = array();

    /** @var array<int, int> Selector id to the id of everything left of its subject, or -1 without an ancestor walk. */
    private array $selectorContexts = array();

    /** @var array<string, int> Serialized selector context to its interned id. */
    private array $contextIds = array();

    /**
     * Ancestor-walk answers by selector context. Most rules of a stylesheet
     * share a few contexts (`.scope a`, `.scope p`), and siblings share every
     * ancestor, so one walk answers for all of them.
     *
     * @var array<int, array{found?: array<int, array<int, bool>>, nodes?: array<int, DOMElement>}>
     */
    private array $ancestorWalks = array();

    private int $ancestorWalksRetained = 0;

    /** @var array<string, int> Element key or subject signature to its interned match element id. */
    private array $matchElementIds = array();

    /** @var array<string, list<array<string, mixed>>> */
    private array $ruleCandidates = array();

    /** @var array<string, string> Element key to interned candidate signature key. */
    private array $candidateSignatures = array();

    /** @var array<string, int> Element key to the match element id of its subject signature, or of the element key when unshareable. */
    private array $subjectSignatures = array();

    /** @var array<string, int> Serialized signature to its interned number. */
    private array $signatureIds = array();

    /** @var WeakMap<DOMElement, int> */
    private WeakMap $detachedElementKeys;

    /** @var WeakMap<DOMElement, string> */
    private WeakMap $connectedElementKeys;

    /** @var list<DOMElement> Elements keyed by their position; see bindElementKeys(). */
    private array $boundElements = array();

    /** @var array<int, int> spl_object_id() of a bound element to its position. */
    private array $boundIds = array();

    private string $boundPrefix = '';

    /** @var list<DOMElement> */
    private array $connectedElements = array();
    private int $nextConnectedElementKey = 0;

    private int $nextDetachedElementKey = 0;

    public int $classTokenBuilds = 0;

    public int $classTokenHits = 0;

    public int $attributeReads = 0;

    public int $matchExecutions = 0;

    /** Relative candidates actually evaluated, excluding memoized :has() walks. */
    public int $relativeChecks = 0;

    /** @var WeakMap<DOMElement, int> */
    private WeakMap $subtreeKeys;

    /** @var WeakMap<DOMElement, int> */
    private WeakMap $childrenKeys;

    /** @var array<string, array<int, int>> Relative group to packed step cost and result by subtree. */
    private array $hasResults = array();
    private int $hasResultCount = 0;
    private const MAX_HAS_RESULTS = 65536;

    public int $matchHits = 0;

    public int $matchMisses = 0;

    public int $matchEvictions = 0;

    /** Peak number of retained results. */
    public int $matchPeakEntries = 0;

    /** Bytes the retained results are accounted at against the bound. */
    public int $matchBytes = 0;

    public int $matchPeakBytes = 0;

    /** Whole selector rows dropped by eviction; matchEvictions counts their results. */
    public int $matchRowEvictions = 0;

    private int $matchEntries = 0;

    public int $candidateRuleChecks = 0;

    public int $candidateRulesSkipped = 0;

    public int $candidateRulesRetained = 0;

    public int $candidateRuleHits = 0;

    public int $candidateRuleMisses = 0;

    public int $candidateRuleEvictions = 0;

    public int $candidateRulePeakEntries = 0;

    public int $candidateRulePeakRetained = 0;

    public int $candidateSignatureBuilds = 0;

    /** Lists keyed by element because two distinct entries tie in cascade order. */
    public int $candidateElementKeyedLists = 0;

    public int $subjectSignatureBuilds = 0;

    /** Match lookups keyed by subject signature rather than element. */
    public int $subjectMatchLookups = 0;

    /** Elements a {@see anySubjectMatches()} scan handed to the matcher. */
    public int $subjectScanChecks = 0;

    /** Elements a {@see anySubjectMatches()} scan skipped because they lack the subject's key. */
    public int $subjectScanSkips = 0;

    public int $connectedElementKeyBuilds = 0;

    public int $connectedElementKeyHits = 0;

    private int $maxMatchBytes;

    /**
     * @param int|null $maxMatchBytes Byte bound for retained results; the most recently written row is always kept.
     * @param int $maxCandidateRules Bound for retained candidate rule references.
     * @param int $maxAncestorWalks Bound for remembered ancestor-walk answers.
     */
    public function __construct(?int $maxMatchBytes = null, private int $maxCandidateRules = self::MAX_CANDIDATE_RULES, private int $maxAncestorWalks = self::MAX_ANCESTOR_WALKS)
    {
        if ( null !== $maxMatchBytes && $maxMatchBytes < 1 ) {
            throw new \InvalidArgumentException('A selector match cache must retain at least one result.');
        }
        $this->maxMatchBytes = $maxMatchBytes ?? self::MAX_MATCH_BYTES;
        $this->subtreeKeys = new WeakMap();
        $this->childrenKeys = new WeakMap();
        $this->detachedElementKeys = new WeakMap();
        $this->connectedElementKeys = new WeakMap();
    }

    /**
     * Selector id to the exact attribute value its subject must carry. A
     * generated stylesheet addresses every element by its own id, so most
     * checks fail on this value: they are answered from it alone, without
     * keying the element's position or storing a result.
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private array $subjectAttributes = array();

    /**
     * The connected element {@see matches()} read last. Callers ask about one
     * element for a whole list of rules, so what a check needs of it is read
     * once and dropped with the next element.
     */
    private ?DOMElement $readElement = null;

    private string $readKey = '';

    /** The match element id of the element's position, and of its subject signature, once asked for. */
    private ?int $readPositionId = null;

    private ?int $readSubjectId = null;

    /** @var array<string, string|null> The attribute values asked for. */
    private array $readAttributes = array();

    /** The parent whose lineage answers for required ancestors, or null when it cannot. */
    private ?DOMElement $readParent = null;

    /** @var \ArrayObject<string, bool>|null What is known to be offered by the parent's lineage; null rejects nothing. */
    private ?\ArrayObject $readLineage = null;

    public int $subjectAttributeRejections = 0;

    /**
     * Selector id to the ids, classes and attribute values it needs on
     * ancestors. One missing from all of them answers the check without a walk.
     *
     * @var array<int, list<string>>
     */
    private array $requiredAncestorTokens = array();

    /** @var array<int, true> Selectors the matcher cannot read, whatever the element. */
    private array $unsupportedSelectors = array();

    private const MAX_ANCESTOR_TOKEN_ELEMENTS = 256;

    private const MAX_ANCESTOR_ANSWERS = 32768;

    /** @var WeakMap<DOMElement, array<string, true>>|null What an element itself offers its descendants. */
    private ?WeakMap $ancestorTokens = null;

    /**
     * Whether an element or one of its ancestors offers a token. Siblings ask
     * about the same parent, and a form asks for a page's every selector.
     *
     * @var WeakMap<DOMElement, \ArrayObject<string, bool>>|null
     */
    private ?WeakMap $ancestorAnswers = null;

    private int $ancestorAnswerCount = 0;

    /** Elements whose offered tokens were read, counting an element again each time it is read again. */
    public int $ancestorTokenReads = 0;

    /** An assumed class or attribute is not in the document the tokens are read from. */
    private bool $assumesState = false;

    public int $ancestorRejections = 0;

    /** Whether the element or one of its ancestors offers the token. */
    private function lineageOffers(DOMElement $element, string $token): bool
    {
        $this->ancestorAnswers ??= new WeakMap();
        $this->ancestorTokens ??= new WeakMap();
        $offers = false;
        $asked = array();
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $known = $this->ancestorAnswers[$node][$token] ?? null;
            if ( null !== $known ) {
                $offers = $known;
                break;
            }
            $asked[] = $node;
            if ( ! isset($this->ancestorTokens[$node]) ) {
                // One cache per route can be alive at once: keep the
                // neighbourhood being read, not the document.
                if ( count($this->ancestorTokens) >= self::MAX_ANCESTOR_TOKEN_ELEMENTS ) {
                    $this->ancestorTokens = new WeakMap();
                }
                ++$this->ancestorTokenReads;
                $this->ancestorTokens[$node] = CssSelectorMatcher::ancestorTokens($node);
            }
            if ( isset($this->ancestorTokens[$node][$token]) ) {
                $offers = true;
                break;
            }
        }
        $this->ancestorAnswerCount += count($asked);
        if ( $this->ancestorAnswerCount > self::MAX_ANCESTOR_ANSWERS ) {
            $this->ancestorAnswers = new WeakMap();
            $this->ancestorAnswerCount = count($asked);
        }
        foreach ( $asked as $node ) {
            // Held by an object, so an answer is added without copying the others.
            $this->ancestorAnswers[$node] ??= new \ArrayObject();
            $this->ancestorAnswers[$node][$token] = $offers;
        }
        return $offers;
    }

    /** Read what {@see matches()} needs of an element, whichever selector it asks about. */
    private function readElement(DOMElement $element): void
    {
        $this->readKey = $this->elementKey($element);
        // A detached element's key can change, and its values with it.
        $this->readElement = $element->isConnected ? $element : null;
        $this->readPositionId = $this->readSubjectId = null;
        $this->readAttributes = array();
        $parent = $element->parentNode;
        $this->readParent = $parent instanceof DOMElement ? $parent : null;
        // A detached subtree can still be attached elsewhere.
        $this->readLineage = $this->assumesState || ( null !== $this->readParent && null === $this->readElement )
            ? null
            : ( null === $this->readParent ? null : $this->ancestorAnswers[$this->readParent] ?? null ) ?? new \ArrayObject();
    }

    /**
     * Whether some required token is on no ancestor of the element read last.
     *
     * @param list<string> $required
     */
    private function lacksAncestorFor(array $required): bool
    {
        if ( null === $this->readLineage ) {
            return false;
        }
        foreach ( $required as $token ) {
            if ( ! ( $this->readLineage[$token] ??= null !== $this->readParent && $this->lineageOffers($this->readParent, $token) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Match the element as if it also carried these classes: a runtime state
     * script toggles (an opened menu). Use a cache dedicated to that state.
     *
     * @param list<string> $classes
     */
    public function assumeClasses(DOMElement $element, array $classes): void
    {
        $this->assumesState = true;
        $this->readElement = null;
        $this->classTokens[$this->elementKey($element)] = array_values(array_unique(array_merge($this->classTokens($element), $classes)));
    }

    /** Match the element as if it had this attribute value. Use a dedicated cache, before its first match. */
    public function assumeAttribute(DOMElement $element, string $name, string $value): void
    {
        $this->assumesState = true;
        $this->attributes[$this->elementKey($element)][$name] = $value;
        $this->readElement = null;
    }

    /** @return list<string> */
    public function classTokens(DOMElement $element): array
    {
        $key = $this->elementKey($element);
        if ( array_key_exists($key, $this->classTokens) ) {
            ++$this->classTokenHits;
            return $this->classTokens[$key];
        }

        ++$this->classTokenBuilds;
        return $this->classTokens[$key] = $this->classTokenList($this->attribute($element, 'class'));
    }

    /**
     * The token list of a class attribute value, interned. Unlike
     * classTokens(), it keeps nothing per element, so indexing every element
     * of many documents costs one list per distinct value.
     *
     * @return list<string>
     */
    public function classTokenList(?string $class): array
    {
        $class = trim($class ?? '');
        return $this->classTokenLists[$class] ??= preg_split('/[\x09\x0A\x0C\x0D\x20]+/', $class) ?: array();
    }

    public function attribute(DOMElement $element, string $name): ?string
    {
        $key = $this->elementKey($element);
        if ( array_key_exists($name, $this->attributes[$key] ?? array()) ) {
            return $this->attributes[$key][$name];
        }

        ++$this->attributeReads;
        if ( ! $element->hasAttribute($name) ) {
            return $this->attributes[$key][$name] = null;
        }
        $value = $element->getAttribute($name);
        return $this->attributes[$key][$name] = $this->attributeValues[$value] ??= $value;
    }

    /** @return list<string> */
    public function attributeNames(DOMElement $element): array
    {
        $key = $this->elementKey($element);
        if ( isset($this->attributeNames[$key]) ) {
            return $this->attributeNames[$key];
        }

        $names = array();
        foreach ( $element->attributes ?? array() as $attribute ) {
            $name = strtolower($attribute->nodeName);
            // The selector parser's supported HTML attribute names are simple
            // identifiers. Keep namespace and other syntax conservative.
            if ( 1 === preg_match('/^[a-z][a-z0-9_-]*$/', $name) ) {
                $names[] = $name;
            }
        }
        return $this->attributeNames[$key] = $names;
    }

    /**
     * The ids, classes and tags a set of elements carries, for
     * {@see subjectMayMatch()}. An editor anchor class counts as the id it
     * anchors, as it does for {@see styleRuleCandidates()}.
     *
     * @param list<DOMElement> $elements
     * @return array{ids: array<string, true>, classes: array<string, true>, tags: array<string, true>}
     */
    public function subjectTokens(array $elements): array
    {
        $tokens = array( 'ids' => array(), 'classes' => array(), 'tags' => array() );
        foreach ( $elements as $element ) {
            $tokens['tags'][strtolower($element->tagName)] = true;
            $id = $this->attribute($element, 'id');
            if ( null !== $id ) {
                $tokens['ids'][$id] = true;
            }
            foreach ( $this->classTokens($element) as $class ) {
                $tokens['classes'][$class] = true;
                $anchoredId = EngineMarker::editorAnchorId($class);
                if ( null !== $anchoredId ) {
                    $tokens['ids'][$anchoredId] = true;
                }
            }
        }
        return $tokens;
    }

    /**
     * False only when a supported selector's subject compound requires an id,
     * class or tag that none of the elements behind $tokens carries, so
     * {@see matches()} would report a supported non-match for each of them.
     * Support is a property of the selector alone, so an unsupported selector
     * always answers true and keeps reporting as unsupported.
     *
     * @param array<string, mixed> $selector
     * @param array{ids: array<string, true>, classes: array<string, true>, tags: array<string, true>} $tokens
     */
    public function subjectMayMatch(array $selector, array $tokens): bool
    {
        if ( ! ($selector['supported'] ?? false) || null !== ($selector['pseudo_state_suffix_span'] ?? null) ) {
            return true;
        }
        $compounds = $selector['compounds'] ?? array();
        $subject = array() === $compounds ? null : $compounds[array_key_last($compounds)];
        if ( ! is_array($subject) ) {
            return true;
        }
        foreach ( $subject['ids'] ?? array() as $id ) {
            if ( ! isset($tokens['ids'][(string) $id]) ) {
                return false;
            }
        }
        foreach ( $subject['classes'] ?? array() as $class ) {
            if ( ! isset($tokens['classes'][(string) $class]) ) {
                return false;
            }
        }
        $type = $subject['type'] ?? null;
        return ! is_string($type) || '' === $type || '*' === $type || isset($tokens['tags'][strtolower($type)]);
    }

    /**
     * A fixed element set filed under the subject keys each element carries
     * (id, editor-anchored id, classes, tag, selector-readable attribute
     * names, and optionally exact values), for {@see anySubjectMatches()}.
     *
     * @param list<DOMElement> $elements
     * @return array{all: list<DOMElement>, ids: array<string, list<int>>, classes: array<string, list<int>>, tags: array<string, list<int>>, attributes: array<string, list<int>>, attribute_values?: array<string, list<int>>}
     */
    public function subjectElementIndex(array $elements, bool $attributeValues = false): array
    {
        $index = array( 'all' => array_values($elements), 'ids' => array(), 'classes' => array(), 'tags' => array(), 'attributes' => array() );
        if ( $attributeValues ) $index['attribute_values'] = array();
        foreach ( $index['all'] as $position => $element ) {
            $keys = array( 'tags' => array( strtolower($element->tagName) => true ), 'ids' => array(), 'classes' => array(), 'attributes' => array() );
            $id = $this->attribute($element, 'id');
            if ( null !== $id ) {
                $keys['ids'][$id] = true;
            }
            foreach ( $this->classTokens($element) as $class ) {
                $keys['classes'][$class] = true;
                $anchoredId = EngineMarker::editorAnchorId($class);
                if ( null !== $anchoredId ) {
                    $keys['ids'][$anchoredId] = true;
                }
            }
            foreach ( $this->attributeNames($element) as $name ) {
                $keys['attributes'][$name] = true;
                if ( $attributeValues ) {
                    $index['attribute_values'][CssSubjectIndex::attributeValueKey($name, (string) $this->attribute($element, $name))][] = $position;
                }
            }
            foreach ( $keys as $bucket => $values ) {
                foreach ( $values as $value => $_ ) {
                    $index[$bucket][(string) $value][] = $position;
                }
            }
        }
        return $index;
    }

    /**
     * Whether the selector matches any element of the index, or, with
     * $acceptUnsupported, whether the matcher cannot read it. Only elements
     * carrying a key of the selector's rightmost compound
     * ({@see CssSubjectIndex::buckets()}) are matched: no other element can
     * be its subject. A keyless or unsupported selector checks every element,
     * so an unsupported one still reports as such.
     *
     * @param array<string, mixed> $selector
     * @param array{all: list<DOMElement>, ids: array<string, list<int>>, classes: array<string, list<int>>, tags: array<string, list<int>>, attributes: array<string, list<int>>, attribute_values?: array<string, list<int>>} $index
     */
    public function anySubjectMatches(array $index, string $selectorText, array $selector, bool $acceptUnsupported): bool
    {
        $positions = null;
        foreach ( CssSubjectIndex::buckets($selector, attributeValues: isset($index['attribute_values'])) as [$bucket, $key] ) {
            if ( 'universal' === $bucket ) {
                $positions = null;
                break;
            }
            foreach ( $index[$bucket][$key] ?? array() as $position ) {
                $positions[$position] = $position;
            }
            $positions ??= array();
        }
        if ( null === $positions ) {
            $elements = $index['all'];
        } else {
            ksort($positions);
            $elements = array();
            foreach ( $positions as $position ) {
                $elements[] = $index['all'][$position];
            }
        }
        $this->subjectScanSkips += count($index['all']) - count($elements);
        foreach ( $elements as $element ) {
            ++$this->subjectScanChecks;
            $match = $this->matches($element, $selectorText, $selector);
            if ( $match['matches'] || ($acceptUnsupported && ! $match['supported']) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * `$ancestry` is the caller's proof of equivalence: elements given the
     * same key carry identical tag names and attributes on themselves and on
     * every ancestor up to the document root. A selector that reads only
     * those (see CssSelectorMatcher::dependsOnlyOnAncestors()) is then
     * matched once per key, across documents.
     *
     * When `$inputs` is a separate document-local cache, only results with
     * a caller-proven ancestor or subject signature are shared. The shared
     * cache never reads attributes or binds wrappers of those documents.
     *
     * @param array<string, mixed> $selector @return array{supported: bool, matches: bool}
     */
    public function matches(DOMElement $element, string $selectorText, array $selector, bool $accountForPseudoStateSuffix = false, ?int $ancestry = null, ?self $inputs = null, ?int $subject = null): array
    {
        $selectorId = $accountForPseudoStateSuffix
            ? ($this->suffixSelectorIds[$selectorText] ?? $this->internSelector($selectorText, $selector, true))
            : ($this->selectorIds[$selectorText] ?? $this->internSelector($selectorText, $selector, false));
        if ( isset($this->unsupportedSelectors[$selectorId]) ) {
            return self::RESULTS[3];
        }
        $reader = $inputs ?? $this;
        if ( $element !== $reader->readElement ) {
            $reader->readElement($element);
        }
        $required = $this->subjectAttributes[$selectorId] ?? null;
        if ( null !== $required ) {
            if ( ! array_key_exists($required[0], $reader->readAttributes) ) {
                $reader->readAttributes[$required[0]] = $reader->attribute($element, $required[0]);
            }
            if ( $reader->readAttributes[$required[0]] !== $required[1] ) {
                ++$this->subjectAttributeRejections;
                return self::RESULTS[1];
            }
        }
        if ( isset($this->requiredAncestorTokens[$selectorId]) && $reader->lacksAncestorFor($this->requiredAncestorTokens[$selectorId]) ) {
            ++$this->ancestorRejections;
            return self::RESULTS[1];
        }
        $subjectOnly = $this->subjectOnlySelectors[$selectorId] ??= CssSelectorMatcher::dependsOnlyOnSubject($selector);
        if (null !== $subject && $subjectOnly) {
            $elementId = $this->matchElementIds['local:' . $subject] ??= count($this->matchElementIds);
        } elseif (null !== $ancestry && ! $subjectOnly && ( $this->ancestorOnlySelectors[$selectorId] ??= CssSelectorMatcher::dependsOnlyOnAncestors($selector) )) {
            $elementId = $this->matchElementIds['ancestry:' . $ancestry] ??= count($this->matchElementIds);
        } elseif (null !== $inputs) {
            // Positional results must never enter the cross-document cache.
            return $inputs->matches($element, $selectorText, $selector, $accountForPseudoStateSuffix);
        } elseif ($subjectOnly) {
            ++$this->subjectMatchLookups;
            $elementId = $this->readSubjectId ??= $this->subjectElementId($element, $this->readKey);
        } else {
            $elementId = $this->readPositionId ??= $this->matchElementIds[$this->readKey] ??= count($this->matchElementIds);
        }
        if ( isset($this->matchRows[$selectorId]) ) {
            $offset = ($elementId >> 2) - $this->matchRowBases[$selectorId];
            if ( $offset >= 0 && isset($this->matchRows[$selectorId][$offset]) ) {
                $state = (ord($this->matchRows[$selectorId][$offset]) >> (($elementId & 3) << 1)) & 3;
                if ( 0 !== $state ) {
                    ++$this->matchHits;
                    $this->matchRowOrder[$selectorId] = true;
                    return self::RESULTS[$state];
                }
            }
        }

        ++$this->matchMisses;
        ++$this->matchExecutions;
        $context = $this->selectorContexts[$selectorId] ??= $this->selectorContext($selector);
        if ( null !== $inputs || $context < 0 ) {
            // The shared cache must not hold nodes of the documents it serves.
            $match = CssSelectorMatcher::matches($element, $selector, $accountForPseudoStateSuffix, $inputs ?? $this);
        } else {
            $this->ancestorWalks[$context] ??= array();
            $before = count($this->ancestorWalks[$context]['nodes'] ?? array());
            $match = CssSelectorMatcher::matches($element, $selector, $accountForPseudoStateSuffix, $this, $this->ancestorWalks[$context]);
            $this->ancestorWalksRetained += (count($this->ancestorWalks[$context]['nodes'] ?? array()) - $before) * count($selector['combinators']);
            if ( $this->ancestorWalksRetained > $this->maxAncestorWalks ) {
                $this->ancestorWalks = array();
                $this->ancestorWalksRetained = 0;
            }
        }
        $state = $match['supported'] ? ($match['matches'] ? 2 : 1) : 3;
        $this->storeMatch($selectorId, $elementId, $state);
        return self::RESULTS[$state];
    }

    /**
     * @param array{universal: list<array{order: int, rule: array<string, mixed>}>, ids: array<string, list<array{order: int, rule: array<string, mixed>}>>, classes: array<string, list<array{order: int, rule: array<string, mixed>}>>, tags: array<string, list<array{order: int, rule: array<string, mixed>}>>, attributes: array<string, list<array{order: int, rule: array<string, mixed>}>>, total: int} $index
     * @return list<array<string, mixed>>
     */
    public function styleRuleCandidates(DOMElement $element, string $collection, array $index): array
    {
        $key = $collection . "\0" . $this->candidateSignature($element) . CssSubjectIndex::attributeValueSignature($element, $index, $this);
        if ( ! isset($this->ruleCandidates[$key]) && isset($this->ruleCandidates[$elementListKey = $collection . "\0" . $this->elementKey($element)]) ) {
            $key = $elementListKey;
        }
        if ( isset($this->ruleCandidates[$key]) ) {
            ++$this->candidateRuleHits;
            $rules = $this->ruleCandidates[$key];
            unset($this->ruleCandidates[$key]);
            $this->ruleCandidates[$key] = $rules;
            return $rules;
        }

        ++$this->candidateRuleMisses;

        $candidates = CssSubjectIndex::entries($element, $index, $this);
        if ( ! $this->candidateOrderIsSignatureExact($candidates) ) {
            // Two distinct entries share a cascade position, so their relative
            // order follows the element's own class and attribute order, which
            // the signature sorts away. Keep this list to this element.
            $key = $collection . "\0" . $this->elementKey($element);
            ++$this->candidateElementKeyedLists;
        }
        $rules = array_column($candidates, 'rule');
        $this->candidateRuleChecks += count($rules);
        $this->candidateRulesSkipped += $index['total'] - count($rules);

        $ruleCount = count($rules);
        if ( $ruleCount > $this->maxCandidateRules ) {
            return $rules;
        }
        while (
            $this->candidateRulesRetained + $ruleCount > $this->maxCandidateRules
            || count($this->ruleCandidates) >= self::MAX_CANDIDATE_LISTS
        ) {
            $oldestKey = array_key_first($this->ruleCandidates);
            $this->candidateRulesRetained -= count($this->ruleCandidates[$oldestKey]);
            unset($this->ruleCandidates[$oldestKey]);
            ++$this->candidateRuleEvictions;
        }
        $this->candidateRulesRetained += $ruleCount;
        $this->ruleCandidates[$key] = $rules;
        $this->candidateRulePeakEntries = max($this->candidateRulePeakEntries, count($this->ruleCandidates));
        $this->candidateRulePeakRetained = max($this->candidateRulePeakRetained, $this->candidateRulesRetained);
        return $rules;
    }

    /**
     * A {@see styleRuleCandidates()} collection name no other index shares,
     * for a caller that builds its own subject index over a rule list.
     */
    public static function uniqueCandidateCollection(string $label): string
    {
        return $label . '#' . ++self::$candidateCollections;
    }

    private static int $candidateCollections = 0;

    /** @var array<string, list<array<string, mixed>>> */
    private array $matchedCandidates = array();

    private int $matchedCandidatesRetained = 0;

    /**
     * The rules of a {@see styleRuleCandidates()} list whose selector matches
     * the element, its pseudo-state suffix aside, in the same order. Many
     * readers ask about one element for different properties, so the list is
     * matched once per element and collection until the lists are released. A
     * reader of the resting element skips the rules that carry a suffix.
     *
     * @param list<array<string, mixed>> $candidates The element's candidates in `$collection`.
     * @return list<array<string, mixed>>
     */
    public function matchingCandidates(DOMElement $element, string $collection, array $candidates): array
    {
        $key = $collection . "\0" . $this->elementKey($element);
        if ( isset($this->matchedCandidates[$key]) ) {
            return $this->matchedCandidates[$key];
        }
        $matched = array();
        foreach ( $candidates as $rule ) {
            if ( $this->matches($element, (string) ($rule['selector'] ?? ''), $rule['parsed'] ?? array(), true)['matches'] ) {
                $matched[] = $rule;
            }
        }
        $size = count($matched) + 1;
        if ( $size > $this->maxCandidateRules ) {
            return $matched;
        }
        if ( $this->matchedCandidatesRetained + $size > $this->maxCandidateRules ) {
            $this->releaseMatchedCandidateLists();
        }
        $this->matchedCandidatesRetained += $size;
        return $this->matchedCandidates[$key] = $matched;
    }

    /** Release collected and matched candidate lists without invalidating individual selector results. */
    public function releaseCandidateLists(): void
    {
        $this->ruleCandidates = array();
        $this->candidateRulesRetained = 0;
        $this->releaseMatchedCandidateLists();
    }

    private function releaseMatchedCandidateLists(): void
    {
        $this->matchedCandidates = array();
        $this->matchedCandidatesRetained = 0;
    }

    /** Bind a caller-proven equivalent immutable subtree. */
    public function bindSubtreeKey(DOMElement $element, int $key): void
    {
        $this->subtreeKeys[$element] = $key;
    }

    /** Bind the ordered tag and attribute signatures of an element's children. */
    public function bindChildrenKey(DOMElement $element, int $key): void
    {
        $this->childrenKeys[$element] = $key;
    }

    public function subtreeKey(DOMElement $element, bool $directChildren): ?int
    {
        return $directChildren ? ($this->childrenKeys[$element] ?? null) : ($this->subtreeKeys[$element] ?? null);
    }

    private ?self $sharedRelativeResults = null;

    /** Share results only where the caller also shares the subtree id space. */
    public function shareRelativeResults(self $cache): void
    {
        $this->sharedRelativeResults = $cache;
    }

    public function hasResult(string $group, int $subtree): ?int
    {
        return ($this->sharedRelativeResults ?? $this)->hasResults[$group][$subtree] ?? null;
    }

    public function storeHasResult(string $group, int $subtree, int $result): void
    {
        $cache = $this->sharedRelativeResults ?? $this;
        if ($cache->hasResultCount >= self::MAX_HAS_RESULTS) return;
        $cache->hasResults[$group][$subtree] = $result;
        ++$cache->hasResultCount;
    }

    private int $revision = 0;

    /** Counts clear() calls: a reader that derived something from the cached document drops it when this changes. */
    public function revision(): int
    {
        return $this->revision;
    }

    /** Clear results and selector inputs after a source-DOM mutation. */
    public function clear(): void
    {
        ++$this->revision;
        $this->subtreeKeys = new WeakMap();
        $this->childrenKeys = new WeakMap();
        $this->hasResults = array();
        $this->hasResultCount = 0;
        $this->classTokens = array();
        $this->attributes = array();
        $this->attributeValues = array();
        $this->classTokenLists = array();
        $this->attributeNames = array();
        $this->matchRows = array();
        $this->matchRowBases = array();
        $this->matchRowResults = array();
        $this->matchRowOrder = array();
        $this->selectorIds = array();
        $this->suffixSelectorIds = array();
        $this->subjectOnlySelectors = array();
        $this->ancestorOnlySelectors = array();
        $this->subjectAttributes = array();
        $this->readElement = null;
        $this->requiredAncestorTokens = array();
        $this->unsupportedSelectors = array();
        $this->ancestorTokens = null;
        $this->ancestorAnswers = null;
        $this->ancestorAnswerCount = 0;
        $this->releaseMatchedCandidateLists();
        $this->selectorContexts = array();
        $this->contextIds = array();
        $this->ancestorWalks = array();
        $this->ancestorWalksRetained = 0;
        $this->matchElementIds = array();
        $this->matchBytes = 0;
        $this->matchEntries = 0;
        $this->releaseCandidateLists();
        $this->candidateSignatures = array();
        $this->subjectSignatures = array();
        $this->signatureIds = array();
        $this->detachedElementKeys = new WeakMap();
        $this->connectedElementKeys = new WeakMap();
        $this->connectedElements = array();
        $this->boundElements = array();
        $this->boundIds = array();
        $this->nextConnectedElementKey = 0;
        $this->nextDetachedElementKey = 0;
    }

    /**
     * The inputs styleRuleCandidates() reads: tag, id, class tokens (with
     * multiplicity, since a repeated token merges its bucket twice; editor
     * anchor ids derive from them) and selector-readable attribute names.
     * Elements with equal signatures collect equal candidate lists.
     */
    private function candidateSignature(DOMElement $element): string
    {
        $elementKey = $this->elementKey($element);
        if ( isset($this->candidateSignatures[$elementKey]) ) {
            return $this->candidateSignatures[$elementKey];
        }

        ++$this->candidateSignatureBuilds;
        $classes = $this->classTokens($element);
        sort($classes, SORT_STRING);
        $names = $this->attributeNames($element);
        sort($names, SORT_STRING);
        $signature = serialize(array( strtolower($element->tagName), $this->attribute($element, 'id'), $classes, $names ));
        return $this->candidateSignatures[$elementKey] = 'candidates:' . $this->signatureId($signature);
    }

    /**
     * Whether the sorted candidates are fully ordered by cascade position.
     * Repeated entries are the same rule, so only distinct entries that tie
     * make the order depend on how the element's buckets were merged.
     *
     * @param array<array-key, array<string, mixed>> $candidates Sorted candidates.
     */
    private function candidateOrderIsSignatureExact(array $candidates): bool
    {
        $first = array_key_first($candidates);
        // Keyed by their order alone, no two entries share a position.
        if ( null === $first || ( is_int($first) && ! isset($candidates[$first]['sequence']) ) ) {
            return true;
        }
        $previous = null;
        foreach ( $candidates as $candidate ) {
            if (
                null !== $previous
                && $previous['order'] === $candidate['order']
                && ($previous['sequence'] ?? $previous['order']) === ($candidate['sequence'] ?? $candidate['order'])
                && $previous['rule'] !== $candidate['rule']
            ) {
                return false;
            }
            $previous = $candidate;
        }
        return true;
    }

    /** @param array<string, mixed> $selector */
    private function internSelector(string $selectorText, array $selector, bool $accountForPseudoStateSuffix): int
    {
        // Without a state suffix there is nothing to account for, so both
        // readings give one result and share it.
        if ( null === ($selector['pseudo_state_suffix_span'] ?? null) ) {
            $shared = $accountForPseudoStateSuffix ? ($this->selectorIds[$selectorText] ?? null) : ($this->suffixSelectorIds[$selectorText] ?? null);
            if ( null !== $shared ) {
                if ( $accountForPseudoStateSuffix ) {
                    return $this->suffixSelectorIds[$selectorText] = $shared;
                }
                return $this->selectorIds[$selectorText] = $shared;
            }
        }
        $selectorId = count($this->selectorIds) + count($this->suffixSelectorIds);
        if ( ($selector['supported'] ?? false) && ($accountForPseudoStateSuffix || null === ($selector['pseudo_state_suffix_span'] ?? null)) ) {
            $required = CssSelectorMatcher::requiredSubjectAttribute($selector);
            if ( null !== $required ) {
                $this->subjectAttributes[$selectorId] = $required;
            }
            $ancestors = CssSelectorMatcher::requiredAncestorTokens($selector);
            if ( array() !== $ancestors ) {
                $this->requiredAncestorTokens[$selectorId] = $ancestors;
            }
        } else {
            $this->unsupportedSelectors[$selectorId] = true;
        }
        if ( $accountForPseudoStateSuffix ) {
            return $this->suffixSelectorIds[$selectorText] = $selectorId;
        }
        return $this->selectorIds[$selectorText] = $selectorId;
    }

    /**
     * The interned id of a selector without its subject compound, for
     * selectors whose match walks up the ancestors.
     *
     * @param array<string, mixed> $selector
     */
    private function selectorContext(array $selector): int
    {
        $combinators = $selector['combinators'] ?? array();
        if ( ! in_array(' ', $combinators, true) ) {
            return -1;
        }
        $context = serialize(array( array_slice($selector['compounds'], 0, -1), array_slice($combinators, 0, -1) ));
        return $this->contextIds[$context] ??= count($this->contextIds);
    }

    /**
     * Record one result in its selector's row, growing the row to cover the
     * element id and evicting other rows when the byte bound is exceeded.
     */
    private function storeMatch(int $selectorId, int $elementId, int $state): void
    {
        $byte = $elementId >> 2;
        if ( ! isset($this->matchRows[$selectorId]) ) {
            $this->matchRows[$selectorId] = str_repeat("\0", self::MIN_ROW_BYTES);
            $this->matchRowBases[$selectorId] = $byte;
            $this->matchRowResults[$selectorId] = 0;
            $this->matchBytes += self::ROW_OVERHEAD_BYTES + self::MIN_ROW_BYTES;
        } else {
            // Rows double in whichever direction they need room, so growing a
            // row costs amortized O(1) per byte it ends up holding.
            $base = $this->matchRowBases[$selectorId];
            $length = strlen($this->matchRows[$selectorId]);
            if ( $byte < $base ) {
                $newBase = max(0, min($byte, $base - $length));
                $this->matchRows[$selectorId] = str_repeat("\0", $base - $newBase) . $this->matchRows[$selectorId];
                $this->matchRowBases[$selectorId] = $newBase;
                $this->matchBytes += $base - $newBase;
            } elseif ( $byte - $base >= $length ) {
                $grow = max($byte - $base + 1, 2 * $length) - $length;
                $this->matchRows[$selectorId] .= str_repeat("\0", $grow);
                $this->matchBytes += $grow;
            }
        }
        // Write through the property so the row string is modified in place.
        $offset = $byte - $this->matchRowBases[$selectorId];
        $this->matchRows[$selectorId][$offset] = chr(ord($this->matchRows[$selectorId][$offset]) | ($state << (($elementId & 3) << 1)));
        ++$this->matchRowResults[$selectorId];
        ++$this->matchEntries;
        // The row just written moves to the back, so eviction reaches it last.
        unset($this->matchRowOrder[$selectorId]);
        $this->matchRowOrder[$selectorId] = false;
        if ( $this->matchBytes > $this->maxMatchBytes ) {
            $this->evictMatchRows($selectorId);
        }
        $this->matchPeakEntries = max($this->matchPeakEntries, $this->matchEntries);
        $this->matchPeakBytes = max($this->matchPeakBytes, $this->matchBytes);
    }

    /**
     * Drop whole rows from the front of the eviction order until the cache is
     * an eighth below its bound. A referenced row is moved to the back with
     * its bit cleared instead, so each row is passed over at most once per
     * batch. The batch frees an eighth of the bound, and a pass touches each
     * row at most twice, so eviction costs amortized O(1) per byte stored.
     */
    private function evictMatchRows(int $keep): void
    {
        $target = $this->maxMatchBytes - intdiv($this->maxMatchBytes, 8);
        while ( $this->matchBytes > $target ) {
            $evict = array();
            $requeue = array();
            $bytes = $this->matchBytes;
            foreach ( $this->matchRowOrder as $selectorId => $referenced ) {
                if ( $bytes <= $target || $selectorId === $keep ) {
                    break;
                }
                if ( $referenced ) {
                    $requeue[] = $selectorId;
                    continue;
                }
                $evict[] = $selectorId;
                $bytes -= self::ROW_OVERHEAD_BYTES + strlen($this->matchRows[$selectorId]);
            }
            foreach ( $evict as $selectorId ) {
                $this->matchBytes -= self::ROW_OVERHEAD_BYTES + strlen($this->matchRows[$selectorId]);
                $this->matchEntries -= $this->matchRowResults[$selectorId];
                $this->matchEvictions += $this->matchRowResults[$selectorId];
                ++$this->matchRowEvictions;
                unset($this->matchRows[$selectorId], $this->matchRowBases[$selectorId], $this->matchRowResults[$selectorId], $this->matchRowOrder[$selectorId]);
            }
            foreach ( $requeue as $selectorId ) {
                unset($this->matchRowOrder[$selectorId]);
                $this->matchRowOrder[$selectorId] = false;
            }
            if ( array() === $evict && array() === $requeue ) {
                // Only the row being written remains; it is always kept.
                return;
            }
            if ( array() !== $requeue ) {
                // Keep the row being written behind the second-chance rows.
                unset($this->matchRowOrder[$keep]);
                $this->matchRowOrder[$keep] = false;
            }
        }
    }

    /**
     * The interned id the results of a subject-only selector are stored under.
     * It gives the same result on every element with the same tag name and
     * attributes, so its result is keyed by that full signature. Every other
     * selector reads the element's position and keeps the element key. Both
     * are interned to one id space.
     */
    private function subjectElementId(DOMElement $element, string $elementKey): int
    {
        if ( isset($this->subjectSignatures[$elementKey]) ) {
            return $this->subjectSignatures[$elementKey];
        }

        ++$this->subjectSignatureBuilds;
        // Attribute reads go through hasAttribute()/getAttribute() by
        // qualified name. Namespaced nodes can answer those for names they do
        // not list as plain attributes, so they keep their element key.
        if ( null !== $element->namespaceURI ) {
            return $this->subjectSignatures[$elementKey] = $this->matchElementIds[$elementKey] ??= count($this->matchElementIds);
        }
        $attributes = array();
        foreach ( $element->attributes ?? array() as $attribute ) {
            if ( null !== $attribute->namespaceURI || array_key_exists($attribute->nodeName, $attributes) ) {
                return $this->subjectSignatures[$elementKey] = $this->matchElementIds[$elementKey] ??= count($this->matchElementIds);
            }
            $attributes[$attribute->nodeName] = $attribute->value;
        }
        ksort($attributes, SORT_STRING);
        $signature = 'subject:' . $this->signatureId(serialize(array( strtolower($element->tagName), $attributes )));
        return $this->subjectSignatures[$elementKey] = $this->matchElementIds[$signature] ??= count($this->matchElementIds);
    }

    private function signatureId(string $signature): int
    {
        return $this->signatureIds[$signature] ??= count($this->signatureIds) + 1;
    }

    /**
     * Give an element a caller-owned key instead of its cache-assigned key. The
     * caller must keep the wrapper alive for this cache revision and never
     * mutate its document, so the key always names the same native node. A
     * deep page's node path costs about a kilobyte per element; a short id
     * costs a few bytes.
     */
    public function bindElementKey(DOMElement $element, string $key): void
    {
        $this->connectedElementKeys[$element] = $key;
        $this->readElement = null;
    }

    /**
     * Key each element by its position in a list the caller owns,
     * `<prefix><position>`, instead of its cache-assigned key. The caller must
     * never mutate these documents during this cache revision, so a key
     * always names the same native node. This uses one object-id slot per
     * element instead of a weak map entry. Retaining the wrappers keeps PHP from
     * reusing their object ids.
     *
     * @param list<DOMElement> $elements
     */
    public function bindElementKeys(array $elements, string $prefix): void
    {
        $this->boundElements = $elements;
        $this->boundPrefix = $prefix;
        $this->boundIds = array();
        $this->readElement = null;
        foreach ($elements as $id => $element) $this->boundIds[spl_object_id($element)] = $id;
    }

    /** Element identity within this cache revision, shared by per-element style memos. */
    public function elementKey(DOMElement $element): string
    {
        if ( $element === $this->readElement ) {
            ++$this->connectedElementKeyHits;
            return $this->readKey;
        }
        $bound = $this->boundIds[spl_object_id($element)] ?? null;
        if ( null !== $bound && $this->boundElements[$bound] === $element ) {
            ++$this->connectedElementKeyHits;
            return $this->boundPrefix . $bound;
        }
        if ( isset($this->connectedElementKeys[$element]) ) {
            ++$this->connectedElementKeyHits;
            return $this->connectedElementKeys[$element];
        }

        if ( $element->isConnected ) {
            // Retaining the DOM wrapper keeps its identity stable for this
            // revision. No node-path walk is needed to distinguish it.
            ++$this->connectedElementKeyBuilds;
            $this->connectedElements[] = $element;
            return $this->connectedElementKeys[$element] = 'connected:' . ++$this->nextConnectedElementKey;
        }

        // Detached nodes can share a path such as `/p`; keep their live wrapper
        // identity without retaining the wrapper or ever reusing its token.
        if ( ! isset($this->detachedElementKeys[$element]) ) {
            $this->detachedElementKeys[$element] = ++$this->nextDetachedElementKey;
        }

        return 'detached:' . $this->detachedElementKeys[$element];
    }
}
