<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Contract\RichTextInlineTags;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgMaterializer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use DOMDocument;
use DOMElement;
use DOMNode;

/** Materializes source inline markup into content accepted by block RichText. */
final class RichTextMaterializer implements RichTextMaterialization
{
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly SvgMaterializer $svgMaterializer,
        private readonly HtmlTransformerSession $session,
        private readonly RichTextInlinePolicy $inlinePolicy
    ) {
    }

    public function requiresHtmlFallback(string $content): bool
    {
        return (bool) preg_match('/<(?:svg|canvas|img|picture|video|audio|iframe|object|embed|input|button|select|textarea|form)\b/i', $content);
    }

    public function hasStructuralHtml(string $content): bool
    {
        return (bool) preg_match('/<(?:address|article|aside|blockquote|details|div|dl|figure|h[1-6]|hr|main|menu|nav|ol|p|pre|section|table|ul)\b/i', $content);
    }

    /**
     * Neutral wrappers around phrasing content do not make a heading a layout
     * container. Use inline carriers so their attributes and rich text survive;
     * media and semantic flow content must still take structural lowering.
     */
    public function headingPhrasingContent(string $content): string
    {
        if ( ! preg_match('/<div\b/i', $content) || ! preg_match_all('/<([a-z][a-z0-9:-]*)\b/i', $content, $matches) ) {
            return $content;
        }
        foreach ( $matches[1] as $tag ) {
            $tag = strtolower($tag);
            if ( 'div' !== $tag && ! RichTextInlineTags::isAllowed($tag) ) {
                return $content;
            }
        }

        return preg_replace('/<(\/?)div\b/i', '<$1span', $content) ?? $content;
    }

    /**
     * Inline elements whose resolved source styling is carried onto the
     * RichText markup. Unknown and custom elements (`<bdt>`, `<x-note>`) are
     * included: they are later normalized onto a RichText-safe carrier, so
     * their class-driven styling must travel with them.
     */
    private static function isMaterializedInline(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array( 'span', 'font', 'em', 'i', 'strong', 'b', 'mark', 'small', 'sub', 'sup' ), true)
            || RichTextInlineTags::isUnknownHtmlElement($element);
    }

    /**
     * Format tags RichText keeps by name only, stripping their class and
     * style, with the user-agent styling a bare tag carries.
     */
    public const FORMAT_TAG_DEFAULTS = array(
        'strong' => array( 'font-weight' => 'bolder' ),
        'b' => array( 'font-weight' => 'bolder' ),
        'em' => array( 'font-style' => 'italic' ),
        'i' => array( 'font-style' => 'italic' ),
        'small' => array( 'font-size' => 'smaller' ),
        'sub' => array( 'font-size' => 'smaller', 'vertical-align' => 'sub' ),
        'sup' => array( 'font-size' => 'smaller', 'vertical-align' => 'super' ),
    );

    /**
     * What a format tag still receives once RichText strips its class and
     * style: its user-agent styling plus author rules that match the bare tag.
     *
     * Its carrier nests inside the kept tag, so these values already reach it.
     * A restated parent-relative value (`bolder`, `1.5em`) would resolve
     * against the tag instead of its parent and compound, so it is dropped;
     * absolute values restate harmlessly. A clone stands in for the source
     * inline so the source's cached matches stay untouched.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    public function withoutKeptFormatTagDeclarations(DOMElement $element, array $declarations): array
    {
        $parent = $element->parentNode;
        if ( ! isset(self::FORMAT_TAG_DEFAULTS[strtolower($element->tagName)]) ) {
            return $declarations;
        }
        $bare = $element->cloneNode(true);
        if ( ! $parent instanceof DOMNode || ! $bare instanceof DOMElement ) {
            return $declarations;
        }
        $bare->removeAttribute('class');
        $bare->removeAttribute('style');
        $parent->replaceChild($bare, $element);
        try {
            $kept = array_merge(self::FORMAT_TAG_DEFAULTS[strtolower($element->tagName)], $this->inlineVisualDeclarations($bare));
        } finally {
            $parent->replaceChild($element, $bare);
        }
        foreach ( array( 'font-weight', 'font-size' ) as $property ) {
            $value = CssValueInspector::declared($declarations, $property);
            if ( '' !== $value && $value === CssValueInspector::declared($kept, $property)
                && 1 === preg_match('/^(?:bolder|lighter|smaller|larger|[\d.]+(?:em|%))$/', $value) ) {
                unset($declarations[$property]);
            }
        }

        return $declarations;
    }

    private const BREAK_RUN_TAGS = array('br', 'span', 'font', 'em', 'i', 'strong', 'b', 'mark', 'small', 'sub', 'sup');

    /**
     * RichText treats a lone or trailing break as padding. Keep an editable
     * space on each authored line, without touching mixed text or attributes.
     * @param array<int, string> $excludedTags
     */
    private function preserveBreakOnlyRun(DOMElement $root, array $excludedTags): void
    {
        $breaks = array();
        $comments = array();
        $walk = static function (DOMNode $node) use (&$walk, $root, $excludedTags, &$breaks, &$comments): bool {
            foreach ( $node->childNodes as $child ) {
                if ( $child instanceof DOMElement ) {
                    if ( $node === $root && in_array($child->tagName, $excludedTags, true) ) continue;
                    if ( ! in_array($child->tagName, self::BREAK_RUN_TAGS, true) ) return false;
                    if ( 'br' === $child->tagName ) $breaks[] = $child;
                    if ( ! $walk($child) ) return false;
                } elseif ( XML_COMMENT_NODE === $child->nodeType ) {
                    $comments[] = $child;
                } elseif ( XML_TEXT_NODE !== $child->nodeType || '' !== trim($child->textContent) ) {
                    return false;
                }
            }
            return true;
        };
        if ( ! $walk($root) || array() === $breaks ) return;
        foreach ( $comments as $comment ) $comment->parentNode?->removeChild($comment);
        $last = array_pop($breaks);
        foreach ( $breaks as $break ) {
            $break->parentNode?->insertBefore($root->ownerDocument->createEntityReference('nbsp'), $break);
            $break->parentNode?->replaceChild($root->ownerDocument->createElement('br'), $break);
        }
        $last->parentNode?->replaceChild($root->ownerDocument->createEntityReference('nbsp'), $last);
    }

    /** @param array<int, string> $excludedTags */
    public function content(DOMElement $element, array $excludedTags = array(), bool $includeElement = false): string
    {
        $serialized = $this->styleResolver->richTextSerializationSource($element);
        // Legacy libxml may put following text inside an HTML5 void <wbr>.
        foreach ( iterator_to_array($serialized->getElementsByTagName('wbr')) as $hint ) {
            while ( null !== $hint->firstChild ) {
                $hint->parentNode?->insertBefore($hint->firstChild, $hint);
            }
            $hint->parentNode?->removeChild($hint);
        }
        if ( (!$includeElement || in_array($serialized->tagName, self::BREAK_RUN_TAGS, true)) && $serialized->getElementsByTagName('br')->length > 0 ) {
            $this->preserveBreakOnlyRun($serialized, $includeElement ? array() : $excludedTags);
        }
        $content = $includeElement ? SourceDom::outerHtml($serialized) : (array() === $excludedTags ? $this->innerHtml($element, $serialized) : SourceDom::innerHtmlWithoutTags($serialized, $excludedTags));
        $content = $this->normalizeMarkupAttributes($content);
        if ( '' === $content || ( ! preg_match('/<(?:span|font|em|i|strong|b|mark|small|sub|sup)\b/i', $content) && ! RichTextInlineTags::containsUnknownElement($content) ) ) {
            return $content;
        }

        $document = HtmlSerialization::parseFragment('<body>' . $content . '</body>');

        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return $content;
        }

        $sourceInlines = $includeElement && self::isMaterializedInline($element) ? array($element) : array();
        foreach ( $element->getElementsByTagName('*') as $sourceInline ) {
            if ( $sourceInline instanceof DOMElement && self::isMaterializedInline($sourceInline) ) {
                for ( $parent = $sourceInline->parentNode; $parent instanceof DOMElement && $parent !== $element; $parent = $parent->parentNode ) {
                    if ( in_array(strtolower($parent->tagName), $excludedTags, true) ) {
                        continue 2;
                    }
                }
                $sourceInlines[] = $sourceInline;
            }
        }

        $targetInlines = array();
        foreach ( $body->getElementsByTagName('*') as $targetInline ) {
            if ( $targetInline instanceof DOMElement && self::isMaterializedInline($targetInline) ) {
                $targetInlines[] = $targetInline;
            }
        }

        foreach ( $targetInlines as $index => $targetInline ) {
            $sourceInline = $sourceInlines[$index] ?? null;
            if ( ! $sourceInline instanceof DOMElement ) {
                continue;
            }

            if ( '' === trim($sourceInline->textContent ?? '') && 0 === SourceDom::childElementCount($sourceInline) && ! $this->preservesInlineSpaces($sourceInline) && ! $this->inlinePolicy->retainsEmptyRichTextInline($sourceInline) ) {
                // Drop the empty wrapper, not its text: a whitespace-only span still separates words.
                $text = $targetInline->textContent;
                if ( '' === $text ) {
                    $targetInline->parentNode?->removeChild($targetInline);
                } else {
                    $targetInline->parentNode?->replaceChild($targetInline->ownerDocument->createTextNode($text), $targetInline);
                }
                continue;
            }

            $inline = $this->inlineVisualDeclarations($sourceInline);
            $inline = $this->withoutKeptFormatTagDeclarations($sourceInline, $inline);
            $marker = $this->inlinePolicy->richTextMarker($sourceInline);
            if ( '' !== $marker ) {
                $headerCarrier = array_intersect_key($inline, array( 'place-items' => true, 'box-shadow' => true ));
                if ( array() !== $headerCarrier && SourceDom::hasAncestorTag($sourceInline, array( 'header' )) ) {
                    $selector = RichTextMarkerSelector::carrierSelectorList($marker);
                    $this->session->generatedSupportStylesheetState()->registerHeaderRichText($marker, $selector . '{' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($headerCarrier) . '}');
                }
                $inline['--blocks-engine-richtext-marker'] = $marker;
            }
            // The serialized inline keeps the author's classes as selector hooks,
            // and an inline declaration out-ranks every stylesheet rule — a base
            // value projected here would freeze the breakpoint it came from onto
            // the carrier and silence the responsive class rule at every width.
            $projected = $inline;
            $inline = $this->styleResolver->conditionalStyle()->stripResponsiveClassOwnedDeclarations(
                $sourceInline,
                $inline,
                strtolower($sourceInline->tagName) === strtolower($targetInline->tagName)
            );
            $this->carryStrippedLegacyFontSize($sourceInline, $marker, $projected, $inline);
            // The resolved `size` hint is final here, where the full source
            // cascade is visible; a later pass over the detached content must
            // not re-derive it.
            if ( 'font' === strtolower($targetInline->tagName) ) {
                $targetInline->removeAttribute('size');
            }
            if ( array() === $inline ) {
                continue;
            }

            $existing = SourceDeclarations::inline($targetInline);
            $targetInline->setAttribute('style', $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString(array_merge($inline, $existing)));
        }

        // Comments are authoring metadata that Gutenberg would expose as visible RichText.
        $xpath = new \DOMXPath($document);
        foreach ( $xpath->query('//body//comment()') ?: array() as $comment ) {
            $comment->parentNode?->removeChild($comment);
        }

        return SourceDom::innerHtml($body);
    }

    /**
     * Inner markup for an element lowered to its own RichText value.
     *
     * Edge spaces are dropped as insignificant, except under a cascade that
     * preserves spaces: there they are painted, as in a `white-space: pre`
     * separator such as "  |  ".
     */
    public function innerHtml(DOMElement $element, ?DOMElement $serialized = null): string
    {
        $serialized ??= $element;
        return $this->preservesInlineSpaces($element) ? SourceDom::innerHtmlPreservingWhitespace($serialized) : SourceDom::innerHtml($serialized);
    }

    /** A space-only run is not empty when its inherited source cascade preserves spaces. */
    private function preservesInlineSpaces(DOMElement $element): bool
    {
        if ( '' === $element->textContent ) {
            return false;
        }
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $declarations = $this->styleResolver->authorViewport->reference($node, array( 'white-space', 'white-space-collapse' ));
            $collapse = '';
            foreach ( $declarations as $property => $value ) {
                $value = CssValueInspector::comparable($value);
                if ( 'white-space-collapse' === $property ) {
                    $collapse = $value;
                } else {
                    $collapse = match ($value) {
                        'pre', 'pre-wrap' => 'preserve',
                        'normal', 'nowrap' => 'collapse',
                        'pre-line' => 'preserve-breaks',
                        default => $value,
                    };
                }
            }
            if ( in_array($collapse, array( '', 'inherit', 'unset' ), true) ) {
                continue;
            }
            return 1 === preg_match('/\b(?:preserve|break-spaces)\b/', $collapse) && 'preserve-breaks' !== $collapse;
        }
        return false;
    }

    /** Normalize attributes inside RichText, without decoding its text nodes. */
    private function normalizeMarkupAttributes(string $content): string
    {
        if ( ! str_contains($content, '&amp;') ) {
            return $content;
        }

        $document = HtmlSerialization::parseFragment('<body>' . $content . '</body>');
        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return $content;
        }

        $runtime = new Runtime();
        $changed = false;
        foreach ( $body->getElementsByTagName('*') as $element ) {
            foreach ( $element->attributes as $attribute ) {
                $value = $runtime->normalizeAttributeValue($attribute->value);
                if ( $value !== $attribute->value ) {
                    $element->setAttribute($attribute->name, $value);
                    $changed = true;
                }
            }
        }

        return $changed ? SourceDom::innerHtml($body) : $content;
    }

    /** @return array<string, string> */
    public function inlineVisualDeclarations(DOMElement $element): array
    {
        $allowed = array_flip(array(
            '-webkit-background-clip',
            '-webkit-text-fill-color',
            'background',
            'background-clip',
            'background-color',
            'background-image',
            'border',
            'border-bottom',
            'border-color',
            'border-left',
            'border-radius',
            'border-right',
            'border-top',
            // Utility CSS paints a border through longhands (`.border` is
            // `border-style` + `border-width`) over a `border:0 solid` reset:
            // the shorthand alone would carry the reset and drop the box.
            'border-style',
            'border-width',
            'border-top-width',
            'border-right-width',
            'border-bottom-width',
            'border-left-width',
            'border-top-style',
            'border-right-style',
            'border-bottom-style',
            'border-left-style',
            'border-top-color',
            'border-right-color',
            'border-bottom-color',
            'border-left-color',
            'box-shadow',
            'color',
            'display',
            // Keep pending shorthands (including var() and system fonts) intact.
            // Filtering these loses all of their font resets and values; parsing
            // them here would also change their ordering against longhands.
            'font',
            'font-family',
            'font-size',
            'font-style',
            'font-weight',
            'letter-spacing',
            'line-height',
            'height',
            'max-height',
            'max-width',
            'margin',
            'margin-bottom',
            'margin-left',
            'margin-right',
            'margin-top',
            'padding',
            'padding-bottom',
            'padding-left',
            'padding-right',
            'padding-top',
            'place-items',
            'text-decoration',
            'text-transform',
            'white-space',
            'white-space-collapse',
            'width',
        ));

        $declarations = SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($element));
        if ( 'font' === strtolower($element->tagName) ) {
            $color = trim(SourceDom::attr($element, 'color'));
            $face = trim(SourceDom::attr($element, 'face'));
            $size = trim(SourceDom::attr($element, 'size'));
            if ( '' !== $color && ! isset($declarations['color']) ) {
                $declarations['color'] = $color;
            }
            if ( '' !== $face && ! isset($declarations['font-family']) ) {
                $declarations['font-family'] = $face;
            }
            $resolvedSize = $this->legacyFontSize($element);
            if ( '' !== $resolvedSize && ! isset($declarations['font-size']) ) {
                $declarations['font-size'] = $resolvedSize;
            }
        }

        if ( 'transparent' === strtolower((string) ($declarations['-webkit-text-fill-color'] ?? '')) ) {
            $declarations['color'] = 'transparent';
        }

        $declarations = array_intersect_key($declarations, $allowed);
        // Core gives [style*="border-color"] a solid border. Preserve CSS's
        // initial none when only a color was authored; prepend it so any
        // authored per-side borders still override the default.
        if ( isset($declarations['border-color']) && ! isset($declarations['border']) && ! isset($declarations['border-style']) ) {
            $declarations = array( 'border-style' => 'none' ) + $declarations;
        }
        $declarations += $this->styleResolver->inlineStyle()->consumedInlineCustomProperties($element, $declarations);
        if ( ! SourceDom::hasAncestorTag($element, array( 'header' )) ) {
            unset($declarations['place-items']);
            // An empty decorative inline is itself the painted box, not a
            // text format: its shadow must travel with its dimensions/paint.
            if ( '' !== trim($element->textContent ?? '') || 0 < SourceDom::childElementCount($element) ) {
                unset($declarations['box-shadow']);
            }
        }
        if ( in_array(strtolower($element->tagName), array( 'em', 'i' ), true) ) {
            if ( 'italic' === strtolower((string) ($declarations['font-style'] ?? '')) ) {
                unset($declarations['font-style']);
            }
            if ( 'inherit' === strtolower((string) ($declarations['font-weight'] ?? '')) ) {
                unset($declarations['font-weight']);
            }
            foreach ( array( 'margin', 'margin-bottom', 'margin-left', 'margin-right', 'margin-top', 'padding', 'padding-bottom', 'padding-left', 'padding-right', 'padding-top' ) as $property ) {
                if ( isset($declarations[$property]) && ! CssValueInspector::isNonZero($declarations[$property]) ) {
                    unset($declarations[$property]);
                }
            }
        }

        return $declarations;
    }

    /**
     * Source markup kept verbatim as RichText (an image caption, an inline
     * layout carrier) whose text-bearing elements also carry their resolved
     * text colour inline, as paragraph RichText does. A retained author class
     * that paints text would otherwise silently override the colour control
     * of the block holding it. Only colour moves: box, layout and other
     * typography stay owned by the retained classes. A colour that changes
     * with breakpoints or interaction states stays with its class rules: an
     * inline resting value would freeze it. Format tags (`<b>`, `<em>`) are
     * kept by name only, so RichText would drop a style they carried: their
     * colour moves to an inline colour mark nested inside the tag, as
     * paragraph RichText nests one. A link is the core/link format, which
     * keeps no style either: its colour stays with its class rule, as in
     * paragraph RichText. With `$ownElementColor`, the colour an author rule
     * paints on the element itself (a caption, which has no colour support of
     * its own) moves to a mark around its content the same way.
     */
    public function markupWithOwnedTextColors(DOMElement $element, bool $includeElement, bool $ownElementColor = false): string
    {
        $copy = $element->cloneNode(true);
        if ( ! $copy instanceof DOMElement ) {
            return $includeElement ? SourceDom::outerHtml($element) : SourceDom::innerHtml($element);
        }
        $sources = iterator_to_array($element->getElementsByTagName('*'));
        $targets = iterator_to_array($copy->getElementsByTagName('*'));
        if ( $includeElement ) {
            array_unshift($sources, $element);
            array_unshift($targets, $copy);
        }
        $colored = array();
        foreach ( $sources as $index => $source ) {
            $target = $targets[$index] ?? null;
            if ( ! $source instanceof DOMElement || ! $target instanceof DOMElement
                || in_array(strtolower($source->tagName), array( 'svg', 'a' ), true) || SourceDom::hasAncestorTag($source, array( 'svg' )) ) {
                continue;
            }
            $color = $this->ownedTextColor($source);
            if ( null === $color ) {
                continue;
            }
            $colored[] = $target;
            $this->colorTarget($target, $color);
        }
        if ( $ownElementColor && ! $includeElement ) {
            $color = $this->ownedTextColor($element);
            if ( null !== $color && $this->laysOutChildren($element) ) {
                // A mark around a flex or grid container's content would be
                // its only item. Each item owns the colour instead, so the
                // container still lays out the source's items.
                foreach ( iterator_to_array($copy->childNodes) as $child ) {
                    if ( $child instanceof DOMElement ) {
                        if ( ! in_array($child, $colored, true) && ! in_array(strtolower($child->tagName), array( 'svg', 'a' ), true)
                            && '' !== trim($child->textContent) && ! isset(SourceDeclarations::inline($child)['color']) ) {
                            $this->colorTarget($child, $color);
                        }
                    } elseif ( $child instanceof \DOMText && '' !== trim($child->data) ) {
                        $mark = self::colorMark($copy->ownerDocument, $color);
                        $copy->replaceChild($mark, $child);
                        $mark->appendChild($child);
                    }
                }
            } elseif ( null !== $color ) {
                self::wrapContentInColorMark($copy, $color);
            }
        }

        return $includeElement ? SourceDom::outerHtml($copy) : SourceDom::innerHtml($copy);
    }

    /**
     * Carry the colour of plain format runs into a structural clone before
     * it is detached and edited for RichText. A contextual rule or inherited
     * custom property may no longer resolve after that point. Keep the
     * format element itself so its layout and selector hooks are unchanged.
     */
    public function carryFormatRunColors(DOMElement $source, DOMElement $copy): void
    {
        $targets = iterator_to_array($copy->getElementsByTagName('*'));
        foreach ( $source->getElementsByTagName('*') as $index => $element ) {
            if ( ! isset(self::FORMAT_TAG_DEFAULTS[strtolower($element->tagName)]) || 0 !== $element->childElementCount ) {
                continue;
            }
            $target = $targets[$index] ?? null;
            if ( $target instanceof DOMElement && null !== ( $color = $this->ownedTextColor($element) ) ) {
                $this->colorTarget($target, $color);
            }
        }
    }

    /**
     * The static text colour author rules paint on an element with text, or
     * null when none does or when it is not the element's alone to freeze
     * inline: an inline source colour, a state or breakpoint variant, or a
     * CSS-wide keyword.
     */
    private function ownedTextColor(DOMElement $source): ?string
    {
        if ( '' === trim($source->textContent ?? '') || isset(SourceDeclarations::inline($source)['color'])
            || $this->styleResolver->hasStateStyleFamily($source, 'color') ) {
            return null;
        }
        $color = $this->inlineVisualDeclarations($source)['color'] ?? null;
        if ( ! is_string($color) ) {
            return null;
        }
        $color = $this->styleResolver->conditionalStyle()->stripResponsiveClassOwnedDeclarations($source, array( 'color' => $color ), true)['color'] ?? null;
        if ( ! is_string($color) || CssValueInspector::isImportant($color) || in_array(strtolower(trim($color)), array( 'inherit', 'unset', 'initial', 'revert', 'revert-layer', 'currentcolor' ), true) ) {
            return null;
        }
        if ( ! str_contains($color, 'var(') ) {
            return $color;
        }
        // An author custom property may be undefined where the run lands, or
        // redefined by a breakpoint or state: own only its static value.
        if ( $this->styleResolver->conditionalStyle()->readsConditionalCustomProperty($source, array( 'color' )) ) {
            return null;
        }
        $resolved = trim($this->styleResolver->customProperties->resolve($color, $source));

        return '' === $resolved || 1 === preg_match('/var\(\s*--(?!wp--preset--)/i', $resolved) || 1 === preg_match('/[;{}<>"]/', $resolved) ? null : $resolved;
    }

    /**
     * Gives a copied element its owned colour: a format tag, which RichText
     * keeps by name only, through a mark around its content, and any other
     * inline element through its style.
     */
    private function colorTarget(DOMElement $target, string $color): void
    {
        if ( isset(self::FORMAT_TAG_DEFAULTS[strtolower($target->tagName)]) ) {
            self::wrapContentInColorMark($target, $color);
            return;
        }
        $declarations = SourceDeclarations::inline($target);
        $declarations['color'] = $color;
        $target->setAttribute('style', $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations));
    }

    /** Whether the element lays its children out as flex or grid items. */
    private function laysOutChildren(DOMElement $element): bool
    {
        $display = CssValueInspector::declared($this->styleResolver->resolvedPresentationDeclarations($element), 'display');

        return in_array($display, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true);
    }

    private static function colorMark(DOMDocument $document, string $color): DOMElement
    {
        $mark = $document->createElement('mark');
        $mark->setAttribute('style', 'color:' . $color . ';background-color:transparent');
        $mark->setAttribute('role', 'none');

        return $mark;
    }

    /**
     * Moves an element's content into the inline colour mark paragraph
     * RichText uses for a run's own colour: transparent, so it adds no
     * highlight, and with no mark role for assistive technology.
     */
    private static function wrapContentInColorMark(DOMElement $target, string $color): void
    {
        $document = $target->ownerDocument;
        if ( ! $document instanceof DOMDocument || null === $target->firstChild ) {
            return;
        }
        $mark = self::colorMark($document, $color);
        while ( null !== $target->firstChild ) {
            $mark->appendChild($target->firstChild);
        }
        $target->appendChild($mark);
    }

    public function contentWithoutDecorativeSvg(DOMElement $element): string
    {
        return $this->stripDecorativeSvg(SourceDom::innerHtml($element));
    }

    public function contentWithMaterializedSvgImages(DOMElement $element, string $content, ?\Closure $imageMarkup = null): ?string
    {
        if ( 0 === $element->getElementsByTagName('svg')->length ) {
            return $content;
        }

        $document = HtmlSerialization::parseFragment('<body>' . $content . '</body>');
        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return null;
        }
        $targets = iterator_to_array($body->getElementsByTagName('svg'));
        $sources = iterator_to_array($element->getElementsByTagName('svg'));
        if ( count($targets) !== count($sources) ) {
            return null;
        }
        $generatedAssets = $this->session->assetMaterializationState()->checkpoint();
        foreach ( $sources as $index => $svg ) {
            if ( ! $svg instanceof DOMElement ) {
                continue;
            }
            $image = $this->svgMaterializer->inlineSvgRichTextImageMarkup($svg, false);
            if ( null === $image ) {
                $this->session->assetMaterializationState()->restore($generatedAssets);
                return null;
            }
            if ( null !== $imageMarkup && '' !== $image ) {
                $image = (string) $imageMarkup($svg, $image);
            }
            $target = $targets[$index];
            if ( '' === $image ) {
                $target->parentNode?->removeChild($target);
                continue;
            }
            $replacement = HtmlSerialization::parseFragment($image)->getElementsByTagName('img')->item(0);
            if ( ! $replacement instanceof DOMElement ) {
                $this->session->assetMaterializationState()->restore($generatedAssets);
                return null;
            }
            $target->parentNode?->replaceChild($document->importNode($replacement, true), $target);
        }

        return SourceDom::innerHtml($body);
    }

    /**
     * When every `<button>` descendant of `$element` is inline-safe, lowers
     * each into a `<mark>` carrier — RichText-legal, and recognized by the
     * engine's own editability policy — instead of the raw `<button>` tag the
     * conservative fallback gate rejects by name alone.
     *
     * The button's presentational class is not copied onto the mark: its
     * resolved visual declarations (author CSS actually matching the source
     * button, e.g. a `color` from a utility class) are baked into the mark's
     * own `style` attribute instead, the same carrier mechanism already used
     * to lower a class-bearing span/font. `role="button"` and `tabindex="0"`
     * keep the control itself labelled and keyboard-reachable; nothing wires
     * it to behavior, because `isInlineSafeButton()` already refused any
     * button that had some.
     */
    public function contentWithInlineSafeButtonsLowered(DOMElement $element, string $content): ?string
    {
        if ( '' === $content || ! preg_match('/<button\b/i', $content) || ! $this->hasOnlyInlineSafeButtons($element) ) {
            return null;
        }

        $document = HtmlSerialization::parseFragment('<body>' . $content . '</body>');

        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return null;
        }

        $sourceButtons = array();
        foreach ( $element->getElementsByTagName('button') as $sourceButton ) {
            if ( $sourceButton instanceof DOMElement ) {
                $sourceButtons[] = $sourceButton;
            }
        }

        $targetButtons = array();
        foreach ( $body->getElementsByTagName('button') as $targetButton ) {
            if ( $targetButton instanceof DOMElement ) {
                $targetButtons[] = $targetButton;
            }
        }

        foreach ( $targetButtons as $index => $targetButton ) {
            $sourceButton = $sourceButtons[$index] ?? null;
            if ( ! $sourceButton instanceof DOMElement ) {
                continue;
            }
            $this->replaceInlineSafeButtonWithMark($sourceButton, $targetButton);
        }

        return SourceDom::innerHtml($body);
    }

    private function hasOnlyInlineSafeButtons(DOMElement $element): bool
    {
        $buttons = $element->getElementsByTagName('button');
        if ( 0 === $buttons->length ) {
            return false;
        }

        foreach ( $buttons as $button ) {
            if ( ! $button instanceof DOMElement || ! FormControlClassifier::isInlineSafeButton($button) ) {
                return false;
            }
        }

        return true;
    }

    private function replaceInlineSafeButtonWithMark(DOMElement $sourceButton, DOMElement $targetButton): void
    {
        $document = $targetButton->ownerDocument;
        if ( ! $document instanceof DOMDocument ) {
            return;
        }

        $mark = $document->createElement('mark');
        if ( $this->styleResolver->hiddenState()->isVisuallyHiddenAtRest($sourceButton) ) {
            // The source paints nothing here at rest (a focus-revealed control
            // such as an `sr-only` pause button). The mark has no behavior and
            // an inline style cannot reveal it on focus, so it stays a visually
            // hidden carrier: its resolved box (the source's focused look)
            // would paint and take a line, and a tab stop would be invisible.
            // `role="none"` keeps it from reading as highlighted text, as on
            // every other mechanical carrier.
            $mark->setAttribute('style', SourceDom::VISUALLY_HIDDEN_STYLE);
            $mark->setAttribute('role', 'none');
        } else {
            $declarations = $this->inlineVisualDeclarations($sourceButton);
            if ( ! isset($declarations['background-color']) && ! isset($declarations['background']) ) {
                $declarations['background-color'] = 'transparent';
            }
            if ( ! isset($declarations['color']) ) {
                $declarations['color'] = 'inherit';
            }
            $mark->setAttribute('style', $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations));
            $mark->setAttribute('role', 'button');
            $mark->setAttribute('tabindex', '0');
        }

        while ( null !== $targetButton->firstChild ) {
            $mark->appendChild($targetButton->firstChild);
        }

        $targetButton->parentNode?->replaceChild($mark, $targetButton);
    }

    public function requiresHtmlFallbackWithoutNativeSvgImageObjects(string $content): bool
    {
        // Generic fallback rejects arbitrary images. Remove only SVG image objects
        // materialized by this transform before applying that conservative gate.
        $content = preg_replace_callback(
            '@<img\b[^>]*\s*/?>@i',
            fn (array $matches): string => $this->isGeneratedInlineSvgSource($this->imageSourceFromMarkup($matches[0])) ? '' : $matches[0],
            $content
        ) ?? $content;
        return $this->requiresHtmlFallback($content);
    }

    public function requiresHtmlFallbackForElement(DOMElement $element, string $content): bool
    {
        // Inline images are RichText `core/image` objects, with or without
        // text, so an element whose images qualify is gated on its other content.
        if ( SourceDom::carriesOnlyRichTextInlineImages($element) ) {
            $content = preg_replace('@<img\b[^>]*>@i', '', $content) ?? $content;
        }
        return $this->requiresHtmlFallbackWithoutNativeSvgImageObjects($content);
    }

    public function containsNativeSvgImageObject(string $content): bool
    {
        if ( ! preg_match_all('@<img\b[^>]*\s*/?>@i', $content, $matches) ) {
            return false;
        }

        foreach ( $matches[0] as $markup ) {
            if ( $this->isGeneratedInlineSvgSource($this->imageSourceFromMarkup($markup)) ) {
                return true;
            }
        }

        return false;
    }

    public function stripDecorativeSvg(string $content): string
    {
        if ( ! preg_match('/<svg\b/i', $content) ) {
            return $content;
        }
        $body = HtmlSerialization::parseFragment('<body>' . $content . '</body>')->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return $content;
        }
        $changed = false;
        foreach ( iterator_to_array($body->getElementsByTagName('svg')) as $svg ) {
            $parent = $svg->parentNode;
            $wrapper = $parent instanceof DOMElement && in_array($parent->tagName, array('span', 'i', 'b'), true)
                && SourceDom::isAriaHidden($parent) && 1 === SourceDom::childElementCount($parent);
            if ( $wrapper ) {
                foreach ( $parent->childNodes as $child ) {
                    if ( $child !== $svg && ( XML_TEXT_NODE !== $child->nodeType || '' !== trim($child->textContent) ) ) {
                        $wrapper = false;
                        break;
                    }
                }
            }
            if ( ! $wrapper && ! SourceDom::isAriaHidden($svg) ) {
                continue;
            }
            $node = $wrapper ? $parent : $svg;
            $next = $node->nextSibling;
            if ( $next instanceof \DOMText ) {
                $next->data = ltrim($next->data);
            }
            $node->parentNode?->removeChild($node);
            $changed = true;
        }
        return $changed ? SourceDom::innerHtml($body) : $content;
    }

    /**
     * A `<font size>` value is a presentational hint: every author rule that
     * sets `font-size` on the element outranks it. When author rules own the
     * size at some breakpoint the inline value was stripped, so restate the
     * hint at zero specificity ahead of the author stylesheet. It then renders
     * only where no author rule applies, as in the source.
     *
     * @param array<string, string> $projected
     * @param array<string, string> $carried
     */
    private function carryStrippedLegacyFontSize(DOMElement $source, string $marker, array $projected, array $carried): void
    {
        if ( '' === $marker || isset($carried['font-size']) || 'font' !== strtolower($source->tagName) ) {
            return;
        }
        $hint = $this->legacyFontSize($source);
        if ( '' === $hint || $hint !== ($projected['font-size'] ?? '') ) {
            return;
        }
        $this->session->generatedSupportStylesheetState()->registerRichTextPresentationalHint(
            $marker,
            ':where(' . RichTextMarkerSelector::carrierSelectorList($marker) . '){font-size:' . $hint . '}'
        );
    }

    private function legacyFontSize(DOMElement $element): string
    {
        $sizes = array('1' => '10px', '2' => '13px', '3' => '16px', '4' => '18px', '5' => '24px', '6' => '32px', '7' => '48px');
        $level = 3;
        $found = false;
        $fonts = array();
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null ) {
            if ( 'font' === strtolower($node->tagName) ) {
                $fonts[] = $node;
            }
        }
        foreach ( array_reverse($fonts) as $font ) {
            $size = trim(SourceDom::attr($font, 'size'));
            if ( preg_match('/^[1-7]$/', $size) ) {
                $level = (int) $size;
                $found = true;
            } elseif ( preg_match('/^[+-]\d+$/', $size) ) {
                $level = min(7, max(1, $level + (int) $size));
                $found = true;
            }
        }
        return $found ? $sizes[(string) $level] : '';
    }

    private function imageSourceFromMarkup(string $markup): string
    {
        return preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/i', $markup, $matches)
            ? html_entity_decode($matches[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : '';
    }

    private function isGeneratedInlineSvgSource(string $source): bool
    {
        return $this->session->assetMaterializationState()->hasInlineSvgSource($source);
    }
}
