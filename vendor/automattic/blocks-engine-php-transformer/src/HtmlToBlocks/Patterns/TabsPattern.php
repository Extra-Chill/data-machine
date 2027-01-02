<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

final class TabsPattern implements PatternRecognizerInterface
{
    /** Group showing the blocks after its core/tabs between the tab buttons and the panels. */
    public const CONTENT_BETWEEN_CLASS = 'blocks-engine-tabs-content-between';

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock
    ) {
    }

    use PatternDomHelpersTrait;

    public function recognize(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
    {
        $converter = $context->recursiveConverter();
        // A captured selectable-set region keeps its forms as boxes with their
        // submission semantics stripped by the projector sanitizer, so they do
        // not veto the tabs fallback for that region.
        $inertForms = 'true' === SourceDom::attr($element, 'data-blocks-engine-captured-selectable-set') ? array( 'form' ) : array();
        if ( null === $converter || $this->hasRuntimeHeavyDescendant($element, $inertForms) ) {
            return null;
        }

        $tabList = $this->tabListElement($element);
        $controls = $tabList instanceof DOMElement
            ? $this->ariaControls($tabList)
            : $this->radioControls($element);
        $panels = $this->panelElements($element);
        $panelHosts = array();
        if ( $tabList instanceof DOMElement && array() === $panels ) {
            $panelHosts = $this->panelHostElements($element, $tabList);
            $panels = array() === $panelHosts ? array() : $this->panelElements($panelHosts[count($panelHosts) - 1]);
        }
        $allowPositionalPairing = $tabList instanceof DOMElement
            && ($this->hasTabIdentity($element) || $this->hasTabIdentity($tabList));
        if ( count($controls) < 2 ) {
            return null;
        }
        // Keep working role/class and radio pairings; use explicit IDs when those do not match.
        if ( ! $this->panelsMatchControls($controls, $panels, $allowPositionalPairing) ) {
            if ( ! $tabList instanceof DOMElement ) {
                return null;
            }
            $named = $this->namedPanels($element, $tabList, array_column($controls, 'element'));
            if ( null === $named ) {
                return null;
            }
            [$panels, $panelHosts] = $named;
        }
        $siblings = $this->unconsumedSiblings($element, $tabList, isset($panelHosts[0]) ? array( $panelHosts[0] ) : $panels);
        if ( null === $siblings || ( array() !== $siblings['between'] && $context->mayLayOutChildren($element) ) ) {
            return null;
        }

        $labels = array();
        $activeIndex = null;
        foreach ( $controls as $index => $control ) {
            $label = $control['label'];
            if ( '' === trim(strip_tags($label)) ) {
                return null;
            }
            $labels[] = array( 'label' => $label );
            if ( $control['active'] ) {
                if ( $context->sourceElementStartsHidden($panels[$index]) ) {
                    return null;
                }
                if ( null !== $activeIndex ) {
                    return null;
                }
                $activeIndex = $index;
            }
        }
        if ( null === $activeIndex ) {
            return null;
        }
        foreach ( $controls as $index => $control ) {
            $labels[$index]['label'] = $this->labelHtml($control['element'], $context);
        }

        $fallbacks = array();
        $panelBlocks = array();
        foreach ( $panels as $index => $panel ) {
            $children = $converter->children($panel, $fallbacks, true);
            if ( array() === $children ) {
                return null;
            }
            $panelPresentation = $context->presentationAttributes($panel);
            // A source gap only spaces grid or flex items. On a tab panel left
            // in core's flow layout, blockGap would become child margins added
            // to the gap the source panel class still gives its grid.
            if ( in_array((string) ( $panelPresentation['layout']['type'] ?? 'default' ), array( 'default', 'constrained' ), true) ) {
                unset($panelPresentation['style']['spacing']['blockGap']);
                if ( empty($panelPresentation['style']['spacing']) ) {
                    unset($panelPresentation['style']['spacing']);
                }
                if ( empty($panelPresentation['style']) ) {
                    unset($panelPresentation['style']);
                }
            }
            // The tabs block shows and hides its panels itself, so a panel the
            // source rests hidden by a class carries the shown panel's display.
            $shownClass = $index === $activeIndex ? '' : $context->tabPanelShownClass($panel, $panels[$activeIndex]);
            if ( '' !== $shownClass ) {
                $panelPresentation['className'] = trim((string) ( $panelPresentation['className'] ?? '' ) . ' ' . $shownClass);
            }
            $panelBlocks[] = $this->createBlock->createBlock('core/tab-panel', array_filter(array_merge(
                $panelPresentation,
                array(
                    'anchor' => $this->trimmedAttribute($panel, 'id'),
                    'label' => $labels[$index]['label'],
                )
            ), static fn ($value): bool => '' !== $value), $children, $panel);
        }

        $tabListSource = $tabList ?? $element;
        $tabListAttributes = array( 'tabs' => $labels );
        if ( $tabList instanceof DOMElement ) {
            $tabListPresentation = $context->presentationAttributes($tabList);
            unset($tabListPresentation['anchor']);
            // core/tab-list saves bare buttons, so the source tab classes match
            // nothing; their look travels on the tab list.
            $tabListPresentation = $context->withTabTriggerLook($tabListPresentation, array_column($controls, 'element'), $activeIndex, $tabList);
            $tabListAttributes = array_merge($tabListPresentation, $tabListAttributes);
        }
        $ariaLabel = $this->trimmedAttribute($tabListSource, 'aria-label');
        if ( '' !== $ariaLabel ) {
            $tabListAttributes['ariaLabel'] = $ariaLabel;
        }

        // Wrappers around nothing but the panels become one core/tab-panels,
        // the innermost's own look winning where two of them set the same.
        $panelsAttributes = array();
        foreach ( $panelHosts as $host ) {
            $hostAttributes = array_diff_key($context->presentationAttributes($host), array( 'layout' => true, 'anchor' => true ));
            $classes = SourceDom::mergeClassNames((string) ( $panelsAttributes['className'] ?? '' ), (string) ( $hostAttributes['className'] ?? '' ));
            $panelsAttributes = array_replace_recursive($panelsAttributes, $hostAttributes);
            if ( '' !== $classes ) {
                $panelsAttributes['className'] = $classes;
            }
        }

        $wrapped = array() !== array_merge(...array_values($siblings));
        $tabsAttributes = $wrapped ? array() : $context->presentationAttributes($element);
        if ( null !== $activeIndex && 0 !== $activeIndex ) {
            $tabsAttributes['activeTabIndex'] = $activeIndex;
        }
        $tabs = $this->createBlock->createBlock('core/tabs', $tabsAttributes, array(
            $this->createBlock->createBlock('core/tab-list', $tabListAttributes, array(), $tabListSource),
            $this->createBlock->createBlock('core/tab-panels', $panelsAttributes, $panelBlocks, array() === $panelHosts ? null : $panelHosts[count($panelHosts) - 1]),
        ), $wrapped ? null : $element);
        if ( ! $wrapped ) {
            return new PatternRecognitionResult($tabs, $fallbacks);
        }

        // Siblings such as a heading before the tablist stay ordinary blocks
        // around the tabs; the container keeps its presentation.
        $blocks = array();
        foreach ( $siblings['leading'] as $sibling ) {
            $blocks[] = $converter->element($sibling, $fallbacks, true);
        }
        $between = array();
        foreach ( $siblings['between'] as $sibling ) {
            $between[] = $converter->element($sibling, $fallbacks, true);
        }
        $between = array_values(array_filter($between));
        // The editor resets a core/tabs that holds anything but its list and
        // panels, so what sits between them follows the block and is only
        // shown between them.
        $blocks[] = array() === $between
            ? $tabs
            : $this->createBlock->createBlock('core/group', array( 'className' => self::CONTENT_BETWEEN_CLASS ), array( $tabs, ...$between ));
        foreach ( $siblings['trailing'] as $sibling ) {
            $blocks[] = $converter->element($sibling, $fallbacks, true);
        }

        return new PatternRecognitionResult(
            $this->createBlock->createBlock('core/group', $context->presentationAttributes($element), array_values(array_filter($blocks)), $element),
            $fallbacks
        );
    }

    /**
     * Direct children the tabs do not consume. core/tabs renders its list
     * before its panels, so a sibling between the two can be shown there; one
     * among the panels, or below them and above the list, declines the
     * pattern, and so does another set of tabs between the two.
     *
     * @param list<DOMElement> $panels
     * @return array{leading: list<DOMElement>, between: list<DOMElement>, trailing: list<DOMElement>}|null
     */
    private function unconsumedSiblings(DOMElement $element, ?DOMElement $tabList, array $panels): ?array
    {
        $siblings = array( 'leading' => array(), 'between' => array(), 'trailing' => array() );
        if ( ! $tabList instanceof DOMElement ) {
            return $siblings;
        }
        $previous = null;
        $pending = array();
        foreach ( $this->directChildElements($element) as $child ) {
            if ( ! $child->isSameNode($tabList) && ! in_array($child, $panels, true) ) {
                $pending[] = $child;
                continue;
            }
            if ( null === $previous ) {
                $siblings['leading'] = $pending;
            } elseif ( array() !== $pending ) {
                if ( ! $previous->isSameNode($tabList) || array() !== array_filter($pending, $this->holdsTabs(...)) ) {
                    return null;
                }
                $siblings['between'] = $pending;
            }
            $previous = $child;
            $pending = array();
        }
        $siblings['trailing'] = $pending;

        return $siblings;
    }

    private function holdsTabs(DOMElement $element): bool
    {
        foreach ( array( $element, ...SourceDom::descendantElements($element) ) as $node ) {
            if ( in_array(strtolower($this->trimmedAttribute($node, 'role')), array( 'tablist', 'tab', 'tabpanel' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The one box beside the tablist that holds the panels, when the source
     * groups them, and the boxes inside it down to the one whose children they
     * are. Every child of that one must be a declared panel, so nothing in it
     * is lost when it becomes core/tab-panels.
     *
     * @return list<DOMElement> Outermost first; empty when there is no such box or more than one.
     */
    private function panelHostElements(DOMElement $element, DOMElement $tabList): array
    {
        $found = array();
        foreach ( $this->directChildElements($element) as $child ) {
            if ( $child->isSameNode($tabList) ) {
                continue;
            }
            $hosts = array( $child );
            $children = $this->directChildElements($child);
            while ( 1 === count($children) && 'tabpanel' !== strtolower($this->trimmedAttribute($children[0], 'role')) && ! SourceDom::hasDirectText($hosts[count($hosts) - 1]) ) {
                $hosts[] = $children[0];
                $children = $this->directChildElements($children[0]);
            }
            foreach ( $children as $candidate ) {
                if ( 'tabpanel' !== strtolower($this->trimmedAttribute($candidate, 'role')) ) {
                    continue 2;
                }
            }
            if ( array() === $children ) {
                continue;
            }
            if ( array() !== $found ) {
                return array();
            }
            $found = $hosts;
        }

        return $found;
    }

    private function tabListElement(DOMElement $element): ?DOMElement
    {
        foreach ( $this->directChildElements($element) as $child ) {
            if ( 'tablist' === strtolower($this->trimmedAttribute($child, 'role')) ) {
                return $child;
            }
        }

        return null;
    }

    /** @return list<array{label: string, target: string, active: bool, element: DOMElement}> */
    private function ariaControls(DOMElement $tabList): array
    {
        $controls = array();
        foreach ( $tabList->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && 'tab' === strtolower($this->trimmedAttribute($candidate, 'role')) ) {
                $controls[] = array(
                    'label' => $this->labelHtml($candidate),
                    'target' => $this->trimmedAttribute($candidate, 'aria-controls') ?: $this->trimmedAttribute($candidate, 'data-tab'),
                    'active' => 'true' === strtolower($this->trimmedAttribute($candidate, 'aria-selected')),
                    'element' => $candidate,
                );
            }
        }

        return $controls;
    }

    /** @return list<array{label: string, target: string, active: bool, element: DOMElement}> */
    private function radioControls(DOMElement $element): array
    {
        if ( ! SourceDom::hasClass($element, 'tabs') && ! $element->hasAttribute('data-tabs') ) {
            return array();
        }

        $labelsById = array();
        foreach ( $element->getElementsByTagName('label') as $label ) {
            if ( $label instanceof DOMElement && '' !== $this->trimmedAttribute($label, 'for') ) {
                $labelsById[$this->trimmedAttribute($label, 'for')] = $label;
            }
        }

        $controls = array();
        foreach ( $this->directChildElements($element) as $child ) {
            if ( 'input' !== strtolower($child->tagName) || 'radio' !== strtolower($this->trimmedAttribute($child, 'type')) ) {
                continue;
            }
            $id = $this->trimmedAttribute($child, 'id');
            if ( '' === $id || ! isset($labelsById[$id]) ) {
                return array();
            }
            $target = $this->trimmedAttribute($labelsById[$id], 'data-tab-target');
            $controls[] = array(
                'label' => $this->labelHtml($labelsById[$id]),
                'target' => '' !== $target ? $target : '.' . $id,
                'active' => $child->hasAttribute('checked'),
                'element' => $labelsById[$id],
            );
        }

        return $controls;
    }

    /** @return list<DOMElement> */
    private function panelElements(DOMElement $element): array
    {
        $panels = array();
        foreach ( $this->directChildElements($element) as $child ) {
            $role = strtolower($this->trimmedAttribute($child, 'role'));
            $class = strtolower($this->trimmedAttribute($child, 'class'));
            if ( 'tabpanel' === $role || preg_match('/(?:^|[\s_-])(?:tab-)?panel(?:$|[\s_-])/', $class) ) {
                $panels[] = $child;
            }
        }

        return $panels;
    }

    /**
     * Resolve one distinct panel ID per tab, in button order. Reuse only the
     * sibling and panel-only wrapper shapes the pattern can already preserve.
     *
     * @param list<DOMElement> $tabs
     * @return array{list<DOMElement>, list<DOMElement>}|null Panels and their hosts, outermost host first.
     */
    private function namedPanels(DOMElement $element, DOMElement $tabList, array $tabs): ?array
    {
        $panels = array();
        $parent = null;
        foreach ( $tabs as $tab ) {
            $id = $this->trimmedAttribute($tab, 'aria-controls');
            if ( '' === $id || isset($panels[$id]) || 1 !== count(SourceDom::tokens($id)) ) {
                return null;
            }
            $panel = $element->ownerDocument?->getElementById($id);
            if ( ! $panel instanceof DOMElement || $panel->isSameNode($tabList) ) {
                return null;
            }
            $parent ??= $panel->parentNode;
            if ( $panel->parentNode !== $parent ) {
                return null;
            }
            $panels[$id] = $panel;
        }

        $hosts = array();
        $childCount = count($panels);
        for ( $host = $parent; $host instanceof DOMElement; $host = $host->parentNode ) {
            if ( $host->isSameNode($element) ) {
                return array( array_values($panels), array_reverse($hosts) );
            }
            if ( $host->isSameNode($tabList) || SourceDom::hasDirectText($host) || $childCount !== count($this->directChildElements($host)) ) {
                return null;
            }
            $hosts[] = $host;
            $childCount = 1;
        }

        return null;
    }

    /**
     * @param list<array{target: string}> $controls
     * @param list<DOMElement> $panels
     */
    private function panelsMatchControls(array $controls, array $panels, bool $allowPositionalPairing): bool
    {
        if ( count($controls) !== count($panels) ) {
            return false;
        }
        foreach ( $controls as $index => $control ) {
            if ( ! $this->controlMatchesPanel($control['target'], $panels[$index], $allowPositionalPairing) ) {
                return false;
            }
        }

        return true;
    }

    /** With a context, an inline SVG icon is kept as the image object RichText holds; without, only text and markup. */
    private function labelHtml(DOMElement $element, ?PatternContext $context = null): string
    {
        $html = SourceDom::innerHtml($this->phrasingLabel($element));
        $html = $context?->buttonContext()?->materializeSvgImages($element, $html) ?? $html;
        $html = preg_replace('/<svg\b[^>]*>.*?<\/svg>/is', '', $html) ?? $html;
        $html = preg_replace('/<([a-z][a-z0-9]*)\b[^>]*\baria-hidden\s*=\s*(["\'])?true\2[^>]*>.*?<\/\1>/is', '', $html) ?? $html;

        return trim($html);
    }

    /**
     * The label without block boxes that hold all of it: core saves the label
     * inside a button, which takes phrasing content only. A box with a class
     * becomes a span, since the author may colour each label through it.
     */
    private function phrasingLabel(DOMElement $element): DOMElement
    {
        $children = $this->directChildElements($element);
        if ( 1 !== count($children) || 1 !== preg_match('/^(?:div|p|h[1-6])$/', strtolower($children[0]->tagName)) ) {
            return $element;
        }
        $inner = $this->phrasingLabel($children[0]);
        $class = $this->trimmedAttribute($children[0], 'class');
        $label = $element->cloneNode(false);
        $inline = '' === $class ? $label : $element->ownerDocument?->createElement('span');
        if ( ! $label instanceof DOMElement || ! $inline instanceof DOMElement ) {
            return $element;
        }
        foreach ( $inner->childNodes as $child ) {
            $inline->appendChild($child->cloneNode(true));
        }
        if ( '' !== $class ) {
            $inline->setAttribute('class', $class);
            $label->appendChild($inline);
        }

        return $label;
    }

    private function controlMatchesPanel(string $target, DOMElement $panel, bool $allowPositionalPairing): bool
    {
        if ( '' !== $target ) {
            if ( str_starts_with($target, '.') ) {
                return SourceDom::hasClass($panel, substr($target, 1));
            }
            return ltrim($target, '#') === $this->trimmedAttribute($panel, 'id');
        }

        return $allowPositionalPairing && '' === $this->trimmedAttribute($panel, 'id');
    }

    private function hasTabIdentity(DOMElement $element): bool
    {
        return 1 === preg_match('/(?:^|[\s_-])tabs?(?:$|[\s_-])/', strtolower($this->trimmedAttribute($element, 'class')))
            || $element->hasAttribute('data-tabs');
    }
}
