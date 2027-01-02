<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use DOMElement;

/**
 * The line a source wrapper set its only image on, kept by the image block
 * that replaces both.
 */
final class WrapperImageLine
{
    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver
    ) {
    }

    /**
     * A wrapper that aligned its line. A box-less figure has no line to
     * align, so the figure takes the wrapper's box and keeps the image on it.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>|null The image's attributes, or null when it keeps its own.
     */
    public function alignedAttributes(DOMElement $wrapper, array $block): ?array
    {
        if ( 'core/image' !== ($block['blockName'] ?? null) ) {
            return null;
        }
        $attrs = ArrayField::array($block, 'attrs');
        $classes = SourceDom::tokens((string) ($attrs['className'] ?? ''));
        $boxless = array( SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS, SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS );
        $image = $wrapper->getElementsByTagName('img')->item(0);
        $alignment = $this->alignment($wrapper);
        if ( array() === array_intersect($classes, $boxless)
            || ! $image instanceof DOMElement || ! in_array($alignment, array( 'left', 'center', 'right', 'end' ), true)
            || ! in_array($this->styleResolver->resolvedDeclaration($image, 'position'), array( '', 'static' ), true)
            || ! in_array($this->styleResolver->resolvedDeclaration($image, 'float'), array( '', 'none' ), true) ) {
            return null;
        }
        // `<center>` and `align` state an alignment no carried class or style holds.
        $attrs['className'] = SourceDom::mergeClassNames(
            implode(' ', array_diff($classes, $boxless)),
            SourceBlockAttributeProjector::PARAGRAPH_LINE_BOX_IMAGE_FIGURE_CLASS,
            '' === $this->declaredAlignment($wrapper) ? $this->ruleClass('.%s{text-align:' . $alignment . '}') : '',
            $this->widthClass($wrapper, $image),
            // As on a box-less figure, core's cap is not the source's, and it
            // stops the image from widening a shrink-to-fit column.
            in_array(SourceBlockAttributeProjector::AUTHOR_MAX_WIDTH_IMAGE_CLASS, $classes, true) ? '' : $this->ruleClass(':root .wp-block-image.%s img{max-width:none}')
        );

        return $attrs;
    }

    private function alignment(DOMElement $wrapper): string
    {
        $declared = $this->declaredAlignment($wrapper);
        return '' === $declared ? (SourceCascade::presentationalHints($wrapper)['text-align'] ?? '') : $declared;
    }

    private function declaredAlignment(DOMElement $wrapper): string
    {
        return CssValueInspector::comparable((string) ($this->styleResolver->structuralPresentationDeclarations($wrapper)['text-align'] ?? ''));
    }

    /**
     * The figure spans the line, so a size the image states inline stays on
     * the image. A size from author rules sizes the figure instead, and the
     * image fills it: that figure is placed where the line put the image.
     * A wrapper with a width of its own keeps it on the figure.
     */
    public function widthClass(DOMElement $wrapper, DOMElement $image): string
    {
        $own = $this->styleResolver->authorDeclaredPropertyValues($wrapper, array( 'width', 'max-width' ))
            + array_intersect_key(SourceDeclarations::inline($wrapper), array( 'width' => true, 'max-width' => true ));
        if ( array() !== $own ) {
            return '';
        }
        $inline = SourceDeclarations::inline($image);
        $ruled = array_diff($this->styleResolver->authorDeclaredPropertyValues($image, array( 'width' ))['width'] ?? array(), array( 'auto' ));
        if ( array() === $ruled || isset($inline['width']) ) {
            return SourceBlockAttributeProjector::LINE_WIDTH_IMAGE_FIGURE_CLASS;
        }
        return match ( $this->alignment($wrapper) ) {
            'center' => $this->ruleClass('figure.%s{margin-left:auto;margin-right:auto}'),
            'right', 'end' => $this->ruleClass('figure.%s{margin-left:auto}'),
            default => '',
        };
    }

    private function ruleClass(string $rule): string
    {
        $geometry = $this->session->layoutGeometryState();
        $className = $geometry->allocateCarrier("wrapper-image-line\n" . $rule);
        $geometry->registerRule($className, sprintf($rule, $className));
        return $className;
    }
}
