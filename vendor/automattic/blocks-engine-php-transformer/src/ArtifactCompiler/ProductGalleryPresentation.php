<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;
use DOMElement;

/** Presentation of a gallery already joined to a product's images. */
final class ProductGalleryPresentation
{
    public static function isGallery(DOMElement $element): bool
    {
        if (self::isThumbnailRail($element)) return false;
        if (!preg_match('/(?:gallery|carousel|slideshow)/i', $element->getAttribute('class') . ' ' . $element->getAttribute('aria-label')) && !$element->hasAttribute(CaptureEvidence::GALLERY) && !$element->hasAttribute(CaptureEvidence::GALLERY_SEQUENCE)) return false;
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->hasAttribute('hidden') || 'dialog' === $node->tagName || 'dialog' === $node->getAttribute('role') || CssValueInspector::hidesBox(SourceDeclarations::inline($node))) return false;
        }
        return true;
    }

    public static function isThumbnailRail(DOMElement $element): bool
    {
        return (bool) preg_match('/(?:^|[\s_-])(?:thumbs|thumbnails)(?:\s|$)/i', $element->getAttribute('class'));
    }

    public static function isThumbnail(DOMElement $image, DOMElement $gallery): bool
    {
        for ($node = $image->parentNode; $node instanceof DOMElement && $node !== $gallery; $node = $node->parentNode) {
            if (self::isThumbnailRail($node)) return true;
        }
        return false;
    }

    public static function capture(DOMElement $gallery, array $images, array $stylesheets): array
    {
        $facts = array('images' => $images, 'reset_outer_margin' => true);
        $classes = SourceDom::boundedClassTokens($gallery->getAttribute('class'));
        if ($classes) $facts['class_name'] = implode(' ', $classes);
        foreach ($gallery->attributes as $attribute) {
            if (preg_match('/^data-(?!wp-)[a-z0-9_-]+$/D', $attribute->name)) $facts['identity_attributes'][$attribute->name] = $attribute->value;
        }
        $rails = array();
        foreach ($gallery->getElementsByTagName('*') as $child) {
            if (self::isThumbnailRail($child)) $rails[] = $child;
        }
        $rules = self::styleRules($stylesheets);
        $cascade = new SourceCascade(new SourceStyleResolutionState());
        foreach ($gallery->getElementsByTagName('img') as $main) {
            if (self::isThumbnail($main, $gallery)) continue;
            $style = self::declarations($cascade, $main, array('aspect-ratio', 'width', 'height'), $rules, StyleResolver::DESKTOP_REFERENCE_WIDTH);
            $ratio = CssValueInspector::declared($style, 'aspect-ratio');
            if (preg_match('~^(\d+(?:\.\d+)?)\s*/\s*(\d+(?:\.\d+)?)$~D', $ratio, $parts) && (float) $parts[1] > 0 && (float) $parts[2] > 0) {
                $facts['main_aspect_ratio'] = $parts[1] . '/' . $parts[2];
            } else {
                $width = CssValueInspector::declared($style, 'width') ?: $main->getAttribute('width') . 'px';
                $height = CssValueInspector::declared($style, 'height') ?: $main->getAttribute('height') . 'px';
                if (preg_match('/^\d+(?:\.\d+)?px$/D', $width) && preg_match('/^\d+(?:\.\d+)?px$/D', $height) && (float) $width > 0 && (float) $height > 0) $facts['main_aspect_ratio'] = (float) $width . '/' . (float) $height;
            }
            break;
        }
        $query = self::thumbnailHideQuery($gallery, $rails, $rules, $cascade);
        if ('' !== $query) $facts['thumbnail_hide_query'] = $query;
        return $facts;
    }

    private static function styleRules(array $stylesheets): array
    {
        $rules = array();
        $transformer = new CssStylesheetTransformer();
        foreach ($stylesheets as $sheet) {
            if (!StylesheetActivation::active($sheet)) continue;
            $media = trim((string) ($sheet['media'] ?? ''));
            $transformer->visitStyleRules($sheet['cascade_content'] ?? $sheet['content'], static function (string $selectorList, string $body, array $conditions) use ($media, &$rules): void {
                $declarations = array_intersect_key(SourceDeclarations::parse($body), array_flip(array('display', 'aspect-ratio', 'width', 'height')));
                if (!$declarations) return;
                if ('' !== $media && 'all' !== $media) $conditions[] = '@media ' . $media;
                $rules[] = array('selectors' => CssStylesheetTransformer::splitSelectorList($selectorList) ?? array(), 'declarations' => $declarations, 'conditions' => $conditions);
            });
        }
        return $rules;
    }

    private static function declarations(SourceCascade $cascade, DOMElement $element, array $properties, array $rules, float $width): array
    {
        return $cascade->declarationsAtViewport($element, $properties, $rules, static function (string $selector) use ($element): bool {
            $match = CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($selector));
            return ($match['supported'] ?? false) && ($match['matches'] ?? false);
        }, $width);
    }

    /** Emit a single narrow-width hide condition only when the rail stays visible above it. */
    private static function thumbnailHideQuery(DOMElement $gallery, array $rails, array $rules, SourceCascade $cascade): string
    {
        if (!$rails) return '';
        $widths = array(1);
        foreach ($rules as $rule) {
            if (!isset($rule['declarations']['display'])) continue;
            foreach ($rule['conditions'] as $condition) {
                if (!preg_match('/^@media\s+(?:screen\s+and\s+)?\((min|max)-width:\s*(\d+(?:\.\d+)?)px\)$/iD', $condition, $match)) continue;
                $width = (float) $match[2];
                if ($width > 1) array_push($widths, $width - 0.02, $width, $width + 0.02);
            }
        }
        $widths = array_unique($widths, SORT_NUMERIC);
        sort($widths, SORT_NUMERIC);
        $lastHidden = null;
        $shown = false;
        foreach ($widths as $width) {
            $allHidden = true;
            foreach ($rails as $rail) {
                $hidden = false;
                for ($node = $rail; $node instanceof DOMElement && $node !== $gallery; $node = $node->parentNode) {
                    if ('none' !== CssValueInspector::declared(self::declarations($cascade, $node, array('display'), $rules, $width), 'display')) continue;
                    $hidden = true;
                    break;
                }
                $allHidden = $allHidden && $hidden;
            }
            if ($allHidden) {
                if ($shown) return '';
                $lastHidden = $width;
            } else {
                $shown = true;
            }
        }
        return $shown && null !== $lastHidden ? '(max-width: ' . $lastHidden . 'px)' : '';
    }
}
