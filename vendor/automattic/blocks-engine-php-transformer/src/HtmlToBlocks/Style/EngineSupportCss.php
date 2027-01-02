<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\AnchorLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ImageLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\StandaloneBreakLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\TextLeafElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\EmptyVisualSpacerLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\FormFieldFrame;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\UserAgentMarginBox;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\InertCanvasLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\LayoutTableLowering;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RowlessTableLowering;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\CoveringImageLayerCss;
use Automattic\BlocksEngine\PhpTransformer\Support\FillImageFigureCss;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ElementConversionPrelude;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\FallbackEmitter;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ButtonLinkDispatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RichTextElementConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\LinkWrapperPropagator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\BreadcrumbTrailRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ButtonsPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CoverPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\TabsPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\MediaTextPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationResponsiveProjection;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LayoutShellBlockGenerator;

/**
 * Marker-class engine-support CSS gated on serialized block markup.
 *
 * It reads only marker classes in emitted markup. The after-author methods
 * tag their own
 * {@see CascadeRule} layer, per {@see CascadeLayer}; the compiler only
 * collects and orders what it is handed, it does not decide where a
 * contribution belongs.
 */
final class EngineSupportCss
{
    /** @param array<string, string> $resets Only containing-block properties the ancestor authors. */
    public static function responsiveOverlayContainingBlockRule(string $marker, array $resets): string
    {
        $declarations = array();
        foreach ($resets as $property => $value) {
            $declarations[] = $property . ':' . $value;
        }
        return ':root .' . $marker . ':has(.wp-block-navigation__responsive-container.is-menu-open){' . implode(';', $declarations) . '}';
    }

    /** Serialized metadata of a Group that publishes as a native `<dialog>`. */
    public const NATIVE_DIALOG_SHELL = '"blocksEngineDialog":{"tagName":"dialog"';

    private const EMPTY_FLEX_ITEM_CLASS = EmptyVisualSpacerLowering::EMPTY_FLEX_ITEM_CLASS;

    private const EMPTY_FLEX_ITEM_COLUMN_CLASS = EmptyVisualSpacerLowering::EMPTY_FLEX_ITEM_COLUMN_CLASS;

    private const LAYOUT_TABLE_COLUMNS_CLASS = LayoutTableLowering::LAYOUT_TABLE_COLUMNS_CLASS;

    /** A native social row whose labels keep the source's text size, until an icon size preset is chosen. */
    private const LABELLED_SOCIAL_ROW = ':where(.has-visible-labels.blocks-engine-social-source-cluster:not(' . SocialSourceStyleProjector::SIZE_PRESETS . '))';

    /** Marks text whose own alignment must outrank the author's rules. */
    public const OWN_TEXT_ALIGNMENT_CLASS = 'blocks-engine-own-text-align';

    private const SLIDESHOW_GALLERY_CLASS = 'blocks-engine-slideshow-gallery';

    private const CSS_OWNED_LAYOUT_CLASS = AuthorLayoutOwnership::CSS_OWNED_LAYOUT_CLASS;

    private const CSS_OWNED_FLOW_CLASS = AuthorLayoutOwnership::CSS_OWNED_FLOW_CLASS;

    private const CSS_OWNED_GRID_CLASS = AuthorLayoutOwnership::CSS_OWNED_GRID_CLASS;

    /**
     * Non-inherited properties that paint an image box, relayed from a
     * box-less synthetic figure ({@see self::boxlessImageFigurePaintRelay()}).
     * `mask` and `animation` are shorthands: `inherit` reaches every longhand.
     */
    public const BOXLESS_FIGURE_RELAYED_PAINT = array(
        'opacity', 'filter', 'backdrop-filter', 'mix-blend-mode', 'isolation',
        'clip-path', 'mask', 'box-shadow', 'animation', 'transform-origin',
    );

    /** Whether a box-less figure relays this property, a longhand of it, or its `-webkit-` spelling. */
    public static function isBoxlessFigureRelayedPaint(string $property): bool
    {
        static $known = array();
        if ( isset($known[$property]) ) {
            return $known[$property];
        }
        $paint = false;
        foreach ( self::BOXLESS_FIGURE_RELAYED_PAINT as $relayed ) {
            $paint = $paint || $property === $relayed || str_starts_with($property, $relayed . '-') || $property === '-webkit-' . $relayed;
        }
        if ( count($known) >= 4096 ) $known = array();

        return $known[$property] = $paint;
    }


    /**
     * Synthesized boxes whose zero-margin reset ({@see self::coreDefaultResetCss()})
     * shares the flow revert's weight. Each converted document ships its own
     * stylesheet, so a later document's revert would otherwise win by order.
     */
    private const ZERO_MARGIN_BOX_CLASSES = array(
        SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS,
        SourceBlockAttributeProjector::SYNTHETIC_EMBED_FIGURE_CLASS,
        SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS,
        SourceBlockAttributeProjector::SYNTHETIC_FILL_VIDEO_FIGURE_CLASS,
        HtmlCompilation::LOWERED_PARAGRAPH_CLASS,
    );

    /**
     * Boxes with their own margin default listed only in a document that
     * serializes them, so a document without one keeps its flow revert
     * selectors byte for byte.
     */
    private const DOCUMENT_OWN_MARGIN_BOX_CLASSES = array(
        SourceBlockAttributeProjector::SYNTHETIC_RATIO_VIDEO_FIGURE_CLASS,
        SourceBlockAttributeProjector::SYNTHETIC_AUTO_VIDEO_FIGURE_CLASS,
        FormFieldFrame::PARAGRAPH_CLASS,
        UserAgentMarginBox::FIGURE_CLASS,
        UserAgentMarginBox::DESCRIPTION_LIST_CLASS,
        UserAgentMarginBox::PLAIN_GALLERY_CLASS,
    );

    /**
     * @return list<string>
     */
    public function beforeAuthorCss(string $serializedBlocks): array
    {
        $parts = array();
        if ( str_contains($serializedBlocks, RichTextMaterializer::CONDITIONAL_MARK_PAINT_CLASS) ) {
            // Neutralize UA mark paint without competing with projected rules
            // or an editor's inline color.
            $parts[] = ':where(mark.' . RichTextMaterializer::CONDITIONAL_MARK_PAINT_CLASS . '){background-color:transparent;color:inherit}';
        }
        if ( str_contains($serializedBlocks, FormFieldFrame::INLINE_CLASS) ) {
            // Zero specificity: the source's own display still wins.
            $parts[] = ':where(.' . FormFieldFrame::INLINE_CLASS . '){display:inline}';
        }
        if ( str_contains($serializedBlocks, self::NATIVE_DIALOG_SHELL) ) {
            // The user agent's `margin:auto` centers an open dialog, but Core's
            // `:where(.wp-site-blocks) > *` and `> :last-child` margins replace
            // it. Outrank both by a type; authored margins follow with a class
            // shim. Dropdown and source-placed dialogs reset their own box.
            $parts[] = 'dialog:not([data-blocks-engine-presentation],[data-blocks-engine-placement]){margin-block:revert}';
        }
        if ( str_contains($serializedBlocks, 'blocks-engine-image') ) {
            // Keep the responsive fallback below every authored constraint,
            // including when core/image inserts an anchor around the image.
            $parts[] = ':where(figure.blocks-engine-image > img,figure.blocks-engine-image > a > img){display:block;max-width:100%}';
        }
        $sourceSizeClass = ImageLowering::RESPONSIVE_IMAGE_SOURCE_SIZE_CLASS;
        if (str_contains($serializedBlocks, $sourceSizeClass)) {
            // WordPress can add attachment width/height as presentational hints.
            // Undo those hints without overriding author sizing or its max-width.
            // core/image carries the class on its figure, around a linked image too.
            $parts[] = ':where(img.' . $sourceSizeClass . ',figure.' . $sourceSizeClass . ' > img,figure.' . $sourceSizeClass . ' > a > img){width:auto;height:auto}';
        }
        if (str_contains($serializedBlocks, 'blocks-engine-stacked-buttons')) {
            // Preserve normal block flow even when the authored bar is inline-block.
            $parts[] = '.wp-block-buttons.blocks-engine-stacked-buttons>.wp-block-button{display:block;margin:0}';
        }
        if ( str_contains($serializedBlocks, self::OWN_TEXT_ALIGNMENT_CLASS) ) {
            // An inline alignment outranks every normal author rule. Core's
            // class for it, which the editor control also writes, does not.
            $marker = self::OWN_TEXT_ALIGNMENT_CLASS;
            foreach ( array( 'left', 'center', 'right' ) as $alignment ) {
                $parts[] = '.has-text-align-' . $alignment . ':is(.' . $marker . ',' . str_repeat('#' . $marker, 4) . '){text-align:' . $alignment . '}';
            }
        }
        if (str_contains($serializedBlocks, 'blocks-engine-decorated-text')) {
            $parts[] = '.blocks-engine-decorated-text{position:relative}.blocks-engine-decorated-text>[data-type$="/svg-artwork"]{position:static;margin:0}';
        }
        if ( str_contains($serializedBlocks, 'blocks-engine-accordion-panel') ) {
            // Core owns the panel's hidden state. Projected source display rules
            // describe its open box and must not expose padding or borders while
            // Core has concealed the panel. The id in `:is()` matches nothing
            // and outranks a repair that opens the panel by its source classes.
            $parts[] = '.blocks-engine-accordion-panel[hidden]:is([hidden],#blocks-engine-accordion-panel){display:none!important}';
        }
        if ( str_contains($serializedBlocks, 'has-visible-labels') ) {
            // Labelled links inherit their text size through the row, not core's
            // 24px icon size. Before author CSS, so a size on the row wins.
            $parts[] = '.wp-block-social-links' . self::LABELLED_SOCIAL_ROW . '{font-size:inherit}';
        }
        if (str_contains($serializedBlocks, 'blocks-engine-social-source-row')) {
            // A preset the owner chooses for icons at their files' sizes applies.
            $parts[] = ':root .blocks-engine-social-source-row{line-height:inherit}'
                . ':root .blocks-engine-social-source-row:where(:not(.' . SocialSourceStyleProjector::IMAGE_SIZE_CLASS . ':is(' . SocialSourceStyleProjector::SIZE_PRESETS . '))){font-size:inherit}';
            $parts[] = ':root .blocks-engine-social-source-row>:where(.wp-social-link)>a{line-height:inherit}';
            // The list and its items have no box here, so core's flex anchors would
            // stack in the source row. Authored displays still win.
            $parts[] = ':root .blocks-engine-social-source-row:where(.' . \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\SocialLinksPattern::INLINE_ITEMS_CLASS . ')>:where(.wp-social-link)>a{display:inline}';
        }
        if ( str_contains($serializedBlocks, AnchorLowering::IMAGE_LABEL_LINK_CARRIER_CLASS) ) {
            // Keep the anchor's source box (including flex/grid participation),
            // but give RichText a selectable root in the editor.
            $parts[] = self::inlineLayoutCarrierBoxCss(AnchorLowering::IMAGE_LABEL_LINK_CARRIER_CLASS, $serializedBlocks)
                . "\n" . ':where(.editor-styles-wrapper p.' . AnchorLowering::IMAGE_LABEL_LINK_CARRIER_CLASS . '[contenteditable]){display:block}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS) ) {
            // The paragraph stands for inline source content: an inline
            // element it was retagged from, or loose text. An inline box
            // lays out as that content did (in flow it shares the line; a
            // flex or grid parent blockifies it into the same item), and,
            // unlike display:contents, it can take focus, so the editor can
            // select and edit it. Layout-owning anchors keep their transparent
            // carrier; inline-flow anchors need a focusable RichText box.
            // A lowered block-level source wrapper keeps its block box.
            $parts[] = ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . ':not(.' . SourceBlockAttributeProjector::SOURCE_BOX_PARAGRAPH_CLASS . ')){display:inline}'
                . "\n" . ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . ':not(.' . SourceBlockAttributeProjector::SOURCE_BOX_PARAGRAPH_CLASS . '):has(>a)){display:contents}'
                . "\n" . ':where(p.' . SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS . '){display:inline}'
                // A parent's sibling-spacing rule (`.stack > * + *`) now matches the
                // carrier, whose margins do nothing as display:contents. The
                // anchor it stands for takes them instead, as in the source.
                . "\n" . ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . ':not(.' . SourceBlockAttributeProjector::SOURCE_BOX_PARAGRAPH_CLASS . '))>a{margin:inherit}'
                // In the editor canvas the boxless carrier is the RichText root,
                // and an element with no box cannot take focus: a click on its
                // text selected the group around it, so the text could not be
                // edited (#5797). There it takes a block box: its link is a
                // block, a flex or grid item the box becomes, or alone on its
                // line. One attribute's weight outranks only the boxless
                // defaults, so a carrier the front end boxes keeps that box.
                // What the link owned as the item is restated on the box
                // (SourceBlockAttributeProjector::withEditorCarrierBox()).
                . "\n" . ':where(:root .editor-styles-wrapper p.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . ':not(.' . SourceBlockAttributeProjector::SOURCE_BOX_PARAGRAPH_CLASS . ',.' . SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS . '):has(>a))[contenteditable="true"]{display:block}'
                // The link takes the paragraph's text colour, unless the
                // paragraph's own link colour control paints it.
                . "\n" . ':root :where(p.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . '.has-text-color:not(.has-link-color))>a{color:inherit}'
                . "\n" . ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . ')>a{text-decoration:underline}'
                . "\n" . ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . '.' . SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_UNDECORATED_CLASS . ')>a{text-decoration:none}'
                // A source anchor blockified by a flex/grid parent resolved to
                // display:block with no authored selector of its own to carry
                // that onto the carrier's <a> -- the UA default `inline` would
                // otherwise win and shrink its line height (see
                // SourceBlockAttributeProjector::sourceAnchorResolvesToBlockDisplay()).
                // Leave hidden links to the UA stylesheet, including when script
                // toggles the attribute after compilation.
                . "\n" . ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . '.' . SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_BLOCK_DISPLAY_CLASS . ')>a:not([hidden]){display:block}'
                // When that link paints and sizes no box of its own, the
                // carrier takes the item's block box so the editor can focus
                // it; the link then fills it, and takes no margin a second time.
                // A hidden link leaves the carrier boxless, so it adds no item.
                . "\n" . ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_BLOCK_DISPLAY_CLASS . '.' . SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS . '){display:contents}'
                . "\n" . ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_BLOCK_DISPLAY_CLASS . '.' . SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS . ':has(>a:not([hidden]))){display:block}'
                . "\n" . ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_BLOCK_DISPLAY_CLASS . '.' . SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS . ')>a{margin:0}'
                // Likewise any other inline element a flex/grid parent
                // blockified: as a block its own font sets the line box, and
                // the carrier's strut no longer adds height around it
                // (InlineContentElementConverter::isBlockifiedInlineItem()).
                . "\n" . ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . '.' . SourceBlockAttributeProjector::SYNTHETIC_BLOCKIFIED_ITEM_CLASS . ')>:not([hidden]){display:block}';
            if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::KEPT_TAG_ITEM_CLASS) ) {
                // The kept element takes the rules for its tag (`footer
                // small{order:3}`), so it has to be the item, as a link is. In
                // the editor the paragraph needs a box to take focus.
                $item = ':where(p.' . SourceBlockAttributeProjector::KEPT_TAG_ITEM_CLASS . ')';
                $parts[] = $item . '{display:contents}'
                    . "\n" . ':where(:root .editor-styles-wrapper p.' . SourceBlockAttributeProjector::KEPT_TAG_ITEM_CLASS . ')[contenteditable="true"]{display:block}';
            }
        }
        if (str_contains($serializedBlocks, RichTextMaterializer::BLOCK_WRAPPER_CLASS)) {
            // Zero specificity: any author display (flex, none) still wins.
            $parts[] = ':where(mark.' . RichTextMaterializer::BLOCK_WRAPPER_CLASS . '){display:block}';
        }
        // In the editor, a block line inside an inline wrapper can get an empty
        // line above and below it: the ends of the wrapper, split by the block.
        // As a block the wrapper has no such ends. Text before the wrapper
        // would lose its line to it, so a page with any keeps its wrappers.
        $line = '<mark\b[^>]*\bstyle=["\'][^>]*?display:block';
        $wrapper = '<(?:span|strong|em|a|mark)\b(?![^>]*display:block)[^>]*>';
        if ( 1 === preg_match('/' . $wrapper . '(?:\s*<[^>]*>)*?\s*' . $line . '/', $serializedBlocks)
            && 1 !== preg_match('/[^>\s]\s*' . $wrapper . '(?:[^<]*' . $wrapper . ')*[^<]*' . $line . '/', $serializedBlocks) ) {
            $parts[] = ':where(.editor-styles-wrapper [contenteditable] :is(span,strong,em,a,mark):has(mark[style*="display:block"])){display:block}';
        }
        if (str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_OUT_OF_FLOW_ITEM_CLASS)) {
            // An absolutely positioned item without offsets sits where its
            // flex or grid container's alignment puts it. As an inline box the
            // carrier is an item instead: the container aligns that empty,
            // zero-width item, and the element starts at its edge (a centred
            // 20px icon 10px too far along). Boxless, the element is the
            // container's own child again, in or out of flow. An icon the
            // author places in that container needs the same.
            $parts[] = ':where(p.' . SourceBlockAttributeProjector::SYNTHETIC_OUT_OF_FLOW_ITEM_CLASS . '){display:contents}'
                // In the editor canvas the carrier is the RichText root, which
                // needs a box to take focus. That box repeats the container's
                // layout and alignment, so the element keeps its position.
                . "\n" . ':where(:root .editor-styles-wrapper p.' . SourceBlockAttributeProjector::SYNTHETIC_OUT_OF_FLOW_ITEM_CLASS . ')[contenteditable="true"]{display:inherit;flex-direction:inherit;justify-content:inherit;justify-items:inherit;align-content:inherit;align-items:inherit}';
        }
        if (str_contains($serializedBlocks, BreadcrumbTrailRecognizer::SOURCE_SEPARATOR_CLASS)) {
            // The author's own generated content separates these items, or
            // nothing does; Core's character and its margins are not theirs.
            $parts[] = '.wp-block-breadcrumbs.' . BreadcrumbTrailRecognizer::SOURCE_SEPARATOR_CLASS . ' ol li::after{content:none;margin:0;opacity:1}';
        }
        if (str_contains($serializedBlocks, '<!-- wp:breadcrumbs ')) {
            // Any other trail's separator is the block's own character. The
            // rule that generated it in the source reaches Core's items too
            // and would draw it a second time.
            $parts[] = '.wp-block-breadcrumbs:not(.' . BreadcrumbTrailRecognizer::SOURCE_SEPARATOR_CLASS . ') ol li::before{content:none!important}';
        }
        if (str_contains($serializedBlocks, SourceBlockAttributeProjector::RETAINED_ITEM_CARRIER_CLASS)) {
            // The carrier and the item it keeps share the source classes, so
            // an author `::before` label for the item matches both and paints
            // twice. The retained item draws it; the carrier adds none.
            $carrier = '.' . SourceBlockAttributeProjector::RETAINED_ITEM_CARRIER_CLASS;
            $parts[] = $carrier . '::before,' . $carrier . '::after{content:none!important}';
        }
        if (str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_UNDECORATED_CLASS)) {
            $parts[] = ':root :where(.' . SourceBlockAttributeProjector::SYNTHETIC_ANCHOR_UNDECORATED_CLASS . ')>a{text-decoration:none}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_SVG_PARAGRAPH_CLASS) ) {
            // A standalone SVG becomes valid RichText image markup inside a
            // paragraph. Its source was a block box, so remove the paragraph's
            // otherwise-added line box without affecting inline SVG text.
            $parts[] = ':root p.' . SourceBlockAttributeProjector::SYNTHETIC_SVG_PARAGRAPH_CLASS . '{line-height:0!important}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::HIDDEN_RICH_TEXT_MARKER_CLASS) ) {
            $parts[] = ':root :where(.' . SourceBlockAttributeProjector::HIDDEN_RICH_TEXT_MARKER_CLASS . '){display:none!important}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS) ) {
            // core/image inserts a figure between a source flex/grid item and
            // the image. Keep the wrapper in the DOM for Gutenberg, but remove
            // its layout box so the source image retains its native replaced-
            // element min-content and flex-shrink behavior. A `hidden` figure
            // keeps the UA `display:none`, also when script toggles it later.
            $parts[] = ':root :where(figure.' . SourceBlockAttributeProjector::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS . ':not([hidden])){display:contents}'
                // Gutenberg selects the block root, not its img. A transparent
                // root has no hit-test box and cannot expose the image toolbar.
                . ':root .editor-styles-wrapper figure.' . SourceBlockAttributeProjector::SYNTHETIC_FLEX_IMAGE_FIGURE_CLASS . '.wp-block-image{display:block}';
            // The image's `max-width:none` competes with core's unlayered
            // image cap, so it is a core default reset (see coreDefaultResetCss()).
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_FILL_IMAGE_FIGURE_CLASS) ) {
            // The source image fills both axes of its parent. Its core/image
            // figure is an extra box; give that box the source's full inline
            // extent so the image's percentage width does not size from an
            // aspect-ratio-constrained, shrink-to-fit figure instead.
            $parts[] = ':root :where(figure.' . SourceBlockAttributeProjector::SYNTHETIC_FILL_IMAGE_FIGURE_CLASS . '){width:100%}'
                // Give Gutenberg a selectable block-root box over the same
                // containing block the source image fills. Keep the image's
                // authored flex/grid layout and percentage sizing intact.
                . FillImageFigureCss::CANVAS_DEFAULTS
                // Such an image, or the layer it fills, can sit underneath later
                // content. That content's boxes let clicks through to it where
                // they hold nothing themselves.
                . self::clickThroughToImage('>figure.' . SourceBlockAttributeProjector::SYNTHETIC_FILL_IMAGE_FIGURE_CLASS)
                // A linked image adds core's inline-block anchor between the
                // figure and the image. Shrink-to-fit, it sizes from the image
                // whose percentages size from it, so the fill collapses. Let
                // the anchor fill the figure so the image resolves against it.
                . ':root :where(figure.' . SourceBlockAttributeProjector::SYNTHETIC_FILL_IMAGE_FIGURE_CLASS . '.blocks-engine-linked-image-figure)>a{display:block;width:100%;height:100%}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::LAYER_FILL_IMAGE_FIGURE_CLASS) ) {
            $parts[] = self::clickThroughToImage('>.wp-block-group>figure.' . SourceBlockAttributeProjector::LAYER_FILL_IMAGE_FIGURE_CLASS);
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::LINK_POSITIONED_IMAGE_FIGURE_CLASS) ) {
            // Gutenberg writes `display:inline` on the link it renders in the
            // canvas. An inline link has no box for its image to fill.
            $parts[] = ':root .editor-styles-wrapper figure.' . SourceBlockAttributeProjector::LINK_POSITIONED_IMAGE_FIGURE_CLASS . '>a{display:block!important}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::COVERED_FILL_IMAGE_FIGURE_CLASS) ) {
            // The converse of a layer fill image: a later positioned layer
            // paints over the whole fill image. It keeps its place and lets
            // clicks through to the image where it holds nothing itself.
            $parts[] = CoveringImageLayerCss::CLICK_THROUGH;
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::FLOATED_BESIDE_CONTENT_IMAGE_FIGURE_CLASS) ) {
            // Core positions every canvas block, so the blocks beside a float
            // cover it there. Stack the image above them, as the page paints it.
            $parts[] = ':root .editor-styles-wrapper figure.' . SourceBlockAttributeProjector::FLOATED_BESIDE_CONTENT_IMAGE_FIGURE_CLASS . '.wp-block-image{position:relative!important;z-index:1}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::IMAGE_OVERLAY_LAYER_CLASS) ) {
            // A layout layer stacked over an image takes every click in
            // the canvas, where core gives each block `pointer-events:auto`.
            // Its own box and its layout containers let clicks through to the
            // image; the text, buttons and images inside keep core's value, as
            // do a container with a background of its own (a panel hides the
            // image beneath it) and an empty container's block appender.
            $parts[] = self::clickThroughLayer(':root .editor-styles-wrapper .block-editor-block-list__block.' . SourceBlockAttributeProjector::IMAGE_OVERLAY_LAYER_CLASS);
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::FULL_WIDTH_CONTROL_LABEL_CLASS) ) {
            // The published control is the box itself. In the canvas its label
            // sits in core's shrink-to-fit button wrapper, so both fill the box.
            $label = ':root .editor-styles-wrapper .' . SourceBlockAttributeProjector::FULL_WIDTH_CONTROL_LABEL_CLASS . '.wp-block-button';
            $parts[] = $label . ',' . $label . '>.wp-block-button__link{display:block;width:100%}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::BOTTOM_PINNED_LAYER_CLASS) ) {
            // Core's canvas puts most fixed layers in flow with
            // `position:relative`, where the bottom offset lifts the layer over
            // the blocks before it and a side offset pushes a full-width layer
            // past the other edge of the canvas, where nothing can reach what
            // it holds. Keep every such layer in its own place.
            $parts[] = ':root .editor-styles-wrapper .block-editor-block-list__block.' . SourceBlockAttributeProjector::BOTTOM_PINNED_LAYER_CLASS . '{position:relative!important;inset:auto!important}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::LAYER_WRAPPER_CLASS) ) {
            // Core positions every canvas block, so an empty-box wrapper of
            // absolute layers becomes their containing block there and a layer
            // that fills the page loses its height. Leave the wrapper
            // unpositioned as the page does, and with it a template part that
            // holds only such wrappers, whose element the page does not render.
            // One class above core's default; an author position still wins.
            $wrapper = '.' . SourceBlockAttributeProjector::LAYER_WRAPPER_CLASS;
            $parts[] = ':root .editor-styles-wrapper .block-editor-block-list__block:where(' . $wrapper . '),'
                . ':root .editor-styles-wrapper .wp-block-template-part:where(:has(>' . $wrapper . '):not(:has(>.block-editor-block-list__block:not(' . $wrapper . ')))){position:static}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::BEHIND_CONTENT_IMAGE_FIGURE_CLASS) ) {
            // An image layered behind its parent's content is covered by that
            // content's boxes in the canvas. They let clicks through to it
            // where they hold nothing themselves.
            $behind = 'figure.' . SourceBlockAttributeProjector::BEHIND_CONTENT_IMAGE_FIGURE_CLASS;
            $parts[] = self::clickThroughToImage('>' . $behind);
        }
        if (str_contains($serializedBlocks, SourceBlockAttributeProjector::EDITOR_IMAGE_BACKDROP_CLASS)) {
            // The blocks over an image-only backdrop let clicks through to its
            // image where they hold nothing themselves.
            $backdrop = '.' . SourceBlockAttributeProjector::EDITOR_IMAGE_BACKDROP_CLASS;
            $parts[] = self::clickThroughToImage('>' . $backdrop)
                // Keep a negative-z backdrop above the editor's outer canvas
                // surface, just as it sits above the page's canvas surface.
                . ':root .editor-styles-wrapper:has(' . $backdrop . '){isolation:isolate}';
        }
        if ( str_contains($serializedBlocks, RichTextElementConverter::EMPTY_SOURCE_PARAGRAPH_CLASS) ) {
            // Saved, an empty source text block is an empty element with no line
            // box. In the editor, RichText fills it with a padding character and
            // a placeholder whose line box adds a line of height. Collapse that
            // line and withhold the placeholder until the author types.
            foreach (array('p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $tag) {
                $emptyText = ':root .editor-styles-wrapper ' . $tag . '.' . RichTextElementConverter::EMPTY_SOURCE_PARAGRAPH_CLASS . '[data-empty="true"]';
                $parts[] = $emptyText . '{line-height:0}'
                    . $emptyText . '>[data-rich-text-placeholder]{display:none}';
            }
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_FILL_VIDEO_FIGURE_CLASS) ) {
            // The injected figure must pass the source's percentage height
            // through to its original containing block, not create an auto box.
            $parts[] = ':root :where(figure.' . SourceBlockAttributeProjector::SYNTHETIC_FILL_VIDEO_FIGURE_CLASS . '){width:100%;height:100%}'
                // The source fill sizing addressed the <video>, but its
                // projected rule lands on the figure. Fill the figure with the
                // video so it keeps the source box (and object-fit letterbox)
                // instead of its intrinsic aspect ratio.
                . ':root :where(figure.' . SourceBlockAttributeProjector::SYNTHETIC_FILL_VIDEO_FIGURE_CLASS . ')>video{width:100%;height:100%}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_RATIO_VIDEO_FIGURE_CLASS) ) {
            // The figure carries the source video's sized box (an aspect ratio
            // or a fixed height). The video fills it as the source did; with
            // no definite figure height, 100% stays auto.
            $parts[] = ':root :where(figure.' . SourceBlockAttributeProjector::SYNTHETIC_RATIO_VIDEO_FIGURE_CLASS . ')>video{width:100%;height:100%}';
        }
        foreach ( array( SourceBlockAttributeProjector::SYNTHETIC_FILL_VIDEO_FIGURE_CLASS, SourceBlockAttributeProjector::SYNTHETIC_RATIO_VIDEO_FIGURE_CLASS ) as $sizedVideoFigure ) {
            if ( str_contains($serializedBlocks, $sizedVideoFigure) ) {
                // A native video letterboxes its poster and frames (`contain`)
                // unless the source chose a fit, whose class now sits on the
                // figure. Core covers any poster; restore the source fit and
                // the part of the frame it keeps in view.
                $parts[] = ':where(figure.' . $sizedVideoFigure . '){object-fit:contain}'
                    . '.wp-block-video.' . $sizedVideoFigure . '>video{object-fit:inherit;object-position:inherit}';
            }
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_LINE_VIDEO_FIGURE_CLASS) ) {
            // Core's `.wp-block-video video{vertical-align:middle}` closes the
            // descent an inline source <video> leaves below its baseline.
            $parts[] = '.wp-block-video:where(.' . SourceBlockAttributeProjector::SYNTHETIC_LINE_VIDEO_FIGURE_CLASS . ')>video{vertical-align:baseline}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::FILL_EMBED_FIGURE_CLASS) ) {
            // The source frame covered its positioned containing block, which
            // the converted ancestors keep. The figure takes over that layer,
            // and core's wrapper and the oEmbed iframe fill it.
            $fill = ':root :where(figure.' . SourceBlockAttributeProjector::FILL_EMBED_FIGURE_CLASS . ')';
            $parts[] = $fill . '{position:absolute;top:0;left:0;width:100%;height:100%}'
                // The editor positions every block root relative to itself.
                . ':root .editor-styles-wrapper figure.' . SourceBlockAttributeProjector::FILL_EMBED_FIGURE_CLASS . '.wp-block-embed{position:absolute}'
                . $fill . '>.wp-block-embed__wrapper{height:100%}'
                . $fill . '>.wp-block-embed__wrapper iframe{display:block;width:100%;height:100%}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SIZED_FRAME_EMBED_CLASS) ) {
            // The theme prints the source's bare frame, which its rules or its
            // container size. In the editor the figure takes those rules, and
            // core's preview frame inside it would stay at 300 by 150 pixels.
            $sized = SourceBlockAttributeProjector::SIZED_FRAME_EMBED_CLASS;
            $parts[] = ':where(.editor-styles-wrapper figure.' . $sized . '){width:100%;height:100%}'
                . '.editor-styles-wrapper figure.' . $sized . '>.wp-block-embed__wrapper,.editor-styles-wrapper figure.' . $sized . '>.wp-block-embed__wrapper>iframe{display:block;width:100%;height:100%;border:0}';
        }
        if ( str_contains($serializedBlocks, '<video') ) {
            $parts[] = 'video{max-width:100%}';
        }
        if ( 1 === preg_match('/<figure[^>]*\bwp-block-image\b[^>]*>\s*<a[\s>]/', $serializedBlocks) ) {
            // core/image serializes a linked image as <figure><a><img></a></figure>.
            // The author-stylesheet projection bridges a source rule that painted
            // the <img> onto the generated one with `object-fit:inherit`,
            // `object-position:inherit` and `border-radius:inherit`, all of which
            // read the IMMEDIATE parent -- none of the three is an inherited
            // property. For a linked image that parent is the generated anchor,
            // which carries none of them, so the bridge resolves to the initial
            // value and the source's crop is lost. Relay the figure's values
            // through the anchor so the bridge lands the same either way.
            $parts[] = ':root :where(.blocks-engine-linked-image-figure)>a{object-fit:inherit;object-position:inherit;border-radius:inherit}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::INLINE_IMAGE_LEAF_CLASS) ) {
            $leaf = ':where(.' . SourceBlockAttributeProjector::INLINE_IMAGE_LEAF_CLASS . ').wp-block-image';
            $parts[] = $leaf . ' > img,' . $leaf . ' > a > img{display:inline}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::BASELINE_IMAGE_LEAF_CLASS) ) {
            $parts[] = 'figure.wp-block-image:where(.' . SourceBlockAttributeProjector::BASELINE_IMAGE_LEAF_CLASS . ') img{vertical-align:baseline}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::INLINE_IMAGE_LINK_CLASS) ) {
            $parts[] = 'figure.wp-block-image:where(.' . SourceBlockAttributeProjector::INLINE_IMAGE_LINK_CLASS . ') > a{display:inline}';
        }
        $keptButton = NativeButtonChrome::KEPT_BUTTON_CLASS;
        $hasKeptButton = str_contains($serializedBlocks, $keptButton);
        if ( $hasKeptButton ) {
            // The editor Group is a div, so it needs the button's browser
            // defaults. Keep the weight at zero so authored rules still win.
            $parts[] = ':where(.editor-styles-wrapper .' . $keptButton . '){display:inline-block;width:fit-content;box-sizing:border-box;padding:2px 6px;border:2px outset ButtonBorder;font:400 13.3333px Arial;text-align:center;color:ButtonText;background:ButtonFace}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS) ) {
            // This figure has no source box. Remove its layout box so image
            // percentages keep the source containing block, rather than a
            // cyclic shrink-to-fit basis. Keep the image itself inline too.
            // A `hidden` figure keeps the UA `display:none` at the same weight.
            // An inline SVG image renders its <svg> in the figure's place with
            // the figure's geometry carriers, which publishing may merge with
            // this class: that root is the image's box and must keep it.
            $inlineFigure = ':root .' . SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS;
            $parts[] = $inlineFigure . ':where(:not([hidden]):not(svg)){display:contents}'
                // Keep a selectable, shrink-wrapped root in Gutenberg only.
                // Source positioning belongs to the image's transparent front-end
                // carrier. Applying it to an editor box can stack block roots on
                // top of each other, making the lower image impossible to select.
                // In editor flow each image instead has its own hit-test box.
                . ':root .editor-styles-wrapper figure.' . SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS . '.wp-block-image{display:inline-block;position:static}'
                // Editor figures keep real selection boxes. Their leaves must
                // not escape those boxes when source icons are stacked.
                . ':root .editor-styles-wrapper figure.' . SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS . '.wp-block-image img{position:static!important}'
                // A fixed-height source stack must expand around the editor's
                // now in-flow images, rather than covering them with later blocks.
                // Captured geometry can emit important fixed heights; this
                // editor-only override must also outrank those source carriers.
                // A kept button is the image's sizing box, not a source stack.
                . ':root .editor-styles-wrapper .wp-block-group' . ($hasKeptButton ? ':where(:not(.' . $keptButton . '))' : '') . ':has(>figure.' . SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS . '){height:auto!important;min-height:0!important}'
                . $inlineFigure . ' img{display:inline}'
                // Undo core's `.wp-block-image img{vertical-align:bottom}` so the
                // image, linked or not, sits on the source baseline. The box-less
                // figure carries an inline alignment, so an unlinked image inherits
                // it. At the author image bridge's weight, a source rule still wins.
                . 'figure.wp-block-image:where(.' . SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS . ') img{vertical-align:inherit}'
                // A box-less figure positions nothing, so the image is the box
                // that its source offsets (e.g. stacked icon layers pinned by
                // `position:absolute;inset:0`) must move. Inherit them at zero
                // weight; a carousel slide figure keeps its box and its offsets.
                . ':where(.' . SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS
                . ( str_contains($serializedBlocks, 'authored-carousel') ? ':not(.blocks-engine-authored-carousel__track>*)' : '' )
                . ')>img{position:inherit;inset:inherit;z-index:inherit}'
                // A propagated card link adds another synthetic box. Core's
                // inline-block anchor would make percentage images shrink to
                // their intrinsic width instead of the retained source host.
                . $inlineFigure . '.blocks-engine-custom-host-image.blocks-engine-linked-image-figure>a{display:contents}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS) ) {
            // An ordinary inline source image sat on its parent's line, so the
            // parent was image + strut tall. Keep that line box: the figure has
            // no source box and the image stays inline on the source baseline.
            // This figure owns no source positioning, so unlike the inline
            // carrier its image never inherits the figure's placement. A
            // `hidden` figure keeps the UA `display:none` at the same weight.
            $strutFigure = SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS;
            $parts[] = ':root .' . $strutFigure . ':where(:not([hidden])){display:contents}'
                // Gutenberg still needs a selectable, shrink-wrapped block root.
                . ':root .editor-styles-wrapper figure.' . $strutFigure . '.wp-block-image{display:inline-block}'
                . ':root .' . $strutFigure . ' img{display:inline}'
                // Undo core's `.wp-block-image img{vertical-align:bottom}` so the
                // image sits on the source baseline and keeps its line-box strut.
                // The figure carries an inline alignment, so an unlinked image
                // inherits it. At the author image bridge's weight, a source rule
                // still wins.
                . 'figure.wp-block-image:where(.' . $strutFigure . ') img{vertical-align:inherit}';
        }
        $boxlessFigures = array_values(array_filter(
            array( SourceBlockAttributeProjector::SYNTHETIC_INLINE_IMAGE_FIGURE_CLASS, SourceBlockAttributeProjector::SYNTHETIC_STRUT_IMAGE_FIGURE_CLASS ),
            static fn (string $figure): bool => str_contains($serializedBlocks, $figure)
        ));
        if ( array() !== $boxlessFigures ) {
            $parts[] = self::boxlessImageFigurePaintRelay($boxlessFigures, str_contains($serializedBlocks, 'authored-carousel'), str_contains($serializedBlocks, 'wp-block-gallery'));
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::PARAGRAPH_LINE_BOX_IMAGE_FIGURE_CLASS) ) {
            // The figure stands in for the paragraph that wrapped this image.
            // Keep the image on the figure's line, as it sat on the paragraph's,
            // so its vertical margins size the line box instead of collapsing.
            // The figure carries an inline alignment, so an unlinked image
            // inherits it, or the baseline, instead of core's
            // `vertical-align:bottom`. At the author image bridge's weight, a
            // source rule still wins.
            $parts[] = ':root .wp-block-image.' . SourceBlockAttributeProjector::PARAGRAPH_LINE_BOX_IMAGE_FIGURE_CLASS . ' img{display:inline}'
                . 'figure.wp-block-image:where(.' . SourceBlockAttributeProjector::PARAGRAPH_LINE_BOX_IMAGE_FIGURE_CLASS . ') img{vertical-align:inherit}'
                // Its box is the paragraph's, not the image's: a size the
                // image declared stays on the image.
                . ':root .wp-block-image.' . SourceBlockAttributeProjector::LINE_WIDTH_IMAGE_FIGURE_CLASS . '{width:auto!important;max-width:none!important}';
        }
        if ( str_contains($serializedBlocks, ImageLowering::BACKGROUND_IMAGE_CLASS) ) {
            // The source painted this image as a background, where the element's
            // own box decides the size and the image never overflows it. core's
            // scale attribute only reaches the image when width and height are
            // saved, so the sized cases carry that contract here instead.
            // Author img selectors can newly match the synthetic leaf. Keep
            // its stacking inside the background figure so it cannot rise
            // above content that painted over the original background.
            // Paint is out of flow even when the host has only min-height.
            // Low specificity lets authored positioning keep its containing block.
            // A host's corner radius clipped its own background but does not
            // clip an absolute child, so the paint takes the radius and clips
            // its image to it: a round host keeps a round photo.
            $parts[] = ':where(.' . ImageLowering::BACKGROUND_IMAGE_HOST_CLASS . '){position:relative}'
                . "\n" . ':root .' . ImageLowering::BACKGROUND_IMAGE_HOST_CLASS . '>.' . ImageLowering::BACKGROUND_IMAGE_CLASS . '{position:absolute;inset:0;margin:0;border-radius:inherit;overflow:hidden}'
                . "\n" . ':root :where(.' . ImageLowering::BACKGROUND_IMAGE_CLASS . '){isolation:isolate!important}'
                . "\n" . ':root :where(.' . ImageLowering::BACKGROUND_IMAGE_CLASS . ') img{max-width:100%}'
                . "\n" . ':root :where(.' . ImageLowering::BACKGROUND_IMAGE_SCALE_CLASS_PREFIX . 'cover,.' . ImageLowering::BACKGROUND_IMAGE_SCALE_CLASS_PREFIX . 'contain){width:100%;height:100%}'
                // A propagated link has no source box. Size Core's auto-height
                // inline-block link to the figure (or the source host when the
                // figure is display:contents) so the image percentages resolve.
                . "\n" . ':root :where(.' . ImageLowering::BACKGROUND_IMAGE_SCALE_CLASS_PREFIX . 'cover,.' . ImageLowering::BACKGROUND_IMAGE_SCALE_CLASS_PREFIX . 'contain)>a{display:block;width:100%;height:100%}'
                . "\n" . ':root :where(.' . ImageLowering::BACKGROUND_IMAGE_SCALE_CLASS_PREFIX . 'cover) img{width:100%;height:100%;object-fit:cover}'
                . "\n" . ':root :where(.' . ImageLowering::BACKGROUND_IMAGE_SCALE_CLASS_PREFIX . 'contain) img{width:100%;height:100%;object-fit:contain}';
        }
        if ( str_contains($serializedBlocks, ImageLowering::BACKGROUND_IMAGE_CELL_CLASS) ) {
            // An empty table cell takes no part in its row's baseline. The
            // image that now fills it would, and would push the row's other
            // cells down to its bottom edge. An authored alignment still wins.
            $parts[] = ':where(:has(>.' . ImageLowering::BACKGROUND_IMAGE_CELL_CLASS . ')){vertical-align:top}';
        }
        if ( str_contains($serializedBlocks, ImageLowering::BACKGROUND_IMAGE_FIGURE_HOST_CLASS) ) {
            // The figure is the source background host's own box: author CSS
            // sizes it, and its image fills that box out of flow, as the
            // background painted it, clipped to the host's corners. Low
            // specificity on the containing block lets authored positioning win.
            $host = ImageLowering::BACKGROUND_IMAGE_FIGURE_HOST_CLASS;
            $parts[] = ':where(.' . $host . '){position:relative}'
                . "\n" . ':root .' . $host . '>img,:root .' . $host . '>a{position:absolute;inset:0;display:block;width:100%;height:100%;max-width:none;margin:0;border-radius:inherit}'
                . "\n" . ':root .' . $host . '>a>img{display:block;width:100%;height:100%;max-width:none;border-radius:inherit}'
                . "\n" . ':root .' . $host . '-cover img{object-fit:cover}'
                . "\n" . ':root .' . $host . '-contain img{object-fit:contain}';
        }
        if ( str_contains($serializedBlocks, ImageLowering::BACKGROUND_IMAGE_CLASS) ) {
            // The canvas writes `height:auto` inline on an image without saved
            // dimensions and `display:inline` on its link, which would lay the
            // photo out at its intrinsic ratio inside the box it covers. A
            // size the owner sets there (`is-resized`) still wins.
            $figures = array_map(
                static fn (string $class): string => '.' . $class . 'cover,.' . $class . 'contain',
                array( ImageLowering::BACKGROUND_IMAGE_SCALE_CLASS_PREFIX, ImageLowering::BACKGROUND_IMAGE_FIGURE_HOST_CLASS . '-' )
            );
            $canvasFigure = ':root .editor-styles-wrapper figure:is(' . implode(',', $figures) . '):not(.is-resized)';
            $parts[] = $canvasFigure . '>a{display:block!important}'
                . $canvasFigure . '>img,' . $canvasFigure . '>a>img{height:100%!important}';
        }
        if ( str_contains($serializedBlocks, AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS) ) {
            $parts[] = self::inlineLayoutCarrierBoxCss(AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS, $serializedBlocks);
            // The editor's links are click-through, so neither a click nor
            // hover reaches a boxless carrier around one (a card link around
            // other elements): a click on its text selected the group around
            // it (#8183). In the canvas that carrier takes a block box at
            // rest: its content is a block, or a flex or grid item the box
            // becomes. An inline box sent the caret for a second carrier
            // around a block into the first. A carrier the block's own
            // controls styled keeps its box.
            $parts[] = ':where(:root .editor-styles-wrapper p.' . AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS . ':not(.' . SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS . ',[style*=margin],[style*=padding],[style*=border]):has(>a))[contenteditable="true"]{display:block}';
            if ( str_contains($serializedBlocks, AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS . ' ' . SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS) ) {
                // A text-only link's carrier keeps an inline box, which a flex
                // or grid parent blockifies into the same item, and which,
                // unlike display:contents, can take focus: the editor's links
                // are click-through, so a boxless carrier left a click on the
                // text to select the group around it (ElementConversionPrelude).
                // A carrier the block's own controls styled keeps its box.
                $parts[] = ':where(p.' . AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS . '.' . SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS . ':not([style*=margin],[style*=padding],[style*=border])){display:inline}';
            }
            // An anchor inside the carrier exists only because a content-wrapping
            // link was pushed down onto it. It has no presentation of its own,
            // but as a block box it establishes a line box from the inherited
            // font, so text the source sized smaller than its surroundings is
            // measured against that instead of its own line height. A stacked
            // brand lockup grew by the difference on every line.
            // A text-only link's anchor carrier holds the source link itself,
            // with the author's presentation, and the carrier already has a
            // box (above). Its link keeps its own inline box: text decoration
            // paints only from a box, so a boxless link dropped the author's
            // underline.
            $parts[] = ':where(p.' . AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS . ':not(.' . SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS . ')>a){display:contents}';
            if ( str_contains($serializedBlocks, 'blocks-engine-addressable-inline-block') ) {
                $parts[] = ':where(p.blocks-engine-addressable-inline-block){display:inline-block!important}';
            }
            if ( str_contains($serializedBlocks, 'blocks-engine-addressable-inline-text') ) {
                $parts[] = ':where(p.blocks-engine-addressable-inline-text){display:inline!important}';
            }
        }
        if ( str_contains($serializedBlocks, self::CSS_OWNED_LAYOUT_CLASS) ) {
            // Gutenberg inserts two editor-only InnerBlocks wrappers between a
            // core Group and its children. Keep authored grid/flex children as
            // direct layout items, matching the saved frontend markup.
            $parts[] = ':root :where(.' . self::CSS_OWNED_LAYOUT_CLASS . ')>.block-editor-inner-blocks,'
                . ':root :where(.' . self::CSS_OWNED_LAYOUT_CLASS . ')>.block-editor-inner-blocks>.block-editor-block-list__layout{display:contents}'
                // Empty Group placeholders have an additional unadorned editor wrapper.
                . ':root .editor-styles-wrapper :where(.' . self::CSS_OWNED_LAYOUT_CLASS . ')>div:not([class]):not([id]):not([style]):has(>[data-block].wp-block-group__placeholder){display:contents}';
        }
        if ( str_contains($serializedBlocks, self::CSS_OWNED_FLOW_CLASS) ) {
            $parts[] = ':root :where(.' . self::CSS_OWNED_FLOW_CLASS . '>p' . self::notOwnMarginBox($serializedBlocks) . '){margin-top:revert;margin-bottom:revert}';
        }
        if ( str_contains($serializedBlocks, ButtonLinkDispatcher::POSITIONED_FRAGMENT_LINK_CARRIER_CLASS) ) {
            // Positioned fragment links retain their source anchor and selectors;
            // their valid paragraph host must not create a line box in document flow.
            $parts[] = ':where(.' . ButtonLinkDispatcher::POSITIONED_FRAGMENT_LINK_CARRIER_CLASS . '){display:contents!important}';
        }
        if ( str_contains($serializedBlocks, ButtonLinkDispatcher::ACCESSIBLE_EMPTY_LINK_CLASS) ) {
            // Empty labelled links have no intrinsic inline box. Fill the
            // paragraph host, whose saved block attributes carry source geometry.
            $parts[] = ':where(a.' . ButtonLinkDispatcher::ACCESSIBLE_EMPTY_LINK_CLASS . '){display:block;width:100%;height:100%;min-height:inherit}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::INLINE_FLOW_WRAPPER_CLASS) ) {
            $parts[] = ':where(.' . SourceBlockAttributeProjector::INLINE_FLOW_WRAPPER_CLASS . '){display:contents}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::INLINE_PAINT_WRAPPER_CLASS) ) {
            $parts[] = ':where(.' . SourceBlockAttributeProjector::INLINE_PAINT_WRAPPER_CLASS . '){display:inline}';
        }
        foreach ( ButtonsPattern::HOST_FLOATS as $float ) {
            $class = ButtonsPattern::FLOATED_HOST_CLASS_PREFIX . $float;
            if ( str_contains($serializedBlocks, $class) ) {
                $parts[] = '.wp-block-buttons.' . $class . '{float:' . $float . '}';
            }
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::BUTTONS_LINE_BOX_CLASS) ) {
            // A solitary inline-block uses a normal line (including its strut
            // and baseline), not the flex row implied by Core's layout support.
            foreach ( array( 'left', 'center', 'right' ) as $alignment ) {
                $class = SourceBlockAttributeProjector::BUTTONS_LINE_BOX_CLASS . '-' . $alignment;
                $parts[] = '.wp-block-buttons.' . $class . '{display:block!important;text-align:' . $alignment . '}';
            }
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTONS_CLASS) ) {
            // A synthesized core/buttons wrapper is required for validity, but it
            // did not exist in the source. Flatten it so the next real box is the
            // one that participates in the parent's formatting context.
            $neutral = SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTONS_CLASS;
            $inner = SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTON_CLASS;
            $parts[] = ':where(.' . $neutral . '){display:contents!important}'
                // When the inner save wrapper still generates a box (positioned
                // controls), that box owns shrink-to-fit. `:not()` keeps these
                // declarations off a neutralized inner wrapper so they cannot
                // silently drop. See LayoutParticipation::retainedWrapperBoxDeclarations().
                . ':where(.' . $neutral . ')>.wp-block-button:not(.' . $inner . '){' . LayoutParticipation::retainedWrapperBoxDeclarations() . '}'
                . ':where(.' . $neutral . ')>.wp-block-button:not(.' . $inner . ')>.wp-block-button__link{' . LayoutParticipation::retainedWrapperLinkDeclarations() . '}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTON_CLASS) ) {
            // core/button always saves a .wp-block-button box around the control.
            // Flatten it when it is extra relative to the source, and transfer
            // every layout-participating declaration onto the link — the first
            // descendant that still generates a box. See
            // LayoutParticipation::transferredItemDeclarations().
            $neutralButton = SourceBlockAttributeProjector::LAYOUT_NEUTRAL_BUTTON_CLASS;
            $flexContainers = '.' . $neutralButton . '.flex,.' . $neutralButton . '.inline-flex';
            $rules = array(
                '.' . $neutralButton => LayoutParticipation::transferredItemDeclarations(),
                $flexContainers => LayoutParticipation::transferredFlexContainerDeclarations(),
            );
            // A display stated only under a condition must outrank the inline
            // default there. Like the conditional sizes below, the default then
            // beats core and loses to the author projection. One that a class
            // another device lacks changes needs no default at all.
            $conditionalDisplay = $neutralButton . '-conditional-display';
            $buttonCss = ':where(.' . $neutralButton . '){display:contents!important}'
                . ':where(.' . $neutralButton . ':not(.' . $conditionalDisplay . '):not(.' . $neutralButton . '-swapped-display))>.wp-block-button__link{display:inline!important}'
                . ':where(.' . $neutralButton . '.' . $conditionalDisplay . ')>.wp-block-button__link.wp-block-button__link{display:inline}'
                . LayoutParticipation::transferredFlexContainerPaddingRule($flexContainers);
            foreach ( $rules as $selector => $declarations ) {
                $axisRules = '';
                // Engine support CSS is shared by every page of a site, so the
                // shrink-to-fit reset must not depend on which modifiers this
                // page happens to use: one page's narrower `:not()` would
                // override another page's author-sized buttons.
                foreach ( array( 'width' => 'fit-content', 'height' => 'auto' ) as $property => $default ) {
                    $author = $neutralButton . '-author-' . $property;
                    $conditional = $neutralButton . '-conditional-' . $property;
                    $axisSelectors = implode(',', array_map(static fn (string $item): string => $item . ':not(.' . $author . '):not(.' . $conditional . ')', explode(',', $selector)));
                    $axisRules .= ':where(' . $axisSelectors . ')>.wp-block-button__link{' . $property . ':' . $default . '!important}';
                    // Equal to core's `.wp-block-buttons .wp-block-button__link`
                    // and later, so it beats core; the author projection (one
                    // type selector more) still wins under its condition.
                    $conditionalSelectors = implode(',', array_map(static fn (string $item): string => $item . '.' . $conditional, explode(',', $selector)));
                    $axisRules .= ':where(' . $conditionalSelectors . ')>.wp-block-button__link.wp-block-button__link{' . $property . ':' . $default . '}';
                }
                $buttonCss .= ':where(' . $selector . ')>.wp-block-button__link{' . $declarations . '}' . $axisRules;
            }
            foreach ( array( 'inline-block', 'block', 'flex', 'inline-flex', 'inline-grid', 'inline-table' ) as $display ) {
                $modifier = $neutralButton . '-display-' . $display;
                // Support sheets from multiple routes can coexist. Always emit
                // every modifier, or a later route's generic inline reset can
                // override an earlier route's source display restoration.
                $buttonCss .= ':where(.' . $neutralButton . '.' . $modifier . ')>.wp-block-button__link{display:' . $display . '!important}';
            }
            $parts[] = $buttonCss;
        }
        if ( str_contains($serializedBlocks, self::EMPTY_FLEX_ITEM_CLASS) ) {
            $parts[] = ':where(.' . self::EMPTY_FLEX_ITEM_CLASS . '){flex:0 0 0!important;width:0!important;min-width:0!important;margin-left:0!important;margin-right:0!important}';
        }
        if ( str_contains($serializedBlocks, self::EMPTY_FLEX_ITEM_COLUMN_CLASS) ) {
            // A column-direction flex container's main axis is height, so
            // the compatibility box zeroes the vertical properties instead
            // of the row-axis rule's width/horizontal-margin set above.
            $parts[] = ':where(.' . self::EMPTY_FLEX_ITEM_COLUMN_CLASS . '){flex:0 0 0!important;height:0!important;min-height:0!important;margin-top:0!important;margin-bottom:0!important}';
        }
        if ( str_contains($serializedBlocks, HtmlCompilation::EMPTY_VISUAL_GROUP_CLASS) ) {
            // An empty painted layer has no portable interaction contract. It
            // must not cover native controls after its source runtime is absent.
            $parts[] = ':where(.' . HtmlCompilation::EMPTY_VISUAL_GROUP_CLASS . '){pointer-events:none!important}';
            $canvasBoxes = InertCanvasLowering::supportCss($serializedBlocks);
            if ( '' !== $canvasBoxes ) {
                $parts[] = $canvasBoxes;
            }
        }
        foreach ( NativeButtonChrome::USER_AGENT_TEXT as $class => $declaration ) {
            // Only the editor draws the control as a div; the published button
            // takes these from the browser. Zero specificity, as there.
            if ( str_contains($serializedBlocks, $class) ) {
                $parts[] = ':where(div.' . $class . '){' . $declaration . '}';
            }
        }
        if ( str_contains($serializedBlocks, RowlessTableLowering::EMPTY_TABLE_BOX_CLASS) ) {
            // Zero specificity: the source's own display still wins.
            $parts[] = ':where(.' . RowlessTableLowering::EMPTY_TABLE_BOX_CLASS . '){display:table}';
        }
        if ( str_contains($serializedBlocks, self::CSS_OWNED_FLOW_CLASS) ) {
            // Cancel Core's author-origin flow margins, not the source's UA
            // margins (notably p's 1em). Author CSS follows and remains in
            // control; synthesized boxes get their own zero-margin resets.
            $parts[] = ':root :where(.wp-block-group.' . self::CSS_OWNED_FLOW_CLASS . '>*' . self::notOwnMarginBox($serializedBlocks) . '){margin-block-start:revert;margin-block-end:revert}';
            // Native flex groups also have Core's physical margin:0 reset.
            // Beat Core's (0,1,1) inline reset. marginSelectorPrelude gives
            // authored margins on these items the same two-class baseline,
            // after this support sheet, preserving even universal author rules.
            // Emit only for markup using this contract, keeping unrelated
            // CSS-owned flow documents' stylesheets unchanged.
            if ( AuthorLayoutOwnership::emitsCssOwnedFlex($serializedBlocks) ) {
                $parts[] = ':root:root :where(.wp-block-group.' . self::CSS_OWNED_FLOW_CLASS . '.is-layout-flex)>:where(*' . self::notOwnMarginBox($serializedBlocks) . '){margin:revert}';
            }
        }
        if ( str_contains($serializedBlocks, self::CSS_OWNED_GRID_CLASS) ) {
            // Core flow margins are not part of a source grid contract; the
            // carried grid geometry (gap) owns the spacing between items. Native
            // headings retain their source browser-default margins unless the
            // author stylesheet overrides them.
            $parts[] = ':root :where(.' . self::CSS_OWNED_GRID_CLASS . ')>:where(:not(h1,h2,h3,h4,h5,h6)){margin-block-start:0;margin-block-end:0}';
        }
        if ( str_contains($serializedBlocks, '<!-- wp:code') ) {
            // Core makes the inner code element a full-width break-spaces block.
            // Source pre/code is inline and inherits the preformatted whitespace
            // contract; restore that shape while authored code rules remain free
            // to choose typography. The rule keys on the importer class every
            // emitted code block carries (BlockFactory), not the bare core
            // class, so it cannot reach blocks a host adds later.
            $parts[] = ':root :where(.blocks-engine-source-code)>code{display:inline;overflow-wrap:normal;text-align:inherit;white-space:inherit;direction:inherit}';
        }
        foreach ( array( SourceBlockAttributeProjector::SYNTHETIC_IMAGE_GAP_CLASS => 'before', SourceBlockAttributeProjector::SYNTHETIC_TEXT_GAP_CLASS => 'after' ) as $gapClass => $side ) {
            if ( ! str_contains($serializedBlocks, $gapClass) ) continue;
            // A collapsing space, not an estimated em/ch margin: the browser
            // measures it in the parent font and can discard it at a line edge.
            $parts[] = ':root .' . $gapClass . '{font:inherit;letter-spacing:inherit;word-spacing:inherit}'
                . ':root .' . $gapClass . '::' . $side . '{content:" ";white-space:normal}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::CSS_OWNED_INLINE_FLOW_CLASS) ) {
            // Block delimiters may acquire whitespace when Gutenberg saves the
            // post. Flex owns the source's atomic inline flow without counting
            // those text nodes as width; later responsive display rules still win.
            $parts[] = ':where(.' . SourceBlockAttributeProjector::CSS_OWNED_INLINE_FLOW_CLASS . '){display:flex;flex-wrap:wrap;align-items:baseline;gap:0}'
                . "\n" . ':where(.' . SourceBlockAttributeProjector::CSS_OWNED_INLINE_FLOW_CLASS . ')>*{flex:none}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::CSS_OWNED_LAYOUT_ITEM_CLASS) ) {
            // A semantic Group used as a direct grid/flex item contains native
            // paragraph blocks. Neutralize only those generated inner defaults.
            $parts[] = ':root :where(.wp-block-group.' . SourceBlockAttributeProjector::CSS_OWNED_LAYOUT_ITEM_CLASS . ')>*{margin-block-start:0;margin-block-end:0}';
        }
        if ( str_contains($serializedBlocks, 'blocks-engine-list-navigation') ) {
            // The generated item's font reset must yield to source item
            // typography, including low-specificity list selectors.
            $parts[] = ':where(.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation-item.wp-block-navigation-link){font:inherit}';
        }

        if ( self::emitsSyntheticHeading($serializedBlocks) ) {
            // A synthetic paragraph announced as a heading is laid out alike.
            $parts = preg_replace('/(?<=[( ])p\.(?=blocks-engine-synthetic-)/', ':is(p,.wp-block-heading).', $parts) ?? $parts;
        }

        return $parts;
    }

    /**
     * The inline and strut synthetic image figures render as
     * `display:contents`, yet the author's class rule, inline-style carriers
     * and state rules all land on them. Inherited properties still reach the
     * image, but a box-less figure paints nothing, so its non-inherited paint
     * (filter, blending, clipping, masks, shadows, isolation, opacity, and an
     * animation with its transform origin) would never reach the page.
     * The image is the box that renders in the source's place: relay these
     * from the figure at zero weight, so a rule the author wrote for the
     * image itself still wins. Inheriting the figure's computed value
     * follows every rule that reaches the figure (conditional, `:hover`,
     * transitions) without replaying each one on the leaf. An image inside a
     * link inherits from the link instead, so its rules are replayed on it
     * ({@see AuthorStylesheetProjector::linkedBoxlessImagePaintRule()}).
     *
     * Where the figure keeps a box it paints these itself, and the image
     * must not apply them a second time: Gutenberg's selectable figure, an
     * authored-carousel slide, whose figure the carousel restores to a block
     * box, and an image in a core gallery, whose figure core lays out as a
     * flex box. (An authored display stays off these figures:
     * {@see AuthorStylesheetProjector}.)
     *
     * @param list<string> $figures
     */
    private static function boxlessImageFigurePaintRelay(array $figures, bool $carousel, bool $gallery): string
    {
        $selectors = array_map(static fn (string $figure): string => self::boxlessImageFigure($figure, $carousel, $gallery), $figures);
        $declarations = array_map(static fn (string $property): string => $property . ':inherit', self::BOXLESS_FIGURE_RELAYED_PAINT);

        return ':where(' . implode(',', $selectors) . ')>img{' . implode(';', $declarations) . '}';
    }

    /** A synthetic image figure where it has no box: not in the editor, an authored-carousel track or a core gallery. */
    public static function boxlessImageFigure(string $figure, bool $carousel, bool $gallery): string
    {
        return '.' . $figure . ':not(.editor-styles-wrapper *)'
            . ( $carousel ? ':not(.blocks-engine-authored-carousel__track>*)' : '' )
            . ( $gallery ? ':not(.wp-block-gallery *)' : '' );
    }

    /**
     * The inline layout carrier paragraph is boxless, so its inline content
     * lays out in the source's own box, and its box resets outrank theme and
     * layout spacing. A carrier the editor's spacing or border controls have
     * styled (core serializes them inline as `margin-*`, `padding-*` and
     * `border-*`) must show that setting: the reset steps aside for each
     * property the block sets, and the carrier takes a box to paint it on.
     * Imported carriers carry no such inline style, so they stay boxless.
     */
    private static function inlineLayoutCarrierBoxCss(string $class, string $serializedBlocks): string
    {
        $carrier = 'p.' . $class;
        $rules = array(':where(' . $carrier . '){display:contents}');
        // An addressable carrier is the source span itself, with its classes
        // (ElementConversionPrelude), so its own padding and border paint as
        // the span's did. Its margin stays reset: Core and the flow reverts
        // give a paragraph margins a span lacks.
        $ownBox = '';
        foreach ( array('block', 'text') as $display ) {
            if ( str_contains($serializedBlocks, 'blocks-engine-addressable-inline-' . $display) ) {
                $ownBox .= ',.blocks-engine-addressable-inline-' . $display;
            }
        }
        foreach ( array('margin', 'padding', 'border') as $property ) {
            $own = 'margin' === $property ? '' : $ownBox;
            $rules[] = ':where(' . $carrier . ':not([style*=' . $property . ']' . $own . ')){' . $property . ':0!important}';
        }
        $rules[] = ':where(' . $carrier . ':is([style*=margin],[style*=padding],[style*=border])){display:inline-block}';
        return implode("\n", $rules);
    }

    /**
     * Zero-margin defaults for boxes synthesized by block serialization.
     *
     * With author layers, HtmlCompilation pairs these defaults in the engine
     * layer with unlayered revert-layer bridges. Core's unlayered margins lose,
     * while an authored layered margin still wins over the engine fallback.
     *
     * @return list<string>
     */
    private static function notOwnMarginBox(string $serializedBlocks): string
    {
        $classes = self::ZERO_MARGIN_BOX_CLASSES;
        foreach ( self::DOCUMENT_OWN_MARGIN_BOX_CLASSES as $class ) {
            if ( str_contains($serializedBlocks, $class) ) {
                $classes[] = $class;
            }
        }

        return ':not(.' . implode(',.', $classes) . ')';
    }

    /** Whether a heading block stands for a source element that was no `h1`-`h6`. */
    private static function emitsSyntheticHeading(string $serializedBlocks): bool
    {
        return 1 === preg_match('/<h[1-6]\b[^>]*\bclass="(?=[^"]*\bwp-block-heading\b)[^"]*\b' . SourceBlockAttributeProjector::SYNTHETIC_HEADING_CLASS . '\b/', $serializedBlocks);
    }

    public function coreDefaultResetCss(string $serializedBlocks): array
    {
        $parts = array();
        if ( str_contains($serializedBlocks, TextLeafElementConverter::SEPARATOR_INLINE_BORDER_STYLE_CLASS) ) {
            // An inline border style can activate a side whose width comes from
            // the browser's hr default. Core's border reset replaces that
            // width with medium. Restore thin below projected author borders.
            $parts[] = 'hr.wp-block-separator:where(.' . TextLeafElementConverter::SEPARATOR_INLINE_BORDER_STYLE_CLASS . '){border-width:thin}';
        }
        if ( self::emitsSyntheticHeading($serializedBlocks) ) {
            // The source was no heading, so neither the browser's nor the
            // theme's heading look is its own. Two types' weight outranks the
            // `h1` of the global styles, which WordPress prints after this
            // stylesheet, and still loses to authored class rules.
            $parts[] = 'html :is(h1,h2,h3,h4,h5,h6):where(.wp-block-heading.' . SourceBlockAttributeProjector::SYNTHETIC_HEADING_CLASS . '){color:inherit;font-family:inherit;font-size:inherit;font-style:inherit;font-weight:inherit;letter-spacing:inherit;line-height:inherit;text-transform:inherit}';
            $parts[] = ':root :where(.wp-block-heading.' . SourceBlockAttributeProjector::SYNTHETIC_HEADING_CLASS . ':not(.' . FormFieldFrame::PARAGRAPH_CLASS . ')){margin-block-start:0;margin-block-end:0}';
        }
        if ( str_contains($serializedBlocks, NavigationResponsiveProjection::RIGHT_TO_LEFT_CLASS) ) {
            // Browsers indent a list at its start. Core's left-to-right
            // stylesheet clears only the left side of the list a menu adds.
            $parts[] = ':where(.wp-block-navigation.' . NavigationResponsiveProjection::RIGHT_TO_LEFT_CLASS . ' .wp-block-navigation__container){padding-right:0}';
        }
        // These boxes have no source margins. Keep the selectors at the low
        // weight needed to cancel Core's defaults (including :where(figure)).
        foreach ( array(
            SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS,
            SourceBlockAttributeProjector::SYNTHETIC_EMBED_FIGURE_CLASS,
        ) as $marker ) {
            if ( str_contains($serializedBlocks, $marker) ) {
                $parts[] = ':root :where(.' . $marker . '){margin-top:0;margin-bottom:0}';
            }
        }
        // Core's embed wrapper holds serialization whitespace, not authored text.
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::EMBED_NORMAL_WHITESPACE_CLASS) ) {
            $parts[] = ':root :where(.' . SourceBlockAttributeProjector::EMBED_NORMAL_WHITESPACE_CLASS . ' > .wp-block-embed__wrapper){white-space:normal}';
        }
        if ( str_contains($serializedBlocks, StandaloneBreakLowering::LINE_SPACER_CLASS) ) {
            // Core clears every spacer; an empty line sits beside a float.
            $parts[] = ':root :where(.' . StandaloneBreakLowering::LINE_SPACER_CLASS . '){clear:none}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS) ) {
            $parts[] = '.' . SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS . '{margin:0}';
        }
        $transparentFigures = array_values(array_filter(
            SourceBlockAttributeProjector::TRANSPARENT_IMAGE_FIGURE_CLASSES,
            static fn (string $figure): bool => str_contains($serializedBlocks, $figure)
        ));
        if ( array() !== $transparentFigures ) {
            // A transparent figure leaves the image nothing to fit, so the
            // `max-width:100%` that core and the base support rule put on a
            // core/image <img> is not the source's: its percentage zeroes the
            // replaced element's min-content contribution, so a flex item or a
            // shrink-to-fit column gets narrower than the image. Do not reset
            // an authored max-width: a projected type selector cannot outrank
            // this rule. Core's cap is unlayered, so with author layers this
            // reset needs the unlayered bridge too; a layered copy alone
            // always loses.
            $parts[] = ':root :where(figure:is(.' . implode(',.', $transparentFigures) . '):not(.' . SourceBlockAttributeProjector::AUTHOR_MAX_WIDTH_IMAGE_CLASS . ')).wp-block-image img{max-width:none}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_FILL_VIDEO_FIGURE_CLASS) ) {
            $parts[] = ':root :where(figure.' . SourceBlockAttributeProjector::SYNTHETIC_FILL_VIDEO_FIGURE_CLASS . '){margin:0}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_RATIO_VIDEO_FIGURE_CLASS) ) {
            $parts[] = ':root :where(figure.' . SourceBlockAttributeProjector::SYNTHETIC_RATIO_VIDEO_FIGURE_CLASS . '){margin:0}';
        }
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_AUTO_VIDEO_FIGURE_CLASS) ) {
            $parts[] = ':root :where(figure.' . SourceBlockAttributeProjector::SYNTHETIC_AUTO_VIDEO_FIGURE_CLASS . '){margin:0}';
        }
        if ( str_contains($serializedBlocks, HtmlCompilation::LOWERED_PARAGRAPH_CLASS) ) {
            $parts[] = ':root :where(p.' . HtmlCompilation::LOWERED_PARAGRAPH_CLASS . '){margin-block-start:0;margin-block-end:0}';
        }
        $userAgentMargins = array( FormFieldFrame::PARAGRAPH_CLASS => 'margin-block-start:1em;margin-block-end:1em' ) + UserAgentMarginBox::MARGINS;
        foreach ( $userAgentMargins as $marker => $margins ) {
            if ( ! str_contains($serializedBlocks, $marker) ) {
                continue;
            }
            // The box stands for a source <p>, <figure> or <dl>, whose
            // user-agent margins it lacks. Same weight as the flow resets
            // above, below author rules.
            $parts[] = ':root :where(.' . $marker . '){' . $margins . '}';
            if ( AuthorLayoutOwnership::emitsCssOwnedFlex($serializedBlocks) ) {
                $parts[] = ':root:root :where(.wp-block-group.' . self::CSS_OWNED_FLOW_CLASS . '.is-layout-flex)>:where(.' . $marker . '){' . $margins . '}';
            }
        }
        // A painted source box has no padding of its own: Core's 1em cover
        // padding must not fill the sides the author left unset.
        foreach ( array( CoverPattern::CONSUMED_BACKGROUND_CLASS, CoverPattern::SOURCE_PADDING_CLASS ) as $marker ) {
            if ( str_contains($serializedBlocks, $marker) ) {
                $parts[] = ':root :where(.wp-block-cover.' . $marker . '){padding:0}';
            }
        }
        if ( str_contains($serializedBlocks, MediaTextPattern::SOURCE_PADDING_CLASS) ) {
            // The content element is core's: the source column's own box inside
            // it carries any padding. Core's weight, printed after it, so an
            // author rule of that weight that reaches the element still wins.
            $parts[] = '.wp-block-media-text:where(.' . MediaTextPattern::SOURCE_PADDING_CLASS . ')>.wp-block-media-text__content{padding:0}';
        }
        if ( str_contains($serializedBlocks, BreadcrumbTrailRecognizer::AFTER_SEPARATOR_CLASS) ) {
            // Core's own weight, printed after it: every author rule for the
            // separator is projected at this weight or more, and comes later.
            $parts[] = '.wp-block-breadcrumbs:where(.' . BreadcrumbTrailRecognizer::AFTER_SEPARATOR_CLASS . ') li:not(:last-child)::after{margin:0;opacity:1}';
        }
        // A layout shell's inner-blocks carrier keeps the source wrapper's own
        // position in the canvas; authored editor position copies still win.
        if ( 1 === preg_match('~<!-- wp:[a-z0-9-]+/layout-shell[\s/]~', $serializedBlocks) ) {
            $parts[] = LayoutShellBlockGenerator::EDITOR_INNER_BLOCKS_CARRIER_CSS;
        }
        return $parts;
    }

    /**
     * Core block-shape overrides that always compete at unlayered weight.
     *
     * @return list<string>
     */
    public function coreOverrideCss(string $serializedBlocks): array
    {
        $parts = array();
        if ( str_contains($serializedBlocks, CoverPattern::INHERIT_COLOR_CLASS) ) {
            // The source hero states no colour, so no author rule competes:
            // its text keeps the inherited colour over core's white (and
            // is-light black) cover text until an editor colour is chosen.
            $parts[] = ':root .wp-block-cover.' . CoverPattern::INHERIT_COLOR_CLASS . ':not(.has-text-color){color:inherit}';
        }
        if ( str_contains($serializedBlocks, ElementConversionPrelude::SCRIPT_NAVIGATION_CLASS) ) {
            // Core copies the menu's classes onto its list, so a script-set
            // state class on the menu would never reach the copy. A source
            // list keeps its items; a source of bare links keeps them as the
            // menu's own items.
            $menu = '.wp-block-navigation.' . ElementConversionPrelude::SCRIPT_NAVIGATION_CLASS;
            $parts[] = $menu . '>.wp-block-navigation__container,'
                . $menu . ':not(.blocks-engine-list-navigation)>.wp-block-navigation__container>.wp-block-navigation-item{display:contents!important}';
        }
        if ( str_contains($serializedBlocks, NavigationResponsiveProjection::INLINE_LINKS_NAVIGATION_CLASS) ) {
            $menu = '.wp-block-navigation.' . NavigationResponsiveProjection::INLINE_LINKS_NAVIGATION_CLASS;
            $parts[] = $menu . '{display:block}'
                . "\n" . $menu . '>.wp-block-navigation__container{display:contents}'
                . "\n" . $menu . ' :where(.wp-block-navigation-item,.wp-block-navigation-item__content){display:inline}';
        }
        if ( str_contains($serializedBlocks, 'blocks-engine-list-navigation') ) {
            // Keep the display baseline at Core's weight, not above authored rules.
            // A source <li> has `align-items:normal`; Core centers its items,
            // which shrinks and centers anchors once authored CSS makes the
            // item a column flex box.
            // The overlay list follows core's own wrap setting, so a native
            // `layout.flexWrap:nowrap` keeps the source's single row (#2987).
            $parts[] = '.wp-block-navigation.blocks-engine-list-navigation{align-items:normal}'
                . "\n" . '.wp-block-navigation:where(.blocks-engine-list-navigation) .wp-block-navigation-item{display:list-item;align-items:normal}'
                . "\n" . '.wp-block-navigation:where(.blocks-engine-list-navigation:not(.blocks-engine-anchor-items-navigation)) .wp-block-navigation-item__content{display:inline}'
                . "\n" . (str_contains($serializedBlocks, 'blocks-engine-list-wrapper-navigation')
                    // A root folded from a wrapper around the list is the
                    // wrapper's box and the container is the list's own, so
                    // the list's authored display (an inline-block row of
                    // floats) lays the container out, not a flex row.
                    ? '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation .wp-block-navigation__container{flex-direction:inherit;align-items:inherit;flex-wrap:var(--navigation-layout-wrap,wrap);list-style:none}'
                        . "\n" . '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation:where(:not(.blocks-engine-list-wrapper-navigation)) .wp-block-navigation__container{display:flex}'
                    : '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation .wp-block-navigation__container{display:flex;flex-direction:inherit;align-items:inherit;flex-wrap:var(--navigation-layout-wrap,wrap);list-style:none}');
            if (str_contains($serializedBlocks, 'blocks-engine-native-responsive-navigation')) {
                $parts[] = '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation .wp-block-navigation__responsive-container:not(.is-menu-open) :where(.wp-block-navigation__responsive-close,.wp-block-navigation__responsive-dialog,.wp-block-navigation__responsive-container-content){flex-direction:inherit}'
                    . "\n" . '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation .wp-block-navigation__responsive-container:not(.is-menu-open){flex-direction:inherit}';
            }
            // The navigation host owns the source list's layout box. Core's
            // duplicate list is transport only; retaining a second flex box
            // would change source inline/block item packing. Overlay lists keep
            // Core's responsive interaction layout.
            $parts[] = '.wp-block-navigation.blocks-engine-list-navigation:not(.blocks-engine-native-responsive-navigation)>.wp-block-navigation__container{display:contents!important}';
        }

        return $parts;
    }

    /**
     * Structural repairs to Gutenberg's own generated markup — table-column
     * flex geometry, and inheriting text colour across a content-wrapping
     * link core cannot see — tagged {@see CascadeLayer::GENERATED_MARKUP_REPAIR}.
     *
     * @return list<CascadeRule>
     */
    public function generatedMarkupRepairCss(string $serializedBlocks, bool $layeredProviderFormBoxMargin = false): array
    {
        $parts = array();
        if (str_contains($serializedBlocks, ButtonLabelColorGuard::GROUP_COLOR_CLASS)) {
            // Beat the theme's default button colour without giving the group
            // or button wrapper extra weight against authored link rules.
            $parts[] = ':where(.has-text-color .' . ButtonLabelColorGuard::GROUP_COLOR_CLASS . ')>.wp-block-button__link:not(.has-text-color){color:inherit}';
        }
        if (str_contains($serializedBlocks, AuthoredButtonBlockGenerator::SURROUNDING_TEXT_COLOR_CLASS)) {
            // The source gave the button the colour of the text around it, so
            // inheriting shows the same until an owner recolours the block. The
            // author's rules keep the interaction states.
            $parts[] = ':where([class~="has-text-color"]) ' . str_repeat('.' . AuthoredButtonBlockGenerator::SURROUNDING_TEXT_COLOR_CLASS, 5) . ':not(:hover,:focus,:active,:disabled){color:inherit}';
        }
        if (str_contains($serializedBlocks, \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext::CLIPPED_SUBMENU_CLASS)) {
            // Closed in core's own terms: not hovered, not holding focus, not
            // toggled open, not inside the open overlay. Open, the author's box returns.
            $item = '.wp-block-navigation .wp-block-navigation-item.' . \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext::CLIPPED_SUBMENU_CLASS . ':not(:hover,:focus-within,.is-menu-open *)';
            $parts[] = $item . '>.wp-block-navigation__submenu-container:not(.wp-block-navigation-submenu__toggle[aria-expanded="true"]~*)'
                . '{padding-top:0!important;padding-bottom:0!important;border-top-width:0!important;border-bottom-width:0!important}';
        }
        if (str_contains($serializedBlocks, \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext::LABEL_TOGGLE_SUBMENUS_CLASS)) {
            // The source label is the toggle and paints no indicator: drop core's
            // icon and the room its toggle keeps for it, and open on hover as the source does.
            $item = '.wp-block-navigation.' . \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext::LABEL_TOGGLE_SUBMENUS_CLASS . ' .wp-block-navigation-item.open-on-click';
            $parts[] = $item . '>.wp-block-navigation__submenu-icon{display:none}'
                . "\n" . $item . '>.wp-block-navigation-submenu__toggle{padding-right:0}'
                . "\n" . '@media (hover:hover){' . $item . ':not(.is-menu-open *):hover>.wp-block-navigation__submenu-container{visibility:visible;overflow:visible;opacity:1;width:auto;height:auto;min-width:200px}}';
        }
        if (str_contains($serializedBlocks, \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext::NO_SUBMENU_ICON_CLASS)) {
            // Gutenberg's submenu edit view treats every editing mode but the
            // default as open-on-click, and then draws its icon whatever
            // showSubmenuIcon says. Only that state is matched: in the default
            // mode core honours the setting, so an owner's icon shows.
            $parts[] = ':root .editor-styles-wrapper .wp-block-navigation.' . \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext::NO_SUBMENU_ICON_CLASS
                . ' .wp-block-navigation-item.open-on-click>.wp-block-navigation__submenu-icon{display:none}';
        }
        if (str_contains($serializedBlocks, \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext::UNSEEN_SUBMENU_TOGGLE_CLASS)) {
            // The toggle takes no room. While a keyboard is on it, it lies over
            // the item's label, with the browser's focus ring even where the
            // author resets outlines. On a touch screen, it lies over a label that
            // links nowhere, so a tap there opens the submenu. The editor
            // draws a span in its place.
            $item = '.wp-block-navigation.' . \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPatternContext::UNSEEN_SUBMENU_TOGGLE_CLASS . ' .wp-block-navigation-item.has-child:not(.is-menu-open *)';
            $toggle = '>button.wp-block-navigation-submenu__toggle';
            $submenu = '.wp-block-navigation__submenu-container';
            $link = '.wp-block-navigation-item__content[href]';
            $overLabel = static fn (string $covered): string => $covered . '{display:grid}'
                . $covered . '>:not(' . $submenu . '){grid-area:1/1}'
                . $covered . $toggle . '{position:relative;z-index:1;place-self:stretch;contain:size;width:auto;height:auto;clip-path:none}';
            $parts[] = $item . '>span.wp-block-navigation__submenu-icon,' . $item . $toggle . '>svg{display:none}'
                . "\n" . $item . $toggle . '{position:absolute;width:1px;height:1px;min-width:0;margin:0;padding:0;background:none;clip-path:inset(50%)}'
                . "\n" . $overLabel($item . ':has(' . $toggle . ':focus-visible)')
                . $item . $toggle . ':focus-visible{outline:revert}'
                . "\n" . '@media (any-pointer:coarse){' . $overLabel($item . ':not(:has(>' . $link . ',>:not(' . $submenu . ') ' . $link . '))') . '}';
        }
        if (str_contains($serializedBlocks, 'blocks-engine-social-source-non-list')) {
            // Lowering a div/span to ul must not introduce UA list margins.
            // Zero specificity leaves every authored margin (including type
            // selectors and conditional rules) in control of the source box.
            $parts[] = ':where(ul.blocks-engine-social-source-non-list){margin-top:0;margin-bottom:0}';
            // Blockify the anchor as in the source flex cluster, without an
            // inline line box from Core's 24px social-link font. Outrank Core's
            // three-class inline-block item rule, including when it loads later.
            $parts[] = 'ul.blocks-engine-social-source-non-list.wp-block-social-links > li.wp-block-social-link{display:flex}';
            // Inline source items in a block-flow row share a line, spaced by
            // the row's word spacing; flex items blockify inline-flex anyway.
            $parts[] = 'ul.blocks-engine-social-source-non-list.' . \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\SocialLinksPattern::INLINE_ITEMS_CLASS . '.wp-block-social-links > li.wp-block-social-link{display:inline-flex}';
        }
        if ( str_contains($serializedBlocks, self::SLIDESHOW_GALLERY_CLASS) ) {
            $gap = '16px';
            $parts[] = ':root .wp-block-gallery.' . self::SLIDESHOW_GALLERY_CLASS . '.has-nested-images{display:flex;flex-wrap:wrap;gap:' . $gap . '}'
                . "\n" . ':root .wp-block-gallery.' . self::SLIDESHOW_GALLERY_CLASS . '.has-nested-images>.wp-block-image{box-sizing:border-box;flex:0 0 auto !important;margin:0;min-width:0;max-width:100%}'
                . "\n" . ':root .wp-block-gallery.' . self::SLIDESHOW_GALLERY_CLASS . '.columns-2>.wp-block-image{width:calc((100% - ' . $gap . ') / 2) !important}'
                . "\n" . ':root .wp-block-gallery.' . self::SLIDESHOW_GALLERY_CLASS . '.columns-3>.wp-block-image{width:calc((100% - 2 * ' . $gap . ') / 3) !important}'
                . "\n" . ':root .wp-block-gallery.' . self::SLIDESHOW_GALLERY_CLASS . '.columns-4>.wp-block-image{width:calc((100% - 3 * ' . $gap . ') / 4) !important}'
                . "\n" . ':root .wp-block-gallery.' . self::SLIDESHOW_GALLERY_CLASS . '.columns-5>.wp-block-image{width:calc((100% - 4 * ' . $gap . ') / 5) !important}'
                . "\n" . ':root .wp-block-gallery.' . self::SLIDESHOW_GALLERY_CLASS . '.columns-6>.wp-block-image{width:calc((100% - 5 * ' . $gap . ') / 6) !important}'
                . "\n" . ':root .wp-block-gallery.' . self::SLIDESHOW_GALLERY_CLASS . '.columns-7>.wp-block-image{width:calc((100% - 6 * ' . $gap . ') / 7) !important}'
                . "\n" . ':root .wp-block-gallery.' . self::SLIDESHOW_GALLERY_CLASS . '.columns-8>.wp-block-image{width:calc((100% - 7 * ' . $gap . ') / 8) !important}'
                . "\n" . ':root .wp-block-gallery.' . self::SLIDESHOW_GALLERY_CLASS . '.is-cropped>.wp-block-image img{aspect-ratio:1;height:auto;object-fit:cover;width:100%}';
        }
        if ( str_contains($serializedBlocks, ScrollStripPresentation::CLASS_NAME) ) {
            // One scrolling row of source-sized tiles; Core wraps a gallery
            // into columns and caps each image at its column.
            $strip = ':root .wp-block-gallery.' . ScrollStripPresentation::CLASS_NAME . '.has-nested-images';
            $parts[] = $strip . '{display:flex;flex-wrap:nowrap;justify-content:flex-start;min-width:0;overflow-x:auto;overflow-y:hidden}'
                . "\n" . $strip . '>figure.wp-block-image:not(#individual-image){flex:0 0 auto;width:auto;max-width:none;margin:0}'
                . "\n" . $strip . '>figure.wp-block-image img{max-width:none!important}';
        }
        if ( str_contains($serializedBlocks, LayoutTableLowering::LAYOUT_TABLE_ROOT_CLASS) ) {
            // A lowered table root stays a block formatting context, as the
            // source table was: it moves below a float it cannot fit beside
            // instead of squeezing its columns into the space next to it.
            // Zero specificity: Core layout displays and author CSS still win.
            $parts[] = ':where(.wp-block-group.' . LayoutTableLowering::LAYOUT_TABLE_ROOT_CLASS . '){display:flow-root}';
        }
        if ( str_contains($serializedBlocks, \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ColumnsPattern::FLOAT_WIDTHS_CLASS) ) {
            // An auto basis reads the author's width at *each* breakpoint,
            // including calc() and variables, rather than freezing desktop
            // pixels into an inline width attribute. No equal-grow default.
            $row = '.wp-block-columns.' . \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ColumnsPattern::FLOAT_WIDTHS_CLASS;
            $parts[] = ':root ' . $row . '{flex-wrap:wrap!important;gap:0}'
                . "\n" . ':root ' . $row . '>.wp-block-column{flex-basis:auto;flex-grow:0;flex-shrink:0}'
                // A normal-flow auto-width block fills the row. Zero
                // specificity lets every authored width override the fallback.
                . "\n" . ':where(' . $row . '>.wp-block-column){width:100%}';
        }
        if ( str_contains($serializedBlocks, self::LAYOUT_TABLE_COLUMNS_CLASS) ) {
            $parts[] = ':root .wp-block-columns.' . self::LAYOUT_TABLE_COLUMNS_CLASS . ':not(:where(.blocks-engine-layout-table-table,.blocks-engine-layout-table-row)){display:flex;flex-wrap:nowrap;gap:0;box-sizing:border-box}'
                // A source table has no bottom margin; Core gives Columns a
                // zero-specificity 1.75em. One class outranks only that default.
                . "\n" . ':where(.wp-block-columns).' . self::LAYOUT_TABLE_COLUMNS_CLASS . '{margin-bottom:0}'
                . "\n" . ':root .wp-block-columns.' . self::LAYOUT_TABLE_COLUMNS_CLASS . '>.wp-block-column:not(:where(.blocks-engine-layout-table-cell)){box-sizing:border-box;min-width:0}'
                . "\n" . ':root .wp-block-columns.' . self::LAYOUT_TABLE_COLUMNS_CLASS . '>.wp-block-column[style*="flex-basis"]{flex-grow:0}'
                . "\n" . ':where(.wp-block-columns.' . self::LAYOUT_TABLE_COLUMNS_CLASS . '>.wp-block-column){padding:1px}';
            // Native wrappers retain auto table tracks, including min-content
            // overflow and shared multi-row sizing. These are generated-markup
            // repairs, scoped solely to positively classified layout tables.
            // `:root` outranks Core's global layout display (`body .is-layout-flex`),
            // which the native Columns row always carries.
            $parts[] = ':root .wp-block-columns:where(.blocks-engine-layout-table-table),:root .wp-block-group:where(.blocks-engine-layout-table-table){display:table;margin:0}'
                . "\n" . ':where(.blocks-engine-layout-table-table){border-collapse:separate;border-spacing:2px}'
                . "\n" . ':root .wp-block-columns:where(.blocks-engine-layout-table-row){display:table-row;margin:0}'
                // A caption box is as wide as its table and takes no column.
                . "\n" . ':root .wp-block-columns:where(.' . LayoutTableLowering::LAYOUT_TABLE_SPANNING_ROW_CLASS . '){display:table-caption;caption-side:bottom}'
                . "\n" . ':root .' . LayoutTableLowering::LAYOUT_TABLE_SPANNING_ROW_CLASS . '>.blocks-engine-layout-table-cell{display:block}'
                . "\n" . '.blocks-engine-layout-table-cell{display:table-cell;box-sizing:content-box;word-break:normal;overflow-wrap:normal}'
                . "\n" . ':where(.blocks-engine-layout-table-cell){vertical-align:middle;padding:1px}'
                . "\n" . ':root .blocks-engine-layout-table-cell .blocks-engine-synthetic-image-figure-inline{display:contents;margin:0}'
                . "\n" . '.blocks-engine-layout-table-cell :where(.blocks-engine-synthetic-image-figure-inline) img{display:inline;max-width:none;vertical-align:baseline}';
        }
        if ( str_contains($serializedBlocks, LinkWrapperPropagator::STRETCHED_LINK_GROUP_CLASS) || str_contains($serializedBlocks, LinkWrapperPropagator::STRETCHED_LINK_CARRIER_CLASS) ) {
            // One shared rule per site, independent of the number of cards.
            // The card's own author position wins (zero specificity), and the
            // hitbox exists only on the front end so the editor keeps every
            // inner block selectable.
            $frontEnd = ':where(body:not(.editor-styles-wrapper):not(.wp-admin)) ';
            $link = '.' . LinkWrapperPropagator::STRETCHED_LINK_CARRIER_CLASS . '>a';
            $parts[] = ':where(.' . LinkWrapperPropagator::STRETCHED_LINK_GROUP_CLASS . '){position:relative}'
                // The title shows its own text colour, until the block sets a
                // link colour: core then paints the link at this weight.
                . ':root :where(.' . LinkWrapperPropagator::STRETCHED_LINK_CARRIER_CLASS . ':not(.has-link-color))>a{color:inherit}'
                . $link . '{text-decoration:inherit;font:inherit;letter-spacing:inherit;text-transform:inherit}'
                . $frontEnd . $link . '::after{content:"";position:absolute;inset:0}';
        }
        if ( str_contains($serializedBlocks, LinkWrapperPropagator::STRETCHED_LINK_BUTTON_CLASS) ) {
            // Above the hitbox, so the button still answers to the pointer.
            $parts[] = ':where(.' . LinkWrapperPropagator::STRETCHED_LINK_BUTTON_CLASS . '){position:relative;z-index:1}';
        }
        if ( str_contains($serializedBlocks, LinkWrapperPropagator::OVERLAID_LINK_GROUP_CLASS) ) {
            // The overlay was part of the source link; now it covers it.
            $group = ':where(body:not(.editor-styles-wrapper):not(.wp-admin)) .' . LinkWrapperPropagator::OVERLAID_LINK_GROUP_CLASS;
            $parts[] = $group . '{pointer-events:none}' . $group . ' :is(a,img,button){pointer-events:auto}';
        }
        if ( str_contains($serializedBlocks, LinkWrapperPropagator::PROPAGATED_LINK_CARRIER_CLASS) ) {
            // A propagated card link wraps all of the block's source children.
            // Layout-transparent, so the source element's flex/grid row still
            // lays out those children directly; the link stays clickable
            // through them.
            $parts[] = ':root :where(.' . LinkWrapperPropagator::PROPAGATED_LINK_CARRIER_CLASS . ')>a:only-child{display:contents}';
            // The editor's box for a boxless synthetic carrier around such a
            // link stands in for no source box: the link it holds has none to
            // take margins, so neither does the box.
            $parts[] = ':where(:root .editor-styles-wrapper p.' . SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . '.' . LinkWrapperPropagator::PROPAGATED_LINK_CARRIER_CLASS . ':not(.' . SourceBlockAttributeProjector::SOURCE_BOX_PARAGRAPH_CLASS . ',.' . SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS . '):has(>a:only-child))[contenteditable="true"]{margin:0!important}';
        }
        if ( str_contains($serializedBlocks, FallbackEmitter::LINK_CONTENTS_CLASS) ) {
            // A source link restored around frozen component content adds only
            // navigation: its content keeps the source box and paint.
            $parts[] = ':root :where(a.' . FallbackEmitter::LINK_CONTENTS_CLASS . '){display:contents;color:inherit;text-decoration:inherit}';
        }
        if ( 1 === preg_match('/<input\b[^>]*\btype\s*=\s*["\']?date["\'\s>\/]/i', $serializedBlocks) ) {
            // A source date control hands off to the provider's date field,
            // which prints a visible "YYYY-MM-DD" format hint the source never
            // painted. Its description link (aria-describedby) survives
            // display:none; the hints row stops boxing so other hints stay put.
            $parts[] = '.grunion-field-wrap .contact-form__field-hints:has(>.contact-form__field-format){display:contents}'
                . "\n" . '.grunion-field-wrap .contact-form__field-hints>.contact-form__field-format{display:none}';
        }
        if ( $layeredProviderFormBoxMargin && 1 === preg_match('/<form\b[^>]*\bclass="[^"]*\bwp-block-group\b/', $serializedBlocks) ) {
            // A source form box survives as a Group inside the provider's
            // flex form block, whose Core flex-item reset (0,1,1) would erase
            // its authored margins (`mx-auto` centering, stacking). Hand the
            // box's margin back to the layered author cascade. Only when every
            // author margin on those boxes is layered: `revert-layer` here
            // would also roll back an unlayered author margin.
            $parts[] = 'body :where(.wp-block-jetpack-contact-form.is-layout-flex)>div.wp-block-group{margin:revert-layer}';
        }
        foreach ( SourceBlockAttributeProjector::PROPAGATED_LINK_INHERITED_PROPERTY_CLASSES as $property => $carrierClass ) {
            if ( str_contains($serializedBlocks, $carrierClass) ) {
                // The source styled this text; the anchor around it only exists
                // because a content-wrapping link was pushed into the block. It
                // follows the author cascade so a later authored rule can still
                // restyle the link deliberately.
                // A link colour set on the block itself wins over it.
                $parts[] = ':root :where(.' . $carrierClass . ('color' === $property ? ':not(.has-link-color)' : '') . ')>a{' . $property . ':inherit}';
            }
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::GENERATED_MARKUP_REPAIR, $css),
            $parts
        );
    }

    /**
     * Excludes content inside an editable rich text (the editor renders each
     * RichText as a `contenteditable` element) from the editor device island
     * rules. `:not()` with a complex argument adds the argument's specificity
     * (0,1,0), and the block itself, the `contenteditable` element,
     * still matches.
     */
    private const OUTSIDE_RICH_TEXT = ':not([contenteditable] *)';

    /**
     * Mirrors the capture device visibility sheet for native blocks carrying
     * the class form of its markers. Without a selection the capture shows its
     * default document, which the capture contract defines as desktop.
     *
     * @return list<CascadeRule>
     */
    public function deviceVisibilityCss(string $serializedBlocks): array
    {
        $editorVariants = array();
        foreach (array(CaptureEvidence::DESKTOP_ONLY_CLASS, CaptureEvidence::MOBILE_ONLY_CLASS) as $class) {
            if (str_contains($serializedBlocks, $class)) {
                $editorVariants[$class] = ':root .editor-styles-wrapper .' . $class . self::OUTSIDE_RICH_TEXT;
            }
        }
        // Captured device islands remain separate editable content. Their
        // viewport visibility sheet belongs to the front end: hiding an island
        // in the editor makes its native blocks impossible to select or replace.
        // A device run inside a block's rich text (a `<mark>` carrying one
        // device's wording, a device-only line break) is not an island: its
        // block is selectable either way. Exposing it as a block would break
        // the text into extra lines, grow the block past its source box, and
        // lay it over neighbouring layers, so rich text keeps the front-end
        // visibility in the editor too.
        $editorCss = '';
        if (array() !== $editorVariants) {
            // Device copies often share absolute source coordinates. Once both
            // are exposed, they must occupy separate editor flow boxes, rather
            // than covering each other's block selection targets. Ancestor
            // tracks and out-of-flow media wrappers must expand too; otherwise
            // the second variant overflows underneath the next editable group.
            // Use normal block flow for those editor ancestors: retained grid
            // placement and flex tracks can still overlap the expanded copies,
            // even with auto heights. The front-end layout stays source-owned.
            // A source size container (`container-type:size`) ignores its
            // contents when sizing, so its auto height stays 0 and the
            // expanded copies overflow beneath the following content: drop
            // the containment in the editor so those heights take effect.
            // Both variants share one rule per target: this sheet ships on
            // every route, so a repeated declaration block is page weight.
            $list = static fn (string $suffix): string => implode(',', array_map(static fn (string $selector): string => $selector . $suffix, $editorVariants));
            $ancestors = implode(',', array_map(static fn (string $class): string => ':root .editor-styles-wrapper .wp-block-group:has(.' . $class . self::OUTSIDE_RICH_TEXT . ')', array_keys($editorVariants)));
            $editorCss = $list('') . '{display:block!important;position:relative!important;inset:auto!important;height:auto!important;min-height:0!important;transform:none!important;container-type:normal!important}'
                . $list(' figure.wp-block-image') . '{display:block!important;position:relative!important;inset:auto!important;height:auto!important}'
                . $list(' img') . '{position:static!important;width:auto!important;height:auto!important;max-width:100%!important}'
                . $ancestors . '{display:block!important;height:auto!important;min-height:0!important;max-height:none!important;aspect-ratio:auto!important;grid-template-rows:none!important;grid-auto-rows:auto!important;position:relative!important;inset:auto!important;overflow:visible!important;container-type:normal!important}';
        }
        $editorRules = '' !== $editorCss
            ? array(new CascadeRule(CascadeLayer::BLOCK_RENDER_REPAIR, $editorCss))
            : array();
        $prefixes = implode('|', array_map(static fn (string $prefix): string => preg_quote($prefix, '/'), array(EngineMarker::DEVICE_ONLY_CLASS_PREFIX, EngineMarker::DEVICE_HIDE_CLASS_PREFIX, EngineMarker::DEVICE_DISCLOSURE_CLASS_PREFIX)));
        if (! preg_match_all('/(?<![\\w-])(' . $prefixes . ')([a-z][a-z0-9_-]{0,63})(?![\\w-])/', $serializedBlocks, $matches, PREG_SET_ORDER)) {
            return $editorRules;
        }
        $selected = CaptureEvidence::SELECTED_DOCUMENT;
        $selectors = array();
        $unfolded = array();
        foreach ($matches as [, $prefix, $profile]) {
            $class = '.' . $prefix . $profile;
            $isDefault = 'desktop' === $profile;
            if (EngineMarker::DEVICE_HIDE_CLASS_PREFIX !== $prefix) {
                $elsewhere = array('html[' . $selected . ']:not([' . $selected . '="' . $profile . '"]) ' . $class);
                if (! $isDefault) {
                    $elsewhere[] = 'html:not([' . $selected . ']) ' . $class;
                }
                foreach ($elsewhere as $selector) {
                    // Without its toggle the section is plain content, whose
                    // own box is the only one around it.
                    if (EngineMarker::DEVICE_DISCLOSURE_CLASS_PREFIX === $prefix) $unfolded[] = $selector . '::details-content';
                    // The summary's own presentation shows it with importance too.
                    $selectors[] = $selector . (EngineMarker::DEVICE_DISCLOSURE_CLASS_PREFIX === $prefix ? '.wp-block-details' . $class . '>summary' : '');
                }
            } else {
                $selectors[] = 'html[' . $selected . '="' . $profile . '"] ' . $class;
                if ($isDefault) {
                    $selectors[] = 'html:not([' . $selected . ']) ' . $class;
                }
            }
        }
        $selectors = array_values(array_unique($selectors));
        sort($selectors);
        $rules = array(new CascadeRule(CascadeLayer::BLOCK_RENDER_REPAIR, implode(',', $selectors) . '{display:none!important}'));
        if (array() !== $unfolded) {
            $unfolded = array_values(array_unique($unfolded));
            sort($unfolded);
            $rules[] = new CascadeRule(CascadeLayer::BLOCK_RENDER_REPAIR, implode(',', $unfolded) . '{display:contents!important}');
        }
        return array_merge($editorRules, $rules);
    }

    public function socialLinkCss(string $serializedBlocks): array
    {
        $parts = array();
        if ( str_contains($serializedBlocks, 'wp:social-link') ) {
            // core/social-links paints its own icon for every service. The source
            // cluster painted icon-font glyphs through pseudo-elements on the very
            // items core now owns, so both icons would render on each link.
            $parts[] = ':root .wp-block-social-links:where(.blocks-engine-social-source-cluster) .wp-social-link::before,'
                . ':root .wp-block-social-links:where(.blocks-engine-social-source-cluster) .wp-social-link:not(:where(.blocks-engine-social-source-item))::after,'
                . ':root .wp-block-social-links:where(.blocks-engine-social-source-cluster) .wp-social-link:not(:where(.blocks-engine-social-source-glyph))>a::before,'
                . ':root .wp-block-social-links:where(.blocks-engine-social-source-cluster) .wp-social-link>a::after{content:none}';
            // Source artwork is painted inside the source anchor, whose own
            // background remains live. Core's service tile is an extra box.
            $parts[] = ':root .wp-block-social-links .wp-social-link.blocks-engine-social-source-glyph{background:transparent}';
            if ( str_contains($serializedBlocks, SocialSourceStyleProjector::ARTWORK_CLASS) ) {
                $parts[] = ':root .wp-block-social-links .wp-social-link.' . SocialSourceStyleProjector::ARTWORK_CLASS . '{background:transparent}';
            }
            if ( str_contains($serializedBlocks, SocialSourceStyleProjector::SOURCE_BOX_CLASS) ) {
                // Core pads every link by .25em; a source link has only the
                // padding its author gave it. One type above core's default and
                // below every projected author rule. The class sits on the li on
                // the front end and on the button in the editor.
                $parts[] = ':root :where(.' . SocialSourceStyleProjector::SOURCE_BOX_CLASS . ')>a,:root button:where(.' . SocialSourceStyleProjector::SOURCE_BOX_CLASS . '){padding:0}';
            }
            // The source cluster was an inline box, so its container's text
            // alignment placed it. core's list is a full-width flex row, which
            // packs the items at the start instead. An inline flex row resolves
            // through that same alignment, for centered and start-aligned
            // containers alike, while an explicit justification still wins.
            $parts[] = ':root ul.wp-block-social-links:where(.blocks-engine-social-source-cluster):not([class*="is-content-justification-"]){display:inline-flex}';
            $parts[] = ':root ul.wp-block-social-links:where(.blocks-engine-social-source-cluster).is-content-justification-left{justify-content:flex-start}'
                . ':root ul.wp-block-social-links:where(.blocks-engine-social-source-cluster).is-content-justification-center{justify-content:center}'
                . ':root ul.wp-block-social-links:where(.blocks-engine-social-source-cluster).is-content-justification-right{justify-content:flex-end}'
                . ':root ul.wp-block-social-links:where(.blocks-engine-social-source-cluster).is-content-justification-space-between{justify-content:space-between}';
        }
        if ( str_contains($serializedBlocks, 'has-visible-labels') ) {
            // Core prints a label at .65em of its icon size. A source label is
            // the link's own text, at the link's own size; the margin keeps the
            // width core gives it. An icon size preset the owner chooses brings
            // core's proportions back.
            $parts[] = ':root .wp-block-social-links' . self::LABELLED_SOCIAL_ROW . ' .wp-social-link .wp-block-social-link-label:not(.screen-reader-text){font-size:1em;margin-inline:.325em}';
        }
        if (str_contains($serializedBlocks, 'blocks-engine-social-source-row')) {
            $parts[] = ':root ul.wp-block-social-links.blocks-engine-social-source-row,'
                . ':root ul.wp-block-social-links.blocks-engine-social-source-row>.wp-social-link{display:contents}';
            $parts[] = ':root ul.wp-block-social-links.blocks-engine-social-source-row>.wp-social-link{font:inherit;color:inherit}';
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::BLOCK_RENDER_REPAIR, $css),
            $parts
        );
    }

    /**
     * Repairs for how a promoted list-navigation's host renders across its
     * responsive/dialog/sidebar/brand-carrier variants — tagged
     * {@see CascadeLayer::LIST_NAVIGATION_REPAIR}.
     *
     * @return list<CascadeRule>
     */
    public function listNavigationHostRepairCss(string $serializedBlocks, string $mobileOverlayBackground): array
    {
        $parts = array();
        if ( ! str_contains($serializedBlocks, 'blocks-engine-list-navigation') ) {
            return array();
        }
        // Keep only source-responsive navigation hosts visible. Ordinary
        // link rows retain authored mobile display rules without core's
        // overlay control replacing them.
        if ( str_contains($serializedBlocks, 'blocks-engine-native-responsive-navigation') ) {
            // Core's overlay is the only reason this host must stay visible.
            // Force that below Core's 600px overlay breakpoint so a phone
            // trigger is not hidden by the author's `display:none`. Leave
            // desktop display to the source: a table-cell + float:right menu
            // (or any other end justification) is otherwise restated as flex
            // and the list snaps to the start edge of the nav box.
            $parts[] = '@media(max-width:599px){.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation{display:flex!important}}';
            // overlayMenu mobile wraps the list in a width:100% container whose
            // inner content box is display:flex. That formatting context
            // ignores the source list's float/end justification, so desktop
            // links jump from the right edge to the left of an otherwise
            // unchanged nav box. Flatten the wrappers while the overlay is
            // closed so the list participates in the host's layout the same
            // way overlayMenu never did.
            $host = '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation';
            $closed = $host . ' .wp-block-navigation__responsive-container:not(.is-menu-open)';
            $parts[] = '@media(min-width:600px){' . $closed . ','
                . $closed . ' .wp-block-navigation__responsive-close,'
                . $closed . ' .wp-block-navigation__responsive-dialog,'
                . $closed . ' .wp-block-navigation__responsive-container-content{display:contents!important}}';
        }
        if ( str_contains($serializedBlocks, 'blocks-engine-sidebar-navigation-carrier') ) {
            // Core's mobile overlay is active at this breakpoint. The source
            // rail counterpart is intentionally collapsed there, so release
            // only the generated carrier and let native navigation own it.
            $parts[] = '@media(max-width:600px){nav.wp-block-group.blocks-engine-sidebar-navigation-carrier{position:relative!important;inset:auto!important;width:auto!important;height:auto!important;min-height:0!important;z-index:auto!important}nav.wp-block-group.blocks-engine-sidebar-navigation-carrier>.wp-block-navigation{width:100%!important;height:auto!important}nav.wp-block-group.blocks-engine-sidebar-navigation-carrier>.wp-block-navigation>.wp-block-navigation__responsive-container-open{display:flex!important;visibility:visible!important}'
                // The square is for core's icon; an opener that is a word (`Menu`) has the size of its text.
                . 'nav.wp-block-group.blocks-engine-sidebar-navigation-carrier>.wp-block-navigation:has(>.wp-block-navigation__responsive-container-open>svg){min-height:48px!important}nav.wp-block-group.blocks-engine-sidebar-navigation-carrier>.wp-block-navigation>.wp-block-navigation__responsive-container-open:has(>svg){width:48px!important;height:48px!important;padding:12px!important}}';
        }
        if ( str_contains($serializedBlocks, 'blocks-engine-projected-dialog-navigation') ) {
            $fallbackTextColor = '';
            if ( '' === $mobileOverlayBackground ) {
                $mobileOverlayBackground = '#fff';
                $fallbackTextColor = 'color:#111!important;';
            }
            $projectedOpenMenu = '.wp-block-navigation.blocks-engine-projected-dialog-navigation .wp-block-navigation__responsive-container.is-menu-open';
            $parts[] = $projectedOpenMenu . '{background:' . $mobileOverlayBackground . '!important;' . $fallbackTextColor . 'position:fixed!important;inset:0!important;padding:clamp(4rem,12vh,7rem) clamp(1.5rem,6vw,4rem) 2rem!important;overflow-y:auto!important;z-index:99998!important}'
                . "\n" . $projectedOpenMenu . ' .wp-block-navigation__responsive-container-content{align-items:flex-start!important;justify-content:flex-start!important;gap:1rem!important;width:100%!important}'
                . "\n" . $projectedOpenMenu . ' .wp-block-navigation__container{align-items:flex-start!important;gap:.75rem!important;width:100%!important}'
                . "\n" . $projectedOpenMenu . ' .wp-block-navigation-item__content{' . $fallbackTextColor . 'font-size:clamp(1.125rem,4vw,1.5rem)!important;line-height:1.4!important;padding:.5rem 0!important}'
                . "\n" . $projectedOpenMenu . ' .wp-block-navigation__responsive-container-close{background:#fff!important;color:#111!important;position:fixed!important;top:1rem!important;right:1rem!important;padding:.75rem!important;z-index:1!important}'
                . "\n" . 'body.admin-bar ' . $projectedOpenMenu . '{top:var(--wp-admin--admin-bar--height,32px)!important}'
                . "\n" . 'body.admin-bar ' . $projectedOpenMenu . ' .wp-block-navigation__responsive-container-close{top:calc(1rem + var(--wp-admin--admin-bar--height,32px))!important}';
        }
        // Size a carried menu to its content when it sits inside a brand
        // carrier. The carrier renders <nav> and core/navigation renders
        // another <nav> inside it, so an authored `header nav` rule matches
        // both, and the block's auto flex-basis resolves to the whole
        // available width where the authored <ul> was content-sized. The
        // landmark's `justify-content:space-between` then has nothing left
        // to distribute and the brand is squeezed until it wraps: measured
        // on silver-summit at 1366px, brand 181x44 and menu 308 at x=962
        // became 155x82 and menu 1005 at x=265. `max-width:100%` keeps the
        // block shrinkable, so a narrow viewport still hands over to core's
        // responsive overlay rather than overflowing the page.
        // core's navigation renderer repeats the block's class list on the
        // inner container, so a single authored box is painted twice: once
        // on the <nav> and again on its <ul>. Measured on busybearscleaning
        // at 1440px, an authored 19.3517px padding produced a 105.78px menu
        // against the source's 68.09px. The source declared that box on one
        // element, so the repeated container copy is neutralized and the
        // authored geometry keeps its single application.
        // An authored selector can outrank any generated one, so the reset
        // is declared important. The <nav> keeps the authored class list and
        // therefore still paints the source box exactly once, whether the
        // source declared it on the menu element or on its list.
        $parts[] = 'nav.wp-block-group.blocks-engine-brand-navigation-carrier>.wp-block-navigation.blocks-engine-list-navigation{width:max-content;max-width:100%}';

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::LIST_NAVIGATION_REPAIR, $css),
            $parts
        );
    }

    /**
     * Overlay-background and submenu-overflow follow-ups for a promoted
     * list-navigation, emitted once the host repair and item-anchor rules
     * are known — tagged {@see CascadeLayer::LIST_NAVIGATION_REPAIR}.
     *
     * @return list<CascadeRule>
     */
    public function listNavigationOverlayRepairCss(string $serializedBlocks, string $mobileOverlayBackground): array
    {
        $parts = array();
        if ( ! str_contains($serializedBlocks, 'blocks-engine-list-navigation') ) {
            return array();
        }
        if ( '' !== $mobileOverlayBackground ) {
            $parts[] = '.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation__responsive-container.is-menu-open{background:' . $mobileOverlayBackground . '!important}';
        }
        if ( str_contains($serializedBlocks, 'wp:navigation-submenu') ) {
            // Source shell containers commonly clip their original, in-flow
            // menu. Core's generated desktop submenu extends outside that
            // box, so release only converted Group ancestors that contain it.
            // Zero specificity lets an authored !important overflow remain
            // authoritative, and leaves Core's mobile overlay untouched. A
            // landmark that scrolls its menu keeps its clip: released, the row
            // widens the page. So does a wrapper that also holds <main>: it
            // clips at the page edge, not at the menu, and the submenu opens
            // inside it over the content.
            $released = str_contains($serializedBlocks, NavigationPattern::SCROLLING_LANDMARK_CLASS)
                ? '.wp-block-group:not(.' . NavigationPattern::SCROLLING_LANDMARK_CLASS . ')'
                : '.wp-block-group';
            $parts[] = ':where(' . $released . ':not(:has(main)):has(.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation-submenu)){overflow:visible!important}';
            if ( str_contains($serializedBlocks, NavigationPattern::UNCLIPPED_SUBMENU_CLASS) ) {
                // Core positions the menu and its items, which would put the
                // submenu's containing block inside the scrolling landmark and
                // clip it. Leave them unpositioned, as in the source, so an
                // open submenu takes its static place under the item. Core
                // hides a closed submenu without removing its box: keep that
                // box at the left edge, or an item scrolled out of view would
                // widen the page. Nested submenus and Core's opened mobile
                // overlay keep Core's positioning.
                $landmark = '.' . NavigationPattern::UNCLIPPED_SUBMENU_CLASS . ':not(:has(.is-menu-open))';
                $item = ' .wp-block-navigation__container>.wp-block-navigation-item';
                $parts[] = $landmark . ',' . $landmark . ' :is(.wp-block-navigation,.wp-block-navigation__responsive-container,.wp-block-navigation__responsive-dialog,.wp-block-navigation__container),' . $landmark . $item . '{position:static!important}';
                $parts[] = $landmark . $item . '>.wp-block-navigation__submenu-container{inset:auto!important}';
                $parts[] = $landmark . $item . ':not(:hover,:focus-within,:has(>[aria-expanded="true"]))>.wp-block-navigation__submenu-container{left:0!important}';
            }
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::LIST_NAVIGATION_REPAIR, $css),
            $parts
        );
    }

    /**
     * A second, later wave of block-render repairs (inline-navigation
     * display, social-links logo-only styling, source social-item spacing)
     * — tagged {@see CascadeLayer::SECONDARY_BLOCK_RENDER_REPAIR}.
     *
     * @return list<CascadeRule>
     */
    public function secondaryBlockRenderRepairCss(string $serializedBlocks): array
    {
        $parts = array();
        if ( str_contains($serializedBlocks, TabsPattern::CONTENT_BETWEEN_CLASS) ) {
            $between = ':root .' . TabsPattern::CONTENT_BETWEEN_CLASS;
            $parts[] = $between . '{display:grid;grid-template-columns:minmax(0,1fr)}'
                . $between . '>.wp-block-tabs{display:contents}'
                . $between . '>.wp-block-tabs>.wp-block-tab-panels{order:1}';
        }
        if ( str_contains($serializedBlocks, 'blocks-engine-inline-navigation') ) {
            $parts[] = '.wp-block-navigation.blocks-engine-native-responsive-navigation.blocks-engine-inline-navigation{display:inline-flex!important}';
        }
        if ( str_contains($serializedBlocks, 'wp:social-links') ) {
            $parts[] = '.wp-block-social-links:where(.blocks-engine-social-source-cluster).is-style-logos-only .wp-social-link{background-image:none;background-color:transparent}';
        }
        if ( str_contains($serializedBlocks, CoverPattern::CONSUMED_BACKGROUND_CLASS) ) {
            $parts[] = ':root .wp-block-cover.' . CoverPattern::CONSUMED_BACKGROUND_CLASS . '{background-image:none!important}';
        }
        if ( str_contains($serializedBlocks, CoverPattern::SOURCE_SIZED_CLASS) ) {
            // The source content or stylesheet sizes the hero, not core's 430px floor.
            $parts[] = ':root .wp-block-cover.' . CoverPattern::SOURCE_SIZED_CLASS . '{min-height:0}';
        }
        if ( str_contains($serializedBlocks, CoverPattern::BLOCK_FLOW_CLASS) ) {
            $parts[] = ':root .wp-block-cover.' . CoverPattern::BLOCK_FLOW_CLASS . '{display:block}';
        }
        if ( str_contains($serializedBlocks, CoverPattern::UNDER_GENERATED_CONTENT_CLASS) ) {
            // A source background paints beneath the element's ::before and
            // ::after; core's positioned media follows them in tree order.
            // Stack it below them, inside a context the cover owns.
            $under = ':root .wp-block-cover.' . CoverPattern::UNDER_GENERATED_CONTENT_CLASS;
            $parts[] = $under . '{isolation:isolate}';
            $parts[] = $under . '>.wp-block-cover__image-background,' . $under . '>.wp-block-cover__video-background,' . $under . '>.wp-block-cover__background,' . $under . '>.wp-block-cover__gradient-background{z-index:-1}';
        }
        if ( str_contains($serializedBlocks, CoverPattern::FILL_CLASS) ) {
            $fill = ':root .wp-block-cover.' . CoverPattern::FILL_CLASS . '>.wp-block-cover__inner-container';
            $parts[] = $fill . '{flex:1 1 auto;align-self:stretch;display:flex;flex-direction:column}';
            $parts[] = $fill . '>.wp-block-group{flex-grow:1}';
        }
        if ( str_contains($serializedBlocks, CoverPattern::GAP_CLASS) ) {
            $gap = ':root .wp-block-cover.' . CoverPattern::GAP_CLASS . '>.wp-block-cover__inner-container';
            $parts[] = $gap . '{gap:inherit}';
            $parts[] = $gap . '>.wp-block-group{gap:inherit}';
        }
        if ( preg_match_all('/(?<![\w-])' . preg_quote(CoverPattern::STACK_CLASS_PREFIX, '/') . '(\d+)(?![\w-])/', $serializedBlocks, $stackMatches) ) {
            foreach ( array_unique($stackMatches[1]) as $stackOrder ) {
                $parts[] = ':root .wp-block-cover.' . CoverPattern::STACK_CLASS_PREFIX . $stackOrder . '>.wp-block-cover__inner-container{z-index:' . $stackOrder . '}';
            }
        }
        if ( str_contains($serializedBlocks, 'blocks-engine-source-social-item-spacing') ) {
            $parts[] = '.wp-block-social-links.blocks-engine-source-social-item-spacing{gap:0}';
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::SECONDARY_BLOCK_RENDER_REPAIR, $css),
            $parts
        );
    }

    /**
     * Lets clicks reach an image that lies under the rest of its box: through
     * the box itself, whose own tint (`::after`) can cover the image, and
     * through the layers beside it. Text, buttons and images keep their clicks.
     */
    private static function clickThroughToImage(string $imagePath): string
    {
        $box = ':root .editor-styles-wrapper :is(.block-editor-block-list__layout,.wp-block-group):has(' . $imagePath . ')';
        return self::clickThroughLayer($box);
    }

    /** Lets clicks through a layer's own box and its layout containers, not through what they hold. */
    private static function clickThroughLayer(string $layer): string
    {
        return $layer . ',' . $layer . ' .block-editor-block-list__block.block-editor-block-list__layout:not(.has-background,.' . SourceBlockAttributeProjector::IMAGE_OVERLAY_PANEL_CLASS . '){pointer-events:none}'
            . $layer . ' :is(.block-list-appender,[contenteditable],.wp-block-heading,a,button,input,select,textarea,figure.wp-block-image,img){pointer-events:auto}';
    }
}
