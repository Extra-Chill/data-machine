<?php
/**
 * Local chart delivery for external runtimes and native agent chat.
 *
 * @package DataMachine\Engine\AI\Tools\Global
 */

namespace DataMachine\Engine\AI\Tools\Global;

use AgentsAPI\AI\Tools\WP_Agent_Tool_Executor;
use AgentsAPI\AI\Tools\WP_Agent_Tool_Result;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\AgentToolAbilities;
use DataMachine\Abilities\Media\ChartAbility;
use DataMachine\Abilities\Media\Templates\Stack\DataStyle;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Engine\AI\Tools\BaseTool;
use DataMachine\Engine\AI\Tools\ToolPolicyResolver;

defined( 'ABSPATH' ) || exit;

final class MakeChart extends BaseTool implements WP_Agent_Tool_Executor {

	private const NAME = 'make_chart';
	private const TARGET = 'datamachine-make-chart';

	public static function register(): void {
		add_filter( 'datamachine_tools', static function ( array $tools ): array {
			if ( self::enabled() ) {
				$tools[ self::NAME ] = self::definition() + array(
					'class'       => self::class,
					'method'      => 'handle_tool_call',
					'ability'     => ChartAbility::NAME,
					'modes'       => array( AgentToolAbilities::MODE_RUNTIME ),
					'annotations' => array( 'readonly' => true ),
				);
			}
			return $tools;
		} );
		add_filter( 'agents_api_runtime_agent_config', array( self::class, 'chat_config' ), 20, 2 );
		add_filter( 'agents_api_runtime_tool_declarations', array( self::class, 'chat_declaration' ), 20, 2 );
		add_filter( 'agents_api_tool_executors', static function ( array $executors ): array {
			if ( self::enabled() ) {
				$executors[ self::TARGET ] = new self();
			}
			return $executors;
		} );
	}

	private static function enabled(): bool {
		/**
		 * Allow the chart tool to publish publicly accessible PNGs. Defaults to local sites only.
		 *
		 * @param bool $enabled Whether to offer and execute make_chart.
		 */
		return (bool) apply_filters( 'datamachine_make_chart_enabled', 'local' === wp_get_environment_type() );
	}

	private static function definition(): array {
		$parameters = ChartAbility::input_schema();
		unset( $parameters['properties']['width'], $parameters['properties']['output'] );
		return array(
			'label'       => 'Make Chart',
			'description' => 'Make a bar or line chart using numbers you actually have. Put the returned Markdown image line in your reply and summarize the takeaway without repeating every number in prose.',
			'parameters'  => $parameters,
		);
	}

	private static function offered_in_chat( ?\WP_Agent $agent ): bool {
		if ( ! $agent || ! self::enabled() ) {
			return false;
		}
		$row = ( new Agents() )->get_by_slug( $agent->get_slug() );
		return $row && isset( ( new ToolPolicyResolver() )->resolve( array(
			'mode'     => AgentToolAbilities::MODE_RUNTIME,
			'agent_id' => (int) $row['agent_id'],
		) )[ self::NAME ] );
	}

	/** Reserve the native chat name, including when the tool is disabled. */
	public static function chat_config( array $config, ?\WP_Agent $agent ): array {
		$names = $config['enabled_tools'] ?? array();
		if ( ! is_array( $names ) || ! $names ) {
			$names = array();
			foreach ( array( 'tools', 'abilities', 'tool_names' ) as $key ) {
				if ( is_array( $config[ $key ] ?? null ) ) {
					$names = array_merge( $names, $config[ $key ] );
				}
			}
		}
		$reserved = array( self::NAME, ChartAbility::NAME );
		$names    = array_values( array_diff( $names, $reserved ) );
		if ( self::offered_in_chat( $agent ) ) {
			// Native chat resolves its canonical names through the abilities registry.
			$names[] = ChartAbility::NAME;
			$names   = array_values( array_unique( $names ) );
			if ( in_array( self::NAME, $config['tool_policy']['tools'] ?? array(), true ) ) {
				$config['tool_policy']['tools'][] = ChartAbility::NAME;
			}
		} else {
			foreach ( array( 'tools', 'abilities', 'tool_names' ) as $key ) {
				if ( is_array( $config[ $key ] ?? null ) ) {
					$config[ $key ] = array_values( array_diff( $config[ $key ], $reserved ) );
				}
			}
		}
		$config['enabled_tools'] = $names;
		return $config;
	}

	public static function chat_declaration( array $tools, ?\WP_Agent $agent ): array {
		if ( self::offered_in_chat( $agent ) ) {
			$tools[ ChartAbility::NAME ] = array(
				'name'     => ChartAbility::NAME,
				'executor' => 'host',
				'runtime'  => array( 'executor_target' => self::TARGET ),
			) + self::definition();
		}
		return $tools;
	}

	public function executeWP_Agent_Tool_Call( array $tool_call, array $tool_definition, array $context = array() ): array {
		$principal = $context['principal'] ?? null;
		$principal = is_array( $principal ) ? WP_Agent_Execution_Principal::from_array( $principal ) : $principal;
		$agent     = ( new Agents() )->get_by_slug( (string) ( $context['agent_slug'] ?? '' ) );
		if ( ChartAbility::NAME !== ( $tool_call['tool_name'] ?? '' ) || ! $agent || ! $principal instanceof WP_Agent_Execution_Principal || $principal->acting_user_id <= 0 ) {
			return WP_Agent_Tool_Result::error( self::NAME, 'Chart rendering requires a known agent and caller.' );
		}

		$result = \WP_Agent_Capability_Scope::run(
			$principal->capability_ceiling,
			fn(): array => PermissionHelper::run_as_agent_context(
				(int) $agent['agent_id'],
				(int) $agent['owner_id'],
				fn(): array => $this->handle_tool_call( $tool_call['parameters'] ?? array() ),
				request_context: $principal->request_context,
				person_id: $principal->acting_user_id
			)
		);
		$result['tool_name'] = ChartAbility::NAME;
		return $result;
	}

	public function handle_tool_call( array $parameters ): array {
		if ( ! self::enabled() ) {
			return $this->buildErrorResponse( 'The chart tool is not enabled on this site.', self::NAME );
		}
		unset( $parameters['width'], $parameters['output'] );

		// Add only image rendering to the autonomous default for this call. Explicit
		// ceilings, owner/person capability checks and ability scopes still apply.
		$allow_render = static fn( array $caps ): array => array_merge( $caps, array( 'datamachine_render_images' ) );
		add_filter( 'agents_api_autonomous_allowed_capabilities', $allow_render );
		try {
			$ability = wp_has_ability( ChartAbility::NAME ) ? wp_get_ability( ChartAbility::NAME ) : null;
			if ( ! $ability ) {
				return $this->buildErrorResponse( 'The chart rendering ability is unavailable.', self::NAME );
			}
			$result = $ability->execute( $parameters );
		} finally {
			remove_filter( 'agents_api_autonomous_allowed_capabilities', $allow_render );
		}
		if ( is_wp_error( $result ) ) {
			return $this->buildErrorResponse(
				'ability_invalid_permissions' === $result->get_error_code()
					? 'Rendering charts requires the image rendering permission (datamachine_render_images).'
					: $result->get_error_message(),
				self::NAME
			);
		}

		// The tool returns only the published copy; no caller needs its temp path.
		array_map( 'wp_delete_file', $result['file_paths'] );
		$url   = $result['file_urls'][0] ?? '';
		if ( '' === $url ) {
			return $this->buildErrorResponse( 'Chart rendering returned no image URL.', self::NAME );
		}
		$names = array_filter( array_map( static fn( array $series ): string => DataStyle::text( $series['label'] ?? '' ), $parameters['series'] ), 'strlen' );
		$kind  = $parameters['type'] ?? 'bar';
		$alt   = ChartAbility::title( $parameters ) . ': ' . $kind . ' chart of ' . ( $names ? implode( ', ', $names ) : 'values' ) . ' by category';
		$alt   = str_replace( array( '\\', '[', ']' ), array( '\\\\', '\\[', '\\]' ), $alt );

		return WP_Agent_Tool_Result::success( self::NAME, array( 'url' => $url, 'markdown' => sprintf( '![%s](<%s>)', $alt, $url ) ) );
	}
}
