<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;

/**
 * The space above the content of a template the import generates, where the
 * header it renders takes none: a fixed or absolute header would cover the
 * title. Captured pages bring their own space, in content.
 */
final class HeaderClearance
{
    /**
     * Where content starts below each header part most of its captured pages
     * render out of flow, from the page's top edge and from the content edge
     * of its main landmark.
     *
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $documents
     * @return array<string,array{page:float,main:float}> By part slug.
     */
    public static function byPart(array $parts, array $pages, array $documents): array
    {
        $overlays = array();
        foreach ($documents as $document) $overlays[(string) ($document['source_path'] ?? '')] = ArrayField::array(ArrayField::array($document, 'design_usage'), 'header_overlay');
        // Posts open with their own hero, which is not where a page starts.
        $pageSources = array();
        foreach ($pages as $page) if ('page' === ($page['post_type'] ?? 'page')) $pageSources[(string) ($page['source_path'] ?? '')] = true;
        $clearances = array();
        foreach ($parts as $part) {
            if ('header' !== ($part['area'] ?? null)) continue;
            $rendered = array_intersect_key($overlays, ArrayField::array(ArrayField::array($part, 'provenance'), 'sources'));
            $rendered = array_intersect_key($rendered, $pageSources) ?: $rendered;
            $covered = array_filter($rendered);
            if (2 * count($covered) <= count($rendered)) continue;
            $clearance = self::clearance($covered);
            if (null !== $clearance) $clearances[(string) $part['slug']] = $clearance;
        }
        return $clearances;
    }

    /**
     * The text position at least two pages share at the widest viewport
     * captured, but never less than the header's height at any viewport, so
     * one length clears the header at every captured width.
     *
     * @param array<string,array<mixed>> $covered
     * @return array{page:float,main:float}|null
     */
    private static function clearance(array $covered): ?array
    {
        $headers = $texts = $mains = array();
        foreach ($covered as $rows) foreach ($rows as $row) {
            $headers[$row['viewport']][] = $row['header_bottom'];
            if (isset($row['text_top'])) $texts[$row['viewport']][] = $row['text_top'];
            if (isset($row['main_top'])) $mains[$row['viewport']][] = $row['main_top'];
        }
        if (array() === $headers) return null;
        $widest = max(array_keys($headers));
        $header = max(array_map(static fn(array $bottoms): float => self::mostCommon($bottoms)[0], $headers));
        [$text, $pages] = self::mostCommon($texts[$widest] ?? array(0.0));
        $page = max($header, $pages > 1 ? $text : 0.0);
        return array('page' => $page, 'main' => max(0.0, $page - self::mostCommon($mains[$widest] ?? array(0.0))[0]));
    }

    /**
     * @param non-empty-list<float|int> $lengths
     * @return array{0:float,1:int} The most common whole-pixel length, the smallest on a tie, and its count.
     */
    private static function mostCommon(array $lengths): array
    {
        $counts = array_count_values(array_map(static fn(float|int $length): int => (int) ceil($length - 0.01), $lengths));
        ksort($counts);
        $count = max($counts);
        return array((float) array_search($count, $counts, true), $count);
    }

    /** A generated content group with the clearance as its own top padding, which the owner can edit. */
    public static function pad(string $content, float $clearance): string
    {
        if ($clearance <= 0 || 1 !== preg_match('~^<!-- (wp:group \{.*?\}) -->\s*<(?:main|div) class="wp-block-group"~', $content, $group)) return $content;
        $attributes = BlockAttributes::decodeComment($group[1]);
        if (null === $attributes) return $content;
        $padding = $clearance . 'px';
        $attributes['style']['spacing']['padding']['top'] = $padding;
        $opening = str_replace($group[1], 'wp:group ' . BlockAttributes::encode($attributes), $group[0]);
        $rest = substr($content, strlen($group[0]));
        return $opening . ' style="padding-top:' . $padding . (str_starts_with($rest, ' style="') ? ';' . substr($rest, strlen(' style="')) : '"' . $rest);
    }
}
