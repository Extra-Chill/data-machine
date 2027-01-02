<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlLabel;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleAttributeMapper;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NativeControlState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use DOMElement;
use DOMNode;
use DOMText;

/** Builds provider-neutral form and control metadata from source DOM. */
final class FormControlMetadataBuilder
{
    /** How far a control's own field wrapper may sit above it. */
    private const FIELD_WRAPPER_DEPTH = 4;

    /** A field description reads as a note, not an article; bound it like other in-form copy. */
    private const MAX_DESCRIPTION_LENGTH = 240;

    /** Context selectors are more numerous than control styling hooks; exhaustion is explicit. */
    private const MAX_CONTEXT_CLASSES = 64;

    /** Inline formatting is bounded like the copy it decorates; beyond it the plain text stays the contract. */
    private const MAX_CONTEXT_RICH_TEXT_LENGTH = 2000;

    /** Attribute-free text formatting elements a button's rich text keeps as label parts. */
    private const BUTTON_LABEL_PART_TAGS = array( 'b', 'code', 'em', 'i', 'mark', 's', 'small', 'span', 'strong', 'sub', 'sup', 'u' );

    private ?FormPresentationGraphBuilder $formPresentationGraph = null;

    private static int $formMetadataBuilds = 0;

    /**
     * Full form metadata builds ({@see self::form()}) since process start;
     * observable for tests. Each walks every control's context, typography
     * and hidden state, so callers that need only where a form submits read
     * {@see self::submission()} instead (#6731).
     */
    public static function formMetadataBuilds(): int
    {
        return self::$formMetadataBuilds;
    }

    /**
     * Where and how a form submits: its authored action and lower-cased
     * method, '' when absent. Shared with {@see self::form()} so both read
     * the same values.
     *
     * @return array{action: string, method: string}
     */
    public static function submission(DOMElement $form): array
    {
        return array(
            'action' => SourceDom::attr($form, 'action'),
            'method' => strtolower(SourceDom::attr($form, 'method')),
        );
    }

    /**
     * @param HtmlTransformerSession|null $session Source stylesheets for the form presentation graph's
     *     typography, paint and hidden-state cascade; without one those facts are not resolved.
     * @param Closure(DOMElement): list<string>|null $controlCarrierClasses Registered author-selector wrapper classes.
     * @param Closure(DOMElement): string|null $richTextContent The element's inline content as the RichText HTML
     *     the page conversion keeps (formatting hooks as semantic mark carriers), or '' when the copy carries
     *     no inline markup that is safe to carry.
     */
    public function __construct(
        private readonly ?ElementPresentationResolver $presentation = null,
        private readonly ?HtmlTransformerSession $session = null,
        private readonly ?Closure $richTextContent = null,
        private readonly ?Closure $controlCarrierClasses = null,
        private readonly ?StyleResolver $styleResolver = null
    ) {
    }

    /**
     * @param list<DOMElement>|null $manifestControls Explicit provider inventory.
     * @param list<DOMElement>|null $emittedElements Elements corresponding to emitted metadata rows.
     * @return array<int, array<string, mixed>>
     */
    public function controls(DOMElement $form, array $additionalControls = array(), ?array $manifestControls = null, ?array &$emittedElements = null): array
    {
        if ( array() !== $additionalControls ) {
            return $this->buildControls($form, $additionalControls, $manifestControls, $emittedElements);
        }
        // The control inventory, the fallback finding and the runtime island
        // of one form dispatch read the same rows (#6789).
        [ $controls, $emittedElements ] = FormBuildScope::remember(
            $form,
            // One entry per inventory, so a manifest build does not evict
            // the form's own inventory between its readers.
            'control_metadata:' . spl_object_id($this) . ':' . (null === $manifestControls ? 'form' : implode(',', array_map(spl_object_id(...), $manifestControls))),
            array( $this, $manifestControls ),
            function () use ($form, $manifestControls): array {
                $emitted = array();
                $controls = $this->buildControls($form, array(), $manifestControls, $emitted);

                return array( $controls, $emitted );
            }
        );

        return $controls;
    }

    /**
     * @param list<DOMElement> $additionalControls
     * @param list<DOMElement>|null $manifestControls
     * @param list<DOMElement>|null $emittedElements
     * @return array<int, array<string, mixed>>
     */
    private function buildControls(DOMElement $form, array $additionalControls, ?array $manifestControls, ?array &$emittedElements): array
    {
        $controls = array();
        $emittedElements = array();
        $order = 0;
        $panels = (new FormWorkflowPanelDetector())->panels($form, FormRuntimeRequirementAnalyzer::intentControls($form));
        foreach ( $manifestControls ?? FormControlClassifier::controlElements($form, $additionalControls) as $control ) {
            $metadata = $this->control($control, in_array($control, $additionalControls, true));
            if ( array() !== $metadata ) {
                $emittedElements[] = $control;
                $marker = $this->session?->authorSelectorProjectionState()->tagMarker($control->tagName) ?? '';
                if ( '' !== $marker ) {
                    $metadata['source_tag_marker'] = $marker;
                }
                // Providers lower submit controls into button wrappers. Register
                // their source identity before the author stylesheet is projected.
                if ( 'submit' === ($metadata['type'] ?? '') && null !== $this->controlCarrierClasses ) {
                    $classes = ($this->controlCarrierClasses)($control);
                    if ( array() !== $classes ) {
                        $metadata['control_carrier_classes'] = $classes;
                    }
                }
                // A control whose wrapper the source keeps hidden (a conditional
                // field shown only by script) is not one the reader can fill in.
                // Say so, and by which declaration, so a consumer does not render
                // it as a visible or required field. The control's own
                // `display: none` is not judged: a custom checkbox hides its input
                // and stays operable through its visible label.
                $wrapper = $control->parentNode;
                $boundary = $form;
                $step = null;
                foreach ( $panels as $index => $panel ) {
                    if ( ! in_array($control, $panel['controls'], true) ) continue;
                    $metadata['workflow_step'] = array('panel' => $index, 'rendered' => ! $panel['hidden']);
                    if ( $panel['hidden'] ) {
                        $boundary = $panel['element'];
                        $step = $boundary;
                    }
                }
                // Only the panel's own hiding is step gating. Declarations
                // below it (including a decoy input's own display:none) remain
                // unconditional. Custom checkbox/radio inputs can be hidden
                // while their visible label still operates them.
                $start = null !== $step && ! in_array(FormControlClassifier::controlType($control), array('checkbox', 'radio'), true) ? $control : $wrapper;
                $hidden = ! $start instanceof DOMElement || $start->isSameNode($boundary) ? null : $this->hiddenState($start, $boundary);
                if ( null === $hidden && null !== $step && $step->parentNode instanceof DOMElement && ! $step->parentNode->isSameNode($form) ) {
                    $hidden = $this->hiddenState($step->parentNode, $form);
                }
                if ( is_array($hidden) ) {
                    $metadata['hidden'] = $hidden;
                }
                $metadata['order'] = $order;
                $controls[] = $metadata;
                ++$order;
            }
        }

        return $controls;
    }

    /** @return array<string, mixed> */
    public function form(DOMElement $form): array
    {
        // A dispatch's fallback finding and runtime island describe the same form (#6789).
        return FormBuildScope::remember($form, 'form_metadata:' . spl_object_id($this), array( $this ), fn (): array => $this->buildForm($form));
    }

    /** @return array<string, mixed> */
    private function buildForm(DOMElement $form): array
    {
        ++self::$formMetadataBuilds;
        $submission = self::submission($form);
        $metadata = array_filter(array(
            'id'           => SourceDom::attr($form, 'id'),
            'name'         => SourceDom::attr($form, 'name'),
            'class'        => SourceDom::attr($form, 'class'),
            'aria_label'   => SourceDom::attr($form, 'aria-label'),
            'action'       => $submission['action'],
            'method'       => $submission['method'],
            'enctype'      => SourceDom::attr($form, 'enctype'),
            'target'       => SourceDom::attr($form, 'target'),
            'autocomplete' => SourceDom::attr($form, 'autocomplete'),
        ), static fn (string $value): bool => '' !== $value);

        if ( $form->hasAttribute('novalidate') ) {
            $metadata['novalidate'] = true;
        }

        // Empty status output still owns a layout slot after the controls.
        $status = $form->lastElementChild;
        if ( $status instanceof DOMElement && 'status' === $status->getAttribute('role')
            && in_array(strtolower($status->tagName), array('p', 'div', 'output'), true)
            && 0 === $status->childElementCount && '' === trim($status->textContent)
            && in_array($status->getAttribute('aria-live'), array('', 'polite'), true) ) {
            $output = array('role' => 'status');
            if ( preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,79}$/D', $status->getAttribute('id')) ) {
                $output['id'] = $status->getAttribute('id');
            }
            foreach ( array('top', 'bottom') as $side ) {
                $margin = SourceDeclarations::inline($status)['margin-' . $side] ?? '';
                if ( preg_match('/^(?:-?[0-9]+(?:\.[0-9]+)?(?:px|em|rem|vh|vw|%)|0)$/Di', $margin) ) {
                    $output['margin_' . $side] = $margin;
                }
            }
            $metadata['trailing_status'] = $output;
        }

        $context = $this->inFormContext($form);
        foreach ( array( 'context_before', 'context_after' ) as $position ) {
            if ( array() !== $context[$position] ) {
                $metadata[$position] = $context[$position];
            }
        }
        if ( $context['interleaved_context'] ) {
            $metadata['interleaved_context'] = true;
        }
        if ( array() !== $context['unrepresented_context'] ) {
            $metadata['unrepresented_context'] = $context['unrepresented_context'];
        }

        return $metadata;
    }

    /** Whether the element that holds a label's whole text, or one around it inside the label, is visually hidden. */
    private function hidesText(DOMElement $label): bool
    {
        for ( $element = FormPresentationGraphBuilder::soleTextCarrier($label); $element instanceof DOMElement && ! $element->isSameNode($label); $element = $element->parentNode ) {
            if ( $this->styleResolver?->hiddenState()->isVisuallyHiddenAtRest($element) ?? false ) return true;
        }
        return false;
    }

    /**
     * Whether the element that holds a label's whole text, or one around it
     * inside the label, cuts off what the text draws beyond it at every width:
     * a long name, but also the overhang of a letter.
     */
    private function clipsText(DOMElement $label): bool
    {
        for ( $element = FormPresentationGraphBuilder::soleTextCarrier($label); $element instanceof DOMElement && ! $element->isSameNode($label); $element = $element->parentNode ) {
            $values = $this->styleResolver?->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'overflow' ))['overflow'] ?? array();
            if ( array() !== $values && array() === array_diff(array_map(CssValueInspector::comparable(...), $values), array( 'hidden', 'clip' )) ) return true;
        }
        return false;
    }

    /**
     * Copy a source puts inside its own form — an introduction above the
     * fields, a "required field" note — is content the reader sees, but it is
     * not a control, so nothing in the control manifest carries it. Record it
     * against the controls it sits around so a materialized form can keep it.
     *
     * Prose between controls is context_after anchored to the preceding
     * control selector. Unassociated labels without a unique owner remain
     * unrepresented: treating those as prose would hide an ambiguous field name.
     *
     * @return array{context_before: array<int, array<string, mixed>>, context_after: array<int, array<string, mixed>>, interleaved_context: bool, unrepresented_context: array<int, array<string, mixed>>}
     */
    private function inFormContext(DOMElement $form): array
    {
        $before = array();
        $after = array();
        $unrepresented = array();
        $interleaved = false;
        $seenControls = 0;
        $totalControls = 0;
        $precedingControl = null;

        // Copy a control already owns — its label, its field description — is
        // carried by the control manifest, so it must not also surface here.
        // A honeypot's label and field-container copy are decoys, not context.
        $claimedLabels = FormControlClassifier::honeypotCopyElements($form);
        $inferredLabels = array();
        $renderedForms = new \SplObjectStorage();
        $claimedTexts = array();
        foreach ( $form->getElementsByTagName('*') as $node ) {
            if ( ! $node instanceof DOMElement || ! FormControlClassifier::isControlElement($node) ) {
                continue;
            }
            if ( FormControlClassifier::isNonAuthoredControl($node, $renderedForms) ) {
                continue;
            }
            ++$totalControls;
            $labelElement = $this->labelElement($node);
            array_push($claimedLabels, ...SourceDom::associatedLabels($node));
            if ( $labelElement instanceof DOMElement ) {
                $claimedLabels[] = $labelElement;
            }
            // When the label element is missing or empty, the control's name
            // comes from its aria-labelledby targets, so their copy is claimed too.
            if ( ! $labelElement instanceof DOMElement || '' === $this->labelText($labelElement) ) {
                array_push($claimedLabels, ...FormControlLabel::labelledByElements($node));
            }
            array_push($inferredLabels, ...($this->precedingLabel($node)['nodes'] ?? array()));
            $description = $this->describeControl($node, $labelElement);
            // Only a resolved description is carried by the control manifest.
            // Ambiguous candidates stay unattributed, so they may still
            // surface here as form context instead of being lost.
            if ( '' !== $description['description'] ) {
                $claimedTexts[] = $description['description'];
            }
        }

        foreach ( $form->getElementsByTagName('*') as $group ) {
            if ( ! $group instanceof DOMElement ) continue;
            $groupLabel = FormControlLabel::choiceGroupLabel($group);
            if ( $groupLabel instanceof DOMElement && '' !== trim($groupLabel->textContent) && strlen(trim($groupLabel->textContent)) <= 200 ) {
                $claimedLabels[] = $groupLabel;
            }
            // The topology carries the same bounded name as the group's label.
            $captions = FormControlLabel::choiceFieldsetCaptions($group);
            $caption = preg_replace('/\s+/', ' ', trim(implode(' ', array_map(static fn (DOMElement $element): string => $element->textContent, $captions))));
            if ( is_string($caption) && strlen($caption) <= 200 ) {
                array_push($claimedLabels, ...$captions);
            }
        }

        $recorded = array();
        // Every node asks whether claimed copy contains it, so index the
        // claims once instead of scanning all of them per node.
        $claimedLabels = self::elementSet($claimedLabels);
        $inferredLabels = self::elementSet($inferredLabels);
        $allClaims = $claimedLabels + $inferredLabels;
        $claimedTexts = array_fill_keys($claimedTexts, true);
        foreach ( $form->getElementsByTagName('*') as $node ) {
            if ( ! $node instanceof DOMElement ) {
                continue;
            }
            if ( FormControlClassifier::isControlElement($node) ) {
                if ( ! FormControlClassifier::isNonAuthoredControl($node, $renderedForms) ) {
                    ++$seenControls;
                    $precedingControl = $node;
                }
                continue;
            }

            $item = $this->inFormContextCopy($node);
            if ( null === $item ) {
                continue;
            }
            // Copy a control owns is withheld, so its presentation is not resolved.
            if ( $this->isControlOwnedCopy($node, $item['text'], $allClaims, $claimedTexts)
                || $this->isRecordedCopy($node, $recorded) ) {
                continue;
            }
            // A paragraph can contain both an inferred caption and unrelated
            // copy. Keep only the latter; its original RichText would repeat the caption.
            $remaining = array() === $inferredLabels ? null : $this->unclaimedText($node, $allClaims);
            $filtered = null !== $remaining && $remaining !== $this->unclaimedText($node, $claimedLabels);
            if ( $filtered ) {
                $item['text'] = $remaining;
            }
            $item = $this->inFormContextItem($node, $form, $item);
            if ( $filtered ) {
                unset($item['rich_text']);
            }
            $recorded[] = $node;
            if ( 0 === $seenControls ) {
                $before[] = $item;
            } elseif ( $seenControls >= $totalControls ) {
                $after[] = $item;
            } else {
                $interleaved = true;
                if ( 'label' !== strtolower($node->tagName) && $precedingControl instanceof DOMElement ) {
                    $item['after_control_selector'] = SourceDom::elementSelector($precedingControl);
                    $after[] = $item;
                } else {
                    $unrepresented[] = $item;
                }
            }
        }

        return array(
            'context_before' => array_slice($before, 0, 8),
            'context_after' => array_slice($after, 0, 8),
            'interleaved_context' => $interleaved,
            'unrepresented_context' => array_slice($unrepresented, 0, 8),
        );
    }

    /**
     * The copy an in-form element contributes as context, before its
     * presentation is resolved: its type and text, or null for no context.
     *
     * @return array{type: string, text: string, level?: int}|null
     */
    private function inFormContextCopy(DOMElement $node): ?array
    {
        if ( $this->isValidationFeedbackCopy($node) ) {
            return null;
        }
        $tagName = strtolower($node->tagName);
        $text = trim((string) preg_replace('/\s+/', ' ', $node->textContent ?? ''));
        if ( '' === $text || 200 < strlen($text) ) {
            return null;
        }

        if ( 1 === preg_match('/^h([1-6])$/', $tagName, $matches) ) {
            $item = array(
                'type' => 'heading',
                'level' => (int) $matches[1],
                'text' => $text,
            );
        } elseif ( in_array($tagName, array( 'label', 'p' ), true) ) {
            // A heading or note the reader sees between the fields. Copy that
            // belongs to one control is withheld by `isControlOwnedCopy()`.
            $item = array(
                'type' => 'paragraph',
                'text' => $text,
            );
        } else {
            return null;
        }

        return $item;
    }

    /**
     * @param array{type: string, text: string, level?: int} $item The element's {@see inFormContextCopy()}.
     * @return array<string, mixed>
     */
    private function inFormContextItem(DOMElement $node, DOMElement $form, array $item): array
    {
        $item['source_selector'] = SourceDom::elementSelector($node);

        // Author rules address the element itself, so a consumer reproducing
        // this copy as a block needs the classes to re-apply those rules.
        $classes = SourceDom::boundedClassTokens(SourceDom::attr($node, 'class'), self::MAX_CONTEXT_CLASSES);
        if ( array() !== $classes ) {
            $item['class'] = implode(' ', $classes);
            $validClassCount = count(SourceDom::boundedClassTokens(SourceDom::attr($node, 'class'), self::MAX_CONTEXT_CLASSES + 1));
            if ( $validClassCount > self::MAX_CONTEXT_CLASSES ) {
                $item['classes_truncated'] = true;
            }
        }

        // A source styles in-form copy through custom properties set on
        // ancestors of the form, so classes alone cannot reproduce it; carry
        // the resolved typography the form presentation graph would report.
        $styles = $this->contextTypography($node);
        if ( array() !== $styles ) {
            $item['styles'] = $styles;
        }

        // The page conversion keeps this copy's inline formatting as nested
        // RichText marks. The contract carries the same materialized markup, so
        // a consumer rebuilding the copy as a paragraph or heading renders the
        // source's font, size and colour instead of the flattened plain text.
        $richText = null === $this->richTextContent ? '' : trim((string) ($this->richTextContent)($node));
        if ( '' !== $richText && self::MAX_CONTEXT_RICH_TEXT_LENGTH >= strlen($richText) ) {
            $item['rich_text'] = $richText;
        }

        // Status copy a form keeps hidden until it is submitted ("Thanks for
        // submitting!") is not copy the reader sees. Say so, and by which
        // declaration, so a consumer whose provider renders its own status can
        // leave it out instead of showing it permanently.
        $hidden = $this->hiddenState($node, $form);
        if ( is_array($hidden) ) {
            $item['hidden'] = $hidden;
        }

        return $item;
    }

    /** @return array<string, string>|null */
    private function hiddenState(DOMElement $element, DOMElement $boundary): ?array
    {
        return null === $this->session ? null : $this->formPresentation()->hiddenState($element, $boundary, ...$this->formStylesheets());
    }

    private function formPresentation(): FormPresentationGraphBuilder
    {
        return $this->formPresentationGraph ??= new FormPresentationGraphBuilder(selectorMatchCache: $this->session?->sourceStyleResolutionState()->selectorMatchCache);
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: string} */
    private function formStylesheets(): array
    {
        return array(
            $this->session->authorStyleAnalysis()->stylesheetAssets(true),
            $this->session->sourceStyleResolutionState()->formLayoutCss(),
        );
    }

    /**
     * Resolved typography for one context item: on the element itself, or —
     * when it declares none of it — on its sole text carrier (a `<span>`
     * inside a `<p>` title). Omitted when neither resolves anything.
     *
     * @return array<string, string>
     */
    private function contextTypography(DOMElement $node): array
    {
        if ( null === $this->session ) {
            return array();
        }
        $styles = $this->formPresentation()->typographyStyles($node, ...$this->formStylesheets());
        if ( array() !== $styles ) {
            return $styles;
        }
        $carrier = FormPresentationGraphBuilder::soleTextCarrier($node);
        return null === $carrier ? array() : $this->formPresentation()->typographyStyles($carrier, ...$this->formStylesheets());
    }

    /**
     * Whether this node's copy is already carried by a control: it sits inside
     * the element that labels the control, or it is the text the builder
     * resolved as the control's own field description.
     *
     * @param array<int, DOMNode> $claimedLabels {@see self::elementSet()}
     * @param array<string, true>    $claimedTexts  Claimed texts as keys.
     */
    private function isControlOwnedCopy(DOMElement $node, string $text, array $claimedLabels, array $claimedTexts): bool
    {
        for ( $ancestor = $node; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( self::inElementSet($claimedLabels, $ancestor) ) {
                return true;
            }
        }

        // A field's own wrapper (`<p><label for="e">Email</label><input id="e"></p>`,
        // `<p><button>Join</button></p>`) has no text of its own: everything it
        // reads is a claimed label or a control it contains.
        return isset($claimedTexts[$text]) || '' === $this->unclaimedText($node, $claimedLabels);
    }

    /**
     * Nodes keyed by object id for O(1) membership. The set keeps wrappers alive.
     *
     * @param array<int, DOMNode> $elements
     * @return array<int, DOMNode>
     */
    private static function elementSet(array $elements): array
    {
        $set = array();
        foreach ( $elements as $element ) {
            $set[spl_object_id($element)] = $element;
        }

        return $set;
    }

    /** @param array<int, DOMNode> $set {@see self::elementSet()} */
    private static function inElementSet(array $set, DOMNode $element): bool
    {
        return isset($set[spl_object_id($element)]) && $set[spl_object_id($element)]->isSameNode($element);
    }

    /**
     * Text of an element outside the claimed labels and the controls it contains.
     *
     * @param array<int, DOMNode> $claimedLabels {@see self::elementSet()}
     */
    private function unclaimedText(DOMElement $element, array $claimedLabels): string
    {
        $text = '';
        foreach ( $element->childNodes as $child ) {
            if ( self::inElementSet($claimedLabels, $child) ) {
                continue;
            }
            if ( $child instanceof DOMText ) {
                $text .= $child->textContent;
                continue;
            }
            if ( ! $child instanceof DOMElement || FormControlClassifier::isControlElement($child) ) {
                continue;
            }
            $text .= $this->unclaimedText($child, $claimedLabels);
        }

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * `getElementsByTagName('*')` walks descendants, so a nested container
     * repeats an already-recorded subtree's text; keep the outer record only.
     *
     * @param array<int, DOMElement> $recorded
     */
    private function isRecordedCopy(DOMElement $node, array $recorded): bool
    {
        foreach ( $recorded as $recordedNode ) {
            if ( SourceDom::elementContains($recordedNode, $node) ) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function control(DOMElement $control, bool $recognizedControl = false): array
    {
        if ( ! $recognizedControl && ! FormControlClassifier::isControlElement($control) ) {
            return array();
        }

        $tagName = strtolower($control->tagName);
        $type = FormControlClassifier::controlType($control);
        $labelElement = $this->labelElement($control);
        $description = $this->describeControl($control, $labelElement);
        // An option named by aria-label paints that name beside itself: the
        // copy is its caption, not help text.
        if ( in_array($type, array( 'checkbox', 'radio' ), true) && $description['description'] === $this->label($control) ) {
            $description = array( 'description' => '', 'ambiguous' => array() );
        }
        if ( 'button' === $type && FormControlClassifier::isSubmitLikeControl($control) ) {
            $type = 'submit';
        }
        $metadata = array_filter(array(
            'tag'              => $tagName,
            'selector'         => SourceDom::elementSelector($control),
            'id'               => SourceDom::attr($control, 'id'),
            'class'            => $this->classNames($control),
            'label_id'         => $labelElement instanceof DOMElement ? SourceDom::attr($labelElement, 'id') : '',
            'label_class'      => $labelElement instanceof DOMElement ? $this->classNames($labelElement) : '',
            'name'             => SourceDom::attr($control, 'name'),
            'type'             => $this->authoredInputType($control, $type),
            'role'             => SourceDom::attr($control, 'role'),
            'label'            => $this->label($control),
            'aria_haspopup'    => SourceDom::attr($control, 'aria-haspopup'),
            'aria_describedby' => SourceDom::attr($control, 'aria-describedby'),
            'placeholder'      => SourceDom::attr($control, 'placeholder'),
            'autocomplete'     => SourceDom::attr($control, 'autocomplete'),
            'pattern'          => SourceDom::attr($control, 'pattern'),
            'min'              => SourceDom::attr($control, 'min'),
            'max'              => SourceDom::attr($control, 'max'),
            'step'             => SourceDom::attr($control, 'step'),
            'maxlength'        => SourceDom::attr($control, 'maxlength'),
            'rows'             => $this->effectiveRows($control),
            'description'      => $description['description'],
        ), static fn (string $value): bool => '' !== $value);

        if ( isset($description['classes']) ) {
            $metadata['description_classes'] = $description['classes'];
        }

        // An accessible name from aria-label or aria-labelledby is not a rendered
        // label box beside the control. A provider that always renders its own
        // label element must keep that name for assistive technology only.
        if ( isset($metadata['label']) && ! $labelElement instanceof DOMElement && null === $this->precedingLabel($control) && ! in_array($type, array( 'button', 'reset', 'submit', 'hidden' ), true) ) {
            $metadata['label_visible'] = false;
        }

        // A choice drawn as a picture can keep its text for assistive technology only.
        if ( $labelElement instanceof DOMElement && in_array($type, array( 'radio', 'checkbox' ), true) && $this->hidesText($labelElement) ) {
            $metadata['choice_text_visible'] = false;
        } elseif ( $labelElement instanceof DOMElement && in_array($type, array( 'radio', 'checkbox' ), true) && $this->clipsText($labelElement) ) {
            // The label's own box does not say so: a provider that prints the
            // text in one element has to cut it off there too.
            $metadata['choice_text_clipped'] = true;
        }

        // A provider that renders its label before every control must restore
        // a caption the source renders after its control.
        if ( $labelElement instanceof DOMElement && $this->captionFollowsControl($control, $labelElement) ) {
            $metadata['label_after_control'] = true;
        }

        // More than one candidate means the text cannot be safely attributed to
        // this control alone; the caller surfaces it as a diagnostic instead of
        // guessing, via this internal marker stripped before publication.
        if ( array() !== $description['ambiguous'] ) {
            $metadata['_unresolved_description_candidates'] = array_slice($description['ambiguous'], 0, 4);
        }

        // A link the author gave a button role names its action by its text,
        // exactly as a native button does; a provider control needs that wording.
        if ( 'a' === $tagName && 'button' === strtolower(SourceDom::attr($control, 'role')) ) {
            $text = $this->buttonText($control);
            if ( '' !== $text ) {
                $metadata['text'] = $text;
                $metadata += $this->buttonCaptionAndName($control, $text);
            }
        }

        if ( in_array($type, array( 'button', 'reset', 'submit' ), true) ) {
            $text = $this->buttonText($control);
            if ( '' !== $text ) {
                $metadata['text'] = $text;
                $metadata += $this->buttonCaptionAndName($control, $text);
                // The label element and parts describe the rendered caption;
                // a button that paints no text has neither.
                $caption = $metadata['visible_text'] ?? $text;
                $labelElement = '' !== $caption ? $this->buttonLabelElement($control, $caption) : null;
                if ( $labelElement instanceof DOMElement ) {
                    $metadata['label_classes'] = $this->classNames($labelElement);
                    // Author rules that addressed this element are projected onto its
                    // rich-text marker, so the marker travels with it. A consumer that
                    // reproduces the element without it would keep the markup and lose
                    // the styles.
                    $labelMarker = SourceDom::attr($labelElement, 'data-blocks-engine-richtext-marker');
                    if ( '' !== $labelMarker ) {
                        $metadata['label_marker'] = $labelMarker;
                    }
                } elseif ( '' !== $caption && array() !== ($parts = $this->buttonLabelParts($control, $caption)) ) {
                    $metadata['label_parts'] = $parts;
                }
                if ( array() !== ($glyphs = $this->buttonIconGlyphs($control)) ) {
                    $metadata['icon_glyphs'] = $glyphs;
                }
                if ( '' !== ($image = $this->buttonImage($control)) ) {
                    $metadata['image'] = $image;
                }
            }
            if ( null !== $this->presentation ) {
                $presentation = $this->presentation->presentationAttributes($control);
                if ( is_array($presentation['style'] ?? null) && array() !== $presentation['style'] ) {
                    $metadata['presentation'] = array( 'style' => $presentation['style'] );
                }
            }
            // A provider button block carries its paint as style attributes: the
            // class rules that painted the source control stay behind with the
            // source stylesheet, and without the stated paint the materialized
            // control takes the platform's generic button colour.
            if ( null !== $this->session ) {
                $metadata['presentation'] = $this->withSourcePaint($metadata['presentation'] ?? array(), $control);
            }
            // A provider flattens the editable label independently from its box.
            // Read the existing whole-text carrier through the form typography
            // cascade so a styled paragraph/div chain does not become button defaults.
            $carrier = FormPresentationGraphBuilder::soleTextCarrier($control);
            if ($carrier instanceof DOMElement) {
                $typography = $this->contextTypography($carrier);
                $declarations = array();
                foreach ($typography as $property => $value) {
                    $declarations[str_replace('_', '-', $property)] = $value;
                }
                $labelStyle = (new StyleAttributeMapper())->map($declarations)['style'];
                if (array() !== $labelStyle) {
                    $metadata['presentation']['style'] = array_replace_recursive($metadata['presentation']['style'] ?? array(), $labelStyle);
                }
            }
        }

        // Required validation and a visible required marker are separate source
        // facts: a `novalidate` form can still mark fields with an `*`.
        $marker = $this->requiredMarker($control);
        if ( $marker instanceof DOMElement ) {
            $metadata['required_text'] = trim($marker->textContent ?? '');
            // A visible asterisk marker is read into the label text. It now
            // travels as the required text, so the label keeps only its own
            // words and the separator, as it does beside a decorative marker.
            if ( ! SourceDom::isAriaHidden($marker) && isset($metadata['label']) && is_string($metadata['label'])
                && 1 === preg_match('/^\*{1,4}$/D', $metadata['required_text'])
                && 1 === preg_match('/^(.*?\S)(\s*)' . preg_quote($metadata['required_text'], '/') . '\s*$/u', $metadata['label'], $markedLabel)
            ) {
                $metadata['label'] = $markedLabel[1] . ( '' !== $markedLabel[2] ? ' ' : '' );
            }
        }
        if ( $control->hasAttribute('required') || 'true' === strtolower(trim(SourceDom::attr($control, 'aria-required'))) ) {
            $metadata['required'] = true;
            if ( ! $marker instanceof DOMElement ) {
                $metadata['required_indicator'] = false;
            }
        }
        if ( isset($metadata['label']) && is_string($metadata['label']) && 1 === preg_match('/^(.*?)(?:\s*\(\s*required\s*\))\s*$/iu', $metadata['label'], $requiredLabel) ) {
            $metadata['label'] = trim($requiredLabel[1]);
            $metadata['required'] = true;
            if ( '' === ($metadata['required_text'] ?? '') ) {
                $metadata['required_text'] = '(required)';
            }
        }
        if ( '' !== ($metadata['required_text'] ?? '') ) {
            unset($metadata['required_indicator']);
        }
        foreach ( array( 'readonly', 'checked', 'multiple' ) as $attribute ) {
            if ( $control->hasAttribute($attribute) ) {
                $metadata[$attribute] = true;
            }
        }
        if ( self::isDisabled($control) ) {
            $metadata['disabled'] = true;
        }

        $value = SourceDom::attr($control, 'value');
        if ( '' !== $value && 'select' !== $tagName ) {
            $metadata['value'] = $value;
        }
        // Typed current/default facts travel with the control to a form provider.
        $nativeState = NativeControlState::payload($control);
        if ( null !== $nativeState ) {
            $metadata['native_state'] = $nativeState;
        }

        if ( 'select' === $tagName ) {
            $options = $this->withDisplayedSelection($control, $this->options($control));
            if ( array() !== $options ) {
                $metadata['options'] = $options;
            }
        }
        if ( ! isset($metadata['options']) ) {
            $listboxOptions = $this->ownedListboxOptions($control);
            if ( array() !== $listboxOptions ) {
                $metadata['options'] = $listboxOptions;
            }
        }
        $sourceSelect = $this->adjacentChoiceSelect($control);
        if ( $sourceSelect instanceof DOMElement ) {
            // Keep the visible trigger and the native value carrier as separate
            // controls in the topology, but connect their source evidence here.
            $metadata['options'] = $this->options($sourceSelect);
            $metadata['choice_source_selector'] = SourceDom::elementSelector($sourceSelect);
            if ( $sourceSelect->hasAttribute('required') || 'true' === strtolower(trim($sourceSelect->getAttribute('aria-required'))) ) {
                $metadata['required'] = true;
            }
        }
        // A button that opens a list of choices is a field, not an action, so
        // the same holds for its accessible name: the page shows any text that
        // aria-labelledby points to on its own.
        if ( 'button' === $type && isset($metadata['options'], $metadata['label']) && null === $this->labelElement($control) ) {
            $metadata['label_visible'] = false;
        }

        return $metadata;
    }

    /**
     * State the paint the source cascade resolves for a button control in its
     * provider presentation. Block presentation attributes leave class-owned
     * shorthand background paint in the projected stylesheet on purpose (the
     * source keeps owning it across responsive variants), but the declaration
     * is all a form provider sees: without the stated background and text
     * colour the materialized control renders the platform's generic button
     * paint instead of the source's. A transparent or absent fill stays
     * absent — an outlined button's paint is its border, and no fill is
     * invented for it.
     *
     * @param array<string, mixed> $presentation
     */
    private function withSourcePaint(array $presentation, DOMElement $control): array
    {
        $paint = $this->formPresentation()->paintStyles($control, ...$this->formStylesheets());
        if ( array() === $paint ) {
            return $presentation;
        }
        $declarations = array();
        foreach ( array( 'color', 'background', 'background_color' ) as $key ) {
            if ( isset($paint[ $key ]) && is_string($paint[ $key ]) && '' !== $paint[ $key ] ) {
                $declarations[ 'background_color' === $key ? 'background-color' : $key ] = $paint[ $key ];
            }
        }
        if ( array() === $declarations ) {
            return $presentation;
        }
        $mapped = (new StyleAttributeMapper())->map($declarations)['style'];
        $resolved = ArrayField::array($mapped, 'color');
        $style = ArrayField::array($presentation, 'style');
        $color = ArrayField::array($style, 'color');
        foreach ( array( 'background', 'text' ) as $field ) {
            $value = trim((string) ($resolved[ $field ] ?? ''));
            if ( '' === $value || '' !== trim((string) ($color[ $field ] ?? '')) || CssValueInspector::isTransparentColor($value) ) {
                continue;
            }
            $color[ $field ] = $value;
        }
        if ( array() === $color ) {
            return $presentation;
        }
        ksort($color);
        $style['color'] = $color;
        ksort($style);
        $presentation['style'] = $style;
        return $presentation;
    }

    /** A hidden native select beside its visible trigger, possibly behind its captured popup. */
    private function adjacentChoiceSelect(DOMElement $control): ?DOMElement
    {
        if ( 'button' !== strtolower($control->tagName)
            || ( 'combobox' !== SourceDom::role($control)
                && 'listbox' !== strtolower(trim($control->getAttribute('aria-haspopup'))) ) ) {
            return null;
        }

        $next = $control->nextElementSibling;
        $key = trim(SourceDom::attr($control, CaptureEvidence::LISTBOX_TRIGGER));
        if ( '' !== $key && $next instanceof DOMElement
            && $key === trim($next->getAttribute(CaptureEvidence::LISTBOX_PANEL))
            && null !== FormControlClassifier::sourceSelectAfterCapturedPanel($next) ) {
            // Capture inserts precisely one linked popup between the visible
            // trigger and its source value carrier. Do not skip other nodes.
            $next = $next->nextElementSibling;
        }

        foreach ( array( $control->previousElementSibling, $next ) as $sibling ) {
            if ( ! $sibling instanceof DOMElement || 'select' !== strtolower($sibling->tagName) ) {
                continue;
            }
            if ( ! $sibling->hasAttribute('hidden')
                && ! ( SourceDom::isAriaHidden($sibling)
                    && '-1' === trim($sibling->getAttribute('tabindex')) ) ) {
                continue;
            }
            if ( array() !== $this->options($sibling) ) {
                return $sibling;
            }
        }

        return null;
    }

    /** @var \SplObjectStorage<DOMElement,string>|null */
    private ?\SplObjectStorage $controlLabels = null;

    public function label(DOMElement $control): string
    {
        $labels = $this->controlLabels ??= new \SplObjectStorage();
        if (isset($labels[$control])) return $labels[$control];
        return $labels[$control] = $this->readLabel($control);
    }

    private function readLabel(DOMElement $control): string
    {
        $authoredAriaLabel = SourceDom::attr($control, 'aria-label');
        $ariaLabel = trim($authoredAriaLabel);
        $label = $this->labelElement($control);
        if ( $label instanceof DOMElement && '' !== $ariaLabel ) {
            $visible = $this->visibleFieldLabel($control, $label);
            if ( '' !== $visible && trim($visible) !== $this->collapseRepeatedLabel($ariaLabel) ) {
                return $visible;
            }
        }
        if ( '' !== $ariaLabel ) {
            $collapsed = $this->collapseRepeatedLabel($ariaLabel);
            // An authored label can carry the space that separates its own text
            // from a decorative required marker rendered beside it. Reported text
            // keeps that separator, exactly as the label element's text does, so
            // the rendered line box matches the source instead of closing up.
            if ( 1 === preg_match('/\s$/u', $authoredAriaLabel)
                && $label instanceof DOMElement
                && $this->hasDecorativeRequiredMarker($label)
            ) {
                return $collapsed . ' ';
            }

            return $collapsed;
        }

        if ( $label instanceof DOMElement ) {
            $text = $this->labelText($label);
            if ( '' !== $text ) {
                return $text;
            }
        }

        $text = $this->labelledByText($control);
        return '' !== $text ? $text : ($this->precedingLabel($control)['text'] ?? '');
    }

    /**
     * The words a native field's label shows, or '' when it shows none (it is
     * hidden, or only a required marker). They name the field over an
     * aria-label, which can add wording the page never displays. Choices and
     * scripted comboboxes keep their own naming rules.
     */
    private function visibleFieldLabel(DOMElement $control, DOMElement $label): string
    {
        if ( ! in_array(strtolower($control->tagName), array( 'input', 'select', 'textarea' ), true)
            || in_array(FormControlClassifier::controlType($control), array( 'checkbox', 'radio', 'button', 'submit', 'reset', 'image', 'hidden' ), true)
            || '' === trim(str_replace('*', '', $this->renderedText($label))) ) {
            return '';
        }
        for ( $wrapper = $label->parentNode; $wrapper instanceof DOMElement && ! SourceDom::elementContains($wrapper, $control); $wrapper = $wrapper->parentNode ) {
            if ( $wrapper->hasAttribute('hidden') || ($this->styleResolver?->hiddenState()->isVisuallyHiddenAtRest($wrapper) ?? false) ) {
                return '';
            }
        }

        return $this->labelText($label);
    }

    /** @var \SplObjectStorage<DOMElement, array{text: string, nodes: list<DOMNode>, marker: DOMElement|null}|null>|null */
    private ?\SplObjectStorage $precedingLabels = null;

    /**
     * Fallback caption for a field without an authored name, plus its source copy.
     *
     * @return array{text: string, nodes: list<DOMNode>, marker: DOMElement|null}|null
     */
    public function precedingLabel(DOMElement $control): ?array
    {
        $labels = $this->precedingLabels ??= new \SplObjectStorage();
        if ( $labels->offsetExists($control) ) {
            return $labels[$control];
        }
        return $labels[$control] = $this->readPrecedingLabel($control);
    }

    /** @return array{text: string, nodes: list<DOMNode>, marker: DOMElement|null}|null */
    private function readPrecedingLabel(DOMElement $control): ?array
    {
        if ( ! in_array(strtolower($control->tagName), array('input', 'select', 'textarea'), true)
            || in_array(FormControlClassifier::controlType($control), array('button', 'submit', 'reset', 'image', 'hidden'), true)
            || ! FormControlClassifier::hasFormAncestor($control)
            || '' !== trim(SourceDom::attr($control, 'aria-label')) || $this->labelElement($control) instanceof DOMElement
            || array() !== FormControlLabel::labelledByElements($control) ) {
            return null;
        }

        $parts = array();
        $nodes = array();
        $marker = null;
        $hasText = false;
        // Stay in the control's sibling run, bounded by a previous control
        // or block. Keep the actual caption nodes so other copy is not claimed.
        for ( $node = $control->previousSibling; null !== $node; $node = $node->previousSibling ) {
            if ( $node instanceof \DOMComment ) {
                continue;
            }
            if ( ! $node instanceof DOMText && (! $node instanceof DOMElement
                || ! RichTextInlineTags::isAllowed($node->tagName) || 'img' === strtolower($node->tagName)
                || $this->subtreeHasControl($node) || $this->isValidationFeedbackCopy($node)) ) {
                break;
            }
            $part = $node instanceof DOMElement && 'br' === strtolower($node->tagName)
                ? ' ' : $this->labelTextWithoutControls($node, true);
            if ( '' === $part ) {
                continue;
            }
            if ( ! $hasText && $node instanceof DOMElement && 1 === preg_match('/^\*{1,4}$/D', trim($part)) ) {
                $marker = $node;
            }
            $hasText = $hasText || '' !== trim($part);
            $parts[] = $part;
            $nodes[] = $node;
        }
        $text = trim((string) preg_replace('/\s+/', ' ', implode('', array_reverse($parts))));
        if ( '' === $text || 1 === preg_match('/^\*+$/D', $text) ) {
            return null;
        }

        return array('text' => $this->collapseRepeatedLabel($text), 'nodes' => $nodes, 'marker' => $marker);
    }

    private function labelledByText(DOMElement $control): string
    {
        $parts = array_filter(array_map(fn (DOMElement $target): string => $this->labelText($target), FormControlLabel::labelledByElements($control)), static fn (string $part): bool => '' !== $part);

        return trim(implode(' ', $parts));
    }

    /**
     * A textarea without an authored `rows` still has an intrinsic height: HTML
     * defaults it to two rows. Report that source fact so a provider reproduces
     * the authored control height instead of imposing its own default.
     */
    private function effectiveRows(DOMElement $control): string
    {
        $rows = trim(SourceDom::attr($control, 'rows'));
        if ( 'textarea' !== strtolower($control->tagName) ) {
            return $rows;
        }
        if ( 1 === preg_match('/^[1-9][0-9]{0,3}$/D', $rows) ) {
            return $rows;
        }

        return '2';
    }

    private function authoredInputType(DOMElement $control, string $type): string
    {
        if ( 'text' !== $type ) {
            return $type;
        }
        $autocomplete = strtolower(trim(SourceDom::attr($control, 'autocomplete')));
        $legacy       = strtolower(trim(SourceDom::attr($control, 'x-autocompletetype')));
        $name         = strtolower(trim(SourceDom::attr($control, 'name')));
        if ( str_starts_with($autocomplete, 'tel') || str_starts_with($legacy, 'tel') ) {
            return 'tel';
        }
        if ( str_starts_with($autocomplete, 'email') || str_starts_with($legacy, 'email') || 'email' === $name ) {
            return 'email';
        }

        return $type;
    }

    public function readableLabel(DOMElement $control): string
    {
        $label = $this->label($control);
        if ( '' === $label ) {
            $label = SourceDom::attr($control, 'aria-label');
        }
        foreach ( array( 'placeholder', 'name' ) as $attribute ) {
            if ( '' === $label ) {
                $label = SourceDom::attr($control, $attribute);
            }
        }

        $type = FormControlClassifier::controlType($control);
        if ( '' === $label && FormControlClassifier::isSubmitLikeControl($control) ) {
            $label = trim(preg_replace('/\s+/', ' ', $control->textContent ?? '') ?? '');
        }

        return '' !== $label ? $label : ( 'select' === $type ? 'Select option' : ucfirst($type) );
    }

    /** Label associated by `for`; wrapping labels are handled with their control. */
    public function associatedLabel(DOMElement $control): ?DOMElement
    {
        return SourceDom::associatedLabel($control);
    }

    /** A standalone required indicator also supplies provider presentation identity. */
    public function requiredMarker(DOMElement $control): ?DOMElement
    {
        $label = $this->labelElement($control);
        if ( ! $label instanceof DOMElement ) {
            return $this->precedingLabel($control)['marker'] ?? null;
        }
        // A visible asterisk element marks a field only when the control is
        // required; a decorative (aria-hidden) one marks it either way.
        $required = $control->hasAttribute('required') || 'true' === strtolower(trim(SourceDom::attr($control, 'aria-required')));
        foreach ( $label->getElementsByTagName('*') as $marker ) {
            $text = trim($marker->textContent ?? '');
            if ( ( 'span' === strtolower($marker->tagName) && 'true' === strtolower(SourceDom::attr($marker, 'aria-hidden')) && preg_match('/^\*{1,4}$/D', $text) )
                || ( $required && ! FormControlClassifier::isControlElement($marker) && 1 === preg_match('/^\*{1,4}$/D', $text) )
                || 1 === preg_match('/^\(\s*required\s*\)$/iu', $text)
            ) {
                return $marker;
            }
        }
        return null;
    }

    /**
     * Whether the label's caption follows the control in document order: a
     * sibling label after it, or a wrapping label whose first content is it.
     */
    private function captionFollowsControl(DOMElement $control, DOMElement $label): bool
    {
        for ( $node = $control->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $node->isSameNode($label) ) {
                return $this->contentStartsWith($label, $control);
            }
        }
        $follows = self::followsOutsideAncestry($label, $control);
        if ( null !== $follows ) {
            return $follows;
        }
        $xpath = new \DOMXPath($control->ownerDocument);
        return (int) $xpath->evaluate('count(preceding::*)', $label) > (int) $xpath->evaluate('count(preceding::*)', $control);
    }

    /**
     * Whether `$later` comes after `$earlier` in document order, read from
     * their nearest common ancestor's children instead of counting every
     * preceding element of the document twice per control (#6752). When
     * neither contains the other, that is exactly whether `$later` has more
     * preceding elements. Null when one contains the other or they share no
     * ancestor, which the count answers.
     */
    private static function followsOutsideAncestry(DOMElement $later, DOMElement $earlier): ?bool
    {
        $laterChain = array();
        for ( $node = $later; null !== $node; $node = $node->parentNode ) {
            $laterChain[] = $node;
        }
        $branches = array();
        foreach ( $laterChain as $position => $node ) {
            $branches[spl_object_id($node)] = $position;
        }
        $earlierBranch = null;
        for ( $node = $earlier; null !== $node; $node = $node->parentNode ) {
            $position = $branches[spl_object_id($node)] ?? null;
            if ( null !== $position && $laterChain[$position]->isSameNode($node) ) {
                if ( 0 === $position || null === $earlierBranch ) {
                    return null;
                }
                $laterBranch = $laterChain[$position - 1];
                for ( $sibling = $earlierBranch->nextSibling; null !== $sibling; $sibling = $sibling->nextSibling ) {
                    if ( $sibling->isSameNode($laterBranch) ) {
                        return true;
                    }
                }

                return false;
            }
            $earlierBranch = $node;
        }

        return null;
    }

    private function contentStartsWith(DOMElement $container, DOMElement $control): bool
    {
        foreach ( $container->childNodes as $child ) {
            if ( $child->isSameNode($control) ) {
                return true;
            }
            if ( $child instanceof DOMElement ) {
                if ( $this->contentStartsWith($child, $control) ) {
                    return true;
                }
                if ( '' !== trim($child->textContent) ) {
                    return false;
                }
            } elseif ( '' !== trim($child->textContent) ) {
                return false;
            }
        }
        return false;
    }

    public function labelElement(DOMElement $control): ?DOMElement
    {
        return FormControlLabel::element($control);
    }

    /**
     * A field's own helper/description copy — "Link to your design work…"
     * under a Portfolio URL input — is neither the label nor the control, so
     * neither the label lookup above nor the control manifest carries it. A
     * consumer materializing this field onto a provider block (Jetpack's
     * per-field `helpText` attribute, for one) needs that text attached to
     * the specific control it describes, not folded into a form-wide bucket
     * it cannot be positioned from.
     *
     * Read it the same way `FormControlLabel::element()` reads a positional label:
     * only from a wrapper this control exclusively owns, so the text cannot
     * actually belong to a sibling field instead. More than one qualifying
     * candidate in that wrapper cannot be safely attributed either, so it is
     * reported as ambiguous rather than guessed at.
     *
     * @return array{description: string, classes?: array<int, string>, ambiguous: array<int, string>}
     */
    private function describeControl(DOMElement $control, ?DOMElement $labelElement): array
    {
        $depth = 0;
        for ( $wrapper = $control->parentNode; $wrapper instanceof DOMElement && $depth < self::FIELD_WRAPPER_DEPTH; $wrapper = $wrapper->parentNode, ++$depth ) {
            if ( in_array(strtolower($wrapper->tagName), array( 'form', 'fieldset', 'body', 'html' ), true) ) {
                break;
            }

            $controls = FormControlClassifier::controlElements($wrapper);
            // A wrapper shared with another control cannot say which one nearby copy belongs to.
            if ( 1 !== count($controls) || ! $controls[0]->isSameNode($control) ) {
                break;
            }

            $candidates = $this->descriptionCandidates($wrapper, $control, $labelElement);
            if ( 1 === count($candidates) ) {
                return array(
                    'description' => $this->collapsedElementText($candidates[0]),
                    'classes' => SourceDom::boundedClassTokens(SourceDom::attr($candidates[0], 'class'), 16),
                    'ambiguous' => array(),
                );
            }
            if ( 1 < count($candidates) ) {
                return array(
                    'description' => '',
                    'ambiguous' => array_map(fn (DOMElement $candidate): string => $this->collapsedElementText($candidate), $candidates),
                );
            }
        }

        return array( 'description' => '', 'ambiguous' => array() );
    }

    /**
     * Text-bearing descendants of an exclusively-owned field wrapper, other
     * than the control itself and its label. Ancestors of an already-found
     * candidate are skipped so a wrapping element is not double-counted with
     * the specific element that actually carries the text.
     *
     * @return array<int, DOMElement>
     */
    private function descriptionCandidates(DOMElement $wrapper, DOMElement $control, ?DOMElement $labelElement): array
    {
        $candidates = array();
        $listbox = $this->ownedListboxPanel($control);
        $honeypotCopy = self::elementSet(FormControlClassifier::honeypotCopyElements($wrapper));
        $labels = SourceDom::associatedLabels($control);
        // Preserve the single wrapping label's leading-name/trailing-helper
        // convention, but never read another associated label as helper copy.
        $excludedLabels = self::elementSet(array_merge(
            array_filter($labels, static fn (DOMElement $label): bool => 1 < count($labels) || ! $labelElement instanceof DOMElement || ! $label->isSameNode($labelElement)),
            $this->precedingLabel($control)['nodes'] ?? array()
        ));
        foreach ( $wrapper->getElementsByTagName('*') as $node ) {
            if ( ! $node instanceof DOMElement ) {
                continue;
            }
            // First, because the checks below read the node's whole subtree.
            if ( SourceDom::elementContains($control, $node) || SourceDom::elementContains($node, $control) ) {
                continue;
            }
            // A choice list can hold hundreds of options, none of them help text.
            if ( $listbox instanceof DOMElement && $this->isOwnedListboxCopy($node, $listbox) ) {
                continue;
            }
            if ( $this->isValidationFeedbackCopy($node) ) {
                continue;
            }
            if ( $this->isControlOwnedCopy($node, $this->collapsedElementText($node), $honeypotCopy, array()) ) {
                continue;
            }
            if ( $this->isControlOwnedCopy($node, $this->collapsedElementText($node), $excludedLabels, array()) ) {
                continue;
            }
            if ( $labelElement instanceof DOMElement ) {
                // A wrapping label owns both the visible name and any helper copy
                // after the control. Skip the name (it does not follow the control);
                // keep the helper so it is not folded into the label string.
                if ( SourceDom::elementContains($labelElement, $control) ) {
                    // Helper copy follows the control only when the visible name
                    // already preceded it. `<label><input> Name</label>` keeps
                    // that trailing copy as the label, not a description.
                    if ( ! $this->nodeFollowsControl($node, $control, $wrapper)
                        || ! $this->wrappingLabelHasLeadingName($labelElement)
                    ) {
                        continue;
                    }
                } elseif ( SourceDom::elementContains($labelElement, $node) || SourceDom::elementContains($node, $labelElement) ) {
                    continue;
                }
            }
            // Provider help is rendered independently of the source CSS box.
            // Preserve resolved hidden state as well as inherited aria-hidden.
            $hidden = ($this->styleResolver?->hiddenState()->isVisuallyHiddenAtRest($node) ?? false)
                || null !== $this->hiddenState($node, $wrapper);
            for ( $ancestor = $node; $ancestor instanceof DOMElement && ! $ancestor->isSameNode($wrapper); $ancestor = $ancestor->parentNode ) {
                if ( $ancestor->hasAttribute('hidden')
                    || 'true' === strtolower(SourceDom::attr($ancestor, 'aria-hidden'))
                    || ($this->presentation?->conditionalStyle()->isDisplayNoneAtEveryViewport($ancestor) ?? false) ) {
                    $hidden = true;
                    break;
                }
            }
            if ( $hidden ) {
                continue;
            }
            $alreadyCounted = false;
            foreach ( $candidates as $existing ) {
                if ( SourceDom::elementContains($existing, $node) ) {
                    $alreadyCounted = true;
                    break;
                }
            }
            if ( $alreadyCounted ) {
                continue;
            }

            $text = $this->collapsedElementText($node);
            if ( '' === $text || self::MAX_DESCRIPTION_LENGTH < strlen($text) ) {
                continue;
            }
            $candidates[] = $node;
        }

        return $candidates;
    }

    /**
     * Field live regions are runtime validation, not permanent helper/context
     * copy. Also exclude their text carriers and containers, so nesting cannot
     * smuggle feedback back into either collection path.
     */
    private function isValidationFeedbackCopy(DOMElement $node): bool
    {
        $regions = array($node);
        foreach ( $node->getElementsByTagName('*') as $descendant ) {
            $regions[] = $descendant;
        }
        for ( $ancestor = $node->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( in_array(strtolower($ancestor->tagName), array( 'form', 'body', 'html' ), true) ) {
                break;
            }
            $regions[] = $ancestor;
        }
        foreach ( $regions as $region ) {
            if ( ! $region->hasAttribute('aria-live') && ! in_array(SourceDom::role($region), array( 'alert', 'status' ), true) ) {
                continue;
            }
            for ( $wrapper = $region->parentNode; $wrapper instanceof DOMElement; $wrapper = $wrapper->parentNode ) {
                if ( in_array(strtolower($wrapper->tagName), array( 'form', 'fieldset', 'body', 'html' ), true) ) {
                    break;
                }
                $controls = FormControlClassifier::controlElements($wrapper);
                if ( array() !== $controls ) {
                    if ( 1 === count($controls) ) {
                        return true;
                    }
                    break;
                }
            }
        }
        return false;
    }

    private function collapsedElementText(DOMElement $element): string
    {
        return trim(preg_replace('/\s+/', ' ', $element->textContent ?? '') ?? '');
    }

    private function classNames(DOMElement $element): string
    {
        $classes = SourceDom::attr($element, 'class');
        // Bound by the authored attribute, not a prefix that can drop variant classes.
        return implode(' ', SourceDom::boundedClassTokens($classes, strlen($classes)));
    }

    public function submitText(DOMElement $control, string $fallback): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $control->textContent ?? '') ?? '');
        if ( '' !== $text ) {
            return $text;
        }

        $value = trim(SourceDom::attr($control, 'value'));
        return '' !== $value ? $value : $fallback;
    }

    /**
     * Option rows inside a listbox popup owned by this control are an auxiliary
     * option set (a country-code selector, for one), not free field copy.
     *
     * @return array<int, array<string, mixed>>
     */
    private function ownedListboxOptions(DOMElement $control): array
    {
        $panel = $this->ownedListboxPanel($control);
        if ( ! $panel instanceof DOMElement ) {
            return array();
        }

        $options = array();
        foreach ( $panel->getElementsByTagName('*') as $option ) {
            if ( ! $option instanceof DOMElement || 'option' !== SourceDom::role($option) ) {
                continue;
            }
            $label = $this->collapsedElementText($option);
            if ( '' === $label ) {
                continue;
            }
            $value = $option->getAttribute('data-value');
            $row = array(
                'label' => $label,
                'value' => '' === $value ? $label : $value,
            );
            if ( 'true' === strtolower(trim($option->getAttribute('aria-selected'))) ) {
                $row['selected'] = true;
            }
            if ( 'true' === strtolower(trim($option->getAttribute('aria-disabled'))) ) {
                $row['disabled'] = true;
            }
            $options[] = $row;
        }

        return $options;
    }

    /**
     * A listbox panel is owned by the control that pops it up: the capture
     * trigger/panel pair, an aria-controls reference, or a nested listbox
     * beside an aria-haspopup=listbox trigger.
     */
    private function ownedListboxPanel(DOMElement $control): ?DOMElement
    {
        $key = trim(SourceDom::attr($control, CaptureEvidence::LISTBOX_TRIGGER));
        $document = $control->ownerDocument;
        if ( '' !== $key && $document instanceof \DOMDocument ) {
            foreach ( $document->getElementsByTagName('*') as $candidate ) {
                if ( $candidate instanceof DOMElement && $candidate->getAttribute(CaptureEvidence::LISTBOX_PANEL) === $key ) {
                    return $candidate;
                }
            }
        }

        if ( 'listbox' !== strtolower(trim(SourceDom::attr($control, 'aria-haspopup'))) ) {
            return null;
        }

        foreach ( SourceDom::tokens(SourceDom::attr($control, 'aria-controls')) as $id ) {
            if ( '' === $id ) {
                continue;
            }
            $target = $this->elementById($control, $id);
            if ( $target instanceof DOMElement && null !== ( $panel = $this->referencedListbox($target) ) ) {
                return $panel;
            }
        }

        return $this->nestedListboxPanel($control);
    }

    private function referencedListbox(DOMElement $element): ?DOMElement
    {
        if ( $this->isListboxPanel($element) ) {
            return $element;
        }
        foreach ( $element->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && 'listbox' === SourceDom::role($candidate) ) {
                return $element;
            }
        }

        return null;
    }

    private function nestedListboxPanel(DOMElement $control): ?DOMElement
    {
        $depth = 0;
        for ( $wrapper = $control->parentNode; $wrapper instanceof DOMElement && $depth < self::FIELD_WRAPPER_DEPTH; $wrapper = $wrapper->parentNode, ++$depth ) {
            if ( in_array(strtolower($wrapper->tagName), array( 'form', 'fieldset', 'body', 'html' ), true) ) {
                break;
            }
            foreach ( $wrapper->getElementsByTagName('*') as $candidate ) {
                if ( ! $candidate instanceof DOMElement || 'listbox' !== SourceDom::role($candidate) ) {
                    continue;
                }
                if ( SourceDom::elementContains($control, $candidate) || $this->panelOwnedByOtherTrigger($candidate, $control) ) {
                    continue;
                }

                return $candidate;
            }
        }

        return null;
    }

    private function panelOwnedByOtherTrigger(DOMElement $panel, DOMElement $control): bool
    {
        $ownKey = trim(SourceDom::attr($control, CaptureEvidence::LISTBOX_TRIGGER));
        for ( $node = $panel; $node instanceof DOMElement; $node = $node->parentNode ) {
            $key = trim($node->getAttribute(CaptureEvidence::LISTBOX_PANEL));
            if ( '' === $key ) {
                continue;
            }

            return $key !== $ownKey;
        }

        return false;
    }

    private function isListboxPanel(DOMElement $element): bool
    {
        return 'listbox' === SourceDom::role($element)
            || '' !== trim($element->getAttribute(CaptureEvidence::LISTBOX_PANEL));
    }

    private function isOwnedListboxCopy(DOMElement $node, DOMElement $panel): bool
    {
        if ( SourceDom::elementContains($panel, $node) ) {
            return true;
        }

        return SourceDom::elementContains($node, $panel)
            && $this->collapsedElementText($node) === $this->collapsedElementText($panel);
    }

    private function elementById(DOMElement $context, string $id): ?DOMElement
    {
        $document = $context->ownerDocument;
        if ( '' === $id || ! $document instanceof \DOMDocument ) {
            return null;
        }
        $found = $document->getElementById($id);
        if ( $found instanceof DOMElement ) {
            return $found;
        }
        foreach ( $document->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement && $candidate->getAttribute('id') === $id ) {
                return $candidate;
            }
        }

        return null;
    }

    /** Whether the control is disabled itself or by a fieldset around it, whose first legend stays enabled. */
    private static function isDisabled(DOMElement $control): bool
    {
        if ( $control->hasAttribute('disabled') ) {
            return true;
        }
        for ( $child = $control, $node = $control->parentNode; $node instanceof DOMElement; $child = $node, $node = $node->parentNode ) {
            if ( 'fieldset' !== strtolower($node->tagName) || ! $node->hasAttribute('disabled') ) {
                continue;
            }
            for ( $first = $node->firstElementChild; null !== $first && 'legend' !== strtolower($first->tagName); $first = $first->nextElementSibling );
            if ( null === $first || ! $first->isSameNode($child) ) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int, array<string, mixed>> */
    public function options(DOMElement $select): array
    {
        $options = array();
        foreach ( $select->getElementsByTagName('option') as $option ) {
            if ( ! $option instanceof DOMElement ) {
                continue;
            }

            $value = SourceDom::attr($option, 'value');
            $optionMetadata = array(
                'label' => trim(preg_replace('/\s+/', ' ', $option->textContent ?? '') ?? ''),
                // An explicit empty value is a placeholder semantic, not a missing value.
                'value' => $option->hasAttribute('value') ? $value : trim($option->textContent ?? ''),
            );
            if ( $option->hasAttribute('selected') ) {
                $optionMetadata['selected'] = true;
            }
            $group = $option->parentNode;
            $disabled = $option->hasAttribute('disabled')
                || ( $group instanceof DOMElement && 'optgroup' === strtolower($group->tagName) && $group->hasAttribute('disabled') );
            if ( $disabled ) {
                $optionMetadata['disabled'] = true;
            }
            // The select's prompt: an empty answer shown at first or not offered,
            // or a text shown at first that can't be chosen again. An option
            // without a `value` answers with its text.
            $selected = $option->hasAttribute('selected');
            if ( $option->hasAttribute('value') ? '' === trim($value) && ( $disabled || $selected ) : $disabled && $selected ) {
                $optionMetadata['placeholder'] = true;
            }

            $options[] = $optionMetadata;
        }

        return $options;
    }

    /**
     * Mark the option a single-line select shows when none declares `selected`.
     *
     * HTML displays the first enabled option as the select's answer, and the
     * capture's native state records which option the source showed. A
     * provider reads `selected` as the field's default; without it a provider
     * prepends its own prompt ("Select an option") the source never shows.
     * An empty-value option shown this way is the field's prompt, flagged as
     * an explicitly selected empty option is.
     *
     * @param array<int, array<string, mixed>> $options
     * @return array<int, array<string, mixed>>
     */
    private function withDisplayedSelection(DOMElement $select, array $options): array
    {
        if ( array() === $options || $select->hasAttribute('multiple') || 1 < (int) SourceDom::attr($select, 'size') ) {
            return $options;
        }
        foreach ( $options as $option ) {
            if ( ! empty($option['selected']) ) {
                return $options;
            }
        }

        $displayed = null;
        $state = NativeControlState::attributes($select);
        if ( null !== $state && isset($state['options']) && count($state['options']) === count($options) ) {
            foreach ( $state['options'] as $index => $option ) {
                if ( true === ($option['initialSelected'] ?? false) ) {
                    $displayed = $index;
                    break;
                }
            }
        } else {
            $index = 0;
            foreach ( $select->getElementsByTagName('option') as $option ) {
                if ( ! $option instanceof DOMElement ) {
                    continue;
                }
                $group = $option->parentNode;
                if ( ! $option->hasAttribute('disabled') && ! ( $group instanceof DOMElement && 'optgroup' === strtolower($group->tagName) && $group->hasAttribute('disabled') ) ) {
                    $displayed = $index;
                    break;
                }
                ++$index;
            }
        }
        if ( null === $displayed || ! isset($options[$displayed]) ) {
            return $options;
        }

        $options[$displayed]['selected'] = true;
        if ( '' === trim((string) ($options[$displayed]['value'] ?? '')) ) {
            $options[$displayed]['placeholder'] = true;
        }

        return $options;
    }

    public function labelText(DOMElement $label): string
    {
        $collapsed = preg_replace('/\s+/', ' ', $this->labelTextWithoutControls($label)) ?? '';
        $text = $this->collapseRepeatedLabel(trim($collapsed));
        if ( '' !== $text && 1 === preg_match('/\s$/u', $collapsed) && $this->hasDecorativeRequiredMarker($label) ) {
            return $text . ' ';
        }

        return $text;
    }

    private function hasDecorativeRequiredMarker(DOMElement $label): bool
    {
        foreach ( $label->getElementsByTagName('span') as $marker ) {
            if ( 'true' === strtolower(SourceDom::attr($marker, 'aria-hidden'))
                && 1 === preg_match('/^\*{1,4}$/D', trim($marker->textContent ?? ''))
            ) {
                return true;
            }
        }

        return false;
    }

    private function labelTextWithoutControls(DOMNode $node, bool $visibleOnly = false): string
    {
        if ( $visibleOnly && $node instanceof DOMElement ) {
            if ( $node->hasAttribute('hidden') ) {
                return '';
            }
            $declarations = $this->styleResolver?->authorViewport->collapsed($node, array( 'display', 'visibility' )) ?? SourceDeclarations::inline($node);
            if ( CssValueInspector::hidesBox($declarations) ) {
                return '';
            }
        }
        if ( XML_TEXT_NODE === $node->nodeType ) {
            return $node->textContent ?? '';
        }
        if ( $node instanceof DOMElement && 'true' === strtolower(SourceDom::attr($node, 'aria-hidden')) ) {
            return '';
        }
        if ( $node instanceof DOMElement && FormControlClassifier::isControlElement($node) ) {
            return '';
        }
        // Composite captions can contain a description paragraph alongside
        // their title. It is caption copy, not part of the field's name.
        // Keep inline required markers on the existing normalization path.
        if ( $node instanceof DOMElement && 'p' === strtolower($node->tagName)
            && in_array('description', SourceDom::classNames($node), true) ) {
            return '';
        }

        $before = '';
        $after = '';
        $seenControl = false;
        foreach ( $node->childNodes as $child ) {
            if ( $this->subtreeHasControl($child) ) {
                $before .= $this->labelTextWithoutControls($child, $visibleOnly);
                $seenControl = true;
                continue;
            }
            if ( $seenControl ) {
                $after .= $this->labelTextWithoutControls($child, $visibleOnly);
                continue;
            }
            $before .= $this->labelTextWithoutControls($child, $visibleOnly);
        }

        return '' !== trim($before) ? $before : $before . $after;
    }

    private function nodeFollowsControl(DOMElement $node, DOMElement $control, DOMElement $scope): bool
    {
        $cursor = $control;
        while ( $cursor instanceof DOMNode && ! $cursor->isSameNode($scope) ) {
            for ( $sibling = $cursor->nextSibling; $sibling instanceof DOMNode; $sibling = $sibling->nextSibling ) {
                if ( $sibling instanceof DOMElement && ( $sibling->isSameNode($node) || SourceDom::elementContains($sibling, $node) ) ) {
                    return true;
                }
            }
            $cursor = $cursor->parentNode;
        }

        return false;
    }

    private function wrappingLabelHasLeadingName(DOMElement $label): bool
    {
        return '' !== trim($this->textBeforeControl($label));
    }

    private function textBeforeControl(DOMNode $node): string
    {
        if ( XML_TEXT_NODE === $node->nodeType ) {
            return $node->textContent ?? '';
        }
        if ( $node instanceof DOMElement && ( FormControlClassifier::isControlElement($node) || 'true' === strtolower(SourceDom::attr($node, 'aria-hidden')) ) ) {
            return '';
        }

        $text = '';
        foreach ( $node->childNodes as $child ) {
            if ( $this->subtreeHasControl($child) ) {
                $text .= $this->textBeforeControl($child);
                break;
            }
            $text .= $this->textBeforeControl($child);
        }

        return $text;
    }

    private function subtreeHasControl(DOMNode $node): bool
    {
        if ( $node instanceof DOMElement && FormControlClassifier::isControlElement($node) ) {
            return true;
        }
        foreach ( $node->childNodes as $child ) {
            if ( $this->subtreeHasControl($child) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A button can carry its label in a dedicated inline element that authored
     * rules address as a descendant, so the rendered line box belongs to that
     * element rather than the button. Report it, including when it declares no
     * classes, so a consumer can keep the element the source styles.
     *
     */
    private function buttonLabelElement(DOMElement $control, string $text): ?DOMElement
    {
        $labelElement = null;
        foreach ( $control->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( null !== $labelElement ) {
                    return null;
                }
                $labelElement = $child;
                continue;
            }
            if ( $child instanceof DOMText && '' !== trim($child->textContent) ) {
                return null;
            }
        }
        if ( ! $labelElement instanceof DOMElement || 'span' !== strtolower($labelElement->tagName) ) {
            return null;
        }
        if ( trim(preg_replace('/\s+/', ' ', $labelElement->textContent ?? '') ?? '') !== $text ) {
            return null;
        }
        return $labelElement;
    }

    /**
     * A caption the source composes from sibling inline text elements (a date
     * chip's month, weekday and day number, or a choice's `<strong>` title and
     * `<span>` note) keeps each element, so the rules that stack and style
     * them still reach them. A part that is not a span names its tag.
     *
     * @return list<array{classes: string, text: string, tag?: string, marker?: string}>
     */
    private function buttonLabelParts(DOMElement $control, string $text): array
    {
        $parts = array();
        foreach ( $control->childNodes as $child ) {
            if ( $child instanceof DOMText && '' === trim($child->textContent) ) {
                continue;
            }
            $tag = $child instanceof DOMElement ? strtolower($child->tagName) : '';
            if ( ! $child instanceof DOMElement || ! in_array($tag, self::BUTTON_LABEL_PART_TAGS, true) || $child->getElementsByTagName('*')->length > 0 || count($parts) >= 8 ) {
                return array();
            }
            $part = array( 'classes' => $this->classNames($child), 'text' => trim(preg_replace('/\s+/', ' ', $child->textContent ?? '') ?? '') );
            if ( 'span' !== $tag ) {
                // An empty `<i>` is an icon-font glyph, not caption text.
                if ( '' === $part['text'] ) {
                    return array();
                }
                $part['tag'] = $tag;
            }
            $marker = SourceDom::attr($child, 'data-blocks-engine-richtext-marker');
            if ( '' !== $marker ) {
                $part['marker'] = $marker;
            }
            $parts[] = $part;
        }
        if ( count($parts) < 2 || preg_replace('/\s+/', '', implode('', array_column($parts, 'text'))) !== preg_replace('/\s+/', '', $text) ) {
            return array();
        }
        return $parts;
    }

    /**
     * Empty icon-font elements beside a button's caption (`<i class="fa-solid
     * fa-paper-plane"></i>`). Their class rules paint the glyph, so a consumer
     * that rebuilds the button from its caption alone drops the icon and the
     * caption moves. Report each one's classes and its side of the caption.
     *
     * @return list<array{side: 'before'|'after', tag: string, classes: string}>
     */
    private function buttonIconGlyphs(DOMElement $control): array
    {
        $glyphs = array();
        $side = 'before';
        foreach ( $control->childNodes as $child ) {
            if ( $child instanceof DOMText ) {
                if ( '' !== trim($child->textContent) ) $side = 'after';
                continue;
            }
            if ( ! $child instanceof DOMElement ) continue;
            if ( '' !== trim($child->textContent) ) {
                $side = 'after';
                continue;
            }
            $classes = $this->classNames($child);
            if ( ! in_array(strtolower($child->tagName), array( 'i', 'span' ), true) || '' === $classes || $child->getElementsByTagName('*')->length > 0
                || $child->hasAttribute('hidden') || ($this->styleResolver?->hiddenState()->isVisuallyHiddenAtRest($child) ?? false) ) continue;
            if ( count($glyphs) >= 4 ) return array();
            $glyphs[] = array( 'side' => $side, 'tag' => strtolower($child->tagName), 'classes' => $classes );
        }
        return $glyphs;
    }

    /**
     * The picture a button shows instead of a caption (`<a class="submit"
     * title="Send"><img src="send.png"></a>`), named like the button itself.
     * It is markup, so its source resolves like every other image of the form.
     * A button with rendered text, or with several pictures, reports none.
     */
    private function buttonImage(DOMElement $control): string
    {
        $images = $control->getElementsByTagName('img');
        $image = $images->item(0);
        if ( 1 !== $images->length || ! $image instanceof DOMElement || '' !== $this->renderedCaption($control) ) return '';
        $src = trim(SourceDom::attr($image, 'src'));
        if ( '' === $src || ($this->styleResolver?->hiddenState()->isVisuallyHiddenAtRest($image) ?? false) ) return '';
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<img src="' . $escape($src) . '" alt="' . $escape($this->buttonText($control)) . '">';
    }

    /**
     * A button's rendered caption and its accessible name are separate facts
     * once an author names it apart from its content: `<button
     * aria-label="Request email updates">↗</button>` shows an arrow and is
     * announced by the label. `text` stays the name; when the caption differs,
     * both are published so a consumer can render the caption and keep the
     * name for assistive technology.
     *
     * A `<button>` that paints no text (`<button aria-label="Join
     * newsletter"><svg aria-hidden="true">…</svg></button>`) publishes an
     * empty `visible_text`.
     *
     * @return array{visible_text?: string, accessible_name?: string}
     */
    private function buttonCaptionAndName(DOMElement $control, string $name): array
    {
        $caption = $this->renderedCaption($control);
        if ( $caption === $name ) {
            return array();
        }
        // An `<input>` button has no child caption; it paints its value, which
        // `text` already carries. A `<button>` (or button-role link) whose
        // children paint no text (an SVG arrow, an icon element) has an empty
        // caption: publishing it keeps a consumer from painting the name.
        if ( '' === $caption && 'input' === strtolower($control->tagName) ) {
            return array();
        }
        // A picture is the caption here: `image` reports it (buttonImage()),
        // and the name stands in for it wherever the picture cannot be shown.
        if ( '' === $caption && '' !== $name && 0 < $control->getElementsByTagName('img')->length ) {
            return array();
        }
        return array( 'visible_text' => $caption, 'accessible_name' => $name );
    }

    private function renderedCaption(DOMElement $control): string
    {
        $caption = '';
        foreach ( $control->childNodes as $child ) {
            $caption .= $this->renderedText($child);
        }
        return trim(preg_replace('/\s+/u', ' ', $caption) ?? '');
    }

    /**
     * Text the source paints: `aria-hidden` glyphs are visible, while hidden,
     * undisplayed, visually hidden and nested control subtrees are not.
     */
    private function renderedText(DOMNode $node): string
    {
        if ( XML_TEXT_NODE === $node->nodeType ) {
            return $node->textContent ?? '';
        }
        if ( ! $node instanceof DOMElement || $node->hasAttribute('hidden') || FormControlClassifier::isControlElement($node)
            || in_array(strtolower($node->tagName), array( 'script', 'style', 'template', 'svg' ), true)
            || ($this->styleResolver?->hiddenState()->isVisuallyHiddenAtRest($node) ?? false) ) {
            return '';
        }
        $text = '';
        foreach ( $node->childNodes as $child ) {
            $text .= $this->renderedText($child);
        }
        return $text;
    }

    private function buttonText(DOMElement $control): string
    {
        foreach ( array( 'aria-label', 'title' ) as $attribute ) {
            $label = trim(SourceDom::attr($control, $attribute));
            if ( '' !== $label ) {
                return $label;
            }
        }

        $text = '';
        foreach ( $control->childNodes as $child ) {
            $text .= $this->labelTextWithoutControls($child, true);
        }
        $text = $this->collapseRepeatedLabel(trim(preg_replace('/\s+/', ' ', $text) ?? ''));
        foreach ( '' === $text ? $control->getElementsByTagName('img') : array() as $image ) {
            $text = trim($text . ' ' . trim(SourceDom::attr($image, 'alt')));
        }
        return '' !== $text ? $text : trim(SourceDom::attr($control, 'value'));
    }

    private function collapseRepeatedLabel(string $label): string
    {
        // Deduplication is cosmetic; retain unusually long labels as written.
        if (strlen($label) > 1024) return $label;
        if ( preg_match('/^\s*(.+?)[.!?]\s+\1\s*$/iu', $label, $match) ) {
            return trim($match[1]);
        }
        if ( preg_match('/^(.{2,})\1$/u', $label, $match) ) {
            return $match[1];
        }
        return $label;
    }
}
