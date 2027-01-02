<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use function count;
use function is_array;
use function is_string;
use function strlen;

/** Shared author trees and bounded flat syntax memos live with the compiler. */
final class CssRuleTreeCache
{
    private static ?self $current = null;

    /**
     * Memo budgets. A page with a large author stylesheet projects it to
     * long marker-scoped selector lists that several passes split again; a
     * 4 MiB budget filled before the projected stylesheet's preludes were
     * memoized, so each later pass rescanned megabytes of them (#6789).
     */
    public const MAX_MEMO_ENTRIES = 65536;

    public const MAX_MEMO_SCALARS = 524288;

    public const MAX_MEMO_BYTES = 16777216;

    /** One result larger than the former whole budget is never retained. */
    public const MAX_MEMO_ENTRY_BYTES = 4194304;

    /**
     * Source bytes of the trees one cache keeps for text it was not asked to
     * retain. A compose step parses every route's copy of a shared stylesheet
     * at every pass; keeping all of them held each copy's text and offsets
     * until the step ended, so memory grew with routes times sheet size.
     * Trees are pure functions of their text, so an evicted one is reparsed.
     * One tree up to this size is still cached on its own.
     */
    public const MAX_TREE_BYTES = 33554432;

    /**
     * Source bytes all of one cache's unretained trees share. A tree's
     * offsets take about three times its text in heap, and a device-selected
     * capture parses thousands of small route sheets during one compose
     * step: a 32 MiB budget let those trees hold about 100 MB of a 512 MB
     * import (#8039). Past this, the oldest trees go first.
     */
    public const TREE_BUDGET_BYTES = 8388608;

    /** @var array<string, CssRuleTree> */
    private array $trees = array();

    /** @var array<string, true> Exact shared-plan sources, never evicted. */
    private array $retained = array();

    private int $treeBytes = 0;

    /** @var array<string, int> Counts have the same lifetime as their trees. */
    private array $counts = array();

    /** @var array<string, array<string, array<string|int, string|int>|int>> */
    private array $strings = array();
    private int $memoEntries = 0;
    private int $memoScalars = 0;
    private int $memoBytes = 0;

    /**
     * Derived syntax is shared across pages, but never retains nested records,
     * callbacks or page state. Budgets bound even compiles with unique inputs.
     * Variants separate every non-source argument; source keys are exact bytes.
     *
     * @param callable(): (array<string|int, string|int>|int) $parse
     * @return array<string|int, string|int>|int
     */
    public static function memo(string $variant, string $source, callable $parse): array|int
    {
        $cache = self::$current;
        if (null === $cache) return $parse();
        $cache = $cache->shared ?? $cache;
        if (isset($cache->strings[$variant][$source])) return $cache->strings[$variant][$source];
        $result = $parse();
        $scalars = is_array($result) ? count($result) : 1;
        $bytes = strlen($source) + strlen($variant);
        foreach (is_array($result) ? $result : array($result) as $key => $value) {
            $bytes += (is_string($key) ? strlen($key) : 0) + (is_string($value) ? strlen($value) : 0);
        }
        if ($bytes <= self::MAX_MEMO_ENTRY_BYTES && $scalars <= self::MAX_MEMO_SCALARS) {
            // A full memo starts over rather than freezing on its first
            // entries: later passes re-read the sources they just read (each
            // route's copy of a stylesheet), not the ones that filled it.
            if ($cache->memoEntries >= self::MAX_MEMO_ENTRIES || $cache->memoScalars + $scalars > self::MAX_MEMO_SCALARS || $cache->memoBytes + $bytes > self::MAX_MEMO_BYTES) {
                $cache->strings = array();
                $cache->memoEntries = $cache->memoScalars = $cache->memoBytes = 0;
            }
            $cache->strings[$variant][$source] = $result;
            ++$cache->memoEntries;
            $cache->memoScalars += $scalars;
            $cache->memoBytes += $bytes;
        }
        return $result;
    }

    public function __construct(private ?self $shared = null)
    {
    }

    /** Register exact shared-plan source bytes, never transformed or page-owned CSS. */
    public function retain(string $stylesheet): void
    {
        $this->retained[$stylesheet] = true;
        if (isset($this->trees[$stylesheet])) return;
        $this->trees[$stylesheet] = self::$current?->trees[$stylesheet] ?? new CssRuleTree($stylesheet);
        $this->counts[$stylesheet] = self::$current?->counts[$stylesheet] ?? 1;
    }

    public function tree(string $stylesheet): CssRuleTree
    {
        if (isset($this->shared->trees[$stylesheet])) return $this->shared->trees[$stylesheet];
        if (isset($this->trees[$stylesheet])) return $this->trees[$stylesheet];
        $tree = new CssRuleTree($stylesheet);
        $bytes = strlen($stylesheet);
        if ($bytes > self::MAX_TREE_BYTES) return $tree;
        $this->counts[$stylesheet] = ($this->counts[$stylesheet] ?? 0) + 1;
        // Evict the oldest unretained trees, so the budget bounds this cache
        // whatever the number of distinct stylesheets a step reads.
        foreach ($this->trees as $source => $_) {
            if ($this->treeBytes + $bytes <= self::TREE_BUDGET_BYTES) break;
            if (isset($this->retained[$source])) continue;
            $this->treeBytes -= strlen((string) $source);
            unset($this->trees[$source], $this->counts[$source]);
        }
        $this->treeBytes += $bytes;
        return $this->trees[$stylesheet] = $tree;
    }

    public static function parse(string $stylesheet, ?self $fallback = null): CssRuleTree
    {
        return (self::$current ?? $fallback ?? new self())->tree($stylesheet);
    }

    /** Drop derived syntax at a phase boundary; keep explicitly retained author trees. */
    public static function releaseWorkingSet(): void
    {
        $cache = self::$current;
        if (null === $cache) return;
        $cache->trees = array_intersect_key($cache->trees, $cache->retained);
        $cache->counts = array_intersect_key($cache->counts, $cache->retained);
        $cache->treeBytes = 0;
        $memo = $cache->shared ?? $cache;
        $memo->strings = array();
        $memo->memoEntries = $memo->memoScalars = $memo->memoBytes = 0;
    }

    public function run(callable $operation): mixed
    {
        if (self::$current?->shared === $this) return $operation();
        return $this->runPage($operation);
    }

    /** A fresh memo even inside a batch; finally releases intermediates on errors too. */
    public function runPage(callable $operation): mixed
    {
        $previous = self::$current;
        self::$current = new self($this);
        try {
            return $operation();
        } finally {
            self::$current = $previous;
        }
    }

    /** @return array<string, int> Shared-source tokenizations only; no page source is retained for instrumentation. */
    public function tokenizations(): array
    {
        return $this->counts;
    }
}
