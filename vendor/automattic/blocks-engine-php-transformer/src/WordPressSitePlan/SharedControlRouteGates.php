<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache;

final class SharedControlRouteGates
{
    public static function fold(string $css): string
    {
        if (!str_contains($css, ':where(:root:not(.be-r-')) return $css;
        $tree = CssRuleTreeCache::parse($css);
        if (!$tree->wellFormed) return $css;

        // Keep only contiguous top-level rules with a single gated selector.
        // A gap (even a comment), another selector arm or nesting breaks a run.
        $runs = array();
        $last = -1;
        foreach ($tree->rules() as ['start' => $start, 'boundary' => $brace, 'end' => $end]) {
            $text = substr($css, $start, $end - $start + 1);
            if (!preg_match('/^:where\((:root:not\(\.be-r-[a-f0-9]{8}(?:,\.be-r-[a-f0-9]{8})*\))\) (\.[^,{}]+\{[^{}]*\})$/D', $text, $match)
                || str_contains($text, '/*') || strpos($text, '{') !== $brace - $start) continue;
            if ($last < 0 || $runs[$last]['end'] !== $start || $runs[$last]['root'] !== $match[1]) {
                $runs[++$last] = array('start' => $start, 'root' => $match[1], 'rules' => array());
            }
            $runs[$last]['rules'][] = $match[2];
            $runs[$last]['end'] = $end + 1;
        }

        // Identical sequences applied twice in succession have the same
        // effect as one. Keep the whole disjunction inside :where() so even
        // roots carrying several route classes match with unchanged weight.
        $output = '';
        $offset = 0;
        for ($i = 0; $i <= $last; ++$i) {
            $run = $runs[$i];
            $roots = array($run['root']);
            while ($i < $last && $runs[$i]['end'] === $runs[$i + 1]['start'] && $runs[$i + 1]['rules'] === $run['rules']) {
                $roots[] = $runs[++$i]['root'];
            }
            if (count($roots) < 2) continue;
            $gate = ':where(' . implode(',', $roots) . ') ';
            $output .= substr($css, $offset, $run['start'] - $offset) . $gate . implode($gate, $run['rules']);
            $offset = $runs[$i]['end'];
        }
        return $output . substr($css, $offset);
    }
}
