<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\EntityBindings;
use InvalidArgumentException;

/**
 * Bounded, content-addressed records for declaration entities.
 *
 * Every binding's anchor block is its own record, keyed by the SHA-256 of its
 * markup, and the binding names it by that hash (`search_block_anchor`). One
 * product in a dozen listings then carries a dozen hashes instead of a dozen
 * copies of each whole listing, and every member of one listing shares that
 * listing's single anchor record. resolve() restores `search_block_markup`, so
 * consumers only ever see whole entities.
 */
final class RuntimeEntityManifest
{
    public const SCHEMA = 'blocks-engine/runtime-entity-manifest/v1';
    private const ANCHOR = 'search_block_anchor';

    /** @param array<int,array<string,mixed>> $entities @return array{payload:array<string,mixed>,records:array<int,array<string,mixed>>} */
    public static function fromEntities(string $entitySchema, array $entities): array
    {
        $records = array(); $references = array();
        foreach ($entities as $entity) {
            if (!is_array($entity)) throw new InvalidArgumentException('Runtime entity manifest records must be objects.');
            [$entity, $anchors] = self::stored(RuntimeDeclarations::canonical($entity));
            $hash = RuntimeDeclarations::hash($entity);
            foreach (array_merge(array(array('content_hash' => $hash, 'entity' => $entity)), self::anchorRecords($anchors)) as $record) {
                if (strlen(RuntimeDeclarations::canonicalJson($record)) > RuntimeDeclarations::MAX_PAYLOAD_BYTES) throw new InvalidArgumentException('Runtime entity manifest record exceeds the 5 MiB payload limit.');
                $records[$record['content_hash']] = $record;
            }
            $references[] = array('content_hash' => $hash);
        }
        ksort($records, SORT_STRING);
        $payload = array('schema' => self::SCHEMA, 'entity_schema' => $entitySchema, 'entities' => $references);
        if (strlen(RuntimeDeclarations::canonicalJson($payload)) > RuntimeDeclarations::MAX_PAYLOAD_BYTES) throw new InvalidArgumentException('Runtime entity manifest references exceed the 5 MiB payload limit.');
        return array('payload' => $payload, 'records' => array_values($records));
    }

    /**
     * Fit one generated entity collection into the canonical declaration limits.
     *
     * An entity no declaration can carry is dropped with its bindings, so its
     * block stays static (`runtime_entity_dropped`). The rest is declared
     * inline, or as a manifest of content-addressed records when the inline
     * payload is over its limit. A manifest still over the per-declaration
     * limit drops the declaration (`runtime_declaration_dropped`). Limits over
     * the whole declaration set stay fail-closed.
     *
     * @param array<int,array<string,mixed>> $declarations Declarations already accepted.
     * @param array<int,array<string,mixed>> $entities
     * @return array{payload:array<string,mixed>|null,records:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>}
     */
    public static function declareCollection(array $declarations, string $type, string $schema, array $entities, string $sourcePath, ?string $dependencyCapability): array
    {
        $screened = self::screenEntities($entities, $schema, $sourcePath);
        $kept = $screened['entities'];
        $result = array('payload' => null, 'records' => array(), 'diagnostics' => $screened['diagnostics']);
        if (array() === $kept) return $result;

        $declarable = static function (array $payload, bool $aggregateFits) use ($declarations, $type, $sourcePath, $dependencyCapability): bool {
            $candidate = array_merge($declarations, array(array('kind' => 'entity_collection', 'type' => $type, 'source_path' => $sourcePath, 'payload' => $payload)));
            if (null !== $dependencyCapability) $candidate[] = array('kind' => 'dependency', 'capability' => $dependencyCapability, 'source_path' => $sourcePath, 'required_for' => array('entity_collection:' . $type));
            try {
                RuntimeDeclarations::normalizeList($candidate);
                return true;
            } catch (InvalidArgumentException $error) {
                if (str_contains($error->getMessage(), 'payload exceeds the byte limit')) return false;
                if (!$aggregateFits && str_contains($error->getMessage(), 'aggregate canonical byte limit')) return false;
                throw $error;
            }
        };
        $inline = array('schema' => $schema, 'entities' => $kept);
        if ($declarable($inline, false)) return array_merge($result, array('payload' => $inline));

        // Every kept entity fits one record, so only the reference list itself can
        // exceed the manifest payload limit here.
        try {
            $manifest = self::fromEntities($schema, $kept);
            if ($declarable($manifest['payload'], true)) return array_merge($result, array('payload' => $manifest['payload'], 'records' => $manifest['records']));
        } catch (InvalidArgumentException $error) {
            if (!str_contains($error->getMessage(), 'references exceed')) throw $error;
        }
        $result['diagnostics'][] = self::droppedDeclarationDiagnostic('entity_collection:' . $type, $sourcePath, 'runtime_declaration_manifest_exceeds_byte_limit', sprintf('even its record manifest exceeds the %d-byte runtime declaration payload limit', RuntimeDeclarations::MAX_PAYLOAD_BYTES), array('entity_count' => count($kept), 'limit_bytes' => RuntimeDeclarations::MAX_PAYLOAD_BYTES), $schema);
        return $result;
    }

    /**
     * Apply the same per-entity rule to generated and composition-grown entities.
     * @param array<int,array<string,mixed>> $entities
     * @return array{entities:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>}
     */
    public static function screenEntities(array $entities, string $schema, string $sourcePath): array
    {
        $kept = array();
        $diagnostics = array();
        foreach ($entities as $entity) {
            [$stored, $anchors] = is_array($entity) ? self::stored(self::planForm($entity)) : array($entity, array());
            $reason = RuntimeDeclarations::unrepresentableEntityReason($stored, $bytes);
            foreach (null === $reason ? self::anchorRecords($anchors) : array() as $record) {
                $anchorBytes = strlen(RuntimeDeclarations::canonicalJson($record));
                if ($anchorBytes > RuntimeDeclarations::MAX_PAYLOAD_BYTES) { $reason = 'byte_limit'; $bytes = $anchorBytes; break; }
            }
            if (null === $reason) $kept[] = $entity;
            else $diagnostics[] = self::droppedEntityDiagnostic($entity, $reason, $bytes, $schema, $sourcePath);
        }
        return array('entities' => $kept, 'diagnostics' => $diagnostics);
    }

    /**
     * @param array<string,mixed> $entity
     * @return array<string,mixed>
     */
    private static function droppedEntityDiagnostic(array $entity, string $reason, ?int $bytes, string $schema, string $declarationSourcePath): array
    {
        $binding = is_array($entity['bindings'][0] ?? null) ? $entity['bindings'][0] : array();
        $sourcePath = is_string($entity['source_path'] ?? null) ? $entity['source_path'] : (is_string($binding['source_path'] ?? null) ? $binding['source_path'] : $declarationSourcePath);
        $because = 'byte_limit' === $reason
            ? sprintf('its site-plan record is %d bytes, over the %d-byte runtime declaration payload limit', (int) $bytes, RuntimeDeclarations::MAX_PAYLOAD_BYTES)
            : 'it is nested deeper than a site plan can carry, or holds a value canonical JSON cannot represent';
        return array_filter(array(
            'code' => 'runtime_entity_dropped',
            'severity' => 'warning',
            'message' => mb_strcut('A generated runtime entity was dropped with its bindings, so its block stays static, because ' . $because . '.', 0, 256, 'UTF-8'),
            'source' => self::class,
            'unit' => 'item',
            'source_path' => mb_strcut($sourcePath, 0, 256, 'UTF-8'),
            'selector' => is_string($entity['selector'] ?? null) ? mb_strcut($entity['selector'], 0, 256, 'UTF-8') : null,
            'entity_schema' => $schema,
            'reason_code' => 'byte_limit' === $reason ? 'runtime_entity_exceeds_byte_limit' : 'runtime_entity_unsupported_value',
            'metrics' => 'byte_limit' === $reason ? array('bytes' => $bytes, 'limit_bytes' => RuntimeDeclarations::MAX_PAYLOAD_BYTES) : null,
        ), static fn (mixed $value): bool => null !== $value);
    }

    /**
     * The `runtime_declaration_dropped` finding: one declaration left out of the
     * plan, so the blocks it bound stay static. Collection budgeting here and
     * site-plan composition (RuntimeDeclarations::factor()) both report it.
     *
     * @param array<string,int> $metrics
     * @return array<string,mixed>
     */
    public static function droppedDeclarationDiagnostic(string $declarationKey, string $sourcePath, string $reasonCode, string $because, array $metrics, ?string $entitySchema = null, string $source = self::class): array
    {
        return array_filter(array(
            'code' => 'runtime_declaration_dropped',
            'severity' => 'warning',
            'message' => mb_strcut(sprintf('The runtime declaration %s was dropped with the declarations that depend on it and its bindings, so its blocks stay static, because %s.', $declarationKey, $because), 0, 256, 'UTF-8'),
            'source' => $source,
            'unit' => 'declaration',
            'source_path' => mb_strcut($sourcePath, 0, 256, 'UTF-8'),
            'declaration_key' => $declarationKey,
            'entity_schema' => $entitySchema,
            'reason_code' => $reasonCode,
            'metrics' => $metrics,
        ), static fn (mixed $value): bool => null !== $value);
    }

    /**
     * The entity as a site plan carries it: each binding also keeps its source
     * anchor, which repeats the binding's block markup.
     *
     * @param array<string,mixed> $entity
     * @return array<string,mixed>
     */
    private static function planForm(array $entity): array
    {
        if (!is_array($entity['bindings'] ?? null)) return $entity;
        foreach ($entity['bindings'] as &$binding) if (is_array($binding) && !is_array($binding['projected_anchor'] ?? null)) $binding['projected_anchor'] = EntityBindings::projectedAnchor($binding);
        unset($binding);
        return $entity;
    }

    /**
     * The entity as its record stores it, and the anchor blocks it names.
     *
     * @param array<string,mixed> $entity
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private static function stored(array $entity): array
    {
        $anchors = array();
        if (!is_array($entity['bindings'] ?? null)) return array($entity, $anchors);
        foreach ($entity['bindings'] as &$binding) {
            if (!is_array($binding) || !is_string($binding['search_block_markup'] ?? null)) continue;
            $hash = hash('sha256', $binding['search_block_markup']);
            $anchors[$hash] = $binding['search_block_markup'];
            unset($binding['search_block_markup']);
            $binding[self::ANCHOR] = $hash;
            ksort($binding, SORT_STRING);
        }
        unset($binding);
        return array($entity, $anchors);
    }

    /** @param array<string,string> $anchors @return list<array{content_hash:string,anchor:string}> */
    private static function anchorRecords(array $anchors): array
    {
        $records = array();
        foreach ($anchors as $hash => $markup) $records[] = array('content_hash' => (string) $hash, 'anchor' => $markup);
        return $records;
    }

    /**
     * The whole entity a record stores, each binding's anchor block restored.
     *
     * @param array<string,mixed> $entity @param array<string,string> $anchors
     * @return array<string,mixed>
     */
    private static function restored(array $entity, array $anchors): array
    {
        if (!is_array($entity['bindings'] ?? null)) return $entity;
        foreach ($entity['bindings'] as &$binding) {
            if (!is_array($binding) || !array_key_exists(self::ANCHOR, $binding)) continue;
            $hash = $binding[self::ANCHOR];
            if (!is_string($hash) || !isset($anchors[$hash])) throw new InvalidArgumentException('Runtime entity manifest references an undeclared anchor record.');
            unset($binding[self::ANCHOR]);
            $binding['search_block_markup'] = $anchors[$hash];
            ksort($binding, SORT_STRING);
        }
        unset($binding);
        return $entity;
    }

    /**
     * The verified record set, ordered by hash. Every hash is checked against
     * its content, so records repeating a hash are one record: collections
     * sharing an anchor block each carry it, and their records combine.
     *
     * @param array<int,mixed> $records @return array<int,array<string,mixed>>
     */
    public static function normalizeRecords(array $records): array
    {
        $normalized = array();
        foreach ($records as $record) {
            $anchor = is_array($record) && array('content_hash', 'anchor') === array_keys($record);
            if (!is_array($record) || (!$anchor && array('content_hash', 'entity') !== array_keys($record)) || !is_string($record['content_hash'] ?? null) || !preg_match('/^[a-f0-9]{64}$/', $record['content_hash']) || ($anchor ? !is_string($record['anchor']) || !self::verifiedAnchor($record['content_hash'], $record['anchor']) : !is_array($record['entity'] ?? null))) throw new InvalidArgumentException('Runtime entity manifest record is invalid or exceeds the 5 MiB payload limit.');
            $hash = $record['content_hash'];
            $normalized[$hash] = $anchor ? $record : array('content_hash' => $hash, 'entity' => self::verifiedEntity($hash, $record));
        }
        ksort($normalized, SORT_STRING);
        return array_values($normalized);
    }

    /**
     * Records already proven to match their content hash and payload limit,
     * keyed by that hash, beside their canonical form.
     *
     * One composition resolves the same manifest records many times (shell
     * extraction, binding projection, navigation, whole-page candidates), and a
     * record can carry megabytes of block markup. An entity identical (`===`)
     * to one already verified under the same hash serializes to the same bytes,
     * so it needs neither re-hashing nor re-encoding. Identical arrays usually
     * share storage, which makes the comparison constant-time.
     *
     * @var array<string,array{0:array<string,mixed>,1:array<string,mixed>}>
     */
    private static array $verifiedRecords = array();
    private const VERIFIED_RECORD_CACHE_LIMIT = 1024;

    /** @param array{content_hash:string,entity:array<string,mixed>} $record @return array<string,mixed> */
    private static function verifiedEntity(string $hash, array $record): array
    {
        $verified = self::$verifiedRecords[$hash] ?? null;
        if (null !== $verified && $verified[0] === $record['entity']) return $verified[1];
        if ($hash !== RuntimeDeclarations::hash($record['entity']) || strlen(RuntimeDeclarations::canonicalJson($record)) > RuntimeDeclarations::MAX_PAYLOAD_BYTES) throw new InvalidArgumentException('Runtime entity manifest record is invalid or exceeds the 5 MiB payload limit.');
        $canonical = RuntimeDeclarations::canonical($record['entity']);
        if (count(self::$verifiedRecords) >= self::VERIFIED_RECORD_CACHE_LIMIT) unset(self::$verifiedRecords[array_key_first(self::$verifiedRecords)]);
        self::$verifiedRecords[$hash] = array($record['entity'], $canonical);
        return $canonical;
    }

    /** Whether one anchor record's hash and size hold, remembering the verified bytes. */
    private static function verifiedAnchor(string $hash, string $markup): bool
    {
        $verified = self::$verifiedRecords[$hash] ?? null;
        if (null !== $verified && $verified[0] === $markup) return true;
        if ($hash !== hash('sha256', $markup) || strlen(RuntimeDeclarations::canonicalJson(array('content_hash' => $hash, 'anchor' => $markup))) > RuntimeDeclarations::MAX_PAYLOAD_BYTES) return false;
        if (count(self::$verifiedRecords) >= self::VERIFIED_RECORD_CACHE_LIMIT) unset(self::$verifiedRecords[array_key_first(self::$verifiedRecords)]);
        self::$verifiedRecords[$hash] = array($markup, $markup);
        return true;
    }

    /**
     * Entity records still referenced once factoring dropped declarations.
     * Records only a dropped manifest referenced leave the plan with it, and
     * so do anchor records only their entities named.
     *
     * @param array<int,array<string,mixed>> $declarations @param array<int,array<string,mixed>> $records
     * @return array<int,array<string,mixed>>
     */
    public static function referencedRecords(array $declarations, array $records): array
    {
        $referenced = array();
        foreach ($declarations as $declaration) if (self::SCHEMA === ($declaration['payload']['schema'] ?? null)) foreach ($declaration['payload']['entities'] ?? array() as $reference) if (is_string($reference['content_hash'] ?? null)) $referenced[$reference['content_hash']] = true;
        foreach ($records as $record) if (is_array($record) && is_array($record['entity'] ?? null) && isset($referenced[$record['content_hash'] ?? '']) && is_array($record['entity']['bindings'] ?? null)) foreach ($record['entity']['bindings'] as $binding) if (is_string($binding[self::ANCHOR] ?? null)) $referenced[$binding[self::ANCHOR]] = true;
        return array_values(array_filter($records, static fn (mixed $record): bool => is_array($record) && isset($referenced[$record['content_hash'] ?? ''])));
    }

    /** @param array<string,mixed> $payload @param array<int,mixed> $records @return array<int,array<string,mixed>> */
    public static function resolve(array $payload, array $records): array
    {
        if (array('entities', 'entity_schema', 'schema') !== array_keys($payload) || self::SCHEMA !== ($payload['schema'] ?? null) || !is_string($payload['entity_schema'] ?? null) || !is_array($payload['entities'] ?? null) || !array_is_list($payload['entities'])) throw new InvalidArgumentException('Runtime entity manifest payload is invalid.');
        $byHash = array(); $anchors = array();
        foreach (self::normalizeRecords($records) as $record) {
            if (isset($record['anchor'])) $anchors[$record['content_hash']] = $record['anchor'];
            else $byHash[$record['content_hash']] = $record['entity'];
        }
        $entities = array();
        foreach ($payload['entities'] as $reference) {
            $hash = is_array($reference) ? ($reference['content_hash'] ?? null) : null;
            if (!is_array($reference) || array('content_hash') !== array_keys($reference) || !is_string($hash) || !isset($byHash[$hash])) throw new InvalidArgumentException('Runtime entity manifest references an undeclared record.');
            $entities[] = self::restored($byHash[$hash], $anchors);
        }
        return $entities;
    }

    /**
     * Project inline and manifest entities together, retaining their storage form.
     * The callback retains declaration identities and returns unnormalized payloads:
     * expanded manifests may exceed the inline declaration byte budget.
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     * @param callable(array):array $project
     * @return array{declarations:array<int,array<string,mixed>>,records:array<int,array<string,mixed>>}
     */
    public static function project(array $declarations, array $records, callable $project): array
    {
        $records = self::normalizeRecords($records);
        $manifests = array();
        foreach ($declarations as &$declaration) {
            if (self::SCHEMA !== ($declaration['payload']['schema'] ?? null)) continue;
            $schema = $declaration['payload']['entity_schema'];
            $manifests[$declaration['reconciliation_identity']] = $schema;
            $declaration['payload'] = array('schema' => $schema, 'entities' => self::resolve($declaration['payload'], $records));
        }
        unset($declaration);
        $declarations = $project($declarations);
        $projectedRecords = array();
        foreach ($declarations as &$declaration) {
            $schema = $manifests[$declaration['reconciliation_identity']] ?? null;
            if (null === $schema) continue;
            $manifest = self::fromEntities($schema, $declaration['payload']['entities']);
            $declaration['payload'] = $manifest['payload'];
            foreach ($manifest['records'] as $record) $projectedRecords[$record['content_hash']] = $record;
        }
        unset($declaration);
        foreach ($declarations as &$declaration) unset($declaration['payload_hash'], $declaration['content_hash']);
        unset($declaration);
        // Projection is composition: canonical bindings can grow an inline payload
        // past its limit, which site-plan factoring then shards or drops.
        return array('declarations' => RuntimeDeclarations::normalizeForComposition($declarations), 'records' => self::normalizeRecords(array_values($projectedRecords)));
    }
}
