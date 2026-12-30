<?php
/**
 * Read and propose changes to post blocks from an outside runtime.
 *
 * @package DataMachine\Engine\AI\Tools\Global
 */

namespace DataMachine\Engine\AI\Tools\Global;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use DataMachine\Abilities\AgentToolAbilities;
use DataMachine\Engine\AI\Tools\BaseTool;

defined( 'ABSPATH' ) || exit;

final class PageEditTools extends BaseTool {

	private const READ = 'get_post_blocks';

	// Keep the legacy insert_content tool and its pipeline/system/editor modes intact.
	private const PROPOSALS = array(
		'propose_edit_post_blocks'    => 'edit_post_blocks',
		'propose_replace_post_blocks' => 'replace_post_blocks',
		'propose_insert_content'      => 'insert_content',
	);

	public function __construct() {
		foreach ( array( self::READ => self::READ ) + self::PROPOSALS as $tool => $kind ) {
			$ability = 'datamachine/' . str_replace( '_', '-', $kind );
			$this->registerTool(
				$tool,
				static fn(): array => self::definition( $ability, $tool ),
				array( AgentToolAbilities::MODE_RUNTIME ),
				array(
					'ability'      => $ability,
					'access_level' => 'public',
				)
			);
		}
	}

	/** Whether the tool uses the conversation's page-edit approval flow. */
	public static function isProposal( string $tool ): bool {
		return isset( self::PROPOSALS[ $tool ] );
	}

	private static function definition( string $name, string $tool ): array {
		$ability = wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		if ( ! $ability ) {
			return array();
		}

		$readonly   = self::READ === $tool;
		$parameters = $ability->get_input_schema();
		unset( $parameters['properties']['preview'] );

		return array(
			'class'       => self::class,
			'page_tool'   => $tool,
			'method'      => 'handle_tool_call',
			'label'       => ( $readonly ? '' : 'Propose: ' ) . $ability->get_label(),
			'description' => $readonly
				? 'Read indexed Gutenberg blocks in a post or page, optionally filtering by block type or text.'
				: $ability->get_description() . ' This only proposes a change in the current conversation. It waits for the person who asked, unless they chose automatic approval. The tool cannot bypass approval. Use get_post_blocks to inspect the content first.',
			'parameters'  => $parameters,
			'annotations' => array( 'readonly' => $readonly ),
		);
	}

	/** Execute the registered ability, not its callback, so its permission check runs. */
	public function handle_tool_call( array $parameters, array $tool_def ): array {
		$tool  = $tool_def['page_tool'];
		$input = array_intersect_key( $parameters, $tool_def['parameters']['properties'] );
		if ( self::isProposal( $tool ) ) {
			if ( '' === WP_Agent_Ability_Dispatcher::current_session_id() ) {
				return $this->buildErrorResponse( 'Propose edits while answering a message in a conversation. Nothing was changed.', $tool );
			}
			$input['preview'] = true;
		}

		$result = WP_Agent_Ability_Dispatcher::dispatch( $tool_def['ability'], $input );
		if ( is_wp_error( $result ) ) {
			return $this->buildErrorResponse( $result->get_error_message(), $tool );
		}

		// Keep the canonical approval envelope at the root for ToolExecutionCore.
		return is_array( $result ) ? $result : $this->buildErrorResponse( 'The content ability returned an unexpected result.', $tool );
	}
}
