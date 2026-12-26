<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterializer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;
use DOMElement;

/**
 * Compiles author selectors to per-element engine classes from the capture's
 * rule match table ({@see BoxTree::ruleMatches()}, blocks-engine#8159).
 *
 * The table names, per author rule and selector, the elements the capture
 * browser matched. A selector it can vouch for is rewritten to one engine
 * class (`be-m-<hash>`, keyed by the matched selector, so every rule that
 * repeats a selector shares it), and that class is put on exactly the matched
 * elements, unioned across viewports. Declarations, at-rule nesting, source
 * order and keyframes are untouched; the stripped subject state and
 * pseudo-element are re-appended; the original specificity is kept by
 * repeating the class and adding `:not()` weight of the class's own name
 * (ADR 0007).
 *
 * A selector keeps its authored text unless all of these hold: the table
 * lists it as a top-level rule (nesting resolved against a parent is not
 * keyed by its own text) under `@media`, `@supports`, `@layer` or
 * `@container` only; it has no `unmatched_reason`; every rule listing it
 * agrees on its matches; it matched at least one element and only uniquely
 * identified `<body>` descendants; no element it matched at one viewport is
 * observed unmatched at another; its matched selector depends on no class or
 * attribute the page's scripts or the capture's replay state write and on no
 * state beyond document structure; and no element the table cannot name
 * matches it.
 *
 * An element whose block carries its class on another box (images, buttons,
 * RichText format tags) never receives the class. A selector that also
 * matched one keeps its authored text beside the compiled class, so the
 * element keeps its authored styling while every other element receives the
 * same class it does on any route where the selector matched no such element.
 * An element's classes therefore never depend on what else the route holds;
 * chrome repeated across routes lowers identically on each.
 *
 * Without a table the inputs are returned unchanged.
 */
final class RuleMatchSelectorCompilation
{
    public const CLASS_PREFIX = 'be-m-';

    /** At-rules whose content keeps a selector's meaning. `@scope` does not. */
    private const TRANSPARENT_AT_RULES = array('media', 'supports', 'layer', 'container');

    /**
     * Elements whose lowered block carries their class on a wrapper: an image
     * or table block on its figure, a button block on its `wp-block-button`
     * wrapper.
     */
    private const RELOCATED_CLASS_TAGS = array('img', 'svg', 'picture', 'button', 'table');

    /** Pseudo-classes whose truth is fixed by the captured document's structure. */
    private const STRUCTURAL_PSEUDO_CLASSES = array(
        'is', 'where', 'not', 'has', 'root', 'empty', 'first-child', 'last-child', 'only-child',
        'first-of-type', 'last-of-type', 'only-of-type', 'nth-child', 'nth-last-child',
        'nth-of-type', 'nth-last-of-type', 'lang', 'dir',
    );

    /** @var array<string, array{matched: string, state: list<string>, pseudo: string|null, ids: array<string, true>, viewports: array<string, array<string, true>>, refused: bool}> */
    private array $index = array();

    /** @var array<string, array{class: string, selector: string, authored: bool}|null> Compiled selector per canonical source selector, or null to keep it. */
    private array $compiled = array();

    /** @var array<string, list<string>> */
    private array $classesByNode = array();

    /** @var array<string, string> Engine class => canonical matched selector. */
    private array $classOwners = array();

    /** @var array<string, string> Compiled resting arm => authored selector. */
    private array $restingSelectorSources = array();

    /** @var array<string, DOMElement> Uniquely identified elements. */
    private array $elements = array();

    /** @var array<string, true> Ids of uniquely identified `<body>` descendants. */
    private array $bodyIds = array();

    /** @var list<DOMElement> `<body>` descendants without a usable id. */
    private array $unidentified = array();

    /** @var array<string, array<string, true>> Viewports at which each node was observed. */
    private array $observed = array();

    private RuntimeWrittenTokens $runtime;

    /**
     * @param array<string, mixed> $options
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, list<string>>} The HTML and options with author stylesheets compiled, and the engine classes each node id receives.
     */
    public static function apply(string $html, array $options): array
    {
        [$html, $options, $classes] = self::applyWithSources($html, $options);
        return array($html, $options, $classes);
    }

    /**
     * {@see self::apply()}, plus the original selector for each compiled
     * resting arm, so ownership can recover the container the arm names.
     * Stateful and pseudo-element arms are not interchangeable with resting
     * arms even when they share the same engine class.
     *
     * @param array<string, mixed> $options
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, list<string>>, 3: array<string, string>}
     */
    public static function applyWithSources(string $html, array $options): array
    {
        $tree = BoxTree::read($options['box_tree'] ?? null);
        $rules = BoxTree::ruleMatches($tree);
        if (null === $tree || null === $rules || ! is_array($tree['nodes'] ?? null)) return array($html, $options, array(), array());
        $compilation = new self($html, $options, $tree['nodes'], $rules);
        [$html, $options, $classes] = $compilation->rewrite($html, $options);
        return array($html, $options, $classes, $compilation->restingSelectorSources);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<mixed, mixed> $nodes
     * @param list<array{sheet: int, path: list<int>, selector: string, conditions: list<string>, unreadable: string|null, selectors: list<array{text: string, matched_as: string, state: list<string>, pseudo_element: string|null, unmatched_reason: string|null}>, matches: array<string, list<list<string>>|null>}> $rules
     */
    private function __construct(string $html, array $options, array $nodes, array $rules)
    {
        foreach ($nodes as $id => $node) {
            if (! BoxTree::validId($id) || ! is_array($node) || ! is_array($node['viewports'] ?? null)) continue;
            foreach ($node['viewports'] as $viewport => $observation) {
                if (is_array($observation)) $this->observed[(string) $id][(string) $viewport] = true;
            }
        }
        $all = $this->bindDocument($html);
        $this->runtime = RuntimeWrittenTokens::fromScripts($this->scripts($html, $options), $all);
        foreach ($rules as $rule) $this->indexRule($rule);
    }

    /** @return list<DOMElement> Every element of the document. */
    private function bindDocument(string $html): array
    {
        $document = HtmlSerialization::parseDocument($html);
        $counts = array();
        $all = iterator_to_array($document->getElementsByTagName('*'));
        foreach ($all as $element) {
            if ($element instanceof DOMElement && $element->hasAttribute(BoxTree::NODE_ATTRIBUTE)) {
                $id = $element->getAttribute(BoxTree::NODE_ATTRIBUTE);
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }
        $body = $document->getElementsByTagName('body')->item(0);
        foreach ($all as $element) {
            if (! $element instanceof DOMElement) continue;
            $id = $element->getAttribute(BoxTree::NODE_ATTRIBUTE);
            $identified = '' !== $id && 1 === ($counts[$id] ?? 0) && isset($this->observed[$id]);
            $inBody = $body instanceof DOMElement && $element !== $body && self::contains($body, $element);
            if ($identified) {
                $this->elements[$id] = $element;
                if ($inBody) $this->bodyIds[$id] = true;
            } elseif ($inBody) {
                $this->unidentified[] = $element;
            }
        }
        return array_values(array_filter($all, static fn ($element): bool => $element instanceof DOMElement));
    }

    private static function contains(DOMElement $ancestor, DOMElement $element): bool
    {
        for ($node = $element->parentNode; null !== $node; $node = $node->parentNode) {
            if ($node === $ancestor) return true;
        }
        return false;
    }

    /** @param array<string, mixed> $options @return list<string> */
    private function scripts(string $html, array $options): array
    {
        $scripts = array();
        preg_match_all('@<script\b([^>]*)>(.*?)</script\s*>@is', $html, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) $scripts[] = $match[2];
        foreach (is_array($options['runtime_projection_script_assets'] ?? null) ? $options['runtime_projection_script_assets'] : array() as $asset) {
            if (is_array($asset) && is_string($asset['content'] ?? null)) $scripts[] = $asset['content'];
        }
        return $scripts;
    }

    /** @param array{sheet: int, path: list<int>, selector: string, conditions: list<string>, unreadable: string|null, selectors: list<array{text: string, matched_as: string, state: list<string>, pseudo_element: string|null, unmatched_reason: string|null}>, matches: array<string, list<list<string>>|null>} $rule */
    private function indexRule(array $rule): void
    {
        // A nested rule's own text names elements only under its parent.
        $topLevel = count($rule['path']) === count($rule['conditions']) + 1;
        foreach ($rule['selectors'] as $position => $selector) {
            $key = self::canonical($selector['text']);
            if ('' === $key) continue;
            $refused = ! $topLevel || null !== $rule['unreadable'] || null !== $selector['unmatched_reason'];
            $viewports = array();
            foreach ($rule['matches'] as $viewport => $matches) {
                if (null === $matches) continue;
                $viewports[$viewport] = array_fill_keys($matches[$position], true);
            }
            $entry = array(
                'matched' => self::canonical($selector['matched_as']),
                'state' => $selector['state'],
                'pseudo' => $selector['pseudo_element'],
                'ids' => array(),
                'viewports' => $viewports,
                'refused' => $refused,
            );
            if (! isset($this->index[$key])) {
                $this->index[$key] = $entry;
                continue;
            }
            $known = &$this->index[$key];
            if ($known['matched'] !== $entry['matched'] || $known['state'] !== $entry['state'] || $known['pseudo'] !== $entry['pseudo']) $known['refused'] = true;
            $known['refused'] = $known['refused'] || $refused;
            foreach ($viewports as $viewport => $ids) {
                if (isset($known['viewports'][$viewport]) && $known['viewports'][$viewport] != $ids) $known['refused'] = true;
                $known['viewports'][$viewport] = $ids;
            }
            unset($known);
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, list<string>>}
     */
    private function rewrite(string $html, array $options): array
    {
        foreach (array_reverse(StyleTagScanner::scan($html)) as $style) {
            $content = $style['content'];
            $compiled = $this->compileStylesheet($content);
            if ($compiled === $content) continue;
            $contentEnd = strrpos(substr($html, 0, $style['end_offset']), '</');
            if (false === $contentEnd || substr($html, $contentEnd - strlen($content), strlen($content)) !== $content) continue;
            $html = substr_replace($html, $compiled, $contentEnd - strlen($content), strlen($content));
        }
        if (is_string($options['static_css'] ?? null)) $options['static_css'] = $this->compileStylesheet($options['static_css']);
        foreach (array('stylesheet_payloads', 'author_stylesheet_assets') as $key) {
            if (! is_array($options[$key] ?? null)) continue;
            foreach ($options[$key] as $index => $asset) {
                foreach (array('content', 'cascade_content') as $field) {
                    if (is_array($asset) && is_string($asset[$field] ?? null)) $options[$key][$index][$field] = $this->compileStylesheet($asset[$field]);
                }
            }
        }
        return array($html, $options, $this->classesByNode);
    }

    private function compileStylesheet(string $css): string
    {
        if (array() === $this->index) return $css;
        return (new CssStylesheetTransformer())->transformStyleRules($css, function (string $prelude, string $body, array $ancestors): ?string {
            foreach ($ancestors as $ancestor) {
                if (1 !== preg_match('/^@([a-z-]+)/i', $ancestor, $name) || ! in_array(strtolower($name[1]), self::TRANSPARENT_AT_RULES, true)) return null;
            }
            $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
            if (null === $selectors) return null;
            $changed = false;
            foreach ($selectors as $position => $selector) {
                $compiled = $this->compiledSelector($selector);
                if (null === $compiled) continue;
                $selectors[$position] = $compiled;
                $changed = true;
            }
            if (! $changed) return null;
            return implode(',', array_map('trim', $selectors)) . '{' . $body . '}';
        });
    }

    private function compiledSelector(string $selector): ?string
    {
        $key = self::canonical($selector);
        if (! array_key_exists($key, $this->compiled)) $this->compiled[$key] = $this->compile($key);
        $compiled = $this->compiled[$key];
        if (null === $compiled) return null;
        foreach ($this->index[$key]['ids'] as $id => $_) {
            if (! in_array($compiled['class'], $this->classesByNode[$id] ?? array(), true)) $this->classesByNode[$id][] = $compiled['class'];
        }
        if (array() === $this->index[$key]['state'] && null === $this->index[$key]['pseudo']) {
            $this->restingSelectorSources[$compiled['selector']] = $this->index[$key]['matched'];
        }
        // A relocated-class element it matched keeps the authored text.
        return $compiled['authored'] ? trim($selector) . ',' . $compiled['selector'] : $compiled['selector'];
    }

    /** @return array{class: string, selector: string, authored: bool}|null */
    private function compile(string $key): ?array
    {
        $entry = $this->index[$key] ?? null;
        if (null === $entry || $entry['refused']) return null;
        $ids = array();
        foreach ($entry['viewports'] as $matched) $ids += $matched;
        if (array() === $ids) return null;
        $relocated = false;
        foreach ($ids as $id => $_) {
            if (! isset($this->bodyIds[$id])) return null;
            if (self::relocatesClass($this->elements[$id])) {
                unset($ids[$id]);
                $relocated = true;
                continue;
            }
            // Matched at one viewport, observed unmatched at another: the
            // match depends on something a static class cannot carry.
            foreach ($entry['viewports'] as $viewport => $matched) {
                if (! isset($matched[$id]) && isset($this->observed[$id][$viewport])) return null;
            }
        }
        if (array() === $ids || $this->runtime->writesAnyOf(self::tokens($entry['matched'])) || ! self::isStructural($entry['matched'])) return null;
        if (! self::pseudoElementTrails($key, $entry['pseudo'])) return null;
        $parsed = CssSelectorMatcher::parse($entry['matched']);
        if (! ($parsed['supported'] ?? false)) return null;
        if (array() !== $this->unidentified && array() !== CssSelectorMatcher::filterMatching($this->unidentified, $parsed)) return null;
        foreach ($entry['state'] as $state) {
            if (1 !== preg_match('/^[a-z-]+$/D', $state)) return null;
        }
        $class = $this->className($entry['matched']);
        $weight = CssSelectorMatcher::specificityCounts($parsed);
        $selector = $weight['classes'] > 0 ? str_repeat('.' . $class, $weight['classes']) : ':where(.' . $class . ')';
        $selector .= str_repeat(':not(#' . $class . ')', $weight['ids']) . str_repeat(':not(' . $class . ')', $weight['types']);
        foreach ($entry['state'] as $state) $selector .= ':' . $state;
        if (null !== $entry['pseudo']) $selector .= '::' . $entry['pseudo'];
        $this->index[$key]['ids'] = $ids;
        return array('class' => $class, 'selector' => $selector, 'authored' => $relocated);
    }

    /**
     * Whether `$selector` is one arm this compilation wrote: its engine class
     * (repeated, or under `:where()`), the `:not()` weight shims naming that
     * class, and the re-appended subject state and pseudo-element. Such a
     * selector names its elements by class alone, so it keeps matching them
     * whatever structure surrounds them.
     */
    public static function isCompiledSelector(string $selector): bool
    {
        $class = preg_quote(self::CLASS_PREFIX, '/') . '[0-9a-f]+';
        if (1 !== preg_match('/^(?:\.(' . $class . ')(?:\.\1)*|:where\(\.(' . $class . ')\))(.*)$/sD', trim($selector), $match)) return false;
        $name = preg_quote('' !== $match[1] ? $match[1] : $match[2], '/');
        return 1 === preg_match('/^(?::not\(#?' . $name . '\))*(?::[a-z-]+)*(?:::?[a-z-]+)?$/D', $match[3]);
    }

    private function className(string $matched): string
    {
        for ($length = 10; ; $length += 6) {
            $class = self::CLASS_PREFIX . substr(hash('sha256', $matched), 0, $length);
            $owner = $this->classOwners[$class] ?? null;
            if (null === $owner || $owner === $matched || $length >= 64) {
                $this->classOwners[$class] = $matched;
                return $class;
            }
        }
    }

    /**
     * Whether block lowering puts the element's class on a different box, so
     * a class rule would style that box instead: an image's class goes to
     * its `core/image` figure, a table's to its `core/table` figure (where
     * table-box properties such as padding, which a collapsed-border table
     * ignores, would apply), a button's to its `core/button` wrapper, and
     * RichText strips a format tag's class onto a carrier nested inside the
     * kept tag, where relative values such as `bolder` or `0.875em` compound.
     * Such an element gets no class; the selector keeps its authored text
     * beside the compiled one, which still matches the element itself.
     */
    private static function relocatesClass(DOMElement $element): bool
    {
        $tag = strtolower($element->tagName);
        return in_array($tag, self::RELOCATED_CLASS_TAGS, true) || isset(RichTextMaterializer::FORMAT_TAG_DEFAULTS[$tag]);
    }

    /** Whether the selector ends in its stripped pseudo-element, so re-appending it restores the selector. */
    private static function pseudoElementTrails(string $canonical, ?string $pseudo): bool
    {
        if (null === $pseudo) return true;
        return 1 === preg_match('/^[a-z-]+$/D', $pseudo) && str_ends_with(strtolower($canonical), '::' . $pseudo);
    }

    /** Whether every pseudo-class the matched selector names is fixed by document structure. */
    private static function isStructural(string $selector): bool
    {
        preg_match_all('/(?<!:):(-?[A-Za-z][\w-]*)/', self::withoutStrings($selector), $pseudos);
        foreach ($pseudos[1] as $name) {
            if (! in_array(strtolower($name), self::STRUCTURAL_PSEUDO_CLASSES, true)) return false;
        }
        return ! str_contains($selector, '::');
    }

    /** @return array{classes: list<string>, attributes: list<string>} */
    private static function tokens(string $selector): array
    {
        $text = self::withoutStrings($selector);
        preg_match_all('/\.(-?[A-Za-z_][\w-]*)/', $text, $classes);
        preg_match_all('/#(-?[A-Za-z_][\w-]*)/', $text, $ids);
        preg_match_all('/\[\s*(?:[\w-]*\|)?([A-Za-z_][\w-]*)/', $text, $attributes);
        $named = array_map('strtolower', $attributes[1]);
        if (array() !== $ids[1]) $named[] = 'id';
        return array('classes' => $classes[1], 'attributes' => $named);
    }

    private static function withoutStrings(string $selector): string
    {
        return (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/s', '""', $selector);
    }

    /**
     * One spelling for a selector as an author wrote it and as the capture
     * browser serialized it: comments dropped, whitespace collapsed and
     * removed around combinators, commas and brackets, `odd`/`even` as
     * `An+B`, legacy pseudo-elements with two colons, implied `*` dropped,
     * attribute values double-quoted. Anything else must match exactly.
     */
    public static function canonical(string $selector): string
    {
        $text = trim(CssSyntaxScanner::withoutComments($selector));
        if ('' === $text) return '';
        $out = '';
        $quote = '';
        $length = strlen($text);
        for ($index = 0; $index < $length; ++$index) {
            $char = $text[$index];
            if ('\\' === $char) {
                $out .= $char . ($text[$index + 1] ?? '');
                ++$index;
                continue;
            }
            if ('' !== $quote) {
                $out .= $char;
                if ($char === $quote) $quote = '';
                continue;
            }
            if ('"' === $char || "'" === $char) {
                $quote = $char;
                $out .= $char;
                continue;
            }
            if (ctype_space($char)) {
                while ($index + 1 < $length && ctype_space($text[$index + 1])) ++$index;
                $next = $text[$index + 1] ?? '';
                $previous = substr($out, -1);
                if ('' === $previous || '' === $next || str_contains('>+~,)]=', $next) || str_contains('>+~,([=', $previous)) continue;
                $out .= ' ';
                continue;
            }
            if (str_contains('>+~,)]=', $char) && ' ' === substr($out, -1)) $out = substr($out, 0, -1);
            $out .= $char;
        }
        $out = (string) preg_replace_callback('/:(nth-(?:last-)?(?:child|of-type))\((odd|even)/i', static fn (array $match): string => ':' . strtolower($match[1]) . '(' . ('odd' === strtolower($match[2]) ? '2n+1' : '2n'), $out);
        $out = (string) preg_replace('/(?<!:):(before|after|first-line|first-letter)(?![\w-])/i', '::$1', $out);
        $out = (string) preg_replace('/(^|[\s>+~,(])\*(?=[.#\[:])/', '$1', $out);
        $out = (string) preg_replace_callback('/\[([^\]"\'=]+?)([~|^$*]?=)(?:\'([^\'"]*)\'|([^\]"\'\s]+))(\s+[iIsS])?\]/', static fn (array $match): string => '[' . $match[1] . $match[2] . '"' . ('' !== ($match[3] ?? '') ? $match[3] : ($match[4] ?? '')) . '"' . ($match[5] ?? '') . ']', $out);
        return $out;
    }
}
