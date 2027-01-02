<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RouteStateProjector;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CoreBlockCapabilityMatrix;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\OverlayContainingBlocks;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\MenuVocabulary;
use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ProjectedNavigationConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeIslandAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\SourceTargetProjectionState;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EmptyElementFootprint;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NavigationRowLayout;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NavigationDefaultLinkPresentation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NavigationStyleProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\RuleMatchSelectorCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LandmarkNavigationIdentity;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleSuppressor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SvgMaterializer;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Closure;
use DOMElement;

/** Navigation-only evidence and policy, backed by real collaborators. */
final class NavigationPatternContext
{
    use \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ResolvedPatternStyle;

    private ?NavigationDefaultLinkPresentation $defaultLinkPresentation = null;

    /** @param (Closure(DOMElement): bool)|null $isHiddenPresentationScaffolding */
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerSession $session,
        // A probe context omits the collaborators below: it classifies the
        // source element without converting, projecting, or recording it.
        private readonly ?NavigationStyleProjector $navigationStyleProjector = null,
        private readonly ?NavigationToggleSuppressor $navigationToggleSuppressor = null,
        private readonly ?RuntimeIslandAnalyzer $runtimeIslands = null,
        private readonly ?SourceTargetProjectionState $sourceTargetProjection = null,
        private readonly ?SvgMaterializer $svgMaterializer = null,
        private readonly ?ProjectedNavigationConverter $projectedNavigation = null,
        private readonly NavigationUnderlineColorResolver $underlineColorResolver = new NavigationUnderlineColorResolver(),
        // A probe recognizes a menu only to classify its source element; the
        // conversion that emits the menu publishes its subjects.
        private readonly bool $publishesSubjects = true,
        private readonly ?Closure $isHiddenPresentationScaffolding = null,
        private readonly ?EmptyElementFootprint $emptyElementFootprint = null,
        private readonly ?Closure $withDeviceVisibility = null
    ) {
    }

    /**
     * A menu item is created from its link, so the devices its own list item
     * is captured for have to be stated on the item.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withItemDeviceVisibility(array $attrs, DOMElement $item): array
    {
        return null === $this->withDeviceVisibility ? $attrs : ($this->withDeviceVisibility)($attrs, $item);
    }

    /**
     * Keep competing captured rules on the same box. A focus outline does
     * not affect layout and belongs on the link with its padding. If a rule
     * needs the item for layout, leave the set on the list item Core adds.
     *
     * @param list<string> $classes
     * @return list<string>
     */
    public function directLinkPaddingClasses(DOMElement $anchor, array $classes): array
    {
        $matches = array_filter($classes, static fn(string $class): bool => str_starts_with($class, RuleMatchSelectorCompilation::CLASS_PREFIX));
        if (array() === $matches) return array();

        $hasPadding = false;
        $seen = array();
        $moved = array();
        foreach ($this->session->authorStyleAnalysis()->subjectRuleCandidates($anchor) as $rule) {
            foreach ($rule['selectors'] as $record) {
                $class = RuleMatchSelectorCompilation::compiledClassName($record['selector']);
                if (null === $class || !in_array($class, $matches, true)) continue;
                $seen[$class] = true;
                foreach ($rule['declarations'] as $property => $value) {
                    $moved[$property] = true;
                    if ('padding' === $property || str_starts_with($property, 'padding-')) {
                        $hasPadding = true;
                        continue;
                    }
                    if ('display' === $property && in_array(CssValueInspector::comparable($value), array('flex', 'inline-flex', 'block', 'inline-block'), true)) continue;
                    if (1 === preg_match('/^(?:border|background|box-shadow|outline|font|color|white-space|text-decoration|transition|min-height|align-items)(?:-|$)/', $property)) continue;
                    return array();
                }
            }
        }
        if (!$hasPadding || count($seen) !== count($matches)) return array();

        // A link taller than its text places that text with its own flex
        // layout. When another rule supplies that layout it stays on the list
        // item, so the height must stay there too.
        if (isset($moved['min-height'])) {
            $style = SourceDeclarations::parse($this->resolvedStyle($anchor));
            $display = CssValueInspector::comparable((string) ($style['display'] ?? ''));
            if (in_array($display, array('flex', 'inline-flex', 'grid', 'inline-grid'), true)
                && (!isset($moved['display']) || (isset($style['align-items']) && !isset($moved['align-items'])))) return array();
        }
        return array_values($matches);
    }

    public function isHiddenPresentationScaffolding(DOMElement $element): bool
    {
        return null !== $this->isHiddenPresentationScaffolding && ($this->isHiddenPresentationScaffolding)($element);
    }

    public function styleResolver(): StyleResolver { return $this->styleResolver; }
    public function session(): HtmlTransformerSession { return $this->session; }
    public function navigationStyleProjector(): ?NavigationStyleProjector { return $this->navigationStyleProjector; }
    public function toggleSuppressor(): ?NavigationToggleSuppressor { return $this->navigationToggleSuppressor; }
    public function runtimeIslands(): ?RuntimeIslandAnalyzer { return $this->runtimeIslands; }
    public function defaultLinkPresentation(): NavigationDefaultLinkPresentation { return $this->defaultLinkPresentation ??= new NavigationDefaultLinkPresentation($this->styleResolver, $this->session, $this->restingLabelColor(...)); }
    public function sourceTargetProjection(): ?SourceTargetProjectionState { return $this->sourceTargetProjection; }
    public function projectedNavigation(): ?ProjectedNavigationConverter { return $this->projectedNavigation; }
    public function underlineColorResolver(): NavigationUnderlineColorResolver { return $this->underlineColorResolver; }

    /**
     * Author-selector identities carried by a native navigation part, including
     * a retained label or a source list item replaced by Core's item.
     *
     * @return list<string>
     */
    public function sourcePresentationMarkers(DOMElement $element): array
    {
        $projections = $this->session->authorSelectorProjectionState();
        return array_values(array_filter(array_merge(
            $projections->semanticMarkersForPath($element->getNodePath() ?? ''),
            array($projections->tagMarker(strtolower($element->tagName)))
        )));
    }

    /** Block children lowered to spans need the same identity as inline carriers. */
    public function labelPresentationMarkers(DOMElement $element, DOMElement $anchor): array
    {
        $projections = $this->session->authorSelectorProjectionState();
        if (1 === preg_match('/^(?:' . NavigationItemExtractor::BLOCK_LEVEL_LABEL_TAGS . ')$/i', $element->tagName)
            // Icon/label composites already project their box onto the item.
            && 0 === $element->getElementsByTagName('svg')->length
            && !$this->ownsLabelTypography($element) && $this->hasNavigationSubjectPresentation($element)) {
            $path = $element->getNodePath() ?? '';
            $projections->ensureSemanticMarker($path);
        }
        $markers = $this->sourcePresentationMarkers($element);
        if (1 === preg_match('/^(?:' . NavigationItemExtractor::BLOCK_LEVEL_LABEL_TAGS . ')$/i', $element->tagName)
            && array() !== $projections->semanticMarkersForPath($element->getNodePath() ?? '')) {
            // Retagging changes the UA display from block to inline. Restore
            // only that default, below author CSS (including responsive display).
            $marker = $projections->ensureSemanticMarker($element->getNodePath() ?? '');
            $this->session->generatedSupportStylesheetState()->registerRichTextPresentationalHint(
                $marker, ':where(.' . $marker . '){display:block}'
            );
        } elseif ($this->ownsLabelTypography($element)) {
            // Typography boxes share one class, so they share one default.
            if ($this->sharesLineWithProjectedIcon($anchor)) {
                $markers[] = self::LABEL_ICON_TEXT_CLASS;
            }
            $this->session->generatedSupportStylesheetState()->registerRichTextPresentationalHint(
                self::LABEL_TYPOGRAPHY_BOX_CLASS,
                ':where(.' . self::LABEL_TYPOGRAPHY_BOX_CLASS . ':not(.' . self::LABEL_ICON_TEXT_CLASS . ')){display:block}'
            );
        }
        // Core KSES filters label style attributes at render time. Use the
        // same generated geometry owner as block boxes so inline offsets (in
        // particular inset and its logical forms) survive that filtering.
        $geometry = $this->styleResolver->inlineStyle()->inlineGeometryClassName($element);
        if ('' !== $geometry) $markers[] = $geometry;
        return $markers;
    }

    /**
     * A wrapper core/navigation flattens away: author rules that address it
     * land on each item that replaces it, through an engine carrier class
     * the items carry. The item class plus the carrier outranks Core's item
     * display, so a breakpoint `display:none` hides them. Returns the class.
     */
    public function recordFlattenedWrapperSubject(DOMElement $wrapper): string
    {
        $path = $wrapper->getNodePath() ?? '';
        if ( '' === $path ) {
            return '';
        }
        $projections = $this->session->authorSelectorProjectionState();
        $marker = $projections->ensureSemanticMarker($path);
        $projections->installInnerSubject($path, '.wp-block-navigation-item.' . $marker, '', false, true);

        return $marker;
    }

    /** Source list identity also survives when its landmark owns another block. */
    public function navigationListHostIdentity(DOMElement $element, ?DOMElement $list = null, ?string $rowGap = null): string
    {
        // A probe's block is discarded. A marker it installed would still
        // claim the list's author rules for a class no emitted block carries.
        if (!$this->publishesSubjects) {
            return '';
        }
        $boxMarker = $this->navigationListBoxMarker($list);
        if ('' !== $boxMarker && $list instanceof DOMElement && $element === $list->parentNode) {
            $this->session->authorSelectorProjectionState()->markNavigationListMergedWithParent($list->getNodePath() ?? '');
        }
        if ('' !== $boxMarker && null !== $rowGap && !$this->declaresColumns($list)) {
            // Core's flow layout does not render blockGap as a horizontal gap.
            // This projected list box supplies the flex row, so carry its gap
            // through the same support-style serializer as other rendered boxes.
            $gapStyle = array('spacing' => array('blockGap' => $rowGap));
            $declarations = $this->styleResolver->styleAttributeMapper()->serialize($gapStyle)['style'];
            $this->sourceTargetProjection?->record(SourceDom::elementSelector($list), '.wp-block-navigation.' . $boxMarker, $declarations);
        }
        if ('' !== $boxMarker && $list instanceof DOMElement) {
            $this->projectListSeparators($list, $boxMarker);
        }
        $identity = $this->sourceListHostIdentity($element);

        return trim($identity . ' ' . $boxMarker);
    }

    /**
     * Restate a row's breakpoint gaps where they beat its projected blockGap.
     *
     * A source row's resting gap becomes the navigation's
     * `style.spacing.blockGap`, which core renders as one-class container CSS
     * (`.wp-container-core-navigation-is-layout-<hash>{gap:…}`) printed after
     * the theme's stylesheets. The author's `@media(…){.menu{gap:…}}` still
     * reaches the block through its class, but with the same single class it
     * loses to that later container rule, so the resting gap stays on phones
     * (Automattic/blocks-engine#7859). Each screen-media gap that wins in the
     * source is restated under its conditions on the block's instance, with
     * the two classes that outrank the container rule.
     *
     * Only a declaration the source cascade lets win somewhere its conditions
     * hold is restated: a stronger resting rule keeps the block's blockGap.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withBreakpointNavigationGap(array $attrs, DOMElement $row, ?DOMElement $instanceSource = null): array
    {
        if (!$this->sourceTargetProjection instanceof SourceTargetProjectionState
            || '' === trim((string) ($attrs['style']['spacing']['blockGap'] ?? ''))
        ) {
            return $attrs;
        }
        $properties = array('gap', 'row-gap', 'column-gap');
        $variants = array();
        foreach ($this->session->sourceStyleResolutionState()->matchingRulesInCascadeOrder($row, 'conditional') as $rule) {
            $conditions = array_values(array_map('strval', $rule['conditions'] ?? array()));
            $declared = array_intersect_key(array_change_key_case($rule['declarations'] ?? array()), array_flip($properties));
            if (array() === $conditions || array() === $declared) continue;
            foreach ($conditions as $condition) {
                if (!preg_match('/^@media\s*(.+)$/is', $condition, $match) || !MediaCondition::targetsScreen($match[1])) continue 2;
            }
            $winning = $this->breakpointWinners($row, $conditions, array_map('strval', $declared));
            if (array() !== $winning) {
                $variants[] = array($conditions, $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($winning));
            }
        }
        if (array() === $variants) {
            return $attrs;
        }

        preg_match('/(?:^|\s)(blocks-engine-navigation-instance-[a-f0-9]{12}-[0-9]+)(?:\s|$)/', (string) ($attrs['className'] ?? ''), $existing);
        $scope = $existing[1] ?? $this->navigationInstance($row, serialize($variants), $instanceSource);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $scope);
        foreach ($variants as [$conditions, $declarations]) {
            $this->sourceTargetProjection->record(SourceDom::elementSelector($row), '.wp-block-navigation.' . $scope, $declarations, $conditions);
        }

        return $attrs;
    }

    /**
     * The declarations of one conditional rule that the source cascade lets
     * win at a viewport width where the rule's conditions hold.
     *
     * @param list<string> $conditions
     * @param array<string, string> $declared
     * @return array<string, string>
     */
    private function breakpointWinners(DOMElement $row, array $conditions, array $declared): array
    {
        $cascade = $this->styleResolver->cascade;
        foreach ($this->styleResolver->authorViewport->sampleWidths() as $width) {
            if (!$cascade->conditionsApplyAtViewport($conditions, $width)) continue;
            $resolved = $this->styleResolver->authorViewport->atViewport($row, array_keys($declared), $width);
            $winning = array();
            foreach ($declared as $property => $value) {
                $value = CssValueInspector::withoutImportant($value);
                if (CssValueInspector::comparable($value) === CssValueInspector::comparable((string) ($resolved[$property] ?? ''))) {
                    $winning[$property] = $value;
                }
            }
            if (array() !== $winning) {
                return $this->styleResolver->stylesheetRuleAnalyzer()->safeVisualDeclarations($winning);
            }
        }

        return array();
    }

    /** Marker for the native root that renders a source list's own box. */
    private function navigationListBoxMarker(?DOMElement $list): string
    {
        if (!$list instanceof DOMElement) return '';
        $columns = $this->declaresColumns($list);
        if (!$columns && !array_filter(\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState::NAVIGATION_LIST_BOX_PROPERTIES, fn(string $property): bool => !$this->styleResolver->conditionalStyle()->declaredPresentation($list, $property)->isEmpty())) {
            return '';
        }

        // Named like the menu's items: by the list and the rules that match
        // it, so the shared header's list carries one marker on every route.
        $projections = $this->session->authorSelectorProjectionState();
        $path = $list->getNodePath() ?? '';
        $display = $columns || $projections->isInlineFlowNavigationList($path) ? 'block' : $this->tableRowDisplay($list) ?? 'flex';
        $marker = $projections->installNavigationListBoxSubject($path, $display, $this->navigationSubjectMarker($list, 'list-box'));
        if ('flex' === $display) $this->recordStackedList($list, $marker);

        return $marker;
    }

    /**
     * A list that is a flex row at some widths and a plain block at others
     * stacks its items at the latter. The native root is a flex row at every
     * width, so it takes the list's block display where the source has it:
     * from the author's own `display:block`, or, where no rule sets a display,
     * from a baseline that every projected display rule overrides.
     *
     * Items that float or are inline make a row of a block list, which the
     * native flex row already stands for.
     */
    private function recordStackedList(DOMElement $list, string $marker): void
    {
        $items = SourceDom::elementElementChildren($list);
        if (count($items) < 2) return;
        $viewport = $this->styleResolver->authorViewport;
        $value = static fn(array $style, string $property): string => CssValueInspector::comparable(CssValueInspector::withoutImportant((string) ($style[$property] ?? '')));
        $row = $stacked = $undeclared = false;
        $edges = array_merge(array(0.0), $viewport->widthBreakpoints());
        foreach ($edges as $edge) {
            // One width per interval between breakpoints, inside its lower edge.
            $width = $edge + 0.5;
            $display = $value($viewport->atViewport($list, array('display'), $width), 'display');
            if ('flex' === $display) $row = true;
            if ('' !== $display && !CssValueInspector::isBlockLevelFlow($display)) continue;
            foreach ($items as $item) {
                $style = $viewport->atViewport($item, array('display', 'float', 'position'), $width);
                $itemDisplay = $value($style, 'display');
                if ('none' === $itemDisplay) continue;
                if (!in_array($value($style, 'float'), array('', 'none'), true)
                    || in_array($value($style, 'position'), array('absolute', 'fixed'), true)
                    || ('' !== $itemDisplay && !in_array($itemDisplay, array('flex', 'grid'), true) && !CssValueInspector::isBlockLevelFlow($itemDisplay))) return;
            }
            $stacked = true;
            if ('' === $display) $undeclared = true;
        }
        if (!$row || !$stacked) return;
        $this->session->authorSelectorProjectionState()->markNavigationListStacks($list->getNodePath() ?? '');
        if ($undeclared) $this->session->generatedSupportStylesheetState()->registerStackedNavigationList($marker);
    }

    /**
     * A list laid out as a table row of table-cell items sizes its cells with
     * automatic table layout: a label wider than its cell's authored share
     * widens that cell and the others give way, so no label wraps. Core's flex
     * row would hold every item at its share and wrap the long label, so the
     * root keeps the list's table display and the items stay its cells.
     */
    private function tableRowDisplay(DOMElement $list): ?string
    {
        $display = CssValueInspector::comparable(CssValueInspector::withoutImportant($this->styleResolver->authorViewport->reference($list, array('display'))['display'] ?? ''));
        if (!in_array($display, array('table', 'inline-table'), true)) return null;
        $items = 0;
        foreach ($list->childNodes as $item) {
            if (!$item instanceof DOMElement) continue;
            if ('table-cell' !== CssValueInspector::comparable(CssValueInspector::withoutImportant($this->styleResolver->authorViewport->reference($item, array('display'))['display'] ?? ''))) return null;
            ++$items;
        }
        return $items > 0 ? $display : null;
    }

    /**
     * Decorative link siblings cannot be children of a navigation-link block.
     * A uniform trailing glyph belongs on the native item instead, leaving its
     * label editable and its saved markup entirely owned by Core.
     */
    private function projectListSeparators(DOMElement $list, string $marker): void
    {
        $items = array();
        foreach ($list->childNodes as $item) {
            if ($item instanceof DOMElement) $items[] = $item;
        }
        if (count($items) < 2) return;
        $separators = array();
        $signature = null;
        foreach ($items as $index => $item) {
            $children = array();
            foreach ($item->childNodes as $child) {
                if ($child instanceof DOMElement) $children[] = $child;
                elseif ('' !== trim($child->textContent ?? '')) return;
            }
            if ('li' !== strtolower($item->tagName) || !isset($children[0]) || 'a' !== strtolower($children[0]->tagName)) return;
            if ($index === count($items) - 1 && 1 === count($children)) continue;
            if (2 !== count($children)) return;
            $separator = $children[1];
            $glyph = $separator->textContent ?? '';
            if ('true' !== strtolower($separator->getAttribute('aria-hidden')) || $separator->getElementsByTagName('*')->length > 0 || '' === trim($glyph)) return;
            $style = $this->styleResolver->stylesheetRuleAnalyzer()->safeVisualDeclarations($this->styleResolver->resolvedPresentationDeclarations($separator));
            $current = array($glyph, $style);
            if (null !== $signature && $signature !== $current) return;
            $signature = $current;
            $separators[] = $separator;
        }
        if (null === $signature) return;
        $target = 'nav.wp-block-navigation.' . $marker . ' .wp-block-navigation-item:not(:last-child)::after';
        // CSS string escaping also handles whitespace and control characters;
        // never interpolate source text as raw CSS syntax.
        $content = '"' . preg_replace_callback('/["\\\\\x00-\x1f\x7f]/', static fn(array $m): string => '\\' . dechex(ord($m[0])) . ' ', $signature[0]) . '"';
        $declarations = 'content:' . $content . ';' . $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($signature[1]);
        $this->sourceTargetProjection?->record(SourceDom::elementSelector($separators[0]), $target, $declarations);
        foreach ($separators as $separator) {
            $this->session->authorSelectorProjectionState()->installInnerSubject($separator->getNodePath() ?? '', $target);
        }
    }

    /**
     * Whether an author rule lays the source list's items out in columns.
     * Columns apply only to a block container, so such a list keeps a block
     * box where shown; any other shown list is the native root's flex row.
     * Read from the author rules: the resting cascade models no column layout.
     */
    private function declaresColumns(DOMElement $list): bool
    {
        $styles = $this->session->authorStyleAnalysis();
        foreach ($styles->styleRules() as $rule) {
            $columns = array_filter(array_intersect_key($rule['declarations'] ?? array(), array_flip(array('columns', 'column-count', 'column-width'))),
                static fn (string $value): bool => 1 !== preg_match('/^\s*auto(?:\s+auto)?\s*(?:!\s*important\s*)?$/i', $value));
            if (array() === $columns) continue;
            foreach ($rule['selectors'] ?? array() as $record) {
                $parsed = $record['parsed'] ?? array();
                if (!($parsed['supported'] ?? false)) continue;
                $match = $styles->selectorMatchCache()->matches($list, $record['selector'], $parsed);
                if (($match['supported'] ?? false) && ($match['matches'] ?? false)) return true;
            }
        }
        return false;
    }

    private function sourceListHostIdentity(DOMElement $element): string
    {
        if (!in_array(strtolower($element->tagName), array('ul', 'ol'), true)) return '';
        $styles = $this->session->authorStyleAnalysis();
        foreach ($styles->styleRules() as $rule) {
            foreach ($rule['selectors'] ?? array() as $record) {
                $parsed = $record['parsed'] ?? array();
                $compounds = $parsed['compounds'] ?? array();
                if (!($parsed['supported'] ?? false) || array() === $compounds) continue;
                $subject = $compounds[array_key_last($compounds)];
                $subjects = array();
                if (in_array(strtolower((string) ($subject['type'] ?? '')), array('ul', 'ol'), true)) {
                    $subjects[] = $element;
                } elseif (count($compounds) > 1 && '>' === ($parsed['combinators'][count($compounds) - 2] ?? null)
                    && in_array(strtolower((string) ($compounds[count($compounds) - 2]['type'] ?? '')), array('ul', 'ol'), true)) {
                    // An item rule through this list (`#menu > ul > li`) addresses
                    // the native root by the list's identity, then core's container.
                    foreach ($element->childNodes as $child) if ($child instanceof DOMElement) $subjects[] = $child;
                }
                foreach ($subjects as $candidate) {
                    $match = $styles->selectorMatchCache()->matches($candidate, $record['selector'], $parsed);
                    if (($match['supported'] ?? false) && ($match['matches'] ?? false)) { $projections = $this->session->authorSelectorProjectionState(); return implode(' ', $projections->semanticCarrierClasses($projections->ensureSemanticMarker($element->getNodePath() ?? ''), $element->getNodePath() ?? '')); }
                }
            }
        }
        return '';
    }

    /** Marks a block element inside a link label that paints the label text itself. */
    public const LABEL_TYPOGRAPHY_BOX_CLASS = 'blocks-engine-label-typography';

    /** Marks a typography box that stays on the line of its link's projected icon. */
    public const LABEL_ICON_TEXT_CLASS = 'blocks-engine-label-icon-text';

    /**
     * Marks a submenu whose source wrapper clips it to nothing at rest
     * (`height:0;overflow:hidden`). Core's single submenu list absorbs that
     * wrapper and the padded list inside it, so the closed list must drop its
     * block-axis padding and border to keep the source's zero footprint.
     */
    public const CLIPPED_SUBMENU_CLASS = 'blocks-engine-clipped-submenu';

    /**
     * Marks a navigation whose submenu labels are themselves the toggles: core's
     * click mode renders each label as a button, so its decorative icon (which
     * the source never paints) is hidden and the source's hover reveal restated.
     */
    public const LABEL_TOGGLE_SUBMENUS_CLASS = 'blocks-engine-label-toggle-submenus';

    /**
     * Marks a navigation imported with `showSubmenuIcon: false`, which core's
     * markup does not reveal: the editor stylesheet hides the icon core's
     * submenu block draws there regardless.
     */
    public const NO_SUBMENU_ICON_CLASS = 'blocks-engine-no-submenu-icon';

    /**
     * Marks a navigation whose open overlay keeps each submenu closed behind
     * its own toggle, as the source's phone menu does. The generated theme
     * reads it to stop core from expanding every submenu there. These markers
     * share the navigation prefix so that SharedNavigationRouteGates delivers
     * their rules to every route that adopts the menu.
     */
    public const OVERLAY_SUBMENU_TOGGLES_CLASS = 'blocks-engine-navigation-overlay-submenu-toggles';

    /** Starts the class that carries one source toggle's box and paint. */
    public const OVERLAY_SUBMENU_TOGGLE_PAINT_CLASS_PREFIX = 'blocks-engine-navigation-overlay-submenu-toggle-';

    /** Marks such a navigation whose source shows no toggle beside the menu laid out in the page. */
    public const OVERLAY_ONLY_SUBMENU_ICON_CLASS = 'blocks-engine-navigation-overlay-only-submenu-icon';

    /** Starts the class of a submenu the source keeps open on the pages of its section; `below-` follows where the parent's own page keeps it closed. */
    public const OPEN_SECTION_CLASS_PREFIX = 'blocks-engine-navigation-section-open-';

    /** Marks a submenu that opens inside the menu, as the source's does, instead of over it. The generated theme reads it. */
    public const IN_FLOW_SUBMENU_CLASS = RenderMetadataVocabulary::NAVIGATION_IN_FLOW_SUBMENU;

    /** Marks such a submenu that starts open on the pages of its section; `-below` leaves out the parent's own page. */
    public const IN_FLOW_SECTION_CLASS = 'blocks-engine-navigation-in-flow-section';

    /** @var array<string, true> Items whose submenu opens inside the menu, by path. */
    private array $inFlowSubmenus = array();

    /**
     * Marks a navigation whose source shows no submenu icon although a parent
     * in it links nowhere. Nothing but core's toggle can open that submenu from
     * a keyboard or by touch, so the toggle renders, unseen until it has focus.
     */
    public const UNSEEN_SUBMENU_TOGGLE_CLASS = 'blocks-engine-navigation-unseen-submenu-toggle';

    /**
     * Whether a block-level element inside a navigation link declares its own
     * text presentation. Such an element (a logo heading) is what paints the
     * label, so it must survive the label's inline reduction.
     */
    public function serializedInlineStyle(DOMElement $element, ?DOMElement $item = null): string
    {
        $style = $this->styleResolver->serializedInlineStyle($element);
        if (null === $item) return $style;

        // Core replaces the item's label wrappers. Keep the inline tokens they
        // supply in the anchor's scope, without overriding its own definitions.
        $properties = array();
        for ($node = $element->parentNode; $node instanceof DOMElement && !$node->isSameNode($item); $node = $node->parentNode) {
            $properties += $this->styleResolver->inlineStyle()->consumedInlineCustomProperties($node);
        }
        $properties = array_intersect_key($this->styleResolver->cascade->customProperties($element), $properties);
        return $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($properties) . (array() === $properties ? '' : ';') . $style;
    }

    public function ownsLabelTypography(DOMElement $element): bool
    {
        if ( 1 !== preg_match('/^(?:' . NavigationItemExtractor::BLOCK_LEVEL_LABEL_TAGS . ')$/i', $element->tagName) ) {
            return false;
        }
        // Resolve text leaves fully. A composite icon/label surface already has
        // its box projected onto the navigation item; preserve its established
        // presentation boundary instead of replaying that box inside the label.
        $hasElementChildren = false;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $hasElementChildren = true;
                break;
            }
        }
        $declarations = $hasElementChildren
            ? $this->styleResolver->presentationDeclarations($element)
            : $this->styleResolver->typography()->withoutRedundantInheritedTypography($element, SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($element)));
        foreach ( array( 'font-family', 'font-size', 'font-weight', 'letter-spacing', 'text-transform', 'color', 'line-height', 'font-style' ) as $property ) {
            if ( '' !== trim((string) ($declarations[ $property ] ?? '')) ) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, string> */
    public function resolvedDeclarations(DOMElement $element): array
    {
        return SourceDeclarations::parse($this->resolvedStyle($element));
    }

    /** The element's own presentation as block style attributes (colors, spacing, border). */
    public function resolvedStyleAttributes(DOMElement $element): array
    {
        return $this->styleResolver->styleAttributeMapper()->map($this->resolvedDeclarations($element))['style'] ?? array();
    }

    /**
     * The generated content (`::before`/`::after`) a source rule paints on this
     * element: unquoted, escape-decoded, and empty when nothing paints.
     */
    public function generatedPseudoContent(DOMElement $element, string $pseudo): string
    {
        $content = $this->styleResolver->pseudoElementDeclarations($element, $pseudo)['content'] ?? '';

        return self::decodeCssString(trim($this->styleResolver->customProperties->resolve($content, $element)));
    }

    /**
     * The margins and opacity of a pseudo-element, where a source rule states them.
     *
     * @return array<string, string>
     */
    public function pseudoSpacingAndOpacity(DOMElement $element, string $pseudo): array
    {
        $declared = $this->styleResolver->pseudoElementDeclarations($element, $pseudo);
        if ( isset($declared['margin']) && CssValueInspector::hasPositionalSides($declared['margin']) ) {
            list(, $right, , $left) = CssValueInspector::expandBoxShorthand($declared['margin']);
            $declared += array( 'margin-left' => $left, 'margin-right' => $right );
        }

        return array_intersect_key($declared, array( 'margin-left' => true, 'margin-right' => true, 'opacity' => true ));
    }

    /** The text of a CSS string; anything else, such as `url()`, is not text. */
    private static function decodeCssString(string $value): string
    {
        if ( 1 !== preg_match('/^([\'"])(.*)\1$/s', $value, $match) ) {
            return '';
        }

        return (string) preg_replace_callback(
            '/\\\\([0-9a-fA-F]{1,6})(?:\r\n|[ \t\r\n\f])?/',
            static function (array $match): string {
                $code = hexdec($match[1]);
                return $code > 0 && $code < 0x110000 ? mb_chr($code, 'UTF-8') : '';
            },
            $match[2]
        );
    }

    /** Horizontal border-box extent of a content-free box; unknown lengths refuse carry. */
    public function emptyBoxWidth(DOMElement $element): ?float
    {
        $declarations = $this->resolvedDeclarations($element);
        $mapped = $this->styleResolver->styleAttributeMapper()->map($declarations)['style'];
        $extent = 0.0;
        foreach (array('left', 'right') as $side) {
            $padding = CssLength::toPx((string) ($mapped['spacing']['padding'][$side] ?? '0'));
            $border = $mapped['border'][$side] ?? $mapped['border'] ?? array();
            $borderWidth = in_array($border['style'] ?? 'none', array('none', 'hidden'), true)
                ? 0.0 : CssLength::toPx((string) ($border['width'] ?? 'medium'));
            if (null === $padding || null === $borderWidth) return null;
            $extent += $padding + $borderWidth;
        }
        $widthValue = $declarations['width'] ?? 'auto';
        $width = 'auto' === $widthValue ? 0.0 : CssLength::toPx($widthValue);
        if (null === $width) return null;
        $boxSizing = (string) ($this->styleResolver->authorViewport->reference($element, array('box-sizing'))['box-sizing'] ?? 'content-box');
        return 'border-box' === $boxSizing ? max($extent, $width) : $extent + $width;
    }

    /**
     * The element's resolved style on routes where its item is not current:
     * rules that address current-item state do not apply, nor does the inline
     * style of an element that carries the current state itself.
     */
    public function restingStyle(DOMElement $element): string
    {
        $projections = $this->session->authorSelectorProjectionState();

        return $this->styleResolver->customProperties->resolve(
            $this->styleResolver->specificityResolvedPresentationStyle($element, $projections->selectsCurrentNavigationState(...), ! $this->carriesCurrentState($element)),
            $element
        );
    }

    /**
     * Whether a link without a colour of its own inherits exactly this one
     * where it is not current. False when a screen condition, an interaction
     * state or a token either redefines changes what it inherits, or when the
     * link's own colour reads such a token: the two then agree only at rest.
     */
    public function restsInColor(DOMElement $anchor, string $color): bool
    {
        $conditional = $this->styleResolver->conditionalStyle();
        $hex = CssColor::hex($color);
        if ( null === $hex || $conditional->readsConditionalCustomProperty($anchor, array( 'color' )) ) return false;
        for ( $node = $anchor->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            if ( $conditional->hasScreenConditionalStyleFamily($node, 'color')
                || $this->styleResolver->hasStateStyleFamily($node, 'color')
                || $conditional->readsConditionalCustomProperty($node, array( 'color' )) ) return false;
            $inherited = CssValueInspector::declared(SourceDeclarations::parse($this->restingStyle($node)), 'color');
            if ( ! in_array($inherited, array( '', 'inherit', 'unset', 'currentcolor' ), true) ) return $hex === CssColor::hex($inherited);
        }

        return false;
    }

    /**
     * The link text colour the source gives an element per condition, with
     * the unconditional colour it applies over
     * ({@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ConditionalStyleResolver::restatableTextColor()}).
     *
     * @param bool $atRest Resolve the colours the item has where it is not current.
     * @param string $shown The colour an element without an unconditional one shows.
     * @return array{base: string, conditional: array<string, string>}
     */
    public function conditionalTextColor(DOMElement $element, bool $atRest = false, string $shown = ''): array
    {
        $exclude = $atRest ? $this->session->authorSelectorProjectionState()->selectsCurrentNavigationState(...) : null;
        $inline = ! $atRest || ! $this->carriesCurrentState($element);
        $declared = SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($element, $exclude, $inline))['color'] ?? $shown;

        return $this->styleResolver->conditionalStyle()->restatableTextColor($element, $declared, $exclude, $inline);
    }

    /** Whether a navigation href names the document being compiled. */
    public function targetsCurrentDocument(string $href): bool
    {
        return ArtifactPath::targetsDocument($href, $this->session->sourcePath());
    }

    /**
     * Marker for a navigation anchor whose resolved box core/navigation-link
     * cannot keep on the element it styles.
     *
     * core renders the block's className on its item, where core's own
     * `.wp-block-navigation .wp-block-navigation-item` background rule
     * outranks the class utilities, and the rendered
     * `.wp-block-navigation-item__content` anchor receives neither the fill
     * nor the padding a source CTA styled through its own classes. The
     * anchor's resolved background and padding are carried here and restated
     * on that anchor by the projector; the padding sides the carry moves are
     * reset on the item to the source item's own winner, so the box is not
     * painted twice now that it lives on the anchor again.
     *
     * A declaration with media variants is not carried: a static restatement
     * would freeze the base breakpoint's value over every other width.
     *
     * Background and padding are never inherited, so a value resolved here was
     * owned by the source anchor itself: a box authored on the source list
     * item resolves nothing here and stays where the author put it.
     *
     * @param ?DOMElement $sourceItem The source element core's item stands in
     *                                for, when it is not the anchor itself.
     * @param bool $atRest Resolve the box the item has where it is not current.
     */
    public function navigationLinkBoxMarker(DOMElement $anchor, ?DOMElement $sourceItem, bool $atRest = false): string
    {
        $style = $atRest ? $this->restingStyle(...) : $this->resolvedStyle(...);
        // A side with media variants stays with the author rule: core renders
        // the source class on the item, where those variants still win.
        $declarations = $this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations($anchor, SourceDeclarations::parse($style($anchor)));
        $content = array();
        $paddingSides = array();
        $background = trim((string) ($declarations['background-color'] ?? $this->solidFill($declarations)));
        if ( $this->safeNavigationBoxValue('background-color', $background) ) {
            $content[] = 'background-color:' . $background;
            // The corners belong to the fill.
            $radius = trim((string) ($declarations['border-radius'] ?? ''));
            if ( CssValueInspector::isNonZero($radius) && $this->safeNavigationBoxValue('border-radius', $radius) ) {
                $content[] = 'border-radius:' . $radius;
            }
            // So does the space around the label.
            if ( isset($declarations['padding']) ) {
                $declarations += array_combine(array( 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' ), CssValueInspector::expandBoxShorthand($declarations['padding']));
            }
        }
        foreach ( array( 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' ) as $side ) {
            $value = trim((string) ($declarations[$side] ?? ''));
            if ( ! $this->safeNavigationBoxValue($side, $value) ) {
                continue;
            }
            $content[] = $side . ':' . $value;
            $paddingSides[] = $side;
        }
        if ( array() === $content ) {
            return '';
        }

        $reset = array();
        $itemDeclarations = null === $sourceItem
            ? array()
            : SourceDeclarations::parse($style($sourceItem));
        foreach ( $paddingSides as $side ) {
            $itemValue = trim((string) ( $itemDeclarations[$side] ?? '' ));
            $reset[] = $side . ':' . ( $this->safeNavigationBoxValue($side, $itemValue) ? $itemValue : '0' );
        }

        $marker = 'blocks-engine-navigation-link-box-' . hash('sha256', implode(';', $content));
        $this->session->generatedSupportStylesheetState()->registerNavigationLinkBox(
            $marker,
            implode(';', $content),
            implode(';', $reset)
        );

        return $marker;
    }

    /**
     * Marker for the padding of a link that has a submenu and no anchor
     * subject of its own. Core resets every link's padding in the open overlay
     * and the author's rule loses to that reset, so the projector restates the
     * source padding there, and only there.
     *
     * The padding is always the resting one, so an item serializes the same
     * marker on the routes where it is current.
     */
    public function navigationParentLinkPaddingMarker(DOMElement $anchor): string
    {
        $padding = $this->styleResolver->conditionalStyle()->restatablePadding(
            $anchor,
            $this->session->authorSelectorProjectionState()->selectsCurrentNavigationState(...),
            ! $this->carriesCurrentState($anchor)
        );
        if ( array() === $padding ) return '';
        $marker = NavigationStyleProjector::PARENT_LINK_PADDING_CLASS_PREFIX . hash('sha256', serialize($padding));
        $this->session->generatedSupportStylesheetState()->registerNavigationParentLinkPadding($marker, $padding);

        return $marker;
    }

    private function carriesCurrentState(DOMElement $element): bool
    {
        return $element->hasAttribute('aria-current') || MenuVocabulary::containsCurrentStateToken($element->getAttribute('class'));
    }

    /**
     * Carry a replaced disclosure glyph's own box, not the label or panel box.
     * Only a unique SVG outside the link and submenu is an unambiguous trigger;
     * failing that, a unique SVG trailing the link's label is its indicator.
     * A glyph the source hides at rest paints nothing and stands in for nothing.
     */
    public function submenuIconGeometryMarker(DOMElement $item, DOMElement $anchor, DOMElement $submenu): string
    {
        $candidates = array();
        foreach ( $item->getElementsByTagName('svg') as $svg ) {
            $excluded = false;
            for ( $node = $svg; $node instanceof DOMElement; $node = $node->parentNode ) {
                if ( $node->isSameNode($item) ) break;
                if ( $node->isSameNode($anchor) || $node->isSameNode($submenu) || $this->styleResolver->hiddenState()->isVisuallyHiddenAtRest($node) ) { $excluded = true; break; }
            }
            if ( ! $excluded ) $candidates[] = $svg;
        }
        $inAnchor = array() === $candidates;
        if ( $inAnchor ) $candidates = $this->trailingAnchorGlyphs($anchor);
        if ( 1 !== count($candidates) ) return '';
        $svg = $candidates[0];
        $container = $svg->parentNode;
        if ( ! $container instanceof DOMElement || ( ! $inAnchor && ( $container->isSameNode($item) || $container->isSameNode($anchor->parentNode) ) ) ) return '';
        $cell = $inAnchor ? '' : $this->submenuIconCellMarker($item, $anchor, $svg);
        if ( '' !== $cell ) return $cell;

        $properties = array('margin', 'padding', 'border', 'border-width', 'width', 'height', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width', 'box-sizing');
        // A glyph directly inside the link has no box of its own: the link's
        // box is the label's, which core's content already carries.
        $box = $container->isSameNode($anchor) ? array() : $this->styleResolver->authorViewport->reference($container, $properties);
        $glyph = $this->styleResolver->authorViewport->reference($svg, $properties);
        // CSS dimensions override the SVG's presentational width/height hints.
        foreach ( array('width', 'height') as $dimension ) {
            if ( ! isset($glyph[$dimension]) ) $glyph[$dimension] = $svg->getAttribute($dimension) . 'px';
        }
        $safe = static function (array $values) use ($properties): array {
            $result = array();
            foreach ( $properties as $property ) {
                $value = trim((string) ($values[$property] ?? ''));
                if ( 'border' === $property && 1 === preg_match('/^(0|[0-9]*\\.?[0-9]+px)\\s+solid\\s+(?:transparent|#0000)$/D', $value, $border) ) {
                    $result[$property] = $border[1] . ' solid transparent';
                } elseif ( 1 === preg_match('/^(?:(?:0|[0-9]*\\.?[0-9]+px)(?:\\s+(?:0|[0-9]*\\.?[0-9]+px)){0,3}|auto|border-box|content-box)$/D', $value) ) {
                    $result[$property] = $value;
                }
            }
            return $result;
        };
        $box = $safe($box);
        $glyph = $safe($glyph);
        if ( ! isset($glyph['width'], $glyph['height']) || ( array() === $box && ! $inAnchor ) ) return '';
        $serialize = static function (array $values): string {
            $css = '';
            foreach ( $values as $property => $value ) $css .= $property . ':' . $value . ';';
            return $css;
        };
        // Auto sizing lets the source glyph margins and container border form
        // an intrinsic box when the author did not specify an explicit width.
        $box = array_merge(array('width' => 'auto', 'height' => 'auto', 'margin' => '0', 'padding' => '0', 'border' => '0 solid transparent', 'box-sizing' => 'content-box', 'flex-shrink' => '0', 'display' => 'flex', 'align-items' => 'center', 'justify-content' => 'center'), $box);
        $glyph = array_merge(array('margin' => '0', 'padding' => '0', 'flex-shrink' => '0'), $glyph);
        $placement = $inAnchor ? array() : $this->outOfFlowSubmenuIconPlacement($item, $container);
        $box = array_merge($box, $placement, $inAnchor ? array() : $this->submenuIconColor($item, $container));
        $row = $inAnchor || array() !== $placement ? array() : $this->submenuIconRow($item, $anchor, $container, $box);
        if ( array() !== $row ) {
            unset($box['margin-top'], $box['margin-right'], $box['margin-bottom'], $box['margin-left']);
            $box['margin'] = $row['margin'];
        }
        // Core puts the icon beside the label, not inside it: the item takes
        // over the row in which the source lays out its text and its icon.
        if ( $inAnchor && in_array($this->cascadeDisplay($anchor, true), array('flex', 'inline-flex'), true) ) {
            $own = $this->styleResolver->authorViewport->reference($anchor, array('gap', 'column-gap', 'align-items'));
            $gap = trim((string) ($own['column-gap'] ?? $own['gap'] ?? ''));
            $align = trim((string) ($own['align-items'] ?? ''));
            $row = array('item' => 'display:flex;align-items:' . (1 === preg_match('/^(?:center|baseline|flex-start|flex-end|start|end)$/D', $align) ? $align : 'stretch')
                . (1 === preg_match('/^[0-9]*\\.?[0-9]+(?:px|r?em)$/D', $gap) ? ';column-gap:' . $gap : ''));
        }
        $marker = 'blocks-engine-submenu-icon-' . substr(hash('sha256', ( $row['item'] ?? '' ) . $serialize($box) . $serialize($glyph)), 0, 16);
        $this->session->generatedSupportStylesheetState()->registerNavigationSubmenuIconGeometry($marker, $serialize($box), $serialize($glyph), $row['item'] ?? '', $row['content'] ?? '');
        if ( array() === $placement ) $this->session->authorSelectorProjectionState()->markNavigationToggleRowItem($item->getNodePath() ?? '');
        return $marker;
    }

    /** Artwork for the Core toggle that replaces a captured button's trailing indicator. */
    public function submenuButtonArtwork(DOMElement $button): string
    {
        $svg = $this->trailingAnchorGlyphs($button)[0] ?? null;
        if (!$svg instanceof DOMElement || trim($button->textContent) === ''
            || !$svg->hasAttribute('aria-hidden') || 'true' !== $svg->getAttribute('aria-hidden')
            || !SvgMaterializer::isPassiveSvgMarkup($svg)
            || $this->styleResolver->hiddenState()->isVisuallyHiddenAtRest($svg)) return '';
        return SourceDom::outerHtml($svg);
    }

    /** Carry the colour of a wordless toggle link, whose glyph is a font character or a border, onto core's icon. */
    public function submenuToggleLinkColorMarker(DOMElement $item, DOMElement $toggle): string
    {
        $color = 'a' === strtolower($toggle->tagName) ? ($this->submenuIconColor($item, $toggle)['color'] ?? '') : '';
        if ( '' === $color ) return '';
        $marker = 'blocks-engine-submenu-icon-' . substr(hash('sha256', $color), 0, 16);
        $this->session->generatedSupportStylesheetState()->registerNavigationSubmenuIconGeometry($marker, 'color:' . $color . ';', '');
        return $marker;
    }

    /**
     * The box that paints a submenu panel: the panel itself, or the list
     * that alone fills an unpainted panel (`.panel>ul{background:#c40}`).
     */
    public function submenuPaintBox(DOMElement $submenu): DOMElement
    {
        for ( $box = $submenu; $box instanceof DOMElement; $box = $only ) {
            foreach ( SourceDeclarations::parse($this->resolvedStyle($box)) as $property => $value ) {
                if ( in_array($property, array( 'background', 'background-color' ), true) && CssValueInspector::backgroundPaints(CssValueInspector::withoutImportant($value)) ) return $box;
            }
            $only = 1 === $box->childElementCount && ! in_array(strtolower($box->tagName), array( 'ul', 'ol' ), true) ? $box->firstElementChild : null;
        }

        return $submenu;
    }

    /**
     * Carry the place of a panel the source places in the menu bar
     * (`.bar{position:relative}.panel{position:absolute;left:0;right:0}`).
     * Core positions every item, so its panel starts at the item. The boxes below the source's containing block lose their position
     * outside the open overlay, and the panel takes the author's offsets.
     */
    public function submenuPanelPlacementMarker(DOMElement $item, DOMElement $submenu): string
    {
        $values = function (DOMElement $box, array $properties): array {
            $values = array();
            foreach ( $this->styleResolver->authorViewport->atViewport($box, $properties, SubmenuPanelBox::WIDTH) as $property => $value ) $values[$property] = CssValueInspector::comparable(CssValueInspector::withoutImportant($value));
            return $values;
        };
        $positioned = static fn (array $style): bool => ! in_array($style['position'] ?? 'static', array( 'static', 'initial', 'unset' ), true);
        for ( $panel = $submenu; ! $positioned($style = $values($panel, array( 'position', 'top', 'right', 'bottom', 'left', 'width' ))); $panel = $panel->parentNode ) {
            if ( ! $panel->parentNode instanceof DOMElement || $panel->parentNode->isSameNode($item) ) return '';
        }
        $offset = static fn (string $side): bool => 1 === preg_match('/^-?(?:\d+|\d*\.\d+)(?:px|%)?$/D', $style[$side] ?? '');
        if ( 'absolute' !== $style['position'] || ( ! $offset('left') && ! $offset('right') ) ) return '';

        $menu = null;
        for ( $box = $panel->parentNode; $box instanceof DOMElement && ! $positioned($values($box, array( 'position' ))); $box = $box->parentNode ) {
            if ( 'nav' === strtolower($box->tagName) ) $menu = $box;
        }
        if ( ! $box instanceof DOMElement || $box->isSameNode($item) || SourceDom::elementContains($item, $box) ) return '';

        $place = '';
        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) if ( $offset($side) || in_array($side, array( 'left', 'right' ), true) ) $place .= $side . ':' . ( $offset($side) ? $style[$side] : 'auto' ) . '!important;';
        $list = strtolower($submenu->tagName) === 'ul' ? $submenu : ( $submenu->getElementsByTagName('ul')->item(0) ?? $submenu );
        $flow = $values($list, array( 'display', 'flex-direction' ));
        $entry = $list->firstElementChild instanceof DOMElement ? $values($list->firstElementChild, array( 'display', 'float' )) : array();
        if ( ( in_array($flow['display'] ?? '', array( 'flex', 'inline-flex' ), true) && ! str_starts_with($flow['flex-direction'] ?? 'row', 'column') )
            || in_array($entry['float'] ?? '', array( 'left', 'right' ), true) || str_starts_with($entry['display'] ?? '', 'inline') ) $place .= 'flex-direction:row!important;';

        $marker = 'blocks-engine-navigation-panel-place-' . substr(hash('sha256', $place . ( $menu ? 'nav' : '' )), 0, 16);
        $this->session->generatedSupportStylesheetState()->registerNavigationPanelPlacement($marker, $place, null !== $menu);

        return $marker;
    }

    /** Carry the open panel's own box: its size, spacing, frame and side ({@see SubmenuPanelBox}). */
    public function submenuPanelBoxMarker(DOMElement $item, DOMElement $submenu, bool $placedAboveItem): string
    {
        $box = (new SubmenuPanelBox($this->styleResolver, $this->session->sourceStyleResolutionState(), $item))->declarations($submenu, $placedAboveItem);
        if ( '' === $box ) return '';
        $marker = 'blocks-engine-navigation-panel-box-' . substr(hash('sha256', $box), 0, 16);
        $this->session->generatedSupportStylesheetState()->registerNavigationPanelBox($marker, $box);

        return $marker;
    }

    private static function px(float $length): string
    {
        return 0.0 === $length ? '0' : rtrim(rtrim(number_format($length, 4, '.', ''), '0'), '.') . 'px';
    }

    /**
     * Carry a dropdown the source keeps open on the pages of its own section
     * through a class it writes there (`.dropdown.open .panel{display:block}`).
     * Core renders the item current on those pages, so that is the state that
     * shows the panel, with the colour the class gives the item.
     */
    public function openSectionMarker(DOMElement $item, DOMElement $submenu): string
    {
        $section = SourceDom::tokens($item->getAttribute(RouteStateProjector::CURRENT_SECTION_ATTRIBUTE));
        $classes = array_values(array_unique(array_merge($section, SourceDom::tokens($item->getAttribute(RouteStateProjector::OPEN_SECTION_ATTRIBUTE)))));
        if ( array() === $classes ) return '';
        $values = function (DOMElement $box, array $properties, array $classes) use ($item): array {
            return array_map(
                static fn (string $value): string => CssValueInspector::comparable(CssValueInspector::withoutImportant($value)),
                $this->styleResolver->authorViewport->atViewport($box, $properties, SubmenuPanelBox::WIDTH, stateClasses: $classes, stateElement: $item)
            );
        };
        $hides = static function (array $style): bool {
            return 'none' === ($style['display'] ?? '') || in_array($style['visibility'] ?? '', array( 'hidden', 'collapse' ), true)
                || CssValueInspector::isZeroLength($style['opacity'] ?? '') || CssValueInspector::isZeroLength($style['height'] ?? '') || CssValueInspector::isZeroLength($style['max-height'] ?? '');
        };
        $visibility = array( 'display', 'visibility', 'opacity', 'height', 'max-height' );
        if ( ! $hides($values($submenu, $visibility, array())) || $hides($values($submenu, $visibility, $classes)) ) return '';

        // Closed on the parent's own page, open on those its submenu names.
        $below = $section !== $classes && ( array() === $section || $hides($values($submenu, $visibility, $section)) );
        // Inside the menu, core's own toggle state shows the panel.
        if ( isset($this->inFlowSubmenus[$item->getNodePath() ?? '']) ) return self::IN_FLOW_SECTION_CLASS . ( $below ? '-below' : '' );
        $paint = '';
        $painted = $values($item, array( 'background', 'background-color' ), $classes);
        if ( $painted !== $values($item, array( 'background', 'background-color' ), array()) ) {
            foreach ( $painted as $property => $value ) if ( ! str_contains($value, 'url(') ) $paint .= $property . ':' . $value . ';';
        }
        $marker = self::OPEN_SECTION_CLASS_PREFIX . ( $below ? 'below-' : '' ) . substr(hash('sha256', $paint), 0, 16);
        $this->session->generatedSupportStylesheetState()->registerNavigationOpenSection($marker, $paint, $below);

        return $marker;
    }

    /**
     * Carry a submenu that opens inside the menu, moving the entries below it
     * down (`.sub{display:none}.item.open>.sub{display:block}`), behind a toggle
     * of its own. Core would lay it over the menu as a flyout. Core's toggle
     * says whether it is open; on the pages of its own section it starts open
     * where the source's does.
     */
    public function inFlowSubmenuMarker(DOMElement $item, DOMElement $submenu, ?DOMElement $toggle): string
    {
        $width = StyleResolver::MOBILE_REFERENCE_WIDTH;
        $read = fn (DOMElement $box, array $properties, array $classes = array()): array => array_map(
            fn (string $value): string => trim($this->styleResolver->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($value), $box, $width)),
            array() === $classes ? $this->styleResolver->authorViewport->atViewport($box, $properties, $width)
                : $this->styleResolver->authorViewport->atViewport($box, $properties, $width, stateClasses: $classes, stateElement: $item)
        );
        $list = $submenu->parentNode?->isSameNode($item) ? $item->parentNode : null;
        if ( ! $toggle instanceof DOMElement || ! $list instanceof DOMElement || ! in_array(strtolower($submenu->tagName), array( 'ul', 'ol' ), true) || $this->revealsSubmenuOnItemState($item, $submenu) ) return '';
        $panel = $read($submenu, array( 'display', 'position', 'float' ));
        // Laid over the page in the wide menu, it is a flyout there.
        $wide = CssValueInspector::comparable(CssValueInspector::withoutImportant($this->styleResolver->authorViewport->atViewport($submenu, array( 'position' ), SubmenuPanelBox::WIDTH)['position'] ?? 'static'));
        if ( in_array($wide, array( 'absolute', 'fixed' ), true) ) return '';
        $menu = $read($list, array( 'display', 'flex-direction' ));
        $entry = $read($item, array( 'display', 'float' ));
        if ( 'none' !== ($panel['display'] ?? '') || ! in_array($panel['position'] ?? 'static', array( 'static', 'relative' ), true)
            || ! in_array($menu['display'] ?? 'block', array( 'block', 'flow-root' ), true) && ! CssValueInspector::isFlexColumn($menu)
            || ! in_array($entry['display'] ?? 'list-item', array( 'block', 'list-item', 'flow-root', 'flex', 'grid' ), true) || 'none' !== ($entry['float'] ?? 'none') ) return '';

        $padding = $this->pxSides($read($submenu, array( 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' )), 'padding');
        if ( null === $padding ) return '';
        $declarations = 'padding:' . implode(' ', array_map(self::px(...), $padding)) . '!important;';
        $paint = $read($submenu, array( 'background', 'background-color' ));
        if ( array() === array_filter($paint, CssValueInspector::backgroundPaints(...)) ) $declarations .= 'background-color:transparent;';
        // The glyph's turn, in the state the source writes on its open item.
        $turn = '';
        $classes = SourceDom::tokens($item->getAttribute(RouteStateProjector::OPEN_SECTION_ATTRIBUTE) . ' ' . $item->getAttribute(RouteStateProjector::CURRENT_SECTION_ATTRIBUTE));
        foreach ( array() === $classes ? array() : $toggle->getElementsByTagName('svg') as $svg ) {
            for ( $box = $svg; $box instanceof DOMElement && ! $box->isSameNode($item) && '' === $turn; $box = $box->parentNode ) {
                $value = $read($box, array( 'transform' ), $classes)['transform'] ?? '';
                if ( 1 !== preg_match('/^(?:(?:rotate|scale|scaleX|scaleY)\([-0-9.a-z, ]+\)\s*)+$/D', $value) || $value === ($read($box, array( 'transform' ))['transform'] ?? '') ) continue;
                // Core's glyph turns around its own middle, the source's around the middle of the line it stands on.
                $drop = $box->isSameNode($svg) ? 0.0 : $this->submenuGlyphDrops[$item->getNodePath() ?? ''] ?? 0.0;
                $turn = $value . ( 0.0 === $drop ? '' : ' translateY(' . self::px($drop) . ')' );
            }
        }
        $marker = self::IN_FLOW_SUBMENU_CLASS . '-' . substr(hash('sha256', $declarations . $turn), 0, 16);
        $this->session->generatedSupportStylesheetState()->registerNavigationInFlowSubmenu($marker, $declarations, $turn);
        $this->inFlowSubmenus[$item->getNodePath() ?? ''] = true;

        return self::IN_FLOW_SUBMENU_CLASS . ' ' . $marker;
    }

    /**
     * The colour a box between the item and its glyph paints the glyph with.
     * Core's toggle is a child of the item, beside that box, so it inherits
     * only the item's own colour. A colour that changes with the viewport stays
     * with the author rule, and a current item keeps its resting colour, so
     * every route serializes the same marker.
     *
     * @return array<string, string>
     */
    private function submenuIconColor(DOMElement $item, DOMElement $container): array
    {
        for ( $box = $container; $box instanceof DOMElement && ! $box->isSameNode($item); $box = $box->parentNode ) {
            $color = $this->restingDeclaration($box, 'color');
            if ( array() !== $this->conditionalTextColor($box, true)['conditional'] || 1 === preg_match('~[{}<>;]|/\*|url\s*\(~i', $color) ) return array();
            if ( '' !== $color ) return $color === $this->restingDeclaration($item, 'color') ? array() : array('color' => $color);
        }

        return array();
    }

    /**
     * An absolutely positioned glyph box sits beside the label, outside its
     * row (Google Sites places the chevron in the item box's left padding).
     * Core's toggle is a child of the item, so the source insets are re-based
     * from the glyph's containing block onto the item. Core's item is a flex
     * item and contains its children's margins, so the containing block sits
     * inside it by the margins, borders and padding of the boxes between them:
     * lengths shift by that offset, and percentages are rescaled from the
     * containing block to the item. A containing block outside the item, or
     * edges that are not px lengths, keep the toggle in Core's row.
     *
     * @return array<string, string>
     */
    private function outOfFlowSubmenuIconPlacement(DOMElement $item, DOMElement $container): array
    {
        $read = fn(DOMElement $element, array $properties): array => $this->styleResolver->authorViewport->reference($element, $properties);
        $own = $read($container, array('position', 'left', 'right', 'top', 'bottom', 'transform'));
        if ( 'absolute' !== strtolower(trim((string) ($own['position'] ?? ''))) ) return array();

        $chain = array();
        $containingBlock = null;
        for ( $node = $container->parentNode; $node instanceof DOMElement && ! $node->isSameNode($item); $node = $node->parentNode ) {
            $chain[] = $node;
            if ( null === $containingBlock && 'static' !== strtolower(trim((string) ($read($node, array('position'))['position'] ?? 'static'))) ) $containingBlock = $node;
        }
        if ( ! $node instanceof DOMElement ) return array();
        $chain = null === $containingBlock ? array() : array_slice($chain, (int) array_search($containingBlock, $chain, true));

        $edgeProperties = array('margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border-width', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width');
        // The item's padding edge is the reference; the containing block's
        // own padding edge is the target.
        $itemPadding = $this->pxSides($read($item, $edgeProperties), 'padding');
        if ( null === $itemPadding ) return array();
        $offset = array_combine(array('top', 'right', 'bottom', 'left'), $itemPadding);
        foreach ( $chain as $box ) {
            $declarations = $read($box, $edgeProperties);
            $margin = $this->pxSides($declarations, 'margin');
            $padding = $this->pxSides($declarations, 'padding');
            $border = $this->pxSides($declarations, 'border-width');
            if ( null === $margin || null === $padding || null === $border ) return array();
            foreach ( array('top', 'right', 'bottom', 'left') as $index => $side ) {
                $offset[$side] += $margin[$index] + $border[$index] + ( $box->isSameNode($containingBlock) ? 0 : $padding[$index] );
            }
        }

        $placement = array('position' => 'absolute');
        $number = static fn(float $value): string => rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.') ?: '0';
        foreach ( array('left' => 'right', 'right' => 'left', 'top' => 'bottom', 'bottom' => 'top') as $side => $opposite ) {
            $value = strtolower(trim((string) ($own[$side] ?? '')));
            if ( '' === $value || 'auto' === $value ) continue;
            if ( 1 === preg_match('/^(-?[0-9]*\\.?[0-9]+)px$|^0$/D', $value, $match) ) {
                $placement[$side] = $number((float) ($match[1] ?? 0) + $offset[$side]) . 'px';
            } elseif ( 1 === preg_match('/^(-?[0-9]*\\.?[0-9]+)%$/D', $value, $match) ) {
                $share = (float) $match[1] / 100;
                $shift = $offset[$side] - $share * ( $offset[$side] + $offset[$opposite] );
                $placement[$side] = 0.0 === $shift ? $value : 'calc(' . $value . ' + ' . $number($shift) . 'px)';
            } else {
                return array();
            }
        }
        $transform = trim((string) ($own['transform'] ?? ''));
        if ( 1 === preg_match('/^(?:translate[XY]?\(\s*-?[0-9.]+(?:px|%)?(?:\s*,\s*-?[0-9.]+(?:px|%)?)?\s*\)\s*)+$/D', $transform) ) $placement['transform'] = $transform;
        return $placement;
    }

    /**
     * Side lengths in px (top, right, bottom, left); null when one is not a px length.
     *
     * @param array<string, string> $declarations
     * @return ?array{float, float, float, float}
     */
    private function pxSides(array $declarations, string $property): ?array
    {
        $values = isset($declarations[$property]) ? CssValueInspector::expandBoxShorthand((string) $declarations[$property]) : array('0', '0', '0', '0');
        foreach ( array('top', 'right', 'bottom', 'left') as $index => $side ) {
            $longhand = 'border-width' === $property ? 'border-' . $side . '-width' : $property . '-' . $side;
            if ( isset($declarations[$longhand]) ) $values[$index] = (string) $declarations[$longhand];
        }
        $lengths = array();
        foreach ( $values as $value ) {
            if ( 1 !== preg_match('/^(-?[0-9]*\\.?[0-9]+)px$|^0$/D', trim($value), $match) ) return null;
            $lengths[] = (float) ($match[1] ?? 0);
        }
        return $lengths;
    }

    /**
     * The row a source list item that stacks its children lays its label and
     * glyph out in, when that row is a flex box inside the item
     * (`<li><div class="row"><a>…</a><span><svg/></span></div>`). Core's
     * toggle stands beside the box, not in it, so the item takes over the row and the toggle steps over the
     * row's end padding to the place the glyph had.
     *
     * @param array<string, string> $toggle The toggle's own box.
     * @return array{item: string, content: string, margin: string}|array{}
     */
    private function submenuIconRow(DOMElement $item, DOMElement $anchor, DOMElement $container, array $toggle): array
    {
        $row = $container->parentNode;
        if ( ! $row instanceof DOMElement || $row->isSameNode($item) || true !== $row->parentNode?->isSameNode($item) || ! str_starts_with((string) $anchor->getNodePath(), $row->getNodePath() . '/') ) return array();
        $conditional = $this->styleResolver->conditionalStyle();
        $properties = array('display', 'flex-direction', 'justify-content', 'align-items', 'gap', 'column-gap', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left');
        foreach ( $properties as $property ) {
            if ( $conditional->declaredPresentation($row, $property)->isConditional() ) return array();
        }
        $itemDisplay = $conditional->declaredPresentation($item, 'display');
        $own = $this->styleResolver->authorViewport->reference($row, $properties);
        $read = static fn (string $property, string $default): string => CssValueInspector::comparable(CssValueInspector::withoutImportant((string) ($own[$property] ?? $default)));
        $padding = $this->pxSides($own, 'padding');
        $margin = $this->pxSides($toggle, 'margin');
        $gap = $this->pxSides(array('padding' => $read('column-gap', $read('gap', '0'))), 'padding');
        if ( $itemDisplay->isConditional() || ! in_array(CssValueInspector::comparable($itemDisplay->resolvedValue()), array('', 'block', 'list-item', 'flow-root'), true) || null === $padding || null === $margin || null === $gap
            || 'flex' !== $read('display', '') || 'row' !== $read('flex-direction', 'row')
            || 1 !== preg_match('/^(?:normal|flex-start|flex-end|start|end|center|space-between)$/D', $justify = $read('justify-content', 'normal'))
            || 1 !== preg_match('/^(?:normal|stretch|flex-start|flex-end|start|end|center)$/D', $align = $read('align-items', 'normal')) ) {
            return array();
        }

        return array(
            'item' => 'display:flex;justify-content:' . $justify . ';align-items:' . $align . ';',
            // A row that spreads its items gives the label the room between them.
            'content' => 'space-between' === $justify ? 'flex:1 1 0;min-width:0;' : '',
            'margin' => implode(' ', array_map(
                static fn (float $length): string => 0.0 === $length ? '0' : rtrim(rtrim(number_format($length, 4, '.', ''), '0'), '.') . 'px',
                array($margin[0] + $padding[0], $margin[1] + $padding[1], $margin[2] + $padding[2], $margin[3] + end($gap) - $padding[1])
            )),
        );
    }

    /**
     * Carry a glyph whose toggle is a cell of a grid row beside its label
     * (`.row{display:grid;grid-template-columns:50px 1fr 50px}`). Core's toggle
     * follows the row, so on its own it drops below the label. The item takes
     * the row's tracks: the row spans them all, core's toggle takes the cell of
     * the source's, and the submenu the line below. The glyph is the source's
     * own drawing, in the size its box gives an SVG that states none.
     */
    private function submenuIconCellMarker(DOMElement $item, DOMElement $anchor, DOMElement $svg): string
    {
        if ( ! $this->svgMaterializer instanceof SvgMaterializer ) return '';
        $width = StyleResolver::MOBILE_REFERENCE_WIDTH;
        $read = function (DOMElement $box, array $properties) use ($width): array {
            return array_map(
                fn (string $value): string => trim($this->styleResolver->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($value), $box, $width)),
                $this->styleResolver->authorViewport->atViewport($box, $properties, $width)
            );
        };
        for ( $cell = $svg; $cell->parentNode instanceof DOMElement && ! $cell->parentNode->parentNode?->isSameNode($item); $cell = $cell->parentNode );
        $row = $cell->parentNode;
        if ( ! $row instanceof DOMElement || $cell->isSameNode($svg) || ! str_starts_with((string) $anchor->getNodePath(), $row->getNodePath() . '/') || SourceDom::elementContains($cell, $anchor) ) return '';
        $grid = $read($row, array( 'display', 'grid-template-columns', 'grid-template-areas', 'column-gap', 'gap', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'margin', 'margin-left', 'margin-right', 'font-size', 'font' ));
        $safe = static fn (string $value): bool => 1 === preg_match('/^[A-Za-z0-9.%+*\\/() ,"_-]+$/D', $value) && ! str_contains($value, 'var(');
        $columns = $grid['grid-template-columns'] ?? '';
        if ( 'grid' !== ($grid['display'] ?? '') || ! $safe($columns) || isset($grid['font-size']) || isset($grid['font'])
            || array( 0.0, 0.0, 0.0, 0.0 ) !== $this->pxSides($grid, 'padding') || array( 0.0, 0.0, 0.0, 0.0 ) !== $this->pxSides($grid, 'margin') ) return '';
        $place = $read($cell, array( 'grid-area', 'grid-column', 'grid-column-start', 'display', 'flex-direction', 'justify-content', 'align-items' ));
        $track = '';
        foreach ( array( 'grid-area', 'grid-column', 'grid-column-start' ) as $property ) if ( isset($place[$property]) && $safe($place[$property]) ) $track .= $property . ':' . $place[$property] . ';';
        if ( '' === $track ) return '';
        $rowTracks = 'display:grid!important;grid-template-columns:' . $columns . ';';
        foreach ( array( 'grid-template-areas', 'gap', 'column-gap' ) as $property ) if ( isset($grid[$property]) && $safe($grid[$property]) ) $rowTracks .= $property . ':' . $grid[$property] . ';';

        // The box that sizes the drawing, and the margins around it.
        $size = array_map('floatval', preg_split('/[\s,]+/', trim($svg->getAttribute('viewBox') ?: $svg->getAttribute('viewbox'))) ?: array());
        if ( 4 !== count($size) || $size[2] <= 0 || $size[3] <= 0 ) return '';
        $own = $read($svg, array( 'width', 'height' ));
        $drawn = $this->pxLength($own['width'] ?? $svg->getAttribute('width'), $svg);
        $margins = array( 0.0, 0.0, 0.0, 0.0 );
        for ( $box = $svg->parentNode; $box instanceof DOMElement && ! $box->isSameNode($cell); $box = $box->parentNode ) {
            $values = $read($box, array( 'width', 'min-width', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left' ));
            $margin = $this->pxSides($values, 'margin');
            if ( null === $margin ) return '';
            foreach ( $margin as $index => $length ) $margins[$index] += $length;
            $bounds = array_filter(array( $this->pxLength($values['width'] ?? '', $box), $this->pxLength($values['min-width'] ?? '', $box) ), static fn (?float $length): bool => null !== $length);
            if ( null === $drawn && array() !== $bounds ) $drawn = max($bounds);
        }
        if ( null === $drawn || $drawn <= 0 ) return '';
        $height = $this->pxLength($own['height'] ?? $svg->getAttribute('height'), $svg) ?? $drawn * $size[3] / $size[2];
        $markup = $this->svgMaterializer->standaloneSvgMarkup($svg);
        if ( '' === $markup || ! SourceDom::isSafeSvgContent($markup) ) return '';
        $image = 'url("data:image/svg+xml,' . rawurlencode(SvgMaterializer::ensureSvgImageNamespace($markup)) . '") center/100% 100% no-repeat';

        $box = $track . 'align-self:stretch;width:auto;height:auto;min-width:0;margin:0;padding:0;border:0 solid transparent;';
        foreach ( array_merge(array( 'display' => 'flex', 'justify-content' => 'center', 'align-items' => 'center' ), array_filter($place, static fn (string $value): bool => 1 === preg_match('/^[a-z -]+$/D', $value))) as $property => $value ) {
            if ( ! str_starts_with($property, 'grid') ) $box .= $property . ':' . $value . ';';
        }
        $color = $this->projectedNavigation?->sourceGlyphColor($svg->parentNode instanceof DOMElement ? $svg->parentNode : $svg) ?? '';
        $glyph = 'flex:none;width:' . self::px($drawn) . ';height:' . self::px($height) . ';margin:' . implode(' ', array_map(self::px(...), $margins)) . ';padding:0;';
        // A drawing in one colour is a mask over it, so the colour can follow the text.
        $glyph .= self::paintsOnlyInTextColor($svg, $markup) || '' !== $color
            ? 'background-color:' . ( '' === $color ? 'currentColor' : $color ) . ';-webkit-mask:' . $image . ';mask:' . $image . ';'
            : 'background:' . $image . ';';
        $centred = $place + array( 'justify-content' => 'center', 'align-items' => 'center' );
        $drop = 'center' === $centred[ str_starts_with($place['flex-direction'] ?? '', 'column') ? 'justify-content' : 'align-items' ] ? $this->glyphDropInLine($svg, $cell, $height, $read) : 0.0;
        if ( $drop > 0 ) $this->submenuGlyphDrops[$item->getNodePath() ?? ''] = $drop;
        $marker = 'blocks-engine-submenu-icon-' . substr(hash('sha256', $rowTracks . $box . $glyph), 0, 16);
        $this->session->generatedSupportStylesheetState()->registerNavigationSubmenuIconGeometry($marker, $box, $glyph, $rowTracks, 'grid-area:1/1/2/-1;min-width:0;', true);
        $this->session->authorSelectorProjectionState()->markNavigationToggleRowItem($item->getNodePath() ?? '');

        return $marker;
    }

    /** @var array<string, float> How far each drawn submenu glyph stands below the middle of its line, in px, by item path. */
    private array $submenuGlyphDrops = array();

    /**
     * How far an inline drawing stands below the middle of the line that holds
     * it. It stands on the baseline, as a capital letter does, and a font puts
     * a capital, about 0.7em high, in the middle of its line. 0 for a drawing
     * that is no lower than a capital, or stands on no line of its own.
     *
     * @param callable(DOMElement, list<string>): array<string, string> $read
     */
    private function glyphDropInLine(DOMElement $svg, DOMElement $cell, float $height, callable $read): float
    {
        $line = $svg->parentNode;
        if ( ! $line instanceof DOMElement || $line->isSameNode($cell) || true !== $line->parentNode?->isSameNode($cell) || '' !== trim($line->textContent) ) return 0.0;
        $own = $read($svg, array( 'display', 'position', 'float', 'vertical-align' ));
        $box = $read($line, array( 'display', 'height', 'min-height', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' ));
        if ( ! in_array($own['display'] ?? 'inline', array( 'inline', 'inline-block' ), true) || 'baseline' !== ($own['vertical-align'] ?? 'baseline') || isset($own['position']) || isset($own['float'])
            || 'block' !== ($box['display'] ?? ('div' === strtolower($line->tagName) ? 'block' : 'inline')) || isset($box['height']) || isset($box['min-height']) || array( 0.0, 0.0, 0.0, 0.0 ) !== $this->pxSides($box, 'padding') ) return 0.0;
        $size = $this->pxLength('1em', $line);

        return null === $size ? 0.0 : max(0.0, ( 0.7 * $size - $height ) / 2);
    }

    /** A length in px, `em` read from the px font size around it, or null. */
    private function pxLength(string $value, DOMElement $element): ?float
    {
        if ( 1 !== preg_match('/^([0-9]*\.?[0-9]+)(px|em)?$/D', trim($value), $match) || ( ! isset($match[2]) && 0.0 !== (float) $match[1] && ! $element->hasAttribute('viewBox') ) ) return null;
        if ( 'em' !== ($match[2] ?? 'px') ) return (float) $match[1];
        for ( $box = $element; $box instanceof DOMElement; $box = $box->parentNode ) {
            $size = $this->styleResolver->authorViewport->collapsed($box, array( 'font-size' ))['font-size'] ?? '';
            if ( '' !== $size ) return 1 === preg_match('/^([0-9]*\.?[0-9]+)px$/D', CssValueInspector::withoutImportant($size), $font) ? (float) $match[1] * (float) $font[1] : null;
        }

        return null;
    }

    /**
     * The link's SVGs when it has exactly one and no label text follows it.
     *
     * @return list<DOMElement>
     */
    private function trailingAnchorGlyphs(DOMElement $anchor): array
    {
        $svgs = array();
        foreach ( $anchor->getElementsByTagName('svg') as $svg ) $svgs[] = $svg;
        if ( 1 !== count($svgs) ) return array();
        for ( $node = $svgs[0]; $node instanceof DOMElement && ! $node->isSameNode($anchor); $node = $node->parentNode ) {
            for ( $next = $node->nextSibling; null !== $next; $next = $next->nextSibling ) {
                if ( '' !== trim($next->textContent) ) return array();
            }
        }
        return $svgs;
    }

    /** @var array<string, true> Source submenu toggles that paint their own indicator. */
    private array $submenuToggleIndicators = array();

    /** @var array<string, true> Source submenu parents that paint no indicator of their own and carry no disclosure control. */
    private array $unindicatedSubmenuParents = array();

    /** @var array<string, bool> Source submenu parent labels, true when the label is the submenu's indicator-free, hover-revealed toggle. */
    private array $submenuParentLabels = array();

    private ?NavigationRowLayout $rowLayout = null;

    /**
     * Whether the source submenu takes no space until its item's hover/focus
     * reveals it: a zero height or max-height that clips its content.
     */
    public function clipsSubmenuAtRest(DOMElement $item, DOMElement $submenu): bool
    {
        $zero = false;
        foreach ( array( 'height', 'max-height' ) as $property ) {
            $zero = $zero || CssValueInspector::isZeroLength($this->styleResolver->conditionalStyle()->declaredPresentation($submenu, $property)->base());
        }
        if ( ! $zero ) return false;
        // Overflow is structural, outside the visual rule store; read the author's own declarations.
        $clips = false;
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($submenu, array( 'overflow', 'overflow-y' )) as $values ) {
            foreach ( $values as $value ) {
                $clips = $clips || 1 === preg_match('/^(?:hidden|clip)\b/', CssValueInspector::comparable($value));
            }
        }
        return $clips && $this->revealsSubmenuOnItemState($item, $submenu);
    }

    /**
     * Whether the source reveals the submenu through an interaction state on
     * its item (`li:hover .subnav{height:auto}`): the submenu opens on
     * hover/focus, so the item's label is a hover target, not a toggle.
     */
    public function revealsSubmenuOnItemState(DOMElement $item, DOMElement $submenu): bool
    {
        foreach ( $this->session->sourceStyleResolutionState()->revealStateRules() as $rule ) {
            if ( ! in_array((string) ($rule['state'] ?? ''), array( 'hover', 'focus', 'focus-within' ), true) ) continue;
            $revealed = array_intersect_key((array) ($rule['declarations'] ?? array()), array_flip(array( 'display', 'visibility', 'height', 'max-height', 'opacity' )));
            if ( array() === $revealed
                || ! $this->session->sourceStyleResolutionState()->matches($submenu, (string) ($rule['base_selector'] ?? ''))
                || ! $this->session->sourceStyleResolutionState()->matches($item, (string) ($rule['state_subject_selector'] ?? '')) ) continue;
            return true;
        }
        return false;
    }

    /**
     * Record the source element core's submenu toggle stands in for. When its
     * own generated content (`::after`/`::before`) paints a visible indicator
     * (text, a border (a CSS caret) or a background), that indicator is
     * reproduced on core's content. A parent that paints nothing and carries
     * no disclosure control (a button standing in for the label or opening
     * the submenu beside it) leaves the submenu indicator-free: its submenu
     * opens on hover/focus.
     */
    public function recordSubmenuToggle(DOMElement $toggle, bool $hasDisclosureControl, bool $isLabelToggle = false): void
    {
        $this->submenuParentLabels[$toggle->getNodePath() ?? ''] = false;
        $targets = array( $toggle );
        foreach ( $toggle->childNodes as $child ) {
            if ( $child instanceof DOMElement ) $targets[] = $child;
        }
        foreach ( $this->session->sourceStyleResolutionState()->pseudoElementRules() as $rule ) {
            if ( ! in_array((string) ($rule['pseudo'] ?? ''), array( 'before', 'after' ), true) || ! MediaCondition::allTargetScreen((array) ($rule['conditions'] ?? array())) || ! $this->paintsGeneratedIndicator($rule['declarations'] ?? array()) ) continue;
            foreach ( $targets as $target ) {
                if ( $this->session->sourceStyleResolutionState()->matches($target, (string) ($rule['selector'] ?? '')) ) {
                    $this->submenuToggleIndicators[$toggle->getNodePath() ?? ''] = true;
                    return;
                }
            }
        }
        if ( ! $hasDisclosureControl ) {
            $this->unindicatedSubmenuParents[$toggle->getNodePath() ?? ''] = true;
        }
        $this->submenuParentLabels[$toggle->getNodePath() ?? ''] = $isLabelToggle;
    }

    /** @var array<string, true> Submenu parents whose label links nowhere. */
    private array $linklessSubmenuParents = array();

    public function recordLinklessSubmenuParent(DOMElement $item): void
    {
        $this->linklessSubmenuParents[$item->getNodePath() ?? ''] = true;
    }

    /** Whether a submenu parent under this source element has a label that links nowhere. */
    public function hasLinklessSubmenuParentWithin(DOMElement $source): bool
    {
        $root = $source->getNodePath() ?? '';
        if ( '' === $root ) return false;
        foreach ( $this->linklessSubmenuParents as $path => $_ ) {
            if ( $path === $root || str_starts_with((string) $path, $root . '/') ) return true;
        }
        return false;
    }

    /** A submenu parent core's own submenu icon stands in for (a separate source glyph, or the item itself). */
    public function recordSubmenuParent(DOMElement $label): void
    {
        $this->submenuParentLabels[$label->getNodePath() ?? ''] = false;
    }

    /** @var array<string, array{item: DOMElement, submenu: ?DOMElement, toggle: ?DOMElement, current: bool}> Source submenu parents by path. */
    private array $submenuDisclosures = array();

    /** Record a submenu parent with the separate control (if any) that opens its submenu beside a link label. */
    public function recordSubmenuDisclosure(DOMElement $item, ?DOMElement $submenu, ?DOMElement $toggle, bool $current): void
    {
        $this->submenuDisclosures[$item->getNodePath() ?? ''] = array( 'item' => $item, 'submenu' => $submenu, 'toggle' => $toggle, 'current' => $current );
    }

    /**
     * The control that represents the submenu toggles under this source
     * element, or null unless the source provably keeps its submenus closed
     * behind them at every given width: each parent shows its own toggle, and
     * each submenu is hidden. A submenu its toggle reports as open (a page that
     * opens its own section) does not count against the others, so pages
     * sharing the header agree. Where every submenu is open, one that holds
     * the current page still shows its toggle: the menu's other pages keep it
     * closed.
     *
     * @param list<float> $widths
     */
    public function closedSubmenuToggleWithin(DOMElement $source, array $widths): ?DOMElement
    {
        $root = $source->getNodePath() ?? '';
        $closed = array();
        $ownSection = array();
        foreach ( $this->submenuDisclosures as $path => $parent ) {
            if ( '' === $root || ( $path !== $root && ! str_starts_with((string) $path, $root . '/') ) ) continue;
            [ 'item' => $item, 'submenu' => $submenu, 'toggle' => $toggle ] = $parent;
            if ( null === $submenu || null === $toggle ) return null;
            $isClosed = true;
            foreach ( $widths as $width ) {
                if ( $this->hiddenWithinItemAtWidth($toggle, $item, $width) ) return null;
                $isClosed = $isClosed && $this->hiddenWithinItemAtWidth($submenu, $item, $width);
            }
            if ( $isClosed ) {
                $closed[$path] = $parent;
            } elseif ( 'true' !== strtolower(trim($toggle->getAttribute('aria-expanded'))) ) {
                return null;
            } elseif ( $this->holdsCurrentPage($submenu) ) {
                $ownSection[$path] = $parent;
            }
        }
        if ( array() === $closed ) $closed = $ownSection;
        // The current item's toggle can be painted differently on each page,
        // and a nested one differently from the menu's own.
        uksort($closed, static fn (string $left, string $right): int => array( $closed[$left]['current'], substr_count($left, '/') ) <=> array( $closed[$right]['current'], substr_count($right, '/') ));

        return array() === $closed ? null : $closed[array_key_first($closed)]['toggle'];
    }

    /** Whether the author marks an element in this submenu as the current page. */
    private function holdsCurrentPage(DOMElement $submenu): bool
    {
        foreach ( $submenu->getElementsByTagName('*') as $node ) {
            if ( in_array(strtolower(trim($node->getAttribute('aria-current'))), array( 'page', 'true' ), true) ) return true;
        }

        return false;
    }

    /** Whether the author hides the element, or a box between it and its menu item, at a viewport width. */
    private function hiddenWithinItemAtWidth(DOMElement $element, DOMElement $item, float $width): bool
    {
        for ( $node = $element; $node instanceof DOMElement && ! $node->isSameNode($item); $node = $node->parentNode ) {
            if ( $node->hasAttribute('hidden') ) return true;
            $values = array();
            foreach ( $this->styleResolver->authorViewport->atViewport($node, array( 'display', 'visibility', 'opacity', 'height', 'max-height', 'width', 'overflow', 'overflow-y', 'position', 'clip', 'clip-path' ), $width) as $property => $value ) {
                $values[$property] = CssValueInspector::comparable($this->styleResolver->customProperties->resolveAtViewport(CssValueInspector::withoutImportant($value), $node, $width));
            }
            if ( 'none' === ( $values['display'] ?? '' )
                || in_array($values['visibility'] ?? '', array( 'hidden', 'collapse' ), true)
                || 1 === preg_match('/^0(?:\.0+)?%?$/D', $values['opacity'] ?? '')
                || 1 === preg_match('/^(?:rect\((?:0(?:px)?[\s,]*){4}\)|inset\((?:50|100)%\))$/D', $values['clip-path'] ?? $values['clip'] ?? '')
                || CssValueInspector::isVisuallyClippedBox($values) ) return true;
            $flat = CssValueInspector::isZeroLength($values['height'] ?? '') || CssValueInspector::isZeroLength($values['max-height'] ?? '');
            if ( $flat && 1 === preg_match('/(?:hidden|clip)/', ( $values['overflow'] ?? '' ) . ' ' . ( $values['overflow-y'] ?? '' )) ) return true;
        }

        return false;
    }

    /**
     * Whether every submenu under this source element is opened by its own
     * indicator-free label button. Core's click mode renders exactly that label: a focusable toggle button.
     */
    public function labelTogglesEverySubmenuWithin(DOMElement $source): bool
    {
        $root = $source->getNodePath() ?? '';
        $found = false;
        foreach ( $this->submenuParentLabels as $path => $isLabelToggle ) {
            if ( '' === $root || ( $path !== $root && ! str_starts_with((string) $path, $root . '/') ) ) continue;
            if ( ! $isLabelToggle ) return false;
            $found = true;
        }
        return $found;
    }

    /** Whether a toggle under this source element paints its own indicator. */
    public function hasSubmenuToggleIndicatorWithin(DOMElement $source): bool
    {
        $root = $source->getNodePath() ?? '';
        if ( '' === $root ) return false;
        foreach ( $this->submenuToggleIndicators as $path => $_ ) {
            if ( $path === $root || str_starts_with((string) $path, $root . '/') ) return true;
        }
        return false;
    }

    /** A submenu parent whose source paints its own indicator glyph, which core's icon would duplicate. */
    public function recordSubmenuIndicator(DOMElement $toggle): void
    {
        $this->submenuToggleIndicators[$toggle->getNodePath() ?? ''] = true;
    }

    /**
     * A form control does not inherit text presentation: the user agent
     * resets these properties on it. A native item standing in for one keeps
     * those resets wherever the control's own rules state nothing.
     */
    public function formControlTextResets(DOMElement $control): string
    {
        $own = SourceDeclarations::parse($this->resolvedStyle($control));
        $resets = array();
        foreach ( array( 'text-transform' => 'none', 'letter-spacing' => 'normal', 'word-spacing' => 'normal', 'text-indent' => '0', 'text-shadow' => 'none' ) as $property => $initial ) {
            if ( ! isset($own[$property]) && '' === $this->styleResolver->conditionalStyle()->conditionalDeclaration($control, $property) ) $resets[] = $property . ':' . $initial;
        }
        return implode(';', $resets);
    }

    /**
     * Font declarations a glyph moved into a control's label needs to keep
     * the font it inherited beside the control, not the control's own.
     */
    public function indicatorTypography(DOMElement $indicator, DOMElement $control): string
    {
        $declarations = array();
        foreach ( array( 'font-family' => '', 'font-size' => '', 'font-weight' => 'normal', 'font-style' => 'normal' ) as $property => $initial ) {
            $own = $this->styleResolver->typography()->resolvedInheritedTypographyValue($indicator, $property);
            $label = $this->styleResolver->typography()->resolvedInheritedTypographyValue($control, $property);
            $own = '' === $own ? $initial : $own;
            if ( '' !== $own && '' !== $label && $own !== $label && ! preg_match('/[{}<>;"]/', $own) ) $declarations[] = $property . ':' . $own;
        }
        return implode(';', $declarations);
    }

    /** Whether a submenu parent under this source element paints no indicator and carries no disclosure control. */
    public function hasUnindicatedSubmenuParentWithin(DOMElement $source): bool
    {
        $root = $source->getNodePath() ?? '';
        if ( '' === $root ) return false;
        foreach ( $this->unindicatedSubmenuParents as $path => $_ ) {
            if ( $path === $root || str_starts_with((string) $path, $root . '/') ) return true;
        }
        return false;
    }

    /** @param array<string, mixed> $declarations */
    private function paintsGeneratedIndicator(array $declarations): bool
    {
        $content = trim((string) ($declarations['content'] ?? ''));
        if ( '' === $content || in_array(strtolower($content), array( 'none', 'normal' ), true) ) return false;
        if ( 'none' === strtolower(trim((string) ($declarations['display'] ?? ''))) ) return false;
        $text = trim($content, " \t\"'");
        if ( '' !== $text && 1 !== preg_match('/^(?:no-)?(?:open|close)-quote$/i', $text) ) return true;
        foreach ( $declarations as $property => $value ) {
            $property = strtolower((string) $property);
            $value = strtolower(trim((string) $value));
            if ( in_array($property, array( 'background', 'background-color', 'background-image' ), true) && ! in_array($value, array( '', 'none', 'transparent' ), true) ) return true;
            // A border side paints (a CSS caret) when it is wide, styled and not
            // transparent; longhand widths take their side's or the shared color.
            if ( 1 !== preg_match('/^border(?:-(top|right|bottom|left))?(-width)?$/', $property, $border) ) continue;
            if ( 1 !== preg_match('/(?:^|\s)(?:[0-9]*\.?[0-9]*[1-9][0-9]*(?:px|em|rem)|thin|medium|thick)(?:\s|$)/', $value) || 1 === preg_match('/\b(?:none|hidden)\b/', $value) ) continue;
            $color = isset($border[2]) ? strtolower(trim((string) ($declarations['border-' . ('' !== $border[1] ? $border[1] . '-' : '') . 'color'] ?? $declarations['border-color'] ?? ''))) : $value;
            if ( ! str_contains($color, 'transparent') ) return true;
        }
        return false;
    }

    /** @var array<string, array{marker: string, target: string, source?: string}> */
    private array $pendingNavigationSubjects = array();

    /**
     * Candidate link construction can be abandoned by a later sibling. Only
     * publish a correspondence when its native carrier is actually emitted;
     * equal markers in another header do not prove this source path converted.
     *
     * @param list<array<string, mixed>> $blocks
     */
    public function recordNavigationSubjects(array &$blocks, DOMElement $source): void
    {
        if (!$this->publishesSubjects) {
            return;
        }
        // Keep distinct source presentations on their structural carriers.
        // Equally styled sibling runs share one structural address, which
        // survives menu consolidation even when placement markers differ.
        $targets = $levelCounts = array();
        $collect = function (array $items, string $parent) use (&$collect, &$targets, &$levelCounts): void {
            $position = 0;
            // Core renders other items, such as a social icons row, as list
            // items too. They take a position but carry no item subject.
            $listItems = array_values(array_filter($items, static fn(array $item): bool => in_array($item['blockName'] ?? '', CoreBlockCapabilityMatrix::NAVIGATION_LIST_ITEMS, true)));
            $levelCounts[$parent] = count($listItems);
            // A link an owner adds after the last item renders with that item's
            // classes. The item's rules reach it when the author classes it as
            // another link of the level, not as a design of its own.
            $designs = array_map($this->authorNavigationItemClasses(...), $listItems);
            $last = array_pop($designs);
            $open = null !== $last && in_array($last, $designs, true) ? 'n+' : '';
            foreach ($listItems as $block) {
                ++$position;
                if (!in_array($block['blockName'] ?? '', array('core/navigation-link', 'core/navigation-submenu'), true)) continue;
                $item = $parent . '>.wp-block-navigation-item:nth-child(' . ($position === count($listItems) ? $open : '') . $position . ')';
                foreach (SourceDom::tokens($block['attrs']['className'] ?? '') as $marker) {
                    if (!str_starts_with($marker, 'blocks-engine-navigation-')) continue;
                    $targets[$marker][$item] = true;
                }
                $boxTarget = $item;
                foreach ($block['attrs']['metadata']['blocksEngineNavigationAnchor']['boxes'] ?? array() as $box) {
                    // Retained boxes share their tag with inert sibling spacers.
                    // Bind correspondence to the marker carried by this box,
                    // not every child of the same type in the item.
                    $boxTarget .= '>' . $box['tag'] . '.' . $box['marker'];
                    $targets[$box['marker']][$boxTarget] = true;
                }
                $collect($block['innerBlocks'] ?? array(), $item . '>.wp-block-navigation__submenu-container');
            }
        };
        foreach ($blocks as &$block) {
            if ('core/navigation' !== ($block['blockName'] ?? '')) {
                if (!empty($block['innerBlocks'])) {
                    $this->recordNavigationSubjects($block['innerBlocks'], $source);
                }
                continue;
            }
            $current = $this->withoutCurrentItemPresentation($block);
            $liftedLabels = $this->liftUniformLabelWrapper($block, $source);
            $targets = $levelCounts = array();
            $collect($block['innerBlocks'] ?? array(), '');
            foreach ($targets as $marker => $pathSet) {
                // A carrier can repeat a marker through inherited presentation.
                // Count distinct siblings, not marker occurrences, when deciding
                // whether a complete level can use an unindexed address.
                $paths = array_keys($pathSet);
                foreach (array_reverse($levelCounts, true) as $parent => $count) {
                    $pattern = '/^' . preg_quote($parent, '/') . '>\\.wp-block-navigation-item:nth-child\\((?:n\\+)?[0-9]+\\)(.*)$/';
                    $groups = array();
                    foreach ($paths as $path) {
                        if (preg_match($pattern, $path, $match)) $groups[$match[1]][] = $path;
                    }
                    foreach ($groups as $suffix => $members) {
                        if (count($members) !== $count || $count < 2) continue;
                        $paths = array_values(array_diff($paths, $members));
                        $paths[] = $parent . '>.wp-block-navigation-item' . $suffix;
                    }
                }
                $targets[$marker] = str_starts_with($marker, 'blocks-engine-navigation-anchor-') && count($pathSet) > 1
                    ? array(' .wp-block-navigation-item.' . $marker)
                    : $paths;
            }
            if (array() === $targets && array() === $current) {
                $this->publishInheritedNavigationPresentation($block, $source, '');
                $this->installLiftedLabelSubjects($liftedLabels, CssIdent::compoundClassSelector(SourceDom::tokens($block['attrs']['className'] ?? '')));
                continue;
            }
            // An ancestor may record this same emitted block again. Its first
            // correspondence owns the instance and all subsequent projections.
            preg_match('/(?:^|\s)(blocks-engine-navigation-instance-[a-f0-9]{12}-[0-9]+)(?:\s|$)/', (string) ($block['attrs']['className'] ?? ''), $existing);
            $scope = $existing[1] ?? $this->navigationInstance($source, self::restingSubjectIdentity($targets));
            $block['attrs']['className'] = SourceDom::mergeClassNames($block['attrs']['className'] ?? '', $scope);
            $this->session->authorSelectorProjectionState()->installNavigationItemContainer($source->getNodePath() ?? '', '.wp-block-navigation.' . $scope . ' .wp-block-navigation__container');
            // Shared entities retain every reference's subject markers. Editor
            // label typography must bind inside the same instance as frontend CSS.
            $this->session->generatedSupportStylesheetState()->scopeNavigationEditorTypography($scope, array_keys($targets));
            $this->recordCurrentItemPresentation($current, $scope, $source);
            $markup = (string) json_encode($block);
            // Without a submenu no item holds another item's links.
            $hasSubmenus = str_contains($markup, '"core\/navigation-submenu"');
            $root = $source->getNodePath() ?? '';
            $this->publishInheritedNavigationPresentation($block, $source, $scope);
            $this->installLiftedLabelSubjects($liftedLabels, '.' . $scope);
            foreach ($this->pendingNavigationSubjects as $path => $subject) {
                if ($path !== $root && !str_starts_with($path, $root . '/')) continue;
                $marker = $subject['marker'];
                if (1 !== preg_match('/(?<![A-Za-z0-9_-])' . preg_quote($marker, '/') . '(?![A-Za-z0-9_-])/', $markup)) continue;
                $target = $subject['target'];
                if (isset($targets[$marker])) {
                    $itemTargets = array_map(static fn(string $path): string => '.wp-block-navigation.' . $scope . ' .wp-block-navigation__container' . $path, array_unique($targets[$marker]));
                    $itemTarget = count($itemTargets) > 1 ? ':is(' . implode(',', $itemTargets) . ')' : $itemTargets[0];
                    // Anchor subjects add Core's content anchor to the item target;
                    // projected source boxes already have their structural path.
                    $target = str_contains($target, '.wp-block-navigation-item__content')
                        ? self::itemContentTarget($itemTarget, $hasSubmenus)
                        : $itemTarget;
                }
                $this->session->authorSelectorProjectionState()->installNavigationSubject($path, $target);
                // A retained text wrapper is inside Core's label, not another
                // captured semantic subject. Keep its authored class address.
                $anchor = $this->session->authorStyleAnalysis()->sourceElementAtPath($path);
                if ($anchor instanceof DOMElement && 'a' === strtolower($anchor->tagName)) {
                    foreach ($anchor->getElementsByTagName('*') as $label) {
                        if (0 !== $label->childElementCount) continue;
                        $classes = array_values(array_filter(SourceDom::tokens($label->getAttribute('class')), static fn(string $class): bool => '' !== $class && !str_starts_with($class, 'blocks-engine-')));
                        if (array() !== $classes) $this->session->authorSelectorProjectionState()->installNavigationSubject($label->getNodePath() ?? '', $target . ' .wp-block-navigation-item__label ' . CssIdent::compoundClassSelector($classes));
                    }
                }
                if (isset($subject['source'])) {
                    // Restore the source anchor's initial stacking below authored
                    // paint, but only when Core really supplies its replacement.
                    $this->sourceTargetProjection?->record($subject['source'], $target, 'z-index:auto');
                }
            }
        }
        unset($block);
    }

    /**
     * The classes the author gave an item's anchor and its list item, or null
     * when the block has no recorded source anchor.
     *
     * @param array<string, mixed> $block
     */
    private function authorNavigationItemClasses(array $block): ?string
    {
        $markers = SourceDom::tokens($block['attrs']['className'] ?? '');
        foreach ($this->pendingNavigationSubjects as $path => $subject) {
            if (!in_array($subject['marker'], $markers, true)) continue;
            $anchor = $this->session->authorStyleAnalysis()->sourceElementAtPath($path);
            if (!$anchor instanceof DOMElement || 'a' !== strtolower($anchor->tagName)) continue;
            $classes = array();
            for ($element = $anchor; $element instanceof DOMElement; $element = $element->parentNode) {
                $tag = strtolower($element->tagName);
                if ('a' !== $tag && 'li' !== $tag) continue;
                $own = array_filter(SourceDom::tokens($element->getAttribute('class')), static fn(string $class): bool => !str_starts_with($class, 'blocks-engine-'));
                sort($own);
                $classes[] = $tag . ' ' . implode(' ', $own);
                if ('li' === $tag) break;
            }
            return implode('>', $classes);
        }
        return null;
    }

    /**
     * A menu whose every label is one classed span around plain text (a
     * builder's `<a><span class="item-label">Services</span></a>`) states a
     * menu-wide label style, not per-item rich text. Unwrap the labels and
     * return the source spans, whose author rules then bind to Core's item
     * label: siblings look the same and a later item matches them. Labels
     * that differ, partial wraps, semantic tags and spans carrying identity,
     * language, accessibility or inline style keep their markup.
     *
     * @param array<string, mixed> $block
     * @return list<string> Source paths of the unwrapped spans.
     */
    private function liftUniformLabelWrapper(array &$block, DOMElement $source): array
    {
        $wrappers = array();
        $collect = static function (array $items) use (&$collect, &$wrappers): bool {
            foreach ($items as $item) {
                if (!in_array($item['blockName'] ?? '', array('core/navigation-link', 'core/navigation-submenu'), true)) continue;
                $label = (string) ($item['attrs']['label'] ?? '');
                if (1 !== preg_match('/^<span\b([^<>]*)>([^<]*)<\/span>$/', $label, $match) || '' === trim($match[2])) return false;
                preg_match_all('/\s([^\s=]+)(?:="([^"]*)")?/', $match[1], $attributes, PREG_SET_ORDER);
                $classes = '';
                foreach ($attributes as $attribute) {
                    $name = strtolower($attribute[1]);
                    if ('class' === $name) $classes = $attribute[2] ?? '';
                    elseif (!str_starts_with($name, 'data-')) return false;
                }
                $wrappers[] = implode(' ', array_filter(SourceDom::tokens($classes), static fn(string $class): bool => !str_starts_with($class, 'blocks-engine-')));
                if (!$collect($item['innerBlocks'] ?? array())) return false;
            }
            return true;
        };
        if (!$collect($block['innerBlocks'] ?? array()) || count($wrappers) < 2 || 1 !== count(array_unique($wrappers))) return array();
        // Attribute-selector projections can also decorate the source span.
        // Compare authored classes only on both sides; subject binding below
        // carries those projected rules to Core's label without data attributes.
        $isAuthored = static fn(string $class): bool => '' !== $class && !str_starts_with($class, 'blocks-engine-');
        $authored = array_values(array_filter(SourceDom::tokens($wrappers[0]), $isAuthored));
        if (array() === $authored) return array();
        sort($authored);
        $paths = array();
        foreach ($source->getElementsByTagName('a') as $anchor) {
            $children = array_values(array_filter(iterator_to_array($anchor->childNodes), static fn($node): bool => $node instanceof DOMElement || '' !== trim($node->textContent ?? '')));
            $span = $children[0] ?? null;
            if (1 !== count($children) || !$span instanceof DOMElement || 'span' !== strtolower($span->tagName) || 0 !== $span->childElementCount || $span->hasAttribute('style')) continue;
            $classes = array_values(array_unique(array_filter(SourceDom::tokens($span->getAttribute('class')), $isAuthored)));
            sort($classes);
            if ($classes === $authored) $paths[] = $span->getNodePath() ?? '';
        }
        if (count($paths) < count($wrappers)) return array();
        $unwrap = static function (array &$items) use (&$unwrap): void {
            foreach ($items as &$item) {
                if (!in_array($item['blockName'] ?? '', array('core/navigation-link', 'core/navigation-submenu'), true)) continue;
                $item['attrs']['label'] = preg_replace('/^<span\b[^<>]*>([^<]*)<\/span>$/', '$1', (string) $item['attrs']['label']);
                if (!empty($item['innerBlocks'])) $unwrap($item['innerBlocks']);
            }
            unset($item);
        };
        $unwrap($block['innerBlocks']);
        return $paths;
    }

    /**
     * Every item label of this menu, including one the owner adds later, is
     * the native counterpart of an unwrapped source label span.
     *
     * @param list<string> $paths
     */
    private function installLiftedLabelSubjects(array $paths, string $menu): void
    {
        foreach ($paths as $path) {
            $this->session->authorSelectorProjectionState()->installNavigationSubject($path, '.wp-block-navigation' . $menu . ' .wp-block-navigation-item__label');
        }
    }

    private function navigationInstance(DOMElement $source, string $presentation, ?DOMElement $instanceSource = null): string
    {
        return $this->session->authorStyleAnalysis()->allocateStableMarker(
            'navigation-instance',
            LandmarkNavigationIdentity::forSource($instanceSource ?? $source, $this->session->authorSelectorProjectionState())
                ?? $this->navigationSourceIdentity($source) . $presentation
        );
    }

    /**
     * Chrome can be compiled alone or inside a route, without a landmark.
     * Name its menu by source-owned identity, never sibling offsets. Stop at
     * the landmark or top-level chrome root, excluding route/body wrappers.
     * Resting subjects further distinguish menus with different contents.
     */
    private function navigationSourceIdentity(DOMElement $source): string
    {
        $identity = array();
        $projections = $this->session->authorSelectorProjectionState();
        for ($node = $source; $node instanceof DOMElement; $node = $node->parentNode) {
            $tag = strtolower($node->tagName);
            if (in_array($tag, array('html', 'body'), true)) break;
            $classes = SourceDom::tokens($node->getAttribute('class'));
            // Rule-match classes depend on the route's own capture evidence,
            // not on the menu ({@see LandmarkNavigationIdentity::forSource()}).
            $classes = array_values(array_filter($classes, static fn(string $class): bool => '' !== $class && !str_starts_with($class, 'blocks-engine-') && !str_starts_with($class, RuleMatchSelectorCompilation::CLASS_PREFIX) && !$projections->isCurrentNavigationClass($class, $node) && !$projections->selectsCurrentNavigationState('.' . $class, $node)));
            sort($classes);
            $role = SourceDom::role($node);
            $identity[] = array($tag, LandmarkNavigationIdentity::authorId($node), $classes, $role);
            if (in_array($tag, array('header', 'footer'), true) || in_array($role, array('banner', 'contentinfo'), true)) break;
        }
        return (string) json_encode($identity);
    }

    /** @param array<string, list<string>> $targets */
    private static function restingSubjectIdentity(array $targets): string
    {
        // Outside shared chrome, keep the resting cascade in the scope's
        // identity, without captured current-item colours or address order.
        $resting = array();
        foreach (array_keys($targets) as $marker) {
            if (preg_match('/^blocks-engine-navigation-(?:current-color|link-color(?:-states)?)-/', $marker)) continue;
            $resting[$marker] = array(' .wp-block-navigation-item' . (str_starts_with($marker, 'blocks-engine-navigation-box-') ? ' .' : '.') . $marker);
        }
        ksort($resting);
        return (string) json_encode($resting);
    }

    /** @var array<string, array{content: string, reset: string, state_mask: int, conditional: array<string, string>}> Current-item presentation by item marker. */
    private array $currentItemPresentation = array();

    /**
     * The anchor box a current item's state adds to its resting box: every
     * background and padding declaration whose current winner differs from
     * the resting one, shorthands expanded, with the item padding reset that
     * {@see self::navigationLinkBoxMarker()} applies to a carried side. A
     * router that marks the current link with a weight utility
     * (`font-semibold`) adds its font weight the same way; weight is not a
     * box side, so it resets nothing on the item. Borders follow
     * {@see self::currentItemBorder()}.
     *
     * @param ?DOMElement $sourceItem The source element core's item stands in for.
     * @return array{content: string, item_reset: string}
     */
    public function currentItemBox(DOMElement $anchor, ?DOMElement $sourceItem): array
    {
        $box = function (string $style): array {
            $declarations = SourceDeclarations::parse($style);
            $sides = array( 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' );
            if ( isset($declarations['padding']) ) {
                $important = CssValueInspector::isImportant((string) $declarations['padding']) ? '!important' : '';
                $declarations += array_map(static fn (string $value): string => $value . $important, array_combine($sides, CssValueInspector::expandBoxShorthand(CssValueInspector::withoutImportant((string) $declarations['padding']))));
            }
            return array_intersect_key($declarations, array_flip(array_merge(array( 'background-color', 'font-weight' ), $sides)));
        };
        $resting = $box($this->restingStyle($anchor));
        $content = array();
        $reset = array();
        $item = null === $sourceItem ? array() : $box($this->restingStyle($sourceItem));
        $stated = null !== $sourceItem ? array() : ( $this->styleResolver->conditionalStyle()->authoredControlPresentation($anchor, array( 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' ))[''] ?? array() );
        foreach ( $box($this->resolvedStyle($anchor)) as $property => $value ) {
            $value = trim((string) $value);
            if ( $value === trim((string) ($resting[$property] ?? '')) || ! $this->safeNavigationBoxValue($property, $value) ) continue;
            $content[] = $property . ':' . $value;
            if ( ! str_starts_with($property, 'padding') ) continue;
            if ( null === $sourceItem ) {
                // Core's item wears the classes of a link directly in the menu,
                // so the link's own rule pads the item as well.
                $reset[] = $property . ':0' . ( CssValueInspector::isImportant((string) ( $stated[$property] ?? $stated['padding'] ?? '' )) ? '!important' : '' );
                continue;
            }
            $itemValue = trim((string) ($item[$property] ?? ''));
            $reset[] = $property . ':' . ( $this->safeNavigationBoxValue($property, $itemValue) ? $itemValue : '0' );
        }

        $border = $this->currentItemBorder($anchor, $sourceItem);

        return array( 'content' => implode(';', array_merge($content, $border['content'])), 'item_reset' => implode(';', array_merge($reset, $border['item'])) );
    }

    /**
     * The border sides a current item's state changes. A resting border sits
     * on core's anchor when an element selector states it, and on core's item
     * when the link's own class does. A recoloured side is therefore named on
     * both, since only the box that draws it shows the colour, and keeps the
     * width its breakpoints give it. A side whose line changes is drawn on the
     * anchor, and the item stops drawing the resting one.
     *
     * @return array{content: list<string>, item: list<string>}
     */
    private function currentItemBorder(DOMElement $anchor, ?DOMElement $sourceItem): array
    {
        // An undrawn side is one value, whatever width or colour it states.
        $sides = static fn (string $style): array => array_map(
            static fn (array $side): array => in_array($side['style'], array( 'none', 'hidden' ), true) ? array( 'style' => 'none' ) : $side,
            CssValueInspector::borderSides(SourceDeclarations::parse($style))
        );
        $resting = $sides($this->restingStyle($anchor));
        $own = null === $sourceItem ? array() : $sides($this->restingStyle($sourceItem));
        $border = array( 'content' => array(), 'item' => array() );
        foreach ( $sides($this->resolvedStyle($anchor)) as $index => $side ) {
            $safe = array_filter($side, fn (string $value, string $part): bool => $this->safeNavigationBoxValue('border-' . $part, $value), ARRAY_FILTER_USE_BOTH);
            if ( $side === $resting[$index] || $safe !== $side ) continue;
            $name = 'border-' . array( 'top', 'right', 'bottom', 'left' )[$index];
            $recoloured = isset($side['color']) && array_diff_key($side, array( 'color' => true )) === array_diff_key($resting[$index], array( 'color' => true ));
            $changed = $recoloured ? array( 'color' => $side['color'] ) : $side;
            foreach ( $changed as $part => $value ) $border['content'][] = $name . '-' . $part . ':' . $value;
            // A border the source item draws for itself is not the link's.
            if ( 'none' === $resting[$index]['style'] || 'none' !== ( $own[$index]['style'] ?? 'none' ) ) continue;
            $border['item'][] = $recoloured ? $name . '-color:' . $side['color'] : $name . '-style:none';
        }

        return $border;
    }

    /**
     * The fill, corners and shadow a current link directly in its menu gets
     * from its own classes. Those classes name route state, so they stay off
     * the rendered link, and Core clears the fill of the item that wears them.
     * Rules that reach the link without a class of its own are left alone.
     *
     * @return list<array{condition: string, state: string, declarations: string, important: bool}>
     */
    public function currentItemPaint(DOMElement $anchor): array
    {
        // A shorthand resets its longhands, so each family travels together.
        $families = array(
            array( 'background', 'background-color' ),
            array( 'border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius' ),
            array( 'box-shadow' ),
            array( 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' ),
        );
        $properties = array_merge(...$families);
        $conditional = $this->styleResolver->conditionalStyle();
        $projections = $this->session->authorSelectorProjectionState();
        $namesOwnClass = static fn (string $selector): bool => 1 === preg_match('/\.[^\s>+~]*$/', $selector);
        $resting = $conditional->authoredControlPresentation($anchor, $properties, excludeSelector: static fn (string $selector): bool => $projections->selectsCurrentNavigationState($selector, $anchor), complete: true);
        $base = array();
        $paint = array();
        foreach ( array( '', 'hover', 'focus', 'focus-visible', 'active' ) as $state ) {
            $shown = $conditional->authoredControlPresentation($anchor, $properties, state: $state, complete: true);
            $reaches = $conditional->authoredControlPresentation($anchor, $properties, state: $state, excludeSelector: $namesOwnClass, complete: true);
            $everywhere = array();
            foreach ( $shown as $condition => $declarations ) {
                $carried = array();
                foreach ( $families as $index => $family ) {
                    // The padding at rest travels with the item's reset ({@see self::currentItemBox()}).
                    if ( 'padding' === $family[0] && ( '' === $condition || '' !== $state ) ) continue;
                    $stated = array_intersect_key($declarations, array_flip($family));
                    $known = '' === $state ? ( $resting[$condition] ?? array() ) : ( $base[$condition] ?? array() ) + ( $base[''] ?? array() );
                    // What this state carries at every width is what a condition changes.
                    if ( '' !== $condition && isset($everywhere[$index]) ) $known = $shown[''];
                    // A rule that reaches the link is still outranked by the paint it overrides.
                    $overrides = $stated !== array_intersect_key($reaches[$condition] ?? array(), $stated) || ( ( '' !== $state || '' !== $condition ) && array() !== $paint );
                    if ( ! $overrides || $stated === array_intersect_key($known, $stated) ) continue;
                    if ( '' === $condition ) $everywhere[$index] = true;
                    foreach ( $stated as $property => $value ) {
                        if ( $this->safeNavigationBoxValue('border-radius', CssValueInspector::withoutImportant($value)) ) $carried[$property] = $value;
                    }
                }
                if ( array() === $carried ) continue;
                $paint[] = array(
                    'condition' => $condition,
                    'state' => $state,
                    'declarations' => implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . trim(CssValueInspector::withoutImportant($value)) . ( CssValueInspector::isImportant($value) ? '!important' : '' ), array_keys($carried), $carried)),
                    'important' => array() !== array_filter($carried, CssValueInspector::isImportant(...)),
                );
            }
            if ( '' === $state ) $base = $shown;
        }

        return $paint;
    }

    /**
     * Marker for what an authored current item adds to its resting
     * presentation. It only locates the item's level for
     * {@see self::recordNavigationSubjects()}, which lifts it off the item.
     *
     * @param int $stateMask Interaction states the item's resting colour rule excludes.
     * @param array<string, string> $conditionalColors Text colours the current state has per condition.
     * @param list<array{condition: string, state: string, declarations: string, important: bool}> $paint {@see self::currentItemPaint()}
     */
    public function currentItemPresentationMarker(string $content, string $reset, int $stateMask = 0, array $conditionalColors = array(), array $paint = array()): string
    {
        $identity = $content . "\0" . $reset . ( array() === $paint ? '' : "\0" . json_encode($paint) );
        $marker = 'blocks-engine-navigation-current-item-' . substr(NavigationStyleProjector::navigationColorHash($identity, $stateMask, $conditionalColors), 0, 16);
        $this->currentItemPresentation[$marker] = array('content' => $content, 'reset' => $reset, 'state_mask' => $stateMask, 'conditional' => $conditionalColors, 'paint' => $paint);
        return $marker;
    }

    /**
     * Lift current-item presentation markers off the current item, so every
     * route serializes the same menu and navigation markup.
     *
     * @param array<string, mixed> $navigation
     * @return array<string, array{content: list<string>, paint: list<array{condition: string, state: string, declarations: string, important: bool}>, position: ?int, reset: string, state_mask: int, conditional: array<string, string>}> Presentation by item level.
     */
    private function withoutCurrentItemPresentation(array &$navigation): array
    {
        if (array() === $this->currentItemPresentation) return array();
        $presentation = array();
        $strip = function (array &$items, string $level) use (&$strip, &$presentation): void {
            $position = 0;
            foreach ($items as &$item) {
                ++$position;
                $classes = SourceDom::tokens((string) ($item['attrs']['className'] ?? ''));
                foreach ($classes as $index => $class) {
                    if (!isset($this->currentItemPresentation[$class])) continue;
                    unset($classes[$index]);
                    if ('' !== $this->currentItemPresentation[$class]['content']) $presentation[$level]['content'][] = $this->currentItemPresentation[$class]['content'];
                    if (array() !== $this->currentItemPresentation[$class]['paint']) {
                        $presentation[$level]['paint'] = $this->currentItemPresentation[$class]['paint'];
                        // A place in one submenu says nothing about the others.
                        if ('top' === $level) $presentation[$level]['position'] = $position;
                    }
                    if ('' !== $this->currentItemPresentation[$class]['reset']) $presentation[$level]['reset'] = $this->currentItemPresentation[$class]['reset'];
                    $presentation[$level]['state_mask'] = ($presentation[$level]['state_mask'] ?? 0) | $this->currentItemPresentation[$class]['state_mask'];
                    $presentation[$level]['conditional'] = array_replace($presentation[$level]['conditional'] ?? array(), $this->currentItemPresentation[$class]['conditional']);
                    $item['attrs']['className'] = implode(' ', $classes);
                }
                if (!empty($item['innerBlocks'])) $strip($item['innerBlocks'], 'submenu');
            }
            unset($item);
        };
        $strip($navigation['innerBlocks'], 'top');
        return array_map(static fn(array $level): array => array('content' => array_values(array_unique($level['content'] ?? array())), 'paint' => $level['paint'] ?? array(), 'position' => $level['position'] ?? null, 'reset' => $level['reset'] ?? '', 'state_mask' => $level['state_mask'] ?? 0, 'conditional' => $level['conditional'] ?? array()), $presentation);
    }

    /**
     * Emit current-item presentation once per navigation instance, keyed on
     * what core renders on the current item at runtime (`current-menu-item`,
     * `aria-current="page"`) at the level the source's current item sat.
     *
     * Every item also carries its resting colour and box for the routes where
     * it is not current, so the rules double the instance scope to outrank
     * those resting rules. Only text colour excludes the interaction states
     * in which it must yield; the box stays in place.
     *
     * Paint from the link's own class may be a button's rather than a state's,
     * and every page loads these rules. It holds for that one link; a page that
     * draws another current link this way states its own.
     *
     * @param array<string, array{content: list<string>, paint: list<array{condition: string, state: string, declarations: string, important: bool}>, position: ?int, reset: string, state_mask: int, conditional: array<string, string>}> $presentation
     */
    private function recordCurrentItemPresentation(array $presentation, string $scope, DOMElement $source): void
    {
        foreach ($presentation as $level => $declarations) {
            $item = '.wp-block-navigation.' . $scope . '.' . $scope . ' ' . ('top' === $level ? '.wp-block-navigation__container' : '.wp-block-navigation__submenu-container') . '>.wp-block-navigation-item' . (null === $declarations['position'] ? '' : ':nth-child(' . $declarations['position'] . ')');
            $states = NavigationStyleProjector::navigationColorRestingSuffix($declarations['state_mask']);
            $anchor = '>.wp-block-navigation-item__content[aria-current="page"]';
            $currentItem = $item . '.current-menu-item>.wp-block-navigation-item__content';
            $currentAnchor = $item . $anchor;
            $colorTarget = $currentItem . $states . ',' . $currentAnchor . $states;
            $base = array();
            $colors = array();
            foreach ( CssRuleAnalyzer::declarationList(implode(';', $declarations['content'])) as ['name' => $property, 'value' => $value] ) {
                if ( '' !== $states && 'color' === $property ) {
                    $colors[] = 'color:' . $value;
                } else {
                    $base[] = $property . ':' . $value;
                }
            }
            $this->sourceTargetProjection?->record(SourceDom::elementSelector($source), $currentItem . ',' . $currentAnchor, implode(';', $base));
            $this->sourceTargetProjection?->record(SourceDom::elementSelector($source), $colorTarget, implode(';', $colors));
            foreach ($declarations['paint'] as $paint) {
                $state = '' === $paint['state'] ? '' : ':' . $paint['state'];
                $this->sourceTargetProjection?->record(SourceDom::elementSelector($source), $currentItem . $state . ',' . $currentAnchor . $state, $paint['declarations'], '' === $paint['condition'] ? array() : explode('{', $paint['condition']));
                if ( str_contains($paint['declarations'], 'padding') ) $this->sourceTargetProjection?->record(SourceDom::elementSelector($source), $item . '.current-menu-item,' . $item . ':has(' . $anchor . ')', 'padding:0' . ( $paint['important'] ? '!important' : '' ), explode('{', $paint['condition']));
            }
            foreach ($declarations['conditional'] as $condition => $color) $this->sourceTargetProjection?->record(SourceDom::elementSelector($source), $colorTarget, 'color:' . $color, explode('{', $condition));
            $this->sourceTargetProjection?->record(SourceDom::elementSelector($source), $item . '.current-menu-item,' . $item . ':has(' . $anchor . ')', $declarations['reset']);
        }
    }

    /**
     * An item's own content, through any retained boxes, but not the links in
     * its submenu: those are other items. The exclusion adds no specificity,
     * and a menu without submenus has nothing to exclude. A top-level item is
     * in no submenu, so any submenu around its content is its own; naming the
     * item again would double the length of every rule for it.
     */
    private static function itemContentTarget(string $item, bool $hasSubmenus = true): string
    {
        $content = $item . ' :where(.wp-block-navigation-item__content)';
        if ( ! $hasSubmenus ) return $content;
        $topLevel = str_contains($item, '.wp-block-navigation__container>') && !str_contains($item, 'submenu-container');
        $owner = $topLevel ? '' : $item . ' ';
        return $content . ':not(:where(' . $owner . '.wp-block-navigation__submenu-container *))';
    }

    /**
     * Marker for a link directly in its menu whose filled box is stated with
     * shorthands. Core's item clears the colour at a weight that beats the
     * link's own class, so the link has to be a subject of its own to keep its
     * whole rule, its states and its viewport variants. So does an outlined
     * box whose padding replaces that of another rule (`nav a`): that rule
     * stays on the link, and the item would hold both.
     * Automatic margins place the item in the menu, and stay on it. A gradient
     * already paints on the item: Core clears the colour alone.
     */
    public function filledLinkSubjectMarker(DOMElement $anchor): string
    {
        // A fill the link has only as the current item is not its own.
        $style = SourceDeclarations::parse($this->restingStyle($anchor));
        $color = (string) ($style['background-color'] ?? '');
        $outlined = isset($style['padding'], $style['border']) && 1 === preg_match('/(?:^|\s)(?:solid|dashed|dotted|double)(?:\s|$)/i', $style['border'])
            && 1 !== preg_match('/(?:^|\s)0(?:px)?(?:\s|$)/', $style['border'])
            && 1 < count(array_filter(
                $this->session->authorStyleAnalysis()->subjectRuleCandidates($anchor),
                static fn (array $rule): bool => empty($rule['conditions']) && isset($rule['declarations']['padding'])
            ));
        if ( '' === $this->solidFill($style) && ! $outlined && ( ! isset($style['padding']) || ! $this->safeNavigationBoxValue('background-color', $color) ) ) return '';
        $placement = array();
        foreach ( $style as $property => $value ) {
            if ( 'margin' === $property ) {
                foreach ( array_combine(array( 'margin-top', 'margin-right', 'margin-bottom', 'margin-left' ), CssValueInspector::expandBoxShorthand($value)) as $side => $width ) $placement[$side] = $width;
            } elseif ( str_starts_with($property, 'margin-') ) {
                $placement[$property] = $value;
            }
        }
        $placement = array_filter($placement, static fn (string $value): bool => 'auto' === CssValueInspector::comparable($value));
        // One that changes with the viewport stays with the author's own rule.
        if ( $placement !== $this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations($anchor, $placement) ) return '';
        $marker = $this->navigationAnchorSubjectMarker($anchor, $anchor, true);
        if ( '' !== $marker && array() !== $placement ) {
            $this->sourceTargetProjection?->record(
                SourceDom::elementSelector($anchor),
                '.wp-block-navigation .wp-block-navigation-item.' . $marker,
                implode(';', array_map(static fn (string $side): string => $side . ':auto', array_keys($placement)))
            );
        }
        return $marker;
    }

    /**
     * The colour a `background` shorthand states, when it states nothing else.
     *
     * @param array<string, string> $declarations
     */
    private function solidFill(array $declarations): string
    {
        $fill = trim((string) ($declarations['background'] ?? ''));
        return $this->safeNavigationBoxValue('background-color', $fill) && 0 === preg_match('/gradient\(|image-set\(/i', $fill)
            && 1 === count(CssValueSplitter::splitTopLevelWhitespace($fill)) ? $fill : '';
    }

    /** The source anchor remains a distinct CSS subject inside Core's item. */
    public function navigationAnchorSubjectMarker(DOMElement $anchor, ?DOMElement $item = null, bool $retainsDecorations = false): string
    {
        if ($this->runtimeIslands?->isRuntimeDomTarget($anchor) ?? false) return '';
        $presented = $this->hasNavigationSubjectPresentation($anchor) || ($item instanceof DOMElement && $this->hasNavigationSubjectPresentation($item));
        for ($node = $anchor->parentNode; !$presented && $node instanceof DOMElement && $item instanceof DOMElement && !$node->isSameNode($item); $node = $node->parentNode) {
            $presented = $this->hasNavigationSubjectPresentation($node);
        }
        // Retained label wrappers also need a native subject for conditional
        // paint, even when the anchor itself has no authored presentation.
        $labelSubjects = array();
        foreach ($anchor->getElementsByTagName('*') as $label) {
            if ('div' === strtolower($label->tagName) && 0 === $label->childElementCount && '' !== trim($label->getAttribute('class'))) $labelSubjects[] = $label;
        }
        if (!$retainsDecorations && !$presented && array() === $labelSubjects) return '';
        $marker = $this->navigationSubjectMarker($anchor, 'anchor');
        $target = self::itemContentTarget('.wp-block-navigation .wp-block-navigation-item.' . $marker);
        $this->pendingNavigationSubjects[$anchor->getNodePath() ?? ''] = array('marker' => $marker, 'target' => $target, 'source' => SourceDom::elementSelector($anchor));
        if ($this->inlineAnchorCarriesPercentageHeight($anchor)) {
            // Core inserts a block anchor with auto height and a label span.
            // Neither existed as a containing block in the source. Let the
            // percentage-sized block child keep sizing through both carriers
            // against the source ancestor (including retained navigation boxes).
            $this->sourceTargetProjection?->record(SourceDom::elementSelector($anchor), $target, 'height:100%');
            $this->sourceTargetProjection?->record(SourceDom::elementSelector($anchor), $target . '>.wp-block-navigation-item__label', 'display:block;height:100%');
        } elseif ($this->anchorLaysOutSeveralChildren($anchor)) {
            // The source anchor's children (`<span>Email</span><small>…</small>`)
            // were its own grid or flex items. Core folds them into one label
            // span, which would become the anchor's only item: the columns and
            // their gap collapse into one inline run. Let the label vanish from
            // layout so the children stay the anchor's items (#8231).
            $this->sourceTargetProjection?->record(SourceDom::elementSelector($anchor), $target . '>.wp-block-navigation-item__label', 'display:contents');
        }
        return $marker;
    }

    /**
     * An SVG leaves the label and is painted inline ahead of it on Core's
     * anchor, and the wrapper that placed the two side by side is gone. Block
     * text would drop below the icon, unless the anchor itself lays them out.
     */
    private function sharesLineWithProjectedIcon(DOMElement $anchor): bool
    {
        return 0 < $anchor->getElementsByTagName('svg')->length && !$this->laysOutChildrenAsItems($anchor);
    }

    private function laysOutChildrenAsItems(DOMElement $element): bool
    {
        $display = (string) ($this->styleResolver->authorViewport->reference($element, array('display'))['display'] ?? '');
        return in_array(CssValueInspector::comparable(CssValueInspector::withoutImportant($display)), array('grid', 'inline-grid', 'flex', 'inline-flex'), true);
    }

    /** A grid or flex anchor whose in-flow children are several text-bearing items. */
    private function anchorLaysOutSeveralChildren(DOMElement $anchor): bool
    {
        if ('a' !== strtolower($anchor->tagName) || !$this->laysOutChildrenAsItems($anchor)) return false;
        $items = 0;
        foreach ($anchor->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $style = $this->styleResolver->authorViewport->reference($child, array('display', 'position'));
                if ('none' === ($style['display'] ?? '') || in_array($style['position'] ?? 'static', array('absolute', 'fixed'), true)) continue;
                if ('' === trim($child->textContent)) continue;
            } elseif (!$child instanceof \DOMText || '' === trim($child->textContent)) {
                continue;
            }
            ++$items;
        }
        return 2 <= $items;
    }

    /** Carry an out-of-flow label's sizing independently of anchor subject splitting. */
    public function navigationLabelWidthMarker(DOMElement $anchor): string
    {
        if ($this->runtimeIslands?->isRuntimeDomTarget($anchor) ?? false) return '';
        $width = $this->absoluteLabelSizingWidth($anchor);
        if ('' === $width) return '';
        $marker = $this->navigationSubjectMarker($anchor, 'label-width');
        $target = self::itemContentTarget('.wp-block-navigation .wp-block-navigation-item.' . $marker);
        // Out-of-flow layers contribute no intrinsic width to Core's flex
        // item. Size the new carriers without changing placement or height.
        $source = SourceDom::elementSelector($anchor);
        $this->sourceTargetProjection?->record($source, '.wp-block-navigation .wp-block-navigation-item.' . $marker, 'width:' . $width . ';flex-shrink:0');
        $this->sourceTargetProjection?->record($source, $target, 'width:' . $width);
        $this->sourceTargetProjection?->record($source, $target . '>.wp-block-navigation-item__label', 'display:block;width:100%');
        return $marker;
    }

    /**
     * Restore an authored sizing box only when the label has no intrinsic
     * in-flow content. Reach an item-local ancestor through stretching boxes,
     * never crossing a list boundary or a box shared with another item.
     */
    private function absoluteLabelSizingWidth(DOMElement $anchor): string
    {
        $anchorStyle = $this->styleResolver->authorViewport->reference($anchor, array('width'));
        if (isset($anchorStyle['width']) && 'auto' !== $anchorStyle['width']) return '';
        $outOfFlow = false;
        if ($this->labelHasIntrinsicContent($anchor, $outOfFlow) || !$outOfFlow) return '';
        for ($node = $anchor; $node instanceof DOMElement; $node = $node->parentNode) {
            $style = $this->styleResolver->authorViewport->reference($node, array('display', 'width', 'position', 'left', 'right'));
            $width = trim((string) ($style['width'] ?? ''));
            if (CssValueInspector::isAbsoluteLength($width)) return $width;
            if (!$this->isStretchingLabelBox($node, $style)) break;
            $parent = $node->parentNode;
            if (!$parent instanceof DOMElement
                || in_array(strtolower($parent->tagName), array('nav', 'ul', 'ol', 'menu', 'body', 'header'), true)
                || in_array(strtolower($parent->getAttribute('role')), array('navigation', 'menubar', 'menu', 'list'), true)) break;
            // A wrapper with another element or in-flow text is not an
            // exclusive sizing box for this item, even if it has a width.
            foreach ($parent->childNodes as $child) {
                if ($child->isSameNode($node) || XML_COMMENT_NODE === $child->nodeType) continue;
                if ($child instanceof DOMElement && 'none' === ($this->styleResolver->authorViewport->reference($child, array('display'))['display'] ?? '')) continue;
                if ($child instanceof DOMElement || '' !== trim($child->textContent)) break 2;
            }
        }
        // Some captures put the definite sizing box inside the anchor instead.
        return $this->absoluteDescendantLabelWidth($anchor, false);
    }

    /** Ignore out-of-flow paint, but never force a width over in-flow text or artwork. */
    private function labelHasIntrinsicContent(DOMElement $node, bool &$outOfFlow): bool
    {
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                if ('' !== trim($child->textContent)) return true;
                continue;
            }
            $style = $this->styleResolver->authorViewport->reference($child, array('position', 'display'));
            if ('none' === ($style['display'] ?? '')) continue;
            if (in_array($style['position'] ?? '', array('absolute', 'fixed'), true)) {
                $outOfFlow = true;
                continue;
            }
            if (in_array(strtolower($child->tagName), array('img', 'svg', 'video', 'canvas', 'input'), true)
                || $this->labelHasIntrinsicContent($child, $outOfFlow)) return true;
        }
        return false;
    }

    /** @param array<string, string> $style */
    private function isStretchingLabelBox(DOMElement $node, array $style): bool
    {
        $width = trim((string) ($style['width'] ?? ''));
        if ('100%' === $width) return true;
        if (!in_array($width, array('', 'auto'), true)) return false;
        if (in_array($style['position'] ?? '', array('absolute', 'fixed'), true)) {
            return in_array($style['left'] ?? '', array('0', '0px'), true) && in_array($style['right'] ?? '', array('0', '0px'), true);
        }
        $display = $style['display'] ?? (1 === preg_match('/^(?:' . NavigationItemExtractor::BLOCK_LEVEL_LABEL_TAGS . ')$/i', $node->tagName) ? 'block' : 'inline');
        return in_array($display, array('block', 'flex', 'grid', 'flow-root'), true);
    }

    /** Find a definite descendant sizing box without assuming a single-child chain. */
    private function absoluteDescendantLabelWidth(DOMElement $node, bool $outOfFlow): string
    {
        $widths = array();
        foreach ($node->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            $style = $this->styleResolver->authorViewport->reference($child, array('width', 'position', 'display'));
            if ('none' === ($style['display'] ?? '')) continue;
            $absolute = $outOfFlow || in_array($style['position'] ?? '', array('absolute', 'fixed'), true);
            $width = trim((string) ($style['width'] ?? ''));
            if (CssValueInspector::isAbsoluteLength($width)) {
                if ($absolute) $widths[] = $width;
                continue;
            }
            if (!in_array($width, array('', 'auto', '100%'), true)) continue;
            $width = $this->absoluteDescendantLabelWidth($child, $absolute);
            if ('' !== $width) $widths[] = $width;
        }
        $widths = array_values(array_unique($widths));
        return 1 === count($widths) ? $widths[0] : '';
    }

    /** Only an inline source link lets a block child's height bypass it. */
    private function inlineAnchorCarriesPercentageHeight(DOMElement $anchor): bool
    {
        if ('a' !== strtolower($anchor->tagName)) return false;
        $anchorStyle = $this->styleResolver->authorViewport->reference($anchor, array('display', 'position'));
        if ('inline' !== ($anchorStyle['display'] ?? 'inline')
            || in_array($anchorStyle['position'] ?? 'static', array('absolute', 'fixed'), true)) return false;
        foreach ($anchor->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            $style = $this->styleResolver->authorViewport->reference($child, array('height', 'display', 'position'));
            $display = $style['display'] ?? (1 === preg_match('/^(?:' . NavigationItemExtractor::BLOCK_LEVEL_LABEL_TAGS . ')$/i', $child->tagName) ? 'block' : 'inline');
            if (in_array($display, array('block', 'flex', 'grid', 'flow-root'), true)
                && !in_array($style['position'] ?? 'static', array('absolute', 'fixed'), true)
                && 1 === preg_match('/^\d+(?:\.\d+)?%$/D', trim((string) ($style['height'] ?? '')))) return true;
        }
        return false;
    }

    private function hasNavigationSubjectPresentation(DOMElement $element): bool
    {
        if ('' !== trim($element->getAttribute('style')) && array() !== $this->styleResolver->presentationDeclarations($element)) return true;
        foreach ($this->session->authorStyleAnalysis()->styleRules() as $rule) {
            if (array() === $rule['declarations']) continue;
            foreach ($rule['selectors'] as $selector) {
                $text = (string) ($selector['selector'] ?? '');
                $suffix = $selector['parsed']['pseudo_state_suffix_span'] ?? null;
                if (is_array($suffix)) $text = substr($text, 0, (int) $suffix['start']);
                // Current-only paint does not make an item a presented subject;
                // its resting peers decide, so every route shapes it alike.
                if ('' !== $text && !$this->session->authorSelectorProjectionState()->selectsCurrentNavigationState($text, $element) && $this->session->sourceStyleResolutionState()->matches($element, $text)) return true;
            }
        }
        return false;
    }

    /**
     * The served route's item is one of its menu's items, not a different
     * one. Record what marks it current, so its identity and its current-only
     * paint can follow the served route instead of this snapshot: a state
     * class its item or anchor carries that its peers do not. A peer-unique
     * class such as a per-item language hook is the item's own, not state,
     * unless it names state or replaces resting classes: when peers share
     * one class list and the served item keeps part of it but swaps the rest
     * for classes no peer carries (atomic utility classes, say), those
     * classes are its state. Explicit aria-current on that same element also
     * identifies its peer-unique classes as state, even with no shared token
     * or multiple resting peers (a complete utility-class swap).
     */
    public function recordCurrentNavigationItem(DOMElement $item, DOMElement $anchor): void
    {
        if (!$item->parentNode instanceof DOMElement) return;
        $peerItems = array();
        foreach ($item->parentNode->childNodes as $sibling) {
            if ($sibling instanceof DOMElement && !$sibling->isSameNode($item) && $sibling->tagName === $item->tagName) $peerItems[] = $sibling;
        }
        if (array() === $peerItems) return;
        $peerAnchors = array();
        foreach ($peerItems as $peer) {
            $peerAnchor = $item->isSameNode($anchor) ? $peer : ($peer->getElementsByTagName($anchor->tagName)->item(0));
            if ($peerAnchor instanceof DOMElement) $peerAnchors[] = $peerAnchor;
        }
        $classes = static fn(DOMElement $element): array => array_values(array_unique(array_filter(SourceDom::tokens($element->getAttribute('class')), static fn(string $class): bool => '' !== $class)));
        $restingClasses = array();
        $own = static function (DOMElement $element, array $peers) use ($classes, &$restingClasses): array {
            $lists = array();
            foreach ($peers as $peer) {
                $list = $classes($peer);
                sort($list);
                $lists[implode(' ', $list)][] = $list;
            }
            $current = $classes($element);
            $resting = array_filter($lists, static fn(array $group): bool => count($group) > 1 && array() !== array_intersect($group[0], $current) && array() !== array_diff($group[0], $current));
            $replaces = array() !== $resting;
            // A peer wearing every class the item swaps in over its resting
            // peers shares the served route's state (an overflow parent holding
            // the served item), so it is no evidence those classes rest.
            $swapped = $replaces ? array_diff($current, reset($resting)[0]) : array();
            // What the resting peers wear in place of those classes is resting
            // state: the served item does not have it.
            if ($replaces) foreach (array_diff(reset($resting)[0], $current) as $class) $restingClasses[] = $class;
            $peerClasses = array();
            foreach ($lists as $group) {
                if (array() !== $swapped && array() === array_diff($swapped, $group[0])) continue;
                foreach ($group[0] as $class) $peerClasses[$class] = true;
            }
            return array_values(array_filter($current, static fn(string $class): bool => !isset($peerClasses[$class])
                && ($replaces || ($element->hasAttribute('aria-current') && 'false' !== strtolower(trim($element->getAttribute('aria-current')))) || MenuVocabulary::containsCurrentStateToken($class))));
        };
        // Source boxes between the item and its link can carry the state
        // (Google Sites marks its item box `aria-current`): compare each with
        // the box at the same depth in every peer.
        $boxClasses = array();
        $depth = 0;
        for ($box = $anchor->parentNode; $box instanceof DOMElement && !$box->isSameNode($item); $box = $box->parentNode) {
            $depth++;
            $peerBoxes = array();
            foreach ($peerAnchors as $peerAnchor) {
                $peerBox = $peerAnchor;
                for ($step = 0; $step < $depth && $peerBox instanceof DOMElement; $step++) $peerBox = $peerBox->parentNode;
                if ($peerBox instanceof DOMElement && $peerBox->tagName === $box->tagName) $peerBoxes[] = $peerBox;
            }
            if (array() !== $peerBoxes) $boxClasses = array_merge($boxClasses, $own($box, $peerBoxes));
        }
        $projections = $this->session->authorSelectorProjectionState();
        $projections->markCurrentNavigationClasses(array_merge($own($item, $peerItems), $item->isSameNode($anchor) ? array() : $own($anchor, $peerAnchors), $boxClasses));
        $projections->markRestingNavigationClasses($restingClasses);
    }

    public function navigationItemSubjectMarker(DOMElement $item): string
    {
        $marker = $this->navigationSubjectMarker($item, 'item');
        $this->pendingNavigationSubjects[$item->getNodePath() ?? ''] = array('marker' => $marker, 'target' => '.wp-block-navigation .wp-block-navigation-item.' . $marker);
        $this->registerItemInlineStyle($item, $marker);
        return $marker;
    }

    /**
     * Core repeats a submenu block's classes on its dropdown list, so a class
     * that carries the item's inline position and size would lay out the list
     * too. State them on the item alone.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withSubmenuItemInlineBox(array $attrs, DOMElement $item): array
    {
        $classes = SourceDom::tokens((string) ($attrs['className'] ?? ''));
        $own = array_values(preg_grep('/^be-inline-geometry-/', $classes, PREG_GREP_INVERT) ?: array());
        if ( $own === $classes ) {
            return $attrs;
        }
        $marker = $this->navigationSubjectMarker($item, 'item');
        $this->registerItemInlineStyle($item, $marker);
        $attrs['className'] = SourceDom::mergeClassNames(implode(' ', $own), $marker);

        return $attrs;
    }

    private function registerItemInlineStyle(DOMElement $item, string $marker): void
    {
        // The item's inline style travels as render-time metadata, which the
        // editor never applies. The marker's identity includes that style, so
        // one marker always names one declaration list.
        $declarations = array();
        if ('' !== trim($item->getAttribute('style'))) {
            foreach (SourceDeclarations::parse($item->getAttribute('style')) as $property => $value) {
                $value = trim(CssValueInspector::withoutImportant((string) $value));
                if (!preg_match('/^-{0,2}[a-z][a-z0-9-]*$/i', (string) $property) || '' === $value || preg_match('/[{};<>\\@]|url\s*\(/i', $value)) continue;
                // Inline declarations outrank every normal author rule.
                $declarations[] = strtolower((string) $property) . ':' . $value . '!important';
            }
        }
        $this->session->generatedSupportStylesheetState()->registerNavigationEditorItemStyle($marker, implode(';', $declarations));
    }

    /**
     * A submenu parent's boxes may also hold the source disclosure glyph beside
     * the link; Core's submenu icon renders in its stead, so the glyph does not
     * stop its box from carrying the label's presentation.
     *
     * @return list<array{tag: string, marker: string, style: string, className: string}>
     */
    public function navigationAnchorBoxes(DOMElement $anchor, DOMElement $item, bool $submenuParent = false): array
    {
        $boxes = array();
        foreach (self::anchorBoxChain($anchor, $item, $submenuParent) as [$node, $tag]) {
            $marker = $this->navigationSubjectMarker($node, 'box');
            $boxes[] = array('tag' => $tag, 'marker' => $marker, 'style' => SourceDeclarations::attributeText($node->getAttribute('style')), 'className' => SourceDom::mergeClassNames($node->getAttribute('class'), implode(' ', $this->sourcePresentationMarkers($node))));
        }
        // Each box renders again, so the node below it keeps its own box. These
        // carriers exist only at frontend render time, so the editor resolves the
        // link's own cascade: a link override beats box inheritance.
        if (array() !== $boxes) $this->registerEditorTypography($anchor, $anchor);
        // A shared saved menu holds plain labels, and each reference restores
        // its own label markup at render time only.
        $label = self::soleTextElement($anchor);
        if (!$label->isSameNode($anchor)) {
            $this->registerEditorTypography($anchor, $label);
            $this->session->generatedSupportStylesheetState()->registerNavigationEditorLabel($this->navigationSubjectMarker($anchor, 'anchor'), $label->getAttribute('class'));
        }
        if ($submenuParent && $this->fillsItsRow($anchor)) $this->session->generatedSupportStylesheetState()->registerNavigationEditorFilledSubmenu($this->navigationSubjectMarker($anchor, 'anchor'));
        $node = $anchor->parentNode;
        foreach ($boxes as $box) {
            $this->pendingNavigationSubjects[$node->getNodePath() ?? ''] = array('marker' => $box['marker'], 'target' => '.wp-block-navigation .wp-block-navigation-item .' . $box['marker']);
            $node = $node->parentNode;
        }
        return array_reverse($boxes);
    }

    /** Whether the link takes all the width its row or its block has left. */
    private function fillsItsRow(DOMElement $anchor): bool
    {
        $row = $anchor->parentNode;
        if ($row instanceof DOMElement && in_array(strtolower($this->restingDeclaration($row, 'display')), array('flex', 'inline-flex'), true)) {
            $grow = $this->restingDeclaration($anchor, 'flex-grow');
            return 0.0 < (float) ('' !== $grow ? $grow : $this->restingDeclaration($anchor, 'flex'));
        }

        return in_array(strtolower($this->restingDeclaration($anchor, 'display')), array('block', 'flex', 'grid'), true) && '' === $this->restingDeclaration($anchor, 'width');
    }

    /** The innermost element that alone holds all of an anchor's text. */
    private static function soleTextElement(DOMElement $anchor): DOMElement
    {
        $element = $anchor;
        while (1 === $element->childElementCount && $element->firstElementChild instanceof DOMElement
            && trim($element->textContent) === trim($element->firstElementChild->textContent)) {
            $element = $element->firstElementChild;
        }

        return $element;
    }

    /**
     * Give the editor the typography `$source` has at every screen condition.
     * For an element inside the anchor, only the resting values it does not
     * take from the anchor, on the label: current paint follows the served page.
     */
    private function registerEditorTypography(DOMElement $anchor, DOMElement $source): void
    {
        $resolver = $this->styleResolver->typography();
        $inLabel = !$source->isSameNode($anchor);
        $properties = array('font-family', 'font-size', 'font-weight', 'letter-spacing', 'line-height', 'color', 'text-transform', 'text-align');
        if ($inLabel) {
            $properties = array_filter($properties, function (string $property) use ($resolver, $anchor, $source): bool {
                $resting = '';
                for ($box = $source; '' === $resting && $box instanceof DOMElement && !$box->isSameNode($anchor); $box = $box->parentNode) {
                    $resting = $this->restingDeclaration($box, $property);
                }
                return '' !== $resting && CssValueInspector::comparable($resting) === CssValueInspector::comparable($resolver->authoredInheritedPropertyWinner($source, $property, true, array()));
            });
        }
        foreach (array_merge(array(array()), $resolver->navigationEditorTypographyConditions($source)) as $conditions) {
            $typography = array();
            foreach ($properties as $property) {
                $value = $resolver->authoredInheritedPropertyWinner($source, $property, true, $conditions);
                if ('' === $value || ($inLabel && $value === $resolver->authoredInheritedPropertyWinner($anchor, $property, true, $conditions))) continue;
                $typography[$property] = $value;
            }
            $typography = $this->styleResolver->stylesheetRuleAnalyzer()->safeVisualDeclarations($typography);
            if ($inLabel && array() === $conditions) $typography += $this->editorLabelBox($anchor, $source);
            if (array() === $typography) continue;
            $this->session->generatedSupportStylesheetState()->registerNavigationEditorTypography(
                $this->navigationSubjectMarker($anchor, 'anchor'),
                $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($typography),
                $conditions,
                $inLabel
            );
        }
    }

    /**
     * A flex box between the link and its text places the text in the link.
     * The published label holds that box; the editor's holds the text alone,
     * so the label takes the box's own layout there.
     *
     * @return array<string, string>
     */
    private function editorLabelBox(DOMElement $anchor, DOMElement $text): array
    {
        $box = $text->parentNode;
        if (!$box instanceof DOMElement || !($box->parentNode?->isSameNode($anchor) ?? false)
            || !in_array(strtolower($this->restingDeclaration($box, 'display')), array('flex', 'inline-flex'), true)) return array();
        $layout = array();
        foreach (array('display', 'align-items', 'justify-content', 'height', 'min-height') as $property) {
            $value = $this->restingDeclaration($box, $property);
            if ('' !== $value && 1 === preg_match('/^[\w\s.%()+*\/-]+$/', $value)) $layout[$property] = $value;
        }

        return $layout;
    }

    /**
     * Whether the wrappers between a source item and its link render again
     * as boxes around Core's anchor ({@see self::navigationAnchorBoxes()}):
     * the link is a distinct subject inside the item and every wrapper on the
     * way to it is a single-child box. Those wrappers keep their author
     * classes, so their own margins and padding still lay them out.
     */
    public function retainsAnchorBoxes(DOMElement $anchor, DOMElement $item): bool
    {
        return !$anchor->isSameNode($item)
            && array() !== self::anchorBoxChain($anchor, $item, false)
            && !($this->runtimeIslands?->isRuntimeDomTarget($anchor) ?? false);
    }

    /**
     * The wrappers between a link and its item, nearest first, with the tag
     * each renders again as; empty unless every one is a single-child box.
     *
     * @return list<array{0: DOMElement, 1: string}>
     */
    private static function anchorBoxChain(DOMElement $anchor, DOMElement $item, bool $submenuParent): array
    {
        $chain = array();
        for ($node = $anchor->parentNode; $node instanceof DOMElement && !$node->isSameNode($item); $node = $node->parentNode) {
            $tag = strtolower($node->tagName);
            // A `<label>` holding the link is an inline box like a span; Core's
            // anchor cannot sit inside a label, so it keeps its paint as one.
            if ('label' === $tag) $tag = 'span';
            if (!in_array($tag, array('div', 'span'), true)) return array();
            $children = array();
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    // The item's own submenu toggle shares the row; it is not a second label.
                    if ('button' === strtolower($child->tagName) && in_array(strtolower($child->getAttribute('aria-haspopup')), array('true', 'menu'), true)) continue;
                    if ($submenuParent && self::isDisclosureGlyph($child, $anchor)) continue;
                    $children[] = $child;
                } elseif (XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '')) return array();
            }
            if (1 !== count($children)) return array();
            $chain[] = array($node, $tag);
        }

        return $chain;
    }

    /** @return list<array{tag: string, after: bool, className: string, style: string}> */
    public function navigationLabelDecorations(DOMElement $anchor): array
    {
        if ( null === $this->emptyElementFootprint || '' === trim($anchor->textContent) || ! $this->isInNavigationColumn($anchor) ) {
            return array();
        }
        $result = array();
        $after = false;
        foreach ( $anchor->childNodes as $child ) {
            if ( '' !== trim($child->textContent) ) {
                $after = true;
                continue;
            }
            if ( ! $child instanceof DOMElement || ! in_array(strtolower($child->tagName), array( 'span', 'div' ), true)
                || $child->childElementCount || $child->hasAttribute('role') || $child->hasAttribute('tabindex')
                || $this->emptyElementFootprint->rendersNothing($child) ) {
                continue;
            }
            for ( $next = $child->nextSibling; $after && null !== $next; $next = $next->nextSibling ) {
                if ( '' !== trim($next->textContent) ) {
                    continue 2;
                }
            }
            $marker = $this->navigationSubjectMarker($child, 'artwork');
            $this->pendingNavigationSubjects[$child->getNodePath() ?? ''] = array(
                'marker' => $marker,
                'target' => '.wp-block-navigation .wp-block-navigation-item__content>.' . $marker,
            );
            $result[] = array(
                'tag' => strtolower($child->tagName),
                'after' => $after,
                'className' => SourceDom::mergeClassNames($child->getAttribute('class'), implode(' ', $this->sourcePresentationMarkers($child)), $marker),
                'style' => $this->serializedInlineStyle($child),
            );
        }

        return $result;
    }

    /**
     * Whether a menu child shows nothing: it is childless and textless, no
     * script fills it, and its styles neither draw it nor give it any space.
     */
    public function isEmptyMenuChild(DOMElement $element): bool
    {
        return null !== $this->emptyElementFootprint
            && in_array(strtolower($element->tagName), array( 'div', 'span', 'p' ), true)
            && 0 === $element->childElementCount && '' === trim($element->textContent ?? '')
            && ! $element->hasAttribute('role') && ! $element->hasAttribute('tabindex')
            && ! ( $this->runtimeIslands?->isRuntimeDomTarget($element) ?? false )
            && ! $this->emptyElementFootprint->occupiesInFlowSpace($element)
            && ! $this->emptyElementFootprint->reservesLayoutSlot($element)
            && ! $this->emptyElementFootprint->subtreeIsDrawnByStyles($element);
    }

    /** Empty item siblings still own flex gaps and authored divider paint. */
    public function navigationItemEmptySiblings(DOMElement $anchor, DOMElement $item): array
    {
        $branch = $anchor;
        while ($branch->parentNode instanceof DOMElement && !$branch->parentNode->isSameNode($item)) $branch = $branch->parentNode;
        $result = array();
        $after = false;
        foreach ($item->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            if ($child->isSameNode($branch)) { $after = true; continue; }
            if (!in_array(strtolower($child->tagName), array('span', 'div'), true) || $child->childElementCount || '' !== trim($child->textContent ?? '') || $child->hasAttribute('role') || $child->hasAttribute('tabindex')) continue;
            $result[] = array('tag' => strtolower($child->tagName), 'after' => $after, 'className' => SourceDom::mergeClassNames($child->getAttribute('class'), implode(' ', $this->sourcePresentationMarkers($child))), 'style' => SourceDeclarations::attributeText($child->getAttribute('style')));
        }
        return $result;
    }

    /**
     * Core's item box stands for the source item once the anchor renders
     * inside it with its own carrier: observed on the anchor, the item would
     * restate the anchor's padding, display and cursor on the `<li>` too.
     * A block link fills the content box of its cell in normal flow. Keep
     * the cell's authored width, padding and text alignment on the item;
     * only restore the fill that Core's flex item would otherwise lose.
     */
    public function observeItemBoxOn(DOMElement $anchor, DOMElement $item, string $itemMarker, string $anchorMarker): void
    {
        if (!$this->publishesSubjects || !$this->fillsNavigationCell($anchor, $item)) return;
        $blockCell = $this->hasBlockNavigationFlow($item);
        $autoWidth = $this->hasAutoNavigationWidth($item);
        // An auto-width inline-block already shrink-wraps its link in the
        // source. Keep its inherited inline packing on the existing path.
        if (!$blockCell && $autoWidth) return;
        // Qualify by both subjects: another cell with the same styles can
        // contain an inline link instead of a block link.
        $target = ':where(.wp-block-navigation .wp-block-navigation-item.' . $itemMarker . '.' . $anchorMarker . ')';
        $source = SourceDom::elementSelector($anchor);
        $this->sourceTargetProjection?->record($source, $target . '>.wp-block-navigation-item__content', 'flex-grow:1');
        if ($item->parentNode instanceof DOMElement && $item->isSameNode($item->parentNode->firstElementChild)
            && null === $item->nextElementSibling && $blockCell && $autoWidth && $this->hasBlockNavigationFlow($item->parentNode)) {
            // A lone auto-width block cell also filled its row. Do not grow
            // inline cells or override the width of an explicitly sized cell.
            $this->sourceTargetProjection?->record($source, $target . ':only-child', 'flex-grow:1');
        }
    }

    /**
     * A single block link also filled the source row before Core inserted an item.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withSingleBlockAnchorFill(DOMElement $navigation, DOMElement $anchor, array $attrs): array
    {
        if (!$this->publishesSubjects || !$this->fillsNavigationCell($anchor, $navigation)) return $attrs;
        $scope = $this->navigationInstance($navigation, 'block-anchor-fill');
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $scope);
        $target = ':where(.wp-block-navigation.' . $scope . '>.wp-block-navigation__container>.wp-block-navigation-item:only-child)';
        $source = SourceDom::elementSelector($anchor);
        $this->sourceTargetProjection?->record($source, $target, 'flex-grow:1');
        $this->sourceTargetProjection?->record($source, $target . '>.wp-block-navigation-item__content', 'flex-grow:1');
        return $attrs;
    }

    /**
     * Adjacent inline-block cells have no space between them in the source.
     * Do not let Core's default flex gap push percentage-width cells onto
     * separate lines. Keep spaced or inline-link rows on their existing path.
     */
    public function isTightBlockAnchorCellRow(DOMElement $row): bool
    {
        if ($row->childElementCount < 2 || !$this->hasBlockNavigationFlow($row)) return false;
        foreach ($row->childNodes as $cell) {
            if (XML_COMMENT_NODE === $cell->nodeType) continue;
            if (!$cell instanceof DOMElement || 'inline-block' !== $this->cascadeDisplay($cell)
                || $this->hasAutoNavigationWidth($cell) || $this->isFloated($cell) || $this->isOutOfFlow($cell)
                || !($cell->firstElementChild instanceof DOMElement) || !$this->fillsNavigationCell($cell->firstElementChild, $cell)) return false;
        }
        return true;
    }

    private function hasBlockNavigationFlow(DOMElement $element): bool
    {
        return in_array($this->cascadeDisplay($element, true), array('block', 'flow-root', 'list-item'), true);
    }

    private function fillsNavigationCell(DOMElement $anchor, DOMElement $cell): bool
    {
        if ('a' !== strtolower($anchor->tagName) || !$anchor->isSameNode($cell->firstElementChild) || null !== $anchor->nextElementSibling) return false;
        $cellDisplays = array('block', 'inline-block', 'flow-root', 'table-cell', 'list-item');
        if ('block' !== $this->cascadeDisplay($anchor) || $this->isOutOfFlow($anchor) || $this->isFloated($anchor)
            || !in_array($this->cascadeDisplay($cell, true), $cellDisplays, true)) return false;

        $conditional = $this->styleResolver->conditionalStyle();
        $displays = static fn (DOMElement $element): array => array_map(CssValueInspector::withoutImportant(...), $conditional->authorDeclaredValuesAtAnyViewport($element, array('display'))['display'] ?? array());
        return array() === array_diff($displays($anchor), array('block', 'none'))
            && array() === array_diff($displays($cell), array(...$cellDisplays, 'none'))
            && $this->hasAutoNavigationWidth($anchor);
    }

    private function hasAutoNavigationWidth(DOMElement $element): bool
    {
        $values = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array('width', 'inline-size', 'max-width', 'max-inline-size'));
        foreach ($values as $property => $widths) {
            $initial = str_starts_with($property, 'max-') ? 'none' : 'auto';
            if (array() !== array_diff(array_map(CssValueInspector::withoutImportant(...), $widths), array($initial))) return false;
        }
        return true;
    }

    /** A text-free, link-free sibling of the link that paints only an SVG glyph. */
    private static function isDisclosureGlyph(DOMElement $element, DOMElement $anchor): bool
    {
        return !SourceDom::elementContains($element, $anchor)
            && '' === trim($element->textContent ?? '')
            && 0 === $element->getElementsByTagName('a')->length
            && ('svg' === strtolower($element->tagName) || 0 < $element->getElementsByTagName('svg')->length);
    }

    /**
     * A rule that a later rule restates verbatim (same selector, declarations
     * and conditions) never wins: the later copy has its specificity and
     * comes after it. A page stylesheet can repeat a rule the other routes
     * declare once, so only the last copy is cascade identity; otherwise the
     * same menu item takes a different marker on that route alone.
     *
     * @param list<array{0: string, 1: array<string, string>, 2: array<mixed>}> $rules
     * @return list<array{0: string, 1: array<string, string>, 2: array<mixed>}>
     */
    private static function withoutRestatedRules(array $rules): array
    {
        $last = array();
        foreach ($rules as $index => $rule) $last[(string) json_encode(array(trim($rule[0]), $rule[1], $rule[2]))] = $index;
        return array_values(array_intersect_key($rules, array_flip($last)));
    }

    /** Equivalent menu occurrences share identity, while different source cascades do not. */
    private function navigationSubjectMarker(DOMElement $element, string $kind): string
    {
        $rules = array();
        foreach ($this->session->authorStyleAnalysis()->subjectRuleCandidates($element) as $rule) {
            foreach ($rule['selectors'] as $selector) {
                $text = (string) ($selector['selector'] ?? '');
                // Route state is not item identity: the same item on every route
                // carries one marker, whichever page the snapshot served.
                if ('' !== $text && $this->session->sourceStyleResolutionState()->matches($element, $text) && !$this->session->authorSelectorProjectionState()->selectsCurrentNavigationState($text, $element)) {
                    $rules[] = array($text, $rule['declarations'], $rule['conditions'] ?? array());
                }
            }
        }
        $rules = self::withoutRestatedRules($rules);
        $projections = $this->session->authorSelectorProjectionState();
        $classes = SourceDom::tokens($element->getAttribute('class'));
        $classes = array_values(array_filter(array_diff($classes, SourceClassIdentity::routeState($element)), static fn(string $class): bool => !$projections->isCurrentNavigationClass($class, $element) && !$projections->selectsCurrentNavigationState('.' . $class, $element)));
        // Core's submenu row can require a different rendered display from
        // ordinary links even when their source declarations are identical.
        $hasSubmenu = false;
        if ('item' === $kind) {
            foreach ($element->childNodes as $child) {
                if ($child instanceof DOMElement && in_array(strtolower($child->tagName), array('ul', 'ol'), true)) $hasSubmenu = true;
            }
        }
        $identity = array(strtolower($element->tagName), $element->getAttribute('id'), implode(' ', $classes), $element->getAttribute('style'), $rules);
        if ($hasSubmenu) $identity[] = 'submenu-row';
        return $this->session->authorStyleAnalysis()->allocateStableMarker('navigation-' . $kind, (string) json_encode($identity));
    }

    /**
     * Preserve a single passive icon as artwork inside Core's native anchor.
     *
     * The anchor's only element child is the SVG. Either it is the whole
     * anchor (the label is the hidden accessible name), or it leads visible
     * text (the label stays painted after it). Returns the presentation the
     * runtime reads: `svg`, plus `labelVisible` for the icon-and-label shape.
     *
     * @return array{svg?: string, labelVisible?: true}
     */
    public function navigationAnchorArtwork(DOMElement $anchor): array
    {
        if (!$this->svgMaterializer instanceof SvgMaterializer) return array();
        $children = array_values(array_filter(iterator_to_array($anchor->childNodes), static fn($node): bool => $node instanceof DOMElement));
        if (1 !== count($children)) return array();
        $root = $children[0];
        $svg = $root;
        while (in_array(strtolower($svg->tagName), array('div', 'span'), true) && '' === trim($svg->textContent ?? '')) {
            $nested = array_values(array_filter(iterator_to_array($svg->childNodes), static fn($node): bool => $node instanceof DOMElement));
            if (1 !== count($nested)) return array();
            $svg = $nested[0];
        }
        if ('svg' !== strtolower($svg->tagName)) return array();
        $leading = '';
        $trailing = '';
        $seen = false;
        foreach ($anchor->childNodes as $node) {
            if ($node->isSameNode($root)) $seen = true;
            elseif ($node instanceof \DOMText) $seen ? $trailing .= $node->textContent : $leading .= $node->textContent;
        }
        // Text before the icon would reorder around it at render time.
        if ('' !== trim($leading)) return array();
        $labelVisible = '' !== trim($trailing);
        // Sprite uses are passive references, not embedded documents. Validate
        // their URL separately, then apply the normal SVG admission policy to
        // a clone with local references (without changing source evidence).
        $passive = $svg->cloneNode(true);
        foreach ($passive->getElementsByTagName('use') as $use) {
            foreach (array('href', 'xlink:href') as $attribute) {
                if (!$use->hasAttribute($attribute)) continue;
                $reference = trim($use->getAttribute($attribute));
                if (!str_starts_with($reference, '#') && !preg_match('~^(?:(?:https?:)?//[^/\s<>]+)?/[^\s<>]*\.svg#[^\s<>]+$~iD', $reference)) return array();
                $use->setAttribute($attribute, '#icon');
            }
        }
        if (!SvgMaterializer::isPassiveSvgMarkup($passive) || !SourceDom::svgHasDrawableContent($passive)) return array();
        $nodes = array($svg);
        foreach ($svg->getElementsByTagName('*') as $node) {
            if (!in_array(strtolower($node->tagName), array('g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'use'), true)) return array();
            $nodes[] = $node;
        }
        $subjects = array();
        foreach ($nodes as $node) {
            $marker = $this->navigationSubjectMarker($node, 'artwork');
            $subjects[] = array($node->getNodePath() ?? '', $marker);
            $node->setAttribute('class', SourceDom::mergeClassNames($node->getAttribute('class'), $marker));
        }
        $markup = $this->svgMaterializer->inlineSvgMarkup($svg);
        if ('' === $markup || !SourceDom::isSafeSvgContent($markup)) return array();
        if (!$root->isSameNode($svg)) {
            $markup = str_replace(SourceDom::outerHtml($svg), $markup, SourceDom::safeFallbackHtml($root));
        }
        foreach ($subjects as [$path, $marker]) $this->pendingNavigationSubjects[$path] = array('marker' => $marker, 'target' => '.wp-block-navigation .wp-block-navigation-item .' . $marker);
        return $labelVisible ? array('svg' => $markup, 'labelVisible' => true) : array('svg' => $markup);
    }

    /** Core's item can interrupt an anchor's authored or safely inherited line-height. */
    public function navigationAnchorLineHeightMarker(array $anchorAttrs, DOMElement $anchor, DOMElement $sourceItem): string
    {
        $value = $anchorAttrs['style']['typography']['lineHeight'] ?? null;
        if (!is_string($value) || '' === trim($value)) {
            if ($anchor->isSameNode($sourceItem)) {
                return '';
            }
            // Relative units are computed on the source owner. Repeating them
            // on the anchor is equivalent only when both used the same font size.
            if ($this->styleResolver->typography()->authoredInheritedPropertyWinner($anchor, 'font-size')
                !== $this->styleResolver->typography()->authoredInheritedPropertyWinner($sourceItem, 'font-size')
                || '' === $this->styleResolver->typography()->authoredInheritedPropertyWinner($anchor, 'line-height')
            ) {
                return '';
            }
            $value = '';
            for ($node = $anchor; $node instanceof DOMElement; $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null) {
                $declarations = SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($node));
                if (isset($declarations['line-height'])) {
                    $value = trim((string) $declarations['line-height']);
                    break;
                }
                if ($node->isSameNode($sourceItem)) break;
            }
        }
        $value = trim((string) $value);
        if ('' === $value || preg_match('~[{}<>;]|/\*|(?:expression|url)\s*\(|javascript\s*:~i', $value)) {
            return '';
        }

        $marker = 'blocks-engine-navigation-anchor-line-height-' . hash('sha256', $value);
        $this->session->generatedSupportStylesheetState()->registerNavigationAnchorLineHeight($marker, $value);
        return $marker;
    }

    /**
     * Markers for the box an item keeps in the open overlay, where core clears
     * its background and shrinks it to its text: the background its source
     * gives it, and whether it is an exception to its menu's full rows. Both
     * are read at rest, so an item carries the same markers on every route.
     */
    public function navigationOverlayRowMarkers(DOMElement $item): string
    {
        $markers = array();
        $colors = $this->styleResolver->conditionalStyle()->restatableBackgroundColor(
            $item,
            $this->session->authorSelectorProjectionState()->selectsCurrentNavigationState(...),
            ! NavigationRowLayout::carriesCurrentState($item)
        );
        if ( array() !== $colors ) {
            $markers[] = $marker = NavigationStyleProjector::ROW_BACKGROUND_CLASS_PREFIX . hash('sha256', serialize($colors));
            $this->session->generatedSupportStylesheetState()->registerNavigationRowBackground($marker, $colors);
        }
        $this->rowLayout ??= new NavigationRowLayout($this->session, $this->styleResolver);
        if ( $this->rowLayout->isContentRow($item) ) {
            $markers[] = NavigationStyleProjector::CONTENT_ROW_CLASS;
        }

        return implode(' ', $markers);
    }

    /** A box declaration only carries when it paints or pads visibly and safely. */
    private function safeNavigationBoxValue(string $property, string $value): bool
    {
        $lower = strtolower(trim($value));
        if ( '' === $lower
            || 1 === preg_match('~[{}<>;]|/\*|(?:expression|url)\s*\(|javascript\s*:~i', $value)
        ) {
            return false;
        }
        if ( in_array($lower, array( 'inherit', 'unset', 'initial', 'revert', 'revert-layer' ), true) ) {
            return false;
        }
        if ( 'background-color' === $property && in_array($lower, array( 'transparent', 'none' ), true) ) {
            return false;
        }
        if ( str_starts_with($property, 'padding') && preg_match('/^(?:0|0px|auto)$/', $lower) ) {
            return false;
        }

        return true;
    }

    /** Whether the element is, or contains, the toggle recognized for this navigation. */
    public function holdsNavigationToggle(DOMElement $navigation, DOMElement $element): bool
    {
        $toggle = null === $this->navigationToggleSuppressor ? null : $this->session->navigationProjectionState()->currentToggle($navigation)?->opener;
        return $toggle instanceof DOMElement && SourceDom::elementContains($element, $toggle);
    }

    /**
     * The display the browser cascade gives the element at the reference
     * viewport: static and applying conditional rules, ranked by specificity
     * and then source order, optionally falling back to the UA tag default.
     * A recognition signal only, never projected.
     */
    public function cascadeDisplay(DOMElement $element, bool $includeUaDefault = false): string
    {
        $display = CssValueInspector::declared(SourceDeclarations::parse($this->styleResolver->conditionalStyle()->controlSurfaceResolvedStyle($element)), 'display');
        if ( '' === $display ) {
            return $includeUaDefault ? $this->styleResolver->defaultTagDisplay($element) : '';
        }

        return $display;
    }

    public function isFloated(DOMElement $element): bool
    {
        $float = $this->styleResolver->authorViewport->reference($element, array( 'float' ))['float'] ?? 'none';
        return ! in_array(strtolower(trim((string) preg_replace('/\s*!important\s*$/i', '', $float))), array( '', 'none' ), true);
    }

    /** Compare the authored display contracts, including breakpoints outside the reference viewport. */
    public function hasDistinctDisplayBoxes(DOMElement $landmark, DOMElement $list): bool
    {
        $landmarkDisplay = $this->styleResolver->conditionalStyle()->declaredPresentation($landmark, 'display');
        $listDisplay = $this->styleResolver->conditionalStyle()->declaredPresentation($list, 'display');
        // An unstyled block landmark can still fold a block-level flex/grid
        // list. An inline list changes that outer formatting contract.
        $usesDefaults = $landmarkDisplay->isEmpty() || $listDisplay->isEmpty();
        $outer = $usesDefaults
            ? static fn(string $display): string => in_array($display, array('block', 'flex', 'grid', 'flow-root'), true) ? 'block' : $display
            : static fn(string $display): string => $display;
        $landmarkBase = $this->styleResolver->customProperties->resolve($landmarkDisplay->base(), $landmark) ?: $this->styleResolver->defaultTagDisplay($landmark);
        $listBase = $this->styleResolver->customProperties->resolve($listDisplay->base(), $list) ?: $this->styleResolver->defaultTagDisplay($list);
        $landmarkConditions = $landmarkDisplay->conditional();
        $listConditions = $listDisplay->conditional();
        if ($usesDefaults) {
            // Visibility alone belongs to the existing overlay state projection,
            // not to a new landmark box around the native responsive control.
            if ('none' === $landmarkBase) $landmarkBase = $this->styleResolver->defaultTagDisplay($landmark);
            if ('none' === $listBase) $listBase = $this->styleResolver->defaultTagDisplay($list);
            $visibleBox = static fn(string $display): bool => 'none' !== $display;
            $landmarkConditions = array_filter($landmarkConditions, $visibleBox);
            $listConditions = array_filter($listConditions, $visibleBox);
        }
        return $outer($landmarkBase) !== $outer($listBase)
            || array_map($outer, $landmarkConditions) !== array_map($outer, $listConditions);
    }

    public function isOutOfFlow(DOMElement $element): bool
    {
        return in_array(CssValueInspector::declared(SourceDeclarations::parse($this->resolvedStyle($element)), 'position'), array( 'fixed', 'absolute', 'sticky' ), true);
    }

    /**
     * Whether the landmark scrolls sideways, at any viewport, over a list that
     * states its own width. The two widths differ by design: the landmark's is
     * the visible strip and the list's (`min-width:fit-content`) is the content
     * that overflows it. One box holding both grows to its content and widens
     * the page instead of scrolling, so the list needs its own host.
     */
    public function scrollsSizedList(DOMElement $landmark, ?DOMElement $list): bool
    {
        if ( ! $list instanceof DOMElement || $list->isSameNode($landmark) ) {
            return false;
        }
        $conditional = $this->styleResolver->conditionalStyle();
        $states = static fn (DOMElement $element, array $properties, string $pattern): bool => array() !== preg_grep(
            $pattern,
            array_map(CssValueInspector::comparable(...), array_merge(array(), ...array_values($conditional->authorDeclaredValuesAtAnyViewport($element, $properties))))
        );

        // The first keyword of the shorthand is the horizontal axis. A list no
        // wider than its landmark (`width:100%`, `min-width:0`) can share its box.
        return $states($landmark, array( 'overflow', 'overflow-x' ), '/^(?:auto|scroll)(?![\w-])/')
            && $states($list, array( 'width', 'min-width' ), '/^(?!(?:auto|0(?:px)?|100%|initial|unset)(?:\s*!\s*important)?$)/');
    }

    /**
     * Whether every submenu of the list is contained by a box outside the
     * landmark, so the landmark's overflow does not clip it: the outermost
     * positioned box from the submenu up to the landmark is an out-of-flow
     * panel inside the item, not the item, the list or the landmark itself.
     */
    public function submenusEscapeLandmark(DOMElement $landmark, ?DOMElement $list): bool
    {
        $escapes = false;
        foreach ( $list?->childNodes ?? array() as $item ) {
            if ( ! $item instanceof DOMElement ) {
                continue;
            }
            $submenu = $item->getElementsByTagName('ul')->item(0) ?? $item->getElementsByTagName('ol')->item(0);
            if ( ! $submenu instanceof DOMElement ) {
                continue;
            }
            $outermost = array();
            $inItem = true;
            for ( $box = $submenu; $box instanceof DOMElement; $box = $box->parentNode ) {
                $inItem = $inItem && ! $box->isSameNode($item);
                $positions = preg_grep(
                    '/^(?:static|initial|unset|revert|revert-layer)$/',
                    array_map(
                        static fn (string $value): string => CssValueInspector::comparable(CssValueInspector::withoutImportant($value)),
                        $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($box, array( 'position' ))['position'] ?? array()
                    ),
                    PREG_GREP_INVERT
                );
                if ( array() !== $positions ) {
                    if ( ! $inItem ) {
                        return false;
                    }
                    $outermost = $positions;
                }
                if ( $box->isSameNode($landmark) ) {
                    break;
                }
            }
            if ( array() === $outermost || array() !== array_diff($outermost, array( 'absolute', 'fixed' )) ) {
                return false;
            }
            $escapes = true;
        }

        return $escapes;
    }

    /**
     * Whether the element is hidden once its authored cascade — inline, static,
     * AND media/feature-conditional rules that apply at the desktop reference
     * viewport — is fully resolved. A `hidden md:flex` element correctly reads
     * as visible here; a `md:hidden` overlay duplicate reads as hidden.
     */
    public function isHiddenAtReferenceViewport(DOMElement $element): bool
    {
        $declarations = SourceDeclarations::parse($this->styleResolver->conditionalStyle()->controlSurfaceResolvedStyle($element));
        $display = CssValueInspector::declared($declarations, 'display');
        if ( 'none' === $display ) {
            return true;
        }
        $visibility = CssValueInspector::declared($declarations, 'visibility');
        if ( in_array($visibility, array( 'hidden', 'collapse' ), true) ) {
            return true;
        }
        $opacity = CssValueInspector::declared($declarations, 'opacity');

        return is_numeric($opacity) && 0.0 === (float) $opacity;
    }

    /**
     * A menu shown at the reference viewport whose source also shows an
     * equivalent copy elsewhere: its navigation serves both widths, so the
     * hides that swapped the copies must not hide it. Records the source
     * menu and returns the marker its navigation carries, or ''.
     */
    public function mergedDeviceNavigationMarker(DOMElement $element, DOMElement $navigationSource): string
    {
        if ( $this->isHiddenAtReferenceViewport($element) || null === $this->navigationToggleSuppressor ) {
            return '';
        }
        $state = $this->session->navigationProjectionState();
        $model = $state->model($element);
        if ( null === $model || '' !== $this->navigationToggleSuppressor->inlineMirrorMarker($element) || ! $model->hasEquivalentVariant ) {
            return '';
        }
        $projections = $this->session->authorSelectorProjectionState();
        $projections->markMergedDeviceNavigationSource($element);
        $projections->markMergedDeviceNavigationSource($navigationSource);

        $expanded = $state->isBuildingMirror() ? $model->mirrorExpandedMobile : $model->expandedMobile;
        if ( null !== $expanded ) {
            $marker = $projections->ensureSemanticMarker($navigationSource->getNodePath() ?? '');
            $host = '.wp-block-navigation.' . $marker;
            $width = $expanded['breakpoint'];
            $source = $expanded['source'];
            $properties = array('background', 'background-color', 'color', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'font-family', 'font-size', 'font-weight', 'line-height', 'text-align', 'text-decoration', 'border', 'border-radius');
            $declarations = fn (array $values): string => $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($values);
            $css = $host . '{display:flex!important;flex-direction:column!important;align-items:stretch!important;'
                . $declarations($this->styleResolver->authorViewport->atViewport($source, $properties, $width)) . '}'
                . $host . ' .wp-block-navigation__container{display:flex!important;flex-direction:column!important;align-items:stretch!important;width:100%}'
                . $host . ' .wp-block-navigation__container>.wp-block-navigation-item{float:none!important;width:100%}';
            $index = 0;
            foreach ($source->childNodes as $item) {
                if (! $item instanceof DOMElement || 'li' !== strtolower($item->tagName)) continue;
                ++$index;
                $target = $host . ' .wp-block-navigation__container>.wp-block-navigation-item:nth-child(' . $index . ')';
                $css .= $target . '{' . $declarations($this->styleResolver->authorViewport->atViewport($item, $properties, $width)) . '}';
                $anchor = $item->getElementsByTagName('a')->item(0);
                if ($anchor instanceof DOMElement) {
                    $css .= $target . '>.wp-block-navigation-item__content{' . $declarations($this->styleResolver->authorViewport->atViewport($anchor, $properties, $width)) . '}';
                }
            }
            $this->session->generatedSupportStylesheetState()->registerNativeNavigationOverlay($marker, '@media(max-width:' . $width . 'px){' . $css . '}');
            return AuthorSelectorProjectionState::MERGED_DEVICE_NAVIGATION_CLASS . ' ' . $marker;
        }

        return AuthorSelectorProjectionState::MERGED_DEVICE_NAVIGATION_CLASS;
    }

    public function responsiveOverlayMarker(DOMElement $element): string
    {
        OverlayContainingBlocks::release($this->session, $this->styleResolver, $element);
        return $this->projectedNavigation?->responsiveNavigationOverlayMarker($element) ?? '';
    }

    /**
     * Marker for a navigation anchor whose artwork core cannot save.
     *
     * core/navigation-link stores only a label and URL, so a source anchor's
     * inline SVG has nowhere to land. An icon-only anchor keeps its accessible
     * name as the saved label and has that icon replace it visually; an
     * anchor that ALSO shows a word keeps that word and gets the icon
     * projected beside it, on the side the source has it. Either way
     * the owning transformer registers the recovered presentation and this
     * returns an opaque marker class.
     */
    public function linkIconMarker(DOMElement $element): string
    {
        if ( ! $this->svgMaterializer instanceof SvgMaterializer
        ) {
            return '';
        }

        $svg = null;
        foreach ( $element->getElementsByTagName('svg') as $candidate ) {
            if ( $candidate instanceof DOMElement ) {
                $svg = $candidate;
                break;
            }
        }
        if ( ! $svg instanceof DOMElement || ! SourceDom::svgHasDrawableContent($svg) ) {
            return '';
        }

        $markup = $this->svgMaterializer->standaloneSvgMarkup($svg);
        if ( '' === $markup || ! SourceDom::isSafeSvgContent($markup) ) {
            return '';
        }
        $markup = SvgMaterializer::ensureSvgImageNamespace($markup);

        $box = $this->navigationLinkIconBox($svg);
        if ( '' === $box ) {
            return '';
        }

        $responsiveBoxes = array();
        foreach ($this->styleResolver->conditionalStyle()->inheritedBoxMediaConditions($svg) as $conditions) {
            $responsiveBox = $this->navigationLinkIconBox($svg, $conditions);
            if ('' !== $responsiveBox && $responsiveBox !== $box) {
                $responsiveBoxes[] = array('conditions' => $conditions, 'box' => $responsiveBox);
            }
        }

        // This background is replacement DOM artwork, not an authored anchor
        // background. Projected anchor resets (including shared route styles)
        // must not erase the SVG that Core cannot persist in its label.
        $scale = $this->navigationLinkIconScale($svg, $element);
        $background = ';background-image:url("data:image/svg+xml,' . rawurlencode($markup) . '")'
            . ';background-repeat:no-repeat;background-position:center;background-size:'
            . (1.0 === $scale ? 'contain' : round($scale * 100, 4) . '% ' . round($scale * 100, 4) . '%');

        if ( '' === trim($element->textContent ?? '') ) {
            // The icon is the anchor's only content. A source item can keep its
            // own text line box (e.g. `display:inline-block` with an inherited
            // line-height), where a baseline-aligned box sits below the item
            // and its `overflow:hidden` clips the icon away.
            $declarations = 'display:inline-block;vertical-align:top;' . $box . $background . ';font-size:0;line-height:0;color:transparent';
            $marker = 'blocks-engine-navigation-link-icon-' . substr(hash('sha256', $declarations . json_encode($responsiveBoxes)), 0, 12);
            $this->session->generatedSupportStylesheetState()->registerNavigationLinkIcon($marker, $declarations);
            $this->session->generatedSupportStylesheetState()->registerNavigationIconBoxes($marker, $responsiveBoxes);

            return $marker;
        }

        // One artwork colour that follows the link's text keeps following it,
        // on hover too, when the drawing is a mask over that colour.
        if ( self::paintsOnlyInTextColor($svg, $markup) && $this->takesLinkColor($svg, $element) ) {
            $size = 1.0 === $scale ? 'contain' : round($scale * 100, 4) . '% ' . round($scale * 100, 4) . '%';
            $image = 'url("data:image/svg+xml,' . rawurlencode($markup) . '") center/' . $size . ' no-repeat';
            $background = ';background-color:currentColor;-webkit-mask:' . $image . ';mask:' . $image;
        }
        $trailing = self::followsLinkText($svg, $element);
        // The author's own mark on that side of the link keeps its place, and one
        // on the other side keeps the link's gap; the icon then goes inside the label.
        $marginProperty = 'margin-inline-' . ( $trailing ? 'start' : 'end' );
        $gap = $this->navigationLinkIconGap($svg, $element, $trailing);
        $iconSpacing = $this->responsiveNavigationIconSpacing($svg, $element, $trailing, $marginProperty);
        $gapped = '' !== $this->declaredColumnGap($element) || $iconSpacing['hasLinkGap'];
        $mark = $this->styleResolver->pseudoElementDeclarations($element, $trailing ? 'before' : 'after');
        $inLabel = isset($this->styleResolver->pseudoElementDeclarations($element, $trailing ? 'after' : 'before')['content'])
            || ( $gapped && isset($mark['content']) && ! in_array($mark['position'] ?? '', array( 'absolute', 'fixed' ), true) );
        $holdsGap = $gapped && ! $inLabel;
        if ( array() !== $iconSpacing['rules'] ) {
            $gap = $iconSpacing['base'];
            array_push($responsiveBoxes, ...$iconSpacing['rules']);
        }
        // In a line of text an icon stands where its own alignment puts it.
        $align = 'middle';
        if ( $this->sitsInLinkLine($svg, $element) ) {
            $align = strtolower(trim($this->styleResolver->conditionalStyle()->declaredPresentation($svg, 'vertical-align')->resolvedValue()));
            $align = 1 === preg_match('/^-?[\w.%-]+$/', $align) ? $align : 'baseline';
        }
        $declarations = 'content:"";display:inline-block;flex-shrink:0;vertical-align:' . $align . ';' . $marginProperty . ':' . $gap . ';' . $box . $background;
        $marker = 'blocks-engine-navigation-link-' . ( $trailing ? 'trailing' : 'leading' ) . ( $inLabel ? '-label' : '' ) . '-icon-' . substr(hash('sha256', $declarations . json_encode($responsiveBoxes) . ( $holdsGap ? 'gap' : '' )), 0, 12);
        $this->session->generatedSupportStylesheetState()->registerNavigationLinkLeadingIcon($marker, $declarations, $holdsGap);
        $this->session->generatedSupportStylesheetState()->registerNavigationIconBoxes($marker, $responsiveBoxes);

        return $marker;
    }

    /** Whether all of a link's text comes before its icon. */
    private static function followsLinkText(DOMElement $svg, DOMElement $anchor): bool
    {
        for ( $node = $svg; $node !== $anchor && $node instanceof DOMElement; $node = $node->parentNode ) {
            for ( $next = $node->nextSibling; null !== $next; $next = $next->nextSibling ) {
                if ( '' !== trim($next->textContent ?? '') ) return false;
            }
        }
        return true;
    }

    /** Whether every shape of a drawing is painted in the text colour around it. */
    private static function paintsOnlyInTextColor(DOMElement $svg, string $materialized): bool
    {
        $source = (string) $svg->ownerDocument?->saveHTML($svg);
        if ( false === stripos($source, 'currentColor') || 1 !== preg_match('/^<svg\b[^>]*\sfill="/i', $materialized)
            || 1 === preg_match('/<(?:image|style|mask|filter|text)\b|url\(/i', $materialized) ) {
            return false;
        }
        preg_match_all('/(?:\s(?:fill|stroke)="|[";\s](?:fill|stroke):)\s*([^";]+)/i', $materialized, $paints);
        return 1 === count(array_diff(array_unique(array_map(static fn (string $paint): string => strtolower(trim($paint)), $paints[1])), array( 'none', 'transparent' )));
    }

    /** Whether a drawing and its shapes keep the text colour of their link. */
    private function takesLinkColor(DOMElement $svg, DOMElement $anchor): bool
    {
        $color = $this->styleResolver->resolvedInheritedSvgPaintValue($anchor, 'color');
        foreach ( SourceDom::subtreeElements($svg) as $shape ) {
            if ( $color !== $this->styleResolver->resolvedInheritedSvgPaintValue($shape, 'color') ) return false;
        }
        return true;
    }

    /** Whether an icon is set in the link's own line of text, not in a flex or grid box. */
    private function sitsInLinkLine(DOMElement $svg, DOMElement $anchor): bool
    {
        return $svg->parentNode === $anchor
            && 1 !== preg_match('/(?:flex|grid)$/i', trim((string) ($this->styleResolver->resolvedPresentationDeclarations($anchor)['display'] ?? '')))
            && 'block' !== ($this->styleResolver->resolvedPresentationDeclarations($svg)['display'] ?? '');
    }

    /**
     * The space the source placed between an icon and its label: its own
     * margin and the space character in a line of text, or the gap of the
     * nearest ancestor (up to the anchor) that declares one. A flex box with
     * neither has none. Falls back to a small default elsewhere, so a source that expressed the gap only as component
     * internals (not CSS) still gets a readable, non-zero separation.
     */
    private function navigationLinkIconGap(DOMElement $svg, DOMElement $anchor, bool $trailing): string
    {
        $margin = trim((string) ($this->styleResolver->resolvedPresentationDeclarations($svg)[$trailing === $this->styleResolver->isRightToLeft($anchor) ? 'margin-right' : 'margin-left'] ?? ''));
        $length = '/^(?=.*[1-9])\d*\.?\d+[a-z]+$/i';
        $margin = 1 === preg_match($length, $margin) ? $margin : '';
        $beside = $trailing ? $svg->previousSibling : $svg->nextSibling;
        $spaced = $beside instanceof \DOMText && 1 === preg_match($trailing ? '/\s$/' : '/^\s/', $beside->data);
        if ( $spaced && $this->sitsInLinkLine($svg, $anchor) ) {
            return '' === $margin ? '0.25em' : 'calc(0.25em + ' . $margin . ')';
        }
        if ( '' !== $margin ) {
            // The flex or grid box that holds both adds its gap to the margin.
            $box = $svg->parentNode;
            while ( $box !== $anchor && $box instanceof DOMElement && trim($box->textContent) === trim($svg->textContent) ) {
                $box = $box->parentNode;
            }
            $layout = $box instanceof DOMElement ? $this->styleResolver->resolvedPresentationDeclarations($box) : array();
            $gap = 1 === preg_match('/(?:flex|grid)$/i', trim((string) ($layout['display'] ?? '')))
                && ! str_starts_with(strtolower(trim((string) ($layout['flex-direction'] ?? ''))), 'column')
                ? $this->declaredColumnGap($box) : '';
            return 1 === preg_match($length, $gap) ? 'calc(' . $gap . ' + ' . $margin . ')' : $margin;
        }
        $node  = $svg->parentNode;
        $depth = 0;
        while ( $node instanceof DOMElement && $depth < 4 ) {
            ++$depth;
            $columnGap = $this->declaredColumnGap($node);
            if ( '' !== $columnGap ) {
                return $columnGap;
            }
            if ( 'a' === strtolower($node->tagName) ) {
                break;
            }
            $node = $node->parentNode;
        }

        $box = $svg->parentNode;
        if ( $box instanceof DOMElement && 1 === preg_match('/^(?:inline-)?flex$/i', trim((string) ($this->styleResolver->resolvedPresentationDeclarations($box)['display'] ?? ''))) ) {
            // The label carries its own margin and padding.
            return '0';
        }

        return '0.375rem';
    }

    /**
     * The two parts of the replacement margin have independent cascades. When
     * both vary, carry them separately so overlapping queries add their winners.
     *
     * @return array{base:string, hasLinkGap:bool, rules:list<array{conditions:list<string>,box:string}>}
     */
    private function responsiveNavigationIconSpacing(DOMElement $svg, DOMElement $anchor, bool $trailing, string $property): array
    {
        $box = $svg->parentNode;
        while ( $box instanceof DOMElement && $box !== $anchor && trim($box->textContent) === trim($svg->textContent) ) {
            $box = $box->parentNode;
        }
        $layout = $box instanceof DOMElement ? $this->styleResolver->resolvedPresentationDeclarations($box) : array();
        $result = array('base' => '0', 'hasLinkGap' => false, 'rules' => array());
        if ( ! $box instanceof DOMElement || ! preg_match('/(?:flex|grid)$/i', $layout['display'] ?? '')
            || str_starts_with($layout['flex-direction'] ?? '', 'column') ) {
            return $result;
        }

        $conditional = $this->styleResolver->conditionalStyle();
        $gap = $conditional->responsiveSpacing($box, 'column-gap');
        $marginSide = $trailing === $this->styleResolver->isRightToLeft($anchor) ? 'margin-right' : 'margin-left';
        $margin = $conditional->responsiveSpacing($svg, $marginSide);
        $sum = static fn (string $gap, string $margin): string => ! CssValueInspector::isNonZero($margin) ? $gap
            : ( ! CssValueInspector::isNonZero($gap) ? $margin : 'calc(' . $gap . ' + ' . $margin . ')' );
        $result['base'] = $sum($gap['base'], $margin['base']);
        $result['hasLinkGap'] = $box === $anchor && array() !== $gap['conditional'];
        $both = array() !== $gap['conditional'] && array() !== $margin['conditional'];
        $length = static fn (string $value): string => CssValueInspector::isNonZero($value) ? $value : '0px';
        foreach ( $gap['conditional'] as $query => $value ) {
            $result['rules'][] = array('conditions' => explode('{', $query), 'box' => $both ? '--be-icon-gap:' . $length($value) : $property . ':' . $sum($value, $margin['base']));
        }
        foreach ( $margin['conditional'] as $query => $value ) {
            $result['rules'][] = array('conditions' => explode('{', $query), 'box' => $both ? '--be-icon-margin:' . $length($value) : $property . ':' . $sum($gap['base'], $value));
        }
        if ( $both ) {
            $result['base'] = 'calc(var(--be-icon-gap,' . $length($gap['base']) . ') + var(--be-icon-margin,' . $length($margin['base']) . '))';
        }

        return $result;
    }

    /** The space an element's own gap puts between its columns, or an empty string. */
    private function declaredColumnGap(DOMElement $element): string
    {
        $declarations = $this->styleResolver->resolvedPresentationDeclarations($element);
        foreach ( array( 'column-gap', 'gap' ) as $property ) {
            $value = trim((string) ($declarations[$property] ?? ''));
            if ( '' === $value || preg_match('/[{}<>;]/', $value) ) {
                continue;
            }
            $parts = preg_split('/\s+/', $value) ?: array( $value );
            $columnGap = trim((string) end($parts));
            if ( '' !== $columnGap && 1 === preg_match('/^\.?\d/', $columnGap) ) {
                return $columnGap;
            }
        }

        return '';
    }

    /**
     * Record navigation presentation the source inherits rather than declares.
     *
     * Deliberately returns nothing: a per-document value must not reach block
     * markup, because shell identity compares that markup across documents and
     * a value that varies by page would fragment one shared template part into
     * several. The recorded presentation is delivered as CSS instead.
     *
     * @param array<int, string> $authorClasses Classes already present on the block.
     * @param bool $navigationOwnsColor The block carries its links' colour as its own text colour.
     */
    public function recordInheritedPresentation(DOMElement $element, array $authorClasses, bool $recoverItemPresentation = true, bool $navigationOwnsColor = false): void
    {
        if ($recoverItemPresentation) {
            $this->recordInheritedNavigationPresentation($element, $authorClasses, $navigationOwnsColor);
        }
    }

    /**
     * Translate inherited inline-item packing without freezing media variants.
     *
     * @param array<string,mixed> $attrs
     */
    public function inheritedListPackingAlignment(DOMElement $list, array &$attrs, bool $inlineFlow = false): string
    {
        $alignment = strtolower($this->styleResolver->typography()->authoredInheritedPropertyWinner($list, 'text-align'));
        $justify = static fn (string $value): string => match ( strtolower($value) ) {
            'right', 'end' => 'flex-end',
            'center' => 'center',
            default => 'flex-start',
        };
        // Only a media stack that changes the packing needs projection; an
        // unrelated conditional ancestor rule (a motion custom property) would
        // otherwise add a per-document marker that splits shared chrome.
        // Each stack is read on its own: a box restating text-align under a
        // different media condition (a tablet drawer's `left` on the wrapper)
        // must not hide a farther ancestor's packing for the rest of the stack.
        // Once any stack changes the packing, every stack that states one is
        // replayed, farthest declaration first, so where stacks overlap the
        // nearer box wins as it does in the source.
        $packingValue = $inlineFlow
            ? static fn (string $value): string => match ( strtolower($value) ) {
                'left', 'right', 'start', 'end', 'center', 'justify' => strtolower($value),
                default => 'start',
            }
            : $justify;
        $base = $packingValue($inlineFlow
            ? $this->styleResolver->typography()->conditionedInheritedPropertyOrigin($list, 'text-align', array())['value']
            : $this->styleResolver->typography()->authoredInheritedPropertyWinner($list, 'text-align', true));
        $packings = array();
        $changes = false;
        foreach ( $this->styleResolver->conditionalStyle()->inheritedBoxMediaConditions($list) as $stack ) {
            $origin = $this->styleResolver->typography()->conditionedInheritedPropertyOrigin($list, 'text-align', $stack);
            if ( '' === $origin['value'] ) continue;
            $packing = $packingValue($origin['value']);
            $changes = $changes || $packing !== $base;
            $packings[] = array($stack, $packing, $origin['depth']);
        }
        if ( ! $changes && ! $inlineFlow ) return $alignment;
        // usort is stable, so stacks at one distance keep their source order.
        usort($packings, static fn (array $left, array $right): int => $right[2] <=> $left[2]);

        $source = SourceDom::elementSelector($list);
        $marker = 'blocks-engine-navigation-packing-' . substr(hash('sha256', $source), 0, 12);
        $attrs['className'] = trim((string) ($attrs['className'] ?? '') . ' ' . $marker);
        // Core nests the list inside its overlay boxes when the menu has one, so
        // the list is a descendant, not always a child, of the block root.
        $target = '.wp-block-navigation.' . $marker . ' .wp-block-navigation__container';
        $property = 'justify-content';
        if ( $inlineFlow ) {
            // The generated list has display:contents; text alignment still
            // inherits through it, but the host establishes the line boxes.
            $property = 'text-align';
            $target = '.wp-block-navigation.' . $marker;
            $this->sourceTargetProjection?->record($source, $target, 'text-align:' . $base);
            $this->projectInlineListTypography($list, $source, $target);
            $this->sourceTargetProjection?->record(
                $source,
                '.wp-block-navigation:where(.' . $marker . ')>:where(.wp-block-navigation__container)>.wp-block-navigation-item',
                'display:inline-block'
            );
        }
        foreach ( $packings as [$stack, $packing] ) {
            $this->sourceTargetProjection?->record($source, $target, $property . ':' . $packing . '!important', $stack);
        }

        return $alignment;
    }

    /** The spaces live outside the items and take the source list's font. */
    private function projectInlineListTypography(DOMElement $list, string $source, string $target): void
    {
        $typography = $this->styleResolver->typography();
        $properties = array('font-family', 'font-size', 'font-style', 'font-weight', 'letter-spacing', 'line-height', 'white-space', 'word-spacing');
        $stacks = $this->styleResolver->conditionalStyle()->inheritedBoxMediaConditions($list);
        foreach ( $properties as $property ) {
            $value = $typography->conditionedInheritedPropertyOrigin($list, $property, array())['value'];
            if ( '' !== $value ) {
                $this->sourceTargetProjection?->record($source, $target, $property . ':' . $this->navigationProjectionValue($value));
            }
            $variants = array();
            foreach ( $stacks as $stack ) {
                $origin = $typography->conditionedInheritedPropertyOrigin($list, $property, $stack);
                if ( '' !== $origin['value'] ) {
                    $variants[] = array($stack, $origin['value'], $origin['depth']);
                }
            }
            if ( ! array_filter($variants, static fn (array $entry): bool => $value !== $entry[1]) ) {
                continue;
            }
            usort($variants, static fn (array $left, array $right): int => $right[2] <=> $left[2]);
            foreach ( $variants as [$stack, $variant] ) {
                $this->sourceTargetProjection?->record($source, $target, $property . ':' . $this->navigationProjectionValue($variant), $stack);
            }
        }
    }

    public function isInNavigationColumn(DOMElement $item): bool
    {
        for ( $host = $item->parentNode; $host instanceof DOMElement; $host = $host->parentNode ) {
            $tag = strtolower($host->tagName);
            if ( in_array($tag, array( 'nav', 'ul', 'ol' ), true) && array() !== $this->navigationColumn($host) ) {
                return true;
            }
            if ( 'nav' === $tag ) {
                break;
            }
        }

        return false;
    }

    /** @return array<string, string> The visible column's resolved layout, if it has one. */
    public function navigationColumn(DOMElement $element): array
    {
        $properties = array( 'display', 'flex-direction', 'align-items' );
        $reference = $this->styleResolver->authorViewport->reference($element, $properties);
        if ( CssValueInspector::isFlexColumn($reference) ) {
            return $reference;
        }
        foreach ( $this->styleResolver->conditionalStyle()->propertyViewportWidths($element, $properties) as $width ) {
            $declarations = $this->styleResolver->authorViewport->atViewport($element, $properties, $width);
            if ( CssValueInspector::isFlexColumn($declarations) ) {
                return $declarations;
            }
        }

        return array();
    }

    /** Core's saved orientation is vertical; the author cascade still owns the live axes. */
    public function projectNavigationDirection(DOMElement $element, string $marker): void
    {
        $conditional = $this->styleResolver->conditionalStyle();
        $source = SourceDom::elementSelector($element);
        $host = ':root .wp-block-navigation.' . $marker;
        $target = $host . ',' . $host . ' .wp-block-navigation__container';
        $inline = SourceDeclarations::inline($element);
        // Neutralize Core's axis defaults where the source is silent. An
        // unconditional column can still change either axis at a breakpoint.
        foreach ( array( 'flex-direction' => 'row', 'align-items' => 'normal', 'justify-content' => 'normal' ) as $property => $default ) {
            $presentation = $conditional->declaredPresentation($element, $property);
            $base = $presentation->base();
            $variants = $presentation->conditional();
            if ( isset($inline[$property]) && (!CssValueInspector::isImportant($base) || CssValueInspector::isImportant($inline[$property])) ) {
                $base = $inline[$property];
                $variants = CssValueInspector::isImportant($base) ? array() : array_filter($variants, CssValueInspector::isImportant(...));
            }
            foreach ( array( '' => $base ?: $default ) + $variants as $queries => $value ) {
                $this->sourceTargetProjection?->record($source, $target, $property . ':' . CssValueInspector::withoutImportant($value) . '!important', '' === $queries ? array() : explode('{', $queries));
            }
        }
    }

    /**
     * A flex row of bare anchors stretches them by default: every anchor box
     * is as tall as the row and its text sits at the row's top. Core centers
     * its synthetic list items in the list and each anchor inside its item, so
     * a link that wraps onto a second line drops its one-line siblings to the
     * row's middle. Restore the source's stretch on both synthetic boxes.
     * Only an alignment the author leaves at its default (or states as
     * `normal`/`stretch`) at every viewport is restated; any other value is
     * left to core and the projected author rules.
     *
     * @param array<int, string> $classes Classes the emitted block carries, so copied onto the container.
     */
    public function recordBareAnchorRowStretch(DOMElement $navigation, array $classes): void
    {
        if ( array() === $classes || ! $this->sourceTargetProjection instanceof SourceTargetProjectionState
            || ! in_array($this->styleResolver->conditionalStyle()->resolvedConditionalDisplay($navigation), array( 'flex', 'inline-flex' ), true) ) {
            return;
        }
        $direction = $this->styleResolver->conditionalStyle()->declaredPresentation($navigation, 'flex-direction');
        $alignment = $this->styleResolver->conditionalStyle()->declaredPresentation($navigation, 'align-items');
        $isDefault = static fn (string $value, array $defaults): bool => in_array(strtolower(CssValueInspector::withoutImportant($value)), $defaults, true);
        if ( $direction->isConditional() || ! $isDefault($direction->base(), array( '', 'row', 'row-reverse' ))
            || $alignment->isConditional() || ! $isDefault($alignment->base(), array( '', 'normal', 'stretch' )) ) {
            return;
        }
        $host = '.wp-block-navigation' . CssIdent::compoundClassSelector($classes);
        $this->sourceTargetProjection->record(
            SourceDom::elementSelector($navigation),
            $host . ' :is(.wp-block-navigation__container,.wp-block-navigation-item)',
            'align-items:normal'
        );
    }

    /**
     * Core makes every menu link a block. State the display the author gives a
     * row of bare inline links, with its conditions, over the inline default.
     */
    public function recordInlineLinkDisplay(DOMElement $navigation, DOMElement $anchor): void
    {
        foreach ( $this->styleResolver->conditionalStyle()->authoredControlPresentation($anchor, array( 'display' )) as $condition => $declarations ) {
            if ( ! isset($declarations['display']) ) {
                continue;
            }
            $selector = SourceDom::elementSelector($navigation);
            $this->pendingInheritedPresentations[] = array( 'path' => $navigation->getNodePath() ?? '', 'source' => $selector, 'classes' => array(), 'declarations' => '' === $condition ? 'display:' . $declarations['display'] : '', 'variants' => '' === $condition ? array() : array( array( 'conditions' => explode('{', $condition), 'declarations' => 'display:' . $declarations['display'] ) ) );
        }
    }

    /** Record unsupported source residue on the native element replacing it. */
    /**
     * Uniform `scale()` transforms between the anchor and its SVG enlarge the
     * artwork around its center (an icon set scaled by a custom property, say).
     * The replacement background carries that factor; any other transform is
     * left as authored artwork size.
     */
    private function navigationLinkIconScale(DOMElement $svg, DOMElement $anchor): float
    {
        $scale = 1.0;
        for ( $node = $svg; $node instanceof DOMElement && ! $node->isSameNode($anchor); $node = $node->parentNode ) {
            $transform = trim((string) ($this->styleResolver->authorViewport->reference($node, array( 'transform' ))['transform'] ?? ''));
            $transform = trim(preg_replace('/\s*!\s*important\s*$/i', '', $this->styleResolver->customProperties->resolve($transform, $node)) ?? '');
            if ( '' === $transform || 'none' === strtolower($transform) ) {
                continue;
            }
            if ( 1 !== preg_match('/^scale\(\s*(\d+(?:\.\d+)?)\s*\)$/i', $transform, $match) ) {
                return 1.0;
            }
            $scale *= (float) $match[1];
        }

        return $scale > 0 ? $scale : 1.0;
    }

    private function navigationLinkIconBox(DOMElement $svg, ?array $conditions = null): string
    {
        $presentation = fn (DOMElement $node): array => null === $conditions
            ? $this->styleResolver->resolvedPresentationDeclarations($node)
            : $this->styleResolver->conditionalStyle()->conditionedBoxPresentation($node, $conditions);
        $declarations = $presentation($svg);
        $dimensions = array();
        foreach ( array( 'width', 'height' ) as $property ) {
            $value = trim((string) ($declarations[$property] ?? ''));
            if ( '' === $value || preg_match('/[{}<>;]/', $value) ) {
                $value = trim(SourceDom::attr($svg, $property));
                $value = '' === $value || ! is_numeric($value) ? '' : $value . 'px';
            }
            if ( '' === $value || 1 === preg_match('/^(?:0|auto|none)$/i', $value) ) {
                return '';
            }
            // Percentages belong to the SVG's source containing box, not the
            // replacement anchor (whose size would then depend on itself).
            $node = $svg;
            $scale = 1.0;
            while ( 1 === preg_match('/^(\d+(?:\.\d+)?)%$/', $value, $percentage) ) {
                $node = $node->parentNode;
                if ( ! $node instanceof DOMElement ) {
                    return '';
                }
                $parentDeclarations = $presentation($node);
                if ( 'contents' === ($parentDeclarations['display'] ?? '') ) {
                    continue;
                }
                $parentValue = trim((string) ($parentDeclarations[$property] ?? ''));
                if ( '' === $parentValue || preg_match('/[{}<>;]/', $parentValue) || in_array(strtolower($parentValue), array( 'auto', 'none' ), true) ) {
                    return '';
                }
                $scale *= (float) $percentage[1] / 100;
                $value = $parentValue;
            }
            if ( 1.0 !== $scale ) {
                $value = 'calc(' . $value . ' * ' . $scale . ')';
            }
            $dimensions[] = $property . ':' . $value;
        }

        return implode(';', $dimensions);
    }

    /**
     * Recover navigation presentation from the source elements native markup replaces.
     *
     * Builders commonly declare menu type and colour on a wrapper between the
     * anchor and the nav. core/navigation emits its own item markup, so that
     * wrapper does not survive and its rule is left in the stylesheet with
     * nothing to match, which drops the menu to the destination theme's
     * defaults. Read the presentation from the source element the native item
     * stands in for, and state it on that native counterpart.
     *
     * The recovered rule is a nav-descendant selector, so it reaches every
     * item. Only properties every source anchor actually shares may land
     * there; a uniquely styled child (a gradient-text wordmark beside plain
     * links) must keep its own type. `color: transparent` is refused even
     * when shared: it is only legible with `background-clip: text` and a
     * background image, neither of which this projection carries, so
     * replaying it always paints invisible text.
     *
     * Delivered as CSS rather than written onto the block: shell identity
     * compares block markup across documents, so a value that varies per page
     * would split one shared template part into one part per page.
     *
     * A navigation that owns its links' colour paints them through its text
     * colour, so restating that colour on every anchor would only keep an
     * editor's colour from reaching them.
     *
     * @param array<int, string> $authorClasses
     */
    private function recordInheritedNavigationPresentation(DOMElement $navigation, array $authorClasses, bool $navigationOwnsColor = false): void
    {
        if ( array() === $authorClasses || ! $this->sourceTargetProjection instanceof SourceTargetProjectionState ) {
            return;
        }

        $anchors = array();
        foreach ( $navigation->getElementsByTagName('a') as $candidate ) {
            if ( $candidate instanceof DOMElement ) {
                $anchors[] = $candidate;
            }
        }
        if ( array() === $anchors ) {
            return;
        }

        // A recovered colour would cover the browser's own on the links that show it.
        $showsDefaultColor = array() !== array_filter($anchors, $this->defaultLinkPresentation()->showsDefaultColor(...));
        $declarations = $projected = array();
        // Every property below walks the same anchors and ancestors.
        $resolvedDeclarations = new \SplObjectStorage();
        // `font` first: builders commonly state menu type as the shorthand, and
        // a longhand found further out should not silently outrank it.
        foreach ( array( 'font', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'letter-spacing', 'text-transform' ) as $property ) {
            if (('color' === $property && ($navigationOwnsColor || $showsDefaultColor)) || $this->nativeNavigationParentOwnsPresentation($anchors, $navigation, $property)) continue;
            $value = $this->sharedNavigationItemPresentationValue($anchors, $navigation, $property, $resolvedDeclarations);
            // The source component resolves this formula against its own width.
            // Replaying it on Core's replacement anchor changes that reference
            // and inflates the label. The promoted item retains the source
            // wrapper class, so the anchor can inherit the original value.
            if ( in_array($property, array( 'font', 'font-size' ), true) && str_contains($value, '--scaling-factor') ) {
                continue;
            }
            if ( 'color' === $property && CssValueInspector::isTransparentColor($value) ) {
                continue;
            }
            if ( '' !== $value ) {
                $declarations[] = $property . ':' . $this->navigationProjectionValue($value);
                array_push($projected, ...('font' === $property ? array( 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height' ) : array( $property )));
            }
        }
        if ( array() === $declarations ) {
            return;
        }

        // Equal author classes do not make equal menus: a captured dialog
        // copy carries the inline menu's classes but not its cascade. The
        // rule is published once the emitted block has its instance scope.
        $this->pendingInheritedPresentations[] = array('path' => $navigation->getNodePath() ?? '', 'source' => SourceDom::elementSelector($navigation), 'classes' => $authorClasses, 'declarations' => implode(';', $declarations), 'variants' => $this->inheritedNavigationPresentationVariants($anchors, $navigation, array_unique($projected)));
    }

    /**
     * The recovered rule outranks the menu's own breakpoint rules on Core's
     * anchors, so a value the links take differently under a screen media
     * condition must be restated under that condition too.
     *
     * Every stack is read on its own: a rule under another condition does not
     * hide this one's value for the widths that rule leaves alone. The
     * variants keep the source's cascade order per property, so where stacks
     * overlap the same one wins. A stack that resolves to the resting value
     * needs restating only once an earlier variant could cover it.
     *
     * @param list<DOMElement> $anchors
     * @param array<int, string> $properties
     * @return list<array{conditions: list<string>, declarations: string}>
     */
    private function inheritedNavigationPresentationVariants(array $anchors, DOMElement $navigation, array $properties): array
    {
        $typography = $this->styleResolver->typography();
        $analyzer = $this->styleResolver->stylesheetRuleAnalyzer();
        $variants = array();
        foreach ( $properties as $property ) {
            $stacks = array();
            $resting = array();
            foreach ( $anchors as $anchor ) {
                $stacks += $typography->screenMediaConditionsInCascadeOrder($anchor, $navigation, $property);
                $resting[] = $typography->authoredInheritedPropertyWinner($anchor, $property);
            }
            $resting = array_unique($resting);
            $position = -1;
            foreach ( $stacks as $conditions ) {
                $values = array_unique(array_map(static fn (DOMElement $anchor): string => $typography->conditionedInheritedPropertyOrigin($anchor, $property, $conditions)['value'], $anchors));
                if ( 1 !== count($values) || '' === $values[0] || ( -1 === $position && $values === $resting ) ) {
                    continue;
                }
                $declarations = $analyzer->safeVisualDeclarations(array( $property => $this->navigationProjectionValue($values[0]) ));
                if ( array() === $declarations ) {
                    continue;
                }
                // Share a rule with other properties unless that would move
                // this declaration before the property's previous variant.
                do {
                    ++$position;
                } while ( isset($variants[ $position ]) && $variants[ $position ]['conditions'] !== $conditions );
                $variants[ $position ]['conditions'] = $conditions;
                $variants[ $position ]['declarations'] = ( $variants[ $position ]['declarations'] ?? array() ) + $declarations;
            }
        }

        return array_map(static fn (array $variant): array => array( 'conditions' => $variant['conditions'], 'declarations' => $analyzer->cssDeclarationString($variant['declarations']) ), $variants);
    }

    /** A link's own resting value for a text property, or '' when it only inherits one. */
    public function restingLinkText(DOMElement $anchor, string $property): string
    {
        $value = $this->restingDeclaration($anchor, $property);

        return '' === $value && 'color' === $property ? $this->restingLabelColor($anchor) : $value;
    }

    /**
     * The one resting colour the boxes around a link's text all paint it, for
     * a link that states none itself (`<a><p class="label">`), or ''.
     */
    private function restingLabelColor(DOMElement $anchor): string
    {
        $colors = array();
        foreach ( ( new \DOMXPath($anchor->ownerDocument) )->query('.//text()[normalize-space()]', $anchor) ?: array() as $text ) {
            $color = '';
            for ( $box = $text->parentNode; '' === $color && $box instanceof DOMElement && ! $box->isSameNode($anchor); $box = $box->parentNode ) {
                $color = $this->restingDeclaration($box, 'color');
            }
            $colors[ CssValueInspector::comparable($color) ] = $color;
        }

        return 1 === count($colors) ? (string) reset($colors) : '';
    }

    private function restingDeclaration(DOMElement $element, string $property): string
    {
        $value = trim(CssValueInspector::withoutImportant(SourceDeclarations::parse($this->restingStyle($element))[ $property ] ?? ''));

        return in_array(strtolower($value), array( 'inherit', 'unset', 'initial', 'revert', 'revert-layer' ), true) ? '' : $value;
    }

    /**
     * Keep everything the imported menu already inherits as it was once the
     * navigation owns its links' text: the items' line boxes and icons, the
     * submenu panels and the overlay's buttons. Returns the values that can be
     * owned; one whose inherited counterpart is not known stays on the links.
     *
     * @param list<DOMElement> $items The top-level items.
     * @param array<string, mixed> $attrs
     * @param array<string, string> $owned
     * @return array<string, string>
     */
    public function retainInheritedItemText(DOMElement $navigation, array $items, array $attrs, array $owned): array
    {
        $host = $items[0]->parentNode;
        if ( ! $this->publishesSubjects || ! $host instanceof DOMElement ) {
            return array();
        }
        $typography = $this->styleResolver->typography();
        $inherited = array();
        foreach ( array_keys($owned) as $property ) {
            $inherited[ $property ] = 'font-size' === $property
                ? $typography->inheritedFontSize($host)
                : ( $typography->resolvedInheritedTypographyValue($host, $property) ?: 'initial' );
        }
        $root = $host->ownerDocument?->documentElement ?? $host;
        $variants = $this->inheritedNavigationPresentationVariants(array( $host ), $root, array_keys($owned));
        $relative = '/[\d.](?:%|em|ex|ch|lh)(?![a-z])/i';
        // A length in `em` on the menu's own boxes follows its font size.
        $boxes = (string) json_encode(array( $attrs['style'] ?? array(), array_diff_key($this->resolvedDeclarations($host), array( 'font-size' => '' )), array_diff_key($this->resolvedDeclarations($navigation), array( 'font-size' => '' )) ));
        if ( '' === ( $inherited['font-size'] ?? '' )
            || 1 === preg_match('/[\d.](?:em|ex|ch|lh)(?![a-z])|"line-height":"[\d.]+%/i', $boxes)
            || array() !== array_filter($variants, static fn (array $variant): bool => 1 === preg_match($relative, SourceDeclarations::parse($variant['declarations'])['font-size'] ?? '')) ) {
            unset($owned['font-size'], $inherited['font-size']);
        }
        // A border the menu's boxes paint without a colour follows their text colour.
        foreach ( array_merge(array_values($this->resolvedDeclarations($host)), array_values($this->resolvedDeclarations($navigation))) as $value ) {
            $tokens = SourceDom::tokens(strtolower(CssValueInspector::withoutImportant($value)));
            if ( array() !== array_intersect($tokens, array( 'solid', 'dashed', 'dotted', 'double' )) && ! in_array('0', $tokens, true) && ! in_array('0px', $tokens, true) && count($tokens) > 1
                && ! str_contains($value, '(') && array() === array_filter($tokens, static fn (string $token): bool => 'currentcolor' !== $token && null !== CssColor::parse($token)) ) {
                unset($owned['color'], $inherited['color']);
            }
        }
        if ( array() === $owned ) {
            return array();
        }

        $analyzer = $this->styleResolver->stylesheetRuleAnalyzer();
        // An item's own rules outrank what it inherits, except a reset that
        // only says `inherit`, which would now read the navigation's value.
        $own = array();
        foreach ( $items as $element ) {
            if ( 'a' !== strtolower($element->tagName) ) {
                array_push($own, ...array_values(array_intersect_key($this->resolvedDeclarations($element), $owned + array( 'font' => '' ))));
            }
        }
        $resets = array_intersect($own, array( 'inherit', 'unset', '100%', '1em' ));
        if ( array() !== $resets && count($resets) !== count($own) ) {
            return array();
        }
        $important = static fn (string $css): string => array() === $resets ? $css : str_replace(';', '!important;', $css) . '!important';
        $rules = array(
            // WordPress repeats the navigation's classes on its list, whose
            // author rules would otherwise stop the owned values there.
            array( '%s .wp-block-navigation__container', array_fill_keys(array_keys($owned), 'inherit'), array() ),
            array(
                ':where(%s .wp-block-navigation__container>.wp-block-navigation-item%2$s)',
                $important($analyzer->cssDeclarationString($inherited)),
                array_map(static fn (array $variant): array => array( 'declarations' => $important($variant['declarations']) ) + $variant, $variants),
            ),
        );
        foreach ( array( 'open', 'close' ) as $button ) {
            // Core has its buttons inherit type with a tripled class.
            $rules[] = array( '%s.wp-block-navigation .wp-block-navigation__responsive-container-' . $button, $inherited, $variants );
        }
        if ( isset($owned['color']) && ! isset($attrs['customOverlayTextColor']) ) {
            // Core's default for a navigation without a text colour.
            $rules[] = array( '%s .wp-block-navigation__submenu-container', array( 'color' => '#000' ), array() );
            $rules[] = array( '%s.wp-block-navigation .is-menu-open .wp-block-navigation__responsive-container-close', array( 'color' => '#000' ), array() );
        }
        foreach ( $rules as [ $target, $declarations, $conditioned ] ) {
            $this->pendingInheritedPresentations[] = array( 'path' => $navigation->getNodePath() ?? '', 'source' => SourceDom::elementSelector($navigation), 'classes' => array(), 'declarations' => is_string($declarations) ? $declarations : $analyzer->cssDeclarationString($declarations), 'variants' => $conditioned, 'target' => $target, 'owned' => array_keys($owned) );
        }

        return $owned;
    }

    /**
     * Give a link added to the menu the padding its top-level links share.
     * core/navigation has no attribute for it, so a rule that leaves out the
     * imported links states it.
     *
     * @param list<DOMElement> $anchors The top-level links.
     * @param list<string> $owned The text properties the menu took over.
     */
    public function carrySharedLinkBox(DOMElement $navigation, array $anchors, array $owned): void
    {
        $boxes = array_map(fn (DOMElement $anchor): array => array_map(
            CssValueInspector::withoutImportant(...),
            array_intersect_key(
                SourceDeclarations::parse($this->restingStyle($anchor)),
                array_flip(array( 'display', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'padding-block', 'padding-inline' ))
            )
        ), $anchors);
        $box = $boxes[0] ?? array();
        if ( array() === $owned || array() === array_diff_key($box, array( 'display' => '' )) || str_contains(implode(' ', $box), 'var(')
            || array() !== array_filter($boxes, static fn (array $other): bool => $other !== $box) ) {
            return;
        }
        $this->pendingInheritedPresentations[] = array(
            'path' => $navigation->getNodePath() ?? '',
            'source' => SourceDom::elementSelector($navigation),
            'classes' => array(),
            'declarations' => $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($box),
            'variants' => array(),
            'target' => ':where(%s .wp-block-navigation__container)>.wp-block-navigation-link:not(%2$s)>.wp-block-navigation-item__content',
            'owned' => $owned,
        );
    }

    /** @var list<array{path: string, source: string, classes: array<int, string>, declarations: string, variants: list<array{conditions: list<string>, declarations: string}>, target?: string, owned?: list<string>}> */
    private array $pendingInheritedPresentations = array();

    /** @param array<string, mixed> $attrs @return list<string> The text properties a navigation block states natively. */
    private static function ownedLinkText(array $attrs): array
    {
        return array_keys(array_filter(array(
            'color' => $attrs['customTextColor'] ?? null,
            'font-size' => $attrs['style']['typography']['fontSize'] ?? null,
            'font-weight' => $attrs['style']['typography']['fontWeight'] ?? null,
        )));
    }

    /**
     * Publish recovered type only on the emitted menu that owns it.
     *
     * @param array<string, mixed> $block
     */
    private function publishInheritedNavigationPresentation(array &$block, DOMElement $source, string $scope): void
    {
        if (!$this->sourceTargetProjection instanceof SourceTargetProjectionState) return;
        $root = $source->getNodePath() ?? '';
        $classes = SourceDom::tokens((string) ($block['attrs']['className'] ?? ''));
        foreach ($this->pendingInheritedPresentations as $index => $pending) {
            // The correspondence is rooted at the list, while the recovered
            // inheritance may belong to its enclosing landmark.
            if ($pending['path'] !== $root && !str_starts_with($pending['path'], $root . '/') && !str_starts_with($root, $pending['path'] . '/')) continue;
            if (array() !== array_diff($pending['classes'], $classes)) continue;
            // Restating what the items inherited is only right on the menu
            // that took the values over, not on another reading of its source.
            if (isset($pending['owned']) && $pending['owned'] !== self::ownedLinkText($block['attrs'] ?? array())) continue;
            if ('' === $scope) {
                preg_match('/(?:^|\s)(blocks-engine-navigation-instance-[a-f0-9]{12}-[0-9]+)(?:\s|$)/', (string) ($block['attrs']['className'] ?? ''), $existing);
                $scope = $existing[1] ?? $this->navigationInstance($source, $pending['declarations']);
                $block['attrs']['className'] = SourceDom::mergeClassNames($block['attrs']['className'] ?? '', $scope);
            }
            $target = $pending['target'] ?? '%s .wp-block-navigation-item__content';
            // Imported items by their own markers: a class predicate would keep
            // every navigation class of the site at its internal name.
            $items = str_contains($target, '%2$s') ? self::topLevelItemMarkers($block) : '';
            if ('' !== $items || !str_contains($target, '%2$s')) {
                $this->recordInheritedNavigationPresentationRules($pending, sprintf($target, '.wp-block-navigation.' . $scope, $items));
            }
            unset($this->pendingInheritedPresentations[$index]);
        }
    }

    /** @param array<string, mixed> $block @return string A compound selecting the menu's imported top-level items, or ''. */
    private static function topLevelItemMarkers(array $block): string
    {
        $markers = array();
        foreach ($block['innerBlocks'] ?? array() as $item) {
            foreach (preg_grep('/^blocks-engine-navigation-(?:item|anchor)-/', SourceDom::tokens((string) ($item['attrs']['className'] ?? ''))) ?: array() as $marker) {
                $markers['.' . $marker] = true;
                break;
            }
        }

        return array() === $markers ? '' : ':is(' . implode(',', array_keys($markers)) . ')';
    }

    /** @param array{source: string, declarations: string, variants: list<array{conditions: list<string>, declarations: string}>} $pending */
    private function recordInheritedNavigationPresentationRules(array $pending, string $target): void
    {
        $this->sourceTargetProjection?->record($pending['source'], $target, $pending['declarations']);
        foreach ($pending['variants'] as $variant) {
            $this->sourceTargetProjection?->record($pending['source'], $target, $variant['declarations'], $variant['conditions']);
        }
    }

    /** A retained item/wrapper owns its inherited presentation, including state and query changes. */
    private function nativeNavigationParentOwnsPresentation(array $anchors, DOMElement $navigation, string $property): bool
    {
        $properties = 'font' === $property ? array('font', 'font-family', 'font-size', 'font-weight', 'font-style') : array($property);
        if (str_starts_with($property, 'font-')) $properties[] = 'font';
        $requested = array_flip($properties);
        $judged = new \SplObjectStorage();
        foreach ($anchors as $anchor) {
            for ($node = $anchor->parentNode; $node instanceof DOMElement && !$node->isSameNode($navigation); $node = $node->parentNode) {
                // This runs while the menu is still being recognised, before its
                // subjects are published, so the boxes this conversion retains
                // are its pending subjects; published ones alone would depend on
                // an earlier document having converted the same DOM path.
                // The anchors of a menu share their boxes: each is judged once.
                if (isset($judged[$node])) continue;
                $judged[$node] = true;
                $path = $node->getNodePath() ?? '';
                if (!isset($this->pendingNavigationSubjects[$path]) && '' === $this->session->authorSelectorProjectionState()->navigationSubject($path)) continue;
                foreach (SourceDeclarations::parse($node->getAttribute('style')) as $name => $value) {
                    if (in_array($name, $properties, true) && !in_array(strtolower(trim($value)), array('inherit', 'unset', 'revert', 'revert-layer'), true)) return true;
                }
                foreach ($this->session->authorStyleAnalysis()->subjectRuleCandidates($node) as $rule) {
                    $declared = array_intersect_key($requested, $rule['declarations']);
                    if (array() === $declared) continue;
                    $owned = array_filter(array_intersect_key($rule['declarations'], $declared), static fn(string $value): bool => !in_array(strtolower(CssValueInspector::withoutImportant($value)), array('inherit', 'unset', 'revert', 'revert-layer'), true));
                    if (array() === $owned) continue;
                    foreach ($rule['selectors'] as $selector) {
                        $text = (string) ($selector['selector'] ?? '');
                        if (!preg_match('/::?(?:before|after)\b/i', $text) && $this->session->sourceStyleResolutionState()->matches($node, $text)) return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Presentation every source anchor inside the navigation actually shares.
     *
     * @param list<DOMElement> $anchors
     * @param \SplObjectStorage<DOMElement, array<string, string>> $resolvedDeclarations
     */
    private function sharedNavigationItemPresentationValue(array $anchors, DOMElement $navigation, string $property, \SplObjectStorage $resolvedDeclarations): string
    {
        $shared = null;
        foreach ( $anchors as $anchor ) {
            $value = $this->navigationItemPresentationValue($anchor, $navigation, $property, $resolvedDeclarations);
            if ( null === $shared ) {
                $shared = $value;
                continue;
            }
            if ( $value !== $shared ) {
                return '';
            }
        }

        return is_string($shared) ? $shared : '';
    }

    /**
     * A promoted navigation is no longer inside the source component's query
     * container. Bind inherited container-width units to the viewport, the
     * responsive reference shared by the source page and its native replacement.
     */
    private function navigationProjectionValue(string $value): string
    {
        return preg_replace('/(?<![a-z-])cqw\b/i', 'vw', $value) ?? $value;
    }

    /**
     * Keep a painted, framed, or placed menu stated once.
     *
     * WordPress builds the inner `wp-block-navigation__container` list with the
     * block's own wrapper attributes, so every class the emitted block carries —
     * the source's classes and this engine's source markers alike — is copied
     * onto the list, and a source rule that styles the menu through any of them
     * matches twice. Paint renders stacked on itself; a frame — the menu's own
     * margin, padding, and rules — is charged twice and doubles the menu's
     * height; a placement (position, offsets, transform) turns the `nav` into a
     * zero-size positioned box with the list placed once more inside it, where
     * it shrinks to its longest word and wraps every item onto its own line.
     * Where the source states any of these, neutralise it on the inner container
     * so the `nav` keeps the single source declaration.
     *
     * A list the source places itself — a panel dropping below its nav — keeps
     * the placement families it states: the nav's position is then the list's
     * containing block, not a declaration the list must shed. Families only the
     * nav states are still reset, so a nav transform does not move the list
     * twice.
     *
     * @param DOMElement         $navigation The source element whose classes core/navigation carries.
     * @param array<int, string> $classes    Classes the emitted block carries, so copied onto the container: the source's own, or the engine's markers for a class-less source.
     * @param DOMElement|null    $list       The source list the container stands in for, when it is a distinct element.
     */
    public function recordNavigationContainerReset(DOMElement $navigation, array $classes, ?DOMElement $list = null): void
    {
        if ( array() === $classes || ! $this->sourceTargetProjection instanceof SourceTargetProjectionState ) {
            return;
        }

        $resets = array();
        // Reset each placement family the navigation states, except one the
        // source list states for itself (a panel dropping below its nav keeps
        // its own position; the nav's transform must still not reach it twice).
        $navigationPlacement = $this->placementFamilies($navigation);
        $listPlacement = $list instanceof DOMElement && ! $list->isSameNode($navigation) ? $this->placementFamilies($list) : array();
        foreach ( self::PLACEMENT_FAMILY_RESETS as $family => $declarations ) {
            if ( isset($navigationPlacement[ $family ]) && ! isset($listPlacement[ $family ]) ) {
                array_push($resets, ...$declarations);
            }
        }
        if ( $this->navigationDeclaresAny($navigation, array( 'background-color', 'background-image', 'background', 'border-top-left-radius', 'border-radius', 'box-shadow' )) ) {
            $resets[] = 'background:none!important';
            $resets[] = 'border-radius:0!important';
            $resets[] = 'box-shadow:none!important';
        }
        $frameProperties = array( 'padding', 'padding-top', 'padding-bottom', 'padding-block', 'border-top', 'border-bottom', 'border-block', 'border-width', 'border-top-width', 'border-bottom-width' );
        $conditionalResets = array();
        if ( $this->navigationDeclaresAny($navigation, $frameProperties) ) {
            $resets[] = 'padding:0!important';
            $resets[] = 'border:0!important';
        } else {
            // Keep breakpoint-only resets inside the source query and preserve
            // each part of the frame that a distinct list supplies itself.
            $conditional = $this->styleResolver->conditionalStyle();
            $listFrame = array();
            if ( $list instanceof DOMElement && ! $list->isSameNode($navigation) ) {
                foreach ( array_keys($conditional->authorDeclaredValuesAtAnyViewport($list, null)) as $property ) {
                    $listFrame[explode('-', $property, 2)[0]] = true;
                }
            }
            foreach ( $frameProperties as $property ) {
                $family = explode('-', $property, 2)[0];
                if ( isset($listFrame[$family]) ) {
                    continue;
                }
                $presentation = $conditional->declaredPresentation($navigation, $property);
                foreach ( $presentation->conditional() as $queries => $value ) {
                    if ( in_array(CssValueInspector::comparable($value), array( 'none', '0', '0px', '0 none' ), true) ) {
                        continue;
                    }
                    $conditionalResets[$queries][$family] = $family . ':0!important';
                }
            }
        }
        // Core already zeroes the container's margin, but a source rule keyed on
        // the menu class outranks that reset and offsets the list inside its own
        // nav. The `nav` keeps the source spacing.
        if ( $this->navigationDeclaresAny($navigation, array( 'margin', 'margin-top', 'margin-bottom', 'margin-block' )) ) {
            $resets[] = 'margin:0!important';
        }

        // A menu panel adopted as a captured dialog swaps its resting classes
        // when it opens (`hidden` at rest). Key the reset on the classes it
        // keeps in both states, or the list stops shedding the panel's frame
        // exactly when the menu shows.
        $restingState = CapturedDialogBlockContract::restingState(json_decode(SourceDom::attr($navigation, 'data-blocks-engine-resting-state'), true));
        if ( array() !== $restingState ) {
            $closed = SourceDom::tokens((string) ($restingState['closed']['class'] ?? ''));
            $opened = SourceDom::tokens((string) ($restingState['opened']['class'] ?? ''));
            $swapped = array_merge(array_diff($closed, $opened), array_diff($opened, $closed));
            $classes = array_values(array_diff($classes, $swapped));
            $this->recordOpenedContainerReset($navigation, $classes, $closed, $opened, $list);
            if ( array() === $classes ) {
                return;
            }
        }
        if ( array() === $resets && array() === $conditionalResets ) {
            return;
        }

        // Descendant, not child: core nests the container inside its responsive
        // wrapper, so a child combinator never reaches it.
        $compound = CssIdent::compoundClassSelector($classes);
        $selector = '.wp-block-navigation' . $compound . ' .wp-block-navigation__container';
        $source = SourceDom::elementSelector($navigation);
        $this->sourceTargetProjection->record($source, $selector, implode(';', $resets));
        // The open overlay puts its own padding on the list. Extra source
        // classes must not give the breakpoint reset priority over that rule.
        $selector = '.wp-block-navigation:where(' . $compound . ') .wp-block-navigation__container';
        foreach ( $conditionalResets as $queries => $declarations ) {
            $this->sourceTargetProjection->record($source, $selector, implode(';', $declarations), explode('{', $queries));
        }
    }

    /**
     * The same reset for what an adopted panel states only once it is open.
     * The runtime puts the opened class on the `nav` and on the list that
     * repeats its classes, so `nav.open{position:absolute;top:100%;padding:20px}`
     * would place and frame the links twice. The rule names the opened class:
     * the menu at rest, and at widths where it never opens, is not touched.
     *
     * @param list<string> $classes Classes the block carries in both states.
     * @param list<string> $closed
     * @param list<string> $opened
     */
    private function recordOpenedContainerReset(DOMElement $navigation, array $classes, array $closed, array $opened, ?DOMElement $list): void
    {
        $added = array_values(array_diff($opened, $closed));
        if ( array() === $added ) {
            return;
        }
        $atRest = $this->containerFamilies($navigation);
        $stated = $this->containerFamilies($navigation, $navigation, $added);
        $listStates = $list instanceof DOMElement && ! $list->isSameNode($navigation) ? $this->containerFamilies($list, $navigation, $added) : array();

        $resets = array();
        foreach ( self::PLACEMENT_FAMILY_RESETS + self::FRAME_FAMILY_RESETS as $family => $declarations ) {
            if ( isset($stated[$family]) && ! isset($listStates[$family]) && $stated[$family] !== ( $atRest[$family] ?? null ) ) {
                array_push($resets, ...$declarations);
            }
        }
        if ( array() === $resets ) {
            return;
        }
        $this->sourceTargetProjection?->record(
            SourceDom::elementSelector($navigation),
            '.wp-block-navigation' . CssIdent::compoundClassSelector(array_merge($classes, $added)) . ' .wp-block-navigation__container',
            implode(';', $resets)
        );
    }

    /**
     * What the element's cascade states in each family a container reset
     * covers, at the phone and desktop reference widths. Values that place,
     * frame or paint nothing are left out.
     *
     * @param list<string> $stateClasses Classes script has added to `$stateElement`.
     * @return array<string, list<string>>
     */
    private function containerFamilies(DOMElement $element, ?DOMElement $stateElement = null, array $stateClasses = array()): array
    {
        $families = array();
        foreach ( self::PLACEMENT_FAMILY_PROPERTIES + self::FRAME_FAMILY_PROPERTIES as $family => $properties ) {
            foreach ( array( StyleResolver::MOBILE_REFERENCE_WIDTH, StyleResolver::DESKTOP_REFERENCE_WIDTH ) as $width ) {
                foreach ( $this->styleResolver->authorViewport->atViewport($element, $properties, $width, stateClasses: $stateClasses, stateElement: $stateElement) as $property => $value ) {
                    $value = CssValueInspector::comparable(CssValueInspector::withoutImportant($value));
                    if ( ! in_array($value, array( '', 'auto', 'static', 'none', 'transparent', 'medium none', '0 none', 'inherit', 'initial', 'unset', 'revert', 'revert-layer' ), true)
                        && ( isset(self::PLACEMENT_FAMILY_PROPERTIES[$family]) || ! in_array($value, array( '0', '0px' ), true) ) ) {
                        $families[$family][] = $width . ':' . $property . ':' . $value;
                    }
                }
            }
        }

        return $families;
    }

    private const FRAME_FAMILY_PROPERTIES = array(
        'paint' => array( 'background', 'background-color', 'background-image', 'border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius', 'box-shadow' ),
        'padding' => array( 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'padding-block', 'padding-inline' ),
        'border' => array( 'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-block', 'border-inline', 'border-width', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width' ),
        'margin' => array( 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-block', 'margin-inline' ),
    );

    private const FRAME_FAMILY_RESETS = array(
        'paint' => array( 'background:none!important', 'border-radius:0!important', 'box-shadow:none!important' ),
        'padding' => array( 'padding:0!important' ),
        'border' => array( 'border:0!important' ),
        'margin' => array( 'margin:0!important' ),
    );

    /**
     * Placement properties by family, and what neutralises each family on the
     * container: position and offsets, the transform (with its prefixed
     * form), the individual `translate`, `rotate` and `scale`, and a motion
     * path.
     */
    private const PLACEMENT_FAMILY_PROPERTIES = array(
        'position' => array( 'position', 'top', 'right', 'bottom', 'left', 'inset', 'inset-inline', 'inset-block', 'inset-inline-start', 'inset-inline-end', 'inset-block-start', 'inset-block-end' ),
        'transform' => array( 'transform', '-webkit-transform' ),
        'translate' => array( 'translate' ),
        'rotate' => array( 'rotate' ),
        'scale' => array( 'scale' ),
        'offset' => array( 'offset', 'offset-path' ),
    );

    private const PLACEMENT_FAMILY_RESETS = array(
        'position' => array( 'position:static!important', 'inset:auto!important' ),
        'transform' => array( 'transform:none!important', '-webkit-transform:none!important' ),
        'translate' => array( 'translate:none!important' ),
        'rotate' => array( 'rotate:none!important' ),
        'scale' => array( 'scale:none!important' ),
        'offset' => array( 'offset-path:none!important' ),
    );

    /**
     * Which placement families the source states for this element at any
     * viewport, ignoring values that place nothing (`static`, `none`, `auto`
     * and the CSS-wide keywords).
     *
     * Read from the author analysis rather than the resting cascade: transforms
     * are runtime-animatable and therefore kept out of the static presentation
     * collection, and a menu placed only behind a width query is still placed.
     *
     * @return array<string, true>
     */
    private function placementFamilies(DOMElement $element): array
    {
        $familyOf = array();
        foreach ( self::PLACEMENT_FAMILY_PROPERTIES as $family => $properties ) {
            foreach ( $properties as $property ) {
                $familyOf[ $property ] = $family;
            }
        }
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array_keys($familyOf));
        $families = array();
        foreach ( $declared as $property => $values ) {
            foreach ( $values as $value ) {
                $value = strtolower(trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $value)));
                if ( '' !== $value
                    && ! in_array($value, array( 'auto', 'none', 'inherit', 'initial', 'unset', 'revert', 'revert-layer' ), true)
                    && ! ( 'position' === $property && 'static' === $value )
                ) {
                    $families[ $familyOf[ $property ] ] = true;
                }
            }
        }

        return $families;
    }

    /**
     * Does the source navigation itself state any of these properties?
     *
     * @param array<int, string> $properties
     */
    private function navigationDeclaresAny(DOMElement $navigation, array $properties): bool
    {
        $resolvedDeclarations = new \SplObjectStorage();
        foreach ( $properties as $property ) {
            $value = $this->navigationItemPresentationValue($navigation, $navigation, $property, $resolvedDeclarations);
            if ( '' !== $value && ! in_array(strtolower($value), array( 'none', 'transparent', '0', '0px', 'rgba(0, 0, 0, 0)', 'medium none', '0 none' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve an item's presentation from within the navigation only.
     *
     * The search is bounded by the navigation element: anything above it is
     * document chrome that the destination theme legitimately supplies, and
     * reading it would recover the destination's own default rather than the
     * source's menu styling.
     *
     * A node's resolved declarations do not depend on the property, so a
     * caller reading several properties across the same nodes passes one
     * `$resolvedDeclarations` store and each node's cascade resolves once.
     *
     * @param \SplObjectStorage<DOMElement, array<string, string>> $resolvedDeclarations
     */
    private function navigationItemPresentationValue(DOMElement $anchor, DOMElement $navigation, string $property, \SplObjectStorage $resolvedDeclarations): string
    {
        $node  = $anchor;
        $depth = 0;
        while ( $node instanceof DOMElement && $depth < 12 ) {
            ++$depth;
            if ( ! $resolvedDeclarations->offsetExists($node) ) {
                $resolvedDeclarations[$node] = SourceDeclarations::parse($this->styleResolver->customProperties->resolve(
                    $this->styleResolver->specificityResolvedPresentationStyle($node),
                    $node
                ));
            }
            $declarations = $resolvedDeclarations[$node];
            $value        = trim((string) ($declarations[$property] ?? ''));
            if ( '' === $value ) {
                $value = $this->styleResolver->conditionalStyle()->conditionalDeclaration($node, $property);
            }
            if ( '' === $value ) {
                $value = $this->styleResolver->unsupportedSelectorDeclaration($node, $property);
            }
            if ( '' !== $value
                && ! in_array(strtolower($value), array( 'inherit', 'unset', 'initial', 'revert', 'revert-layer' ), true)
                && ! preg_match('~[{}<>;]|/\*|(?:expression|url)\s*\(|javascript\s*:~i', $value)
            ) {
                return $value;
            }
            if ( $node->isSameNode($navigation) ) {
                break;
            }
            $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null;
        }

        return '';
    }
}
