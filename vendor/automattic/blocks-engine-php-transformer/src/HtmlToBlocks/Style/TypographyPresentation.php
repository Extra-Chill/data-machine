<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use DOMElement;

/** Resolves the text-block font sizes consumed by element converters. */
interface TypographyPresentation
{
    /**
     * The authored `font-size` that must be serialized inline on a text block
     * for the authored size to win at the WordPress runtime, or '' when the
     * mapped presentation attributes already carry it.
     *
     * @return string
     */
    public function bakedTypographyFontSize(DOMElement $element): string;

    /** Return a class that restates responsive text size outside author layers. */
    public function responsiveTypographyClassName(DOMElement $element): string;
}
