<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\DocumentVariantIds;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/** Locates sibling alternatives, not responsive islands within an article. */
final class PostDeviceDocuments
{
    public const SLOT_ID_SUFFIX = 'blocksEngineDeviceIdSuffix';

    /** @return list<array{offset:int,length:int,device:string}> */
    public static function roots(BlockMarkupIndex $index): array
    {
        $siblings = array();
        foreach ($index->ranges() as $range) {
            $attrs = PostBlocks::sourceAttributes(substr($index->markup, $range['offset'], $range['length']));
            $attributes = $attrs['metadata']['blocksEngineRuntimeAttributes'] ?? array();
            $classes = (string) ($attrs['className'] ?? '');
            foreach ($attrs['wrappers'] ?? array() as $wrapper) {
                $attributes += $wrapper['attributes'] ?? array();
                $classes .= ' ' . ($wrapper['attributes']['class'] ?? '');
            }
            $device = $attributes[CaptureEvidence::DEVICE_DOCUMENT] ?? null;
            if (null === $device && array_key_exists(CaptureEvidence::DOCUMENT_SCOPE, $attributes)) {
                foreach (preg_split('/\s+/', trim($classes)) ?: array() as $class) {
                    $device = CaptureEvidence::deviceDocumentProfile($class);
                    if (null !== $device) break;
                }
            }
            if (!is_string($device) || '' === $device) continue;
            $parent = $index->parent($range);
            $siblings[$parent['offset'] ?? -1][] = $range + array('device' => $device);
        }
        $bundles = array_values(array_filter($siblings, static fn(array $copies): bool => count($copies) > 1 && count($copies) === count(array_unique(array_column($copies, 'device')))));
        return 1 === count($bundles) ? $bundles[0] : array();
    }

    /**
     * Sibling copies of one article within a single document: one shown only
     * on some devices, beside the one those devices hide. A copy qualifies by
     * holding a block the caller recognizes, such as the article's title.
     * The copy other devices show can again hold a copy for one more device.
     *
     * @param callable(string):bool $holds Whether a block's markup is the one every copy must hold.
     * @return list<array{offset:int,length:int,device:string}> The copy other devices show last, with an empty device.
     */
    public static function articleCopies(BlockMarkupIndex $index, callable $holds): array
    {
        $landmarks = array();
        foreach ($index->ranges() as $range) if ($holds(substr($index->markup, $range['offset'], $range['length']))) $landmarks[] = $range['offset'];
        if (count($landmarks) < 2) return array();
        $siblings = array();
        foreach ($index->ranges() as $range) {
            $end = $range['offset'] + $range['length'];
            if (array() === array_filter($landmarks, static fn(int $offset): bool => $offset > $range['offset'] && $offset < $end)) continue;
            ['only' => $only, 'hide' => $hidden] = self::deviceVisibility(PostBlocks::sourceAttributes(substr($index->markup, $range['offset'], $range['length'])));
            $parent = $index->parent($range)['offset'] ?? -1;
            if (null !== $only) $siblings[$parent]['only'][] = $range + array('device' => $only);
            elseif (array() !== $hidden) $siblings[$parent]['hide'][] = array($range, $hidden);
        }
        $groups = array();
        foreach ($siblings as $copies) {
            if (!isset($copies['only']) || 1 !== count($copies['hide'] ?? array())) continue;
            [$default, $hidden] = $copies['hide'][0];
            $devices = array_column($copies['only'], 'device');
            if (count($devices) !== count(array_unique($devices)) || array() !== array_diff($devices, $hidden)) continue;
            $groups[] = array_merge($copies['only'], array($default + array('device' => '')));
        }
        // A device can also have its copy inside the one other devices hide. Its
        // siblings then stand in for that copy, which is not an article itself.
        $copies = array_shift($groups) ?? array();
        foreach ($groups as $group) {
            $default = $copies[count($copies) - 1];
            foreach ($group as $copy) if ($copy['offset'] < $default['offset'] || $copy['offset'] + $copy['length'] > $default['offset'] + $default['length']) return array();
            $copies = array_merge(array_slice($copies, 0, -1), $group);
        }
        return count($copies) === count(array_unique(array_column($copies, 'device'))) ? $copies : array();
    }

    /**
     * The device a block is shown on alone, or the devices it is hidden on. A
     * layout shell carries the capture's own attributes. The group it becomes
     * ({@see DeviceVariantGroups}) carries core's viewport visibility, or a
     * class for a device the document selects.
     *
     * @param array<string,mixed> $attrs
     * @return array{only:?string,hide:list<string>}
     */
    public static function deviceVisibility(array $attrs): array
    {
        $attributes = $attrs['metadata']['blocksEngineRuntimeAttributes'] ?? array();
        foreach ($attrs['wrappers'] ?? array() as $wrapper) $attributes += $wrapper['attributes'] ?? array();
        $only = $attributes[CaptureEvidence::DEVICE_ONLY] ?? null;
        $hidden = preg_split('/\s+/', (string) ($attributes[CaptureEvidence::DEVICE_HIDE] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        foreach (preg_split('/\s+/', (string) ($attrs['className'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) {
            if (str_starts_with($class, EngineMarker::DEVICE_ONLY_CLASS_PREFIX)) $only ??= substr($class, strlen(EngineMarker::DEVICE_ONLY_CLASS_PREFIX));
            elseif (str_starts_with($class, EngineMarker::DEVICE_HIDE_CLASS_PREFIX)) $hidden[] = substr($class, strlen(EngineMarker::DEVICE_HIDE_CLASS_PREFIX));
        }
        $viewports = array_keys(array_filter((array) ($attrs['metadata']['blockVisibility']['viewport'] ?? array()), static fn(mixed $visible): bool => false === $visible));
        // Hidden on desktop and one more viewport, it shows on the third alone.
        $shown = array_values(array_diff(array('mobile', 'tablet', 'desktop'), $viewports));
        if (1 === count($shown) && 'desktop' !== $shown[0]) $only ??= $shown[0];
        return array('only' => is_string($only) ? $only : null, 'hide' => array_values(array_unique(array_merge($hidden, $viewports))));
    }

    /** Compare only the capture's variant IDs, not arbitrary differences in body markup. */
    public static function bodyIdentity(string $body, string $device): string
    {
        $suffix = DocumentVariantIds::suffixForClass(CaptureEvidence::ATTRIBUTE_PREFIX . $device . '-document');
        if (null === $suffix || '' === $suffix) return $body;
        // Block JSON escapes the hyphen pair to keep comments valid.
        $jsonSuffix = str_replace('--', '\\u002d\\u002d', $suffix);
        if (!str_contains($body, $suffix) && !str_contains($body, $jsonSuffix)) return $body;

        $edits = array();
        foreach (HtmlTagScanner::scan($body, '*') as $tag) {
            if (!str_contains($tag['attributes'], $suffix)) continue;
            // Consume complete attribute values so a quoted example is not an attribute.
            $attrs = preg_replace_callback(
                '~([^\s=]+)(\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s]+)|[^\s=]+~',
                static function (array $match) use ($suffix): string {
                    if (!isset($match[2])) return $match[0];
                    $name = strtolower($match[1]);
                    if (!in_array($name, array('id', 'href', 'class'), true)) return $match[0];
                    $token = $match[3];
                    $quote = '"' === $token[0] || "'" === $token[0] ? $token[0] : '';
                    $value = '' === $quote ? $token : substr($token, 1, -1);
                    return $match[1] . $match[2] . $quote . self::attributeIdentity($name, $value, $suffix) . $quote;
                },
                $tag['attributes'],
            ) ?? $tag['attributes'];
            $end = $tag['offset'] + strlen($tag['tag']) - 1;
            $edits[$end - strlen($tag['attributes'])] = array(strlen($tag['attributes']), $attrs);
        }
        foreach (HtmlTagScanner::scan($body, '#comment') as $comment) {
            $tag = $comment['tag'];
            if ((!str_contains($tag, $jsonSuffix) && !str_contains($tag, $suffix)) || !preg_match('/^<!--\s+wp:\S+\s+(\{.*\})\s*\/?-->$/s', $tag, $block, PREG_OFFSET_CAPTURE)) continue;
            [$json, $offset] = $block[1];
            // Consume JSON string tokens (including escaped quotes) without
            // re-encoding unrelated attributes or normalizing their whitespace.
            $string = '"((?:[^"\\\\]++|\\\\.)*)"';
            $attrs = preg_replace_callback(
                '~' . $string . '(?:(\s*:\s*)' . $string . ')?~s',
                static function (array $match) use ($suffix, $jsonSuffix): string {
                    if (!isset($match[3])) return $match[0];
                    $value = self::attributeIdentity($match[1], $match[3], $jsonSuffix);
                    if ($value === $match[3]) $value = self::attributeIdentity($match[1], $value, $suffix);
                    return '"' . $match[1] . '"' . $match[2] . '"' . $value . '"';
                },
                $json,
            ) ?? $json;
            $edits[$comment['offset'] + $offset] = array(strlen($json), $attrs);
        }
        ksort($edits);
        $identity = '';
        $cursor = 0;
        foreach ($edits as $offset => [$length, $markup]) {
            $identity .= substr($body, $cursor, $offset - $cursor) . $markup;
            $cursor = $offset + $length;
        }
        return $identity . substr($body, $cursor);
    }

    private static function attributeIdentity(string $name, string $value, string $suffix): string
    {
        if (in_array($name, array('class', 'className'), true)) {
            // The editor hook re-expresses the ID itself; authored classes stay literal.
            $pattern = '~(^|\s)(' . preg_quote(EngineMarker::EDITOR_ANCHOR_PREFIX, '~') . '\S+)' . preg_quote($suffix, '~') . '(?=\s|$)~';
            return preg_replace($pattern, '$1$2', $value) ?? $value;
        }
        if (in_array($name, array('href', 'url'), true)) {
            if (!str_starts_with($value, '#') || strlen($value) <= strlen($suffix) + 1) return $value;
        } elseif (!in_array($name, array('id', 'anchor'), true) || strlen($value) <= strlen($suffix)) {
            return $value;
        }
        return str_ends_with($value, $suffix) ? substr($value, 0, -strlen($suffix)) : $value;
    }
}
