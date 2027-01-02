<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificityProjection;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\SourceTargetProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\HtmlDimensionAttribute;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\SvgDocument;
use DOMElement;
use DOMText;

/** Source glyph geometry and painted row separators on native dynamic social items. */
final class SocialSourceStyleProjector
{
    /** Marks a native social link that paints its source SVG over core's glyph. */
    public const ARTWORK_CLASS = 'blocks-engine-social-source-artwork';

    /** Marks a native social link whose padding comes from the source, not from core's default. */
    public const SOURCE_BOX_CLASS = 'blocks-engine-social-source-box';

    /**
     * Transient attribute: the colour the source gives the artwork itself, or
     * `inherit` when the row's icon colour carries it. Never serialized.
     */
    public const ARTWORK_PAINT = 'artworkPaint';

    /** Transient attribute: the pixel size of an icon drawn at its image file's size. Never serialized. */
    public const IMAGE_SIZE = 'imageSize';

    /** Transient attribute: that file's SVG markup or raster data URI, when the glyph's mask can paint its drawing. Never serialized. */
    public const IMAGE_ARTWORK = 'imageArtwork';

    /** Transient attribute: the `image-set()` of a raster drawing with one file per screen density. Never serialized. */
    public const IMAGE_ARTWORK_SET = 'imageArtworkSet';

    /** Transient attribute: the icon colour a raster drawing already has. Never serialized. */
    public const IMAGE_ARTWORK_COLOR = 'imageArtworkColor';

    /** Transient attribute: whether the source link shows its label beside the icon. Never serialized. */
    public const VISIBLE_LABEL = 'visibleLabel';

    /** Marks a native social list whose icons keep their image files' sizes until a preset is chosen. */
    public const IMAGE_SIZE_CLASS = 'blocks-engine-social-source-image-size';

    /** The classes core gives a social list whose icon size preset is chosen. */
    public const SIZE_PRESETS = '.has-small-icon-size,.has-normal-icon-size,.has-large-icon-size,.has-huge-icon-size';

    private const MARKER_PREFIX = 'blocks-engine-social-source-item-';
    /** Stands for the link's class until its rules are known. */
    private const UNNAMED_MARKER = self::MARKER_PREFIX . '000000000000';

    private const ARTWORK_SHAPES = array('svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'title', 'desc');
    private const ARTWORK_ATTRIBUTES = array('viewbox', 'x', 'y', 'width', 'height', 'd', 'cx', 'cy', 'r', 'rx', 'ry', 'x1', 'y1', 'x2', 'y2', 'points', 'transform', 'fill-rule', 'clip-rule');
    /** Outline geometry the mask needs to draw a stroke at its source weight. */
    private const STROKE_GEOMETRY = array('stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset');

    public function __construct(
        private readonly StyleResolver $styles,
        private readonly SourceStyleResolutionState $sourceStyles
    ) {}

    /**
     * The link's class is named by the rules written for it. They can follow a
     * shared footer to every page, so links drawn alike share one class, and
     * another page's icon at the same position does not take this one's.
     *
     * @param array<string,mixed> $attrs @return array<string,mixed>
     */
    public function project(array $attrs, DOMElement $anchor, AuthorStyleAnalysis $author, SourceTargetProjectionState $targets, bool $fontOnly = false): array
    {
        $recorded = new SourceTargetProjectionState();
        $attrs = $this->projectUnnamed($attrs, $anchor, $author, $recorded, $fontOnly);
        // Specificity shims are named per document and do not change a rule's effect.
        $rules = preg_replace('/' . EngineMarker::specificityPatternBody() . '/', 'shim', implode("\n", $recorded->rules()));
        $marker = self::MARKER_PREFIX . substr(hash('sha256', (string) $rules), 0, 12);
        $targets->recordRenamed($recorded, self::UNNAMED_MARKER, $marker);
        if (isset($attrs['className'])) $attrs['className'] = str_replace(self::UNNAMED_MARKER, $marker, (string) $attrs['className']);
        return $attrs;
    }

    /** @param array<string,mixed> $attrs @return array<string,mixed> */
    private function projectUnnamed(array $attrs, DOMElement $anchor, AuthorStyleAnalysis $author, SourceTargetProjectionState $targets, bool $fontOnly): array
    {
        $marker = self::UNNAMED_MARKER;
        $artworkPaint = (string) ($attrs[self::ARTWORK_PAINT] ?? '');
        $imageSize = (float) ($attrs[self::IMAGE_SIZE] ?? 0);
        $imageArtwork = (string) ($attrs[self::IMAGE_ARTWORK] ?? '');
        $imageArtworkSet = (string) ($attrs[self::IMAGE_ARTWORK_SET] ?? '');
        $imageArtworkColor = (string) ($attrs[self::IMAGE_ARTWORK_COLOR] ?? '');
        $labelled = !empty($attrs[self::VISIBLE_LABEL]);
        unset($attrs[self::ARTWORK_PAINT], $attrs[self::IMAGE_SIZE], $attrs[self::IMAGE_ARTWORK], $attrs[self::IMAGE_ARTWORK_SET], $attrs[self::IMAGE_ARTWORK_COLOR], $attrs[self::VISIBLE_LABEL]);
        $attrs = $this->projectBox($attrs, $anchor, $marker, $labelled, $author, $targets);
        $originalAttrs = $attrs;
        $artwork = str_contains((string) ($attrs['className'] ?? ''), self::ARTWORK_CLASS);
        $ownsSeparator = !$fontOnly || $artwork;
        // A label takes the link's text size, so the icon beside it needs its own.
        $fontOnly = !$ownsSeparator && !$labelled;
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $marker);
        // A clipped or hidden accessible label is not the glyph: its 1px box
        // would shrink the native icon to nothing.
        $glyph = null;
        $hidden = $this->styles->hiddenState();
        foreach ($anchor->childNodes as $child) {
            if (!$child instanceof DOMElement || !in_array(strtolower($child->tagName), array('span', 'svg', 'img'), true)) continue;
            if ($labelled && 'span' === strtolower($child->tagName) && '' !== trim($child->textContent)) continue;
            if ($hidden->isVisuallyClippedBox($child) || $hidden->isVisuallyHiddenAtRest($child)) continue;
            $glyph = $child;
            break;
        }
        // A clipped accessible label can precede the artwork. Find the host
        // of captured generated content, not simply the first span. This also
        // covers icon-font <i> elements without guessing from vendor classes.
        $fontGlyph = false;
        (new CssStylesheetTransformer())->visitStyleRules($author->combinedCss(), function (string $prelude, string $body) use ($anchor, &$glyph, &$fontGlyph): void {
            if ($fontGlyph) return;
            $content = SourceDeclarations::verbatim($body)['content'] ?? '';
            if (in_array(strtolower(trim($content)), array('', 'none', 'normal', 'initial', 'unset', '""', "''"), true)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                if (!preg_match('/::?before$/', $selector)) continue;
                $subject = preg_replace('/::?before$/', '', $selector) ?? '';
                foreach ($anchor->getElementsByTagName('*') as $candidate) {
                    if (!in_array(strtolower($candidate->tagName), array('i', 'span'), true)) continue;
                    if (!$this->sourceStyles->matches($candidate, $subject)) continue;
                    $glyph = $candidate;
                    $fontGlyph = true;
                    return;
                }
            }
        });
        // Literal private-use characters are icon-font artwork too. Keep the
        // native provider SVG (the source font may not be installed), but move
        // the glyph's painted box onto its native anchor.
        if (!$fontGlyph) {
            foreach ($anchor->getElementsByTagName('*') as $candidate) {
                if (1 !== preg_match('/^[\s\x{E000}-\x{F8FF}]+$/u', $candidate->textContent) || '' === trim($candidate->textContent)) continue;
                $properties = array_fill_keys(array('font-size', 'color', 'background-color', 'background', 'width', 'height', 'border-radius', 'display', 'justify-content', 'align-items'), true);
                $target = ':root .' . $marker . '>a';
                $source = SourceDom::elementSelector($candidate);
                $targets->record($source, $target, 'padding:0');
                $targets->record($source, $target . '>svg', 'width:1em;height:1em');
                (new CssStylesheetTransformer())->visitStyleRules($author->combinedCss(), function (string $prelude, string $body, array $conditions) use ($candidate, $properties, $target, $source, $targets): void {
                    $declarations = array_intersect_key(SourceDeclarations::verbatim($body), $properties);
                    if (array() === $declarations) return;
                    foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                        if ($this->sourceStyles->matches($candidate, $selector)) {
                            $targets->record($source, $target, $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($declarations), $conditions);
                        }
                    }
                });
                $inline = array_intersect_key(SourceDeclarations::verbatim($candidate->getAttribute('style')), $properties);
                if (array() !== $inline) $targets->record($source, $target, $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($inline));
                return $attrs;
            }
        }
        // The link's text colour never painted an image icon. The native glyph
        // would take it, and its hover, in place of the block's icon colour.
        $imageIcon = !$fontGlyph && $glyph instanceof DOMElement && 'img' === strtolower($glyph->tagName)
            && array() !== $this->styles->conditionalStyle()->authorDeclaredValuesAtAnyViewport($anchor, array('color'));
        if ($imageIcon) $targets->record(SourceDom::elementSelector($glyph), ':root .' . $marker . '>a', 'color:inherit!important');
        if (0.0 < $imageSize) $this->projectSize(SourceDom::elementSelector($anchor), $marker, $imageSize, $imageSize, $targets);
        $svgArtwork = str_starts_with($imageArtwork, 'data:') ? null : SvgDocument::parse($imageArtwork)?->documentElement;
        if (null !== $svgArtwork) $this->projectArtwork($svgArtwork, SourceDom::elementSelector($anchor), $marker, $targets, false, 'currentColor');
        elseif ('' !== $imageArtwork) {
            $this->projectMask($imageArtwork, 'contain', SourceDom::elementSelector($anchor), $marker, $targets, 'currentColor', $imageArtworkSet);
            $this->projectOwnColors($imageArtworkSet ?: 'url("' . $imageArtwork . '")', $imageArtworkColor, SourceDom::elementSelector($anchor), $marker, $targets);
        }
        if ($fontOnly && !$fontGlyph) return $imageIcon || 0.0 < $imageSize || '' !== $imageArtwork ? $attrs : $originalAttrs;
        if ($glyph instanceof DOMElement) {
            if ($fontGlyph) {
                $attrs['className'] .= ' blocks-engine-social-source-glyph';
                $targets->record(SourceDom::elementSelector($glyph), ':root .' . $marker . '>a>svg', 'display:none');
                $defaults = array('font-size' => 'inherit', 'font-family' => 'inherit', 'font-style' => 'inherit', 'font-weight' => 'inherit', 'line-height' => 'inherit', 'color' => 'inherit', 'display' => 'inline', 'width' => 'auto', 'height' => 'auto', 'vertical-align' => 'baseline');
                $declarations = array();
                foreach ($defaults as $property => $default) $declarations[$property] = 'var(--blocks-engine-social-glyph-' . $property . ',' . $default . ')';
                $targets->record(SourceDom::elementSelector($glyph), ':root :where(.' . $marker . '>a)::before', $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($declarations));
            }
            $nativeGlyph = $fontGlyph ? '>a::before' : '>a>svg';
            $properties = array_fill_keys(array('font-size', 'font-family', 'font-style', 'font-weight', 'line-height', 'vertical-align', 'width', 'height', 'display', 'color', 'content', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left'), true);
            // Width and height attributes are presentational hints: they size
            // the artwork above Core's 1em glyph but below every author rule,
            // so record them first at Core's own weight.
            $hinted = array();
            foreach (array('width', 'height') as $dimension) {
                // Painted artwork sizes itself below any chosen preset (projectArtwork).
                $pixels = ($fontGlyph || $artwork) ? null : HtmlDimensionAttribute::pixels($glyph->getAttribute($dimension));
                if (null !== $pixels && 0 < $pixels) $hinted[$dimension] = $pixels . 'px';
            }
            // Core resets the anchor's svg to the anchor's color (four classes
            // and a type). Every authored glyph rule receives the same scope
            // above that reset; its own specificity, condition and order stay
            // authoritative among them. Size hints stay below authored rules.
            $scope = str_repeat(':not(.' . $author->classSpecificityShim() . ')', 4);
            if (array() !== $hinted) $targets->record(SourceDom::elementSelector($glyph), ':root :where(.' . $marker . $nativeGlyph . '):not(.' . $author->classSpecificityShim() . '):not(' . $author->specificityShim() . ')', $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($hinted));
            // Painted artwork takes its colour from the block's icon colour
            // setting, so a colour the source set on the glyph itself is not copied.
            $glyphOwnsColor = false;
            (new CssStylesheetTransformer())->visitStyleRules($author->combinedCss(), function (string $prelude, string $body, array $conditions) use ($glyph, $marker, $nativeGlyph, $fontGlyph, $properties, $author, $targets, $scope, $artwork, &$glyphOwnsColor): void {
                $declarations = array_intersect_key(SourceDeclarations::verbatim($body), $properties);
                if ($artwork && isset($declarations['color'])) {
                    $matches = false;
                    foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                        $matches = $matches || $this->sourceStyles->matches($glyph, $selector);
                    }
                    $glyphOwnsColor = $glyphOwnsColor || $matches;
                    unset($declarations['color']);
                }
                if (array() === $declarations) return;
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                    $subject = $fontGlyph ? preg_replace('/::?before$/', '', $selector) ?? $selector : $selector;
                    if (!$this->sourceStyles->matches($glyph, $subject)) continue;
                    $parsed = CssSelectorMatcher::parse($subject);
                    if (!$parsed['supported']) continue;
                    $ownPseudo = $fontGlyph && $subject !== $selector;
                    $projected = $declarations;
                    if ($fontGlyph && !$ownPseudo) {
                        $projected = array();
                        foreach ($declarations as $property => $value) $projected['--blocks-engine-social-glyph-' . $property] = $value;
                    }
                    // Pseudo-elements cannot occur inside :where(). Their
                    // own type weight is already the source's before weight.
                    $target = ':root :where(.' . $marker . ($ownPseudo ? '>a' : ($fontGlyph ? '>a' : $nativeGlyph)) . ')' . $scope . CssSpecificityProjection::shims($parsed, $author->specificityShim(), $author->classSpecificityShim(), $author->idSpecificityShim()) . ($ownPseudo ? '::before' : '');
                    $targets->record(SourceDom::elementSelector($glyph), $target, $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($projected), $conditions);
                }
            });
            $inline = array_intersect_key(SourceDeclarations::verbatim($glyph->getAttribute('style')), $properties);
            if ($artwork && isset($inline['color'])) {
                $glyphOwnsColor = true;
                unset($inline['color']);
            }
            if (array() !== $inline) $targets->record(SourceDom::elementSelector($glyph), ':root .' . $marker . $nativeGlyph . $scope, $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($inline));
            if ($artwork && 'svg' === strtolower($glyph->tagName)) $this->projectArtwork($glyph, SourceDom::elementSelector($glyph), $marker, $targets, $glyphOwnsColor || 'inherit' === $artworkPaint, in_array($artworkPaint, array('', 'inherit'), true) ? 'currentColor' : $artworkPaint);
        }
        if (!$ownsSeparator) return $attrs;
        $separator = '';
        for ($node = $anchor->nextSibling; $node instanceof DOMText; $node = $node->nextSibling) $separator .= $node->textContent;
        if ('' !== $separator && '' === trim(str_replace("\u{00a0}", ' ', $separator))) {
            $separator = preg_replace('/[\t\r\n ]+/', ' ', $separator) ?? $separator;
            $content = str_replace("\u{00a0}", '\\a0 ', $separator);
            $targets->record(SourceDom::elementSelector($anchor), ':root .' . $marker . '::after', 'content:"' . $content . '";white-space:normal');
        }
        return $attrs;
    }

    /**
     * A styled source link has a known padding: none, unless a rule sets one.
     * The marker class drops core's default (EngineSupportCss::socialLinkCss).
     * Author rules reach the front-end link through its own classes. The editor
     * renders a button without them, so its padding, and the text size and gap of
     * a link with a visible label, are recorded here.
     *
     * @param array<string,mixed> $attrs
     * @return array<string,mixed>
     */
    private function projectBox(array $attrs, DOMElement $anchor, string $marker, bool $labelled, AuthorStyleAnalysis $author, SourceTargetProjectionState $targets): array
    {
        if (!self::hasSourceStyles($anchor, $author)) return $attrs;
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SOURCE_BOX_CLASS);
        $isProjected = static fn (string $property): bool => str_starts_with(strtolower($property), 'padding')
            || ($labelled && in_array(strtolower($property), array('font', 'font-size', 'gap', 'column-gap'), true));
        $declared = array_keys($this->styles->conditionalStyle()->authorDeclaredValuesAtAnyViewport($anchor, null));
        // The link's own gap already separates its icon from its label.
        $ownsGap = $labelled && array() !== array_intersect(array_map('strtolower', $declared), array('gap', 'column-gap'));
        if ($ownsGap) {
            $attrs['className'] = SourceDom::mergeClassNames($attrs['className'], $marker);
            $targets->record(SourceDom::elementSelector($anchor), ':root .' . $marker . ' .wp-block-social-link-label' . str_repeat(':not(.' . $author->classSpecificityShim() . ')', 4), 'margin-inline:0');
        }
        if (array() === array_filter($declared, $isProjected)) return $attrs;

        $attrs['className'] = SourceDom::mergeClassNames($attrs['className'], $marker);
        $source = SourceDom::elementSelector($anchor);
        $target = ':root button:where(.' . $marker . '):not(.' . $author->classSpecificityShim() . ')';
        (new CssStylesheetTransformer())->visitStyleRules($author->combinedCss(), function (string $prelude, string $body, array $conditions) use ($anchor, $marker, $source, $target, $author, $targets, $isProjected): void {
            $box = array_filter(SourceDeclarations::verbatim($body), $isProjected, ARRAY_FILTER_USE_KEY);
            if (array() === $box) return;
            $unlayered = array_values(array_filter($conditions, static fn (string $condition): bool => 1 !== preg_match('/^\s*@layer\b/i', $condition)));
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                if (!$this->sourceStyles->matches($anchor, $selector)) continue;
                // The unlayered reset would beat a layered author rule. Step
                // aside for it, above the reset and below every unlayered rule.
                if ($unlayered !== array_values($conditions)) $targets->record($source, ':root button:where(.' . $marker . '):not(' . $author->specificityShim() . ')', $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString(array_fill_keys(array_keys($box), 'revert-layer')), $unlayered);
                $weight = CssSpecificityProjection::shims(CssSelectorMatcher::parse($selector), $author->specificityShim(), $author->classSpecificityShim(), $author->idSpecificityShim());
                $targets->record($source, $target . $weight, $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($box), $conditions);
            }
        });
        $inline = array_filter(SourceDeclarations::verbatim($anchor->getAttribute('style')), $isProjected, ARRAY_FILTER_USE_KEY);
        if (array() !== $inline) $targets->record($source, $target . str_repeat(':not(#' . $author->idSpecificityShim() . ')', 4), $this->styles->stylesheetRuleAnalyzer()->cssDeclarationString($inline));
        return $attrs;
    }

    /** Markup without a stylesheet or style attribute is no evidence of how the link was drawn. */
    private static function hasSourceStyles(DOMElement $anchor, AuthorStyleAnalysis $author): bool
    {
        if ('' !== trim($author->combinedCss())) return true;
        for ($element = $anchor; $element instanceof DOMElement; $element = $element->parentNode) {
            if ('' !== trim($element->getAttribute('style'))) return true;
        }
        return false;
    }

    /** Filled or stroked shapes with one paint: the block's icon colour can then own it. */
    public static function isSingleColourArtwork(DOMElement $svg): bool
    {
        $paints = array();
        $nodes = array($svg);
        foreach ($svg->getElementsByTagName('*') as $child) $nodes[] = $child;
        foreach ($nodes as $node) {
            if (!in_array(strtolower($node->tagName), self::ARTWORK_SHAPES, true)) return false;
            foreach (array('fill', 'stroke') as $property) {
                $paint = self::artworkPaint($node, $property);
                if (str_starts_with($paint, 'url(')) return false;
                if (!in_array($paint, array('', 'currentcolor', 'none', 'inherit'), true)) $paints[$paint] = true;
            }
        }
        return 1 >= count($paints);
    }

    /** The element's own fill or stroke; a style declaration wins over the attribute. */
    private static function artworkPaint(DOMElement $node, string $property): string
    {
        $declaration = CssRuleAnalyzer::declarations($node->getAttribute('style'), array($property))[0] ?? null;
        if (null !== $declaration) return CssValueInspector::comparable($declaration['value']);
        return strtolower(trim($node->getAttribute($property)));
    }

    private function projectArtwork(DOMElement $svg, string $source, string $marker, SourceTargetProjectionState $targets, bool $glyphOwnsColor, string $paint): void
    {
        $this->projectMask('data:image/svg+xml,' . rawurlencode($this->artworkMarkup($svg, true)), '100% 100%', $source, $marker, $targets, $paint);
        // The source glyph's own colour hid any link colour and its hover, so
        // neither may now show through in place of the block's icon colour.
        if ($glyphOwnsColor) $targets->record($source, ':root .' . $marker . '>a', 'color:inherit!important');
        // HTML dimension rules: width="40px" means 40 CSS pixels.
        $width = HtmlDimensionAttribute::pixels($svg->getAttribute('width'));
        $height = HtmlDimensionAttribute::pixels($svg->getAttribute('height'));
        if (null === $width || null === $height || $width <= 0 || $height <= 0) return;
        $this->projectSize($source, $marker, $width, $height, $targets);
    }

    /** Paint the native glyph's box through the source drawing, in place of core's. */
    private function projectMask(string $dataUri, string $fit, string $source, string $marker, SourceTargetProjectionState $targets, string $paint, string $imageSet = ''): void
    {
        // The class sits on the li on the frontend and on the button in the editor.
        $glyph = ':root :is(.' . $marker . '>a,button.' . $marker . ')>svg';
        $mask = 'url("' . $dataUri . '") center/' . $fit . ' no-repeat';
        $targets->record($source, $glyph, 'background-color:' . $paint . ';-webkit-mask:' . $mask . ';mask:' . $mask . ('' === $imageSet ? '' : ';mask-image:' . $imageSet));
        $targets->record($source, $glyph . '>*', 'display:none');
    }

    /**
     * Draw the file itself while the icon keeps the source's colour: a file is
     * rarely one exact colour throughout. The mask paints any other colour.
     */
    private function projectOwnColors(string $image, string $color, string $source, string $marker, SourceTargetProjectionState $targets): void
    {
        if (1 !== preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $color, $channels)) return;
        // Core writes the block's colour on the li: as chosen on the frontend, as the browser spells it in the editor.
        // The li is named, so the rule is not taken to read the style of every block (PresetCascade).
        $chosen = ':where(.wp-social-link):is([style*="color:' . $color . '" i],[style*="color: rgb(' . implode(', ', array_map('hexdec', array_slice($channels, 1))) . ')"])';
        $glyph = ':root :is(.' . $marker . $chosen . '>a,' . $chosen . '>button.' . $marker . ')>svg';
        $targets->record($source, $glyph, 'background:' . $image . ' center/contain no-repeat;-webkit-mask:none;mask:none');
    }

    /** Size the native glyph as the source drew it, until the owner chooses a preset. */
    private function projectSize(string $source, string $marker, float $width, float $height, SourceTargetProjectionState $targets): void
    {
        $targets->record($source, ':root .wp-block-social-links:not(' . self::SIZE_PRESETS . ') :is(.' . $marker . '>a,button.' . $marker . ')>svg', 'width:' . $this->pixelValue($width) . ';height:' . $this->pixelValue($height));
    }

    private function pixelValue(float $pixels): string
    {
        return rtrim(rtrim(number_format($pixels, 3, '.', ''), '0'), '.') . 'px';
    }

    /** Allowlisted geometry only; source event handlers and evidence stay behind. */
    private function artworkMarkup(DOMElement $node, bool $root = false): string
    {
        $tag = strtolower($node->tagName);
        $attributes = $root ? ' xmlns="http://www.w3.org/2000/svg"' : '';
        foreach ($node->attributes as $attribute) {
            $name = strtolower($attribute->name);
            if ($root && in_array($name, array('width', 'height', 'x', 'y', 'transform'), true)) continue;
            if (!in_array($name, self::ARTWORK_ATTRIBUTES, true)) continue;
            $attributes .= ' ' . ('viewbox' === $name ? 'viewBox' : $name) . '="' . htmlspecialchars($attribute->value, ENT_QUOTES | ENT_XML1, 'UTF-8') . '"';
        }
        // The mask reads only opacity, but "none" must stay none and a shape's
        // own fill or outline must survive a fill="none" (or stroked) root.
        foreach (array('fill', 'stroke') as $property) {
            $paint = self::artworkPaint($node, $property);
            if (!in_array($paint, array('', 'inherit'), true)) $attributes .= ' ' . $property . '="' . ('none' === $paint ? 'none' : '#000') . '"';
        }
        // An outline's weight, caps and joins decide the area it paints.
        foreach (self::STROKE_GEOMETRY as $property) {
            $declaration = CssRuleAnalyzer::declarations($node->getAttribute('style'), array($property))[0] ?? null;
            $value = trim(null !== $declaration ? (string) $declaration['value'] : $node->getAttribute($property));
            if ('' !== $value && 1 === preg_match('/^[-+0-9.,%\s a-z]+$/i', $value)) $attributes .= ' ' . $property . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8') . '"';
        }
        $inner = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && !in_array(strtolower($child->tagName), array('title', 'desc'), true)) $inner .= $this->artworkMarkup($child);
        }
        return '<' . $tag . $attributes . '>' . $inner . '</' . $tag . '>';
    }
}
