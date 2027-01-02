<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CoreBlockCapabilityMatrix;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

/**
 * The delivered address of a menu item.
 *
 * While documents compile, a rule for one item of a menu names the item's
 * position: route copies of the menu merge into one afterwards, and an item's
 * marker can differ between them where its position does not. A position is no
 * address to ship, though. Once the owner reorders, adds or removes an item,
 * the rule dresses another link. Run this when markup is final: a position
 * whose item carries a marker in every menu the rule reaches, and shares it
 * with no other item of its level, is named by that marker. Both weigh one
 * class, and rules and arms keep their order. An item without such a marker
 * keeps its position.
 */
final class NavigationItemAddresses
{
    private const MARKER = '/^blocks-engine-navigation-(?:anchor|item)-[a-f0-9]{12}-\d+$/D';

    private const INSTANCE = 'blocks-engine-navigation-instance-[a-f0-9]{12}-\d+';

    /** An item's structural path, from its menu's container down. */
    private const PATH = '/\.(' . self::INSTANCE . ')(?![\w-])[^\s,>+~()]*\s+\.wp-block-navigation__container\K(?:\s*>\s*\.wp-block-navigation(?:__submenu-container|-item(?::nth-child\((?:n\+)?\d+\))?)(?![\w-]))+/';

    private const POSITION = '/:nth-child\((n\+)?(\d+)\)/';

    /**
     * @param list<array<string,mixed>> $assets
     * @param list<string> $markups Every emitted document.
     * @param list<array<string,mixed>> $menus Shared menus the documents reference.
     * @param string $records Declarations and records, whose markup is rendered elsewhere: a menu they name keeps its positions.
     * @return list<array<string,mixed>>
     */
    public static function project(array $assets, array $markups, array $menus, string $records): array
    {
        $levels = null;
        foreach ($assets as $index => $asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || isset($asset['payload_reference'])) continue;
            if (1 !== preg_match('/' . self::INSTANCE . '/', $asset['content']) || !str_contains($asset['content'], ':nth-child(')) continue;
            $levels ??= self::levels($markups, $menus, $records);
            $content = (new CssStylesheetTransformer())->transform($asset['content'], static fn (string $prelude): string => self::addressed($prelude, $levels));
            if ($content !== $asset['content']) $assets[$index] = CompiledAssets::withRewrittenTextContent($asset, $content);
        }
        return $assets;
    }

    /** @param array<string,list<array<string,list<list<string>>>>> $levels */
    private static function addressed(string $list, array $levels): string
    {
        if (!str_contains($list, ':nth-child(') || !str_contains($list, 'blocks-engine-navigation-instance-')) return $list;
        $arms = CssStylesheetTransformer::splitSelectorList($list);
        if (null === $arms) return $list;
        $addressed = array();
        foreach ($arms as $arm) {
            // The selector lists inside the arm address items of their own.
            for ($offset = 0; false !== ($open = strpos($arm, '(', $offset)); $offset = $open + 1) {
                $close = CssSyntaxScanner::matchingClose($arm, $open);
                if (null === $close) break;
                $arm = substr_replace($arm, self::addressed(substr($arm, $open + 1, $close - $open - 1), $levels), $open + 1, $close - $open - 1);
                $open = CssSyntaxScanner::matchingClose($arm, $open) ?? $open;
            }
            $arm = preg_replace_callback(self::PATH, static fn (array $match): string => self::address($match[0][0], $levels[$match[1][0]] ?? array(), static fn (string $path): bool => in_array(substr_replace($arm, $path, $match[0][1], strlen($match[0][0])), $arms, true)), $arm, -1, $count, PREG_OFFSET_CAPTURE) ?? $arm;
            $addressed[$arm] = true;
        }
        $addressed = array_map('strval', array_keys($addressed));
        return $addressed === $arms ? $list : implode(',', $addressed);
    }

    /**
     * @param list<array<string,list<list<string>>>> $menus Item markers of each menu the path is matched in, by level.
     * @param callable(string):bool $listed Whether the rule also names another path in this one's place.
     */
    private static function address(string $path, array $menus, callable $listed): string
    {
        preg_match_all(self::POSITION, $path, $positions, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $address = $path;
        $level = '';
        $edits = array();
        foreach ($positions as $index => $match) {
            [$text, $offset] = $match[0];
            $position = (int) $match[2][0];
            $open = '' !== $match[1][0];
            // Items of one design share a marker. A rule naming all of them is
            // named by it once; anywhere else it must be the item's alone.
            $own = null;
            foreach ($menus[0][$level][$position - 1] ?? array() as $marker) {
                $carriers = array_map(static fn (array $menu): array => array_keys(array_filter($menu[$level] ?? array(), static fn (array $markers): bool => in_array($marker, $markers, true))), $menus);
                if (1 !== count(array_unique($carriers, SORT_REGULAR)) || !in_array($position - 1, $carriers[0], true)) continue;
                foreach ($carriers[0] as $carrier) {
                    if ($carrier === $position - 1) continue;
                    if ($index !== array_key_last($positions) || (!$listed(substr_replace($path, ':nth-child(' . ($carrier + 1) . ')', $offset, strlen($text))) && !$listed(substr_replace($path, ':nth-child(n+' . ($carrier + 1) . ')', $offset, strlen($text))))) continue 2;
                }
                $own = $marker;
                break;
            }
            if (null !== $own) {
                $name = '.' . $own;
                // The last item's rules stay open to links added after it,
                // which are none of the level's other items.
                if ($open) {
                    $others = array();
                    foreach ($menus as $menu) foreach ($menu[$level] as $markers) if (!in_array($own, $markers, true)) $others += array_fill_keys(array_slice($markers, 0, 1), true);
                    $name = ':is(' . $name . ',' . $text . (array() === $others ? '' : ':not(:where(.' . implode(',.', array_keys($others)) . '))') . ')';
                }
                $edits[$offset] = array($name, strlen($text));
            }
            $level .= '/' . $position;
        }
        foreach (array_reverse($edits, true) as $offset => [$name, $length]) $address = substr_replace($address, $name, $offset, $length);
        return $address;
    }

    /**
     * The markers of every item, by navigation instance, menu and level. A
     * level is named by the positions of the items that hold it.
     *
     * @param list<string> $markups
     * @param list<array<string,mixed>> $menus
     * @return array<string,list<array<string,list<list<string>>>>>
     */
    private static function levels(array $markups, array $menus, string $records): array
    {
        $runtime = new Runtime();
        $shared = array();
        foreach ($menus as $menu) if (isset($menu['token']) && is_string($menu['block_markup'] ?? null)) $shared[WordPressSitePlan::NAVIGATION_TOKEN_PREFIX . $menu['token'] . '}}'] = $menu['block_markup'];
        $levels = array();
        $visit = static function (array $blocks) use (&$visit, &$levels, $shared, $runtime): void {
            foreach ($blocks as $block) {
                if ('core/navigation' !== ($block['blockName'] ?? null)) {
                    $visit($block['innerBlocks'] ?? array());
                    continue;
                }
                if (0 === preg_match_all('/(?<!\S)' . self::INSTANCE . '(?!\S)/', (string) ($block['attrs']['className'] ?? ''), $instances)) continue;
                $ref = $block['attrs']['ref'] ?? null;
                $own = $block['attrs']['metadata'][NavigationEntityProjection::ITEMS_KEY] ?? null;
                $items = null === $ref ? ($block['innerBlocks'] ?? array()) : $runtime->parseBlocks($shared[$ref] ?? '');
                $menu = array();
                $place = 0;
                self::collect($items, is_array($own) ? $own : null, $place, '', $menu);
                foreach ($instances[0] as $instance) if (!in_array($menu, $levels[$instance] ?? array(), true)) $levels[$instance][] = $menu;
            }
        };
        foreach (array_unique($markups) as $markup) if (str_contains($markup, 'blocks-engine-navigation-instance-')) $visit($runtime->parseBlocks($markup));
        return array_filter($levels, static fn (string $instance): bool => !str_contains($records, $instance), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @param list<array<string,mixed>>|null $own The presentation a reference renders the shared items in. It can fall back to theirs, so an item's marker is one both carry.
     * @param array<string,list<list<string>>> $menu
     */
    private static function collect(array $blocks, ?array $own, int &$place, string $level, array &$menu): void
    {
        $position = 0;
        foreach ($blocks as $block) {
            if (!in_array($block['blockName'] ?? '', CoreBlockCapabilityMatrix::NAVIGATION_LIST_ITEMS, true)) continue;
            $markers = array();
            $omitted = false;
            if (in_array($block['blockName'], array('core/navigation-link', 'core/navigation-submenu'), true)) {
                $markers = self::markers($block['attrs']['className'] ?? '');
                if (null !== $own) {
                    $markers = array_values(array_intersect($markers, self::markers($own[$place]['className'] ?? '')));
                    $omitted = !empty($own[$place]['omit']);
                }
                ++$place;
            }
            if (!$omitted) {
                ++$position;
                $menu[$level][] = $markers;
            }
            self::collect($block['innerBlocks'] ?? array(), $own, $place, $omitted ? 'omitted' : $level . '/' . $position, $menu);
        }
    }

    /** @return list<string> */
    private static function markers(mixed $classes): array
    {
        return is_string($classes) ? array_values(preg_grep(self::MARKER, preg_split('/\s+/', $classes) ?: array()) ?: array()) : array();
    }
}
