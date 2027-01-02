<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\CssUrlRewriter;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssImport;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlMarkupParser;

/** The integrity backstop for browser references a site plan publishes. */
final class LocalBrowserReferences
{
    private const ENTITIES = ENT_QUOTES | ENT_HTML5;
    private const URL_FIELDS = array('url', 'src', 'href', 'poster', 'action', 'srcset');

    private static function isRouteLink(array $attributes): bool
    {
        $relations = preg_split('/\s+/', strtolower(trim($attributes['rel'] ?? ''))) ?: array();
        return array() !== $relations && array() === array_diff($relations, array('canonical', 'alternate', 'next', 'prev', 'author', 'license', 'help')) && !isset($attributes['as']) && !in_array(strtolower($attributes['type'] ?? ''), array('text/css', 'text/javascript'), true);
    }

    public static function isVerbatimWrite(string $kind, string $targetPath): bool
    {
        return 'theme_asset' === $kind && 1 === preg_match('/\.(?:m?js|cjs|json)$/i', $targetPath);
    }

    public static function assertNoneInWrite(string $targetPath, string $payload, string $sourcePath, ?callable $report = null): void
    {
        self::write($targetPath, $payload, $sourcePath, $report, false);
    }

    /** The same walk as validation, with the reporter returning a replacement URL or null to remove it. */
    public static function recoverWrite(string $targetPath, string $payload, string $sourcePath, callable $report): string
    {
        return self::write($targetPath, $payload, $sourcePath, $report, true);
    }

    private static function write(string $targetPath, string $payload, string $sourcePath, ?callable $report, bool $recover): string
    {
        $target = strtolower($targetPath);
        if (str_ends_with($target, '.php')) {
            // Generated PHP carries markup in var_export() literals. Map edits
            // back to the original bytes instead of re-escaping the whole file.
            [$markup, $ranges] = self::decoded($payload, '~\\\\[\\\\\']~', static fn(string $pair): string => $pair[1], $recover);
            $edits = self::walk($markup, $sourcePath, 'write:php', $report, $recover);
            return self::patch($payload, self::mapEdits($edits, $ranges, static fn(string $value): string => strtr($value, array('\\' => '\\\\', "'" => "\\'"))));
        }
        $decoded = str_ends_with($target, '.json') ? json_decode($payload, true) : null;
        if (is_array($decoded)) {
            $changed = false;
            $rewrite = static function (mixed $value) use (&$rewrite, $sourcePath, $report, $recover, &$changed): mixed {
                if (is_array($value)) {
                    foreach ($value as $key => $child) $value[$key] = $rewrite($child);
                } elseif (is_string($value) && str_contains($value, '<')) {
                    $markup = self::patch($value, self::walk($value, $sourcePath, 'write:json', $report, $recover));
                    $changed = $changed || $markup !== $value;
                    return $markup;
                }
                return $value;
            };
            $decoded = $rewrite($decoded);
            $rewrite = null;
            return $changed ? self::patchJson($payload, $decoded, false) : $payload;
        }
        $css = str_ends_with($target, '.css');
        $markup = $css ? '<style>' . $payload . '</style>' : $payload;
        $edits = self::walk($markup, $sourcePath, 'write', $report, $recover);
        if (!$edits) return $payload;
        $markup = self::patch($markup, $edits);
        return $css ? substr($markup, 7, -8) : $markup;
    }

    public static function assertNone(string $content, string $sourcePath = '', string $context = 'markup', ?callable $report = null): void
    {
        self::walk($content, $sourcePath, $context, $report, false);
    }

    public static function recover(string $content, string $sourcePath, callable $report, ?array &$edits = null): string
    {
        $edits = self::walk($content, $sourcePath, 'markup', $report, true);
        return self::patch($content, $edits);
    }

    /** @return list<array{int,int,string}> Byte edits; empty for clean content. */
    private static function walk(string $content, string $sourcePath, string $context, ?callable $report, bool $recover): array
    {
        $reference = static function (string $candidate, string $attribute, string $element, bool $documentLink = false) use ($sourcePath, $context, $report, $recover): ?string {
            $url = preg_split('/\s+/', trim(html_entity_decode($candidate, self::ENTITIES, 'UTF-8')), 2)[0] ?? '';
            $route = str_starts_with($url, '/') && (str_starts_with($attribute, 'json:route_') || RouteLinks::isNavigationAttribute($element, $attribute) || ('href' === $attribute && $documentLink));
            if ('' === $url || str_starts_with($url, WordPressSitePlan::TOKEN_PREFIX) || $route || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|#|\?)~i', $url)) return $candidate;
            if (null !== $report) {
                $replacement = $report($url, $attribute, $element);
                return $recover ? $replacement : $candidate;
            }
            throw new ValidationException(sprintf('WordPress site plan contains unresolved local browser reference %s.', $url), array('source_path' => $sourcePath, 'document_kind' => $context, 'declaration_kind' => 'browser_reference', 'declaration_index' => 0, 'reason' => 'unresolved_local_browser_reference', 'fields' => array('context' => $context, 'attribute' => $attribute, 'value' => $url)));
        };
        $edits = array();
        foreach (HtmlMarkupParser::scan($content, $recover) as $node) {
            if ('tag' === $node['kind']) foreach ($node['attributes'] as $name => $value) {
                if (!in_array($name, array(CaptureEvidence::GALLERY_SEQUENCE, 'style', 'srcset', 'action', 'xlink:href', 'src', 'href', 'poster'), true)) continue;
                $element = $node['name'];
                $replace = static fn(string $url): ?string => $reference($url, $name, $element, 'link' === $element && self::isRouteLink($node['attributes']));
                $rewrite = match ($name) {
                    CaptureEvidence::GALLERY_SEQUENCE => static fn(string $value): ?string => self::gallery($value, $replace),
                    'style' => static fn(string $value): string => self::css($value, 'style_attribute', $element, $reference, $recover),
                    'srcset' => static fn(string $value): ?string => self::srcset($value, $replace, true),
                    'action' => 'form' === $element ? $replace : null,
                    'xlink:href', 'src', 'href', 'poster' => $replace,
                    default => null,
                };
                if (null === $rewrite) continue;
                $replacement = $rewrite($value);
                if (!$recover || $value === $replacement) continue;
                $ranges = $node['attribute_ranges'][$name] ?? array();
                if (!$ranges) continue;
                [$start, $length, $valueStart, $quote, $valueLength] = $ranges[0];
                if (null === $replacement && 1 === count($ranges)) {
                    $end = $start + $length;
                    while ($start > 0 && ctype_space($content[$start - 1])) --$start;
                    $edits[] = array($start, $end - $start, '');
                    continue;
                }
                // An empty first value keeps a shadowed duplicate from taking effect.
                $replacement ??= '';
                if (!in_array($name, array('style', 'srcset', CaptureEvidence::GALLERY_SEQUENCE), true)) $replacement = htmlspecialchars($replacement, self::ENTITIES, 'UTF-8');
                if ('' === $quote) $replacement = '"' . $replacement . '"';
                $edits[] = array($valueStart, $valueLength, $replacement);
            } elseif ('style' === $node['kind']) {
                $css = self::css($node['css'], 'style_block', 'style', $reference, $recover);
                if ($css !== $node['css']) $edits[] = array($node['offset'], strlen($node['css']), $css);
            } elseif ('comment' === $node['kind'] && preg_match('~^\s*wp:([^\s{]*)~i', $node['content'], $block)) {
                $comment = self::comment($node['content'], strtolower($block[1]) ?: 'block comment', $sourcePath, $context, $report, $reference, $recover);
                if ($comment !== $node['content']) $edits[] = array($node['offset'], strlen($node['content']), $comment);
            }
        }
        return $edits;
    }

    private static function srcset(string $value, callable $replace, bool $html = false): ?string
    {
        $edits = array();
        $kept = false;
        $previousEnd = 0;
        foreach (SrcsetParser::candidates($value) as [$candidate, , $start, $end]) {
            $url = $replace($candidate);
            if (null === $url) {
                $edits[] = array($previousEnd, $end - $previousEnd, '');
            } else {
                $kept = true;
                if ($url !== $candidate) $edits[] = array($start, strlen($candidate), $html ? htmlspecialchars($url, self::ENTITIES, 'UTF-8') : $url);
            }
            $previousEnd = $end;
        }
        if (!$edits) return $value;
        if (!$kept) return null;
        // A trailing comma is an allowed candidate separator, but is no
        // longer needed if recovery removed all candidates after it.
        $last = end($edits);
        $updated = self::patch($value, $edits);
        return '' === $last[2] && $last[0] + $last[1] === $previousEnd ? rtrim($updated, ", \t\n\r\f") : $updated;
    }

    private static function gallery(string $value, callable $replace): string
    {
        $removed = false;
        $urls = array();
        $updated = AssetReferenceCanonicalizer::gallerySequence($value, static function (string $url) use ($replace, &$removed, &$urls): string {
            $result = $replace($url);
            if (null === $result) $removed = true;
            else $urls[] = $result;
            return $result ?? '';
        });
        return !$removed ? $updated : htmlspecialchars(json_encode($urls, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), self::ENTITIES, 'UTF-8');
    }

    private static function comment(string $comment, string $block, string $sourcePath, string $context, ?callable $report, callable $reference, bool $recover): string
    {
        $route = in_array($block, WordPressSitePlan::ROUTE_URL_BLOCKS, true);
        $replace = static function (string $value, string $name) use ($route, $block, $reference): ?string {
            $field = ($route && 'url' === $name) || in_array($name, array('href', 'action'), true) ? 'route_' . $name : $name;
            $visit = static fn(string $url): ?string => $reference($url, 'json:' . $field, $block);
            return 'srcset' === $name ? self::srcset($value, $visit) : $visit($value);
        };
        if (preg_match('~^\s*wp:[^\s{]+\s+(\{.*\})\s*/?\s*$~s', $comment, $payload, PREG_OFFSET_CAPTURE) && is_array($attributes = json_decode($payload[1][0], true))) {
            $changed = false;
            $rewrite = static function (array $values) use (&$rewrite, &$changed, $sourcePath, $context, $report, $recover, $reference, $block, $replace): array {
                foreach ($values as $key => $value) {
                    $name = strtolower((string) $key);
                    if (is_array($value)) {
                        $updated = $rewrite($value);
                    } elseif (!is_string($value)) {
                        continue;
                    } elseif ('content' === $name && str_contains($value, '<')) {
                        $updated = self::patch($value, self::walk($value, $sourcePath, $context . ':companion_content', $report, $recover));
                    } elseif (CaptureEvidence::GALLERY_SEQUENCE === $name) {
                        $updated = self::gallery($value, static fn(string $url): ?string => $reference($url, $name, $block));
                        if ($updated !== $value) $updated = html_entity_decode($updated, self::ENTITIES, 'UTF-8');
                    } elseif (in_array($name, self::URL_FIELDS, true)) {
                        $updated = $replace($value, $name) ?? '';
                    } else {
                        continue;
                    }
                    if ($updated === $value) continue;
                    $changed = true;
                    $values[$key] = $updated;
                }
                return $values;
            };
            $attributes = $rewrite($attributes);
            $rewrite = null;
            return $changed ? substr_replace($comment, self::patchJson($payload[1][0], $attributes, true), $payload[1][1], strlen($payload[1][0])) : $comment;
        }
        preg_match_all('~(?:"|\\\\u0022)(url|src|href|poster|action|srcset)(?:"|\\\\u0022)\s*:\s*(?:"|\\\\u0022)(.*?)(?:"|\\\\u0022)~is', $comment, $fields, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $edits = array();
        foreach ($fields as $field) {
            [$raw, $offset] = $field[2];
            $value = str_replace('\\/', '/', $raw);
            $updated = $replace($value, strtolower($field[1][0]));
            if ($updated === $value) continue;
            $encoded = BlockAttributes::encode(array($updated ?? ''), JSON_THROW_ON_ERROR);
            $edits[] = array($offset, strlen($raw), substr($encoded, 2, -2));
        }
        return self::patch($comment, $edits);
    }

    /** The model was already decoded and only string values changed. Locate
     * those values in the original JSON so keys and siblings keep their bytes. */
    private static function patchJson(string $json, array $values, bool $block): string
    {
        $offset = 0;
        $next = static function () use ($json, &$offset): array {
            if (1 !== preg_match('~\G\s*("(?:[^"\\\\]++|\\\\.)*+"|[^\s{}\[\],:"]++|.)~s', $json, $match, PREG_OFFSET_CAPTURE, $offset)) return array('', $offset);
            $offset = $match[1][1] + strlen($match[1][0]);
            return $match[1];
        };
        $walk = static function (array $token, mixed $value) use (&$walk, $next, $block): array {
            [$raw, $start] = $token;
            if ('{' === $raw || '[' === $raw) {
                $close = '{' === $raw ? '}' : ']';
                $index = 0;
                $children = array();
                while ('' !== ($child = $next())[0] && $close !== $child[0]) {
                    if (',' === $child[0]) continue;
                    if ('{' === $raw) {
                        $key = (string) json_decode($child[0], true);
                        $next(); // Colon.
                        $child = $next();
                    } else {
                        $key = $index++;
                    }
                    // json_decode uses the last value of a duplicate key.
                    $children[$key] = $walk($child, is_array($value) ? ($value[$key] ?? null) : null);
                }
                return array_merge(...array_values($children));
            }
            if (str_starts_with($raw, '"') && is_string($value) && json_decode($raw) !== $value) {
                $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                return array(array($start, strlen($raw), $block ? BlockAttributes::escapeJson($encoded) : $encoded));
            }
            return array();
        };
        $edits = $walk($next(), $values);
        $walk = null;
        return self::patch($json, $edits);
    }

    private static function css(string $css, string $attribute, string $element, callable $reference, bool $recover): string
    {
        [$decoded, $entities] = str_contains($css, '&')
            ? self::decoded($css, '/&(?:[a-z][a-z0-9]*|#[0-9]+|#x[0-9a-f]+);/i', static fn(string $entity): string => html_entity_decode($entity, self::ENTITIES, 'UTF-8'), $recover)
            : array($css, array());
        $edits = array();
        $urlEdits = array();
        foreach (CssUrlRewriter::references($decoded) as [$url, $start, $length]) {
            $updated = $reference($url, $attribute . ':url', $element);
            if ($updated === $url) continue;
            $urlEdits[$start] = array($start, $length, null === $updated ? 'none' : 'url("' . addcslashes($updated, '"\\') . '")');
        }
        $comments = array();
        $stripped = CssSyntaxScanner::withoutComments($decoded, false, $recover ? static function (int $offset, int $length, string $replacement) use (&$comments): void {
            $delta = $comments ? $comments[array_key_last($comments)][1] : 0;
            $comments[] = array($offset - $delta + strlen($replacement), $delta + $length - strlen($replacement));
        } : null);
        preg_match_all('~' . CssImport::PREFIX . '(?:url\(\s*)?(?:"([^"]*)"|\'([^\']*)\'|([^\s\)"\';]+))~i', $stripped, $imports, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($imports as $match) {
            $candidate = ($match[1][0] ?? '') ?: ($match[2][0] ?? '') ?: ($match[3][0] ?? '');
            $start = self::originalOffset($match[0][1], $comments);
            $end = self::originalOffset($match[0][1] + strlen($match[0][0]), $comments);
            $urlStart = self::originalOffset($match[0][1] + (int) stripos($match[0][0], 'url('), $comments);
            $urlEdit = $urlEdits[$urlStart] ?? null;
            if (null !== $urlEdit && $urlStart > $start) {
                if ('none' !== $urlEdit[2]) continue;
                unset($urlEdits[$urlStart]);
                $updated = null;
                $end = $urlStart + $urlEdit[1];
            } else {
                $updated = $reference($candidate, $attribute . ':@import', $element);
                if ($candidate === $updated) continue;
            }
            if (null === $updated) {
                // A source-less import is not a valid at-rule. Remove its prelude.
                $end += strcspn($decoded, ';{}', $end);
                if (';' === ($decoded[$end] ?? '')) ++$end;
            } elseif (str_contains(strtolower($match[0][0]), 'url(')) {
                $end += strspn($decoded, " \t\r\n\f", $end);
                if (')' === ($decoded[$end] ?? '')) ++$end;
            }
            $edits[] = array($start, $end - $start, null === $updated ? '' : '@import "' . addcslashes($updated, '"\\') . '"');
        }
        $encode = 'style_attribute' === $attribute ? static fn(string $value): string => htmlspecialchars($value, self::ENTITIES, 'UTF-8') : null;
        return self::patch($css, self::mapEdits(array_merge($urlEdits, $edits), $entities, $encode));
    }

    /** Decode only for scanning, retaining the length changes needed to patch the original. */
    private static function decoded(string $value, string $pattern, callable $decode, bool $track): array
    {
        $offset = 0;
        $ranges = array();
        $decoded = preg_replace_callback($pattern, static function (array $match) use ($decode, $track, &$ranges, &$offset): string {
            [$raw, $start] = $match[0];
            $replacement = $decode($raw);
            $delta = strlen($raw) - strlen($replacement);
            if ($track && 0 !== $delta) $ranges[] = array($start - $offset + strlen($replacement), $offset + $delta);
            $offset += $delta;
            return $replacement;
        }, $value, -1, $count, PREG_OFFSET_CAPTURE);
        return array($decoded ?? $value, $ranges);
    }

    private static function originalOffset(int $offset, array $ranges): int
    {
        // Each range records the cumulative byte difference at its end.
        $low = 0;
        $high = count($ranges);
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ($ranges[$mid][0] <= $offset) $low = $mid + 1;
            else $high = $mid;
        }
        return $offset + ($ranges[$low - 1][1] ?? 0);
    }

    private static function mapEdits(array $edits, array $ranges, ?callable $encode): array
    {
        foreach ($edits as &$edit) {
            [$offset, $length, $value] = $edit;
            $start = self::originalOffset($offset, $ranges);
            $end = self::originalOffset($offset + $length, $ranges);
            $edit = array($start, $end - $start, null === $encode ? $value : $encode($value));
        }
        return $edits;
    }

    private static function patch(string $content, array $edits): string
    {
        if (!$edits) return $content;
        usort($edits, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $offset = 0;
        $output = '';
        foreach ($edits as [$start, $length, $value]) {
            if ($start < $offset) continue;
            $output .= substr($content, $offset, $start - $offset) . $value;
            $offset = $start + $length;
        }
        return $output . substr($content, $offset);
    }
}
