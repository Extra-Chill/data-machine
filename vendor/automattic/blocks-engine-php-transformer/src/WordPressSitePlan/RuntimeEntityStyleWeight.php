<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;

/**
 * The CSS a runtime entity's provider adds to the routes that render it.
 *
 * A form or product control is rendered by a plugin, so its source styles
 * travel in the entity (`layout_graph`, `presentation_graph`) and the
 * importer writes them as a stylesheet of its own, after the site plan. That
 * sheet is no plan asset, yet visitors load it: a route's CSS weight has to
 * count it before it is written.
 */
final class RuntimeEntityStyleWeight
{
    private const GRAPHS = array('layout_graph', 'presentation_graph');
    /**
     * Selector bytes per styled node. A provider rule names the entity's
     * scope and the node's own hook, about 70 bytes when each is spelled once.
     */
    private const SELECTOR_BYTES = 70;

    /**
     * Estimated provider CSS bytes per document. An entity bound outside the
     * documents (in a template part, say) can render on every one of them.
     *
     * @param list<array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     * @param list<string> $documents Document source paths.
     * @return array<string,int>
     */
    public static function byDocument(array $declarations, array $records, array $documents): array
    {
        $weights = array_fill_keys($documents, 0);
        foreach ($declarations as $declaration) {
            $payload = $declaration['payload'] ?? null;
            if (!is_array($payload)) continue;
            $entities = RuntimeEntityManifest::SCHEMA === ($payload['schema'] ?? null) ? RuntimeEntityManifest::resolve($payload, $records) : ($payload['entities'] ?? array());
            foreach (is_array($entities) ? $entities : array() as $entity) {
                if (!is_array($entity) || !is_array($entity['bindings'] ?? null) || array() === $entity['bindings']) continue;
                $bytes = 0;
                foreach (self::GRAPHS as $graph) $bytes += self::graphBytes($entity[$graph] ?? null);
                if (0 === $bytes) continue;
                $sources = array_unique(array_map(static fn(mixed $binding): string => is_array($binding) ? (string) ($binding['source_path'] ?? '') : '', $entity['bindings']));
                $shared = array() !== array_filter($sources, static fn(string $source): bool => !isset($weights[$source]));
                foreach ($shared ? $documents : $sources as $source) $weights[$source] += $bytes;
            }
        }
        return $weights;
    }

    /** Each `styles` or `layout` map in the graph is one rule: its declarations and a selector. */
    private static function graphBytes(mixed $graph): int
    {
        if (!is_array($graph)) return 0;
        $bytes = 0;
        foreach ($graph as $key => $value) {
            if (!is_array($value)) continue;
            if (in_array($key, array('styles', 'layout'), true) && array() !== $value) {
                $bytes += self::SELECTOR_BYTES;
                foreach ($value as $property => $declared) if (is_scalar($declared)) $bytes += strlen($property . ':' . $declared . ';');
            }
            $bytes += self::graphBytes($value);
        }
        return $bytes;
    }
}
