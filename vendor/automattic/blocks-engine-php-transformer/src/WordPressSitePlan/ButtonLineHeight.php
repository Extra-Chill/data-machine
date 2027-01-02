<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

/**
 * The line height a site's stylesheets give every `<button>`, as a reset does.
 * A listing's share menu opens from a `<summary>`, which such a rule does not
 * reach, and its row would be another height.
 */
final class ButtonLineHeight
{
    /**
     * Null when no rule states one for all buttons, or several rules differ.
     *
     * @param array<int,array<string,mixed>> $assets
     */
    public static function collect(array $assets): ?string
    {
        $values = array();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || !str_contains($asset['content'], 'line-height')) continue;
            $css = $asset['content'];
            foreach ((new CssRuleTree($css))->rules() as ['start' => $start, 'boundary' => $boundary, 'end' => $end]) {
                if ('{' !== $css[$boundary]) continue;
                $prelude = (string) preg_replace('~/\*.*?\*/~s', '', substr($css, $start, $boundary - $start));
                if (!str_contains($prelude, 'button')) continue;
                // Generated guards (`:not(…)`) only narrow the authored `button`.
                $arms = array_map(static fn(string $arm): string => preg_replace('/:not(\((?:[^()]++|(?1))*\))/', '', trim($arm)) ?? '', CssValueSplitter::splitTopLevel($prelude, array(',')));
                if (!in_array('button', $arms, true)) continue;
                foreach (CssRuleAnalyzer::declarations(substr($css, $boundary + 1, $end - $boundary - 1), array('line-height')) as ['value' => $value]) $values[$value] = true;
            }
        }
        $value = 1 === count($values) ? (string) array_key_first($values) : '';
        return 1 === preg_match('/^(?:\d*\.)?\d+(?:px|em|rem|%)?$/', $value) ? $value : null;
    }
}
