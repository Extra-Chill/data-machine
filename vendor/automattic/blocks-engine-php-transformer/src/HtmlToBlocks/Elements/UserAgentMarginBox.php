<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\HostBlockGapEncoder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * A source element with user-agent margins, restated as a core/group.
 *
 * The group saves a `div`, which has no margins of its own. Each class stands
 * for the margins of the source tag; its support rule
 * ({@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EngineSupportCss})
 * yields to every author rule, side by side. {@see FormFieldFrame} does the
 * same for a `<p>`.
 */
final class UserAgentMarginBox
{
    /** Stands for a `<figure>`. */
    public const FIGURE_CLASS = 'blocks-engine-lowered-figure';

    /** Stands for a `<dl>`. */
    public const DESCRIPTION_LIST_CLASS = 'blocks-engine-lowered-description-list';

    /** On the image figure that stands for a `<p>` with no authored margin. */
    public const PARAGRAPH_IMAGE_CLASS = 'blocks-engine-paragraph-image-margin';

    /** On the gallery figure that stands for an element without margins of its own. */
    public const PLAIN_GALLERY_CLASS = 'blocks-engine-plain-gallery';

    /** The margins each class restates, in em of the element's own font size where the browser's are. */
    public const MARGINS = array(
        self::FIGURE_CLASS => 'margin-block-start:1em;margin-block-end:1em;margin-inline-start:40px;margin-inline-end:40px',
        self::DESCRIPTION_LIST_CLASS => 'margin-block-start:1em;margin-block-end:1em',
        self::PARAGRAPH_IMAGE_CLASS => 'margin-block-start:1em;margin-block-end:1em',
        self::PLAIN_GALLERY_CLASS => 'margin:0',
    );

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public static function withClass(array $attrs, DOMElement $element): array
    {
        $class = match (strtolower($element->tagName)) {
            'figure' => self::FIGURE_CLASS,
            // The browser gives a list inside another list no block margins.
            'dl' => HostBlockGapEncoder::isNestedList($element) ? '' : self::DESCRIPTION_LIST_CLASS,
            default => '',
        };
        if ('' !== $class) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $class);
        }
        return $attrs;
    }

    /**
     * Whether the author leaves any side of a figure's margin to the browser.
     * Core sets its own margins on the figure of an image block. A figure a
     * block saved gets its margins from that block's stylesheet.
     */
    public static function figureKeepsBrowserMargin(DOMElement $figure, StyleResolver $styles): bool
    {
        if ( 'figure' !== strtolower($figure->tagName) || 1 === preg_match('/(?:^|\s)wp-block-/', SourceDom::attr($figure, 'class')) ) {
            return false;
        }
        $declarations = $styles->resolvedPresentationDeclarations($figure);
        foreach ( array( 'top' => 'block-start', 'right' => 'inline-end', 'bottom' => 'block-end', 'left' => 'inline-start' ) as $side => $logical ) {
            if ( ! isset($declarations['margin']) && ! isset($declarations["margin-$side"]) && ! isset($declarations["margin-$logical"])
                && ! isset($declarations['margin-' . strtok($logical, '-')]) ) {
                return true;
            }
        }
        return false;
    }
}
