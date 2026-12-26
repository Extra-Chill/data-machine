<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\LayoutParticipation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\DetailsPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\SocialLinksPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use DOMElement;

/** Converts phrasing-content elements to editable text or structural carriers. */
final class InlineContentElementConverter implements ElementConverter
{
    /** CSS Display 3 blockification of an inline-level layout item. */
    private const BLOCKIFIED_DISPLAY = array(
        'inline' => 'block',
        'inline-block' => 'block',
        'inline-flex' => 'flex',
        'inline-grid' => 'grid',
        'inline-table' => 'table',
    );

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier $sourceElementClassifier,
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock,
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterialization $richTextMaterializer,
        private readonly InlineContentElementContext $context,
        private readonly StyleResolver $styleResolver,
        private readonly Runtime $runtime,
        private readonly SourceBlockAttributeProjector $sourceAttributes,
        private readonly ?PositionedImageFrameLowering $imageFrames = null
    ) {
    }

    public function handles(string $tagName): bool
    {
        return self::handlesTag($tagName);
    }

    public static function handlesTag(string $tagName): bool
    {
        return in_array($tagName, array( 'abbr', 'acronym', 'b', 'big', 'cite', 'code', 'del', 'em', 'font', 'i', 'ins', 'kbd', 'mark', 'rp', 'rt', 'ruby', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'time', 'tt', 'u', 'var' ), true);
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        if ( ! $this->handles($tagName) ) {
            return ConversionOutcome::unhandled();
        }

        $socialLinks = $this->context->recognizePatterns($element, $fallbacks, array( SocialLinksPattern::class ));
        if ( null !== $socialLinks ) {
            return ConversionOutcome::handled($socialLinks);
        }

        // A single toggle plus the region it controls is one native disclosure
        // even when its wrapper is an inline span (a positioned trigger/popover
        // wrapper); otherwise the region lowers to an always-visible group.
        if ( 'span' === $tagName ) {
            $disclosure = $this->context->recognizePatterns($element, $fallbacks, array( DetailsPattern::class ));
            if ( null !== $disclosure ) {
                $this->context->rememberNativeDisclosureRoot($element);
                return ConversionOutcome::handled($disclosure);
            }
        }

        // A named graphic of images is one group of native images; the group
        // carries the graphic's accessible name.
        if ( SourceDom::isImageOnlyNamedGraphic($element) ) {
            $attrs = $this->styleResolver->presentationAttributes($element);
            $label = trim(SourceDom::attr($element, 'aria-label'));
            if ( '' !== $label ) {
                $attrs['ariaLabel'] = $label;
            }
            return ConversionOutcome::handled($this->createBlock->createBlock('core/group', $attrs, $this->context->convertChildren($element, $fallbacks), $element));
        }

        // A ratio frame its lone image fills is that image's figure.
        $framedImage = $this->imageFrames?->block($element);
        if ( null !== $framedImage ) {
            return ConversionOutcome::handled($framedImage);
        }

        // Captured markup can place flow content inside an inline wrapper. A
        // native group retains that wrapper's presentation while its children
        // follow their own semantic conversion paths. A button holding flow
        // content is the same box one level down: RichText cannot carry it,
        // but the button converter lowers it natively once the wrapper is a box.
        if ( $this->sourceElementClassifier->hasFlowContentChildren($element) || $this->hasStructuralButtonDescendant($element) ) {
            $children = $this->context->convertChildren($element, $fallbacks);
            $attrs = $this->styleResolver->presentationAttributes($element);
            if ( $this->generatesNoBoxAroundFlowContent($element) ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), SourceBlockAttributeProjector::INLINE_FLOW_WRAPPER_CLASS);
            }
            return ConversionOutcome::handled($this->createBlock->createBlock('core/group', $attrs, $children, $element));
        }

        if ( $this->context->isRuntimeDomTarget($element) ) {
            // An inline role-button (or a captured gallery direction control)
            // belongs to the button converter's editable runtime control.
            if ( AuthoredButtonBlockGenerator::canRetainRoleButton($element) ) {
                return ConversionOutcome::unhandled();
            }
            // Inline text a script finds by its hooks is saved verbatim in
            // paragraph rich text (RuntimeIslandAnalyzer::retainsRuntimeTextLeafInRichText()).
            if ( $this->context->retainsRuntimeTextLeafInRichText($element) ) {
                return ConversionOutcome::handled($this->createBlock->createBlock('core/paragraph', array('content' => SourceDom::outerHtml($element)), array(), $element));
            }
            return ConversionOutcome::handled($this->createBlock->htmlPreservationBlock($element));
        }

        $inlineSvgTextGroup = $this->context->inlineSvgTextGroupBlock($element);
        if ( null !== $inlineSvgTextGroup ) {
            return ConversionOutcome::handled($inlineSvgTextGroup);
        }

        if ( 0 < $element->getElementsByTagName('svg')->length && $this->runtime->hasVisibleText(SourceDom::outerHtml($element)) ) {
            $content = $this->richTextMaterializer->contentWithMaterializedSvgImages($element, SourceDom::outerHtml($element));
            if ( null === $content || $this->richTextMaterializer->requiresHtmlFallbackWithoutNativeSvgImageObjects($content) ) {
                return ConversionOutcome::handled($this->createBlock->htmlPreservationBlock($element));
            }

            return ConversionOutcome::handled($this->createBlock->createBlock('core/paragraph', array( 'content' => $content ), array(), $element));
        }

        if ( $this->context->ownsPositioningGeometry($element) ) {
            $carrier = $this->context->positionedInlineCarrierBlock($element, $fallbacks);
            if ( null !== $carrier ) {
                return ConversionOutcome::handled($carrier);
            }
        }

        if ( $this->context->hasAuthorSemanticMarker($element) ) {
            $content = $this->richTextMaterializer->innerHtml($element);
            if ( $this->runtime->hasVisibleText($content) ) {
                if ( $this->richTextMaterializer->hasStructuralHtml($content) ) {
                    $children = $this->context->convertChildren($element, $fallbacks);
                    if ( array() !== $children ) {
                        return ConversionOutcome::handled($this->group($element, $children));
                    }
                }
                return ConversionOutcome::handled($this->group($element, array(
                    $this->createBlock->createBlock('core/paragraph', array_merge($this->sourceAttributes->syntheticInlineParagraphAttributes($element, true), array( 'content' => $content ))),
                )));
            }
        }

        $richTextMarker = $this->context->richTextMarker($element);
        if ( '' !== $richTextMarker ) {
            // The block-child heuristic treats anchors as structural. In a
            // mixed phrasing run they belong to the surrounding text, so keep
            // the run and its author marker together. Link-only wrappers still
            // follow standalone link lowering.
            $innerHtml = SourceDom::innerHtml($element);
            if ( $this->richTextMaterializer->hasStructuralHtml($innerHtml)
                || ( $this->sourceElementClassifier->hasBlockContentChildren($element)
                    && ( ! $this->sourceElementClassifier->hasOnlyPhrasingChildren($element)
                        || $this->richTextMaterializer->requiresHtmlFallbackWithoutNativeSvgImageObjects($innerHtml) ) ) ) {
                $children = $this->context->convertChildren($element, $fallbacks);
                if ( array() !== $children ) {
                    return ConversionOutcome::handled($this->group($element, $children));
                }
            }
            // Resolve descendants while their source ancestry still exists;
            // detached RichText normalization cannot match scoped author rules.
            $content = $this->richTextMaterializer->content($element);
            if ( $this->runtime->hasVisibleText($content) ) {
                // The carrier keeps the author's hooks, so a media rule keeps
                // addressing it; an inline resting value would outrank that rule.
                $declarations = $this->styleResolver->conditionalStyle()->stripResponsiveClassOwnedDeclarations($element, $this->richTextMaterializer->inlineVisualDeclarations($element));
                if ( 'transparent' === strtolower((string) ($declarations['-webkit-text-fill-color'] ?? '')) ) {
                    $declarations['color'] = 'transparent';
                }
                // A flex or grid parent blockified the source element, so its
                // own font set the item's line box. The mark keeps that box;
                // the carrier paragraph's inherited strut would not.
                $participation = LayoutParticipation::resolve($element, $this->styleResolver);
                if ( $participation->isLayoutItem() && isset(self::BLOCKIFIED_DISPLAY[$participation->sourceDisplay]) ) {
                    $declarations['display'] = self::BLOCKIFIED_DISPLAY[$participation->sourceDisplay];
                }
                $declarations['--blocks-engine-richtext-marker'] = $richTextMarker;
                // Generated content the projected pseudo rules read through
                // attr() needs its source attribute on the carrier.
                $generatedContentAttributes = '';
                foreach ( $this->styleResolver->generatedContentDataAttributes($element) as $name ) {
                    $generatedContentAttributes .= ' ' . $name . '="' . htmlspecialchars($element->getAttribute($name), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
                }
                $attrs = array(
                    'content' => '<mark style="' . htmlspecialchars($this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' . $generatedContentAttributes . '>' . $content . '</mark>',
                );
                if ( 'none' === CssValueInspector::declared($declarations, 'display') ) {
                    $attrs['className'] = SourceBlockAttributeProjector::HIDDEN_RICH_TEXT_MARKER_CLASS;
                }
                return ConversionOutcome::handled($this->createBlock->createBlock('core/paragraph', $attrs, array(), $element));
            }
        }

        $dynamicText = $this->context->dynamicTextContent($element);
        if ( null !== $dynamicText ) {
            return ConversionOutcome::handled($this->createBlock->createBlock('core/paragraph', array_merge($this->styleResolver->presentationAttributes($element), array( 'content' => $this->runtime->escapeHtml($dynamicText) )), array(), $element));
        }

        // Generated icon text is absent from textContent. Offer its source
        // markup to the same RichText mark lowering used for icons in text,
        // before the empty-inline omission path can discard it.
        if ('' === trim($element->textContent ?? '') && 0 === $element->childElementCount && $this->styleResolver->typography()->hasBeforeFontGlyph($element)) {
            $carrier = $element->cloneNode(true);
            $semanticMarkers = $this->context->hasAuthorSemanticMarker($element) ? $this->context->semanticMarkers($element) : array();
            if ( array() !== $semanticMarkers ) {
                // Author rules reach this element through its semantic marker,
                // its box and the glyph pseudo-element included, so the mark
                // carries that marker and answers the projected cascade.
                $carrier->setAttribute('class', SourceDom::mergeClassNames($carrier->getAttribute('class'), ...$semanticMarkers));
            } else {
                $declarations = $this->richTextMaterializer->inlineVisualDeclarations($element);
                // Pseudo typography no longer matches the lowered mark. Carry
                // only glyph typography, not content or a second pseudo box.
                $declarations = array_merge($declarations, array_intersect_key(
                    $this->styleResolver->beforePseudoDeclarations($element),
                    array_flip(array( 'font-family', 'font-size', 'font-style', 'font-weight', 'font-variant', 'font-stretch', 'line-height', 'letter-spacing', 'word-spacing', 'text-transform' ))
                ));
                $declarations['font-family'] = (string) $this->styleResolver->typography()->beforeFontGlyphFamily($element);
                $carrier->setAttribute('style', $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations));
            }
            $content = SourceDom::outerHtml($carrier);
            if ($this->richTextMaterializer->requiresHtmlFallbackForElement($element, $content)) {
                $fallbacks[] = \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\FallbackDiagnostic::build(array(
                    'type' => 'html',
                    'reason' => 'icon_font_glyph_unrepresentable',
                    'diagnostic_code' => 'icon_font_glyph_unrepresentable',
                    'message' => 'A generated font glyph could not be represented as editable RichText; its source HTML was preserved.',
                    'source_format' => 'html',
                    'tag' => $tagName,
                    'selector' => SourceDom::elementSelector($element),
                    'attributes' => SourceDom::htmlAttributes($element),
                ));
                return ConversionOutcome::handled($this->createBlock->htmlPreservationBlock($element));
            }
            return ConversionOutcome::handled($this->sourceElementParagraph($element, $content, true));
        }

        $content = SourceDom::outerHtml($element);
        if ( ! $this->runtime->hasVisibleText($content) ) {
            $children = $this->context->convertChildren($element, $fallbacks);
            if ( 1 === count($children) && array() === $this->styleResolver->presentationAttributes($element) ) {
                return ConversionOutcome::handled($children[0]);
            }
            if ( array() !== $children ) {
                return ConversionOutcome::handled($this->group($element, $children));
            }
            $fragmentId = SourceDom::namedFragmentTargetId($element);
            if ( '' !== $fragmentId
                && SourceDom::documentReferencesFragmentId($element, $fragmentId)
                && ! SourceDom::documentHasOtherFragmentTarget($element, $fragmentId) ) {
                $attributes = $this->styleResolver->presentationAttributes($element);
                $attributes['anchor'] = $fragmentId;
                return ConversionOutcome::handled($this->createBlock->createBlock('core/group', $attributes, array(), $element));
            }
            if ( $this->context->shouldPreserveEmptyVisualElement($element) ) {
                return ConversionOutcome::handled($this->context->emptyVisualSpacerBlock($element));
            }
            return ConversionOutcome::handled(null);
        }

        return ConversionOutcome::handled($this->sourceElementParagraph($element, $content));
    }

    /**
     * A paragraph whose rich text is the element's own markup.
     *
     * @return array<string, mixed>
     */
    private function sourceElementParagraph(DOMElement $element, string $content, bool $retainAlignment = false): array
    {
        $listItem = SourceDom::ancestorElement($element, 'li');
        $sourceElement = $this->richTextMaterializer->hasStructuralHtml($content)
            || 0 < $element->getElementsByTagName('svg')->length
            || ($listItem instanceof DOMElement && $this->context->isStructuralListItem($listItem))
            ? $element
            : null;
        $attrs = array('content' => $content);
        if (null === $sourceElement) {
            $attrs = array_merge($this->sourceAttributes->syntheticInlineParagraphAttributes($element), $attrs);
            if ($this->isBlockifiedInlineItem($element)) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), SourceBlockAttributeProjector::SYNTHETIC_BLOCKIFIED_ITEM_CLASS);
            }
        }
        if ($retainAlignment) {
            $presentation = $this->styleResolver->presentationAttributes($element);
            // The glyph sits in its parent's line box, so the alignment it
            // inherits is what positions it once the wrappers are gone.
            $textAlign = $presentation['style']['typography']['textAlign'] ?? $this->styleResolver->typography()->inheritedTextAlignmentDeclaration($element);
            if ('' !== $textAlign) {
                $attrs['style']['typography']['textAlign'] = $textAlign;
            }
        }
        $paragraph = $this->createBlock->createBlock('core/paragraph', $attrs, array(), $sourceElement);
        // A synthetic paragraph registers no source, but still stands for this
        // one element: a finding may bind it by the element's selector.
        if (null === $sourceElement && is_array($paragraph)) $paragraph['_source_anchor_selector'] = SourceDom::elementSelector($element);
        return $paragraph;
    }

    /**
     * An inline element (not a link, which has its own marker) that a flex or
     * grid parent blockifies at every viewport.
     *
     * In the source that element is the item, and its own font sets its line
     * box. Lowered, the carrier paragraph is the item and the element stays
     * inline inside it, so the carrier's inherited font adds its strut to the
     * line. A smaller element (`.footer small{font-size:.75rem}`) then sits
     * lower in a taller line. The carrier marker restores the element's block
     * box, so its line box is its own again.
     */
    private function isBlockifiedInlineItem(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( 'a' === strtolower($element->tagName) || ! $parent instanceof DOMElement ) {
            return false;
        }

        return $this->displaysOnlyAtAnyViewport($element, array( '', 'inline' ))
            && $this->displaysOnlyAtAnyViewport($parent, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ));
    }

    /** @param list<string> $allowed Display values the element may take, '' standing for undeclared. */
    private function displaysOnlyAtAnyViewport(DOMElement $element, array $allowed): bool
    {
        $displays = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'display' ))['display'] ?? array();
        $displays[] = (string) ($this->styleResolver->structuralPresentationDeclarations($element)['display'] ?? '');
        foreach ( $displays as $display ) {
            if ( ! in_array(CssValueInspector::comparable((string) $display), $allowed, true) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * An inline box in block flow is never a containing block, and it
     * generates no box around block-level children: a child's `height:100%`
     * resolves against the nearest block ancestor beyond it. The group that
     * replaces it would be an auto-height block in between, so it stays
     * box-transparent unless the source gives the inline its own geometry
     * or paint, which a box-transparent group could not carry.
     */
    private function generatesNoBoxAroundFlowContent(DOMElement $element): bool
    {
        $participation = LayoutParticipation::resolve($element, $this->styleResolver);
        if ( ! $participation->isInline() || 'inline' !== $participation->sourceDisplay ) {
            return false;
        }
        foreach ( $this->styleResolver->resolvedSourceStateDeclarations($element) as $property => $value ) {
            $property = strtolower((string) $property);
            $value = CssValueInspector::comparable((string) $value);
            if ( 'position' === $property && ! in_array($value, array( '', 'static' ), true) ) return false;
            if ( in_array($property, array( 'transform', 'filter', 'opacity', 'isolation', 'z-index', 'contain' ), true) && ! in_array($value, array( '', 'none', 'auto', '1', 'normal' ), true) ) return false;
            if ( 1 === preg_match('/^(?:padding|margin|border|background|outline|box-shadow)/', $property) && ! in_array($value, array( '', '0', '0px', 'none', 'transparent', 'initial' ), true) ) return false;
        }
        return true;
    }

    private function hasStructuralButtonDescendant(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('button') as $button ) {
            if ( $button instanceof DOMElement && $this->richTextMaterializer->hasStructuralHtml(SourceDom::innerHtml($button)) ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, array<string, mixed>> $children @return array<string, mixed> */
    private function group(DOMElement $element, array $children): array
    {
        return $this->createBlock->createBlock('core/group', $this->styleResolver->presentationAttributes($element), $children, $element);
    }
}
