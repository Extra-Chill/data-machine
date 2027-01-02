<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;

/**
 * Which pages of a site are articles: one dated text among others like it.
 *
 * A feed or structured data says so itself. Otherwise the structure has to, and
 * never the words: trips, shows, products and projects carry dates and stand in
 * lists too, so a page with some signs but not all is named as unclear and stays
 * a page.
 */
final class Articles
{
    private const TYPES = '/^(?:Article|BlogPosting|NewsArticle|OpinionNewsArticle|AnalysisNewsArticle|ReportageNewsArticle|LiveBlogPosting)$/';
    /** A type tools write on any page, as they do og:type. It is no clear mark. */
    private const ANY_PAGE = 'Article';
    /** Structured data of things that are not read but bought, visited, joined or looked at. */
    private const OTHER_TYPES = '/^(?:Product\w*|\w*Event|EventSeries|Course\w*|Service|Offer|Trip|TouristTrip|TouristAttraction|VisualArtwork|CreativeWorkSeries|Hotel\w*|\w*Room|Accommodation|Apartment|House|JobPosting|ProfilePage|Movie|Play|Recipe|ScholarlyArticle|SoftwareApplication|MenuItem)$/';
    private const PRICE = '/\p{Sc}\s?\d|\d\s?\p{Sc}/u';
    private const TIME = '/(?<![\d:.])(?:[01]?\d|2[0-3]):[0-5]\d(?![\d:])/';
    /** Fewer words than this are a card or a notice. */
    private const WORDS = 100;

    /** @var array<string,array<string,mixed>> What each page says about itself, by file. */
    private array $pages = array();
    /** @var array<string,array<string,string>> The days a list gives beside a page, by the page's file and the list's. */
    private array $listed = array();
    /** @var array<string,list<string>> The pages each page lists, in its order. */
    private array $order = array();
    /** @var array<string,array{date:?string,author:string,categories:list<string>}> What the site's feeds say, by page. */
    private array $fed = array();
    /** @var array<string,string> The name of the button that shows a page in a list. */
    private array $filters = array();
    /** @var array<string,array<string,bool>> The pages like each other that a list names, by the file of the list. */
    private array $alike = array();

    /** @param \Closure(string,string):?string $linked The page file a link written in a file names. */
    public function __construct(private readonly \Closure $linked)
    {
    }

    /**
     * Take in one page. Only what it says is kept, so that a large site fits in memory.
     *
     * @param array{html:SourceNode,head:SourceNode,body:SourceNode} $tree
     */
    public function add(string $file, array $tree): void
    {
        $this->pages[$file] = $this->read($tree, $file);
        $this->lists($file, $tree);
    }

    /** Take in a file that may be the site's RSS or Atom feed. */
    public function feed(string $file, string $xml): void
    {
        if (str_contains($xml, '<!DOCTYPE') || !preg_match('/<(?:rss|feed|rdf:RDF)[\s>]/', $xml)) return;
        $document = HtmlSerialization::parseXml($xml);
        if (null === $document) return;
        $path = new \DOMXPath($document);
        // A shop's feed lists products.
        if (0 < (int) $path->evaluate('count(//*[namespace-uri()="http://base.google.com/ns/1.0"])')) return;
        $text = static fn(string $query, \DOMNode $in): string => Whitespace::collapse((string) $path->evaluate('string(' . $query . ')', $in));
        $address = static fn(\DOMNode $in): string => $text('*[local-name()="link"][not(@rel) or @rel="alternate"][1]/@href', $in) ?: $text('*[local-name()="link"][not(@href)][1]', $in);
        $channel = $path->query('//*[local-name()="channel" or local-name()="feed"]')->item(0);
        $site = null === $channel ? '' : $address($channel);
        foreach ($path->query('//*[local-name()="item" or local-name()="entry"]') as $item) {
            $target = $this->fedPage($address($item), $site, $file);
            if (null === $target) continue;
            $date = $text('*[local-name()="pubDate"]', $item);
            $moment = '' === $date ? false : \DateTimeImmutable::createFromFormat(\DATE_RSS, $date);
            $categories = array();
            foreach ($path->query('*[local-name()="category"]', $item) as $category) $categories[] = Whitespace::collapse($category instanceof \DOMElement && $category->hasAttribute('term') ? ($category->getAttribute('label') ?: $category->getAttribute('term')) : $category->textContent);
            $this->fed[$target] = array(
                'date' => $moment ? $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') : self::instant($text('*[local-name()="published" or local-name()="date"][1]', $item)),
                'author' => $text('*[local-name()="creator"][1]', $item) ?: $text('*[local-name()="author"]/*[local-name()="name"]', $item),
                'categories' => array_values(array_unique(array_filter($categories))),
            );
        }
    }

    /** The page a feed's entry is about. Its address may be that of the site where it was first published. */
    private function fedPage(string $link, string $site, string $file): ?string
    {
        if (!preg_match('~^https?://([^/]+)(/[^?#]*)?~i', $link, $match)) return '' === $link ? null : ($this->linked)($link, $file);
        $home = preg_match('~^https?://([^/]+)(/[^?#]*)?~i', $site, $of) ? $of : array('', $match[1], '/');
        if (0 !== strcasecmp($home[1], $match[1])) return null;
        $path = $match[2] ?? '/';
        $folder = rtrim((string) preg_replace('~[^/]*$~', '', $home[2] ?? '/'), '/') . '/';

        return ($this->linked)($path, $file) ?? (str_starts_with($path, $folder) ? ($this->linked)('/' . substr($path, strlen($folder)), $file) : null);
    }

    /**
     * @param string       $entry   The home page, which is never an article.
     * @param list<string> $parents Files that have pages below them.
     * @return array{articles:array<string,array{date:?string,author:string,categories:list<string>,tags:list<string>}>,order:array<string,int>,unclear:array<string,string>,undated:array<string,string>,fixed:array<string,string>,by_structure:list<string>} The unclear ones no structured data would make articles are also in `fixed`. Those found by their place in a list, not because the site calls them articles, are also in `by_structure`. `order` is the place of each article in the longest list, counted from its end.
     */
    public function find(string $entry, array $parents): array
    {
        foreach ($this->fed as $file => $said) {
            if (!isset($this->pages[$file])) continue;
            $this->pages[$file]['structured'] = true;
            foreach ($said as $field => $value) if (null !== $value && '' !== $value && array() !== $value && ('date' === $field || in_array($this->pages[$file][$field], array('', array()), true))) $this->pages[$file][$field] = $value;
        }
        $lists = array();
        foreach (array_keys($this->order) as $from) {
            $alike = $this->alike((string) $from);
            $dated = array_map(strval(...), array_keys(array_filter($alike)));
            $lists[$from] = array('alike' => count($alike) > 1, 'dated' => count($dated) > 1, 'newest_first' => $this->newestFirst((string) $from, $dated), 'marked' => !$this->sameLabel($dated));
        }
        $articles = $unclear = $undated = array();
        foreach ($this->pages as $file => $page) {
            $file = (string) $file;
            if ($file === $entry) continue;
            $inList = $listed = $sameDay = $newestFirst = $marked = false;
            foreach ($this->listed[$file] ?? array() as $from => $days) {
                $own = $this->sameDay($file, $days);
                $inList = $inList || $lists[$from]['alike'];
                $listed = $listed || $own || ($page['several'] && '' !== $days);
                if (!$own || !$lists[$from]['dated']) continue;
                $sameDay = true;
                $newestFirst = $newestFirst || $lists[$from]['newest_first'];
                $marked = $marked || $lists[$from]['marked'];
            }
            if (!$page['structured'] && !$listed && (null === $page['date'] || !$inList)) {
                if ($inList && null !== $page['unread'] && null === ($page['against'] ?? $page['doubt'])) $undated[$file] = $page['unread'];
                continue;
            }
            $reason = $page['against'] ?? ($page['structured'] ? null : $page['doubt']) ?? match (true) {
                in_array($file, $parents, true) => 'it has pages below it',
                $page['structured'] => $page['named'] || null !== $page['date'] || $inList ? null : 'it gives no date and is in no list of similar pages',
                !$sameDay => 'no list gives its date beside those of similar pages',
                !$newestFirst => 'the list it is in does not start with the newest',
                !$marked => 'the same words stand beside the date on every page like it, so the date may be for something else',
                !$page['marked'] => 'neither its text nor its date is marked as that of an article',
                default => null,
            };
            if (null !== $reason) {
                $unclear[$file] = $reason;
                continue;
            }
            $articles[$file] = array('date' => $page['date'], 'author' => $page['author'], 'categories' => $page['categories'], 'tags' => $page['tags']);
        }
        if (array() !== $articles) $this->terms($articles);

        return array('articles' => $articles, 'order' => $this->places(array_map(strval(...), array_keys($articles))), 'unclear' => $unclear, 'undated' => $undated, 'fixed' => array_filter($unclear, fn(string|int $file): bool => null !== $this->pages[$file]['against'], ARRAY_FILTER_USE_KEY), 'by_structure' => array_map(strval(...), array_keys(array_filter($articles, fn(string|int $file): bool => !$this->pages[$file]['structured'], ARRAY_FILTER_USE_KEY))));
    }

    /** The place of each article in the list that names most of them, from its end. @param list<string> $files @return array<string,int> */
    private function places(array $files): array
    {
        $longest = array();
        foreach ($this->order as $listed) {
            $found = array_values(array_intersect($listed, $files));
            if (count($found) > count($longest)) $longest = $found;
        }

        return array_flip(array_reverse(array_values(array_unique(array_merge($longest, $files)))));
    }

    /** How many of the given pages each page lists. @param list<string> $files @return array<string,int> */
    public function listing(array $files): array
    {
        return array_filter(array_map(static fn(array $listed): int => count(array_intersect($listed, $files)), $this->order));
    }

    /** The pages a list names that could be articles themselves, and whether it gives each its own date. @return array<string,bool> */
    private function alike(string $from): array
    {
        if (array() === $this->alike) foreach ($this->listed as $file => $lists) {
            if (null === $this->pages[$file]['against'] && ($this->pages[$file]['structured'] || null === $this->pages[$file]['doubt'])) foreach ($lists as $list => $days) $this->alike[$list][$file] = $this->sameDay((string) $file, $days);
        }

        return $this->alike[$from] ?? array();
    }

    /** Articles are listed with the newest first, and what is still to come with the nearest first. @param list<string> $files */
    private function newestFirst(string $from, array $files): bool
    {
        $before = null;
        foreach (array_intersect($this->order[$from], $files) as $file) {
            $day = substr((string) $this->pages[$file]['date'], 0, 10);
            if (null !== $before && $day > $before) return false;
            $before = $day;
        }

        return true;
    }

    /** Whether the same words stand beside the date on each page: they name the date and not the page. @param list<string> $files */
    private function sameLabel(array $files): bool
    {
        $labels = array_map(fn(string $file): string => $this->pages[$file]['label'], array_map(strval(...), $files));

        return '' !== ($labels[0] ?? '') && 1 === count(array_unique($labels));
    }

    /** Whether a list gives a page the date the page gives itself. */
    private function sameDay(string $file, string $days): bool
    {
        return null !== $this->pages[$file]['date'] && str_contains($days, substr($this->pages[$file]['date'], 0, 10));
    }

    /**
     * @param array{html:SourceNode,head:SourceNode,body:SourceNode} $tree
     * @return array{structured:bool,named:bool,date:?string,marked:bool,several:bool,unread:?string,author:string,categories:list<string>,tags:list<string>,label:string,against:?string,doubt:?string}
     */
    private function read(array $tree, string $file): array
    {
        $data = $this->structured($tree);
        $main = $tree['body']->findTag('main') ?? $tree['body'];
        $page = $data + array('marked' => false, 'several' => false, 'unread' => null, 'label' => '', 'against' => null, 'doubt' => null);
        $nodes = self::reading($main);
        $headings = array_values(array_filter($nodes, static fn(SourceNode $node): bool => 'h1' === $node->tag && $node->hasText()));
        if (1 !== count($headings)) {
            $page['against'] = 'it has not one main heading';

            return $page;
        }
        $title = Whitespace::collapse($headings[0]->text());

        // The part above the text: its date, labels and who wrote it. The text starts at the first long paragraph after the next one.
        $top = array();
        $long = $words = $paragraphs = 0;
        $after = false;
        foreach ($nodes as $node) {
            $after = $after || $node === $headings[0];
            if ('p' === $node->tag) {
                $count = self::words($node->text());
                $words += $count;
                if ($count >= 20) ++$paragraphs;
                if ($after && $count >= 20) ++$long;
            }
            // What stands below another heading belongs to that one. A heading right beside the title is its second line.
            if ($after && 1 === preg_match('/^h[2-6]$/', $node->tag) && $node->parent !== $headings[0]->parent) $long = 2;
            if ($long < 2) $top[] = $node;
        }
        $dates = array();
        foreach ($top as $node) {
            if ('time' === $node->tag) {
                $day = preg_match('/^\d{4}-\d{2}-\d{2}(?=$|T| )/', (string) $node->attribute('datetime'), $match) ? $match[0] : self::day($node->text());
                if (null === $day) continue;
                $dates[$day] = $node;
                if ('datepublished' === strtolower((string) $node->attribute('itemprop'))) $page['date'] ??= $day;
            } elseif ('text' === $node->type && null === self::ancestor($node, array('time', 'h1'))) {
                foreach (self::parts($node->value) as $part) if (null !== $day = self::day($part)) $dates[$day] = $node;
            }
        }
        foreach ($top as $node) if ('text' === $node->type && null === self::ancestor($node, array('h1'))) foreach (self::parts($node->value) as $part) if (self::isUnreadDate($part)) $page['unread'] ??= $part;
        $given = null !== $page['date'];
        $short = $words < self::WORDS || $paragraphs < 2;
        // A day on a short marked page may be that of a trip or a party.
        if (!$given && !($page['named'] && $short) && 1 === count($dates)) $page['date'] = (string) array_key_first($dates);
        if (1 === count($dates)) $page['label'] = self::label(reset($dates), $title);
        foreach ($top as $node) if ('' === $page['author'] && $node->isElement() && self::isAuthor($node)) $page['author'] = Whitespace::collapse($node->text());
        foreach ($nodes as $node) {
            if ('a' !== $node->tag) continue;
            $rel = preg_split('/\s+/', strtolower((string) $node->attribute('rel'))) ?: array();
            $text = Whitespace::collapse($node->text());
            if ('' === $text || self::words($text) > 4) continue;
            if (in_array('category', $rel, true)) $page['categories'][] = $text;
            elseif (in_array('tag', $rel, true)) $page['tags'][] = ltrim($text, '#');
        }
        $page['categories'] = array_values(array_unique($page['categories']));
        $page['tags'] = array_values(array_unique($page['tags']));

        $page['marked'] = null !== self::ancestor($headings[0], array('article')) || array() !== array_filter($dates, static fn(SourceNode $node): bool => 'time' === $node->tag);
        $page['against'] = match (true) {
            null !== $page['against'] => $page['against'],
            self::holdsSeveral($main, $headings[0]) => 'it holds several articles',
            !$page['named'] && $short =>'it has little text to read',
            default => null,
        };
        $page['several'] = !$given && count($dates) > 1;
        $page['doubt'] = match (true) {
            $page['several'] => 'it gives several dates',
            self::asks($main) => 'it has a form to fill in',
            self::sells($nodes) => 'it gives a price',
            self::hasTime($top) => 'it gives a time of day',
            default => null,
        };

        return $page;
    }

    /**
     * What the page's structured data and metadata say.
     *
     * @param array{html:SourceNode,head:SourceNode,body:SourceNode} $tree
     * @return array{structured:bool,named:bool,date:?string,author:string,categories:list<string>,tags:list<string>,against?:string} `named`: its author clearly calls it an article.
     */
    private function structured(array $tree): array
    {
        $found = array('structured' => false, 'named' => false, 'date' => null, 'author' => '', 'categories' => array(), 'tags' => array());
        $rows = array();
        foreach ($tree['html']->findAll(static fn(SourceNode $node): bool => 'script' === $node->tag && 'application/ld+json' === strtolower(trim((string) $node->attribute('type')))) as $script) {
            $data = json_decode($script->text(), true);
            if (!is_array($data)) continue;
            foreach (array_is_list($data) ? $data : array($data) as $row) if (is_array($row)) array_push($rows, $row, ...array_filter(is_array($row['@graph'] ?? null) ? $row['@graph'] : array(), 'is_array'));
        }
        $articles = array();
        foreach ($rows as $row) foreach ((array) ($row['@type'] ?? array()) as $type) {
            if (!is_string($type)) continue;
            if (preg_match(self::TYPES, $type)) {
                $articles[] = $row;
                $found['named'] = $found['named'] || self::ANY_PAGE !== $type;
            } elseif (preg_match(self::OTHER_TYPES, $type)) $found['against'] = 'its structured data calls it something else';
        }
        if (count($articles) > 1) $found['against'] = 'it holds several articles';
        $first = static fn(mixed $value): string => Whitespace::collapse(is_string($value) ? $value : (is_array($value) ? (is_string($value['name'] ?? $value[0]['name'] ?? $value[0] ?? null) ? ($value['name'] ?? $value[0]['name'] ?? $value[0]) : '') : ''));
        $list = static fn(mixed $value): array => array_values(array_filter(array_map(static fn(mixed $item): string => is_string($item) ? Whitespace::collapse($item) : '', is_array($value) ? $value : explode(',', is_string($value) ? $value : ''))));
        if (1 === count($articles)) {
            $found['structured'] = true;
            $found['date'] = self::instant((string) ($articles[0]['datePublished'] ?? ''));
            $found['author'] = $first($articles[0]['author'] ?? '');
            $found['categories'] = is_array($articles[0]['articleSection'] ?? null) ? $list($articles[0]['articleSection']) : array_filter(array($first($articles[0]['articleSection'] ?? '')));
            $found['tags'] = $list($articles[0]['keywords'] ?? '');
        }
        foreach ($tree['html']->findAll(static fn(SourceNode $node): bool => 'meta' === $node->tag) as $meta) {
            $value = Whitespace::collapse((string) $meta->attribute('content'));
            if ('' === $value) continue;
            switch (strtolower($meta->attribute('property') ?? $meta->attribute('name') ?? '')) {
                case 'og:type': $found['structured'] = $found['structured'] || 'article' === strtolower($value); break;
                case 'article:published_time': $found['date'] ??= self::instant($value); break;
                case 'article:section': $found['categories'][] = $value; break;
                case 'article:tag': $found['tags'][] = $value; break;
            }
        }
        $found['structured'] = $found['structured'] || null !== $tree['body']->find(static fn(SourceNode $node): bool => 1 === preg_match('~schema\.org/(?:BlogPosting|NewsArticle|Article)$~', trim((string) $node->attribute('itemtype'))) && null !== $node->findTag('h1'));

        return $found;
    }

    /**
     * Which pages a page lists, in which order, and the days it gives beside each.
     *
     * @param array{html:SourceNode,head:SourceNode,body:SourceNode} $tree
     */
    private function lists(string $from, array $tree): void
    {
        $targets = $links = $alone = $names = array();
        foreach ($tree['body']->findAll(static fn(SourceNode $node): bool => 'a' === $node->tag && null !== $node->attribute('href')) as $link) {
            $target = ($this->linked)((string) $link->attribute('href'), $from);
            if (null === $target) continue;
            $targets[spl_object_id($link)] = $target;
            if ($target !== $from && null === self::ancestor($link, array('nav', 'menu')) && (null === self::ancestor($link, array('header', 'footer')) || null !== self::ancestor($link, array('main', 'article')))) $links[] = array($link, $target);
        }
        self::alone($tree['body'], $targets, $alone);
        foreach ($tree['body']->findAll(static fn(SourceNode $node): bool => in_array($node->tag, array('button', 'option', 'input', 'a'), true)) as $button) {
            $text = Whitespace::collapse($button->text());
            if ('' === $text || self::words($text) > 4) continue;
            foreach ($button->attributes as $name => $value) if (('value' === $name || str_starts_with($name, 'data-')) && '' !== trim($value)) $names[mb_strtolower(trim($value))] = $text;
        }
        foreach ($links as [$link, $target]) {
            $entry = $link;
            // The entry is what belongs to this link alone.
            while (null !== $entry->parent && !in_array($entry->parent->tag, array('main', 'body', 'dialog'), true)
                && $target === ($alone[spl_object_id($entry->parent)] ?? null)) $entry = $entry->parent;
            // A card with one heading is about one page, also when it links to its subjects.
            $card = self::ancestor($entry, array('article', 'li'));
            if (null !== $card && 1 === count($card->findAll(static fn(SourceNode $node): bool => 1 === preg_match('/^h[1-6]$/', $node->tag)))) $entry = $card;
            $days = '';
            foreach (array_merge(array($entry), $entry->findAll(static fn(SourceNode $node): bool => true)) as $node) {
                $day = 'time' === $node->tag && preg_match('/^\d{4}-\d{2}-\d{2}(?=$|T| )/', (string) $node->attribute('datetime'), $match) ? $match[0] : null;
                if (null === $day && 'text' === $node->type) foreach (self::parts($node->value) as $part) $day ??= self::day($part);
                if (null !== $day && !str_contains($days, $day)) $days .= $day . ' ';
                if (count($names) < 2 || isset($this->filters[$target])) continue;
                foreach ($node->attributes as $name => $value) if (str_starts_with($name, 'data-') && isset($names[mb_strtolower(trim($value))])) $this->filters[$target] = $names[mb_strtolower(trim($value))];
            }
            if (!isset($this->listed[$target][$from])) $this->order[$from][] = $target;
            $this->listed[$target][$from] = ($this->listed[$target][$from] ?? '') . $days;
        }
    }

    /**
     * The one page everything in an element links to, or false when it links to several.
     *
     * @param array<int,string>       $targets Page each link goes to, by object id.
     * @param array<int,string|false> $alone   Filled for every element with links, by object id.
     */
    private static function alone(SourceNode $node, array $targets, array &$alone): string|false|null
    {
        $one = $targets[spl_object_id($node)] ?? null;
        foreach ($node->visibleChildren() as $child) {
            $inside = self::alone($child, $targets, $alone);
            if (null !== $inside) $one = null === $one || $one === $inside ? $inside : false;
        }
        if (null !== $one) $alone[spl_object_id($node)] = $one;

        return $one;
    }

    /**
     * Categories the design shows but does not mark: the buttons its list is filtered by, or a label
     * beside the date. They count when every article has one and two of them share one.
     *
     * @param array<string,array{date:?string,author:string,categories:list<string>,tags:list<string>}> $articles
     */
    private function terms(array &$articles): void
    {
        $open = array_filter($articles, static fn(array $article): bool => array() === $article['categories']);
        if (count($open) < 2) return;
        $labels = array_filter(array_map(static fn(array $page): string => $page['label'], array_intersect_key($this->pages, $open)), static fn(string $label): bool => '' !== $label);
        // A capital in a later word makes it a name, such as that of the writer.
        if (array() !== preg_grep('/\s\p{Lu}/u', $labels)) $labels = array();
        foreach (array(array_intersect_key($this->filters, $open), $labels) as $names) {
            if (count($names) !== count($open) || ($names === $labels && in_array(count(array_unique($names)), array(1, count($names)), true))) continue;
            foreach ($names as $file => $name) $articles[$file]['categories'] = array($name);

            return;
        }
    }

    /** The one short label that stands beside a date, such as "Growing" in "Growing 18 May 2026". */
    private static function label(SourceNode $date, string $title): string
    {
        while ('text' === $date->type || (null !== $date->parent && 1 === count($date->parent->realChildren()))) {
            if (null === $date->parent) return '';
            $date = $date->parent;
        }
        $found = array();
        foreach ($date->parent?->realChildren() ?? array() as $beside) {
            if ($beside === $date) continue;
            $text = Whitespace::collapse($beside->text());
            // Words that are not an element of their own are a sentence, a count or a place.
            if (!$beside->isElement() || preg_match('/^(?:h[1-6]|p|img|svg|a|button|time)$/', $beside->tag) || null !== $beside->findTag('h1')) return '';
            if ('' === $text || $text === $title || self::words($text) > 3 || preg_match('/\d|[.,:|\/]/', $text) || self::isAuthor($beside)) return '';
            $found[] = $text;
        }

        return 1 === count($found) ? $found[0] : '';
    }

    private static function isAuthor(SourceNode $node): bool
    {
        return 'author' === strtolower((string) $node->attribute('itemprop')) || in_array('author', preg_split('/\s+/', strtolower((string) $node->attribute('rel'))) ?: array(), true);
    }

    /** The pieces of a line such as "Peru / 9 April 2025". @return list<string> */
    private static function parts(string $line): array
    {
        $line = Whitespace::collapse(str_replace("\u{A0}", ' ', $line));

        return array_merge(array($line), preg_split('~\s+[|/·•–—-]\s+~u', $line) ?: array());
    }

    /** A date as `Y-m-d`, or null when the text is anything else or may be read in two ways. */
    private static function day(string $text): ?string
    {
        // "Tuesday, 4 March 2026" gives the same day without its first word.
        $text = trim((string) preg_replace('/^\p{L}+,\s+/u', '', trim($text)));
        if (strlen($text) > 40 || !preg_match('/\d{4}/', $text) || preg_match('~^\d{1,2}[/-]\d{1,2}[/-]\d{4}$~', $text)) return null;
        $date = PublicationDate::normalize($text) ?? PublicationDate::fromVisibleText($text);

        return null === $date ? null : substr($date, 0, 10);
    }

    /** Whether a text is a date that day() leaves alone: in numbers only, where day and month look alike, or without its year. */
    private static function isUnreadDate(string $text): bool
    {
        return null === self::day($text) && (self::isInNumbers($text) || (1 === preg_match('/^(?:\D*\b\d{1,2}\b\D*)$/u', $text) && (null !== self::day($text . ' 2000') || null !== self::day($text . ', 2000') || null !== self::day($text . ' de 2000'))));
    }

    public static function isInNumbers(string $text): bool
    {
        return 1 === preg_match('~^\d{1,2}([./-])\d{1,2}\1(?:\d{2}|\d{4})$~', $text);
    }

    /** A machine's date: a day, or a moment in UTC when the source gives one. */
    private static function instant(string $value): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return null === PublicationDate::normalize($value) ? null : $value;

        return PublicationDate::normalize($value) ?? (preg_match('/^\d{4}-\d{2}-\d{2}(?=T)/', $value, $match) && null !== PublicationDate::normalize($match[0]) ? $match[0] : null);
    }

    /** What is there to read: not the menus, pop-ups, forms and side notes. @return list<SourceNode> */
    private static function reading(SourceNode $node): array
    {
        $found = array();
        foreach ($node->visibleChildren() as $child) {
            if ($child->isComment() || in_array($child->tag, array('nav', 'aside', 'dialog', 'form', 'script', 'style', 'svg', 'noscript'), true) || (in_array($child->tag, array('header', 'footer'), true) && 'body' === $node->tag)) continue;
            $found[] = $child;
            array_push($found, ...self::reading($child));
        }

        return $found;
    }

    /** A page of news in full: pieces with headings of their own, and the page's heading in none of them. */
    private static function holdsSeveral(SourceNode $main, SourceNode $heading): bool
    {
        if (null !== self::ancestor($heading, array('article'))) return false;

        return count($main->findAll(static fn(SourceNode $node): bool => 'article' === $node->tag && null === self::ancestor($node, array('a', 'aside')) && null !== $node->find(static fn(SourceNode $inner): bool => 1 === preg_match('/^h[2-4]$/', $inner->tag)) && count($node->findAll(static fn(SourceNode $inner): bool => 'p' === $inner->tag && self::words($inner->text()) >= 20)) > 0)) > 1;
    }

    /** Whether the page asks for more than a search or an address for a newsletter. */
    private static function asks(SourceNode $main): bool
    {
        foreach ($main->findAll(static fn(SourceNode $node): bool => 'form' === $node->tag) as $form) {
            $fields = $form->findAll(static fn(SourceNode $node): bool => in_array($node->tag, array('textarea', 'select'), true) || ('input' === $node->tag && !in_array(strtolower((string) $node->attribute('type')), array('hidden', 'submit', 'button', 'checkbox', 'search'), true)));
            if (count($fields) > 2) return true;
        }

        return false;
    }

    /** @param list<SourceNode> $nodes */
    private static function sells(array $nodes): bool
    {
        foreach ($nodes as $node) if ('text' === $node->type && null === self::ancestor($node, array('p', 'blockquote', 'figcaption', 'pre', 'code')) && preg_match(self::PRICE, $node->value)) return true;

        return false;
    }

    /** @param list<SourceNode> $nodes */
    private static function hasTime(array $nodes): bool
    {
        foreach ($nodes as $node) if ('text' === $node->type && self::words($node->value) <= 12 && preg_match(self::TIME, $node->value)) return true;

        return false;
    }

    /** @param list<string> $tags */
    private static function ancestor(SourceNode $node, array $tags): ?SourceNode
    {
        for ($up = $node->parent; null !== $up; $up = $up->parent) if (in_array($up->tag, $tags, true)) return $up;

        return null;
    }

    private static function words(string $text): int
    {
        // Languages written without spaces: two characters count as a word.
        return (int) preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}]{2}|[\p{L}\p{M}\p{N}\'’-]+/u', $text);
    }
}
