<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/** Tracks bindings and colour refusals across markup and stylesheet passes. @internal */
final class PresetBindingTally
{
    public int $bound = 0;

    /**
     * Colour values found unbound, by reason, while `$refusals` is
     * collecting; see refusals().
     *
     * @var array<string,int>|null
     */
    public ?array $refusals = null;

    public function refuse(?string $reason): void
    {
        if (null !== $this->refusals && null !== $reason) $this->refusals[$reason] = ($this->refusals[$reason] ?? 0) + 1;
    }
}
