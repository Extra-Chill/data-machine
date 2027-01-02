<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/**
 * States once the rules a capture wrote again for another device document.
 *
 * A popup is captured on every device, and each capture's stylesheet arrives
 * in one inline sheet behind `:where(html[…selected-document="phone"])`. The
 * devices usually load the same component sheets, so the page carries the
 * whole sheet once per device and conversion reads, matches and projects every
 * copy.
 *
 * The page selects one device document at a time, and a `:where()` scope has
 * no specificity. The sheets are therefore merged like two versions of one
 * text: rules both devices list in the same order are written once, and every
 * other rule keeps its place between them. Each document still gets exactly
 * its own rules in its own order. The joined scope names the devices it leaves
 * out, so it stays one selector arm and never reaches a device the capture did
 * not style.
 */
final class CaptureDeviceSharedRules
{
    /** The scope of a page whose runtime selected no document: the default device's. */
    private const UNSELECTED = '';
    private const SCOPE = ':where(html[' . CaptureEvidence::SELECTED_DOCUMENT;
    /** At-rules that take no part in the cascade between style rules. */
    private const ORDER_FREE = '/^@(?:-[a-z]+-)?(?:font-face|keyframes)\b/i';
    private const CONDITION = '/^@(?:media|supports|container)\b/i';

    /**
     * @param array<int, array<string, mixed>> $files
     * @param callable(array<string, mixed>, string): string $content Reads a file's text payload.
     * @return array<int, array<string, mixed>>
     */
    public static function complete(array $files, callable $content): array
    {
        foreach ($files as $index => $file) {
            $path = ArtifactPath::safeRelativePath((string) ($file['path'] ?? ''));
            if ('' === $path || !preg_match('/\.html?$/i', $path)) continue;
            $html = $source = $content($file, $path);
            if (!str_contains($html, self::SCOPE)) continue;
            $documents = self::selectableDocuments($html);
            if (array() === $documents) continue;
            foreach (array_reverse(HtmlTagScanner::scan($html, 'style')) as $style) {
                $css = (string) $style['content'];
                $shared = self::shared($css, $documents);
                if ($shared !== $css) $html = substr_replace($html, $shared, $style['offset'] + strlen($style['tag']), strlen($css));
            }
            if ($html !== $source) $files[$index] = ArtifactNormalizer::withTextPayload($file, $html);
        }
        return $files;
    }

    /** @return list<string> Every document the page's selection script can choose; empty when that is not known. */
    private static function selectableDocuments(string $html): array
    {
        $scripts = array_values(array_filter(HtmlTagScanner::scan($html, 'script'), static fn (array $script): bool => array_key_exists(CaptureEvidence::DEVICE_SELECTION, HtmlTagScanner::attributes($script['tag']))));
        if (1 !== count($scripts) || 1 !== preg_match_all('/"documents":(\[[^\[\]]*\])/', (string) $scripts[0]['content'], $lists)) return array();
        $documents = json_decode($lists[1][0], true);
        if (!is_array($documents) || $documents !== array_filter($documents, static fn (mixed $name): bool => is_string($name) && 1 === preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $name))) return array();
        preg_match_all('/"(?:document|defaultDocument)":"([^"]*)"/', (string) $scripts[0]['content'], $chosen);
        return array() === $chosen[1] || array() !== array_diff($chosen[1], $documents) ? array() : array_values($documents);
    }

    /** @param list<string> $documents */
    private static function shared(string $css, array $documents): string
    {
        if (!str_contains($css, self::SCOPE)) return $css;
        $tree = new CssRuleTree($css);
        if (!$tree->wellFormed) return $css;
        $everywhere = array(self::UNSELECTED, ...$documents);
        $shared = '';
        $offset = $start = $end = 0;
        $free = array();
        $sheets = array();
        // A rule outside every device scope applies to all documents, so no
        // rule may cross it: each run of scoped rules is merged on its own.
        $flush = static function () use (&$shared, &$offset, &$start, &$end, &$free, &$sheets, $css, $documents): void {
            $merged = array() === $sheets ? null : self::merged($sheets, $documents);
            if (null !== $merged) {
                $shared .= substr($css, $offset, $start - $offset) . implode('', $free) . $merged;
                $offset = $end;
            }
            $free = $sheets = array();
        };
        foreach ($tree->rules() as $rule) {
            $text = substr($css, $rule['start'], $rule['end'] + 1 - $rule['start']);
            $isFree = 1 === preg_match(self::ORDER_FREE, ltrim($text));
            $scope = $isFree ? null : self::scope($tree, $rule);
            $applies = null === $scope ? null : self::scopeDocuments($scope, $everywhere);
            if (!$isFree && null === $applies) {
                $flush();
                continue;
            }
            if (array() === $free && array() === $sheets) $start = $rule['start'];
            $end = $rule['end'] + 1;
            if ($isFree) $free[] = $text;
            else {
                $sheets[$scope]['applies'] = $applies;
                $sheets[$scope]['rules'][] = str_replace($scope, "\0", trim($text));
            }
        }
        $flush();
        return $shared . substr($css, $offset);
    }

    /**
     * One rule list for several devices' lists; null when they share no rule,
     * or when two scopes name the same document and so have an order between
     * them.
     *
     * @param array<string, array{applies:list<string>, rules:list<string>}> $sheets
     * @param list<string> $documents
     */
    private static function merged(array $sheets, array $documents): ?string
    {
        $named = array_merge(...array_values(array_column($sheets, 'applies')));
        if (count($sheets) < 2 || $named !== array_unique($named)) return null;
        $list = array();
        $joined = false;
        foreach ($sheets as $scope => ['applies' => $applies, 'rules' => $rules]) {
            $next = array();
            $from = $to = 0;
            foreach (array(...self::commonOrder(array_column($list, 'rule'), $rules), array(count($list), count($rules))) as [$left, $right]) {
                for (; $from < $left; ++$from) $next[] = $list[$from];
                for (; $to < $right; ++$to) $next[] = array('rule' => $rules[$to], 'scope' => (string) $scope, 'applies' => $applies);
                if ($left === count($list)) break;
                $both = array_merge($list[$from++]['applies'], $applies);
                $next[] = array('rule' => $rules[$to++], 'scope' => self::joinedScope($both, $documents), 'applies' => $both);
                $joined = true;
            }
            $list = $next;
        }
        return $joined ? implode("\n", array_map(static fn (array $entry): string => str_replace("\0", $entry['scope'], $entry['rule']), $list)) : null;
    }

    /**
     * The longest list of equal rules that both sides hold in the same order
     * (Hunt-Szymanski).
     *
     * @param list<string> $left
     * @param list<string> $right
     * @return list<array{int, int}>
     */
    private static function commonOrder(array $left, array $right): array
    {
        $positions = $ends = array();
        foreach ($left as $index => $rule) $positions[$rule][] = $index;
        foreach ($right as $index => $rule) {
            foreach (array_reverse($positions[$rule] ?? array()) as $position) {
                $low = 0;
                $high = count($ends);
                while ($low < $high) {
                    $middle = ($low + $high) >> 1;
                    if ($ends[$middle][0] < $position) $low = $middle + 1;
                    else $high = $middle;
                }
                $ends[$low] = array($position, $index, 0 === $low ? null : $ends[$low - 1]);
            }
        }
        $pairs = array();
        for ($pair = array() === $ends ? null : $ends[count($ends) - 1]; null !== $pair; $pair = $pair[2]) $pairs[] = array($pair[0], $pair[1]);
        return array_reverse($pairs);
    }

    /**
     * @param list<string> $applies
     * @param list<string> $documents
     */
    private static function joinedScope(array $applies, array $documents): string
    {
        // Without the unselected page, a list of names is the only exact scope.
        if (!in_array(self::UNSELECTED, $applies, true)) return ':where(' . implode(',', array_map(static fn (string $name): string => 'html[' . CaptureEvidence::SELECTED_DOCUMENT . '="' . $name . '"]', $applies)) . ')';
        $without = array_map(static fn (string $name): string => ':not([' . CaptureEvidence::SELECTED_DOCUMENT . '="' . $name . '"])', array_diff($documents, $applies));
        return ':where(html' . implode('', $without) . ')';
    }

    /**
     * The one device scope that leads every selector arm of a rule, or of all
     * rules in a condition; null when an arm has none or they differ.
     *
     * @param array{start:int, boundary:int, end:int} $rule
     */
    private static function scope(CssRuleTree $tree, array $rule): ?string
    {
        if ($rule['boundary'] === $rule['end']) return null;
        $prelude = trim(substr($tree->source, $rule['start'], $rule['boundary'] - $rule['start']));
        $scopes = array();
        if (1 === preg_match(self::CONDITION, $prelude)) {
            foreach ($tree->rules($rule['boundary']) as $nested) $scopes[] = self::scope($tree, $nested);
        } else {
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
                $scopes[] = 1 === preg_match('/^:where\((?:[^()]|\([^()]*\))*\)/', ltrim($arm), $match) ? $match[0] : null;
            }
        }
        $scopes = array_unique($scopes, SORT_REGULAR);
        return 1 === count($scopes) ? $scopes[0] : null;
    }

    /** @param list<string> $everywhere @return list<string>|null The documents a scope names; null for any other scope. */
    private static function scopeDocuments(string $scope, array $everywhere): ?array
    {
        $named = array();
        foreach (explode(',', substr($scope, strlen(':where('), -1)) as $arm) {
            $arm = trim($arm);
            if ('html:not([' . CaptureEvidence::SELECTED_DOCUMENT . '])' === $arm) $name = self::UNSELECTED;
            elseif (1 === preg_match('/^html\[' . CaptureEvidence::SELECTED_DOCUMENT . '="([^"]+)"\]$/D', $arm, $match)) $name = $match[1];
            else return null;
            if (!in_array($name, $everywhere, true)) return null;
            $named[] = $name;
        }
        return $named;
    }
}
