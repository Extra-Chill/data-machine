<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificityShimCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\StepTimer;

/**
 * Route-variant projection gates a shared stylesheet's rules with root
 * classes: a route class (`be-r-…`) or a route-set class (`be-rs-…`) on
 * `<html>`. A sheet every route links carries the gated arms of all of them,
 * so each visitor downloads every other route's variants too.
 * {@see AbsentRouteSelectors} cannot prune that sheet: it also loads as the
 * frame fallback on WordPress-made views and in the editor.
 *
 * Each document instance of such a sheet is delivered instead from a copy
 * without the arms that require a route class that document's root does not
 * carry. The copy keeps every other rule in its order, so on that route (and
 * in its page editor, which stamps the same root classes) it matches exactly
 * what the shared sheet matches. The shared sheet stays as it is for the
 * frame fallback, where no route's classes are known. Documents whose roots
 * agree on the sheet's route classes share one copy, and a copy saving less
 * than {@see MIN_SAVED_BYTES} is not written. The root route tests a copy's
 * arms still spell always hold on that root, so the copy writes them out.
 *
 * A copy also leaves out the arms that require an authored class the
 * document cannot carry: one another document's markup names (so it is an
 * authored class, not one WordPress mints at render), but neither that
 * document's own markup and root, nor anything every route renders (parts,
 * templates, patterns, menus, runtime records, the theme) nor any shipped
 * script names. Those arms style other routes' content: on this route they
 * match nothing, yet each visitor downloaded them. An engine class minted
 * from a content hash for the elements it styles counts as authored: it is
 * spelled only in those elements' markup. Compiled selector classes are a
 * separate absence proof: if another document carries one but this document
 * cannot, drop the arms requiring it without using it to infer which classes
 * share an element or which guards can be simplified. A runtime entity one
 * document owns (a form whose bindings all anchor in that document's blocks)
 * renders only there, so its classes (including its controls' minted
 * carrier classes) count as that document's markup, not as something every
 * route renders.
 * A source class conversion consumed (moved into block attributes, presets
 * or engine classes) is named by no emitted markup at all, yet the source
 * sheet's rules for it stay live wherever source evidence names it: no route
 * can carry it, so every copy leaves its arms out too, unless WordPress may
 * mint it at render ({@see self::RENDERED_CLASS}).
 * A template part only some documents' templates render (a front page's
 * header variant) is not something every route renders: its classes count
 * as the markup of the documents whose template renders it
 * ({@see self::templatePartMarkups()}), so other routes' copies leave its
 * arms out.
 * An arm can also name only classes the document carries, yet require
 * them on one element where none of its elements combines them: a compound
 * requiring an authored class (one only the document's own elements carry)
 * beside other classes only markup spells. When each of those classes is
 * spelled in the document only in element class lists, and no one list
 * holds them all, the arm matches another route's element, and the copy
 * leaves it out ({@see self::apartRequirements()}).
 *
 * Only a sheet whose bytes are its own is copied: not one delivered through
 * parts or replays, a part itself, one another sheet imports, or one with
 * no document instances. A copy sits beside its sheet and keeps its leading
 * `@import`s, so they resolve and order the same.
 */
final class RouteStylesheetDeliveries
{
    /** Asset field mapping an instance's document source path to the target path delivering it. */
    public const FIELD = 'stylesheet_deliveries';

    private const ROUTE_CLASS = '/^be-rs?-[0-9a-f]+$/D';
    /**
     * Classes WordPress or the engine can put on rendered markup that the
     * block markup does not spell out (body and post classes, alignment,
     * navigation and pagination state): never pruned by absence.
     */
    private const GENERATED_CLASS = '/^(?:wp-|is-|has-|(?!' . self::MINTED_CLASS . ')blocks-engine-|be-|route-class-|editor-|block-editor-|components-|align|screen-reader|skip-link|current|menu|sub-menu|page|post|type-|status-|format-|category-|tag-|taxonomy-|items-justified-|open-on-|size-|attachment-|columns-|logged-in|admin-bar|home$|blog$|archive|single|search|error404|custom-|comment|even$|odd$|depth-|thread-|bypost|byuser|avatar|emoji|children$|sticky|hentry|nav-)/i';
    /**
     * Engine classes the compiler mints from a content hash for the elements
     * it styles (`blocks-engine-subject-class-<hash>`,
     * `blocks-engine-control-<hash>-0`): spelled only in the markup of those
     * elements, never added at render, so they count as authored classes.
     */
    private const MINTED_CLASS = 'blocks-engine-(?:[a-z-]+-[0-9a-f]{12}-\d+|subject-class-[0-9a-f]{12})$';
    /** Rule-match compilation uses ten hash digits, extending on collision. */
    private const COMPILED_CLASS = '/^be-m-[0-9a-f]{10}(?:[0-9a-f]{6}){0,9}$/D';
    /**
     * Classes core's dynamic blocks and template tags render that no block
     * markup spells (post content, image lightbox, navigation overlay,
     * pagination, avatars and comments, term lists). A class no emitted
     * markup names proves conversion consumed it only when it is not one of
     * these.
     */
    private const RENDERED_CLASS = '/^(?:entry-|lightbox-|hidden-by-default$|disable-default-overlay$|always-shown$|photo$|fn$|url$|vcard$|says$|reply$|dots$|next$|prev$|cat-item|more-link$|edit-link$|gallery|pingback$|trackback$|rss-|widget|wpcf7|rich-text$|block-|interface-|edit-)/i';
    /** A class selector's spelling, whole (never cut at a hex escape). */
    private const CLASS_SPELLING = '/(?<!\\\\)\.((?:[\w-]|\\\\[^0-9a-fA-F\s])++)(?![\w\\\\-])/';
    /** A copy saving less than this costs more theme bytes than visitors gain. */
    private const MIN_SAVED_BYTES = 4096;
    /**
     * The theme CSS a route can load before its weight matters: the import
     * loop's per-route `theme_css_weight` limit (90 KB). A route under it
     * with the whole shared sheet gains nothing a copy is written for.
     */
    private const ROUTE_CSS_BUDGET_BYTES = 92160;

    /**
     * @param list<array<string,mixed>> $assets
     * @param array<string,array<string,mixed>> $documentsBySource Every canonical document by source path.
     * @param string|null $shared Everything any route renders beside its own document: parts, templates, patterns, menus, runtime records and the theme. Null leaves authored class arms alone.
     * @param array<string,string> $owned Per document source path, what only that document renders beside its markup (its own runtime entities, see {@see self::documentOwnedEntities()}).
     * @param string|null $sharedRecords The records within $shared (runtime records, the theme, root documents) as opposed to its block markup, whose classes sit inside the body, never on a document root. Null reads all of $shared as records.
     * @param array<string,string> $templateParts Per document source path, the markup of the template parts its template renders that not every document renders (see {@see self::templatePartMarkups()}).
     * @return list<array<string,mixed>>
     */
    public static function specialize(array $assets, array $documentsBySource, ?string $shared = null, array $owned = array(), ?string $sharedRecords = null, array $templateParts = array(), ?StepTimer $timer = null): array
    {
        // Template parts render inside the body like a document's own markup:
        // their classes are never on a document root.
        $entities = $owned;
        foreach ($templateParts as $source => $markup) $owned[(string) $source] = ($owned[(string) $source] ?? '') . "\n" . $markup;
        $partMarkup = implode("\n", $templateParts);
        $rootClasses = $routeClasses = array();
        foreach ($documentsBySource as $source => $document) {
            $classes = preg_split('/\s+/', trim((string) ($document['document_metadata']['root_attributes']['class'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: array();
            $classes = array_values(array_filter($classes, static fn(string $class): bool => 1 === preg_match(self::ROUTE_CLASS, $class)));
            $rootClasses[(string) $source] = array_fill_keys($classes, true);
            $routeClasses += array_fill_keys($classes, true);
        }
        $carried = null === $shared ? null : self::carriedClasses($assets, $documentsBySource, $shared, $owned);
        $elements = null === $carried ? array() : self::elementClassSets($documentsBySource, $carried, $entities, $templateParts);
        $rootTokens = self::rootTokens($assets, $documentsBySource, $shared . "\n" . $partMarkup, $sharedRecords ?? (string) $shared, $entities);
        if (array() === $routeClasses && null === $carried) return $assets;
        $stylesheets = $partTargets = $targets = array();
        foreach ($assets as $index => $asset) {
            $targets[strtolower((string) ($asset['target_path'] ?? ''))] = true;
            foreach ($asset['stylesheet_parts'] ?? array() as $path) $partTargets[(string) $path] = true;
            if ('css' === ($asset['kind'] ?? null) && is_string($asset['content'] ?? null)) $stylesheets[$index] = $asset['content'];
        }
        $sheets = $compiledBySheet = array();
        foreach ($assets as $index => $asset) {
            if (!isset($stylesheets[$index]) || isset($asset['payload_reference']) || 'editor' === ($asset['stylesheet_target'] ?? 'both')
                || empty($asset['stylesheet_instances']) || isset($asset['stylesheet_parts']) || isset($asset['stylesheet_replays']) || isset($asset[self::FIELD])
                || isset($partTargets[(string) ($asset['target_path'] ?? '')])
                || !str_ends_with(strtolower((string) ($asset['target_path'] ?? '')), '.css') || self::imported($asset, $stylesheets, $index)) continue;
            preg_match_all('/(?<!\\\\)\.(be-rs?-[0-9a-f]+)(?![\w\\\\-])/', $asset['content'], $matches);
            $named = array_values(array_filter(array_unique($matches[1]), static fn(string $class): bool => isset($routeClasses[$class])));
            [$authored, $compiled] = null === $carried ? array(array(), array()) : self::routeClassCandidates($asset['content'], $carried);
            if (array() !== $named || array() !== $authored) $sheets[$index] = array($named, $authored);
            if (array() !== $compiled) $compiledBySheet[$index] = $compiled;
        }
        $guarded = null === $carried || null === $sharedRecords || !str_ends_with((string) $shared, $sharedRecords) ? array() : self::excludedGuardArms($assets, $sheets, $documentsBySource, $carried, substr((string) $shared, 0, strlen((string) $shared) - strlen($sharedRecords)), $sharedRecords, $entities, $templateParts, $timer);
        $copies = array();
        foreach ($assets as $index => &$asset) {
            if (!isset($sheets[$index]) && !isset($compiledBySheet[$index])) continue;
            [$named, $authored] = $sheets[$index] ?? array(array(), array());
            $compiled = $compiledBySheet[$index] ?? array();
            $deliveries = $byAbsent = array();
            $requirements = $spelled = null;
            foreach ($asset['stylesheet_instances'] as $instance) {
                $source = is_array($instance) ? ($instance['source_path'] ?? null) : null;
                if (!is_string($source) || !isset($rootClasses[$source]) || isset($deliveries[$source])) continue;
                $absent = array_values(array_filter($named, static fn(string $class): bool => !isset($rootClasses[$source][$class])));
                $present = array_values(array_diff($named, $absent));
                // A document whose markup is not known (an archive root) keeps every authored arm.
                $tokens = $carried['documents'][$source] ?? null;
                $uncarried = null === $tokens ? array() : array_keys(array_filter($authored, static fn(string $class): bool => !isset($tokens[$class])));
                $apart = array() !== $authored && isset($elements[$source]) ? self::apartRequirements($requirements ??= self::compoundRequirements($asset['content'], $spelled = self::spelledClasses($asset['content'], $authored, $carried)), $elements[$source]) : array();
                $excluded = $guarded[$index][$source] ?? array();
                $unmatched = null === $tokens ? array() : array_diff_key($compiled, $tokens);
                $key = implode(' ', $absent) . "\n" . implode(' ', $uncarried) . "\n" . implode(',', array_keys($apart)) . "\n" . hash('sha256', implode("\n", array_keys($excluded))) . "\n" . implode(' ', array_keys($unmatched));
                if (!array_key_exists($key, $byAbsent)) {
                    $required = array_merge($absent, $uncarried);
                    $content = self::withoutRequiredClasses($asset['content'], array_fill_keys($required, true), true);
                    if (isset($sheets[$index])) {
                        $content = self::withoutArmsRequiringApart($content, $apart, $spelled ?? array());
                        $content = self::withoutArms($content, $excluded);
                        $content = self::withoutSatisfiedRootGuards(self::withoutDecidedRootGates(self::withoutArmsExcludingRoot($content, $present), $present, $absent), $rootTokens);
                        // Extra selector compaction belongs to the route copy, not
                        // to shared assets such as the navigation compatibility sheet.
                        $content = CssSpecificityShimCompactor::stylesheet($content, mixedArms: true);
                        // Written-out gates can leave two route variants of one
                        // source rule spelling the same arm: ship it once.
                        $content = (new CssStylesheetTransformer())->withoutRestatedArms(CssSelectorListCompactor::withoutSubsumedArmsInStylesheet($content));
                        $content = CssSelectorListCompactor::mergeClassWhereListsInStylesheet($content);
                    }
                    // Apply the compiled-class proof to the CSS this route
                    // would otherwise receive, not to an undelivered copy.
                    if (!self::worthCopying($asset['content'], $content)) $content = $asset['content'];
                    $pruned = self::withoutRequiredClasses($content, $unmatched, false);
                    if ('' !== trim($pruned)) $content = $pruned;
                    $byAbsent[$key] = self::worthCopying($asset['content'], $content) ? self::copy($asset, $content, $targets, $copies) : null;
                }
                if (null === $byAbsent[$key]) continue;
                $deliveries[$source] = $byAbsent[$key];
                $scope = PageStylesheets::documentScope($documentsBySource[$source]);
                if (!in_array($scope, $copies[$byAbsent[$key]]['scopes'], true)) $copies[$byAbsent[$key]]['scopes'][] = $scope;
            }
            if (array() === $deliveries) continue;
            ksort($deliveries, SORT_STRING);
            $asset[self::FIELD] = $deliveries;
        }
        unset($asset);
        return array_merge(array_values($assets), array_values($copies));
    }

    private static function worthCopying(string $original, string $content): bool
    {
        return strlen($original) - strlen($content) >= self::MIN_SAVED_BYTES && '' !== trim($content);
    }

    /** @param array<string,true> $set */
    private static function withoutRequiredClasses(string $css, array $set, bool $compactGuards): string
    {
        if (array() === $set) return $css;
        // A framework sheet's uncarried classes can outgrow a regex alternation.
        return AbsentCarrierSelectors::withoutArmsRequiring($css, static function (string $text) use ($set, $compactGuards): bool {
            if (!$compactGuards) $text = CssSyntaxScanner::withoutComments($text);
            return preg_match_all(self::CLASS_SPELLING, $text, $found) > 0 && array() !== array_intersect_key(array_flip($found[1]), $set);
        }, $compactGuards);
    }

    /**
     * Per stylesheet and document whose markup is known, the sorted guarded
     * arms the document's own values exclude ({@see ExcludedGuardArms}). A
     * document's markup is indexed once and read against every sheet
     * delivered to it before the next document's is indexed. The common
     * markup's index is shared; each sheet's arms are read once.
     *
     * @param list<array<string,mixed>> $assets
     * @param array<int,mixed> $sheets The assets a copy can be specialized for, by index.
     * @param array<string,array<string,mixed>> $documentsBySource
     * @param array{documents:array<string,array<string,true>>,scripts:string} $carried
     * @param string $common The block markup every route renders.
     * @param array<string,string> $entities
     * @param array<string,string> $templateParts
     * @return array<int,array<string,array<string,true>>>
     */
    private static function excludedGuardArms(array $assets, array $sheets, array $documentsBySource, array $carried, string $common, string $records, array $entities, array $templateParts, ?StepTimer $timer): array
    {
        $bySource = array();
        foreach ($sheets as $index => $_) {
            foreach ($assets[$index]['stylesheet_instances'] as $instance) {
                $source = is_array($instance) ? ($instance['source_path'] ?? null) : null;
                if (is_string($source) && isset($carried['documents'][$source])) $bySource[$source][$index] = true;
            }
        }
        $generated = static fn(string $class): bool => 1 === preg_match(self::GENERATED_CLASS, $class) && !EngineMarker::isSelectorHook($class);
        $guarded = $arms = $reliable = array();
        $sharedIndex = null;
        $done = 0;
        $total = count($bySource);
        if ($total > 0) $timer?->progress('compose.site_plan.asset_writes.route_guards', 0, $total);
        foreach ($bySource as $source => $indexes) {
            $markup = (string) $documentsBySource[$source]['canonical_block_markup'] . "\n" . ($templateParts[$source] ?? '') . "\n";
            if (count($bySource) > 1 && '' !== $common) $sharedIndex ??= new ExcludedGuardArms($common);
            $document = null === $sharedIndex ? new ExcludedGuardArms($markup . $common) : new ExcludedGuardArms($markup, $sharedIndex);
            $loose = self::tokens($records . "\n" . json_encode($documentsBySource[$source]['document_metadata'] ?? null, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n" . ($entities[$source] ?? ''));
            foreach ($indexes as $index => $_) {
                $content = (string) $assets[$index]['content'];
                $excluded = $document->excluded($arms[$index] ??= ExcludedGuardArms::arms($content), array_diff_key($reliable[$index] ??= self::markupOnlyClasses($content, $carried), $loose), $carried['scripts'], $generated);
                ksort($excluded, SORT_STRING);
                $guarded[$index][(string) $source] = $excluded;
            }
            $timer?->progress('compose.site_plan.asset_writes.route_guards', ++$done, $total);
        }
        return $guarded;
    }

    /**
     * Runtime declarations split into what every route can render and the
     * entities a single document owns: an entity whose source path and every
     * binding's source path name one canonical document is rendered at those
     * bindings only, inside that document's blocks. Entities owned by a part,
     * a template or no known document stay shared, as does everything else
     * in their declarations.
     *
     * @param list<array<string,mixed>> $declarations
     * @param array<string,array<string,mixed>> $documentsBySource
     * @return array{shared:list<array<string,mixed>>,documents:array<string,string>}
     */
    public static function documentOwnedEntities(array $declarations, array $documentsBySource): array
    {
        $owned = array();
        foreach ($declarations as &$declaration) {
            if (!is_array($declaration) || !is_array($declaration['payload']['entities'] ?? null)) continue;
            $kept = array();
            foreach ($declaration['payload']['entities'] as $key => $entity) {
                $source = is_array($entity) ? ($entity['source_path'] ?? null) : null;
                $bindings = is_array($entity) ? ($entity['bindings'] ?? null) : null;
                $own = is_string($source) && isset($documentsBySource[$source]) && is_array($bindings) && array() !== $bindings;
                foreach ($own ? $bindings : array() as $binding) {
                    if (!is_array($binding) || ($binding['source_path'] ?? null) !== $source) $own = false;
                }
                if (!$own) {
                    $kept[$key] = $entity;
                    continue;
                }
                $owned[$source][] = $entity;
            }
            $declaration['payload']['entities'] = array_is_list($declaration['payload']['entities']) ? array_values($kept) : $kept;
        }
        unset($declaration);
        $documents = array();
        foreach ($owned as $source => $entities) $documents[(string) $source] = (string) json_encode($entities, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return array('shared' => $declarations, 'documents' => $documents);
    }

    /**
     * Template part markup split into what every route renders and, per
     * document, the parts only some documents' templates render. Each
     * document's template is resolved through the template hierarchy (the
     * front page's `front-page`, then its assigned template, `page-<slug>`
     * or `single-<type>-<slug>`, `page` or `single-<type>` and `single`,
     * `singular`, `index`), and the parts it references, through nested
     * parts too, are the parts it renders. A part stays shared when every
     * document renders it, when no template references it, or when
     * $referencing (pages, patterns, menus: markup outside templates and
     * parts) does. A document whose template is not known (an archive root)
     * renders every part.
     *
     * @param list<array<string,mixed>> $parts
     * @param list<array<string,mixed>> $templates
     * @param array<string,array<string,mixed>> $documentsBySource
     * @return array{shared:list<string>,documents:array<string,string>}
     */
    public static function templatePartMarkups(array $parts, array $templates, array $documentsBySource, string $referencing): array
    {
        $markups = $references = array();
        foreach ($parts as $part) {
            if (is_string($part['slug'] ?? null) && is_string($part['canonical_block_markup'] ?? null)) $markups[$part['slug']] = $part['canonical_block_markup'];
        }
        $templateMarkups = array();
        foreach ($templates as $template) {
            if (is_string($template['slug'] ?? null) && is_string($template['canonical_block_markup'] ?? null)) $templateMarkups[$template['slug']] = $template['canonical_block_markup'];
        }
        $direct = static function (string $markup): array {
            preg_match_all('/<!--\s+wp:template-part\s+(\{.*?\})\s+\/?-->/s', $markup, $matches);
            $slugs = array();
            foreach ($matches[1] as $json) {
                $attributes = json_decode($json, true);
                if (is_string($attributes['slug'] ?? null)) $slugs[$attributes['slug']] = true;
            }
            return $slugs;
        };
        foreach ($markups as $slug => $markup) $references[$slug] = $direct($markup);
        $closure = static function (array $slugs) use ($references): array {
            $queue = array_keys($slugs);
            while (array() !== $queue) {
                $slug = (string) array_pop($queue);
                foreach ($references[$slug] ?? array() as $nested => $_) {
                    if (isset($slugs[$nested])) continue;
                    $slugs[$nested] = true;
                    $queue[] = (string) $nested;
                }
            }
            return $slugs;
        };
        $rendered = $templated = array();
        foreach ($templateMarkups as $slug => $markup) $templated += $closure($direct($markup));
        $shared = $closure($direct($referencing)) + array_diff_key($markups, $templated);
        foreach ($documentsBySource as $source => $document) {
            $template = self::documentTemplate($document, $templateMarkups);
            $rendered[(string) $source] = null === $template ? $markups : $closure($direct($templateMarkups[$template]));
        }
        foreach ($markups as $slug => $_) {
            if (array() !== array_filter($rendered, static fn(array $slugs): bool => !isset($slugs[$slug]))) continue;
            $shared[$slug] = true;
        }
        $documents = array();
        foreach ($rendered as $source => $slugs) {
            $own = array_intersect_key($markups, array_diff_key($slugs, $shared));
            if (array() !== $own) $documents[$source] = implode("\n", $own);
        }
        return array('shared' => array_values(array_intersect_key($markups, $shared)), 'documents' => $documents);
    }

    /**
     * The template slug WordPress renders $document with, or null when the
     * document is not a page or post (an archive root).
     *
     * @param array<string,mixed> $document
     * @param array<string,string> $templates By slug.
     */
    private static function documentTemplate(array $document, array $templates): ?string
    {
        $type = $document['post_type'] ?? null;
        $slug = $document['slug'] ?? null;
        if (!is_string($type) || '' === $type || !is_string($slug) || '' === $slug) return null;
        $chain = array();
        if (!empty($document['entrypoint'])) $chain[] = 'front-page';
        $assigned = $document['route_template'] ?? $document['metadata']['post_meta']['_wp_page_template'] ?? null;
        if (is_string($assigned) && !in_array($assigned, array('', 'default'), true)) $chain[] = $assigned;
        $chain = array_merge($chain, 'page' === $type ? array('page-' . $slug, 'page') : array('single-' . $type . '-' . $slug, 'single-' . $type, 'single'), array('singular', 'index'));
        foreach ($chain as $candidate) if (isset($templates[$candidate])) return $candidate;
        return null;
    }

    /**
     * The assets without the route copies of a sheet that buy nothing: every
     * route the copies serve stays within {@see ROUTE_CSS_BUDGET_BYTES} when
     * it loads the whole shared sheet instead, and the copies together add
     * more theme bytes than they save across those routes (each counted
     * once). Each such route loads the shared sheet again, as the frame
     * fallback already does, so a small site ships one sheet rather than one
     * near-full copy per route.
     *
     * @param list<array<string,mixed>> $assets
     * @param list<array<string,mixed>> $pages
     * @param list<array<string,mixed>> $rootDocuments
     * @return list<array<string,mixed>>
     */
    public static function withoutUnneededCopies(array $assets, array $pages, array $rootDocuments = array()): array
    {
        $bytes = array();
        foreach ($assets as $asset) $bytes[(string) ($asset['target_path'] ?? '')] = is_string($asset['content'] ?? null) ? strlen($asset['content']) : (int) ($asset['size_bytes'] ?? 0);
        $plan = array('assets' => $assets, 'pages' => $pages, 'theme' => array('document_roots' => $rootDocuments));
        $weights = $dropped = array();
        foreach ($assets as $index => $asset) {
            if (empty($asset[self::FIELD])) continue;
            $shared = $bytes[(string) $asset['target_path']];
            $copies = array_unique(array_values($asset[self::FIELD]));
            $saved = 0;
            foreach ($asset[self::FIELD] as $copy) $saved += $shared - $bytes[$copy];
            if ($saved > array_sum(array_map(static fn(string $copy): int => $bytes[$copy], $copies))) continue;
            foreach ($asset[self::FIELD] as $source => $copy) {
                $weights[$source] ??= array_sum(array_map(static fn(array $sheet): int => 'editor' === $sheet['stylesheet_target'] ? 0 : $bytes[$sheet['target_path']] ?? 0, ThemeBootstrap::documentStylesheets($plan, (string) $source)));
                if ($weights[$source] - $bytes[$copy] + $shared > self::ROUTE_CSS_BUDGET_BYTES) continue 2;
            }
            foreach ($asset[self::FIELD] as $source => $copy) $weights[$source] += $shared - $bytes[$copy];
            $dropped += array_fill_keys($copies, true);
            unset($assets[$index][self::FIELD]);
        }
        if (array() === $dropped) return $assets;
        return array_values(array_filter($assets, static fn(array $asset): bool => !isset($dropped[(string) ($asset['target_path'] ?? '')])));
    }

    /**
     * Target paths only ever delivered through another asset's instances.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<string,true>
     */
    public static function deliveryTargets(array $assets): array
    {
        $targets = array();
        foreach ($assets as $asset) foreach ($asset[self::FIELD] ?? array() as $target) $targets[(string) $target] = true;
        return $targets;
    }

    /**
     * The copy delivering $content for $asset, beside it so relative URLs
     * resolve the same; copies with the same bytes are one resource.
     *
     * @param array<string,mixed> $asset
     * @param array<string,true> $targets
     * @param array<string,array<string,mixed>> $copies
     */
    private static function copy(array $asset, string $content, array &$targets, array &$copies): ?string
    {
        $target = (string) $asset['target_path'];
        $hash = hash('sha256', $target . "\0" . $content);
        for ($length = 12; $length <= 64; ++$length) {
            $suffix = '.route-' . substr($hash, 0, $length) . '.css';
            $path = substr($target, 0, -4) . $suffix;
            if (isset($copies[$path])) return $path;
            if (!isset($targets[strtolower($path)])) break;
        }
        if (!isset($path) || isset($targets[strtolower($path)])) return null;
        $targets[strtolower($path)] = true;
        $copy = CompiledAssets::withRewrittenTextContent($asset, $content);
        $copy['path'] = $copy['target_path'] = $path;
        $copy['source_path'] = (string) preg_replace('/\.css$/i', '', (string) $asset['source_path']) . $suffix;
        // URLs inside the copy still resolve against the source sheet's origin.
        $copy['reference_origin'] = $asset['reference_origin'] ?? $asset['source_path'];
        $copy['token'] = 'asset-' . substr(hash('sha256', $path), 0, 16);
        $copy['reconciliation_identity'] = WordPressSitePlan::identity('asset', $copy['source_path'], $path);
        // Scoped to the documents it delivers; it is enqueued only in their
        // stead (see ThemeBootstrap), never on its own.
        $copy['scopes'] = array();
        unset($copy['stylesheet_instances'], $copy['stylesheet_parent'], $copy['stylesheet_inline_order'], $copy['frame_fallback'], $copy['frame_fallback_handle'], $copy['references'], $copy['inline_references']);
        $copies[$path] = $copy;
        return $path;
    }

    /**
     * The stylesheet without selector arms whose document root compound
     * excludes a route class the root carries (`:root:not(.be-rs-…)`,
     * `:root.be-r:not(.be-r-…,…)`): on that root such an arm matches
     * nothing. Each such exclusion is read as a required stand-in class, so
     * {@see AbsentCarrierSelectors::withoutArmsRequiring()} decides which
     * arms (and `:where()`/`:is()` alternatives) die exactly as it does for
     * an absent class; stand-ins left where they decide nothing (inside
     * `:not()` or `:has()`) are restored.
     *
     * @param list<string> $present Route classes the root carries.
     */
    private static function withoutArmsExcludingRoot(string $css, array $present): string
    {
        if (array() === $present || !str_contains($css, ':not(.be-r')) return $css;
        $present = array_fill_keys($present, true);
        $nonce = substr(hash('sha256', $css), 0, 12);
        $excluded = array();
        $marked = preg_replace_callback(
            '/(?<![\w\\\\-]):root(\.be-r(?![\w\\\\-]))?\K:not\(((?:\.be-rs?-[0-9a-f]+)(?:,\.be-rs?-[0-9a-f]+)*)\)/',
            static function (array $match) use ($present, $nonce, &$excluded): string {
                foreach (explode(',', $match[2]) as $class) {
                    if (!isset($present[substr($class, 1)])) continue;
                    $stand = '.be-root-excludes-' . $nonce . '-' . count($excluded);
                    $excluded[$stand] = $match[0];
                    return $stand;
                }
                return $match[0];
            },
            $css
        );
        if (null === $marked || array() === $excluded) return $css;
        $pruned = AbsentCarrierSelectors::withoutArmsRequiring($marked, '/\.be-root-excludes-' . $nonce . '-\d+(?![\w-])/');
        return preg_replace_callback('/\.be-root-excludes-' . $nonce . '-\d+(?![\w-])/', static fn(array $match): string => $excluded[$match[0]], $pruned) ?? $css;
    }

    /**
     * The stylesheet with each root route gate the copy's root already
     * decides written out. Every arm left after pruning can only require a
     * route class the root carries (`:root.be-rs-…`, `:root:is(.be-r-…)`) or
     * exclude one it does not (`:root:not(.be-rs-…)`): on this root those
     * tests always hold, yet each is spelled once per arm. Each decided test
     * leaves its `:root` compound, and a subject guard reduced to
     * `:where(:root,:root *)` (true of every element of the document) leaves
     * its compound; zero-weight `:where()` means no specificity changes.
     * Tests on undecided classes stay as they are.
     *
     * @param list<string> $present Route classes the root carries.
     * @param list<string> $absent Route classes the root does not carry.
     */
    private static function withoutDecidedRootGates(string $css, array $present, array $absent): string
    {
        if (!str_contains($css, ':root')) return $css;
        $present = array_fill_keys($present, true);
        $absent = array_fill_keys($absent, true);
        $class = '\.be-rs?-[0-9a-f]+(?![\w\\\\-])';
        $rewritten = preg_replace_callback(
            '/(?<![\w\\\\-]):root((?:\.be-r(?![\w\\\\-])|' . $class . '|:(?:is|where|not)\(' . $class . '(?:,' . $class . ')*\))+)/',
            static function (array $match) use ($present, $absent): string {
                preg_match_all('/\.be-r(?![\w\\\\-])|\.be-rs?-[0-9a-f]+|:(?:is|where|not)\([^()]*\)/', $match[1], $pieces);
                $kept = '';
                foreach ($pieces[0] as $piece) {
                    preg_match_all('/\.(be-rs?-[0-9a-f]+)/', $piece, $named);
                    $classes = $named[1];
                    $decided = array() !== $classes && (str_starts_with($piece, ':not(')
                        ? array() === array_filter($classes, static fn(string $name): bool => !isset($absent[$name]))
                        : array() !== array_filter($classes, static fn(string $name): bool => isset($present[$name])));
                    if (!$decided) $kept .= $piece;
                }
                return ':root' . $kept;
            },
            $css
        );
        if (null === $rewritten) return $css;
        // Only a guard trailing a compound leaves it; a lone one is a compound.
        return preg_replace('/(?<=[\w)\]*-]):where\(:root,:root \*\)/', '', $rewritten) ?? $rewritten;
    }

    /**
     * The stylesheet without the root guards a written-out route gate leaves
     * where they always hold. Once its route classes are decided, a gate
     * reads `:where(:root) X` (X's leading compound is not the root) or
     * `X:where(:root *)` (the compound wearing it is not the root). A
     * compound after a combinator has a parent or a previous sibling, so it
     * is never the root; nor is one requiring a type, class or id no document
     * root can carry ({@see CssStylesheetTransformer::compoundMayMatchRoot()}).
     * There the guard is true of every element it tests, and it weighs
     * nothing, so leaving it out changes neither matching nor specificity.
     * With no known root tokens (a script whose bytes are not known could
     * add any class) only guards after a combinator leave.
     *
     * @param array<string,true>|null $rootTokens
     */
    private static function withoutSatisfiedRootGuards(string $css, ?array $rootTokens): string
    {
        if (!str_contains($css, ':where(:root')) return $css;
        return (new CssStylesheetTransformer())->transform($css, static function (string $prelude, string $body, array $ancestors) use ($rootTokens): string {
            if (!str_contains($prelude, ':where(:root) ') && !str_contains($prelude, ':where(:root *)')) return $prelude;
            foreach ($ancestors as $ancestor) if (1 === preg_match('/^@scope\b/i', $ancestor)) return $prelude;
            $arms = CssStylesheetTransformer::splitSelectorList($prelude);
            if (null === $arms) return $prelude;
            $changed = false;
            foreach ($arms as &$arm) {
                $satisfied = self::withoutSatisfiedArmGuards(trim($arm), $rootTokens);
                if ($satisfied === trim($arm)) continue;
                $arm = $satisfied;
                $changed = true;
            }
            unset($arm);
            return $changed ? implode(',', array_map('trim', $arms)) : $prelude;
        });
    }

    /** @param array<string,true>|null $rootTokens */
    private static function withoutSatisfiedArmGuards(string $arm, ?array $rootTokens): string
    {
        if (str_contains($arm, '&')) return $arm;
        $notRoot = static fn(int $index, string $compound): bool => $index > 0 || (null !== $rootTokens && '' !== $compound && !CssStylesheetTransformer::compoundMayMatchRoot($compound, $rootTokens));
        // A leading `:where(:root) ` ancestor: its descendant is not the root.
        while (str_starts_with($arm, ':where(:root) ')) {
            $rest = ltrim(substr($arm, strlen(':where(:root) ')));
            // `:where(:root) > X` (a child of the root) is no descendant guard.
            if ('' === $rest || str_contains('>+~|', $rest[0])) break;
            $tokens = CssSelectorTokenizer::tokenize($rest);
            if (!$tokens['supported'] || array() === $tokens['compounds'] || !$notRoot(0, self::withoutSubjectGuards($tokens['compounds'][0]))) break;
            $arm = $rest;
        }
        if (!str_contains($arm, ':where(:root *)')) return $arm;
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if (!$tokens['supported']) return $arm;
        // Rewrite from the right so earlier spans stay valid.
        for ($index = count($tokens['compounds']) - 1; $index >= 0; --$index) {
            $compound = $tokens['compounds'][$index];
            $bare = self::withoutSubjectGuards($compound);
            if ($bare === $compound || '' === $bare || !$notRoot($index, $bare)) continue;
            $span = $tokens['compound_spans'][$index];
            $arm = substr($arm, 0, $span['start']) . $bare . substr($arm, $span['end']);
        }
        return $arm;
    }

    /** $compound without its top-level `:where(:root *)` guards (none inside parentheses or strings). */
    private static function withoutSubjectGuards(string $compound): string
    {
        $guard = ':where(:root *)';
        $out = '';
        $depth = 0;
        $quote = null;
        for ($i = 0, $length = strlen($compound); $i < $length; ++$i) {
            $char = $compound[$i];
            if ('\\' === $char) {
                $out .= substr($compound, $i, 2);
                ++$i;
                continue;
            }
            if (null !== $quote) {
                if ($char === $quote) $quote = null;
            } elseif ('"' === $char || "'" === $char) {
                $quote = $char;
            } elseif ('(' === $char || '[' === $char) {
                ++$depth;
            } elseif (')' === $char || ']' === $char) {
                --$depth;
            } elseif (0 === $depth && ':' === $char && str_starts_with(substr($compound, $i), $guard)) {
                $i += strlen($guard) - 1;
                continue;
            }
            $out .= $char;
        }
        return $out;
    }

    /**
     * Every `[\w-]+` run some document root can carry: each document's root
     * classes and id and metadata, the shared records and each document's
     * own runtime entities, the shipped scripts, and the inline scripts and
     * event handlers of every document's and shared markup (classes block
     * markup spells sit inside the body, never on the root). Null when a
     * shipped script's bytes are not known.
     *
     * @param list<array<string,mixed>> $assets
     * @param array<string,array<string,mixed>> $documentsBySource
     * @param array<string,string> $owned
     * @return array<string,true>|null
     */
    private static function rootTokens(array $assets, array $documentsBySource, string $shared, string $records, array $owned): ?array
    {
        $text = $records . "\n" . implode("\n", $owned);
        $markups = array($shared);
        foreach ($assets as $asset) {
            if ('css' === ($asset['kind'] ?? null) || !empty($asset['binary'])) continue;
            $script = in_array($asset['kind'] ?? null, array('js', 'script', 'html', 'json'), true) || 1 === preg_match('/\.(?:m?js|html?|json)$/i', (string) ($asset['target_path'] ?? $asset['source_path'] ?? ''));
            if (!$script) continue;
            if (!is_string($asset['content'] ?? null) || isset($asset['payload_reference'])) return null;
            $text .= "\n" . $asset['content'];
        }
        foreach ($documentsBySource as $document) {
            $text .= "\n" . (string) json_encode($document['document_metadata'] ?? null, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $markups[] = (string) ($document['canonical_block_markup'] ?? '');
        }
        foreach ($markups as $markup) {
            if (preg_match_all('/<script\b[^>]*>(.*?)(?:<\/script\s*>|$)/is', $markup, $scripts)) $text .= "\n" . implode("\n", $scripts[1]);
            if (preg_match_all('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\')/i', $markup, $handlers)) $text .= "\n" . implode("\n", $handlers[1]);
        }
        preg_match_all('/[\w-]+/', $text, $runs);
        return array_fill_keys($runs[0], true);
    }

    /**
     * The classes each document's own markup and root name, those every
     * route renders, and the shipped scripts' text; null when a script's
     * bytes are not known, since it could add any class. What only a
     * document renders beside its markup ($owned) counts as its markup.
     *
     * @param list<array<string,mixed>> $assets
     * @param array<string,array<string,mixed>> $documentsBySource
     * @param array<string,string> $owned
     * @return array{documents:array<string,array<string,true>>,elsewhere:array<string,true>,shared:array<string,true>,scripts:string}|null
     */
    private static function carriedClasses(array $assets, array $documentsBySource, string $shared, array $owned = array()): ?array
    {
        $scripts = '';
        foreach ($assets as $asset) {
            if ('css' === ($asset['kind'] ?? null) || !empty($asset['binary'])) continue;
            $script = in_array($asset['kind'] ?? null, array('js', 'script', 'html', 'json'), true) || 1 === preg_match('/\.(?:m?js|html?|json)$/i', (string) ($asset['target_path'] ?? $asset['source_path'] ?? ''));
            if (!$script) continue;
            if (!is_string($asset['content'] ?? null) || isset($asset['payload_reference'])) return null;
            $scripts .= "\n" . $asset['content'];
        }
        $documents = $elsewhere = array();
        foreach ($documentsBySource as $source => $document) {
            if (!is_string($document['canonical_block_markup'] ?? null)) continue;
            $tokens = self::tokens($document['canonical_block_markup'] . "\n" . (string) json_encode($document['document_metadata'] ?? null, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n" . ($owned[(string) $source] ?? ''));
            $elsewhere += $tokens;
            // A document that renders other posts' content can carry their classes.
            if (1 === preg_match('/<!--\s+wp:(?:query|post-content|post-excerpt|latest-posts)[\s\/]/', $document['canonical_block_markup'])) continue;
            $documents[(string) $source] = $tokens;
        }
        return array('documents' => $documents, 'elsewhere' => $elsewhere, 'shared' => self::tokens($shared . "\n" . $scripts), 'scripts' => $scripts);
    }

    /**
     * The sheet's class selectors (as spelled in it) naming an authored class
     * some document carries, or one conversion consumed (no emitted markup
     * names it, and WordPress does not render it), but nothing every route
     * renders and no script. Compiled classes need positive document evidence
     * and are returned separately so they never enter the authored proofs.
     *
     * @param array{documents:array<string,array<string,true>>,elsewhere:array<string,true>,shared:array<string,true>,scripts:string} $carried
     * @return array{array<string,string>,array<string,true>} Authored spellings to classes, then compiled class set.
     */
    private static function routeClassCandidates(string $css, array $carried): array
    {
        $preludes = '';
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude) use (&$preludes): void {
            $preludes .= $prelude . "\n";
        });
        preg_match_all(self::CLASS_SPELLING, $preludes, $matches);
        $classes = $compiled = array();
        foreach (array_unique($matches[1]) as $spelling) {
            $class = (string) preg_replace('/\\\\(.)/s', '$1', $spelling);
            if (isset($carried['shared'][$class]) || str_contains($carried['scripts'], $class)) continue;
            if ($spelling === $class && isset($carried['elsewhere'][$class]) && 1 === preg_match(self::COMPILED_CLASS, $class)) {
                $compiled[$class] = true;
                continue;
            }
            if (1 === preg_match('/^-?\d/', $class) || (1 === preg_match(self::GENERATED_CLASS, $class) && !EngineMarker::isSelectorHook($class))) continue;
            // Named by no document: consumed by conversion, unless WordPress renders it.
            if (!isset($carried['elsewhere'][$class]) && 1 === preg_match(self::RENDERED_CLASS, $class)) continue;
            $classes[$spelling] = $class;
        }
        return array($classes, $compiled);
    }

    /**
     * Per document whose markup is known, the class sets its elements carry:
     * each `class` attribute and each block `className` of its own markup
     * and of the template parts only its template renders is one element's
     * classes. A class spelled anywhere else in what the document renders
     * (its root and metadata, its own runtime entities, markup outside those
     * attributes) is loose: it may sit on an element beside any other class.
     *
     * @param array<string,array<string,mixed>> $documentsBySource
     * @param array{documents:array<string,array<string,true>>} $carried
     * @param array<string,string> $entities
     * @param array<string,string> $templateParts
     * @return array<string,array{sets:list<array<string,true>>,loose:array<string,true>}>
     */
    private static function elementClassSets(array $documentsBySource, array $carried, array $entities, array $templateParts): array
    {
        $elements = array();
        foreach ($carried['documents'] as $source => $_) {
            $document = $documentsBySource[$source] ?? null;
            if (!is_array($document) || !is_string($document['canonical_block_markup'] ?? null)) continue;
            $sets = array();
            $rest = preg_replace_callback(
                '/(?<![\w-])class\s*=\s*(?:"([^"]*)"|\'([^\']*)\')|"className"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/i',
                static function (array $match) use (&$sets): string {
                    $value = isset($match[3]) ? json_decode('"' . $match[3] . '"') : html_entity_decode('' !== $match[1] ? $match[1] : ($match[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if (!is_string($value)) return $match[0];
                    $sets[] = array_fill_keys(preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
                    return ' ';
                },
                $document['canonical_block_markup'] . "\n" . ($templateParts[$source] ?? '')
            );
            if (null === $rest) continue;
            $rest .= "\n" . json_encode($document['document_metadata'] ?? null, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n" . ($entities[$source] ?? '');
            $elements[(string) $source] = array('sets' => $sets, 'loose' => self::tokens($rest));
        }
        return $elements;
    }

    /**
     * The classes the sheet's selectors name that only markup spelling them
     * puts on an element (true for an authored class, false for one shared
     * markup spells too): not ones WordPress or the engine add at render,
     * and none a shipped script names.
     *
     * @param array<string,string> $authored Spelling => class.
     * @param array{scripts:string} $carried
     * @return array<string,bool>
     */
    private static function spelledClasses(string $css, array $authored, array $carried): array
    {
        $spelled = array_fill_keys(array_values($authored), true);
        if (array() === $spelled) return $spelled;
        $preludes = '';
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude) use (&$preludes): void {
            $preludes .= $prelude . "\n";
        });
        preg_match_all(self::CLASS_SPELLING, $preludes, $matches);
        foreach (array_unique($matches[1]) as $spelling) {
            $class = (string) preg_replace('/\\\\(.)/s', '$1', $spelling);
            if (isset($spelled[$class]) || 1 === preg_match('/^-?\d/', $class) || (1 === preg_match(self::GENERATED_CLASS, $class) && !EngineMarker::isSelectorHook($class))
                || 1 === preg_match(self::RENDERED_CLASS, $class) || str_contains($carried['scripts'], $class)) continue;
            $spelled[$class] = false;
        }
        return $spelled;
    }

    /**
     * The spelled classes each compound of the sheet's selector arms
     * requires together, where it requires two or more and one of them is
     * authored: only this document's own elements can carry an authored
     * class, so one of them must carry all the others too. A required class
     * is one outside any functional pseudo-class or attribute test, or one
     * of a lone `:is()`/`:where()` alternative that is itself one compound.
     *
     * @param array<string,bool> $spelled See {@see self::spelledClasses()}.
     * @return array<string,list<string>> Sorted classes joined by a space => the classes.
     */
    private static function compoundRequirements(string $css, array $spelled): array
    {
        $requirements = array();
        if (!in_array(true, $spelled, true)) return $requirements;
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude) use ($spelled, &$requirements): void {
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
                foreach (self::armRequirements(trim($arm), $spelled) as $key => $classes) $requirements[$key] = $classes;
            }
        });
        return $requirements;
    }

    /**
     * @param array<string,bool> $spelled
     * @return array<string,list<string>>
     */
    private static function armRequirements(string $arm, array $spelled): array
    {
        if (str_contains($arm, '&')) return array();
        $tokens = CssSelectorTokenizer::tokenize($arm);
        if (!$tokens['supported']) return array();
        $requirements = array();
        foreach ($tokens['compounds'] as $compound) {
            $classes = array_intersect_key($spelled, self::compoundClasses($compound));
            if (count($classes) < 2 || !in_array(true, $classes, true)) continue;
            $classes = array_map('strval', array_keys($classes));
            sort($classes, SORT_STRING);
            $requirements[implode(' ', $classes)] = $classes;
        }
        return $requirements;
    }

    /**
     * The classes an element matching $compound must carry.
     *
     * @return list<string>
     */
    public static function requiredClasses(string $compound): array
    {
        return array_values(self::compoundClasses($compound));
    }

    /**
     * The classes the sheet's selectors name that only markup spelling them
     * puts on an element: not ones WordPress or the engine add at render
     * and none a shipped script names.
     *
     * @param array{scripts:string} $carried
     * @return array<string,true>
     */
    private static function markupOnlyClasses(string $css, array $carried): array
    {
        $preludes = '';
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude) use (&$preludes): void {
            $preludes .= $prelude . "\n";
        });
        preg_match_all(self::CLASS_SPELLING, $preludes, $matches);
        $classes = array();
        foreach (array_unique($matches[1]) as $spelling) {
            $class = (string) preg_replace('/\\\\(.)/s', '$1', $spelling);
            if (1 === preg_match('/^-?\d/', $class) || (1 === preg_match(self::GENERATED_CLASS, $class) && !EngineMarker::isSelectorHook($class))
                || 1 === preg_match(self::RENDERED_CLASS, $class) || str_contains($carried['scripts'], $class)) continue;
            $classes[$class] = true;
        }
        return $classes;
    }

    /**
     * The stylesheet without the selector arms in $arms (trimmed text).
     *
     * @param array<string,true> $arms
     */
    private static function withoutArms(string $css, array $arms): string
    {
        if (array() === $arms) return $css;
        return (new CssStylesheetTransformer())->transformStyleRules($css, static function (string $prelude, string $body) use ($arms): string {
            $list = CssStylesheetTransformer::splitSelectorList($prelude);
            if (null === $list) return $prelude . '{' . $body . '}';
            $kept = array_values(array_filter(array_map('trim', $list), static fn(string $arm): bool => !isset($arms[$arm])));
            if (array() === $kept) return '';
            if (count($kept) === count($list)) return $prelude . '{' . $body . '}';
            return implode(',', $kept) . '{' . $body . '}';
        });
    }

    /**
     * The classes an element matching $compound must carry.
     *
     * @return array<string,string> Class => class.
     */
    private static function compoundClasses(string $compound): array
    {
        $top = '';
        $classes = array();
        $length = strlen($compound);
        for ($i = 0; $i < $length; ++$i) {
            $char = $compound[$i];
            if ('\\' === $char) {
                $top .= substr($compound, $i, 2);
                ++$i;
                continue;
            }
            $function = ':' === $char && 1 === preg_match('/\G:{1,2}([\w-]+)\(/A', $compound, $match, 0, $i);
            if ('[' !== $char && '(' !== $char && !$function) {
                $top .= $char;
                continue;
            }
            // Skip the bracketed group, honouring escapes and quotes.
            $open = $function ? $i + strlen($match[0]) : $i + 1;
            $depth = 1;
            $quote = null;
            for ($end = $open; $end < $length && $depth > 0; ++$end) {
                $c = $compound[$end];
                if ('\\' === $c) ++$end;
                elseif (null !== $quote) { if ($c === $quote) $quote = null; }
                elseif ('"' === $c || "'" === $c) $quote = $c;
                elseif ('(' === $c || '[' === $c) ++$depth;
                elseif (')' === $c || ']' === $c) --$depth;
            }
            // An unbalanced group: claim nothing about it.
            if (0 !== $depth) return array();
            if ($function && in_array(strtolower($match[1]), array('is', 'where', 'matches', '-webkit-any', '-moz-any'), true)) {
                $alternatives = CssStylesheetTransformer::splitSelectorList(substr($compound, $open, $end - 1 - $open));
                if (null !== $alternatives && 1 === count($alternatives)) {
                    $inner = CssSelectorTokenizer::tokenize(trim($alternatives[0]));
                    if ($inner['supported'] && 1 === count($inner['compounds']) && array() === $inner['combinators']) $classes += self::compoundClasses($inner['compounds'][0]);
                }
            }
            $i = $end - 1;
        }
        preg_match_all(self::CLASS_SPELLING, $top, $matches);
        foreach ($matches[1] as $spelling) {
            $class = (string) preg_replace('/\\\\(.)/s', '$1', $spelling);
            $classes[$class] = $class;
        }
        return $classes;
    }

    /**
     * The requirements no element of the document can meet: each of their
     * classes is spelled only in element class lists, and no one element's
     * list holds them all.
     *
     * @param array<string,list<string>> $requirements
     * @param array{sets:list<array<string,true>>,loose:array<string,true>} $elements
     * @return array<string,true>
     */
    private static function apartRequirements(array $requirements, array $elements): array
    {
        $apart = array();
        foreach ($requirements as $key => $classes) {
            $need = array_fill_keys($classes, true);
            if (array() !== array_intersect_key($need, $elements['loose'])) continue;
            foreach ($elements['sets'] as $set) {
                if (array() === array_diff_key($need, $set)) continue 2;
            }
            $apart[$key] = true;
        }
        ksort($apart, SORT_STRING);
        return $apart;
    }

    /**
     * The stylesheet without selector arms one of whose compounds requires
     * authored classes no element of the document carries together: each
     * class names some element, so pruning by absence keeps the arm, yet the
     * arm matches nothing there (another route's element combines them).
     *
     * @param array<string,true> $apart
     * @param array<string,bool> $spelled See {@see self::spelledClasses()}.
     */
    private static function withoutArmsRequiringApart(string $css, array $apart, array $spelled): string
    {
        if (array() === $apart) return $css;
        return (new CssStylesheetTransformer())->transformStyleRules($css, static function (string $prelude, string $body) use ($apart, $spelled): string {
            $arms = CssStylesheetTransformer::splitSelectorList($prelude);
            if (null === $arms) return $prelude . '{' . $body . '}';
            $kept = array();
            foreach ($arms as $arm) {
                if (array() === array_intersect_key(self::armRequirements(trim($arm), $spelled), $apart)) $kept[] = trim($arm);
            }
            if (array() === $kept) return '';
            if (count($kept) === count($arms)) return $prelude . '{' . $body . '}';
            return implode(',', $kept) . '{' . $body . '}';
        });
    }

    /**
     * Every whitespace-, quote- or backslash-separated token of $text, as
     * written and with its JSON and HTML escapes decoded, so a class in a
     * `class` attribute or a block's `className` is one token.
     *
     * @return array<string,true>
     */
    private static function tokens(string $text): array
    {
        $decoded = (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', static fn(array $match): string => (string) mb_chr((int) hexdec($match[1]), 'UTF-8'), $text);
        $decoded = html_entity_decode(str_replace('\\/', '/', $decoded), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $tokens = array();
        foreach (array($text, $decoded) as $form) {
            foreach (preg_split('/[\s"\'`\\\\]+/', $form, -1, PREG_SPLIT_NO_EMPTY) ?: array() as $token) $tokens[$token] = true;
        }
        return $tokens;
    }

    /** @param array<string,mixed> $asset @param array<int,string> $stylesheets */
    private static function imported(array $asset, array $stylesheets, int $index): bool
    {
        $name = basename((string) ($asset['target_path'] ?? $asset['source_path'] ?? ''));
        if ('' === $name) return true;
        foreach ($stylesheets as $other => $css) {
            if ($other !== $index && str_contains($css, $name)) return true;
        }
        return false;
    }
}
