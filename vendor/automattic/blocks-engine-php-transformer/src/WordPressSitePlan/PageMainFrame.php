<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

/**
 * Split a single main group without changing the DOM around its sections.
 *
 * Some builders nest the sections in plain boxes of their own below the main
 * (`main > .pages > .page > section`). Each box that holds nothing but the next
 * one is a level the main can be split below: {@see self::sharedSplits()} moves
 * the boxes every page repeats, and leaves the ones that name the page.
 */
final class PageMainFrame
{
    /** Boxes between a main and its sections that are looked through. */
    private const MAX_BOXES = 8;

    /**
     * Each page's split, below as many of the boxes between its main and its
     * sections as another page repeats byte for byte.
     *
     * @param array<array-key,string> $markups Page markup by page index.
     * @return array<array-key,array{opening:string,content:string,closing:string,ranges:list<array{offset:int,length:int}>}|null>
     */
    public static function sharedSplits(array $markups): array
    {
        $levels = array();
        $holders = array();
        foreach ($markups as $page => $markup) {
            $levels[$page] = array();
            for ($boxes = 0; $boxes <= self::MAX_BOXES; ++$boxes) {
                $split = self::split($markup, $boxes);
                if (null === $split) break;
                $levels[$page][$boxes] = $split;
                $holders[$split['opening'] . "\0" . $split['closing']][$page] = true;
                if ($split['holds_sections']) break;
            }
        }
        $splits = array();
        foreach ($levels as $page => $candidates) {
            $deepest = array() === $candidates ? null : $candidates[array_key_last($candidates)];
            $splits[$page] = null;
            // The boxes have to end at sections: a prose column or an app view stays whole.
            if (null === $deepest || !$deepest['holds_sections']) continue;
            foreach (array_reverse($candidates) as $split) {
                if (1 < count($candidates) && 2 > count($holders[$split['opening'] . "\0" . $split['closing']])) continue;
                unset($split['holds_sections']);
                $splits[$page] = $split;
                break;
            }
        }
        return $splits;
    }

    /**
     * The split below the main and `$boxes` boxes that each hold only the next.
     *
     * @return array{opening:string,content:string,closing:string,ranges:list<array{offset:int,length:int}>,holds_sections:bool}|null
     */
    private static function split(string $markup, int $boxes): ?array
    {
        if (!str_starts_with(ltrim($markup), '<!-- wp:group ') && !str_starts_with(ltrim($markup), '<!-- wp:core/group ')) return null;
        if (!str_contains($markup, '<main')) return null;
        $index = new BlockMarkupIndex($markup);
        $roots = $index->topLevel();
        if (1 !== count($roots)) return null;
        $root = $roots[0];
        $children = $index->children($root);
        if (array() === $children || '' !== trim(substr($markup, 0, $root['offset'])) || '' !== trim(substr($markup, $root['offset'] + $root['length']))) return null;
        $tokens = $index->tokens();
        $attributesAt = array();
        foreach ($tokens as $opened) if (!$opened['closing']) $attributesAt[$opened['offset']] = $opened;
        $openings = '\s*<main(?:\s+(?:[^<>"\']|"[^"]*"|\'[^\']*\')*)?>\s*';
        $closings = '\s*</main>\s*<!--\s*/wp:(?:core/)?group\s*-->\s*';
        for ($box = 0; $box < $boxes; ++$box) {
            $token = $attributesAt[$children[0]['offset']] ?? null;
            if (1 !== count($children) || null === $token || !in_array($token['name'], array('group', 'core/group'), true) || $token['self_closing']) return null;
            $attributes = '' === $token['attributes'] ? array() : json_decode($token['attributes'], true);
            if (!is_array($attributes) || isset($attributes['tagName']) || isset($attributes[ContentOnlySectionProjection::ATTRIBUTE])) return null;
            $children = $index->children($children[0]);
            if (array() === $children) return null;
            $openings .= preg_quote($token['token'], '~') . '\s*<div(?:\s+(?:[^<>"\']|"[^"]*"|\'[^\']*\')*)?>\s*';
            $closings = '\s*</div>\s*<!--\s*/wp:(?:core/)?group\s*-->' . $closings;
        }
        // A page-wide section container is different from a prose column,
        // app view, or a main whose own chrome still lives in post content.
        $holdsSections = true;
        foreach ($children as $child) {
            $token = $attributesAt[$child['offset']] ?? null;
            $section = null === $token ? null : json_decode($token['attributes'], true);
            if (null === $token || !in_array($token['name'], array('group', 'core/group', 'cover', 'core/cover'), true) || 'section' !== ($section['tagName'] ?? null)) $holdsSections = false;
        }
        // Boxes are looked through one by one; anything else ends the main.
        if (!$holdsSections && 1 !== count($children)) return null;
        $start = $children[0]['offset'];
        $last = $children[count($children) - 1];
        $end = $last['offset'] + $last['length'];
        $opening = substr($markup, 0, $start);
        $closing = substr($markup, $end);
        $content = substr($markup, $start, $end - $start);
        $token = $tokens[0];
        $attributes = json_decode($token['attributes'], true);
        if (!in_array($token['name'], array('group', 'core/group'), true) || 'main' !== ($attributes['tagName'] ?? null)) return null;
        if (1 !== preg_match('~^' . $openings . '$~iD', substr($opening, $root['offset'] + strlen($token['token'])))
            || 1 !== preg_match('~^' . $closings . '$~iD', $closing)
            || ShellCandidateDiscovery::containsMainLandmark($content)) return null;
        $ranges = array(array('offset' => 0, 'length' => $start), array('offset' => $end, 'length' => strlen($closing)));
        $lock = $attributes[ContentOnlySectionProjection::ATTRIBUTE] ?? null;
        if (ContentOnlySectionProjection::VALUE === $lock) {
            unset($attributes[ContentOnlySectionProjection::ATTRIBUTE]);
            $opening = substr_replace($opening, BlockAttributes::encode($attributes), $root['offset'] + (int) strpos($token['token'], $token['attributes']), strlen($token['attributes']));
        }
        if (ContentOnlySectionProjection::VALUE === $lock || (null === $lock && ContentOnlySectionProjection::wouldLockRoot($markup))) {
            [$content, $sectionOpenings] = ContentOnlySectionProjection::inherit($content);
            foreach ($sectionOpenings as $range) $ranges[] = array('offset' => $start + $range['offset'], 'length' => $range['length']);
        }
        return array('opening' => $opening, 'content' => $content, 'closing' => $closing, 'ranges' => $ranges, 'holds_sections' => $holdsSections);
    }
}
