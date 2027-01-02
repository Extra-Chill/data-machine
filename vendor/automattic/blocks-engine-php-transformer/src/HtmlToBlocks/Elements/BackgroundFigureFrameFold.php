<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use DOMElement;

/**
 * A frame whose only content is a ratio box painted by a background image
 * is that image's figure (#4397).
 *
 * A common card portrait is `<div class="frame">` (a fixed or max width,
 * centred) around `<div class="photo">`: an empty box that fills the frame
 * (`width:100%`), takes its height from a percentage padding
 * (`padding-bottom:100%`), and paints a `cover` background, often rounded.
 * {@see ImageLowering::backgroundImageBlock()} already lowers the photo as
 * a core/image whose figure is the photo's own box. The frame around it is
 * then a group around one image that an editor has to click through.
 *
 * The photo fills the frame, so the pair has one box: the frame's. The
 * figure takes the frame's classes, styles and place, and the photo's own
 * declarations are restated on it: the percentage padding, which resolved
 * against the frame's width, which is now the figure's own, becomes the
 * figure's `aspect-ratio`; its corner radius stays on the figure, which the
 * image inherits. The photo's classes leave with it, so none of its rules
 * (its `width:100%` above all) reaches the figure that now has the frame's
 * width.
 *
 * Only an author cascade that says exactly that folds: at every viewport
 * the frame only places and sizes its box horizontally (width, margins),
 * and the photo only fills it, sets one constant percentage padding, rounds
 * its corners and paints its background. Anything else keeps the group.
 */
final class BackgroundFigureFrameFold
{
    /** The frame's own declarations: horizontal size and placement only. */
    private const FRAME_PROPERTIES = array(
        'width', 'max-width', 'min-width', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'display', 'box-sizing', '-webkit-box-sizing', '-moz-box-sizing', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'border', 'border-width', 'border-style', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
    );

    /** Background longhands the image lowering already turned into the image. */
    private const BACKGROUND_PROPERTIES = array(
        'background-image', 'background-size', 'background-repeat', 'background-position',
        'background-position-x', 'background-position-y', '-webkit-background-size', '-moz-background-size', '-o-background-size',
    );

    private const RADIUS_PROPERTIES = array(
        'border-radius', '-webkit-border-radius', '-moz-border-radius',
        'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius',
    );

    /** A source attribute the frame drops with its group, as the group dropped it. */
    private const DROPPED_FRAME_ATTRIBUTES = array( 'class', 'style', 'itemscope', 'itemtype', 'itemid' );

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerSession $session,
        private readonly SourceBlockCreator $blocks,
        private readonly WrapperCoalescer $signals
    ) {
    }

    /**
     * The figure block with the frame folded into it, or null when the
     * frame keeps its group.
     *
     * @param array<string, mixed> $figure
     * @return array<string, mixed>|null
     */
    public function fold(DOMElement $frame, array $figure): ?array
    {
        $figureClass = (string) ($figure['attrs']['className'] ?? '');
        if ( 'core/image' !== ($figure['blockName'] ?? null)
            || ! in_array(ImageLowering::BACKGROUND_IMAGE_FIGURE_HOST_CLASS, SourceDom::tokens($figureClass), true)
            || 'div' !== strtolower($frame->tagName)
            || '' !== trim(SourceDom::attr($frame, 'id'))
            || $this->signals->isBindingAnchor($figure) ) {
            return null;
        }
        $photo = $this->signals->soleElementChildOf($frame);
        if ( ! $photo instanceof DOMElement || $this->signals->matchingSourceChild($frame, $figure) !== $photo
            || '' !== trim(SourceDom::attr($photo, 'id')) || '' !== trim((string) ($figure['attrs']['anchor'] ?? '')) ) {
            return null;
        }
        foreach ( BoxTree::authoredAttributes($frame) as $attribute ) {
            if ( ! in_array(strtolower($attribute->nodeName), self::DROPPED_FRAME_ATTRIBUTES, true) ) return null;
        }
        // The photo's state classes restore on the figure only with its classes.
        $metadata = ArrayField::array($figure['attrs'] ?? array(), 'metadata');
        $runtime = ArrayField::array($metadata, BlockMaterializer::RUNTIME_ATTRIBUTES_KEY);
        if ( array() !== array_diff(array_keys($runtime), array( CaptureEvidence::RUNTIME_STATE_CLASSES )) ) {
            return null;
        }
        foreach ( array( $frame, $photo ) as $element ) {
            // Each is a block box unless an author rule says otherwise, which
            // the declaration checks below then refuse.
            if ( 'block' !== $this->styleResolver->defaultTagDisplay($element)
                || $this->signals->hasStateOrPseudoElementRule($element)
                || $this->styleResolver->generatesPseudoElementBox($element) ) return null;
        }
        if ( ! $this->frameOnlySizesItsBox($frame) ) {
            return null;
        }
        $restated = $this->photoBoxRestatement($photo);
        if ( null === $restated ) {
            return null;
        }
        $frameAttrs = $this->styleResolver->presentationAttributes($frame);
        if ( ! ImageLowering::hostFoldsIntoFigure($frameAttrs) || isset($frameAttrs['anchor']) ) {
            return null;
        }

        $carrier = $this->session->layoutGeometryState()->allocateCarrier('background-figure-frame' . "\n" . $restated);
        $this->session->layoutGeometryState()->registerRule($carrier, '.' . $carrier . '{' . $restated . '}');
        // Keep the figure's own engine classes (paint, position, scale), not
        // the photo's source classes or presentation carriers.
        $photoClasses = array_merge(SourceDom::classNames($photo), SourceDom::tokens((string) ($this->styleResolver->presentationAttributes($photo)['className'] ?? '')));
        $kept = array_values(array_diff(SourceDom::tokens($figureClass), $photoClasses));
        $attrs = ArrayField::array($figure, 'attrs');
        unset($attrs['style'], $attrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY]);
        if ( array() === ($attrs['metadata'] ?? null) ) unset($attrs['metadata']);
        if ( isset($frameAttrs['style']) ) $attrs['style'] = $frameAttrs['style'];
        if ( isset($frameAttrs['metadata']) ) $attrs['metadata'] = array_replace($attrs['metadata'] ?? array(), $frameAttrs['metadata']);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($frameAttrs['className'] ?? ''), ...SourceDom::classNames($frame), ...array_merge($kept, array( $carrier )));

        return $this->blocks->createBlock('core/image', $attrs, array(), $frame);
    }

    /**
     * Whether every declaration the author states on the frame, at any
     * viewport, only sizes and places its box horizontally: no padding or
     * border between it and the photo, no height of its own, a block box.
     */
    private function frameOnlySizesItsBox(DOMElement $frame): bool
    {
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($frame, null) as $property => $values ) {
            if ( ! in_array($property, self::FRAME_PROPERTIES, true) ) return false;
            foreach ( $values as $value ) {
                $value = CssValueInspector::comparable($value);
                if ( 'display' === $property ? 'block' !== $value
                    : (str_starts_with($property, 'padding') || str_starts_with($property, 'border') ? CssValueInspector::isNonZero(preg_replace('/\b(?:none|solid|dashed|dotted|hidden)\b/', '', $value) ?? $value) : false) ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The photo's box restated for the figure, `aspect-ratio` and corner
     * radius, when the photo only fills the frame: a full-width block box,
     * no margin, border or horizontal padding, a height from one constant
     * vertical percentage padding, and a background the image now paints.
     */
    private function photoBoxRestatement(DOMElement $photo): ?string
    {
        $ratio = null;
        $side = null;
        $radius = null;
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($photo, null) as $property => $values ) {
            foreach ( $values as $raw ) {
                $value = CssValueInspector::comparable($raw);
                if ( in_array($property, self::BACKGROUND_PROPERTIES, true) ) continue;
                if ( in_array($property, self::RADIUS_PROPERTIES, true) ) {
                    $property = str_replace(array( '-webkit-', '-moz-' ), '', $property);
                    $radius ??= array();
                    if ( isset($radius[$property]) && $radius[$property] !== $value ) return null;
                    $radius[$property] = $value;
                    continue;
                }
                $ok = match ( $property ) {
                    'width' => in_array($value, array( '100%', 'auto' ), true),
                    'max-width' => in_array($value, array( '100%', 'none' ), true),
                    'min-width', 'height', 'min-height' => in_array($value, array( '0', '0px', 'auto' ), true),
                    'max-height' => 'none' === $value,
                    'display' => 'block' === $value,
                    'box-sizing', '-webkit-box-sizing', '-moz-box-sizing' => true,
                    'background-color' => CssValueInspector::isTransparentColor($value),
                    'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left' => array() === array_filter(CssValueSplitter::splitTopLevelWhitespace($value), static fn (string $side): bool => 'auto' !== $side && CssValueInspector::isNonZero($side)),
                    'border', 'border-width', 'border-top', 'border-right', 'border-bottom', 'border-left' => ! CssValueInspector::isNonZero(preg_replace('/\b(?:none|solid|dashed|dotted|hidden)\b/', '', $value) ?? $value),
                    'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' => $this->acceptsPadding($property, $value, $ratio, $side),
                    default => false,
                };
                if ( ! $ok ) return null;
            }
        }
        if ( null === $ratio ) {
            return null;
        }
        $css = 'aspect-ratio:' . $ratio;
        foreach ( $radius ?? array() as $property => $value ) {
            $css .= ';' . $property . ':' . $value;
        }

        return $css;
    }

    /**
     * Horizontal padding is zero and one vertical side, the same side in
     * every declaration, is a constant percentage, kept as the ratio
     * `100 / <percentage>`.
     */
    private function acceptsPadding(string $property, string $value, ?string &$ratio, ?string &$side): bool
    {
        if ( 'padding' === $property ) {
            [$top, $right, $bottom, $left] = CssValueInspector::expandBoxShorthand($value);
        } else {
            $sides = array( 'padding-top' => '0', 'padding-right' => '0', 'padding-bottom' => '0', 'padding-left' => '0' );
            $sides[$property] = $value;
            [$top, $right, $bottom, $left] = array_values($sides);
        }
        if ( CssValueInspector::isNonZero($right) || CssValueInspector::isNonZero($left) ) {
            return false;
        }
        foreach ( array( 'top' => $top, 'bottom' => $bottom ) as $name => $length ) {
            if ( ! CssValueInspector::isNonZero($length) ) continue;
            if ( null !== $side && $side !== $name ) return false;
            if ( ! preg_match('/^(\d+(?:\.\d+)?|\.\d+)%$/', $length, $match) || 0.0 >= (float) $match[1] ) return false;
            $candidate = '100 / ' . rtrim(rtrim(number_format((float) $match[1], 4, '.', ''), '0'), '.');
            if ( null !== $ratio && $ratio !== $candidate ) return false;
            $side = $name;
            $ratio = $candidate;
        }

        return true;
    }
}

