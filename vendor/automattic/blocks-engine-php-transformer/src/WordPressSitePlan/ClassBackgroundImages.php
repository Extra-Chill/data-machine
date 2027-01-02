<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;

/**
 * The pictures a site's stylesheets paint through one class. A site builder
 * gives each post's thumbnail a class of its own, so the class is the only
 * place the card states which picture it shows.
 */
final class ClassBackgroundImages
{
    /**
     * Class name to asset token. A class painted with several pictures, or
     * with a picture under a visible gradient, names no single picture.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<string,string>
     */
    public static function collect(array $assets, AssetReferenceCanonicalizer $references): array
    {
        $images = array();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || !str_contains($asset['content'], 'url(')) continue;
            $origins = array_merge(array((string) ($asset['source_path'] ?? '')), array_column($asset['stylesheet_instances'] ?? array(), 'source_path'));
            self::read($asset['content'], $origins, $references, $images);
        }
        return array_map(static fn(array $tokens): string => (string) array_key_first($tokens), array_filter($images, static fn(array $tokens): bool => 1 === count($tokens) && !isset($tokens[''])));
    }

    /**
     * @param array<int,string> $origins
     * @param array<string,array<string,true>> $images
     */
    private static function read(string $css, array $origins, AssetReferenceCanonicalizer $references, array &$images): void
    {
        foreach ((new CssRuleTree($css))->rules() as ['start' => $start, 'boundary' => $boundary, 'end' => $end]) {
            if ('{' !== $css[$boundary]) continue;
            $body = substr($css, $boundary + 1, $end - $boundary - 1);
            if (!str_contains($body, 'url(')) continue;
            $prelude = trim((string) preg_replace('~/\*.*?\*/~s', '', substr($css, $start, $boundary - $start)));
            if (str_starts_with($prelude, '@')) {
                if (1 === preg_match('/^@(?:media|supports|layer|container)\b/i', $prelude)) self::read($body, $origins, $references, $images);
                continue;
            }
            $token = null;
            foreach (CssRuleAnalyzer::declarationList($body) as ['name' => $name, 'value' => $value]) {
                if (in_array($name, array('background', 'background-image'), true)) $token = self::picture($references->cssFromOrigins($value, $origins));
            }
            if (null === $token) continue;
            foreach (CssValueSplitter::splitTopLevel($prelude, array(',')) as $selector) {
                if (1 === preg_match('/(?:^|[\s>])\.([A-Za-z_][\w-]*)$/', trim($selector), $match)) $images[$match[1]][$token] = true;
            }
        }
    }

    /** The one asset a background value shows; '' when it shows more than that asset, null when it has no picture. */
    private static function picture(string $value): ?string
    {
        if (!str_contains($value, 'url(')) return null;
        $prefix = preg_quote(WordPressSitePlan::TOKEN_PREFIX, '/');
        if (1 !== preg_match_all('/url\(\s*["\']?([^"\')]*)["\']?\s*\)/i', $value, $urls) || 1 !== preg_match('/^' . $prefix . '(asset-[0-9a-f]{16})\}\}$/', trim($urls[1][0]), $asset)) return '';
        // A gradient whose every stop is transparent paints nothing.
        $rest = str_replace($urls[0][0], '', $value);
        $rest = preg_replace('/color-mix\(in srgb,\s*(?:var\([^()]*\)|[^,()]+)\s+0%,\s*transparent\)|rgba\([^()]*,\s*0(?:\.0+)?\)|\btransparent\b/i', '', $rest) ?? $rest;
        return 1 === preg_match('/gradient\([^()]*(?:\(|#|\b(?!to\b|top\b|bottom\b|left\b|right\b|center\b|circle\b|ellipse\b|at\b|deg\b|px\b)[a-z]{3,}\b)/i', $rest) ? '' : $asset[1];
    }
}
