<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/**
 * Route frames that differ only by a route's own identity.
 *
 * Some builders give every page's container a page-unique id (and classes
 * derived from it: `q5ych`, `q5ych-container`), and that container also
 * wraps the site header and footer. Each route's frame is then byte-distinct,
 * so each route got its own template although every route shares one layout.
 *
 * An anchor in a route's frame that no other route, no part and no element
 * of the route's own content names is that route's identity. Frames equal
 * once those identities and attribute hooks (which follow an attribute one
 * route's frame matched) are set aside are one layout: every member takes the
 * first member's identifiers, so their templates share one file. Each
 * stylesheet selector that named a member's identifier then names the shared
 * one, gated to the routes that carried it (`:where(:root:is(.be-r-…) *)`,
 * zero-weight), so every route keeps exactly the rules it matched before.
 * The first member's own selectors exclude the other members, and still
 * match where no route class exists, as a page made later in WordPress.
 * The shared frame carries every member's hooks; a hook's selectors are
 * gated off the members that lacked it. The entry route keeps its frame.
 */
final class RouteFrameIdentities
{
    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*(?:-[A-Za-z0-9_]+)*$/';

    /**
     * @param array<int,array<string,mixed>> $frames Route frames keyed by page index (opening, closing, content).
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $parts
     * @return array{frames:array<int,array<string,mixed>>,aliases:list<array{renames:array<string,string>,gate:string}>}
     */
    public static function shared(array $frames, array $pages, array $parts): array
    {
        if (count($frames) < 2) return array('frames' => $frames, 'aliases' => array());
        $layouts = array();
        $identities = array();
        foreach ($frames as $index => $frame) {
            // The entry route keeps its own frame: it owns the entry template.
            if (!empty($pages[$index]['entrypoint'])) continue;
            $routeClass = DocumentRootContext::stampedRouteClass($pages[$index] ?? array());
            if (null === $routeClass) continue;
            $chrome = (string) $frame['opening'] . "\0" . (string) $frame['closing'];
            // The route's own content may mention its identity (a runtime
            // path such as `q5ych/Containerq5ych/…`), but no element there
            // may carry it as a class or id a renamed selector would lose.
            preg_match_all('/(?:\sclass|\sid)="([^"]*)"|"(?:className|anchor)":"([^"\\\\]*)"/', (string) ($frame['content'] ?? ''), $tokens);
            $elsewhere = implode(' ', array_merge($tokens[1], $tokens[2]));
            foreach ($pages as $other => $page) if ($other !== $index) $elsewhere .= "\0" . (string) ($page['canonical_block_markup'] ?? '');
            foreach ($parts as $part) $elsewhere .= "\0" . (string) ($part['canonical_block_markup'] ?? '');
            $own = array();
            preg_match_all('/"anchor":"([^"\\\\]+)"/', $chrome, $anchors);
            foreach (array_unique($anchors[1]) as $anchor) {
                if (1 !== preg_match(self::IDENTIFIER, $anchor) || 1 === preg_match(self::segment($anchor), $elsewhere)) continue;
                $own[] = $anchor;
            }
            if (array() === $own) continue;
            // Identities pair by the order the frame names them in.
            $placeholders = array();
            foreach ($own as $position => $anchor) $placeholders[$anchor] = "\x01" . $position . "\x01";
            $hooks = array();
            foreach (array('opening', 'closing') as $side) $hooks[$side] = self::hooks(self::renamed((string) $frame[$side], $placeholders));
            $layouts[RouteShellVariants::frameIdentity(array('opening' => $hooks['opening']['bare'], 'closing' => $hooks['closing']['bare']))][] = $index;
            $identities[$index] = array('anchors' => $own, 'route_class' => $routeClass, 'hooks' => $hooks, 'placeholders' => $placeholders);
        }
        $aliases = array();
        foreach ($layouts as $members) {
            if (count($members) < 2) continue;
            $merged = self::mergedHooks($members, $identities, $frames, $parts);
            if (null === $merged) continue;
            $canonical = array_keys($identities[$members[0]]['placeholders']);
            $restore = array_combine(array_values($identities[$members[0]]['placeholders']), $canonical);
            $others = array();
            foreach ($members as $position => $index) {
                foreach (array('opening', 'closing') as $side) $frames[$index][$side] = strtr($merged['frame'][$side], $restore);
                if (0 === $position) continue;
                $aliases[] = array('renames' => array_combine(array_keys($identities[$index]['placeholders']), $canonical), 'gate' => ':where(:root:is(.' . $identities[$index]['route_class'] . ') *)');
                $others[] = '.' . $identities[$index]['route_class'];
            }
            $aliases[] = array('renames' => array_combine($canonical, $canonical), 'gate' => ':where(:root:not(' . implode(',', $others) . ') *)');
            foreach ($merged['lacking'] as $hook => $routeClasses) $aliases[] = array('renames' => array($hook => $hook), 'gate' => ':where(:root:not(.' . implode(',.', $routeClasses) . ') *)');
        }
        return array('frames' => $frames, 'aliases' => $aliases);
    }

    /**
     * Point every selector that names an aliased identifier at the shared
     * one, gated to the routes that carried it.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param list<array{renames:array<string,string>,gate:string}> $aliases
     * @return array<int,array<string,mixed>>
     */
    public static function stylesheets(array $assets, array $aliases): array
    {
        if (array() === $aliases) return $assets;
        $needles = array();
        foreach ($aliases as $alias) foreach (array_keys($alias['renames']) as $identity) $needles[] = (string) $identity;
        $transformer = new CssStylesheetTransformer();
        foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
            $content = $asset['content'];
            $named = false;
            foreach ($needles as $needle) if (str_contains($content, $needle)) { $named = true; break; }
            if (!$named) continue;
            $asset['content'] = $transformer->transform($content, static function (string $prelude) use ($aliases): string {
                return (string) preg_replace_callback('/([#.])(-?[A-Za-z_][A-Za-z0-9_-]*)(?![A-Za-z0-9_\\\\-])/', static function (array $match) use ($aliases): string {
                    foreach ($aliases as $alias) foreach ($alias['renames'] as $identity => $shared) {
                        if (1 !== preg_match(self::segment((string) $identity), $match[2])) continue;
                        return $match[1] . self::renamed($match[2], array((string) $identity => (string) $shared)) . $alias['gate'];
                    }
                    return $match[0];
                }, self::withoutAttributeSelectors($prelude, $aliases) ?? '') ?: $prelude;
            });
        }
        unset($asset);
        return $assets;
    }

    private const HOOK = '/ (blocks-engine-attribute-[0-9a-f]+-[0-9]+)(?=[\s"])|(?<=")(blocks-engine-attribute-[0-9a-f]+-[0-9]+) (?=\S)/';

    /**
     * A frame without its attribute-hook classes, and where each stood.
     *
     * An attribute hook stands for an attribute selector one route's frame
     * matched; it varies by route although the layout does not.
     *
     * @return array{bare:string,at:array<int,array<string,string>>}
     */
    private static function hooks(string $markup): array
    {
        $at = array();
        $removed = 0;
        $bare = (string) preg_replace_callback(self::HOOK, static function (array $match) use (&$at, &$removed): string {
            $hook = '' !== ($match[1][0] ?? '') ? $match[1][0] : $match[2][0];
            $at[$match[0][1] - $removed][$hook] ??= $match[0][0];
            $removed += strlen($match[0][0]);
            return '';
        }, $markup, -1, $replaced, PREG_OFFSET_CAPTURE);
        return array('bare' => $bare, 'at' => $at);
    }

    /**
     * One frame carrying every member's attribute hooks, and the routes each
     * hook was missing from. A hook joins routes that lacked it only when no
     * element there or in a shared part carries it, so gating its selectors
     * away from those routes changes nothing they render; otherwise null.
     *
     * @param list<int> $members
     * @param array<int,array<string,mixed>> $identities
     * @param array<int,array<string,mixed>> $frames
     * @param array<int,array<string,mixed>> $parts
     * @return array{frame:array{opening:string,closing:string},lacking:array<string,list<string>>}|null
     */
    private static function mergedHooks(array $members, array $identities, array $frames, array $parts): ?array
    {
        $frame = array();
        $carriers = array();
        foreach (array('opening', 'closing') as $side) {
            $bare = $identities[$members[0]]['hooks'][$side]['bare'];
            $at = array();
            foreach ($members as $index) {
                if ($identities[$index]['hooks'][$side]['bare'] !== $bare) return null;
                foreach ($identities[$index]['hooks'][$side]['at'] as $offset => $hooks) foreach ($hooks as $hook => $raw) {
                    $at[$offset][$hook] ??= $raw;
                    $carriers[$hook][$index] = true;
                }
            }
            krsort($at);
            foreach ($at as $offset => $hooks) {
                $run = '';
                foreach ($hooks as $raw) $run .= ' ' === $raw[0] ? $raw : ' ' . rtrim($raw);
                if (0 < $offset && '"' === $bare[$offset - 1]) $run = ltrim($run) . ' ';
                $bare = substr($bare, 0, $offset) . $run . substr($bare, $offset);
            }
            $frame[$side] = $bare;
        }
        $lacking = array();
        $shared = implode("\0", array_map(static fn(array $part): string => (string) ($part['canonical_block_markup'] ?? ''), $parts));
        foreach ($carriers as $hook => $carrying) {
            $missing = array_values(array_diff($members, array_keys($carrying)));
            if (array() === $missing) continue;
            if (1 === preg_match(self::segment($hook), $shared)) return null;
            foreach ($missing as $index) {
                if (1 === preg_match(self::segment($hook), (string) ($frames[$index]['content'] ?? ''))) return null;
                $lacking[$hook][] = $identities[$index]['route_class'];
            }
        }
        return array('frame' => $frame, 'lacking' => $lacking);
    }

    /** An identifier as a whole hyphen-delimited segment of a token. */
    private static function segment(string $identity): string
    {
        return '/(?<![A-Za-z0-9_])' . preg_quote($identity, '/') . '(?![A-Za-z0-9_])/';
    }

    /** @param array<string,string> $renames */
    private static function renamed(string $markup, array $renames): string
    {
        // Longest first, so an identity is never replaced inside a longer one.
        uksort($renames, static fn(string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));
        foreach ($renames as $from => $to) if ($from !== $to) $markup = (string) preg_replace(self::segment($from), str_replace(array('\\', '$'), array('\\\\', '\\$'), $to), $markup);
        return $markup;
    }

    /**
     * A prelude naming an aliased identifier inside an attribute selector or
     * a string is left as written (null), rather than half-renamed.
     *
     * @param list<array{renames:array<string,string>,gate:string}> $aliases
     */
    private static function withoutAttributeSelectors(string $prelude, array $aliases): ?string
    {
        if (!str_contains($prelude, '[') && !str_contains($prelude, '"') && !str_contains($prelude, "'")) return $prelude;
        $quoted = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\[[^\]]*\]/s', '', $prelude);
        foreach ($aliases as $alias) foreach (array_keys($alias['renames']) as $identity) {
            if (preg_match_all(self::segment((string) $identity), $prelude) !== preg_match_all(self::segment((string) $identity), $quoted)) return null;
        }
        return $prelude;
    }
}
