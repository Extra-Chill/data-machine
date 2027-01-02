<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\LayoutParticipation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDisclosureState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleAttributeMapper;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

final class AccordionPattern implements PatternRecognizerInterface
{
    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock
    ) {
    }

    use PatternDomHelpersTrait;

    public function recognize(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
    {
        $createBlock = $this->createBlock->createBlock(...);
        $converter = $context->recursiveConverter();
        $presentationAttributes = $context->presentationAttributes(...);
        $innerHtml = SourceDom::innerHtml(...);

        if ( null === $converter || $this->hasRuntimeHeavyDescendant($element) ) {
            return null;
        }

        $leadingElements = array();
        $itemElements = $this->accordionItemElements($element, $leadingElements);
        if ( array() === $itemElements ) {
            return null;
        }

        // A flex or grid wrapper lays the item container out as one item. Folding
        // the two would lay out the rows instead, so the container converts alone.
        // Neither can one block hold the padding of both on the same side.
        // Nor can one block be both the box and the flex or grid list inside it.
        $container = $itemElements[0]->parentNode;
        if ( $container instanceof DOMElement
            && $element->isSameNode($container->parentNode)
            && ( $this->isFlexOrGridItem($container, $context)
                || $this->displaysConflict($element, $container, $context)
                || array() !== array_intersect_key($this->paddedSides($element, $context), $this->paddedSides($container, $context)) )
            && array() !== $this->accordionItemElements($container)
        ) {
            return null;
        }

        $fallbacks = array();
        $items = array();
        foreach ( $itemElements as $child ) {
            $item = $this->accordionItem($child, $fallbacks, $innerHtml, $converter, $createBlock, $presentationAttributes, $context->accordionToggle(...), $context->labelDrawingMarkup(...), $context->accordionItemBox(...), $context->sourceElementStartsHidden(...), $context->accordionHeadingTypography(...), $context->logoContext());
            if ( null === $item ) {
                return null;
            }
            $items[] = $item;
        }

        // The item container may sit inside the recognized element (wrapper >
        // root > items). Both collapse into one block, so the root's classes
        // ride along with the wrapper's and root-scoped rules keep matching.
        $root = $itemElements[0]->parentNode;
        $rootClassName = $root instanceof DOMElement && ! $root->isSameNode($element)
            ? (string) ( $presentationAttributes($root)['className'] ?? '' )
            : '';
        $withRootClasses = static function (array $attributes) use ($rootClassName): array {
            $className = SourceDom::mergeClassNames((string) ( $attributes['className'] ?? '' ), $rootClassName);
            if ( '' !== $className ) {
                $attributes['className'] = $className;
            }
            return $attributes;
        };

        $attributes = array() === $leadingElements ? $withRootClasses($presentationAttributes($element)) : array();
        // core/accordion states the icon side for all its headings; it is set
        // only when every source row puts its icon before the label.
        $leftIcons = array_filter($items, static fn (array $item): bool => 'left' === ( $item['innerBlocks'][0]['attrs']['iconPosition'] ?? '' ));
        if ( count($leftIcons) === count($items) ) {
            $attributes['iconPosition'] = 'left';
        }
        // Core hides the icon for a whole accordion, so every row must draw its own.
        $ownIcons = array_filter($items, static fn (array $item): bool => false === ( $item['innerBlocks'][0]['attrs']['showIcon'] ?? true ));
        if ( count($ownIcons) === count($items) ) {
            $attributes['showIcon'] = false;
        }
        for ($node = $itemElements[0]->parentNode, $depth = 0; $node instanceof DOMElement && $depth < 8; $node = $node->parentNode, $depth++) {
            if ('true' === strtolower(SourceDom::attr($node, CaptureEvidence::EXCLUSIVE_DISCLOSURES))) {
                $attributes['autoclose'] = true;
                break;
            }
            if ($node->isSameNode($element)) break;
        }
        if ( array() === $leadingElements ) {
            return new PatternRecognitionResult(
                $createBlock('core/accordion', $attributes, $items, $element),
                $fallbacks
            );
        }

        // Leading siblings such as a group heading or intro stay ordinary
        // blocks before the accordion; the container keeps its presentation.
        $blocks = array();
        foreach ( $leadingElements as $leading ) {
            $block = $converter->element($leading, $fallbacks, true);
            if ( null !== $block ) {
                $blocks[] = $block;
            }
        }
        $blocks[] = $createBlock('core/accordion', $attributes, $items, null);

        return new PatternRecognitionResult(
            $createBlock('core/group', $withRootClasses($presentationAttributes($element)), $blocks, $element),
            $fallbacks
        );
    }

    /**
     * The sides the source pads at any viewport, keyed as in
     * CssValueInspector::expandBoxShorthand().
     *
     * @return array<int, true>
     */
    private function paddedSides(DOMElement $element, PatternContext $context): array
    {
        $sidesOf = array(
            'padding'              => array(0, 1, 2, 3),
            'padding-block'        => array(0, 2),
            'padding-inline'       => array(1, 3),
            'padding-top'          => array(0),
            'padding-block-start'  => array(0),
            'padding-right'        => array(1),
            'padding-inline-end'   => array(1),
            'padding-bottom'       => array(2),
            'padding-block-end'    => array(2),
            'padding-left'         => array(3),
            'padding-inline-start' => array(3),
        );
        $padded = array();
        foreach ( array_intersect_key($context->spacerAuthoredValues($element), $sidesOf) as $property => $values ) {
            foreach ( $values as $value ) {
                $value = trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value));
                $sizes = 'padding' === $property && CssValueInspector::hasPositionalSides($value)
                    ? CssValueInspector::expandBoxShorthand($value)
                    : array_fill_keys($sidesOf[$property], $value);
                foreach ( $sizes as $side => $size ) {
                    if ( CssValueInspector::isNonZero($size) ) {
                        $padded[$side] = true;
                    }
                }
            }
        }

        return $padded;
    }

    /** Whether the author gives the wrapper a `display` of its own that would replace the container's flex or grid. */
    private function displaysConflict(DOMElement $element, DOMElement $container, PatternContext $context): bool
    {
        return isset($context->spacerAuthoredValues($element)['display'])
            && array() !== array_intersect(
                array( 'flex', 'grid', 'inline-flex', 'inline-grid' ),
                array_map(CssValueInspector::comparable(...), $context->spacerAuthoredValues($container)['display'] ?? array())
            );
    }

    /** Follows `display:inherit` up, which makes a wrapper the flex or grid its own parent is. */
    private function isFlexOrGridItem(DOMElement $element, PatternContext $context): bool
    {
        for ( $item = $element; $item instanceof DOMElement; $item = $item->parentNode ) {
            if ( in_array($context->layoutParticipation($item)?->context, array( LayoutParticipation::FLEX_ITEM, LayoutParticipation::GRID_ITEM ), true) ) {
                return true;
            }
            $parent = $item->parentNode;
            if ( ! $parent instanceof DOMElement
                || ! in_array('inherit', array_map(CssValueInspector::comparable(...), $context->spacerAuthoredValues($parent)['display'] ?? array()), true)
            ) {
                return false;
            }
        }

        return false;
    }

    /** @param list<array<string, mixed>> $fallbacks */
    private function accordionItem(DOMElement $item, array &$fallbacks, callable $innerHtml, PatternTreeConverter $converter, callable $createBlock, callable $presentationAttributes, callable $accordionToggle, callable $labelDrawingMarkup, callable $accordionItemBox, callable $startsHidden, callable $headingTypography, ?LogoPatternContext $svgFallback): ?array
    {
        if ( ! $this->isAccordionItemElement($item) || $this->hasRuntimeHeavyDescendant($item) ) {
            return null;
        }

        $title = $this->titleElement($item);
        if ( ! $title instanceof DOMElement ) {
            return null;
        }

        // The label and toggle presentation come from the title's control;
        // ARIA state and the controlled panel come from the item itself when
        // the whole row is the disclosure control.
        $control = $this->disclosureControlElement($title);
        $stateControl = $this->isItemLevelDisclosure($item, $title) ? $item : $control;

        $panel = $this->panelElement($item, $stateControl);
        if ( null !== $panel && $panel->isSameNode($title) ) {
            return null;
        }

        $header = $this->headerRowElement($item, $title, $panel);
        $toggle = $accordionToggle($control, $header);
        if ( $panel instanceof DOMElement ) {
            if ( SourceDom::elementContains($panel, $title)
                || ! $this->itemContentIsCovered($item, $control, $panel, $header, $toggle['iconElements'])
            ) {
                return null;
            }

            // An unlinked read-more control beside an already visible body
            // does not establish a disclosure relationship; an inert panel
            // is closed content, not an already visible body.
            if ( 'details' !== strtolower($item->tagName)
                && ! SourceDom::hasClass($item, 'wp-block-accordion-item')
                && '' === $this->trimmedAttribute($stateControl, 'aria-controls')
                && ! $startsHidden($panel)
                && ! $panel->hasAttribute('inert')
            ) {
                return null;
            }
        }

        if ( '' === trim(strip_tags($this->disclosureLabelHtml($control, $innerHtml, $toggle['iconElements']))) ) {
            return null;
        }

        $concealed = $panel instanceof DOMElement && 'false' === strtolower($this->trimmedAttribute($stateControl, 'aria-expanded')) ? $this->revealPanelContent($panel) : array();
        $panelBlocks = $panel instanceof DOMElement
            ? $converter->children($panel, $fallbacks, true)
            : $converter->childrenWithoutTags($item, $fallbacks, array( 'summary' ));
        // The list can still turn out to be no accordion.
        foreach ( $concealed as list($wrapper, $style) ) {
            $wrapper->setAttribute('style', $style);
        }
        if ( array() === $panelBlocks && ! $panel instanceof DOMElement ) {
            return null;
        }

        $drawings = array();
        foreach ( $toggle['drawings'] as $drawing ) {
            $markup = 'svg' === strtolower($drawing->tagName) ? $labelDrawingMarkup($drawing) : '';
            if ( null !== $markup ) {
                $drawings[] = array( 'element' => $drawing, 'markup' => $markup );
            }
        }
        $titleHtml = $this->disclosureLabelHtml($control, $innerHtml, $toggle['iconElements'], $drawings);
        foreach ( $toggle['lostIcons'] as $lostIcon ) {
            if ( ! in_array($lostIcon, array_column($drawings, 'element'), true) ) {
                $svgFallback?->captureSvgFallback($lostIcon, $fallbacks);
            }
        }

        // core saves the toggle button with a fixed class and no others, so the
        // source trigger's own box — the vertical padding that gives every row
        // its height — is carried on the heading as a marker instead. A
        // source-proved vector icon rides in block metadata: core saves a fixed
        // `+` icon slot, and the theme renders the actual SVG into it. The
        // source header row is offered too: when the row, not the control,
        // holds the end icon (an item-level control beside a bare heading),
        // that icon is the one carried.
        $headingAttrs = array_filter(array(
            'title' => $titleHtml,
            'level' => $this->headingLevel($title),
            'style' => $headingTypography($control),
            // Core saves an `<hN>` for every heading. A title that was not
            // one is marked, so author rules for that tag do not reach it.
            'className' => SourceDom::mergeClassNames(
                $toggle['className'],
                1 === preg_match('/^h[1-6]$/i', $title->tagName) ? '' : SourceBlockAttributeProjector::SYNTHETIC_HEADING_CLASS
            ),
            'iconPosition' => $toggle['iconPosition'] ?? '',
            'showIcon' => $toggle['drawsOwnIcon'] ? false : '',
            'metadata' => '' !== $toggle['iconSvg'] ? array('blocksEngineIcon' => $toggle['iconSvg']) : '',
        ), static fn ($value): bool => '' !== $value && array() !== $value);

        return $createBlock('core/accordion-item', array_filter(array_merge($this->withItemBox($presentationAttributes($item), $accordionItemBox($item)), array(
            'openByDefault' => $this->isOpen($item, $stateControl, $panel) ? true : '',
        )), static fn ($value): bool => '' !== $value), array(
            $createBlock('core/accordion-heading', $headingAttrs, array(), $title),
            $createBlock('core/accordion-panel', $panel instanceof DOMElement ? $this->openPanelPresentation($panel, $presentationAttributes) : array(), $panelBlocks, $panel),
        ), $item);
    }

    /**
     * The item's resolved padding and border as core/accordion-item style
     * attributes; anything the source already states inline keeps its value.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, string> $box
     * @return array<string, mixed>
     */
    private function withItemBox(array $attributes, array $box): array
    {
        if ( array() === $box ) {
            return $attributes;
        }
        $mapped = ( new StyleAttributeMapper() )->map($box, static fn (string $value): string => $value);
        $style = ArrayField::array($mapped, 'style');
        $style = array_intersect_key($style, array_flip(array('spacing', 'border')));
        if ( isset($style['spacing']) && is_array($style['spacing']) ) {
            $style['spacing'] = array_intersect_key($style['spacing'], array_flip(array('padding')));
        }
        $style = array_filter($style, static fn ($value): bool => array() !== $value);
        if ( array() === $style ) {
            return $attributes;
        }
        $existing = ArrayField::array($attributes, 'style');
        $attributes['style'] = array_replace_recursive($style, $existing);

        return $attributes;
    }

    /**
     * The source header row of an item: the outermost element around the
     * title that stays inside the item and does not contain the panel.
     */
    private function headerRowElement(DOMElement $item, DOMElement $title, ?DOMElement $panel): DOMElement
    {
        $row = $title;
        for ( $node = $title->parentNode; $node instanceof DOMElement && ! $node->isSameNode($item); $node = $node->parentNode ) {
            if ( $panel instanceof DOMElement && SourceDom::elementContains($node, $panel) ) {
                break;
            }
            $row = $node;
        }

        return $row;
    }

    /**
     * Presentation of a disclosure panel in its open state.
     *
     * Native core/accordion owns the open/closed state: it opens a panel by
     * removing its `hidden` attribute and never touches classes. A captured
     * panel records its open-state class list, so the panel is presented with
     * that list and the capture's closed-state-only classes (e.g. a Tailwind
     * `hidden`) are dropped; otherwise the panel would stay invisible when its
     * item opens. Applies whether the control is item-level or a title button.
     *
     * @return array<string, mixed>
     */
    private function openPanelPresentation(DOMElement $panel, callable $presentationAttributes): array
    {
        $openAttribute = CaptureEvidence::DISCLOSURE_OPEN_PREFIX . 'class';
        if ( ! $panel->hasAttribute($openAttribute) ) {
            return $presentationAttributes($panel);
        }

        $hadClass = $panel->hasAttribute('class');
        $sourceClass = $panel->getAttribute('class');
        $panel->setAttribute('class', $this->openClassList($panel));
        try {
            return $presentationAttributes($panel);
        } finally {
            if ( $hadClass ) {
                $panel->setAttribute('class', $sourceClass);
            } else {
                $panel->removeAttribute('class');
            }
        }
    }

    /** The panel's source classes with closed-only classes swapped for the recorded open-state list. */
    private function openClassList(DOMElement $panel): string
    {
        $tokens = static fn (string $value): array => array_values(array_filter(SourceDom::tokens($value), static fn (string $t): bool => '' !== $t));
        $open = $tokens($panel->getAttribute(CaptureEvidence::DISCLOSURE_OPEN_PREFIX . 'class'));
        $closed = $tokens($panel->getAttribute(CaptureEvidence::DISCLOSURE_CLOSED_PREFIX . 'class'));
        $closedOnly = array_diff($closed, $open);

        $classes = array_values(array_diff($tokens($panel->getAttribute('class')), $closedOnly));
        foreach ( $open as $class ) {
            if ( ! in_array($class, $classes, true) ) {
                $classes[] = $class;
            }
        }
        return implode(' ', $classes);
    }

    /**
     * The container's accordion items. Non-item siblings may lead a single
     * contiguous run of items (a group heading or intro); they are returned
     * through $leading. Non-items between or after items are not allowed.
     *
     * @param list<DOMElement> $leading
     * @return list<DOMElement>
     */
    private function accordionItemElements(DOMElement $element, array &$leading = array()): array
    {
        $signalRoots = array( $element );
        $children = $this->directChildElements($element);
        // Do not descend into a lone item's heading and panel as though they
        // were sibling items. A singleton needs stronger proof than a group.
        $candidates = $children;
        while ( 1 === count($candidates) ) {
            if ( $this->isCapturedSingleDisclosure($element, $candidates[0]) ) {
                return $candidates;
            }
            $candidates = $this->directChildElements($candidates[0]);
        }
        if ( 1 === count($children) ) {
            $signalRoots[] = $children[0];
            $nested = $this->directChildElements($children[0]);
            if ( count($nested) >= 2 ) {
                $children = $nested;
            }
        }

        $items = $this->itemRun($children, $signalRoots);
        if ( array() !== $items ) {
            return $items;
        }

        $offset = 0;
        while ( $offset < count($children) && ! $this->isAccordionItemElement($children[ $offset ]) ) {
            $offset++;
        }
        if ( 0 === $offset ) {
            return array();
        }
        // Native <details> already map 1:1 to core/details, so a heading-led
        // run of them stays as authored; only scripted disclosures need the
        // accordion to keep their collapsed state.
        $run = array_slice($children, $offset);
        foreach ( $run as $child ) {
            if ( 'details' === strtolower($child->tagName) ) {
                return array();
            }
        }
        $items = $this->itemRun($run, $signalRoots);
        if ( array() !== $items ) {
            $leading = array_slice($children, 0, $offset);
        }

        return $items;
    }

    /**
     * @param list<DOMElement> $children
     * @param list<DOMElement> $signalRoots
     * @return list<DOMElement>
     */
    private function itemRun(array $children, array $signalRoots): array
    {
        if ( $this->allDisclosureItemElements($children) ) {
            return $children;
        }

        foreach ( $signalRoots as $root ) {
            if ( $this->hasAccordionSignal($root) && $this->allAccordionItemElements($children) ) {
                return $children;
            }
        }

        return array();
    }

    /** A lone item needs both an author container signal and a captured toggle. */
    private function isCapturedSingleDisclosure(DOMElement $root, DOMElement $item): bool
    {
        $title = $this->titleElement($item);
        if ( ! $title instanceof DOMElement || ! $this->isAccordionItemElement($item) ) {
            return false;
        }

        $control = $this->isItemLevelDisclosure($item, $title) ? $item : $this->disclosureControlElement($title);
        if ( ! $control->hasAttribute(CaptureEvidence::COMPONENT_DISCLOSURE) ) {
            return false;
        }

        // Only containers on the path to the recognized root count; an item
        // class or a nested panel must not supply the independent author signal.
        $hasSignal = false;
        for ( $node = $item->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            $hasSignal = $hasSignal || $this->hasAccordionSignal($node);
            if ( $node->isSameNode($root) ) {
                return $hasSignal;
            }
        }

        return false;
    }

    private function hasAccordionSignal(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        $class = strtolower($this->trimmedAttribute($element, 'class'));
        $role = strtolower($this->trimmedAttribute($element, 'role'));

        return str_contains($class, 'accordion')
            || str_contains($class, 'faq')
            || 'accordion' === $role
            || in_array($tagName, array( 'section', 'div', 'ul', 'ol' ), true) && str_contains(strtolower($this->trimmedAttribute($element, 'aria-label')), 'faq');
    }

    /**
     * @param list<DOMElement> $elements
     */
    private function allDisclosureItemElements(array $elements): bool
    {
        if ( count($elements) < 2 ) {
            return false;
        }

        $hasNonNativeDisclosure = false;
        foreach ( $elements as $element ) {
            if ( 'details' === strtolower($element->tagName) ) {
                continue;
            }

            $title = $this->titleElement($element);
            if ( ! $title instanceof DOMElement
                || ! ( $this->isDisclosureTitle($title) || $this->isItemLevelDisclosure($element, $title) )
                || $this->isDialogTriggerItem($element, $title)
            ) {
                return false;
            }
            $hasNonNativeDisclosure = true;
        }

        return $hasNonNativeDisclosure;
    }

    /**
     * @param list<DOMElement> $elements
     */
    private function allAccordionItemElements(array $elements): bool
    {
        if ( count($elements) < 2 ) {
            return false;
        }

        foreach ( $elements as $element ) {
            if ( ! $this->isAccordionItemElement($element) ) {
                return false;
            }
        }

        return true;
    }

    private function isAccordionItemElement(DOMElement $element): bool
    {
        if ( 'details' === strtolower($element->tagName) ) {
            return true;
        }
        // A container of disclosure items (an FAQ group under its own
        // heading) is an accordion of its own, not one item of an outer one.
        if ( $this->containsDisclosureItemRun($element) ) {
            return false;
        }

        $title = $this->titleElement($element);
        if ( $title instanceof DOMElement && $this->isDialogTriggerItem($element, $title) ) {
            return false;
        }

        $class = strtolower($this->trimmedAttribute($element, 'class'));
        if ( str_contains($class, 'item')
            || str_contains($class, 'accordion')
            || str_contains($class, 'faq')
            || str_contains($class, 'question')
        ) {
            return true;
        }

        return $title instanceof DOMElement && ( $this->isDisclosureTitle($title) || $this->isItemLevelDisclosure($element, $title) );
    }

    private function containsDisclosureItemRun(DOMElement $element): bool
    {
        $disclosures = 0;
        foreach ( $this->directChildElements($element) as $child ) {
            if ( 'details' === strtolower($child->tagName) ) {
                continue;
            }
            $title = $this->titleElement($child);
            if ( $title instanceof DOMElement
                && ( $this->isDisclosureTitle($title) || $this->isItemLevelDisclosure($child, $title) )
                && ! $this->isDialogTriggerItem($child, $title)
                && 2 <= ++$disclosures
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the item element itself is the disclosure control: the whole row
     * is clickable, so the item carries `aria-controls` naming a panel it
     * contains. Applies only when the title has no control of its own, so a
     * title-level control keeps deciding state and panel as before.
     */
    private function isItemLevelDisclosure(DOMElement $item, DOMElement $title): bool
    {
        if ( $this->isDisclosureTitle($title) ) {
            return false;
        }

        $controlledId = $this->trimmedAttribute($item, 'aria-controls');
        if ( '' === $controlledId ) {
            return false;
        }

        foreach ( $item->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && $candidate->getAttribute('id') === $controlledId ) {
                return ! SourceDom::elementContains($candidate, $title);
            }
        }

        return false;
    }

    /** Buttons that each open a dialog can sit side by side without being the rows of an accordion. */
    private function isDialogTriggerItem(DOMElement $item, DOMElement $title): bool
    {
        $control = $this->isItemLevelDisclosure($item, $title) ? $item : $this->disclosureControlElement($title);

        return $this->opensDialog($control, $this->panelElement($item, $control));
    }

    private function isDisclosureTitle(DOMElement $title): bool
    {
        $tagName = strtolower($title->tagName);

        if ( 'summary' === $tagName || $title->hasAttribute('aria-expanded') || $title->hasAttribute('aria-controls') ) {
            return true;
        }

        // WAI-ARIA APG canonical accordion markup puts the toggle's ARIA
        // state on an interior control (typically <button>), not on the
        // heading itself: <h3><button aria-expanded aria-controls>...</button></h3>.
        // A heading that wraps such a control is still a disclosure title.
        return preg_match('/^h[1-6]$/', $tagName) === 1
            && $this->headingDisclosureControlElement($title) instanceof DOMElement;
    }

    /**
     * Whether a descendant of a heading is the disclosure control it wraps:
     * a <button>, or any element carrying aria-expanded/aria-controls.
     */
    private function isHeadingDisclosureControlCandidate(DOMElement $element): bool
    {
        return 'button' === strtolower($element->tagName)
            || $element->hasAttribute('aria-expanded')
            || $element->hasAttribute('aria-controls');
    }

    /**
     * The actual toggle control for a title element: itself, if it already
     * carries the disclosure semantics, otherwise the descendant control a
     * heading wraps (e.g. the <button> inside an <h3>). ARIA state, the
     * controlled panel id, and the visible label all belong to this
     * element, not the heading wrapper.
     */
    private function disclosureControlElement(DOMElement $title): DOMElement
    {
        $tag = strtolower($title->tagName);
        if ( in_array($tag, array('button', 'summary'), true) || $title->hasAttribute('aria-expanded') || $title->hasAttribute('aria-controls') ) {
            return $title;
        }

        // A styled title container can wrap the actual button just as a heading
        // can. Use its inner label; core/accordion-heading supplies its own
        // button, and copying the outer control would save nested buttons.
        return $this->headingDisclosureControlElement($title) ?? $title;
    }

    private function headingDisclosureControlElement(DOMElement $heading): ?DOMElement
    {
        foreach ( $heading->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && $this->isHeadingDisclosureControlCandidate($candidate) ) {
                return $candidate;
            }
        }

        return null;
    }

    private function titleElement(DOMElement $item): ?DOMElement
    {
        foreach ( $this->directChildElements($item) as $child ) {
            $title = $this->asTitleElement($child);
            if ( $title instanceof DOMElement ) {
                return $title;
            }

            if ( ! in_array(strtolower($child->tagName), array( 'div', 'span', 'header' ), true) ) {
                continue;
            }

            foreach ( $this->directChildElements($child) as $grandchild ) {
                $title = $this->asTitleElement($grandchild);
                if ( $title instanceof DOMElement ) {
                    return $title;
                }
            }
        }

        return null;
    }

    private function asTitleElement(DOMElement $element): ?DOMElement
    {
        $tagName = strtolower($element->tagName);
        if ( 'summary' === $tagName || 'button' === $tagName || preg_match('/^h[1-6]$/', $tagName) ) {
            return $element;
        }

        if ( $this->isDisclosureTitle($element) ) {
            return $element;
        }

        $class = strtolower($this->trimmedAttribute($element, 'class'));
        if ( str_contains($class, 'title') || str_contains($class, 'heading') || str_contains($class, 'question') || str_contains($class, 'trigger') ) {
            return $element;
        }

        return null;
    }

    private function panelElement(DOMElement $item, DOMElement $title): ?DOMElement
    {
        $controlledId = $this->trimmedAttribute($title, 'aria-controls');
        $parent = $title->parentNode;
        if ( '' !== $controlledId && $parent instanceof DOMElement ) {
            foreach ( $parent->getElementsByTagName('*') as $candidate ) {
                if ( $candidate instanceof DOMElement && 'true' === strtolower($candidate->getAttribute(CaptureEvidence::LOCAL_DISCLOSURE)) && $candidate->getAttribute('id') === $controlledId ) {
                    return $candidate;
                }
            }
        }
        $controlled = SourceDom::controlledPanel($title, $item);
        if ( $controlled instanceof DOMElement ) {
            return $controlled;
        }

        $siblings = array();
        foreach ( $this->directChildElements($item) as $child ) {
            if ( $child->isSameNode($title) ) {
                continue;
            }

            $class = strtolower($this->trimmedAttribute($child, 'class'));
            $role = strtolower($this->trimmedAttribute($child, 'role'));
            if ( 'region' === $role || str_contains($class, 'panel') || str_contains($class, 'content') || str_contains($class, 'body') || str_contains($class, 'answer') ) {
                return $child;
            }
            $siblings[] = $child;
        }

        // A stateful toggle's only sibling is the panel it expands.
        if ( 1 === count($siblings) && $title->parentNode === $item && $title->hasAttribute('aria-expanded') ) {
            return $siblings[0];
        }

        return null;
    }

    /**
     * Wrappers may surround the title and panel, but cannot hide unrelated
     * content. Only a header's disclosure glyph is replaced by core's icon.
     *
     * @param list<DOMElement> $carriedIcons Source elements core's icon slot paints.
     */
    private function itemContentIsCovered(DOMElement $node, DOMElement $title, DOMElement $panel, DOMElement $header, array $carriedIcons): bool
    {
        if ( $node->isSameNode($title) || $node->isSameNode($panel) || in_array($node, $carriedIcons, true) ) {
            return true;
        }

        $tag = strtolower($node->tagName);
        if ( in_array($tag, array( 'script', 'style', 'template' ), true) ) {
            return true;
        }
        $isHeaderIcon = SourceDom::elementContains($header, $node)
            && preg_match('/(?:^|[\\s_-])icon(?:$|[\\s_-])/i', $node->getAttribute('class'))
            && preg_match('/^[\\s+−–—×✕⌄⌃›‹❯❮]+$/u', $node->textContent)
            && 0 === $node->getElementsByTagName('*')->length;
        if ( $isHeaderIcon ) {
            return true;
        }
        // Graphics and media can render without any text descendants.
        if ( in_array($tag, array( 'img', 'svg', 'picture', 'video', 'audio', 'canvas', 'iframe', 'object', 'embed', 'hr' ), true)
            || 'img' === strtolower($node->getAttribute('role'))
        ) {
            return false;
        }
        foreach ( $node->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return false;
            }
            if ( $child instanceof DOMElement && ! $this->itemContentIsCovered($child, $title, $panel, $header, $carriedIcons) ) {
                return false;
            }
        }

        return true;
    }

    private function headingLevel(DOMElement $title): int
    {
        return preg_match('/^h([1-6])$/', strtolower($title->tagName), $matches) ? (int) $matches[1] : 3;
    }

    private function isOpen(DOMElement $item, DOMElement $title, ?DOMElement $panel): bool
    {
        if ( $item->hasAttribute('open') || 'true' === strtolower($this->trimmedAttribute($title, 'aria-expanded')) ) {
            return true;
        }

        foreach ( array_filter(array( $item, $title, $panel )) as $element ) {
            if ( $element instanceof DOMElement && array() !== array_intersect(SourceDisclosureState::OPEN_CLASSES, SourceDom::tokens(strtolower($this->trimmedAttribute($element, 'class')))) ) {
                return true;
            }
        }

        return false;
    }

}
