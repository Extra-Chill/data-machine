<?php
/**
 * Pure-PHP smoke for the identity a manual task run may name.
 *
 *   php tests/run-task-identity-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Core\Database\Agents {
	class Agents {
		private const ROWS = array(
			10 => array( 'agent_id' => 10, 'agent_slug' => 'editor', 'agent_name' => 'Editor', 'owner_id' => 6 ),
			20 => array( 'agent_id' => 20, 'agent_slug' => 'site', 'agent_name' => 'Site', 'owner_id' => 1 ),
			30 => array( 'agent_id' => 30, 'agent_slug' => 'shared', 'agent_name' => 'Shared', 'owner_id' => 7 ),
			40 => array( 'agent_id' => 40, 'agent_slug' => 'viewed', 'agent_name' => 'Viewed', 'owner_id' => 7 ),
		);
		public function get_agent( int $agent_id ): ?array {
			return self::ROWS[ $agent_id ] ?? null;
		}
		public function get_by_slug( string $slug ): ?array {
			foreach ( self::ROWS as $row ) {
				if ( $row['agent_slug'] === $slug ) {
					return $row;
				}
			}
			return null;
		}
	}
	class AgentAccess {
		public function get_access( string $agent_id, int $user_id ): ?\WP_Agent_Access_Grant {
			$roles = array( '30:6' => 'operator', '40:6' => 'viewer' );
			$role  = $roles[ $agent_id . ':' . $user_id ] ?? null;
			return null === $role ? null : new \WP_Agent_Access_Grant( $agent_id, $user_id, $role );
		}
	}
}

namespace DataMachine\Engine\Tasks {
	class TaskRegistry {
		public static function isRegistered( string $type ): bool {
			return 'example' === $type;
		}
		public static function getRegistry(): array {
			return array( 'example' => array( 'supports_run' => true, 'label' => 'Example' ) );
		}
	}
	class TaskScheduler {
		public static array $calls = array();
		public static function schedule( string $type, array $params, array $context = array() ): int {
			self::$calls[] = array( $type, $params, $context );
			return count( self::$calls );
		}
		public static function getLastScheduleError(): ?array {
			return null;
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['datamachine_test_caps']    = array(
		1 => array( 'manage_options', 'datamachine_manage_agents', 'datamachine_manage_flows' ),
		6 => array( 'datamachine_manage_flows' ),
	);
	$GLOBALS['datamachine_test_current'] = 0;
	$GLOBALS['datamachine_test_action']  = '';

	function esc_html( $text ): string {
		return htmlspecialchars( (string) $text );
	}

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
	function user_can( $user, string $capability, ...$args ): bool {
		unset( $args );
		return in_array( $capability, $GLOBALS['datamachine_test_caps'][ (int) $user ] ?? array(), true );
	}
	function current_user_can( string $capability, ...$args ): bool {
		return user_can( $GLOBALS['datamachine_test_current'], $capability, ...$args );
	}
	function get_current_user_id(): int {
		return (int) $GLOBALS['datamachine_test_current'];
	}
	function is_user_logged_in(): bool {
		return get_current_user_id() > 0;
	}
	function doing_action( string $hook = '' ): bool {
		return '' !== $hook && $hook === $GLOBALS['datamachine_test_action'];
	}
	function apply_filters( string $hook, $value, ...$args ) {
		unset( $hook, $args );
		return $value;
	}
	function absint( $value ): int {
		return abs( (int) $value );
	}
	function sanitize_title( $value ): string {
		return strtolower( trim( (string) $value ) );
	}
	function sanitize_key( $value ): string {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) );
	}
	function sanitize_text_field( $value ): string {
		return trim( strip_tags( (string) $value ) );
	}
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}

	require_once __DIR__ . '/smoke-bootstrap.php';

	use DataMachine\Abilities\PermissionHelper;
	use DataMachine\Abilities\SystemAbilities;
	use DataMachine\Engine\Tasks\TaskScheduler;

	$failures = 0;
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		echo ( $condition ? 'PASS' : 'FAIL' ) . ": {$message}\n";
		if ( ! $condition ) {
			++$failures;
		}
	};
	$run      = static fn( array $params ) => SystemAbilities::runTask( array( 'task_type' => 'example', 'task_params' => $params ) );
	$refused  = static function ( array $params ) use ( $run ): bool {
		$before = count( TaskScheduler::$calls );
		$result = $run( $params );
		return is_wp_error( $result ) && 403 === ( $result->get_error_data()['status'] ?? 0 ) && count( TaskScheduler::$calls ) === $before;
	};
	$allowed  = static fn( array $params ): bool => is_array( $run( $params ) );

	echo "[1] A flow manager\n";
	$GLOBALS['datamachine_test_current'] = 6;
	$assert( $allowed( array() ), 'can run a task without naming an identity' );
	$assert( $allowed( array( 'agent' => 'editor' ) ), 'can name an owned agent by slug' );
	$assert( $allowed( array( 'agent_id' => 10, 'user_id' => 6 ) ), 'can name an owned agent and themselves' );
	$assert( $allowed( array( 'agent_id' => 30, 'user_id' => 7 ) ), 'can name an agent they operate and its owner' );
	$assert( $refused( array( 'agent_id' => 40 ) ), 'cannot run as an agent they only view' );
	$assert( $refused( array( 'agent' => 'site' ) ), 'cannot name another agent by slug' );
	$assert( $refused( array( 'agent' => '20' ) ), 'cannot name another agent by numeric string' );
	$assert( $refused( array( 'agent_id' => 20 ) ), 'cannot name another agent by ID' );
	$assert( $refused( array( 'agent_id' => 10, 'agent_slug' => 'site' ) ), 'every named agent is checked' );
	$assert( $refused( array( 'context' => array( 'agent_id' => 20 ) ) ), 'nested context agent is checked' );
	$assert( $refused( array( 'user_id' => 1 ) ), 'cannot name another user' );
	$assert( $refused( array( 'context' => array( 'user_id' => 1 ) ) ), 'nested context user is checked' );
	$assert( $refused( array( 'agent' => 'missing' ) ), 'an unknown agent is refused' );

	echo "\n[2] A token narrowed to flow management\n";
	$GLOBALS['datamachine_test_current'] = 0;
	PermissionHelper::set_agent_context( 10, 6, array( 'datamachine_manage_flows' ), 3 );
	$assert( $allowed( array( 'agent_id' => 10 ) ), 'can name its own agent' );
	$assert( $refused( array( 'agent_id' => 20 ) ), 'cannot name another agent' );
	PermissionHelper::clear_agent_context();

	echo "\n[3] Administrators and scheduled runs\n";
	$GLOBALS['datamachine_test_current'] = 1;
	$assert( $allowed( array( 'agent' => 'editor', 'user_id' => 6 ) ), 'an administrator can name any agent and user' );
	$GLOBALS['datamachine_test_current'] = 0;
	$GLOBALS['datamachine_test_action']  = 'action_scheduler_run_queue';
	$assert( $allowed( array( 'agent_id' => 10, 'user_id' => 6 ) ), 'a scheduled run can name any agent and user' );

	echo "\n" . ( 0 === $failures ? 'All run-task identity checks passed.' : "{$failures} failed." ) . "\n";
	exit( 0 === $failures ? 0 : 1 );
}
