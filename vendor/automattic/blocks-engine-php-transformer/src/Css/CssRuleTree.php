<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/** Immutable source offsets from one tokenization, including opaque declaration blocks. */
final class CssRuleTree
{
    public readonly bool $wellFormed;

    /**
     * Whether the block structure parsed, allowing stray root `}` tokens.
     * CSS Syntax error recovery makes such a `}` part of the following
     * qualified rule's prelude, invalidating only that rule.
     */
    public readonly bool $recoverable;

    /** @var array<int, true> Root rule starts whose prelude holds a stray `}`. */
    private array $invalidPreludes = array();

    public function hasInvalidPrelude(int $start): bool
    {
        return isset($this->invalidPreludes[$start]);
    }

    /** @var array<int, true> Block prelude offsets with an unmatched `)` or `]`. */
    private array $unbalancedPreludes = array();

    // At a recorded boundary the scanner is back at top level. Only the
    // unmatched closing tokens tolerated by the tree need separate tracking.
    public function hasUnbalancedPrelude(int $start): bool
    {
        return isset($this->unbalancedPreludes[$start]);
    }

    /** @var array<int, int> */
    private array $ends = array();

    public function blockEnd(int $opening): ?int
    {
        return $this->ends[$opening] ?? null;
    }

    /** @var list<int> Packed start, boundary, end, next-index records. */
    private array $rules = array();

    /** @var array<int, int> First record by enclosing brace (-1 for root). */
    private array $heads = array();

    /** @var array<int, int> Last record by enclosing brace. */
    private array $tails = array();

    private function append(int $scope, int $start, int $boundary, int $end): void
    {
        $index = count($this->rules);
        if (isset($this->tails[$scope])) $this->rules[$this->tails[$scope] + 3] = $index;
        else $this->heads[$scope] = $index;
        $this->tails[$scope] = $index;
        array_push($this->rules, $start, $boundary, $end, -1);
    }

    public function __construct(public readonly string $source)
    {
        $state = CssSyntaxScanner::state();
        $stack = array();
        $scope = -1;
        $start = 0;
        $valid = true;
        $stray = false;
        $unbalanced = false;
        $length = strlen($source);
        for ($offset = 0; $offset < $length;) {
            // Braces and semicolons can only end an inert run at top level:
            // groups omit those stops, and inertEnd ignores stops in literals.
            $stops = 0 === $state['parens'] && 0 === $state['brackets'] ? '{};' : '';
            $offset = CssSyntaxScanner::inertEnd($source, $offset, $state, $stops);
            if ($offset >= $length) break;
            $character = $source[$offset];
            if ('{' === $character || '}' === $character || ';' === $character) {
                if ('{' === $character) {
                    if ($unbalanced) $this->unbalancedPreludes[$start] = true;
                    $stack[] = array($scope, $start, $offset);
                    $scope = $offset;
                    $start = $offset + 1;
                } elseif ('}' === $character) {
                    if (!$stack) {
                        // Stays in the prelude of the rule that follows.
                        $stray = true;
                        $this->invalidPreludes[$start] = true;
                        ++$offset;
                        continue;
                    }
                    [$scope, $start, $boundary] = array_pop($stack);
                    $this->ends[$boundary] = $offset;
                    $this->append($scope, $start, $boundary, $offset);
                    $start = $offset + 1;
                } else {
                    $this->append($scope, $start, $offset, $offset);
                    // A `;` does not end a root qualified-rule prelude, so the
                    // stray `}` still invalidates the next block rule.
                    if (isset($this->invalidPreludes[$start])) $this->invalidPreludes[$offset + 1] = true;
                    $start = $offset + 1;
                }
                $unbalanced = false;
                ++$offset;
                continue;
            }
            $next = CssSyntaxScanner::consume($source, $offset, $state);
            // A stray `)` or `]` invalidates its declaration or prelude, not
            // the block structure. E.g. an unquoted url() can leave one behind.
            if (null === $next) {
                if (')' !== $character && ']' !== $character) { $valid = false; break; }
                $unbalanced = true;
                $next = $offset + 1;
            }
            $offset = $next;
        }
        $this->tails = array();
        $this->recoverable = $valid && !$stack && CssSyntaxScanner::isComplete($state);
        $this->wellFormed = $this->recoverable && !$stray;
    }

    /** @var list<int>|null Root rule starts, ascending: root rules are disjoint and appended in source order. */
    private ?array $rootStarts = null;

    /** @var list<int> Root rule boundaries, parallel to {@see $rootStarts}. */
    private array $rootBoundaries = array();

    public function nextBoundary(int $offset): ?int
    {
        if (null === $this->rootStarts) {
            $this->rootStarts = array();
            foreach ($this->rules() as $rule) {
                $this->rootStarts[] = $rule['start'];
                $this->rootBoundaries[] = $rule['boundary'];
            }
        }
        $low = 0;
        $high = count($this->rootStarts);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($this->rootStarts[$middle] < $offset) $low = $middle + 1;
            else $high = $middle;
        }
        return $this->rootBoundaries[$low] ?? null;
    }

    /** @return iterable<array{start:int, boundary:int, end:int}> Ephemeral visitor records, not retained nodes. */
    public function rules(int $scope = -1): iterable
    {
        for ($index = $this->heads[$scope] ?? -1; -1 !== $index; $index = $this->rules[$index + 3]) {
            yield array('start' => $this->rules[$index], 'boundary' => $this->rules[$index + 1], 'end' => $this->rules[$index + 2]);
        }
    }
}
