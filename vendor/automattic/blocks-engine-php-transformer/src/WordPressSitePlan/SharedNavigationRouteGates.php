<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/**
 * Route gates of the author rules projected onto a shared part's navigation.
 *
 * A shared part keeps the generated navigation markers of the capture it was
 * chosen from, and rules naming those markers are gated to the routes whose
 * own compile produced them. Another route rendering the part renders the
 * markers too, but never compiled them, so no gate names it.
 *
 * Such a route takes the chosen capture's side of every gate on a rule naming
 * a marker it did not compile: it gains the rules that capture had and loses
 * the ones only other routes had, so it gets one consistent set. A route that
 * compiled the marker itself, in its chrome or its content, keeps its gates.
 */
final class SharedNavigationRouteGates
{
    private const MARKER = '/(?<![\w-])blocks-engine-(?:native-)?navigation-[\w-]+/';
    private const GATE = '/(?<![\w\\\\-]):root((?:\.be-r(?![\w\\\\-])|\.be-rs?-[0-9a-f]+(?![\w\\\\-])|:(?:is|where|not)\(\.be-rs?-[0-9a-f]+(?:,\.be-rs?-[0-9a-f]+)*\))+)/';

    /** @var array<string,array<string,string>> Capture route by adopting route, by marker. */
    private array $adopted = array();
    /** @var array<string,array<string,true>> Root classes by route class. */
    private array $roots = array();
    /** @var array<string,list<string>> Route-set members by set class. */
    private array $sets = array();
    /** @var array<string,true> Set classes this pass added. */
    private array $added = array();
    /** @var array<string,?string> Rewritten gate by adopting routes and gate. */
    private array $gates = array();
    /** @var array<string,string> Excluded class by the routes needing a copy. */
    private array $exclusions = array();

    /**
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $rootDocuments
     */
    public function __construct(array $parts, array $pages, array $rootDocuments = array())
    {
        $partMarkers = array();
        foreach ($parts as $index => $part) {
            if (!in_array($part['placement']['kind'] ?? '', array('shared_shell', 'inline_shared_shell'), true)) continue;
            $markers = self::markers((string) ($part['canonical_block_markup'] ?? ''));
            if (array() !== $markers) $partMarkers[$index] = $markers;
        }
        if (array() === $partMarkers) return;
        foreach (array_merge($pages, $rootDocuments) as $document) {
            $route = DocumentRootContext::stampedRouteClass($document);
            if (null === $route) continue;
            $this->roots[$route] ??= array();
            foreach (preg_split('/\s+/', (string) $document['document_metadata']['root_attributes']['class'], -1, PREG_SPLIT_NO_EMPTY) ?: array() as $class) {
                $this->roots[$route][$class] = true;
                if (str_starts_with($class, 'be-rs-')) $this->sets[$class][$route] = $route;
            }
        }
        foreach ($this->sets as &$members) {
            $members = array_values($members);
            sort($members);
        }
        unset($members);
        // What each route compiled: its source markup, read before its chrome
        // moved to the part, and whatever it still carries.
        $compiled = $routes = array();
        foreach ($pages as $page) {
            $route = DocumentRootContext::stampedRouteClass($page);
            if (null === $route || !is_string($page['_projected_source_block_markup'] ?? null)) continue;
            $routes[(string) $page['source_path']] = $route;
            $compiled[$route] = self::markers($page['_projected_source_block_markup']) + self::markers((string) ($page['canonical_block_markup'] ?? ''));
        }
        foreach ($partMarkers as $index => $markers) {
            $sources = $parts[$index]['placement']['source_paths'] ?? array_keys($parts[$index]['provenance']['sources'] ?? array());
            $adopters = array_values(array_intersect_key($routes, array_fill_keys($sources, true)));
            // The capture the part was chosen from compiled all its markers.
            $capture = null;
            $most = 0;
            foreach ($adopters as $route) {
                $carried = count(array_intersect_key($markers, $compiled[$route]));
                if ($carried <= $most) continue;
                $most = $carried;
                $capture = $route;
            }
            if (null === $capture) continue;
            foreach (array_keys(array_intersect_key($markers, $compiled[$capture])) as $marker) {
                foreach ($adopters as $route) if (!isset($compiled[$route][$marker])) $this->adopted[$marker][$route] ??= $capture;
            }
        }
    }

    /**
     * The stylesheets with each gate on a shared navigation marker resolved.
     *
     * @param array<int,array<string,mixed>> $assets
     * @return array<int,array<string,mixed>>
     */
    public function stylesheets(array $assets): array
    {
        if (array() !== $this->adopted) foreach ($assets as $index => $asset) {
            // An editor capture's rules must not widen past the routes it covered.
            if ('css' !== ($asset['kind'] ?? null) || 'editor-static-state' === ($asset['source'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $css = $this->stylesheet($asset['content']);
            if ($css !== $asset['content']) $assets[$index] = CompiledAssets::withRewrittenTextContent($asset, $css);
        }
        return $assets;
    }

    /**
     * The documents with membership of the route sets the gates introduced.
     *
     * @param array<int,array<string,mixed>> $documents
     * @return array<int,array<string,mixed>>
     */
    public function documents(array $documents): array
    {
        $sets = array_intersect_key($this->sets, $this->added);
        if (array() !== $sets) foreach ($documents as $index => $document) {
            if (null !== DocumentRootContext::stampedRouteClass($document)) $documents[$index]['document_metadata'] = DocumentRootContext::withRouteSets($document['document_metadata'], $sets);
        }
        return $documents;
    }

    /**
     * The class a shared copy of this rule must exclude, when the rule stays
     * in a stylesheet the capture loads but some adopting routes do not. Null
     * when no route needs such a copy. The class names every other route.
     *
     * @param list<string> $loading Route classes loading the stylesheet.
     */
    public function copyExclusion(string $selector, array $loading): ?string
    {
        if (array() === array_intersect_key(self::markers($selector), $this->adopted)) return null;
        $loading = array_fill_keys($loading, true);
        $needing = array_filter($this->adoptedBy(CssSelectorCompoundInspector::positiveSelector($selector)), static fn(string $capture, string $route): bool => isset($loading[$capture]) && !isset($loading[$route]), ARRAY_FILTER_USE_BOTH);
        if (array() === $needing) return null;
        ksort($needing);
        return $this->exclusions[implode(' ', array_keys($needing))] ??= $this->routeSet(array_keys(array_diff_key($this->roots, $needing)));
    }

    /** @return array<string,true> */
    private static function markers(string $markup): array
    {
        return preg_match_all(self::MARKER, $markup, $matches) ? array_fill_keys($matches[0], true) : array();
    }

    private function stylesheet(string $css): string
    {
        if (!str_contains($css, '.be-r') || array() === array_intersect_key(self::markers($css), $this->adopted)) return $css;
        return (new CssStylesheetTransformer())->transformStyleRules($css, function (string $prelude, string $body): string {
            $unchanged = $prelude . '{' . $body . '}';
            if (!str_contains($prelude, '.be-r') || array() === array_intersect_key(self::markers($prelude), $this->adopted)) return $unchanged;
            $arms = CssStylesheetTransformer::splitSelectorList(CssSelectorListCompactor::expand($prelude));
            if (null === $arms) return $unchanged;
            $rewritten = array();
            foreach ($arms as $arm) if (null !== ($projected = $this->arm($arm))) $rewritten[] = $projected;
            if ($rewritten === $arms) return $unchanged;
            return array() === $rewritten ? '' : implode(',', array_unique($rewritten)) . '{' . $body . '}';
        });
    }

    /** The arm with its route gates taken from the capture on adopting routes; null when no route is left. */
    private function arm(string $arm): ?string
    {
        if (!str_contains($arm, '.be-r')) return $arm;
        $adopted = $this->adoptedBy(CssSelectorCompoundInspector::positiveSelector($arm));
        if (array() === $adopted) return $arm;
        ksort($adopted);
        $key = serialize($adopted);
        $dead = false;
        $projected = preg_replace_callback(self::GATE, function (array $match) use ($adopted, $key, &$dead): string {
            $cached = $key . "\0" . $match[0];
            if (!array_key_exists($cached, $this->gates)) $this->gates[$cached] = $this->gate($match[0], $adopted);
            if (null === $this->gates[$cached]) $dead = true;
            return $this->gates[$cached] ?? $match[0];
        }, $arm) ?? $arm;
        return $dead ? null : $projected;
    }

    /**
     * Routes rendering a marker the selector needs without having compiled
     * it. A list of alternatives needs one of them, so only a route that
     * compiled none counts.
     *
     * @return array<string,string> Capture route by adopting route.
     */
    private function adoptedBy(string $selector): array
    {
        $adopted = array();
        $alternatives = null;
        // A marker is an alternative when any parenthesis around it lists several.
        preg_match_all('/[(]|[)]|\.(blocks-engine-(?:native-)?navigation-[\w-]+)|,/', $selector, $tokens, PREG_SET_ORDER);
        $groups = array(0);
        $lists = array();
        $next = 0;
        $found = array();
        foreach ($tokens as $token) {
            if ('(' === $token[0]) $groups[] = ++$next;
            elseif (')' === $token[0]) array_pop($groups);
            elseif (',' === $token[0]) $lists[(int) end($groups)] = true;
            elseif (isset($this->adopted[$token[1]])) $found[] = array($token[1], $groups);
        }
        foreach ($found as [$marker, $enclosing]) {
            $routes = $this->adopted[$marker];
            if (array() === array_intersect_key($lists, array_fill_keys($enclosing, true))) $adopted += $routes;
            else $alternatives = null === $alternatives ? $routes : array_intersect_key($alternatives, $routes);
        }
        return $adopted + ($alternatives ?? array());
    }

    /**
     * The gate matching each adopting route exactly when it matches the
     * capture that route adopted, and every other route as before. Documents
     * outside the plan render the part with the capture's markers too, so a
     * gate the capture passes is written as the routes it leaves out, and any
     * other as the routes it names.
     *
     * @param array<string,string> $adopted
     */
    private function gate(string $gate, array $adopted): ?string
    {
        $included = $excluded = array();
        $changed = $open = false;
        foreach ($this->roots as $route => $classes) {
            $capture = $adopted[$route] ?? null;
            $own = self::passes($gate, $classes);
            $passes = null === $capture ? $own : self::passes($gate, $this->roots[$capture]);
            $changed = $changed || $own !== $passes;
            $open = $open || (null !== $capture && $passes);
            if ($passes) $included[] = $route;
            else $excluded[] = $route;
        }
        if (!$changed) return $gate;
        if ($open) return array() === $excluded ? ':root' : ':root:not(.' . $this->routeSet($excluded) . ')';
        return array() === $included ? null : ':root' . (1 === count($included) ? ':is(.' . $included[0] . ')' : '.' . $this->routeSet($included));
    }

    /** @param array<string,true> $classes */
    private static function passes(string $gate, array $classes): bool
    {
        preg_match_all('/:(?:is|where|not)\([^()]*\)|\.be-rs?-[0-9a-f]+|\.be-r(?![\w-])/', $gate, $tests);
        foreach ($tests[0] as $test) {
            preg_match_all('/\.(be-r[0-9a-z-]*)/', $test, $named);
            if (str_starts_with($test, ':not(') === (array() !== array_intersect_key(array_fill_keys($named[1], true), $classes))) return false;
        }
        return true;
    }

    /** @param list<string> $routes */
    private function routeSet(array $routes): string
    {
        if (1 === count($routes)) return $routes[0];
        $known = $this->sets;
        $class = DocumentRootContext::routeSetClass($routes, $this->sets);
        if (!isset($known[$class])) $this->added[$class] = true;
        return $class;
    }
}
