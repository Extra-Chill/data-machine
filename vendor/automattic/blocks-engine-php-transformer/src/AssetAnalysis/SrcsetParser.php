<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\AssetAnalysis;

/**
 * Public srcset parsing contract for transformer consumers.
 *
 * Candidate order and descriptors are preserved. Parsing is deliberately
 * lossless rather than validating URL schemes or descriptor grammar; callers
 * own those policies.
 *
 * @api
 */
final class SrcsetParser
{
    /** @return array<int,array{url:string,descriptor:string}> */
    public static function parse(string $srcset): array
    {
        $candidates = array();
        foreach (self::candidates($srcset) as [$url, $descriptor]) $candidates[] = array('url' => $url, 'descriptor' => $descriptor);
        return $candidates;
    }

    /** @return \Generator<int,array{string,string,int,int}> URL, descriptor, start and end of the candidate including its comma. */
    public static function candidates(string $srcset): \Generator
    {
        $length = strlen($srcset);
        $offset = 0;

        while ($offset < $length) {
            while ($offset < $length && (ctype_space($srcset[$offset]) || ',' === $srcset[$offset])) ++$offset;
            if ($offset >= $length) break;

            $urlStart = $offset;
            while ($offset < $length && !ctype_space($srcset[$offset])) ++$offset;
            $url = substr($srcset, $urlStart, $offset - $urlStart);
            $trailingCommas = strlen($url) - strlen(rtrim($url, ','));
            if ($trailingCommas > 0) {
                $url = substr($url, 0, -$trailingCommas);
                if ('' !== $url) yield array($url, '', $urlStart, $offset);
                continue;
            }

            while ($offset < $length && ctype_space($srcset[$offset])) ++$offset;
            $descriptorStart = $offset;
            $parentheses = 0;
            while ($offset < $length) {
                if ('(' === $srcset[$offset]) ++$parentheses;
                elseif (')' === $srcset[$offset] && $parentheses > 0) --$parentheses;
                elseif (',' === $srcset[$offset] && 0 === $parentheses) break;
                ++$offset;
            }
            $descriptor = trim(substr($srcset, $descriptorStart, $offset - $descriptorStart));
            if ($offset < $length) ++$offset;
            if ('' !== $url) yield array($url, $descriptor, $urlStart, $offset);
        }
    }

    /** @return array<int,string> */
    public static function urls(string $srcset): array
    {
        return array_column(self::parse($srcset), 'url');
    }

    /**
     * Rewrite candidate URLs. Mapping a query-distinguished local width family
     * back to its own bare path leaves the family intact: the queries separate
     * browser candidates even though they all use the same file.
     *
     * @param callable(string):string $replace
     */
    public static function rewrite(string $srcset, callable $replace): string
    {
        $candidates = self::parse($srcset);
        $urls = array_column($candidates, 'url');
        $rewritten = array_map($replace, $urls);
        if (str_contains($srcset, '?') && count($candidates) > 1
            && self::wouldCollapseLocalWidthFamily($candidates, $rewritten)) {
            $rewritten = $urls;
        }
        foreach ($candidates as $index => $candidate) {
            if ('' !== $candidate['descriptor']) $rewritten[$index] .= ' ' . $candidate['descriptor'];
        }
        return implode(', ', $rewritten);
    }

    /**
     * @param array<int,array{url:string,descriptor:string}> $candidates
     * @param array<int,string> $rewritten
     */
    private static function wouldCollapseLocalWidthFamily(array $candidates, array $rewritten): bool
    {
        $path = $rewritten[0];
        if ('' === $path || preg_match('~^(?:[a-z][a-z0-9+.-]*:|[/\\\\]{2})~i', $path)) return false;

        $queries = array();
        foreach ($candidates as $index => $candidate) {
            $url = $candidate['url'];
            if ($rewritten[$index] !== $path || substr($url, 0, strcspn($url, '?#')) !== $path
                || 1 !== preg_match('/^[1-9]\d*w$/i', $candidate['descriptor'])) return false;
            $queries[(string) parse_url($url, PHP_URL_QUERY)] = true;
        }
        return count($queries) === count($candidates);
    }
}
