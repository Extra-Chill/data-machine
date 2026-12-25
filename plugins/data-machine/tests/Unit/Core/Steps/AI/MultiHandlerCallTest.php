<?php
/**
 * Tests for the opt-in `max_handler_calls` AI step setting.
 *
 * Covers default single-call behavior, multi-call packet emission through the
 * AI -> handler-step transition into the downstream upsert step, and the cap.
 *
 * @package DataMachine\Tests\Unit\Core\Steps\AI
 */

namespace DataMachine\Tests\Unit\Core\Steps\AI;

use DataMachine\Abilities\Engine\ExecuteStepAbility;
use DataMachine\Core\EngineData;
use DataMachine\Core\Steps\AI\AIStep;
use DataMachine\Core\Steps\AI\HandlerCallLimit;
use DataMachine\Core\Steps\Upsert\UpsertStep;
use DataMachine\Engine\AI\DataMachineHandlerCompletionPolicy;
use DataMachine\Engine\AI\Tools\ToolExecutor;
use ReflectionMethod;
use WP_UnitTestCase;

use function DataMachine\Engine\AI\datamachine_resolve_completion_policy;

class MultiHandlerCallTest extends WP_UnitTestCase {

	private const HANDLER = 'upsert_record';

	private function tools(): array {
		return array(
			self::HANDLER => array(
				'handler'        => self::HANDLER,
				'handler_config' => array(),
			),
		);
	}

	private function handlerResult( string $title, int $post_id, int $turn = 1 ): array {
		return array(
			'tool_name'       => self::HANDLER,
			'result'          => array(
				'success' => true,
				'result'  => array( 'post_id' => $post_id ),
			),
			'parameters'      => array( 'title' => $title ),
			'is_handler_tool' => true,
			'turn_count'      => $turn,
		);
	}

	private function processLoopResults( array $tool_execution_results, array $payload_overrides = array() ): array {
		$method = new ReflectionMethod( AIStep::class, 'processLoopResults' );
		$method->setAccessible( true );

		$loop_result = array(
			'messages'               => array(
				array(
					'role'    => 'user',
					'content' => 'Process the input',
				),
				array(
					'role'    => 'assistant',
					'content' => 'Done.',
				),
			),
			'tool_execution_results' => $tool_execution_results,
		);

		$input_packets = array(
			array(
				'type'     => 'fetch',
				'data'     => array( 'title' => 'Input' ),
				'metadata' => array( 'source_type' => 'test_source' ),
			),
		);

		$payload = array_merge( array( 'flow_step_id' => 'ai_step_1' ), $payload_overrides );

		return $method->invoke( null, $loop_result, $input_packets, $payload, $this->tools() );
	}

	private function routeToUpsert( array $ai_packets ): array {
		return ExecuteStepAbility::resolveTransitionRoute(
			array( 'step_type' => 'ai' ),
			array(
				'step_type'     => 'upsert',
				'handler_slugs' => array( self::HANDLER ),
			),
			$ai_packets
		);
	}

	private function runUpsertStep( array $packets ): array {
		$flow_step_id = 'upsert_step_1';
		$engine       = new EngineData(
			array(
				'job'         => array(
					'job_id'      => 321,
					'flow_id'     => 1,
					'pipeline_id' => 1,
				),
				'flow_config' => array(
					$flow_step_id => array(
						'step_type'       => 'upsert',
						'handler_slugs'   => array( self::HANDLER ),
						'handler_configs' => array(),
					),
				),
			),
			321
		);

		$result = ( new UpsertStep() )->execute(
			array(
				'job_id'       => 321,
				'flow_step_id' => $flow_step_id,
				'data'         => $packets,
				'engine'       => $engine,
			)
		);

		$packets = is_array( $result['packets'] ?? null ) ? $result['packets'] : array();

		return array_values(
			array_filter(
				$packets,
				static fn( $packet ) => 'upsert' === ( $packet['type'] ?? '' )
			)
		);
	}

	private function handlerPackets( array $packets ): array {
		return array_values(
			array_filter(
				$packets,
				static fn( $packet ) => 'ai_handler_complete' === ( $packet['type'] ?? '' )
			)
		);
	}

	// ---------------------------------------------------------------------
	// Setting normalization.
	// ---------------------------------------------------------------------

	public function test_setting_defaults_to_one_and_flow_overrides_pipeline(): void {
		$this->assertSame( 1, HandlerCallLimit::resolve( array(), array() ) );
		$this->assertSame( 4, HandlerCallLimit::resolve( array(), array( 'max_handler_calls' => 4 ) ) );
		$this->assertSame( 12, HandlerCallLimit::resolve( array( 'max_handler_calls' => 12 ), array( 'max_handler_calls' => 4 ) ) );
		$this->assertSame( 1, HandlerCallLimit::resolve( array( 'max_handler_calls' => 'nope' ) ) );
		$this->assertSame( 7, HandlerCallLimit::normalize( '7' ) );
	}

	public function test_setting_rejects_out_of_range_values(): void {
		foreach ( array( 0, -1, HandlerCallLimit::MAX_LIMIT + 1, 2.5, 'abc', array() ) as $invalid ) {
			try {
				HandlerCallLimit::normalize( $invalid );
				$this->fail( 'Expected rejection for ' . wp_json_encode( $invalid ) );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertStringContainsString( 'max_handler_calls', $e->getMessage() );
			}
		}
	}

	// ---------------------------------------------------------------------
	// (1) Default single-call behavior unchanged.
	// ---------------------------------------------------------------------

	public function test_default_policy_completes_on_first_handler_call(): void {
		$policy   = datamachine_resolve_completion_policy( array( 'pipeline' ), array( 'configured_handler_slugs' => array( self::HANDLER ) ) );
		$decision = $policy->recordToolResult( self::HANDLER, $this->tools()[ self::HANDLER ], array( 'success' => true ), array( 'mode' => 'pipeline' ), 1 );

		$this->assertInstanceOf( DataMachineHandlerCompletionPolicy::class, $policy );
		$this->assertTrue( $decision->isComplete() );
		$this->assertStringContainsString( 'All configured handlers executed', $decision->message() );
	}

	public function test_default_mode_emits_no_call_identity_and_collapses_to_one_record(): void {
		$packets = $this->processLoopResults(
			array(
				$this->handlerResult( 'First', 11 ),
				$this->handlerResult( 'Second', 12 ),
			)
		);

		foreach ( $this->handlerPackets( $packets ) as $packet ) {
			$this->assertArrayNotHasKey( 'handler_call_key', $packet['metadata'] );
		}

		$route = $this->routeToUpsert( $packets );
		$this->assertSame( 'inline', $route['mode'] );
		$this->assertCount( 1, $route['packets'], 'Default flows keep one handler result per input packet.' );

		$upserts = $this->runUpsertStep( $route['packets'] );
		$this->assertCount( 1, $upserts );
	}

	public function test_default_execution_key_is_tool_name(): void {
		$this->assertSame( self::HANDLER, ToolExecutor::packetExecutionKey( self::HANDLER, $this->tools()[ self::HANDLER ], array( 'title' => 'A' ), array() ) );
		$this->assertSame( self::HANDLER, ToolExecutor::packetExecutionKey( self::HANDLER, $this->tools()[ self::HANDLER ], array( 'title' => 'A' ), array( 'max_handler_calls' => 1 ) ) );
	}

	// ---------------------------------------------------------------------
	// (2) Opt-in multi-call produces N packets handled downstream.
	// ---------------------------------------------------------------------

	public function test_multi_call_policy_continues_until_natural_completion(): void {
		$policy = datamachine_resolve_completion_policy(
			array( 'pipeline' ),
			array(
				'configured_handler_slugs' => array( self::HANDLER ),
				'max_handler_calls'        => 5,
			)
		);

		for ( $call = 1; $call <= 3; $call++ ) {
			$decision = $policy->recordToolResult( self::HANDLER, $this->tools()[ self::HANDLER ], array( 'success' => true ), array( 'mode' => 'pipeline' ), $call );
			$this->assertFalse( $decision->isComplete(), "Call {$call} must not end the conversation." );
			$this->assertSame( $call, $decision->context()['handler_call_count'] ?? null );
		}

		$natural = $policy->recordNaturalCompletion( array(), 'All records submitted.', array( 'mode' => 'pipeline' ), 4 );
		$this->assertTrue( $natural->isComplete() );
	}

	public function test_multi_call_emits_one_packet_per_call_and_upsert_handles_each(): void {
		$packets = $this->processLoopResults(
			array(
				$this->handlerResult( 'First', 21, 1 ),
				$this->handlerResult( 'Second', 22, 2 ),
				$this->handlerResult( 'Third', 23, 3 ),
			),
			array( 'max_handler_calls' => 5 )
		);

		$handler_packets = $this->handlerPackets( $packets );
		$this->assertCount( 3, $handler_packets );
		$this->assertSame( array( 1, 2, 3 ), array_column( array_column( $handler_packets, 'metadata' ), 'handler_call_index' ) );
		$this->assertCount( 3, array_unique( array_column( array_column( $handler_packets, 'metadata' ), 'handler_call_key' ) ) );

		$route = $this->routeToUpsert( $packets );
		$this->assertSame( 'inline', $route['mode'] );
		$this->assertCount( 3, $route['packets'] );

		$upserts = $this->runUpsertStep( $route['packets'] );
		$this->assertCount( 3, $upserts, 'Downstream upsert step records every handler call.' );
		$post_ids = array_map( static fn( $packet ) => $packet['metadata']['tool_result_data']['post_id'] ?? null, $upserts );
		sort( $post_ids );
		$this->assertSame( array( 21, 22, 23 ), $post_ids );
	}

	public function test_multi_call_collapses_exact_repeat_calls(): void {
		$packets = $this->processLoopResults(
			array(
				$this->handlerResult( 'Same', 31, 1 ),
				$this->handlerResult( 'Same', 31, 2 ),
				$this->handlerResult( 'Other', 32, 3 ),
			),
			array( 'max_handler_calls' => 5 )
		);

		$this->assertCount( 2, $this->handlerPackets( $packets ) );
	}

	public function test_multi_call_execution_keys_are_per_call(): void {
		$payload = array( 'max_handler_calls' => 3 );
		$tool    = $this->tools()[ self::HANDLER ];

		$first  = ToolExecutor::packetExecutionKey( self::HANDLER, $tool, array( 'title' => 'A', 'disposition_id' => 'p1' ), $payload );
		$repeat = ToolExecutor::packetExecutionKey( self::HANDLER, $tool, array( 'disposition_id' => 'p1', 'title' => 'A' ), $payload );
		$other  = ToolExecutor::packetExecutionKey( self::HANDLER, $tool, array( 'title' => 'B', 'disposition_id' => 'p1' ), $payload );

		$this->assertSame( $first, $repeat, 'Identical calls keep one reservation (duplicate protection).' );
		$this->assertNotSame( $first, $other );
		$this->assertStringStartsWith( self::HANDLER . '#', $first );

		// Non-handler tools keep their per-tool reservation.
		$this->assertSame( 'other_tool', ToolExecutor::packetExecutionKey( 'other_tool', array(), array( 'title' => 'A' ), $payload ) );
	}

	// ---------------------------------------------------------------------
	// (3) Cap enforced.
	// ---------------------------------------------------------------------

	public function test_policy_completes_when_cap_reached(): void {
		$policy = new DataMachineHandlerCompletionPolicy( array( self::HANDLER ), null, 2 );

		$first  = $policy->recordToolResult( self::HANDLER, $this->tools()[ self::HANDLER ], array( 'success' => true ), array( 'mode' => 'pipeline' ), 1 );
		$failed = $policy->recordToolResult( self::HANDLER, $this->tools()[ self::HANDLER ], array( 'success' => false ), array( 'mode' => 'pipeline' ), 2 );
		$second = $policy->recordToolResult( self::HANDLER, $this->tools()[ self::HANDLER ], array( 'success' => true ), array( 'mode' => 'pipeline' ), 3 );

		$this->assertFalse( $first->isComplete() );
		$this->assertFalse( $failed->isComplete(), 'Failed handler calls do not count toward the cap.' );
		$this->assertTrue( $second->isComplete() );
		$this->assertStringContainsString( 'Handler call limit reached', $second->message() );
		$this->assertSame( 2, $second->context()['max_handler_calls'] ?? null );
	}

	public function test_packets_past_cap_are_not_emitted(): void {
		$packets = $this->processLoopResults(
			array(
				$this->handlerResult( 'First', 41, 1 ),
				$this->handlerResult( 'Second', 42, 1 ),
				$this->handlerResult( 'Third', 43, 1 ),
			),
			array( 'max_handler_calls' => 2 )
		);

		$handler_packets = $this->handlerPackets( $packets );
		$this->assertCount( 2, $handler_packets );

		$upserts = $this->runUpsertStep( $this->routeToUpsert( $packets )['packets'] );
		$this->assertCount( 2, $upserts );
	}

	public function test_successful_handler_call_counter_matches_cap_inputs(): void {
		$results = array(
			$this->handlerResult( 'First', 51 ),
			array(
				'tool_name' => self::HANDLER,
				'result'    => array( 'success' => false ),
			),
			array(
				'tool_name' => 'research_tool',
				'result'    => array( 'success' => true ),
			),
			$this->handlerResult( 'Second', 52 ),
		);

		$this->assertSame( 2, HandlerCallLimit::countSuccessfulHandlerCalls( $results, $this->tools() ) );
	}
}
