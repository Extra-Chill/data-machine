<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use DOMDocument;
use DOMElement;

/**
 * What a folding wrapper's identity is read by, for
 * {@see WrapperDecision::restatedWrapperFold()} (#7505).
 *
 * A wrapper folds into its only child by restating what something reads
 * (its classes, a referenced id, a consumed `data-*` attribute, `dir`) on
 * that child. What nothing reads is inert: it is dropped with the wrapper.
 * This class answers, per attribute and per id, which of the two it is, and
 * whether the child block can take what moves.
 */
final class RestatedWrapperIdentity
{
    /** An attribute nothing reads: it is dropped with the wrapper. */
    public const DROP = 'drop';
    /** An attribute something reads, restated on the child. */
    public const MOVE = 'move';
    /**
     * An attribute only author CSS reads: the child takes an engine-owned
     * class in its place, and each rule reading the attribute through the
     * wrapper gains the arm naming that class ({@see RestatedWrapperFold}).
     */
    public const PROJECT = 'project';
    /** An attribute the fold cannot restate: the wrapper is kept. */
    public const KEEP = 'keep';

    /**
     * Core blocks whose saved markup {@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory}
     * rebuilds from attributes, so a class and anchor added to the child's
     * attributes reach its saved root.
     */
    private const REBUILDABLE_CHILD_BLOCKS = array(
        'core/group', 'core/paragraph', 'core/heading', 'core/image', 'core/buttons', 'core/list', 'core/quote',
        'core/columns', 'core/separator', 'core/table', 'core/details', 'core/code', 'core/preformatted',
        'core/gallery', 'core/media-text', 'core/cover', 'core/pullquote', 'core/video', 'core/audio', 'core/file',
    );

    /** Attributes whose value names other elements' ids (IDREF or IDREFS). */
    private const IDREF_ATTRIBUTES = array(
        'for', 'form', 'list', 'headers', 'popovertarget', 'commandfor', 'anchor', 'itemref', 'contextmenu',
        'aria-activedescendant', 'aria-controls', 'aria-describedby', 'aria-details', 'aria-errormessage',
        'aria-flowto', 'aria-labelledby', 'aria-owns',
    );

    /** @var \WeakMap<DOMDocument, array{tokens: array<string, string>, urls: array<string, string>}>|null */
    private ?\WeakMap $documentReferences = null;

    private ?Runtime $runtime = null;

    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly RuntimeIslandAnalyzer $runtimeIslands
    ) {
    }

    /** Whether the child block saves a restated class (and, with `$anchor`, an anchor) on its root. */
    public function childBlockTakesIdentity(string $blockName, bool $anchor): bool
    {
        if (! in_array($blockName, self::REBUILDABLE_CHILD_BLOCKS, true)) return false;
        $this->runtime ??= new Runtime();
        $supports = $this->runtime->blockMetadata($blockName)['supports'] ?? null;
        if (! is_array($supports)) return false;
        // `className: false` only drops the generated block class; `customClassName` governs ours.
        if (false === ($supports['customClassName'] ?? true)) return false;
        return ! $anchor || true === ($supports['anchor'] ?? false);
    }

    /**
     * What the fold does with one of the wrapper's authored attributes other
     * than `class` and `id`, as `[disposition, detail]`. A `data-*` attribute
     * no emitted selector, runtime selector or page script reads is inert;
     * one only author CSS reads is projected to an engine-owned class, so it
     * does not matter whether the child already carries the attribute; one
     * the wrapper's block would carry to its saved root moves; any other
     * read keeps the wrapper. `dir` moves. Anything else keeps the wrapper.
     * An inline style that only sets custom properties is dropped only when
     * `$childTakesClass`: its values reach the child on the presentation
     * carrier the child takes with the wrapper's classes.
     *
     * @return array{0: string, 1: string}
     */
    public function attributeUse(DOMElement $wrapper, string $name, bool $childTakesClass = true): array
    {
        $name = strtolower($name);
        if ('dir' === $name) return array(self::MOVE, $name);
        // A viewport entrance plays on the box the runtime observes, which the
        // geometry proof showed the child shares; the state attributes it sets
        // go with it, so what reads them reads the child that now takes them.
        if (CaptureEvidence::VIEWPORT_ENTRANCE === $name) return array(self::MOVE, $name);
        if (array_key_exists($name, BlockMaterializer::viewportEntranceStateAttributes($wrapper))) return array(self::MOVE, $name);
        if ('style' === $name && ($this->inlineStyleIsInherited($wrapper) || $this->inlineStyleMovesWithEntrance($wrapper) || ($childTakesClass && $this->inlineStyleMovesToChild($wrapper)))) return array(self::DROP, $name);
        if (! str_starts_with($name, 'data-') || str_starts_with($name, 'data-blocks-engine-') || str_starts_with($name, 'data-wp-')) {
            return array(self::KEEP, $name);
        }
        $readers = $this->dataAttributeReaders($name, SourceDom::attr($wrapper, $name));
        if (array() === $readers) return array(self::DROP, $name);
        if (array('css') === $readers) return array(self::PROJECT, $name);
        if (array_key_exists($name, $this->runtimeIslands->runtimeAttributesCarriedBy($wrapper, 'core/group'))) return array(self::MOVE, $name);
        return array(self::KEEP, $name . ':' . implode('+', $readers));
    }

    /**
     * Whether the wrapper's inline style only restates custom properties its
     * nearest ancestor stating each one inline already set to the same text,
     * so each resolves to what the wrapper would inherit without it. Nothing
     * between that ancestor and the wrapper (the wrapper included) may set
     * the property or a custom property its value reads, inline or through
     * any author rule that can match, and the property must not be
     * registered: a registered property may not inherit.
     */
    private function inlineStyleIsInherited(DOMElement $wrapper): bool
    {
        $declarations = self::declarations($wrapper);
        if (null === $declarations || array() === $declarations) return false;
        $css = $this->session->authorStyleAnalysis()->combinedCss();
        foreach ($declarations as $property => $value) {
            $property = (string) $property;
            if (! str_starts_with($property, '--')) return false;
            if (1 === preg_match('/@property\s+' . preg_quote($property, '/') . '(?![\w-])/', $css)) return false;
            preg_match_all('/var\(\s*(--[\w-]+)/', $value, $matches);
            $read = array_values(array_unique($matches[1]));
            foreach ($read as $name) {
                if (isset($declarations[$name])) return false;
            }
            $between = array($wrapper);
            $source = null;
            for ($node = $wrapper->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
                $inline = self::declarations($node);
                if (null === $inline) return false;
                if (isset($inline[$property])) {
                    // Only an important rule beats the ancestor's inline value.
                    if ($this->authorRuleSets($node, array($property), true)) return false;
                    $source = $inline[$property];
                    break;
                }
                foreach ($read as $name) {
                    if (isset($inline[$name])) return false;
                }
                $between[] = $node;
            }
            if ($source !== $value) return false;
            foreach ($between as $node) {
                if ($this->authorRuleSets($node, array_merge(array($property), $read))) return false;
            }
        }
        return true;
    }

    /**
     * Whether the wrapper's inline style only sets custom properties its
     * captured viewport entrance reads (#6107), the capture listing them as
     * the entrance's `customProperties`. The wrapper's presentation carries
     * its inline declarations onto the folded child with its classes, and
     * the entrance moves there too ({@see self::attributeUse()}): every
     * element that inherited them from the wrapper inherits them from the
     * child instead, as long as none of them, the child included, sets one
     * itself, and none is registered (a registered property may not inherit).
     */
    private function inlineStyleMovesWithEntrance(DOMElement $wrapper): bool
    {
        if (! $wrapper->hasAttribute(CaptureEvidence::VIEWPORT_ENTRANCE)) return false;
        $entrance = json_decode($wrapper->getAttribute(CaptureEvidence::VIEWPORT_ENTRANCE), true);
        if (! is_array($entrance) || ! is_array($entrance['customProperties'] ?? null)) return false;
        $declarations = self::declarations($wrapper);
        if (null === $declarations || array() === $declarations) return false;
        $properties = array_map('strval', array_keys($declarations));
        $css = $this->session->authorStyleAnalysis()->combinedCss();
        foreach ($properties as $property) {
            if (! str_starts_with($property, '--') || ! in_array($property, $entrance['customProperties'], true)) return false;
            if (1 === preg_match('/@property\s+' . preg_quote($property, '/') . '(?![\w-])/', $css)) return false;
        }
        foreach ($wrapper->getElementsByTagName('*') as $descendant) {
            if (! $descendant instanceof DOMElement) continue;
            $inline = self::declarations($descendant);
            if (null === $inline || array() !== array_intersect_key($inline, $declarations)) return false;
            if ($this->authorRuleSets($descendant, $properties)) return false;
        }
        return true;
    }

    /**
     * Whether the wrapper's inline style only sets custom properties that
     * move onto the folded child unchanged. The wrapper's presentation
     * carries its inline declarations onto the child with its classes, and
     * custom properties inherit: every element that inherited them from the
     * wrapper inherits them from the child instead, with the same values.
     * Nothing inside the wrapper, the child included, may set a custom
     * property one of their values reads (the value would resolve against
     * that instead), nor set one of them to other text or through an author
     * rule (the wrapper's value would compete with it on the child); text
     * identical to the wrapper's resolves alike wherever it lands. A
     * registered property may not inherit. A per-device inline style the
     * capture replays on the wrapper would have no element to replay on, so
     * a wrapper carrying one is not proven; one replayed inside is read like
     * an inline style.
     */
    private function inlineStyleMovesToChild(DOMElement $wrapper): bool
    {
        if ($wrapper->hasAttribute(CaptureEvidence::DEVICE_INLINE)) return false;
        $declarations = self::declarations($wrapper);
        if (null === $declarations || array() === $declarations) return false;
        $css = $this->session->authorStyleAnalysis()->combinedCss();
        $read = array();
        foreach ($declarations as $property => $value) {
            $property = (string) $property;
            if (! str_starts_with($property, '--')) return false;
            if (1 === preg_match('/@property\s+' . preg_quote($property, '/') . '(?![\w-])/', $css)) return false;
            preg_match_all('/var\(\s*(--[\w-]+)/', $value, $matches);
            foreach ($matches[1] as $name) {
                if (! isset($declarations[$name])) $read[$name] = true;
            }
        }
        $guarded = array_merge(array_map('strval', array_keys($declarations)), array_keys($read));
        $restates = static function (?array $inline) use ($declarations, $read): bool {
            if (null === $inline) return false;
            foreach ($inline as $name => $value) {
                if (isset($read[$name]) || (isset($declarations[$name]) && $declarations[$name] !== $value)) return false;
            }
            return true;
        };
        foreach ($wrapper->getElementsByTagName('*') as $descendant) {
            if (! $descendant instanceof DOMElement) continue;
            if (! $restates(self::declarations($descendant))) return false;
            if ($descendant->hasAttribute(CaptureEvidence::DEVICE_INLINE)) {
                $variants = json_decode($descendant->getAttribute(CaptureEvidence::DEVICE_INLINE), true);
                if (! is_array($variants)) return false;
                foreach ($variants as $variant) {
                    if (! is_string($variant) || ! $restates(self::styleDeclarations($variant))) return false;
                }
            }
            if ($this->authorRuleSets($descendant, $guarded)) return false;
        }
        return true;
    }

    /**
     * An element's inline declarations by name, the last one winning; null
     * when one is `!important` or repeats a name, which a map cannot tell.
     *
     * @return array<string, string>|null
     */
    private static function declarations(DOMElement $element): ?array
    {
        return self::styleDeclarations(SourceDom::attr($element, 'style'));
    }

    /**
     * The declarations of a style attribute value, as {@see self::declarations()}.
     *
     * @return array<string, string>|null
     */
    private static function styleDeclarations(string $style): ?array
    {
        $declarations = array();
        foreach (CssRuleAnalyzer::declarationList($style) as ['name' => $name, 'value' => $value]) {
            if (isset($declarations[$name]) || CssValueInspector::isImportant($value)) return null;
            $declarations[$name] = trim((string) preg_replace('/\s+/', ' ', $value));
        }
        return $declarations;
    }

    /**
     * Whether an author rule that can match `$element`, in any state or
     * media condition, declares one of `$properties` (`!important`, when
     * `$important`).
     *
     * @param list<string> $properties
     */
    private function authorRuleSets(DOMElement $element, array $properties, bool $important = false): bool
    {
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        foreach ($this->session->authorStyleRuleCandidates($element, $cache) as $rule) {
            $declared = false;
            foreach ($properties as $property) {
                if (isset($rule['declarations'][$property]) && (! $important || CssValueInspector::isImportant((string) $rule['declarations'][$property]))) $declared = true;
            }
            if (! $declared) continue;
            $match = $cache->matches($element, (string) $rule['selector'], $rule['parsed'], true);
            if (! $match['supported'] || $match['matches']) return true;
        }
        return false;
    }

    /**
     * What reads `#$id` or the id of `$element`, if anything: an author or
     * runtime selector, a fragment link or `url(#…)` reference, an IDREF
     * attribute, or page script text. Null when the id is unreferenced.
     */
    public function idReference(DOMElement $element, string $id): ?string
    {
        $id = trim($id);
        if ('' === $id) return null;
        $pattern = '/#' . preg_quote(self::cssEscaped($id), '/') . '(?![\w\-\x80-\xff\\\\])/u';
        if (1 === preg_match($pattern, $this->session->authorStyleAnalysis()->combinedCss())) return 'css';
        if (1 === preg_match('/#' . preg_quote($id, '/') . '(?![\w\-\x80-\xff])/u', $this->session->authorStyleAnalysis()->combinedCss())) return 'css';
        foreach ($this->runtimeSelectors() as $selector) {
            if (str_contains($selector, '#' . $id) || 1 === preg_match('/\[\s*id\b/i', $selector)) return 'runtime_selector';
        }
        $document = $element->ownerDocument;
        if ($document instanceof DOMDocument) {
            $references = $this->documentReferences($document);
            if (isset($references['urls'][$id])) return $references['urls'][$id];
            if (isset($references['tokens'][$id])) return $references['tokens'][$id];
        }
        $script = $this->session->boxTreeWrapperEvidence()->sourceScriptText();
        if ('' !== $script && str_contains($script, $id)) return 'script';
        return null;
    }

    /** @return list<string> What reads a `data-*` attribute carrying `$value`, of `css`, `runtime_selector` and `script`; empty when nothing does. */
    private function dataAttributeReaders(string $name, string $value): array
    {
        $readers = array();
        $pattern = '/\[\s*' . preg_quote($name, '/') . '\s*[\]~|^$*=]/i';
        if (self::cssReadsAttribute($this->session->authorStyleAnalysis()->combinedCss(), $name, $value)) $readers[] = 'css';
        foreach ($this->runtimeSelectors() as $selector) {
            if (1 !== preg_match($pattern, $selector)) continue;
            $readers[] = 'runtime_selector';
            break;
        }
        $script = $this->session->boxTreeWrapperEvidence()->sourceScriptText();
        $key = (string) preg_replace_callback('/-([a-z])/', static fn (array $match): string => strtoupper($match[1]), substr($name, 5));
        if ('' !== $script && (false !== stripos($script, $name) || ('' !== $key && str_contains($script, $key)))) $readers[] = 'script';
        return $readers;
    }

    /**
     * Whether an attribute selector in `$css` can match `$name` carrying
     * `$value`. A selector that compares the attribute with a value it does
     * not have never reads it here; a bare presence test, or one this
     * reading cannot parse, does.
     */
    private static function cssReadsAttribute(string $css, string $name, string $value): bool
    {
        $quoted = preg_quote($name, '/');
        $all = preg_match_all('/\[\s*' . $quoted . '\s*[\]~|^$*=]/i', $css);
        if (0 === $all) return false;
        $comparisons = preg_match_all('/\[\s*' . $quoted . '\s*([~|^$*]?)=\s*(?:"([^"\\\\]*)"|\'([^\'\\\\]*)\'|([\w-]+))\s*([is]?)\s*\]/i', $css, $matches, PREG_SET_ORDER);
        if ($comparisons !== $all) return true;
        foreach ($matches as $match) {
            $expected = ($match[2] ?? '') . ($match[3] ?? '') . ($match[4] ?? '');
            $actual = $value;
            if ('i' === strtolower($match[5] ?? '')) {
                $expected = strtolower($expected);
                $actual = strtolower($actual);
            }
            $matched = match ($match[1]) {
                '' => $actual === $expected,
                '~' => '' !== $expected && in_array($expected, preg_split('/[ \t\n\f\r]+/', $actual) ?: array(), true),
                '|' => $actual === $expected || str_starts_with($actual, $expected . '-'),
                '^' => '' !== $expected && str_starts_with($actual, $expected),
                '$' => '' !== $expected && str_ends_with($actual, $expected),
                default => '' !== $expected && str_contains($actual, $expected),
            };
            if ($matched) return true;
        }
        return false;
    }

    /** @return list<string> */
    private function runtimeSelectors(): array
    {
        $state = $this->session->runtimeSelectorState();
        return array_map('strval', array_merge(array_keys($state->domSelectors()), array_keys($state->canvasSelectors()), array_keys($state->behavioralSelectors())));
    }

    /**
     * Ids other attributes of the document reference: IDREF values, and
     * fragment (`#id`) or `url(#id)` references in any attribute.
     *
     * @return array{tokens: array<string, string>, urls: array<string, string>}
     */
    private function documentReferences(DOMDocument $document): array
    {
        $this->documentReferences ??= new \WeakMap();
        if (isset($this->documentReferences[$document])) return $this->documentReferences[$document];
        $tokens = array();
        $urls = array();
        foreach ($document->getElementsByTagName('*') as $node) {
            foreach ($node->attributes ?? array() as $attribute) {
                $name = strtolower($attribute->nodeName);
                $value = (string) $attribute->nodeValue;
                if ('id' === $name || '' === $value) continue;
                if (in_array($name, self::IDREF_ATTRIBUTES, true)) {
                    foreach (preg_split('/\s+/', trim($value)) ?: array() as $token) {
                        if ('' !== $token) $tokens[$token] ??= $name;
                    }
                }
                if (str_contains($value, '#') && preg_match_all('/#([^\s#"\'()<>,;]+)/u', $value, $matches)) {
                    foreach ($matches[1] as $fragment) $urls[rawurldecode($fragment)] ??= $name;
                }
            }
        }
        return $this->documentReferences[$document] = array('tokens' => $tokens, 'urls' => $urls);
    }

    private static function cssEscaped(string $id): string
    {
        $escaped = (string) preg_replace('/([^\w\-\x80-\xff])/u', '\\\\$1', $id);
        return 1 === preg_match('/^\d/', $escaped) ? '\\3' . $escaped[0] . ' ' . substr($escaped, 1) : $escaped;
    }
}
