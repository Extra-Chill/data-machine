<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedMenuDialogFold;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleSuppressor;
use DOMElement;

/** Derives the navigation facts cached once per source root by the session. @internal */
final class NavigationModelBuilder
{
    public function buildModel(DOMElement $root, NavigationPatternContext $context, NavigationDiscovery $discovery): NavigationModel
    {
        $state = $context->session()->navigationProjectionState();
        $evidence = $context->toggleSuppressor();
        [ $recognition, $mirrorRecognition ] = $evidence?->associatedToggles($root) ?? array(null, null);
        $toggle = $recognition?->opener;
        $mirrorToggle = $mirrorRecognition?->opener;
        $modes = array();
        $mirrorSlots = array();
        $panel = null;
        $boxes = $this->controlledPanelBoxes($root, $toggle);
        $mirrorBoxes = $toggle === $mirrorToggle ? $boxes : $this->controlledPanelBoxes($root, $mirrorToggle);
        if ( $evidence instanceof NavigationToggleSuppressor ) {
            $controls = $state->controlsForRoot($root);
            foreach ( $controls as $path => $control ) {
                if ( $state->isMirrorControl($control) ) {
                    $mirrorSlots[$path] = array(
                        'panel' => $state->mirrorPanel($control),
                        'breakpoint' => $evidence->collapseBoundary($root, $control),
                    );
                }
            }
            foreach ( array($toggle, $mirrorToggle) as $control ) {
                if ( null !== $control ) {
                    $controls[$control->getNodePath()] = $control;
                }
            }
            foreach ( $controls as $path => $control ) {
                $modes[$path] = $this->projectedOverlayMode($control, $context, $evidence);
            }
            $panel = $state->foldForRow($root)?->dialog ?? $state->projectedPanelForRoot($root) ?? ($boxes[0] ?? null);
        }
        // The inline location follows the first mirror slot in source order.
        $mirrorBreakpoint = array() === $mirrorSlots ? null : ($mirrorSlots[array_key_first($mirrorSlots)]['breakpoint'] ?? null);
        $expanded = null === $mirrorBreakpoint ? $evidence?->expandedMobileNavigation($root) : null;
        $mirrorExpanded = array() === $mirrorSlots ? $expanded : $evidence?->expandedMobileNavigation($root, true);
        $equivalent = $evidence?->hasEquivalentSourceNavigationVariant($root) ?? false;
        $rows = in_array(strtolower($root->tagName), array('ul', 'ol'), true) ? array($root) : array();
        $items = array();
        foreach ( $root->getElementsByTagName('*') as $child ) {
            $tag = strtolower($child->tagName);
            if ( 'ul' === $tag || 'ol' === $tag ) {
                $rows[] = $child;
            } elseif ( 'a' === $tag && SourceDom::navigatesToDestination($child) ) {
                $items[] = $child;
            }
        }
        $overlayMode = $this->resolveOverlayMode($root, $toggle, null !== $mirrorBreakpoint || null !== $expanded, $equivalent, $context);
        $mirrorOverlayMode = array() === $mirrorSlots
            ? $overlayMode
            : $this->resolveOverlayMode($root, $mirrorToggle, null !== $mirrorExpanded, $equivalent, $context);
        return new NavigationModel(
            $root,
            $discovery->navigationListSource($root),
            array() === $rows ? array($root) : $rows,
            $items,
            $recognition,
            $mirrorRecognition,
            $panel,
            $mirrorSlots,
            $boxes,
            $mirrorBoxes,
            $overlayMode,
            $mirrorOverlayMode,
            $modes,
            null === $toggle ? null : $evidence?->collapseBoundary($root, $toggle),
            null === $mirrorToggle ? null : $evidence?->collapseBoundary($root, $mirrorToggle),
            $mirrorBreakpoint,
            $equivalent,
            $this->isInsideCapturedDisclosurePanel($root) || $discovery->isMenuPanelContent($root) || $this->isInsideCapturedDialog($root),
            $expanded,
            $mirrorExpanded
        );
    }

    /** @return 'never'|'mobile' */
    private function resolveOverlayMode(DOMElement $element, ?DOMElement $toggle, bool $staysInline, bool $equivalent, NavigationPatternContext $context): string
    {
        if ( $staysInline ) {
            return 'never';
        }
        $overlay = $equivalent || null !== $toggle ? 'mobile' : 'never';

        // A script that addresses both the menu and its toggle keeps that
        // toggle and opens the menu itself. Core's overlay would add a second
        // toggle and hide the links where the script never looks.
        $runtime = $context->runtimeIslands();
        if ( 'mobile' === $overlay && ($runtime?->isRuntimeDomTarget($element) ?? false)
            && null !== $toggle && $runtime->isRuntimeDomTarget($toggle) ) {
            return 'never';
        }
        return $overlay;
    }

    /**
     * Overlay mode for a projected control. A hash-anchor hamburger whose
     * associated menu is hidden at the default viewport stays `always`. When
     * the default stylesheet hides that hamburger and leaves an equivalent
     * inline list visible, Core's mobile overlay keeps the desktop links.
     *
     * @return 'mobile'|'always'
     */
    private function projectedOverlayMode(DOMElement $control, NavigationPatternContext $context, NavigationToggleSuppressor $evidence): string
    {
        // The toggle's row already decides where this copy shows.
        if ( $context->session()->navigationProjectionState()->isMirrorControl($control) ) {
            return 'always';
        }
        // The hamburger of an absorbed menu dialog is hidden at the wide
        // reference viewport, so the navigation that takes it over shows its
        // own button only on narrow screens.
        if ( $context->session()->navigationProjectionState()->foldForTrigger($control) instanceof CapturedMenuDialogFold ) {
            return 'mobile';
        }
        // A captured dialog trigger the source shows at the reference viewport
        // opens its menu at every width. One the source hides there (a
        // mobile-only hamburger beside a desktop menu) falls through to the
        // responsive checks below.
        if ( $control->hasAttribute(CaptureEvidence::DIALOG_TRIGGER) && ! $evidence->isHiddenAtDefaultViewport($control) ) {
            return 'always';
        }
        if ( ! NavigationDiscovery::ownsCapturedSubmenuTrigger($control)
            && 'dialog' === strtolower(trim(SourceDom::attr($control, 'aria-haspopup')))
            && ! $evidence->isHiddenAtDefaultViewport($control)
            && ! $evidence->hasDefaultViewportVisibleNavigationTwin($control)
        ) {
            return 'always';
        }
        // The enclosing document branch already owns its viewport visibility.
        // A control visible throughout that branch must keep its opener above
        // Core's fixed mobile breakpoint as well.
        if ( null !== SourceDom::documentVariantRoot($control) && ! $evidence->isHiddenAtDefaultViewport($control) ) {
            return 'always';
        }
        if ( ! $evidence->isHashAnchorMenuProjection($control) ) {
            return 'mobile';
        }

        return $evidence->isHiddenAtDefaultViewport($control) && $evidence->hasDefaultViewportVisibleNavigationTwin($control)
            ? 'mobile'
            : 'always';
    }

    /**
     * The panel boxes a toggle's controlled target draws around a navigation
     * the control projects: the target itself and each wrapper down to (not
     * including) the navigation, outer first. Core's overlay replaces that
     * whole surface, so its paint belongs to the overlay.
     *
     * @return list<DOMElement>
     */
    private function controlledPanelBoxes(DOMElement $navigation, ?DOMElement $toggle): array
    {
        if ( ! $toggle instanceof DOMElement ) {
            return array();
        }
        foreach ( SourceDom::tokens(SourceDom::attr($toggle, 'aria-controls')) as $controlledId ) {
            $panel = '' === trim($controlledId) ? null : NavigationToggleRecognizer::elementWithId($toggle, ltrim(trim($controlledId), '#'));
            if ( ! $panel instanceof DOMElement || $panel->isSameNode($navigation) || ! SourceDom::elementContains($panel, $navigation) ) {
                continue;
            }
            $boxes = array();
            for ( $node = $navigation->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
                array_unshift($boxes, $node);
                if ( $node->isSameNode($panel) ) {
                    return $boxes;
                }
            }
        }

        return array();
    }

    /**
     * A projected native dialog (an adopted popover drawer, say) is already the
     * open/close mechanism for everything it holds. Links inside it are its open
     * content, so they never collapse behind a second, Core overlay hamburger.
     */
    private function isInsideCapturedDialog(DOMElement $element): bool
    {
        for ( $ancestor = $element; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( 'true' === $ancestor->getAttribute('data-blocks-engine-captured-dialog') ) {
                return true;
            }
        }

        return false;
    }

    /** A native disclosure already supplies the only mobile open/close control. */
    private function isInsideCapturedDisclosurePanel(DOMElement $element): bool
    {
        $hasDialogPanel = false;
        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            $classes = ' ' . trim(SourceDom::attr($ancestor, 'class')) . ' ';
            if ( str_contains($classes, ' ' . CaptureEvidence::DIALOG_CLASS . ' ') ) {
                $hasDialogPanel = true;
                continue;
            }
            if ( $hasDialogPanel && 'details' === strtolower($ancestor->tagName) && str_contains($classes, ' ' . CaptureEvidence::DISCLOSURE_CLASS . ' ') ) {
                return true;
            }
        }

        return false;
    }
}
