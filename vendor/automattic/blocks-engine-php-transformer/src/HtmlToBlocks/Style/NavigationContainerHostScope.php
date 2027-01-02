<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Neutralizes a navigation host's box sizing and placement on Core's duplicated container list.
 *
 * Core renders a core/navigation `className` on both the `<nav>` root and its
 * inner `ul.wp-block-navigation__container`. When the source put the class on
 * a menu wrapper (never on a list), author rules that size the host also size
 * the list a second time inside the root: a `width:50%` host makes the list
 * half the host and the items wrap. Every author rule is kept as projected;
 * one additive rule per host resets only the sizing properties the host sets
 * (width, min-/max-width, inline-axis margin and padding) on the duplicated
 * container.
 *
 * The host's placement in its own parent (grid lines, self alignment) is
 * restated on the container as placement inside the root, so it is reset too.
 * A grid host lays its links out once: the container, which holds the links,
 * keeps the source grid, and the root drops its copy of the source tracks, so
 * it is a single-track grid the container fills rather than a second set of
 * tracks squeezing the container into the first one.
 * When the source links are the items of a grid or flex host, Core's `<li>`
 * becomes the item instead and the link is a content-sized flex item inside
 * it; the link fills its `<li>` the way it filled the source track, so its
 * own alignment of the label has the track's free space to use. A link whose
 * own class rules make it a flex or grid box is the exception: Core moves
 * those classes onto its `<li>`, so the `<li>` is the link's box and aligns
 * the anchor as the source link aligned its label; filling the `<li>` would
 * override that alignment and pin the label to the box's start.
 * Display, alignment of the items and visibility are left to the author rules.
 */
final class NavigationContainerHostScope
{
    private const CONTAINER_CLASS = 'wp-block-navigation__container';

    /**
     * Container initial value of each neutralized property. Block-axis and
     * shorthand margin and padding belong to the navigation frame reset
     * (NavigationPatternContext::recordNavigationContainerReset), so only the
     * inline-axis longhands it leaves are listed here.
     */
    private const RESETS = array(
        'width' => 'auto',
        'min-width' => 'auto',
        'max-width' => 'none',
        'margin-left' => '0',
        'margin-right' => '0',
        'margin-inline' => '0',
        'margin-inline-start' => '0',
        'margin-inline-end' => '0',
        'padding-left' => '0',
        'padding-right' => '0',
        'padding-inline' => '0',
        'padding-inline-start' => '0',
        'padding-inline-end' => '0',
        'grid-area' => 'auto',
        'grid-column' => 'auto',
        'grid-row' => 'auto',
        'place-self' => 'auto',
        'justify-self' => 'auto',
        'align-self' => 'auto',
    );

    /** Pseudo-property recorded when a host rule makes the host a grid. */
    private const GRID_HOST = 'display:grid';

    /** Pseudo-property recorded when a host rule makes the host a grid or flex container. */
    private const ITEM_HOST = 'display:items';

    /**
     * A source link that was the host's grid or flex item filled its track
     * (stretch on both axes); Core's `<li>` is that item now and lays the
     * link out as a flex item, so the link grows into and stretches across
     * the `<li>`. Zero-specificity scope, so author link rules still win.
     */
    private const LINK_ITEM_FILL = 'flex-grow:1;align-self:stretch';

    /**
     * The root of a grid host keeps its display but no source tracks: one
     * implicit track the container fills. Core's flex-start justification
     * on the root would pack that auto track to the container's content
     * width, so the root's track distribution is reset as well; the
     * container keeps the author's distribution of the source tracks.
     */
    private const GRID_ROOT_RESET = 'grid-template:none;grid-auto-columns:auto;grid-auto-rows:auto;justify-content:normal;align-content:normal';

    /**
     * The same for a tag-selected host, whose rule may share the root with a
     * flex layout at other widths: one definite track needs no alignment reset.
     */
    private const TAG_GRID_ROOT_RESET = 'grid-template:100%/100%';

    /**
     * Wrapper host class sets named by a source rule's subjects.
     *
     * @param list<list<string>> $roots Navigation root class lists for this projection.
     * @param callable(string): list<DOMElement> $sourceElements Source elements matching a class compound.
     * @return list<list<string>>
     */
    public function hostClassSets(string $sourcePrelude, array $roots, callable $sourceElements): array
    {
        if ( array() === $roots || ! str_contains($sourcePrelude, '.') ) {
            return array();
        }
        return $this->wrapperHostClassSets($sourcePrelude, $roots, $sourceElements);
    }

    /**
     * One additive rule per wrapper host resetting, on the duplicated
     * container, the sizing properties the projected stylesheet sets on it.
     *
     * @param list<list<string>> $hosts
     * @param null|callable(string): list<DOMElement> $sourceElements Source elements matching a class compound.
     * @param null|callable(DOMElement): list<array<string, mixed>> $sourceRules Author rules matching a source element.
     */
    public function neutralizingRules(string $css, array $hosts, ?callable $sourceElements = null, ?callable $sourceRules = null): string
    {
        if ( '' === $css || array() === $hosts ) {
            return '';
        }
        $set = array();
        ( new CssStylesheetTransformer() )->visitStyleRules(
            $css,
            function (string $prelude, string $body) use ($hosts, &$set): void {
                $properties = self::sizingProperties($body);
                if ( array() === $properties ) {
                    return;
                }
                foreach ( CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector ) {
                    $index = $this->hostIndex(trim($selector), $hosts);
                    if ( null !== $index ) {
                        $set[ $index ] = array_merge($set[ $index ] ?? array(), $properties);
                    }
                }
            }
        );

        $rules = '';
        foreach ( $set as $index => $properties ) {
            $compound = implode('', array_map(static fn (string $class): string => '.' . self::escapeClass($class), $hosts[ $index ]));
            $resets = self::resetDeclarations($properties);
            if ( '' !== $resets ) {
                $rules .= ':root .wp-block-navigation' . $compound . ' .' . self::CONTAINER_CLASS . $compound . '{' . $resets . '}';
            }
            // Core's container also carries `wp-block-navigation` (from
            // get_block_wrapper_attributes()) and the copied className, so
            // the container is excluded for the reset to reach the root alone.
            if ( in_array(self::GRID_HOST, $properties, true) ) {
                $rules .= ':root .wp-block-navigation' . $compound . ':not(.' . self::CONTAINER_CLASS . '){' . self::GRID_ROOT_RESET . '}';
            }
            if ( in_array(self::ITEM_HOST, $properties, true) && null !== $sourceElements && self::linksFillItems($sourceElements(self::sourceCompound($hosts[ $index ])), $sourceRules) ) {
                $rules .= self::linkFillRule('.wp-block-navigation' . $compound);
            }
        }
        return $rules;
    }

    /**
     * Container properties of one tag-selected host rule. A 100% size is the
     * same box when the container repeats it inside the root, so it stays.
     *
     * @param array<string, string> $declarations
     * @return list<string>
     */
    public static function tagHostProperties(array $declarations): array
    {
        $body = array();
        $tracks = false;
        foreach ( $declarations as $name => $value ) {
            $tracks = $tracks || 'grid' === $name || 'grid-template' === $name || str_starts_with($name, 'grid-template-');
            if ( in_array($name, array( 'width', 'min-width', 'max-width' ), true) && 1 === preg_match('/^100%\s*(?:!\s*important)?$/i', trim($value)) ) {
                continue;
            }
            $body[] = $name . ':' . $value;
        }
        $properties = self::sizingProperties(implode(';', $body));
        if ( $tracks && ! in_array(self::GRID_HOST, $properties, true) ) {
            $properties[] = self::GRID_HOST;
        }
        return $properties;
    }

    /**
     * The rules {@see neutralizingRules()} adds per host class, for one rule
     * that reaches its host through the source tag. Menus share that tag's
     * marker, so each rule keeps to the authored selector ($target), and the
     * root reset is written so that it does nothing while the host is a flex
     * row: its tracks become one that fills it, and its alignment is kept.
     * A rule that steps to the host with `>` or a sibling combinator never
     * reaches the container, so the root keeps the source tracks and the
     * container steps aside: its items are then the root's own.
     *
     * @param list<string> $properties From {@see tagHostProperties()}.
     * @param list<DOMElement> $hosts Source hosts the rule selects.
     * @param bool $reachesContainer Whether the rule also selects Core's container.
     * @param callable(DOMElement): list<array<string, mixed>> $sourceRules
     */
    public function tagHostRules(string $target, array $properties, array $hosts, bool $reachesContainer, callable $sourceRules): string
    {
        $rules = '';
        $resets = $reachesContainer ? self::resetDeclarations($properties) : '';
        if ( '' !== $resets ) {
            $rules .= $target . '.' . self::CONTAINER_CLASS . '{' . $resets . '}';
        }
        if ( in_array(self::GRID_HOST, $properties, true) ) {
            $rules .= $reachesContainer
                ? $target . ':not(.' . self::CONTAINER_CLASS . '){' . self::TAG_GRID_ROOT_RESET . '}'
                : $target . ' .' . self::CONTAINER_CLASS . '{display:contents}';
        }
        if ( in_array(self::ITEM_HOST, $properties, true) && self::linksFillItems($hosts, $sourceRules) ) {
            $rules .= self::linkFillRule($target);
        }
        return $rules;
    }

    /** @param list<string> $properties */
    private static function resetDeclarations(array $properties): string
    {
        $declarations = array();
        foreach ( self::RESETS as $property => $value ) {
            if ( in_array($property, $properties, true) ) {
                $declarations[] = $property . ':' . $value;
            }
        }
        return implode(';', $declarations);
    }

    private static function linkFillRule(string $root): string
    {
        return ':where(.' . self::CONTAINER_CLASS . '>.wp-block-navigation-item):where(' . $root . ' *)>.wp-block-navigation-item__content{' . self::LINK_ITEM_FILL . '}';
    }

    /**
     * Neutralized properties a rule body sets to something other than the
     * container's initial value, plus the grid-host marker when the body makes
     * the host a grid.
     *
     * @return list<string>
     */
    private static function sizingProperties(string $body): array
    {
        $properties = array();
        foreach ( CssValueSplitter::splitTopLevel($body, array( ';' )) as $declaration ) {
            if ( ! str_contains($declaration, ':') ) {
                continue;
            }
            [$name, $value] = array_map('trim', explode(':', $declaration, 2));
            $name = strtolower($name);
            $value = strtolower(trim((string) preg_replace('/!\s*important$/i', '', $value)));
            if ( 'display' === $name && in_array($value, array( 'grid', 'inline-grid' ), true) ) {
                $properties[] = self::GRID_HOST;
                $properties[] = self::ITEM_HOST;
                continue;
            }
            if ( 'display' === $name && in_array($value, array( 'flex', 'inline-flex' ), true) ) {
                $properties[] = self::ITEM_HOST;
                continue;
            }
            if ( ! isset(self::RESETS[ $name ]) || in_array($value, array( self::RESETS[ $name ], '0', '0px' ), true) ) {
                continue;
            }
            $properties[] = $name;
        }
        return $properties;
    }

    /**
     * Whether the host's source links are its own children, the items of
     * its grid or flex layout, and some link is laid out as Core's anchor
     * rather than as Core's `<li>` (see {@see linkBoxIsItem()}).
     *
     * @param list<DOMElement> $hosts
     * @param null|callable(DOMElement): list<array<string, mixed>> $sourceRules
     */
    private static function linksFillItems(array $hosts, ?callable $sourceRules): bool
    {
        foreach ( $hosts as $host ) {
            foreach ( $host->childNodes as $child ) {
                if ( $child instanceof DOMElement && 'a' === strtolower($child->tagName) && $child->hasAttribute('href')
                    && ( null === $sourceRules || ! self::linkBoxIsItem($child, $sourceRules) )
                ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a class-only author rule makes the link a flex or grid box.
     * Core renders the link's classes on its `<li>`, so that rule lays out
     * the `<li>` and the `<li>` aligns the anchor as the source link aligned
     * its label.
     *
     * @param callable(DOMElement): list<array<string, mixed>> $sourceRules
     */
    private static function linkBoxIsItem(DOMElement $link, callable $sourceRules): bool
    {
        $linkClasses = SourceDom::tokens($link->getAttribute('class'));
        foreach ( $sourceRules($link) as $rule ) {
            $display = strtolower(trim((string) preg_replace('/!\s*important$/i', '', (string) ( $rule['declarations']['display'] ?? '' ))));
            if ( ! in_array($display, array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) ) {
                continue;
            }
            foreach ( CssStylesheetTransformer::splitSelectorList((string) ( $rule['selector'] ?? '' )) ?? array() as $selector ) {
                $subject = self::subjectClasses(trim($selector));
                if ( array() !== $subject && array() === array_diff($subject, $linkClasses) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param list<string> $classes */
    private static function sourceCompound(array $classes): string
    {
        return '.' . implode('.', array_map(static fn (string $class): string => addcslashes($class, '\\.:#[]()'), $classes));
    }

    private static function escapeClass(string $class): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_-]/', '\\\\$0', $class);
    }

    /**
     * Class compounds of the source prelude's subjects that name a navigation
     * root and, in the source, no list that root could be built from.
     *
     * @param list<list<string>> $roots
     * @param callable(string): list<DOMElement> $sourceElements
     * @return list<list<string>>
     */
    private function wrapperHostClassSets(string $sourcePrelude, array $roots, callable $sourceElements): array
    {
        $sets = array();
        foreach ( CssStylesheetTransformer::splitSelectorList($sourcePrelude) ?? array() as $selector ) {
            $classes = self::subjectClasses(trim($selector));
            if ( array() === $classes || in_array($classes, $sets, true) ) {
                continue;
            }
            $bearers = array_values(array_filter($roots, static fn (array $tokens): bool => array() === array_diff($classes, $tokens)));
            if ( array() === $bearers ) {
                continue;
            }
            $elements = $sourceElements(self::sourceCompound($classes));
            $lists = array_filter($elements, static fn (DOMElement $element): bool => in_array(strtolower($element->tagName), array( 'ul', 'ol', 'menu' ), true) && self::suppliesRootClasses($element, $bearers));
            if ( array() !== $elements && array() === $lists ) {
                $sets[] = $classes;
            }
        }
        return $sets;
    }

    /**
     * Whether a source list can be where a root got its classes. Core's root
     * carries every class of the list it was built from, so a list with a
     * class no root carries is other content that shares a utility class
     * (`<ul class="mt-4 grid list-disc">` beside `<nav class="grid">`).
     *
     * @param list<list<string>> $roots
     */
    private static function suppliesRootClasses(DOMElement $list, array $roots): bool
    {
        $classes = SourceDom::tokens($list->getAttribute('class'));
        foreach ( $roots as $tokens ) {
            if ( array() === array_diff($classes, $tokens) ) {
                return true;
            }
        }
        return false;
    }

    /** @return list<list<string>> */
    public function navigationRootClassLists(string $markup): array
    {
        $lists = array();
        if ( preg_match_all('/<!-- wp:navigation (\{.*?\}) \/?-->/', $markup, $matches) ) {
            foreach ( $matches[1] as $json ) {
                $attributes = json_decode($json, true);
                $tokens = SourceDom::tokens(is_array($attributes) ? (string) ($attributes['className'] ?? '') : '');
                if ( array() !== $tokens ) {
                    $lists[] = $tokens;
                }
            }
        }
        return $lists;
    }

    /**
     * Index of the wrapper host whose class set is the selector subject's
     * top-level classes (optionally with Core's shared `wp-block-navigation`).
     *
     * @param list<list<string>> $hosts
     */
    private function hostIndex(string $selector, array $hosts): ?int
    {
        if ( str_contains($selector, self::CONTAINER_CLASS) ) {
            return null;
        }
        $subject = substr($selector, self::subjectStart($selector));
        if ( 1 === preg_match('/::|:(?:before|after|first-line|first-letter|marker|placeholder|selection|backdrop)\b/i', $subject) ) {
            return null;
        }
        $classes = array_values(array_diff(self::topLevelClasses($subject), array( 'wp-block-navigation' )));
        sort($classes);
        foreach ( $hosts as $index => $host ) {
            $sorted = $host;
            sort($sorted);
            if ( $sorted === $classes ) {
                return $index;
            }
        }
        return null;
    }

    /**
     * Classes of a source selector's subject when it is a class compound,
     * optionally followed by pseudo-classes.
     *
     * @return list<string>
     */
    private static function subjectClasses(string $selector): array
    {
        $subject = substr($selector, self::subjectStart($selector));
        if ( ! preg_match('/^((?:\.(?:\\\\.|[A-Za-z0-9_-])+)+)(?::[^\s]*)?$/', $subject, $match) ) {
            return array();
        }
        $classes = self::topLevelClasses($match[1]);
        sort($classes);
        return $classes;
    }

    /** Offset of the selector's last compound (after the last top-level combinator). */
    private static function subjectStart(string $selector): int
    {
        $depth = 0;
        $start = 0;
        $length = strlen($selector);
        for ( $i = 0; $i < $length; ++$i ) {
            $i += strcspn($selector, "\\()[]>+~ \t\n\r\v\f", $i);
            if ( $i >= $length ) {
                break;
            }
            $char = $selector[$i];
            if ( '\\' === $char ) {
                ++$i;
                continue;
            }
            if ( '(' === $char || '[' === $char ) {
                ++$depth;
            } elseif ( ')' === $char || ']' === $char ) {
                $depth = max(0, $depth - 1);
            } elseif ( 0 === $depth && ( ctype_space($char) || '>' === $char || '+' === $char || '~' === $char ) ) {
                $start = $i + 1;
            }
        }
        return $start;
    }

    /** @return list<string> Class names outside any functional pseudo or attribute selector. */
    private static function topLevelClasses(string $compound): array
    {
        $depth = 0;
        $flat = '';
        $length = strlen($compound);
        for ( $i = 0; $i < $length; ++$i ) {
            $char = $compound[$i];
            if ( '\\' === $char && $i + 1 < $length ) {
                if ( 0 === $depth ) {
                    $flat .= $char . $compound[$i + 1];
                }
                ++$i;
                continue;
            }
            if ( '(' === $char || '[' === $char ) {
                ++$depth;
                continue;
            }
            if ( ')' === $char || ']' === $char ) {
                $depth = max(0, $depth - 1);
                continue;
            }
            if ( 0 === $depth ) {
                $flat .= $char;
            }
        }
        preg_match_all('/\.((?:\\\\.|[A-Za-z0-9_-])+)/', $flat, $matches);
        return array_values(array_unique(array_map('stripslashes', $matches[1])));
    }
}
