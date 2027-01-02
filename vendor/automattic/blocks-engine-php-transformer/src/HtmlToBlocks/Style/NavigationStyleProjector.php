<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationDiscovery;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgDefinitionClips;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use DOMElement;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

/**
 * Projects author navigation styling onto the emitted navigation blocks.
 *
 * Every dependency it needs from the compilation is declared on
 * {@see NavigationStyleProjectionContext}, so it can be exercised without
 * constructing a transformer.
 */
final class NavigationStyleProjector
{
    /** Marks an item with the background it restates in the open overlay, completed by a hash of it. */
    public const ROW_BACKGROUND_CLASS_PREFIX = 'blocks-engine-navigation-row-background-';

    /** Marks an item its source sizes to its content, in a menu with full rows. */
    public const CONTENT_ROW_CLASS = 'blocks-engine-navigation-content-row';

    /** Parent-link padding marker, completed by a hash of the padding it restates. */
    public const PARENT_LINK_PADDING_CLASS_PREFIX = 'blocks-engine-navigation-parent-link-padding-';

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession $session,
        private readonly NavigationStyleProjectionContext $context,
        private readonly StyleResolver $styleResolver
    ) {
    }

    /** @return list<DOMElement> */
    public function overlayPanelBoxes(DOMElement $navigation): array
    {
        $boxes = array_merge($this->session->navigationProjectionState()->currentPanelBoxes($navigation), $this->collapsedPanelChain($navigation));
        for ($node = $navigation; $node instanceof DOMElement && !in_array(strtolower($node->tagName), array('header', 'body'), true); $node = $node->parentNode) {
            $values = $this->styleResolver->authorViewport->collapsed($node, array('position', 'visibility', 'opacity'));
            if (in_array($values['position'] ?? '', array('fixed', 'absolute'), true) && ('hidden' === ($values['visibility'] ?? '') || '0' === ($values['opacity'] ?? ''))) {
                for ($inner = $navigation; $inner instanceof DOMElement; $inner = $inner->parentNode) {
                    array_unshift($boxes, $inner);
                    if ($inner->isSameNode($node)) break;
                }
                break;
            }
        }
        $result = array();
        // A replaced menu panel often paints its sheet with a filled layer
        // behind the links rather than on a box around them.
        $state = $this->session->navigationProjectionState();
        $panel = $state->foldForRow($navigation)?->plainRowPanel() ?? ( $state->isInsideReplacedMenuPanel($navigation) ? $navigation : null );
        if ( null !== $panel ) {
            foreach ( NavigationDiscovery::menuPanelBoxes($panel) as $drawn ) {
                $boxes[] = $drawn['box'];
                foreach ( $drawn['layers'] as $layer ) {
                    if ( $this->fillsItsBox($layer) ) {
                        array_push($boxes, ...SourceDom::subtreeElements($layer));
                    }
                }
            }
        }
        foreach ($boxes as $box) {
            $result[] = $box;
            foreach ($box->childNodes as $child) {
                if (!$child instanceof DOMElement || $child->childElementCount > 0 || '' !== trim($child->textContent ?? '')) continue;
                if ($this->fillsItsBox($child)) $result[] = $child;
            }
        }
        return $result;
    }

    /** An out-of-flow layer pinned to every edge of its containing box. */
    private function fillsItsBox(DOMElement $layer): bool
    {
        $values = $this->styleResolver->cascade->collapsedViewportDeclarations($layer, array('position', 'inset', 'top', 'right', 'bottom', 'left'));
        if ('absolute' !== ($values['position'] ?? '')) return false;
        if (in_array($values['inset'] ?? '', array('0', '0px'), true)) return true;
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            if (!in_array($values[$side] ?? '', array('0', '0px'), true)) return false;
        }
        return true;
    }

    /**
     * The collapsed out-of-flow parent (if any), navigation itself and the
     * single-wrapper chain beneath it down to its list, outer first.
     * Siblings such as the toggle control or a brand anchor do not break the
     * chain; two candidate wrappers at one level make the panel ambiguous.
     *
     * @return list<DOMElement>
     */
    public function collapsedPanelChain(DOMElement $navigation): array
    {
        $chain = array( $navigation );
        // A collapsed out-of-flow wrapper is discarded when navigation moves
        // into the burger slot. Its gutter and alignment belong to the overlay.
        $parent = $navigation->parentNode;
        if ( $parent instanceof DOMElement ) {
            $values = $this->styleResolver->cascade->collapsedViewportDeclarations($parent, array('position', 'visibility', 'max-height'));
            if ( in_array(CssValueInspector::withoutImportant($values['position'] ?? ''), array('absolute', 'fixed'), true)
                && ('hidden' === CssValueInspector::withoutImportant($values['visibility'] ?? '') || in_array(CssValueInspector::withoutImportant($values['max-height'] ?? ''), array('0', '0px'), true)) ) {
                array_unshift($chain, $parent);
            }
        }
        $node = $navigation;
        for ( $depth = 0; $depth < 4 && ! in_array(strtolower($node->tagName), array( 'ul', 'ol' ), true); ++$depth ) {
            $wrapper = null;
            foreach ( $node->childNodes as $child ) {
                if ( ! $child instanceof DOMElement || ! in_array(strtolower($child->tagName), array( 'div', 'ul', 'ol' ), true) ) {
                    continue;
                }
                if ( null !== $wrapper ) {
                    return $chain;
                }
                $wrapper = $child;
            }
            if ( ! $wrapper instanceof DOMElement ) {
                break;
            }
            $chain[] = $wrapper;
            $node = $wrapper;
        }

        return $chain;
    }

    /**
     * Colour repairs for a "direct" (not promoted to a list) navigation —
     * tagged {@see CascadeLayer::DIRECT_NAVIGATION_REPAIR}.
     *
     * @return list<CascadeRule>
     */
    public function directNavigationSupportCss(string $serializedBlocks): array
    {
        if ( ! str_contains($serializedBlocks, 'blocks-engine-direct-navigation') ) {
            return array();
        }

        $rules = array();

        if ( preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)\s+(\{.*?\})\s*\/?-->/s', $serializedBlocks, $matches) ) {
            foreach ( $matches[1] as $json ) {
                $attrs = json_decode($json, true);
                if ( ! is_array($attrs) ) {
                    continue;
                }

                $color = trim((string) ($attrs['style']['color']['text'] ?? ''));
                if ( '' === $color ) {
                    continue;
                }
                $safeColor = (string) ($this->styleResolver->styleAttributeMapper()->map(array( 'color' => $color ))['style']['color']['text'] ?? '');
                if ( '' === $safeColor ) {
                    continue;
                }

                $classes = SourceDom::tokens((string) ($attrs['className'] ?? ''));
                $conditional = $this->session->generatedSupportStylesheetState()->navigationLinkConditionalColors($classes);
                $expectedMarker = 'blocks-engine-direct-navigation-link-color-' . substr(self::navigationColorHash($safeColor, null, $conditional), 0, 12);
                if ( ! in_array($expectedMarker, $classes, true) ) {
                    continue;
                }

                $selector = '.wp-block-navigation.blocks-engine-direct-navigation '
                    . '.wp-block-navigation-item.' . $expectedMarker
                    . '>.wp-block-navigation-item__content';
                $rules[$selector] = $selector . '{color:' . $safeColor . '}' . self::conditionalColorRules($selector, $conditional);
            }
        }

        $css = implode("\n", array_values($rules));

        return '' === $css ? array() : array( new CascadeRule(CascadeLayer::DIRECT_NAVIGATION_REPAIR, $css) );
    }

    /** @param list<string> $closedStateRepairs */
    public function materializeEditorStaticStateStylesheet(string $projectedAuthorCss, string $serializedBlocks, array $closedStateRepairs): void
    {
        $anchorProjectionCss = $this->editorAnchorProjectionCss($projectedAuthorCss);
        $rules = array_merge(
            $this->session->generatedSupportStylesheetState()->navigationEditorTypographyRules(),
            $this->session->generatedSupportStylesheetState()->navigationEditorItemStyleRules(),
            $this->editorCurrentLabelRules($projectedAuthorCss)
        );
        $engineRules = array();
        // Published, core's menu list repeats the menu's classes, and an item
        // that inherits its flex from the list gets the menu's. The editor's
        // list has no such classes. It grows whatever the menu does: core makes
        // the published list, an only child, grow.
        if ( str_contains($serializedBlocks, 'blocks-engine-list-navigation')
            && preg_match('/[;{\s]flex(?:-(?:grow|shrink|basis))?\s*:\s*inherit\b/i', $this->session->authorStyleAnalysis()->combinedCss()) ) {
            $engineRules[] = ':root .editor-styles-wrapper .wp-block-navigation.blocks-engine-list-navigation:not(.blocks-engine-native-responsive-navigation)>.wp-block-navigation__container{flex-grow:1;flex-shrink:inherit;flex-basis:inherit}';
        }
        $boxlessFigures = $this->session->layoutGeometryState()->boxlessImageFigureCarriersFor($serializedBlocks);
        if ( array() !== $boxlessFigures ) {
            $engineRules[] = ':root .editor-styles-wrapper figure.wp-block-image:is(' . implode(',', array_map(static fn(string $class): string => '.' . $class, $boxlessFigures)) . '):not([hidden]){display:block}';
        }
        // Source runtimes can hide an icon carrier until hover or animation.
        // They do not run in Gutenberg: expose the native image and its direct
        // group carrier there, so the image has a selectable box. Keep this in
        // the editor-only asset, not in the site's shared support stylesheet.
        // Ordinary image documents need no static-state override. In particular,
        // do not allocate an additional compiled-site asset just because an image
        // exists: this repair is for hidden author states, not image layout.
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS)
            && preg_match('/(?:^|[;{])\s*(?:visibility\s*:\s*hidden|display\s*:\s*none)\s*(?:!important\s*)?(?:[;}])/i', $this->session->authorStyleAnalysis()->combinedCss())
        ) {
            $image = 'figure.' . SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS . '.wp-block-image';
            $engineRules[] = ':root .editor-styles-wrapper ' . $image . '{visibility:visible!important}'
                . ':root .editor-styles-wrapper .wp-block-group:has(>' . $image . '){visibility:visible!important}';
            foreach ( self::hiddenImageCarrierBoxRules(
                array( $this->session->authorStyleAnalysis()->combinedCss(), $projectedAuthorCss, $anchorProjectionCss ),
                $image
            ) as $boxRule ) {
                $rules[] = $boxRule;
            }
            foreach ( self::hiddenImageCarrierBoxRules(
                array( $this->session->layoutGeometryState()->cssForSerializedBlocks($serializedBlocks) ),
                $image
            ) as $boxRule ) {
                $engineRules[] = $boxRule;
            }
        }
        // A control the source clips away until it takes focus or hover has a box,
        // but its image paints nothing and the block beneath takes every click.
        if ( str_contains($serializedBlocks, SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS) ) {
            foreach ( self::clippedImageCarrierRules(
                array( $this->session->authorStyleAnalysis()->combinedCss(), $projectedAuthorCss, $anchorProjectionCss ),
                'figure.' . SourceBlockAttributeProjector::SYNTHETIC_IMAGE_FIGURE_CLASS . '.wp-block-image'
            ) as $clipRule ) {
                $rules[] = $clipRule;
            }
        }
        // A boxless RichText root cannot take focus. Hover reaches the carrier
        // through its painted child before the first click and gives the root
        // a box; selection or focus keeps it editable after the pointer leaves.
        // At rest it still matches the frontend's boxless layout. A block-styled
        // bold label can make Chromium lose the insertion point when replacing
        // all text, so keep that format inline during the interaction. Hover
        // cannot reach a carrier through a click-through link; that carrier
        // keeps the block box it takes at rest (EngineSupportCss).
        if ( str_contains($serializedBlocks, AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS) ) {
            $carrier = ':root .editor-styles-wrapper p.' . AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS . '[contenteditable="true"]:not([inert]):not(:has(>a)):is(:hover,.is-selected,:focus)';
            $unstyled = $carrier . ':not([style*=margin],[style*=padding],[style*=border])';
            $rules[] = $unstyled . '{display:inline}'
                . $unstyled . ':has(>:is(b,strong):only-child){display:block}'
                . $carrier . '>:is(b,strong):only-child{display:inline}';
        }
        foreach ( self::focusedEmptyRichTextRepairRules($projectedAuthorCss) as $repairRule ) {
            $rules[] = $repairRule;
        }
        if ( '' !== $anchorProjectionCss ) {
            $rules[] = $anchorProjectionCss;
            // The anchor projection restates author rules on the deterministic
            // wrapper classes, animations included. Settle those copies too, or
            // the editor keeps the source's hidden start keyframe on exactly the
            // elements the projection exists to reach.
            foreach ( ( new RevealAnimationSettler() )->settleRules($anchorProjectionCss, $this->session->authorStyleAnalysis()->combinedCss()) as $settledRule ) {
                $rules[] = $settledRule;
            }
        }
        if ( preg_match('/(?:^|[;{])\s*(?:-webkit-)?animation(?:-[a-z-]+)?\s*:/i', $this->session->authorStyleAnalysis()->combinedCss()) ) {
            // The editor shows a settled document, so every animation is wound
            // past its end. A paused play state and a scroll-driven timeline
            // both have to be overridden for that to hold: without them the
            // negative delay lands on an animation that never advances, and the
            // element stays on whatever keyframe its fill mode paints.
            $rules[] = ':root *,:root *::before,:root *::after{animation-delay:-999999s!important;animation-iteration-count:1!important;animation-fill-mode:both!important;animation-play-state:running!important;animation-timeline:auto!important}';
            // A looping animation has no settled end state. Retaining its last
            // keyframe can translate a marquee's editable children off canvas.
            // Remove motion only for loops carrying image blocks: those children
            // need selectable resting boxes. Do not disable keyframe fill: loops
            // can also own text color or opacity, which must remain settled.
            ( new CssStylesheetTransformer() )->visitStyleRules(
                $this->session->authorStyleAnalysis()->combinedCss() . "\n" . $anchorProjectionCss,
                static function (string $selector, string $body, array $ancestors) use (&$rules): void {
                    $declarations = array_intersect_key(SourceDeclarations::parse($body), array_flip(
                        array( 'animation', 'animation-iteration-count', '-webkit-animation', '-webkit-animation-iteration-count' )
                    ));
                    $looping = false;
                    foreach ( $declarations as $value ) {
                        foreach ( CssValueSplitter::splitTopLevel(strtolower($value), array( ',' )) as $animation ) {
                            if ( in_array('infinite', CssValueSplitter::splitTopLevelWhitespace($animation), true) ) {
                                $looping = true;
                            }
                        }
                    }
                    if ( ! $looping ) {
                        return;
                    }
                    // Also guard the rule in CSS: saved/editor styles may be
                    // present during a front-end preview, where the live loop
                    // must retain its authored fill behavior.
                    $rule = ':root .editor-styles-wrapper :is(' . trim($selector) . '):has(figure.wp-block-image){transform:none!important}';
                    foreach ( array_reverse($ancestors) as $ancestor ) {
                        $rule = $ancestor . '{' . $rule . '}';
                    }
                    $rules[] = $rule;
                }
            );
            // Editable roots do not carry render-time capture attributes.
            // Address only replay owners through their editor identity, and
            // leave their authored resting geometry intact.
            $body = $this->session->authorStyleAnalysis()->sourceBody();
            $xpath = new \DOMXPath($body->ownerDocument);
            foreach ($xpath->query('//*[@' . \Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence::VIEWPORT_ENTRANCE . ']') ?: array() as $owner) {
                $id = $owner->getAttribute('id');
                if ('' === $id) continue;
                $selector = $this->projectAnchorIds('#' . \Automattic\BlocksEngine\PhpTransformer\Css\CssIdent::escape($id), array($id => true));
                $rules[] = ':root ' . $selector . '{animation:none!important;visibility:visible!important}';
            }
        }
        if ( $this->session->runtimeBehaviorState()->emptyRuntimeTargetGenerated() ) {
            $selector = ':root .' . HtmlTransformer::EMPTY_RUNTIME_TARGET_CLASS . '.wp-block-group__placeholder';
            $engineRules[] = $selector . '{flex-basis:auto!important;width:auto!important;min-width:10ch!important}'
                // Room for the label, unless the source gives the box a height.
                // An empty column item has none: its own rule takes its height away.
                . ':where(' . $selector . '){min-height:1.2em}'
                . $selector . '.' . \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\EmptyVisualSpacerLowering::EMPTY_FLEX_ITEM_COLUMN_CLASS . '{min-height:1.2em!important}'
                . $selector . '>*{display:none!important}'
                . $selector . '::before{content:"Dynamic content";display:block;opacity:.45;white-space:nowrap}';
        }
        if ( $this->session->runtimeBehaviorState()->emptyVisualGroupGenerated() ) {
            $selector = ':root .' . HtmlTransformer::EMPTY_VISUAL_GROUP_CLASS . '.wp-block-group__placeholder';
            // A painted source layer holds geometry, not authored children, so
            // core's empty-group variation picker stacks unrelated layout
            // controls at the top of the document. Withhold that picker: only
            // it reserves height, so the group keeps the one its source gives
            // it, and an empty layer takes no room. Leave its overflow
            // to the source: a hidden overflow makes the box a new formatting
            // context, and an empty clearfix group then clears only its own
            // floats, so the blocks after it slide up under a floated column.
            $engineRules[] = $selector . '>*{display:none!important}'
                // Core's large empty-group placeholder has a more specific
                // display declaration than the generic child selector.
                . $selector . '>.components-placeholder.is-large{display:none!important}'
                // WordPress 7.1 inserts an anonymous transport element around
                // empty groups. It must not become the containing block for an
                // authored absolute painted layer, nor the zero-height parent a
                // percentage height resolves against. Inside a layout shell the
                // transport sits under the shell's inner-blocks layer rather
                // than directly under a block element.
                . ':root .editor-styles-wrapper .block-editor-block-list__block>div:not([class]):not([id]):not([style]):has(>.' . HtmlTransformer::EMPTY_VISUAL_GROUP_CLASS . '.wp-block-group__placeholder){display:contents}';
        }
        if ( preg_match('/\bbody\b[^{}]*\{[^}]*(?:overflow\s*:\s*(?:hidden|clip)|height\s*:\s*100(?:d|s|l)?vh)/is', $this->session->authorStyleAnalysis()->combinedCss()) ) {
            $rules[] = ':root body{overflow:auto!important;height:auto!important;min-height:100%!important;width:auto!important}';
        }

        array_push($rules, ...$closedStateRepairs);
        array_push($rules, ...( new OffCanvasDrawers($this->session, $this->styleResolver->authorViewport) )->editorRestRules());

        $this->context->materializeStylesheetAsset($rules, 'editor-static-state', 'after-author', 'editor-static-state', 'editor');
        $this->context->materializeStylesheetAsset($engineRules, 'editor-static-state', 'after-author', 'editor-static-state', 'editor', EngineMarker::ENGINE_OWNED_STYLESHEET_ROLE);
    }

    /**
     * A shared menu's editable label holds the text alone, without the source
     * element inside it that takes the current item's text paint. Give that
     * paint to the labels that stand for such an element, by its classes.
     *
     * @return list<string>
     */
    private function editorCurrentLabelRules(string $projectedAuthorCss): array
    {
        if ( ! str_contains($projectedAuthorCss, '[aria-current="page"]') ) {
            return array();
        }
        $rules = array();
        $state = $this->session->generatedSupportStylesheetState();
        ( new CssStylesheetTransformer() )->visitStyleRules(
            $projectedAuthorCss,
            static function (string $prelude, string $body, array $ancestors) use (&$rules, $state): void {
                if ( ! str_contains($prelude, '[aria-current="page"]') || str_contains($body, '{') ) {
                    return;
                }
                $paint = array_filter(SourceDeclarations::parse($body), static fn (string $property): bool => 1 === preg_match('/^(?:color|font-(?:weight|style)|text-decoration(?:-(?:line|color|style|thickness))?)$/', $property), ARRAY_FILTER_USE_KEY);
                $selectors = array();
                foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                    // The label's descendant, as one compound of classes that ends the selector.
                    if ( 1 !== preg_match('/^(.*\[aria-current="page"\].*\S) \.wp-block-navigation-item__label ((?:\.[\w-]+)+)(?::not\([^()\s]*\))*$/s', trim($selector), $match) ) {
                        continue;
                    }
                    $markers = $state->navigationEditorLabelMarkers(explode('.', substr($match[2], 1)));
                    if ( array() !== $markers ) {
                        $selectors[] = $match[1] . '>.wp-block-navigation-item__label[contenteditable]:not(:has(*)):where(' . implode(',', array_map(static fn (string $marker): string => '.' . $marker . '>*>*', $markers)) . ')';
                    }
                }
                if ( array() === $paint || array() === $selectors ) {
                    return;
                }
                $rule = implode(',', $selectors) . '{' . implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($paint), $paint)) . '}';
                foreach ( array_reverse($ancestors) as $ancestor ) {
                    $rule = $ancestor . '{' . $rule . '}';
                }
                $rules[$rule] = $rule;
            }
        );

        return array_values($rules);
    }

    /**
     * Saved markup is never contenteditable, but a RichText is, and while an
     * author replaces its text its DOM is briefly `:empty` (then
     * `data-empty`). An authored `p:empty{display:none}` then hides the
     * element being edited: typed text never lands, and its block toolbar
     * anchors to a zero box over the canvas, covering the blocks beneath it
     * (issue #5920). Keep the focused editable subject of such a rule shown.
     * This is editor-only: the front end and saved-empty paragraphs keep the
     * authored rule exactly as written.
     *
     * @return list<string>
     */
    private static function focusedEmptyRichTextRepairRules(string $projectedAuthorCss): array
    {
        if ( ! str_contains($projectedAuthorCss, ':empty') ) {
            return array();
        }
        $rules = array();
        ( new CssStylesheetTransformer() )->visitStyleRules(
            $projectedAuthorCss,
            static function (string $prelude, string $body, array $ancestors) use (&$rules): void {
                if ( ! str_contains($prelude, ':empty') ) {
                    return;
                }
                $display = strtolower(trim((string) (SourceDeclarations::parse($body)['display'] ?? '')));
                if ( 'none' !== trim((string) preg_replace('/\s*!\s*important$/', '', $display)) ) {
                    return;
                }
                $selectors = array();
                foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                    $selector = trim($selector);
                    if ( str_contains($selector, '::') || str_contains($selector, '.editor-styles-wrapper') || 1 === preg_match('/:(?:before|after|first-line|first-letter)(?![\w-])/i', $selector) ) {
                        continue;
                    }
                    $offset = null;
                    if ( preg_match_all('/:empty(?![\w-])/', $selector, $matches, PREG_OFFSET_CAPTURE) ) {
                        $offset = (int) end($matches[0])[1];
                    }
                    if ( null === $offset ) {
                        continue;
                    }
                    // The empty compound must be the rule's subject, outside any
                    // functional pseudo-class (`:not(:empty)`, `:has(:empty)`).
                    $before = substr($selector, 0, $offset);
                    $after = (string) preg_replace('/\([^()]*\)/', '', (string) preg_replace('/\([^()]*\)/', '', substr($selector, $offset + 6)));
                    if ( substr_count($before, '(') !== substr_count($before, ')') || 1 === preg_match('/[\s>+~]/', $after) ) {
                        continue;
                    }
                    $selectors[] = $before . ':focus:is(:empty,[data-empty="true"])[contenteditable="true"]' . substr($selector, $offset + 6);
                }
                if ( array() === $selectors ) {
                    return;
                }
                $rule = ':root .editor-styles-wrapper :is(' . implode(',', $selectors) . '){display:revert!important}';
                foreach ( array_reverse($ancestors) as $ancestor ) {
                    $rule = $ancestor . '{' . $rule . '}';
                }
                $rules[$rule] = $rule;
            }
        );

        return array_values($rules);
    }

    /**
     * Give an image's direct group carrier a box in the editor only where an
     * author `display:none` rule removes that carrier.
     *
     * The hiding rule's own selector, under its own conditions, decides which
     * groups are restored: a carrier the source hides until a runtime reveals
     * it is matched, and any other carrier keeps its authored display. A rule
     * under a width condition is a device view, not a runtime state: the image
     * shows at the other widths, so its hidden copy (a phone icon on desktop)
     * stays hidden in the canvas as it does for a visitor.
     *
     * @param list<string> $stylesheets
     * @return list<string>
     */
    private static function hiddenImageCarrierBoxRules(array $stylesheets, string $image): array
    {
        return self::restoredCarrierRules(
            array_filter($stylesheets, static fn (string $stylesheet): bool => 1 === preg_match('/display\s*:\s*none/i', $stylesheet)),
            static fn (array $declarations): bool => 'none' === CssValueInspector::declared($declarations, 'display'),
            '.wp-block-group:has(>' . $image . ')',
            'display:block!important'
        );
    }

    /**
     * Unclip an image in the editor only where an author rule clips it, or a
     * box holding nothing but images, entirely away. A clipped box with other
     * content is a closed panel or drawer and stays closed; the 1px
     * screen-reader box has no room for an image, clipped or not.
     *
     * @param list<string> $stylesheets
     * @return list<string>
     */
    private static function clippedImageCarrierRules(array $stylesheets, string $image): array
    {
        return self::restoredCarrierRules(
            array_filter($stylesheets, static fn (string $stylesheet): bool => 1 === preg_match('/\bclip(?:-path)?\s*:/i', $stylesheet)),
            static fn (array $declarations): bool => CssValueInspector::clipsAwayBox($declarations) && ! CssValueInspector::isVisuallyClippedBox($declarations),
            ':is(' . $image . ',' . $image . ' img,.wp-block-group:has(' . $image . '):not(:has(.block-editor-block-list__block:not(.wp-block-group,.wp-block-image))))',
            'clip:auto!important;clip-path:none!important'
        );
    }

    /**
     * Restate `$restored` in the canvas for each `$carrier` an author rule
     * hides, under that rule's own selectors and conditions.
     *
     * @param array<string> $stylesheets
     * @param callable(array<string, string>): bool $hides
     * @return list<string>
     */
    private static function restoredCarrierRules(array $stylesheets, callable $hides, string $carrier, string $restored): array
    {
        $selectorsByConditions = array();
        foreach ( $stylesheets as $stylesheet ) {
            ( new CssStylesheetTransformer() )->visitStyleRules(
                $stylesheet,
                static function (string $prelude, string $body, array $ancestors) use (&$selectorsByConditions, $hides): void {
                    if ( ! $hides(SourceDeclarations::parse($body)) || array() !== preg_grep('/^\s*@media\b.*\bwidth\b/is', $ancestors) ) {
                        return;
                    }
                    $key = implode('{', $ancestors);
                    foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                        $selector = trim($selector);
                        if ( '' === $selector || str_contains($selector, '::') || 1 === preg_match('/:(?:before|after|first-line|first-letter)(?![\w-])/i', $selector) ) {
                            continue;
                        }
                        $selectorsByConditions[$key]['ancestors'] = $ancestors;
                        $selectorsByConditions[$key]['selectors'][$selector] = true;
                    }
                }
            );
        }

        $rules = array();
        foreach ( $selectorsByConditions as $entry ) {
            $rule = ':root .editor-styles-wrapper ' . $carrier . ':is('
                . implode(',', array_keys($entry['selectors'])) . '){' . $restored . '}';
            foreach ( array_reverse($entry['ancestors']) as $ancestor ) {
                $rule = $ancestor . '{' . $rule . '}';
            }
            $rules[$rule] = $rule;
        }

        return array_values($rules);
    }

    private function editorAnchorProjectionCss(string $projectedAuthorCss = ''): string
    {
        $ids = array_fill_keys(array_filter(
            $this->session->authorStyleAnalysis()->sourceElementIds(),
            fn (string $id): bool => '' !== SourceDom::safeAnchor($id)
        ), true);
        if ( array() === $ids ) {
            return '';
        }

        // The main projection already supplies anchor alternatives for scoped
        // identities. Only restate selectors with an id it does not cover.
        // Keep the projected pass for those remaining ids: its ancestor hooks
        // may have been rewritten to classes that survive in the editor.
        $uncoveredIds = array_diff_key($ids, ScopedAnchorSelectorProjection::identities($this->session->authorStyleAnalysis(), $this->session->authorSelectorProjectionState()->releasedIds()));
        $stylesheets = array($this->session->authorStyleAnalysis()->canvasCss());
        $hasProjectedCss = '' !== trim($projectedAuthorCss);
        if ( $hasProjectedCss ) {
            $stylesheets[] = $projectedAuthorCss;
        }

        $projections = array();
        foreach ( $stylesheets as $index => $stylesheet ) {
            $projection = $this->projectEditorAnchorStylesheet($stylesheet, $ids, 0 === $index ? $uncoveredIds : $ids, 0 === $index && $hasProjectedCss);
            if ( '' !== $projection ) {
                $projections[] = $projection;
            }
        }

        return trim(implode("\n", $projections));
    }

    /**
     * @param array<string, bool> $ids
     * @param array<string, bool> $uncoveredIds
     * @param bool $skipPseudoElements Whether the projected sheet restates `::before`/`::after`
     *        rules instead: only it knows which generated boxes must not render them.
     */
    private function projectEditorAnchorStylesheet(string $stylesheet, array $ids, array $uncoveredIds, bool $skipPseudoElements): string
    {
        $stateMarkers = $this->session->authorSelectorProjectionState()->attributeNegationMarkers();

        // Collect repairs rather than transforming the source sheet: a
        // transform retains non-style rules (fonts, keyframes, imports) and
        // even returns malformed input unchanged. None belongs in this asset.
        $repairs = array();
        // The page drops a definition-only clip carrier for its native shape,
        // so the canvas must not restate a reference to the missing element.
        $clips = SvgDefinitionClips::replacements($this->session->authorStyleAnalysis()->sourceBody(), $this->styleResolver);
        ( new CssStylesheetTransformer() )->visitStyleRules(
            $stylesheet,
            function (string $prelude, string $body, array $conditions) use ($ids, $uncoveredIds, $skipPseudoElements, $stateMarkers, $clips, &$repairs): void {
                $body = SvgDefinitionClips::rewrite($body, $clips);
                $projected = array();
                $transported = array();
                foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                    if ( $skipPseudoElements && 1 === preg_match('/:{1,2}(?:before|after)\s*$/i', $selector) ) {
                        continue;
                    }
                    // Ignore only the exact alternatives emitted by the main
                    // projection, not arbitrary :is() lists containing an id.
                    $uncovered = preg_replace_callback(
                        '/:is\(([^()]*)\)/',
                        static function (array $match) use ($ids): string {
                            $source = explode(',', $match[1], 2)[0];
                            return ScopedAnchorSelectorProjection::selector($source, $ids) === $match[0] ? '' : $match[0];
                        },
                        $selector
                    ) ?? $selector;
                    if ( $this->projectAnchorIds($uncovered, $uncoveredIds) === $uncovered ) {
                        continue;
                    }
                    $marker = $stateMarkers[trim($selector)] ?? '';
                    if ( '' !== $marker ) {
                        $selector = preg_replace(
                            '/:not\(\s*\[\s*data-[a-z0-9_-]+(?:\s*[~|^$*]?=\s*(?:"[^"]*"|\'[^\']*\'|[^\]\s]+))?\s*\]\s*\)/i',
                            ':not(.' . $marker . ')',
                            $selector
                        ) ?? $selector;
                    }
                    $replacement = $this->projectAnchorIds($selector, $ids);
                    if ( $replacement !== $selector ) {
                        $projected[] = $this->guardEditorAnchorRepair($replacement, $selector);
                        $transportSelector = $this->editorTemplatePartTransportSelector($selector, $ids);
                        if ( null !== $transportSelector ) {
                            $transported[] = $transportSelector;
                        }
                    }
                }

                if ( array() === $projected ) {
                    return;
                }

                $rules = array(array('prelude' => implode(',', $projected), 'body' => $body));
                $transportBody = $this->templatePartGridItemDeclarations($body);
                if ( array() !== $transported && '' !== $transportBody ) {
                    $rules[] = array('prelude' => implode(',', array_unique($transported)), 'body' => $transportBody);
                }
                foreach ( $rules as $rule ) {
                    $css = $rule['prelude'] . '{' . $rule['body'] . '}';
                    foreach ( array_reverse($conditions) as $condition ) {
                        $css = $condition . '{' . $css . '}';
                    }
                    $repairs[] = $css;
                }
            }
        );
        return trim(implode("\n", $repairs));
    }

    /** @var array<string, string> Guarded repairs by original and projected selector. */
    private array $guardedAnchorRepairs = array();

    /** Limit late repairs to subjects the original selector no longer reaches. */
    private function guardEditorAnchorRepair(string $projected, string $original): string
    {
        return $this->guardedAnchorRepairs[$original . "\0" . $projected] ??= self::guardedAnchorRepair($projected, $original);
    }

    /**
     * Where the projected selector's rightmost compound ends, read from the
     * original's parse. Projection only replaces ids, so both end in the same
     * state or pseudo-element suffix unless that suffix names an id. Null
     * when only the projected selector's own parse can tell.
     *
     * @param array<string, mixed> $parsed The original, or its pseudo-element host.
     */
    private static function projectedRewriteEnd(string $projected, string $original, array $parsed): ?int
    {
        $end = $parsed['rightmost_rewrite_end'] ?? null;
        if ( ! $parsed['supported'] || null === $end || strlen($projected) > 1024 || substr_count($projected, '(') > 16 ) {
            return null;
        }
        $suffix = substr($original, $end);
        return str_ends_with($projected, $suffix) && ! str_contains($suffix, '#') ? strlen($projected) - strlen($suffix) : null;
    }

    private static function guardedAnchorRepair(string $projected, string $original): string
    {
        $originalHost = CssSelectorMatcher::pseudoElementHost($original);
        $end = null === $originalHost || trim($original) === $original
            ? self::projectedRewriteEnd($projected, $original, $originalHost['parsed'] ?? CssSelectorMatcher::parse($original)) : null;
        if ( null !== $end ) {
            return substr($projected, 0, $end) . ':where(:not(' . ($originalHost['selector'] ?? $original) . '))' . substr($projected, $end);
        }
        // Nothing reads a projected repair's parse again: keep it from
        // displacing the authored selectors every later pass reads.
        $projectedHost = CssSelectorMatcher::pseudoElementHost($projected, false);
        $subject = $originalHost['selector'] ?? $original;
        $parsed = $projectedHost['parsed'] ?? CssSelectorMatcher::parse($projected, false);
        $end = $parsed['rightmost_rewrite_end'] ?? null;
        if ( ! $parsed['supported'] || null === $end || ! CssSelectorMatcher::parse($subject)['supported'] ) {
            // Unsupported selectors must retain their existing repair rather
            // than losing styling merely because a guard cannot be placed.
            return $projected;
        }

        // Keep the guard on the rightmost compound, before any state or
        // pseudo-element suffix. :where() leaves author specificity intact.
        return substr($projected, 0, $end) . ':where(:not(' . $subject . '))' . substr($projected, $end);
    }

    /**
     * Restate an authored id target on the deterministic anchor class.
     *
     * The editor replaces a block wrapper's id with its own client id, so a
     * rule that addresses a component by id matches nothing there. A mesh
     * grid can address every child placement with `[id="…"]` instead of `#…`.
     * Projecting only the `#` form leaves the container a grid while its
     * children lose `grid-area` and stack in source order.
     *
     * A `#…` target also carries id specificity, and a bare class does not, so
     * the restated rule loses to any author rule with more classes than it —
     * `#bganim{background:…}` (1,0,0) against Bulma's `.hero.is-info.is-bold`
     * (0,3,0), which leaves the editor canvas painted with the wrong gradient.
     * Wrap the anchor in `:where()` and restore the id with the shared id
     * specificity shim, so the projected compound weighs exactly what the
     * authored one did. The `[id="…"]` spelling already weighs one attribute,
     * the same as the class it becomes, so it is projected unshimmed.
     *
     * @param array<string, bool> $ids
     */
    private function projectAnchorIds(string $fragment, array $ids, bool $keepSourceClass = false): string
    {
        $idSpecificity = ':not(#' . $this->session->authorStyleAnalysis()->idSpecificityShim() . ')';
        $anchor = static function (string $id, string $specificity = '') use ($ids, $keepSourceClass): ?string {
            if ( ! isset($ids[$id]) ) {
                return null;
            }
            $projected = '' === $specificity
                ? '.' . EngineMarker::editorAnchorClass($id)
                : ':where(.' . EngineMarker::editorAnchorClass($id) . ')' . $specificity;
            return $keepSourceClass ? ':is(' . $projected . ',.' . $id . ')' : $projected;
        };

        $fragment = preg_replace_callback(
            '/(^|[\s>+~,(])#([A-Za-z][A-Za-z0-9_-]*)/',
            static function (array $match) use ($anchor, $idSpecificity): string {
                $projected = $anchor($match[2], $idSpecificity);
                return null === $projected ? $match[0] : $match[1] . $projected;
            },
            $fragment
        ) ?? $fragment;

        return preg_replace_callback(
            '/\[\s*id\s*=\s*(?:"([A-Za-z][A-Za-z0-9_-]*)"|\'([A-Za-z][A-Za-z0-9_-]*)\'|([A-Za-z][A-Za-z0-9_-]*))\s*\]/i',
            static function (array $match) use ($anchor): string {
                $id = '' !== ($match[1] ?? '') ? $match[1] : ('' !== ($match[2] ?? '') ? $match[2] : ($match[3] ?? ''));
                $projected = '' === $id ? null : $anchor($id);
                return null === $projected ? $match[0] : $projected;
            },
            $fragment
        ) ?? $fragment;
    }

    /** @param array<string, bool> $ids */
    private function editorTemplatePartTransportSelector(string $selector, array $ids): ?string
    {
        $parsed = CssSelectorMatcher::parse($selector);
        $rightmost = $parsed['rightmost_compound_span'] ?? null;
        $compound = $parsed['compounds'][count($parsed['compounds']) - 1] ?? null;
        if ( ! ($parsed['supported'] ?? false) || ! is_array($rightmost) || ! is_array($compound) ) {
            return null;
        }
        // Look the subject's ids up rather than intersecting every page id
        // per selector (#6752).
        $named = false;
        foreach ( $compound['ids'] ?? array() as $id ) {
            if ( isset($ids[ (string) $id ]) ) {
                $named = true;
                break;
            }
        }
        if ( ! $named ) {
            return null;
        }

        $projectIds = fn (string $fragment): string => $this->projectAnchorIds($fragment, $ids);
        $projectTargetIds = fn (string $fragment): string => $this->projectAnchorIds($fragment, $ids, true);

        $start = (int) $rightmost['start'];
        $end = (int) $rightmost['end'];
        $prefix = $projectIds(substr($selector, 0, $start));
        $target = $projectTargetIds(substr($selector, $start, $end - $start));
        $suffix = substr($selector, $end);
        return $prefix . ':where(.wp-block-template-part):has(> ' . $target . ')' . $suffix;
    }

    private function templatePartGridItemDeclarations(string $body): string
    {
        $declarations = SourceDeclarations::parse($body);
        $placement = array_filter(
            $declarations,
            static fn (string $name): bool => 'order' === $name
                || 'grid-area' === $name
                || str_starts_with($name, 'grid-row')
                || str_starts_with($name, 'grid-column'),
            ARRAY_FILTER_USE_KEY
        );
        return $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($placement);
    }

    /**
     * Re-assert an authored inline-axis `auto` margin on the navigation block
     * host, after author CSS.
     *
     * A menu authored as `.navlinks{margin:0 0 0 auto}` inside `nav{display:flex}`
     * sits at the far end of its landmark. The class survives onto the promoted
     * navigation, but core's own navigation stylesheet owns the inner list —
     * `.wp-block-navigation ul{margin-left:0}`, specificity 0,1,1 — and outranks
     * the authored 0,1,0 class, so the menu snaps back to the start of the
     * landmark and the authored end-alignment is lost.
     *
     * The block host is the flex item that actually moves, so the margin is
     * restated there. The selector is self-limiting: it matches only an element
     * that is both a promoted list navigation and carries the authored class.
     *
     * Specificity 0,2,0 beats core's 0,1,1 reset while yielding to projected
     * ancestor-qualified author rules (0,3,0). Keep the list marker in :where()
     * and never make the repair important. Preserve the source
     * condition stack so a viewport-only auto never becomes a global margin.
     * Only `auto` is carried, together with its opposite inline side.
     *
     * Part of the list-navigation repair set — tagged {@see CascadeLayer::LIST_NAVIGATION_REPAIR}.
     *
     * @return list<CascadeRule>
     */
    public function listNavigationInlineMarginRules(string $serializedBlocks): array
    {
        if ( ! str_contains($serializedBlocks, 'blocks-engine-list-navigation') ) {
            return array();
        }

        $navigationClasses = $this->listNavigationHostClasses($serializedBlocks);
        if ( array() === $navigationClasses ) {
            return array();
        }

        $rules = array();
        foreach ( $this->navigationAuthorStyleRules() as $rule ) {
            $selector = trim((string) ($rule['selector'] ?? ''));
            if ( 1 !== preg_match('/^\.([A-Za-z_][A-Za-z0-9_-]*)$/', $selector, $match) ) {
                continue;
            }

            $class = $match[1];
            // The class has to sit on a promoted navigation host, not merely
            // appear somewhere in the document. A page wrapper's `.wrap{margin:0
            // auto}` is not a statement about a menu, and emitting a rule for it
            // would be dead CSS on every page that has one.
            if ( ! isset($navigationClasses[$class]) ) {
                continue;
            }

            $margins = $this->inlineAxisAutoMargins(ArrayField::array($rule, 'declarations'));
            if ( array() === $margins ) {
                continue;
            }

            $declarations = array();
            foreach ( $margins as $side => $value ) {
                $declarations[] = 'margin-' . $side . ':' . $value;
            }

            $selectorText = '.wp-block-navigation:where(.blocks-engine-list-navigation).' . $class;
            $css = $selectorText . '{' . implode(';', $declarations) . '}';
            foreach ( array_reverse($rule['conditions']) as $condition ) {
                $css = $condition . '{' . $css . '}';
            }
            $rules[] = $css;
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::LIST_NAVIGATION_REPAIR, $css),
            array_values($rules)
        );
    }

    /**
     * Part of the list-navigation repair set — tagged {@see CascadeLayer::LIST_NAVIGATION_REPAIR}.
     *
     * @return list<CascadeRule>
     */
    public function listNavigationPaddingRules(string $serializedBlocks): array
    {
        if ( ! preg_match_all('/<!--\s*wp:navigation\s*(\{.*?\})\s*-->/s', $serializedBlocks, $matches, PREG_SET_ORDER) ) {
            return array();
        }

        $paddingSets = array();
        foreach ( $matches as $match ) {
            $attrs = json_decode($match[1], true);
            if ( ! is_array($attrs) ) {
                continue;
            }

            $classes = SourceDom::tokens((string) ($attrs['className'] ?? ''));
            if ( ! in_array('blocks-engine-list-navigation', $classes, true) ) {
                continue;
            }

            $padding = is_array($attrs['style']['spacing']['padding'] ?? null)
                ? $attrs['style']['spacing']['padding']
                : array();
            if ( array() === $padding ) {
                foreach ( $classes as $class ) {
                    $fallbackPadding = $this->session->generatedSupportStylesheetState()->listNavigationPadding($class);
                    if ( array() !== $fallbackPadding ) {
                        $padding = $fallbackPadding;
                        break;
                    }
                }
            }
            $declarations = array();
            foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
                $property = 'padding-' . $side;
                $value = trim((string) ($padding[$side] ?? ''));
                $safe = $this->styleResolver->stylesheetRuleAnalyzer()->safeVisualDeclarations(SourceDeclarations::parse($property . ':' . $value));
                if ( '' !== $value
                    && ($safe[$property] ?? null) === $value
                    && ! $this->navigationDeclarationIsImportant($value)
                ) {
                    $declarations[] = $property . ':' . $value;
                }
            }
            if ( array() === $declarations ) {
                $paddingSets['__no_list_navigation_padding__'] = true;
                continue;
            }
            $paddingSets[implode(';', $declarations)] = true;
        }

        // One transform can contain multiple promoted menus. A shared selector
        // is exact only when their source-list padding agrees; otherwise fail
        // closed instead of letting source order assign one menu's box to all.
        if ( 1 !== count($paddingSets) || isset($paddingSets['__no_list_navigation_padding__']) ) {
            return array();
        }

        $selector = 'nav.wp-block-group>.wp-block-navigation.blocks-engine-list-navigation';

        return array( new CascadeRule(CascadeLayer::LIST_NAVIGATION_REPAIR, $selector . '{' . array_key_first($paddingSets) . '}') );
    }

    /**
     * Re-point an authored ANCHOR-scoped menu-item rule at the element core
     * actually renders.
     *
     * A design styles a menu CTA through its anchor — sunny-ember writes
     * `.navlinks a.nav-cta{background;color;padding}`. core/navigation-link puts
     * the authored class on the `<li>` and hard-codes the anchor's own class in
     * `render_block_core_navigation_link()`, so the source anchor class lands on
     * the navigation item rather than the rendered anchor. The authored selector
     * therefore matches nothing and the pill renders as plain text.
     *
     * The rule is rewritten onto `.wp-block-navigation-item.<class> >
     * .wp-block-navigation-item__content`, which is the anchor the class-bearing
     * item owns. Emitted after the author stylesheet and carrying five class
     * tokens, so it outranks both core's item styles and the authored rule it
     * stands in for.
     *
     * Source ownership, rather than selector spelling, triggers the mapping. A
     * bare `.nav-cta` is mapped when that class sat on the authored anchor just
     * like `.navlinks a.nav-cta`; a class authored on the source `<li>` remains
     * item-owned. Scope stays narrow: the class must ride a real navigation-link
     * in this document, and any ancestor part of the authored selector must name
     * a promoted navigation host — otherwise `.footer a.nav-cta` would be hoisted
     * into a menu it was never about.
     *
     * A mapped declaration is emitted only when its source rule actually wins
     * that exact property on every source anchor the mapped selector will reach.
     * This prevents the stronger compatibility selector from promoting a losing
     * authored declaration over the rule that beat it in the design.
     *
     * Part of the list-navigation repair set — tagged {@see CascadeLayer::LIST_NAVIGATION_REPAIR}.
     *
     * @param array<int, array<string, mixed>> $sourceProvenance
     * @return list<CascadeRule>
     */
    public function listNavigationItemAnchorRules(string $serializedBlocks, array $sourceProvenance): array
    {
        if ( ! str_contains($serializedBlocks, 'blocks-engine-list-navigation') ) {
            return array();
        }

        $anchorAliases = $this->listNavigationAnchorAliases($serializedBlocks);
        $itemClasses = $this->listNavigationItemClasses($serializedBlocks) + array_fill_keys(array_keys($anchorAliases), true);
        if ( array() === $itemClasses ) {
            return array();
        }

        $anchorClasses = $this->listNavigationAnchorClasses($sourceProvenance);
        if ( array() === $anchorClasses ) {
            return array();
        }

        $hostClasses = $this->listNavigationHostClasses($serializedBlocks);
        $authoredRules = $this->navigationAuthorStyleRules();
        if ( array() === $authoredRules ) {
            return array();
        }

        $rules = array();
        $emitted = array();
        foreach ( $authoredRules as $rule ) {
            // Existing navigation compatibility CSS covers resting paint only;
            // pseudo-state mapping remains a deliberate, tested omission. Keep
            // pseudo context in the collector so it cannot compete with base.
            if ( '' !== ($rule['pseudo'] ?? '') ) {
                continue;
            }
            $selector = trim((string) ($rule['selector'] ?? ''));
            $ancestor = '';
            $class = '';
            $pseudo = '';
            $bareAnchorClassRule = false;
            $scopedAnchorClassRule = false;
            if ( 1 === preg_match('/^(.*?)(?:^|\s)a\.([A-Za-z_][A-Za-z0-9_-]*)((?::[a-z-]+)*)$/', $selector, $match) ) {
                $ancestor = trim($match[1]);
                $class = $match[2];
                $pseudo = $match[3];
            } elseif ( 1 === preg_match('/^\.([A-Za-z_][A-Za-z0-9_-]*)((?::[a-z-]+)*)$/', $selector, $match) ) {
                $class = $match[1];
                $pseudo = $match[2];
                $bareAnchorClassRule = true;
            } elseif ( 1 === preg_match('/^(.*?)\s+\.([A-Za-z_][A-Za-z0-9_-]*)((?::[a-z-]+)*)$/', $selector, $match) ) {
                $ancestor = trim($match[1]);
                $class = $match[2];
                $pseudo = $match[3];
                $bareAnchorClassRule = true;
                $scopedAnchorClassRule = true;
            } else {
                continue;
            }

            if ( ! isset($itemClasses[$class], $anchorClasses[$class]) ) {
                continue;
            }

            // `li.item .link`: the rule reaches the anchor through its own
            // source list item. Core renders that item as the navigation-link
            // `<li>` carrying both the item's and the anchor's classes, so the
            // item compound folds into the item selector instead of staying an
            // ancestor that no longer exists above it.
            $itemCompound = '';
            if ( $scopedAnchorClassRule
                && 1 === preg_match('/^(?:(.*?)\s+)?(?:li)?((?:\.[A-Za-z_][A-Za-z0-9_-]*)+)$/i', $ancestor, $itemMatch)
                && ! $this->namesNavigationHost($itemMatch[2], $hostClasses)
                && $this->namesOnlyNavigationItemClasses($itemMatch[2], $itemClasses)
            ) {
                $ancestor = trim($itemMatch[1]);
                $itemCompound = $itemMatch[2];
                $scopedAnchorClassRule = '' !== $ancestor;
            }

            if ( '' !== $ancestor && ! $this->namesNavigationHost($ancestor, $hostClasses) ) {
                continue;
            }
            if ( $scopedAnchorClassRule && (
                1 !== preg_match('/(?:^|[\s>+~])([^\s>+~]+)$/', $ancestor, $ancestorMatch)
                || ! $this->namesNavigationHost($ancestorMatch[1], $hostClasses)
            ) ) {
                // Core replaces the list structure below the promoted host.
                // Do not retain an intermediary source li/ul as an ancestor.
                continue;
            }

            $sourceAnchors = $this->navigationSourceAnchorsForClass($class, $sourceProvenance);
            if ( $scopedAnchorClassRule || '' !== $itemCompound ) {
                // The projected selector retains this ancestor context, so
                // same-class links in another menu cannot affect its winners.
                $sourceAnchors = array_values(array_filter(
                    $sourceAnchors,
                    fn (DOMElement $anchor): bool => $this->session->sourceStyleResolutionState()->matches($anchor, $selector)
                ));
            }
            if ( array() === $sourceAnchors ) {
                continue;
            }
            if ( '' !== $itemCompound && ! $this->eachAnchorItemMatches($sourceAnchors, 'li' . $itemCompound) ) {
                // The source rule reached some anchor through an outer list
                // item; core's item-own selector cannot express that reach.
                continue;
            }

            $declarations = array();
            $itemNeutralizers = array();
            foreach ( ArrayField::array($rule, 'declarations') as $property => $value ) {
                $property = trim((string) $property);
                $value = trim((string) $value);
                if ( '' === $property || '' === $value ) {
                    continue;
                }

                if ( 'border' === $property ) {
                    foreach ( $this->navigationBorderWinnerDeclarations($rule, $value, $authoredRules, $sourceAnchors) as $borderDeclaration ) {
                        $declarations[] = $borderDeclaration;
                    }
                } elseif ( $this->navigationRuleWinsPropertyOnAnchors($rule, $property, $authoredRules, $sourceAnchors) ) {
                    $declarations[] = $property . ':' . $value;
                }

                if ( $bareAnchorClassRule && ! isset($anchorAliases[$class]) ) {
                    // core/navigation-link moves the authored anchor class onto
                    // its li. The bare rule then paints a second box that did not
                    // exist in the source, even for declarations also projected
                    // onto the rendered anchor. Restore the source li's exact
                    // winner, or its lower-origin value when no author rule owned
                    // that property. Ambiguous shorthand/longhand overlap fails
                    // closed instead of inventing a reset.
                    $resetValue = $this->navigationSourceListItemResetValue($class, $property, $sourceAnchors);
                    if ( null !== $resetValue ) {
                        $itemNeutralizers[] = $property . ':' . $resetValue;
                    }
                }
            }
            if ( array() === $declarations && array() === $itemNeutralizers ) {
                continue;
            }

            $emissionKey = implode("\0", array(
                (string) ($rule['id'] ?? ''),
                $class,
                (string) ($rule['pseudo'] ?? ''),
                (string) json_encode($rule['conditions'] ?? array()),
            ));
            if ( isset($emitted[$emissionKey]) ) {
                continue;
            }
            $emitted[$emissionKey] = true;

            $conditions = ArrayField::array($rule, 'conditions');
            if ( isset($anchorAliases[$class]) ) {
                // Native subjects already retain the complete authored cascade.
                // Replay only the editor paint/transition contested by Core's
                // unlayered styles, using the same source winner evidence.
                $editorDeclarations = array_filter($declarations, static fn (string $declaration): bool =>
                    1 === preg_match('/^(?:color:|transition(?:-|:))/', $declaration)
                );
                if ( array() !== $editorDeclarations && $this->navigationConditionsAreProjectable($conditions)
                    && ! $this->navigationRuleHasConditionalPropertyCompetitorOnAnchors($rule, 'color', $authoredRules, $sourceAnchors)
                ) {
                    $editorSelector = '.wp-block-navigation:not(.blocks-engine-list-navigation) '
                        . $anchorAliases[$class] . $pseudo;
                    $editorRule = $editorSelector . '{' . implode(';', $editorDeclarations) . '}';
                    foreach ( array_reverse(array_values(array_filter($conditions,
                        static fn (string $condition): bool => 1 !== preg_match('/^@layer\b/i', trim($condition))
                    ))) as $condition ) {
                        $editorRule = $condition . '{' . $editorRule . '}';
                    }
                    $rules[] = $editorRule;

                    // Core's unlayered `color:inherit` beats the layered
                    // author rule on the frontend too (a Tailwind `@layer
                    // utilities` colour). Restate only the anchor colour
                    // unlayered at (0,4,0): above core's (0,3,0), below the
                    // authored state rules that carry a pseudo-class.
                    $colorDeclarations = array_filter($editorDeclarations, static fn (string $declaration): bool =>
                        str_starts_with($declaration, 'color:')
                    );
                    if ( array() !== $colorDeclarations && '' === $pseudo ) {
                        $frontendRule = '.wp-block-navigation.blocks-engine-list-navigation '
                            . $anchorAliases[$class] . '{' . implode(';', $colorDeclarations) . '}';
                        foreach ( array_reverse(array_values(array_filter($conditions,
                            static fn (string $condition): bool => 1 !== preg_match('/^@layer\b/i', trim($condition))
                        ))) as $condition ) {
                            $frontendRule = $condition . '{' . $frontendRule . '}';
                        }
                        $rules[] = $frontendRule;
                    }
                }
                continue;
            }
            // Keep a descendant class rule's authored context in both targets.
            // Its class moves from the source anchor onto core's item wrapper,
            // so both the anchor projection and item reset need that context.
            $itemSelector = $scopedAnchorClassRule
                ? $ancestor . ' .wp-block-navigation-item' . $itemCompound . '.' . $class
                : '.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation-item' . $itemCompound . '.' . $class;
            if ( array() !== $declarations ) {
                $selectorText = $itemSelector . '>.wp-block-navigation-item__content' . $pseudo;
                $mappedRule = $selectorText . '{' . implode(';', $declarations) . '}';
                foreach ( array_reverse($conditions) as $condition ) {
                    $mappedRule = $condition . '{' . $mappedRule . '}';
                }
                $rules[] = $mappedRule;
                if ( '' === $pseudo && $this->laysOutChildren($declarations) ) {
                    // The source anchor's children (a text span and a badge)
                    // were its flex or grid items. Core wraps them in one label
                    // span, which would become the only item and drop the gap.
                    $labelRule = $itemSelector . '>.wp-block-navigation-item__content>.wp-block-navigation-item__label{display:contents}';
                    foreach ( array_reverse($conditions) as $condition ) {
                        $labelRule = $condition . '{' . $labelRule . '}';
                    }
                    $rules[] = $labelRule;
                }

                // The site editor renders a referenced wp_navigation entity
                // without the frontend list-navigation root marker.
                if ( ! $scopedAnchorClassRule && str_contains($class, ':') ) {
                    $editorItemSelector = '.wp-block-navigation:not(.blocks-engine-list-navigation) .wp-block-navigation-item'
                        . $itemCompound . '.' . CssIdent::escape($class);
                    $editorSelector = $editorItemSelector . '>.wp-block-navigation-item__content' . $pseudo;
                    $editorRule = $editorSelector . '{' . implode(';', $declarations) . '}';
                    foreach ( array_reverse(array_values(array_filter(
                        $conditions,
                        static fn (string $condition): bool => 1 !== preg_match('/^@layer\b/i', trim($condition))
                    ))) as $condition ) {
                        $editorRule = $condition . '{' . $editorRule . '}';
                    }
                    $rules[] = $editorRule;
                }
                $carriesTransition = array_filter(
                    $declarations,
                    static fn (string $declaration): bool => 1 === preg_match('/^transition(?:-|\s*:)/i', $declaration)
                );
                if ( ! $scopedAnchorClassRule && array() !== $carriesTransition ) {
                    $editorSelector = '.wp-block-navigation:not(.blocks-engine-list-navigation) .wp-block-navigation-item'
                        . $itemCompound . '.' . CssIdent::escape($class) . '>.wp-block-navigation-item__content' . $pseudo;
                    $editorRule = $editorSelector . '{' . implode(';', $declarations) . '}';
                    foreach ( array_reverse($conditions) as $condition ) {
                        $editorRule = $condition . '{' . $editorRule . '}';
                    }
                    $rules[] = $editorRule;
                }
            }

            if ( array() !== $itemNeutralizers ) {
                $itemRule = $itemSelector . '{' . implode(';', array_values(array_unique($itemNeutralizers))) . '}';
                foreach ( array_reverse($conditions) as $condition ) {
                    $itemRule = $condition . '{' . $itemRule . '}';
                }
                $rules[] = $itemRule;
            }
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::LIST_NAVIGATION_REPAIR, $css),
            $rules
        );
    }

    /** @param list<string> $declarations */
    private function laysOutChildren(array $declarations): bool
    {
        foreach ( $declarations as $declaration ) {
            if ( 1 === preg_match('/^display\s*:\s*(?:inline-)?(?:flex|grid)\s*(?:!important)?\s*$/i', trim($declaration)) ) return true;
        }
        return false;
    }

    /**
     * Re-point authored interaction colours at rendered navigation anchors.
     *
     * Resting declarations are handled by listNavigationItemAnchorRules(),
     * which proves each source-cascade winner before increasing specificity.
     * State rules apply the same winner proof before mapping design-time current
     * classes onto WordPress runtime current state, including direct-anchor
     * navigation. Compatibility output stays colour-only. Conditional state
     * rules fail closed: their active cascade also includes unconditional rules,
     * so comparing an isolated condition stack cannot prove a global winner.
     *
     * Tagged {@see CascadeLayer::NAVIGATION_STATE_REPAIR}.
     *
     * @param array<int, array<string, mixed>> $sourceProvenance
     * @return list<CascadeRule>
     */
    public function navigationItemStateAnchorRules(string $serializedBlocks, array $sourceProvenance): array
    {
        $hasListNavigation = str_contains($serializedBlocks, 'blocks-engine-list-navigation');
        if ( ! str_contains($serializedBlocks, '<!-- wp:navigation ') ) {
            return array();
        }

        $anchorAliases = $this->listNavigationAnchorAliases($serializedBlocks);
        $itemClasses = $this->listNavigationItemClasses($serializedBlocks) + array_fill_keys(array_keys($anchorAliases), true);
        $listHostClasses = $this->listNavigationHostClasses($serializedBlocks);
        $allHostClasses = $this->listNavigationHostClasses($serializedBlocks, false);
        $authoredRules = $this->navigationAuthorStyleRules();
        $rules = array();
        foreach ( $authoredRules as $rule ) {
            $conditions = ArrayField::array($rule, 'conditions');
            if ( array() !== $conditions && ! $this->navigationConditionsAreProjectable($conditions) ) {
                continue;
            }
            $selector = trim((string) ($rule['selector'] ?? ''));
            $match = array();
            if ( 1 === preg_match('/^(.*?)(?:^|\s)a\.([A-Za-z_][A-Za-z0-9_-]*)((?::[a-z-]+)*)$/', $selector, $anchorMatch) ) {
                $match = array( $anchorMatch[1], $anchorMatch[2], $anchorMatch[3], 'anchor' );
            } elseif ( 1 === preg_match('/^(.*?)(?:^|\s)\.([A-Za-z_][A-Za-z0-9_-]*)\s*>\s*a((?::[a-z-]+)*)$/', $selector, $itemMatch) ) {
                $match = array( $itemMatch[1], $itemMatch[2], $itemMatch[3], 'item' );
            } else {
                foreach ( array_keys($itemClasses) as $itemClass ) {
                    if ( 1 === preg_match('/^' . CssIdent::classSelectorRegex($itemClass) . '((?::[a-z-]+)+)$/i', $selector, $stateMatch) ) {
                        $match = array( '', $itemClass, $stateMatch[1], 'anchor' );
                        break;
                    }
                }
            }
            if ( array() === $match ) {
                continue;
            }

            $ancestor = trim($match[0]);
            $class = $match[1];
            $pseudo = strtolower($match[2]);
            $classOwner = $match[3];
            if ( ! in_array($pseudo, array( ':hover', ':focus', ':focus-visible', ':active' ), true) ) {
                continue;
            }
            $isCurrentClass = MenuVocabulary::containsCurrentStateToken($class);
            if ( ! $isCurrentClass && (! $hasListNavigation || ! isset($itemClasses[$class])) ) {
                continue;
            }

            $hostClasses = $isCurrentClass ? $allHostClasses : $listHostClasses;
            if ( '' !== $ancestor && ! $this->namesNavigationHost($ancestor, $hostClasses) ) {
                continue;
            }

            $sourceAnchors = 'anchor' === $classOwner
                ? $this->navigationSourceAnchorsForClass($class, $sourceProvenance)
                : $this->navigationSourceAnchorsForItemClass($class, $sourceProvenance);
            if ( array() === $sourceAnchors
                || ! $this->navigationRuleWinsPropertyOnAnchors($rule, 'color', $authoredRules, $sourceAnchors)
                || $this->navigationRuleHasConditionalPropertyCompetitorOnAnchors($rule, 'color', $authoredRules, $sourceAnchors)
            ) {
                continue;
            }

            $source = ArrayField::array($rule, 'declarations');
            $source = isset($source['color']) ? array( 'color' => $source['color'] ) : array();
            if ( array() === $source ) {
                continue;
            }

            $declarations = array();
            foreach ( $source as $property => $value ) {
                $property = trim((string) $property);
                $value = trim((string) $value);
                if ( '' === $property || '' === $value ) {
                    continue;
                }
                $declarations[] = $property . ':' . $value;
            }
            if ( array() === $declarations ) {
                continue;
            }

            if ( $isCurrentClass ) {
                $hostSelector = '.wp-block-navigation';
                if ( preg_match_all('/\.([A-Za-z_][A-Za-z0-9_-]*)/', $ancestor, $hostMatches) ) {
                    foreach ( $hostMatches[1] as $hostClass ) {
                        if ( isset($hostClasses[$hostClass]) ) {
                            $hostSelector .= '.' . $hostClass;
                        }
                    }
                }
                $selectorText = $hostSelector
                    . ' .wp-block-navigation-item.current-menu-item>.wp-block-navigation-item__content' . $pseudo
                    . ',' . $hostSelector
                    . ' .wp-block-navigation-item__content[aria-current]' . $pseudo;
            } else {
                $itemSelector = '.wp-block-navigation-item.' . CssIdent::escape($class) . '>.wp-block-navigation-item__content' . $pseudo;
                if ( 'anchor' === $classOwner && isset($anchorAliases[$class]) ) {
                    $itemSelector = $anchorAliases[$class] . $pseudo;
                }
                $selectorText = '.wp-block-navigation.blocks-engine-list-navigation ' . $itemSelector;
            }
            $project = function (string $selector) use ($conditions, $declarations): string {
                $projectedRule = $selector . '{' . implode(';', $declarations) . '}';
                foreach ( array_reverse(array_values(array_filter(
                    $conditions,
                    static fn (string $condition): bool => 1 !== preg_match('/^@layer\b/i', trim($condition))
                ))) as $condition ) {
                    $projectedRule = $condition . '{' . $projectedRule . '}';
                }
                return $projectedRule;
            };
            // listNavigationItemAnchorRules() restates the resting anchor
            // colour unlayered, so the layered source state rule can no longer
            // outrank it; restate the state rule unlayered too.
            $rules[$selectorText] = $project($selectorText);
            if ( ! $isCurrentClass && (str_contains($class, ':') || isset($anchorAliases[$class])) ) {
                // A referenced menu in the site editor has the core navigation
                // root but not the importer's frontend-only list marker.
                $editorSelector = '.wp-block-navigation:not(.blocks-engine-list-navigation) '
                    . $itemSelector;
                $rules[$editorSelector] = $project($editorSelector);
            }
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::NAVIGATION_STATE_REPAIR, $css),
            array_values($rules)
        );
    }

    /**
     * Ordered authored rules used by navigation compatibility CSS.
     *
     * The canonical author analysis retains rule identity, condition stack,
     * pseudo suffix, and source order. Navigation adds only its compatibility
     * declaration filter and specificity projection.
     *
     * @return array<int, array<string, mixed>>
     */
    private function navigationAuthorStyleRules(): array
    {
        $rules = array();
        $order = 0;
        foreach ( $this->session->authorStyleAnalysis()->styleRules() as $authorRule ) {
            $declarations = $this->styleResolver->stylesheetRuleAnalyzer()->safeVisualDeclarations(
                ArrayField::array($authorRule, 'declarations')
            );
            if ( array() === $declarations ) {
                continue;
            }
            $ruleId = $order++;
            foreach ( ArrayField::array($authorRule, 'selectors') as $authorSelector ) {
                $selector = trim((string) ($authorSelector['selector'] ?? ''));
                $parsed = ArrayField::array($authorSelector, 'parsed');
                if ( '' === $selector || ! ($parsed['supported'] ?? false) ) {
                    continue;
                }
                $pseudo = '';
                $pseudoSpan = $parsed['pseudo_state_suffix_span'] ?? null;
                if ( is_array($pseudoSpan) ) {
                    $pseudo = strtolower(substr($selector, $pseudoSpan['start'], $pseudoSpan['end'] - $pseudoSpan['start']));
                }
                $rules[] = array(
                    'id' => $ruleId,
                    'selector' => $selector,
                    'parsed' => $parsed,
                    'declarations' => $declarations,
                    'conditions' => ArrayField::array($authorRule, 'conditions'),
                    'pseudo' => $pseudo,
                    'specificity' => $this->navigationSelectorSpecificity($parsed, $pseudo),
                    'order' => $ruleId,
                );
            }
        }
        return $rules;
    }

    /**
     * @param array<string, mixed> $parsed
     * @return array{int, int, int}
     */
    private function navigationSelectorSpecificity(array $parsed, string $pseudo): array
    {
        $specificity = array_values(CssSelectorMatcher::specificityCounts($parsed, false));
        $specificity[1] += preg_match_all('/:[a-z-]+/i', $pseudo);
        return $specificity;
    }

    /**
     * @param array<int, array<string, mixed>> $sourceProvenance
     * @return list<DOMElement>
     */
    private function navigationSourceAnchorsForClass(string $class, array $sourceProvenance): array
    {
        $selectors = array();
        foreach ( $sourceProvenance as $entry ) {
            if ( ! in_array($entry['block_name'] ?? '', array( 'core/navigation-link', 'core/navigation-submenu' ), true) ) {
                continue;
            }
            if ( in_array($class, $this->navigationSourceOwnershipClasses($entry, 'anchor'), true) ) {
                $selector = (string) ($entry['navigation_source_ownership']['anchor']['selector'] ?? $entry['selector'] ?? '');
                if ( '' !== $selector ) {
                    $selectors[$selector] = true;
                }
            }
        }
        if ( array() === $selectors ) {
            return array();
        }

        $anchors = array();
        foreach ( $this->session->authorStyleAnalysis()->sourceElementsByClass($class) as $element ) {
            if ( $element instanceof DOMElement
                && 'a' === strtolower($element->tagName)
                && isset($selectors[SourceDom::elementSelector($element)])
            ) {
                $anchors[] = $element;
            }
        }
        return $anchors;
    }

    /**
     * Source navigation anchors directly owned by a class-bearing source item.
     *
     * @param array<int, array<string, mixed>> $sourceProvenance
     * @return list<DOMElement>
     */
    private function navigationSourceAnchorsForItemClass(string $class, array $sourceProvenance): array
    {
        $selectors = array();
        foreach ( $sourceProvenance as $entry ) {
            if ( 'core/navigation-link' === ($entry['block_name'] ?? '') && 'a' === ($entry['tag'] ?? '') ) {
                $selectors[(string) ($entry['selector'] ?? '')] = true;
            }
        }
        if ( array() === $selectors ) {
            return array();
        }

        $anchors = array();
        foreach ( $this->session->authorStyleAnalysis()->sourceElementsByClass($class) as $item ) {
            if ( ! $item instanceof DOMElement ) {
                continue;
            }
            foreach ( $item->childNodes as $child ) {
                if ( $child instanceof DOMElement
                    && 'a' === strtolower($child->tagName)
                    && isset($selectors[SourceDom::elementSelector($child)])
                ) {
                    $anchors[] = $child;
                }
            }
        }
        return $anchors;
    }

    /**
     * @param array<string, mixed> $candidate
     * @param array<int, array<string, mixed>> $authoredRules
     * @param list<DOMElement> $anchors
     */
    private function navigationRuleWinsPropertyOnAnchors(array $candidate, string $property, array $authoredRules, array $anchors): bool
    {
        foreach ( $anchors as $anchor ) {
            $winner = null;
            foreach ( $authoredRules as $rule ) {
                if ( ($candidate['conditions'] ?? array()) !== ($rule['conditions'] ?? array())
                    || ($candidate['pseudo'] ?? '') !== ($rule['pseudo'] ?? '')
                    || ! array_key_exists($property, ArrayField::array($rule, 'declarations'))
                ) {
                    continue;
                }
                $match = CssSelectorMatcher::matches($anchor, $rule['parsed'], true);
                if ( ! $match['supported'] || ! $match['matches'] ) {
                    continue;
                }
                $entry = array(
                    'id' => $rule['id'],
                    'important' => $this->navigationDeclarationIsImportant((string) $rule['declarations'][$property]),
                    'specificity' => $rule['specificity'],
                    'order' => $rule['order'],
                );
                if ( null === $winner || $this->navigationCascadeEntryWins($entry, $winner) ) {
                    $winner = $entry;
                }
            }

            if ( array() === ($candidate['conditions'] ?? array()) && '' === ($candidate['pseudo'] ?? '') ) {
                $inline = $this->styleResolver->stylesheetRuleAnalyzer()->safeVisualDeclarations(SourceDeclarations::inline($anchor));
                if ( array_key_exists($property, $inline) ) {
                    $entry = array(
                        'id' => -1,
                        'important' => $this->navigationDeclarationIsImportant((string) $inline[$property]),
                        'specificity' => array( PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX ),
                        'order' => PHP_INT_MAX,
                    );
                    if ( null === $winner || $this->navigationCascadeEntryWins($entry, $winner) ) {
                        $winner = $entry;
                    }
                }
            }

            if ( ! is_array($winner) || ($candidate['id'] ?? null) !== $winner['id'] ) {
                return false;
            }
        }
        return array() !== $anchors;
    }

    /**
     * Fail closed when a conditioned rule can join the same source cascade.
     *
     * Condition stacks include layers and scopes whose ordering cannot be
     * proven by the selector-only comparison above. Restrict the abstention to
     * rules that set the same property in the same state on a mapped anchor.
     *
     * @param array<string, mixed> $candidate
     * @param array<int, array<string, mixed>> $authoredRules
     * @param list<DOMElement> $anchors
     */
    private function navigationRuleHasConditionalPropertyCompetitorOnAnchors(array $candidate, string $property, array $authoredRules, array $anchors): bool
    {
        foreach ( $authoredRules as $rule ) {
            $conditions = ArrayField::array($rule, 'conditions');
            if ( array() === $conditions
                || $this->navigationConditionsAreStaticLayers($conditions)
                || ($candidate['id'] ?? null) === ($rule['id'] ?? null)
                || ($candidate['pseudo'] ?? '') !== ($rule['pseudo'] ?? '')
                || ! array_key_exists($property, ArrayField::array($rule, 'declarations'))
            ) {
                continue;
            }
            foreach ( $anchors as $anchor ) {
                $match = CssSelectorMatcher::matches($anchor, $rule['parsed'], true);
                if ( $match['supported'] && $match['matches'] ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param list<string> $conditions */
    private function navigationConditionsAreStaticLayers(array $conditions): bool
    {
        return array() !== $conditions && array() === array_filter(
            $conditions,
            static fn (string $condition): bool => 1 !== preg_match('/^@layer\s+[a-z0-9_.-]+\s*$/i', trim($condition))
        );
    }

    /** @param list<string> $conditions */
    private function navigationConditionsAreProjectable(array $conditions): bool
    {
        return array() === array_filter(
            $conditions,
            static fn (string $condition): bool => 1 !== preg_match('/^@layer\s+[a-z0-9_.-]+\s*$/i', trim($condition))
                && 1 !== preg_match('/^@media\b[^)]*\b(?:hover|pointer)\s*:/i', trim($condition))
        );
    }

    /**
     * Expand a border shorthand before projection so stronger authored side
     * rules keep winning the same longhands they won in the source cascade.
     *
     * @param array<string, mixed> $candidate
     * @param array<int, array<string, mixed>> $authoredRules
     * @param list<DOMElement> $anchors
     * @return list<string>
     */
    private function navigationBorderWinnerDeclarations(array $candidate, string $value, array $authoredRules, array $anchors): array
    {
        $mapped = ( new StyleAttributeMapper() )->map(array( 'border' => $value ));
        $border = is_array($mapped['style']['border'] ?? null) ? $mapped['style']['border'] : array();
        $components = array_filter(array(
            'width' => trim((string) ($border['width'] ?? '')),
            'style' => trim((string) ($border['style'] ?? '')),
            'color' => trim((string) ($border['color'] ?? '')),
        ), static fn (string $componentValue): bool => '' !== $componentValue);
        if ( 3 !== count($components) ) {
            return array();
        }

        $declarations = array();
        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
            foreach ( $components as $component => $componentValue ) {
                $virtualProperty = 'border-' . $side . '-' . $component;
                if ( $this->navigationRuleWinsBorderVirtualPropertyOnAnchors(
                    $candidate,
                    $virtualProperty,
                    $authoredRules,
                    $anchors
                ) ) {
                    $declarations[] = $virtualProperty . ':' . $componentValue;
                }
            }
        }

        return $declarations;
    }

    /**
     * @param array<string, mixed> $candidate
     * @param array<int, array<string, mixed>> $authoredRules
     * @param list<DOMElement> $anchors
     */
    private function navigationRuleWinsBorderVirtualPropertyOnAnchors(array $candidate, string $virtualProperty, array $authoredRules, array $anchors): bool
    {
        $virtualRules = array();
        foreach ( $authoredRules as $rule ) {
            $virtualValue = null;
            foreach ( ArrayField::array($rule, 'declarations') as $property => $value ) {
                if ( $this->navigationBorderDeclarationAffectsVirtualProperty((string) $property, $virtualProperty) ) {
                    $virtualValue = (string) $value;
                }
            }
            if ( null === $virtualValue ) {
                continue;
            }
            $rule['declarations'] = array( $virtualProperty => $virtualValue );
            $virtualRules[] = $rule;
        }

        return $this->navigationRuleWinsPropertyOnAnchors($candidate, $virtualProperty, $virtualRules, $anchors);
    }

    private function navigationBorderDeclarationAffectsVirtualProperty(string $property, string $virtualProperty): bool
    {
        if ( 1 !== preg_match('/^border-(top|right|bottom|left)-(width|style|color)$/', $virtualProperty, $match) ) {
            return false;
        }

        return in_array($property, array(
            'border',
            'border-' . $match[1],
            'border-' . $match[2],
            $virtualProperty,
        ), true);
    }

    /**
     * @param list<DOMElement> $anchors
     */
    private function navigationSourceListItemResetValue(string $class, string $property, array $anchors): ?string
    {
        $values = array();
        foreach ( $anchors as $anchor ) {
            if ( $this->navigationSourceAnchorHasSynthesizedItem($anchor) ) {
                // Core wraps a list-less anchor in an li the source never had,
                // so that item had no box to restore. Layout stays with core's
                // own item rules; only the hoisted paint and box are reverted.
                if ( $this->navigationPropertyIsItemLayout($property) ) {
                    return null;
                }
                // A line width reverts to the user-agent `medium`, which an
                // author's universal `border-style:solid` (Tailwind preflight)
                // paints as a 3px frame the source never had: the item had no
                // edge at all, so its width is zero.
                $values[$this->navigationPropertyIsLineWidth($property) ? '0' : 'revert'] = true;
                continue;
            }

            $item = $this->navigationSourceAnchorOwnListItem($anchor, $class, $property);
            if ( null === $item ) {
                return null;
            }

            $itemClasses = SourceDom::tokens(SourceDom::attr($item, 'class'));
            if ( in_array($class, $itemClasses, true) ) {
                // The class also belonged to the source item. Its item paint is
                // authored, not an artifact of core moving the anchor class.
                return null;
            }

            $itemDeclarations = $this->styleResolver->stylesheetRuleAnalyzer()->safeVisualDeclarations(
                SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($item))
            );
            foreach ( $itemDeclarations as $itemProperty => $_itemValue ) {
                if ( $itemProperty !== $property && $this->navigationPropertiesOverlap($property, $itemProperty) ) {
                    return null;
                }
            }

            $value = trim((string) ($itemDeclarations[$property] ?? 'revert'));
            if ( '' === $value || $this->navigationDeclarationIsImportant($value) ) {
                return null;
            }
            $values[$value] = true;
        }

        return 1 === count($values) ? (string) array_key_first($values) : null;
    }

    /**
     * The source `<li>` whose collapsed chain a navigation anchor's classes
     * land on.
     *
     * A mesh menu can nest its anchor inside wrapper elements (`li > div > a`).
     * The collapse hoists every chain element's classes onto the one rendered
     * item. The anchor's own class is
     * among them, so the item reset is needed exactly as it is for a direct
     * `li > a`; requiring a direct parent left the second box in place for
     * every mesh menu.
     *
     * The reset stays sound only while no wrapper between the anchor and its
     * item painted the property itself: such a wrapper's box was real, its
     * class rules now reach the rendered item, and a reset would erase paint
     * the source actually had. A wrapper that carries the anchor class, or
     * whose resolved presentation paints an overlapping property, therefore
     * fails closed, as does an anchor that reaches the list root without
     * finding an item. The zero declarations a global reset stamps on every
     * element (`margin:0`, `border:0`, `background:0 0`) are not paint and do
     * not block the reset — refusing them would make the walk refuse every
     * document that ships a reset stylesheet, which is exactly the mesh
     * corpus this exists for.
     */
    private function navigationSourceAnchorOwnListItem(DOMElement $anchor, string $class, string $property): ?DOMElement
    {
        $node = $anchor->parentNode;
        while ( $node instanceof DOMElement && 'li' !== strtolower($node->tagName) ) {
            if ( in_array(strtolower($node->tagName), array( 'ul', 'ol', 'menu', 'nav' ), true) ) {
                return null;
            }

            $wrapperClasses = SourceDom::tokens(SourceDom::attr($node, 'class'));
            if ( in_array($class, $wrapperClasses, true) ) {
                return null;
            }

            $wrapperDeclarations = $this->styleResolver->stylesheetRuleAnalyzer()->safeVisualDeclarations(
                SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($node))
            );
            foreach ( $wrapperDeclarations as $wrapperProperty => $wrapperValue ) {
                if ( $this->navigationPropertiesOverlap($property, (string) $wrapperProperty)
                    && ! $this->navigationDeclarationIsPaintFree((string) $wrapperValue)
                ) {
                    return null;
                }
            }

            $node = $node->parentNode;
        }

        return $node instanceof DOMElement ? $node : null;
    }

    /**
     * Whether core/navigation synthesizes the anchor's rendered item: the
     * anchor sits in no source list item, directly inside a container that
     * clusters several anchors (`nav > a`, a disclosure panel's links). A
     * per-item wrapper (`nav > span > a`) may have painted a real box, so it
     * fails closed.
     */
    private function navigationSourceAnchorHasSynthesizedItem(DOMElement $anchor): bool
    {
        $container = $anchor->parentNode;
        if ( ! $container instanceof DOMElement || in_array(strtolower($container->tagName), array( 'li', 'ul', 'ol', 'menu' ), true) ) {
            return false;
        }
        for ( $ancestor = $container; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( 'li' === strtolower($ancestor->tagName) ) {
                return false;
            }
        }

        $siblingAnchors = 0;
        foreach ( $container->childNodes as $child ) {
            if ( $child instanceof DOMElement && 'a' === strtolower($child->tagName) ) {
                ++$siblingAnchors;
            }
        }

        return $siblingAnchors > 1;
    }

    private function navigationPropertyIsLineWidth(string $property): bool
    {
        return 1 === preg_match('/^(?:border(?:-(?:top|right|bottom|left|block|inline|block-start|block-end|inline-start|inline-end))?|outline)-width$/', $property);
    }

    private function navigationPropertyIsItemLayout(string $property): bool
    {
        return 1 === preg_match('/^(?:display|position|inset|top|right|bottom|left|float|order|gap|row-gap|column-gap|align-(?:items|self|content)|justify-(?:content|items|self)|place-(?:items|self|content)|flex(?:-.+)?)$/', $property);
    }

    /**
     * Whether a resolved declaration cannot paint or reserve space: every
     * token is a zero length, `none`, or `transparent` — the values a global
     * reset assigns. `auto`, colours, and any nonzero length are paint.
     */
    private function navigationDeclarationIsPaintFree(string $value): bool
    {
        $tokens = SourceDom::tokens($value);
        if ( array() === $tokens ) {
            return false;
        }
        foreach ( $tokens as $token ) {
            if ( 1 !== preg_match('/^(?:[+-]?0+(?:\.0+)?(?:[a-z]+|%)?|none|transparent)$/i', $token) ) {
                return false;
            }
        }

        return true;
    }

    private function navigationPropertiesOverlap(string $first, string $second): bool
    {
        if ( $first === $second ) {
            return true;
        }

        foreach ( array( 'background', 'border', 'font', 'margin', 'padding' ) as $family ) {
            $firstInFamily = $family === $first || str_starts_with($first, $family . '-');
            $secondInFamily = $family === $second || str_starts_with($second, $family . '-');
            if ( $firstInFamily && $secondInFamily && ($family === $first || $family === $second) ) {
                return true;
            }
        }

        return false;
    }

    private function navigationDeclarationIsImportant(string $value): bool
    {
        return 1 === preg_match('/\s*!\s*important\s*$/i', $value);
    }

    /**
     * @param array{id: int, important: bool, specificity: array{int, int, int}, order: int} $candidate
     * @param array{id: int, important: bool, specificity: array{int, int, int}, order: int} $current
     */
    private function navigationCascadeEntryWins(array $candidate, array $current): bool
    {
        if ( $candidate['important'] !== $current['important'] ) {
            return $candidate['important'];
        }
        $specificity = $candidate['specificity'] <=> $current['specificity'];
        return 0 < $specificity || (0 === $specificity && $candidate['order'] >= $current['order']);
    }

    /**
     * Classes authored on anchors that became navigation-link blocks.
     *
     * Source provenance distinguishes an anchor-owned class from one authored on
     * the source `<li>`, whose `className` legitimately belongs on the item.
     *
     * @return array<string, true>
     */
    private function listNavigationAnchorClasses(array $sourceProvenance): array
    {
        $classes = array();
        foreach ( $sourceProvenance as $entry ) {
            if ( ! in_array($entry['block_name'] ?? '', array( 'core/navigation-link', 'core/navigation-submenu' ), true) ) {
                continue;
            }

            foreach ( $this->navigationSourceOwnershipClasses($entry, 'anchor') as $candidate ) {
                if ( '' !== $candidate && ! str_starts_with($candidate, 'blocks-engine-') ) {
                    $classes[$candidate] = true;
                }
            }
        }

        return $classes;
    }

    /** @return list<string> */
    public function navigationColorInteractionStates(DOMElement $element): array
    {
        $matched = array();
        foreach ( $this->session->sourceStyleResolutionState()->navigationStateRules() as $rule ) {
            $conditions = ArrayField::array($rule, 'conditions');
            if ( (array() !== $conditions && ! $this->navigationConditionsAreProjectable($conditions))
                || ! isset($rule['declarations']['color'])
                || ! $this->session->sourceStyleResolutionState()->matches($element, $rule['base_selector'])
            ) {
                continue;
            }
            $matched[$rule['state']] = true;
        }

        return array_values(array_filter(
            array( 'hover', 'focus', 'focus-visible', 'active' ),
            static fn (string $state): bool => isset($matched[$state])
        ));
    }

    /**
     * Restore icon-only navigation artwork core/navigation-link cannot save.
     *
     * The block keeps the accessible name as its label, so the recovered source
     * icon replaces that label visually while the name stays in the document.
     *
     * Tagged {@see CascadeLayer::SOURCE_STYLE_PROJECTION}.
     *
     * @return list<CascadeRule>
     */
    public function navigationLinkIconRules(string $serializedBlocks): array
    {
        $prefix = 'blocks-engine-navigation-link-icon-';
        if ( ! str_contains($serializedBlocks, $prefix)
            || ! preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)\s*(\{.*?\})\s*\/?-->/s', $serializedBlocks, $matches, PREG_SET_ORDER)
        ) {
            return array();
        }

        $rules = array();
        foreach ( $matches as $match ) {
            $attrs = json_decode($match[1], true);
            if ( ! is_array($attrs) ) {
                continue;
            }

            foreach ( SourceDom::tokens((string) ($attrs['className'] ?? '')) as $class ) {
                if ( ! str_starts_with($class, $prefix) ) {
                    continue;
                }
                $declarations = $this->session->generatedSupportStylesheetState()->navigationLinkIcon($class);
                if ( '' === $declarations ) {
                    continue;
                }
                $content = '.wp-block-navigation-item.' . $class . '>.wp-block-navigation-item__content';
                if (isset($attrs['metadata']['blocksEngineNavigationAnchor'])) {
                    $content = '.wp-block-navigation-item.' . $class . ' .wp-block-navigation-item__content';
                    $declarations = preg_replace('/(?:^|;)(?:font-size|line-height|color):[^;]*/', '', $declarations) ?? $declarations;
                    $rules[$class . ':label'] = $content . '>.wp-block-navigation-item__label{font-size:0;line-height:0}';
                }
                // Replacement artwork occupies a new rendering surface, not
                // the authored anchor's background/box. Like inline geometry
                // carriers, keep its normal declarations above projected author
                // selectors without entering the importance tier. Use the whole
                // author sheet so shared route rules receive the same budget.
                $ids = 0;
                foreach ($this->session->authorStyleAnalysis()->styleRules() as $rule) {
                    $weight = CssSelectorMatcher::specificityCounts(
                        CssSelectorMatcher::parse((string) ($rule['selector'] ?? ''))
                    );
                    $ids = max($ids, $weight['ids']);
                }
                $content .= str_repeat(':not(#' . $this->session->authorStyleAnalysis()->idSpecificityShim() . ')', $ids + 1);
                $rules[$class] = $content . '{' . $declarations . '}'
                    . $this->session->generatedSupportStylesheetState()->navigationIconBoxRules($class, $content);
            }
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::SOURCE_STYLE_PROJECTION, $css),
            array_values($rules)
        );
    }

    /**
     * Carry a navigation-link's resolved source box to the anchor core renders.
     *
     * core/navigation-link renders the block's className on its item, where
     * core's own `.wp-block-navigation .wp-block-navigation-item` background
     * rule outranks the utility classes that painted the source anchor, and
     * the rendered `.wp-block-navigation-item__content` anchor receives
     * neither the fill nor the padding a button-styled link declares. The
     * carried padding sides are reset on the item, to the source item's own
     * winner, so the box is not painted twice.
     *
     * Tagged {@see CascadeLayer::SOURCE_STYLE_PROJECTION}.
     *
     * @return list<CascadeRule>
     */
    public function navigationLinkBoxRules(string $serializedBlocks): array
    {
        $prefix = 'blocks-engine-navigation-link-box-';
        if ( ! str_contains($serializedBlocks, $prefix)
            || ! preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)\s*(\{.*?\})\s*\/?-->/s', $serializedBlocks, $matches, PREG_SET_ORDER)
        ) {
            return array();
        }

        $rules = array();
        foreach ( $matches as $match ) {
            $attrs = json_decode($match[1], true);
            if ( ! is_array($attrs) ) {
                continue;
            }

            foreach ( SourceDom::tokens((string) ($attrs['className'] ?? '')) as $class ) {
                if ( ! str_starts_with($class, $prefix) ) {
                    continue;
                }
                $box = $this->session->generatedSupportStylesheetState()->navigationLinkBox($class);
                if ( '' === $box['content'] ) {
                    continue;
                }
                $item = '.wp-block-navigation .wp-block-navigation-item.' . $class;
                $rules[$class . ':content'] = $item . '>.wp-block-navigation-item__content{' . $box['content'] . '}';
                if ( '' !== $box['item_reset'] ) {
                    $rules[$class . ':item'] = $item . '{' . $box['item_reset'] . '}';
                }
            }
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::SOURCE_STYLE_PROJECTION, $css),
            array_values($rules)
        );
    }

    /**
     * Restore the source padding core replaces on a submenu's parent link: in
     * the open overlay, and on one inside another dropdown. The closed row
     * keeps the author's own cascade, and the rule names the item's direct
     * content, so the links in its submenu are not reached.
     *
     * Tagged {@see CascadeLayer::SOURCE_STYLE_PROJECTION}.
     *
     * @return list<CascadeRule>
     */
    public function navigationParentLinkPaddingRules(string $serializedBlocks): array
    {
        if ( ! preg_match_all('/\b' . self::PARENT_LINK_PADDING_CLASS_PREFIX . '[a-f0-9]{64}\b/', $serializedBlocks, $matches) ) {
            return array();
        }

        $rules = array();
        foreach ( array_unique($matches[0]) as $class ) {
            $label = '.wp-block-navigation-item.' . $class . '>.wp-block-navigation-item__content';
            $selector = '.wp-block-navigation__responsive-container.is-menu-open ' . $label . ',.wp-block-navigation .has-child .wp-block-navigation__submenu-container>' . $label;
            $css = '';
            foreach ( $this->session->generatedSupportStylesheetState()->navigationParentLinkPadding($class) as $padding ) {
                $declarations = array();
                foreach ( $padding['declarations'] as $property => $value ) $declarations[] = $property . ':' . $value;
                $rule = $selector . '{' . implode(';', $declarations) . '}';
                $css .= '' === $padding['condition'] ? $rule : $padding['condition'] . '{' . $rule . str_repeat('}', substr_count($padding['condition'], '{') + 1);
            }
            if ( '' !== $css ) $rules[] = new CascadeRule(CascadeLayer::SOURCE_STYLE_PROJECTION, $css);
        }

        return $rules;
    }

    /** Restate an authored anchor's relative line-height on Core's rendered anchor. */
    public function navigationAnchorLineHeightRules(string $serializedBlocks): array
    {
        $prefix = 'blocks-engine-navigation-anchor-line-height-';
        if (!str_contains($serializedBlocks, $prefix)
            || !preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)\s*(\{.*?\})\s*\/?-->/s', $serializedBlocks, $matches)
        ) {
            return array();
        }

        $rules = array();
        foreach ($matches[1] as $json) {
            $attrs = json_decode($json, true);
            if (!is_array($attrs)) continue;
            foreach (SourceDom::tokens((string) ($attrs['className'] ?? '')) as $class) {
                if (!str_starts_with($class, $prefix)) continue;
                $value = $this->session->generatedSupportStylesheetState()->navigationAnchorLineHeight($class);
                if ('' === $value) continue;
                $rules[$class] = '.wp-block-navigation .wp-block-navigation-item.' . $class
                    . '>.wp-block-navigation-item__content{line-height:' . $value . '}';
            }
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::SOURCE_STYLE_PROJECTION, $css),
            array_values($rules)
        );
    }

    /**
     * Restate the source background core clears on every item of the open
     * overlay, with the importance core clears it with. The rule names the open
     * container, so the closed row keeps the author's own cascade.
     *
     * Tagged {@see CascadeLayer::SOURCE_STYLE_PROJECTION}.
     *
     * @return list<CascadeRule>
     */
    public function navigationRowBackgroundRules(string $serializedBlocks): array
    {
        if ( ! preg_match_all('/\b' . self::ROW_BACKGROUND_CLASS_PREFIX . '[a-f0-9]{64}\b/', $serializedBlocks, $matches) ) {
            return array();
        }

        $rules = array();
        foreach ( array_unique($matches[0]) as $class ) {
            $css = '';
            foreach ( $this->session->generatedSupportStylesheetState()->navigationRowBackground($class) as [ 'condition' => $condition, 'value' => $value ] ) {
                $rule = '.wp-block-navigation__responsive-container.is-menu-open .wp-block-navigation-item.' . $class . '{background-color:' . $value . '!important}';
                $css .= '' === $condition ? $rule : $condition . '{' . $rule . str_repeat('}', substr_count($condition, '{') + 1);
            }
            if ( '' !== $css ) {
                $rules[] = new CascadeRule(CascadeLayer::SOURCE_STYLE_PROJECTION, $css);
            }
        }

        return $rules;
    }

    /**
     * Restore a navigation icon beside a label core/navigation-link kept.
     *
     * Unlike {@see self::navigationLinkIconRules()}'s icon-only replacement,
     * the label stays visible; the icon is projected as a `::before` or
     * `::after` mark so the anchor reads in its source's order.
     *
     * Tagged {@see CascadeLayer::SOURCE_STYLE_PROJECTION}.
     *
     * @return list<CascadeRule>
     */
    public function navigationLinkLeadingIconRules(string $serializedBlocks): array
    {
        $prefix = '/^blocks-engine-navigation-link-(leading|trailing)(-label)?-icon-/';
        if ( 1 !== preg_match('/blocks-engine-navigation-link-(?:leading|trailing)(?:-label)?-icon-/', $serializedBlocks)
            || ! preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)\s*(\{.*?\})\s*\/?-->/s', $serializedBlocks, $matches, PREG_SET_ORDER)
        ) {
            return array();
        }

        $rules = array();
        foreach ( $matches as $match ) {
            $attrs = json_decode($match[1], true);
            if ( ! is_array($attrs) ) {
                continue;
            }

            foreach ( SourceDom::tokens((string) ($attrs['className'] ?? '')) as $class ) {
                if ( 1 !== preg_match($prefix, $class, $side) ) {
                    continue;
                }
                $declarations = $this->session->generatedSupportStylesheetState()->navigationLinkLeadingIcon($class);
                if ( '' === $declarations ) {
                    continue;
                }
                $content = '.wp-block-navigation-item.' . $class . '>.wp-block-navigation-item__content';
                $icon = $content . ( isset($side[2]) ? '>.wp-block-navigation-item__label' : '' ) . ( 'trailing' === $side[1] ? '::after' : '::before' );
                // The author's rule can make this link a flex box too. Its gap would
                // then come on top of the icon's margin.
                $rules[$class] = ( $this->session->generatedSupportStylesheetState()->navigationLinkIconHoldsGap($class) ? $content . '{column-gap:0!important}' : '' )
                    . $icon . '{' . $declarations . '}'
                    . $this->session->generatedSupportStylesheetState()->navigationIconBoxRules($class, $icon);
            }
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::SOURCE_STYLE_PROJECTION, $css),
            array_values($rules)
        );
    }

    /**
     * Carry each navigation-link's resolved resting colour to the anchor core
     * renders. core/navigation-link does not consume style.color.text, while
     * adaptive header chrome can target the rendered anchor directly and beat
     * an inherited parent navigation colour.
     *
     * Tagged {@see CascadeLayer::SOURCE_STYLE_PROJECTION}.
     *
     * @return list<CascadeRule>
     */
    public function navigationLinkTextColorRules(string $serializedBlocks): array
    {
        $prefix = 'blocks-engine-navigation-link-color-';
        $currentPrefix = 'blocks-engine-navigation-current-color-';
        $statePrefix = 'blocks-engine-navigation-link-color-states-';
        if ( (! str_contains($serializedBlocks, $prefix) && ! str_contains($serializedBlocks, $currentPrefix))
            || ! preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)\s*(\{.*?\})\s*\/?-->/s', $serializedBlocks, $matches, PREG_SET_ORDER)
        ) {
            return array();
        }

        $rules = array();
        $currentColors = array();
        $defaultColors = array();
        $defaultSuffixes = array();
        $defaultContents = array();
        $defaultConditional = array();
        foreach ( $matches as $match ) {
            $attrs = json_decode($match[1], true);
            if ( ! is_array($attrs) ) {
                continue;
            }

            $color = trim((string) ($attrs['style']['color']['text'] ?? ''));
            if ( '' === $color ) {
                foreach ( SourceDom::tokens((string) ($attrs['className'] ?? '')) as $class ) {
                    $fallbackColor = $this->session->generatedSupportStylesheetState()->navigationLinkColor($class);
                    if ( '' !== $fallbackColor ) {
                        $color = $fallbackColor;
                        break;
                    }
                }
            }
            if ( '' === $color
                || preg_match('~[{}<>;]|/\*|(?:expression|url)\s*\(|javascript\s*:~i', $color)
                || array() === SourceDeclarations::parse('color:' . $color)
            ) {
                continue;
            }

            $classes = SourceDom::tokens((string) ($attrs['className'] ?? ''));
            $stateMask = $this->navigationColorStateMaskFromClasses($classes, $statePrefix);
            if ( null === $stateMask ) {
                continue;
            }
            $conditional = $this->session->generatedSupportStylesheetState()->navigationLinkConditionalColors($classes);
            $colorHash = self::navigationColorHash($color, $stateMask, $conditional);
            $expectedClass = $prefix . $colorHash;
            $restingSuffix = $this->navigationColorRestingSuffix($stateMask);
            if ( in_array($expectedClass, $classes, true) ) {
                $content = isset($attrs['metadata']['blocksEngineNavigationAnchor'])
                    ? ' .wp-block-navigation-item__content'
                    : '>.wp-block-navigation-item__content';
                if ( ' ' === $content[0] && str_contains($serializedBlocks, 'wp:navigation-submenu ') && str_contains($serializedBlocks, NavigationDefaultLinkPresentation::CLASS_PREFIX) ) {
                    // A submenu's links can rest at the browser's own colour.
                    $content .= ':not(:where(.' . $expectedClass . ' .wp-block-navigation__submenu-container *))';
                }
                $selector = '.wp-block-navigation .wp-block-navigation-item.' . $expectedClass
                    . $content . $restingSuffix;
                $rules[$expectedClass] = $selector . '{color:' . $color . '}' . self::conditionalColorRules($selector, $conditional);
                $defaultColors[$expectedClass] = $color;
                $defaultSuffixes[$expectedClass] = $restingSuffix;
                $defaultContents[$expectedClass] = $content;
                $defaultConditional[$expectedClass] = $conditional;
            }

            if ( in_array('blocks-engine-current-navigation-item', $classes, true) ) {
                $currentColors[$currentPrefix . $colorHash] = array(
                    'color' => $color,
                    'conditional' => $conditional,
                    'state_mask' => $stateMask,
                );
            }
        }

        if ( (array() !== $currentColors || array() !== $defaultColors)
            && preg_match_all('/<!--\s*wp:navigation\s*(\{.*?\})\s*-->/s', $serializedBlocks, $navigationMatches, PREG_SET_ORDER)
        ) {
            foreach ( $navigationMatches as $navigationMatch ) {
                $attrs = json_decode($navigationMatch[1], true);
                if ( ! is_array($attrs) ) {
                    continue;
                }

                $classes = SourceDom::tokens((string) ($attrs['className'] ?? ''));
                foreach ( $classes as $className ) {
                    if ( isset($defaultColors[$className]) ) {
                        // A navigation with a text colour owns its links'
                        // resting colour: the links at its default colour rest
                        // at the navigation's, past the author's rules for the
                        // link classes on the item and adaptive chrome on the
                        // anchor. Their states keep their rules, and the
                        // current item's rule stays more specific.
                        $item = '.has-text-color.' . $className . ' .wp-block-navigation-item.' . $className;
                        $restingSuffix = $defaultSuffixes[$className];
                        // The navigation's own colour has no conditions, so
                        // the links state the ones the source has.
                        $selector = $item . $restingSuffix . ',' . $item . $defaultContents[$className] . $restingSuffix;
                        $rules['owned:' . $className] = $selector . '{color:inherit}' . self::conditionalColorRules($selector, $defaultConditional[$className]);
                    }
                    if ( isset($defaultColors[$className]) && in_array('blocks-engine-native-responsive-navigation', $classes, true) ) {
                        $selector = '.wp-block-navigation.blocks-engine-native-responsive-navigation.' . $className;
                        $selector .= '>.wp-block-navigation__responsive-container-open,'
                            . $selector . ' .wp-block-navigation__responsive-container-close';
                        $rules['responsive:' . $className] = $selector . '{color:' . $defaultColors[$className] . '}'
                            . self::conditionalColorRules($selector, $defaultConditional[$className]);
                    }
                    if ( ! isset($currentColors[$className]) ) {
                        continue;
                    }

                    $restingSuffix = $this->navigationColorRestingSuffix($currentColors[$className]['state_mask']);
                    // In a shared header every item also carries its resting
                    // color for the routes where it is not current; the current
                    // state must outrank that per-item resting rule.
                    $selector = '.wp-block-navigation.' . $className . '.' . $className
                        . ' .wp-block-navigation-item.current-menu-item>.wp-block-navigation-item__content' . $restingSuffix
                        . ',.wp-block-navigation.' . $className . '.' . $className
                        . ' .wp-block-navigation-item>.wp-block-navigation-item__content[aria-current]' . $restingSuffix;
                    $rules['current:' . $className] = $selector . '{color:' . $currentColors[$className]['color'] . '}'
                        . self::conditionalColorRules($selector, $currentColors[$className]['conditional']);
                }
            }
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::SOURCE_STYLE_PROJECTION, $css),
            array_values($rules)
        );
    }

    /**
     * Identity of the rule a link-colour marker class stands for. Items share
     * a rule only when they agree on the colour, on the interaction states it
     * excludes and on every colour the source sets under a condition.
     *
     * @param array<string, string> $conditional
     */
    public static function navigationColorHash(string $color, ?int $stateMask, array $conditional): string
    {
        return hash('sha256', $color . (null === $stateMask ? '' : "\0" . $stateMask)
            . (array() === $conditional ? '' : "\0" . serialize($conditional)));
    }

    /**
     * The colours a source sets under a condition, restated on a selector.
     * They follow the selector's unconditional rule in the source's order.
     *
     * @param array<string, string> $conditional
     */
    private static function conditionalColorRules(string $selector, array $conditional): string
    {
        $css = '';
        foreach ( $conditional as $condition => $color ) {
            $css .= $condition . '{' . $selector . '{color:' . $color . '}' . str_repeat('}', substr_count($condition, '{') + 1);
        }

        return $css;
    }

    /** @param list<string> $classes */
    private function navigationColorStateMaskFromClasses(array $classes, string $prefix): ?int
    {
        $masks = array();
        foreach ( $classes as $className ) {
            if ( ! str_starts_with($className, $prefix) ) {
                continue;
            }
            $value = substr($className, strlen($prefix));
            if ( ! ctype_digit($value) || 15 < (int) $value ) {
                return null;
            }
            $masks[(int) $value] = true;
        }

        if ( 1 < count($masks) ) {
            return null;
        }

        return array() === $masks ? 0 : (int) array_key_first($masks);
    }

    /** The interaction states a navigation item's resting colour rule excludes. */
    public static function navigationColorRestingSuffix(int $stateMask): string
    {
        $suffix = '';
        foreach ( array( 'hover' => 1, 'focus' => 2, 'focus-visible' => 4, 'active' => 8 ) as $state => $bit ) {
            if ( 0 !== ($stateMask & $bit) ) {
                $suffix .= ':not(:' . $state . ')';
            }
        }

        return $suffix;
    }

    /**
     * Whether an authored selector's ancestor part names a promoted navigation
     * host, so a rule about a menu is not confused with one about a footer.
     *
     * @param array<string, true> $hostClasses
     */
    private function namesNavigationHost(string $ancestor, array $hostClasses): bool
    {
        if ( ! preg_match_all('/\.([A-Za-z_][A-Za-z0-9_-]*)/', $ancestor, $matches) ) {
            return false;
        }

        foreach ( $matches[1] as $candidate ) {
            if ( isset($hostClasses[$candidate]) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a class-only compound names nothing but classes the rendered
     * navigation-link items carry.
     *
     * @param array<string, true> $itemClasses
     */
    private function namesOnlyNavigationItemClasses(string $compound, array $itemClasses): bool
    {
        if ( ! preg_match_all('/\.([A-Za-z_][A-Za-z0-9_-]*)/', $compound, $matches) ) {
            return false;
        }

        foreach ( $matches[1] as $candidate ) {
            if ( ! isset($itemClasses[$candidate]) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every source anchor's own list item matches the item compound.
     *
     * @param list<DOMElement> $anchors
     */
    private function eachAnchorItemMatches(array $anchors, string $itemSelector): bool
    {
        foreach ( $anchors as $anchor ) {
            $item = $anchor->parentNode;
            if ( ! $item instanceof DOMElement || ! $this->session->sourceStyleResolutionState()->matches($item, $itemSelector) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Source anchor classes transported by native metadata, scoped to their
     * opaque item marker. A descendant hop also reaches retained passive boxes.
     *
     * @return array<string, string>
     */
    private function listNavigationAnchorAliases(string $serializedBlocks): array
    {
        if ( ! preg_match_all('/<!--\s*wp:navigation-link\s*(\{.*?\})\s*\/-->/s', $serializedBlocks, $matches) ) {
            return array();
        }
        $aliases = array();
        foreach ( $matches[1] as $json ) {
            $attrs = json_decode($json, true);
            $presentation = $attrs['metadata']['blocksEngineNavigationAnchor'] ?? null;
            if ( ! is_array($presentation)
                || 1 !== preg_match('/(?:^|\s)(blocks-engine-navigation-anchor-[a-z0-9_-]+)(?:\s|$)/', (string) ($attrs['className'] ?? ''), $marker)
            ) {
                continue;
            }
            foreach ( SourceDom::tokens((string) ($presentation['className'] ?? '')) as $class ) {
                if ( '' === $class || str_starts_with($class, 'blocks-engine-') ) {
                    continue;
                }
                $aliases[$class][$marker[1]] = '.wp-block-navigation-item.' . $marker[1];
            }
        }
        return array_map(static fn (array $items): string => ':is(' . implode(',', $items) . ') :where(.wp-block-navigation-item__content)', $aliases);
    }

    /**
     * Classes carried by navigation-link items in the serialized output.
     *
     * @return array<string, true>
     */
    private function listNavigationItemClasses(string $serializedBlocks): array
    {
        if ( ! preg_match_all('/<!--\s*wp:navigation-link\s*(\{.*?\})\s*\/-->/s', $serializedBlocks, $matches, PREG_SET_ORDER) ) {
            return array();
        }

        $classes = array();
        foreach ( $matches as $match ) {
            $attrs = json_decode($match[1], true);
            if ( ! is_array($attrs) ) {
                continue;
            }

            foreach ( SourceDom::tokens((string) ($attrs['className'] ?? '')) as $candidate ) {
                if ( '' !== $candidate && ! str_starts_with($candidate, 'blocks-engine-') ) {
                    $classes[$candidate] = true;
                }
            }
        }

        return $classes;
    }

    /**
     * Classes carried by promoted list-navigation hosts in the serialized
     * output, as a lookup.
     *
     * @return array<string, true>
     */
    private function listNavigationHostClasses(string $serializedBlocks, bool $listOnly = true): array
    {
        if ( ! preg_match_all('/<!--\s*wp:navigation\s*(\{.*?\})\s*-->/s', $serializedBlocks, $matches, PREG_SET_ORDER) ) {
            return array();
        }

        $classes = array();
        foreach ( $matches as $match ) {
            $attrs = json_decode($match[1], true);
            if ( ! is_array($attrs) ) {
                continue;
            }

            $className = (string) ($attrs['className'] ?? '');
            if ( $listOnly && ! str_contains($className, 'blocks-engine-list-navigation') ) {
                continue;
            }

            foreach ( SourceDom::tokens($className) as $candidate ) {
                if ( '' !== $candidate && ! str_starts_with($candidate, 'blocks-engine-') ) {
                    $classes[$candidate] = true;
                }
            }
        }

        return $classes;
    }

    /**
     * The authored inline-axis margins of a rule, but only when at least one
     * side is `auto` — that is the declaration that positions a flex item, and
     * the one core's list reset destroys. The opposite side rides along so a
     * one-sided `auto` cannot be read as centring once both sides are restated.
     *
     * @param array<string, mixed> $declarations
     * @return array<string, string>
     */
    private function inlineAxisAutoMargins(array $declarations): array
    {
        $sides = array( 'left' => '', 'right' => '' );

        $shorthand = trim((string) ($declarations['margin'] ?? ''));
        if ( '' !== $shorthand ) {
            $parts = preg_split('/\s+/', $shorthand) ?: array();
            $count = count($parts);
            if ( 4 === $count ) {
                $sides['right'] = $parts[1];
                $sides['left'] = $parts[3];
            } elseif ( 2 === $count || 3 === $count ) {
                $sides['right'] = $parts[1];
                $sides['left'] = $parts[1];
            } elseif ( 1 === $count ) {
                $sides['right'] = $parts[0];
                $sides['left'] = $parts[0];
            }
        }

        foreach ( array( 'left' => array( 'margin-left', 'margin-inline-start' ), 'right' => array( 'margin-right', 'margin-inline-end' ) ) as $side => $properties ) {
            foreach ( $properties as $property ) {
                $value = trim((string) ($declarations[$property] ?? ''));
                if ( '' !== $value ) {
                    $sides[$side] = $value;
                }
            }
        }

        if ( 'auto' !== strtolower($sides['left']) && 'auto' !== strtolower($sides['right']) ) {
            return array();
        }

        $carried = array();
        foreach ( $sides as $side => $value ) {
            if ( '' !== $value ) {
                $carried[$side] = 'auto' === strtolower($value) ? 'auto' : $value;
            }
        }

        return $carried;
    }

    public function sourceMobileNavigationOverlayBackground(): string
    {
        $background = '';
        $capturePrefix = preg_quote(CaptureEvidence::ATTRIBUTE_PREFIX, '/');
        $captureScope = '/\[\s*' . $capturePrefix . '[^\]]*\]|\.' . $capturePrefix . '[a-z0-9_-]+/i';
        foreach ( array_merge($this->session->sourceStyleResolutionState()->staticRules(), $this->session->sourceStyleResolutionState()->conditionalRules()) as $rule ) {
            // The capture scopes each device document's rules with its own
            // attribute or class (`[...-device-document="mobile"]`). That
            // scope names the phone document, not a menu panel, so it must
            // not satisfy the panel vocabulary below.
            $selector = strtolower((string) preg_replace($captureScope, '', (string) ($rule['selector'] ?? '')));
            if ( ! str_contains($selector, 'nav') || ! preg_match('/(?:^|[^a-z0-9])(?:mobile|drawer|offcanvas|overlay|menu-panel|nav-panel)(?:[^a-z0-9]|$)/', $selector) ) {
                continue;
            }

            $declarations = ArrayField::array($rule, 'declarations');
            $candidate = trim((string) ($declarations['background-color'] ?? $declarations['background'] ?? ''));
            if ( '' !== $candidate && ! in_array(strtolower($candidate), array( 'none', 'transparent', 'inherit', 'initial', 'unset' ), true)
                && self::backgroundNamesPaint($candidate) ) {
                $background = $candidate;
            }
        }

        return $background;
    }

    /**
     * Whether a background value paints something. A reset such as
     * `background:0 0` only names a position, so it leaves the panel
     * transparent and is no overlay paint.
     */
    private static function backgroundNamesPaint(string $value): bool
    {
        foreach ( CssValueSplitter::splitTopLevelWhitespace(CssValueInspector::withoutImportant($value)) as $token ) {
            if ( null !== CssColor::parse($token) || preg_match('/var\(|^(?:(?:repeating-)?(?:linear|radial|conic)-gradient|url|image-set)\(/i', $token) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    private function navigationSourceOwnershipClasses(array $entry, string $kind): array
    {
        $className = (string) ($entry['navigation_source_ownership'][$kind]['class_name'] ?? '');
        return array_values(array_filter(SourceDom::tokens($className)));
    }
}
