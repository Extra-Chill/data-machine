<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/** Reads and rewrites the serialized HTML used by preset binding. @internal */
final class PresetMarkup
{
    /**
     * A tag's attributes by lower-case name, decoded; null when the
     * attribute text is not plain double-quoted `name="value"` pairs.
     *
     * @return array<string,string>|null
     */
    public static function tagAttributes(string $text): ?array
    {
        $text = rtrim($text, " \t\n\r/");
        if (false === preg_match_all('/\s+([a-zA-Z_:][-a-zA-Z0-9_:.]*)="([^"]*)"/', $text, $matches, PREG_SET_ORDER)) return null;
        if (implode('', array_column($matches, 0)) !== $text) return null;
        $attributes = array();
        foreach ($matches as $match) $attributes[strtolower($match[1])] = html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $attributes;
    }

    public static function attribute(string $html, string $name): ?string
    {
        if (1 !== preg_match('/\s' . $name . '="([^"]*)"/i', $html, $match)) return null;
        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function withAttribute(string $html, string $name, ?string $value): string
    {
        $pattern = '/\s' . $name . '="[^"]*"/i';
        if (null === $value) return (string) preg_replace($pattern, '', $html, 1);
        $encoded = ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
        if (1 === preg_match($pattern, $html)) return (string) preg_replace_callback($pattern, static fn(): string => $encoded, $html, 1);
        // Core's block wrappers write `class` before `style`.
        return (string) preg_replace_callback('/\s*\/?>$/', static fn(array $end): string => $encoded . $end[0], $html, 1);
    }

    /** Drop style groups the rewrite emptied, as core's serializer would never emit them. */
    public static function prune(\stdClass $attributes): void
    {
        if (isset($attributes->style->spacing->padding) && $attributes->style->spacing->padding instanceof \stdClass && array() === get_object_vars($attributes->style->spacing->padding)) unset($attributes->style->spacing->padding);
        foreach (array('color', 'typography', 'spacing', 'border') as $group) {
            if (isset($attributes->style->{$group}) && $attributes->style->{$group} instanceof \stdClass && array() === get_object_vars($attributes->style->{$group})) unset($attributes->style->{$group});
        }
        if (array() === get_object_vars($attributes->style)) unset($attributes->style);
    }
}
