<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

/** Run a converted archive's main query with the captured page size. */
final class ArchivePageSizes
{
    /** @param string $listingClass The listing marker, or its published name in a published plan. */
    public static function capturedSize(string $markup, string $listingClass = WordPressSitePlan::LISTING_QUERY_CLASS): int
    {
        if (!str_contains($markup, $listingClass)) return 0;
        foreach ((new BlockMarkupIndex($markup))->ranges() as $range) {
            if (0 !== substr_compare($markup, '<!-- wp:query ', $range['offset'], strlen('<!-- wp:query '))) continue;
            $attrs = PostBlocks::sourceAttributes(substr($markup, $range['offset'], $range['length']));
            $classes = explode(' ', (string) ($attrs['className'] ?? ''));
            $size = $attrs['query']['perPage'] ?? null;
            if (in_array($listingClass, $classes, true) && true === ($attrs['query']['inherit'] ?? null) && is_int($size) && $size > 0) return $size;
        }
        return 0;
    }

    /** @param array<int,array<string,mixed>> $templates */
    public static function bootstrap(array $templates): string
    {
        $terms = $authors = $dates = array();
        $hasSizes = false;
        foreach ($templates as $template) {
            foreach ($template['shared_tag_archives'] ?? array() as $member) {
                $terms['post_tag:' . $member['slug']] = $member['page_size'];
                $hasSizes = true;
            }
            $term = $template['taxonomy_archive'] ?? null;
            $author = $template['author_archive'] ?? null;
            $date = $template['date_archive'] ?? null;
            if (null === $term && null === $author && null === $date) continue;
            $size = self::capturedSize($template['canonical_block_markup']);
            $hasSizes = $hasSizes || $size > 0;
            if (null !== $term) $terms[$term['taxonomy'] . ':' . $term['slug']] = $size;
            elseif (null !== $author) $authors[$author['slug']] = $size;
            // Retain static dates too, so a live capture of the same period
            // cannot override the request's selected static template.
            elseif (null !== $date) $dates[DateArchives::periodKey($date['query'])][rawurldecode($date['source_route'])] = $size;
        }
        if (!$hasSizes) return '';
        // Inherit uses WP_Query, not the block's perPage. Set the size before
        // SQL on every page so core owns both the LIMIT and the pager totals.
        $code = <<<'PHP'
add_action( 'pre_get_posts', static function ( WP_Query $query ): void {
    if ( ! $query->is_main_query() || ! $query->is_archive() || $query->is_feed() ) return;
    $size = 0;
    if ( $query->is_category() || $query->is_tag() || $query->is_tax() ) {
        $term = $query->get_queried_object();
        if ( isset( $term->taxonomy, $term->slug ) ) $size = CAPTURED_TERM_SIZES[ $term->taxonomy . ':' . $term->slug ] ?? 0;
    } elseif ( $query->is_author() ) {
        $author = $query->get_queried_object();
        if ( isset( $author->user_nicename ) ) $size = CAPTURED_AUTHOR_SIZES[ $author->user_nicename ] ?? 0;
    } elseif ( $query->is_date() ) {
        $captures = CAPTURED_DATE_SIZES[ PERIOD_KEY ] ?? array();
        if ( $captures ) {
            REQUEST_PATH
            $size = $captures[ $request ] ?? reset( $captures );
        }
    }
    if ( $size > 0 ) $query->set( 'posts_per_archive_page', $size );
} );
PHP;
        return strtr($code, array(
            'CAPTURED_TERM_SIZES' => BootstrapData::literal($terms),
            'CAPTURED_AUTHOR_SIZES' => BootstrapData::literal($authors),
            'CAPTURED_DATE_SIZES' => BootstrapData::literal($dates),
            'PERIOD_KEY' => DateArchives::periodKeyExpression('$query->get'),
            'REQUEST_PATH' => str_replace("\n", "\n            ", DateArchives::requestPathStatements('$query->get')),
        ));
    }
}
