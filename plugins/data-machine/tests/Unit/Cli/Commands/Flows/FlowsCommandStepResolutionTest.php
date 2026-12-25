<?php
/**
 * Tests for implicit step selection in the flows CLI.
 *
 * @package DataMachine\Tests\Unit\Cli\Commands\Flows
 */

namespace DataMachine\Tests\Unit\Cli\Commands\Flows;

use DataMachine\Cli\Commands\Flows\FlowsCommand;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class FlowsCommandStepResolutionTest extends TestCase {

	/**
	 * @dataProvider step_resolution_cases
	 */
	public function test_resolve_handler_step( array $config, bool $include_step_settings, ?string $step_id, ?string $error ): void {
		$resolver = new ReflectionMethod( FlowsCommand::class, 'resolveHandlerStepFromConfig' );
		$this->assertSame(
			array( 'step_id' => $step_id, 'error' => $error ),
			$resolver->invoke( null, $config, $include_step_settings )
		);
	}

	public static function step_resolution_cases(): array {
		$system_task = array(
			'dispatch_step' => array(
				'step_type'          => 'system_task',
				'flow_step_settings' => array( 'task_type' => 'dispatch_message' ),
			),
		);
		$handler     = array(
			'fetch_step' => array(
				'step_type'     => 'fetch',
				'handler_slugs' => array( 'rss' ),
			),
		);
		$ai          = array( 'ai_step' => array( 'step_type' => 'ai' ) );

		return array(
			'update selects the only system task' => array( $system_task, true, 'dispatch_step', null ),
			'update selects the only handler'     => array( $handler, true, 'fetch_step', null ),
			'update lists all eligible steps'     => array(
				$handler + $system_task,
				true,
				null,
				'Flow has multiple steps that accept --handler-config. Use --step=<id> to specify. Available: fetch_step, dispatch_step',
			),
			'update rejects AI-only flows'        => array( $ai, true, null, 'Flow has no steps that accept --handler-config' ),
			'handler mutations ignore tasks'      => array( $handler + $system_task, false, 'fetch_step', null ),
			'handler mutations require a handler' => array( $system_task, false, null, 'Flow has no handler steps' ),
		);
	}
}
