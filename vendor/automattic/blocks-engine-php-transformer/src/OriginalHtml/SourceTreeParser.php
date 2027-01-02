<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\OriginalHtml;

/**
 * Builds a tree over a document without losing its bytes.
 *
 * PHP's parsers reserialize markup and keep no offsets. This one records where
 * every tag starts and ends, so a section can be cut from the source as it was
 * written. It follows HTML's rules for end tags a source may leave out; markup
 * whose nesting a tree cannot represent marks its container opaque.
 */
final class SourceTreeParser
{
    /**
     * One attribute as a browser reads it: what is before it, its name, its value with the `=`.
     * A quote opens a value directly after the `=` only; elsewhere it is a stray character.
     * A quote that is never closed leaves the tag open, so it matches nothing.
     */
    public const ATTRIBUTE = '([ \t\n\f\r/]*+)([^ \t\n\f\r/>][^ \t\n\f\r/>=]*+)([ \t\n\f\r]*+=[ \t\n\f\r]*+(?:"[^"]*+"|\'[^\']*+\'|(?!["\'])[^ \t\n\f\r>]*+)|(?![ \t\n\f\r]*+=))';

    public const VOID = array('area' => 1, 'base' => 1, 'br' => 1, 'col' => 1, 'embed' => 1, 'hr' => 1, 'img' => 1, 'input' => 1, 'link' => 1, 'meta' => 1, 'param' => 1, 'source' => 1, 'track' => 1, 'wbr' => 1);
    private const RAW = array('script' => 1, 'style' => 1, 'noscript' => 1, 'iframe' => 1, 'noembed' => 1, 'noframes' => 1, 'xmp' => 1);
    private const RAW_DECODED = array('title' => 1, 'textarea' => 1);
    private const HEAD = array('base' => 1, 'link' => 1, 'meta' => 1, 'noscript' => 1, 'script' => 1, 'style' => 1, 'template' => 1, 'title' => 1);
    private const CLOSES_PARAGRAPH = array('address' => 1, 'article' => 1, 'aside' => 1, 'blockquote' => 1, 'center' => 1, 'details' => 1, 'dialog' => 1, 'dir' => 1, 'div' => 1, 'dl' => 1, 'dd' => 1, 'dt' => 1, 'fieldset' => 1, 'figcaption' => 1, 'figure' => 1, 'footer' => 1, 'form' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'header' => 1, 'hgroup' => 1, 'hr' => 1, 'li' => 1, 'main' => 1, 'menu' => 1, 'nav' => 1, 'ol' => 1, 'p' => 1, 'pre' => 1, 'search' => 1, 'section' => 1, 'summary' => 1, 'table' => 1, 'ul' => 1);
    /** An open element of the first kind ends where one of the second starts, unless a boundary lies between. */
    private const SIBLINGS = array(
        'li' => array(array('li'), array('ul', 'ol', 'menu')),
        'dt' => array(array('dt', 'dd'), array('dl')),
        'dd' => array(array('dt', 'dd'), array('dl')),
        'option' => array(array('option'), array('select', 'datalist', 'optgroup')),
        'optgroup' => array(array('option', 'optgroup'), array('select')),
        'tr' => array(array('td', 'th', 'tr', 'caption', 'colgroup'), array('table')),
        'td' => array(array('td', 'th'), array('tr', 'table')),
        'th' => array(array('td', 'th'), array('tr', 'table')),
        'thead' => array(array('td', 'th', 'tr', 'caption', 'colgroup', 'thead', 'tbody', 'tfoot'), array('table')),
        'tbody' => array(array('td', 'th', 'tr', 'caption', 'colgroup', 'thead', 'tbody', 'tfoot'), array('table')),
        'tfoot' => array(array('td', 'th', 'tr', 'caption', 'colgroup', 'thead', 'tbody', 'tfoot'), array('table')),
        'button' => array(array('button'), array()),
        'a' => array(array('a'), array('td', 'th', 'object', 'template')),
        'rt' => array(array('rt', 'rp'), array('ruby')),
        'rp' => array(array('rt', 'rp'), array('ruby')),
    );
    /** Elements whose end tag may be left out, so closing an ancestor over them is ordinary. */
    private const END_OPTIONAL = array('p' => 1, 'li' => 1, 'dt' => 1, 'dd' => 1, 'option' => 1, 'optgroup' => 1, 'tr' => 1, 'td' => 1, 'th' => 1, 'thead' => 1, 'tbody' => 1, 'tfoot' => 1, 'caption' => 1, 'colgroup' => 1, 'rt' => 1, 'rp' => 1);

    private const REOPENED = array('a' => 1, 'b' => 1, 'big' => 1, 'code' => 1, 'em' => 1, 'font' => 1, 'i' => 1, 'nobr' => 1, 's' => 1, 'small' => 1, 'strike' => 1, 'strong' => 1, 'tt' => 1, 'u' => 1);

    private string $source = '';
    /** @var list<SourceNode> */
    private array $stack = array();
    private SourceNode $document;
    private ?SourceNode $html = null;
    private ?SourceNode $head = null;
    private ?SourceNode $body = null;
    /** The head has ended, so what comes next is the body's even if it could stand in a head. */
    private bool $afterHead = false;

    /** @return array{html:SourceNode,head:SourceNode,body:SourceNode} */
    public function parse(string $source): array
    {
        $this->source = $source;
        $this->document = new SourceNode('element', '#document', start: 0);
        $this->stack = array($this->document);
        $this->html = $this->head = $this->body = null;
        $this->afterHead = false;
        $length = strlen($source);
        $offset = 0;
        while ($offset < $length) {
            $next = strpos($source, '<', $offset);
            $next = false === $next ? $length : $next;
            // A `<` that opens nothing is text, together with what follows it.
            while ($next < $length && !preg_match('~\G<(?:[a-zA-Z]|/[a-zA-Z]|!|\?|/)~A', $source, $match, 0, $next)) {
                $after = strpos($source, '<', $next + 1);
                $next = false === $after ? $length : $after;
            }
            if ($next > $offset) $this->text($offset, $next);
            if ($next >= $length) break;
            $offset = $this->markup($next, $length);
        }
        while (count($this->stack) > 1) $this->pop($length);
        $this->ensureBody($length);

        return array('html' => $this->html, 'head' => $this->head, 'body' => $this->body);
    }

    private function markup(int $start, int $length): int
    {
        if (substr_compare($this->source, '<!--', $start, 4) === 0) {
            $end = strpos($this->source, '-->', $start + 4);
            $end = false === $end ? $length : $end + 3;
            $this->append(new SourceNode('comment', value: substr($this->source, $start + 4, max(0, $end - $start - 7)), start: $start), $end);

            return $end;
        }
        if (in_array($this->source[$start + 1], array('!', '?'), true) || !preg_match('~\G</?([a-zA-Z][^\s/>]*)~', $this->source, $name, 0, $start)) {
            $end = strpos($this->source, '>', $start);

            return false === $end ? $length : $end + 1;
        }
        $end = $this->tagEnd($start + strlen($name[0]), $length);
        $tag = strtolower($name[1]);
        if ('/' === $this->source[$start + 1]) {
            $this->closeTag($tag, $start, $end);

            return $end;
        }

        return $this->openTag($tag, $start, $end, $length);
    }

    /** The byte after a tag's `>`, or the end of the source when the tag is never closed. */
    private function tagEnd(int $offset, int $length): int
    {
        return preg_match('~\G(?:' . self::ATTRIBUTE . ')*+[ \t\n\f\r/]*+>~', $this->source, $tag, 0, $offset) ? $offset + strlen($tag[0]) : $length;
    }

    private function openTag(string $tag, int $start, int $end, int $length): int
    {
        $markup = substr($this->source, $start, $end - $start);
        $attributes = self::attributes($markup);
        if ('html' === $tag) {
            if (null === $this->html) {
                $this->html = $this->push(new SourceNode('element', 'html', attributes: $attributes, start: $start), $end);
            } else {
                $this->html->attributes += $attributes;
            }

            return $end;
        }
        if ('head' === $tag) {
            if (null === $this->head && null === $this->body) {
                $this->ensureHtml($start);
                $this->head = $this->push(new SourceNode('element', 'head', attributes: $attributes, start: $start), $end);
            }

            return $end;
        }
        if ('body' === $tag) {
            if (null === $this->body) {
                $this->closeHead($start);
                $this->body = $this->push(new SourceNode('element', 'body', attributes: $attributes, start: $start), $end);
            } else {
                $this->body->attributes += $attributes;
            }

            return $end;
        }
        $foreign = $this->inForeign();
        if (null === $this->body) {
            if (isset(self::HEAD[$tag]) && !$this->afterHead) {
                if (null === $this->head) {
                    $this->ensureHtml($start);
                    $this->head = $this->push(new SourceNode('element', 'head'), $start);
                }
            } elseif (!$this->isOpen('template')) {
                $this->ensureBody($start);
            }
        }
        if (!$foreign) $this->closeImplied($tag, $start);
        $node = new SourceNode('element', $tag, attributes: $attributes, start: $start);
        if ((!$foreign && isset(self::VOID[$tag])) || (($foreign || 'svg' === $tag || 'math' === $tag) && str_ends_with($markup, '/>'))) {
            $node->openEnd = $end;
            $this->append($node, $end);

            return $end;
        }
        $this->push($node, $end);
        if ($foreign || (!isset(self::RAW[$tag]) && !isset(self::RAW_DECODED[$tag]))) return $end;
        $close = $this->rawEnd($tag, $end, $length);
        if ($close > $end) {
            $raw = substr($this->source, $end, $close - $end);
            $this->append(new SourceNode('text', value: isset(self::RAW_DECODED[$tag]) ? self::decode($raw) : $raw, start: $end), $close);
        }

        return $close;
    }

    private function rawEnd(string $tag, int $offset, int $length): int
    {
        while (false !== ($close = stripos($this->source, '</' . $tag, $offset))) {
            $after = $this->source[$close + 2 + strlen($tag)] ?? '>';
            if (ctype_space($after) || '>' === $after || '/' === $after) return $close;
            $offset = $close + 2;
        }

        return $length;
    }

    private function closeImplied(string $tag, int $offset): void
    {
        if (isset(self::CLOSES_PARAGRAPH[$tag])) $this->closeUpTo(array('p'), array('button', 'table', 'td', 'th', 'caption', 'object', 'template', 'marquee', 'svg'), $offset);
        if (preg_match('/^h[1-6]$/', $tag) && preg_match('/^h[1-6]$/', $this->current()->tag)) $this->pop($offset);
        if (isset(self::SIBLINGS[$tag])) {
            list($ends, $boundaries) = self::SIBLINGS[$tag];
            while ($this->closeUpTo($ends, $boundaries, $offset)) {
                // Each pass ends one open sibling: a cell, then its row, then its section.
            }
        }
        if ('tr' === $tag && 'table' === $this->current()->tag) $this->push(new SourceNode('element', 'tbody'), $offset);
        if (in_array($tag, array('td', 'th'), true) && in_array($this->current()->tag, array('table', 'thead', 'tbody', 'tfoot'), true)) {
            if ('table' === $this->current()->tag) $this->push(new SourceNode('element', 'tbody'), $offset);
            $this->push(new SourceNode('element', 'tr'), $offset);
        }
    }

    /** @param list<string> $tags @param list<string> $boundaries */
    private function closeUpTo(array $tags, array $boundaries, int $offset): bool
    {
        for ($index = count($this->stack) - 1; $index > 0; --$index) {
            $open = $this->stack[$index]->tag;
            if (in_array($open, $tags, true)) {
                $this->popTo($index, $offset, true);

                return true;
            }
            if (in_array($open, $boundaries, true) || 'body' === $open) return false;
        }

        return false;
    }

    private function closeTag(string $tag, int $start, int $end): void
    {
        if ('body' === $tag || 'html' === $tag) return;
        if ('head' === $tag) {
            $this->closeHead($start, $end);

            return;
        }
        for ($index = count($this->stack) - 1; $index > 0; --$index) {
            $open = $this->stack[$index];
            if ($open->tag === $tag) {
                // Closed over something still open, these start again after it, outside their own bytes.
                if (isset(self::REOPENED[$tag]) && array_filter(array_slice($this->stack, $index + 1), static fn(SourceNode $node): bool => null !== $node->start)) $this->stack[max(1, $index - 1)]->opaque = true;
                $this->popTo($index + 1, $start, false);
                $open->closeStart = $start;
                $this->pop($end);

                return;
            }
            if ($open === $this->body || $open === $this->head) break;
        }
        // `</p>` and `</br>` without a start tag still make an element.
        if (in_array($tag, array('p', 'br'), true)) $this->current()->opaque = true;
    }

    private function popTo(int $index, int $offset, bool $implied): void
    {
        for ($open = count($this->stack) - 1; $open >= $index; --$open) {
            $node = $this->stack[$open];
            // Closing over an element that needs its own end tag: the browser moves nodes here.
            if (!isset(self::END_OPTIONAL[$node->tag]) && !($implied && $open === $index) && null !== $node->start) $this->stack[max(1, $index - 1)]->opaque = true;
            if ($implied && $open === $index && !isset(self::END_OPTIONAL[$node->tag])) $this->stack[max(1, $index - 1)]->opaque = true;
            $this->pop($offset);
        }
    }

    private function closeHead(int $start, ?int $end = null): void
    {
        $this->ensureHtml($start);
        if (null === $this->head) {
            $this->head = new SourceNode('element', 'head');
            $this->append($this->head, $start);
        }
        while ($this->current() !== $this->html && count($this->stack) > 1) {
            if ($this->current() === $this->head && null !== $end) $this->head->closeStart = $start;
            $this->pop($end ?? $start);
        }
        $this->afterHead = true;
    }

    private function ensureHtml(int $offset): void
    {
        if (null === $this->html) $this->html = $this->push(new SourceNode('element', 'html'), $offset);
    }

    private function ensureBody(int $offset): void
    {
        if (null !== $this->body) return;
        $this->closeHead($offset);
        $this->body = $this->push(new SourceNode('element', 'body'), $offset);
    }

    private function text(int $start, int $end): void
    {
        $raw = substr($this->source, $start, $end - $start);
        if (null === $this->body) {
            if ('' === trim($raw)) return;
            $this->ensureBody($start);
        }
        $this->append(new SourceNode('text', value: self::decode($raw), start: $start), $end);
    }

    private function current(): SourceNode
    {
        return $this->stack[count($this->stack) - 1];
    }

    private function isOpen(string $tag): bool
    {
        foreach ($this->stack as $node) if ($tag === $node->tag) return true;

        return false;
    }

    private function inForeign(): bool
    {
        for ($index = count($this->stack) - 1; $index > 0; --$index) {
            if ('foreignobject' === $this->stack[$index]->tag) return false;
            if (in_array($this->stack[$index]->tag, array('svg', 'math'), true)) return true;
        }

        return false;
    }

    private function push(SourceNode $node, int $openEnd): SourceNode
    {
        $node->openEnd = $openEnd;
        $this->append($node, $openEnd);
        $this->stack[] = $node;

        return $node;
    }

    private function append(SourceNode $node, int $end): void
    {
        $node->end = $end;
        $node->parent = $this->current();
        $node->parent->children[] = $node;
    }

    private function pop(int $end): void
    {
        $node = array_pop($this->stack);
        if ($node instanceof SourceNode) $node->end = $end;
    }

    /** @return array<string,string> */
    public static function attributes(string $markup): array
    {
        $attributes = array();
        $offset = (int) strcspn($markup, " \t\n\r\f/>", 1) + 1;
        $pattern = '~\G[\s/]*+([^\s/>=][^\s/>=]*+)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s>]*+)))?~';
        while (preg_match($pattern, $markup, $match, PREG_UNMATCHED_AS_NULL, $offset)) {
            $offset += strlen($match[0]);
            $name = strtolower($match[1]);
            // A numeric name would become an integer key.
            if (!isset($attributes[$name]) && !ctype_digit($name)) $attributes[$name] = self::decode($match[2] ?? $match[3] ?? $match[4] ?? '');
        }

        return $attributes;
    }

    private static function decode(string $text): string
    {
        return str_contains($text, '&') ? html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $text;
    }
}
