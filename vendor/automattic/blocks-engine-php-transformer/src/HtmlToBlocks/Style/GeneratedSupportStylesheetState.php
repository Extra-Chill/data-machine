<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\RenderedAccordionIcon;

/** Per-transform CSS generated to bridge source styling into valid blocks. */
final class GeneratedSupportStylesheetState
{
    /** @var array<string, string> */
    private array $globalZeroBoxRules = array();

    /**
     * The shared class that zeroes these sides of a block's padding or margin.
     *
     * @param list<string> $sides In the order top, right, bottom, left.
     */
    public function globalZeroBoxMarker(string $blockName, string $box, array $sides): string
    {
        $all = 4 === count($sides);
        $marker = 'blocks-engine-zero-' . str_replace('/', '-', $blockName) . '-' . $box . ($all ? '' : '-' . implode('', array_map(static fn(string $side): string => $side[0], $sides)));
        $this->globalZeroBoxes[$marker] = array('block' => $blockName, 'box' => $box, 'sides' => $sides);
        // Beat core block margins and layout block-gap selectors, but let
        // nonzero inline instance values continue to override the shared reset.
        $this->globalZeroBoxRules[$marker] = 'body .' . $marker . '.' . $marker . '{' . ($all ? $box . ':0' : implode(';', array_map(static fn(string $side): string => $box . '-' . $side . ':0', $sides))) . '}';
        return $marker;
    }

    /** @return array{block: string, box: string, sides: list<string>}|null What such a class zeroes. */
    public function globalZeroBox(string $marker): ?array
    {
        return $this->globalZeroBoxes[$marker] ?? null;
    }

    /** @var array<string, array{block: string, box: string, sides: list<string>}> */
    private array $globalZeroBoxes = array();

    /** @var array<string, string> */
    private array $nativeSearchTriggerRules = array();

    /** @var array<string, string> */
    private array $nativeButtonRules = array();

    /** @var array<string, string> */
    private array $nativeNavigationToggleRules = array();

    /** @var array<string, string> */
    private array $nativeNavigationOverlayRules = array();

    /** @var array<string, string> */
    private array $disclosureSummaryPresentation = array();

    /** @var array<string, bool> */
    private array $disclosureSummaryMarkerSuppression = array();

    /** @var array<string, string> */
    private array $disclosureSummaryContentCarrierPresentation = array();

    /** @var array<string, array{icons: list<array{index: int, path: string, states: array<string, string>, artwork?: bool}>, hasCarrier: bool}> */
    private array $disclosureSummaryIcons = array();

    /** @var array<string, true> */
    private array $disclosurePanelFirst = array();

    /** @var array<string, string> */
    private array $disclosureSummaryFocus = array();

    /** @var array<string, array<string, string>> */
    private array $disclosureControlConditionalDisplay = array();

    /** @var array<string, string> */
    private array $accordionTogglePresentation = array();

    /** @var array<string, string> */
    private array $accordionToggleOpenPresentation = array();

    /** @var array<string, string> */
    private array $accordionTitlePresentation = array();
    /** @var array<string, array<int, string>> */
    private array $disclosureWrapperBoxes = array();
    /** @var array<string, array<string, string>> */
    private array $accordionIconPresentation = array();

    /** @var array<string, array<string, string>> */
    private array $disclosureControlConditionalPresentation = array();

    /** @var array<string, string> */
    private array $syntheticHeaderAnchorRules = array();

    /** @var array<string, string> Editor-only declarations for boxed link carriers. */
    private array $editorCarrierBoxRules = array();

    /** @var array<string, string> */
    private array $videoSizeHintRules = array();

    /** @var array<string, string> */
    private array $breadcrumbSeparatorRules = array();

    /** @var array<string, string> */
    private array $headerRichTextRules = array();

    /** @var array<string, string> */
    private array $richTextPresentationalHintRules = array();

    /** @var array<string, array<string, mixed>> */
    private array $listNavigationPadding = array();

    /** @var array<string, string> */
    private array $navigationLinkColors = array();

    /** @var array<string, array<string, string>> Per-condition colours by the hash their marker classes end in. */
    private array $navigationLinkConditionalColors = array();

    /** @var array<string, array{content: string, item_reset: string}> */
    private array $navigationLinkBoxes = array();

    /** @var array<string, list<array{condition: string, declarations: array<string, string>}>> */
    private array $navigationParentLinkPaddings = array();

    /** @var array<string, string> */
    private array $navigationAnchorLineHeights = array();

    /** @var array<string, list<array{condition: string, value: string}>> */
    private array $navigationRowBackgrounds = array();

    /** @var array<string, array{marker: string, declarations: string, conditions: list<string>, inLabel: bool}> Editor-only inheritance across omitted label boxes. */
    private array $navigationEditorTypography = array();

    /**
     * @param list<string> $conditions
     * @param bool $inLabel Whether an element inside the link declares the values.
     */
    public function registerNavigationEditorTypography(string $marker, string $declarations, array $conditions = array(), bool $inLabel = false): void
    {
        $this->navigationEditorTypography[$marker . serialize(array($conditions, $inLabel))] = compact('marker', 'declarations', 'conditions', 'inLabel');
    }

    /** @var array<string, array{marker: string, declarations: string}> Editor-only resting state of navigation items. */
    private array $navigationEditorItemStyles = array();

    /**
     * A source item's inline style reaches Core's LI only through a frontend
     * render filter. The editor renders the item itself, so it needs the same
     * resting declarations, at inline precedence, from its static-state sheet.
     * Every item is recorded, styled or not: its editable label carries the
     * editor's own inline wrapping, which the frontend label never has.
     */
    public function registerNavigationEditorItemStyle(string $marker, string $declarations): void
    {
        if ('' === $marker) return;
        $this->navigationEditorItemStyles[$marker] = compact('marker', 'declarations');
    }

    /** @var array<string, true> Markers of submenu parents whose link fills its item. */
    private array $navigationEditorFilledSubmenus = array();

    /**
     * The editor renders a submenu parent's link as a button, which shrinks to
     * its text where the published link fills the item.
     */
    public function registerNavigationEditorFilledSubmenu(string $marker): void
    {
        if ('' !== $marker) $this->navigationEditorFilledSubmenus[$marker] = true;
    }

    /** @var array<string, array<string, list<string>>> Classes of the text elements inside a link, by the link's marker. */
    private array $navigationEditorLabels = array();

    /** Remember which source element the editor's plain label of a link stands for. */
    public function registerNavigationEditorLabel(string $marker, string $classes): void
    {
        if ('' !== $marker) $this->navigationEditorLabels[$marker][$classes] = preg_split('/\s+/', trim($classes), -1, PREG_SPLIT_NO_EMPTY) ?: array();
    }

    /**
     * Markers of the links whose text element has all these classes.
     *
     * @param list<string> $classes
     * @return list<string>
     */
    public function navigationEditorLabelMarkers(array $classes): array
    {
        return array_map(strval(...), array_keys(array_filter($this->navigationEditorLabels, static fn (array $labels): bool => array() !== array_filter($labels, static fn (array $own): bool => array() === array_diff($classes, $own)))));
    }

    /** @return list<string> */
    public function navigationEditorItemStyleRules(): array
    {
        $rules = array();
        if (array() !== $this->navigationEditorFilledSubmenus) {
            $rules[] = ':root .wp-block-navigation .wp-block-navigation-item:is(' . implode(',', array_map(static fn (string $marker): string => '.' . $marker, array_keys($this->navigationEditorFilledSubmenus))) . ')>button.wp-block-navigation-item__content{width:-webkit-fill-available;width:stretch}';
        }
        foreach ($this->navigationEditorItemStyles as $entry) {
            if ('' !== $entry['declarations']) {
                $rules[] = ':root .wp-block-navigation .wp-block-navigation-item.' . $entry['marker'] . '{' . $entry['declarations'] . '}';
            }
        }
        if (array() !== $this->navigationEditorItemStyles) {
            // RichText writes white-space:pre-wrap inline on the editable label.
            // Its whitespace preservation is what editing needs, but its line
            // wrapping lets a nowrap item break, which shrinks the menu's
            // min-content and lets its flex parent squeeze it. The frontend
            // label inherits wrapping from the item, so the editor does too.
            $markers = implode(',', array_map(static fn (array $entry): string => '.' . $entry['marker'], $this->navigationEditorItemStyles));
            $rules[] = ':root .wp-block-navigation .wp-block-navigation-item:is(' . $markers . ') .wp-block-navigation-item__label[contenteditable]{text-wrap-mode:inherit!important}';
        }
        return $rules;
    }

    /** @var array<string, array{marker: string, subjects: list<string>}> */
    private array $navigationEditorTypographyScopes = array();

    /** @param list<string> $subjects */
    public function scopeNavigationEditorTypography(string $scope, array $subjects): void
    {
        $this->navigationEditorTypographyScopes[$scope] = array('marker' => $scope, 'subjects' => $subjects);
    }

    /** @return list<string> */
    public function navigationEditorTypographyRules(): array
    {
        $rules = array();
        foreach ($this->navigationEditorTypographyScopes as $scope) {
            foreach ($this->navigationEditorTypography as $entry) {
                if (!in_array($entry['marker'], $scope['subjects'], true)) continue;
                // A label that keeps its own markup is styled by the source's rules.
                $rule = '.wp-block-navigation.' . $scope['marker'] . ' .wp-block-navigation-item.' . $entry['marker']
                    . ' .wp-block-navigation-item__content' . ($entry['inLabel'] ? '>.wp-block-navigation-item__label[contenteditable]:not(:has(*))' : '')
                    . '{' . $entry['declarations'] . '}';
                foreach (array_reverse($entry['conditions']) as $condition) $rule = $condition . '{' . $rule . '}';
                $rules[] = $rule;
            }
        }
        return $rules;
    }

    /** @var array<string, string> */
    private array $navigationLinkIcons = array();

    /** @var array<string, string> */
    private array $navigationLinkLeadingIcons = array();

    /** @var array<string, true> Icons whose margin already holds their link's gap. */
    private array $navigationLinkIconsWithGap = array();

    /** @var array<string, string> */
    private array $navigationSubmenuBackgrounds = array();

    /** @var array<string, string> */
    private array $navigationSpacing = array();

    /** @var array<string, string> */
    private array $buttonWrapperSpacing = array();

    /** @var array<string, string> */
    private array $directFlexButtonRules = array();

    /** @var array<string, string> */
    private array $buttonWidthRules = array();

    /** @var array<string, array{base: string, conditional: array<string, string>}> */
    private array $responsiveTypographyRules = array();

    /** @var array<string, array{base: string, conditional: array<string, string>}> */
    private array $responsiveBlockMarginTopRules = array();

    /** @var array<string, array{marker: string, selector: string, conditions: list<string>, declarations: array<string, string>}> */
    private array $sourceCustomPropertyRules = array();

    /**
     * Commit only the generated support records owned by blocks accepted from
     * an isolated fragment compilation. Records remain structured through this
     * boundary; conditions, state variants, declarations, and family-specific
     * data are interpreted only by their normal stylesheet stage.
     *
     * @param list<array<string, mixed>> $acceptedBlocks
     */
    public function commitAcceptedFrom(self $candidate, array $acceptedBlocks): void
    {
        $identities = array();
        $collect = static function (array $blocks) use (&$collect, &$identities): void {
            foreach ( $blocks as $block ) {
                if ( ! is_array($block) ) continue;
                $className = trim((string) ($block['attrs']['className'] ?? ''));
                foreach ( preg_split('/\s+/', $className) ?: array() as $identity ) {
                    if ( '' !== $identity ) $identities[$identity] = true;
                }
                $collect(ArrayField::array($block, 'innerBlocks'));
            }
        };
        $collect($acceptedBlocks);
        if ( array() === $identities ) return;

        // All instance arrays are structured support-family maps. Walking the
        // state itself means a new family participates in fragment ownership
        // automatically instead of requiring a second family registry.
        foreach ( get_object_vars($candidate) as $family => $records ) {
            if ( ! is_array($records) || ! is_array($this->{$family} ?? null) ) continue;
            foreach ( $records as $key => $record ) {
                $identity = is_string($key) && isset($identities[$key])
                    ? $key
                    : (is_array($record) && is_string($record['marker'] ?? null) ? $record['marker'] : '');
                if ( '' !== $identity && isset($identities[$identity]) ) {
                    $this->{$family}[$key] = $record;
                }
            }
        }
    }

    public function registerNativeSearchTrigger(string $className, string $rule): void
    {
        $this->nativeSearchTriggerRules[$className] = $rule;
    }

    public function hasNativeSearchTrigger(string $className): bool
    {
        return isset($this->nativeSearchTriggerRules[$className]);
    }

    public function registerNativeButton(string $marker, string $rule): void
    {
        $this->nativeButtonRules[$marker] = $rule;
    }

    public function appendNativeButton(string $marker, string $rule): void
    {
        $this->nativeButtonRules[$marker] = ($this->nativeButtonRules[$marker] ?? '') . $rule;
    }

    /** @var array<string, true> Menu list markers whose source list stacks where no rule sets its display. */
    private array $stackedNavigationLists = array();

    public function registerStackedNavigationList(string $marker): void
    {
        $this->stackedNavigationLists[$marker] = true;
    }

    /** @var array<string, string> Source link decorations core's button style hides. */
    private array $buttonLinkPresentationRules = array();

    public function registerButtonLinkPresentation(string $marker, string $rules): void
    {
        $this->buttonLinkPresentationRules[$marker] = $rules;
    }

    public function registerNativeNavigationToggle(string $marker, string $rule): void
    {
        $this->nativeNavigationToggleRules[$marker] = $rule;
    }

    public function registerNativeNavigationOverlay(string $marker, string $rule): void
    {
        $this->nativeNavigationOverlayRules[$marker] = $rule;
    }

    public function registerBreadcrumbSeparator(string $className, string $rule): void
    {
        $this->breadcrumbSeparatorRules[$className] = $rule;
    }

    public function registerVideoSizeHint(string $className, string $rule): void
    {
        $this->videoSizeHintRules[$className] = $rule;
    }

    public function registerSyntheticHeaderAnchor(string $className, string $rule): void
    {
        $this->syntheticHeaderAnchorRules[$className] = $rule;
    }

    public function registerEditorCarrierBox(string $className, string $rule): void
    {
        $this->editorCarrierBoxRules[$className] = $rule;
    }

    public function registerHeaderRichText(string $marker, string $rule): void
    {
        $this->headerRichTextRules[$marker] = $rule;
    }

    public function registerRichTextPresentationalHint(string $marker, string $rule): void
    {
        $this->richTextPresentationalHintRules[$marker] = $rule;
    }

    /** @param array<string, mixed> $padding */
    public function registerListNavigationPadding(string $className, array $padding): void
    {
        $this->listNavigationPadding[$className] = $padding;
    }

    /** @return array<string, mixed> */
    public function listNavigationPadding(string $className): array
    {
        return $this->listNavigationPadding[$className] ?? array();
    }

    public function registerNavigationLinkColor(string $className, string $color): void
    {
        $this->navigationLinkColors[$className] = $color;
    }

    public function navigationLinkColor(string $className): string
    {
        return $this->navigationLinkColors[$className] ?? '';
    }

    /** @param array<string, string> $conditional */
    public function registerNavigationLinkConditionalColors(string $hash, array $conditional): void
    {
        if ( array() !== $conditional ) {
            $this->navigationLinkConditionalColors[$hash] = $conditional;
        }
    }

    /**
     * The colours an item's or navigation's link-colour marker states per condition.
     *
     * @param list<string> $classes
     * @return array<string, string>
     */
    public function navigationLinkConditionalColors(array $classes): array
    {
        foreach ( $classes as $class ) {
            if ( preg_match('/^blocks-engine-navigation-(?:link|current)-color-([a-f0-9]{64})$/', $class, $match)
                && isset($this->navigationLinkConditionalColors[$match[1]]) ) {
                return $this->navigationLinkConditionalColors[$match[1]];
            }
        }

        return array();
    }

    /**
     * The source anchor's box restated on the anchor core/navigation-link
     * renders, plus the carried padding sides reset on the item so the box is
     * not painted twice.
     */
    public function registerNavigationLinkBox(string $className, string $content, string $itemReset = ''): void
    {
        $this->navigationLinkBoxes[$className] = array(
            'content' => $content,
            'item_reset' => $itemReset,
        );
    }

    /** @return array{content: string, item_reset: string} */
    public function navigationLinkBox(string $className): array
    {
        return $this->navigationLinkBoxes[$className] ?? array(
            'content' => '',
            'item_reset' => '',
        );
    }

    /** @param list<array{condition: string, value: string}> $colors */
    public function registerNavigationRowBackground(string $className, array $colors): void
    {
        $this->navigationRowBackgrounds[$className] = $colors;
    }

    /** @return list<array{condition: string, value: string}> */
    public function navigationRowBackground(string $className): array
    {
        return $this->navigationRowBackgrounds[$className] ?? array();
    }

    /** @param list<array{condition: string, declarations: array<string, string>}> $padding */
    public function registerNavigationParentLinkPadding(string $className, array $padding): void
    {
        $this->navigationParentLinkPaddings[$className] = $padding;
    }

    /** @return list<array{condition: string, declarations: array<string, string>}> */
    public function navigationParentLinkPadding(string $className): array
    {
        return $this->navigationParentLinkPaddings[$className] ?? array();
    }

    public function registerNavigationAnchorLineHeight(string $className, string $value): void
    {
        $this->navigationAnchorLineHeights[$className] = $value;
    }

    public function navigationAnchorLineHeight(string $className): string
    {
        return $this->navigationAnchorLineHeights[$className] ?? '';
    }

    public function registerDisclosureSummaryPresentation(string $className, string $declarations, bool $suppressMarker = false): void
    {
        $this->disclosureSummaryPresentation[$className] = $declarations;
        $this->disclosureSummaryMarkerSuppression[$className] = $suppressMarker;
    }

    /** @param list<array{index: int, path: string, states: array<string, string>, artwork?: bool}> $icons {@see SvgDisclosureIndicator::replacedIcons()} */
    public function registerDisclosureSummaryIcons(string $className, array $icons, bool $hasCarrier): void
    {
        $this->disclosureSummaryIcons[$className] = array('icons' => $icons, 'hasCarrier' => $hasCarrier);
    }

    /** The source shows the panel before the control that opens it. */
    public function registerDisclosurePanelFirst(string $className): void
    {
        $this->disclosurePanelFirst[$className] = true;
    }

    /** What the control's content carrier declares while the summary holds the focus. */
    public function registerDisclosureSummaryFocus(string $className, string $declarations): void
    {
        $this->disclosureSummaryFocus[$className] = $declarations;
    }

    public function registerDisclosureSummaryContentCarrierPresentation(string $className, string $declarations): void
    {
        $this->disclosureSummaryContentCarrierPresentation[$className] = $declarations;
    }

    /** @param array<string, string> $rules */
    public function registerDisclosureControlConditionalDisplay(string $className, array $rules): void
    {
        $this->disclosureControlConditionalDisplay[$className] = $rules;
    }

    public function registerAccordionTogglePresentation(string $className, string $declarations): void
    {
        $this->accordionTogglePresentation[$className] = $declarations;
    }

    /** The declarations an open row's toggle adds to or changes on its closed box. */
    public function registerAccordionToggleOpenPresentation(string $className, string $declarations): void
    {
        $this->accordionToggleOpenPresentation[$className] = $declarations;
    }

    /** @var array<string, array{hasMarker: bool, hasIcon: bool}> */
    private array $accordionSummaries = array();

    public function registerAccordionSummaryPresentation(string $className, bool $hasMarker, bool $hasIcon): void
    {
        $this->accordionSummaries[$className] = array('hasMarker' => $hasMarker, 'hasIcon' => $hasIcon);
    }

    /** @param array<int, string> $declarations By the viewport width they start at, narrowest first. */
    public function registerDisclosureWrapperBox(string $className, array $declarations): void
    {
        $this->disclosureWrapperBoxes[$className] = $declarations;
    }

    public function registerAccordionTitlePresentation(string $className, string $declarations): void
    {
        $this->accordionTitlePresentation[$className] = $declarations;
    }

    /** @param array<string, string> $states */
    public function registerAccordionIconPresentation(string $className, array $states): void
    {
        $this->accordionIconPresentation[$className] = $states;
    }

    /** @param array<string, string> $rules */
    public function registerDisclosureControlConditionalPresentation(string $className, array $rules): void
    {
        $this->disclosureControlConditionalPresentation[$className] = $rules;
    }

    /** @var array<string, list<array{conditions:list<string>,box:string}>> */
    private array $navigationIconBoxes = array();

    /** @param list<array{conditions:list<string>,box:string}> $boxes */
    public function registerNavigationIconBoxes(string $className, array $boxes): void
    {
        $this->navigationIconBoxes[$className] = $boxes;
    }

    public function navigationIconBoxRules(string $className, string $selector): string
    {
        $rules = '';
        foreach ($this->navigationIconBoxes[$className] ?? array() as $box) {
            $css = $selector . '{' . $box['box'] . '}';
            foreach (array_reverse($box['conditions']) as $condition) $css = $condition . '{' . $css . '}';
            $rules .= $css;
        }
        return $rules;
    }

    public function registerNavigationLinkIcon(string $className, string $declarations): void
    {
        $this->navigationLinkIcons[$className] = $declarations;
    }

    public function navigationLinkIcon(string $className): string
    {
        return $this->navigationLinkIcons[$className] ?? '';
    }

    /**
     * A recovered icon for a navigation anchor that ALSO shows a text label —
     * projected as a leading `::before` mark beside the kept label, unlike
     * {@see self::registerNavigationLinkIcon()}'s icon-only replacement.
     */
    public function registerNavigationLinkLeadingIcon(string $className, string $declarations, bool $holdsGap = false): void
    {
        $this->navigationLinkLeadingIcons[$className] = $declarations;
        if ( $holdsGap ) $this->navigationLinkIconsWithGap[$className] = true;
    }

    public function navigationLinkIconHoldsGap(string $className): bool
    {
        return isset($this->navigationLinkIconsWithGap[$className]);
    }

    public function navigationLinkLeadingIcon(string $className): string
    {
        return $this->navigationLinkLeadingIcons[$className] ?? '';
    }

    /** @var array<string, array{box: string, glyph: string, item: string, content: string, drawn: bool}> */
    private array $navigationSubmenuIconGeometry = array();

    /** `$drawn`: the glyph declarations paint the source's drawing, and the item is a grid whose next line holds the submenu. */
    public function registerNavigationSubmenuIconGeometry(string $className, string $box, string $glyph, string $item = '', string $content = '', bool $drawn = false): void
    {
        $this->navigationSubmenuIconGeometry[$className] = array('box' => $box, 'glyph' => $glyph, 'item' => $item, 'content' => $content, 'drawn' => $drawn);
    }

    /** @var array<string, string> */
    private array $navigationPanelBoxes = array();

    public function registerNavigationPanelBox(string $className, string $box): void
    {
        $this->navigationPanelBoxes[$className] = $box;
    }

    /** @var array<string, array{paint: string, below: bool}> */
    private array $navigationOpenSections = array();

    /** `$below`: open on the pages the submenu names, closed on the parent's own page. */
    public function registerNavigationOpenSection(string $className, string $paint, bool $below = false): void
    {
        $this->navigationOpenSections[$className] = array('paint' => $paint, 'below' => $below);
    }

    /** @var array<string, array{panel: string, open_glyph: string}> */
    private array $navigationInFlowSubmenus = array();

    public function registerNavigationInFlowSubmenu(string $className, string $panel, string $openGlyph): void
    {
        $this->navigationInFlowSubmenus[$className] = array('panel' => $panel, 'open_glyph' => $openGlyph);
    }

    /** @var array<string, array{place: string, menu: bool}> */
    private array $navigationPanelPlacements = array();

    /** `$menu`: the panel is placed by a box above the menu, which then positions nothing. */
    public function registerNavigationPanelPlacement(string $className, string $place, bool $menu): void
    {
        $this->navigationPanelPlacements[$className] = array('place' => $place, 'menu' => $menu);
    }

    public function registerNavigationSubmenuBackground(string $className, string $color): void
    {
        $this->navigationSubmenuBackgrounds[$className] = $color;
    }

    public function registerNavigationSpacing(string $className, string $declarations): void
    {
        $this->navigationSpacing[$className] = $declarations;
    }

    public function registerButtonWrapperSpacing(string $className, string $declarations): void
    {
        $this->buttonWrapperSpacing[$className] = $declarations;
    }

    public function registerDirectFlexButton(string $marker, string $rule): void
    {
        $this->directFlexButtonRules[$marker] = $rule;
    }

    public function registerButtonWidth(string $marker, string $rule): void
    {
        $this->buttonWidthRules[$marker] = $rule;
    }

    /**
     * The buttons block carrying `$marker` took the place of a wrapper with a
     * size of its own, so it no longer spans its container. The button and
     * link inside it still fill it.
     */
    public function releaseButtonsBlockWidth(string $marker): void
    {
        if ( ! isset($this->buttonWidthRules[$marker]) ) {
            return;
        }
        $this->buttonWidthRules[$marker] = preg_replace(
            '/^(:where\(\.' . preg_quote($marker, '/') . '\.wp-block-buttons\)\{[^{}]*);width:100%!important\}/',
            '$1}',
            $this->buttonWidthRules[$marker]
        ) ?? $this->buttonWidthRules[$marker];
    }

    /** @param array<string, string> $conditional */
    public function registerResponsiveTypography(string $className, string $base, array $conditional): void
    {
        $this->responsiveTypographyRules[$className] = array(
            'base' => $base,
            'conditional' => $conditional,
        );
    }

    /** @param array<string, string> $conditional */
    public function registerResponsiveBlockMarginTop(string $className, string $base, array $conditional): void
    {
        $this->responsiveBlockMarginTopRules[$className] = array('base' => $base, 'conditional' => $conditional);
    }

    /** @param list<string> $conditions @param array<string, string> $declarations */
    public function registerSourceCustomPropertyScope(string $marker, string $selector, array $conditions, array $declarations): void
    {
        if (array() === $declarations) {
            return;
        }
        ksort($declarations, SORT_STRING);
        $key = hash('sha256', $marker . "\n" . $selector . "\n" . serialize($conditions) . "\n" . serialize($declarations));
        $this->sourceCustomPropertyRules[$key] = array(
            'marker' => $marker,
            'selector' => $selector,
            'conditions' => array_values($conditions),
            'declarations' => $declarations,
        );
    }

    public function beforeAuthorCss(string $serializedBlocks): string
    {
        $parts = array_values($this->nativeSearchTriggerRules);
        // Presentational hints precede every author rule, as in the source.
        foreach ($this->richTextPresentationalHintRules as $marker => $rule) {
            if (str_contains($serializedBlocks, $marker)) {
                $parts[] = $rule;
            }
        }
        foreach ($this->buttonLinkPresentationRules as $marker => $rules) {
            if (str_contains($serializedBlocks, $marker)) {
                $parts[] = $rules;
            }
        }
        // Weighted like the list's projected author rules, which follow it.
        foreach (array_keys($this->stackedNavigationLists) as $marker) {
            if (str_contains($serializedBlocks, $marker)) {
                $parts[] = ':root .' . $marker . ':where(nav.wp-block-navigation' . AuthorSelectorProjectionState::WITHOUT_OVERLAY . '){display:block}';
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Captured per-component styling restated onto the descendant element
     * core generates to hold it — tagged {@see CascadeLayer::COMPONENT_STYLE_RESTATEMENT}.
     *
     * @return list<CascadeRule>
     */
    public function conditionalAfterAuthorCss(string $serializedBlocks): array
    {
        $parts = array();
        foreach ($this->globalZeroBoxRules as $marker => $rule) {
            if (str_contains($serializedBlocks, $marker)) $parts[] = $rule;
        }
        foreach ($this->navigationSubmenuIconGeometry as $className => $geometry) {
            if (str_contains($serializedBlocks, $className)) {
                // Core owns overlay spacing; this bridge is only for the
                // non-overlay menu. Do not alter its accessible toggle markup.
                $item = '.wp-block-navigation .wp-block-navigation-item.' . $className . ':not(.is-menu-open *)';
                $selector = $item . '>.wp-block-navigation__submenu-icon';
                if ( '' !== $geometry['item'] ) $parts[] = $item . '{' . $geometry['item'] . '}';
                if ( '' !== $geometry['content'] ) $parts[] = $item . '>:first-child{' . $geometry['content'] . '}';
                $parts[] = $selector . '{' . $geometry['box'] . '}';
                if ( '' !== $geometry['glyph'] ) $parts[] = $selector . '>svg{' . $geometry['glyph'] . '}';
                if ( $geometry['drawn'] ) {
                    $parts[] = $selector . '>svg>*{display:none}';
                    $parts[] = $item . '>.wp-block-navigation__submenu-container{grid-area:2/1/3/-1}';
                }
            }
        }
        foreach ($this->navigationPanelPlacements as $className => $placement) {
            if (str_contains($serializedBlocks, $className)) {
                $menu = '.wp-block-navigation:not(:has(.is-menu-open))';
                $parts[] = $menu . ' :is(.wp-block-navigation__responsive-container,.wp-block-navigation__responsive-dialog,.wp-block-navigation__container):has(.' . $className . '),'
                    . $menu . ' .wp-block-navigation-item.' . $className . ($placement['menu'] ? ',' . $menu . ':has(.' . $className . ')' : '') . '{position:static!important}';
                // The item is named twice: a menu whose submenus leave a clipping
                // landmark resets their insets to `auto` at one class less.
                $parts[] = $menu . ' .wp-block-navigation-item.wp-block-navigation-item.' . $className . '>.wp-block-navigation__submenu-container{' . $placement['place'] . 'min-width:0!important}';
            }
        }
        foreach ($this->navigationInFlowSubmenus as $className => $submenu) {
            if (str_contains($serializedBlocks, $className)) {
                $item = '.wp-block-navigation .wp-block-navigation-item.' . $className . ':not(.is-menu-open *)';
                // The editor draws no toggle: there core's own flyout shows the panel.
                $parts[] = $item . '>.wp-block-navigation-submenu__toggle[aria-expanded="true"]~.wp-block-navigation__submenu-container{position:static!important;width:auto!important;height:auto!important;min-width:0!important;margin:0!important;border-width:0!important;' . $submenu['panel'] . '}';
                $parts[] = $item . '>.wp-block-navigation-submenu__toggle:not([aria-expanded="true"])~.wp-block-navigation__submenu-container{display:none!important}';
                if ('' !== $submenu['open_glyph']) $parts[] = $item . '>.wp-block-navigation-submenu__toggle[aria-expanded="true"]>svg{transform:' . $submenu['open_glyph'] . '}';
            }
        }
        foreach ($this->navigationOpenSections as $className => ['paint' => $paint, 'below' => $below]) {
            if (str_contains($serializedBlocks, $className)) {
                $item = '.wp-block-navigation:not(:has(.is-menu-open)) .wp-block-navigation-item.' . $className . '.current-menu-item'
                    . ($below ? ':has(>.wp-block-navigation__submenu-container [aria-current="page"])' : '');
                $parts[] = $item . '>.wp-block-navigation__submenu-container{visibility:visible!important;opacity:1!important;width:auto!important;height:auto!important;min-width:200px;overflow:visible!important}';
                if ('' !== $paint) $parts[] = $item . '{' . $paint . '}';
            }
        }
        // Closed on its parent's own page, such a panel has no box there either.
        $below = array() !== array_filter(array_column($this->navigationOpenSections, 'below'))
            ? ':where(:not([class*="blocks-engine-navigation-section-open-below-"]),:has(>.wp-block-navigation__submenu-container [aria-current="page"]))' : '';
        foreach ($this->navigationPanelBoxes as $className => $box) {
            if (str_contains($serializedBlocks, $className)) {
                // Closed, Core gives the panel no size; its box there would widen the page.
                $parts[] = '.wp-block-navigation:not(:has(.is-menu-open)) .wp-block-navigation-item.' . $className . ':is(:hover,:focus-within,:has(>[aria-expanded="true"]),[class*="blocks-engine-navigation-section-open-"].current-menu-item' . $below . ')>.wp-block-navigation__submenu-container{' . $box . '}';
            }
        }
        foreach ($this->navigationSubmenuBackgrounds as $className => $color) {
            if (str_contains($serializedBlocks, $className)) {
                $parts[] = '.wp-block-navigation-item.' . $className . '>.wp-block-navigation__submenu-container{background-color:' . $color . '}';
            }
        }
        foreach ($this->disclosureSummaryPresentation as $className => $declarations) {
            if (str_contains($serializedBlocks, $className)) {
                // core/details owns the summary element, so the source toggle's box is
                // restated on it from here rather than carried as markup.
                $parts[] = '.wp-block-details.' . $className . '>summary{' . $declarations . '}';
                $carrier = '>span.' . DisclosureControlPresentation::SUMMARY_CONTENT_CARRIER_CLASS;
                $summary = '.wp-block-details.' . $className . '>summary';
                if ( $this->disclosureSummaryMarkerSuppression[$className] ?? false ) {
                    $parts[] = $summary . '::-webkit-details-marker{display:none}';
                }
                if ( $this->disclosureSummaryCarrierHoldsBox($className) ) {
                    $parts[] = $summary . ':has(' . $carrier . '){padding:0!important;border:0!important;background:none!important;box-shadow:none!important}';
                } else {
                    // Native list-item labels are inline content, not a second
                    // box, even when retained source hooks still match rules.
                    // The carrier holds the summary's own hooks, so a size the
                    // summary rule already states would apply twice when relative.
                    $inheritSize = preg_match('/(?:^|;)font-size:/', $declarations) ? 'font-size:inherit!important;' : '';
                    $parts[] = $summary . $carrier . '{' . $inheritSize . 'display:inline!important;padding:0!important;border:0!important;margin:0!important;background:none!important;box-shadow:none!important;width:auto!important;height:auto!important;min-width:0!important;min-height:0!important;max-width:none!important;max-height:none!important;position:static!important;float:none!important}';
                }
            }
        }
        foreach ($this->disclosureSummaryIcons as $className => ['icons' => $icons, 'hasCarrier' => $hasCarrier]) {
            if (!str_contains($serializedBlocks, $className)) continue;
            foreach ($icons as $icon) {
                $path = '>summary' . ( $hasCarrier && '' !== $icon['path'] ? '>*' : '' ) . ( '' === $icon['path'] ? ' :is(svg,img)' : $icon['path'] );
                foreach ($icon['states'] as $state => $declarations) {
                    $box = '.wp-block-details.' . $className . ( 'open' === $state ? '[open]' : ':not([open])' ) . $path;
                    // The icon's own artwork gives way in its box: an image's moves out of view, an SVG's is not displayed.
                    if (false === ($icon['artwork'] ?? true)) {
                        $parts[] = $box . '{' . $declarations . '}';
                        continue;
                    }
                    $parts[] = $box . '{' . $declarations . ';object-position:-99999px 0}';
                    $parts[] = $box . '>*{display:none}';
                }
            }
        }
        foreach (array_keys($this->disclosurePanelFirst) as $className) {
            if (!str_contains($serializedBlocks, $className)) continue;
            // The opened content is one box beside the summary, so a column
            // can state their order. A browser that lays details out itself
            // keeps the summary first.
            $parts[] = '.wp-block-details.' . $className . '{display:flex;flex-direction:column}';
            $parts[] = '.wp-block-details.' . $className . '>summary{order:1}';
        }
        foreach ($this->disclosureSummaryFocus as $className => $declarations) {
            if (str_contains($serializedBlocks, $className)) {
                $parts[] = '.wp-block-details.' . $className . '>summary:focus>.' . DisclosureControlPresentation::SUMMARY_CONTENT_CARRIER_CLASS . '{' . $declarations . '}';
            }
        }
        foreach ($this->disclosureSummaryContentCarrierPresentation as $className => $declarations) {
            if (str_contains($serializedBlocks, $className)) {
                $parts[] = ':where(.wp-block-details.' . $className . '>summary>span.' . DisclosureControlPresentation::SUMMARY_CONTENT_CARRIER_CLASS . '){' . $declarations . '}';
            }
        }
        foreach ($this->disclosureControlConditionalDisplay as $className => $rules) {
            if (!str_contains($serializedBlocks, $className)) continue;
            // A responsive utility states the control's visibility per viewport.
            // The conditions travel with the values so a control the source only
            // shows on small screens stays hidden on large ones.
            // The condition hid the whole control in the source, so it applies
            // to the block that now holds the control's slot. Hiding only the
            // inner trigger would leave a zero-sized block still taking part in
            // its parent's layout.
            $selector = str_starts_with($className, 'blocks-engine-accordion-toggle-')
                ? '.wp-block-accordion-heading.' . $className
                : '.wp-block-details.' . $className;
            $selectors = array($selector);
            if ( str_starts_with($className, 'blocks-engine-disclosure-summary-') ) {
                $selectors[] = $selector . '>summary>span.' . DisclosureControlPresentation::SUMMARY_CONTENT_CARRIER_CLASS;
            }
            foreach ($rules as $condition => $display) {
                foreach ($selectors as $conditionalSelector) {
                    $parts[] = $condition . '{' . $conditionalSelector . '{display:' . $display . '}' . str_repeat('}', substr_count($condition, '{') + 1);
                }
            }
        }
        if (1 === preg_match('/<h[1-6]\b[^>]*\bclass="(?=[^"]*\bwp-block-accordion-heading\b)[^"]*\b' . SourceBlockAttributeProjector::SYNTHETIC_HEADING_CLASS . '\b/', $serializedBlocks)) {
            // Core saves an `<hN>` around the toggle. When the source title was
            // no heading, the user agent's heading margins are not the source's.
            $parts[] = '.wp-block-accordion-heading.' . SourceBlockAttributeProjector::SYNTHETIC_HEADING_CLASS . '{margin:0}';
        }
        foreach ($this->accordionTogglePresentation as $className => $declarations) {
            if (str_contains($serializedBlocks, $className)) {
                // core/accordion-heading saves its own bare toggle button, so the
                // source trigger's box is restated on it from here rather than
                // carried as markup.
                $parts[] = '.wp-block-accordion-heading.' . $className . '>.wp-block-accordion-heading__toggle{' . $declarations . '}';
            }
        }
        foreach ($this->accordionToggleOpenPresentation as $className => $declarations) {
            if (str_contains($serializedBlocks, $className)) {
                $parts[] = '.wp-block-accordion-heading.' . $className . '>.wp-block-accordion-heading__toggle[aria-expanded="true"]{' . $declarations . '}';
            }
        }
        foreach ($this->disclosureControlConditionalPresentation as $className => $rules) {
            if (!str_contains($serializedBlocks, $className)) continue;
            $selector = str_starts_with($className, 'blocks-engine-accordion-toggle-')
                ? '.wp-block-accordion-heading.' . $className . '>.wp-block-accordion-heading__toggle'
                : '.wp-block-details.' . $className . '>summary';
            // A carrier that holds the toggle box (its summary's box is reset
            // above) takes the conditioned box as well, or the source's
            // per-viewport padding and border never paint.
            if ( $this->disclosureSummaryCarrierHoldsBox($className) ) {
                $selector .= ',' . $selector . '>span.' . DisclosureControlPresentation::SUMMARY_CONTENT_CARRIER_CLASS;
            }
            foreach ($rules as $condition => $declarations) {
                $parts[] = $condition . '{' . $selector . '{' . $declarations . '}' . str_repeat('}', substr_count($condition, '{') + 1);
            }
        }
        foreach ($this->disclosureWrapperBoxes as $className => $boxes) {
            if (!str_contains($serializedBlocks, $className)) continue;
            // A summary whose carrier holds the box is reset under `:has()`
            // above; its wrappers' box needs the same weight to win.
            $selector = str_starts_with($className, 'blocks-engine-accordion-toggle-')
                ? '.wp-block-accordion-heading.' . $className
                : '.wp-block-details.' . $className . '>summary' . ( $this->disclosureSummaryCarrierHoldsBox($className) ? ':has(>span.' . DisclosureControlPresentation::SUMMARY_CONTENT_CARRIER_CLASS . ')' : '' );
            foreach ($boxes as $width => $declarations) {
                $rule = $selector . '{' . $declarations . '}';
                $parts[] = 0 === $width ? $rule : '@media (min-width:' . $width . 'px){' . $rule . '}';
            }
        }
        foreach ($this->accordionTitlePresentation as $className => $declarations) {
            if (str_contains($serializedBlocks, $className)) {
                $parts[] = '.wp-block-accordion-heading.' . $className . '>.wp-block-accordion-heading__toggle>.wp-block-accordion-heading__toggle-title{' . $declarations . '}';
            }
        }
        foreach ($this->accordionSummaries as $className => $summary) {
            if (!str_contains($serializedBlocks, $className)) continue;
            $heading = '.wp-block-accordion-heading.' . $className;
            // The synthesized heading must not add margins to any summary.
            $parts[] = $heading . '{margin:0}';
            $toggle = $heading . '>.wp-block-accordion-heading__toggle';
            if (!$summary['hasIcon']) {
                $parts[] = $toggle . '>.wp-block-accordion-heading__toggle-icon{display:none}';
            }
            if (!$summary['hasMarker']) continue;
            // This is a compatibility marker for a source that actually drew
            // one, not part of the summary's carried author declarations.
            $title = $toggle . '>.wp-block-accordion-heading__toggle-title';
            $parts[] = $title . '{display:list-item;list-style:inside disclosure-closed}';
            $parts[] = $toggle . '[aria-expanded="true"]>.wp-block-accordion-heading__toggle-title{list-style-type:disclosure-open}';
        }
        // Kind by kind, so headings that share a presentation state it in
        // neighbouring rules, which the theme's stylesheet folds into one.
        $icons = array();
        foreach ($this->accordionIconPresentation as $className => $states) {
            if (!str_contains($serializedBlocks, $className)) continue;
            $toggle = '.wp-block-accordion-heading.' . $className . '>.wp-block-accordion-heading__toggle';
            // An indicator the source control generated itself has no slot: the
            // toggle generates it again.
            $slot = isset($states['closed']) ? '>.wp-block-accordion-heading__toggle-icon' : '';
            // A rendered source SVG owns the state transform; the slot keeps
            // only its box. Where nothing renders one, the slot paints it.
            $rendered = isset($states['artwork'], $states['vector_closed'], $states['vector_open']);
            if ( '' !== $slot ) {
                $icons['closed'][] = $toggle . $slot . '{' . $states['closed'] . '}';
                $icons['open'][] = $toggle . '[aria-expanded="true"]' . ( $rendered ? RenderedAccordionIcon::EMPTY_SLOT : $slot ) . '{' . $states['open'] . '}';
            }
            if ( '' !== ( $states['heading'] ?? '' ) ) {
                $icons['heading'][] = '.wp-block-accordion-heading.' . $className . '{' . $states['heading'] . '}';
            }
            foreach ( array('before', 'after') as $pseudo ) {
                // A painted source indicator's generated boxes, per state.
                if ( '' !== ( $states[ $pseudo . '_closed' ] ?? '' ) ) {
                    $icons[$pseudo . '_closed'][] = $toggle . $slot . '::' . $pseudo . '{' . $states[ $pseudo . '_closed' ] . '}';
                }
                if ( '' !== ( $states[ $pseudo . '_open' ] ?? '' ) ) {
                    $icons[$pseudo . '_open'][] = $toggle . '[aria-expanded="true"]' . $slot . '::' . $pseudo . '{' . $states[ $pseudo . '_open' ] . '}';
                }
                if ( isset($states[ $pseudo . '_heading' ]) ) {
                    // An author rule by tag can still draw it on core's heading.
                    $icons[$pseudo . '_heading'][] = '.wp-block-accordion-heading.' . $className . '::' . $pseudo . '{' . $states[ $pseudo . '_heading' ] . '}';
                }
            }
            if ( $rendered ) {
                $icons['artwork'][] = $toggle . RenderedAccordionIcon::EMPTY_SLOT . '{' . $states['artwork'] . '}';
                $icons['slot'][] = $toggle . '[aria-expanded]>.wp-block-accordion-heading__toggle-icon:has(>svg){transform:none;rotate:none;translate:none;scale:none;transition:none}';
                $icons['vector_closed'][] = $toggle . '>.wp-block-accordion-heading__toggle-icon>svg{' . $states['vector_closed'] . '}';
                if ( ! str_ends_with($states['vector_closed'], ';' . $states['vector_open']) ) $icons['vector_open'][] = $toggle . '[aria-expanded="true"]>.wp-block-accordion-heading__toggle-icon>svg{' . $states['vector_open'] . '}';
            }
        }
        array_push($parts, ...array_merge(...array_values($icons)));
        foreach ($this->navigationSpacing as $className => $declarations) {
            if (str_contains($serializedBlocks, $className)) {
                $parts[] = '.wp-block-navigation.' . $className . '{' . $declarations . '}';
            }
        }
        foreach ($this->buttonWrapperSpacing as $className => $declarations) {
            if (str_contains($serializedBlocks, $className)) {
                $parts[] = '.wp-block-buttons.' . $className . '{' . $declarations . '}';
            }
        }
        foreach ($this->breadcrumbSeparatorRules as $className => $rule) {
            if (str_contains($serializedBlocks, $className)) {
                $parts[] = $rule;
            }
        }
        foreach ($this->videoSizeHintRules as $className => $rule) {
            if (str_contains($serializedBlocks, $className)) {
                $parts[] = $rule;
            }
        }
        foreach ($this->syntheticHeaderAnchorRules as $className => $rule) {
            if (str_contains($serializedBlocks, $className)) {
                $parts[] = $rule;
            }
        }
        foreach ($this->editorCarrierBoxRules as $className => $rule) {
            if (str_contains($serializedBlocks, $className)) {
                $parts[] = $rule;
            }
        }
        foreach ($this->headerRichTextRules as $marker => $rule) {
            if (str_contains($serializedBlocks, $marker)) {
                $parts[] = $rule;
            }
        }
        foreach ($this->responsiveTypographyRules as $className => $rules) {
            if (!str_contains($serializedBlocks, $className)) {
                continue;
            }
            // A restated important size steps aside for the block's own size.
            $selector = static fn (string $value): string => CssValueInspector::isImportant($value)
                ? BlockOwnedImportantGuard::prelude(':root .' . $className, 'font-size')
                : ':root .' . $className;
            if ('' !== $rules['base']) {
                $parts[] = $selector($rules['base']) . '{font-size:' . $rules['base'] . '}';
            }
            foreach ($rules['conditional'] as $condition => $value) {
                $parts[] = $condition . '{' . $selector($value) . '{font-size:' . $value . '}'
                    . str_repeat('}', substr_count($condition, '{') + 1);
            }
        }
        foreach ($this->responsiveBlockMarginTopRules as $className => $rules) {
            if (!str_contains($serializedBlocks, $className)) continue;
            if ('' !== $rules['base']) $parts[] = ':root .' . $className . '{margin-top:' . $rules['base'] . '}';
            foreach ($rules['conditional'] as $condition => $value) {
                $parts[] = $condition . '{:root .' . $className . '{margin-top:' . $value . '}'
                    . str_repeat('}', substr_count($condition, '{') + 1);
            }
        }
        $sourceCustomPropertyScopes = array_values($this->sourceCustomPropertyRules);
        usort($sourceCustomPropertyScopes, static function (array $left, array $right): int {
            $hasViewportCondition = static fn (array $scope): int => (int) (bool) array_filter(
                $scope['conditions'],
                static fn (string $condition): bool => 1 === preg_match('/^@(media|container)\b/i', $condition)
            );
            return $hasViewportCondition($left) <=> $hasViewportCondition($right);
        });
        foreach ($sourceCustomPropertyScopes as $scope) {
            if (!str_contains($serializedBlocks, $scope['marker'])) {
                continue;
            }
            $declarations = array();
            foreach ($scope['declarations'] as $property => $value) {
                $declarations[] = $property . ':' . $value;
            }
            $css = $scope['selector'] . '{' . implode(';', $declarations) . '}';
            foreach (array_reverse($scope['conditions']) as $condition) {
                $css = $condition . '{' . $css . str_repeat('}', substr_count($condition, '{') + 1);
            }
            $parts[] = $css;
        }
        foreach ($this->nativeNavigationToggleRules as $marker => $rule) {
            if (str_contains($serializedBlocks, $marker)) {
                $parts[] = $rule;
            }
        }
        foreach ($this->nativeNavigationOverlayRules as $marker => $rule) {
            if (str_contains($serializedBlocks, $marker)) {
                $parts[] = $rule;
            }
        }

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::COMPONENT_STYLE_RESTATEMENT, $css),
            $parts
        );
    }

    /**
     * Repairs specific to native/direct-flex/width-carrying button markup —
     * tagged {@see CascadeLayer::BUTTON_REPAIR}.
     *
     * @return list<CascadeRule>
     */
    public function buttonAfterAuthorCss(): array
    {
        $parts = array_values(array_filter(array(
            implode("\n", $this->nativeButtonRules),
            implode("\n", $this->directFlexButtonRules),
            implode("\n", $this->buttonWidthRules),
        ), static fn (string $rules): bool => '' !== $rules));

        return array_map(
            static fn (string $css): CascadeRule => new CascadeRule(CascadeLayer::BUTTON_REPAIR, $css),
            $parts
        );
    }

    /**
     * A flex or button-like summary's content carrier holds the toggle box:
     * the summary's own box is reset and the carrier restates the layout.
     */
    private function disclosureSummaryCarrierHoldsBox(string $className): bool
    {
        return '' !== CssValueInspector::declared(SourceDeclarations::parse($this->disclosureSummaryContentCarrierPresentation[$className] ?? ''), 'display');
    }

}
