<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use InvalidArgumentException;

/**
 * Whole-page candidates: opt-in producer evidence that one entity row stands
 * for one canonical source page (`blocks-engine/whole-page-candidate/v1`).
 *
 * The plan projects each candidate onto its page as a hint to consumers. It is
 * never an instruction to omit the page or claim its route.
 */
final class WholePageCandidates
{
    public const OMITTED = 'wordpress_site_plan_whole_page_candidate_omitted';

    /**
     * Project opt-in entity evidence onto its canonical page. This is a hint to
     * consumers, never an instruction to omit create_page or claim a route.
     * Works for both inline entities and content-addressed entity manifests.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     * @param list<array<string,mixed>>|null $findings Collect omissions only when requested.
     * @return array<int,array<string,mixed>>
     */
    public static function attach(array $pages, array $declarations, array $records, ?array &$findings = null): array
    {
        $bySource = array_column($pages, null, 'source_path');
        $candidates = array();
        foreach ($declarations as $declaration) {
            foreach (self::entities($declaration, $records) as $entity) {
                if (!is_array($entity) || !array_key_exists('whole_page_candidate', $entity)) continue;
                $source = $entity['source_path'] ?? null;
                $page = is_string($source) ? ($bySource[$source] ?? null) : null;
                $id = $entity['id'] ?? null;
                $route = $entity['source_route'] ?? null;
                if ('blocks-engine/whole-page-candidate/v1' !== $entity['whole_page_candidate']
                    || 'entity_collection' !== ($declaration['kind'] ?? null)) {
                    throw new InvalidArgumentException('Whole-page candidate must name one canonical source page and producer entity row.');
                }
                // One fixed-size candidate per canonical page: the first fitting row wins.
                $reason = match (true) {
                    !is_string($id) || '' === $id || strlen($id) > 256 => 'invalid_entity_id',
                    !is_array($page) => 'missing_page',
                    !empty($page['synthetic']) => 'synthetic_page',
                    'page' !== ($page['post_type'] ?? null) => 'non_page_post_type',
                    $route !== $page['route']['path'] => 'route_mismatch',
                    isset($candidates[$source]) => 'duplicate_candidate',
                    default => null,
                };
                if (null !== $reason) {
                    if (null !== $findings) $findings[] = array(
                        'code' => self::OMITTED,
                        'severity' => 'warning',
                        'unit' => 'page',
                        'message' => 'Whole-page candidate does not fit its source page and was omitted.',
                        'source_path' => is_string($source) ? $source : null,
                        'entity_id' => is_string($id) ? $id : null,
                        'reason' => $reason,
                    );
                    continue;
                }
                $candidates[$source][] = array(
                    'schema' => 'blocks-engine/whole-page-candidate/v1',
                    'source_path' => $source,
                    'source_route' => $page['route']['path'],
                    'page_reconciliation_identity' => $page['reconciliation_identity'],
                    'declaration_reconciliation_identity' => $declaration['reconciliation_identity'],
                    'entity_id' => $id,
                );
            }
        }
        foreach ($pages as &$page) {
            if (!isset($candidates[$page['source_path']])) continue;
            $page['whole_page_candidates'] = $candidates[$page['source_path']];
        }
        unset($page);
        return $pages;
    }

    /**
     * The source page of a collection's first attached candidate, in entity order.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     */
    public static function first(string $collection, array $pages, array $declarations, array $records): ?string
    {
        $bySource = array_column($pages, 'whole_page_candidates', 'source_path');
        foreach ($declarations as $declaration) {
            if ('entity_collection' !== ($declaration['kind'] ?? null) || $collection !== ($declaration['type'] ?? null)) continue;
            foreach (self::entities($declaration, $records) as $entity) {
                if (!isset($entity['whole_page_candidate']) || !is_string($entity['source_path'] ?? null)) continue;
                $source = $entity['source_path'];
                $candidate = $bySource[$source][0] ?? null;
                if (null !== $candidate && $candidate['declaration_reconciliation_identity'] === $declaration['reconciliation_identity']
                    && $candidate['entity_id'] === ($entity['id'] ?? null) && $candidate['source_route'] === ($entity['source_route'] ?? null)) return $source;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $declaration @param array<int,array<string,mixed>> $records @return array<mixed> */
    private static function entities(array $declaration, array $records): array
    {
        $payload = $declaration['payload'] ?? array();
        $entities = RuntimeEntityManifest::SCHEMA === ($payload['schema'] ?? null)
            ? RuntimeEntityManifest::resolve($payload, $records) : ($payload['entities'] ?? array());
        return is_array($entities) ? $entities : array();
    }
}
