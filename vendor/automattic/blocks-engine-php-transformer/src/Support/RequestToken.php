<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

/**
 * Hidden form values a server or a script issues anew for every page view:
 * anti-forgery tokens, nonces and captcha responses.
 *
 * Two captures of one form never carry the same value, and a captured value is
 * spent, so it says nothing about which form it is. Both the control's name and
 * the value's shape must say so: a hidden product id, a view name or a readable
 * campaign code is authored and stays significant.
 */
final class RequestToken
{
    /** Names that only ever hold a per-request value. */
    private const REQUEST_NAME = '/csrf|xsrf|nonce|captcha|authenticity|verification_?token|forgery/i';

    public static function isTokenValue(string $type, string $name, string $value): bool
    {
        if ('hidden' !== strtolower(trim($type))) return false;
        $request = 1 === preg_match(self::REQUEST_NAME, $name);
        // `token` alone also names durable keys, so it needs a longer value.
        if (!$request && 1 !== preg_match('/token/i', $name)) return false;
        // A script fills some tokens only after the page has loaded.
        if ('' === $value) return true;
        return 1 === preg_match('~^[A-Za-z0-9+/_=.:|-]{' . ($request ? 8 : 32) . ',}$~D', $value)
            && 1 === preg_match('/[0-9]/', $value) && 1 === preg_match('/[A-Za-z]/', $value);
    }

    /**
     * Drop the issued value from one control's facts, wherever they restate it.
     *
     * @param array<array-key,mixed> $control
     * @return array<array-key,mixed>
     */
    public static function withoutControlValue(array $control): array
    {
        if (!is_string($control['type'] ?? null) || !is_string($control['name'] ?? null)) return $control;
        $value = $control['value'] ?? '';
        if (!is_string($value) || !self::isTokenValue($control['type'], $control['name'], $value)) return $control;
        unset($control['value'], $control['initialValue']);
        if (is_array($control['native_state'] ?? null)) unset($control['native_state']['value'], $control['native_state']['defaultValue']);
        return $control;
    }

    /** Drop issued values from the hidden inputs of block markup, for comparison only. */
    public static function withoutMarkupValues(string $markup): string
    {
        if (1 !== preg_match('/hidden/i', $markup)) return $markup;
        $markup = preg_replace_callback('/<!--\s*wp:(\S+\/authored-input)\s+(\{.*?\})\s*(\/?)-->/s', static function (array $match): string {
            $attrs = json_decode($match[2], true);
            if (!is_array($attrs)) return $match[0];
            $kept = self::withoutControlValue($attrs);
            return $kept === $attrs ? $match[0] : '<!-- wp:' . $match[1] . ' ' . BlockAttributes::encode($kept) . ' ' . $match[3] . '-->';
        }, $markup) ?? $markup;
        return preg_replace_callback('/<input\b(?:[^<>"\']++|"[^"]*"|\'[^\']*\')*>/i', static function (array $match): string {
            $attrs = HtmlTagScanner::attributes($match[0]);
            if (!self::isTokenValue((string) ($attrs['type'] ?? ''), (string) ($attrs['name'] ?? ''), (string) ($attrs['value'] ?? ''))) return $match[0];
            return preg_replace('/\svalue\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $match[0]) ?? $match[0];
        }, $markup) ?? $markup;
    }
}
