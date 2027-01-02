<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMComment;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Selector arms whose subject steps aside for a value every element it can
 * style on one document already carries. Projection restates an author rule
 * on a block with guards such as `:not(.has-background)` or
 * `:not([style*="padding"])`, so the block's own value wins. When every
 * element of the document the arm can style carries the excluded class or
 * inline style in its markup, the arm matches nothing there, yet each
 * visitor of that route downloads it.
 *
 * The proof reads what the document renders as block markup (its own
 * blocks, the template parts only its template renders and everything
 * every route renders) and assumes anything WordPress, a script or a runtime
 * record can add at render is there:
 *
 * - The arm is anchored at its first compound naming a reliable class: one
 *   only markup spelling it puts on an element. That excludes classes
 *   WordPress or the engine add at render, classes a script, a runtime
 *   record or the document's metadata names, and classes a dynamic block
 *   renders from its attributes (their `className` occurrences outnumber the
 *   elements carrying them). Compounds before the anchor are dropped, so the
 *   arm only grows.
 * - Below the anchor every block must be a static one, whose saved markup is
 *   what renders; each later compound is read through its combinator (child
 *   or descendant; a sibling combinator leaves the arm alone). WordPress
 *   adds classes at render only to a block's wrapper element, and never
 *   a block's element class (`wp-block-button__link`), so a class
 *   requirement an element does not meet holds anyway when a script names
 *   it, when it is neither reliable nor one WordPress adds, or when it is
 *   one WordPress adds other than an element class and the element is a
 *   block wrapper.
 * - Pseudo-classes, attribute tests and the subject's other guards are not
 *   read, which again only grows the arm.
 *
 * The arm is excluded when it can style some element and every element it
 * can style carries one of the subject's excluded classes (that no script
 * names) or excluded inline style text in its markup.
 */
final class ExcludedGuardArms
{
    /** Blocks whose saved markup is what the front end renders inside them. */
    private const STATIC_BLOCKS = array('group', 'columns', 'column', 'paragraph', 'heading', 'buttons', 'button', 'list', 'list-item', 'separator', 'spacer', 'quote', 'pullquote', 'preformatted', 'code', 'verse', 'details', 'table', 'media-text');
    private const SEAM = 'blocks-engine-guard-index-seam';

    /** @var array<int,array<string,true>> Element id => its markup classes. */
    private array $classLists = array();
    /** @var array<string,list<DOMElement>> */
    private array $byClass = array();
    /** @var array<int,bool> */
    private array $wrappers = array();
    /** @var array<int,true> Elements containing a non-static block's opening comment. */
    private array $dynamic = array();
    private ?self $common = null;
    private ?bool $bodyFragment = null;
    /** @var array<string,true> Classes a dynamic block renders from its attributes: never reliable here. */
    private array $unreliable = array();
    /**
     * Every element, held so each keeps its object id (the key of the maps
     * above) for as long as the index serves stylesheets.
     *
     * @var list<DOMElement>
     */
    private array $elements = array();

    /**
     * The index of one document's block markup. It depends on the markup
     * alone, so one index serves every stylesheet the document is delivered.
     *
     * @param string $markup The document's block markup, including its route-only parts.
     * @param self|null $common A standalone index of the shared markup that follows $markup.
     */
    public function __construct(private readonly string $markup, ?self $common = null)
    {
        $combined = $markup . ($common->markup ?? '');
        $dom = null;
        if (null !== $common && $common->isBodyFragment() && $this->isBodyFragment() && !str_contains($markup, self::SEAM)) {
            $dom = self::parse($markup . '<!--' . self::SEAM . '-->');
            if (self::removeSeam($dom)) $this->common = $common;
            else $dom = null;
        }
        $dom ??= self::parse($combined);
        foreach ($dom->getElementsByTagName('*') as $element) {
            $this->elements[] = $element;
            $classes = preg_split('/\s+/', (string) $element->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: array();
            $this->classLists[spl_object_id($element)] = array_fill_keys($classes, true);
            foreach (array_unique($classes) as $class) $this->byClass[$class][] = $element;
        }
        $this->indexDynamicAncestors($dom);
        // A class a dynamic block renders from its attributes is spelled in
        // more `className` attributes than elements carry it. Read the raw
        // text as one stream, and count carriers across both indexes.
        if (preg_match_all('/"className"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $combined, $names)) {
            $counts = array();
            foreach ($names[1] as $name) {
                $value = json_decode('"' . $name . '"');
                foreach (is_string($value) ? array_unique(preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: array()) : array() as $class) $counts[$class] = ($counts[$class] ?? 0) + 1;
            }
            foreach ($counts as $class => $count) {
                if ($count > $this->carrierCount((string) $class)) $this->unreliable[(string) $class] = true;
            }
        }
    }

    private static function parse(string $markup): DOMDocument
    {
        return HtmlSerialization::parseDocument('<html><body>' . $markup . '</body></html>');
    }

    /**
     * Document-level tags or encoding hints can change how the other
     * fragment parses. Without them the synthetic html and body have no
     * classes, so neither can anchor the proof across the two fragments.
     */
    private function isBodyFragment(): bool
    {
        return $this->bodyFragment ??= 0 === preg_match('~</?(?:html|head|body|frameset|meta)\b|<!doctype\b|<\?xml\b~i', $this->markup);
    }

    /**
     * Only split where the parser has returned to the body and a shared
     * element cannot become the wrapper of a route-local opening comment.
     * Otherwise keep the original concatenated parse and its error recovery.
     */
    private static function removeSeam(DOMDocument $dom): bool
    {
        $body = $dom->getElementsByTagName('body')->item(0);
        $seam = $body?->lastChild;
        if (!$seam instanceof DOMComment || self::SEAM !== $seam->data) return false;
        for ($node = $seam->previousSibling; null !== $node; $node = $node->previousSibling) {
            if (XML_TEXT_NODE === $node->nodeType && '' === trim((string) $node->nodeValue)) continue;
            if (XML_COMMENT_NODE === $node->nodeType && 1 === preg_match('/^\s*wp:/', (string) $node->nodeValue)) return false;
            break;
        }
        $body->removeChild($seam);
        return true;
    }

    private function carrierCount(string $class): int
    {
        return count($this->byClass[$class] ?? array()) + count($this->common?->byClass[$class] ?? array());
    }

    /**
     * The distinct selector arms of a stylesheet's style rules outside
     * `@scope` that {@see self::excluded()} can decide, each read once: its
     * subject's guards and every compound's type and required classes. What
     * the arm reads depends on the sheet alone, so one reading serves every
     * document the sheet is delivered.
     *
     * @return list<array{arm:string,guards:list<array{0:string,1:string}>,compounds:list<array{type:?string,classes:list<string>,combinator:string}>}>
     */
    public static function arms(string $css): array
    {
        $texts = array();
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body, array $ancestors) use (&$texts): void {
            foreach ($ancestors as $ancestor) if (1 === preg_match('/^@scope\b/i', ltrim($ancestor))) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
                $arm = trim($arm);
                if ('' !== $arm) $texts[$arm] = true;
            }
        });
        $arms = array();
        foreach (array_keys($texts) as $arm) {
            $arm = (string) $arm;
            if (str_contains($arm, '&') || !str_contains($arm, ':not(')) continue;
            $tokens = CssSelectorTokenizer::tokenize($arm);
            if (!$tokens['supported'] || array() === $tokens['compounds']) continue;
            $guards = self::guards((string) end($tokens['compounds']));
            if (array() === $guards) continue;
            $compounds = array();
            foreach ($tokens['compounds'] as $index => $compound) {
                $compounds[] = array(
                    'type' => 1 === preg_match('/^[a-zA-Z][\w-]*/', $compound, $type) ? strtolower($type[0]) : null,
                    'classes' => RouteStylesheetDeliveries::requiredClasses($compound),
                    'combinator' => trim($tokens['combinators'][$index - 1] ?? ' '),
                );
            }
            $arms[] = array('arm' => $arm, 'guards' => $guards, 'compounds' => $compounds);
        }
        return $arms;
    }

    /**
     * @param list<array{arm:string,guards:list<array{0:string,1:string}>,compounds:list<array{type:?string,classes:list<string>,combinator:string}>}> $arms A stylesheet's arms (see {@see self::arms()}).
     * @param array<string,true> $reliable Classes only markup puts on an element (see the class summary); those a dynamic block renders are dropped here.
     * @param callable(string):bool $scripted Whether a shipped script names a class.
     * @param callable(string):bool $generated Whether WordPress or the engine may add a class at render.
     * @return array<string,true> Trimmed arm text => true.
     */
    public function excluded(array $arms, array $reliable, callable $scripted, callable $generated): array
    {
        $reliable = array_diff_key($reliable, $this->unreliable);
        $excluded = array();
        foreach ($arms as $arm) {
            if ($this->excludes($arm, $reliable, $scripted, $generated)) $excluded[$arm['arm']] = true;
        }
        return $excluded;
    }

    /**
     * @param array{arm:string,guards:list<array{0:string,1:string}>,compounds:list<array{type:?string,classes:list<string>,combinator:string}>} $arm
     * @param array<string,true> $reliable
     * @param callable(string):bool $scripted
     * @param callable(string):bool $generated
     */
    private function excludes(array $arm, array $reliable, callable $scripted, callable $generated): bool
    {
        $guards = array_values(array_filter($arm['guards'], static fn(array $guard): bool => 'style' === $guard[0] || !$scripted($guard[1])));
        if (array() === $guards) return false;
        $compounds = array();
        foreach ($arm['compounds'] as $compound) {
            if (array() === $compounds && array() === array_filter($compound['classes'], static fn(string $class): bool => isset($reliable[$class]))) continue;
            if (array() !== $compounds && !in_array($compound['combinator'], array('', '>'), true)) return false;
            $compounds[] = array('type' => $compound['type'], 'classes' => $compound['classes'], 'child' => array() !== $compounds && '>' === $compound['combinator']);
        }
        if (array() === $compounds) return false;
        $holds = function (DOMElement $element, array $compound) use ($reliable, $scripted, $generated): bool {
            if (null !== $compound['type'] && strtolower($element->tagName) !== $compound['type']) return false;
            $id = spl_object_id($element);
            $classes = $this->classLists[$id] ?? $this->common?->classLists[$id] ?? array();
            foreach ($compound['classes'] as $class) {
                if (isset($classes[$class])) continue;
                if (isset($reliable[$class])) return false;
                if ($scripted($class)) continue;
                if (!$generated($class) || (!str_contains($class, '__') && $this->wrapper($element))) continue;
                return false;
            }
            return true;
        };
        $rarest = null;
        $fewest = PHP_INT_MAX;
        foreach ($compounds[0]['classes'] as $class) {
            if (!isset($reliable[$class])) continue;
            $count = $this->carrierCount($class);
            if ($count < $fewest) {
                $rarest = $class;
                $fewest = $count;
            }
        }
        if (null === $rarest) return false;
        $matched = array();
        foreach (array($this->byClass[$rarest] ?? array(), $this->common?->byClass[$rarest] ?? array()) as $carriers) {
            foreach ($carriers as $element) if ($holds($element, $compounds[0])) $matched[spl_object_id($element)] = $element;
        }
        for ($i = 1, $count = count($compounds); $i < $count && array() !== $matched; ++$i) {
            $next = array();
            foreach ($matched as $element) {
                if ($this->rendersDynamically($element)) return false;
                $candidates = $compounds[$i]['child'] ? $element->childNodes : $element->getElementsByTagName('*');
                foreach ($candidates as $candidate) {
                    if ($candidate instanceof DOMElement && $holds($candidate, $compounds[$i])) $next[spl_object_id($candidate)] = $candidate;
                }
            }
            $matched = $next;
        }
        if (array() === $matched) return false;
        foreach ($matched as $element) {
            $id = spl_object_id($element);
            $classes = $this->classLists[$id] ?? $this->common?->classLists[$id] ?? array();
            $style = (string) $element->getAttribute('style');
            $held = false;
            foreach ($guards as [$kind, $value]) {
                if ('class' === $kind ? isset($classes[$value]) : str_contains($style, $value)) { $held = true; break; }
            }
            if (!$held) return false;
        }
        return true;
    }

    /** Whether $element is a block's wrapper: the first element after its opening block comment. */
    private function wrapper(DOMElement $element): bool
    {
        $id = spl_object_id($element);
        if (isset($this->common?->classLists[$id])) return $this->common->wrapper($element);
        return $this->wrappers[$id] ??= (static function (DOMElement $element): bool {
            for ($node = $element->previousSibling; null !== $node; $node = $node->previousSibling) {
                if (XML_TEXT_NODE === $node->nodeType && '' === trim((string) $node->nodeValue)) continue;
                return XML_COMMENT_NODE === $node->nodeType && 1 === preg_match('/^\s*wp:/', (string) $node->nodeValue);
            }
            return false;
        })($element);
    }

    /** Whether a block other than a static one sits inside $element. */
    private function rendersDynamically(DOMElement $element): bool
    {
        $id = spl_object_id($element);
        return isset($this->dynamic[$id]) || isset($this->common?->dynamic[$id]);
    }

    private function indexDynamicAncestors(DOMDocument $dom): void
    {
        foreach ((new DOMXPath($dom))->query('//comment()') ?: array() as $comment) {
            if (1 !== preg_match('/^\s*wp:([a-z0-9\/-]+)/', (string) $comment->nodeValue, $block)) continue;
            $name = str_starts_with($block[1], 'core/') ? substr($block[1], 5) : $block[1];
            if (in_array($name, self::STATIC_BLOCKS, true)) continue;
            for ($ancestor = $comment->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
                $id = spl_object_id($ancestor);
                if (isset($this->dynamic[$id])) break; // Its ancestors are already marked too.
                $this->dynamic[$id] = true;
            }
        }
    }

    /**
     * The subject's top-level exclusions of one class or inline style text.
     *
     * @return list<array{0:string,1:string}>
     */
    private static function guards(string $compound): array
    {
        $guards = array();
        $length = strlen($compound);
        $depth = 0;
        $quote = null;
        for ($i = 0; $i < $length; ++$i) {
            $char = $compound[$i];
            if ('\\' === $char) { ++$i; continue; }
            if (null !== $quote) { if ($char === $quote) $quote = null; continue; }
            if ('"' === $char || "'" === $char) { $quote = $char; continue; }
            if (0 === $depth && ':' === $char && 0 === substr_compare($compound, ':not(', $i, 5, true)) {
                $open = $i + 5;
                $level = 1;
                $inner = null;
                for ($end = $open; $end < $length && $level > 0; ++$end) {
                    $c = $compound[$end];
                    if ('\\' === $c) ++$end;
                    elseif (null !== $inner) { if ($c === $inner) $inner = null; }
                    elseif ('"' === $c || "'" === $c) $inner = $c;
                    elseif ('(' === $c || '[' === $c) ++$level;
                    elseif (')' === $c || ']' === $c) --$level;
                }
                if (0 !== $level) return array();
                $argument = trim(substr($compound, $open, $end - 1 - $open));
                if (1 === preg_match('/^\.(-?[_a-zA-Z][\w-]*)$/D', $argument, $match)) $guards[] = array('class', $match[1]);
                elseif (1 === preg_match('/^\[\s*style\s*\*=\s*(?:"([^"\\\\]+)"|\'([^\'\\\\]+)\'|([\w-]+))\s*\]$/D', $argument, $match)) $guards[] = array('style', $match[1] . ($match[2] ?? '') . ($match[3] ?? ''));
                $i = $end - 1;
                continue;
            }
            if ('(' === $char || '[' === $char) ++$depth;
            elseif (')' === $char || ']' === $char) --$depth;
        }
        return $guards;
    }
}
