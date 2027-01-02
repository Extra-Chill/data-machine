<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;

/**
 * A source link projected as a dynamic post block keeps its classes on the
 * block's className, which WordPress renders on the block wrapper while the
 * link (and a date's <time>) inside it is generated bare. An authored
 * `a.timestamp-link` rule then matches nothing and the link falls back to the
 * theme's link colour.
 *
 * Once markup is final, each selector arm whose compound names such an inner
 * element by tag and a class now carried by its wrapper gains a sibling arm
 * moving that class onto an ancestor compound: `a.timestamp-link:hover`
 * becomes `.timestamp-link a:hover`. The specificity is unchanged and the
 * original arm stays for static markup that still carries the class itself.
 */
final class DynamicLinkWrapperSelectors
{
    /** Block name => the inner elements core renders without the block's className. */
    private const INNER_ELEMENTS = array(
        'post-date' => array('a', 'time'),
        'post-author-name' => array('a'),
        'post-terms' => array('a'),
    );

    /**
     * @param list<array<string,mixed>> $assets
     * @return list<array<string,mixed>>
     */
    public static function project(array $assets, string $markup): array
    {
        $moved = self::movedClasses($markup);
        if (array() === $moved) return $assets;
        $transformer = new CssStylesheetTransformer();
        foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || isset($asset['payload_reference'])) continue;
            $content = $asset['content'];
            if (!self::mentionsAny($content, $moved)) continue;
            $rewritten = $transformer->transformStyleRules($content, static function (string $prelude, string $body) use ($moved): string {
                $arms = CssStylesheetTransformer::splitSelectorList($prelude);
                if (null === $arms) return $prelude . '{' . $body . '}';
                $added = array();
                foreach ($arms as $arm) {
                    $wrapped = self::wrapperArm(trim($arm), $moved);
                    if (null !== $wrapped && !in_array($wrapped, $added, true) && !in_array($wrapped, array_map('trim', $arms), true)) $added[] = $wrapped;
                }
                return (array() === $added ? $prelude : implode(',', array_merge(array_map('trim', $arms), $added))) . '{' . $body . '}';
            });
            if ($rewritten !== $content) $asset = CompiledAssets::withRewrittenTextContent($asset, $rewritten);
        }
        unset($asset);
        return $assets;
    }

    /**
     * Inner tag => classes some emitted dynamic link block carries on its
     * wrapper instead of on that tag.
     *
     * @return array<string,array<string,true>>
     */
    private static function movedClasses(string $markup): array
    {
        $moved = array();
        if (!preg_match_all('/<!--\s*wp:(post-date|post-author-name|post-terms)\s+(\{.*?\})\s*\/?-->/s', $markup, $matches, PREG_SET_ORDER)) return $moved;
        foreach ($matches as [, $name, $json]) {
            $attrs = BlockAttributes::decodeComment('wp:' . $name . ' ' . $json);
            if (!is_array($attrs) || !is_string($attrs['className'] ?? null)) continue;
            if ('post-terms' !== $name && true !== ($attrs['isLink'] ?? false)) continue;
            foreach (preg_split('/\s+/', trim($attrs['className']), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) {
                foreach (self::INNER_ELEMENTS[$name] as $tag) $moved[$tag][$class] = true;
            }
        }
        return $moved;
    }

    /** @param array<string,array<string,true>> $moved */
    private static function mentionsAny(string $css, array $moved): bool
    {
        foreach ($moved as $classes) foreach ($classes as $class => $_) if (str_contains($css, '.' . $class)) return true;
        return false;
    }

    /**
     * The arm with each inner-element compound's moved classes lifted onto a
     * new ancestor compound, or null when no compound names one.
     *
     * @param array<string,array<string,true>> $moved
     */
    private static function wrapperArm(string $arm, array $moved): ?string
    {
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if (!$tokens['supported']) return null;
        $changed = false;
        $out = '';
        foreach ($tokens['compounds'] as $index => $compound) {
            if ($index > 0) $out .= ' ' === $tokens['combinators'][$index - 1] ? ' ' : ' ' . $tokens['combinators'][$index - 1] . ' ';
            $lifted = self::liftClasses($compound, $moved);
            if (null !== $lifted) $changed = true;
            $out .= $lifted ?? $compound;
        }
        return $changed ? $out : null;
    }

    /** @param array<string,array<string,true>> $moved */
    private static function liftClasses(string $compound, array $moved): ?string
    {
        if (!preg_match('/^([a-z]+)(?![\w-])/i', $compound, $type) || str_contains($compound, '\\')) return null;
        $classes = $moved[strtolower($type[1])] ?? array();
        if (array() === $classes) return null;
        $lifted = array();
        $rest = '';
        $depth = 0;
        $length = strlen($compound);
        for ($i = 0; $i < $length; ++$i) {
            $char = $compound[$i];
            if ('(' === $char || '[' === $char) ++$depth;
            elseif (')' === $char || ']' === $char) --$depth;
            elseif (0 === $depth && '.' === $char && preg_match('/\G\.(-?[_a-zA-Z][\w-]*)/', $compound, $match, 0, $i) && isset($classes[$match[1]])) {
                $lifted[] = $match[0];
                $i += strlen($match[0]) - 1;
                continue;
            }
            $rest .= $char;
        }
        return array() === $lifted ? null : implode('', $lifted) . ' ' . $rest;
    }
}
