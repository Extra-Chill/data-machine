<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

/**
 * Writes the specificity a projected arm carries at its smallest spelling.
 *
 * Projection raises an arm's weight one simple selector at a time: each extra
 * class is a `:not(.be-c-0)` (or a repeated real class), each extra type a
 * `:not(be-t-0)`, each id a `:not(#be-i-0)`, and an engine carrier it must not
 * weigh is wrapped in `:where()`. Every arm restates them, so a projected
 * framework sheet ships the same padding thousands of times
 * (`:not(.be-c-0):not(.be-c-0):not(.be-c-0)`).
 *
 * Shims are collision-allocated names no element carries, so a negation of
 * any compound of them matches every element, and `:not()` weighs as its
 * argument. Within one compound:
 *
 * - all shim negations fold into one, `:not(be-t-0#be-i-0.be-c-0.be-c-0)`;
 * - a compiled rule can pad its type and id weight with its own hashed class
 *   name (`.be-m-1f…:not(be-m-1f…)`), which no element has as its type or id:
 *   that is a shim too, written with the short shared name;
 * - a class the compound names twice is named once, its second weight folded
 *   in as a class shim;
 * - a class the compound requires outside `:where()` is not required again
 *   inside it;
 * - inside `:where()`, which weighs nothing, shims are dropped;
 * - adjacent weightless exclusions share one negated selector list;
 * - a shim beside a one-compound `:where()` is paid by a simple selector the
 *   `:where()` already requires, named outside it instead:
 *   `:where(.role.subject.x):not(.be-c-0)` is `.x:where(.role.subject)`.
 *   The compound requires the same simple selectors, so it matches the same
 *   elements, and the lifted selector weighs what the shim did.
 *
 * Arguments of `:is()`, `:not()` and `:where()` are compacted the same way:
 * each argument keeps its matches and weight, so the list keeps both. Every
 * arm therefore matches the same elements at the same specificity. A compound
 * this reading does not fully understand (escapes, strings, namespaces,
 * nesting) is kept byte for byte, and a rewrite is only taken when shorter.
 */
final class CssSpecificityShimCompactor
{
    private const ELEMENT_PSEUDOS = array('before', 'after', 'first-line', 'first-letter');
    /** Hashed engine classes that pad a rule's weight with their own name as a type or id. */
    private const HASHED_NAME = '(?:' . BoxTree::RULE_MATCH_CLASS_PREFIX . '|be-inline-geometry-)[0-9a-f][0-9a-f-]*';
    /** Shared shim names, per kind of weight. */
    private const SHIMS = array('type' => 'be-t-0', 'id' => 'be-i-0', 'class' => 'be-c-0');
    private const IDENT = '(?:-?[A-Za-z_]|--)[\w-]*';

    public static function stylesheet(string $css, bool $mixedArms = false): string
    {
        if (1 !== preg_match('/:not\([.#]?(?:' . EngineMarker::specificityPatternBody() . '|' . self::HASHED_NAME . ')\)|:where\(/', $css)) return $css;
        return (new CssStylesheetTransformer())->transform($css, static fn (string $prelude): string => self::selectorList($prelude, false, $mixedArms));
    }

    public static function selectorList(string $prelude, bool $weightless = false, bool $mixedArms = false): string
    {
        if (!$mixedArms && self::hasOpaqueSyntax($prelude)) return $prelude;
        $arms = CssStylesheetTransformer::splitSelectorList($prelude);
        if (null === $arms) return $prelude;
        $compacted = array();
        foreach ($arms as $arm) {
            // An escaped utility or a nested selector does not prevent other
            // arms of the same rule from shedding their specificity padding.
            // The list scanner already accounts for escaped commas and comments.
            if (!self::hasOpaqueSyntax($arm)) {
                // The copies of one sheet written per route repeat most arms.
                $arm = (string) CssRuleTreeCache::memo($weightless ? 'weightless-shims' : 'shims', $arm, static fn (): array => array(self::complex($arm, $weightless) ?? $arm))[0];
            }
            // Two arms the rewrite spells alike are one arm.
            if (!in_array($arm, $compacted, true)) $compacted[] = $arm;
        }
        $result = implode(',', $compacted);
        return strlen($result) < strlen($prelude) ? $result : $prelude;
    }

    private static function hasOpaqueSyntax(string $selector): bool
    {
        return str_contains($selector, '/*') || str_contains($selector, '\\') || str_contains($selector, '&');
    }

    /** One complex selector, or null when it is not read whole. */
    private static function complex(string $arm, bool $weightless): ?string
    {
        $output = '';
        $compound = '';
        $length = strlen($arm);
        for ($offset = 0; $offset < $length;) {
            $character = $arm[$offset];
            if ('(' === $character || '[' === $character) {
                $close = CssSyntaxScanner::matchingClose($arm, $offset);
                if (null === $close) return null;
                $compound .= substr($arm, $offset, $close - $offset + 1);
                $offset = $close + 1;
                continue;
            }
            if (CssSyntaxScanner::isCssWhitespace($character) || '>' === $character || '+' === $character || '~' === $character) {
                $combinator = '';
                while ($offset < $length && (CssSyntaxScanner::isCssWhitespace($arm[$offset]) || in_array($arm[$offset], array('>', '+', '~'), true))) $combinator .= $arm[$offset++];
                if ('' !== $compound) {
                    $compacted = self::compound($compound, $weightless);
                    if (null === $compacted) return null;
                    $output .= $compacted;
                    $compound = '';
                }
                $output .= $combinator;
                continue;
            }
            if ('"' === $character || "'" === $character || '|' === $character) return null;
            $run = 1 + strcspn($arm, "([ \t\n\r\f>+~\"'|", $offset + 1);
            $compound .= substr($arm, $offset, $run);
            $offset += $run;
        }
        if ('' !== $compound) {
            $compacted = self::compound($compound, $weightless);
            if (null === $compacted) return null;
            $output .= $compacted;
        }
        return $output;
    }

    /** One compound selector, or null when it is not read whole. */
    private static function compound(string $compound, bool $weightless): ?string
    {
        $pieces = self::pieces($compound);
        if (null === $pieces) return null;
        $shim = '/^(?:([.#]?)(' . EngineMarker::specificityPatternBody() . ')|(#?)' . self::HASHED_NAME . ')$/D';
        $shims = array('type' => array(), 'id' => array(), 'class' => array());
        $kept = array();
        $element = false;
        foreach ($pieces as $piece) {
            if ('element' === $piece['kind']) $element = true;
            if (!$element && 'pseudo' === $piece['kind'] && in_array($piece['name'], array('is', 'not', 'where'), true)) {
                if (!isset($piece['args'])) return null;
                if ('not' === $piece['name'] && 1 === preg_match($shim, $piece['args'], $match)) {
                    $kind = array('' => 'type', '#' => 'id', '.' => 'class')[$match[1] . ($match[3] ?? '')];
                    $shims[$kind][] = '' === $match[2] ? self::SHIMS[$kind] : $match[2];
                    continue;
                }
                $piece['args'] = self::selectorList($piece['args'], $weightless || 'where' === $piece['name']);
                $piece['text'] = ':' . $piece['name'] . '(' . $piece['args'] . ')';
            }
            $kept[] = $piece;
        }
        $pieces = $kept;
        if ($weightless) {
            $shims = array('type' => array(), 'id' => array(), 'class' => array());
            if (array() === $pieces) return $compound;
        }

        // Classes the compound requires outside any argument. A repeated one
        // is weight only: a `:where()` may pay it with a class of its own.
        $classes = $repeats = array();
        $kept = array();
        $element = false;
        foreach ($pieces as $piece) {
            if ('element' === $piece['kind']) $element = true;
            if (!$element && 'class' === $piece['kind']) {
                if (isset($classes[$piece['text']])) {
                    if (!$weightless) $repeats[] = $piece['text'];
                    continue;
                }
                $classes[$piece['text']] = true;
            }
            $kept[] = $piece;
        }
        $pieces = $kept;
        // Repeats come last, so they are paid first.
        array_push($shims['class'], ...$repeats);
        if (!$weightless) $pieces = self::withLiftedWeight($pieces, $shims, $classes);
        $pieces = self::withoutRestatedClasses($pieces, $classes);
        $repeats = array_filter($shims['class'], static fn (string $name): bool => str_starts_with($name, '.'));
        $shims['class'] = array_values(array_diff_key($shims['class'], $repeats));
        foreach ($repeats as $class) {
            $folded = array() !== array_merge(...array_values($shims));
            if (strlen($class) > strlen('.' . self::SHIMS['class']) + ($folded ? 0 : strlen(':not()'))) {
                $shims['class'][] = $shims['class'][0] ?? self::SHIMS['class'];
                continue;
            }
            $at = array_search($class, array_column($pieces, 'text'), true);
            array_splice($pieces, (int) $at, 0, array(array('kind' => 'class', 'text' => $class)));
        }
        $pieces = self::mergeExclusionGuards($pieces);

        if (array() === $pieces && array() === $shims['type'] && array() === $shims['id'] && array() === $shims['class']) return $compound;

        $head = $tail = '';
        $element = false;
        foreach ($pieces as $piece) {
            if ('element' === $piece['kind']) $element = true;
            if ('type' === $piece['kind']) $head = $piece['text'] . $head;
            elseif ($element) $tail .= $piece['text'];
            else $head .= $piece['text'];
        }
        $folded = array_shift($shims['type']) ?? '';
        foreach ($shims['id'] as $id) $folded .= '#' . $id;
        foreach ($shims['class'] as $class) $folded .= '.' . $class;
        if ('' !== $folded) $head .= ':not(' . $folded . ')';
        foreach ($shims['type'] as $type) $head .= ':not(' . $type . ')';
        $result = $head . $tail;
        return strlen($result) <= strlen($compound) ? $result : $compound;
    }

    /**
     * Two adjacent zero-specificity exclusions on one subject can share the
     * same selector list: not(A) and not(B) is not(A or B). Limit this to
     * class-led paths with no functional pseudos or namespace prefixes, so
     * combining the lists cannot change how invalid arguments are handled.
     * Do not alter selectors after a pseudo-element.
     *
     * @param list<array{kind: string, text: string, name?: string, args?: string}> $pieces
     * @return list<array{kind: string, text: string, name?: string, args?: string}>
     */
    private static function mergeExclusionGuards(array $pieces): array
    {
        $space = '[ \t\n\r\f]';
        $step = '(?:\.?' . self::IDENT . '|\*)';
        $path = '\.' . self::IDENT . '(?:(?:' . $space . '*[>+~]' . $space . '*|' . $space . '+)' . $step . ')*';
        $list = $path . '(?:,' . $space . '*' . $path . ')*';
        $guard = '%^:(?:where\(:not|not\(:where)\((' . $list . ')\)\)$%D';
        $lists = array();
        foreach ($pieces as $index => $piece) {
            if ('element' === $piece['kind']) break;
            if ('pseudo' === $piece['kind'] && preg_match($guard, $piece['text'], $match)) {
                $lists[$index] = $match[1];
            }
        }
        // Combine each run in place, leaving other simple selectors alone.
        foreach ($lists as $index => $list) {
            if (!isset($lists[$index + 1]) || isset($lists[$index - 1])) continue;
            $run = array($list);
            for ($next = $index + 1; isset($lists[$next]); ++$next) {
                $run[] = $lists[$next];
                unset($pieces[$next]);
            }
            $args = implode(',', array_unique($run));
            $pieces[$index] = array('kind' => 'pseudo', 'text' => ':not(:where(' . $args . '))', 'name' => 'not');
        }
        return array_values($pieces);
    }

    /**
     * A one-compound `:where()` weighs nothing, so a class in it that the
     * same compound also requires outside decides nothing:
     * `:where(.a.b).a` is `:where(.b).a`.
     *
     * @param list<array{kind: string, text: string, name?: string, args?: string}> $pieces
     * @param array<string,true> $classes
     * @return list<array{kind: string, text: string, name?: string, args?: string}>
     */
    private static function withoutRestatedClasses(array $pieces, array $classes): array
    {
        $result = array();
        $element = false;
        foreach ($pieces as $piece) {
            if ('element' === $piece['kind']) $element = true;
            $inner = !$element && 'pseudo' === $piece['kind'] && 'where' === $piece['name'] ? self::pieces(trim((string) $piece['args'])) : null;
            if (null !== $inner && !in_array('element', array_column($inner, 'kind'), true)) {
                $rest = array_filter($inner, static fn (array $simple): bool => 'class' !== $simple['kind'] || !isset($classes[$simple['text']]));
                if (array() === $rest && array() !== $inner) continue;
                if (count($rest) < count($inner)) {
                    $piece['args'] = implode('', array_column($rest, 'text'));
                    $piece['text'] = ':where(' . $piece['args'] . ')';
                }
            }
            $result[] = $piece;
        }
        return $result;
    }

    /**
     * Pays class and type shims with the classes and type a one-compound
     * `:where()` of the same compound requires: `:where(.a.b):not(.be-c-0)`
     * becomes `.b:where(.a)`, `:where(figure):not(be-t-0)` becomes `figure`.
     * A class the compound already names outside is not lifted (it would
     * weigh twice), nor a type beside another one.
     *
     * @param list<array{kind: string, text: string, name?: string, args?: string}> $pieces
     * @param array{type: list<string>, id: list<string>, class: list<string>} $shims
     * @param array<string,true> $classes
     * @return list<array{kind: string, text: string, name?: string, args?: string}>
     */
    private static function withLiftedWeight(array $pieces, array &$shims, array $classes): array
    {
        if (array() === $shims['class'] && array() === $shims['type']) return $pieces;
        $typed = isset($pieces[0]) && 'type' === $pieces[0]['kind'];
        $result = array();
        $element = false;
        foreach ($pieces as $piece) {
            if ('element' === $piece['kind']) $element = true;
            if ($element || 'pseudo' !== $piece['kind'] || 'where' !== $piece['name'] || (array() === $shims['class'] && (array() === $shims['type'] || $typed))) {
                $result[] = $piece;
                continue;
            }
            $inner = self::pieces(trim((string) $piece['args']));
            if (null === $inner || array() === $inner || in_array('element', array_column($inner, 'kind'), true)) {
                $result[] = $piece;
                continue;
            }
            // The last classes are lifted first: a carrier's own subject
            // class follows the role classes it is scoped by.
            $lift = array();
            foreach (array_reverse($inner, true) as $index => $simple) {
                if ('class' === $simple['kind'] && array() !== $shims['class'] && !isset($classes[$simple['text']])) {
                    array_pop($shims['class']);
                    $classes[$simple['text']] = true;
                    $lift[$index] = true;
                } elseif ('type' === $simple['kind'] && '*' !== $simple['text'] && !$typed && array() !== $shims['type']) {
                    array_pop($shims['type']);
                    $typed = true;
                    $lift[$index] = true;
                }
            }
            $lifted = array();
            $rest = array();
            foreach ($inner as $index => $simple) {
                if (isset($lift[$index])) $lifted[] = $simple;
                elseif ('type' !== $simple['kind'] || '*' !== $simple['text'] || array() === $lift) $rest[] = $simple;
            }
            if (array() === $lifted) {
                $result[] = $piece;
                continue;
            }
            foreach ($lifted as $simple) $result[] = $simple;
            if (array() !== $rest) {
                $args = implode('', array_column($rest, 'text'));
                $result[] = array('kind' => 'pseudo', 'text' => ':where(' . $args . ')', 'name' => 'where', 'args' => $args);
            }
        }
        return $result;
    }

    /**
     * Simple selectors of a compound, in order, or null when one is not read.
     *
     * @return list<array{kind: string, text: string, name?: string, args?: string}>|null
     */
    private static function pieces(string $compound): ?array
    {
        $pieces = array();
        $length = strlen($compound);
        $offset = 0;
        if (1 === preg_match('/\G(?:[A-Za-z][\w-]*|\*)/', $compound, $match, 0, $offset)) {
            $pieces[] = array('kind' => 'type', 'text' => $match[0]);
            $offset += strlen($match[0]);
        }
        while ($offset < $length) {
            $character = $compound[$offset];
            if ('.' === $character || '#' === $character) {
                if (1 !== preg_match('/\G[.#]' . self::IDENT . '/', $compound, $match, 0, $offset)) return null;
                $pieces[] = array('kind' => '.' === $character ? 'class' : 'id', 'text' => $match[0]);
                $offset += strlen($match[0]);
                continue;
            }
            if ('[' === $character) {
                $close = CssSyntaxScanner::matchingClose($compound, $offset);
                if (null === $close) return null;
                $pieces[] = array('kind' => 'attribute', 'text' => substr($compound, $offset, $close - $offset + 1));
                $offset = $close + 1;
                continue;
            }
            if (':' !== $character || 1 !== preg_match('/\G(::?)(' . self::IDENT . ')/', $compound, $match, 0, $offset)) return null;
            $name = strtolower($match[2]);
            $text = $match[0];
            $offset += strlen($match[0]);
            $args = null;
            if ($offset < $length && '(' === $compound[$offset]) {
                $close = CssSyntaxScanner::matchingClose($compound, $offset);
                if (null === $close) return null;
                $args = substr($compound, $offset + 1, $close - $offset - 1);
                $text .= '(' . $args . ')';
                $offset = $close + 1;
            }
            $element = '::' === $match[1] || (null === $args && in_array($name, self::ELEMENT_PSEUDOS, true));
            $piece = array('kind' => $element ? 'element' : 'pseudo', 'text' => $text, 'name' => $name);
            if (null !== $args) $piece['args'] = $args;
            $pieces[] = $piece;
        }
        return $pieces;
    }
}
