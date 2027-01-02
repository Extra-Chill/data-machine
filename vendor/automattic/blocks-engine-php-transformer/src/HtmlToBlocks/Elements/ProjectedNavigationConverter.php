<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DropdownNavigationPanel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\OffsetNavigationPanel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\OverlayContainingBlocks;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NavigationListPadding;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NavigationOpenerPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NavigationRowLayout;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NavigationStyleProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SideNavigationPanel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleSuppressor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\RuntimeSelectorVocabulary;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Closure;
use DOMElement;

/** Promotes a menu toggle onto its projected navigation, or suppresses the control. */
final class ProjectedNavigationConverter implements ElementConverter
{
    public function __construct(
        private readonly NavigationToggleSuppressor $navigationToggleSuppressor,
        private readonly StyleResolver $styleResolver,
        private readonly NavigationStyleProjector $navigationStyles,
        private readonly HtmlTransformerSession $session,
        private readonly PatternTreeConverter $tree,
        private readonly SourceBlockCreator $createBlock,
        private readonly RuntimeDomTargets $runtimeDomTargets,
        private readonly Closure $svgMarkup,
        private readonly Closure $withDeviceVisibility
    ) {
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        $runtimeButton = ('button' === $tagName || AuthoredButtonBlockGenerator::isRoleButton($element))
            && $this->runtimeDomTargets->isRuntimeDomTarget($element)
            && $this->retainsRuntimeButtonBinding($element);
        $projectedNavigation = $runtimeButton ? $this->navigationToggleSuppressor->projectedNavigationTargetForControl($element) : null;
        if ( $runtimeButton && ! $projectedNavigation instanceof DOMElement ) {
            // A capture close helper for a panel Core's overlay replaced
            // closes nothing; the overlay brings its own close button.
            if ( $this->navigationToggleSuppressor->isProjectedNavigationSuppressed($element) ) {
                $this->supersedeRuntimeSelectorsForControl($element);
                return ConversionOutcome::handled(null);
            }
            // The runtime binding keeps ordinary wired controls interactive.
            // A hamburger whose menu the emitted core/navigation already owns
            // is not one: Core renders its own open button in the control's
            // slot and the hidden panel the control opened is superseded, so
            // the kept button would be a second, inert menu toggle beside
            // the navigation.
            if ( ! $this->navigationToggleSuppressor->isMenuToggleSupersededByNativeNavigationOpener($element) ) {
                return ConversionOutcome::unhandled();
            }
            $this->supersedeRuntimeSelectorsForControl($element);
            return ConversionOutcome::handled(null);
        }

        if ($runtimeButton && $projectedNavigation instanceof DOMElement) {
            $this->supersedeRuntimeSelectorsForControl($element);
        }
        $projectedNavigation ??= $this->navigationToggleSuppressor->projectedNavigationTargetForControl($element);
        if ( $projectedNavigation instanceof DOMElement ) {
            if ( $this->navigationToggleSuppressor->isMirrorControl($element) ) {
                return $this->convertMirrorControl($element, $projectedNavigation, $fallbacks);
            }
            $block = $this->tree->patterns($projectedNavigation, $fallbacks, array(NavigationPattern::class));
            // A landmark carrier is the panel's own box around its menu. The
            // control's slot takes only that menu; Core's overlay is the panel.
            if ( null !== $block && $this->navigationToggleSuppressor->isNavigationCarrier($projectedNavigation)
                && 'core/group' === ($block['blockName'] ?? '')
                && 1 === count($block['innerBlocks'] ?? array())
                && 'core/navigation' === ($block['innerBlocks'][0]['blockName'] ?? '') ) {
                $block = $block['innerBlocks'][0];
            }
            if ( null !== $block ) {
                // The panel may sit elsewhere in the page; the overlay opens here.
                OverlayContainingBlocks::release($this->session, $this->styleResolver, $element);
                $nativeClassNames = 'blocks-engine-list-navigation blocks-engine-native-responsive-navigation';
                if ( $this->navigationToggleSuppressor->isImplicitDialogNavigationControl($element) ) {
                    $nativeClassNames .= ' blocks-engine-projected-dialog-navigation';
                }
                // Core's open button renders inside this navigation, in the
                // toggle's slot. A menu box that hides itself where the toggle
                // shows (off-screen, transparent or `display:none` at the
                // collapsed width) is the box the toggle stands in for: its
                // own classes would hide that button with it.
                $sourceClassName = (string) ($block['attrs']['className'] ?? '');
                if ( $this->navigationToggleSuppressor->hiddenAtCollapsedViewport($projectedNavigation) ) {
                    $sourceClassName = implode(' ', array_diff(SourceDom::tokens($sourceClassName), SourceDom::classNames($projectedNavigation)));
                }
                // The control's own presentation class (its visibility utility,
                // box sizing, hover states, …) describes the *toggle*, not the
                // navigation it opens — Core's overlayMenu is the responsive
                // affordance now, so that presentation is carried onto it
                // through the generated toggle marker below and the generic
                // author-selector projection, never by unioning the control's
                // literal class onto the nav host. Doing that here previously
                // put a hamburger's own visibility/size utilities (and any
                // author rule keyed to its class) directly on the block that
                // replaces it, which is self-contradictory whenever the
                // control and the nav it projects state opposite responsive
                // visibility (e.g. a `md:hidden` toggle projecting a
                // `hidden md:flex` nav).
                $block['attrs']['className'] = SourceDom::mergeClassNames(
                    $nativeClassNames,
                    $sourceClassName,
                    $this->responsiveNavigationToggleMarker($projectedNavigation),
                    $this->responsiveNavigationOverlayMarker($projectedNavigation)
                );
                $block['attrs']['overlayMenu'] = $this->session->navigationProjectionState()->model($projectedNavigation)?->projectedOverlayModes[$element->getNodePath()] ?? 'mobile';
                $block['attrs'] = array_replace_recursive($block['attrs'], $this->responsiveNavigationOverlayAttributes($projectedNavigation));
                $block['attrs'] = $this->withSourceOpener($block['attrs'], $projectedNavigation);
                $this->session->authorSelectorProjectionState()->projectNavigationListIntoOverlay($projectedNavigation);
                // The emitted navigation occupies the opener's layout slot.
                // Its hidden-state provenance must belong to that control,
                // rather than to the source panel it now opens natively.
                // An inferred, unbound glyph retains the existing duplicate
                // reconciliation against its visible in-flow menu instead.
                if ( ! $element->hasAttribute('aria-controls') ) {
                    $block['attrs'] = ($this->withDeviceVisibility)($block['attrs'], $element);
                    return ConversionOutcome::handled($block);
                }
                $replacement = $this->createBlock->createBlock(
                    'core/navigation',
                    $block['attrs'],
                    $block['innerBlocks'] ?? array(),
                    $element,
                    $projectedNavigation
                );
                // Keep the control's hidden-state provenance, but not its CSS
                // identity. Attribute selectors and transforms describe the
                // superseded button, never an ancestor of Core's fixed sheet.
                $replacement['attrs']['className'] = $block['attrs']['className'];
                // The devices that show the control are the ones that show its slot.
                $replacement['attrs'] = ($this->withDeviceVisibility)($replacement['attrs'], $element);
                return ConversionOutcome::handled($replacement);
            }
        }

        if ( $this->navigationToggleSuppressor->isProjectedNavigationSuppressed($element) || $this->navigationToggleSuppressor->isRedundantMenuToggleControl($element) ) {
            return ConversionOutcome::handled(null);
        }

        return ConversionOutcome::unhandled();
    }

    /**
     * Put a navigation in the slot of a toggle whose row swaps with the row
     * that holds the links. Core's overlay is always enabled on this occurrence;
     * source visibility and the collapse boundary decide when its slot shows.
     * The inline occurrence keeps the links in their original row.
     *
     * @param array<int, mixed> $fallbacks
     */
    private function convertMirrorControl(DOMElement $control, DOMElement $navigation, array &$fallbacks): ConversionOutcome
    {
        $model = $this->session->navigationProjectionState()->model($navigation);
        $slot = $model?->mirrorSlots[$control->getNodePath()] ?? null;
        $panel = $slot['panel'] ?? null;
        $this->session->navigationProjectionState()->setBuildingMirror(true);
        try {
            $block = $this->tree->patterns($navigation, $fallbacks, array(NavigationPattern::class));
            if ( null === $block || 'core/navigation' !== ($block['blockName'] ?? '') ) {
                return ConversionOutcome::unhandled();
            }
            OverlayContainingBlocks::release($this->session, $this->styleResolver, $control);
            $block['attrs']['className'] = SourceDom::mergeClassNames(
                'blocks-engine-list-navigation blocks-engine-native-responsive-navigation',
                (string) ($block['attrs']['className'] ?? ''),
                $this->responsiveNavigationToggleMarker($navigation),
                null === $panel ? $this->mirrorRowPaintMarker($control, $navigation) : $this->responsiveNavigationOverlayMarker($panel),
                null === $panel ? '' : $this->mirrorPanelLinkMarker($panel)
            );
            $block['attrs']['overlayMenu'] = $model?->projectedOverlayModes[$control->getNodePath()] ?? 'always';
            $block['attrs'] = array_replace(
                $block['attrs'],
                null === $panel ? array() : array_intersect_key($this->responsiveNavigationOverlayAttributes($panel), array_flip(array('customOverlayBackgroundColor', 'customOverlayTextColor')))
            );
            $block['attrs'] = $this->withSourceOpener($block['attrs'], $navigation);
            $boundary = $slot['breakpoint'] ?? null;
            if (null !== $boundary) {
                $marker = 'blocks-engine-navigation-toggle-slot-' . substr(hash('sha256', (string) $boundary), 0, 12);
                // The source nav's identity belongs only to the inline occurrence.
                $classes = array_filter(SourceDom::tokens($block['attrs']['className']), static fn (string $class): bool => str_starts_with($class, 'blocks-engine-'));
                $block['attrs']['className'] = SourceDom::mergeClassNames(implode(' ', $classes), $marker);
                unset($block['attrs']['anchor']);
                $host = '.wp-block-navigation.blocks-engine-native-responsive-navigation.' . $marker . ':not(.wp-block-navigation__container)';
                $this->session->generatedSupportStylesheetState()->registerNativeNavigationToggle($marker,
                    '@media(max-width:' . $boundary . 'px){' . $host . '{display:flex!important}}'
                    . '@media(min-width:' . ($boundary + 1) . 'px){' . $host . '{display:none!important}}');
            }
            $block['attrs']['metadata'][NavigationOpenerPresentation::METADATA_KEY]['className'] = SourceDom::attr($control, 'class');
        } finally {
            $this->session->navigationProjectionState()->setBuildingMirror(false);
        }
        $this->supersedeRuntimeSelectorsForControl($control);

        return ConversionOutcome::handled($block);
    }

    /**
     * With no captured panel to copy, the overlay takes the paint around the
     * toggle, so links drawn for the header stay readable once it opens.
     */
    private function mirrorRowPaintMarker(DOMElement $control, DOMElement $navigation): string
    {
        $background = '';
        for ( $node = $control->parentNode; $node instanceof DOMElement && '' === $background; $node = $node->parentNode ) {
            $values = $this->styleResolver->cascade->collapsedViewportDeclarations($node, array('background', 'background-color'));
            $background = $this->portableCollapsedPaint($node, $this->backgroundColorLayer($node, (string) ($values['background-color'] ?? $values['background'] ?? '')));
            // A translucent header relies on what is behind it; the overlay covers the page.
            $parsed = '' === $background ? null : CssColor::parse($background);
            if ( null !== $parsed && 1.0 > $parsed[3] ) {
                $background = '';
            }
            if ( 'html' === strtolower($node->tagName) ) {
                break;
            }
        }
        $anchor = $this->restingAnchor($navigation);
        $color = $anchor instanceof DOMElement
            ? $this->portableCollapsedPaint($anchor, (string) ($this->styleResolver->cascade->collapsedViewportDeclarations($anchor, array('color'))['color'] ?? ''))
            : '';
        $marker = 'blocks-engine-navigation-row-paint-' . substr(hash('sha256', $background . '|' . $color), 0, 12);
        $open = '.wp-block-navigation.blocks-engine-native-responsive-navigation.' . $marker
            . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay)';
        $this->session->generatedSupportStylesheetState()->registerNativeNavigationOverlay(
            $marker,
            ( '' === $background ? '' : $open . '{background:' . $background . '!important}' )
                . $open . ' .wp-block-navigation__container{padding-inline-start:2rem!important}'
                . $open . ' .wp-block-navigation-item{margin:0!important;padding:0!important}'
                . $open . ' .wp-block-navigation-item__content{margin:0!important}'
                . ( '' === $color ? '' : $open . ' .wp-block-navigation__responsive-container-close{color:' . $color . '!important}' )
        );

        return $marker;
    }

    /**
     * The first link that does not name the served page. The current link's
     * color is route state: reading it would give the overlay, and the shared
     * header around it, a different marker on that route.
     */
    private function restingAnchor(DOMElement $navigation): ?DOMElement
    {
        $first = null;
        foreach ( $navigation->getElementsByTagName('a') as $anchor ) {
            $first ??= $anchor;
            if ( ! ArtifactPath::targetsDocument($anchor->getAttribute('href'), $this->session->sourcePath())
                && ! $anchor->hasAttribute('aria-current')
                && ! MenuVocabulary::containsCurrentStateToken($anchor->getAttribute('class')) ) {
                return $anchor;
            }
        }

        return $first;
    }

    /**
     * The panel's links replace the row's in the open overlay. The links in
     * this navigation come from the row, so their inline spacing and type
     * would otherwise carry over into the panel.
     */
    private function mirrorPanelLinkMarker(DOMElement $panel): string
    {
        $anchor = $panel->getElementsByTagName('a')->item(0);
        if ( ! $anchor instanceof DOMElement ) {
            return '';
        }
        $properties = array('color', 'font-family', 'font-size', 'font-weight', 'letter-spacing', 'line-height', 'text-transform', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left');
        $declarations = array('text-transform' => 'none!important');
        foreach ( $this->styleResolver->cascade->collapsedViewportDeclarations($anchor, $properties) as $property => $value ) {
            $value = $this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant($value), $anchor);
            if ( '' !== trim($value) && ! preg_match('/[{}<>;]|var\(|url\(/i', $value) ) {
                $declarations[$property] = trim($value) . '!important';
            }
        }
        $body = implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($declarations), $declarations));
        // The row's links sat in its own box; the panel's inset came from the
        // wrappers around its links.
        $inset = 0.0;
        $item = null;
        for ( $node = $anchor->parentNode; $node instanceof DOMElement && ! $node->isSameNode($panel->parentNode); $node = $node->parentNode ) {
            $item ??= 'li' === strtolower($node->tagName) ? $node : null;
            $boxes = $this->styleResolver->cascade->collapsedViewportDeclarations($node, array('padding-left', 'margin-left'));
            foreach ( $boxes as $value ) {
                if ( 1 === preg_match('/^(-?\d*\.?\d+)px$/', CssValueInspector::withoutImportant(trim($value)), $match) ) {
                    $inset += (float) $match[1];
                }
            }
        }
        $rowGap = '';
        if ( $item instanceof DOMElement ) {
            $boxes = $this->styleResolver->cascade->collapsedViewportDeclarations($item, array('margin-bottom', 'padding-bottom', 'padding-top', 'margin-top'));
            $sum = 0.0;
            foreach ( $boxes as $value ) {
                if ( 1 === preg_match('/^(\d*\.?\d+)px$/', CssValueInspector::withoutImportant(trim($value)), $match) ) {
                    $sum += (float) $match[1];
                }
            }
            $rowGap = 0.0 < $sum ? $sum . 'px' : '';
        }
        $marker = 'blocks-engine-navigation-panel-links-' . substr(hash('sha256', $body . '|' . $inset . '|' . $rowGap), 0, 12);
        $open = '.wp-block-navigation.blocks-engine-native-responsive-navigation.' . $marker
            . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay)';
        $this->session->generatedSupportStylesheetState()->registerNativeNavigationOverlay(
            $marker,
            $open . ' .wp-block-navigation__container{padding-inline-start:' . $inset . 'px!important;' . ( '' === $rowGap ? '' : 'row-gap:' . $rowGap . '!important' ) . '}'
                . $open . ' .wp-block-navigation-item{margin:0!important;padding:0!important}'
                . $open . ' .wp-block-navigation-item__content{margin:0!important;' . $body . '}'
                . ( isset($declarations['color']) ? $open . ' .wp-block-navigation__responsive-container-close{color:' . $declarations['color'] . '}' : '' )
        );

        return $marker;
    }

    private function retainsRuntimeButtonBinding(DOMElement $element): bool
    {
        $attributes = AuthoredButtonBlockGenerator::sourceSafeAttributes($element);
        if ( array() === $attributes ) {
            return false;
        }
        if ( ! $this->navigationToggleSuppressor->isRedundantMenuToggleControl($element) ) {
            return true;
        }

        foreach ( array_keys($attributes) as $name ) {
            if ( str_starts_with($name, 'data-') ) {
                return true;
            }
        }

        return false;
    }

    private function supersedeRuntimeSelectorsForControl(DOMElement $control): void
    {
        $selectors = $this->session->runtimeSelectorState();
        $classes = SourceDom::classNames($control);
        foreach (array_keys($selectors->domSelectors()) as $selector) {
            $matches = str_starts_with($selector, '#')
                ? substr($selector, 1) === SourceDom::attr($control, 'id')
                : (str_starts_with($selector, '.')
                    ? in_array(substr($selector, 1), $classes, true)
                    : RuntimeSelectorVocabulary::matchesElement($control, $selector, array('button')));
            if ($matches) $selectors->supersede($selector);
        }
    }

    public function responsiveNavigationToggleMarker(DOMElement $navigation): string
    {
        $toggle = $this->session->navigationProjectionState()->currentToggle($navigation)?->opener;
        if ( ! $toggle instanceof DOMElement ) {
            return '';
        }

        // A select supplies the opener's box, but not its form-field paint.
        $isJumpMenu = 'select' === strtolower($toggle->tagName);
        $sourceDeclarations = $this->styleResolver->resolvedPresentationDeclarations($toggle);
        $presentation = new NavigationOpenerPresentation($this->styleResolver, $this->svgMarkup);
        $always = $this->alwaysCollapsed($navigation, $toggle);
        $source = $isJumpMenu ? null : $this->sourceOpener($presentation, $toggle, $always);
        $capturedArtwork = isset($source['childrenCss']);
        $mixed = isset($source['label']);
        $declarations = array();
        $hasUsableWidth = false;
        $hasUsableHeight = false;
        $geometryProperties = array(
            'box-sizing',
            'width',
            'height',
            'min-width',
            'min-height',
            'padding',
            'padding-top',
            'padding-right',
            'padding-bottom',
            'padding-left',
        );
        // The replacement opener occupies the collapsed control's box, not
        // its desktop box. Resolve mobile variables before testing whether the
        // authored dimensions make a synthetic touch-target floor unnecessary.
        $sourceDeclarations = array_replace($sourceDeclarations, $this->styleResolver->authorViewport->collapsed($toggle, $geometryProperties));
        foreach ( $geometryProperties as $property ) {
            if ( isset($sourceDeclarations[$property]) ) {
                $sourceDeclarations[$property] = $this->styleResolver->customProperties->resolveAtViewport($sourceDeclarations[$property], $toggle, StyleResolver::MOBILE_REFERENCE_WIDTH);
            }
        }
        // Button presentation already owns its margins; a select only supplies geometry.
        if ( $isJumpMenu ) {
            $geometryProperties = array_merge($geometryProperties, array('margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left'));
            $sourceDeclarations = array_intersect_key(
                array_replace($sourceDeclarations, $this->styleResolver->authorViewport->collapsed($toggle, $geometryProperties)),
                array_flip($geometryProperties)
            );
        }
        foreach ( array_merge($geometryProperties, array(
            'border-top-left-radius',
            'border-top-right-radius',
            'border-bottom-right-radius',
            'border-bottom-left-radius',
            'background-color',
            'color',
        )) as $property ) {
            $value = trim((string) ($sourceDeclarations[$property] ?? ''));
            if ( '' !== $value && ! preg_match('/[{}<>;]/', $value) ) {
                $comparable = CssValueInspector::withoutImportant($value);
                if ( in_array($property, array( 'width', 'min-width', 'height', 'min-height' ), true) && in_array($comparable, array( 'auto', 'fit-content', 'max-content', 'min-content' ), true) ) {
                    continue;
                }
                $hasUsableWidth = $hasUsableWidth || ( in_array($property, array( 'width', 'min-width' ), true) && $this->nativeNavigationToggleDimensionIsUsable($comparable) );
                $hasUsableHeight = $hasUsableHeight || ( in_array($property, array( 'height', 'min-height' ), true) && $this->nativeNavigationToggleDimensionIsUsable($comparable) );
                $declarations[] = $property . ':' . $comparable . '!important';
            }
        }
        // Core's own icon paints with currentColor. When the source artwork
        // is not carried, its resting glyph colour still belongs to the icon.
        $glyphColor = $isJumpMenu || null !== $source ? '' : $this->sourceGlyphColor($toggle);
        if ( '' !== $glyphColor ) {
            $declarations = array_values(array_filter($declarations, static fn (string $declaration): bool => ! str_starts_with($declaration, 'color:')));
            $declarations[] = 'color:' . $glyphColor . '!important';
        }
        // An icon-font glyph is generated text on a child the opener does not
        // keep, so Core's own icon would stand in for it.
        $fontGlyph = $isJumpMenu || null !== $source ? array() : $this->sourceFontGlyph($toggle);
        // A toggle carried by its own padding, border and an icon child keeps
        // that intrinsic box; the touch-target floor is for boxes with none.
        // So does a word inside its own padding.
        $isWord = ! $isJumpMenu && null === $source && $this->navigationToggleSuppressor->showsWord($toggle);
        $hasIntrinsicBox = ! $isJumpMenu && ( $this->nativeNavigationToggleHasIntrinsicBox($toggle)
            || ( $isWord && array() !== array_filter(array_intersect_key($sourceDeclarations, array( 'padding' => true, 'padding-top' => true, 'padding-bottom' => true )), CssValueInspector::isNonZero(...)) ) );
        if ($hasIntrinsicBox && null === $source) {
            foreach ($toggle->getElementsByTagName('*') as $child) {
                $box = $this->nativeNavigationToggleChildBox($child);
                if ($this->nativeNavigationToggleDimensionIsUsable($box['width'] ?? '') && $this->nativeNavigationToggleDimensionIsUsable($box['height'] ?? '')) {
                    if (!$hasUsableWidth) $declarations[] = 'width:' . $box['width'] . '!important';
                    if (!$hasUsableHeight) $declarations[] = 'height:' . $box['height'] . '!important';
                    break;
                }
            }
        }
        if ( ! $hasUsableWidth && null === $source && ! $hasIntrinsicBox ) {
            $declarations[] = 'min-width:44px!important';
        }
        if ( ! $hasUsableHeight && null === $source && ! $hasIntrinsicBox ) {
            $declarations[] = 'min-height:44px!important';
        }
        if ( array() === $declarations && null === $source ) {
            return '';
        }

        $display = strtolower(CssValueInspector::withoutImportant(trim((string) ($sourceDeclarations['display'] ?? ''))));
        $extra = '';
        $openDeclarations = $mixed ? array() : $declarations;
        // A toggle the source places absolutely at the collapsed viewport
        // hands that placement to Core's open button, which renders in its
        // stead; the host then has to stop being the button's containing
        // block (see nativeNavigationTogglePlacement()).
        $placement = $always ? array() : $this->nativeNavigationTogglePlacement($toggle, $navigation);
        // Follow the source collapse boundary rather than Core's 600px switch;
        // these boundaries also participate in the generated marker hash.
        $collapseBoundary = $always ? '' : $this->sourceCollapseBoundary($this->session->navigationProjectionState()->currentCollapseBreakpoint($navigation));
        $absentAbove = $always ? '' : $this->sourceAbsentAboveBoundary($navigation, $toggle);
        $bindsPanel = ! $this->navigationToggleSuppressor->isMirrorControl($toggle)
            && ! $this->navigationToggleSuppressor->isHashAnchorMenuProjection($toggle)
            && ( $always || ( '' !== $absentAbove && ! $this->navigationToggleSuppressor->projectedNavigationTargetForControl($toggle) instanceof DOMElement ) )
            && $this->hasNavigationHeader($navigation);
        // The host's own relative offsets are cancelled. They moved a toggle
        // inside the menu, so the leaf carries them, in the same rule as any
        // source-toggle placement. A toggle outside the menu never moved with
        // it: that offset places the list in its panel, and the leaf keeps
        // the toggle's own instead.
        $openPlacement = $placement;
        if ( ! SourceDom::elementContains($navigation, $toggle) ) {
            if ( array() === $placement ) {
                $openPlacement = $this->relativeTogglePlacement($toggle);
            }
        } elseif ( $bindsPanel || array() !== $placement ) {
            $hostPlacement = $this->portableCollapsedPlacement($navigation, array_merge(array('position'), self::TOGGLE_OFFSET_PROPERTIES));
            if ( 'relative' === strtolower($hostPlacement['position'] ?? '') && $this->hasPlacementOffset($hostPlacement) ) {
                $openPlacement = array_replace($hostPlacement, $placement);
            }
        }
        foreach ( $openPlacement as $property => $value ) {
            $openDeclarations[] = $property . ':' . $value . '!important';
        }
        if ( $always && !$mixed ) {
            if ( 'table-cell' === $display && ! $hasUsableHeight ) {
                $openDeclarations[] = 'min-height:60px!important';
            }
            foreach ( array( 'border', 'border-right', 'font-family', 'font-size', 'font-weight', 'letter-spacing', 'text-align' ) as $property ) {
                $value = trim((string) ($sourceDeclarations[$property] ?? ''));
                if ( '' !== $value && ! preg_match('/[{}<>;]/', $value) ) {
                    $openDeclarations[] = $property . ':' . CssValueInspector::withoutImportant($value) . '!important';
                }
            }
            $openDeclarations[] = 'display:flex!important';
            $openDeclarations[] = 'align-items:center!important';
            $openDeclarations[] = 'justify-content:center!important';
            $pseudo = $this->nativeNavigationToggleGeneratedContent($toggle);
            if ( array() !== $pseudo ) {
                $afterParts = array();
                foreach ( $pseudo as $property => $value ) {
                    $afterParts[] = $property . ':' . $value . '!important';
                }
                $extra .= 'SVG_HIDE';
                $extra .= 'AFTER:' . implode(';', $afterParts);
            }
        }

        // A projected menu replaces the toggle as a grid/flex item, not only
        // as a DOM occurrence. Carry its authored row slot on the host; putting
        // this on Core's leaf opener would place it inside the nav instead.
        // Its collapsed margins and float also belong to that outer item box.
        $slotDeclarations = array();
        foreach ( $this->styleResolver->authorViewport->collapsed($toggle, array('grid-area', 'grid-column', 'grid-row', 'grid-column-start', 'grid-column-end', 'grid-row-start', 'grid-row-end', 'order', 'align-self', 'justify-self', 'float', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left')) as $property => $value ) {
            $value = $this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant(trim($value)), $toggle);
            if ( '' !== $value && ! preg_match('/[{}<>;]|var\(/i', $value) ) {
                $slotDeclarations[] = $property . ':' . $value . '!important';
            }
        }
        if ( array() !== $placement ) {
            // An absolutely placed toggle has no box in the row. Its margins
            // move only the open button, which carries them already.
            $slotDeclarations = array_values(array_filter($slotDeclarations, static fn (string $declaration): bool => ! preg_match('/^(?:margin|float)/', $declaration)));
        }
        $rowPanel = $this->session->navigationProjectionState()->foldForRow($navigation)?->plainRowPanel();
        if ( null !== $rowPanel && null !== $source && ! $mixed && array() !== preg_grep('/^margin/', $slotDeclarations) ) {
            // The row carries these margins, so the button inside it does not repeat them.
            $source['button'] = array_map(static fn (array $styles): array => array_filter($styles, static fn (string $property): bool => ! str_starts_with($property, 'margin'), ARRAY_FILTER_USE_KEY), $source['button']);
        }
        $wrapperSlot = $always ? null : $this->nativeNavigationToggleWrapperSlot($toggle, $navigation);
        if ( null !== $wrapperSlot ) {
            $slotDeclarations = array_merge($slotDeclarations, $wrapperSlot['host']);
        }
        // A navigation projected into the toggle's own slot is in place already.
        $rowOrder = $always || null !== $wrapperSlot || $this->navigationToggleSuppressor->isMirrorControl($toggle)
            || $this->navigationToggleSuppressor->projectedNavigationTargetForControl($toggle) instanceof DOMElement
            ? null : (new NavigationToggleRowOrder($this->styleResolver, $this->navigationToggleSuppressor))->resolve($toggle, $navigation);
        if ( null !== $rowOrder ) {
            $slotDeclarations = array_values(array_filter($slotDeclarations, static fn (string $declaration): bool => ! str_starts_with($declaration, 'order:')));
        }
        $buttonPresentation = 'button' === strtolower($toggle->tagName)
            ? $this->styleResolver->conditionalStyle()->authoredControlPresentation($toggle, array('padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border', 'border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-left-radius', 'border-bottom-right-radius', 'background', 'background-color',
                // Core's word takes the menu's type, not the button's.
                ...( $isWord ? array('font', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing', 'text-transform') : array() )))
            : array();
        // The control's own word is the opener's label, in the author's type.
        $labelType = ! $always && ! $isJumpMenu && null === $source && NavigationOpenerPresentation::isTextOnly($toggle)
            ? $this->styleResolver->conditionalStyle()->authoredControlPresentation($toggle, NavigationOpenerPresentation::LABEL_TYPE)
            : null;
        $offsetPanel = $this->offsetPanel($navigation);
        $offsetPanelPaint = $offsetClose = '';
        if ( null !== $offsetPanel ) {
            $offsetPanelPaint = $this->responsiveNavigationOverlayAttributes($navigation)['customOverlayBackgroundColor'] ?? '';
            $offsetPanelPaint = '' !== $offsetPanelPaint ? $offsetPanelPaint : ( $this->opaqueSurfaceBehind($navigation) ?: '#fff' );
            $offsetClose = $this->offsetPanelCloseCss($toggle, $source, $fontGlyph);
            if ( $offsetPanel instanceof DropdownNavigationPanel ) {
                $offsetClose .= $this->dropdownFrameCss($offsetPanel, $navigation, $slotDeclarations);
            }
        }
        $sidePanel = null === $rowPanel ? null : SideNavigationPanel::resolve($this->session, $this->styleResolver, $presentation, $rowPanel);
        $sidePanelPaint = null === $sidePanel ? '' : ( ( $this->responsiveNavigationOverlayAttributes($navigation)['customOverlayBackgroundColor'] ?? '' ) ?: '#fff' );
        $marker = 'blocks-engine-native-navigation-toggle-' . substr(hash('sha256', (array() === $buttonPresentation ? '' : serialize($buttonPresentation)) . (null === $labelType ? '' : ';label:' . serialize($labelType)) . implode(';', $openDeclarations) . implode(';', $slotDeclarations) . ( null === $wrapperSlot ? '' : ';wrapper' ) . ( null === $rowOrder ? '' : ';row:' . serialize($rowOrder) ) . $extra . (array() === $fontGlyph ? '' : serialize($fontGlyph)) . (null === $source ? '' : serialize($source)) . ( '' === $collapseBoundary ? '' : ';collapse:' . $collapseBoundary ) . ( '' === $absentAbove ? '' : ';absent:' . $absentAbove ) . ( null === $offsetPanel ? '' : ';panel:' . $offsetPanel->css('', $offsetPanelPaint) . $offsetClose ) . ( null === $sidePanel ? '' : ';side:' . $sidePanel->css('', $sidePanelPaint) )), 0, 12);
        $host = '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation.' . $marker;
        $hostDeclarations = $this->nativeNavigationToggleHostDeclarations($always, $display, $sourceDeclarations, array() !== $placement);
        if ($capturedArtwork && !$navigation->isSameNode($toggle->parentNode)) {
            // The closed menu's margin does not belong to the toggle's row
            // slot. Any margin the toggle itself owns is replayed below.
            $hostDeclarations[] = 'margin:0!important';
            $hostDeclarations[] = 'flex-shrink:0!important';
        }
        $drawer = $this->collapsedContainingBlock($toggle);
        $drawerPlacement = $drawer instanceof DOMElement && SourceDom::elementContains($drawer, $navigation)
            ? $this->portableCollapsedPlacement($drawer, array('position')) : array();
        $outOfFlowRule = '';
        if ( 'fixed' === ($placement['position'] ?? '') && 'fixed' === ($drawerPlacement['position'] ?? '') ) {
            // The removed drawer occupied no layout slot. Keep its empty
            // host out of flow too, without retaining panel dimensions.
            // Core repeats the host classes on its inner list, which must
            // keep its own box inside the open overlay.
            $outOfFlowRule = $host . ':not(.wp-block-navigation__container){position:absolute!important;inset:auto!important;width:0!important;height:0!important;margin:0!important;flex-basis:0!important}';
            $slotDeclarations = array();
            $wrapperSlot = null;
        }
        $hostRule = $host . '{' . implode(';', array_merge($hostDeclarations, $slotDeclarations)) . '}' . $outOfFlowRule;
        if ( null !== $wrapperSlot ) {
            // The wrapper is the row's last item, after the host. Addressing it
            // from the host keeps the rule independent of where the header
            // sits in each page, so shared chrome stays identical.
            $hostRule .= $host . '~:last-child{margin-inline-start:auto!important}';
        }
        if ( null !== $rowOrder ) {
            $hostRule .= NavigationToggleRowOrder::css($host, $rowOrder);
        }
        // Core repeats source list classes on its inner container. Neither
        // that list nor the replacement toggle host is the source drawer:
        // retaining its translation (or a transform hint) moves the closed
        // menu out of the viewport and makes the host a containing block for
        // Core's fixed overlay and a viewport-fixed opener.
        $hostRule .= $host . ',' . $host . ' .wp-block-navigation__container{transform:none!important;translate:none!important;will-change:auto!important}';
        $openRule = $host . '>.wp-block-navigation__responsive-container-open{' . implode(';', $openDeclarations) . '}';
        if ( array() !== $placement ) {
            $openRule .= $this->nativeNavigationTogglePlacementEditorReset($host, $placement);
        }
        $extraRules = '';
        if ('button' === strtolower($toggle->tagName)) {
            // Core resets native button paint and padding. Restore the native
            // defaults first, then replay author rules (including shorthands
            // and conditional rules) on the actual replacement control.
            $open = $host . '>.wp-block-navigation__responsive-container-open';
            $extraRules .= $open . '{background-color:ButtonFace!important;border-radius:0!important;padding:1px 6px!important}';
            // A button the source does not lay out as flex or grid centres its
            // content on both axes; Core's flex opener would start it top-left.
            if ( ! preg_match('/(?:flex|grid)$/', $display) ) {
                $extraRules .= $open . '{align-items:center!important;justify-content:center!important}';
            }
            if (!$mixed) $extraRules .= $presentation->css($open, $buttonPresentation, $toggle);
        }
        if ( null !== $labelType ) {
            $open = $host . '>.wp-block-navigation__responsive-container-open';
            if ( 'button' === strtolower($toggle->tagName) ) {
                $extraRules .= $open . '{font:revert!important;letter-spacing:normal!important}';
            }
            $extraRules .= $presentation->css($open, $labelType, $toggle);
        }
        // The opener's own box, without the artwork inside it.
        $openerBoxRules = $openRule . $extraRules;
        if (null !== $source) {
            $open = $host . '>.wp-block-navigation__responsive-container-open';
            // Native defaults supply a different box; intrinsic source SVG
            // sizing remains on the child, with margin/transform on the leaf
            // button so Core's overlay does not gain a transformed ancestor.
            $extraRules .= $open . '{min-width:0!important;min-height:0!important;' . ('button' === strtolower($toggle->tagName) ? '' : 'padding:0!important;') . 'border:0!important;width:auto!important;height:auto!important}';
            // A text glyph uses the source button's native font metrics, not
            // Core's inherited navigation line-height (or its SVG dimensions).
            if (isset($source['text']) && 'button' === strtolower($toggle->tagName)) {
                $extraRules .= $open . '{font:revert!important;letter-spacing:normal!important}';
            }
            $buttonRules = $source['button'];
            if ($capturedArtwork && array() !== preg_grep('/^margin/', $slotDeclarations)) {
                $buttonRules = array_map(static fn (array $styles): array => array_filter($styles, static fn (string $property): bool => !str_starts_with($property, 'margin'), ARRAY_FILTER_USE_KEY), $buttonRules);
            }
            $extraRules .= $presentation->css($open, $buttonRules, $toggle, resolved: $mixed);
            if ($mixed && $always) {
                // The host takes the opener's place, so a percentage size on the
                // opener is a share of the source parent, not of the menu list.
                $fills = array_map(static fn (array $styles): array => array_map(
                    static fn (): string => '100%',
                    array_filter(array_intersect_key($styles, array('width' => true, 'height' => true)), static fn (string $size): bool => str_ends_with(trim($size), '%'))
                ), $source['button']);
                $extraRules .= $presentation->css($host, array_filter($fills), $toggle, resolved: true);
            }
            $openerBoxRules = $openRule . $extraRules;
            if ($capturedArtwork) {
                $extraRules .= str_replace('%opener%', $open, $source['childrenCss']);
            } else {
                $iconSource = $mixed ? $toggle : ($presentation->icon($toggle) ?? $toggle);
                $extraRules .= $presentation->css($open . '>svg', $source['icon'], $iconSource, resolved: $mixed);
            }
            if (isset($source['labelStyle'])) {
                $extraRules .= $presentation->css($open . '>.' . NavigationOpenerPresentation::LABEL_CLASS, $source['labelStyle'], $toggle, resolved: true);
            }
        }
        if ( null !== $offsetPanel ) {
            $openPanel = $host . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay)';
            $close = $openPanel . ' .wp-block-navigation__responsive-container-close';
            $content = $openPanel . ' .wp-block-navigation__responsive-container-content';
            // The close button repeats the opener's box in the opener's own
            // flex line, so it covers the hidden opener wherever that sits.
            $dropdown = $offsetPanel instanceof DropdownNavigationPanel;
            $extraRules .= $this->passivePanelFrameCss($host, $openPanel, $dropdown || array() !== $placement)
                . $openPanel . ',' . $openPanel . ' .wp-block-navigation__responsive-close,' . $openPanel . ' .wp-block-navigation__responsive-dialog{display:flex!important;flex-direction:row!important;justify-content:inherit!important;align-items:inherit!important;width:100%!important;max-width:none!important;margin:0!important;overflow:visible!important}'
                . str_replace($host . '>.wp-block-navigation__responsive-container-open', $close, $openerBoxRules)
                . $close . '{' . ( array() === ( $dropdown ? $openPlacement : $placement ) ? 'position:relative!important;inset:auto!important;' : '' ) . 'display:flex!important;flex-shrink:0!important;z-index:' . $offsetPanel->closeLevel() . '!important}'
                . str_replace(array( '%s', '%h' ), array( $close, $host ), $offsetClose)
                . $offsetPanel->css($content, $offsetPanelPaint);
            if ( SourceDom::elementContains($navigation, $offsetPanel->element) ) {
                // Core repeats the panel's classes, and so its closed box, on the list.
                // The boxes between the panel and the links still inset them.
                $padding = array( 'padding:0!important' );
                foreach ( $this->navigationStyles->collapsedPanelChain($navigation) as $box ) {
                    if ( ! $box->isSameNode($offsetPanel->element) && SourceDom::elementContains($offsetPanel->element, $box) ) {
                        $padding = NavigationListPadding::within($padding, $this->session, $this->styleResolver, $box, $this->styleResolver->isRightToLeft($box), false);
                    }
                }
                $extraRules .= $content . '>.wp-block-navigation__container{position:static!important;width:auto!important;height:auto!important;max-height:none!important;' . implode(';', $padding) . ';visibility:visible!important;opacity:1!important;overflow:visible!important}';
            }
        } elseif ( null !== $labelType && 'button' === strtolower($toggle->tagName) ) {
            // The same control closes the source menu, so Core's own close
            // button repeats it. Its colour is only known to show on its own
            // background; without one the panel's colour stays.
            $surface = $this->styleResolver->authorViewport->collapsed($toggle, array('background', 'background-color'));
            $ownsSurface = CssColor::opaque($this->portableCollapsedPaint($toggle, $this->backgroundColorLayer($toggle, (string) ($surface['background-color'] ?? $surface['background'] ?? ''))));
            $closeStyles = array_map(static fn (array $values): array => $ownsSurface ? $values : array_diff_key($values, array('color' => true)), $labelType);
            $close = $host . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay) .wp-block-navigation__responsive-container-close';
            $extraRules .= $close . '{font:revert!important;letter-spacing:normal!important;padding:1px 6px!important}'
                . $presentation->css($close, $buttonPresentation, $toggle)
                . $presentation->css($close, $closeStyles, $toggle);
        } elseif (null !== $source && !$mixed && !$capturedArtwork && !isset($source['text']) && null === $presentation->icon($toggle) && $this->hasNavigationHeader($navigation)) {
            $paint = $this->responsiveNavigationOverlayAttributes($navigation)['customOverlayBackgroundColor'] ?? '';
            if ('' !== $paint) {
                $openPanel = $host . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay)';
                // The passive panel is below the retained header row. Keep Core's
                // close icon in the replacement host, the source burger's slot.
                $extraRules .= ( array() === $placement ? $host . '{position:relative!important}' : '' )
                    . $this->passivePanelFrameCss($host, $openPanel, true)
                    . $openPanel . ' .wp-block-navigation__responsive-container-content{position:fixed!important;inset:0!important;box-sizing:border-box!important;background:' . $paint . '!important;z-index:-1!important}'
                    . $openPanel . ' .wp-block-navigation__responsive-container-close{position:absolute!important;inset:0!important;display:flex!important;align-items:center!important;justify-content:center!important;' . implode(';', $declarations) . '}'
                    . $openPanel . ' .wp-block-navigation__responsive-container-close{box-sizing:content-box!important;width:' . $source['icon']['']['width'] . '!important;height:' . $source['icon']['']['height'] . '!important;padding:1px 6px!important;border:0!important;background:transparent!important}'
                    . $openPanel . ' .wp-block-navigation__responsive-container-close svg{display:block!important;width:100%!important;height:100%!important}';
            }
        }
        if ( str_contains($extra, 'SVG_HIDE') ) {
            $extraRules .= $host . '>.wp-block-navigation__responsive-container-open svg{display:none!important}';
        }
        if ( str_contains($extra, 'AFTER:') ) {
            $afterBody = substr($extra, strpos($extra, 'AFTER:') + 6);
            $extraRules .= $host . '>.wp-block-navigation__responsive-container-open::after{' . $afterBody . '}';
        }
        if ( array() !== $fontGlyph ) {
            $open = $host . '>.wp-block-navigation__responsive-container-open';
            $extraRules .= $open . ' svg{display:none!important}' . $open . '::before{';
            foreach ( $fontGlyph as $property => $value ) {
                $extraRules .= $property . ':' . $value . '!important;';
            }
            $extraRules = rtrim($extraRules, ';') . '}';
        }
        if ( $always ) {
            // The generic list repair exposes closed containers above Core's
            // 600px switch. This occurrence owns an always-overlay control, so
            // its closed panel stays out of layout at every branch width.
            $extraRules .= $host . ' .wp-block-navigation__responsive-container:not(.is-menu-open){display:none!important}';
            if ( $this->navigationToggleSuppressor->isHashAnchorMenuProjection($toggle) ) {
                $extraRules .= $this->nativeNavigationToggleDropdownCss($host, $navigation);
                $extraRules .= $this->nativeNavigationToggleOpenControlCss($host);
            } elseif ( $bindsPanel && null === $offsetPanel ) {
                $extraRules .= $this->nativeNavigationBoundPanelCss($host, $navigation);
            }
        }
        // A superseded burger uses Core's viewport overlay, not the source
        // dropdown's header-bound geometry. Other mobile-only drawers retain
        // their existing panel projection within the collapsed range.
        $drawerRules = ! $always && $bindsPanel && null === $offsetPanel ? $this->nativeNavigationBoundPanelCss($host, $navigation) : '';
        $drawerRules .= null === $offsetPanel ? $this->nativeNavigationDrawerCss($host, $navigation, $toggle) : '';
        if ( null !== $sidePanel ) {
            $drawerRules = $sidePanel->css($host . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay)', $sidePanelPaint);
        }
        $panelRule = $this->collapsePanelVisibilityRule($host, $navigation, $always);
        if ( $always ) {
            $rule = $hostRule . $openRule . $extraRules . $panelRule;
        } elseif ( '' === $collapseBoundary ) {
            $rule = '@media(max-width:' . ( self::CORE_OVERLAY_BREAKPOINT - 1 ) . 'px){' . $hostRule . $openRule . $extraRules . $drawerRules . $panelRule . '}';
        } else {
            $rule = '@media(max-width:' . $collapseBoundary . '){' . $hostRule . $openRule . $extraRules . $drawerRules . $panelRule . '}'
                . $this->sourceBoundaryOverlayCss($host, $collapseBoundary, !$mixed && !$capturedArtwork);
        }
        if ( '' !== $absentAbove ) {
            $rule .= '@media(min-width:' . $absentAbove . '){' . $host . '{display:none!important}}';
        }
        $this->session->generatedSupportStylesheetState()->registerNativeNavigationToggle($marker, $rule);
        return $marker;
    }

    private function alwaysCollapsed(DOMElement $navigation, DOMElement $toggle): bool
    {
        return 'always' === ($this->session->navigationProjectionState()->model($navigation)?->projectedOverlayModes[$toggle->getNodePath()] ?? 'mobile');
    }

    /** The source panel this menu opens below its header, when it is one. */
    private function offsetPanel(DOMElement $navigation): OffsetNavigationPanel|DropdownNavigationPanel|null
    {
        $toggle = $this->session->navigationProjectionState()->currentToggle($navigation)?->opener;
        // An always-collapsed menu also opens at desktop widths, where these
        // phone declarations do not describe its panel. A mirror control
        // lays out its panel's links itself.
        if ( ! $toggle instanceof DOMElement || $this->alwaysCollapsed($navigation, $toggle) || 'select' === strtolower($toggle->tagName)
            || $this->navigationToggleSuppressor->isMirrorControl($toggle) ) {
            return null;
        }

        return OffsetNavigationPanel::resolve($this->styleResolver, $toggle, $navigation, self::openStateClasses(...))
            ?? DropdownNavigationPanel::resolve($this->styleResolver, $toggle, $navigation, self::openStateClasses(...));
    }

    /**
     * Keep the header row in place and usable while the menu is open. Core's
     * open animation leaves a transform, and its z-index a stacking context,
     * either of which would tie the fixed panel to this container.
     */
    private function passivePanelFrameCss(string $host, string $openPanel, bool $inPlace): string
    {
        return $host . ':has(.is-menu-open) .wp-block-navigation__responsive-container-open{visibility:hidden!important}'
            . $openPanel . '{position:' . ( $inPlace ? 'static' : 'absolute' ) . '!important;' . ( $inPlace ? '' : 'inset:0!important;' ) . 'background:transparent!important;padding:0!important;transform:none!important;animation:none!important;z-index:auto!important}'
            . $openPanel . ' .wp-block-navigation__responsive-dialog{position:static!important}';
    }

    /**
     * Place a dropped-down panel against the source's own header. Its offsets
     * and percentages count from the box around the menu, so neither this host
     * nor Core's wrappers may stand between the two while the menu is open.
     *
     * `%s` stands for the close button and `%h` for the host.
     *
     * @param list<string> $slotDeclarations
     */
    private function dropdownFrameCss(DropdownNavigationPanel $panel, DOMElement $navigation, array $slotDeclarations): string
    {
        // Core repeats the host's classes on its inner list, which holds no panel.
        $openHost = '%h:has(.is-menu-open)';
        $openPanel = '%h .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay)';
        // The close button takes the opener's place in the row. The opener
        // stays focusable: Core hands focus back to it before the menu closes.
        $css = $openHost . '>.wp-block-navigation__responsive-container-open{position:absolute!important;visibility:visible!important;opacity:0!important;pointer-events:none!important}'
            // The page still scrolls behind a panel that covers part of it.
            . 'html.has-modal-open:has(' . $openPanel . '){overflow:visible!important}';
        if ( $panel->element->isSameNode($navigation) && ( new NavigationRowLayout($this->session, $this->styleResolver) )->hasFullLinks($navigation, $panel->state) ) {
            $css .= $openPanel . ' .wp-block-navigation__responsive-container-content>.wp-block-navigation__container>.wp-block-navigation-item{align-self:stretch!important;align-items:stretch!important}';
        }
        if ( $panel->inFlow ) {
            return $css . $openHost . ',' . $openPanel . ',' . $openPanel . ' .wp-block-navigation__responsive-close,' . $openPanel . ' .wp-block-navigation__responsive-dialog{display:contents!important}'
                . ( array() === $slotDeclarations ? '' : '%s{' . implode(';', $slotDeclarations) . '}' );
        }
        $container = $this->collapsedContainingBlock($panel->element);

        return $css . ( $container instanceof DOMElement && SourceDom::elementContains($navigation, $container) ? '' : $openHost . '{position:static!important}' );
    }

    /**
     * Core's close icon in a colour that shows where the source button sits,
     * at the size of the source's own icon. `%s` stands for the close button.
     *
     * @param array{icon:array<string,array<string,string>>}|null $source
     * @param array<string, string> $fontGlyph
     */
    private function offsetPanelCloseCss(DOMElement $toggle, ?array $source, array $fontGlyph): string
    {
        $icon = $source['icon'][''] ?? array();
        $own = $this->styleResolver->authorViewport->collapsed($toggle, array('background', 'background-color'));
        $own = $this->portableCollapsedPaint($toggle, $this->backgroundColorLayer($toggle, (string) ($own['background-color'] ?? $own['background'] ?? '')));
        $own = '' !== $own && CssColor::opaque($own) ? $own : '';
        // WCAG asks 3:1 of a control's icon.
        $shows = static fn (string $color, string $surface): bool => 3.0 <= (float) CssColor::contrastRatio($color, $surface);
        $behind = $own ?: $this->opaqueSurfaceBehind($toggle);
        // The source's icon shows where it is drawn, which can be over a
        // picture or another section. Only the button's own fill can tell
        // that its colour was misread.
        $drawn = array_values(array_filter(
            $this->drawnToggleColors($toggle, $source, $fontGlyph),
            static fn (string $color): bool => CssColor::opaque($color) && ( '' === $own || $shows($color, $own) )
        ));
        // A drawing in several colours can start with a shape that only backs
        // the others, in the colour of the box behind it.
        $visible = '' === $behind ? array() : array_values(array_filter($drawn, static fn (string $color): bool => $shows($color, $behind)));
        $color = $visible[0] ?? $drawn[0] ?? '';
        if ( '' === $color ) {
            $surface = $behind ?: '#fff';
            foreach ( array( $icon['fill'] ?? '', $icon['stroke'] ?? '', $this->collapsedInheritedValue($toggle, 'color'), '#000', '#fff' ) as $color ) {
                if ( $shows($color, $surface) ) {
                    break;
                }
            }
        }
        $css = '%s{color:' . $color . '!important}';
        $width = $icon['width'] ?? $fontGlyph['font-size'] ?? '';
        $height = $icon['height'] ?? $width;
        if ( null !== CssLength::toPx($width) && null !== CssLength::toPx($height) ) {
            $css .= '%s svg{width:' . $width . '!important;height:' . $height . '!important}';
        }

        return $css;
    }

    /**
     * The colours the source draws a menu button's icon or word in, as far as
     * they can be read: a glyph, a drawing, bars, then text.
     *
     * @param array{icon:array<string,array<string,string>>}|null $source
     * @param array<string, string> $fontGlyph
     * @return list<string>
     */
    private function drawnToggleColors(DOMElement $toggle, ?array $source, array $fontGlyph): array
    {
        // A button takes the page's text colour only when told to.
        $textColor = fn (DOMElement $part): string => 'button' === strtolower($toggle->tagName)
            && '' === ( $this->styleResolver->authorViewport->collapsed($toggle, array('color'))['color'] ?? '' )
            && $this->collapsedInheritedValue($part, 'color') === $this->collapsedInheritedValue($toggle, 'color')
            ? '' : $this->collapsedInheritedValue($part, 'color');
        $colors = array( $fontGlyph['color'] ?? '', $this->sourceGlyphColor($toggle) );
        foreach ( $toggle->getElementsByTagName('svg') as $svg ) {
            foreach ( SourceDom::subtreeElements($svg) as $shape ) {
                // What a drawing only refers to is not drawn there.
                for ( $box = $shape; $box instanceof DOMElement && ! $box->isSameNode($svg); $box = $box->parentNode ) {
                    if ( in_array(strtolower($box->tagName), array( 'defs', 'clippath', 'mask' ), true) ) {
                        continue 2;
                    }
                }
                $stated = $this->styleResolver->authorViewport->collapsed($shape, array('fill', 'stroke'));
                foreach ( array( 'fill', 'stroke' ) as $property ) {
                    $value = $this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant((string) ( $stated[$property] ?? $shape->getAttribute($property) )), $shape);
                    $colors[] = 'currentcolor' === strtolower(trim($value)) ? $textColor($shape) : trim($value);
                }
            }
        }
        foreach ( $toggle->getElementsByTagName('*') as $bar ) {
            if ( 0 !== $bar->childElementCount || '' !== trim($bar->textContent ?? '') ) {
                continue;
            }
            $paint = $this->styleResolver->authorViewport->collapsed($bar, array('background', 'background-color'));
            $paint = (string) ($paint['background-color'] ?? $paint['background'] ?? '');
            $colors[] = str_contains(strtolower($this->styleResolver->customProperties->resolve($paint, $bar)), 'currentcolor')
                ? $textColor($bar) : $this->portableCollapsedPaint($bar, $this->backgroundColorLayer($bar, $paint));
        }
        if ( isset($source['text']) || $this->navigationToggleSuppressor->showsWord($toggle) ) {
            $colors[] = $textColor($toggle);
        }

        return $colors;
    }

    private function sourceOpener(NavigationOpenerPresentation $presentation, DOMElement $toggle, bool $always): ?array
    {
        // Some captures open the menu and stamp a binding; others only
        // observe the authored aria-controls button in the page box tree.
        if ('button' === strtolower($toggle->tagName)
            && ($toggle->hasAttribute(CaptureEvidence::DIALOG_TRIGGER)
                || ($toggle->hasAttribute('aria-controls') && $this->session->boxTreeWrapperEvidence()->observedButton($toggle)))) {
            $artwork = $presentation->capturedArtwork($toggle);
            if (null !== $artwork) return $artwork;
        }
        return $presentation->source($toggle, $always);
    }

    /** @param array<string,mixed> $attrs @return array<string,mixed> */
    public function withSourceOpener(array $attrs, DOMElement $navigation): array
    {
        $toggle = $this->session->navigationProjectionState()->currentToggle($navigation)?->opener;
        if (!$toggle instanceof DOMElement) return $attrs;
        $source = $this->sourceOpener(new NavigationOpenerPresentation($this->styleResolver, $this->svgMarkup), $toggle, $this->alwaysCollapsed($navigation, $toggle));
        if (null !== $source) {
            $metadata = isset($source['text']) ? array('text' => $source['text']) : array(isset($source['childrenCss']) ? 'capturedArtwork' : 'svg' => $source['artwork']);
            if ('' !== ($source['label'] ?? '')) {
                $metadata['label'] = $source['label'];
                $metadata['labelBeforeIcon'] = $source['labelBeforeIcon'] ?? false;
            }
            $attrs['metadata'][NavigationOpenerPresentation::METADATA_KEY] = $metadata;
        } elseif (NavigationOpenerPresentation::isTextOnly($toggle)) {
            // A text-only opener has no icon. Core's own word for it is "Menu",
            // and "Close" for the button that closes it.
            $attrs['hasIcon'] = false;
            $label = (new NavigationOpenerPresentation($this->styleResolver))->textLabel($toggle);
            if (! in_array($label, array('', 'Menu'), true)) {
                $attrs['metadata'][NavigationOpenerPresentation::METADATA_KEY] = array('label' => $label);
            }
        }
        return $attrs;
    }

    /**
     * Keep the links the source leaves in its collapsed bar there, beside the
     * open button, and the ones it hides reachable in the overlay.
     *
     * @param array<string, mixed> $attrs
     * @param array<int, array<string, mixed>> $links One per anchor.
     * @param list<DOMElement> $anchors
     * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>}
     */
    public function withRestingItems(array $attrs, array $links, array $anchors, DOMElement $navigation): array
    {
        $toggle = $this->session->navigationProjectionState()->currentToggle($navigation)?->opener;
        $resting = $toggle instanceof DOMElement ? (new NavigationRestingItems($this->styleResolver))->resolve($navigation, $toggle, $anchors) : null;
        if ( null === $resting ) {
            return array( $attrs, $links );
        }
        $below = $this->sourceCollapseBoundary($this->session->navigationProjectionState()->currentCollapseBreakpoint($navigation));
        $below = '' === $below ? ( self::CORE_OVERLAY_BREAKPOINT - 1 ) . 'px' : $below;
        $hasResting = in_array(true, $resting, true);
        $marker = 'blocks-engine-navigation-resting-items-' . substr(hash('sha256', $below . ( $hasResting ? ';resting' : '' )), 0, 12);
        $this->session->generatedSupportStylesheetState()->registerNativeNavigationOverlay($marker, NavigationRestingItems::css($marker, $below, $hasResting));
        $attrs['className'] = trim(($attrs['className'] ?? '') . ' ' . $marker);
        foreach ( array_keys(array_filter($resting)) as $index ) {
            $links[$index]['attrs']['className'] = trim(($links[$index]['attrs']['className'] ?? '') . ' ' . NavigationRestingItems::ITEM_CLASS);
        }

        return array( $attrs, $links );
    }

    /**
     * Record the controls that scroll a menu sideways, so the theme can render
     * them inside the native menu. Only a complete pair is carried.
     *
     * @param array<string,mixed> $attrs
     * @return array<string,mixed>
     */
    public function withScrollControls(array $attrs, DOMElement $navigation): array
    {
        $presentation = new NavigationOpenerPresentation($this->styleResolver, $this->svgMarkup);
        $host = '.wp-block-navigation>.blocks-engine-navigation-scroll-control';
        $artwork = array();
        $rules = array();
        foreach ($navigation->getElementsByTagName('*') as $control) {
            $name = array('-1' => 'back', '1' => 'forward')[SourceDom::attr($control, CaptureEvidence::SCROLL_DIRECTION)] ?? null;
            if (null === $name || isset($artwork[$name])) continue;
            $source = $presentation->source($control);
            if (null === $source || '' === $source['artwork'] || isset($source['label'])) return $attrs;
            $artwork[$name] = $source['artwork'];
            $rules[] = array('.is-' . $name . '>button', $source['button'], $control);
            $rules[] = array('.is-' . $name . '>button>svg', $source['icon'], $control);
        }
        if (2 !== count($artwork)) return $attrs;
        ksort($artwork);
        $css = static function (string $scope) use ($rules, $presentation, $host): string {
            // A zero-width sticky holder stays at the visible edge of the row
            // it scrolls with, and lets the control hang over the links.
            $css = $scope . $host . '{position:sticky;z-index:2;display:flex;flex:none;align-self:stretch;width:0;direction:ltr}'
                . $scope . $host . '[hidden]{display:none}'
                . $scope . $host . '.is-back{left:0}'
                . $scope . $host . '.is-forward{right:0;justify-content:flex-end}'
                . $scope . $host . '>button{flex:none;display:flex;align-items:center;margin:0;border:0;border-radius:0;cursor:pointer}';
            foreach ($rules as [$selector, $declarations, $control]) $css .= $presentation->css($scope . $host . $selector, $declarations, $control);
            return $css;
        };
        $marker = 'blocks-engine-navigation-scroll-controls-' . substr(hash('sha256', $css('')), 0, 12);
        $this->session->generatedSupportStylesheetState()->registerNativeNavigationOverlay($marker, $css('.' . $marker));
        $attrs['className'] = trim(($attrs['className'] ?? '') . ' ' . $marker);
        $attrs['metadata']['blocksEngineNavigationScrollControls'] = $artwork;
        return $attrs;
    }

    /**
     * Core supports for the source's mobile panel. Only portable paint and
     * horizontal packing belong here; Core owns the overlay's vertical stack.
     *
     * @return array<string, mixed>
     */
    public function responsiveNavigationOverlayAttributes(DOMElement $navigation): array
    {
        $attrs = array();
        $panels = $this->navigationStyles->overlayPanelBoxes($navigation);
        $state = $this->openMenuState($navigation);
        $sheet = $this->openMenuSheet($navigation, $state);
        if ( null !== $sheet ) array_unshift($panels, $sheet);
        foreach ( $panels as $panel ) {
            $values = $this->openPanelDeclarations($panel, array('background', 'background-color', 'color', 'text-align', 'align-items', 'flex-direction'), $state);
            $background = '';
            foreach ( $values as $property => $value ) {
                if ( in_array($property, array('background', 'background-color'), true) ) {
                    if ( '' === $background || CssValueInspector::isImportant($value) || ! CssValueInspector::isImportant($background) ) $background = $value;
                } elseif ( 'color' === $property ) {
                    $paint = $this->portableCollapsedPaint($panel, $value);
                    if ( '' !== $paint ) $attrs['customOverlayTextColor'] = $paint;
                } else {
                    $justify = match ($this->overlayAlignmentKeyword($property, $values)) {
                        'end', 'right', 'flex-end' => 'right',
                        'center' => 'center',
                        'start', 'left', 'flex-start' => 'left',
                        default => '',
                    };
                    if ( '' !== $justify ) $attrs['layout'] = array('type' => 'flex', 'justifyContent' => $justify);
                }
            }
            $paint = $this->portableCollapsedPaint($panel, $this->backgroundColorLayer($panel, $background));
            if ( '' !== $paint ) $attrs['customOverlayBackgroundColor'] = $paint;
        }
        if ( ! isset($attrs['customOverlayTextColor']) && $this->session->navigationProjectionState()->isInsideReplacedMenuPanel($navigation) ) {
            $color = $this->sharedLabelColor($navigation);
            if ( '' !== $color ) $attrs['customOverlayTextColor'] = $color;
        }
        if ( ! isset($attrs['customOverlayTextColor']) && isset($attrs['customOverlayBackgroundColor']) ) {
            // Core paints an opened menu's text black when the block states no
            // colour, and links that inherit theirs would turn black with it.
            $color = $this->inheritedLabelColor($navigation, $attrs['customOverlayBackgroundColor'], $state);
            if ( '' !== $color ) $attrs['customOverlayTextColor'] = $color;
        }
        if ( isset($attrs['customOverlayTextColor']) && ! isset($attrs['customOverlayBackgroundColor']) ) {
            // The source text was painted for the surface behind the menu,
            // not for Core's white overlay: open the panel on that surface.
            $surface = $this->opaqueSurfaceBehind($navigation, $state);
            if ( '' !== $surface ) $attrs['customOverlayBackgroundColor'] = $surface;
        }

        return $attrs;
    }

    /**
     * The one colour every link label in the menu is painted, read from the
     * innermost wrapper that states it. The sheet's own text colour applies to
     * nothing the visitor sees when the labels state theirs further in.
     */
    private function sharedLabelColor(DOMElement $navigation): string
    {
        $shared = '';
        foreach ( $navigation->getElementsByTagName('a') as $anchor ) {
            $color = '';
            for ( $node = $anchor; $node instanceof DOMElement; $node = $only ) {
                $value = $this->styleResolver->authorViewport->collapsed($node, array('color'))['color'] ?? '';
                $color = $this->portableCollapsedPaint($node, (string) $value) ?: $color;
                $only = 1 === $node->childElementCount ? $node->firstElementChild : null;
            }
            if ( '' === $color || ( '' !== $shared && $color !== $shared ) ) {
                return '';
            }
            $shared = $color;
        }

        return $shared;
    }

    /**
     * The one colour the menu's links take from around it (`a{color:inherit}`),
     * or empty. A link that states its own keeps that; when all of them do, the
     * menu's surroundings colour its Close button if it shows better in that
     * than in Core's black.
     *
     * @param array{0: DOMElement, 1: list<string>}|null $state
     */
    private function inheritedLabelColor(DOMElement $navigation, string $background, ?array $state): string
    {
        $shared = '';
        foreach ( $navigation->getElementsByTagName('a') as $anchor ) {
            $value = $this->openColor($anchor, $state);
            // Without a colour of its own a link has the browser's, not its parent's.
            if ( '' === $value ) return '';
            if ( ! self::takesParentColor($value) ) continue;
            $color = $this->surroundingColor($anchor, $state);
            if ( '' === $color || ( '' !== $shared && $color !== $shared ) ) return '';
            $shared = $color;
        }

        if ( '' !== $shared ) return $shared;
        $color = $this->surroundingColor($navigation, $state);

        return '' !== $color && CssColor::contrastRatio($color, $background) > CssColor::contrastRatio('#000', $background) ? $color : '';
    }

    /**
     * The colour an element without one of its own has while the menu is open, or empty.
     *
     * @param array{0: DOMElement, 1: list<string>}|null $state
     */
    private function surroundingColor(DOMElement $element, ?array $state): string
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $value = $this->openColor($node, $state);
            if ( '' !== $value && ! self::takesParentColor($value) ) return $this->portableCollapsedPaint($node, $value);
        }

        return '';
    }

    /** @param array{0: DOMElement, 1: list<string>}|null $state */
    private function openColor(DOMElement $element, ?array $state): string
    {
        return $this->openPanelDeclarations($element, array('color'), $state)['color'] ?? '';
    }

    private static function takesParentColor(string $value): bool
    {
        return in_array(CssValueInspector::comparable($value), array( 'inherit', 'unset' ), true);
    }

    /**
     * The nearest opaque background colour an ancestor paints behind the open menu.
     *
     * @param array{0: DOMElement, 1: list<string>}|null $state
     */
    private function opaqueSurfaceBehind(DOMElement $navigation, ?array $state = null): string
    {
        for ( $node = $navigation->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            $values = $this->openPanelDeclarations($node, array('background', 'background-color'), $state);
            $paint = $this->portableCollapsedPaint($node, $this->backgroundColorLayer($node, (string) ($values['background-color'] ?? $values['background'] ?? '')));
            if ( '' !== $paint && CssColor::opaque($paint) ) return $paint;
        }

        return '';
    }

    /** Include only full-bleed, passive backdrop children of the controlled panel chain. */
    /**
     * The classes script adds to a panel when its menu opens, named by its
     * WordPress Interactivity class directives (`data-wp-class--is-menu-open`).
     * The overlay is the opened panel, so its paint is read in that state.
     *
     * @return list<string>
     */
    private static function openStateClasses(DOMElement $panel): array
    {
        $classes = array();
        foreach ( $panel->attributes as $attribute ) {
            if ( str_starts_with($attribute->name, 'data-wp-class--') && '' !== substr($attribute->name, 15) ) {
                $classes[] = substr($attribute->name, 15);
            }
        }
        return $classes;
    }

    /**
     * The state script puts the source in to open this menu, or null when the
     * menu shows without a class or no class is known to show it.
     *
     * @return array{0: DOMElement, 1: list<string>}|null
     */
    private function openMenuState(DOMElement $navigation): ?array
    {
        foreach ( $this->navigationStyles->collapsedPanelChain($navigation) as $box ) {
            $state = $this->styleResolver->authorViewport->openingState($box);
            if ( null !== $state ) return $state;
        }

        return null;
    }

    /**
     * The header that becomes the opened menu's sheet: script opens it, and it
     * then covers the screen (`header.open{position:fixed;inset:0}`).
     *
     * @param array{0: DOMElement, 1: list<string>}|null $state
     */
    private function openMenuSheet(DOMElement $navigation, ?array $state): ?DOMElement
    {
        if ( null === $state || 'body' === strtolower($state[0]->tagName) || ! SourceDom::elementContains($state[0], $navigation) ) return null;
        $position = $this->openPanelDeclarations($state[0], array('position'), $state)['position'] ?? '';

        return 'fixed' === strtolower(CssValueInspector::withoutImportant($position)) ? $state[0] : null;
    }

    /**
     * What a box of the menu states on phones once the menu is open.
     *
     * @param list<string> $properties
     * @param array{0: DOMElement, 1: list<string>}|null $state
     * @return array<string, string>
     */
    private function openPanelDeclarations(DOMElement $box, array $properties, ?array $state): array
    {
        $own = self::openStateClasses($box);
        if ( array() !== $own || null === $state ) return $this->styleResolver->authorViewport->collapsed($box, $properties, $own);

        return $this->styleResolver->authorViewport->atViewport($box, $properties, StyleResolver::MOBILE_REFERENCE_WIDTH, stateClasses: $state[1], stateElement: $state[0]);
    }

    /**
     * The type and colour every link takes on only once the menu is open.
     *
     * @param array{0: DOMElement, 1: list<string>}|null $state
     * @return list<string>
     */
    private function openLinkDeclarations(DOMElement $navigation, ?array $state): array
    {
        if ( null === $state ) return array();
        $properties = array('color', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing', 'text-transform', 'text-decoration');
        $shared = null;
        foreach ( $navigation->getElementsByTagName('a') as $anchor ) {
            $opened = array_diff_assoc($this->openPanelDeclarations($anchor, $properties, $state), $this->styleResolver->authorViewport->collapsed($anchor, $properties));
            foreach ( $opened as $property => $value ) {
                $opened[$property] = $this->styleResolver->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($value), $anchor, StyleResolver::MOBILE_REFERENCE_WIDTH);
            }
            $shared = null === $shared ? $opened : array_intersect_assoc($shared, $opened);
        }
        $declarations = array();
        foreach ( $this->styleResolver->stylesheetRuleAnalyzer()->safeVisualDeclarations($shared ?? array()) as $property => $value ) {
            if ( '' !== trim($value) && ! preg_match('/[{}<>;]|var\(|url\(/i', $value) ) $declarations[] = $property . ':' . $value . '!important';
        }

        return $declarations;
    }

    private const PADDING = array('padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left');

    /** Carry panel paint and content-box repairs onto Core's default open overlay. */
    public function responsiveNavigationOverlayMarker(DOMElement $navigation): string
    {
        $attrs = $this->responsiveNavigationOverlayAttributes($navigation);
        $background = $attrs['customOverlayBackgroundColor'] ?? '';
        $color = $attrs['customOverlayTextColor'] ?? '';
        $listPadding = array();
        $state = $this->openMenuState($navigation);
        $linkDeclarations = $this->openLinkDeclarations($navigation, $state);
        $chain = $this->navigationStyles->collapsedPanelChain($navigation);
        // An offset panel insets the whole list itself.
        foreach ($chain[0]->hasAttribute(CaptureEvidence::fluidIgnorePaddingAttribute()) || true === $this->offsetPanel($navigation)?->element->isSameNode($chain[0]) ? array() : ( null === $state ? $this->styleResolver->cascade->collapsedViewportDeclarations($chain[0], self::PADDING) : $this->openPanelDeclarations($chain[0], self::PADDING, $state) ) as $property => $value) {
            $value = $this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant($value), $chain[0]);
            if ('' !== trim($value) && !preg_match('/[{}<>;]|var\(|url\(/i', $value)) {
                $listPadding[] = $property . ':' . $value . '!important';
            }
        }
        $replacesPanelGutter = array() !== $listPadding && ! $chain[0]->isSameNode($navigation);
        $list = $chain[count($chain) - 1];
        if ( ! $list->isSameNode($chain[0]) && in_array(strtolower($list->tagName), array( 'ul', 'ol' ), true) ) {
            // The toggle's host reset also lands on the list, which repeats the host's classes.
            $listPadding = NavigationListPadding::within($listPadding, $this->session, $this->styleResolver, $list, $this->styleResolver->isRightToLeft($list), 'always' === $this->session->navigationProjectionState()->currentOverlayMode($navigation));
        }
        $alignmentMarker = trim($this->responsiveNavigationAlignmentMarker($navigation) . ' ' . $this->responsiveNavigationRowMarkers($navigation) . ' ' . $this->responsiveNavigationHeaderOffsetMarker($navigation));
        if ( '' === $background && '' === $color && array() === $listPadding && array() === $linkDeclarations ) {
            return $alignmentMarker;
        }

        $declarations = array();
        if ( '' !== $background ) {
            $declarations[] = 'background:' . $background . '!important';
        }
        if ( '' !== $color ) {
            $declarations[] = 'color:' . $color . '!important';
        }
        $sheet = $this->openMenuSheet($navigation, $state);
        foreach ( null === $sheet ? array() : $this->openPanelDeclarations($sheet, self::PADDING, $state) as $property => $value ) {
            $value = $this->styleResolver->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($value), $sheet, StyleResolver::MOBILE_REFERENCE_WIDTH);
            if ( '' !== trim($value) && ! preg_match('/[{}<>;]|var\(|url\(/i', $value) ) $declarations[] = $property . ':' . $value . '!important';
        }
        $marker = 'blocks-engine-navigation-overlay-' . substr(hash('sha256', implode(';', $declarations) . "\0" . implode(';', $listPadding) . ( array() === $linkDeclarations ? '' : "\0" . implode(';', $linkDeclarations) )), 0, 12);
        // A custom overlay template part styles itself; Core marks that
        // container `disable-default-overlay`, and this must not reach it.
        $open = '.wp-block-navigation.blocks-engine-native-responsive-navigation.' . $marker
            . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay)';
        $rule = array() === $declarations ? '' : $open . '{' . implode(';', $declarations) . '}';
        if (array() !== $listPadding) {
            // The generic list reset removes its padding; in the open panel,
            // this list owns the source content box again, including room for
            // scaled icons and nested item wrappers.
            $rule .= $open . ' .wp-block-navigation__container{' . implode(';', $listPadding) . '}';
            if ( $replacesPanelGutter ) {
                // The discarded panel gutter replaces Core's inline sheet
                // gutter, rather than adding a second inset around the list.
                $rule .= $open . '{padding-inline:0!important}';
            }
        }
        if ( array() !== $linkDeclarations ) {
            $rule .= $open . ' .wp-block-navigation-item__content{' . implode(';', $linkDeclarations) . '}';
        }
        $this->session->generatedSupportStylesheetState()->registerNativeNavigationOverlay($marker, $rule);

        return trim($marker . ' ' . $alignmentMarker);
    }

    /**
     * Show core's submenu toggle inside the open overlay, painted like the
     * source's own, and keep a submenu closed until its toggle opens it.
     *
     * Everything hangs off `aria-expanded`, which core's script owns: where
     * core still reports every overlay submenu as expanded, all links show.
     */
    public function overlaySubmenuToggleMarker(DOMElement $toggle): string
    {
        $toggles = NavigationPatternContext::OVERLAY_SUBMENU_TOGGLES_CLASS;
        $host = '.wp-block-navigation.blocks-engine-native-responsive-navigation.' . $toggles;
        $open = $host . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay)';
        $button = '.wp-block-navigation__submenu-icon.wp-block-navigation-submenu__toggle';
        $submenu = '.wp-block-navigation__submenu-container';
        // Only core's rendered toggle: the editor draws an inert span instead.
        $item = $open . ' .wp-block-navigation-item.has-child:has(>' . $button . ')';
        $resting = $host . '.' . NavigationPatternContext::OVERLAY_ONLY_SUBMENU_ICON_CLASS . ' .wp-block-navigation-item:not(.is-menu-open *)';
        // Rows span the panel, so toggles line up at its inline end.
        $rule = $open . ' .wp-block-navigation__container:has(' . $button . '){align-self:stretch!important;align-items:stretch!important;box-sizing:border-box!important;width:100%!important}'
            . $item . '{display:grid!important;grid-template-columns:minmax(0,1fr) auto!important;box-sizing:border-box!important;width:100%!important}'
            . $item . '>:not(' . $button . ',' . $submenu . '){grid-column:1!important;align-self:center!important}'
            . $item . '>' . $submenu . '{grid-column:1/-1!important;align-self:stretch!important}'
            . $item . '>' . $button . '{display:inline-flex!important;position:static!important;grid-column:2!important;grid-row:1!important;align-self:center!important;align-items:center!important;justify-content:center!important;box-sizing:border-box!important;min-width:0!important;margin:0!important;padding:0!important;cursor:pointer;transform:none!important}'
            . $item . '>' . $button . '>svg{width:12px!important;height:12px!important;margin:0!important}'
            . $item . '>' . $button . '[aria-expanded="false"]~' . $submenu . '{display:none!important}'
            . $resting . '>.wp-block-navigation__submenu-icon{display:none!important}'
            // With its icon on, core leaves keyboard opening to the toggle.
            // Where the source shows none, focus opens the submenu again.
            . '.wp-block-navigation:where(.' . $toggles . '.' . NavigationPatternContext::OVERLAY_ONLY_SUBMENU_ICON_CLASS . ') .wp-block-navigation-item:where(:not(.is-menu-open *)):focus-within>' . $submenu . '{visibility:visible;overflow:visible;opacity:1;width:auto;height:auto;min-width:200px}';
        $this->session->generatedSupportStylesheetState()->registerNativeNavigationOverlay($toggles, $rule);

        $paint = implode(';', $this->overlaySubmenuTogglePaint($toggle));
        $marker = NavigationPatternContext::OVERLAY_SUBMENU_TOGGLE_PAINT_CLASS_PREFIX . substr(hash('sha256', $paint), 0, 12);
        $this->session->generatedSupportStylesheetState()->registerNativeNavigationOverlay($marker, str_replace($host, $host . '.' . $marker, $item) . '>' . $button . '{' . $paint . '}');

        return $toggles . ' ' . $marker;
    }

    /** @return list<string> The source toggle's box and paint at the collapsed viewport, plain where the source states none. */
    private function overlaySubmenuTogglePaint(DOMElement $toggle): array
    {
        $values = $this->portableCollapsedPlacement($toggle, array( 'width', 'height', 'min-width', 'min-height', 'border-radius', 'background', 'background-color' ));
        $paint = array();
        foreach ( array( 'width', 'height' ) as $dimension ) {
            $size = '';
            foreach ( array( $dimension, 'min-' . $dimension ) as $property ) {
                if ( '' === $size && 1 === preg_match('/^(?:[0-9]*\.)?[0-9]+(?:px|r?em)$/D', $values[$property] ?? '') && ! CssValueInspector::isZeroLength($values[$property]) ) $size = $values[$property];
            }
            $paint[] = $dimension . ':' . ( '' === $size ? '44px' : $size ) . '!important';
        }
        // Whichever background property the cascade let win comes last.
        $background = '';
        foreach ( $values as $property => $value ) {
            if ( str_starts_with($property, 'background') ) $background = $this->backgroundColorLayer($toggle, $value);
        }
        $background = $this->portableCollapsedPaint($toggle, $background);
        $paint[] = 'background:' . ( '' === $background ? 'transparent' : $background ) . '!important';
        $paint[] = 'border-radius:' . ( $values['border-radius'] ?? '0' ) . '!important';
        $color = $this->overlaySubmenuToggleColor($toggle);
        $paint[] = 'color:' . ( '' === $color ? 'inherit' : $color ) . '!important';

        return $paint;
    }

    /** The colour that draws the source toggle's glyph: its SVG, a caret made of borders, or its text. */
    private function overlaySubmenuToggleColor(DOMElement $toggle): string
    {
        $color = $this->sourceGlyphColor($toggle);
        if ( '' !== $color ) return $color;
        foreach ( array_merge(array( $toggle ), iterator_to_array($toggle->getElementsByTagName('*'), false)) as $node ) {
            foreach ( $node->isSameNode($toggle) ? array( 'before', 'after' ) : array( '', 'before', 'after' ) as $pseudo ) {
                $borders = $this->styleResolver->authorViewport->atViewport($node, array( 'border', 'border-color', 'border-top', 'border-right', 'border-bottom', 'border-left' ), StyleResolver::MOBILE_REFERENCE_WIDTH, pseudoElement: $pseudo);
                foreach ( $borders as $value ) {
                    $resolved = $this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant($value), $node);
                    foreach ( CssValueSplitter::splitTopLevelWhitespace(trim($resolved)) as $token ) {
                        if ( null !== CssColor::parse($token) && ! CssValueInspector::isTransparentColor($token) ) return $token;
                    }
                }
            }
        }
        $inherited = $this->collapsedInheritedValue($toggle, 'color');

        // A button does not take its menu's colour unless the author says so.
        return null !== CssColor::parse($inherited) && isset($this->portableCollapsedPlacement($toggle, array( 'color' ))['color']) ? $inherited : '';
    }

    /** Script-owned panel padding follows the live header, never its capture-time pixels. */
    private function responsiveNavigationHeaderOffsetMarker(DOMElement $navigation): string
    {
        $header = $navigation->parentNode;
        while ($header instanceof DOMElement && 'header' !== strtolower($header->tagName)) $header = $header->parentNode;
        if (!$header instanceof DOMElement) return '';
        foreach ($this->navigationStyles->overlayPanelBoxes($navigation) as $box) {
            if (!$box->hasAttribute(CaptureEvidence::fluidIgnorePaddingAttribute())) continue;
            $position = $this->styleResolver->authorViewport->collapsed($box, array('position'));
            if ('fixed' !== ($position['position'] ?? '')) continue;
            $marker = 'blocks-engine-navigation-header-offset';
            $open = '.wp-block-navigation.blocks-engine-native-responsive-navigation.' . $marker . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay)';
            $this->session->generatedSupportStylesheetState()->registerNativeNavigationOverlay($marker,
                $open . ' .wp-block-navigation__responsive-dialog .wp-block-navigation__responsive-container-content{box-sizing:border-box!important;min-height:100dvh!important;padding-top:var(--blocks-engine-navigation-header-height,0px)!important}'
            );
            return $marker;
        }
        return '';
    }

    /**
     * The horizontal alignment one collapsed panel declaration gives its menu
     * items, or '' for a property that does not align them.
     *
     * @param array<string,string> $values
     */
    private function overlayAlignmentKeyword(string $property, array $values): string
    {
        $aligns = 'text-align' === $property || ( 'align-items' === $property && str_starts_with(CssValueInspector::withoutImportant($values['flex-direction'] ?? ''), 'column') );

        return $aligns ? trim(CssValueInspector::withoutImportant($values[$property] ?? '')) : '';
    }

    /** The side of the screen a right-to-left panel aligns its menu items to, or ''. */
    private function rightToLeftOverlaySide(DOMElement $navigation): string
    {
        $side = '';
        foreach ( $this->navigationStyles->overlayPanelBoxes($navigation) as $panel ) {
            $values = $this->styleResolver->authorViewport->collapsed($panel, array('text-align', 'align-items', 'flex-direction'), self::openStateClasses($panel));
            foreach ( array_keys($values) as $property ) {
                $side = match ($this->overlayAlignmentKeyword($property, $values)) {
                    'right', 'start', 'flex-start' => 'right',
                    'left', 'end', 'flex-end' => 'left',
                    'center' => 'center',
                    default => $side,
                };
            }
        }
        return $side;
    }

    private function responsiveNavigationAlignmentMarker(DOMElement $navigation): string
    {
        $alignment = $this->responsiveNavigationOverlayAttributes($navigation)['layout']['justifyContent'] ?? '';
        if ( '' === $alignment ) return '';
        // Flex alignment follows the text direction, `left` and `right` do not.
        $rtl = $this->styleResolver->isRightToLeft($navigation);
        if ( $rtl ) {
            $side = $this->rightToLeftOverlaySide($navigation);
            $alignment = '' === $side ? $alignment : $side;
        }
        $marker = 'blocks-engine-navigation-alignment-' . $alignment . ( $rtl && 'center' !== $alignment ? '-rtl' : '' );
        $open = '.wp-block-navigation.blocks-engine-native-responsive-navigation.' . $marker
            . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay)';
        // Core owns the vertical stack. Only restate its cross-axis and
        // remove desktop submenu indentation inside the default overlay.
        $align = 'center' === $alignment ? 'center' : ( ( 'right' === $alignment ) === $rtl ? 'flex-start' : 'flex-end' );
        $rule = $open . ' .wp-block-navigation__container,' . $open . ' .wp-block-navigation__submenu-container{align-items:' . $align . '!important;text-align:' . $alignment . '!important}'
            . $open . ' .wp-block-navigation__submenu-container{padding-inline:0!important;margin-inline:0!important}'
            . $open . ' .wp-block-navigation-item,' . $open . ' .wp-block-navigation-item__content{text-align:' . $alignment . '!important}'
            // Retained desktop item/link classes and generated presentation
            // carriers can set align-self on the LI or center a nested flex
            // wrapper. Let the overlay's cross-axis alignment flow through the
            // entire item chain, including childless top-level links.
            . $open . ' .wp-block-navigation-item,' . $open . ' .wp-block-navigation-item *{align-self:auto!important;align-items:inherit!important}';
        foreach ($this->navigationStyles->overlayPanelBoxes($navigation) as $box) {
            $values = $this->styleResolver->authorViewport->collapsed($box, array('flex-direction', 'justify-content'));
            if (str_starts_with($values['flex-direction'] ?? '', 'column') && 'center' === ($values['justify-content'] ?? '')) {
                $rule .= $open . ' .wp-block-navigation__responsive-container-content{min-height:100dvh!important;justify-content:center!important;align-items:' . $align . '!important;padding-block:0!important}'
                    . $open . ' .wp-block-navigation__container{flex-direction:column!important;justify-content:center!important}';
                break;
            }
        }
        $this->session->generatedSupportStylesheetState()->registerNativeNavigationOverlay($marker, $rule);

        return $marker;
    }

    /**
     * Markers for a menu whose rows fill the list in the source, and whose
     * list fills the panel. Core aligns both to one side of the open overlay,
     * which shrinks them to their text. The text keeps its side: core still
     * aligns the link inside the row.
     */
    private function responsiveNavigationRowMarkers(DOMElement $navigation): string
    {
        $layout = new NavigationRowLayout($this->session, $this->styleResolver);
        $list = $layout->list($navigation);
        if ( null === $list || ! $layout->hasFullRows($list) ) {
            return '';
        }
        $targets = array( 'blocks-engine-navigation-full-rows' => '.wp-block-navigation-item:not(.' . NavigationStyleProjector::CONTENT_ROW_CLASS . ')' );
        if ( $layout->listFillsPanel($list, $navigation) ) {
            $targets['blocks-engine-navigation-full-list'] = '.wp-block-navigation__container';
        }
        foreach ( $targets as $marker => $target ) {
            $this->session->generatedSupportStylesheetState()->registerNativeNavigationOverlay(
                $marker,
                '.wp-block-navigation.blocks-engine-native-responsive-navigation.' . $marker
                    . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay) ' . $target . '{align-self:stretch!important}'
            );
        }

        return implode(' ', array_keys($targets));
    }

    /**
     * The resting fill of a toggle's single drawn glyph at the collapsed
     * viewport, as a portable colour, or ''. A glyph that paints with
     * currentColor takes its own resolved text colour.
     */
    public function sourceGlyphColor(DOMElement $toggle): string
    {
        $glyph = null;
        foreach ( $toggle->getElementsByTagName('svg') as $svg ) {
            if ( ! $svg instanceof DOMElement || ! SourceDom::svgHasDrawableContent($svg) ) {
                continue;
            }
            if ( null !== $glyph ) {
                return '';
            }
            $glyph = $svg;
        }
        if ( ! $glyph instanceof DOMElement ) {
            return '';
        }
        $fill = CssValueInspector::withoutImportant(trim((string) ($this->styleResolver->authorViewport->collapsed($glyph, array( 'fill' ))['fill'] ?? '')));
        $fill = '' === $fill ? '' : $this->styleResolver->customProperties->resolveAtViewport($fill, $glyph, StyleResolver::MOBILE_REFERENCE_WIDTH);
        if ( 'currentcolor' === strtolower($fill) ) {
            $fill = $this->collapsedInheritedValue($glyph, 'color');
        }
        $fill = trim($fill);

        return null !== CssColor::parse($fill) && ! CssValueInspector::isTransparentColor($fill) ? $fill : '';
    }

    /** An inherited property's value at the collapsed viewport, from the nearest element that states one, or ''. */
    private function collapsedInheritedValue(DOMElement $element, string $property): string
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $value = CssValueInspector::withoutImportant(trim((string) ($this->styleResolver->authorViewport->collapsed($node, array( $property ))[$property] ?? '')));
            if ( '' !== $value && ! in_array(strtolower($value), array( 'inherit', 'currentcolor' ), true) ) {
                return trim($this->styleResolver->customProperties->resolveAtViewport($value, $node, StyleResolver::MOBILE_REFERENCE_WIDTH));
            }
        }

        return '';
    }

    /**
     * The one icon-font glyph a text-free toggle shows at rest at the
     * collapsed viewport (`<i class="fa-bars">` beside a hidden close icon),
     * as the declarations that paint it from the opener's own `::before`.
     *
     * @return array<string, string> Empty when the toggle draws anything else.
     */
    private function sourceFontGlyph(DOMElement $toggle): array
    {
        if ( '' !== trim($toggle->textContent) ) {
            return array();
        }
        $glyph = null;
        foreach ( $toggle->getElementsByTagName('*') as $child ) {
            if ( in_array(strtolower($child->tagName), array( 'svg', 'img', 'picture' ), true) ) {
                return array();
            }
            if ( ! $this->styleResolver->typography()->hasBeforeFontGlyph($child) ) {
                continue;
            }
            for ( $node = $child; $node instanceof DOMElement && ! $node->isSameNode($toggle); $node = $node->parentNode ) {
                if ( $node->hasAttribute('hidden') || 'none' === strtolower(CssValueInspector::withoutImportant($this->styleResolver->authorViewport->collapsed($node, array( 'display' ))['display'] ?? '')) ) {
                    continue 2;
                }
            }
            if ( null !== $glyph ) {
                return array();
            }
            $glyph = $child;
        }
        if ( ! $glyph instanceof DOMElement ) {
            return array();
        }
        $before = $this->styleResolver->beforePseudoDeclarations($glyph);
        $painted = array(
            'content' => $before['content'] ?? '',
            'font-family' => $this->styleResolver->typography()->beforeFontGlyphFamily($glyph) ?? '',
            'font-size' => $before['font-size'] ?? rtrim(rtrim(sprintf('%.3F', $this->nativeNavigationToggleFontSize($glyph)), '0'), '.') . 'px',
        );
        foreach ( array( 'font-weight', 'font-style', 'line-height', 'color' ) as $property ) {
            $painted[$property] = $before[$property] ?? $this->collapsedInheritedValue($glyph, $property);
        }

        return array_filter($painted, static fn (string $value): bool => '' !== $value && ! preg_match('/[{}<>;]|var\(/i', $value));
    }

    /**
     * The colour layer of a background declaration, or ''. A shorthand such
     * as a reset's `background:0 0` names a position, not a paint.
     */
    private function backgroundColorLayer(DOMElement $panel, string $value): string
    {
        $resolved = $this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant($value), $panel);
        // A gradient is the paint itself; Core's overlay background takes it whole.
        if ( preg_match('/^(?:repeating-)?(?:linear|radial|conic)-gradient\(/i', trim($resolved)) ) {
            return $value;
        }
        $colors = array_values(array_filter(
            CssValueSplitter::splitTopLevelWhitespace(trim($resolved)),
            static fn (string $token): bool => null !== CssColor::parse($token)
        ));

        return 1 === count($colors) ? $colors[0] : '';
    }

    /** A collapsed-state colour value that can be restated away from the source stylesheet, or ''. */
    private function portableCollapsedPaint(DOMElement $panel, string $value): string
    {
        $value = $this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant($value), $panel);
        if ( '' === $value
            || preg_match('/[{}<>;]|var\(|url\(/i', $value)
            || in_array(strtolower($value), array( 'none', 'inherit', 'initial', 'unset', 'revert', 'revert-layer', 'currentcolor' ), true)
            || CssValueInspector::isTransparentColor($value)
        ) {
            return '';
        }

        return $value;
    }

    /** The viewport width (px) at and below which core/navigation shows its native overlay control. */
    private const CORE_OVERLAY_BREAKPOINT = 600;

    /**
     * The source's collapse boundary as a CSS length (`1300px`), or '' when
     * it is unknown or not wider than core's own 600px switch.
     *
     * At or below core's breakpoint the native behavior already matches the
     * source, so nothing is restated and the output is unchanged.
     */
    private function sourceCollapseBoundary(?float $boundary): string
    {
        if ( null === $boundary || $boundary <= self::CORE_OVERLAY_BREAKPOINT ) {
            return '';
        }

        return rtrim(rtrim(number_format($boundary, 3, '.', ''), '0'), '.') . 'px';
    }

    /**
     * The smallest width (`768px`) from which the source shows neither this
     * menu nor its toggle, or '' when it shows one of them at the reference
     * viewport or states no boundary.
     *
     * A mobile-only drawer (`md:hidden` toggle opening a panel that is closed
     * at rest) has no presence on wide screens, where a separate desktop menu
     * takes over. Core would lay the drawer's links out inline there, so the
     * host is hidden above the source boundary instead.
     */
    private function sourceAbsentAboveBoundary(DOMElement $navigation, DOMElement $toggle): string
    {
        if ( ! $this->navigationToggleSuppressor->isHiddenAtDefaultViewport($toggle)
            || ! $this->navigationToggleSuppressor->isHiddenAtDefaultViewport($navigation) ) {
            return '';
        }
        $boundary = $this->session->navigationProjectionState()->currentCollapseBreakpoint($navigation);
        if ( null === $boundary ) {
            return '';
        }

        return rtrim(rtrim(number_format($boundary + 1.0, 3, '.', ''), '0'), '.') . 'px';
    }

    /**
     * Between core's 600px switch and the source boundary, restate the state
     * core renders below 600px on this host: keep the host visible (the
     * author's `display:none` for the collapsed menu now lands on the block
     * that holds core's open button), show the open button core hides from
     * 600px up, and hide the closed menu container that core and the generic
     * list-navigation repair would otherwise lay out inline. The open overlay
     * (`is-menu-open`) is left to core, which styles it the same at every
     * width, and above the source boundary the generic rules apply as before.
     *
     * The closed-container rule carries one class more than the generic
     * `display:contents` repair it overrides, so it wins on specificity
     * whatever order the layers are emitted in.
     */
    private function sourceBoundaryOverlayCss(string $host, string $collapseBoundary, bool $forceFlex): string
    {
        return '@media(min-width:' . self::CORE_OVERLAY_BREAKPOINT . 'px) and (max-width:' . $collapseBoundary . '){'
            . $host . '{display:flex!important}'
            . ($forceFlex ? $host . '>.wp-block-navigation__responsive-container-open{display:flex!important}' : '')
            . $host . ' .wp-block-navigation__responsive-container:not(.is-menu-open){display:none!important}'
            . '}';
    }

    /**
     * Put the native navigation into the header row across the collapsed
     * range when its source collapse panel also holds content beside it, or
     * '' when nothing must be restated.
     *
     * A source disclosure panel that also holds content beside the menu (a
     * CTA, a search box) keeps its own wrapper in the projection, and with it
     * the author closed state (`display:none` until the source boundary) that
     * once hid the whole panel. A panel holding only the menu is absorbed into
     * the navigation block, whose toggle rules already neutralize that state
     * on the host itself; the wrapper case reaches neither of them, and the
     * closed state then hides Core's open button along with the menu, leaving
     * collapsed-viewport visitors without a way to open it.
     *
     * The native overlay replaces the panel's collapse behaviour, so across
     * the range where this occurrence's toggle shows, the wrapper's box is
     * dissolved: the host — carrying the dropped toggle's authored slot —
     * joins the header row in that toggle's place, the same slot replacement
     * a dropped burger gets, while the wrapper's other content keeps the
     * source closed state, hidden as it was while the source hid the whole
     * panel. Revealing the panel's own box instead would also reveal that
     * content in the header and stack the toggle on a second row behind it.
     *
     * A box around only the list can still stay a group of its own (a
     * geometry class keeps it). When it moves off-screen or turns transparent
     * where the toggle shows, it is dissolved the same way, at every width
     * the toggle shows.
     */
    private function collapsePanelVisibilityRule(string $host, DOMElement $navigation, bool $always = false): string
    {
        $chain = $this->navigationStyles->collapsedPanelChain($navigation);
        // The innermost wrapper that keeps rendered content beside the chain
        // is the one the projection keeps around the navigation block; outer
        // wrappers never parent it directly.
        $panel = null;
        for ( $i = count($chain) - 1; $i >= 0; --$i ) {
            // A landmark whose box stays apart from its list is kept as the
            // carrier group around the navigation block even when the list is
            // its only content, so its closed state hides Core's open button.
            if ( ( isset($chain[$i + 1]) && $this->collapsePanelKeepsHost($chain[$i], $chain[$i + 1]) )
                || $this->navigationToggleSuppressor->isNavigationCarrier($chain[$i]) ) {
                $panel = $chain[$i];
                break;
            }
        }
        // The occurrence's own parent is not on the chain unless the collapsed
        // cascade hid it out of flow; when the chain kept no wrapper above the
        // list, that parent is the panel projected around the navigation.
        $keepsHost = true;
        $boxes = 0;
        if ( null === $panel ) {
            $candidate = $navigation->parentNode;
            if ( $candidate instanceof DOMElement && $this->collapsePanelKeepsHost($candidate, $navigation) ) {
                $panel = $candidate;
            } else {
                // Core's open button renders inside the navigation, so a box
                // hiding the list where the toggle shows hides it too. That
                // box may sit further out, around wrappers that hold only the
                // menu.
                for ( $inner = $navigation; $candidate instanceof DOMElement && ! SourceDom::isDocumentVariantRoot($candidate)
                    && ! $this->collapsePanelKeepsHost($candidate, $inner); $inner = $candidate, $candidate = $candidate->parentNode ) {
                    ++$boxes;
                    if ( $this->navigationToggleSuppressor->hiddenAtCollapsedViewport($candidate) ) {
                        $panel = $candidate;
                        $keepsHost = false;
                        break;
                    }
                }
            }
        }
        if ( null === $panel || ( $keepsHost && ( $always || ! $this->hiddenAtCollapsedViewport($panel) ) ) ) {
            return '';
        }
        // The override is `!important`, so it must also outrank the panel's
        // own important author `display` rules (an ID-scoped document switch,
        // for one); an `:is()` arm of IDs that never matches adds the weight.
        [$ids] = $this->styleResolver->authorImportantDeclarationSpecificity($panel, array( 'display' ));
        $weight = 0 < $ids ? ':is(.wp-block-group,' . str_repeat('#blocks-engine-panel', $ids + 1) . ')' : '';
        $wrapper = '.wp-block-group' . $weight . ':has(> ' . $host . ')';
        if ( ! $keepsHost ) {
            // Only while each box still wraps the navigation alone: a box
            // merged into the navigation leaves no group of its own to unbox.
            $selectors = array( $wrapper . ':not(:has(> :not(' . $host . ')))' );
            for ( $depth = 1; $depth < $boxes; ++$depth ) {
                $selectors[] = '.wp-block-group' . $weight . ':has(> ' . str_repeat(':only-child>', $depth) . $host . ':only-child)';
            }

            return implode(',', $selectors) . '{display:contents!important}';
        }

        return $wrapper . '{display:contents!important}'
            . $wrapper . '>:not(' . $host . '){display:none!important}';
    }

    /** Whether the collapsed cascade hides the panel with `display:none` at the reference viewport. */
    private function hiddenAtCollapsedViewport(DOMElement $panel): bool
    {
        $display = CssValueInspector::withoutImportant(trim((string) ( $this->styleResolver->authorViewport->collapsed($panel, array( 'display' ))['display'] ?? '' )));
        $display = strtolower(trim($this->styleResolver->customProperties->resolveAtViewport($display, $panel, StyleResolver::MOBILE_REFERENCE_WIDTH)));

        return 'none' === $display;
    }

    /** Whether the panel keeps rendered content beside the navigation, so the projection keeps it as a wrapper instead of absorbing it into the navigation block. */
    private function collapsePanelKeepsHost(DOMElement $panel, DOMElement $navigation): bool
    {
        foreach ( $panel->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! $child->isSameNode($navigation) && ! ShellLandmarkPolicy::isDocumentResource($child) ) {
                return true;
            }
        }

        return false;
    }

    private function hasNavigationHeader(DOMElement $navigation): bool
    {
        for ( $node = $navigation->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'header' === strtolower($node->tagName) ) {
                return true;
            }
        }
        return false;
    }

    /** Restore a proven viewport side drawer, never an ordinary header dropdown. */
    private function nativeNavigationDrawerCss(string $host, DOMElement $navigation, DOMElement $toggle): string
    {
        $fixed = null;
        $panel = null;
        $width = '';
        foreach ($this->navigationStyles->collapsedPanelChain($navigation) as $candidatePanel) {
            $values = $this->portableCollapsedPlacement($candidatePanel, array('width'));
            if (preg_match('/^(?:[1-9][0-9]*(?:\.[0-9]+)?)(?:px|rem|em|vw)$/D', $values['width'] ?? '')) {
                $panel = $candidatePanel;
                $width = $values['width'];
                break;
            }
        }
        for ($node = $navigation, $depth = 0; $node instanceof DOMElement && $depth < 5; $node = $node->parentNode, ++$depth) {
            $values = $this->portableCollapsedPlacement($node, array('position', 'width', 'left', 'right'));
            $candidate = $values['width'] ?? '';
            if (null === $panel && preg_match('/^(?:[1-9][0-9]*(?:\.[0-9]+)?)(?:px|rem|em|vw)$/D', $candidate)) {
                $panel = $node;
                $width = $candidate;
            }
            if ('fixed' === ($values['position'] ?? '') && (isset($values['right']) || isset($values['left']))) {
                $fixed = $values;
                break;
            }
        }
        if (null === $fixed || null === $panel) return '';
        $edge = 'auto' !== ($fixed['right'] ?? 'auto') ? 'right' : 'left';
        if (!in_array($fixed[$edge] ?? '', array('0', '0px'), true)) return '';
        $background = '';
        foreach (array($panel, $node) as $paintSource) {
            if (!$paintSource instanceof DOMElement) continue;
            $paint = $this->styleResolver->authorViewport->collapsed($paintSource, array('background', 'background-color'));
            $background = $this->portableCollapsedPaint($paintSource, $paint['background-color'] ?? $paint['background'] ?? '');
            if ('' !== $background) break;
        }
        if ('' === $background) return '';
        // Checkbox drawers commonly pair their visible label with a second,
        // full-page label. Carry only its paint, not its hidden resting box.
        $backdrop = 'transparent';
        if ('label' === strtolower($toggle->tagName) && $toggle->parentNode instanceof DOMElement) {
            foreach ($toggle->parentNode->childNodes as $sibling) {
                if (!$sibling instanceof DOMElement || $sibling->isSameNode($toggle)
                    || 'label' !== strtolower($sibling->tagName) || $sibling->getAttribute('for') !== $toggle->getAttribute('for')) continue;
                $paint = $this->styleResolver->authorViewport->collapsed($sibling, array('background', 'background-color'));
                $value = $this->portableCollapsedPaint($sibling, $paint['background-color'] ?? $paint['background'] ?? '');
                if ('' !== $value) $backdrop = $value;
            }
        }
        $controlSize = $this->portableCollapsedPlacement($toggle, array('height'))['height'] ?? '0px';
        if (!preg_match('/^\d+(?:\.\d+)?(?:px|rem|em)$/D', $controlSize)) $controlSize = '0px';
        $open = $host . ' .wp-block-navigation__responsive-container.is-menu-open:not(.disable-default-overlay)';
        return $open . '{background:' . $backdrop . '!important;padding:0!important}'
            . $open . ' .wp-block-navigation__responsive-dialog{box-sizing:border-box!important;position:fixed!important;inset:0 auto 0 auto!important;' . $edge . ':0!important;width:' . $width . '!important;max-width:100vw!important;height:100dvh!important;margin:0!important;overflow:auto!important;background:' . $background . '!important}'
            . $open . ' .wp-block-navigation__responsive-container-content{padding-top:' . $controlSize . '!important;flex-direction:column!important;align-items:stretch!important}'
            . $open . ' .wp-block-navigation__container{display:flex!important;flex-direction:column!important;align-items:stretch!important;width:100%!important}'
            . $open . ' .wp-block-navigation__responsive-container-close{top:0!important;right:0!important}';
    }

    private function nativeNavigationBoundPanelCss(string $host, DOMElement $navigation): string
    {
        if ( ! $this->hasNavigationHeader($navigation) ) {
            return '';
        }
        $open = $host . ' .wp-block-navigation__responsive-container.is-menu-open';
        // The source header contains the disclosure panel. Core's modal adds
        // a viewport-sized sheet and a second padding box around that panel;
        // retain the header edge and let the projected list own its geometry.
        return $host . '{position:static!important}'
            . $open . '{position:absolute!important;inset:100% 0 auto!important;width:100%!important;height:auto!important;min-height:0!important;padding:0!important}'
            . $open . ' .wp-block-navigation__responsive-container-content{padding:0!important;align-items:stretch!important}'
            . $open . ' .wp-block-navigation__container{width:100%!important}'
            . $open . ' .wp-block-navigation__responsive-container-close{top:0!important}'
            . 'html.has-modal-open:has(' . $open . '){overflow:visible!important}';
    }

    private function nativeNavigationToggleDropdownCss(string $host, DOMElement $navigation): string
    {
        $panel = $navigation->parentNode instanceof DOMElement ? $navigation->parentNode : $navigation;
        $declarations = $this->styleResolver->resolvedPresentationDeclarations($panel);
        $background = '#fff';
        $maxHeight = CssValueInspector::withoutImportant(trim((string) ($declarations['max-height'] ?? '')));
        if ( '' === $maxHeight || 'none' === strtolower($maxHeight) || '0' === $maxHeight || '0px' === $maxHeight ) {
            $maxHeight = '200px';
        }
        $topOffset = $this->nativeNavigationToggleHeaderOffset($navigation);
        $open = $host . ' .wp-block-navigation__responsive-container.is-menu-open';
        return $open . '{box-sizing:border-box!important;position:fixed!important;inset:auto!important;top:' . $topOffset . '!important;left:0!important;right:0!important;width:100%!important;height:auto!important;min-height:60px!important;max-height:' . $maxHeight . '!important;background:' . $background . '!important;display:flex!important;justify-content:flex-start!important;align-items:center!important;overflow:visible!important;z-index:6!important;padding:0 20px!important;box-shadow:0 5px 10px 0 rgba(0,0,0,0.2)!important}'
            . 'body.admin-bar ' . $open . '{top:calc(' . $topOffset . ' + var(--wp-admin--admin-bar--height,32px))!important}'
            . $open . ' .wp-block-navigation__responsive-container-content{flex-direction:row!important;align-items:center!important;justify-content:flex-start!important;width:100%!important;height:60px!important;margin:0!important;padding:0!important}'
            // The source menu bar lays its items out inline, so the gap between
            // two labels is the collapsed whitespace text node the source had
            // between list items, advanced in the list's own font. Core's
            // navigation save() emits no whitespace between items, so a flex
            // bar loses that gap entirely. Keep the bar an inline formatting
            // context and restore the separator as generated content, which
            // lets the browser measure it in the same inherited font instead
            // of pinning a guessed pixel gap.
            // The bar's own line box has to span the bar, or vertical-align
            // centers each item against a short strut parked at the top.
            . $open . ' .wp-block-navigation__container{display:block!important;white-space:nowrap!important;width:auto!important;height:60px!important;line-height:60px!important;margin:0!important;padding:0!important;list-style:none!important}'
            . $this->nativeNavigationToggleItemCss($open, $navigation)
            . $open . ' .wp-block-navigation-item span::after{content:none!important}'
            . $open . ' .wp-block-navigation__responsive-container-close{display:flex!important;position:fixed!important;top:calc(0px - ' . $topOffset . ')!important;left:0!important;width:100px!important;height:60px!important;opacity:0!important;z-index:9!important;padding:0!important;margin:0!important;border:0!important;background:transparent!important;cursor:pointer!important}'
            . $open . ' .wp-block-navigation__responsive-container-close svg{display:none!important}'
            . 'html.has-modal-open:has(' . $open . '){overflow:visible!important}'
            . 'body:has(' . $open . '){overflow:visible!important}';
    }

    /**
     * Properties that place a positioned toggle: its positioning scheme, the
     * offsets it is placed by (physical and logical, shorthand and longhand),
     * the transform that typically centres it, its margins and its stacking.
     * Listed longhand after shorthand so a caller emitting them in the order
     * the cascade last declared them reproduces the author's result.
     */
    private const TOGGLE_PLACEMENT_PROPERTIES = array(
        'position',
        'inset',
        'inset-block',
        'inset-inline',
        'top',
        'right',
        'bottom',
        'left',
        'inset-block-start',
        'inset-block-end',
        'inset-inline-start',
        'inset-inline-end',
        'transform',
        'translate',
        'rotate',
        'scale',
        'transform-origin',
        'margin',
        'margin-block',
        'margin-inline',
        'margin-top',
        'margin-right',
        'margin-bottom',
        'margin-left',
        'margin-block-start',
        'margin-block-end',
        'margin-inline-start',
        'margin-inline-end',
        'z-index',
    );

    /** The offset properties among {@see self::TOGGLE_PLACEMENT_PROPERTIES}; an absolute toggle with none set keeps its static position, which the host cannot reproduce. */
    private const TOGGLE_OFFSET_PROPERTIES = array(
        'inset',
        'inset-block',
        'inset-inline',
        'top',
        'right',
        'bottom',
        'left',
        'inset-block-start',
        'inset-block-end',
        'inset-inline-start',
        'inset-inline-end',
    );

    /**
     * Properties that make an element the containing block of a positioned
     * (or fixed) descendant: `position` other than static, and the
     * transform-like properties that establish one for fixed boxes too.
     */
    private const CONTAINING_BLOCK_PROPERTIES = array(
        'position',
        'transform',
        'translate',
        'rotate',
        'scale',
        'perspective',
        'filter',
        'backdrop-filter',
        'will-change',
        'contain',
    );

    /**
     * The source toggle's placement at the collapsed viewport, to restate on
     * Core's open button, or an empty array when nothing should be carried.
     *
     * Core's open button renders inside the navigation host, which the host
     * rule pins `position:relative` and sizes to the button, so it sits in
     * the header's flow at the navigation's slot. A source toggle the author
     * placed absolutely — `.nav button{position:absolute;right:0;top:50%;
     * transform:translateY(-50%)}` under the breakpoint that shows it — is
     * pinned to the header's edge instead; its author rule no longer reaches
     * anything once the toggle is dropped, so the button lost the placement.
     *
     * The placement is read from the author cascade at the mobile reference
     * viewport, the state in which the toggle shows, and moved onto the open
     * button itself: a transform on the host would make it the containing
     * block of Core's fixed overlay, while on the button, a leaf, it moves
     * nothing else. The host turns `position:static` (see
     * {@see nativeNavigationToggleHostDeclarations()}) so the button's
     * offsets resolve against the same ancestor the source toggle's did.
     * That only holds when the toggle and the navigation share their nearest
     * containing-block ancestor; a toggle placed inside its own positioned
     * wrapper is left alone. An absolute toggle in a fixed drawer containing
     * the navigation (including the navigation itself) is promoted to fixed
     * viewport placement instead. The drawer need not be the converted list.
     * Otherwise, nothing is carried for a
     * toggle in normal flow or one hidden at that viewport. The values are
     * resolved at one viewport, so a toggle the source moves between its
     * breakpoints is placed where the narrowest one puts it.
     *
     * @return array<string, string>
     */
    private function nativeNavigationTogglePlacement(DOMElement $toggle, DOMElement $navigation): array
    {
        // The author analysis, not the resting cascade: transforms are kept
        // out of the source-style collections, and the toggle's transform is
        // the part that centres it.
        $portable = $this->portableCollapsedPlacement($toggle, array_merge(self::TOGGLE_PLACEMENT_PROPERTIES, array( 'display' )));
        if ( 'none' === strtolower((string) ( $portable['display'] ?? '' )) ) {
            return array();
        }
        unset($portable['display']);
        if ( ! in_array(strtolower((string) ( $portable['position'] ?? '' )), array( 'absolute', 'fixed' ), true) ) {
            return array();
        }
        if ( ! $this->hasPlacementOffset($portable) ) {
            return array();
        }
        $toggleContainingBlock = $this->collapsedContainingBlock($toggle);
        $navigationContainingBlock = $this->collapsedContainingBlock($navigation);
        if ( $toggleContainingBlock instanceof DOMElement && SourceDom::elementContains($toggleContainingBlock, $navigation) ) {
            $drawer = $this->portableCollapsedPlacement($toggleContainingBlock, self::CONTAINING_BLOCK_PROPERTIES);
            // An absolute control inside a viewport-fixed drawer is itself
            // viewport anchored. Promote only simple physical edge offsets:
            // percentages, logical insets and transformed drawers require a
            // different containing-block calculation and must not be guessed.
            if ( 'absolute' === ($portable['position'] ?? '') && 'fixed' === ($drawer['position'] ?? '') ) {
                unset($drawer['position']);
                foreach ( $drawer as $property => $value ) {
                    if ( $this->establishesContainingBlock($property, strtolower($value)) ) {
                        return array();
                    }
                }
                $edges = $this->portableCollapsedPlacement($toggleContainingBlock, self::TOGGLE_OFFSET_PROPERTIES);
                foreach ( array('top', 'right', 'bottom', 'left') as $edge ) {
                    $offset = $portable[$edge] ?? 'auto';
                    if ( 'auto' === $offset ) {
                        continue;
                    }
                    $anchor = $edges[$edge] ?? 'auto';
                    if ( ! preg_match('/^-?(?:\d+(?:\.\d+)?|\.\d+)(?:px)?$/', $offset)
                        || ! preg_match('/^-?(?:\d+(?:\.\d+)?|\.\d+)(?:px)?$/', $anchor) ) {
                        return array();
                    }
                    $portable[$edge] = ( (float) $offset + (float) $anchor ) . 'px';
                }
                if ( array_diff(array_keys(array_intersect_key($portable, array_flip(self::TOGGLE_OFFSET_PROPERTIES))), array('top', 'right', 'bottom', 'left')) ) {
                    return array();
                }
                $portable['position'] = 'fixed';
                $stacking = $this->portableCollapsedPlacement($toggleContainingBlock, array('z-index'));
                // The promoted control leaves the drawer's stacking context;
                // use that context's level, not the toggle's level within it.
                if ( isset($stacking['z-index']) ) {
                    $portable['z-index'] = $stacking['z-index'];
                }
                return $portable;
            }
        }
        // A navigation projected into the toggle's own slot renders there, not
        // in the panel that held it in the source.
        if ( true === $this->navigationToggleSuppressor->projectedNavigationTargetForControl($toggle)?->isSameNode($navigation) ) {
            return $portable;
        }
        if ( $toggleContainingBlock !== $navigationContainingBlock
            && ! ( $toggleContainingBlock instanceof DOMElement && $navigationContainingBlock instanceof DOMElement && $toggleContainingBlock->isSameNode($navigationContainingBlock) ) ) {
            return array();
        }

        return $portable;
    }

    /**
     * The trailing slot of a toggle that sits in a sibling wrapper of the
     * navigation, or null when the toggle shares the navigation's row.
     *
     * Core's open button renders inside the navigation host, so at collapsed
     * widths it takes the navigation's slot in the row. A source header laid
     * out as `brand | nav | actions{cart, toggle}`, whose nav leaves the flow
     * when collapsed, shows the toggle at the trailing edge, after the cart.
     * When the toggle closes that actions wrapper and the wrapper closes a
     * flex row that already keeps it at the trailing edge, the host is
     * ordered after the wrapper, spaced by the wrapper's gap, and the wrapper
     * keeps the trailing edge with an auto inline-start margin. Rows with
     * other shapes keep the navigation's slot.
     *
     * @return array{host: list<string>}|null
     */
    private function nativeNavigationToggleWrapperSlot(DOMElement $toggle, DOMElement $navigation): ?array
    {
        $wrapper = $toggle->parentNode;
        $row = $navigation->parentNode;
        if ( ! $wrapper instanceof DOMElement || ! $row instanceof DOMElement
            || $wrapper->isSameNode($row) || $wrapper->isSameNode($navigation) || ! $wrapper->parentNode instanceof DOMElement || ! $wrapper->parentNode->isSameNode($row)
            || ! $this->isLastElementChild($toggle) || ! $this->isLastElementChild($wrapper) ) {
            return null;
        }
        $layout = array_map('strtolower', $this->portableCollapsedPlacement($row, array('display', 'flex-direction', 'justify-content')));
        if ( ! in_array($layout['display'] ?? '', array('flex', 'inline-flex'), true)
            || ! in_array(CssValueInspector::declared($layout, 'flex-direction'), array('row', ''), true) ) {
            return null;
        }
        $wrapperBox = $this->portableCollapsedPlacement($wrapper, array('order', 'margin-left', 'margin-inline-start', 'gap', 'column-gap'));
        $trailing = in_array($layout['justify-content'] ?? '', array('space-between', 'flex-end', 'end', 'right'), true)
            || 'auto' === strtolower($wrapperBox['margin-left'] ?? $wrapperBox['margin-inline-start'] ?? '');
        $order = $wrapperBox['order'] ?? '0';
        if ( ! $trailing || ! preg_match('/^-?\d+$/', $order) ) {
            return null;
        }
        $host = array('order:' . ( (int) $order + 1 ) . '!important');
        $gap = $wrapperBox['column-gap'] ?? ( isset($wrapperBox['gap']) ? (string) array_slice(preg_split('/\s+/', $wrapperBox['gap']) ?: array(), -1)[0] : '' );
        if ( preg_match('/^(?:\d+(?:\.\d+)?|\.\d+)(?:px|r?em)$/', $gap) ) {
            $host[] = 'margin-inline-start:' . $gap . '!important';
        }

        return array( 'host' => $host );
    }

    private function isLastElementChild(DOMElement $element): bool
    {
        for ( $next = $element->nextSibling; null !== $next; $next = $next->nextSibling ) {
            if ( $next instanceof DOMElement ) {
                return false;
            }
        }
        return true;
    }

    /** @param list<string> $properties @return array<string, string> */
    private function portableCollapsedPlacement(DOMElement $element, array $properties): array
    {
        $portable = array();
        foreach ( $this->styleResolver->authorViewport->collapsed($element, $properties) as $property => $value ) {
            $value = $this->styleResolver->customProperties->resolve(CssValueInspector::withoutImportant(trim($value)), $element);
            if ( '' !== $value && ! preg_match('/[{}<>;]|var\(/i', $value) ) {
                $portable[$property] = $value;
            }
        }
        return $portable;
    }

    /**
     * A relatively positioned toggle's collapsed offsets. A percentage would
     * resolve against the host instead of the toggle's parent, so it is not
     * carried.
     *
     * @return array<string, string>
     */
    private function relativeTogglePlacement(DOMElement $toggle): array
    {
        $placement = $this->portableCollapsedPlacement($toggle, array_merge(array('position'), self::TOGGLE_OFFSET_PROPERTIES));
        return 'relative' === strtolower($placement['position'] ?? '') && $this->hasPlacementOffset($placement) && ! str_contains(implode(' ', $placement), '%')
            ? $placement : array();
    }

    /** @param array<string, string> $placement */
    private function hasPlacementOffset(array $placement): bool
    {
        foreach ( self::TOGGLE_OFFSET_PROPERTIES as $property ) {
            $value = strtolower($placement[$property] ?? '');
            if ( '' !== $value && 'auto' !== $value ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The nearest proper ancestor that, at the collapsed viewport, is the
     * containing block of a positioned descendant — positioned itself or
     * transformed — or null when only the initial containing block is.
     */
    private function collapsedContainingBlock(DOMElement $element): ?DOMElement
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( in_array(strtolower($node->tagName), array( 'body', 'html' ), true) ) {
                break;
            }
            $declared = $this->styleResolver->authorViewport->collapsed($node, self::CONTAINING_BLOCK_PROPERTIES);
            foreach ( $declared as $property => $value ) {
                if ( $this->establishesContainingBlock($property, strtolower(CssValueInspector::withoutImportant(trim($value)))) ) {
                    return $node;
                }
            }
        }

        return null;
    }

    /**
     * Undo the carried placement inside the block editor canvas.
     *
     * The editor gives every block wrapper `position:relative` for its own
     * chrome, so the group wrappers between the host and the source's
     * containing block become the open button's containing block there and
     * the placement lands against a zero-size box. The canvas keeps the
     * in-flow placement it had before the placement was carried; the front
     * end, where the wrappers are static as in the source, keeps the fix.
     *
     * @param array<string, string> $placement
     */
    private function nativeNavigationTogglePlacementEditorReset(string $host, array $placement): string
    {
        $initial = array(
            'position' => 'static',
            'transform' => 'none',
            'translate' => 'none',
            'rotate' => 'none',
            'scale' => 'none',
            'transform-origin' => 'initial',
            'z-index' => 'auto',
        );
        $reset = array();
        foreach ( array_keys($placement) as $property ) {
            if ( in_array($property, self::TOGGLE_OFFSET_PROPERTIES, true) ) {
                $reset['inset'] = 'inset:auto!important';
            } elseif ( str_starts_with($property, 'margin' ) ) {
                $reset['margin'] = 'margin:0!important';
            } else {
                $reset[$property] = $property . ':' . ( $initial[$property] ?? 'initial' ) . '!important';
            }
        }

        return ':root .editor-styles-wrapper ' . $host . '>.wp-block-navigation__responsive-container-open{' . implode(';', $reset) . '}';
    }

    /** Whether one declared value of a {@see self::CONTAINING_BLOCK_PROPERTIES} property makes its element a containing block. */
    private function establishesContainingBlock(string $property, string $value): bool
    {
        if ( '' === $value || in_array($value, array( 'initial', 'unset', 'revert', 'revert-layer' ), true) ) {
            return false;
        }
        switch ( $property ) {
            case 'position':
                return 'static' !== $value;
            case 'will-change':
                return 1 === preg_match('/\b(transform|perspective|filter|translate|rotate|scale)\b/', $value);
            case 'contain':
                return 1 === preg_match('/\b(layout|paint|strict|content)\b/', $value);
            default:
                return 'none' !== $value;
        }
    }

    /**
     * @param array<string, string> $sourceDeclarations
     * @return array<int, string>
     */
    private function nativeNavigationToggleHostDeclarations(bool $always, string $display, array $sourceDeclarations, bool $placesOpenButton = false): array
    {
        $host = array(
            'box-sizing:border-box!important',
            'padding:0!important',
            // When the open button carries the source toggle's absolute
            // placement, the host must not be its containing block: the
            // offsets have to resolve against the ancestor the toggle's did.
            $placesOpenButton ? 'position:static!important' : 'position:relative!important',
            'overflow:visible!important',
            // The source panel's closed state (faded, offset, inert) lands on
            // this host too. The host is the toggle's slot and Core's overlay
            // renders inside it, so that state would hide both the opener and
            // the opened menu.
            'inset:auto!important',
            'opacity:1!important',
            'visibility:visible!important',
            'pointer-events:auto!important',
            'clip-path:none!important',
        );
        if ( $always && 'table-cell' === $display ) {
            $host[] = 'display:table-cell!important';
            $host[] = 'vertical-align:middle!important';
            $width = CssValueInspector::withoutImportant(trim((string) ($sourceDeclarations['width'] ?? '')));
            if ( $this->nativeNavigationToggleDimensionIsUsable($width) ) {
                $host[] = 'width:' . $width . '!important';
            }

            return $host;
        }

        // The leaf opener owns the burger's visual box, not this host.
        $host[] = 'min-width:0!important';
        $host[] = 'min-height:0!important';
        if ( ! $always ) {
            // The source menu's collapsed-panel rules land on this host, which
            // at these widths is the toggle-sized box around Core's open
            // button, not the hidden source panel. None of the panel's box
            // paint belongs here: even a transparent opener otherwise shows
            // the panel background behind it. The open overlay owns panel
            // presentation; the leaf button owns the source control's paint.
            // Reset the shorthand so background images/gradients cannot leak
            // either. These repairs stay inside the source collapse range.
            $host[] = 'background:transparent!important';
            $host[] = 'border:0!important';
            $host[] = 'border-image:none!important';
            $host[] = 'box-shadow:none!important';
            $host[] = 'outline:0!important';
            // Nor does the panel's box size: an offcanvas width or a
            // full-height panel would stretch the toggle slot off its row.
            $host[] = 'width:auto!important';
            $host[] = 'height:auto!important';
            $host[] = 'max-width:none!important';
            $host[] = 'max-height:none!important';
        }

        return $host;
    }

    private function nativeNavigationToggleOpenControlCss(string $host): string
    {
        $open = $host . '>.wp-block-navigation__responsive-container-open';
        $whenOpen = $host . ':has(.wp-block-navigation__responsive-container.is-menu-open)>.wp-block-navigation__responsive-container-open';
        return $whenOpen . '{background:#fff!important}'
            . $whenOpen . '::after{color:#444!important}'
            . $open . ':hover{background:#fff!important}'
            . $open . ':hover::after{color:#444!important}';
    }

    private function nativeNavigationToggleItemCss(string $open, DOMElement $navigation): string
    {
        $anchor = null;
        foreach ( $navigation->getElementsByTagName('a') as $candidate ) {
            if ( $candidate instanceof DOMElement && '' !== trim($candidate->textContent ?? '') ) {
                $href = trim(SourceDom::attr($candidate, 'href'));
                if ( '' !== $href && ! str_starts_with($href, '#') ) {
                    $anchor = $candidate;
                    break;
                }
            }
        }
        $item = array(
            'font-size' => '14px',
            'font-weight' => '700',
            'text-transform' => 'uppercase',
            'letter-spacing' => '0.04em',
            'color' => '#444',
            'padding' => '0 10px',
            'line-height' => 'normal',
        );
        if ( $anchor instanceof DOMElement ) {
            $declarations = $this->styleResolver->resolvedPresentationDeclarations($anchor);
            foreach ( array( 'font-size', 'font-weight', 'text-transform', 'letter-spacing', 'color', 'line-height' ) as $property ) {
                $value = CssValueInspector::withoutImportant(trim((string) ($declarations[$property] ?? '')));
                if ( '' !== $value && ! preg_match('/[{}<>]/', $value) ) {
                    $item[$property] = $value;
                }
            }
            $parent = $anchor->parentNode instanceof DOMElement ? $anchor->parentNode : null;
            if ( $parent instanceof DOMElement ) {
                $parentResolved = $this->styleResolver->customProperties->resolve(
                    $this->styleResolver->specificityResolvedPresentationStyle($parent)
                );
                $padding = CssValueInspector::withoutImportant(trim((string) (SourceDeclarations::parse($parentResolved)['padding'] ?? '')));
                if ( $this->nativeNavigationTogglePaddingIsUsable($padding) ) {
                    $item['padding'] = $padding;
                }
            }
        }
        $content = array();
        $padding = $item['padding'];
        unset($item['padding']);
        foreach ( $item as $property => $value ) {
            $content[] = $property . ':' . $value . '!important';
        }

        $color = $item['color'] ?? '#444';
        $withoutColor = array();
        foreach ( $content as $declaration ) {
            if ( ! str_starts_with($declaration, 'color:') ) {
                $withoutColor[] = $declaration;
            }
        }

        return $open . ' .wp-block-navigation-item,'
            . $open . ' .wp-block-navigation-item.wp-block-navigation-link{display:inline-block!important;vertical-align:middle!important;height:auto!important;line-height:normal!important;padding:' . $padding . '!important;margin:0!important;list-style:none!important;box-sizing:border-box!important}'
            . $open . ' .wp-block-navigation-item::after{content:" "!important;white-space:pre!important;display:inline!important}'
            . $open . ' .wp-block-navigation-item:last-child::after{content:none!important}'
            . $open . ' .wp-block-navigation-item__content{display:inline!important;white-space:nowrap!important;padding:0!important;' . implode(';', $withoutColor) . '}'
            . $open . ' .wp-block-navigation-item:not(.blocks-engine-current-navigation-item):not(.current-menu-item) .wp-block-navigation-item__content{color:' . $color . '!important}';
    }

    private function nativeNavigationToggleHeaderOffset(DOMElement $navigation): string
    {
        $toggle = $this->session->navigationProjectionState()->currentToggle($navigation)?->opener;
        if ( ! $toggle instanceof DOMElement ) {
            return '60px';
        }
        $bar = $this->absolutelyPinnedHeaderBar($toggle);
        $target = $bar instanceof DOMElement ? $bar : $toggle;
        $resolved = $this->styleResolver->customProperties->resolve(
            $this->styleResolver->specificityResolvedPresentationStyle($target)
        );
        $height = CssValueInspector::withoutImportant(trim((string) (SourceDeclarations::parse($resolved)['height'] ?? '')));
        if ( 1 === preg_match('/^\d+(?:\.\d+)?px$/', $height) ) {
            return $height;
        }
        if ( $bar instanceof DOMElement && $bar->parentNode instanceof DOMElement ) {
            $parentResolved = $this->styleResolver->customProperties->resolve(
                $this->styleResolver->specificityResolvedPresentationStyle($bar->parentNode)
            );
            $parentHeight = CssValueInspector::withoutImportant(trim((string) (SourceDeclarations::parse($parentResolved)['height'] ?? '')));
            if ( 1 === preg_match('/^\d+(?:\.\d+)?px$/', $parentHeight) ) {
                return $parentHeight;
            }
        }

        return '60px';
    }

    private function absolutelyPinnedHeaderBar(DOMElement $toggle): ?DOMElement
    {
        $node = $toggle->parentNode;
        while ( $node instanceof DOMElement ) {
            $declarations = $this->styleResolver->resolvedPresentationDeclarations($node);
            if ( array() === $declarations ) {
                $declarations = $this->styleResolver->structuralPresentationDeclarations($node);
            }
            $position = strtolower(CssValueInspector::withoutImportant(trim((string) ($declarations['position'] ?? ''))));
            $top = strtolower(CssValueInspector::withoutImportant(trim((string) ($declarations['top'] ?? ''))));
            if ( in_array($position, array( 'absolute', 'fixed' ), true) && in_array($top, array( '', 'auto', '0', '0px' ), true) ) {
                return $node;
            }
            $node = $node->parentNode;
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function nativeNavigationToggleGeneratedContent(DOMElement $toggle): array
    {
        $targets = array($toggle);
        foreach ( $toggle->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $targets[] = $child;
            }
        }
        foreach ( $this->session->sourceStyleResolutionState()->pseudoElementRules() as $rule ) {
            if ( 'after' !== ($rule['pseudo'] ?? '') && ':after' !== ($rule['pseudo'] ?? '') ) {
                continue;
            }
            $selector = (string) ($rule['selector'] ?? '');
            $matched = false;
            foreach ( $targets as $target ) {
                if ( $this->session->sourceStyleResolutionState()->matches($target, $selector) ) {
                    $matched = true;
                    break;
                }
            }
            if ( ! $matched ) {
                foreach ( SourceDom::tokens(SourceDom::attr($toggle, 'class')) as $className ) {
                    if ( '' !== $className && 1 === preg_match('/\.' . preg_quote($className, '/') . '(?:$|[.\s\[:#>+~])/', $selector) ) {
                        $matched = true;
                        break;
                    }
                }
            }
            if ( ! $matched ) {
                continue;
            }
            $picked = array();
            foreach ( array( 'content', 'color', 'font-family', 'font-size', 'font-weight', 'letter-spacing', 'line-height', 'display', 'text-align' ) as $property ) {
                $value = trim((string) (($rule['declarations'][$property] ?? '')));
                if ( '' === $value || preg_match('/[{}<>]/', $value) ) {
                    continue;
                }
                $picked[$property] = CssValueInspector::withoutImportant($value);
            }
            if ( isset($picked['content']) && ! in_array(strtolower($picked['content']), array( 'none', 'normal', '""', "''" ), true) ) {
                $picked['content'] = $this->nativeNavigationToggleContentValue($picked['content']);
                return $picked;
            }
        }

        return array();
    }

    private function nativeNavigationToggleContentValue(string $value): string
    {
        $trimmed = trim($value);
        $unquoted = ltrim(trim($trimmed, "\"'"), '\\');
        if ( 1 === preg_match('/^[A-Za-z][A-Za-z0-9 -]*$/', $unquoted) ) {
            return '"' . $unquoted . '"';
        }

        return $trimmed;
    }

    private function nativeNavigationTogglePaddingIsUsable(string $value): bool
    {
        if ( '' === $value || preg_match('/[{}<>]/', $value) ) {
            return false;
        }

        return 1 !== preg_match('/^0(?:px|em|rem)?(?:\s+0(?:px|em|rem)?){0,3}$/', strtolower(trim($value)));
    }

    private function nativeNavigationToggleHasIntrinsicBox(DOMElement $toggle): bool
    {
        foreach ( $toggle->getElementsByTagName('*') as $child ) {
            $declarations = $this->nativeNavigationToggleChildBox($child);
            $fontSize = null;
            $lengths = array();
            foreach ( array( 'width', 'height' ) as $property ) {
                $value = CssValueInspector::withoutImportant(trim((string) ($declarations[$property] ?? '')));
                $value = $this->styleResolver->customProperties->resolveAtViewport($value, $child, StyleResolver::MOBILE_REFERENCE_WIDTH);
                if ( 1 === preg_match('/^(\d+(?:\.\d+)?|\.\d+)(em|rem)$/i', $value, $matches) ) {
                    $fontSize ??= $this->nativeNavigationToggleFontSize($child);
                    $value = rtrim(rtrim(sprintf('%.3F', (float) $matches[1] * ( 'rem' === strtolower($matches[2]) ? 16.0 : $fontSize )), '0'), '.') . 'px';
                }
                $lengths[] = $value;
            }
            if ( $this->nativeNavigationToggleDimensionIsUsable($lengths[0]) && $this->nativeNavigationToggleDimensionIsUsable($lengths[1]) ) {
                return true;
            }
        }

        return false;
    }

    /** Computed font size in px: the nearest declared size, em against its parent, rem against 16px. */
    private function nativeNavigationToggleFontSize(DOMElement $element, int $depth = 0): float
    {
        if ( $depth > 32 ) {
            return 16.0;
        }
        $value = strtolower(CssValueInspector::withoutImportant(trim((string) ($this->styleResolver->authorViewport->collapsed($element, array( 'font-size' ))['font-size'] ?? $this->styleResolver->resolvedPresentationDeclarations($element)['font-size'] ?? ''))));
        $parent = $element->parentNode instanceof DOMElement ? $element->parentNode : null;
        if ( 1 === preg_match('/^(\d+(?:\.\d+)?|\.\d+)(px|rem|em|%)$/', $value, $matches) ) {
            $number = (float) $matches[1];
            switch ( $matches[2] ) {
                case 'px':
                    return $number;
                case 'rem':
                    return $number * 16.0;
                case 'em':
                    return $number * ( $parent ? $this->nativeNavigationToggleFontSize($parent, $depth + 1) : 16.0 );
                default:
                    return $number / 100 * ( $parent ? $this->nativeNavigationToggleFontSize($parent, $depth + 1) : 16.0 );
            }
        }

        return $parent ? $this->nativeNavigationToggleFontSize($parent, $depth + 1) : 16.0;
    }

    /** Resolve icon tokens where they are declared, before moving the box to Core's opener. */
    private function nativeNavigationToggleChildBox(DOMElement $child): array
    {
        $box = $this->styleResolver->cascade->collapsedViewportDeclarations($child, array('width', 'height'));
        foreach ($box as $property => $value) {
            $box[$property] = $this->styleResolver->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($value), $child, StyleResolver::MOBILE_REFERENCE_WIDTH);
        }
        return $box;
    }

    private function nativeNavigationToggleDimensionIsUsable(string $value): bool
    {
        // Authored CSS math remains a length even when its viewport-dependent
        // value cannot be reduced to pixels here. Do not replace that box with
        // an accessibility floor: it changes the height of the entire header.
        if (1 === preg_match('/^(?:calc|min|max|clamp)\(/i', $value) && !preg_match('/[{}<>;]/', $value)) {
            return true;
        }
        if ( 1 !== preg_match('/^(\d+(?:\.\d+)?)px$/', $value, $matches) ) {
            return false;
        }

        return (float) $matches[1] >= 24;
    }
}
