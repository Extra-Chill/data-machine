<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedMenuDialogFold;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationModel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleRecognition;
use Closure;
use DOMElement;
use SplObjectStorage;

/**
 * Per-transform navigation projection relationships.
 *
 * Records which source control projects which navigation, which source nodes
 * the projection suppresses, and which controls are implicit dialog triggers.
 *
 * Keys are `DOMElement::getNodePath()` values such as
 * `/html/body/div[1]/button[1]`, which are only meaningful within the document
 * they came from and collide freely across documents. Holding this state for
 * the duration of a single transform is therefore a correctness requirement,
 * not a housekeeping preference.
 */
final class NavigationProjectionState
{
    /** @var array<string, DOMElement> */
    private array $targetsByControlPath = array();

    /** @var array<string, true> */
    private array $suppressedPaths = array();

    /** @var array<string, true> */
    private array $implicitDialogControlPaths = array();

    /** @var array<string, CapturedMenuDialogFold> menu row path => the captured menu dialog it absorbs */
    private array $foldsByRowPath = array();

    /** @var array<string, CapturedMenuDialogFold> hamburger path => the fold it opens */
    private array $foldsByTriggerPath = array();

    /** @var array<string, DOMElement|null> toggle path => the captured panel the mirror replaces, if the page has one */
    private array $mirrorPanelsByControlPath = array();

    /** @var SplObjectStorage<DOMElement, true> Captured menu panels Core's overlay replaces outright. */
    private SplObjectStorage $replacedMenuPanels;

    private bool $buildingMirror = false;

    /** @var SplObjectStorage<DOMElement, NavigationModel> */
    private SplObjectStorage $models;

    /** @var (Closure(DOMElement): NavigationModel)|null */
    private ?Closure $buildModel = null;

    /** @var SplObjectStorage<DOMElement, array<string, DOMElement>> */
    private SplObjectStorage $controlsByRoot;

    /** @var SplObjectStorage<DOMElement, DOMElement> */
    private SplObjectStorage $panelsByRoot;

    public function __construct()
    {
        $this->forgetModels();
        $this->controlsByRoot = new SplObjectStorage();
        $this->panelsByRoot = new SplObjectStorage();
        $this->replacedMenuPanels = new SplObjectStorage();
    }

    /**
     * Core's overlay replaces this panel, so its scrim, focus guards, painted
     * sheet and close button are not menu content. A panel that stays a dialog
     * still needs all of them.
     */
    public function replaceMenuPanel(DOMElement $panel, bool $replaced = true): void
    {
        if ( $replaced ) {
            $this->replacedMenuPanels[$panel] = true;
        } else {
            $this->replacedMenuPanels->offsetUnset($panel);
        }
    }

    public function isInsideReplacedMenuPanel(DOMElement $element): bool
    {
        if ( 0 === count($this->replacedMenuPanels) ) {
            return false;
        }
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $this->replacedMenuPanels->offsetExists($node) ) {
                return true;
            }
        }

        return false;
    }

    /** @param Closure(DOMElement): NavigationModel $buildModel */
    public function installModelBuilder(Closure $buildModel): void
    {
        $this->buildModel = $buildModel;
    }

    public function forgetModels(): void
    {
        $this->models = new SplObjectStorage();
    }

    /** Probe contexts do not install a builder. Conversion reads share one snapshot per root. */
    public function model(DOMElement $root): ?NavigationModel
    {
        if ( null === $this->buildModel ) {
            return null;
        }
        if ( ! $this->models->offsetExists($root) ) {
            $this->models[$root] = ($this->buildModel)($root);
        }
        return $this->models[$root];
    }

    public function currentToggle(DOMElement $root): ?NavigationToggleRecognition
    {
        $model = $this->model($root);
        return $this->buildingMirror ? $model?->mirrorToggle : $model?->toggle;
    }

    public function currentCollapseBreakpoint(DOMElement $root): ?float
    {
        $model = $this->model($root);
        return $this->buildingMirror ? $model?->mirrorToggleBreakpoint : $model?->collapseBreakpoint;
    }

    /** @return 'never'|'mobile'|'always' */
    public function currentOverlayMode(DOMElement $root): string
    {
        $model = $this->model($root);
        return ($this->buildingMirror ? $model?->mirrorOverlayMode : $model?->overlayMode) ?? 'never';
    }

    /** @return list<DOMElement> */
    public function currentPanelBoxes(DOMElement $root): array
    {
        $model = $this->model($root);
        return ($this->buildingMirror ? $model?->mirrorPanelBoxes : $model?->controlledPanelBoxes) ?? array();
    }

    /** @return array<string, DOMElement> */
    public function controlsForRoot(DOMElement $root): array
    {
        return $this->controlsByRoot[$root] ?? array();
    }

    public function projectedPanelForRoot(DOMElement $root): ?DOMElement
    {
        return $this->panelsByRoot[$root] ?? null;
    }

    public function hasProjection(): bool
    {
        return array() !== $this->targetsByControlPath;
    }

    public function hasTargetForControl(DOMElement $control): bool
    {
        return isset($this->targetsByControlPath[$control->getNodePath()]);
    }

    public function targetForControl(DOMElement $control): ?DOMElement
    {
        return $this->targetsByControlPath[$control->getNodePath()] ?? null;
    }

    public function projectTarget(DOMElement $control, DOMElement $navigation, ?DOMElement $panel = null): void
    {
        $path = $control->getNodePath() ?? '';
        $this->targetsByControlPath[$path] = $navigation;
        $controls = $this->controlsByRoot[$navigation] ?? array();
        $controls[$path] = $control;
        $this->controlsByRoot[$navigation] = $controls;
        if ( null !== $panel ) {
            $this->panelsByRoot[$navigation] = $panel;
        }
    }

    /**
     * A toggle whose row swaps with a separate row of links keeps those links
     * in place and gets its own navigation in its slot.
     */
    public function projectMirror(DOMElement $control, DOMElement $navigation, ?DOMElement $panel = null): void
    {
        $this->projectTarget($control, $navigation);
        $this->mirrorPanelsByControlPath[$control->getNodePath()] = $panel;
        if ( null !== $panel ) {
            $this->suppress($panel);
        }
    }

    public function mirrorPanel(DOMElement $control): ?DOMElement
    {
        return $this->mirrorPanelsByControlPath[$control->getNodePath()] ?? null;
    }

    public function isMirrorControl(DOMElement $control): bool
    {
        return array_key_exists($control->getNodePath(), $this->mirrorPanelsByControlPath);
    }

    /** Whether the navigation for a mirror control's slot is being built right now. */
    public function isBuildingMirror(): bool
    {
        return $this->buildingMirror;
    }

    public function setBuildingMirror(bool $building): void
    {
        $this->buildingMirror = $building;
    }

    public function suppress(DOMElement $element): void
    {
        $this->suppressedPaths[$element->getNodePath()] = true;
    }

    public function isSuppressed(DOMElement $element): bool
    {
        return isset($this->suppressedPaths[$element->getNodePath()]);
    }

    /**
     * Whether the element or one of its ancestors is suppressed. An
     * ancestor's node path is a prefix of the element's, so one path answers
     * for the whole chain; building a path costs its depth again.
     */
    public function isInsideSuppressed(DOMElement $element): bool
    {
        if ( array() === $this->suppressedPaths ) {
            return false;
        }
        for ( $path = (string) $element->getNodePath(); '' !== $path; $path = substr($path, 0, (int) strrpos($path, '/')) ) {
            if ( isset($this->suppressedPaths[$path]) ) {
                return true;
            }
        }
        return false;
    }

    public function markImplicitDialogControl(DOMElement $control): void
    {
        $this->implicitDialogControlPaths[$control->getNodePath()] = true;
    }

    public function isImplicitDialogControl(DOMElement $control): bool
    {
        return isset($this->implicitDialogControlPaths[$control->getNodePath()]);
    }

    public function foldMenuDialog(CapturedMenuDialogFold $fold): void
    {
        $this->foldsByRowPath[$fold->row->getNodePath()] = $fold;
        foreach ( $fold->triggers as $trigger ) {
            $this->foldsByTriggerPath[$trigger->getNodePath()] = $fold;
        }
        foreach ( $fold->suppressed as $element ) {
            $this->suppress($element);
        }
    }

    public function foldForRow(DOMElement $row): ?CapturedMenuDialogFold
    {
        return $this->foldsByRowPath[$row->getNodePath()] ?? null;
    }

    public function foldForTrigger(DOMElement $trigger): ?CapturedMenuDialogFold
    {
        return $this->foldsByTriggerPath[$trigger->getNodePath()] ?? null;
    }

    /** Give the dialog and hamburger back to the output when the row could not absorb them. */
    public function releaseFold(CapturedMenuDialogFold $fold): void
    {
        unset($this->foldsByRowPath[$fold->row->getNodePath()]);
        foreach ( $fold->triggers as $trigger ) {
            unset($this->foldsByTriggerPath[$trigger->getNodePath()]);
        }
        foreach ( $fold->suppressed as $element ) {
            unset($this->suppressedPaths[$element->getNodePath()]);
        }
    }
}
