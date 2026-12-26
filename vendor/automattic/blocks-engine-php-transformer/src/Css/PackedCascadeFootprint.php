<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Css;

/**
 * Fold-local vocabulary for cascade targets and property families.
 * Each bank starts with its id, payload byte count and union of all masks,
 * followed by sorted (target id, mask) pairs, all little-endian 32-bit words.
 */
final class PackedCascadeFootprint
{
    /** @var array<string,int> */
    private array $families = array();
    /** @var array<string,int> */
    private array $specialTargets = array();

    /**
     * A sheet can declare arbitrarily many custom properties. Allocate more
     * 32-bit banks rather than treating an overflowing family as a wildcard.
     * Bank zero is reserved for the actual wildcard (`all`).
     *
     * @param array<string,true> $families
     * @return array<int,int>
     */
    public function masks(array $families): array
    {
        if (isset($families['*'])) return array(0 => 1);
        $masks = array();
        foreach ($families as $family => $_) {
            $bit = $this->families[$family] ??= count($this->families);
            $bank = 1 + intdiv($bit, 32);
            $masks[$bank] = ($masks[$bank] ?? 0) | (1 << ($bit % 32));
        }
        return $masks;
    }

    /** @param list<array{arms:array<string|int,string>,masks:array<int,int>}> $rules */
    public function build(array $rules, RouteSelectorMatchIndex $index, string $owner): ?string
    {
        $banks = array();
        foreach ($rules as ['arms' => $arms, 'masks' => $masks]) {
            $targets = CssStylesheetTransformer::cascadeArmTargets($index, $owner, $arms);
            if (null === $targets) return null;
            foreach ($targets as $target => $_) {
                // Ordinals start at zero; allocate pseudo-elements and named
                // keyframes from the other end of the unsigned 32-bit space.
                $id = is_int($target) ? $target : ($this->specialTargets[$target] ??= 0xffffffff - count($this->specialTargets));
                foreach ($masks as $bank => $mask) $banks[$bank][$id] = ($banks[$bank][$id] ?? 0) | $mask;
            }
        }
        ksort($banks, SORT_NUMERIC);
        $packed = '';
        foreach ($banks as $bank => $targets) {
            ksort($targets, SORT_NUMERIC);
            $summary = 0;
            $words = array();
            foreach ($targets as $id => $mask) {
                $summary |= $mask;
                $words[] = $id;
                $words[] = $mask;
            }
            $packed .= pack('V*', $bank, count($words) * 4, $summary, ...$words);
        }
        return $packed;
    }

    public static function overlaps(string $first, string $second): bool
    {
        if ('' === $first || '' === $second) return false;
        if ($first === $second) return true;
        $aLength = strlen($first);
        $bLength = strlen($second);
        // Check wildcard rows against every bank, then merge equal banks.
        $aWildcard = self::wildcardEnd($first);
        $bWildcard = self::wildcardEnd($second);
        if ($aWildcard && self::overlapsWildcard($first, $aWildcard, $second)) return true;
        if ($bWildcard && self::overlapsWildcard($second, $bWildcard, $first)) return true;
        $a = $aWildcard;
        $b = $bWildcard;
        while ($a < $aLength && $b < $bLength) {
            ['bank' => $aBank, 'size' => $aSize, 'summary' => $aMask] = unpack('Vbank/Vsize/Vsummary', $first, $a);
            ['bank' => $bBank, 'size' => $bSize, 'summary' => $bMask] = unpack('Vbank/Vsize/Vsummary', $second, $b);
            $aEnd = $a + 12 + $aSize;
            $bEnd = $b + 12 + $bSize;
            if ($aBank === $bBank && 0 !== ($aMask & $bMask) && self::merge($first, $a + 12, $aEnd, $second, $b + 12, $bEnd, false)) return true;
            if ($aBank <= $bBank) $a = $aEnd;
            if ($aBank >= $bBank) $b = $bEnd;
        }
        return false;
    }

    private static function wildcardEnd(string $packed): int
    {
        ['bank' => $bank, 'size' => $size] = unpack('Vbank/Vsize', $packed);
        return 0 === $bank ? 12 + $size : 0;
    }

    private static function overlapsWildcard(string $wildcard, int $end, string $other): bool
    {
        for ($offset = 0, $length = strlen($other); $offset < $length; $offset = $next) {
            $next = $offset + 12 + unpack('Vsize', $other, $offset + 4)['size'];
            if (self::merge($wildcard, 12, $end, $other, $offset + 12, $next, true)) return true;
        }
        return false;
    }

    private static function merge(string $first, int $a, int $aEnd, string $second, int $b, int $bEnd, bool $wildcard): bool
    {
        ['id' => $aId, 'mask' => $aMask] = unpack('Vid/Vmask', $first, $a);
        ['id' => $bId, 'mask' => $bMask] = unpack('Vid/Vmask', $second, $b);
        while (true) {
            if ($aId === $bId && ($wildcard || 0 !== ($aMask & $bMask))) return true;
            $advanceA = $aId <= $bId;
            if ($bId <= $aId) {
                $b += 8;
                if ($b >= $bEnd) return false;
                ['id' => $bId, 'mask' => $bMask] = unpack('Vid/Vmask', $second, $b);
            }
            if ($advanceA) {
                $a += 8;
                if ($a >= $aEnd) return false;
                ['id' => $aId, 'mask' => $aMask] = unpack('Vid/Vmask', $first, $a);
            }
        }
    }
}
