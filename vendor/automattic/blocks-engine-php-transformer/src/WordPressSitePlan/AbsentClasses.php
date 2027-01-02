<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;

/**
 * The classes one route cannot carry, tested against the selectors of a sheet
 * many routes share. What a selector names and weighs depends on its text
 * alone, so it is read once and each route's classes are looked up in that
 * reading ({@see AbsentCarrierSelectors::withoutArmsRequiring()}).
 *
 * An instance serves one sheet and is released with it. Past
 * {@see MAX_BYTES} nothing more is remembered: every route reads the sheet in
 * the same order, so evicting would leave each route none of the readings it
 * is about to need.
 */
final class AbsentClasses
{
    /** Estimated heap the remembered readings may take. */
    private const MAX_BYTES = 16777216;
    /** Estimated heap of an entry, and of each class it names, beside its text. */
    private const ENTRY_BYTES = 512;
    private const CLASS_BYTES = 80;

    /** @var array<string,true> */
    private array $absent = array();
    private ?string $sheet = null;
    /** @var array<string,true> */
    private array $sheetClasses = array();
    /** @var array<string,array<string,true>> Selector list => the classes it names. */
    private array $lists = array();
    /** @var array<int,array<string,array{classes:array<string,true>,required:string}>> By pruning mode, then selector. */
    private array $selectors = array();
    /** @var array<string,array{ids:int,classes:int,types:int}|false> */
    private array $weights = array();
    private int $bytes = 0;

    /**
     * @param string $spelling Pattern capturing each class selector's spelling.
     * @param bool $withoutComments Whether a class spelled in a comment is no class.
     */
    public function __construct(private readonly string $spelling, private readonly bool $withoutComments)
    {
    }

    /** @param array<string,true> $absent Class spellings the next route cannot carry. */
    public function select(array $absent): self
    {
        $this->absent = $absent;
        return $this;
    }

    public function requires(string $text): bool
    {
        return $this->names($this->classes($text));
    }

    /** {@see requires()} of a whole stylesheet; only the last one read is held. */
    public function sheetRequires(string $css): bool
    {
        if ($css !== $this->sheet) {
            $this->sheetClasses = $this->classes($css);
            $this->sheet = $css;
        }
        return $this->names($this->sheetClasses);
    }

    /** {@see requires()} of a rule's selector list, read once. */
    public function listRequires(string $prelude): bool
    {
        $classes = $this->lists[$prelude] ?? null;
        if (null === $classes) {
            $classes = $this->classes($prelude);
            if ($this->remember($prelude, count($classes))) $this->lists[$prelude] = $classes;
        }
        return $this->names($classes);
    }

    /**
     * What $selector requires when none of the texts its pruning tests names
     * an absent class, so pruning leaves it as it is; false when one does and
     * the selector has no argument that could change what it requires, so it
     * cannot match; null when the selector has to be pruned to know. $read prunes the selector with
     * the given predicate, which finds no class absent, and returns what the
     * selector requires. Recording the tested texts, rather than reading the
     * selector's own, keeps what pruning makes of comments and quoted text,
     * and of the classes it joins from the pieces around an argument.
     * Readings are kept per $mode, since what pruning tests depends on it.
     *
     * @param \Closure(\Closure(string):bool):string $read
     */
    public function unchangedRequirement(string $selector, int $mode, \Closure $read): string|false|null
    {
        $reading = $this->selectors[$mode][$selector] ?? null;
        if (null === $reading) {
            if ($this->bytes >= self::MAX_BYTES) return null;
            $classes = array();
            $required = $read(function (string $text) use (&$classes): bool {
                $classes += $this->classes($text);
                return false;
            });
            $reading = array('classes' => $classes, 'required' => $required);
            if ($this->remember($selector . $required, count($classes))) $this->selectors[$mode][$selector] = $reading;
        }
        if (!$this->names($reading['classes'])) return $reading['required'];
        return str_contains($selector, '(') ? null : false;
    }

    /** @return array{ids:int,classes:int,types:int}|null Null when the selector is not supported. */
    public function weight(string $selector): ?array
    {
        $weight = $this->weights[$selector] ?? null;
        if (null === $weight) {
            $weight = self::selectorWeight($selector) ?? false;
            if ($this->remember($selector, 0)) $this->weights[$selector] = $weight;
        }
        return $weight ?: null;
    }

    /** @return array{ids:int,classes:int,types:int}|null Null when the selector is not supported. */
    public static function selectorWeight(string $selector): ?array
    {
        $parsed = CssSelectorMatcher::parse($selector);
        return ($parsed['supported'] ?? false) ? CssSelectorMatcher::specificityCounts($parsed) : null;
    }

    private function remember(string $text, int $classes): bool
    {
        $bytes = strlen($text) + self::ENTRY_BYTES + $classes * self::CLASS_BYTES;
        if ($this->bytes + $bytes > self::MAX_BYTES) {
            // Full: later selectors are pruned without a reading of their own.
            $this->bytes = self::MAX_BYTES;
            return false;
        }
        $this->bytes += $bytes;
        return true;
    }

    /** @return array<string,true> */
    private function classes(string $text): array
    {
        if ($this->withoutComments) $text = CssSyntaxScanner::withoutComments($text);
        return preg_match_all($this->spelling, $text, $found) > 0 ? array_fill_keys($found[1], true) : array();
    }

    /** @param array<string,true> $classes */
    private function names(array $classes): bool
    {
        foreach ($classes as $class => $_) if (isset($this->absent[$class])) return true;
        return false;
    }
}
