<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use DOMElement;

/** Converts labels, group captions, and native controls into readable editable blocks. */
final class ReadableFormControlBlockConverter
{
    /**
     */
    public function __construct(
        private readonly FormControlMetadataBuilder $metadataBuilder,
        private readonly AuthoredFormControlBlockConverter $authoredBlockConverter,
        private readonly FormRuntimeIslandRecorder $runtimeIslandRecorder,
        private readonly Runtime $runtime,
        private readonly RuntimeDomTargets $runtimeDomTargets,
        private readonly ElementPresentationResolver $presentation,
        private readonly SourceBlockCreator $createBlock,
        private readonly HtmlTransformerSession $session
    ) {
    }

    /**
     * Paint a recognized submit proxy as a native button, never as an anchor
     * or as the offscreen input whose identity the readable tree retains.
     *
     * @return array<string, mixed>|null
     */
    public function convertSubmitPresenter(DOMElement $presenter): ?array
    {
        return $this->authoredBlockConverter->button($presenter, true);
    }

    /** A label or legend as inline rich text, links and emphasis kept. */
    public function labelMarkup(DOMElement $label): string
    {
        return $this->authoredBlockConverter->labelMarkup($label);
    }

    /**
     * @param DOMElement|null $label The element the source uses to label this control, when one was resolved.
     * @return array<string, mixed>|null
     */
    public function convert(DOMElement $element, ?DOMElement $label = null, bool $forceNative = false): ?array
    {
        $tagName = strtolower($element->tagName);

        // `legend` is the caption of a `fieldset` grouping wrapper, so it reads
        // exactly like the label of a control group and lowers the same way.
        if ( 'label' === $tagName || 'legend' === $tagName ) {
            return $this->convertLabel($element);
        }

        if ( ! FormControlClassifier::isControlElement($element)
            || ! FormControlClassifier::isReadableControl($element)
            || array() !== SourceDom::eventMetadata($element)
        ) {
            return null;
        }

        if ( $this->runtimeDomTargets->isRuntimeDomTarget($element) ) {
            $this->runtimeIslandRecorder->recordControl($element);
            if ( 'input' === $tagName ) {
                $inputBlock = $this->authoredBlockConverter->input($element, $label, true);
                if ( null !== $inputBlock ) {
                    return $inputBlock;
                }
            }
            if ( 'select' === $tagName ) {
                $selectBlock = $this->authoredBlockConverter->select($element, true, $label, true);
                if ( null !== $selectBlock ) {
                    return $selectBlock;
                }
            }

            return $this->createBlock->htmlPreservationBlock($element);
        }

        // Prose summaries cannot carry an associated label's inline markup.
        // Keep the native labelled control when it owns links or formatting.
        if (null !== $label) {
            foreach (array('a', 'em', 'strong', 'b', 'i', 'u', 's', 'mark') as $inlineTag) {
                if (0 < $label->getElementsByTagName($inlineTag)->length) $forceNative = true;
            }
        }

        // A field that shows no text and has no name of its own has nothing to
        // summarize: prose would replace its empty box with an invented word
        // or repeat the label beside it.
        if ( null === $label && 'select' !== $tagName && ! FormControlClassifier::hasFormAncestor($element)
            && '' === trim($element->textContent . SourceDom::attr($element, 'value') . SourceDom::attr($element, 'placeholder') . SourceDom::attr($element, 'aria-label'))
        ) {
            $forceNative = true;
        }

        if ( 'select' === $tagName ) {
            $selectBlock = $this->authoredBlockConverter->select($element, $forceNative, $label);
            if ( null !== $selectBlock ) {
                return $selectBlock;
            }
        }

        if ( 'input' === $tagName ) {
            // A standalone choice label remains at its source position. Its
            // toggle target must remain native even without authored CSS.
            $externalLabel = null === $label ? $this->metadataBuilder->associatedLabel($element) : null;
            if ($externalLabel instanceof DOMElement
                && in_array(FormControlClassifier::controlType($element), array('checkbox', 'radio'), true)
                && array() === FormControlClassifier::controlElements($externalLabel)) {
                $forceNative = true;
            }
            // Button inputs that cannot use core/button, and types without a
            // dedicated prose degradation, remain native inputs.
            $inputBlock = $this->authoredBlockConverter->input($element, $label, false, $forceNative
                || FormControlClassifier::isNativeButton($element) || ! FormControlClassifier::hasProseSummary($element));
            if ( null !== $inputBlock ) {
                return $inputBlock;
            }
        }

        if ( 'textarea' === $tagName ) {
            $textareaBlock = $this->authoredBlockConverter->textarea($element, $label, $forceNative);
            if ( null !== $textareaBlock ) {
                return $textareaBlock;
            }
        }

        if ( 'button' === $tagName && '' !== SourceDom::attr($element, CaptureEvidence::LISTBOX_TRIGGER) ) {
            $listboxBlock = $this->authoredBlockConverter->listbox($element);
            if ( null !== $listboxBlock ) {
                return $listboxBlock;
            }
        }

        if ( 'button' === $tagName ) {
            $buttonBlock = $this->authoredBlockConverter->button($element, $forceNative);
            if ( null !== $buttonBlock ) {
                return $buttonBlock;
            }
        }

        $summary = $this->controlText($element);
        if ( '' === $summary ) {
            return null;
        }

        return $this->createBlock->createBlock('core/paragraph', array_merge($this->presentation->presentationAttributes($element), array( 'content' => $summary )), array(), $element);
    }

    /** @return array<string, mixed>|null */
    private function convertLabel(DOMElement $element): ?array
    {
        $controls = FormControlClassifier::controlElements($element);
        if ( array() !== $controls ) {
            $blocks = array();
            foreach ( $controls as $control ) {
                if ( ! FormControlClassifier::isReadableControl($control) || array() !== SourceDom::eventMetadata($control) ) {
                    return null;
                }

                if ( $this->runtimeDomTargets->isRuntimeDomTarget($control) ) {
                    $this->runtimeIslandRecorder->recordControl($control);
                    if ( 1 === count($controls) && 'input' === strtolower($control->tagName) ) {
                        $inputBlock = $this->authoredBlockConverter->input($control, $element, true);
                        if ( null !== $inputBlock ) {
                            return $inputBlock;
                        }
                    }
                    if ( 1 === count($controls) && 'select' === strtolower($control->tagName) ) {
                        $selectBlock = $this->authoredBlockConverter->select($control, true, $element, true);
                        if ( null !== $selectBlock ) {
                            return $selectBlock;
                        }
                    }
                    return $this->createBlock->htmlPreservationBlock($element);
                }

                // A box to tick outside a form is there to be ticked; its
                // submit value is not text the page shows.
                if ( 1 === count($controls) && in_array(FormControlClassifier::controlType($control), array('checkbox', 'radio'), true) && ! FormControlClassifier::hasFormAncestor($control) ) {
                    $inputBlock = $this->authoredBlockConverter->input($control, $element, false, true);
                    if ( null !== $inputBlock ) {
                        return $inputBlock;
                    }
                }

                $summary = $this->controlText($control);
                if ( '' !== $summary ) {
                    $blocks[] = $this->createBlock->createBlock('core/paragraph', array( 'content' => $summary ), array(), $control);
                }
            }

            if ( 1 === count($blocks) ) {
                return $blocks[0];
            }

            return array() !== $blocks
                ? $this->createBlock->createBlock('core/group', $this->presentation->presentationAttributes($element), $blocks, $element)
                : null;
        }

        // An external label owns its own DOM position; folding it into the
        // input would change input + label and wrapping-label selector topology.
        $associatedLabel = $this->authoredBlockConverter->label($element);
        if (null !== $associatedLabel) {
            return $associatedLabel;
        }

        $label = $this->authoredBlockConverter->labelContent($element);
        if ( '' === $label ) {
            $label = $this->runtime->escapeHtml(trim(preg_replace('/\s+/', ' ', $element->textContent ?? '') ?? ''));
        }

        if ( '' === $label ) {
            return null;
        }
        $attrs = $this->presentation->presentationAttributes($element);
        // A legend has no user-agent block margins; the emitted `<p>` would gain
        // the paragraph's 1em on any side the author left unset. Inside a form
        // the legend is a group label, marked where that label is built.
        if ( 'legend' === strtolower($element->tagName) && ! FormControlClassifier::hasFormAncestor($element) ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), HtmlCompilation::LOWERED_PARAGRAPH_CLASS, $this->legendRowClass($element));
        }

        return $this->createBlock->createBlock('core/paragraph', array_merge($attrs, array( 'content' => $label )), array(), $element);
    }

    /**
     * A carrier for a legend above a fieldset's wrapping flex row or grid. The
     * browser keeps a legend out of that layout: it takes the whole width and
     * no gap follows it. The paragraph in its place is an item like the others.
     */
    private function legendRowClass(DOMElement $legend): string
    {
        $fieldset = $legend->parentNode;
        if ( ! $fieldset instanceof DOMElement || 'fieldset' !== strtolower($fieldset->tagName) ) {
            return '';
        }
        $box = $this->presentation->structuralPresentationDeclarations($fieldset);
        $own = $this->presentation->structuralPresentationDeclarations($legend);
        $display = CssValueInspector::comparable((string) ($box['display'] ?? ''));
        $flow = CssValueInspector::comparable(($box['flex-flow'] ?? '') . ' ' . ($box['flex-wrap'] ?? '') . ' ' . ($box['flex-direction'] ?? ''));
        $grid = in_array($display, array( 'grid', 'inline-grid' ), true);
        $row = in_array($display, array( 'flex', 'inline-flex' ), true) && 1 === preg_match('/(?:^|\s)wrap(?:\s|$)/', $flow) && ! str_contains($flow, 'column');
        // A floated or positioned legend is an ordinary child already.
        if ( ( ! $grid && ! $row ) || array() !== array_diff($this->presentation->conditionalStyle()->authorDeclaredValuesAtAnyViewport($legend, array( 'float' ))['float'] ?? array(), array( 'none' ))
            || in_array(CssValueInspector::comparable((string) ($own['position'] ?? '')), array( 'absolute', 'fixed' ), true)
            || $this->variesAcrossRules($fieldset, array( 'display', 'flex-flow', 'flex-wrap', 'flex-direction', 'gap', 'row-gap' ))
            || $this->variesAcrossRules($legend, array( 'display', 'float', 'position', 'margin', 'margin-bottom' )) ) {
            return '';
        }
        $gap = trim((string) ($box['row-gap'] ?? CssValueSplitter::splitTopLevelWhitespace((string) ($box['gap'] ?? ''))[0] ?? ''));
        $margin = CssValueInspector::expandBoxShorthand((string) ($own['margin'] ?? '0'))[2] ?? '0';
        $margin = trim((string) ($own['margin-bottom'] ?? $margin));
        $length = '/^(?:0|\d*\.?\d+(?:px|r?em|vw|vh|ch)|(?:calc|clamp|min|max|var)\(.*\))$/i';
        if ( 1 !== preg_match($length, $gap) || 1 !== preg_match($length, $margin) ) {
            return '';
        }
        $zero = static fn (string $value): string => '0' === $value ? '0px' : $value;
        $state = $this->session->layoutGeometryState();
        $rule = ( $grid ? 'grid-column:1/-1' : 'flex:0 0 100%' ) . ' !important;margin-bottom:calc(' . $zero($margin) . ' - ' . $zero($gap) . ') !important';
        $class = $state->allocateCarrier("legend-row\n" . $rule);
        $state->registerRule($class, '.' . $class . '{' . $rule . '}');

        return $class;
    }

    /** @param list<string> $properties */
    private function variesAcrossRules(DOMElement $element, array $properties): bool
    {
        foreach ( $this->presentation->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, $properties) as $values ) {
            if ( 1 < count(array_unique(array_map(CssValueInspector::comparable(...), $values))) ) {
                return true;
            }
        }

        return false;
    }

    private function controlText(DOMElement $control): string
    {
        $label = $this->metadataBuilder->readableLabel($control);
        $type = FormControlClassifier::controlType($control);
        if ( '' === $label ) {
            $label = 'select' === $type ? 'Select option' : ucfirst($type);
        }

        $details = array();
        if ( 'select' === strtolower($control->tagName) ) {
            $options = array();
            $selected = array();
            foreach ( $this->metadataBuilder->options($control) as $option ) {
                $optionLabel = (string) ($option['label'] ?? '');
                if ( '' === $optionLabel ) {
                    continue;
                }
                $options[] = $optionLabel;
                if ( true === ($option['selected'] ?? false) ) {
                    $selected[] = $optionLabel;
                }
            }
            if ( array() !== $options ) {
                $details[] = implode(', ', $options);
            }
            if ( array() !== $selected ) {
                $details[] = 'selected: ' . implode(', ', $selected);
            }
        } elseif ( 'range' === $type ) {
            $value = trim(SourceDom::attr($control, 'value'));
            if ( '' !== $value ) {
                $details[] = $value;
            }

            $bounds = array();
            foreach ( array( 'min', 'max', 'step' ) as $attribute ) {
                $value = trim(SourceDom::attr($control, $attribute));
                if ( '' !== $value ) {
                    $bounds[] = $attribute . ' ' . $value;
                }
            }
            if ( array() !== $bounds ) {
                $details[] = implode(', ', $bounds);
            }
        } else {
            foreach ( array( 'value', 'placeholder' ) as $attribute ) {
                $value = trim(SourceDom::attr($control, $attribute));
                if ( '' !== $value ) {
                    $details[] = $value;
                    break;
                }
            }
        }

        $text = $label;
        if ( array() !== $details ) {
            $text .= ': ' . implode(' (', $details) . ( count($details) > 1 ? ')' : '' );
        }
        if ( $control->hasAttribute('required') ) {
            $text .= ' (required)';
        }

        $this->session->transformationEvidenceState()->recordFormControlEcho($text);
        return $this->runtime->escapeHtml($text);
    }
}
