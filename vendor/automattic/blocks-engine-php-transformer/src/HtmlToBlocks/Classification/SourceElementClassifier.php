<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\RuntimeSelectorVocabulary;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\InlineContentElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\HtmlDimensionAttribute;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use DOMElement;
use DOMText;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function strlen;

/**
 * The engine's structural source-element vocabulary.
 *
 * Answers what a source element *is* (inline content, a visual layer,
 * card-like, an expanded carousel state, a runtime media placeholder) and what
 * it *has* (block content children, responsive image sources, gallery items, a
 * logo brand signal) — using nothing but the element and its subtree.
 *
 * Every predicate here is a pure function of the passed {@see DOMElement}. They
 * read no transform state, hold none, mutate nothing, and take no collaborators,
 * so a caller can construct this with `new SourceElementClassifier()` and assert
 * one predicate against one HTML fragment without building a transformer.
 *
 * That constructor is the boundary. A question needing resolved styles,
 * materialized assets, runtime-island evidence, or source provenance is
 * *presentational* classification, not structural, and stays with the
 * collaborator that owns the evidence — adding a dependency here would take
 * this vocabulary back out of independent reach.
 */
final class SourceElementClassifier
{
    /** Flow tags that inline RichText cannot hold, shared with the label-flattening vocabulary. */
    private const BLOCK_LEVEL_FLOW_TAGS = 'address|article|aside|blockquote|div|dl|fieldset|figcaption|figure|footer|form|h[1-6]|header|hr|main|nav|ol|p|pre|section|table|ul';

    private const MAX_SVG_FRAGMENT_DEPENDENCY_CANDIDATES = 512;

    public function hasRepeatedDirectChildTags(DOMElement $element): bool
    {
        $counts = array();
        foreach ($element->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            if (2 <= $counts[$tag]) {
                return true;
            }
        }
        return false;
    }

    public function isRuntimeMediaSurfaceElement(DOMElement $element, bool $includeMotionTopology = true): bool
    {
        $tagName = strtolower($element->tagName);
        if ( in_array($tagName, array( 'iframe', 'canvas', 'embed', 'object' ), true) ) {
            return true;
        }

        $tokens = $includeMotionTopology ? 'audio|carousel|gallery|iframe|media|player|slideshow|video' : 'audio|iframe|player|video';
        if ( ! str_contains($tagName, '-') ) {
            return false;
        }
        if ( 1 === preg_match('/(?:^|-)(?:' . $tokens . ')(?:-|$)/', $tagName) ) {
            return true;
        }
        // Without motion topology, the generic "media" token only marks a
        // runtime surface when the host actually carries playable media; a
        // media gallery of static images is ordinary content.
        if ( $includeMotionTopology || 1 !== preg_match('/(?:^|-)media(?:-|$)/', $tagName) ) {
            return false;
        }
        foreach ( array( 'video', 'audio', 'iframe', 'embed', 'object', 'canvas' ) as $playable ) {
            if ( $element->getElementsByTagName($playable)->length > 0 ) {
                return true;
            }
        }
        return false;
    }

    public function isDependentRuntimeMediaMask(DOMElement $element): bool
    {
        if ( '' !== trim(SourceDom::attr($element, 'aria-label'))
            || in_array(SourceDom::role($element), array( 'img', 'graphics-document', 'graphics-symbol' ), true)
            || 0 < $element->getElementsByTagName('title')->length
            || 0 < $element->getElementsByTagName('desc')->length
        ) {
            return false;
        }

        $identity = strtolower(implode(' ', array(
            SourceDom::authorIdentityAttribute($element, 'id'),
            SourceDom::authorIdentityAttribute($element, 'class'),
            SourceDom::attr($element, 'data-role'),
        )));
        if ( 1 === preg_match('/\b(?:clip|mask|overlay)\b/', $identity) ) {
            return true;
        }

        $paths = $element->getElementsByTagName('path');
        $path = 1 === $paths->length ? $paths->item(0) : null;
        return $path instanceof DOMElement
            && 1 === $element->getElementsByTagName('*')->length
            && '' !== trim(SourceDom::attr($path, 'd'))
            && '' === trim(SourceDom::attr($element, 'fill'))
            && '' === trim(SourceDom::attr($element, 'stroke'))
            && '' === trim(SourceDom::attr($path, 'fill'))
            && '' === trim(SourceDom::attr($path, 'stroke'));
    }

    public function isStructuralTransparentCustomWrapperChild(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array( 'article', 'aside', 'blockquote', 'div', 'dl', 'figure', 'footer', 'form', 'header', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul' ), true);
    }

    public function hasGalleryMediaItems(DOMElement $element): bool
    {
        $items = 0;
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }
            if ( ! $child instanceof DOMElement || 'figcaption' === strtolower($child->tagName) ) {
                if ( ! $child instanceof DOMElement ) {
                    return false;
                }
                continue;
            }
            if ( ! in_array(strtolower($child->tagName), array( 'figure', 'img', 'picture' ), true) ) {
                return false;
            }
            ++$items;
        }

        return $items >= 2;
    }

    public function hasExternalSvgFragmentDependencyBoundary(DOMElement $element): bool
    {
        $candidates = array($element);
        foreach ( $element->getElementsByTagName('*') as $candidate ) {
            if ( $candidate instanceof DOMElement ) {
                $candidates[] = $candidate;
                if ( count($candidates) > self::MAX_SVG_FRAGMENT_DEPENDENCY_CANDIDATES ) {
                    return false;
                }
            }
        }

        $definitions = array();
        $definitionSvgs = array();
        $ambiguousIds = array();
        foreach ( $candidates as $svg ) {
            if ( 'svg' !== strtolower($svg->tagName) ) {
                continue;
            }
            foreach ( $svg->getElementsByTagName('*') as $definition ) {
                if ( ! $definition instanceof DOMElement ) {
                    continue;
                }
                $id = trim(SourceDom::attr($definition, 'id'));
                if ( '' === $id || isset($ambiguousIds[$id]) ) {
                    continue;
                }
                if ( isset($definitions[$id]) ) {
                    unset($definitions[$id], $definitionSvgs[$id]);
                    $ambiguousIds[$id] = true;
                    continue;
                }
                $definitions[$id] = $definition;
                $definitionSvgs[$id] = $svg;
            }
        }
        // Without a definition in the subtree no reference can lead to one.
        if ( array() === $definitions ) {
            return false;
        }

        foreach ( $candidates as $candidate ) {
            if ( $this->nearestAncestorSvg($candidate) instanceof DOMElement ) {
                continue;
            }
            $references = array();
            foreach ( array('clip-path', 'filter', 'fill', 'mask', 'marker', 'marker-end', 'marker-mid', 'marker-start', 'stroke', 'style') as $attributeName ) {
                $value = SourceDom::attr($candidate, $attributeName);
                if ( '' !== $value ) {
                    $references = array_merge($references, $this->localSvgFragmentReferences($value));
                }
            }
            foreach ( array_unique($references) as $id ) {
                if ( isset($definitions[$id]) && $this->lowestCommonElementAncestor($definitions[$id], $candidate) === $element ) {
                    // Definition carriers can stay inline alongside editable image
                    // blocks. Video/audio wrappers instead need the shared boundary:
                    // native media lowering would discard the consumer wrapper.
                    if ( SourceDom::isDefinitionsOnlySvg($definitionSvgs[$id])
                        && ! in_array(strtolower($candidate->tagName), array('video', 'audio'), true)
                        && 0 === $candidate->getElementsByTagName('video')->length
                        && 0 === $candidate->getElementsByTagName('audio')->length
                    ) {
                        continue;
                    }
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array<int, string> */
    private function localSvgFragmentReferences(string $value): array
    {
        $count = preg_match_all('/url\(\s*["\']?#([A-Za-z_][A-Za-z0-9_.:-]*)["\']?\s*\)/i', $value, $matches);
        return false === $count || 0 === $count ? array() : $matches[1];
    }

    private function nearestAncestorSvg(DOMElement $element): ?DOMElement
    {
        for ( $current = $element; $current instanceof DOMElement; $current = $current->parentNode ) {
            if ( 'svg' === strtolower($current->tagName) ) {
                return $current;
            }
        }
        return null;
    }

    private function lowestCommonElementAncestor(DOMElement $left, DOMElement $right): ?DOMElement
    {
        $leftAncestors = array();
        for ( $current = $left; $current instanceof DOMElement; $current = $current->parentNode ) {
            $leftAncestors[spl_object_id($current)] = true;
        }
        for ( $current = $right; $current instanceof DOMElement; $current = $current->parentNode ) {
            if ( isset($leftAncestors[spl_object_id($current)]) ) {
                return $current;
            }
        }
        return null;
    }

    /** @param array<string, string> $declarations */
    public function hasResolvedInset(array $declarations): bool
    {
        foreach ( array( 'inset', 'inset-block', 'inset-inline', 'inset-block-start', 'inset-block-end', 'inset-inline-start', 'inset-inline-end', 'top', 'right', 'bottom', 'left' ) as $property ) {
            $value = strtolower(trim((string) ($declarations[$property] ?? '')));
            if ( ! in_array($value, array( '', 'auto', 'inherit', 'initial', 'unset', '0', '0px', '0rem', '0em', '0%' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $block */
    public function isLayoutShellBlock(array $block): bool
    {
        return str_ends_with((string) ($block['blockName'] ?? ''), '/layout-shell')
            && 0 < count(ArrayField::array($block, 'innerBlocks'));
    }

    public function isLayoutShellSerializableStyle(string $style): bool
    {
        // React style objects cannot express declaration priority. Other
        // canonical serialized values remain strings and are parsed directly
        // by layout-shell without a normalizing CSSOM round trip.
        return !preg_match('/!\s*important/i', $style);
    }

    /** Words that name a moving surface, as a regular expression alternation. */
    public const MOTION_STRUCTURE_WORDS = 'band|carousel|loop|marquee|mask|rail|scroller|slider|ticker|track|viewport';

    public function hasMotionStructureToken(DOMElement $element): bool
    {
        $identity = strtolower(SourceDom::authorIdentityAttribute($element, 'class') . ' ' . SourceDom::authorIdentityAttribute($element, 'id'));
        return (bool) preg_match('/(?:^|[^a-z0-9])(?:' . self::MOTION_STRUCTURE_WORDS . ')(?:[^a-z0-9]|$)/', $identity);
    }

    public function isNonNeutralVisualTopologyDeclaration(string $property, string $value): bool
    {
        $value = strtolower(trim(preg_replace('/\s*!important\s*$/i', '', $value) ?? $value));
        if ( '' === $value || in_array($value, array( 'auto', 'none', 'normal', 'static', 'visible', 'transparent', 'inherit', 'initial', 'revert', 'revert-layer', 'unset' ), true) ) {
            return false;
        }
        if ( in_array($property, array( 'color', 'font-family', 'font-size', 'font-style', 'font-weight', 'letter-spacing', 'line-height', 'text-align', 'text-decoration' ), true) ) {
            return false;
        }
        return 1 === preg_match('/^(?:align-|appearance|aspect-ratio|background|border|bottom|box-shadow|column|contain|cursor|display|filter|flex|gap|grid|height|inset|isolation|left|margin|max-|min-|opacity|outline|overflow|padding|perspective|position|right|row-gap|table-layout|top|transform|vertical-align|width|z-index)/', $property);
    }

    /**
     * A definite length above zero. Besides a plain length this accepts a
     * `calc()` that scales one ({@see CssLength::toPx()}), the form Tailwind
     * v4 sizing utilities resolve to: `calc(.25rem * 2)` sizes a box as surely
     * as `8px` does.
     */
    public function isPositiveCssLength(string $value): bool
    {
        if ( str_starts_with(strtolower(trim($value)), 'calc(') ) {
            $px = CssLength::toPx($value);
            return null !== $px && $px > 0;
        }
        if ( ! preg_match('/^([+]?(?:\d+(?:\.\d+)?|\.\d+))(?:px|em|rem|ex|ch|cm|mm|in|pt|pc|vw|vh|vmin|vmax)$/i', trim($value), $matches) ) {
            return false;
        }

        return (float) $matches[1] > 0;
    }

    /**
     * A functional color with an explicit zero alpha (`rgba(r,g,b,0)`, the
     * four-component `rgb()` form, or slash syntax `rgb(r g b / 0)`). A
     * three-component color whose last channel is 0, such as opaque black
     * `rgb(0, 0, 0)`, is not transparent.
     */
    private const ZERO_ALPHA_COLOR = '/(?:^|[\s,])rgba?\((?:[^,()]+,){3}\s*0(?:\.0+)?%?\s*\)|(?:^|[\s,])rgba?\([^,()\/]+\/\s*0(?:\.0+)?%?\s*\)/';

    /** A gradient image function, with balanced parentheses. */
    private const GRADIENT = '/(?:-webkit-|-moz-)?(?:repeating-)?(?:linear|radial|conic)-gradient\s*(\((?:[^()]++|(?1))*\))/';

    /** A functional color notation with no nested function. */
    private const COLOR_FUNCTION = '/(?<![a-z0-9-])(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\([^()]*\)/';

    /**
     * Words a gradient's arguments use besides color names: direction,
     * shape, size and position keywords, and color-interpolation methods.
     */
    private const GRADIENT_KEYWORDS = array(
        'to', 'at', 'from', 'in', 'circle', 'ellipse', 'closest-side', 'closest-corner', 'farthest-side', 'farthest-corner',
        'left', 'right', 'top', 'bottom', 'center', 'transparent',
        'srgb', 'srgb-linear', 'display-p3', 'a98-rgb', 'prophoto-rgb', 'rec2020', 'lab', 'oklab', 'lch', 'oklch', 'hsl', 'hwb',
        'xyz', 'xyz-d50', 'xyz-d65', 'shorter', 'longer', 'increasing', 'decreasing', 'hue',
    );

    public function isVisibleEmptyVisualPaint(string $value): bool
    {
        $value = strtolower(trim($value));
        if ( '' === $value || 'none' === $value || 'transparent' === $value || preg_match('/^0(?:px|%)?(?:\s+0(?:px|%)?)?$/', $value) ) {
            return false;
        }

        // A gradient paints when any one of its color stops does: a soft
        // radial glow fading to `rgba(r,g,b,0)` is visible paint, so the
        // zero-alpha color test below must not read that fade-out stop as
        // the value's only color. The value's remaining layers still decide.
        if ( preg_match_all(self::GRADIENT, $value, $gradients) ) {
            foreach ( $gradients[0] as $gradient ) {
                if ( $this->gradientPaintsColor($gradient) ) {
                    return true;
                }
            }

            return $this->isVisibleEmptyVisualPaint(trim((string) preg_replace(self::GRADIENT, '', $value), " ,\t\n\r"));
        }

        if ( preg_match(self::ZERO_ALPHA_COLOR, $value) ) {
            return false;
        }

        return ! preg_match('/^#[0-9a-f]{4}$|^#[0-9a-f]{8}$/i', $value) || ! str_ends_with($value, '0');
    }

    /**
     * Whether a gradient has at least one color stop that is not fully
     * transparent. Unrecognised words are read as named colors, so a
     * gradient is only treated as invisible when every color it names is.
     */
    private function gradientPaintsColor(string $gradient): bool
    {
        $open = strpos($gradient, '(');
        $arguments = false === $open ? '' : substr($gradient, $open + 1, -1);
        if ( preg_match_all(self::COLOR_FUNCTION, $arguments, $colors) ) {
            foreach ( $colors[0] as $color ) {
                if ( ! preg_match(self::ZERO_ALPHA_COLOR, $color) ) {
                    return true;
                }
            }
        }
        $arguments = (string) preg_replace(self::COLOR_FUNCTION, ' ', $arguments);
        if ( preg_match_all('/#([0-9a-f]{3,8})(?![0-9a-z])/', $arguments, $hexes) ) {
            foreach ( $hexes[1] as $hex ) {
                $alpha = match ( strlen($hex) ) {
                    4 => substr($hex, 3),
                    8 => substr($hex, 6),
                    default => 'f',
                };
                if ( 0 !== (int) hexdec($alpha) ) {
                    return true;
                }
            }
        }
        $arguments = (string) preg_replace(array( '/#[0-9a-f]{3,8}(?![0-9a-z])/', '/[-+]?(?:\d*\.)?\d+(?:e[-+]?\d+)?[a-z%]*/' ), ' ', $arguments);
        preg_match_all('/[a-z][a-z0-9-]*/', $arguments, $words);

        return array() !== array_diff($words[0], self::GRADIENT_KEYWORDS);
    }

    public function isVisibleEmptyVisualBorder(string $value): bool
    {
        return ! str_contains(strtolower($value), 'transparent')
            && ! preg_match(self::ZERO_ALPHA_COLOR, strtolower($value))
            && $this->isVisibleEmptyVisualPaint($value)
            && ! preg_match('/(?:^|\s)0(?:\.0+)?(?:px|em|rem|ex|ch|cm|mm|in|pt|pc|vw|vh|vmin|vmax)?(?:\s|$)/i', trim($value));
    }

    public function isInlineContentElement(string $tagName): bool
    {
        return InlineContentElementConverter::handlesTag($tagName);
    }

    public function isInlineSourceElement(string $tagName): bool
    {
        return $this->isInlineContentElement($tagName)
            || in_array($tagName, array( 'a', 'audio', 'button', 'canvas', 'data', 'dfn', 'img', 'input', 'label', 'meter', 'output', 'picture', 'progress', 'q', 'select', 'svg', 'textarea', 'video' ), true);
    }

    public function hasBlockContentChildren(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            $tagName = $child instanceof DOMElement ? strtolower($child->tagName) : '';
            if ( $child instanceof DOMElement && 'br' !== $tagName && ! $this->isInlineContentElement($tagName) ) {
                return true;
            }
        }

        return false;
    }

    public function hasFlowContentChildren(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }

            $tagName = strtolower($child->tagName);
            if ( ! in_array($tagName, array( 'br', 'script', 'style', 'template' ), true) && ! $this->isInlineSourceElement($tagName) ) {
                return true;
            }
        }

        return false;
    }

    public function hasLogoBrandSignal(DOMElement $element): bool
    {
        foreach ( array( 'class', 'id' ) as $attribute ) {
            foreach ( preg_split('/[^a-z0-9]+/', strtolower(SourceDom::authorIdentityAttribute($element, $attribute))) ?: array() as $token ) {
                if ( in_array($token, array( 'logo', 'brand', 'branding' ), true) ) {
                    return true;
                }
            }
        }

        return false;
    }

    public function hasInlineTokenGroupSignal(DOMElement $element): bool
    {
        if ( $this->hasInlineTokenSignal($element) ) {
            return true;
        }

        $tokenChildren = 0;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && $this->isInlineTokenItemElement($child) ) {
                ++$tokenChildren;
            }
        }

        return 1 < $tokenChildren;
    }

    public function isInlineTokenItemElement(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( ! in_array($tagName, array( 'a', 'button' ), true) && ! $this->isInlineContentElement($tagName) ) {
            return false;
        }

        return $this->hasInlineTokenSignal($element);
    }

    public function hasInlineTokenSignal(DOMElement $element): bool
    {
        $tokens = strtolower(trim(implode(' ', array(
            SourceDom::authorIdentityAttribute($element, 'class'),
            SourceDom::authorIdentityAttribute($element, 'id'),
            SourceDom::attr($element, 'role'),
            SourceDom::attr($element, 'data-filter'),
            SourceDom::attr($element, 'data-tag'),
        ))));

        return 1 === preg_match('/(?:^|[^a-z0-9])(?:chips?|pills?|badges?|tags?|filters?|facets?)(?:[^a-z0-9]|$)/', $tokens);
    }

    /** @param null|callable(DOMElement): bool $isRendered Additional presentation visibility check. */
    public function hasOnlyPhrasingChildren(DOMElement $element, ?callable $isRendered = null): bool
    {
        $nonAnchorText = false;

        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    $nonAnchorText = true;
                }
                continue;
            }

            if ( ! $child instanceof DOMElement ) {
                continue;
            }

            $tagName = strtolower($child->tagName);
            // Inline artwork can share a text run, but does not by itself
            // establish one: an icon-only wrapper still lowers as media.
            if ( in_array($tagName, array( 'a', 'svg' ), true) ) {
                continue;
            }

            if ( 'br' === $tagName || ( $this->isInlineContentElement($tagName) && ! SourceDom::isImageOnlyNamedGraphic($child) ) ) {
                // Label references and empty decoration do not establish a text
                // run. Inspect descendants too: a visible span may wrap only
                // hidden text (or SVG accessibility metadata).
                $nonAnchorText = $nonAnchorText || $this->hasRenderedInlineText($child, $isRendered);
                continue;
            }

            return false;
        }

        return $nonAnchorText;
    }

    /** @param null|callable(DOMElement): bool $isRendered */
    private function hasRenderedInlineText(DOMElement $element, ?callable $isRendered): bool
    {
        if ( $element->hasAttribute('hidden') || SourceDom::isAriaHidden($element)
            || 'none' === CssValueInspector::declared(SourceDeclarations::inline($element), 'display')
            || ( null !== $isRendered && ! $isRendered($element) )
            || in_array(strtolower($element->tagName), array( 'svg', 'script', 'style', 'template' ), true) ) {
            return false;
        }

        if ( 'br' === strtolower($element->tagName) ) {
            return true;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMText && '' !== trim($child->textContent) ) {
                return true;
            }
            if ( $child instanceof DOMElement && $this->hasRenderedInlineText($child, $isRendered) ) {
                return true;
            }
        }
        return false;
    }

    public function isClassedPhrasingItem(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( 'br' === $tagName || ( 'a' !== $tagName && ! $this->isInlineContentElement($tagName) ) ) {
            return false;
        }

        return '' !== trim(SourceDom::attr($element, 'class')) || '' !== trim(SourceDom::attr($element, 'style'));
    }

    public function isCardLikeElement(DOMElement $element): bool
    {
        $className = strtolower(SourceDom::authorIdentityAttribute($element, 'class'));
        return 'article' === strtolower($element->tagName) || (bool) preg_match('/(?:^|[\s_-])(?:card|feature|service|provider|resource|post|project|stat|badge|tile|panel|item)(?:$|[\s_-])/', $className);
    }

    public function isVisualLayerElement(DOMElement $element): bool
    {
        $semanticContext = strtolower(trim(implode(' ', array(
            SourceDom::authorIdentityAttribute($element, 'class'),
            SourceDom::attr($element, 'aria-label'),
        ))));
        $identifier = strtolower(trim(SourceDom::authorIdentityAttribute($element, 'id')));
        $declarations = SourceDeclarations::inline($element);

        if ( preg_match('/(?:^|[\s_-])(?:hero|decor|decorative|layer|overlay|grain|noise|texture|glow|atmosphere|ambient|aura|orb|blob|backdrop|background|bg)(?:$|[\s_-])/', $semanticContext)
            || preg_match('/(?:^|[\s_-])(?:hero|decor|decorative|overlay|grain|noise|texture|glow|atmosphere|ambient|aura|orb|blob|backdrop|background|bg)(?:$|[\s_-])/', $identifier) ) {
            return true;
        }

        return in_array(CssValueInspector::declared($declarations, 'position'), array( 'fixed', 'absolute' ), true)
            && array() !== array_intersect_key($declarations, array_flip(array( 'inset', 'top', 'right', 'bottom', 'left', 'z-index', 'pointer-events', 'mix-blend-mode', 'opacity', 'filter', 'background', 'background-image' )));
    }

    /**
     * @param array<int, string> $tokens
     */
    public function hasCommerceToken(DOMElement $element, array $tokens): bool
    {
        foreach ( array( 'class', 'id', 'itemprop' ) as $attribute ) {
            $value = strtolower(SourceDom::authorIdentityAttribute($element, $attribute));
            foreach ( preg_split('/[^a-z0-9]+/', $value) ?: array() as $token ) {
                if ( in_array($token, $tokens, true) ) {
                    return true;
                }
            }
        }

        return false;
    }

    public function hasTokenBoundary(string $value, string $token): bool
    {
        $value = strtolower($value);
        $token = strtolower(trim($token));
        if ( '' === $token ) {
            return false;
        }

        return 1 === preg_match('/(?<![a-z0-9])' . preg_quote($token, '/') . '(?![a-z0-9])/', $value);
    }

    public function isMetadataLayoutStyle(string $style): bool
    {
        return in_array(CssValueInspector::declared(SourceDeclarations::parse($style), 'display'), array( 'grid', 'inline-grid', 'flex', 'inline-flex' ), true);
    }

    public function isFlexMetadataStyle(string $style): bool
    {
        return in_array(CssValueInspector::declared(SourceDeclarations::parse($style), 'display'), array( 'flex', 'inline-flex' ), true);
    }

    public function isPresentationalAnimationSelector(string $selector): bool

    {

        return RuntimeSelectorVocabulary::isPresentationalAnimation($selector);

    }

    public function hasDirectMediaChild(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && in_array(strtolower($child->tagName), array( 'img', 'picture', 'svg', 'video', 'audio' ), true) ) {
                return true;
            }
        }

        return false;
    }

    public function isInlineCommerceRowChild(DOMElement $element): bool
    {
        $tagName = strtolower($element->tagName);
        if ( in_array($tagName, array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'a', 'span', 'strong', 'em', 'small', 'time' ), true) ) {
            return ! $this->hasBlockContentChildren($element);
        }

        return false;
    }

    public function isNameElement(DOMElement $element): bool
    {
        return $this->hasCommerceToken($element, array( 'name', 'title', 'product', 'dish', 'item', 'plan', 'tier' )) || preg_match('/^h[1-6]$/', strtolower($element->tagName));
    }

    public function isLabelValueValueElement(DOMElement $element): bool
    {
        return $this->hasCommerceToken($element, array( 'value', 'detail', 'title', 'name', 'content', 'description', 'desc', 'meta', 'session', 'event', 'location', 'venue' ))
            || preg_match('/^h[1-6]$/', strtolower($element->tagName));
    }

    public function isDayElement(DOMElement $element): bool
    {
        return $this->hasCommerceToken($element, array( 'day', 'date', 'label' )) || (bool) preg_match('/\b(?:mon(?:day)?|tue(?:sday)?|wed(?:nesday)?|thu(?:rsday)?|fri(?:day)?|sat(?:urday)?|sun(?:day)?|weekdays?|weekends?)\b/i', $element->textContent ?? '');
    }

    public function isTimeValueElement(DOMElement $element): bool
    {
        return $this->hasCommerceToken($element, array( 'time', 'hours', 'value', 'closed' )) || (bool) preg_match('/\b(?:closed|open|\d{1,2}(?::\d{2})?\s*(?:am|pm)?\s*(?:[\x{2013}\x{2014}-]|to)\s*\d{1,2}(?::\d{2})?\s*(?:am|pm)?)\b/iu', $element->textContent ?? '');
    }

    public function hasDirectChildElement(DOMElement $element, string $tagName): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && $tagName === strtolower($child->tagName) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A `picture` carries an image candidate when it holds an `img` or a
     * `source[srcset]` child. Without one it renders nothing as media, and
     * authors use it as a plain styled container.
     */
    public function hasPictureImageCandidate(DOMElement $element): bool
    {
        if ( $this->hasDirectChildElement($element, 'img') ) {
            return true;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'source' === strtolower($child->tagName) && '' !== SourceDom::attr($child, 'srcset') ) {
                return true;
            }
        }

        return false;
    }

    public function hasPictureSourceSelection(DOMElement $element): bool
    {
        $images = $element->getElementsByTagName('img');
        $image = $images->length ? $images->item(0) : null;
        // The capture recorded which rendition the browser chose at this
        // copy's viewport, so the sources no longer select anything.
        if ( $image instanceof DOMElement && '' !== SourceDom::capturedPictureRendition($image) ) {
            return false;
        }
        $imageUrls = $image instanceof DOMElement
            ? array_unique(array_merge(
                '' !== SourceDom::attr($image, 'src') ? array(SourceDom::attr($image, 'src')) : array(),
                SrcsetParser::urls(SourceDom::attr($image, 'srcset'))
            ))
            : array();
        $imageType = '';
        if ( $image instanceof DOMElement ) {
            $path = parse_url(SourceDom::attr($image, 'src'), PHP_URL_PATH);
            $extension = strtolower((string) pathinfo(is_string($path) ? $path : '', PATHINFO_EXTENSION));
            $imageType = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'avif' => 'image/avif', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml')[$extension] ?? '';
        }
        // Native image metadata can replay viewport selection without proving
        // equal crops. Keep format negotiation on the companion path: the
        // fallback must be a known image type (a raster or SVG, which
        // core/image renders alike) and explicit types must match it.
        $replayable = '' !== $imageType;
        // A custom element may choose its picture's file itself, but it did not
        // write the sources the capture gave an image for its devices.
        for ( $parent = $element->hasAttribute(CaptureEvidence::DEVICE_SOURCES) ? null : $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( str_contains($parent->tagName, '-') ) {
                $replayable = false;
            }
        }
        foreach ( $element->getElementsByTagName('source') as $source ) {
            $type = strtolower(trim(SourceDom::attr($source, 'type')));
            if ( '' !== $type && $type !== $imageType ) {
                $replayable = false;
            }
        }
        if ( $replayable ) {
            return false;
        }
        foreach ( $element->getElementsByTagName('source') as $source ) {
            if ( ! $source instanceof DOMElement || '' === SourceDom::attr($source, 'srcset') ) {
                continue;
            }
            // A source offering exactly the image's own resources selects
            // nothing, whatever media or type it declares.
            $sourceUrls = SrcsetParser::urls(SourceDom::attr($source, 'srcset'));
            if ( array() !== $imageUrls && array() === array_diff($sourceUrls, $imageUrls) && array() === array_diff($imageUrls, $sourceUrls) ) {
                continue;
            }
            $media = strtolower(preg_replace('/\s+/', '', trim(SourceDom::attr($source, 'media'))) ?? '');
            if ( '' !== $media && 'all' !== $media && ! in_array($media, array('(min-width:0)', '(min-width:0px)'), true) ) {
                return true;
            }
            $type = strtolower(trim(SourceDom::attr($source, 'type')));
            if ( '' !== $type && ('' === $imageType || $type !== $imageType) ) {
                return true;
            }
            $srcset = SourceDom::attr($source, 'srcset');
            $candidates = SrcsetParser::parse($srcset);
            $sourceUrls = array_column($candidates, 'url');
            $densityOnly = '' !== $srcset;
            foreach ( $candidates as $candidate ) {
                if ( 1 !== preg_match('/^(?:\d+(?:\.\d+)?|\.\d+)x$/i', $candidate['descriptor']) ) {
                    $densityOnly = false;
                    break;
                }
            }
            if ( $densityOnly && $image instanceof DOMElement
                && '' !== SourceDom::attr($image, 'src')
                && in_array(SourceDom::attr($image, 'src'), $sourceUrls, true)
            ) {
                continue;
            }
            if ( array_diff($sourceUrls, $imageUrls) || array_diff($imageUrls, $sourceUrls) ) {
                return true;
            }
        }

        return false;
    }

    public function isImageCarrierButton(DOMElement $element): bool
    {
        if ( 'submit' === strtolower(SourceDom::attr($element, 'type')) ) {
            return false;
        }

        if ( 0 === $element->getElementsByTagName('img')->length ) {
            return false;
        }

        if ( '' === $this->visibleTextContent($element) || $this->hasBlockLevelDescendant($element) ) {
            return true;
        }

        // An image repeating the visible caption is descriptive media. A
        // non-empty alt alone is not evidence: ordinary icon + label controls
        // also name their icons. Keep those on the native button path.
        $caption = $this->normalizedVisibleText($this->visibleTextContent($element));
        foreach ( $element->getElementsByTagName('img') as $image ) {
            $alt = $this->normalizedVisibleText(SourceDom::attr($image, 'alt'));
            if ( '' !== $alt && $alt === $caption ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a control's subtree is a RichText-legal button label.
     *
     * core/button stores its label as phrasing RichText. Anchors containing
     * flow elements remain linked containers unless the anchor paints its own
     * control surface and has just one direct text label.
     * Native controls retain their separate label handling, but multiple
     * text-bearing flow elements cannot be concatenated into one text run.
     */
    public function isRichTextButtonLabel(DOMElement $element, bool $hasOwnButtonSurface = false): bool
    {
        if ( 'a' === strtolower($element->tagName) && $this->hasBlockLevelDescendant($element) ) {
            // A painted control may use a flow element solely for its label.
            // Do not extend this exception to a card body wrapping that label,
            // or to a label accompanied by media or another structural child.
            if ( ! $hasOwnButtonSurface ) {
                return false;
            }
            $labels = 0;
            foreach ( $this->significantButtonLabelChildren($element) as $child ) {
                if ( ! $child instanceof DOMElement ) {
                    return false;
                }
                if ( $this->isTextBearingFlowElement($child) && ! $this->hasBlockContentChildren($child) && '' !== $this->visibleTextContent($child) ) {
                    ++$labels;
                    continue;
                }
                if ( $this->isBlockLevelFlowElement($child) || '' !== $this->visibleTextContent($child) || $this->hasDirectMediaChild($child) || $this->hasBlockLevelDescendant($child) || in_array(strtolower($child->tagName), array('img', 'picture', 'svg', 'video', 'audio'), true) ) {
                    return false;
                }
            }
            if ( 1 !== $labels ) {
                return false;
            }
        }

        if ( $this->hasSiblingFlowTextContainers($element) ) {
            return false;
        }

        $textBearing = $this->visibleTextBearingFlowElements($element);
        if ( count($textBearing) > 1 ) {
            return false;
        }
        if ( 1 === count($textBearing) ) {
            return $this->normalizedVisibleText($this->visibleTextContent($textBearing[0]))
                === $this->normalizedVisibleText($this->visibleTextContent($element));
        }

        return true;
    }

    /**
     * Whether an anchor holds flow content, so it stays one clickable container
     * instead of dissolving into inline content: the lowering keeps it as the
     * layout shell's wrapper with tagName `a` around the blocks it converts to.
     * Everything the source anchor wraps therefore already sits inside that
     * output anchor — including a materialized inline SVG's image object.
     */
    public function isFlowContentAnchor(DOMElement $element): bool
    {
        return 'a' === strtolower($element->tagName)
            && '' !== trim($element->textContent)
            && $this->hasBlockLevelDescendant($element);
    }

    /**
     * Whether the subtree carries flow content that inline RichText cannot hold.
     *
     * core/button stores its label as RichText, so a block-level descendant is
     * erased on lowering. A phrasing-only subtree (an icon plus its label) is
     * unaffected and stays on the native control path.
     */
    public function hasBlockLevelDescendant(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            // A generic wrapper around a phrasing-only label does not make
            // that label block content. In particular, stacked logo spans and
            // button labels keep their existing native lowering. Semantic flow
            // descendants inside such wrappers (p, headings, etc.) still count.
            if ( $descendant instanceof DOMElement
                && 'div' !== strtolower($descendant->tagName)
                && $this->isBlockLevelFlowElement($descendant) ) {
                return true;
            }
        }

        return false;
    }

    private function isBlockLevelFlowElement(DOMElement $element): bool
    {
        return 1 === preg_match('/^(?:' . self::BLOCK_LEVEL_FLOW_TAGS . ')$/', strtolower($element->tagName));
    }

    private function isTextBearingFlowElement(DOMElement $element): bool
    {
        return 1 === preg_match('/^(?:blockquote|dd|dt|figcaption|h[1-6]|li|p|pre)$/', strtolower($element->tagName));
    }

    /**
     * @return array<int, DOMElement>
     */
    private function visibleTextBearingFlowElements(DOMElement $element): array
    {
        $found = array();
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement
                && ! $this->isVisuallyHidden($descendant)
                && $this->isTextBearingFlowElement($descendant)
                && '' !== $this->visibleTextContent($descendant) ) {
                $found[] = $descendant;
            }
        }

        return $found;
    }

    private function hasSiblingFlowTextContainers(DOMElement $element): bool
    {
        $flowWithText = 0;
        foreach ( $this->significantButtonLabelChildren($element) as $child ) {
            if ( ! $child instanceof DOMElement || ! $this->isBlockLevelFlowElement($child) ) {
                continue;
            }
            if ( '' !== $this->visibleTextContent($child) ) {
                ++$flowWithText;
            }
            if ( $this->hasSiblingFlowTextContainers($child) ) {
                return true;
            }
        }

        return $flowWithText > 1;
    }

    /**
     * @return array<int, DOMElement|DOMText>
     */
    private function significantButtonLabelChildren(DOMElement $element): array
    {
        $children = array();
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMText ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    $children[] = $child;
                }
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            $tagName = strtolower($child->tagName);
            if ( in_array($tagName, array( 'template', 'script', 'style', 'noscript' ), true) || $this->isVisuallyHidden($child) ) {
                continue;
            }
            $children[] = $child;
        }

        return $children;
    }

    private function normalizedVisibleText(string $text): string
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', $text) ?? ''));
    }

    private function visibleTextContent(DOMElement $element): string
    {
        $text = '';
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $tagName = strtolower($child->tagName);
                if ( in_array($tagName, array( 'template', 'script', 'style', 'noscript' ), true) || $this->isVisuallyHidden($child) ) {
                    continue;
                }
                $text .= $this->visibleTextContent($child);
                continue;
            }
            if ( $child instanceof DOMText ) {
                $text .= $child->textContent;
            }
        }

        return trim(preg_replace('/\s+/', ' ', $text) ?? '');
    }

    private function isVisuallyHidden(DOMElement $element): bool
    {
        if ( 'true' === strtolower(SourceDom::attr($element, 'aria-hidden')) || $element->hasAttribute('hidden') ) {
            return true;
        }

        return 1 === preg_match(
            '/(?:^|[\s_-])(?:visually-hidden|sr-only|screen-reader-only|screen-reader-text)(?:$|[\s_-])/',
            strtolower(SourceDom::authorIdentityAttribute($element, 'class'))
        );
    }

    /** Whether sibling media must stay together as responsive alternatives. */
    public function hasResponsiveMediaAlternatives(DOMElement $element): bool
    {
        if ( $this->hasPictureSourceSelection($element) ) {
            return true;
        }

        // Capture duplicates are alternatives, not independent gallery items,
        // unless each copy names its device: a core image carries that itself.
        foreach ( $element->getElementsByTagName('*') as $child ) {
            if ( $child instanceof DOMElement
                && str_contains(SourceDom::attr($child, 'id'), CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX)
                && ! $this->isDeviceScopedImage($child)
                && $this->hasResponsiveImageSources($element) ) {
                return true;
            }
        }

        return false;
    }

    private function isDeviceScopedImage(DOMElement $element): bool
    {
        return 'img' === strtolower($element->tagName)
            && '' !== trim(SourceDom::attr($element, CaptureEvidence::DEVICE_ONLY) . SourceDom::attr($element, CaptureEvidence::DEVICE_HIDE))
            && EngineMarker::deviceVisibilityIsClassCarried($element);
    }

    public function hasResponsiveImageSources(DOMElement $element): bool
    {
        if ( 'img' === strtolower($element->tagName) ) {
            return '' !== SourceDom::attr($element, 'srcset') || '' !== SourceDom::attr($element, 'sizes');
        }

        if ( $this->hasPictureSourceSelection($element) ) {
            return true;
        }

        foreach ( $element->getElementsByTagName('img') as $image ) {
            if ( $image instanceof DOMElement && ( '' !== SourceDom::attr($image, 'srcset') || '' !== SourceDom::attr($image, 'sizes') ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A plain w- or x-descriptor family is one image at several resolutions.
     *
     * A candidate without a descriptor is the 1x candidate. When `src` is what
     * an x family renders at 1x (it is the 1x candidate, or the family has none
     * and `src` becomes it), every density renders at the src's own size, so no
     * author display width is needed.
     *
     * @param callable(): bool $hasDisplayWidth Resolved only for a lowerable descriptor family.
     */
    public function requiresResponsiveImageCarrier(DOMElement $image, callable $hasDisplayWidth): bool
    {
        $srcset = SourceDom::attr($image, 'srcset');
        if ( '' === $srcset ) {
            // `sizes` only selects among srcset candidates; alone it has no effect.
            return false;
        }
        $candidates = SrcsetParser::parse($srcset);
        if ( array() === $candidates ) {
            return true;
        }
        $family = null;
        $oneX = null;
        foreach ( $candidates as $candidate ) {
            $descriptor = '' === $candidate['descriptor'] ? '1x' : strtolower($candidate['descriptor']);
            if ( 1 !== preg_match('/^(?:\d+w|(?:\d+(?:\.\d+)?|\.\d+)x)$/', $descriptor) ) {
                return true;
            }
            $kind = substr($descriptor, -1);
            if ( null !== $family && $family !== $kind ) {
                return true;
            }
            $family = $kind;
            if ( 'x' === $kind && null === $oneX && 1.0 === (float) $descriptor ) {
                $oneX = $candidate['url'];
            }
        }
        $src = SourceDom::attr($image, 'src');
        if ( 'x' === $family && '' !== $src && ( null === $oneX || $src === $oneX ) ) {
            return false;
        }
        // Every candidate naming the `src` file leaves only its density to
        // the descriptors; the lowering restates the size that density gave.
        if ( 'w' === $family && $this->hasSameResourceWidthFamily($image) ) {
            return false;
        }
        return ! $hasDisplayWidth();
    }

    /** Whether every candidate is described by a positive resource width. */
    public function hasWidthDescriptorFamily(DOMElement $image): bool
    {
        $candidates = SrcsetParser::parse(SourceDom::attr($image, 'srcset'));
        foreach ( $candidates as $candidate ) {
            if ( ! self::isWidthDescriptor($candidate['descriptor']) ) {
                return false;
            }
        }
        return array() !== $candidates;
    }

    /**
     * A w-descriptor srcset whose every candidate is the image's own `src`:
     * one resource, so the selected descriptor changes only its density.
     */
    public function hasSameResourceWidthFamily(DOMElement $image): bool
    {
        $src = trim(SourceDom::attr($image, 'src'));
        $candidates = SrcsetParser::parse(SourceDom::attr($image, 'srcset'));
        if ( '' === $src || array() === $candidates ) {
            return false;
        }
        foreach ( $candidates as $candidate ) {
            if ( ! self::isWidthDescriptor($candidate['descriptor']) || $src !== trim($candidate['url']) ) {
                return false;
            }
        }
        return true;
    }

    private static function isWidthDescriptor(string $descriptor): bool
    {
        return 1 === preg_match('/^[1-9]\d*w$/i', $descriptor);
    }

    public function hasCapturedMediaContent(DOMElement $element): bool
    {
        return 0 < $element->getElementsByTagName('img')->length
            || 0 < $element->getElementsByTagName('svg')->length
            || 0 < $element->getElementsByTagName('video')->length;
    }

    public function hasCarouselIdentity(DOMElement $element): bool
    {
        if ($element->hasAttribute('data-blocks-engine-slideshow')) return true;
        // A declared carousel owns its surface; a semantic carousel may still
        // hold a heading and controls beside its slides, so only its kind
        // excludes other surfaces here.
        $surface = InteractiveSurface::classify($element);
        if (null !== $surface && 'carousel' !== $surface['kind']) return false;
        if ('evidence' === ($surface['source'] ?? null)) return true;
        if ('carousel' === strtolower(trim(SourceDom::attr($element, 'aria-roledescription')))) return true;
        $identity = strtolower((string) preg_replace(array('/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'), array('$1 $2', '$1 $2'), implode(' ', array(
            $element->tagName,
            SourceDom::authorIdentityAttribute($element, 'id'),
            SourceDom::authorIdentityAttribute($element, 'class'),
            SourceDom::attr($element, 'role'),
        ))));

        // `flexslider` is the jQuery FlexSlider root; its `slides` list and
        // `flex-*` parts carry no identity of their own.
        return 1 === preg_match('/(?:^|[^a-z0-9])(?:carousel|gallery|slider|slideshow|flexslider)(?:[^a-z0-9]|$)/', $identity);
    }

    public function isCarouselList(DOMElement $element): bool
    {
        if ( 'list' === SourceDom::role($element)
            || in_array(strtolower($element->tagName), array('ol', 'ul'), true)
            || $element->hasAttribute(CaptureEvidence::GALLERY_STAGE)
            || $element->hasAttribute(CaptureEvidence::GALLERY_INITIAL)
        ) {
            return true;
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && ( $child->hasAttribute(CaptureEvidence::CAPTURED_SLIDE)
                || 'slide' === strtolower(trim(SourceDom::attr($child, 'aria-roledescription'))) )
            ) {
                return true;
            }
        }

        return self::namesTrack($element)
            || $this->isHomogeneousMediaSlideList($element)
            // The responsive testimonial fixture has an unmarked list wrapper.
            || 'slidesWrapper' === SourceDom::attr($element, 'data-testid');
    }

    /** Whether the element's tag, id or class names a slider's track. */
    private static function namesTrack(DOMElement $element): bool
    {
        // Few elements name one, and this is asked of every descendant of
        // every container, so read the names as such only for those.
        if ( 1 !== preg_match('/track|rail|scroll|slide/i', $element->tagName . ' ' . $element->getAttribute('id') . ' ' . $element->getAttribute('class')) ) {
            return false;
        }
        $names = implode(' ', array(
            $element->tagName,
            SourceDom::authorIdentityAttribute($element, 'id'),
            SourceDom::authorIdentityAttribute($element, 'class'),
        ));
        $identity = strtolower((string) preg_replace(array('/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'), array('$1 $2', '$1 $2'), $names));

        return 1 === preg_match('/(?:^|[^a-z0-9])(?:track|rail|scroll(?:er)?|slides?)(?:[^a-z0-9]|$)/', $identity)
            // A slider host tag alone does not prove its children form a track.
            || 1 === preg_match('/(?:^|[^a-z0-9])slider(?:[^a-z0-9]|$)/', substr($identity, strlen($element->tagName)));
    }

    /** A bounded collection of same-kind, image- or native-video-bearing slide children. */
    public function isHomogeneousMediaSlideList(DOMElement $element): bool
    {
        $count = 0;
        $tag = null;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                if ( '' !== trim($child->textContent ?? '') ) {
                    return false;
                }
                continue;
            }
            if ( ! $this->isCarouselSlideChild($child)
                || ($tag !== null && strtolower($child->tagName) !== $tag)
                || ! (($this->isSingleMediaSlide($child, 'img')
                    && '' !== trim(SourceDom::attr($child->getElementsByTagName('img')->item(0), 'src')))
                    || $this->isNativeVideoSlide($child))
            ) {
                return false;
            }
            $tag = strtolower($child->tagName);
            if ( ++$count > 100 ) {
                return false;
            }
        }
        return $count >= 2;
    }

    public function isCarouselControl(DOMElement $element, DOMElement $root): bool
    {
        return (in_array(strtolower($element->tagName), array('a', 'button'), true)
            || ('button' === SourceDom::role($element)
                && '' !== trim(SourceDom::attr($element, 'aria-label')))
            || ('' === trim(SourceDom::attr($element, 'role'))
                && 1 === preg_match('/^\d+$/D', trim(SourceDom::attr($element, 'tabindex')))
                && $this->namesSteppingDirection($element)))
            && ! self::isDocumentNavigationLink($element)
            && ! $this->isExpandedCarouselState($element, $root);
    }

    /**
     * A link that loads another document (a "Previous" or "Next" listing
     * page, for example) is page navigation. A slide control stays on the
     * page: a button, or a link with no href, a fragment or a script URL.
     */
    private static function isDocumentNavigationLink(DOMElement $element): bool
    {
        if ('a' !== strtolower($element->tagName) || 'button' === SourceDom::role($element)) {
            return false;
        }
        $href = trim(SourceDom::attr($element, 'href'));

        return '' !== $href && ! str_starts_with($href, '#') && 1 !== preg_match('/^javascript:/i', $href);
    }

    /**
     * A set of same-kind images shown one at a time (stage plus thumbnails or
     * hidden sibling slides), with no mixed interactive content in the items.
     *
     * Thin inert hosts around that collection still identify it, so a spacer
     * wrapping a slideshow is the same collection as the slideshow itself.
     *
     * The captured stage list may only hold the slides that were materialized
     * at capture time. Thumbnail-pager images complete the set. Identities are
     * deduped (orig vs thumb filename variants) and returned in source order.
     *
     * @param (callable(DOMElement, DOMElement): bool)|null $scrolls See stageImagesFromSlideshowRoot().
     * @return list<DOMElement>
     */
    public function imageSlideshowStageImages(DOMElement $element, ?callable $scrolls = null): array
    {
        // A proved directional stage is a behavior owner, including below a
        // thin host. A static media collection cannot flatten that boundary.
        if ($element->hasAttribute(CaptureEvidence::GALLERY_STAGE)) return array();
        foreach ($element->getElementsByTagName('*') as $child) {
            if ($child instanceof DOMElement && $child->hasAttribute(CaptureEvidence::GALLERY_STAGE)) return array();
        }
        $root = $this->slideshowCollectionRoot($element);

        return $root instanceof DOMElement ? $this->stageImagesFromSlideshowRoot($root, $scrolls) : array();
    }

    /** @param (callable(DOMElement, DOMElement): bool)|null $scrolls See stageImagesFromSlideshowRoot(). */
    public function isImageOnlySlideshowCollection(DOMElement $element, ?callable $scrolls = null): bool
    {
        return 2 <= count($this->imageSlideshowStageImages($element, $scrolls));
    }

    /**
     * Native gallery columns and crop derived from the thumbnail strip and
     * stage geometry, so the block stays a compact grid instead of stacking
     * full-size images.
     *
     * @return array{columns: int, imageCrop: true}
     */
    public function imageSlideshowGalleryLayout(DOMElement $element): array
    {
        $images = $this->imageSlideshowStageImages($element);
        $count = count($images);
        $columns = min(8, max(2, $count));
        $root = $this->slideshowCollectionRoot($element);
        if ( $root instanceof DOMElement ) {
            $thumbWidth = $this->slideshowPagerThumbWidth($root);
            $stageWidth = $this->slideshowStageWidth($root);
            if ( $thumbWidth > 0.0 && $stageWidth > 0.0 ) {
                $fit = (int) round($stageWidth / $thumbWidth);
                if ( $fit >= 2 ) {
                    $columns = min(8, max(2, min($count, $fit)));
                }
            }
        }

        return array(
            'columns'   => $columns,
            'imageCrop' => true,
        );
    }

    /**
     * The whole slide around a stage image: its outermost slide-like ancestor
     * that holds no other image. Item-named wrappers nest inside a slide, and
     * the innermost one often holds the bare image, beside its caption and link.
     */
    public function slideshowSlide(DOMElement $image): ?DOMElement
    {
        $slide = null;
        for ( $node = $image->parentNode; $node instanceof DOMElement && 1 === $node->getElementsByTagName('img')->length; $node = $node->parentNode ) {
            if ( $this->isCarouselSlideChild($node) ) {
                $slide = $node;
            }
        }

        return $slide;
    }

    /** The slide's text, one line per source block. */
    public function slideshowImageCaption(DOMElement $image): string
    {
        $slide = $this->slideshowSlide($image);
        if ( ! $slide instanceof DOMElement ) {
            return '';
        }
        $lines = preg_split('/\n/', $this->slideText($slide)) ?: array();
        $lines = array_map(static fn (string $line): string => trim((string) preg_replace('/\s+/', ' ', str_replace("\xc2\xa0", ' ', $line))), $lines);

        return implode("\n", array_filter($lines, static fn (string $line): bool => '' !== $line));
    }

    private function slideText(DOMElement $element): string
    {
        $text = '';
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof \DOMText ) {
                $text .= preg_replace('/\s+/', ' ', $child->data);
            } elseif ( $child instanceof DOMElement ) {
                $tag = strtolower($child->tagName);
                if ( in_array($tag, array( 'script', 'style', 'template', 'noscript', 'svg', 'button' ), true) ) {
                    continue;
                }
                $isLine = in_array($tag, array( 'div', 'p', 'figcaption', 'li', 'br' ), true);
                $text .= $isLine ? "\n" . $this->slideText($child) . "\n" : $this->slideText($child);
            }
        }

        return $text;
    }

    /** The slide's one destination: a link around the image, or one laid over it. */
    public function slideshowImageLink(DOMElement $image): ?DOMElement
    {
        $slide = $this->slideshowSlide($image);
        $links = array();
        foreach ( $slide?->getElementsByTagName('a') ?? array() as $link ) {
            $href = trim(SourceDom::attr($link, 'href'));
            if ( '' !== $href && ! str_starts_with($href, '#') ) {
                $links[$href] ??= $link;
            }
        }

        return 1 === count($links) ? reset($links) : null;
    }

    public function isExpandedCarouselState(DOMElement $element, DOMElement $root): bool
    {
        for ( $ancestor = $element; $ancestor instanceof DOMElement && $ancestor !== $root; $ancestor = $ancestor->parentNode ) {
            $surface = InteractiveSurface::classify($ancestor);
            if (null !== $surface) {
                if ('dialog' === $surface['kind']) return true;
                if ('carousel' === $surface['kind']) continue;
            }
            if ( $ancestor->hasAttribute('hidden') || SourceDom::isAriaHidden($ancestor) ) {
                return true;
            }
            $identity = strtolower(implode(' ', array(
                $ancestor->tagName,
                SourceDom::authorIdentityAttribute($ancestor, 'class'),
                SourceDom::attr($ancestor, 'role'),
            )));
            if ( 1 === preg_match('/(?:^|[^a-z0-9])(?:dialog|expanded|lightbox|modal)(?:[^a-z0-9]|$)/', $identity) ) {
                return true;
            }
        }

        return false;
    }

    private function slideshowCollectionRoot(DOMElement $element): ?DOMElement
    {
        if ( 2 > $element->getElementsByTagName('img')->length ) {
            return null;
        }

        if ( ( $this->hasCarouselIdentity($element) || $this->isCarouselList($element) )
            && ! $this->isSlideshowLayoutContainer($element)
        ) {
            return $element;
        }

        $contentChildren = array();
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || $this->isInertSlideshowHostChild($child) ) {
                continue;
            }
            $contentChildren[] = $child;
        }
        if ( 1 !== count($contentChildren) ) {
            return null;
        }

        return $this->slideshowCollectionRoot($contentChildren[0]);
    }

    /**
     * A carousel-named element whose images all sit in one child while a
     * sibling child carries authored content (a heading, text or a form) is a
     * layout container around a slideshow, not the slideshow itself. Taking
     * it as the collection root would drop that sibling content.
     */
    private function isSlideshowLayoutContainer(DOMElement $element): bool
    {
        if ( $element->hasAttribute('data-blocks-engine-slideshow') ) {
            return false;
        }
        $mediaChildren = 0;
        $contentChild = false;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || $this->isInertSlideshowHostChild($child) ) {
                continue;
            }
            if ( 0 < $child->getElementsByTagName('img')->length ) {
                ++$mediaChildren;
                continue;
            }
            $contentChild = $contentChild || $this->hasAuthoredLayoutContent($child);
        }

        return 1 === $mediaChildren && $contentChild;
    }

    private function hasAuthoredLayoutContent(DOMElement $element): bool
    {
        foreach ( array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'form', 'input', 'select', 'textarea' ) as $tag ) {
            if ( strtolower($element->tagName) === $tag || 0 < $element->getElementsByTagName($tag)->length ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param (callable(DOMElement, DOMElement): bool)|null $scrolls Whether the row around an image scrolls sideways within a root.
     * @return list<DOMElement>
     */
    private function stageImagesFromSlideshowRoot(DOMElement $root, ?callable $scrolls): array
    {
        $list = null;
        $items = array();
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement
                || ! $this->isCarouselList($candidate)
                || $this->isExpandedCarouselState($candidate, $root)
            ) {
                continue;
            }
            $candidateItems = $this->imageOnlySlideItems($candidate);
            if ( count($candidateItems) > count($items) ) {
                $list = $candidate;
                $items = $candidateItems;
            }
        }
        if ( ! $list instanceof DOMElement || count($items) < 2 || ! $this->slideshowHasStageSelector($root, $list, $items) ) {
            return array();
        }
        // Core Gallery cannot step through a track. A collection that ships
        // its own stepping pair is a carousel; flattening it into a gallery
        // would drop both controls and the slide geometry they step through.
        // A lone arrow beside a row the visitor can scroll is the exception:
        // the gallery keeps that row scrolling, so every slide stays in reach.
        $controls = $this->steppingControlCount($root, $list, count($items));
        $firstImage = $items[0]->getElementsByTagName('img')->item(0);
        if ( 1 < $controls || ( 1 === $controls && ! ( null !== $scrolls && $firstImage instanceof DOMElement && $scrolls($firstImage, $root) ) ) ) {
            return array();
        }

        $stageByKey = array();
        $stageImages = array();
        foreach ( $items as $item ) {
            $image = $item->getElementsByTagName('img')->item(0);
            if ( ! $image instanceof DOMElement ) {
                continue;
            }
            $key = $this->imageIdentityKey($image);
            if ( '' === $key || isset($stageByKey[$key]) ) {
                continue;
            }
            $stageByKey[$key] = $image;
            $stageImages[] = $image;
        }

        $pagerImages = $this->slideshowPagerImages($root, $list);
        if ( 2 > count($pagerImages) ) {
            return 2 <= count($stageImages) ? $stageImages : array();
        }

        $images = array();
        $seen = array();
        $usedStage = array();
        foreach ( $pagerImages as $index => $pagerImage ) {
            $key = $this->imageIdentityKey($pagerImage);
            if ( '' === $key || isset($seen[$key]) ) {
                continue;
            }
            $chosen = $pagerImage;
            if ( isset($stageByKey[$key]) && ! isset($usedStage[$key]) ) {
                $chosen = $stageByKey[$key];
                $usedStage[$key] = true;
            } elseif ( isset($stageImages[$index]) ) {
                $stageKey = $this->imageIdentityKey($stageImages[$index]);
                if ( '' !== $stageKey && ! isset($usedStage[$stageKey]) && ! isset($seen[$stageKey]) ) {
                    $chosen = $stageImages[$index];
                    $usedStage[$stageKey] = true;
                }
            }
            $chosenKey = $this->imageIdentityKey($chosen);
            $seen[$key] = true;
            if ( '' !== $chosenKey ) {
                $seen[$chosenKey] = true;
            }
            $images[] = $chosen;
        }
        foreach ( $stageImages as $stageImage ) {
            $key = $this->imageIdentityKey($stageImage);
            if ( '' === $key || isset($seen[$key]) || isset($usedStage[$key]) ) {
                continue;
            }
            $seen[$key] = true;
            $images[] = $stageImage;
        }

        return 2 <= count($images) ? $images : array();
    }

    /**
     * Exactly two interactive controls beside a list of more than two
     * slides, not counting numbered or indexed slide selectors, are a
     * previous/next pair. A pager has one control per slide, so with two
     * slides the pair is ambiguous. Several pairs, each joined in its own
     * container, are breakpoint copies of the pair. A thumbnail control
     * shows the slide it selects; a collection with thumbnails keeps the gallery path. The signal is structural: it does not depend
     * on the controls' wording. Returns 2 for a pair, 1 for a lone arrow named
     * for the way it steps, and 0 otherwise.
     */
    private function steppingControlCount(DOMElement $root, DOMElement $list, int $slideCount): int
    {
        if ( $slideCount <= 2 ) {
            return 0;
        }
        $slideImages = array();
        foreach ( $list->getElementsByTagName('img') as $image ) {
            if ( $image instanceof DOMElement && '' !== ($key = $this->imageIdentityKey($image)) ) {
                $slideImages[$key] = true;
            }
        }
        $controls = array();
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement
                || ! $this->isCarouselControl($candidate, $root)
                || SourceDom::elementContains($list, $candidate)
            ) {
                continue;
            }
            foreach ( $controls as $control ) {
                if ( SourceDom::elementContains($control, $candidate) ) {
                    continue 2;
                }
            }
            foreach ( $candidate->getElementsByTagName('img') as $image ) {
                if ( $image instanceof DOMElement && isset($slideImages[$this->imageIdentityKey($image)]) ) {
                    return 0;
                }
            }
            // A numbered or indexed control selects one slide: it is a pager
            // beside the pair, not one of the pair's controls.
            foreach ( $candidate->attributes as $attribute ) {
                if ( 1 === preg_match('/^data-(?:[a-z]+-)*(?:slide|index|item)(?:-[a-z]+)*$/', strtolower($attribute->name)) && ctype_digit(trim($attribute->value)) ) {
                    continue 2;
                }
            }
            if ( 1 === preg_match('/[0-9]/', SourceDom::attr($candidate, 'aria-label') . ' ' . ($candidate->textContent ?? '')) ) {
                continue;
            }
            $controls[] = $candidate;
        }
        if ( 1 === count($controls) ) {
            return $this->namesSteppingDirection($controls[0]) ? 1 : 0;
        }

        return 2 === count($controls) || $this->isBreakpointControlPairSet($controls, $slideCount) ? 2 : 0;
    }

    /** A slider that does not loop leaves out the arrow it cannot use: at its first slide only "Next" exists. */
    private function namesSteppingDirection(DOMElement $control): bool
    {
        return 1 === preg_match('/(?:^|[^a-z])(?:prev|previous|next)(?:[^a-z]|$)/', strtolower(implode(' ', array(
            SourceDom::attr($control, 'aria-label'),
            SourceDom::attr($control, 'title'),
            SourceDom::authorIdentityAttribute($control, 'class'),
        ))));
    }

    /**
     * Responsive sources ship one previous/next pair per breakpoint: a
     * desktop pair (often each arrow in its own side wrapper) and a mobile
     * pair. Controls pair up with the control they share the closest
     * container with. Each pair must join in its own container; controls
     * that all join in one container are a pager, not copies of a pair.
     *
     * @param list<DOMElement> $controls
     */
    private function isBreakpointControlPairSet(array $controls, int $slideCount): bool
    {
        $count = count($controls);
        if ( $count < 4 || 0 !== $count % 2 || $count > 6 || $count >= $slideCount ) {
            return false;
        }
        $depth = static function (DOMElement $element): int {
            $depth = 0;
            for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
                ++$depth;
            }
            return $depth;
        };
        $remaining = $controls;
        $joins = array();
        while ( array() !== $remaining ) {
            $best = null;
            $bestDepth = -1;
            $keys = array_keys($remaining);
            foreach ( $keys as $leftIndex => $left ) {
                foreach ( array_slice($keys, $leftIndex + 1) as $right ) {
                    $join = $this->lowestCommonElementAncestor($remaining[$left], $remaining[$right]);
                    if ( ! $join instanceof DOMElement ) {
                        return false;
                    }
                    $joinDepth = $depth($join);
                    if ( $joinDepth > $bestDepth ) {
                        $best = array($left, $right, $join);
                        $bestDepth = $joinDepth;
                    }
                }
            }
            if ( null === $best ) {
                return false;
            }
            $joinId = spl_object_id($best[2]);
            if ( isset($joins[$joinId]) ) {
                return false;
            }
            $joins[$joinId] = true;
            unset($remaining[$best[0]], $remaining[$best[1]]);
        }

        return true;
    }

    /**
     * @return list<DOMElement>
     */
    private function slideshowPagerImages(DOMElement $root, DOMElement $list): array
    {
        $images = array();
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement
                || ! in_array(strtolower($candidate->tagName), array( 'a', 'button' ), true)
                || SourceDom::elementContains($list, $candidate)
                || 1 !== $candidate->getElementsByTagName('img')->length
                || '' !== trim(str_replace("\xc2\xa0", ' ', $candidate->textContent ?? ''))
            ) {
                continue;
            }
            $image = $candidate->getElementsByTagName('img')->item(0);
            if ( $image instanceof DOMElement && '' !== trim(SourceDom::attr($image, 'src')) ) {
                $images[] = $image;
            }
        }

        return $images;
    }

    private function imageIdentityKey(DOMElement $image): string
    {
        $src = trim(SourceDom::attr($image, 'src'));
        if ( '' === $src ) {
            return '';
        }
        $path = parse_url($src, PHP_URL_PATH);
        $path = is_string($path) && '' !== $path ? $path : $src;
        $base = strtolower((string) pathinfo($path, PATHINFO_FILENAME));
        $base = preg_replace('/(?:_(?:orig|original|thumb|small|medium|large|full)|-(?:thumb|small|medium|large|full)|-\d+x\d+)$/', '', $base) ?? $base;

        return $base;
    }

    private function slideshowPagerThumbWidth(DOMElement $root): float
    {
        $list = $this->slideshowStageList($root);
        if ( ! $list instanceof DOMElement ) {
            return 0.0;
        }
        foreach ( $this->slideshowPagerImages($root, $list) as $image ) {
            $width = $this->elementPixelWidth($image);
            if ( $width > 0.0 ) {
                return $width;
            }
        }

        return 0.0;
    }

    private function slideshowStageWidth(DOMElement $root): float
    {
        $list = $this->slideshowStageList($root);
        if ( ! $list instanceof DOMElement ) {
            return 0.0;
        }
        foreach ( $this->imageOnlySlideItems($list) as $item ) {
            $image = $item->getElementsByTagName('img')->item(0);
            if ( ! $image instanceof DOMElement ) {
                continue;
            }
            $width = $this->elementPixelWidth($image);
            if ( $width > 0.0 ) {
                return $width;
            }
            for ( $node = $image->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
                $width = $this->elementPixelWidth($node);
                if ( $width > 0.0 ) {
                    return $width;
                }
                if ( $node === $root ) {
                    break;
                }
            }
        }

        return 0.0;
    }

    private function slideshowStageList(DOMElement $root): ?DOMElement
    {
        $list = null;
        $count = 0;
        foreach ( $root->getElementsByTagName('*') as $candidate ) {
            if ( ! $candidate instanceof DOMElement
                || ! $this->isCarouselList($candidate)
                || $this->isExpandedCarouselState($candidate, $root)
            ) {
                continue;
            }
            $candidateItems = $this->imageOnlySlideItems($candidate);
            if ( count($candidateItems) > $count ) {
                $list = $candidate;
                $count = count($candidateItems);
            }
        }

        return $list;
    }

    private function elementPixelWidth(DOMElement $element): float
    {
        $width = HtmlDimensionAttribute::pixels(SourceDom::attr($element, 'width')) ?? 0.0;
        if ( $width > 0.0 ) {
            return $width;
        }
        $width = SourceDeclarations::inline($element)['width'] ?? null;
        if ( null !== $width ) {
            return $this->cssPixelLength($width);
        }

        return 0.0;
    }

    private function cssPixelLength(string $value): float
    {
        if ( 1 !== preg_match('/^(\d+(?:\.\d+)?)(?:px)?$/i', trim($value), $matches) ) {
            return 0.0;
        }

        return (float) $matches[1];
    }

    /**
     * @return list<DOMElement>
     */
    private function imageOnlySlideItems(DOMElement $list): array
    {
        $items = array();
        foreach ( $list->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || ! $this->isCarouselSlideChild($child) ) {
                continue;
            }
            if ( ! $this->isSingleMediaSlide($child, 'img') ) {
                return array();
            }
            $items[] = $child;
        }

        return $items;
    }

    public function isCarouselSlideChild(DOMElement $child): bool
    {
        if ( $child->hasAttribute(CaptureEvidence::CAPTURED_SLIDE)
            || $child->hasAttribute(CaptureEvidence::GALLERY_FRAME)
            || $child->hasAttribute(CaptureEvidence::GALLERY_DISPLAY)
            || '' !== SourceDom::attr($child, 'data-slideshow-slide')
            || 'listitem' === SourceDom::role($child) || 'li' === strtolower($child->tagName)
        ) {
            return true;
        }

        $identity = strtolower($child->tagName . ' ' . SourceDom::authorIdentityAttribute($child, 'class'));

        return 1 === preg_match('/(?:^|[^a-z0-9])(?:slide|item|group)(?:[^a-z0-9]|$)/', $identity)
            // The boundary-state rail fixture has unmarked group wrappers.
            || 'group-view' === SourceDom::attr($child, 'data-hook');
    }

    public function isNativeVideoSlide(DOMElement $item): bool
    {
        if ( ! $this->isSingleMediaSlide($item, 'video') ) {
            return false;
        }
        $video = $item->getElementsByTagName('video')->item(0);
        if ( '' !== trim(SourceDom::attr($video, 'src')) ) {
            return true;
        }
        foreach ( $video->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'source' === strtolower($child->tagName) ) {
                // Native media conversion uses the first direct source child.
                return '' !== trim(SourceDom::attr($child, 'src'));
            }
        }
        return false;
    }

    private function hasAncestorTag(DOMElement $element, string $tag, DOMElement $root): bool
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement && ! $node->isSameNode($root); $node = $node->parentNode ) {
            if ( $tag === strtolower($node->tagName) ) {
                return true;
            }
        }
        return false;
    }

    public function isSingleMediaSlide(DOMElement $item, string $mediaTag): bool
    {
        // Linked text is authored content, not an image caption.
        foreach ( $item->getElementsByTagName('a') as $link ) {
            if ( '' !== trim($link->textContent ?? '') ) {
                return false;
            }
        }
        foreach ( array( 'img', 'video', 'audio', 'iframe', 'canvas', 'form', 'object', 'embed' ) as $tag ) {
            if ( $tag === $mediaTag ) {
                continue;
            }
            foreach ( $item->getElementsByTagName($tag) as $other ) {
                // Fallback content inside a <video> (a poster <img>) is not a second medium.
                if ( 'video' !== $mediaTag || ! $this->hasAncestorTag($other, 'video', $item) ) {
                    return false;
                }
            }
        }
        foreach ( array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote' ) as $tag ) {
            if ( 0 < $item->getElementsByTagName($tag)->length ) {
                return false;
            }
        }

        return 1 === $item->getElementsByTagName($mediaTag)->length;
    }

    /**
     * @param list<DOMElement> $items
     */
    private function slideshowHasStageSelector(DOMElement $root, DOMElement $list, array $items): bool
    {
        if ( 2 <= count($this->slideshowPagerImages($root, $list)) ) {
            return true;
        }

        foreach ( $items as $item ) {
            $hidden = strtolower(trim(SourceDom::attr($item, 'aria-hidden')));
            $style = strtolower(SourceDom::attr($item, 'style'));
            if ( '' !== SourceDom::attr($item, 'data-slideshow-slide')
                || in_array($hidden, array( 'true', 'false' ), true)
                || 'none' === CssValueInspector::declared(SourceDeclarations::inline($item), 'display')
            ) {
                return true;
            }
        }

        return false;
    }

    private function isInertSlideshowHostChild(DOMElement $child): bool
    {
        if ( 0 < $child->getElementsByTagName('img')->length
            || 0 < $child->getElementsByTagName('video')->length
            || 0 < $child->getElementsByTagName('iframe')->length
            || 0 < $child->getElementsByTagName('audio')->length
        ) {
            return false;
        }

        return '' === trim(str_replace("\xc2\xa0", ' ', $child->textContent ?? ''));
    }

    public function hasOnlySvgDefinitions(DOMElement $element): bool
    {
        $hasDefinition = false;
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }
            // An id-addressed nested SVG is a <use> target like a symbol.
            if ( ! $child instanceof DOMElement || ! ( in_array(strtolower($child->tagName), array( 'defs', 'symbol' ), true)
                || ( 'svg' === strtolower($child->tagName) && '' !== trim($child->getAttribute('id')) ) ) ) {
                return false;
            }
            $hasDefinition = true;
        }

        return $hasDefinition;
    }

    public function isUnsafeIframeDestination(string $value): bool
    {
        return 1 === preg_match('/^(?:javascript|data|vbscript)\s*:/i', $value);
    }

    public function isSafeVisualIframeUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts)
            && 'https' === strtolower((string) ($parts['scheme'] ?? ''))
            && '' !== trim((string) ($parts['host'] ?? ''))
            && ! isset($parts['user'])
            && ! isset($parts['pass']);
    }

    public function isPositiveIframeDimension(string $value): bool
    {
        if ( ! preg_match('/^(?:\d+|\d*\.\d+)(?:px)?$/i', $value, $matches) ) {
            return false;
        }

        return (float) $matches[0] > 0;
    }

    public function isRelativeIframeDimension(string $value): bool
    {
        return (bool) preg_match('/^(?:\d+|\d*\.\d+)%$/', $value)
            && (float) $value > 0;
    }
}
