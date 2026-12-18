<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontFamily;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;

/**
 * The root values each document authors on its own `body`, and the
 * documents that load each authoring stylesheet.
 *
 * WordPress prints root Global Styles as `:root :where(body){…}` (0,1,0)
 * after the theme stylesheets, so an author `body{…}` rule (0,0,1) loses to
 * it. A document that renders a different root value than the site default
 * keeps rendering it only when its own body declarations are raised above
 * that rule (PresetThemeStyles::yieldDefaults()). Raising is sound only for
 * declarations no default-rendering document loads, and only when the
 * document renders exactly what those declarations say: a class rule on
 * `<body>` that beats them today would lose to the raised copy.
 *
 * Only unconditional, unlayered, normal-importance declarations of a bare
 * `body` selector count; anything else keeps the root value unprojected.
 *
 * The link element works the same way under the `link_color` key: a bare
 * `a{color}` rule states what every unclassed link renders, Global Styles
 * prints `elements.link` as `a:where(:not(.wp-element-button))`, and a
 * dissenting document's own bare link colour is raised to `a:not(be-t-0)`
 * (0,0,2). That stays below a class rule (`.button{color:white}`) that
 * beats it today; a document with an equal-weight colour rule (`p a{…}`)
 * the raised copy could newly outrank cannot own its link colour.
 *
 * @internal
 */
final class RootStyleOwnership
{
    /**
     * The engine-role exclusion control projection appends to a link arm
     * (`a:not(:where(.blocks-engine-role-control))`).
     */
    public const ROLE_EXCLUSION = ':not\(:where\(\.blocks-engine-role-[a-z]+(?:\s*,\s*\.blocks-engine-role-[a-z]+)*\)\)';

    /** Root usage keys each bare link property sets. */
    private const LINK_PROPERTY_KEYS = array('color' => array('link_color'));

    /** Root usage keys each body property sets. */
    private const PROPERTY_KEYS = array(
        'background' => array('background'),
        'background-color' => array('background'),
        'color' => array('color'),
        'font-family' => array('font_family'),
        'font-size' => array('font_size'),
        'line-height' => array('line_height'),
        'font' => array('font_family', 'font_size', 'line_height'),
    );

    /**
     * Each document's own body declarations of root values and its own bare
     * link colour, normalized like its root usage (DesignSystem::dominantRoot()),
     * with the documents that load the declaring stylesheet.
     *
     * @param array<int,array<string,mixed>> $assets Compiled stylesheet rows.
     * @param array<string,array<string,mixed>> $usageBySource
     * @return array<string,list<array{key:string,value:string,loaders:list<string>,outranked?:bool}>>
     */
    public static function collect(array $assets, array $usageBySource): array
    {
        $owned = array();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || !StylesheetActivation::active($asset) || '' !== ($asset['stylesheet_activation']['title'] ?? '')) continue;
            $loaders = array();
            $unconditional = array();
            foreach (array_merge(is_array($asset['references'] ?? null) ? $asset['references'] : array(), is_array($asset['inline_references'] ?? null) ? $asset['inline_references'] : array()) as $reference) {
                if (!is_array($reference) || !is_string($reference['source_path'] ?? null)) continue;
                $loaders[$reference['source_path']] = true;
                $media = strtolower(trim((string) ($reference['media'] ?? '')));
                if (('' === $media || 'all' === $media) && !isset($unconditional[$reference['source_path']])) $unconditional[$reference['source_path']] = true;
                elseif ('' !== $media && 'all' !== $media) $unconditional[$reference['source_path']] = false;
            }
            $media = strtolower(trim((string) ($asset['media'] ?? '')));
            if (array() === $loaders || ('' !== $media && 'all' !== $media)) continue;
            $declarations = self::bodyDeclarations($asset['content']);
            [$links, $outranked] = self::linkDeclarations($asset['content']);
            if (array() === $declarations && array() === $links && !$outranked) continue;
            $loaders = array_keys($loaders);
            sort($loaders, SORT_STRING);
            foreach ($unconditional as $source => $applies) {
                if (!$applies || !isset($usageBySource[$source])) continue;
                foreach ($declarations as [$property, $value]) {
                    foreach (self::normalized($property, $value, $usageBySource[$source]) as $key => $normalized) {
                        $owned[$source][] = array('key' => $key, 'value' => $normalized, 'loaders' => $loaders);
                    }
                }
                // Route-gated arms state the stylesheet's link colour only
                // when they share one value and together reach every route.
                if (array() !== $links) {
                    $values = array_unique(array_map(static fn(array $link): string => self::linkColor($link['value'], $usageBySource[$source]), $links));
                    $value = 1 === count($values) && DocumentRootContext::gatesCoverEveryRoute(array_column($links, 'gate')) ? (string) reset($values) : '';
                    $owned[$source][] = array('key' => 'link_color', 'value' => $value, 'loaders' => $loaders);
                }
                // A rule the raised link copy would newly outrank makes this
                // document unable to own its link colour, whoever loads it.
                if ($outranked) $owned[$source][] = array('key' => 'link_color', 'value' => '', 'loaders' => array((string) $source), 'outranked' => true);
            }
        }
        return $owned;
    }

    /**
     * The bare link colour each document renders, from its own collected
     * declarations (collect()): one value every loaded stylesheet agrees on,
     * else an empty string, which matches nothing.
     *
     * @param array<string,list<array{key:string,value:string,loaders:list<string>,outranked?:bool}>> $owned
     * @return array<string,string>
     */
    public static function linkColors(array $owned): array
    {
        $colors = array();
        foreach ($owned as $source => $declarations) {
            $values = array();
            foreach ($declarations as $declaration) if ('link_color' === $declaration['key'] && true !== ($declaration['outranked'] ?? false)) $values[$declaration['value']] = true;
            if (array() !== $values) $colors[(string) $source] = 1 === count($values) ? (string) array_key_first($values) : '';
        }
        return $colors;
    }

    /**
     * Whether a selector arm states the link element default: a bare `a`,
     * also with the engine-role exclusion control projection appends or the
     * zero-weight route gate route-variant scoping puts in front of it.
     */
    public static function isLinkArm(string $selector): bool
    {
        $selector = DocumentRootContext::routeGate($selector)['selector'] ?? $selector;
        return 1 === preg_match('/^a(?:' . self::ROLE_EXCLUSION . ')?$/i', trim($selector));
    }

    /**
     * Root keys a raised body declaration of `$property` sets.
     *
     * @return list<string>
     */
    public static function keys(string $property, string $subject = 'body'): array
    {
        return ('a' === $subject ? self::LINK_PROPERTY_KEYS : self::PROPERTY_KEYS)[strtolower($property)] ?? array();
    }

    /**
     * Normal-importance colours of unconditional link arms (isLinkArm()),
     * with each arm's route gate, and whether the stylesheet has a colour
     * rule the raised link copy (0,0,2) could newly outrank: another arm of
     * that weight whose subject can be a link (`p a`, `nav a`), or one this
     * reading cannot weigh.
     *
     * @return array{0:list<array{value:string,gate:array{negated:bool,classes:list<string>,selector:string}|null}>,1:bool}
     */
    private static function linkDeclarations(string $css): array
    {
        $links = array();
        $outranked = false;
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body, array $ancestors) use (&$links, &$outranked): void {
            if (str_contains($body, '{')) return;
            $colors = array_values(array_filter(CssRuleAnalyzer::declarationList($body), static fn(array $declaration): bool => in_array($declaration['name'], array('color', 'all'), true) && 1 !== preg_match('/!\s*important\s*$/i', $declaration['value'])));
            if (array() === $colors) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                if (self::isLinkArm($selector)) {
                    if (array() !== $ancestors) continue;
                    // An `all` reset leaves no single stated colour.
                    foreach ($colors as $declaration) $links[] = array('value' => 'color' === $declaration['name'] ? $declaration['value'] : '', 'gate' => DocumentRootContext::routeGate($selector));
                    continue;
                }
                if (str_contains($selector, '::')) continue;
                $parsed = CssSelectorMatcher::parse(trim($selector));
                if (!($parsed['supported'] ?? false)) { $outranked = true; continue; }
                $weight = CssSelectorMatcher::specificityCounts($parsed);
                if (0 !== $weight['ids'] || 0 !== $weight['classes'] || 2 !== $weight['types']) continue;
                $subject = CssSelectorTokenizer::tokenize(trim($selector))['rightmost_compound'];
                if (1 !== preg_match('/^([a-z][a-z0-9-]*)/i', $subject, $type) || 'a' === strtolower($type[1])) $outranked = true;
            }
        });
        return array($links, $outranked);
    }

    /**
     * A link colour in comparable form: an opaque colour's hex, `inherit`
     * for the keywords that render the parent colour; otherwise an empty
     * string, which matches nothing.
     *
     * @param array<string,mixed> $usage
     */
    private static function linkColor(string $value, array $usage): string
    {
        $value = strtolower(trim(self::resolve($value, is_array($usage['root_design_tokens'] ?? null) ? $usage['root_design_tokens'] : array())));
        if (in_array($value, array('inherit', 'currentcolor'), true)) return 'inherit';
        return CssColor::opaque($value) ? (string) CssColor::hex($value) : '';
    }

    /**
     * Normal-importance root declarations of unconditional bare `body` rules.
     *
     * @return list<array{0:string,1:string}>
     */
    private static function bodyDeclarations(string $css): array
    {
        $declarations = array();
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body, array $ancestors) use (&$declarations): void {
            if (array() !== $ancestors || str_contains($body, '{')) return;
            $bare = false;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) $bare = $bare || 'body' === strtolower(trim($selector));
            if (!$bare) return;
            foreach (CssRuleAnalyzer::declarationList($body) as ['name' => $name, 'value' => $value]) {
                if (!isset(self::PROPERTY_KEYS[$name]) || 1 === preg_match('/!\s*important\s*$/i', $value)) continue;
                $declarations[] = array($name, $value);
            }
        });
        return $declarations;
    }

    /**
     * The root values a declaration sets, in root usage form. A value that
     * cannot be resolved maps to an empty string, which matches nothing.
     *
     * @param array<string,mixed> $usage
     * @return array<string,string>
     */
    private static function normalized(string $property, string $value, array $usage): array
    {
        $value = self::resolve($value, is_array($usage['root_design_tokens'] ?? null) ? $usage['root_design_tokens'] : array());
        $rootPx = isset($usage['root_font_size_px']) ? (float) $usage['root_font_size_px'] : 16.0;
        if ('font' === $property) {
            $expanded = str_contains($value, 'var(') ? array() : CssFontShorthand::expand($value);
            return array(
                'font_family' => self::family($expanded['font-family'] ?? ''),
                'font_size' => self::size($expanded['font-size'] ?? '', $rootPx),
                'line_height' => strtolower(trim($expanded['line-height'] ?? '')),
            );
        }
        return match ($property) {
            'background', 'background-color' => array('background' => (string) (CssColor::opaque($value) ? CssColor::hex($value) : '')),
            'color' => array('color' => (string) (CssColor::opaque($value) ? CssColor::hex($value) : '')),
            'font-family' => array('font_family' => self::family($value)),
            'font-size' => array('font_size' => self::size($value, $rootPx)),
            default => array('line_height' => str_contains($value, 'var(') ? '' : strtolower(trim($value))),
        };
    }

    /** A font stack's names, lowercased, in usage-comparable form. */
    public static function family(string $stack): string
    {
        if ('' === trim($stack) || str_contains($stack, 'var(')) return '';
        return strtolower(implode(',', array_map(static fn(string $name): string => (string) preg_replace('/\s+/', ' ', $name), CssFontFamily::names($stack))));
    }

    private static function size(string $value, float $rootPx): string
    {
        $px = '' === $value || str_contains($value, 'var(') ? null : CssLength::toPx($value, $rootPx);
        return null === $px || $px <= 0 ? '' : CssLength::format($px);
    }

    /**
     * Substitutes root custom properties (`var(--x)`, `var(--x, fallback)`).
     *
     * @param array<string,mixed> $tokens
     */
    private static function resolve(string $value, array $tokens): string
    {
        for ($pass = 0; $pass < 8 && str_contains($value, 'var('); $pass++) {
            $next = preg_replace_callback('/var\(\s*(--[A-Za-z0-9_-]+)\s*(?:,\s*([^()]*))?\)/', static function (array $match) use ($tokens): string {
                if (is_string($tokens[$match[1]] ?? null)) return $tokens[$match[1]];
                return isset($match[2]) && '' !== trim($match[2]) ? trim($match[2]) : $match[0];
            }, $value);
            if (null === $next || $next === $value) break;
            $value = $next;
        }
        return $value;
    }
}
