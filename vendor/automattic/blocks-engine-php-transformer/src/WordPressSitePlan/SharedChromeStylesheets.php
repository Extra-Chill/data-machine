<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\CssUrlRewriter;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssIdent;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\DeclarationCascade;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\RenderEquivalentMarkup;
use Automattic\BlocksEngine\PhpTransformer\Support\StepTimer;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;

/**
 * Projects the author CSS that shared chrome needs into the stylesheets that
 * render it.
 *
 * Headers, footers and other template parts render on every route, while the
 * author rules that style them arrive inside each page's stylesheets. This
 * class finds the rules that target chrome hooks, scopes them to the chrome
 * the plan shares across documents, and keeps detached chrome painting in its
 * source order.
 *
 * Stateless: every method is a pure function of its inputs.
 */
final class SharedChromeStylesheets
{
    // Subject-class projections share the zero-weight marker carrier's cascade.
    // Lift both together so the later-enqueued chrome sheet preserves source order.
    /** A compiler route gate compound: `:where(:root:is(.be-r-…))`, `:where(:root:not(.be-r-…))` or `:where(:root.be-r)`. */
    private const ROUTE_GATE = '/^:where\(:root(?::(?:is|not)\((?:\.be-r-[a-f0-9]+,?)+\)|\.be-r(?::not\((?:\.be-r-[a-f0-9]+,?)+\))?)\)$/';

    private const GENERATED_CLASS_PATTERN = '/blocks-engine-(?:[a-z-]+-[0-9a-f]{12}-\d+|subject-class-[0-9a-f]{12})(?![\w-])/';

    private const BOX_PROPERTIES = '/(?:^|[;{\s])(?:(?:max-)?width|z-index|overflow(?:-[xy])?|inset|top|right|bottom|left)\s*:/i';

    /**
     * Authored classes and ids in shared chrome markup, read from rendered HTML
     * and from block attributes (a dynamic block such as a navigation link keeps
     * its classes only in its comment). Engine and WordPress utility classes are
     * excluded: they are not the author's hooks and are shared with unrelated
     * content. An editor-anchor class stands for the source id it re-expresses.
     *
     * @return array{class:array<string,true>,id:array<string,true>}
     */
    private static function authoredChromeHooks(string $markup): array
    {
        $hooks = array('class' => array(), 'id' => array());
        foreach (self::authoredChromeElementHooks($markup) as $element) {
            $hooks['class'] += $element['class'];
            $hooks['id'] += $element['id'];
        }
        return $hooks;
    }

    /**
     * authoredChromeHooks() grouped by the element (HTML start tag or block
     * comment) that carries them, with the generated marker classes it carries.
     *
     * @return list<array{class:array<string,true>,id:array<string,true>,marker:array<string,true>}>
     */
    private static function authoredChromeElementHooks(string $markup): array
    {
        $elements = array();
        preg_match_all('/<[a-zA-Z][^\s>\/]*((?:[^>"]|"[^"]*")*)>/', $markup, $tags);
        foreach ($tags[1] as $attributes) {
            $classes = preg_match('/\sclass="([^"]*)"/', $attributes, $class) ? preg_split('/\s+/', html_entity_decode($class[1], ENT_QUOTES | ENT_HTML5)) : array();
            $ids = preg_match('/\sid="([^"]+)"/', $attributes, $id) ? array(html_entity_decode($id[1], ENT_QUOTES | ENT_HTML5)) : array();
            if (array() !== $classes || array() !== $ids) $elements[] = self::selectorHooks($classes ?: array(), $ids) + array('marker' => self::generatedMarkers($classes ?: array()));
        }
        preg_match_all('/<!--\s*wp:[a-z0-9\/-]+\s+(\{.*?\})\s*\/?-->/s', $markup, $comments);
        foreach ($comments[1] as $json) {
            $attrs = json_decode($json, true);
            $classes = is_string($attrs['className'] ?? null) ? (preg_split('/\s+/', $attrs['className']) ?: array()) : array();
            $ids = is_string($attrs['anchor'] ?? null) ? array($attrs['anchor']) : array();
            if (array() !== $classes || array() !== $ids) $elements[] = self::selectorHooks($classes, $ids) + array('marker' => self::generatedMarkers($classes));
        }
        return $elements;
    }

    /**
     * @param array<int,mixed> $classes
     * @return array<string,true>
     */
    private static function generatedMarkers(array $classes): array
    {
        $markers = array();
        foreach ($classes as $class) if (is_string($class) && 1 === preg_match(self::GENERATED_CLASS_PATTERN, $class, $match)) $markers[$match[0]] = true;
        return $markers;
    }

    /**
     * @param array<int,mixed> $classes
     * @param array<int,mixed> $ids
     * @return array{class:array<string,true>,id:array<string,true>}
     */
    private static function selectorHooks(array $classes, array $ids): array
    {
        $hooks = array('class' => array(), 'id' => array());
        foreach ($ids as $id) if (is_string($id) && '' !== $id) $hooks['id'][$id] = true;
        foreach ($classes as $class) {
            if (!is_string($class) || '' === $class) continue;
            $hook = self::selectorHook('.', $class);
            if (null !== $hook) $hooks[$hook[0]][$hook[1]] = true;
        }
        return $hooks;
    }

    /** Page markup with its `<header>` and `<footer>` landmarks removed: the route's own content. */
    private static function withoutLandmarks(string $markup): string
    {
        $content = '';
        $depth = 0;
        $offset = 0;
        preg_match_all('/<(\/?)(header|footer)\b[^>]*>/i', $markup, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($tags as $tag) {
            $closing = '/' === $tag[1][0];
            if (!$closing && 0 === $depth) $content .= substr($markup, $offset, $tag[0][1] - $offset);
            $depth = max(0, $depth + ($closing ? -1 : 1));
            if ($closing && 0 === $depth) $offset = $tag[0][1] + strlen($tag[0][0]);
        }
        return 0 === $depth ? $content . substr($markup, $offset) : $content;
    }

    /**
     * A shared shell part is rendered by the template, outside the ancestors it
     * sat under in the source. A selector that reaches chrome through a leading
     * run of those ancestors (`#page-root .menu .item`) also accepts the
     * template part wrapper in their place. The wrapper arm sits in `:where()`,
     * so the rule keeps the source specificity, and the original ancestors
     * still match where they remain.
     *
     * An ancestor class that only some routes carried is route state
     * (`#page-root.landing .menu`). The wrapper arm cannot test it, so it is
     * gated to the routes whose ancestor carried every such class in the run.
     *
     * A run behind a device-document scope with no route state is re-anchored
     * only when its subject (the selector after the run) selects an element of
     * a detached part within that device document, and the arm names only the
     * roots enclosing such an element. `$subjectRoots` answers that from the
     * parts' markup; without it such a run is left as written.
     *
     * @param array{class:array<string,true>,id:array<string,true>} $context
     * @param array<int,string> $roots
     * @param array<string,array<string,true>> $stateRoutes Stamped route classes by route-state ancestor class.
     * @param (callable(?string,list<string>):list<string>)|null $subjectRoots Roots of the detached parts carrying an element the subject selects (every root when null), within the named device documents.
     * @param array{gate:string,ancestor:string,state:string,scope:string,hooks:list<string>}|null $inheritedParts Receives an inherited subject's pieces, so subjects sharing an ancestor can name every wrapper in one arm.
     */
    private static function reanchoredDetachedContextSelector(string $selector, array $context, array $roots, bool $inheritedSubject = false, array $stateRoutes = array(), ?callable $subjectRoots = null, ?array &$inheritedParts = null): string
    {
        $inheritedParts = null;
        if (array() === $roots) return $selector;
        // Reuse the ancestor-run rewrite for declarations on the ancestor
        // itself. The synthetic leaf is removed below; only its wrapper inherits.
        if ($inheritedSubject) $selector .= ' .blocks-engine-inherited-context';
        // Compounds interleaved with their explicit combinators; descendant
        // whitespace is implied by the join below.
        $tokens = CssSelectorTokenizer::tokenize($selector);
        if (!$tokens['supported']) return $inheritedSubject ? '' : $selector;
        $compounds = array();
        foreach ($tokens['compounds'] as $index => $compound) {
            $compounds[] = $compound;
            $combinator = $tokens['combinators'][$index] ?? ' ';
            if (' ' !== $combinator) $compounds[] = $combinator;
        }
        // A capture scopes a responsive variant's rules by that variant's root
        // (`:where(.data-blocks-engine-capture-mobile-document) #page-root #footer`)
        // or by its device document (`:where([data-be-d="desktop"]) …`). The
        // variant root is not an ancestor the chrome was hoisted out of: the
        // part carries its own variant group. Keep the scope in front of the
        // run being re-anchored, and require it on the wrapper arm, so the
        // rule keeps reaching only that variant's copy of the chrome.
        // A compiler route gate (`:where(:root:is(.be-r-…))`) leads a rule a
        // route stylesheet kept for its own routes. It tests the document
        // root, an ancestor of the part as much as of the route content, so it
        // stays in front of the re-anchored run and still gates both arms.
        $gates = 0;
        foreach ($compounds as $index => $compound) {
            if (!isset($compounds[$index + 1]) || in_array($compounds[$index + 1], array('>', '+', '~'), true) || !preg_match(self::ROUTE_GATE, $compound)) break;
            $gates = $index + 1;
        }
        $scope = array();
        $devices = null;
        foreach ($compounds as $index => $compound) {
            if ($index < $gates) continue;
            if (!isset($compounds[$index + 1]) || in_array($compounds[$index + 1], array('>', '+', '~'), true)) break;
            $variantScope = self::responsiveVariantScope($compound);
            if (null === $variantScope) break;
            if (str_starts_with($variantScope, ':is([') && preg_match_all('/="([a-z][a-z0-9_-]*)"/', $variantScope, $named)) $devices = null === $devices ? $named[1] : array_values(array_intersect($devices, $named[1]));
            $scope[] = $variantScope;
        }
        $first = $gates + count($scope);
        $run = $first;
        $stateGate = null;
        foreach ($compounds as $index => $compound) {
            if ($index < $first) continue;
            if (!isset($compounds[$index + 1]) || in_array($compounds[$index + 1], array('>', '+', '~'), true)) break;
            // The compound's positive hooks, including those the engine moved
            // into `:where()`/`:is()` when it rewrote an id for editor parity,
            // and each document's copy of an ancestor in a device-document
            // capture (`:is(#frame,#frame--data-blocks-engine-capture-mobile)`).
            $hooks = str_replace(array(':where(', ':is(', ')'), '', CssSelectorCompoundInspector::positiveSelector($compound));
            foreach (explode(',', $hooks) as $alternative) if (!preg_match('/^(?:[#.][_a-zA-Z][\w-]*)+$/', $alternative)) break 2;
            preg_match_all('/([#.])([\w-]+)/', $hooks, $tokens, PREG_SET_ORDER);
            $named = false;
            $compoundGate = $stateGate;
            foreach ($tokens as $token) {
                $hook = self::selectorHook($token[1], $token[2]);
                if (null === $hook) continue;
                if (!self::inContext($context, $hook)) break 2;
                $named = true;
                if ('class' === $hook[0] && isset($stateRoutes[$hook[1]])) $compoundGate = null === $compoundGate ? $stateRoutes[$hook[1]] : array_intersect_key($compoundGate, $stateRoutes[$hook[1]]);
            }
            if (!$named) break;
            $run = $index + 1;
            $stateGate = $compoundGate;
        }
        if ($first === $run || array() === $stateGate) return $inheritedSubject ? '' : $selector;
        // A device-scoped run without route state still reached the chrome
        // through ancestors that no longer enclose the part. Re-anchoring every
        // such rule repeats the arm on rules for elements no part carries, so
        // only a subject a detached part carries gets one, naming that part.
        // A declaration the ancestor itself carries is inherited by every
        // part root it enclosed, so it names the roots in the device documents
        // the scope names.
        if (null === $stateGate && null !== $devices) {
            if (null === $subjectRoots) return $inheritedSubject ? '' : $selector;
            $roots = array_values(array_intersect($roots, $subjectRoots($inheritedSubject ? null : implode(' ', array_slice($compounds, $run)), $devices)));
            if (array() === $roots) return $inheritedSubject ? '' : $selector;
        }
        $gate = $gates > 0 ? implode(' ', array_slice($compounds, 0, $gates)) . ' ' : '';
        // The editor canvas renders the part without the root's id; the root
        // keeps it as its editor anchor class, so a wrapper names both.
        $wrappers = array_values(array_unique(array_map(static fn (string $hook): string => self::partWrapper(array($hook)), array_merge(...array_map(self::wrapperRoots(...), $roots)))));
        if (array() !== $scope) {
            // The variant group is the part's own child wrapper (`.data-blocks-engine-capture-mobile-document > #footer`),
            // or an ancestor of the wrapper that holds the chrome.
            $scopeClass = implode('', $scope);
            $wrappers = array_merge(
                array_map(static fn (string $wrapper): string => $scopeClass . $wrapper, $wrappers),
                array_map(static fn (string $wrapper): string => $scopeClass . ' ' . $wrapper, $wrappers)
            );
        }
        $wrapperArm = ':where(' . implode(',', $wrappers) . ')';
        if (null !== $stateGate) {
            ksort($stateGate);
            $wrapperArm = ':where(:root:is(.' . implode(',.', array_keys($stateGate)) . ')) ' . $wrapperArm;
        }
        if ($inheritedSubject) {
            if ($run !== count($compounds) - 1) return '';
            $inheritedParts = array(
                'gate' => $gate,
                'ancestor' => implode(' ', array_slice($compounds, $gates, $run - $gates)),
                'state' => null === $stateGate ? '' : ':where(:root:is(.' . implode(',.', array_keys($stateGate)) . '))',
                'scope' => implode('', $scope),
                'hooks' => array_values(array_unique(array_merge(...array_map(self::wrapperRoots(...), $roots)))),
            );
            return $gate . ':is(' . $inheritedParts['ancestor'] . ',' . $wrapperArm . ')';
        }
        return $gate . ':is(' . implode(' ', array_slice($compounds, $gates, $run - $gates)) . ',' . $wrapperArm . ') ' . implode(' ', array_slice($compounds, $run));
    }

    /**
     * Whether a hook names an ancestor the chrome was hoisted out of. A
     * device-document capture suffixes the mobile document's copy of each id
     * (`#frame--data-blocks-engine-capture-mobile`); that copy enclosed the
     * part's mobile variant just as the bare id enclosed its desktop one.
     *
     * @param array{class:array<string,true>,id:array<string,true>} $context
     * @param array{0:'class'|'id',1:string} $hook
     */
    private static function inContext(array $context, array $hook): bool
    {
        if (isset($context[$hook[0]][$hook[1]])) return true;
        if ('id' !== $hook[0]) return false;
        $base = preg_replace('/' . preg_quote(CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX, '/') . '[a-z][a-z0-9_-]*$/', '', $hook[1]) ?? $hook[1];
        return $base !== $hook[1] && isset($context['id'][$base]);
    }

    /**
     * A wrapper root's hooks: its id, which it carries on the front end, and
     * the editor anchor class it carries in the editor canvas instead.
     *
     * @return list<string>
     */
    private static function wrapperRoots(string $root): array
    {
        if ('.' === $root[0]) return array($root);
        $hook = '#' === $root[0] ? $root : '#' . CssIdent::escape($root);
        $id = substr($hook, 1);
        return preg_match('/^[_a-zA-Z][\w-]*$/', $id) ? array($hook, '.' . EngineMarker::editorAnchorClass($id)) : array($hook);
    }

    /**
     * The element holding a part whose root has one of these hooks. An id is
     * the root's own; a class can sit on page content too (`.bar` and `footer`
     * share one lowered rule), so only a template part's wrapper answers it:
     * the part, or the group in it that holds one device document's copy.
     *
     * @param list<string> $hooks
     */
    private static function partWrapper(array $hooks): string
    {
        $anchor = '.' . EngineMarker::editorAnchorClass('');
        $shared = array_filter($hooks, static fn (string $hook): bool => '.' === $hook[0] && !str_starts_with($hook, $anchor));
        return (array() === $shared ? '' : ':is(.wp-block-template-part,.wp-block-template-part *)') . ':has(> ' . (1 === count($hooks) ? $hooks[0] : ':is(' . implode(',', $hooks) . ')') . ')';
    }

    /** The variant scope a compound names, as a compound the wrapper arm can require. */
    private static function responsiveVariantScope(string $compound): ?string
    {
        $hooks = str_replace(array(':where(', ':is(', ')'), '', CssSelectorCompoundInspector::positiveSelector($compound));
        $device = '\[(?:' . preg_quote(EngineMarker::DEVICE_SCOPE_ATTRIBUTE, '/') . '|' . preg_quote(CaptureEvidence::DEVICE_DOCUMENT, '/') . ')="[a-z]+"\]';
        if (preg_match('/^' . $device . '(?:,' . $device . ')*$/', $hooks)) return ':is(' . $hooks . ')';
        if (!preg_match('/^(?:\.[_a-zA-Z][\w-]*)+$/', $hooks)) return null;
        $classes = explode('.', ltrim($hooks, '.'));
        foreach ($classes as $class) if (!ShellCandidateDiscovery::isResponsiveVariantClass($class)) return null;
        return implode('', array_map(static fn (string $class): string => '.' . CssIdent::escape($class), $classes));
    }

    /**
     * Chrome hooks that the routes rendering their chrome declare
     * differently: the same selector, in the same media and at-rule context,
     * carries other declarations on another route. A route lacking the rule
     * altogether does not conflict; the lifted rule still styles it.
     *
     * Generated markers count too. A source-equal menu keeps one stable
     * instance marker on every route, while each route projects the values
     * its own context selects onto it (`.home header nav a` against
     * `header nav a`). One global rule cannot hold both values.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array{class:array<string,true>,id:array<string,true>} $authored
     * @param array{class:array<string,array<string,true>>,id:array<string,array<string,true>>,marker?:array<string,array<string,true>>} $hookRoutes
     * @param array<string,true> $markers Generated classes the shared parts carry.
     * @return array{class:array<string,true>,id:array<string,true>,marker:array<string,true>}
     */
    private static function routeVaryingChromeHooks(array $assets, array $authored, array $hookRoutes, array $markers = array()): array
    {
        $varying = array('class' => array(), 'id' => array(), 'marker' => array());
        $markers = array_intersect_key($markers, $hookRoutes['marker'] ?? array());
        if (array() === $authored['class'] && array() === $authored['id'] && array() === $markers) return $varying;
        $allRoutes = array();
        foreach ($hookRoutes as $names) foreach ($names as $routes) $allRoutes += $routes;
        if (count($allRoutes) < 2) return $varying;
        $declared = array();
        $hooks = array();
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || '' === trim($asset['content']) || !StylesheetActivation::active($asset)) continue;
            $routes = array_column($asset['stylesheet_instances'] ?? array(), 'source_path');
            if (array() === $routes) $routes = array_column($asset['scopes'] ?? array(), 'source_path');
            $routes = array() === $routes ? array_keys($allRoutes) : array_values(array_unique(array_map('strval', $routes)));
            $media = (string) ($asset['media'] ?? '');
            (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body, array $ancestors) use ($authored, $markers, $routes, $media, &$declared, &$hooks): void {
                if (!preg_match_all('/([.#])(-?[_a-zA-Z][\w-]*)/', CssSelectorCompoundInspector::positiveSelector($prelude), $matches, PREG_SET_ORDER)) return;
                $named = array();
                foreach ($matches as $match) {
                    if ('.' === $match[1] && isset($markers[$match[2]])) {
                        $named['marker:' . $match[2]] = array('marker', $match[2]);
                        continue;
                    }
                    $hook = self::selectorHook($match[1], $match[2]);
                    if (null !== $hook && isset($authored[$hook[0]][$hook[1]])) $named[$hook[0] . ':' . $hook[1]] = $hook;
                }
                if (array() === $named) return;
                $key = $media . "\0" . implode("\0", $ancestors) . "\0" . (preg_replace('/\s+/', ' ', trim($prelude)) ?? $prelude);
                $hooks[$key] = $named;
                $canonical = RenderEquivalentMarkup::canonicalStyle($body);
                foreach ($routes as $route) $declared[$key][$route][$canonical] = true;
            });
        }
        foreach ($declared as $key => $byRoute) {
            foreach ($hooks[$key] as [$kind, $name]) {
                if (isset($varying[$kind][$name])) continue;
                $signatures = array();
                foreach (array_intersect_key($byRoute, $hookRoutes[$kind][$name] ?? array()) as $bodies) {
                    ksort($bodies);
                    $signatures[implode("\0", array_keys($bodies))] = true;
                }
                if (count($signatures) > 1) $varying[$kind][$name] = true;
            }
        }
        return $varying;
    }

    /**
     * Whether a selector is written for shared chrome: it names at least one of
     * the chrome's own authored classes or ids, and every class or id it names
     * belongs to that chrome or to the ancestors it was hoisted out of. A
     * selector that also names route-owned hooks stays with the route.
     *
     * @param array{class:array<string,true>,id:array<string,true>} $authored
     * @param array{class:array<string,true>,id:array<string,true>} $context
     */
    private static function selectorTargetsAuthoredChrome(string $selector, array $authored, array $context): bool
    {
        $positive = CssSelectorCompoundInspector::positiveSelector($selector);
        if (str_contains($positive, '\\')) return false;
        if (!preg_match_all('/([.#])(-?[_a-zA-Z][\w-]*)/', $positive, $matches, PREG_SET_ORDER)) return false;
        $owned = false;
        foreach ($matches as $match) {
            $hook = self::selectorHook($match[1], $match[2]);
            if (null === $hook) continue;
            if (isset($authored[$hook[0]][$hook[1]])) {
                $owned = true;
                continue;
            }
            if (!self::inContext($context, $hook)) return false;
        }
        return $owned;
    }

    /**
     * The hook a selector token names, keyed like selectorHooks(): an
     * editor-anchor class is its source id, and utility classes are neutral.
     *
     * @return array{0:'class'|'id',1:string}|null
     */
    private static function selectorHook(string $sigil, string $name): ?array
    {
        if ('#' === $sigil) return array('id', $name);
        // A responsive variant root scopes rules to one variant; it is neither
        // chrome nor an ancestor the chrome was hoisted out of.
        if (ShellCandidateDiscovery::isResponsiveVariantClass($name)) return null;
        $anchorId = EngineMarker::editorAnchorId($name);
        if (null !== $anchorId) return array('id', $anchorId);
        return 1 === preg_match('/^(?:wp-|blocks-engine-|has-|is-|be-)/', $name) ? null : array('class', $name);
    }

    /**
     * The side of a selector that one stylesheet keeps when its `:is()` or
     * `:where()` lists group generated classes the shared parts carry with
     * generated classes only route content carries
     * (`:where(.blocks-engine-control-a-0,.blocks-engine-control-b-0) > a`).
     * Shared chrome is enqueued after the route stylesheet, so a lifted
     * route alternative would override the route's later rules for that
     * content. The chrome side keeps chrome and neutral alternatives; the
     * route side keeps route and neutral alternatives, or is null when the
     * selector groups no route alternative. A side whose list is left empty
     * matches nothing and is null.
     * @param array{patterns:list<string>,richtext:list<string>} $matcher
     */
    private static function generatedAlternatives(string $selector, array $matcher, bool $chrome): ?string
    {
        $result = ''; $offset = 0; $length = strlen($selector); $routeAlternatives = false;
        while (preg_match('/:(?:is|where)\(/i', $selector, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $open = $match[0][1] + strlen($match[0][0]);
            $depth = 1; $quote = null;
            for ($cursor = $open; $cursor < $length && $depth > 0; ++$cursor) {
                $char = $selector[$cursor];
                if (null !== $quote) { if ('\\' === $char) ++$cursor; elseif ($char === $quote) $quote = null; continue; }
                if ('"' === $char || "'" === $char) $quote = $char;
                elseif ('\\' === $char) ++$cursor;
                elseif ('(' === $char) ++$depth;
                elseif (')' === $char) --$depth;
            }
            if (0 !== $depth) return $chrome ? $selector : null;
            $alternatives = CssStylesheetTransformer::splitSelectorList(substr($selector, $open, $cursor - 1 - $open));
            if (null === $alternatives) return $chrome ? $selector : null;
            $kept = array();
            foreach ($alternatives as $alternative) {
                $generated = 1 === preg_match(self::GENERATED_CLASS_PATTERN, CssSelectorCompoundInspector::positiveSelector($alternative));
                $carried = $generated && self::selectorTargetsGeneratedClass($alternative, $matcher);
                if ($generated && !$carried) $routeAlternatives = true;
                if (!$generated || $carried === $chrome) $kept[] = trim($alternative);
            }
            if (array() === $kept) return null;
            $result .= substr($selector, $offset, $open - $offset) . implode(',', $kept) . ')';
            $offset = $cursor;
        }
        if (!$chrome && !$routeAlternatives) return null;
        return $result . substr($selector, $offset);
    }

    private static function selectorTargetsGeneratedClass(string $selector, array $matcher): bool
    {
        $positive = CssSelectorCompoundInspector::positiveSelector($selector);
        foreach ($matcher['patterns'] as $pattern) {
            if (1 === preg_match($pattern, $positive)) return true;
        }
        foreach ($matcher['richtext'] as $class) {
            if (str_contains($positive, $class)) return true;
        }
        return false;
    }

    /** Projected native menu state survives even when no captured item is current. */
    private static function selectorTargetsRuntimeNavigationState(string $selector): bool
    {
        $positive = CssSelectorCompoundInspector::positiveSelector($selector);
        return 1 === preg_match('/\\.wp-block-navigation(?![\\w-])/', $positive)
            && 1 === preg_match('/\\[\\s*aria-current\\b|\\.current-menu-item(?![\\w-])/', $positive);
    }

    /**
     * Compile the generated-class test once per projection. Every selector of
     * the site stylesheet is checked against every shared-part class, so one
     * regex per class per selector grows with rules x classes; a few
     * alternation patterns keep it linear in the selector count.
     *
     * @param array<string,true> $classes
     * @return array{patterns:list<string>,richtext:list<string>}
     */
    private static function generatedClassMatcher(array $classes): array
    {
        $alternatives = array();
        $richtext = array();
        foreach (array_keys($classes) as $class) {
            $class = (string) $class;
            $alternatives[] = CssIdent::classSelectorRegex($class);
            if (1 === preg_match('/^blocks-engine-richtext-[a-f0-9]+-\d+$/', $class)) $richtext[] = $class;
        }
        $patterns = array();
        foreach (array_chunk($alternatives, 200) as $chunk) {
            $patterns[] = '/(?:' . implode('|', $chunk) . ')(?![\\w-])/';
        }

        return array('patterns' => $patterns, 'richtext' => $richtext);
    }

    /**
     * A header part renders before post-content, yet page content that preceded
     * it in the source (a fixed page background) now follows it and paints over
     * it wherever both are positioned without z-index. Restore the source paint
     * order at zero specificity, so a z-index the author declared still wins and
     * a static root is unaffected. Author rules that reached the part through
     * its detached ancestors are re-anchored by projectSharedChromeStylesheets.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $parts
     * @return array<int,array<string,mixed>>
     */
    public static function projectDetachedPaintOrder(array $assets, array $parts, array $pages = array(), ?StepTimer $timer = null, array &$diagnostics = array()): array
    {
        $rules = '';
        foreach ($parts as $part) {
            if ('shared_shell' !== ($part['placement']['kind'] ?? null) || 'header' !== ($part['area'] ?? null) || empty($part['ancestor_context']['preceded'])) continue;
            foreach (self::partRootAnchors((string) ($part['canonical_block_markup'] ?? '')) as $anchor) $rules .= ':where(#' . CssIdent::escape($anchor) . '){z-index:1}';
        }
        $rules .= self::detachedChromeBackdropRules($parts, $assets, $pages);
        $viewportRules = self::detachedViewportShellRules($parts, $assets, $pages);
        if (null === $viewportRules) {
            $diagnostics[] = array(
                'severity' => 'warning',
                'code' => 'detached_viewport_shell_limit',
                'message' => 'Skipped detached viewport shell rules after reaching a work limit.',
            );
        }
        $rules .= $viewportRules ?? '';
        $rules .= self::detachedMinimumWidthRules($parts, $assets, $pages);
        $rules .= self::detachedClipRules($parts, $assets, $pages);
        $rules .= self::detachedScrollFrameRules($parts, $assets, $pages);
        $rules .= self::detachedStaticStartRules($parts, $assets, $pages);
        // Every part reads the same positioning rules; collect them once.
        $positionRules = null;
        $done = 0;
        $total = count($parts);
        foreach ($parts as $part) {
            $timer?->progress('compose.site_plan.stylesheets.detached_parts', $done++, $total);
            if ('shared_shell' !== ($part['placement']['kind'] ?? null) || !in_array($part['area'] ?? null, array('header', 'footer'), true)) continue;
            if (!self::leftPositionedAncestor($part, $assets, $pages, $positionRules)) continue;
            $selectors = array();
            foreach (self::partAllRootBlocks((string) ($part['canonical_block_markup'] ?? '')) as $root) {
                $anchor = $root['attrs']['anchor'] ?? '';
                if (is_string($anchor) && '' !== $anchor) $selectors[] = '#' . CssIdent::escape($anchor);
                else {
                    $classes = preg_split('/\s+/', trim((string) ($root['attrs']['className'] ?? ''))) ?: array();
                    if (array() !== $classes && '' !== $classes[0]) $selectors[] = '.' . implode('.', array_map(array(CssIdent::class, 'escape'), $classes));
                }
            }
            // Unlike backdrop containment transfer, restoring the root's paint
            // layer needs no ancestor id and does not change the backdrop box.
            // Zero specificity preserves authored sticky/absolute positioning.
            if (array() !== $selectors) $rules .= ':where(' . implode(',', array_unique($selectors)) . '){position:relative}';
        }
        if ($total > 0) $timer?->progress('compose.site_plan.stylesheets.detached_parts', $total, $total);
        $template = null;
        foreach ($assets as $asset) {
            if ('css' === ($asset['kind'] ?? null) && is_string($asset['content'] ?? null) && '' !== trim($asset['content'])) {
                $template = $asset;
                break;
            }
        }
        if (null === $template || '' === $rules) return $assets;
        $context = $template;
        $context['path'] = 'assets/css/shared-chrome-context-' . substr(hash('sha256', $rules), 0, 16) . '.css';
        $context['target_path'] = $context['path'];
        $context['reference_origin'] = (string) ($template['source_path'] ?? $template['path'] ?? '');
        $context['source_path'] = (string) ($template['source_path'] ?? $template['path'] ?? '') . '.shared-chrome-context';
        $context = CompiledAssets::withRewrittenTextContent($context, $rules);
        $context['scopes'] = array(array('kind' => 'global'));
        // The paint-order context is route-independent and paints after every
        // authored stylesheet; it is not an occurrence of its template's link.
        $context['stylesheet_placement'] = 'after-author';
        unset($context['stylesheet_instances'], $context['stylesheet_parent'], $context['stylesheet_inline_order']);
        $context['token'] = 'asset-' . substr(hash('sha256', $context['target_path']), 0, 16);
        $context['reconciliation_identity'] = WordPressSitePlan::identity('asset', $context['source_path'], $context['target_path']);
        $assets[] = $context;
        return $assets;
    }

    /**
     * Page content that preceded the chrome inside its layout ancestors (a
     * page background layer) was sized, in the source, to an ancestor box that
     * also held the chrome. That ancestor stays in post-content while the
     * chrome renders from the template, so the backdrop now starts below the
     * header and the band behind the chrome shows the bare canvas.
     *
     * In WordPress the box that spans the chrome and the content is the
     * template root. It takes over the containing-block role of the ancestors
     * that held the backdrop (only on the front end, where the chrome is
     * outside them), and each chrome root stays positioned so it still paints
     * above that backdrop, as it did inside the source ancestors. Only the
     * ancestors every detached part left behind are moved: their source box
     * spanned all of the chrome, as the template root does. When a part root
     * has no anchor it cannot be kept above the backdrop, so nothing moves.
     * Only a positioned ancestor is a containing block to hand over, and one
     * whose own box differs from the template root's (a width cap, an inset,
     * clipping overflow or a stacking z-index, under any media condition)
     * keeps its role: the template root would stand in for a different box.
     *
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     */
    private static function detachedChromeBackdropRules(array $parts, array $assets = array(), array $pages = array()): string
    {
        $detached = array_values(array_filter($parts, static fn(array $part): bool => 'shared_shell' === ($part['placement']['kind'] ?? null) && is_array($part['ancestor_context'] ?? null) && in_array($part['area'] ?? null, array('header', 'footer'), true)));
        if (array() === $detached) return '';
        // The backdrop is what precedes the first chrome. Before a footer, the
        // route's own content also precedes it, so a detached header decides.
        $first = array_values(array_filter($detached, static fn(array $part): bool => 'header' === $part['area'])) ?: $detached;
        $backdrop = array();
        foreach ($first as $part) foreach ((array) ($part['ancestor_context']['backdrop_ids'] ?? array()) as $id) if (is_string($id) && '' !== $id) $backdrop[$id] = true;
        if (array() === $backdrop) return '';
        $roots = array();
        foreach ($detached as $part) {
            $markup = (string) ($part['canonical_block_markup'] ?? '');
            $anchors = self::partRootAnchors($markup);
            if (array() === $anchors) return '';
            array_push($roots, ...$anchors);
            // An ancestor the part never sat under did not span it in the source.
            $enclosing = self::selectorHooks((array) ($part['ancestor_context']['classes'] ?? array()), (array) ($part['ancestor_context']['ids'] ?? array()))['id'];
            foreach ((array) ($part['ancestor_context']['backdrop_ids'] ?? array()) as $id) if (is_string($id)) $enclosing[$id] = true;
            foreach (array_keys($backdrop) as $id) if (!isset($enclosing[(string) $id])) unset($backdrop[$id]);
        }
        foreach (array_keys($backdrop) as $id) if (!self::sharesTemplateRootBox((string) $id, $assets, $pages)) unset($backdrop[$id]);
        if (array() === $backdrop) return '';
        $escape = static fn(string $id): string => '#' . CssIdent::escape($id);
        return ':where(.wp-site-blocks){position:relative}'
            . implode(',', array_map(static fn(int|string $id): string => '.wp-site-blocks ' . $escape((string) $id), array_keys($backdrop))) . '{position:static}'
            . ':where(' . implode(',', array_map($escape, array_values(array_unique($roots)))) . '){position:relative}';
    }

    /**
     * Resolve the retained ancestor hooks against route markup, where their
     * inline styles and selector context still exist. Only actual matching
     * positioning rules count; a positioned sibling is not evidence.
     *
     * The positioning rules depend only on the assets, so the caller keeps
     * them in $rules across parts: they are collected on first use, once.
     *
     * @param array<string,mixed> $part
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     * @param array<string,array<string,mixed>>|null $rules
     */
    private static function leftPositionedAncestor(array $part, array $assets, array $pages, ?array &$rules): bool
    {
        $context = $part['ancestor_context'] ?? array();
        $classes = (array) ($context['classes'] ?? array());
        $ids = (array) ($context['ids'] ?? array());
        if (array() === $classes && array() === $ids) return false;
        foreach ($pages as $page) {
            $sourcePaths = $part['placement']['source_paths'] ?? array();
            if (array() !== $sourcePaths && !in_array($page['source_path'] ?? '', $sourcePaths, true)) continue;
            $document = HtmlSerialization::parseDocument('<html><body>' . (string) ($page['canonical_block_markup'] ?? '') . '</body></html>');
            foreach ((new \DOMXPath($document))->query('//*[@class or @id]') ?: array() as $element) {
                if (!$element instanceof \DOMElement) continue;
                $elementClasses = preg_split('/\s+/', trim($element->getAttribute('class'))) ?: array();
                if (!in_array($element->getAttribute('id'), $ids, true) && array() === array_intersect($elementClasses, $classes)) continue;
                if (self::declaresPosition($element->getAttribute('style'))) return true;
                $rules ??= self::positionRules($assets);
                foreach ($rules as $rule) if (CssSelectorMatcher::matches($element, $rule, true)['matches']) return true;
            }
        }
        return false;
    }

    /**
     * Parsed selectors of every style rule that declares a position. Route
     * stylesheet projections repeat the same selector many times; one parse
     * per distinct selector gives the same verdict.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<string,array<string,mixed>>
     */
    private static function positionRules(array $assets): array
    {
        $rules = array();
        $transformer = new CssStylesheetTransformer();
        foreach (self::candidateStylesheets($assets, '/position/i') as $css) {
            $transformer->visitStyleRules($css, static function (string $prelude, string $body) use (&$rules): void {
                if (!self::declaresPosition($body)) return;
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                    $selector = trim($selector);
                    $rules[$selector] ??= CssSelectorMatcher::parse($selector);
                }
            });
        }
        return $rules;
    }

    /**
     * Route elements that enclosed a detached shared part in the source, each
     * with the id or class hook that selects it.
     *
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $pages
     * @return list<array{0:\DOMElement,1:string}>
     */
    private static function detachedAncestorElements(array $parts, array $pages, bool $rejectBranchingHooks = true): array
    {
        $classes = $ids = array();
        foreach ($parts as $part) {
            if ('shared_shell' !== ($part['placement']['kind'] ?? null)) continue;
            array_push($classes, ...(array) ($part['ancestor_context']['classes'] ?? array()));
            array_push($ids, ...(array) ($part['ancestor_context']['ids'] ?? array()));
        }
        if (array() === $classes && array() === $ids) return array();
        $classSet = array_fill_keys($classes, true);
        $idSet = array_fill_keys($ids, true);
        $candidates = $branching = array();
        foreach ($pages as $page) {
            $document = HtmlSerialization::parseDocument('<html><body>' . ($page['canonical_block_markup'] ?? '') . '</body></html>');
            // Rules conditioned on the document root (`body:not(.responsive) …`)
            // match only under the route's own html and body attributes.
            foreach (array('html' => 'root_attributes', 'body' => 'body_attributes') as $tag => $key) {
                $root = $document->getElementsByTagName($tag)->item(0);
                foreach ((array) ($page['document_metadata'][$key] ?? array()) as $name => $value) $root?->setAttribute((string) $name, (string) $value);
            }
            $routeCandidates = array();
            foreach ((new \DOMXPath($document))->query('//*[@class or @id]') ?: array() as $element) {
                if (!$element instanceof \DOMElement) continue;
                $hooks = array_intersect_key(array_fill_keys(preg_split('/\s+/', trim($element->getAttribute('class'))) ?: array(), true), $classSet);
                $id = $element->getAttribute('id');
                if (array() === $hooks && ('' === $id || !isset($idSet[$id]))) continue;
                $routeCandidates[] = $element;
            }
            // The generated rules apply to every route, so a class that fails
            // to identify the ancestors on one route is no hook on any route.
            if ($rejectBranchingHooks) array_push($branching, ...self::branchingClasses($routeCandidates, array_diff($classes, $branching)));
            foreach ($routeCandidates as $element) $candidates[] = $element;
        }
        $elements = array();
        foreach ($candidates as $element) {
            $hooks = array_diff(array_intersect(preg_split('/\s+/', trim($element->getAttribute('class'))) ?: array(), $classes), $branching);
            $id = $element->getAttribute('id');
            if ('' !== $id && isset($idSet[$id])) $hook = '#' . CssIdent::escape($id);
            elseif (array() !== $hooks) $hook = '.' . CssIdent::escape((string) reset($hooks));
            else continue;
            $elements[] = array($element, $hook);
        }
        return $elements;
    }

    /**
     * Ancestor classes that cannot identify the detached part's ancestors.
     * The ancestors of one element form a chain, so a class whose carriers
     * branch inside another carrier (a class every element of a builder's
     * output carries) also sits on content that never enclosed the part.
     * Separate chains, such as one per device document, still qualify.
     *
     * @param list<\DOMElement> $elements
     * @param array<int,string> $classes
     * @return list<string>
     */
    private static function branchingClasses(array $elements, array $classes): array
    {
        $branching = array();
        foreach (array_unique($classes) as $class) {
            $carriers = new \SplObjectStorage();
            foreach ($elements as $element) if (in_array($class, preg_split('/\s+/', trim($element->getAttribute('class'))) ?: array(), true)) $carriers[$element] = true;
            // A second carrier whose nearest carrier ancestor is the same
            // element is a branch.
            $children = new \SplObjectStorage();
            foreach ($carriers as $carrier) {
                for ($parent = $carrier->parentNode; $parent instanceof \DOMElement && !isset($carriers[$parent]); $parent = $parent->parentNode);
                if (!$parent instanceof \DOMElement) continue;
                if (isset($children[$parent])) {
                    $branching[] = $class;
                    break;
                }
                $children[$parent] = true;
            }
        }
        return $branching;
    }

    /**
     * A detached part is no longer included in its ancestor's minimum width
     * (a fixed-width page frame that header, content and footer shared).
     * Transport that minimum to the template, which again contains all three,
     * so the part keeps the box its centering and offsets were authored for.
     * Media conditions survive because the rules are transformed in place.
     *
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     */
    private static function detachedMinimumWidthRules(array $parts, array $assets, array $pages): string
    {
        $elements = self::detachedAncestorElements($parts, $pages);
        if (array() === $elements) return '';
        $result = array();
        // Route stylesheet projections repeat the same selectors: each distinct
        // selector is matched once, and only against the ancestors carrying its
        // subject. Its hooks keep the order its matching elements are listed in.
        $index = null;
        $hooksBySelector = array();
        foreach (self::candidateStylesheets($assets, '/min-width/i') as $css) {
            (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $selector, string $body, array $context) use ($elements, &$index, &$hooksBySelector, &$result): void {
                $minimum = CssRuleAnalyzer::declarations($body, array('min-width'))[0]['value'] ?? null;
                if (!is_string($minimum) || 1 === preg_match('/^\s*(?:0[a-z%]*|auto|none|initial|unset|inherit|revert(?:-layer)?)\s*(?:!important\s*)?$/i', $minimum)) return;
                $rules = array();
                foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array($selector) as $candidate) {
                    $candidate = trim($candidate);
                    if (!isset($hooksBySelector[$candidate])) {
                        $index ??= self::ancestorSubjectIndex($elements);
                        $hooks = array();
                        foreach (self::matchingAncestorPositions($elements, $index, CssSelectorMatcher::parse($candidate)) as $position) $hooks[$elements[$position][1]] = true;
                        $hooksBySelector[$candidate] = array_keys($hooks);
                    }
                    foreach ($hooksBySelector[$candidate] as $hook) {
                        $rules[$hook] = '.wp-site-blocks:has(>.wp-block-post-content ' . $hook . '){min-width:' . trim((string) preg_replace('/\s*!important\s*$/i', '', $minimum)) . '}';
                    }
                }
                $result[self::ruleInContext(implode('', $rules), $context)] = true;
            });
        }
        return implode('', array_keys($result));
    }

    /**
     * An ancestor that clipped its overflow also enclosed the detached chrome,
     * so its top (or bottom) edge sat at the chrome's outer edge. Content
     * pulled under a transparent header by a negative margin painted inside
     * that box. Once the chrome renders from the template, the ancestor starts
     * below the header and cuts that content off, leaving the bare canvas
     * behind the header. Hand the vertical clip to the template root, which
     * again spans the chrome and the content, and keep the horizontal clip on
     * the ancestor as `clip`: `hidden` would turn the visible axis into a
     * scroll container that still clips it.
     *
     * The ancestor's horizontal clip also contained the chrome: a header child
     * wider than the viewport widens the document once nothing clips it. Hand
     * that clip to the template root too, as `clip`, so the root does not
     * become a scroll container and a sticky header keeps the viewport. The
     * root is at least as wide as the ancestor.
     *
     * The template root is keyed on its part children, not on post-content: a
     * template that inlines its content (a single-product template) holds the
     * ancestor in a group. A part nested inside the content is still enclosed
     * by the ancestor and needs no hand-off. Media and supports conditions
     * survive because the rules are transformed in place.
     *
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     */
    private static function detachedClipRules(array $parts, array $assets, array $pages): string
    {
        $parts = array_filter($parts, static fn(array $part): bool => in_array($part['area'] ?? null, array('header', 'footer'), true));
        $elements = self::detachedAncestorElements($parts, $pages);
        if (array() === $elements) return '';
        $result = array();
        $index = null;
        $hooksBySelector = array();
        foreach (self::candidateStylesheets($assets, '/overflow/i') as $css) {
            (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $selector, string $body, array $context) use ($elements, &$index, &$hooksBySelector, &$result): void {
                $axes = array('x' => null, 'y' => null);
                foreach (CssRuleAnalyzer::declarations($body, array('overflow', 'overflow-x', 'overflow-y')) as $declaration) {
                    $values = preg_split('/\s+/', strtolower(trim((string) preg_replace('/\s*!important\s*$/i', '', $declaration['value'])))) ?: array();
                    if ('overflow-y' !== $declaration['name']) $axes['x'] = (string) reset($values);
                    if ('overflow-x' !== $declaration['name']) $axes['y'] = (string) end($values);
                }
                $clips = static fn(?string $value): bool => in_array($value, array('hidden', 'clip'), true);
                $clipsX = $clips($axes['x']);
                // A scrolling axis keeps the box a scroll container that clips
                // every edge; the vertical clip cannot be released.
                $clipsY = $clips($axes['y']) && in_array($axes['x'], array(null, 'visible', 'hidden', 'clip'), true);
                if (!$clipsX && !$clipsY) return;
                $root = '.wp-site-blocks:has(>.wp-block-template-part)';
                $content = $root . '>:not(.wp-block-template-part)';
                $rules = array();
                foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array($selector) as $candidate) {
                    $candidate = trim($candidate);
                    if (!isset($hooksBySelector[$candidate])) {
                        $index ??= self::ancestorSubjectIndex($elements);
                        $hooks = array();
                        foreach (self::matchingAncestorPositions($elements, $index, CssSelectorMatcher::parse($candidate)) as $position) $hooks[$elements[$position][1]] = true;
                        $hooksBySelector[$candidate] = array_keys($hooks);
                    }
                    if (array() === $hooksBySelector[$candidate]) continue;
                    foreach ($hooksBySelector[$candidate] as $hook) $rules['root ' . $hook] = $root . ':has(>:not(.wp-block-template-part) ' . $hook . '){' . implode(';', array_keys(array_filter(array('overflow-x:clip' => $clipsX, 'overflow-y:clip' => $clipsY)))) . '}';
                    // The source selector itself names the ancestor, so the
                    // release outranks it whatever weight it was compiled with.
                    if ($clipsY) $rules[$candidate] = $content . ' :is(' . $candidate . '){' . ($clipsX ? 'overflow-x:clip;' : '') . 'overflow-y:visible}';
                }
                $result[self::ruleInContext(implode('', $rules), $context)] = true;
            });
        }
        return implode('', array_keys($result));
    }

    /**
     * A detached part is no longer included in its ancestor's viewport minimum.
     * Transport that sizing relationship to the template, not a second viewport
     * inside post-content. Intermediate document carriers stretch the remaining
     * space with zero-specificity defaults so authored display rules win.
     * Unlike a fixed height or viewport subtraction, this also permits long
     * main content.
     *
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     */
    private static function detachedViewportShellRules(array $parts, array $assets, array $pages): ?string
    {
        $elements = self::detachedAncestorElements($parts, $pages);
        if (array() === $elements) return '';
        // Resolve layout from all matching declarations, including declarations
        // in other assets. Conditional rules only contribute in the same context.
        $layoutRules = array();
        $transformer = new CssStylesheetTransformer();
        foreach (self::candidateStylesheets($assets, '/display|flex-direction/i') as $css) {
            $transformer->visitStyleRules($css, static function (string $selector, string $body, array $context) use (&$layoutRules): void {
                $declarations = CssRuleAnalyzer::declarations($body, array('display', 'flex-direction'));
                if (array() === $declarations) return;
                foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array($selector) as $candidate) {
                    $candidate = trim($candidate);
                    $parsed = CssSelectorMatcher::parse($candidate);
                    if (!$parsed['supported']) continue;
                    $key = serialize(array($candidate, $declarations, $context));
                    // Keep the last occurrence so ties still follow author order.
                    unset($layoutRules[$key]);
                    $layoutRules[$key] = array('parsed_selector' => $parsed, 'specificity' => array_values(CssSelectorMatcher::specificityCounts($parsed)), 'declarations' => $declarations, 'context' => $context);
                }
            });
        }
        $result = array();
        $index = self::ancestorSubjectIndex($elements);
        $layoutIndex = CssSubjectIndex::buildForSelectorLists(array_values($layoutRules), static fn (array $rule): array => array(array_replace($rule['parsed_selector'], array('pseudo_state_suffix_span' => null))));
        $layoutByElement = $matchesBySelector = $seen = array();
        $remaining = 20000;
        foreach (self::candidateStylesheets($assets, '/min-height/i') as $css) {
            (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $selector, string $body, array $context) use ($elements, $index, $layoutIndex, &$result, &$remaining, &$layoutByElement, &$matchesBySelector, &$seen): void {
                if ($remaining < 0) return;
                $minimum = CssRuleAnalyzer::declarations($body, array('min-height'))[0]['value'] ?? null;
                if (!is_string($minimum) || 1 !== preg_match('/vh$/Di', $minimum)) return;
                $domain = serialize($context);
                $key = serialize(array($selector, $minimum, $context));
                if (isset($seen[$key])) return;
                $seen[$key] = true;
                $rules = array();
                foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array($selector) as $candidate) {
                    $candidate = trim($candidate);
                    if (!isset($matchesBySelector[$candidate])) {
                        $matchesBySelector[$candidate] = self::matchingAncestorPositions($elements, $index, CssSelectorMatcher::parse($candidate), $remaining);
                        if ($remaining < 0) return;
                    }
                    foreach ($matchesBySelector[$candidate] as $position) {
                        if (--$remaining < 0) return;
                        [$element, $hook] = $elements[$position];
                        if (!isset($layoutByElement[$domain][$position])) {
                            $layout = array();
                            $order = 0;
                            foreach (CssSubjectIndex::entries($element, $layoutIndex) as ['rule' => $rule]) {
                                if (--$remaining < 0) return;
                                if (array() !== $rule['context'] && $rule['context'] !== $context) continue;
                                $match = CssSelectorMatcher::matches($element, $rule['parsed_selector'], true);
                                if (!$match['supported']) { $remaining = -1; return; }
                                if (!$match['matches']) continue;
                                foreach ($rule['declarations'] as $declaration) {
                                    DeclarationCascade::apply($layout, $declaration['name'], array(
                                        'value' => strtolower(trim((string) preg_replace('/\s*!important\s*$/i', '', $declaration['value']))),
                                        'important' => 1 === preg_match('/\s*!important\s*$/i', $declaration['value']),
                                        'specificity' => $rule['specificity'], 'order' => $order++,
                                    ));
                                }
                            }
                            foreach (CssRuleAnalyzer::declarations($element->getAttribute('style'), array('display', 'flex-direction')) as $declaration) {
                                DeclarationCascade::apply($layout, $declaration['name'], array(
                                    'value' => strtolower(trim((string) preg_replace('/\s*!important\s*$/i', '', $declaration['value']))),
                                    'important' => 1 === preg_match('/\s*!important\s*$/i', $declaration['value']),
                                    'inline' => true, 'specificity' => array(0, 0, 0), 'order' => $order++,
                                ));
                            }
                            $layoutByElement[$domain][$position] = 'flex' === ($layout['display']['value'] ?? null) && 'column' === ($layout['flex-direction']['value'] ?? null);
                        }
                        if (!$layoutByElement[$domain][$position]) continue;
                        $root = '.wp-site-blocks:has(>.wp-block-post-content ' . $hook . ')';
                        $post = $root . '>.wp-block-post-content';
                        $rules[$hook] = $root . '{min-height:' . $minimum . ';display:flex;flex-direction:column}'
                            . $post . ',' . $post . ' ' . $hook . '{min-height:0}'
                            . ':where(' . $post . ',' . $post . ' ' . $hook . ',' . $post . ' :has(' . $hook . ')){flex:1;display:flex;flex-direction:column}';
                    }
                }
                $result[self::ruleInContext(implode('', $rules), $context)] = true;
            });
            if ($remaining < 0) return null;
        }
        return implode('', array_keys($result));
    }

    /**
     * An app-shell page clips the document and scrolls inside a viewport-high
     * ancestor of its header and footer. Once the parts render from the
     * template, that ancestor holds only the content: it would scroll between
     * the parts, and the clipped document would never reveal the footer.
     * Return the page to document scrolling: the scroll container and the
     * viewport-high ancestors around it take their content height, and the
     * root stops clipping. Inline source heights are carried as important
     * geometry classes, so these resets are important too.
     *
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     */
    private static function detachedScrollFrameRules(array $parts, array $assets, array $pages): string
    {
        // The route's own html and body carry its root classes; they are the
        // clipped document, not frames inside post-content. Keep all ancestor
        // candidates here: scroll frames validate their hooks after matching.
        $elements = array_filter(self::detachedAncestorElements($parts, $pages, rejectBranchingHooks: false), static fn(array $row): bool => !in_array($row[0]->tagName, array('html', 'body'), true));
        // Engine classes also sit on ordinary content, so sharing one with a
        // part's ancestors does not make a box (a scrolling embed) an ancestor.
        // An ancestor that can be named is still found by its id or own class.
        $hooks = array();
        foreach ($parts as $part) {
            if ('shared_shell' !== ($part['placement']['kind'] ?? null)) continue;
            foreach ((array) ($part['ancestor_context']['classes'] ?? array()) as $class) if (!self::isSharedClass((string) $class)) $hooks['.' . $class] = true;
            foreach ((array) ($part['ancestor_context']['ids'] ?? array()) as $id) $hooks['#' . $id] = true;
        }
        $elements = array_filter($elements, static function (array $row) use ($hooks): bool {
            if (isset($hooks['#' . $row[0]->getAttribute('id')])) return true;
            foreach (preg_split('/\s+/', trim($row[0]->getAttribute('class'))) ?: array() as $class) if (isset($hooks['.' . $class])) return true;
            return false;
        });
        if (array() === $elements) return '';
        // Route stylesheet projections repeat the same selectors, and a
        // percentage height is common: collect each distinct selector once,
        // in first-seen order, which is the order its elements are recorded in.
        $scrollSelectors = $heightSelectors = array();
        foreach (self::candidateStylesheets($assets, '/overflow|height/i') as $css) {
            (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $selector, string $body) use (&$scrollSelectors, &$heightSelectors): void {
                $scroll = false;
                foreach (CssRuleAnalyzer::declarations($body, array('overflow', 'overflow-y')) as $declaration) {
                    $values = preg_split('/\s+/', trim((string) preg_replace('/\s*!important\s*$/i', '', $declaration['value']))) ?: array();
                    $scroll = $scroll || in_array(strtolower((string) ('overflow' === $declaration['name'] ? end($values) : reset($values))), array('auto', 'scroll'), true);
                }
                $height = 1 === preg_match('/\d(?:[dsl]?vh|%)/i', CssRuleAnalyzer::declarations($body, array('height'))[0]['value'] ?? '');
                if (!$scroll && !$height) return;
                foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array($selector) as $candidate) {
                    if ($scroll) $scrollSelectors[trim($candidate)] = true;
                    if ($height) $heightSelectors[trim($candidate)] = true;
                }
            });
        }
        // Without a scroll container there is no frame: no height is read.
        $scrolls = self::matchedAncestors($elements, array_keys($scrollSelectors));
        if (array() === $scrolls) return '';
        $scrolls = self::scrollFrameSpine($scrolls);
        if (array() === $scrolls) return '';
        // A sized box is a frame only around a scroll container: the one
        // that scrolls, or a viewport-high ancestor it fills. A sized box
        // inside the scroller is content, even when it carries a hook class.
        $heights = array_filter(self::matchedAncestors($elements, array_keys($heightSelectors)), static function (\DOMElement $element) use ($scrolls): bool {
            foreach ($scrolls as $scroll) if ($element->isSameNode($scroll) || self::containsNode($element, $scroll)) return true;
            return false;
        });
        // The resets must reach the frames and nothing else: a hook shared
        // with ordinary content (a core block class, an author utility) would
        // collapse every box sized by its height. Each frame is named by its
        // id or by a class only frames carry on every route, else not at all.
        $frameElements = $scrolls + $heights;
        // The frames that enclosed a part nest: one chain per route document
        // (per device copy in a capture, marked by its scope attribute or
        // class). Matches side by side are content boxes the same rules
        // reach, so no frame can be told apart from them: emit nothing.
        // The documents are held so their object ids stay distinct.
        $documents = array_map(static fn(\DOMElement $element): ?\DOMDocument => $element->ownerDocument, $frameElements);
        $chains = array();
        foreach ($frameElements as $element) {
            $key = self::frameChainKey($element);
            foreach ($chains[$key] ?? array() as $other) {
                if (!self::containsNode($other, $element) && !self::containsNode($element, $other)) return '';
            }
            $chains[$key][] = $element;
        }
        $hooks = $scrollHooks = array();
        foreach ($frameElements as $id => $element) {
            $hook = self::uniqueFrameHook($element, $frameElements);
            if (null === $hook) continue;
            $hooks[$hook] = true;
            if (isset($scrolls[$id])) $scrollHooks[$hook] = true;
        }
        if (array() === $scrollHooks) return '';
        $hooks = array_keys($hooks);
        $frames = implode(',', array_map(static fn(string $hook): string => '.wp-site-blocks .wp-block-post-content ' . $hook, $hooks));
        // The editor canvas scrolls its own document; the frames stay open there too.
        $editorFrames = implode(',', array_map(static fn(string $hook): string => '.editor-styles-wrapper ' . $hook, $hooks));
        return ':root:has(' . $frames . '),:root:has(' . $frames . ') body{height:auto;overflow-y:visible}'
            . $frames . ',' . $editorFrames . '{height:auto!important;overflow-y:visible!important}';
    }

    /**
     * The scroll containers that can be the frame: the frames that enclosed a
     * part nest in one chain per route document (per device copy, marked by
     * its scope), so a frame encloses or sits inside every other match of its
     * document. Matches that branch inside a frame (a drawer, a results list
     * carrying a hook class) are content that scrolls in it and are dropped.
     * Matches that branch with nothing enclosing them cannot be told apart
     * from content: then no frame is returned.
     *
     * @param array<int,\DOMElement> $scrolls
     * @return array<int,\DOMElement>
     */
    private static function scrollFrameSpine(array $scrolls): array
    {
        // The documents are held so their object ids stay distinct.
        $documents = array_map(static fn(\DOMElement $element): ?\DOMDocument => $element->ownerDocument, $scrolls);
        $chains = array();
        foreach ($scrolls as $id => $element) $chains[self::frameChainKey($element)][$id] = $element;
        $spine = array();
        foreach ($chains as $chain) {
            $branches = array();
            foreach ($chain as $id => $element) {
                $nested = true;
                foreach ($chain as $other) $nested = $nested && ($element->isSameNode($other) || self::containsNode($other, $element) || self::containsNode($element, $other));
                if ($nested) $spine[$id] = $element;
                else $branches[] = $element;
            }
            foreach ($branches as $branch) {
                $enclosed = false;
                foreach ($spine as $frame) $enclosed = $enclosed || self::containsNode($frame, $branch);
                if (!$enclosed) return array();
            }
        }
        return $spine;
    }

    /**
     * The route document, or device copy inside it, an element belongs to.
     */
    private static function frameChainKey(\DOMElement $element): string
    {
        $scope = $element;
        while ($scope instanceof \DOMElement && !$scope->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE) && array() === array_filter(preg_split('/\s+/', $scope->getAttribute('class')) ?: array(), array(CaptureEvidence::class, 'isDeviceDocumentClass'))) $scope = $scope->parentNode;
        return spl_object_id($element->ownerDocument) . ($scope instanceof \DOMElement ? $scope->getNodePath() : '');
    }

    /**
     * The elements any of the selectors matches, keyed by object id, each
     * first recorded by the earliest selector that matches it, as matching
     * every element against each selector in turn records them. A selector
     * is matched only against elements carrying its subject's id, class, tag
     * or attribute ({@see CssSubjectIndex::buckets()}); no other element can
     * match it.
     *
     * @param array<int,array{0:\DOMElement,1:string}> $elements
     * @param list<int|string> $selectors
     * @return array<int,\DOMElement>
     */
    private static function matchedAncestors(array $elements, array $selectors): array
    {
        if (array() === $selectors) return array();
        $index = self::ancestorSubjectIndex($elements);
        $matched = array();
        foreach ($selectors as $selector) {
            foreach (self::matchingAncestorPositions($elements, $index, CssSelectorMatcher::parse((string) $selector)) as $position) {
                $element = $elements[$position][0];
                $matched[spl_object_id($element)] ??= $element;
            }
        }
        return $matched;
    }

    /**
     * The positions of the ancestor elements, bucketed by the subject keys
     * {@see CssSubjectIndex::buckets()} names: id (and an editor anchor's id),
     * class, tag and attribute name.
     *
     * @param array<int,array{0:\DOMElement,1:string}> $elements
     * @return array<string,array<string,array<int,int>>>
     */
    private static function ancestorSubjectIndex(array $elements): array
    {
        $index = array('ids' => array(), 'classes' => array(), 'tags' => array(), 'attributes' => array());
        foreach ($elements as $position => [$element]) {
            $id = $element->hasAttribute('id') ? $element->getAttribute('id') : null;
            if (null !== $id) $index['ids'][$id][$position] = $position;
            foreach (preg_split('/[\x09\x0A\x0C\x0D\x20]+/', trim($element->getAttribute('class'))) ?: array() as $class) {
                $index['classes'][$class][$position] = $position;
                // An element carrying an id's editor anchor class matches that id.
                $anchoredId = EngineMarker::editorAnchorId($class);
                if (null !== $anchoredId && $anchoredId !== $id) $index['ids'][$anchoredId][$position] = $position;
            }
            $index['tags'][strtolower($element->tagName)][$position] = $position;
            foreach ($element->attributes ?? array() as $attribute) $index['attributes'][strtolower($attribute->nodeName)][$position] = $position;
        }
        return $index;
    }

    /**
     * The positions, in element order, of the ancestor elements the parsed
     * selector matches. Only elements in its subject's buckets are tried; no
     * other element can match it, and each candidate is still confirmed.
     *
     * @param array<int,array{0:\DOMElement,1:string}> $elements
     * @param array<string,array<string,array<int,int>>> $index
     * @param array<string,mixed> $parsed
     * @return list<int>
     */
    private static function matchingAncestorPositions(array $elements, array $index, array $parsed, ?int &$remaining = null): array
    {
        $candidates = array();
        foreach (CssSubjectIndex::buckets($parsed, true) as [$bucket, $key]) {
            if ('universal' === $bucket) {
                $candidates = array_keys($elements);
                break;
            }
            $candidates += $index[$bucket][$key] ?? array();
        }
        if (null !== $remaining) {
            $remaining -= count($candidates);
            if ($remaining < 0) return array();
        }
        sort($candidates);
        return array_values(array_filter($candidates, static fn(int $position): bool => CssSelectorMatcher::matches($elements[$position][0], $parsed, true)['matches']));
    }

    /**
     * A selector naming the frame and no element outside the frame set on
     * any route: its id, or one of its own classes that every carrier is a
     * frame. Core block, state and engine classes are never frame hooks,
     * because pages added later carry them on ordinary content.
     *
     * @param array<int,\DOMElement> $frames
     */
    private static function uniqueFrameHook(\DOMElement $element, array $frames): ?string
    {
        $id = $element->getAttribute('id');
        $candidates = '' !== $id ? array('id' => $id) : array();
        foreach (preg_split('/\s+/', trim($element->getAttribute('class'))) ?: array() as $class) {
            if (self::isSharedClass($class)) continue;
            $candidates[] = $class;
        }
        $documents = array();
        foreach ($frames as $frame) if (null !== $frame->ownerDocument) $documents[spl_object_id($frame->ownerDocument)] = $frame->ownerDocument;
        foreach ($candidates as $kind => $name) {
            $byId = 'id' === $kind;
            $query = $byId ? '//*[@id=' . self::xpathLiteral($name) . ']' : '//*[contains(concat(" ", normalize-space(@class), " "), ' . self::xpathLiteral(' ' . $name . ' ') . ')]';
            $unique = true;
            foreach ($documents as $document) {
                foreach ((new \DOMXPath($document))->query($query) ?: array() as $carrier) {
                    $framed = false;
                    foreach ($frames as $frame) $framed = $framed || $frame->isSameNode($carrier);
                    if (!$framed) { $unique = false; break 2; }
                }
            }
            if ($unique) return ($byId ? '#' : '.') . CssIdent::escape($name);
        }
        return null;
    }

    /** Core block, state and engine classes: any content can carry them. */
    private static function isSharedClass(string $class): bool
    {
        return '' === $class || 1 === preg_match('/^(?:wp-|has-|is-|be-|' . preg_quote(CaptureEvidence::ATTRIBUTE_PREFIX, '/') . '|blocks-engine-(?!editor-anchor-)|align(?:wide|full|left|right|center)$)/', $class);
    }

    private static function containsNode(\DOMNode $ancestor, \DOMNode $node): bool
    {
        for ($current = $node->parentNode; null !== $current; $current = $current->parentNode) if ($current->isSameNode($ancestor)) return true;
        return false;
    }

    private static function xpathLiteral(string $value): string
    {
        if (!str_contains($value, '"')) return '"' . $value . '"';
        if (!str_contains($value, "'")) return "'" . $value . "'";
        return 'concat("' . str_replace('"', '", \'"\', "', $value) . '")';
    }

    /**
     * Wrap a generated rule in the at-rule preludes that conditioned its
     * source rule, so a media-scoped source keeps its scope.
     *
     * @param list<string> $context
     */
    private static function ruleInContext(string $rule, array $context): string
    {
        if ('' === $rule) return '';
        foreach (array_reverse($context) as $prelude) $rule = $prelude . '{' . $rule . '}';
        return $rule;
    }

    /**
     * Auto insets use the hypothetical flow position, which changes when a
     * chrome is detached from post-content. Pin auto-inset positioned boxes
     * that preceded the removed chrome in its source ancestor chain.
     * Explicit insets (including responsive overrides) are never rewritten.
     *
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     */
    private static function detachedStaticStartRules(array $parts, array $assets, array $pages): string
    {
        $ids = array();
        foreach ($parts as $part) {
            if (!in_array($part['placement']['kind'] ?? null, array('shared_shell', 'inline_shared_shell'), true)
                || !in_array($part['area'] ?? null, array('header', 'footer'), true)) continue;
            foreach ($part['ancestor_context']['static_start_ids'] ?? array() as $id) $ids[(string) $id] = true;
        }
        if (array() === $ids) return '';
        $properties = array('position', 'inset', 'inset-block', 'inset-inline', 'inset-block-start', 'inset-block-end', 'inset-inline-start', 'inset-inline-end', 'top', 'bottom', 'left', 'right');
        // Only inspected declarations affect the verdict; route projections repeat
        // the same rules, so parse and match each distinct rule just once.
        $rules = array();
        $transformer = new CssStylesheetTransformer();
        $names = '/' . implode('|', $properties) . '/i';
        foreach (self::candidateStylesheets($assets, $names) as $css) {
            $transformer->visitStyleRules($css, static function (string $selector, string $body) use (&$rules, $properties): void {
                $declarations = CssRuleAnalyzer::declarations($body, $properties);
                if (array() === $declarations) return;
                foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array($selector) as $item) {
                    $key = trim($item) . "\0" . $body;
                    if (!isset($rules[$key])) $rules[$key] = array('parsed_selector' => CssSelectorMatcher::parse(trim($item)), 'declarations' => $declarations);
                }
            });
        }
        // Each hooked element repeats on every page; only rules whose subject
        // compound can match it need the full matcher.
        $index = CssSubjectIndex::build(array_values($rules));
        $result = array();
        $placed = array();
        foreach ($pages as $page) {
            $document = HtmlSerialization::parseDocument('<html><body>' . ($page['canonical_block_markup'] ?? '') . '</body></html>');
            foreach ((new \DOMXPath($document))->query('//*[@id or @class]') ?: array() as $element) {
                if (!$element instanceof \DOMElement) continue;
                $hook = isset($ids[$element->getAttribute('id')]) ? '#' . CssIdent::escape($element->getAttribute('id')) : '';
                if ('' === $hook) foreach (preg_split('/\s+/', trim($element->getAttribute('class'))) ?: array() as $class) {
                    if (isset($ids['.' . $class])) { $hook = '.' . CssIdent::escape($class); break; }
                }
                if ('' === $hook) continue;
                $declarationSets = array(CssRuleAnalyzer::declarations($element->getAttribute('style'), $properties));
                foreach (CssSubjectIndex::entries($element, $index) as $entry) if (CssSelectorMatcher::matches($element, $entry['rule']['parsed_selector'], true)['matches']) $declarationSets[] = $entry['rule']['declarations'];
                $absolute = false; $unsafe = false;
                foreach ($declarationSets as $declarations) {
                    foreach ($declarations as $declaration) {
                        $value = strtolower(trim($declaration['value']));
                        if ('position' === $declaration['name']) {
                            if (in_array($value, array('absolute', 'fixed'), true)) $absolute = true;
                            else $unsafe = true;
                        } elseif ('auto' !== $value) $unsafe = true;
                    }
                }
                // The rule reaches every element that carries the class, so one
                // the author placed elsewhere keeps the class out of it.
                if ($absolute && $unsafe) foreach (preg_split('/\s+/', trim($element->getAttribute('class'))) ?: array() as $class) $placed['.' . CssIdent::escape($class)] = true;
                if (!$absolute || $unsafe) continue;
                // Eligibility comes from source siblings retained during extraction,
                // not from the post-extraction DOM's first-child position.
                if (!$unsafe) $result[$hook] = '.wp-site-blocks ' . $hook . '{top:0}';
            }
        }
        return implode('', array_diff_key($result, $placed));
    }

    /**
     * Whether the element with `$id`, as rendered in a page, is positioned by
     * an author rule or its inline style, and no rule (under any media
     * condition) gives it a box the template root does not share: a width or
     * max-width other than full, a non-zero inset, a z-index, or overflow
     * other than visible. A rule the matcher cannot model counts against it,
     * and so does an element that cannot be found.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     */
    private static function sharesTemplateRootBox(string $id, array $assets, array $pages): bool
    {
        $element = null;
        foreach ($pages as $page) {
            $markup = (string) ($page['canonical_block_markup'] ?? '');
            if (!str_contains($markup, 'id="' . htmlspecialchars($id, ENT_QUOTES) . '"')) continue;
            $document = HtmlSerialization::parseDocument('<html><body><div class="wp-site-blocks"><div class="entry-content wp-block-post-content">' . $markup . '</div></div></body></html>');
            foreach ((new \DOMXPath($document))->query('//*[@id]') ?: array() as $node) {
                if ($node instanceof \DOMElement && $id === $node->getAttribute('id')) {
                    $element = $node;
                    break 2;
                }
            }
        }
        if (!$element instanceof \DOMElement) return false;
        $inline = $element->getAttribute('style');
        if (self::declaresDistinctBox($inline)) return false;
        $positioned = self::declaresPosition($inline);
        // Rules can reach the element through its id or any of its classes
        // (an editor anchor, an inline-geometry class, an authored class).
        $hooks = array($id);
        foreach (preg_split('/\s+/', trim($element->getAttribute('class'))) ?: array() as $class) if ('' !== $class && 1 !== preg_match('/^(?:wp-block-group|is-layout-|wp-container-|wp-block-group-is-layout-)/', $class)) $hooks[] = $class;
        $distinct = false;
        $transformer = new CssStylesheetTransformer();
        foreach ($assets as $asset) {
            if ($distinct) break;
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $transformer->visitStyleRules($asset['content'], static function (string $prelude, string $body) use (&$distinct, &$positioned, $element, $hooks): void {
                if ($distinct) return;
                $boxed = 1 === preg_match(self::BOX_PROPERTIES, $body) && self::declaresDistinctBox($body);
                $places = !$positioned && self::declaresPosition($body);
                if (!$boxed && !$places) return;
                $named = false;
                foreach ($hooks as $hook) if (str_contains($prelude, $hook)) $named = true;
                if (!$named) return;
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude) as $selector) {
                    $match = CssSelectorMatcher::matches($element, CssSelectorMatcher::parse(trim($selector)), true);
                    // A selector the matcher cannot model may still apply when
                    // its subject names the element.
                    if ($boxed && ($match['matches'] || (!$match['supported'] && self::subjectNamesAny(trim($selector), $hooks)))) {
                        $distinct = true;
                        return;
                    }
                    if ($places && $match['matches']) $positioned = true;
                }
            });
        }
        return $positioned && !$distinct;
    }

    /**
     * Whether a selector's rightmost compound names one of `$hooks`.
     *
     * Only what the subject must be counts: a hook inside `:not()`, `:has()`
     * or another functional pseudo-class (a guard such as
     * `:where(:not(#page .x))`) describes some other element, and inside
     * `:is()`/`:where()` only the rightmost compound of each argument is the
     * subject. Otherwise a rule for a focused descendant of `#page` would
     * count as a rule that gives `#page` its own box.
     *
     * @param list<string> $hooks
     */
    private static function subjectNamesAny(string $selector, array $hooks): bool
    {
        $subject = CssSelectorTokenizer::tokenize($selector)['rightmost_compound'];
        return self::compoundNamesAny($subject, $hooks);
    }

    /** @param list<string> $hooks */
    private static function compoundNamesAny(string $compound, array $hooks, int $depth = 0): bool
    {
        $own = '';
        $length = strlen($compound);
        for ($i = 0; $i < $length; ++$i) {
            $char = $compound[$i];
            if ('\\' === $char) {
                $own .= substr($compound, $i, 2);
                ++$i;
                continue;
            }
            if ('"' === $char || "'" === $char) {
                $close = strpos($compound, $char, $i + 1);
                $i = false === $close ? $length : $close;
                continue;
            }
            if (':' !== $char || 1 !== preg_match('/\G:([a-z-]+)\(/i', $compound, $match, 0, $i)) {
                $own .= $char;
                continue;
            }
            $start = $i + strlen($match[0]);
            $end = self::closingParenthesis($compound, $start);
            if (null === $end) return self::namesAnyHook($compound, $hooks);
            $i = $end;
            if (!in_array(strtolower($match[1]), array('is', 'where', 'matches', 'any', '-webkit-any', '-moz-any'), true)) continue;
            foreach (CssStylesheetTransformer::splitSelectorList(substr($compound, $start, $end - $start)) ?? array(substr($compound, $start, $end - $start)) as $argument) {
                $tokens = CssSelectorTokenizer::tokenize(trim($argument));
                // An argument the tokenizer cannot read may still name the subject.
                if (!$tokens['supported'] || $depth > 8) {
                    if (self::namesAnyHook($argument, $hooks)) return true;
                    continue;
                }
                if (self::compoundNamesAny($tokens['rightmost_compound'], $hooks, $depth + 1)) return true;
            }
        }
        return self::namesAnyHook($own, $hooks);
    }

    /** @param list<string> $hooks */
    private static function namesAnyHook(string $text, array $hooks): bool
    {
        foreach ($hooks as $hook) if (1 === preg_match('/[#.]' . preg_quote($hook, '/') . '(?![\w-])/', $text)) return true;
        return false;
    }

    /** Offset of the `)` that closes the parenthesis opened just before `$start`. */
    private static function closingParenthesis(string $text, int $start): ?int
    {
        $depth = 1;
        $length = strlen($text);
        for ($i = $start; $i < $length; ++$i) {
            $char = $text[$i];
            if ('"' === $char || "'" === $char) {
                $close = strpos($text, $char, $i + 1);
                if (false === $close) return null;
                $i = $close;
            } elseif ('\\' === $char) {
                ++$i;
            } elseif ('(' === $char) {
                ++$depth;
            } elseif (')' === $char && 0 === --$depth) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Skip entire sheets that cannot supply the requested declarations. This
     * is only a literal-name prefilter: the declaration reader still decides
     * whether a match is a property. It does not decode escaped names, and
     * treats comments inside a declaration as spaces, not as concatenation.
     * Preserve asset order and don't retain trees or a second rule inventory.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return iterable<string>
     */
    private static function candidateStylesheets(array $assets, string $names): iterable
    {
        foreach ($assets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            if (0 !== preg_match($names, $asset['content'])) yield $asset['content'];
        }
    }

    private static function declaresPosition(string $body): bool
    {
        foreach (CssRuleAnalyzer::declarations($body, array('position')) as $declaration) {
            if (1 !== preg_match('/^(?:static|initial|unset|inherit|revert|revert-layer)(?:\s*!important)?$/i', trim($declaration['value']))) return true;
        }
        return false;
    }

    private static function declaresDistinctBox(string $body): bool
    {
        if ('' === trim($body) || 1 !== preg_match(self::BOX_PROPERTIES, ';' . $body)) return false;
        $neutral = '(?:initial|unset|inherit|revert|revert-layer)';
        foreach (CssRuleAnalyzer::declarations($body, array('width', 'max-width', 'z-index', 'overflow', 'overflow-x', 'overflow-y', 'inset', 'top', 'right', 'bottom', 'left')) as $declaration) {
            $value = strtolower(trim(preg_replace('/\s*!important\s*$/i', '', $declaration['value']) ?? ''));
            $allowed = match ($declaration['name']) {
                'width' => '/^(?:auto|100%|' . $neutral . ')$/',
                'max-width' => '/^(?:none|100%|' . $neutral . ')$/',
                'z-index' => '/^(?:auto|' . $neutral . ')$/',
                'overflow', 'overflow-x', 'overflow-y' => '/^(?:visible|' . $neutral . ')(?:\s+visible)?$/',
                default => '/^(?:(?:0(?:\.0+)?[a-z%]*|auto)(?:\s+|$))+$|^' . $neutral . '$/',
            };
            if (1 !== preg_match($allowed, $value)) return true;
        }
        return false;
    }

    /**
     * The anchors of a shared part's root elements, never of a descendant.
     *
     * The root is the part's single top-level block. A viewport-partitioned
     * part instead holds one visibility group per variant, each wrapping that
     * variant's own root. A root without an anchor contributes nothing: an
     * anchored descendant (such as a header's positioned background layer)
     * is a different element, and lifting it reorders the part's own layers.
     *
     * @return list<string>
     */
    private static function partRootAnchors(string $markup): array
    {
        $anchors = array();
        foreach (self::partRootBlocks($markup) as $root) {
            $anchor = $root['attrs']['anchor'] ?? null;
            if (is_string($anchor) && '' !== $anchor) $anchors[$anchor] = true;
        }
        return array_keys($anchors);
    }

    /** @return list<array{attrs:array<string,mixed>,inner_offset:int,inner_end:int}> */
    private static function partRootBlocks(string $markup): array
    {
        $roots = self::topLevelBlocks($markup, 0, strlen($markup));
        $partitioned = array() !== $roots && array() === array_filter($roots, static fn(array $block): bool => !self::isVariantVisibilityGroup($block['attrs']));
        if (!$partitioned) {
            if (1 !== count($roots)) return array();
        } else {
            $inner = array();
            foreach ($roots as $group) {
                $children = self::topLevelBlocks($markup, $group['inner_offset'], $group['inner_end']);
                if (1 !== count($children)) return array();
                $inner[] = $children[0];
            }
            $roots = $inner;
        }
        return $roots;
    }

    /**
     * Every top-level root needs its paint layer restored, including trailing
     * chrome. Unwrap only variant visibility groups, never ordinary roots.
     * Unlike partRootBlocks(), this transport does not require a single root.
     *
     * @return list<array{attrs:array<string,mixed>,inner_offset:int,inner_end:int}>
     */
    private static function partAllRootBlocks(string $markup): array
    {
        $roots = self::topLevelBlocks($markup, 0, strlen($markup));
        $partitioned = array() !== $roots && array() === array_filter($roots, static fn(array $block): bool => !self::isVariantVisibilityGroup($block['attrs']));
        if (!$partitioned) return $roots;
        $inner = array();
        foreach ($roots as $group) {
            foreach (self::topLevelBlocks($markup, $group['inner_offset'], $group['inner_end']) as $root) $inner[] = $root;
        }
        return $inner;
    }

    /** @param array<string,mixed> $attrs */
    private static function isVariantVisibilityGroup(array $attrs): bool
    {
        // A device document that carries capture attributes partitions the
        // part as a layout-shell with one wrapper instead of a class-only group.
        $wrappers = $attrs['wrappers'] ?? null;
        $className = is_array($wrappers) && 1 === count($wrappers) ? ($wrappers[0]['attributes']['class'] ?? null) : ($attrs['className'] ?? null);
        if (1 !== count($attrs) || !is_string($className)) return false;
        foreach (preg_split('/\s+/', trim($className)) ?: array() as $class) {
            if (ShellCandidateDiscovery::isResponsiveVariantClass($class)) return true;
        }
        return false;
    }

    /**
     * Blocks whose delimiters sit directly in `$markup[$start, $end)`.
     *
     * @return list<array{attrs:array<string,mixed>,inner_offset:int,inner_end:int}>
     */
    private static function topLevelBlocks(string $markup, int $start, int $end): array
    {
        $segment = substr($markup, $start, $end - $start);
        if (!preg_match_all('/<!--\s*(\/?)wp:[a-z0-9\/_-]+(?:\s+(\{.*?\}))?\s*(\/?)-->/s', $segment, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return array();
        $blocks = array();
        $depth = 0;
        $open = null;
        foreach ($matches as $match) {
            $closing = '/' === $match[1][0];
            $selfClosing = '/' === ($match[3][0] ?? '');
            if ($closing) {
                --$depth;
                if (0 === $depth && null !== $open) {
                    $blocks[] = $open + array('inner_end' => $start + $match[0][1]);
                    $open = null;
                }
                if ($depth < 0) return array();
                continue;
            }
            if (0 === $depth) {
                $attrs = isset($match[2][0]) && '' !== $match[2][0] && -1 !== $match[2][1] ? json_decode($match[2][0], true) : array();
                $attrs = is_array($attrs) ? $attrs : array();
                if ($selfClosing) {
                    $blocks[] = array('attrs' => $attrs, 'inner_offset' => $start + $match[0][1] + strlen($match[0][0]), 'inner_end' => $start + $match[0][1] + strlen($match[0][0]));
                    continue;
                }
                $open = array('attrs' => $attrs, 'inner_offset' => $start + $match[0][1] + strlen($match[0][0]));
            }
            if (!$selfClosing) ++$depth;
        }
        return 0 === $depth ? $blocks : array();
    }

    /**
     * Extract only generated rules needed by shared template parts. Inherited
     * declarations on detached ancestors also reach the part's parent carrier;
     * ancestor box declarations stay on the route, and the part's own styles
     * still take precedence over inheritance. The source
     * stylesheet can contain both those projected rules and route-owned rules;
     * promoting the whole payload changes the cascade on unrelated pages.
     *
     * Cascade rule: the shared-chrome asset is enqueued after the route
     * stylesheet, so an element's competing rules must not be split across the
     * two. A chrome element that carries any hook whose rules stay on the route
     * (one route content also uses, or one no lifted selector can name) keeps
     * all of its authored hooks on the route, so its rules stay in one
     * stylesheet in source order on every route. The one exception is a rule
     * reaching such a hook on a detached part through the ancestors it was
     * hoisted out of: it needs a re-anchored arm to match the detached part.
     * If lifting that arm could jump a later route declaration, re-anchor
     * it at the original rule position instead.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $parts
     * @param list<array<string,string>> $collisions Receives one row per projection given a suffixed target.
     * @param list<string> $readers Other text that can read a custom property inside a part (theme.json, runtime records).
     * @return array<int,array<string,mixed>>
     */
    public static function project(array $assets, array $parts, array $pages = array(), ?AssetReferenceCanonicalizer $references = null, array &$collisions = array(), ?array $liveElementMarkers = null, ?SharedNavigationRouteGates $navigationGates = null, array $readers = array()): array
    {
        $routeClasses = array();
        foreach ($pages as $page) {
            $class = DocumentRootContext::stampedRouteClass($page);
            if (null !== $class) $routeClasses[(string) $page['source_path']] = $class;
        }
        [
            'classes' => $classes,
            'control_routes' => $controlRoutes,
            'authored' => $authored,
            'context' => $context,
            'detached_roots' => $detachedRoots,
            'state_routes' => $stateRoutes,
            'inherited_contexts' => $inheritedContexts,
            'chrome_elements' => $chromeElements,
            'hook_routes' => $hookRoutes,
            'detached_hooks' => $detachedHooks,
            'has_shared_navigation' => $hasSharedNavigation,
            'detached_markup' => $detachedMarkup,
        ] = self::chromeEvidence($parts, $routeClasses);
        // A control class is content-addressed: a route that kept its own copy
        // of the chrome inline can carry the part's control too, and loses the
        // control's lifted rules unless their route gate names it as well.
        foreach ($pages as $page) {
            $class = $routeClasses[(string) ($page['source_path'] ?? '')] ?? null;
            if (null === $class || array() === $controlRoutes) continue;
            preg_match_all('/\bblocks-engine-control-[a-f0-9]{12}-[0-9]+\b/', (string) ($page['canonical_block_markup'] ?? ''), $controls);
            foreach (array_intersect_key($controlRoutes, array_flip($controls[0])) as $control => $routes) $controlRoutes[$control][$class] = true;
        }
        // A template frame still surrounds route content. Its hooks are not
        // detached chrome: keep their rules in the authored route cascade,
        // just as before shell extraction moved the frame out of the page.
        $routeHooks = self::routeKeptHooks($assets, $pages, $authored, $hookRoutes, $chromeElements, $classes, $varyingMarkers);
        $routeOwnedControls = array_filter(array_diff_key(array_intersect_key($classes, $routeHooks['marker']), $varyingMarkers ?? array()), static fn (string $class): bool => 1 === preg_match('/^blocks-engine-control-[a-f0-9]{12}-[0-9]+$/', $class), ARRAY_FILTER_USE_KEY);
        foreach ($parts as $part) {
            if ('page-frame' !== ($part['slug'] ?? null)) continue;
            $markup = (string) ($part['canonical_block_markup'] ?? '');
            $index = new \Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($markup);
            $slot = null;
            foreach ($index->tokens() as $token) {
                if (!$token['closing'] && 'post-content' === $token['name']) {
                    $slot = array('offset' => $token['offset'], 'length' => strlen($token['token']));
                    break;
                }
            }
            // Only the slot's ancestors still wrap route content. Siblings
            // (buttons, dialogs, and other frame chrome) need shared rules so
            // they also work with the generic template on newly added pages.
            $ancestors = array();
            if (null !== $slot) {
                while (null !== ($slot = $index->parent($slot))) $ancestors[] = $slot;
            } else {
                $ancestors = $index->topLevel();
            }
            foreach ($ancestors as $range) {
                $children = $index->children($range);
                $length = array() !== $children ? $children[0]['offset'] - $range['offset'] : $range['length'];
                foreach (self::authoredChromeElementHooks(substr($markup, $range['offset'], $length)) as $element) {
                    foreach ($routeHooks as $kind => $names) $routeHooks[$kind] += $element[$kind];
                }
            }
        }
        $classes = array_diff_key($classes, $routeHooks['marker']);
        unset($routeHooks['marker']);
        foreach ($routeHooks as $kind => $names) $authored[$kind] = array_diff_key($authored[$kind], $names);
        // A route-kept hook that a detached part also carries still styles that
        // part wherever a rule reaches it through the ancestors it was hoisted
        // out of (`#container .footer`): those ancestors are not around the
        // template part, so such a rule never matches it from the route. The
        // rule stays on the route for content still carrying the hook inline,
        // and a re-anchored copy follows the part into shared chrome.
        $detachedRouteHooks = array(
            'class' => array_intersect_key($detachedHooks['class'], $routeHooks['class']),
            'id' => array_intersect_key($detachedHooks['id'], $routeHooks['id']),
        );
        if (!$hasSharedNavigation && array() === $classes && array() === $routeOwnedControls && array() === $authored['class'] && array() === $authored['id'] && array() === $detachedRouteHooks['class'] && array() === $detachedRouteHooks['id'] && array() === $inheritedContexts) return $assets;
        $classMatcher = self::generatedClassMatcher($classes);
        // Current state is assigned by core on the served route, not saved in
        // the shared part. Projected selectors using only native navigation
        // hooks therefore have no authored/generated class to claim them.
        // Lift them with the menu rather than the capture's matching leaf.
        $targetsChrome = static fn (string $selector): bool => self::selectorTargetsGeneratedClass($selector, $classMatcher)
            || self::selectorTargetsAuthoredChrome($selector, $authored, $context)
            || ($hasSharedNavigation && self::selectorTargetsRuntimeNavigationState($selector));
        // Route-state ancestor classes, by the routes that carry them and load
        // the stylesheet being projected (set per stylesheet below).
        $assetStateRoutes = $stateRoutes;
        // The detached parts' elements, parsed once on first use, and the
        // roots each subject reaches, memoised: route stylesheets repeat the
        // same rules.
        $partElements = null;
        $readProperties = null;
        $subjectRootsMemo = array();
        $subjectRoots = static function (?string $subject, array $devices) use ($detachedMarkup, &$partElements, &$subjectRootsMemo): array {
            $partElements ??= self::detachedPartElements($detachedMarkup);
            return $subjectRootsMemo[implode(',', $devices) . "\0" . ($subject ?? "\1")] ??= self::detachedSubjectRoots($partElements, $subject, $devices);
        };
        // Past the route-kept hook, such a rule may also name the chrome's
        // shared hooks (`#container .menu .navbar`, where only `.menu` stays on
        // the route): neither claim alone covers it, yet it reaches the part.
        $detachedReach = array('class' => $context['class'] + $authored['class'], 'id' => $context['id'] + $authored['id']);
        $reachesDetachedPart = static function (string $selector) use ($detachedRouteHooks, $detachedReach, $context, $detachedRoots, &$assetStateRoutes, $subjectRoots): bool {
            return self::selectorTargetsAuthoredChrome($selector, $detachedRouteHooks, $detachedReach)
                && self::reanchoredDetachedContextSelector(trim($selector), $context, array_keys($detachedRoots), false, $assetStateRoutes, $subjectRoots) !== trim($selector);
        };
        $liftsToChrome = static fn (string $selector): bool => $targetsChrome($selector) || $reachesDetachedPart($selector);
        $reanchor = static function (string $selector) use ($context, $detachedRoots, &$assetStateRoutes, $controlRoutes, $subjectRoots): string {
            $routes = array();
            foreach ($controlRoutes as $control => $classes) {
                if (str_contains($selector, '.' . $control . ')')) $routes += $classes;
            }
            if ($routes) {
                // Rewrite only compiler-owned route gates. Authored root state
                // and all specificity shims remain exactly as projected.
                $scope = ':where(:root:is(.' . implode(',.', array_keys($routes)) . '))';
                $selector = preg_replace('/:where\(:root(?::(?:is|not)\((?:\.be-r-[a-f0-9]+,?)+\)|\.be-r(?::not\((?:\.be-r-[a-f0-9]+,?)+\))?)\)/', $scope, $selector) ?? $selector;
                $root = substr($scope, strlen(':where('), -1);
                $selector = preg_replace('/:where\((:root(?:\.be-rs-[a-f0-9]+|:not\(\.be-rs-[a-f0-9]+\))),\1 \*\)/', ':where(' . $root . ',' . $root . ' *)', $selector) ?? $selector;
                // A subject past a combinator carries only the descendant gate.
                $selector = preg_replace('/:where\(:root(?:\.be-rs-[a-f0-9]+|:not\(\.be-rs-[a-f0-9]+\)) \*\)/', ':where(' . $root . ' *)', $selector) ?? $selector;
            }
            return self::reanchoredDetachedContextSelector(trim($selector), $context, array_keys($detachedRoots), false, $assetStateRoutes, $subjectRoots);
        };

        // A route-owned chrome control's rules stay on the routes carrying it
        // and follow the part, gated away from those routes, everywhere else.
        // So do a shared menu's rules, on the routes rendering it that load
        // none of the stylesheets its chosen capture had.
        $controlMatcher = self::generatedClassMatcher($routeOwnedControls);
        $liftsGated = static function (array $asset) use ($routeOwnedControls, $controlMatcher, $classMatcher, $reanchor, $liveElementMarkers, $routeClasses, $navigationGates): ?callable {
            $gate = array() === $routeOwnedControls && null === $navigationGates ? null : self::routeOwnedRulesGate($asset, $routeClasses);
            if (null === $gate) return null;
            return static function (string $selector) use ($gate, $routeOwnedControls, $controlMatcher, $classMatcher, $reanchor, $liveElementMarkers, $navigationGates): ?string {
                if (null !== ($others = $navigationGates?->copyExclusion($selector, $gate))) {
                    if (null !== $liveElementMarkers && null === ($selector = DeadElementMarkers::withoutDead($selector, $liveElementMarkers))) return null;
                    return self::gatedAwayFromRoutes($reanchor($selector), array($others));
                }
                if (!self::selectorTargetsGeneratedClass($selector, $controlMatcher)) return null;
                preg_match_all(self::GENERATED_CLASS_PATTERN, CssSelectorCompoundInspector::positiveSelector($selector), $named);
                foreach (array_unique($named[0]) as $class) {
                    if (!isset($routeOwnedControls[$class]) && !self::selectorTargetsGeneratedClass('.' . $class, $classMatcher)) return null;
                }
                if (null !== $liveElementMarkers && null === ($selector = DeadElementMarkers::withoutDead($selector, $liveElementMarkers))) return null;
                return self::gatedAwayFromRoutes($reanchor($selector), $gate);
            };
        };

        // Lift chrome once per occurrence media contract, while retaining one
        // authored payload resource. Route instances still own their conditions.
        $chromeAssets = self::perMediaChromeAssets($assets);
        $projected = array();
        $emittedShared = array(); // Contracts in projection order, keyed by row index.
        $emittedSources = array();
        // Current targets map to a shared row index or a reserved route source.
        $targets = array();
        foreach ($assets as $asset) {
            if (isset($asset['target_path'])) $targets[strtolower((string) $asset['target_path'])] = (string) $asset['source_path'];
        }
        // A per-media copy exists only to lift chrome under its condition; the
        // authored payload it came from is still one asset with one target.
        $keptInline = array();
        $keep = static function (array $asset) use (&$projected, &$keptInline): void {
            if (isset($asset['_inline_media_projection'])) {
                if (isset($keptInline[$asset['source_path']])) return;
                $keptInline[$asset['source_path']] = true;
                $media = $asset['_inline_media_projection'];
                unset($asset['_inline_media_projection'], $asset['media']);
                if (array() !== $media) $asset['media'] = $media[0];
            }
            $projected[] = $asset;
        };
        foreach ($chromeAssets as $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || '' === trim($asset['content']) || !StylesheetActivation::active($asset)) {
                $keep($asset);
                continue;
            }
            // A route-state rule held in the source only where its stylesheet
            // loaded too: a page's own `#frame.landing .menu` never matched on
            // the landing routes when that page is not one of them.
            $assetRoutes = self::partialStylesheetRouteClasses($asset, $routeClasses);
            $assetRouteSet = null === $assetRoutes ? null : array_fill_keys($assetRoutes, true);
            $onAssetRoutes = static fn (array $states): array => null === $assetRouteSet ? $states : array_map(static fn (array $carriers): array => array_intersect_key($carriers, $assetRouteSet), $states);
            $assetStateRoutes = $onAssetRoutes($stateRoutes);
            $assetInheritedContexts = array_map(static fn (array $inherited): array => array($inherited[0], $inherited[1], $onAssetRoutes($inherited[2])), $inheritedContexts);

            // A copy lifted only for a detached route-kept hook still carries
            // the source ancestor arm, which can match content on other routes.
            // Limit that copy to the source routes. Route-owned controls use
            // a separate fallback copy, gated away from the source routes.
            $assetReanchor = $reanchor;
            if (null !== $assetRoutes && (array() !== $detachedRouteHooks['class'] || array() !== $detachedRouteHooks['id'])) {
                sort($assetRoutes, SORT_STRING);
                $gate = ':where(:root:is(.' . implode(',.', $assetRoutes) . '))';
                $assetReanchor = static fn (string $selector): string => $targetsChrome($selector) || self::routeGated($selector) ? $reanchor($selector) : $reanchor($gate . ' ' . trim($selector));
            }
            $inPlace = array() === $detachedRouteHooks['class'] && array() === $detachedRouteHooks['id']
                ? array()
                : self::inPlaceDetachedCopies($asset['content'], $liftsToChrome, $targetsChrome, $classMatcher);
            $readProperties ??= self::readCustomProperties($assets, $parts, $readers) ?? false;
            $shared = self::sharedChromeRules($asset['content'], $liftsToChrome, $assetReanchor, $assetInheritedContexts, $liveElementMarkers, $classMatcher, $liftsGated($asset), $subjectRoots, $inPlace, false === $readProperties ? null : $readProperties);
            if (null === $shared && array() === $inPlace) {
                $keep($asset);
                continue;
            }
            $route = self::routeRules($asset['content'], $targetsChrome, $liftsToChrome, $classMatcher, $inPlace, $reanchor, null !== $shared);
            if (null === $shared) {
                $keep(CompiledAssets::withRewrittenTextContent($asset, $route));
                continue;
            }
            $route = self::withoutSharedKeyframes($route, $shared);
            $contract = self::sharedChromeContract($asset);
            $sharedAsset = self::sharedChromeAsset($asset, $shared, $contract, $routeClasses);
            $shared = (string) $sharedAsset['content'];
            $asset = CompiledAssets::withRewrittenTextContent($asset, $route);
            $keep($asset);
            unset($sharedAsset['_inline_media_projection']);
            // Media/target contracts and relative URL resolution must agree:
            // otherwise the slices cannot share a resource or reference origin.
            // An occupied target is resolved as a collision, not by folding
            // the slice into an unrelated shared asset. Otherwise consolidate
            // compatible slices where their cascade order allows it.
            $target = (string) $sharedAsset['target_path'];
            $folded = isset($targets[strtolower($target)]) ? null : self::consolidationIndex($projected, $emittedShared, $sharedAsset, $contract, $references);
            $index = $folded[0] ?? null;
            if (null !== $folded) {
                $existing = $projected[$index];
                unset($targets[strtolower((string) $existing['target_path'])]);
                $slices = $folded[1] ? array($shared, $existing['content']) : array($existing['content'], $shared);
                $shared = (new CssStylesheetTransformer())->concatenateWithoutRedundantRules($slices);
                $existing['_stylesheet_projection_origins'][] = $sharedAsset['_stylesheet_projection_origins'][0];
                $sharedAsset = CompiledAssets::withRewrittenTextContent($existing, $shared);
                $target = 'assets/css/shared-chrome-' . substr(hash('sha256', $contract . "\0" . $shared), 0, 16) . '.css';
            }

            // A consolidated target can collide too. Probe each suffix and
            // keep all enqueue origins when an existing resource can be reused.
            $candidate = $target;
            $prior = $targets[strtolower($target)] ?? null;
            for ($suffix = 2; isset($targets[strtolower($candidate)]); ++$suffix) {
                $occupied = $targets[strtolower($candidate)];
                if (is_int($occupied) && $emittedShared[$occupied] === $contract && $projected[$occupied]['content'] === $shared
                    && self::sharedChromeOriginsAgree($shared, (string) $projected[$occupied]['reference_origin'], (string) $sharedAsset['reference_origin'], $references)) {
                    array_push($projected[$occupied]['_stylesheet_projection_origins'], ...$sharedAsset['_stylesheet_projection_origins']);
                    if (null !== $index) unset($projected[$index], $emittedShared[$index]);
                    continue 2;
                }
                $candidate = substr($target, 0, -strlen('.css')) . '-' . $suffix . '.css';
            }
            if (null === $index) {
                // Per-media copies under different contracts also need separate source identities.
                $sharedSource = (string) $sharedAsset['source_path'];
                $emittedSources[$sharedSource] = ($emittedSources[$sharedSource] ?? 0) + 1;
                if (1 < $emittedSources[$sharedSource]) {
                    $sharedAsset['source_path'] = substr($sharedSource, 0, -strlen('.shared-chrome')) . '-' . $emittedSources[$sharedSource] . '.shared-chrome';
                }
            }
            if (null !== $prior) {
                $collisions[] = array('source_path' => (string) $sharedAsset['source_path'], 'colliding_source_path' => is_int($prior) ? (string) $projected[$prior]['source_path'] : $prior, 'target_path' => $target, 'resolved_target_path' => $candidate);
            }
            $sharedAsset['path'] = $sharedAsset['target_path'] = $candidate;
            $sharedAsset['token'] = 'asset-' . substr(hash('sha256', $candidate), 0, 16);
            $sharedAsset['reconciliation_identity'] = WordPressSitePlan::identity('asset', $sharedAsset['source_path'], $candidate);
            if (null === $index) {
                $projected[] = $sharedAsset;
                $index = array_key_last($projected);
            } else {
                $projected[$index] = $sharedAsset;
            }
            $emittedShared[$index] = $contract;
            $targets[strtolower($candidate)] = $index;
        }
        return array_values($projected);
    }

    /**
     * The stamped classes for a stylesheet loaded by only some known routes,
     * or null when all routes load it or its scope is global or unknown.
     *
     * @param array<string,mixed> $asset
     * @param array<string,string> $routeClasses Stamped route class by page source path.
     * @return list<string>|null
     */
    private static function partialStylesheetRouteClasses(array $asset, array $routeClasses): ?array
    {
        foreach ($asset['scopes'] ?? array() as $scope) if ('global' === ($scope['kind'] ?? null)) return null;
        $routes = array_column($asset['stylesheet_instances'] ?? array(), 'source_path');
        if (array() === $routes) $routes = array_column($asset['scopes'] ?? array(), 'source_path');
        $gate = array();
        foreach (array_unique(array_map('strval', $routes)) as $route) {
            if (!isset($routeClasses[$route])) return null;
            $gate[$routeClasses[$route]] = true;
        }
        return array() === $gate || count($gate) === count(array_unique($routeClasses)) ? null : array_keys($gate);
    }

    /** Whether a selector already leads with a compiler route gate. */
    private static function routeGated(string $selector): bool
    {
        $tokens = CssSelectorTokenizer::tokenize(trim($selector));
        return $tokens['supported'] && 1 === preg_match(self::ROUTE_GATE, (string) ($tokens['compounds'][0] ?? ''));
    }

    /**
     * The route classes a shared copy of a route-owned control's rules must
     * not match, or null when the stylesheet holding them needs no copy.
     *
     * A control class addresses its complete rule sequence, so a shared
     * part's control can carry the very class a page's own copy of that
     * control carries (a skip link a page inlines and the generic header
     * repeats). Its rules stay with the route stylesheets, in their cascade
     * position, but a template rendering the part on a route without one of
     * those stylesheets (a product, an archive) has none of them. The part
     * needs a copy those routes see and the stylesheet's own routes do not.
     *
     * A stylesheet already enqueued everywhere, one enqueued on a route
     * without a stamped class, and an editor static-state capture (whose
     * rules must not widen past the routes its capture covered) keep their
     * current ownership.
     *
     * @param array<string,mixed> $asset
     * @param array<string,string> $routeClasses Stamped route class by page source path.
     * @return list<string>|null
     */
    private static function routeOwnedRulesGate(array $asset, array $routeClasses): ?array
    {
        if ('editor-static-state' === ($asset['source'] ?? null)) return null;
        return self::partialStylesheetRouteClasses($asset, $routeClasses);
    }

    /**
     * A selector that cannot match on the given routes, at its own
     * specificity: the root route gate gains `:not()` inside `:where()`.
     *
     * @param list<string> $routeClasses
     */
    private static function gatedAwayFromRoutes(string $selector, array $routeClasses): ?string
    {
        if (array() === $routeClasses) return null;
        $not = ':not(.' . implode(',.', $routeClasses) . ')';
        if (str_starts_with($selector, ':where(:root')) {
            $depth = 0;
            $length = strlen($selector);
            for ($offset = strlen(':where'); $offset < $length; ++$offset) {
                $character = $selector[$offset];
                if ('\\' === $character || '"' === $character || "'" === $character) return null;
                if ('(' === $character) ++$depth;
                elseif (')' === $character && 0 === --$depth) break;
                elseif (',' === $character && 1 === $depth) return null;
            }
            return $offset < $length ? substr($selector, 0, $offset) . $not . substr($selector, $offset) : null;
        }
        if (preg_match('/^(?::root|html)(?![\w-])/i', $selector, $root)) return $root[0] . ':where(' . $not . ')' . substr($selector, strlen($root[0]));
        return ':where(:root' . $not . ') ' . $selector;
    }

    /**
     * The selectors of a part's root blocks: the anchor, else the classes.
     *
     * @return list<string>
     */
    private static function detachedPartRoots(string $markup): array
    {
        $roots = array();
        foreach (self::partRootBlocks($markup) as $root) {
            $anchor = (string) ($root['attrs']['anchor'] ?? '');
            $tokens = preg_split('/\s+/', trim((string) ($root['attrs']['className'] ?? ''))) ?: array();
            if ('' !== $anchor) $roots[] = '#' . CssIdent::escape($anchor);
            elseif ('' !== ($tokens[0] ?? '')) $roots[] = '.' . implode('.', array_map(array(CssIdent::class, 'escape'), $tokens));
        }
        return $roots;
    }

    /**
     * What the shared parts carry: generated and authored hooks, the routes
     * each hook and control renders on, detached roots and the ancestor
     * context they were hoisted out of.
     *
     * @param array<int,array<string,mixed>> $parts
     * @param array<string,string> $routeClasses Stamped route class by page source path.
     * @return array<string,mixed>
     */
    private static function chromeEvidence(array $parts, array $routeClasses): array
    {
        $classes = array();
        $controlRoutes = array();
        $inlineControlRoutes = array();
        $authored = array('class' => array(), 'id' => array());
        $context = array('class' => array(), 'id' => array());
        $detachedRoots = array();
        $stateRoutes = array();
        $inheritedContexts = array();
        $chromeElements = array();
        $hookRoutes = array('class' => array(), 'id' => array(), 'marker' => array());
        $detachedHooks = array('class' => array(), 'id' => array());
        $detachedMarkup = array();
        $hasSharedNavigation = false;
        foreach ($parts as $part) {
            // A one-page site's entry shell renders from its template too, out
            // of the wrappers that gave it its font and line height. Its own
            // rules already reach it from the page stylesheet every template
            // loads; only the text styles it inherited must follow it.
            if ('entry_shell' === ($part['placement']['kind'] ?? null) && is_array($part['ancestor_context'] ?? null)) {
                $roots = self::detachedPartRoots((string) ($part['canonical_block_markup'] ?? ''));
                if (array() !== $roots) {
                    $ancestors = self::selectorHooks((array) ($part['ancestor_context']['classes'] ?? array()), (array) ($part['ancestor_context']['ids'] ?? array()));
                    $inheritedContexts[] = array($ancestors, $roots, self::partStateRoutes($part['ancestor_context'], $routeClasses));
                }
                continue;
            }
            if (!in_array($part['placement']['kind'] ?? '', array('shared_shell', 'inline_shared_shell'), true)) continue;
            $markup = (string) ($part['canonical_block_markup'] ?? '');
            // A deduplicated control keeps the chosen capture's marker, but
            // renders on every route adopting the part, not just that capture.
            $sources = $part['placement']['source_paths'] ?? array_keys($part['provenance']['sources'] ?? array());
            preg_match_all('/\bblocks-engine-control-[a-f0-9]{12}-[0-9]+\b/', $markup, $controls);
            // A single-route inline part keeps its own ancestor styles, but
            // can carry a control whose rules move to shared chrome.
            if ('inline_shared_shell' === $part['placement']['kind'] && 1 === count($part['placement']['source_paths'] ?? array())) {
                $class = $routeClasses[reset($sources)] ?? null;
                if (null !== $class) foreach ($controls[0] as $control) $inlineControlRoutes[$control][$class] = true;
                continue;
            }
            foreach ($controls[0] as $control) {
                foreach ($sources as $source) {
                    if (isset($routeClasses[$source])) $controlRoutes[$control][$routeClasses[$source]] = true;
                }
            }
            $hasSharedNavigation = $hasSharedNavigation || 1 === preg_match('/<!--\s*wp:navigation(?:\s|\/|-->)/', $markup);
            // A source-tag marker names every element of its tag on every page
            // under any author CSS, not this chrome: a rule reaching it only
            // through such a marker (`p{…}` from one page's own stylesheet)
            // must stay where its stylesheet applies rather than become global.
            // Each page's own type rules already reach the chrome's elements.
            if (preg_match_all(self::GENERATED_CLASS_PATTERN, $markup, $matches)) foreach ($matches[0] as $class) if (!str_starts_with((string) EngineMarker::markerKind($class), 'source-')) $classes[$class] = true;
            // A device island's class is the gate its visibility CSS selects.
            // The part repeats the island around each variant, so that CSS
            // follows the part to every template rendering it.
            foreach (array(CaptureEvidence::DESKTOP_ONLY_CLASS, CaptureEvidence::MOBILE_ONLY_CLASS) as $class) if (1 === preg_match('/\bclass="(?:[^"]*\s)?' . preg_quote($class, '/') . '(?:\s[^"]*)?"/', $markup)) $classes[$class] = true;
            // Geometry carriers are content-addressed instance CSS, not document
            // markers. Structural shell dedupe can choose a different carrier
            // from the adopting page's capture; its rules must follow the part
            // just like generated attribute and semantic marker rules do.
            if (preg_match_all('/\bbe-inline-geometry-[a-f0-9]{16}(?:-[a-f0-9]{16})?\b/', $markup, $matches)) foreach ($matches[0] as $class) $classes[$class] = true;
            // A native navigation's toggle and overlay markers are content
            // addressed the same way: each route compiles its own copy of a
            // source-equal header, so the part carries one capture's marker
            // while the other routes' stylesheets style theirs. Its rules
            // follow the part, or adopting routes lose their collapsed menu.
            // So do the rules of a disclosure summary it carries.
            if (preg_match_all('/\bblocks-engine-(?:native-navigation-toggle|navigation-overlay|disclosure-summary)-[a-f0-9]{12}(?![\w-])/', $markup, $matches)) foreach ($matches[0] as $class) $classes[$class] = true;
            // The chrome's own authored hooks: rules written for them styled it
            // on every page, so they follow it into the shared part.
            foreach (self::authoredChromeElementHooks($markup) as $element) {
                $authored['class'] += $element['class'];
                $authored['id'] += $element['id'];
                $chromeElements[] = $element;
                foreach (array('class', 'id', 'marker') as $kind) foreach (array_keys($element[$kind]) as $name) foreach ($sources as $source) $hookRoutes[$kind][$name][(string) $source] = true;
            }
            $ancestors = self::selectorHooks((array) ($part['ancestor_context']['classes'] ?? array()), (array) ($part['ancestor_context']['ids'] ?? array()));
            $context['class'] += $ancestors['class'];
            $context['id'] += $ancestors['id'];
            $partStateRoutes = self::partStateRoutes((array) ($part['ancestor_context'] ?? array()), $routeClasses);
            foreach ($partStateRoutes as $class => $carriers) $stateRoutes[$class] = ($stateRoutes[$class] ?? array()) + $carriers;
            if ('shared_shell' === ($part['placement']['kind'] ?? null) && is_array($part['ancestor_context'] ?? null)) {
                $roots = self::detachedPartRoots($markup);
                foreach ($roots as $root) $detachedRoots[$root] = true;
                if (array() !== $roots) {
                    $inheritedContexts[] = array($ancestors, $roots, $partStateRoutes);
                    $detachedHooks = array_merge_recursive($detachedHooks, self::authoredChromeHooks($markup));
                    $detachedMarkup[] = array($roots, $markup);
                }
            }
        }
        foreach (array_intersect_key($inlineControlRoutes, $controlRoutes) as $control => $routes) $controlRoutes[$control] += $routes;
        return array(
            'classes' => $classes,
            'control_routes' => $controlRoutes,
            'authored' => $authored,
            'context' => $context,
            'detached_roots' => $detachedRoots,
            'state_routes' => $stateRoutes,
            'inherited_contexts' => $inheritedContexts,
            'chrome_elements' => $chromeElements,
            'hook_routes' => $hookRoutes,
            'detached_hooks' => $detachedHooks,
            'has_shared_navigation' => $hasSharedNavigation,
            'detached_markup' => $detachedMarkup,
        );
    }

    /**
     * Each detached part's root elements, the device document each sits in,
     * and the elements under them, indexed by subject key for
     * {@see matchingAncestorPositions()}.
     *
     * @param list<array{0:list<string>,1:string}> $detachedMarkup Roots and markup of each detached part.
     * @return list<array{declared:list<string>,roots:array<string,\DOMElement>,devices:array<string,string>,elements:list<array{0:\DOMElement,1:string}>,index:array<string,array<string,array<int,int>>>}>
     */
    private static function detachedPartElements(array $detachedMarkup): array
    {
        $result = array();
        foreach ($detachedMarkup as [$roots, $markup]) {
            $document = HtmlSerialization::parseDocument('<html><body>' . $markup . '</body></html>');
            $elements = array();
            foreach ($document->getElementsByTagName('body')->item(0)?->getElementsByTagName('*') ?? array() as $element) if ($element instanceof \DOMElement) $elements[] = array($element, '');
            $rootElements = $devices = array();
            foreach ($roots as $root) {
                $parsed = CssSelectorMatcher::parse($root);
                foreach ($elements as [$element]) {
                    if (!CssSelectorMatcher::matches($element, $parsed)['matches']) continue;
                    $rootElements[$root] = $element;
                    // The part repeats its root in each device document's copy.
                    for ($node = $element; $node instanceof \DOMElement && !isset($devices[$root]); $node = $node->parentNode) {
                        foreach (preg_split('/\s+/', trim($node->getAttribute('class'))) ?: array() as $class) {
                            $profile = CaptureEvidence::deviceDocumentProfile($class);
                            if (null !== $profile) $devices[$root] = $profile;
                        }
                    }
                    break;
                }
            }
            $result[] = array('declared' => $roots, 'roots' => $rootElements, 'devices' => $devices, 'elements' => $elements, 'index' => self::ancestorSubjectIndex($elements));
        }
        return $result;
    }

    /**
     * The detached roots enclosing an element the subject selects, in a part
     * rendered on its own. A compiler route gate (`:where(:root.be-rs-… *)`)
     * tests the document root, which encloses the part on every route it
     * gates, so it is not evidence against the part. A subject the matcher
     * cannot read reaches every root, as it did before. A root sitting in a
     * device document the scope does not name is never reached: the wrapper
     * arm requires the scope around it.
     *
     * @param list<string> $devices Device documents the rule is scoped to.
     * @param list<array{declared:list<string>,roots:array<string,\DOMElement>,devices:array<string,string>,elements:list<array{0:\DOMElement,1:string}>,index:array<string,array<string,array<int,int>>>}> $parts
     * @return list<string>
     */
    private static function detachedSubjectRoots(array $parts, ?string $subject, array $devices): array
    {
        $inScope = static fn (array $part, string $root): bool => !isset($part['devices'][$root]) || in_array($part['devices'][$root], $devices, true);
        $all = array();
        foreach ($parts as $part) foreach ($part['declared'] as $root) if ($inScope($part, $root)) $all[$root] = true;
        $all = array_keys($all);
        if (null === $subject) return $all;
        for ($offset = 0; false !== ($start = strpos($subject, ':where(:root', $offset));) {
            $close = self::closingParenthesis($subject, $start + strlen(':where('));
            if (null === $close) return $all;
            $subject = substr($subject, 0, $start) . substr($subject, $close + 1);
            $offset = $start;
        }
        $parsed = CssSelectorMatcher::parse(trim($subject));
        if (!$parsed['supported'] || str_contains(trim($subject), ':root')) return $all;
        $reached = array();
        foreach ($parts as $part) {
            foreach (self::matchingAncestorPositions($part['elements'], $part['index'], $parsed) as $position) {
                $root = false;
                for ($node = $part['elements'][$position][0]; false === $root && $node instanceof \DOMElement; $node = $node->parentNode) $root = array_search($node, $part['roots'], true);
                // An element outside every root found in the markup still
                // belongs to the part: name all of its roots.
                foreach (false === $root ? $part['declared'] : array((string) $root) as $name) if ($inScope($part, $name)) $reached[$name] = true;
            }
        }
        return array_keys($reached);
    }

    /**
     * Translate ancestor class carriers from source paths to stamped route classes.
     * A known state without a stamped carrier must remain an empty set.
     *
     * @param array<string,mixed> $ancestorContext
     * @param array<string,string> $routeClasses Stamped route class by page source path.
     * @return array<string,array<string,true>>
     */
    private static function partStateRoutes(array $ancestorContext, array $routeClasses): array
    {
        $states = array();
        foreach ((array) ($ancestorContext['route_classes'] ?? array()) as $class => $sources) {
            $states[(string) $class] = array();
            foreach ((array) $sources as $source) if (isset($routeClasses[$source])) $states[(string) $class][$routeClasses[$source]] = true;
        }
        return $states;
    }

    /**
     * Hooks whose rules stay on the route: hooks route content also uses,
     * hooks whose rules vary by route, hooks no lifted selector can name, and
     * every hook of a chrome element that carries one of those.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $pages
     * @param array{class:array<string,true>,id:array<string,true>} $authored
     * @param array{class:array<string,array<string,true>>,id:array<string,array<string,true>>,marker:array<string,array<string,true>>} $hookRoutes
     * @param list<array{class:array<string,true>,id:array<string,true>,marker:array<string,true>}> $chromeElements
     * @param array<string,true> $markers Generated classes the shared parts carry.
     * @return array{class:array<string,true>,id:array<string,true>,marker:array<string,true>}
     */
    private static function routeKeptHooks(array $assets, array $pages, array $authored, array $hookRoutes, array $chromeElements, array $markers = array(), ?array &$varyingMarkers = null): array
    {
        // Hooks that route content also uses belong to that content too; rules
        // for them stay with the route instead of becoming global chrome rules.
        // So are generated markers route content carries, such as an author
        // attribute selector lowered onto a marker class.
        $routeHooks = array('class' => array(), 'id' => array(), 'marker' => array());
        foreach ($pages as $page) {
            foreach (self::authoredChromeElementHooks(self::withoutLandmarks((string) ($page['canonical_block_markup'] ?? ''))) as $element) {
                foreach ($routeHooks as $kind => $names) $routeHooks[$kind] += $element[$kind];
            }
        }
        // A hook whose rules differ between the routes rendering its chrome
        // carries route state, such as where each route's own layout places
        // the part. One global rule cannot declare both, so it stays with the
        // route as well.
        $varying = self::routeVaryingChromeHooks($assets, $authored, $hookRoutes, $markers);
        $varyingMarkers = $varying['marker'];
        foreach ($varying as $kind => $names) $routeHooks[$kind] += $names;
        // Rules for a hook no lifted selector can name (an escaped class) stay
        // with the route as well.
        foreach ($authored as $kind => $names) {
            foreach (array_keys($names) as $name) {
                $only = array('class' => array(), 'id' => array());
                $only[$kind][$name] = true;
                if (!self::selectorTargetsAuthoredChrome(('id' === $kind ? '#' : '.') . CssIdent::escape((string) $name), $only, array('class' => array(), 'id' => array()))) $routeHooks[$kind][$name] = true;
            }
        }
        $routeContentMarkers = $routeHooks['marker'];
        // Keep each chrome element's rules in one stylesheet: an element with any
        // route-kept hook keeps all of its hooks on the route (to a fixed point).
        do {
            $grown = false;
            foreach ($chromeElements as $element) {
                if (array() === array_intersect_key($element['class'], $routeHooks['class']) && array() === array_intersect_key($element['id'], $routeHooks['id']) && array() === array_intersect_key($element['marker'], $routeHooks['marker'])) continue;
                foreach (array('class', 'id', 'marker') as $kind) {
                    if (array() === array_diff_key($element[$kind], $routeHooks[$kind])) continue;
                    $routeHooks[$kind] += $element[$kind];
                    $grown = true;
                }
            }
        } while ($grown);
        // A control's instance marker owns generated wrapper repairs, not the
        // authored utility hooks it happens to share with route content. Those
        // repairs must follow the chosen shared control onto adopting routes.
        // A marker actually carried by route content still keeps its ownership.
        foreach (array_keys($routeHooks['marker']) as $marker) {
            if (!isset($routeContentMarkers[$marker]) && 1 === preg_match('/^blocks-engine-control-[a-f0-9]{12}-[0-9]+$/', $marker)) unset($routeHooks['marker'][$marker]);
        }
        return $routeHooks;
    }

    /**
     * One copy of each stylesheet per occurrence media condition, so chrome
     * lifts under each condition its occurrences apply.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return list<array<string,mixed>>
     */
    private static function perMediaChromeAssets(array $assets): array
    {
        $chromeAssets = array();
        foreach ($assets as $asset) {
            $media = array();
            foreach ($asset['inline_references'] ?? array() as $reference) $media[(string) ($reference['source_media'] ?? $reference['media'] ?? '')] = true;
            if (count($media) > 1) {
                foreach (array_keys($media) as $condition) {
                    $copy = $asset;
                    $copy['media'] = $condition;
                    $copy['_inline_media_projection'] = array_key_exists('media', $asset) ? array($asset['media']) : array();
                    $chromeAssets[] = $copy;
                }
            } else {
                if (1 === count($media)) $asset['media'] = (string) array_key_first($media);
                $chromeAssets[] = $asset;
            }
        }
        return $chromeAssets;
    }

    /**
     * The rules a stylesheet lifts into shared chrome: selectors reaching the
     * parts, re-anchored, plus inherited declarations copied onto detached
     * roots. Null when nothing lifts or the stylesheet cannot be split.
     *
     * @param callable(string):bool $liftsToChrome
     * @param callable(string):string $reanchor
     * @param list<array{0:array<string,mixed>,1:list<string>,2:array<string,array<string,true>>}> $inheritedContexts
     * @param array<string,mixed> $classMatcher
     * @param (callable(?string,list<string>):list<string>)|null $subjectRoots Detached roots within the named device documents.
     * @param array<int,array<string,true>> $inPlace Arms re-anchored in the route slice instead.
     * @param array<string,true>|null $readProperties Custom properties anything the site ships reads (every one when null).
     */
    private static function sharedChromeRules(string $css, callable $liftsToChrome, callable $reanchor, array $inheritedContexts, ?array $liveElementMarkers, array $classMatcher, ?callable $liftsGated, ?callable $subjectRoots, array $inPlace, ?array $readProperties = null): ?string
    {
        $matched = false;
        $unparseable = false;
        $position = 0;
        $shared = (new CssStylesheetTransformer())->transformStyleRules(
            $css,
            static function (string $prelude, string $body) use ($liftsToChrome, $reanchor, $inheritedContexts, $liveElementMarkers, $classMatcher, $liftsGated, $subjectRoots, $inPlace, $readProperties, &$matched, &$unparseable, &$position): string {
                $stay = $inPlace[$position++] ?? array();
                $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
                if (null === $selectors) {
                    $unparseable = true;
                    return '';
                }
                $selectors = self::chromeArms($selectors, $liftsToChrome);
                $gated = array();
                if (null !== $liftsGated) {
                    foreach ($selectors as $selector) {
                        if (!$liftsToChrome($selector) && null !== ($lifted = $liftsGated($selector))) $gated[] = $lifted;
                    }
                }
                if (array() !== $gated) $matched = true;
                $gated = array() === $gated ? '' : implode(',', $gated) . '{' . $body . '}';
                $inherited = '';
                $declarations = \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer::declarations($body, array(
                    '--*', 'color', 'font', 'font-family', 'font-size', 'font-style', 'font-weight', 'font-variant', 'font-stretch',
                    'font-feature-settings', 'font-variation-settings', 'font-kerning', 'direction', 'hyphens', 'letter-spacing',
                    'line-height', 'tab-size', 'text-align', 'text-indent', 'text-shadow', 'text-transform',
                    'visibility', 'white-space', 'word-spacing', 'writing-mode',
                ));
                // A custom property nothing reads computes nothing on the
                // part; the ancestor's own rule still carries it on the route.
                if (null !== $readProperties) {
                    $declarations = array_values(array_filter($declarations, static fn (array $declaration): bool => !str_starts_with($declaration['name'], '--') || isset($readProperties[$declaration['name']])));
                }
                if (array() !== $declarations) {
                    $subjects = array();
                    foreach ($inheritedContexts as [$ancestorHooks, $roots, $partStateRoutes]) foreach ($selectors as $selector) {
                        $subject = self::reanchoredDetachedContextSelector(trim($selector), $ancestorHooks, $roots, true, $partStateRoutes, $subjectRoots, $parts);
                        if ('' !== $subject) $subjects[$subject] = $parts;
                    }
                    if (array() !== $subjects) {
                        $inherited = implode(',', self::mergedInheritedSubjects($subjects)) . '{' . implode(';', array_map(static fn(array $declaration): string => $declaration['name'] . ':' . $declaration['value'], $declarations)) . '}';
                        $matched = true;
                    }
                }
                $kept = array_values(array_filter($selectors, static fn (string $arm): bool => !isset($stay[$arm]) && $liftsToChrome($arm)));
                if (array() === $kept) return $inherited . $gated;
                // A grouped selector lifts only the alternatives the parts carry.
                $kept = array_values(array_filter(array_map(static fn (string $selector): ?string => self::generatedAlternatives($selector, $classMatcher, true), $kept), 'is_string'));
                if (array() === $kept) return $inherited . $gated;
                if (null !== $liveElementMarkers) {
                    $kept = array_values(array_filter(array_map(static fn (string $selector): ?string => DeadElementMarkers::withoutDead($selector, $liveElementMarkers), $kept), 'is_string'));
                    // Every selector named only replaced elements: the rule matches nothing.
                    if (array() === $kept) return $inherited . $gated;
                }
                $matched = true;
                return $inherited . implode(',', array_map($reanchor, $kept)) . '{' . $body . '}' . $gated;
            }
        );
        return $matched && !$unparseable ? $shared : null;
    }

    /**
     * The custom properties anything inside a detached part can read: every
     * `var()` name in the site's stylesheets (dead rules and fallbacks
     * included), and every name the part markup, a script or another reader
     * (theme.json, runtime records) spells out. Null when a stylesheet reads
     * an escaped name this scan cannot spell.
     *
     * Only what is copied onto a part wrapper for inheritance is filtered by
     * it, never an authored rule: the ancestor's own rule still declares every
     * property where it remains, so a script that assembles names at run time
     * still finds them there.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $parts
     * @param list<string> $readers
     * @return array<string,true>|null
     */
    private static function readCustomProperties(array $assets, array $parts, array $readers): ?array
    {
        $read = array();
        $mentions = static function (string $text) use (&$read): void {
            if (preg_match_all('/--[\w-]+/', $text, $names)) foreach ($names[0] as $name) $read[$name] = true;
        };
        foreach ($assets as $asset) {
            $content = $asset['content'] ?? null;
            if (!empty($asset['binary']) || !is_string($content) || '' === $content) continue;
            if ('css' !== ($asset['kind'] ?? null)) {
                $mentions($content);
                continue;
            }
            if (preg_match('/(?:var|style)\(\s*--[\w-]*\\\\/', $content)) return null;
            if (preg_match_all('/(?:var|style)\(\s*(--[\w-]+)/', $content, $names)) foreach ($names[1] as $name) $read[$name] = true;
        }
        foreach ($parts as $part) $mentions((string) ($part['canonical_block_markup'] ?? ''));
        foreach ($readers as $text) $mentions($text);
        return $read;
    }

    /**
     * Inherited-declaration subjects with one arm per ancestor weight. Each
     * subject is `:is(<ancestor>,:where(<wrappers>))`; the wrapper arm adds no
     * weight, so subjects behind the same gate whose ancestors weigh the same
     * match the same elements at the same specificity as one
     * `:is(<ancestors>,:where(<every wrapper>))`. Each wrapper names its part
     * roots' hooks in one `:has(> :is(…))` instead of one arm per hook, root
     * and ancestor (a device-document capture names each root four ways).
     *
     * @param array<string,array{gate:string,ancestor:string,state:string,scope:string,hooks:list<string>}|null> $subjects
     * @return list<string>
     */
    private static function mergedInheritedSubjects(array $subjects): array
    {
        $groups = array();
        $result = array();
        foreach ($subjects as $subject => $parts) {
            if (null === $parts) {
                $result[(string) $subject] = (string) $subject;
                continue;
            }
            $parsed = CssSelectorMatcher::parse($parts['ancestor']);
            $weight = ($parsed['supported'] ?? false) ? implode(',', CssSelectorMatcher::specificityCounts($parsed)) : "\1" . $parts['ancestor'];
            $key = $parts['gate'] . "\0" . $weight;
            if (!isset($groups[$key])) {
                $groups[$key] = array('gate' => $parts['gate'], 'ancestors' => array(), 'wrappers' => array());
                $result["\0" . $key] = $key;
            }
            $groups[$key]['ancestors'][$parts['ancestor']] = true;
            $wrapper = $parts['state'] . "\0" . $parts['scope'];
            $groups[$key]['wrappers'][$wrapper] ??= array('state' => $parts['state'], 'scope' => $parts['scope'], 'hooks' => array());
            foreach ($parts['hooks'] as $hook) $groups[$key]['wrappers'][$wrapper]['hooks'][$hook] = true;
        }
        foreach ($result as $slot => $value) {
            if (!str_starts_with((string) $slot, "\0")) continue;
            $group = $groups[$value];
            $arms = array();
            foreach ($group['wrappers'] as $wrapper) {
                $hooks = array_keys($wrapper['hooks']);
                $has = self::partWrapper($hooks);
                // The scope element itself or anything inside it, naming the
                // hook list once: `:is(S,S *)` is `S` or `S *`.
                $item = ('' === $wrapper['scope'] ? '' : ':is(' . $wrapper['scope'] . ',' . $wrapper['scope'] . ' *)') . $has;
                $arms[] = '' === $wrapper['state'] ? $item : $wrapper['state'] . ' ' . $item;
            }
            $result[$slot] = $group['gate'] . ':is(' . implode(',', array_keys($group['ancestors'])) . ',:where(' . implode(',', $arms) . '))';
        }
        return array_values($result);
    }

    /**
     * A selector list with each factored `:is()` arm list split back out where
     * it groups chrome with route content (`#frame :is(.page-root,.footer-row)`,
     * as compaction writes a per-page theme rule naming both). The lists hold
     * equal-weight compounds, so each arm keeps its specificity, and the chrome
     * arm can follow the part the way an unfactored arm would. A list with one
     * generated chrome arm targets chrome as a whole, but its other arms can
     * still be route content's (`:is(.copy:not(…),.generated-subject)`): lifted
     * along, they would override the route's later rules for that content.
     *
     * @param list<string> $selectors
     * @param callable(string):bool $targets
     * @return list<string>
     */
    private static function chromeArms(array $selectors, callable $targets): array
    {
        $result = array();
        foreach ($selectors as $selector) {
            $arms = CssSelectorListCompactor::factoredArms($selector);
            $chrome = count($arms) > 1 ? count(array_filter($arms, $targets)) : 0;
            if ($chrome > 0 && ($chrome < count($arms) || !$targets($selector))) array_push($result, ...$arms);
            else $result[] = $selector;
        }
        return $result;
    }

    /** Drop top-level keyframes already delivered by the shared slice. */
    private static function withoutSharedKeyframes(string $route, string $shared): string
    {
        // Definition rules survive style-rule projection. The global slice
        // already carries these exact keyframes, so do not enqueue them twice.
        $definitions = array();
        // Only top-level definitions are interchangeable across the slices;
        // conditionally scoped definitions retain their original contracts.
        $tree = new \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree($shared);
        if (!$tree->wellFormed) return $route;
        foreach ($tree->rules() as $rule) {
            $text = trim(substr($shared, $rule['start'], $rule['end'] - $rule['start'] + 1));
            if (preg_match('/^@(?:-[a-z]+-)?keyframes\s/i', $text)) $definitions[$text] = true;
        }
        $tree = new \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTree($route);
        if (!$tree->wellFormed) return $route;
        $removals = array();
        foreach ($tree->rules() as $rule) {
            $text = trim(substr($route, $rule['start'], $rule['end'] - $rule['start'] + 1));
            if (isset($definitions[$text])) $removals[] = $rule;
        }
        foreach (array_reverse($removals) as $rule) $route = substr_replace($route, '', $rule['start'], $rule['end'] - $rule['start'] + 1);
        return $route;
    }

    /**
     * The stylesheet without the alternatives lifted into shared chrome.
     *
     * @param callable(string):bool $targetsChrome
     * @param callable(string):bool $liftsToChrome
     * @param array<string,mixed> $classMatcher
     * @param array<int,array<string,true>> $inPlace
     * @param callable(string):string $reanchor
     */
    private static function routeRules(string $css, callable $targetsChrome, callable $liftsToChrome, array $classMatcher, array $inPlace, callable $reanchor, bool $split): string
    {
        $position = 0;
        return (new CssStylesheetTransformer())->transformStyleRules(
            $css,
            static function (string $prelude, string $body) use ($targetsChrome, $liftsToChrome, $classMatcher, $inPlace, $reanchor, $split, &$position): ?string {
                $stay = $inPlace[$position++] ?? array();
                if (!$split && !$stay) return null;
                $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
                if (null === $selectors) return $prelude . '{' . $body . '}';
                $kept = array();
                // Use the same factored arms as the shared slice when
                // re-anchoring in place; otherwise keep the normal route split.
                $selectors = self::chromeArms($selectors, $stay ? $liftsToChrome : $targetsChrome);
                foreach ($selectors as $selector) {
                    if (isset($stay[$selector])) {
                        $kept[] = $reanchor($selector);
                        continue;
                    }
                    foreach ($stay ? self::chromeArms(array($selector), $targetsChrome) : array($selector) as $arm) {
                        if (!$split || !$targetsChrome($arm)) $kept[] = $arm;
                        elseif (null !== ($route = self::generatedAlternatives($arm, $classMatcher, false))) $kept[] = $route;
                    }
                }
                return array() === $kept ? '' : implode(',', $kept) . '{' . $body . '}';
            }
        );
    }

    /**
     * Keep a detached copy at its source rule if it could cross a later
     * route declaration. Its re-anchored selector still reaches the part,
     * and the original ancestor arm still reaches in-content chrome. Use
     * property overlap as a conservative test: a later selector may name
     * the same element by an entirely different (including minted) class.
     *
     * @param callable(string):bool $liftsToChrome
     * @param callable(string):bool $targetsChrome
     * @param array<string,mixed> $classMatcher
     * @return array<int,array<string,true>>
     */
    private static function inPlaceDetachedCopies(string $css, callable $liftsToChrome, callable $targetsChrome, array $classMatcher): array
    {
        $rules = array();
        // Walk exactly the rules the two slice writers see, even when the
        // stylesheet contains a malformed selector the visitor would skip.
        (new CssStylesheetTransformer())->transformStyleRules($css, static function (string $prelude, string $body) use (&$rules, $liftsToChrome, $targetsChrome, $classMatcher): ?string {
            $copies = array();
            $selectors = CssStylesheetTransformer::splitSelectorList($prelude);
            $stays = null === $selectors;
            foreach (self::chromeArms($selectors ?? array(), $targetsChrome) as $arm) {
                if (!$targetsChrome($arm) || null !== self::generatedAlternatives($arm, $classMatcher, false)) $stays = true;
            }
            foreach (self::chromeArms($selectors ?? array(), $liftsToChrome) as $arm) {
                if ($liftsToChrome($arm) && !$targetsChrome($arm)) $copies[$arm] = true;
            }
            $rules[] = array($copies, $stays || $copies ? self::propertyNames($body) : array());
            return null;
        });
        $later = $inPlace = array();
        foreach (array_reverse($rules, true) as $position => [$copies, $properties]) {
            if ($copies && self::propertiesOverlap($properties, $later)) $inPlace[$position] = $copies;
            $later += $properties;
        }
        return $inPlace;
    }

    /**
     * The global shared-chrome asset holding $shared, addressed by its enqueue
     * contract and content. Editor static-state rules stay gated to the routes
     * their capture covered.
     *
     * @param array<string,mixed> $asset
     * @param array<string,string> $routeClasses Stamped route class by page source path.
     * @return array<string,mixed>
     */
    private static function sharedChromeAsset(array $asset, string $shared, string $contract, array $routeClasses): array
    {
        $sharedAsset = $asset;
        // Address the target by what is enqueued, not only the text: the same
        // rules under another media condition, target or capture device are another asset.
        $sharedAsset['path'] = 'assets/css/shared-chrome-' . substr(hash('sha256', $contract . "\0" . $shared), 0, 16) . '.css';
        $sharedAsset['target_path'] = $sharedAsset['path'];
        $sharedAsset['source_path'] = (string) ($asset['source_path'] ?? $asset['path'] ?? '') . '.shared-chrome';
        // Relative url() references still resolve against the stylesheet the
        // rules were projected from, not the synthetic shared-chrome identity.
        $sharedAsset['reference_origin'] = (string) ($asset['source_path'] ?? $asset['path'] ?? '');
        // Static capture-device projections freeze source ancestry, unlike
        // live navigation state that WordPress supplies on every route.
        // Lifting those page-owned editor rules must not widen their scope.
        $scopeClasses = array();
        $global = false;
        foreach ($asset['scopes'] ?? array() as $scope) {
            if ('global' === ($scope['kind'] ?? null)) $global = true;
            $source = $scope['source_path'] ?? '';
            if (isset($routeClasses[$source])) $scopeClasses[$routeClasses[$source]] = true;
        }
        if ('editor-static-state' === ($asset['source'] ?? null) && !$global && $scopeClasses) {
            $gate = ':where(:root:is(.' . implode(',.', array_keys($scopeClasses)) . '))';
            $shared = (new CssStylesheetTransformer())->transformStyleRules($shared, static function (string $prelude, string $body) use ($gate): string {
                $arms = CssStylesheetTransformer::splitSelectorList($prelude) ?? array($prelude);
                return implode(',', array_map(static fn(string $arm): string => !self::routeGated($arm) && preg_match('/\\[\\s*(?:' . preg_quote(EngineMarker::DEVICE_SCOPE_ATTRIBUTE, '/') . '|' . preg_quote(CaptureEvidence::DEVICE_DOCUMENT, '/') . ')\\b/i', $arm) ? $gate . ' ' . $arm : $arm, $arms)) . '{' . $body . '}';
            });
            $sharedAsset['path'] = $sharedAsset['target_path'] = 'assets/css/shared-chrome-' . substr(hash('sha256', $contract . "\0" . $shared), 0, 16) . '.css';
        }
        $sharedAsset = CompiledAssets::withRewrittenTextContent($sharedAsset, $shared);
        $sharedAsset['scopes'] = array(array('kind' => 'global'));
        // Global chrome is not an occurrence of the stylesheet it was lifted
        // from; PageStylesheets::place() gives it a slot on every
        // route, next to whichever contributing stylesheet that route applies.
        unset($sharedAsset['inline_references'], $sharedAsset['stylesheet_instances'], $sharedAsset['stylesheet_parent'], $sharedAsset['stylesheet_inline_order']);
        $sharedAsset['_stylesheet_projection_origins'] = array(self::stylesheetProjectionOrigin($asset));
        return $sharedAsset;
    }

    /**
     * Finds an emitted shared-chrome asset that can absorb the new slice
     * without changing its cascade order or reference origin, and whether the
     * slice goes before that asset's rules rather than after them.
     *
     * @param array<int,array<string,mixed>> $projected
     * @param array<int,string> $emittedShared
     * @param array<string,mixed> $sharedAsset
     * @return array{0:int,1:bool}|null
     */
    private static function consolidationIndex(array $projected, array $emittedShared, array $sharedAsset, string $contract, ?AssetReferenceCanonicalizer $references): ?array
    {
        $shared = (string) $sharedAsset['content'];
        foreach ($emittedShared as $index => $emittedContract) {
            $existing = $projected[$index];
            if ($emittedContract !== $contract
                || !self::sharedChromeOriginsAgree($shared, (string) $existing['reference_origin'], (string) $sharedAsset['reference_origin'], $references)) continue;
            $prepend = self::consolidationPlacement($projected, $existing, $shared, $sharedAsset['_stylesheet_projection_origins'][0]);
            if (null !== $prepend) return array($index, $prepend);
        }
        return null;
    }

    /**
     * Where folding $shared, lifted from $origin, into the shared asset
     * $existing keeps every document's cascade order: true before the
     * emitted slices, false after them, null when no position does.
     *
     * The folded slice must keep its order against the emitted slices it
     * competes with. Appended, it follows them, as it does on a document that
     * loads its source after theirs; a document that loads its source first,
     * such as a page stylesheet ahead of a shared header stylesheet, needs it
     * before them, or its rules override the ones they lost to. A slice that
     * loads before the emitted slices on one document and after them on
     * another fits neither.
     *
     * A consolidated asset also loads once per condition, after the last of
     * its source stylesheets a document applies. On a document applying both
     * sources, a route rule loaded between them would then load before the
     * earlier slice instead of after it, and lose to it on equal specificity
     * although it won by source order, so that folding fits no position.
     *
     * Rules compete when they declare a common property (a shorthand and its
     * longhands overlap).
     *
     * @param array<int,array<string,mixed>> $projected
     * @param array<string,mixed> $existing
     * @param array{source_path:string,scopes:array<int,array<string,mixed>>} $origin
     */
    private static function consolidationPlacement(array $projected, array $existing, string $shared, array $origin): ?bool
    {
        $sources = array_flip(array_column($existing['_stylesheet_projection_origins'] ?? array(), 'source_path'));
        $positions = array();
        $routeSheets = array();
        foreach ($projected as $index => $asset) {
            if ('css' !== ($asset['kind'] ?? null)) continue;
            $source = (string) ($asset['source_path'] ?? '');
            $side = $source === $origin['source_path'] ? 'new' : (isset($sources[$source]) ? 'emitted' : null);
            $rules = is_string($asset['content'] ?? null) && '' !== trim($asset['content']) && StylesheetActivation::active($asset);
            foreach ($asset['stylesheet_instances'] ?? array() as $instance) {
                $document = (string) ($instance['source_path'] ?? '');
                $order = (int) ($instance['order'] ?? 0);
                if (null !== $side) $positions[$document][$side][] = $order;
                if ($rules) $routeSheets[$document][$order] = $index;
            }
        }
        $lifted = null;
        $declared = array();
        $before = $after = false;
        foreach ($positions as $document => $sides) {
            if (!isset($sides['new'], $sides['emitted'])) continue;
            $before = $before || min($sides['new']) < max($sides['emitted']);
            $after = $after || max($sides['new']) > min($sides['emitted']);
            $all = array_merge($sides['new'], $sides['emitted']);
            $first = min($all);
            $last = max($all);
            foreach ($routeSheets[$document] ?? array() as $order => $index) {
                if ($order <= $first || $order > $last) continue;
                $lifted ??= self::declaredProperties((string) $existing['content'] . "\n" . $shared);
                $declared[$index] ??= self::declaredProperties((string) $projected[$index]['content']);
                if (self::propertiesOverlap($declared[$index], $lifted)) return null;
            }
        }
        if (!$before || !self::propertiesOverlap(self::declaredProperties($shared), self::declaredProperties((string) $existing['content']))) return false;
        return $after ? null : true;
    }

    /** @return array<string,true> Property names the stylesheet's style rules declare. */
    private static function declaredProperties(string $css): array
    {
        $properties = array();
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body) use (&$properties): void {
            $properties += self::propertyNames($body);
        });
        return $properties;
    }

    /** @return array<string,true> */
    private static function propertyNames(string $body): array
    {
        return array_fill_keys(array_column(CssRuleAnalyzer::declarationList($body), 'name'), true);
    }

    /** @param array<string,true> $first @param array<string,true> $second */
    private static function propertiesOverlap(array $first, array $second): bool
    {
        if (!$first || !$second) return false;
        if (isset($first['all']) || isset($second['all']) || array_intersect_key($first, $second)) return true;
        foreach (array_keys($first) as $property) foreach (array_keys($second) as $other) {
            if (str_starts_with($property, $other . '-') || str_starts_with($other, $property . '-')) return true;
        }
        return false;
    }

    /**
     * The resource whose instances position a projection lifted out of $asset:
     * the asset itself, or the stylesheet a projected page slice joins. The
     * slice's scopes still bound which documents apply it.
     *
     * @param array<string,mixed> $asset
     * @return array{source_path:string,scopes:array<int,array<string,mixed>>}
     */
    private static function stylesheetProjectionOrigin(array $asset): array
    {
        return array('source_path' => (string) ($asset['stylesheet_parent'] ?? $asset['source_path'] ?? ''), 'scopes' => is_array($asset['scopes'] ?? null) ? $asset['scopes'] : array(array('kind' => 'global')));
    }

    private static function sharedChromeContract(array $asset): string
    {
        $devices = array();
        foreach ($asset['stylesheet_instances'] ?? array() as $instance) {
            foreach (PageStylesheets::deviceAttributes($instance) as $attribute => $value) {
                if (is_string($value)) $devices[$attribute . "\0" . $value] = true;
            }
        }
        $devices = array_keys($devices);
        sort($devices, SORT_STRING);
        return (string) ($asset['media'] ?? '') . "\0" . (string) ($asset['stylesheet_target'] ?? 'both') . "\0" . ('engine-support' === ($asset['source'] ?? '') ? 'engine' : 'author') . "\0" . implode("\0", $devices);
    }

    private static function sharedChromeOriginsAgree(string $css, string $origin, string $other, ?AssetReferenceCanonicalizer $references): bool
    {
        if ($origin === $other || self::stylesheetDirectory($origin) === self::stylesheetDirectory($other)) return true;
        foreach (self::originSensitiveReferences($css) as $reference) {
            $left = $references?->reference($reference, $origin);
            $right = $references?->reference($reference, $other);
            if ($left !== $right) return false;
            if (null === $left && ArtifactPath::resolveRelativePath($reference, $origin) !== ArtifactPath::resolveRelativePath($reference, $other)) return false;
        }
        return true;
    }

    private static function stylesheetDirectory(string $path): string
    {
        $directory = str_replace('\\', '/', ArtifactPath::directory($path));
        return in_array($directory, array('.', '/', ''), true) ? '' : $directory;
    }

    /** @return array<int,string> */
    private static function originSensitiveReferences(string $css): array
    {
        $references = array();
        $collect = static function (string $reference) use (&$references): void {
            $reference = trim($reference);
            if ('' === $reference || 1 === preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|#|\?|/)~i', $reference)) return;
            $references[] = $reference;
        };
        CssUrlRewriter::rewrite($css, static function (string $reference) use ($collect): string {
            $collect($reference);
            return $reference;
        });
        if (preg_match_all('/' . \Automattic\BlocksEngine\PhpTransformer\Css\CssImport::PREFIX . '(?:url\(\s*)?(?:"([^"]*)"|\'([^\']*)\'|([^\s\)"\';]+))/i', \Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner::withoutComments($css), $matches, PREG_SET_ORDER)) foreach ($matches as $match) $collect((string) (($match[1] ?? '') ?: ($match[2] ?? '') ?: ($match[3] ?? '')));
        return $references;
    }
}
