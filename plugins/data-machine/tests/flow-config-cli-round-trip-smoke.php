<?php
/**
 * Command-level flow config string and repair smoke tests (#2914).
 *
 * Run with: php tests/flow-config-cli-round-trip-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace {

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$failures = array();
$passes   = 0;

function flow_config_cli_assert( bool $condition, string $message ): void {
	global $failures, $passes;
	if ( $condition ) {
		++$passes;
		echo "  PASS: {$message}\n";
		return;
	}

	$failures[] = $message;
	echo "  FAIL: {$message}\n";
}

function flow_config_cli_assert_same( $expected, $actual, string $message ): void {
	flow_config_cli_assert( $expected === $actual, $message );
	if ( $expected !== $actual ) {
		echo '    expected: ' . var_export( $expected, true ) . "\n";
		echo '    actual:   ' . var_export( $actual, true ) . "\n";
	}
}

$GLOBALS['flow_config_cli_ability_calls'] = array();
$GLOBALS['flow_config_cli_cas_calls']     = array();
$GLOBALS['flow_config_cli_update_calls']  = array();
$GLOBALS['flow_config_cli_output']        = array();
$GLOBALS['flow_config_cli_raw']           = '';
$GLOBALS['flow_config_cli_conflict']      = false;

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}
}

if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'fixture-cli-auth-key' );
}
if ( ! defined( 'AUTH_SALT' ) ) {
	define( 'AUTH_SALT', 'fixture-cli-auth-salt' );
}

if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'fixture-cli-site-salt';
	}
}

if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( $value ) {
		return (string) $value;
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = '' ) {
		return $text;
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) {
		return false;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}

if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( $name ) {
		return new class( $name ) {
			private string $name;

			public function __construct( string $name ) {
				$this->name = $name;
			}

			public function execute( array $input ): array {
				$GLOBALS['flow_config_cli_ability_calls'][] = array(
					'ability' => $this->name,
					'input'   => $input,
				);

				if ( 'datamachine/get-flows' === $this->name ) {
					$flow = \DataMachine\Core\Admin\FlowFormatter::format_flow_for_response(
						array( 'flow_id' => 52, 'scheduling_config' => $GLOBALS['flow_config_cli_schedule'] ),
						null,
						array( 52 => null )
					);
					return array( 'flows' => array( $flow ), 'total' => 1 );
				}

				return array(
					'success'      => true,
					'flow_id'      => 91,
					'flow_name'    => $input['flow_name'] ?? 'Flow',
					'pipeline_id'  => $input['pipeline_id'] ?? 7,
					'synced_steps' => 1,
					'flow_data'    => array(),
				);
			}
		};
	}
}

class Flow_Config_CLI_Abort extends \RuntimeException {}

class WP_CLI {
	public static function log( $message = '' ): void {
		$GLOBALS['flow_config_cli_output'][] = (string) $message;
	}

	public static function line( $message = '' ): void {
		$GLOBALS['flow_config_cli_output'][] = (string) $message;
	}

	public static function success( $message ): void {
		$GLOBALS['flow_config_cli_output'][] = 'SUCCESS: ' . $message;
	}

	public static function warning( $message ): void {
		$GLOBALS['flow_config_cli_output'][] = 'WARNING: ' . $message;
	}

	public static function error( $message, $exit = true ): void {
		$GLOBALS['flow_config_cli_output'][] = 'ERROR: ' . $message;
		throw new Flow_Config_CLI_Abort( (string) $message );
	}

	public static function confirm( $message ): void {}
}

} // Global namespace.

namespace WP_CLI\Utils {
	function format_items( $format, $items, $fields ): void {
		$GLOBALS['flow_config_cli_output'][] = json_encode( $items );
	}
}

namespace DataMachine\Cli {
	class BaseCommand {}

	class AgentResolver {
		public static function resolve( array $args ): int {
			return 1;
		}

		public static function buildScopingInput( array $args ): array {
			return array();
		}
	}

	class UserResolver {}
}

namespace DataMachine\Cli\Commands {
	class DrainCommand {
		public const HOOK_BATCH_CHUNK  = 'batch';
		public const HOOK_EXECUTE_STEP = 'step';
	}
}

namespace DataMachine\Engine\Debug {
	class SyncRunner {}
}

namespace DataMachine\Engine\Scheduling {
	class FlowRoutines {
		public static function looks_like_cron_expression( string $value ): bool {
			return false;
		}
	}
}

namespace DataMachine\Core\Steps {
	class FlowStepConfig {
		public static function usesHandler( array $step ): bool {
			return true;
		}

		public static function getEffectiveSlug( array $step, string $fallback = '' ): string {
			return $fallback ?: 'fixture';
		}

		public static function getConfiguredHandlerSlugs( array $step ): array {
			return array( 'fixture' );
		}

		public static function getHandlerConfigs( array $step ): array {
			return $step['handler_configs'] ?? array();
		}

		public static function getPrimaryHandlerConfig( array $step ): array {
			return $step['handler_configs']['fixture'] ?? array();
		}
	}
}

namespace DataMachine\Abilities {
	class HandlerAbilities {
		public function getAllHandlers(): array {
			return array();
		}

		public function getConfigFields( string $slug ): array {
			return array();
		}
	}
}

namespace DataMachine\Abilities\FlowStep {
	class ConfigureFlowStepsAbility {
		public function execute( array $input ): array {
			$GLOBALS['flow_config_cli_ability_calls'][] = array(
				'ability' => 'configure-flow-steps',
				'input'   => $input,
			);
			if ( ! empty( $input['validate_only'] ) ) {
				return array(
					'success'      => true,
					'valid'        => true,
					'mode'         => 'validate_only',
					'would_update' => array(),
					'message'      => 'validated',
				);
			}
			return array(
				'success'       => true,
				'updated_steps' => array(),
				'message'       => 'configured',
			);
		}
	}
}

namespace DataMachine\Core\Database\Pipelines {
	class Pipelines {
		public function get_pipeline( int $pipeline_id ): array {
			return array( 'pipeline_id' => $pipeline_id, 'agent_id' => 0 );
		}
	}
}

namespace DataMachine\Core\Database\Flows {
	class Flows {
		public static function is_flow_enabled( array $config ): bool {
			return false !== ( $config['enabled'] ?? true );
		}

		public function get_flow( int $flow_id ): ?array {
			$config = json_decode( $GLOBALS['flow_config_cli_raw'], true );
			return array(
				'flow_id'     => $flow_id,
				'pipeline_id' => 7,
				'flow_config' => is_array( $config ) ? $config : array(),
			);
		}

		public function get_flow_config_json( int $flow_id ): ?string {
			return $GLOBALS['flow_config_cli_raw'];
		}

		public function compare_and_swap_flow_config( int $flow_id, string $expected, array $replacement ): bool {
			if ( $GLOBALS['flow_config_cli_conflict'] ) {
				$current                             = json_decode( $GLOBALS['flow_config_cli_raw'], true );
				$current['step']['prompt_queue'][]   = array( 'prompt' => 'concurrent work' );
				$GLOBALS['flow_config_cli_raw']      = json_encode( $current );
				$GLOBALS['flow_config_cli_conflict'] = false;
			}

			$GLOBALS['flow_config_cli_cas_calls'][] = array(
				'flow_id'     => $flow_id,
				'expected'    => $expected,
				'replacement' => $replacement,
			);

			if ( $GLOBALS['flow_config_cli_raw'] !== $expected ) {
				return false;
			}

			$GLOBALS['flow_config_cli_raw'] = json_encode( $replacement );
			return true;
		}

		public function update_flow( int $flow_id, array $data ): bool {
			$GLOBALS['flow_config_cli_update_calls'][] = $data;
			return true;
		}
	}
}

namespace {

require_once __DIR__ . '/smoke-bootstrap.php';

use DataMachine\Cli\Commands\Flows\BulkConfigCommand;
use DataMachine\Cli\Commands\Flows\FlowsCommand;
use DataMachine\Core\Auth\CredentialCipher;
use DataMachine\Core\Flows\WebhookCredentials;

function flow_config_cli_invoke( string $subcommand, array $args, array $assoc_args ): void {
	try {
		( new FlowsCommand() )->{$subcommand}( $args, $assoc_args );
	} catch ( Flow_Config_CLI_Abort $e ) {
		// Assertions inspect the captured error.
	}
}

function flow_config_cli_reset(): void {
	$GLOBALS['flow_config_cli_ability_calls'] = array();
	$GLOBALS['flow_config_cli_cas_calls']     = array();
	$GLOBALS['flow_config_cli_update_calls']  = array();
	$GLOBALS['flow_config_cli_output']        = array();
}

$semantic = array(
	'source_url' => 'https://example.com/events/',
	'prompt'     => 'Process start/end.',
	'path'       => 'C:\\Temp\\events.json',
	'regexp'     => '\\d+\\s+events',
);
$json     = json_encode( $semantic );

echo "=== Flow config CLI round trips ===\n";

$fixture_schedule = array(
	'interval'        => 'manual',
	'webhook_token'   => 'fixture-cli-bearer',
	'webhook_secrets' => array( array( 'id' => 'current', 'value' => 'fixture-cli-secret' ) ),
	'webhook_auth'    => array( 'secrets' => 'fixture-cli-inline' ),
);
$encrypted_schedule = WebhookCredentials::encrypt( $fixture_schedule );
foreach ( array( $fixture_schedule, $encrypted_schedule ) as $schedule ) {
	$GLOBALS['flow_config_cli_schedule'] = $schedule;
	flow_config_cli_reset();
	flow_config_cli_invoke( 'get', array( 52 ), array( 'format' => 'json' ) );
	$output  = $GLOBALS['flow_config_cli_output'][0] ?? '';
	$decoded  = json_decode( $output, true );
	$restored = WebhookCredentials::restore_for_update( $decoded['scheduling_config'] ?? array(), $schedule );
	flow_config_cli_assert( $schedule == $restored, 'round-tripped CLI schedule restores stored credential paths and drops the summary' );
	flow_config_cli_assert( ! str_contains( $output, 'fixture-cli-' ) && ! str_contains( $output, CredentialCipher::ENCRYPTION_PREFIX ), 'CLI flow JSON omits credential values and envelopes' );
	flow_config_cli_assert_same(
		array(
			'token_set'           => true,
			'challenge_token_set' => false,
			'legacy_secret_set'   => false,
			'secrets'             => array( array( 'id' => 'current', 'set' => true ) ),
			'inline_secrets'      => array( array( 'id' => 'secret_0', 'set' => true ) ),
		),
		$decoded['scheduling_config']['webhook_credentials'] ?? null,
		'CLI flow JSON reports presence and secret IDs'
	);

	flow_config_cli_reset();
	flow_config_cli_invoke( 'get', array( 52 ), array() );
	$table = implode( "\n", $GLOBALS['flow_config_cli_output'] );
	flow_config_cli_assert( ! str_contains( $table, 'fixture-cli-' ) && ! str_contains( $table, CredentialCipher::ENCRYPTION_PREFIX ), 'CLI flow detail omits credential values and envelopes' );
	flow_config_cli_assert( str_contains( $table, 'Webhook handshake token: unset' ) && str_contains( $table, 'Webhook secret current: set' ), 'CLI flow detail reports presence and secret IDs' );
}

flow_config_cli_reset();
flow_config_cli_invoke(
	'create',
	array(),
	array(
		'pipeline_id'  => 7,
		'name'         => 'CLI strings',
		'step_configs' => json_encode(
			array(
				'fetch' => array( 'handler_config' => $semantic ),
			)
		),
	)
);
flow_config_cli_assert_same( $semantic, $GLOBALS['flow_config_cli_ability_calls'][0]['input']['step_configs']['fetch']['handler_config'] ?? null, 'create decodes config exactly once' );

$GLOBALS['flow_config_cli_raw'] = json_encode(
	array(
		'step' => array(
			'step_type'       => 'fetch',
			'handler_configs' => array( 'fixture' => array() ),
		),
	)
);
flow_config_cli_reset();
flow_config_cli_invoke( 'update', array( 52 ), array( 'step' => 'step', 'handler-config' => json_encode( array( 'fixture' => $semantic ) ) ) );
flow_config_cli_assert_same( $semantic, $GLOBALS['flow_config_cli_ability_calls'][0]['input']['handler_config'] ?? null, 'update decodes config exactly once' );

flow_config_cli_reset();
flow_config_cli_invoke( 'add_handler', array( 52 ), array( 'step' => 'step', 'handler' => 'fixture', 'config' => $json ) );
flow_config_cli_assert_same( $semantic, $GLOBALS['flow_config_cli_ability_calls'][0]['input']['add_handler_config'] ?? null, 'add-handler decodes config exactly once' );

flow_config_cli_reset();
( new BulkConfigCommand() )(
	array(),
	array(
		'scope'   => 'global',
		'handler' => 'fixture',
		'config'  => $json,
		'execute' => true,
	)
);
flow_config_cli_assert_same( $semantic, $GLOBALS['flow_config_cli_ability_calls'][0]['input']['handler_config'] ?? null, 'bulk-config decodes config exactly once' );

flow_config_cli_reset();
( new BulkConfigCommand() )(
	array(),
	array(
		'scope'   => 'global',
		'handler' => 'fixture',
		'config'  => $json,
		'dry-run' => true,
		'format'  => 'json',
	)
);
flow_config_cli_assert_same( true, $GLOBALS['flow_config_cli_ability_calls'][0]['input']['validate_only'] ?? null, 'global dry-run uses validation-only ability mode' );

flow_config_cli_reset();
( new BulkConfigCommand() )(
	array(),
	array(
		'scope'       => 'pipeline',
		'pipeline_id' => 7,
		'handler'     => 'fixture',
		'config'      => $json,
		'dry-run'     => true,
		'format'      => 'json',
	)
);
flow_config_cli_assert_same( true, $GLOBALS['flow_config_cli_ability_calls'][0]['input']['validate_only'] ?? null, 'pipeline dry-run uses validation-only ability mode' );

flow_config_cli_reset();
( new BulkConfigCommand() )(
	array(),
	array(
		'scope'   => 'flow',
		'flow_id' => 52,
		'handler' => 'fixture',
		'config'  => $json,
		'dry-run' => true,
		'format'  => 'json',
	)
);
flow_config_cli_assert_same( true, $GLOBALS['flow_config_cli_ability_calls'][0]['input']['validate_only'] ?? null, 'flow dry-run uses validation-only ability mode' );
flow_config_cli_assert_same( array(), $GLOBALS['flow_config_cli_ability_calls'][0]['input']['handler_config'] ?? null, 'flow scope does not apply shared config to sibling flows' );
flow_config_cli_assert_same( $semantic, $GLOBALS['flow_config_cli_ability_calls'][0]['input']['flow_configs'][0]['handler_config'] ?? null, 'flow scope targets its selected flow config' );

flow_config_cli_reset();
$message = 'Process start/end from C:\\Temp with \\d+ items.';
flow_config_cli_invoke( 'update', array( 52 ), array( 'step' => 'step', 'set-user-message' => $message ) );
flow_config_cli_assert_same( $message, $GLOBALS['flow_config_cli_ability_calls'][0]['input']['user_message'] ?? null, 'set-user-message preserves semantic backslashes' );

$corrupt                        = array(
	'step' => array(
		'source_url'   => 'https:\\/\\/example.com\\/',
		'prompt_queue' => array( array( 'prompt' => 'Process start\\/end.' ) ),
		'path'         => 'C:\\Temp\\events.json',
		'regexp'       => '\\d+\\s+events',
	),
);
$GLOBALS['flow_config_cli_raw'] = json_encode( $corrupt );
$before                         = $GLOBALS['flow_config_cli_raw'];
flow_config_cli_reset();
flow_config_cli_invoke( 'repair_escaped_config', array( 52 ), array( 'format' => 'json' ) );
flow_config_cli_assert_same( $before, $GLOBALS['flow_config_cli_raw'], 'repair dry-run does not mutate config' );
flow_config_cli_assert_same( array(), $GLOBALS['flow_config_cli_cas_calls'], 'repair dry-run does not call CAS' );

flow_config_cli_reset();
flow_config_cli_invoke( 'repair_escaped_config', array( 52 ), array( 'format' => 'json', 'apply' => true ) );
$repaired = json_decode( $GLOBALS['flow_config_cli_raw'], true );
flow_config_cli_assert_same( 'https://example.com/', $repaired['step']['source_url'] ?? null, 'repair apply persists URL replacement' );
flow_config_cli_assert_same( 'Process start/end.', $repaired['step']['prompt_queue'][0]['prompt'] ?? null, 'repair apply persists prompt replacement' );
flow_config_cli_assert_same( 'C:\\Temp\\events.json', $repaired['step']['path'] ?? null, 'repair apply preserves Windows path backslashes' );
flow_config_cli_assert_same( '\\d+\\s+events', $repaired['step']['regexp'] ?? null, 'repair apply preserves regex backslashes' );
flow_config_cli_assert_same( $before, $GLOBALS['flow_config_cli_cas_calls'][0]['expected'] ?? null, 'repair CAS uses the exact reviewed raw snapshot' );
flow_config_cli_assert_same( array(), $GLOBALS['flow_config_cli_update_calls'], 'repair bypasses filtered update_flow boundary' );

$after_apply = $GLOBALS['flow_config_cli_raw'];
flow_config_cli_reset();
flow_config_cli_invoke( 'repair_escaped_config', array( 52 ), array( 'apply' => true, 'format' => 'json' ) );
flow_config_cli_assert_same( $after_apply, $GLOBALS['flow_config_cli_raw'], 'repeated repair is idempotent' );
flow_config_cli_assert_same( array(), $GLOBALS['flow_config_cli_cas_calls'], 'idempotent repair performs no write' );

$GLOBALS['flow_config_cli_raw']      = json_encode( $corrupt );
$GLOBALS['flow_config_cli_conflict'] = true;
flow_config_cli_reset();
flow_config_cli_invoke( 'repair_escaped_config', array( 52 ), array( 'apply' => true, 'format' => 'json' ) );
$concurrent = json_decode( $GLOBALS['flow_config_cli_raw'], true );
flow_config_cli_assert_same( 'https:\\/\\/example.com\\/', $concurrent['step']['source_url'] ?? null, 'concurrent modification rejection does not apply stale repair' );
flow_config_cli_assert_same( 'concurrent work', $concurrent['step']['prompt_queue'][1]['prompt'] ?? null, 'concurrent modification rejection preserves new queue work' );
flow_config_cli_assert( str_contains( implode( "\n", $GLOBALS['flow_config_cli_output'] ), 'changed after the repair preview was read' ), 'concurrent modification reports a clean retryable error' );

echo "\n{$passes} passed, " . count( $failures ) . " failed.\n";
exit( empty( $failures ) ? 0 : 1 );

} // Global namespace.
