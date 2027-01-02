<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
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
        'core/tabs',
    );

    /** What a `form` states about itself and about sending it. */
    private const FORM_ATTRIBUTES = array('accept-charset', 'action', 'aria-label', 'aria-labelledby', 'autocomplete', 'enctype', 'method', 'name', 'novalidate', 'rel', 'role', 'target', 'data-blocks-engine-runtime-form-owner');

    /** What an `<a>` states about its destination; its content's own link carries what applies there. */
    private const LINK_ATTRIBUTES = array('href', 'target', 'rel', 'download');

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
     * carrier the child takes with the wrapper's classes. With
     * `$linkRestated` the wrapper's content already carries its link, so the
     * attributes naming the destination are dropped.
     *
     * @return array{0: string, 1: string}
     */
    public function attributeUse(DOMElement $wrapper, string $name, bool $childTakesClass = true, bool $linkRestated = false): array
    {
        $name = strtolower($name);
        if ($linkRestated && in_array($name, self::LINK_ATTRIBUTES, true)) return array(self::DROP, $name);
        if ('dir' === $name) return array(self::MOVE, $name);
        if ('tabindex' === $name && $this->isUnsavedFocusTarget($wrapper)) return array(self::DROP, $name);
        // A viewport entrance plays on the box the runtime observes, which the
        // geometry proof showed the child shares; the state attributes it sets
        // go with it, so what reads them reads the child that now takes them.
        if (CaptureEvidence::VIEWPORT_ENTRANCE === $name) return array(self::MOVE, $name);
        // The original id a hash link names, when the element's own id was
        // renamed per device document: the box that takes the wrapper's place
        // is where the link lands.
        if (CaptureEvidence::RESPONSIVE_FRAGMENT === $name) return array(self::MOVE, $name);
        // The devices the wrapper is shown on: the child is all it shows.
        if (in_array($name, array(CaptureEvidence::DEVICE_ONLY, CaptureEvidence::DEVICE_HIDE), true)) return array(self::MOVE, $name);
        if (array_key_exists($name, BlockMaterializer::viewportEntranceStateAttributes($wrapper))) return array(self::MOVE, $name);
        if ('style' === $name && ($this->inlineStyleIsInherited($wrapper) || $this->inlineStyleMovesWithEntrance($wrapper) || ($childTakesClass && $this->inlineStyleMovesToChild($wrapper)))) return array(self::DROP, $name);
        if ('style' === $name && $this->inlineDisplayIsInitial($wrapper)) return array(self::DROP, $name);
        // An empty style, left when nothing it stated applies, states nothing.
        if ('style' === $name && '' === trim($wrapper->getAttribute('style')) && array() === $this->attributeSelectorReaders('style', '')) return array(self::DROP, $name);
        // An ordinary inline style goes where the wrapper's classes go; the
        // fold's declaration proof reads it as the wrapper's strongest rule.
        if ('style' === $name && $childTakesClass && null !== self::provableInlineDeclarations($wrapper)) return array(self::DROP, $name);
        if ('lang' === $name && $this->languageIsInherited($wrapper)) return array(self::DROP, $name);
        if (in_array($name, array('role', 'aria-labelledby'), true) && $this->isUnsavedListOrPanelSemantics($wrapper, $name)) return array(self::DROP, $name);
        if (in_array($name, self::FORM_ATTRIBUTES, true) && $this->isUnsavedFormAttribute($wrapper, $name)) return array(self::DROP, $name);
        if ('name' === $name && $this->isUnsavedName($wrapper)) return array(self::DROP, $name);
        // Names a RichText run this wrapper would have been. Folded or kept as
        // a group, a wrapper around a block is none.
        if ('data-blocks-engine-richtext-marker' === $name) return array(self::DROP, $name);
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
     * Whether the wrapper is only focusable by script (`tabindex="-1"`), and
     * its group block would not save that: keeping the wrapper keeps nothing.
     */
    public function isUnsavedFocusTarget(DOMElement $wrapper): bool
    {
        return '-1' === trim($wrapper->getAttribute('tabindex'))
            && ! array_key_exists('tabindex', $this->runtimeIslands->runtimeAttributesCarriedBy($wrapper, 'core/group'));
    }

    /**
     * Whether `$name` is the list-item or tab-panel role of the wrapper, or
     * the name of such a panel, and its group block never saves it: core/group
     * has no role, so keeping the wrapper keeps the box, not the semantics. A
     * selector or a runtime reading the attribute keeps the wrapper.
     */
    private function isUnsavedListOrPanelSemantics(DOMElement $wrapper, string $name): bool
    {
        $role = strtolower(trim($wrapper->getAttribute('role')));
        if (! in_array($role, 'role' === $name ? array('listitem', 'tabpanel') : array('tabpanel'), true)) return false;
        return array() === $this->attributeSelectorReaders($name, $wrapper->getAttribute($name))
            && ! array_key_exists($name, $this->runtimeIslands->runtimeAttributesCarriedBy($wrapper, 'core/group'));
    }

    /**
     * Whether the wrapper is a form and nothing reads the attribute from its
     * group, which never saves it: what a form is called, where and how it is
     * sent, the provider of the form reads from the source form.
     */
    private function isUnsavedFormAttribute(DOMElement $wrapper, string $name): bool
    {
        return 'form' === strtolower($wrapper->tagName)
            && array() === $this->attributeSelectorReaders($name, $wrapper->getAttribute($name))
            && ! array_key_exists($name, $this->runtimeIslands->runtimeAttributesCarriedBy($wrapper, 'core/group'));
    }

    /**
     * Whether the wrapper is an element name HTML does not define
     * (`<content>`): its group is a `div`, as if the source had one. A
     * hyphenated name is a custom element, which a script may define.
     */
    public static function isMeaninglessElement(DOMElement $wrapper): bool
    {
        return RichTextInlineTags::isUnknownHtmlElement($wrapper) && 1 !== preg_match('/[-:]/', $wrapper->tagName);
    }

    /**
     * Whether `name` sits on an element it means nothing on, and its group
     * block never saves it. A selector or a runtime reading it keeps the wrapper.
     */
    private function isUnsavedName(DOMElement $wrapper): bool
    {
        return self::isMeaninglessElement($wrapper)
            && array() === $this->attributeSelectorReaders('name', $wrapper->getAttribute('name'))
            && ! array_key_exists('name', $this->runtimeIslands->runtimeAttributesCarriedBy($wrapper, 'core/group'));
    }

    /**
     * The wrapper's inline declarations when {@see RestatedWrapperFold} can
     * prove them one by one like the declarations of a rule on the wrapper:
     * ordinary properties with literal values. Null when there are none, when
     * one sets or reads a custom property (what the value resolves to depends
     * on where it lands; the custom-property proofs of this class decide
     * those), when one is `!important` or repeated, or when the capture
     * replays a per-device style on the wrapper.
     *
     * @return array<string, string>|null
     */
    public static function provableInlineDeclarations(DOMElement $wrapper): ?array
    {
        if ($wrapper->hasAttribute(CaptureEvidence::DEVICE_INLINE)) return null;
        $declarations = self::declarations($wrapper);
        if (null === $declarations || array() === $declarations) return null;
        foreach ($declarations as $property => $value) {
            if (str_starts_with((string) $property, '--') || 1 === preg_match('/\b(?:var|env|attr)\(/i', $value)) return null;
        }
        return $declarations;
    }

    /**
     * Whether the wrapper's `lang` restates the language it inherits, so its
     * content keeps that language without it. A CSS or runtime attribute
     * selector reading the attribute keeps it; `:lang()` reads the language,
     * which does not change.
     */
    private function languageIsInherited(DOMElement $wrapper): bool
    {
        return ! isset(FoldedWrapperLanguage::declaredBy($wrapper)['lang']) && array() === $this->attributeSelectorReaders('lang', $wrapper->getAttribute('lang'));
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
     * Whether the wrapper is a `div` whose inline style only says that it is
     * displayed as the block around it is, through a custom property nothing
     * on the page sets (`display: var(--show-part, inherit)`), and that block
     * is one on every device and in every state. The box is then the one a
     * `div` has of itself, and the declaration leaves with the wrapper: on
     * the child it would say how the child lays its content out.
     */
    public function inlineDisplayIsInitial(DOMElement $wrapper): bool
    {
        if ('div' !== strtolower($wrapper->tagName) || $wrapper->hasAttribute(CaptureEvidence::DEVICE_INLINE)) return false;
        $declarations = self::declarations($wrapper);
        if (array('display') !== array_keys($declarations ?? array()) || array() !== $this->attributeSelectorReaders('style', $wrapper->getAttribute('style'))) return false;
        return 1 === preg_match('/^var\(\s*(--[\w-]+)\s*,\s*inherit\s*\)$/i', $declarations['display'], $variable)
            && ! $this->customPropertyMayBeSet($variable[1], $wrapper) && array() === array_diff($this->declaredDisplays($wrapper, true), array('block'))
            && $wrapper->parentNode instanceof DOMElement && $this->isBlockOnEveryDevice($wrapper->parentNode);
    }

    /**
     * Whether the element is displayed as a block whatever the device, the
     * state or the classes around it: it was at every capture, and no rule
     * that may reach it gives it another display. Its tag says nothing: an
     * element holding a block is published as a group.
     */
    private function isBlockOnEveryDevice(DOMElement $element): bool
    {
        if (array('block') !== array_values(array_unique($this->session->boxTreeWrapperEvidence()->usedValues($element, 'display') ?? array()))) return false;
        foreach (array('style', CaptureEvidence::DEVICE_INLINE) as $attribute) {
            if (1 === preg_match('/(?<![\w-])(?:display|all)\s*:/i', $element->getAttribute($attribute))) return false;
        }
        return array() === array_diff($this->declaredDisplays($element), array('block'));
    }

    /**
     * The displays author rules may give the element. Only the last compound
     * of a selector is asked: a class the page's root has on one device, or a
     * script sets around the element, may complete the rest, and any state may
     * be on. With `$important`, only those an inline style does not beat.
     *
     * @return list<string>
     */
    private function declaredDisplays(DOMElement $element, bool $important = false): array
    {
        if (null === $this->displayRules) {
            $this->displayRules = array();
            foreach ($this->session->authorStyleAnalysis()->unprunedStyleRules() as $rule) {
                $value = $rule['declarations']['display'] ?? $rule['declarations']['all'] ?? null;
                if (null === $value) continue;
                $declared = array(strtolower(trim(CssValueInspector::withoutImportant((string) $value))), CssValueInspector::isImportant((string) $value));
                foreach (array_column($rule['selectors'], 'selector') as $selector) {
                    $selector = trim((string) $selector);
                    // A generated box is displayed beside what the element holds.
                    if (1 === preg_match('/::|:(?:before|after|first-line|first-letter)$/i', $selector)) continue;
                    $compound = preg_match('/(?:[^\s>+~()\[\]]|(\((?:[^()]++|(?1))*\))|\[[^\]]*\])+$/', $selector, $last) ? $last[0] : $selector;
                    $compound = (string) preg_replace('/:(?:hover|focus-visible|focus-within|focus|visited|active|target|checked|disabled|enabled)(?![\w-])/i', '', $compound);
                    $parsed = '' === $compound ? null : CssSelectorMatcher::parse($compound);
                    $this->displayRules[] = array(($parsed['supported'] ?? false) ? $parsed : null, ...$declared);
                }
            }
        }
        $displays = array();
        foreach ($this->displayRules as [$subject, $value, $beatsInline]) {
            if ($important && ! $beatsInline) continue;
            if (null === $subject || CssSelectorMatcher::matches($element, $subject)['matches']) $displays[] = $value;
        }
        return array_values(array_unique($displays));
    }

    /**
     * Whether a rule, an inline style or a script of the page may give the
     * custom property a value. A CSS-wide keyword gives it none: it leaves
     * the property what it is around the element, or nothing.
     */
    private function customPropertyMayBeSet(string $property, DOMElement $element): bool
    {
        if (isset($this->settableProperties[$property])) return $this->settableProperties[$property];
        $set = '/' . preg_quote($property, '/') . '(?![\w-])\s*(?:\{|:(?!\s*(?:inherit|initial|unset|revert|revert-layer)\s*(?:!\s*important\s*)?(?:[;}]|$)))/i';
        $may = 1 === preg_match($set, $this->session->authorStyleAnalysis()->combinedCss()) || DataAttributeReferences::isPropertyScriptReferenced($this->session, $element, $property);
        foreach ($may ? array() : $this->session->authorStyleAnalysis()->sourceBody()->getElementsByTagName('*') as $styled) {
            foreach (array('style', CaptureEvidence::DEVICE_INLINE) as $attribute) $may = $may || 1 === preg_match($set, $styled->getAttribute($attribute));
        }
        return $this->settableProperties[$property] = $may;
    }

    /** @var list<array{array<string, mixed>|null, string, bool}>|null The subject of every author selector whose rule declares a display, that display, and whether it is important. */
    private ?array $displayRules = null;

    /** @var array<string, bool> */
    private array $settableProperties = array();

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

    /** @var array<string, list<array<string, mixed>>>|null */
    private ?array $rulesByProperty = null;

    /** @var array<string, array{index: array<string, mixed>, collection: string}> */
    private array $guardedRuleIndexes = array();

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
        if (null === $this->rulesByProperty) {
            $this->rulesByProperty = array();
            foreach ($this->session->authorStyleAnalysis()->styleRuleCandidateEntries() as $entry) {
                foreach (array_keys($entry['rule']['declarations']) as $property) {
                    if (str_starts_with((string) $property, '--')) $this->rulesByProperty[$property][] = $entry;
                }
            }
        }
        sort($properties, SORT_STRING);
        $key = serialize(array($important, $properties));
        if (! isset($this->guardedRuleIndexes[$key])) {
            // Inline custom-property references may supply arbitrarily many
            // distinct guard sets. Bound the number of retained indexes.
            if (count($this->guardedRuleIndexes) >= 32) $this->guardedRuleIndexes = array();
            $this->guardedRuleIndexes[$key] = $this->guardedRuleIndex($properties, $important);
        }
        $guarded = $this->guardedRuleIndexes[$key];
        if (0 === $guarded['index']['total']) return false;
        foreach ($cache->styleRuleCandidates($element, $guarded['collection'], $guarded['index']) as $rule) {
            $match = $cache->matches($element, (string) $rule['selector'], $rule['parsed'], true);
            if (! $match['supported'] || $match['matches']) return true;
        }
        return false;
    }

    /** @param list<string> $properties @return array{index: array<string, mixed>, collection: string} */
    private function guardedRuleIndex(array $properties, bool $important): array
    {
        $index = CssSubjectIndex::build(array());
        $seen = array();
        foreach ($properties as $property) {
            foreach ($this->rulesByProperty[$property] ?? array() as $entry) {
                if (isset($seen[$entry['sequence']]) || ($important && ! CssValueInspector::isImportant((string) $entry['rule']['declarations'][$property]))) continue;
                $seen[$entry['sequence']] = true;
                CssSubjectIndex::insert($index, CssSubjectIndex::buckets($entry['rule']['parsed'], true), $entry);
                ++$index['total'];
            }
        }
        return array('index' => $index, 'collection' => CssSelectorMatchCache::uniqueCandidateCollection('wrapper-property-guards'));
    }

    /** Whether an author selector reads the id as an attribute (`[id^="item-"]`). */
    private function isReadByIdAttribute(string $id): bool
    {
        if (null === $this->idAttributeTests) {
            preg_match_all('/\[\s*id\s*([~|^$*]?=)\s*(?:"([^"]*)"|\'([^\']*)\'|([^\]\s]+))/i', $this->session->authorStyleAnalysis()->combinedCss(), $tests, PREG_SET_ORDER);
            $this->idAttributeTests = array();
            foreach ($tests as $test) $this->idAttributeTests[$test[1] . ($test[4] ?? $test[3] ?? $test[2])] = array($test[1], '' !== $test[2] ? $test[2] : ($test[4] ?? $test[3] ?? ''));
        }
        foreach ($this->idAttributeTests as [$operator, $value]) {
            if (match ($operator) {
                '^=' => str_starts_with($id, $value),
                '$=' => str_ends_with($id, $value),
                '*=' => str_contains($id, $value),
                '|=' => $id === $value || str_starts_with($id, $value . '-'),
                default => $id === $value,
            }) return true;
        }
        return false;
    }

    /** @var array<string, array{0: string, 1: string}>|null */
    private ?array $idAttributeTests = null;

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
        if ($this->isReadByIdAttribute($id)) return 'css';
        return $this->idReferenceOutsideRules($element, $id);
    }

    /** What reads the id besides author rules, as {@see self::idReference()} names it. */
    private function idReferenceOutsideRules(DOMElement $element, string $id): ?string
    {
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

    /**
     * Whether author rules naming `#$id` are all that reads an id something
     * does read ({@see self::idReference()}), so another id of the same
     * element can take its place in them. A selector that reads
     * ids as an attribute, a script, a link or another attribute keeps it.
     */
    public function isIdReadByRulesOnly(DOMElement $element, string $id): bool
    {
        return 1 === preg_match('/^[a-z_][\w-]*$/iD', $id) && ! $this->isReadByIdAttribute($id) && null === $this->idReferenceOutsideRules($element, $id);
    }

    /**
     * What navigates to the fragment `$fragment` in `$element`'s document: an
     * attribute holding a `#fragment` reference, or page script text naming
     * it. Null when nothing does. Selectors do not count: they read the id.
     */
    public function fragmentReference(DOMElement $element, string $fragment): ?string
    {
        $document = $element->ownerDocument;
        if ($document instanceof DOMDocument) {
            $urls = $this->documentReferences($document)['urls'];
            if (isset($urls[$fragment])) return $urls[$fragment];
        }
        $script = $this->session->boxTreeWrapperEvidence()->sourceScriptText();
        return '' !== $script && '' !== $fragment && str_contains($script, $fragment) ? 'script' : null;
    }

    /**
     * Whether `$name` is an authored `data-*` attribute that author CSS
     * selectors read and nothing else known to this compile does: no script
     * selector, and no script text it was given.
     */
    public function isReadByAuthorCssOnly(string $name, string $value): bool
    {
        return str_starts_with($name, 'data-') && ! str_starts_with($name, 'data-blocks-engine-') && ! str_starts_with($name, 'data-wp-')
            && array('css') === $this->dataAttributeReaders($name, $value);
    }

    /** @return list<string> What reads a `data-*` attribute carrying `$value`, of `css`, `runtime_selector` and `script`; empty when nothing does. */
    private function dataAttributeReaders(string $name, string $value): array
    {
        $readers = $this->attributeSelectorReaders($name, $value);
        $script = $this->session->boxTreeWrapperEvidence()->sourceScriptText();
        $key = (string) preg_replace_callback('/-([a-z])/', static fn (array $match): string => strtoupper($match[1]), substr($name, 5));
        if ('' !== $script && (false !== stripos($script, $name) || ('' !== $key && str_contains($script, $key)))) $readers[] = 'script';
        return $readers;
    }

    /** @return list<string> Whose attribute selectors read `$name` carrying `$value`, of `css` and `runtime_selector`. */
    private function attributeSelectorReaders(string $name, string $value): array
    {
        $readers = array();
        $pattern = '/\[\s*' . preg_quote($name, '/') . '\s*[\]~|^$*=]/i';
        if ($this->cssReadsAttribute($name, $value)) $readers[] = 'css';
        foreach ($this->runtimeSelectors() as $selector) {
            if (1 !== preg_match($pattern, $selector)) continue;
            $readers[] = 'runtime_selector';
            break;
        }
        return $readers;
    }

    /**
     * Whether an attribute selector in `$css` can match `$name` carrying
     * `$value`. A selector that compares the attribute with a value it does
     * not have never reads it here; a bare presence test, or one this
     * reading cannot parse, does.
     */
    private function cssReadsAttribute(string $name, string $value): bool
    {
        $readers = $this->cssAttributeReaders[$name] ??= $this->collectCssAttributeReaders($name);
        if ($readers['any'] || isset($readers['exact'][$value]) || isset($readers['insensitive'][strtolower($value)])) return true;
        foreach ($readers['other'] as [$operator, $expected, $insensitive]) {
            $actual = $value;
            if ($insensitive) {
                $expected = strtolower($expected);
                $actual = strtolower($actual);
            }
            $matched = match ($operator) {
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

    /** @var array<string, array{any: bool, exact: array<string, true>, insensitive: array<string, true>, other: list<array{string, string, bool}>}> */
    private array $cssAttributeReaders = array();

    /** @return array{any: bool, exact: array<string, true>, insensitive: array<string, true>, other: list<array{string, string, bool}>} */
    private function collectCssAttributeReaders(string $name): array
    {
        $css = $this->session->authorStyleAnalysis()->combinedCss();
        $quoted = preg_quote($name, '/');
        $readers = array('any' => false, 'exact' => array(), 'insensitive' => array(), 'other' => array());
        $all = preg_match_all('/\[\s*' . $quoted . '\s*[\]~|^$*=]/i', $css);
        if (0 === $all) return $readers;
        $comparisons = preg_match_all('/\[\s*' . $quoted . '\s*([~|^$*]?)=\s*(?:"([^"\\\\]*)"|\'([^\'\\\\]*)\'|([\w-]+))\s*([is]?)\s*\]/i', $css, $matches, PREG_SET_ORDER);
        if ($comparisons !== $all) {
            $readers['any'] = true;
            return $readers;
        }
        foreach ($matches as $match) {
            $expected = ($match[2] ?? '') . ($match[3] ?? '') . ($match[4] ?? '');
            $insensitive = 'i' === strtolower($match[5] ?? '');
            if ('' !== $match[1]) $readers['other'][] = array($match[1], $expected, $insensitive);
            elseif ($insensitive) $readers['insensitive'][strtolower($expected)] = true;
            else $readers['exact'][$expected] = true;
        }
        return $readers;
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
