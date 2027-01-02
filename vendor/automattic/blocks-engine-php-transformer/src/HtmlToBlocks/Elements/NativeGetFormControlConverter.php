<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationItemExtractor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NativeControlState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\PassiveInlineHtml;
use DOMElement;

/** Lowers native GET-form controls while the form builder is converting children. */
final class NativeGetFormControlConverter implements ElementConverter
{
    public function __construct(
        private readonly NativeGetFormBlockBuilder $nativeGetFormBlockBuilder,
        private readonly AuthoredFormControlBlockConverter $authoredFormControlBlockConverter,
        private readonly FormControlMetadataBuilder $formControlMetadataBuilder,
        private readonly StyleResolver $styleResolver,
        private readonly SourceBlockCreator $createBlock,
        private readonly RuntimeDomTargets $runtimeDomTargets
    ) {
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        // Indicators and text-only computed results keep their native semantics
        // even without authored CSS or an enclosing form. Do not flatten
        // output containing authored child markup into plain text.
        if (in_array($tagName, array('progress', 'meter'), true)
            || ('output' === $tagName && 0 === $element->childElementCount)) {
            return ConversionOutcome::handled($this->authoredFormControlBlockConverter->input($element, null, true, true));
        }
        // A hidden input with no form paints nothing and is never submitted.
        // Only a script can read it, so it stays when a kept script does.
        if (FormControlClassifier::isFormlessHiddenInput($element) && ! $this->runtimeDomTargets->isRuntimeDomTarget($element)) {
            return ConversionOutcome::handled(null);
        }
        // Typed baseline facts are a native-control contract even without CSS,
        // including file/readonly controls and other controls outside a form.
        if (null !== NativeControlState::attributes($element)) {
            $block = match ($tagName) {
                'input' => $this->authoredFormControlBlockConverter->input($element, null, false, true),
                'select' => $this->authoredFormControlBlockConverter->select($element, true),
                'textarea' => $this->authoredFormControlBlockConverter->textarea($element, null, true),
                default => null,
            };
            return ConversionOutcome::handled($block);
        }
        if ('label' === $tagName) {
            $controls = FormControlClassifier::controlElements($element);
            if (1 === count($controls) && null !== NativeControlState::attributes($controls[0])) {
                $control = $controls[0];
                return ConversionOutcome::handled(match (strtolower($control->tagName)) {
                    'input' => $this->authoredFormControlBlockConverter->input($control, $element, false, true),
                    'select' => $this->authoredFormControlBlockConverter->select($control, true, $element),
                    'textarea' => $this->authoredFormControlBlockConverter->textarea($control, $element, true),
                });
            }
        }
        if ( ! $this->nativeGetFormBlockBuilder->isInside() ) {
            return ConversionOutcome::unhandled();
        }

        if ( 'label' === $tagName && '' !== SourceDom::attr($element, 'for') ) {
            $target = $element->ownerDocument?->getElementById(SourceDom::attr($element, 'for'));
            if ($target instanceof DOMElement && $target->hasAttribute(CaptureEvidence::NATIVE_CONTROL_STATE)) return ConversionOutcome::unhandled();
            // Valid associations ride on their control below. A missing or
            // non-control target has no such owner: keep the label at its own
            // source position, including its classes and harmless authored for.
            if (! $target instanceof DOMElement || ! FormControlClassifier::isControlElement($target)) {
                return ConversionOutcome::handled($this->authoredFormControlBlockConverter->label($element, true));
            }
            return ConversionOutcome::handled(null);
        }

        $nativeControl = $this->controlBlock($element, $tagName);

        return null === $nativeControl
            ? ConversionOutcome::unhandled()
            : ConversionOutcome::handled($nativeControl);
    }

    /** @return array<string, mixed>|null */
    private function controlBlock(DOMElement $element, string $tagName): ?array
    {
        if ( 'label' === $tagName ) {
            $controls = FormControlClassifier::controlElements($element);
            if ( 1 === count($controls) ) {
                $control = $controls[0];
                if ( 'input' === strtolower($control->tagName) ) {
                    return $this->authoredFormControlBlockConverter->input($control, $element, false, true);
                }
                if ( 'select' === strtolower($control->tagName) ) {
                    return $this->authoredFormControlBlockConverter->select($control, true, $element);
                }
            }
            return null;
        }
        if ( 'input' === $tagName ) {
            return $this->authoredFormControlBlockConverter->input($element, $element->hasAttribute(CaptureEvidence::NATIVE_CONTROL_STATE) ? null : $this->formControlMetadataBuilder->associatedLabel($element), false, true);
        }
        if ( 'select' === $tagName ) {
            return $this->authoredFormControlBlockConverter->select($element, true, $this->formControlMetadataBuilder->associatedLabel($element));
        }
        if ( 'button' === $tagName ) {
            // core/button's label is phrasing RichText; SVG or flow content
            // there is an invalid block. Keep its editable native tree.
            if ( $this->hasNonPhrasingContent($element) ) {
                return $this->authoredFormControlBlockConverter->button($element, true);
            }
            $relativeButton = $this->createBlock->percentageSizedFormButton($element);
            if ( null !== $relativeButton ) {
                return $relativeButton;
            }
            $type = strtolower(trim(SourceDom::attr($element, 'type')));
            if ( ! in_array($type, array( 'button', 'reset', 'submit' ), true) ) {
                $type = 'submit';
            }
            return $this->createBlock->createBlock('core/button', array_merge($this->styleResolver->presentationAttributes($element), array(
                'tagName' => 'button',
                'type' => $type,
                'text' => trim(PassiveInlineHtml::content($element)),
            )), array(), $element);
        }
        return null;
    }

    private function hasNonPhrasingContent(DOMElement $button): bool
    {
        foreach ( $button->getElementsByTagName('*') as $descendant ) {
            if ( preg_match('/^(?:svg|' . NavigationItemExtractor::BLOCK_LEVEL_LABEL_TAGS . ')$/i', $descendant->tagName) ) {
                return true;
            }
        }
        return false;
    }
}
