<?php
/**
 * Songkick handler test double.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Core\ExecutionContext;
use DataMachineEvents\Steps\EventImport\Handlers\Songkick\Songkick;

/** Real HTTP and parsing; only the politeness sleep and metrics sink are captured. */
class SongkickTestDouble extends Songkick {

	/** @var int[] */
	public static array $pauses = array();

	/** @var array<int, array> */
	public static array $metrics = array();

	protected function pause( int $milliseconds ): void {
		self::$pauses[] = $milliseconds;
	}

	protected function recordSourceMetrics( ExecutionContext $context, array $metrics ): void {
		self::$metrics[] = $metrics;
		parent::recordSourceMetrics( $context, $metrics );
	}
}
