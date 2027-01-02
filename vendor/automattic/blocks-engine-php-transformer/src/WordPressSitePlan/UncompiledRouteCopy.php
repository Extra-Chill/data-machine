<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockAttributes;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/**
 * Pairs the copy of one piece of chrome from a route captured without a box
 * tree with the copy from a route that has one.
 *
 * A capture samples box trees: of the routes built from one page template it
 * records some and derives the rest. A route without one converts the same
 * source differently in three ways that nobody can see. Its elements carry no
 * rule-match class, because its author selectors stay authored. Its engine
 * markers are seeded apart. And a wrapper that styles nothing folds into its
 * parent rather than into its child, since only a box tree proves the latter.
 *
 * The compiled copy serves both routes: the uncompiled one reaches it through
 * the authored classes, which both copies carry. The reverse does not hold,
 * so two copies that both carry rule-match classes never pair here.
 */
final class UncompiledRouteCopy
{
    /** A block comment or an HTML tag. */
    private const ELEMENT = '/<!--.*?-->|<\/?[a-zA-Z](?:"[^"]*"|\'[^\']*\'|[^\'">])*>/s';

    /**
     * The one copy that serves both routes, or null when the two are not the
     * same chrome with only one of them compiled.
     *
     * @param array{classes?:array<string,true>,class_patterns?:list<string>,markers?:array<string,true>}|null $inventory
     *        What the routes' stylesheets name ({@see RouteShellVariants::stylesheetReferencedShellIds()}).
     *        Without it only rule-match classes may differ.
     */
    public static function serving(string $left, string $right, ?array $inventory = null): ?string
    {
        if (self::isCompiled($left) === self::isCompiled($right)) return null;
        [$plain, $compiled] = self::isCompiled($left) ? array($right, $left) : array($left, $right);
        $plainIdentity = ChromeIdentity::withoutRuleMatchClasses($plain);
        $compiledIdentity = ChromeIdentity::withoutRuleMatchClasses($compiled);
        if ($plainIdentity === $compiledIdentity) return $compiled;
        if (null === $inventory || self::identity($plainIdentity, $inventory) !== self::identity($compiledIdentity, $inventory)) return null;
        return self::withStyledMarkers($plain, $compiled, $inventory['markers'] ?? array());
    }

    public static function isCompiled(string $markup): bool
    {
        return 1 === preg_match('/(?<![\w-])' . BoxTree::RULE_MATCH_CLASS_PREFIX . '[a-f0-9]{10,}(?![\w-])/', $markup);
    }

    /** @param array<string,mixed> $inventory */
    private static function identity(string $markup, array $inventory): string
    {
        $elements = self::elements($markup);
        // A control's wrapper restates its source classes hashed, also a
        // rule-match class that the markup itself does not carry.
        $restated = array();
        foreach (array_keys($inventory['classes'] ?? array()) as $class) if (str_starts_with((string) $class, BoxTree::RULE_MATCH_CLASS_PREFIX)) $restated[EngineMarker::subjectClassClass((string) $class)] = true;
        $classes = array_map(static fn(string $element): array => array_values(array_filter(self::classes($element), static fn(string $class): bool => null === EngineMarker::markerKind($class) && !isset($restated[$class]))), $elements);
        // Inner wrappers first, so a class climbs the whole chain.
        $solelyWrapped = self::solelyWrappedGroups($elements);
        krsort($solelyWrapped);
        foreach ($solelyWrapped as $inner => $outer) {
            $inert = array_filter($classes[$inner], static fn(string $class): bool => self::stylesNothing($class, $inventory));
            foreach (array(0, 1) as $tag) {
                $classes[$inner + $tag] = array_diff($classes[$inner + $tag], $inert);
                $classes[$outer + $tag] = array_merge($classes[$outer + $tag], $inert);
            }
        }
        $position = -1;
        return preg_replace_callback(self::ELEMENT, static function (array $match) use (&$position, $classes): string {
            $list = array_unique($classes[++$position]);
            sort($list, SORT_STRING);
            return self::withClasses($match[0], $list);
        }, $markup) ?? $markup;
    }

    /**
     * Groups that are the only child of another group, by the position of
     * their opening comment, with their parent's. Both hold only a class.
     *
     * @param list<string> $elements @return array<int,int>
     */
    private static function solelyWrappedGroups(array $elements): array
    {
        $open = array(); $closers = array();
        foreach ($elements as $position => $element) {
            if (1 === preg_match('/^<!--\s*wp:group\b.*[^\/]-->$/s', $element)) $open[] = $position;
            elseif (1 === preg_match('/^<!--\s*\/wp:group\s*-->$/', $element) && array() !== $open) $closers[array_pop($open)] = $position;
        }
        $plain = static fn(int $position): bool => isset($closers[$position])
            && array() === array_diff_key(BlockAttributes::decodeComment(substr($elements[$position], 4, -3)) ?? array(), array('className' => true))
            && 1 === preg_match('/^<div(?:\s+class="[^"]*")?>$/', $elements[$position + 1] ?? '');
        $wrapped = array();
        foreach ($closers as $outer => $closer) {
            $inner = $outer + 2;
            // Opener, its div, the child; then the child's closer, `</div>`, closer.
            if ($plain($outer) && $plain($inner) && $closers[$inner] + 2 === $closer) $wrapped[$inner] = $outer;
        }
        return $wrapped;
    }

    /** @param array<string,mixed> $inventory */
    private static function stylesNothing(string $class, array $inventory): bool
    {
        // An engine or core class has meaning of its own, and the inventory
        // reads no escaped class name.
        if (1 !== preg_match('/^-?[_a-zA-Z][\w-]*$/', $class) || 1 === preg_match('/^(?:blocks-engine-|be-|wp-|has-|is-|align)/', $class)) return false;
        if (isset($inventory['classes'][$class])) return false;
        foreach ($inventory['class_patterns'] ?? array() as $value) if ('' === $value || str_contains($class, $value) || str_contains($value, $class)) return false;
        return true;
    }

    /**
     * The compiled copy, wearing the uncompiled one's markers where a
     * stylesheet names them. A source-tag or semantic marker restates what
     * the source element is, which holds on every route. Any other styled
     * marker carries one route's rules, so the copies stay apart.
     *
     * @param array<string,true> $styled
     */
    private static function withStyledMarkers(string $plain, string $compiled, array $styled): ?string
    {
        $theirs = self::elements($plain);
        $own = self::elements($compiled);
        $added = array();
        foreach ($own as $position => $element) {
            [$left, $right] = array(self::classes($theirs[$position]), self::classes($element));
            foreach (array_merge(array_diff($left, $right), array_diff($right, $left)) as $class) {
                $kind = EngineMarker::markerKind($class);
                if (null === $kind || !isset($styled[$class])) continue;
                if ('semantic' !== $kind && !str_starts_with($kind, 'source-')) return null;
                if (in_array($class, $left, true)) $added[$position][] = $class;
            }
        }
        $position = -1;
        return preg_replace_callback(self::ELEMENT, static function (array $match) use (&$position, $added): string {
            return isset($added[++$position]) ? self::withClasses($match[0], array_merge(self::classes($match[0]), $added[$position])) : $match[0];
        }, $compiled);
    }

    /** @return list<string> */
    private static function elements(string $markup): array
    {
        preg_match_all(self::ELEMENT, $markup, $matches);
        return $matches[0];
    }

    /** @return list<string> */
    private static function classes(string $element): array
    {
        $value = str_starts_with($element, '<!--')
            ? (BlockAttributes::decodeComment(substr($element, 4, -3)) ?? array())['className'] ?? ''
            : (str_starts_with($element, '</') ? '' : HtmlTagScanner::attribute($element, 'class'));
        return is_string($value) ? (preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: array()) : array();
    }

    /** @param list<string> $classes */
    private static function withClasses(string $element, array $classes): string
    {
        if ($classes === self::classes($element)) return $element;
        $value = implode(' ', $classes);
        if (!str_starts_with($element, '<!--')) {
            $element = preg_replace('/\sclass="[^"]*"/', '', $element, 1) ?? $element;
            return '' === $value ? $element : (preg_replace_callback('/^<[^\s>\/]+/', static fn(array $tag): string => $tag[0] . ' class="' . $value . '"', $element) ?? $element);
        }
        if (1 !== preg_match('/^(<!--\s*wp:\S+)(?:\s+(\{.*\}))?(\s*\/?-->)$/s', $element, $parts)) return $element;
        $attrs = json_decode('' === $parts[2] ? '{}' : $parts[2]);
        if (!is_object($attrs)) return $element;
        if ('' === $value) unset($attrs->className); else $attrs->className = $value;
        $encoded = array() === get_object_vars($attrs) ? '' : ' ' . BlockAttributes::encode($attrs);
        return $parts[1] . $encoded . ' ' . ltrim($parts[3]);
    }
}
