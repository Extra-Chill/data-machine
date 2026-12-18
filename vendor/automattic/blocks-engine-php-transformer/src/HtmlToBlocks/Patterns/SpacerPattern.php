<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/** @internal Pattern recognizers are implementation details of HtmlTransformer. */
final class SpacerPattern implements PatternRecognizerInterface
{
    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock
    ) {
    }

    public function recognize(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
    {
        if ( 'div' !== strtolower($element->tagName) || '' !== trim($element->textContent) || 0 !== SourceDom::childElementCount($element) ) {
            return null;
        }

        // Native spacer markup already carries aria-hidden. Other attributes
        // can supply semantics, state, or behavior that a spacer cannot own.
        foreach ( $element->attributes as $attribute ) {
            if ( ! in_array($attribute->nodeName, array( 'class', 'id', 'style' ), true)
                && ! ( 'aria-hidden' === $attribute->nodeName && 'true' === $attribute->nodeValue )
            ) {
                return null;
            }
        }

        $height = CssValueInspector::withoutImportant($context->spacerHeightDeclaration($element));
        if ( ! CssValueInspector::isAbsoluteLength($height) || ! preg_match('/[a-z]$/i', $height) || CssValueInspector::isZeroLength($height) ) {
            return null;
        }

        // Keep re-import and the existing explicit spacer convention, which
        // can carry additional layout geometry. Unmarked boxes need proof that
        // height is all they contribute, including at other viewports.
        $explicit = isset(SourceDeclarations::inline($element)['height'])
            && ( SourceDom::hasClass($element, 'wp-block-spacer') || SourceDom::hasClass($element, 'spacer') );
        foreach ( $context->spacerAuthoredValues($element) as $property => $values ) {
            foreach ( $values as $value ) {
                $value = CssValueInspector::comparable($value);
                $neutral = match ($property) {
                    'height' => CssValueInspector::comparable($height) === $value,
                    'display' => 'block' === $value || ( $explicit && 'flex' === $value ),
                    'width', 'max-width', 'aspect-ratio' => $explicit,
                    'box-sizing' => in_array($value, array( 'content-box', 'border-box' ), true),
                    'background', 'background-color' => ! CssValueInspector::backgroundPaints($value) && 'inherit' !== $value,
                    'background-image', 'box-shadow', 'border-style', 'outline', 'content' => 'none' === $value,
                    'margin', 'padding', 'border', 'border-width' => ! CssValueInspector::isNonZero($value),
                    default => str_starts_with($property, '--'),
                };
                if ( ! $neutral ) {
                    return null;
                }
            }
        }
        if ( $context->spacerHasGeneratedContentOrState($element) ) {
            return null;
        }

        // core/spacer serializes height itself. Preserve all remaining geometry
        // through the generated stylesheet rather than removing the whole carrier.
        $attrs = $context->presentationAttributes($element, array( 'height' ));
        $attrs['height'] = $height;
        unset($attrs['style']);

        return new PatternRecognitionResult($this->createBlock->createBlock('core/spacer', $attrs, array(), $element));
    }
    public static function heightFromStyle(string $style): string
    {
        $height = SourceDeclarations::parse($style)['height'] ?? '';
        if ( '' === $height || preg_match('/[{}]/', $height) || strlen($height) > 80 ) {
            return '';
        }

        return $height;
    }
}
