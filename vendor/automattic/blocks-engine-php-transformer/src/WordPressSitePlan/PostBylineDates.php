<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;
use Automattic\BlocksEngine\PhpTransformer\Support\PublicationDate;

/**
 * Resolves what one date leaves ambiguous from other captures of the same
 * byline: day padding (`12` is `d` and `j`), and the month form of May, which
 * is spelled alike in full and abbreviated.
 */
final class PostBylineDates
{
    /** @var array<string,array<string,true>> Token values seen per byline and token slot. */
    private array $tokens = array();

    public function observe(string $slice): void
    {
        $sample = self::sample($slice);
        foreach ($sample['decisive'] ?? array() as $slot => $token) $this->tokens[$sample['key'] . '|' . $slot][$token] = true;
    }

    /** The format its peers prove for a byline, or null when they add nothing to its own text. */
    public function format(string $slice): ?string
    {
        $sample = self::sample($slice);
        if (null === $sample) return null;
        $tokens = array();
        foreach ($sample['ambiguous'] as $slot => $token) {
            $seen = $this->tokens[$sample['key'] . '|' . $slot] ?? array();
            // Conflicting samples do not prove a form for ambiguous dates.
            if (1 === count($seen)) $tokens[$token] = (string) array_key_first($seen);
        }
        return array() === $tokens ? null : self::replaceTokens($sample['format'], $tokens);
    }

    /** @param array<string,string> $tokens Unescaped date token => replacement. */
    private static function replaceTokens(string $format, array $tokens): string
    {
        return preg_replace_callback('~\\\\.|M\.|[a-zA-Z]~', static fn(array $match): string => $tokens[$match[0]] ?? $match[0], $format) ?? $format;
    }

    /** @return array{key:string,format:string,decisive:array<string,string>,ambiguous:array<string,string>}|null */
    private static function sample(string $slice): ?array
    {
        $text = ListingExcerptProjection::text($slice);
        foreach (HtmlMarkupParser::htmlMarkupNodes($slice) as $node) {
            $name = (string) ($node['name'] ?? '');
            if (!isset($node['inner_offset']) || ('time' !== $name && !PublicationDate::isVisibleElement($name, $node['attributes'] ?? array()))) continue;
            $visible = HtmlMarkupParser::innerText($slice, $name, $node['inner_offset']);
            if ('time' !== $name && null === PublicationDate::fromVisibleText($visible)) continue;
            $text = $visible;
            break;
        }
        $format = PublicationDate::visibleFormat($text);
        $timestamp = PublicationDate::fromVisibleText($text);
        if (null === $format || null === $timestamp) return null;
        // Match by format shape (not by date, padding or month form),
        // distinguishing escaped literals such as "de" from PHP date tokens.
        $shape = self::replaceTokens($format, array('d' => 'j', 'F' => 'M', 'M.' => 'M'));
        $decisive = $ambiguous = array();
        preg_match_all('~\\\\.|M\.|[djMF]~', $format, $found);
        foreach ($found[0] as $token) {
            if ('\\' === $token[0]) continue;
            $day = in_array($token, array('d', 'j'), true);
            $open = $day ? (int) substr($timestamp, 8, 2) >= 10 : PublicationDate::monthFormIsAmbiguous($text);
            if ($open) $ambiguous[$day ? 'day' : 'month'] = $token;
            else $decisive[$day ? 'day' : 'month'] = $token;
        }
        if (array() === $decisive && array() === $ambiguous) return null;
        $classes = preg_split('/\s+/', (string) (PostBlocks::sourceAttributes($slice)['className'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        $classes = array_filter($classes, static fn(string $class): bool => !str_starts_with($class, 'be-') && !str_starts_with($class, 'blocks-engine-'));
        sort($classes, SORT_STRING);
        return array('key' => PostBlocks::sourceBlockName($slice) . '|' . implode(' ', $classes) . '|' . $shape, 'format' => $format, 'decisive' => $decisive, 'ambiguous' => $ambiguous);
    }
}
