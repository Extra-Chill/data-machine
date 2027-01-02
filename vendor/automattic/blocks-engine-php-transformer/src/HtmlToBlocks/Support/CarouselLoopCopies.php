<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use DOMElement;

/**
 * A looping slider pads its slide list with copies of its own slides, before
 * and after the originals, so it can scroll past either end. A frozen capture
 * keeps those copies as siblings of the originals. They are recognized by
 * structure alone: the list is one sequence of distinct slides repeated (same
 * text, images and links at a fixed period), and the originals are the run of
 * one period that carries none of the class tokens every copy shares.
 */
final class CarouselLoopCopies
{
    /**
     * @param list<DOMElement> $items Slides in source order.
     * @return array{0: list<DOMElement>, 1: int} The original slides, and the source index of the first one.
     */
    public static function originals(array $items): array
    {
        $count = count($items);
        $keys = array_map(self::identity(...), $items);
        if ( $count < 3 || in_array('', $keys, true) ) {
            return array($items, 0);
        }
        for ( $period = 2; $period < $count; ++$period ) {
            // One period of the sequence must be distinct slides; otherwise
            // equal slides are authored content, not copies.
            if ( count(array_unique(array_slice($keys, 0, $period))) !== $period ) {
                return array($items, 0);
            }
            for ( $index = $period; $index < $count; ++$index ) {
                if ( $keys[$index] !== $keys[$index - $period] ) {
                    continue 2;
                }
            }
            $start = self::originalRunStart($items, $period);
            return array(array_slice($items, $start, $period), $start);
        }
        return array($items, 0);
    }

    /**
     * The one run whose slides share no class token with every slide outside
     * it. Without such a marker the copies were appended after the originals.
     *
     * @param list<DOMElement> $items
     */
    private static function originalRunStart(array $items, int $period): int
    {
        $tokens = array_map(static fn (DOMElement $item): array => array_unique(SourceDom::tokens(SourceDom::attr($item, 'class'))), $items);
        $starts = array();
        for ( $start = 0; $start + $period <= count($items); ++$start ) {
            $inside = array_slice($tokens, $start, $period);
            $outside = array_merge(array_slice($tokens, 0, $start), array_slice($tokens, $start + $period));
            if ( array() !== array_diff(array_intersect(...$outside), array_merge(...$inside)) ) {
                $starts[] = $start;
            }
        }
        return 1 === count($starts) ? $starts[0] : 0;
    }

    /** Text, image sources and link targets: what a copy repeats of its original. */
    private static function identity(DOMElement $item): string
    {
        $parts = array((string) preg_replace('/\s+/u', ' ', trim(str_replace("\xc2\xa0", ' ', $item->textContent ?? ''))));
        foreach ( array('img' => 'src', 'source' => 'srcset', 'video' => 'src', 'a' => 'href') as $tag => $attribute ) {
            foreach ( $item->getElementsByTagName($tag) as $element ) {
                $parts[] = $tag . ':' . trim(SourceDom::attr($element, $attribute));
            }
        }
        $background = (new BackgroundImageExtractor())->urlFromStyle(SourceDom::attr($item, 'style'));
        if ( '' !== $background ) {
            $parts[] = 'background:' . $background;
        }
        return 1 === count($parts) && '' === $parts[0] ? '' : implode("\n", $parts);
    }
}
