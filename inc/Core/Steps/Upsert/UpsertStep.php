<?php
/**
 * Upsert step with AI tool-calling architecture.
 *
 * Identity-aware create-or-update step. Handlers registered here can be
 * update-only (e.g. wordpress_update), full upsert (e.g. upsert_event,
 * github_update), or create-always-if-new (future). The AI calls the
 * configured handler tool; this step routes the result into a packet.
 *
 * @package DataMachine\Core\Steps\Upsert
 */

namespace DataMachine\Core\Steps\Upsert;

use DataMachine\Core\DataPacket;
use DataMachine\Core\Steps\FlowStepConfig;
use DataMachine\Core\Steps\Step;
use DataMachine\Core\Steps\StepTypeRegistrationTrait;
use DataMachine\Engine\AI\Tools\ToolResultFinder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UpsertStep extends Step {

	use StepTypeRegistrationTrait;

	/**
	 * Initialize upsert step.
	 */
	public function __construct() {
		parent::__construct( 'upsert' );

		self::registerStepType(
			slug: 'upsert',
			label: 'Upsert',
			description: 'Create or update content with identity-aware detection (find existing, update if changed, create if new)',
			class_name: self::class,
			position: 40,
			usesHandler: true,
			multiHandler: true,
			hasPipelineConfig: false
		);
	}

	/**
	 * Execute upsert step logic.
	 *
	 * @return array
	 */
	protected function executeStep(): array {
		$configured_handler_slugs = $this->getHandlerSlugs();
		$required_handler_slugs   = $this->getRequiredHandlerSlugs();
		$tool_results_by_slug     = $this->findSuccessfulHandlerResultsBySlug( $required_handler_slugs );

		$missing_required_handlers = array_values( array_diff( $required_handler_slugs, array_keys( $tool_results_by_slug ) ) );

		if ( empty( $missing_required_handlers ) && ! empty( $required_handler_slugs ) ) {
			$primary_handler_slug = $required_handler_slugs[0];
			$tool_result_entry    = $tool_results_by_slug[ $primary_handler_slug ] ?? null;

			if ( ! is_array( $tool_result_entry ) ) {
				$this->log(
					'error',
					'Upsert step missing primary tool result despite required handlers being satisfied',
					array(
						'primary_handler_slug' => $primary_handler_slug,
					)
				);

				return $this->buildMissingHandlerPacket(
					$configured_handler_slugs,
					$required_handler_slugs,
					array( $primary_handler_slug )
				);
			}

			$this->log(
				'info',
				'AI successfully executed required update handler tools',
				array(
					'primary_handler'   => $primary_handler_slug,
					'required_handlers' => $required_handler_slugs,
				)
			);

			// Opt-in multi-call AI steps produce one handler result per record;
			// record each one instead of only the first.
			$multi_call_results = ToolResultFinder::findMultiCallHandlerResults( $this->dataPackets, $primary_handler_slug );
			if ( count( $multi_call_results ) > 1 ) {
				$updated_packets = $this->dataPackets;
				foreach ( $multi_call_results as $multi_call_result ) {
					$updated_packets = $this->create_update_entry_from_tool_result( $multi_call_result, $updated_packets, $primary_handler_slug, $this->flow_step_id );
				}

				return $updated_packets;
			}

			return $this->create_update_entry_from_tool_result( $tool_result_entry, $this->dataPackets, $primary_handler_slug, $this->flow_step_id );
		}

		$this->log(
			'warning',
			'Upsert step required handler tool was not executed by AI',
			array(
				'configured_handlers'       => $configured_handler_slugs,
				'required_handler_slugs'    => $required_handler_slugs,
				'missing_required_handlers' => $missing_required_handlers,
			)
		);

		return $this->buildMissingHandlerPacket( $configured_handler_slugs, $required_handler_slugs, $missing_required_handlers );
	}

	/**
	 * Validate upsert step configuration.
	 *
	 * @return bool
	 */
	protected function validateStepConfiguration(): bool {
		$configured_handler_slugs = $this->getHandlerSlugs();

		if ( empty( $configured_handler_slugs ) ) {
			$this->logConfigurationError(
				'Step requires handler configuration',
				array(
					'available_flow_step_config' => array_keys( $this->flow_step_config ),
				)
			);
			return false;
		}

		$raw_required_handlers = $this->getRawRequiredHandlerSlugs();

		if ( empty( $raw_required_handlers ) && count( $configured_handler_slugs ) > 1 ) {
			$this->log(
				'warning',
				'Multi-handler upsert step has no required_handler_slugs set; defaulting to first handler',
				array(
					'configured_handlers' => $configured_handler_slugs,
					'default_required'    => array( $configured_handler_slugs[0] ),
				)
			);
		}

		if ( ! empty( $raw_required_handlers ) ) {
			$invalid_handlers = array_values( array_diff( $raw_required_handlers, $configured_handler_slugs ) );

			if ( ! empty( $invalid_handlers ) ) {
				$this->logConfigurationError(
					'required_handler_slugs must be a subset of handler_slugs',
					array(
						'configured_handlers' => $configured_handler_slugs,
						'required_handlers'   => $raw_required_handlers,
						'invalid_handlers'    => $invalid_handlers,
					)
				);
				return false;
			}
		}

		return true;
	}

	/**
	 * Handle exceptions with job failure action.
	 *
	 * @param \Exception $e Exception instance
	 * @param string     $context Context where exception occurred
	 * @return array Data packet array with an explicit failure packet
	 */
	protected function handleException( \Exception $e, string $context = 'execution' ): array {
		do_action(
			'datamachine_fail_job',
			$this->job_id,
			'upsert_step_exception',
			array(
				'flow_step_id'      => $this->flow_step_id,
				'exception_message' => $e->getMessage(),
				'exception_trace'   => $e->getTraceAsString(),
			)
		);

		return $this->buildExceptionFailurePackets( $e, $context, 'upsert_step_exception' );
	}

	/**
	 * Create update entry from AI tool result.
	 *
	 * @param array  $tool_result_entry Tool result from AI step
	 * @param array  $dataPackets Current data packet array
	 * @param string $handler Handler slug
	 * @param string $flow_step_id Flow step ID
	 * @return array Updated data packet array
	 */
	private function create_update_entry_from_tool_result( array $tool_result_entry, array $dataPackets, string $handler, string $flow_step_id ): array {
		$tool_result_data     = ToolResultFinder::projectResultData( $tool_result_entry );
		$tool_result_envelope = ToolResultFinder::projectResultEnvelope( $tool_result_entry );
		$tool_result_success  = ToolResultFinder::projectResultSuccess( $tool_result_entry );

		$packet = new DataPacket(
			array(
				'update_result' => $tool_result_data,
				'updated_at'    => current_time( 'mysql', true ),
			),
			array(
				'step_type'           => 'upsert',
				'handler'             => $handler,
				'flow_step_id'        => $flow_step_id,
				'success'             => $tool_result_success,
				'executed_via'        => 'ai_tool_call',
				'tool_execution_data' => $tool_result_envelope,
				'tool_result_data'    => $tool_result_data,
			),
			'upsert'
		);

		return $packet->addTo( $dataPackets );
	}

	/**
	 * Build failure packet when required handlers were not called.
	 *
	 * @param array $configured_handler_slugs Configured handler slugs.
	 * @param array $required_handler_slugs   Required handler slugs.
	 * @param array $missing_required_handlers Missing required handlers.
	 * @return array
	 */
	private function buildMissingHandlerPacket( array $configured_handler_slugs, array $required_handler_slugs, array $missing_required_handlers ): array {
		$packet = new DataPacket(
			array(
				'update_result' => array(),
				'updated_at'    => current_time( 'mysql', true ),
			),
			array(
				'step_type'                 => 'upsert',
				'handler'                   => $required_handler_slugs[0] ?? ( $configured_handler_slugs[0] ?? '' ),
				'flow_step_id'              => $this->flow_step_id,
				'success'                   => false,
				'failure_reason'            => 'required_handler_tool_not_called',
				'missing_handler_tool'      => true,
				'configured_handler_slugs'  => $configured_handler_slugs,
				'required_handler_slugs'    => $required_handler_slugs,
				'missing_required_handlers' => $missing_required_handlers,
			),
			'upsert'
		);

		return $packet->addTo( $this->dataPackets );
	}

	/**
	 * Resolve required handler slugs for this upsert step.
	 *
	 * @return array
	 */
	private function getRequiredHandlerSlugs(): array {
		return FlowStepConfig::getRequiredHandlerSlugsForAi( $this->flow_step_config );
	}

	/**
	 * Get required handler slugs from flow step config.
	 *
	 * @return array
	 */
	private function getRawRequiredHandlerSlugs(): array {
		$required = $this->flow_step_config['required_handler_slugs'] ?? array();

		if ( ! is_array( $required ) ) {
			return array();
		}

		$required = array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( $slug ) {
							if ( ! is_string( $slug ) ) {
								return '';
							}

							return sanitize_key( $slug );
						},
						$required
					)
				)
			)
		);

		return $required;
	}

	/**
	 * Find successful tool results keyed by handler slug.
	 *
	 * @param array $handler_slugs Handler slugs to search for.
	 * @return array<string, array>
	 */
	private function findSuccessfulHandlerResultsBySlug( array $handler_slugs ): array {
		$results = array();

		foreach ( $handler_slugs as $handler_slug ) {
			$entry = ToolResultFinder::findHandlerResult( $this->dataPackets, $handler_slug, $this->flow_step_id, false );

			if ( is_array( $entry ) ) {
				$results[ $handler_slug ] = $entry;
			}
		}

		return $results;
	}
}
