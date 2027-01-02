<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormStepTrackDetector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;
use InvalidArgumentException;
use JsonException;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_object;
use function is_string;
use function strlen;

/** Validates caller-declared, destination-independent runtime requirements. */
final class RuntimeDeclarations
{
    private const MAX_DECLARATIONS = 100;
    public const MAX_PROVENANCE_BYTES = ArtifactNormalizer::DEFAULT_MAX_FILE_BYTES;
    public const MAX_PROVENANCE_KEYS = ArtifactNormalizer::DEFAULT_MAX_FILES;
    public const MAX_PROVENANCE_SCALAR_BYTES = ArtifactNormalizer::DEFAULT_MAX_FILE_BYTES;
    public const MAX_PROVENANCE_DEPTH = 32;
    // Declarations are metadata, so keep their aggregate below one artifact file.
    public const MAX_TOTAL_DECLARATION_BYTES = ArtifactNormalizer::DEFAULT_MAX_FILE_BYTES;
    public const MAX_PAYLOAD_BYTES = self::MAX_TOTAL_DECLARATION_BYTES;
    private const MAX_CANONICAL_DEPTH = self::MAX_PROVENANCE_DEPTH + 1;
    private const HASH_BUFFER_BYTES = 1048576;
    private const HASH_NATIVE_NODES = 256;
    private const HASH_NATIVE_BYTES = 65536;
    // A site plan carries an entity at plan.runtime_declarations[i].payload.entities[j],
    // and its identity hash walks the whole plan within MAX_CANONICAL_DEPTH.
    public const PLAN_ENTITY_DEPTH = 5;
    public const RECORD_MANIFEST_SCHEMA = 'blocks-engine/runtime-record-references/v1';
    public const RECORD_SCHEMA = 'blocks-engine/runtime-record/v1';

    /** @param array<string,mixed> $artifact @return array<int,array<string,mixed>> */
    public static function normalize(array $artifact): array
    {
        $topLevel = $artifact['runtime_declarations'] ?? null;
        $metadata = is_array($artifact['metadata'] ?? null) ? ($artifact['metadata']['runtime_declarations'] ?? null) : null;
        if (null !== $topLevel && null !== $metadata) throw new InvalidArgumentException('Runtime declarations must be provided in exactly one canonical artifact location.');
        $raw = $topLevel ?? $metadata;
        if (null === $raw) return array();
        return self::normalizeList($raw);
    }

    /**
     * Composition and resolved site-plan projections pass `$enforceByteLimits = false`:
     * composition is still editing declarations before site-plan factoring applies
     * the limits; resolved projections can grow beyond the already-validated canonical plan.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function normalizeList(mixed $raw, bool $enforceByteLimits = true, bool $resolved = false): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::MAX_DECLARATIONS) throw new InvalidArgumentException('Runtime declarations must be a bounded ordered collection.');

        $declarations = array();
        $keys = array();
        $identities = array();
        $totalBytes = 0;
        foreach ($raw as $index => $declaration) {
            if (!is_array($declaration)) throw new InvalidArgumentException("Runtime declaration {$index} must be an object.");
            $kind = $declaration['kind'] ?? null;
            $type = $declaration['type'] ?? null;
            $capability = $declaration['capability'] ?? null;
            $sourcePath = $declaration['source_path'] ?? null;
            if (!is_string($kind) || !preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $kind) || (!is_string($type) && !is_string($capability)) || (is_string($type) && is_string($capability)) || !is_string($sourcePath) || '' === ArtifactPath::safeRelativePath($sourcePath) || ArtifactPath::safeRelativePath($sourcePath) !== $sourcePath) throw new InvalidArgumentException("Runtime declaration {$index} has an unsafe or contradictory identity.");
            $name = is_string($type) ? $type : $capability;
            if (!preg_match('/^[a-z][a-z0-9_-]{0,127}$/', $name)) throw new InvalidArgumentException("Runtime declaration {$index} has an unsupported type or capability.");
            $key = $kind . ':' . $name;
            $identity = hash('sha256', "wordpress-site-plan/runtime-declaration/v1\n{$sourcePath}\n{$key}");
            if (isset($keys[$key]) || isset($identities[$identity])) throw new InvalidArgumentException("Runtime declaration {$index} has a duplicate reconciliation identity.");
            if (isset($declaration['reconciliation_identity']) && $declaration['reconciliation_identity'] !== $identity) throw new InvalidArgumentException("Runtime declaration {$index} reconciliation_identity must derive from its source path and kind.");

            $normalized = array('kind' => $kind, is_string($type) ? 'type' : 'capability' => $name, 'source_path' => $sourcePath, 'reconciliation_identity' => $identity);
            if (isset($declaration['provenance'])) {
                if (!is_array($declaration['provenance']) || (isset($declaration['provenance']['source_path']) && (!is_string($declaration['provenance']['source_path']) || $declaration['provenance']['source_path'] !== $sourcePath))) throw new InvalidArgumentException("Runtime declaration {$index} provenance must retain its safe source path.");
                $normalized['provenance'] = self::canonicalProvenance($declaration['provenance'], $index);
            }
            if (isset($declaration['payload'])) {
                if (!is_array($declaration['payload']) || !is_string($declaration['payload']['schema'] ?? null) || '' === trim($declaration['payload']['schema']) || trim($declaration['payload']['schema']) !== $declaration['payload']['schema'] || strlen($declaration['payload']['schema']) > 255) throw new InvalidArgumentException("Runtime declaration {$index} payload requires a bounded nonblank schema.");
                $payload = self::canonical($declaration['payload']);
                try { $encoded = self::canonicalJson($payload); } catch (InvalidArgumentException) { throw new InvalidArgumentException("Runtime declaration {$index} payload is not serializable."); }
                if ($enforceByteLimits && strlen($encoded) > self::MAX_PAYLOAD_BYTES) throw new InvalidArgumentException("Runtime declaration {$index} payload exceeds the byte limit.");
                $normalized['payload'] = $payload;
                $manifest = RuntimeEntityManifest::SCHEMA === ($payload['schema'] ?? null);
                if ($manifest && (!is_string($payload['entity_schema'] ?? null) || !is_array($payload['entities'] ?? null) || !array_is_list($payload['entities']))) throw new InvalidArgumentException("Runtime declaration {$index} entity manifest is invalid.");
                if ('entity_collection' === $kind && 'forms' === $name && 'generic/forms/v1' === ($payload['schema'] ?? null)) foreach ($payload['entities'] ?? array() as $entity) if (is_array($entity) && isset($entity['layout_graph'])) { if (!is_array($entity['layout_graph'])) throw new InvalidArgumentException("Runtime declaration {$index} form layout graph must be an object."); FormLayoutGraphBuilder::assertValid($entity['layout_graph']); }
                if ('entity_collection' === $kind && 'forms' === $name && 'generic/forms/v1' === ($payload['schema'] ?? null)) foreach ($payload['entities'] ?? array() as $entity) if (is_array($entity) && isset($entity['presentation_graph'])) { if (!is_array($entity['presentation_graph'])) throw new InvalidArgumentException("Runtime declaration {$index} form presentation graph must be an object."); FormPresentationGraphBuilder::assertValid($entity['presentation_graph']); }
                if ('entity_collection' === $kind && 'forms' === $name && 'generic/forms/v1' === ($payload['schema'] ?? null)) foreach ($payload['entities'] ?? array() as $entity) if (is_array($entity) && isset($entity['steps'])) { if (!is_array($entity['steps']) || !is_array($entity['layout_graph'] ?? null)) throw new InvalidArgumentException("Runtime declaration {$index} form steps require an object and their layout graph."); FormStepTrackDetector::assertValid($entity['steps'], $entity['layout_graph']); }
                if ('entity_collection' === $kind && 'external_metrics' === $name && 'generic/external-metric/v1' === ($payload['schema'] ?? null)) self::assertExternalMetricPayload($payload, $index, $resolved);
            }
            if (ThemePreferenceOwnership::DECLARATION_KIND === $kind && ThemePreferenceOwnership::DECLARATION_TYPE === $name) {
                $normalized['payload'] = ThemePreferenceOwnership::normalizePayload($normalized['payload'] ?? null, $sourcePath);
            }
            if ('entity_collection' === $kind && !isset($normalized['type'])) throw new InvalidArgumentException("Runtime declaration {$index} entity collections require a typed entities payload.");
            if ('entity_collection' === $kind && !isset($normalized['payload']['entities']) && self::RECORD_MANIFEST_SCHEMA !== ($normalized['payload']['schema'] ?? null)) throw new InvalidArgumentException("Runtime declaration {$index} entity collections require a typed entities payload.");
            if ('entity_collection' === $kind && isset($normalized['payload']['entities']) && !array_is_list($normalized['payload']['entities'])) throw new InvalidArgumentException("Runtime declaration {$index} entity collections require a typed entities payload.");
            if (self::RECORD_MANIFEST_SCHEMA === ($normalized['payload']['schema'] ?? null)) self::assertRecordManifest($normalized['payload'], $index);
            if (isset($declaration['required_for'])) {
                if (!is_array($declaration['required_for']) || !array_is_list($declaration['required_for']) || array_filter($declaration['required_for'], static fn(mixed $value): bool => !is_string($value) || '' === $value)) throw new InvalidArgumentException("Runtime declaration {$index} required_for must be a list of declaration keys.");
                if (count($declaration['required_for']) !== count(array_unique($declaration['required_for']))) throw new InvalidArgumentException("Runtime declaration {$index} required_for must not contain duplicates.");
                $normalized['required_for'] = array_values($declaration['required_for']);
                sort($normalized['required_for'], SORT_STRING);
            }
            if ('asset_publication' === $kind) {
                $normalized = array_merge($normalized, self::assetPublication($declaration, $index));
            }
            $totalBytes += strlen(self::canonicalJson($normalized));
            if ($enforceByteLimits && $totalBytes > self::MAX_TOTAL_DECLARATION_BYTES) throw new InvalidArgumentException("Runtime declarations exceed the aggregate canonical byte limit of " . self::MAX_TOTAL_DECLARATION_BYTES . " at declaration {$index}.");
            $normalized['payload_hash'] = self::hash($normalized['payload'] ?? null);
            $mutable = $normalized;
            unset($mutable['reconciliation_identity'], $mutable['payload_hash']);
            $normalized['content_hash'] = self::hash($mutable);
            $declarations[] = $normalized;
            $keys[$key] = $identity;
            $identities[$identity] = true;
        }
        foreach ($declarations as $index => $declaration) foreach ($declaration['required_for'] ?? array() as $required) if (!isset($keys[$required])) throw new InvalidArgumentException("Runtime declaration {$index} required_for references unresolved declaration {$required}.");
        usort($declarations, static fn(array $left, array $right): int => strcmp($left['reconciliation_identity'], $right['reconciliation_identity']));
        return $declarations;
    }

    /** @param array<string,mixed> $declaration @return array<string,mixed> */
    private static function assetPublication(array $declaration, int $index): array
    {
        if ('asset' !== ($declaration['type'] ?? null) || !is_array($declaration['destination'] ?? null) || !is_string($declaration['destination']['capability'] ?? null) || !preg_match('/^[a-z][a-z0-9_-]{0,127}$/', $declaration['destination']['capability']) || !is_bool($declaration['destination']['required'] ?? null) || !is_string($declaration['source_role'] ?? null) || !preg_match('/^[a-z][a-z0-9_-]{0,127}$/', $declaration['source_role']) || !is_string($declaration['mime_type'] ?? null) || !preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $declaration['mime_type']) || !self::isHash($declaration['source_hash'] ?? null) || !self::isHash($declaration['expected_content_hash'] ?? null) || !is_array($declaration['provenance'] ?? null) || ($declaration['provenance']['source_path'] ?? null) !== ($declaration['source_path'] ?? null) || !is_array($declaration['sanitization'] ?? null) || !is_string($declaration['sanitization']['schema'] ?? null) || !self::isHash($declaration['sanitization']['input_hash'] ?? null) || $declaration['sanitization']['input_hash'] !== $declaration['source_hash']) throw new InvalidArgumentException("Runtime declaration {$index} asset publication lacks explicit source, destination, or sanitization proof.");
        if (!is_array($declaration['reference_targets'] ?? null) || !array_is_list($declaration['reference_targets']) || count($declaration['reference_targets']) > self::MAX_DECLARATIONS) throw new InvalidArgumentException("Runtime declaration {$index} asset publication reference targets must be bounded.");
        $targets = array(); $seen = array();
        foreach ($declaration['reference_targets'] as $target) {
            if (!is_array($target) || !is_string($target['target_path'] ?? null) || '' === ArtifactPath::safeRelativePath($target['target_path']) || ArtifactPath::safeRelativePath($target['target_path']) !== $target['target_path'] || !self::isHash($target['write_reconciliation_identity'] ?? null) || !preg_match('/^asset-[a-f0-9]{16}$/', $target['token'] ?? '') || !is_int($target['count'] ?? null) || $target['count'] < 1 || $target['count'] > self::MAX_DECLARATIONS || 'css_url' !== ($target['context'] ?? null)) throw new InvalidArgumentException("Runtime declaration {$index} asset publication has an invalid reference target.");
            $key = strtolower($target['target_path']) . ':' . $target['token'] . ':' . $target['context']; if (isset($seen[$key])) throw new InvalidArgumentException("Runtime declaration {$index} asset publication has a duplicate reference target.");
            $seen[$key] = true; $targets[] = array('target_path' => $target['target_path'], 'write_reconciliation_identity' => $target['write_reconciliation_identity'], 'token' => $target['token'], 'count' => $target['count'], 'context' => $target['context']);
        }
        sort($targets, SORT_STRING);
        $normalized = array('destination' => array('capability' => $declaration['destination']['capability'], 'required' => $declaration['destination']['required']), 'source_role' => $declaration['source_role'], 'mime_type' => strtolower($declaration['mime_type']), 'source_hash' => $declaration['source_hash'], 'expected_content_hash' => $declaration['expected_content_hash'], 'sanitization' => array('schema' => $declaration['sanitization']['schema'], 'input_hash' => $declaration['sanitization']['input_hash']), 'reference_targets' => $targets);
        if (isset($declaration['transformation'])) $normalized['transformation'] = self::assetTransformation($declaration['transformation'], $index);
        return $normalized;
    }

    /** @return array<string,mixed> */
    private static function assetTransformation(mixed $transformation, int $index): array
    {
        if (!is_array($transformation) || 'svg_font_enrichment' !== ($transformation['kind'] ?? null) || !self::isHash($transformation['input_hash'] ?? null) || !self::isHash($transformation['expected_content_hash'] ?? null)) throw new InvalidArgumentException("Runtime declaration {$index} asset transformation is invalid.");
        $paths = array();
        foreach (array('css_source_paths', 'font_source_paths') as $field) {
            if (!is_array($transformation[$field] ?? null) || !array_is_list($transformation[$field]) || count($transformation[$field]) > self::MAX_DECLARATIONS) throw new InvalidArgumentException("Runtime declaration {$index} asset transformation inputs must be bounded lists.");
            $seen = array(); $values = array(); foreach ($transformation[$field] as $path) { if (!is_string($path) || '' === ArtifactPath::safeRelativePath($path) || ArtifactPath::safeRelativePath($path) !== $path || isset($seen[strtolower($path)])) throw new InvalidArgumentException("Runtime declaration {$index} asset transformation has an unsafe input path."); $seen[strtolower($path)] = true; $values[] = $path; } sort($values, SORT_STRING); $paths[$field] = $values;
        }
        if (array_key_exists('font_faces', $transformation) || array() === $paths['css_source_paths'] || array() === $paths['font_source_paths']) throw new InvalidArgumentException("Runtime declaration {$index} asset transformation requires declared local CSS and font inputs.");
        return array_merge(array('kind' => 'svg_font_enrichment', 'input_hash' => $transformation['input_hash'], 'expected_content_hash' => $transformation['expected_content_hash']), $paths);
    }

    private static function isHash(mixed $value): bool { return is_string($value) && 1 === preg_match('/^[a-f0-9]{64}$/', $value); }

    /** @param array<string,mixed> $payload */
    private static function assertExternalMetricPayload(array $payload, int $index, bool $resolved): void
    {
        $entities = $payload['entities'] ?? null;
        if (!is_array($entities) || !array_is_list($entities) || array() === $entities || count($entities) > self::MAX_DECLARATIONS) throw new InvalidArgumentException("Runtime declaration {$index} external metrics require a bounded non-empty entity list.");
        $seen = array();
        foreach ($entities as $entity) {
            if (!is_array($entity) || !is_string($entity['id'] ?? null) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$/', $entity['id']) || isset($seen[$entity['id']])) throw new InvalidArgumentException("Runtime declaration {$index} external metric entity identity is invalid or duplicated.");
            $seen[$entity['id']] = true;
            if (array_key_exists('provider', $entity)) throw new InvalidArgumentException("Runtime declaration {$index} uses the retired provider-specific external metric shape.");
            $source = self::assertExternalMetricSource($entity['source'] ?? null, $index);
            $metric = $entity['metric'] ?? null; $aggregation = $entity['aggregation'] ?? null;
            if (!is_string($metric) || !preg_match('/^[A-Za-z][A-Za-z0-9._-]{0,127}$/', $metric) || !in_array($aggregation, array('identity', 'sum', 'success_count'), true)) throw new InvalidArgumentException("Runtime declaration {$index} external metric name or aggregation is invalid.");
            $extraction = $entity['extraction'] ?? null;
            if ('success_count' === $aggregation) {
                if (array_key_exists('extraction', $entity)) self::assertExternalMetricExtraction($extraction, $index);
            } else self::assertExternalMetricExtraction($extraction, $index);
            if ('identity' === $aggregation && 1 !== count($source['resources'])) throw new InvalidArgumentException("Runtime declaration {$index} identity aggregation requires exactly one resource.");
            if ('sum' === $aggregation && 'nonnegative_integer' !== ($extraction['value_type'] ?? null)) throw new InvalidArgumentException("Runtime declaration {$index} sum aggregation requires nonnegative integer extraction.");
            $valueType = 'success_count' === $aggregation ? 'nonnegative_integer' : $extraction['value_type'];
            $format = $entity['format'] ?? null;
            if (!is_array($format) || array() !== array_diff(array_keys($format), array('locale', 'grouping', 'prefix', 'suffix', 'decimals')) || 5 !== count($format) || !is_string($format['locale'] ?? null) || !preg_match('/^[a-zA-Z]{2,3}(?:[-_][a-zA-Z0-9]{2,8})*$/', $format['locale']) || !is_bool($format['grouping'] ?? null) || !is_string($format['prefix'] ?? null) || strlen($format['prefix']) > 16 || preg_match('/[<>\x00-\x1f\x7f]/', $format['prefix']) || !is_string($format['suffix'] ?? null) || strlen($format['suffix']) > 16 || preg_match('/[<>\x00-\x1f\x7f]/', $format['suffix']) || !is_int($format['decimals'] ?? null) || $format['decimals'] < 0 || $format['decimals'] > 4) throw new InvalidArgumentException("Runtime declaration {$index} external metric formatting is invalid.");
            if ('string' === $valueType && (true === $format['grouping'] || 0 !== $format['decimals'] || '' !== $format['suffix'])) throw new InvalidArgumentException("Runtime declaration {$index} string metric formatting must not group, add decimals, or append a suffix.");
            $provenance = $entity['provenance'] ?? null;
            if (!is_array($provenance) || !in_array($provenance['kind'] ?? null, array('source_corroboration', 'operator_mapping'), true)) throw new InvalidArgumentException("Runtime declaration {$index} external metric requires explicit source provenance.");
            if ('source_corroboration' === $provenance['kind']) {
                if (!is_string($provenance['repository'] ?? null) || !preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $provenance['repository']) || !is_string($provenance['revision'] ?? null) || !preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/', $provenance['revision']) || !is_string($provenance['source_path'] ?? null) || !preg_match('#^[A-Za-z0-9_./-]{1,255}$#', $provenance['source_path'])) throw new InvalidArgumentException("Runtime declaration {$index} external metric source corroboration is incomplete.");
            } elseif (!is_string($provenance['author'] ?? null) || '' === trim($provenance['author']) || strlen($provenance['author']) > 255 || !is_string($provenance['source_relationship'] ?? null) || '' === trim($provenance['source_relationship']) || strlen($provenance['source_relationship']) > 1000) throw new InvalidArgumentException("Runtime declaration {$index} external metric operator mapping is incomplete.");
            if (!is_array($entity['fallback'] ?? null) || !is_string($entity['fallback']['text'] ?? null) || strlen($entity['fallback']['text']) > 4096 || !self::isHash($entity['fallback']['hash'] ?? null) || hash('sha256', $entity['fallback']['text']) !== $entity['fallback']['hash']) throw new InvalidArgumentException("Runtime declaration {$index} external metric captured fallback is invalid.");
            $bindings = $entity['bindings'] ?? null;
            // The approved canonical metric had an anchor; only resolution can omit it.
            if ($resolved && array() === $bindings) continue;
            if (!is_array($bindings) || !array_is_list($bindings) || 1 !== count($bindings)) throw new InvalidArgumentException("Runtime declaration {$index} external metric requires one native text-leaf binding.");
            $binding = $bindings[0];
            if (!is_array($binding)) throw new InvalidArgumentException("Runtime declaration {$index} external metric native text-leaf binding is invalid.");
            $bindingPath = $binding['source_path'] ?? null;
            if ('generic/block-binding/v1' !== ($binding['schema'] ?? null) || !in_array($binding['role'] ?? null, array('paragraph', 'heading'), true) || !is_string($bindingPath) || '' === ArtifactPath::safeRelativePath($bindingPath) || ArtifactPath::safeRelativePath($bindingPath) !== $bindingPath || !is_string($binding['search_block_markup'] ?? null) || '' === $binding['search_block_markup'] || !is_int($binding['occurrence'] ?? null) || $binding['occurrence'] < 1 || !is_array($binding['leaf'] ?? null) || !in_array($binding['leaf']['block'] ?? null, array('core/paragraph', 'core/heading'), true) || !in_array($binding['leaf']['attribute'] ?? null, array('content'), true) || (($binding['role'] === 'paragraph') !== ($binding['leaf']['block'] === 'core/paragraph'))) throw new InvalidArgumentException("Runtime declaration {$index} external metric native text-leaf binding is invalid.");
            self::assertExternalMetricLeafAnchor($binding['search_block_markup'], $binding['leaf']['block'], $entity['fallback']['text'], $index);
        }
    }

    /** @return array<string,mixed> */
    private static function assertExternalMetricSource(mixed $source, int $index): array
    {
        $sourceKeys = array('schema', 'id', 'intent', 'request', 'resource_variables', 'resources', 'freshness');
        if (!is_array($source) || count($source) !== count($sourceKeys) || array() !== array_diff(array_keys($source), $sourceKeys) || 'generic/external-metric-source/v1' !== ($source['schema'] ?? null) || !is_string($source['id'] ?? null) || !preg_match('/^[a-z][a-z0-9._-]{0,127}$/', $source['id']) || 'external_public_json' !== ($source['intent'] ?? null)) throw new InvalidArgumentException("Runtime declaration {$index} external metric source identity or intent is invalid.");
        $request = $source['request'] ?? null;
        $requestKeys = array('method', 'url_template', 'query', 'query_variables', 'headers', 'response_media_type', 'max_response_bytes', 'timeout_seconds');
        if (!is_array($request) || count($request) !== count($requestKeys) || array() !== array_diff(array_keys($request), $requestKeys) || 'GET' !== ($request['method'] ?? null) || 'application/json' !== ($request['response_media_type'] ?? null) || !is_int($request['max_response_bytes'] ?? null) || $request['max_response_bytes'] < 1 || $request['max_response_bytes'] > 1048576 || !is_int($request['timeout_seconds'] ?? null) || $request['timeout_seconds'] < 1 || $request['timeout_seconds'] > 5) throw new InvalidArgumentException("Runtime declaration {$index} external metric request limits or media type are invalid.");
        $urlTemplate = $request['url_template'] ?? null;
        if (!is_string($urlTemplate) || strlen($urlTemplate) > 2048 || false !== strpbrk($urlTemplate, "\r\n\\")) throw new InvalidArgumentException("Runtime declaration {$index} external metric URL template is invalid.");
        preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $urlTemplate, $matches);
        if (str_contains(str_replace($matches[0], '', $urlTemplate), '{') || str_contains(str_replace($matches[0], '', $urlTemplate), '}')) throw new InvalidArgumentException("Runtime declaration {$index} external metric URL template has malformed variables.");
        $parsedTemplate = parse_url($urlTemplate);
        $parsedUrl = parse_url(str_replace($matches[0], 'resource', $urlTemplate));
        $host = is_array($parsedUrl) ? strtolower((string) ($parsedUrl['host'] ?? '')) : '';
        if (!is_array($parsedTemplate) || !is_array($parsedUrl) || str_contains((string) ($parsedTemplate['host'] ?? ''), '{') || 'https' !== strtolower((string) ($parsedUrl['scheme'] ?? '')) || '' === $host || filter_var($host, FILTER_VALIDATE_IP) || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) || isset($parsedUrl['user']) || isset($parsedUrl['pass']) || (isset($parsedUrl['port']) && 443 !== $parsedUrl['port']) || isset($parsedUrl['query']) || isset($parsedUrl['fragment'])) throw new InvalidArgumentException("Runtime declaration {$index} external metric URL must be a public HTTPS JSON resource without credentials or query syntax.");
        $path = (string) ($parsedTemplate['path'] ?? '');
        preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $path, $pathMatches);
        if (count($matches[1]) !== count($pathMatches[1]) || count($pathMatches[1]) > 16) throw new InvalidArgumentException("Runtime declaration {$index} external metric substitutions must occur only in the bounded URL path.");
        foreach (explode('/', rawurldecode(str_replace($pathMatches[0], 'resource', $path))) as $segment) if (in_array($segment, array('.', '..'), true)) throw new InvalidArgumentException("Runtime declaration {$index} external metric URL path contains a dot segment.");
        $pathVariables = array_values(array_unique($pathMatches[1]));
        if (!is_array($request['query'] ?? null) || array_is_list($request['query']) && array() !== $request['query'] || count($request['query']) > 32) throw new InvalidArgumentException("Runtime declaration {$index} external metric fixed query parameters are invalid.");
        foreach ($request['query'] as $name => $value) if (!is_string($name) || !preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/', $name) || (!is_string($value) && !is_int($value) && !is_bool($value)) || strlen((string) $value) > 255 || preg_match('/[\x00-\x1f\x7f]/', (string) $value)) throw new InvalidArgumentException("Runtime declaration {$index} external metric fixed query value is invalid.");
        $queryVariables = $request['query_variables'] ?? null;
        if (!is_array($queryVariables) || !array_is_list($queryVariables) || count($queryVariables) > 16) throw new InvalidArgumentException("Runtime declaration {$index} external metric query variables are invalid.");
        foreach ($queryVariables as $name) if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) || in_array($name, $pathVariables, true) || array_key_exists($name, $request['query'])) throw new InvalidArgumentException("Runtime declaration {$index} external metric query variable is invalid or duplicated.");
        if (count($queryVariables) !== count(array_unique($queryVariables))) throw new InvalidArgumentException("Runtime declaration {$index} external metric query variables must be unique.");
        $variables = array_values(array_unique(array_merge($pathVariables, $queryVariables)));
        sort($variables, SORT_STRING);
        $variableSchemas = $source['resource_variables'] ?? null;
        if (count($variables) > 32 || !is_array($variableSchemas) || (array() !== $variableSchemas && array_is_list($variableSchemas)) || count($variableSchemas) !== count($variables)) throw new InvalidArgumentException("Runtime declaration {$index} external metric resource variable schema is incomplete or over its bound.");
        $schemaNames = array_keys($variableSchemas); sort($schemaNames, SORT_STRING);
        if ($schemaNames !== $variables) throw new InvalidArgumentException("Runtime declaration {$index} external metric resource variable schema does not match request variables.");
        foreach ($variableSchemas as $name => $schema) {
            $expectedLocation = in_array($name, $pathVariables, true) ? 'path' : 'query';
            if (!is_array($schema) || array() !== array_diff(array_keys($schema), array('location', 'min_length', 'max_length', 'allowed_characters', 'first_characters', 'last_characters', 'prohibited_values')) || !in_array(count($schema), array(5, 6, 7), true) || $expectedLocation !== ($schema['location'] ?? null) || !is_int($schema['min_length'] ?? null) || $schema['min_length'] < 1 || !is_int($schema['max_length'] ?? null) || $schema['max_length'] < $schema['min_length'] || $schema['max_length'] > 255 || !is_string($schema['allowed_characters'] ?? null) || '' === $schema['allowed_characters'] || strlen($schema['allowed_characters']) > 128 || 1 !== preg_match('/\A[\x21-\x7e]+\z/D', $schema['allowed_characters']) || strlen(count_chars($schema['allowed_characters'], 3)) !== strlen($schema['allowed_characters']) || !is_array($schema['prohibited_values'] ?? null) || !array_is_list($schema['prohibited_values']) || count($schema['prohibited_values']) > 16) throw new InvalidArgumentException("Runtime declaration {$index} external metric resource variable constraint is invalid.");
            foreach (array('first_characters', 'last_characters') as $edge) if (array_key_exists($edge, $schema) && (!is_string($schema[$edge]) || '' === $schema[$edge] || strlen($schema[$edge]) > 128 || strlen(count_chars($schema[$edge], 3)) !== strlen($schema[$edge]) || strspn($schema[$edge], $schema['allowed_characters']) !== strlen($schema[$edge]))) throw new InvalidArgumentException("Runtime declaration {$index} external metric edge-character constraint is invalid.");
            foreach ($schema['prohibited_values'] as $prohibited) if (!is_string($prohibited) || '' === $prohibited || strlen($prohibited) > $schema['max_length']) throw new InvalidArgumentException("Runtime declaration {$index} external metric prohibited resource value is invalid.");
        }
        $headers = $request['headers'] ?? null;
        if (!is_array($headers) || array_is_list($headers) && array() !== $headers || count($headers) > 16) throw new InvalidArgumentException("Runtime declaration {$index} external metric headers are invalid.");
        foreach ($headers as $name => $value) {
            $lowerName = strtolower((string) $name);
            if (!is_string($name) || !preg_match('/^[A-Za-z][A-Za-z0-9-]{0,63}$/', $name) || in_array($lowerName, array('authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'host', 'connection', 'transfer-encoding', 'content-length'), true) || !is_string($value) || strlen($value) > 255 || preg_match('/[\x00-\x1f\x7f]/', $value)) throw new InvalidArgumentException("Runtime declaration {$index} external metric header is unsafe or invalid.");
        }
        $accept = null; foreach ($headers as $name => $value) if (is_string($name) && 'accept' === strtolower($name)) $accept = $value;
        if (!is_string($accept) || !str_contains(strtolower($accept), 'json')) throw new InvalidArgumentException("Runtime declaration {$index} external metric request must explicitly accept JSON.");
        if (!is_array($source['resources'] ?? null) || !array_is_list($source['resources']) || array() === $source['resources'] || count($source['resources']) > 100) throw new InvalidArgumentException("Runtime declaration {$index} external metric resources must be a bounded non-empty list.");
        $resourceIdentities = array();
        foreach ($source['resources'] as $resource) {
            $resourceKeys = is_array($resource) ? array_keys($resource) : array(); sort($resourceKeys, SORT_STRING);
            if (!is_array($resource) || (array() !== $resource && array_is_list($resource)) || $resourceKeys !== $variables) throw new InvalidArgumentException("Runtime declaration {$index} external metric resource variables do not match its request template.");
            $resourceIdentity = hash('sha256', self::canonicalJson($resource));
            if (isset($resourceIdentities[$resourceIdentity])) throw new InvalidArgumentException("Runtime declaration {$index} external metric resources must be unique.");
            $resourceIdentities[$resourceIdentity] = true;
            foreach ($resource as $name => $value) {
                $schema = $variableSchemas[$name];
                if (!is_string($value) || strlen($value) < $schema['min_length'] || strlen($value) > $schema['max_length'] || strspn($value, $schema['allowed_characters']) !== strlen($value) || (isset($schema['first_characters']) && !str_contains($schema['first_characters'], $value[0])) || (isset($schema['last_characters']) && !str_contains($schema['last_characters'], $value[strlen($value) - 1])) || in_array($value, $schema['prohibited_values'], true) || preg_match('/[\x00-\x1f\x7f]/', $value) || (in_array($name, $pathVariables, true) && (str_contains($value, '/') || str_contains($value, '\\') || in_array($value, array('.', '..'), true)))) throw new InvalidArgumentException("Runtime declaration {$index} external metric resource value is invalid or unsafe.");
            }
        }
        $freshness = $source['freshness'] ?? null;
        if (!is_array($freshness) || array('max_age_seconds') !== array_keys($freshness) || !is_int($freshness['max_age_seconds'] ?? null) || $freshness['max_age_seconds'] < 60 || $freshness['max_age_seconds'] > 2592000) throw new InvalidArgumentException("Runtime declaration {$index} external metric freshness bound is invalid.");
        return $source;
    }

    private static function assertExternalMetricExtraction(mixed $extraction, int $index): void
    {
        if (!is_array($extraction) || !in_array($extraction['kind'] ?? null, array('json_pointer'), true) || !is_string($extraction['pointer'] ?? null) || strlen($extraction['pointer']) > 1024 || (!str_starts_with($extraction['pointer'], '/') && '' !== $extraction['pointer']) || !in_array($extraction['value_type'] ?? null, array('nonnegative_integer', 'string'), true)) throw new InvalidArgumentException("Runtime declaration {$index} external metric extraction is invalid.");
        $keys = array('kind', 'pointer', 'value_type');
        if ('string' === $extraction['value_type']) $keys[] = 'max_length';
        if (array() !== array_diff(array_keys($extraction), $keys) || count($extraction) !== count($keys) || ('string' === $extraction['value_type'] && (!is_int($extraction['max_length'] ?? null) || $extraction['max_length'] < 1 || $extraction['max_length'] > 255))) throw new InvalidArgumentException("Runtime declaration {$index} external metric extraction type descriptor is invalid.");
        $segments = '' === $extraction['pointer'] ? array() : explode('/', substr($extraction['pointer'], 1));
        if (count($segments) > 32) throw new InvalidArgumentException("Runtime declaration {$index} external metric JSON pointer exceeds its depth limit.");
        foreach ($segments as $segment) if (preg_match('/~(?![01])/', $segment)) throw new InvalidArgumentException("Runtime declaration {$index} external metric JSON pointer uses invalid escaping.");
    }

    private static function assertExternalMetricLeafAnchor(string $markup, string $block, string $fallback, int $index): void
    {
        if (strlen($markup) > 65536) throw new InvalidArgumentException("Runtime declaration {$index} external metric native leaf anchor exceeds its byte limit.");
        $name = 'core/paragraph' === $block ? 'paragraph' : 'heading';
        $pattern = '/\A<!--\s*wp:' . preg_quote($name, '/') . '(?:\s+\{.*?\})?\s*-->(.*?)<!--\s*\/wp:' . preg_quote($name, '/') . '\s*-->\z/s';
        if (1 !== preg_match($pattern, $markup, $matches) || str_contains($matches[1], '<!-- wp:')) throw new InvalidArgumentException("Runtime declaration {$index} external metric anchor must be exactly one native {$block} text block.");
        $text = html_entity_decode(strip_tags($matches[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($text !== $fallback) throw new InvalidArgumentException("Runtime declaration {$index} external metric fallback must match its anchored native leaf text.");
    }

    /** @param array<int,array<string,mixed>> $declarations @param array<int,array<string,mixed>> $files @return array<int,array<string,mixed>> */
    public static function bindAssetPublications(array $declarations, array $files): array
    {
        $byPath = array(); foreach ($files as $file) if (is_array($file) && is_string($file['path'] ?? null)) $byPath[$file['path']] = $file;
        $bound = array();
        foreach ($declarations as $declaration) {
            if ('asset_publication' !== ($declaration['kind'] ?? null)) { $bound[] = $declaration; continue; }
            $file = $byPath[$declaration['source_path']] ?? null;
            if (!is_array($file)) throw new InvalidArgumentException('Asset publication provenance references an undeclared normalized artifact file.');
            $provenance = array('source_path' => $file['path'], 'source' => $file['source'], 'hash' => $file['provenance']['hash'] ?? '', 'mime_type' => $file['mime_type'], 'role' => $file['role'], 'bytes' => $file['bytes']);
            if (!is_array($declaration['provenance'] ?? null) || self::canonicalJson($declaration['provenance']) !== self::canonicalJson($provenance)) throw new InvalidArgumentException('Asset publication provenance must exactly match normalized artifact file metadata.');
            unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); $bound[] = $declaration;
        }
        return self::normalizeList($bound);
    }

    /** @param array<int,mixed> $declarations */
    public static function assertNormalized(array $declarations, bool $enforceByteLimits = true, bool $resolved = false): void
    {
        if ($declarations !== self::normalizeList($declarations, $enforceByteLimits, $resolved)) throw new InvalidArgumentException('Runtime declarations are not canonically normalized or have stale hashes.');
    }

    /**
     * The bounded public form of composed declarations. An entity list over the
     * payload limit, then the largest others while the set exceeds the
     * aggregate limit, is moved into the plan's `runtime_entity_records` store as a
     * `blocks-engine/runtime-entity-manifest/v1` payload: the same
     * content-addressed form compilation gives an oversized collection, which
     * resolution expands into `runtime_entity_resolution` with its bindings
     * projected onto the resolved documents, so every materializer consumes
     * it. Only a payload that is exactly `{schema, entities}` with an inline
     * entity list is moved, so RuntimeEntityManifest::project() restores it
     * byte for byte. A payload already in a bounded record form (an entity
     * manifest, or a payload carrying other keys) stays as it is. Whatever still
     * exceeds a byte limit is dropped with the declarations that depend on it,
     * one `runtime_declaration_dropped` finding each, so its blocks stay
     * static: first each declaration over the payload limit, then the largest
     * declarations until the set fits the aggregate limit. A declaration that
     * integrity depends on is never dropped; the limit it exceeds fails closed.
     *
     * `records` (the `runtime_records` store) stays empty here: resolution
     * projects bindings only for inline and entity-manifest entities, so a
     * record-reference payload would leave its anchors on the canonical
     * documents while consumers and validation read the resolved ones.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @return array{declarations:array<int,array<string,mixed>>,records:array<int,array<string,mixed>>,entity_records:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>}
     */
    public static function factor(array $declarations): array
    {
        try { return array('declarations' => self::normalizeList($declarations), 'records' => array(), 'entity_records' => array(), 'diagnostics' => array()); }
        catch (InvalidArgumentException $error) { if (!str_contains($error->getMessage(), 'payload exceeds the byte limit') && !str_contains($error->getMessage(), 'aggregate canonical byte limit')) throw $error; }
        // Use exactly the canonical shape normalizeList measures, including the
        // derived reconciliation identity. Removing it undercounted each inline
        // declaration and could skip factoring at the aggregate boundary.
        $declarations = self::normalizeForComposition(array_values($declarations));
        $integrity = array_map(static fn (mixed $declaration): bool => is_array($declaration) && self::bearsIntegrity($declaration), $declarations);
        $records = array();
        $sizes = array();
        foreach ($declarations as $index => $declaration) if (is_array($declaration) && self::shardable($declaration['payload'] ?? null)) { $unhashed = $declaration; unset($unhashed['payload_hash'], $unhashed['content_hash']); $sizes[$index] = self::measure($unhashed); }
        arsort($sizes, SORT_NUMERIC);
        $total = static function () use (&$declarations): int { $bytes = 0; foreach ($declarations as $declaration) if (is_array($declaration) && self::measure($declaration['payload'] ?? null) <= self::MAX_PAYLOAD_BYTES) { unset($declaration['payload_hash'], $declaration['content_hash']); $bytes += self::measure($declaration); } return $bytes; };
        // Move the entity lists over the payload limit, then the largest others
        // until the set fits the aggregate limit; the rest stay inline.
        foreach ($sizes as $index => $bytes) {
            if (self::measure($declarations[$index]['payload']) <= self::MAX_PAYLOAD_BYTES && $total() <= self::MAX_TOTAL_DECLARATION_BYTES) continue;
            $payload = $declarations[$index]['payload'];
            // An entity no record can carry leaves the list inline, for the
            // byte limits below to drop (or, if integrity depends on it, reject).
            try { $manifest = RuntimeEntityManifest::fromEntities($payload['schema'], $payload['entities']); }
            catch (InvalidArgumentException $error) { if (!str_contains($error->getMessage(), 'exceed')) throw $error; continue; }
            foreach ($manifest['records'] as $record) $records[$record['content_hash']] = $record;
            $declarations[$index]['payload'] = $manifest['payload'];
            unset($declarations[$index]['payload_hash'], $declarations[$index]['content_hash']);
        }
        $bounded = self::withinByteLimits($declarations, $integrity);
        return array('declarations' => self::normalizeList($bounded['declarations']), 'records' => array(), 'entity_records' => RuntimeEntityManifest::normalizeRecords(RuntimeEntityManifest::referencedRecords($bounded['declarations'], array_values($records))), 'diagnostics' => $bounded['diagnostics']);
    }

    /**
     * Whether factor() may move the payload into entity records. Projection
     * rebuilds exactly `{schema, entities}`, so only that shape round-trips. An
     * entity manifest (`blocks-engine/runtime-entity-manifest/v1`) is already
     * the bounded record form: its `entities` are record references and its
     * `entity_schema` names what they resolve to.
     */
    private static function shardable(mixed $payload): bool
    {
        if (!is_array($payload) || !is_string($payload['schema'] ?? null) || RuntimeEntityManifest::SCHEMA === $payload['schema'] || self::RECORD_MANIFEST_SCHEMA === $payload['schema']) return false;
        $keys = array_keys($payload); sort($keys, SORT_STRING);
        return array('entities', 'schema') === $keys && is_array($payload['entities']) && array_is_list($payload['entities']);
    }

    /**
     * Drop what still exceeds a byte limit after sharding. Returns the kept
     * declarations, whose `required_for` no longer names a dropped one, and a
     * finding per dropped declaration. What cannot be dropped is left for
     * normalizeList() to reject.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,bool> $integrity
     * @return array{declarations:array<int,array<string,mixed>>,diagnostics:array<int,array<string,mixed>>}
     */
    private static function withinByteLimits(array $declarations, array $integrity): array
    {
        $keys = array();
        foreach ($declarations as $index => $declaration) $keys[$index] = is_array($declaration) ? (string) ($declaration['kind'] ?? '') . ':' . (string) ($declaration['type'] ?? $declaration['capability'] ?? '') : '';
        $dropped = array();
        $drop = static function (int $index, string $reasonCode, string $because, int $bytes, int $limit) use (&$dropped, $declarations, $keys, $integrity): bool {
            $closure = self::dropClosure($declarations, $keys, $dropped, $index);
            foreach ($closure as $member) if ($integrity[$member] ?? true) return false;
            foreach ($closure as $member) {
                $root = $member === $index;
                $dropped[$member] = RuntimeEntityManifest::droppedDeclarationDiagnostic(
                    $keys[$member],
                    (string) $declarations[$member]['source_path'],
                    $root ? $reasonCode : 'runtime_declaration_requirement_dropped',
                    $root ? $because : 'it is bound to the dropped runtime declaration ' . $keys[$index],
                    array('bytes' => $root ? $bytes : self::measure($declarations[$member]), 'limit_bytes' => $limit),
                    null,
                    self::class
                );
            }
            return true;
        };
        foreach ($declarations as $index => $declaration) {
            if (isset($dropped[$index]) || !is_array($declaration) || !is_array($declaration['payload'] ?? null)) continue;
            $bytes = self::measure($declaration['payload']);
            if ($bytes > self::MAX_PAYLOAD_BYTES) $drop($index, 'runtime_declaration_exceeds_byte_limit', sprintf('its canonical payload is %d bytes, over the %d-byte runtime declaration payload limit', $bytes, self::MAX_PAYLOAD_BYTES), $bytes, self::MAX_PAYLOAD_BYTES);
        }
        while (true) {
            $kept = self::keptDeclarations($declarations, $keys, $dropped);
            try { self::normalizeList($kept); break; }
            catch (InvalidArgumentException $error) { if (!str_contains($error->getMessage(), 'aggregate canonical byte limit')) break; }
            $sizes = array();
            foreach ($declarations as $index => $declaration) if (!isset($dropped[$index]) && is_array($declaration)) {
                $unhashed = $declaration; unset($unhashed['payload_hash'], $unhashed['content_hash']);
                $sizes[$index] = self::measure($unhashed);
            }
            arsort($sizes, SORT_NUMERIC);
            $total = array_sum($sizes);
            $fitted = false;
            foreach ($sizes as $index => $bytes) if ($drop($index, 'runtime_declaration_exceeds_aggregate_byte_limit', sprintf('it is the largest droppable declaration (%d bytes) of a set of %d bytes, over the %d-byte aggregate runtime declaration limit', $bytes, $total, self::MAX_TOTAL_DECLARATION_BYTES), $bytes, self::MAX_TOTAL_DECLARATION_BYTES)) { $fitted = true; break; }
            if (!$fitted) break;
        }
        ksort($dropped, SORT_NUMERIC);
        return array('declarations' => self::keptDeclarations($declarations, $keys, $dropped), 'diagnostics' => array_values($dropped));
    }

    /**
     * The declaration and everything bound to it: what its `required_for`
     * names, and what is required only for declarations being dropped.
     *
     * @param array<int,array<string,mixed>> $declarations @param array<int,string> $keys @param array<int,mixed> $dropped
     * @return array<int,int>
     */
    private static function dropClosure(array $declarations, array $keys, array $dropped, int $index): array
    {
        $closure = array($index => true);
        do {
            $grew = false;
            $gone = array();
            foreach ($keys as $member => $key) if (isset($closure[$member]) || isset($dropped[$member])) $gone[$key] = true;
            $requiredFor = array();
            foreach (array_keys($closure) as $member) foreach (self::requiredFor($declarations[$member]) as $key) $requiredFor[$key] = true;
            foreach ($declarations as $member => $declaration) {
                if (isset($closure[$member]) || isset($dropped[$member])) continue;
                $own = self::requiredFor($declaration);
                if (!isset($requiredFor[$keys[$member]]) && (array() === $own || array() !== array_diff($own, array_keys($gone)))) continue;
                $closure[$member] = true;
                $grew = true;
            }
        } while ($grew);
        return array_keys($closure);
    }

    /** @param array<int,array<string,mixed>> $declarations @param array<int,string> $keys @param array<int,mixed> $dropped @return array<int,array<string,mixed>> */
    private static function keptDeclarations(array $declarations, array $keys, array $dropped): array
    {
        $gone = array();
        foreach (array_keys($dropped) as $index) $gone[$keys[$index]] = true;
        $kept = array();
        foreach ($declarations as $index => $declaration) {
            if (isset($dropped[$index])) continue;
            if (array() !== $gone && is_array($declaration) && array() !== self::requiredFor($declaration)) {
                $declaration['required_for'] = array_values(array_filter($declaration['required_for'], static fn (mixed $key): bool => !is_string($key) || !isset($gone[$key])));
                if (array() === $declaration['required_for']) unset($declaration['required_for']);
                unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']);
            }
            $kept[] = $declaration;
        }
        return $kept;
    }

    /** @return array<int,string> */
    private static function requiredFor(mixed $declaration): array
    {
        $required = is_array($declaration) && is_array($declaration['required_for'] ?? null) ? $declaration['required_for'] : array();
        return array_values(array_filter($required, 'is_string'));
    }

    /**
     * Whether integrity checks depend on the declaration, so it is never
     * dropped: published asset bytes, theme preference ownership, and form
     * bindings that prove a source script was superseded.
     *
     * @param array<string,mixed> $declaration
     */
    private static function bearsIntegrity(array $declaration): bool
    {
        if (in_array($declaration['kind'] ?? null, array('asset_publication', ThemePreferenceOwnership::DECLARATION_KIND), true)) return true;
        $entities = is_array($declaration['payload'] ?? null) && is_array($declaration['payload']['entities'] ?? null) ? $declaration['payload']['entities'] : array();
        foreach ($entities as $entity) if (is_array($entity) && !empty($entity['superseded_scripts'])) return true;
        return false;
    }

    /** Canonical byte length, or 0 when the value is not representable; normalizeList() rejects that. */
    private static function measure(mixed $value): int
    {
        try { return strlen(self::canonicalJson($value)); } catch (InvalidArgumentException) { return 0; }
    }

    /**
     * Validate declarations while composition is still editing entity bindings.
     * Byte limits wait for factor(): shell extraction must see every entity,
     * including those whose combined payload exceeds 5 MiB.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @return array<int,array<string,mixed>>
     */
    public static function normalizeForComposition(array $declarations): array
    {
        return self::normalizeList($declarations, false);
    }

    /** @param array<int,array<string,mixed>> $records @return array<int,array<string,mixed>> */
    public static function normalizeRecords(array $records): array
    {
        if (!array_is_list($records) || count($records) > self::MAX_DECLARATIONS) throw new InvalidArgumentException('Runtime records must be a bounded ordered collection.');
        $normalized = array(); foreach ($records as $index => $record) { if (!is_array($record) || self::RECORD_SCHEMA !== ($record['schema'] ?? null) || !is_string($record['id'] ?? null) || !preg_match('/^runtime-record-[a-f0-9]{64}$/', $record['id']) || !self::isHash($record['content_hash'] ?? null) || !is_int($record['bytes'] ?? null) || $record['bytes'] < 1 || $record['bytes'] > self::MAX_PAYLOAD_BYTES || !is_array($record['payload'] ?? null) || !is_string($record['payload']['schema'] ?? null) || !is_array($record['payload']['entities'] ?? null) || !array_is_list($record['payload']['entities'])) throw new InvalidArgumentException("Runtime record {$index} is invalid."); $payload = self::canonical($record['payload']); $encoded = self::canonicalJson($payload); $hash = self::hash($payload); if ($record['id'] !== 'runtime-record-' . $hash || $record['content_hash'] !== $hash || $record['bytes'] !== strlen($encoded)) throw new InvalidArgumentException("Runtime record {$index} has a stale identity or content hash."); $normalized[] = array('schema' => self::RECORD_SCHEMA, 'id' => $record['id'], 'content_hash' => $hash, 'bytes' => strlen($encoded), 'payload' => $payload); }
        usort($normalized, static fn(array $left, array $right): int => strcmp($left['id'], $right['id'])); if (count(array_unique(array_column($normalized, 'id'))) !== count($normalized)) throw new InvalidArgumentException('Runtime records must have unique content-addressed ids.'); return $normalized;
    }

    /** @param array<int,array<string,mixed>> $declarations @param array<int,array<string,mixed>> $records @return array<int,array<string,mixed>> */
    public static function materialize(array $declarations, array $records): array
    {
        $recordsById = array_column(self::normalizeRecords($records), null, 'id'); foreach ($declarations as &$declaration) { $payload = $declaration['payload'] ?? array(); if (self::RECORD_MANIFEST_SCHEMA !== ($payload['schema'] ?? null)) continue; $entities = array(); foreach ($payload['records'] as $reference) { $record = $recordsById[$reference['id']] ?? null; if (!is_array($record) || $record['content_hash'] !== $reference['content_hash'] || $record['bytes'] !== $reference['bytes'] || $record['payload']['schema'] !== $payload['record_schema']) throw new InvalidArgumentException('Runtime declaration record reference is unresolved or stale.'); array_push($entities, ...$record['payload']['entities']); } $declaration['payload'] = array('schema' => $payload['record_schema'], 'entities' => $entities); } unset($declaration); return $declarations;
    }

    /** @param array<string,mixed> $payload */
    private static function assertRecordManifest(array $payload, int $index): void
    {
        if (!is_string($payload['record_schema'] ?? null) || !is_array($payload['records'] ?? null) || !array_is_list($payload['records']) || array() === $payload['records'] || count($payload['records']) > self::MAX_DECLARATIONS) throw new InvalidArgumentException("Runtime declaration {$index} record manifest is invalid.");
        $seen = array(); foreach ($payload['records'] as $reference) { if (!is_array($reference) || !is_string($reference['id'] ?? null) || !preg_match('/^runtime-record-[a-f0-9]{64}$/', $reference['id']) || !self::isHash($reference['content_hash'] ?? null) || !is_int($reference['bytes'] ?? null) || $reference['bytes'] < 1 || $reference['bytes'] > self::MAX_PAYLOAD_BYTES || $reference['id'] !== 'runtime-record-' . $reference['content_hash'] || isset($seen[$reference['id']])) throw new InvalidArgumentException("Runtime declaration {$index} record manifest has an invalid reference."); $seen[$reference['id']] = true; }
    }

    /**
     * Why no runtime declaration can carry this entity, or null when one can.
     * `byte_limit`: its manifest record exceeds MAX_PAYLOAD_BYTES, so neither an
     * inline payload nor a record holds it. `unsupported_value`: it is nested
     * too deep for a site plan to hash, or holds a value canonical JSON rejects.
     *
     * @param array<mixed> $entity
     */
    public static function unrepresentableEntityReason(array $entity, ?int &$bytes = null): ?string
    {
        $bytes = null;
        try {
            $canonical = self::canonical($entity, self::PLAN_ENTITY_DEPTH);
            $bytes = strlen(self::canonicalJson(array('content_hash' => self::hash($canonical), 'entity' => $canonical)));
        } catch (InvalidArgumentException) {
            return 'unsupported_value';
        }
        return $bytes > self::MAX_PAYLOAD_BYTES ? 'byte_limit' : null;
    }

    public static function canonicalJson(mixed $value): string
    {
        try { return json_encode(self::canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); } catch (JsonException) { throw new InvalidArgumentException('Runtime declaration payload is not serializable.'); }
    }

    /**
     * SHA-256 of the canonical JSON (sorted object keys) without holding the
     * whole document: one pass appends encoded fragments to a buffer that is
     * hashed and cleared each time it reaches HASH_BUFFER_BYTES.
     */
    public static function hash(mixed $value, int $maxDepth = self::MAX_CANONICAL_DEPTH): string
    {
        $context = hash_init('sha256');
        $buffer = '';
        self::appendCanonicalHash($context, $buffer, $value, $maxDepth, 0);
        hash_update($context, $buffer);
        return hash_final($context);
    }

    /** @param resource $context */
    private static function appendCanonicalHash($context, string &$buffer, mixed $value, int $maxDepth, int $depth): void
    {
        if ($depth > $maxDepth || is_resource($value) || is_object($value)) throw new InvalidArgumentException('Runtime declaration payload contains an unsupported value.');
        $budget = self::HASH_NATIVE_BYTES;
        $native = is_array($value) && count($value, COUNT_RECURSIVE) <= self::HASH_NATIVE_NODES ? self::nativeHashSubtree($value, $budget, $maxDepth, $depth) : null;
        if (null !== $native) {
            $buffer .= self::hashJson($native);
        } elseif (is_array($value)) {
            if (!array_is_list($value)) ksort($value, SORT_STRING);
            $list = array_is_list($value);
            $buffer .= $list ? '[' : '{';
            $first = true;
            foreach ($value as $key => $item) {
                if (!$first) $buffer .= ',';
                $first = false;
                if (!$list) $buffer .= self::hashJson((string) $key) . ':';
                self::appendCanonicalHash($context, $buffer, $item, $maxDepth, $depth + 1);
            }
            $buffer .= $list ? ']' : '}';
        } elseif (is_string($value) && strlen($value) > self::HASH_BUFFER_BYTES) {
            hash_update($context, $buffer);
            $buffer = '';
            self::updateCanonicalStringHash($context, $value);
        } else {
            $buffer .= self::hashJson($value);
        }
        if (strlen($buffer) >= self::HASH_BUFFER_BYTES) {
            hash_update($context, $buffer);
            $buffer = '';
        }
    }

    /**
     * A small subtree with object keys in string order, ready for one native
     * encode that matches the fragment stream byte for byte. Null when its
     * escaped strings exceed the budget, when it holds a value the stream
     * rejects, or when sorting turns an object into a list, which would encode
     * as an array.
     *
     * @param array<mixed> $value
     * @return array<mixed>|null
     */
    private static function nativeHashSubtree(array $value, int &$budget, int $maxDepth, int $depth): ?array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
            if (array_is_list($value)) return null;
        }
        foreach ($value as $key => $item) {
            if ($depth + 1 > $maxDepth || is_resource($item) || is_object($item)) return null;
            $budget -= 6 * (strlen((string) $key) + (is_string($item) ? strlen($item) : 0));
            if ($budget < 0) return null;
            if (is_array($item)) {
                $item = self::nativeHashSubtree($item, $budget, $maxDepth, $depth + 1);
                if (null === $item) return null;
                $value[$key] = $item;
            }
        }
        return $value;
    }

    private static function hashJson(mixed $value): string
    {
        try { return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); } catch (JsonException) { throw new InvalidArgumentException('Runtime declaration payload is not serializable.'); }
    }

    /** @param resource $context */
    private static function updateCanonicalStringHash($context, string $value): void
    {
        hash_update($context, '"');
        $length = strlen($value);
        $offset = 0;
        while ($offset < $length) {
            $available = min(65536, $length - $offset);
            $chunkLength = $available;
            while ($offset + $chunkLength < $length && 0x80 === (ord($value[$offset + $chunkLength]) & 0xC0)) --$chunkLength;
            if (0 === $chunkLength) $chunkLength = $available;
            try {
                $encoded = json_encode(substr($value, $offset, $chunkLength), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } catch (JsonException) {
                throw new InvalidArgumentException('Runtime declaration payload is not serializable.');
            }
            hash_update($context, substr($encoded, 1, -1));
            $offset += $chunkLength;
        }
        hash_update($context, '"');
    }

    public static function canonical(mixed $value, int $depth = 0): mixed
    {
        if ($depth > self::MAX_CANONICAL_DEPTH || is_resource($value) || is_object($value)) throw new InvalidArgumentException('Runtime declaration payload contains an unsupported value.');
        if (!is_array($value)) return $value;
        foreach ($value as $key => $item) if (!is_int($key) && !is_string($key)) throw new InvalidArgumentException('Runtime declaration payload has an unsupported key.');
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        foreach ($value as $key => $item) $value[$key] = self::canonical($item, $depth + 1);
        return $value;
    }

    /** @param array<string,mixed> $provenance @return array<string,mixed> */
    private static function canonicalProvenance(array $provenance, int $index): array
    {
        $keys = 0;
        $canonical = self::canonicalProvenanceValue($provenance, $keys, 0, $index);
        if (!is_array($canonical)) throw new InvalidArgumentException("Runtime declaration {$index} provenance must be an object.");
        $bytes = strlen(self::canonicalJson($canonical));
        if ($bytes > self::MAX_PROVENANCE_BYTES) throw new InvalidArgumentException("Runtime declaration {$index} provenance exceeds the {$bytes}-byte limit of " . self::MAX_PROVENANCE_BYTES . '.');
        return $canonical;
    }

    private static function canonicalProvenanceValue(mixed $value, int &$keys, int $depth, int $index): mixed
    {
        if ($depth > self::MAX_PROVENANCE_DEPTH) throw new InvalidArgumentException("Runtime declaration {$index} provenance exceeds the nesting limit of " . self::MAX_PROVENANCE_DEPTH . '.');
        if (is_resource($value) || is_object($value)) throw new InvalidArgumentException("Runtime declaration {$index} provenance contains an unsupported value.");
        if (!is_array($value)) {
            if (is_string($value) && strlen($value) > self::MAX_PROVENANCE_SCALAR_BYTES) throw new InvalidArgumentException("Runtime declaration {$index} provenance scalar exceeds the byte limit of " . self::MAX_PROVENANCE_SCALAR_BYTES . '.');
            return $value;
        }
        foreach ($value as $key => $item) {
            if (!is_int($key) && !is_string($key)) throw new InvalidArgumentException("Runtime declaration {$index} provenance has an unsupported key.");
            if (++$keys > self::MAX_PROVENANCE_KEYS) throw new InvalidArgumentException("Runtime declaration {$index} provenance exceeds the key limit of " . self::MAX_PROVENANCE_KEYS . '.');
            if (is_string($key) && strlen($key) > self::MAX_PROVENANCE_SCALAR_BYTES) throw new InvalidArgumentException("Runtime declaration {$index} provenance key exceeds the byte limit of " . self::MAX_PROVENANCE_SCALAR_BYTES . '.');
        }
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        foreach ($value as $key => $item) $value[$key] = self::canonicalProvenanceValue($item, $keys, $depth + 1, $index);
        return $value;
    }
}
