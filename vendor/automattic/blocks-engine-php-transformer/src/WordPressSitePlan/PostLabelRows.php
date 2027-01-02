<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Path\RouteSlug;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/**
 * The tag rows of posts' own articles: an optional short label or icon,
 * separators, and links to exactly the post's tags. A row renders with
 * core/post-terms, which prints nothing for a post without tags.
 *
 * The row's own box becomes the block's wrapper, so it disappears with the
 * tags. A box that posts without tags print empty stays around the block.
 */
final class PostLabelRows
{
    /** Classes the engine or WordPress adds, which no captured element carries. */
    private const GENERATED_CLASS = '/^(?:blocks-engine-|be-|wp-|has-|is-)/';
    /** Classes of the paragraph a row was lowered to, meaningless on another block. */
    private const PARAGRAPH_CLASSES = array('blocks-engine-empty-visual-group', 'blocks-engine-synthetic-paragraph', 'blocks-engine-source-box-paragraph', 'blocks-engine-lowered-paragraph', 'blocks-engine-synthetic-blockified-item');
    private const MEDIA = '/<(?:a|button|img|svg|input|video|iframe)\b/i';
    /** Elements core/post-terms can print inside its prefix, which is filtered as post content. */
    private const LABEL_TAGS = array('span', 'i', 'b', 'strong', 'em', 'mark', 'small', 'img', 'p', 'figure');
    private const MAX_LABEL_LENGTH = 40;
    private const SEPARATOR = '@@separator@@';

    /** @var array<string,array<string,string>> Term slug => name by post; the slug only binds a link when a link proved the term. */
    private array $terms = array();
    /** @var array<string,true> Slugs proven by links, whose rows must link to them. */
    private array $linkedSlugs = array();
    /** @var array<string,array{levels:list<array{markup:string,classes:string}>,separators:array<string,int>,posts:int}> Most used first. */
    private array $designs = array();
    /** @var array<string,string> Source HTML of the posts without tags. */
    private array $untagged = array();
    /** @var array<string,array<string,true>> Classes of the empty elements each untagged post's source prints. */
    private array $emptyElements = array();

    /**
     * @param array<int,array<string,mixed>> $entities
     * @param array<int,array<string,mixed>> $posts
     * @param array<string,string> $sourceHtml Captured HTML by source path.
     */
    public function __construct(array $entities, array $posts = array(), array $sourceHtml = array())
    {
        foreach ($entities as $entity) {
            if ('post_tag' !== ($entity['taxonomy'] ?? null)) continue;
            foreach ($entity['membership_source_paths'] as $source) $this->terms[$source][$entity['slug']] = $entity['name'];
            if (TaxonomyProjection::LINK_PROVENANCE === ($entity['provenance'] ?? null)) $this->linkedSlugs[$entity['slug']] = true;
        }
        if (array() === $this->terms) return;
        foreach ($posts as $post) if (!isset($this->terms[$post['source_path']])) $this->untagged[$post['source_path']] = $sourceHtml[$post['source_path']] ?? '';
        foreach ($posts as $post) {
            if (!isset($this->terms[$post['source_path']])) continue;
            foreach ($this->rows(new BlockMarkupIndex($post['canonical_block_markup']), $post) as $row) {
                $design = &$this->designs[self::designKey($row)];
                $design['levels'] ??= $row['levels'];
                $design['posts'] = ($design['posts'] ?? 0) + 1;
                $design['separators'] ??= array();
                if (null !== $row['separator']) $design['separators'][$row['separator']] = ($design['separators'][$row['separator']] ?? 0) + 1;
                unset($design);
            }
        }
        uasort($this->designs, static fn(array $a, array $b): int => $b['posts'] <=> $a['posts']);
    }

    /** @param array<string,mixed> $post @return array<int,string> Replacement markup by block offset. */
    public function slots(BlockMarkupIndex $index, array $post): array
    {
        if ('post' !== ($post['post_type'] ?? null) || array() === $this->terms) return array();
        $slots = array();
        if (isset($this->terms[$post['source_path']])) {
            foreach ($this->rows($index, $post) as $row) {
                $design = $this->designs[self::designKey($row)] ?? null;
                $levels = $design['levels'] ?? $row['levels'];
                $slots[$row['offset']] = self::withSeparator($levels[array_key_last($levels)]['markup'], $row['separator'] ?? self::separator($design));
            }
            return $slots;
        }
        // The empty counterpart of a row's box holds the same block.
        $empty = array();
        foreach ($this->designs as $design) foreach ($design['levels'] as $level) {
            if ('' !== $level['classes']) $empty[$level['classes']] ??= self::withSeparator($level['markup'], self::separator($design));
        }
        if (array() === $empty) return array();
        $article = null;
        $end = 0;
        foreach ($index->ranges() as $range) {
            if ($range['offset'] < $end) continue;
            $slice = substr($index->markup, $range['offset'], $range['length']);
            $classes = self::sourceClasses((string) (PostBlocks::sourceAttributes($slice)['className'] ?? ''));
            if (!isset($empty[$classes]) || '' !== ListingExcerptProjection::text($slice) || preg_match(self::MEDIA, $slice)) continue;
            $article ??= array(self::titleLandmark($index, $post));
            if ($article[0] !== self::landmark($index, $range)) continue;
            $slots[$range['offset']] = $empty[$classes];
            $end = $range['offset'] + $range['length'];
        }
        return $slots;
    }

    /**
     * A listing card's row of its post's tags, as the block that prints them
     * for any post. A control the source hides in the row (a "more" button
     * for rows that overflow) is not part of it.
     *
     * @param array<string,mixed> $post
     */
    public function cardSlot(string $row, array $post): ?string
    {
        $terms = $this->terms[$post['source_path']] ?? array();
        if (array() === $terms || !preg_match('/\brel="[^"]*\btag\b/i', $row)) return null;
        $document = PostBlocks::document('<div>' . $row . '</div>');
        foreach (iterator_to_array($document->getElementsByTagName('span')) as $element) {
            if ('true' === $element->getAttribute('aria-hidden') && str_starts_with(array_column(CssRuleAnalyzer::declarations($element->getAttribute('style'), array('display')), 'value', 'name')['display'] ?? '', 'none')) $element->parentNode?->removeChild($element);
        }
        $serialize = PostBlocks::serializer($row, $document);
        $row = implode('', array_map($serialize, iterator_to_array($document->getElementsByTagName('div')->item(0)?->childNodes ?? array())));
        $index = new BlockMarkupIndex($row);
        $range = $index->ranges()[0] ?? null;
        $read = null === $range ? null : $this->read($index, $range, $terms);
        $levels = null === $read ? null : $this->levels($index, array($range), $read, count($terms));
        return null === $levels ? null : self::withSeparator($levels[0]['markup'], $read['separator'] ?? ' ');
    }

    /**
     * The row boxes most of these posts share, outermost first.
     *
     * @param array<int,array<string,mixed>> $posts
     * @return list<string>
     */
    public function sharedBoxes(array $posts): array
    {
        if (array() === $this->designs) return array();
        $lists = array();
        foreach ($posts as $post) {
            if (!isset($this->terms[$post['source_path']])) continue;
            $boxes = array_values($this->slots(new BlockMarkupIndex($post['canonical_block_markup']), $post));
            if (array() === $boxes) continue;
            $key = implode("\0", $boxes);
            $lists[$key] ??= array('boxes' => $boxes, 'posts' => 0);
            ++$lists[$key]['posts'];
        }
        usort($lists, static fn(array $a, array $b): int => $b['posts'] <=> $a['posts']);
        return $lists[0]['boxes'] ?? array();
    }

    /**
     * Whether a post whose template lacks these boxes can render them unseen:
     * it has no tags, and its source prints each remaining box empty.
     *
     * @param array<string,mixed> $post @param list<string> $boxes
     */
    public function rendersNothing(array $post, array $boxes): bool
    {
        if (!isset($this->untagged[$post['source_path']])) return false;
        foreach ($boxes as $box) {
            if (str_starts_with($box, '<!-- wp:post-terms ')) continue;
            if (!isset($this->emptyElements($post['source_path'])[self::sourceClasses((string) (PostBlocks::sourceAttributes($box)['className'] ?? ''))])) return false;
        }
        return true;
    }

    /** The template without its row boxes, which render only for tagged posts. */
    public function withoutBoxes(string $template): string
    {
        foreach ($this->designs as $design) {
            foreach (array_reverse($design['levels']) as $level) {
                foreach (array_keys($design['separators'] + array(self::separator($design) => 0)) as $separator) $template = str_replace(self::withSeparator($level['markup'], (string) $separator), '', $template);
            }
        }
        return $template;
    }

    /** @param array{levels:list<array{markup:string,classes:string}>} $row */
    private static function designKey(array $row): string
    {
        // Marker hashes and measured geometry differ between documents.
        return preg_replace('/blocks-engine-(?:richtext|semantic)-\K[a-f0-9]+(?=-\d)|be-inline-geometry-\K[\w-]+/', '', $row['levels'][array_key_last($row['levels'])]['markup']) ?? '';
    }

    /** @param array{separators:array<string,int>}|null $design A post with one tag shows no separator: its peers do. */
    private static function separator(?array $design): string
    {
        $separators = $design['separators'] ?? array();
        arsort($separators);
        return (string) (array_key_first($separators) ?? ' ');
    }

    private static function withSeparator(string $markup, string $separator): string
    {
        return str_replace(self::SEPARATOR, substr(BlockAttributes::encode(array($separator)), 2, -2), $markup);
    }

    /**
     * The post's tag rows, each at its outermost box. Levels run from the
     * replaced row outward; a level's classes name the box it keeps, if any.
     *
     * @param array<string,mixed> $post
     * @return list<array{offset:int,separator:?string,levels:non-empty-list<array{markup:string,classes:string}>}>
     */
    private function rows(BlockMarkupIndex $index, array $post): array
    {
        $terms = $this->terms[$post['source_path']] ?? array();
        if (array() === $terms || !preg_match('/\brel="[^"]*\btag\b/i', $index->markup)) return array();
        $holds = static fn(array $range): bool => count($terms) === preg_match_all('/<a\b/i', substr($index->markup, $range['offset'], $range['length']));
        $rows = array();
        $article = null;
        foreach ($index->ranges() as $range) {
            if (!$holds($range) || !preg_match('/\brel="[^"]*\btag\b/i', substr($index->markup, $range['offset'], $range['length']))) continue;
            foreach ($index->children($range) as $child) if ($holds($child)) continue 2;
            $read = $this->read($index, $range, $terms);
            if (null === $read) continue;
            $article ??= array(self::titleLandmark($index, $post));
            if ($article[0] !== self::landmark($index, $range) || self::inCard($index, $range, $post)) continue;
            // Boxes around the links, while they add nothing but the label.
            $chain = array($range);
            for ($parent = $index->parent($range); null !== $parent; $parent = $index->parent($parent)) {
                $outer = $holds($parent) && null === self::landmarkTag($index, $parent) ? $this->read($index, $parent, $terms) : null;
                if (null === $outer) {
                    // A label the block cannot hold would stay behind for posts without tags.
                    if (self::followsLabel($index, $parent, $chain[0])) continue 2;
                    break;
                }
                array_unshift($chain, $parent);
                $read = $outer;
            }
            $levels = $this->levels($index, $chain, $read, count($terms));
            if (null !== $levels) $rows[] = array('offset' => $chain[0]['offset'], 'separator' => $read['separator'], 'levels' => $levels);
        }
        return $rows;
    }

    /**
     * Read a block as a tag row: the elements that each hold all of it, then
     * its label, links and separator. Null when it holds anything else.
     *
     * @param array{offset:int,length:int} $range @param array<string,string> $terms
     * @return array{frames:list<\DOMElement>,prefix:string,separator:?string}|null
     */
    private function read(BlockMarkupIndex $index, array $range, array $terms): ?array
    {
        $slice = substr($index->markup, $range['offset'], $range['length']);
        $limit = strlen(implode('', $terms)) + 8 * self::MAX_LABEL_LENGTH + 16 * count($terms);
        if (strlen(ListingExcerptProjection::text($slice)) > $limit) return null;
        $document = PostBlocks::document('<div>' . $slice . '</div>');
        $frame = $document->getElementsByTagName('div')->item(0);
        $frames = array();
        while ($frame instanceof \DOMElement) {
            $content = array_values(array_filter(iterator_to_array($frame->childNodes), static fn(\DOMNode $node): bool => !$node instanceof \DOMComment && ($node instanceof \DOMElement || '' !== trim($node->textContent))));
            if (1 !== count($content) || !$content[0] instanceof \DOMElement || 'a' === $content[0]->tagName) break;
            $frame = $frames[] = $content[0];
        }
        if (!$frame instanceof \DOMElement) return null;
        $label = $links = $separators = array();
        if (!self::parts($frame, $label, $links, $separators) || count($links) !== count($terms)) return null;
        foreach ($links as $link) {
            $slug = array_search(ListingExcerptProjection::text(htmlspecialchars($link->textContent, ENT_QUOTES, 'UTF-8')), $terms, true);
            if (false === $slug || !in_array('tag', preg_split('/\s+/', strtolower($link->getAttribute('rel'))) ?: array(), true) || !$this->linksTo($link, (string) $slug)) return null;
            unset($terms[$slug]);
        }
        $trailing = array_pop($separators);
        $separators = array_unique($separators);
        if ('' !== trim((string) $trailing) || count($separators) > 1 || (array() !== $separators && 1 !== preg_match('/^[^\p{L}\p{N}]{0,10}$/u', $separators[0]))) return null;
        $prefix = self::prefix($label, PostBlocks::serializer($slice, $document));
        return null === $prefix ? null : array('frames' => $frames, 'prefix' => $prefix, 'separator' => $separators[0] ?? null);
    }

    /** A declared term's slug need not be the one its source links use. */
    private function linksTo(\DOMElement $link, string $slug): bool
    {
        if (!isset($this->linkedSlugs[$slug])) return true;
        $path = preg_replace('~/index\.html$~', '', rtrim((string) parse_url($link->getAttribute('href'), PHP_URL_PATH), '/')) ?? '';
        $segment = substr((string) strrchr('/' . $path, '/'), 1);
        return PageRoute::utf8LinkPath($segment) === $slug || RouteSlug::publicSegment($segment) === $slug;
    }

    /**
     * Split a row's content at its links. Only generated wrappers may stand
     * around a link: WordPress prints its links bare.
     *
     * @param list<\DOMNode> $label @param list<\DOMElement> $links @param list<string> $separators The text after each link.
     */
    private static function parts(\DOMElement $parent, array &$label, array &$links, array &$separators): bool
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMComment) continue;
            if ($node instanceof \DOMElement && 'a' === $node->tagName) {
                $links[] = $node;
                $separators[] = '';
            } elseif ($node instanceof \DOMElement && $node->getElementsByTagName('a')->length > 0) {
                if ('' !== self::sourceClasses($node->getAttribute('class')) || in_array($node->tagName, array('ul', 'ol', 'li'), true) || !self::parts($node, $label, $links, $separators)) return false;
            } elseif (array() === $links) {
                $label[] = $node;
            } else {
                if ($node instanceof \DOMElement && ($node->getElementsByTagName('*')->length > 0 || !in_array($node->tagName, array('span', 'mark', 'p', 'i', 'b'), true) || '' === trim($node->textContent))) return false;
                $text = preg_replace('/\s+/u', ' ', $separators[count($separators) - 1] . $node->textContent) ?? '';
                $separators[count($separators) - 1] = $text;
            }
        }
        return true;
    }

    /**
     * The label as core/post-terms can print it: inline markup that survives
     * wp_kses_post(). Null when it is prose or holds anything else.
     *
     * @param list<\DOMNode> $nodes @param callable(\DOMNode):string $serialize
     */
    private static function prefix(array $nodes, callable $serialize): ?string
    {
        $html = $text = $bare = '';
        foreach ($nodes as $node) {
            $text .= $node->textContent;
            if (!$node instanceof \DOMElement) {
                $bare .= $node->textContent;
                $html .= $serialize($node);
                continue;
            }
            foreach (array($node, ...iterator_to_array($node->getElementsByTagName('*'))) as $element) if (!in_array($element->tagName, self::LABEL_TAGS, true)) return null;
            $classes = trim(preg_replace('/(?<!\S)(?:wp-block-|blocks-engine-(?:synthetic|source-box|lowered)-|is-resized|blocks-engine-image)\S*/', '', $node->getAttribute('class')) ?? '');
            $image = 'figure' === $node->tagName ? $node->getElementsByTagName('img')->item(0) : null;
            if ('figure' === $node->tagName) {
                if (null === $image || '' !== trim($node->textContent)) return null;
                if ('' !== $classes) $image->setAttribute('class', trim($image->getAttribute('class') . ' ' . $classes));
                $html .= $serialize($image) . ' ';
            } elseif ('p' === $node->tagName) {
                // The prefix is itself a span, so a bare paragraph needs none.
                $inner = implode('', array_map($serialize, array_filter(iterator_to_array($node->childNodes), static fn(\DOMNode $child): bool => !$child instanceof \DOMComment)));
                foreach ($node->childNodes as $child) if (!$child instanceof \DOMElement) $bare .= '' === $classes ? $child->textContent : '';
                $attributes = ('' === $classes ? '' : ' class="' . htmlspecialchars($classes, ENT_QUOTES, 'UTF-8') . '"') . ($node->hasAttribute('style') ? ' style="' . htmlspecialchars($node->getAttribute('style'), ENT_QUOTES, 'UTF-8') . '"' : '');
                $html .= '' === $attributes ? $inner : '<span' . $attributes . '>' . $inner . '</span>';
            } elseif ('' !== trim($node->textContent) || '' !== $node->getAttribute('class') || 'img' === $node->tagName || $node->getElementsByTagName('*')->length > 0) {
                $html .= $serialize($node);
            }
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ('' !== $text) {
            // Unmarked words before a link are a sentence unless they
            // introduce it, as "Tags:" does.
            $introduces = 1 === preg_match('/[:：|–—-]$/u', $text);
            if (mb_strlen($text, 'UTF-8') > self::MAX_LABEL_LENGTH || preg_match('/[.!?؟。]/u', $text) || (!$introduces && ('' !== trim($bare) || count(explode(' ', $text)) > 3))) return null;
        }
        $html = ltrim(preg_replace('/\s+/u', ' ', $html) ?? '');
        return $html;
    }

    /**
     * Replace the row, then keep each box around it.
     *
     * @param non-empty-list<array{offset:int,length:int}> $chain Blocks that each hold the whole row, outermost first.
     * @param array{frames:list<\DOMElement>,prefix:string,separator:?string} $read
     * @return non-empty-list<array{markup:string,classes:string}>|null
     */
    private function levels(BlockMarkupIndex $index, array $chain, array $read, int $linkCount): ?array
    {
        $attributes = array_map(static fn(array $range): array => PostBlocks::sourceAttributes(substr($index->markup, $range['offset'], $range['length'])), $chain);
        // The innermost block that holds the label and every link. Blocks
        // inside it hold only a part, or are the buttons the links became.
        $innermost = count($chain) - 1;
        while ($innermost > 0 && (in_array(PostBlocks::sourceBlockName(substr($index->markup, $chain[$innermost]['offset'])), array('buttons', 'button'), true) || count($index->children($chain[$innermost - 1])) > 1)) --$innermost;
        // An authored element inside a text block wraps the terms themselves.
        $inline = '';
        if (array() === $index->children($chain[$innermost])) {
            foreach (array_slice($read['frames'], 1) as $frame) if (in_array($frame->tagName, array('span', 'mark', 'div'), true)) $inline = trim($inline . ' ' . implode(' ', self::keptClasses($frame->getAttribute('class'))));
            $inline = '' === self::sourceClasses($inline) ? '' : $inline;
        }
        $row = $innermost;
        $printed = false;
        if ('' === $inline) {
            while ($row > 0 && !self::isAuthored($attributes[$row])) --$row;
            if (!self::isAuthored($attributes[$row])) $row = $innermost;
            $printed = $this->isPrintedEmpty(self::sourceClasses((string) ($attributes[$row]['className'] ?? '')));
        }
        $terms = array('term' => 'post_tag', 'separator' => self::SEPARATOR);
        if ('' !== $read['prefix']) $terms['prefix'] = $read['prefix'];
        $range = $chain[$row];
        $slice = substr($index->markup, $range['offset'], $range['length']);
        $linkColor = self::replacementLinkColor($index, $range, $linkCount);
        if (false === $linkColor) return null;
        $keepsBox = $printed || ('' !== $inline && self::isAuthored($attributes[$row]));
        if ('' !== $inline) {
            $terms['className'] = $inline;
        } elseif (!$keepsBox) {
            // WordPress versions differ on whether the block prints an id.
            if (isset($attributes[$row]['anchor'])) return null;
            $classes = implode(' ', self::keptClasses((string) ($attributes[$row]['className'] ?? '')));
            if ('' !== $classes) $terms['className'] = $classes;
            if (isset($attributes[$row]['align'])) $terms['textAlign'] = $attributes[$row]['align'];
            $terms += array_intersect_key($attributes[$row], array_flip(array('style', 'backgroundColor', 'textColor', 'gradient', 'borderColor', 'fontSize', 'fontFamily')));
            if (isset($attributes[$row]['metadata']['blockVisibility'])) $terms['metadata']['blockVisibility'] = $attributes[$row]['metadata']['blockVisibility'];
        }
        if (null !== $linkColor) $terms['style']['elements']['link']['color']['text'] = $linkColor;
        $markup = '<!-- wp:post-terms ' . BlockAttributes::encode($terms) . ' /-->';
        if ($keepsBox) $markup = self::box($index, $range, $attributes[$row], $slice, $markup);
        $levels = array(array('markup' => $markup, 'classes' => $keepsBox ? self::sourceClasses((string) ($attributes[$row]['className'] ?? '')) : ''));
        while ($row-- > 0) {
            $markup = substr($index->markup, $chain[$row]['offset'], $range['offset'] - $chain[$row]['offset']) . $markup . substr($index->markup, $range['offset'] + $range['length'], $chain[$row]['offset'] + $chain[$row]['length'] - $range['offset'] - $range['length']);
            $range = $chain[$row];
            $levels[] = array('markup' => $markup, 'classes' => self::sourceClasses((string) ($attributes[$row]['className'] ?? '')));
        }
        return $levels;
    }

    /**
     * The row's own block around its replaced content. A text block cannot
     * hold another block, so it becomes a group with the same attributes.
     *
     * @param array{offset:int,length:int} $range @param array<string,mixed> $attributes
     */
    private static function box(BlockMarkupIndex $index, array $range, array $attributes, string $slice, string $content): string
    {
        $children = $index->children($range);
        if (array() !== $children) {
            $last = $children[count($children) - 1];
            return substr_replace($slice, $content, $children[0]['offset'] - $range['offset'], $last['offset'] + $last['length'] - $children[0]['offset']);
        }
        $rendered = preg_match('/-->\s*(<[^>]*>)/', $slice, $match) ? HtmlTagScanner::attributes($match[1]) : array();
        $classes = self::keptClasses((string) ($attributes['className'] ?? ''));
        if (isset($attributes['align'])) $classes[] = 'has-text-align-' . $attributes['align'];
        $attributes['className'] = implode(' ', $classes);
        $supported = array_diff(preg_grep('/^has-/', preg_split('/\s+/', (string) ($rendered['class'] ?? '')) ?: array()) ?: array(), $classes);
        unset($attributes['tagName'], $attributes['align']);
        $html = ' class="' . htmlspecialchars(implode(' ', array('wp-block-group', ...$classes, ...$supported)), ENT_QUOTES, 'UTF-8') . '"';
        if (isset($attributes['anchor'])) $html .= ' id="' . htmlspecialchars($attributes['anchor'], ENT_QUOTES, 'UTF-8') . '"';
        if (isset($rendered['style'])) $html .= ' style="' . htmlspecialchars(html_entity_decode($rendered['style'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '"';
        return '<!-- wp:group ' . BlockAttributes::encode($attributes) . ' --><div' . $html . '>' . $content . '</div><!-- /wp:group -->';
    }

    /** @param array<string,mixed> $attributes */
    private static function isAuthored(array $attributes): bool
    {
        return '' !== self::sourceClasses((string) ($attributes['className'] ?? ''))
            || isset($attributes['anchor']) || array() !== array_diff_key($attributes['style'] ?? array(), array('elements' => true));
    }

    /** @return list<string> */
    private static function keptClasses(string $classes): array
    {
        return array_values(array_diff(preg_split('/\s+/', trim($classes), -1, PREG_SPLIT_NO_EMPTY) ?: array(), self::PARAGRAPH_CLASSES));
    }

    /** The captured element's own classes, in one order. */
    private static function sourceClasses(string $classes): string
    {
        $classes = preg_grep(self::GENERATED_CLASS, preg_split('/\s+/', trim($classes), -1, PREG_SPLIT_NO_EMPTY) ?: array(), PREG_GREP_INVERT) ?: array();
        sort($classes, SORT_STRING);
        return implode(' ', array_unique($classes));
    }

    private function isPrintedEmpty(string $classes): bool
    {
        if ('' === $classes) return false;
        foreach (array_keys($this->untagged) as $source) if (isset($this->emptyElements((string) $source)[$classes])) return true;
        return false;
    }

    /** @return array<string,true> */
    private function emptyElements(string $source): array
    {
        if (isset($this->emptyElements[$source])) return $this->emptyElements[$source];
        $found = array();
        $html = preg_replace('/<!--.*?-->/s', '', $this->untagged[$source]) ?? '';
        // Emptying the innermost elements empties the boxes that held only them.
        do {
            $html = preg_replace_callback('~<(div|p|ul|footer|section|header)\b([^>]*)>\s*</\1\s*>~i', static function (array $match) use (&$found): string {
                $classes = self::sourceClasses((string) (HtmlTagScanner::attributes('<' . $match[1] . $match[2] . '>')['class'] ?? ''));
                if ('' !== $classes) $found[$classes] = true;
                return '';
            }, $html, -1, $count) ?? '';
        } while ($count > 0);
        return $this->emptyElements[$source] = $found;
    }

    /** @param array<string,mixed> $post @return int|null Offset of the landmark that holds the post's title. */
    private static function titleLandmark(BlockMarkupIndex $index, array $post): ?int
    {
        foreach ($index->ranges() as $range) {
            if (PostChrome::headingMatchesPostTitle(substr($index->markup, $range['offset'], $range['length']), $post)) return self::landmark($index, $range);
        }
        return null;
    }

    /** @param array{offset:int,length:int} $range */
    private static function landmark(BlockMarkupIndex $index, array $range): ?int
    {
        for ($parent = $range; null !== $parent; $parent = $index->parent($parent)) if (null !== self::landmarkTag($index, $parent)) return $parent['offset'];
        return null;
    }

    /** @param array{offset:int,length:int} $range */
    private static function landmarkTag(BlockMarkupIndex $index, array $range): ?string
    {
        $attributes = PostBlocks::sourceAttributes(substr($index->markup, $range['offset'], $range['length']));
        foreach (array($attributes, ...array_filter($attributes['wrappers'] ?? array(), is_array(...))) as $element) {
            if (in_array($element['tagName'] ?? null, array('article', 'aside', 'nav'), true)) return $element['tagName'];
        }
        return null;
    }

    /**
     * Whether the row belongs to a card titled by a link to another document:
     * the nearest linked headings around it are exactly one.
     *
     * @param array{offset:int,length:int} $range @param array<string,mixed> $post
     */
    private static function inCard(BlockMarkupIndex $index, array $range, array $post): bool
    {
        for ($parent = $index->parent($range); null !== $parent; $parent = $index->parent($parent)) {
            $slice = substr($index->markup, $parent['offset'], $parent['length']);
            foreach ($index->ranges() as $inner) {
                if ($inner['offset'] < $parent['offset'] || $inner['offset'] >= $parent['offset'] + $parent['length']) continue;
                if (PostChrome::headingMatchesPostTitle(substr($index->markup, $inner['offset'], $inner['length']), $post)) return false;
            }
            $titles = preg_match_all('~<h[1-6]\b[^>]*>\s*<a\b~i', $slice);
            if ($titles > 0) return 1 === $titles;
        }
        return false;
    }

    /** @param array{offset:int,length:int} $parent @param array{offset:int,length:int} $row */
    private static function followsLabel(BlockMarkupIndex $index, array $parent, array $row): bool
    {
        $children = $index->children($parent);
        $position = array_search($row, $children, true);
        if (!is_int($position) || 0 === $position) return false;
        $slice = substr($index->markup, $children[$position - 1]['offset'], $children[$position - 1]['length']);
        $text = ListingExcerptProjection::text($slice);
        return '' !== $text && mb_strlen($text, 'UTF-8') <= self::MAX_LABEL_LENGTH && !preg_match(self::MEDIA, $slice)
            && ('heading' === PostBlocks::sourceBlockName($slice) || 1 === preg_match('/[:：]$/u', $text));
    }

    /**
     * Author CSS may already have yielded to a descendant block's link colour
     * support. Transfer that written value before discarding the block, but
     * don't widen a partial or conflicting link control to all term links.
     * The outer row survives the replacement and keeps its own control.
     *
     * @param array{offset:int,length:int} $row
     * @return string|null|false A shared colour, no control to transfer, or an unsafe replacement.
     */
    private static function replacementLinkColor(BlockMarkupIndex $index, array $row, int $linkCount): string|null|false
    {
        $color = null;
        $pending = $index->children($row);
        while (null !== ($child = array_pop($pending))) {
            foreach ($index->children($child) as $nested) $pending[] = $nested;
            $slice = substr($index->markup, $child['offset'], $child['length']);
            $value = PostBlocks::sourceAttributes($slice)['style']['elements']['link']['color']['text'] ?? null;
            if (!is_string($value) || '' === $value) continue;
            $links = preg_match_all('/<a\b/i', $slice);
            if (0 === $links) continue;
            if ($linkCount !== $links || (null !== $color && $color !== $value)) return false;
            $color = $value;
        }
        return $color;
    }
}
