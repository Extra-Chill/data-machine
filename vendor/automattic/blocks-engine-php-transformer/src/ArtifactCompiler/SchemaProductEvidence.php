<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Path\RouteSlug;
use Automattic\BlocksEngine\PhpTransformer\Path\SourceBasePath;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AlternateLanguageLinks;

/**
 * Provider-neutral schema.org `Product` and `ProductGroup` evidence read from JSON-LD in compiled
 * HTML documents (top-level, `@graph`, and `ItemList` -> `ListItem.item`). A product declared
 * without an offer takes the one the same document states for it in microdata.
 */
final class SchemaProductEvidence
{
    private const TRANSLATION_LIMIT = 8;
    private const TEXT_LIMITS = array('name' => 256, 'description' => 4096, 'source_path' => 256, 'url' => 2048);

    public static function productSlug(string $value): string
    {
        return RouteSlug::segment(trim($value));
    }

    public static function productPrice(mixed $value): string
    {
        if ( ! is_scalar($value) ) return '';
        $clean = preg_replace('/[^0-9.,]/', '', trim((string) $value)) ?? '';
        if ( '' === $clean ) return '';
        $commaCount = substr_count($clean, ',');
        $dotCount = substr_count($clean, '.');
        $decimal = '';
        if ( 0 < $commaCount && 0 < $dotCount ) $decimal = strrpos($clean, ',') > strrpos($clean, '.') ? ',' : '.';
        elseif ( 1 === $commaCount ) { $tail = strlen(substr($clean, (int) strrpos($clean, ',') + 1)); if ( 1 <= $tail && 2 >= $tail ) $decimal = ','; }
        elseif ( 1 === $dotCount ) { $tail = strlen(substr($clean, (int) strrpos($clean, '.') + 1)); if ( 1 <= $tail && 2 >= $tail ) $decimal = '.'; }
        if ( '' === $decimal ) return ltrim(preg_replace('/[^0-9]/', '', $clean) ?? '', '0') ?: '0';
        $parts = explode($decimal, $clean); $fraction = preg_replace('/[^0-9]/', '', (string) array_pop($parts)) ?? ''; $integer = ltrim(preg_replace('/[^0-9]/', '', implode('', $parts)) ?? '', '0') ?: '0';
        return strlen($fraction) > 2 ? number_format((float) ($integer . '.' . $fraction), 2, '.', '') : $integer . '.' . str_pad($fraction, 2, '0');
    }

    /**
     * Use the same qualified, deduplicated rows as the compiler's purchase join.
     *
     * @param array<int,mixed> $structuredData The document's `metadata.structured_data` records.
     */
    public static function hasSingleProduct(string $html, array $structuredData = array()): bool
    {
        return null !== self::singleProduct($html, $structuredData);
    }

    /**
     * The one product row a document declares, or null when it declares none
     * or several.
     *
     * @return array<string,mixed>|null
     */
    public static function singleProduct(string $html, array $structuredData = array()): ?array
    {
        $rows = self::rows(
            array(array('path' => 'index.html', 'content' => $html, 'metadata' => array('structured_data' => $structuredData))),
            self::productSlug(...),
            self::productPrice(...)
        );
        return 1 === count($rows) ? reset($rows) : null;
    }

    /**
     * @param array<int,mixed> $files Compiled files (`path`, `content`).
     * @param callable(string):string $slug
     * @param callable(mixed):string $price
     * @param array<int,array<string,mixed>> $diagnostics
     * @param array<string,string> $routes Source routes mapped to canonical product slugs.
     * @param array<string,list<string>> $pageProducts Canonical product slugs observed on each source page.
     * @param array<string,string> $detailPages Unambiguous detail source paths mapped to their product route (before deduplication).
     * @param string $entryRoot Directory of the entrypoint; page routes are relative to it.
     * @param SourceBasePath $basePath Deployment path that declared URLs carry and page routes do not.
     * @return array<string,array<string,mixed>> Product rows keyed by slug.
     */
    public static function rows(array $files, callable $slug, callable $price, array &$diagnostics = array(), array &$routes = array(), array &$pageProducts = array(), array &$detailPages = array(), string $entryRoot = '', array &$pageEvidence = array(), SourceBasePath $basePath = new SourceBasePath()): array
    {
        $entryRoot = trim($entryRoot, '/');
        $documents = array();
        $declared = array();
        foreach ($files as $file) {
            if (!is_array($file) || !is_string($file['path'] ?? null) || !is_string($file['content'] ?? null)) continue;
            // An inert script policy moves JSON-LD from the document into metadata.
            foreach ((array) ($file['metadata']['structured_data'] ?? array()) as $record) {
                if (is_array($record) && 'application/ld+json' === ($record['type'] ?? null) && is_array($record['data'] ?? null)) $declared[$file['path']][] = $record['data'];
            }
            if (isset($declared[$file['path']]) || false !== stripos($file['content'], 'ld+json')) $documents[$file['path']] = $file['content'];
        }
        ksort($documents, SORT_STRING);

        $entries = array();
        $alternates = array();
        $defaults = array();
        foreach ($documents as $path => $content) {
            $page = ltrim(self::pageRoute('/' . self::entryRelative($path, $entryRoot), $path, $entryRoot), '/');
            $links = array_filter(HtmlMarkupParser::htmlMarkupNodes($content), static fn(array $node): bool => 'link' === ($node['name'] ?? ''));
            foreach (AlternateLanguageLinks::declared(array_column($links, 'attributes')) as $alternate) {
                $target = ltrim(self::pageRoute($basePath->localUrl($alternate['href']), $path, $entryRoot), '/');
                $alternates[$page][] = $target;
                if ('x-default' === $alternate['hreflang']) $defaults[$target] = true;
            }
        }
        foreach ($documents as $path => $content) {
            $pagePath = self::routePath(self::entryRelative($path, $entryRoot));
            $canonicalPagePath = ltrim(self::pageRoute('/' . self::entryRelative($path, $entryRoot), $path, $entryRoot), '/');
            $language = '';
            $schemas = $declared[$path] ?? array();
            foreach (HtmlMarkupParser::htmlMarkupNodes($content) as $node) {
                if ('html' === ($node['name'] ?? null)) {
                    $lang = strtolower(trim($node['attributes']['lang'] ?? ''));
                    if (preg_match('/^[a-z]{2,8}(?:-[a-z0-9]{1,8})*$/D', $lang) && strlen($lang) <= 63) $language = $lang;
                }
                if ('rawtext' !== ($node['kind'] ?? null) || 'script' !== ($node['name'] ?? null)) continue;
                $type = strtolower(trim(explode(';', (string) ($node['attributes']['type'] ?? ''), 2)[0]));
                if ('application/ld+json' !== $type) continue;
                $schemas[] = json_decode($node['content'], true);
            }
            // Site evidence may follow the Product in another script or graph.
            $siteNames = array();
            foreach ($schemas as $schema) {
                foreach (self::typedNodes($schema, 'WebSite') as $site) {
                    $name = self::name($site['name'] ?? null);
                    if ('' !== $name) $siteNames[] = $name;
                }
            }
            $listing = false;
            foreach ($schemas as $schema) $listing = $listing || array() !== self::typedNodes($schema, 'ItemList');
            // A detail page may declare its product twice; both declarations are one product.
            $pageClaims = array();
            $microdataOffer = new MicrodataProductOffer($content);
            foreach ($schemas as $schema) {
                foreach (self::typedNodes($schema, 'Product') as $product) {
                    $product = $microdataOffer->complete($product);
                    if (!$listing) foreach ($pageClaims as $claimed) if (self::sameProduct($claimed, $product)) continue 2;
                    $pageClaims[] = $product;
                }
            }
            $pageProductNodes = $pageClaims;
            // Only narrow page ownership when there is an explicit self-routed claim.
            // Listings without one retain all their observed products.
            $claims = array_filter($pageClaims, static function (array $product) use ($path, $entryRoot, $canonicalPagePath, $basePath): bool {
                $url = self::declaredUrl($product);
                return '' === $url || ltrim(self::pageRoute($basePath->localUrl($url), $path, $entryRoot), '/') === $canonicalPagePath;
            });
            $hasSelfClaim = count($claims) > count(array_filter($claims, static fn (array $product): bool => '' === self::declaredUrl($product)));
            if ($hasSelfClaim) $pageClaims = $claims;
            foreach ($pageProductNodes as $product) {
                $row = self::row($product, $path, $pagePath, $slug, $price, $siteNames);
                if (null !== $row && isset($row[1]['_variants_undeclared'])) {
                    unset($row[1]['_variants_undeclared']);
                    $diagnostics[] = array('code' => 'product_variants_undeclared', 'severity' => 'warning', 'source_path' => $path, 'message' => 'ProductGroup variants lack declared, distinct attribute combinations.', 'slug' => $row[0]);
                }
                if (null === $row) continue;
                [$productSlug, $fields] = $row;
                $pageClaim = !$hasSelfClaim || in_array($product, $pageClaims, true);
                if ($pageClaim) $pageEvidence[$path] = $product;
                $tokens = array('slug:' . $productSlug);
                $identity = '';
                foreach (array('productGroupID', 'sku', '@id') as $key) {
                    $value = $product[$key] ?? null;
                    if (is_array($value)) $value = $value['value'] ?? null;
                    $value = self::name($value);
                    if ('' !== $value) { $identity = $key . ':' . $value; break; }
                }
                if ('' !== $identity) $tokens = array('id:' . $identity);
                $routeUrl = !isset($product['url']) && !isset($product['offers']['url']) ? '/' . self::entryRelative($path, $entryRoot) : $basePath->localUrl($fields['url'] ?? '/' . self::entryRelative($path, $entryRoot));
                $route = ltrim(self::pageRoute($routeUrl, $path, $entryRoot), '/');
                if (!$listing && 1 === count($pageClaims) && '' !== $pagePath && $route === $canonicalPagePath) $detailPages[$path] = '/' . $route;
                $hasRoute = isset($product['url']) || isset($product['offers']['url']) || in_array('ProductGroup', (array) ($product['@type'] ?? array()), true);
                if ($hasRoute) {
                    $tokens[] = 'route:' . $route;
                    foreach ($alternates[$route] ?? array() as $alternate) $tokens[] = 'route:' . $alternate;
                }
                $entries[] = array('page_claim' => $pageClaim, 'language' => $language, 'path' => $path, 'fields' => $fields, 'tokens' => $tokens, 'routes' => $hasRoute ? array($route) : array(), 'score' => (isset($defaults[$route]) ? 2 : 0) + ($route === $canonicalPagePath ? 1 : 0));
            }
        }
        // Connected components join stable identifiers and explicit language alternates.
        $groups = array();
        foreach ($entries as $entry) {
            $group = array('entries' => array($entry), 'tokens' => $entry['tokens']);
            do {
                $merged = false;
                foreach ($groups as $key => $existing) {
                    if (!array_intersect($group['tokens'], $existing['tokens'])) continue;
                    $group['entries'] = array_merge($group['entries'], $existing['entries']);
                    $group['tokens'] = array_unique(array_merge($group['tokens'], $existing['tokens']));
                    unset($groups[$key]);
                    $merged = true;
                }
            } while ($merged);
            $groups[] = $group;
        }
        $chosen = array();
        foreach ($groups as $group) {
            usort($group['entries'], static fn (array $a, array $b): int => $b['score'] <=> $a['score'] ?: strcmp($a['path'], $b['path']));
            foreach ($group['entries'] as &$entry) {
                foreach (self::TEXT_LIMITS as $field => $limit) {
                    if (isset($entry['fields'][$field])) $entry['fields'][$field] = mb_strcut($entry['fields'][$field], 0, $limit, 'UTF-8');
                }
            }
            unset($entry);
            $fields = $group['entries'][0]['fields'];
            $canonicalLanguage = $group['entries'][0]['language'];
            $translations = array();
            foreach ($group['entries'] as $entry) {
                $language = $entry['language'];
                // Language comes only from the document, never a URL or an alternate link.
                if ('' === $language || $language === $canonicalLanguage || isset($translations[$language]) || count($translations) >= self::TRANSLATION_LIMIT) continue;
                $translation = array();
                foreach (self::TEXT_LIMITS as $field => $_limit) {
                    if (isset($entry['fields'][$field]) && $entry['fields'][$field] !== ($fields[$field] ?? null)) $translation[$field] = $entry['fields'][$field];
                }
                if ($translation) $translations[$language] = $translation;
            }
            if ($translations) { ksort($translations, SORT_STRING); $fields['translations'] = $translations; }
            $chosen[$fields['slug']] = $fields;
            foreach ($group['entries'] as $entry) {
                foreach ($entry['routes'] as $route) $routes[$route] = $fields['slug'];
                $path = $entry['path'];
                if ($entry['page_claim'] && !in_array($fields['slug'], $pageProducts[$path] ?? array(), true)) $pageProducts[$path][] = $fields['slug'];
            }
        }
        ksort($chosen, SORT_STRING);
        return $chosen;
    }

    /**
     * Two declarations of one named product: the same `@id` once its query and
     * fragment are dropped, or the same offer. Fragment ids alone (`#p1`, `#p2`)
     * never merge differently named products.
     */
    private static function sameProduct(array $a, array $b): bool
    {
        $name = self::name($a['name'] ?? null);
        if ('' === $name || $name !== self::name($b['name'] ?? null)) return false;
        $id = static fn (array $product): string => is_string($product['@id'] ?? null) ? (string) preg_replace('/[?#].*$/s', '', trim($product['@id'])) : '';
        if ('' !== $id($a) && $id($a) === $id($b)) return true;
        $offer = static function (array $product): array {
            $offers = $product['offers'] ?? null;
            if (is_array($offers) && array_is_list($offers)) $offers = $offers[0] ?? null;
            if (!is_array($offers)) return array();
            return array(self::productPrice($offers['price'] ?? $offers['lowPrice'] ?? null), self::name($offers['priceCurrency'] ?? null));
        };
        return array() !== $offer($a) && $offer($a) === $offer($b);
    }

    /** Declared page used only to filter ownership claims, never product slugs or route tokens. */
    private static function declaredUrl(array $product): string
    {
        $offers = $product['offers'] ?? array();
        if (is_array($offers) && array_is_list($offers)) $offers = $offers[0] ?? array();
        $mainEntity = $product['mainEntityOfPage'] ?? '';
        if (is_array($mainEntity)) $mainEntity = $mainEntity['@id'] ?? $mainEntity['url'] ?? '';
        $id = $product['@id'] ?? '';
        // Bare identifiers are identity evidence, not declared page URLs.
        if (!is_string($id) || !preg_match('~^(?:https?://|/|\./|\.\./)~i', $id)) $id = '';
        foreach (array($product['url'] ?? '', is_array($offers) ? ($offers['url'] ?? '') : '', $mainEntity, $id) as $url) {
            if (is_string($url) && '' !== trim($url)) return trim($url);
        }
        return '';
    }

    /** @return array<int,array<string,mixed>> */
    private static function typedNodes(mixed $value, string $type): array
    {
        if (!is_array($value)) return array();
        $types = $value['@type'] ?? array();
        $accepted = 'Product' === $type ? array('Product', 'ProductGroup') : array($type);
        $found = (is_array($types) || is_string($types)) && array_intersect($accepted, (array) $types) ? array($value) : array();
        if (array_is_list($value)) foreach ($value as $child) $found = array_merge($found, self::typedNodes($child, $type));
        // hasVariant children belong to the group, never separate simple products.
        foreach (ArrayField::array($value, '@graph') as $child) $found = array_merge($found, self::typedNodes($child, $type));
        $mainEntity = $value['mainEntity'] ?? null;
        if (is_array($mainEntity) && !array_is_list($mainEntity)) $mainEntity = array($mainEntity);
        foreach (is_array($mainEntity) ? $mainEntity : array() as $child) $found = array_merge($found, self::typedNodes($child, $type));
        foreach (ArrayField::array($value, 'itemListElement') as $item) if (is_array($item)) $found = array_merge($found, self::typedNodes($item['item'] ?? null, $type));
        return $found;
    }

    /**
     * @param list<string> $siteNames
     * @return array{0:string,1:array<string,mixed>,2:string}|null
     */
    private static function row(array $product, string $path, string $pagePath, callable $slug, callable $price, array $siteNames): ?array
    {
        $offers = $product['offers'] ?? array();
        if (is_array($offers) && array_is_list($offers)) $offers = $offers[0] ?? array();
        if (!is_array($offers)) $offers = array();
        $spec = $offers['priceSpecification'] ?? array();
        if (is_array($spec) && (isset($spec['billingDuration']) || isset($spec['unitCode']) || isset($spec['referenceQuantity']))) return null;
        $regularPrice = $price('AggregateOffer' === ($offers['@type'] ?? null) ? ($offers['lowPrice'] ?? null) : ($offers['price'] ?? null));
        $salePrice = self::salePrice($offers, $regularPrice, $price);
        $isGroup = in_array('ProductGroup', (array) ($product['@type'] ?? array()), true);
        $variants = array();
        $variantImages = array();
        $declared = true;
        $combinations = array();
        if ($isGroup) {
            $children = $product['hasVariant'] ?? array();
            if (is_array($children) && !array_is_list($children)) $children = array($children);
            foreach (is_array($children) ? $children : array() as $child) {
                if (!is_array($child) || !in_array('Product', (array) ($child['@type'] ?? array()), true)) continue;
                $variantImages = array_merge($variantImages, self::images($child['image'] ?? null, self::name($child['name'] ?? null)));
                $variant = self::row($child, $path, $pagePath, $slug, $price, array());
                if (null === $variant) { $declared = false; continue; }
                $fields = $variant[1];
                $attributes = self::attributes($child, $product['variesBy'] ?? array(), $slug);
                $combination = array_column($attributes, 'value', 'key');
                ksort($combination, SORT_STRING);
                $identity = json_encode($combination);
                if (!$attributes || isset($combinations[$identity])) $declared = false;
                $combinations[$identity] = true;
                $variant = array_intersect_key($fields, array_flip(array('sku', 'regular_price', 'sale_price', 'currency', 'image')));
                $variant['stock_status'] = $fields['stock_status'] ?? 'instock';
                $variant['attributes'] = $attributes;
                $variants[] = $variant;
            }
            if ($variants) {
                $regularPrice = array_reduce($variants, static fn (string $lowest, array $variant): string => '' === $lowest || (float) $variant['regular_price'] < (float) $lowest ? $variant['regular_price'] : $lowest, '');
                $salePrice = '';
            }
        }
        $name = self::name($product['name'] ?? null);
        foreach ($siteNames as $siteName) {
            if (preg_match('/^(.+?)\s+[—–|·:-]\s+' . preg_quote($siteName, '/') . '\z/u', $name, $match) && '' !== trim($match[1])) {
                $name = trim($match[1]);
                break;
            }
        }
        if ('' === $name || '' === $regularPrice) return null;
        $url = is_string($product['url'] ?? null) ? $product['url'] : (ArrayField::string($offers, 'url'));
        if ('' === trim($url) && $isGroup) $url = '/' . $pagePath;
        $urlPath = (string) (parse_url($url, PHP_URL_PATH) ?: '');
        $segments = array_values(array_filter(explode('/', trim($urlPath, '/')), 'strlen'));
        if ($segments) $segments[] = (string) preg_replace('/\.html?$/i', '', (string) array_pop($segments));
        $productSlug = $slug(RouteSlug::slashedName($segments, $name) ?? ($segments ? (string) end($segments) : $name));
        if ('' === $productSlug) return null;
        $fields = array('name' => $name, 'slug' => $productSlug, 'regular_price' => $regularPrice, 'source_path' => $path);
        $fields['url'] = '' !== $url ? $url : '/' . $pagePath;
        if (array_key_exists('priceCurrency', $offers)) $fields['currency'] = $offers['priceCurrency'];
        if (is_string($product['description'] ?? null)) {
            $description = trim(strip_tags(html_entity_decode($product['description'], ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ('' !== $description) $fields['description'] = $description;
        }
        $category = $product['category'] ?? null;
        if (is_array($category)) $category = $category['name'] ?? null;
        if (is_string($category) && '' !== trim($category)) {
            // schema.org allows a `>`- or `/`-delimited path; the leaf names the product's category.
            $leaf = trim((string) preg_replace('~^.*[>/]~', '', html_entity_decode($category, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ('' !== $leaf) $fields['category'] = $leaf;
        }
        $image = $product['image'] ?? null;
        if (is_array($image) && array_is_list($image)) $image = $image[0] ?? null;
        if (is_array($image)) $image = $image['contentUrl'] ?? $image['url'] ?? null;
        if (is_string($image) && '' !== trim($image)) $fields['image'] = trim($image);
        if ('' !== $salePrice) $fields['sale_price'] = $salePrice;
        $stock = self::stock($offers['availability'] ?? null);
        if ('' !== $stock) $fields['stock_status'] = $stock;
        $sku = self::name($product['sku'] ?? null);
        // A group identifier is not inherently a merchant SKU. Only accept an
        // explicitly labelled PropertyValue, never guess from its spelling.
        $groupID = $product['productGroupID'] ?? null;
        if ($isGroup && '' === $sku && is_array($groupID) && 'sku' === strtolower(self::name($groupID['propertyID'] ?? $groupID['name'] ?? null))) $sku = self::name($groupID['value'] ?? null);
        if ('' !== $sku) $fields['sku'] = rawurldecode($sku);
        $images = self::images($product['image'] ?? null, $name);
        $images = array_merge($images, $variantImages);
        $unique = array();
        foreach ($images as $entry) if (!isset($unique[$entry['src']])) $unique[$entry['src']] = $entry;
        // A single legacy Product image keeps its existing representation.
        if ($unique && ($isGroup || count($unique) > 1)) {
            $fields['images'] = array_values($unique);
            $fields['image'] = $fields['images'][0]['src'];
        }
        $keywords = $product['keywords'] ?? array();
        if (is_string($keywords)) $keywords = explode(',', $keywords);
        $tags = array();
        foreach (is_array($keywords) ? $keywords : array() as $keyword) {
            $tag = self::name($keyword);
            if ('' !== $tag && !in_array($tag, $tags, true)) $tags[] = $tag;
        }
        if ($tags) $fields['tags'] = $tags;
        if ($isGroup) {
            $attributes = $variants[0]['attributes'] ?? array();
            // An undeclared default title is a placeholder, not a shopper choice.
            // Never discard real attributes or an explicitly declared variation axis.
            $defaultTitle = empty($product['variesBy']) && 1 === count($attributes)
                && 'title' === $attributes[0]['key'] && 'default-title' === $attributes[0]['value'];
            if (1 === count($variants) && (!$attributes || $defaultTitle)) {
                foreach (array('sku', 'regular_price', 'sale_price', 'currency', 'stock_status') as $field) {
                    unset($fields[$field]);
                    if (isset($variants[0][$field])) $fields[$field] = $variants[0][$field];
                }
            } elseif ($variants && $declared) $fields['variants'] = $variants;
            else $fields['_variants_undeclared'] = true;
        }
        return array($productSlug, $fields, self::routePath($urlPath));
    }

    /** @return list<array{src:string,alt:string}> */
    private static function images(mixed $value, string $alt): array
    {
        if (!is_array($value) || !array_is_list($value)) $value = array($value);
        $images = array();
        foreach ($value as $image) {
            $src = is_array($image) ? ($image['contentUrl'] ?? $image['url'] ?? null) : $image;
            if (is_string($src) && '' !== trim($src)) $images[] = array('src' => trim($src), 'alt' => is_array($image) ? self::name($image['caption'] ?? $image['name'] ?? $alt) : $alt);
        }
        return $images;
    }

    /** Extract only explicit list/strikethrough prices, leaving ordinary offers unchanged. */
    private static function salePrice(array $offers, string &$regular, callable $price): string
    {
        $specs = $offers['priceSpecification'] ?? array();
        if (!is_array($specs)) return '';
        if (!array_is_list($specs)) $specs = array($specs);
        foreach ($specs as $spec) {
            if (!is_array($spec)) continue;
            $type = preg_replace('~^https?://schema.org/~', '', self::name($spec['priceType'] ?? null));
            if (!in_array($type, array('StrikethroughPrice', 'ListPrice'), true)) continue;
            $list = $price($spec['price'] ?? null);
            if ('' !== $list && '' !== $regular && (float) $list > (float) $regular) {
                $sale = $regular;
                $regular = $list;
                return $sale;
            }
        }
        return '';
    }

    private static function stock(mixed $value): string
    {
        $value = preg_replace('~^https?://schema.org/~', '', self::name($value));
        if (in_array($value, array('InStock', 'LimitedAvailability', 'PreOrder', 'BackOrder'), true)) return 'instock';
        if (in_array($value, array('OutOfStock', 'SoldOut', 'Discontinued'), true)) return 'outofstock';
        return '';
    }

    /** @return list<array{key:string,label:string,value:string,value_label:string}> */
    private static function attributes(array $product, mixed $variesBy, callable $slug): array
    {
        $properties = $product['additionalProperty'] ?? array();
        if (!is_array($properties)) $properties = array();
        if (!array_is_list($properties)) $properties = array($properties);
        $attributeOrder = array();
        foreach (is_array($variesBy) ? $variesBy : array($variesBy) as $property) {
            $key = preg_replace('~^https?://schema.org/~', '', self::name($property));
            $attributeOrder[] = $slug($key);
            if (in_array($key, array('size', 'color', 'material', 'pattern'), true) && isset($product[$key])) {
                $properties[] = array('@type' => 'PropertyValue', 'name' => ucfirst($key), 'value' => $product[$key]);
            }
        }
        $attributes = array();
        foreach ($properties as $property) {
            if (!is_array($property) || !in_array('PropertyValue', (array) ($property['@type'] ?? array()), true)) continue;
            $label = self::name($property['name'] ?? null);
            $value = self::name($property['value'] ?? null);
            $key = $slug($label);
            $valueSlug = $slug($value);
            if ('' !== $key && '' !== $valueSlug) $attributes[$key] = array('key' => $key, 'label' => $label, 'value' => $valueSlug, 'value_label' => $value);
        }
        $ordered = array();
        foreach ($attributeOrder as $key) {
            if (!isset($attributes[$key])) continue;
            $ordered[] = $attributes[$key];
            unset($attributes[$key]);
        }
        return array_merge($ordered, array_values($attributes));
    }

    private static function name(mixed $value): string
    {
        return is_scalar($value) ? trim(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    }

    /** Resolve a source URL against the containing captured document. */
    public static function urlRoute(string $url, string $source): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
        if (!str_starts_with($path, '/') && !parse_url($url, PHP_URL_HOST)) $path = dirname($source) . '/' . $path;
        $parts = array();
        foreach (explode('/', $path) as $part) {
            if ('..' === $part) array_pop($parts);
            elseif ('' !== $part && '.' !== $part) $parts[] = $part;
        }
        return self::routePath(implode('/', $parts));
    }

    /** Normalize links and captured paths to the plan's entry-root-relative route. */
    public static function pageRoute(string $url, string $source, string $entryRoot): string
    {
        $relativeSource = self::entryRelative($source, $entryRoot);
        $route = self::urlRoute($url, $relativeSource);
        return '/' . implode('/', array_map(static function (string $segment): string {
            $decoded = rawurldecode($segment);
            // Page ownership uses public slugs, not product identifiers. Keep
            // the existing ASCII evidence spelling, including escaped punctuation.
            if (preg_match('/[\x80-\xff]/', $decoded) && preg_match('//u', $decoded) && !preg_match('~[/\\\\\x00]~', $decoded)) {
                return RouteSlug::publicSegment($decoded);
            }
            return self::productSlug($segment);
        }, explode('/', $route)));
    }

    /** Source path relative to the entrypoint directory. */
    private static function entryRelative(string $path, string $entryRoot): string
    {
        return '' !== $entryRoot && str_starts_with($path, $entryRoot . '/') ? substr($path, strlen($entryRoot) + 1) : $path;
    }

    /** Route-like path: no slashes at the ends, no `.html` extension, no trailing `index`. */
    private static function routePath(string $path): string
    {
        $path = preg_replace('~\.html?$~i', '', trim($path, '/')) ?? '';
        return trim(preg_replace('~(^|/)index$~', '', $path) ?? '', '/');
    }
}
