<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Path\SourceBasePath;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;

/**
 * Promotes provider-materializable conversion findings into the artifact's
 * runtime declarations. Explicit caller declarations stay authoritative;
 * detected products enrich caller catalogs; other entities fill missing collections.
 */
final class RuntimeDeclarationPromotion
{
    /**
     * Promote informational cart evidence without adding importer fallbacks.
     * The declaration stays optional: a consumer without a cart-link adapter
     * skips it, so the page imports unchanged.
     */
    public function cartLinkRuntimeDeclarations(array $declarations, array $diagnostics, string $entryPath): array
    {
        foreach ( $declarations as $declaration ) {
            if ( 'entity_collection' === ($declaration['kind'] ?? null) && 'cart_links' === ($declaration['type'] ?? null) ) return $declarations;
        }
        $entities = array();
        foreach ( $diagnostics as $finding ) {
            if ( 'commerce_cart_link_detected' !== ($finding['code'] ?? null) || empty($finding['binding']['search_block_markup']) ) continue;
            $source = $finding['binding']['source_path'] ?? $finding['source_path'];
            $entity = array('source_path' => $source, 'selector' => $finding['selector'], 'bindings' => array(array_merge($finding['binding'], array('source_path' => $source))));
            if ( isset($finding['count_badge']) ) $entity['count_badge'] = $finding['count_badge'];
            $entities[$source . "\n" . $finding['selector']] = $entity;
        }
        if ( array() !== $entities ) {
            $declarations[] = array('kind' => 'entity_collection', 'type' => 'cart_links', 'source_path' => $entryPath, 'payload' => array('schema' => 'generic/cart-links/v1', 'entities' => array_values($entities)));
        }
        return $declarations;
    }

    /**
     * Drop cart-link bindings that overlap an emitted cart or checkout binding
     * on the same source page. The native cart (or checkout) block replacing
     * that region renders its own checkout control, and a provider rejects
     * overlapping bindings on one page. Runs on the final declaration list,
     * so only bindings actually emitted count as scopes.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     * @param array<int,array<string,mixed>> $diagnostics
     * @return array<int,array<string,mixed>>
     */
    public function withoutCartLinksInsideCartScopes(array $declarations, array $records, array &$diagnostics): array
    {
        $scopes = array();
        foreach ( $declarations as $declaration ) {
            if ( 'entity_collection' !== ($declaration['kind'] ?? null) || ! in_array($declaration['type'] ?? null, array('carts', 'checkouts'), true) ) continue;
            // A manifest whose records this run does not hold cannot name a scope.
            $payload = $declaration['payload'] ?? array();
            try {
                $entities = RuntimeEntityManifest::SCHEMA === ($payload['schema'] ?? null)
                    ? RuntimeEntityManifest::resolve($payload, $records)
                    : ($payload['entities'] ?? array());
            } catch (\InvalidArgumentException) {
                continue;
            }
            foreach ( $entities as $entity ) {
                foreach ( is_array($entity) ? ($entity['bindings'] ?? array()) : array() as $binding ) {
                    $range = self::bindingRange($binding);
                    if ( null !== $range ) $scopes[] = $range;
                }
            }
        }
        if ( array() === $scopes ) return $declarations;
        $changed = false;
        foreach ( $declarations as $index => $declaration ) {
            if ( 'entity_collection' !== ($declaration['kind'] ?? null) || 'cart_links' !== ($declaration['type'] ?? null) || ! is_array($declaration['payload']['entities'] ?? null) ) continue;
            $entities = array();
            foreach ( $declaration['payload']['entities'] as $entity ) {
                $scope = self::overlappingScope(is_array($entity) ? ($entity['bindings'] ?? array()) : array(), $scopes);
                if ( null === $scope ) {
                    $entities[] = $entity;
                    continue;
                }
                $diagnostics[] = array(
                    'code' => 'runtime_binding_declined',
                    'severity' => 'info',
                    'message' => 'Declined a cart link binding inside an emitted cart scope; the cart block renders its own checkout.',
                    'source' => self::class,
                    'source_path' => $scope['source_path'],
                    'context' => array('reason' => 'cart_link_inside_cart_scope', 'role' => 'commerce_cart_link', 'scope_role' => $scope['role'], 'selector' => $entity['selector'] ?? ''),
                );
            }
            if ( count($entities) === count($declaration['payload']['entities']) ) continue;
            $changed = true;
            if ( array() === $entities ) {
                unset($declarations[$index]);
                continue;
            }
            $declarations[$index]['payload']['entities'] = $entities;
            unset($declarations[$index]['payload_hash'], $declarations[$index]['content_hash']);
        }
        return $changed ? RuntimeDeclarations::normalizeList(array_values($declarations)) : $declarations;
    }

    /** @return array{source_path:string,role:string,start:int,end:int}|null */
    private static function bindingRange(mixed $binding): ?array
    {
        if ( ! is_array($binding) || ! is_string($binding['source_path'] ?? null) || ! is_int($binding['position']['offset'] ?? null) || ! is_int($binding['position']['length'] ?? null) ) return null;
        $start = $binding['position']['offset'];
        return array('source_path' => $binding['source_path'], 'role' => (string) ($binding['role'] ?? ''), 'start' => $start, 'end' => $start + $binding['position']['length']);
    }

    /**
     * @param array<mixed> $bindings
     * @param list<array{source_path:string,role:string,start:int,end:int}> $scopes
     * @return array{source_path:string,role:string,start:int,end:int}|null
     */
    private static function overlappingScope(array $bindings, array $scopes): ?array
    {
        foreach ( $bindings as $binding ) {
            $range = self::bindingRange($binding);
            if ( null === $range ) continue;
            foreach ( $scopes as $scope ) {
                if ( $scope['source_path'] === $range['source_path'] && $range['start'] < $scope['end'] && $scope['start'] < $range['end'] ) return $scope;
            }
        }
        return null;
    }

    /**
     * Promote provider-materializable findings into the canonical runtime contract.
     *
     * Caller product commerce data remains authoritative while detection supplies
     * page evidence. Other collections fill only missing declarations.
     *
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $fallbacks
     * @param \Closure(): bool $sourceHasPurchaseAffordance Whether the source offers a purchase
     *     affordance; evaluated only when product declarations are considered.
     * @param array<int,array<string,mixed>>|null $publishedFallbacks The findings without those that
     *     needed a product card and did not get one.
     * @param string $sourceUrl The captured site's URL; its path is not part of page routes.
     * @return array<int,array<string,mixed>>
     */
    public function runtimeDeclarationsFromFallbacks(array $declarations, array $fallbacks, string $entryPath, array $files, \Closure $sourceHasPurchaseAffordance, array &$diagnostics = array(), array &$runtimeEntityRecords = array(), ?\Closure $sourceStylesheets = null, ?array &$publishedFallbacks = null, string $sourceUrl = ''): array
    {
        if ( '' === $entryPath ) {
            $publishedFallbacks = array_values(array_filter($fallbacks, static fn (array $fallback): bool => !isset($fallback['_requires_card_product'])));
            return $declarations;
        }
        foreach ( $declarations as $declaration ) foreach ( $declaration['payload']['entities'] ?? array() as $entity ) if ( is_array($entity) && array_key_exists('superseded_scripts', $entity) ) throw new \InvalidArgumentException('Caller runtime declarations cannot provide compiler-reserved script supersession proofs.');

        foreach ($declarations as &$declaration) {
            if ('entity_collection' === ($declaration['kind'] ?? null) && 'products' === ($declaration['type'] ?? null) && 'generic/products/v1' === ($declaration['payload']['schema'] ?? null)) {
                foreach ($declaration['payload']['entities'] as &$row) $this->normalizeProductCurrency($row, $declaration['source_path'], $diagnostics);
                unset($row);
            }
        }
        unset($declaration);
        $keys = array();
        foreach ( $declarations as $declaration ) {
            if ( ! is_array($declaration) ) continue;
            $name = $declaration['type'] ?? $declaration['capability'] ?? null;
            if ( is_string($declaration['kind'] ?? null) && is_string($name) ) $keys[$declaration['kind'] . ':' . $name] = true;
        }

        $entryRoot = '.' === dirname($entryPath) ? '' : dirname($entryPath) . '/';
        $pages = array_column(array_filter($files, ArtifactFileIndex::isMaterializedHtmlDocument(...)), 'path');
        $basePath = new SourceBasePath($sourceUrl, array_map(static fn (string $path): string => '' !== $entryRoot && str_starts_with($path, $entryRoot) ? substr($path, strlen($entryRoot)) : $path, $pages));
        $collector = new RuntimeEntityCollector($files, $entryPath, $sourceHasPurchaseAffordance, $diagnostics, $sourceStylesheets, $basePath);
        $collections = $collector->collections($fallbacks);
        $publishedFallbacks = $collector->withoutUnprovenCardProducts($fallbacks);
        $diagnostics = $collector->diagnostics;
        $productSlugs = array();
        foreach ( $collections as $collection ) {
            // A grid shows the merged product its card named before the merge.
            if ('product_grids' === $collection['type'] && array() !== $productSlugs) {
                foreach ($collection['entities'] as &$grid) {
                    foreach ($grid['items'] ?? array() as $index => $item) {
                        if (is_string($item['product'] ?? null) && isset($productSlugs[$item['product']])) $grid['items'][$index]['product'] = $productSlugs[$item['product']];
                    }
                }
                unset($grid);
            }
            if ('products' === $collection['type']) {
                foreach ($collection['entities'] as &$row) $this->normalizeProductCurrency($row, $row['source_path'] ?? $entryPath, $diagnostics);
                unset($row);
            }
            $capability = $collection['capability'];
            $requires = $collection['requires'] ?? array();
            if ( array() !== $requires && array() === array_filter($requires, static fn (string $type): bool => isset($keys['entity_collection:' . $type])) ) continue;
            $entityKey = 'entity_collection:' . $collection['type'];
            foreach ( $collection['aliases'] as $alias ) if ( isset($keys['entity_collection:' . $alias]) ) { $entityKey = 'entity_collection:' . $alias; break; }
            $catalogDeclaration = null;
            if ('products' === $collection['type'] && array() !== $collection['entities']) {
                foreach ($declarations as $index => $declaration) {
                    if ('entity_collection' !== ($declaration['kind'] ?? null) || 'products' !== ($declaration['type'] ?? null) || 'generic/products/v1' !== ($declaration['payload']['schema'] ?? null)) continue;
                    $catalogDeclaration = $declaration;
                    $collection['entities'] = $this->mergeCatalogProducts($declaration['payload']['entities'], $collection['entities'], $basePath, $productSlugs);
                    unset($declarations[$index], $keys[$entityKey]);
                    $declarations = array_values($declarations);
                    break;
                }
            }
            $sourcePath = $catalogDeclaration['source_path'] ?? $entryPath;
            if ( array() !== $collection['entities'] && ! isset($keys[$entityKey]) ) {
                $budget = RuntimeEntityManifest::declareCollection($declarations, $collection['type'], $collection['schema'], $collection['entities'], $sourcePath, isset($keys['dependency:' . $capability]) ? null : $capability);
                array_push($diagnostics, ...$budget['diagnostics']);
                if ( null === $budget['payload'] ) continue;
                $runtimeEntityRecords = array_merge($runtimeEntityRecords, $budget['records']);
                $promoted = $catalogDeclaration ?? array('kind' => 'entity_collection', 'type' => $collection['type'], 'source_path' => $sourcePath);
                $promoted['payload'] = $budget['payload'];
                unset($promoted['payload_hash'], $promoted['content_hash']);
                $declarations[] = $promoted;
                $keys[$entityKey] = true;
            }
            $dependencyKey = 'dependency:' . $capability;
            if ( isset($keys[$entityKey]) && ! isset($keys[$dependencyKey]) ) {
                $declarations[] = array('kind' => 'dependency', 'capability' => $capability, 'source_path' => $entryPath, 'required_for' => array($entityKey));
                $keys[$dependencyKey] = true;
            }
        }
        return RuntimeDeclarations::normalizeList($declarations);
    }

    /** Drop malformed optional currency without changing the rest of the row. */
    private function normalizeProductCurrency(array &$row, string $sourcePath, array &$diagnostics): void
    {
        if (array_key_exists('currency', $row) && (!is_string($row['currency']) || 1 !== preg_match('/^[A-Z]{3}$/D', $row['currency']))) {
            unset($row['currency']);
            $diagnostics[] = array('code' => 'product_currency_invalid', 'severity' => 'warning', 'source_path' => $sourcePath, 'message' => 'Dropped invalid product currency; expected an uppercase three-letter ISO 4217 code.');
        }
        foreach ($row['variants'] ?? array() as $index => $variant) {
            if (!is_array($variant)) continue;
            $this->normalizeProductCurrency($variant, $sourcePath, $diagnostics);
            $row['variants'][$index] = $variant;
        }
    }

    /**
     * Catalog commerce wins; detected rows retain all compiled page evidence.
     * Rows pointing at one source route are one product; slug is the fallback.
     */
    /** @param array<string,string> $renamed Absorbed row slug => the merged product's slug. */
    private function mergeCatalogProducts(array $catalog, array $detected, SourceBasePath $basePath = new SourceBasePath(), array &$renamed = array()): array
    {
        $products = array();
        $routes = array();
        foreach ($detected as $row) {
            $route = self::productRoute($row, $basePath);
            $slug = null !== $route && isset($routes[$route]) ? $routes[$route] : $row['slug'];
            if (isset($products[$slug])) {
                // A row named from the route's id yields to the one named from its title.
                $kept = $products[$slug];
                unset($products[$slug]);
                if (null !== $route && $kept['slug'] === basename($route)) list($kept, $row) = array($row, $kept);
                if ($row['slug'] !== $kept['slug']) $renamed[$row['slug']] = $kept['slug'];
                $bindings = array_merge($kept['bindings'] ?? array(), $row['bindings'] ?? array());
                $row = $kept + $row;
                if (array() !== $bindings) $row['bindings'] = $bindings;
            }
            $products[$row['slug']] = $row;
            if (null !== $route) $routes[$route] = $row['slug'];
        }
        $merged = array();
        foreach ($catalog as $row) {
            $route = self::productRoute($row, $basePath);
            $slug = null !== $route && isset($routes[$route], $products[$routes[$route]]) ? $routes[$route] : $row['slug'];
            if (isset($products[$slug])) {
                $product = $products[$slug];
                if ($row['slug'] !== $product['slug']) $renamed[$row['slug']] = $product['slug'];
                foreach (array('name', 'regular_price', 'sale_price', 'currency', 'description', 'sku', 'source_id', 'image', 'images', 'tags', 'variants', 'stock_status', 'category', 'categories', 'category_paths', 'brands', 'price_presentation', 'gallery') as $field) {
                    if (array_key_exists($field, $row)) $product[$field] = $row[$field];
                }
                $merged[] = $product;
                unset($products[$slug]);
            } else {
                $merged[] = $row;
            }
        }
        return array_merge($merged, array_values($products));
    }

    /** Case-insensitive site-local path without a trailing `/` or `/index.html`. */
    private static function productRoute(array $row, SourceBasePath $basePath): ?string
    {
        $url = $row['source_route'] ?? $row['url'] ?? null;
        $path = is_string($url) ? parse_url($basePath->localUrl($url), PHP_URL_PATH) : null;
        if (!is_string($path)) return null;
        $route = rtrim(preg_replace('~/index\.html$~i', '', rtrim(strtolower($path), '/')) ?? '', '/');
        return '' === $route ? null : $route;
    }
}
