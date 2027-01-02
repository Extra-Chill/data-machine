<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\DocumentRootAttributes;
use Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity;
use InvalidArgumentException;

/** Authored document-root selector identity, distinct from font presets. */
final class DocumentRootContext
{
    /** @return array<string,string> */
    public static function fromHtml(string $html, string $tagName = 'html'): array
    {
        return DocumentRootAttributes::fromHtml($html, $tagName);
    }

    /** @return array{root_attributes:array<string,string>,body_attributes:array<string,string>} */
    public static function metadataFromHtml(string $html, string $routeIdentity = '', ?string $routeClass = null): array
    {
        $attributes = DocumentRootAttributes::forDocument($html);
        if ('' !== $routeIdentity) $attributes['html']['class'] = trim(($attributes['html']['class'] ?? '') . ' be-r ' . ($routeClass ?? self::routeClass($routeIdentity)));
        return array('root_attributes' => $attributes['html'], 'body_attributes' => $attributes['body']);
    }

    /** @param array<string,mixed> $document @return list<string> */
    public static function bodyClasses(array $document): array
    {
        $class = $document['document_metadata']['body_attributes']['class'] ?? null;
        if (!is_string($class)) $class = self::fromHtml((string) ($document['html'] ?? ''), 'body')['class'] ?? '';
        return preg_split('/[\x20\t\r\n\f]+/', trim($class), -1, PREG_SPLIT_NO_EMPTY) ?: array();
    }

    /**
     * Route classes (`be-r-…`) and route-set classes (`be-rs-…`) exist only
     * for the CSS that gates rules on them. A class no published stylesheet
     * or markup names matches nothing, so the root registry drops it and the
     * routes that differed only by it share one attribute body. The bare
     * `be-r` marker stays: route gates also match it.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param list<string> $sources Every published stylesheet and markup source.
     * @return array<int,array<string,mixed>>
     */
    public static function withoutUnreferencedRouteClasses(array $pages, array $sources): array
    {
        preg_match_all('/be-rs?-[0-9a-f]+/', implode("\n", $sources), $found);
        $referenced = array_fill_keys($found[0], true);
        foreach ($pages as &$page) {
            $class = $page['document_metadata']['root_attributes']['class'] ?? null;
            if (!is_string($class)) continue;
            $tokens = array_values(array_filter(preg_split('/[\x20\t\r\n\f]+/', trim($class), -1, PREG_SPLIT_NO_EMPTY) ?: array(), static fn(string $token): bool => 1 !== preg_match('/^be-rs?-[0-9a-f]+$/', $token) || isset($referenced[$token])));
            $page['document_metadata']['root_attributes']['class'] = implode(' ', $tokens);
            if (array() === $tokens) unset($page['document_metadata']['root_attributes']['class']);
        }
        unset($page);
        return $pages;
    }

    /**
     * The route gate that route-variant scoping puts in front of a selector
     * arm (`:where(:root:is(.be-r-…)) a`, `:where(:root.be-rs-…) a`,
     * `:where(:root:not(.be-r-…,.be-r-…)) a`), split from the arm it gates.
     * The gate is zero-weight, so the rest keeps the arm's specificity. Null
     * when the arm has no such gate, or a gate whose complement is not a
     * set of route classes (`:where(:root.be-r:not(…))` also excludes every
     * non-plan document).
     *
     * @return array{negated:bool,classes:list<string>,selector:string}|null
     */
    public static function routeGate(string $selector): ?array
    {
        if (1 !== preg_match('/^:where\(:root(?::(is|not)\(((?:\.be-rs?-[0-9a-f]+\s*,?\s*)+)\)|\.(be-rs?-[0-9a-f]+))\)\s+(?![>+~])(\S.*)$/s', trim($selector), $match)) return null;
        $classes = '' !== ($match[3] ?? '') ? array($match[3]) : array_map(static fn(string $class): string => ltrim(trim($class), '.'), array_filter(explode(',', $match[2]), static fn(string $class): bool => '' !== trim($class)));
        return array('negated' => 'not' === $match[1], 'classes' => array_values($classes), 'selector' => $match[4]);
    }

    /**
     * A selector without its route gates. Route-variant scoping puts one in
     * front of an arm (routeGate()) or on its subject (`a:where(:root.be-rs-… *)`,
     * `.rich:where(:root.be-rs-…,:root.be-rs-… *)`). They have no weight, and
     * block markup on its own has no document root for them to match.
     */
    public static function withoutRouteGates(string $selector): string
    {
        $classes = '\((?:\.be-rs?-[0-9a-f]+\s*,?\s*)+\)';
        return trim((string) preg_replace('/:where\((:root(?:\.be-rs?(?:-[0-9a-f]+)?(?![\w-])(?::not' . $classes . ')?|:(?:is|not)' . $classes . '))(?:,\1)?(?: \*)?\)/', '', $selector));
    }

    /**
     * Whether arms with these route gates (routeGate(), null for an ungated
     * arm) together reach every document: an ungated arm does, and negated
     * gates do when every route they all leave out is named by a positive
     * gate. Positive gates alone name some routes only.
     *
     * @param list<array{negated:bool,classes:list<string>,selector:string}|null> $gates
     */
    public static function gatesCoverEveryRoute(array $gates): bool
    {
        $excluded = null;
        $included = array();
        foreach ($gates as $gate) {
            if (null === $gate) return true;
            $classes = array_fill_keys($gate['classes'], true);
            if (!$gate['negated']) $included += $classes;
            else $excluded = null === $excluded ? $classes : array_intersect_key($excluded, $classes);
        }
        return null !== $excluded && array() === array_diff_key($excluded, $included);
    }

    /** Stable per-document route class from the compile-time source identity, used by CSS and the root registry alike. */
    public static function routeClass(string $identity, int $length = 8): string
    {
        return 'be-r-' . substr(hash('sha256', $identity), 0, $length);
    }

    /**
     * The route class stamped on a compiled document's root, or null when it
     * has none. The compiler allocates route classes once for the whole site
     * and stamps them here, so site-plan stages read them back rather than
     * re-allocating.
     *
     * @param array<string,mixed> $document
     */
    public static function stampedRouteClass(array $document): ?string
    {
        $class = (string) ($document['document_metadata']['root_attributes']['class'] ?? '');
        return preg_match('/(?:^|\s)(be-r-[0-9a-f]+)(?:\s|$)/', $class, $match) ? $match[1] : null;
    }

    /**
     * Allocate deterministic classes for the whole site, extending only colliding
     * hashes. Sorting makes the result independent of route discovery order.
     *
     * @param list<string> $identities
     * @return array<string,string> Classes keyed by route identity.
     */
    public static function routeClasses(array $identities): array
    {
        $identities = array_values(array_unique($identities));
        sort($identities);
        $lengths = array_fill_keys($identities, 8);
        do {
            $groups = $classes = array();
            foreach ($identities as $identity) {
                $class = self::routeClass($identity, $lengths[$identity]);
                $classes[$identity] = $class;
                $groups[$class][] = $identity;
            }
            $collision = false;
            foreach ($groups as $group) {
                if (count($group) < 2) continue;
                foreach ($group as $identity) {
                    if ($lengths[$identity] >= 64) throw new \LogicException('Route identity hash collision.');
                    ++$lengths[$identity];
                }
                $collision = true;
            }
        } while ($collision);
        if (count(array_unique($classes)) !== count($identities)) throw new \LogicException('Route classes must be unique.');
        return $classes;
    }

    /**
     * Register one deterministic set of route classes. A route gate names its
     * set class in every arm it scopes, so the class is as short as route
     * classes are and grows only when it would collide with another set.
     */
    public static function routeSetClass(array $classes, array &$sets): string
    {
        $classes = array_values(array_unique($classes));
        sort($classes);
        $hash = hash('sha256', implode("\n", $classes));
        for ($length = 8; $length <= 64; ++$length) {
            $class = 'be-rs-' . substr($hash, 0, $length);
            if (isset($sets[$class]) && $sets[$class] !== $classes) continue;
            $sets[$class] = $classes;
            return $class;
        }
        throw new \LogicException('Route set hash collision.');
    }

    /** Add set membership wherever a root's route class is written. */
    public static function withRouteSets(array $metadata, array $sets): array
    {
        $classes = preg_split('/\s+/', trim($metadata['root_attributes']['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        foreach ($sets as $set => $members) if (array_intersect($classes, $members)) $classes[] = $set;
        if ($classes) $metadata['root_attributes']['class'] = implode(' ', array_unique($classes));
        return $metadata;
    }

    /** Resolve captured archive destinations with WordPress's native URL policy. */
    public static function archiveLinks(array $documents): string
    {
        $paths = array();
        foreach ($documents as $document) {
            $path = trim((string) ($document['route']['path'] ?? ''), '/');
            if (preg_match('~^(?:[0-9]{4}(?:/[0-9]{2}){0,2}|(?:category|tag|author)/.+)$~', $path)) $paths[] = $path;
        }
        if (!$paths) return '';
        sort($paths);
        $code = <<<'PHP'
add_filter( 'render_block', static function ( string $content ) use ( $blocks_engine_archive_link_paths ): string {
    $tag = new WP_HTML_Tag_Processor( $content );
    while ( $tag->next_tag() ) {
        foreach ( array( 'href', 'action' ) as $attribute ) {
            $value = $tag->get_attribute( $attribute );
            if ( ! is_string( $value ) || ! str_starts_with( $value, '/' ) || str_starts_with( $value, '//' ) ) continue;
            preg_match( '~^([^?#]*)(.*)$~s', $value, $parts );
            $path = trim( $parts[1], '/' );
            if ( ! in_array( $path, $blocks_engine_archive_link_paths, true ) ) continue;
            $url = null;
            if ( preg_match( '~^([0-9]{4})(?:/([0-9]{2}))?(?:/([0-9]{2}))?$~', $path, $date ) ) {
                $year = (int) $date[1];
                $month = (int) ( $date[2] ?? 0 );
                $day = (int) ( $date[3] ?? 0 );
                $url = $day ? get_day_link( $year, $month, $day ) : ( $month ? get_month_link( $year, $month ) : get_year_link( $year ) );
            } elseif ( str_starts_with( $path, 'author/' ) ) {
                $author = get_user_by( 'slug', substr( $path, 7 ) );
                if ( $author ) $url = get_author_posts_url( $author->ID );
            } else {
                $taxonomy = str_starts_with( $path, 'tag/' ) ? 'post_tag' : 'category';
                // The captured taxonomy path is already trimmed and contains a slash.
                $term = get_term_by( 'slug', substr( $path, strrpos( $path, '/' ) + 1 ), $taxonomy );
                if ( $term ) $url = get_term_link( $term );
            }
            if ( is_string( $url ) ) $tag->set_attribute( $attribute, $url . $parts[2] );
        }
    }
    return $tag->get_updated_html();
} );
PHP;
        return '$blocks_engine_archive_link_paths = ' . var_export(array_values(array_unique($paths)), true) . ";\n" . $code;
    }

    public static function assertValid(mixed $attributes): void
    {
        if (!is_array($attributes)) throw new InvalidArgumentException('Document root context must be an attribute map.');
        foreach ($attributes as $name => $value) {
            if (!is_string($name) || !DocumentRootAttributes::isSelectorAttribute($name) || !is_string($value)) throw new InvalidArgumentException('Document root selector identity is invalid.');
        }
    }

    /** @param array<int,array<string,mixed>> $pages */
    public static function needsCanvas(array $pages): bool
    {
        return (bool) array_filter($pages, static fn(array $page): bool => empty($page['synthetic']) && array() !== array_diff_key($page['document_metadata']['body_attributes'] ?? array(), array('class' => true)));
    }

    /**
     * Captured term and author archives keyed by the WordPress object they
     * list (`term:<taxonomy>:<slug>`, `author:<slug>`), mapped to their
     * captured route. Archive styles and root context are keyed by that
     * route, which need not equal the permalink WordPress serves the archive
     * at: a source `blog/tag/x` is WordPress `tag/x` under the default tag base.
     *
     * @param array<int,array<string,mixed>> $pages @return array<string,string>
     */
    private static function archiveRoutes(array $pages): array
    {
        $routes = array();
        foreach ($pages as $page) {
            $query = $page['archive_query'] ?? null;
            if (!is_array($query) || !empty($page['synthetic']) || isset($page['post_type'])) continue;
            $path = trim((string) ($page['route']['path'] ?? ''), '/');
            if (is_string($query['taxonomy'] ?? null) && is_string($query['term'] ?? null)) $routes['term:' . $query['taxonomy'] . ':' . $query['term']] = $path;
            elseif (is_string($query['author'] ?? null)) $routes['author:' . $query['author']] = $path;
        }
        ksort($routes);
        return $routes;
    }

    /**
     * The entrypoint and native archive captures describe listing or
     * front-page surfaces, not the design for newly authored entries.
     *
     * @param array<string,mixed> $page
     */
    private static function designsNewEntries(array $page): bool
    {
        return isset($page['post_type']) && empty($page['entrypoint']) && !isset($page['archive_query']);
    }

    /**
     * The root classes of each state {@see self::bootstrap()} lends to a view
     * no captured document owns: what every document shares, what every entry
     * shares and what every entry of one post type shares.
     *
     * @param array<int,array<string,mixed>> $pages The documents the bootstrap reads.
     * @return list<array<string,true>>
     */
    public static function uncapturedRootClasses(array $pages): array
    {
        $groups = array();
        foreach ($pages as $page) {
            if (!empty($page['synthetic'])) continue;
            $attributes = SourceClassIdentity::projectRoot($page['document_metadata']['root_attributes'] ?? array());
            $groups['all'][] = $attributes;
            if (!self::designsNewEntries($page)) continue;
            $groups['entries'][] = $attributes;
            $groups['type:' . $page['post_type']][] = $attributes;
        }
        return array_values(array_map(static fn(array $roots): array => array_fill_keys(preg_split('/\s+/', self::sharedAttributes($roots)['class'] ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: array(), true), $groups));
    }

    /**
     * @param array<int,array<string,mixed>> $pages
     * @param array<string,string> $donors PresentationDonors::identities()
     */
    public static function bootstrap(array $pages, ?string $sharedTagSource = null, array $donors = array()): string
    {
        $rows = $singular = $byType = array();
        foreach ($pages as $page) {
            $attributes = $page['document_metadata']['root_attributes'] ?? array();
            $bodyAttributes = $page['document_metadata']['body_attributes'] ?? array();
            self::assertValid($attributes);
            self::assertValid($bodyAttributes);
            if (!empty($page['synthetic'])) continue;
            // A post matches by identity alone: neither an archive path nor a
            // page URI can name it, so its route path is not emitted.
            $type = $page['post_type'] ?? null;
            $row = array('identity' => $page['reconciliation_identity'], 'path' => 'post' === $type ? null : trim((string) ($page['route']['path'] ?? ''), '/'), 'front_page' => !empty($page['entrypoint']), 'attributes' => SourceClassIdentity::projectRoot($attributes), 'body_attributes' => SourceClassIdentity::projectRoot($bodyAttributes));
            $rows[] = $row;
            if (self::designsNewEntries($page)) {
                $singular[] = $row;
                $byType[$type][] = $row;
            }
        }
        if (array() === $rows) return '';
        $links = self::archiveLinks(array_values(array_filter($pages, static fn(array $page): bool => !isset($page['post_type']))));
        $archiveRoutes = self::archiveRoutes($pages);
        // An uncaptured tag may borrow the shared design's selector context,
        // but not its source route identity (e.g. for document-owned scripts).
        $tagFallback = null;
        foreach ($pages as $page) {
            if (null !== $sharedTagSource && $sharedTagSource === ($page['source_path'] ?? null)) $tagFallback = trim($page['route']['path'], '/');
        }
        $code = <<<'PHP'
if ( ! function_exists( 'blocks_engine_archive_path' ) ) {
function blocks_engine_archive_path(): ?string {
    global $blocks_engine_archive_routes;
    if ( ! is_singular() ) {
        $archive_url = null;
        if ( is_category() || is_tag() || is_tax() ) {
            $object = get_queried_object();
            if ( is_object( $object ) && isset( $object->taxonomy, $object->slug, $blocks_engine_archive_routes[ 'term:' . $object->taxonomy . ':' . $object->slug ] ) ) return $blocks_engine_archive_routes[ 'term:' . $object->taxonomy . ':' . $object->slug ];
            SHARED_TAG_FALLBACK
            $archive_url = get_term_link( $object );
        } elseif ( is_author() ) {
            $object = get_queried_object();
            if ( is_object( $object ) && isset( $object->user_nicename, $blocks_engine_archive_routes[ 'author:' . $object->user_nicename ] ) ) return $blocks_engine_archive_routes[ 'author:' . $object->user_nicename ];
            $archive_url = get_author_posts_url( get_queried_object_id() );
        } elseif ( is_date() ) {
            $year = (int) get_query_var( 'year' );
            $month = (int) get_query_var( 'monthnum' );
            $day = (int) get_query_var( 'day' );
            $archive_url = $day ? get_day_link( $year, $month, $day ) : ( $month ? get_month_link( $year, $month ) : get_year_link( $year ) );
        }
        if ( is_string( $archive_url ) ) return trim( wp_make_link_relative( $archive_url ), '/' );
    }
    return null;
}
}
$blocks_engine_document_attributes = static function ( string $element ) use ( &$blocks_engine_document_roots, &$blocks_engine_document_fallback, &$blocks_engine_singular_fallbacks ): array {
    $singular = is_singular();
    $id = (int) apply_filters( 'blocks_engine_document_id', $singular ? get_queried_object_id() : 0 );
    $identity = $id ? get_post_meta( $id, '_blocks_engine_reconciliation_identity', true ) : '';
    $archive_path = blocks_engine_archive_path();
    foreach ( $blocks_engine_document_roots as $row ) {
        if ( null !== $archive_path && $archive_path === $row['path'] ) return $row[ 'body' === $element ? 'body_attributes' : 'attributes' ];
        if ( '' !== $identity ? $identity === $row['identity'] : ( ( $row['front_page'] && is_front_page() ) || ( 0 !== $id && '' !== $row['path'] && 'page' === get_post_type( $id ) && $row['path'] === trim( get_page_uri( $id ), '/' ) ) ) ) return $row[ 'body' === $element ? 'body_attributes' : 'attributes' ];
    }
    $fallback = $blocks_engine_document_fallback;
    if ( $singular && '' === $identity && $id && $blocks_engine_singular_fallbacks ) {
        $fallback = $blocks_engine_singular_fallbacks[ get_post_type( $id ) ] ?? $blocks_engine_singular_fallbacks[''] ?? $fallback;
    }
    // Route-gated rules match on root classes, so a borrowed stylesheet
    // sequence needs its donor's. Other root state can identify the donor.
    $donor = 'html' === $element ? blocks_engine_presentation_donor() : '';
    if ( isset( $blocks_engine_document_roots[ $donor ]['attributes']['class'] ) ) $fallback['attributes']['class'] = $blocks_engine_document_roots[ $donor ]['attributes']['class'];
    return $fallback[ 'body' === $element ? 'body_attributes' : 'attributes' ];
};
$blocks_engine_document_hooks = array();
PHP;
        $code = PresentationDonors::runtime(isset($donors['author'])) . "\n" . $code;
        $code = str_replace('            SHARED_TAG_FALLBACK' . "\n", null === $tagFallback ? '' : '            if ( $presentation && is_tag() && is_object( $object ) && isset( $object->slug ) ) return ' . var_export($tagFallback, true) . ";\n", $code);
        if (null !== $tagFallback) $code = str_replace(array('function blocks_engine_archive_path()', '$archive_path = blocks_engine_archive_path();'), array('function blocks_engine_archive_path( bool $presentation = false )', '$archive_path = blocks_engine_archive_path( true );'), $code);
        $hooks = array();
        $hooks['language_attributes'] = <<<'PHP'
add_filter( 'language_attributes', static function ( string $output ) use ( $blocks_engine_document_attributes ): string {
    $attributes = $blocks_engine_document_attributes( 'html' );
    if ( array() === $attributes ) return $output;
    $tag = new WP_HTML_Tag_Processor( '<html ' . $output . '>' );
    if ( ! $tag->next_tag( 'HTML' ) ) return $output;
    foreach ( $attributes as $name => $value ) {
        if ( 'class' === $name ) foreach ( preg_split( '/\s+/', $value ) ?: array() as $class ) $tag->add_class( $class );
        else $tag->set_attribute( $name, $value );
    }
    return substr( $tag->get_updated_html(), 6, -1 );
} );
PHP;
        $hooks['body_class'] = <<<'PHP'
add_filter( 'body_class', static function ( array $classes ) use ( $blocks_engine_document_attributes ): array {
    $source_classes = preg_split( '/\s+/', trim( $blocks_engine_document_attributes( 'body' )['class'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
    return array_values( array_unique( array_merge( $classes, $source_classes ) ) );
} );
PHP;
        $hooks['template_include'] = <<<'PHP'
// Let plugins such as Jetpack Forms detect core's canvas before swapping it.
add_filter( 'template_include', static function ( string $template ) use ( $blocks_engine_document_attributes ): string {
    // Core's canvas exposes body_class(), but has no body-attribute hook.
    // Use the same native block rendering lifecycle when selector attributes
    // beyond classes must be present before any authored script runs.
    if ( wp_normalize_path( $template ) === wp_normalize_path( ABSPATH . WPINC . '/template-canvas.php' ) && array_diff_key( $blocks_engine_document_attributes( 'body' ), array( 'class' => true ) ) ) return get_theme_file_path( 'document-canvas.php' );
    return $template;
}, PHP_INT_MAX );
PHP;
        $hooks['editor_context'] = <<<'PHP'
add_filter( 'block_editor_settings_all', static function ( array $settings, $context ) use ( &$blocks_engine_document_roots, &$blocks_engine_document_fallback ): array {
    // Template parts, templates, and the Site Editor have no captured route.
    // Their canvas shows shared chrome, so it gets the site-wide root state.
    $settings['blocksEngineDocumentContext'] = array( 'html' => $blocks_engine_document_fallback['attributes'] ?? array(), 'body' => $blocks_engine_document_fallback['body_attributes'] ?? array() );
    if ( empty( $context->post->ID ) ) return $settings;
    $identity = get_post_meta( $context->post->ID, '_blocks_engine_reconciliation_identity', true );
    foreach ( $blocks_engine_document_roots as $row ) {
        if ( $identity !== $row['identity'] ) continue;
        // React inserts resolved body HTML without executing its script tags.
        // The parent editor script consumes page-owned settings and reconciles
        // the actual iframe roots, separately from saved block markup.
        $settings['blocksEngineDocumentContext'] = array( 'html' => $row['attributes'], 'body' => $row['body_attributes'] );
        return $settings;
    }
    // A new entry gets the root classes it will render with.
    $donor = blocks_engine_presentation_donor( (int) $context->post->ID );
    if ( isset( $blocks_engine_document_roots[ $donor ]['attributes']['class'] ) ) $settings['blocksEngineDocumentContext']['html']['class'] = $blocks_engine_document_roots[ $donor ]['attributes']['class'];
    return $settings;
}, 20, 2 );
PHP;
        $hooks['editor_context'] .= "\nadd_action( 'enqueue_block_editor_assets', static function (): void { wp_add_inline_script( 'wp-block-editor', " . var_export(self::editorScript(), true) . ", 'after' ); } );\n";
        // Each hook is registered only when a document carries the state it
        // applies: html attributes, body classes, body attributes that need
        // the document canvas, or any root state for the editor canvas.
        $needs = array(
            'language_attributes' => array() !== array_filter(array_column($rows, 'attributes')),
            'body_class' => array() !== array_filter(array_column($rows, 'body_attributes'), static fn(array $attributes): bool => '' !== trim($attributes['class'] ?? '')),
            'template_include' => self::needsCanvas($pages),
            'editor_context' => array() !== array_filter(array_merge(array_column($rows, 'attributes'), array_column($rows, 'body_attributes'))),
        );
        // Incremental imports append bootstrap files. One runtime owner reads
        // their combined route registry. Each authoritative identity replaces
        // its earlier record, including empty state, without dropping other
        // routes or replacing the canvas resolver. A hook registers once, from
        // the first batch whose documents need it.
        $registered = '';
        foreach ($hooks as $hook => $source) if ($needs[$hook]) $registered .= "if ( ! isset( \$blocks_engine_document_hooks['{$hook}'] ) ) {\n\$blocks_engine_document_hooks['{$hook}'] = true;\n" . rtrim($source, "\n") . "\n}\n";
        $fallback = self::sharedRootState($rows);
        // Emit only overrides of the next broader fallback. Like the site-wide
        // fallback, these defaults come from the most recent bootstrap batch.
        $singularFallback = array() === $singular ? $fallback : self::sharedRootState($singular);
        $singularFallbacks = $singularFallback === $fallback ? array() : array('' => $singularFallback);
        foreach ($byType as $type => $typeRows) {
            $typeFallback = self::sharedRootState($typeRows);
            if ($typeFallback !== $singularFallback) $singularFallbacks[$type] = $typeFallback;
        }
        // Class tokens every route shares are emitted once, not in each
        // route's attribute body: source roots repeat long class lists that
        // differ by a token or two.
        $shared = array();
        foreach (array('attributes', 'body_attributes') as $field) $shared[] = preg_split('/\s+/', trim($fallback[$field]['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        $bodies = $indices = array();
        foreach ($rows as &$row) foreach (array('attributes', 'body_attributes') as $position => $field) {
            if (count($rows) > 1 && array() !== $shared[$position] && isset($row[$field]['class'])) {
                $own = array_values(array_diff(preg_split('/\s+/', trim($row[$field]['class']), -1, PREG_SPLIT_NO_EMPTY) ?: array(), $shared[$position]));
                if (array() === $own) unset($row[$field]['class']);
                else $row[$field]['class'] = implode(' ', $own);
            }
            $key = serialize($row[$field]);
            if (!isset($indices[$key])) { $indices[$key] = count($bodies); $bodies[] = $row[$field]; }
            $row[$field] = $indices[$key];
        }
        unset($row);
        $rowData = BootstrapData::literal(array_map(static fn(array $row): array => array($row['identity'], $row['path'], $row['front_page'] ? 1 : 0, $row['attributes'], $row['body_attributes']), $rows));
        $fallbackCode = '$blocks_engine_document_fallback = ' . var_export($fallback, true) . ";\n";
        // A single route has no factored classes. Keep its direct table lookup
        // (and bootstrap bytes) instead of emitting unused reconstruction code.
        $singleRowCode = 'foreach ( ' . $rowData . ' as [$identity, $path, $front_page, $attributes, $body_attributes] ) $blocks_engine_document_rows[] = array( \'identity\' => $identity, \'path\' => $path, \'front_page\' => 1 === $front_page, \'attributes\' => $blocks_engine_document_attribute_bodies[ $attributes ], \'body_attributes\' => $blocks_engine_document_attribute_bodies[ $body_attributes ] );' . "\n";
        return "global \$blocks_engine_document_roots, \$blocks_engine_document_attributes, \$blocks_engine_document_fallback, \$blocks_engine_document_hooks, \$blocks_engine_singular_fallbacks, \$blocks_engine_presentation_donors" . (array() === $archiveRoutes ? '' : ', $blocks_engine_archive_routes') . ";\n"
            . '$blocks_engine_singular_fallbacks = ' . BootstrapData::literal($singularFallbacks) . ";\n"
            . '$blocks_engine_presentation_donors = ' . BootstrapData::literal($donors) . ";\n"
            . (array() === $archiveRoutes ? '' : '$blocks_engine_archive_routes = array_replace( $blocks_engine_archive_routes ?? array(), ' . BootstrapData::literal($archiveRoutes) . " );\n")
            . BootstrapData::table('blocks_engine_document_attribute_bodies', $bodies) . "\n"
            // One positional row per route; the loop restores the keyed rows.
            . '$blocks_engine_document_rows = array();' . "\n"
            // Each batch reads its own shared classes before a later batch replaces the fallback.
            . (count($rows) === 1 ? $singleRowCode . $fallbackCode : $fallbackCode
            . '$blocks_engine_document_shared_classes = ' . 'array( $blocks_engine_document_fallback[\'attributes\'][\'class\'] ?? \'\', $blocks_engine_document_fallback[\'body_attributes\'][\'class\'] ?? \'\' )' . ";\n"
            . '$blocks_engine_document_with_classes = static fn( array $attributes, string $shared ): array => \'\' === $shared ? $attributes : array_replace( $attributes, array( \'class\' => trim( $shared . \' \' . ( $attributes[\'class\'] ?? \'\' ) ) ) );' . "\n"
            . 'foreach ( ' . $rowData . ' as [$identity, $path, $front_page, $attributes, $body_attributes] ) $blocks_engine_document_rows[] = array( \'identity\' => $identity, \'path\' => $path, \'front_page\' => 1 === $front_page, \'attributes\' => $blocks_engine_document_with_classes( $blocks_engine_document_attribute_bodies[ $attributes ], $blocks_engine_document_shared_classes[0] ), \'body_attributes\' => $blocks_engine_document_with_classes( $blocks_engine_document_attribute_bodies[ $body_attributes ], $blocks_engine_document_shared_classes[1] ) );' . "\n")
            . '$blocks_engine_document_roots = array_replace( array_column( $blocks_engine_document_roots ?? array(), null, \'identity\' ), array_column( $blocks_engine_document_rows, null, \'identity\' ) );' . "\n"
            . "if ( ! isset( \$blocks_engine_document_attributes ) ) {\n" . $code . "\n}\n" . $registered . $links;
    }

    /**
     * @param list<array{attributes:array<string,string>,body_attributes:array<string,string>}> $rows
     * @return array{attributes:array<string,string>,body_attributes:array<string,string>}
     */
    private static function sharedRootState(array $rows): array
    {
        return array('attributes' => self::sharedAttributes(array_column($rows, 'attributes')), 'body_attributes' => self::sharedAttributes(array_column($rows, 'body_attributes')));
    }

    /**
     * Compute once while emitting the plan, never while serving a request.
     * Missing attributes participate as empty maps; classes intersect by token,
     * while all other selector attributes require identical values.
     *
     * @param list<array<string,string>> $roots
     * @return array<string,string>
     */
    private static function sharedAttributes(array $roots): array
    {
        $shared = array_shift($roots) ?? array();
        $classes = preg_split('/\s+/', trim($shared['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();
        unset($shared['class']);
        foreach ($roots as $attributes) {
            foreach ($shared as $name => $value) {
                if (!isset($attributes[$name]) || $attributes[$name] !== $value) unset($shared[$name]);
            }
            $classes = array_intersect($classes, preg_split('/\s+/', trim($attributes['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array());
        }
        if ($classes) $shared['class'] = implode(' ', array_unique($classes));
        return $shared;
    }

    public static function editorScript(): string
    {
        return <<<'JS'
(function(){
    var documents = new WeakMap(), frames = new WeakSet();
    function state(){
        return window.wp && wp.data && wp.data.select('core/editor')
            ? wp.data.select('core/editor').getEditorSettings().blocksEngineDocumentContext || {}
            : window.blocksEngineDocumentContext || {};
    }
    function reconcile(doc){
        if(!doc.body || !doc.body.classList.contains('editor-styles-wrapper')) return;
        var record = documents.get(doc);
        if(!record){
            record = {html:{},body:{}};
            documents.set(doc, record);
            new MutationObserver(apply).observe(doc.documentElement,{subtree:true,childList:true,attributes:true,attributeFilter:['class']});
        }
        var current = state();
        ['html','body'].forEach(function(name){
            var node = name === 'html' ? doc.documentElement : doc.body;
            var next = current[name] || {}, prior = record[name];
            Object.keys(prior).forEach(function(key){
                var old = prior[key];
                if(key === 'class'){
                    old.added.forEach(function(token){if(!(next.class || '').split(/\s+/).includes(token)) node.classList.remove(token);});
                }else if(!(key in next) && node.getAttribute(key) === old.value){
                    if(old.original === null) node.removeAttribute(key); else node.setAttribute(key,old.original);
                }
            });
            var owned = {};
            Object.keys(next).forEach(function(key){
                var value = next[key];
                if(key === 'class'){
                    var added = prior.class ? prior.class.added.filter(function(token){return value.split(/\s+/).includes(token);}) : [];
                    value.split(/\s+/).filter(Boolean).forEach(function(token){
                        if(!node.classList.contains(token)){node.classList.add(token); if(!added.includes(token)) added.push(token);}
                    });
                    owned.class = {added:added};
                }else{
                    owned[key] = {value:value,original:prior[key] ? prior[key].original : node.getAttribute(key)};
                    if(node.getAttribute(key) !== value) node.setAttribute(key,value);
                }
            });
            record[name] = owned;
        });
    }
    function apply(){
        reconcile(document);
        document.querySelectorAll('iframe[name="editor-canvas"]').forEach(function(frame){
            if(!frames.has(frame)){frames.add(frame);frame.addEventListener('load',apply);}
            if(frame.contentDocument) reconcile(frame.contentDocument);
        });
    }
    new MutationObserver(apply).observe(document.documentElement,{subtree:true,childList:true});
    if(window.wp && wp.data) wp.data.subscribe(apply);
    if(document.readyState === 'loading') document.addEventListener('DOMContentLoaded',apply,{once:true}); else apply();
})();
JS;
    }

    public static function canvas(): string
    {
        return <<<'PHP'
<?php
// WordPress's block-template canvas with route-owned document attributes.
$template_html = get_the_block_template_html();
global $blocks_engine_document_attributes;
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>" />
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?><?php
foreach ( array_diff_key( $blocks_engine_document_attributes( 'body' ), array( 'class' => true ) ) as $name => $value ) echo ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
?>>
<?php wp_body_open(); ?>
<?php echo $template_html; ?>
<?php wp_footer(); ?>
</body>
</html>
PHP;
    }
}
