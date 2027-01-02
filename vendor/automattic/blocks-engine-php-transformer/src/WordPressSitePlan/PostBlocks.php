<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;

/**
 * The core post blocks a source block becomes in a listing card or a post
 * template: its title, date and featured image, and the query loop that
 * repeats them. Each builder keeps the source block's own style, classes and
 * visibility.
 */
final class PostBlocks
{
    /**
     * On the captured copy left beside a dynamic block, which keeps no class
     * of its own: tells it from a paragraph an owner adds.
     */
    public const SPLIT_COPY_CLASS = 'blocks-engine-source-box-paragraph';

    public static function title(string $slice): string
    {
        // The title links to its post only where the source title is a link:
        // listing cards link it, a post's own heading does not.
        $linked = array() !== array_filter(HtmlMarkupParser::htmlMarkupNodes($slice), static fn(array $node): bool => 'a' === ($node['name'] ?? ''));
        $attrs = $linked ? array('isLink' => true) : array();
        $blockAttrs = self::sourceAttributes($slice);
        if (is_array($blockAttrs['style'] ?? null)) $attrs['style'] = $blockAttrs['style'];
        $level = is_int($blockAttrs['level'] ?? null) ? $blockAttrs['level'] : self::headingLevel($slice);
        if (2 !== $level) {
            $attrs['level'] = $level;
        }
        // The heading's presets are the title's settings, not classes of its
        // own: WordPress prints their classes, and the owner can change them.
        $presetClasses = array('textColor' => 'has-%s-color', 'backgroundColor' => 'has-%s-background-color', 'fontFamily' => 'has-%s-font-family', 'fontSize' => 'has-%s-font-size');
        $omit = array('wp-block-heading');
        foreach (array_intersect_key($blockAttrs, $presetClasses) as $name => $slug) {
            if (!is_string($slug) || '' === $slug) continue;
            $attrs[$name] = $slug;
            $omit[] = sprintf($presetClasses[$name], $slug);
            if (str_ends_with($name, 'Color')) $omit[] = 'textColor' === $name ? 'has-text-color' : 'has-background';
        }
        $className = self::preservedClassName($slice, $omit);
        if (null !== $className) {
            $attrs['className'] = $className;
        }
        foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) if ('a' === ($node['name'] ?? '') && is_string($node['attributes']['class'] ?? null)) $attrs['metadata']['blocksEngineLinkClass'] = $node['attributes']['class'];
        $wrappers = $linked ? self::linkedTextWrappers($slice) : array();
        if (array() !== $wrappers) $attrs['metadata']['blocksEngineTitleWrappers'] = $wrappers;
        self::keepBlockVisibility($attrs, $blockAttrs);
        return '<!-- wp:post-title' . (array() === $attrs ? '' : ' ' . BlockAttributes::encode($attrs)) . ' /-->';
    }

    /**
     * The inline boxes the source set around a linked title's whole text (a
     * fixed-height snippet): their opening and closing tags. WordPress prints
     * the text bare in the link.
     *
     * @return array{}|array{string,string}
     */
    private static function linkedTextWrappers(string $slice): array
    {
        if (1 !== preg_match('~<a\b[^>]*>\s*((?:<(?:mark|span)\b[^>]*>\s*)+)[^<]+(.*?)</a>~s', $slice, $link) || '' !== trim(strip_tags($link[2]))) return array();
        preg_match_all('~<(mark|span)\b[^>]*>~', $link[1], $tags);
        $classes = '';
        foreach ($tags[0] as $tag) $classes .= ' ' . (HtmlTagScanner::attributes($tag)['class'] ?? '');
        // A wrapper without a class of the source is lowering's own.
        if (!preg_grep('/^(?!blocks-engine-|be-|has-|is-|wp-)/', preg_split('/\s+/', trim($classes), -1, PREG_SPLIT_NO_EMPTY) ?: array())) return array();
        return array(implode('', $tags[0]), '</' . implode('></', array_reverse($tags[1])) . '>');
    }

    /** @param array<string,mixed> $post The viewed post, whose own date a labelled date element must name. */
    public static function date(string $slice, bool $listingCard = false, bool $linkToPost = false, ?string $format = null, array $post = array(), bool $inCopy = false): string
    {
        // A date-bearing leaf can also carry an authored label and icon. Split
        // only the date (including its link), never discard the surrounding copy.
        $labelled = self::labelledDate($slice, $listingCard, $format, $post);
        if (null !== $labelled) return $labelled;
        // The post's own date can be written without a year, which only its
        // publication day settles.
        $format ??= PublicationDate::ownFormat(ListingExcerptProjection::text($slice), $post);
        $attrs = array();
        $blockAttrs = self::sourceAttributes($slice);
        if ($linkToPost || true === ($blockAttrs['isLink'] ?? false)) $attrs['isLink'] = true;
        if (is_array($blockAttrs['style'] ?? null)) $attrs['style'] = $blockAttrs['style'];
        if ($listingCard) self::keepDateTextColor($attrs, $blockAttrs, $slice);
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($slice), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        $format ??= PublicationDate::visibleFormat($text);
        if (null !== $format) {
            $attrs['format'] = $format;
        }
        // A linked card date, or any unlinked date held in painted inline
        // wrappers, renders inside its saved paragraph and wrappers. So does
        // one split from the copy beside it, to share that copy's line.
        $linked = !empty($attrs['isLink']);
        $carrier = $listingCard || $inCopy || !$linked ? ListingReadMoreProjection::dateCarrier($slice, $linked) : array();
        if (array() !== $carrier) {
            $attrs['metadata'] = $carrier;
        } else {
            $className = self::preservedClassName($slice, array('wp-block-paragraph'));
            if (null !== $className) $attrs['className'] = $className;
        }
        // Some languages of WordPress capitalize an abbreviated month
        // (French `Déc`) that the source writes in lower case.
        if (null !== $format && 1 === preg_match('~^(?:\\\\.|[^\\\\M])*+M~', $format) && mb_strtolower($text, 'UTF-8') === $text) {
            $attrs['metadata'][ListingReadMoreProjection::LOWERCASE_DATE] = true;
        }
        self::keepBlockVisibility($attrs, $blockAttrs);
        $encoded = array() === $attrs ? '' : ' ' . BlockAttributes::encode($attrs);
        return '<!-- wp:post-date' . $encoded . ' /-->';
    }

    /**
     * A byline's `rel="author"` link renders the post's author. Any label,
     * icon or punctuation around it stays authored copy beside the block, and
     * a date of the given post beside it becomes that post's date block.
     *
     * @param array<string,mixed> $post
     */
    public static function author(string $slice, array $post = array(), bool $listingCard = false, ?string $format = null): string
    {
        $document = self::document($slice);
        $links = array();
        foreach ($document->getElementsByTagName('a') as $link) if (in_array('author', preg_split('/\s+/', strtolower($link->getAttribute('rel'))) ?: array(), true) && '' !== trim($link->textContent)) $links[] = $link;
        $block = static fn(\DOMElement $link): string => '<!-- wp:post-author-name ' . BlockAttributes::encode(array_filter(array('isLink' => true, 'className' => trim($link->getAttribute('class')) ?: null), static fn($value): bool => null !== $value)) . ' /-->';
        if (1 !== count($links)) return $slice;
        $link = $links[0];
        $href = $link->getAttribute('href');
        $profilePrefix = \Automattic\BlocksEngine\PhpTransformer\Support\AuthorProfileReference::PREFIX;
        if (str_starts_with($href, $profilePrefix)) {
            if ($profilePrefix . 'current' !== $href) return $slice;
            $date = self::ownDateTarget($slice, $document, $post, $listingCard, $format);
            $target = null === $date && 'paragraph' === self::sourceBlockName($slice) ? $document->documentElement : $link;
            if ($target instanceof \DOMElement && null !== ($author = AuthorProfileLinks::nameBlock($slice, $document, $link, $target))) {
                return $target === $link ? self::splitAround($slice, $document, array_values(array_filter(array(array($link, $author), $date)))) : $author;
            }
        }
        if (ListingExcerptProjection::text($slice) === trim($links[0]->textContent)) return $block($links[0]);
        return self::splitAround($slice, $document, array_values(array_filter(array(array($links[0], $block($links[0])), self::ownDateTarget($slice, $document, $post, $listingCard, $format)))));
    }

    /**
     * A byline that prints the author's name without a link, and nothing else
     * but a short label, separators and the post's own date. Null for any
     * other text, which stays literal.
     *
     * @param array<string,mixed> $post
     */
    public static function unlinkedAuthor(string $slice, string $name, array $post, bool $listingCard = false, ?string $format = null): ?string
    {
        $words = '/(?<![\p{L}\p{M}\p{N}])' . implode('\s+', array_map(static fn(string $word): string => preg_quote($word, '/'), preg_split('/\s+/u', $name) ?: array())) . '(?![\p{L}\p{M}\p{N}])/u';
        if ('' === $name || 'paragraph' !== self::sourceBlockName($slice) || 1 !== preg_match_all($words, ListingExcerptProjection::text($slice))) return null;
        $document = self::document($slice);
        $xpath = new \DOMXPath($document);
        $date = self::ownDateTarget($slice, $document, $post, $listingCard, $format);
        $copy = array('', '');
        $author = null;
        foreach ($xpath->query('//text()') ?: array() as $text) {
            if (!$text instanceof \DOMText) continue;
            for ($owner = $text->parentNode; null !== $owner && $owner !== ($date[0] ?? null); $owner = $owner->parentNode);
            if (null !== $owner) continue;
            if (null !== $author || !preg_match($words, $text->data, $match, PREG_OFFSET_CAPTURE)) {
                $copy[null === $author ? 0 : 1] .= $text->data;
                continue;
            }
            $copy[0] .= substr($text->data, 0, $match[0][1]);
            $copy[1] = substr($text->data, $match[0][1] + strlen($match[0][0]));
            $author = $text->splitText(mb_strlen(substr($text->data, 0, $match[0][1]), 'UTF-8'));
            $author->splitText(mb_strlen($match[0][0], 'UTF-8'));
        }
        // Prose that mentions the author is not a byline.
        if (null === $author || preg_match('/[\p{N}.!?]/u', $copy[0]) || preg_match('/[\p{L}\p{N}]/u', $copy[1]) || preg_match_all('/[\p{L}\p{M}]+/u', $copy[0]) > 4) return null;
        for ($link = $author->parentNode; null !== $link; $link = $link->parentNode) if ('a' === $link->nodeName) return null;
        $alone = null === $date && '' === trim($copy[0] . $copy[1]) && 0 === $xpath->query('//img|//svg')->length;
        $block = self::unlinkedAuthorBlock($author, $alone ? self::sourceAttributes($slice) : array());
        if ($alone) return $block;
        $target = $document->createElement('span');
        $author->parentNode->replaceChild($target, $author);
        return self::splitAround($slice, $document, array_values(array_filter(array(array($target, $block), $date))));
    }

    /**
     * The first inline element that prints the post's own date.
     *
     * @param array<string,mixed> $post
     * @return array{0:\DOMElement,1:string}|null
     */
    private static function ownDateTarget(string $slice, \DOMDocument $document, array $post, bool $listingCard, ?string $format): ?array
    {
        foreach ((new \DOMXPath($document))->query('//time|//span|//mark') ?: array() as $element) {
            if (!$element instanceof \DOMElement || ('time' !== $element->tagName && !PublicationDate::isVisibleElement($element->tagName, array('class' => $element->getAttribute('class'), 'id' => $element->getAttribute('id'))))) continue;
            if (null === ($own = PublicationDate::ownFormat($element->textContent, $post))) continue;
            return self::dateTarget($slice, $document, $element, $listingCard, $format ?? $own);
        }
        return null;
    }

    /**
     * The author block wearing the text paint of the name's inline ancestors.
     *
     * @param array<string,mixed> $source Attributes of a paragraph the block replaces whole.
     */
    private static function unlinkedAuthorBlock(\DOMText $name, array $source): string
    {
        $attrs = array_intersect_key($source, array_flip(array('style', 'textColor', 'backgroundColor', 'gradient', 'fontSize', 'fontFamily')));
        $classes = (string) ($source['className'] ?? '');
        $inline = array();
        for ($element = $name->parentNode; $element instanceof \DOMElement && 'p' !== $element->tagName; $element = $element->parentNode) array_unshift($inline, $element);
        foreach ($inline as $element) {
            $classes .= ' ' . $element->getAttribute('class');
            foreach (CssRuleAnalyzer::declarations($element->getAttribute('style'), array('color', 'font-size', 'font-weight', 'font-style', 'letter-spacing', 'line-height', 'text-decoration', 'text-transform')) as ['name' => $property, 'value' => $value]) {
                if ('inherit' === $value) continue;
                if ('color' !== $property) $attrs['style']['typography'][lcfirst(str_replace('-', '', ucwords($property, '-')))] = $value;
                elseif (null !== ($hex = CssColor::hex($value))) $attrs['style']['color']['text'] = $hex;
            }
        }
        $kept = array();
        foreach (preg_split('/\s+/', $classes, -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) {
            if (!str_starts_with($class, 'has-')) $kept[$class] = true;
            elseif (preg_match('/^has-(?!inline-|text-)(.+)(?<!-background)-color$/', $class, $preset)) $attrs['textColor'] = $preset[1];
            elseif (preg_match('/^has-(.+)-font-size$/', $class, $preset)) $attrs['fontSize'] = $preset[1];
        }
        if (array() !== $kept) $attrs['className'] = implode(' ', array_keys($kept));
        return '<!-- wp:post-author-name ' . (array() === $attrs ? '' : BlockAttributes::encode($attrs) . ' ') . '/-->';
    }

    /**
     * Keep inline ancestors balanced on either side of the dynamic date. The
     * outer paragraph becomes a row, so post-date is never nested in RichText.
     */
    private static function labelledDate(string $slice, bool $listingCard, ?string $format, array $post): ?string
    {
        $timed = 1 === preg_match('/<time\b[^>]*datetime=/i', $slice);
        if (!$timed && !isset($post['publication_timestamp'])) return null;
        $document = self::document($slice);
        $times = $document->getElementsByTagName('time');
        if ($timed && 1 !== $times->length) return null;
        $time = $timed ? $times->item(0) : self::classedDate($document, $post);
        if (!$time instanceof \DOMElement) return null;
        if (ListingExcerptProjection::text($slice) === ListingExcerptProjection::text($document->saveHTML($time) ?: '')) return null;
        return self::splitAround($slice, $document, array(self::dateTarget($slice, $document, $time, $listingCard, $format ?? PublicationDate::ownFormat($time->textContent, $post))));
    }

    /** @return array{0:\DOMElement,1:string} The date element, or the link around only it, and its block. */
    private static function dateTarget(string $slice, \DOMDocument $document, \DOMElement $time, bool $listingCard, ?string $format): array
    {
        $target = $time;
        if ($time->parentNode instanceof \DOMElement && 'a' === $time->parentNode->tagName
            && trim($time->parentNode->textContent) === trim($time->textContent)) $target = $time->parentNode;
        $serialize = self::serializer($slice, $document);
        $inline = $serialize($target);
        $wrapped = false;
        for ($ancestor = $target->parentNode; $ancestor instanceof \DOMElement && in_array($ancestor->tagName, array('mark', 'span'), true); $ancestor = $ancestor->parentNode) {
            $shell = $serialize($ancestor->cloneNode(false));
            $inline = substr($shell, 0, (int) strrpos($shell, '</')) . $inline . '</' . $ancestor->tagName . '>';
            $wrapped = true;
        }
        if ($wrapped && $ancestor instanceof \DOMElement && 'p' === $ancestor->tagName) {
            $source = array('className' => self::SPLIT_COPY_CLASS, 'isLink' => 'a' === $target->tagName);
            $date = self::date('<!-- wp:paragraph ' . BlockAttributes::encode($source) . ' --><p class="' . self::SPLIT_COPY_CLASS . '">' . $inline . '</p><!-- /wp:paragraph -->', $listingCard, format: $format, inCopy: true);
            return array($target, $date);
        }
        $dateClasses = array();
        foreach (array($target, $time) as $element) {
            if ($element->hasAttribute('class')) $dateClasses[] = $element->getAttribute('class');
        }
        $dateSource = array('className' => implode(' ', array_unique($dateClasses)), 'isLink' => 'a' === $target->tagName);
        $date = self::date('<!-- wp:paragraph ' . BlockAttributes::encode($dateSource) . ' -->' . $serialize($target) . '<!-- /wp:paragraph -->', $listingCard, format: $format);
        return array($target, $date);
    }

    /** @param array<string,mixed> $post The inline element classed as a date that names the post's publication date. */
    private static function classedDate(\DOMDocument $document, array $post): ?\DOMElement
    {
        foreach ($document->getElementsByTagName('*') as $element) {
            if (in_array($element->tagName, array('span', 'mark'), true)
                && PublicationDate::isVisibleElement($element->tagName, array('class' => $element->getAttribute('class'), 'id' => $element->getAttribute('id')))
                && PublicationDate::isPublication($element->textContent, $post)) return $element;
        }
        return null;
    }

    public static function document(string $slice): \DOMDocument
    {
        return HtmlSerialization::parseFragment($slice);
    }

    /** @return callable(\DOMNode):string */
    public static function serializer(string $slice, \DOMDocument $document): callable
    {
        // libxml < 2.14 URL-encodes braces in URI attributes on saveHTML().
        // Restore only plan tokens present in the input, never arbitrary URLs.
        preg_match_all('/\{\{wordpress-site-plan:asset:[^}]+\}\}/', $slice, $tokens);
        $restore = array();
        foreach ($tokens[0] as $token) $restore[str_replace(array('{', '}'), array('%7B', '%7D'), $token)] = $token;
        return static fn(\DOMNode $node): string => strtr($document->saveHTML($node) ?: '', $restore);
    }

    /**
     * The leaf as a wrapping row: the copy around each target, keeping its
     * inline ancestors, with the target's dynamic block in its place.
     *
     * @param list<array{0:\DOMElement,1:string}> $targets
     */
    private static function splitAround(string $slice, \DOMDocument $document, array $targets): string
    {
        $root = $targets[0][0];
        while ($root->parentNode instanceof \DOMElement) $root = $root->parentNode;
        $serialize = self::serializer($slice, $document);
        // Copy at even positions, dynamic blocks at odd ones.
        $join = static function (\DOMNode $parent) use (&$split): array {
            $parts = array('');
            foreach ($parent->childNodes as $child) {
                $childParts = $split($child);
                $parts[count($parts) - 1] .= array_shift($childParts);
                array_push($parts, ...$childParts);
            }
            return $parts;
        };
        $split = static function (\DOMNode $node) use ($join, $targets, $serialize): array {
            foreach ($targets as [$target, $dynamic]) if ($node === $target) return array('', $dynamic, '');
            $parts = $join($node);
            if (1 === count($parts)) return array($serialize($node));
            $shell = $serialize($node->cloneNode(false));
            $end = strpos($shell, '>');
            foreach ($parts as $position => $part) {
                if (0 === $position % 2 && '' !== trim($part)) $parts[$position] = (false === $end ? '' : substr($shell, 0, $end + 1)) . $part . '</' . $node->nodeName . '>';
            }
            return $parts;
        };
        // Split children, leaving the source outer box to the group.
        $parts = $join($root);
        $attrs = self::sourceAttributes($slice);
        // Classes inside the leaf stay on the inline elements that carry them.
        $classes = self::preservedClassName(substr($slice, 0, (int) strpos($slice, '-->') + 3) . $serialize($root->cloneNode(false)), array('wp-block-paragraph'));
        if (null !== $classes) $attrs['className'] = $classes;
        $attrs['layout'] = array('type' => 'flex', 'flexWrap' => 'wrap');
        $paragraph = static fn(string $html): string => '' === trim($html) ? '' : '<!-- wp:paragraph {"className":"' . self::SPLIT_COPY_CLASS . '"} --><p class="' . self::SPLIT_COPY_CLASS . '">' . $html . '</p><!-- /wp:paragraph -->';
        // A space at either edge of a row item collapses, so the one between
        // the copy and the block beside it is kept as a no-break space.
        foreach ($parts as $position => $part) {
            if (0 !== $position % 2 || '' === trim($part)) continue;
            if ($position < count($parts) - 1) $part = preg_replace('/\s+((?:<\/[^>]+>)*)$/', "\u{00A0}$1", $part) ?? $part;
            if ($position > 0) $part = preg_replace('/^((?:<[^>\/][^>]*>)*)\s+/', "$1\u{00A0}", $part) ?? $part;
            $parts[$position] = $part;
        }
        $row = '';
        foreach ($parts as $position => $part) $row .= 0 === $position % 2 ? $paragraph($part) : $part;
        return '<!-- wp:group ' . BlockAttributes::encode($attrs) . ' --><div class="wp-block-group' . (null === $classes ? '' : ' ' . htmlspecialchars($classes, ENT_QUOTES, 'UTF-8')) . '">' . $row . '</div><!-- /wp:group -->';
    }

    /**
     * A card link to its own post, rendered per post: a button binds its URL
     * to the permalink; a lone text link becomes a read-more link.
     */
    public static function permalink(string $slice): ?string
    {
        $attrs = self::sourceAttributes($slice);
        $name = self::sourceBlockName($slice);
        if ('button' === $name) {
            unset($attrs['url']);
            $attrs['metadata']['bindings']['url'] = array('source' => 'core/post-data', 'args' => array('field' => 'link'));
            $slice = (string) preg_replace('/(<a\b[^>]*?)\s+href="[^"]*"/', '$1', $slice, 1);
            return (string) preg_replace_callback('/^<!-- wp:button(?: \{.*?\})? -->/s', static fn (): string => '<!-- wp:button ' . BlockAttributes::encode($attrs) . ' -->', $slice, 1);
        }
        if ('paragraph' !== $name || 1 !== preg_match('/^\s*(<p\b[^>]*>\s*<a\b[^>]*>)(.*?)<\/a>\s*<\/p>\s*$/s', (string) preg_replace('/^<!-- wp:paragraph(?: \{.*?\})? -->|<!-- \/wp:paragraph -->$/s', '', $slice), $match)) return null;
        $nodes = HtmlMarkupParser::htmlMarkupNodes($match[1]);
        if ('p' !== ($nodes[0]['name'] ?? null) || 'a' !== ($nodes[1]['name'] ?? null)) return null;
        return ListingReadMoreProjection::block(trim($match[2]), $nodes[0]['attributes'], $nodes[1]['attributes'], $attrs);
    }

    public static function featuredImage(string $slice, bool $isLink = true): string
    {
        $source = self::sourceAttributes($slice);
        $attrs = array('isLink' => $isLink);
        foreach (array('width', 'height', 'scale', 'aspectRatio', 'style') as $key) {
            if (isset($source[$key]) && (is_string($source[$key]) || is_array($source[$key]))) $attrs[$key] = $source[$key];
        }
        $classes = array_values(array_filter(preg_split('/\s+/', (string) ($source['className'] ?? '')) ?: array(), static fn(string $class): bool => '' !== $class && 'is-resized' !== $class));
        if (array() !== $classes) $attrs['className'] = implode(' ', $classes);
        self::keepBlockVisibility($attrs, $source);
        return '<!-- wp:post-featured-image ' . BlockAttributes::encode($attrs) . ' /-->';
    }

    /**
     * The post's own featured image in a template: the first one outside a
     * query loop, whose images belong to other posts.
     *
     * @return array{offset:int,length:int,attrs:array<string,mixed>}|null
     */
    public static function leadSlot(string $template): ?array
    {
        preg_match_all('/<!-- wp:post-featured-image (\{.*?\}) \/-->/s', $template, $slots, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($slots as $slot) {
            $before = substr($template, 0, $slot[0][1]);
            if (substr_count($before, '<!-- wp:query ') !== substr_count($before, '<!-- /wp:query -->')) continue;
            return array('offset' => $slot[0][1], 'length' => strlen($slot[0][0]), 'attrs' => (array) json_decode($slot[1][0], true));
        }
        return null;
    }

    /** The template with its lead image shown at each file's own size. */
    public static function withIntrinsicLead(string $template): string
    {
        $slot = self::leadSlot($template);
        if (null === $slot) return $template;
        $attrs = array_diff_key($slot['attrs'], array('width' => true, 'height' => true));
        $attrs['className'] = trim(($attrs['className'] ?? '') . ' ' . IntrinsicFeaturedImage::CLASS_NAME);
        return substr_replace($template, '<!-- wp:post-featured-image ' . BlockAttributes::encode($attrs) . ' /-->', $slot['offset'], $slot['length']);
    }

    /**
     * @param array{taxonomy:string,slug:string,order_by:string}|null $relatedTerm
     *        The current post's term a related listing is scoped to, from
     *        ListingQueryLoops::relatedTermScopes().
     * @param 'asc'|'desc' $order The date order the source listed its posts in.
     * @param bool $excludeCurrent Whether the list leaves out the post it is shown on.
     * @param array{columns:int,gap:string,rowGap:string}|null $grid The grid the source drew its cards in, from ListingCardFlow::grid().
     */
    public static function query(int $perPage, string $template, bool $inherit = false, ?string $sectionSlug = null, string $sourcePagination = '', ?array $relatedTerm = null, string $order = 'desc', bool $excludeCurrent = false, bool $uncapturedOnly = false, ?array $grid = null): string
    {
        $attrs = array(
            'queryId' => 1,
            'query' => array(
                'perPage' => $perPage,
                'pages' => 0,
                'offset' => 0,
                'postType' => 'post',
                'order' => $order,
                'orderBy' => 'date',
                'author' => '',
                'search' => '',
                'exclude' => array(),
                'sticky' => '',
                'inherit' => $inherit,
            ),
            'className' => WordPressSitePlan::LISTING_QUERY_CLASS,
        );
        if (null !== $sectionSlug) $attrs['query']['taxQuery'] = array('category' => array('{{wordpress-site-plan:term:category:' . $sectionSlug . '}}'));
        if (null !== $relatedTerm) {
            $attrs['query']['orderBy'] = $relatedTerm['order_by'];
            $attrs['query']['taxQuery'] = array('include' => array($relatedTerm['taxonomy'] => array('{{wordpress-site-plan:term:' . $relatedTerm['taxonomy'] . ':' . $relatedTerm['slug'] . '}}')));
        }
        if (null !== $relatedTerm || $excludeCurrent) $attrs['query']['excludeCurrent'] = true;
        if ($uncapturedOnly) {
            $attrs['query']['blocksEngineUncapturedOnly'] = true;
            $attrs['className'] = WordPressSitePlan::UNCAPTURED_LISTING_CLASS;
        }
        $encoded = BlockAttributes::encode($attrs);
        $pagination = '' !== $sourcePagination ? $sourcePagination : ($inherit ? self::archivePagination() : '');
        // An inherited archive query can match no posts; core renders this
        // block only then, whichever pagination the loop carries.
        if ($inherit) $pagination .= '<!-- wp:query-no-results --><!-- wp:paragraph --><p>No posts found.</p><!-- /wp:paragraph --><!-- /wp:query-no-results -->';
        $layout = null === $grid ? '' : BlockAttributes::encode(array(
            'style' => array('spacing' => array('blockGap' => array('top' => $grid['rowGap'], 'left' => $grid['gap']))),
            'layout' => array('type' => 'grid', 'columnCount' => $grid['columns']),
        )) . ' ';
        return '<!-- wp:query ' . $encoded . ' -->' . '<div class="wp-block-query ' . $attrs['className'] . '"><!-- wp:post-template ' . $layout . '-->' . $template . '<!-- /wp:post-template -->' . $pagination . '</div>' . '<!-- /wp:query -->';
    }

    public static function archivePagination(): string
    {
        return '<!-- wp:query-pagination {"paginationArrow":"arrow","layout":{"type":"flex","justifyContent":"space-between"}} --><!-- wp:query-pagination-previous /--><!-- wp:query-pagination-next /--><!-- /wp:query-pagination -->';
    }

    public static function defaultQueryLoop(bool $inherit, bool $preserveParagraphMargin = false): string
    {
        // index is a real archive/search fallback. Preserve the no-results
        // paragraph's UA margins when captured paragraphs hoist.
        $paragraph = $preserveParagraphMargin
            ? '<!-- wp:paragraph {"style":{"spacing":{"margin":{"top":"1em","bottom":"1em"}}}} --><p style="margin-top:1em;margin-bottom:1em">'
            : '<!-- wp:paragraph -->' . "\n" . '<p>';
        return '<!-- wp:query {"queryId":1,"query":{"perPage":10,"pages":0,"offset":0,"postType":"post","order":"desc","orderBy":"date","author":"","search":"","exclude":[],"sticky":"","inherit":' . ($inherit ? 'true' : 'false') . '},"layout":{"type":"constrained"}} -->' . "\n" . '<div class="wp-block-query"><!-- wp:post-template -->' . "\n" . '<!-- wp:post-title {"isLink":true} /-->' . "\n" . '<!-- wp:post-excerpt /-->' . "\n" . '<!-- wp:post-date {"isLink":true} /-->' . "\n" . '<!-- /wp:post-template -->' . "\n" . '<!-- wp:query-pagination {"paginationArrow":"arrow","layout":{"type":"flex","justifyContent":"space-between"}} -->' . "\n" . '<!-- wp:query-pagination-previous /-->' . "\n" . '<!-- wp:query-pagination-next /-->' . "\n" . '<!-- /wp:query-pagination -->' . "\n" . '<!-- wp:query-no-results -->' . "\n" . $paragraph . 'No posts found.</p>' . "\n" . '<!-- /wp:paragraph -->' . "\n" . '<!-- /wp:query-no-results --></div>' . "\n" . '<!-- /wp:query -->';
    }

    /**
     * The single image of a card slot, which the post owns as its featured
     * image: a plan asset, or the absolute http(s) URL of an image the plan
     * does not own. Any other reference, or several images, is not handed off.
     *
     * @return array{asset_token:string,alt:string}|array{source_url:string,alt:string}|null
     */
    public static function leadImage(string $slice): ?array
    {
        $slice .= (string) (self::sourceAttributes($slice)['content'] ?? '');
        $images = array_values(array_filter(HtmlMarkupParser::htmlMarkupNodes($slice), static fn(array $node): bool => 'tag' === ($node['kind'] ?? null) && 'img' === strtolower((string) ($node['name'] ?? ''))));
        if (1 !== count($images)) return null;
        $attributes = is_array($images[0]['attributes'] ?? null) ? $images[0]['attributes'] : array();
        $visibleImage = self::sourceAttributes($slice)['metadata']['blocksEngineVisibleImage']['url'] ?? null;
        $url = is_string($visibleImage) ? $visibleImage : html_entity_decode((string) ($attributes['src'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $alt = html_entity_decode((string) ($attributes['alt'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (1 === preg_match('/^' . preg_quote(WordPressSitePlan::TOKEN_PREFIX, '/') . '(asset-[0-9a-f]{16})\}\}$/', $url, $match)) return array('asset_token' => $match[1], 'alt' => $alt);
        return self::isRemoteImageUrl($url) ? array('source_url' => $url, 'alt' => $alt) : null;
    }

    public static function isRemoteImageUrl(mixed $url): bool
    {
        return is_string($url) && 1 === preg_match('~^https?://[^\s/?#]~i', $url);
    }

    /**
     * The size WordPress names a generated image file by (`photo-800x392.jpg`);
     * null for any other URL, whose file the plan cannot measure.
     *
     * @return array{width:int,height:int}|null
     */
    public static function remoteFileSize(string $url): ?array
    {
        return 1 === preg_match('~-([1-9]\d{1,4})x([1-9]\d{1,4})\.[a-z]+$~i', (string) parse_url($url, PHP_URL_PATH), $match) ? array('width' => (int) $match[1], 'height' => (int) $match[2]) : null;
    }

    /**
     * What a featured image names, in either form: its asset token or its URL.
     *
     * @param array<string,mixed>|null $image
     */
    public static function imageIdentity(?array $image): ?string
    {
        return $image['asset_token'] ?? $image['source_url'] ?? null;
    }

    /**
     * The box ratio an image block's source img stated with width/height,
     * reduced to lowest terms (510x286 is "255/143").
     */
    public static function intrinsicRatio(string $slice): ?string
    {
        if ('image' !== self::sourceBlockName($slice)) return null;
        $size = self::sourceAttributes($slice)['metadata']['blocksEngineIntrinsicSize'] ?? null;
        $width = is_array($size) && is_int($size['width'] ?? null) ? $size['width'] : 0;
        $height = is_array($size) && is_int($size['height'] ?? null) ? $size['height'] : 0;
        if ($width <= 0 || $height <= 0) return null;
        $divisor = $width;
        for ($rest = $height; 0 !== $rest;) {
            $next = $divisor % $rest;
            $divisor = $rest;
            $rest = $next;
        }
        return intdiv($width, $divisor) . '/' . intdiv($height, $divisor);
    }

    /** @return array<string,mixed> */
    public static function sourceAttributes(string $slice): array
    {
        // A block slice opens with its comment: that is the first node, so
        // read it without tokenizing the whole subtree. Anything else takes
        // the tokenizer, which skips raw text and markup before a comment.
        $start = strpos($slice, '<');
        if (false !== $start && 0 === substr_compare($slice, '<!--', $start, 4)) {
            $end = strpos($slice, '-->', $start + 4);
            if (false === $end) return array();
            $attributes = BlockAttributes::decodeComment(substr($slice, $start + 4, $end - $start - 4));
            return is_array($attributes) ? $attributes : array();
        }
        foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
            if ('comment' !== ($node['kind'] ?? null)) {
                continue;
            }
            $attributes = BlockAttributes::decodeComment((string) ($node['content'] ?? ''));
            return is_array($attributes) ? $attributes : array();
        }
        return array();
    }

    public static function sourceBlockName(string $slice): string
    {
        return preg_match('/^<!--\s*wp:([a-z0-9-]+)/', ltrim($slice), $match) ? $match[1] : '';
    }

    /**
     * @param array<string,mixed> $attrs
     * @param array<string,mixed> $source
     */
    private static function keepBlockVisibility(array &$attrs, array $source): void
    {
        if (isset($source['metadata']['blockVisibility'])) $attrs['metadata']['blockVisibility'] = $source['metadata']['blockVisibility'];
    }

    /**
     * core/post-date renders its own <time>, so a colour painted on the
     * source's date element would survive only through author classes and
     * leave the owner without a colour control. Carry it as the block's
     * native text colour: the source block's preset, else the inline colour
     * of the sole <time> that holds the whole date.
     *
     * @param array<string,mixed> $attrs
     * @param array<string,mixed> $source
     */
    private static function keepDateTextColor(array &$attrs, array $source, string $slice): void
    {
        if (is_string($source['textColor'] ?? null) && '' !== $source['textColor']) {
            $attrs['textColor'] = $source['textColor'];
            return;
        }
        if ('' !== trim((string) ($attrs['style']['color']['text'] ?? ''))) return;
        if (!preg_match('/\bstyle\s*=/i', $slice)) return;
        $document = self::document($slice);
        $text = static fn(string $value): string => trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        $whole = $text(html_entity_decode(strip_tags($slice), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ('' === $whole) return;
        $found = null;
        $times = $document->getElementsByTagName('time');
        $time = 1 === $times->length ? $times->item(0) : null;
        if (!$time instanceof \DOMElement || $text($time->textContent) !== $whole) return;
        foreach (CssRuleAnalyzer::declarations($time->getAttribute('style'), array('color')) as ['value' => $color]) $found = $color;
        // WordPress keeps only hex and var() colours through safecss_filter_attr():
        // a literal oklch() or rgb() renders `has-text-color` with no colour.
        $hex = null === $found ? null : CssColor::hex(trim($found));
        if (null !== $hex) $attrs['style']['color']['text'] = $hex;
    }

    private static function headingLevel(string $slice): int
    {
        if ('paragraph' === self::sourceBlockName($slice)) return 0;
        foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
            if ('tag' === ($node['kind'] ?? null) && preg_match('/^h([1-6])$/', (string) ($node['name'] ?? ''), $match)) {
                return (int) $match[1];
            }
        }
        return 2;
    }

    /** @param array<int,string> $omit */
    private static function preservedClassName(string $slice, array $omit): ?string
    {
        $blockAttrs = self::sourceAttributes($slice);
        $classes = array();
        if (is_string($blockAttrs['className'] ?? null) && '' !== trim($blockAttrs['className'])) {
            foreach (preg_split('/\s+/', trim($blockAttrs['className'])) ?: array() as $token) {
                $classes[$token] = true;
            }
        }
        foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
            if ('tag' !== ($node['kind'] ?? null) || !is_string($node['attributes']['class'] ?? null)) {
                continue;
            }
            $contributed = false;
            foreach (preg_split('/\s+/', trim($node['attributes']['class'])) ?: array() as $token) {
                if ('' === $token || str_starts_with($token, 'wp-block-') || in_array($token, $omit, true) || str_starts_with($token, 'blocks-engine-')) {
                    continue;
                }
                $classes[$token] = true;
                $contributed = true;
            }
            if ($contributed) {
                break;
            }
        }
        if (array() === $classes) {
            return null;
        }
        return implode(' ', array_keys($classes));
    }
}
