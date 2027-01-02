<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

/**
 * Projection restates an authored rule for every native carrier a source
 * element could become: a lowered layout-table cell, an inline or flex-item
 * image figure, a paragraph around inline content, a listing card's
 * core/post-featured-image. Which carriers a
 * site actually has is known only once the plan's markup is final. A selector
 * arm that requires a carrier class no emitted markup has matches nothing on
 * any route, so it is dropped rather than shipped in every theme stylesheet.
 */
final class AbsentCarrierSelectors
{
    /**
     * Carrier class => the markup that proves a carrier exists. Engine
     * classes are serialized in the block's className; core's featured image
     * class is rendered only by its block. Materialization must not import
     * conversion internals, so the engine carrier classes are spelled out
     * here; the absent-carrier-selectors contract pins them to their owners.
     */
    public const CARRIERS = array(
        'wp-block-post-featured-image' => '<!-- wp:post-featured-image',
        'blocks-engine-synthetic-flex-image-figure' => 'blocks-engine-synthetic-flex-image-figure',
        'blocks-engine-synthetic-image-figure-inline' => 'blocks-engine-synthetic-image-figure-inline',
        'blocks-engine-synthetic-image-figure-strut' => 'blocks-engine-synthetic-image-figure-strut',
        'blocks-engine-layout-table-cell' => 'blocks-engine-layout-table-cell',
        'blocks-engine-linked-image-figure' => 'blocks-engine-linked-image-figure',
        'blocks-engine-custom-host-image' => 'blocks-engine-custom-host-image',
        'blocks-engine-background-image-host' => 'blocks-engine-background-image-host',
        'blocks-engine-inline-layout-carrier' => 'blocks-engine-inline-layout-carrier',
        'blocks-engine-summary-content-carrier' => 'blocks-engine-summary-content-carrier',
        'blocks-engine-synthetic-anchor-block-display' => 'blocks-engine-synthetic-anchor-block-display',
        'blocks-engine-synthetic-blockified-item' => 'blocks-engine-synthetic-blockified-item',
        // Engine support ships every layout-neutral button modifier, because
        // per-route sheets coexist until the plan folds them. Once markup is
        // final, a modifier no button carries restores nothing anywhere.
        'blocks-engine-layout-child-button-conditional-width' => 'blocks-engine-layout-child-button-conditional-width',
        'blocks-engine-layout-child-button-conditional-height' => 'blocks-engine-layout-child-button-conditional-height',
        'blocks-engine-layout-child-button-conditional-display' => 'blocks-engine-layout-child-button-conditional-display',
        'blocks-engine-layout-child-button-display-inline-block' => 'blocks-engine-layout-child-button-display-inline-block',
        'blocks-engine-layout-child-button-display-block' => 'blocks-engine-layout-child-button-display-block',
        'blocks-engine-layout-child-button-display-flex' => 'blocks-engine-layout-child-button-display-flex',
        'blocks-engine-layout-child-button-display-inline-flex' => 'blocks-engine-layout-child-button-display-inline-flex',
        'blocks-engine-layout-child-button-display-inline-grid' => 'blocks-engine-layout-child-button-display-inline-grid',
        'blocks-engine-layout-child-button-display-inline-table' => 'blocks-engine-layout-child-button-display-inline-table',
    );

    private const UNHELD_PAIR = 'blocks-engine-unheld-featured-image-';

    /** Pseudo-classes whose single argument the subject must itself match. */
    private const REQUIRED_ARGUMENT = array( 'is', 'where', 'matches', '-webkit-any', '-moz-any' );

    /**
     * @param list<array<string,mixed>> $assets
     * @param string $markup Every emitted page, part, template, pattern, menu and runtime record.
     * @return list<array<string,mixed>>
     */
    public static function prune(array $assets, string $markup): array
    {
        $absent = array();
        foreach (self::CARRIERS as $class => $evidence) {
            if (!str_contains($markup, $evidence)) $absent[] = preg_quote($class, '/');
        }
        $unheld = self::unheldByFeaturedImages($markup);
        if (array() === $absent && array() === $unheld) return $assets;
        // One class stands for each pair while arms are read: it weighs the same.
        if (array() !== $unheld) $absent[] = self::UNHELD_PAIR . '\d+';
        $pattern = '/(?<!\\\\)\.(?:' . implode('|', $absent) . ')(?![\w\\\\-])/';
        foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || isset($asset['payload_reference'])) continue;
            $content = self::withoutArmsRequiring(array() === $unheld ? $asset['content'] : strtr($asset['content'], $unheld), $pattern);
            // An arm that only excludes a pair stays, in its own spelling.
            if (array() !== $unheld) $content = strtr($content, array_flip($unheld));
            if ($content === $asset['content']) continue;
            $asset = CompiledAssets::withRewrittenTextContent($asset, $content);
        }
        unset($asset);
        return $assets;
    }

    /**
     * Projection restates a figure rule for a listing card's featured image as
     * `.wp-block-post-featured-image:where(.carrier)`. Once a site lists posts
     * with their pictures the block exists, but the rules of every other image
     * (an icon in the header) still name a carrier none of these blocks has.
     *
     * @return array<string,string> Spelling no emitted featured image matches => the class that stands for it.
     */
    private static function unheldByFeaturedImages(string $markup): array
    {
        $block = self::CARRIERS['wp-block-post-featured-image'];
        if (!str_contains($markup, $block) || preg_match_all('/' . preg_quote($block, '/') . '(?![\w-])(?:(?!-->).)*-->/s', $markup, $blocks) !== substr_count($markup, $block)) return array();
        $held = implode('', $blocks[0]);
        $unheld = array();
        foreach (self::CARRIERS as $class => $evidence) {
            if ($evidence === $class && !str_contains($held, $class)) $unheld['.wp-block-post-featured-image:where(.' . $class . ')'] = '.' . self::UNHELD_PAIR . count($unheld);
        }
        return $unheld;
    }

    /**
     * The stylesheet without selector arms that require a class `$pattern`
     * matches (see {@see live()}); a rule left with no arm is dropped.
     * `$pattern` is a regex, or a predicate over selector text for class
     * sets too large to compile into one regex. {@see AbsentClasses} is that
     * predicate for a sheet pruned once per route. Route copies can also
     * trim zero-weight exclusions using that same absence proof.
     *
     * @param string|AbsentClasses|\Closure(string):bool $pattern
     */
    public static function withoutArmsRequiring(string $css, string|AbsentClasses|\Closure $pattern, bool $compactGuards = false): string
    {
        if (!($pattern instanceof AbsentClasses ? $pattern->sheetRequires($css) : self::requires($pattern, $css))) return $css;
        return (new CssStylesheetTransformer())->transformStyleRules(
            $css,
            static function (string $prelude, string $body) use ($pattern, $compactGuards): string {
                if (!($pattern instanceof AbsentClasses ? $pattern->listRequires($prelude) : self::requires($pattern, $prelude))) return $prelude . '{' . $body . '}';
                $arms = CssStylesheetTransformer::splitSelectorList($prelude);
                if (null === $arms) return $prelude . '{' . $body . '}';
                $kept = array();
                foreach ($arms as $arm) {
                    $required = '';
                    $live = self::live(trim($arm), $pattern, $required, $compactGuards);
                    if (null !== $live) $kept[] = $live;
                }
                if (array() === $kept) return '';
                $selector = implode(',', $kept);
                return ($selector === implode(',', array_map('trim', $arms)) ? $prelude : $selector) . '{' . $body . '}';
            }
        );
    }

    /**
     * The arm without alternatives that require an absent carrier, or null
     * when the arm itself requires one. A required class is one outside any
     * functional pseudo-class, or inside an `:is()`/`:where()` whose every
     * alternative requires it. Excluded (`:not()`) and relational (`:has()`)
     * arguments, and quoted text, never decide pruning. An `:is()`
     * alternative is only dropped when the remaining ones weigh as much, so
     * the arm keeps its specificity. Inside a `:where()` ($weightless)
     * nothing weighs, so any alternative may go there.
     *
     * @param string|AbsentClasses|\Closure(string):bool $pattern
     */
    private static function live(string $selector, string|AbsentClasses|\Closure $pattern, string &$requiredOut = '', bool $compactGuards = false, bool $weightless = false): ?string
    {
        $live = '';
        $required = '';
        // An unreadable selector requires nothing it can be pruned for.
        $requiredOut = '';
        $compactGuards = $compactGuards && !str_contains($selector, '/*');
        $unchanged = self::unchangedRequirement($selector, $pattern, $compactGuards, $weightless);
        if (false === $unchanged) return null;
        if (null !== $unchanged) {
            $requiredOut = $unchanged;
            return $selector;
        }
        $length = strlen($selector);
        for ($i = 0; $i < $length; ++$i) {
            $char = $selector[$i];
            if ('\\' === $char) {
                $live .= substr($selector, $i, 2);
                $required .= substr($selector, $i, 2);
                ++$i;
                continue;
            }
            if ('"' === $char || "'" === $char) {
                $close = $i;
                do {
                    $close = strpos($selector, $char, $close + 1);
                } while (false !== $close && '\\' === $selector[$close - 1]);
                if (false === $close) return $selector;
                $live .= substr($selector, $i, $close - $i + 1);
                $i = $close;
                continue;
            }
            if (':' !== $char || 1 !== preg_match('/\G:{1,2}([\w-]+)\(/A', $selector, $match, 0, $i)) {
                $live .= $char;
                $required .= $char;
                continue;
            }
            $open = $i + strlen($match[0]);
            $depth = 1;
            for ($end = $open; $end < $length && $depth > 0; ++$end) {
                if ('\\' === $selector[$end]) ++$end;
                elseif ('(' === $selector[$end]) ++$depth;
                elseif (')' === $selector[$end]) --$depth;
            }
            if (0 !== $depth) return $selector;
            $group = substr($selector, $i, $end - $i);
            $i = $end - 1;
            $unchanged = self::unchangedRequirement($group, $pattern, $compactGuards, $weightless);
            if (is_string($unchanged)) {
                $live .= $group;
                $required .= $unchanged;
                continue;
            }
            $name = strtolower($match[1]);
            if ($compactGuards) {
                $guard = $weightless ? self::withoutAbsentExclusions($group, $pattern, 1 === preg_match('/[\w\])-]$/D', $live)) : $group;
                if ($guard === $group) $guard = self::withoutAbsentGuardClasses($group, $pattern);
                if ($guard !== $group) {
                    $live .= $guard;
                    continue;
                }
            }
            $alternatives = in_array($name, self::REQUIRED_ARGUMENT, true) ? CssStylesheetTransformer::splitSelectorList(substr($selector, $open, $end - 1 - $open)) : null;
            if (null === $alternatives || array() === $alternatives) {
                $live .= $group;
                continue;
            }
            $alternatives = array_map('trim', $alternatives);
            $alive = $aliveRequired = array();
            $alternativeRequired = '';
            foreach ($alternatives as $alternative) {
                $kept = self::live($alternative, $pattern, $alternativeRequired, $compactGuards, $weightless || 'where' === $name);
                if (null === $kept) continue;
                $alive[] = $kept;
                $aliveRequired[] = $alternativeRequired;
            }
            if (array() === $alive) return null;
            // A lone alternative's requirements are the arm's too; what it
            // excludes (`:not()`) or relates (`:has()`) still requires nothing.
            if (1 === count($alive)) {
                $required .= $aliveRequired[0];
            }
            if ($alive === $alternatives || ('where' !== $name && !$weightless && (null === ($weight = self::weight($alternatives, $pattern)) || self::weight($alive, $pattern) !== $weight))) {
                $live .= $group;
                continue;
            }
            $live .= $match[0] . implode(',', $alive) . ')';
        }
        if (self::requires($pattern, $required)) return null;
        $requiredOut = $required;
        return $live;
    }

    /**
     * What a selector (or one functional pseudo-class) naming no absent
     * class requires, since {@see live()} leaves it as it is; false when it
     * cannot match, null when it has to be read. Only {@see AbsentClasses}
     * knows before reading it.
     *
     * @param string|AbsentClasses|\Closure(string):bool $pattern
     */
    private static function unchangedRequirement(string $selector, string|AbsentClasses|\Closure $pattern, bool $compactGuards, bool $weightless): string|false|null
    {
        if (!$pattern instanceof AbsentClasses) return null;
        return $pattern->unchangedRequirement($selector, (int) $compactGuards + 2 * (int) $weightless, static function (\Closure $reads) use ($selector, $compactGuards, $weightless): string {
            $required = '';
            self::live($selector, $reads, $required, $compactGuards, $weightless);
            return $required;
        });
    }

    /**
     * A control projection can exclude many carrier aliases in one guard.
     * An absent alias cannot exclude anything. Only read plain class lists
     * in zero-weight guards; weighted negations keep their specificity.
     * An all-namespace universal keeps a standalone guard weightless and
     * valid, even in a stylesheet with a default namespace.
     *
     * @param string|AbsentClasses|\Closure(string):bool $pattern
     */
    private static function withoutAbsentGuardClasses(string $group, string|AbsentClasses|\Closure $pattern): string
    {
        $class = '\.(?:-?[A-Za-z_]|--)[\w-]*';
        if (!preg_match('/^:(not\(:where|where\(:not)\((' . $class . '(?:,\s*' . $class . ')*)\)\)$/D', $group, $match)) return $group;
        $classes = array_map('trim', explode(',', $match[2]));
        $kept = array_filter($classes, static fn(string $class): bool => !self::requires($pattern, $class));
        if ($classes === $kept) return $group;
        return array() === $kept ? ':where(*|*)' : ':' . $match[1] . '(' . implode(',', $kept) . '))';
    }

    /**
     * The same for a `:not()` that weighs nothing because a `:where()` holds
     * it (`:where(.role:not(.a,.b))`). Emptied, it goes when the compound
     * before it ($attached) still selects.
     *
     * @param string|AbsentClasses|\Closure(string):bool $pattern
     */
    private static function withoutAbsentExclusions(string $group, string|AbsentClasses|\Closure $pattern, bool $attached): string
    {
        $class = '\.(?:-?[A-Za-z_]|--)[\w-]*';
        if (!preg_match('/^:not\((' . $class . '(?:,\s*' . $class . ')*)\)$/D', $group, $match)) return $group;
        $classes = array_map('trim', explode(',', $match[1]));
        $kept = array_filter($classes, static fn(string $class): bool => !self::requires($pattern, $class));
        if ($classes === $kept) return $group;
        if (array() !== $kept) return ':not(' . implode(',', $kept) . ')';
        return $attached ? '' : ':where(*|*)';
    }

    /** @param string|AbsentClasses|\Closure(string):bool $pattern */
    private static function requires(string|AbsentClasses|\Closure $pattern, string $text): bool
    {
        if ($pattern instanceof AbsentClasses) return $pattern->requires($text);
        return is_string($pattern) ? 1 === preg_match($pattern, $text) : $pattern($text);
    }

    /**
     * @param list<string> $alternatives
     * @param string|AbsentClasses|\Closure(string):bool $pattern
     * @return array{ids:int,classes:int,types:int}|null The weight of an `:is()` over them.
     */
    private static function weight(array $alternatives, string|AbsentClasses|\Closure $pattern): ?array
    {
        $largest = array('ids' => 0, 'classes' => 0, 'types' => 0);
        foreach ($alternatives as $alternative) {
            $weight = $pattern instanceof AbsentClasses ? $pattern->weight($alternative) : AbsentClasses::selectorWeight($alternative);
            if (null === $weight) return null;
            $largest = max($largest, $weight);
        }
        return $largest;
    }
}
