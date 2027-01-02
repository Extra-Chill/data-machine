<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use DOMElement;

/**
 * The source tab triggers' look, restated for core/tab-list.
 *
 * core/tab-list saves bare `<button role="tab">` elements, so the source
 * trigger classes are dropped and every author rule addressing them is left
 * with nothing to match. The look is carried as CSS keyed on a class the tab
 * list carries: the unselected trigger's paint on every button and only the
 * selected trigger's differences on the selected one. The unselected text
 * colour is the block's own: core/tab-list saves its text colour on every
 * button, so its colour control edits the tabs.
 */
final class TabTriggerPresentation
{
    /**
     * Properties that size a trigger as a row item and keep its label on one
     * line. The presentation cascade leaves them out as structural, but a tab
     * button that loses them shrinks and wraps inside a scrolling row.
     */
    private const TRIGGER_ITEM_SIZING_PROPERTIES = array(
        'white-space',
        'white-space-collapse',
        'text-wrap',
        'text-wrap-mode',
        'flex',
        'flex-grow',
        'flex-shrink',
        'flex-basis',
        'min-width',
    );

    /** Core inherits these from the tab list with `!important`; no rule on a button can state them. */
    private const LIST_OWNED_PROPERTIES = array('flex', 'flex-grow', 'flex-basis');

    /** Properties a source hides a panel with, and the value that shows it. */
    private const HIDING_PROPERTIES = array(
        'display' => 'block',
        'visibility' => 'visible',
        'opacity' => '1',
    );

    private static ?DOMElement $bareTabButton = null;

    public function __construct(
        private readonly ElementPresentationResolver $presentation,
        private readonly HtmlTransformerSession $session,
        private readonly AuthorViewportDeclarations $authorViewport
    ) {
    }

    /**
     * Registers the trigger look plus `$listRule` (declarations for the tab
     * list itself, and `$conditionalWrap` its per-query `flex-wrap`) and
     * returns `$attributes`, the tab list's, with the class and the text
     * colour that carry the look.
     *
     * `$restingIndex` names the trigger of the member visible at rest, for a
     * source that marks selection only with classes; null when the triggers
     * do not map one to one onto the members.
     *
     * @param list<DOMElement> $triggers
     * @param array<string, string> $listRule
     * @param array<string, string> $conditionalWrap
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public function withLook(array $attributes, array $triggers, ?int $restingIndex, array $listRule = array(), array $conditionalWrap = array()): array
    {
        if (array() === $triggers) {
            return $attributes;
        }
        if (null !== $restingIndex) {
            $entrances = array_map($this->entranceAttributes(...), $triggers);
            if (array() !== array_filter($entrances)) {
                $attributes['metadata'][RenderMetadataVocabulary::TAB_ATTRIBUTES] = $entrances;
            }
        }
        // The source marks the selected trigger with state attributes its own CSS
        // keys on (aria-selected, data-state).
        $active = null;
        foreach ($triggers as $trigger) {
            if ('true' === strtolower(trim(SourceDom::attr($trigger, 'aria-selected')))
                || 'active' === strtolower(trim(SourceDom::attr($trigger, 'data-state')))) {
                $active ??= $trigger;
            }
        }
        // A source that marks selection only with classes (a JS toggle of
        // `.on`) leaves no state attribute. The captured set still knows which
        // member was visible at rest, so that member's trigger is the selected one.
        if (null === $active && null !== $restingIndex) {
            $active = $triggers[$restingIndex] ?? null;
        }
        $base = $triggers[0];
        foreach ($triggers as $trigger) {
            if (null === $active || ! $trigger->isSameNode($active)) {
                $base = $trigger;
                break;
            }
        }
        $look = $this->triggerLook($base);
        $selected = array();
        $looks = array();
        if ($active instanceof DOMElement && ! $active->isSameNode($base)) {
            $selected = $this->triggerLook($active);
            $unselected = $this->unselectedLook($active, $base, $triggers);
            $selected = self::differences($selected, $unselected);
        }
        // Buttons follow the triggers' order only when they map one to one.
        if (null !== $restingIndex) {
            foreach ($triggers as $index => $trigger) {
                $looks[$index + 1] = null !== $active && $trigger->isSameNode($active) && isset($unselected) ? $unselected : $this->triggerLook($trigger);
            }
            // A property some trigger does not have is not shared.
            foreach ($looks as $own) {
                $look = array_intersect_key($look, $own);
            }
        }
        $own = array_filter(array_map(static fn (array $trigger): array => self::differences($trigger, $look), $looks));

        $declarations = array_filter(array_map(static fn (array $values): string => $values[''] ?? '', $look), 'strlen');
        $declarations = $this->withoutElementRuleRestatements($base, $declarations);
        $declarations = self::withoutUndrawnBorderPaint($declarations, $look, $selected, ...array_values($own));
        $width = $this->cellWidth($base);
        // Tabs without a look of their own need no class for a default width.
        if ('' !== $width && ('auto' !== $width || array() !== $declarations)) {
            $declarations['width'] = $width;
        }
        // core/tab-list sets `flex-grow` and `flex-basis` on its buttons to
        // `inherit !important`, so a source trigger that stretches (flex: 1) can
        // only do so through the tab list element itself.
        [$declarations, $listFlex] = $this->splitInheritedFlex($declarations);
        $listRule = array_merge($listRule, $listFlex);
        if (isset($declarations['color']) && ! CssValueInspector::isImportant($declarations['color'])) {
            $attributes['style'] = array_replace_recursive(ArrayField::array($attributes, 'style'), array('color' => array('text' => $declarations['color'])));
            unset($declarations['color']);
            // The colour is inline on every button, so any other one has to beat it.
            unset($look['color']['']);
            $look = self::withImportantColor($look);
            $selected = self::withImportantColor($selected);
            $own = array_map(self::withImportantColor(...), $own);
        }
        // Core marks the selected tab with a `::before` underline the source's
        // selected trigger never drew; a carried trigger look replaces it.
        $hideUnderline = $active instanceof DOMElement && ! $this->drawsUnderline($active);
        $list = '.wp-block-tab-list.{class}';
        $css = array();
        if (array() !== $listRule) {
            $css[] = $list . '{' . self::body($listRule) . '}';
        }
        foreach ($conditionalWrap as $condition => $value) {
            $css[] = self::underCondition($condition, $list . '{flex-wrap:' . $value . '}');
        }
        $shared = array();
        foreach ($declarations as $property => $value) {
            $shared[$property][''] = $value;
        }
        foreach ($look as $property => $values) {
            unset($values['']);
            $shared[$property] = ($shared[$property] ?? array()) + $values;
        }
        array_push($css, ...self::rules($list . ' button', $shared));
        $positions = array();
        foreach ($own as $position => $trigger) {
            $positions[implode("\n", self::rules('{button}', $trigger))][] = ':nth-child(' . $position . ')';
        }
        foreach ($positions as $rules => $selectors) {
            // `:where()` keeps a position's rule no stronger than the shared one, so order decides.
            $css[] = str_replace('{button}', $list . ' button:where(' . implode(',', $selectors) . ')', $rules);
        }
        array_push($css, ...self::rules($list . ' button[aria-selected="true"]', $selected));
        if (array() === $css) {
            return $attributes;
        }
        // The editor wraps a label in one editable box, so an icon and its text
        // are laid out by that box there instead of by the button.
        if (1 === preg_match('/flex|grid/', implode(' ', $shared['display'] ?? array()))
            && array() !== array_filter($triggers, static fn (DOMElement $trigger): bool => null !== $trigger->firstElementChild)) {
            $css[] = $list . ' button>[contenteditable]{display:inherit;flex-direction:inherit;align-items:inherit;justify-content:inherit;gap:inherit}';
        }
        if ($hideUnderline) {
            $css[] = $list . ' button[aria-selected="true"]::before{display:none}';
        }
        $className = 'blocks-engine-tab-list-' . substr(md5(implode("\n", $css)), 0, 10);
        $css = str_replace('{class}', $className, $css);
        $this->session->layoutGeometryState()->registerRule($className, implode("\n", $css));
        $attributes['className'] = trim((string) ($attributes['className'] ?? '') . ' ' . $className);

        return $attributes;
    }

    /**
     * The trigger's look: its resting declarations, and what the author states
     * for it under a media, support or container condition.
     *
     * @return array<string, array<string, string>>
     */
    private function triggerLook(DOMElement $trigger): array
    {
        $look = array();
        foreach (self::safeDeclarations($this->triggerDeclarations($trigger)) as $property => $value) {
            $look[$property][''] = $value;
        }
        $names = array();
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($trigger, 'static-conditional') as $rule) {
            if (array() !== ($rule['conditions'] ?? array())) {
                $names += $rule['declarations'] ?? array();
            }
        }
        $names = array_map('strval', array_keys(array_diff_key($names, array_flip(self::LIST_OWNED_PROPERTIES))));
        $carried = array_merge(array_keys($look), $names);
        $inline = SourceDeclarations::inline($trigger);
        foreach ($names as $property) {
            foreach ($this->presentation->conditionalStyle()->restatableConditionalValues($trigger, $property, $carried) as $condition => $value) {
                if (self::isRestatableCondition($condition)
                    && ( ! isset($inline[$property]) || CssValueInspector::isImportant($value) )
                    && array() !== self::safeDeclarations(array($property => $value))) {
                    $look[$property][$condition] = trim($value);
                }
            }
        }

        return $look;
    }

    /**
     * The selected trigger's look were it not selected, at its own position.
     *
     * The state may sit on the trigger or on a box around it (`li.on a`), so
     * the outermost box holding only this trigger is swapped for a copy whose
     * state is the unselected trigger's while the cascade is read.
     *
     * @param list<DOMElement> $triggers
     * @return array<string, array<string, string>>
     */
    private function unselectedLook(DOMElement $active, DOMElement $base, array $triggers): array
    {
        $chains = array();
        foreach ($triggers as $trigger) {
            if (! $trigger->isSameNode($active)) {
                $chains[] = self::ancestry($trigger);
            }
        }
        $baseChain = self::ancestry($base);
        $chain = array();
        foreach (self::ancestry($active) as $node) {
            if (array() !== $chain && array() !== array_filter($baseChain, static fn (DOMElement $other): bool => $other->isSameNode($node))) {
                break;
            }
            $chain[] = $node;
        }
        $item = $chain[count($chain) - 1];
        $copy = $item->cloneNode(true);
        $parent = $item->parentNode;
        if (! $copy instanceof DOMElement || null === $parent) {
            return $this->triggerLook($active);
        }
        $node = $copy;
        for ($level = count($chain) - 1; $level >= 0; --$level) {
            if ($level < count($chain) - 1) {
                $offset = 0;
                for ($sibling = $chain[$level]->previousSibling; null !== $sibling; $sibling = $sibling->previousSibling) {
                    ++$offset;
                }
                $node = $node->childNodes->item($offset);
            }
            $others = array();
            foreach ($chains as $other) {
                $others = array_merge($others, isset($other[$level]) ? SourceDom::classNames($other[$level]) : array());
            }
            $node->setAttribute('class', implode(' ', array_intersect(SourceDom::classNames($node), $others)));
            foreach (array('aria-selected', 'data-state', 'style') as $name) {
                if (isset($baseChain[$level]) && $baseChain[$level]->hasAttribute($name)) {
                    $node->setAttribute($name, $baseChain[$level]->getAttribute($name));
                } else {
                    $node->removeAttribute($name);
                }
            }
        }
        $parent->replaceChild($copy, $item);
        try {
            return $this->triggerLook($node);
        } finally {
            $parent->replaceChild($item, $copy);
        }
    }

    /** @return list<DOMElement> The element and its ancestors, nearest first. */
    private static function ancestry(DOMElement $element): array
    {
        $chain = array();
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            $chain[] = $node;
        }

        return $chain;
    }

    /**
     * What `$look` has to restate over `$over`: each property whose values
     * differ under any condition, whole, with its shorthand or longhands
     * (`border` leaves `border-radius` alone).
     *
     * @param array<string, array<string, string>> $look
     * @param array<string, array<string, string>> $over
     * @return array<string, array<string, string>>
     */
    private static function differences(array $look, array $over): array
    {
        $changed = array_keys(array_filter(
            $look,
            static fn (array $values, string $property): bool => $values !== ($over[$property] ?? null),
            ARRAY_FILTER_USE_BOTH
        ));

        return array_filter($look, static function (string $property) use ($changed): bool {
            foreach ($changed as $other) {
                $related = str_starts_with($property, $other . '-') || str_starts_with($other, $property . '-');
                if ($property === $other || ($related && ! str_ends_with($property . $other, 'radius') && ! str_starts_with($property, 'border-radius'))) {
                    return true;
                }
            }

            return false;
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param array<string, array<string, string>> $look
     * @return array<string, array<string, string>>
     */
    private static function withImportantColor(array $look): array
    {
        foreach ($look['color'] ?? array() as $condition => $value) {
            $look['color'][$condition] = CssValueInspector::isImportant($value) ? $value : $value . ' !important';
        }

        return $look;
    }

    /**
     * The rules that state a look: the resting one, then one per condition. A
     * property's conditions keep their cascade order, so a condition is
     * stated again where another property orders it differently.
     *
     * @param array<string, array<string, string>> $look
     * @return list<string>
     */
    private static function rules(string $selector, array $look): array
    {
        $groups = array(array('condition' => '', 'declarations' => array()));
        foreach ($look as $property => $values) {
            $from = 0;
            foreach ($values as $condition => $value) {
                while (isset($groups[$from]) && $groups[$from]['condition'] !== $condition) {
                    ++$from;
                }
                $groups[$from]['condition'] = $condition;
                $groups[$from]['declarations'][$property] = $value;
            }
        }
        $rules = array();
        foreach ($groups as $group) {
            if (array() !== $group['declarations']) {
                $rules[] = self::underCondition($group['condition'], $selector . '{' . self::body(self::withBoxShorthands($group['declarations'])) . '}');
            }
        }

        return $rules;
    }

    private static function underCondition(string $condition, string $rule): string
    {
        return '' === $condition ? $rule : $condition . '{' . $rule . str_repeat('}', substr_count($condition, '{') + 1);
    }

    private static function isRestatableCondition(string $condition): bool
    {
        return 1 === preg_match('/^@(?:media|supports|container)\b[^;<>}]*$/i', $condition);
    }

    /** @param array<string, string> $declarations */
    private static function body(array $declarations): string
    {
        return implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($declarations), $declarations));
    }

    /**
     * The look of a tablist's own triggers, {@see withLook()}, with the row's
     * wrapping and stretching. Core's tab list is a wrapping flex row, so a
     * source row that is flex at some width must bring its own `flex-wrap`. A
     * row that is a block at another width wraps its triggers as text there,
     * as core's does.
     *
     * @param array<string, mixed> $attributes
     * @param list<DOMElement> $triggers
     * @return array<string, mixed>
     */
    public function withTabListLook(array $attributes, array $triggers, int $activeIndex, DOMElement $row): array
    {
        $shown = $this->shownListClass($row);
        if ('' !== $shown) {
            $attributes['className'] = SourceDom::mergeClassNames((string) ($attributes['className'] ?? ''), $shown);
        }
        $declarations = $this->presentation->presentationDeclarations($row);
        $display = $this->presentation->conditionalStyle()->declaredPresentation($row, 'display');
        $values = array_map(CssValueInspector::comparable(...), array_merge(
            array('' !== $display->base() ? $display->base() : (string) ($declarations['display'] ?? '')),
            array_values($display->conditional())
        ));
        if (array() !== array_filter($values, static fn (string $value): bool => 1 !== preg_match('/flex|grid|^none$/', $value))) {
            return $this->withLook($attributes, $triggers, $activeIndex);
        }
        $listRule = array();
        $conditionalWrap = array();
        if (array() !== array_filter($values, static fn (string $value): bool => str_contains($value, 'flex'))) {
            [$listRule['flex-wrap'], $conditionalWrap] = $this->rowFlexWrap($row, $declarations);
        }
        // Core's flex layout centres the buttons; a row that aligns nothing stretches them.
        if (! isset($attributes['layout']['verticalAlignment']) && ! $this->alignsItems($row, $declarations)) {
            $listRule['align-items'] = 'normal';
        }

        return $this->withLook($attributes, $triggers, $activeIndex, $listRule, $conditionalWrap);
    }

    /** @param array<string, string> $rowDeclarations */
    private function alignsItems(DOMElement $row, array $rowDeclarations): bool
    {
        foreach (array('align-items', 'place-items') as $property) {
            if (isset($rowDeclarations[$property]) || ! $this->presentation->conditionalStyle()->declaredPresentation($row, $property)->isEmpty()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The source row's `flex-wrap`: its resting value plus every viewport
     * query that changes it. An inline declaration wins over all of them.
     *
     * @param array<string, string> $rowDeclarations
     * @return array{0: string, 1: array<string, string>}
     */
    public function rowFlexWrap(DOMElement $row, array $rowDeclarations): array
    {
        if (array() !== CssRuleAnalyzer::declarations(SourceDom::attr($row, 'style'), array('flex-wrap', 'flex-flow'))) {
            return array($this->wrapToken((string) ($rowDeclarations['flex-wrap'] ?? ''), (string) ($rowDeclarations['flex-flow'] ?? '')), array());
        }
        $wrap = $this->presentation->conditionalStyle()->declaredPresentation($row, 'flex-wrap');
        $flow = $this->presentation->conditionalStyle()->declaredPresentation($row, 'flex-flow');
        if ($wrap->isEmpty() && $flow->isEmpty()) {
            $base = $this->wrapToken((string) ($rowDeclarations['flex-wrap'] ?? ''), (string) ($rowDeclarations['flex-flow'] ?? ''));
        } else {
            $base = $this->wrapToken($wrap->base(), $flow->base());
        }
        $conditional = array();
        foreach ($flow->conditional() as $condition => $value) {
            $conditional[$condition] = $this->wrapToken('', $value);
        }
        foreach ($wrap->conditional() as $condition => $value) {
            $conditional[$condition] = $this->wrapToken($value, '');
        }
        $conditional = array_filter(
            $conditional,
            static fn (string $value, string $condition): bool => self::isRestatableCondition($condition),
            ARRAY_FILTER_USE_BOTH
        );

        return array($base, $conditional);
    }

    /** Resolve `flex-wrap` (or the `flex-flow` shorthand) to its keyword; unset is `nowrap`. */
    private function wrapToken(string $wrap, string $flow): string
    {
        foreach (array($wrap, $flow) as $value) {
            foreach (preg_split('/\s+/', CssValueInspector::comparable($value)) ?: array() as $token) {
                if (in_array($token, array('nowrap', 'wrap', 'wrap-reverse'), true)) {
                    return $token;
                }
            }
        }

        return 'nowrap';
    }

    /**
     * Class for a tab list whose own rules hide it at every width.
     *
     * A source hides its tabs until a script runs, so that every panel can be
     * read without one. core/tabs always hides the unselected panels, so its
     * tabs are always needed. A tab list some query hides or shows keeps that.
     */
    private function shownListClass(DOMElement $row): string
    {
        $widths = array(StyleResolver::MOBILE_REFERENCE_WIDTH, StyleResolver::DESKTOP_REFERENCE_WIDTH);
        foreach ($this->authorViewport->widthBreakpoints() as $breakpoint) {
            array_push($widths, $breakpoint, $breakpoint + 1);
        }
        // The block does not carry the `hidden` attribute, so its rules end with it.
        $attributeRule = static fn (string $selector): bool => str_contains($selector, '[hidden');
        $hidden = array('display' => 'flex', 'visibility' => 'visible');
        foreach (array_unique($widths) as $width) {
            $values = $this->authorViewport->atViewport($row, array('display', 'visibility'), (float) $width, excludeSelector: $attributeRule);
            if ('none' !== CssValueInspector::declared($values, 'display')) {
                unset($hidden['display']);
            }
            if (! in_array(CssValueInspector::declared($values, 'visibility'), array('hidden', 'collapse'), true)) {
                unset($hidden['visibility']);
            }
        }
        if (array() === $hidden) {
            return '';
        }
        $className = 'blocks-engine-tab-list-shown-' . implode('-', array_keys($hidden));
        $body = implode(';', array_map(static fn (string $property): string => $property . ':' . $hidden[$property] . '!important', array_keys($hidden)));
        $this->session->layoutGeometryState()->registerRule($className, ':root .wp-block-tab-list.' . $className . '{' . $body . '}');

        return $className;
    }

    /**
     * Class for a panel whose own rules hide it at rest.
     *
     * core/tab-panel hides the unselected panels with the `hidden` attribute.
     * A source that hides them by class (`.pane{display:none}`) would keep a
     * panel hidden after it is selected, so while the attribute is absent the
     * panel takes the values the source gives its shown panel, at every
     * viewport query that changes them.
     */
    public function shownPanelClass(DOMElement $panel, DOMElement $shown): string
    {
        $style = $this->presentation->conditionalStyle();
        $base = array();
        $conditional = array();
        foreach (self::HIDING_PROPERTIES as $property => $initial) {
            $rest = $style->declaredPresentation($panel, $property);
            $hides = static fn (string $value): bool => match ($property) {
                'display' => 'none' === CssValueInspector::comparable($value),
                'visibility' => in_array(CssValueInspector::comparable($value), array('hidden', 'collapse'), true),
                default => is_numeric(CssValueInspector::comparable($value)) && 0.0 === (float) CssValueInspector::comparable($value),
            };
            if (array() === array_filter(array_merge(array($rest->base()), array_values($rest->conditional())), $hides)) {
                continue;
            }
            $declared = $style->declaredPresentation($shown, $property);
            $base[$property] = '' !== $declared->base() ? $declared->base() : $initial;
            foreach ($declared->conditional() as $condition => $value) {
                $conditional[$condition][$property] = $value;
            }
        }
        $base = self::safeDeclarations($base);
        if (array() === $base) {
            return '';
        }
        $className = 'blocks-engine-tab-panel-' . substr(md5(self::body($base) . '|' . serialize($conditional)), 0, 10);
        $selector = '.wp-block-tab-panel.' . $className . ':not([hidden])';
        $css = array($selector . '{' . self::body($base) . '}');
        foreach ($conditional as $condition => $rules) {
            $rules = self::safeDeclarations($rules);
            if (array() !== $rules) {
                $css[] = self::underCondition($condition, $selector . '{' . self::body($rules) . '}');
            }
        }
        $this->session->layoutGeometryState()->registerRule($className, implode("\n", $css));

        return $className;
    }

    /**
     * Declarations safe to restate inside a generated rule.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    public static function safeDeclarations(array $declarations): array
    {
        $safe = array();
        foreach ($declarations as $property => $value) {
            $property = strtolower(trim((string) $property));
            $value = trim((string) $value);
            if (1 !== preg_match('/^[a-z-]+$/', $property) || '' === $value || 1 === preg_match('/[{};<>\\\\]|url\(|expression\(|@import/i', $value)) {
                continue;
            }
            $safe[$property] = $value;
        }

        return $safe;
    }

    /**
     * The trigger's paint plus its source item sizing and text wrapping. The
     * presentation value wins where both carry a property.
     *
     * @return array<string, string>
     */
    private function triggerDeclarations(DOMElement $trigger): array
    {
        $declarations = $this->presentation->presentationDeclarations($trigger);
        $sizing = array_intersect_key(
            $this->presentation->authorStructuralDeclarations($trigger),
            array_flip(self::TRIGGER_ITEM_SIZING_PROPERTIES)
        );
        foreach ($sizing as $property => $value) {
            $declarations[$property] ??= (string) $value;
        }

        return $declarations;
    }

    /**
     * Declarations the bare core buttons already get from the author's own
     * element rules (`button{…}`, `[type=button]{…}`), which still match them
     * and beat core's zero-specificity button reset. A property is dropped
     * only when every matching rule that sets it agrees on the value.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private function withoutElementRuleRestatements(DOMElement $trigger, array $declarations): array
    {
        $inline = SourceDeclarations::inline($trigger);
        $seen = array();
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($trigger, 'static') as $rule) {
            $bare = self::matchesBareTabButton((string) ($rule['selector'] ?? ''));
            foreach ((array) ($rule['declarations'] ?? array()) as $property => $value) {
                $property = strtolower((string) $property);
                $seen[$property]['values'][CssValueInspector::comparable(trim((string) $value))] = true;
                $seen[$property]['bare'] = ($seen[$property]['bare'] ?? false) || $bare;
            }
        }
        foreach ($declarations as $property => $value) {
            $rules = $seen[$property] ?? null;
            if (null !== $rules && $rules['bare'] && ! isset($inline[$property])
                && array(CssValueInspector::comparable($value)) === array_map('strval', array_keys($rules['values']))) {
                unset($declarations[$property]);
            }
        }

        return $declarations;
    }

    /**
     * Does one arm of `$selector` match core's saved `<button type="button"
     * role="tab">` on its own, whatever its ancestors, and outrank core's
     * zero-specificity button reset?
     */
    private static function matchesBareTabButton(string $selector): bool
    {
        if (null === self::$bareTabButton) {
            $document = new \DOMDocument();
            self::$bareTabButton = $document->createElement('button');
            self::$bareTabButton->setAttribute('type', 'button');
            self::$bareTabButton->setAttribute('role', 'tab');
            $document->appendChild(self::$bareTabButton);
        }
        foreach (CssValueSplitter::splitTopLevel($selector, array(',')) as $arm) {
            $parsed = CssSelectorMatcher::parse(trim($arm));
            if (CssSelectorMatcher::dependsOnlyOnSubject($parsed)
                && CssSelectorMatcher::specificity($parsed) > 0
                && CssSelectorMatcher::matches(self::$bareTabButton, $parsed)['matches']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Border style and color paint nothing while every carried border width
     * is zero, in every look a button takes.
     *
     * @param array<string, string> $declarations
     * @param array<string, array<string, string>> ...$looks
     * @return array<string, string>
     */
    private static function withoutUndrawnBorderPaint(array $declarations, array ...$looks): array
    {
        $side = '(?:-(?:top|right|bottom|left|block|inline)(?:-(?:start|end))?)?';
        $widths = array();
        foreach ($looks as $look) {
            foreach ($look as $property => $values) {
                if (1 === preg_match('/^border' . $side . '$/', $property)) {
                    return $declarations;
                }
                if (1 === preg_match('/^border' . $side . '-width$/', $property)) {
                    array_push($widths, ...array_values($values));
                }
            }
        }
        if (! isset($declarations['border-width'])) {
            return $declarations;
        }
        foreach ($widths as $width) {
            foreach (CssValueSplitter::splitTopLevelWhitespace(trim($width)) as $token) {
                if (1 !== preg_match('/^0(?:\.0+)?(?:[a-z]+)?$/i', $token)) {
                    return $declarations;
                }
            }
        }

        return array_filter(
            $declarations,
            static fn (string $property): bool => 1 !== preg_match('/^border' . $side . '-(?:style|color)$/', $property),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Four single-token padding or margin sides restated as their shorthand.
     *
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    private static function withBoxShorthands(array $declarations): array
    {
        foreach (array('padding', 'margin') as $box) {
            $sides = array();
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                $value = $declarations[$box . '-' . $side] ?? '';
                if ('' === $value || 1 !== count(CssValueSplitter::splitTopLevelWhitespace($value))) {
                    continue 2;
                }
                $sides[] = $value;
            }
            if (isset($declarations[$box])) {
                continue;
            }
            [$top, $right, $bottom, $left] = $sides;
            $shorthand = $right !== $left ? "{$top} {$right} {$bottom} {$left}"
                : ($top !== $bottom ? "{$top} {$right} {$bottom}" : ($top !== $right ? "{$top} {$right}" : $top));
            $compacted = array();
            foreach ($declarations as $property => $value) {
                if (in_array($property, array($box . '-top', $box . '-right', $box . '-bottom', $box . '-left'), true)) {
                    $compacted[$box] ??= $shorthand;
                    continue;
                }
                $compacted[$property] = $value;
            }
            $declarations = $compacted;
        }

        return $declarations;
    }

    /**
     * The width a trigger has in the source. core sizes its tab buttons
     * `max-content`; a button the author did not size is `auto`, which fills
     * the cell of a grid, also of one that only a phone shows.
     */
    private function cellWidth(DOMElement $trigger): string
    {
        $authored = trim((string) ($this->presentation->authorStructuralDeclarations($trigger)['width'] ?? ''));

        return '' === $authored ? 'auto' : CssValueInspector::carriableDeclarationValue($authored);
    }

    /**
     * The trigger's captured viewport entrance, for the bare button core saves
     * in its place. The poses the capture replays (class tokens, attributes)
     * select author rules that no longer match there, so they are restated as
     * the declarations they change. The button rests in the tab list's own
     * look, so the after pose only names the transition that leads to it.
     *
     * @return array<string, string>
     */
    private function entranceAttributes(DOMElement $trigger): array
    {
        $entrance = json_decode(SourceDom::attr($trigger, CaptureEvidence::VIEWPORT_ENTRANCE), true);
        // A keyframe entrance is bound to the animation its own rules declare.
        if (! is_array($entrance) || ! is_array($entrance['attributes'] ?? null) || isset($entrance['cssAnimations'])) {
            return array();
        }
        $before = $this->poseDeclarations($trigger, $entrance['attributes'], 'before');
        $after = $this->poseDeclarations($trigger, $entrance['attributes'], 'after');
        $pending = array_diff_assoc($before, $after);
        if (array() === $pending) {
            return array();
        }
        $transition = array_filter($after, static fn (string $property): bool => str_starts_with($property, 'transition'), ARRAY_FILTER_USE_KEY);
        $style = static fn (array $declarations): string => implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($declarations), $declarations));
        $entrance['attributes'] = array('style' => array('before' => $style($pending), 'after' => $style($transition)));

        return array(CaptureEvidence::VIEWPORT_ENTRANCE => json_encode($entrance, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Everything the author declares on the trigger in one pose of its entrance.
     *
     * @param array<string, mixed> $poses
     * @return array<string, string>
     */
    private function poseDeclarations(DOMElement $trigger, array $poses, string $pose): array
    {
        $posed = $trigger->cloneNode(true);
        $parent = $trigger->parentNode;
        if (! $posed instanceof DOMElement || ! $parent instanceof \DOMNode) {
            return array();
        }
        foreach ($poses as $name => $values) {
            $value = is_array($values) ? $values[$pose] ?? null : null;
            if (is_string($value)) {
                $posed->setAttribute((string) $name, $value);
            } else {
                $posed->removeAttribute((string) $name);
            }
        }
        // Matching reads ancestors and siblings, so the pose stands in the source tree.
        $parent->replaceChild($posed, $trigger);
        try {
            $properties = array_keys($this->presentation->conditionalStyle()->authorDeclaredValuesAtAnyViewport($posed, null));

            return self::safeDeclarations($this->authorViewport->reference($posed, $properties));
        } finally {
            $parent->replaceChild($trigger, $posed);
        }
    }

    /** Does the source's selected trigger draw its own underline marker? */
    private function drawsUnderline(DOMElement $trigger): bool
    {
        $declarations = $this->presentation->presentationDeclarations($trigger);
        foreach (array('text-decoration', 'text-decoration-line') as $property) {
            if (str_contains(strtolower((string) ($declarations[$property] ?? '')), 'underline')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split the flex sizing core/tab-list takes from its own element
     * (`flex-grow`, `flex-basis`) from the declarations that stay on a button.
     *
     * @param array<string, string> $declarations
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function splitInheritedFlex(array $declarations): array
    {
        $list = array();
        if (isset($declarations['flex'])) {
            $tokens = preg_split('/\s+/', strtolower(trim($declarations['flex']))) ?: array();
            $grow = null;
            $shrink = null;
            $basis = null;
            if (array('none') === $tokens) {
                $grow = '0';
                $shrink = '0';
                $basis = 'auto';
            } elseif (array('auto') === $tokens) {
                $grow = '1';
                $shrink = '1';
                $basis = 'auto';
            } elseif (isset($tokens[0]) && 1 === preg_match('/^[0-9.]+$/', $tokens[0])) {
                $grow = $tokens[0];
                $rest = array_slice($tokens, 1);
                if (isset($rest[0]) && 1 === preg_match('/^[0-9.]+$/', $rest[0])) {
                    $shrink = array_shift($rest);
                }
                $basis = array() === $rest ? '0%' : implode(' ', $rest);
            }
            if (null !== $grow) {
                $list['flex-grow'] = $grow;
                $list['flex-basis'] = $basis;
                if (null !== $shrink) {
                    $declarations['flex-shrink'] = $shrink;
                }
            }
            unset($declarations['flex']);
        }
        foreach (array('flex-grow', 'flex-basis') as $property) {
            if (isset($declarations[$property])) {
                $list[$property] = $declarations[$property];
                unset($declarations[$property]);
            }
        }

        return array($declarations, $list);
    }
}
