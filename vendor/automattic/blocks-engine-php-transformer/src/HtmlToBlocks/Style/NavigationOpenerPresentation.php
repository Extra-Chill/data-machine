<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgMaterializer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Closure;
use DOMElement;
use DOMText;

/** Source control -> Core's dynamic open button; no saved-markup divergence. */
final class NavigationOpenerPresentation
{
    public const METADATA_KEY = 'blocksEngineNavigationOpener';
    public const LABEL_CLASS = 'blocks-engine-navigation-opener-label';

    private const ARTWORK_BOXES = array('div', 'span', 'i', 'b', 'em', 'strong', 'small');
    private const ARTWORK_LAYOUT = array('position', 'inset', 'top', 'right', 'bottom', 'left', 'place-items', 'gap', 'row-gap', 'column-gap', 'flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'flex-direction', 'align-self', 'justify-self', 'grid-template-columns', 'grid-template-rows', 'vertical-align');

    private const BOX = array('box-sizing', 'width', 'height', 'min-width', 'min-height', 'max-width', 'max-height', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-inline', 'margin-inline-start', 'margin-inline-end', 'border', 'border-width', 'border-style', 'border-color', 'border-radius', 'background', 'background-color', 'color', 'display', 'align-items', 'justify-content', 'transform', 'transform-origin', 'translate', 'rotate', 'scale');
    private const PAINT = array('fill', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-opacity', 'stroke-linecap', 'stroke-linejoin');
    private const LAYOUT = array('display', 'flex-direction', 'align-items', 'justify-content', 'gap', 'row-gap', 'column-gap');
    public const LABEL_TYPE = array('font', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing', 'text-transform', 'color');

    public function __construct(private readonly StyleResolver $styles, private readonly ?Closure $svgMarkup = null) {}

    /** Whether the control's whole visible content is text, with no artwork. */
    public static function isTextOnly(DOMElement $control): bool
    {
        if ('' === trim($control->textContent ?? '')) return false;
        foreach ($control->getElementsByTagName('*') as $node) {
            if (in_array(strtolower($node->tagName), array('svg', 'img', 'picture', 'i', 'canvas', 'video', 'object', 'embed'), true)) return false;
        }
        // A hamburger drawn as a character — U+2630 (☰), or its U+2261 (≡)
        // stand-in, optionally with a variation selector — is an icon-only
        // opener, not a text label. Its content travels through the source
        // presentation path rather than becoming Core's "Menu" word.
        $glyphs = preg_replace('/[\s\x{FE0E}\x{FE0F}]/u', '', $control->textContent ?? '');
        if ('' === $glyphs) return false;
        return !preg_match('/^[\x{2630}\x{2261}]+$/u', $glyphs);
    }

    /** The one run of text the closed control shows on phones, or '' when it shows several or none. */
    public function textLabel(DOMElement $control): string
    {
        $labels = array();
        $scan = function (DOMElement $box) use (&$scan, &$labels): void {
            if ($box->hasAttribute('hidden') || HiddenStateResolver::visuallyHidden($this->resolvedAt($box, HiddenStateResolver::VISUAL_HIDING_PROPERTIES))) return;
            foreach ($this->resolvedAt($box, array('font-size', 'text-indent')) as $property => $value) {
                if (CssValueInspector::hidesText($property, $value)) return;
            }
            foreach ($box->childNodes as $child) {
                if ($child instanceof DOMElement) $scan($child);
                elseif ('' !== trim($child->textContent ?? '')) $labels[] = trim((string) preg_replace('/\s+/u', ' ', $child->textContent ?? ''));
            }
        };
        $scan($control);

        return 1 === count($labels) && 40 >= mb_strlen($labels[0]) ? $labels[0] : '';
    }

    /** Select the single icon visible in the source's resting mobile state. */
    public function icon(DOMElement $control): ?DOMElement
    {
        $icon = null;
        foreach ($control->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                if ('' !== trim($child->textContent ?? '')) return null;
                continue;
            }
            $display = $this->styles->authorViewport->collapsed($child, array('display'));
            if ('none' === CssValueInspector::withoutImportant($display['display'] ?? '')) continue;
            $tag = strtolower($child->tagName);
            $candidate = 'svg' === $tag ? $child : (in_array($tag, array('div', 'span', 'i'), true) ? $this->icon($child) : null);
            if (null === $candidate || null !== $icon) return null;
            $icon = $candidate;
        }
        return $icon;
    }

    /**
     * Keep the resting icon's boxes instead of trying to infer a drawing from
     * their dimensions. The same grid, flex and inline layout can then size
     * and place both em-sized SVGs and CSS-painted elements.
     *
     * @return array{artwork:string,button:array<string,array<string,string>>,icon:array<string,array<string,string>>,childrenCss:string}|null
     */
    public function capturedArtwork(DOMElement $control): ?array
    {
        if (null === $this->svgMarkup || 0 === $control->childElementCount) return null;
        $properties = array_merge(self::BOX, self::ARTWORK_LAYOUT, self::LABEL_TYPE, self::PAINT, array('border-top', 'border-right', 'border-bottom', 'border-left', 'box-shadow', 'opacity', 'visibility'));
        $presentation = $this->styles->conditionalStyle();
        $childrenCss = '';
        $svgStyles = function (DOMElement $parent, string $selector) use (&$svgStyles, $presentation): string {
            $css = '';
            $index = 0;
            foreach ($parent->childNodes as $child) {
                if (!$child instanceof DOMElement) continue;
                $path = $selector . '>:nth-child(' . ++$index . ')';
                $css .= $this->css($path, $presentation->authoredControlPresentation($child, self::PAINT, complete: true), $child);
                $css .= $svgStyles($child, $path);
            }
            return $css;
        };
        $markup = function (DOMElement $parent, string $selector) use (&$markup, &$childrenCss, $control, $properties, $presentation, $svgStyles): ?string {
            $html = '';
            $index = 0;
            foreach ($parent->childNodes as $child) {
                if (!$child instanceof DOMElement) {
                    if (XML_TEXT_NODE === $child->nodeType) {
                        if ('' !== trim($child->textContent ?? '')) return null;
                        $html .= $child->textContent;
                    }
                    continue;
                }
                $tag = strtolower($child->tagName);
                ++$index;
                // Keep even hidden siblings: the resting stylesheet may use
                // structural selectors to choose one of several drawings.
                // A lone direct SVG keeps the native opener's SVG selector.
                $path = $selector . ('svg' === $tag && $parent->isSameNode($control) && 1 === $parent->childElementCount
                    ? '>svg' : '>:nth-child(' . $index . ')');
                $rules = $presentation->authoredControlPresentation($child, $properties, complete: true);
                if ($child->hasAttribute('hidden')) $rules['']['display'] ??= 'none';
                if ('svg' === $tag) {
                    $resting = self::withoutScriptStartedAnimation($child);
                    // Keep the existing static-SVG path for script-started
                    // animation, whose stripped nodes change the source tree.
                    if ($resting->getElementsByTagName('*')->length !== $child->getElementsByTagName('*')->length
                        || !SvgMaterializer::isPassiveSvgMarkup($resting)) return null;
                    $svg = ($this->svgMarkup)($child);
                    $childrenCss .= $svgStyles($child, $path);
                    if ('' === $svg || !SourceDom::isSafeSvgContent($svg)) return null;
                    $html .= $svg;
                    // Core imposes display:block and fill:currentColor on SVGs.
                    $rules[''] += array('display' => 'inline', 'fill' => $child->getAttribute('fill') ?: 'inherit');
                } elseif (in_array($tag, self::ARTWORK_BOXES, true)) {
                    $contents = $markup($child, $path);
                    if (null === $contents) return null;
                    $html .= '<' . $tag . '>' . $contents . '</' . $tag . '>';
                } else {
                    return null;
                }
                $childrenCss .= $this->css($path, $rules, $child);
            }
            return $html;
        };
        $artwork = $markup($control, '%opener%');
        if (null === $artwork || '' === trim($artwork)) return null;
        // A normal button lays out inline children in a line box, not Core's
        // flex box. Let author layout and typography replace these defaults.
        $button = $presentation->authoredControlPresentation($control, $properties, complete: true);
        $button[''] += array('display' => 'flow-root', 'align-items' => 'normal', 'justify-content' => 'normal');

        return array('artwork' => $artwork, 'button' => $button, 'icon' => array(), 'childrenCss' => $childrenCss);
    }

    /** @return array{artwork:string,text?:string,label?:string,labelBeforeIcon?:bool,button:array<string,array<string,string>>,icon:array<string,array<string,string>>,labelStyle?:array<string,array<string,string>>}|null */
    public function source(DOMElement $control, bool $always = false): ?array
    {
        // Intrinsic text metrics are proven only for a bare glyph with an
        // authored font size and explicitly removed border. Boxed togglers
        // retain the existing header-box path and its sizing floor.
        $text = trim($control->textContent ?? '');
        $glyphStyle = $this->styles->authorViewport->collapsed($control, array('border', 'font-size'));
        if (0 === $control->childElementCount && preg_match('/^[\x{2630}\x{2261}][\x{FE0E}\x{FE0F}]?$/u', $text)
            && in_array(CssValueInspector::withoutImportant($glyphStyle['border'] ?? ''), array('0', '0px', 'none'), true)
            && '' !== CssValueInspector::withoutImportant($glyphStyle['font-size'] ?? '')) {
            $button = $this->styles->conditionalStyle()->authoredControlPresentation($control, array('box-sizing', 'width', 'height', 'min-width', 'min-height', 'max-width', 'max-height', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border', 'border-width', 'border-style', 'border-color', 'border-radius', 'background', 'background-color', 'color', 'font', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing', 'transform', 'transform-origin', 'translate', 'rotate', 'scale'));
            return array('artwork' => '', 'text' => $text, 'button' => $button, 'icon' => array());
        }
        if (null === $this->svgMarkup) return null;
        $mixed = '' !== $text ? $this->mixedContent($control) : null;
        $svg = $mixed['svg'] ?? $this->icon($control);
        if (!$svg instanceof DOMElement) return $this->barArtwork($control);
        $resting = self::withoutScriptStartedAnimation($svg);
        if (!SvgMaterializer::isPassiveSvgMarkup($resting) || !SourceDom::svgHasDrawableContent($resting)) return null;
        foreach ($resting->getElementsByTagName('*') as $node) {
            if (!in_array(strtolower($node->tagName), array('title', 'desc', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon'), true)) return null;
        }
        $markup = ($this->svgMarkup)($svg);
        if ('' === $markup || !SourceDom::isSafeSvgContent($markup)) return null;
        if (null !== $mixed) {
            $presentation = $this->mixedPresentation($control, $mixed, $always);
            // A display:none label can already be ignored by the icon-only
            // path. Keep its original box rules and sizing checks in that case.
            if ('' !== $presentation['label'] || !$this->icon($control)?->isSameNode($svg)) {
                return array('artwork' => $markup) + $presentation;
            }
        }
        $button = $this->styles->conditionalStyle()->authoredControlPresentation($control, self::BOX);
        $icon = $this->styles->conditionalStyle()->authoredControlPresentation($svg, array_merge(self::BOX, self::PAINT));
        $icon[''] ??= array();
        // A wrapped SVG's intrinsic attributes need not describe its painted
        // box: its wrapper can size it through inherited tokens or percentages.
        // The wrapper is the icon's box inside the control's padding, so the
        // nearest sized wrapper's dimensions become the native SVG's own; on
        // the button they would include its padding and shrink the artwork.
        if (!$svg->parentNode->isSameNode($control)) {
            $wrapped = array();
            for ($wrapper = $svg->parentNode; $wrapper instanceof DOMElement && !$wrapper->isSameNode($control); $wrapper = $wrapper->parentNode) {
                $dimensions = $this->styles->conditionalStyle()->authoredControlPresentation($wrapper, array('width', 'height'));
                foreach ($dimensions as $condition => $values) {
                    foreach ($values as $property => $value) {
                        if (isset($wrapped[$condition][$property])) continue;
                        $wrapped[$condition][$property] = true;
                        $icon[$condition][$property] = $this->styles->customProperties->resolveAtViewport($value, $wrapper, StyleResolver::MOBILE_REFERENCE_WIDTH);
                    }
                }
            }
        }
        // An unsized SVG in a definite-width control fills the control's
        // content box and takes its height from the viewBox ratio.
        $declared = fn (string $property): bool => isset($icon[''][$property]) || '' !== trim($svg->getAttribute($property))
            || isset($this->styles->authorViewport->collapsed($svg, array($property))[$property]);
        $definiteControl = array_filter($button, static fn (array $values): bool => (bool) preg_match('/^\d+(?:\.\d+)?(?:px|em|rem)$/D', CssValueInspector::withoutImportant($values['width'] ?? '')));
        if (!$declared('width') && !$declared('height') && '' !== trim($svg->getAttribute('viewBox') ?: $svg->getAttribute('viewbox')) && array() !== $definiteControl) {
            $icon['']['width'] = '100%';
            $icon['']['height'] = 'auto';
        }
        foreach (array('width', 'height') as $property) {
            if (!isset($icon[''][$property])) {
                $collapsed = $this->styles->authorViewport->collapsed($svg, array($property));
                $value = CssValueInspector::withoutImportant(trim($collapsed[$property] ?? $svg->getAttribute($property)));
                if (is_numeric($value)) $value .= 'px';
                if (!preg_match('/^\d+(?:\.\d+)?(?:px|em|rem)$/D', $value)) return null;
                $icon[''][$property] = $value;
            }
        }
        // Core's icon stylesheet sets fill:currentColor. That is not the SVG
        // initial fill and must not override authored presentation attributes.
        foreach (self::PAINT as $property) {
            if (!isset($icon[''][$property]) && $svg->hasAttribute($property)) $icon[''][$property] = $svg->getAttribute($property);
        }
        // A box around the artwork, up to the control, can paint it instead.
        for ($wrapper = $svg->parentNode; !isset($icon['']['fill']) && $wrapper instanceof DOMElement; $wrapper = $wrapper->parentNode) {
            $fill = $this->styles->conditionalStyle()->authoredControlPresentation($wrapper, array('fill'))['']['fill'] ?? null;
            if (null !== $fill) $icon['']['fill'] = $this->styles->customProperties->resolveAtViewport($fill, $wrapper, StyleResolver::MOBILE_REFERENCE_WIDTH);
            if ($wrapper->isSameNode($control)) break;
        }
        $icon['']['fill'] ??= 'black';
        $icon['']['stroke'] ??= 'none';
        return array('artwork' => $markup, 'button' => $button, 'icon' => $icon);
    }

    /** @return array{svg:DOMElement,label:string,labelBox:DOMElement,labelBeforeIcon:bool,layout:DOMElement}|null */
    private function mixedContent(DOMElement $control): ?array
    {
        $svg = $labelBox = null;
        $label = '';
        $scan = function (DOMElement $box) use (&$scan, &$svg, &$labelBox, &$label): bool {
            foreach ($box->childNodes as $child) {
                if ($child instanceof DOMText && '' !== trim($child->data)) {
                    if (null !== $labelBox) return false;
                    $label = $child->data;
                    $labelBox = $box;
                } elseif ($child instanceof DOMElement) {
                    $tag = strtolower($child->tagName);
                    // A hidden alternate SVG does not count as resting artwork.
                    if (('svg' === $tag || $child->getElementsByTagName('svg')->length > 0)
                        && 'none' === ($this->resolvedAt($child, array('display'))['display'] ?? '')) continue;
                    if ('svg' === $tag) {
                        if (null !== $svg) return false;
                        $svg = $child;
                    } elseif (!in_array($tag, array('div', 'span', 'i', 'b', 'em', 'strong', 'small'), true) || !$scan($child)) {
                        return false;
                    }
                }
            }
            return true;
        };
        if (!$scan($control) || !$svg instanceof DOMElement || !$labelBox instanceof DOMElement) return null;
        $layout = $svg->parentNode;
        while ($layout instanceof DOMElement && !$layout->isSameNode($labelBox) && !SourceDom::elementContains($layout, $labelBox)) $layout = $layout->parentNode;
        if (!$layout instanceof DOMElement) return null;

        // Compare the two branches at the common box, including bare text nodes.
        foreach ($layout->childNodes as $child) {
            if ($child instanceof DOMElement && ($child->isSameNode($svg) || SourceDom::elementContains($child, $svg))) {
                $before = false;
                break;
            }
            if (($labelBox->isSameNode($layout) && $child instanceof DOMText && '' !== trim($child->data))
                || ($child instanceof DOMElement && ($child->isSameNode($labelBox) || SourceDom::elementContains($child, $labelBox)))) {
                $before = true;
                break;
            }
        }
        return array('svg' => $svg, 'label' => $label, 'labelBox' => $labelBox, 'labelBeforeIcon' => $before ?? false, 'layout' => $layout);
    }

    /** @param list<string> $properties @return array<string,string> */
    private function resolvedAt(DOMElement $box, array $properties, float $width = StyleResolver::MOBILE_REFERENCE_WIDTH): array
    {
        return array_filter(array_map(
            fn (string $value): string => $this->styles->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($value), $box, $width),
            $this->styles->authorViewport->atViewport($box, $properties, $width)
        ), static fn (string $value): bool => '' !== $value);
    }

    /**
     * Reparent the layout box's children, not its geometry. Each viewport
     * snapshot resolves the original cascade and tokens before wrappers go away.
     *
     * @param array{svg:DOMElement,label:string,labelBox:DOMElement,labelBeforeIcon:bool,layout:DOMElement} $mixed
     * @return array{label:string,labelBeforeIcon:bool,button:array<string,array<string,string>>,icon:array<string,array<string,string>>,labelStyle:array<string,array<string,string>>}
     */
    private function mixedPresentation(DOMElement $control, array $mixed, bool $always): array
    {
        $breakpoints = $always ? $this->styles->authorViewport->widthBreakpoints() : array();
        $samples = array();
        $lower = 0.0;
        foreach ($breakpoints as $edge) {
            if ($edge <= $lower) continue;
            $samples[] = array(($lower + $edge) / 2, $lower, $edge, false);
            $samples[] = array($edge, $edge, $edge, true);
            $lower = $edge;
        }
        $samples[] = array($always ? $lower + 1 : StyleResolver::MOBILE_REFERENCE_WIDTH, $lower, null, false);
        $branches = array();
        $visible = false;
        foreach ($samples as [$width, $start, $end, $exact]) {
            $snapshot = $this->mixedAt($control, $mixed['layout'], $mixed['svg'], $mixed['labelBox'], $width);
            $visible = $visible || 'none' !== ($snapshot['labelStyle']['display'] ?? '');
            $last = array_key_last($branches);
            if (null !== $last && $branches[$last]['styles'] === $snapshot) {
                $branches[$last]['end'] = $end;
                $branches[$last]['endInclusive'] = $exact;
            } else {
                $branches[] = array('start' => $start, 'end' => $end, 'startInclusive' => $exact, 'endInclusive' => $exact, 'styles' => $snapshot);
            }
        }
        $result = array('label' => $visible ? $mixed['label'] : '', 'labelBeforeIcon' => $mixed['labelBeforeIcon'], 'button' => array(), 'icon' => array(), 'labelStyle' => array());
        foreach ($branches as $index => $branch) {
            $query = array();
            // Bound both sides so an omitted property never leaks from the
            // previous width. Keep exact boundary values for inclusive queries.
            if ($index > 0) $query[] = '(width ' . ($branch['startInclusive'] ? '>=' : '>') . ' ' . CssLength::format($branch['start']) . ')';
            if (null !== $branch['end']) $query[] = '(width ' . ($branch['endInclusive'] ? '<=' : '<') . ' ' . CssLength::format($branch['end']) . ')';
            $condition = array() === $query ? '' : '@media ' . implode(' and ', $query);
            foreach ($branch['styles'] as $part => $values) $result[$part][$condition] = $values;
        }
        return $result;
    }

    /** @return array{button:array<string,string>,icon:array<string,string>,labelStyle:array<string,string>} */
    private function mixedAt(DOMElement $control, DOMElement $layout, DOMElement $svg, DOMElement $labelBox, float $width): array
    {
        $button = $this->resolvedAt($control, array_merge(self::BOX, array('padding-inline', 'padding-block', 'text-align', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-left-radius', 'border-bottom-right-radius')), $width);
        $flow = $this->resolvedAt($layout, self::LAYOUT, $width);
        // Core defaults to flex; a native flow-root button instead lays out
        // plain inline children in a line box, as the source button does.
        $display = $flow['display'] ?? '';
        $flow['display'] = in_array($display, array('', 'none', 'contents', 'inline'), true) ? 'flow-root' : $display;
        $flow += array('align-items' => 'normal', 'justify-content' => 'normal');
        $button = array_replace(array_diff_key($button, array_flip(self::LAYOUT)), $flow);
        $icon = $this->resolvedAt($svg, array_merge(self::BOX, self::PAINT), $width);
        foreach (array_merge(array('width', 'height'), self::PAINT) as $property) {
            if (!isset($icon[$property]) && $svg->hasAttribute($property)) {
                $value = $svg->getAttribute($property);
                $icon[$property] = is_numeric($value) && in_array($property, array('width', 'height'), true) ? $value . 'px' : $value;
            }
        }
        $margins = array('margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-block', 'margin-inline', 'margin-inline-start', 'margin-inline-end');
        for ($box = $svg->parentNode; $box instanceof DOMElement; $box = $box->parentNode) {
            $inheritedPaint = $this->resolvedAt($box, array_merge(array('color'), self::PAINT), $width);
            $icon += $inheritedPaint;
            if ($box->isSameNode($layout)) break;
            foreach ($this->resolvedAt($box, array_merge(array('width', 'height'), $margins), $width) as $property => $value) {
                if (!in_array($property, array('width', 'height'), true) || !str_ends_with($value, '%')) $icon[$property] = $value;
            }
        }
        if ('' !== ($svg->getAttribute('viewBox') ?: $svg->getAttribute('viewbox'))) {
            $icon['width'] ??= 'auto';
            $icon['height'] ??= 'auto';
        }
        // Core gives its stock artwork display:block, including in a flow button.
        $icon += array('display' => 'inline', 'fill' => 'black', 'stroke' => 'none');
        $label = array();
        $hidden = false;
        for ($box = $labelBox; $box instanceof DOMElement; $box = $box->parentNode) {
            $type = array();
            foreach ($this->resolvedAt($box, self::LABEL_TYPE, $width) as $property => $value) {
                $expanded = 'font' === $property ? CssFontShorthand::expand($value, true) : array();
                $type = array_replace($type, $expanded ?: array($property => $value));
            }
            $label += array_filter($type, static fn (string $value): bool => !in_array(strtolower($value), array('inherit', 'unset'), true));
            if (!$box->isSameNode($control) && SourceDom::elementContains($control, $box)) {
                $hidden = $hidden || $box->hasAttribute('hidden') || HiddenStateResolver::visuallyHidden($this->resolvedAt($box, HiddenStateResolver::VISUAL_HIDING_PROPERTIES, $width));
            }
        }
        if (!$labelBox->isSameNode($layout)) {
            $label += $this->resolvedAt($labelBox, array_merge(array('display'), $margins), $width);
        }
        if ($hidden) $label['display'] = 'none';
        return array('button' => $button, 'icon' => $icon, 'labelStyle' => $label);
    }

    /**
     * The icon as it rests without its source runtime. A SMIL animation with
     * `begin="indefinite"` starts only when script calls it, and the inline
     * SVG sanitizer drops it, so it never changes the painted resting icon.
     */
    private static function withoutScriptStartedAnimation(DOMElement $svg): DOMElement
    {
        $resting = $svg->cloneNode(true);
        if (!$resting instanceof DOMElement) return $svg;
        foreach (iterator_to_array($resting->getElementsByTagName('*')) as $node) {
            if (in_array(strtolower($node->tagName), array('animate', 'animatemotion', 'animatetransform', 'set'), true)
                && 'indefinite' === strtolower(trim($node->getAttribute('begin')))) {
                $node->parentNode?->removeChild($node);
            }
        }
        return $resting;
    }

    /** Materialize a passive, text-free stack of painted CSS bars as the native icon. */
    private function barArtwork(DOMElement $control): ?array
    {
        $properties = array('display', 'position', 'width', 'height', 'background', 'background-color', 'transform', 'top', 'bottom', 'left', 'right', 'margin', 'margin-top', 'margin-bottom', 'margin-left');
        $resolved = function (DOMElement $node) use ($properties): array {
            $values = array_replace(
                $this->styles->cascade->collapsedViewportDeclarations($node, $properties),
                $this->styles->authorViewport->collapsed($node, $properties)
            );
            foreach ($values as &$value) $value = $this->styles->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($value), $node, StyleResolver::MOBILE_REFERENCE_WIDTH);
            return $values;
        };
        $pixels = static function (string $value, float $reference = 0): ?float {
            if (preg_match('/^(-?[\d.]+)px$/D', $value, $match) || '0' === $value) return (float) ($match[1] ?? 0);
            if ($reference > 0 && preg_match('/^([\d.]+)%$/D', $value, $match)) return $reference * (float) $match[1] / 100;
            return null;
        };
        $bars = array();
        $controlBox = $resolved($control);
        $boxWidth = $pixels($controlBox['width'] ?? '') ?? 0.0;
        $boxHeight = $pixels($controlBox['height'] ?? '') ?? 0.0;
        $flowY = 0.0;
        foreach ($control->getElementsByTagName('*') as $node) {
            $hidden = false;
            for ($ancestor = $node; $ancestor instanceof DOMElement && !$ancestor->isSameNode($control); $ancestor = $ancestor->parentNode) {
                $rest = $this->styles->authorViewport->collapsed($ancestor, array('display', 'visibility'));
                $hidden = $hidden || $ancestor->hasAttribute('hidden') || 'none' === CssValueInspector::withoutImportant($rest['display'] ?? '') || 'hidden' === CssValueInspector::withoutImportant($rest['visibility'] ?? '');
            }
            if ($hidden) continue;
            $values = $resolved($node);
            if ('none' === CssValueInspector::withoutImportant($values['display'] ?? '')) continue;
            if ($node->childElementCount > 0) {
                if (preg_match('/^([\d.]+)px$/', $values['width'] ?? '', $w) && preg_match('/^([\d.]+)px$/', $values['height'] ?? '', $h)) {
                    $boxWidth = (float) $w[1];
                    $boxHeight = (float) $h[1];
                }
                continue;
            }
            if ('' !== trim($node->textContent ?? '')) continue;
            $color = $this->styles->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($values['background-color'] ?? $values['background'] ?? ''), $node, StyleResolver::MOBILE_REFERENCE_WIDTH);
            if (null === CssColor::parse($color) || CssValueInspector::isTransparentColor($color)) continue;
            if (preg_match('/scale\(\s*0\s*\)/i', $values['transform'] ?? '')) continue;
            $width = $pixels($values['width'] ?? '', $boxWidth) ?? 0;
            $height = $pixels($values['height'] ?? '', $boxHeight) ?? 0;
            if ($width < 8 || $height <= 0 || $height > $width / 4 || $boxHeight <= 0) return null;
            $absolute = 'absolute' === ($values['position'] ?? '');
            $top = $pixels($values['top'] ?? '', $boxHeight);
            $bottom = $pixels($values['bottom'] ?? '', $boxHeight);
            $left = $pixels($values['left'] ?? '', $boxWidth);
            $right = $pixels($values['right'] ?? '', $boxWidth);
            $x = $left ?? (null !== $right ? $boxWidth - $width - $right : 0);
            $y = $absolute ? ($top ?? (null !== $bottom ? $boxHeight - $height - $bottom : 0)) : $flowY;
            // Auto margins share the space both insets leave, centring the bar.
            if ($absolute && null !== $top && null !== $bottom && $this->centresVertically($values)) $y = $top + ($boxHeight - $top - $bottom - $height) / 2;
            $y += $pixels($values['margin-top'] ?? '') ?? 0;
            $x += $pixels($values['margin-left'] ?? '') ?? 0;
            if (!$absolute) $flowY = $y + $height + ($pixels($values['margin-bottom'] ?? '') ?? 0);
            if (preg_match('/translatey\(\s*([-\d.]+)px\s*\)/i', $values['transform'] ?? '', $offset)) {
                // Existing centered bar stacks use top/bottom:0 with translateY.
                if (null !== $top && null !== $bottom) $y = ($boxHeight - $height) / 2;
                $y += (float) $offset[1];
            }
            $bars[] = '<rect x="' . $x . 'px" y="' . $y . 'px" width="' . $width . '" height="' . $height . '" fill="' . htmlspecialchars($color, ENT_QUOTES) . '"/>';
        }
        if (count($bars) < 2 || count($bars) > 3 || $boxWidth <= 0) return null;
        $artwork = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $boxWidth . '" height="' . $boxHeight . '" viewBox="0 0 ' . $boxWidth . ' ' . $boxHeight . '" aria-hidden="true">' . implode('', $bars) . '</svg>';
        $button = $this->styles->conditionalStyle()->authoredControlPresentation($control, array('width', 'height', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'background', 'background-color', 'border', 'box-sizing'));
        return array('artwork' => $artwork, 'button' => $button, 'icon' => array('' => array('width' => $boxWidth . 'px', 'height' => $boxHeight . 'px', 'fill' => 'none')));
    }

    /** @param array<string,string> $values */
    private function centresVertically(array $values): bool
    {
        $margin = preg_split('/\s+/', trim($values['margin'] ?? '')) ?: array();
        $top = $values['margin-top'] ?? $margin[0] ?? '';
        $bottom = $values['margin-bottom'] ?? $margin[2] ?? $margin[0] ?? '';
        return 'auto' === $top && 'auto' === $bottom;
    }

    /**
     * Core reparents the opener inside the navigation. Freeze explicitly
     * inherited fonts against the original parent, even when both source
     * boxes happen to have identical typography. With no authored inherit,
     * leave the native button reset and existing replay unchanged.
     *
     * @param array<string,array<string,string>> $rules
     * @return array<string,array<string,string>>
     */
    private function sourceFontInheritance(array $rules, DOMElement $source): array
    {
        $parent = $source->parentNode;
        if (!$parent instanceof DOMElement) return $rules;
        $defaults = array('font-family' => 'serif', 'font-size' => '16px', 'font-weight' => '400', 'font-style' => 'normal', 'font-variant' => 'normal', 'font-stretch' => 'normal', 'line-height' => 'normal');
        $inherited = array_filter($rules[''] ?? array(), static fn (string $value, string $property): bool => 'inherit' === strtolower(trim(CssValueInspector::withoutImportant($value))) && ('font' === $property || isset($defaults[$property])), ARRAY_FILTER_USE_BOTH);
        if (array() !== $inherited) {
            for ($ancestor = $parent; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
                foreach ($this->styles->conditionalStyle()->authoredControlPresentation($ancestor, array_merge(array('font'), array_keys($defaults))) as $key => $declarations) {
                    if ('' !== $key && array() !== $declarations) $rules[$key] = array_replace($inherited, $rules[$key] ?? array());
                }
            }
        }
        $result = array();
        foreach ($rules as $condition => $values) {
            $conditions = '' === $condition ? array() : explode('{', $condition);
            foreach ($values as $property => $value) {
                $keyword = strtolower(trim(CssValueInspector::withoutImportant($value)));
                if ('inherit' !== $keyword || ('font' !== $property && !isset($defaults[$property]))) {
                    $result[$condition][$property] = $value;
                    continue;
                }
                foreach ('font' === $property ? $defaults : array($property => $defaults[$property]) as $longhand => $fallback) {
                    $resolved = $this->styles->typography()->conditionedInheritedPropertyOrigin($parent, $longhand, $conditions)['value'];
                    $result[$condition][$longhand] = '' === $resolved ? $fallback : $resolved;
                }
            }
        }
        return $result;
    }

    /** @param array<string,array<string,string>> $rules */
    public function css(string $selector, array $rules, DOMElement $source, bool $resolved = false): string
    {
        if (!$resolved) $rules = $this->sourceFontInheritance($rules, $source);
        $css = '';
        foreach ($rules as $condition => $values) {
            $parts = array();
            foreach ($values as $property => $value) {
                // The opener only paints in the collapsed state, so an
                // unconditional value takes its tokens at that viewport.
                if (!$resolved) {
                    $value = '' === $condition
                        ? $this->styles->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($value), $source, StyleResolver::MOBILE_REFERENCE_WIDTH)
                        : $this->styles->customProperties->resolve(CssValueInspector::withoutImportant($value), $source);
                }
                if ('' === $value || preg_match('/[{}<>;]|var\(|url\(/i', $value)) continue;
                $safeValues = $this->styles->stylesheetRuleAnalyzer()->safeVisualDeclarations(array($property => $value));
                // Resting classification deliberately omits transforms and
                // logical box sides; a replaced control owns those families.
                if (in_array($property, array('box-sizing', 'transform', 'transform-origin', 'translate', 'rotate', 'scale', 'margin-inline', 'margin-inline-start', 'margin-inline-end', 'flex-shrink', 'justify-self', 'vertical-align', 'opacity', 'visibility', 'fill', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-opacity', 'stroke-linecap', 'stroke-linejoin'), true)) $safeValues[$property] = $value;
                foreach ($safeValues as $name => $safe) $parts[] = $name . ':' . $safe . '!important';
            }
            if (array() === $parts) continue;
            $rule = $selector . '{' . implode(';', $parts) . '}';
            $css .= '' === $condition ? $rule : $condition . '{' . $rule . str_repeat('}', substr_count($condition, '{') + 1);
        }
        return $css;
    }
}
