<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

/**
 * Which headers, footers and menus of the pages are one.
 *
 * Designs mark the page being viewed in its menu, or lay the header over a photo
 * on one page. So parts with the same structure and words, whose links go to the
 * same places, are one part, whatever classes and `aria-` attributes they have.
 * The shared part gets what most pages have, and each page a list of what it has
 * instead, which the host puts back.
 */
final class SharedParts
{
    /** @var list<array{file:string,nth:int,key:string,tags:list<array<string,mixed>>}> */
    private array $parts = array();
    /** @var array<string,list<array{int,int,string}>> Start, length and new text of tags, by file. */
    private array $edits = array();
    /** @var array<string,array<int,array{group:int,attributes:list<array<string,mixed>>}>> */
    private array $shared = array();

    public function __construct(private readonly SiteAddresses $addresses)
    {
    }

    /** Take in the parts of one page, in their order. @param list<array{SourceNode,string}> $found */
    public function add(string $file, string $source, array $found): void
    {
        $seen = array();
        foreach ($found as $nth => list($node, $area)) {
            $tags = array();
            $key = $area . $this->outline($node, $file, $source, false, $tags);
            // Two that are alike on one page, such as one for phones, are not each other's.
            $seen[$key] = ($seen[$key] ?? -1) + 1;
            $this->parts[] = array('file' => $file, 'nth' => $nth, 'key' => $seen[$key] . $key, 'tags' => $tags);
        }
    }

    /** Find out which are the same, once every page is taken in. */
    public function settle(): void
    {
        $number = 0;
        foreach (self::grouped($this->parts, static fn(array $part): string => $part['key']) as $alike) {
            // Where they differ, a link to a section of its own page is the same as that section's whole address, or as the address of the page when others go there.
            $written = array_map(static fn(array $part): array => array_column($part['tags'], 'href'), $alike);
            $differ = array_keys(array_filter($written[0], static fn(?string $href, int $at): bool => count(array_unique(array_column($written, $at))) > 1, ARRAY_FILTER_USE_BOTH));
            foreach ($alike as &$part) foreach ($differ as $at) {
                list($page) = explode('#', (string) $part['tags'][$at]['place']);
                if (!str_starts_with((string) $part['tags'][$at]['href'], '#') || !in_array($page, array_column($written, $at), true)) continue;
                $part['tags'][$at]['place'] = $page;
                $part['tags'][$at]['address'] = strstr($part['tags'][$at]['address'], '#', true);
            }
            unset($part);
            foreach (self::grouped($alike, static fn(array $part): string => serialize(array_map(static fn(int $at): ?string => $part['tags'][$at]['place'], $differ))) as $group) $this->share($group, $number++);
        }
    }

    /** The page's source with its parts as all pages share them. */
    public function source(string $file, string $source): string
    {
        $edits = $this->edits[$file] ?? array();
        usort($edits, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($edits as list($start, $length, $tag)) $source = substr_replace($source, $tag, $start, $length);

        return $source;
    }

    /** What the page's parts are, by their place among them. A menu in no header that only one page has is none. @return array<int,array{group:int,attributes:list<array<string,mixed>>}> */
    public function of(string $file): array
    {
        return $this->shared[$file] ?? array();
    }

    /** @param list<array{file:string,nth:int,key:string,tags:list<array<string,mixed>>}> $group */
    private function share(array $group, int $number): void
    {
        if (!in_array($group[0]['tags'][0]['tag'], array('header', 'footer'), true) && count(array_unique(array_column($group, 'file'))) < 2) return;
        // Many pages may mark the same link of a menu, as articles do, so there each way to write the menu counts once.
        $ways = array_values(self::grouped($group, static fn(array $part): string => serialize(array_column($part['tags'], 'marks'))));
        $ways = array_column($ways, 0);
        $base = array();
        foreach ($group[0]['tags'] as $at => $tag) {
            $names = array_keys(array_merge(...array_map(static fn(array $part): array => $part['tags'][$at]['marks'], $group)));
            foreach ($names as $name) $base[$at][$name] = 'aria-current' === $name ? null : self::usual(array_map(static fn(array $part): ?string => $part['tags'][$at]['marks'][$name] ?? null, $tag['in_menu'] ? $ways : $group));
            $hrefs = array_unique(array_map(static fn(array $part): ?string => $part['tags'][$at]['href'], $group));
            if (count($hrefs) > 1) $base[$at]['href'] = $tag['place'];
        }
        foreach ($group as $part) {
            $rows = $seen = array();
            $links = array();
            for ($at = count($part['tags']) - 1, $link = ''; $at >= 0; --$at) $links[$at] = $link = $base[$at]['href'] ?? $part['tags'][$at]['href'] ?? $link;
            // The part's own tag is there whatever becomes of its links.
            $links[0] = 'a' === $part['tags'][0]['tag'] ? $links[0] : '';
            foreach ($part['tags'] as $at => $tag) {
                $nth = $seen[$tag['tag'] . '|' . $links[$at]] = ($seen[$tag['tag'] . '|' . $links[$at]] ?? -1) + 1;
                $own = $tag['marks'] + array('href' => $tag['href']);
                $set = array();
                foreach ($base[$at] ?? array() as $name => $value) if (($own[$name] ?? null) !== $value) $set[$name] = array($value, $own[$name] ?? null);
                if (array() === $set) continue;
                $rows[] = array('tag' => $tag['tag'], 'link' => $links[$at], 'nth' => $nth, 'set' => $set);
                $this->edits[$part['file']][] = array($tag['start'], strlen($tag['markup']), self::with($tag['markup'], array_map(static fn(array $change): ?string => $change[0], $set), $tag['address']));
            }
            $this->shared[$part['file']][$part['nth']] = array('group' => $number, 'attributes' => $rows);
        }
    }

    /** The structure and words of an element, without its marks and the addresses of its links. @param list<array<string,mixed>> $tags Filled for each tag in it. */
    private function outline(SourceNode $node, string $file, string $source, bool $inMenu, array &$tags): string
    {
        if ('text' === $node->type) return htmlspecialchars((string) preg_replace('/' . Whitespace::CHARACTERS . '+/u', ' ', $node->value));
        // Scripts and styles are each page's own, but a drawing keeps its style.
        if (!$node->isElement() || 'script' === $node->tag || ('style' === $node->tag && 'svg' !== $node->parent?->tag && 'defs' !== $node->parent?->tag)) return '';
        $outline = '<' . $node->tag;
        if (null !== $node->start) {
            $markup = substr($source, $node->start, $node->openEnd - $node->start);
            $attributes = SourceTreeParser::attributes($this->addresses->markup($markup, $file));
            $marks = array_filter($attributes, static fn(string $name): bool => 'class' === $name || str_starts_with($name, 'aria-'), ARRAY_FILTER_USE_KEY);
            // Blocks write a class without spare spaces.
            if (isset($marks['class'])) $marks['class'] = $node->classes();
            $href = 'a' === $node->tag ? $attributes['href'] ?? null : null;
            $address = null !== $href && str_starts_with($href, '#') ? '/' . str_replace('%2F', '/', rawurlencode($file)) . $href : $href;
            $tags[] = array('tag' => $node->tag, 'start' => $node->start, 'markup' => $markup, 'marks' => $marks, 'in_menu' => $inMenu, 'href' => $href, 'address' => $address, 'place' => null === $address ? null : ($address === $href ? $href : $this->addresses->resolve($address, $file)));
            // Where links go is compared once all pages are known.
            if (null !== $href) $attributes['href'] = '';
            $attributes = array_diff_key($attributes, $marks);
            ksort($attributes);
            $outline .= serialize($attributes);
        }
        $outline .= '>';
        // Between tags only, a space is how the file is laid out. Beside words it is part of them.
        $hasWords = array() !== array_filter($node->children, static fn(SourceNode $child): bool => 'text' === $child->type && !$child->isBlank());
        foreach ($node->children as $child) if ($hasWords || !$child->isBlank()) $outline .= $this->outline($child, $file, $source, $inMenu || 'nav' === $node->tag, $tags);

        return $outline . '</>';
    }

    /** What most have. Between equals, the one that says least. @param list<string|null> $values */
    private static function usual(array $values): ?string
    {
        $groups = array_values(self::grouped($values, serialize(...)));
        usort($groups, static fn(array $a, array $b): int => count($b) <=> count($a) ?: (null === $b[0]) <=> (null === $a[0]) ?: strlen((string) $a[0]) <=> strlen((string) $b[0]) ?: strcmp((string) $a[0], (string) $b[0]));

        return $groups[0][0];
    }

    /** A tag with other values. @param array<string,string|null> $values */
    private static function with(string $tag, array $values, ?string $address): string
    {
        $tag = preg_replace_callback('~(?:^<[^ \t\n\f\r/>]+|(?!^)\G)\K' . SourceTreeParser::ATTRIBUTE . '~', static fn(array $match): string => array_key_exists(strtolower($match[2]), $values) ? '' : ('' === $match[1] ? ' ' : '') . $match[0], $tag) ?? $tag;
        // Written from the site's root, the address says the same on every page.
        if (isset($values['href'])) $values['href'] = $address;
        $added = '';
        foreach ($values as $name => $value) if (null !== $value) $added .= ' ' . $name . '="' . SectionBuilder::escape($value) . '"';

        return (string) preg_replace_callback('~\s*/?>$~', static fn(array $end): string => $added . $end[0], $tag);
    }

    /**
     * @template T
     * @param list<T>             $items
     * @param callable(T):string  $key
     * @return array<string,list<T>>
     */
    private static function grouped(array $items, callable $key): array
    {
        $groups = array();
        foreach ($items as $item) $groups['k' . $key($item)][] = $item;

        return $groups;
    }
}
