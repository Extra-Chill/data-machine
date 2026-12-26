<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/**
 * Source-preserving declaration scan, with HTML comment, attribute and raw-text
 * boundaries. This is not a tree builder: offsets and payloads refer to the
 * original bytes, so asset identities never depend on reserialized HTML.
 */
final class HtmlTagScanner
{
    /** @var array<string,array<string,array>>|null */
    private static ?array $documents = null;

    /** Share source-preserving scans within one operation, never across imports. */
    public static function run(callable $operation): mixed
    {
        if (null !== self::$documents) return $operation();
        self::$documents = array();
        try {
            return $operation();
        } finally {
            self::$documents = null;
        }
    }

    /** Parse a start tag or its attribute text without treating quoted examples as attributes. @return array<string,string> */
    public static function attributes(string $tag): array
    {
        $length = strlen($tag);
        $offset = 0;
        if (str_starts_with(ltrim($tag), '<')) {
            $offset = (int) strpos($tag, '<') + 1;
            while ($offset < $length && ctype_space($tag[$offset])) ++$offset;
            if ($offset < $length && '/' === $tag[$offset]) ++$offset;
            while ($offset < $length && !ctype_space($tag[$offset]) && !in_array($tag[$offset], array('>', '/'), true)) ++$offset;
        }
        $attributes = array();
        while ($offset < $length) {
            while ($offset < $length && ctype_space($tag[$offset])) ++$offset;
            if ($offset >= $length || '>' === $tag[$offset] || '/' === $tag[$offset]) break;
            $start = $offset;
            while ($offset < $length && !ctype_space($tag[$offset]) && !in_array($tag[$offset], array('=', '>', '/', '"', "'", '<'), true)) ++$offset;
            if ($start === $offset) break;
            $name = strtolower(substr($tag, $start, $offset - $start));
            while ($offset < $length && ctype_space($tag[$offset])) ++$offset;
            $value = '';
            if ($offset < $length && '=' === $tag[$offset]) {
                ++$offset;
                while ($offset < $length && ctype_space($tag[$offset])) ++$offset;
                if ($offset >= $length) break;
                if (in_array($tag[$offset], array('"', "'"), true)) {
                    $quote = $tag[$offset++]; $start = $offset;
                    while ($offset < $length && $tag[$offset] !== $quote) ++$offset;
                    if ($offset >= $length) break;
                    $value = substr($tag, $start, $offset - $start); ++$offset;
                } else {
                    $start = $offset;
                    while ($offset < $length && !ctype_space($tag[$offset]) && '>' !== $tag[$offset]) {
                        if (in_array($tag[$offset], array('"', "'", '<'), true)) break 2;
                        ++$offset;
                    }
                    $value = substr($tag, $start, $offset - $start);
                }
            }
            if (!isset($attributes[$name]) && !HtmlAttributeName::isIntegerKey($name)) $attributes[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $attributes;
    }

    /**
     * The 1-based occurrence of $search that starts at $offset in $markup, or 0
     * when no occurrence starts there.
     */
    public static function occurrenceAtOffset(string $markup, string $search, int $offset): int
    {
        $occurrence = 0;
        $cursor = 0;
        while ( false !== ($found = strpos($markup, $search, $cursor)) ) {
            ++$occurrence;
            if ( $found === $offset ) {
                return $occurrence;
            }
            $cursor = $found + strlen($search);
        }

        return 0;
    }

    public static function scan(string $html, string $name): array
    {
        $key = null === self::$documents ? null : hash('sha256', $html);
        $cacheable = in_array(strtolower($name), array('style', 'script', 'link', '#comment'), true);
        if (!$cacheable) $key = null;
        if (null !== $key && isset(self::$documents[$key])) return self::$documents[$key][strtolower($name)] ?? array();
        $all = array();
        $tags = array();
        $offset = 0;
        $length = strlen($html);
        $inHead = false;
        // Open <template> elements, each true when its content is inert. A
        // declarative shadow root (shadowrootmode) is parsed into the document,
        // so its content stays live unless an enclosing template is inert.
        $templates = array();
        $name = strtolower($name);
        while ($offset < $length && false !== ($open = strpos($html, '<', $offset))) {
            if ('<!--' === substr($html, $open, 4)) {
                $end = strpos($html, '-->', $open + 4);
                $offset = false === $end ? $length : $end + 3;
                if (null !== $key || '#comment' === $name) {
                    $comment = array('tag' => substr($html, $open, $offset - $open), 'attributes' => '', 'content' => '', 'offset' => $open, 'end_offset' => $offset, 'placement' => $inHead ? 'head' : 'body');
                    if (null !== $key) $all['#comment'][] = $comment;
                    if ('#comment' === $name) $tags[] = $comment;
                }
                continue;
            }
            if (in_array($html[$open + 1] ?? '', array('!', '?'), true)) {
                $end = strpos($html, '>', $open + 2);
                $offset = false === $end ? $length : $end + 1;
                continue;
            }
            if (!preg_match('/\G<(\/)?([a-z][^\s\/><]*+)(?=[\s\/>])/i', $html, $match, 0, $open)) {
                $offset = $open + 1;
                continue;
            }
            $tagName = strtolower($match[2]);
            $attributeStart = $open + strlen($match[0]);
            $openEnd = self::tagEnd($html, $attributeStart);
            if (null === $openEnd) break;
            $offset = $openEnd + 1;
            if ('/' === $match[1]) {
                if ('head' === $tagName || 'body' === $tagName) $inHead = false;
                if ('template' === $tagName) array_pop($templates);
                continue;
            }
            $inTemplate = in_array(true, $templates, true);
            if ('template' === $tagName) $templates[] = $inTemplate || '' === trim(self::attribute(substr($html, $open, $openEnd + 1 - $open), 'shadowrootmode'));
            if ('head' === $tagName) $inHead = true;
            if ('body' === $tagName) $inHead = false;
            $content = '';
            if ('plaintext' === $tagName) break;
            // RCDATA also hides tag examples. Scripting-enabled noscript is raw
            // text, as in the destination that executes materialized scripts.
            if (in_array($tagName, array('script', 'style', 'title', 'textarea', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript'), true)) {
                $close = self::closingTag($html, $offset, $tagName);
                if (null === $close) break;
                $content = substr($html, $offset, $close['offset'] - $offset);
                $offset = $close['end_offset'];
            }
            // Retain declarations, not a second copy of every document tag.
            if ($name !== $tagName && (null === $key || !in_array($tagName, array('style', 'script', 'link'), true))) continue;
            $record = array(
                'tag' => substr($html, $open, $openEnd + 1 - $open),
                'attributes' => substr($html, $attributeStart, $openEnd - $attributeStart),
                'content' => $content,
                'offset' => $open,
                'end_offset' => $offset,
                'placement' => $inHead ? 'head' : 'body',
                // Inside inert <template> content, which the browser never runs or loads.
                'inert' => $inTemplate,
            );
            if (null !== $key) $all[$tagName][] = $record;
            if ($name === $tagName) $tags[] = $record;
        }
        if (null !== $key) self::$documents[$key] = $all;
        return $tags;
    }

    private static function tagEnd(string $html, int $offset): ?int
    {
        $length = strlen($html);
        while ($offset < $length) {
            $offset += strcspn($html, '=>', $offset);
            if ($offset >= $length) break;
            if ('>' === $html[$offset]) return $offset;
            ++$offset;
            $offset += strspn($html, " \t\n\r\v\f", $offset);
            if ($offset >= $length) break;
            if ('>' === $html[$offset]) return $offset;
            if ('"' === $html[$offset] || "'" === $html[$offset]) {
                $end = strpos($html, $html[$offset], $offset + 1);
                if (false === $end) return null;
                $offset = $end + 1;
            } else {
                // Quotes inside an unquoted value are ordinary bytes, not
                // delimiters. Only whitespace or > terminates that value.
                $offset += strcspn($html, " \t\n\r\v\f>", $offset);
                if ($offset < $length && '>' === $html[$offset]) return $offset;
            }
        }
        return null;
    }

    /** @return array{offset:int,end_offset:int}|null */
    private static function closingTag(string $html, int $offset, string $name): ?array
    {
        $prefix = '</' . $name;
        while (false !== ($close = stripos($html, $prefix, $offset))) {
            $boundary = $html[$close + strlen($prefix)] ?? '';
            if ('>' !== $boundary && '/' !== $boundary && !ctype_space($boundary)) {
                $offset = $close + strlen($prefix);
                continue;
            }
            $end = self::tagEnd($html, $close + strlen($prefix));
            return null === $end ? null : array('offset' => $close, 'end_offset' => $end + 1);
        }
        return null;
    }

    /** One attribute's value on an opening tag, matched case-insensitively; '' when absent. */
    public static function attribute(string $tag, string $name): string
    {
        return self::attributes($tag)[strtolower($name)] ?? '';
    }
}
