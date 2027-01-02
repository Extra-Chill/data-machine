<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

/** Replay source child rules across listing transport wrappers. */
final class ListingQueryPresentation
{
    /** Zero-weight route gate added by route-variant scoping (`be-r-…`/`be-rs-…` root classes). */
    private const ROUTE_SCOPE = ':where\\(:root(?:\\.be-rs?(?:-[0-9a-f]+)?(?::not\\((?:\\.be-rs?-[0-9a-f]+,?)+\\))?|:(?:is|not)\\((?:\\.be-rs?-[0-9a-f]+,?)+\\))(?: \\*)?\\)';

    /** Zero-weight device gate of a capture that holds a document per device. */
    private const DEVICE_SCOPE = ':where\\((?:\\[(?:' . EngineMarker::DEVICE_SCOPE_ATTRIBUTE . '|' . CaptureEvidence::DEVICE_DOCUMENT . ')="[^"]*"\\],?\\s*)+\\)';

    /** Collection adapters attach these classes to their transport boxes, not the source grid or card. */
    public const COLLECTION_WRAPPERS = array('collection' => 'blocks-engine-collection-transport', 'items' => 'blocks-engine-collection-items-transport', 'item' => 'blocks-engine-collection-item-transport');

    /** @return iterable<array<string,mixed>> */
    private static function collections(array $declarations, array $records): iterable
    {
        foreach ($declarations as $declaration) {
            if ('product_grids' !== ($declaration['type'] ?? null)) continue;
            $payload = $declaration['payload'] ?? array();
            $rows = RuntimeEntityManifest::SCHEMA === ($payload['schema'] ?? null) ? RuntimeEntityManifest::resolve($payload, $records) : ($payload['entities'] ?? array());
            foreach ($rows as $row) {
                if (self::COLLECTION_WRAPPERS == ($row['collection_layout']['wrapper_classes'] ?? null)) yield $row;
            }
        }
    }

    /**
     * Transparent transport boxes, so only the source items join the source layout.
     * WooCommerce's Product Collection render prepends a store-notices region to the
     * collection box; while it holds nothing but its `data-wp-each` template (server
     * render) or whitespace (hydrated), it must not take the first grid or flex track.
     */
    public static function collectionCss(array $declarations, array $records): string
    {
        foreach (self::collections($declarations, $records) as $row) {
            return '.' . implode(',.', self::COLLECTION_WRAPPERS) . '{display:contents!important;list-style:none;margin:0;padding:0}'
                . '.' . self::COLLECTION_WRAPPERS['collection'] . '>.wc-block-components-notices:not(:has(>:not(template))){display:none}';
        }
        return '';
    }

    /** @param list<array<string,mixed>> $assets @param list<string> $containers @return list<array<string,mixed>> */
    public static function project(array $assets, array $containers, array $declarations = array(), array $records = array()): array
    {
        $elements = array();
        foreach (array_unique($containers) as $markup) {
            $document = HtmlSerialization::parseDocument('<body>' . $markup . '</body>');
            foreach ($document->getElementsByTagName('div') as $query) {
                if (!in_array(WordPressSitePlan::LISTING_QUERY_CLASS, preg_split('/\s+/', $query->getAttribute('class')) ?: array(), true)) continue;
                foreach ($query->childNodes as $root) {
                    if (!$root instanceof \DOMElement || !$query->parentNode instanceof \DOMElement) continue;
                    $elements[] = array('container' => $query->parentNode, 'views' => self::deviceViews($query->parentNode), 'root' => $root->tagName, 'transport' => array('>:where(.blocks-engine-listing-query)>:where(.wp-block-post-template)>:where(li)'));
                    break;
                }
            }
        }
        foreach (self::collections($declarations, $records) as $row) {
            $markup = $row['bindings'][0]['search_block_markup'] ?? '';
            $cardMarkup = $row['item_template']['block_markup'] ?? '';
            if ('' === $markup || '' === $cardMarkup) continue;
            $grid = HtmlSerialization::parseDocument('<body>' . $markup . '</body>')->getElementsByTagName('body')->item(0)?->firstElementChild;
            $card = HtmlSerialization::parseDocument('<body>' . $cardMarkup . '</body>')->getElementsByTagName('body')->item(0)?->firstElementChild;
            if (!$grid instanceof \DOMElement || !$card instanceof \DOMElement) continue;
            $wrappers = self::COLLECTION_WRAPPERS;
            $items = '>:where(.' . $wrappers['items'] . ')>:where(.' . $wrappers['item'] . ')';
            $elements[] = array('container' => $grid, 'views' => self::deviceViews($grid, $card), 'root' => $card->tagName, 'card' => $card, 'transport' => array('>:where(.' . $wrappers['collection'] . ')' . $items, $items));
        }
        if (!$elements) return $assets;
        $transformer = new CssStylesheetTransformer();
        foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? '') || !is_string($asset['content'] ?? null)) continue;
            $content = $transformer->transformStyleRules($asset['content'], static function (string $prelude, string $body) use ($elements): string {
                $original = $prelude . '{' . $body . '}';
                $aliases = array();
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                    $selector = trim(preg_replace('~/\*.*?\*/~s', '', $selector) ?? $selector);
                    // Route and device scoping run at compile time, before Query
                    // Loops exist: carry their ancestor gates onto the alias.
                    $scope = '';
                    if (preg_match('/^((?:' . self::ROUTE_SCOPE . '|' . self::DEVICE_SCOPE . ')(?:\s+(?:' . self::ROUTE_SCOPE . '|' . self::DEVICE_SCOPE . '))*)\s+/', $selector, $gate)) {
                        $scope = $gate[1] . ' ';
                        $selector = substr($selector, strlen($gate[0]));
                    }
                    $zero = false;
                    $suffix = '';
                    // A device gate on an ancestor compound is part of the parent.
                    if (str_starts_with($selector, ':where(') && !preg_match('/^' . self::DEVICE_SCOPE . '/', $selector)) {
                        $state = CssSyntaxScanner::state();
                        $state['parens'] = 1;
                        for ($offset = 7; $offset < strlen($selector);) {
                            $next = CssSyntaxScanner::consume($selector, $offset, $state);
                            if (null === $next) break;
                            if (0 === $state['parens']) {
                                $suffix = substr($selector, $next);
                                $selector = substr($selector, 7, $offset - 7);
                                $zero = true;
                                break;
                            }
                            $offset = $next;
                        }
                        if (!$zero || !preg_match('/^(?::not\(\.' . EngineMarker::specificityPatternBody('specificity-class') . '\))*$/', self::withoutRouteScope($suffix))) continue;
                    }
                    $parts = explode('>', $selector);
                    if (2 !== count($parts)) continue;
                    [$parent, $child] = array_map('trim', $parts);
                    if ('' === $child) continue;
                    if (!preg_match('/^(.*?)(:not\(:last-child\)|:first-child|:last-child)?$/D', $child, $match)) continue;
                    $childSelector = $match[1];
                    $position = $match[2] ?? '';
                    $parsed = self::gridCompound(self::withoutRouteScope($parent));
                    if (null === $parsed) continue;
                    foreach ($elements as $element) {
                        $views = array_filter($element['views'], static fn(?CssSelectorMatchCache $view): bool => CssSelectorMatcher::matches($element['container'], $parsed, false, $view)['matches']);
                        if (array() === $views) continue;
                        $subject = ':where(' . $element['root'] . ')';
                        if ('' !== $childSelector && '*' !== $childSelector) {
                            if (!isset($element['card'])) continue;
                            $parsedChild = CssSelectorMatcher::parse(self::withoutRouteScope($childSelector));
                            if (!($parsedChild['supported'] ?? false)) continue;
                            if (array() === array_filter($views, static fn(?CssSelectorMatchCache $view): bool => CssSelectorMatcher::matches($element['card'], $parsedChild, false, $view)['matches'])) continue;
                            $subject = $childSelector;
                        }
                        foreach ($element['transport'] as $transport) {
                            $alias = $parent . $transport . $position . '>' . $subject;
                            $aliases[$scope . ($zero ? ':where(' . $alias . ')' : $alias) . $suffix] = true;
                        }
                    }
                }
                return $original . (array() === $aliases ? '' : implode(',', array_keys($aliases)) . '{' . $body . '}');
            });
            if ($content === $asset['content']) continue;
            $asset = CompiledAssets::withRewrittenTextContent($asset, $content);
        }
        unset($asset);
        return $assets;
    }

    /**
     * The saved markup as it rests (null), then as each captured device that
     * gives a box other classes sees it. The front end swaps those classes in,
     * so a rule that names them must cross the transport boxes as well.
     *
     * @return non-empty-list<CssSelectorMatchCache|null>
     */
    private static function deviceViews(\DOMElement ...$boxes): array
    {
        $views = array();
        foreach ($boxes as $box) {
            $comment = $box->previousSibling;
            while ($comment instanceof \DOMText && '' === trim($comment->data)) $comment = $comment->previousSibling;
            if (!$comment instanceof \DOMComment || !preg_match('/^\s*wp:\S+\s+(\{.*\})\s*$/s', $comment->data, $match)) continue;
            $attrs = json_decode($match[1], true);
            $record = json_decode((string) ($attrs['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::DEVICE_CLASS] ?? ''), true);
            if (!is_array($record) || array() === $record || $record !== array_filter($record, 'is_string')) continue;
            $kept = array_diff((new CssSelectorMatchCache())->classTokens($box), preg_split('/\s+/', implode(' ', $record)) ?: array());
            foreach ($record as $device => $classes) {
                $views[$device] ??= new CssSelectorMatchCache();
                $views[$device]->assumeAttribute($box, 'class', implode(' ', $kept) . ' ' . $classes);
            }
        }
        return array(null, ...array_values($views));
    }

    /**
     * The compound of a parent selector that names the grid itself. The
     * fragments hold no source ancestors, so those cannot decide whether a
     * rule reaches the grid; the alias keeps them and the page does.
     *
     * @return array<string,mixed>|null
     */
    private static function gridCompound(string $parent): ?array
    {
        $span = CssSelectorMatcher::parse($parent)['rightmost_compound_span'];
        if (null === $span) return null;
        $parsed = CssSelectorMatcher::parse(substr($parent, $span['start']));
        return $parsed['supported'] ? $parsed : null;
    }

    /**
     * A scoped compound (`.parent:where(:root:not(.be-r-…))`, `.child:where(:root.be-rs-… *)`)
     * keeps its gate on the alias but matches without it: the fragments
     * matched here have no document root to carry the route's classes.
     */
    private static function withoutRouteScope(string $selector): string
    {
        return preg_replace('/' . self::ROUTE_SCOPE . '/', '', $selector) ?? $selector;
    }
}
