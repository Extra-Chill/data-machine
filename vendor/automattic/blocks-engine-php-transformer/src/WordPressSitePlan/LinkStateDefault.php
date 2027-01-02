<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/**
 * Restates a link colour authored per state as the bare link rule.
 *
 * `a:link{color:X}` and `a:visited{color:X}` together give every link one
 * colour, as `a{color:X}` does, but they outrank the link element Global
 * Styles prints (`a:where(:not(.wp-element-button))`, 0,0,1). Stated as a
 * bare `a` rule, the colour becomes the link element default like any other
 * (RootStyleOwnership, ThemeJsonProjection, PresetThemeStyles).
 *
 * The page renders as before. The state arms outrank rules a bare `a` does
 * not (`.note{color}`, `p a{color}`), so they keep their colour on whatever
 * such a rule selects, and an `a` without `href`, which they never matched,
 * keeps inheriting. A stylesheet whose state arms differ, miss a state or a
 * route, or sit beside another bare link colour stays as authored.
 *
 * @internal
 */
final class LinkStateDefault
{
    /** WordPress's own link colours that lose to a state arm but not to a bare `a`, or that its link element skips. */
    private const CORE_LINKS = array('.wp-element-button', '.wp-block-navigation-item a', '.wp-block-site-title a', '.wp-block-image>a');

    /**
     * @param array<int,array<string,mixed>> $assets Compiled stylesheet rows.
     * @return array<int,array<string,mixed>>
     */
    public static function normalize(array $assets): array
    {
        $visitor = new CssStylesheetTransformer();
        $states = $weaker = $bare = array();
        $nested = false;
        foreach ($assets as $index => $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $visitor->visitStyleRules($asset['content'], static function (string $prelude, string $body, array $ancestors) use ($index, &$states, &$weaker, &$bare, &$nested): void {
                $colors = array_values(array_filter(CssRuleAnalyzer::declarationList($body), static fn(array $declaration): bool => in_array($declaration['name'], array('color', 'all'), true)));
                $nested = $nested || (str_contains($body, '{') && 1 === preg_match('/(?<![\w-])(?:color|all)\s*:/i', $body));
                if (array() === $colors) return;
                $value = 1 === count($colors) && 'color' === $colors[0]['name'] ? self::comparable($colors[0]['value']) : '';
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                    $selector = trim($selector);
                    $state = self::state($selector);
                    if (RootStyleOwnership::isLinkArm($selector)) $bare[$value] = true;
                    elseif (null !== $state) $states[$index][] = $state + array('selector' => $selector, 'value' => array() === $ancestors ? $value : '');
                    elseif (self::weakerThanState($selector)) $weaker[$selector] = true;
                }
            });
        }
        if ($nested) return $assets;
        $defaults = array();
        foreach ($states as $index => $arms) {
            $values = array_unique(array_column($arms, 'value'));
            $covers = static fn(string $state): bool => DocumentRootContext::gatesCoverEveryRoute(array_column(array_filter($arms, static fn(array $arm): bool => $state === $arm['state']), 'gate'));
            if (1 === count($values) && '' !== $values[0] && array() === array_diff_key($bare, array($values[0] => true)) && $covers('link') && $covers('visited')) $defaults[$index] = $arms;
            else foreach ($arms as $arm) $weaker[$arm['selector']] = true;
        }
        $kept = ':where(' . implode(',', array_merge(self::CORE_LINKS, array_keys($weaker))) . ')';
        foreach ($defaults as $index => $arms) {
            $exclusion = implode('', array_slice(array_filter(array_unique(array_column($arms, 'exclusion'))), 0, 1));
            $assets[$index]['content'] = self::restate($assets[$index]['content'], 'a' . $exclusion, $kept, $visitor);
            $assets[$index]['content_hash'] = WordPressSitePlan::contentHash($assets[$index]['content']);
        }
        return $assets;
    }

    private static function restate(string $css, string $link, string $kept, CssStylesheetTransformer $transformer): string
    {
        $stated = false;
        return $transformer->transform($css, static function (string $prelude, string $body, array $ancestors) use ($link, $kept, &$stated): string|array {
            $color = PresetValues::declared(PresetValues::declarationPairs($body), 'color');
            $selectors = array_map('trim', CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude));
            $arms = array_values(array_filter($selectors, static fn(string $selector): bool => null !== self::state($selector)));
            if (null === $color || array() === $arms || array() !== $ancestors) return $prelude;
            $rules = array();
            $others = array_values(array_diff($selectors, $arms));
            if (array() !== $others) $rules[] = array('prelude' => implode(',', $others), 'body' => $body);
            $rest = PresetValues::declarationText(array_values(array_filter(PresetValues::declarationPairs($body), static fn(array $pair): bool => 'color' !== $pair[0])));
            if ('' !== $rest) $rules[] = array('prelude' => implode(',', $arms), 'body' => $rest);
            if (!$stated) array_push($rules, array('prelude' => $link, 'body' => 'color:' . $color), array('prelude' => 'a:where(:not([href]))', 'body' => 'color:inherit'));
            $stated = true;
            $rules[] = array('prelude' => implode(',', array_map(static fn(string $arm): string => $arm . $kept, $arms)), 'body' => 'color:' . $color);
            return $rules;
        });
    }

    /**
     * The link state an arm selects on every link, or null: `a:link` or
     * `a:visited`, with the route gate and engine-role exclusion
     * RootStyleOwnership::isLinkArm() also reads through.
     *
     * @return array{state:string,exclusion:string,gate:array{negated:bool,classes:list<string>,selector:string}|null}|null
     */
    private static function state(string $selector): ?array
    {
        $gate = DocumentRootContext::routeGate($selector);
        if (1 !== preg_match('/^a(' . RootStyleOwnership::ROLE_EXCLUSION . ')?:(link|visited)$/i', trim($gate['selector'] ?? $selector), $match)) return null;
        return array('state' => strtolower($match[2]), 'exclusion' => $match[1], 'gate' => $gate);
    }

    /** Whether an arm can select a link and does not outrank a state arm (0,1,1). */
    private static function weakerThanState(string $selector): bool
    {
        if (str_contains($selector, '::')) return false;
        $tokens = CssSelectorTokenizer::tokenize($selector);
        if ($tokens['supported'] && 1 === preg_match('/^([a-z][a-z0-9-]*)/i', $tokens['rightmost_compound'], $type) && 'a' !== strtolower($type[1])) return false;
        $parsed = CssSelectorMatcher::parse($selector);
        if (!($parsed['supported'] ?? false)) return true;
        $weight = CssSelectorMatcher::specificityCounts($parsed);
        return 0 === $weight['ids'] && (0 === $weight['classes'] || (1 === $weight['classes'] && 1 >= $weight['types']));
    }

    /** A normal-importance colour in comparable form, else an empty string. */
    private static function comparable(string $value): string
    {
        $value = strtolower(trim($value));
        return 1 === preg_match('/!\s*important$/', $value) ? '' : (CssColor::hex($value) ?? $value);
    }
}
