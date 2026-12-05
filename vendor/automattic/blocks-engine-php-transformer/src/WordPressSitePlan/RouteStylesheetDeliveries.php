<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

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
 * spelled only in those elements' markup. A runtime entity one document
 * owns (a form whose bindings all anchor in that document's blocks) renders
 * only there, so the classes it names (its controls' minted carrier classes)
 * count as that document's markup, not as something every route renders.
 * A source class conversion consumed (moved into block attributes, presets
 * or engine classes) is named by no emitted markup at all, yet the source
 * sheet's rules for it stay live wherever source evidence names it: no route
 * can carry it, so every copy leaves its arms out too, unless WordPress may
 * mint it at render ({@see self::RENDERED_CLASS}).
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
     * elements, never added at render, so they are pruned by absence exactly
     * like an authored class.
     */
    private const MINTED_CLASS = 'blocks-engine-(?:[a-z-]+-[0-9a-f]{12}-\d+|subject-class-[0-9a-f]{12})$';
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
     * @param list<array<string,mixed>> $assets
     * @param array<string,array<string,mixed>> $documentsBySource Every canonical document by source path.
     * @param string|null $shared Everything any route renders beside its own document: parts, templates, patterns, menus, runtime records and the theme. Null leaves authored class arms alone.
     * @param array<string,string> $owned Per document source path, what only that document renders beside its markup (its own runtime entities, see {@see self::documentOwnedEntities()}).
     * @param string|null $sharedRecords The records within $shared (runtime records, the theme, root documents) as opposed to its block markup, whose classes sit inside the body, never on a document root. Null reads all of $shared as records.
     * @return list<array<string,mixed>>
     */
    public static function specialize(array $assets, array $documentsBySource, ?string $shared = null, array $owned = array(), ?string $sharedRecords = null): array
    {
        $rootClasses = $routeClasses = array();
        foreach ($documentsBySource as $source => $document) {
            $classes = preg_split('/\s+/', trim((string) ($document['document_metadata']['root_attributes']['class'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: array();
            $classes = array_values(array_filter($classes, static fn(string $class): bool => 1 === preg_match(self::ROUTE_CLASS, $class)));
            $rootClasses[(string) $source] = array_fill_keys($classes, true);
            $routeClasses += array_fill_keys($classes, true);
        }
        $carried = null === $shared ? null : self::carriedClasses($assets, $documentsBySource, $shared, $owned);
        $rootTokens = self::rootTokens($assets, $documentsBySource, (string) $shared, $sharedRecords ?? (string) $shared, $owned);
        if (array() === $routeClasses && null === $carried) return $assets;
        $stylesheets = $partTargets = $targets = array();
        foreach ($assets as $index => $asset) {
            $targets[strtolower((string) ($asset['target_path'] ?? ''))] = true;
            foreach ($asset['stylesheet_parts'] ?? array() as $path) $partTargets[(string) $path] = true;
            if ('css' === ($asset['kind'] ?? null) && is_string($asset['content'] ?? null)) $stylesheets[$index] = $asset['content'];
        }
        $copies = array();
        foreach ($assets as $index => &$asset) {
            if (!isset($stylesheets[$index]) || isset($asset['payload_reference']) || 'editor' === ($asset['stylesheet_target'] ?? 'both')
                || empty($asset['stylesheet_instances']) || isset($asset['stylesheet_parts']) || isset($asset['stylesheet_replays']) || isset($asset[self::FIELD])
                || isset($partTargets[(string) ($asset['target_path'] ?? '')])
                || !str_ends_with(strtolower((string) ($asset['target_path'] ?? '')), '.css') || self::imported($asset, $stylesheets, $index)) continue;
            preg_match_all('/(?<!\\\\)\.(be-rs?-[0-9a-f]+)(?![\w\\\\-])/', $asset['content'], $matches);
            $named = array_values(array_filter(array_unique($matches[1]), static fn(string $class): bool => isset($routeClasses[$class])));
            $authored = null === $carried ? array() : self::authoredClasses($asset['content'], $carried);
            if (array() === $named && array() === $authored) continue;
            $deliveries = $byAbsent = array();
            foreach ($asset['stylesheet_instances'] as $instance) {
                $source = is_array($instance) ? ($instance['source_path'] ?? null) : null;
                if (!is_string($source) || !isset($rootClasses[$source]) || isset($deliveries[$source])) continue;
                $absent = array_values(array_filter($named, static fn(string $class): bool => !isset($rootClasses[$source][$class])));
                $present = array_values(array_diff($named, $absent));
                // A document whose markup is not known (an archive root) keeps every authored arm.
                $tokens = $carried['documents'][$source] ?? null;
                $uncarried = null === $tokens ? array() : array_keys(array_filter($authored, static fn(string $class): bool => !isset($tokens[$class])));
                $key = implode(' ', $absent) . "\n" . implode(' ', $uncarried);
                if (!array_key_exists($key, $byAbsent)) {
                    $required = array_merge($absent, $uncarried);
                    // A set lookup, not an alternation: a framework sheet's
                    // uncarried classes outgrow PCRE's pattern size.
                    $set = array_fill_keys($required, true);
                    $content = array() === $required ? $asset['content'] : AbsentCarrierSelectors::withoutArmsRequiring($asset['content'], static fn(string $text): bool => preg_match_all(self::CLASS_SPELLING, $text, $found) > 0 && array() !== array_intersect_key(array_flip($found[1]), $set));
                    $content = self::withoutSatisfiedRootGuards(self::withoutDecidedRootGates(self::withoutArmsExcludingRoot($content, $present), $present, $absent), $rootTokens);
                    $byAbsent[$key] = strlen($asset['content']) - strlen($content) < self::MIN_SAVED_BYTES || '' === trim($content) ? null : self::copy($asset, $content, $targets, $copies);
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
     * renders and no script.
     *
     * @param array{documents:array<string,array<string,true>>,elsewhere:array<string,true>,shared:array<string,true>,scripts:string} $carried
     * @return array<string,string> Spelling => class.
     */
    private static function authoredClasses(string $css, array $carried): array
    {
        $preludes = '';
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude) use (&$preludes): void {
            $preludes .= $prelude . "\n";
        });
        preg_match_all(self::CLASS_SPELLING, $preludes, $matches);
        $classes = array();
        foreach (array_unique($matches[1]) as $spelling) {
            $class = (string) preg_replace('/\\\\(.)/s', '$1', $spelling);
            if (1 === preg_match('/^-?\d/', $class) || 1 === preg_match(self::GENERATED_CLASS, $class) || isset($carried['shared'][$class]) || str_contains($carried['scripts'], $class)) continue;
            // Named by no document: consumed by conversion, unless WordPress renders it.
            if (!isset($carried['elsewhere'][$class]) && 1 === preg_match(self::RENDERED_CLASS, $class)) continue;
            $classes[$spelling] = $class;
        }
        return $classes;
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
