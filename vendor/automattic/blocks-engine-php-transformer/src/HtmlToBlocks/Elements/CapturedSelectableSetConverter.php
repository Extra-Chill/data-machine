<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedSelectableSetProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\TabTriggerPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\PassiveInlineHtml;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;

/** Materializes a captured selectable set into the core/tabs family. */
final class CapturedSelectableSetConverter implements ElementConverter
{
    public const VISUALLY_HIDDEN_TABLIST_CLASS = 'blocks-engine-tablist-visually-hidden';
    public const TABLIST_ROW_ATTRIBUTE = 'data-blocks-engine-tablist-row';
    public const FLOW_CLASS = 'blocks-engine-tabs-flow';
    public const FLOW_LIST_LAST_CLASS = 'blocks-engine-tabs-flow-list-last';

    public function __construct(
        private readonly SourceBlockCreator $createBlock,
        private readonly ElementPresentationResolver $presentation,
        private readonly PatternTreeConverter $tree,
        private readonly HtmlTransformerSession $session,
        private readonly TabTriggerPresentation $triggers
    ) {
    }

    public static function visuallyHiddenTabListCss(string $className = self::VISUALLY_HIDDEN_TABLIST_CLASS): string
    {
        return '.' . $className . '{border:0;clip:rect(0,0,0,0);clip-path:inset(50%);height:1px;margin:-1px;overflow:hidden;padding:0;position:absolute;white-space:nowrap;width:1px}'
            . '.editor-styles-wrapper .' . $className . ',.block-editor-iframe__body .' . $className . '{clip:auto;clip-path:none;height:auto;margin:0;overflow:visible;position:static;white-space:normal;width:auto}';
    }

    /**
     * Neither wrapper box existed in the source: the tabs block stands in for
     * a region that was a sibling of the trigger row, so its two children
     * must stay direct layout children of the shared parent.
     */
    public static function flowCss(string $className = self::FLOW_CLASS): string
    {
        return '.' . $className . '{display:contents}';
    }

    public static function flowListLastCss(string $className = self::FLOW_LIST_LAST_CLASS): string
    {
        return '.' . self::FLOW_CLASS . '.' . $className . '>.wp-block-tab-list{order:1}';
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        // The surviving source trigger row shares the projected tab list's row
        // identity and is replaced by it. A source row can itself be role=tablist
        // (ARIA tab widgets), so only the tab list projected inside the region
        // is kept; the source row is dropped either way.
        $parent = $element->parentNode;
        $projected = $parent instanceof DOMElement
            && 'true' === SourceDom::attr($parent, 'data-blocks-engine-captured-selectable-set');
        if ('' !== SourceDom::attr($element, self::TABLIST_ROW_ATTRIBUTE)
            && ! $projected
            && 'true' !== SourceDom::attr($element, 'data-blocks-engine-captured-selectable-set')
        ) {
            return ConversionOutcome::handled(null);
        }
        if ('true' !== SourceDom::attr($element, 'data-blocks-engine-captured-selectable-set')) {
            return ConversionOutcome::unhandled();
        }

        $block = $this->block($element, $fallbacks);
        return null === $block ? ConversionOutcome::unhandled() : ConversionOutcome::handled($block);
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    private function block(DOMElement $element, array &$fallbacks): ?array
    {
        $tabList = null;
        $panels = array();
        foreach ($element->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                if (XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '')) {
                    return null;
                }
                continue;
            }
            $role = SourceDom::role($child);
            if ('tablist' === $role) {
                $tabList = $child;
                continue;
            }
            if ('tabpanel' === $role) {
                $panels[] = $child;
            }
        }
        if (! $tabList instanceof DOMElement || count($panels) < 2) {
            return null;
        }

        $labels = array();
        foreach ($tabList->getElementsByTagName('*') as $candidate) {
            if (! $candidate instanceof DOMElement || 'tab' !== SourceDom::role($candidate)) {
                continue;
            }
            $label = trim(SourceDom::attr($candidate, CapturedSelectableSetProjector::LABEL_ATTRIBUTE));
            $markup = '';
            if ('' !== $label) {
                $markup = PassiveInlineHtml::content($candidate, tabLabel: true);
            } else {
                $label = trim(preg_replace('/\s+/', ' ', $candidate->textContent ?? '') ?? '');
            }
            if ('' === $label) {
                return null;
            }
            $labels[] = array('label' => '' !== $markup ? $markup : HtmlSerialization::text($label), 'plain' => $label);
        }
        if (count($labels) !== count($panels)) {
            return null;
        }

        $this->pruneDeadMemberContent($panels);
        $panelBlocks = array();
        foreach ($panels as $index => $panel) {
            $children = $this->tree->children($panel, $fallbacks, true);
            if (array() === $children) {
                $text = trim(preg_replace('/\s+/', ' ', $panel->textContent ?? '') ?? '');
                if ('' === $text) {
                    return null;
                }
                $children = array($this->createBlock->createBlock('core/paragraph', array('content' => HtmlSerialization::text($text)), array(), $panel));
            }
            $panelBlocks[] = $this->createBlock->createBlock('core/tab-panel', array_filter(array_merge(
                $this->presentation->presentationAttributes($panel),
                array(
                    'anchor' => trim(SourceDom::attr($panel, 'id')),
                    'label' => $labels[$index]['plain'],
                )
            ), static fn ($value): bool => '' !== $value), $children, $panel);
        }

        $tabs = array_map(static fn (array $entry): array => array('label' => $entry['label']), $labels);
        $hidden = 'hidden' === strtolower(trim(SourceDom::attr($tabList, 'data-blocks-engine-tablist-presentation')));
        $row = $hidden ? null : $this->triggerRowSource($tabList);
        if ($row instanceof DOMElement) {
            $tabListAttributes = array_merge($this->presentation->presentationAttributes($row), array('tabs' => $tabs));
            $tabListSource = null;
        } elseif (! $hidden) {
            $tabListAttributes = array_filter(array(
                'className' => trim(SourceDom::attr($tabList, 'class')),
                'tabs' => $tabs,
            ), static fn ($value): bool => is_array($value) ? array() !== $value : '' !== trim((string) $value));
            $tabListSource = null;
        } else {
            $tabListAttributes = array_merge($this->presentation->presentationAttributes($tabList), array('tabs' => $tabs));
            $tabListSource = $tabList;
        }
        unset($tabListAttributes['anchor']);
        // The member visible at rest; capture records it as the active index
        // (absent means the first member).
        $active = max(0, (int) SourceDom::attr($element, CapturedSelectableSetProjector::ACTIVE_TAB_ATTRIBUTE));
        if ($row instanceof DOMElement) {
            $tabListAttributes = $this->withTriggerPresentation($tabListAttributes, $row, $tabList, $active < count($panels) ? $active : 0, count($panels));
        }
        $ariaLabel = trim(SourceDom::attr($tabList, 'aria-label'));
        if ('' !== $ariaLabel) {
            $tabListAttributes['ariaLabel'] = $ariaLabel;
        }
        if ($hidden) {
            $hiddenClass = trim($this->visuallyHiddenClassName());
            if ('' !== $hiddenClass) {
                $tabListAttributes['className'] = trim((string) ($tabListAttributes['className'] ?? '') . ' ' . $hiddenClass);
            }
        }

        $tabsAttributes = array();
        if ($active > 0 && $active < count($panelBlocks)) {
            $tabsAttributes['activeTabIndex'] = $active;
        }
        $flow = SourceDom::attr($element, CapturedSelectableSetProjector::FLOW_ATTRIBUTE);
        if (in_array($flow, array(CapturedSelectableSetProjector::FLOW_INLINE, CapturedSelectableSetProjector::FLOW_LIST_LAST), true) && ! $hidden) {
            $tabsAttributes['className'] = trim($this->flowClassName(CapturedSelectableSetProjector::FLOW_LIST_LAST === $flow));
        }

        return $this->createBlock->createBlock('core/tabs', $tabsAttributes, array(
            $this->createBlock->createBlock('core/tab-list', $tabListAttributes, array(), $tabListSource),
            $this->createBlock->createBlock('core/tab-panels', array(), $panelBlocks),
        ));
    }

    /**
     * Each panel is a capture of the whole shared region in one member's
     * state, so a region that holds every member's content and shows only the
     * selected one leaves the others in each panel, hidden. An element is dead
     * in a panel when its cascade hides it there at every viewport while the
     * same element (same position, tag, id and text) renders in another panel.
     * Hidden in every panel is ordinary hidden UI and stays. All decisions are
     * made before anything is removed.
     *
     * @param list<DOMElement> $panels
     */
    private function pruneDeadMemberContent(array $panels): void
    {
        $hidden = array();
        $isHidden = function (DOMElement $element) use (&$hidden): bool {
            return $hidden[spl_object_id($element)] ??= $this->presentation->conditionalStyle()->isDisplayNoneAtEveryViewport($element);
        };
        $maps = array();
        foreach ($panels as $index => $panel) {
            $maps[$index] = array();
            $this->indexByPath($panel, '', $maps[$index]);
        }
        $signature = static fn (DOMElement $element): string => strtolower($element->tagName) . '#' . $element->getAttribute('id') . '|' . trim((string) preg_replace('/\s+/', ' ', $element->textContent ?? ''));
        $rendered = function (int $index, string $path) use ($maps, $isHidden): bool {
            // The element and every ancestor inside its panel must render.
            for ($at = $path; '' !== $at; $at = (string) substr($at, 0, (int) strrpos($at, '/'))) {
                if (! isset($maps[$index][$at]) || $isHidden($maps[$index][$at])) {
                    return false;
                }
            }

            return true;
        };
        $dead = array();
        foreach ($maps as $index => $map) {
            $skipUnder = null;
            foreach ($map as $path => $element) {
                if (null !== $skipUnder && str_starts_with($path, $skipUnder . '/')) {
                    continue;
                }
                $skipUnder = null;
                if (! $isHidden($element)) {
                    continue;
                }
                $skipUnder = $path;
                foreach ($maps as $other => $otherMap) {
                    $counterpart = $otherMap[$path] ?? null;
                    if ($other !== $index && $counterpart instanceof DOMElement
                        && $signature($counterpart) === $signature($element)
                        && $rendered($other, $path)
                    ) {
                        $dead[] = $element;
                        break;
                    }
                }
            }
        }
        foreach ($dead as $element) {
            $element->parentNode?->removeChild($element);
        }
    }

    /** @param array<string, DOMElement> $map Element descendants keyed by element-child index path, in document order. */
    private function indexByPath(DOMElement $parent, string $prefix, array &$map): void
    {
        $position = 0;
        foreach ($parent->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $path = $prefix . '/' . $position++;
            $map[$path] = $child;
            $this->indexByPath($child, $path, $map);
        }
    }

    /**
     * core/tab-list renders its own flex row of plain buttons. Carry the source
     * trigger list's orientation and the trigger's box styling onto the
     * rendered tab-list, so a vertical stack of bordered rows stays one.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function withTriggerPresentation(array $attributes, DOMElement $row, DOMElement $tabList, int $selectedIndex, int $memberCount): array
    {
        $identity = trim(SourceDom::attr($tabList, self::TABLIST_ROW_ATTRIBUTE));
        $document = $tabList->ownerDocument;
        if ('' === $identity || ! $document instanceof \DOMDocument) {
            return $attributes;
        }
        $triggers = array();
        foreach ((new \DOMXPath($document))->query('//*[@' . CapturedSelectableSetProjector::TRIGGER_ATTRIBUTE . '="' . $identity . '"]') ?: array() as $node) {
            if ($node instanceof DOMElement) {
                $triggers[] = $node;
            }
        }
        if (array() === $triggers) {
            return $attributes;
        }

        $rowDeclarations = $this->presentation->presentationDeclarations($row);
        $items = array();
        foreach ($triggers as $trigger) {
            for ($node = $trigger; $node instanceof DOMElement && $node->parentNode instanceof DOMElement; $node = $node->parentNode) {
                if ($node->parentNode->isSameNode($row)) {
                    $items[] = $node;
                    break;
                }
            }
        }
        $display = CssValueInspector::declared($rowDeclarations, 'display');
        $direction = strtolower(trim((string) ($rowDeclarations['flex-direction'] ?? '')));
        if (str_contains($display, 'flex')) {
            $vertical = str_starts_with($direction, 'column');
        } else {
            $itemDisplay = array() === $items ? '' : CssValueInspector::comparable((string) ($this->presentation->presentationDeclarations($items[0])['display'] ?? ''));
            $itemTag = array() === $items ? '' : strtolower($items[0]->tagName);
            $vertical = '' !== $itemDisplay
                ? ! str_starts_with($itemDisplay, 'inline')
                : in_array($itemTag, array('li', 'div', 'p', 'section', 'article'), true);
        }

        $gap = trim((string) ($rowDeclarations['row-gap'] ?? $rowDeclarations['gap'] ?? ''));
        if ('' === $gap && isset($items[1])) {
            $gap = trim((string) ($this->presentation->presentationDeclarations($items[1])['margin-top'] ?? ''));
        }
        $listRule = array();
        $conditionalWrap = array();
        if ($vertical) {
            $listRule = array('flex-direction' => 'column', 'flex-wrap' => 'nowrap', 'align-items' => 'stretch');
            if ('' !== $gap && 1 === count(TabTriggerPresentation::safeDeclarations(array('row-gap' => $gap)))) {
                $listRule['row-gap'] = $gap;
            }
        } elseif (str_contains($display, 'flex')) {
            // Core's tab list wraps by default; a source row that scrolled
            // sideways (`nowrap`, the flex initial value) must stay one row.
            [$wrap, $conditionalWrap] = $this->triggers->rowFlexWrap($row, $rowDeclarations);
            $listRule['flex-wrap'] = $wrap;
        }

        return $this->triggers->withLook($attributes, $triggers, count($triggers) === $memberCount ? $selectedIndex : null, $listRule, $conditionalWrap);
    }

    private function triggerRowSource(DOMElement $tabList): ?DOMElement
    {
        $identity = trim(SourceDom::attr($tabList, self::TABLIST_ROW_ATTRIBUTE));
        if ('' === $identity || 1 !== preg_match('/^[A-Za-z0-9-]+$/', $identity)) {
            return null;
        }
        $document = $tabList->ownerDocument;
        if (! $document instanceof \DOMDocument) {
            return null;
        }
        foreach ((new \DOMXPath($document))->query('//*[@' . self::TABLIST_ROW_ATTRIBUTE . '="' . $identity . '"]') ?: array() as $node) {
            if ($node instanceof DOMElement && ! $node->isSameNode($tabList)) {
                return $node;
            }
        }

        return null;
    }

    /** Registers and returns the class that visually hides a captured tab list. */
    private function visuallyHiddenClassName(): string
    {
        $className = self::VISUALLY_HIDDEN_TABLIST_CLASS;
        $this->session->layoutGeometryState()->registerRule($className, self::visuallyHiddenTabListCss($className));

        return $className;
    }

    /**
     * Registers and returns the class that lets the tab-list and tab-panels
     * lay out as the source's trigger row and region did.
     */
    private function flowClassName(bool $listLast): string
    {
        $this->session->layoutGeometryState()->registerRule(self::FLOW_CLASS, self::flowCss());
        if (! $listLast) {
            return self::FLOW_CLASS;
        }
        $this->session->layoutGeometryState()->registerRule(self::FLOW_LIST_LAST_CLASS, self::flowListLastCss());

        return self::FLOW_CLASS . ' ' . self::FLOW_LIST_LAST_CLASS;
    }
}
