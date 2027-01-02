<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/**
 * Whether the marker an attribute-ancestry rule gives its id-carrying matches
 * can stand in for their ids.
 *
 * Lowering does not always keep an element's id and classes together: a
 * button's anchor sits on one of two wrappers, a provider plugin prints a
 * form control's id at runtime, a menu item keeps its classes but not its id.
 * The emitted markup shows where each one went, so it decides. The marker
 * replaces the ids of one group of matches when every element carrying it in
 * that group is an element the ids reach; the matches it cannot stand in for
 * keep their own arm.
 */
final class IdSubjectMarkers
{
    /**
     * Groups an arm can tell apart by a class of the element, most specific
     * first. An arm for one group names or excludes these classes only when
     * the marker also occurs in another.
     */
    private const GROUPS = array(
        'navigation' => array( 'wp-block-navigation', 'wp-block-navigation-item' ),
        'control'    => array( 'blocks-engine-role-control' ),
        'image'      => array( 'wp-block-image' ),
    );
    private const PLAIN = 'plain';

    /** @var list<string> Group of each emitted element with an id or an engine class. */
    private array $groups = array();
    /** @var array<string, list<int>> */
    private array $byId = array();
    /** @var array<string, list<int>> */
    private array $byClass = array();
    /** @var array<int, string> The editor anchor class an emitted element carries. */
    private array $anchorClasses = array();
    /** @var array<string, true> Markers a block attribute names on an element the markup does not show. */
    private array $unlocated = array();

    public function __construct(string $markup)
    {
        // Markers a block comment names, until its saved HTML shows them.
        $pending = array();
        $attributes = array();
        $settle = function () use (&$pending, &$attributes): void {
            if ( array() === $pending ) return;
            $classes = self::tokens($attributes['className'] ?? null);
            foreach ( array_diff(array_keys($pending), $classes) as $marker ) $this->unlocated[$marker] = true;
            if ( array() !== array_intersect(array_keys($pending), $classes) ) {
                $this->add(is_string($attributes['anchor'] ?? null) ? $attributes['anchor'] : '', $classes, $attributes['navigation'] ? 'navigation' : null);
            }
            $pending = array();
        };
        preg_match_all('/<!--.*?-->|<[a-zA-Z](?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>/s', $markup, $pieces);
        foreach ( $pieces[0] as $piece ) {
            if ( str_starts_with($piece, '<!--') ) {
                $settle();
                if ( str_contains($piece, 'blocks-engine-attribute-') ) {
                    $pending = array_fill_keys(array_filter(EngineMarker::all($piece), static fn (string $marker): bool => 'attribute' === EngineMarker::markerKind($marker)), true);
                    $attributes = (BlockAttributes::decodeComment(substr($piece, 4, -3)) ?? array())
                        + array( 'navigation' => 1 === preg_match('/^<!--\s*wp:navigation/', $piece) );
                }
                continue;
            }
            if ( ! str_contains($piece, 'id=') && ! str_contains($piece, 'blocks-engine-') ) continue;
            $classes = self::tokens(HtmlTagScanner::attribute($piece, 'class'));
            $this->add(HtmlTagScanner::attribute($piece, 'id'), $classes);
            foreach ( $classes as $class ) unset($pending[$class]);
        }
        $settle();
    }

    /**
     * The class condition that replaces each match's own binding, by match
     * key; a match missing here keeps that binding.
     *
     * @param array<array-key, array{shape: string, id?: string, class?: string, scoped?: bool, namesakes?: int, repeated?: bool}> $matches
     *        Each match's arm shape and the hook its own binding names. A
     *        `scoped` id also names its editor anchor class, which copies in
     *        other document variants keep when their id is renamed. A hook id
     *        reaches `namesakes` other elements the rule's gate excludes. A
     *        `repeated` id reaches elements the rule does not match.
     * @return array<array-key, string>
     */
    public function conditions(string $marker, array $matches): array
    {
        $carriers = array_fill_keys($this->byClass[$marker] ?? array(), true);
        if ( array() === $carriers || isset($this->unlocated[$marker]) ) return array();
        $shapes = array();
        $groups = array();
        foreach ( $matches as $key => $match ) {
            $reached = isset($match['class'])
                ? ($this->byClass[$match['class']] ?? array())
                : array_values(array_unique(array_merge(
                    $this->byId[$match['id'] ?? ''] ?? array(),
                    ($match['scoped'] ?? false) ? ($this->byClass[EngineMarker::editorAnchorClass($match['id'] ?? '')] ?? array()) : array()
                )));
            $marked = array_values(array_filter($reached, static fn (int $element): bool => isset($carriers[$element])));
            foreach ( $marked as $element ) $shapes[$element][$match['shape']] = true;
            if ( array() !== $marked && count($reached) - count($marked) <= ($match['namesakes'] ?? 0) ) {
                $groups[$key] = array_unique(array_map(fn (int $element): string => $this->groups[$element], $marked));
            }
        }
        $occupied = array();
        $strays = array();
        foreach ( array_keys($carriers) as $element ) {
            $group = $this->groups[$element];
            $occupied[$group] = ($occupied[$group] ?? array()) + ($shapes[$element] ?? array());
            // A carrier no hook reaches: the paragraph around a link, which
            // takes the marker while the link keeps the id.
            if ( ! isset($shapes[$element]) ) $strays[$group][] = $element;
        }
        $conditions = array();
        $members = array();
        foreach ( $groups as $key => $own ) {
            if ( 1 !== count($own) || 'navigation' === $own[0] || array( $matches[$key]['shape'] ) !== array_keys($occupied[$own[0]]) ) continue;
            $members[$own[0]][] = $key;
        }
        foreach ( $members as $group => $keys ) {
            $excluded = $this->strayClasses($strays[$group] ?? array(), $shapes);
            if ( null === $excluded ) continue;
            // Each stray costs an exclusion, so few matches gain nothing, except
            // where an id would carry the rule to elements it does not match.
            $repeated = array() !== array_filter($keys, static fn (int|string $key): bool => $matches[$key]['repeated'] ?? false);
            if ( ! $repeated && count($keys) <= max(1, count($excluded)) ) continue;
            $condition = '.' . $marker . self::groupCondition($group, array_diff(array_keys($occupied), array( $group )))
                . (array() === $excluded ? '' : ':not(.' . implode(',.', $excluded) . ')');
            foreach ( $keys as $key ) $conditions[$key] = $condition;
        }
        return $conditions;
    }

    /**
     * The editor anchor classes that tell stray carriers apart, or null when
     * one has none of its own.
     *
     * @param list<int> $strays
     * @param array<int, array<string, true>> $reached Carriers a hook reaches.
     * @return list<string>|null
     */
    private function strayClasses(array $strays, array $reached): ?array
    {
        $classes = array();
        foreach ( $strays as $stray ) {
            $class = $this->anchorClasses[$stray] ?? '';
            if ( '' === $class || array() !== array_intersect_key(array_fill_keys($this->byClass[$class], true), $reached) ) return null;
            $classes[$class] = true;
        }
        return array_keys($classes);
    }

    /** @param array<int, string> $others */
    private static function groupCondition(string $group, array $others): string
    {
        if ( array() === $others ) return '';
        $condition = self::PLAIN === $group ? '' : '.' . self::GROUPS[$group][0];
        $excluded = array();
        foreach ( self::GROUPS as $name => $classes ) {
            if ( $name === $group ) break;
            if ( in_array($name, $others, true) ) array_push($excluded, ...$classes);
        }
        return $condition . (array() === $excluded ? '' : ':not(.' . implode(',.', $excluded) . ')');
    }

    /** @param list<string> $classes */
    private function add(string $id, array $classes, ?string $group = null): void
    {
        $element = count($this->groups);
        foreach ( self::GROUPS as $name => $members ) {
            if ( null === $group && array() !== array_intersect($members, $classes) ) $group = $name;
        }
        $this->groups[] = $group ?? self::PLAIN;
        if ( '' !== $id ) $this->byId[$id][] = $element;
        foreach ( $classes as $class ) {
            if ( ! str_starts_with($class, 'blocks-engine-') ) continue;
            $this->byClass[$class][] = $element;
            // A CSS class selector can spell this id without escapes.
            if ( 1 === preg_match('/^[a-z_][a-z0-9_-]*$/i', (string) EngineMarker::editorAnchorId($class)) ) $this->anchorClasses[$element] ??= $class;
        }
    }

    /** @return list<string> */
    private static function tokens(mixed $value): array
    {
        return is_string($value) ? array_values(array_unique(preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: array())) : array();
    }
}
