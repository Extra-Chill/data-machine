<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

use function count;
use function strlen;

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

    /** Whether any prelude is invalid or unbalanced, so that most sheets need not ask about each rule. */
    public function hasDoubtfulPreludes(): bool
    {
        return array() !== $this->invalidPreludes || array() !== $this->unbalancedPreludes;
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

    /**
     * The source read as a declaration list (a rule body or a `style`
     * attribute) without the rules nested in it. `color:red;& > p{margin:0}`
     * reads as `color:red;`: a nested rule's declarations apply to the
     * elements it selects. A custom property whose value is a `{}` block is
     * a declaration and stays.
     */
    public function declarationText(): string
    {
        $text = '';
        $offset = 0;
        foreach ($this->rules() as ['start' => $start, 'boundary' => $boundary, 'end' => $end]) {
            if ('{' !== $this->source[$boundary] || self::isCustomPropertyPrelude(substr($this->source, $start, $boundary - $start))) continue;
            $text .= substr($this->source, $offset, $start - $offset);
            $offset = $end + 1;
        }
        return $text . substr($this->source, $offset);
    }

    /** Whether a `{` follows a custom property name (`--x: {...}`) rather than a nested rule's prelude. */
    public static function isCustomPropertyPrelude(string $prelude): bool
    {
        return 1 === preg_match('/^(?:\s|\/\*.*?\*\/)*--[^\s:]+\s*:/s', $prelude);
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
        $this->rules[] = $start;
        $this->rules[] = $boundary;
        $this->rules[] = $end;
        $this->rules[] = -1;
    }

    public function __construct(public readonly string $source)
    {
        $state = CssSyntaxScanner::state();
        $atTop = true;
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
            if ($atTop) {
                $offset += strcspn($source, "\\\"'/()[]{};", $offset);
                if ($offset >= $length) break;
                $character = $source[$offset];
                if ('{' !== $character && '}' !== $character && ';' !== $character && 1 === preg_match(CssSyntaxScanner::OPAQUE_RUN, $source, $run, 0, $offset)) {
                    $offset += strlen($run[0]);
                    if ($offset >= $length) break;
                    $character = $source[$offset];
                }
            } else {
                $offset = CssSyntaxScanner::inertEnd($source, $offset, $state, 0 === $state['parens'] && 0 === $state['brackets'] ? '{};' : '');
                if ($offset >= $length) break;
                $character = $source[$offset];
            }
            if ('{' === $character || '}' === $character || ';' === $character) {
                if ('{' === $character) {
                    if ($unbalanced) $this->unbalancedPreludes[$start] = true;
                    if (1 === preg_match(CssSyntaxScanner::FLAT_BLOCK, $source, $block, 0, $offset + 1)) {
                        // rules() reads its statements when asked for them.
                        $end = $offset + strlen($block[0]);
                        $this->ends[$offset] = $end;
                        $this->append($scope, $start, $offset, $end);
                        $offset = $end;
                        $start = $end + 1;
                    } else {
                        $stack[] = array($scope, $start, $offset);
                        $scope = $offset;
                        $start = $offset + 1;
                    }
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
            $atTop = CssSyntaxScanner::isTopLevel($state);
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

    /** Whether the block holds a rule or statement the tree recorded: a block without another block never holds a rule. */
    public function holdsRecords(int $scope): bool
    {
        return isset($this->heads[$scope]);
    }

    /** @return iterable<array{start:int, boundary:int, end:int}> Ephemeral visitor records, not retained nodes. */
    public function rules(int $scope = -1): iterable
    {
        if ($scope >= 0 && !isset($this->heads[$scope]) && isset($this->ends[$scope])) {
            $inner = $scope + 1;
            foreach ((new self(substr($this->source, $inner, $this->ends[$scope] - $inner)))->rules() as $rule) {
                yield array('start' => $inner + $rule['start'], 'boundary' => $inner + $rule['boundary'], 'end' => $inner + $rule['end']);
            }
            return;
        }
        for ($index = $this->heads[$scope] ?? -1; -1 !== $index; $index = $this->rules[$index + 3]) {
            yield array('start' => $this->rules[$index], 'boundary' => $this->rules[$index + 1], 'end' => $this->rules[$index + 2]);
        }
    }
}
