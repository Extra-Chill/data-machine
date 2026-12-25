<?php
/**
 * Web search agent tool and site search-provider configuration.
 *
 * Delegates to datamachine/web-search (WebSearchAbilities). The tool config
 * (Agent > Tools > Web Search, or datamachine/save-tool-config with tool_id
 * "web_search") holds the selected provider and each provider's settings,
 * flattened as "{provider_id}_{field}" (e.g. exa_api_key).
 *
 * @package DataMachine\Engine\AI\Tools\Global
 */

namespace DataMachine\Engine\AI\Tools\Global;

defined( 'ABSPATH' ) || exit;

use DataMachine\Abilities\WebSearch\WebSearchConfig;
use DataMachine\Abilities\WebSearchAbilities;
use DataMachine\Engine\AI\Tools\BaseTool;

class WebSearch extends BaseTool {

	public const TOOL_ID = 'web_search';

	public function __construct() {
		$this->registerConfigurationHandlers( self::TOOL_ID );
		$this->registerTool(
			self::TOOL_ID,
			array( $this, 'getToolDefinition' ),
			array( 'pipeline' ),
			array( 'ability' => WebSearchAbilities::ABILITY )
		);
	}

	public function handle_tool_call( array $parameters, array $tool_def = array() ): array {
		$result = WebSearchAbilities::execute( $parameters );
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
			'label'           => 'Web Search',
			'description'     => 'Search the web and return up to 25 structured results with titles, URLs, publication dates, authors, snippets and optional text. Use for current information, verification and research when you do not have a URL yet; read a result with web_fetch.',
			'requires_config' => true,
			'parameters'      => WebSearchAbilities::input_schema(),
		);
	}

	public static function is_configured(): bool {
		return WebSearchAbilities::is_configured();
	}

	public function check_configuration( $configured, $tool_id ) {
		return self::TOOL_ID === $tool_id ? self::is_configured() : $configured;
	}

	/**
	 * Flattened tool config: provider plus "{provider_id}_{field}" values.
	 *
	 * @param mixed  $config  Previous value.
	 * @param string $tool_id Tool id.
	 * @return mixed
	 */
	public function get_configuration( $config, $tool_id ) {
		if ( self::TOOL_ID !== $tool_id ) {
			return $config;
		}

		$stored = WebSearchConfig::get();
		$flat   = array( 'provider' => $stored['provider'] );
		foreach ( WebSearchAbilities::providers() as $id => $provider ) {
			foreach ( array_keys( $provider->get_config_fields() ) as $field ) {
				$flat[ "{$id}_{$field}" ] = (string) ( $stored['providers'][ $id ][ $field ] ?? '' );
			}
		}
		return $flat;
	}

	public function get_config_fields( $fields = array(), $tool_id = '' ) {
		if ( ! empty( $tool_id ) && self::TOOL_ID !== $tool_id ) {
			return $fields;
		}

		$providers = WebSearchAbilities::providers();
		$result    = array(
			'provider' => array(
				'type'        => 'text',
				'label'       => __( 'Search Provider', 'data-machine' ),
				'placeholder' => __( 'auto', 'data-machine' ),
				'required'    => false,
				/* translators: %s: comma-separated provider ids */
				'description' => sprintf( __( 'Provider id to use. Leave empty to use the first configured provider. Available: %s', 'data-machine' ), implode( ', ', array_keys( $providers ) ) ),
			),
		);
		foreach ( $providers as $id => $provider ) {
			foreach ( $provider->get_config_fields() as $field => $definition ) {
				$result[ "{$id}_{$field}" ] = (array) $definition;
			}
		}
		return $result;
	}

	/**
	 * Save provider selection and provider settings.
	 *
	 * Omitted fields and masked secrets (as returned by get-tool-config) keep
	 * their stored value; an empty string clears it.
	 *
	 * @param mixed  $result      Previous handler result.
	 * @param string $tool_id     Tool id.
	 * @param array  $config_data Sanitized config data.
	 * @return mixed
	 */
	public function save_configuration( $result, $tool_id, $config_data ) {
		if ( self::TOOL_ID !== $tool_id ) {
			return $result;
		}

		$providers = WebSearchAbilities::providers();
		$config    = WebSearchConfig::get();

		if ( array_key_exists( 'provider', $config_data ) ) {
			$provider = strtolower( trim( (string) $config_data['provider'] ) );
			if ( 'auto' === $provider ) {
				$provider = '';
			}
			if ( '' !== $provider && ! isset( $providers[ $provider ] ) ) {
				return new \WP_Error(
					'tool_config_invalid',
					/* translators: 1: provider id, 2: available provider ids */
					sprintf( __( 'Unknown web search provider "%1$s". Available: %2$s', 'data-machine' ), $provider, implode( ', ', array_keys( $providers ) ) ),
					array( 'status' => 400 )
				);
			}
			$config['provider'] = $provider;
		}

		foreach ( $providers as $id => $provider ) {
			foreach ( array_keys( $provider->get_config_fields() ) as $field ) {
				$key = "{$id}_{$field}";
				if ( ! array_key_exists( $key, $config_data ) ) {
					continue;
				}
				$value = trim( (string) $config_data[ $key ] );
				if ( str_contains( $value, '****' ) ) {
					continue;
				}
				if ( '' === $value ) {
					unset( $config['providers'][ $id ][ $field ] );
				} else {
					$config['providers'][ $id ][ $field ] = $value;
				}
			}
		}

		if ( ! WebSearchConfig::save( $config ) ) {
			return new \WP_Error( 'tool_config_save_failed', __( 'Failed to save configuration', 'data-machine' ), array( 'status' => 500 ) );
		}

		return array(
			'success' => true,
			'message' => __( 'Web Search configuration saved successfully', 'data-machine' ),
		);
	}
}
