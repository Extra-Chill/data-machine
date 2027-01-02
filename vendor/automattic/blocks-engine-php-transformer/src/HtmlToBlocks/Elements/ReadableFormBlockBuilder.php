<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredInputBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorLayoutOwnership;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormControlTopologyBuilder;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Closure;
use DOMElement;
use WeakMap;

/**
 * Builds the readable static block representation of a form.
 *
 * The tree doubles as the provider substitution input (`readable_blocks`).
 * Each block that stands for a form field carries top-level annotations,
 * never attrs, which page provenance resolution strips before serialization:
 *
 * - `form_control_index`: the control's position in the finding's `controls[]`.
 * - `form_field`: the field a provider places its field block at. `kind` is
 *   `control` on a control block, or `group` on the block of a `<fieldset>`.
 *   `label` is the field's label (a group's legend) as inline rich text,
 *   links and emphasis kept.
 * - `_form_field_box`: a control's field box, the label and wrappers holding
 *   only that control and its label, as an empty layout shell carrying their
 *   presentation. It ends at the frame that holds the caption: the control's
 *   label, or the outermost exclusive frame containing both caption and
 *   control. The finding encloses the control in it, so a provider that
 *   swaps its field in for the control keeps the field's box.
 * - `_form_control_box`: a control's own frames, the exclusive wrappers
 *   between that caption level and the control, with the same shell shape.
 *   The finding encloses the control in them inside the field box, marking
 *   that shell `form_control_box` with the control's index, so a provider
 *   rendering caption and control can present these frames around (or onto)
 *   its control rather than around its caption. In a form no provider takes
 *   the frames are ordinary containers: nested empty groups, unmarked.
 * - `_form_legend`: marks the block a legend lowered to on the page, so the
 *   finding can state the legend once, as its group's label.
 */
final class ReadableFormBlockBuilder
{
    /** @var array<string, mixed>|null */
    private ?array $layoutGraph = null;

    /** @var array<string, int> */
    private array $controlIndices = array();

    /** @var array<string, DOMElement> Native controls keyed by their presentation node paths. */
    private array $presentedControls = array();

    private ?DOMElement $form = null;

    /**
     * Whether a provider can take the current form's fields
     * ({@see FormDispatcher::hostRenderedClasses()}). A control box is that
     * provider's transport; in a form no provider takes, it is an ordinary
     * container.
     */
    private bool $providerSlot = true;

    /** @var list<DOMElement> */
    private array $controlElements = array();

    /** @var array<string, true> Node paths of the labels that name a control. */
    private array $controlLabels = array();

    /** @var array<string, true> Node paths of inline elements carried by inferred captions. */
    private array $inferredLabelCopy = array();

    /** @var array<string, true> Node paths of trap-owned labels and field containers. */
    private array $honeypotCopy = array();

    /** @var array<int, list<DOMElement>> Each control's field box frames the tree has not shelled yet. */
    private array $fieldBoxes = array();

    /** @var array<int, list<DOMElement>> Each control's own frames, between its caption level and the control. */
    private array $controlBoxes = array();

    /** @var array<string, list<array<string, mixed>>> Flow content lowered ahead of its walk position, keyed by node path. */
    private array $flowBlocks = array();

    /**
     * Whole-form facts for the forms the current build reads, keyed by form.
     * Scoped to one build, which already fixes the form's control inventory,
     * so no later build of a changed form can read them.
     *
     * @var WeakMap<DOMElement, FormFacts>|null
     */
    private ?WeakMap $formFacts = null;

    /** @var array<int, array{element: DOMElement, count: int}> How many inventory controls each ancestor contains, keyed by object id. */
    private array $containedControls = array();

    /**
     * @param Closure(DOMElement): array<string, mixed>                                                     $cssOwnedGroupAttributes
     * @param Closure(list<DOMElement>, list<array<string, mixed>>, DOMElement): array<string, mixed>       $layoutShellBlockForElements
     * @param Closure(list<DOMElement>): (array<string, mixed>|null)                                        $fieldBoxShell
     * @param (Closure(DOMElement, array<string, mixed>): (array<string, mixed>|null))|null                 $foldedForm
     */
    public function __construct(
        private readonly FormControlMetadataBuilder $metadataBuilder,
        private readonly ReadableFormControlBlockConverter $controlBlockConverter,
        private readonly FormRuntimeIslandRecorder $runtimeIslandRecorder,
        private readonly RuntimeDomTargets $runtimeDomTargets,
        private readonly Closure $cssOwnedGroupAttributes,
        private readonly AuthorLayoutOwnership $authorLayoutOwnership,
        private readonly ElementPresentationResolver $presentationResolver,
        private readonly SourceBlockCreator $createBlock,
        private readonly Closure $layoutShellBlockForElements,
        private readonly Closure $fieldBoxShell,
        private readonly HtmlTransformerSession $session,
        private readonly ?PatternTreeConverter $flowTree = null,
        private readonly ?RenderNeutralElements $renderNeutral = null,
        private readonly ?StandaloneBreakLowering $standaloneBreaks = null,
        private readonly ?Closure $foldedForm = null
    ) {
    }

    private function presentationAttributes(DOMElement $element): array
    {
        return $this->authorLayoutOwnership->isAuthorOwnedLayout($element)
            ? ($this->cssOwnedGroupAttributes)($element) : $this->presentationResolver->presentationAttributes($element);
    }

    private static int $builds = 0;

    /**
     * Readable form builds that read a form's controls, since process start;
     * observable for tests. A form dispatch builds each form's readable block
     * at most once (#6752).
     */
    public static function builds(): int
    {
        return self::$builds;
    }

    /** @return array<string, mixed>|null */
    public function layoutGraph(): ?array
    {
        return $this->layoutGraph;
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks Findings from the form's flow content.
     * @param bool $isWholeForm Whether the block stands for all of the form, not for the slot of one the page composes.
     * @return array<string, mixed>|null
     */
    public function build(DOMElement $form, bool $allowFormEvents = false, array &$fallbacks = array(), bool $isWholeForm = false): ?array
    {
        $outerFormFacts = $this->formFacts;
        $this->formFacts = new WeakMap();
        try {
            return $this->buildForm($form, $allowFormEvents, $fallbacks, $isWholeForm);
        } finally {
            $this->formFacts = $outerFormFacts;
        }
    }

    /** Facts about a whole form, computed once for the current build. */
    private function formFacts(DOMElement $form): FormFacts
    {
        $this->formFacts ??= new WeakMap();

        return $this->formFacts[$form] ??= new FormFacts($form);
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    private function buildForm(DOMElement $form, bool $allowFormEvents, array &$fallbacks, bool $isWholeForm): ?array
    {
        $this->layoutGraph = null;
        if ( 0 < $form->getElementsByTagName('script')->length
            || ( ! $allowFormEvents && array() !== SourceDom::eventMetadata($form) )
        ) {
            return null;
        }

        ++self::$builds;
        $this->controlIndices = array();
        $this->presentedControls = array();
        $this->controlLabels = array();
        $this->inferredLabelCopy = array();
        $this->honeypotCopy = array();
        foreach ( FormControlClassifier::honeypotCopyElements($form) as $element ) {
            $this->honeypotCopy[(string) $element->getNodePath()] = true;
        }
        $this->fieldBoxes = array();
        $this->controlBoxes = array();
        $this->flowBlocks = array();
        $this->form = $form;
        $this->providerSlot = array() !== FormDispatcher::hostRenderedClasses($form);
        $this->controlElements = FormWorkflowControlInventory::elements($form, $this->metadataBuilder, $this->session);
        // Each field box asks how many controls an ancestor holds; count them
        // in one walk up every control rather than a scan per ancestor.
        $this->containedControls = array();
        foreach ( $this->controlElements as $control ) {
            for ( $ancestor = $control->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
                $this->containedControls[spl_object_id($ancestor)] ??= array( 'element' => $ancestor, 'count' => 0 );
                ++$this->containedControls[spl_object_id($ancestor)]['count'];
            }
        }
        foreach ( $this->controlElements as $index => $control ) {
            $this->controlIndices[(string) $control->getNodePath()] = $index;
            $presenter = FormControlClassifier::presentingElement($control);
            $this->presentedControls[(string) $presenter->getNodePath()] = $control;
            // A caption the walk keeps as flow content is not part of the
            // control's field box: the walk paints it in its source frame.
            $label = $this->metadataBuilder->labelElement($control);
            if ( null !== $label && $this->isFlowLabel($label, $control) ) {
                $label = null;
            }
            if ( null !== $label ) {
                $this->controlLabels[(string) $label->getNodePath()] = true;
            }
            foreach ( $this->metadataBuilder->precedingLabel($control)['nodes'] ?? array() as $node ) {
                if ( $node instanceof DOMElement ) {
                    $this->inferredLabelCopy[(string) $node->getNodePath()] = true;
                }
            }
            if ( array() !== SourceDom::eventMetadata($control) || ! FormControlClassifier::isReadableControl($control) ) {
                return null;
            }

            if ( $this->runtimeDomTargets->isRuntimeDomTarget($control) ) {
                $this->runtimeIslandRecorder->recordControl($control);
            }
            // The walk reads each box before it reaches the control, so a
            // wrapper below a frame stays unshelled and the boxes keep the
            // whole exclusive chain in source order.
            $boxes = $this->fieldAndControlBoxes($control, $label);
            $this->fieldBoxes[$index] = $boxes['field'];
            $this->controlBoxes[$index] = $boxes['control'];
        }

        $contentBlocks = $this->groupedContentBlocks($form, $fallbacks);
        if ( array() === $contentBlocks ) {
            return null;
        }

        if ( 'choice_submission' === $this->formFacts($form)->intent() ) {
            $contentBlocks = array_map($this->inactiveControlBlock(...), $contentBlocks);
            $contentBlocks[] = $this->createBlock->createBlock('core/paragraph', array('content' => 'This form is not accepting responses yet.'));
        }

        // A group that stands for a field or its box is not the form's own.
        if ( $isWholeForm && 1 === count($contentBlocks) && null !== $this->foldedForm && array() === preg_grep('/^_?form_/', array_keys($contentBlocks[0])) ) {
            $folded = ($this->foldedForm)($form, $contentBlocks[0]);
            if ( null !== $folded ) {
                return $folded;
            }
        }

        // A degraded form is still a form: keep the source element so its
        // controls stay grouped for assistive technology and for a provider
        // that binds a handler to it later.
        $attributes = $this->presentationAttributes($form);
        if ( 'form' === strtolower($form->tagName) ) {
            $attributes['tagName'] = 'form';
        }

        return $this->createBlock->createBlock('core/group', $attributes, $contentBlocks, $form);
    }

    /** @param array<string, mixed> $block @return array<string, mixed> */
    private function inactiveControlBlock(array $block): array
    {
        foreach ( $block['innerBlocks'] ?? array() as $index => $child ) {
            $block['innerBlocks'][$index] = $this->inactiveControlBlock($child);
        }
        if ( isset($block['attrs']['metadata']['blocksEngineInput']) && is_array($block['attrs']['metadata']['blocksEngineInput']) ) {
            $block['attrs']['metadata']['blocksEngineInput']['disabled'] = true;
            return $block;
        }
        $localName = explode('/', $block['blockName'] ?? '')[1] ?? '';
        $generator = match ($localName) {
            AuthoredInputBlockGenerator::LOCAL_NAME => new AuthoredInputBlockGenerator(),
            AuthoredButtonBlockGenerator::LOCAL_NAME => new AuthoredButtonBlockGenerator(),
            default => null,
        };
        if ( null !== $generator ) {
            $attrs = $block['attrs'];
            $attrs['disabled'] = true;
            $block = array_replace($block, BlockFactory::leaf($block['blockName'], $attrs, $generator->markup($attrs)));
        }
        return $block;
    }

    /**
     * Walk the layout graph so a shared container around two or more converted
     * controls stays a layout-shell, instead of re-inferring rows from nesting.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<int, array<string, mixed>>
     */
    private function groupedContentBlocks(DOMElement $form, array &$fallbacks): array
    {
        $structure = array();
        $this->layoutGraph = FormBuildScope::layoutGraph(
            $form,
            $this->controlElements,
            $this->session->authorStyleAnalysis()->stylesheetAssets(true),
            $this->session->sourceStyleResolutionState()->formLayoutCss(),
            $structure,
            $this->session->sourceStyleResolutionState()->selectorMatchCache
        );
        $children = array();
        foreach ( $structure as $entry ) {
            $children[ $entry['parent'] ?? '' ][] = $entry;
        }

        return $this->blocksFromGraphEntries($form, $children['form'] ?? array(), $children, $fallbacks);
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param array<string, list<array<string, mixed>>> $children
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<int, array<string, mixed>>
     */
    private function blocksFromGraphEntries(DOMElement $parent, array $entries, array $children, array &$fallbacks): array
    {
        $blocks = array();
        $graphNodes = array_column($this->layoutGraph['nodes'] ?? array(), null, 'id');
        $entriesByPath = array();
        foreach ( $entries as $entry ) {
            $entriesByPath[ (string) $entry['element']->getNodePath() ] = $entry;
        }
        // Form structure is the controls and the containers around them.
        // Everything else in the form (an intro, a privacy note), in the graph
        // or not, is authored content at its source position, so it converts
        // as ordinary flow content instead of disappearing with the structure.
        // Labels that name a control are the exception: each rides on it.
        foreach ( $parent->childNodes as $node ) {
            if ( ! $node instanceof DOMElement ) {
                continue;
            }
            // Excluded controls must not come back as ordinary authored flow
            // content, nor may their labels and private field containers.
            if ( isset($this->inferredLabelCopy[(string) $node->getNodePath()])
                || isset($this->honeypotCopy[(string) $node->getNodePath()])
                || (FormControlClassifier::isControlElement($node) && FormControlClassifier::isHoneypotControl($node)) ) {
                continue;
            }
            // A legend is one group caption even when its nested wrappers
            // also appear in the layout graph. Do not walk those parts again
            // as independent flow content after lowering the whole caption.
            if ('legend' === strtolower($node->tagName)) {
                $legend = $this->controlBlockConverter->convert($node);
                if (null !== $legend) {
                    $types = array_unique(array_map(FormControlClassifier::controlType(...), FormControlClassifier::controlElements($parent)));
                    $legend['_form_legend'] = array('radio') === array_values($types) ? 'radio' : 'group';
                    $blocks[] = $legend;
                }
                continue;
            }
            $entry = $entriesByPath[ (string) $node->getNodePath() ] ?? null;
            if ( null === $entry ) {
                if ( $this->isFlowContent($node) ) {
                    $this->pushFlowContent($blocks, $node, $fallbacks);
                }
                continue;
            }
            if ( 'control' === $entry['kind'] ) {
                // The graph follows painted boxes, not necessarily native
                // controls (an offscreen submit can have a visible proxy).
                $presenter = $entry['element'];
                $control = $this->presentedControls[(string) $presenter->getNodePath()] ?? $presenter;
                $block = $this->convertDataEntryControl($control, $presenter);
                if ( null !== $block ) {
                    $blocks[] = $block;
                }
                continue;
            }

            $element = $entry['element'];
            // A control nested below a label's phrasing wrapper cannot be
            // reconstructed as caption + control: the caption contains that
            // same wrapper and control, and moving the wrapper outside the
            // label reverses its source ownership. Preserve this whole native
            // subtree once, before walking any of its painted descendants.
            if ('label' === strtolower($element->tagName)) {
                foreach (FormControlClassifier::controlElements($element) as $control) {
                    $path = $control;
                    for ($wrapper = $control->parentNode; $wrapper instanceof DOMElement && !$wrapper->isSameNode($element); $wrapper = $wrapper->parentNode) {
                        foreach ($wrapper->childNodes as $sibling) {
                            if (!$sibling->isSameNode($path) && '' !== trim($sibling->textContent ?? '')) {
                                $blocks[] = $this->nativeLabelSubtree($element);
                                continue 4;
                            }
                        }
                        $path = $wrapper;
                    }
                }
            }
            if ( ! $this->holdsControl($entry['id'], $children) ) {
                if ( $this->isFlowContent($element) ) {
                    $this->pushFlowContent($blocks, $element, $fallbacks);
                }
                continue;
            }
            $ownedLabel = 'label' === strtolower($element->tagName) && '' !== $this->metadataBuilder->labelText($element);
            $isFieldset = 'fieldset' === strtolower($element->tagName);
            // A wrapper below a frame of the control's field box or of its
            // own box belongs to that box: shelling it would stand the walk's
            // shell above the box's own frame, inverting the source nesting
            // the provider substitutes its field into.
            $inFieldBox = $this->isBelowBoxFrame($entry['id'], $element, $children);
            // A paragraph the author's selectors address by tag is a box of its own.
            $ownsShell = ! $ownedLabel && ! $inFieldBox && ($isFieldset || ('p' === strtolower($element->tagName) && ! $this->isBareFrame($element))
                || $element->hasAttributes() || isset($graphNodes[$entry['id']]));
            $elements = array($element);
            $frameId = $entry['id'];
            $descendants = $children[$frameId] ?? array();
            // A shell starting at a control's own frame (its caption level
            // holds other content, such as an empty error slot) is that
            // control's box: it takes the whole frame chain down to the
            // control and is marked like the box the finding encloses.
            $controlBox = $ownsShell && ! $isFieldset ? $this->controlBoxIndex($entry['id'], $element, $children) : null;
            // Only a provider replaces a control box whole. A form no provider
            // takes publishes its readable tree, so the box's frames are
            // native containers like any other field wrapper.
            $providerBox = null !== $controlBox && $this->providerSlot;
            // One layout-shell can retain a consecutive source wrapper chain.
            // Keeping each DOM wrapper as a separate block inflates form entity
            // nesting past the runtime declaration bound without adding editability.
            if ($ownsShell && ! $isFieldset) {
                while (true) {
                    // Graph entries that hold no control and lower to no block
                    // (an empty live region recorded as a spacer) are not
                    // part of the chain's structure.
                    $structural = array_values(array_filter($descendants, fn (array $descendant): bool => 'control' === $descendant['kind']
                        || $this->holdsControl($descendant['id'], $children)
                        || ! $this->lowersToNoFlowBlock($descendant['element'], $fallbacks)));
                    if (1 !== count($structural) || 'control' === $structural[0]['kind']) break;
                    // Hoisting through authored flow content would discard it.
                    // A sibling that lowers to no block has nothing to discard,
                    // so it does not end the chain.
                    $hasFlow = false;
                    $hasEmptySibling = false;
                    foreach ($elements[count($elements) - 1]->childNodes as $child) {
                        if (! $child instanceof DOMElement || $child->isSameNode($structural[0]['element'])) continue;
                        if ($this->lowersToNoFlowBlock($child, $fallbacks)) {
                            $hasEmptySibling = true;
                        } else {
                            $hasFlow = true;
                        }
                    }
                    if ($hasFlow) break;
                    $next = $structural[0];
                    $nextElement = $next['element'];
                    $nextOwnedLabel = 'label' === strtolower($nextElement->tagName) && '' !== $this->metadataBuilder->labelText($nextElement);
                    $nextIsFrame = null !== $controlBox && $this->isControlBoxFrame($controlBox, $nextElement);
                    if ('fieldset' === strtolower($nextElement->tagName) || $nextOwnedLabel || (! $nextIsFrame && ! $nextElement->hasAttributes() && ! isset($graphNodes[$next['id']]))) break;
                    // Beside an empty slot (a field's error region), the chain
                    // continues only into a wrapper laying out several control
                    // items. A single item's frames start their own shell, so a
                    // provider replacing that field's box keeps this wrapper.
                    if ($hasEmptySibling && null === $controlBox && 2 > $this->controlItemCount($next['id'], $children)) break;
                    $elements[] = $nextElement;
                    $frameId = $next['id'];
                    $descendants = $children[$frameId] ?? array();
                }
            }
            $inner = $this->blocksFromGraphEntries($elements[ count($elements) - 1 ], $descendants, $children, $fallbacks);
            if ( array() === $inner ) {
                continue;
            }
            if ($isFieldset && $parent->isSameNode($this->form) && 1 === count($inner) && 'core/group' === ($inner[0]['blockName'] ?? null)
                && 2 <= count($this->controlElements) && $this->isBoxlessFormFieldset($element)) {
                $blocks[] = $inner[0];
                continue;
            }
            if ($isFieldset) {
                // A fieldset's caption is outside its anonymous flex/grid
                // content box. Keep source identity on the content group so
                // projected author layout and field selectors still match.
                $captions = array();
                if ( $this->authorLayoutOwnership->isAuthorOwnedLayout($element) ) {
                    $captions = array_values(array_filter($inner, static fn (array $block): bool => ! empty($block['_form_legend'])));
                    if ( array() !== $captions ) {
                        $inner = array_values(array_filter($inner, static fn (array $block): bool => empty($block['_form_legend'])));
                    }
                }
                $group = $this->createBlock->createBlock('core/group', $this->presentationAttributes($element), $inner, $element);
                if ( array() !== $captions ) {
                    $group = $this->createBlock->createBlock('core/group', array('className' => 'blocks-engine-css-owned-layout blocks-engine-css-owned-flow'), array_merge($captions, array($group)));
                }
                $legend = null;
                foreach ($element->childNodes as $child) {
                    if ($child instanceof DOMElement && 'legend' === strtolower($child->tagName)) {
                        $legend = $child;
                        break;
                    }
                }
                $group['form_field'] = array(
                    'kind' => 'group',
                    'label' => null !== $legend ? $this->controlBlockConverter->labelMarkup($legend) : '',
                );
                $blocks[] = $group;
                continue;
            }
            // A one-control container can own paint, inherited variables and sizing.
            // Text-bearing labels are already represented by the authored control.
            if ( ( 2 <= count($inner) && ! $inFieldBox ) || $ownsShell ) {
                if ( 1 === count($inner) ) {
                    $inner = array($this->withoutShelledFieldBox($inner[0], $elements));
                }
                // Native Groups retain ordinary container identity regardless of
                // child count. A row or a field's error/help content does not
                // require a generated block. Provider control boxes and wrappers
                // with attributes outside this native contract still need shells.
                // One control and what stands beside it (its option list, an
                // icon) are that field's frame, whichever tag draws it. Several
                // controls in a `<span>` draw one composite control.
                $framesOneControl = $this->framesOneControl($frameId, $elements[count($elements) - 1], $children);
                $isNativeFrame = static fn (DOMElement $source): bool => FormFieldFrame::isNativeTag($source)
                    && ('span' !== strtolower($source->tagName) || 1 === count($inner) || $framesOneControl);
                $nativeContainerGroup = 1 === count($elements)
                    && $isNativeFrame($element)
                    && $this->hasNativeContainerAttributes($element)
                    && ! $providerBox;
                // Unowned div chains can also contain a control with help/error
                // text. Those siblings do not make a composite control. Keep
                // actual composite controls and provider-owned boxes in shell
                // transport, where providers replace their complete frame.
                $controls = array_filter($inner, static fn (array $block): bool => isset($block['form_control_index']));
                // A slot a script fills later (an error region with its own
                // box) lowers to an empty Group: it is feedback too.
                $feedback = array_filter($inner, static fn (array $block): bool =>
                    'core/paragraph' === ($block['blockName'] ?? null) || self::isEmptyGroup($block));
                $controlWithFeedback = 1 === count($controls) && count($feedback) > 0
                    && count($controls) + count($feedback) === count($inner);
                // A chain laying out several boxes that each hold their own
                // field (a builder's inline-content and grid frames) frames no
                // control directly, so it is a layout, not a composite control.
                $fieldLayout = 2 <= count($inner) && array() === $controls;
                // Nor is a chain through a paragraph: it is lines of fields.
                $holdsParagraph = array() !== array_filter($elements, static fn (DOMElement $source): bool => 'p' === strtolower($source->tagName));
                $nativeChain = ! $providerBox && count($elements) > 1
                    && (1 === count($inner) || $controlWithFeedback || $framesOneControl || $fieldLayout || $holdsParagraph);
                foreach ($elements as $source) {
                    $nativeChain = $nativeChain && $isNativeFrame($source)
                        && $this->hasNativeContainerAttributes($source);
                }
                if ($nativeChain) {
                    $nested = $inner;
                    // A chain wrapper with no box of its own adds an editor
                    // level and nothing else; its next wrapper takes its place.
                    $boxed = array_values(array_filter($elements, fn (DOMElement $source): bool => ! $this->isBoxlessChainWrapper($source)));
                    foreach (array_reverse(array() === $boxed ? array($elements[count($elements) - 1]) : $boxed) as $source) {
                        $nested = array($this->nativeContainerGroup($source, $nested));
                    }
                    $shell = $nested[0];
                } else {
                    $shell = $nativeContainerGroup
                        ? $this->nativeContainerGroup($element, $inner)
                        : ($this->layoutShellBlockForElements)($elements, $inner, $element);
                }
                if ( $providerBox && 1 === count($inner) && $controlBox === ($inner[0]['form_control_index'] ?? null) && ! isset($inner[0]['_form_control_box']) ) {
                    $shell['form_control_box'] = $controlBox;
                }
                foreach ($elements as $source) {
                    if ('true' === strtolower($source->getAttribute('data-blocks-engine-choice-group'))) {
                        $shell['_source_anchor_selector'] = SourceDom::elementSelector($source);
                    }
                }
                $blocks[] = $shell;
                continue;
            }

            array_push($blocks, ...$inner);
        }

        return $blocks;
    }

    /**
     * Whether a frame holds one control whose caption, if any, stands outside
     * it. The walk lifts a caption out of the frame, so a Group could not tell
     * a provider that the source drew it inside.
     *
     * @param array<string, list<array<string, mixed>>> $children
     */
    private function framesOneControl(string $id, DOMElement $frame, array $children): bool
    {
        $control = $this->soleControlEntry($id, $children);
        if (null === $control) {
            return false;
        }
        for ($node = $this->metadataBuilder->labelElement($control['element']); null !== $node; $node = $node->parentNode) {
            if ($node->isSameNode($frame)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, mixed> $block */
    private static function isEmptyGroup(array $block): bool
    {
        return 'core/group' === ($block['blockName'] ?? null)
            && array() === ($block['innerBlocks'] ?? array())
            && '' === trim(strip_tags((string) ($block['innerHTML'] ?? '')));
    }

    private function hasNativeContainerAttributes(DOMElement $element): bool
    {
        return null !== $this->renderedContainerAttributes($element);
    }

    /**
     * The source attributes a native Group renders besides its class and id,
     * or null when the container needs a generated shell.
     *
     * Geometry provenance does not change a container's native transport. A
     * Group carries the class and the id (as its anchor), and every block's
     * capture presentation hooks (responsive fragment, per-device inline style
     * and classes, viewport entrance) are restored on render by the block
     * materializer. A valueless data attribute is a presence marker: when no
     * stylesheet, script or runtime selector tests for it, it is inert, so
     * dropping it loses nothing. Any other static data or aria attribute, a
     * role that only groups the children ({@see FormControlTopologyBuilder::GROUP_ROLES}),
     * or a negative `tabindex`, by which only a script focuses the container, rides
     * in the block's runtime attribute metadata, which the render filter
     * restores on the Group's root, so the published element keeps exactly
     * the attributes the shell would have saved; `aria-label` is the Group's
     * own `ariaLabel` ({@see nativeContainerGroup()}). An inline style is
     * presentation the Group's own attributes project, as they do for any
     * other styled container (a field's grid placement, a row's grid),
     * unless it would hand a grid to core's grid layout
     * ({@see inlineStyleHandsLayoutToCoreGrid()}). An
     * `dir` that is empty or restates the direction already in force
     * ({@see changesNoDirection()}) is dropped when no author selector tells
     * it apart ({@see UnobservedAttribute}); any other direction rides in the
     * runtime metadata too. Also dropped is a `tabindex` that
     * only takes the focus for the wrapper's own control
     * ({@see isControlFocusProxy()}). A script target, an engine hook or any
     * other attribute keeps the shell.
     *
     * @return array<string, string>|null
     */
    private function renderedContainerAttributes(DOMElement $element): ?array
    {
        $rendered = array();
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->name);
            if (in_array($name, array('class', 'id', BoxTree::NODE_ATTRIBUTE, ...BlockMaterializer::RESTORED_CAPTURE_ATTRIBUTES), true)
                // Names a RichText run, which a wrapper around a block is not.
                || 'data-blocks-engine-richtext-marker' === $name
                || ('style' === $name && '' === trim($attribute->value))
                // The lowered control carries its own label association.
                || ('for' === $name && 'label' === strtolower($element->tagName))) {
                continue;
            }
            if ('style' === $name && $this->inlineStyleHandsLayoutToCoreGrid($element)) {
                return null;
            }
            // A script may rewrite a scripted wrapper's inline style or
            // direction; only a static one is the Group's presentation.
            if (('style' === $name || ('dir' === $name && $this->changesNoDirection($element) && $this->isUnobservedAttribute($element, 'dir')))
                && ! $this->runtimeDomTargets->isRuntimeDomTarget($element)) {
                continue;
            }
            if ('tabindex' === $name && $this->isControlFocusProxy($element)) {
                continue;
            }
            $data = 1 === preg_match('/^data-(?!wp-|blocks-engine-)[a-z0-9_.:-]+$/D', $name);
            $focus = 'tabindex' === $name && 1 === preg_match('/^-\d+$/D', trim($attribute->value));
            $direction = 'dir' === $name && in_array(strtolower(trim($attribute->value)), array('ltr', 'rtl', 'auto'), true);
            $grouping = 'role' === $name && in_array(strtolower(trim($attribute->value)), FormControlTopologyBuilder::GROUP_ROLES, true);
            if ((! $data && ! $focus && ! $direction && ! $grouping && 1 !== preg_match('/^aria-[a-z]+$/D', $name))
                || strlen($attribute->value) > 300
                || $this->runtimeDomTargets->isRuntimeDomTarget($element)) {
                return null;
            }
            if ($data && '' === $attribute->value && ! DataAttributeReferences::isReferenced($this->session, $element, $name)) {
                continue;
            }
            $rendered[$name] = $attribute->value;
        }
        return $rendered;
    }

    /**
     * Whether a wrapper's `dir` is empty, or `ltr` where the text already runs
     * left to right. A restated `rtl` still counts as a change: the ancestor
     * that sets it may become a Group, which does not save a direction.
     */
    private function changesNoDirection(DOMElement $element): bool
    {
        $direction = strtolower(trim($element->getAttribute('dir')));
        $parent = $element->parentNode;
        return '' === $direction
            || ('ltr' === $direction && $parent instanceof DOMElement
                && ! isset(FoldedWrapperLanguage::declaredBy($element)['dir'])
                && ! $this->presentationResolver->isRightToLeft($parent));
    }

    /**
     * Whether a wrapper is tabbable only in place of its one control, which the
     * source takes out of the tab order (`tabindex="-1"`) so a component script
     * can open its own menu from the wrapper. The lowered control is saved
     * without that tabindex and takes the focus itself, so without the script
     * the wrapper would be a second tab stop that does nothing.
     */
    private function isControlFocusProxy(DOMElement $element): bool
    {
        $controls = FormControlClassifier::controlElements($element);
        return 1 === count($controls)
            && 1 === preg_match('/^-\d+$/D', trim($controls[0]->getAttribute('tabindex')))
            && ! $this->runtimeDomTargets->isRuntimeDomTarget($element)
            && $this->isUnobservedAttribute($element, 'tabindex');
    }

    /** Inline grid declarations core's native grid layout does not keep. */
    private const CORE_GRID_DROPPED_INLINE_PROPERTIES = array(
        'grid', 'grid-template', 'grid-template-columns', 'gap', 'row-gap', 'column-gap', 'grid-gap', 'grid-row-gap', 'grid-column-gap',
    );

    /**
     * Whether a styled wrapper lowered to a Group would hand an inline grid to
     * core's grid layout: the wrapper is, or is an item of, a grid WordPress
     * expresses natively (`columnCount` or `minimumColumnWidth`) whose track
     * list or gaps are declared in its own `style` attribute. Core keeps only
     * the column count: it spaces items with the block gap on both axes, not
     * the source's row and column gaps, and renders each item's placement
     * through layout support. A class-owned grid keeps its author rule on the
     * Group's class; an inline one has no other carrier, so the form frame
     * keeps the authored inline grid in its shell.
     */
    private function inlineStyleHandsLayoutToCoreGrid(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        return $this->dropsInlineGridToCore($element)
            || ($parent instanceof DOMElement && $this->dropsInlineGridToCore($parent));
    }

    private function dropsInlineGridToCore(DOMElement $grid): bool
    {
        return array() !== array_intersect(self::CORE_GRID_DROPPED_INLINE_PROPERTIES, array_keys(SourceDeclarations::inline($grid)))
            && $this->authorLayoutOwnership->emitsCoreGridLayout($grid);
    }

    /** @var WeakMap<DOMElement, array<string, bool>>|null */
    private ?WeakMap $unobservedAttributes = null;

    /** {@see UnobservedAttribute}, read once per element and attribute. */
    private function isUnobservedAttribute(DOMElement $element, string $name): bool
    {
        $this->unobservedAttributes ??= new WeakMap();
        $known = $this->unobservedAttributes[$element] ?? array();
        if (! isset($known[$name])) {
            $known[$name] = UnobservedAttribute::isUnobserved($this->session, $element, $name);
            $this->unobservedAttributes[$element] = $known;
        }
        return $known[$name];
    }

    /**
     * Whether a fieldset around all the form's fields renders nothing a Group
     * would keep. A Group is a div, so the browser's own fieldset box is gone
     * already; the fieldset names no group (no legend, name or label) and
     * disables nothing; and every rule naming one of its classes names it as
     * its subject and takes that box away too, in any state or on any device.
     */
    private function isBoxlessFormFieldset(DOMElement $element): bool
    {
        if ($this->runtimeDomTargets->isRuntimeDomTarget($element)) return false;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && 'legend' === strtolower($child->tagName)) return false;
        }
        foreach ($element->attributes as $attribute) {
            if (! in_array(strtolower($attribute->name), array(BoxTree::NODE_ATTRIBUTE, 'class'), true)) return false;
        }
        $statesNothing = static function (array $declarations): bool {
            foreach ($declarations as $property => $value) {
                // A block lines itself up with no text beside it.
                if ('vertical-align' === strtolower((string) $property)) continue;
                if (1 !== preg_match('/^(?:background(?:-color|-image)?$|border(?!-(?:spacing|collapse))|margin|padding|outline|min-(?:width|inline-size)$)/i', (string) $property)
                    || 1 !== preg_match('/^(?:(?:0(?:px)?|none|medium|currentcolor|transparent)\s*)+$/i', trim(CssValueInspector::withoutImportant((string) $value)))) return false;
            }
            return true;
        };
        $classes = implode('|', array_map(static fn (string $class): string => preg_quote($class, '/'), SourceDom::classNames($element)));
        foreach ('' === $classes ? array() : $this->session->authorStyleAnalysis()->unprunedStyleRules() as $rule) {
            foreach (array_column($rule['selectors'], 'selector') as $selector) {
                if (! preg_match_all('/\.(?:' . $classes . ')(?![\w-])/', (string) $selector, $named)) continue;
                if (1 !== count($named[0]) || 1 !== preg_match('/(?:^|[\s>+~])(?:fieldset)?\.(?:' . $classes . ')(?::[\w-]+)?$/i', trim((string) $selector)) || ! $statesNothing($rule['declarations'])) return false;
            }
        }
        $matches = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        foreach ($this->session->authorStyleRuleCandidates($element) as $candidate) {
            if (($candidate['parsed']['supported'] ?? false) && $matches->matches($element, $candidate['selector'], $candidate['parsed'])['matches'] && ! $statesNothing($candidate['declarations'])) return false;
        }
        return true;
    }

    /**
     * Whether a wrapper in a native container chain renders nothing a Group
     * would keep: a div without id, authored class, inline style or capture
     * hooks, whose matched declarations only restate an unstyled block box
     * ({@see RenderNeutralElements::isInitialBlockBoxWrapper()}), and whose
     * data attributes (and a `dir` that changes nothing) no author selector tells apart and
     * no script reads. Its next chain wrapper taking its place changes no
     * paint, geometry or inherited value. Author selectors are projected
     * against the source document, so no other element's match changes.
     */
    private function isBoxlessChainWrapper(DOMElement $element): bool
    {
        if (null === $this->renderNeutral
            || 'div' !== strtolower($element->tagName)
            || $this->runtimeDomTargets->isRuntimeDomTarget($element)) {
            return false;
        }
        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->name);
            $value = trim($attribute->value);
            if (BoxTree::NODE_ATTRIBUTE === $name || ('style' === $name && '' === $value)) {
                continue;
            }
            // Engine markers record selector state the render-neutral check reads.
            if ('class' === $name) {
                foreach (SourceDom::classNames($element) as $token) {
                    if (1 !== preg_match('/^' . EngineMarker::patternBody() . '$/D', $token)) {
                        return false;
                    }
                }
                continue;
            }
            $observable = 1 === preg_match('/^data-(?!wp-|blocks-engine-)[a-z0-9_.:-]+$/D', $name)
                ? DataAttributeReferences::isScriptReferenced($element, $name)
                : ! ('dir' === $name && $this->changesNoDirection($element));
            if ($observable || ! $this->isUnobservedAttribute($element, $name)) {
                return false;
            }
        }
        return $this->renderNeutral->isInitialBlockBoxWrapper($element);
    }

    /**
     * A native Group for one source container, rendering the read source
     * attributes it cannot save ({@see renderedContainerAttributes()}).
     *
     * @param list<array<string, mixed>> $inner
     * @return array<string, mixed>
     */
    private function nativeContainerGroup(DOMElement $element, array $inner): array
    {
        FormFieldFrame::claimAuthorRules($element, $this->session);
        $attrs = FormFieldFrame::withBoxClass($this->nativeContainerAttributes($element), $element);
        $tagName = strtolower($element->tagName);
        if (in_array($tagName, FormFieldFrame::GROUP_TAGS, true)) {
            $attrs['tagName'] = $tagName;
        }
        $rendered = $this->renderedContainerAttributes($element) ?? array();
        // Core's block support saves the accessible name itself.
        if ('' !== ($label = trim($rendered['aria-label'] ?? ''))) {
            $attrs['ariaLabel'] = $label;
        }
        unset($rendered['aria-label']);
        $group = $this->createBlock->createBlock('core/group', $attrs, $inner, $element);
        // A script-state wrapper comes back as a shell, which saves its own attributes.
        if (array() === $rendered || 'core/group' !== ($group['blockName'] ?? null)) {
            return $group;
        }
        $carried = $group['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] ?? array();
        $runtime = (is_array($carried) ? $carried : array()) + $rendered;
        ksort($runtime);
        $group['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] = $runtime;
        return $group;
    }

    /**
     * Form frames replace literal DOM wrappers, not WordPress flow layouts.
     * Keep author layout and spacing in charge even when a frame has no
     * explicit grid/flex declaration; core's default block gap would otherwise
     * add space between the control and its help/error siblings.
     *
     * @return array<string, mixed>
     */
    private function nativeContainerAttributes(DOMElement $element): array
    {
        $attrs = $this->presentationAttributes($element);
        // CSS-owned grids and responsive layouts need not expose a native
        // layout attribute. Preserve their existing spacing contract too.
        if (! isset($attrs['layout']) && ! $this->authorLayoutOwnership->isAuthorOwnedLayout($element)) {
            $attrs['className'] = SourceDom::mergeClassNames(
                (string) ($attrs['className'] ?? ''),
                AuthorLayoutOwnership::CSS_OWNED_LAYOUT_CLASS
            );
            $attrs = AuthorLayoutOwnership::withCssOwnedFlow($attrs);
        }
        return $this->withRightToLeftInsets($attrs, $element);
    }

    /**
     * Style resolution maps `padding-inline-start` and its siblings to the
     * left-to-right sides. A Group saves physical sides, so where the wrapper
     * runs right to left its inline start and end trade places.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withRightToLeftInsets(array $attrs, DOMElement $element): array
    {
        $authored = SourceDeclarations::verbatim(SourceDom::attr($element, 'style'));
        foreach (array('padding', 'margin') as $box) {
            $sides = $attrs['style']['spacing'][$box] ?? null;
            if (! is_array($sides)
                || ! (isset($authored[$box . '-inline']) || isset($authored[$box . '-inline-start']) || isset($authored[$box . '-inline-end']))
                || ! $this->presentationResolver->isRightToLeft($element)) {
                continue;
            }
            $swapped = array_diff_key($sides, array('left' => true, 'right' => true));
            if (isset($sides['right'])) $swapped['left'] = $sides['right'];
            if (isset($sides['left'])) $swapped['right'] = $sides['left'];
            $attrs['style']['spacing'][$box] = $swapped;
        }
        return $attrs;
    }

    /**
     * Keep mixed label content in source order. The walk owns every wrapper
     * here, so controls must not carry a second copy of their label or boxes.
     *
     * @return array<string, mixed>
     */
    private function nativeLabelSubtree(DOMElement $element): array
    {
        $blocks = array();
        foreach ($element->childNodes as $child) {
            if (XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '')) {
                $blocks[] = $this->createBlock->createBlock('core/paragraph', array(
                    'content' => htmlspecialchars($child->textContent, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    'className' => SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS,
                ));
            } elseif ($child instanceof DOMElement) {
                if (! FormControlClassifier::isControlElement($child)) {
                    $blocks[] = $this->nativeLabelSubtree($child);
                    continue;
                }
                $block = $this->controlBlockConverter->convert($child, null, true);
                if (null !== $block) {
                    $index = $this->controlIndices[(string) $child->getNodePath()];
                    $block['form_control_index'] = $index;
                    $label = $this->metadataBuilder->labelElement($child);
                    $block['form_field'] = array(
                        'kind' => 'control',
                        'label' => null !== $label ? $this->controlBlockConverter->labelMarkup($label) : '',
                    );
                    $this->fieldBoxes[$index] = array();
                    $this->controlBoxes[$index] = array();
                    $blocks[] = $block;
                }
            }
        }
        return ($this->layoutShellBlockForElements)(array($element), $blocks, $element);
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @param list<array<string, mixed>> $fallbacks
     */
    private function pushFlowContent(array &$blocks, DOMElement $element, array &$fallbacks): void
    {
        $path = (string) $element->getNodePath();
        array_push($blocks, ...($this->flowBlocks[$path] ?? $this->lowerFlowContent($element, $fallbacks)));
        unset($this->flowBlocks[$path]);
    }

    /**
     * A `<br>` between block boxes is an empty line, as it is outside a form.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @return list<array<string, mixed>>
     */
    private function lowerFlowContent(DOMElement $element, array &$fallbacks): array
    {
        $blankLines = 'br' === strtolower($element->tagName) ? $this->standaloneBreaks?->blocksFromBreak($element) : null;
        if ( null !== $blankLines ) {
            return array_values($blankLines);
        }
        $block = $this->flowTree?->element($element, $fallbacks, false);

        return null === $block ? array() : array( $block );
    }

    /**
     * Whether a wrapper's child outside the layout graph, which the walk
     * lowers as flow content, lowers to nothing. The lowering is kept, so the
     * walk reaching the child converts it once.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     */
    private function lowersToNoFlowBlock(DOMElement $element, array &$fallbacks): bool
    {
        if ( 'legend' === strtolower($element->tagName)
            || isset($this->honeypotCopy[(string) $element->getNodePath()])
            || '' !== SourceDom::renderedTextContent($element)
            || array() !== FormControlClassifier::controlElements($element)
            || ! $this->isFlowContent($element) ) {
            return false;
        }
        $path = (string) $element->getNodePath();
        $this->flowBlocks[$path] ??= $this->lowerFlowContent($element, $fallbacks);
        return array() === $this->flowBlocks[$path];
    }

    /**
     * Label text, wrapped or referenced, rides on the control it names. A
     * label that names no control (a caption over a row of fields) is
     * authored content like any other.
     */
    private function isFlowContent(DOMElement $element): bool
    {
        if ( null === $this->flowTree ) {
            return false;
        }
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( isset($this->controlLabels[(string) $node->getNodePath()]) ) {
                return false;
            }
            if ( 'form' === strtolower($node->tagName) ) {
                break;
            }
        }
        return true;
    }

    /** @param array<string, list<array<string, mixed>>> $children */
    private function holdsControl(string $id, array $children): bool
    {
        foreach ( $children[$id] ?? array() as $child ) {
            if ( 'control' === $child['kind'] || $this->holdsControl($child['id'], $children) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Child entries that are, or hold, a control.
     *
     * @param array<string, list<array<string, mixed>>> $children
     */
    private function controlItemCount(string $id, array $children): int
    {
        return count(array_filter($children[$id] ?? array(), fn (array $child): bool => 'control' === $child['kind'] || $this->holdsControl($child['id'], $children)));
    }

    /**
     * @param array<string, list<array<string, mixed>>> $children
     * @return array<string, mixed>|null The single control entry below the element, or null when it holds several.
     */
    private function soleControlEntry(string $id, array $children): ?array
    {
        $sole = null;
        foreach ( $children[$id] ?? array() as $child ) {
            $control = 'control' === $child['kind'] ? $child : $this->soleControlEntry($child['id'], $children);
            if ( null === $control ) {
                continue;
            }
            if ( null !== $sole ) {
                return null;
            }
            $sole = $control;
        }
        return $sole;
    }

    /**
     * A field box frames its control outermost first, and the control's own
     * frames stack the same way inside it. A container the walk would shell
     * that sits below one of those frames must stay unshelled, so the boxes
     * the finding encloses the control in render the frames in source order
     * instead of below their own descendant.
     *
     * @param array<string, list<array<string, mixed>>> $children
     */
    private function isBelowBoxFrame(string $id, DOMElement $element, array $children): bool
    {
        $control = $this->soleControlEntry($id, $children);
        if ( null === $control ) {
            return false;
        }
        $index = $this->controlIndices[(string) $control['element']->getNodePath()] ?? null;
        if ( null === $index ) {
            return false;
        }
        foreach ( array_merge($this->fieldBoxes[$index] ?? array(), $this->controlBoxes[$index] ?? array()) as $frame ) {
            if ( ! $frame->isSameNode($element) && $this->contains($frame, $element)
                && ! ( 'p' === strtolower($element->tagName) && $this->isBareFrame($frame) ) ) {
                return true;
            }
        }
        return false;
    }

    /** Whether a frame states nothing a box around the field would keep. */
    private function isBareFrame(DOMElement $frame): bool
    {
        return ! $frame->hasAttributes() && '' === $this->session->authorSelectorProjectionState()->tagMarker($frame->tagName);
    }

    /**
     * The index of the sole captioned control whose own box the element
     * frames, or null. An uncaptioned control (a wrapped submit button) has
     * no caption level to split its frames from: its wrappers stay the
     * walk's plain shell.
     *
     * @param array<string, list<array<string, mixed>>> $children
     */
    private function controlBoxIndex(string $id, DOMElement $element, array $children): ?int
    {
        $control = $this->soleControlEntry($id, $children);
        if ( null === $control || null === $this->metadataBuilder->labelElement($control['element']) ) {
            return null;
        }
        $index = $this->controlIndices[(string) $control['element']->getNodePath()] ?? null;
        return null !== $index && $this->isControlBoxFrame($index, $element) ? $index : null;
    }

    private function isControlBoxFrame(int $index, DOMElement $element): bool
    {
        foreach ( $this->controlBoxes[$index] ?? array() as $frame ) {
            if ( $frame->isSameNode($element) ) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed>|null */
    private function convertDataEntryControl(DOMElement $control, DOMElement $presenter): ?array
    {
        // A submit control must stay a native submit control: Gutenberg's
        // core/button saves as an anchor, which cannot submit this form.
        // Force the authored companion so even an unstyled submit keeps
        // its type instead of collapsing to a paragraph.
        // Preference islands retain their choice state in the readable tree,
        // including responsive navigation alternatives built from selects.
        // Both questions are about the whole form, so every control of one
        // form shares a single answer.
        $facts = null;
        for ( $form = $control->parentNode; $form instanceof DOMElement; $form = $form->parentNode ) {
            if ( 'form' === strtolower($form->tagName) ) {
                $facts = $this->formFacts($form);
                break;
            }
        }
        $forceNative = null !== $facts ? $facts->isSubmitLikeControl($control) : FormControlClassifier::isSubmitLikeControl($control);
        $forceNative = $forceNative || ( null !== $facts && ( $facts->collectsOnlyChoices() || $facts->collectsOnlyPurchaseChoices() ) );

        // The control's own label is a source fact the degraded form must
        // keep, so it rides on the control block as a real `<label>` rather
        // than being dropped with the rest of the replaced subtree.
        // A label the walk keeps as flow content already paints the caption at
        // its source position, so the control must not paint a second copy.
        $label = $this->metadataBuilder->labelElement($control);
        $flowLabel = null !== $label && $this->isFlowLabel($label, $control);
        // Nor may a prose summary repeat it: its field stays a field.
        $forceNative = $forceNative || ( $flowLabel && 'select' !== strtolower($control->tagName) );
        $readableControlBlock = $control->isSameNode($presenter)
            ? $this->controlBlockConverter->convert($control, $flowLabel ? null : $label, $forceNative)
            : $this->controlBlockConverter->convertSubmitPresenter($presenter);
        if ( null === $readableControlBlock ) {
            return null;
        }

        $readableControlBlock['form_control_index'] = $this->controlIndices[(string) $control->getNodePath()];
        $readableControlBlock['form_field'] = array(
            'kind' => 'control',
            'label' => null !== $label ? $this->controlBlockConverter->labelMarkup($label)
                : htmlspecialchars($this->metadataBuilder->precedingLabel($control)['text'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );
        $index = $readableControlBlock['form_control_index'];
        $this->annotateBox($readableControlBlock, '_form_field_box', $this->fieldBoxes[$index] ?? array());
        $this->annotateBox($readableControlBlock, '_form_control_box', $this->controlBoxes[$index] ?? array());
        return $readableControlBlock;
    }

    /**
     * State one box once: an empty layout shell of the styled frames, or
     * nothing when none of them carries presentation.
     *
     * @param array<string, mixed> $block
     * @param list<DOMElement>     $frames
     */
    private function annotateBox(array &$block, string $annotation, array $frames): void
    {
        $shell = array() === $frames ? null : ($this->nativeControlBox($annotation, $frames) ?? ($this->fieldBoxShell)($frames));
        if ( null !== $shell ) {
            // A Group replacing a one-element field box renders these from its
            // runtime metadata ({@see FormFallbackFindingBuilder::encloseInBox()}).
            if ( '_form_field_box' === $annotation && 1 === count($frames) ) {
                $shell['_form_box_attributes'] = $this->renderedContainerAttributes($frames[0]);
            }
            $block[$annotation] = $shell;
        } else {
            unset($block[$annotation]);
        }
    }

    /**
     * A control's own frames as nested groups, innermost empty, when no
     * provider presents them and a Group can carry each one.
     *
     * @param list<DOMElement> $frames
     * @return array<string, mixed>|null
     */
    private function nativeControlBox(string $annotation, array $frames): ?array
    {
        if ( '_form_control_box' !== $annotation || $this->providerSlot ) {
            return null;
        }
        $nested = array();
        foreach ( array_reverse($frames) as $frame ) {
            if ( ! FormFieldFrame::isNativeTag($frame) || ! $this->hasNativeContainerAttributes($frame) ) {
                return null;
            }
            // A frame that states nothing adds an editor level and nothing else.
            if ( ! $this->isBareFrame($frame) ) {
                $nested = array($this->nativeContainerGroup($frame, $nested));
            }
        }
        return $nested[0] ?? null;
    }

    /**
     * A wrapper the tree shells around one control is already part of that
     * control's field box or of its own box, so each box the finding
     * encloses it in keeps only the frames still unshelled.
     *
     * @param array<string, mixed> $block The shelled block, or a shell around it.
     * @param list<DOMElement>     $elements The wrapper chain the tree shells.
     * @return array<string, mixed>
     */
    private function withoutShelledFieldBox(array $block, array $elements): array
    {
        if ( ! isset($block['form_control_index']) ) {
            $inner = $block['innerBlocks'] ?? array();
            if ( 1 === count($inner) && ('core/group' === ($block['blockName'] ?? '') || str_ends_with((string) ($block['blockName'] ?? ''), '/layout-shell')) ) {
                $block['innerBlocks'] = array($this->withoutShelledFieldBox($inner[0], $elements));
            }
            return $block;
        }
        $index = $block['form_control_index'];
        $fieldFrames = $this->unshelledFrames($this->fieldBoxes[$index] ?? array(), $elements);
        if ( count($fieldFrames) !== count($this->fieldBoxes[$index] ?? array()) ) {
            $this->fieldBoxes[$index] = $fieldFrames;
            $this->annotateBox($block, '_form_field_box', $fieldFrames);
        }
        $controlFrames = $this->unshelledFrames($this->controlBoxes[$index] ?? array(), $elements);
        if ( count($controlFrames) !== count($this->controlBoxes[$index] ?? array()) ) {
            $this->controlBoxes[$index] = $controlFrames;
            $this->annotateBox($block, '_form_control_box', $controlFrames);
        }
        return $block;
    }

    /**
     * @param list<DOMElement> $frames
     * @param list<DOMElement> $elements
     * @return list<DOMElement>
     */
    private function unshelledFrames(array $frames, array $elements): array
    {
        return array_values(array_filter($frames, static fn (DOMElement $frame): bool => array() === array_filter($elements, static fn (DOMElement $shelled): bool => $shelled->isSameNode($frame))));
    }

    /**
     * The elements that frame one field, outermost first, split at the caption
     * level: the field box carries each ancestor that holds only this control
     * and its label, ending at the frame that holds the caption — the
     * control's label, or the outermost exclusive frame containing both.
     * Frames between the caption level and the control hold the control
     * alone, so they are its own box. A fieldset groups fields, so it bounds
     * both boxes; so does any ancestor holding other content.
     *
     * @return array{field: list<DOMElement>, control: list<DOMElement>}
     */
    private function fieldAndControlBoxes(DOMElement $control, ?DOMElement $label): array
    {
        $field = array();
        $own = array();
        $path = $control;
        for ($node = $control->parentNode; $node instanceof DOMElement && ! $node->isSameNode($this->form); $node = $node->parentNode) {
            if ('fieldset' === strtolower($node->tagName) || 1 !== $this->containedControlCount($node)) {
                break;
            }
            // A label's own children are its caption; a wrapper's must be the path or the label.
            foreach (null !== $label && $node->isSameNode($label) ? array() : $node->childNodes as $child) {
                if ($child instanceof DOMElement
                    && ! $child->isSameNode($path)
                    && ! (null !== $label && ($child->isSameNode($label) || $this->contains($child, $label)))
                ) {
                    break 2;
                }
            }
            if ( null !== $label && ( $node->isSameNode($label) || $this->contains($node, $label) ) ) {
                array_unshift($field, $node);
            } else {
                array_unshift($own, $node);
            }
            $path = $node;
        }
        return array('field' => $field, 'control' => $own);
    }

    /**
     * A control's label rides on the control only when it wraps the control
     * or stands beside it. A label beside a wrapper that holds the input (or
     * in a caption row of its own) is the field's caption row: it is lowered
     * as flow content at its source position, so its classes stay on its own
     * element and the control's wrapper keeps the control alone.
     */
    private function isFlowLabel(DOMElement $label, DOMElement $control): bool
    {
        $parent = $label->parentNode;

        return $parent instanceof DOMElement
            && ! $parent->isSameNode($control->parentNode)
            && ! $this->contains($label, $control);
    }

    /** How many of the build's inventory controls the element contains. */
    private function containedControlCount(DOMElement $element): int
    {
        $entry = $this->containedControls[spl_object_id($element)] ?? null;

        return null !== $entry && $entry['element']->isSameNode($element) ? $entry['count'] : 0;
    }

    private function contains(DOMElement $ancestor, DOMElement $node): bool
    {
        for ($parent = $node->parentNode; null !== $parent; $parent = $parent->parentNode) {
            if ($parent->isSameNode($ancestor)) {
                return true;
            }
        }
        return false;
    }
}
