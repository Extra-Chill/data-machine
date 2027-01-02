<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\BoxTreeWrapperEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use DOMElement;

/**
 * Where a site header that takes no space (fixed or absolute) ends over the
 * page, and where the page's own text starts below it. A header in normal
 * flow, a sticky one, and one in a box that reserves its height are not
 * overlays.
 */
final class HeaderOverlay
{
    private const TEXT_TAGS = array('h1', 'h2', 'h3', 'h4', 'h5', 'h6', ...DesignUsageCollector::BODY_TEXT_TAGS);

    /**
     * One row per viewport the header overlays the page at. `text_top` is the
     * topmost heading or paragraph below the header and `main_top` the content
     * edge of the main landmark, where the capture shows one. Without capture
     * evidence a row holds the header's declared height alone.
     *
     * @return list<array{viewport:int,header_bottom:float,text_top?:float,main_top?:float}>
     */
    public static function collect(DOMElement $body, StyleResolver $resolver, ?BoxTreeWrapperEvidence $capture): array
    {
        $header = self::siteHeader($body);
        if (null === $header) return array();
        $placement = $capture?->renderedPlacement($header);
        if (null === $capture || null === $placement) return self::declared($header, $resolver);
        $overlays = self::overlays($header, $placement, $capture, $body);
        $rows = array();
        foreach ($overlays as $viewport => $box) {
            // A side rail, a bottom bar and a full-screen menu are not bars
            // across the top that content starts below.
            if ($box['bottom'] <= 0 || 2 * $box['bottom'] > $viewport || $box['width'] < 2 * ($box['bottom'] - $box['top'])) continue;
            $rows[$viewport] = array('viewport' => $viewport, 'header_bottom' => $box['bottom']);
        }
        if (array() === $rows) return array();
        foreach ($body->getElementsByTagName('main') as $main) {
            foreach ($capture->renderedPlacement($main) ?? array() as $viewport => $box) if (isset($rows[$viewport])) $rows[$viewport]['main_top'] ??= $box['content_top'];
        }
        foreach (self::contentText($body, $header) as $text) {
            foreach ($capture->renderedPlacement($text) ?? array() as $viewport => $box) {
                if (!isset($rows[$viewport]) || $box['top'] < $rows[$viewport]['header_bottom']) continue;
                $rows[$viewport]['text_top'] = min($rows[$viewport]['text_top'] ?? $box['top'], $box['top']);
            }
        }
        ksort($rows);
        return array_values($rows);
    }

    /**
     * The page's first header landmark outside its content, else its first
     * navigation. A pager in the content is a navigation too, and can come
     * before the header.
     */
    private static function siteHeader(DOMElement $body): ?DOMElement
    {
        $navigation = null;
        foreach ($body->getElementsByTagName('*') as $element) {
            $landmark = self::landmark($element);
            if (!in_array($landmark, array('header', 'nav'), true) || ('nav' === $landmark && null !== $navigation)
                || self::within($element, static fn(DOMElement $ancestor): bool => in_array(strtolower($ancestor->tagName), array('article', 'section', 'aside'), true) || in_array(self::landmark($ancestor), array('main', 'footer'), true))) continue;
            if ('header' === $landmark) return $element;
            $navigation = $element;
        }
        return $navigation;
    }

    /**
     * The out-of-flow box that places the header, per viewport it takes no
     * space at: the header, a wrapper around it alone, or, when the header
     * itself has no area, a bar inside it.
     *
     * @param array<int,array{position:string,top:float,bottom:float,width:float,content_top:float}> $placement
     * @return array<int,array{position:string,top:float,bottom:float,width:float,content_top:float}>
     */
    private static function overlays(DOMElement $header, array $placement, BoxTreeWrapperEvidence $capture, DOMElement $body): array
    {
        $overlays = self::outOfFlow($placement);
        for ($wrapper = $header->parentNode; $wrapper instanceof DOMElement && !$wrapper->isSameNode($body) && array() === self::contentText($wrapper, $header); $wrapper = $wrapper->parentNode) {
            $boxes = $capture->renderedPlacement($wrapper) ?? array();
            $positioned = self::outOfFlow($boxes);
            // A wrapper in flow with a height of its own reserves the space.
            $overlays = $positioned + array_diff_key($overlays, $boxes);
            $placement += $boxes;
        }
        foreach ($header->getElementsByTagName('*') as $bar) {
            $overlays += array_diff_key(self::outOfFlow($capture->renderedPlacement($bar) ?? array()), $placement);
        }
        return $overlays;
    }

    /**
     * @param array<int,array{position:string,top:float,bottom:float,width:float,content_top:float}> $placement
     * @return array<int,array{position:string,top:float,bottom:float,width:float,content_top:float}>
     */
    private static function outOfFlow(array $placement): array
    {
        return array_filter($placement, static fn(array $box): bool => in_array($box['position'], array('absolute', 'fixed'), true));
    }

    /** @return list<array{viewport:int,header_bottom:float}> */
    private static function declared(DOMElement $header, StyleResolver $resolver): array
    {
        $rows = array();
        foreach (array(390, 1440) as $viewport) {
            $styles = $resolver->authorViewport->atViewport($header, array('position', 'top', 'height'), $viewport);
            if (!in_array(CssValueInspector::declared($styles, 'position'), array('absolute', 'fixed'), true)) continue;
            $length = static fn(string $property): ?float => CssLength::toPx($resolver->customProperties->resolveAtViewport(CssValueInspector::declared($styles, $property), $header, $viewport));
            $height = $length('height');
            if (null !== $height && $height > 0) $rows[] = array('viewport' => $viewport, 'header_bottom' => $height + max(0.0, $length('top') ?? 0.0));
        }
        return $rows;
    }

    /** @return list<DOMElement> The headings and paragraphs that are page content, not site chrome. */
    private static function contentText(DOMElement $root, DOMElement $header): array
    {
        $text = array();
        foreach ($root->getElementsByTagName('*') as $element) {
            if (in_array(strtolower($element->tagName), self::TEXT_TAGS, true) && '' !== trim($element->textContent)
                && !self::within($element, static fn(DOMElement $ancestor): bool => $ancestor->isSameNode($header) || in_array(self::landmark($ancestor), array('nav', 'footer'), true))) $text[] = $element;
        }
        return $text;
    }

    /** @param callable(DOMElement):bool $matches */
    private static function within(DOMElement $element, callable $matches): bool
    {
        for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) if ($matches($ancestor)) return true;
        return false;
    }

    private static function landmark(DOMElement $element): string
    {
        return ShellLandmarkPolicy::elementLandmarkKind($element);
    }
}
