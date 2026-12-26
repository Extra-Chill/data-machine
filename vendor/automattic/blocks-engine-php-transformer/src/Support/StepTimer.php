<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Support;

use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;

/** Ordered, exclusive wall-clock timings; repeated steps accumulate calls. */
final class StepTimer
{
    /** @var array<string,array{step:string,ms:float,calls:int}> */
    private array $steps = array();
    private string $active;
    private int $since;
    private int $startedAt;
    private ?\Closure $observer = null;
    private ?\Closure $progressObserver = null;

    /**
     * Observe subsequent step entries and, optionally, counted work within steps.
     *
     * @param null|callable(string):void $observer
     * @param null|callable(string,int,int):void $progressObserver
     */
    public function setObserver(?callable $observer, ?callable $progressObserver = null): void
    {
        $this->observer = null === $observer ? null : $observer(...);
        $this->progressObserver = null === $progressObserver ? null : $progressObserver(...);
    }

    public function observesProgress(): bool
    {
        return null !== $this->progressObserver;
    }

    public function __construct(string $step)
    {
        $this->startedAt = $this->since = hrtime(true);
        $this->active = $step;
        $this->enter($step);
    }

    private function enter(string $step): void
    {
        $this->steps[$step] ??= array('step' => $step, 'ms' => 0.0, 'calls' => 0);
        ++$this->steps[$step]['calls'];
    }

    public function start(string $step): void
    {
        $now = hrtime(true);
        $this->steps[$this->active]['ms'] += ($now - $this->since) / 1000000;
        $this->since = $now;
        $this->active = $step;
        $this->enter($step);
        $this->observer?->__invoke($step);
    }

    /** Report a work count without entering a new timing step. */
    public function progress(string $step, int $done, int $total): void
    {
        $this->progressObserver?->__invoke($step, $done, $total);
    }

    /**
     * @template T
     * @param callable():T $work
     * @return T
     */
    public function measure(string $step, callable $work): mixed
    {
        $previous = $this->active;
        $this->start($step);
        try {
            return $work();
        } finally {
            $this->start($previous);
            // Resuming a parent is not another invocation.
            --$this->steps[$previous]['calls'];
        }
    }

    /** Attach observations only after canonical reports and plans are built. */
    public function result(TransformerResult $result): TransformerResult
    {
        $now = hrtime(true);
        $this->steps[$this->active]['ms'] += ($now - $this->since) / 1000000;
        $this->since = $now;
        return $result->withMetrics(array_merge($result->metrics, array(
            'transform_duration_ms' => ($now - $this->startedAt) / 1000000,
            'step_timings' => array_values($this->steps),
        )));
    }
}
