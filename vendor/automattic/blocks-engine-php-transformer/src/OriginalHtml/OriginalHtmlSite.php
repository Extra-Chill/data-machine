<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

use InvalidArgumentException;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

/**
 * Compiles a static site into block content that keeps the site's own HTML.
 *
 * The native conversion rebuilds a design out of blocks. This one carries it:
 * every section is a `core/html` block with core blocks inside it for the words,
 * photos and lists, the stylesheets and scripts stay files, and a header or
 * footer becomes a template part. See docs/original-html-site.md.
 */
final class OriginalHtmlSite
{
    public const SCHEMA = 'blocks-engine/original-html-site/v1';

    /**
     * @param array<string,string|null> $files   Path in the site => text, or null for a file only copied.
     * @param array{asset_base:string,page_base?:string,slug?:callable(string):string,forms_connected?:bool,feeds?:array<string,string>,article?:callable(array{source_path:string,slug:string,date:?string,order:int}):?string,photo?:callable(string):?array{id:int,url:string},keeps?:callable(string,string,string):bool} $options
     *        `asset_base` is the address the assets are served from and `page_base` that of the home page, both with a
     *        trailing slash. `slug` makes one part of an address from a file or folder name. `photo` gives the media
     *        library's copy of an asset file, if it has one. `keeps` says whether the host prints an attribute, by tag, name
     *        and value, from a block's settings. An element with another one stays HTML. `article` gives the address of an article below the home page,
     *        without slashes round it, or null to leave it a page; without this option every page stays a page.
     *        `feeds` holds the text of the site's RSS and Atom files by path. They name articles and are not in the result.
     * @return array{schema:string,pages:list<array<string,mixed>>,template_parts:list<array{slug:string,area:string,content:string}>,files:array<string,string|null>,counts:array<string,int>,icons:list<string>,photo_alts:array<string,string>,diagnostics:list<array<string,mixed>>}
     */
    public function compile(array $files, array $options): array
    {
        $pages = $assets = $diagnostics = array();
        foreach ($files as $path => $content) {
            $path = (string) $path;
            if (preg_match('/\.html?$/i', $path)) {
                if (null === $content) throw new InvalidArgumentException(sprintf('Page %s has no content.', $path));
                $pages[$path] = self::text($content);
            } else {
                $assets[] = $path;
            }
        }
        $entry = isset($pages['index.html']) ? 'index.html' : (isset($pages['index.htm']) ? 'index.htm' : null);
        if (null === $entry) throw new InvalidArgumentException('The site has no index.html at its root.');
        uksort($pages, static fn(string $a, string $b): int => ($b === $entry) <=> ($a === $entry) ?: strcmp($a, $b));

        $routes = self::routes(array_keys($pages), $entry, isset($options['slug']) ? $options['slug'](...) : self::slug(...));
        $home = $options['page_base'] ?? '/';
        // Each page's address is its own file here, so that a link tells which page it goes to.
        $own = new SiteAddresses(array_combine(array_keys($pages), array_map(static fn(string $file): string => "\0" . $file . "\0", array_keys($pages))), $assets, '/');
        $finder = isset($options['article']) ? new Articles(static fn(string $link, string $from): ?string => preg_match('/^\0(.+)\0/', $own->resolve($link, $from), $match) ? $match[1] : null) : null;
        $titles = $descriptions = $icons = $alts = array();
        $siteName = '';
        foreach ($pages as $file => $html) {
            $tree = (new SourceTreeParser())->parse($html);
            $titles[$file] = Whitespace::collapse((string) $tree['head']->findTag('title')?->text());
            $descriptions[$file] = self::meta($tree['head'], 'description');
            if ($file === $entry) {
                $siteName = self::meta($tree['head'], 'og:site_name');
                $icons = self::icons($tree['head'], $own, $file);
            }
            self::photoAlts($tree['body'], $own, $file, $alts);
            $finder?->add($file, $tree);
        }
        if (null !== $finder) foreach ($options['feeds'] ?? array() as $path => $feed) $finder->feed((string) $path, self::text($feed));
        $articles = null === $finder ? array() : self::articles($finder, $entry, $routes, $options['article'](...), isset($options['slug']) ? $options['slug'](...) : self::slug(...), $diagnostics);
        $addresses = new SiteAddresses(array_map(static fn(array $route): string => '' === $route['path'] ? $home : $home . $route['path'] . '/', $routes), $assets, $options['asset_base']);

        $css = '';
        foreach ($assets as $asset) if (str_ends_with(strtolower($asset), '.css')) $css .= $files[$asset] . "\n";
        foreach ($pages as $html) foreach (StyleTagScanner::scan($html) as $style) $css .= $style['content'] . "\n";
        $styled = array();
        $isStyledId = static function (string $id) use (&$styled, $css): bool {
            return $styled[$id] ??= 1 === preg_match('/#' . preg_quote($id, '/') . '(?![\w-])/', $css);
        };

        $builder = new SectionBuilder($addresses, $isStyledId, isset($options['photo']) ? $options['photo'](...) : null, isset($options['keeps']) ? $options['keeps'](...) : null, $options['forms_connected'] ?? false);
        $compiled = $drawn = array();
        $inlineStyles = array();
        $names = new PageTitle($titles[$entry], array_values(array_diff_key($titles, array($entry => ''))), $siteName);
        $scout = new SectionBuilder($addresses, $isStyledId, keeps: isset($options['keeps']) ? $options['keeps'](...) : null);
        $shared = new SharedParts($addresses);
        $runsIn = array();
        foreach ($pages as $file => $html) {
            $tree = (new SourceTreeParser())->parse($html);
            if (self::isDrawnByScript($tree)) $drawn[] = (string) $file;
            $scout->page($tree['body'], $html, $file, '');
            $shared->add($file, $html, $scout->found);
            foreach ($tree['html']->findAll(static fn(SourceNode $node): bool => 'script' === $node->tag) as $script) $runsIn[$addresses->assetFile($addresses->resolve((string) $script->attribute('src'), $file)) ?? ''][SiteAddresses::directory($file)] = true;
        }
        $shared->settle();
        if (array() !== $drawn) $diagnostics[] = array('code' => 'original_html_page_drawn_by_script', 'severity' => 'warning', 'source_path' => $drawn[0], 'source_paths' => $drawn, 'message' => sprintf('These pages have almost nothing in their HTML. A script draws them in the browser, so there is nothing to edit in WordPress: %s.', implode(', ', $drawn)), 'advice' => 'Ask the tool that made the design for finished HTML pages, with the words and photos in the files, and import those.');
        foreach ($pages as $file => $html) {
            $compiled[] = array('name' => $names->without($titles[$file]), 'description' => $descriptions[$file], 'article' => $articles[$file] ?? null) + $this->page($builder, $addresses, $file, $shared->source($file, $html), $shared->of($file), $routes[$file], $inlineStyles, $diagnostics, self::scripts($html, $files));
        }

        $photoSelectors = array_map(strval(...), array_keys($builder->photoSelectors));
        $written = array();
        foreach ($assets as $asset) {
            $content = $files[$asset];
            $lower = strtolower($asset);
            if (null !== $content && str_ends_with($lower, '.css')) {
                $content = $addresses->stylesheetFile($content, $asset);
                $written[substr($asset, 0, -4) . '.editor.css'] = (new EditorStylesheet($photoSelectors))->convert($content);
            } elseif (null !== $content && preg_match('/\.m?js$/', $lower)) {
                // Pages in several folders read the same words from different places.
                $content = $addresses->script($content, 1 === count($runsIn[$asset] ?? array()) ? (string) array_key_first($runsIn[$asset]) : '');
            }
            // Only a changed file carries bytes; the rest are copied as they are.
            $written[$asset] = $content === $files[$asset] ? null : $content;
        }
        foreach ($inlineStyles as $name => $style) $written[$name] = (new EditorStylesheet($photoSelectors))->convert($style);

        $builder->reportParts();
        $parts = array();
        foreach ($builder->parts as $area => $variants) foreach ($variants as $part) $parts[] = array('slug' => $part['slug'], 'area' => $area, 'content' => $part['markup']);

        return array('schema' => self::SCHEMA, 'pages' => $compiled, 'template_parts' => $parts, 'files' => $written, 'counts' => $builder->counts, 'icons' => $icons, 'photo_alts' => array_map(static fn(array $found): string => (string) array_key_first($found), array_filter($alts, static fn(array $found): bool => 1 === count($found))), 'diagnostics' => array_merge($diagnostics, $builder->diagnostics));
    }

    /**
     * Find the articles and give them the addresses the host has for them.
     *
     * @param array<string,array{path:string,parent:string,slug:string}> $routes
     * @param \Closure(array{source_path:string,slug:string,date:?string,order:int}):?string $address
     * @param \Closure(string):string $slug
     * @param list<array<string,mixed>> $diagnostics
     * @return array<string,array{date:?string,author:string,categories:list<string>,tags:list<string>}>
     */
    private static function articles(Articles $finder, string $entry, array &$routes, \Closure $address, \Closure $slug, array &$diagnostics): array
    {
        $folders = array_column($routes, 'parent', 'parent');
        $found = $finder->find($entry, array_keys(array_filter($routes, static fn(array $route): bool => '' !== $route['path'] && isset($folders[$route['path']]))));
        $wanted = array();
        foreach ($found['articles'] as $file => $article) {
            $parts = explode('/', (string) preg_replace('~(?:/index)?\.html?$~i', '', $file));
            $name = $slug((string) end($parts));
            $wanted[$file] = array('source_path' => $file, 'slug' => '' === $name ? 'article' : $name, 'date' => $article['date'], 'order' => $found['order'][$file]);
            if (null === $address($wanted[$file])) unset($found['articles'][$file]);
        }
        $taken = array_fill_keys(array_column(array_diff_key($routes, $found['articles']), 'path'), true);
        $names = array();
        foreach ($found['articles'] as $file => $article) {
            $name = $wanted[$file]['slug'];
            for ($number = 2; isset($names[$name]) || isset($taken[$path = (string) $address(array('slug' => $name) + $wanted[$file])]); ++$number) $name = $wanted[$file]['slug'] . '-' . $number;
            $taken[$path] = $names[$name] = true;
            $routes[$file] = array('path' => $path, 'parent' => '', 'slug' => $name);
            if ('' !== $article['author']) $diagnostics[] = array('code' => 'original_html_article_author', 'severity' => 'info', 'source_path' => $file, 'author' => $article['author'], 'message' => sprintf('The article names its author, %s. The name stays in the page; no user is made for it.', $article['author']));
        }
        foreach ($found['unclear'] as $file => $reason) $diagnostics[] = array('code' => 'original_html_article_unclear', 'severity' => 'info', 'source_path' => $file, 'reason' => $reason, 'message' => sprintf('The page looks somewhat like an article but stays a page, because %s.', $reason), 'advice' => isset($found['fixed'][$file]) ? 'If it holds an article, make a post with its text.' : 'If it is an article, give the design\'s file structured data that calls it a BlogPosting, with datePublished, and import again.');
        if (array() !== $found['undated']) {
            $numbers = array_filter($found['undated'], Articles::isInNumbers(...));
            $why = array_filter(array(
                array() === $numbers ? '' : 'The date is in numbers, which do not say for certain which is the day and which the month.',
                $numbers === $found['undated'] ? '' : 'The date has no year.',
            ));
            $files = array_map(strval(...), array_keys($found['undated']));
            $diagnostics[] = array('code' => 'original_html_articles_undated', 'severity' => 'info', 'source_path' => $files[0], 'source_paths' => $files, 'message' => sprintf('Pages that look like articles stay pages, because their date could not be read: %s. %s', implode(', ', array_map(static fn(string $file, string $date): string => $file . ' ("' . $date . '")', $files, $found['undated'])), implode(' ', $why)), 'advice' => 'If they are articles, give each of the design\'s files structured data that calls it a BlogPosting, with datePublished, and import again.');
        }
        $seen = array_values(array_intersect($found['by_structure'], array_map(strval(...), array_keys($found['articles']))));
        if (array() !== $seen) $diagnostics[] = array('code' => 'original_html_articles_by_structure', 'severity' => 'info', 'source_path' => $seen[0], 'source_paths' => $seen, 'message' => sprintf('Dated pages that a list of the design names like articles became posts: %s.', implode(', ', $seen)), 'advice' => 'If one is no article, give the design\'s file structured data that calls it something else, such as an Event, and import again.');
        $lists = $finder->listing(array_map(strval(...), array_keys($found['articles'])));
        if (array() !== $lists) {
            $pages = array_diff_key($lists, $found['articles']);
            $places = array_map(static fn(string|int $file, int $count): string => $file . ' (' . $count . ')', array_keys($pages), $pages);
            if ($lists !== $pages) $places[] = 'the pages of the articles themselves';
            $diagnostics[] = array('code' => 'original_html_article_lists_fixed', 'severity' => 'warning', 'source_path' => (string) array_key_first($pages + $lists), 'source_paths' => array_map(strval(...), array_keys($lists)), 'message' => sprintf('Lists of articles show what the design wrote. A post added, changed or deleted later does not change them yet. They are on: %s.', implode(', ', $places)));
        }

        return $found['articles'];
    }

    /** Whether a page is only an empty place for its script to fill. @param array{html:SourceNode,head:SourceNode,body:SourceNode} $tree */
    private static function isDrawnByScript(array $tree): bool
    {
        $words = '';
        $isEmpty = false;
        foreach ($tree['body']->findAll(static fn(SourceNode $node): bool => true) as $node) {
            if (preg_match('/^(?:h[1-6]|img|picture|video|audio|iframe|object|embed|input|select|textarea)$/', $node->tag)) return false;
            if ('text' === $node->type && !in_array($node->parent?->tag, array('script', 'style', 'noscript'), true)) $words .= ' ' . $node->value;
            if ($node->isElement() && !isset(SourceTreeParser::VOID[$node->tag]) && !in_array($node->tag, array('script', 'style', 'noscript', 'template'), true) && array() === $node->realChildren()) $isEmpty = true;
        }

        return $isEmpty && preg_match_all('/[\p{L}\p{N}]+/u', $words) <= 5
            && null !== $tree['html']->find(static fn(SourceNode $node): bool => 'script' === $node->tag && 1 === preg_match('~^(?:|module|(?:text|application)/(?:java|ecma)script)$~', strtolower(trim((string) $node->attribute('type')))));
    }

    private static function meta(SourceNode $head, string $name): string
    {
        $meta = $head->find(static fn(SourceNode $node): bool => 'meta' === $node->tag && $name === strtolower($node->attribute('name') ?? $node->attribute('property') ?? ''));

        return Whitespace::collapse((string) $meta?->attribute('content'));
    }

    /** The site's own icon files, in the order the home page names them. @return list<string> */
    private static function icons(SourceNode $head, SiteAddresses $addresses, string $file): array
    {
        $links = $head->findAll(static fn(SourceNode $node): bool => 'link' === $node->tag && 1 === preg_match('/(?:^|\s)(?:icon|apple-touch-icon(?:-precomposed)?)(?:\s|$)/i', (string) $node->attribute('rel')));

        return array_values(array_unique(array_filter(array_map(static fn(SourceNode $link): ?string => $addresses->assetFile($addresses->resolve((string) $link->attribute('href'), $file)), $links))));
    }

    /**
     * Every way a page describes each photo.
     *
     * @param array<string,array<string,true>> $alts
     */
    private static function photoAlts(SourceNode $body, SiteAddresses $addresses, string $file, array &$alts): void
    {
        foreach ($body->findAll(static fn(SourceNode $node): bool => 'img' === $node->tag) as $image) {
            $alt = Whitespace::collapse((string) $image->attribute('alt'));
            $photo = '' === $alt ? null : $addresses->assetFile($addresses->resolve((string) $image->attribute('src'), $file));
            if (null !== $photo) $alts[$photo][$alt] = true;
        }
    }

    /**
     * @param array<int,array{group:int,attributes:list<array<string,mixed>>}> $shared
     * @param array{path:string,parent:string,slug:string} $route
     * @param array<string,string> $inlineStyles
     * @param list<array<string,mixed>> $diagnostics
     * @return array<string,mixed>
     */
    private function page(SectionBuilder $builder, SiteAddresses $addresses, string $file, string $html, array $shared, array $route, array &$inlineStyles, array &$diagnostics, string $scripts): array
    {
        $tree = (new SourceTreeParser())->parse($html);
        $name = '' === $route['path'] ? 'home' : str_replace('/', '-', $route['path']);
        $page = $builder->page($tree['body'], $html, $file, $name, new FormPurpose($scripts), $shared);
        $whole = static fn(SourceNode $node): string => $addresses->markup(substr($html, (int) $node->start, $node->end - (int) $node->start), $file);

        $head = array();
        $scripts = '';
        $viewport = null;
        $title = '';
        foreach ($tree['head']->visibleChildren() as $node) {
            $meta = strtolower($node->attribute('name') ?? $node->attribute('property') ?? '');
            if ('script' === $node->tag) $scripts .= $builder->code($node, $html, $file);
            elseif ('title' === $node->tag && '' === $title) $title = Whitespace::collapse($node->text());
            elseif ('meta' === $node->tag && 'viewport' === $meta) $viewport = (string) $node->attribute('content');
            elseif ('base' === $node->tag) $diagnostics[] = array('code' => 'original_html_base_address_ignored', 'severity' => 'warning', 'source_path' => $file, 'message' => 'The page sets a base address for its links, which is not used.');
            elseif ('style' === $node->tag
                || ('link' === $node->tag && preg_match('/stylesheet|icon|preload|preconnect|dns-prefetch|manifest/i', $node->attribute('rel') ?? ''))
                || ('meta' === $node->tag && preg_match('/^(?:description|theme-color|color-scheme|og:.*|twitter:.*)$/', $meta))) $head[] = $node;
        }
        $markup = array_map($whole, $head);
        $editor = array();
        foreach ($head as $index => $node) {
            if ('link' === $node->tag && preg_match('/stylesheet/i', $node->attribute('rel') ?? '')) {
                $address = $addresses->resolve((string) $node->attribute('href'), $file);
                $editor[] = str_starts_with($address, $addresses->assetBase) ? (string) preg_replace('/\.css(?=$|\?)/i', '.editor.css', $address) : $address;
            } elseif ('style' === $node->tag) {
                $this->inlineStyle($addresses->css($node->text(), $file), $name . '-' . $index, $addresses, $inlineStyles, $editor);
            }
        }
        // A style element from the body follows the head's, so equal rules still win in source order.
        foreach ($page['styles'] as $index => $style) {
            $markup[] = $style;
            $this->inlineStyle((string) preg_replace('~^<style[^>]*>|</style\s*>$~i', '', $style), $name . '-body-' . $index, $addresses, $inlineStyles, $editor);
        }

        return array(
            'source_path' => $file,
            'path' => $route['path'],
            'parent' => $route['parent'],
            'slug' => $route['slug'],
            'title' => $title,
            'content' => $page['content'],
            'frame' => array(
                'html' => self::attributes($tree['html']),
                'body' => self::attributes($tree['body']),
                'main' => $page['main'],
                'viewport' => $viewport ?? 'width=device-width, initial-scale=1',
                'head' => implode("\n", $markup),
                'head_scripts' => $scripts,
                'foot_scripts' => implode('', $page['scripts']),
                'sprite' => $page['sprite'],
                'editor_styles' => $editor,
                'part_attributes' => $page['part_attributes'],
            ),
        );
    }

    /** Every script a page runs from the site's own files. @param array<string,string|null> $files */
    private static function scripts(string $html, array $files): string
    {
        preg_match_all('~<script(?![\w-])[^>]*>(.*?)</script~is', $html, $inline);
        $scripts = implode("\n", $inline[1]);
        $left = array_filter($files, static fn(?string $content, string $path): bool => null !== $content && 1 === preg_match('/\.m?js$/i', $path), ARRAY_FILTER_USE_BOTH);
        // A script another script loads counts as well, so the name alone is enough, in the page or in a script it runs.
        for ($named = $html; '' !== $named; $scripts .= $named) {
            $found = array_filter($left, static fn(string $path): bool => 1 === preg_match('~(?<![\w-])' . preg_quote(basename($path), '~') . '~', $named), ARRAY_FILTER_USE_KEY);
            $left = array_diff_key($left, $found);
            $named = array() === $found ? '' : "\n" . implode("\n", $found);
        }

        return $scripts;
    }

    /** @param array<string,string> $inlineStyles @param list<string> $editor */
    private function inlineStyle(string $css, string $name, SiteAddresses $addresses, array &$inlineStyles, array &$editor): void
    {
        $path = 'inline/' . $name . '.editor.css';
        $inlineStyles[$path] = $css;
        $editor[] = $addresses->asset($path);
    }

    /** @return array<string,string> */
    private static function attributes(SourceNode $node): array
    {
        return array_filter($node->attributes, static fn(string $name): bool => 'manifest' !== $name, ARRAY_FILTER_USE_KEY);
    }

    /**
     * A page inside a folder is that folder's child when the folder has a page of
     * its own. Otherwise the names are joined, so no empty page has to be made.
     *
     * @param list<string> $files @param \Closure(string):string $slug
     * @return array<string,array{path:string,parent:string,slug:string}>
     */
    private static function routes(array $files, string $entry, \Closure $slug): array
    {
        $segments = array();
        foreach ($files as $file) {
            $parts = explode('/', (string) preg_replace('~(?:(^|/)index)?\.html?$~i', '', $file));
            $segments[$file] = $file === $entry ? array() : array_values(array_filter($parts, static fn(string $part): bool => '' !== $part));
        }
        uasort($segments, static fn(array $a, array $b): int => count($a) <=> count($b));
        $routes = $byFolder = $taken = array();
        foreach ($segments as $file => $parts) {
            if (array() === $parts) {
                $routes[$file] = array('path' => '', 'parent' => '', 'slug' => '');
                continue;
            }
            $parent = '';
            $rest = $parts;
            for ($depth = count($parts) - 1; $depth > 0; --$depth) {
                $folder = implode('/', array_slice($parts, 0, $depth));
                if (!isset($byFolder[$folder])) continue;
                $parent = $byFolder[$folder];
                $rest = array_slice($parts, $depth);
                break;
            }
            $name = $slug(implode('-', $rest));
            if ('' === $name) $name = 'page';
            $base = '' === $parent ? '' : $parent . '/';
            for ($unique = $name, $number = 2; isset($taken[$base . $unique]); ++$number) $unique = $name . '-' . $number;
            $taken[$base . $unique] = true;
            $byFolder[implode('/', $parts)] = $base . $unique;
            $routes[$file] = array('path' => $base . $unique, 'parent' => $parent, 'slug' => $unique);
        }

        return $routes;
    }

    private static function slug(string $name): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}-]+/u', '-', mb_strtolower($name)), '-');
    }

    private static function text(string $html): string
    {
        if (str_starts_with($html, "\xEF\xBB\xBF")) $html = substr($html, 3);
        if (!mb_check_encoding($html, 'UTF-8')) $html = mb_convert_encoding($html, 'UTF-8', 'Windows-1252');

        // WordPress takes these characters out when it filters a page, which could leave a block comment where there was none.
        $html = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $html);

        return str_replace(array("\r\n", "\r"), "\n", $html);
    }
}
