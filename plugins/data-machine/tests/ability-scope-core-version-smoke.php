<?php
/**
 * Pure-PHP smoke for token ability scope across supported WordPress versions.
 *
 *   php tests/ability-scope-core-version-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	$GLOBALS['datamachine_test_filters'] = array();

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
	}
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
	function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		unset( $priority, $accepted_args );
		$GLOBALS['datamachine_test_filters'][ $hook ][] = $callback;
		return true;
	}
	function apply_filters( string $hook, $value, ...$args ) {
		foreach ( $GLOBALS['datamachine_test_filters'][ $hook ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}
	function sanitize_text_field( $value ) {
		return trim( (string) $value );
	}
	function sanitize_key( $value ) {
		return strtolower( (string) $value );
	}

	require_once __DIR__ . '/smoke-bootstrap.php';

	use DataMachine\Abilities\AbilityScopePermissionFilter;
	use DataMachine\Abilities\PermissionHelper;

	$failures = 0;
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		echo ( $condition ? 'PASS' : 'FAIL' ) . ": {$message}\n";
		if ( ! $condition ) {
			++$failures;
		}
	};

	// Mirrors how each core version registers an ability and checks permission.
	$check = static function ( string $name, callable $callback, $input = null ) {
		$args       = apply_filters( 'wp_register_ability_args', array( 'category' => 'datamachine-flow', 'permission_callback' => $callback ), $name );
		$permission = $args['permission_callback']( $input );
		if ( version_compare( $GLOBALS['wp_version'], '7.1', '<' ) ) {
			return $permission;
		}
		$ability = new class( $args['category'] ) {
			public function __construct( private string $category ) {}
			public function get_category(): string {
				return $this->category;
			}
		};
		return apply_filters( 'wp_ability_permission_result', $permission, $name, $input, $ability );
	};
	$denied = static fn( $result ): bool => $result instanceof WP_Error && 'datamachine_ability_scope_denied' === $result->get_error_code();

	foreach ( array( '7.0', '7.0.2', '7.1', '7.2-beta1-64606-src' ) as $version ) {
		echo "[WordPress {$version}]\n";
		$GLOBALS['wp_version']               = $version;
		$GLOBALS['datamachine_test_filters'] = array();
		AbilityScopePermissionFilter::register();

		$scope = array(
			'scope'              => 'narrow',
			'ability_categories' => array( 'datamachine-content' ),
			'ability_allow'      => array( 'datamachine/get-flow' ),
			'ability_deny'       => array(),
			'capabilities'       => array( 'datamachine_manage_flows' ),
		);
		PermissionHelper::set_agent_context( 10, 7, $scope, 3 );
		$assert( $denied( $check( 'datamachine/delete-flow', static fn() => true ) ), 'ability outside the token scope is refused' );
		$assert( true === $check( 'datamachine/get-flow', static fn() => true ), 'ability named by the token scope is permitted' );
		$assert( false === $check( 'datamachine/get-flow', static fn() => false ), 'scope never grants what the ability refuses' );
		$assert( true === $check( 'other/tool', static fn() => true ), 'other namespaces are untouched' );

		PermissionHelper::set_agent_context( 10, 7, null, 3 );
		$assert( true === $check( 'datamachine/delete-flow', static fn() => true ), 'unrestricted token is permitted' );

		PermissionHelper::clear_agent_context();
		$calls = 0;
		$assert(
			true === $check(
				'datamachine/delete-flow',
				static function ( $input ) use ( &$calls ) {
					++$calls;
					return array( 'flow_id' => 4 ) === $input;
				},
				array( 'flow_id' => 4 )
			),
			'non-token caller is permitted and input reaches the ability check'
		);
		$assert( 1 === $calls, 'ability check runs once' );
	}

	echo "\n" . ( 0 === $failures ? 'All assertions passed.' : "{$failures} assertion(s) failed." ) . "\n";
	exit( $failures > 0 ? 1 : 0 );
}
