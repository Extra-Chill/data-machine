<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText;

use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ResponsivePropertyFamily;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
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
    public const INLINE_LABEL_BOX_CLASS = 'blocks-engine-inline-label-box';
    public const INLINE_BUTTON_BOX_CLASS = 'blocks-engine-inline-button-box';

    public const CONDITIONAL_MARK_PAINT_CLASS = 'blocks-engine-conditional-mark-paint';

    /** Presentation a RichText carrier states in its own style. */
    private const INLINE_VISUAL_PROPERTIES = array(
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
    );

    /** Tells a mark {@see content()} added from the source's own, while it pairs their inlines. */
    private const ADDED_MARK_ATTRIBUTE = 'data-blocks-engine-added-mark';

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly SvgMaterializer $svgMaterializer,
        private readonly HtmlTransformerSession $session,
        private readonly RichTextInlinePolicy $inlinePolicy
    ) {
    }

    /** A heading's block wrapper, carried inline; EngineSupportCss restores its default display. */
    public const BLOCK_WRAPPER_CLASS = 'blocks-engine-heading-block-wrapper';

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

        $body = HtmlSerialization::parseFragment('<body>' . $content . '</body>')->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return $content;
        }
        // A span has no user-agent `display:block`. Mark each wrapper that owns
        // a box or a line; a bare wrapper around everything needs neither.
        foreach ( $body->getElementsByTagName('div') as $wrapper ) {
            if ( $wrapper->hasAttributes() || 1 < SourceDom::childElementCount($wrapper->parentNode) || trim($wrapper->parentNode->textContent) !== trim($wrapper->textContent) ) {
                $wrapper->setAttribute('class', SourceDom::mergeClassNames($wrapper->getAttribute('class'), self::BLOCK_WRAPPER_CLASS));
            }
        }

        return preg_replace('/<(\/?)div\b/i', '<$1span', SourceDom::innerHtmlPreservingWhitespace($body)) ?? $content;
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

    /** An `<a>` that links nowhere and holds nothing, which may be a fragment target. */
    private static function isBareAnchor(DOMElement $element): bool
    {
        return 'a' === strtolower($element->tagName) && ! $element->hasAttribute('href')
            && 0 === SourceDom::childElementCount($element) && '' === trim($element->textContent ?? '');
    }

    /** Phrasing tags RichText keeps with their attributes. */
    public const KEPT_TEXT_TAGS = array( 'abbr', 'cite', 'code', 'del', 'dfn', 'ins', 'kbd', 'q', 's', 'samp', 'time', 'u', 'var' );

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
     * absolute inherited values restate harmlessly. A box value (a background,
     * padding, border) is the tag's own and would be drawn a second time. A
     * clone stands in for the source inline so the source's cached matches
     * stay untouched.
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

        return array_filter(
            $declarations,
            static fn (string $value, string $property): bool => ( $kept[$property] ?? null ) !== $value
                || 1 !== preg_match('/^(?:(?:-webkit-)?background|border|box-shadow|display|(?:max-)?(?:height|width)|margin|padding|place-items)(?:-|$)/', $property),
            ARRAY_FILTER_USE_BOTH
        );
    }

    private const BREAK_RUN_TAGS = array('br', 'span', 'font', 'em', 'i', 'strong', 'b', 'mark', 'small', 'sub', 'sup');

    /**
     * RichText treats a lone or trailing break as padding. Keep an editable
     * character on each authored line, without touching mixed text or
     * attributes. It has no width, as the break had none: a wider one does
     * not fit beside a float that fills the row.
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
            $break->parentNode?->insertBefore($root->ownerDocument->createTextNode("\u{200B}"), $break);
            $break->parentNode?->replaceChild($root->ownerDocument->createElement('br'), $break);
        }
        $last->parentNode?->replaceChild($root->ownerDocument->createTextNode("\u{200B}"), $last);
    }

    public function blockFragmentTarget(DOMElement $block): ?DOMElement
    {
        if ( '' !== SourceDom::anchorAttributeValue(SourceDom::attr($block, 'id')) ) {
            return null;
        }
        $first = null;
        foreach ( (new \DOMXPath($block->ownerDocument))->query('.//node()', $block) ?: array() as $node ) {
            if ( $node instanceof DOMElement ) {
                if ( 0 < SourceDom::childElementCount($node) || '' !== trim($node->textContent) ) {
                    continue;
                }
                if ( ! $this->inlinePolicy->isEmptyInlineFragmentTarget($node, true) ) {
                    break;
                }
                if ( $this->isLinkedFragmentTarget($node) ) {
                    return $node;
                }
                $first ??= $node;
            } elseif ( XML_TEXT_NODE === $node->nodeType && '' !== trim($node->textContent) ) {
                break;
            }
        }

        return $first;
    }

    private function isLinkedFragmentTarget(DOMElement $target): bool
    {
        return SourceDom::documentReferencesFragmentId($target, SourceDom::namedFragmentTargetId($target));
    }

    /**
     * RichText saves a textless element as a start tag alone, so a target that
     * stays in the text holds a word joiner: invisible, without width, and out
     * of flow so it adds no line box.
     */
    private function holdFragmentTarget(DOMElement $source, DOMElement $target): void
    {
        $held = $target->ownerDocument->createElement('mark', "\u{2060}");
        $held->setAttribute('id', $this->styleResolver->fragmentAnchor($source));
        $held->setAttribute('style', 'position:absolute');
        $held->setAttribute('role', 'none');
        $target->parentNode?->insertBefore($held, $target);
    }

    /**
     * @param array<int, string> $excludedTags
     * @param \SplObjectStorage<DOMElement, true>|null $paintedInlines Empty elements to keep, when `$element` is a copy that author rules no longer match.
     */
    public function content(DOMElement $element, array $excludedTags = array(), bool $includeElement = false, ?DOMElement $liftedTarget = null, ?\SplObjectStorage $paintedInlines = null): string
    {
        $serialized = $this->styleResolver->richTextSerializationSource($element);
        $ownMarks = iterator_to_array($serialized->getElementsByTagName('mark'), false);
        $this->carryKeptTagColors($element, $serialized, $includeElement);
        foreach ( $serialized->getElementsByTagName('mark') as $mark ) {
            if ( ! in_array($mark, $ownMarks, true) ) {
                $mark->setAttribute(self::ADDED_MARK_ATTRIBUTE, '');
            }
        }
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
        if ( '' === $content || ( ! preg_match('/<(?:span|font|em|i|strong|b|mark|small|sub|sup|label|a(?![^>]*\shref\s*=))\b/i', $content) && ! RichTextInlineTags::containsUnknownElement($content) ) ) {
            return $content;
        }

        $document = HtmlSerialization::parseFragment('<body>' . $content . '</body>');

        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return $content;
        }

        $sourceInlines = $includeElement && self::isMaterializedInline($element) ? array($element) : array();
        foreach ( $element->getElementsByTagName('*') as $sourceInline ) {
            if ( $sourceInline instanceof DOMElement && ( self::isMaterializedInline($sourceInline) || self::isBareAnchor($sourceInline) ) ) {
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
            // A mark added for a colour has no source inline to pair with.
            if ( $targetInline instanceof DOMElement && $targetInline->hasAttribute(self::ADDED_MARK_ATTRIBUTE) ) {
                $targetInline->removeAttribute(self::ADDED_MARK_ATTRIBUTE);
            } elseif ( $targetInline instanceof DOMElement && ( self::isMaterializedInline($targetInline) || self::isBareAnchor($targetInline) ) ) {
                $targetInlines[] = $targetInline;
            }
        }

        $holdsTargets = 1 === preg_match('/^(?:p|h[1-6])$/i', $element->tagName);
        foreach ( $targetInlines as $index => $targetInline ) {
            $sourceInline = $sourceInlines[$index] ?? null;
            if ( ! $sourceInline instanceof DOMElement ) {
                continue;
            }

            $slot = $this->inlinePolicy->scriptHookInlineSlot($sourceInline);
            if (null !== $slot) {
                $targetInline->setAttribute(EngineMarker::SCRIPT_HOOK_INLINE, (string) $slot);
            }
            $lifted = null === $slot && null !== $liftedTarget && $sourceInline->isSameNode($liftedTarget);
            $held = null === $slot && ! $lifted && $holdsTargets && $this->inlinePolicy->isEmptyInlineFragmentTarget($sourceInline) && $this->isLinkedFragmentTarget($sourceInline);
            if ( $held ) {
                $this->holdFragmentTarget($sourceInline, $targetInline);
            } elseif ( ! $lifted && self::isBareAnchor($sourceInline) ) {
                continue;
            }

            if ( $lifted || $held || ( '' === trim($sourceInline->textContent ?? '') && 0 === SourceDom::childElementCount($sourceInline) && ! $this->preservesInlineSpaces($sourceInline) && ! $this->isSpaceInOwnFont($sourceInline, $element) && ! isset($paintedInlines[$sourceInline]) && ! $this->inlinePolicy->retainsEmptyRichTextInline($sourceInline) ) ) {
                // Drop the empty wrapper, not its text: a whitespace-only span still separates words.
                $text = $targetInline->textContent;
                if ( '' === $text ) {
                    $targetInline->parentNode?->removeChild($targetInline);
                } else {
                    $targetInline->parentNode?->replaceChild($targetInline->ownerDocument->createTextNode($text), $targetInline);
                }
                continue;
            }

            // A list item comes through again with the marks its first pass added,
            // which have role="none".
            $markMarker = 'mark' === strtolower($sourceInline->tagName) && 'none' !== SourceDom::attr($sourceInline, 'role') ? $this->session->authorSelectorProjectionState()->tagMarker('mark') : '';
            if ( '' !== $markMarker ) {
                // Author rules for `mark` are written onto this marker, so they
                // never reach the marks the conversion adds.
                $targetInline->setAttribute('class', SourceDom::mergeClassNames(SourceDom::attr($targetInline, 'class'), $markMarker));
            }
            $inline = $this->inlineVisualDeclarations($sourceInline);
            $inline = $this->withoutKeptFormatTagDeclarations($sourceInline, $inline);
            $marker = $this->inlinePolicy->richTextMarker($sourceInline);
            if ( '' === $marker && 'span' === strtolower($sourceInline->tagName) ) {
                $inline += $this->inlineAlignmentDeclarations($sourceInline);
            }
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
            $checked = '' === $marker ? array() : $this->styleResolver->checkedStyleFamilies($sourceInline);
            if ( array() !== $checked ) {
                // The same holds for the text of a chosen radio or checkbox.
                // The marker's rules state the unchosen look.
                $own = SourceDeclarations::inline($sourceInline);
                $inline = array_filter(
                    $inline,
                    static fn (string $property): bool => isset($own[$property]) || ! ResponsivePropertyFamily::inPlay($property, $checked),
                    ARRAY_FILTER_USE_KEY
                );
            }
            $this->carryStrippedLegacyFontSize($sourceInline, $marker, $projected, $inline);
            if ( '' === $marker ) {
                // A tag rule (`span{background:0 0}`) cannot match the mark this
                // becomes, and past this point its values look like the source's
                // own inline style. A marker's projected rules restate them.
                $ruleBox = array_filter(
                    array_diff_key($inline, SourceDeclarations::inline($sourceInline)),
                    static fn (string $property): bool => 1 === preg_match('/^(?:background|border|margin|padding)(?:-|$)/', $property),
                    ARRAY_FILTER_USE_KEY
                );
                $this->carryDeclarationsIntoDeviceStyles($targetInline, $ruleBox);
            }
            // The resolved `size` hint is final here, where the full source
            // cascade is visible; a later pass over the detached content must
            // not re-derive it.
            if ( 'font' === strtolower($targetInline->tagName) ) {
                $targetInline->removeAttribute('size');
            }
            $this->carryInlineTextShadow($sourceInline, $targetInline);
            $existing = SourceDeclarations::inline($targetInline);
            // So is whether a text metric only restates the inherited one.
            $restated = array_diff_key(array_intersect_key($existing, self::TEXT_METRIC_INITIALS), $projected);
            if ( array() === $inline && array() === $restated ) {
                continue;
            }

            $existing = array_diff_key($existing, $restated);
            $declarations = array_merge($inline, $existing);
            // A styled span becomes a mark. A rule written for `span` still
            // reaches that mark by this tag class, also for a value left to
            // the stylesheet because a width changes it.
            $canLowerSpan = null === $slot && '' === $marker && 'span' === strtolower($targetInline->tagName) && $this->becomesMark($targetInline);
            if ( $canLowerSpan && array() !== array_diff_key(
                $this->styleResolver->conditionalStyle()->conditionalAuthorDeclaredPropertyValues($sourceInline, array( 'color', 'background', 'background-color', 'font', 'font-weight' )),
                $projected
            ) ) {
                // A property declared only in a media query isn't in $projected.
                // The subject tag lets its rule reach the mark, and tells the
                // late normalizer not to restate the mark's defaults inline.
                $targetInline->setAttribute('class', SourceDom::mergeClassNames(
                    SourceDom::attr($targetInline, 'class'),
                    EngineMarker::SUBJECT_BASE_CLASS,
                    EngineMarker::subjectTagClass('span'),
                    self::CONDITIONAL_MARK_PAINT_CLASS
                ));
            } elseif ( array() !== $declarations && $canLowerSpan && ! SourceDom::hasClass($targetInline, EngineMarker::SUBJECT_BASE_CLASS)
                && ( array() !== array_diff_key($projected, $inline) || $this->rulesOutreachCarrierStyle($sourceInline) ) ) {
                $targetInline->setAttribute('class', SourceDom::mergeClassNames($targetInline->getAttribute('class'), EngineMarker::SUBJECT_BASE_CLASS . ' ' . EngineMarker::subjectTagClass('span')));
                // Undo the browser's own mark paint where the source has none.
                // Paint left to the stylesheet stays free for its rules.
                $declarations += array_diff_key(
                    array( 'background-color' => 'transparent', 'color' => 'inherit' ),
                    $projected,
                    isset($projected['background']) ? array( 'background-color' => true ) : array()
                );
            }
            $style = $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations);
            if ( '' === $style ) {
                $targetInline->removeAttribute('style');
            } else {
                $targetInline->setAttribute('style', $style);
                if ( '' === $marker && 'span' === strtolower($targetInline->tagName) && ! SourceDom::hasClass($targetInline, EngineMarker::SUBJECT_BASE_CLASS) && $this->rulesOutreachCarrierStyle($sourceInline) ) {
                    // A styled span becomes a mark. A rule written for `span`
                    // still reaches that mark by this tag class.
                    $targetInline->setAttribute('class', SourceDom::mergeClassNames($targetInline->getAttribute('class'), EngineMarker::SUBJECT_BASE_CLASS . ' ' . EngineMarker::subjectTagClass('span')));
                }
            }
        }

        $this->carryInlineLabelBoxes($element, $body);
        $this->tuckSpacesAfterBlockLines($body, $element);

        // Comments are authoring metadata that Gutenberg would expose as visible RichText.
        $xpath = new \DOMXPath($document);
        foreach ( $xpath->query('//body//comment()') ?: array() as $comment ) {
            $comment->parentNode?->removeChild($comment);
        }

        return $this->innerHtml($element, $body);
    }

    /**
     * A space after an inline that is its own line paints nothing on the page,
     * but the editor keeps every space and gives it a line. Move it to the end
     * of that inline, where it still separates the words.
     */
    private function tuckSpacesAfterBlockLines(DOMElement $body, DOMElement $source): void
    {
        if ( $this->preservesInlineSpaces($source) ) {
            return;
        }
        foreach ( iterator_to_array($body->getElementsByTagName('*')) as $line ) {
            $space = $line->nextSibling;
            if ( $space instanceof \DOMText && '' === trim($space->data, " \t\r\n") && $space->nextSibling instanceof DOMElement
                && 'block' === strtolower(CssValueInspector::withoutImportant(SourceDeclarations::inline($line)['display'] ?? '')) ) {
                $line->appendChild($space);
            }
        }
    }

    /**
     * The capture's device runtime replaces the whole style attribute with the
     * recorded device style. That style describes the source element, so it
     * must also state what the carrier added, or the swap drops the marker
     * projected rules select by and exposes the user-agent mark paint. The
     * carrier's declarations go first: a longhand the device states has to
     * outlast a carried shorthand.
     *
     * @param array<string, string> $carrierDeclarations
     */
    public function carryDeclarationsIntoDeviceStyles(DOMElement $mark, array $carrierDeclarations): void
    {
        $deviceStyles = json_decode($mark->getAttribute(CaptureEvidence::DEVICE_INLINE), true);
        if ( ! is_array($deviceStyles) || array() === $deviceStyles || array() === $carrierDeclarations ) {
            return;
        }
        foreach ( $deviceStyles as $device => $style ) {
            if ( ! is_string($style) ) {
                continue;
            }
            $declared = SourceDeclarations::parse($style);
            if ( isset($declared['background']) ) {
                $declared['background-color'] = $declared['background'];
            }
            $added = $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString(array_diff_key($carrierDeclarations, $declared));
            $deviceStyles[$device] = implode(';', array_filter(array( $added, rtrim(trim($style), '; ') ), static fn (string $part): bool => '' !== $part));
        }
        $mark->setAttribute(CaptureEvidence::DEVICE_INLINE, json_encode($deviceStyles, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Inner markup for an element lowered to its own RichText value.
     *
     * Edge spaces are dropped as insignificant, except under a cascade that
     * preserves spaces: there they are painted, as in a `white-space: pre`
     * separator such as "  |  ".
     *
     * @param (callable(DOMElement): string)|null $inlineStyleFor The `style` each serialized element keeps.
     */
    public function innerHtml(DOMElement $element, ?DOMElement $serialized = null, ?callable $inlineStyleFor = null): string
    {
        $serialized ??= $element;
        return $this->preservesInlineSpaces($element)
            ? SourceDom::innerHtmlPreservingWhitespace($serialized, $inlineStyleFor)
            : SourceDom::innerHtml($serialized, $inlineStyleFor);
    }

    /** A space between words is as wide as its own font makes it. */
    private function isSpaceInOwnFont(DOMElement $inline, DOMElement $block): bool
    {
        if ( '' === $inline->textContent || array() === array_intersect_key(
            $this->styleResolver->resolvedPresentationDeclarations($inline),
            array( 'font' => true, 'font-family' => true, 'font-size' => true, 'font-weight' => true, 'font-style' => true, 'letter-spacing' => true, 'word-spacing' => true )
        ) ) {
            return false;
        }
        return self::hasTextBeside($inline, $block, 'previousSibling') && self::hasTextBeside($inline, $block, 'nextSibling');
    }

    /** Whether a block holds words on one side of an inline element. */
    private static function hasTextBeside(DOMElement $inline, DOMElement $block, string $side): bool
    {
        for ( $node = $inline; $node instanceof DOMElement && ! $node->isSameNode($block); $node = $node->parentNode ) {
            for ( $sibling = $node->$side; null !== $sibling; $sibling = $sibling->$side ) {
                if ( XML_COMMENT_NODE !== $sibling->nodeType && '' !== trim($sibling->textContent ?? '') ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** A space-only run is not empty when its inherited source cascade preserves spaces. */
    public function preservesInlineSpaces(DOMElement $element): bool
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

        return $changed ? SourceDom::innerHtmlPreservingWhitespace($body) : $content;
    }

    /** Inherited properties that change glyph advances, with their initial values. */
    public const TEXT_METRIC_INITIALS = array(
        'font-feature-settings' => 'normal',
        'font-kerning' => 'auto',
        'font-stretch' => 'normal',
        'font-variant' => 'normal',
        'font-variant-caps' => 'normal',
        'font-variant-ligatures' => 'normal',
        'font-variant-numeric' => 'normal',
        'font-variation-settings' => 'normal',
        'word-spacing' => 'normal',
    );

    /**
     * Text metrics the element's own `style` attribute sets. RichText rebuilds
     * that attribute, so a metric it leaves out falls back to the inherited
     * one and every glyph after it moves (`font-kerning: normal` in a line
     * whose container turns kerning off). A metric set by a class rule stays
     * with the retained class. One that only restates the inherited value,
     * as pasted markup often does, changes nothing and is not carried.
     *
     * @param array<string, string> $resolved The element's resolved cascade.
     * @return array<string, string>
     */
    private function inlineTextMetricDeclarations(DOMElement $element, array $resolved): array
    {
        $own = array_intersect_key($resolved, self::TEXT_METRIC_INITIALS, SourceDeclarations::inline($element));
        if ( array() === $own ) {
            return array();
        }
        $declaredValues = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array_keys($own));
        foreach ( $own as $property => $value ) {
            if ( count($declaredValues[$property] ?? array()) > 1 ) {
                // A rule sets it too: without the inline value the retained
                // class would apply its own.
                continue;
            }
            $inherited = '';
            for ( $ancestor = $element->parentNode; '' === $inherited && $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
                $declared = $this->styleResolver->authorViewport->reference($ancestor, array( $property ))[$property] ?? '';
                $inherited = self::comparableTextMetric($property, $declared);
            }
            if ( in_array(self::comparableTextMetric($property, $value), array( '', '' === $inherited ? self::TEXT_METRIC_INITIALS[$property] : $inherited ), true) ) {
                unset($own[$property]);
            }
        }

        return $own;
    }

    /**
     * A shadow or outline the source paints on a run through its own `style`
     * attribute. WordPress removes `text-shadow` from inline styles, so a
     * generated class states it, important because an inline declaration beats
     * every ordinary author rule. One set by a class rule stays with the
     * retained class. One that only restates the inherited value paints
     * nothing new and is not carried.
     */
    private function carryInlineTextShadow(DOMElement $source, DOMElement $target): void
    {
        $value = CssValueInspector::carriableDeclarationValue((string) (SourceDeclarations::inline($source)['text-shadow'] ?? ''));
        if ( '' === $value ) {
            return;
        }
        $comparable = static function (string $value): string {
            $value = CssValueInspector::comparable($value);
            return match ($value) {
                'inherit', 'unset' => '',
                'initial' => 'none',
                default => $value,
            };
        };
        $inherited = '';
        for ( $ancestor = $source->parentNode; '' === $inherited && $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            $inherited = $comparable($this->styleResolver->authorViewport->reference($ancestor, array( 'text-shadow' ))['text-shadow'] ?? '');
        }
        $ruled = count($this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($source, array( 'text-shadow' ))['text-shadow'] ?? array()) > 1;
        if ( ! $ruled && in_array($comparable($value), array( '', '' === $inherited ? 'none' : $inherited ), true) ) {
            return;
        }
        $body = '{text-shadow:' . $value . ' !important}';
        $state = $this->session->layoutGeometryState();
        $className = $state->allocateCarrier('rich-text-shadow' . "\n" . $body);
        $state->registerRule($className, '.' . $className . $body);
        $target->setAttribute('class', SourceDom::mergeClassNames(SourceDom::attr($target, 'class'), $className));
    }

    /** A declared text metric for comparison; '' when it takes the inherited value. */
    private static function comparableTextMetric(string $property, string $value): string
    {
        $value = CssValueInspector::comparable($value);
        return match (true) {
            in_array($value, array( 'inherit', 'unset' ), true) => '',
            'initial' === $value,
            'word-spacing' === $property && CssValueInspector::isZeroLength($value) => self::TEXT_METRIC_INITIALS[$property],
            default => $value,
        };
    }

    /**
     * `white-space` also sets `text-wrap-mode`, so restating a rule's
     * `white-space` inline would override an author `text-wrap: nowrap` rule
     * on the same run and let its line wrap. Carry only how it treats spaces;
     * the rules on the retained class keep deciding whether it wraps. An
     * inline `white-space` beats those rules in the source too and stays.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private function withoutRestatedWrapMode(DOMElement $element, array $declarations): array
    {
        $inline = SourceDeclarations::inline($element);
        if ( ! isset($declarations['white-space']) || isset($inline['white-space'])
            || ! in_array(strtolower($element->tagName), array( 'span', 'font', 'mark' ), true) ) {
            return $declarations;
        }
        if ( ! isset($inline['white-space-collapse']) ) {
            if ( array() === $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'text-wrap', 'text-wrap-mode' )) ) {
                return $declarations;
            }
            $collapse = match ( CssValueInspector::comparable($declarations['white-space']) ) {
                'normal', 'nowrap' => 'collapse',
                'pre', 'pre-wrap' => 'preserve',
                'pre-line' => 'preserve-breaks',
                'break-spaces' => 'break-spaces',
                default => '',
            };
            if ( '' === $collapse ) {
                return $declarations;
            }
            $declarations['white-space-collapse'] = $collapse;
        }
        unset($declarations['white-space']);

        return $declarations;
    }

    /**
     * How a span an author rule aligns sits in its line. A tag reset
     * (`span{vertical-align:baseline}`) is projected with more specificity
     * than the class rule it loses to in the source. An alignment that
     * changes by breakpoint stays with its rules: one value would freeze it.
     *
     * @return array<string, string>
     */
    private function inlineAlignmentDeclarations(DOMElement $element): array
    {
        $declared = $this->styleResolver->conditionalStyle()->declaredPresentation($element, 'vertical-align');
        $value = $declared->base();

        return $declared->isConditional() || in_array(strtolower(CssValueInspector::withoutImportant($value)), array( '', 'baseline', 'initial', 'unset' ), true)
            ? array()
            : array( 'vertical-align' => $value );
    }

    /** A span with an attribute no mark carries (`aria-hidden`, `role`) stays a span, and its own rules keep matching it. */
    private function becomesMark(DOMElement $span): bool
    {
        foreach ( $span->attributes as $attribute ) {
            if ( ! in_array(strtolower($attribute->nodeName), array( 'class', 'id', 'style' ), true) && ! str_starts_with(strtolower($attribute->nodeName), 'data-') ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether a rule written for `span` styles this one beyond what its carrier
     * states in its own style: a position, an opacity, a drawn `::after`.
     */
    private function rulesOutreachCarrierStyle(DOMElement $span): bool
    {
        $styles = $this->session->sourceStyleResolutionState();
        // `*` reaches the mark as it is, and a class rule has its own marker.
        $namesSpan = static function (array $rule) use ($styles): bool {
            $compounds = $styles->parsedSelector((string) ($rule['selector'] ?? ''))['compounds'] ?? array();
            return 'span' === strtolower((string) ($compounds[array_key_last($compounds) ?? 0]['type'] ?? ''));
        };
        foreach ( $styles->pseudoElementRules() as $rule ) {
            if ( $namesSpan($rule) && $styles->matches($span, (string) ($rule['selector'] ?? '')) ) {
                return true;
            }
        }
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($span, null, $namesSpan);
        return array() !== array_diff(array_keys($declared), self::INLINE_VISUAL_PROPERTIES, array( 'vertical-align' ));
    }

    /** @return array<string, string> */
    public function inlineVisualDeclarations(DOMElement $element): array
    {
        $allowed = array_flip(self::INLINE_VISUAL_PROPERTIES);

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

        $declarations = array_intersect_key($declarations, $allowed) + $this->inlineTextMetricDeclarations($element, $declarations);
        $declarations = $this->withoutRestatedWrapMode($element, $declarations);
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
            if ( $target instanceof DOMElement ) {
                $this->carryRunColor($element, $target);
            }
        }
    }

    /**
     * core/button keeps a label as RichText, which has no control for a colour
     * a theme rule paints on a span. The span becomes the text-colour format's
     * `<mark>` and keeps its marker, so its other rules still reach it. A span
     * around the whole label is left alone: its colour is the button's own.
     */
    public function carryLabelColors(DOMElement $label, DOMElement $copy): void
    {
        $text = trim($label->textContent ?? '');
        foreach ( $label->getElementsByTagName('span') as $span ) {
            $marker = trim(SourceDom::attr($span, 'data-blocks-engine-richtext-marker'));
            $color = '' === $marker || $text === trim($span->textContent ?? '') ? null : $this->ownedTextColor($span);
            if ( null === $color || $this->paintsBackground($span) ) {
                continue;
            }
            foreach ( iterator_to_array($copy->getElementsByTagName('span')) as $target ) {
                $names = array_map(static fn (\DOMAttr $attribute): string => $attribute->name, iterator_to_array($target->attributes, false));
                if ( $marker !== $target->getAttribute('data-blocks-engine-richtext-marker')
                    || array() !== array_diff($names, array( 'class', 'style', 'data-blocks-engine-richtext-marker' )) ) {
                    continue;
                }
                $mark = $target->ownerDocument->createElement('mark');
                $mark->setAttribute('style', $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString(
                    array( 'background-color' => 'rgba(0, 0, 0, 0)', 'color' => $color ) + SourceDeclarations::inline($target) + array( '--blocks-engine-richtext-marker' => $marker )
                ));
                $mark->setAttribute('class', SourceDom::mergeClassNames('has-inline-color', $target->getAttribute('class')));
                $mark->setAttribute('role', 'none');
                while ( null !== $target->firstChild ) {
                    $mark->appendChild($target->firstChild);
                }
                $target->parentNode?->replaceChild($mark, $target);
            }
        }
    }

    public function keptTagMarkup(DOMElement $element): string
    {
        $copy = $element->cloneNode(true);
        $this->carryKeptTagColors($element, $copy, true);

        return SourceDom::outerHtml($copy);
    }

    /**
     * RichText keeps these tags with their class, so a rule colour stays on
     * them and hides one set on the block. Restate it as the text-colour
     * format, which the editor shows and the owner can change or clear.
     */
    private function carryKeptTagColors(DOMElement $source, DOMElement $copy, bool $includeElement): void
    {
        $pairs = $includeElement && in_array(strtolower($source->tagName), self::KEPT_TEXT_TAGS, true) ? array( array( $source, $copy ) ) : array();
        foreach ( self::KEPT_TEXT_TAGS as $tag ) {
            $targets = iterator_to_array($copy->getElementsByTagName($tag), false);
            $elements = iterator_to_array($source->getElementsByTagName($tag), false);
            if ( count($targets) === count($elements) ) {
                array_push($pairs, ...array_map(null, $elements, $targets));
            }
        }
        foreach ( $pairs as [$element, $target] ) {
            $color = $this->ownedTextColor($element);
            if ( null !== $color ) {
                self::wrapContentInColorMark($target, $color);
            }
        }
    }

    /** Whether any rule, at any width or in any state, paints a background the format would clear. */
    private function paintsBackground(DOMElement $element): bool
    {
        if ( $this->styleResolver->hasStateStyleFamily($element, 'background') ) {
            return true;
        }
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'background', 'background-color', 'background-image' )) as $values ) {
            foreach ( $values as $value ) {
                if ( CssValueInspector::backgroundPaints($value) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Gives a copied text run the colour an author rule paints on its source. */
    public function carryRunColor(DOMElement $source, DOMElement $target): void
    {
        $color = $this->ownedTextColor($source);
        if ( null !== $color ) {
            $this->colorTarget($target, $color);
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

        return SourceDom::innerHtmlPreservingWhitespace($body);
    }

    /**
     * When every `<button>` descendant of `$element` is inline-safe, lowers
     * each into a `<mark>` carrier — RichText-legal, and recognized by the
     * engine's own editability policy — instead of the raw `<button>` tag the
     * conservative fallback gate rejects by name alone.
     *
     * A text-like button keeps its resolved inline paint. For an authored
     * box, keep only the source's inline declarations inline and let the
     * projected stylesheet supply the rest, including state and media rules.
     * The mark retains the button's name and focus affordance, not an action.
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

        return SourceDom::innerHtmlPreservingWhitespace($body);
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
        $hasRecoveredAction = null !== $this->session->capturedButtonAction($sourceButton);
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
        } elseif ( ! $hasRecoveredAction && $this->hasAuthoredInlineBox($sourceButton) ) {
            // Keep author declarations in the stylesheet. Baking the resting
            // box into style would outrank the media and state rules.
            $this->applyInlineBoxStyle($sourceButton, $mark);
            $mark->setAttribute('class', self::INLINE_BUTTON_BOX_CLASS);
            $mark->setAttribute('role', 'button');
            $mark->setAttribute('tabindex', '0');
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

        foreach ( array( 'id', 'aria-label', 'aria-labelledby', 'title' ) as $name ) {
            if ( ! $hasRecoveredAction && $sourceButton->hasAttribute($name) ) {
                $mark->setAttribute($name, $sourceButton->getAttribute($name));
            }
        }
        while ( null !== $targetButton->firstChild ) {
            $mark->appendChild($targetButton->firstChild);
        }

        $targetButton->parentNode?->replaceChild($mark, $targetButton);
    }

    private function carryInlineLabelBoxes(DOMElement $source, DOMElement $body): void
    {
        $labels = $source->getElementsByTagName('label');
        $targets = iterator_to_array($body->getElementsByTagName('label'));
        if ( count($targets) !== $labels->length ) {
            return;
        }
        foreach ( $targets as $index => $target ) {
            $label = $labels->item($index);
            // An associated label belongs to the control's native lowering.
            if ( ! $label instanceof DOMElement || $label->hasAttribute('for')
                || array() !== FormControlClassifier::controlElements($label) || ! $this->hasAuthoredInlineBox($label) ) {
                continue;
            }
            $mark = $body->ownerDocument->createElement('mark');
            $this->applyInlineBoxStyle($label, $mark);
            $mark->setAttribute('class', self::INLINE_LABEL_BOX_CLASS);
            $mark->setAttribute('role', 'none');
            while ( null !== $target->firstChild ) {
                $mark->appendChild($target->firstChild);
            }
            $target->parentNode?->replaceChild($mark, $target);
        }
    }

    private function applyInlineBoxStyle(DOMElement $source, DOMElement $mark): void
    {
        $declarations = SourceDeclarations::inline($source);
        $declarations['--blocks-engine-richtext-marker'] = $this->session->authorSelectorProjectionState()->ensureRichTextMarker(SourceDom::sourceElementIdentity($source));
        $mark->setAttribute('style', $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations));
    }

    private function hasAuthoredInlineBox(DOMElement $element): bool
    {
        $properties = array(
            'display', 'width', 'height', 'min-width', 'min-height', 'max-width', 'max-height',
            'inline-size', 'block-size', 'min-inline-size', 'min-block-size', 'padding',
            'padding-inline', 'padding-block', 'padding-left', 'padding-right', 'padding-top', 'padding-bottom',
            'border', 'border-width', 'border-radius', 'margin', 'margin-inline', 'margin-block',
            'margin-left', 'margin-right', 'margin-top', 'margin-bottom', 'box-sizing',
        );
        $conditional = $this->styleResolver->conditionalStyle();
        if ( array() !== $conditional->authorDeclaredValuesAtAnyViewport($element, $properties) ) {
            return true;
        }
        $boxProperties = array_fill_keys($properties, true);
        foreach ( $conditional->stateAndPseudoElementDeclarations($element) as $declarations ) {
            if ( array() !== array_intersect_key($declarations, $boxProperties) ) {
                return true;
            }
        }
        return false;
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
        return $changed ? SourceDom::innerHtmlPreservingWhitespace($body) : $content;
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
