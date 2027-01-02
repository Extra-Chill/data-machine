<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeScriptEvidenceAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\TransformationProvenanceState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;
use SplObjectStorage;

/** A side table, never an attribute on the DOM that CSS and converters inspect. */
final class ScriptHookEvidence
{
    private const MAX_ELEMENTS = 2048;

    /** @var SplObjectStorage<DOMElement, int> */
    private SplObjectStorage $elements;
    /** @var list<array<string,mixed>> */
    private array $rows = array();
    private int $blockOrdinal = 0;
    /** @var SplObjectStorage<DOMElement, array<string,mixed>> */
    private SplObjectStorage $owners;
    /** @var SplObjectStorage<DOMElement, DOMElement> */
    private SplObjectStorage $inlineParents;

    /** @var SplObjectStorage<DOMElement, true> */
    private SplObjectStorage $addressed;

    public function __construct(DOMElement $body, string $script)
    {
        $this->elements = new SplObjectStorage();
        $this->owners = new SplObjectStorage();
        $this->inlineParents = new SplObjectStorage();
        $analyzer = new RuntimeScriptEvidenceAnalyzer();
        ['names' => $names, 'tags' => $tags, 'dataset' => $dataset] = $analyzer->hookVocabulary($script);
        $elements = array_merge(array($body), SourceDom::descendantElements($body));
        $this->addressed = self::addressedElements($elements, $analyzer->hookLookups($script));
        $scoped = new SplObjectStorage();
        $templates = new SplObjectStorage();
        foreach ($elements as $element) {
            $tag = strtolower($element->tagName);
            $id = $element->getAttribute('id');
            $classes = SourceDom::classNames($element);
            $target = isset($names[$id]) || $this->addressed->contains($element);
            foreach ($classes as $class) $target = $target || isset($names[$class]);
            $attributes = array();
            foreach ($element->attributes as $attribute) {
                $name = $attribute->nodeName;
                if (str_starts_with($name, 'data-')) {
                    $property = preg_replace_callback('/-([a-z])/', static fn(array $part): string => strtoupper($part[1]), substr($name, 5));
                    $target = $target || isset($names[$name]) || isset($dataset[$property]);
                } elseif (!str_starts_with($name, 'aria-') && !in_array($name, array('role', 'hidden', 'type', 'value', 'name'), true)) {
                    continue;
                }
                if (count($attributes) < 48) $attributes[$name] = mb_strcut($attribute->nodeValue ?? '', 0, 512, 'UTF-8');
            }
            $parent = $element->parentNode;
            $inTemplate = 'template' === $tag || ($parent instanceof DOMElement && $templates->contains($parent));
            if ($inTemplate) $templates->attach($element);
            $inside = $parent instanceof DOMElement && $scoped->contains($parent);
            if ($inside || $target) $scoped->attach($element);
            if (!$target && !($inside && isset($tags[$tag]))) continue;
            $text = self::text($element->textContent);
            $container = RichTextInlineTags::isAllowed($tag) && $parent instanceof DOMElement ? self::textContainer($parent) : null;
            if (null !== $container) $this->inlineParents[$element] = $container;
            // Resting state is not evidence of removal. Only use the dialog
            // reason for the shell itself if projection finds no carrier.
            $reason = match (true) {
                $inTemplate => 'template',
                'dialog' === $tag && !$element->hasAttribute('open') => 'closed_dialog',
                '' === $text && !$this->addressed->contains($element) && self::isLiveRegion($element) => 'inert_live_region_scaffolding',
                null !== $container => 'flattened_inline_text',
                default => 'no_retained_element',
            };
            $this->elements[$element] = count($this->rows);
            $row = array('tag' => $tag, 'id' => mb_strcut($id, 0, 512, 'UTF-8'), 'classes' => array_slice($classes, 0, 48), 'attributes' => $attributes, 'text' => $text, 'reason' => $reason);
            if ($this->addressed->contains($element) && !$inTemplate) {
                if ('svg' === $tag) {
                    $row['svg'] = array();
                    foreach (array('viewBox', 'preserveAspectRatio', 'width', 'height') as $name) {
                        foreach ($element->attributes as $attribute) {
                            if (0 === strcasecmp($name, $attribute->nodeName)) $row['svg'][$name] = mb_strcut($attribute->nodeValue ?? '', 0, 512, 'UTF-8');
                        }
                    }
                }
                if ('no_retained_element' === $reason && self::isStandaloneField($element)) $row['reason'] = 'unsupported_field';
            }
            $this->rows[] = $row;
            if (count($this->rows) >= self::MAX_ELEMENTS) break;
        }
    }

    /** @param list<DOMElement> $elements @param list<array{string,string}> $lookups @return SplObjectStorage<DOMElement,true> */
    private static function addressedElements(array $elements, array $lookups): SplObjectStorage
    {
        $addressed = new SplObjectStorage();
        $seen = array();
        foreach ($lookups as [$selector, $root]) {
            foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
                if (isset($seen[$root][$arm])) continue;
                $seen[$root][$arm] = true;
                $parsed = CssSelectorMatcher::parse($arm);
                if (!$parsed['supported']) continue;
                $subject = $parsed['compounds'][count($parsed['compounds']) - 1];
                $named = self::namesSubject($subject);
                $scope = '' === $root ? null : CssSelectorMatcher::parse($root);
                $dialogScoped = in_array('dialog', array_column(array_slice($parsed['compounds'], 0, -1), 'type'), true);
                // A live region can name a specific empty format as its value,
                // e.g. `.total strong`. A generic ancestor is not enough.
                $scopedFormat = 'strong' === $subject['type'] && count($parsed['compounds']) > 1
                    && self::namesSubject($parsed['compounds'][count($parsed['compounds']) - 2])
                    && in_array(end($parsed['combinators']), array(' ', '>'), true);
                $parentSelector = $parsed;
                if ($scopedFormat) {
                    array_pop($parentSelector['compounds']);
                    array_pop($parentSelector['combinators']);
                }
                if (!$named && null === $scope && !$dialogScoped && !$scopedFormat) continue;
                foreach (CssSelectorMatcher::filterMatching($elements, $parsed) as $element) {
                    if (null !== $scope) {
                        for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
                            if (CssSelectorMatcher::matches($ancestor, $scope)['matches']) break;
                        }
                        if (!$ancestor instanceof DOMElement) continue;
                    }
                    if (!$named) {
                        $dialog = SourceDom::ancestorElement($element, 'dialog');
                        $inDialog = null !== $dialog && (null === $scope || CssSelectorMatcher::matches($dialog, $scope)['matches']);
                        $parent = $element->parentNode;
                        $liveValue = $scopedFormat && $parent instanceof DOMElement && self::isLiveRegion($parent)
                            && CssSelectorMatcher::matches($parent, $parentSelector)['matches'];
                        if (!$inDialog && !$liveValue) continue;
                    }
                    $addressed[$element] = true;
                }
            }
        }
        return $addressed;
    }

    /** @param array<string,mixed> $compound */
    private static function namesSubject(array $compound): bool
    {
        if ($compound['ids'] || $compound['classes']) return true;
        foreach ($compound['attributes'] as $attribute) {
            if (str_starts_with($attribute['name'], 'data-')) return true;
        }
        return false;
    }

    public static function isLiveRegion(DOMElement $element): bool
    {
        return $element->hasAttribute('aria-live') || in_array(SourceDom::role($element), array('status', 'alert', 'log'), true);
    }

    public function inlineSlot(DOMElement $element): ?int
    {
        return in_array(strtolower($element->tagName), array('span', 'strong'), true) && $this->retains($element)
            ? $this->elements[$element] : null;
    }

    public static function isStandaloneField(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array('input', 'select', 'textarea', 'output'), true)
            && null === SourceDom::ancestorElement($element, 'form') && !$element->hasAttribute('form');
    }

    public function retains(DOMElement $element): bool
    {
        if (!$this->addressed->contains($element) || !$this->elements->contains($element)) return false;
        return 'template' !== $this->rows[$this->elements[$element]]['reason'];
    }

    private static function textContainer(DOMElement $parent): ?DOMElement
    {
        do {
            $tag = strtolower($parent->tagName);
            if (in_array($tag, array('p', 'button', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'td', 'th', 'label'), true)) return $parent;
            if (!RichTextInlineTags::isAllowed($tag)) return null;
            $parent = $parent->parentNode;
        } while ($parent instanceof DOMElement);
        return null;
    }

    /** @return array<int,array<string,mixed>> */
    public function inlineOwners(): array
    {
        $owners = array();
        foreach ($this->inlineParents as $inline) {
            $parent = $this->inlineParents[$inline];
            if (isset($this->owners[$parent])) $owners[$this->elements[$inline]] = $this->owners[$parent];
        }
        return $owners;
    }

    public static function text(string $text): string
    {
        return mb_strcut(trim(preg_replace('/\s+/u', ' ', $text) ?? $text), 0, 512, 'UTF-8');
    }

    /** @param list<string> $superseded @return list<array<string,mixed>> */
    public function rows(array $superseded): array
    {
        $rows = $this->rows;
        $selectors = array_fill_keys($superseded, true);
        foreach ($this->elements as $element) {
            if (!in_array(strtolower($element->tagName), array('button', 'a', 'input'), true)) continue;
            if ('template' === $rows[$this->elements[$element]]['reason']) continue;
            $id = $element->getAttribute('id');
            if (isset($selectors['#' . $id]) || array_intersect_key($selectors, array_fill_keys(array_map(static fn(string $class): string => '.' . $class, SourceDom::classNames($element)), true))) {
                $rows[$this->elements[$element]]['reason'] = 'superseded_navigation_toggle';
            }
        }
        return $rows;
    }

    /** @param array<int,array<string,mixed>> $blocks @param array<int,array<string,mixed>> $anchors */
    public function collect(array $blocks, TransformationProvenanceState $provenance, array &$anchors): void
    {
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? '';
            $attributes = $block['attrs'] ?? array();
            $ordinal = ++$this->blockOrdinal;
            foreach ($block['_source_provenance_ids'] ?? array($block['_source_provenance_id'] ?? null) as $id) {
                $element = is_int($id) ? $provenance->sourceElement($id) : null;
                if (!$element instanceof DOMElement) continue;
                $anchor = array(
                    'name' => $name,
                    'ordinal' => $ordinal,
                    'anchor' => (string) ($attributes['anchor'] ?? ''),
                    'classes' => array_values(array_filter(SourceDom::tokens((string) ($attributes['className'] ?? '')))),
                    'text' => self::text(html_entity_decode(strip_tags(implode('', array_filter($block['innerContent'] ?? array(), 'is_string'))), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                );
                if (self::textContainer($element) === $element && (!isset($this->owners[$element]) || 'core/button' === $name)) {
                    $this->owners[$element] = $anchor + array('tag' => strtolower($element->tagName));
                }
                if ($this->elements->contains($element)) {
                    $index = $this->elements[$element];
                    if (!isset($anchors[$index]) || !empty($anchors[$index]['folded']) || 'core/button' === $name) $anchors[$index] = $anchor;
                }
                // A single-child wrapper may be folded without a separate provenance ID.
                for ($parent = $element->parentNode; $parent instanceof DOMElement && 1 === $parent->childElementCount; $parent = $parent->parentNode) {
                    if ($this->elements->contains($parent) && self::text($parent->textContent) === self::text($element->textContent)) {
                        $index = $this->elements[$parent];
                        if (!isset($anchors[$index]) || (!empty($anchors[$index]['folded']) && 'core/button' === $name)) $anchors[$index] = $anchor + array('folded' => true);
                    }
                }
            }
            $this->collect($block['innerBlocks'] ?? array(), $provenance, $anchors);
        }
    }
}
