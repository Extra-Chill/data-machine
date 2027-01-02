<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

/**
 * Finds template parts the source styles through the frame around them.
 *
 * A part renders inside a boxless element, so `.frame > .masthead` and
 * `.masthead + .body` no longer reach what they name: `display: contents`
 * removes a box, not a parent. Those parts must render without the wrapper.
 */
final class FrameChildParts
{
    private const LANDMARK = 'blocks-engine-shell-landmark';
    private const TAG = '~<(/?)([a-z][a-z0-9-]*)((?:[^>"\']++|"[^"]*"|\'[^\']*\')*)>~i';

    /**
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $documents Templates, parts and pages that may reference a part.
     * @return list<string> Slugs of the parts, in part order.
     */
    public static function slugs(array $assets, array $parts, array $documents): array
    {
        $frames = self::frames($documents);
        $placed = array();
        foreach ($parts as $part) {
            $slug = (string) ($part['slug'] ?? '');
            if (isset($frames[$slug])) $placed[$slug] = self::roots((string) ($part['canonical_block_markup'] ?? ''));
        }
        if (array() === $placed) return array();
        $bound = array();
        foreach ($assets as $asset) {
            $css = 'css' === ($asset['kind'] ?? null) ? ($asset['content'] ?? null) : null;
            if (!is_string($css) || false === strpbrk($css, '>+~')) continue;
            (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude) use (&$bound, $placed, $frames): void {
                if (count($bound) === count($placed) || false === strpbrk($prelude, '>+~')) return;
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                    if (false === strpbrk($selector, '>+~')) continue;
                    $parsed = CssSelectorMatcher::parse(trim($selector));
                    if (!$parsed['supported']) continue;
                    foreach ($placed as $slug => $roots) {
                        foreach ($roots as $root) foreach ($frames[$slug] as $frame) {
                            if (!isset($bound[$slug]) && self::crosses($parsed, $frame, $root)) $bound[$slug] = true;
                        }
                    }
                }
            });
        }
        return array_values(array_filter(array_keys($placed), static fn (string $slug): bool => isset($bound[$slug])));
    }

    /**
     * Whether a child or sibling step of the selector passes between the
     * frame and the part's root, or between the root and a block beside it.
     *
     * @param array<string,mixed> $selector @param array<string,true> $frame @param array<string,true> $root
     */
    private static function crosses(array $selector, array $frame, array $root): bool
    {
        $compounds = $selector['compounds'];
        $combinators = $selector['combinators'];
        foreach ($combinators as $index => $combinator) {
            if ('>' === $combinator) {
                if (self::carries($root, $compounds[$index + 1]) && self::carries($frame, $compounds[$index])) return true;
                continue;
            }
            if (!in_array($combinator, array('+', '~'), true)) continue;
            foreach (array($index, $index + 1) as $side) {
                if (!self::carries($root, $compounds[$side])) continue;
                $first = $index;
                while ($first > 0 && in_array($combinators[$first - 1], array('+', '~'), true)) --$first;
                $parent = $first > 0 && '>' === $combinators[$first - 1] ? $compounds[$first - 1] : null;
                // Without a parent to check, a compound that names nothing says
                // nothing about this part.
                if (null === $parent ? array() !== CssSelectorMatcher::requiredTokens($compounds[$side]) : self::carries($frame, $parent)) return true;
            }
        }
        return false;
    }

    /** @param array<string,true> $tokens @param array<string,mixed> $compound */
    private static function carries(array $tokens, array $compound): bool
    {
        foreach (CssSelectorMatcher::requiredTokens($compound) as $alternatives) {
            if (array() === array_intersect_key($tokens, array_flip($alternatives))) return false;
        }
        return true;
    }

    /**
     * The element directly around each part reference. A reference at the top
     * of its document has none: what surrounds it there is not the source's.
     *
     * @param array<int,array<string,mixed>> $documents
     * @return array<string,list<array<string,true>>>
     */
    private static function frames(array $documents): array
    {
        $frames = array();
        foreach ($documents as $document) {
            $markup = (string) ($document['canonical_block_markup'] ?? '');
            if (!str_contains($markup, '<!-- wp:template-part ')) continue;
            preg_match_all('~<!--\s+wp:template-part\s+\{"slug":"([^"]+)".*?-->|<!--.*?-->|' . substr(self::TAG, 1, -2) . '~is', $markup, $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            $open = array();
            foreach ($tokens as $token) {
                if (null !== $token[1]) {
                    $frame = end($open);
                    if (false !== $frame) $frames[$token[1]][serialize($frame)] = $frame;
                } elseif (null === ($token[3] ?? null) || in_array(strtolower($token[3]), array('area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'), true) || str_ends_with((string) $token[4], '/')) {
                    continue;
                } elseif ('/' === $token[2]) {
                    array_pop($open);
                } else {
                    $open[] = self::tokens($token[3], (string) $token[4]);
                }
            }
        }
        return array_map(array_values(...), $frames);
    }

    /**
     * The part's outermost source elements.
     *
     * @return list<array<string,true>>
     */
    private static function roots(string $markup): array
    {
        $index = new BlockMarkupIndex($markup);
        $roots = array();
        foreach ($index->topLevel() as $range) {
            $opening = substr($markup, $range['offset'], strcspn($markup, "\n", $range['offset']));
            foreach (str_contains((string) strstr($opening, '-->', true), self::LANDMARK) ? $index->children($range) : array($range) as $root) {
                $block = preg_replace('/<!--.*?-->/s', '', substr($markup, $root['offset'], $root['length'])) ?? '';
                if (1 === preg_match(self::TAG, $block, $tag)) $roots[] = self::tokens($tag[2], $tag[3]);
            }
        }
        return $roots;
    }

    /** @return array<string,true> The element's tokens, as {@see CssSelectorMatcher::requiredTokens()} names them. */
    private static function tokens(string $tag, string $attributes): array
    {
        $tokens = array('<' . strtolower($tag) => true);
        preg_match_all('~([^\s=/"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'))?~', $attributes, $pairs, PREG_SET_ORDER);
        foreach ($pairs as $pair) {
            $name = strtolower($pair[1]);
            $value = html_entity_decode(($pair[2] ?? '') . ($pair[3] ?? ''), ENT_QUOTES | ENT_HTML5);
            $tokens['[' . $name] = $tokens[CssSelectorMatcher::attributeValueToken($name, $value)] = true;
            if ('id' === $name) $tokens['#' . $value] = true;
            if ('class' === $name) foreach (preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) $tokens['.' . $class] = true;
        }
        return $tokens;
    }
}
