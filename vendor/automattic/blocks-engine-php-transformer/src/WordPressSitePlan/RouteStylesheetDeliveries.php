<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSpecificityShimCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\StepTimer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity;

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
 * what the shared sheet matches. The shared sheet then serves the frame
 * fallback and the documents without a copy, and keeps only what those can
 * match ({@see self::withoutDeliveredArms()}). Documents whose roots
 * agree on the sheet's route classes share one copy, and a copy saving less
 * than {@see MIN_SAVED_BYTES} is not written. An empty copy instead drops
 * the route's instances, unless that would leave the sheet without any
 * instances and make it global. The root route tests a copy's arms still
 * spell always hold on that root, so the copy writes them out.
 *
 * A copy also leaves out the arms that require an authored class the
 * document cannot carry: one another document's markup names (so it is an
 * authored class, not one WordPress mints at render), but neither that
 * document's own markup and root, nor anything every route renders (parts,
 * templates, patterns, menus, runtime records, the theme) nor any shipped
 * script names. Those arms style other routes' content: on this route they
 * match nothing, yet each visitor downloaded them. An engine class minted
 * from a content hash for the elements it styles counts as authored: it is
 * spelled only in those elements' markup. A rich-text marker names one
 * inline carrier the same way, by an attribute instead of a class, so a copy
 * leaves out the carriers whose marker neither the document nor anything
 * every route renders names. An id only other documents' markup prints, such
 * as the copy a device document's elements carry, selects nothing here
 * either. Compiled selector classes are a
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
    /** The {@see self::FIELD} key of the copy for views no captured document owns. */
    public const UNOWNED_VIEW = '';
    /** Asset field listing the classes whose rules that copy leaves out. */
    public const UNOWNED_VIEW_CLASSES = 'stylesheet_unowned_view_classes';
    /**
     * How many such views a copy is taken to serve: their number is unknown
     * when the theme is written, but it is never one route's copy.
     */
    private const UNOWNED_VIEWS = 2;
    /** How many views borrow a document's identity: a store's cart, checkout and account. */
    private const BORROWING_VIEWS = 3;
    /**
     * Classes a store plugin's blocks draw in the browser, where the request
     * cannot see them.
     */
    private const BROWSER_DRAWN_CLASS = '/^(?:wc-|woocommerce)/i';
    /** Ends the {@see self::FIELD} key of the copy for views that borrow a document's identity. */
    private const BORROWED = '#borrowed';

    private const ROUTE_CLASS = '/^be-rs?-[0-9a-f]+$/D';
    /**
     * Classes WordPress or the engine can put on rendered markup that the
     * block markup does not spell out (body and post classes, alignment,
     * navigation and pagination state): never pruned by absence. Where core
     * uses a common word for a closed set of classes (`format-image`,
     * `menu-item-12`, `page-id-7`, `avatar-96`), only that set is listed:
     * `.format-card` or `.menu-toggle` is an author's own class. The prefixes
     * {@see self::AUTHOR_NAMED_CLASS} splits stay whole here, so a class some
     * markup names is still kept on every route.
     */
    public const GENERATED_CLASS = '/^(?:wp-|is-|has-|(?!' . self::MINTED_CLASS . ')blocks-engine-|be-|route-class-|editor-|block-editor-|components-|align|screen-reader|skip-link|current|menu(?:$|-item|-.+-container$)|sub-menu|page(?:$|d$|d-\d|-(?:id|item|paged)-|-(?:parent|child|template|numbers|links|title)|_item)|post|type-|status-|format-(?:standard|aside|chat|gallery|link|image|quote|status|video|audio)$|category-|tag-|taxonomy-|items-justified-|open-on-|size-|attachment-|columns-|logged-in|admin-bar|home$|blog$|archive|single|search|error404|custom-|comment|even$|odd$|depth-|thread-|bypost|byuser|avatar(?:$|-\d+$|-default$)|emoji|children$|sticky|hentry|nav-)/i';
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
    /**
     * Classes that only start like one WordPress prints: `.search-tray` or
     * `.post-card`, unlike `.search-form`, `.post-7` or `.comment-body`. The
     * names excluded here are those core, its widgets and blocks, the comment
     * form and a store plugin print. A class of this shape that nothing on
     * the site names is one conversion consumed.
     */
    private const AUTHOR_NAMED_CLASS = '/^(?!post(?:$|_|ed|-\d|id-|form$|s-navigation$|-(?:categories|comments|date|edit-link|format|meta|nav|page-numbers|password|revisions|state|template|type))|search(?:$|form$|submit$|-(?:results|no-results|field|submit|icon)$|-form|-paged-)|comments?(?:$|_|form|list$|metadata$|-(?:area|author|awaiting|body|content|date|edit-link|form|link|list|meta|navigation|notes|page|pagination|reply(?:$|-(?:link|login|title)$)|respond|subscription|template|text|title))|nav-(?:links|next|previous|menu|tab)|custom-(?:background|header|html|logo|size)|columns-(?:\d|default$))(?:posts?-|search-|comments?-|nav-|custom-|columns-)/i';
    /**
     * Blocks that print other posts' saved content, whose classes no markup
     * of the document spells: core/post-content, and core/latest-posts,
     * which can print each post's full content.
     */
    private const RENDERS_POST_CONTENT = '/<!--\s+wp:(?:core\/)?(?:post-content|latest-posts)[\s\/]/';
    /** A class selector's spelling, whole (never cut at a hex escape). */
    private const CLASS_SPELLING = '/(?<!\\\\)\.((?:[\w-]|\\\\[^0-9a-fA-F\s])++)(?![\w\\\\-])/';
    /** An id selector's spelling, whole. */
    private const ID_SPELLING = '/(?<!\\\\)#((?:[\w-]|\\\\[^0-9a-fA-F\s])++)(?![\w\\\\-])/';
    /** A copy saving less than this costs more theme bytes than visitors gain. */
    private const MIN_SAVED_BYTES = 4096;
    /**
     * The share of its own copy a route may load beyond it when it shares a
     * near-identical copy with other routes ({@see self::nearCopyGroups()}).
     */
    private const NEAR_COPY_GROWTH = 0.02;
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
     * @param string|null $sharedRecords The records within $shared (runtime records, the theme) as opposed to its block markup, whose classes sit inside the body, never on a document root. Null reads all of $shared as records.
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
        $sheets = $compiledBySheet = $markersBySheet = $idsBySheet = array();
        foreach ($assets as $index => $asset) {
            if (isset($asset[self::FIELD]) || !self::hasOwnBytes($asset, $stylesheets, $index, $partTargets)) continue;
            preg_match_all('/(?<!\\\\)\.(be-rs?-[0-9a-f]+)(?![\w\\\\-])/', $asset['content'], $matches);
            $named = array_values(array_filter(array_unique($matches[1]), static fn(string $class): bool => isset($routeClasses[$class])));
            [$authored, $compiled] = null === $carried ? array(array(), array()) : self::routeClassCandidates($asset['content'], $carried);
            if (array() !== $named || array() !== $authored) $sheets[$index] = array($named, $authored);
            if (array() !== $compiled) $compiledBySheet[$index] = $compiled;
            $markers = null === $carried ? array() : array_diff_key(RichTextCarrierSelectors::markers($asset['content']), $carried['shared_markers']);
            if (array() !== $markers) $markersBySheet[$index] = $markers;
            $ids = null === $carried ? array() : self::routeIdCandidates($asset['content'], $carried);
            if (array() !== $ids) $idsBySheet[$index] = $ids;
        }
        $guarded = null === $carried || null === $sharedRecords || !str_ends_with((string) $shared, $sharedRecords) ? array() : self::excludedGuardArms($assets, $sheets, $documentsBySource, $carried, substr((string) $shared, 0, strlen((string) $shared) - strlen($sharedRecords)), $sharedRecords, $entities, $templateParts, $timer);
        $copies = array();
        foreach ($assets as $index => &$asset) {
            if (!isset($sheets[$index]) && !isset($compiledBySheet[$index]) && !isset($markersBySheet[$index]) && !isset($idsBySheet[$index])) continue;
            [$named, $authored] = $sheets[$index] ?? array(array(), array());
            $compiled = $compiledBySheet[$index] ?? array();
            $markers = $markersBySheet[$index] ?? array();
            $ids = $idsBySheet[$index] ?? array();
            $deliveries = $unloaded = $decisions = $keys = array();
            $requirements = $spelled = null;
            foreach ($asset['stylesheet_instances'] as $instance) {
                $source = is_array($instance) ? ($instance['source_path'] ?? null) : null;
                if (!is_string($source) || !isset($rootClasses[$source]) || isset($keys[$source])) continue;
                $absent = array_values(array_filter($named, static fn(string $class): bool => !isset($rootClasses[$source][$class])));
                $present = array_values(array_diff($named, $absent));
                // A document whose markup is not known (an archive root, or one
                // printing other posts' content) keeps every authored arm.
                $tokens = $carried['documents'][$source] ?? null;
                $uncarried = null === $tokens ? array() : array_keys(array_filter($authored, static fn(string $class): bool => !isset($tokens[$class])));
                $apart = array() !== $authored && isset($elements[$source]) ? self::apartRequirements($requirements ??= self::compoundRequirements($asset['content'], $spelled = self::spelledClasses($asset['content'], $authored, $carried)), $elements[$source]) : array();
                $excluded = $guarded[$index][$source] ?? array();
                $unmatched = null === $tokens ? array() : array_diff_key($compiled, $tokens);
                $unmarked = null === $tokens ? array() : array_diff_key($markers, $carried['markers'][$source]);
                $unprinted = null === $tokens ? array() : array_filter(array_diff_key($ids, $tokens), static fn(string $base): bool => '' === $base || !isset($tokens[$base]));
                $key = implode(' ', $absent) . "\n" . implode(' ', $uncarried) . "\n" . implode(',', array_keys($apart)) . "\n" . hash('sha256', implode("\n", array_keys($excluded))) . "\n" . implode(' ', array_keys($unmatched)) . "\n" . implode(' ', array_keys($unmarked)) . "\n" . implode(' ', array_keys($unprinted));
                $keys[$source] = $key;
                $decisions[$key] ??= array('required' => array_fill_keys(array_merge($absent, $uncarried), true), 'apart' => $apart, 'excluded' => $excluded, 'unmatched' => $unmatched, 'markers' => $unmarked, 'ids' => $unprinted, 'present' => array_fill_keys($present, true), 'absent' => array_fill_keys($absent, true));
            }
            $specialized = isset($sheets[$index]);
            $sheetSpelled = $spelled ?? array();
            // Every route's copy starts from the same selectors: read them once.
            $required = new AbsentClasses(self::CLASS_SPELLING, false);
            $unmatched = new AbsentClasses(self::CLASS_SPELLING, true);
            $printed = new AbsentClasses(self::ID_SPELLING, true);
            $compose = static fn(array $decision): string|false|null => self::routeCopyContent($asset['content'], $decision, $specialized, $sheetSpelled, $rootTokens, $required, $unmatched, $printed);
            $contents = array_map($compose, $decisions);
            $groups = self::nearCopyGroups($decisions, $contents, $compose);
            $byKey = array();
            foreach ($keys as $source => $key) {
                $group = $groups[$key] ?? $key;
                if (!array_key_exists($group, $byKey)) {
                    $content = $contents[$group];
                    $byKey[$group] = is_string($content) ? self::copy($asset, $content, $targets, $copies) : $content;
                }
                if (false === $byKey[$group]) $unloaded[$source] = true;
                if (!is_string($byKey[$group])) continue;
                $deliveries[$source] = $byKey[$group];
                $scope = PageStylesheets::documentScope($documentsBySource[$source]);
                if (!in_array($scope, $copies[$byKey[$group]]['scopes'], true)) $copies[$byKey[$group]]['scopes'][] = $scope;
            }
            // Routes none of whose arms can match drop their instances, as long
            // as some route still loads the sheet: one without instances would
            // load on every view.
            if (array() !== $unloaded) {
                $kept = array_values(array_filter($asset['stylesheet_instances'], static fn(mixed $instance): bool => !is_array($instance) || !isset($unloaded[(string) ($instance['source_path'] ?? '')])));
                if (array() !== $kept) $asset['stylesheet_instances'] = $kept;
            }
            if (array() === $deliveries) continue;
            ksort($deliveries, SORT_STRING);
            $asset[self::FIELD] = $deliveries;
        }
        unset($asset);
        return array_merge(array_values($assets), array_values($copies));
    }

    /**
     * The copy of $css one route (or group of routes) receives under
     * $decision: false when none of its arms can match there, null when the
     * copy saves too little to be written (the route loads the shared sheet).
     *
     * @param array{required:array<string,true>,apart:array<string,true>,excluded:array<string,true>,unmatched:array<string,true>,markers:array<string,true>,ids:array<string,true>,present:array<string,true>,absent:array<string,true>} $decision
     * @param array<string,bool> $spelled
     * @param array<string,true>|null $rootTokens
     * @param AbsentClasses $required Readings of $css, shared by its routes.
     * @param AbsentClasses $unmatched The same with comments left out.
     * @param AbsentClasses $printed The same for ids.
     * @param bool $inPlace Whether the content replaces $css instead of becoming a further file, so any saving is worth it.
     */
    private static function routeCopyContent(string $css, array $decision, bool $specialized, array $spelled, ?array $rootTokens, AbsentClasses $required, AbsentClasses $unmatched, AbsentClasses $printed, bool $inPlace = false): string|false|null
    {
        $present = array_map('strval', array_keys($decision['present']));
        $absent = array_map('strval', array_keys($decision['absent']));
        $content = self::withoutRequiredClasses($css, $decision['required'], $required, true);
        if ($specialized) {
            $content = self::withoutArmsRequiringApart($content, $decision['apart'], $spelled);
            $content = self::withoutArms($content, $decision['excluded']);
        }
        $unprinted = static fn(string $css): string => self::withoutRequiredClasses(RichTextCarrierSelectors::withoutMarkers($css, $decision['markers']), $decision['ids'], $printed, false);
        $content = $unprinted($content);
        if ($specialized) {
            $content = self::withoutSatisfiedRootGuards(self::withoutDecidedRootGates(self::withoutArmsExcludingRoot($content, $present), $present, $absent), $rootTokens);
            // Extra selector compaction belongs to the route copy, not
            // to shared assets such as the navigation compatibility sheet.
            $content = CssSpecificityShimCompactor::stylesheet($content, mixedArms: true);
            // Written-out gates can leave two route variants of one
            // source rule spelling the same arm: ship it once.
            $content = (new CssStylesheetTransformer())->withoutRestatedArms(CssSelectorListCompactor::withoutSubsumedArmsInStylesheet($content));
            $content = CssSelectorListCompactor::mergeClassWhereListsInStylesheet($content);
        }
        if ('' !== trim($content)) {
            // Apply the compiled-class proof to the CSS this route
            // would otherwise receive, not to an undelivered copy.
            if (!$inPlace && !self::worthCopying($css, $content)) $content = $unprinted($css);
            $content = self::withoutRequiredClasses($content, $decision['unmatched'], $unmatched, false);
        }
        if ('' === trim($content) && '' !== trim($css)) return false;
        return $inPlace || self::worthCopying($css, $content) ? $content : null;
    }

    /**
     * Route copies that differ by less than {@see MIN_SAVED_BYTES} share one
     * copy. A copy saving a route less than that against the shared sheet is
     * not written; the same holds against another route's copy: two routes
     * whose markup differs by a few classes would otherwise each ship a
     * near-full copy of the sheet. A group's copy is composed from the
     * decisions every member shares (an arm leaves only when it can match
     * on none of them, a root gate is written out only when every member's
     * root decides it), so on each member it matches what that member's own
     * copy matches, plus arms that match nothing there. A route joins a
     * group when the group's copy outweighs neither its own copy nor any
     * member's by {@see MIN_SAVED_BYTES} or by more than
     * {@see NEAR_COPY_GROWTH} of that copy.
     *
     * @param array<string,array{required:array<string,true>,apart:array<string,true>,excluded:array<string,true>,unmatched:array<string,true>,markers:array<string,true>,ids:array<string,true>,present:array<string,true>,absent:array<string,true>}> $decisions
     * @param array<string,string|false|null> $contents By decision key; group keys are added.
     * @param callable(array<string,mixed>):(string|false|null) $compose
     * @return array<string,string> Member decision key => its group's key in $contents.
     */
    private static function nearCopyGroups(array &$decisions, array &$contents, callable $compose): array
    {
        $copies = array_filter($contents, 'is_string');
        if (count($copies) < 2) return array();
        $rules = array_map(static fn(string $css): array => self::ruleBytes($css), $copies);
        $groups = array();
        foreach ($copies as $key => $content) {
            // Estimate each candidate group's growth from the rules it does not
            // share with each member before composing the group's copy.
            $candidates = array();
            foreach ($groups as $index => $group) {
                $union = $group['rules'] + $rules[$key];
                $worst = 0;
                foreach (array_merge($group['members'], array($key)) as $member) {
                    $growth = array_sum(array_diff_key($union, $rules[$member]));
                    if (!self::nearCopy($copies[$member], $growth)) continue 2;
                    $worst = max($worst, $growth);
                }
                $candidates[$index] = $worst;
            }
            asort($candidates, SORT_NUMERIC);
            foreach (array_keys($candidates) as $index) {
                $group = $groups[$index];
                $decision = self::sharedDecision($decisions[$group['key']], $decisions[$key]);
                $merged = $compose($decision);
                if (!is_string($merged)) continue;
                foreach (array_merge($group['members'], array($key)) as $member) {
                    if (!self::nearCopy($copies[$member], strlen($merged) - strlen($copies[$member]))) continue 2;
                }
                $groupKey = 'group' . "\n" . hash('sha256', serialize($decision));
                $decisions[$groupKey] = $decision;
                $contents[$groupKey] = $merged;
                $groups[$index] = array('key' => $groupKey, 'members' => array_merge($group['members'], array($key)), 'rules' => self::ruleBytes($merged));
                continue 2;
            }
            $groups[] = array('key' => $key, 'members' => array($key), 'rules' => $rules[$key]);
        }
        $byMember = array();
        foreach ($groups as $group) {
            if (count($group['members']) < 2) continue;
            foreach ($group['members'] as $member) $byMember[(string) $member] = $group['key'];
        }
        return $byMember;
    }

    /** Whether a route whose own copy is $own may load $growth more bytes from a shared copy. */
    private static function nearCopy(string $own, int $growth): bool
    {
        return $growth < self::MIN_SAVED_BYTES && $growth <= strlen($own) * self::NEAR_COPY_GROWTH;
    }

    /**
     * The decisions two routes (or groups) share.
     *
     * @param array<string,array<string,true>> $a
     * @param array<string,array<string,true>> $b
     * @return array<string,array<string,true>>
     */
    private static function sharedDecision(array $a, array $b): array
    {
        $shared = array();
        foreach ($a as $name => $set) $shared[$name] = array_intersect_key($set, $b[$name]);
        return $shared;
    }

    /**
     * Each style rule of $css, keyed by its at-rule context, prelude and
     * body, with its length.
     *
     * @return array<string,int>
     */
    private static function ruleBytes(string $css): array
    {
        $rules = array();
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body, array $ancestors = array()) use (&$rules): void {
            $rule = implode('{', $ancestors) . '{' . $prelude . '{' . $body;
            $rules[$rule] = strlen($prelude) + strlen($body) + 2;
        });
        return $rules;
    }

    private static function worthCopying(string $original, string $content): bool
    {
        return strlen($original) - strlen($content) >= self::MIN_SAVED_BYTES && '' !== trim($content);
    }

    /** @param array<string,true> $set */
    private static function withoutRequiredClasses(string $css, array $set, AbsentClasses $readings, bool $compactGuards): string
    {
        return array() === $set ? $css : AbsentCarrierSelectors::withoutArmsRequiring($css, $readings->select($set), $compactGuards);
    }

    /**
     * Per stylesheet and document whose markup is known, the sorted guarded
     * arms the document's own values exclude ({@see ExcludedGuardArms}). A
     * document's markup is indexed once and read against every sheet
     * delivered to it before the next document's is indexed. The common
     * markup's index and what the records and scripts name are shared; each
     * sheet's arms are read once.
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
        $total = count($bySource);
        if (0 === $total) return array();
        $guarded = $arms = $reliable = $scripted = array();
        // Bounded by the classes the sheets' arms name, which $arms holds.
        $namedByScript = static function (string $class) use ($carried, &$scripted): bool {
            return $scripted[$class] ??= str_contains($carried['scripts'], $class);
        };
        // The records are the same for every document: read them once.
        $recordTokens = self::tokens($records);
        foreach (array_replace(...array_values($bySource)) as $index => $_) $reliable[$index] = array_diff_key(self::markupOnlyClasses((string) $assets[$index]['content'], $carried), $recordTokens);
        unset($recordTokens);
        $sharedIndex = null;
        $done = 0;
        $timer?->progress('compose.site_plan.asset_writes.route_guards', 0, $total);
        foreach ($bySource as $source => $indexes) {
            $markup = (string) $documentsBySource[$source]['canonical_block_markup'] . "\n" . ($templateParts[$source] ?? '') . "\n";
            if (count($bySource) > 1 && '' !== $common) $sharedIndex ??= new ExcludedGuardArms($common);
            $document = null === $sharedIndex ? new ExcludedGuardArms($markup . $common) : new ExcludedGuardArms($markup, $sharedIndex);
            $loose = self::tokens(self::rootMetadata($documentsBySource[$source]) . "\n" . ($entities[$source] ?? ''));
            foreach ($indexes as $index => $_) {
                $excluded = $document->excluded($arms[$index] ??= ExcludedGuardArms::arms((string) $assets[$index]['content']), array_diff_key($reliable[$index], $loose), $namedByScript, $generated);
                ksort($excluded, SORT_STRING);
                $guarded[$index][(string) $source] = $excluded;
            }
            $timer?->progress('compose.site_plan.asset_writes.route_guards', ++$done, $total);
        }
        return $guarded;
    }

    /**
     * Runtime declarations split into what every route can render and the
     * entities documents own: an entity whose source path and every
     * binding's source path name canonical documents is rendered at those
     * bindings only, inside those documents' blocks. A product with a card on
     * one page and a form on another belongs to both. Entities owned by a
     * part, a template or no known document stay shared, as does everything
     * else in their declarations.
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
                $owners = is_string($source) && is_array($bindings) && array() !== $bindings ? array($source => true) : array();
                foreach (array() === $owners ? array() : $bindings as $binding) $owners[is_array($binding) ? (string) ($binding['source_path'] ?? '') : ''] = true;
                if (array() === $owners || array() !== array_diff_key($owners, $documentsBySource)) {
                    $kept[$key] = $entity;
                    continue;
                }
                foreach ($owners as $owner => $_) $owned[$owner][] = $entity;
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
    public static function documentTemplate(array $document, array $templates): ?string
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
     * near-full copy per route. A route's weight includes the CSS its runtime
     * entities add outside the plan ({@see RuntimeEntityStyleWeight}).
     *
     * @param list<array<string,mixed>> $assets
     * @param list<array<string,mixed>> $pages
     * @param list<array<string,mixed>> $rootDocuments
     * @param array<string,int> $runtimeBytes By document source path.
     * @return list<array<string,mixed>>
     */
    public static function withoutUnneededCopies(array $assets, array $pages, array $rootDocuments = array(), array $runtimeBytes = array()): array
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
                $weights[$source] ??= ($runtimeBytes[$source] ?? 0) + array_sum(array_map(static fn(array $sheet): int => 'editor' === $sheet['stylesheet_target'] ? 0 : $bytes[$sheet['target_path']] ?? 0, ThemeBootstrap::documentStylesheets($plan, (string) $source)));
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
     * A sheet whose documents load copies stays behind for the views no
     * captured document owns (an entry made after the import, a plugin's
     * page, search), and still carried every route's gated arms there. Those
     * views carry only the root classes the bootstrap lends them, so the
     * sheet keeps the arms that can match on them, or on a document that
     * still loads the sheet itself. Arms requiring authored classes stay: an
     * owner can copy captured content into a new entry.
     *
     * @param list<array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $rootDocuments
     * @return list<array<string,mixed>>
     */
    public static function withoutDeliveredArms(array $assets, array $pages, array $rootDocuments = array()): array
    {
        if (array() === array_filter(array_column($assets, self::FIELD))) return $assets;
        $documents = StylesheetScopes::documentsBySource($pages, $rootDocuments);
        $routeClasses = static fn(array $classes): array => array_filter($classes, static fn(int|string $class): bool => 1 === preg_match(self::ROUTE_CLASS, (string) $class), ARRAY_FILTER_USE_KEY);
        $rootClasses = array_map(static fn(array $document): array => $routeClasses(array_fill_keys(preg_split('/\s+/', (string) ($document['document_metadata']['root_attributes']['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array(), true)), $documents);
        $known = array_replace(array(), ...array_values($rootClasses));
        $borrowing = array_merge(
            array_map($routeClasses, DocumentRootContext::uncapturedRootClasses(array_merge($pages, $rootDocuments))),
            array_values(array_intersect_key($rootClasses, ThemeBootstrap::documentsWithoutOwnSequence($assets, $pages, $rootDocuments)))
        );
        foreach ($assets as $index => $asset) {
            if (empty($asset[self::FIELD])) continue;
            $sources = array_fill_keys(array_column($asset['stylesheet_instances'], 'source_path'), true);
            $roots = array_merge($borrowing, array_values(array_intersect_key($rootClasses, array_diff_key($sources, $asset[self::FIELD]))));
            preg_match_all('/(?<!\\\\)\.(be-rs?-[0-9a-f]+)(?![\w\\\\-])/', $asset['content'], $matches);
            $named = array_intersect_key(array_fill_keys($matches[1], true), $known);
            $absent = array_diff_key($named, ...$roots);
            if (array() === $absent) continue;
            $decision = array('required' => $absent, 'apart' => array(), 'excluded' => array(), 'unmatched' => array(), 'markers' => array(), 'ids' => array(), 'present' => array_intersect_key($named, ...$roots), 'absent' => $absent);
            $content = self::routeCopyContent($asset['content'], $decision, true, array(), null, new AbsentClasses(self::CLASS_SPELLING, false), new AbsentClasses(self::CLASS_SPELLING, true), new AbsentClasses(self::ID_SPELLING, true), true);
            if (null !== $content) $assets[$index] = CompiledAssets::withRewrittenTextContent($asset, (string) $content);
        }
        return $assets;
    }

    /**
     * A view no captured document owns (a cart, an account page, a page made
     * after the import) loads the whole shared sheet, including the rules only
     * the captured documents' own elements match. Its owner can still copy
     * captured content into it, so those rules leave only in a copy the view
     * loads when nothing it rendered carries a class they require
     * ({@see UnownedViewStylesheets}). Classes the bootstrap can lend to such
     * a view's root stay in the copy.
     *
     * Like a route's copy, it is written only when the views it serves save
     * more than it adds to the theme, or when one would exceed the CSS budget.
     *
     * A view can also borrow a document's identity ($lent) and load that
     * document's own sheets. Each of them gets such a copy when those
     * views save more than it adds; the document itself keeps the sheet.
     *
     * @param list<array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $rootDocuments
     * @param string $shared Everything any route renders beside its own document, as {@see self::specialize()} reads it.
     * @param array<string,string> $owned Per document source path, what only that document renders beside its markup.
     * @param ?string $lent Source path of the document whose identity other views borrow.
     * @return list<array<string,mixed>>
     */
    public static function withUnownedViewCopies(array $assets, array $pages, array $rootDocuments, string $shared, array $owned = array(), ?string $lent = null): array
    {
        $documents = StylesheetScopes::documentsBySource($pages, $rootDocuments);
        $carried = self::carriedClasses($assets, $documents, $shared, $owned);
        if (null === $carried) return $assets;
        $roots = self::tokens(implode("\n", array_map(self::rootMetadata(...), $documents)));
        $stylesheets = $bytes = $targets = array();
        $partTargets = self::deliveryTargets($assets);
        foreach ($assets as $index => $asset) {
            $targets[strtolower((string) ($asset['target_path'] ?? ''))] = true;
            foreach ($asset['stylesheet_parts'] ?? array() as $path) $partTargets[(string) $path] = true;
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $stylesheets[$index] = $asset['content'];
            $bytes[(string) $asset['target_path']] = strlen($asset['content']);
        }
        $weight = 0;
        $fallbacks = array();
        foreach (ThemeBootstrap::stylesheetDelivery($assets, $pages, $rootDocuments)['enqueues'] as $enqueue) {
            if (null !== $enqueue['route'] || (!$enqueue['fallback'] && 'true' !== $enqueue['condition'])) continue;
            $weight += $bytes[$enqueue['target_path']] ?? 0;
            if ($enqueue['fallback']) $fallbacks[$enqueue['target_path']] = true;
        }
        $copies = array();
        $lighter = static function (array $asset, int $views, bool $overBudget) use ($carried, $roots, &$targets, &$copies): ?array {
            [$authored, $compiled] = self::routeClassCandidates($asset['content'], $carried);
            $keeps = static fn(string $class): bool => isset($roots[$class]) || 1 === preg_match(self::BROWSER_DRAWN_CLASS, $class);
            $authored = array_filter($authored, static fn(string $class): bool => !$keeps($class));
            $compiled = array_filter($compiled, static fn(int|string $class): bool => !$keeps((string) $class), ARRAY_FILTER_USE_KEY);
            if (array() === $authored && array() === $compiled) return null;
            $decision = array('required' => array_fill_keys(array_keys($authored), true), 'apart' => array(), 'excluded' => array(), 'unmatched' => $compiled, 'markers' => array(), 'ids' => array(), 'present' => array(), 'absent' => array());
            $content = self::routeCopyContent($asset['content'], $decision, true, array(), null, new AbsentClasses(self::CLASS_SPELLING, false), new AbsentClasses(self::CLASS_SPELLING, true), new AbsentClasses(self::ID_SPELLING, true));
            if (!is_string($content)) return null;
            if ($views * (strlen($asset['content']) - strlen($content)) <= strlen($content) && !$overBudget) return null;
            $copy = self::copy($asset, $content, $targets, $copies);
            if (null === $copy) return null;
            $copies[$copy]['scopes'] = array(array('kind' => 'global'));
            $classes = array_values(array_unique(array_merge(array_values($authored), array_map('strval', array_keys($compiled)))));
            sort($classes, SORT_STRING);
            $copies[$copy][self::UNOWNED_VIEW_CLASSES] = $classes;
            return array($copy, $classes);
        };
        $byTarget = array_column($assets, null, 'target_path');
        $twins = array();
        foreach ($assets as $index => $asset) {
            if (!self::hasOwnBytes($asset, $stylesheets, $index, $partTargets)) continue;
            $copy = isset($fallbacks[(string) ($asset['target_path'] ?? '')]) ? $lighter($asset, self::UNOWNED_VIEWS, $weight > self::ROUTE_CSS_BUDGET_BYTES) : null;
            if (null !== $copy) [$assets[$index][self::FIELD][self::UNOWNED_VIEW], $assets[$index][self::UNOWNED_VIEW_CLASSES]] = $copy;
            if (null === $lent || !in_array($lent, array_column($asset['stylesheet_instances'], 'source_path'), true)) continue;
            // The lent document loads its own copy of the sheet, or the sheet.
            $own = $asset[self::FIELD][$lent] ?? null;
            $sheet = $byTarget[$own ?? ''] ?? $asset;
            // A capture can link one sheet twice, once per device.
            $key = ArtifactPath::directory((string) ($sheet['reference_origin'] ?? $sheet['source_path'])) . "\0" . $sheet['content'];
            if (null !== $own || null === $copy) $copy = $twins[$key] ??= $lighter($sheet, self::BORROWING_VIEWS, false);
            if (null !== $copy) $assets[$index][self::FIELD][$lent . self::BORROWED] = $copy[0];
        }
        return array_merge($assets, array_values($copies));
    }

    /**
     * The copy of $asset a view borrowing $source's identity loads in its
     * place, and the classes it must not render for that.
     *
     * @param array<string,mixed> $asset
     * @param array<string,array<string,mixed>> $byTarget
     * @return array{target_path:string,classes:list<string>}|null
     */
    public static function borrowedCopy(array $asset, string $source, array $byTarget): ?array
    {
        $copy = $asset[self::FIELD][$source . self::BORROWED] ?? '';
        return isset($byTarget[$copy]) ? array('target_path' => $copy, 'classes' => $byTarget[$copy][self::UNOWNED_VIEW_CLASSES]) : null;
    }

    /**
     * Whether a sheet documents link is delivered by its own bytes: not
     * through parts or replays, not a part or an import of another sheet.
     *
     * @param array<string,mixed> $asset
     * @param array<int,string> $stylesheets
     * @param array<string,true> $partTargets
     */
    private static function hasOwnBytes(array $asset, array $stylesheets, int $index, array $partTargets): bool
    {
        return isset($stylesheets[$index]) && !isset($asset['payload_reference']) && 'editor' !== ($asset['stylesheet_target'] ?? 'both')
            && !empty($asset['stylesheet_instances']) && !isset($asset['stylesheet_parts']) && !isset($asset['stylesheet_replays'])
            && !isset($partTargets[(string) ($asset['target_path'] ?? '')])
            && str_ends_with(strtolower((string) ($asset['target_path'] ?? '')), '.css') && !self::imported($asset, $stylesheets, $index);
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
     * add any class) only guards after a combinator leave, and the pairs a
     * gate writes: `:where(:root) X` beside `X:where(:root)` select X below
     * the root and X as the root, which is every X.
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
            $written = count($arms);
            $arms = self::withoutRootGuardPairs(array_map('trim', $arms));
            $changed = count($arms) !== $written;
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

    /**
     * The arms with each `:where(:root) X` whose list also has X with
     * `:where(:root)` on its leading compound written as one plain X.
     *
     * @param list<string> $arms
     * @return list<string>
     */
    private static function withoutRootGuardPairs(array $arms): array
    {
        $guard = ':where(:root)';
        $roots = array();
        foreach ($arms as $index => $arm) {
            $at = strpos($arm, $guard);
            if (false === $at || 0 === $at || str_contains($arm, '&')) continue;
            $tokens = CssSelectorTokenizer::tokenize($arm);
            // Only a guard on the leading compound itself, not one in an argument.
            if (!$tokens['supported'] || array() === $tokens['compounds']) continue;
            $leading = $tokens['compounds'][0];
            $bare = self::withoutSubjectGuards($leading, $guard);
            $span = $tokens['compound_spans'][0];
            if ($bare !== $leading) $roots[substr($arm, 0, $span['start']) . $bare . substr($arm, $span['end'])] = $index;
        }
        foreach (array() === $roots ? array() : $arms as $index => $arm) {
            if (!str_starts_with($arm, $guard . ' ')) continue;
            $rest = ltrim(substr($arm, strlen($guard)));
            if (!isset($roots[$rest])) continue;
            $arms[$index] = $rest;
            unset($arms[$roots[$rest]], $roots[$rest]);
        }
        return array_values($arms);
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

    /** $compound without its top-level root guards (none inside parentheses or strings). */
    private static function withoutSubjectGuards(string $compound, string $guard = ':where(:root *)'): string
    {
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
            $text .= "\n" . self::rootMetadata($document);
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
     * A document's metadata with the classes its `<html>` and `<body>` print:
     * one WordPress prints too (`single`, `blog`) is selected through a marker
     * the bootstrap adds beside it.
     *
     * @param array<string,mixed> $document
     */
    private static function rootMetadata(array $document): string
    {
        $metadata = $document['document_metadata'] ?? null;
        foreach (array('root_attributes', 'body_attributes') as $field) {
            if (is_array($metadata[$field] ?? null)) $metadata[$field] = SourceClassIdentity::projectRoot($metadata[$field]);
        }
        return (string) json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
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
     * @return array{documents:array<string,array<string,true>>,elsewhere:array<string,true>,shared:array<string,true>,scripts:string,markers:array<string,array<string,true>>,shared_markers:array<string,true>,id_suffixes:list<string>}|null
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
        $documents = $elsewhere = $markers = array();
        foreach ($documentsBySource as $source => $document) {
            $metadata = self::rootMetadata($document);
            // Of an archive only its root is known: other documents do not
            // carry its classes, and it keeps every authored arm itself.
            if (!is_string($document['canonical_block_markup'] ?? null)) {
                $elsewhere += self::tokens($metadata);
                continue;
            }
            $rendered = $document['canonical_block_markup'] . "\n" . $metadata . "\n" . ($owned[(string) $source] ?? '');
            $tokens = self::tokens($rendered);
            $elsewhere += $tokens;
            // A document that renders other posts' content can carry their
            // classes. A query loop alone does not: its post template's blocks
            // are in the markup, and core/post-excerpt prints the excerpt
            // through wp_trim_words(), which strips every tag. What WordPress
            // adds around each post (post classes, featured image classes) is
            // generated, never pruned by absence.
            if (1 === preg_match(self::RENDERS_POST_CONTENT, $document['canonical_block_markup'])) continue;
            $documents[(string) $source] = $tokens;
            $markers[(string) $source] = RichTextCarrierSelectors::markers($rendered);
        }
        $suffixes = array();
        foreach (array_merge(array($shared), array_filter(array_column($documentsBySource, 'canonical_block_markup'), 'is_string')) as $markup) {
            if (preg_match_all('/"' . PostDeviceDocuments::SLOT_ID_SUFFIX . '":("(?:[^"\\\\]|\\\\.)+")/', $markup, $slots)) foreach ($slots[1] as $suffix) $suffixes[(string) json_decode($suffix)] = true;
        }
        unset($suffixes['']);
        return array('id_suffixes' => array_map('strval', array_keys($suffixes)), 'documents' => $documents, 'elsewhere' => $elsewhere, 'shared' => self::tokens($shared . "\n" . $scripts), 'scripts' => $scripts, 'markers' => $markers, 'shared_markers' => RichTextCarrierSelectors::markers($shared . "\n" . $scripts));
    }

    /**
     * The sheet's class selectors (as spelled in it) naming an authored class
     * some document carries, or one conversion consumed (no emitted markup
     * names it, and WordPress does not render it), but nothing every route
     * renders and no script. Compiled classes are returned separately so they
     * never enter the authored proofs.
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
            // Minted by the compiler for elements in the markup, so one no
            // markup names lost its elements to conversion.
            if ($spelling === $class && 1 === preg_match(self::COMPILED_CLASS, $class)) {
                $compiled[$class] = true;
                continue;
            }
            $named = isset($carried['elsewhere'][$class]);
            if (1 === preg_match('/^-?\d/', $class) || (1 === preg_match(self::GENERATED_CLASS, $class) && !EngineMarker::isSelectorHook($class) && ($named || 1 !== preg_match(self::AUTHOR_NAMED_CLASS, $class)))) continue;
            // Named by no document: consumed by conversion, unless WordPress renders it.
            if (!$named && 1 === preg_match(self::RENDERED_CLASS, $class)) continue;
            $classes[$spelling] = $class;
        }
        return array($classes, $compiled);
    }

    /**
     * The ids the sheet's selectors name that some document's markup prints,
     * but nothing every route renders and no script names. The theme can
     * render a post's content a second time with a suffix on each id
     * ({@see PostDeviceDocuments::SLOT_ID_SUFFIX}): such an id maps to the
     * printed id it is made of, every other one to an empty string.
     *
     * @param array{elsewhere:array<string,true>,shared:array<string,true>,scripts:string,id_suffixes:list<string>} $carried
     * @return array<string,string>
     */
    private static function routeIdCandidates(string $css, array $carried): array
    {
        $ids = array();
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude) use (&$ids): void {
            if (preg_match_all(self::ID_SPELLING, $prelude, $matches)) $ids += array_fill_keys($matches[1], true);
        });
        $candidates = array();
        foreach (array_keys($ids) as $id) {
            $id = (string) $id;
            if (!isset($carried['elsewhere'][$id]) || isset($carried['shared'][$id]) || str_contains($carried['scripts'], $id)) continue;
            $base = '';
            foreach ($carried['id_suffixes'] as $suffix) if (str_ends_with($id, $suffix)) $base = substr($id, 0, -strlen($suffix));
            if ('' === $base || !isset($carried['shared'][$base])) $candidates[$id] = $base;
        }
        return $candidates;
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
            $rest .= "\n" . self::rootMetadata($document) . "\n" . ($entities[$source] ?? '');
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
        $name = ArtifactPath::filename((string) ($asset['target_path'] ?? $asset['source_path'] ?? ''));
        if ('' === $name) return true;
        foreach ($stylesheets as $other => $css) {
            if ($other !== $index && str_contains($css, $name)) return true;
        }
        return false;
    }
}
