<?php
/**
 * Deprecated exa_search agent tool alias.
 *
 * Exa moved into core as the default web_search provider (#4335); the key is
 * configured on the core `web_search` tool. This alias is opt-in only, so
 * agents see one search tool by default; tool policies that explicitly
 * allowlist `exa_search` keep working for one release.
 *
 * @package DataMachineBusiness\Tools
 */

namespace DataMachineBusiness\Tools;

use DataMachineBusiness\Abilities\Search\ExaSearchAbility;
use DataMachine\Engine\AI\Tools\BaseTool;

defined( 'ABSPATH' ) || exit;

class ExaSearch extends BaseTool {

	public const TOOL_ID = 'exa_search';

	public function __construct() {
		$this->registerTool(
			self::TOOL_ID,
			array( $this, 'getToolDefinition' ),
			array( 'pipeline' ),
			array(
				'ability'         => ExaSearchAbility::ABILITY,
				'requires_opt_in' => true,
			)
		);
	}

	public function handle_tool_call( array $parameters, array $tool_def = array() ): array {
		$result = ExaSearchAbility::execute( $parameters );
		if ( is_wp_error( $result ) ) {
			return array(
				'success'   => false,
				'error'     => $result->get_error_message(),
				'tool_name' => self::TOOL_ID,
			);
		}

		$count             = count( $result['results'] );
		$result['message'] = "SEARCH COMPLETE: Found {$count} results for \"{$result['query']}\".";
		return array(
			'success'   => true,
			'data'      => $result,
			'tool_name' => self::TOOL_ID,
		);
	}

	public function getToolDefinition(): array {
		return array(
			'class'           => __CLASS__,
			'method'          => 'handle_tool_call',
			'description'     => 'Deprecated alias of web_search (Exa provider). Search the web and return up to 25 structured results with titles, URLs, publication dates, authors and optional text.',
			'requires_config' => false,
			'parameters'      => ExaSearchAbility::input_schema(),
		);
	}
}
