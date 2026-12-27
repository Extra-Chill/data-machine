<?php
/**
 * Pure-PHP smoke for execution authority carried by queued jobs.
 *
 *   php tests/job-authority-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Core {
	class RunLifecycleStore {
		public function mark_job_created( int $job_id, array $job_data = array() ): bool {
			unset( $job_id, $job_data );
			return true;
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'ARRAY_A', 'ARRAY_A' );
	define( 'OBJECT', 'OBJECT' );

	$GLOBALS['datamachine_test_caps']    = array();
	$GLOBALS['datamachine_test_current'] = 0;

	function user_can( $user, string $capability, ...$args ): bool {
		unset( $args );
		$user_id = is_object( $user ) ? (int) $user->ID : (int) $user;
		return in_array( $capability, $GLOBALS['datamachine_test_caps'][ $user_id ] ?? array(), true );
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
		unset( $hook );
		return false;
	}
	function wp_doing_cron(): bool {
		return false;
	}
	function absint( $value ): int {
		return abs( (int) $value );
	}
	function sanitize_key( $key ): string {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) );
	}
	function sanitize_text_field( $value ): string {
		return trim( strip_tags( (string) $value ) );
	}
	function wp_json_encode( $value, int $flags = 0 ) {
		return json_encode( $value, $flags );
	}
	function current_time( string $type, bool $gmt = false ): string {
		unset( $type, $gmt );
		return '2026-01-01 00:00:00';
	}
	function apply_filters( string $hook, $value, ...$args ) {
		unset( $hook, $args );
		return $value;
	}
	function add_filter( ...$args ): bool {
		unset( $args );
		return true;
	}
	function do_action( string $hook, ...$args ): void {
		unset( $hook, $args );
	}
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}

	class wpdb {
		public string $prefix     = 'wp_';
		public string $last_error = '';
		public int $insert_id     = 0;
		public bool $fail_reads   = false;
		/** @var array<int,array<string,mixed>> */
		public array $rows = array();

		public function prepare( string $query, ...$args ): array {
			return array( $query, $args );
		}
		public function insert( $table, array $data, array $format ) {
			unset( $table );
			if ( count( $data ) !== count( $format ) ) {
				throw new RuntimeException( 'Insert formats do not match columns.' );
			}
			$this->last_error = '';
			$this->insert_id  = count( $this->rows ) + 1;

			$this->rows[ $this->insert_id ] = array( 'job_id' => $this->insert_id ) + $data;
			return 1;
		}
		public function update( $table, array $data, array $where, $format = null, $where_format = null ) {
			unset( $table, $format, $where_format );
			$this->rows[ $where['job_id'] ] = array_merge( $this->rows[ $where['job_id'] ], $data );
			return 1;
		}
		public function get_row( $query, $output = OBJECT ) {
			unset( $output );
			$this->last_error = $this->fail_reads ? 'server has gone away' : '';
			return $this->fail_reads ? null : ( $this->rows[ (int) end( $query[1] ) ] ?? null );
		}
	}

	$GLOBALS['wpdb'] = new wpdb();

	require_once __DIR__ . '/smoke-bootstrap.php';

	use DataMachine\Abilities\Job\ExecuteWorkflowAbility;
	use DataMachine\Abilities\PermissionHelper;
	use DataMachine\Core\Auth\JobAuthority;
	use DataMachine\Core\Database\Jobs\Jobs;

	$failures = 0;
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		echo ( $condition ? 'PASS' : 'FAIL' ) . ": {$message}\n";
		if ( ! $condition ) {
			++$failures;
		}
	};

	$GLOBALS['datamachine_test_caps'] = array(
		1 => array( 'manage_options', 'datamachine_manage_agents', 'datamachine_manage_flows', 'datamachine_manage_settings' ),
		6 => array( 'datamachine_manage_flows' ),
	);
	$flows_only                       = array(
		'scope'              => 'flows',
		'capabilities'       => array( 'datamachine_manage_flows' ),
		'ability_categories' => array( 'datamachine-content' ),
		'ability_allow'      => array( 'datamachine/run-flow' ),
		'ability_deny'       => array(),
	);

	$jobs = new Jobs();
	$wpdb = $GLOBALS['wpdb'];

	echo "[1] A scoped credential's limits are stored on its jobs\n";
	PermissionHelper::set_agent_context( 10, 1, $flows_only, 3 );
	$scoped = $jobs->create_job( array( 'execution_authority' => null ) );
	PermissionHelper::clear_agent_context();
	$stored = $jobs->get_execution_authority( (int) $scoped );
	$assert( array( 'datamachine_manage_flows' ) === ( $stored['allowed_capabilities'] ?? null ), 'capability allow-list is stored' );
	$assert( 1 === count( $stored['scopes'] ?? array() ), 'ability scope is stored' );

	echo "\n[2] The worker stays inside the stored limits\n";
	PermissionHelper::set_system_agent_context( 10, 1, $stored );
	$assert( PermissionHelper::can( 'manage_flows' ), 'granted capability works in the worker' );
	$assert( ! PermissionHelper::can( 'manage_agents' ), 'capability outside the stored list is refused in the worker' );
	$assert( PermissionHelper::can_use_ability( 'datamachine/run-flow', 'datamachine-flow' ), 'granted ability works in the worker' );
	$assert( ! PermissionHelper::can_use_ability( 'datamachine/delete-agent', 'datamachine-agent' ), 'ability outside the stored scope is refused in the worker' );
	$from_worker = $jobs->create_job( array() );
	PermissionHelper::clear_agent_context();
	$assert( $stored === $jobs->get_execution_authority( (int) $from_worker ), 'a job queued by the worker keeps the limits' );

	echo "\n[3] Child jobs inherit without a caller context\n";
	$child = $jobs->create_job( array( 'parent_job_id' => $scoped ) );
	$assert( $stored === $jobs->get_execution_authority( (int) $child ), 'child inherits from its parent job' );
	$linked = JobAuthority::while_running( (int) $scoped, static fn() => $jobs->create_job( array() ) );
	$assert( $stored === $jobs->get_execution_authority( (int) $linked ), 'a job created while another runs inherits from it' );
	$assert( 0 === JobAuthority::running_job_id(), 'running job is cleared afterwards' );

	echo "\n[4] Limits only ever narrow\n";
	$other = array(
		'allowed_capabilities' => array( 'datamachine_manage_flows', 'datamachine_manage_agents' ),
		'denied_capabilities'  => array(),
		'scopes'               => array(),
	);
	$both  = JobAuthority::intersect( $stored, $other );
	$assert( array( 'datamachine_manage_flows' ) === $both['allowed_capabilities'], 'intersection keeps only shared capabilities' );
	$assert( JobAuthority::intersect( null, $stored ) === $stored, 'an unrestricted context does not widen a job' );
	$assert( array() === JobAuthority::normalize( '{broken' )['allowed_capabilities'], 'an unreadable stored value grants nothing' );
	$wpdb->fail_reads = true;
	$assert( false === $jobs->create_job( array( 'parent_job_id' => $scoped ) ), 'a child is not created when the parent limits cannot be read' );
	$wpdb->fail_reads = false;

	echo "\n[5] Unscoped work is unchanged\n";
	$plain = $jobs->create_job( array() );
	$assert( ! array_key_exists( 'execution_authority', $wpdb->rows[ $plain ] ), 'work with no scoped credential stores nothing' );
	$assert( null === $jobs->get_execution_authority( (int) $plain ), 'a job without stored limits runs unrestricted' );
	PermissionHelper::set_agent_context( 10, 1, null, 3 );
	$full = $jobs->create_job( array() );
	PermissionHelper::clear_agent_context();
	$assert( null === $jobs->get_execution_authority( (int) $full ), 'a full-ceiling token stores no limits' );
	PermissionHelper::set_system_agent_context( 10, 1, null );
	$assert( PermissionHelper::can( 'manage_agents' ), 'a job without limits keeps the owner capabilities' );
	PermissionHelper::clear_agent_context();

	echo "\n[6] Tool settings in workflow job data\n";
	$ability = ( new ReflectionClass( ExecuteWorkflowAbility::class ) )->newInstanceWithoutConstructor();
	$filter  = new ReflectionMethod( $ability, 'withoutUntrustedToolSettings' );
	$input   = array(
		'ability_tools'    => array( 'example' => array() ),
		'host_tool_policy' => array( 'default' => 'local' ),
		'default_model'    => 'example',
	);
	$GLOBALS['datamachine_test_current'] = 1;
	$assert( $input === $filter->invoke( $ability, $input ), 'an administrator can set tool settings' );
	$GLOBALS['datamachine_test_current'] = 6;
	$assert( array( 'default_model' => 'example' ) === $filter->invoke( $ability, $input ), 'a flow manager keeps other job data but not tool settings' );
	$GLOBALS['datamachine_test_current'] = 0;
	PermissionHelper::set_agent_context( 10, 1, $flows_only, 3 );
	$assert( array( 'default_model' => 'example' ) === $filter->invoke( $ability, $input ), 'a scoped token cannot set tool settings' );
	PermissionHelper::clear_agent_context();

	echo "\n" . ( 0 === $failures ? 'All job authority checks passed.' : "{$failures} failed." ) . "\n";
	exit( 0 === $failures ? 0 : 1 );
}
