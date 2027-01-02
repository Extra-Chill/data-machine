<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormDispatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormFieldFrame;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\UserAgentMarginBox;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\InlineContentElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\LinkWrapperPropagator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextLanguageDirection;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use DOMElement;
use Automattic\BlocksEngine\PhpTransformer\Support\FillImageFigureCss;

/** Projects source identities and structural carriers onto canonical block attributes. */
final class SourceBlockAttributeProjector
{
    public const SYNTHETIC_PARAGRAPH_CLASS = 'blocks-engine-synthetic-paragraph';
    /**
     * A heading element core saves for a source control that was not a
     * heading (a `<summary>` lowered to core/accordion-heading). Author type
     * selectors for its tag never matched that control, so they are projected
     * to exclude it (AuthorSelectorProjector::rewriteSourceTagTypes()).
     */
    public const SYNTHETIC_HEADING_CLASS = 'blocks-engine-synthetic-heading';
    /** A synthetic paragraph that is itself a lowered block-level source box, not a transparent carrier. */
    public const SOURCE_BOX_PARAGRAPH_CLASS = 'blocks-engine-source-box-paragraph';
    /** A synthetic link paragraph that keeps an inline box, so the editor can focus its RichText root. */
    public const INLINE_ANCHOR_CARRIER_CLASS = 'blocks-engine-inline-anchor-carrier';
    public const SYNTHETIC_SVG_PARAGRAPH_CLASS = 'blocks-engine-synthetic-svg-paragraph';
    /**
     * A synthetic paragraph whose RichText keeps its source item (a classed
     * link) with the same classes. The paragraph shares those classes only for
     * sibling matching; the retained element is the item's one box.
     */
    public const RETAINED_ITEM_CARRIER_CLASS = 'blocks-engine-retained-item';
    public const HIDDEN_RICH_TEXT_MARKER_CLASS = 'blocks-engine-hidden-richtext-marker';
    public const SYNTHETIC_ANCHOR_UNDECORATED_CLASS = 'blocks-engine-synthetic-anchor-undecorated';
    public const SYNTHETIC_ANCHOR_BLOCK_DISPLAY_CLASS = 'blocks-engine-synthetic-anchor-block-display';
    /** A synthetic paragraph whose RichText root element was an inline flex/grid item the parent blockified. */
    public const SYNTHETIC_BLOCKIFIED_ITEM_CLASS = 'blocks-engine-synthetic-blockified-item';
    /** A blockified item whose RichText keeps the element's own tag (`<small>`): that element is the flex/grid item. */
    public const KEPT_TAG_ITEM_CLASS = 'blocks-engine-kept-tag-item';
    /** A synthetic paragraph whose RichText root element a flex/grid parent places out of flow; it adds no item of its own. */
    public const SYNTHETIC_OUT_OF_FLOW_ITEM_CLASS = 'blocks-engine-synthetic-out-of-flow-item';
    /** RichText content wrapped in a link propagated from an enclosing card anchor. */
    public const PROPAGATED_LINK_CLASS = 'blocks-engine-propagated-link';
    public const PROPAGATED_LINK_COLOR_CLASS = 'blocks-engine-propagated-link-color';
    public const PROPAGATED_LINK_FONT_WEIGHT_CLASS = 'blocks-engine-propagated-link-font-weight';
    /**
     * The inherited text properties a link pushed into a RichText block must
     * take from its host instead of from generic link rules, and the class that
     * marks the host block for each.
     */
    public const PROPAGATED_LINK_INHERITED_PROPERTY_CLASSES = array(
        'color'       => self::PROPAGATED_LINK_COLOR_CLASS,
        'font-weight' => self::PROPAGATED_LINK_FONT_WEIGHT_CLASS,
    );
    /**
     * Boxes a block writes onto the inner element its source control becomes
     * (core/button pads its link: `spacing.__experimentalSkipSerialization`),
     * where the theme's element padding applies unless the attribute zeroes it.
     */
    private const INNER_SERIALIZED_BOXES = array(
        'padding' => array('core/button'),
    );
    public const SYNTHETIC_IMAGE_FIGURE_CLASS = 'blocks-engine-synthetic-image-figure';

    /** A synthetic image figure that is a source wrapper's own box (a `<picture>`), whose `::before`/`::after` the source renders. */
    public const GENERATED_CONTENT_IMAGE_HOST_CLASS = 'blocks-engine-generated-content-image-host';
    public const SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS = 'blocks-engine-synthetic-flex-image-figure';
    public const AUTHOR_MAX_WIDTH_IMAGE_CLASS = 'blocks-engine-author-max-width-image';
    public const SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS = 'blocks-engine-synthetic-image-figure-inline';
    /**
     * A transparent figure that only keeps an ordinary inline image's line-box
     * strut. Unlike the inline carrier it owns no source positioning.
     */
    public const SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS = 'blocks-engine-synthetic-image-figure-strut';
    /** Figures that generate no box, so the source's own container sizes the image. */
    public const TRANSPARENT_IMAGE_FIGURE_CLASSES = array(self::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS, self::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS, self::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS);
    public const INLINE_IMAGE_LEAF_CLASS = 'blocks-engine-inline-image-leaf';
    public const BASELINE_IMAGE_LEAF_CLASS = 'blocks-engine-baseline-image-leaf';
    public const INLINE_IMAGE_LINK_CLASS = 'blocks-engine-inline-image-link';
    public const SYNTHETIC_IMAGE_GAP_CLASS = 'blocks-engine-synthetic-image-gap';
    /** An inline image whose following text lost its leading space to its own paragraph. */
    public const SYNTHETIC_TEXT_GAP_CLASS = 'blocks-engine-synthetic-text-gap';
    /** An image unwrapped from a paragraph whose line box it sized in the source. */
    public const PARAGRAPH_LINE_BOX_IMAGE_FIGURE_CLASS = 'blocks-engine-paragraph-line-box-image';
    /** A line-box figure whose source wrapper filled its container, whatever size the image on its line has. */
    public const LINE_WIDTH_IMAGE_FIGURE_CLASS = 'blocks-engine-line-width-image';
    public const SYNTHETIC_FILL_IMAGE_FIGURE_CLASS = FillImageFigureCss::FIGURE_CLASS;
    /** A fill image whose author `position` is `!important`, which a plain editor in-flow rule cannot reset. */
    public const IMPORTANT_POSITION_FILL_IMAGE_FIGURE_CLASS = 'blocks-engine-important-position-fill-image';
    /**
     * A figure lowered from the source's ratio frame around an image pinned
     * out of flow inside it: the figure, not the image, owns that ratio box.
     */
    public const RATIO_FRAME_IMAGE_FIGURE_CLASS = 'blocks-engine-ratio-frame-image-figure';
    /** The figure around a link that is its image's containing block; the image stays positioned inside the link. */
    public const LINK_POSITIONED_IMAGE_FIGURE_CLASS = 'blocks-engine-link-positioned-image';
    public const LAYER_FILL_IMAGE_FIGURE_CLASS = 'blocks-engine-layer-fill-image';
    /**
     * A fill image whose figure took the place of the paint-free positioned
     * layer it filled: the figure is that layer's box, not an image inside it.
     */
    public const FILL_LAYER_IMAGE_FIGURE_CLASS = 'blocks-engine-fill-layer-image';
    /** A fill image a later absolutely positioned sibling layer paints over. */
    public const COVERED_FILL_IMAGE_FIGURE_CLASS = 'blocks-engine-covered-fill-image';
    /** A positioned sibling layer whose box covers an earlier fill image's whole box. */
    public const IMAGE_COVERING_LAYER_CLASS = 'blocks-engine-image-covering-layer';
    /** A layout layer stacked over an earlier image: the canvas lets clicks through its empty area. */
    public const IMAGE_OVERLAY_LAYER_CLASS = 'blocks-engine-image-overlay-layer';
    /** A container inside such a layer whose own opaque color hides the image, so it keeps its clicks. */
    public const IMAGE_OVERLAY_PANEL_CLASS = 'blocks-engine-image-overlay-panel';
    /** A layer the source pins to the viewport's bottom edge, which the canvas shows in flow. */
    public const BOTTOM_PINNED_LAYER_CLASS = 'blocks-engine-bottom-pinned-layer';
    /** An unpositioned wrapper of nothing but absolute layers, which an element around it contains. */
    public const LAYER_WRAPPER_CLASS = 'blocks-engine-layer-wrapper';
    /** The editable label of a native control whose source width fills its containing block. */
    public const FULL_WIDTH_CONTROL_LABEL_CLASS = 'blocks-engine-full-width-control-label';
    public const EDITOR_IMAGE_BACKDROP_CLASS = 'blocks-engine-editor-image-backdrop';
    /** An out-of-flow image its author stacked behind the later in-flow content of its parent. */
    public const BEHIND_CONTENT_IMAGE_FIGURE_CLASS = 'blocks-engine-behind-content-image';
    /** A floated image with in-flow content beside it, which the editor canvas would lay over it. */
    public const FLOATED_BESIDE_CONTENT_IMAGE_FIGURE_CLASS = 'blocks-engine-floated-beside-content-image';
    public const SYNTHETIC_FILL_VIDEO_FIGURE_CLASS = 'blocks-engine-synthetic-video-figure-fill';
    /** A core/video figure that took over the source video's authored aspect-ratio box. */
    public const SYNTHETIC_RATIO_VIDEO_FIGURE_CLASS = 'blocks-engine-synthetic-video-figure-ratio';
    /** A core/video figure around a source <video> whose media alone sizes its height. */
    public const SYNTHETIC_AUTO_VIDEO_FIGURE_CLASS = 'blocks-engine-synthetic-video-figure-auto';
    /** An auto video figure whose source <video> sat on a text line, on the baseline. */
    public const SYNTHETIC_LINE_VIDEO_FIGURE_CLASS = 'blocks-engine-synthetic-video-figure-line';
    public const SYNTHETIC_EMBED_FIGURE_CLASS = 'blocks-engine-synthetic-embed-figure';
    /** A core/embed whose source frame covered its positioned containing block. */
    public const FILL_EMBED_FIGURE_CLASS = 'blocks-engine-fill-embed-figure';
    /** A core/embed of a frame no oEmbed provider serves that has no height of its own in pixels: a rule or its container gives it one. */
    public const SIZED_FRAME_EMBED_CLASS = 'blocks-engine-sized-frame-embed';
    /** A core/embed under inherited whitespace preservation its wrapper must not apply. */
    public const EMBED_NORMAL_WHITESPACE_CLASS = 'blocks-engine-embed-normal-whitespace';
    public const CSS_OWNED_INLINE_FLOW_CLASS = 'blocks-engine-css-owned-inline-flow';
    public const CSS_OWNED_LAYOUT_ITEM_CLASS = 'blocks-engine-css-owned-layout-item';
    public const LAYOUT_NEUTRAL_BUTTONS_CLASS = 'blocks-engine-layout-neutral-buttons';
    public const BUTTONS_LINE_BOX_CLASS = 'blocks-engine-buttons-line-box';
    /** A group standing in for an inline wrapper around flow content; it generates no box. */
    public const INLINE_FLOW_WRAPPER_CLASS = 'blocks-engine-inline-flow-wrapper';
    /** A group standing in for a coloured inline wrapper around images; it stays an inline box. */
    public const INLINE_PAINT_WRAPPER_CLASS = 'blocks-engine-inline-paint-wrapper';
    public const LAYOUT_NEUTRAL_BUTTON_CLASS = 'blocks-engine-layout-child-button';
    /** What core's `elements.button` style sets, apart from the text decoration. */
    private const CORE_BUTTON_ELEMENT_PROPERTIES = array(
        'color', 'background', 'background-color', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-width',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'font', 'font-size', 'font-family', 'font-style', 'font-weight', 'letter-spacing', 'text-transform', 'line-height',
    );

    /** What an element may declare, at any viewport, and still flow inline with its siblings. */
    private const INLINE_FLOW_DECLARATIONS = array( 'display' => array( '', 'inline' ), 'float' => array( '', 'none' ), 'position' => array( '', 'static', 'relative' ) );
    private const SYNTHETIC_HEADER_ANCHOR_CLASS_PREFIX = 'blocks-engine-synthetic-header-anchor-';
    private const EDITOR_CARRIER_BOX_CLASS_PREFIX = 'blocks-engine-editor-carrier-box-';
    /** What places a flex or grid item in its container, rather than inside its own box. */
    private const ITEM_PLACEMENT_PROPERTIES = array( 'order', 'align-self', 'justify-self', 'place-self', 'flex', 'flex-grow', 'flex-shrink', 'flex-basis', 'grid-area', 'grid-row', 'grid-row-start', 'grid-row-end', 'grid-column', 'grid-column-start', 'grid-column-end' );

    /**
     * Markers that record a fact about the ORIGINAL source which the block's
     * saved tag cannot express: a `<p>` that was synthesized around inline
     * content, or a `<figure>` synthesized around a bare image. Re-ingested
     * transformer output has only the saved tag, so the marker is the one
     * piece of evidence left; re-deriving it for the same block keeps a
     * transform of the engine's own saved markup a fixed point. Every other
     * engine class is re-derived from structure, never carried.
     */
    private const SELF_DESCRIBING_MARKERS = array(
        'core/group'     => array('blocks-engine-stretched-link', UserAgentMarginBox::FIGURE_CLASS, UserAgentMarginBox::DESCRIPTION_LIST_CLASS),
        'core/paragraph' => array(
            self::SYNTHETIC_PARAGRAPH_CLASS,
            self::SOURCE_BOX_PARAGRAPH_CLASS,
            self::SYNTHETIC_SVG_PARAGRAPH_CLASS,
            self::RETAINED_ITEM_CARRIER_CLASS,
            'blocks-engine-stretched-link-carrier',
            self::SYNTHETIC_ANCHOR_UNDECORATED_CLASS,
            self::SYNTHETIC_ANCHOR_BLOCK_DISPLAY_CLASS,
            self::SYNTHETIC_BLOCKIFIED_ITEM_CLASS,
            self::KEPT_TAG_ITEM_CLASS,
            self::SYNTHETIC_OUT_OF_FLOW_ITEM_CLASS,
            self::PROPAGATED_LINK_CLASS,
            self::PROPAGATED_LINK_COLOR_CLASS,
            self::PROPAGATED_LINK_FONT_WEIGHT_CLASS,
        ),
        'core/heading'   => array(
            self::SYNTHETIC_HEADING_CLASS,
            self::SYNTHETIC_PARAGRAPH_CLASS,
            self::SOURCE_BOX_PARAGRAPH_CLASS,
            FormFieldFrame::PARAGRAPH_CLASS,
            'blocks-engine-stretched-link-carrier',
            self::SYNTHETIC_ANCHOR_UNDECORATED_CLASS,
            self::PROPAGATED_LINK_CLASS,
            self::PROPAGATED_LINK_COLOR_CLASS,
            self::PROPAGATED_LINK_FONT_WEIGHT_CLASS,
        ),
        'core/accordion-heading' => array(self::SYNTHETIC_HEADING_CLASS),
        'core/video'     => array(self::SYNTHETIC_FILL_VIDEO_FIGURE_CLASS, self::SYNTHETIC_RATIO_VIDEO_FIGURE_CLASS, self::SYNTHETIC_AUTO_VIDEO_FIGURE_CLASS, self::SYNTHETIC_LINE_VIDEO_FIGURE_CLASS),
        'core/gallery'   => array(UserAgentMarginBox::PLAIN_GALLERY_CLASS),
        'core/image'     => array(
            self::SYNTHETIC_IMAGE_FIGURE_CLASS,
            self::GENERATED_CONTENT_IMAGE_HOST_CLASS,
            self::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS,
            self::AUTHOR_MAX_WIDTH_IMAGE_CLASS,
            self::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS,
            self::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS,
            self::SYNTHETIC_FILL_IMAGE_FIGURE_CLASS,
            self::IMPORTANT_POSITION_FILL_IMAGE_FIGURE_CLASS,
            self::RATIO_FRAME_IMAGE_FIGURE_CLASS,
            self::LAYER_FILL_IMAGE_FIGURE_CLASS,
            self::FILL_LAYER_IMAGE_FIGURE_CLASS,
            self::COVERED_FILL_IMAGE_FIGURE_CLASS,
            self::BEHIND_CONTENT_IMAGE_FIGURE_CLASS,
            self::FLOATED_BESIDE_CONTENT_IMAGE_FIGURE_CLASS,
            self::SYNTHETIC_IMAGE_GAP_CLASS,
            self::SYNTHETIC_TEXT_GAP_CLASS,
            self::PARAGRAPH_LINE_BOX_IMAGE_FIGURE_CLASS,
            UserAgentMarginBox::PARAGRAPH_IMAGE_CLASS,
            UserAgentMarginBox::FIGURE_CLASS,
            self::LINE_WIDTH_IMAGE_FIGURE_CLASS,
        ),
    );

    /**
     * Content-addressed markers whose payload (generated CSS for presentation
     * the saved markup no longer carries) cannot be recomputed from the saved
     * block. The disclosure toggle's source presentation is projected into
     * the stylesheet under this marker and removed from the toggle itself.
     */
    private const SELF_DESCRIBING_MARKER_PREFIXES = array(
        'core/accordion-heading' => array( 'blocks-engine-accordion-toggle-' ),
    );

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly GeneratedBlockStyleProjector $generatedStyleProjector
    ) {}

    /**
     * @param array<string, mixed>              $attrs
     * @param array<int, array<string, mixed>> $innerBlocks
     * @return array<string, mixed>
     */
    public function project(
        string $name,
        array $attrs,
        array $innerBlocks,
        DOMElement $sourceElement,
        DOMElement $logicalSourceElement,
        SourceBlockAttributeProjectionFacts $facts,
        SourceBlockAttributeProjectionContext $context
    ): array {
        $sourceTagName = strtolower($sourceElement->tagName);
        $attrs = $this->withHostRenderedFormIdentity($name, $attrs, $sourceElement, $context);
        $attrs = $this->withSyntheticImageFigureClasses($name, $attrs, $sourceElement, $sourceTagName, $facts);
        $attrs = $this->withImageCoveringLayerClass($attrs, $sourceElement);
        $attrs = $this->withEditorLayerClasses($name, $attrs, $sourceElement);
        $attrs = $this->withBehindContentImageClass($name, $attrs, $sourceElement);
        $attrs = $this->withFloatedBesideContentImageClass($name, $attrs, $sourceElement);
        if ('core/group' === $name && 'div' === $sourceTagName
            && null !== SourceDom::documentVariantRoot($sourceElement)
            && $this->isImageBackdrop($sourceElement)) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::EDITOR_IMAGE_BACKDROP_CLASS);
        }
        $attrs = $this->withInlineImageAlignment($name, $attrs, $innerBlocks, $sourceElement);
        $attrs = $this->withVideoSizeHints($name, $attrs, $sourceElement, $sourceTagName, $context);
        $attrs = $this->withInlineParagraphCarrierClasses($name, $attrs, $sourceElement, $sourceTagName, $facts, $context);
        $attrs = $this->withSelfDescribingMarkers($name, $attrs, $sourceElement);
        if ('core/group' === $name && $facts->isInlineSourceElement
            && 'inherit' === ($innerBlocks[0]['attrs']['style']['typography']['fontSize'] ?? null)
            && str_contains((string) ($innerBlocks[0]['attrs']['className'] ?? ''), self::SYNTHETIC_PARAGRAPH_CLASS)) {
            // The group owns the source wrapper's selector and typography;
            // it is no longer an inline RichText/layout carrier.
            $context->selectorProjections->adoptAsSemanticBlock($sourceElement->getNodePath() ?? '');
        }
        $attrs = $this->withSourceProjectionClassName($name, $attrs, $sourceElement, $sourceTagName, $facts, $context);
        $attrs = $this->withLayoutCarrierClasses($name, $attrs, $innerBlocks, $sourceElement, $facts, $context);

        $attrs = $this->projectButtonAttributes($name, $attrs, $sourceElement, $logicalSourceElement, $facts, $context);
        $attrs = $this->generatedStyleProjector->applyDeclaredBlockSupport(
            $name,
            $attrs,
            $sourceElement,
            $context->generatedStyles,
            $facts->preserveGeneratedStyle
        );
        // This is behavior identity, not an authored styling class. It must
        // survive the styling resolver's pruning of unused source classes.
        $collectionMarker = SourceDom::attr($sourceElement, 'data-blocks-engine-collection-item-marker');
        if (1 === preg_match('/^blocks-engine-collection-item-[a-f0-9]{16}-[0-9]{1,3}$/', $collectionMarker)) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $collectionMarker);
        }
        $attrs = $this->withoutDuplicatedButtonLabelColor($name, $attrs, $sourceElement, $logicalSourceElement);

        if ( 'core/group' === $name && !isset($attrs['metadata']['blocksEngineControlBox'])
            && in_array($sourceTagName, array('button', 'input', 'select', 'textarea', 'fieldset', 'optgroup', 'option'), true)
            && $sourceElement->hasAttribute('disabled') ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), NativeButtonChrome::LOWERED_DISABLED_CLASS . '-' . $sourceTagName);
        }
        $attrs = $this->withGroupSourceSemantics($name, $attrs, $sourceElement, $context);
        $attrs = $this->withContainerOwnedLinkColor($name, $attrs, $sourceElement, $sourceTagName, $facts, $context);
        $attrs = $this->withSocialAnchorIdentity($name, $attrs, $sourceElement, $sourceTagName, $context);
        $attrs = $this->withGlobalZeroBoxes($name, $attrs, $sourceElement, $context);
        // An inline source element's own lang/dir already rides in the
        // RichText it is part of; only the text element's own box adds it.
        if ( ! $facts->isInlineSourceElement ) {
            $attrs = RichTextLanguageDirection::apply($name, $attrs, $sourceElement);
        }
        return ( new EditorListViewContainerNamer() )->apply($name, $attrs, $sourceElement);
    }

    /**
     * A preserved form has no block wrapper: its identity classes go into its own markup.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withHostRenderedFormIdentity(string $name, array $attrs, DOMElement $sourceElement, SourceBlockAttributeProjectionContext $context): array
    {
        if ( 'core/html' === $name && array() !== FormDispatcher::hostRenderedClasses($sourceElement) ) {
            // Preserved forms have no block wrapper: identity must live in
            // their actual markup, not the ignored core/html className.
            $attrs['content'] = SourceDom::safeFallbackHtml(
                $sourceElement,
                $context->selectorProjections->tagMarkers(),
                fn (DOMElement $element): array => SourceDom::tokens($this->sourceProjectionClassName($element, $context, SourceDom::attr($element, 'class')))
            );
        }
        return $attrs;
    }

    /**
     * Box classes for the figure core/image synthesizes around a bare source image.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withSyntheticImageFigureClasses(string $name, array $attrs, DOMElement $sourceElement, string $sourceTagName, SourceBlockAttributeProjectionFacts $facts): array
    {
        if ( 'core/image' === $name && 'figure' !== $sourceTagName ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SYNTHETIC_IMAGE_FIGURE_CLASS);
            // A non-figure source wrapper can itself become core/image's
            // figure. It still owns a real source box (and may establish the
            // positioned image's containing block). Only a bare replaced leaf
            // needs a layout-transparent figure; wrapper boxes must survive.
            if ( ! in_array($sourceTagName, array( 'img', 'svg' ), true) ) {
                if ( $this->styleResolver->mayGeneratePseudoElementBox($sourceElement) ) {
                    $attrs['className'] = SourceDom::mergeClassNames((string) $attrs['className'], self::GENERATED_CONTENT_IMAGE_HOST_CLASS);
                }
                return $attrs;
            }
            if ($this->sourceImageIsFlexOrGridItem($sourceElement)) {
                $attrs['className'] = SourceDom::mergeClassNames(
                    (string) ($attrs['className'] ?? ''),
                    self::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS,
                    $this->styleResolver->imageBox()->syntheticFlexImageBoxClassName($sourceElement)
                );
            } elseif ('' !== (string) ($attrs['href'] ?? '') && $this->sourceImageLinkIsFlexOrGridItem($sourceElement)) {
                // The link core/image re-emits around the image was the item.
                // A figure box would put it on a line instead, adding the strut
                // below an inline-level link that a blockified item never had.
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS);
            }
            // The source image was inline content that its parent aligned. A
            // synthesized figure is a block box that fills the line instead,
            // so the alignment has nothing left to move.
            if ( $facts->syntheticImageFigureFollowsInlineFlow || $facts->syntheticImageFigureKeepsLineStrut ) {
                $attrs['className'] = SourceDom::mergeClassNames(
                    (string) ($attrs['className'] ?? ''),
                    $facts->syntheticImageFigureFollowsInlineFlow ? self::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS : self::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS,
                    $facts->syntheticImageFigureFollowsInlineFlow && $facts->syntheticImageFigureKeepsLineStrut ? self::BASELINE_IMAGE_LEAF_CLASS : ''
                );
                if ( $this->hasCollapsedImageGap($sourceElement) ) {
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SYNTHETIC_IMAGE_GAP_CLASS);
                }
                if ( $this->hasCollapsedTextGap($sourceElement) ) {
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SYNTHETIC_TEXT_GAP_CLASS);
                }
            } elseif ( ! in_array(self::LINK_POSITIONED_IMAGE_FIGURE_CLASS, SourceDom::tokens((string) $attrs['className']), true) && $this->sourceImageFillsParent($sourceElement) ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SYNTHETIC_FILL_IMAGE_FIGURE_CLASS);
                // Keep the existing transport marker for byte-stable saved
                // markup. The canvas no longer resets important positioning.
                if ( array( 0, 0, 0 ) !== $this->styleResolver->authorImportantDeclarationSpecificity($sourceElement, array( 'position' )) ) {
                    $attrs['className'] = SourceDom::mergeClassNames((string) $attrs['className'], self::IMPORTANT_POSITION_FILL_IMAGE_FIGURE_CLASS);
                }
                $parent = $sourceElement->parentNode;
                // A figure that is the layer itself has no separate host or
                // positioned sibling later in its own box.
                if ( $parent instanceof DOMElement && ! in_array(self::FILL_LAYER_IMAGE_FIGURE_CLASS, SourceDom::tokens((string) ($attrs['className'] ?? '')), true) ) {
                    $position = CssValueInspector::comparable((string) ($this->styleResolver->structuralPresentationDeclarations($parent)['position'] ?? ''));
                    if ( in_array($position, array( 'absolute', 'fixed' ), true) ) {
                        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::LAYER_FILL_IMAGE_FIGURE_CLASS);
                    } elseif ( $this->laterSiblingIsPositionedLayer($sourceElement) ) {
                        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::COVERED_FILL_IMAGE_FIGURE_CLASS);
                    }
                }
            }
            if ( array() !== array_intersect(self::TRANSPARENT_IMAGE_FIGURE_CLASSES, SourceDom::tokens((string) $attrs['className']))
                && (isset($this->styleResolver->imageBox()->imageShapeDeclarations($sourceElement)['max-width'])
                    || $this->styleResolver->imageBox()->imageAxisVariesByViewport($sourceElement, 'max-width')) ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) $attrs['className'], self::AUTHOR_MAX_WIDTH_IMAGE_CLASS);
            }
        }
        return $attrs;
    }

    /**
     * A group keeps the text alignment its inline image figure's source line had.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withInlineImageAlignment(string $name, array $attrs, array $innerBlocks, DOMElement $sourceElement): array
    {
        // A transparent image figure still participates in the source parent's
        // line. Unlike RichText leaves it cannot own text alignment, so keep
        // the parent's inline declaration on the group that already exists.
        if ( 'core/group' === $name ) {
            foreach ( $innerBlocks as $child ) {
                if ( 'core/image' === ($child['blockName'] ?? '')
                    && in_array(self::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS, SourceDom::tokens((string) ($child['attrs']['className'] ?? '')), true) ) {
                    $attrs['className'] = SourceDom::mergeClassNames(
                        (string) ($attrs['className'] ?? ''),
                        $this->styleResolver->inlineStyle()->inlineGeometryClassName($sourceElement, array(), array( 'text-align' ))
                    );
                    break;
                }
            }
        }
        return $attrs;
    }

    /**
     * Whether the source <video>'s own declarations fix its block size: an
     * aspect ratio, or a definite non-percentage height.
     *
     * @param array<string, string> $declarations
     */
    private function sizesVideoBlockAxis(array $declarations): bool
    {
        $aspectRatio = CssValueInspector::declared($declarations, 'aspect-ratio');
        if ( '' !== $aspectRatio && 'auto' !== $aspectRatio && ! in_array($aspectRatio, array( 'inherit', 'initial', 'unset', 'revert', 'revert-layer' ), true) ) {
            return true;
        }
        $height = CssValueInspector::declared($declarations, 'height');
        return 1 === preg_match('/^(?:\d*\.?\d+(?:px|r?em|vh|svh|lvh|dvh|vmin|vmax|ch|ex|lh|cm|mm|in|pt|pc|q)|(?:calc|clamp|min|max)\(.*\))$/', $height);
    }

    /**
     * Zero-specificity size hints for a video's HTML dimensions, and the class naming what sizes its figure.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withVideoSizeHints(string $name, array $attrs, DOMElement $sourceElement, string $sourceTagName, SourceBlockAttributeProjectionContext $context): array
    {
        if ( 'core/video' === $name && 'video' === $sourceTagName ) {
            // HTML dimensions are presentational hints, not core/video attrs.
            // Zero-specificity rules preserve their fallback role: authored
            // source CSS (including responsive sizing) must still win.
            $hints = '';
            foreach ( array( 'width', 'height' ) as $dimension ) {
                $value = trim($sourceElement->getAttribute($dimension));
                if ( preg_match('/^\d+$/', $value) ) {
                    $hints .= $dimension . ':' . $value . 'px;';
                }
            }
            if ( '' !== $hints ) {
                $marker = 'blocks-engine-video-size-' . substr(md5($hints), 0, 12);
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $marker);
                $rule = ':where(.' . $marker . '>video){' . $hints . '}';
                $width = trim($sourceElement->getAttribute('width'));
                $height = trim($sourceElement->getAttribute('height'));
                // Core styles video to width:100%;height:auto. Give its new
                // figure the intrinsic width and reserve the intrinsic ratio
                // before metadata loads, without overriding authored CSS.
                if ( preg_match('/^\d+$/', $width) ) {
                    $rule .= ':where(.' . $marker . '){width:' . $width . 'px;max-width:100%}';
                }
                if ( preg_match('/^[1-9]\d*$/', $width) && preg_match('/^[1-9]\d*$/', $height) ) {
                    $rule .= ':where(.' . $marker . '>video){aspect-ratio:auto ' . $width . '/' . $height . '}';
                }
                $context->generatedStyles->registerVideoSizeHint($marker, $rule);
            }
            $declarations = $this->styleResolver->resolvedPresentationDeclarations($sourceElement);
            if ( '100%' === CssValueInspector::declared($declarations, 'width')
                && '100%' === CssValueInspector::declared($declarations, 'height') ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SYNTHETIC_FILL_VIDEO_FIGURE_CLASS);
            } elseif ( $this->declaresAspectRatio($sourceElement) || $this->sizesVideoBlockAxis($declarations) ) {
                // The source box (`.aspect-video{aspect-ratio:16/9}` or a fixed
                // height) sized the <video> and letterboxed its frames.
                // Projected, it sizes the figure instead, so the video must
                // fill that box rather than take its intrinsic (often portrait)
                // ratio.
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SYNTHETIC_RATIO_VIDEO_FIGURE_CLASS);
            } else {
                $attrs['className'] = SourceDom::mergeClassNames(
                    (string) ($attrs['className'] ?? ''),
                    self::SYNTHETIC_AUTO_VIDEO_FIGURE_CLASS,
                    $this->sourceVideoSitsOnBaseline($sourceElement) ? self::SYNTHETIC_LINE_VIDEO_FIGURE_CLASS : ''
                );
            }
        }
        return $attrs;
    }

    /**
     * Whether the source <video> is inline content on its line's baseline at
     * every viewport, so the line keeps the descent below it. Any other
     * display, alignment, float or position leaves core's `middle` in place.
     */
    private function sourceVideoSitsOnBaseline(DOMElement $video): bool
    {
        if ( $this->styleResolver->imageBox()->imageIsFlexOrGridItem($video) ) {
            return false;
        }
        $inFlow = array(
            'display'        => array( 'inline', 'inline-block' ),
            'vertical-align' => array( 'baseline' ),
            'float'          => array( 'none' ),
            'position'       => array( 'static', 'relative' ),
        );
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($video, array_keys($inFlow)) as $property => $values ) {
            foreach ( $values as $value ) {
                if ( ! in_array(CssValueInspector::comparable(CssValueInspector::withoutImportant($value)), $inFlow[ $property ], true) ) {
                    return false;
                }
            }
        }

        return true;
    }

    private function declaresAspectRatio(DOMElement $element): bool
    {
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'aspect-ratio' )) as $values ) {
            foreach ( $values as $value ) {
                if ( 1 === preg_match('/\d/', CssValueInspector::withoutImportant($value)) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Carrier classes for a paragraph made from an inline source element.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withInlineParagraphCarrierClasses(string $name, array $attrs, DOMElement $sourceElement, string $sourceTagName, SourceBlockAttributeProjectionFacts $facts, SourceBlockAttributeProjectionContext $context): array
    {
        if ( 'core/paragraph' === $name && $facts->isInlineSourceElement ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SYNTHETIC_PARAGRAPH_CLASS);
            // Entrance links retain their own painted box and live classes.
            // A second paragraph box would add border/spacing and resize the
            // grid item even though the authored rules now reach the leaf.
            $carrierOwnsBox = ! ('a' === $sourceTagName && $sourceElement->hasAttribute(\Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence::VIEWPORT_ENTRANCE))
                && $this->styleResolver->sourceChildHasParentBoxStyling(
                    $sourceElement,
                    'a' === $sourceTagName && $this->isDirectChildOfAuthorOwnedLayout($sourceElement)
                );
            if ( $carrierOwnsBox ) {
                // The projected parent > child rule now addresses this carrier.
                // display:contents would discard its margin/paint/geometry.
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SOURCE_BOX_PARAGRAPH_CLASS);
            }
            // The carrier holds the wrapper's lifted alignment for a line it
            // fills alone. Boxless, that alignment would apply to no line box.
            $alignedLineBox = in_array($attrs['style']['typography']['textAlign'] ?? '', array( 'left', 'center', 'right' ), true)
                && $this->styleResolver->typography()->inheritedTextAlignmentNeedsLineBox($sourceElement);
            if ( $alignedLineBox ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SOURCE_BOX_PARAGRAPH_CLASS);
                if ( 'a' === $sourceTagName && ! $carrierOwnsBox ) {
                    // This box exists only to hold the alignment. The link
                    // keeps its classes and inline style, so it still draws
                    // its own border; a second one adds its width to the row.
                    unset($attrs['style']['border'], $attrs['borderColor']);
                    if ( array() === ($attrs['style'] ?? null) ) {
                        unset($attrs['style']);
                    }
                }
            }
            if ( 'a' === $sourceTagName && $this->sourceAnchorHasNoTextDecoration($sourceElement) ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SYNTHETIC_ANCHOR_UNDECORATED_CLASS);
            }
            if ( 'a' === $sourceTagName && $this->sourceAnchorResolvesToBlockDisplay($sourceElement) ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::SYNTHETIC_ANCHOR_BLOCK_DISPLAY_CLASS);
                if ( ! in_array(self::SOURCE_BOX_PARAGRAPH_CLASS, SourceDom::tokens((string) ($attrs['className'] ?? '')), true)
                    && $this->anchorStatesOnlyTextPresentation($sourceElement) ) {
                    // The flex/grid parent makes the blockified link its
                    // item. A link that paints and sizes no box of its own
                    // lays out the same with the carrier as that item, and,
                    // unlike display:contents, the carrier can take focus:
                    // the editor's links are click-through, so a boxless
                    // carrier left a click on the text to the group around it.
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::INLINE_ANCHOR_CARRIER_CLASS);
                }
            }
            if ( 'a' === $sourceTagName ) {
                $presentation = $this->styleResolver->structuralPresentationDeclarations($sourceElement);
                $display = CssValueInspector::comparable((string) ($presentation['display'] ?? ''));
                $float = CssValueInspector::comparable((string) ($presentation['float'] ?? ''));
                if ( ! $alignedLineBox
                    && in_array($display, array('', 'inline'), true)
                    && in_array($float, array('', 'none'), true)
                    && ! $this->isDirectChildOfAuthorOwnedLayout($sourceElement)
                    && $this->anchorPrecedesBlock($sourceElement) ) {
                    // A boxless RichText root cannot receive focus. In inline
                    // flow before a block, its fallback hitbox can overlap the
                    // following Group. An inline carrier preserves the source
                    // line without changing flex/grid or floating link layout.
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::INLINE_ANCHOR_CARRIER_CLASS);
                }
                $attrs = $this->withEditorCarrierBox($attrs, $sourceElement, $context->generatedStyles);
                $attrs = $this->withSyntheticHeaderAnchorCarrier($attrs, $sourceElement, $context->generatedStyles);
            }
        }
        return $attrs;
    }

    /**
     * Source classes that describe the block itself survive onto it.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withSelfDescribingMarkers(string $name, array $attrs, DOMElement $sourceElement): array
    {
        foreach ( self::SELF_DESCRIBING_MARKERS[ $name ] ?? array() as $marker ) {
            if ( SourceDom::hasClass($sourceElement, $marker) ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $marker);
            }
        }
        foreach ( self::SELF_DESCRIBING_MARKER_PREFIXES[ $name ] ?? array() as $prefix ) {
            foreach ( SourceDom::classNames($sourceElement) as $class ) {
                if ( str_starts_with($class, $prefix) ) {
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $class);
                }
            }
        }
        return $attrs;
    }

    /**
     * The source element's selector projection classes, on whichever box owns them.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withSourceProjectionClassName(string $name, array $attrs, DOMElement $sourceElement, string $sourceTagName, SourceBlockAttributeProjectionFacts $facts, SourceBlockAttributeProjectionContext $context): array
    {
        $baseClassName = (string) ($attrs['className'] ?? '');
        // A RichText marker is already the selector projection of this source
        // element. Its paragraph is only a validity carrier, not a second box.
        $richTextMarker = $context->selectorProjections->richTextMarker($sourceElement->getNodePath() ?? '');
        $contentOwnsProjection = 'core/paragraph' === $name && $facts->isInlineSourceElement
            && '' !== $richTextMarker
            && str_contains((string) ($attrs['content'] ?? ''), '--blocks-engine-richtext-marker:' . $richTextMarker);
        // NavigationPattern has split the source anchor from its LI already.
        // Later source projection must follow that ownership, not put the
        // anchor's attribute selectors back on the block's rendered LI.
        $navigationAnchorOwnsProjection = in_array($name, array('core/navigation-link', 'core/navigation-submenu'), true)
            && 'a' === $sourceTagName
            && isset($attrs['metadata']['blocksEngineNavigationAnchor']);
        if ($navigationAnchorOwnsProjection) {
            $attrs['metadata']['blocksEngineNavigationAnchor']['className'] = $this->sourceProjectionClassName(
                $sourceElement,
                $context,
                (string) ($attrs['metadata']['blocksEngineNavigationAnchor']['className'] ?? '')
            );
        }
        // A navigation built from its collapsed panel renders that panel as
        // Core's responsive container; the panel's projection belongs there.
        $navigationPanelOwnsProjection = 'core/navigation' === $name
            && true === ($attrs['metadata']['blocksEngineNavigationContainer']['ownsSource'] ?? false);
        if ($navigationPanelOwnsProjection) {
            $attrs['metadata']['blocksEngineNavigationContainer']['className'] = $this->sourceProjectionClassName(
                $sourceElement,
                $context,
                (string) ($attrs['metadata']['blocksEngineNavigationContainer']['className'] ?? '')
            );
        }
        $projectionClassName = $contentOwnsProjection || $navigationAnchorOwnsProjection || $navigationPanelOwnsProjection
            ? $baseClassName
            : $this->sourceProjectionClassName($sourceElement, $context, $baseClassName);
        if ( '' !== $projectionClassName ) {
            $attrs['className'] = 'core/paragraph' === $name && 'a' === $sourceTagName && $facts->isInlineSourceElement
                ? self::withoutContentAnchorClasses($projectionClassName, $baseClassName, (string) ($attrs['content'] ?? ''))
                : $projectionClassName;
        }
        // A section of plain text lowers to a paragraph, which its tag's own
        // rules no longer match.
        if ( 'core/paragraph' === $name && in_array($sourceTagName, AuthorSelectorProjector::RETAGGED_SECTION_TAGS, true)
            && $context->authorStyles->namesType($sourceTagName) ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), EngineMarker::subjectTagClass($sourceTagName));
        }
        // So does a span that holds blocks: it lowers to a group.
        if ( 'core/group' === $name && 'span' === $sourceTagName && $context->authorStyles->namesType('span') ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), EngineMarker::subjectTagClass('span'));
        }
        return $attrs;
    }

    /**
     * Layout and structural marker classes: CSS-owned items and flow, hidden support text, grid gaps, table markers.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withLayoutCarrierClasses(string $name, array $attrs, array $innerBlocks, DOMElement $sourceElement, SourceBlockAttributeProjectionFacts $facts, SourceBlockAttributeProjectionContext $context): array
    {
        if ( 'core/group' === $name && $facts->isAuthorLayoutItem ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::CSS_OWNED_LAYOUT_ITEM_CLASS);
        }
        if ( in_array($name, array( 'core/group', 'core/paragraph' ), true) && self::isHiddenAccessibilitySupportElement($sourceElement) ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::HIDDEN_RICH_TEXT_MARKER_CLASS);
        }
        if ( 'core/group' === $name && $this->isAtomicInlineChildFlow($sourceElement, $innerBlocks) ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::CSS_OWNED_INLINE_FLOW_CLASS);
        }
        if ( 'core/group' === $name && 'grid' === (string) ($attrs['layout']['type'] ?? '') ) {
            $gapCarrier = $this->styleResolver->inlineStyle()->inlineGeometryClassName($sourceElement, array(), array( 'gap', 'row-gap', 'column-gap' ));
            if ( '' !== $gapCarrier ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $gapCarrier);
            }
        }
        $tableMarker = $context->selectorProjections->tableMarker($sourceElement->getNodePath() ?? '');
        if ( 'core/table' === $name && '' !== $tableMarker ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $tableMarker);
        }
        return $attrs;
    }

    /**
     * A button whose label carries its own authored colour drops the duplicated text colour.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withoutDuplicatedButtonLabelColor(string $name, array $attrs, DOMElement $sourceElement, DOMElement $logicalSourceElement): array
    {
        if ( 'core/button' === $name
            && $this->buttonLabelHasAuthoredColor($sourceElement, $logicalSourceElement, (string) ($attrs['text'] ?? ''), $sourceElement->getNodePath() ?? '', $logicalSourceElement->getNodePath() ?? '')
        ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), ButtonLabelColorGuard::GROUP_COLOR_CLASS);
            unset($attrs['style']['color']['text']);
            if ( array() === ($attrs['style']['color'] ?? null) ) {
                unset($attrs['style']['color']);
            }
            if ( array() === ($attrs['style'] ?? null) ) {
                unset($attrs['style']);
            }
        }
        return $attrs;
    }

    /**
     * A group's responsive top margin carrier and its semantic source tag.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withGroupSourceSemantics(string $name, array $attrs, DOMElement $sourceElement, SourceBlockAttributeProjectionContext $context): array
    {
        if ( 'core/group' === $name ) {
            $responsiveMarginTop = $this->styleResolver->responsiveBlockMarginTopClassName($sourceElement);
            if ( '' !== $responsiveMarginTop ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $responsiveMarginTop);
            }
        }

        if ( 'core/group' === $name && ! isset($attrs['tagName']) ) {
            $semanticTag = self::semanticGroupTagName($sourceElement);
            // A content item's own footer is no landmark (HTML maps it
            // to a generic role). Saved as `<footer>` it reads as a
            // copy of the page shell inside page content, so it keeps the
            // tag only while author CSS still selects it by that tag.
            if ( null !== $semanticTag && ShellLandmarkPolicy::isContentItemLandmarkTag($sourceElement)
                && ! self::authorCssSelectsTag($context->authorStyles, $semanticTag)
            ) {
                $semanticTag = null;
            }
            if ( null !== $semanticTag ) {
                $attrs['tagName'] = $semanticTag;
            }
        }
        return $attrs;
    }

    /**
     * A group whose links one rule paints through it, a paragraph made from a
     * link or a list item holding only one, or a text block with links owns
     * that colour as its link control
     * ({@see ContainerLinkColorOwnership}).
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withContainerOwnedLinkColor(string $name, array $attrs, DOMElement $sourceElement, string $sourceTagName, SourceBlockAttributeProjectionFacts $facts, SourceBlockAttributeProjectionContext $context): array
    {
        $carriedLink = 'core/paragraph' === $name && $facts->isInlineSourceElement && 'a' === $sourceTagName;
        if ( ! in_array($name, array( 'core/group', 'core/heading', 'core/paragraph', 'core/list-item' ), true) || isset($attrs['style']['elements']['link']['color']['text']) ) {
            return $attrs;
        }
        $ownership = new ContainerLinkColorOwnership($this->styleResolver, $context->selectorProjections);
        if ( 'core/list-item' === $name ) {
            $color = $ownership->claimItemLink($sourceElement);
            if ( '' !== $color ) {
                $attrs['style']['elements']['link']['color']['text'] = $color;
            }

            return $attrs;
        }
        if ( 'core/group' !== $name ) {
            $control = $carriedLink ? $ownership->claimCarriedLink($sourceElement) : $ownership->claimTextLinks($sourceElement);
            if ( array() !== $control ) {
                $attrs['style']['elements']['link'] = $control;
            } elseif ( 'core/heading' === $name && SourceDom::hasClass($sourceElement, LinkWrapperPropagator::STRETCHED_LINK_CARRIER_CLASS)
                && SourceDom::hasClass($sourceElement, 'has-link-color') ) {
                // A saved card title's default link colour lives in the block
                // comment. Restore its inheritance when only save HTML remains.
                $attrs['style']['elements']['link']['color']['text'] = 'inherit';
            }

            return $attrs;
        }
        $color = $ownership->claim($sourceElement);
        if ( '' !== $color ) {
            $attrs['style']['elements']['link']['color']['text'] = $color;
        }

        return $attrs;
    }

    /**
     * A social link keeps its source anchor's identity attributes and classes.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withSocialAnchorIdentity(string $name, array $attrs, DOMElement $sourceElement, string $sourceTagName, SourceBlockAttributeProjectionContext $context): array
    {
        if ('core/social-link' === $name) {
            $anchor = 'a' === $sourceTagName ? $sourceElement : $sourceElement->getElementsByTagName('a')->item(0);
            if ($anchor instanceof DOMElement) {
                $identity = array();
                if ($anchor->hasAttribute('class')) $identity['data-blocks-engine-social-source-class'] = $anchor->getAttribute('class');
                foreach (\Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree::authoredAttributes($anchor) as $attribute) {
                    if (str_starts_with(strtolower($attribute->name), 'data-wp-')) continue;
                    if (in_array($attribute->name, array('id', 'class', 'style', 'role', 'title', 'tabindex', 'target', 'rel'), true) || str_starts_with($attribute->name, 'data-') || str_starts_with($attribute->name, 'aria-')) $identity[$attribute->name] = $attribute->value;
                }
                $classes = $this->sourceProjectionClassName($anchor, $context, (string) ($identity['class'] ?? ''));
                if ('a' === $sourceTagName) {
                    $itemClasses = array();
                    $sourceClasses = SourceDom::boundedClassTokens($anchor->getAttribute('class'));
                    foreach (SourceDom::tokens((string) ($attrs['className'] ?? '')) as $class) {
                        if (str_starts_with($class, 'blocks-engine-social-source-') && !in_array($class, $sourceClasses, true)) $itemClasses[] = $class;
                        else $classes = SourceDom::mergeClassNames($classes, $class);
                    }
                    $attrs['className'] = implode(' ', $itemClasses);
                    unset($attrs['anchor'], $attrs['style']);
                }
                $identity['class'] = $classes;
                $attrs['metadata']['blocksEngineSocialAnchor'] = $identity;
            }
        }
        return $attrs;
    }

    /**
     * Zero padding or margin a global rule already sets moves to a shared marker class.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withGlobalZeroBoxes(string $name, array $attrs, DOMElement $sourceElement, SourceBlockAttributeProjectionContext $context): array
    {
        foreach (array('padding', 'margin') as $box) {
            // A block that serializes this box onto an inner element (core/button
            // pads its link, not the wrapper) cannot hand it to a wrapper class:
            // the inner element would fall back to the theme's own padding.
            if (in_array($name, self::INNER_SERIALIZED_BOXES[$box] ?? array(), true)) continue;
            $sides = $attrs['style']['spacing'][$box] ?? array();
            $zeroSides = is_array($sides) ? array_values(array_intersect(array('top', 'right', 'bottom', 'left'), array_keys(array_filter($sides, static fn($value): bool => is_string($value) && CssValueInspector::isZeroLength($value))))) : array();
            $zeroSides = array_values(array_filter($zeroSides, fn(string $side): bool => $this->styleResolver->hasGlobalZeroBox($sourceElement, $box, $side)));
            if (array() === $zeroSides) continue;
            // Only the sides the instance zeroes join the shared rule; a partial box
            // gets a side-specific marker so unlisted sides keep their own cascade.
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $context->generatedStyles->globalZeroBoxMarker($name, $box, $zeroSides));
            foreach ($zeroSides as $side) unset($attrs['style']['spacing'][$box][$side]);
            if (array() === ($attrs['style']['spacing'][$box] ?? null)) unset($attrs['style']['spacing'][$box]);
        }
        if (array() === ($attrs['style']['spacing'] ?? null)) unset($attrs['style']['spacing']);
        if (array() === ($attrs['style'] ?? null)) unset($attrs['style']);
        return $attrs;
    }

    /**
     * Whitespace before an image is discarded by convertChildren(), or trimmed
     * off the end of the text run before it, but not by the browser.
     */
    private function hasCollapsedImageGap(DOMElement $image): bool
    {
        $item = $this->inlineImageItem($image);
        $sibling = $item->previousSibling;
        $space = false;
        $text = false;
        while ( $sibling instanceof \DOMText || $sibling instanceof \DOMComment ) {
            if ( $sibling instanceof \DOMText ) {
                if ( ! preg_match('/^[\x20\t\r\n\f]*$/D', $sibling->textContent) ) {
                    $space = $space || 1 === preg_match('/[\x20\t\r\n\f]$/D', $sibling->textContent);
                    $text = true;
                    break;
                }
                $space = $space || '' !== $sibling->textContent;
            }
            $sibling = $sibling->previousSibling;
        }
        if ( ! $space || ( ! $text && ! $sibling instanceof DOMElement ) ) return false;
        foreach ( $text ? array($item) : array($item, $sibling) as $element ) {
            if ( ! $this->isInlineImageItem($element) ) return false;
        }
        // A real space in flex/grid does not create a layout item. Keep it that way.
        $parent = $item->parentNode;
        if ( $parent instanceof DOMElement ) {
            $declarations = $this->styleResolver->resolvedPresentationDeclarations($parent);
            if ( in_array(CssValueInspector::declared($declarations, 'display'), array('flex', 'inline-flex', 'grid', 'inline-grid'), true) ) return false;
        }
        return true;
    }

    /**
     * Whitespace between an image and the text after it is trimmed wherever
     * that text becomes a paragraph. The image's boxless figure restores it,
     * so the decision does not depend on which converter lowers the text.
     * SourceInterItemSpaces keeps the space between two elements, but only
     * when no loose text shares their parent.
     */
    private function hasCollapsedTextGap(DOMElement $image): bool
    {
        $item = $this->inlineImageItem($image);
        $parent = $item->parentNode;
        // A flex or grid container, at any viewport, would make the space an item.
        if ( ! $parent instanceof DOMElement || ! $this->isInlineImageItem($item)
            || ! $this->declaresOnlyAtAnyViewport($parent, array( 'display' => array( '', 'block', 'flow-root', 'list-item', 'inline', 'inline-block', 'table-cell' ) ))
            || ! in_array($this->styleResolver->typography()->authoredInheritedPropertyWinner($parent, 'white-space'), array( '', 'normal', 'nowrap', 'initial' ), true) ) {
            return false;
        }
        $space = false;
        for ( $node = $item->nextSibling; null !== $node; $node = $node->nextSibling ) {
            if ( $node instanceof \DOMText ) {
                $space = $space || 1 === preg_match('/^[\x20\t\r\n\f]/', $node->textContent);
                if ( 1 !== preg_match('/^[\x20\t\r\n\f]*$/D', $node->textContent) ) return $space;
            } elseif ( $node instanceof DOMElement ) {
                // A space inside the element is that element's own content.
                $tag = strtolower($node->tagName);
                return $space && $this->hasLooseText($parent)
                    && ( 'a' === $tag || InlineContentElementConverter::handlesTag($tag) )
                    && $this->declaresOnlyAtAnyViewport($node, self::INLINE_FLOW_DECLARATIONS);
            }
        }
        return false;
    }

    private function hasLooseText(DOMElement $parent): bool
    {
        foreach ( $parent->childNodes as $child ) {
            if ( $child instanceof \DOMText && '' !== trim($child->textContent) ) return true;
        }
        return false;
    }

    /** The element that stands on the line for an image: its `<picture>` or link, when it has one. */
    private function inlineImageItem(DOMElement $image): DOMElement
    {
        $item = $image;
        foreach ( array( 'picture', 'a' ) as $wrapper ) {
            $parent = $item->parentNode;
            if ( $parent instanceof DOMElement && $wrapper === strtolower($parent->tagName) ) $item = $parent;
        }
        return $item;
    }

    /** Whether an element is an in-flow inline image, or a `<picture>` or link around only one. */
    private function isInlineImageItem(DOMElement $element): bool
    {
        $tag = strtolower($element->tagName);
        if ( 'img' !== $tag && (! in_array($tag, array( 'a', 'picture' ), true) || 1 !== $element->getElementsByTagName('img')->length || '' !== trim($element->textContent)) ) return false;
        $declarations = $this->styleResolver->resolvedPresentationDeclarations($element);

        return in_array(CssValueInspector::declared($declarations, 'display'), array('', 'inline', 'inline-block'), true)
            && in_array(CssValueInspector::declared($declarations, 'float'), array('', 'none'), true);
    }

    private function sourceImageFillsParent(DOMElement $image): bool
    {
        if ( 'img' !== strtolower($image->tagName) ) {
            return false;
        }
        $shape = $this->styleResolver->imageBox()->imageShapeDeclarations($image);
        foreach ( array( 'width', 'height' ) as $axis ) {
            $value = $this->styleResolver->customProperties->resolve((string) ($shape[$axis]['value'] ?? ''), $image);
            if ( '100%' !== CssValueInspector::comparable($value) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * A later absolutely positioned sibling paints over the whole of an image
     * that fills their shared parent (a scrim with a caption, a tint over a
     * poster). It is the front end's design, but in the editor that layer is
     * a block whose box covers the image block, so every click on the image
     * selects the layer and the image can never be selected or replaced. A
     * layer that covers only part of the image (a centered device frame, a
     * corner badge) leaves the rest of the image clickable.
     */
    private function laterSiblingIsPositionedLayer(DOMElement $image): bool
    {
        for ( $sibling = $image->nextSibling; null !== $sibling; $sibling = $sibling->nextSibling ) {
            if ( $sibling instanceof DOMElement && $this->styleResolver->positionedLayerCoversContainingBlock($sibling) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * An absolutely positioned image with a negative z-index (a decorative
     * outline behind a page title) paints under its parent's in-flow content
     * on the front end, even when the image comes after that content in source
     * order. In the editor, a foreground block can cover the image's centre
     * and intercept clicks meant to select or replace the image. Mark the
     * image so its editor containers can pass clicks through. Fill images
     * and full-bleed layers (a backdrop that
     * covers its containing block) have their own editor handling.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withBehindContentImageClass(string $name, array $attrs, DOMElement $sourceElement): array
    {
        if ( 'core/image' !== $name ) {
            return $attrs;
        }
        $tokens = SourceDom::tokens((string) ($attrs['className'] ?? ''));
        if ( in_array(self::SYNTHETIC_FILL_IMAGE_FIGURE_CLASS, $tokens, true) || in_array(self::FILL_LAYER_IMAGE_FIGURE_CLASS, $tokens, true) ) {
            return $attrs;
        }
        if ( ! in_array($this->declaredPosition($sourceElement), array( 'absolute', 'fixed' ), true)
            || $this->styleResolver->positionedLayerCoversContainingBlock($sourceElement) ) {
            return $attrs;
        }
        $zIndex = $this->declaredStructuralValue($sourceElement, 'z-index');
        if ( 1 !== preg_match('/^-\d+$/', $zIndex) ) {
            return $attrs;
        }
        for ( $sibling = $sourceElement->parentNode?->firstChild; null !== $sibling; $sibling = $sibling->nextSibling ) {
            if ( $sibling instanceof DOMElement && $sibling !== $sourceElement
                && ! in_array($this->declaredPosition($sibling), array( 'absolute', 'fixed' ), true)
                && 'none' !== $this->declaredStructuralValue($sibling, 'display') ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::BEHIND_CONTENT_IMAGE_FIGURE_CLASS);
                break;
            }
        }
        return $attrs;
    }

    /**
     * Mark the groups that hide an earlier image from the canvas pointer only
     * because of how the source layers them.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withEditorLayerClasses(string $name, array $attrs, DOMElement $sourceElement): array
    {
        if ( 'core/group' !== $name ) {
            return $attrs;
        }
        $className = (string) ($attrs['className'] ?? '');
        // A covering layer of a fill image already gets click-through CSS.
        if ( ! in_array(self::IMAGE_COVERING_LAYER_CLASS, SourceDom::tokens($className), true) && $this->belongsToImageOverlay($sourceElement) ) {
            $attrs['className'] = $className = SourceDom::mergeClassNames($className, self::IMAGE_OVERLAY_LAYER_CLASS);
        } elseif ( $this->isPanelInOverlayLayer($sourceElement) ) {
            $attrs['className'] = $className = SourceDom::mergeClassNames($className, self::IMAGE_OVERLAY_PANEL_CLASS);
        }
        // A negative offset parks the layer off screen; it stays there.
        if ( 'fixed' === $this->declaredPosition($sourceElement)
            && in_array($this->declaredStructuralValue($sourceElement, 'top'), array( '', 'auto' ), true)
            && 1 === preg_match('/^[^-a]/', $this->declaredStructuralValue($sourceElement, 'bottom')) ) {
            $attrs['className'] = $className = SourceDom::mergeClassNames($className, self::BOTTOM_PINNED_LAYER_CLASS);
        }
        if ( $this->wrapsOnlyAbsoluteLayers($sourceElement) && $this->hasPositionedAncestor($sourceElement) ) {
            $attrs['className'] = SourceDom::mergeClassNames($className, self::LAYER_WRAPPER_CLASS);
        }
        return $attrs;
    }

    /**
     * Whether the element is unpositioned and holds absolute layers and
     * nothing in flow, directly or in wrappers of the same kind. Its own box
     * is empty, and its layers size to a positioned element around it.
     */
    private function wrapsOnlyAbsoluteLayers(DOMElement $element): bool
    {
        if ( 0 === $element->childElementCount || ! in_array($this->declaredPosition($element), array( '', 'static' ), true) ) {
            return false;
        }
        $layers = false;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof \DOMText && '' !== trim($child->data) ) {
                return false;
            }
            if ( ! $child instanceof DOMElement || 'none' === $this->declaredStructuralValue($child, 'display') ) {
                continue;
            }
            if ( 'absolute' !== $this->declaredPosition($child) && ! $this->wrapsOnlyAbsoluteLayers($child) ) {
                return false;
            }
            $layers = true;
        }
        return $layers;
    }

    private function hasPositionedAncestor(DOMElement $element): bool
    {
        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( ! in_array($this->declaredPosition($ancestor), array( '', 'static' ), true) ) {
                return true;
            }
        }
        return false;
    }

    /** Whether the layer is pinned over its parent, or shares a grid area, with an image before it. */
    private function overlaysEarlierImage(DOMElement $layer): bool
    {
        $parent = $layer->parentNode;
        $overlay = new SiblingOverlay($this->styleResolver);
        $covers = null;
        for ( $sibling = $layer->previousSibling; $parent instanceof DOMElement && null !== $sibling; $sibling = $sibling->previousSibling ) {
            if ( ! $sibling instanceof DOMElement
                || ( 'img' !== strtolower($sibling->tagName) && ( '' !== trim($sibling->textContent) || 0 === $sibling->getElementsByTagName('img')->length ) ) ) {
                continue;
            }
            // Neither depends on the sibling, and a gallery item can have hundreds before it.
            $covers ??= $this->styleResolver->positionedLayerCoversContainingBlock($layer);
            if ( ! $covers && ! $overlay->isGridAt($parent, StyleResolver::DESKTOP_REFERENCE_WIDTH) ) {
                return false;
            }
            if ( $covers || $overlay->shareGridAreaAt($parent, $sibling, $layer, StyleResolver::DESKTOP_REFERENCE_WIDTH) ) {
                // A layer hidden at rest takes no clicks.
                return 'none' !== $this->declaredStructuralValue($layer, 'display');
            }
        }
        return false;
    }

    /** Whether the element is an overlay layer, or the only content of one, which may fold into its block. */
    private function belongsToImageOverlay(DOMElement $element): bool
    {
        while ( ! $this->overlaysEarlierImage($element) ) {
            $parent = $element->parentNode;
            if ( ! $parent instanceof DOMElement || 1 !== $parent->childElementCount
                || trim($parent->textContent) !== trim($element->textContent) || $this->hasOpaqueColor($element) ) {
                return false;
            }
            $element = $parent;
        }
        return true;
    }

    private function isPanelInOverlayLayer(DOMElement $element): bool
    {
        for ( $layer = $element->parentNode; $layer instanceof DOMElement; $layer = $layer->parentNode ) {
            if ( $this->overlaysEarlierImage($layer) ) {
                return $this->hasOpaqueColor($element);
            }
        }
        return false;
    }

    private function hasOpaqueColor(DOMElement $element): bool
    {
        $declarations = $this->styleResolver->resolvedPresentationDeclarations($element);
        foreach ( array( 'background', 'background-color' ) as $property ) {
            if ( CssColor::opaque(CssValueInspector::comparable($this->styleResolver->customProperties->resolve((string) ($declarations[ $property ] ?? ''), $element))) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * A float paints over the boxes of the in-flow blocks beside it, whose
     * lines only shorten around it. Core positions every canvas block, so in
     * the editor those boxes paint over the image and take its clicks. Mark
     * the image so the editor stacks it above them, as core does for its own
     * aligned blocks. The link around an image can be what floats. A layer the
     * source positions over the image, or an order the author gave the image,
     * is left alone.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withFloatedBesideContentImageClass(string $name, array $attrs, DOMElement $sourceElement): array
    {
        if ( 'core/image' !== $name ) {
            return $attrs;
        }
        $box = $sourceElement;
        while ( ! $this->floatsInSourceOrder($box) ) {
            $parent = $box->parentNode;
            if ( ! $parent instanceof DOMElement || 'a' !== strtolower($parent->tagName) || ! $this->isOnlyContent($box) ) {
                return $attrs;
            }
            $box = $parent;
        }
        while ( ! $this->hasContentBeside($box, $layered) ) {
            // A wrapper that holds only the float has no height of its own, so
            // the content after the wrapper is what sits beside the image.
            if ( $layered || ! $this->isOnlyContent($box) || ! $box->parentNode instanceof DOMElement ) {
                return $attrs;
            }
            $box = $box->parentNode;
        }
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::FLOATED_BESIDE_CONTENT_IMAGE_FIGURE_CLASS);
        return $attrs;
    }

    /** Whether the element floats on desktop, with no position or order of its own. */
    private function floatsInSourceOrder(DOMElement $element): bool
    {
        $box = $this->styleResolver->authorViewport->atViewport($element, array( 'float', 'position', 'z-index' ), StyleResolver::DESKTOP_REFERENCE_WIDTH);
        return in_array(CssValueInspector::declared($box, 'float'), array( 'left', 'right', 'inline-start', 'inline-end' ), true)
            && in_array(CssValueInspector::declared($box, 'position'), array( '', 'static', 'relative' ), true)
            && in_array(CssValueInspector::declared($box, 'z-index'), array( '', 'auto' ), true);
    }

    /** Whether in-flow content follows the element; $layered when a positioned layer does. */
    private function hasContentBeside(DOMElement $element, ?bool &$layered): bool
    {
        $layered = $beside = false;
        for ( $sibling = $element->nextSibling; null !== $sibling; $sibling = $sibling->nextSibling ) {
            if ( ! $sibling instanceof DOMElement ) {
                $beside = $beside || ( $sibling instanceof \DOMText && '' !== trim($sibling->data) );
            } elseif ( in_array($this->declaredPosition($sibling), array( 'absolute', 'fixed' ), true) ) {
                $layered = true;
                return false;
            } else {
                $beside = $beside || 'none' !== $this->declaredStructuralValue($sibling, 'display');
            }
        }
        return $beside;
    }

    private function isOnlyContent(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        return $parent instanceof DOMElement && 1 === $parent->childElementCount && trim($parent->textContent) === trim($element->textContent);
    }

    private function declaredPosition(DOMElement $element): string
    {
        return $this->declaredStructuralValue($element, 'position');
    }

    private function declaredStructuralValue(DOMElement $element, string $property): string
    {
        foreach ( array( $this->styleResolver->structuralPresentationDeclarations($element), $this->styleResolver->authorStructuralDeclarations($element) ) as $declarations ) {
            $value = CssValueInspector::comparable($this->styleResolver->customProperties->resolve((string) ($declarations[$property] ?? ''), $element));
            if ( '' !== $value ) {
                return $value;
            }
        }
        return '';
    }

    private function isImageBackdrop(DOMElement $sourceElement): bool
    {
        if ('' !== trim($sourceElement->textContent)
            || !$sourceElement->getElementsByTagName('img')->length) {
            return false;
        }
        $declarations = $this->styleResolver->structuralPresentationDeclarations($sourceElement);
        $value = fn (string $property): string => CssValueInspector::comparable($this->styleResolver->customProperties->resolve(
            (string) ($declarations[$property] ?? ''),
            $sourceElement
        ));
        $fillsViewport = 'fixed' === $value('position') && '100%' === $value('width') && '100%' === $value('height');
        if (!$fillsViewport && !$this->styleResolver->positionedLayerCoversContainingBlock($sourceElement)) {
            return false;
        }
        foreach ($sourceElement->getElementsByTagName('*') as $child) {
            if (in_array(strtolower($child->tagName), array('a', 'button', 'iframe', 'input', 'select', 'textarea'), true)
                || $child->hasAttribute('tabindex') || $child->hasAttribute('role')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Mark the covering layer itself so its empty areas pass clicks to the
     * covered image without changing any sibling's geometry.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withImageCoveringLayerClass(array $attrs, DOMElement $sourceElement): array
    {
        for ( $sibling = $sourceElement->previousSibling; null !== $sibling; $sibling = $sibling->previousSibling ) {
            // Re-ingested output has the covered figure, not the bare image.
            if ( $sibling instanceof DOMElement && ( $this->sourceImageFillsParent($sibling) || SourceDom::hasClass($sibling, self::COVERED_FILL_IMAGE_FIGURE_CLASS) ) ) {
                if ( $this->styleResolver->positionedLayerCoversContainingBlock($sourceElement) ) {
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::IMAGE_COVERING_LAYER_CLASS);
                }
                break;
            }
        }
        return $attrs;
    }

    private function sourceImageIsFlexOrGridItem(DOMElement $image): bool
    {
        return $this->styleResolver->imageBox()->imageIsFlexOrGridItem($image);
    }

    private function sourceImageLinkIsFlexOrGridItem(DOMElement $image): bool
    {
        $link = $image->parentNode;
        if ( ! $link instanceof DOMElement || 'a' !== strtolower($link->tagName) ) {
            return false;
        }
        return $this->styleResolver->imageBox()->imageIsFlexOrGridItem($link);
    }

    private static function isHiddenAccessibilitySupportElement(DOMElement $element): bool
    {
        $identity = strtolower(SourceDom::attr($element, 'id') . ' ' . SourceDom::attr($element, 'class'));
        if ( 1 !== preg_match('/(?:a11y|accessib|screen[-_]?reader|sr[-_]?only|visually[-_]?hidden)/', $identity) ) {
            return false;
        }

        return CssValueInspector::hidesBox(SourceDeclarations::inline($element));
    }

    /**
     * A synthetic paragraph only makes an inline source anchor valid block
     * markup: the anchor itself stays in the paragraph's content with its
     * own projection classes. Repeating those classes on the paragraph would
     * paint the anchor's author box (border, background, flex display) a
     * second time around it and take the carrier out of `display:contents`.
     */
    private static function withoutContentAnchorClasses(string $projectionClassName, string $baseClassName, string $content): string
    {
        if ( 1 !== preg_match('/^\s*<a\b[^>]*?\sclass="([^"]*)"/i', $content, $match) ) {
            return $projectionClassName;
        }
        $carried = array_flip(SourceDom::tokens($match[1]));
        $base = array_flip(SourceDom::tokens($baseClassName));
        $kept = array_filter(
            SourceDom::tokens($projectionClassName),
            static fn (string $class): bool => isset($base[$class]) || ! isset($carried[$class])
        );
        return implode(' ', $kept);
    }

    public function sourceProjectionClassName(DOMElement $element, SourceBlockAttributeProjectionContext $context, string $className = ''): string
    {
        $hostClassIdentities = array();
        if ( '' !== $context->authorStyles->combinedCss() ) {
            // The stylesheet projector rewrites every authored class selector
            // to its marker, whatever the token's length or position, so every
            // class on the element must carry its marker too.
            foreach ( preg_split('/\s+/', trim(SourceDom::attr($element, 'class')), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class ) {
                if ( $context->authorStyles->isHostRenderedClass($class)
                    && (in_array($class, SourceDom::tokens($className), true)
                        || in_array($class, FormDispatcher::hostRenderedClasses($element), true)) ) {
                    // CSS-owned form lowering may consume the readable class.
                    // The source identity still belongs on its emitted carrier.
                    $hostClassIdentities[] = EngineMarker::subjectClassClass($class);
                    $context->selectorProjections->recordHostClassCarrier($element->getNodePath() ?? '');
                }
                $marker = $context->authorStyles->sourceClassMarker($class);
                if ( '' !== $marker ) {
                    $className = SourceDom::mergeClassNames($className, $marker);
                }
            }
        }
        $sourceTagMarker = $context->selectorProjections->tagMarker(strtolower($element->tagName));
        if ( '' !== $sourceTagMarker ) {
            $className = SourceDom::mergeClassNames($className, $sourceTagMarker);
        }
        $semanticMarkers = $context->selectorProjections->sourceProjectionMarkersForPath($element->getNodePath() ?? '');
        if ( array() !== $semanticMarkers ) {
            $className = SourceDom::mergeClassNames($className, ...$semanticMarkers);
        }
        return SourceDom::mergeClassNames($className, ...$hostClassIdentities);
    }

    /** Modifiers are shared by native lowering and safe core/html reduction. */
    public function layoutNeutralButtonSourceBoxClasses(DOMElement $element): string
    {
        $declarations = SourceDeclarations::parse($this->styleResolver->mergedPresentationStyle($element));
        $classes = array();
        // Stated here, a display would hold on every device. One that a class
        // another device lacks changes is left to the projected rules.
        $display = CssValueInspector::declared($declarations, 'display');
        $swapped = $this->styleResolver->authorViewport->overlayChanges($element, 'display');
        if ( $swapped && '' !== $display ) {
            $classes[] = self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-swapped-display';
        } elseif ( in_array($display, array( 'inline-block', 'block', 'flex', 'inline-flex', 'inline-grid', 'inline-table' ), true) ) {
            $classes[] = self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-display-' . $display;
        }
        foreach ( array( 'width', 'height' ) as $property ) {
            if ( '' !== trim((string) ($declarations[$property] ?? '')) ) {
                $classes[] = self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-author-' . $property;
            }
        }
        if ( '' === trim((string) ($declarations['width'] ?? '')) && (
            $this->stretchesAcrossGridTrack($element, $declarations)
            || $this->generatedStyleProjector->stretchesAcrossColumnFlex($element)
            || $this->hasAbsoluteHorizontalInsets($declarations)
        ) ) {
            // A stretched grid item's track, a flex column's stretched cross
            // axis, or an absolutely positioned box pinned to both horizontal
            // edges, has a source-owned width that must survive the
            // shrink-to-fit reset.
            $classes[] = self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-author-width';
        }
        // A size the author states only under a condition (a phone-width
        // `.card .btn{width:100%}`) is projected under that condition. The
        // control rests shrink-to-fit, but through a default that projected
        // rule can outrank (see EngineSupportCss).
        $conditional = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'width', 'height', 'inline-size', 'block-size', 'display' ));
        // The same holds for a display stated only under a condition: the link
        // rests inline, as the source does outside that condition.
        if ( '' === $display && ( $swapped || array() !== array_filter($conditional['display'] ?? array(), static fn (string $value): bool => ! in_array(CssValueInspector::comparable($value), array( '', 'inline' ), true)) ) ) {
            $classes[] = self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-conditional-display';
        } elseif ( '' === $display ) {
            // A native control beside text keeps the browser's own display. The
            // editor draws the control as a div, so it has to be stated.
            $participation = LayoutParticipation::resolve($element, $this->styleResolver);
            if ( $participation->isInline() && 'inline-block' === $participation->sourceDisplay ) {
                $classes[] = self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-display-inline-block';
            }
        }
        // `inline-size`/`block-size` size the same axes in horizontal writing.
        // Resting presentation does not resolve them, so their own rule sizes
        // the link over the same outrankable default.
        foreach ( array( 'width' => 'inline-size', 'height' => 'block-size' ) as $property => $logical ) {
            $modifier = self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-author-' . $property;
            $stated = array_filter(array_merge($conditional[$property] ?? array(), $conditional[$logical] ?? array()), static fn (string $value): bool => ! in_array(CssValueInspector::comparable($value), array( '', 'auto' ), true));
            if ( array() !== $stated && ! in_array($modifier, $classes, true) ) {
                $classes[] = self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-conditional-' . $property;
            }
        }
        // So is a flex column's or grid's stretch that holds only under a
        // condition (`flex-col sm:flex-row`): its generated link rule fills it.
        $conditionalWidth = self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-conditional-width';
        if ( '' === trim((string) ($declarations['width'] ?? ''))
            && array() === array_intersect(array( self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-author-width', $conditionalWidth ), $classes)
            && array() !== $this->generatedStyleProjector->columnFlexStretchByCondition($element) ) {
            $classes[] = $conditionalWidth;
        }
        return implode(' ', $classes);
    }

    /** @param array<string, string> $declarations */
    private function hasAbsoluteHorizontalInsets(array $declarations): bool
    {
        if ( ! in_array(CssValueInspector::declared($declarations, 'position'), array( 'absolute', 'fixed' ), true) ) {
            return false;
        }
        $left = CssValueInspector::comparable((string) ($declarations['left'] ?? $declarations['inset-inline-start'] ?? ''));
        $right = CssValueInspector::comparable((string) ($declarations['right'] ?? $declarations['inset-inline-end'] ?? ''));
        if ( '' === $left && '' === $right && isset($declarations['inset']) ) {
            $inset = preg_split('/\\s+/', CssValueInspector::comparable((string) $declarations['inset'])) ?: array();
            $left = $inset[3] ?? $inset[1] ?? $inset[0] ?? '';
            $right = $inset[1] ?? $inset[0] ?? '';
        }
        return '' !== $left && 'auto' !== $left && '' !== $right && 'auto' !== $right;
    }

    /** @param array<string, string> $declarations */
    private function stretchesAcrossGridTrack(DOMElement $element, array $declarations): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement || LayoutParticipation::GRID_ITEM !== LayoutParticipation::resolve($element, $this->styleResolver)->context ) {
            return false;
        }
        $justifySelf = CssValueInspector::declared($declarations, 'justify-self');
        if ( in_array($justifySelf, array( '', 'auto', 'normal' ), true) ) {
            $parentDeclarations = SourceDeclarations::parse($this->styleResolver->mergedPresentationStyle($parent));
            $justifySelf = CssValueInspector::declared($parentDeclarations, 'justify-items');
        }
        return in_array($justifySelf, array( '', 'normal', 'stretch', 'legacy' ), true);
    }

    /** @param array<string, mixed> $attrs @return array<string, mixed> */
    private function projectButtonAttributes(
        string $name,
        array $attrs,
        DOMElement $sourceElement,
        DOMElement $logicalControl,
        SourceBlockAttributeProjectionFacts $facts,
        SourceBlockAttributeProjectionContext $context
    ): array {
        $logicalControlPath = $logicalControl->getNodePath() ?? '';
        $presentationPath = $sourceElement->getNodePath() ?? '';
        $participation = in_array($name, array( 'core/button', 'core/buttons' ), true)
            ? LayoutParticipation::resolve($logicalControl, $this->styleResolver)
            : null;
        if ( null !== $participation && $sourceElement === $logicalControl ) {
            $box = $participation->participatingBox();
            if ( ('core/buttons' === $name && LayoutParticipation::BOX_BUTTONS_WRAPPER === $box)
                || ('core/button' === $name && LayoutParticipation::BOX_BUTTONS_WRAPPER !== $box) ) {
                $carrier = $this->styleResolver->buttonItemPlacementClassName(
                    $sourceElement,
                    LayoutParticipation::BOX_LINK === $box ? '>.wp-block-button__link' : ''
                );
                if ( '' !== $carrier ) {
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $carrier);
                }
            }
        }
        $neutralButtonsWrapper = false;
        if ( $participation instanceof LayoutParticipation && 'core/buttons' === $name ) {
            if ( $participation->neutralizeButtonsWrapper() ) {
                $neutralButtonsWrapper = true;
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::LAYOUT_NEUTRAL_BUTTONS_CLASS);
            } elseif ( $sourceElement === $logicalControl && $participation->needsAlignedButtonLineBox() ) {
                $alignment = $attrs['layout']['justifyContent'] ?? '';
                if ( in_array($alignment, array( 'left', 'center', 'right' ), true) ) {
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::BUTTONS_LINE_BOX_CLASS . '-' . $alignment);
                    // The link participates in this line. Its margins must not
                    // also become external margins on the alignment carrier.
                    unset($attrs['style']['spacing']['margin']);
                    if ( array() === ($attrs['style']['spacing'] ?? null) ) unset($attrs['style']['spacing']);
                    if ( array() === ($attrs['style'] ?? null) ) unset($attrs['style']);
                }
            }
        }
        if ( $participation instanceof LayoutParticipation && $participation->neutralizeButtonWrapper() && 'core/button' === $name ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), self::LAYOUT_NEUTRAL_BUTTON_CLASS);
            $attrs['className'] = SourceDom::mergeClassNames((string) $attrs['className'], $this->layoutNeutralButtonSourceBoxClasses($logicalControl), (string) ($context->reducedButtonSourceBoxes[SourceDom::attr($logicalControl, 'id')] ?? ''));
        }
        $nativeButtonTextAlignment = '';
        $hasNativeButtonColor = false;
        $hasNativeButtonStyle = false;
        if ( 'core/button' === $name && ('a' === strtolower($logicalControl->tagName) || FormControlClassifier::isNativeButton($logicalControl)) ) {
            $nativeButtonProjection = $this->generatedStyleProjector->projectNativeButtonInheritedStyle(
                $logicalControl,
                $attrs,
                'a' === strtolower($logicalControl->tagName) && ($sourceElement === $logicalControl || $sourceElement->parentNode === $logicalControl)
            );
            $attrs = $nativeButtonProjection['attrs'];
            if ( $this->buttonLabelHasAuthoredColor($sourceElement, $logicalControl, (string) ($attrs['text'] ?? ''), $presentationPath, $logicalControlPath) ) {
                unset($attrs['style']['color']['text']);
                if ( array() === ($attrs['style']['color'] ?? null) ) {
                    unset($attrs['style']['color']);
                }
                if ( array() === ($attrs['style'] ?? null) ) {
                    unset($attrs['style']);
                }
            }
            $nativeButtonTextAlignment = $nativeButtonProjection['text_alignment'];
            $hasNativeButtonColor = $nativeButtonProjection['color_changed'];
            $hasNativeButtonStyle = '' !== $nativeButtonTextAlignment || $hasNativeButtonColor;
        }
        $labelPaths = self::buttonLabelPaths($sourceElement, $logicalControl, (string) ($attrs['text'] ?? ''));
        $labelProjectionPaths = self::hasStandaloneButtonLabel($logicalControl) ? $labelPaths : array();
        if ( 'core/button' === $name && $sourceElement !== $logicalControl && in_array($presentationPath, $labelProjectionPaths, true) ) {
            $logicalStyle = $this->styleResolver->styleAttributeMapper()->map(
                SourceDeclarations::parse($this->styleResolver->mergedPresentationStyle($logicalControl))
            )['style'] ?? array();
            if ( '' !== trim((string) ($logicalStyle['color']['background'] ?? '')) ) {
                $attrs['style']['color']['background'] = $logicalStyle['color']['background'];
            }
        }
        if ( $facts->hasAuthorControlProjection ) {
            $controlMarker = '' !== $logicalControlPath ? $context->selectorProjections->ensureControlMarker($logicalControlPath) : '';
            if ( '' !== $controlMarker ) {
                $carrierClasses = $context->selectorProjections->controlCarrierClasses($logicalControlPath);
                // A display:contents core/buttons is no box: subject arms reach
                // the control through its core/button. The wrapper keeps the
                // marker and role class (authored universal and type arms stay
                // off it, and every role carrier still names one marker), but
                // repeating the subject classes on it doubled them per control.
                if ( $neutralButtonsWrapper ) {
                    $carrierClasses = array_values(array_intersect($carrierClasses, array( $controlMarker, EngineMarker::roleClass($controlMarker) )));
                }
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), ...$carrierClasses);
                if ( 'core/button' === $name ) {
                    $this->generatedStyleProjector->registerNativeButtonStyleRule($controlMarker, $attrs, $context->generatedStyles, $nativeButtonTextAlignment, $logicalControl);
                    $blockColor = is_array($attrs['style']['color'] ?? null) ? $attrs['style']['color'] : array();
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), ...$this->generatedStyleProjector->registerNativeButtonChromeGuards(
                        $controlMarker,
                        $logicalControl,
                        $context->generatedStyles,
                        '' !== trim((string) ($blockColor['background'] ?? '')),
                        $attrs
                    ));
                    // A collapsed surface can own dimensions even when the
                    // logical anchor is inline and unsized. Its geometry carrier
                    // lives on Core's display:contents wrapper, so size the painted
                    // link instead and opt out of the layout-neutral axis resets.
                    if ( $sourceElement !== $logicalControl && $participation instanceof LayoutParticipation && $participation->neutralizeButtonWrapper() ) {
                        $surface = SourceDeclarations::parse($this->styleResolver->mergedPresentationStyle($sourceElement));
                        // Offsets on a display:contents carrier have no effect.
                        // Use the absorbed wrapper, not its 100%-sized inner paint
                        // surface, as the positioning authority (even when unsized).
                        $position = CssValueInspector::declared($surface, 'position');
                        if ( in_array($position, array( 'absolute', 'fixed', 'relative', 'sticky' ), true) ) {
                            $positioning = array('position:' . $position);
                            foreach ( array( 'top', 'right', 'bottom', 'left', 'inset', 'inset-block', 'inset-inline', 'inset-block-start', 'inset-block-end', 'inset-inline-start', 'inset-inline-end', 'z-index' ) as $property ) {
                                if ( isset($surface[$property]) ) $positioning[] = $property . ':' . $surface[$property];
                            }
                            $context->generatedStyles->appendNativeButton($controlMarker, '.' . $controlMarker . '.' . $controlMarker . '>.wp-block-button__link{' . implode(';', $positioning) . '}');
                        }
                        $dimensions = array();
                        foreach ( array( 'width', 'height' ) as $axis ) {
                            $value = trim((string) ($surface[$axis] ?? ''));
                            if ( '' !== $value && ! in_array(CssValueInspector::comparable($value), array( 'auto', 'initial', 'inherit', 'unset', 'revert', 'revert-layer' ), true) ) {
                                $dimensions[] = $axis . ':' . $value;
                                $attrs['className'] = SourceDom::mergeClassNames((string) $attrs['className'], self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-author-' . $axis);
                            }
                        }
                        if ( array() !== $dimensions ) {
                            // The sized wrapper can contain the actual painted flex
                            // surface. Its content-box sizing and default zero padding
                            // must not turn into Core's border-box/padded button box.
                            $paint = array_replace($this->styleResolver->cascade->declarations($sourceElement), $surface);
                            $candidate = $sourceElement;
                            while ( 1 === $candidate->childElementCount ) {
                                $child = $candidate->firstElementChild;
                                if ( ! $child instanceof DOMElement || trim($child->textContent) !== trim($sourceElement->textContent) ) break;
                                $childStyle = array_replace($this->styleResolver->cascade->declarations($child), SourceDeclarations::parse($this->styleResolver->mergedPresentationStyle($child)));
                                if ( in_array(CssValueInspector::declared($childStyle, 'display'), array( 'flex', 'inline-flex' ), true) ) {
                                    $paint = array_replace($childStyle, $this->styleResolver->conditionalStyle()->authoredControlPresentation($child, array( 'box-sizing', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' ))[''] ?? array());
                                    $paint = SourceDeclarations::parse($this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($paint));
                                    break;
                                }
                                $candidate = $child;
                            }
                            $display = CssValueInspector::declared($paint, 'display');
                            $flex = in_array($display, array( 'flex', 'inline-flex' ), true);
                            $attrs['className'] = SourceDom::mergeClassNames((string) $attrs['className'], self::LAYOUT_NEUTRAL_BUTTON_CLASS . '-display-' . ($flex ? $display : 'inline-block'));
                            $declarations = array_merge(array('box-sizing:' . ($paint['box-sizing'] ?? 'content-box')), $dimensions);
                            $declarations[] = 'padding:' . ($paint['padding'] ?? '0');
                            foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
                                if ( isset($paint['padding-' . $side]) ) $declarations[] = 'padding-' . $side . ':' . $paint['padding-' . $side];
                            }
                            if ( $flex ) {
                                foreach ( array( 'flex-direction' => 'row', 'align-items' => 'stretch', 'justify-content' => 'normal' ) as $property => $initial ) {
                                    $declarations[] = $property . ':' . ($paint[$property] ?? $initial);
                                }
                            }
                            $context->generatedStyles->appendNativeButton($controlMarker, '.' . $controlMarker . '.' . $controlMarker . '>.wp-block-button__link{' . implode(';', $declarations) . '}');
                        }
                    }
                    $childOwnedOffsets = $participation instanceof LayoutParticipation && $participation->positioned;
                    if ( $participation instanceof LayoutParticipation && $participation->needsDirectFlexRepair() ) {
                        $this->generatedStyleProjector->registerDirectFlexButton($controlMarker, $logicalControl, $context->generatedStyles);
                    }
                    if ( ! $childOwnedOffsets ) {
                        $this->registerButtonWidth($attrs, $controlMarker, $logicalControl, $context, $participation);
                    }
                }
            }
            if ( '' !== $controlMarker && '' !== $presentationPath && $presentationPath !== $logicalControlPath ) {
                // The collapsed surface has its own selector identity, even though
                // navigation and layout still belong to the logical control.
                $attrs['className'] = SourceDom::mergeClassNames(
                    (string) ($attrs['className'] ?? ''),
                    ...$context->selectorProjections->buttonPresentationCarrierClasses($presentationPath)
                );
                $context->selectorProjections->installButtonPresentationMarker($presentationPath, $controlMarker);
            }
            // core/button unwraps the label into RichText. Keep its selector
            // surface distinct from the link that owns the control chrome.
            if ( '' !== $controlMarker && 'core/button' === $name && array() === $labelProjectionPaths && array() !== $labelPaths ) {
                $this->generatedStyleProjector->registerFlattenedButtonLabelTextLayout($controlMarker, $logicalControl, $context->generatedStyles);
            }
            if ( '' !== $controlMarker ) {
                foreach ( $labelProjectionPaths as $labelPath ) {
                    if ( $labelPath !== $logicalControlPath && $labelPath !== $presentationPath ) {
                        $context->selectorProjections->installButtonLabelPath($labelPath);
                    }
                }
            }
        }
        if ( 'core/button' === $name && $hasNativeButtonStyle && '' === $context->selectorProjections->controlMarker($logicalControlPath) ) {
            $nativeButtonMarker = $hasNativeButtonColor
                ? $context->authorStyles->allocateMarker('native-button')
                : 'blocks-engine-native-button-alignment-' . $nativeButtonTextAlignment;
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $nativeButtonMarker);
            $this->generatedStyleProjector->registerNativeButtonStyleRule($nativeButtonMarker, $hasNativeButtonColor ? $attrs : array(), $context->generatedStyles, $nativeButtonTextAlignment);
            $this->registerButtonWidth($attrs, $nativeButtonMarker, $logicalControl, $context, $participation);
        }
        if ( 'core/button' === $name
            && (
                1 === preg_match('/(?:^|\s)(blocks-engine-native-button-alignment-(?:start|end|left|center|right))(?:\s|$)/', (string) ($attrs['className'] ?? ''), $alignmentMarker)
                // A user-agent painted button needs its chrome guard even
                // without an author selector projection.
                || ( '' === $context->selectorProjections->controlMarker($logicalControlPath)
                    && $this->generatedStyleProjector->savesAnyUserAgentChrome($logicalControl, $attrs) )
            )
        ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), ...$this->generatedStyleProjector->registerNativeButtonChromeGuards(
                $context->authorStyles->allocateMarker('native-button'),
                $logicalControl,
                $context->generatedStyles,
                '' !== trim((string) ($attrs['style']['color']['background'] ?? '')),
                $attrs
            ));
        }
        if ( 'core/button' === $name ) {
            $presentation = $this->buttonTypeRulePresentation($logicalControl);
            if ( 'a' === strtolower($logicalControl->tagName) && ! isset($attrs['style']['typography']['textDecoration']) ) {
                $presentation = array_merge_recursive($this->buttonLinkDecoration($logicalControl), $presentation);
            }
            if ( array() !== $presentation ) {
                $marker = $context->selectorProjections->controlMarker($logicalControlPath);
                if ( '' === $marker ) {
                    $marker = $context->authorStyles->allocateMarker('native-button');
                }
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $marker);
                $this->generatedStyleProjector->registerButtonLinkPresentation($marker, $presentation, $context->generatedStyles);
            }
        }
        return $attrs;
    }

    /**
     * Paths of the elements that render a button's visible label.
     *
     * @return array<int, string>
     */
    private static function buttonLabelPaths(DOMElement $sourceElement, ?DOMElement $logicalControl, string $label): array
    {
        $label = trim(html_entity_decode(strip_tags($label), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        if ( '' === $label ) {
            return array();
        }

        $paths = array();
        foreach ( array( $sourceElement, $logicalControl ) as $host ) {
            if ( ! $host instanceof DOMElement ) {
                continue;
            }
            foreach ( $host->getElementsByTagName('*') as $candidate ) {
                if ( ! $candidate instanceof DOMElement ) {
                    continue;
                }
                if ( trim($candidate->textContent ?? '') !== $label ) {
                    continue;
                }
                $path = $candidate->getNodePath() ?? '';
                if ( '' !== $path ) {
                    $paths[$path] = true;
                }
            }
        }

        return array_keys($paths);
    }

    private static function hasStandaloneButtonLabel(DOMElement $control): bool
    {
        $label = trim($control->textContent ?? '');
        if ( '' === $label ) {
            return false;
        }
        $spans = $control->getElementsByTagName('span');
        if ( 1 !== $spans->length || ! $spans->item(0) instanceof DOMElement ) {
            return false;
        }
        return $label === trim($spans->item(0)->textContent ?? '');
    }

    private function buttonLabelHasAuthoredColor(
        DOMElement $sourceElement,
        ?DOMElement $logicalControl,
        string $label,
        string $presentationPath,
        string $logicalControlPath
    ): bool
    {
        // A label flattened to plain text no longer owns a separate paint surface.
        if (1 !== preg_match('/<(?:span|mark|font|em|strong|b|i|small)\b[^>]*\s(?:class|style|color)=/i', $label)) {
            return false;
        }
        $paths = array_fill_keys(self::buttonLabelPaths($sourceElement, $logicalControl, $label), true);
        if ( array() === $paths ) {
            return false;
        }
        foreach ( array( $sourceElement, $logicalControl ) as $host ) {
            if ( ! $host instanceof DOMElement ) {
                continue;
            }
            foreach ( $host->getElementsByTagName('*') as $candidate ) {
                $candidatePath = $candidate instanceof DOMElement ? ($candidate->getNodePath() ?? '') : '';
                if ( $candidate instanceof DOMElement
                    && $candidatePath !== $presentationPath
                    && $candidatePath !== $logicalControlPath
                    && isset($paths[$candidatePath])
                    && array() !== $this->styleResolver->authorDeclaredPropertyValues($candidate, array( 'color' ))
                ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Projects the `width` attribute {@see LayoutParticipation::widthPreset()}
     * already decided into generated CSS. core/button's `dimensions.width`
     * support is `__experimentalSkipSerialization`, so the canonical attribute
     * never produces CSS on its own — this is the explicit collaborator that
     * makes it render: the 25/50/75 branch fills the control as a flex item
     * inside `.wp-block-buttons`, and the 100 branch blockifies the wrapper
     * chain so the percentage resolves against a definite ancestor.
     *
     * @param array<string, mixed> $attrs
     */
    private function registerButtonWidth(array $attrs, string $marker, DOMElement $sourceControl, SourceBlockAttributeProjectionContext $context, ?LayoutParticipation $participation): void
    {
        $buttonWidth = (int) ($attrs['width'] ?? 0);
        if ( ! in_array($buttonWidth, array( 25, 50, 75, 100 ), true) ) {
            return;
        }
        if ( 100 === $buttonWidth ) {
            foreach ( $this->styleResolver->authorDeclaredPropertyValues($sourceControl, array( 'width' ))['width'] ?? array() as $value ) {
                if ( '100%' !== CssValueInspector::comparable($value) ) {
                    return;
                }
            }
        }
        $this->generatedStyleProjector->registerButtonWidth($marker, $buttonWidth, $context->generatedStyles, $participation);
    }

    /** @param array<int, array<string, mixed>> $innerBlocks */
    private function isAtomicInlineChildFlow(DOMElement $element, array $innerBlocks): bool
    {
        $children = array();
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $children[] = $child;
            } elseif ( '' !== trim((string) ($child->textContent ?? '')) ) {
                return false;
            }
        }
        if ( count($children) < 2 || count($children) !== count($innerBlocks) ) {
            return false;
        }
        foreach ( $children as $child ) {
            $display = CssValueInspector::comparable((string) (SourceDeclarations::parse($child->getAttribute('style'))['display'] ?? ''));
            if ( ! in_array($display, array( 'inline-block', 'inline-flex', 'inline-grid', 'inline-table' ), true) ) {
                return false;
            }
        }
        return true;
    }

    private function sourceAnchorHasNoTextDecoration(DOMElement $anchor): bool
    {
        return 'none' === $this->resolvedTextDecorationLine($anchor, true);
    }

    /** @return array<string,mixed> */
    public function syntheticInlineParagraphAttributes(DOMElement $container, bool $inheritsWrapperTypography = false): array
    {
        // This carrier adds neither a source box nor a typography boundary.
        // In particular, a theme's paragraph rules must not interrupt the
        // typography of an inline source wrapper lowered to a group. Keep
        // inheritance live so responsive wrapper declarations still apply.
        $attrs = array('className' => self::SYNTHETIC_PARAGRAPH_CLASS);
        if ($inheritsWrapperTypography) {
            $attrs['style'] = array(
                'typography' => array(
                    'fontSize' => 'inherit',
                    'fontWeight' => 'inherit',
                    'lineHeight' => 'inherit',
                    'fontFamily' => 'inherit',
                ),
                'color' => array('text' => 'inherit'),
            );
        }
        if ($this->carriesInlineFlowLinkRun($container)) {
            $attrs['className'] .= ' ' . self::INLINE_ANCHOR_CARRIER_CLASS;
        }
        $anchors = $container->getElementsByTagName('a');
        if (0 === $anchors->length) return $attrs;
        foreach ($anchors as $anchor) if (!$anchor instanceof DOMElement || !$this->sourceAnchorHasNoTextDecoration($anchor)) return $attrs;
        $attrs['className'] .= ' ' . self::SYNTHETIC_ANCHOR_UNDECORATED_CLASS;
        return $attrs;
    }

    /**
     * Resolves the computed `text-decoration-line` an element's authored
     * cascade produces, following an explicit `inherit` keyword up the
     * ancestor chain the way a browser would.
     *
     * `text-decoration-line` is NOT an inherited property: an element with no
     * authored declaration for it computes to the initial value `none`
     * regardless of its ancestors' values. The one exception is the anchor
     * LEAF itself — a plain `<a>` with no authored declaration at all still
     * renders underlined because of the user-agent stylesheet's `a { text-
     * decoration: underline }` rule, which this resolver has no visibility
     * into, so an undeclared leaf is left unresolved (conservative "has
     * decoration").
     *
     * This is what makes Tailwind Preflight's `a { text-decoration: inherit }`
     * reset actually resolve to `none`: the keyword sends resolution to the
     * anchor's parent, which is ordinarily a plain, undeclared element whose
     * computed value is the non-anchor initial `none` — not an unresolved
     * inheritance in need of a grandparent's value.
     *
     * @return string the line keywords, 'none', or '' when the authored cascade never
     *                resolves (an undeclared leaf, or an unresolvable
     *                revert/revert-layer keyword) — callers treat '' as "has
     *                decoration".
     */
    private function resolvedTextDecorationLine(DOMElement $element, bool $isLeaf): string
    {
        $declared = null;
        // Decoration determines the generated anchor carrier, even for an
        // otherwise ordinary link that the presentation fast path skips.
        foreach ( $this->styleResolver->cascade->declarations($element) as $property => $value ) {
            if ( 'text-decoration' === $property || 'text-decoration-line' === $property ) {
                $declared = CssValueInspector::comparable($this->styleResolver->customProperties->resolve($value));
            }
        }

        if ( null === $declared ) {
            return $isLeaf ? '' : 'none';
        }

        return $this->textDecorationLine($element, $declared);
    }

    /** The line a declared value computes to on $element; '' as in {@see self::resolvedTextDecorationLine()}. */
    private function textDecorationLine(DOMElement $element, string $declared): string
    {
        if ( preg_match_all('/\b(?:underline|overline|line-through)\b/', $declared, $lines) ) {
            return implode(' ', $lines[0]);
        }
        if ( 'inherit' === $declared ) {
            return $element->parentNode instanceof DOMElement
                ? $this->resolvedTextDecorationLine($element->parentNode, false)
                : 'none';
        }
        if ( in_array($declared, array( 'none', 'initial', 'unset' ), true) ) {
            return 'none';
        }

        // `revert`/`revert-layer` resolve against the UA/previous-layer
        // cascade, which this resolver cannot evaluate generically.
        return '';
    }

    /**
     * The decoration a source link renders with, per condition stack (empty
     * key: at rest), when it draws a line under any of them. Core's button
     * element style sets `text-decoration:none`, which hides the user-agent
     * underline and outranks an authored type selector. Interaction states
     * stay with their projected author rules.
     *
     * @return array<string, list<string>> Declarations, weakest first.
     */
    private function buttonLinkDecoration(DOMElement $anchor): array
    {
        if ( ! $this->linkDecorationReachesLabel($anchor) ) {
            return array();
        }
        $groups = $this->styleResolver->conditionalStyle()->authoredControlPresentation(
            $anchor,
            array( 'all', 'text-decoration', 'text-decoration-line', 'text-decoration-style', 'text-decoration-color', 'text-decoration-thickness' )
        );
        $drawsLine = $anchor->hasAttribute('href')
            && array() === array_intersect_key($groups[''] ?? array(), array( 'all' => true, 'text-decoration' => true, 'text-decoration-line' => true ));
        $decoration = $drawsLine ? array( '' => array( 'text-decoration-line:underline' ) ) : array();
        foreach ( $groups as $conditions => $declarations ) {
            $line = 'none';
            foreach ( $declarations as $property => $value ) {
                $value = CssValueInspector::withoutImportant($value);
                if ( 1 === preg_match('/[{}<>;]/', $value) ) {
                    continue;
                }
                if ( in_array($property, array( 'all', 'text-decoration', 'text-decoration-line' ), true) ) {
                    $declared = CssValueInspector::comparable($this->styleResolver->customProperties->resolve($value, $anchor));
                    $line = $this->textDecorationLine($anchor, $declared);
                    if ( in_array($declared, array( 'inherit', 'initial', 'unset', 'revert', 'revert-layer' ), true) ) {
                        // The keyword would read the saved wrapper, or a
                        // RichText host in the editor, not the source link.
                        $line = '' === $line ? ( $anchor->hasAttribute('href') ? 'underline' : 'none' ) : $line;
                        $value = $line;
                        $property = 'all' === $property ? 'text-decoration' : $property;
                    }
                }
                $decoration[ $conditions ][] = $property . ':' . $value;
            }
            $drawsLine = $drawsLine || 'none' !== $line;
        }

        return $drawsLine ? $decoration : array();
    }

    /**
     * What tag rules (`article a{font-size:16px}`) give a control, for the
     * properties they also change under a condition, per condition stack.
     * Core's button element style outranks a tag rule. A constant value is
     * saved on the block and wins there; one that varies has no block
     * attribute and is restated above core's.
     *
     * @return array<string, list<string>> Declarations, weakest first.
     */
    private function buttonTypeRulePresentation(DOMElement $control): array
    {
        $family = static fn (string $property): string => preg_match('/^(?:background|border|padding)/', $property, $match) ? $match[0] : $property;
        $groups = $this->styleResolver->conditionalStyle()->authoredControlPresentation($control, self::CORE_BUTTON_ELEMENT_PROPERTIES, true);
        $varying = array();
        foreach ( $groups as $conditions => $declarations ) {
            if ( '' !== $conditions ) {
                $varying += array_flip(array_map($family, array_keys($declarations)));
            }
        }
        $presentation = array();
        foreach ( $groups as $conditions => $declarations ) {
            foreach ( $declarations as $property => $value ) {
                // A URL would resolve against the generated stylesheet.
                if ( isset($varying[ $family($property) ]) && 1 !== preg_match('/[{}<>;]|url\(/i', $value) ) {
                    $presentation[ $conditions ][] = $property . ':' . $value;
                }
            }
        }

        return $presentation;
    }

    /**
     * Whether a link's decoration paints its label. A decoration does not
     * propagate into an atomic inline, floated or out-of-flow box, so a link
     * around such a box (a native button, say) shows no line.
     */
    private function linkDecorationReachesLabel(DOMElement $anchor): bool
    {
        $label = trim($anchor->textContent);
        $host = $anchor;
        while ( ( $box = $host->firstElementChild ) instanceof DOMElement ) {
            while ( $box instanceof DOMElement && trim($box->textContent) !== $label ) {
                $box = $box->nextElementSibling;
            }
            if ( ! $box instanceof DOMElement ) {
                break;
            }
            $style = $this->styleResolver->structuralPresentationDeclarations($box);
            $display = CssValueInspector::declared($style, 'display');
            if ( '' === $display && 'button' === strtolower($box->tagName) ) {
                $display = 'inline-block';
            }
            if ( in_array(CssValueInspector::declared($style, 'position'), array( 'absolute', 'fixed' ), true) ) {
                return false;
            }
            // A flex or grid item is blockified and ignores float.
            if ( ! $this->isDirectChildOfAuthorOwnedLayout($box)
                && ( in_array($display, array( 'inline-block', 'inline-flex', 'inline-grid', 'inline-table' ), true)
                    || in_array(CssValueInspector::declared($style, 'float'), array( 'left', 'right', 'inline-start', 'inline-end' ), true) ) ) {
                return false;
            }
            $host = $box;
        }

        return true;
    }

    /**
     * Whether a plain anchor's outer display resolves to a block-level box
     * even though nothing authored ever says so on the anchor itself.
     *
     * A source anchor with its own authored `display` (however it resolves)
     * reaches the materialized markup through the ordinary author-stylesheet
     * projection, which still matches the anchor's retained class/tag
     * selector once it is promoted into a synthetic paragraph carrier -- so
     * there is nothing invisible to reproduce there. An anchor with NO
     * authored `display` of its own, however, computes to the UA
     * stylesheet's `inline` default only when it stays an inline-level box;
     * CSS blockifies it to a block-level box when its parent establishes
     * flex or grid layout, independent of any single selector. That
     * blockification is real geometry (measured on harrykahanhai's "Listen"
     * section: 16px vs 14px line height) with no authored rule of its own
     * to survive the carrier, so it must be reproduced here the same way
     * #1899 reproduces a resolved-`none` text-decoration.
     */
    private function sourceAnchorResolvesToBlockDisplay(DOMElement $anchor): bool
    {
        $ownDisplay = CssValueInspector::comparable((string) ($this->styleResolver->structuralPresentationDeclarations($anchor)['display'] ?? ''));

        return '' === $ownDisplay && $this->isDirectChildOfAuthorOwnedLayout($anchor);
    }

    /**
     * Whether the author stylesheet, at any viewport, states only text
     * presentation on $anchor: properties that style its glyphs and nothing
     * that sizes, places or paints its box (margins, padding, borders,
     * backgrounds, outlines, dimensions, flex or grid placement). A reset
     * that zeroes margin, padding or border (`*{margin:0}`) leaves no box
     * either, and box-sizing has nothing to size without them.
     */
    private function anchorStatesOnlyTextPresentation(DOMElement $anchor): bool
    {
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($anchor, null) as $property => $values ) {
            if ( in_array($property, array( 'box-sizing', 'color', 'cursor', 'hyphens', 'letter-spacing', 'line-height', 'overflow-wrap', 'white-space', 'word-break', 'word-spacing' ), true)
                || 1 === preg_match('/^(?:font|text-(?:decoration|underline|transform|shadow|rendering)|transition)(?:-|$)/', $property) ) {
                continue;
            }
            if ( 1 !== preg_match('/^(?:margin|padding|border)(?:-|$)/', $property) ) {
                return false;
            }
            foreach ( $values as $value ) {
                if ( CssValueInspector::isNonZero(CssValueInspector::withoutImportant($value)) ) {
                    return false;
                }
            }
        }

        return true;
    }

    private function anchorPrecedesBlock(DOMElement $anchor): bool
    {
        // Navigation lowering owns the layout of brand links beside a list.
        // The list becomes a Navigation block, not an ordinary following Group.
        $parent = $anchor->parentNode;
        if ( $parent instanceof DOMElement
            && ( 'nav' === strtolower($parent->tagName) || 'navigation' === strtolower(SourceDom::attr($parent, 'role')) ) ) {
            return false;
        }
        $next = $anchor->nextSibling;
        while ( $next instanceof \DOMText && '' === trim($next->textContent) ) {
            $next = $next->nextSibling;
        }
        // A following flow container or heading can overlap the boxless root.
        // Paragraphs, lists and shell landmarks have separate lowering owners;
        // changing their preceding links also changes shared-shell identity.
        if ( ! $next instanceof DOMElement
            || ! in_array(strtolower($next->tagName), array('div', 'section', 'article', 'aside', 'main', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'), true)
            || in_array(strtolower(SourceDom::attr($next, 'role')), array('banner', 'navigation', 'contentinfo'), true) ) {
            return false;
        }
        $display = CssValueInspector::comparable((string) ($this->styleResolver->structuralPresentationDeclarations($next)['display'] ?? ''));
        return in_array($display, array('', 'block', 'flex', 'grid', 'flow-root', 'table'), true);
    }

    /**
     * Whether the carrier of $container's content holds direct links that
     * lay out in plain inline flow at every viewport. Such links own no
     * flex/grid slot, so the carrier keeps a focusable inline box instead of
     * the boxless one layout-owning links need: an editor cannot focus a
     * display:contents RichText root, and clicking it selects the parent.
     */
    private function carriesInlineFlowLinkRun(DOMElement $container): bool
    {
        $flow = array( 'display' => array( '', 'block', 'flow-root', 'list-item', 'inline', 'inline-block' ) );
        $hasLink = false;
        foreach ( $container->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) continue;
            $hasLink = $hasLink || 'a' === strtolower($child->tagName);
            if ( ! $this->declaresOnlyAtAnyViewport($child, self::INLINE_FLOW_DECLARATIONS) ) return false;
        }

        return $hasLink && $this->declaresOnlyAtAnyViewport($container, $flow);
    }

    /** @param array<string, array<int, string>> $allowed Values each property may take, '' standing for undeclared. */
    private function declaresOnlyAtAnyViewport(DOMElement $element, array $allowed): bool
    {
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array_keys($allowed));
        $declared['display'][] = (string) ($this->styleResolver->structuralPresentationDeclarations($element)['display'] ?? '');
        foreach ( $declared as $property => $values ) {
            foreach ( $values as $value ) {
                if ( ! in_array(CssValueInspector::comparable((string) $value), $allowed[ $property ] ?? array( '' ), true) ) return false;
            }
        }

        return true;
    }

    private function isDirectChildOfAuthorOwnedLayout(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }

        $parentDisplay = CssValueInspector::comparable((string) ($this->styleResolver->structuralPresentationDeclarations($parent)['display'] ?? ''));

        return in_array($parentDisplay, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true);
    }

    /**
     * A boxless carrier around a link takes a block box in the editor canvas,
     * so the editor can focus it (EngineSupportCss). Where that box would lay
     * out differently from the link alone, restate on it what the link owned:
     * - the link's own margins, which the front end applies in place of the
     *   margins the layout gives the carrier: the box takes none on those
     *   sides. A universal reset's zero margin loses to the carrier's
     *   inherited copy on the front end, so only a non-zero margin counts.
     * - in a flex or grid container, where the box becomes the item and its
     *   margins no longer collapse with the link's, the link drops the copy
     *   it inherited, and the box takes the link's item placement (a
     *   `Read more` link's `order`) unless the source switches it under a
     *   media query.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withEditorCarrierBox(array $attrs, DOMElement $anchor, GeneratedSupportStylesheetState $generatedStyles): array
    {
        $classes = SourceDom::tokens((string) ($attrs['className'] ?? ''));
        if ( in_array(self::SOURCE_BOX_PARAGRAPH_CLASS, $classes, true) || in_array(self::INLINE_ANCHOR_CARRIER_CLASS, $classes, true) ) {
            return $attrs;
        }
        $sides = array(
            'margin' => array( 'top', 'right', 'bottom', 'left' ),
            'margin-block' => array( 'top', 'bottom' ),
            'margin-inline' => array( 'right', 'left' ),
            'margin-top' => array( 'top' ), 'margin-block-start' => array( 'top' ),
            'margin-right' => array( 'right' ), 'margin-inline-end' => array( 'right' ),
            'margin-bottom' => array( 'bottom' ), 'margin-block-end' => array( 'bottom' ),
            'margin-left' => array( 'left' ), 'margin-inline-start' => array( 'left' ),
        );
        $owned = array();
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($anchor, array_keys($sides)) as $property => $values ) {
            foreach ( $values as $value ) {
                if ( CssValueInspector::isNonZero(CssValueInspector::withoutImportant($value)) ) {
                    $owned += array_fill_keys($sides[$property], true);
                }
            }
        }
        $box = array();
        $link = array();
        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
            if ( isset($owned[$side]) ) {
                $box['margin-' . $side] = '0';
            } else {
                $link['margin-' . $side] = '0';
            }
        }
        if ( $this->isDirectChildOfAuthorOwnedLayout($anchor) ) {
            foreach ( self::ITEM_PLACEMENT_PROPERTIES as $property ) {
                $declared = $this->styleResolver->conditionalStyle()->declaredPresentation($anchor, $property);
                if ( $declared->isConditional() ) {
                    $box = array_diff_key($box, array_flip(self::ITEM_PLACEMENT_PROPERTIES));
                    break;
                }
                $value = CssValueInspector::withoutImportant($declared->base());
                if ( '' !== $value ) {
                    $box[$property] = $this->styleResolver->customProperties->resolve($value);
                }
            }
        } else {
            $link = array();
        }
        if ( array() === $box && array() === $link ) {
            return $attrs;
        }
        $analyzer = $this->styleResolver->stylesheetRuleAnalyzer();
        $css = $analyzer->cssDeclarationString($box) . '|' . $analyzer->cssDeclarationString($link);
        $className = self::EDITOR_CARRIER_BOX_CLASS_PREFIX . substr(hash('sha256', $css), 0, 16);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $className);
        $selector = ':root .editor-styles-wrapper p.' . $className . '[contenteditable="true"]';
        $generatedStyles->registerEditorCarrierBox($className, (array() === $box ? '' : $selector . '{' . $analyzer->cssDeclarationString($box) . '}')
            . (array() === $link ? '' : $selector . '>a{' . $analyzer->cssDeclarationString($link) . '}'));
        return $attrs;
    }

    /** @param array<string, mixed> $attrs @return array<string, mixed> */
    private function withSyntheticHeaderAnchorCarrier(array $attrs, DOMElement $anchor, GeneratedSupportStylesheetState $generatedStyles): array
    {
        if ( null === SourceDom::ancestorElement($anchor, 'header') ) {
            return $attrs;
        }
        $direct = SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($anchor));
        $declarations = array();
        $paragraphInherits = false;
        if ( 'inherit' === strtolower(trim((string) ($direct['color'] ?? ''))) ) {
            $inheritedColor = $this->styleResolver->typography()->authoredInheritedPropertyWinner($anchor, 'color');
            $ownedColor = '' === $inheritedColor ? '' : $this->nativeCarrierTextColor($attrs, $inheritedColor);
            if ( '' !== $ownedColor && ! $this->declaresColorBelowHeader($anchor) ) {
                // The colour comes from the header or the page, and another
                // page can give the same header another one. The paragraph
                // passes it on, against author rules for `p` it did not have
                // in the source, until the editor sets a colour on it.
                $paragraphInherits = true;
                $declarations['color'] = 'inherit';
            } elseif ( '' !== $ownedColor ) {
                // The paragraph stands in for the anchor's parent, so it owns
                // the colour the anchor inherits as its native text colour and
                // the anchor keeps inheriting: an editor's colour on the
                // paragraph, or on a group around it, then reaches the text.
                $attrs['style']['color']['text'] = $ownedColor;
                $declarations['color'] = 'inherit';
            } elseif ( '' !== $inheritedColor ) {
                $declarations['color'] = $inheritedColor;
            }
        }
        foreach ( array( 'display', 'align-items', 'justify-content' ) as $property ) {
            $value = trim((string) ($direct[$property] ?? ''));
            // A value the source switches under a media query stays with the
            // author rules: restating only its base value on the carrier
            // would outrank the source's own breakpoint switch.
            if ( array() !== $this->styleResolver->conditionalStyle()->declaredPresentation($anchor, $property)->conditional() ) {
                continue;
            }
            if ( '' !== $value && ! str_contains(strtolower($value), '!important') ) {
                $declarations[$property] = $this->styleResolver->customProperties->resolve($value);
            }
        }
        $responsiveGaps = array();
        $gaps = $this->styleResolver->specificityResolvedGapDeclarations($anchor);
        foreach ( array('row-gap', 'column-gap') as $property ) {
            $value = $gaps[$property] ?? '';
            $spacing = $this->styleResolver->conditionalStyle()->responsiveSpacing($anchor, $property, 'normal');
            if ( ! CssValueInspector::isImportant($value) && ('' !== $value || array() !== $spacing['conditional']) ) {
                $declarations[$property] = array() === $spacing['conditional'] ? $this->styleResolver->customProperties->resolve($value) : $spacing['base'];
            }
            foreach ( $spacing['conditional'] as $query => $gap ) {
                $responsiveGaps[] = array($query, $property . ':' . $gap);
            }
        }
        if ( array() === $declarations && array() === $responsiveGaps ) {
            return $attrs;
        }
        $css = $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations);
        $className = self::SYNTHETIC_HEADER_ANCHOR_CLASS_PREFIX . substr(hash('sha256', $css . ($paragraphInherits ? '|inherits' : '')
            . (array() === $responsiveGaps ? '' : serialize($responsiveGaps))), 0, 16);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $className);
        $selector = 'p.' . $className . '>a';
        $rules = $selector . '{' . $css . '}' . ($paragraphInherits ? 'p.' . $className . ':not(.has-text-color){color:inherit!important}' : '');
        foreach ( $responsiveGaps as [$query, $gap] ) {
            $rule = $selector . '{' . $gap . '}';
            foreach ( array_reverse(explode('{', $query)) as $condition ) {
                $rule = $condition . '{' . $rule . '}';
            }
            $rules .= "\n" . $rule;
        }
        $generatedStyles->registerSyntheticHeaderAnchor($className, $rules);
        return $attrs;
    }

    /** Whether a box between the anchor and its header declares a text colour. */
    private function declaresColorBelowHeader(DOMElement $anchor): bool
    {
        for ( $box = $anchor->parentNode; $box instanceof DOMElement && 'header' !== strtolower($box->tagName); $box = $box->parentNode ) {
            if ( array() !== $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($box, array( 'color' ))
                || isset(SourceDeclarations::parse($box->getAttribute('style'))['color']) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The block colour value a synthetic anchor paragraph can own for the
     * colour its anchor inherits; '' when the paragraph already has a colour
     * or the value is no explicit colour (an unresolved variable or a
     * CSS-wide keyword).
     *
     * @param array<string, mixed> $attrs
     */
    private function nativeCarrierTextColor(array $attrs, string $inheritedColor): string
    {
        if ( isset($attrs['textColor']) || '' !== trim((string) ($attrs['style']['color']['text'] ?? '')) ) {
            return '';
        }
        $resolved = trim($this->styleResolver->customProperties->resolve($inheritedColor));
        if ( '' === $resolved || CssValueInspector::isImportant($resolved)
            || 1 === preg_match('/var\(\s*--(?!wp--preset--)/i', $resolved)
            || in_array(strtolower($resolved), array( 'inherit', 'unset', 'initial', 'revert', 'revert-layer', 'currentcolor', 'transparent' ), true) ) {
            return '';
        }

        return trim((string) ($this->styleResolver->styleAttributeMapper()->map(array( 'color' => $resolved ))['style']['color']['text'] ?? ''));
    }

    /**
     * Whether an author rule names the tag as a type with an effect a `div`
     * would not already have. `display:block` (the normalize.css reset for
     * sectioning tags) is a div's own display.
     */
    private static function authorCssSelectsTag(AuthorStyleAnalysis $authorStyles, string $tagName): bool
    {
        $pattern = '/(?<![\w.#-])' . preg_quote($tagName, '/') . '(?![\w-])/i';
        foreach ( $authorStyles->styleRules() as $rule ) {
            $declarations = (array) ( $rule['declarations'] ?? array() );
            if ( 1 === count($declarations) && 'block' === strtolower(trim((string) ( $declarations['display'] ?? '' ))) ) {
                continue;
            }
            foreach ( (array) ( $rule['selectors'] ?? array() ) as $selector ) {
                $text = is_array($selector) ? (string) ( $selector['selector'] ?? '' ) : (string) $selector;
                // Attribute values and strings can hold the word; strip them first.
                $text = preg_replace('/\[[^\]]*\]|"[^"]*"|\'[^\']*\'/', '', $text) ?? $text;
                if ( 1 === preg_match($pattern, $text) ) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function semanticGroupTagName(DOMElement $element): ?string
    {
        $tag = strtolower($element->tagName);
        if ( ShellLandmarkPolicy::isSemanticGroupTag($tag) ) {
            return $tag;
        }
        $landmark = ShellLandmarkPolicy::elementLandmarkKind($element);
        return in_array($landmark, array( 'header', 'footer' ), true) ? $landmark : null;
    }
}
