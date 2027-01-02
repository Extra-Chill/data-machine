<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EmptyElementFootprint;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Lowers a canvas that nothing draws into. Its bitmap stays transparent, so
 * only its own CSS paint and the space it takes in the flow are visible.
 */
final class InertCanvasLowering
{
    /** Followed by `<width>x<height>`, the canvas's natural size in pixels. */
    private const BOX_CLASS_PREFIX = 'blocks-engine-empty-canvas-box-';

    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver,
        private readonly EmptyElementFootprint $footprint,
        private readonly RuntimeIslandAnalyzer $runtimeIslands
    ) {
    }

    /** Unhandled when the canvas has a script, content or name to keep. */
    public function convert(DOMElement $canvas): ConversionOutcome
    {
        if ( ! $this->runtimeIslands->isInertCanvas($canvas) ) {
            return ConversionOutcome::unhandled();
        }
        $omit = ! $this->footprint->unpaintedReplacedBoxIsVisible($canvas);
        $this->session->transformationEvidenceState()->recordConversionDiagnostic(array(
            'code'                      => 'runtime_canvas',
            'severity'                  => 'info',
            'kind'                      => 'canvas',
            'inert'                     => true,
            'reason'                    => $omit ? 'inert_canvas_omitted' : 'inert_canvas_box_retained',
            'conversion_classification' => 'native_conversion',
            'loss_class'                => 'native_conversion',
            'repair_bucket'             => 'no_repair_needed',
            'message'                   => $omit
                ? 'No shipped script draws into this canvas and it neither paints nor takes space, so it was omitted.'
                : 'No shipped script draws into this canvas, so its empty box was kept as a native group.',
            'source_format'             => 'html',
            'tag'                       => 'canvas',
            'selector'                  => SourceDom::elementSelector($canvas),
            'attributes'                => SourceDom::htmlAttributes($canvas),
        ));

        return ConversionOutcome::handled($omit ? null : $this->emptyBox($canvas));
    }

    /** @return array<string, mixed> */
    private function emptyBox(DOMElement $canvas): array
    {
        $attrs = $this->styleResolver->presentationAttributes($canvas);
        $attrs['className'] = SourceDom::mergeClassNames(
            (string) ($attrs['className'] ?? ''),
            HtmlTransformer::EMPTY_VISUAL_GROUP_CLASS . ' ' . self::BOX_CLASS_PREFIX
                . self::naturalLength($canvas, 'width', 300) . 'x' . self::naturalLength($canvas, 'height', 150)
        );
        $this->session->runtimeBehaviorState()->markEmptyVisualGroupGenerated();

        $block = $this->blocks->createBlock('core/group', $attrs, array(), $canvas);
        $block['_editability_visual_owned'] = true;

        return $block;
    }

    /** HTML's non-negative integer rule: leading digits count, anything else is the default. */
    private static function naturalLength(DOMElement $canvas, string $attribute, int $default): int
    {
        return 1 === preg_match('/^\s*\+?0*(\d{1,9})(?!\d)/', SourceDom::attr($canvas, $attribute), $matches) ? (int) $matches[1] : $default;
    }

    /**
     * A transparent image of the canvas's size as the group's `content` makes
     * it a replaced element, so every author size, ratio and alignment rule
     * resolves as it did on the canvas. Zero specificity keeps author CSS ahead.
     */
    public static function supportCss(string $serializedBlocks): string
    {
        preg_match_all('/' . self::BOX_CLASS_PREFIX . '(\d+)x(\d+)/', $serializedBlocks, $boxes, PREG_SET_ORDER);
        $css = array();
        foreach ( $boxes as [$class, $width, $height] ) {
            $css[$class] = ':where(.' . $class . '){display:inline;content:url("data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' width=\'' . $width . '\' height=\'' . $height . '\'/%3E")}';
        }
        ksort($css, SORT_STRING);

        return implode('', $css);
    }
}
