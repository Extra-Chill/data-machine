<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssPropertyName;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CoreSelectorScoping;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\GeneratedSupportStylesheetState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleAttributeMapper;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CapturedMenuDialogFold;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/** Projects navigation layout, responsive controls, and overlay presentation. @internal */
final class NavigationResponsiveProjection
{
    private NavigationDiscovery $discovery;

    public static function using(NavigationDiscovery $discovery): self
    {
        $projection = new self();
        $projection->discovery = $discovery;
        return $projection;
    }

    private const DIRECT_NAVIGATION_LINK_COLOR_PREFIX = 'blocks-engine-direct-navigation-link-color-';

    private const INLINE_NAVIGATION_CLASS = 'blocks-engine-inline-navigation';

    /**
     * Marks a core/navigation whose generated support CSS must be able to
     * force it visible (flex) against the author's own responsive hide/show
     * classes — every nav Core's native `overlayMenu` now controls, whether
     * or not its source items were themselves list-based. See
     * {@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EngineSupportCss::listNavigationHostRepairCss()}.
     */
    private const LIST_NAVIGATION_CLASS = 'blocks-engine-list-navigation';

    /** Marks responsive navigation whose items are direct anchor children. */
    public const ANCHOR_ITEMS_NAVIGATION_CLASS = 'blocks-engine-anchor-items-navigation';

    /** The navigation that took over an absorbed menu dialog. */
    private const MENU_FOLD_NAVIGATION_CLASS = 'blocks-engine-menu-fold-navigation';

    /** A row control the absorbed menu dialog repeats; hidden where the hamburger takes over. */
    public const MENU_FOLD_HIDE_CLASS = 'blocks-engine-menu-fold-hide';

    /** A dialog entry carried into the overlay; hidden where the row shows in full. */
    private const MENU_FOLD_OVERLAY_ONLY_CLASS = 'blocks-engine-menu-fold-overlay-only';

    /**
     * Keep custom families out of core/navigation's legacy block migration.
     *
     * Its old font-family migration also migrates navigationMenuId to ref,
     * discarding a modern ref and letting the editor choose a fallback menu.
     * Arbitrary CSS families are not preset slugs; project them onto the native
     * host with the existing source-to-target stylesheet instead.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withProjectedFontFamily(array $attrs, DOMElement $element, NavigationPatternContext $navigationContext): array
    {
        $family = trim((string) ($attrs['style']['typography']['fontFamily'] ?? ''));
        if ( '' === $family ) {
            return $attrs;
        }

        $marker = 'blocks-engine-navigation-font-family-' . substr(hash('sha256', $family), 0, 12);
        $navigationContext->sourceTargetProjection()?->record(SourceDom::elementSelector($element), '.wp-block-navigation.' . $marker, 'font-family:' . $family);
        $attrs = $this->withClassName($attrs, $marker);
        unset($attrs['style']['typography']['fontFamily']);
        if ( array() === $attrs['style']['typography'] ) {
            unset($attrs['style']['typography']);
        }
        if ( array() === $attrs['style'] ) {
            unset($attrs['style']);
        }

        return $attrs;
    }

    public function overlayMenu(DOMElement $element, ?NavigationPatternContext $context): string
    {
        if ( null === $context?->toggleSuppressor() ) {
            return 'never';
        }
        $state = $context->session()->navigationProjectionState();
        if ( $state->model($element)?->keepsSourcePanel ?? false ) {
            return 'never';
        }
        $context->toggleSuppressor()->inlineMirrorMarker($element);
        return $state->currentOverlayMode($element);
    }

    /**
     * Turn the row's single navigation into the responsive one that replaces
     * the hamburger and the dialog.
     *
     * The navigation takes core's overlay and the hamburger's look. Dialog
     * entries the row shows outside its items (a call-to-action link, say) go
     * into the overlay as well, hidden once the row is back to its wide layout.
     * Below the breakpoint the row is shown again, with the controls the dialog
     * lists hidden, so the page keeps one hamburger and one copy of each
     * control. Returns null when an overlay entry cannot be converted.
     *
     * @param array<string, mixed> $attrs
     * @param array<string, true> $itemLinks
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>, 2: string}|null The attributes, the overlay-only blocks, and the row marker.
     */
    public function foldedOverlayAttributes(DOMElement $row, CapturedMenuDialogFold $fold, array $attrs, array $itemLinks, PatternTreeConverter $converter, callable $createBlock, NavigationPatternContext $navigationContext, array &$fallbacks): ?array
    {
        $extras = array();
        foreach ( $fold->dialog->getElementsByTagName('a') as $anchor ) {
            if ( ! $anchor instanceof DOMElement
                || isset($itemLinks[CapturedMenuDialogFold::signature('link', CapturedMenuDialogFold::label($anchor), trim($anchor->getAttribute('href')))])
            ) {
                continue;
            }
            $block = $converter->element($anchor, $fallbacks, true);
            if ( ! is_array($block) || in_array((string) ( $block['blockName'] ?? '' ), array( '', 'core/html' ), true) ) {
                return null;
            }
            $extras[] = $this->withBlockClassName($block, self::MENU_FOLD_OVERLAY_ONLY_CLASS, $createBlock, $anchor);
        }

        $attrs['overlayMenu'] = 'mobile';
        // The source's dropdown buttons and its mobile accordions both open on
        // click; Core keeps overlay submenus collapsed until then only in click mode.
        $attrs['openSubmenusOnClick'] = true;
        $attrs = $this->withClassName($attrs, 'blocks-engine-native-responsive-navigation ' . self::MENU_FOLD_NAVIGATION_CLASS);
        $attrs = $this->withResponsiveToggleMarker($attrs, $row, $navigationContext);
        // The open overlay is the dialog's panel, so its paint comes from the dialog.
        $attrs = $this->withResponsiveOverlayMarker($attrs, $fold->dialog, $navigationContext);

        $boundary = $navigationContext->session()->navigationProjectionState()->currentCollapseBreakpoint($row);
        $below = null === $boundary || $boundary <= 600 ? 599 : (int) floor($boundary);
        $display = 'flex';
        $declaredDisplay = CssValueInspector::declared(SourceDeclarations::parse($navigationContext->resolvedStyle($row)), 'display');
        if ( in_array($declaredDisplay, array( 'flex', 'inline-flex', 'grid', 'block' ), true) ) {
            $display = $declaredDisplay;
        }
        $hostRule = '.wp-block-group.%s{display:' . $display . '!important}'
            . '.wp-block-group.%s>.' . self::MENU_FOLD_HIDE_CLASS . '{display:none!important}';
        $groupGap = $fold->group instanceof DOMElement
            ? trim((string) ( $this->resolvedNavigationSpacing($navigationContext->resolvedStyle($fold->group))['blockGap'] ?? '' ))
            : '';
        if ( '' !== $groupGap ) {
            $hostRule .= '.wp-block-group.%s{gap:' . $groupGap . '!important}';
        }
        if ( $fold->hamburgerLast ) {
            $hostRule .= '.wp-block-group.%s>.wp-block-navigation{order:99}';
        }
        $marker = 'blocks-engine-menu-fold-' . substr(hash('sha256', $below . $display . $groupGap . ( $fold->hamburgerLast ? 'last' : '' )), 0, 12);
        $host = '.wp-block-navigation.' . self::MENU_FOLD_NAVIGATION_CLASS;
        $rule = '@media(max-width:' . $below . 'px){' . str_replace('%s', $marker, $hostRule) . '}'
            . '@media(min-width:' . ( $below + 1 ) . 'px){.wp-block-group.' . $marker . ' .' . self::MENU_FOLD_OVERLAY_ONLY_CLASS . '{display:none!important}}'
            // The engine's list-navigation repairs lay items out as list items.
            // These items are the row's own dropdown entries, which Core already
            // lays out as flex items, so keep that.
            . $host . ' .wp-block-navigation-item{display:flex}'
            . $host . ' .wp-block-navigation-item__content{display:block}'
            // A header that blurs what is behind it becomes the containing block
            // for fixed descendants. While the overlay is open the header gives
            // that up so the overlay covers the screen the way Core draws it.
            . ':is(nav,header,div,section):has(' . $host . ' .wp-block-navigation__responsive-container.is-menu-open){backdrop-filter:none!important;-webkit-backdrop-filter:none!important;filter:none!important}';
        $navigationContext->session()->generatedSupportStylesheetState()->registerNativeNavigationOverlay($marker, $rule);

        return array( $attrs, $extras, $marker );
    }

    /**
     * Add a class to a block that is already built. The block is created again
     * from its own attributes, so the saved markup carries the class too.
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    public function withBlockClassName(array $block, string $className, callable $createBlock, DOMElement $source): array
    {
        $attrs = $this->withClassName(ArrayField::array($block, 'attrs'), $className);

        return $createBlock((string) $block['blockName'], $attrs, ArrayField::array($block, 'innerBlocks'), $source);
    }

    /**
     * Per-link colour support is retained in block attributes for diagnostics,
     * but core/navigation-link does not render it. Add a deterministic class to
     * the runtime item so engine-support CSS can address the generated anchor.
     *
     * @param array<int, array<string, mixed>> $links
     * @return array<int, array<string, mixed>>
     */
    public function markDirectNavigationLinkColors(array $links): array
    {
        foreach ( $links as &$link ) {
            $attrs = ArrayField::array($link, 'attrs');
            $color = trim((string) ($attrs['style']['color']['text'] ?? ''));
            if ( '' !== $color ) {
                $link['attrs'] = $this->withClassName(
                    $attrs,
                    self::DIRECT_NAVIGATION_LINK_COLOR_PREFIX . substr(hash('sha256', $color), 0, 12)
                );
            }
            if ( is_array($link['innerBlocks'] ?? null) ) {
                $link['innerBlocks'] = $this->markDirectNavigationLinkColors($link['innerBlocks']);
            }
        }
        unset($link);

        return $links;
    }

    /** @param array<string, mixed> $attrs @return array<string, mixed> */
    public function withClassName(array $attrs, string $className): array
    {
        $classes = SourceDom::tokens((string) ($attrs['className'] ?? '') . ' ' . $className);
        $attrs['className'] = implode(' ', array_values(array_unique(array_filter($classes))));
        return $attrs;
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withResponsiveToggleMarker(array $attrs, DOMElement $element, NavigationPatternContext $navigationContext): array
    {
        $marker = $navigationContext->projectedNavigation()?->responsiveNavigationToggleMarker($element) ?? '';
        if ( '' === $marker ) {
            return $attrs;
        }

        // The generated toggle-box host rule's selector requires this class
        // alongside `blocks-engine-native-responsive-navigation` (see
        // {@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ProjectedNavigationConverter::responsiveNavigationToggleMarker()}).
        // Without it the rule is dead CSS: present in the stylesheet but
        // matching nothing, regardless of whether the source menu itself was
        // list-based.
        $attrs = $this->withClassName($attrs, self::LIST_NAVIGATION_CLASS);
        if ( null === $this->discovery->navigationListSource($element) ) {
            $attrs = $this->withClassName($attrs, self::ANCHOR_ITEMS_NAVIGATION_CLASS);
        }
        $attrs = $navigationContext->projectedNavigation()?->withSourceOpener($attrs, $element) ?? $attrs;
        return $this->withClassName($attrs, $marker);
    }

    /**
     * Carry the source menu's collapsed-state paint onto Core's open overlay
     * (see {@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ProjectedNavigationConverter::responsiveNavigationOverlayMarker()}).
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withResponsiveOverlayMarker(array $attrs, DOMElement $element, NavigationPatternContext $navigationContext): array
    {
        $marker = $navigationContext->responsiveOverlayMarker($element);
        $attrs = array_replace_recursive($attrs, $navigationContext->projectedNavigation()?->responsiveNavigationOverlayAttributes($element) ?? array());

        return '' === $marker ? $attrs : $this->withClassName($attrs, $marker);
    }

    /** @param array<string, mixed> $attrs @return array<string, mixed> */
    public function withInlineNavigationDisplay(array $attrs, DOMElement $element, NavigationPatternContext $navigationContext): array
    {
        $display = CssValueInspector::declared(SourceDeclarations::parse($navigationContext->resolvedStyle($element)), 'display');
        if ( in_array($display, array( 'inline', 'inline-block', 'inline-flex' ), true) ) {
            return $this->withClassName($attrs, self::INLINE_NAVIGATION_CLASS);
        }

        return $attrs;
    }

    /**
     * Keep the band an authored menu item reserved once its wrappers collapse.
     *
     * core/navigation takes navigation-link children, so the wrapper chain each
     * source item sat inside cannot survive. In a mesh-authored menu that chain
     * is where the item's vertical placement lives: a repeater stamps one
     * template per row, and the designer's drag position inside the row cell
     * compiles to block-axis margins on those wrappers. Dropping them does not
     * cost padding, it costs the item's y coordinate, and the menu jumps to the
     * top of its landmark.
     *
     * Restate that band as padding on the host. A repeater guarantees the rows
     * are identical, so requiring every item to agree is a cheap way to refuse
     * the cases where the margins mean something else.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withCollapsedItemBand(array $attrs, DOMElement $element, NavigationPatternContext $navigationContext): array
    {
        $band = null;
        foreach ( $element->childNodes as $child ) {
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            if ( $this->discovery->isNavigationChromeElement($child) || $this->discovery->isSectionLabelElement($child) ) {
                continue;
            }

            $anchor = $this->discovery->primaryNavigationAnchor($child);
            // A directly authored anchor never had a wrapper chain to collapse.
            if ( ! $anchor instanceof DOMElement || $anchor->isSameNode($child) ) {
                return $attrs;
            }

            $itemBand = $this->collapsedChainBand($child, $anchor, $navigationContext);
            if ( null === $itemBand || ( null !== $band && $band !== $itemBand ) ) {
                return $attrs;
            }
            $band = $itemBand;
        }

        if ( null === $band || ( 0 >= $band['top'] && 0 >= $band['bottom'] ) ) {
            return $attrs;
        }

        // core/navigation supports blockGap and no padding, so the band cannot
        // ride on the block's own attributes. Project it onto the rendered host
        // instead, behind a marker that states the band it carries: two menus
        // that reserved the same band share one rule, and a menu that reserved
        // none is never reached.
        $top = max(0, $band['top']);
        $bottom = max(0, $band['bottom']);
        $marker = 'blocks-engine-navigation-band-t' . $top . '-b' . $bottom;
        $declarations = array();
        foreach ( array( 'top' => $top, 'bottom' => $bottom ) as $side => $value ) {
            if ( 0 < $value ) {
                $declarations[] = 'padding-' . $side . ':' . $value . 'px';
            }
        }

        $navigationContext->sourceTargetProjection()?->record(
            SourceDom::elementSelector($element),
            '.wp-block-navigation.' . $marker,
            implode(';', $declarations)
        );

        return $this->withClassName($attrs, $marker);
    }

    /**
     * Sum the block-axis margins the collapse discards between an item and its
     * anchor.
     *
     * @return array{top: int, bottom: int}|null
     */
    private function collapsedChainBand(DOMElement $item, DOMElement $anchor, NavigationPatternContext $navigationContext): ?array
    {
        $top = 0;
        $bottom = 0;
        for ( $node = $item; $node instanceof DOMElement && ! $node->isSameNode($anchor); ) {
            // Native list items survive as core/navigation-item hosts. Their
            // margins are projected there, not discarded with the wrappers.
            $margins = 'li' === strtolower($node->tagName)
                ? array('top' => 0, 'bottom' => 0)
                : self::blockAxisMargins($navigationContext->resolvedStyle($node));
            if ( null === $margins ) {
                return null;
            }
            $top += $margins['top'];
            $bottom += $margins['bottom'];

            $next = null;
            foreach ( $node->childNodes as $candidate ) {
                if ( $candidate instanceof DOMElement && ( $candidate->isSameNode($anchor) || $this->discovery->containsNode($candidate, $anchor) ) ) {
                    $next = $candidate;
                    break;
                }
            }
            if ( ! $next instanceof DOMElement ) {
                return null;
            }
            $node = $next;
        }

        return array( 'top' => $top, 'bottom' => $bottom );
    }

    /**
     * Resolve the block-axis margins a declaration block sets, shorthand
     * included. A band this cannot state in pixels is not one to restate at
     * all, so an unsupported length answers null rather than zero.
     *
     * @return array{top: int, bottom: int}|null
     */
    private static function blockAxisMargins(string $style): ?array
    {
        $top = 0;
        $bottom = 0;
        $pixels = static function (string $value): ?int {
            $value = trim($value);
            if ( '0' === $value ) {
                return 0;
            }
            return preg_match('/^(-?[0-9]*\.?[0-9]+)px$/i', $value, $match) ? (int) round((float) $match[1]) : null;
        };

        foreach ( CssRuleAnalyzer::declarationList($style) as [ 'name' => $property, 'value' => $value ] ) {
            $value = trim(preg_replace('/!important\s*$/i', '', $value) ?? $value);

            if ( 'margin-top' === $property || 'margin-bottom' === $property ) {
                $resolved = $pixels($value);
                if ( null === $resolved ) {
                    return null;
                }
                if ( 'margin-top' === $property ) {
                    $top = $resolved;
                    continue;
                }
                $bottom = $resolved;
                continue;
            }

            if ( 'margin' !== $property ) {
                continue;
            }

            $sides = preg_split('/\s+/', $value) ?: array();
            if ( array() === $sides || 4 < count($sides) ) {
                return null;
            }
            $resolvedTop = $pixels($sides[0]);
            $resolvedBottom = $pixels(3 <= count($sides) ? $sides[2] : $sides[0]);
            if ( null === $resolvedTop || null === $resolvedBottom ) {
                return null;
            }
            $top = $resolvedTop;
            $bottom = $resolvedBottom;
        }

        return array( 'top' => $top, 'bottom' => $bottom );
    }

    /** @param array<string, mixed> $attrs @return array<string, mixed> */
    public function withResolvedNonFlexNavigationLayout(array $attrs, DOMElement $element, NavigationPatternContext $navigationContext): array
    {
        if ( is_array($attrs['layout'] ?? null) ) {
            return $attrs;
        }

        $display = strtolower(trim($navigationContext->styleResolver()->conditionalStyle()->resolvedConditionalDisplay($element)));

        if ( '' !== $display && ! in_array($display, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) ) {
            // core/navigation defaults to flex when layout is omitted. Core maps
            // the explicit default layout to is-layout-flow at render time.
            $attrs['layout'] = array( 'type' => 'default' );
        }

        return $attrs;
    }

    /**
     * Carry a source list that stacks block items onto core's stacked layout.
     *
     * An in-flow list navigation renders its generated list as
     * `display:contents`, so the items lay out in the navigation host. With no
     * layout the host is core's flex row, and items the source stacked full
     * width shrink to their min-width instead. When neither the host nor its
     * list declares a display, resolve their UA block defaults; the items prove
     * the stack when the cascade (including UA defaults) gives every one a block-level display
     * (ranked by specificity: `.menu>ul li{display:block}` beats a later
     * `.item{display:flex}`, as it does in the browser). Floated
     * block items still need flow: a flex row ignores the float that the
     * projected item rule carries. UA-only floated items keep the existing
     * horizontal output rather than being mistaken for a stack. An explicitly
     * block-displayed list uses a vertical, non-wrapping flex layout because its
     * list-box projection maps the authored display onto the native flex root.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withStackedBlockListLayout(array $attrs, DOMElement $host, ?DOMElement $list, NavigationPatternContext $navigationContext): array
    {
        if ( ! $list instanceof DOMElement || is_array($attrs['layout'] ?? null)
            || ! in_array($navigationContext->cascadeDisplay($host, true), array( 'block', 'flow-root' ), true)
            || ! in_array($navigationContext->cascadeDisplay($list, true), array( 'block', 'flow-root' ), true)
        ) {
            return $attrs;
        }

        $items = 0;
        $floated = false;
        foreach ( $list->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || 'li' !== strtolower($child->tagName) ) {
                continue;
            }
            $floated = $floated || $navigationContext->isFloated($child);
            $itemDisplay = $navigationContext->cascadeDisplay($child);
            if ( '' === $itemDisplay && $navigationContext->isFloated($child) ) {
                return $attrs;
            }
            if ( ! in_array($navigationContext->cascadeDisplay($child, true), array( 'block', 'list-item', 'flow-root' ), true) ) {
                return $attrs;
            }
            ++$items;
        }

        if ( 0 < $items ) {
            // The list-box projector maps authored block display to flex.
            // Keep that box vertical; floated items still require flow.
            $attrs['layout'] = ! $floated && in_array($navigationContext->cascadeDisplay($list), array( 'block', 'flow-root' ), true)
                ? array( 'type' => 'flex', 'orientation' => 'vertical', 'flexWrap' => 'nowrap' )
                : array( 'type' => 'default' );
        }

        return $attrs;
    }

    /**
     * Carry a source menu whose cascade stacks its items in a column onto
     * core/navigation's vertical orientation.
     *
     * Without an explicit orientation the generated container renders core's
     * row default, so a `flex flex-col` menu — Tailwind columns, sidebar
     * stacks, footer link columns — comes out side by side, and column rules
     * replayed around core's row markup center the items instead. The source
     * cross-axis alignment travels as `justifyContent`: in a vertical flex
     * layout core reads `justifyContent` as the horizontal alignment, so the
     * stretch default (and an explicit flex-start) is `left`, flex-end is
     * `right`, and center stays `center`.
     *
     * @param array<string, mixed> $attrs @return array<string, mixed>
     */
    public function withResolvedVerticalNavigationOrientation(array $attrs, DOMElement $element, NavigationPatternContext $navigationContext): array
    {
        if ( is_array($attrs['layout'] ?? null) ) {
            return $attrs;
        }

        $style = $navigationContext->resolvedStyle($element);
        if ( ! CssValueInspector::isFlexColumn(SourceDeclarations::parse($style)) ) {
            return $attrs;
        }

        $attrs['layout'] = array(
            'type' => 'flex',
            'orientation' => 'vertical',
            'justifyContent' => $this->verticalNavigationJustification($style),
        );
        $marker = 'blocks-engine-navigation-direction-' . substr(hash('sha256', SourceDom::elementSelector($element)), 0, 12);
        $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' ' . $marker);
        $navigationContext->projectNavigationDirection($element, $marker);

        return $attrs;
    }

    /**
     * A source flex row wraps only when the author says so: `flex-wrap`'s
     * initial value is `nowrap`. core/navigation instead defaults its row to
     * `wrap` (`--navigation-layout-wrap`), so where the row runs out of room
     * (a tablet header) whole items drop to a second line and the bar grows,
     * while the source kept one line and let each item's label wrap inside
     * it. Carry a row that never wraps at any viewport as core's native
     * `flexWrap` layout, by the same rule as a source row group
     * (InlineGeometry::withRowNoWrap()). Every lowering that emits a
     * horizontal core/navigation asks this: the list navigation, the brand
     * carrier and a menu row beside its controls (#7880). A layout already
     * chosen (vertical, stacked or flow) is left alone.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withNoWrapNavigationRow(array $attrs, DOMElement $element, ?DOMElement $list, NavigationPatternContext $navigationContext): array
    {
        if ( is_array($attrs['layout'] ?? null) ) {
            return $attrs;
        }

        // The row that holds the items decides: an outer flex wrapper around a
        // wrapping list must not impose its own (default) nowrap (#3814).
        $row      = $list ?? $element;
        $declared = $navigationContext->styleResolver()->conditionalStyle()->authorDeclaredValuesAtAnyViewport($row, array( 'display', 'flex-direction', 'flex-wrap', 'flex-flow' ));
        $display  = array_map(static fn (string $value): string => trim(CssValueInspector::comparable($value)), $declared['display'] ?? array());
        if ( array() === array_intersect($display, array( 'flex', 'inline-flex' )) ) {
            return $attrs;
        }
        foreach ( array( 'flex-direction', 'flex-wrap', 'flex-flow' ) as $property ) {
            foreach ( $declared[$property] ?? array() as $value ) {
                if ( CssValueInspector::mayWrapOrStackFlexRow((string) $value) ) {
                    return $attrs;
                }
            }
        }
        $attrs['layout'] = array( 'type' => 'flex', 'flexWrap' => 'nowrap' );

        return $attrs;
    }

    /**
     * Whether the source list lays out its items as a horizontal row.
     *
     * A `ul`/`ol` holds its items as `li`s. A landmark without a list (a
     * `<nav>` of `<div>` items) holds them as
     * its direct element children, which form the same inline row when each
     * is inline or inline-block.
     */
    public function isResolvedNavigationRow(DOMElement $list, NavigationPatternContext $navigationContext): bool
    {
        $conditionalStyle = $navigationContext->styleResolver()->conditionalStyle();
        if ( in_array($conditionalStyle->resolvedConditionalDisplay($list), array( 'flex', 'inline-flex' ), true) ) {
            return ! in_array(CssValueInspector::declared(SourceDeclarations::parse($navigationContext->resolvedStyle($list)), 'flex-direction'), array( 'column', 'column-reverse' ), true);
        }

        $isList = in_array(strtolower($list->tagName), array( 'ul', 'ol' ), true);
        $items = 0;
        foreach ( $list->childNodes as $child ) {
            if ( ! $child instanceof DOMElement || ( $isList && 'li' !== strtolower($child->tagName) ) ) {
                continue;
            }
            $display = $conditionalStyle->resolvedConditionalDisplay($child);
            if ( 'none' === $display ) {
                continue;
            }
            if ( ! in_array($display, array( 'inline', 'inline-block' ), true) ) {
                return false;
            }
            ++$items;
        }

        return 0 < $items;
    }

    /** The source column's cross-axis alignment, in core's vertical-flex vocabulary. */
    private function verticalNavigationJustification(string $style): string
    {
        $value = CssValueInspector::declared(SourceDeclarations::parse($style), 'align-items');
        if ( '' !== $value ) {
            if ( str_contains($value, 'flex-end') || preg_match('/(?:^|\s|,)(?:end|self-end)(?:\s|$|,)/', $value) ) {
                return 'right';
            }
            if ( str_contains($value, 'center') ) {
                return 'center';
            }
        }

        return 'left';
    }

    /**
     * Carry a source list's item packing onto core/navigation.
     *
     * A block list of inline items packs with `text-align`; a row flex list
     * packs with `justify-content`. The generated container is a flex row
     * whose default is flex-start, so that declaration has to be restated as
     * `layout.justifyContent` or the items start at the container's leading
     * edge. The generated list also inherits an ancestor column and wraps, so
     * the same packing is projected onto the container. A column flex list
     * keeps the cross-axis value the vertical orientation path already recorded.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withResolvedListPackingJustification(array $attrs, DOMElement $list, NavigationPatternContext $navigationContext): array
    {
        $style = $navigationContext->resolvedStyle($list);
        if ( ! in_array($navigationContext->styleResolver()->conditionalStyle()->resolvedConditionalDisplay($list), array( 'flex', 'inline-flex' ), true)
            && $this->isResolvedNavigationRow($list, $navigationContext) ) {
            $alignment = $navigationContext->inheritedListPackingAlignment($list, $attrs);
            $justification = $this->listPackingJustification('text-align:' . $alignment);
            if ( '' !== $justification ) {
                $attrs['layout'] = array_merge($attrs['layout'] ?? array( 'type' => 'flex' ), array( 'justifyContent' => $justification ));
            }

            return $attrs;
        }
        $justification = $this->listPackingJustification($style);
        if ( '' === $justification ) {
            return $attrs;
        }

        $layout = ArrayField::array($attrs, 'layout');
        $layout['justifyContent'] = $justification;
        if ( ! isset($layout['type']) ) {
            $layout['type'] = 'flex';
        }
        $attrs['layout'] = $layout;
        $justify = match ( $justification ) {
            'right' => 'flex-end',
            'center' => 'center',
            'space-between' => 'space-between',
            default => '',
        };
        if ( '' !== $justify ) {
            $scope = CssIdent::compoundClassSelector($this->authorClassNames(SourceDom::attr($list, 'class')));
            if ( '' === $scope ) {
                $id = trim(SourceDom::attr($list, 'id'));
                $scope = 1 === preg_match('/^[A-Za-z][A-Za-z0-9_.:-]*$/D', $id) ? '#' . CssIdent::escape($id) : '';
            }
            if ( '' !== $scope ) {
                $declarations = 'flex-direction:row!important;justify-content:' . $justify . '!important';
                if ( 'nowrap' === CssValueInspector::declared(SourceDeclarations::parse($style), 'white-space') ) {
                    $declarations .= ';flex-wrap:nowrap!important';
                }
                $navigationContext->sourceTargetProjection()?->record(
                    SourceDom::elementSelector($list),
                    '.wp-block-navigation.blocks-engine-list-navigation' . $scope . '>.wp-block-navigation__container',
                    $declarations
                );
            }
        }

        return $attrs;
    }

    /**
     * Preserve the source's inline formatting context instead of approximating
     * a collapsible space with a fixed gap. The browser sizes and wraps the
     * space using the list's own typography, including at breakpoints.
     *
     * @param array<string, mixed> $attrs
     * @param list<array<string, mixed>> $links
     * @param list<DOMElement> $items
     */
    public function projectInlineListFlow(array &$attrs, array &$links, DOMElement $list, array $items, NavigationPatternContext $context): bool
    {
        if ( 'default' !== ($attrs['layout']['type'] ?? 'default')
            || ! in_array($context->cascadeDisplay($list, true), array( 'block', 'flow-root' ), true)
            || count($links) !== count($items) || count($items) < 2 ) {
            return false;
        }

        $styles = $context->styleResolver();
        $typography = $styles->typography();
        if ( 'center' !== strtolower($typography->authoredInheritedPropertyWinner($list, 'text-align')) ) {
            return false;
        }
        // Only collapse a text run when the list itself would do so.
        foreach ( array_merge(array( array() ), $styles->conditionalStyle()->inheritedBoxMediaConditions($list)) as $conditions ) {
            $whitespace = $typography->conditionedInheritedPropertyOrigin($list, 'white-space', $conditions)['value'];
            $collapse = $typography->conditionedInheritedPropertyOrigin($list, 'white-space-collapse', $conditions)['value'];
            if ( ! in_array(strtolower($whitespace), array( '', 'normal', 'nowrap' ), true)
                || ! in_array(strtolower($collapse), array( '', 'collapse' ), true) ) {
                return false;
            }
        }
        $conditional = $styles->conditionalStyle();
        foreach ( $conditional->authorDeclaredValuesAtAnyViewport($list, array( 'display' ))['display'] ?? array() as $display ) {
            if ( ! in_array(CssValueInspector::withoutImportant($display), array( 'block', 'flow-root', 'none' ), true) ) {
                return false;
            }
        }
        $boundaries = array();
        foreach ( $items as $index => $item ) {
            if ( ! $item->parentNode?->isSameNode($list) || 'li' !== strtolower($item->tagName)
                || ! in_array($links[$index]['blockName'] ?? '', array( 'core/navigation-link', 'core/navigation-submenu' ), true)
                || ! in_array($conditional->resolvedConditionalDisplay($item), array( 'inline-block', 'none' ), true)
                || $context->isFloated($item) || $context->isOutOfFlow($item) ) {
                return false;
            }
            foreach ( $conditional->authorDeclaredValuesAtAnyViewport($item, array( 'display' ))['display'] ?? array() as $display ) {
                if ( ! in_array(CssValueInspector::withoutImportant($display), array( 'inline-block', 'none' ), true) ) {
                    return false;
                }
            }
            if ( ! isset($items[$index + 1]) ) {
                break;
            }
            for ( $node = $item->nextSibling; null !== $node && ! $node->isSameNode($items[$index + 1]); $node = $node->nextSibling ) {
                if ( XML_TEXT_NODE === $node->nodeType && 1 === preg_match('/^[\x09\x0a\x0c\x0d\x20]+$/D', $node->textContent ?? '') ) {
                    $boundaries[] = $index;
                    break;
                }
            }
        }
        if ( array() === $boundaries ) {
            return false;
        }

        foreach ( $boundaries as $index ) {
            $links[$index]['attrs'] = $this->withClassName($links[$index]['attrs'] ?? array(), 'blocks-engine-navigation-space-after');
        }
        $attrs = $this->withClassName($attrs, 'blocks-engine-navigation-inline-flow');
        $context->session()->authorSelectorProjectionState()->markInlineFlowNavigationList($list->getNodePath() ?? '');
        $context->inheritedListPackingAlignment($list, $attrs, true);
        return true;
    }

    private function listPackingJustification(string $style): string
    {
        $declarations = SourceDeclarations::parse($style);
        if ( CssValueInspector::isFlexColumn($declarations) ) {
            return '';
        }

        $declared = CssValueInspector::declared($declarations, isset($declarations['justify-content']) ? 'justify-content' : 'text-align');
        if ( '' === $declared ) {
            return '';
        }
        if ( str_contains($declared, 'space-between') ) {
            return 'space-between';
        }
        if ( str_contains($declared, 'flex-end') || 1 === preg_match('/(?:^|[\s,])(?:right|end)(?:[\s,]|$)/', $declared) ) {
            return 'right';
        }
        if ( str_contains($declared, 'center') ) {
            return 'center';
        }

        return '';
    }

    public function resolvedStyleDeclaresFamily(string $style, string $family): bool
    {
        $property = match ( $family ) {
            'margin' => 'margin(?:-(?:top|right|bottom|left|inline|inline-start|inline-end|block|block-start|block-end))?',
            'padding' => 'padding(?:-(?:top|right|bottom|left|inline|inline-start|inline-end|block|block-start|block-end))?',
            'clip' => 'clip(?:-path)?',
            default => preg_quote($family, '/'),
        };

        foreach ( CssRuleAnalyzer::declarationList($style) as [ 'name' => $name ] ) {
            if ( 1 === preg_match('/^' . $property . '$/D', $name) ) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function resolvedNavigationSpacing(string $style): array
    {
        $declarations = array();
        foreach ( CssRuleAnalyzer::declarationList($style) as [ 'name' => $property, 'value' => $value ] ) {
            if ( '' === $property || '' === $value || CssPropertyName::startsLikeNumber($property) ) {
                continue;
            }
            $declarations[$property] = $value;
        }

        $mapped = ( new StyleAttributeMapper() )->map($declarations);
        $styleObject = ArrayField::array($mapped, 'style');
        return ArrayField::array($styleObject, 'spacing');
    }

    public function hasDirectNavigationBoxCollision(string $landmarkStyle, string $clusterStyle): bool
    {
        // Enter this compatibility path only when replacing a plain div with a
        // nested nav duplicates the landmark's complete centered box. Partial
        // box ownership is not enough evidence that resetting the generated
        // host preserves the source element's authored layout.
        foreach ( array( 'margin', 'padding', 'max-width' ) as $family ) {
            if ( ! $this->resolvedStyleDeclaresFamily($landmarkStyle, $family)
                || $this->resolvedStyleDeclaresFamily($clusterStyle, $family)
            ) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function nestedLabeledNavigationAttributes(DOMElement $element, callable $presentationAttributes): array
    {
        $attrs = $this->navigationContainerAttributes($element, $presentationAttributes);
        $blockGap = (string) ($attrs['style']['spacing']['blockGap'] ?? '');
        return '' === $blockGap ? array() : array(
            'style' => array( 'spacing' => array( 'blockGap' => $blockGap ) ),
        );
    }

    /**
     * Core navigation links render text styles from their parent block context.
     * Promote a strict-majority colour so current/CTA exceptions do not erase
     * the menu default. Typography still requires unanimity; genuinely mixed
     * menus retain their companion CSS rather than receiving a false uniform
     * native style.
     *
     * core/navigation-link has no colour support, so a link's resolved
     * resting colour lives in its marker class by now; `$styles` reads it
     * back from there ({@see self::navigationOwnedLinkColor()}).
     *
     * @param array<int, array<string, mixed>> $links
     * @return array<string, mixed>
     */
    public function commonNavigationLinkTextAttributes(array $links, ?GeneratedSupportStylesheetState $styles = null): array
    {
        $first = $links[0]['attrs'] ?? array();
        if ( ! is_array($first) ) {
            return array();
        }

        $attrs = array();
        foreach ( array( 'textColor' ) as $name ) {
            $value = $this->strictMajorityNavigationLinkString($links, static fn (array $linkAttrs): mixed => $linkAttrs[ $name ] ?? null);
            if ( null !== $value ) {
                $attrs[ $name ] = $value;
            }
        }

        $customTextColor = $this->strictMajorityNavigationLinkString($links, static fn (array $linkAttrs): mixed => $linkAttrs['style']['color']['text'] ?? null);
        if ( null === $customTextColor && ! isset($attrs['textColor']) && null !== $styles ) {
            $customTextColor = $this->navigationOwnedLinkColor($links, $styles);
        }
        if ( null !== $customTextColor ) {
            $attrs['customTextColor'] = $customTextColor;
        }

        $typography = is_array($first['style']['typography'] ?? null) ? $first['style']['typography'] : array();
        foreach ( $typography as $name => $value ) {
            if ( $this->allNavigationLinksShare($links, static fn (array $linkAttrs): mixed => $linkAttrs['style']['typography'][ $name ] ?? null, $value) ) {
                $attrs['style']['typography'][ $name ] = $value;
            }
        }

        return $attrs;
    }

    /**
     * The resting colour a menu's links share, read from their colour marker
     * classes, for the navigation to own natively. Every item must be a plain
     * link that rests at its own colour: core paints a navigation's submenus,
     * and the links that only inherit, from its text colour, so owning one
     * there would recolour them. A route-current item painted only by its
     * state colour stays out of it, as it does for the menu's default
     * ({@see self::defaultNavigationTextColorClass()}).
     *
     * @param array<int, array<string, mixed>> $links
     */
    private function navigationOwnedLinkColor(array $links, GeneratedSupportStylesheetState $styles): ?string
    {
        foreach ( $this->restingColorVoters($links) as $link ) {
            if ( 'core/navigation-link' !== ($link['blockName'] ?? null) || null === $this->restingNavigationLinkColorClass(ArrayField::array($link, 'attrs')) ) {
                return null;
            }
        }
        $className = $this->defaultNavigationTextColorClass($links);
        $color = '' === $className ? '' : trim($styles->navigationLinkColor($className));

        return '' === $color || 'inherit' === strtolower($color) ? null : $color;
    }

    /** @param array<string, mixed> $linkAttrs */
    private function restingNavigationLinkColorClass(array $linkAttrs): ?string
    {
        foreach ( SourceDom::tokens((string) ($linkAttrs['className'] ?? '')) as $className ) {
            if ( str_starts_with($className, NavigationItemExtractor::LINK_COLOR_CLASS_PREFIX)
                && ! str_starts_with($className, NavigationItemExtractor::LINK_COLOR_STATE_CLASS_PREFIX)
            ) {
                return $className;
            }
        }

        return null;
    }

    /**
     * A menu can author one default colour plus exceptional current/CTA items.
     * Core renders link colour from the parent navigation context, so requiring
     * unanimity drops that default whenever an exception exists. Carry a value
     * only when it is an unambiguous strict majority across every link; ties and
     * genuinely mixed menus retain their per-link companion CSS without an
     * invented parent colour.
     *
     * @param array<int, array<string, mixed>> $links
     */
    private function strictMajorityNavigationLinkString(array $links, callable $value): ?string
    {
        $counts = array();
        $values = array();
        foreach ( $links as $link ) {
            $linkAttrs = ArrayField::array($link, 'attrs');
            $candidate = $value($linkAttrs);
            if ( ! is_string($candidate) || '' === trim($candidate) ) {
                continue;
            }

            // Prefix with length so a numeric-looking string remains a string
            // key instead of PHP coercing it to an integer array key.
            $key = strlen($candidate) . ':' . $candidate;
            $counts[ $key ] = ($counts[ $key ] ?? 0) + 1;
            $values[ $key ] = $candidate;
        }

        $threshold = count($links) / 2;
        foreach ( $counts as $key => $count ) {
            if ( $count > $threshold ) {
                return $values[ $key ];
            }
        }

        return null;
    }

    /**
     * Scope the items' link-colour rules to this navigation: the resting colour
     * of an overlay menu or of a menu that owns it as its text colour, and the
     * current item's colour.
     *
     * @param array<string, mixed> $navigationAttrs
     * @param array<int, array<string, mixed>> $links
     * @return array<string, mixed>
     */
    public function withNavigationLinkColorClasses(array $navigationAttrs, array $links): array
    {
        $classes = array(
            'mobile' === ($navigationAttrs['overlayMenu'] ?? '') || isset($navigationAttrs['customTextColor']) ? $this->defaultNavigationTextColorClass($links) : '',
            $this->currentNavigationTextColorClass($links),
        );
        foreach ( array_filter($classes) as $className ) {
            $navigationAttrs = $this->withClassName($navigationAttrs, $className);
        }

        return $navigationAttrs;
    }

    /** @param array<int, array<string, mixed>> $links */
    private function defaultNavigationTextColorClass(array $links): string
    {
        return $this->strictMajorityNavigationLinkString(
            $this->restingColorVoters($links),
            fn (array $attrs): ?string => $this->restingNavigationLinkColorClass($attrs)
        ) ?? '';
    }

    /**
     * A route-current item that carries only its state colour, or no resting
     * colour at all, says nothing about the resting colour, and exists on some
     * routes only. Leaving it out of the vote keeps the shared menu's default
     * route-independent.
     *
     * @param array<int, array<string, mixed>> $links
     * @return list<array<string, mixed>>
     */
    private function restingColorVoters(array $links): array
    {
        return array_values(array_filter($links, function (array $link): bool {
            $attrs = ArrayField::array($link, 'attrs');
            $classes = SourceDom::tokens((string) ($attrs['className'] ?? ''));

            return null !== $this->restingNavigationLinkColorClass($attrs)
                || (! in_array('blocks-engine-current-navigation-item', $classes, true)
                    && array() === array_filter($classes, static fn (string $className): bool => str_starts_with($className, NavigationItemExtractor::CURRENT_COLOR_CLASS_PREFIX)));
        }));
    }

    /** @param array<int, array<string, mixed>> $links */
    private function allNavigationLinksShare(array $links, callable $value, mixed $expected): bool
    {
        foreach ( $links as $link ) {
            $linkAttrs = ArrayField::array($link, 'attrs');
            if ( $value($linkAttrs) !== $expected ) {
                return false;
            }
        }

        return true;
    }

    /**
     * core/navigation draws its own submenu indicator (showSubmenuIcon
     * defaults true) after each submenu's content, and the source decides
     * whether one belongs. When a source submenu toggle paints its own
     * indicator (a generated caret on the toggle), the import reproduces that
     * indicator on core's content, and core's icon becomes a second one that
     * wraps beside, or below, the toggle's box. A parent that paints no
     * indicator at all and carries no disclosure control — its submenu opens
     * on hover/focus — gives core's icon nothing to stand in for, so the
     * default would draw a chevron the source never had.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withSourceSubmenuIndicator(array $attrs, DOMElement $source, NavigationPatternContext $navigationContext): array
    {
        // Every label is its submenu's toggle button and paints no indicator:
        // core's click mode renders that focusable label button, and the
        // stylesheet hides core's decorative icon and restates the hover reveal.
        if ( ! isset($attrs['openSubmenusOnClick']) && $navigationContext->labelTogglesEverySubmenuWithin($source) ) {
            $attrs['openSubmenusOnClick'] = true;
            return $this->withClassName($attrs, NavigationPatternContext::LABEL_TOGGLE_SUBMENUS_CLASS);
        }
        if ( ( $navigationContext->hasSubmenuToggleIndicatorWithin($source)
                || $navigationContext->hasUnindicatedSubmenuParentWithin($source) ) ) {
            $attrs['showSubmenuIcon'] = false;
        }
        return $attrs;
    }

    public function projectBlockListDisplay(DOMElement $listSource, NavigationPatternContext $navigationContext, bool $preserveSemanticBlockStack = false): void
    {
        $display = strtolower(trim($navigationContext->styleResolver()->conditionalStyle()->resolvedConditionalDisplay($listSource)));
        if ( ! $preserveSemanticBlockStack && in_array($display, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) ) {
            return;
        }

        // Core starts the generated list as flex. A source list without a
        // flex/grid declaration is a block stack by HTML semantics, so restore
        // that layout only on the top-level native list. Nested submenu
        // containers remain under Core's interaction ownership.
        $navigationContext->sourceTargetProjection()?->record(
            SourceDom::elementSelector($listSource),
            '.wp-block-navigation.blocks-engine-list-navigation>.wp-block-navigation__responsive-container>.wp-block-navigation__responsive-container-content>.wp-block-navigation__container',
            'display:block!important'
        );
    }

    /**
     * Classes already carried by the block that a stylesheet can target.
     *
     * Engine markers are excluded: a generated selector should hang off the
     * source's own identity, not off vocabulary this engine invented.
     *
     * @return array<int, string>
     */
    public function authorClassNames(string $className): array
    {
        return array_values(array_filter(
            $this->carriedClassNames($className),
            static fn (string $candidate): bool => ! str_starts_with($candidate, 'blocks-engine-')
        ));
    }

    /**
     * Classes that key generated presentation for a created navigation.
     *
     * The source's own classes when they identify the imported navigation. A
     * class-less source, or one carrying only core-shaped classes (a
     * WordPress-sourced `wp-block-navigation has-*-color` nav), is reached
     * through the engine's markers, which join the className as the block is
     * created; a reset keyed on core classes alone would also reach navigation
     * blocks an owner adds after import.
     *
     * @param array<int, string>   $sourceClasses
     * @param array<string, mixed> $navigation The created core/navigation block.
     * @return array<int, string>
     */
    public function scopedNavigationClasses(array $sourceClasses, array $navigation): array
    {
        if ( array() !== $sourceClasses && ( new CoreSelectorScoping() )->selectorIsScoped(CssIdent::compoundClassSelector($sourceClasses)) ) {
            return $sourceClasses;
        }

        return $this->carriedClassNames((string) ($navigation['attrs']['className'] ?? ''));
    }

    /**
     * Every bounded class the block carries, engine markers included: the set
     * WordPress copies onto core/navigation's inner container list.
     *
     * @return array<int, string>
     */
    private function carriedClassNames(string $className): array
    {
        $classes = SourceDom::tokens($className);

        return array_values(array_filter($classes, SourceDom::isBoundedClassToken(...)));
    }

    /** @param array<int, array<string, mixed>> $links */
    private function currentNavigationTextColorClass(array $links): string
    {
        $colors = array();
        $collect = static function (array $items) use (&$collect, &$colors): void {
            foreach ( $items as $link ) {
                $attrs = ArrayField::array($link, 'attrs');
                $className = (string) ($attrs['className'] ?? '');
                if ( str_contains($className, 'blocks-engine-current-navigation-item')
                    && preg_match('/(?:^|\s)(' . preg_quote(NavigationItemExtractor::CURRENT_COLOR_CLASS_PREFIX, '/') . '[a-f0-9]{64})(?:\s|$)/', $className, $match)
                ) {
                    $colors[$match[1]] = true;
                }

                $collect(ArrayField::array($link, 'innerBlocks'));
            }
        };
        $collect($links);

        if ( 1 !== count($colors) ) {
            return '';
        }

        return (string) array_key_first($colors);
    }

    /**
     * Whether the element sits inside a hidden panel that an opener outside it
     * reveals, for a menu that stays collapsed at every width. A collapse
     * panel shown inline on desktop (a Bootstrap `.navbar-collapse`) is the
     * navigation's own box instead.
     */
    private function isHiddenPanelBehind(DOMElement $element, DOMElement $toggle, NavigationPatternContext $context): bool
    {
        // A menu kept open inside its own source panel (overlay "never") still
        // renders that panel as a shell around the navigation.
        if ( $this->discovery->containsNode($element, $toggle) || 'never' === $this->overlayMenu($element, $context)
            || 'always' !== ($context->session()->navigationProjectionState()->model($element)?->projectedOverlayModes[$toggle->getNodePath()] ?? 'never') ) {
            return false;
        }
        for ( $node = $element; $node instanceof DOMElement && ! $this->discovery->containsNode($node, $toggle); $node = $node->parentNode ) {
            if ( $node->hasAttribute('hidden') || $context->isHiddenAtReferenceViewport($node) ) {
                return true;
            }
        }

        return false;
    }

    public function navigationContainerAttributes(DOMElement $element, callable $presentationAttributes, ?NavigationPatternContext $navigationContext = null): array
    {
        $attrs = $this->withoutCoreNavigationClasses($presentationAttributes($element));
        $toggle = null === $navigationContext?->toggleSuppressor() ? null : $navigationContext->session()->navigationProjectionState()->currentToggle($element)?->opener;
        if ( $toggle instanceof DOMElement && null !== $navigationContext && $this->isHiddenPanelBehind($element, $toggle, $navigationContext) ) {
            // The element is the hidden panel an outside opener reveals: the
            // navigation root renders that opener, so the panel's resting box
            // belongs to Core's responsive container.
            $attrs['metadata']['blocksEngineNavigationContainer']['className'] = SourceDom::mergeClassNames(
                (string) ($attrs['metadata']['blocksEngineNavigationContainer']['className'] ?? ''),
                (string) ($attrs['className'] ?? '')
            );
            $attrs['metadata']['blocksEngineNavigationContainer']['ownsSource'] = true;
            unset($attrs['className']);
        }
        $list = $this->discovery->navigationListSource($element);
        if ( $list instanceof DOMElement ) {
            $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' ' . self::LIST_NAVIGATION_CLASS);
        }
        if ( '' !== (string) ($attrs['style']['spacing']['blockGap'] ?? '') ) {
            return $this->withEmptySiblingNavigationSpacing($attrs, $list, $navigationContext);
        }

        if ( $list instanceof DOMElement && ! $list->isSameNode($element) ) {
            $listAttrs = $this->withoutCoreNavigationClasses($presentationAttributes($list));
            $listClasses = trim((string) ($listAttrs['className'] ?? ''));
            foreach ( array_reverse($this->discovery->toggledPanelListWrappers($element, $navigationContext)) as $wrapper ) {
                $listClasses = SourceDom::mergeClassNames(trim((string) ($this->withoutCoreNavigationClasses($presentationAttributes($wrapper))['className'] ?? '')), $listClasses);
            }
            if ( '' !== $listClasses ) {
                if ( true === ($attrs['metadata']['blocksEngineNavigationContainer']['ownsSource'] ?? false) ) {
                    // The list renders inside that panel, so its classes follow it.
                    $attrs['metadata']['blocksEngineNavigationContainer']['className'] = SourceDom::mergeClassNames(
                        (string) ($attrs['metadata']['blocksEngineNavigationContainer']['className'] ?? ''),
                        $listClasses,
                        implode(' ', $navigationContext?->sourcePresentationMarkers($list) ?? array())
                    );
                } else {
                    $attrs['className'] = implode(' ', array_values(array_unique(array_filter(SourceDom::tokens((string) ($attrs['className'] ?? '') . ' ' . $listClasses)))));
                }
            }

            $listGap = (string) ($listAttrs['style']['spacing']['blockGap'] ?? '');
            if ( '' !== $listGap ) {
                $attrs['style']['spacing']['blockGap'] = $listGap;
            }
        }

        if ( $list instanceof DOMElement && '' === (string) ($attrs['style']['spacing']['blockGap'] ?? '') ) {
            // Core navigation adds its own default gap; source lists do not.
            $attrs['style']['spacing']['blockGap'] = '0px';
        }

        return $this->withEmptySiblingNavigationSpacing($attrs, $list, $navigationContext);
    }

    /**
     * Empty support boxes are omitted from native items. Preserve their box
     * extent only when every inter-item boundary describes the same row gap.
     * Outer leading/trailing space is not an inter-item boundary.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withEmptySiblingNavigationSpacing(array $attrs, ?DOMElement $list, ?NavigationPatternContext $context): array
    {
        if (null === $list || null === $context
            || 'vertical' === ($attrs['layout']['orientation'] ?? '')
            || str_starts_with($context->resolvedDeclarations($list)['flex-direction'] ?? '', 'column')
        ) {
            return $attrs;
        }
        $conditionalStyle = $context->styleResolver()->conditionalStyle();
        $edges = array();
        foreach ($list->childNodes as $item) {
            if (!$item instanceof DOMElement) {
                continue;
            }
            $display = $conditionalStyle->resolvedConditionalDisplay($item);
            $row = in_array($display, array('inline-table', 'inline-block', 'inline-flex', 'flex'), true)
                || in_array($conditionalStyle->resolvedConditionalDisplay($list), array('flex', 'inline-flex'), true);
            if (!$row || 'li' !== strtolower($item->tagName)) {
                return $attrs;
            }
            $itemStyle = $context->resolvedDeclarations($item);
            if (str_starts_with($itemStyle['flex-direction'] ?? '', 'column') || $context->isOutOfFlow($item)) {
                return $attrs;
            }
            $anchor = $this->discovery->primaryNavigationAnchor($item);
            if (!$anchor instanceof DOMElement || !$anchor->parentNode?->isSameNode($item)) {
                return $attrs;
            }
            $before = 0.0;
            $after = 0.0;
            $seenAnchor = false;
            foreach ($item->childNodes as $child) {
                if (!$child instanceof DOMElement) {
                    continue;
                }
                if ($child->isSameNode($anchor)) {
                    $seenAnchor = true;
                    continue;
                }
                // Leaf, content-free siblings only: do not count media, nested
                // controls, generated labels, or boxes outside normal flow.
                if (!in_array(strtolower($child->tagName), NavigationDiscovery::ANCHOR_CARRIER_TAGS, true)
                    || '' !== trim($child->textContent ?? '')
                    || 0 !== $child->getElementsByTagName('*')->length
                    || $child->hasAttribute('tabindex')
                    || $child->hasAttribute('role')
                    || ($context->runtimeIslands()?->isRuntimeDomTarget($child) ?? false)
                ) {
                    return $attrs;
                }
                if ($context->isOutOfFlow($child) || $context->isHiddenAtReferenceViewport($child)) {
                    continue;
                }
                // A block stacked below a link has no horizontal contribution.
                $childDisplay = $conditionalStyle->resolvedConditionalDisplay($child);
                if ('table-cell' !== $childDisplay
                    && !in_array($display, array('flex', 'inline-flex'), true)
                    && !in_array($childDisplay, array('inline-block', 'inline'), true)
                ) {
                    return $attrs;
                }
                $extent = $context->emptyBoxWidth($child);
                if (null === $extent) {
                    return $attrs;
                }
                if ($seenAnchor) {
                    $after += $extent;
                } else {
                    $before += $extent;
                }
            }
            $edges[] = array($before, $after);
        }
        $gaps = array();
        for ($i = 1; $i < count($edges); ++$i) {
            $gaps[] = CssLength::format($edges[$i - 1][1] + $edges[$i][0]);
        }
        if (array() !== $gaps && 1 === count(array_unique($gaps)) && '0px' !== $gaps[0]) {
            // Authored gap has no used extent on a table/block list.
            $gap = in_array($conditionalStyle->resolvedConditionalDisplay($list), array('flex', 'inline-flex', 'grid', 'inline-grid'), true)
                ? CssLength::toPx((string) ($attrs['style']['spacing']['blockGap'] ?? '0px')) : 0.0;
            if (null !== $gap) {
                $attrs['style']['spacing']['blockGap'] = CssLength::format($gap + (CssLength::toPx($gaps[0]) ?? 0.0));
            }
        }
        return $attrs;
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withoutCoreNavigationClasses(array $attrs): array
    {
        if ( empty($attrs['className']) || ! is_string($attrs['className']) ) {
            return $attrs;
        }

        $classNames = array_values(array_filter(SourceDom::tokens($attrs['className']), static function (string $className): bool {
            return ! in_array($className, array(
                'wp-block-navigation',
                'wp-block-navigation-item',
                'wp-block-navigation-link',
                'wp-block-navigation-submenu',
                'wp-block-navigation__container',
                'wp-block-navigation__submenu-container',
            ), true);
        }));

        if ( array() === $classNames ) {
            unset($attrs['className']);
            return $attrs;
        }

        $attrs['className'] = implode(' ', $classNames);
        return $attrs;
    }
}
