<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;

/**
 * Documents that author no styles at all, such as a captured HTML fragment.
 *
 * Such a document renders the browser's defaults. It states no design, so it
 * has no say in the site's defaults, but Global Styles reaches every route
 * and would repaint it. Its own route therefore loads a stylesheet that
 * reverts exactly the root and element values the theme states.
 *
 * WordPress prints Global Styles as author styles, so `revert` in an author
 * stylesheet rolls back past them to the browser's own value. Each rule
 * outranks only the Global Styles rule it answers (`:root :where(body)`,
 * 0,1,0; `h2` and `a:where(…)`, 0,0,1), so a class rule still wins.
 *
 * @internal
 */
final class UnstyledDocuments
{
    /** Properties the restoring stylesheet covers. Not spacing: WordPress itself resets the root margin and padding. */
    public const PROPERTIES = array('color', 'background-color', 'font-family', 'font-size', 'line-height', 'font-weight', 'letter-spacing', 'text-transform', 'font-style');

    /** Values that restate what the browser renders without them: nothing to restore, and the page keeps following an edit. */
    private const BROWSER_VALUES = array('font-family' => 'inherit', 'line-height' => 'normal', 'letter-spacing' => 'normal', 'text-transform' => 'none', 'font-style' => 'normal');

    private const HEADINGS = array('h1', 'h2', 'h3', 'h4', 'h5', 'h6');

    /** The browser's heading sizes at its default 16px text. */
    private const BROWSER_HEADING_SIZES = array('h1' => '32px', 'h2' => '24px', 'h3' => '18.72px', 'h4' => '16px', 'h5' => '13.28px', 'h6' => '10.72px');

    /** `<body>` attributes the browser maps to author-origin declarations, which `revert` would undo. */
    private const PRESENTATIONAL_BODY = '/<body\b[^>]*\s(?:background|bgcolor|text|link|vlink|alink)\s*=/i';

    /**
     * Source paths of the documents that load no stylesheet, not even one
     * the capture is missing, and carry no `<style>`, `style` attribute or
     * presentational body attribute. Empty when no document authors styles:
     * there is then no design to protect them from.
     *
     * @param array<int,array<string,mixed>> $documents
     * @param array<int,array<string,mixed>> $assets
     * @return list<string>
     */
    public static function sources(array $documents, array $assets): array
    {
        $styled = array();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !in_array($asset['source'] ?? null, array('files', 'inline-style'), true)) continue;
            foreach (array('references', 'inline_references') as $key) foreach (is_array($asset[$key] ?? null) ? $asset[$key] : array() as $reference) {
                if (is_string($reference['source_path'] ?? null)) $styled[$reference['source_path']] = true;
            }
            if ('page' === ($asset['compilation']['scope'] ?? null)) $styled[(string) ($asset['compilation']['id'] ?? '')] = true;
        }
        $sources = array();
        foreach ($documents as $document) {
            $source = $document['source_path'] ?? null;
            $html = $document['html'] ?? null;
            // A template surface renders on routes no stylesheet scope names.
            if (!is_string($source) || !is_string($html) || isset($document['template_surface']) || isset($styled[$source]) || self::authorsStyles($html)) continue;
            $sources[] = $source;
        }
        return count($sources) === count($documents) ? array() : $sources;
    }

    private static function authorsStyles(string $html): bool
    {
        if (1 === preg_match('/<style\b|<[a-z][^>]*\sstyle\s*=/i', $html) || 1 === preg_match(self::PRESENTATIONAL_BODY, $html)) return true;
        preg_match_all('/<link\b[^>]*>/i', $html, $links);
        foreach ($links[0] as $link) if (StyleTagScanner::isStylesheetRel(StyleTagScanner::attribute($link, 'rel'))) return true;
        return false;
    }

    /**
     * The stylesheet that restores the browser's values where the theme's
     * root, link and heading styles state another, or '' when none does.
     *
     * @param array<string,mixed> $theme
     */
    public static function restoringCss(array $theme): string
    {
        $styles = is_array($theme['styles'] ?? null) ? $theme['styles'] : array();
        $elements = is_array($styles['elements'] ?? null) ? $styles['elements'] : array();
        $root = self::properties($styles);
        if (self::statesBrowserColors($theme, $styles)) $root = array_values(array_diff($root, array('color', 'background-color')));
        $rules = array('body:not(.be-c-0)' => $root);
        $selectors = array('link' => array('a:where(:not(.wp-element-button))'), 'heading' => self::HEADINGS);
        foreach (self::HEADINGS as $level) $selectors[$level] = array($level);
        foreach ($selectors as $element => $subjects) {
            $values = is_array($elements[$element] ?? null) ? $elements[$element] : array();
            if (isset(self::BROWSER_HEADING_SIZES[$element]) && !isset($styles['typography']['fontSize']) && !isset($elements['heading']['typography']['fontSize'])
                && self::BROWSER_HEADING_SIZES[$element] === self::literalFontSize($theme, $values['typography']['fontSize'] ?? null)) {
                unset($values['typography']['fontSize']);
            }
            $states = array('' => $values) + array_filter($values, static fn(mixed $value, string $key): bool => is_array($value) && str_starts_with($key, ':'), ARRAY_FILTER_USE_BOTH);
            foreach ($states as $state => $value) {
                $selector = implode(',', array_map(static fn(string $subject): string => $subject . $state . ':not(be-t-0)', $subjects));
                $rules[$selector] = self::properties($value);
            }
        }
        $css = '';
        foreach ($rules as $selector => $properties) {
            if (array() !== $properties) $css .= $selector . '{' . implode(';', array_map(static fn(string $property): string => $property . ':revert', $properties)) . "}\n";
        }
        return $css;
    }

    /**
     * A font size with its preset reference resolved.
     *
     * @param array<string,mixed> $theme
     */
    private static function literalFontSize(array $theme, mixed $value): mixed
    {
        if (!is_string($value) || !str_starts_with($value, 'var:preset|font-size|')) return $value;
        return array_column(ArrayField::array($theme['settings']['typography'] ?? array(), 'fontSizes'), 'size', 'slug')[substr($value, strlen('var:preset|font-size|'))] ?? $value;
    }

    /**
     * Whether the root colours are the browser's black on white. They count
     * together: following an edit of one alone could leave text unreadable.
     *
     * @param array<string,mixed> $theme
     * @param array<string,mixed> $styles
     */
    private static function statesBrowserColors(array $theme, array $styles): bool
    {
        $palette = array_column(ArrayField::array($theme['settings']['color'] ?? array(), 'palette'), 'color', 'slug');
        foreach (array('text' => '#000000', 'background' => '#ffffff') as $key => $browser) {
            $value = $styles['color'][$key] ?? null;
            if (is_string($value) && str_starts_with($value, 'var:preset|color|')) $value = $palette[substr($value, strlen('var:preset|color|'))] ?? $value;
            if (is_string($value) && '' !== $value && $browser !== CssColor::hex($value)) return false;
        }
        return true;
    }

    /**
     * The CSS properties a theme.json style node states with a value of its own.
     *
     * @param array<string,mixed> $node
     * @return list<string>
     */
    private static function properties(array $node): array
    {
        $stated = static fn(mixed $value): bool => is_string($value) && '' !== $value;
        $properties = array();
        if ($stated($node['color']['text'] ?? null)) $properties[] = 'color';
        if ($stated($node['color']['background'] ?? null)) $properties[] = 'background-color';
        foreach (is_array($node['typography'] ?? null) ? $node['typography'] : array() as $key => $value) {
            $property = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', (string) $key));
            if ($stated($value) && $value !== (self::BROWSER_VALUES[$property] ?? null)) $properties[] = $property;
        }
        return array_values(array_intersect(self::PROPERTIES, $properties));
    }

    /**
     * The restoring stylesheet as a compiled asset, or null without one.
     *
     * @param array<string,mixed> $theme
     * @return array<string,mixed>|null
     */
    public static function asset(array $theme): ?array
    {
        $css = self::restoringCss($theme);
        if ('' === $css) return null;
        $hash = hash('sha256', $css);
        $path = 'assets/css/engine-support-unstyled-' . substr($hash, 0, 16) . '.css';
        return array('source' => 'engine-support', 'path' => $path, 'target_path' => $path, 'kind' => 'css', 'role' => 'stylesheet', 'stylesheet_placement' => 'after-author', 'stylesheet_target' => 'both', 'mime_type' => 'text/css', 'media_type' => 'text/css', 'bytes' => strlen($css), 'encoding' => 'utf-8', 'binary' => false, 'content' => $css, 'hash' => $hash, 'source_hash' => $hash);
    }
}
