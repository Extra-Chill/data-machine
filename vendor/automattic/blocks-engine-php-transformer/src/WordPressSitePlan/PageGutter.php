<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;

/**
 * The space beside the content of a template the import generates (new pages,
 * listings, 404). Captured pages bring their own in content, often on an outer
 * box that a wide screen leaves invisible: without it, text touches the edge
 * of a phone.
 */
final class PageGutter
{
    /**
     * Where each captured page sets its text on a phone. The entry page often
     * has a layout of its own, so it counts only when no other page has text.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $documents
     * @return list<array<string,mixed>>
     */
    public static function phoneTexts(array $pages, array $documents): array
    {
        $entries = array();
        foreach ($pages as $page) if ('page' === ($page['post_type'] ?? 'page') && isset($page['source_path'])) $entries[$page['source_path']] = !empty($page['entrypoint']);
        $texts = array(array(), array());
        foreach ($documents as $document) {
            $usage = ArrayField::array($document, 'design_usage');
            $text = ArrayField::array($usage, 'phone_text');
            $entry = $entries[$document['source_path'] ?? ''] ?? null;
            // A column narrower than the phone is inset by its own width.
            if (null === $entry || array() === $text || (isset($usage['prose_width_px']) && $usage['prose_width_px'] <= $text['viewport'])) continue;
            $texts[(int) $entry][] = $text;
        }
        return $texts[0] ?: $texts[1];
    }

    /**
     * The gutter more than half of the pages keep inside the box their
     * content renders in, in whole pixels; 0.0 when they share none. A larger
     * inset on one side is the text's alignment, not a gutter.
     *
     * @param list<array<string,mixed>> $texts
     * @param callable(array<string,mixed>):(array{left:float,width:float}|null) $frame The box the template's own frame gives its content, if any.
     */
    public static function shared(array $texts, callable $frame): float
    {
        $gutters = array();
        foreach ($texts as $text) {
            $box = $frame($text) ?? $text['page'] ?? array('left' => 0.0, 'width' => (float) $text['viewport']);
            $gutter = min($text['left'] - $box['left'], $box['left'] + $box['width'] - $text['left'] - $text['width']);
            $gutters[] = (int) round(max(0.0, $gutter));
        }
        $counts = array_count_values($gutters);
        arsort($counts);
        $gutter = array_key_first($counts);
        return null !== $gutter && 2 * $counts[$gutter] > count($gutters) ? (float) $gutter : 0.0;
    }
}
