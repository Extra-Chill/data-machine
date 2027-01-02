<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\SourceClassIdentity;

/**
 * Projection restates an authored link or list rule for every navigation it
 * could reach: one fused with the element the rule names and one nested in
 * it. Engine support also ships each navigation variant. Which navigations a
 * site has, and what they sit in, is known only once its markup is final.
 *
 * An arm is dropped when it requires a `.wp-block-navigation` that no emitted
 * navigation block can be: one with a class none of them carries, without a
 * class all of them carry, or inside an element that holds no navigation.
 * A template part, pattern or other block that prints markup from elsewhere
 * counts as holding one, so a class around it stays live. Classes WordPress
 * adds at render, and any a shipped script or a document root names, never
 * decide an arm. A site without a navigation block keeps its sheets.
 */
final class AbsentNavigationHosts
{
    private const ROOT = 'wp-block-navigation';
    /** Classes rendered on a navigation or its ancestors that no markup spells. */
    private const RENDERED = '/^(?:wp-|is-|has-|be-|items-justified-|no-wrap$|align|editor-|block-editor-|components-)/';
    /** Self-closing blocks whose output other markup supplies. */
    private const INCLUDES = array('template-part', 'pattern', 'block', 'post-content', 'latest-posts');
    private const EVENT = '~<!--\s+(/?)wp:([a-z0-9/-]+)(?:\s+(\{.*?\}))?\s+(/?)-->|<(/?)([a-zA-Z][a-zA-Z0-9-]*)((?:"[^"]*"|\'[^\']*\'|[^\'">])*)>~s';
    private const VOID = array('area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr');
    private const STATE = ':(?:hover|focus-visible|focus-within|focus|active|visited)(?![\w(-])';

    /** @var array<string,array{certain:array<string,true>,possible:array<string,true>}> */
    private array $navigations = array();
    /** @var array<string,array<string,true>> Class lists of the elements around a navigation. */
    private array $hosts = array();
    /** @var array<string,true> Classes something other than block markup can place. */
    private array $unplaced = array();

    /**
     * @param list<array<string,mixed>> $assets
     * @param array<mixed> $documents Everything the plan emits: units, menus, runtime declarations and records.
     * @param array<mixed> $metadata Document metadata, whose root classes WordPress prints around every block.
     * @return list<array<string,mixed>>
     */
    public static function prune(array $assets, array $documents, array $metadata = array()): array
    {
        $pruner = new self();
        $pruner->unplaced = self::words($metadata);
        foreach ($assets as $asset) {
            if ('css' === ($asset['kind'] ?? null) || !empty($asset['binary']) || !self::isScriptLike($asset)) continue;
            // A script whose bytes are not inline could name any class.
            if (!is_string($asset['content'] ?? null) || isset($asset['payload_reference'])) return $assets;
            $pruner->unplaced += self::words(array($asset['content']));
        }
        $seen = array();
        array_walk_recursive($documents, static function (mixed $value) use ($pruner, &$seen): void {
            if (!is_string($value) || !str_contains($value, '<!-- wp:') || isset($seen[$hash = hash('xxh128', $value)])) return;
            $seen[$hash] = true;
            $pruner->read($value);
        });
        if (array() === $pruner->navigations) return $assets;
        foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || isset($asset['payload_reference']) || !str_contains($asset['content'], '.' . self::ROOT)) continue;
            $content = $pruner->withoutDeadArms($asset['content']);
            if ($content !== $asset['content']) $asset = CompiledAssets::withRewrittenTextContent($asset, $content);
        }
        unset($asset);
        return $assets;
    }

    /** Collect the navigations in one document and the elements around them. */
    private function read(string $markup): void
    {
        if (!preg_match_all(self::EVENT, $markup, $events, PREG_SET_ORDER)) return;
        $open = array();
        foreach ($events as $event) {
            $block = '' !== $event[2];
            $name = $block ? $event[2] : strtolower($event[6]);
            if ('' !== ($block ? $event[1] : $event[5])) {
                // An unclosed element inside closes with its container.
                for ($index = count($open) - 1; $index >= 0; --$index) {
                    if ($open[$index][0] !== $block || $open[$index][1] !== $name) continue;
                    array_splice($open, $index);
                    break;
                }
                continue;
            }
            if ($block) {
                $attributes = json_decode($event[3] ?? '', true);
                $attributes = is_array($attributes) ? $attributes : array();
                // A renderer can print a class any attribute names.
                $classes = self::words($attributes);
                $type = preg_replace('~^core/~', '', $name);
                $closed = '/' === ($event[4] ?? '');
                if ('navigation' === $type) {
                    $this->navigations[$event[3] ?? ''] ??= array('certain' => self::classSet((string) ($attributes['className'] ?? '')), 'possible' => $classes);
                }
                if ('navigation' === $type || in_array($type, self::INCLUDES, true) || str_contains($type, '/')) {
                    foreach ($open as $container) $this->hosts[implode(' ', array_keys($container[2]))] = $container[2];
                    if ('navigation' !== $type) $this->hosts[implode(' ', array_keys($classes))] = $classes;
                }
                if (!$closed) $open[] = array(true, $name, $classes);
                continue;
            }
            if (in_array($name, self::VOID, true) || str_ends_with($event[7], '/')) continue;
            $classes = preg_match('/\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $event[7], $match) ? html_entity_decode(($match[1] ?? '') . ($match[2] ?? ''), ENT_QUOTES | ENT_HTML5) : '';
            $open[] = array(false, $name, self::classSet($classes));
        }
    }

    /**
     * @param array<mixed> $values
     * @return array<string,true> Every class name any string in `$values` could spell.
     */
    private static function words(array $values): array
    {
        $words = array();
        array_walk_recursive($values, static function (mixed $value) use (&$words): void {
            if (!is_string($value)) return;
            if (preg_match_all('/[\w-]+/', $value, $matches)) foreach ($matches[0] as $word) $words[$word] = true;
            // A name can hold any character but a space: `md:flex`, `w-1/2`, `content-['']`.
            $words += self::classSet($value) + self::classSet(strtr(html_entity_decode($value, ENT_QUOTES | ENT_HTML5), '"\'`\\', '    '));
        });
        return $words;
    }

    /** @return array<string,true> */
    private static function classSet(string $classes): array
    {
        return array_fill_keys(preg_split('/\s+/', $classes, -1, PREG_SPLIT_NO_EMPTY) ?: array(), true);
    }

    /** @param array<string,mixed> $asset */
    private static function isScriptLike(array $asset): bool
    {
        return in_array($asset['kind'] ?? null, array('js', 'script', 'html', 'json'), true)
            || 1 === preg_match('/\.(?:m?js|html?|json)$/i', (string) ($asset['target_path'] ?? $asset['source_path'] ?? ''));
    }

    private function withoutDeadArms(string $css): string
    {
        return (new CssStylesheetTransformer())->transformStyleRules($css, function (string $prelude, string $body): string {
            $rule = $prelude . '{' . $body . '}';
            // A vendor pseudo can make the whole list invalid; removing an
            // arm must never revive a rule the browser drops.
            if (!str_contains($prelude, '.' . self::ROOT) || str_contains($prelude, ':-')) return $rule;
            $arms = CssStylesheetTransformer::splitSelectorList($prelude);
            if (null === $arms) return $rule;
            $kept = array_filter($arms, fn (string $arm): bool => !$this->isDead(trim($arm)));
            if (count($kept) === count($arms)) return $rule;
            return array() === $kept ? '' : implode(',', array_map('trim', $kept)) . '{' . $body . '}';
        });
    }

    private function isDead(string $arm): bool
    {
        // Interaction states never decide where an arm can match, but an
        // exclusion (`:not(.menu:hover)`) without its state says more.
        if (1 === preg_match('/:not\([^()]*[^()]' . self::STATE . '/', $arm)) return false;
        $parsed = CssSelectorMatcher::parse((string) preg_replace(array('/::?(?:before|after)$/', '/(?<!\()' . self::STATE . '/'), '', $arm));
        if (!$parsed['supported']) return false;
        return $this->complexIsDead($parsed);
    }

    /** @param array<string,mixed> $selector */
    private function complexIsDead(array $selector): bool
    {
        foreach ($selector['compounds'] as $index => $compound) {
            if (in_array(self::ROOT, $compound['classes'], true)) {
                $emitted = array_filter($this->navigations, fn (array $navigation): bool => $this->isPossible($compound, $navigation['possible'], $navigation['certain']));
                if (array() === $emitted) return true;
                for ($position = $index - 1; $position >= 0 && in_array($selector['combinators'][$position], array(' ', '>'), true); --$position) {
                    if (!$this->isHosted($selector['compounds'][$position])) return true;
                }
            }
            foreach ($compound['any'] as $group) {
                if (array() === array_filter($group['alternatives'], fn (array $alternative): bool => !$this->complexIsDead($alternative))) return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $compound */
    private function isHosted(array $compound): bool
    {
        if ($compound['root'] || in_array(strtolower((string) $compound['type']), array('html', 'body'), true)) return true;
        foreach ($this->hosts + array('' => array()) as $classes) if ($this->isPossible($compound, $classes, array())) return true;
        return false;
    }

    /**
     * Whether an element with these classes might match the compound. What
     * classes cannot show (type, id, attributes, position) is taken to match.
     *
     * @param array<string,mixed> $compound
     * @param array<string,true> $possible
     * @param array<string,true> $certain
     */
    private function isPossible(array $compound, array $possible, array $certain): bool
    {
        foreach ($compound['classes'] as $class) {
            if (!isset($possible[$class]) && !isset($this->unplaced[$class]) && 1 !== preg_match(self::RENDERED, $class) && !SourceClassIdentity::isContextClass($class)) return false;
        }
        foreach ($compound['not'] as $excluded) {
            if (1 === count($excluded['compounds']) && $this->isCertain($excluded['compounds'][0], $certain)) return false;
        }
        foreach ($compound['any'] as $group) {
            $live = array_filter($group['alternatives'], fn (array $alternative): bool => $this->isPossible($alternative['compounds'][count($alternative['compounds']) - 1], $possible, $certain));
            if (array() === $live) return false;
        }
        return true;
    }

    /**
     * @param array<string,mixed> $compound
     * @param array<string,true> $certain
     */
    private function isCertain(array $compound, array $certain): bool
    {
        // Only class tests are proven by a class list.
        $other = array_filter(array_diff_key($compound, array('classes' => 0, 'any' => 0, 'universal' => 0, 'zero_specificity' => 0)));
        if (array() !== $other || (array() === $compound['classes'] && array() === $compound['any'])) return false;
        foreach ($compound['classes'] as $class) if (!isset($certain[$class]) || isset($this->unplaced[$class])) return false;
        foreach ($compound['any'] as $group) {
            if (array() === array_filter($group['alternatives'], fn (array $alternative): bool => 1 === count($alternative['compounds']) && $this->isCertain($alternative['compounds'][0], $certain))) return false;
        }
        return true;
    }
}
