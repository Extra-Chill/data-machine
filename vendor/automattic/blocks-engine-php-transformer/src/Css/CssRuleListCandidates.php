<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use DOMElement;

/**
 * The rules of a list whose subject compound an element could match, so an
 * element is not matched against every rule of a large stylesheet (#6752).
 */
final class CssRuleListCandidates
{
    private const INDEXED_RULE_COUNT = 16;
    private const MAX_RULE_INDEXES = 8;

    /** @var list<array{rules: list<array<string, mixed>>, index: array<string, mixed>, collection: string}> Oldest first. */
    private array $indexes = array();

    public function __construct(private readonly CssSelectorMatchCache $matchCache)
    {
    }

    /**
     * The rules, in order, filed under the element's id, a class, its tag or
     * an attribute it carries, and those with no such key. A rule left out is
     * a supported non-match; an unsupported selector has no key, so it is
     * always returned and its reader still reports it. Each rule list is
     * indexed once, and elements with one selector signature share a list.
     *
     * @param list<array<string, mixed>> $rules
     * @return list<array<string, mixed>>
     */
    public function forElement(DOMElement $element, array $rules): array
    {
        if ( count($rules) < self::INDEXED_RULE_COUNT ) {
            return $rules;
        }
        $found = null;
        foreach ( $this->indexes as $position => $entry ) {
            // Lists passed down from one analysis are one array, which the
            // identity check answers without comparing rules.
            if ( $entry['rules'] === $rules ) {
                $found = $position;
                break;
            }
        }
        if ( null === $found ) {
            if ( count($this->indexes) >= self::MAX_RULE_INDEXES ) {
                array_shift($this->indexes);
            }
            $this->indexes[] = array(
                'rules' => $rules,
                'index' => CssSubjectIndex::build(array_values($rules)),
                'collection' => CssSelectorMatchCache::uniqueCandidateCollection('rule-list'),
            );
            $found = array_key_last($this->indexes);
        }
        $entry = $this->indexes[$found];
        return $this->matchCache->styleRuleCandidates($element, $entry['collection'], $entry['index']);
    }
}
