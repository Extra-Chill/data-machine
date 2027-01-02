<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/** Shared HTML tokenizer for captured source markup. */
final class HtmlMarkupParser
{
    /** The bytes ctype_space() accepts, so whole runs scan in one call. */
    private const SPACE_BYTES = " \t\n\r\x0B\f";
    private const NAME_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789:-';

    /** @return array<int,array<string,mixed>> */
    public static function htmlMarkupNodes(string $content): array
    {
        return iterator_to_array(self::scan($content), false);
    }

    /** @return \Generator<int,array<string,mixed>> */
    public static function scan(string $content, bool $withOffsets = false): \Generator
    {
        $length = strlen($content); $offset = 0;
        while ($offset < $length) {
            $start = strpos($content, '<', $offset); if (false === $start) break;
            if (0 === substr_compare($content, '<!--', $start, 4)) { $end = strpos($content, '-->', $start + 4); if (false === $end) break; yield array('kind' => 'comment', 'content' => substr($content, $start + 4, $end - $start - 4)) + ($withOffsets ? array('offset' => $start + 4) : array()); $offset = $end + 3; continue; }
            if ($start + 1 < $length && '!' === $content[$start + 1]) { if (0 === substr_compare($content, '<![CDATA[', $start, 9)) { $end = strpos($content, ']]>', $start + 9); $offset = false === $end ? $length : $end + 3; continue; } $cursor = $start + 2; $quote = ''; while ($cursor < $length) { if ('' !== $quote) { if ($quote === $content[$cursor]) $quote = ''; ++$cursor; continue; } if ('"' === $content[$cursor] || "'" === $content[$cursor]) { $quote = $content[$cursor++]; continue; } if ('>' === $content[$cursor++]) break; } $offset = $cursor; continue; }
            $cursor = $start + 1; if ($cursor >= $length || !ctype_alpha($content[$cursor])) { $offset = $cursor; continue; }
            $nameStart = $cursor; $cursor += strspn($content, self::NAME_BYTES, $cursor);
            $name = strtolower(substr($content, $nameStart, $cursor - $nameStart)); $attributes = array(); $ranges = array();
            while ($cursor < $length) {
                $cursor += strspn($content, self::SPACE_BYTES, $cursor);
                if ($cursor >= $length) break;
                if ('>' === $content[$cursor] || ('/' === $content[$cursor] && $cursor + 1 < $length && '>' === $content[$cursor + 1])) { $selfClosing = '>' !== $content[$cursor]; $cursor += $selfClosing ? 2 : 1; $tag = array('kind' => 'tag', 'name' => $name, 'attributes' => $attributes); if (!$selfClosing) $tag['inner_offset'] = $cursor; yield $tag + ($withOffsets ? array('attribute_ranges' => $ranges) : array()); if ('style' === $name) { $closing = self::rawTextEnd($content, $name, $cursor); if (null !== $closing) { yield array('kind' => 'style', 'css' => substr($content, $cursor, $closing[0] - $cursor)) + ($withOffsets ? array('offset' => $cursor) : array()); $offset = $closing[1]; } else { yield array('kind' => 'style', 'css' => substr($content, $cursor)) + ($withOffsets ? array('offset' => $cursor) : array()); $offset = $length; } continue 2; } if ('plaintext' === $name) { $offset = $length; continue 2; } if (in_array($name, array('script', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'noscript'), true)) { $closing = self::rawTextEnd($content, $name, $cursor); if ('script' === $name && null !== $closing) yield array('kind' => 'rawtext', 'name' => $name, 'attributes' => $attributes, 'content' => substr($content, $cursor, $closing[0] - $cursor)); $offset = null === $closing ? $length : $closing[1]; continue 2; } $offset = $cursor; continue 2; }
                $attributeStart = $cursor; $cursor += strcspn($content, self::SPACE_BYTES . '=/>', $cursor);
                if ($attributeStart === $cursor) { ++$cursor; continue; }
                $attribute = strtolower(substr($content, $attributeStart, $cursor - $attributeStart)); $cursor += strspn($content, self::SPACE_BYTES, $cursor);
                if ($cursor >= $length || '=' !== $content[$cursor]) { if (!array_key_exists($attribute, $attributes)) $attributes[$attribute] = ''; continue; }
                ++$cursor; $cursor += strspn($content, self::SPACE_BYTES, $cursor);
                if ($cursor >= $length) { if (!array_key_exists($attribute, $attributes)) $attributes[$attribute] = ''; break; }
                if ('"' === $content[$cursor] || "'" === $content[$cursor]) { $quote = $content[$cursor++]; $valueStart = $cursor; $cursor = strpos($content, $quote, $cursor); if (false === $cursor) $cursor = $length; if (!array_key_exists($attribute, $attributes)) $attributes[$attribute] = substr($content, $valueStart, $cursor - $valueStart); $valueLength = $cursor - $valueStart; if ($cursor < $length) ++$cursor; if ($withOffsets) $ranges[$attribute][] = array($attributeStart, $cursor - $attributeStart, $valueStart, $quote, $valueLength); continue; }
                $valueStart = $cursor; $cursor += strcspn($content, self::SPACE_BYTES . '>', $cursor); if (!array_key_exists($attribute, $attributes)) $attributes[$attribute] = substr($content, $valueStart, $cursor - $valueStart); if ($withOffsets) $ranges[$attribute][] = array($attributeStart, $cursor - $attributeStart, $valueStart, '', $cursor - $valueStart);
            }
            yield array('kind' => 'tag', 'name' => $name, 'attributes' => $attributes) + ($withOffsets ? array('attribute_ranges' => $ranges) : array()); $offset = $cursor;
        }
    }
    /** @return array{0:int,1:int}|null */
    public static function rawTextEnd(string $content, string $name, int $offset): ?array
    {
        if (!preg_match('~</' . preg_quote($name, '~') . '(?=[\s/>])[^>]*>~i', $content, $match, PREG_OFFSET_CAPTURE, $offset)) return null;
        return array($match[0][1], $match[0][1] + strlen($match[0][0]));
    }

    /** The whitespace-collapsed text of an element whose content starts at $innerOffset. */
    public static function innerText(string $html, string $name, int $innerOffset): string
    {
        $closing = self::rawTextEnd($html, $name, $innerOffset);
        if (null === $closing) {
            return '';
        }
        $inner = substr($html, $innerOffset, $closing[0] - $innerOffset);
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }
}
