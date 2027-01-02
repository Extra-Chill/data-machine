<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

/**
 * The captured documents that dress what WordPress generates after an import:
 * new posts and pages, 404s, search and uncaptured archives.
 *
 * Captured documents rarely load one identical stylesheet sequence, and shared
 * rules can be gated on the captured routes they came from. A generated view
 * therefore borrows one real document's stylesheet sequence and root classes
 * together. It borrows presentation only: the donor's scripts, bindings and
 * stored identity stay with the donor.
 */
final class PresentationDonors
{
    /**
     * Donor identity by post type. Views without a post use the `page` donor.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $templates
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $pages
     * @return array{post?:string,page?:string,author?:string}
     */
    public static function identities(array $assets, array $templates, array $parts, array $pages): array
    {
        $deviceSources = self::deviceSources($assets);
        if (isset($deviceSources['global'])) return array();
        $singles = $authored = $articlePages = $byType = array();
        $framed = self::framedSources($templates, $parts);
        foreach ($pages as $page) {
            $source = $page['source_path'];
            // The front page is a design of its own, not one for new entries.
            if (!empty($page['synthetic']) || !empty($page['entrypoint']) || '/' === ($page['route']['path'] ?? null) || isset($page['archive_query']) || isset($deviceSources[$source])) continue;
            $type = $page['post_type'] ?? null;
            if ('post' === $type && 'single' === ($page['authored_stylesheet_template'] ?? null)) $authored[$source] = true;
            if ('post' === $type && 'single' === ($page['route_template'] ?? 'single')) $singles[$source] = true;
            if (null !== $type && isset($framed[$source])) $byType[$type][$source] = true;
            if ('page' === $type && 'page' === ($page['authored_stylesheet_template'] ?? null)) $articlePages[$source] = true;
        }
        $page = self::mostTypical($assets, $articlePages ?: $byType['page'] ?? $byType['post'] ?? array());
        $post = self::mostTypical($assets, $authored ?: $singles) ?? $page;
        $identities = array_column($pages, 'reconciliation_identity', 'source_path');
        $listing = array_column($templates, null, 'slug')['author']['presentation_source_path'] ?? null;
        $author = is_string($listing) && isset($identities[$listing]) && !isset($deviceSources[$listing]) ? $listing : null;
        return array_map(static fn(string $source): string => $identities[$source], array_filter(array('post' => $post, 'page' => $page, 'author' => $author), 'is_string'));
    }

    /**
     * Documents that render every shared part the generic native template does.
     *
     * @param array<int,array<string,mixed>> $templates
     * @param array<int,array<string,mixed>> $parts
     * @return array<string,mixed>
     */
    private static function framedSources(array $templates, array $parts): array
    {
        $templates = array_column($templates, null, 'slug');
        preg_match_all('/<!-- wp:template-part\s+\{[^}]*"slug"\s*:\s*"([^"]+)"/', (string) ($templates['404']['canonical_block_markup'] ?? $templates['index']['canonical_block_markup'] ?? ''), $slugs);
        $sources = null;
        foreach ($parts as $part) {
            if (!in_array($part['slug'] ?? null, $slugs[1], true)) continue;
            $contributors = $part['provenance']['sources'] ?? array();
            $sources = null === $sources ? $contributors : (array_intersect_key($sources, $contributors) ?: $sources);
        }
        return $sources ?? array();
    }

    /**
     * The document loading most of the sheets the group shares, then the one
     * loading the fewest sheets of its own.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<string,true> $members
     */
    private static function mostTypical(array $assets, array $members): ?string
    {
        if (array() === $members) return null;
        $shared = $all = array_fill_keys(array_keys($members), 0);
        foreach (PageStylesheets::majorityAuthorSheets($assets, $members) as $owners) foreach ($owners as $source => $_) ++$shared[$source];
        foreach ($assets as $asset) if ('css' === ($asset['kind'] ?? null)) foreach (array_intersect_key($members, array_fill_keys(array_column($asset['scopes'] ?? array(), 'source_path'), true)) as $source => $_) ++$all[$source];
        $sources = array_keys($members);
        usort($sources, static fn(string $left, string $right): int => $shared[$right] <=> $shared[$left] ?: $all[$left] <=> $all[$right]);
        return $sources[0];
    }

    /**
     * Documents whose styles wait for their own device-selection script. That
     * script is never lent, and without it their visibility sheet hides every
     * device copy, so they cannot dress another view.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<string,true> Source paths, or `global` when every document does.
     */
    private static function deviceSources(array $assets): array
    {
        $sources = array();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null)) continue;
            foreach ($asset['stylesheet_instances'] ?? array() as $instance) if (isset($instance[CaptureEvidence::DEVICE_STYLE])) $sources[$instance['source_path']] = true;
            if (!str_contains((string) ($asset['content'] ?? ''), CaptureEvidence::SELECTED_DOCUMENT)) continue;
            foreach ($asset['scopes'] ?? array() as $scope) $sources[$scope['source_path'] ?? 'global'] = true;
        }
        return $sources;
    }

    /**
     * Runtime owner of the choice, shared by the front end and the editor: the
     * donor identity for the current request, or for a given entry, and ''
     * when a captured document owns it. Requires DocumentRootContext's
     * registry and blocks_engine_archive_path().
     */
    public static function runtime(bool $authorListing = false): string
    {
        return strtr(<<<'PHP'
if ( ! function_exists( 'blocks_engine_presentation_donor' ) ) {
function blocks_engine_presentation_donor( ?int $id = null ): string {
    global $blocks_engine_document_roots, $blocks_engine_presentation_donors;
    if ( empty( $blocks_engine_presentation_donors ) || ( null === $id && is_front_page() ) ) return '';
    $id ??= __DOCUMENT_ID__;
    $type = 'page';
    if ( $id ) {
        $type = get_post_type( $id );
        if ( ! isset( $blocks_engine_presentation_donors[ $type ] ) || '' !== (string) get_post_meta( $id, '_blocks_engine_reconciliation_identity', true ) ) return '';
        // An assigned template brings the styles of its own design.
        if ( 'page' === $type ? $id === (int) get_option( 'page_on_front' ) : '' !== (string) get_page_template_slug( $id ) ) return '';
        $path = 'page' === $type ? trim( (string) get_page_uri( $id ), '/' ) : '';
    } else {
        $path = (string) blocks_engine_archive_path( true );
    }
    if ( '' !== $path && in_array( $path, array_column( $blocks_engine_document_roots, 'path' ), true ) ) return '';
__AUTHOR_LISTING__    return $blocks_engine_presentation_donors[ $type ] ?? '';
}
}
PHP, array(
            '__DOCUMENT_ID__' => ThemeBootstrap::DOCUMENT_ID_EXPRESSION,
            '__AUTHOR_LISTING__' => $authorListing ? "    if ( ! \$id && is_author() ) return \$blocks_engine_presentation_donors['author'];\n" : '',
        ));
    }
}
