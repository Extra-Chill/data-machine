<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;

/**
 * Route frames that differ only by a route's own identity.
 *
 * Some builders give every page's container a page-unique id (and classes
 * derived from it: `q5ych`, `q5ych-container`), and that container also
 * wraps the site header and footer. Each route's frame is then byte-distinct,
 * so each route got its own template although every route shares one layout.
 *
 * An anchor in a route's frame that no other route, no part and no element
 * of the route's own content names is that route's identity. So is a class
 * built on the same route token as such an anchor (`backdrop_q5ych` beside
 * `#canvas_q5ych`), and the marker the engine gives a control in the frame
 * for the rules that route's stylesheets apply to it. An identifier a
 * script, a link or an id reference still names is kept, and so is that
 * route's template. Frames equal once those identities and attribute
 * hooks (which follow an attribute one route's frame matched) are set
 * aside are one layout: every member takes the
 * first member's identifiers, so their templates share one file. Each
 * stylesheet selector that named a member's identifier then names the shared
 * one, gated to the routes that carried it (`:where(:root:is(.be-r-…) *)`,
 * zero-weight), so every route keeps exactly the rules it matched before.
 * The first member's own selectors exclude the other members, and still
 * match where no route class exists, as a page made later in WordPress.
 * The shared frame carries every member's hooks; a hook's selectors are
 * gated off the members that lacked it. The entry route keeps its frame.
 *
 * Frames that stay apart can still repeat a painted box that differs only by
 * those identities, such as a page backdrop. withSharedBoxes() gives it one
 * route's identifiers in all of them, gated the same way, so
 * ThemeTemplates::shareFrameChrome() can store it once. An entry frame that
 * matches another one whole takes its identifiers too, never the reverse: a
 * page made later must not take the entry's look.
 */
final class RouteFrameIdentities
{
    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*(?:-[A-Za-z0-9_]+)*$/';

    /** A control's marker, which varies with the rules one route applies to it. */
    private const CONTROL = '/\bblocks-engine-control-[a-f0-9]{12}-[0-9]+\b/';

    /** A fragment link, or an attribute that lists element ids. */
    private const REFERENCE = '/#([A-Za-z_][A-Za-z0-9_-]*)|(?<![A-Za-z0-9_-])(?:for|form|list|headers|popovertarget|commandfor|aria-(?:activedescendant|controls|describedby|details|errormessage|flowto|labelledby|owns))"?[=:]"([^"\\\\]*)"/';

    /**
     * @param array<int,array<string,mixed>> $frames Route frames keyed by page index (opening, closing, content).
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $assets
     * @return array{frames:array<int,array<string,mixed>>,aliases:list<array{renames:array<string,string>,gate:string}>,boxes:array<string,string>}
     */
    public static function shared(array $frames, array $pages, array $parts, array $assets = array()): array
    {
        if (count($frames) < 2) return array('frames' => $frames, 'aliases' => array(), 'boxes' => array());
        $scripts = '';
        foreach ($assets as $asset) if ('js' === ($asset['kind'] ?? null)) $scripts .= "\0" . (string) ($asset['content'] ?? '');
        $layouts = array();
        $identities = array();
        $entries = array();
        foreach ($frames as $index => $frame) {
            $routeClass = DocumentRootContext::stampedRouteClass($pages[$index] ?? array());
            if (null === $routeClass) continue;
            $chrome = (string) $frame['opening'] . "\0" . (string) $frame['closing'];
            // The route's own content may mention its identity (a runtime
            // path such as `q5ych/Containerq5ych/…`), but no element there
            // may carry it as a class or id a renamed selector would lose.
            preg_match_all('/(?:\sclass|\sid)="([^"]*)"|"(?:className|anchor)":"([^"\\\\]*)"/', (string) ($frame['content'] ?? ''), $tokens);
            // Nor may it link to the identity or reference it by id.
            preg_match_all(self::REFERENCE, (string) ($frame['content'] ?? ''), $references);
            $others = '';
            foreach ($pages as $other => $page) if ($other !== $index) $others .= "\0" . (string) ($page['canonical_block_markup'] ?? '');
            foreach ($parts as $part) $others .= "\0" . (string) ($part['canonical_block_markup'] ?? '');
            $elsewhere = implode(' ', array_merge($tokens[1], $tokens[2], $references[1], $references[2])) . $others;
            $free = static fn(string $token): bool => 1 === preg_match(self::IDENTIFIER, $token) && 1 !== preg_match(self::segment($token), $elsewhere) && !self::scripted($token, $scripts);
            $own = array();
            preg_match_all('/"anchor":"([^"\\\\]+)"/', $chrome, $anchors);
            foreach (array_unique($anchors[1]) as $anchor) {
                if ($free($anchor)) $own[] = $anchor;
            }
            if (array() === $own) continue;
            foreach (self::routeClasses($chrome, $own, $others) as $class) if ($free($class)) $own[] = $class;
            preg_match_all(self::CONTROL, $chrome, $controls);
            foreach (array_unique($controls[0]) as $control) if ($free($control)) $own[] = $control;
            // Identities pair by the order the frame names them in.
            $placeholders = array();
            foreach ($own as $position => $anchor) $placeholders[$anchor] = "\x01" . $position . "\x01";
            $hooks = array();
            foreach (array('opening', 'closing') as $side) $hooks[$side] = self::hooks(self::renamed((string) $frame[$side], $placeholders));
            $identities[$index] = array('anchors' => $own, 'route_class' => $routeClass, 'hooks' => $hooks, 'placeholders' => $placeholders);
            // The entry route keeps its own frame: it owns the entry template.
            if (!empty($pages[$index]['entrypoint'])) {
                $entries[] = array($index);
                continue;
            }
            // Exactly what mergedHooks() can merge: a looser key lets one frame
            // that only looks alike keep every other member of its group apart.
            $layouts[hash('sha256', $hooks['opening']['bare'] . "\0" . $hooks['closing']['bare'])][] = $index;
        }
        $lacking = array();
        $units = array();
        foreach ($layouts as $members) {
            $merged = count($members) < 2 ? null : self::mergedHooks($members, $identities, $frames, $parts);
            if (null === $merged) {
                foreach ($members as $index) $units[] = array($index);
                continue;
            }
            $restore = array_flip($identities[$members[0]]['placeholders']);
            foreach ($members as $index) foreach (array('opening', 'closing') as $side) $frames[$index][$side] = strtr($merged['frame'][$side], $restore);
            foreach ($merged['lacking'] as $hook => $routeClasses) $lacking[] = array('renames' => array($hook => $hook), 'gate' => ':where(:root:not(.' . implode(',.', $routeClasses) . ') *)');
            $units[] = $members;
        }
        // The layout most routes share names the boxes the others repeat.
        usort($units, static fn(array $left, array $right): int => count($right) <=> count($left));
        $units = array_merge($units, $entries);
        $boxes = self::sharedBoxes($units, $identities, $frames);
        $aliases = array();
        $joined = array();
        foreach ($units as $members) {
            $canonical = array_keys($identities[$members[0]]['placeholders']);
            foreach ($members as $position => $index) {
                $renames = array_combine(array_keys($identities[$index]['placeholders']), array_map(static fn(string $name): string => $boxes[$name] ?? $name, $canonical));
                if (0 === $position) $renames = array_intersect_key($renames, $boxes);
                if (array() === $renames) continue;
                $aliases[] = array('renames' => $renames, 'gate' => ':where(:root:is(.' . $identities[$index]['route_class'] . ') *)');
                foreach ($renames as $name) $joined[$name][] = '.' . $identities[$index]['route_class'];
            }
        }
        $kept = array();
        foreach ($joined as $name => $routeClasses) $kept[':where(:root:not(' . implode(',', $routeClasses) . ') *)'][$name] = $name;
        foreach ($kept as $gate => $renames) $aliases[] = array('renames' => $renames, 'gate' => $gate);
        return array('frames' => $frames, 'aliases' => array_merge($aliases, $lacking), 'boxes' => $boxes);
    }

    /**
     * Frames and parts with the identifiers shared() chose for repeated boxes.
     *
     * Runs after templates are assigned and shells folded, which compare
     * frames: sharing a box moves no chrome and joins no routes.
     *
     * @template T of array<array-key,array<string,mixed>>
     * @param T $rows
     * @param array<string,string> $boxes
     * @return T
     */
    public static function withSharedBoxes(array $rows, array $boxes): array
    {
        if (array() === $boxes) return $rows;
        foreach ($rows as &$row) foreach (array('opening', 'closing', 'canonical_block_markup') as $field) {
            if (!is_string($row[$field] ?? null)) continue;
            $markup = self::renamed($row[$field], $boxes);
            if ($markup === $row[$field]) continue;
            $row[$field] = $markup;
            if (isset($row['content_hash'])) $row['content_hash'] = WordPressSitePlan::contentHash($markup);
        }
        unset($row);
        return $rows;
    }

    /**
     * The identifiers a layout gives up for those of an earlier layout whose
     * frame holds the same painted box, or is the same frame.
     *
     * @param list<list<int>> $units Page indexes by layout, the member that names it first.
     * @param array<int,array<string,mixed>> $identities
     * @param array<int,array<string,mixed>> $frames
     * @return array<string,string>
     */
    private static function sharedBoxes(array $units, array $identities, array $frames): array
    {
        $known = array();
        $renames = array();
        foreach ($units as $members) {
            $own = array();
            $found = array();
            $frame = $frames[$members[0]];
            $slot = strlen((string) $frame['opening']);
            $markup = $frame['opening'] . '<!-- wp:post-content /-->' . $frame['closing'];
            $boxes = array($markup);
            foreach (ShellCandidateDiscovery::blockNodes(new BlockMarkupIndex($markup)) as $node) {
                if ($node['offset'] <= $slot && $node['end'] > $slot) continue;
                $box = substr($markup, $node['offset'], $node['end'] - $node['offset']);
                if (str_contains($box, 'blocks-engine-empty-visual-group') && !str_contains($box, 'wp:template-part')) $boxes[] = $box;
            }
            foreach ($boxes as $box) {
                $names = array_values(array_filter(array_keys($identities[$members[0]]['placeholders']), static fn(string $name): bool => 1 === preg_match(self::segment($name), $box)));
                if (array() === $names) continue;
                $key = self::renamed($box, array_combine($names, array_map(static fn(int $position): string => "\x01" . $position . "\x01", array_keys($names))));
                $found[$key] = $names;
                // A box inside one already matched follows it, and one name
                // stands for one element in a frame.
                if (!isset($known[$key]) || array() !== array_intersect_key($own, array_flip($names)) || array() !== array_intersect($own, $known[$key])) continue;
                $own += array_combine($names, $known[$key]);
            }
            foreach ($found as $key => $names) $known[$key] ??= array_map(static fn(string $name): string => $own[$name] ?? $name, $names);
            $renames += $own;
        }
        return $renames;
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

    /**
     * Classes in a frame that carry the route token of one of its own
     * anchors: the `_` or `-` delimited piece no other route or part names.
     *
     * @param list<string> $anchors
     * @return list<string>
     */
    private static function routeClasses(string $chrome, array $anchors, string $others): array
    {
        $pieces = static fn(string $token): array => preg_split('/[_-]+/', $token, -1, PREG_SPLIT_NO_EMPTY) ?: array();
        $routeTokens = array();
        foreach ($anchors as $anchor) foreach ($pieces($anchor) as $piece) $routeTokens[$piece] ??= 1 !== preg_match('/(?<![A-Za-z0-9])' . preg_quote($piece, '/') . '(?![A-Za-z0-9])/', $others);
        $routeTokens = array_filter($routeTokens);
        preg_match_all('/"className":"([^"\\\\]*)"/', $chrome, $lists);
        $classes = array();
        foreach (array_unique(preg_split('/\s+/', implode(' ', $lists[1]), -1, PREG_SPLIT_NO_EMPTY) ?: array()) as $class) {
            if (array() === array_intersect_key($routeTokens, array_flip($pieces($class)))) continue;
            // A class that holds an anchor whole is renamed with it.
            foreach ($anchors as $anchor) if (1 === preg_match(self::segment($anchor), $class)) continue 2;
            $classes[] = $class;
        }
        return $classes;
    }

    /** Whether a script names an identifier as a string or in a selector. */
    private static function scripted(string $identity, string $scripts): bool
    {
        return str_contains($scripts, $identity) && 1 === preg_match('/["\'`#.\s]' . preg_quote($identity, '/') . '(?![A-Za-z0-9_-])/', $scripts);
    }

    /**
     * An identifier as a whole hyphen-delimited segment of a token. JSON inside
     * a block attribute escapes its quotes, so `\u0022` also starts a token.
     */
    private static function segment(string $identity): string
    {
        return '/(?:(?<![A-Za-z0-9_])|(?<=\\\\u[0-9a-f]{4}))' . preg_quote($identity, '/') . '(?![A-Za-z0-9_])/';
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
