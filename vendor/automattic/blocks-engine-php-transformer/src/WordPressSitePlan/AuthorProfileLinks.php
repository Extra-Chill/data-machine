<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\AuthorProfileReference;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

/** Resolves omitted profile destinations only against the projected author entities. */
final class AuthorProfileLinks
{
    public const CARRIER = 'blocksEngineAuthorCarrier';

    /** @var array<string,string> */
    private array $destinations = array();
    /** @var array<string,array<string,string>> */
    private array $byAuthor = array();
    public readonly bool $observed;

    public function __construct(array $documents, array $authors)
    {
        $names = $targets = $claims = array();
        foreach ($authors as $author) {
            $names[AuthorProjection::normalizeName($author['name'])][$author['slug']] = true;
        }
        foreach ($documents as $document) {
            $html = (string) ($document['html'] ?? '');
            if (false === stripos($html, CaptureEvidence::AUTHOR_PROFILE)) continue;
            foreach (HtmlSerialization::parseDocument($html)->getElementsByTagName('a') as $link) {
                if ('true' !== trim($link->getAttribute(CaptureEvidence::AUTHOR_PROFILE))) continue;
                $ref = AuthorProfileReference::source($link->getAttribute('href'));
                $name = AuthorProjection::normalizeName($link->textContent);
                $targets[$ref] = true;
                $matches = '' !== trim($link->getAttribute('href')) ? ($names[$name] ?? array()) : array();
                if (array() !== $matches) $claims[$ref] = ($claims[$ref] ?? array()) + $matches;
            }
        }
        foreach ($targets as $ref => $_) {
            $matches = $claims[$ref] ?? array();
            $slug = 1 === count($matches) ? array_key_first($matches) : null;
            $this->destinations[$ref] = AuthorProfileReference::PREFIX . (null === $slug ? 'none' : 'slug-' . $slug);
            if (null !== $slug) $this->byAuthor[$slug][$ref] = AuthorProfileReference::PREFIX . 'current';
        }
        $this->observed = array() !== $targets;
    }

    /** Preserve the saved byline's wrapper, link paint and emphasis around the live name. */
    public static function nameBlock(string $slice, \DOMDocument $document, \DOMElement $link, \DOMElement $target): ?string
    {
        $text = (new \DOMXPath($document))->query('.//text()[normalize-space()]', $link);
        if (false === $text || 1 !== $text->length || !$text->item(0) instanceof \DOMText) return null;
        $node = $text->item(0);
        $placeholder = 'BLOCKS_ENGINE_LIVE_AUTHOR_NAME';
        while (str_contains($slice, $placeholder)) $placeholder .= '_';
        $link->setAttribute('href', AuthorProfileReference::PREFIX . 'current');
        $node->data = preg_replace('/\S(?:.*\S)?/su', $placeholder, $node->data) ?? $placeholder;
        $html = PostBlocks::serializer($slice, $document)($target);
        [$before, $after] = explode($placeholder, $html, 2);
        $attrs = array('isLink' => true, 'metadata' => array(self::CARRIER => array('before' => $before, 'after' => $after)));
        $visibility = PostBlocks::sourceAttributes($slice)['metadata']['blockVisibility'] ?? null;
        if (null !== $visibility) $attrs['metadata']['blockVisibility'] = $visibility;
        return '<!-- wp:post-author-name ' . BlockAttributes::encode($attrs) . ' /-->';
    }

    /**
     * Reuse the primary listing loop, without carrying filters from its donor route.
     * @return array{markup:string,source_path:string}|null
     */
    public static function archiveQuery(array $pages): ?array
    {
        foreach ($pages as $page) {
            $markup = (string) ($page['canonical_block_markup'] ?? '');
            if ('page' !== ($page['post_type'] ?? null) || !str_contains($markup, WordPressSitePlan::LISTING_QUERY_CLASS)) continue;
            $index = new BlockMarkupIndex($markup);
            foreach ($index->ranges() as $range) {
                $slice = substr($markup, $range['offset'], $range['length']);
                if ('query' !== PostBlocks::sourceBlockName($slice)) continue;
                $attrs = PostBlocks::sourceAttributes($slice);
                if (WordPressSitePlan::LISTING_QUERY_CLASS !== ($attrs['className'] ?? null) || !is_array($attrs['query'] ?? null)) continue;
                $attrs['query'] = array_intersect_key($attrs['query'], array_flip(array('perPage', 'postType', 'order', 'orderBy'))) + array('inherit' => true);
                $openingEnd = (int) strpos($slice, '-->') + 3;
                $slice = '<!-- wp:query ' . BlockAttributes::encode($attrs) . ' -->' . substr($slice, $openingEnd);
                if (!str_contains($slice, '<!-- wp:query-pagination')) {
                    $close = strrpos($slice, '</div>');
                    if (false !== $close) $slice = substr_replace($slice, PostBlocks::archivePagination(), $close, 0);
                }
                return array('markup' => $slice, 'source_path' => $page['source_path']);
            }
        }
        return null;
    }

    public static function hasSourceReference(string $markup): bool
    {
        return str_contains($markup, AuthorProfileReference::PREFIX . 'source-');
    }

    public function dynamic(string $markup, string $slug): string
    {
        return strtr($markup, $this->byAuthor[$slug] ?? array());
    }

    /** Resolve output markup and its saved attribute copies together. */
    public function documents(array $rows): array
    {
        foreach ($rows as &$row) {
            foreach (array('canonical_block_markup', 'block_markup') as $key) {
                if (!is_string($row[$key] ?? null) || !str_contains($row[$key], AuthorProfileReference::PREFIX)) continue;
                $row[$key] = $this->resolve($row[$key]);
                if ('canonical_block_markup' === $key && isset($row['content_hash'])) $row['content_hash'] = WordPressSitePlan::contentHash($row[$key]);
            }
            if (isset($row['metadata']['post_meta'])) {
                array_walk_recursive($row['metadata']['post_meta'], function (mixed &$value): void {
                    if (is_string($value)) $value = $this->resolve($value);
                });
            }
        }
        unset($row);
        return $rows;
    }

    private function resolve(string $markup): string
    {
        return (string) preg_replace_callback('~' . preg_quote(AuthorProfileReference::PREFIX, '~') . 'source-[0-9a-f]{64}~', fn(array $match): string => $this->destinations[$match[0]] ?? AuthorProfileReference::PREFIX . 'none', $markup);
    }

    public static function bootstrap(): string
    {
        return str_replace('__PROFILE__', AuthorProfileReference::PREFIX, <<<'PHP'
$blocks_engine_resolve_author_profiles = static function ( string $html, array $block, WP_Block $instance ): string {
    if ( ! str_contains( $html, '__PROFILE__' ) ) return $html;
    $tag = new WP_HTML_Tag_Processor( $html );
    while ( $tag->next_tag( 'A' ) ) {
        $href = $tag->get_attribute( 'href' );
        if ( ! is_string( $href ) || ! preg_match( '/^__PROFILE__(?:current|none|slug-[a-z0-9][a-z0-9-]{0,49})$/D', $href ) ) continue;
        $target = substr( $href, strlen( '__PROFILE__' ) );
        $author = null;
        if ( 'current' === $target ) {
            $post_id = (int) ( $instance->context['postId'] ?? get_the_ID() );
            if ( $post_id > 0 && ( $post = get_post( $post_id ) ) ) $author = get_userdata( (int) $post->post_author );
        }
        if ( str_starts_with( $target, 'slug-' ) ) $author = get_user_by( 'slug', substr( $target, 5 ) );
        if ( $author ) $tag->set_attribute( 'href', get_author_posts_url( $author->ID ) );
        else $tag->remove_attribute( 'href' );
    }
    return $tag->get_updated_html();
};
add_filter( 'render_block', $blocks_engine_resolve_author_profiles, 30, 3 );
add_filter( 'render_block_core/post-author-name', static function ( string $html, array $block, WP_Block $instance ) use ( $blocks_engine_resolve_author_profiles ): string {
    $carrier = $block['attrs']['metadata']['blocksEngineAuthorCarrier'] ?? null;
    if ( ! is_string( $carrier['before'] ?? null ) || ! is_string( $carrier['after'] ?? null ) ) return $html;
    $post_id = (int) ( $instance->context['postId'] ?? get_the_ID() );
    $post = $post_id > 0 ? get_post( $post_id ) : null;
    $author = $post ? get_userdata( (int) $post->post_author ) : false;
    if ( ! $author ) return $html;
    $byline = wp_kses_post( $carrier['before'] . esc_html( $author->display_name ) . $carrier['after'] );
    return $blocks_engine_resolve_author_profiles( $byline, $block, $instance );
}, 10, 3 );
PHP);
    }
}
