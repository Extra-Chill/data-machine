<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;

/**
 * A language switch links to the served page's own translation, so chrome that
 * is otherwise the same differs per route. Where a link's target is its
 * document's own `rel="alternate" hreflang` route, chrome is compared and
 * stored with the link that pages without a translation use. The link's block
 * records that fallback, each page records its own targets, and the theme
 * restores them while the block still links to the fallback.
 */
final class AlternateLanguageLinks
{
    /** Block metadata: `list<array{hreflang:string,fallback:string}>`, one row per varying link. */
    public const LINKS_KEY = 'blocksEngineAlternateLinks';

    /** Page metadata: target route by hreflang. */
    public const TARGETS_KEY = 'alternate_links';

    /**
     * The language alternates among a document's link declarations.
     *
     * @param iterable<mixed> $links Attribute rows; the target is `href` or `url`.
     * @return list<array{hreflang:string,href:string}>
     */
    public static function declared(iterable $links): array
    {
        $alternates = array();
        foreach ($links as $link) {
            if (!is_array($link)) continue;
            $href = $link['href'] ?? $link['url'] ?? null;
            if (!in_array('alternate', preg_split('/\s+/', strtolower((string) ($link['rel'] ?? ''))) ?: array(), true) || empty($link['hreflang']) || !is_string($href) || '' === $href) continue;
            $alternates[] = array('hreflang' => strtolower((string) $link['hreflang']), 'href' => $href);
        }
        return $alternates;
    }

    /**
     * Documents whose translation links carry the shared fallback, with each
     * document's own targets in its metadata.
     *
     * @param array<int,array<string,mixed>> $documents Compiled page documents.
     * @param array<string,string> $routes Route by source path.
     * @param array<int,array<string,mixed>> $declarations @param array<int,array<string,mixed>> $records
     * @return array{documents:array<int,array<string,mixed>>,declarations:array<int,array<string,mixed>>,records:array<int,array<string,mixed>>}
     */
    public static function share(array $documents, RouteLinks $links, array $routes, array $declarations, array $records): array
    {
        $unchanged = compact('documents', 'declarations', 'records');
        $alternates = array(); $languages = array();
        foreach ($documents as $index => $document) {
            $source = (string) $document['source_path'];
            $own = self::normalized('/' . ltrim($routes[$source] ?? '', '/'));
            foreach (self::declared($document['document_metadata']['links'] ?? array()) as $alternate) {
                $target = $links->reference($alternate['href'], $source);
                if (null === $target || self::normalized($target) === $own) continue;
                $route = self::normalized($target);
                // `x-default` names a language only when no other alternate does.
                if (isset($alternates[$index][$route]) && 'x-default' !== $alternates[$index][$route]['hreflang']) continue;
                $alternates[$index][$route] = array('hreflang' => $alternate['hreflang'], 'target' => $target);
            }
            $languages[$index] = strtolower((string) ($document['document_metadata']['root_attributes']['lang'] ?? ''));
        }
        if (array() === $alternates) return $unchanged;
        $translated = array_intersect_key($languages, $alternates);

        $pages = array(); $slots = array();
        foreach ($documents as $index => $document) {
            if (!in_array($languages[$index], $translated, true)) continue;
            foreach (self::blocks((string) $document['block_markup']) as $block) foreach ($block['links'] as $link) {
                $url = $links->reference($link['url'], (string) $document['source_path']) ?? $link['url'];
                $route = self::normalized($url);
                $slot = $languages[$index] . "\0" . $block['name'] . "\0" . $link['label'];
                $pages[$index][$slot][$route] = $url;
                if (isset($alternates[$index][$route])) $slots[$slot][$alternates[$index][$route]['hreflang']] = true;
            }
        }
        // One slot is one link of the chrome: the same text in the same block type, in one language.
        $fallbacks = array();
        foreach ($slots as $slot => $hreflangs) {
            if (1 !== count($hreflangs)) continue;
            $votes = array(false => array(), true => array()); $urls = array(); $entry = array();
            foreach ($pages as $index => $pageSlots) foreach ($pageSlots[$slot] ?? array() as $route => $url) {
                $route = (string) $route;
                if ('/' !== ($route[0] ?? '')) continue;
                $own = isset($alternates[$index][$route]);
                $votes[$own][$route] = ($votes[$own][$route] ?? 0) + 1;
                $urls[$route] = $url;
                if (!empty($documents[$index]['entrypoint'])) $entry[$route] = true;
            }
            if (count($urls) < 2) continue;
            // Pages without a translation decide; on a fully translated site, the entry or the shortest route (a language home) does.
            $untranslated = $votes[false];
            $candidates = array_map('strval', array_keys($untranslated ?: $votes[true]));
            usort($candidates, static fn(string $left, string $right): int => ($untranslated[$right] ?? 0) <=> ($untranslated[$left] ?? 0) ?: isset($entry[$right]) <=> isset($entry[$left]) ?: strlen($left) <=> strlen($right) ?: strcmp($left, $right));
            $fallbacks[$slot] = array('hreflang' => (string) array_key_first($hreflangs), 'route' => $candidates[0], 'url' => $urls[$candidates[0]]);
        }
        if (array() === $fallbacks) return $unchanged;

        $rewrites = array(); $before = array(); $after = array();
        foreach (array_keys($pages) as $index) {
            $source = (string) $documents[$index]['source_path'];
            $own = $alternates[$index] ?? array();
            // A page that links to the fallback although it declares a translation keeps every link as authored.
            foreach (array_intersect_key($fallbacks, $pages[$index]) as $slot => $fallback) {
                if (isset($pages[$index][$slot][$fallback['route']]) && !isset($own[$fallback['route']]) && in_array($fallback['hreflang'], array_column($own, 'hreflang'), true)) $own = array();
            }
            $language = $languages[$index];
            $targets = array();
            $rewrite = static function (string $markup) use ($fallbacks, $own, $language, $source, $links, &$targets): string {
                return self::rewritten($markup, static function (array $block) use ($fallbacks, $own, $language, $source, $links, &$targets): ?array {
                    $rows = array(); $urls = array(); $found = array(); $held = array(); $linked = array();
                    foreach ($block['links'] as $position => $link) {
                        $route = self::normalized($links->reference($link['url'], $source) ?? $link['url']);
                        $fallback = $fallbacks[$language . "\0" . $block['name'] . "\0" . $link['label']] ?? null;
                        if (null !== $fallback && ($route === $fallback['route'] || ($own[$route]['hreflang'] ?? null) === $fallback['hreflang'])) {
                            $rows[] = array('hreflang' => $fallback['hreflang'], 'fallback' => $fallback['url']);
                            $held[$fallback['route']] = ($held[$fallback['route']] ?? 0) + 1;
                            if ($route !== $fallback['route']) {
                                $urls[$position] = $fallback['url'];
                                $found[$fallback['hreflang']] = $own[$route]['target'];
                            }
                            $route = $fallback['route'];
                        }
                        $linked[$route] = ($linked[$route] ?? 0) + 1;
                    }
                    if (array() === $rows) return null;
                    // Another link of this block to the same fallback could not be told apart when rendered.
                    foreach ($held as $route => $count) if ($count !== $linked[$route]) return null;
                    $targets = $found + $targets;
                    return array('urls' => $urls, 'rows' => $rows);
                });
            };
            $markup = (string) $documents[$index]['block_markup'];
            $shared = $rewrite($markup);
            if ($shared === $markup) continue;
            $before[$source] = $markup;
            $after[$source] = $shared;
            $rewrites[$source] = $rewrite;
            $documents[$index]['block_markup'] = $shared;
            foreach ($documents[$index]['shell_artifacts'] ?? array() as $key => $artifact) {
                if (is_array($artifact) && is_string($artifact['block_markup'] ?? null)) $documents[$index]['shell_artifacts'][$key]['block_markup'] = $rewrite($artifact['block_markup']);
            }
            ksort($targets, SORT_STRING);
            if (array() !== $targets) $documents[$index]['metadata'][self::TARGETS_KEY] = $targets;
        }
        $bindings = self::rebased($declarations, $records, $before, $after, $rewrites);
        return null === $bindings ? $unchanged : array('documents' => $documents) + $bindings;
    }

    /**
     * Content that stayed with its page links to the page's own translation
     * again. Only shared chrome needs the fallback.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $declarations @param array<int,array<string,mixed>> $records
     * @return array{pages:array<int,array<string,mixed>>,declarations:array<int,array<string,mixed>>,records:array<int,array<string,mixed>>}
     */
    public static function restored(array $pages, array $declarations, array $records): array
    {
        $unchanged = compact('pages', 'declarations', 'records');
        $rewrites = array(); $before = array(); $after = array();
        foreach ($pages as $index => $page) {
            $markup = (string) ($page['canonical_block_markup'] ?? '');
            if (!str_contains($markup, self::LINKS_KEY)) continue;
            $targets = $page['metadata'][self::TARGETS_KEY] ?? array();
            $rewrite = static fn(string $content): string => self::rewritten($content, static function (array $block) use ($targets): ?array {
                $rows = $block['attrs']['metadata'][self::LINKS_KEY] ?? null;
                if (!is_array($rows)) return null;
                $urls = array();
                foreach ($block['links'] as $position => $link) foreach ($rows as $key => $row) {
                    if (self::normalized($link['url']) !== self::normalized($row['fallback'])) continue;
                    if (isset($targets[$row['hreflang']])) $urls[$position] = $targets[$row['hreflang']];
                    unset($rows[$key]);
                    break;
                }
                return array('urls' => $urls, 'rows' => array());
            });
            $source = (string) $page['source_path'];
            $before[$source] = $markup;
            $after[$source] = $rewrite($markup);
            $rewrites[$source] = $rewrite;
            $pages[$index]['canonical_block_markup'] = $after[$source];
            $pages[$index]['content_hash'] = WordPressSitePlan::contentHash($after[$source]);
        }
        $bindings = self::rebased($declarations, $records, $before, $after, $rewrites);
        return null === $bindings ? $unchanged : array('pages' => $pages) + $bindings;
    }

    /**
     * The theme filter that links each page to its own translation. A block
     * whose URL was edited no longer links to its recorded fallback and
     * renders as saved.
     *
     * @param array<int,array<string,mixed>> $pages
     */
    public static function source(array $pages, string $servedRoute): string
    {
        $targets = array();
        foreach ($pages as $page) {
            $own = $page['metadata'][self::TARGETS_KEY] ?? array();
            if (array() !== $own && is_string($page['route']['path'] ?? null)) $targets[self::normalized($page['route']['path'])] = $own;
        }
        ksort($targets, SORT_STRING);
        return strtr(<<<'PHP'
add_filter( 'render_block', static function ( string $content, array $block ): string {
    $links = $block['attrs']['metadata']['__LINKS_KEY__'] ?? null;
    if ( ! is_array( $links ) ) return $content;
    static $targets = __TARGETS__;
    $document = __DOCUMENT_ID__;
    $served = apply_filters( 'blocks_engine_served_route', __SERVED__, $document );
    $own = is_string( $served ) ? ( $targets[ '/' . trim( rawurldecode( $served ), '/' ) ] ?? null ) : null;
    if ( null === $own ) return $content;
    // Importers can store a route as its permalink on this site.
    $home = parse_url( home_url( '/' ) );
    $route = static function ( string $url ) use ( $home ): ?string {
        $parts = parse_url( $url );
        if ( ! is_array( $parts ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || ( isset( $parts['host'] ) && strtolower( $parts['host'] ) !== strtolower( $home['host'] ?? '' ) ) ) return null;
        $path = $parts['path'] ?? '/';
        if ( '/' !== $path[0] ) return null;
        $base = rtrim( $home['path'] ?? '', '/' );
        if ( '' !== $base && isset( $parts['host'] ) && str_starts_with( $path . '/', $base . '/' ) ) $path = substr( $path, strlen( $base ) );
        return '/' . trim( rawurldecode( $path ), '/' );
    };
    $tags = new WP_HTML_Tag_Processor( $content );
    while ( array() !== $links && $tags->next_tag( 'A' ) ) {
        $href = $tags->get_attribute( 'href' );
        $linked = is_string( $href ) ? $route( $href ) : null;
        if ( null === $linked ) continue;
        foreach ( $links as $key => $link ) {
            if ( ! is_string( $link['hreflang'] ?? null ) || ! is_string( $link['fallback'] ?? null ) || $linked !== $route( $link['fallback'] ) ) continue;
            if ( isset( $own[ $link['hreflang'] ] ) ) $tags->set_attribute( 'href', home_url( $own[ $link['hreflang'] ] ) );
            unset( $links[ $key ] );
            break;
        }
    }
    return $tags->get_updated_html();
}, 10, 2 );
PHP, array('__LINKS_KEY__' => self::LINKS_KEY, '__TARGETS__' => var_export($targets, true), '__DOCUMENT_ID__' => ThemeBootstrap::DOCUMENT_ID_EXPRESSION, '__SERVED__' => $servedRoute));
    }

    /** A route in one spelling: decoded, without its trailing slash. */
    private static function normalized(string $url): string
    {
        return str_starts_with($url, '/') && !str_starts_with($url, '//') ? '/' . trim(rawurldecode($url), '/') : $url;
    }

    /** @param array<string,string> $before @param array<string,string> $after @param array<string,\Closure> $rewrites By source path. */
    private static function rebased(array $declarations, array $records, array $before, array $after, array $rewrites): ?array
    {
        return array() === $before ? compact('declarations', 'records') : BindingAnchors::reproject($declarations, $records, $before, $after, static fn(string $source, int $offset): array => array($source, strlen($rewrites[$source](substr($before[$source], 0, $offset)))));
    }

    /** @param callable(array<string,mixed>):?array{urls:array<int,string>,rows:list<array<string,string>>} $change */
    private static function rewritten(string $markup, callable $change): string
    {
        $edits = array();
        foreach (self::blocks($markup) as $block) {
            $changed = $change($block);
            if (null === $changed) continue;
            $attrs = $block['attrs'];
            foreach ($changed['urls'] as $position => $url) {
                $link = $block['links'][$position];
                if (null !== $link['offset']) $edits[$link['offset']] = array(strlen($link['raw']), htmlspecialchars($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $attrs = self::withUrl($attrs, $link, $url);
            }
            unset($attrs['metadata'][self::LINKS_KEY]);
            if (array() !== $changed['rows']) $attrs['metadata'][self::LINKS_KEY] = $changed['rows'];
            elseif (array() === ($attrs['metadata'] ?? null)) unset($attrs['metadata']);
            $edits[$block['offset']] = array($block['length'], '<!-- wp:' . preg_replace('~^core/~', '', $block['name']) . (array() === $attrs ? '' : ' ' . BlockAttributes::encode($attrs)) . ($block['closed'] ? ' /-->' : ' -->'));
        }
        krsort($edits, SORT_NUMERIC);
        foreach ($edits as $offset => [$length, $replacement]) $markup = substr_replace($markup, $replacement, $offset, $length);
        return $markup;
    }

    /** The attributes with one link's URL replaced, as a value or inside retained markup. */
    private static function withUrl(array $attrs, array $link, string $url): array
    {
        array_walk_recursive($attrs, static function (mixed &$value, int|string $key) use ($link, $url): void {
            if (!is_string($value)) return;
            if (in_array($key, array('url', 'href'), true) && $value === $link['url']) { $value = $url; return; }
            if (!str_contains($value, '<a')) return;
            foreach (array_reverse(self::anchors($value)) as $anchor) {
                if ($anchor['label'] === $link['label'] && $anchor['url'] === $link['url']) $value = substr_replace($value, htmlspecialchars($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $anchor['offset'], strlen($anchor['raw']));
            }
        });
        return $attrs;
    }

    /**
     * The blocks that hold links or recorded fallbacks, each with its own
     * links: the anchors of its markup, else those retained in an attribute,
     * else its URL attribute.
     *
     * @return list<array{name:string,offset:int,length:int,closed:bool,attrs:array<string,mixed>,links:list<array{label:string,url:string,raw:string,offset:int|null}>}>
     */
    private static function blocks(string $markup): array
    {
        preg_match_all('~<!--\s*(/)?wp:([a-z][a-z0-9_/-]*)(?:\s+(\{.*?\}))?\s*(/)?-->|<a\b[^>]*>~s', $markup, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $blocks = array(); $open = array();
        foreach ($tokens as $token) {
            [$text, $offset] = $token[0];
            if (!isset($token[2])) {
                $anchor = self::anchor($markup, $text, $offset);
                if (null !== $anchor && array() !== $open) $blocks[end($open)]['links'][] = $anchor;
                continue;
            }
            if ('' !== $token[1][0]) {
                $closing = array_pop($open);
                if (null !== $closing) $blocks[$closing]['end'] = $offset;
                continue;
            }
            $closed = '' !== ($token[4][0] ?? '');
            $blocks[] = array('name' => str_contains($token[2][0], '/') ? $token[2][0] : 'core/' . $token[2][0], 'offset' => $offset, 'length' => strlen($text), 'closed' => $closed, 'json' => $token[3][0] ?? '', 'links' => array());
            if (!$closed) $open[] = array_key_last($blocks);
        }
        $rows = array();
        foreach ($blocks as $block) {
            $json = $block['json'];
            $held = str_contains($json, self::LINKS_KEY);
            if (array() === $block['links'] && !$held && !preg_match('/"(?:url|href)"|(?:<|\\\\u003c)a\b/i', $json)) continue;
            $attrs = '' === $json ? array() : json_decode($json, true);
            if (!is_array($attrs)) continue;
            if (array() === $block['links']) {
                $direct = array(); $retained = array();
                array_walk_recursive($attrs, static function (mixed $value, int|string $key) use (&$direct, &$retained): void {
                    if (!is_string($value)) return;
                    if (in_array($key, array('url', 'href'), true)) $direct[] = $value;
                    elseif (str_contains($value, '<a')) foreach (self::anchors($value) as $anchor) $retained[] = array('offset' => null) + $anchor;
                });
                if (array() !== $retained) $block['links'] = $retained;
                elseif (array() !== $direct) {
                    $label = $attrs['label'] ?? $attrs['text'] ?? substr($markup, $block['offset'] + $block['length'], max(0, ($block['end'] ?? 0) - $block['offset'] - $block['length']));
                    $block['links'][] = array('label' => self::label(is_string($label) ? $label : ''), 'url' => $direct[0], 'raw' => '', 'offset' => null);
                }
            }
            if (array() === $block['links'] && !$held) continue;
            unset($block['json'], $block['end']);
            $rows[] = array('attrs' => $attrs) + $block;
        }
        return $rows;
    }

    /** @return list<array{label:string,url:string,raw:string,offset:int}> */
    private static function anchors(string $html): array
    {
        preg_match_all('/<a\b[^>]*>/i', $html, $tags, PREG_OFFSET_CAPTURE);
        return array_values(array_filter(array_map(static fn(array $tag): ?array => self::anchor($html, $tag[0], $tag[1]), $tags[0])));
    }

    /** @return array{label:string,url:string,raw:string,offset:int}|null */
    private static function anchor(string $html, string $tag, int $offset): ?array
    {
        if (!preg_match('/\shref="([^"]*)"/i', $tag, $href, PREG_OFFSET_CAPTURE)) return null;
        $start = $offset + strlen($tag);
        $end = stripos($html, '</a>', $start);
        return array('label' => self::label(substr($html, $start, (false === $end ? strlen($html) : $end) - $start)), 'url' => html_entity_decode($href[1][0], ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'raw' => $href[1][0], 'offset' => $offset + $href[1][1]);
    }

    /** A link's text; artwork without text is known by its image source. */
    private static function label(string $html): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return '' === $text && preg_match('/\ssrc="([^"]*)"/', $html, $image) ? 'image:' . ArtifactPath::filename($image[1]) : $text;
    }
}
