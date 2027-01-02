<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use InvalidArgumentException;

/** Owns navigation content sharing and exact document occurrences. */
final class NavigationEntityProjection
{
    public const REFERENCE_CONTRACT = 'explicit_refs/v1';

    /** The generated classes that place, box and colour a submenu and its arrow. */
    private const SUBMENU_STRUCTURE = '/^blocks-engine-(?:submenu-icon-|clipped-submenu$|navigation-(?:panel-(?:place|box)-|submenu-background-|in-flow-|section-open-))/D';

    /** Reference metadata: each item's own presentation, in document order. */
    public const ITEMS_KEY = 'blocksEngineNavigationItems';

    /** Entity item metadata: the place of the item's recorded presentation in those lists. */
    public const ITEM_KEY = 'blocksEngineNavigationItem';

    private const ITEM_PATTERN = '/<!--\s*wp:navigation-(?:link|submenu)\s+(\{.*?\})\s*(\/)?-->/s';

    /**
     * Shell frames are template chrome hoisted out of the pages before this
     * runs, and route templates already hold a post's chrome around its
     * content: their navigation is factored like that of parts and pages.
     *
     * @param array<string,array{opening:string,closing:string,shells:list<string>}> $frames
     * @param array<string,string> $templates Template markup by slug.
     * @return array{pages:array,parts:array,menus:array,frames:array,templates:array<string,string>}
     */
    public static function project(array $pages, array $parts, array $menus, array $declarations = array(), array $records = array(), array $frames = array(), array $templates = array()): array
    {
        $clusters = array();
        $protected = self::bindingRanges($declarations, $records);
        $frameDocuments = array();
        foreach ($frames as $slug => $frame) foreach (array('opening', 'closing') as $edge) {
            $frameDocuments[] = array('source_path' => 'wordpress-site-plan/templates/' . $slug . '.html', 'canonical_block_markup' => $frame[$edge], 'slug' => $slug, 'edge' => $edge);
        }
        $templateDocuments = array();
        foreach ($templates as $slug => $markup) $templateDocuments[$slug] = array('source_path' => 'wordpress-site-plan/templates/' . $slug . '.html', 'canonical_block_markup' => $markup);
        foreach (array('part' => $parts, 'page' => $pages, 'frame' => $frameDocuments, 'template' => $templateDocuments) as $kind => $documents) {
            foreach ($documents as $index => $document) {
                $source = (string) ($document['source_path'] ?? '');
                $markup = (string) ($document['canonical_block_markup'] ?? '');
                foreach (self::navigationBlocks($markup) as $block) {
                    // Provider-owned ancestors and descendants keep their exact
                    // anchors. Unrelated navigation in the same document can share.
                    // A dialog owns placement, not navigation content. Factor
                    // its items without moving the host out of that shell;
                    // the reference retains host attributes and item subjects.
                    if (self::overlapsBinding($block, $protected[$source] ?? array())) continue;
                    $inner = self::normalizeLabels(RestingNavigation::markup($block['inner']));
                    $identity = self::contentIdentity($inner);
                    $clusters[$identity][] = array(
                        'kind' => $kind, 'index' => $index, 'block' => $block,
                        'inner' => $inner, 'captured_inner' => $block['inner'], 'source_path' => $source,
                        'area' => (string) ($document['area'] ?? ''),
                        'title' => 'part' === $kind ? (string) ($document['title'] ?? 'Navigation') : 'Navigation',
                    );
                }
            }
        }
        if (array() === $clusters) return array('pages' => $pages, 'parts' => $parts, 'menus' => $menus, 'frames' => $frames, 'templates' => $templates);

        $folded = self::foldSubsets($clusters);
        $entities = array();
        $usedSlugs = array();
        $replacements = array();
        foreach ($clusters as $contentIdentity => $occurrences) {
            usort($occurrences, static fn(array $left, array $right): int =>
                ('header' === $left['area'] ? 0 : 1) <=> ('header' === $right['area'] ? 0 : 1)
                ?: ('part' === $left['kind'] ? 0 : 1) <=> ('part' === $right['kind'] ? 0 : 1)
                // Chrome renders on every route, so its copy keeps the recorded translation links.
                ?: str_contains($right['inner'], AlternateLanguageLinks::LINKS_KEY) <=> str_contains($left['inner'], AlternateLanguageLinks::LINKS_KEY)
                ?: strcmp($left['source_path'], $right['source_path'])
                ?: $left['block']['offset'] <=> $right['block']['offset']);
            $canonical = $occurrences[0];
            $title = trim($canonical['title']) ?: 'Navigation';
            $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $title), '-')) ?: 'navigation';
            if (isset($usedSlugs[$slug])) $slug .= '-' . substr($contentIdentity, 0, 16);
            $usedSlugs[$slug] = true;
            $identity = hash('sha256', 'navigation:' . $contentIdentity);
            $token = 'navigation-' . substr($identity, 0, 16);
            $markup = self::sharedItemClasses($occurrences);
            // Before a subset supplies the shared items, this cluster's own
            // copy is the presentation its references fell back to.
            $unfolded = self::itemPresentation($markup);
            if (isset($folded[$contentIdentity])) $markup = self::withPreferredSubsetItems($markup, $canonical, $folded[$contentIdentity]);
            $replacedItems = $markup !== self::sharedItemClasses($occurrences);
            $references = array_merge($occurrences, $folded[$contentIdentity] ?? array());
            $typography = array_map(static fn(array $occurrence): array => self::entityTypography($occurrence, $canonical), $references);
            $markup = self::withSharedTypography($markup, $typography);
            $sharedTypography = self::itemTypography($markup);
            $entities[] = array(
                'kind' => 'menu', 'source_path' => $canonical['source_path'],
                'target_slug' => $slug, 'title' => $title,
                'source_relation' => 'navigation_entity', 'order' => count($entities),
                'items' => $canonical['block']['items'], 'block_markup' => $markup,
                'token' => $token, 'reconciliation_identity' => $identity,
            );
            $shared = self::itemPresentation($markup);
            $sharedSections = self::currentSections($markup);
            $recorded = false;
            foreach ($references as $reference => $occurrence) {
                $attrs = $occurrence['block']['attrs'];
                $attrs['ref'] = WordPressSitePlan::NAVIGATION_TOKEN_PREFIX . $token . '}}';
                // The entity holds one copy of each item's presentation. A
                // reference whose items present differently renders its own.
                $own = self::itemPresentation($occurrence['inner']);
                $ownTypography = array_filter(array_map(static fn(?array $item, ?array $common): array => array_diff_key($item ?? array(), $common ?? array()), $typography[$reference], $sharedTypography));
                // One placement can paint a submenu's parent on the pages the
                // submenu holds (a phone menu) where another leaves it at rest.
                $ownSections = self::currentSections($occurrence['inner']);
                if (isset($occurrence['folded'])) $ownSections = self::subsetPresentation($ownSections, self::contentItems($occurrence['inner']), self::contentItems($canonical['inner']));
                $ownSections = array_filter($ownSections, static fn(array $item, int $position): bool => isset($item['section']) && $item !== ($sharedSections[$position] ?? null), ARRAY_FILTER_USE_BOTH);
                if ($own !== $shared || isset($occurrence['folded']) || array() !== $ownTypography || array() !== $ownSections) {
                    $own = self::withCapturedCurrentState($own, $occurrence['captured_inner'], 'page' === $occurrence['kind']);
                    if (isset($occurrence['folded'])) $own = self::subsetPresentation($own, self::contentItems($occurrence['inner']), self::contentItems($canonical['inner']));
                    elseif ($replacedItems) $own = self::withUnfoldedEntityState($own, $unfolded);
                    $own = self::withEntityLabels($own, $occurrence['inner'], $markup);
                    $own = self::withSubmenuStructure($own);
                    foreach ($ownTypography as $position => $item) $own[$position]['typography'] = $item;
                    foreach ($ownSections as $position => $item) $own[$position] += $item;
                    $attrs['metadata'][self::ITEMS_KEY] = $own;
                    $recorded = true;
                }
                $replacements[$occurrence['kind']][$occurrence['index']][] = array(
                    'offset' => $occurrence['block']['offset'], 'length' => $occurrence['block']['length'],
                    'markup' => '<!-- wp:navigation ' . BlockAttributes::encode($attrs, JSON_THROW_ON_ERROR) . ' /-->',
                );
            }
            if ($recorded) $entities[array_key_last($entities)]['block_markup'] = self::withItemPlaces($markup);
        }
        self::replaceOccurrences($pages, $replacements['page'] ?? array());
        self::replaceOccurrences($parts, $replacements['part'] ?? array());
        self::replaceOccurrences($frameDocuments, $replacements['frame'] ?? array());
        self::replaceOccurrences($templateDocuments, $replacements['template'] ?? array());
        foreach ($frameDocuments as $document) $frames[$document['slug']][$document['edge']] = $document['canonical_block_markup'];
        return array('pages' => $pages, 'parts' => $parts, 'menus' => $entities, 'frames' => $frames, 'templates' => array_map(static fn(array $document): string => $document['canonical_block_markup'], $templateDocuments));
    }

    /**
     * The menus a markup renders: a factored host by its entity reference, an
     * inline menu by its content identity. Projections that keep one copy of
     * repeated markup compare these so a copy is dropped only when the kept
     * copy renders the same menus.
     *
     * @return array<string,true>
     */
    public static function renderedMenus(string $markup): array
    {
        $menus = array();
        if (!str_contains($markup, 'wp:navigation')) return $menus;
        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup))->ranges() as $range) {
            $block = substr($markup, $range['offset'], $range['length']);
            if (!preg_match('/^<!--\s*wp:navigation(?:\s+(\{.*?\}))?\s*(\/)?-->/s', $block, $opening)) continue;
            $attrs = isset($opening[1]) && '' !== $opening[1] ? json_decode($opening[1], true) : array();
            if (!is_array($attrs)) continue;
            if (is_string($attrs['ref'] ?? null)) {
                $menus['ref:' . $attrs['ref']] = true;
                continue;
            }
            $end = strrpos($block, '<!-- /wp:navigation');
            if (isset($opening[2]) || false === $end) continue;
            $inner = substr($block, strlen($opening[0]), $end - strlen($opening[0]));
            if (0 === self::itemCount($inner)) continue;
            $menus['content:' . self::contentIdentity(RestingNavigation::markup($inner))] = true;
        }
        return $menus;
    }

    /** Apply only recognized positions, without another content match. */
    private static function replaceOccurrences(array &$documents, array $replacements): void
    {
        foreach ($replacements as $index => $edits) {
            usort($edits, static fn(array $left, array $right): int => $right['offset'] <=> $left['offset']);
            $markup = $documents[$index]['canonical_block_markup'];
            foreach ($edits as $edit) $markup = substr($markup, 0, $edit['offset']) . $edit['markup'] . substr($markup, $edit['offset'] + $edit['length']);
            $documents[$index]['canonical_block_markup'] = $markup;
            $documents[$index]['content_hash'] = WordPressSitePlan::contentHash($markup);
        }
    }

    private static function bindingRanges(array $declarations, array $records): array
    {
        $ranges = array();
        foreach ($declarations as $declaration) {
            $payload = $declaration['payload'] ?? array();
            $entities = RuntimeEntityManifest::SCHEMA === ($payload['schema'] ?? null)
                ? RuntimeEntityManifest::resolve($payload, $records) : ($payload['entities'] ?? array());
            foreach ($entities as $entity) foreach ($entity['bindings'] ?? array() as $binding) {
                if (is_string($binding['source_path'] ?? null) && is_array($binding['position'] ?? null)) $ranges[$binding['source_path']][] = $binding['position'];
            }
        }
        return $ranges;
    }

    private static function overlapsBinding(array $block, array $ranges): bool
    {
        foreach ($ranges as $range) if ($block['offset'] < $range['offset'] + $range['length'] && $range['offset'] < $block['offset'] + $block['length']) return true;
        return false;
    }

    private static function itemCount(string $markup): int
    {
        return preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)(?=[\s{\/])/', $markup);
    }

    /** Ordered item semantics, not source carriers or placement presentation. */
    private static function contentIdentity(string $markup): string
    {
        return hash('sha256', json_encode(self::contentItems($markup), JSON_THROW_ON_ERROR));
    }

    /** The same ordered semantic tuples drive identity and top-level folding. */
    private static function contentItems(string $markup): array
    {
        $items = static function (array $blocks) use (&$items): array {
            $result = array();
            foreach ($blocks as $block) {
                $attrs = $block['attrs'] ?? array();
                $children = $items($block['innerBlocks'] ?? array());
                if (in_array($block['blockName'] ?? '', array('core/navigation-link', 'core/navigation-submenu'), true)) {
                    $result[] = array(
                        'block' => $block['blockName'],
                        // Artwork is source structure, not interchangeable
                        // presentation. Equal destinations do not make a header
                        // icon and a content sprite the same navigation item.
                        ... (isset($attrs['metadata']['blocksEngineNavigationAnchor']['svg']) ? array(
                            'artwork' => preg_replace('/\sblocks-engine-[a-z0-9-]+/', '', (string) $attrs['metadata']['blocksEngineNavigationAnchor']['svg']),
                            'artworkCarrier' => preg_replace('/(?:^|\s)blocks-engine-[a-z0-9-]+/', '', (string) ($attrs['className'] ?? '')),
                        ) : array()),
                        'label' => self::labelText((string) ($attrs['label'] ?? '')),
                        'url' => (string) ($attrs['url'] ?? ''),
                        'kind' => (string) ($attrs['kind'] ?? 'custom'),
                        'type' => (string) ($attrs['type'] ?? ''),
                        'opensInNewTab' => (bool) ($attrs['opensInNewTab'] ?? false),
                        'rel' => (string) ($attrs['rel'] ?? ''),
                        'children' => $children,
                    );
                } else {
                    array_push($result, ...$children);
                }
            }
            return $result;
        };
        return $items((new Runtime())->parseBlocks($markup));
    }

    /**
     * A reference renders the entity's label unless it records its own. Where
     * the entity label carries markup the reference's plain label lacks (the
     * entity's canonical occurrence wraps labels in its own spans), record the
     * reference's label so the runtime restores it while the text still matches.
     */
    private static function withEntityLabels(array $presentation, string $inner, string $entity): array
    {
        $labels = static function (string $markup): array {
            preg_match_all(self::ITEM_PATTERN, $markup, $matches);
            return array_map(static fn(string $json): ?string => is_string((json_decode($json, true) ?: array())['label'] ?? null) ? (json_decode($json, true) ?: array())['label'] : null, $matches[1]);
        };
        $own = $labels($inner);
        $shared = $labels($entity);
        $position = 0;
        foreach ($presentation as $index => $item) {
            if (!empty($item['omit'])) continue;
            $label = $own[$position++] ?? null;
            if (null === $label || isset($item['label'])) continue;
            if (!in_array($label, $shared, true)) $presentation[$index]['label'] = $label;
        }
        return $presentation;
    }

    /**
     * Items whose recorded presentation is the one this reference's own
     * entity held before a preferred subset supplied the shared items. The
     * runtime renders those in either state, as the unfolded entity did,
     * instead of falling back to the other placement's items.
     */
    private static function withUnfoldedEntityState(array $presentation, array $unfolded): array
    {
        foreach ($presentation as $position => $item) {
            $bare = $item;
            unset($bare['current']);
            if (($unfolded[$position] ?? null) === $bare) $presentation[$position]['entity'] = true;
        }
        return $presentation;
    }

    /**
     * A folded subset placed ahead of the wider menu (the header's own
     * desktop menu ahead of its overlay) supplies the entity's copy of the
     * items it shares, so its references present exactly as an unfolded
     * entity would and only the wider placement records its own items. The
     * runtime gives an item served in another state than it was captured the
     * entity's presentation, which must therefore be the preferred
     * placement's. Only flat item lists are rewritten.
     */
    private static function withPreferredSubsetItems(string $markup, array $canonical, array $folded): string
    {
        $rank = static fn(array $occurrence): array => array(
            'header' === $occurrence['area'] ? 0 : 1, 'part' === $occurrence['kind'] ? 0 : 1,
            $occurrence['source_path'], $occurrence['block']['offset'],
        );
        usort($folded, static fn(array $left, array $right): int => $rank($left) <=> $rank($right));
        if ($rank($folded[0]) >= $rank($canonical)) return $markup;
        $narrowItems = self::contentItems($folded[0]['inner']);
        $narrow = array_values(array_filter($folded, static fn(array $occurrence): bool => self::contentItems($occurrence['inner']) === $narrowItems));
        $narrowMarkup = self::sharedItemClasses($narrow);
        $wideItems = self::contentItems($markup);
        preg_match_all(self::ITEM_PATTERN, $markup, $wide, PREG_OFFSET_CAPTURE);
        preg_match_all(self::ITEM_PATTERN, $narrowMarkup, $own);
        $flat = static fn(array $items): bool => array() === array_filter($items, static fn(array $item): bool => array() !== $item['children']);
        if (!$flat($wideItems) || !$flat($narrowItems) || count($wide[0]) !== count($wideItems) || count($own[0]) !== count($narrowItems)) return $markup;
        $position = 0;
        $replacements = array();
        foreach ($wideItems as $index => $item) {
            if ($item !== ($narrowItems[$position] ?? null)) continue;
            $replacements[] = array($wide[0][$index][1], strlen($wide[0][$index][0]), $own[0][$position++]);
        }
        if ($position !== count($narrowItems)) return $markup;
        foreach (array_reverse($replacements) as [$offset, $length, $replacement]) $markup = substr_replace($markup, $replacement, $offset, $length);
        return $markup;
    }

    /**
     * Fold only strict top-level subsequences with a shared document witness.
     * Every omitted extra must name a route-independent destination: a
     * fragment link resolves against the serving document (route links
     * rewrite it per route), so it is no stable identity to omit by, and
     * dialog chrome carrying in-page anchors keeps its own entity.
     */
    private static function foldSubsets(array &$clusters): array
    {
        $items = array();
        foreach ($clusters as $identity => $occurrences) $items[$identity] = self::contentItems($occurrences[0]['inner']);
        $targets = array();
        foreach ($clusters as $identity => $occurrences) {
            if (count($items[$identity]) < 2) continue;
            foreach ($clusters as $candidate => $wider) {
                if (count($items[$identity]) >= count($items[$candidate])) continue;
                if (isset($targets[$identity]) && count($items[$targets[$identity]]) <= count($items[$candidate])) continue;
                $position = 0;
                $stable = true;
                foreach ($items[$candidate] as $item) {
                    if ($item === ($items[$identity][$position] ?? null)) ++$position;
                    elseif (str_contains($item['url'], '#')) $stable = false;
                }
                if (!$stable || $position !== count($items[$identity])) continue;
                foreach ($occurrences as $left) foreach ($wider as $right) {
                    if ($left['kind'] === $right['kind'] && $left['index'] === $right['index']) {
                        $targets[$identity] = $candidate;
                        break 2;
                    }
                }
            }
        }
        $folded = array();
        foreach ($targets as $identity => $target) {
            while (isset($targets[$target])) $target = $targets[$target];
            foreach ($clusters[$identity] as $occurrence) {
                $occurrence['folded'] = true;
                $folded[$target][] = $occurrence;
            }
        }
        foreach ($targets as $identity => $target) unset($clusters[$identity]);
        return $folded;
    }

    /** Align flattened presentation with the wider menu, omitting whole subtrees. */
    private static function subsetPresentation(array $own, array $narrow, array $wide): array
    {
        $size = static function (array $item) use (&$size): int {
            return 1 + array_sum(array_map($size, $item['children']));
        };
        $result = array();
        $position = 0;
        $offset = 0;
        foreach ($wide as $item) {
            if ($item === ($narrow[$position] ?? null)) {
                $length = $size($item);
                array_push($result, ...array_slice($own, $offset, $length));
                $offset += $length;
                ++$position;
            } else {
                // Not `url`: block attribute URLs are validated and rewritten as browser references.
                $result[] = array('omit' => true, 'label' => $item['label'], 'omitUrl' => $item['url']);
                // Descendants count toward the edit guard, but are removed with their parent.
                for ($i = 1; $i < $size($item); ++$i) $result[] = array('omit' => true);
            }
        }
        return $result;
    }

    /**
     * Source item classes mean what their own page's stylesheet says, so the
     * shared entity keeps only the classes every reference's item carries.
     * Document-seeded engine markers stay canonical. Each reference also keeps
     * its own navigation subject markers: its item rules are scoped by its
     * navigation instance, so they bind only inside that reference.
     */
    private static function sharedItemClasses(array $occurrences): string
    {
        $pattern = self::ITEM_PATTERN;
        $classes = static function (array $attrs): array {
            return array(
                preg_split('/\s+/', trim((string) ($attrs['className'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: array(),
                preg_split('/\s+/', trim((string) ($attrs['metadata']['blocksEngineNavigationAnchor']['className'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: array(),
            );
        };
        $isSubject = static fn(string $token): bool => 1 === preg_match('/^blocks-engine-navigation-(?:item|anchor|box)-[a-f0-9]{12}-\d+$/D', $token);
        $shared = null;
        $subjects = array();
        foreach ($occurrences as $occurrence) {
            preg_match_all($pattern, $occurrence['inner'], $matches);
            $items = array_map(static fn(string $json): array => $classes(json_decode($json, true) ?: array()), $matches[1]);
            foreach ($items as $position => $item) {
                foreach (array(0, 1) as $side) foreach (array_filter($item[$side], $isSubject) as $token) $subjects[$position][$side][$token] = true;
            }
            $shared = null === $shared ? $items : array_map(static fn(array $left, array $right): array => array(
                array_intersect($left[0], $right[0] ?? array()), array_intersect($left[1], $right[1] ?? array()),
            ), $shared, $items);
        }
        $keep = static fn(array $tokens, array $common, array $own): string => implode(' ', array_unique(array_merge(array_filter($tokens, static fn(string $token): bool =>
            in_array($token, $common, true) || EngineMarker::isSpecificityShim($token) || 1 === preg_match('/^blocks-engine-[a-z0-9-]+-[a-f0-9]{12}-\d+$/D', $token)), array_keys($own))));
        $position = 0;
        return preg_replace_callback($pattern, static function (array $match) use ($classes, $keep, $shared, $subjects, &$position): string {
            $own = $subjects[$position] ?? array();
            $common = $shared[$position++] ?? array(array(), array());
            $attrs = json_decode($match[1], true);
            if (!is_array($attrs)) return $match[0];
            $before = $classes($attrs);
            $item = $keep($before[0], $common[0], $own[0] ?? array());
            $anchor = $keep($before[1], $common[1], $own[1] ?? array());
            if ($item === implode(' ', $before[0]) && $anchor === implode(' ', $before[1])) return $match[0];
            if ('' === $item) unset($attrs['className']); else $attrs['className'] = $item;
            if (isset($attrs['metadata']['blocksEngineNavigationAnchor']['className'])) $attrs['metadata']['blocksEngineNavigationAnchor']['className'] = $anchor;
            return str_replace($match[1], BlockAttributes::encode($attrs, JSON_THROW_ON_ERROR), $match[0]);
        }, $occurrences[0]['inner']) ?? $occurrences[0]['inner'];
    }

    /** @return list<array<string,mixed>> Each item's own typography support values, in document order. */
    private static function itemTypography(string $markup): array
    {
        preg_match_all(self::ITEM_PATTERN, $markup, $matches);
        return array_map(static function (string $json): array {
            $typography = (json_decode($json, true) ?: array())['style']['typography'] ?? null;
            return is_array($typography) ? $typography : array();
        }, $matches[1]);
    }

    /**
     * An occurrence's item typography by entity position. A folded menu says
     * nothing about the wider menu's extra items, which it omits.
     *
     * @return list<array<string,mixed>|null>
     */
    private static function entityTypography(array $occurrence, array $canonical): array
    {
        $own = self::itemTypography($occurrence['inner']);
        if (!isset($occurrence['folded'])) return $own;
        $aligned = self::subsetPresentation(
            array_map(static fn(array $item): array => array('typography' => $item), $own),
            self::contentItems($occurrence['inner']),
            self::contentItems($canonical['inner'])
        );
        return array_map(static fn(array $item): ?array => $item['typography'] ?? null, $aligned);
    }

    /**
     * The shared entity states only the typography all its references agree
     * on: an item's inline value would otherwise restyle every other menu
     * that lists the same links. Each reference records the rest of its own.
     *
     * @param list<list<array<string,mixed>|null>> $references
     */
    private static function withSharedTypography(string $markup, array $references): string
    {
        $position = 0;
        return preg_replace_callback(self::ITEM_PATTERN, static function (array $match) use ($references, &$position): string {
            $stated = array_filter(array_column($references, $position++), 'is_array');
            $attrs = json_decode($match[1], true);
            if (!is_array($attrs) || !is_array($attrs['style']['typography'] ?? null)) return $match[0];
            $common = array_filter($attrs['style']['typography'], static fn(mixed $value, string $name): bool =>
                array() === array_filter($stated, static fn(array $own): bool => ($own[$name] ?? null) !== $value), ARRAY_FILTER_USE_BOTH);
            if ($common === $attrs['style']['typography']) return $match[0];
            $attrs['style']['typography'] = $common;
            if (array() === $common) unset($attrs['style']['typography']);
            if (array() === $attrs['style']) unset($attrs['style']);
            return str_replace($match[1], BlockAttributes::encode($attrs, JSON_THROW_ON_ERROR), $match[0]);
        }, $markup) ?? $markup;
    }

    /**
     * Item classes and anchor presentation, in document order: the order
     * NavigationReferenceItemsRuntime visits the entity's rendered items.
     *
     * @return list<array{className?:string,blocksEngineNavigationAnchor?:array}>
     */
    private static function itemPresentation(string $markup): array
    {
        preg_match_all(self::ITEM_PATTERN, $markup, $matches);
        return array_map(static function (string $json): array {
            $attrs = json_decode($json, true) ?: array();
            $class = trim((string) ($attrs['className'] ?? ''));
            $anchor = $attrs['metadata']['blocksEngineNavigationAnchor'] ?? null;
            // Label markup carries the label's own style subjects; plain text is content only.
            $label = is_string($attrs['label'] ?? null) && str_contains($attrs['label'], '<') ? $attrs['label'] : null;
            return ('' === $class ? array() : array('className' => $class))
                + (is_array($anchor) ? array('blocksEngineNavigationAnchor' => $anchor) : array())
                + (null === $label ? array() : array('label' => $label));
        }, $matches[1]);
    }

    /**
     * Whether each item is current while its submenu holds the served page.
     *
     * @return list<array{section: bool}>
     */
    private static function currentSections(string $markup): array
    {
        preg_match_all(self::ITEM_PATTERN, $markup, $matches);
        return array_map(static fn(string $json): array => array('section' => !empty((json_decode($json, true) ?: array())['metadata']['blocksEngineCurrentSection'])), $matches[1]);
    }

    /**
     * Name each entity item's place in the recorded lists, and its submenu
     * depth, on the item itself. The owner edits the entity, not the
     * references: an item keeps its place when it is renamed or moved, or when
     * other items are added or removed.
     */
    private static function withItemPlaces(string $markup): string
    {
        $position = 0;
        $depth = 0;
        $pattern = substr(self::ITEM_PATTERN, 0, -2) . '|<!--\s*\/wp:navigation-submenu\s*-->/s';
        return preg_replace_callback($pattern, static function (array $match) use (&$position, &$depth): string {
            if (!isset($match[1])) {
                --$depth;
                return $match[0];
            }
            $place = array('position' => $position++, 'depth' => $depth);
            if (!isset($match[2]) && str_contains(substr($match[0], 0, 32), 'wp:navigation-submenu')) ++$depth;
            $attrs = json_decode($match[1], true);
            if (!is_array($attrs) || !is_array($attrs['metadata'] ?? array())) return $match[0];
            $attrs['metadata'][self::ITEM_KEY] = $place;
            return str_replace($match[1], BlockAttributes::encode($attrs, JSON_THROW_ON_ERROR), $match[0]);
        }, $markup) ?? $markup;
    }

    /**
     * Mark the items that were the served route where the reference was
     * captured. An item's captured presentation holds the state it was
     * captured in: a part's items all rest, a page's current item is
     * current. Where the served route puts an item in the other state, the
     * runtime keeps the entity's presentation for it, whose state the
     * navigation's own current and resting rules restore.
     *
     * A page's own reference is only ever served on the page it was captured
     * on, so its current items render as recorded even where the served URL
     * is not theirs: the parent of the submenu that holds the page.
     *
     * @param list<array<string,mixed>> $presentation
     * @return list<array<string,mixed>>
     */
    private static function withCapturedCurrentState(array $presentation, string $captured, bool $ownPage): array
    {
        preg_match_all(self::ITEM_PATTERN, $captured, $matches);
        if (count($matches[1]) !== count($presentation)) return $presentation;
        foreach ($matches[1] as $position => $json) {
            $attrs = json_decode($json, true);
            $classes = preg_split('/\s+/', trim((string) (is_array($attrs) ? ($attrs['className'] ?? '') : ''))) ?: array();
            if (!in_array('blocks-engine-current-navigation-item', $classes, true)) continue;
            $presentation[$position]['current'] = true;
            if ($ownPage) $presentation[$position]['entity'] = true;
        }
        return $presentation;
    }

    /**
     * How a parent opens its submenu (the panel's place, box and colour, and
     * the arrow's) is this reference's design in either state. Recorded apart
     * from the item's other classes, it stays when the item is current and the
     * runtime keeps the entity's.
     *
     * @param list<array<string,mixed>> $presentation
     * @return list<array<string,mixed>>
     */
    private static function withSubmenuStructure(array $presentation): array
    {
        foreach ($presentation as $position => $item) {
            $classes = preg_grep(self::SUBMENU_STRUCTURE, preg_split('/\s+/', (string) ($item['className'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array()) ?: array();
            if (array() !== $classes) $presentation[$position]['submenu'] = array('className' => implode(' ', $classes));
        }
        return $presentation;
    }

    private static function labelText(string $label): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($label), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? $label);
    }

    /** Unwrap inert spans, retaining inline formatting and semantic attributes. */
    private static function normalizeLabels(string $markup): string
    {
        return preg_replace_callback('/<!--\s*wp:navigation-(?:link|submenu)\s+(\{.*?\})\s*(\/)?-->/s', static function (array $match): string {
            $attrs = json_decode($match[1], true);
            if (!is_array($attrs) || !is_string($attrs['label'] ?? null)) return $match[0];
            $label = $attrs['label'];
            do {
                $before = $label;
                $label = preg_replace('/<span(?:\s+class\s*=\s*(?:"\s*"|\'\s*\'))?\s*>((?:(?!<span\b|<\/span>).)*)<\/span>/si', '$1', $label) ?? $label;
            } while ($before !== $label);
            $attrs['label'] = trim($label);
            return str_replace($match[1], BlockAttributes::encode($attrs, JSON_THROW_ON_ERROR), $match[0]);
        }, $markup) ?? $markup;
    }

    /** @return list<array{offset:int,length:int,inner:string,attrs:array,items:int}> */
    private static function navigationBlocks(string $markup): array
    {
        $blocks = array();
        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup))->ranges() as $range) {
            $block = substr($markup, $range['offset'], $range['length']);
            if (!preg_match('/^<!--\s*wp:navigation(?:\s+(\{.*?\}))?\s*-->/', $block, $opening)) continue;
            $attrs = isset($opening[1]) ? json_decode($opening[1], true) : array();
            if (!is_array($attrs) || isset($attrs['ref'])) continue;
            $end = strrpos($block, '<!-- /wp:navigation');
            if (false === $end) continue;
            $inner = substr($block, strlen($opening[0]), $end - strlen($opening[0]));
            $items = self::itemCount($inner);
            if (0 === $items) continue;
            // Invalid nested navigation hosts cannot become overlapping edits.
            if (preg_match('/<!--\s*wp:navigation(?=[\s{\/])/', $inner)) continue;
            $blocks[] = $range + array('inner' => $inner, 'attrs' => $attrs, 'items' => $items);
        }
        return $blocks;
    }

    /** Validate entity declarations and document references as one contract. */
    public static function assertReferences(array $plan): void
    {
        if (isset($plan['reference_semantics']['navigation_entities']) && self::REFERENCE_CONTRACT !== $plan['reference_semantics']['navigation_entities']) {
            throw new InvalidArgumentException('WordPress site plan navigation reference contract is unsupported.');
        }
        $entities = array();
        $identities = array();
        foreach ($plan['menus'] as $menu) {
            if (!isset($menu['token'])) continue;
            $token = $menu['token'];
            if (!is_string($token) || !preg_match('/^navigation-[a-f0-9]{16}$/', $token) || isset($entities[$token])
                || !is_string($menu['block_markup'] ?? null) || 0 === self::itemCount($menu['block_markup'])
                || self::itemCount($menu['block_markup']) !== ($menu['items'] ?? null)
                || !is_string($menu['reconciliation_identity'] ?? null) || !preg_match('/^[a-f0-9]{64}$/', $menu['reconciliation_identity'])
                || isset($identities[$menu['reconciliation_identity']])) {
                throw new InvalidArgumentException('WordPress site plan navigation entity declaration is invalid or duplicated.');
            }
            $entities[$token] = false;
            $identities[$menu['reconciliation_identity']] = true;
        }
        foreach (array('pages', 'template_parts', 'templates', 'synced_patterns') as $group) foreach ($plan[$group] ?? array() as $document) self::assertMarkupReferences((string) ($document['canonical_block_markup'] ?? ''), $entities);
        foreach ($plan['writes'] as $write) if ('utf8' === ($write['payload']['encoding'] ?? null)) self::assertMarkupReferences($write['payload']['data'], $entities);
        if (array() !== $entities && (self::REFERENCE_CONTRACT !== ($plan['reference_semantics']['navigation_entities'] ?? null) || in_array(false, $entities, true))) {
            throw new InvalidArgumentException('WordPress site plan navigation entities require explicit owned references.');
        }
    }

    private static function assertMarkupReferences(string $markup, array &$entities): void
    {
        if (!str_contains($markup, WordPressSitePlan::NAVIGATION_TOKEN_PREFIX)) return;
        $remaining = $markup;
        foreach ((new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup))->ranges() as $range) {
            $block = substr($markup, $range['offset'], $range['length']);
            if (!preg_match('/^<!--\s*wp:navigation\s+(\{.*?\})\s*\/-->$/s', $block, $match)) continue;
            $attrs = json_decode($match[1], true);
            $ref = $attrs['ref'] ?? null;
            if (!is_string($ref) || !str_starts_with($ref, WordPressSitePlan::NAVIGATION_TOKEN_PREFIX)) continue;
            if (!preg_match('/^' . preg_quote(WordPressSitePlan::NAVIGATION_TOKEN_PREFIX, '/') . '(navigation-[a-f0-9]{16})}}$/', $ref, $token) || !array_key_exists($token[1], $entities)) {
                throw new InvalidArgumentException('WordPress site plan contains an undeclared navigation reference.');
            }
            $entities[$token[1]] = true;
            $remaining = str_replace($block, '', $remaining);
        }
        if (str_contains($remaining, WordPressSitePlan::NAVIGATION_TOKEN_PREFIX)) throw new InvalidArgumentException('WordPress site plan navigation references must belong to navigation blocks.');
    }
}
