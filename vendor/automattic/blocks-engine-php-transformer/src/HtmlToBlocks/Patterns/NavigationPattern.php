<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ImageLowering;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\CapturedDialogConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedMenuDialogFold;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LoweredLinkHost;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use DOMElement;

final class NavigationPattern implements PatternRecognizerInterface
{
    private readonly BreadcrumbTrailRecognizer $breadcrumbs;
    private readonly NavigationItemExtractor $items;
    private readonly NavigationResponsiveProjection $responsive;

    public readonly NavigationDiscovery $discovery;

    public function __construct(
        private readonly ?SourceBlockCreator $createBlock = null,
        NavigationToggleRecognizer $toggleRecognizer = new NavigationToggleRecognizer()
    ) {
        $this->breadcrumbs = new BreadcrumbTrailRecognizer();
        $this->discovery = NavigationDiscovery::withToggleRecognizer($toggleRecognizer);
        $this->responsive = NavigationResponsiveProjection::using($this->discovery);
        $this->items = NavigationItemExtractor::forRecognition($this->discovery, $this->responsive, $toggleRecognizer, $createBlock);
    }

    private const DIRECT_NAVIGATION_CLASS = 'blocks-engine-direct-navigation';

    private const DIRECT_NAVIGATION_CARRIER_CLASS = 'blocks-engine-brand-navigation-carrier';

    private const SIDEBAR_NAVIGATION_CARRIER_CLASS = 'blocks-engine-sidebar-navigation-carrier';

    /** A landmark that scrolls the menu inside it, so its overflow must stay clipped. */
    public const SCROLLING_LANDMARK_CLASS = 'blocks-engine-scrolling-navigation-landmark';

    /** A scrolling landmark whose source submenus open outside its clip. */
    public const UNCLIPPED_SUBMENU_CLASS = 'blocks-engine-unclipped-navigation-submenu';

    public function recognize(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
    {
        $navigationContext = $context->navigationContext();
        if ( null === $navigationContext ) {
            return null;
        }
        $outerContext = $this->items->recognitionContext;
        $this->items->recognitionContext = $context;
        try {
            $result = $this->recognizeNavigation($element, $context, $navigationContext);
        } finally {
            $this->items->recognitionContext = $outerContext;
        }
        if (null !== $result) {
            $blocks = array($result->block());
            // Recognition can rebuild the same menu at its list and again at
            // an enclosing landmark (for example, beside a toggle button).
            // Both passes must publish subjects under the items' source list,
            // not allocate a second instance for the enclosing layout.
            $navigationContext->recordNavigationSubjects($blocks, $this->discovery->navigationListSource($element) ?? $element);
            $result = new PatternRecognitionResult($blocks[0], $result->fallbacks());
        }
        return $result;
    }

    private function recognizeNavigation(DOMElement $element, PatternContext $context, NavigationPatternContext $navigationContext): ?PatternRecognitionResult
    {
        // No destination or list means neither a menu nor a breadcrumb can
        // be produced. Avoid cascade and toggle ownership reads for plain boxes.
        if (0 === $element->getElementsByTagName('a')->length
            && 0 === $element->getElementsByTagName('ul')->length
            && 0 === $element->getElementsByTagName('ol')->length
            && !in_array(strtolower($element->tagName), array('nav', 'ul', 'ol'), true)
            && !$this->discovery->hasNavigationSignal($element)) {
            return null;
        }
        // Directional article pagination is not a menu. Its surrounding
        // captions (outside the anchors) are visible content, which reducing
        // the landmark to navigation-link labels would silently discard.
        if ( $this->linksAdjacentEntry($element) ) {
            return null;
        }
        // A table of contents in the page's own content is part of the post:
        // its list of same-document anchor links stays editable content
        // instead of a saved navigation entity per post (#8841).
        if ( $this->discovery->isInContentFragmentIndex($element) ) {
            return null;
        }
        // Links that each print an entry's title and date list posts, not menu
        // destinations. Converted as cards they can become a query of posts; a
        // menu would freeze them, one saved copy per page that lists others.
        if ( $this->discovery->listsDatedEntries($element) ) {
            return null;
        }
        $presentationAttributes = $context->presentationAttributes(...);
        $innerHtml = SourceDom::innerHtml(...);
        $createBlock = $this->createBlock->createBlock(...);

        // A breadcrumb trail is the route's own ancestry, not one site menu:
        // core renders it from the page hierarchy, so the trail becomes one
        // hierarchy-driven block that needs no menu entity of its own. The
        // trail's list can carry only the breadcrumb signal (no menu
        // vocabulary), so the trail is tried before the menu gate below.
        $breadcrumb = $this->breadcrumbs->breadcrumbTrail($element, $createBlock, $navigationContext);
        if ( null !== $breadcrumb ) {
            return $breadcrumb;
        }

        // A breadcrumb landmark can own layout between itself and its trail
        // list — a container div around the list, or a section around the
        // landmark. That layout is ordinary grouping, not menu items: step
        // aside so recursion reaches the list, which the trail path above
        // recognizes on its own. A list that only resembles a trail (no
        // qualifying ancestor walk) never defers its landmark.
        if ( null !== $this->breadcrumbs->wrappedBreadcrumbTrailList($element, $navigationContext) ) {
            return null;
        }

        // A list directly inside a navigation landmark remains a menu when
        // the landmark cannot safely flatten its independently laid-out lists.
        $isLandmarkList = false;
        if ( in_array(strtolower($element->tagName), array( 'ul', 'ol' ), true)
            && $element->parentNode instanceof DOMElement
            && 'nav' === strtolower($element->parentNode->tagName) ) {
            foreach ( $element->parentNode->childNodes as $sibling ) {
                if ( $sibling instanceof DOMElement && ! $sibling->isSameNode($element)
                    && in_array(strtolower($sibling->tagName), array( 'ul', 'ol' ), true) ) {
                    $isLandmarkList = true;
                    break;
                }
            }
        }
        if ( 'nav' !== strtolower($element->tagName) && ! $isLandmarkList && ! $this->discovery->hasNavigationSignal($element) && ! $this->discovery->hasDirectListNavigationSignal($element)
            && array() === $this->discovery->toggledPanelListWrappers($element, $navigationContext) ) {
            return null;
        }

        // A captured dialog opener projected onto a menu owns its slot even
        // after the source runtime is gone. Let recursion reach it instead of
        // turning the wrapper around opener and panel into a separate menu that
        // drops the opener and leaves the dialog as raw HTML.
        if ( $this->wrapsProjectedCapturedDialogOpener($element, $navigationContext) ) {
            return null;
        }

        // Image-only links are brand content, even when alt text supplies an
        // accessible name. Defer the whole candidate to linked image conversion;
        // mixed menus still keep their logo item alongside the text links.
        if ( $this->items->hasOnlyImageLinks($element) ) {
            return null;
        }

        // A landmark can own layout around a separate, deeply nested list and
        // disclosure. Let recursion reach those occurrences instead of mapping
        // their enclosing layout wrapper to one synthetic submenu item.
        if ( 'nav' === strtolower($element->tagName) && $this->discovery->hasNestedListLayout($element) ) {
            return null;
        }

        if ( ! in_array(strtolower($element->tagName), array('nav', 'ul', 'ol'), true)
            && null !== SourceDom::documentVariantRoot($element)
            && $this->discovery->hasOnlyNestedListDestinations($element)
            && ! $this->discovery->isInsideCapturedDialogPanel($element)
            && ( null === $navigationContext->toggleSuppressor()
                || '' !== $navigationContext->toggleSuppressor()->inlineMirrorMarker($element)
                || 'never' === $navigationContext->session()->navigationProjectionState()->currentOverlayMode($element) ) ) {
            // A layout wrapper owns the occurrence's containing box, not the
            // list. Keep it around the recursively converted native menu.
            return null;
        }

        // A navigation item cannot retain a bound dialog trigger on its li.
        // Keep the source list in that case, and keep route-bound dialog links
        // in their own markup as well.
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement
                && (('li' === strtolower($descendant->tagName) && SourceDom::isBoundCapturedDialogTrigger($descendant))
                    || ('menu' === strtolower(trim(SourceDom::attr($descendant, 'aria-haspopup')))
                        && '' === trim($descendant->textContent ?? '')
                        && (SourceDom::isBoundCapturedDialogTrigger($descendant) || $descendant->hasAttribute(CaptureEvidence::DIALOG_TRIGGER)))
                    || 'details' === strtolower($descendant->tagName)
                    || ('a' === strtolower($descendant->tagName) && $descendant->hasAttribute('data-blocks-engine-route-state') && $this->discovery->isInsideDialog($descendant))) ) {
                return null;
            }
        }

        // Repeated heading/list pairs are document navigation sections, not one
        // flat menu. Let normal heading and list conversion preserve each pair.
        if ( $this->discovery->isDirectSectionedListNavigation($element)
            || ( in_array(strtolower($element->tagName), array( 'ul', 'ol' ), true)
                && $element->parentNode instanceof DOMElement
                && $this->discovery->isDirectSectionedListNavigation($element->parentNode) )
        ) {
            return null;
        }

        // A row of button-styled links (e.g. `<div class="stream-links"><a
        // class="stream-btn">…</a>…</div>`) is a call-to-action button group, not
        // site navigation. It matched here only because a container token like
        // `links` looks navigational, but its anchors carry button signals and
        // belong to the buttons pattern, which preserves their pill geometry and
        // styling. Defer so navigation does not flatten them into menu items.
        // A current-page link run is site navigation even when its padded
        // items look like buttons: the route selection proves the menu. So is
        // a menu panel a toggle opens, adopted in place as the dialog: the
        // phone menu pads its links as tap targets, not as calls to action.
        if ( 'nav' !== strtolower($element->tagName) && ! $this->discovery->hasDirectListNavigationSignal($element) && ! MenuVocabulary::isCurrentPageLinkRun($element) && ! CapturedDialogConverter::isAdoptedPanel($element) && $this->discovery->hasButtonStyledLinkChildren($element, $navigationContext) ) {
            return null;
        }

        // A links list whose anchors lay out several text children as grid or
        // flex items is a list of structured rows, not menu labels: core
        // navigation would fold each anchor's columns into one label (#8231).
        if ( 'nav' !== strtolower($element->tagName) && $this->discovery->hasStructuredLayoutAnchors($element, $navigationContext) ) {
            return null;
        }

        // The carrier is offered the container BEFORE the deferral guard. Both
        // exist to stop a branding anchor being absorbed as a menu item, but the
        // carrier does it by emitting the brand as its own block beside a real
        // core/navigation, where the guard does it by giving up on the container
        // entirely. Consulting the guard first inverted the two: an anchor whose
        // class sits outside the brand vocabulary reached the carrier, while the
        // same markup naming itself `brand` deferred to a generic group and a
        // wp:list of raw anchors — no core/navigation for WordPress to mark the
        // current page in, and destinations left as inner-HTML hrefs rather than
        // a navigation-link `url`. The guard still catches every container the
        // carrier declines, so nothing it protected loses that protection.
        $carrierFallbacks = array();
        $hoisted = $this->brandAnchorCarrier($element, $carrierFallbacks, $presentationAttributes, $innerHtml, $createBlock, $context->recursiveConverter(), $navigationContext, $context->images());
        if ( null !== $hoisted ) {
            return new PatternRecognitionResult($hoisted, $carrierFallbacks);
        }

        // The direct brand carrier cannot erase intervening authored layout
        // wrappers. Keep that structure on the normal native group/heading path
        // when a home wordmark is independently owned beside the menu list.
        if ( $this->discovery->hasIndependentHeadingBrand($element) ) {
            return null;
        }

        if ( $this->discovery->hasNavigationChrome($element) ) {
            return null;
        }

        if ( $this->hasDirectBrandingAnchorBesideListNavigation($element, $innerHtml) ) {
            return null;
        }

        $directAnchors = array();
        $listItems = array();
        $links = $this->items->navigationBlocks($element, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, false, false, $directAnchors, $listItems);

        if ( array() === $links ) {
            return $this->menuRowBesideControls($element, $context, $presentationAttributes, $innerHtml, $createBlock, $navigationContext);
        }

        // Captured dialog chrome can accompany menu items, but is not a
        // menu by itself. Keep the already retained chrome under its source
        // wrapper: recursing into it would reclassify the captured controls
        // and let their presentation participate in site-wide style inference.
        if ( array() === array_filter($links, static fn (array $block): bool => 'core/html' !== ($block['blockName'] ?? '')) ) {
            $attrs = $presentationAttributes($element);
            $attrs['tagName'] = strtolower($element->tagName);
            if ( '' !== ($label = trim(SourceDom::attr($element, 'aria-label'))) ) {
                $attrs['ariaLabel'] = $label;
            }
            return new PatternRecognitionResult($createBlock('core/group', $attrs, $links, $element));
        }

        $label = $this->discovery->directSectionLabel($element);
        $listSource = null === $navigationContext->toggleSuppressor()
            ? $this->discovery->navigationListSource($element)
            : $navigationContext->session()->navigationProjectionState()->model($element)?->listSource;
        $listStacksInOwnHost = $this->discovery->shouldSplitLandmarkOwnership($element, $listSource, $navigationContext);
        $landmarkScrollsList = $navigationContext->scrollsSizedList($element, $listSource);
        $splitLandmarkOwnership = $listStacksInOwnHost || $landmarkScrollsList;
        // Under split ownership core/navigation stands in for the list
        // and a core/group keeps the wrapper; the list is then the element whose
        // classes and declarations the navigation block carries.
        $navigationSource = $splitLandmarkOwnership && $listSource instanceof DOMElement ? $listSource : $element;
        $navigationAttrs = $label instanceof DOMElement
            ? $this->responsive->nestedLabeledNavigationAttributes($element, $presentationAttributes)
            : $this->responsive->navigationContainerAttributes($navigationSource, $presentationAttributes, $navigationContext);
        $navigationAttrs = $this->responsive->withResolvedVerticalNavigationOrientation($navigationAttrs, $navigationSource, $navigationContext);
        $navigationAttrs = $this->responsive->withResolvedNonFlexNavigationLayout($navigationAttrs, $navigationSource, $navigationContext);
        $navigationAttrs = $this->responsive->withNoWrapNavigationRow($navigationAttrs, $navigationSource, $listSource, $navigationContext);
        $navigationAttrs = $this->responsive->withCollapsedItemBand($navigationAttrs, $navigationSource, $navigationContext);
        if ( $splitLandmarkOwnership && $navigationContext->isOutOfFlow($element)
            && $listSource instanceof DOMElement && ! $this->responsive->isResolvedNavigationRow($listSource, $navigationContext) ) {
            // Persist a positioned rail's stack, but let an authored list row keep
            // its resolved layout: landmark positioning says nothing about orientation.
            $navigationAttrs['layout'] = array( 'type' => 'flex', 'orientation' => 'vertical' );
        }
        $navigationAttrs = $this->responsive->withClassName($navigationAttrs, $navigationContext->toggleSuppressor()?->inlineMirrorMarker($element) ?? '');
        $navigationAttrs['overlayMenu'] = $this->responsive->overlayMenu($element, $navigationContext);
        if ( 'never' === $navigationAttrs['overlayMenu'] && ! $label instanceof DOMElement ) {
            $navigationAttrs = $this->responsive->withStackedBlockListLayout($navigationAttrs, $navigationSource, $listSource, $navigationContext);
        }
        if ( 'mobile' === $navigationAttrs['overlayMenu'] ) {
            $navigationAttrs = $this->responsive->withClassName($navigationAttrs, 'blocks-engine-native-responsive-navigation');
            // The root is a wrapper around an inline-level source list (a
            // centred collapse panel): Core's container is the list's own
            // box, laid out by the list's rules rather than a flex row.
            if ( $listSource instanceof DOMElement && $listSource !== $navigationSource
                && in_array(strtolower($listSource->tagName), array( 'ul', 'ol' ), true)
                && ! in_array(strtolower($navigationSource->tagName), array( 'ul', 'ol', 'menu' ), true)
                && in_array(CssValueInspector::comparable(CssValueInspector::withoutImportant($navigationContext->styleResolver()->authorViewport->reference($listSource, array( 'display' ))['display'] ?? '')), array( 'inline-block', 'inline' ), true) ) {
                $navigationAttrs = $this->responsive->withClassName($navigationAttrs, NavigationResponsiveProjection::LIST_WRAPPER_NAVIGATION_CLASS);
            }
        }
        $navigationAttrs = $this->responsive->withClassName($navigationAttrs, $navigationContext->mergedDeviceNavigationMarker($element, $navigationSource));
        if ( 'mobile' === $navigationAttrs['overlayMenu'] ) {
            $navigationAttrs = $this->responsive->withResponsiveToggleMarker($navigationAttrs, $element, $navigationContext);
            $navigationAttrs = $this->responsive->withResponsiveOverlayMarker($navigationAttrs, $element, $navigationContext);
            $navigationAttrs = $this->responsive->withInlineNavigationDisplay($navigationAttrs, $element, $navigationContext);
            if ( null === $listSource && $this->linksAreDirectAnchorsOf($links, $directAnchors, $element) ) {
                [ $navigationAttrs, $links ] = $navigationContext->projectedNavigation()?->withRestingItems($navigationAttrs, $links, $directAnchors, $element) ?? array( $navigationAttrs, $links );
            }
        }
        if ( 'never' === $navigationAttrs['overlayMenu'] ) {
            $navigationAttrs = $navigationContext->projectedNavigation()?->withScrollControls($navigationAttrs, $element) ?? $navigationAttrs;
        }
        if ( $label instanceof DOMElement ) {
            $navigationAttrs = $this->responsive->withLabeledNavigationLayout($navigationAttrs, $element, $listSource, $navigationContext);
        }
        $inlineLinks = null === $listSource && ! $label instanceof DOMElement && 'never' === $navigationAttrs['overlayMenu']
            && $this->linksAreDirectAnchorsOf($links, $directAnchors, $navigationSource)
            && $this->responsive->projectInlineLinkFlow($navigationAttrs, $links, $navigationSource, $directAnchors, $navigationContext);
        if ( $inlineLinks || $listSource instanceof DOMElement && 'never' === $navigationAttrs['overlayMenu']
            && $this->responsive->projectInlineListFlow($navigationAttrs, $links, $listSource, $listItems, $navigationContext) ) {
            $navigationAttrs['layout'] = array( 'type' => 'default' );
        } else {
            $navigationAttrs = $this->responsive->withResolvedListPackingJustification(
                $navigationAttrs,
                $listSource instanceof DOMElement ? $listSource : $element,
                $navigationContext
            );
        }

        $navigationAttrs = $this->responsive->withSourcePanelListDisplay($navigationAttrs, $element, $listSource, $navigationContext, $navigationSource);

        // Declare responsive-overlay intent explicitly so the saved block carries
        // its interactive behavior in the content itself rather than relying on
        // WordPress applying the block.json `overlayMenu` default at render time.
        // `mobile` matches the core default: WP renders the responsive overlay
        // container and enqueues the `navigation/view` Interactivity module so the
        // hamburger menu functions on the rendered site (#native-interactivity).
        $linkStyles = $navigationContext->session()->generatedSupportStylesheetState();
        $commonTextAttrs = $this->responsive->commonNavigationLinkTextAttributes($links, $linkStyles);
        if ( $listSource instanceof DOMElement || $inlineLinks ) {
            unset($commonTextAttrs['style']['typography']);
        }
        if ( $listSource instanceof DOMElement ) {
            if ( ! $splitLandmarkOwnership ) {
                // In-flow core/navigation still owns the source list directly.
                // Its generated list needs the existing single-box reset.
                $navigationContext->sourceTargetProjection()?->record(
                    SourceDom::elementSelector($listSource),
                    '.wp-block-navigation.blocks-engine-list-navigation>.wp-block-navigation__container',
                    'padding:0!important;margin:0!important;border-width:0!important'
                );
            }
            $this->responsive->projectBlockListDisplay($listSource, $navigationContext, $listStacksInOwnHost);
        }
        $navigationAttrs = array_replace_recursive(
			$navigationAttrs,
            $commonTextAttrs
        );
        // core/navigation collapses the wrappers a builder places between the
        // list item and its anchor, and source rules commonly style the menu
        // through those wrappers' classes. Carry the classes every item shares
        // so those rules keep matching; taking only the shared set excludes
        // route-current state, which would otherwise differ per document and
        // fragment a shared shell into one template part per page.
        $sharedWrapperClasses = $this->items->sharedReplacedWrapperClassNames($element, $navigationContext);
        if ( '' !== $sharedWrapperClasses ) {
            foreach ( $links as $linkIndex => $link ) {
                // Retained source boxes already carry their own classes in
                // anchor metadata; repeating them on the LI paints them twice.
                if ( in_array($link['blockName'] ?? '', array( 'core/navigation-link', 'core/navigation-submenu' ), true)
                    && ! isset($link['attrs']['metadata']['blocksEngineNavigationAnchor']['boxes']) ) {
                    $links[$linkIndex]['attrs'] = $this->responsive->withClassName(ArrayField::array($link, 'attrs'), $sharedWrapperClasses);
                }
            }
        }
        // Presentation the source inherits is recorded for CSS delivery rather
        // than written onto the block, so documents that share this shell keep
        // identical markup and continue to collapse into one template part.
        $authorClasses = $this->responsive->authorClassNames((string) ($navigationAttrs['className'] ?? ''));
        $navigationAttrs = $this->responsive->withNavigationLinkColorClasses($navigationAttrs, $links);

        $navigationAttrs = $this->responsive->withProjectedFontFamily($navigationAttrs, $navigationSource, $navigationContext);
        $navigationAttrs = $this->responsive->withClassName($navigationAttrs, $navigationContext->navigationListHostIdentity($navigationSource, 'never' === ($navigationAttrs['overlayMenu'] ?? '') && !$this->responsive->hasProjectedGridList($navigationAttrs) ? $listSource : null, 'default' === ($navigationAttrs['layout']['type'] ?? '') ? ($navigationAttrs['style']['spacing']['blockGap'] ?? null) : null));
        $navigationAttrs = $this->responsive->withSourceSubmenuIndicator($navigationAttrs, $element, $navigationContext);
        $ownsLinkColor = isset($navigationAttrs['customTextColor']);
        // The size of inline links must not resize the line they sit in.
        if ( ! $inlineLinks ) $navigationAttrs = $this->responsive->withSharedLinkText($navigationAttrs, $links, $directAnchors, $listItems, $navigationSource, $navigationContext);
        if ( null === $listSource && ! $label instanceof DOMElement && 'never' === $navigationAttrs['overlayMenu'] ) {
            if ( 1 === count($directAnchors) && $this->linksAreDirectAnchorsOf($links, $directAnchors, $navigationSource) ) {
                $navigationAttrs = $navigationContext->withSingleBlockAnchorFill($navigationSource, $directAnchors[0], $navigationAttrs);
            } elseif ( count($links) === $navigationSource->childElementCount && ! isset($navigationAttrs['style']['spacing']['blockGap'])
                && $navigationContext->isTightBlockAnchorCellRow($navigationSource) ) {
                $navigationAttrs['style']['spacing']['blockGap'] = '0px';
            }
        }
        if ( $navigationContext->styleResolver()->isRightToLeft($navigationSource) ) {
            $navigationAttrs = $this->responsive->withClassName($navigationAttrs, NavigationResponsiveProjection::RIGHT_TO_LEFT_CLASS);
        }
        $navigation = $createBlock('core/navigation', $navigationAttrs, $links, $navigationSource);
        // Presentation recovery and container resets must target the created
        // block's importer identity when the source carries only core classes.
        $scopedClasses = $this->responsive->scopedNavigationClasses($authorClasses, $navigation);
        $navigationContext->recordInheritedPresentation($navigationSource, $scopedClasses, ! $this->discovery->hasDirectListItemCorrespondence($listSource), $ownsLinkColor);
        // WordPress copies the emitted block's classes onto its inner list.
        $navigationContext->recordNavigationContainerReset(
            $navigationSource,
            $scopedClasses,
            $listSource
        );
        if ( null === $listSource && ! $label instanceof DOMElement && $this->linksAreDirectAnchorsOf($links, $directAnchors, $navigationSource) ) {
            $navigationContext->recordBareAnchorRowStretch($navigationSource, $scopedClasses);
        }
        if ( $inlineLinks ) {
            $navigationContext->recordInlineLinkDisplay($navigationSource, $directAnchors[0]);
        }
        $this->items->recordNavigationSources($links, $directAnchors, $listItems, $navigationSource, $navigationContext);

        if ( $listSource instanceof DOMElement && 'never' === $navigationAttrs['overlayMenu'] ) {
            $navigation = $this->wrapListBoxes($navigation, $element, $listSource, $listItems, $directAnchors, $context, $navigationContext);
        }

        if ( ! $label instanceof DOMElement ) {
            if ( $splitLandmarkOwnership ) {
                $mobile = 'mobile' === ($navigationAttrs['overlayMenu'] ?? '');
                $grid = $this->responsive->hasProjectedGridList($navigationAttrs);
                $carrier = $mobile && $grid ? $this->responsive->gridListLandmarkClass($element, $navigationContext) : '';
                return new PatternRecognitionResult(
                    $createBlock(
                        'core/group',
                        $this->responsive->withClassName(
                            $this->responsive->withClassName(
                                array_merge($presentationAttributes($element), array( 'tagName' => strtolower($element->tagName) )),
                                $mobile && !$grid ? self::SIDEBAR_NAVIGATION_CARRIER_CLASS : $carrier
                            ),
                            $landmarkScrollsList
                                ? self::SCROLLING_LANDMARK_CLASS . ($navigationContext->submenusEscapeLandmark($element, $listSource) ? ' ' . self::UNCLIPPED_SUBMENU_CLASS : '')
                                : ''
                        ),
                        array( $navigation ),
                        $element
                    )
                );
            }
            return new PatternRecognitionResult($navigation);
        }

        $labelTag = strtolower($label->tagName);
        $labelBlock = preg_match('/^h([1-6])$/', $labelTag, $matches)
            ? $createBlock('core/heading', array_merge($presentationAttributes($label), array(
                'content' => $innerHtml($label),
                'level' => (int) $matches[1],
            )), array(), $label)
            : $createBlock('core/paragraph', array_merge($presentationAttributes($label), array(
                'content' => $innerHtml($label),
            )), array(), $label);

        return new PatternRecognitionResult(
            $createBlock('core/group', array_merge($presentationAttributes($element), array( 'tagName' => 'div' )), array( $labelBlock, $navigation ), $element)
        );
    }

    /**
     * Keep the boxes that space or clip the complete list in source order.
     * Combining them would change margin collapse and the clip's content
     * area. A box around only one branch cannot wrap the entire emitted menu.
     *
     * @param array<string, mixed> $navigation
     * @param list<DOMElement> $listItems
     * @param list<DOMElement> $directAnchors
     * @return array<string, mixed>
     */
    private function wrapListBoxes(array $navigation, DOMElement $landmark, DOMElement $list, array $listItems, array $directAnchors, PatternContext $context, NavigationPatternContext $navigationContext): array
    {
        if ( array() === $listItems || ! $this->discovery->containsNode($landmark, $list) ) {
            return $navigation;
        }
        $author = $navigationContext->styleResolver()->authorViewport;
        $properties = array('max-height', 'overflow', 'overflow-y');
        $items = array_merge($listItems, $directAnchors);
        for ( $wrapper = $list->parentNode; $wrapper instanceof DOMElement && ! $wrapper->isSameNode($landmark); $wrapper = $wrapper->parentNode ) {
            // Keep each source box so its stylesheet can still change
            // spacing or clipping at a breakpoint.
            if ( ! self::clipsListHeight($author->collapsed($wrapper, $properties))
                && ! self::clipsListHeight($author->reference($wrapper, $properties))
                && ! self::wrapperDeclaresSpacing($wrapper, $navigationContext) ) {
                continue;
            }
            foreach ( $items as $item ) {
                if ( ! $this->discovery->containsNode($wrapper, $item) ) {
                    continue 2;
                }
            }
            $navigation = $this->createBlock->createBlock('core/group', $context->presentationAttributes($wrapper), array($navigation), $wrapper);
        }
        return $navigation;
    }

    private static function wrapperDeclaresSpacing(DOMElement $wrapper, NavigationPatternContext $context): bool
    {
        // Use conditional declarations for recognition only. The retained
        // group's source identity lets the author stylesheet own the cascade.
        $declared = $context->styleResolver()->conditionalStyle()->authorDeclaredValuesAtAnyViewport($wrapper, null);
        foreach ( $declared as $property => $values ) {
            if ( ! preg_match('/^(?:margin|padding)(?:-|$)/', $property)
                && ! preg_match('/^border(?:-(?:top|right|bottom|left|block|inline)(?:-(?:start|end))?)?(?:-(?:width|style))?$/', $property) ) {
                continue;
            }
            foreach ( $values as $value ) {
                $value = CssValueInspector::comparable($value);
                if ( str_starts_with($property, 'border') ) {
                    $tokens = CssValueSplitter::splitTopLevelWhitespace($value);
                    if ( str_ends_with($property, '-style') ) {
                        if ( array() === array_diff($tokens, array('none', 'hidden')) ) {
                            continue;
                        }
                    } elseif ( ! str_ends_with($property, '-width') ) {
                        // A shorthand sets one width and style for the box
                        // or side. Inert resets like `border:0 solid` own no space.
                        foreach ( $tokens as $token ) {
                            if ( in_array($token, array('none', 'hidden'), true) || ! CssValueInspector::isNonZero($token) ) {
                                continue 2;
                            }
                        }
                    }
                }
                if ( CssValueInspector::isNonZero($value) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param array<string, string> $declarations In cascade order, weakest first. */
    private static function clipsListHeight(array $declarations): bool
    {
        if ( in_array(CssValueInspector::declared($declarations, 'max-height'), array('', 'none'), true) ) {
            return false;
        }
        $overflowY = '';
        foreach ( $declarations as $property => $value ) {
            $value = CssValueInspector::comparable($value);
            if ( 'overflow' === $property ) {
                $axes = CssValueSplitter::splitTopLevelWhitespace($value);
                $overflowY = $axes[1] ?? $axes[0] ?? '';
            } elseif ( 'overflow-y' === $property ) {
                $overflowY = $value;
            }
        }
        return in_array($overflowY, array('hidden', 'clip'), true);
    }

    /** Whether a link names the previous or next entry, which is pagination rather than a menu destination. */
    private function linksAdjacentEntry(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('a') as $link ) {
            if ( array() !== array_intersect(array( 'prev', 'next' ), SourceDom::tokens(strtolower(SourceDom::attr($link, 'rel')))) ) {
                return true;
            }
        }
        return false;
    }

    public function recognizeLabeledSection(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
    {
        $converter = $context->recursiveConverter();
        $navigationContext = $context->navigationContext();
        if ( 'nav' === strtolower($element->tagName) || null === $converter || null === $navigationContext || $this->linksAdjacentEntry($element) ) {
            return null;
        }

        $heading = null;
        $anchors = array();
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }
            if ( $child instanceof DOMElement && $this->discovery->isNavigationSectionHeading($child) ) {
                if ( $heading instanceof DOMElement ) {
                    return null;
                }
                $heading = $child;
                continue;
            }
            if ( $child instanceof DOMElement && 'a' === strtolower($child->tagName) && '' !== trim($child->textContent ?? '') ) {
                $anchors[] = $child;
                continue;
            }
            return null;
        }

        if ( ! $heading instanceof DOMElement || array() === $anchors ) {
            return null;
        }
        // Narrower than MenuVocabulary::containsMenuToken(): this speculative
        // heading+anchors pattern only treats '.', '_', '-'-delimited tokens as
        // a container signal, so incidental punctuation (e.g. class="nav.foo")
        // does not pull unrelated sections into navigation lowering.
        $name = strtolower(trim(SourceDom::attr($element, 'class') . ' ' . SourceDom::attr($element, 'id')));
        $hasContainerSignal = MenuVocabulary::isMenuLandmark($element)
            || (bool) preg_match('/(?:^|[\s_-])(?:' . MenuVocabulary::menuTokenRegexFragment() . ')(?:$|[\s_-])/', $name);
        if ( ! $hasContainerSignal && preg_match('/^h[1-6]$/i', $heading->tagName) ) {
            return null;
        }

        $discardedFallbacks = array();
        $blocks = array($converter->element($heading, $discardedFallbacks, true));
        $links = array();
        foreach ( $anchors as $anchor ) {
            $links[] = $this->createBlock->createBlock('core/navigation-link', array_filter(array(
                'label' => SourceDom::innerHtmlWithProjectedMarkers(
                    $anchor,
                    static fn (DOMElement $labelElement): array => $navigationContext->sourcePresentationMarkers($labelElement),
                    static fn (DOMElement $labelElement): string => $navigationContext->serializedInlineStyle($labelElement)
                ),
                'url' => SourceDom::safeNavigationUrl(SourceDom::attr($anchor, 'href')),
                'kind' => 'custom',
            ), static fn ($value): bool => '' !== $value), array(), $anchor);
        }
        $overlayMenu = $this->responsive->overlayMenu($element, $navigationContext);
        $navigationAttrs = array('overlayMenu' => $overlayMenu);
        if ( 'mobile' === $overlayMenu ) {
            $navigationAttrs['className'] = 'blocks-engine-native-responsive-navigation';
            $navigationAttrs = $this->responsive->withResponsiveOverlayMarker($navigationAttrs, $element, $navigationContext);
        }
        $blocks[] = $this->createBlock->createBlock('core/navigation', $navigationAttrs, $links, $element);

        return new PatternRecognitionResult(
            $this->createBlock->createBlock('core/group', $context->presentationAttributes($element), array_values(array_filter($blocks)), $element)
        );
    }

    /**
     * A nav container that holds a brand beside its link cluster authors THREE
     * elements — the landmark, the brand, and the menu — each with its own CSS
     * rule. Folding all three into one core/navigation makes the brand a menu
     * item: the landmark's own box rules then compete with the menu list's rules
     * on a single element, and would require a source-only attribute that
     * core/navigation-link does not register.
     *
     * Emit the landmark as a carrier group instead, holding the brand block and
     * a core/navigation built from the link cluster alone. Structural position
     * does the work a class allowlist used to do — a direct-child brand outside
     * the cluster — but position alone cannot tell a brand from an ordinary menu
     * item that happens to sit outside the list, so the brand must also read as
     * a brand: a lockup (element children) or a brand/logo cue. A bare
     * `<a>Home</a>` beside the list stays a menu item. A non-anchor wordmark
     * such as `<span class="brand">Northwind</span>` qualifies by that same cue
     * and is emitted as its own native block rather than a synthetic paragraph.
     *
     * Not covered: an anchor holding only an image with no accessible name is
     * classified as navigation chrome before it reaches the brand test, so an
     * image-only logo is still dropped — as it is without this carrier.
     *
     * The carrier is restricted to a real `<nav>` landmark. That is load-bearing,
     * not cosmetic: a consumer's raw-anchor link resolution scopes by lexical
     * `<nav>` ancestry, so a brand hoisted out of the link set keeps its resolved
     * URL only while it renders inside a `<nav>`. A `div` carrier would put the
     * brand outside both that pass and the block pass that rewrites
     * `wp:navigation-link`, losing coverage the folded shape had.
     *
     * `hasDirectBrandingAnchorBesideListNavigation()` runs first and keeps
     * deferring the shapes it already recognises, so this covers exactly the
     * containers that would otherwise absorb the brand.
     *
     * @param list<array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    private function brandAnchorCarrier(DOMElement $element, array &$fallbacks, callable $presentationAttributes, callable $innerHtml, callable $createBlock, ?PatternTreeConverter $converter, NavigationPatternContext $navigationContext, ?ImageLowering $images): ?array
    {
        if ( null === $converter ) {
            return null;
        }

        if ( 'nav' !== strtolower($element->tagName) ) {
            return null;
        }

        $anchor = null;
        $cluster = null;
        $brandLeads = true;
        $extras = array();
        $order = array();
        $buttonSignals = new ButtonSignalClassifier();
        $nonAnchorShape = $this->discovery->nonAnchorBrandNavigationShape($element);
        if ( null !== $nonAnchorShape ) {
            $anchor = $nonAnchorShape['brand'];
            $cluster = $nonAnchorShape['cluster'];
            $brandLeads = $nonAnchorShape['brand_leads'];
            $order = $brandLeads
                ? array( array( 'kind' => 'brand' ), array( 'kind' => 'cluster' ) )
                : array( array( 'kind' => 'cluster' ), array( 'kind' => 'brand' ) );
        }

        // A landmark often wraps its row in one authored layout box
        // (`<nav><div class="container">brand, links, CTA</div></nav>`).
        // That box owns the row's width, centring and flex distribution, so
        // the carrier reads the row inside it and keeps the box as its own
        // group instead of folding brand, links and CTA into one flat menu.
        $layoutWrapper = null === $nonAnchorShape ? $this->discovery->carrierLayoutWrapper($element) : null;
        $scope = $layoutWrapper ?? $element;

        foreach ( null === $nonAnchorShape ? $scope->childNodes : array() as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType ) {
                continue;
            }

            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }

            if ( ! $child instanceof DOMElement ) {
                return null;
            }

            if ( $this->discovery->isNavigationChromeElement($child)
                && ! ( 'a' === strtolower($child->tagName) && $this->discovery->readsAsBrandAnchor($child) )
            ) {
                // Chrome that scripts drive at runtime is not decoration: a
                // carrier group would drop it, so keep the source shape.
                if ( ($navigationContext->runtimeIslands()?->isRuntimeDomTarget($child) ?? false) || $this->discovery->containsDialogCloseTarget($child) || SourceDom::isBoundCapturedDialogTrigger($child) ) {
                    return null;
                }
                continue;
            }

            if ( $this->discovery->shouldSkipNavigationChild($child, $scope, $navigationContext) ) {
                continue;
            }

            // Block-level content inside the anchor is no obstacle here: the
            // carrier converts the anchor rather than flattening it into a menu
            // item label, so a lockup built from a heading survives whole.
            if ( 'a' === strtolower($child->tagName) ) {
                if ( '' === $this->items->anchorLabel($child, $innerHtml) ) {
                    return null;
                }

                if ( ! $anchor instanceof DOMElement ) {
                    if ( ! $this->discovery->readsAsBrandAnchor($child) ) {
                        return null;
                    }

                    $anchor = $child;
                    $brandLeads = ! $cluster instanceof DOMElement;
                    $order[] = array( 'kind' => 'brand' );
                    continue;
                }

                // A second anchor beside the brand and the menu is only carried
                // when it reads as a CALL TO ACTION — calm-lantern authors
                // `<a class="nav-cta">Book a Call</a>` after its list, and
                // declining the whole container over it cost that project its
                // entire navigation. Anything else stays ambiguous: position
                // alone cannot tell a CTA from an ordinary menu item sitting
                // outside the list, so the container still defers and the anchor
                // is absorbed into the menu exactly as it is today.
                if ( ! $buttonSignals->hasTransformSignal($child, $navigationContext->resolvedStyle($child)) ) {
                    return null;
                }

                $extras[] = $child;
                $order[] = array( 'kind' => 'extra', 'index' => count($extras) - 1 );
                continue;
            }

            if ( $cluster instanceof DOMElement ) {
                return null;
            }

            $cluster = $child;
            $order[] = array( 'kind' => 'cluster' );
        }

        if ( ! $anchor instanceof DOMElement || ! $cluster instanceof DOMElement ) {
            return null;
        }

        // Only this carrier may split a list and trailing CTA controls. The
        // wrapper still owns both blocks, including its responsive visibility;
        // ordinary navigation recognition must not absorb these controls.
        $clusterWrapper = null;
        $clusterControls = array();
        $clusterMenu = null;
        foreach ( $cluster->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType
                || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            if ( null === $clusterMenu && $child instanceof DOMElement
                && in_array(strtolower($child->tagName), array( 'ul', 'ol' ), true) ) {
                $clusterMenu = $child;
                continue;
            }
            if ( $clusterMenu instanceof DOMElement && $child instanceof DOMElement
                && ( 'button' === strtolower($child->tagName)
                    || ( 'a' === strtolower($child->tagName)
                        && $buttonSignals->hasTransformSignal($child, $navigationContext->resolvedStyle($child)) ) )
                && ! $this->discovery->isNavigationChromeElement($child) ) {
                $clusterControls[] = $child;
                continue;
            }
            $clusterControls = array();
            break;
        }
        if ( array() !== $clusterControls && $clusterMenu instanceof DOMElement ) {
            $clusterWrapper = $cluster;
            $cluster = $clusterMenu;
        }

        // Settle every cheap structural question before converting anything.
        // Both conversions below run against the real block factory and record
        // provenance and runtime islands, so a bail after them leaves recorded
        // side effects behind for output that was never emitted.
        if ( 2 > $cluster->getElementsByTagName('a')->length ) {
            return null;
        }

        $links = array();
        $directAnchors = array();
        $listItems = array();
        if ( $cluster->isSameNode($element) ) {
            foreach ( $element->childNodes as $child ) {
                if ( $child instanceof DOMElement && 'a' === strtolower($child->tagName) && '' !== $this->items->anchorLabel($child, $innerHtml) ) {
                    $links[] = $this->items->navigationLinkBlock($child, $presentationAttributes, $innerHtml, $createBlock, $child, $navigationContext);
                    $directAnchors[] = $child;
                }
            }
        } else {
            $clusterAnchors = null;
            $links = $this->items->navigationBlocks($cluster, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, false, true, $clusterAnchors, $listItems);
            // Retain the responsive visibility contract when the layout carrier
            // recognizes a link run before ordinary navigation flattens it.
            $links = $this->items->withFlattenedWrapperVisibility($links, $cluster, $navigationContext);
        }
        if ( 2 > count($links) ) {
            return null;
        }

        // An anchor that only converts to an HTML fallback would trade a menu
        // item for raw markup; keep today's shape rather than lose the block.
        // A phrasing wordmark is created without a source element so the
        // inline-to-paragraph path does not attach the synthetic wrapper class.
        // Only a lone image lowers to a linked core/image: a logo beside the
        // site name keeps its text through the ordinary anchor conversion.
        $brandImage = 'a' === strtolower($anchor->tagName) && 1 === $anchor->getElementsByTagName('img')->length
            && null !== $images && ! $images->hasVisibleLinkText($anchor)
            ? $anchor->getElementsByTagName('img')->item(0)
            : null;
        $brand = $brandImage instanceof DOMElement && null !== $images
            ? $images->convertImage($brandImage, null, null, $anchor)
            : ( null !== $nonAnchorShape && in_array(strtolower($anchor->tagName), array( 'span', 'strong', 'em', 'b', 'i', 'small' ), true)
            ? $createBlock(
                'core/paragraph',
                array_merge($presentationAttributes($anchor), array( 'content' => $innerHtml($anchor) )),
                array()
            )
            : $converter->element($anchor, $fallbacks, true) );
        $brandName = is_array($brand) ? (string) ($brand['blockName'] ?? '') : '';
        if ( '' === $brandName || 'core/html' === $brandName ) {
            return null;
        }

        // The link cluster owns the navigation block's presentation: it is the
        // element core/navigation stands in for, so the menu list's className
        // stays with the menu instead of being copied onto the landmark.
        $navigationAttrs = $cluster->isSameNode($element)
            ? array()
            : $this->responsive->navigationContainerAttributes($cluster, $presentationAttributes, $navigationContext);
        $navigationAttrs = $this->responsive->withCollapsedItemBand($navigationAttrs, $cluster, $navigationContext);
        $listSource = $this->discovery->navigationListSource($cluster);
        $splitLandmarkOwnership = $this->discovery->shouldSplitLandmarkOwnership($element, $listSource, $navigationContext);
        if ( $splitLandmarkOwnership && $listSource instanceof DOMElement
            && ! $this->responsive->isResolvedNavigationRow($listSource, $navigationContext) ) {
            // Stack a split landmark's semantic list unless the list itself is
            // authored as a row: a sticky, fixed or absolute landmark keeps its
            // list's flow axis.
            $navigationAttrs['layout'] = array( 'type' => 'flex', 'orientation' => 'vertical' );
        }
        $navigationAttrs = $this->responsive->withNoWrapNavigationRow($navigationAttrs, $cluster, $listSource, $navigationContext);
        $clusterSpacing = $this->responsive->resolvedNavigationSpacing($navigationContext->resolvedStyle($cluster));
        $blockGap = trim((string) ($clusterSpacing['blockGap'] ?? ''));
        if ( '' !== $blockGap ) {
            // A two-axis authored gap is valid CSS but cannot be inferred
            // from core/navigation's one-axis default. Keep the exact
            // cascade winner from the source cluster, whether it is a list
            // or a row of bare anchors: core renders the gap on its own
            // item container, which author rules on the cluster never reach.
            $navigationAttrs['style']['spacing']['blockGap'] = $blockGap;
            $navigationAttrs = $navigationContext->withBreakpointNavigationGap($navigationAttrs, $cluster, $listSource);
        }
        if ( $listSource instanceof DOMElement ) {
            if ( $this->responsive->resolvedStyleDeclaresFamily($navigationContext->resolvedStyle($element), 'padding') ) {
                $padding = ArrayField::array($clusterSpacing, 'padding');
                if ( array() !== $padding ) {
                    // The carrier adds an inner nav that the authored outer-nav
                    // selector also reaches. Inline source-list padding restores
                    // the generated host to the element it replaces.
                    $navigationAttrs['style']['spacing']['padding'] = $padding;
                }
            }
            // The brand carrier retains the existing in-flow list replacement
            // shape, so its generated list still needs one neutralized box.
            $navigationContext->sourceTargetProjection()?->record(
                SourceDom::elementSelector($listSource),
                '.wp-block-navigation.blocks-engine-list-navigation>.wp-block-navigation__container',
                'padding:0!important;margin:0!important;border-width:0!important'
            );
            $this->responsive->projectBlockListDisplay($listSource, $navigationContext, $splitLandmarkOwnership);
        }
        $navigationAttrs['overlayMenu'] = $this->responsive->overlayMenu($element, $navigationContext);
        $navigationAttrs = $this->responsive->withSourcePanelListDisplay($navigationAttrs, $element, $listSource, $navigationContext, $cluster);
        if ( 'mobile' === $navigationAttrs['overlayMenu'] ) {
            $navigationAttrs = $this->responsive->withClassName($navigationAttrs, 'blocks-engine-native-responsive-navigation');
        }
        $navigationAttrs = $this->responsive->withClassName($navigationAttrs, $navigationContext->mergedDeviceNavigationMarker($element, $cluster));
        if ( 'mobile' === $navigationAttrs['overlayMenu'] ) {
            $navigationAttrs = $this->responsive->withResponsiveToggleMarker($navigationAttrs, $element, $navigationContext);
            $navigationAttrs = $this->responsive->withResponsiveOverlayMarker($navigationAttrs, $element, $navigationContext);
            $navigationAttrs = $this->responsive->withInlineNavigationDisplay($navigationAttrs, $cluster, $navigationContext);
        }
        $isDirectDivCluster = 'div' === strtolower($cluster->tagName);
        $isDirectDivCascadeCollision = $isDirectDivCluster
            && $this->responsive->hasDirectNavigationBoxCollision(
                $navigationContext->resolvedStyle($element),
                $navigationContext->resolvedStyle($cluster)
            );
        if ( $isDirectDivCascadeCollision ) {
            $navigationAttrs = $this->responsive->withClassName($navigationAttrs, self::DIRECT_NAVIGATION_CLASS);
            $links = $this->responsive->markDirectNavigationLinkColors($links, $navigationContext->session()->generatedSupportStylesheetState());
            foreach ( array( 'margin', 'padding', 'max-width' ) as $family ) {
                if ( $this->responsive->resolvedStyleDeclaresFamily($navigationContext->resolvedStyle($element), $family)
                    && ! $this->responsive->resolvedStyleDeclaresFamily($navigationContext->resolvedStyle($cluster), $family)
                ) {
                    $marker = self::DIRECT_NAVIGATION_CLASS . '-reset-' . $family;
                    $navigationAttrs = $this->responsive->withClassName($navigationAttrs, $marker);
                    $navigationContext->sourceTargetProjection()?->record(
                        SourceDom::elementSelector($element),
                        '.wp-block-group.blocks-engine-brand-navigation-carrier>.wp-block-navigation.blocks-engine-direct-navigation.' . $marker,
                        'max-width' === $family ? 'max-width:none' : $family . ':0'
                    );
                }
            }
        }
        $linkStyles = $navigationContext->session()->generatedSupportStylesheetState();
        $commonTextAttrs = $this->responsive->commonNavigationLinkTextAttributes($links, $linkStyles);
        if ( $this->discovery->isListNavigationSource($cluster) ) {
            unset($commonTextAttrs['style']['typography']);
        }
        $navigationAttrs = array_replace_recursive($navigationAttrs, $commonTextAttrs);
        $navigationAttrs = $this->responsive->withNavigationLinkColorClasses($navigationAttrs, $links);

        $navigationAttrs = $this->responsive->withProjectedFontFamily($navigationAttrs, $cluster, $navigationContext);
        $navigationAttrs = $this->responsive->withClassName($navigationAttrs, $navigationContext->navigationListHostIdentity($cluster));
        $navigationAttrs = $this->responsive->withSourceSubmenuIndicator($navigationAttrs, $cluster, $navigationContext);
        $navigationAttrs = $this->responsive->withSharedLinkText($navigationAttrs, $links, $directAnchors, $listItems, $cluster, $navigationContext);
        if ( $navigationContext->styleResolver()->isRightToLeft($cluster) ) {
            $navigationAttrs = $this->responsive->withClassName($navigationAttrs, NavigationResponsiveProjection::RIGHT_TO_LEFT_CLASS);
        }
        $navigation = $createBlock('core/navigation', $navigationAttrs, $links, $cluster);
        // The cluster's classes travel onto this block and, through WordPress,
        // onto its inner list; keep what the cluster states placed once.
        $clusterClasses = $this->responsive->authorClassNames((string) ($navigationAttrs['className'] ?? ''));
        $navigationContext->recordNavigationContainerReset(
            $cluster,
            $this->responsive->scopedNavigationClasses($clusterClasses, $navigation),
            $listSource
        );

        // The carrier is the authored `<nav>`, so it keeps that tag (see above).
        // The authored `aria-label` does not come with it: core/group registers no
        // attribute that carries an accessible name, and inventing one would emit
        // exactly the unregistered comment attribute this carrier exists to stop.
        $carrierAttrs = $this->responsive->withClassName(
            array_merge($presentationAttributes($element), array( 'tagName' => 'nav' )),
            self::DIRECT_NAVIGATION_CARRIER_CLASS
        );
        if ( $splitLandmarkOwnership && 'mobile' === ($navigationAttrs['overlayMenu'] ?? '') ) {
            $carrierAttrs = $this->responsive->withClassName($carrierAttrs, self::SIDEBAR_NAVIGATION_CARRIER_CLASS);
        }

        $extraBlocks = array();
        foreach ( $extras as $extra ) {
            // A link beside the menu remains a link, not a new source of
            // site-wide button defaults. Preserve its authored anchor and
            // presentation without introducing button wrapper projections.
            $extraBlock = $layoutWrapper instanceof DOMElement
                ? $createBlock('core/paragraph', array_merge(
                    LoweredLinkHost::attributes($presentationAttributes($extra), $extra),
                    array( 'content' => SourceDom::outerHtml($extra) )
                ), array(), $extra)
                : $converter->element($extra, $fallbacks, true);
            $extraName = is_array($extraBlock) ? (string) ($extraBlock['blockName'] ?? '') : '';
            if ( '' === $extraName || 'core/html' === $extraName ) {
                return null;
            }
            $extraBlocks[] = $extraBlock;
        }
        // Past the last decline: the navigation is emitted, so its sources can
        // be recorded without leaving marks behind for output that never was.
        $this->items->recordNavigationSources($links, $directAnchors, $listItems, $cluster, $navigationContext);

        if ( $clusterWrapper instanceof DOMElement ) {
            $clusterBlocks = array( $navigation );
            foreach ( $clusterControls as $control ) {
                $clusterBlocks[] = $converter->element($control, $fallbacks, true);
            }
            $navigation = $createBlock('core/group', $presentationAttributes($clusterWrapper), $clusterBlocks, $clusterWrapper);
        }

        if ( array() === $extraBlocks ) {
            $children = $brandLeads ? array( $brand, $navigation ) : array( $navigation, $brand );
            if ( $layoutWrapper instanceof DOMElement ) {
                $children = array( $createBlock('core/group', $presentationAttributes($layoutWrapper), $children, $layoutWrapper) );
            }

            return $createBlock('core/group', $carrierAttrs, $children, $element);
        }

        // Authored order is the only order that reproduces the design: the CTA
        // sits where the source put it, not wherever the carrier finds room.
        $children = array();
        foreach ( $order as $slot ) {
            if ( 'brand' === $slot['kind'] ) {
                $children[] = $brand;
                continue;
            }
            if ( 'cluster' === $slot['kind'] ) {
                $children[] = $navigation;
                continue;
            }
            $children[] = $extraBlocks[$slot['index']];
        }
        if ( $layoutWrapper instanceof DOMElement ) {
            $children = array( $createBlock('core/group', $presentationAttributes($layoutWrapper), $children, $layoutWrapper) );
        }

        return $createBlock('core/group', $carrierAttrs, $children, $element);
    }

    /**
     * Whether the candidate wraps both a captured dialog opener and the panel
     * it opens, with the panel holding the menu that opener projects onto.
     */
    private function wrapsProjectedCapturedDialogOpener(DOMElement $element, NavigationPatternContext $navigationContext): bool
    {
        $toggles = $navigationContext->toggleSuppressor();
        if ( null === $toggles ) {
            return false;
        }
        foreach ( $element->getElementsByTagName('*') as $control ) {
            if ( ! $control instanceof DOMElement || ! $control->hasAttribute(CaptureEvidence::DIALOG_TRIGGER) ) {
                continue;
            }
            $key = trim($control->getAttribute(CaptureEvidence::DIALOG_TRIGGER));
            $panel = '' === $key ? null : $control->ownerDocument?->getElementById($key);
            if ( ! $panel instanceof DOMElement || $key !== $panel->getAttribute(CaptureEvidence::DIALOG_PANEL)
                || ! SourceDom::elementContains($element, $panel) ) {
                continue;
            }
            $navigation = $toggles->projectedNavigationTargetForControl($control);
            if ( $navigation instanceof DOMElement && SourceDom::elementContains($panel, $navigation) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A menu row that also holds controls which are not menu items, such as a
     * language switcher made of buttons. A dropdown button item proves the row
     * is a menu, so each run of menu items becomes one core/navigation and the
     * other children are converted on their own, in authored order, inside the
     * row's group. A row whose other children cannot convert natively is left
     * alone.
     */
    private function menuRowBesideControls(DOMElement $row, PatternContext $context, callable $presentationAttributes, callable $innerHtml, callable $createBlock, NavigationPatternContext $navigationContext): ?PatternRecognitionResult
    {
        $converter = $context->recursiveConverter();
        $trailingControl = $this->discovery->hasTrailingNavigationControl($row, $navigationContext);
        if ( null === $converter ) {
            // Toggle ownership probes have no recursive converter. The strict
            // item-set check still proves this landmark owns one native menu.
            return $trailingControl ? new PatternRecognitionResult($createBlock('core/group', array( 'tagName' => 'nav' ), array($createBlock('core/navigation', array(), array(), $row)), $row)) : null;
        }
        if ( ! $this->discovery->hasButtonDropdownChild($row) && ! $trailingControl ) {
            return null;
        }

        // A captured mobile menu that repeats this row belongs to the row's
        // own navigation. It stays only if the row can take it over whole.
        $toggleSuppressor = $navigationContext->toggleSuppressor();
        $fold = $toggleSuppressor?->capturedMenuFoldForRow($row);
        $result = $this->menuRowSlots($row, $converter, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $fold);
        if ( null === $result && $fold instanceof CapturedMenuDialogFold ) {
            $toggleSuppressor->releaseCapturedMenuFold($fold);
            return $this->menuRowSlots($row, $converter, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, null);
        }

        return $result;
    }

    private function menuRowSlots(DOMElement $row, PatternTreeConverter $converter, callable $presentationAttributes, callable $innerHtml, callable $createBlock, NavigationPatternContext $navigationContext, ?CapturedMenuDialogFold $fold): ?PatternRecognitionResult
    {
        $buttonSignals = new ButtonSignalClassifier();
        $slots = array();
        foreach ( $row->childNodes as $child ) {
            if ( XML_COMMENT_NODE === $child->nodeType || ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) ) {
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return null;
            }
            $isItem = null !== $this->discovery->buttonDropdownItem($child)
                || ( 'a' === strtolower($child->tagName)
                    && '' !== $this->items->anchorLabel($child, $innerHtml)
                    && ! $buttonSignals->hasTransformSignal($child, $navigationContext->resolvedStyle($child)) );
            $last = count($slots) - 1;
            if ( $isItem && 0 <= $last && 'items' === $slots[$last]['kind'] ) {
                $slots[$last]['elements'][] = $child;
            } else {
                $slots[] = array( 'kind' => $isItem ? 'items' : 'control', 'elements' => array( $child ) );
            }
        }

        // One run of items can take the overlay; a row split into several runs
        // keeps its dialog the way it was captured.
        $itemRuns = count(array_filter($slots, static fn (array $slot): bool => 'items' === $slot['kind']));
        if ( $fold instanceof CapturedMenuDialogFold && 1 !== $itemRuns ) {
            return null;
        }

        $fallbacks = array();
        $children = array();
        $collected = array();
        $linkSets = array();
        $foldMarker = '';
        $trailingControl = $this->discovery->hasTrailingNavigationControl($row, $navigationContext);
        $trailingResponsive = null === $fold && $trailingControl
            && 'mobile' === $this->responsive->overlayMenu($row, $navigationContext);
        foreach ( $slots as $slot ) {
            if ( 'control' === $slot['kind'] ) {
                $block = $converter->element($slot['elements'][0], $fallbacks, true);
                if ( ! is_array($block) || in_array((string) ( $block['blockName'] ?? '' ), array( '', 'core/html' ), true) ) {
                    return null;
                }
                // The dialog lists this control too, and carries its own copy
                // into the overlay, so the row's copy is hidden below the
                // breakpoint where the hamburger takes over.
                if ( $trailingResponsive || ( $fold instanceof CapturedMenuDialogFold && $fold->listsControl($slot['elements'][0]) ) ) {
                    $block = $this->responsive->withBlockClassName($block, NavigationResponsiveProjection::MENU_FOLD_HIDE_CLASS, $createBlock, $slot['elements'][0]);
                }
                $children[] = $block;
                continue;
            }

            $links = array();
            $itemLinks = array();
            $overlayExtras = array();
            foreach ( $slot['elements'] as $item ) {
                $link = 'a' === strtolower($item->tagName)
                    ? $this->items->navigationLinkBlock($item, $presentationAttributes, $innerHtml, $createBlock, $item, $navigationContext)
                    : $this->items->navigationBlockFromItem($item, $presentationAttributes, $innerHtml, $createBlock, $navigationContext, $collected);
                if ( null === $link ) {
                    return null;
                }
                $links[] = $link;
                if ( 'a' === strtolower($item->tagName) ) {
                    $itemLinks[CapturedMenuDialogFold::signature('link', CapturedMenuDialogFold::label($item), trim($item->getAttribute('href')))] = true;
                }
            }
            $attrs = array( 'overlayMenu' => $trailingControl ? $this->responsive->overlayMenu($row, $navigationContext) : 'never' );
            if ( 'mobile' === $attrs['overlayMenu'] ) {
                $attrs = $this->responsive->withClassName($attrs, 'blocks-engine-native-responsive-navigation');
                $attrs = $this->responsive->withResponsiveToggleMarker($attrs, $row, $navigationContext);
                $attrs = $this->responsive->withResponsiveOverlayMarker($attrs, $row, $navigationContext);
            }
            $gap = trim((string) ( $this->responsive->resolvedNavigationSpacing($navigationContext->resolvedStyle($row))['blockGap'] ?? '' ));
            if ( '' !== $gap ) {
                $attrs['style']['spacing']['blockGap'] = $gap;
                // A single run is addressed by the row; split runs share the
                // row's gap declarations but must not share an instance hook.
                $attrs = $navigationContext->withBreakpointNavigationGap($attrs, $row, 1 === $itemRuns ? null : $slot['elements'][0]);
            }
            // The items are the row's own children, so the row decides whether they wrap.
            $attrs = $this->responsive->withNoWrapNavigationRow($attrs, $row, null, $navigationContext);
            if ( $fold instanceof CapturedMenuDialogFold ) {
                $overlay = $this->responsive->foldedOverlayAttributes($row, $fold, $attrs, $itemLinks, $converter, $createBlock, $navigationContext, $fallbacks);
                if ( null === $overlay ) {
                    return null;
                }
                [ $attrs, $overlayExtras, $foldMarker ] = $overlay;
            }
            // Shared link text settings are read from the menu's own items; the
            // overlay-only extras are not items and must not dilute them.
            $linkStyles = $navigationContext->session()->generatedSupportStylesheetState();
            $attrs = array_replace_recursive($attrs, $this->responsive->commonNavigationLinkTextAttributes($links, $linkStyles));
            $attrs = $this->responsive->withNavigationLinkColorClasses($attrs, $links);
            $linkSets[] = $links;
            $attrs = $this->responsive->withSourceSubmenuIndicator($attrs, $row, $navigationContext);
            $navigation = $createBlock('core/navigation', $attrs, array_merge($links, $overlayExtras), $slot['elements'][0]);
            if ( $trailingControl ) {
                // The landmark's classes stay on the row group, so the link
                // presentation the items inherit is scoped to this block.
                $navigationContext->recordInheritedPresentation($row, $this->responsive->scopedNavigationClasses(array(), $navigation), true, isset($attrs['customTextColor']));
            }
            $children[] = $navigation;
        }
        if ( array() === $linkSets ) {
            return null;
        }

        $this->items->recordNavigationSources(array(), array(), $collected, $row, $navigationContext);

        $groupAttrs = array_merge($presentationAttributes($row), array( 'tagName' => 'div' ));
        if ( $trailingControl ) {
            $groupAttrs['tagName'] = 'nav';
            $groupAttrs['layout'] = array( 'type' => 'flex', 'flexWrap' => 'nowrap' );
        }
        if ( $trailingResponsive ) {
            // The source hides this whole row on phones. Once its toggle is
            // owned by the inner navigation, expose the row but not the CTA.
            $boundary = $navigationContext->session()->navigationProjectionState()->currentCollapseBreakpoint($row);
            $below = null === $boundary || $boundary <= 600 ? 599 : (int) floor($boundary);
            $rule = '@media(max-width:' . $below . 'px){.wp-block-group.%s{display:flex!important}.wp-block-group.%s>.' . NavigationResponsiveProjection::MENU_FOLD_HIDE_CLASS . '{display:none!important}}';
            $foldMarker = 'blocks-engine-menu-fold-' . substr(hash('sha256', $rule), 0, 12);
            $navigationContext->session()->generatedSupportStylesheetState()->registerNativeNavigationOverlay($foldMarker, str_replace('%s', $foldMarker, $rule));
        }
        if ( '' !== $foldMarker ) {
            $groupAttrs = $this->responsive->withClassName($groupAttrs, $foldMarker);
        }

        return new PatternRecognitionResult(
            $createBlock('core/group', $groupAttrs, $children, $row),
            $fallbacks
        );
    }

    private function hasDirectBrandingAnchorBesideListNavigation(DOMElement $element, callable $innerHtml): bool
    {
        if ( 'nav' !== strtolower($element->tagName) && ! $this->discovery->hasNavigationSignal($element) ) {
            return false;
        }

        $hasDirectAnchor = false;
        $hasListNavigation = false;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }

            $tagName = strtolower($child->tagName);
            if ( 'a' === $tagName && $this->discovery->hasBrandAnchorSignal($child) && '' !== $this->items->anchorLabel($child, $innerHtml) && ! preg_match('/<(?:' . NavigationItemExtractor::BLOCK_LEVEL_LABEL_TAGS . ')\b/i', $innerHtml($child)) ) {
                $hasDirectAnchor = true;
                continue;
            }

            if ( in_array($tagName, array( 'ul', 'ol' ), true) && array() !== $this->items->navigationBlocksFromList($child, static fn (): array => array(), $innerHtml, static fn (string $name, array $attrs = array(), array $innerBlocks = array(), ?DOMElement $sourceElement = null): array => array(
                'blockName'   => $name,
                'attrs'       => $attrs,
                'innerBlocks' => $innerBlocks,
            )) ) {
                $hasListNavigation = true;
            }
        }

        return $hasDirectAnchor && $hasListNavigation;
    }

    /**
     * Whether each emitted link stands in for one anchor the navigation holds
     * directly: the anchors are then the source row's own flex items.
     *
     * @param array<int, array<string, mixed>> $links
     * @param list<DOMElement> $directAnchors
     */
    private function linksAreDirectAnchorsOf(array $links, array $directAnchors, DOMElement $navigation): bool
    {
        if ( array() === $directAnchors || count($links) !== count($directAnchors) ) {
            return false;
        }
        foreach ( $directAnchors as $anchor ) {
            if ( ! $anchor->parentNode instanceof DOMElement || ! $anchor->parentNode->isSameNode($navigation) ) {
                return false;
            }
        }

        return true;
    }
}
