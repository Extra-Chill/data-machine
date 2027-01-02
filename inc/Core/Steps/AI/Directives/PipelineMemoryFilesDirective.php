<?php
/**
 * Pipeline Memory Files Directive - Priority 40
 *
 * Injects agent memory files referenced by pipeline configuration into AI context.
 * Memory files are stored in the shared agent/ directory and selected per-pipeline.
 *
 * Priority Order in Directive System:
 * 1. Priority 10 - Plugin Core Directive (agent identity)
 * 2. Priority 20 - Core Memory Files (SITE.md, RULES.md, SOUL.md, MEMORY.md, USER.md)
 * 3. Priority 40 - Pipeline Memory Files (THIS CLASS - per-pipeline selectable)
 * 4. Priority 45 - Flow Memory Files (per-flow selectable)
 * 5. Priority 50 - Pipeline System Prompt (pipeline instructions)
 * 6. Priority 60 - Pipeline Context Files
 * 7. Priority 70 - Tool Definitions (available tools and workflow)
 * 8. Priority 80 - Site Context (WordPress metadata)
 *
 * @package DataMachine\Core\Steps\AI\Directives
 */

namespace DataMachine\Core\Steps\AI\Directives;

use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Core\Steps\EphemeralPipelineStepId;
use DataMachine\Engine\AI\Directives\MemoryFilesReader;
use DataMachine\Engine\AI\Memory\MemoryPolicyResolver;

defined( 'ABSPATH' ) || exit;

class PipelineMemoryFilesDirective implements \DataMachine\Engine\AI\Directives\DirectiveInterface {

	/**
	 * Get directive outputs for pipeline memory files.
	 *
	 * @param string      $provider_name AI provider name.
	 * @param array       $tools         Available tools.
	 * @param string|null $step_id       Pipeline step ID.
	 * @param array       $payload       Additional payload data.
	 * @return array Directive outputs.
	 */
	public static function get_outputs( string $provider_name, array $tools, ?string $step_id = null, array $payload = array() ): array {
		if ( empty( $step_id ) || EphemeralPipelineStepId::matches( $step_id ) ) {
			return array();
		}

		$db_pipelines = new Pipelines();
		$step_config  = $db_pipelines->get_pipeline_step_config( $step_id );
		$pipeline_id  = $step_config['pipeline_id'] ?? null;

		if ( empty( $pipeline_id ) ) {
			return array();
		}

		$memory_files = $db_pipelines->get_pipeline_memory_files( (int) $pipeline_id );
		$user_id      = (int) ( $payload['user_id'] ?? 0 );
		$agent_id     = (int) ( $payload['agent_id'] ?? 0 );

		// Filter scoped memory files through the per-agent MemoryPolicy so
		// deny/allow_only applies to pipeline memory, not just registered
		// core files. A wiki-generator agent configured to deny MEMORY.md
		// gets the same treatment whether the file is injected by the
		// registry or by explicit pipeline config.
		$resolver     = new MemoryPolicyResolver();
		$memory_files = $resolver->filter(
			$memory_files,
			array(
				'agent_id' => $agent_id,
				'scope'    => 'pipeline',
			)
		);

		return MemoryFilesReader::read( $memory_files, 'Pipeline', (int) $pipeline_id, $user_id, $agent_id );
	}
}

// Register at Priority 40 — between core memory files (20) and flow memory files (45).
add_filter(
	'datamachine_directives',
	function ( $directives ) {
		$directives[] = array(
			'class'    => PipelineMemoryFilesDirective::class,
			'priority' => 40,
			'modes'    => array( 'pipeline' ),
		);
		return $directives;
	}
);
