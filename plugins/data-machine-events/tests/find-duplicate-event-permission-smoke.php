<?php
/**
 * Standalone smoke test for the find-duplicate-event permission gate.
 *
 * The ability is a read-only fuzzy search, so it must be gated on
 * AbilityPermissions::canRead() (default `edit_posts`) rather than
 * `manage_options`.
 *
 * @package DataMachineEvents\Tests
 */

// phpcs:disable -- Standalone smoke doubles intentionally use global WordPress function names and state.

define( 'ABSPATH', __DIR__ );

$dme_test_capabilities = array();
$dme_test_filters      = array();
$dme_test_actions      = array();
$dme_test_abilities    = array();

function add_action( string $hook, callable $callback ): void {
	global $dme_test_actions;

	$dme_test_actions[ $hook ][] = $callback;
}

function do_action( string $hook ): void {
	global $dme_test_actions;

	foreach ( $dme_test_actions[ $hook ] ?? array() as $callback ) {
		$callback();
	}
}

function wp_register_ability( string $name, array $args ): void {
	global $dme_test_abilities;

	$dme_test_abilities[ $name ] = $args;
}

function __( string $text, string $domain = 'default' ): string {
	return $text;
}

function current_user_can( string $capability ): bool {
	global $dme_test_capabilities;

	return ! empty( $dme_test_capabilities[ $capability ] );
}

function add_filter( string $hook, callable $callback ): void {
	global $dme_test_filters;

	$dme_test_filters[ $hook ][] = $callback;
}

function remove_all_filters( string $hook ): void {
	global $dme_test_filters;

	unset( $dme_test_filters[ $hook ] );
}

function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	global $dme_test_filters;

	foreach ( $dme_test_filters[ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}

	return $value;
}

function dme_assert_permission( bool $expected, bool $actual, string $message ): void {
	if ( $expected !== $actual ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname( __DIR__ ) . '/inc/Abilities/AbilityPermissions.php';
require_once dirname( __DIR__ ) . '/inc/Abilities/DuplicateDetectionAbilities.php';

use DataMachineEvents\Abilities\DuplicateDetectionAbilities;

new DuplicateDetectionAbilities();
do_action( 'wp_abilities_api_init' );

$ability_name = 'data-machine-events/find-duplicate-event';
if ( ! isset( $dme_test_abilities[ $ability_name ]['permission_callback'] )
	|| ! is_callable( $dme_test_abilities[ $ability_name ]['permission_callback'] ) ) {
	fwrite( STDERR, "FAIL: {$ability_name} was not registered with a callable permission_callback\n" );
	exit( 1 );
}

$permission = $dme_test_abilities[ $ability_name ]['permission_callback'];

// Editor-like user: edit_posts but no manage_options.
$dme_test_capabilities = array(
	'edit_posts'        => true,
	'edit_others_posts' => true,
);
dme_assert_permission( true, (bool) $permission(), 'user with edit_posts but no manage_options is allowed' );

$dme_test_capabilities = array( 'edit_posts' => true );
dme_assert_permission( true, (bool) $permission(), 'user with only edit_posts is allowed' );

// User with neither capability.
$dme_test_capabilities = array();
dme_assert_permission( false, (bool) $permission(), 'user without edit_posts or manage_options is refused' );

// The read-capability filter is honored.
$dme_test_capabilities = array( 'dme_event_staff' => true );
dme_assert_permission( false, (bool) $permission(), 'custom capability alone is refused before filtering' );

add_filter( 'datamachine_events_read_capability', static fn(): string => 'dme_event_staff' );
dme_assert_permission( true, (bool) $permission(), 'filtered read capability grants access' );

$dme_test_capabilities = array( 'edit_posts' => true );
dme_assert_permission( false, (bool) $permission(), 'filtered read capability replaces the edit_posts default' );

remove_all_filters( 'datamachine_events_read_capability' );

fwrite( STDOUT, "Find duplicate event permission smoke passed (6 assertions).\n" );
