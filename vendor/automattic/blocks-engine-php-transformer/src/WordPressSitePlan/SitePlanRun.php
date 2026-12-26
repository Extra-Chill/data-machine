<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\StepTimer;
use Automattic\BlocksEngine\PhpTransformer\Support\ShellLandmarkPolicy;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityPolicy;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificityShimCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssMathValueCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\ShadowedDeclarationPruner;
use Automattic\BlocksEngine\PhpTransformer\Css\CssDeclarationFormattingCompactor;
use Automattic\BlocksEngine\PhpTransformer\Support\NativeListItemFallbackReconciler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use InvalidArgumentException;

/**
 * One site-plan composition. WordPressSitePlan builds a run per call, so the
 * collaborators it composes with (route links, heads, findings, design system,
 * media recovery, shell extraction) belong to that one run.
 */
final class SitePlanRun
{
    private readonly string $sourceOrigin;
    private readonly UnitFindings $unitFindings;
    private readonly ShellExtraction $shellExtraction;
    private readonly ListingQueryLoops $listings;
    private readonly PostChrome $postChrome;
    private readonly RouteLinks $links;
    private readonly DocumentHeads $heads;
    private readonly ?DesignSystem $designSystem;
    private readonly ?PresetBinding $presetBinding;
    private readonly MissingMediaRecovery $missingMedia;
    private readonly array $compiled;
    private readonly array $editabilityPolicy;
    private readonly bool $runtimeEmoji;
    private readonly array $surfaces;
    private readonly RouteTable $routeTable;
    private readonly array $routeMap;
    private readonly string $entryRoot;
    private readonly EntityBindings $entityBindings;
    private readonly MissingFontSourceRecovery $missingFonts;
    private readonly MissingStylesheetImportRecovery $missingImports;
    private readonly AssetReferenceCanonicalizer $references;
    /** Values the setup produced, which later stages carry forward and rewrite. */
    private readonly array $initialDocuments;
    private readonly array $initialAssets;
    private readonly array $initialTokens;
    private readonly array $initialRuntimeDeclarations;
    private readonly array $initialRuntimeRecords;
    private readonly array $initialTaxonomyProjection;

    /**
     * Post-chrome matching normalizes every nested range of every post, and
     * the same ranges are matched again while factoring and placing slots.
     * Keyed by content hash, each distinct range is normalized once per plan.
     * Only membership is ever compared, so the identity is kept as a hash.
     *
     * @var array<string,string>
     */
    private array $chromeIdentityKeys = array();

    /**
     * Admits the compiled site and builds the context every later stage reads:
     * the route map and links, the design system, the reference canonicalizer
     * and the recoveries behind it. Stages read this context and never change it.
     *
     * @param array<string,mixed> $data
     */
    public function __construct(private readonly array $data, private readonly WordPressSitePlanInput $input, private readonly bool $strictMissingMedia, private readonly ?StepTimer $timer)
    {
        $sourceUrl = RouteLinks::sourceUrl($data['provenance'] ?? array());
        $this->sourceOrigin = RouteLinks::origin($sourceUrl);
        $this->unitFindings = new UnitFindings();
        $this->listings = new ListingQueryLoops($this->sourceOrigin, $this->chromeIdentityKey(...), $this->unitFindings->record(...));
        $this->postChrome = new PostChrome($this->listings, $this->chromeIdentityKey(...), $this->unitFindings->record(...));
        $this->editabilityPolicy = $input->editabilityPolicy;
        if (!is_array($this->editabilityPolicy) || EditabilityPolicy::SCHEMA !== ($this->editabilityPolicy['schema'] ?? null) || 'required' !== ($this->editabilityPolicy['enforcement'] ?? null) || !in_array($this->editabilityPolicy['status'] ?? null, array('passed', 'failed'), true)) {
            throw new InvalidArgumentException('WordPress site plan requires a versioned editability policy.');
        }
        $compiled = $input->compiledSite;
        if ( array() === $compiled ) {
            throw new InvalidArgumentException('WordPress site plan requires a compiled-site report.');
        }
        // Redirect captures have no content identity to materialize. Remove
        // only proven empty redirects before validating compiled block bodies.
        $compiled['pages'] = array_values(array_filter($compiled['pages'] ?? array(), static fn(mixed $document): bool => !is_array($document) || !DocumentIdentity::isEmptyRedirect($document)));
        $identityFailures = DocumentIdentity::compiledSiteFailures($compiled);
        if ( array() !== $identityFailures ) {
            throw new DocumentIdentityException($identityFailures);
        }

        $this->runtimeEmoji = (bool) array_filter($compiled['pages'], static fn(array $page): bool => 'wordpress' === ($page['document_metadata']['root_attributes'][CaptureEvidence::RUNTIME_EMOJI] ?? null));
        $runtimeDeclarations = $compiled['runtime_declarations'] ?? array();
        $runtimeRecords = RuntimeDeclarations::normalizeRecords($compiled['runtime_records'] ?? array());
        $runtimeDeclarations = RuntimeDeclarations::materialize($runtimeDeclarations, $runtimeRecords);
        $this->timer?->start('compose.site_plan.documents');
        $runtimeScriptOwnership = DocumentScripts::runtimeOwnership($input->runtimeIslandPackage, $compiled['pages'] ?? array(), $runtimeDeclarations);
        $this->entryRoot = PageRoute::entryRoot($compiled['pages']);
        ['content' => $contentDocuments, 'captures' => $dateDocuments, 'entities' => $dateArchives] = DateArchives::partition($compiled['pages'], $this->entryRoot);
        $documents = DocumentScripts::withoutOwned(array_merge(ContentDecisions::documents($contentDocuments), array_values($dateDocuments)), $runtimeScriptOwnership['documents']);
        $documentScriptAssets = DocumentScripts::assets($documents);
        $assets = array_values(array_filter(
            CompiledAssets::rows($compiled['assets'] ?? null, $this->unitFindings->record(...)),
            static fn(array $asset): bool => !isset($runtimeScriptOwnership['assets'][(string) ($asset['source_path'] ?? '')]) || isset($documentScriptAssets[(string) ($asset['source_path'] ?? '')])
        ));
        $retainedSources = array_fill_keys(array_column($documents, 'source_path'), true);
        $assets = array_values(array_filter($assets, static fn(array $asset): bool => 'page' !== ($asset['compilation']['scope'] ?? null) || isset($retainedSources[$asset['compilation']['id'] ?? ''])));
        $assets = AssetPublications::apply($assets, $runtimeDeclarations);
        ProductImages::diagnose($assets, $runtimeDeclarations, $this->unitFindings->record(...), PageRoute::entryRoot($compiled['pages'] ?? array()), $compiled['runtime_entity_records'] ?? array(), $compiled['assets'] ?? array());
        // The design system comes from what every document renders, before
        // any document is projected: RouteLinks::markup() binds literal block values
        // to its tokens wherever block markup enters the plan.
        // Button element styles are decided on the markup before binding,
        // which is what tells a button that renders through them apart from
        // one that never had the value.
        $this->timer?->start('compose.site_plan.design_system');
        $markups = array_values(array_filter(array_column($documents, 'block_markup'), 'is_string'));
        $stylesheets = array_values(array_filter(array_map(static fn(array $asset): ?string => 'css' === ($asset['kind'] ?? null) && is_string($asset['content'] ?? null) ? $asset['content'] : null, $assets), 'is_string'));
        $usageBySource = DesignSystem::usageBySource($documents);
        $this->designSystem = DesignSystem::fromUsage($usageBySource, RootStyleOwnership::collect($assets, $usageBySource))?->withButtonElementsOwnedBy($markups, $stylesheets)->withBlockTypography($markups)->withBlockColors($markups)->withBlockNearShades($markups, $usageBySource, $stylesheets);
        $this->presetBinding = null === $this->designSystem ? null : new PresetBinding($this->designSystem, $assets, $usageBySource, $markups);
        $this->timer?->start('compose.site_plan.routes');
        $tokens = $this->tokens($assets);
        $this->surfaces = TemplateSurfaces::select($documents);
        $documents = array_values(array_filter($documents, static fn(array $document): bool => !isset($document['template_surface'])));
        $this->routeTable = new RouteTable();
        $this->routeMap = $this->routeTable->canonical($documents, $input->routes);
        // All native archives share the listing, template and resource pipeline.
        $termAndAuthorDocuments = array_values(array_filter($documents, static fn(array $document): bool => !isset($dateDocuments[$document['source_path']])));
        $termAndAuthorRoutes = array_values(array_filter($this->routeMap, static fn(array $route): bool => !isset($dateDocuments[$route['source_path']])));
        $taxonomyProjection = TaxonomyProjection::project($termAndAuthorDocuments, $termAndAuthorRoutes, $this->sourceOrigin);
        $authorProjection = AuthorProjection::project($termAndAuthorDocuments, $termAndAuthorRoutes, $this->sourceOrigin);
        foreach (array('entities', 'diagnostics') as $key) $taxonomyProjection[$key] = array_merge($taxonomyProjection[$key], $authorProjection[$key]);
        $taxonomyProjection['entities'] = array_merge($taxonomyProjection['entities'], $dateArchives);
        $taxonomyProjection['pagination_source_paths_by_archive'] += $authorProjection['pagination_source_paths_by_archive'];
        $routeSources = array();
        $routeTargets = array();
        foreach ($this->routeMap as $route) {
            $sourcePath = (string) ($route['source_path'] ?? '');
            $targetPath = (string) ($route['target_path'] ?? '');
            if ('' !== $sourcePath && '' !== $targetPath) $routeSources[$sourcePath] = $targetPath;
            if ('' !== $targetPath) $routeTargets['/' === $targetPath ? '/' : '/' . trim($targetPath, '/')] = $targetPath;
        }
        foreach ($dateArchives as $entity) {
            $archive = $entity['archive'];
            $routeSources[$archive['source_path']] = $routeTargets[$archive['source_route']] = $archive['source_route'] . '/';
        }
        $this->timer?->start('compose.site_plan.pages');
        $this->links = new RouteLinks($sourceUrl, $this->sourceOrigin, $routeSources, $routeTargets, $this->presetBinding, $documents, $this->routeMap);
        $this->shellExtraction = new ShellExtraction($this->links);
        $this->heads = new DocumentHeads($this->links, $this->unitFindings->record(...));
        $this->entityBindings = new EntityBindings($this->links, $this->unitFindings->record(...));
        $this->missingMedia = new MissingMediaRecovery($this->strictMissingMedia, array_column($assets, 'target_path'));
        $this->missingFonts = new MissingFontSourceRecovery($this->strictMissingMedia);
        $this->missingImports = new MissingStylesheetImportRecovery($this->strictMissingMedia);
        $this->references = new AssetReferenceCanonicalizer($tokens, PageRoute::entryRoot($documents), $this->missingMedia, $this->missingFonts, $this->missingImports);
        $this->compiled = $compiled;
        $this->initialDocuments = $documents;
        $this->initialAssets = $assets;
        $this->initialTokens = $tokens;
        $this->initialRuntimeDeclarations = $runtimeDeclarations;
        $this->initialRuntimeRecords = $runtimeRecords;
        $this->initialTaxonomyProjection = $taxonomyProjection;
    }

    /**
     * The prose column pages authored after the import render in. A lone
     * entry page renders through front-page.html, leaving page.html to new
     * pages, so its column is theirs. Otherwise new pages need a separate
     * template: they render in the column most captured non-entry pages
     * carry, else in the entry document's. A captured page that renders
     * through its own route template (its frame differs only in captured
     * identity, say) is still a page beside them, so it counts as well. A
     * whole-page candidate (a product detail page) does not: a consumer
     * materializes it as its entity, so its column is the entity's, not one
     * a new page joins.
     *
     * @param array<int,array<string,mixed>> $pages
     * @return array<string,mixed>
     */
    private function authoredPage(array $pages): array
    {
        $column = static function (array $document): ?array {
            $usage = ArrayField::array($document, 'design_usage');
            $column = array('prose_width' => $usage['prose_width_px'] ?? null, 'prose_padding' => $usage['prose_padding_px'] ?? null, 'prose_columns' => $usage['prose_columns'] ?? array());
            return null === $column['prose_width'] && array() === $column['prose_columns'] ? null : $column;
        };
        $lone = 1 === count($this->initialDocuments) && !empty($pages[0]['entrypoint']);
        if (!$lone) {
            $siblings = array();
            foreach ($pages as $page) if ('page' === ($page['post_type'] ?? 'page') && empty($page['entrypoint']) && empty($page['whole_page_candidates']) && isset($page['source_path'])) $siblings[$page['source_path']] = true;
            $shared = array();
            $carried = array();
            foreach ($this->initialDocuments as $document) {
                if (!isset($siblings[$document['source_path'] ?? '']) || null === ($observed = $column($document))) continue;
                $key = json_encode($observed);
                $shared[$key] ??= array('column' => $observed, 'pages' => 0, 'carried' => 0);
                ++$shared[$key]['pages'];
                $carried[] = ArrayField::array(ArrayField::array($document, 'design_usage'), 'prose_column_candidates');
            }
            // Text boxes may each carry their own width, so siblings can
            // disagree on their widest paragraph while every one of them sets
            // body text in a narrower column they share. Prefer the column the
            // most siblings carry anywhere, then the one most show widest.
            foreach ($shared as &$candidate) {
                foreach ($carried as $paragraphs) if (self::carriesColumn($paragraphs, $candidate['column']['prose_columns'])) ++$candidate['carried'];
                $candidate['carried'] = max($candidate['carried'], $candidate['pages']);
            }
            unset($candidate);
            $best = null;
            foreach ($shared as $candidate) if (null === $best || array($candidate['carried'], $candidate['pages']) > array($best['carried'], $best['pages'])) $best = $candidate;
            if (null !== $best) return $best['column'] + array('separate' => true);
        }
        $entry = $lone ? $this->initialDocuments[0] : (array_values(array_filter($this->initialDocuments, static fn(array $document): bool => !empty($document['entrypoint'])))[0] ?? null);
        if (null === $entry) return array();
        return ($column($entry) ?? array()) + array('separate' => !$lone);
    }

    /**
     * Whether a page sets body text in a column at every viewport the column
     * is resolved at, within the rounding of laid-out boxes.
     *
     * @param array<mixed> $paragraphs Every body paragraph's column, per viewport.
     * @param array<mixed> $column
     */
    private static function carriesColumn(array $paragraphs, array $column): bool
    {
        if (array() === $column) return false;
        foreach ($column as $box) {
            $found = false;
            foreach ($paragraphs as $paragraph) {
                if (($paragraph['viewport'] ?? null) === ($box['viewport'] ?? null) && abs((float) ($paragraph['left'] ?? 0) - (float) ($box['left'] ?? 0)) <= 4 && abs((float) ($paragraph['width'] ?? 0) - (float) ($box['width'] ?? 0)) <= 4) { $found = true; break; }
            }
            if (!$found) return false;
        }
        return true;
    }

    /**
     * Runs the plan stages in order. Each stage is named by its timer:
     *
     * - pages (begun by the constructor): routes the pages, selects
     *   pagination captures, adds event declarations and instances page
     *   stylesheets.
     * - theme_json: settles the route hierarchy, pairs root documents with
     *   the asset pages, scopes stylesheets, projects theme.json and binds
     *   presets on the pages.
     * - entity_bindings: anchors runtime declarations on the preset-bound
     *   page markup before shell extraction.
     * - shell_extraction: extractedShells() moves shared chrome out of the
     *   pages into template parts and frames.
     * - stylesheets: projects shared chrome stylesheets, drops selectors
     *   no emitted markup matches, then places and folds them.
     * - templates: projects navigation, post chrome, listings and synced
     *   patterns, then builds the theme templates.
     * - asset_writes: plans page operations, the final stylesheets, asset
     *   writes, document integrity and script loading.
     * - plan_assembly: factors runtime declarations and assembles the plan.
     * - asset_consumers: assigns asset consumers and checks content
     *   conservation.
     *
     * A step belongs in the stage whose values it reads and rewrites.
     * EntityBindings::canonical() runs again after each pass that rewrites
     * page markup, so runtime anchors follow the final documents.
     *
     * @return array<string,mixed>
     */
    public function plan(): array
    {
        $data = $this->data;
        $documents = $this->initialDocuments;
        $assets = $this->initialAssets;
        $tokens = $this->initialTokens;
        $runtimeDeclarations = $this->initialRuntimeDeclarations;
        $runtimeRecords = $this->initialRuntimeRecords;
        $taxonomyProjection = $this->initialTaxonomyProjection;
        $pages = $this->documents($documents, false, $tokens, $this->references);
        // Probe presentation with the final plan's canonical listing projection.
        // Entity ownership is already proven independently and must survive a
        // declined presentation, including ownership of numbered captures.
        $routeBySource = array_column($this->routeMap, 'target_path', 'source_path');
        $pages = $this->routedPages($pages, $routeBySource);
        $preflightPages = (new ListingQueryLoops($this->sourceOrigin, $this->chromeIdentityKey(...)))->materialize($pages, $runtimeDeclarations, $taxonomyProjection['entities']);
        $paginationOwnerBySource = TaxonomyProjection::paginationOwners($taxonomyProjection);
        $taxonomyProjection = TaxonomyProjection::withPreflightPresentation($taxonomyProjection, $preflightPages);
        $assets = PaginationCaptures::withOwnedAssets($assets, $paginationOwnerBySource);
        // Taxonomy membership must see numbered captures before they are
        // suppressed. They are views of a listing, never standalone content.
        $pagination = PaginationCaptures::select($pages, $routeBySource, $this->surfaces, $paginationOwnerBySource);
        $paginationSources = $pagination['sources'];
        $paginationDiagnostics = $pagination['diagnostics'];
        $paginationOwners = $pagination['owners'];
        $foldedListingRoutes = array();
        $foldedListingMarkup = array();
        $markupBySource = array_column($pages, 'canonical_block_markup', 'source_path');
        foreach ($paginationOwners as $source => $owner) {
            $route = $routeBySource[$source] ?? '';
            if (!isset($paginationSources[$source]) || !str_contains($route, '/page/')) continue;
            $foldedListingRoutes[$owner][] = $route;
            if (is_string($markupBySource[$source] ?? null)) $foldedListingMarkup[$owner][] = $markupBySource[$source];
        }
        $pages = array_values(array_filter($pages, static fn(array $page): bool => !isset($paginationSources[$page['source_path']])));
        $documents = array_values(array_filter($documents, static fn(array $document): bool => !isset($paginationSources[$document['source_path']])));
        $assets = array_values(array_filter($assets, static fn(array $asset): bool => 'page' !== ($asset['compilation']['scope'] ?? null) || !isset($paginationSources[$asset['compilation']['id'] ?? ''])));
        $runtimeEntityRecords = $this->compiled['runtime_entity_records'] ?? array();
        $eventDiagnostics = array();
        $runtimeDeclarations = EventDeclarations::add($documents, $this->routeMap, $runtimeDeclarations, $runtimeEntityRecords, $eventDiagnostics);
        $assets = PageStylesheets::instances($assets, $pages);
        NativeListItemFallbackReconciler::reconcileBlockDocuments(
            $data['fallbacks'],
            array_values(array_filter(array_column($pages, 'canonical_block_markup'), 'is_string'))
        );
        $data['metrics']['fallback_count'] = count(array_filter(
            $data['fallbacks'],
            static fn (mixed $fallback): bool => is_array($fallback) && 'native_conversion' !== ($fallback['conversion_classification'] ?? '')
        ));
        $pages = $this->shellExtraction->withRestoredCandidates($pages);
        // A form provider rebuilds a form from its fallback's readable blocks.
        foreach ($data['fallbacks'] as &$fallback) {
            $source = is_array($fallback) ? ($fallback['source_path'] ?? $fallback['source'] ?? null) : null;
            if (is_string($source) && is_array($fallback['readable_blocks'] ?? null)) $fallback = EntityMarkup::map($fallback, fn(string $markup): string => $this->links->markup($this->references->content($markup, $source), $source));
        }
        unset($fallback);
        $pages = $this->routeTable->hierarchy($pages, $this->routeMap);
        $pages = TemplateSlugs::qualifyColliding($pages);
        $assets = StylesheetScopes::withSharedSurfaces($assets, $this->surfaces);
        ['asset_pages' => $assetPages, 'root_documents' => $rootDocuments] = $this->rootDocuments($pages, $taxonomyProjection, $routeBySource, $paginationOwners, $paginationSources);
        $this->timer?->start('compose.site_plan.theme_json');
        $assets = StylesheetScopes::assign($assets, StylesheetScopes::documentsBySource($assetPages, $rootDocuments));
        $projector = new ThemeJsonProjection();
        $themeProjection = $projector->project($assets, array_column($pages, 'source_path'), $this->designSystem, array(), array_column(array_filter($pages, static fn(array $page): bool => true === ($page['synthetic'] ?? false)), 'source_path'));
        $assets = $themeProjection['assets'];
        $this->presetBinding?->useThemeDefaults($themeProjection['theme']);
        $pages = $this->presetBoundPages($pages, $documents);
        // A form provider renders a fallback's readable blocks in place of the
        // page's form, so they bind as the page markup they replace does.
        if (null !== $this->presetBinding) foreach ($data['fallbacks'] as &$fallback) {
            if (!is_array($fallback) || !is_array($fallback['readable_blocks'] ?? null)) continue;
            $source = $fallback['source_path'] ?? null;
            $fallback['readable_blocks'] = $this->presetBinding->bindBlockTree($fallback['readable_blocks'], is_string($source) ? $source : null);
        }
        unset($fallback);
        // Anchor only after presets and scoped font defaults settle the page
        // bytes, but before shell extraction moves any runtime-bound regions.
        $this->timer?->start('compose.site_plan.entity_bindings');
        $bindingTemplates = $this->bindingTemplates($tokens);
        $runtimeDeclarations = $this->entityBindings->canonical($runtimeDeclarations, $runtimeEntityRecords, $this->references, $pages, $bindingTemplates, $paginationOwners);
        $routes = RouteTable::forPages($pages);
        // Entry shells remain in compiled-site/v1 for existing consumers; the
        // canonical plan rebuilds them from full page shell candidates.
        $compiledParts = is_array($this->compiled['template_parts'] ?? null) ? array_values(array_filter($this->compiled['template_parts'], static fn(mixed $part): bool => !is_array($part) || 'entry_shell' !== ($part['placement']['kind'] ?? null))) : null;
        $this->timer?->start('compose.site_plan.shell_extraction');
        ['pages' => $pages, 'parts' => $parts, 'frame_parts' => $frameParts, 'shell_frames' => $shellFrames, 'document_chrome' => $documentChrome, 'runtime_declarations' => $shellDeclarations, 'runtime_entity_records' => $runtimeEntityRecords, 'diagnostics' => $shellDiagnostics] = $this->extractedShells($pages, $compiledParts, $tokens, $runtimeDeclarations, $runtimeEntityRecords, $assets);
        // Routes whose frames now share one container identity keep their own rules.
        $assets = RouteFrameIdentities::stylesheets($assets, $shellFrames['route_aliases'] ?? array());
        if (null !== $this->presetBinding) foreach ($parts as &$part) {
            $bound = $this->presetBinding->bindSiteTitles((string) ($part['canonical_block_markup'] ?? ''));
            if ($bound === ($part['canonical_block_markup'] ?? '')) continue;
            $part['canonical_block_markup'] = $bound;
            if (isset($part['content_hash'])) $part['content_hash'] = WordPressSitePlan::contentHash($bound);
        }
        unset($part);
        ['pages' => $pages, 'parts' => $parts, 'frame_parts' => $frameParts, 'theme' => $themeProjection['theme']] = $this->withRepeatedBlockStyles($pages, $parts, $frameParts, $assets, $shellDeclarations, $themeProjection['theme']);
        $assetTargetCollisions = array();
        // Element markers some emitted markup still carries. A rule naming
        // any other marker names an element extraction replaced (one route's
        // copy of the chrome), which matches nothing anywhere.
        // Underscore keys are working state the plan does not emit, such as a
        // route's projected source markup from before its chrome was extracted.
        $emitted = static fn (array $rows): array => array_map(static fn (mixed $row): mixed => is_array($row) ? array_filter($row, static fn (int|string $key): bool => !is_string($key) || !str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY) : $row, $rows);
        $this->timer?->start('compose.site_plan.stylesheets');
        $liveElementMarkers = preg_match_all(DeadElementMarkers::PATTERN, (string) json_encode(array($emitted($pages), $emitted($parts), $frameParts, $shellFrames['frames'] ?? array(), $shellDeclarations ?? array(), $runtimeEntityRecords)), $liveMatches) ? array_fill_keys($liveMatches[0], true) : array();
        $assets = SharedChromeStylesheets::project($assets, array_merge($parts, $frameParts), $pages, $this->references, $assetTargetCollisions, $liveElementMarkers);
        $assets = DeadElementMarkers::withoutDeadSelectors($assets, $liveElementMarkers);
        // Removing dead selectors can consume a generated sheet's last rule.
        // Nothing delivers through a generated sheet, so it goes here; source
        // sheets wait until delivery is final.
        $assets = array_values(array_filter($assets, static fn(array $asset): bool => !in_array($asset['source'] ?? '', array('engine-support', 'editor-static-state', 'wordpress-compat'), true) || !EmptyStylesheets::isEmpty($asset)));
        foreach ($assetTargetCollisions as $collision) $this->unitFindings->record(array(
            'code' => 'wordpress_site_plan_colliding_asset_target',
            'unit' => 'asset',
            'message' => 'Two assets resolved to one target with different content; the later one was given a suffixed target.',
            'source_path' => $collision['source_path'],
            'reason_code' => 'colliding_asset_target',
            'colliding_source_path' => $collision['colliding_source_path'],
            'target_path' => $collision['target_path'],
            'resolved_target_path' => $collision['resolved_target_path'],
        ));
        $assets = PageStylesheets::withFrameFallbacks($assets, $shellFrames, $parts);
        $this->timer?->progress('compose.site_plan.stylesheets.detached_chrome', 0, 1);
        $assets = SharedChromeStylesheets::projectDetachedPaintOrder($assets, $parts, $pages, $this->timer, $shellDiagnostics);
        $this->timer?->progress('compose.site_plan.stylesheets.detached_chrome', 1, 1);
        $assets = PageStylesheets::place($assets, $pages, array_merge($pages, $parts, $frameParts));
        $assets = EditorStaticStateAssets::share($assets, $this->references);
        $assets = StylesheetScopes::foldSupport($assets, StylesheetScopes::documentsBySource($pages, $rootDocuments), StylesheetScopes::canonicalDocuments(StylesheetScopes::documentsBySource($assetPages, $rootDocuments)), implode("\n", array_column(array_merge($parts, $frameParts), 'canonical_block_markup')));
        $tokens = $this->tokens($assets);
        $runtimeDeclarations = $shellDeclarations;
        $this->timer?->start('compose.site_plan.templates');
        $runtimeDeclarations = $this->entityBindings->canonical($runtimeDeclarations, $runtimeEntityRecords, $this->references, $pages, array_merge($parts, $bindingTemplates), $paginationOwners);
        $runtimeDeclarations = $this->productDescriptionLinks($runtimeDeclarations, $runtimeEntityRecords);
         BindingAnchors::assertAnchored($runtimeDeclarations, $pages, array_merge($parts, $bindingTemplates), $assets);
        $pages = $this->postChrome->extractCommentForms($pages);
        $blockThemeChrome = $this->postChrome->extractBlockThemeChrome($pages, $runtimeDeclarations, $runtimeEntityRecords);
        // A post whose article frame becomes its own route template still
        // renders inside the shell frame of the lifecycle it leaves.
        foreach ($blockThemeChrome['pages'] as $index => $page) {
            $slug = TemplateSlugs::forPage($page);
            $left = $pages[$index]['route_template'] ?? TemplateSlugs::genericForPage($pages[$index], array_keys($shellFrames['frames']));
            if (isset($blockThemeChrome['microformats'][$slug], $shellFrames['frames'][$left]) && !isset($shellFrames['frames'][$slug])) $shellFrames['frames'][$slug] = $shellFrames['frames'][$left];
        }
        $pages = $blockThemeChrome['pages'];
          $pages = $this->listings->materialize($pages, $runtimeDeclarations, $taxonomyProjection['entities'], true, $foldedListingRoutes, $foldedListingMarkup);
         $navigation = NavigationEntityProjection::project($pages, $parts, $this->input->menus, $runtimeDeclarations, $runtimeEntityRecords, $shellFrames['frames'], $blockThemeChrome['templates']);
         $pages = $navigation['pages'];
         $parts = $navigation['parts'];
         $shellFrames['frames'] = $navigation['frames'];
         $blockThemeChrome['templates'] = $navigation['templates'];
         // Only the block-theme lifecycle can supply the generic single frame.
         $singleContent = $blockThemeChrome['templates']['single'] ?? null;
         $menus = $navigation['menus'];
          $pages = ListingFieldProjection::resolveFeaturedImageTargets($pages, $tokens);
         // Content every panel of one tabs block repeats is declared once.
         $syncedPatterns = SyncedPatternProjection::project($pages, $assets);
         $pages = $syncedPatterns['pages'];
         $syncedPatterns = $syncedPatterns['patterns'];
         // Imported page sections lock their structure so owners edit content, not wrappers.
         $pages = ContentOnlySectionProjection::project($pages, $runtimeDeclarations, $runtimeEntityRecords);
         // Query Loop projection can shorten page markup after shell extraction,
         // and synced patterns take shared panel content (and its bindings) out
         // of the page. Rebase retained runtime anchors on the final documents.
         $runtimeDeclarations = $this->entityBindings->canonical($runtimeDeclarations, $runtimeEntityRecords, $this->references, $pages, array_merge($parts, $bindingTemplates), $paginationOwners);
         $pages = WholePageCandidates::attach($pages, $runtimeDeclarations, $runtimeEntityRecords);
         foreach ($pages as &$page) unset($page['_synced_pattern_source']); unset($page);
         BindingAnchors::assertAnchored($runtimeDeclarations, $pages, array_merge($parts, $syncedPatterns, $bindingTemplates), $assets);
        $taxonomyProjection = TaxonomyProjection::withSettledPresentation($taxonomyProjection, $pages);
        // Archive sources leave the pages here; keep their projected source
        // markup for the template units that replace them.
        $pageSourceMarkup = array_column($pages, '_projected_source_block_markup', 'source_path');
        ['pages' => $pages, 'assets' => $assets, 'taxonomy' => $taxonomyProjection, 'archive_sources' => $archiveSources] = $this->materializedPages($pages, $assets, $taxonomyProjection);
        $templates = ThemeTemplates::build($this->links, $pages, $parts, $this->surfaces, $tokens, $this->references, $singleContent, $taxonomyProjection['entities'], $shellFrames['frames'], $documentChrome, $blockThemeChrome['templates'], $this->authoredPage($pages), isset($themeProjection['theme']['styles']['blocks']['core/paragraph']['spacing']['margin']));
        $templates = ThemeTemplates::withBlockThemeShellFrames($templates, $blockThemeChrome);
        $sharedTemplateTitles = ThemeTemplates::shareOverrides($pages, $parts, $templates);
        $articleChrome = $this->postChrome->extractArticleChrome($pages, $parts, $runtimeDeclarations, $runtimeEntityRecords, $templates, $taxonomyProjection['entities']);
        $pages = $articleChrome['pages'];
        $templates = $articleChrome['templates'];
        $parts = $articleChrome['parts'];
        ThemeTemplates::shareAuthoredTitle($templates, $parts, $pages);
        if (array() !== $parts) $themeProjection['theme']['templateParts'] = array_values(array_map(static fn(array $part): array => array('name' => $part['slug'], 'title' => $part['title'], 'area' => $part['area']), $parts));
        // Template-group lifting settles post bodies and can add featured images.
        $pages = $this->listings->materialize($pages, $runtimeDeclarations, $taxonomyProjection['entities'], true, $foldedListingRoutes, $foldedListingMarkup);
        $pages = ListingFieldProjection::resolveFeaturedImageTargets($pages, $tokens);
        // Chrome is placed: device documents no longer pair by their shells.
        $pages = DeviceDocumentGroups::documents($pages);
        $parts = DeviceDocumentGroups::documents($parts);
        $templates = DeviceDocumentGroups::documents($templates);
        // Article chrome moves shared post chrome out of each post body, which
        // shifts the page-owned blocks after it. Rebase their runtime anchors.
        // Taxonomy archive sources now live in template units, not pages;
        // include those documents so their bindings retain an emitted anchor,
        // checked against their projected source markup. Only this call sees
        // that working key; $templates is emitted without it.
        $runtimeDeclarations = $this->entityBindings->canonical($runtimeDeclarations, $runtimeEntityRecords, $this->references, $pages, array_merge($parts, $syncedPatterns, $bindingTemplates, $this->withProjectedSource($templates, $pageSourceMarkup)), $paginationOwners);
        foreach ($pages as &$page) unset($page['_projected_source_block_markup']); unset($page);
        // Related-section queries are registered while article chrome is factored.
        $assets = ListingQueryPresentation::project($assets, $this->listings->queryContainers(), $runtimeDeclarations, $runtimeEntityRecords);
        $pages = TemplateSlugs::assignUnicodeOverrides($pages, $templates);
        $taxonomyProjection = TaxonomyProjection::withArchivePresentation($taxonomyProjection, $templates);
        $this->timer?->start('compose.site_plan.asset_writes');
        $assets = StylesheetScopes::canonicalize($assets, StylesheetScopes::documentsBySource($pages, $rootDocuments));
        $emittedMarkup = implode("\n", self::markups(array_merge($pages, $parts, $templates, $syncedPatterns)));
        $menus = array_values(array_filter($menus, static fn(array $menu): bool => !isset($menu['token']) || str_contains($emittedMarkup, WordPressSitePlan::NAVIGATION_TOKEN_PREFIX . $menu['token'] . '}}')));
        $operations = PageOperations::plan($pages);
        $navigationMarkup = $emittedMarkup . "\n" . implode("\n", self::markups($menus));
        // Markup is final: an arm requiring a carrier no route has is dead.
        $assets = AbsentCarrierSelectors::prune($assets, $navigationMarkup . "\n" . json_encode(array($runtimeDeclarations, $runtimeEntityRecords), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        // Delivery is final too: an arm requiring a root class no document
        // loading its sheet carries is dead in that sheet.
        $assets = AbsentRouteSelectors::prune($assets, StylesheetScopes::documentsBySource($pages, $rootDocuments));
        // A source arm guarded against role carriers is dead once every
        // element naming its class is one of them.
        $assets = ConvertedSourceClassSelectors::prune($assets, $navigationMarkup, array($runtimeDeclarations, $runtimeEntityRecords));
        // A carrier arm restating an emitted image figure on a carrier it
        // never becomes matches nothing on any route. Menus keep their markup
        // in `block_markup`: their figures are emitted too.
        $assets = AbsentImageFigureSelectors::prune($assets, $navigationMarkup . "\n" . implode("\n", array_filter(array_column($menus, 'block_markup'), 'is_string')), array($runtimeDeclarations, $runtimeEntityRecords));
        // Carriers are final: a marker list naming most of a kind's carriers
        // is written through that kind's role class instead.
        $assets = CompleteMarkerLists::compact($assets, $navigationMarkup . "\n" . implode("\n", array_filter(array_column($menus, 'block_markup'), 'is_string')), array($runtimeDeclarations, $runtimeEntityRecords));
        $assets = $this->finalStylesheets($assets, $navigationMarkup);
        // Readers are final: an author property no shipped sheet, markup,
        // record, theme.json or script names computes nothing.
        $assets = UnreadCustomProperties::prune($assets, array($navigationMarkup, implode("\n", array_filter(array_column($menus, 'block_markup'), 'is_string')), (string) json_encode(array($runtimeDeclarations, $runtimeEntityRecords, $themeProjection['theme'], $rootDocuments, array_column($pages, 'document_metadata')), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)));
        // Bytes are final: arms only the editor canvas can match move from
        // each sheet visitors load into an editor-only extract after it.
        $known = array_column($assets, 'target_path');
        $assets = EditorCanvasStylesheets::split($assets);
        // A shared sheet each route links carries every route's gated arms:
        // each route's instance loads a copy holding only the arms it can match.
        // Each copy also leaves out arms requiring authored classes only
        // other documents carry: everything else a route renders is shared.
        // A runtime entity one document owns renders on that route only.
        $documentsBySource = StylesheetScopes::documentsBySource($pages, $rootDocuments);
        $deliveredDeclarations = RouteStylesheetDeliveries::documentOwnedEntities($runtimeDeclarations, $documentsBySource);
        $sharedRecords = (string) json_encode(array($deliveredDeclarations['shared'], $runtimeEntityRecords, $themeProjection['theme'], $rootDocuments), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        // A template part only some documents' templates render is theirs.
        $menuMarkups = array_merge(self::markups($menus), array_filter(array_column($menus, 'block_markup'), 'is_string'));
        $templateParts = RouteStylesheetDeliveries::templatePartMarkups($parts, $templates, $documentsBySource, implode("\n", array_merge(self::markups(array_merge($pages, $syncedPatterns)), $menuMarkups, array($sharedRecords))));
        $assets = RouteStylesheetDeliveries::specialize($assets, $documentsBySource, implode("\n", array_merge($templateParts['shared'], self::markups(array_merge($templates, $syncedPatterns)), $menuMarkups, array($sharedRecords))), $deliveredDeclarations['documents'], $sharedRecords, $templateParts['documents'], $this->timer);
        // Copies no route needs for its CSS weight, and that cost the theme
        // more than they save, give way to the one shared sheet.
        $assets = RouteStylesheetDeliveries::withoutUnneededCopies($assets, $pages, $rootDocuments);
        $tokens = array_merge($tokens, $this->tokens(array_values(array_filter($assets, static fn(array $asset): bool => !in_array($asset['target_path'] ?? null, $known, true)))));
        // Writing canonicalizes references and can still drop rules (a missing
        // font source drops its face). Emptiness is judged on the written bytes,
        // and a row whose write came out empty describes those bytes.
        $themeAssetWrites = new ThemeAssetWrites();
        $assetWrites = $themeAssetWrites->writes($assets, $this->references);
        $assets = EmptyStylesheets::describingWrites($assets, $assetWrites);
        ['assets' => $assets, 'writes' => $assetWrites] = EmptyStylesheets::withoutEmptyImports($assets, $assetWrites);
        // Bytes and delivery are final: a sheet left empty is neither written
        // nor enqueued, unless it still carries route selection or a reference.
        $emptyStylesheets = EmptyStylesheets::elide($assets, array('pages' => $pages, 'parts' => $parts, 'templates' => $templates, 'patterns' => $syncedPatterns, 'menus' => $menus), $pages, $rootDocuments, (string) json_encode(array($runtimeDeclarations, $runtimeEntityRecords, $themeProjection['theme']), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $assetWrites);
        ['assets' => $assets, 'document_sets' => ['pages' => $pages, 'parts' => $parts, 'templates' => $templates, 'patterns' => $syncedPatterns, 'menus' => $menus]] = $emptyStylesheets;
        $tokens = array_values(array_filter($tokens, static fn(array $token): bool => !isset($emptyStylesheets['tokens'][$token['token']])));
        $keptTargets = array_fill_keys(array_column($assets, 'target_path'), true);
        $assetWrites = array_values(array_filter($assetWrites, static fn(array $write): bool => isset($keptTargets[$write['target_path']])));
        // Layout findings name the engine classes of the part they occurred in.
        $data['diagnostics'] = self::withTemplatePartAttribution($data['diagnostics'], $parts);
        // Stylesheets are final: a selector hook that no stylesheet or script
        // delivered to the frontend or the editor canvas, no runtime and no
        // document root names is dropped from the markup.
        $hookReferences = UnreferencedEngineClasses::references($assets, $runtimeDeclarations, $runtimeEntityRecords, $rootDocuments, $themeProjection['theme'], $this->compiled['visual_repair'] ?? array(), array_column($pages, 'document_metadata'));
        $pruned = self::withoutUnreferencedEngineClasses(array('pages' => $pages, 'parts' => $parts, 'templates' => $templates, 'synced_patterns' => $syncedPatterns, 'menus' => $menus, 'entities' => $taxonomyProjection['entities']), $hookReferences, $runtimeDeclarations, $runtimeEntityRecords);
        if (null !== $pruned) {
            ['pages' => $pages, 'parts' => $parts, 'templates' => $templates, 'synced_patterns' => $syncedPatterns, 'menus' => $menus, 'entities' => $taxonomyProjection['entities'], 'declarations' => $runtimeDeclarations, 'records' => $runtimeEntityRecords] = $pruned;
        }
        // Match extracted layouts after selector delivery and marker pruning have
        // settled. Variable chrome keeps the styling of its original route.
        $projectedSingles = EntryContentTemplates::project($pages, $templates, $blockThemeChrome['microformats']);
        if (array() !== $projectedSingles) $sharedTemplateTitles += ThemeTemplates::shareOverrides($pages, $parts, $templates, $projectedSingles);
        // Factor only the final frame markup, after CSS delivery and pruning
        // have seen each decoration in its original template context.
        ThemeTemplates::shareFrameChrome($templates, $parts, $shellFrames['frames'], $themeProjection['theme'], $pruned['dropped_classes'] ?? array(), $pages);
        $themeProjection = ThemeTemplates::withCustomTemplates($themeProjection, $pages, $sharedTemplateTitles, $templates);
        $routes = RouteTable::forPages($pages);
        foreach ($assets as &$asset) unset($asset['reference_origin']); unset($asset);
        $placeholderAssets = CompiledAssets::rows($this->missingMedia->assets(), $this->unitFindings->record(...));
        if (array() !== $placeholderAssets) {
            $assets = array_merge($assets, $placeholderAssets);
            $tokens = array_merge($tokens, $this->tokens($placeholderAssets));
            $assetWrites = array_merge($assetWrites, $themeAssetWrites->writes($placeholderAssets, $this->references));
        }
        // Asset bytes are final now. Integrity copied from the source must
        // describe them before script loading and the head bootstrap emit it.
        $integrity = new SubresourceIntegrity($assetWrites, $tokens);
        $pages = $integrity->documents($pages);
        $parts = $integrity->documents($parts);
        $rootDocuments = $integrity->documents($rootDocuments);
        $scriptLoading = DocumentScripts::loading($pages, $parts, $assets, $tokens, $operations, $runtimeDeclarations, $rootDocuments);
        $bootstrap = ThemeBootstrap::bootstrap($assets, $scriptLoading['scripts'], $parts, $tokens, $templates, $pages, $menus, $this->runtimeEmoji, $rootDocuments, $data['fallbacks'], ListingQueryPresentation::collectionCss($runtimeDeclarations, $runtimeEntityRecords));
        $writes = array_merge(ThemeScaffold::writes($assets, $templates, $parts, $scriptLoading['scripts'], $themeProjection['theme'], $tokens, $pages, $menus, $this->runtimeEmoji, $rootDocuments, $bootstrap['source']), $assetWrites);
        $unitFindings = array_merge($this->unitFindings->diagnostics(), NavigationInstanceDiagnostics::collect($assets, $navigationMarkup));
        $recoveryDiagnostics = array_merge($this->routeTable->diagnostics(), $this->links->diagnostics(), $themeAssetWrites->diagnostics(), $this->heads->diagnostics(), $unitFindings, $this->missingMedia->diagnostics(), $this->missingFonts->diagnostics(), $this->missingImports->diagnostics(), $eventDiagnostics, $paginationDiagnostics);
        // All shell, navigation, listing and script binding projection is now
        // complete. Only the public plan needs the bounded record form.
        // Declarations still over a byte limit are dropped here with their
        // bindings, so their blocks stay static and each drop is a finding.
        $this->timer?->start('compose.site_plan.plan_assembly');
        $factoredRuntimeDeclarations = RuntimeDeclarations::factor($runtimeDeclarations);
        $runtimeDeclarations = $factoredRuntimeDeclarations['declarations'];
        $runtimeRecords = $factoredRuntimeDeclarations['records'];
        $droppedDeclarations = $factoredRuntimeDeclarations['diagnostics'];
        // Entity lists factoring moved out of their declarations join the
        // compiled entity manifests' content-addressed store.
        if (array() !== $factoredRuntimeDeclarations['entity_records']) $runtimeEntityRecords = RuntimeEntityManifest::normalizeRecords(array_merge($runtimeEntityRecords, $factoredRuntimeDeclarations['entity_records']));
        if (array() !== $droppedDeclarations) {
            $runtimeEntityRecords = RuntimeEntityManifest::referencedRecords(RuntimeDeclarations::materialize($runtimeDeclarations, $runtimeRecords), $runtimeEntityRecords);
            $pages = WholePageCandidates::attach(array_map(static function (array $page): array { unset($page['whole_page_candidates']); return $page; }, $pages), RuntimeDeclarations::materialize($runtimeDeclarations, $runtimeRecords), $runtimeEntityRecords);
            $unitFindings = array_merge($unitFindings, $droppedDeclarations);
            $recoveryDiagnostics = array_merge($recoveryDiagnostics, $droppedDeclarations);
        }
        $commentEntities = array();
        foreach ($pages as &$page) {
            array_push($commentEntities, ...($page['document_metadata']['comment_entities'] ?? array()));
            unset($page['document_metadata']['comment_entities']);
        }
        unset($page);
        $withheld = CompiledAssets::withheld($this->compiled['assets'] ?? array(), $assets);
        $assets = array_merge($assets, $withheld);
        $tokens = array_merge($tokens, $this->tokens($withheld));
        $plan = array(
            'schema' => WordPressSitePlan::SCHEMA,
            'source' => array('schema' => $this->compiled['schema'] ?? null, 'source_hash' => $this->compiled['source_hash'] ?? null, 'entry_path' => $this->compiled['entry_path'] ?? null, 'provenance' => $data['provenance'], 'source_documents' => TemplateSurfaces::sourceCatalog($this->compiled['pages'] ?? array())),
            'pages' => $pages,
            'templates' => $templates,
            'template_parts' => $parts,
            'assets' => $assets,
            'reference_tokens' => $tokens,
            'reference_semantics' => array('static_browser_references' => 'declared_tokens_only', 'dynamic_script_references' => array() === $scriptLoading['diagnostics'] ? 'proven' : 'not_proven', 'dynamic_client_assets' => array('status' => array() === $scriptLoading['diagnostics'] ? 'proven' : 'not_proven', 'materializer_may_reject' => array() !== $scriptLoading['diagnostics'])),
            'writes' => $writes,
            'operations' => $operations,
            'routes' => $routes,
            'taxonomy_entities' => array_values(array_filter($taxonomyProjection['entities'], static fn(array $entity): bool => 'taxonomy_term' === $entity['kind'])),
            'date_archives' => DateArchives::declarations($taxonomyProjection['entities']),
            'comment_entities' => $commentEntities,
            'author_entities' => array_values(array_filter($taxonomyProjection['entities'], static fn(array $entity): bool => 'author' === $entity['kind'])),
            'navigation_links' => $this->input->navigationLinks,
            'menus' => $menus,
            'theme' => array_merge($this->runtimeEmoji ? array('runtime_emoji' => 'wordpress') : array(), array('stylesheet' => 'style.css', 'theme_json' => 'theme.json', 'bootstrap' => 'functions.php', 'bootstrap_units' => $bootstrap['units'], 'design_token_provenance' => $themeProjection['provenance']), $rootDocuments ? array('document_roots' => $rootDocuments) : array(), null !== ($themeProjection['responsive_breakpoints'] ?? null) ? array('responsive_breakpoints' => $themeProjection['responsive_breakpoints']) : array(), array() === $this->input->fontMaterialization ? array() : array('font_materialization' => $this->input->fontMaterialization), null === $this->designSystem ? array() : array('design_system' => $this->designSystem->report() + array('literal_preset_colors' => $this->designSystem->literalPresetColors(self::markupsByDocument($pages, $templates, $parts)), 'metrics' => $this->designSystem->metrics(self::markups(array_merge($pages, $templates, $parts)), $assets, array_merge(self::markups(array_merge($pages, $templates)), ...array_fill(0, max(1, count($pages)), self::markups($parts))), $this->presetBinding?->refusals(self::markups(array_merge($pages, $templates, $parts)), array_values(array_map(static fn(array $menu): string => (string) ($menu['block_markup'] ?? ''), $menus))) ?? array(), (int) ($this->compiled['source_css_bytes'] ?? 0))))),
            'visual_repair' => $this->compiled['visual_repair'] ?? array(),
            'runtime_declarations' => $runtimeDeclarations,
            'runtime_records' => $runtimeRecords,
            'runtime_entity_records' => $runtimeEntityRecords,
            'diagnostics' => array_merge($data['diagnostics'], $shellDiagnostics, $scriptLoading['diagnostics'], $taxonomyProjection['diagnostics'], $recoveryDiagnostics),
            // A dropped or rewritten unit is a warning on the plan, the same as withFindings().
            'quality' => array('status' => UnitFindings::status($data['status'], $unitFindings), 'pass' => 'failed' !== $data['status'], 'metrics' => array_diff_key($data['metrics'], array('transform_duration_ms' => true, 'step_timings' => true)) + array('empty_asset_count' => EmptyStylesheets::countWrites($assets, $assetWrites)), 'fallbacks' => $data['fallbacks'], 'core_html_fallback_evidence' => $this->input->coreHtmlFallbackEvidence, 'editability_policy' => $this->editabilityPolicy),
            'reporting' => PlanReporting::summary($pages, $data, $this->input->coreHtmlFallbackEvidence, array_merge($shellDiagnostics, $scriptLoading['diagnostics'], $taxonomyProjection['diagnostics'], $recoveryDiagnostics), array_merge($this->surfaces, array_values(array_column(array_filter($templates, static fn(array $template): bool => isset($archiveSources[$template['source_path'] ?? ''])), null, 'source_path')))),
        );
        $plan['reference_semantics']['navigation_entities'] = NavigationEntityProjection::REFERENCE_CONTRACT;
        if (array() !== $syncedPatterns) {
            $plan['synced_patterns'] = $syncedPatterns;
            $plan['reference_semantics']['synced_patterns'] = SyncedPatternProjection::REFERENCE_CONTRACT;
        }
        $this->timer?->start('compose.site_plan.asset_consumers');
        $plan = AssetConsumers::assign($plan);
        $plan['quality']['metrics'] += UnreferencedEngineClasses::metrics($plan);
        $plan = ContentConservation::check($plan, $this->compiled['pages']);
        // Everything that ships is final: engine classes take the theme's names.
        if (is_string($this->compiled['class_namespace'] ?? null)) {
            $this->timer?->progress('compose.site_plan.class_publisher', 0, 1);
            $plan = ClassPublisher::publish($plan, $this->compiled['class_namespace']);
            $this->timer?->progress('compose.site_plan.class_publisher', 1, 1);
        }
        $plan['plan_identity'] = WordPressSitePlan::planIdentity($plan);
        WordPressSitePlan::assertValid($plan);
        return $plan;
    }
    /**
     * Archive documents and unused synthetic parents were working inputs to
     * shell extraction and presentation. Only documents that materialize in
     * WordPress remain pages; the assets they owned and the taxonomy
     * membership follow.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $assets
     * @param array<string,mixed> $taxonomyProjection
     * @return array{pages:array<int,array<string,mixed>>,assets:array<int,array<string,mixed>>,taxonomy:array<string,mixed>,archive_sources:array<string,true>}
     */
    private function materializedPages(array $pages, array $assets, array $taxonomyProjection): array
    {
        // Archive documents remain working inputs until their presentation is
        // settled, but native archive routes must never materialize pages.
        $archiveSources = array_fill_keys(array_column(array_column($taxonomyProjection['entities'], 'archive'), 'source_path'), true);
        $workingPages = array_column($pages, null, 'source_path');
        $pages = array_values(array_filter($pages, static fn(array $page): bool => !isset($archiveSources[$page['source_path']])));
        foreach ($pages as &$page) {
            while (isset($archiveSources[$page['parent_source_path']])) {
                $page['parent_source_path'] = $workingPages[$page['parent_source_path']]['parent_source_path'];
            }
        }
        unset($page);
        // Prune from the leaves: removing an unused synthetic parent can make
        // its own synthetic ancestor unused as well. Real documents stay put.
        do {
            $count = count($pages);
            $parents = array_fill_keys(array_column($pages, 'parent_source_path'), true);
            $pages = array_values(array_filter($pages, static fn(array $page): bool => empty($page['synthetic']) || isset($parents[$page['source_path']])));
        } while (count($pages) !== $count);
        // Asset projections already saw the working hierarchy. Drop every
        // occurrence owned by a removed synthetic document at this boundary;
        // routes, operations, head metadata and reporting are derived below
        // from the surviving pages. Native archive resources remain owned by
        // their archive documents and must not be removed with working pages.
        $prunedSources = array_diff_key(array_filter($workingPages, static fn(array $page): bool => !empty($page['synthetic'])), array_column($pages, null, 'source_path'));
        foreach ($assets as &$asset) {
            foreach (array('stylesheet_instances', 'scopes', 'references') as $key) {
                if (!isset($asset[$key])) continue;
                $asset[$key] = array_values(array_filter($asset[$key], static fn(array $row): bool => !isset($prunedSources[$row['source_path'] ?? ''])));
            }
        }
        unset($asset);
        // Shell extraction needed the archive documents, but route overrides
        // belong only to documents that actually materialize in WordPress.
        foreach (TaxonomyProjection::sections($pages, $taxonomyProjection['entities'], $this->sourceOrigin) as $entity) if (!isset($entity['archive'])) $taxonomyProjection['entities'][] = $entity;
        // Declared terms without a captured archive keep only surviving posts.
        $postSources = array_fill_keys(array_column(array_filter($pages, static fn(array $page): bool => 'post' === ($page['post_type'] ?? null)), 'source_path'), true);
        foreach ($taxonomyProjection['declared_entities'] ?? array() as $entity) {
            $entity['membership_source_paths'] = array_values(array_filter($entity['membership_source_paths'], static fn(string $source): bool => isset($postSources[$source])));
            if (array() !== $entity['membership_source_paths']) $taxonomyProjection['entities'][] = $entity;
        }
        // Authors keep only surviving posts and pages: a byline-named listing
        // or archive folds away. Archive templates are built from these
        // entities afterwards, so a dropped author leaves no template behind.
        $authoredSources = array_fill_keys(array_column(array_filter($pages, static fn(array $page): bool => in_array($page['post_type'] ?? null, array('post', 'page'), true)), 'source_path'), true);
        $entities = array();
        foreach ($taxonomyProjection['entities'] as $entity) {
            if ('author' === $entity['kind']) {
                $entity['membership_source_paths'] = array_values(array_filter($entity['membership_source_paths'], static fn(string $source): bool => isset($authoredSources[$source])));
                if (array() === $entity['membership_source_paths']) continue;
            }
            $entities[] = $entity;
        }
        $taxonomyProjection['entities'] = $entities;
        return array('pages' => $pages, 'assets' => $assets, 'taxonomy' => $taxonomyProjection, 'archive_sources' => $archiveSources);
    }
    /**
     * Stylesheets take their final form: variant-scoped id selectors, no
     * rules for navigation instances the emitted markup never renders, preset
     * bindings for values equal to a token, and one compaction each.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<int,array<string,mixed>>
     */
    private function finalStylesheets(array $assets, string $navigationMarkup): array
    {
        $assets = CompiledAssets::withVariantScopedIdSelectors($assets);
        $assets = NavigationInstanceDiagnostics::withoutOrphanedRules($assets, $navigationMarkup);
        // Stylesheet values equal to a token follow it too: links inside
        // text, navigation items and states have no block attribute to bind.
        if (null !== $this->presetBinding) foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || isset($asset['payload_reference'])) continue;
            $content = $this->presetBinding->bindStylesheet($asset['content'], array_values(array_unique(array_map('strval', array_column($asset['stylesheet_instances'] ?? array(), 'source_path')))));
            if ($content === $asset['content']) continue;
            $asset = CompiledAssets::withRewrittenTextContent($asset, $content);
        }
        unset($asset);
        // Asset payloads are the last canonicalization pass, so the placeholder
        // backing recovered media is declared once every reference is known.
        // Every emitted stylesheet is serialized once, at its smallest
        // cascade-equivalent size. Projection restates one author declaration
        // block for each carrier it reaches (a class, its control twin, the
        // editor canvas); that block ships once, for all of them.
        $compactor = new CssStylesheetTransformer();
        foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            // A declaration a later one in its block always overrides never
            // decides a value; dropping it first also lets identical blocks fold.
            // Captured fluid lengths ship as the source runtime spelled them
            // (`100 * 1vw * 1`, `- 0px`); each carrier and breakpoint repeats
            // that spelling, so it is written once at its smallest form.
            // Document-inline replay retains its authored declaration spelling.
            // Compact ordinary stylesheet delivery only, after guard generation;
            // never rewrite selector literals or custom-property token streams.
            $content = CssMathValueCompactor::stylesheet($asset['content']);
            if ('frontend' !== ($asset['stylesheet_target'] ?? 'both')) {
                $content = CssDeclarationFormattingCompactor::stylesheet($content, in_array($asset['source'] ?? null, array('files', 'inline-style'), true));
            }
            $compacted = $compactor->compactStylesheet(ShadowedDeclarationPruner::prune($content));
            // Inline source sheets are projected like linked ones: a motion
            // or state rule restated per subject ships its block once.
            if (in_array($asset['source'] ?? null, array('files', 'inline-style'), true)) $compacted = $compactor->mergeRepeatedDeclarationRules($compacted);
            // Fold independent support carriers, not structural roots or native
            // descendants whose standalone rules are consumed by other stages.
            if ('engine-support' === ($asset['source'] ?? null)) $compacted = $compactor->mergeRepeatedDeclarationRules($compacted, false, true);
            // Compatibility replays use :root only as a specificity shim,
            // not as a document reset. Their repeated native-host arms can
            // share a declaration body after preset binding has settled it.
            if ('wordpress-compat' === ($asset['source'] ?? null)) {
                $compacted = CssSelectorListCompactor::stylesheet($compactor->mergeRepeatedDeclarationRules($compacted, true));
            }
            // A restated arm folded beside the arm it restricts adds nothing.
            $compacted = CssSelectorListCompactor::withoutSubsumedArmsInStylesheet($compacted);
            // Projection pays each arm's specificity one shim at a time
            // (`:not(.be-c-0):not(.be-c-0)`, `:where(.x):not(.be-c-0)`); every
            // arm ships that weight at its smallest spelling.
            $compacted = CssSpecificityShimCompactor::stylesheet($compacted);
            // Projection writes combinators and selector lists spaced out;
            // the selector whitespace that separates no tokens ships once
            // per arm. Declaration values are left byte for byte.
            $compacted = CssSelectorListCompactor::withoutRedundantSelectorWhitespaceInStylesheet($compacted);
            // Projection restates each source rule under its own copy of a
            // long carrier selector list (`.blocks-engine-subject-…>:where(…)`),
            // only final once shims and whitespace are settled above. Ship a
            // repeated projected list once; author-written repeats stay as
            // authored, and the merger never crosses competing declarations.
            if (in_array($asset['source'] ?? null, array('files', 'inline-style'), true)) $compacted = $compactor->mergeRepeatedSelectorRules($compacted, true);
            if ($compacted !== $asset['content']) $asset = CompiledAssets::withRewrittenTextContent($asset, $compacted);
        }
        unset($asset);
        return $assets;
    }
    /**
     * Every emitted block markup without the selector hooks nothing emitted
     * names: page, part, template and pattern bodies, menus, and the archive
     * presentation each archive template restates. Runtime bindings follow
     * their blocks; null when nothing is dropped or a bound block would move
     * in a way they cannot follow.
     *
     * @param array<string,array<int,array<string,mixed>>> $units
     * @param array<int,array<string,mixed>> $declarations
     * @param array<int,array<string,mixed>> $records
     * @return array<string,array<int,array<string,mixed>>>|null
     */
    private static function withoutUnreferencedEngineClasses(array $units, ?string $references, array $declarations, array $records): ?array
    {
        $markups = UnreferencedEngineClasses::markups($units);
        $dropped = UnreferencedEngineClasses::unreferenced($markups, $references);
        if (array() === $dropped) return null;
        $before = array();
        $after = array();
        foreach ($markups as $key => $markup) {
            $pruned = UnreferencedEngineClasses::without($markup, $dropped);
            [$group, $index, $field] = explode("\0", $key);
            if ('archive' === $field) {
                $units[$group][$index]['archive']['presentation_markup'] = $pruned;
                continue;
            }
            if (is_string($units[$group][$index]['source_path'] ?? null) && 'canonical_block_markup' === $field) {
                $before[$units[$group][$index]['source_path']] = $markup;
                $after[$units[$group][$index]['source_path']] = $pruned;
            }
            if ($pruned === $markup) continue;
            $units[$group][$index][$field] = $pruned;
            if (isset($units[$group][$index]['content_hash'])) $units[$group][$index]['content_hash'] = WordPressSitePlan::contentHash($pruned);
        }
        $bindings = BindingAnchors::rebased($declarations, $records, $before, $after, static fn (string $markup): string => UnreferencedEngineClasses::without($markup, $dropped));
        return null === $bindings ? null : $units + array('declarations' => $bindings['declarations'], 'records' => $bindings['records'], 'dropped_classes' => $dropped);
    }
    /**
     * Shell extraction already knows the final part markup, so a layout
     * topology change is attributed to the one part that emits its classes,
     * located in that markup rather than through source-document paths.
     *
     * @param array<int,mixed> $diagnostics
     * @param array<int,array<string,mixed>> $parts
     * @return array<int,mixed>
     */
    private static function withTemplatePartAttribution(array $diagnostics, array $parts): array
    {
        foreach ($diagnostics as &$diagnostic) {
            if ('author_layout_topology_changed' !== ($diagnostic['code'] ?? '') || empty($diagnostic['block_class_names'])) continue;
            $slugs = array();
            foreach ($parts as $part) {
                preg_match_all('/\bclass="([^"]*)"/', (string) ($part['canonical_block_markup'] ?? ''), $matches);
                foreach ($matches[1] as $classes) {
                    $classTokens = preg_split('/\s+/', html_entity_decode($classes, ENT_QUOTES | ENT_HTML5)) ?: array();
                    if (array() === array_diff($diagnostic['block_class_names'], $classTokens)) {
                        $slugs[] = $part['slug'];
                        break;
                    }
                }
            }
            $slugs = array_values(array_unique($slugs));
            if (1 === count($slugs)) $diagnostic['template_part'] = $slugs[0];
        }
        unset($diagnostic);
        return $diagnostics;
    }
    /**
     * Binds each page's markup to the design-system presets. Font binding
     * waited for the scoped defaults, so a block is not pinned to a preset
     * when the written Global Styles already owns its family. Shell
     * candidates hold the page's bytes and block offsets, so a page whose
     * markup binding changes has them read again from the bound page.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $documents
     * @return array<int,array<string,mixed>>
     */
    private function presetBoundPages(array $pages, array $documents): array
    {
        $documentsBySource = array_column($documents, null, 'source_path');
        foreach ($pages as &$page) {
            $bound = $this->presetBinding?->bind($page['canonical_block_markup'], $page['source_path']);
            if (null === $bound || $bound === $page['canonical_block_markup']) continue;
            $page['canonical_block_markup'] = $bound;
            $page['content_hash'] = WordPressSitePlan::contentHash($bound);
            $document = $documentsBySource[$page['source_path']] ?? null;
            if (!is_array($document) || !isset($page['shell_candidates'])) continue;
            foreach ($document['shell_artifacts'] ?? array() as $key => $artifact) {
                if (is_array($artifact) && is_string($artifact['block_markup'] ?? null)) $document['shell_artifacts'][$key]['block_markup'] = $this->presetBinding->bind($artifact['block_markup'], $page['source_path']);
            }
            $page['shell_candidates'] = $this->shellExtraction->discovery->shellCandidates($document, $this->references, $bound);
        }
        unset($page);
        return $pages;
    }
    /**
     * Moves block margins that repeat across a block type into theme.json
     * block styles (RepeatedBlockStyles). It runs once shared chrome sits in
     * its parts, so a part's blocks are read once, and before templates copy
     * any markup. Parts lose values only when every route is engine-owned.
     *
     * @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,frame_parts:array<int,array<string,mixed>>,theme:array<string,mixed>}
     */
    private function withRepeatedBlockStyles(array $pages, array $parts, array $frameParts, array $assets, array $runtimeDeclarations, array $theme): array
    {
        $documents = array();
        foreach (array('pages' => $pages, 'parts' => $parts, 'frame_parts' => $frameParts) as $set => $rows) {
            foreach ($rows as $index => $row) {
                if (!is_string($row['canonical_block_markup'] ?? null)) continue;
                $documents[$set . ':' . $index] = array('markup' => $row['canonical_block_markup'], 'strippable' => false);
            }
        }
        $anchors = array();
        array_walk_recursive($runtimeDeclarations, static function (mixed $value, int|string $key) use (&$anchors): void {
            if ('search_block_markup' === $key && is_string($value)) $anchors[$value] = $value;
        });
        $surfaces = array_values(array_filter(array_column($this->surfaces, 'block_markup'), 'is_string'));
        $hoisted = RepeatedBlockStyles::hoist($documents, $surfaces, $assets, array_values($anchors), $theme);
        if (array() === $hoisted['blocks']) return array('pages' => $pages, 'parts' => $parts, 'frame_parts' => $frameParts, 'theme' => $theme);
        $sets = array('pages' => $pages, 'parts' => $parts, 'frame_parts' => $frameParts);
        foreach ($hoisted['markup'] as $key => $markup) {
            [$set, $index] = explode(':', $key, 2);
            $sets[$set][$index]['canonical_block_markup'] = $markup;
            if (isset($sets[$set][$index]['content_hash'])) $sets[$set][$index]['content_hash'] = WordPressSitePlan::contentHash($markup);
        }
        $theme['styles']['blocks'] = array_replace_recursive($theme['styles']['blocks'] ?? array(), $hoisted['blocks']);
        return array('pages' => $sets['pages'], 'parts' => $sets['parts'], 'frame_parts' => $sets['frame_parts'], 'theme' => $theme);
    }

    /**
     * Gives each page its route, and records each document's own breadcrumb
     * trail while it still has it: shared chrome later moves the breadcrumb
     * into one template.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<string,mixed> $routeBySource
     * @return array<int,array<string,mixed>>
     */
    private function routedPages(array $pages, array $routeBySource): array
    {
        foreach ($pages as &$page) {
            $path = $routeBySource[$page['source_path']] ?? null;
            if (is_string($path)) $page['route'] = array('path' => $path, 'parent_path' => PageRoute::parent($path), 'slug' => PageRoute::slug($path));
            $trail = BreadcrumbLabelRuntime::trail($page);
            if (array() !== $trail) $page['metadata']['breadcrumb_trail'] = $trail;
            $commerceTrail = BreadcrumbLabelRuntime::trail($page, true);
            if ($commerceTrail) {
                foreach ($commerceTrail as &$crumb) {
                    if (is_string($crumb['route'] ?? null)) $crumb['route'] = $this->links->reference($crumb['route'], $page['source_path']) ?? $crumb['route'];
                }
                unset($crumb);
                $page['metadata']['commerce_breadcrumb_trail'] = $commerceTrail;
            }
        }
        unset($page);
        return $pages;
    }
    /**
     * Extracts the shared shells: explicit parts first, then inline shared
     * shells, edge shells, shared shells with their trailing footer chrome
     * and footer content, capture document chrome, and the hoisted shell
     * frames. Returns the pages and parts that carry them.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param mixed $compiledParts
     * @param array<int,array<string,string>> $tokens
     * @param array<int,array<string,mixed>> $runtimeDeclarations
     * @param array<int,array<string,mixed>> $runtimeEntityRecords
     * @param array<int,array<string,mixed>> $assets
     * @return array{pages:array<int,array<string,mixed>>,parts:array<int,array<string,mixed>>,frame_parts:list<array<string,mixed>>,shell_frames:array<string,mixed>,document_chrome:array<int,string>,runtime_declarations:mixed,runtime_entity_records:array<int,array<string,mixed>>,diagnostics:array<int,mixed>}
     */
    private function extractedShells(array $pages, mixed $compiledParts, array $tokens, array $runtimeDeclarations, array $runtimeEntityRecords, array $assets): array
    {
        // Shells move and deduplicate entities, so they work on resolved values.
        // Declarations stored as manifest records (forms over the declaration
        // budget) return to that storage form once the shells settle.
        $manifestIndexes = array();
        foreach ($runtimeDeclarations as $declarationIndex => $declaration) {
            if (RuntimeEntityManifest::SCHEMA !== ($declaration['payload']['schema'] ?? null)) continue;
            $manifestIndexes[] = $declarationIndex;
            $runtimeDeclarations[$declarationIndex]['payload'] = array('schema' => $declaration['payload']['entity_schema'], 'entities' => RuntimeEntityManifest::resolve($declaration['payload'], $runtimeEntityRecords));
        }
        $existingParts = $this->documents($compiledParts, true, $tokens, $this->references);
        $explicitBindings = $this->shellExtraction->bindExplicitParts($pages, $existingParts, $runtimeDeclarations, $runtimeEntityRecords);
        $pages = $explicitBindings['pages'];
        $existingParts = $explicitBindings['parts'];
        $reservedPartSlugs = array_fill_keys(array_column($existingParts, 'slug'), true);
        $canonicalInlineParts = $this->documents(ArrayField::array($this->compiled, 'inline_shell_artifacts'), true, $tokens, $this->references);
        $pages = $this->shellExtraction->withSourceSharedShellIdentity($pages, $canonicalInlineParts, $runtimeDeclarations, $runtimeEntityRecords);
        // Every shell pass (inline clusters, repeated edges, shared areas)
        // compares candidates with their route-current links at rest.
        $pages = RouteShellVariants::withRouteCurrentLinksAtRest($pages);
        $inlineShells = $this->shellExtraction->inlineSharedShells($pages, $reservedPartSlugs, $runtimeDeclarations, $canonicalInlineParts, $runtimeEntityRecords, $assets);
        $reservedPartSlugs += array_fill_keys(array_column($inlineShells['parts'], 'slug'), true);
        $edgeShells = $this->shellExtraction->routeVariants->edgeShells($inlineShells['pages'], $reservedPartSlugs, $inlineShells['runtime_declarations']);
        $inlineShells['pages'] = $edgeShells['pages'];
        $inlineShells['parts'] = array_merge($inlineShells['parts'], $edgeShells['parts']);
        $inlineShells['diagnostics'] = array_merge($inlineShells['diagnostics'], $edgeShells['diagnostics']);
        // Variant parts settle their area: no single part is bound in templates.
        $reservedPartSlugs += array_fill_keys(array_column($edgeShells['parts'], 'slug'), true) + array_fill_keys(array_column($edgeShells['parts'], 'area'), true);
        $shells = $this->shellExtraction->sharedShells($inlineShells['pages'], $reservedPartSlugs, $inlineShells['runtime_declarations'], $runtimeEntityRecords, true, true, $assets);
        foreach ($shells['pages'] as &$shellPage) unset($shellPage[RouteShellVariants::ROUTE_EDGE_ROWS]);
        unset($shellPage);
        $inlineAreas = array_fill_keys(array_column($inlineShells['parts'], 'area'), true);
        $shells['diagnostics'] = array_values(array_filter($shells['diagnostics'], static fn(array $diagnostic): bool => !isset($inlineAreas[$diagnostic['area'] ?? '']) || 'wordpress_site_plan_shell_retained_incomplete' !== ($diagnostic['code'] ?? null)));
        $adjacentChrome = $this->shellExtraction->withSharedFooterAdjacentChrome($pages, $shells['pages'], $shells['parts'], $shells['runtime_declarations'], $runtimeEntityRecords, $assets, $this->timer);
        $shells['runtime_declarations'] = $adjacentChrome['runtime_declarations'];
        $shells['pages'] = $adjacentChrome['pages'];
        $shells['parts'] = $adjacentChrome['parts'];
        $footerContent = $this->shellExtraction->factorSharedFooterContent($shells['pages'], $shells['parts'], $shells['runtime_declarations'], $runtimeEntityRecords);
        $shells['pages'] = $footerContent['pages'];
        $shells['parts'] = $footerContent['parts'];
        $shells['diagnostics'] = array_merge($shells['diagnostics'], $footerContent['diagnostics']);
        $parts = array_merge($existingParts, $inlineShells['parts'], $shells['parts']);
        $documentChrome = $this->shellExtraction->discovery->separateCaptureDocumentChrome($shells['pages'], $shells['runtime_declarations'], $runtimeEntityRecords);
        $shells['diagnostics'] = array_merge($shells['diagnostics'], $documentChrome['diagnostics']);
        $leadingChrome = $this->shellExtraction->withLeadingBoundChromeInHeader($documentChrome['pages'], $parts, $shells['runtime_declarations'], $assets);
        $parts = $leadingChrome['parts'];
        $shells['runtime_declarations'] = $leadingChrome['runtime_declarations'];
        $shellFrames = $this->shellExtraction->hoistInlineShellFrames($leadingChrome['pages'], $parts, $shells['runtime_declarations'], $assets);
        $pages = $shellFrames['pages'];
        $folded = $this->shellExtraction->foldFrameTrailingChrome($shellFrames['frames'], $parts, $pages);
        $folded = $this->shellExtraction->foldFrameLeadingChrome($folded['frames'], $folded['parts'], $pages, $shells['runtime_declarations']);
        $shellFrames['frames'] = $folded['frames'];
        $parts = $folded['parts'];
        // The generic page template is shared by routes that did not author it,
        // so the rules aimed at its markers are site-wide chrome rules.
        $frameParts = isset($shellFrames['frames']['page']) ? array(array('slug' => 'page-frame', 'placement' => array('kind' => 'shared_shell'), 'canonical_block_markup' => $shellFrames['frames']['page']['opening'] . '<!-- wp:post-content /-->' . $shellFrames['frames']['page']['closing'])) : array();
        foreach ($documentChrome['chrome'] as $chrome) $frameParts[] = array('slug' => 'document-chrome', 'placement' => array('kind' => 'shared_shell', 'template_slugs' => array('single')), 'canonical_block_markup' => $chrome);
        foreach ($manifestIndexes as $declarationIndex) {
            $payload = $shells['runtime_declarations'][$declarationIndex]['payload'];
            $manifest = RuntimeEntityManifest::fromEntities($payload['schema'], array_values($payload['entities']));
            $shells['runtime_declarations'][$declarationIndex]['payload'] = RuntimeDeclarations::canonical($manifest['payload']);
            $runtimeEntityRecords = array_values(array_column(array_merge($runtimeEntityRecords, $manifest['records']), null, 'content_hash'));
        }
        return array(
            'pages' => $pages,
            'parts' => $parts,
            'frame_parts' => $frameParts,
            'shell_frames' => $shellFrames,
            'document_chrome' => $documentChrome['chrome'],
            'runtime_declarations' => $shells['runtime_declarations'],
            'runtime_entity_records' => $runtimeEntityRecords,
            'diagnostics' => array_merge($inlineShells['diagnostics'], $shells['diagnostics']),
        );
    }
    /**
     * Theme templates for the captured surfaces alone, before any page or
     * part exists, for anchoring entity bindings. Each carries its surface's
     * projected source markup.
     *
     * @param array<int,array<string,string>> $tokens
     * @return array<int,array<string,mixed>>
     */
    private function bindingTemplates(array $tokens): array
    {
        return $this->withProjectedSource(ThemeTemplates::build($this->links, array(), array(), $this->surfaces, $tokens, $this->references));
    }

    /**
     * Template units with their source's projected markup, so a binding on a
     * template is checked against its own source document: a captured
     * surface's markup, else that of the page the template replaced. The key
     * is working state for anchoring only; emitted templates never carry it.
     *
     * @param array<int,array<string,mixed>> $templates
     * @param array<string,string> $pageSourceMarkup
     * @return array<int,array<string,mixed>>
     */
    private function withProjectedSource(array $templates, array $pageSourceMarkup = array()): array
    {
        $sourceMarkup = array_column($this->surfaces, 'block_markup', 'source_path') + $pageSourceMarkup;
        foreach ($templates as &$template) if (is_string($sourceMarkup[$template['source_path'] ?? ''] ?? null)) $template['_projected_source_block_markup'] = $sourceMarkup[$template['source_path']];
        unset($template);
        return $templates;
    }

    /**
     * Root selector context belongs to captured documents, not only to
     * entities that survive as pages (terms, authors and dates do not).
     * Returns the pages whose stylesheets are scoped (native archives are
     * excluded) and the captured documents no such page carries. A native
     * archive's document also names the term or author it lists, so its
     * captured route still resolves when WordPress serves that archive at a
     * different permalink (a source `blog/tag/x` is WordPress `tag/x`).
     *
     * @param array<int,array<string,mixed>> $pages
     * @param array<string,mixed> $taxonomyProjection
     * @param array<string,string> $routeBySource
     * @param array<string,mixed> $paginationOwners
     * @param array<string,mixed> $paginationSources
     * @return array{asset_pages:list<array<string,mixed>>,root_documents:list<array<string,mixed>>}
     */
    private function rootDocuments(array $pages, array $taxonomyProjection, array $routeBySource, array $paginationOwners, array $paginationSources): array
    {
        $rootDocuments = array();
        $nativeArchiveSources = array_fill_keys(array_column(array_column($taxonomyProjection['entities'], 'archive'), 'source_path'), true);
        $assetPages = array_values(array_filter($pages, static fn(array $page): bool => !isset($nativeArchiveSources[$page['source_path']])));
        $pageSources = array_fill_keys(array_column($assetPages, 'source_path'), true);
        $archiveQueries = array();
        foreach ($taxonomyProjection['entities'] as $entity) if (is_string($entity['archive']['source_path'] ?? null) && is_array($entity['archive']['query'] ?? null)) $archiveQueries[$entity['archive']['source_path']] = array_diff_key($entity['archive']['query'], array('post_type' => true));
        $pagesBySource = array_column($pages, null, 'source_path');
        foreach ($this->compiled['pages'] as $document) {
            if (isset($pageSources[$document['source_path']]) || isset($paginationOwners[$document['source_path']]) || isset($paginationSources[$document['source_path']])) continue;
            $path = $routeBySource[$document['source_path']] ?? $document['metadata']['route_path'] ?? PageRoute::fromSource($document['source_path'], $this->entryRoot);
            $metadata = $document['document_metadata'] ?? array();
            $rootDocument = array('source_path' => $document['source_path'], 'reconciliation_identity' => WordPressSitePlan::identity('page', $document['source_path'], $document['source_path']), 'route' => array('path' => $path), 'document_metadata' => array_intersect_key($metadata, array('root_attributes' => true, 'body_attributes' => true)));
            if (isset($archiveQueries[$document['source_path']])) $rootDocument['archive_query'] = $archiveQueries[$document['source_path']];
            // An archive request loads the scripts its captured document ran,
            // such as one that selects device stylesheets, like a page does.
            $scripts = $pagesBySource[$document['source_path']]['document_metadata']['scripts'] ?? array();
            if (array() !== $scripts) $rootDocument['document_metadata']['scripts'] = $scripts;
            $rootDocuments[] = $rootDocument;
        }
        return array('asset_pages' => $assetPages, 'root_documents' => $rootDocuments);
    }

    /** @param mixed $documents @param array<int,array<string,string>> $tokens @return array<int,array<string,mixed>> */
    private function documents(mixed $documents, bool $part, array $tokens, AssetReferenceCanonicalizer $references): array
    {
        if ( ! is_array($documents) ) {
            throw new InvalidArgumentException('Compiled site documents must be an array.');
        }
        $failures = DocumentIdentity::failures($documents, $part ? 'template_part' : 'page');
        if ( array() !== $failures ) {
            throw new DocumentIdentityException($failures);
        }
        $rows = array();
        foreach ( $documents as $document ) {
            $markup = $references->content($document['block_markup'], $document['source_path']);
            $canonical = $this->links->markup($markup, $document['source_path']);
            $target = $part ? 'parts/' . WordPressSitePlan::value($document, 'slug') . '.html' : WordPressSitePlan::value($document, 'source_path');
            $area = $part ? WordPressSitePlan::value($document, 'area', 'uncategorized') : null;
            $row = array('source_path' => $document['source_path'], 'slug' => WordPressSitePlan::value($document, 'slug'), 'title' => WordPressSitePlan::value($document, 'title'), 'post_type' => WordPressSitePlan::value((array) ($document['metadata'] ?? array()), 'post_type', 'page'), 'parent_source_path' => WordPressSitePlan::value((array) ($document['metadata'] ?? array()), 'parent_source_path'), 'entrypoint' => ! empty($document['entrypoint']), 'area' => $area, 'tag_name' => $part ? WordPressSitePlan::value($document, 'tag_name', ShellLandmarkPolicy::templatePartAreaTagName((string) $area)) : null, 'placement' => $part && is_array($document['placement'] ?? null) ? $document['placement'] : ($part ? array('kind' => 'unbound') : null), 'canonical_block_markup' => $canonical, '_projected_source_block_markup' => $document['block_markup'], 'metadata' => ArrayField::array($document, 'metadata'), 'document_metadata' => $this->heads->metadata($document, $references), 'provenance' => ArrayField::array($document, 'provenance'), 'reconciliation_identity' => WordPressSitePlan::identity($part ? 'template-part' : 'page', $document['source_path'], $target), 'content_hash' => WordPressSitePlan::contentHash($canonical));
            if (!$part && is_array($document['content_decision'] ?? null)) {
                $row['content_decision'] = $document['content_decision'];
                if (is_string($document['publication_timestamp'] ?? null)) $row['publication_timestamp'] = $document['publication_timestamp'];
                if (is_string($document['publication_local_time'] ?? null)) $row['publication_local_time'] = $document['publication_local_time'];
                if (is_string($document['modified_timestamp'] ?? null)) $row['modified_timestamp'] = $document['modified_timestamp'];
                if (is_string($document['author_name'] ?? null)) $row['author_name'] = $document['author_name'];
            }
            // A proven empty source body keeps its empty content; the contract admits it only with this proof.
            if ( ! $part && '' === trim($canonical) && DocumentIdentity::hasEmptySourceBody($document) ) $row['empty_source_body'] = true;
            if ( ! $part ) $row['shell_candidates'] = $this->shellExtraction->discovery->shellCandidates($document, $references, $canonical);
            $rows[] = $row;
        }
        return $rows;
    }
    /** @param array<int,array<string,mixed>> $assets @return array<int,array<string,string>> */
    private function tokens(array $assets): array { return array_map(static fn(array $asset): array => array('token' => $asset['token'], 'source_path' => $asset['source_path'], 'target_path' => $asset['target_path']), $assets); }
    private function chromeIdentityKey(string $markup): string
    {
        return $this->chromeIdentityKeys[hash('xxh128', $markup)] ??= ('' === ($identity = ChromeIdentity::markup($markup)) ? '' : hash('xxh128', $identity));
    }
    /**
     * @param array<int,array<string,mixed>> $documents
     * @return list<string>
     */
    /**
     * @param array<int,array<string,mixed>> $pages @param array<int,array<string,mixed>> $templates @param array<int,array<string,mixed>> $parts
     * @return array<string,string> Canonical block markup by document identity (`page:<source path>`, `template:<slug>`, `part:<slug>`).
     */
    private static function markupsByDocument(array $pages, array $templates, array $parts): array
    {
        $markups = array();
        foreach (array('page' => array($pages, 'source_path'), 'template' => array($templates, 'slug'), 'part' => array($parts, 'slug')) as $kind => [$documents, $key]) {
            foreach ($documents as $document) if (is_string($document['canonical_block_markup'] ?? null)) $markups[$kind . ':' . (string) ($document[$key] ?? '')] = $document['canonical_block_markup'];
        }
        return $markups;
    }

    private static function markups(array $documents): array
    {
        return array_values(array_filter(array_column($documents, 'canonical_block_markup'), 'is_string'));
    }

    /**
     * Product descriptions are source HTML like page content: their links to
     * captured routes resolve through the same route table, against the
     * product's own page or, for catalog-only rows, the entrypoint. Catalogs
     * stored as entity manifests resolve, map and store back like inline ones.
     *
     * @param array<int,array<string,mixed>> $records Runtime entity records, updated in place.
     */
    private function productDescriptionLinks(array $declarations, array &$records): array
    {
        $projection = RuntimeEntityManifest::project($declarations, $records, fn(array $inline): array => $this->inlineProductDescriptionLinks($inline));
        $records = $projection['records'];
        return $projection['declarations'];
    }

    private function inlineProductDescriptionLinks(array $declarations): array
    {
        $entry = '';
        foreach ($this->initialDocuments as $document) if (!empty($document['entrypoint'])) $entry = (string) $document['source_path'];
        foreach ($declarations as $index => $declaration) {
            if ('entity_collection' !== ($declaration['kind'] ?? null) || 'products' !== ($declaration['type'] ?? null)) continue;
            foreach ($declaration['payload']['entities'] ?? array() as $row => $product) {
                foreach (array('description', 'short_description') as $field) {
                    if (!is_array($product) || !is_string($product[$field] ?? null) || '' === $product[$field]) continue;
                    $origin = is_string($product['source_path'] ?? null) && '' !== $product['source_path'] ? $product['source_path'] : $entry;
                    $declarations[$index]['payload']['entities'][$row][$field] = $this->links->markup($product[$field], $origin);
                }
            }
        }
        return $declarations;
    }
}
