<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;

/** Finds bindings at candidate ranges and carries equivalent bindings into a shared part. */
final class ShellRuntimeBindings
{
    /** @var array<string,array<int,array<string,mixed>>> Entities of this call's manifest declarations, by payload hash. */
    private array $manifestEntities = array();

    /**
     * Resolve manifest declarations once per extraction so the bindings their
     * records hold are read like inline ones.
     *
     * @param array<int,array<string,mixed>> $declarations @param array<int,array<string,mixed>> $records
     */
    public function resolveManifestEntities(array $declarations, array $records): void
    {
        $this->manifestEntities = array();
        foreach ($declarations as $declaration) if (RuntimeEntityManifest::SCHEMA === ($declaration['payload']['schema'] ?? null)) $this->manifestEntities[RuntimeDeclarations::hash($declaration['payload'])] = RuntimeEntityManifest::resolve($declaration['payload'], $records);
    }

    /** @param array<string,mixed> $declaration @return array<int|string,mixed> */
    public function entities(array $declaration): array
    {
        $payload = $declaration['payload'] ?? array();
        if (RuntimeEntityManifest::SCHEMA === ($payload['schema'] ?? null)) return $this->manifestEntities[RuntimeDeclarations::hash($payload)];
        return ArrayField::array($payload, 'entities');
    }

    /**
     * Entity bindings of a page whose anchored block lies inside one of the
     * ranges, and whether any other binding touches those ranges.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @param array<string,mixed> $page
     * @param array<int,array{offset:int,length:int}> $ranges
     * @return array{refs:list<array{declaration:int|string,entity:int|string,binding:int|string,offset:int,range:array{offset:int,length:int}}>,blocked:bool}
     */
    public function runtimeBindingsInRanges(array $declarations, array $page, array $ranges, bool $recoverPosition = false): array
    {
        $refs = array();
        $blocked = false;
        if (array() === $ranges) return array('refs' => $refs, 'blocked' => false);
        $documentIndex = null;
        foreach ($declarations as $declarationIndex => $declaration) foreach ($this->entities($declaration) as $entityIndex => $entity) foreach (is_array($entity) ? ($entity['bindings'] ?? array()) : array() as $bindingIndex => $binding) {
            // A binding stored as a manifest record is not rewritten here, so
            // chrome holding one stays page-owned rather than moving.
            $movable = RuntimeEntityManifest::SCHEMA !== ($declaration['payload']['schema'] ?? null);
            $position = $binding['position'] ?? null;
            if (($binding['source_path'] ?? null) !== ($page['source_path'] ?? null)) continue;
            $search = $binding['search_block_markup'] ?? null;
            if (!is_string($search) || '' === $search) continue;
            $documentIndex ??= new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($page['canonical_block_markup']);
            $block = BindingAnchors::positionMatches($position, $documentIndex, $search) ? ($documentIndex->ranges()[$position['block_index']] ?? null) : null;
            // Shell extraction may already have shifted the wrapper's exact
            // anchor. Check all matching blocks when the old position is stale.
            if (null === $block && $recoverPosition) {
                foreach ($documentIndex->ranges() as $candidate) {
                    if ($candidate['length'] !== strlen($search) || $search !== substr($documentIndex->markup, $candidate['offset'], $candidate['length'])) continue;
                    foreach ($ranges as $range) {
                        if ($candidate['offset'] < $range['offset'] + $range['length'] && $candidate['offset'] + $candidate['length'] > $range['offset']) {
                            $blocked = true;
                            continue 3;
                        }
                    }
                }
            }
            foreach ($ranges as $range) {
                if (is_array($block) && $block['offset'] >= $range['offset'] && $block['offset'] + $block['length'] <= $range['offset'] + $range['length']) {
                    if ($movable) $refs[] = array('declaration' => $declarationIndex, 'entity' => $entityIndex, 'binding' => $bindingIndex, 'offset' => $block['offset'], 'range' => $range);
                    else $blocked = true;
                    continue 2;
                }
            }
            // A binding whose block only partly overlaps the shell, or whose
            // exact anchor sits inside the shell without a positioned block (a
            // converter can anchor on a projected block that is not a direct
            // descendant range, such as a form in a responsive shell), cannot
            // move with the chrome and keeps it page-owned.
            foreach ($ranges as $range) {
                $overlaps = is_array($block) && $block['offset'] < $range['offset'] + $range['length'] && $block['offset'] + $block['length'] > $range['offset'];
                if ($overlaps || (null === $block && str_contains(substr($page['canonical_block_markup'], $range['offset'], $range['length']), $search))) $blocked = true;
            }
        }
        usort($refs, static fn(array $left, array $right): int => $left['offset'] <=> $right['offset']);
        return array('refs' => $refs, 'blocked' => $blocked);
    }

    /**
     * Decide whether the entity bindings inside a shared shell can move into
     * the shared part. Every page in the cluster must bind the same entities,
     * in the same order, each owning exactly one binding: identical chrome then
     * carries one entity, not a copy per page. The entity kept is the one bound
     * in the page whose markup becomes the part, so its document markers match
     * the part; the other pages' copies are dropped, and the kept entity lists
     * every source fallback its one replacement stands for in
     * `replaced_fallback_identities`. An entity is compared
     * without its binding, source, identities and document marker seeds; the
     * kept entity may also carry selector attribute markers another page's
     * copy lacks (EntityEquivalence::coveredBy()).
     *
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,int> $indexes
     * @param array<int,list<array<string,mixed>>> $shellBindings
     * @param array<string,mixed> $first
     * @return array{keep:list<array<string,mixed>>,drop:list<array{declaration:int|string,entity:int|string}>}|null
     */
    public function sharedShellBindingHoist(array $declarations, array $pages, array $indexes, array $shellBindings, array $first, string $area): ?array
    {
        $canonical = self::canonicalRoute($pages, $indexes, $first);
        // A complete device bundle retains every disjoint variant in the part;
        // its positioned descendant bindings can move together with that bundle.
        if (null === $canonical || !isset($shellBindings[$canonical]) || !empty($first['nested_shell']) && empty($first['device_document_bundle']) && array() !== ($first['additional_ranges'] ?? array())) return null;
        $partMarkup = (string) ($first['template_part_markup'] ?? '');
        if (array() !== $this->uncoveredShellBindingRoutes($declarations, $indexes, $shellBindings, $canonical)) return null;
        $keep = array();
        $partRanges = (new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($partMarkup))->ranges();
        $pageMarkup = $pages[$canonical]['canonical_block_markup'];
        $pageRanges = (new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($pageMarkup))->ranges();
        foreach ($shellBindings[$canonical] as $ref) {
            $search = $declarations[$ref['declaration']]['payload']['entities'][$ref['entity']]['bindings'][$ref['binding']]['search_block_markup'];
            $rank = count(array_filter($pageRanges, static fn(array $range): bool => $range['offset'] >= $ref['range']['offset'] && $range['offset'] <= $ref['offset'] && $search === substr($pageMarkup, $range['offset'], $range['length'])));
            $matches = array();
            foreach ($partRanges as $blockIndex => $range) if ($search === substr($partMarkup, $range['offset'], $range['length'])) $matches[] = array('block_index' => $blockIndex) + $range;
            $match = $matches[$rank - 1] ?? null;
            if (null === $match) return null;
            $keep[] = $ref + array('position' => array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => $match['block_index'], 'offset' => $match['offset'], 'length' => $match['length']), 'occurrence' => substr_count(substr($partMarkup, 0, $match['offset']), $search) + 1);
        }
        // Each kept entity replaces its own source fallback and the matching
        // fallbacks of the pages whose duplicates are dropped.
        $drop = array();
        foreach ($keep as $position => $ref) $keep[$position]['replaced_fallback_identities'] = array();
        foreach ($indexes as $index) foreach ($shellBindings[$index] ?? array() as $position => $ref) {
            $identity = $declarations[$ref['declaration']]['payload']['entities'][$ref['entity']]['fallback_identity'] ?? null;
            if (is_string($identity) && '' !== $identity) $keep[$position]['replaced_fallback_identities'][] = $identity;
            if ($index !== $canonical) $drop[] = array('declaration' => $ref['declaration'], 'entity' => $ref['entity']);
        }
        foreach ($keep as $position => $ref) { $identities = array_values(array_unique($ref['replaced_fallback_identities'])); sort($identities, SORT_STRING); $keep[$position]['replaced_fallback_identities'] = $identities; }
        return array('keep' => $keep, 'drop' => $drop);
    }

    /**
     * Cluster routes whose shell bindings the canonical route's copy does not
     * stand for: the canonical page's entities are the ones kept, so each other
     * page must bind as many entities, each equivalent to, or covered by, the
     * canonical one at the same position (EntityEquivalence::coveredBy()).
     * The canonical route is never listed.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,int> $indexes
     * @param array<int,list<array<string,mixed>>> $shellBindings
     * @return list<int>
     */
    public function uncoveredShellBindingRoutes(array $declarations, array $indexes, array $shellBindings, int $canonical): array
    {
        $entityAt = static fn (array $ref): array => $declarations[$ref['declaration']]['payload']['entities'][$ref['entity']];
        $typeAt = static fn (array $ref): string => (string) ($declarations[$ref['declaration']]['type'] ?? '');
        $canonicalRefs = array_values($shellBindings[$canonical] ?? array());
        $uncovered = array();
        foreach ($indexes as $index) {
            $refs = array_values($shellBindings[$index] ?? array());
            if (count($refs) !== count($canonicalRefs)) { $uncovered[] = $index; continue; }
            foreach ($refs as $position => $ref) {
                $kept = $canonicalRefs[$position];
                $entity = EntityEquivalence::underFormIdOf($entityAt($ref), $entityAt($kept));
                $key = EntityEquivalence::key($entity, $typeAt($ref));
                if (null === $key || $typeAt($ref) !== $typeAt($kept) || ($key !== EntityEquivalence::key($entityAt($kept), $typeAt($kept)) && !EntityEquivalence::coveredBy($entity, $entityAt($kept), $typeAt($ref)))) { $uncovered[] = $index; continue 2; }
            }
        }
        return $uncovered;
    }

    /**
     * The cluster route whose markup becomes the shared part.
     *
     * @param array<int,array<string,mixed>> $pages @param array<int,int> $indexes @param array<string,mixed> $first
     */
    public static function canonicalRoute(array $pages, array $indexes, array $first): ?int
    {
        $canonical = null;
        foreach ($indexes as $index) if (($pages[$index]['source_path'] ?? null) === ($first['source_path'] ?? null)) $canonical = $index;
        return $canonical;
    }

    /**
     * Re-anchor the kept bindings on the shared part and drop the duplicate
     * entities the other pages carried for the same chrome.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @param array{keep:list<array<string,mixed>>,drop:list<array{declaration:int|string,entity:int|string}>} $hoist
     * @return array<int,array<string,mixed>>
     */
    public static function applySharedShellBindingHoist(array $declarations, array $hoist, string $partSourcePath): array
    {
        foreach ($hoist['keep'] as $ref) {
            $entity = &$declarations[$ref['declaration']]['payload']['entities'][$ref['entity']];
            $binding = &$entity['bindings'][$ref['binding']];
            $binding['source_path'] = $partSourcePath;
            $binding['occurrence'] = $ref['occurrence'];
            $binding['position'] = $ref['position'];
            unset($binding['projected_anchor']);
            $entity['source_path'] = $partSourcePath;
            if (1 < count($ref['replaced_fallback_identities'])) $entity['replaced_fallback_identities'] = $ref['replaced_fallback_identities'];
            unset($binding, $entity);
        }
        $touched = array();
        foreach ($hoist['drop'] as $ref) {
            unset($declarations[$ref['declaration']]['payload']['entities'][$ref['entity']]);
            $touched[$ref['declaration']] = true;
        }
        foreach (array_keys($touched) as $declarationIndex) $declarations[$declarationIndex]['payload']['entities'] = array_values($declarations[$declarationIndex]['payload']['entities']);
        return $declarations;
    }

    /**
     * A route joining a part whose bindings already anchor on it: drop the
     * route's own entities and let the part's equivalent entities replace
     * their fallbacks. Device copies of one binding share an equivalence
     * key, so entities pair up by key in order. Null when the route's
     * bindings are not the part's.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @param list<array{declaration:int|string,entity:int|string}> $refs
     * @return array<int,array<string,mixed>>|null
     */
    public static function joinSharedShellBindings(array $declarations, array $refs, string $partSourcePath): ?array
    {
        $anchored = array();
        foreach ($declarations as $declarationIndex => $declaration) foreach ($declaration['payload']['entities'] ?? array() as $entityIndex => $entity) {
            if (!is_array($entity) || $partSourcePath !== ($entity['source_path'] ?? null)) continue;
            $key = EntityEquivalence::key($entity, (string) ($declaration['type'] ?? ''));
            if (null === $key) return null;
            $anchored[$key][] = array($declarationIndex, $entityIndex);
        }
        $pairs = array();
        foreach ($refs as $ref) {
            $key = EntityEquivalence::key($declarations[$ref['declaration']]['payload']['entities'][$ref['entity']], (string) ($declarations[$ref['declaration']]['type'] ?? ''));
            if (null === $key || array() === ($anchored[$key] ?? array())) return null;
            $pairs[] = array(array_shift($anchored[$key]), $ref);
        }
        if (array() !== array_merge(...array_values($anchored))) return null;
        $drop = array();
        foreach ($pairs as [[$declarationIndex, $entityIndex], $ref]) {
            $kept = &$declarations[$declarationIndex]['payload']['entities'][$entityIndex];
            $dropped = $declarations[$ref['declaration']]['payload']['entities'][$ref['entity']];
            $identities = array_values(array_unique(array_filter(array_merge(array($kept['fallback_identity'] ?? null), $kept['replaced_fallback_identities'] ?? array(), array($dropped['fallback_identity'] ?? null), $dropped['replaced_fallback_identities'] ?? array()), static fn($identity): bool => is_string($identity) && '' !== $identity)));
            sort($identities, SORT_STRING);
            if (1 < count($identities)) $kept['replaced_fallback_identities'] = $identities;
            unset($kept);
            $drop[] = array('declaration' => $ref['declaration'], 'entity' => $ref['entity']);
        }
        return self::applySharedShellBindingHoist($declarations, array('keep' => array(), 'drop' => $drop), $partSourcePath);
    }
}
