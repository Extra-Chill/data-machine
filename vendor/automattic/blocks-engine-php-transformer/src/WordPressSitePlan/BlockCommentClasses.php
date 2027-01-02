<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;

/** Class lists in block JSON, including nested layout-shell wrapper attributes. */
final class BlockCommentClasses
{
    private const COMMENT = '/<!--\s+wp:[a-z0-9\/-]+\s+\{.*?\}\s+\/?-->/s';

    private const CLASS_VALUE = '/"(className|class)"\s*:\s*("(?:[^"\\\\]|\\\\.)*")/s';

    private const JSON_STRING = '/"(?:[^"\\\\]|\\\\.)*"/s';

    private const ELEMENT_CLASS = '/(<[a-zA-Z][^>]*?\sclass=")([^"]*)"/';

    /** @return list<string> */
    public static function values(string $markup): array
    {
        $values = array();
        self::rewrite($markup, static function (string $value) use (&$values): string {
            $values[] = $value;
            return $value;
        });
        return $values;
    }

    /**
     * Class lists of elements held as HTML inside block attribute strings,
     * such as a navigation link's rich `label`. JSON escapes their quotes,
     * so a scan of the serialized markup does not see these elements.
     *
     * @return list<string>
     */
    public static function attributeHtmlValues(string $markup): array
    {
        $values = array();
        self::rewriteAttributeHtml($markup, static function (string $value) use (&$values): string {
            $values[] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5);
            return $value;
        });
        return $values;
    }

    /**
     * `$markup` with each class list attributeHtmlValues() reads rewritten.
     * Only an attribute string that changes is encoded again.
     *
     * @param callable(string):string $rewrite
     */
    public static function rewriteAttributeHtml(string $markup, callable $rewrite): string
    {
        return preg_replace_callback(self::COMMENT, static function (array $comment) use ($rewrite): string {
            if (!str_contains($comment[0], 'class=')) return $comment[0];
            return preg_replace_callback(self::JSON_STRING, static function (array $match) use ($rewrite): string {
                if (!str_contains($match[0], 'class=')) return $match[0];
                $value = json_decode($match[0]);
                if (!is_string($value)) return $match[0];
                $changed = preg_replace_callback(self::ELEMENT_CLASS, static fn (array $element): string => $element[1] . $rewrite($element[2]) . '"', $value) ?? $value;
                return $changed === $value ? $match[0] : BlockAttributes::escapeJson((string) json_encode($changed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            }, $comment[0]) ?? $comment[0];
        }, $markup) ?? $markup;
    }

    /** @param callable(string):string $rewrite */
    public static function rewrite(string $markup, callable $rewrite): string
    {
        return preg_replace_callback(self::COMMENT, static function (array $comment) use ($rewrite): string {
            return preg_replace_callback(self::CLASS_VALUE, static function (array $match) use ($rewrite): string {
                $value = json_decode($match[2]);
                if (!is_string($value)) return $match[0];
                $changed = $rewrite($value);
                if ($changed === $value) return $match[0];
                if ('className' === $match[1] && '' === $changed && '' !== trim($value)) return '"className":null';
                $json = BlockAttributes::escapeJson((string) json_encode($changed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                return substr($match[0], 0, -strlen($match[2])) . $json;
            }, $comment[0]) ?? $comment[0];
        }, $markup) ?? $markup;
    }
}
