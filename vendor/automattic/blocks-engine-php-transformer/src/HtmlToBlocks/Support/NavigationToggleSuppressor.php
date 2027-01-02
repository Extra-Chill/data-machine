<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationDiscovery;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeDomTargets;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NavigationOpenerPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DeclaredPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\DeviceDocumentCopies;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMDocument;
use DOMElement;
use DOMNode;
use SplObjectStorage;

/**
 * Decides which source menu toggles and overlay menus are superseded by the
 * emitted core/navigation, and which source nodes the projection suppresses.
 *
 * Every dependency it needs from the compilation is declared on
 * {@see NavigationToggleSuppressionContext}, so it can be exercised without
 * constructing a transformer.
 *
 * Projection state lives on the per-transform session rather than on this
 * collaborator, so it resets with every transform.
 */
final class NavigationToggleSuppressor
{
    /**
     * NavigationPattern outcome per source element. Toggle ownership asks the
     * same question of every element in a candidate scope, for every toggle,
     * every ancestor scope and every navigation, so an unmemoized deep document
     * re-runs the full recognizer (and its cascade matching) hundreds of times
     * per element. Keyed by element identity — the storage holds each wrapper,
     * so identity stays stable while node paths may shift — and cleared
     * whenever source markup mutates after selector analysis.
     *
     * The stored value is the recognized outcome: `navigation` when the
     * element itself becomes core/navigation, `carrier` when the element is a
     * landmark the recognizer keeps as a wrapper around the one core/navigation
     * that owns its list, and `` otherwise.
     *
     * @var SplObjectStorage<DOMElement, string>
     */
    private SplObjectStorage $coreNavigationRecognitions;

    /** @var SplObjectStorage<DOMElement, DOMElement|null> Control-independent hidden-target recognition. */
    private SplObjectStorage $hiddenNavigationTargets;

    /** @var SplObjectStorage<DOMElement, DOMElement|null> Equivalent variants, including misses. */
    private SplObjectStorage $equivalentNavigationVariants;

    /** @var SplObjectStorage<DOMElement, bool> Mobile signal per candidate. */
    private SplObjectStorage $mobileNavigationSignals;

    /** @var SplObjectStorage<DOMElement, bool> Visibility evidence per candidate. */
    private SplObjectStorage $menuVisibilityEvidence;

    /** Cache-miss counters for deterministic work-bound checks. */
    public int $navigationVariantEvaluations = 0;
    public int $mobileNavigationSignalEvaluations = 0;
    public int $menuVisibilityEvidenceEvaluations = 0;

    /** Recognizer executions behind {@see self::convertsToCoreNavigation()}. */
    public int $coreNavigationRecognitionExecutions = 0;

    /** Containment checks behind {@see self::isUniqueNavigationInScope()}. */
    public int $navigationScopeContainmentChecks = 0;

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession $session,
        private readonly NavigationToggleSuppressionContext $context,
        private readonly StyleResolver $styleResolver,
        private readonly NavigationToggleRecognizer $toggleRecognizer
    ) {
        $this->forgetCoreNavigationRecognitions();
    }

    /** Source markup changed after selector analysis, so memoized recognitions are stale. */
    public function forgetCoreNavigationRecognitions(): void
    {
        $this->session->navigationProjectionState()->forgetModels();
        $this->collapseBoundaries = new SplObjectStorage();
        $this->toggleCandidates = new SplObjectStorage();
        $this->navigationToggles = new SplObjectStorage();
        $this->coreNavigationRecognitions = new SplObjectStorage();
        $this->hiddenNavigationTargets = new SplObjectStorage();
        $this->equivalentNavigationVariants = new SplObjectStorage();
        $this->mobileNavigationSignals = new SplObjectStorage();
        $this->menuVisibilityEvidence = new SplObjectStorage();
    }
    /**
     * Bind a hidden dialog/menu to its source hamburger before recursive
     * conversion. The responsive core/navigation must occupy the control's
     * layout slot, not the hidden overlay's document position.
     */
    public function collectProjectedNavigationRelationships(DOMElement $root): void
    {
        // A captured menu dialog that repeats a dropdown row belongs to that
        // row's navigation. Record it first so the hamburger and the panel are
        // never offered to the projections below.
        foreach ( CapturedMenuDialogFold::detect($root) as $fold ) {
            $this->session->navigationProjectionState()->foldMenuDialog($fold);
        }

        $elementsById = array();
        foreach ( $root->getElementsByTagName('*') as $element ) {
            if ( $element instanceof DOMElement && '' !== trim(SourceDom::attr($element, 'id')) ) {
                $elementsById[trim(SourceDom::attr($element, 'id'))] = $element;
            }
        }

        $this->replaceCapturedMenuPanels($root, $elementsById);

        $previous = $this->toggleRecognizer->labelsByFor;
        try {
            $this->collectProjectedNavigationRelationshipsFrom($root, $elementsById);
        } finally {
            $this->toggleRecognizer->labelsByFor = $previous;
            // Relationships and mirror ownership have now settled. Reads
            // made while collecting them must not survive into conversion.
            $this->session->navigationProjectionState()->forgetModels();
            $this->navigationToggles = new SplObjectStorage();
        }
    }

    /**
     * An icon-only menu toggle shown at every width, whose captured panel
     * holds nothing but links, is core/navigation with an always-on overlay.
     * The panel's scrim, painted sheet and close button come with that
     * overlay, so the source dialog has nothing left to add. A control named
     * for another purpose (sharing, an account) keeps its own dropdown.
     *
     * @param array<string, DOMElement> $elementsById
     */
    private function replaceCapturedMenuPanels(DOMElement $root, array $elementsById): void
    {
        $state = $this->session->navigationProjectionState();
        foreach ( iterator_to_array($root->getElementsByTagName('*')) as $control ) {
            if ( ! $control instanceof DOMElement
                || 'menu' !== strtolower(trim(SourceDom::attr($control, 'aria-haspopup')))
                || ! $control->hasAttribute(CaptureEvidence::DIALOG_TRIGGER)
                || '' !== trim($control->textContent ?? '')
                || $state->hasTargetForControl($control) || $state->isSuppressed($control)
                || NavigationDiscovery::ownsCapturedSubmenuTrigger($control)
                || $this->isHiddenAtDefaultViewport($control) ) {
                continue;
            }
            $panel = $elementsById[trim(SourceDom::attr($control, 'aria-controls'))] ?? null;
            if ( ! $panel instanceof DOMElement || $state->isSuppressed($panel)
                || $panel->hasAttribute(CaptureEvidence::EXISTING_PANEL) || $panel->hasAttribute('data-blocks-engine-resting')
                || ! ( 'true' === SourceDom::attr($panel, 'data-blocks-engine-captured-menu') || $panel->hasAttribute(CaptureEvidence::DIALOG_PANEL) )
                || 1 < count(SourceDom::tokens(SourceDom::attr($panel, 'data-blocks-engine-triggers')))
                || 2 > $panel->getElementsByTagName('a')->length
                || ! NavigationDiscovery::holdsOnlyMenuLinks($panel) ) {
                continue;
            }

            $state->replaceMenuPanel($panel);
            // Earlier reads saw the panel's chrome as content.
            foreach ( SourceDom::subtreeElements($panel) as $element ) {
                $this->coreNavigationRecognitions->offsetUnset($element);
            }
            // The control is recognized against the panel it now opens.
            $opensMenu = null !== $this->toggleRecognizer->recognize($control)?->opener;
            foreach ( $opensMenu ? $panel->childNodes : array() as $content ) {
                if ( $content instanceof DOMElement && $this->convertsToCoreNavigation($content) ) {
                    $this->recordProjectedNavigationRelationship($control, $panel, $content);
                    break;
                }
            }
            if ( ! $state->hasTargetForControl($control) ) {
                $state->replaceMenuPanel($panel, false);
                foreach ( SourceDom::subtreeElements($panel) as $element ) {
                    $this->coreNavigationRecognitions->offsetUnset($element);
                }
            }
        }
    }

    /** @param array<string, DOMElement> $elementsById */
    private function collectProjectedNavigationRelationshipsFrom(DOMElement $root, array $elementsById): void
    {
        // Most elements are rejected as toggles by reads alone, so they share
        // one label index; a recognised toggle's projection may edit the DOM,
        // so the index starts over after each (#6752).
        $this->toggleRecognizer->labelsByFor = new \WeakMap();
        foreach ( $root->getElementsByTagName('*') as $control ) {
            if ( ! $control instanceof DOMElement || $this->isCapturedDialogControl($control) || $this->isInsideNativeDisclosurePanel($control) ) {
                continue;
            }
            if ( $this->session->navigationProjectionState()->hasTargetForControl($control)
                || null === $this->toggleRecognizer->recognize($control)?->opener ) {
                continue;
            }
            $this->toggleRecognizer->labelsByFor = new \WeakMap();

            $ownedPanels = array();
            foreach ( SourceDom::tokens(SourceDom::attr($control, 'aria-controls')) as $controlledId ) {
                $target = $elementsById[ltrim($controlledId, '#')] ?? null;
                if ( ! $target instanceof DOMElement || $this->isInsideOwnDisclosurePanel($control, $target) ) {
                    continue;
                }
                $ownedPanels[] = $target;
                $navigation = $target instanceof DOMElement ? $this->hiddenNavigationInControlledTarget($target) : null;
                if ( ! $target instanceof DOMElement || ! $navigation instanceof DOMElement ) {
                    continue;
                }
                $this->recordProjectedNavigationRelationship($control, $target, $navigation);
                break;
            }

            if ( $this->session->navigationProjectionState()->hasTargetForControl($control) ) {
                continue;
            }
            if ( SourceDom::isBoundCapturedDialogTrigger($control) ) {
                $this->mirrorCapturedMenuCopy($control, $root);
                continue;
            }

            // An inferred panel belongs to the opener that can actually show
            // in the collapsed layout, not a hidden desktop-header copy.
            if ( ! $control->hasAttribute(CaptureEvidence::DIALOG_TRIGGER)
                && ! ($this->toggleRecognizer->recognize($control)?->hashAnchor ?? false)
                && $this->hiddenAtCollapsedViewport($control, true) ) {
                continue;
            }
            $relationship = $this->implicitHiddenNavigationRelationship($control);
            // Explicit ownership outranks proximity. A control wired to a
            // panel present in this document opens that panel, even one that
            // is no hidden navigation (an in-place dropdown left to its own
            // runtime). Only a menu related to that panel may be inferred;
            // any other nearby hidden menu belongs to another opener.
            if ( null !== $relationship && array() !== $ownedPanels
                && ! $this->relatesToOwnedPanel($relationship, $ownedPanels) ) {
                $relationship = null;
            }
            if ( null !== $relationship ) {
                $isDialogProjection = $this->hasDialogPopupSemantics($control) || $this->isSemanticDialog($relationship['target']);
                // A visible in-flow menu with the same destinations already owns
                // the overlay. Projecting a non-dialog collapsed copy onto a
                // CSS glyph toggle would emit a second navigation in the toggle's
                // slot. Out-of-flow panels cannot host an in-row opener, so
                // they, dialogs and hash-anchor overlays still occupy the control.
                if ( ! $isDialogProjection
                    && ! ($this->toggleRecognizer->recognize($control)?->hashAnchor ?? false)
                    && ! $this->isOutOfFlowNavigationPanel($relationship['target'])
                    && $this->hasEquivalentSourceNavigationVariant($relationship['navigation']) ) {
                    continue;
                }
                if ( $this->hasDialogPopupSemantics($control) ) {
                    $this->session->navigationProjectionState()->markImplicitDialogControl($control);
                }
                $this->recordProjectedNavigationRelationship($control, $relationship['target'], $relationship['navigation']);
                continue;
            }

            // The capture opens a shared header's drawer on only some pages.
            $swapped = $this->visibilitySwappedNavigation($control);
            if ( $swapped instanceof DOMElement ) {
                $this->session->navigationProjectionState()->projectMirror($control, $swapped);
            }
        }
    }

    /**
     * @param array{target: DOMElement, navigation: DOMElement} $relationship
     * @param list<DOMElement> $ownedPanels
     */
    private function relatesToOwnedPanel(array $relationship, array $ownedPanels): bool
    {
        foreach ( $ownedPanels as $panel ) {
            foreach ( array($relationship['target'], $relationship['navigation']) as $inferred ) {
                if ( SourceDom::elementContains($panel, $inferred) || SourceDom::elementContains($inferred, $panel) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The links a separate toggle swaps with by width: a builder's phone row
     * holds the toggle and hides on wide screens, while its desktop row holds
     * the links and hides on small ones. Each row keeps its own wrappers and
     * siblings, so neither can stand in for the other: a single block would
     * sit in the wrong row at one of the two widths.
     */
    private function visibilitySwappedNavigation(DOMElement $control): ?DOMElement
    {
        if ( ! $this->isHiddenAtDefaultViewport($control)
            || $this->hiddenBelowSharedAncestor($control, null, StyleResolver::MOBILE_REFERENCE_WIDTH) ) {
            return null;
        }

        for ( $scope = $control->parentNode; $scope instanceof DOMElement && 'body' !== strtolower($scope->tagName); $scope = $scope->parentNode ) {
            $found = array();
            foreach ( $scope->getElementsByTagName('*') as $candidate ) {
                if ( ! $candidate instanceof DOMElement
                    || SourceDom::elementContains($candidate, $control)
                    || SourceDom::hasAncestorTag($candidate, array( 'dialog' ))
                    || ( array() !== $found && SourceDom::elementContains($found[count($found) - 1], $candidate) )
                    || ! $this->isAssociatedNavigationTarget($candidate)
                    || ! $this->ownsCoreNavigation($candidate) ) {
                    continue;
                }
                $found[] = $candidate;
            }
            if ( array() === $found ) {
                continue;
            }

            return 1 === count($found)
                && ! $this->isHiddenAtDefaultViewport($found[0])
                && $this->hiddenBelowSharedAncestor($found[0], $scope, StyleResolver::MOBILE_REFERENCE_WIDTH)
                && ! $this->isOutOfFlowNavigationPanel($control)
                && ! $this->isOutOfFlowNavigationPanel($found[0])
                && null !== $this->collapseBoundary($found[0], $control)
                && $this->rowHoldsOtherContent($control, $scope)
                ? $found[0]
                : null;
        }

        return null;
    }

    /**
     * The captured panel of a toggle whose row swaps with the links, when it
     * only repeats those links: the mirror's overlay replaces it.
     */
    private function mirrorCapturedMenuCopy(DOMElement $control, DOMElement $root): void
    {
        $swapped = $this->visibilitySwappedNavigation($control);
        if ( ! $swapped instanceof DOMElement ) {
            return;
        }
        $id = trim(SourceDom::attr($control, 'id'));
        foreach ( $root->getElementsByTagName('dialog') as $dialog ) {
            if ( $dialog instanceof DOMElement
                && in_array($id, preg_split('/\s+/', trim(SourceDom::attr($dialog, 'data-blocks-engine-triggers'))) ?: array(), true)
                && $this->dialogRepeatsNavigation($dialog, $swapped) ) {
                $this->session->navigationProjectionState()->projectMirror($control, $swapped, $dialog);
                return;
            }
        }
    }

    /** Same destinations, with nothing else to read or use beyond a close button. */
    private function dialogRepeatsNavigation(DOMElement $dialog, DOMElement $navigation): bool
    {
        $destinations = static function (DOMElement $container): array {
            $found = array();
            foreach ( $container->getElementsByTagName('a') as $anchor ) {
                // A placeholder href is a control inside the menu, not a destination.
                if ( $anchor instanceof DOMElement && '' !== trim($anchor->getAttribute('href')) && ! str_starts_with(trim($anchor->getAttribute('href')), '#') ) {
                    $found[CapturedMenuDialogFold::label($anchor) . '|' . preg_replace('#/?(index\.html?)?$#', '', trim($anchor->getAttribute('href')))] = true;
                }
            }
            ksort($found);

            return array_keys($found);
        };
        if ( array() === $destinations($dialog) || $destinations($dialog) !== $destinations($navigation) ) {
            return false;
        }
        foreach ( array( 'form', 'input', 'select', 'textarea', 'iframe', 'video', 'audio' ) as $tag ) {
            if ( 0 < $dialog->getElementsByTagName($tag)->length ) {
                return false;
            }
        }
        $extraText = static function (DOMNode $node) use (&$extraText): string {
            if ( $node instanceof DOMElement && in_array(strtolower($node->tagName), array( 'a', 'button', 'svg', 'style', 'script' ), true) ) {
                return '';
            }
            if ( ! $node instanceof DOMElement ) {
                return XML_TEXT_NODE === $node->nodeType ? trim((string) $node->textContent) : '';
            }
            $text = '';
            foreach ( $node->childNodes as $child ) {
                $text .= $extraText($child);
            }

            return $text;
        };

        return '' === $extraText($dialog);
    }

    /**
     * Whether the element's row in the scope draws something else, such as its
     * own logo. A wrapper around only a toggle or only a menu is no row: one
     * block can take both places.
     */
    private function rowHoldsOtherContent(DOMElement $element, DOMElement $scope): bool
    {
        $row = $element;
        while ( $row->parentNode instanceof DOMElement && ! $row->parentNode->isSameNode($scope) ) {
            $row = $row->parentNode;
        }
        foreach ( $row->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement
                && in_array(strtolower($descendant->tagName), array( 'a', 'img', 'svg', 'button' ), true)
                && ! $descendant->isSameNode($element)
                && ! SourceDom::elementContains($element, $descendant)
                && ! SourceDom::elementContains($descendant, $element) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether `display:none` applies at the width on the element or an ancestor below the stop. */
    private function hiddenBelowSharedAncestor(DOMElement $element, ?DOMElement $stop, float $width): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            // A captured document's own wrapper switches the whole page, not this row.
            if ( SourceDom::isDocumentVariantRoot($node)
                || in_array(strtolower($node->tagName), array( 'body', 'html' ), true)
                || ( null !== $stop && $node->isSameNode($stop) ) ) {
                return false;
            }
            $value = $this->styleResolver->conditionalStyle()->declaredPresentation($node, 'display')->resolvedValueWhere(
                fn (array $conditions): bool => $this->styleResolver->cascade->conditionsApplyAtViewport($conditions, $width)
            );
            $value = $this->styleResolver->customProperties->resolveAtViewport(CssValueInspector::withoutImportant(trim($value)), $node, $width);
            if ( 'none' === strtolower(trim($value)) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether the control shows a word, rather than an icon with a hidden name. */
    public function showsWord(DOMElement $control): bool
    {
        return NavigationOpenerPresentation::isTextOnly($control) && '' !== $this->toggleRecognizer->visibleMenuToggleLabel($control);
    }

    /** The captured panel this toggle's navigation replaces. */
    public function isMirrorControl(DOMElement $control): bool
    {
        return $this->session->navigationProjectionState()->isMirrorControl($control);
    }

    /** A collapsed panel cannot host the replacement opener in the header row. */
    private function isOutOfFlowNavigationPanel(DOMElement $target): bool
    {
        $declarations = $this->styleResolver->authorViewport->collapsed($target, array('position'));
        $position = strtolower(CssValueInspector::withoutImportant(trim((string) ($declarations['position'] ?? ''))));

        return in_array($position, array('absolute', 'fixed'), true);
    }

    /** Responsive clipping belongs to the collapsed cascade, not the resting one. */
    private function isCollapsedOutOfFlowPanel(DOMElement $target): bool
    {
        if ( $this->isSemanticDialog($target) || ! $this->isOutOfFlowNavigationPanel($target) ) {
            return false;
        }
        $declarations = $this->styleResolver->authorViewport->collapsed($target, array('visibility', 'max-height'));
        foreach ( $declarations as $property => $value ) {
            $value = strtolower(CssValueInspector::withoutImportant(trim($value)));
            if ( ('visibility' === $property && 'hidden' === $value)
                || ('max-height' === $property && in_array($value, array('0', '0px'), true)) ) {
                return true;
            }
        }

        return false;
    }

    private function recordProjectedNavigationRelationship(DOMElement $control, DOMElement $target, DOMElement $navigation): void
    {
        // A separate toggle cannot claim a panel that belongs to an operable
        // native disclosure. Projecting it would suppress the details content
        // even though the disclosure already owns its summary and open state.
        if ( $this->isInsideNativeDisclosurePanel($target) || $this->isInsideNativeDisclosurePanel($navigation)
            || $this->isInsideAdoptedRestingPanel($target) || $this->isInsideAdoptedRestingPanel($navigation) ) {
            return;
        }
        if ( $this->session->navigationProjectionState()->isSuppressed($navigation) ) {
            return;
        }

        $this->session->navigationProjectionState()->projectTarget($control, $navigation, $target);
        $this->session->navigationProjectionState()->suppress($target);
        $this->session->navigationProjectionState()->suppress($navigation);
        $this->suppressCaptureCloseHelpers($target);
        if ( ($this->toggleRecognizer->recognize($control)?->hashAnchor ?? false) ) {
            $this->suppressEquivalentNavigationDuplicates($control, $navigation);
        }
    }

    /**
     * The capture's hidden close helper for a panel the native overlay now
     * replaces closes nothing: Core's overlay brings its own close button.
     */
    private function suppressCaptureCloseHelpers(DOMElement $target): void
    {
        $id = trim(SourceDom::attr($target, CaptureEvidence::DIALOG_PANEL));
        if ( '' === $id || null === $target->ownerDocument ) {
            return;
        }
        // Which close helper is dropped is WrapperDecision's (#7471).
        foreach ( $target->ownerDocument->getElementsByTagName('button') as $button ) {
            if ( $button instanceof DOMElement && WrapperDecision::captureCloseHelper($button, $id, $target)->isDrop() ) {
                $this->session->navigationProjectionState()->suppress($button);
            }
        }
    }

    /**
     * Adopted resting panels must stay inside the wrapper that replays their
     * state on its first child. A nearby control (including a search expander)
     * must not suppress that child and reuse it as a Core navigation overlay.
     * Panels without a resting snapshot retain the existing native-menu path.
     */
    private function isInsideAdoptedRestingPanel(DOMElement $element): bool
    {
        for ( $ancestor = $element; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( 'true' === SourceDom::attr($ancestor, 'data-blocks-engine-captured-dialog') && $ancestor->hasAttribute('data-blocks-engine-resting-state') ) {
                return true;
            }
        }

        return false;
    }

    private function suppressEquivalentNavigationDuplicates(DOMElement $control, DOMElement $navigation): void
    {
        $signature = $this->sourceNavigationSignature($navigation);
        if ( '' === $signature ) {
            return;
        }

        $root = $this->documentVariantRoot($control);
        // Which duplicate navigation is dropped is WrapperDecision's (#7471).
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! WrapperDecision::equivalentNavigationDuplicate(
                $candidate,
                $navigation,
                $control,
                fn (): bool => $this->session->navigationProjectionState()->isSuppressed($candidate),
                fn (): bool => $this->isAssociatedNavigationTarget($candidate),
                fn (): bool => $signature === $this->sourceNavigationSignature($candidate)
            )->isDrop() ) {
                continue;
            }
            $this->session->navigationProjectionState()->suppress($candidate);
        }
    }

    private function documentVariantRoot(DOMElement $element): DOMElement
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( SourceDom::isDocumentVariantRoot($node) ) {
                return $node;
            }
            if ( 'body' === strtolower($node->tagName) ) {
                return $node;
            }
        }

        $document = $element->ownerDocument;

        return $document instanceof DOMDocument && $document->documentElement instanceof DOMElement
            ? $document->documentElement
            : $element;
    }

    private function hasDialogPopupSemantics(DOMElement $control): bool
    {
        return in_array('dialog', preg_split('/\s+/', strtolower(trim(SourceDom::attr($control, 'aria-haspopup')))) ?: array(), true)
            && $control->hasAttribute('aria-expanded');
    }

    /**
     * @return array{target: DOMElement, navigation: DOMElement}|null
     */
    private function implicitHiddenNavigationRelationship(DOMElement $control): ?array
    {
        $depth = 0;
        for ( $scope = NavigationToggleRecognizer::menuToggleScope($control); $scope instanceof DOMElement && $depth < 12; $scope = $scope->parentNode, ++$depth ) {
            $dialogCandidates = array();
            $navigationCandidates = array();
            foreach ( $scope->getElementsByTagName('*') as $candidate ) {
                // A desktop-hidden mobile row can contain both the opener
                // and panel; it is their layout owner, never the panel itself.
                if ( ! $candidate instanceof DOMElement || SourceDom::elementContains($candidate, $control) ) {
                    continue;
                }

                // A native disclosure's own collapsible panel is the content the
                // details block preserves, never the control's overlay target.
                if ( $this->isInsideOwnDisclosurePanel($control, $candidate) ) {
                    continue;
                }

                if ( $this->isSemanticDialog($candidate) ) {
                    $navigation = $this->hiddenNavigationInControlledTarget($candidate);
                    if ( $navigation instanceof DOMElement ) {
                        $dialogCandidates[] = array('target' => $candidate, 'navigation' => $navigation);
                    }
                    continue;
                }

                // A landmark's own dropdown belongs to that menu even when
                // the entire landmark is hidden in a responsive row.
                if ( $this->isInsideNavigation($candidate, $control) ) {
                    continue;
                }

                // A capture can retain only the initially closed menu while the
                // source creates its dialog after a click. A unique hidden nav
                // in the control's bounded scope is its static counterpart.
                if ( $this->session->navigationProjectionState()->isSuppressed($candidate) ) {
                    continue;
                }
                $navigation = $this->hiddenNavigationInControlledTarget($candidate);
                if ( $navigation instanceof DOMElement && ! $this->session->navigationProjectionState()->isSuppressed($navigation) ) {
                    // A hidden layout copy is not the closed overlay. Keep
                    // searching outward for the panel the burger can replace.
                    if ( ! $this->isOutOfFlowNavigationPanel($candidate)
                        && ! $control->hasAttribute(CaptureEvidence::DIALOG_TRIGGER)
                        && ! $this->hasDialogPopupSemantics($control)
                        && ! ($this->toggleRecognizer->recognize($control)?->hashAnchor ?? false)
                        && $this->hasEquivalentSourceNavigationVariant($navigation) ) {
                        continue;
                    }
                    $navigationCandidates[] = array('target' => $candidate, 'navigation' => $navigation);
                }
            }

            if ( 1 === count($dialogCandidates) ) {
                return $dialogCandidates[0];
            }
            if ( 1 < count($dialogCandidates) ) {
                return null;
            }
            if ( 1 === count($navigationCandidates) ) {
                return $navigationCandidates[0];
            }
            if ( 1 < count($navigationCandidates) ) {
                $equivalent = $this->equivalentHiddenNavigationCandidates($navigationCandidates);
                if ( array() !== $equivalent ) {
                    return $this->nearestHiddenNavigationCandidate($control, $equivalent);
                }
            }
        }

        return null;
    }

    private function isInsideNavigation(DOMElement $candidate, DOMElement $control): bool
    {
        for ( $node = $candidate->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $this->isNavigationLandmark($node)
                && ! SourceDom::elementContains($node, $control) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{target: DOMElement, navigation: DOMElement}> $candidates
     * @return list<array{target: DOMElement, navigation: DOMElement}>
     */
    private function equivalentHiddenNavigationCandidates(array $candidates): array
    {
        $grouped = array();
        foreach ( $candidates as $candidate ) {
            $signature = $this->sourceNavigationSignature($candidate['navigation']);
            if ( '' === $signature ) {
                continue;
            }
            $grouped[$signature][] = $candidate;
        }
        foreach ( $grouped as $group ) {
            if ( 1 < count($group) ) {
                return $group;
            }
        }

        return array();
    }

    /**
     * @param list<array{target: DOMElement, navigation: DOMElement}> $candidates
     * @return array{target: DOMElement, navigation: DOMElement}
     */
    private function nearestHiddenNavigationCandidate(DOMElement $control, array $candidates): array
    {
        $best = $candidates[0];
        $bestDistance = $this->elementTreeDistance($control, $best['target']);
        foreach ( $candidates as $index => $candidate ) {
            if ( 0 === $index ) {
                continue;
            }
            $distance = $this->elementTreeDistance($control, $candidate['target']);
            if ( $distance < $bestDistance ) {
                $best = $candidate;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    private function elementTreeDistance(DOMElement $from, DOMElement $to): int
    {
        $fromAncestors = array();
        $depth = 0;
        for ( $node = $from; $node instanceof DOMElement; $node = $node->parentNode, ++$depth ) {
            $fromAncestors[spl_object_id($node)] = $depth;
        }
        $walk = 0;
        for ( $node = $to; $node instanceof DOMElement; $node = $node->parentNode, ++$walk ) {
            if ( isset($fromAncestors[spl_object_id($node)]) ) {
                return $fromAncestors[spl_object_id($node)] + $walk;
            }
        }

        return PHP_INT_MAX;
    }

    private function hiddenNavigationInControlledTarget(DOMElement $target): ?DOMElement
    {
        if ( isset($this->hiddenNavigationTargets[$target]) ) {
            return $this->hiddenNavigationTargets[$target];
        }
        return $this->hiddenNavigationTargets[$target] = $this->recognizeHiddenNavigationInControlledTarget($target);
    }

    /** Dialogs and navigation-owned submenus retain their resting-state ownership. */
    private function insideOwnedNavigationPanel(DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $this->isSemanticDialog($node) || $node->hasAttribute(CaptureEvidence::DIALOG_PANEL)
                || ( ! $node->isSameNode($element) && $this->isNavigationLandmark($node) ) ) {
                return true;
            }
        }
        return false;
    }

    /** Resolve resting panel/control hiding through the same author cascade as the collapse boundary. */
    public function hiddenAtCollapsedViewport(DOMElement $element, bool $includeAncestors = false): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $values = $this->styleResolver->authorViewport->collapsed($node, array('display', 'visibility', 'opacity'));
            $display = CssValueInspector::comparable($this->styleResolver->customProperties->resolveAtViewport($values['display'] ?? '', $node, StyleResolver::MOBILE_REFERENCE_WIDTH));
            $visibility = CssValueInspector::comparable($values['visibility'] ?? '');
            $opacity = CssValueInspector::comparable($values['opacity'] ?? '');
            if ( $this->sourceElementIsHiddenByMarkup($node, $display)
                || 'none' === $display || in_array($visibility, array('hidden', 'collapse'), true)
                || (is_numeric($opacity) && 0.0 === (float) $opacity) ) {
                return true;
            }
            if ( ! $includeAncestors || in_array(strtolower($node->tagName), array('header', 'body', 'html'), true) ) {
                break;
            }
        }
        return false;
    }

    private function recognizeHiddenNavigationInControlledTarget(DOMElement $target): ?DOMElement
    {
        // Hidden text and paint-only wrappers cannot own destinations. This
        // runs during scope searches, before any visibility cascade is needed.
        if (0 === $target->getElementsByTagName('a')->length) return null;
        // Large linked stylesheets can carry visibility/opacity outside the
        // structural presentation collection. Read that state through the
        // author cascade, without claiming a native/captured dialog's panel.
        $authorPanel = ! $this->insideOwnedNavigationPanel($target)
            && ! $this->isInsideAdoptedRestingPanel($target)
            && $this->isOutOfFlowNavigationPanel($target)
            && 'hidden' === CssValueInspector::comparable($this->styleResolver->authorViewport->collapsed($target, array('visibility'))['visibility'] ?? '');
        if ( ! $this->sourceElementIsHidden($target) && ! $this->isCollapsedOutOfFlowPanel($target)
            && ! ( $authorPanel && $this->hiddenAtCollapsedViewport($target) ) ) {
            return null;
        }

        // The target reads as hidden by its own unconditional declaration
        // (e.g. a `hidden md:flex` desktop nav), but a builder commonly
        // expresses "visible only from this breakpoint up" that same way.
        // Resolving the full cascade at the desktop reference viewport tells
        // the genuine off-canvas panel — still hidden once every applicable
        // media-conditional rule is applied — apart from the real, in-flow
        // desktop navigation the toggle merely stands in for on narrow
        // viewports. Only the former is a control's hidden counterpart; the
        // latter must keep its own document position and let the toggle
        // become core/navigation's native responsive affordance instead.
        if ( ( ! $this->targetHiddenAtReferenceViewport($target)
                && ! ( $authorPanel && ! $this->sourceElementIsHidden($target)
                    && $this->isHiddenAtDefaultViewport($target) ) )
            || $this->isCapturedInlineNavigationPanel($target) ) {
            return null;
        }

        $tagName = strtolower($target->tagName);
        $role = strtolower(SourceDom::attr($target, 'role'));
        $isLandmark = in_array($tagName, array( 'dialog', 'nav' ), true)
            || in_array($role, array( 'dialog', 'alertdialog', 'navigation' ), true);
        if ( ! $isLandmark && ! $this->isAssociatedNavigationTarget($target) ) {
            $inner = null;
            foreach ( $target->getElementsByTagName('*') as $candidate ) {
                if ( $candidate instanceof DOMElement && $this->isAssociatedNavigationTarget($candidate) ) {
                    if ( $inner instanceof DOMElement ) {
                        // A nested item/cluster is part of the containing menu,
                        // not a second independently controlled occurrence.
                        if ( SourceDom::elementContains($inner, $candidate) ) {
                            continue;
                        }
                        return null;
                    }
                    $inner = $candidate;
                }
            }
            if ( ! $inner instanceof DOMElement ) {
                return null;
            }
            $target = $inner;
        }

        $candidates = array($target);
        foreach ( $target->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement ) {
                $candidates[] = $candidate;
            }
        }
        foreach ( $candidates as $candidate ) {
            if ( $this->isAssociatedNavigationTarget($candidate)
                && '' !== $this->sourceNavigationSignature($candidate)
                && $this->ownsCoreNavigation($candidate) ) {
                return $candidate;
            }
        }

        return null;
    }

    /** Capture's mobile hidden state must not move an observed inline desktop menu. */
    private function isCapturedInlineNavigationPanel(DOMElement $target): bool
    {
        if ( ! $target->hasAttribute(CaptureEvidence::DIALOG_PANEL)
            || $this->isSemanticDialog($target)
            || $this->isHiddenAtDefaultViewport($target) ) {
            return false;
        }
        $declarations = $this->styleResolver->authorViewport->reference($target, array('position'), true);
        $position = CssValueInspector::declared($declarations, 'position');

        return ! in_array($position, array('absolute', 'fixed'), true);
    }

    private function isSemanticDialog(DOMElement $element): bool
    {
        return 'dialog' === strtolower($element->tagName)
            || in_array(strtolower(SourceDom::attr($element, 'role')), array( 'dialog', 'alertdialog' ), true);
    }

    private function sourceElementIsHidden(DOMElement $element): bool
    {
        return $this->context->sourceElementStartsHidden($element) || $this->sourceElementIsHiddenByMarkup($element);
    }

    /**
     * Markup hiding or a static max-height clip. When supplied, the author
     * display resolved at the reference viewport overrides the UA hidden rule.
     * A capture-stamped panel's hidden state can be discounted independently.
     */
    private function sourceElementIsHiddenByMarkup(DOMElement $element, string $referenceDisplay = '', bool $excludeCaptureHidden = false): bool
    {
        if ( ($element->hasAttribute('hidden') && ! ($excludeCaptureHidden && $element->hasAttribute(CaptureEvidence::DIALOG_PANEL)) && in_array($referenceDisplay, array( '', 'none' ), true))
            || 'true' === strtolower(SourceDom::attr($element, 'aria-hidden'))
            || 'false' === strtolower(SourceDom::attr($element, 'data-visible')) ) {
            return true;
        }

        $maxHeight = CssValueInspector::comparable(
            (string) ($this->styleResolver->structuralPresentationDeclarations($element)['max-height'] ?? '')
        );

        return in_array($maxHeight, array( '0', '0px' ), true);
    }

    /**
     * Whether the target stays hidden once its authored cascade is resolved
     * at the desktop reference viewport — the same test
     * {@see self::sourceElementIsHidden()} makes, but reading display,
     * visibility and opacity (on the element or an ancestor) through
     * media-conditional rules that apply there instead of unconditional
     * declarations only. A max-height clip is a static, non-responsive
     * hiding technique, so it is read the same narrow way in both checks.
     */
    private function targetHiddenAtReferenceViewport(DOMElement $target): bool
    {
        return $this->sourceElementIsHiddenByMarkup($target) || $this->context->sourceElementOrAncestorStartsHidden($target);
    }

    public function projectedNavigationTargetForControl(DOMElement $control): ?DOMElement
    {
        return $this->session->navigationProjectionState()->targetForControl($control);
    }

    public function isImplicitDialogNavigationControl(DOMElement $control): bool
    {
        return $this->session->navigationProjectionState()->isImplicitDialogControl($control);
    }

    public function isProjectedNavigationSuppressed(DOMElement $element): bool
    {
        return $this->session->navigationProjectionState()->isSuppressed($element);
    }

    /**
     * Whether a converted core/navigation has replaced this control as the
     * header's menu opener: the emitted navigation renders its own responsive
     * open button in the control's place and supersedes the hidden panel the
     * control used to open. A preserved runtime binding (a capture dialog
     * trigger the source script still drives) must not also keep the source
     * control: its panel is gone, so it would render as a second, inert menu
     * toggle beside the navigation.
     *
     * A navigation strictly inside a controlled panel is excluded: the panel
     * survives as the surface the control opens (a preserved dialog with its
     * navigation). When the panel IS the converted navigation landmark, its
     * native opener replaces the control instead; a dialog container that
     * merely matches a navigation pattern still needs its runtime control.
     */
    public function isMenuToggleSupersededByNativeNavigationOpener(DOMElement $control): bool
    {
        if ( null === $this->toggleRecognizer->recognize($control)?->opener ) {
            return false;
        }

        $controlledPanels = array();
        foreach ( SourceDom::tokens(SourceDom::attr($control, 'aria-controls')) as $controlledId ) {
            $target = '' === trim($controlledId) ? null : NavigationToggleRecognizer::elementWithId($control, trim($controlledId));
            if ( $target instanceof DOMElement && ! $target->isSameNode($control) ) {
                $controlledPanels[] = $target;
            }
        }
        // A control that opens something other than a menu (a notes or
        // search dialog) is not a menu toggle, however it is drawn.
        foreach ( $controlledPanels as $panel ) {
            if ( ! $this->toggleRecognizer->panelHoldsNavigation($panel) ) {
                return false;
            }
        }

        $scope = NavigationToggleRecognizer::menuToggleScope($control);
        foreach ( $scope->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement
                || $candidate->isSameNode($control)
                || ! $this->isAssociatedNavigationTarget($candidate)
                || ! $this->ownsCoreNavigation($candidate) ) {
                continue;
            }
            $toggle = $this->session->navigationProjectionState()->currentToggle($candidate)?->opener;
            if ( ! $toggle instanceof DOMElement || ! $toggle->isSameNode($control) ) {
                continue;
            }
            foreach ( $controlledPanels as $panel ) {
                if ( SourceDom::elementContains($panel, $candidate)
                    && ! ( $panel->isSameNode($candidate) && $this->isNavigationLandmark($panel) ) ) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * A JS-only hamburger menu-toggle that is redundant chrome whenever it is
     * associated with a source navigation menu — whether or not that menu
     * converts to core/navigation.
     *
     * The toggle is detected GENERICALLY by structural/semantic signals — never
     * by a specific class string — so any framework's hamburger is recognized:
     * a <button> (or <a role="button">) carrying aria-controls and/or
     * aria-expanded whose visible content is empty/decorative bars (only empty
     * spans or an icon, no text label), or an input-free <label> containing a
     * nested stack of CSS-drawn bars. It is suppressed when it opens, lives
     * inside, or sits beside a source navigation menu. A converted menu already
     * ships its own responsive overlay hamburger; a menu that does NOT convert
     * still must not gain an always-visible dead hamburger the source hid behind
     * responsive CSS/JS the importer cannot carry (the "added UI" defect). Real
     * labeled buttons, and toggle-shaped controls with no associated navigation,
     * still convert to core/button normally.
     */
    public function isRedundantMenuToggleControl(DOMElement $element): bool
    {
        if ( $this->isCapturedDialogControl($element) || SourceDom::isBoundCapturedDialogTrigger($element) || SourceDom::isBoundCapturedDialogCloser($element) ) {
            return false;
        }

        $toggle = $this->toggleRecognizer->recognize($element);
        if ( $toggle?->hashAnchor ) {
            if ( $this->session->navigationProjectionState()->hasTargetForControl($element)
                || ! $this->session->navigationProjectionState()->hasProjection() ) {
                return false;
            }
        } elseif ( null === $toggle?->opener ) {
            return false;
        }

        // A native disclosure whose panel is still its own content is operable
        // zero-JS UI: its summary toggles the panel the `core/details` block
        // preserves natively, so it can never be the redundant chrome a rebuilt
        // overlay navigation supersedes — dropping it would delete the panel.
        if ( $this->isNativeDisclosureWithPanel($element) ) {
            return false;
        }

        return $this->hasAssociatedNavigationMenu($element);
    }

    /**
     * Whether the element is a native `details` disclosure — or the summary of
     * one — that still carries panel content beyond its summary.
     */
    private function isNativeDisclosureWithPanel(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( 'details' === $tagName ) {
            $details = $element;
        } elseif ( 'summary' === $tagName
            && $element->parentNode instanceof DOMElement
            && 'details' === strtolower($element->parentNode->tagName) ) {
            $details = $element->parentNode;
        } else {
            return false;
        }

        foreach ( $details->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'summary' !== strtolower($child->tagName) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A control inside a native disclosure's panel (a submenu expander in a
     * captured mobile drawer, say) lives in content the details block already
     * preserves. It is never the hamburger for a hidden overlay: its bounded
     * scope would reach the closed panel it sits in and move that panel's
     * navigation out of the disclosure.
     */
    private function isInsideNativeDisclosurePanel(DOMElement $control): bool
    {
        for ( $node = $control->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'details' === strtolower($node->tagName) ) {
                $summary = null;
                foreach ( $node->childNodes as $child ) {
                    if ( $child instanceof DOMElement && 'summary' === strtolower($child->tagName) ) {
                        $summary = $child;
                        break;
                    }
                }
                return ! ( $summary instanceof DOMElement && SourceDom::elementContains($summary, $control) );
            }
        }

        return false;
    }

    /**
     * Whether the candidate element lives inside the toggle's own native
     * `details` disclosure: the toggle is the details itself or its summary,
     * and the candidate is a descendant of that same details. A disclosure's
     * own collapsible panel is the content the converted `core/details` block
     * keeps closed until its summary opens it — it can never be an external
     * menu that makes the toggle redundant chrome or a projected overlay
     * target. Without this boundary, a captured disclosure with an icon-only
     * menu summary and a `<nav>`/dialog panel was dropped wholesale (the
     * hamburger read as redundant for its own panel) and the panel was
     * suppressed as an overlay it was never separate from.
     */
    private function isInsideOwnDisclosurePanel(DOMElement $toggle, DOMElement $candidate): bool
    {
        $tagName = strtolower($toggle->tagName);
        if ( 'details' === $tagName ) {
            $details = $toggle;
        } elseif ( 'summary' === $tagName
            && $toggle->parentNode instanceof DOMElement
            && 'details' === strtolower($toggle->parentNode->tagName) ) {
            $details = $toggle->parentNode;
        } else {
            return false;
        }

        for ( $node = $candidate; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node->isSameNode($details) ) {
                return true;
            }
        }

        return false;
    }

    /** A native disclosure with a captured dialog has its own preservation path. */
    private function isCapturedDialogControl(DOMElement $element): bool
    {
        if ( 'summary' === strtolower($element->tagName) && $element->parentNode instanceof DOMElement ) {
            $element = $element->parentNode;
        }
        if ( 'details' !== strtolower($element->tagName) ) {
            return false;
        }

        $hasSummary = false;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( 'summary' === strtolower($child->tagName) ) {
                $hasSummary = true;
                continue;
            }
            if ( $hasSummary && 'dialog' === strtolower(SourceDom::attr($child, 'role')) ) {
                return true;
            }
        }

        return false;
    }

    /** Record only the trigger/panel ids owned by native submenu lowering. */
    public function collectSupersededCapturedSubmenuSelectors(DOMElement $root): void
    {
        foreach ($root->getElementsByTagName('*') as $element) {
            if (!$element instanceof DOMElement || !NavigationDiscovery::ownsCapturedSubmenuTrigger($element)) continue;
            foreach (array($element->getAttribute('id'), $element->getAttribute('aria-controls'), $element->getAttribute(CaptureEvidence::DIALOG_TRIGGER)) as $id) {
                $id = ltrim(trim($id), '#');
                if ('' !== $id && 1 === preg_match('/^[A-Za-z][A-Za-z0-9_.:-]*$/', $id)) $this->session->runtimeSelectorState()->supersede('#' . $id);
            }
        }
    }

    /**
     * Authoritatively record, in a single deterministic pass over the source
     * document, the selectors made redundant by every hamburger menu-toggle the
     * transformer treats as superseded by native navigation. A redundant
     * menu-toggle is always dropped from the output — whether by the element
     * converter, the navigation pattern's chrome handling, or the buttons
     * container — so scanning the source by the same `isRedundantMenuToggleControl`
     * predicate captures the superseded selectors independently of which drop
     * path executed, with no per-path bookkeeping.
     */
    public function collectSupersededNavToggleSelectors(DOMElement $root): void
    {
        // The pass only records selectors and paths, so each document's
        // labels are indexed by their trimmed `for` once for it (#6752).
        $previous = $this->toggleRecognizer->labelsByFor;
        $this->toggleRecognizer->labelsByFor = new \WeakMap();
        try {
            foreach ( $root->getElementsByTagName('*') as $element ) {
                if ( $element instanceof DOMElement && $this->isRedundantMenuToggleControl($element) ) {
                    $this->recordSupersededNavToggleSelectors($element);
                    $this->recordSupersededControlPaths($element);
                }
            }
        } finally {
            $this->toggleRecognizer->labelsByFor = $previous;
        }
    }

    /**
     * Drop each menu close control the output has no use for, and record it as
     * superseded like the menu toggles above.
     */
    public function collectSpentMenuCloseControls(DOMElement $root, RuntimeDomTargets $runtimeDomTargets): void
    {
        foreach ( $root->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement || ! $this->isSpentMenuCloseControl($element, $runtimeDomTargets) ) {
                continue;
            }
            $this->session->navigationProjectionState()->suppress($element);
            $this->recordSupersededControlPaths($element);
        }
    }

    /**
     * Whether a button only closes a navigation menu that no longer needs it:
     * Core's overlay renders that menu with its own close button, or the button
     * is `display:none` at every width and no source script drives it. The
     * button must name the menu by id, so the close control of a dialog, side
     * cart or banner never qualifies.
     */
    private function isSpentMenuCloseControl(DOMElement $element, RuntimeDomTargets $runtimeDomTargets): bool
    {
        if ( ( 'button' !== strtolower($element->tagName) && ! AuthoredButtonBlockGenerator::isRoleButton($element) )
            || $this->isCapturedDialogControl($element)
            || SourceDom::isBoundCapturedDialogTrigger($element) || SourceDom::isBoundCapturedDialogCloser($element)
            || ! MenuVocabulary::namesCloseAction(SourceDom::attr($element, 'aria-label') . ' ' . SourceDom::attr($element, 'title') . ' ' . $element->textContent) ) {
            return false;
        }
        $menus = $this->navigationMenusNamedBy($element);
        if ( array() === $menus ) {
            return false;
        }
        $overlaid = array_filter($menus, fn (DOMElement $menu): bool => 'never' !== $this->session->navigationProjectionState()->currentOverlayMode($menu));

        return count($overlaid) === count($menus)
            || ( ! $runtimeDomTargets->isRuntimeDomTarget($element)
                && $this->styleResolver->conditionalStyle()->isDisplayNoneAtEveryViewport($element) );
    }

    /**
     * The menus a control names, or none when it also names anything else. A
     * device copy of the document suffixes its ids, but a script's target
     * attribute keeps the authored one, so every copy of the id counts.
     *
     * @return list<DOMElement>
     */
    private function navigationMenusNamedBy(DOMElement $control): array
    {
        $menus = array();
        foreach ( SourceDom::tokens(SourceDom::attr($control, 'aria-controls') . ' ' . ( SourceDom::attr($control, 'data-bs-target') ?: SourceDom::attr($control, 'data-target') )) as $token ) {
            $id = ltrim($token, '#');
            $named = 0;
            foreach ( $control->ownerDocument?->getElementsByTagName('*') ?? array() as $menu ) {
                $menuId = SourceDom::attr($menu, 'id');
                if ( '' === $id || ( $id !== $menuId && ! str_starts_with($menuId, $id . CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX) ) ) {
                    continue;
                }
                if ( in_array(strtolower(SourceDom::attr($menu, 'role')), array( 'dialog', 'alertdialog' ), true)
                    || $menu->hasAttribute(CaptureEvidence::DIALOG_PANEL) || 'true' === SourceDom::attr($menu, 'data-blocks-engine-captured-dialog')
                    || ! ( $this->isNavigationLandmark($menu) || $this->ownsCoreNavigation($menu) ) ) {
                    return array();
                }
                $menus[] = $menu;
                ++$named;
            }
            if ( 0 === $named ) {
                return array();
            }
        }

        return $menus;
    }

    /**
     * Record the dropped toggle, and everything inside it, as source paths no
     * author selector can address in the output. The author stylesheet
     * projection keeps a type selector (`.nav button`, `.nav button svg`)
     * whose matched source element has no projected counterpart, so once the
     * toggle is gone the only `button`s such a rule can reach inside the
     * converted header are the open and close buttons Core renders in its
     * place — and the toggle's placement or desktop `display:none` would land
     * on them. Marking the paths lets the projection bind those rules to a
     * marker nothing carries, and exclude Core's chrome from rules the toggle
     * shared with elements that do survive.
     */
    private function recordSupersededControlPaths(DOMElement $toggle): void
    {
        $projections = $this->session->authorSelectorProjectionState();
        $projections->markSupersededControlPath($toggle->getNodePath() ?? '');
        foreach ( $toggle->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement ) {
                $projections->markSupersededControlPath($descendant->getNodePath() ?? '');
            }
        }
    }

    /**
     * Record the source selectors made redundant when a hamburger menu-toggle is
     * dropped in favor of the native navigation overlay: the toggle's own id and
     * class selectors, plus the id/class selectors of the menu/overlay it
     * controlled via `aria-controls`. A preserved site script may still reference
     * these selectors (e.g. `.nav-toggle`, `#nav-mobile`); the runtime-dependency
     * parity report uses this set to mark a resulting "missing DOM target"
     * finding as a superseded, acceptable loss rather than a materialization bug.
     * Only selectors of menu-toggles the transformer actually removed are
     * recorded, so genuinely-broken targets stay flagged.
     */
    private function recordSupersededNavToggleSelectors(DOMElement $toggle): void
    {
        $this->recordSupersededSelectorsForElement($toggle);

        foreach ( SourceDom::tokens(SourceDom::attr($toggle, 'aria-controls')) as $controlledId ) {
            $controlledId = ltrim(trim($controlledId), '#');
            if ( '' === $controlledId ) {
                continue;
            }

            $this->session->runtimeSelectorState()->supersede('#' . $controlledId);

            $target = NavigationToggleRecognizer::elementWithId($toggle, $controlledId);
            if ( $target instanceof DOMElement && ! $target->isSameNode($toggle) ) {
                $this->recordSupersededSelectorsForElement($target);
            }
        }

        $nearbyOverlay = $this->nearbyNavigationOverlayForToggle($toggle);
        if ( $nearbyOverlay instanceof DOMElement ) {
            $this->recordSupersededSelectorsForElement($nearbyOverlay);
        }
    }

    private function nearbyNavigationOverlayForToggle(DOMElement $toggle): ?DOMElement
    {
        $container = $toggle->parentNode;
        while ( $container instanceof DOMElement && 'nav' !== strtolower($container->tagName) ) {
            $container = $container->parentNode;
        }

        if ( ! $container instanceof DOMElement ) {
            return null;
        }

        for ( $sibling = $container->nextSibling; null !== $sibling; $sibling = $sibling->nextSibling ) {
            if ( ! $sibling instanceof DOMElement ) {
                continue;
            }

            if ( $this->isNavigationOverlayCandidate($sibling) ) {
                return $sibling;
            }

            if ( in_array(strtolower($sibling->tagName), array('main', 'section', 'article'), true) ) {
                return null;
            }
        }

        return null;
    }

    private function isNavigationOverlayCandidate(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( ! in_array($tagName, array('nav', 'ul', 'ol'), true) ) {
            return false;
        }

        $anchorCount = 0;
        foreach ( $element->getElementsByTagName('a') as $anchor ) {
            if ( $anchor instanceof DOMElement && '' !== trim($anchor->textContent ?? '') ) {
                ++$anchorCount;
            }
        }

        if ( $anchorCount < 2 ) {
            return false;
        }

        $label = strtolower(SourceDom::attr($element, 'aria-label'));
        if ( str_contains($label, 'navigation') || str_contains($label, 'menu') || str_contains($label, 'mobile') ) {
            return true;
        }

        $role = strtolower(SourceDom::attr($element, 'role'));
        return 'navigation' === $role;
    }

    private function recordSupersededSelectorsForElement(DOMElement $element): void
    {
        $id = trim(SourceDom::attr($element, 'id'));
        if ( '' !== $id ) {
            $this->session->runtimeSelectorState()->supersede('#' . $id);
        }

        foreach ( SourceDom::tokens(SourceDom::attr($element, 'class')) as $class ) {
            if ( '' !== $class ) {
                $this->session->runtimeSelectorState()->supersede('.' . $class);
            }
        }
    }

    /**
     * Whether the toggle is associated with a source navigation menu: it opens
     * one via aria-controls, lives inside a navigation landmark, or sits beside a
     * navigation menu within its enclosing landmark. Association does NOT require
     * the menu to convert to core/navigation — a navbar whose links fail to
     * convert must still drop its dead hamburger rather than emit it as an
     * always-visible core/button.
     */
    private function hasAssociatedNavigationMenu(DOMElement $toggle): bool
    {
        $controlledIds = SourceDom::tokens(SourceDom::attr($toggle, 'aria-controls'));
        foreach ( $controlledIds as $controlledId ) {
            if ( '' === $controlledId ) {
                continue;
            }

            $target = NavigationToggleRecognizer::elementWithId($toggle, $controlledId);
            if ( $target instanceof DOMElement
                && ! $target->isSameNode($toggle)
                && ! $this->isInsideOwnDisclosurePanel($toggle, $target)
                && $this->isAssociatedNavigationTarget($target) ) {
                return true;
            }
        }

        $scope = NavigationToggleRecognizer::menuToggleScope($toggle);
        if ( $this->isNavigationLandmark($scope) ) {
            return true;
        }

        foreach ( $scope->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement || $candidate->isSameNode($toggle) ) {
                continue;
            }

            if ( $this->isInsideOwnDisclosurePanel($toggle, $candidate) ) {
                continue;
            }

            if ( $this->isAssociatedNavigationTarget($candidate) ) {
                return true;
            }
        }

        return false;
    }

    /** Keep the inline native occurrence out of the collapsed layout. */
    public function inlineMirrorMarker(DOMElement $navigation): string
    {
        $state = $this->session->navigationProjectionState();
        if ($state->isBuildingMirror()) return '';
        $boundary = $state->model($navigation)?->mirrorBreakpoint;
        if (null === $boundary) return '';
        $marker = 'blocks-engine-navigation-inline-slot-' . substr(hash('sha256', (string) $boundary), 0, 12);
        $this->session->generatedSupportStylesheetState()->registerNativeNavigationToggle($marker,
            '@media(max-width:' . $boundary . 'px){.wp-block-navigation.' . $marker . ':not(.wp-block-navigation__container){display:none!important}}');
        return $marker;
    }

    /**
     * A jump menu is another presentation of these destinations, not a form.
     * Require both an exact destination inventory and an authored visibility
     * swap; similar labels or a nearby select alone are not evidence.
     */
    private function alternateNavigationSelect(DOMElement $navigation): ?DOMElement
    {
        $scope = $navigation->getElementsByTagName('select')->length > 0 ? $navigation : $navigation->parentNode;
        if ( ! $scope instanceof DOMElement || in_array(strtolower($scope->tagName), array('body', 'html'), true) ) {
            return null;
        }
        $targets = array();
        foreach ( $navigation->getElementsByTagName('a') as $anchor ) {
            if ( SourceDom::navigatesToDestination($anchor) ) {
                $targets[] = trim(SourceDom::attr($anchor, 'href'));
            }
        }
        $targets = array_values(array_unique($targets));
        sort($targets);
        if ( count($targets) < 2 ) {
            return null;
        }
        foreach ( $scope->getElementsByTagName('select') as $select ) {
            if ( $select->hasAttribute('multiple') || $select->hasAttribute('disabled') || $select->hasAttribute('form') ) {
                continue;
            }
            $inForm = false;
            for ( $parent = $select->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
                $inForm = $inForm || 'form' === strtolower($parent->tagName);
            }
            if ( $inForm ) {
                continue;
            }
            $values = array();
            foreach ( $select->getElementsByTagName('option') as $option ) {
                $value = trim(SourceDom::attr($option, 'value'));
                if ( '' !== $value && '#' !== $value ) {
                    $values[] = $value;
                }
            }
            $values = array_values(array_unique($values));
            sort($values);
            if ( $values !== $targets ) {
                continue;
            }
            $boundary = $this->collapseBoundary($navigation, $select);
            if ( null === $boundary ) {
                continue;
            }
            $display = $this->styleResolver->conditionalStyle()->declaredPresentation($select, 'display');
            $at = fn (float $width): string => strtolower(CssValueInspector::withoutImportant(trim($display->resolvedValueWhere(
                fn (array $conditions): bool => $this->styleResolver->cascade->conditionsApplyAtViewport($conditions, $width)
            ))));
            $menu = $navigation;
            if ( SourceDom::elementContains($navigation, $select) ) {
                foreach ( $navigation->getElementsByTagName('ul') as $list ) {
                    if ( $list->getElementsByTagName('a')->length === $navigation->getElementsByTagName('a')->length ) {
                        $menu = $list;
                        break;
                    }
                }
            }
            $navDisplay = $this->styleResolver->conditionalStyle()->declaredPresentation($menu, 'display');
            $navAt = fn (float $width): string => strtolower(CssValueInspector::withoutImportant(trim($navDisplay->resolvedValueWhere(
                fn (array $conditions): bool => $this->styleResolver->cascade->conditionsApplyAtViewport($conditions, $width)
            ))));
            if ( 'none' === $at($boundary + 1) && '' !== $at($boundary) && 'none' !== $at($boundary)
                && 'none' === $navAt($boundary) && 'none' !== $navAt($boundary + 1) ) {
                return $select;
            }
        }
        return null;
    }

    /** The captured menu dialog a dropdown row has absorbed, if any. */
    public function capturedMenuFoldForRow(DOMElement $row): ?CapturedMenuDialogFold
    {
        return $this->session->navigationProjectionState()->foldForRow($row);
    }

    public function releaseCapturedMenuFold(CapturedMenuDialogFold $fold): void
    {
        $this->session->navigationProjectionState()->releaseFold($fold);
        $this->session->navigationProjectionState()->forgetModels();
        $this->navigationToggles = new SplObjectStorage();
    }

    /** @var SplObjectStorage<DOMDocument, list<DOMElement>> */
    private SplObjectStorage $toggleCandidates;

    /** @var SplObjectStorage<DOMElement, array{?NavigationToggleRecognition, ?NavigationToggleRecognition}> */
    private SplObjectStorage $navigationToggles;

    /** @return array{?NavigationToggleRecognition, ?NavigationToggleRecognition} Inline and mirror opener. */
    public function associatedToggles(DOMElement $navigation): array
    {
        if ( ! $this->navigationToggles->offsetExists($navigation) ) {
            $this->navigationToggles[$navigation] = $this->scanAssociatedToggles($navigation);
        }
        return $this->navigationToggles[$navigation];
    }

    /** @return array{?NavigationToggleRecognition, ?NavigationToggleRecognition} */
    private function scanAssociatedToggles(DOMElement $navigation): array
    {
        // This read-only scan may inspect every checkbox. Share one label index
        // for the scan, but do not retain it across possible source mutations.
        $previous = $this->toggleRecognizer->labelsByFor;
        $this->toggleRecognizer->labelsByFor ??= new \WeakMap();
        try {
            return $this->findAssociatedToggles($navigation);
        } finally {
            $this->toggleRecognizer->labelsByFor = $previous;
        }
    }

    /** @return array{?NavigationToggleRecognition, ?NavigationToggleRecognition} */
    private function findAssociatedToggles(DOMElement $navigation): array
    {
        $fold = $this->session->navigationProjectionState()->foldForRow($navigation);
        if ( $fold instanceof CapturedMenuDialogFold ) {
            $trigger = $fold->triggers[0];
            $recognition = $this->toggleRecognizer->associatedOpener($trigger, $this->toggleRecognizer->recognize($trigger));
            return array($recognition, $recognition);
        }

        $alternate = $this->alternateNavigationSelect($navigation);
        if ( $alternate instanceof DOMElement ) {
            $recognition = $this->toggleRecognizer->associatedOpener($alternate, null);
            return array($recognition, $recognition);
        }

        $document = $navigation->ownerDocument;
        if ( ! $document instanceof DOMDocument ) {
            return array(null, null);
        }

        $mirror = null;
        $navigationVariantRoot = SourceDom::documentVariantRoot($navigation);
        foreach ( $this->candidateToggleControls($document) as $toggle ) {
            // Prefer the authored collapse target to an unrelated captured dialog.
            if ( $toggle instanceof DOMElement && $this->authoredCollapseControlsNavigation($toggle, $navigation) ) {
                $recognition = $this->toggleRecognizer->recognize($toggle);
                $recognition = null !== $recognition?->opener ? $recognition : $this->toggleRecognizer->associatedOpener($toggle, $recognition);
                return array($recognition, $mirror ?? $recognition);
            }
            if ( ! $toggle instanceof DOMElement
                || SourceDom::documentVariantRoot($toggle) !== $navigationVariantRoot
                || $this->isCapturedDialogControl($toggle)
                || null === ($recognition = $this->toggleRecognizer->recognize($toggle))?->opener
                || $this->belongsToUnusedLayout($toggle, $navigation)
            ) {
                continue;
            }

            $projectedTarget = $this->projectedNavigationTargetForControl($toggle);
            if ( $projectedTarget instanceof DOMElement ) {
                // A mirror toggle belongs to the copy in its own slot, not to
                // the links that stay inline in their row.
                if ( $projectedTarget->isSameNode($navigation) ) {
                    if ( ! $this->isMirrorControl($toggle) ) {
                        return array($recognition, $mirror ?? $recognition);
                    }
                    $mirror ??= $recognition;
                }
                continue;
            }

            if ( SourceDom::isBoundCapturedDialogTrigger($toggle) ) {
                continue;
            }

            if ( ! $this->hasAssociatedNavigationMenu($toggle) ) {
                continue;
            }

            if ( SourceDom::elementContains($navigation, $toggle) ) {
                return array($recognition, $mirror ?? $recognition);
            }

            foreach ( SourceDom::tokens(SourceDom::attr($toggle, 'aria-controls')) as $controlledId ) {
                $target = '' === $controlledId ? null : NavigationToggleRecognizer::elementWithId($toggle, $controlledId);
                if ( $target instanceof DOMElement
                    && (SourceDom::elementContains($target, $navigation) || SourceDom::elementContains($navigation, $target))
                ) {
                    return array($recognition, $mirror ?? $recognition);
                }
            }

            // Sharing a page wrapper does not relate a header toggle to a menu
            // in the footer, even when that is the only menu left there.
            if ( $this->isInsideLandmark($navigation, 'footer', 'contentinfo') && ! $this->isInsideLandmark($toggle, 'footer', 'contentinfo') ) {
                continue;
            }

            for ( $container = $toggle->parentNode; $container instanceof DOMElement && 'body' !== strtolower($container->tagName); $container = $container->parentNode ) {
                if ( SourceDom::elementContains($container, $navigation) && $this->isUniqueNavigationInScope($container, $navigation) ) {
                    return array($recognition, $mirror ?? $recognition);
                }
            }

            $scope = NavigationToggleRecognizer::menuToggleScope($toggle);
            if ( 'body' !== strtolower($scope->tagName)
                && SourceDom::elementContains($scope, $navigation)
                && $this->isUniqueNavigationInScope($scope, $navigation) ) {
                return array($recognition, $mirror ?? $recognition);
            }
        }

        return array(null, $mirror);
    }

    /**
     * Whether no width shows the control and none hides the menu: a menu
     * component ships the hamburger its inline layout leaves out. A menu some
     * rule hides as well, or that the control names, opens from a control only
     * a script shows.
     */
    private function belongsToUnusedLayout(DOMElement $control, DOMElement $navigation): bool
    {
        $conditional = $this->styleResolver->conditionalStyle();
        if ( '' !== SourceDom::attr($control, 'aria-controls') ) {
            return false;
        }
        $hidden = false;
        for ( $node = $control; ! $hidden && $node instanceof DOMElement && 'body' !== strtolower($node->tagName); $node = $node->parentNode ) {
            $hidden = $conditional->computesDisplayNoneAtEveryViewport($node);
        }
        for ( $node = $navigation; $hidden && $node instanceof DOMElement && ! SourceDom::isDocumentVariantRoot($node); $node = $node->parentNode ) {
            $displays = $conditional->authorDeclaredValuesAtAnyViewport($node, array( 'display' ))['display'] ?? array();
            $hidden = ! in_array('none', array_map(static fn (string $value): string => CssValueInspector::comparable(CssValueInspector::withoutImportant($value)), $displays), true);
        }

        return $hidden;
    }

    /** @return list<DOMElement> Stable control candidates in source order. */
    private function candidateToggleControls(DOMDocument $document): array
    {
        if (isset($this->toggleCandidates[$document])) return $this->toggleCandidates[$document];
        $candidates = array();
        foreach ($document->getElementsByTagName('*') as $element) {
            if ('collapse' === trim(SourceDom::attr($element, 'data-bs-toggle') ?: SourceDom::attr($element, 'data-toggle'))
                || (!$this->isCapturedDialogControl($element)
                    && null !== $this->toggleRecognizer->recognize($element)?->opener)) {
                $candidates[] = $element;
            }
        }
        return $this->toggleCandidates[$document] = $candidates;
    }

    private function authoredCollapseControlsNavigation(DOMElement $toggle, DOMElement $navigation): bool
    {
        $behavior = trim(SourceDom::attr($toggle, 'data-bs-toggle') ?: SourceDom::attr($toggle, 'data-toggle'));
        if ( 'collapse' !== $behavior || SourceDom::documentVariantRoot($toggle) !== SourceDom::documentVariantRoot($navigation) ) {
            return false;
        }
        $selector = trim(SourceDom::attr($toggle, 'data-bs-target') ?: SourceDom::attr($toggle, 'data-target'));
        if ( ! preg_match('/^([.#])([a-zA-Z_][a-zA-Z0-9_-]*)$/', $selector, $match) ) {
            return false;
        }
        for ( $node = $navigation; $node instanceof DOMElement && 'body' !== strtolower($node->tagName); $node = $node->parentNode ) {
            if ( SourceDom::isDocumentVariantRoot($node) ) {
                break;
            }
            if ( '#' === $match[1] ? $match[2] === SourceDom::attr($node, 'id') : in_array($match[2], preg_split('/\s+/', SourceDom::attr($node, 'class')) ?: array(), true) ) {
                return true;
            }
        }
        return false;
    }

    private function isUniqueNavigationInScope(DOMElement $scope, DOMElement $navigation): bool
    {
        // The scope is walked in document order, so an element nested in an
        // earlier menu is nested in the last outermost menu found: one
        // containment check per element finds the outermost menus, and a
        // second outermost menu already means the navigation is not unique.
        $outermost = null;
        foreach ( $scope->getElementsByTagName('*') as $candidate ) {
            // A list item is one entry of a menu, never a second menu, even
            // when its class reads as navigation on its own (a drawer's
            // `li.nav-item` rows repeating the links).
            if ( ! $candidate instanceof DOMElement || 'li' === strtolower($candidate->tagName) ) {
                continue;
            }
            if ( null !== $outermost ) {
                ++$this->navigationScopeContainmentChecks;
                if ( SourceDom::elementContains($outermost, $candidate) ) {
                    continue;
                }
            }
            if ( ! $this->ownsCoreNavigation($candidate) ) {
                continue;
            }
            if ( null !== $outermost ) {
                return false;
            }
            $outermost = $candidate;
        }

        return null !== $outermost
            && ( $outermost->isSameNode($navigation)
                || SourceDom::elementContains($outermost, $navigation)
                || SourceDom::elementContains($navigation, $outermost) );
    }

    public function hasEquivalentSourceNavigationVariant(DOMElement $navigation): bool
    {
        return null !== $this->equivalentSourceNavigationVariant($navigation);
    }

    /**
     * An expanded list is content, not evidence of a hamburger.
     *
     * @return array{source: DOMElement, breakpoint: float}|null
     */
    public function expandedMobileNavigation(DOMElement $navigation, bool $mirror = false): ?array
    {
        $candidate = $this->equivalentSourceNavigationVariant($navigation);
        if ( ! $candidate instanceof DOMElement || null !== $this->associatedToggles($navigation)[(int) $mirror]
            || null !== $this->associatedToggles($candidate)[(int) $mirror]
            || ! in_array(strtolower($candidate->tagName), array('ul', 'ol'), true) ) {
            return null;
        }
        $boundary = $this->collapseBoundary($navigation, $candidate);
        if ( null === $boundary ) return null;
        for ( $node = $candidate; $node instanceof DOMElement; $node = $node->parentNode ) {
            $values = $this->styleResolver->authorViewport->atViewport($node, array('display', 'visibility', 'opacity'), $boundary);
            if ( 'none' === CssValueInspector::comparable($values['display'] ?? '')
                || in_array(CssValueInspector::comparable($values['visibility'] ?? ''), array('hidden', 'collapse'), true)
                || '0' === CssValueInspector::comparable($values['opacity'] ?? '') ) return null;
        }
        return array('source' => $candidate, 'breakpoint' => $boundary);
    }

    private function equivalentSourceNavigationVariant(DOMElement $navigation): ?DOMElement
    {
        if ( ! $this->equivalentNavigationVariants->offsetExists($navigation) ) {
            ++$this->navigationVariantEvaluations;
            $this->equivalentNavigationVariants[$navigation] = $this->findEquivalentSourceNavigationVariant($navigation);
        }
        return $this->equivalentNavigationVariants[$navigation];
    }

    private function findEquivalentSourceNavigationVariant(DOMElement $navigation): ?DOMElement
    {
        $document = $navigation->ownerDocument;
        if ( ! $document instanceof DOMDocument ) {
            return null;
        }

        $navigationRoot = $this->navigationLandmarkAncestor($navigation) ?? $navigation;
        // A native details disclosure owns its summary and panel navigation.
        // It remains an independent mobile surface, rather than evidence that a
        // sibling desktop navigation should be replaced by Core's overlay toggle.
        // So does an adopted resting dialog panel: its trigger survives and
        // opens that copy, so the inline menu collapses where the source does.
        if ( $this->isInsideNativeDisclosure($navigationRoot) || $this->isInsideAdoptedRestingPanel($navigationRoot) ) {
            return null;
        }
        $signature = $this->sourceNavigationSignature($navigationRoot);
        if ( '' === $signature ) {
            return null;
        }
        if ( $this->hasNativeDisclosureNavigation($document, $signature) ) {
            return null;
        }

        $variantRoot = SourceDom::documentVariantRoot($navigationRoot);
        foreach ( $document->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement
                || $candidate->isSameNode($navigationRoot)
                || SourceDom::documentVariantRoot($candidate) !== $variantRoot
                || $this->session->navigationProjectionState()->isInsideSuppressed($candidate)
                || $this->isInsideNativeDisclosure($candidate)
                || $this->isInsideAdoptedRestingPanel($candidate)
                || SourceDom::elementContains($navigationRoot, $candidate)
                || SourceDom::elementContains($candidate, $navigationRoot)
            ) {
                continue;
            }
            // Only a menu with the same links can be a counterpart. Check
            // that before resolving visibility styles on an unrelated node.
            if ( $signature === $this->sourceNavigationSignature($candidate)
                && $this->isEquivalentNavigationVariantCandidate($candidate)
                && ! $this->neverShowTogether($navigationRoot, $candidate)
                && ($this->hasMobileNavigationSignal($navigationRoot)
                    || ($this->hasMobileNavigationSignal($candidate) && ! $this->isContentNavigationBesideChromeVariant($navigationRoot, $candidate)))
                && (null === $variantRoot || $this->hasMenuVisibilityEvidence($navigationRoot) || $this->hasMenuVisibilityEvidence($candidate))
            ) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Whether no captured device shows both menus. The device then decides
     * which one appears, so neither is what the other collapses into on a
     * narrow screen.
     */
    private function neverShowTogether(DOMElement $navigation, DOMElement $candidate): bool
    {
        return array() === DeviceDocumentCopies::devicesShowing($candidate, DeviceDocumentCopies::devicesShowing($navigation, EngineMarker::CORE_VIEWPORTS));
    }

    /**
     * A nav in the page's main content or footer is not the desktop half of a
     * drawer outside that landmark. It is a menu of its own that shares
     * destinations with the drawer, and it stays inline on phones.
     */
    private function isContentNavigationBesideChromeVariant(DOMElement $navigation, DOMElement $mobileVariant): bool
    {
        foreach ( array('main' => 'main', 'footer' => 'contentinfo') as $tag => $role ) {
            if ( $this->isInsideLandmark($navigation, $tag, $role) && ! $this->isInsideLandmark($mobileVariant, $tag, $role) ) {
                return true;
            }
        }

        return false;
    }

    private function isInsideLandmark(DOMElement $element, string $tag, string $role): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $tag === strtolower($node->tagName) || ( $role === SourceDom::role($node) && '' !== ShellLandmarkPolicy::elementLandmarkKind($node) ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A collapsed counterpart need not be a <nav> landmark. Builders commonly
     * emit the desktop list and its overlay copy as signaled containers
     * (`div.nav`, `ul.menu`, a drawer whose class names the collapsed surface).
     */
    public function isEquivalentNavigationVariantCandidate(DOMElement $element): bool
    {
        // A branch inherits its mobile menu's signal, but is not a device
        // counterpart of an independent navigation with the same links.
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'li' === strtolower($node->tagName) ) {
                return false;
            }
        }
        if ( $this->isNavigationMenuCandidate($element) ) {
            return true;
        }
        if ( $this->hasMobileNavigationSignal($element) ) {
            return true;
        }

        $identity = strtolower(trim(SourceDom::attr($element, 'id') . ' ' . SourceDom::attr($element, 'class') . ' ' . SourceDom::attr($element, 'role')));

        return 1 === preg_match('/(?:^|[\s_-])(?:nav|navbar|navigation|menu)(?:$|[\s_-])/', $identity);
    }

    private function hasNativeDisclosureNavigation(DOMDocument $document, string $signature): bool
    {
        foreach ( $document->getElementsByTagName('details') as $disclosure ) {
            if ( ! $disclosure instanceof DOMElement || ! $this->isNativeDisclosureWithPanel($disclosure) ) {
                continue;
            }

            foreach ( $disclosure->getElementsByTagName('nav') as $candidate ) {
                if ( $candidate instanceof DOMElement && $signature === $this->sourceNavigationSignature($candidate) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isInsideNativeDisclosure(DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( 'details' === strtolower($node->tagName) && $this->isNativeDisclosureWithPanel($node) ) {
                return true;
            }
        }

        return false;
    }

    private function hasMobileNavigationSignal(DOMElement $element): bool
    {
        if ( ! $this->mobileNavigationSignals->offsetExists($element) ) {
            ++$this->mobileNavigationSignalEvaluations;
            $this->mobileNavigationSignals[$element] = $this->computeMobileNavigationSignal($element);
        }
        return $this->mobileNavigationSignals[$element];
    }

    private function computeMobileNavigationSignal(DOMElement $element): bool
    {
        // Device-document names describe the whole capture, not a collapsed
        // menu. A document variant needs its own hidden menu as evidence.
        if ( null !== SourceDom::documentVariantRoot($element) && $this->hasMenuVisibilityEvidence($element) ) {
            return true;
        }
        for ( $node = $element; $node instanceof DOMElement && 'body' !== strtolower($node->tagName); $node = $node->parentNode ) {
            if ( SourceDom::isDocumentVariantRoot($node) ) {
                break;
            }
            $identity = strtolower(trim(SourceDom::attr($node, 'id') . ' ' . SourceDom::attr($node, 'class') . ' ' . SourceDom::attr($node, 'aria-label')));
            $identity = preg_replace('/' . preg_quote(CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX, '/') . '[a-z0-9_-]+/', '', $identity) ?? $identity;
            if ( preg_match('/(?:^|[\s_-])(?:mobile|drawer|offcanvas|overlay|menu-panel|nav-panel)(?:$|[\s_-])/', $identity) ) {
                return true;
            }
        }

        return false;
    }

    private function hasMenuVisibilityEvidence(DOMElement $element): bool
    {
        if ( ! $this->menuVisibilityEvidence->offsetExists($element) ) {
            ++$this->menuVisibilityEvidenceEvaluations;
            $this->menuVisibilityEvidence[$element] = $this->computeMenuVisibilityEvidence($element);
        }
        return $this->menuVisibilityEvidence[$element];
    }

    private function computeMenuVisibilityEvidence(DOMElement $element): bool
    {
        if ( 'body' === strtolower($element->tagName) || SourceDom::isDocumentVariantRoot($element) ) {
            return false;
        }
        if ( $this->sourceElementIsHidden($element) ) {
            return true;
        }
        foreach ( $this->styleResolver->conditionalStyle()->declaredPresentation($element, 'display')->conditional() as $value ) {
            if ( 'none' === CssValueInspector::comparable($value) ) {
                return true;
            }
        }
        // Siblings share their ancestors' answer: read each ancestor once.
        return $element->parentNode instanceof DOMElement && $this->hasMenuVisibilityEvidence($element->parentNode);
    }

    private function navigationLandmarkAncestor(DOMElement $element): ?DOMElement
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $this->isNavigationLandmark($node) ) {
                return $node;
            }
        }

        return null;
    }

    private function sourceNavigationSignature(DOMElement $navigation): string
    {
        $links = array();
        foreach ( $navigation->getElementsByTagName('a') as $anchor ) {
            if ( $anchor instanceof DOMElement
                && '' !== trim($anchor->textContent ?? '')
                && SourceDom::navigatesToDestination($anchor)
            ) {
                $links[] = strtolower(trim($anchor->textContent ?? '')) . '|' . trim(SourceDom::attr($anchor, 'href'));
            }
        }

        return 2 > count($links) ? '' : implode("\n", $links);
    }

    /**
     * A hash (or empty) anchor whose accessible name is a menu control, not a
     * destination. Builders emit this instead of <button> / <a role="button">.
     * Used only for overlay projection, never for dropping the control as
     * redundant chrome — without a hidden panel the source trigger is still
     * the visible MENU label.
     */
    public function isHashAnchorMenuProjection(DOMElement $element): bool
    {
        return ! $this->isMirrorControl($element) && ($this->toggleRecognizer->recognize($element)?->hashAnchor ?? false);
    }

    /** @var SplObjectStorage<DOMElement, SplObjectStorage<DOMElement, float|null>> */
    private SplObjectStorage $collapseBoundaries;

    public function collapseBoundary(DOMElement $navigation, DOMElement $toggle): ?float
    {
        $boundaries = $this->collapseBoundaries[$navigation] ?? new SplObjectStorage();
        if ( ! $boundaries->offsetExists($toggle) ) {
            $boundaries[$toggle] = $this->measureCollapseBoundary($navigation, $toggle);
            $this->collapseBoundaries[$navigation] = $boundaries;
        }
        return $boundaries[$toggle];
    }

    /**
     * The viewport width (px) at and below which the source collapses this
     * navigation behind its toggle, or null when the author stylesheet states
     * no such boundary.
     *
     * core/navigation switches its native overlay at a fixed 600px. A source
     * that hides its menu and shows the toggle below a wider boundary — a
     * `max-width:1300px` query setting the menu to `display:none`, or a
     * mobile-first menu that stays `display:none` until a `min-width` query
     * shows it — needs that boundary carried into the generated support CSS,
     * or the result renders wrong between 600px and the source boundary.
     *
     * The evidence is the author's own media-conditional `display`, read on
     * the menu side and on the toggle side separately. The menu side is every
     * element on the path from each menu link up to, but excluding, the first
     * ancestor that also holds the toggle (a wrapper that holds both cannot
     * be what collapses one behind the other); the menu reads hidden at a
     * width when every link has some element on its path set to `none`. The
     * toggle side includes its ancestors up to the document body (or a
     * captured document variant root): a shared mobile-layout wrapper can
     * hide both the toggle and its closed panel above the source breakpoint.
     * Every width those queries name is a candidate, and the boundary is the
     * widest candidate at which the menu reads hidden while it reads visible
     * one pixel wider. When the menu's `display` never
     * switches (a panel hidden by a transform, a clip or an off-canvas
     * offset), the toggle's own visibility is the fallback: the widest width
     * at which the toggle shows but is gone one pixel wider.
     *
     * Only width media queries can yield a boundary. A `print`-only or
     * `prefers-*`-only hide names no width and leaves the result null, as
     * does a menu hidden or shown at every width.
     */
    private function measureCollapseBoundary(DOMElement $navigation, DOMElement $toggle): ?float
    {
        $menuLinks = array();
        foreach ( $navigation->getElementsByTagName('a') as $anchor ) {
            if ( $anchor instanceof DOMElement
                && $anchor->hasAttribute('href')
                && ! $anchor->isSameNode($toggle)
                && ! SourceDom::elementContains($anchor, $toggle)
                && ! SourceDom::elementContains($toggle, $anchor) ) {
                $menuLinks[] = $anchor;
            }
        }
        if ( array() === $menuLinks ) {
            $menuLinks[] = $navigation;
        }

        $displays = array();
        $displayOf = function (DOMElement $element) use (&$displays): DeclaredPresentation {
            $id = spl_object_id($element);
            if ( ! isset($displays[ $id ]) ) {
                $displays[ $id ] = $this->styleResolver->conditionalStyle()->declaredPresentation($element, 'display');
            }

            return $displays[ $id ];
        };
        // A captured document variant root switches the whole document by
        // width; that switch is the route's, not this navigation's, so the
        // walk stops there like the body (as the default-viewport reading
        // does). Otherwise one header reads a different boundary on each
        // route the capture split at a different width.
        $pathAbove = static function (DOMElement $start, callable $stop): array {
            $path = array();
            for ( $node = $start; $node instanceof DOMElement; $node = $node->parentNode ) {
                if ( in_array(strtolower($node->tagName), array( 'body', 'html' ), true) || SourceDom::isDocumentVariantRoot($node) || $stop($node) ) {
                    break;
                }
                $path[] = $node;
            }

            return $path;
        };

        $menuPaths = array();
        foreach ( $menuLinks as $link ) {
            $menuPaths[] = $pathAbove($link, static fn (DOMElement $node): bool => SourceDom::elementContains($node, $toggle) || $node->isSameNode($toggle));
        }
        // Unlike the menu path, the fallback tests the opener's effective
        // visibility, including a shared responsive layout wrapper. Do not
        // add that wrapper to the menu paths: hiding both is not evidence
        // that an inline menu collapses behind its toggle.
        $togglePath = $pathAbove($toggle, static fn (DOMElement $node): bool => false);

        $candidates = array();
        foreach ( array_merge(array_merge(array(), ...$menuPaths), $togglePath) as $element ) {
            // A display read through custom properties switches wherever the
            // author switches those properties, not only where `display` is
            // itself declared under a query.
            $stacks = $displayOf($element)->conditionStacks();
            $declared = implode(';', array_merge(array( $displayOf($element)->base() ), array_values($displayOf($element)->conditional())));
            if ( str_contains($declared, 'var(') ) {
                array_push($stacks, ...$this->styleResolver->customProperties->conditionStacks($declared));
            }
            foreach ( $stacks as $stack ) {
                foreach ( $stack as $condition ) {
                    if ( 1 !== preg_match('/^@media\b/i', trim($condition)) ) {
                        continue;
                    }
                    if ( preg_match_all('/(\d*\.?\d+)\s*(px|r?em)\b/i', $condition, $matches, PREG_SET_ORDER) ) {
                        foreach ( $matches as $match ) {
                            $px = (float) $match[1] * ( 'px' === strtolower($match[2]) ? 1.0 : 16.0 );
                            $candidates[] = $px;
                            $candidates[] = $px - 1.0;
                        }
                    }
                }
            }
        }
        if ( array() === $candidates ) {
            return null;
        }
        $candidates = array_values(array_unique(array_filter($candidates, static fn (float $px): bool => 0.0 < $px)));
        rsort($candidates);

        $hiddenAt = function (array $path, float $width) use ($displayOf): bool {
            foreach ( $path as $element ) {
                $value = $displayOf($element)->resolvedValueWhere(
                    fn (array $conditions): bool => $this->styleResolver->cascade->conditionsApplyAtViewport($conditions, $width)
                );
                $value = $this->styleResolver->customProperties->resolveAtViewport(CssValueInspector::withoutImportant(trim($value)), $element, $width);
                if ( 'none' === strtolower(trim($value)) ) {
                    return true;
                }
            }

            return false;
        };
        $menuHiddenAt = static function (float $width) use ($menuPaths, $hiddenAt): bool {
            foreach ( $menuPaths as $path ) {
                if ( ! $hiddenAt($path, $width) ) {
                    return false;
                }
            }

            return true;
        };

        $isMenuBoundary = static fn (float $width): bool => $menuHiddenAt($width) && ! $menuHiddenAt($width + 1.0);
        $isToggleBoundary = fn (float $width): bool => ! $hiddenAt($togglePath, $width) && $hiddenAt($togglePath, $width + 1.0);

        // Where the toggle still shows above the menu's own display switch, the
        // source hides that menu another way (off-canvas, a transform) across
        // the gap, so the collapse reaches the toggle's boundary.
        $menuBoundary = $this->lowestBoundaryWithinPixel($candidates, $isMenuBoundary);
        $toggleBoundary = $this->lowestBoundaryWithinPixel($candidates, $isToggleBoundary);

        return null === $menuBoundary || null === $toggleBoundary ? $menuBoundary ?? $toggleBoundary : max($menuBoundary, $toggleBoundary);
    }

    /**
     * The widest candidate satisfying the test, lowered to the narrowest
     * satisfying candidate less than 1px below it. A rule that applies on only
     * some routes (a current-item state) adds a fractional candidate beside the
     * shared boundary; both name the same switch, so the boundary stays the
     * same for every route rendering the same menu.
     *
     * @param array<int, float> $candidates Descending widths.
     */
    private function lowestBoundaryWithinPixel(array $candidates, callable $isBoundary): ?float
    {
        $found = null;
        $widest = null;
        foreach ( $candidates as $width ) {
            if ( null !== $widest && $widest - $width >= 1.0 ) {
                break;
            }
            if ( $isBoundary($width) ) {
                $widest ??= $width;
                $found = $width;
            }
        }

        return $found;
    }

    public function hasDefaultViewportVisibleNavigationTwin(DOMElement $control): bool
    {
        $navigation = $this->projectedNavigationTargetForControl($control);
        if ( ! $navigation instanceof DOMElement ) {
            return false;
        }

        $signature = $this->sourceNavigationSignature($navigation);
        if ( '' === $signature ) {
            return false;
        }

        $root = $this->documentVariantRoot($control);
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement
                || $candidate->isSameNode($navigation)
                || SourceDom::elementContains($candidate, $control)
                || SourceDom::elementContains($control, $candidate)
                || ! $this->isAssociatedNavigationTarget($candidate)
                || $signature !== $this->sourceNavigationSignature($candidate)
                || $this->isHiddenAtDefaultViewport($candidate) ) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Whether the element is hidden at the desktop reference viewport.
     *
     * Display, visibility and opacity are read through the resolved cascade,
     * media-conditional rules included, so a mobile-first `md:hidden` toggle
     * reads hidden and a `hidden md:flex` menu reads visible. Reading only
     * unconditional declarations inverted both. Capture disclosure styles and
     * capture-stamped hidden describe runtime state, not author visibility.
     */
    public function isHiddenAtDefaultViewport(DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( SourceDom::isDocumentVariantRoot($node) || in_array(strtolower($node->tagName), array( 'body', 'html' ), true) ) {
                break;
            }
            $declarations = $this->styleResolver->authorViewport->reference($node, array('display', 'visibility', 'opacity'), true);
            $display = CssValueInspector::comparable($this->styleResolver->customProperties->resolveAtViewport((string) ($declarations['display'] ?? ''), $node, StyleResolver::DESKTOP_REFERENCE_WIDTH));
            $visibility = CssValueInspector::declared($declarations, 'visibility');
            $opacity = CssValueInspector::declared($declarations, 'opacity');
            if ( $this->sourceElementIsHiddenByMarkup($node, $display, true)
                || 'none' === $display
                || in_array($visibility, array('hidden', 'collapse'), true)
                || (is_numeric($opacity) && 0.0 === (float) $opacity) ) {
                return true;
            }
        }

        return false;
    }



    /**
     * Whether an element is a navigation menu the toggle can be bound to: a
     * structural/semantic navigation menu candidate (nav landmark or signaled
     * list), or any container that converts to core/navigation (e.g. a signaled
     * direct-anchor menu div).
     */
    public function isAssociatedNavigationTarget(DOMElement $element): bool
    {
        return $this->isNavigationMenuCandidate($element) || $this->convertsToCoreNavigation($element);
    }

    private function isNavigationLandmark(DOMElement $element): bool
    {
        return 'nav' === strtolower($element->tagName) || 'navigation' === strtolower(SourceDom::attr($element, 'role'));
    }

    public function isNavigationMenuCandidate(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( 'nav' === $tagName || 'navigation' === strtolower(SourceDom::attr($element, 'role')) ) {
            return true;
        }

        return in_array($tagName, array( 'ul', 'ol' ), true) && SourceDom::hasSourceNavigationSignal($element);
    }

    public function convertsToCoreNavigation(DOMElement $element): bool
    {
        return 'navigation' === $this->coreNavigationRecognition($element);
    }

    /**
     * Whether the element's menu is emitted as core/navigation, either by the
     * element itself or, for a landmark whose box the recognizer keeps apart
     * from its list (split landmark ownership), by the single core/navigation
     * inside the landmark's carrier group. Either way that one navigation is
     * the menu a sibling toggle opens, so toggle ownership counts the
     * landmark as that navigation.
     */
    public function ownsCoreNavigation(DOMElement $element): bool
    {
        return '' !== $this->coreNavigationRecognition($element);
    }

    /** Whether the element is a landmark kept as the carrier group around its own core/navigation. */
    public function isNavigationCarrier(DOMElement $element): bool
    {
        return 'carrier' === $this->coreNavigationRecognition($element);
    }

    private function coreNavigationRecognition(DOMElement $element): string
    {
        if ( $this->coreNavigationRecognitions->offsetExists($element) ) {
            return $this->coreNavigationRecognitions[$element];
        }

        ++$this->coreNavigationRecognitionExecutions;
        $navigation = $this->context->patternRecognizers()->firstMatch(
            $element,
            $this->context->probePatternContext(),
            array( \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPattern::class )
        );
        $block = null === $navigation ? array() : $navigation->block();

        return $this->coreNavigationRecognitions[$element] = match (true) {
            'core/navigation' === ($block['blockName'] ?? '') => 'navigation',
            $this->isLandmarkNavigationCarrier($element, $block) => 'carrier',
            default => '',
        };
    }

    /** @param array<string, mixed> $block */
    private function isLandmarkNavigationCarrier(DOMElement $element, array $block): bool
    {
        $innerBlocks = ArrayField::array($block, 'innerBlocks');

        return $this->isNavigationLandmark($element)
            && 'core/group' === ($block['blockName'] ?? '')
            && strtolower($element->tagName) === strtolower((string) ($block['attrs']['tagName'] ?? ''))
            && 1 === count(array_filter($innerBlocks, static fn (array $child): bool => 'core/navigation' === ($child['blockName'] ?? '')))
            && 'core/navigation' === ($innerBlocks[0]['blockName'] ?? '')
            && array() === array_filter(array_slice($innerBlocks, 1), static fn (array $child): bool => ! in_array($child['blockName'] ?? '', array( 'core/button', 'core/buttons' ), true));
    }

}
