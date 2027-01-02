<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;

/** Splits browser-loaded CSS before selector records approach engine limits. */
final class CssStylesheetChunker
{
    private ?\Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache $ruleTrees = null;

    // Blink RuleData positions use 18 bits. Leave headroom for non-selector records.
    public const MAX_SELECTOR_RECORDS = 200000;

    /** @return list<string> */
    public function chunk(string $stylesheet, int $maxSelectorRecords = self::MAX_SELECTOR_RECORDS): array
    {
        if ($maxSelectorRecords < 1 || '' === $stylesheet) {
            return array($stylesheet);
        }

        $chunks = array();
        $content = '';
        $records = 0;
        $tree = \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache::parse($stylesheet, $this->ruleTrees ??= new \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache());
        foreach ($this->units($tree, $maxSelectorRecords, -1, strlen($stylesheet)) as $unit) {
            if ('' !== $content && $records + $unit['records'] > $maxSelectorRecords) {
                $chunks[] = $content;
                $content = '';
                $records = 0;
            }
            $content .= $unit['css'];
            $records += $unit['records'];
        }
        if ('' !== $content || array() === $chunks) {
            $chunks[] = $content;
        }
        return $chunks;
    }

    /**
     * Return directives that each continuation stylesheet needs before its
     * first style rule. Imports deliberately stay with the first chunk: they
     * are only legal before namespace declarations and style rules.
     */
    public function continuationPreamble(string $stylesheet): string
    {
        $preamble = '';
        $offset = 0;
        while (null !== ($boundary = $this->nextBoundary($stylesheet, $offset)) && ';' === $stylesheet[$boundary]) {
            $statement = substr($stylesheet, $offset, $boundary - $offset + 1);
            if (1 === preg_match('/^\s*@(?:charset|namespace)\b/i', $statement)) {
                $preamble .= $statement;
            } elseif (!preg_match('/^\s*@import\b/i', $statement)) {
                break;
            }
            $offset = $boundary + 1;
        }
        return $preamble;
    }

    /** @return list<array{css:string,records:int}> */
    private function units(CssRuleTree $tree, int $maxSelectorRecords, int $scope, int $limit, int $depth = 0): array
    {
        $css = $tree->source;
        $units = array();
        $offset = $scope + 1;
        foreach ($tree->rules($scope) as ['boundary' => $boundary, 'end' => $end]) {
            if (';' === $css[$boundary]) {
                $units[] = array('css' => substr($css, $offset, $boundary - $offset + 1), 'records' => 0);
                $offset = $boundary + 1;
                continue;
            }
            $prelude = substr($css, $offset, $boundary - $offset);
            if ($depth < 16 && '@' === $this->firstSignificantCharacter($prelude) && $this->walksNestedRules($prelude)) {
                foreach ($this->units($tree, $maxSelectorRecords, $boundary, $end, $depth + 1) as $unit) {
                    $units[] = array('css' => $prelude . '{' . $unit['css'] . '}', 'records' => $unit['records']);
                }
            } elseif ('@' === $this->firstSignificantCharacter($prelude)) {
                $units[] = array('css' => substr($css, $offset, $end - $offset + 1), 'records' => 0);
            } else {
                $body = substr($css, $boundary + 1, $end - $boundary - 1);
                $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
                if (null === $selectors) {
                    return array(array('css' => substr($css, $scope + 1, $limit - $scope - 1), 'records' => 0));
                }
                foreach (array_chunk($selectors, $maxSelectorRecords) as $selectorChunk) {
                    $units[] = array('css' => implode(',', $selectorChunk) . '{' . $body . '}', 'records' => count($selectorChunk));
                }
            }
            $offset = $end + 1;
        }
        if ($offset < $limit) $units[] = array('css' => substr($css, $offset, $limit - $offset), 'records' => 0);
        return $units;
    }

    private function nextBoundary(string $css, int $offset): ?int
    {
        return \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache::parse($css, $this->ruleTrees ??= new \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache())->nextBoundary($offset);
    }

    private function firstSignificantCharacter(string $value): string
    {
        $state = CssSyntaxScanner::state();
        for ($offset = 0, $length = strlen($value); $offset < $length; ) {
            $end = CssSyntaxScanner::inertEnd($value, $offset, $state);
            if ($end > $offset) {
                if (CssSyntaxScanner::isTopLevel($state)) {
                    $significant = $offset + strspn($value, " \t\n\r\f", $offset, $end - $offset);
                    if ($significant < $end) {
                        return $value[$significant];
                    }
                }
                $offset = $end;
                continue;
            }
            $next = CssSyntaxScanner::consume($value, $offset, $state);
            if (null === $next) {
                return '';
            }
            if ($next === $offset + 1 && CssSyntaxScanner::isTopLevel($state) && ! CssSyntaxScanner::isCssWhitespace($value[$offset])) {
                return $value[$offset];
            }
            $offset = $next;
        }
        return '';
    }

    private function walksNestedRules(string $prelude): bool
    {
        return 1 === preg_match('/^\s*@(container|layer|media|scope|starting-style|supports)\b/i', $prelude);
    }
}
