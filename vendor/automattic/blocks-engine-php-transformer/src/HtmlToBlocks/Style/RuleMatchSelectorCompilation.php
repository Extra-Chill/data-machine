<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssElementCandidateIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;
use DOMElement;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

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
 * `@container` only; it is not a bare type selector Global Styles states as
 * an element default (`h1`, `a`, `main`; see ELEMENT_DEFAULT_SELECTORS); it
 * has no `unmatched_reason`; every rule listing it
 * agrees on its matches; it matched at least one element and only uniquely
 * identified `<body>` descendants; it did not match every one of those
 * descendants (a whole-body reset such as `.root *` must also reach the
 * wrappers WordPress adds, which the capture never saw); no element it
 * matched at one viewport is observed unmatched at another; its matched
 * selector depends on no class or attribute the page's scripts or the
 * capture's replay state write and on no state beyond document structure; it
 * is not the attribute-tested start of a rule such a written class completes
 * (`[data-reveal]` beside `[data-reveal].shown`); and no element the table
 * cannot name matches it.
 *
 * An element whose block carries its class on another box (images, buttons,
 * RichText format tags) never receives the class. A selector that also
 * matched one keeps its authored text beside the compiled class, so the
 * element keeps its authored styling while every other element receives the
 * same class it does on any route where the selector matched no such element.
 * An element's classes therefore never depend on what else the route holds;
 * chrome repeated across routes lowers identically on each.
 *
 * Navigation box-generation rules that need the source structure are left
 * for the navigation projector rather than flattened to match classes.
 * Without a table the inputs are returned unchanged.
 */
final class RuleMatchSelectorCompilation
{
    public const CLASS_PREFIX = BoxTree::RULE_MATCH_CLASS_PREFIX;

    /** At-rules whose content keeps a selector's meaning. `@scope` does not. */
    private const TRANSPARENT_AT_RULES = array('media', 'supports', 'layer', 'container');

    /**
     * Elements whose lowered block carries their class on a wrapper: an image
     * or table block on its figure, a button block on its `wp-block-button`
     * wrapper. A details block has no class on its summary, only on a span
     * inside it. The capture sees a disclosure closed, so rules for its open
     * state match nothing and stay on the summary; the resting rules they
     * override have to stay there too.
     */
    private const RELOCATED_CLASS_TAGS = array('img', 'svg', 'picture', 'button', 'table', 'summary');

    /**
     * Bare type selectors Global Styles states as element defaults
     * (ThemeJsonProjection::target(): `main` as the layout, links and
     * heading levels). Theme.json projection reads them from author CSS, and
     * the editor canvas renders the projected default. Compiled to a class,
     * the rule styles the front end only: theme.json falls back to
     * `inherit`, which the editor canvas then shows.
     */
    private const ELEMENT_DEFAULT_SELECTORS = array('main', 'a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6');

    /** Pseudo-classes whose truth is fixed by the captured document's structure. */
    private const STRUCTURAL_PSEUDO_CLASSES = array(
        'is', 'where', 'not', 'has', 'root', 'empty', 'first-child', 'last-child', 'only-child',
        'first-of-type', 'last-of-type', 'only-of-type', 'nth-child', 'nth-last-child',
        'nth-of-type', 'nth-last-of-type', 'lang', 'dir',
    );

    /** @var array<string, array{matched: string, state: list<string>, pseudo: string|null, ids: array<string, true>, viewports: array<string, array<string, true>>, refused: bool}> */
    private array $index = array();

    /** @var array<string, array{class: string, selector: string, authored: bool, class_only: bool, positional: bool}|null> Compiled selector per canonical source selector, or null to keep it. */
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
    private ?CssElementCandidateIndex $unidentifiedCandidates = null;

    /** @var array<string, array<string, true>> Viewports at which each node was observed. */
    private array $observed = array();

    private RuntimeWrittenTokens $runtime;

    /** @var array<string, true> Matched selectors that another rule repeats with a runtime-written class added. */
    private array $runtimeStarts = array();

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
        foreach ($this->index as $entry) {
            $start = preg_replace_callback('/\.(-?[A-Za-z_][\w-]*)/', fn (array $class): string => $this->runtime->writesAnyOf(array('classes' => array($class[1]), 'attributes' => array())) ? '' : $class[0], $entry['matched']) ?? $entry['matched'];
            if ($start !== $entry['matched']) $this->runtimeStarts[$start] = true;
        }
    }

    /** @return list<DOMElement> Every element of the document. */
    private function bindDocument(string $html): array
    {
        $document = HtmlSerialization::parseDocument($html);
        $counts = array();
        $all = iterator_to_array($document->getElementsByTagName('*'));
        foreach ($all as $element) {
            if ($element instanceof DOMElement && $element->hasAttribute(BoxTree::NODE_ATTRIBUTE)) {
                $id = BoxTree::pageNodeId($element->getAttribute(BoxTree::NODE_ATTRIBUTE));
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }
        $body = $document->getElementsByTagName('body')->item(0);
        foreach ($all as $element) {
            if (! $element instanceof DOMElement) continue;
            $id = BoxTree::pageNodeId($element->getAttribute(BoxTree::NODE_ATTRIBUTE));
            $identified = '' !== $id && 1 === ($counts[$id] ?? 0) && isset($this->observed[$id]);
            $inBody = $body instanceof DOMElement && $element !== $body && self::contains($body, $element);
            if ($identified) {
                $this->elements[$id] = $element;
                if ($inBody) $this->bodyIds[$id] = true;
            } elseif ($inBody && ! self::isInInlinedFrame($element)) {
                $this->unidentified[] = $element;
            }
        }
        return array_values(array_filter($all, static fn ($element): bool => $element instanceof DOMElement));
    }

    /** An inlined frame's document brings its own styles: in the source no rule of the page reached it. */
    private static function isInInlinedFrame(DOMElement $element): bool
    {
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if (in_array(CaptureEvidence::INLINED_FRAME_ROOT_CLASS, SourceDom::classNames($node), true)) return true;
        }
        return false;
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
            $declarations = SourceDeclarations::verbatim($body);
            foreach ($selectors as $position => $selector) {
                if ($this->needsNavigationStructure($selector, $declarations, array() !== $ancestors)) continue;
                $compiled = $this->compiledSelector($selector);
                if (null === $compiled) continue;
                $selectors[$position] = $compiled;
                $changed = true;
            }
            if (! $changed) return null;
            return implode(',', array_map('trim', $selectors)) . '{' . $body . '}';
        });
    }

    /**
     * Navigation lowering needs the authored selector for box generation. A
     * match class may ride the content anchor instead of the item, or be
     * copied from the host to Core's generated list. Neither is necessarily
     * the box the author hid. Keep both hide and show rules in the same
     * projection (including their specificity and media/overlay conditions).
     * Host layout likewise needs the source structure for container repairs.
     *
     * @param array<string, string> $declarations
     */
    private function needsNavigationStructure(string $selector, array $declarations, bool $conditional): bool
    {
        if (!isset($declarations['display']) && !isset($declarations['visibility'])) return false;
        $changesVisibility = $conditional || isset($declarations['visibility']) || 'none' === CssValueInspector::declared($declarations, 'display');
        $entry = $this->index[self::canonical($selector)] ?? null;
        if (null === $entry || null !== $entry['pseudo']) return false;
        foreach ($entry['viewports'] as $ids) {
            foreach ($ids as $id => $_) {
                $element = $this->elements[$id] ?? null;
                if (!$element instanceof DOMElement) continue;
                $listBox = in_array(strtolower($element->tagName), array('ul', 'ol', 'li'), true);
                for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
                    if (!$changesVisibility && !$listBox && $node !== $element) break;
                    if (MenuVocabulary::isMenuLandmark($node) || MenuVocabulary::isDirectNavigationHost($node)
                        || (in_array(strtolower($node->tagName), array('ul', 'ol'), true) && SourceDom::hasSourceNavigationSignal($node))) {
                        // A landmark carrying only chrome has no link layout for
                        // Core to project. Keep compiling its ordinary display rule.
                        if ($changesVisibility || $listBox || 0 < $node->getElementsByTagName('a')->length) return true;
                    }
                }
            }
        }
        return false;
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
        if (! $compiled['authored']) return $compiled['selector'];
        // A relocated-class element it matched keeps the authored text. When
        // that text is one class-only compound (`.mx-auto`, `.btn.primary`),
        // it already names every element the compiled class went to, at the
        // same weight and in the same place in the cascade: the engine class
        // only lands beside the classes the compound tests. The compiled arm
        // would repeat every guarded projection of the authored arm, so the
        // rule keeps its text alone. The class still lands on the elements,
        // so shared chrome carries the same classes on every route.
        //
        // The same holds for a selector whose subject tests position alone
        // (`.stack > :not([hidden]) ~ :not([hidden])`): it matches whatever
        // block stands in the element's place. Where a link lowers to a
        // paragraph around its anchor, that is the paragraph, and the class
        // on the anchor would state the same margin a second time.
        if ($compiled['class_only'] || $compiled['positional']) return trim($selector);
        return trim($selector) . ',' . $compiled['selector'];
    }

    /** @return array{class: string, selector: string, authored: bool, class_only: bool, positional: bool}|null */
    private function compile(string $key): ?array
    {
        $entry = $this->index[$key] ?? null;
        if (null === $entry || $entry['refused'] || in_array(strtolower($entry['matched']), self::ELEMENT_DEFAULT_SELECTORS, true)) return null;
        $ids = array();
        foreach ($entry['viewports'] as $matched) $ids += $matched;
        if (array() === $ids) return null;
        // A selector that matched the whole body is a rule about every
        // element, including the wrappers WordPress adds around these.
        if (array() === array_diff_key($this->bodyIds, $ids)) return null;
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
        // The rule a runtime class completes keeps its text, and an authored
        // attribute is not on the block in the editor. Compiled, this start
        // (`[data-reveal]{opacity:0}`) would hold there without its end.
        if (isset($this->runtimeStarts[$entry['matched']]) && array() !== self::tokens($entry['matched'])['attributes']) return null;
        if (! self::pseudoElementTrails($key, $entry['pseudo'])) return null;
        $parsed = CssSelectorMatcher::parse($entry['matched']);
        if (! ($parsed['supported'] ?? false)) return null;
        if (array() !== $this->unidentified) {
            $candidates = $this->unidentifiedCandidates ??= new CssElementCandidateIndex($this->unidentified);
            if (array() !== $candidates->matching($parsed)) return null;
        }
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
        return array('class' => $class, 'selector' => $selector, 'authored' => $relocated, 'class_only' => self::isClassOnlyCompound($parsed), 'positional' => self::hasPositionalSubject($parsed));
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
        return null !== self::compiledClassName($selector);
    }

    public static function compiledClassName(string $selector): ?string
    {
        $class = preg_quote(self::CLASS_PREFIX, '/') . '[0-9a-f]+';
        if (1 !== preg_match('/^(?:\.(' . $class . ')(?:\.\1)*|:where\(\.(' . $class . ')\))(.*)$/sD', trim($selector), $match)) return null;
        $class = '' !== $match[1] ? $match[1] : $match[2];
        $name = preg_quote($class, '/');
        return 1 === preg_match('/^(?::not\(#?' . $name . '\))*(?::[a-z-]+)*(?:::?[a-z-]+)?$/D', $match[3]) ? $class : null;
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
     * ignores, would apply), a button's to its `core/button` wrapper, a
     * summary's to a span inside core/details' own summary, and
     * RichText strips a format tag's class onto a carrier nested inside the
     * kept tag, where relative values such as `bolder` or `0.875em` compound.
     * core/post-terms also replaces the captured footer label wrapper and
     * its term links, so neither can carry a compiled class.
     * Such an element gets no class; the selector keeps its authored text
     * beside the compiled one, which still matches the element itself.
     */
    private static function relocatesClass(DOMElement $element): bool
    {
        $tag = strtolower($element->tagName);
        return in_array($tag, self::RELOCATED_CLASS_TAGS, true)
            || isset(RichTextMaterializer::FORMAT_TAG_DEFAULTS[$tag])
            || ('a' === $tag && in_array('tag', preg_split('/\s+/', strtolower($element->getAttribute('rel'))) ?: array(), true))
            || in_array('post-labels', preg_split('/\s+/', $element->getAttribute('class')) ?: array(), true);
    }

    /**
     * Whether a parsed selector is one compound that tests nothing but class
     * tokens (`.a`, `.a.b`): no type, universal, id, attribute, negation or
     * structural pseudo-class, and no combinator.
     *
     * @param array<string, mixed> $parsed
     */
    private static function isClassOnlyCompound(array $parsed): bool
    {
        if (1 !== count($parsed['compounds'] ?? array())) return false;
        $compound = $parsed['compounds'][0];
        if (array() === ($compound['classes'] ?? array())) return false;
        foreach ($compound as $key => $value) {
            if ('classes' === $key || 'zero_specificity' === $key) continue;
            if (null !== $value && false !== $value && array() !== $value && 0 !== $value) return false;
        }
        return true;
    }

    /**
     * Whether a parsed selector finds its subject only by where it stands: a
     * combinator leads to a compound that names no type, class, id or
     * attribute the element must have (`.a > *`, `.a > :not([hidden])`).
     *
     * @param array<string, mixed> $parsed
     */
    private static function hasPositionalSubject(array $parsed): bool
    {
        $compounds = $parsed['compounds'] ?? array();
        if (count($compounds) < 2) return false;
        $subject = $compounds[count($compounds) - 1];
        if (null !== ($subject['type'] ?? null)) return false;
        // `any` holds `:is()` and `:where()` branches, which can name one.
        foreach (array('classes', 'ids', 'attributes', 'any') as $key) {
            if (array() !== ($subject[$key] ?? array())) return false;
        }
        return true;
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
        return CssRuleTreeCache::memo('journal-selector-canonical', $selector, static fn (): array => array(self::canonicalUncached($selector)))[0];
    }

    private static function canonicalUncached(string $selector): string
    {
        $text = trim(CssSyntaxScanner::withoutComments($selector));
        if ('' === $text) return '';
        $out = '';
        $quote = '';
        $length = strlen($text);
        for ($index = 0; $index < $length; ++$index) {
            // Bytes no rule below reads are copied as one run.
            $run = strcspn($text, '' === $quote ? "\\\"' \t\n\r\f\v>+~,)]=" : '\\' . $quote, $index);
            if ($run > 0) {
                $out .= substr($text, $index, $run);
                $index += $run;
                if ($index >= $length) break;
            }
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
