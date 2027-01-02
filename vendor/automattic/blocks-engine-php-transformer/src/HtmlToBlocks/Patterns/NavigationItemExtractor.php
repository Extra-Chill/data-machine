<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\NavigationLabelNormalizer;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RouteStateProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\HiddenStateResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NavigationStyleProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\InertScaffoldingSuppressor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use DOMElement;

/**
 * Lowers source menu items and records their native block correspondence.
 *
 * @internal
 */
final class NavigationItemExtractor
{
    private NavigationDiscovery $discovery;
    private NavigationResponsiveProjection $responsive;
    private NavigationToggleRecognizer $toggleRecognizer;
    private ?SourceBlockCreator $createBlock;

    /** The active recognition, saved and restored by NavigationPattern around recursive conversion. */
    public ?PatternContext $recognitionContext = null;

    public static function forRecognition(
        NavigationDiscovery $discovery,
        NavigationResponsiveProjection $responsive,
        NavigationToggleRecognizer $toggleRecognizer,
        ?SourceBlockCreator $createBlock
    ): self {
        $items = new self();
        $items->discovery = $discovery;
        $items->responsive = $responsive;
        $items->toggleRecognizer = $toggleRecognizer;
        $items->createBlock = $createBlock;
        return $items;
    }

    public const BLOCK_LEVEL_LABEL_TAGS = 'address|article|aside|blockquote|div|dl|fieldset|figcaption|figure|footer|form|h[1-6]|header|hr|main|nav|ol|p|pre|section|table|ul';

    public const LINK_COLOR_CLASS_PREFIX = 'blocks-engine-navigation-link-color-';

    public const CURRENT_COLOR_CLASS_PREFIX = 'blocks-engine-navigation-current-color-';

    public const LINK_COLOR_STATE_CLASS_PREFIX = 'blocks-engine-navigation-link-color-states-';

    /**
     * A menu can keep a hidden "More" item for links a script moves there when
     * the row runs out of room. With no label of its own and only destinations
     * its visible siblings already have, it holds nothing for native navigation.
     */
    private function isHiddenNavigationOverflowCopy(DOMElement $item, DOMElement $list, ?NavigationPatternContext $navigationContext): bool
    {
        if ( 'li' !== strtolower($item->tagName) ) {
            return false;
        }
        $style = strtolower(preg_replace('/\s+/', '', SourceDom::attr($item, 'style')) ?? '');
        if ( ! $item->hasAttribute('hidden') && ! str_contains($style, 'display:none')
            && ! ( $navigationContext?->isHiddenAtReferenceViewport($item) ?? false ) ) {
            return false;
        }
        $visible = array();
        foreach ( $list->childNodes as $sibling ) {
            if ( $sibling instanceof DOMElement && ! $sibling->isSameNode($item) ) {
                foreach ( $sibling->getElementsByTagName('a') as $anchor ) {
                    $visible[SourceDom::attr($anchor, 'href')] = true;
                }
            }
        }
        $copies = 0;
        foreach ( $item->getElementsByTagName('a') as $anchor ) {
            // The script's "More" button opens the copies and goes nowhere itself.
            if ( ! $this->discovery->hasListAncestor($anchor, $item) && ($this->toggleRecognizer->recognize($anchor)?->placeholderAnchor ?? false) ) {
                continue;
            }
            if ( ! $this->discovery->hasListAncestor($anchor, $item) || ! isset($visible[SourceDom::attr($anchor, 'href')]) ) {
                return false;
            }
            $copies++;
        }
        return 0 < $copies;
    }

    /**
     * Source markup kept whole. A menu inside it serves every route from one
     * shared header, so it is saved at rest and the served route restores its
     * current item.
     *
     * @return array<string, mixed>
     */
    private function retainedMarkupBlock(DOMElement $element, callable $createBlock, ?NavigationPatternContext $navigationContext): array
    {
        $copy = $element->cloneNode(true);
        assert($copy instanceof DOMElement);
        $navigationContext?->session()->reusableComponentState()->withRestingNavigationEvidence($element, $copy);
        RouteStateProjector::withRestingNavigation($copy);
        foreach ( array( $copy, ...iterator_to_array($copy->getElementsByTagName('*'), false) ) as $node ) {
            $node->removeAttribute(RouteStateProjector::CURRENT_SOURCES_ATTRIBUTE);
        }

        return $createBlock('core/html', array( 'content' => SourceDom::outerHtml($copy) ), array(), $element);
    }

    /**
     * Whether chrome is the captured dialog opener of the element's only other
     * child, a dialog panel retained as raw markup because it owns its close
     * control. The pair is one opener/panel unit that only renders together.
     */
    private function opensRetainedSiblingDialog(DOMElement $chrome, DOMElement $element): bool
    {
        $key = trim(SourceDom::attr($chrome, CaptureEvidence::DIALOG_TRIGGER));
        if ( '' === $key ) {
            return false;
        }
        $panel = null;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! $child->isSameNode($chrome) ) {
                if ( null !== $panel ) {
                    return false;
                }
                $panel = $child;
            } elseif ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return false;
            }
        }

        return $panel instanceof DOMElement
            && $key === trim(SourceDom::attr($panel, CaptureEvidence::DIALOG_PANEL))
            && $this->discovery->containsDialogCloseTarget($panel);
    }

    /**
     * @param list<DOMElement>|null $directAnchors Collects, for the caller's
     *        one-to-one check, each direct anchor that became an item of its own.
     * @return array<int, array<string, mixed>>
     */
    public function navigationBlocks(DOMElement $element, callable $presentationAttributes, callable $innerHtml, callable $createBlock, ?NavigationPatternContext $navigationContext = null, bool $allowsDescriptiveChrome = false, bool $itemsAreVouched = false, ?array &$directAnchors = null, ?array &$listItems = null): array
    {
        // List items reach $listItems only when this call yields blocks, so a
        // list or submenu that converts partly and is then given up leaves no
        // record of items that never render as navigation items.
        $collected = array();
        $blocks = $this->navigationBlocksUnbuffered($element, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $allowsDescriptiveChrome, $itemsAreVouched, $directAnchors, $collected);
        if ( array() !== $blocks && null !== $listItems ) {
            array_push($listItems, ...$collected);
        }
        return $blocks;
    }

    /**
     * @param list<DOMElement> $collected Source list items converted so far by this call.
     * @return array<int, array<string, mixed>>
     */
    private function navigationBlocksUnbuffered(DOMElement $element, callable $presentationAttributes, callable $innerHtml, callable $createBlock, ?NavigationPatternContext $navigationContext = null, bool $allowsDescriptiveChrome = false, bool $itemsAreVouched = false, ?array &$directAnchors = null, array &$collected = array()): array
    {
        $blocks = array();
        $hasListBackedMenu = false;
        $currentPageRun = MenuVocabulary::isCurrentPageLinkRun($element);
        $allowsDescriptiveChrome = $allowsDescriptiveChrome || $this->discovery->hasSubmenuSignal($element);
        // A caller that has already established structurally that this element IS
        // the nav's link cluster vouches for its direct anchors. The class
        // vocabulary cannot do it: it splits on non-alphanumerics, so `navlinks`
        // is a single token matching neither `nav` nor `links`, and amber-ember's
        // whole menu became paragraphs on that spelling alone.
        $allowsDirectItems = $itemsAreVouched || $allowsDescriptiveChrome || 'nav' === strtolower($element->tagName) || $this->discovery->hasNavigationSignal($element) || $this->discovery->hasSubmenuSignal($element) || in_array(strtolower($element->tagName), array( 'ul', 'ol' ), true);
        if ( in_array(strtolower($element->tagName), array( 'ul', 'ol' ), true) ) {
            return $this->navigationBlocksFromList($element, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $collected);
        }

        // Each sibling list owns a separate layout box and selector scope.
        // Flattening them cannot preserve those boxes, even when their item
        // rules happen to agree. Let recursion convert each list as a menu.
        $listCount = 0;
        $onlyLists = true;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( in_array(strtolower($child->tagName), array( 'ul', 'ol' ), true) ) {
                    ++$listCount;
                } else {
                    $onlyLists = false;
                }
            } elseif ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                $onlyLists = false;
            }
        }
        if ( $onlyLists && $listCount > 1 ) {
            return array();
        }

        $insideMenuPanel = $navigationContext?->session()->navigationProjectionState()->isInsideReplacedMenuPanel($element) ?? false;
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }

            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }

            if ( $insideMenuPanel && $child instanceof DOMElement && NavigationDiscovery::isMenuPanelChrome($child)
                && ! ($navigationContext?->runtimeIslands()?->isRuntimeDomTarget($child) ?? false) ) {
                continue;
            }

            if ( $currentPageRun && $child instanceof DOMElement && 'a' !== strtolower($child->tagName) && 0 === $child->getElementsByTagName('a')->length ) {
                continue;
            }

            if ( $child instanceof DOMElement && $hasListBackedMenu && $this->isInertNavigationSupportChild($child, $element, $navigationContext) ) {
                continue;
            }

            if ( $child instanceof DOMElement && $this->discovery->isSectionLabelElement($child) ) {
                continue;
            }

            // A button bound to a projected dialog is an independent control,
            // not chrome that the navigation may skip or flatten.
            if ( $child instanceof DOMElement && 'button' === strtolower($child->tagName) && SourceDom::isBoundCapturedDialogTrigger($child) ) {
                return array();
            }

            if ( $child instanceof DOMElement && $this->discovery->shouldSkipNavigationChild($child, $element, $navigationContext) ) {
                continue;
            }

            if ( $child instanceof DOMElement && $this->discovery->isNavigationChromeElement($child) ) {
                // A captured dialog kept as raw markup still needs the opener
                // beside it: dropping the opener as chrome would leave the
                // retained dialog with nothing on the page to open it.
                if ( $this->opensRetainedSiblingDialog($child, $element) ) {
                    return array( $this->retainedMarkupBlock($element, $createBlock, $navigationContext) );
                }
                if ( $this->discovery->containsDialogCloseTarget($child) ) {
                    $blocks[] = $this->retainedMarkupBlock($child, $createBlock, $navigationContext);
                    continue;
                }
                if ( ($navigationContext?->runtimeIslands()?->isRuntimeDomTarget($child) ?? false)
                    && ! $this->discovery->isInertOverlayNavigationChrome($child)
                    && ! $hasListBackedMenu
                    // The native responsive overlay takes over its source opener,
                    // including script-addressed toggles before the first list.
                    && ! ( ($this->toggleRecognizer->recognize($child)?->localChrome ?? false)
                        && ! $this->hasCapturedExistingPanel($element)
                        && $navigationContext->holdsNavigationToggle($element, $child)
                        && 'mobile' === $this->responsive->overlayMenu($element, $navigationContext) ) ) {
                    return array();
                }
                continue;
            }

            if ( $child instanceof DOMElement && 'a' === strtolower($child->tagName) && '' !== $this->anchorLabel($child, $innerHtml) ) {
                if ( ! $allowsDirectItems ) {
                    return array();
                }
                // A submenu card's picture link shows its picture, not the
                // picture's alternative text beside the card's own title.
                $pictureLink = '' === trim($child->textContent ?? '') && SourceDom::hasAncestorTag($child, array( 'li' ))
                    && $this->discovery->hasSiblingToSameDestination($child)
                    ? $this->imageLabelledLinkBlock($child, $child, $presentationAttributes, $createBlock, $navigationContext) : null;
                $blocks[] = $pictureLink ?? $this->navigationLinkBlock($child, $presentationAttributes, $innerHtml, $createBlock, $child, $navigationContext);
                if ( null !== $directAnchors ) {
                    $directAnchors[] = $child;
                }
                continue;
            }

            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array( 'ul', 'ol' ), true) ) {
                $listBlocks = $this->navigationBlocksFromList($child, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $collected);
                if ( array() === $listBlocks ) {
                    return array();
                }
                $blocks = array_merge($blocks, $listBlocks);
                $hasListBackedMenu = true;
                continue;
            }

            // A device's copy of a menu can keep the box of an item whose link
            // it leaves out (an account link). That box shows nothing.
            if ( $child instanceof DOMElement && 'nav' === strtolower($element->tagName) && ($navigationContext?->isEmptyMenuChild($child) ?? false) ) {
                continue;
            }

            if ( $child instanceof DOMElement ) {
                if ( $hasListBackedMenu ) {
                    // Once a list established the menu, a sibling wrapper is
                    // support only when the explicit inert proof above accepts
                    // it. Promoting an ambiguous companion would silently add
                    // its meaningful content to the menu.
                    return array();
                }
                if ( ! $allowsDirectItems ) {
                    return array();
                }

                $block = $this->navigationBlockFromItem($child, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $collected);
                if ( null !== $block ) {
                    $blocks[] = $block;
                    continue;
                }

                if ( $this->discovery->isNavigationWrapperElement($child) ) {
                    // Preserve the caller's structural proof through menu wrappers.
                    // Otherwise an extra carrier makes its links depend on class
                    // vocabulary and bypasses current-item normalization. A dropdown
                    // button independently proves that this wrapper is a menu row.
                    $wrappedAnchors = null;
                    $wrappedBlocks = $this->navigationBlocks($child, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $allowsDescriptiveChrome, $allowsDirectItems || $this->discovery->hasButtonDropdownChild($child), $wrappedAnchors, $collected);
                    if ( array() !== $wrappedBlocks ) {
                        $blocks = array_merge($blocks, $this->withFlattenedWrapperVisibility($wrappedBlocks, $child, $navigationContext));
                        continue;
                    }
                }

                if ( $allowsDescriptiveChrome && ! $this->containsNavigationAnchor($child, $innerHtml) ) {
                    continue;
                }
            }

            return array();
        }

        return $blocks;
    }

    /**
     * Properties a flattened wrapper may state and still hand to each of its
     * items unchanged: its visibility, the packing of its (now per-item)
     * children, and inherited text presentation. Anything that paints or sizes
     * the wrapper's own box would be repeated once per item.
     */
    private const FLATTENED_WRAPPER_DISTRIBUTABLE_PROPERTIES = array(
        'display', 'visibility', 'align-items', 'align-content', 'justify-content', 'justify-items', 'place-items',
        'place-content', 'gap', 'row-gap', 'column-gap', 'flex-direction', 'flex-wrap', 'flex-flow', 'list-style',
        'list-style-type', 'color', 'font', 'font-family', 'font-size', 'font-style', 'font-weight', 'line-height',
        'letter-spacing', 'text-transform', 'text-decoration', 'text-align', 'white-space', 'cursor', 'transition',
    );

    /**
     * A link run wrapper core/navigation flattens into the menu takes its
     * responsive visibility with it: `.nav-links{display:none}` at a
     * breakpoint hides those links while the brand and CTA beside them stay.
     * Each item replacing the wrapper carries a carrier class its author
     * rules project onto, so they hide exactly those items where they hid
     * the wrapper. Only
     * a wrapper the cascade hides at some viewport, and whose rules state
     * nothing a per-item copy would repeat (a box, a background), qualifies.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @return array<int, array<string, mixed>>
     */
    public function withFlattenedWrapperVisibility(array $blocks, DOMElement $wrapper, ?NavigationPatternContext $navigationContext): array
    {
        // Whether the flattened wrapper's visibility is restated per item is WrapperDecision's (#7471).
        $decision = WrapperDecision::flattenedNavigationWrapper(
            null !== $navigationContext,
            fn (): bool => $navigationContext->styleResolver()->conditionalStyle()->isDisplayNoneAtEveryViewport($wrapper),
            fn (): array => $navigationContext->styleResolver()->conditionalStyle()->authorDeclaredValuesAtAnyViewport($wrapper, null),
            static fn (string $property, array $values): bool => self::isDistributableWrapperDeclaration($property, $values),
            fn (): string => $navigationContext->recordFlattenedWrapperSubject($wrapper)
        );
        $className = $decision['className'];
        if ( '' === $className && null !== $navigationContext && 'undistributable_declaration' === $decision['disposition']->reason ) {
            $className = $this->restateFlattenedWrapperDisplay($wrapper, $navigationContext);
        }
        if ( '' === $className ) {
            return $blocks;
        }
        foreach ( $blocks as &$block ) {
            if ( 'core/navigation-link' === ( $block['blockName'] ?? '' ) || 'core/navigation-submenu' === ( $block['blockName'] ?? '' ) ) {
                $block['attrs'] = $this->responsive->withClassName(ArrayField::array($block, 'attrs'), $className);
            }
        }
        unset($block);

        return $blocks;
    }

    /**
     * A wrapper whose rules also size or paint its box (a mobile drawer's
     * `display:grid;grid-template-columns:1fr 1fr;margin-top:10px`) cannot
     * have those rules repeated once per item. Its display still decides
     * whether its links render at all, so only that is restated on the
     * items: `none` where the source hides the wrapper, and core's own item
     * display where it shows it. No other wrapper declaration is copied (#7867).
     */
    private function restateFlattenedWrapperDisplay(DOMElement $wrapper, NavigationPatternContext $navigationContext): string
    {
        $projection = $navigationContext->sourceTargetProjection();
        $path = $wrapper->getNodePath() ?? '';
        if ( null === $projection || '' === $path ) {
            return '';
        }
        $display = $navigationContext->styleResolver()->conditionalStyle()->declaredPresentation($wrapper, 'display');
        $item = static function (string $value): string {
            $important = CssValueInspector::isImportant($value) ? '!important' : '';
            $value = strtolower(trim(preg_replace('/!\s*important\s*$/i', '', $value) ?? $value));

            return ( 'none' === $value ? 'display:none' : 'display:flex' ) . $important;
        };
        $marker = 'blocks-engine-navigation-wrapper-display-' . substr(hash('sha256', SourceDom::elementSelector($wrapper) . "\0" . $path), 0, 12);
        // Outranks core's `.wp-block-navigation .wp-block-navigation-item{display:flex}`.
        $target = ':root .wp-block-navigation .wp-block-navigation-item.' . $marker;
        $source = SourceDom::elementSelector($wrapper);
        if ( '' !== $display->base() ) {
            $projection->record($source, $target, $item($display->base()));
        }
        foreach ( $display->conditional() as $queries => $value ) {
            $projection->record($source, $target, $item($value), explode('{', (string) $queries));
        }

        return $marker;
    }

    /**
     * Whether a wrapper declaration repeats harmlessly on each item: a
     * distributable property, a custom property, or a reset (`margin:0`,
     * `border:0 solid`) that leaves the box unpainted and unsized.
     *
     * @param list<string> $values
     */
    private static function isDistributableWrapperDeclaration(string $property, array $values): bool
    {
        if ( str_starts_with($property, '--') || in_array($property, self::FLATTENED_WRAPPER_DISTRIBUTABLE_PROPERTIES, true)
            || in_array($property, array( 'box-sizing', 'border-color', 'outline-color' ), true) ) {
            return true;
        }
        if ( 1 !== preg_match('/^(?:margin|padding|border|outline)(?:-[a-z-]+)?$/', $property) ) {
            return false;
        }
        foreach ( $values as $value ) {
            $value = strtolower(trim(preg_replace('/!\s*important\s*$/i', '', $value) ?? $value));
            if ( 1 !== preg_match('/^(?:0(?:px|em|rem|%)?|none)(?:\s+(?:0(?:px|em|rem|%)?|none|solid|dashed|dotted|double|currentcolor))*$/', $value) ) {
                return false;
            }
        }

        return true;
    }

    /** Reused resting panels still depend on the capture runtime's wiring. */
    private function hasCapturedExistingPanel(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && $descendant->hasAttribute(CaptureEvidence::EXISTING_PANEL) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * A list-backed menu can carry direct support nodes that cannot render. A
     * neutral wrapper is equally safe only when every descendant is hidden from
     * assistive technology and cannot receive focus or navigate anywhere.
     */
    private function isInertNavigationSupportChild(DOMElement $element, DOMElement $navigation, ?NavigationPatternContext $navigationContext): bool
    {
        if ( ($navigationContext?->runtimeIslands()?->isRuntimeDomTarget($element) ?? false)
            && '' === trim($element->textContent ?? '')
            && 0 === $element->childElementCount
        ) {
            return true;
        }

        if ( null === $navigationContext ) {
            return false;
        }

        $style = strtolower($navigationContext->resolvedStyle($element));
        // The resolved style is the base cascade. A base `display:none` that a
        // media query lifts still renders at some viewport, so it is content,
        // not support: only display hidden everywhere proves the sibling inert,
        // unless it holds the navigation's recognized toggle (a mirrored jump
        // menu), which the native responsive navigation supersedes.
        $declarations = SourceDeclarations::parse($style);
        $declared = static fn (string $property): string => CssValueInspector::declared($declarations, $property);
        $displayHidden = 'none' === $declared('display')
            && ( $navigationContext->styleResolver()->conditionalStyle()->isDisplayNoneAtEveryViewport($element)
                || $navigationContext->holdsNavigationToggle($navigation, $element) );
        if ( $displayHidden
            || 'hidden' === $declared('visibility')
            || (
                in_array($declared('position'), array( 'absolute', 'fixed' ), true)
                && 'hidden' === $declared('overflow')
                && $this->responsive->resolvedStyleDeclaresFamily($style, 'clip')
            )
        ) {
            return true;
        }

        return $this->discovery->isInertNavigationSupportWrapper($element);
    }

    /**
     * A null navigation context is a dry run: callers that only ask whether a
     * list yields items walk it without projecting or recording anything.
     *
     * @return array<int, array<string, mixed>>
     */
    public function navigationBlocksFromList(DOMElement $list, callable $presentationAttributes, callable $innerHtml, callable $createBlock, ?NavigationPatternContext $navigationContext = null, ?array &$listItems = null): array
    {
        $blocks = array();
        $collected = array();
        $previousItem = null;
        foreach ( $list->childNodes as $item ) {
            if ( XML_COMMENT_NODE === $item->nodeType ) {
                continue;
            }

            if ( XML_TEXT_NODE === $item->nodeType && '' === trim($item->textContent ?? '') ) {
                continue;
            }

            if ( $item instanceof DOMElement && ( $this->discovery->isNavigationChromeElement($item)
                || $this->discovery->isHiddenNavigationOverflowControl($item)
                || $this->isHiddenNavigationOverflowCopy($item, $list, $navigationContext) ) ) {
                continue;
            }

            if ( ! $item instanceof DOMElement ) {
                return array();
            }
            if ( in_array(strtolower($item->tagName), array( 'ul', 'ol' ), true) ) {
                // A list misnested directly in a list stays a sibling of the
                // item before it in the DOM and renders as that item's child
                // menu, so it nests under that item as a submenu.
                $parent = array() === $blocks ? null : $blocks[ count($blocks) - 1 ];
                if ( ! $previousItem instanceof DOMElement
                    || ! in_array($parent['blockName'] ?? '', array( 'core/navigation-link', 'core/navigation-submenu' ), true) ) {
                    return array();
                }
                $nested = $this->navigationBlocksFromList($item, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $collected);
                if ( array() === $nested ) {
                    return array();
                }
                array_pop($blocks);
                $blocks[] = $createBlock('core/navigation-submenu', $parent['attrs'] ?? array(), array_merge($parent['innerBlocks'] ?? array(), $nested), $previousItem);
                continue;
            }
            if ( 'li' !== strtolower($item->tagName) ) {
                // Malformed but common authored menus put a link wrapper directly
                // in the list. Only a navigation landmark vouches for this shape;
                // ordinary content lists must keep their native conversion. Use
                // the same item lowering and selector projection as an li so its
                // box styles (notably auto margins) stay on Core's rendered item.
                $landmark = $list->parentNode;
                while ( $landmark instanceof DOMElement && ! in_array(strtolower($landmark->tagName), array( 'nav', 'main', 'article', 'section' ), true) ) {
                    $landmark = $landmark->parentNode;
                }
                $link = $this->discovery->soleMeaningfulChild($item);
                if ( ! $landmark instanceof DOMElement || 'nav' !== strtolower($landmark->tagName)
                    || ! in_array(strtolower($item->tagName), array( 'div', 'span' ), true) ) {
                    return array();
                }
                if ( ! $link instanceof DOMElement || 'a' !== strtolower($link->tagName) ) {
                    // A submenu can group its links in column wrappers beside
                    // its list items. Core renders one list per submenu, so the
                    // grouped links join it in source order.
                    $columnAnchors = null;
                    $columnBlocks = SourceDom::hasAncestorTag($list, array( 'li' )) && $this->discovery->isNavigationWrapperElement($item)
                        ? $this->navigationBlocks($item, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, false, true, $columnAnchors, $collected)
                        : array();
                    if ( array() === $columnBlocks ) {
                        return array();
                    }
                    array_push($blocks, ...$this->withFlattenedWrapperVisibility($columnBlocks, $item, $navigationContext));
                    $previousItem = null;
                    continue;
                }
            }

            $wrappedList = $this->discovery->toggleWrappedList($item);
            if ( null !== $wrappedList ) {
                $wrappedBlocks = $this->navigationBlocksFromList($wrappedList, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $collected);
                if ( array() === $wrappedBlocks ) {
                    return array();
                }
                array_push($blocks, ...$wrappedBlocks);
                continue;
            }

            $groupLists = $this->discovery->unlabelledGroupLists($item);
            if ( null !== $groupLists ) {
                foreach ( $groupLists as $groupList ) {
                    $groupBlocks = $this->navigationBlocksFromList($groupList, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $collected);
                    if ( array() === $groupBlocks ) {
                        // A group whose items cannot lower — it holds a
                        // paragraph, a form, anything that is not a menu
                        // item — still owns that content. Declining the whole
                        // menu leaves every element to the native list path
                        // that renders it instead of discarding it.
                        return array();
                    }
                    array_push($blocks, ...$groupBlocks);
                }
                continue;
            }

            $block = $this->navigationBlockFromItem($item, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $collected);
            if ( null === $block ) {
                // An item whose only content is a nameless image link — the
                // centred logo of a header menu — is not a reason to reject the
                // whole menu: it stays a navigation item at its source position,
                // labelled by the image itself.
                $block = $this->navigationImageLinkBlock($item, $presentationAttributes, $createBlock, $navigationContext);
                if ( null !== $block ) {
                    $collected[] = $item;
                }
            }
            if ( null === $block ) {
                $block = $this->socialLinksItemBlock($item);
            }
            if ( null === $block ) {
                return array();
            }

            $blocks[] = $block;
            $previousItem = $item;
        }

        if ( null !== $listItems ) {
            array_push($listItems, ...$collected);
        }

        return $blocks;
    }

    /**
     * Lower a menu item that holds only a row of social profile icons to
     * core/social-links.
     *
     * Header menus often end with an item that holds the site's social icons
     * (`<li><div><a href="https://instagram.com/…"><svg/></a>…</div></li>`).
     * The item is not one link, so it used to reject the whole list, and every
     * menu link fell back to loose paragraphs or buttons with no menu for the
     * owner to edit. Core's navigation block accepts core/social-links as one
     * of its items and renders it inside its own list item, so the row stays
     * in place and the rest of the list stays one menu. Only neutral sole-child
     * wrappers may sit between the item and the row; anything else still
     * declines the item.
     *
     * @return array<string, mixed>|null
     */
    private function socialLinksItemBlock(DOMElement $item): ?array
    {
        if ( null === $this->recognitionContext || null === $this->createBlock ) {
            return null;
        }
        $row = $this->discovery->soleMeaningfulChild($item);
        while ( $row instanceof DOMElement && ! SocialLinksPattern::hasSocialRowCandidate($row) ) {
            $row = in_array(strtolower($row->tagName), array( 'div', 'span' ), true) ? $this->discovery->soleMeaningfulChild($row) : null;
        }
        if ( ! $row instanceof DOMElement ) {
            return null;
        }
        $block = ( new SocialLinksPattern($this->createBlock) )->recognize($row, $this->recognitionContext)?->block();

        return 'core/social-links' === ( $block['blockName'] ?? null ) ? $block : null;
    }

    /**
     * Lower a menu item whose only content is an image link with no accessible
     * name to a navigation link labelled by that image.
     *
     * `anchorLabel()` has nothing to read on `<a href="/"><img src="logo.png"></a>`
     * — no text, no `aria-label`/`title`, no image `alt` — so the item declines
     * the text-labelled lowering and used to reject the whole list, leaving the
     * menu to groups that keep each route's `active` state and so are never
     * shared between routes. The item stays the list item the authored menu
     * rules address: core renders it as an `<li>` carrying the item's classes,
     * and RichText carries the `<img>` as its inline image object in the label.
     * A `<picture>`'s `<source>` candidates are not kept, since a navigation
     * label carries only the `<img>`; its own `src` is the rendered fallback.
     * Anything else — a second element beside the image, a link that drives an
     * in-page control — still declines the item.
     *
     * @param callable(DOMElement): array<string, mixed> $presentationAttributes
     * @param callable(string, array<string, mixed>, array<int, array<string, mixed>>, ?DOMElement): array<string, mixed> $createBlock
     * @return array<string, mixed>|null
     */
    private function navigationImageLinkBlock(DOMElement $item, callable $presentationAttributes, callable $createBlock, ?NavigationPatternContext $navigationContext): ?array
    {
        $anchor = $this->discovery->primaryNavigationAnchor($item);

        return $anchor instanceof DOMElement ? $this->imageLabelledLinkBlock($item, $anchor, $presentationAttributes, $createBlock, $navigationContext) : null;
    }

    /**
     * A navigation link labelled by the one image its anchor holds.
     *
     * @param callable(DOMElement): array<string, mixed> $presentationAttributes
     * @param callable(string, array<string, mixed>, array<int, array<string, mixed>>, ?DOMElement): array<string, mixed> $createBlock
     * @return array<string, mixed>|null
     */
    private function imageLabelledLinkBlock(DOMElement $item, DOMElement $anchor, callable $presentationAttributes, callable $createBlock, ?NavigationPatternContext $navigationContext): ?array
    {
        if ( ! SourceDom::navigatesToDestination($anchor) ) {
            return null;
        }

        $brand = $this->singleUnnamedBrandImage($anchor);
        if ( null === $brand || '' === trim(SourceDom::attr($brand['image'], 'src')) ) {
            return null;
        }

        $image = $brand['image']->cloneNode(false);
        if ( ! $image instanceof DOMElement ) {
            return null;
        }
        foreach ( array( 'loading', 'decoding', 'fetchpriority', 'srcset', 'sizes' ) as $attribute ) {
            $image->removeAttribute($attribute);
        }
        $label = SourceDom::safeFallbackHtml($image);
        if ( ! str_starts_with($label, '<img') ) {
            return null;
        }

        $linkAttrs = $this->navigationItemAttributes($item, $anchor, null, array(
            'label' => $label,
            'url'   => SourceDom::safeNavigationUrl($anchor->hasAttribute('href') ? $anchor->getAttribute('href') : ''),
            'kind'  => 'custom',
        ), $presentationAttributes, $navigationContext);

        return $createBlock('core/navigation-link', $linkAttrs, array(), $anchor);
    }

    /**
     * The one unnamed image an anchor is built from, through the transparent
     * carriers that may sit between a link and its media: a `<picture>`, a
     * `<source>` beside it, or a presentation wrapper. Anything else the anchor
     * holds is content the brand carrying cannot represent. A named image never
     * reaches here — `anchorLabel()` has already turned its alt text into a
     * navigation link's label.
     *
     * @return array{image: DOMElement, picture: ?DOMElement}|null
     */
    private function singleUnnamedBrandImage(DOMElement $anchor): ?array
    {
        $images = array();
        foreach ( $anchor->getElementsByTagName('img') as $image ) {
            if ( $image instanceof DOMElement ) {
                $images[] = $image;
            }
        }
        if ( 1 !== count($images) ) {
            return null;
        }

        $image = $images[0];
        foreach ( $anchor->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement ) {
                continue;
            }
            if ( ! in_array(strtolower($descendant->tagName), array( 'picture', 'source', 'img', 'span', 'div' ), true) ) {
                return null;
            }
        }
        // Every carrier between the anchor and the image must be one of the
        // transparent tags above, so the walk stops at the anchor itself.
        for ( $node = $image->parentNode; $node instanceof DOMElement && ! $node->isSameNode($anchor); $node = $node->parentNode ) {
            if ( ! in_array(strtolower($node->tagName), array( 'picture', 'span', 'div' ), true) ) {
                return null;
            }
        }

        $parent = $image->parentNode;
        $picture = $parent instanceof DOMElement && 'picture' === strtolower($parent->tagName) ? $parent : null;

        return array( 'image' => $image, 'picture' => $picture );
    }

    /** A menu needs at least one link whose content is not just an image. */
    public function hasOnlyImageLinks(DOMElement $element): bool
    {
        $links = $element->getElementsByTagName('a');
        if ( 0 === $links->length ) {
            return false;
        }
        foreach ( $links as $link ) {
            if ( ! $link instanceof DOMElement
                || '' !== trim($link->textContent ?? '')
                || null === $this->singleUnnamedBrandImage($link) ) {
                return false;
            }
        }

        return true;
    }

    public function navigationBlockFromItem(DOMElement $element, callable $presentationAttributes, callable $innerHtml, callable $createBlock, ?NavigationPatternContext $navigationContext = null, ?array &$listItems = null): ?array
    {
        $block = $this->navigationBlockFromListItem($element, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $listItems);
        if ( null !== $block && null !== $listItems ) {
            // core renders this `<li>` as its own navigation item; the author
            // selector projector addresses it through core's item class.
            $listItems[] = $element;
        }
        return $block;
    }

    /** @return array<string, mixed>|null */
    private function navigationBlockFromListItem(DOMElement $element, callable $presentationAttributes, callable $innerHtml, callable $createBlock, ?NavigationPatternContext $navigationContext = null, ?array &$listItems = null): ?array
    {
        $jumpMenu = $this->discovery->jumpSelectItem($element);
        if ( null !== $jumpMenu ) {
            $children = array();
            foreach ( $jumpMenu['options'] as $option ) {
                $children[] = $createBlock('core/navigation-link', array( 'label' => $option['label'], 'url' => $option['url'], 'kind' => 'custom' ), array(), $option['element']);
            }
            // The select has no destination of its own, so core opens the
            // submenu on activation, as the source opened its option list.
            $navigationContext?->recordSubmenuDisclosure($element, null, null, false);
            $attrs = $this->navigationItemAttributes($element, $jumpMenu['select'], null, array( 'label' => $jumpMenu['label'], 'kind' => 'custom' ), $presentationAttributes, $navigationContext);
            $resets = $navigationContext?->formControlTextResets($jumpMenu['select']) ?? '';
            if ( '' !== $resets && isset($attrs['metadata']['blocksEngineNavigationAnchor']) ) {
                $style = (string) ($attrs['metadata']['blocksEngineNavigationAnchor']['style'] ?? '');
                $attrs['metadata']['blocksEngineNavigationAnchor']['style'] = $resets . ('' === $style ? '' : ';' . $style);
            }
            if ( null !== $jumpMenu['indicator'] ) {
                // The source's own glyph stays beside the label, where its
                // rules place it; core's icon would draw a second indicator.
                $indicator = $jumpMenu['indicator'];
                $typography = $navigationContext?->indicatorTypography($indicator, $jumpMenu['select']) ?? '';
                $attrs['label'] .= '<span class="' . htmlspecialchars(trim($indicator->getAttribute('class')), ENT_QUOTES) . '"' . ('' === $typography ? '' : ' style="' . htmlspecialchars($typography, ENT_QUOTES) . '"') . ' aria-hidden="true">' . htmlspecialchars(trim($indicator->textContent ?? ''), ENT_QUOTES) . '</span>';
                $navigationContext?->recordSubmenuIndicator($element);
            }
            return $createBlock('core/navigation-submenu', $attrs, $children, $element);
        }

        $buttonMenu = $this->discovery->buttonDropdownItem($element);
        if ( null !== $buttonMenu ) {
            $clusterAnchors = null;
            $children = $this->navigationBlocks($buttonMenu['cluster'], $presentationAttributes, $innerHtml, $createBlock, $navigationContext, true, false, $clusterAnchors, $listItems);
            if ( array() !== $children ) {
                // A button has no destination of its own, so the submenu has no url
                // and core opens it on activation.
                $button = $buttonMenu['button'];
                $attrs = $this->navigationItemAttributes($element, $button, $buttonMenu['cluster'], array( 'label' => $buttonMenu['label'], 'kind' => 'custom' ), $presentationAttributes, $navigationContext);
                if ($button->hasAttribute(CaptureEvidence::DIALOG_TRIGGER)) {
                    $icon = $navigationContext?->submenuButtonArtwork($button) ?? '';
                    if ('' !== $icon) {
                        $attrs['metadata']['blocksEngineNavigationAnchor']['submenuIcon'] = $icon;
                        $marker = $navigationContext->submenuIconGeometryMarker($element, $button, $buttonMenu['cluster']);
                        if ('' !== $marker) $attrs['className'] = trim(($attrs['className'] ?? '') . ' ' . $marker);
                    }
                }
                return $createBlock('core/navigation-submenu', $attrs, $children, $element);
            }
        }

        $anchor = $this->discovery->primaryNavigationAnchor($element);
        $siblingLabel = null;
        if ( ! $anchor instanceof DOMElement || '' === $this->anchorLabel($anchor, $innerHtml, $navigationContext) ) {
            $siblingLabel = $this->submenuSiblingLabel($element, $innerHtml, $navigationContext);
            $anchor = $siblingLabel;
        }
        if ( ! $anchor instanceof DOMElement || '' === $this->anchorLabel($anchor, $innerHtml, $navigationContext) ) {
            return null;
        }

        $submenuBlocks = array();
        $titleLink = null;
        foreach ( $this->discovery->submenuContainers($element, $anchor) as $submenuContainer ) {
            $submenuAnchors = null;
            $titled = null === $siblingLabel ? $this->discovery->titledSubmenuPanel($submenuContainer, $anchor) : null;
            if ( null !== $titled ) {
                // The title list only restates the toggle as a link to the
                // section; core's submenu parent carries that destination.
                $titleLink = $titled['title'];
                $submenuContainer = $titled['list'];
            }
            $children = $this->navigationBlocks($submenuContainer, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, true, false, $submenuAnchors, $listItems);
            if ( array() === $children ) {
                // A candidate child menu still owns its content when native
                // recognition declines it. Do not reduce the enclosing wrapper
                // to its primary anchor and silently discard that inventory.
                return null;
            }
            foreach ( $children as $submenuBlock ) {
                $submenuBlocks[] = $submenuBlock;
            }
        }

        if ( array() !== $submenuBlocks ) {
            if ( null === $siblingLabel && ( 1 !== count($this->anchorsExcludingSubmenus($element, $anchor)) || $this->holdsTextOutsideAnchor($element, $anchor) ) ) {
                return null;
            }

            $submenuAttrs = array(
                'label' => null !== $siblingLabel && 'a' !== strtolower($anchor->tagName) && !$anchor->hasAttribute('aria-haspopup')
                    ? trim(preg_replace('/\s+/', ' ', $this->discovery->visibleText($anchor)) ?? '')
                    : $this->anchorLabel($anchor, $innerHtml, $navigationContext),
                'url'   => SourceDom::safeNavigationUrl(null !== $titleLink ? $titleLink->getAttribute('href') : ($anchor->hasAttribute('href') ? $anchor->getAttribute('href') : '')),
                'kind'  => 'custom',
            );
            if ( null !== $siblingLabel && '' === $submenuAttrs['url'] ) {
                unset($submenuAttrs['url']);
            }
            $submenuContainer = $this->discovery->submenuContainers($element, $anchor)[0] ?? null;
            return $createBlock('core/navigation-submenu', $this->navigationItemAttributes($element, $anchor, $submenuContainer, $submenuAttrs, $presentationAttributes, $navigationContext), $submenuBlocks, $element);
        }

        if ( 1 !== count($this->anchorsExcludingSubmenus($element, $anchor))
            || ( null === $siblingLabel && $this->holdsTextOutsideAnchor($element, $anchor) ) ) {
            return null;
        }

        return $this->navigationLinkBlock($anchor, $presentationAttributes, $innerHtml, $createBlock, $element, $navigationContext);
    }

    /**
     * Whether a menu item shows words or numbers outside its one anchor.
     *
     * An item becomes a navigation link (or submenu parent) that holds only
     * its anchor's label; anything else the item renders is dropped. A row
     * that lists an index and a year beside its linked title
     * (`<div><span>1.</span><a>Title</a><span>2026</span></div>`) is a
     * listing, not a menu item, and reducing it to the title loses content.
     * Declining the item leaves the whole landmark to ordinary block
     * conversion, which keeps every part and the row layout.
     *
     * What a menu item legitimately keeps beside its anchor does not count:
     * its submenu, its toggle and other navigation chrome, controls, text
     * hidden from sight or from assistive technology (icon-font ligatures),
     * and glyph-only indicators or separators (no letter or digit).
     */
    private function holdsTextOutsideAnchor(DOMElement $item, DOMElement $anchor): bool
    {
        $excluded = $this->discovery->submenuContainers($item, $anchor);
        $stack = array( $item );
        while ( null !== ( $node = array_pop($stack) ) ) {
            foreach ( $node->childNodes as $child ) {
                if ( XML_TEXT_NODE === $child->nodeType ) {
                    if ( 1 === preg_match('/[\p{L}\p{N}]/u', $child->textContent ?? '') ) {
                        return true;
                    }
                    continue;
                }
                if ( ! $child instanceof DOMElement || $child->isSameNode($anchor) ) {
                    continue;
                }
                foreach ( $excluded as $container ) {
                    if ( $child->isSameNode($container) ) {
                        continue 2;
                    }
                }
                if ( in_array(strtolower($child->tagName), array( 'a', 'button', 'input', 'select', 'textarea', 'label', 'script', 'style', 'template' ), true)
                    || $child->hasAttribute('hidden')
                    || 'true' === strtolower(trim($child->getAttribute('aria-hidden')))
                    || 1 === preg_match('/(?:^|[\s_-])(?:visually-hidden|sr-only|screen-reader-only|screen-reader-text)(?:$|[\s_-])/', strtolower($child->getAttribute('class')))
                    || $this->discovery->isNavigationChromeElement($child) ) {
                    continue;
                }
                $stack[] = $child;
            }
        }

        return false;
    }

    public function navigationLinkBlock(DOMElement $anchor, callable $presentationAttributes, callable $innerHtml, callable $createBlock, ?DOMElement $item = null, ?NavigationPatternContext $navigationContext = null): array
    {
        // An empty anchor (a CSS-painted dot or swatch) is named only by its
        // `aria-label`/`title`. core/navigation-link renders nothing without a
        // label and paints the label it has, so keep that name read but not
        // painted, as a text-less button does.
        $hiddenName = $this->emptyAnchorName($anchor);
        $linkAttrs = $this->navigationItemAttributes($item ?? $anchor, $anchor, null, array(
            'label' => '' !== $hiddenName ? SourceDom::visuallyHiddenLabel($hiddenName) : $this->anchorLabel($anchor, $innerHtml, $navigationContext),
            'url'   => SourceDom::safeNavigationUrl($anchor->hasAttribute('href') ? $anchor->getAttribute('href') : ''),
            'kind'  => 'custom',
        ), $presentationAttributes, $navigationContext);
        // core/navigation-link has nowhere to store an anchor's inline icon:
        // carry it as anchor presentation so the runtime renders it before the
        // label. An icon-only anchor hides its label (the accessible name); a
        // leading icon beside visible text keeps the label painted.
        $iconMarker = $navigationContext?->linkIconMarker($anchor) ?? '';
        $artwork = '' === $iconMarker || (isset($linkAttrs['metadata']['blocksEngineNavigationAnchor']) && $anchor->firstElementChild instanceof DOMElement && 'svg' === strtolower($anchor->firstElementChild->tagName))
            ? ($navigationContext?->navigationAnchorArtwork($anchor) ?? array()) : array();
        if (array() !== $artwork) {
            $linkAttrs['metadata']['blocksEngineNavigationAnchor'] = ($linkAttrs['metadata']['blocksEngineNavigationAnchor'] ?? array()) + $artwork;
        }
        else {
            $marker = $iconMarker;
            $linkAttrs = $this->responsive->withClassName($linkAttrs, $marker);
        }
        if ('' !== trim($anchor->getAttribute('aria-label')) && '' === trim($anchor->textContent ?? '') && (array() !== $artwork || '' !== $iconMarker)) {
            $linkAttrs['label'] = SourceDom::visuallyHiddenLabel(html_entity_decode(strip_tags($linkAttrs['label']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return $createBlock('core/navigation-link', $linkAttrs, array(), $anchor);
    }

    /**
     * Record the direct anchors whose source positions map one-to-one onto the
     * emitted items: every item came from a direct anchor child of the element
     * that becomes the navigation block, and every element child of that
     * element is one of them. Core then wraps each in a list item of its own
     * at the same position, so a structural pseudo-class authored on the
     * anchor can move onto that item. A heading, a toggle, a separator, a
     * hoisted brand anchor, a wrapper around the anchors, or a list beside
     * them breaks that mapping, and the projector then leaves the authored
     * selector as it is.
     *
     * @param array<int, array<string, mixed>> $links
     * @param list<DOMElement> $directAnchors
     */
    private function recordOneToOneDirectAnchors(array $links, array $directAnchors, NavigationPatternContext $navigationContext): void
    {
        if ( array() === $directAnchors || count($links) !== count($directAnchors) ) {
            return;
        }
        $parent = $directAnchors[0]->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return;
        }
        foreach ( $directAnchors as $anchor ) {
            if ( ! $anchor->parentNode instanceof DOMElement || ! $parent->isSameNode($anchor->parentNode) ) {
                return;
            }
        }
        $elementChildren = 0;
        foreach ( $parent->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                ++$elementChildren;
            }
        }
        if ( $elementChildren !== count($directAnchors) ) {
            return;
        }
        foreach ( $directAnchors as $anchor ) {
            $navigationContext->session()->authorSelectorProjectionState()->markNavigationSource($anchor, AuthorSelectorProjectionState::NAVIGATION_ANCHOR);
        }
    }

    /**
     * Record the source elements the emitted navigation renders as something
     * other than themselves (see AuthorSelectorProjectionState::NAVIGATION_*),
     * once the navigation block is certain to be emitted: re-parented direct
     * anchors, list items rendered as core's items, and a source list that is
     * itself the element the block stands in for.
     *
     * @param array<int, array<string, mixed>> $links
     * @param list<DOMElement> $directAnchors
     * @param list<DOMElement> $listItems
     */
    public function recordNavigationSources(array $links, array $directAnchors, array $listItems, DOMElement $navigationSource, NavigationPatternContext $navigationContext): void
    {
        $this->recordOneToOneDirectAnchors($links, $directAnchors, $navigationContext);
        $this->recordNavigationListItems($listItems, $navigationContext);
        if ( in_array(strtolower($navigationSource->tagName), array( 'ul', 'ol' ), true) ) {
            $navigationContext->session()->authorSelectorProjectionState()->markNavigationSource($navigationSource, AuthorSelectorProjectionState::NAVIGATION_LIST_HOST);
        }
    }

    /** @param list<DOMElement> $listItems */
    private function recordNavigationListItems(array $listItems, NavigationPatternContext $navigationContext): void
    {
        // core renders the items of the navigation, and those of each submenu,
        // as the children of one container: the navigation's own list, or the
        // submenu list inside the item it belongs to. When one container
        // gathers the items of more than one source list, an item's rendered
        // neighbours are no longer its source neighbours. Keyed by node path,
        // not object id: PHP may reuse the id of a transient DOM wrapper such
        // as a `parentNode` read.
        $collected = array();
        foreach ( $listItems as $item ) {
            $collected[$item->getNodePath() ?? ''] = true;
        }
        $containerOf = static function (DOMElement $item) use ($collected): string {
            for ( $node = $item->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
                $path = $node->getNodePath() ?? '';
                if ( isset($collected[$path]) ) {
                    return $path;
                }
            }
            return '';
        };
        $sourceListsByContainer = array();
        foreach ( $listItems as $item ) {
            $parent = $item->parentNode;
            $sourceListsByContainer[$containerOf($item)][null === $parent ? '' : ( $parent->getNodePath() ?? '' )] = true;
        }
        foreach ( $listItems as $item ) {
            $navigationContext->session()->authorSelectorProjectionState()->markNavigationSource($item, AuthorSelectorProjectionState::NAVIGATION_ITEM, 1 === count($sourceListsByContainer[$containerOf($item)]));
        }
    }

    /**
     * The `aria-label` or `title` of an anchor with no content at all: no
     * text and no child element. Such an anchor paints no name, so its name
     * must not become visible text. Empty when the anchor has content.
     */
    private function emptyAnchorName(DOMElement $anchor): string
    {
        if ( '' !== trim($anchor->textContent ?? '') ) {
            return '';
        }
        foreach ( $anchor->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                return '';
            }
        }
        foreach ( array( 'aria-label', 'title' ) as $attribute ) {
            $name = trim(SourceDom::attr($anchor, $attribute));
            if ( '' !== $name ) {
                return $name;
            }
        }

        return '';
    }

    public function anchorLabel(DOMElement $anchor, callable $innerHtml, ?NavigationPatternContext $navigationContext = null): string
    {
        $label = $this->navigationLabel($this->labelHtml($anchor, $innerHtml, $navigationContext));
        if ( '' !== $label ) {
            return $label;
        }

        foreach ( array( 'aria-label', 'title' ) as $attribute ) {
            $fallback = trim(SourceDom::attr($anchor, $attribute));
            if ( '' !== $fallback ) {
                return htmlspecialchars($fallback, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }

        // The first image that carries a name, not the first image: a decorative
        // `alt=""` ahead of the real one must not decide the label, or this
        // disagrees with anchorCarriesAccessibleName() and the anchor is kept as
        // named content while being labelled empty.
        foreach ( $anchor->getElementsByTagName('img') as $image ) {
            $alt = trim(SourceDom::attr($image, 'alt'));
            if ( '' !== $alt ) {
                return htmlspecialchars($alt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }

        if ( 0 < $anchor->getElementsByTagName('svg')->length ) {
            $service = SocialLinksPattern::serviceForUrl(SourceDom::attr($anchor, 'href'));
            if ( null !== $service ) {
                return ucfirst($service);
            }
        }

        return '';
    }

    /**
     * Serialize an anchor's inner markup for the `label` attribute.
     *
     * A label lives inside a block attribute, never in the block tree, so the
     * marker classes the projected author stylesheet targets are otherwise never
     * stamped on it and the rewritten rules match nothing. Carry them here so the
     * source's own menu typography and color survive to the front end.
     */
    private function labelHtml(DOMElement $anchor, callable $innerHtml, ?NavigationPatternContext $navigationContext): string
    {
        $measurementCopies = array();
        $displayNone = null !== $navigationContext ? $navigationContext->styleResolver()->conditionalStyle()->isDisplayNoneAtEveryViewport(...) : null;
        foreach ( $anchor->getElementsByTagName('*') as $index => $descendant ) {
            if ( InertScaffoldingSuppressor::isMeasurementCopy($descendant, $displayNone) ) {
                $measurementCopies[$index] = true;
            }
        }

        // Detached clones cannot supply cascade context, so every style lookup
        // below resolves a cloned element through the live node it copies.
        $liveNodes = new \SplObjectStorage();
        if ( array() !== $measurementCopies ) {
            // Remove matching subtrees only from the clone; the source DOM stays intact.
            $clone = $anchor->cloneNode(true);
            $liveNodes[$clone] = $anchor;
            $liveDescendants = iterator_to_array($anchor->getElementsByTagName('*'));
            foreach ( iterator_to_array($clone->getElementsByTagName('*')) as $index => $candidate ) {
                $liveNodes[$candidate] = $liveDescendants[$index];
                if ( isset($measurementCopies[$index]) ) {
                    $candidate->parentNode?->removeChild($candidate);
                }
            }
            $anchor = $clone;
        }
        $live = static fn (DOMElement $element): DOMElement => isset($liveNodes[$element]) ? $liveNodes[$element] : $element;

        if ( ! $navigationContext instanceof NavigationPatternContext ) {
            return preg_replace('/<!--[\s\S]*?-->/', '', $innerHtml($anchor)) ?? $innerHtml($anchor);
        }

        $inlineStyle = static fn (DOMElement $element): string => $navigationContext->serializedInlineStyle($live($element));
        $markered = SourceDom::innerHtmlWithProjectedMarkers(
            $anchor,
            static fn (DOMElement $element): array => array_merge(
                $navigationContext->labelPresentationMarkers($live($element), $live($anchor)),
                $navigationContext->ownsLabelTypography($live($element)) ? array( NavigationPatternContext::LABEL_TYPOGRAPHY_BOX_CLASS ) : array()
            ),
            $inlineStyle
        );

        // The transformer's own serializer performs rich-text lowering the plain
        // clone cannot. Prefer it whenever no marker had to be carried.
        $html = $markered === SourceDom::innerHtml($anchor, $inlineStyle) ? $innerHtml($anchor) : $markered;
        return preg_replace('/<!--[\s\S]*?-->/', '', $html) ?? $html;
    }

    private function navigationLabel(string $html): string
    {
        $html = preg_replace('/<svg\b[^>]*>.*?<\/svg>/is', '', $html) ?? $html;
        $html = preg_replace('/<span\b[^>]*>\s*<\/span>/i', '', $html) ?? $html;
        $html = preg_replace('/<([a-z][a-z0-9]*)\b[^>]*\baria-hidden\s*=\s*(["\'])?true\2[^>]*>\s*<\/\1>/i', '', $html) ?? $html;
        // A label is inline RichText, so block-level tags cannot survive. A block
        // element with projected author identity must keep those hooks on the
        // same inline span carrier used for label typography. Presentation is
        // not limited to text: a positioned child also needs its own subject.
        $html = preg_replace_callback(
            '/<(\/?)(' . self::BLOCK_LEVEL_LABEL_TAGS . ')\b([^>]*)>/i',
            static function (array $match): string {
                if ( '/' === $match[1] ) {
                    return '</' . strtolower($match[2]) . '>';
                }
                $retained = str_contains($match[3], NavigationPatternContext::LABEL_TYPOGRAPHY_BOX_CLASS)
                    || str_contains($match[3], 'blocks-engine-semantic-');
                return $retained && 'hr' !== strtolower($match[2]) ? '<span' . $match[3] . '>' : '<' . strtolower($match[2]) . '>';
            },
            $html
        ) ?? $html;
        $html = self::closeRetainedBlockLabelTags($html);
        $html = trim($html);

        // Markup carrying no text of its own is not a label. An anchor built from
        // an image alone would otherwise hand back the `<img>` tag as its label
        // and emit a navigation link labelled with raw markup, instead of letting
        // `anchorLabel()` fall through to the image's own alt text.
        if ( '' === trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ) {
            return '';
        }

        return NavigationLabelNormalizer::normalize(self::withPortableLabelColors($html));
    }

    /**
     * Core filters a rendered label through safecss_filter_attr(), which drops
     * a declaration holding a colour function. The label would then show
     * whatever colour a wrapper's class states. State those colours as hex.
     */
    private static function withPortableLabelColors(string $html): string
    {
        return preg_replace_callback(
            '/(<[a-z][^<>]*\sstyle=")([^"]*)"/i',
            static fn (array $tag): string => $tag[1] . ( preg_replace_callback(
                '/(?<![\w-])((?:background-)?color\s*:\s*)((?:rgb|hsl)a?\([^()]*\))/i',
                static fn (array $paint): string => $paint[1] . ( CssColor::hex($paint[2]) ?? $paint[2] ),
                $tag[2]
            ) ?? $tag[2] ) . '"',
            $html
        ) ?? $html;
    }

    /**
     * Pair each retained (span) opening with its own closing tag and drop the
     * tags of unclassed block elements, walking the tag sequence as a stack.
     */
    private static function closeRetainedBlockLabelTags(string $html): string
    {
        $stack = array();
        return preg_replace_callback(
            '/<(\/?)(span|' . self::BLOCK_LEVEL_LABEL_TAGS . ')\b[^>]*>/i',
            static function (array $match) use (&$stack): string {
                $tag = strtolower($match[2]);
                if ( '/' !== $match[1] ) {
                    $retained = 'span' === $tag && str_starts_with(strtolower($match[0]), '<span');
                    $stack[] = $retained;
                    return $retained ? $match[0] : '';
                }
                if ( array() === $stack ) {
                    return '';
                }
                return array_pop($stack) ? '</span>' : '';
            },
            $html
        ) ?? $html;
    }

    /**
     * Whether the source item has a control that stands in for its label or
     * opens the submenu beside it.
     */
    private function hasSubmenuDisclosureControl(DOMElement $item, DOMElement $anchor, ?DOMElement $submenuContainer, ?NavigationPatternContext $navigationContext): bool
    {
        // A link that announces its popup but leads to a page is still a link;
        // its submenu opens on hover/focus. So is a link that is not a button
        // whose submenu the source reveals on the item's hover/focus.
        if ( $this->isSubmenuToggleControl($anchor) && ! $this->discovery->leadsToPage($anchor) && ! $this->isHoverRevealedLabel($item, $anchor, $submenuContainer, $navigationContext) ) return true;
        foreach ( $item->getElementsByTagName('*') as $button ) {
            if ( 'button' !== strtolower($button->tagName) && ( $button->isSameNode($anchor) || ! $this->discovery->isWordlessPlaceholderLink($button) ) ) continue;
            // A visually hidden button is a keyboard affordance; it paints no indicator.
            // One hidden only where the menu collapses paints it in the row.
            if ( $navigationContext?->styleResolver()->hiddenState()->isVisuallyHiddenAtRest($button)
                && HiddenStateResolver::visuallyHidden($navigationContext->styleResolver()->authorViewport->reference($button, HiddenStateResolver::VISUAL_HIDING_PROPERTIES)) ) continue;
            for ( $node = $button; $node instanceof DOMElement; $node = $node->parentNode ) {
                if ( null !== $submenuContainer && $node->isSameNode($submenuContainer) ) continue 2;
            }
            return true;
        }
        return false;
    }

    /** The one button, or wordless link leading nowhere, beside a link label, outside its submenu, or null when the label is no link or there is not exactly one. */
    private function separateSubmenuToggle(DOMElement $item, DOMElement $anchor, DOMElement $submenuContainer): ?DOMElement
    {
        if ( 'a' !== strtolower($anchor->tagName) || $item->isSameNode($anchor) ) return null;
        $toggle = null;
        foreach ( $item->getElementsByTagName('*') as $control ) {
            if ( ! $control instanceof DOMElement || ( 'button' !== strtolower($control->tagName) && 'button' !== SourceDom::role($control) && ! $this->discovery->isWordlessPlaceholderLink($control) )
                || SourceDom::elementContains($anchor, $control) || SourceDom::elementContains($submenuContainer, $control)
                || SourceDom::elementContains($control, $anchor) || SourceDom::elementContains($control, $submenuContainer) ) continue;
            if ( null !== $toggle ) return null;
            $toggle = $control;
        }
        return $toggle;
    }

    /**
     * Whether the label is the submenu's only disclosure control (a button,
     * or a link declared one, leading nowhere) and the source either reveals
     * the submenu on its item's hover/focus or, where a script opens it, draws
     * no glyph in the label for core's icon to stand in for. A plain link label
     * stays a hover target: core keeps it a link.
     */
    private function isIconlessToggleLabel(DOMElement $item, DOMElement $anchor, ?DOMElement $submenuContainer, ?NavigationPatternContext $navigationContext): bool
    {
        if ( ! $this->isSubmenuToggleControl($anchor) || $this->discovery->leadsToPage($anchor) || null === $submenuContainer
            || null === $navigationContext
            || ( ! $navigationContext->revealsSubmenuOnItemState($item, $submenuContainer) && self::holdsGlyph($anchor) )
            || $this->isHoverRevealedLabel($item, $anchor, $submenuContainer, $navigationContext) ) return false;
        foreach ( $item->getElementsByTagName('button') as $button ) {
            if ( ! $button instanceof DOMElement || $button->isSameNode($anchor) || $navigationContext->styleResolver()->hiddenState()->isVisuallyHiddenAtRest($button) ) continue;
            for ( $node = $button; $node instanceof DOMElement; $node = $node->parentNode ) {
                if ( $node->isSameNode($submenuContainer) ) continue 2;
            }
            return false;
        }
        return true;
    }

    private static function holdsGlyph(DOMElement $label): bool
    {
        foreach ( array( 'svg', 'img', 'i' ) as $tag ) {
            if ( 0 < $label->getElementsByTagName($tag)->length ) return true;
        }
        return false;
    }

    private function isHoverRevealedLabel(DOMElement $item, DOMElement $anchor, ?DOMElement $submenuContainer, ?NavigationPatternContext $navigationContext): bool
    {
        return 'a' === strtolower($anchor->tagName) && 'button' !== SourceDom::role($anchor)
            && null !== $submenuContainer && true === $navigationContext?->revealsSubmenuOnItemState($item, $submenuContainer);
    }

    /**
     * Whether the submenu label is a disclosure control rather than a link:
     * a button, or a link that declares itself one (`role="button"`, or a
     * popup it opens).
     */
    private function isSubmenuToggleControl(DOMElement $anchor): bool
    {
        if ( 'button' === strtolower($anchor->tagName) ) return true;
        $popup = strtolower(trim($anchor->getAttribute('aria-haspopup')));
        return 'button' === SourceDom::role($anchor) || ( '' !== $popup && 'false' !== $popup );
    }

    /**
     * Whether a list item's link (`<a>`) carries classes of its own: not WordPress
     * core's navigation classes and not capture or engine markers.
     */
    private function isClassedListItemLink(DOMElement $item, DOMElement $anchor): bool
    {
        if ('li' !== strtolower($item->tagName) || 'a' !== strtolower($anchor->tagName)) return false;
        foreach (SourceDom::tokens($anchor->getAttribute('class')) as $className) {
            if ('' !== $className && 1 !== preg_match('/^(?:wp-block-navigation|(?:data-)?blocks-engine-)/', $className)) return true;
        }
        return false;
    }

    /**
     * @param array<string, mixed> $baseAttrs
     * @return array<string, mixed>
     */
    private function navigationItemAttributes(DOMElement $item, DOMElement $anchor, ?DOMElement $submenuContainer, array $baseAttrs, callable $presentationAttributes, ?NavigationPatternContext $navigationContext = null): array
    {
        $hasAuthoredCurrentState = $this->hasCurrentNavigationSignal($item) || $this->hasCurrentNavigationSignal($anchor);
        // A source box between the item and its link can carry the state.
        for ($box = $anchor->parentNode; !$hasAuthoredCurrentState && $box instanceof DOMElement && !$box->isSameNode($item); $box = $box->parentNode) {
            $hasAuthoredCurrentState = $this->hasCurrentNavigationSignal($box);
        }
        // An item the captures never mark, in a navigation that marks its
        // served item, rests unpainted where its URL names the served route.
        $currentSources = json_decode($item->getAttribute(RouteStateProjector::CURRENT_SOURCES_ATTRIBUTE) ?: $anchor->getAttribute(RouteStateProjector::CURRENT_SOURCES_ATTRIBUTE), true);
        $isCurrentNavigationItem = $hasAuthoredCurrentState
            || (null !== $navigationContext && array() !== $currentSources && $navigationContext->targetsCurrentDocument($anchor->getAttribute('href')));
        $itemAttrs = $item->isSameNode($anchor) ? array() : $this->responsive->withoutCoreNavigationClasses($presentationAttributes($item));
        $anchorAttrs = $this->responsive->withoutCoreNavigationClasses($presentationAttributes($anchor));
        if ($isCurrentNavigationItem) $navigationContext?->recordCurrentNavigationItem($item, $anchor);
        // Submenu toggles (buttons, plain labels, or links declared as buttons)
        // have their own rendered content subject, like ordinary links. A linked
        // submenu does too once its link sits inside wrapper boxes, so it keeps
        // the boxes its sibling links keep; a link placed directly in its item
        // stays on the plain linked-submenu path.
        $decorations = null === $submenuContainer ? ($navigationContext?->navigationLabelDecorations($anchor) ?? array()) : array();
        $separateAnchor = !$item->isSameNode($anchor)
            && (null === $submenuContainer || 'a' !== strtolower($anchor->tagName) || $this->isSubmenuToggleControl($anchor) || !$anchor->parentNode?->isSameNode($item));
        $subjectMarker = $separateAnchor || array() !== $decorations
            ? ($navigationContext?->navigationAnchorSubjectMarker($anchor, $item, array() !== $decorations) ?? '')
            : (null === $submenuContainer && $item->isSameNode($anchor) ? ($navigationContext?->filledLinkSubjectMarker($anchor) ?? '') : '');
        if ('' !== $subjectMarker) {
            // Boxes that render again undo their folds before the anchor reads its box.
            $boxes = $navigationContext->navigationAnchorBoxes($anchor, $item, null !== $submenuContainer);
            $anchorClassName = SourceDom::mergeClassNames((string) ($anchorAttrs['className'] ?? $anchor->getAttribute('class')));
            // The subject renders on every route; the served route's own hooks do not.
            if ($isCurrentNavigationItem) $anchorClassName = (string) ($this->withoutAuthoredCurrentNavigationSignals(array('className' => $anchorClassName))['className'] ?? '');
            // Stylesheet declarations stay on their source subject. Only explicit
            // source item supports remain inline; class-owned values must retain
            // the authored conditional cascade rather than freeze on Core's LI.
            unset($itemAttrs['style'], $itemAttrs['textColor'], $itemAttrs['backgroundColor'], $itemAttrs['fontSize']);
            $anchorAttrs = array();
            $anchorStyle = $navigationContext->serializedInlineStyle($anchor, $item);
            $itemAttrs['metadata']['blocksEngineNavigationAnchor'] = array('style' => $anchorStyle, 'className' => $anchorClassName);
            if ( array() !== $decorations ) {
                $itemAttrs['metadata']['blocksEngineNavigationAnchor']['decorations'] = $decorations;
            }
            // Paint that marked the link current on its own route rests in
            // the shared markup; the served route's current item wears it again.
            $routeState = json_decode($anchor->getAttribute('data-blocks-engine-route-state'), true);
            if (array_key_exists('style', $routeState['current'] ?? array())) {
                $itemAttrs['metadata']['blocksEngineNavigationAnchor']['currentStyle'] = SourceDeclarations::attributeText((string) $routeState['current']['style']);
            }
            if ($anchorStyle !== $navigationContext->serializedInlineStyle($anchor)) {
                $typography = $navigationContext->resolvedStyleAttributes($anchor)['typography'] ?? array();
                if (array() !== $typography) $itemAttrs['style']['typography'] = $typography;
            }
            if ('' !== trim($anchor->getAttribute('id'))) $itemAttrs['metadata']['blocksEngineNavigationAnchor']['id'] = $anchor->getAttribute('id');
            if (!$item->isSameNode($anchor) && '' !== trim($item->getAttribute('style'))) $itemAttrs['metadata']['blocksEngineNavigationAnchor']['itemStyle'] = SourceDeclarations::attributeText($item->getAttribute('style'));
            // A wrapper box renders on every route too, so it drops route state like the anchor.
            if ($isCurrentNavigationItem) foreach ($boxes as $index => $box) $boxes[$index]['className'] = (string) ($this->withoutAuthoredCurrentNavigationSignals(array('className' => $box['className']))['className'] ?? '');
            if (array() !== $boxes) {
                $itemAttrs['metadata']['blocksEngineNavigationAnchor']['boxes'] = $boxes;
                $siblings = $navigationContext->navigationItemEmptySiblings($anchor, $item);
                if (array() !== $siblings) $itemAttrs['metadata']['blocksEngineNavigationAnchor']['siblings'] = $siblings;
            }
            if (!$item->isSameNode($anchor)) {
                $itemMarker = $navigationContext->navigationItemSubjectMarker($item);
                if (null === $submenuContainer) $navigationContext->observeItemBoxOn($anchor, $item, $itemMarker, $subjectMarker);
                $itemAttrs['className'] = trim((string) ($itemAttrs['className'] ?? '') . ' ' . $itemMarker);
            }
        }
        if ( null !== $navigationContext && ! $item->isSameNode($anchor) ) {
            $itemAttrs = $navigationContext->withItemDeviceVisibility($itemAttrs, $item);
        }
        if ( $submenuContainer instanceof DOMElement ) {
            $itemAttrs = $navigationContext?->withSubmenuItemInlineBox($itemAttrs, $item) ?? $itemAttrs;
            $toggle = $this->separateSubmenuToggle($item, $anchor, $submenuContainer);
            $navigationContext?->recordSubmenuDisclosure($item, $submenuContainer, $toggle, $isCurrentNavigationItem);
            if ( '' === ( $baseAttrs['url'] ?? '' ) ) $navigationContext?->recordLinklessSubmenuParent($item);
            $iconMarker = $navigationContext?->submenuIconGeometryMarker($item, $anchor, $submenuContainer) ?? '';
            $colorMarker = '' === $iconMarker && null !== $toggle ? ($navigationContext?->submenuToggleLinkColorMarker($item, $toggle) ?? '') : '';
            $itemAttrs = $this->responsive->withClassName($itemAttrs, $iconMarker . $colorMarker);
            $inFlow = $navigationContext?->inFlowSubmenuMarker($item, $submenuContainer, $toggle) ?? '';
            $panelPlace = $navigationContext?->submenuPanelPlacementMarker($item, $submenuContainer) ?? '';
            $itemAttrs = $this->responsive->withClassName($itemAttrs, trim($panelPlace . ' ' . ( $navigationContext?->submenuPanelBoxMarker($item, $submenuContainer, '' !== $panelPlace) ?? '' )));
            $itemAttrs = $this->responsive->withClassName($itemAttrs, $inFlow);
            if ( true === $navigationContext?->clipsSubmenuAtRest($item, $submenuContainer) ) {
                $itemAttrs = $this->responsive->withClassName($itemAttrs, NavigationPatternContext::CLIPPED_SUBMENU_CLASS);
            }
            // A separate source glyph is what core's icon stands in for. Without
            // one, the toggle decides whether an indicator belongs: its own
            // painted caret is reproduced on core's content, while a parent
            // that paints nothing and carries no disclosure control is
            // indicator-free.
            if ( '' === $iconMarker && ! $item->isSameNode($anchor) ) {
                $navigationContext?->recordSubmenuToggle(
                    $anchor,
                    $this->hasSubmenuDisclosureControl($item, $anchor, $submenuContainer, $navigationContext),
                    $this->isIconlessToggleLabel($item, $anchor, $submenuContainer, $navigationContext)
                );
            } else {
                $navigationContext?->recordSubmenuParent($anchor);
            }
        }
        $submenuAttrs = $submenuContainer instanceof DOMElement ? $this->responsive->withoutCoreNavigationClasses($presentationAttributes($submenuContainer)) : array();
        $sourceAnchor = '' === $subjectMarker ? trim($anchor->getAttribute('id')) : '';
        if ( '' === $sourceAnchor && ('' === $subjectMarker || !$item->isSameNode($anchor)) ) {
            $sourceAnchor = trim($item->getAttribute('id'));
        }
        if ( 1 === preg_match('/^[A-Za-z][A-Za-z0-9_.:-]*$/D', $sourceAnchor) ) {
            $itemAttrs['anchor'] = $sourceAnchor;
        }
        if ( $isCurrentNavigationItem ) {
            // Current-page identity belongs to WordPress/runtime URL state. A
            // source snapshot's active/current/selected hooks must not remain
            // on one permanently selected item in the shared header.
            $itemAttrs = $this->withoutAuthoredCurrentNavigationSignals($itemAttrs);
            $anchorAttrs = $this->withoutAuthoredCurrentNavigationSignals($anchorAttrs);
            $submenuAttrs = $this->withoutAuthoredCurrentNavigationSignals($submenuAttrs);
        }
        $itemClasses = SourceDom::tokens((string) ($itemAttrs['className'] ?? ''));
        $anchorClasses = SourceDom::tokens((string) ($anchorAttrs['className'] ?? ''));
        // Keep icon links on their existing artwork path.
        if ( null !== $navigationContext && '' === $subjectMarker && $item->isSameNode($anchor) && 'a' === strtolower($anchor->tagName)
            && 'svg' !== strtolower($anchor->firstElementChild?->tagName ?? '') ) {
            $matches = $navigationContext->directLinkPaddingClasses($anchor, $anchorClasses);
            if ( array() !== $matches ) {
                $itemAttrs['metadata']['blocksEngineNavigationAnchor'] = array('style' => '', 'className' => implode(' ', $matches));
                $anchorClasses = array_diff($anchorClasses, $matches);
            }
        }
        if ( '' === $subjectMarker && $submenuContainer instanceof DOMElement && $this->isClassedListItemLink($item, $anchor) ) {
            // A plain linked submenu's link keeps its own classes on Core's
            // rendered link, not on the item: rules written for the link
            // (`.dropdown-toggle{padding:…}`) must not style the item. Its
            // item keeps the plain path, so route-state rules written through
            // the item (`li.active>a`) stay live on every route.
            $itemAttrs['metadata']['blocksEngineNavigationAnchor'] = array('style' => '', 'className' => implode(' ', array_filter($anchorClasses, static fn(string $class): bool => '' !== $class)));
            $anchorClasses = array();
        }
        $classes = array_values(array_unique(array_filter(array_merge($itemClasses, $anchorClasses, array($subjectMarker, $navigationContext?->navigationLabelWidthMarker($anchor) ?? '')))));
        if ( ! $item->isSameNode($anchor) && null !== $navigationContext ) {
            $classes = array_values(array_unique(array_merge($classes, $navigationContext->sourcePresentationMarkers($item))));
        }
        if ( array() === $classes ) {
            unset($itemAttrs['className']);
        } else {
            // The generated navigation item replaces both the list item and its
            // nested anchor, so retain selectors authored for either element.
            $itemAttrs['className'] = implode(' ', $classes);
        }
        $itemAttrs = array_replace_recursive($itemAttrs, $this->navigationAnchorTextAttributes($anchorAttrs, 'a' === strtolower($item?->tagName ?? 'a')));
        if ( null !== $navigationContext && '' === $subjectMarker ) {
            $lineHeightMarker = $navigationContext->navigationAnchorLineHeightMarker($anchorAttrs, $anchor, $item);
            if ('' !== $lineHeightMarker) {
                $itemAttrs['className'] = trim((string) ($itemAttrs['className'] ?? '') . ' ' . $lineHeightMarker);
            }
            $resolvedTextColor = $this->navigationTextColorFromStyle($navigationContext->resolvedStyle($anchor));
            if ( '' !== $resolvedTextColor ) {
                $itemAttrs['style']['color']['text'] = $resolvedTextColor;
            }
        }
        if ( null !== $navigationContext && $submenuContainer instanceof DOMElement ) {
            $resolvedBackgroundColor = $this->navigationBackgroundColorFromStyle($navigationContext->resolvedStyle($navigationContext->submenuPaintBox($submenuContainer)));
            if ( '' !== $resolvedBackgroundColor ) {
                $itemAttrs['style']['color']['background'] = $resolvedBackgroundColor;
            }
        }

        // The carried anchor style renders through safecss_filter_attr(), which
        // accepts var()/calc()-style functions but drops a declaration that
        // still holds a colour function: `color:hsl(var(--x))` renders as
        // nothing. Carry that resting colour through the state-aware colour
        // rules instead; colours core keeps inline stay on the anchor.
        if (null !== $navigationContext && '' !== $subjectMarker
            && 0 !== $this->navigationColorStateMask($anchor, $navigationContext)
            && str_contains(SourceDeclarations::inline($anchor)['color'] ?? '', '(')
        ) {
            $resolvedTextColor = $this->navigationTextColorFromStyle($navigationContext->resolvedStyle($anchor));
            if ('' !== $resolvedTextColor) $itemAttrs['style']['color']['text'] = $resolvedTextColor;
        }

        // A link at the browser's own colour does not show its item's.
        $showsDefaultColor = $navigationContext?->defaultLinkPresentation()->showsDefaultColor($anchor) ?? false;
        if ( $showsDefaultColor && '' === $this->navigationTextColorFromStyle($navigationContext->resolvedStyle($anchor)) ) {
            unset($itemAttrs['style']['color']['text']);
        }
        $textColor = trim((string) ($itemAttrs['style']['color']['text'] ?? ''));
        if ( $hasAuthoredCurrentState && array() !== $decorations && '' === $textColor ) {
            $textColor = $this->navigationTextColorFromStyle($navigationContext->resolvedStyle($anchor));
        }
        $stateMask = $this->navigationColorStateMask($anchor, $navigationContext);
        $conditionalColors = array();
        if ( '' !== $textColor && null !== $navigationContext ) {
            list( 'base' => $textColor, 'conditional' => $conditionalColors ) = $this->conditionalLinkColor($item, $anchor, $textColor, $navigationContext);
            $itemAttrs['style']['color']['text'] = $textColor;
        }
        // An authored current item's own markup is its resting presentation, as
        // on every route where it is not current. What its current state adds
        // is current-item presentation, emitted once per navigation instance
        // for whichever item the runtime marks current.
        $currentPresentation = array();
        $currentConditionalColors = array();
        $currentReset = '';
        $currentPaint = array();
        $restingBox = null;
        $atRest = $hasAuthoredCurrentState && null !== $navigationContext && ( '' === $subjectMarker || array() !== $decorations );
        if ( $atRest ) {
            $sourceItem = $item->isSameNode($anchor) ? null : $item;
            $restingColor = $this->navigationTextColorFromStyle($navigationContext->restingStyle($anchor));
            if ( '' === $restingColor && null !== $sourceItem && ! $showsDefaultColor ) $restingColor = $this->navigationTextColorFromStyle($navigationContext->restingStyle($sourceItem));
            $restingConditionalColors = array();
            if ( '' !== $restingColor ) list( 'base' => $restingColor, 'conditional' => $restingConditionalColors ) = $this->conditionalLinkColor($item, $anchor, $restingColor, $navigationContext, true);
            $currentColor = $textColor;
            $columnItem = $navigationContext->isInNavigationColumn($item);
            if ( $columnItem && in_array(strtolower($currentColor), array( '', 'inherit', 'unset', 'currentcolor' ), true) && ! $showsDefaultColor ) {
                $currentColor = $navigationContext->styleResolver()->typography()->resolvedInheritedTypographyValue($anchor, 'color');
            }
            // A snapshot can show the current item inheriting its colour, or
            // wearing a utility that has no resting capture on a one-page site.
            // Resting peer normalization must not replace that painted colour.
            // One that only repeats what a resting link inherits is no paint of
            // its own, and stating it would keep a colour set around the menu
            // from reaching this link.
            $repeatsInherited = ! $columnItem && array() === $conditionalColors && array() === $restingConditionalColors
                && in_array(strtolower($restingColor), array( 'inherit', 'unset', 'currentcolor' ), true)
                && $navigationContext->restsInColor($anchor, $currentColor);
            if ( '' !== $currentColor && ! $repeatsInherited && ( $columnItem || $textColor !== $restingColor || $conditionalColors !== $restingConditionalColors ) ) {
                $currentPresentation[] = 'color:' . $currentColor;
                $currentConditionalColors = $conditionalColors;
            }
            $restingBox = $navigationContext->navigationLinkBoxMarker($anchor, $sourceItem, true);
            $currentBox = $navigationContext->currentItemBox($anchor, $sourceItem);
            if ( '' !== $currentBox['content'] ) $currentPresentation[] = $currentBox['content'];
            $currentReset = $currentBox['item_reset'];
            if ( null === $sourceItem && null === $submenuContainer ) $currentPaint = $navigationContext->currentItemPaint($anchor);
            if ( array() !== $currentPaint ) {
                $important = array() !== array_filter(array_column($currentPaint, 'important')) ? '!important' : '';
                $currentReset = trim("background:none$important;box-shadow:none$important;$currentReset", ';');
            }
            $currentDecoration = $navigationContext->defaultLinkPresentation()->currentDecoration($anchor, $item);
            if ( '' !== $currentDecoration ) $currentPresentation[] = $currentDecoration;
            $textColor = $restingColor;
            $conditionalColors = $restingConditionalColors;
            if ( '' === $textColor ) unset($itemAttrs['style']['color']['text']); else $itemAttrs['style']['color']['text'] = $textColor;
        }
        $colorHash = NavigationStyleProjector::navigationColorHash($textColor, $stateMask, $conditionalColors);
        if ( '' !== $textColor ) {
            $navigationContext?->session()->generatedSupportStylesheetState()->registerNavigationLinkConditionalColors($colorHash, $conditionalColors);
            $itemAttrs['className'] = trim((string) ($itemAttrs['className'] ?? '') . ' '
                . self::LINK_COLOR_STATE_CLASS_PREFIX . $stateMask);
            // URL-inferred current state does not make the source's base colour
            // route-specific. Keep its existing marker when shared entity
            // extraction removes current state; other authored active hooks
            // retain their established current-only projection.
            if ( $atRest || ! $isCurrentNavigationItem || ! $hasAuthoredCurrentState ) {
                $itemAttrs['className'] .= ' ' . self::LINK_COLOR_CLASS_PREFIX . $colorHash;
            }
        }

        if ( null !== $navigationContext && '' === $subjectMarker ) {
            $boxMarker = $restingBox ?? $navigationContext->navigationLinkBoxMarker(
                $anchor,
                $item->isSameNode($anchor) ? null : $item
            );
            if ( '' !== $boxMarker ) {
                $itemAttrs['className'] = trim((string) ($itemAttrs['className'] ?? '') . ' ' . $boxMarker);
            }
            $paddingMarker = $submenuContainer instanceof DOMElement ? $navigationContext->navigationParentLinkPaddingMarker($anchor) : '';
            if ( '' !== $paddingMarker ) {
                $itemAttrs['className'] = trim((string) ($itemAttrs['className'] ?? '') . ' ' . $paddingMarker);
            }
        }

        // Fragment entries cannot be recovered by matching the served page.
        // Keep the captured state when menu entities strip route-current classes.
        if ( RouteStateProjector::isCurrentFragmentEntry($anchor) ) {
            $itemAttrs['metadata']['blocksEngineCurrentFragmentEntry'] = true;
        }

        // An explicit list overrides URL matching, including an empty list
        // when no capture marks this item current.
        if ( is_array($currentSources) ) {
            $itemAttrs['metadata']['blocksEngineCurrentSources'] = array_values(array_filter($currentSources, 'is_string'));
        }
        // A URL-less parent painted by route is the section holding the
        // served item: the runtime marks it current on the routes whose item
        // its submenu displays.
        if ( $submenuContainer instanceof DOMElement && ! isset($itemAttrs['metadata']['blocksEngineCurrentSources']) && $item->hasAttribute(RouteStateProjector::CURRENT_SECTION_ATTRIBUTE) ) {
            $itemAttrs['metadata']['blocksEngineCurrentSection'] = true;
            $itemAttrs = $this->responsive->withClassName($itemAttrs, $navigationContext?->openSectionMarker($item, $submenuContainer) ?? '');
        }

        if ( null !== $navigationContext && ! $item->isSameNode($anchor) ) {
            $itemAttrs = $this->responsive->withClassName($itemAttrs, $navigationContext->navigationOverlayRowMarkers($item));
        }

        if ( $isCurrentNavigationItem ) {
            $itemAttrs['className'] = trim((string) ($itemAttrs['className'] ?? '') . ' blocks-engine-current-navigation-item');
            if ( array() !== $currentPresentation || array() !== $currentPaint ) {
                $itemAttrs['className'] .= ' ' . $navigationContext->currentItemPresentationMarker(implode(';', $currentPresentation), $currentReset, $stateMask, $currentConditionalColors, $currentPaint);
            } elseif ( '' !== $textColor && ! $atRest ) {
                // The navigation-link block cannot serialize its text color in
                // current metadata. Keep an opaque shared marker on both the
                // source-current item and its owning navigation so the final
                // CSS rule can recover the rejected value without crossing into
                // another menu.
                $itemAttrs['className'] .= ' ' . self::CURRENT_COLOR_CLASS_PREFIX . $colorHash;
            }
            $decorationColor = '';
            if ( null !== $navigationContext ) {
                $sourceStyles = $navigationContext->session()->sourceStyleResolutionState();
                $decorationColor = trim($navigationContext->underlineColorResolver()->resolve(
                    $item,
                    $anchor,
                    $navigationContext->styleResolver()->presentationDeclarations(...),
                    $sourceStyles->pseudoElementRules(),
                    $sourceStyles->matches(...)
                ));
            }
            $sourceDecoration = strtolower(trim((string) ($anchorAttrs['style']['typography']['textDecoration'] ?? $itemAttrs['style']['typography']['textDecoration'] ?? '')));
            if ( 'underline' === $sourceDecoration || '' !== $decorationColor ) {
                $itemAttrs['className'] .= ' blocks-engine-current-navigation-underline';
                $baseAttrs['style']['typography']['textDecoration'] = 'underline';
            }
            if ( '' === $decorationColor && 'underline' === $sourceDecoration ) {
                $decorationColor = $this->activeNavigationUnderlineColor($anchorAttrs, $itemAttrs);
            }
            if ( '' !== $decorationColor ) {
                $baseAttrs['style']['typography']['textDecorationColor'] = $decorationColor;
            }
        }

        $itemAttrs = $this->responsive->withClassName($itemAttrs, $navigationContext?->defaultLinkPresentation()->marker($anchor, $item, $hasAuthoredCurrentState) ?? '');

        // Source ownership is retained in the transformer provenance report.
        // Core does not register either attribute, so serializing them would make
        // an editor parse/save discard CSS projection input.
        return array_filter(array_replace_recursive($itemAttrs, $baseAttrs), static fn ($value): bool => '' !== $value);
    }

    /**
     * Classes shared by every item's replaced wrappers.
     *
     * Only classes present on all items are kept. A class that appears on one
     * item is route-current state, and carrying it would make this document's
     * markup differ from its siblings that share the same shell.
     */
    public function sharedReplacedWrapperClassNames(DOMElement $navigation, NavigationPatternContext $navigationContext): string
    {
        $sets = array();
        foreach ( $navigation->getElementsByTagName('a') as $anchor ) {
            if ( ! $anchor instanceof DOMElement ) {
                continue;
            }
            // A brand/logo anchor is outside the menu-item correspondence. Its
            // image-only markup has no wrapper classes to intersect with the
            // list items and would erase their shared presentation identity.
            if ( '' === trim($anchor->textContent ?? '') ) {
                continue;
            }
            $classes = $this->replacedAncestorWrapperClassNames($anchor, $navigation);
            // A builder just as commonly wraps an item's full presentation
            // (box, padding, gap, radius, sizing) in a single element INSIDE
            // the anchor — `<a href><div class="…pill…">icon label</div></a>`
            // — rather than between the anchor and the nav. core/navigation
            // collapses that wrapper the same way; carry its classes too, or
            // an icon-plus-label pill item silently loses its entire box
            // model. Merged into the same set: only classes every item's
            // anchor carries on EITHER side survive the intersection below,
            // so a route-current state expressed on just one item's wrapper
            // (inner or outer) is still excluded, same as today.
            $descendant = $this->discovery->soleMeaningfulChild($anchor);
            if ( $descendant instanceof DOMElement && $this->hasElementChild($descendant) && ! self::isFillingTextBox($descendant, $navigationContext) ) {
                foreach ( SourceDom::tokens(SourceDom::attr($descendant, 'class')) as $candidate ) {
                    if ( SourceDom::isBoundedClassToken($candidate) ) {
                        $classes[$candidate] = true;
                    }
                }
            }
            $sets[] = $classes;
        }
        if ( array() === $sets ) {
            return '';
        }

        $shared = array_shift($sets);
        foreach ( $sets as $classes ) {
            $shared = array_intersect_key($shared, $classes);
        }

        return implode(' ', array_keys($shared));
    }

    /** @return array<string, true> */
    private function replacedAncestorWrapperClassNames(DOMElement $anchor, DOMElement $navigation): array
    {
        $classes = array();
        $node    = $anchor->parentNode;
        $depth   = 0;
        while ( $node instanceof DOMElement && ! $node->isSameNode($navigation) && $depth < 6 ) {
            ++$depth;
            // A wrapper that also holds another item's link is the list (or a
            // panel of it), not a wrapper core collapsed between item and link.
            if ( 'li' === strtolower($node->tagName) || $this->holdsAnotherLabelledAnchor($node, $anchor) ) {
                break;
            }
            foreach ( SourceDom::tokens(SourceDom::attr($node, 'class')) as $candidate ) {
                if ( SourceDom::isBoundedClassToken($candidate) ) {
                    $classes[$candidate] = true;
                }
            }
            $node = $node->parentNode;
        }

        return $classes;
    }

    private function holdsAnotherLabelledAnchor(DOMElement $wrapper, DOMElement $anchor): bool
    {
        foreach ( $wrapper->getElementsByTagName('a') as $candidate ) {
            if ( ! $candidate->isSameNode($anchor) && '' !== trim($candidate->textContent ?? '') ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the element has at least one element child of its own (an icon,
     * an inline mark, …) rather than being a plain text-only leaf. A wrapper
     * carrying only text — `<p class="label">Programs</p>` — is exactly the
     * shape {@see self::navigationLabel()} already reduces to RichText label
     * content; only a wrapper mixing in other markup (an icon beside the
     * label) needs its own box presentation carried onto the generated item.
     */
    private function hasElementChild(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a wrapper of nothing but text fills its link (`width:100%`). The
     * label keeps it at that size; on the item the same width would be the
     * whole row's.
     */
    private static function isFillingTextBox(DOMElement $element, NavigationPatternContext $navigationContext): bool
    {
        $width = $navigationContext->styleResolver()->authorViewport->reference($element, array( 'width' ))['width'] ?? '';
        if ( ! str_ends_with(CssValueInspector::withoutImportant($width), '%') ) {
            return false;
        }
        while ( 1 === $element->childElementCount && trim($element->textContent) === trim($element->firstElementChild->textContent) ) {
            $element = $element->firstElementChild;
        }

        return 0 === $element->childElementCount;
    }

    private function navigationTextColorFromStyle(string $style): string
    {
        return CssValueInspector::withoutImportant(SourceDeclarations::parse($style)['color'] ?? '');
    }

    private function navigationBackgroundColorFromStyle(string $style): string
    {
        $declarations = SourceDeclarations::parse($style);
        foreach ( array( 'background-color', 'background' ) as $property ) {
            $value = CssValueInspector::withoutImportant($declarations[$property] ?? '');
            if ( preg_match('/^(?:#[0-9a-f]{3,8}|rgba?\([^;]+\)|hsla?\([^;]+\)|var\([^;]+\)|[a-z]+)$/i', $value) ) {
                return $value;
            }
        }

        return '';
    }

    /**
     * A link colour with the colours the source gives it under a condition.
     * A link without a colour of its own shows its item's.
     *
     * @return array{base: string, conditional: array<string, string>}
     */
    private function conditionalLinkColor(DOMElement $item, DOMElement $anchor, string $color, NavigationPatternContext $navigationContext, bool $atRest = false): array
    {
        $style = $atRest ? $navigationContext->restingStyle($anchor) : $navigationContext->resolvedStyle($anchor);
        $showsItemColor = '' === $this->navigationTextColorFromStyle($style);
        $variants = $navigationContext->conditionalTextColor($showsItemColor ? $item : $anchor, $atRest);
        if ( array() === $variants['conditional'] ) {
            $variants['base'] = $color;
        }
        if ( $showsItemColor && ! $item->isSameNode($anchor) ) {
            // A colour the link states only under a condition covers its item's there.
            $own = $navigationContext->conditionalTextColor($anchor, $atRest, $variants['base'])['conditional'];
            $variants['conditional'] = array_merge(array_diff_key($variants['conditional'], $own), $own);
        }

        return $variants;
    }

    private function navigationColorStateMask(DOMElement $anchor, ?NavigationPatternContext $navigationContext): int
    {
        if ( null === $navigationContext ) {
            return 0;
        }

        $mask = 0;
        $bits = array( 'hover' => 1, 'focus' => 2, 'focus-visible' => 4, 'active' => 8 );
        foreach ( $navigationContext->navigationStyleProjector()?->navigationColorInteractionStates($anchor) ?? array() as $state ) {
            $mask |= $bits[$state] ?? 0;
        }

        return $mask;
    }

    /**
     * Carry inheritable anchor paint and typography through core's dynamic link.
     * The anchor's own box travels separately, as a marker class the projector
     * restates on the rendered anchor ({@see NavigationPatternContext::navigationLinkBoxMarker()}),
     * because the classes core renders on the item cannot hold it there.
     *
     * @param array<string, mixed> $anchorAttrs
     * @return array<string, mixed>
     */
    private function navigationAnchorTextAttributes(array $anchorAttrs, bool $includeTypography = true): array
    {
        $attrs = array();
        if ( isset($anchorAttrs['textColor']) ) {
            $attrs['textColor'] = $anchorAttrs['textColor'];
        }

        $style = ArrayField::array($anchorAttrs, 'style');
        $typography = ArrayField::array($style, 'typography');
        $textColor = $style['color']['text'] ?? null;
        if ( $includeTypography && array() !== $typography ) {
            $attrs['style']['typography'] = $typography;
        }
        if ( is_string($textColor) && '' !== trim($textColor) ) {
            $attrs['style']['color']['text'] = trim($textColor);
        }

        return $attrs;
    }

    /**
     * @param array<string, mixed> $anchorAttrs
     * @param array<string, mixed> $itemAttrs
     */
    private function activeNavigationUnderlineColor(array $anchorAttrs, array $itemAttrs): string
    {
        foreach ( array( $anchorAttrs, $itemAttrs ) as $attrs ) {
            $textColor = $attrs['style']['color']['text'] ?? null;
            if ( is_string($textColor) && '' !== trim($textColor) ) {
                return trim($textColor);
            }
        }

        foreach ( array( $anchorAttrs, $itemAttrs ) as $attrs ) {
            $style = $attrs['style'] ?? null;
            if ( ! is_array($style) ) {
                continue;
            }
            $serialized = $this->serializedStyleColor($style);
            if ( '' !== $serialized ) {
                return $serialized;
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $style
     */
    private function serializedStyleColor(array $style): string
    {
        $serialized = (string) json_encode($style);
        if ( preg_match('/"(?:textDecorationColor|borderColor|color)"\s*:\s*"((?:\\\\.|[^"\\\\])+)"/', $serialized, $match) ) {
            $decoded = json_decode('"' . $match[1] . '"');
            return is_string($decoded) ? trim($decoded) : '';
        }

        return '';
    }

    /** @param array<string, mixed> $attrs @return array<string, mixed> */
    private function withoutAuthoredCurrentNavigationSignals(array $attrs): array
    {
        if ( is_string($attrs['className'] ?? null) ) {
            $classNames = array_values(array_filter(
                SourceDom::tokens($attrs['className']),
                fn (string $className): bool => ! MenuVocabulary::containsCurrentStateToken($className)
            ));
            if ( array() === $classNames ) {
                unset($attrs['className']);
            } else {
                $attrs['className'] = implode(' ', $classNames);
            }
        }

        if ( is_string($attrs['anchor'] ?? null) && MenuVocabulary::containsCurrentStateToken($attrs['anchor']) ) {
            unset($attrs['anchor']);
        }

        return $attrs;
    }

    private function hasCurrentNavigationSignal(DOMElement $element): bool
    {
        if ( $element->hasAttribute('aria-current') && 'false' !== strtolower(trim(SourceDom::attr($element, 'aria-current'))) ) {
            return true;
        }

        return MenuVocabulary::containsCurrentStateToken(SourceDom::attr($element, 'class') . ' ' . SourceDom::attr($element, 'id'));
    }

    /**
     * Whether a list item's label declares the popup beside it: the label
     * holds a control with `aria-haspopup`, and the sibling holds the one list
     * it opens. The declaration names the submenu where no class does.
     */
    private function isDeclaredPopupList(?DOMElement $label, DOMElement $popup): bool
    {
        if ( ! $label instanceof DOMElement || ! $label->parentNode instanceof DOMElement || 'li' !== strtolower($label->parentNode->tagName) ) {
            return false;
        }
        $lists = 0;
        foreach ( array( 'ul', 'ol' ) as $tag ) {
            $lists += ( $tag === strtolower($popup->tagName) ? 1 : 0 ) + $popup->getElementsByTagName($tag)->length;
        }
        if ( 1 !== $lists ) {
            return false;
        }

        return array() !== self::popupControls($label);
    }

    /** @return list<DOMElement> The elements of an item's label that declare a popup, the label itself included. */
    private static function popupControls(DOMElement $label): array
    {
        return array_values(array_filter(
            array( $label, ...iterator_to_array($label->getElementsByTagName('*'), false) ),
            static fn(mixed $control): bool => $control instanceof DOMElement && in_array(strtolower(trim(SourceDom::attr($control, 'aria-haspopup'))), array( 'true', 'menu' ), true)
        ));
    }

    /**
     * A signalled submenu can be paired with a text label or a link carrier.
     * Empty capture-counterpart anchors do not supply or compete for its label.
     */
    private function submenuSiblingLabel(DOMElement $element, callable $innerHtml, ?NavigationPatternContext $navigationContext): ?DOMElement
    {
        // Landmarks and lists hold peer items, not their own toggle label.
        if ( in_array(strtolower($element->tagName), array( 'nav', 'ul', 'ol' ), true) ) {
            return null;
        }
        $label = null;
        $hasSubmenu = false;
        foreach ( $element->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return null;
            }
            if ( 0 < $child->getElementsByTagName('a')->length
                && ( $this->discovery->hasSubmenuSignal($child) || $this->isDeclaredPopupList($label, $child) ) ) {
                $hasSubmenu = true;
                continue;
            }
            if ( null !== $label ) {
                return null;
            }
            $label = $child;
        }
        if ( ! $hasSubmenu || ! $label instanceof DOMElement
            || 'a' === strtolower($label->tagName)
            || 1 === preg_match('/^h[1-6]$/i', $label->tagName)
            || 0 < $label->getElementsByTagName('ul')->length
            || 0 < $label->getElementsByTagName('ol')->length ) {
            return null;
        }

        $links = array();
        foreach ( $label->getElementsByTagName('a') as $link ) {
            // Empty responsive counterparts are not competing toggle labels,
            // even when a title would supply anchorLabel()'s fallback name.
            if ( '' === trim($innerHtml($link)) ) {
                continue;
            }
            if ( '' !== $this->anchorLabel($link, $innerHtml, $navigationContext) ) {
                $links[] = $link;
            }
        }
        if ( count($links) > 1 ) {
            return null;
        }
        if ( 1 === count($links) ) {
            return $links[0];
        }

        if ( '' === trim($this->discovery->visibleText($label)) ) {
            return null;
        }
        // Beside an icon control, the control holding the text is the label.
        $named = array_values(array_filter(self::popupControls($label), fn(DOMElement $control): bool => '' !== trim($this->discovery->visibleText($control))));

        return 1 === count($named) ? $named[0] : $label;
    }

    private function containsNavigationAnchor(DOMElement $element, callable $innerHtml): bool
    {
        if ( 'a' === strtolower($element->tagName) && '' !== $this->anchorLabel($element, $innerHtml) ) {
            return true;
        }

        foreach ( $element->getElementsByTagName('a') as $anchor ) {
            if ( $anchor instanceof DOMElement && '' !== $this->anchorLabel($anchor, $innerHtml) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, DOMElement>
     */
    private function anchorsExcludingSubmenus(DOMElement $element, DOMElement $primaryAnchor): array
    {
        $anchors = array();
        $submenuContainers = $this->discovery->submenuContainers($element, $primaryAnchor);
        $this->discovery->collectAnchorsExcluding($element, $anchors, $submenuContainers);
        return $this->discovery->withoutSubmenuToggles($element, $anchors);
    }
}
