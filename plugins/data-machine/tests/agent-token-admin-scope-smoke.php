<?php
/**
 * Pure-PHP smoke for agent-administration permission helpers and the
 * authorize-flow default token scope.
 *
 *   php tests/agent-token-admin-scope-smoke.php
 *
 * Refs BET-197.
 *
 * @package DataMachine\Tests
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	// user_id => capability => bool.
	$GLOBALS['datamachine_test_user_caps'] = array();
	$GLOBALS['datamachine_test_current']   = 0;

	function user_can( $user, string $capability, ...$args ): bool {
		unset( $args );
		$user_id = is_object( $user ) ? (int) $user->ID : (int) $user;
		return ! empty( $GLOBALS['datamachine_test_user_caps'][ $user_id ][ $capability ] );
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
		return ( $GLOBALS['datamachine_test_doing_action'] ?? '' ) === $hook && '' !== $hook;
	}

	function sanitize_key( $key ) {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) );
	}

	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}

	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}

	function apply_filters( string $hook, $value, ...$args ) {
		unset( $hook, $args );
		return $value;
	}

	require_once __DIR__ . '/smoke-bootstrap.php';
	require_once __DIR__ . '/../inc/Core/Auth/AgentAuthorize.php';

	use DataMachine\Abilities\PermissionHelper;
	use DataMachine\Core\Auth\AgentAuthorize;

	$failures = 0;
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		echo ( $condition ? 'PASS' : 'FAIL' ) . ": {$message}\n";
		if ( ! $condition ) {
			++$failures;
		}
	};

	$admin_caps      = array(
		'manage_options'            => true,
		'datamachine_manage_agents' => true,
		'datamachine_manage_flows'  => true,
	);
	$subscriber_caps = array(
		'read'                         => true,
		'datamachine_create_own_agent' => true,
	);

	$GLOBALS['datamachine_test_user_caps'] = array(
		1 => $admin_caps,
		5 => $subscriber_caps,
	);

	$read_only_scope = array(
		'scope'              => 'read_only',
		'ability_categories' => array( 'datamachine-agent', 'datamachine-content' ),
		'ability_allow'      => array(),
		'ability_deny'       => array(),
		'capabilities'       => array( 'read', 'datamachine_use_tools' ),
	);
	$import_scope    = array(
		'scope'              => 'agent_bundle_import',
		'ability_categories' => array(),
		'ability_allow'      => array( 'datamachine/import-agent' ),
		'ability_deny'       => array(),
		'capabilities'       => array( 'datamachine_manage_agents' ),
	);

	echo "[1] Explicit ability scope\n";
	PermissionHelper::clear_agent_context();
	$assert( PermissionHelper::token_explicitly_allows_ability( 'datamachine/import-agent' ), 'no agent context is not restricted by token scope' );

	PermissionHelper::set_agent_context( 10, 5, null, 3 );
	$assert( PermissionHelper::token_explicitly_allows_ability( 'datamachine/import-agent' ), 'full-ceiling token is not restricted by token scope' );

	PermissionHelper::set_agent_context( 10, 1, $read_only_scope, 3 );
	$assert( PermissionHelper::can_use_ability( 'datamachine/import-agent', 'datamachine-agent' ), 'category grant passes the category check' );
	$assert( ! PermissionHelper::token_explicitly_allows_ability( 'datamachine/import-agent' ), 'category grant does not name import-agent explicitly' );

	PermissionHelper::set_agent_context( 10, 1, $import_scope, 3 );
	$assert( PermissionHelper::token_explicitly_allows_ability( 'datamachine/import-agent' ), 'explicit ability_allow names import-agent' );

	echo "\n[2] Owner capability in agent context\n";
	PermissionHelper::set_agent_context( 10, 5, null, 3 );
	$assert( ! PermissionHelper::agent_owner_can( 'manage_agents' ), 'subscriber-owned full-ceiling token owner cannot manage agents' );
	$assert( ! PermissionHelper::can_manage(), 'subscriber-owned full-ceiling token cannot manage' );
	$assert( ! PermissionHelper::can_administer_agents(), 'subscriber-owned token cannot administer agents' );

	PermissionHelper::set_agent_context( 10, 1, null, 3 );
	$assert( PermissionHelper::agent_owner_can( 'manage_agents' ), 'admin-owned token owner can manage agents' );

	PermissionHelper::clear_agent_context();
	$assert( ! PermissionHelper::agent_owner_can( 'manage_agents' ), 'owner check is false outside an agent context' );

	echo "\n[3] Agent administration outside agent context\n";
	$GLOBALS['datamachine_test_current'] = 1;
	$assert( PermissionHelper::can_administer_agents(), 'site administrator can administer agents' );
	$GLOBALS['datamachine_test_user_caps'][6] = array( 'datamachine_manage_agents' => true );
	$GLOBALS['datamachine_test_current']      = 6;
	$assert( PermissionHelper::can_manage(), 'operator role can manage' );
	$assert( ! PermissionHelper::can_administer_agents(), 'operator role without manage_options cannot administer every agent' );
	$GLOBALS['datamachine_test_current'] = 5;
	$assert( ! PermissionHelper::can_administer_agents(), 'subscriber cannot administer agents' );

	echo "\n[3b] Agent administration inside a queue run\n";
	$GLOBALS['datamachine_test_doing_action'] = 'action_scheduler_run_queue';
	$GLOBALS['datamachine_test_current']      = 0;
	PermissionHelper::clear_agent_context();
	$assert( PermissionHelper::can_administer_agents(), 'queue run with no acting principal can administer agents' );
	PermissionHelper::set_agent_context( 10, 6 );
	$assert( ! PermissionHelper::can_administer_agents(), 'queued agent with a delegated owner cannot administer agents' );
	PermissionHelper::set_agent_context( 10, 1 );
	$assert( PermissionHelper::can_administer_agents(), 'queued agent with an administrator owner can administer agents' );
	PermissionHelper::clear_agent_context();
	$GLOBALS['datamachine_test_doing_action'] = '';

	echo "\n[4] Authorize-flow default scope\n";
	$authorize = ( new ReflectionClass( AgentAuthorize::class ) )->newInstanceWithoutConstructor();
	$presets   = ( new ReflectionMethod( $authorize, 'get_scope_presets' ) )->invoke( $authorize );
	$default   = new ReflectionMethod( $authorize, 'get_default_scope_key' );

	$GLOBALS['datamachine_test_current'] = 5;
	$assert( 'read_only' === $default->invoke( $authorize, array( 'agent_config' => array() ), 'http://localhost/cb', $presets ), 'non-administrator defaults to read_only' );
	$assert( 'read_only' === $default->invoke( $authorize, array( 'agent_config' => array( 'default_scope' => 'full_owner_ceiling' ) ), 'http://localhost/cb', $presets ), 'agent config cannot default non-administrators to the full owner ceiling' );
	$assert( 'publisher' === $default->invoke( $authorize, array( 'agent_config' => array( 'default_scope' => 'publisher' ) ), 'http://localhost/cb', $presets ), 'agent config can pick another bounded default' );

	$GLOBALS['datamachine_test_current'] = 1;
	$assert( 'full_owner_ceiling' === $default->invoke( $authorize, array( 'agent_config' => array() ), 'http://localhost/cb', $presets ), 'administrator keeps the full owner ceiling default' );

	echo "\n" . ( 0 === $failures ? 'All assertions passed.' : "{$failures} assertion(s) failed." ) . "\n";
	exit( $failures > 0 ? 1 : 0 );
}
