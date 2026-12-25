<?php
/**
 * Pure-PHP smoke test for the queued email terminal result action (#4297).
 *
 * Covers `datamachine/send-email-queued` correlation handling:
 * - `datamachine_queued_email_result` fires `sent` on success.
 * - It fires `failed` after max attempts and on terminal failures.
 * - No action fires on an intermediate retry or without a correlation.
 * - Correlation never reaches `datamachine/send-email` input or logs.
 *
 * Run with: php tests/queued-email-result-smoke.php
 *
 * @package DataMachine\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$failed = 0;
$total  = 0;

function qer_assert( string $name, bool $cond, string $detail = '' ): void {
	global $failed, $total;
	++$total;
	if ( $cond ) {
		echo "  [PASS] $name\n";
		return;
	}
	echo "  [FAIL] $name" . ( $detail ? " - $detail" : '' ) . "\n";
	++$failed;
}

/* ---------------------------------------------------------------------------
 * Minimal WP stubs.
 * -------------------------------------------------------------------------*/

$GLOBALS['qer_filters']         = array();
$GLOBALS['qer_actions']         = array();
$GLOBALS['qer_logs']            = array();
$GLOBALS['qer_results']         = array();
$GLOBALS['qer_abilities']       = array();
$GLOBALS['qer_scheduled']       = array();
$GLOBALS['qer_action_id_seq']   = 5000;
$GLOBALS['qer_options']         = array();
$GLOBALS['qer_schedule_result'] = true;
$GLOBALS['qer_send_inputs']     = array();
$GLOBALS['qer_send_result']     = array( 'success' => true );
$GLOBALS['qer_manage_users']    = array( 1 => true );

class QER_Lock_Wpdb {
	public array $locks = array();

	public function prepare( string $query, ...$args ): array {
		return array( $query, $args );
	}

	public function get_var( array $prepared ): string {
		list( $query, $args ) = $prepared;
		$lock_name            = (string) ( $args[0] ?? '' );
		if ( str_contains( $query, 'GET_LOCK' ) ) {
			if ( isset( $this->locks[ $lock_name ] ) ) {
				return '0';
			}
			$this->locks[ $lock_name ] = true;
			return '1';
		}
		unset( $this->locks[ $lock_name ] );
		return '1';
	}
}

$GLOBALS['wpdb'] = new QER_Lock_Wpdb();

function add_filter( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['qer_filters'][ $hook ][] = $cb;
	return true;
}

function apply_filters( string $hook, $value, ...$args ) {
	foreach ( $GLOBALS['qer_filters'][ $hook ] ?? array() as $cb ) {
		$value = $cb( $value, ...$args );
	}
	return $value;
}

function add_action( string $hook, callable $cb, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['qer_actions'][ $hook ][] = array( $cb, $accepted_args );
	return true;
}

function do_action( string $hook, ...$args ): void {
	if ( 'datamachine_log' === $hook ) {
		$GLOBALS['qer_logs'][] = $args;
		return;
	}
	foreach ( $GLOBALS['qer_actions'][ $hook ] ?? array() as $entry ) {
		list( $cb, $accepted ) = $entry;
		$cb( ...array_slice( $args, 0, $accepted ) );
	}
}

function doing_action( string $hook ): bool {
	return 'wp_abilities_api_init' === $hook;
}

function did_action( string $hook ): bool {
	return false;
}

function wp_register_ability( string $id, array $args ): bool {
	$GLOBALS['qer_abilities'][ $id ] = $args;
	return true;
}

function wp_get_ability( string $id ) {
	if ( ! isset( $GLOBALS['qer_abilities'][ $id ] ) ) {
		return null;
	}
	$args = $GLOBALS['qer_abilities'][ $id ];
	return new class( $args ) {
		public function __construct( private array $args ) {}
		public function execute( array $input ) {
			return call_user_func( $this->args['execute_callback'], $input );
		}
	};
}

function user_can( int $user_id, string $capability ): bool {
	return ! empty( $GLOBALS['qer_manage_users'][ $user_id ] );
}

function get_user_by( string $field, int $user_id ) {
	return (object) array( 'ID' => $user_id );
}

function get_option( string $key, $default_value = null ) {
	return array_key_exists( $key, $GLOBALS['qer_options'] ) ? $GLOBALS['qer_options'][ $key ] : $default_value;
}

function add_option( string $key, $value, string $deprecated = '', bool $autoload = true ): bool {
	if ( array_key_exists( $key, $GLOBALS['qer_options'] ) ) {
		return false;
	}
	$GLOBALS['qer_options'][ $key ] = $value;
	return true;
}

function update_option( string $key, $value, bool $autoload = true ): bool {
	if ( ! array_key_exists( $key, $GLOBALS['qer_options'] ) || $GLOBALS['qer_options'][ $key ] === $value ) {
		return false;
	}
	$GLOBALS['qer_options'][ $key ] = $value;
	return true;
}

function delete_option( string $key ): bool {
	if ( ! array_key_exists( $key, $GLOBALS['qer_options'] ) ) {
		return false;
	}
	unset( $GLOBALS['qer_options'][ $key ] );
	return true;
}

function as_schedule_single_action( int $timestamp, string $hook, array $args = array(), string $group = '' ): int|false {
	if ( ! $GLOBALS['qer_schedule_result'] && 'datamachine_send_email_worker' === $hook ) {
		return false;
	}
	$id                              = ++$GLOBALS['qer_action_id_seq'];
	$GLOBALS['qer_scheduled'][ $id ] = array( 'hook' => $hook, 'args' => $args );
	return $id;
}

function as_enqueue_async_action( string $hook, array $args = array(), string $group = '' ): int|false {
	return as_schedule_single_action( time(), $hook, $args, $group );
}

function __( string $s, string $domain = '' ): string {
	return $s;
}

eval( 'namespace DataMachine\\Abilities; class PermissionHelper { public static bool $manage = true; public static int $user_id = 1; public static function can_manage(): bool { return self::$manage; } public static function can( string $action ): bool { return self::$manage; } public static function acting_user_id(): int { return self::$user_id; } public static function get_acting_agent_id(): ?int { return null; } public static function get_acting_token_id(): ?int { return null; } public static function is_authenticated_context(): bool { return false; } public static function is_system_context(): bool { return false; } }' );
eval( 'namespace DataMachine\\Core\\Database\\Agents; class Agents { public function get_agent(int $agent_id): ?array { return null; } } class AgentTokens { public function get_token(int $token_id) { return null; } public static function normalize_capability_payload(?array $payload): array { return array("allowed_capabilities" => $payload, "stored_payload" => $payload); } }' );

class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	public function get_error_message(): string {
		return $this->message;
	}
	public function get_error_code(): string {
		return $this->code;
	}
	public function get_error_data(): array {
		return $this->data;
	}
}

function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}

function absint( $value ): int {
	return abs( (int) $value );
}

function wp_salt( string $scheme = 'auth' ): string {
	return 'queued-email-result-smoke-' . $scheme;
}

function wp_generate_uuid4(): string {
	return sprintf( '00000000-0000-4000-8000-%012d', ++$GLOBALS['qer_action_id_seq'] );
}

/* ---------------------------------------------------------------------------
 * Load the queued ability with a recording send-email stand-in.
 * -------------------------------------------------------------------------*/

require_once __DIR__ . '/../inc/Abilities/AbilityRegistration.php';
require_once __DIR__ . '/../inc/Abilities/Email/EmailMailboxPermission.php';
require_once __DIR__ . '/../inc/Abilities/Publish/SendEmailQueuedAbility.php';

use DataMachine\Abilities\Publish\SendEmailQueuedAbility;

new SendEmailQueuedAbility();

$GLOBALS['qer_abilities']['datamachine/send-email'] = array(
	'execute_callback' => static function ( array $input ) {
		$GLOBALS['qer_send_inputs'][] = $input;
		return $GLOBALS['qer_send_result'];
	},
);

add_action(
	SendEmailQueuedAbility::RESULT_ACTION,
	static function ( string $status, array $correlation, array $meta ): void {
		$GLOBALS['qer_results'][] = array( $status, $correlation, $meta );
	},
	10,
	3
);

$queued = wp_get_ability( 'datamachine/send-email-queued' );

function qer_reset(): void {
	$GLOBALS['qer_logs']        = array();
	$GLOBALS['qer_results']     = array();
	$GLOBALS['qer_scheduled']   = array();
	$GLOBALS['qer_send_inputs'] = array();
}

function qer_worker_action(): array {
	foreach ( array_reverse( $GLOBALS['qer_scheduled'], true ) as $id => $action ) {
		if ( SendEmailQueuedAbility::WORKER_HOOK === $action['hook'] ) {
			return array( $id, $action['args'][0] );
		}
	}
	return array( 0, array() );
}

/**
 * Run the worker the way Action Scheduler would, bracketing execution with
 * begin/after hooks so the worker can report its action id.
 */
function qer_run_action( int $action_id, array $reference ): void {
	do_action( 'action_scheduler_begin_execute', $action_id, 'WP CLI' );
	$worker = new SendEmailQueuedAbility();
	$worker->runWorker( $reference );
	do_action( 'action_scheduler_after_execute', $action_id, null, 'WP CLI' );
}

$correlation = array(
	'kind'        => 'guest_digest_confirm',
	'request_id'  => 'req-4297',
	'record_id'   => 42,
	'is_guest'    => true,
	'nested'      => array( 'drop' => 'me' ),
	'bad key!'    => 'dropped',
	'ratio'       => 1.5,
	'long_value'  => str_repeat( 'x', 300 ),
);
$expected_correlation = array(
	'kind'       => 'guest_digest_confirm',
	'request_id' => 'req-4297',
	'record_id'  => 42,
	'is_guest'   => true,
);

$base_input = array(
	'to'      => 'person@example.com',
	'subject' => 'Confirm your digest',
	'body'    => 'Confirm here',
);

/* ---------------------------------------------------------------------------
 * Schema + sanitization.
 * -------------------------------------------------------------------------*/

echo "\nSchema and sanitization\n";
$schema = $GLOBALS['qer_abilities']['datamachine/send-email-queued']['input_schema']['properties'];
qer_assert( 'input schema documents optional correlation object', 'object' === ( $schema['correlation']['type'] ?? '' ) && array() === ( $schema['correlation']['default'] ?? null ) && str_contains( (string) ( $schema['correlation']['description'] ?? '' ), 'datamachine_queued_email_result' ) );
qer_assert( 'correlation is not required', ! in_array( 'correlation', $GLOBALS['qer_abilities']['datamachine/send-email-queued']['input_schema']['required'], true ) );
qer_assert( 'sanitizer keeps only bounded scalar pairs', $expected_correlation === SendEmailQueuedAbility::sanitizeCorrelation( $correlation ) );
$many = array();
for ( $i = 0; $i < 30; $i++ ) {
	$many[ 'k' . $i ] = $i;
}
qer_assert( 'sanitizer bounds key count to 20', 20 === count( SendEmailQueuedAbility::sanitizeCorrelation( $many ) ) );
qer_assert( 'sanitizer rejects overlong keys', array() === SendEmailQueuedAbility::sanitizeCorrelation( array( str_repeat( 'k', 65 ) => 'v' ) ) );
qer_assert( 'sanitizer treats non-array correlation as empty', array() === SendEmailQueuedAbility::sanitizeCorrelation( 'opaque' ) );

/* ---------------------------------------------------------------------------
 * Sent.
 * -------------------------------------------------------------------------*/

echo "\nSent\n";
qer_reset();
$GLOBALS['qer_send_result'] = array( 'success' => true );
$res = $queued->execute( array_merge( $base_input, array( 'correlation' => $correlation ) ) );
qer_assert( 'queue with correlation succeeds', true === ( $res['success'] ?? false ) );
list( $action_id, $reference ) = qer_worker_action();
$raw_args = serialize( $GLOBALS['qer_scheduled'] );
qer_assert( 'scheduler args omit correlation values', ! str_contains( $raw_args, 'req-4297' ) && ! str_contains( $raw_args, 'guest_digest_confirm' ) );
$stored = serialize( $GLOBALS['qer_options'] );
qer_assert( 'stored payload keeps correlation encrypted', '' !== $stored && ! str_contains( $stored, 'req-4297' ) );
qer_assert( 'queue logs omit correlation', ! str_contains( serialize( $res['logs'] ?? array() ) . serialize( $GLOBALS['qer_logs'] ), 'req-4297' ) );

qer_run_action( $action_id, $reference );
qer_assert( 'send-email executed once', 1 === count( $GLOBALS['qer_send_inputs'] ) );
$send_input = $GLOBALS['qer_send_inputs'][0] ?? array();
qer_assert( 'correlation never reaches send-email input', ! array_key_exists( 'correlation', $send_input ) && ! array_key_exists( '_correlation', $send_input ) && ! str_contains( serialize( $send_input ), 'req-4297' ) );
qer_assert( 'send-email input strips _attempt', ! array_key_exists( '_attempt', $send_input ) );
qer_assert( 'one sent result fired', 1 === count( $GLOBALS['qer_results'] ) && 'sent' === ( $GLOBALS['qer_results'][0][0] ?? '' ) );
qer_assert( 'sent result carries sanitized correlation', $expected_correlation === ( $GLOBALS['qer_results'][0][1] ?? null ) );
qer_assert( 'sent meta is attempt and action_id only', array( 'attempt' => 1, 'action_id' => $action_id ) === ( $GLOBALS['qer_results'][0][2] ?? null ) );
qer_assert( 'worker logs omit correlation', ! str_contains( serialize( $GLOBALS['qer_logs'] ), 'req-4297' ) && ! str_contains( serialize( $GLOBALS['qer_logs'] ), 'guest_digest_confirm' ) );

/* ---------------------------------------------------------------------------
 * Intermediate retries, then failed after max attempts.
 * -------------------------------------------------------------------------*/

echo "\nFailed after max attempts\n";
qer_reset();
$GLOBALS['qer_send_result'] = new WP_Error( 'email_send_failed', 'Failed to send to person@example.com', array( 'status' => 400 ) );
$queued->execute( array_merge( $base_input, array( 'correlation' => $correlation ) ) );
list( $first_id, $reference ) = qer_worker_action();
qer_run_action( $first_id, $reference );
qer_assert( 'no result on first intermediate retry', array() === $GLOBALS['qer_results'] );
list( $second_id, $reference ) = qer_worker_action();
qer_assert( 'retry was scheduled', $second_id > $first_id );
qer_run_action( $second_id, $reference );
qer_assert( 'no result on second intermediate retry', array() === $GLOBALS['qer_results'] );
list( $third_id, $reference ) = qer_worker_action();
qer_run_action( $third_id, $reference );
qer_assert( 'send-email attempted three times without correlation', 3 === count( $GLOBALS['qer_send_inputs'] ) && ! str_contains( serialize( $GLOBALS['qer_send_inputs'] ), 'req-4297' ) );
qer_assert( 'exactly one failed result after max attempts', 1 === count( $GLOBALS['qer_results'] ) && 'failed' === ( $GLOBALS['qer_results'][0][0] ?? '' ) );
qer_assert( 'failed result carries correlation', $expected_correlation === ( $GLOBALS['qer_results'][0][1] ?? null ) );
qer_assert(
	'failed meta carries attempt, action_id and non-secret error code',
	array( 'attempt' => 3, 'action_id' => $third_id, 'error' => 'email_send_failed' ) === ( $GLOBALS['qer_results'][0][2] ?? null ),
	json_encode( $GLOBALS['qer_results'][0][2] ?? null )
);
qer_assert( 'failed meta omits recipient-bearing message', ! str_contains( serialize( $GLOBALS['qer_results'] ), 'person@example.com' ) );

/* ---------------------------------------------------------------------------
 * Terminal failures.
 * -------------------------------------------------------------------------*/

echo "\nTerminal failures\n";
qer_reset();
$GLOBALS['qer_send_result'] = array( 'success' => true );
$queued->execute( array_merge( $base_input, array( 'correlation' => $correlation ) ) );
list( $action_id, $reference ) = qer_worker_action();
$GLOBALS['qer_manage_users'][1] = false;
qer_run_action( $action_id, $reference );
$GLOBALS['qer_manage_users'][1] = true;
qer_assert( 'authorization denial skips send-email', array() === $GLOBALS['qer_send_inputs'] );
qer_assert(
	'authorization denial fires failed result',
	array( array( 'failed', $expected_correlation, array( 'attempt' => 1, 'action_id' => $action_id, 'error' => 'email_queue_authorization_denied' ) ) ) === $GLOBALS['qer_results']
);

qer_reset();
$queued->execute( array_merge( $base_input, array( 'correlation' => $correlation ) ) );
list( $action_id, $reference ) = qer_worker_action();
$send_definition = $GLOBALS['qer_abilities']['datamachine/send-email'];
unset( $GLOBALS['qer_abilities']['datamachine/send-email'] );
qer_run_action( $action_id, $reference );
$GLOBALS['qer_abilities']['datamachine/send-email'] = $send_definition;
qer_assert( 'missing send ability fires failed result', 1 === count( $GLOBALS['qer_results'] ) && 'failed' === $GLOBALS['qer_results'][0][0] && 'email_queue_send_ability_missing' === ( $GLOBALS['qer_results'][0][2]['error'] ?? '' ) );

qer_reset();
$GLOBALS['qer_send_result'] = array( 'success' => false );
$queued->execute( array_merge( $base_input, array( 'correlation' => $correlation ) ) );
list( $action_id, $reference ) = qer_worker_action();
$GLOBALS['qer_schedule_result'] = false;
qer_run_action( $action_id, $reference );
$GLOBALS['qer_schedule_result'] = true;
qer_assert(
	'retry scheduling failure fires failed result',
	array( array( 'failed', $expected_correlation, array( 'attempt' => 1, 'action_id' => $action_id, 'error' => 'email_queue_retry_scheduling_failed' ) ) ) === $GLOBALS['qer_results']
);

/* ---------------------------------------------------------------------------
 * No correlation: nothing new fires.
 * -------------------------------------------------------------------------*/

echo "\nNo correlation\n";
qer_reset();
$GLOBALS['qer_send_result'] = array( 'success' => true );
$queued->execute( $base_input );
list( $action_id, $reference ) = qer_worker_action();
qer_run_action( $action_id, $reference );
qer_assert( 'uncorrelated send still delivers', 1 === count( $GLOBALS['qer_send_inputs'] ) );
qer_assert( 'no result action without correlation (sent)', array() === $GLOBALS['qer_results'] );

qer_reset();
$GLOBALS['qer_send_result'] = array( 'success' => false );
$queued->execute( array_merge( $base_input, array( 'correlation' => array( 'nested' => array( 'x' => 1 ) ) ) ) );
for ( $i = 0; $i < 3; $i++ ) {
	list( $action_id, $reference ) = qer_worker_action();
	qer_run_action( $action_id, $reference );
}
qer_assert( 'no result action when correlation sanitizes to empty (failed)', 3 === count( $GLOBALS['qer_send_inputs'] ) && array() === $GLOBALS['qer_results'] );

echo "\n$total assertions, $failed failed\n";
exit( $failed > 0 ? 1 : 0 );
