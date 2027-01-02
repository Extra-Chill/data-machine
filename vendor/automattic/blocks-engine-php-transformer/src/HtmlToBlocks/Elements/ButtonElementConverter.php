<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/** Converts buttons through search, image-carrier, and generic precedence. */
final class ButtonElementConverter implements ElementConverter
{
    /** Largest used size, in CSS pixels, still read as an icon rather than content media. */
    private const ICON_SCALE_MAX_PX = 64.0;

    /** Elements that hold nothing of their own, so an empty one is only a decoration hook. */
    private const DECORATION_TAGS = array('div', 'span', 'i', 'b', 'em', 'strong', 'small');

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier $sourceElementClassifier,
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock,
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver $presentationResolver,
        private readonly ButtonElementContext $context,
        private readonly ?\Closure $independentInlineButton = null)
    {
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        $roleButton = AuthoredButtonBlockGenerator::isRoleButton($element);
        // A captured list item may own the binding while its direct child
        // supplies the focusable control that the dialog runtime operates.
        $parent = $element->parentNode;
        $boundItemControl = $roleButton && $parent instanceof DOMElement
            && 'li' === strtolower($parent->tagName) && SourceDom::isBoundCapturedDialogTrigger($parent);
        if ( 'button' !== $tagName && (!$roleButton || (!$boundItemControl && !$this->context->isRuntimeDomTarget($element) && !SourceDom::isBoundCapturedDialogTrigger($element))) ) {
            return ConversionOutcome::unhandled();
        }

        $boundDialog = SourceDom::isBoundCapturedDialogTrigger($element);
        $wrappedDialog = $boundDialog && $element->hasAttribute(EngineMarker::WRAPPED_NATIVE_DIALOG_TRIGGER);
        if ( $wrappedDialog && $this->hasEditableDialogTriggerContent($element) ) {
            // The projected binding belongs to the kept button, not to an
            // opaque contentParts copy of its editable images and text.
            $container = $this->context->convertButtonWrapperGroup($element, $fallbacks);
            if ( null !== $container ) return ConversionOutcome::handled($container);
        }

        // Controls with a separate accessible name, icon-only controls, and
        // stateful controls need their native face. Ordinary labels can keep
        // their usual Button block, which carries the dialog target.
        $needsNativeDialogControl = $element->hasAttribute(CaptureEvidence::DIALOG_TRIGGER_STATE)
            || '' === trim($element->textContent)
            || ( $wrappedDialog && '' !== trim($element->getAttribute('aria-label')) );
        if ( $boundDialog && $needsNativeDialogControl ) {
            return ConversionOutcome::handled($this->context->runtimeButton($element));
        }

        if ($roleButton) {
            if (!AuthoredButtonBlockGenerator::canRetainRoleButton($element)) return ConversionOutcome::unhandled();
            return ConversionOutcome::handled($this->context->runtimeButton($element));
        }

        if ( $this->context->isReplacedSearchClusterControl($element) ) {
            return ConversionOutcome::handled(null);
        }

        if ( $this->context->isRuntimeDomTarget($element) && $this->preservesUnsafeInlineHandler($element) ) {
            return ConversionOutcome::handled($this->context->convertButton($element));
        }

        // A native authored button retains its name and lets the source
        // cascade style the control directly, including at breakpoints and
        // in states. Core's button save shape cannot carry aria-label.
        $inlineButton = null !== $this->independentInlineButton ? ($this->independentInlineButton)($element) : null;
        if ( null !== $inlineButton ) {
            return ConversionOutcome::handled($inlineButton);
        }

        // A photo control is a native container around editable core images,
        // not an opaque authored-button contentParts tree. Keep the button's
        // containing block so percentage-sized thumbnails retain their geometry.
        if ( ( $this->hasFluidContentImage($element) || $this->hasContentScaleImage($element) ) && '' === trim($element->textContent) ) {
            $container = $this->context->convertButtonWrapperGroup($element, $fallbacks);
            if ( null !== $container ) return ConversionOutcome::handled($container);
        }

        // An image that fills the control's inline size is the control's
        // content (a photo tile, its caption beside or over it), never an icon
        // beside a label: core/button's phrasing label would replace it with
        // its alt text. Keep one real button around the editable core/image.
        if ( $this->hasControlFillingImage($element) ) {
            $container = $this->context->convertButtonWrapperGroup($element, $fallbacks);
            if ( null !== $container ) return ConversionOutcome::handled($container);
        }

        if ( ! $wrappedDialog && $this->context->isRuntimeDomTarget($element) && ( array() !== AuthoredButtonBlockGenerator::sourceSafeAttributes($element) || ! $this->sourceElementClassifier->isRichTextButtonLabel($element) ) ) {
            $runtimeButton = $this->context->runtimeButton($element);
            if ( null !== $runtimeButton ) {
                return ConversionOutcome::handled($runtimeButton);
            }
        }

        if ( $this->hasAccessibleIconOnlyContent($element) ) {
            // The artwork, SVG icons and the boxes styles draw alike, is core
            // images and boxes inside the native control, not an opaque
            // contentParts companion.
            return ConversionOutcome::handled($this->context->runtimeButton($element, true));
        }

        // Block content must not reach core/button's phrasing RichText, which
        // erases a heading to plain button text and an icon to its alt text,
        // nor a plain group, which drops the control. Keep one real button
        // around the editable inner blocks whatever artwork sits beside the
        // label (#7952); a plain-text button still lowers to core/button below.
        if ( '' !== trim($element->textContent) && ( $this->sourceElementClassifier->hasBlockLevelDescendant($element) || $this->hasPaintedInnerBox($element) ) ) {
            $container = $this->context->convertButtonWrapperGroup($element, $fallbacks);
            if ( null !== $container ) {
                return ConversionOutcome::handled($container);
            }
        }

        // A picture placeholder is a filled tile around one icon, with no
        // label. The tile gives the picture its size and colour.
        if ( '' === trim($element->textContent) && $this->hasPaintedArtworkBox($element) ) {
            $container = $this->context->convertButtonWrapperGroup($element, $fallbacks);
            if ( null !== $container ) {
                return ConversionOutcome::handled($container);
            }
        }

        if ( $this->sourceElementClassifier->isImageCarrierButton($element) || $this->hasContentScaleImage($element) || ! $this->sourceElementClassifier->isRichTextButtonLabel($element) ) {
            $children = $this->context->convertChildren($element, $fallbacks, true);
            if ( array() !== $children ) {
                return ConversionOutcome::handled(
                    $this->createBlock->createBlock(
                        'core/group',
                        $this->presentationResolver->presentationAttributes($element),
                        $children,
                        $element
                    )
                );
            }

            return ConversionOutcome::unhandled();
        }

        // Decide before pattern recognition projects author selectors onto
        // core/button's synthetic wrapper and link.
        return ConversionOutcome::handled($this->createBlock->percentageSizedFormButton($element) ?? $this->context->convertButton($element));
    }

    private function hasEditableDialogTriggerContent(DOMElement $button): bool
    {
        return 0 < $button->getElementsByTagName('img')->length
            || $this->sourceElementClassifier->hasBlockLevelDescendant($button)
            || $this->hasPaintedInnerBox($button);
    }

    /**
     * Whether a generic box inside a labelled control paints its own surface
     * around content, such as a filled tile holding an icon above the label.
     * core/button's phrasing label unwraps every div, and only an empty
     * painted box can move onto the link's pseudo-elements, so that tile
     * would vanish with its fill and size.
     */
    private function hasPaintedInnerBox(DOMElement $element): bool
    {
        $hasVisibleLabel = false;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement
                ? '' !== trim($child->textContent) && ! $this->presentationResolver->conditionalStyle()->isDisplayNoneAtEveryViewport($child)
                : XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                $hasVisibleLabel = true;
                break;
            }
        }
        if ( ! $hasVisibleLabel ) {
            return false;
        }

        foreach ( $element->getElementsByTagName('div') as $box ) {
            if ( null !== $box->firstElementChild && WrapperDecision::buttonLabelWrapper($this->context->resolvedStyle($box))->isPreserve() ) {
                return true;
            }
        }

        return false;
    }

    /** Whether a generic box inside the control paints its own surface around an inline SVG. */
    private function hasPaintedArtworkBox(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('div') as $box ) {
            if ( 0 < $box->getElementsByTagName('svg')->length && WrapperDecision::buttonLabelWrapper($this->context->resolvedStyle($box))->isPreserve() ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the button paints an image at content scale.
     *
     * core/button's label is phrasing text, so lowering there swaps every
     * image for its alt text. That is right for icons beside a label, and the
     * structural classifier keeps unsized or caption-repeating images apart.
     * An image whose used size exceeds icon scale on either axis at every
     * viewport -- a fixed size, or the guaranteed minimum of a fluid one such
     * as `clamp(320px, 30vw, 480px)` -- is content, though: flattening it to
     * alt text would drop a visible logo or photo, whatever caption sits
     * beside it.
     */
    private function hasContentScaleImage(DOMElement $element): bool
    {
        if ( 'submit' === strtolower(SourceDom::attr($element, 'type')) ) {
            return false;
        }

        foreach ( $element->getElementsByTagName('img') as $image ) {
            $size = $this->context->imageMinimumPixelSize($image);
            if ( null === $size ) {
                return false;
            }
            foreach ( array( 'width', 'height' ) as $axis ) {
                if ( null !== $size[ $axis ] && self::ICON_SCALE_MAX_PX < $size[ $axis ] ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether an image spans the control's whole inline size at every viewport.
     * An image filling a small icon wrapper is still an icon.
     */
    private function hasControlFillingImage(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('img') as $image ) {
            if ( $this->presentationResolver->conditionalStyle()->hasPropertyValueAtEveryViewport($image, 'width', '100%')
                && ( $image->parentNode === $element || $this->isUnboundedPhoto($image, $element) ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an image inside wrappers of the control fills the control itself:
     * no wrapper sets an icon-sized box, as an icon's holder does, and the image
     * does not state an icon's own size.
     */
    private function isUnboundedPhoto(DOMElement $image, DOMElement $control): bool
    {
        foreach ( array( 'width', 'height' ) as $axis ) {
            $intrinsic = SourceDom::attr($image, $axis);
            if ( is_numeric($intrinsic) && self::ICON_SCALE_MAX_PX >= (float) $intrinsic ) return false;
        }
        for ( $wrapper = $image->parentNode; $wrapper instanceof DOMElement && $wrapper !== $control; $wrapper = $wrapper->parentNode ) {
            $style = SourceDeclarations::parse($this->context->resolvedStyle($wrapper));
            foreach ( array( 'width', 'max-width', 'flex', 'flex-basis' ) as $property ) {
                $value = strtolower(trim((string) ( $style[ $property ] ?? '' )));
                if ( in_array($value, array( '', 'auto', 'none', '100%' ), true) ) continue;
                if ( 1 !== preg_match('/^(\d+(?:\.\d+)?)px$/', $value, $pixels) || self::ICON_SCALE_MAX_PX >= (float) $pixels[1] ) return false;
            }
        }

        return true;
    }

    private function hasFluidContentImage(DOMElement $element): bool
    {
        foreach ($element->getElementsByTagName('img') as $image) {
            $size = $this->context->imageMinimumPixelSize($image);
            if (null === $size || (null === $size['width'] && null === $size['height'])) {
                foreach (array('width', 'height') as $axis) {
                    $intrinsic = SourceDom::attr($image, $axis);
                    if (is_numeric($intrinsic) && (float) $intrinsic > self::ICON_SCALE_MAX_PX) return true;
                }
            }
        }
        return false;
    }

    private function hasAccessibleIconOnlyContent(DOMElement $element): bool
    {
        if ( '' === trim(SourceDom::attr($element, 'aria-label')) ) {
            return false;
        }

        $hasArtwork = false;
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType || XML_CDATA_SECTION_NODE === $child->nodeType ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    return false;
                }
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return false;
            }
            // Empty phrasing and container elements can be the entire visible
            // icon: their classes paint backgrounds, borders and pseudo-elements
            // (a hamburger drawn as stacked empty <div> bars, say). They need
            // the same native host as image/SVG icons, not core/button's
            // text-only label (which WordPress suppresses when empty).
            if ( $this->isEmptyDecoration($child) || $this->isWrappedArtwork($child) || $this->isDrawnStructure($child) ) {
                $hasArtwork = true;
                continue;
            }
            if ( ! in_array(strtolower($child->tagName), array('img', 'svg'), true) ) {
                return false;
            }
            if ( 'svg' === strtolower($child->tagName)
                && ( ! SourceDom::isAriaHidden($child)
                    || '' === trim(SourceDom::attr($child, 'viewbox'))
                    || 0 === SourceDom::childElementCount($child) ) ) {
                return false;
            }
            $hasArtwork = true;
        }

        return $hasArtwork;
    }

    private function isWrappedArtwork(DOMElement $element): bool
    {
        if (!in_array(strtolower($element->tagName), array('span', 'i', 'b', 'em', 'strong', 'small'), true)
            || '' !== trim($element->textContent ?? '')) {
            return false;
        }
        $hasArtwork = false;
        foreach ($element->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            if (in_array(strtolower($child->tagName), array('svg', 'img'), true)) {
                if ('svg' === strtolower($child->tagName)
                    && ('' === trim(SourceDom::attr($child, 'viewbox'))
                        || 0 === SourceDom::childElementCount($child))) return false;
                $hasArtwork = true;
            } elseif ($this->isWrappedArtwork($child)) {
                $hasArtwork = true;
            } elseif (!$this->isEmptyDecoration($child)) {
                return false;
            }
        }
        return $hasArtwork;
    }

    private function isEmptyDecoration(DOMElement $element): bool
    {
        if ( ! in_array(strtolower($element->tagName), self::DECORATION_TAGS, true)
            || '' !== trim($element->textContent ?? '') ) {
            return false;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! $this->isEmptyDecoration($child) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether a textless list or paragraph is itself the drawing, such as a
     * "more" icon whose dots are the items' `::before` boxes. Unlike a bare
     * decoration element, this markup counts only when a style paints it.
     */
    private function isDrawnStructure(DOMElement $element): bool
    {
        if ( '' !== trim($element->textContent ?? '') ) {
            return false;
        }
        foreach ( SourceDom::subtreeElements($element) as $node ) {
            if ( ! in_array(strtolower($node->tagName), array('ul', 'ol', 'li', 'p', ...self::DECORATION_TAGS), true)
                || array() !== SourceDom::eventMetadata($node) ) {
                return false;
            }
        }

        return $this->context->isDrawnByStyles($element);
    }

    private function preservesUnsafeInlineHandler(DOMElement $element): bool
    {
        if ( array() !== AuthoredButtonBlockGenerator::sourceSafeAttributes($element) ) {
            return false;
        }

        if ( array() !== SourceDom::eventMetadata($element) ) {
            return true;
        }

        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && array() !== SourceDom::eventMetadata($descendant) ) {
                return true;
            }
        }

        return false;
    }
}
