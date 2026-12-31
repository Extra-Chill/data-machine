<?php
/**
 * Smoke tests for ordered multi-mode model resolution.
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public static array $agents = array();

		public function get_agent( int $agent_id ): ?array {
			return self::$agents[ $agent_id ] ?? null;
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! function_exists( 'get_option' ) ) {
		function get_option( string $key, mixed $default_value = false ): mixed {
			return $GLOBALS['datamachine_mode_model_options'][ $key ] ?? $default_value;
		}
	}

	if ( ! function_exists( 'get_site_option' ) ) {
		function get_site_option( string $key, mixed $default_value = false ): mixed {
			return $GLOBALS['datamachine_mode_model_site_options'][ $key ] ?? $default_value;
		}
	}

	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( mixed $value ): string {
			return trim( (string) $value );
		}
	}

	if ( ! function_exists( 'sanitize_key' ) ) {
		function sanitize_key( mixed $value ): string {
			$value = strtolower( (string) $value );
			return preg_replace( '/[^a-z0-9_\-]/', '', $value ) ?? '';
		}
	}

	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
			$callback = $GLOBALS['datamachine_mode_model_filters'][ $hook ] ?? null;
			return $callback ? $callback( $value, ...$args ) : $value;
		}
	}

	require_once __DIR__ . '/../inc/Core/NetworkSettings.php';
	require_once __DIR__ . '/../inc/Core/PluginSettings.php';

	use DataMachine\Core\Database\Agents\Agents;
	use DataMachine\Core\PluginSettings;

	$passes = 0;
	$fails  = 0;

	$assert_same = static function ( mixed $expected, mixed $actual, string $label ) use ( &$passes, &$fails ): void {
		if ( $expected === $actual ) {
			$passes++;
			echo "PASS: {$label}\n";
			return;
		}

		$fails++;
		echo "FAIL: {$label}\n";
		echo '  expected: ' . json_encode( $expected ) . "\n";
		echo '  actual:   ' . json_encode( $actual ) . "\n";
	};

	$GLOBALS['datamachine_mode_model_options']      = array(
		'datamachine_settings' => array(
			'mode_models' => array(
				'agent'    => array(
					'provider' => 'openai',
					'model'    => 'gpt-5.5',
				),
				'pipeline' => array(
					'provider' => 'openai',
					'model'    => 'gpt-5.4-mini',
				),
			),
		),
	);
	$GLOBALS['datamachine_mode_model_site_options'] = array();

	Agents::$agents = array(
		7 => array(
			'agent_config' => array(
				'mode_models' => array(
					'analysis' => array(
						'provider' => 'openai',
						'model'    => '',
					),
				),
			),
		),
	);

	PluginSettings::clearCache();

	$assert_same(
		array( 'provider' => 'openai', 'model' => 'gpt-5.4-mini' ),
		PluginSettings::resolveModelForAgentModes( 7, array( 'analysis', 'pipeline' ), 'pipeline' ),
		'incomplete behavior mode falls through to pipeline model'
	);

	$assert_same(
		array( 'provider' => 'openai', 'model' => 'gpt-5.5' ),
		PluginSettings::resolveModelForAgentModes( 7, array( 'analysis', 'agent' ), 'agent' ),
		'incomplete behavior mode falls through to agent model'
	);

	$assert_same(
		array( 'provider' => 'openai', 'model' => 'gpt-5.5' ),
		PluginSettings::resolveModelForAgentModes( 7, array( 'analysis' ), 'agent' ),
		'agent model fallback applies when behavior mode is alone'
	);

	$assert_same(
		array( 'provider' => 'openai', 'model' => 'gpt-5.4-mini' ),
		PluginSettings::resolveModelForAgentModes( 7, array( 'analysis' ), 'pipeline' ),
		'pipeline execution surface fallback applies when behavior mode is alone'
	);

	Agents::$agents[7]['agent_config']['mode_models']['analysis']['model'] = 'gpt-5.5-analysis';
	PluginSettings::clearCache();

	$assert_same(
		array( 'provider' => 'openai', 'model' => 'gpt-5.5-analysis' ),
		PluginSettings::resolveModelForAgentModes( 7, array( 'analysis', 'pipeline' ), 'pipeline' ),
		'complete behavior mode still wins when intentionally configured'
	);

	// A host default fills in only when nothing was chosen, for the mode that runs.
	$GLOBALS['datamachine_mode_model_filters']['datamachine_default_model'] = static fn( array $default, string $mode ): array => array( 'provider' => 'host', 'model' => $mode );
	Agents::$agents[7]['agent_config']['mode_models']['analysis']['model'] = '';
	PluginSettings::clearCache();

	$assert_same(
		array( 'provider' => 'openai', 'model' => 'gpt-5.4-mini' ),
		PluginSettings::resolveModelForAgentModes( 7, array( 'analysis', 'pipeline' ), 'pipeline' ),
		'host default does not hide a model chosen for a later mode'
	);
	$assert_same(
		array( 'provider' => 'host', 'model' => 'system' ),
		PluginSettings::resolveModelForAgentMode( 7, 'system' ),
		'host default fills in a mode nobody configured'
	);
	$assert_same(
		array( 'provider' => 'host', 'model' => 'system' ),
		PluginSettings::resolveModelForAgentModes( 7, array( 'analysis' ), 'system' ),
		'host default is asked for the execution mode'
	);

	$GLOBALS['datamachine_mode_model_options']['datamachine_settings']['default_provider'] = 'openai';
	PluginSettings::clearCache();
	$assert_same(
		array( 'provider' => 'openai', 'model' => '' ),
		PluginSettings::resolveModelForAgentMode( 7, 'system' ),
		'host default does not complete a half-set site choice'
	);

	echo "\n{$passes} passed, {$fails} failed\n";
	if ( $fails > 0 ) {
		exit( 1 );
	}
}
