<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\DeclarationCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RepeatedBlockStyles;
use DOMElement;

/**
 * Whether a page's stylesheet leaves every computed value of a landmark as it
 * is without that stylesheet: `margin:0` on a `<header>` no other rule gives
 * a margin, or a value the site's own rule already sets.
 *
 * Anything that cannot be decided counts as a change, so an undecided
 * stylesheet keeps its route's landmark apart.
 *
 * @internal
 */
final class LandmarkStyleEffect
{
    private const MAX_CSS_BYTES = 4000000;
    private const MAX_RULES = 50000;
    private const MAX_SELECTORS = 100000;

    /** Box sides, which are independent of each other once shorthands are expanded. */
    private const SIDES = array('margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left');

    /** Initial values no user-agent rule changes on a landmark or generic container. */
    private const INITIAL_VALUES = array('position' => 'static', 'float' => 'none', 'opacity' => '1', 'transform' => 'none');

    /** Properties that set others whose names share no word with theirs. */
    private const RESETS_OTHER_NAMES = array('all', 'font', 'columns', 'white-space', 'text-wrap', 'inline-size', 'block-size', 'min-inline-size', 'min-block-size', 'max-inline-size', 'max-block-size');

    /** Matches every element: stands for a state or pseudo-element the matcher cannot evaluate. */
    private const ANY_STATE = ':not(blocks-engine-none)';

    /**
     * @param list<array<string,mixed>> $stylesheets The page's stylesheets in document order, each with
     *     `judged` (the stylesheet in question) and `common` (every route of the group loads it).
     */
    public static function isNoOp(DOMElement $landmark, array $stylesheets): bool
    {
        if (array() === array_filter(array_column($stylesheets, 'judged'))) return false;
        foreach ($stylesheets as $index => $sheet) {
            // The analyzer passes over these blocks and nested rules without reporting them.
            $css = (string) ($sheet['cascade_content'] ?? $sheet['content']);
            if (1 === preg_match($sheet['judged'] ? '/@(?:scope|starting-style|property|import|(?:-[a-z]+-)?keyframes)\b/i' : '/@scope\b/i', $css)) return false;
            $nested = false;
            (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body) use (&$nested): void {
                $nested = $nested || str_contains($body, '{');
            });
            if ($nested) return false;
            $stylesheets[$index]['source_path'] = (string) $index;
        }
        $analysis = (new CssRuleAnalyzer())->analyze($stylesheets, '', array('*'), self::MAX_CSS_BYTES, self::MAX_RULES, self::MAX_SELECTORS, 16);
        if ($analysis['truncated'] || array() !== $analysis['diagnostics']) return false;
        $rules = array();
        foreach ($analysis['rules'] as $rule) {
            $sheet = $stylesheets[(int) $rule['path']];
            $rule['judged'] = $sheet['judged'];
            $rule['common'] = $sheet['common'];
            $rule['pseudo_element'] = 1 === preg_match('/::|:(?:before|after|first-line|first-letter)\b/i', $rule['selector']);
            if ($rule['pseudo_element'] && !$rule['judged']) continue;
            // A rule that applies only in some state, viewport or device, or
            // through a cascade layer, takes no part in one fixed cascade.
            $rule['conditional'] = null !== $rule['condition'] || null !== $rule['layer'] || array() !== ($rule['capture_devices'] ?? array())
                || !empty($sheet['capture_only']) || !StylesheetActivation::active($sheet);
            if (!$rule['parsed_selector']['supported'] || null !== $rule['parsed_selector']['pseudo_state_suffix_span']) {
                $rule['conditional'] = true;
                // Under a negation the stand-in would narrow the selector; it stays undecided there.
                if (1 !== preg_match('/:not\(|\[[^\]]*:/i', $rule['selector'])) $rule['parsed_selector'] = CssSelectorMatcher::parse(preg_replace('/(?<!\\\\)::?[a-z-]+(?![a-z-]|\()/i', self::ANY_STATE, $rule['selector']) ?? $rule['selector']);
            }
            $rules[] = $rule;
        }
        $index = CssSubjectIndex::build($rules);
        $cache = new CssSelectorMatchCache();
        $elements = array($landmark, ...iterator_to_array($landmark->getElementsByTagName('*'), false));
        // The landmark inherits from its ancestors.
        for ($ancestor = $landmark->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) $elements[] = $ancestor;
        foreach ($elements as $element) {
            $matched = array();
            foreach (CssSubjectIndex::entries($element, $index, $cache) as $entry) {
                $match = CssSelectorMatcher::matches($element, $entry['rule']['parsed_selector'], false, $cache);
                if (!$match['supported'] || $match['matches']) $matched[] = $entry['rule'];
            }
            if (!self::leavesElement($element, $matched)) return false;
        }
        return true;
    }

    /** @param list<array<string,mixed>> $rules Rules matching the element. */
    private static function leavesElement(DOMElement $element, array $rules): bool
    {
        $judged = array();
        $others = array();
        foreach ($rules as $rule) {
            if ($rule['judged'] && $rule['pseudo_element']) return false;
            foreach (self::facts($rule['declarations'], $rule) as $fact) {
                if ($rule['judged']) $judged[] = $fact;
                else $others[] = $fact;
            }
        }
        if (array() === $judged) return true;
        $inline = array('inline' => true, 'common' => true, 'conditional' => false, 'specificity' => 0, 'order' => PHP_INT_MAX);
        array_push($others, ...self::facts(CssRuleAnalyzer::declarationList($element->getAttribute('style')), $inline));
        // Two page-only stylesheets must not vouch for each other, so the
        // value also has to hold against the rules every route loads.
        $common = array_values(array_filter($others, static fn(array $fact): bool => $fact['common']));
        foreach (array_unique(array_column($judged, 'name')) as $name) {
            $own = array_values(array_filter($judged, static fn(array $fact): bool => $name === $fact['name']));
            if (!self::leavesProperty($element, $name, $own, $others) || !self::leavesProperty($element, $name, $own, $common)) return false;
        }
        return true;
    }

    /** @param list<array<string,mixed>> $own @param list<array<string,mixed>> $others */
    private static function leavesProperty(DOMElement $element, string $name, array $own, array $others): bool
    {
        $same = array();
        foreach ($others as $fact) {
            if ($name === $fact['name']) $same[] = $fact;
            elseif (self::related($name, $fact['name'])) return false;
        }
        $initial = self::initialValue($element, $name);
        $all = array_merge($same, $own);
        if (array() !== array_filter($all, static fn(array $fact): bool => $fact['conditional'])) {
            // With one value everywhere, it does not matter which rule applies.
            $values = array_unique(array_column($all, 'value'));
            return 1 === count($values) && ($initial === $values[0] || array() !== array_filter($same, static fn(array $fact): bool => !$fact['conditional']));
        }
        $without = self::winner($same)['value'] ?? $initial;
        return null !== $without && $without === (self::winner($all)['value'] ?? null);
    }

    /** @param list<array<string,mixed>> $facts @return array<string,mixed>|null */
    private static function winner(array $facts): ?array
    {
        $winner = array();
        foreach ($facts as $fact) DeclarationCascade::apply($winner, 'value', $fact);
        return $winner['value'] ?? null;
    }

    /**
     * Declarations as cascade facts, with box shorthands expanded to sides.
     *
     * @param list<array{name:string,value:string}> $declarations @param array<string,mixed> $rule
     * @return list<array<string,mixed>>
     */
    private static function facts(array $declarations, array $rule): array
    {
        $facts = array();
        foreach ($declarations as $declaration) {
            $entries = array($declaration['name'] => $declaration['value']);
            if (1 === preg_match('/^(margin|padding)(-|$)/', $declaration['name'], $box)) {
                $value = CssValueInspector::withoutImportant($declaration['value']);
                if ('' === $box[2] && CssValueInspector::hasPositionalSides($value)) {
                    $important = CssValueInspector::isImportant($declaration['value']) ? ' !important' : '';
                    $entries = array();
                    foreach (array('top', 'right', 'bottom', 'left') as $position => $side) $entries[$box[1] . '-' . $side] = CssValueInspector::expandBoxShorthand($value)[$position] . $important;
                } else {
                    $entries = SourceDeclarations::parse($declaration['name'] . ':' . $declaration['value']);
                }
            }
            foreach ($entries as $name => $value) {
                $plain = CssValueInspector::withoutImportant($value);
                $facts[] = array(
                    'name' => $name,
                    'value' => in_array($name, self::SIDES, true) && CssValueInspector::isZeroLength($plain) ? '0' : $plain,
                    'important' => CssValueInspector::isImportant($value),
                    'inline' => $rule['inline'] ?? false,
                    'common' => $rule['common'],
                    'conditional' => $rule['conditional'],
                    'specificity' => $rule['specificity'],
                    'order' => $rule['order'],
                );
            }
        }
        return $facts;
    }

    /** The value a property has when no author rule sets it, where that is known. */
    private static function initialValue(DOMElement $element, string $name): ?string
    {
        if (!in_array(strtolower($element->tagName), RepeatedBlockStyles::MARGINLESS_GROUP_TAGS, true)) return null;
        return in_array($name, self::SIDES, true) ? '0' : (self::INITIAL_VALUES[$name] ?? null);
    }

    /** Whether one property can set the other, as a shorthand or logical name does. */
    private static function related(string $left, string $right): bool
    {
        if (str_starts_with($left, '--') || str_starts_with($right, '--')) return false;
        if (in_array($left, self::SIDES, true) && in_array($right, self::SIDES, true)) return false;
        if ('all' === $left || 'all' === $right) return true;
        // A box side is set only by its own family.
        if (in_array($left, self::SIDES, true) || in_array($right, self::SIDES, true)) return strtok($left, '-') === strtok($right, '-');
        if (str_starts_with($left, 'inset') || str_starts_with($right, 'inset')) return true;
        if (in_array($left, self::RESETS_OTHER_NAMES, true) || in_array($right, self::RESETS_OTHER_NAMES, true)) return true;
        return array() !== array_intersect(explode('-', $left), explode('-', $right));
    }
}
