<?php
/**
 * Verify the site-deletion filter declares only Data Machine's site tables.
 *
 * @package DataMachine\Tests
 */

use DataMachine\Core\Bootstrap\ActivationServiceProvider;

if ( defined( 'WPINC' ) ) {
	return;
}

define( 'ABSPATH', __DIR__ . '/' );

if ( ! function_exists( 'register_activation_hook' ) ) {
	function register_activation_hook( string $file, callable $callback ): void {}
	function register_deactivation_hook( string $file, callable $callback ): void {}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$GLOBALS['deletion_smoke_filters'][ $hook ][] = array( $callback, $accepted_args );
	}
}

$GLOBALS['wpdb'] = new class() {
	public string $base_prefix = 'custom_';
	public string $prefix      = 'custom_9_';

	public function get_blog_prefix( int $site_id ): string {
		return 1 === $site_id ? $this->base_prefix : $this->base_prefix . $site_id . '_';
	}
};

require_once dirname( __DIR__ ) . '/inc/Core/Bootstrap/ActivationServiceProvider.php';

ActivationServiceProvider::register_lifecycle_hooks( 'data-machine.php' );

$site_tables = array_filter(
	array_keys( ActivationServiceProvider::current_schema_requirements() ),
	static fn( string $name ): bool => str_starts_with( $name, 'custom_9_' )
);

foreach ( array( 15, 1 ) as $site_id ) {
	$prefix   = $GLOBALS['wpdb']->get_blog_prefix( $site_id );
	$existing = array( $prefix . 'posts', $prefix . 'other_plugin_table' );
	$actual   = $existing;
	$expected = array_merge(
		$existing,
		array_map( static fn( string $name ): string => $prefix . substr( $name, strlen( 'custom_9_' ) ), $site_tables )
	);

	foreach ( $GLOBALS['deletion_smoke_filters']['wpmu_drop_tables'] ?? array() as list( $callback, $accepted_args ) ) {
		$actual = $callback( ...array_slice( array( $actual, $site_id ), 0, $accepted_args ) );
	}

	sort( $actual );
	sort( $expected );
	if ( $actual !== $expected || ! in_array( $prefix . 'datamachine_jobs', $actual, true ) ) {
		fwrite( STDERR, "FAIL: Site {$site_id} should drop its Data Machine site tables but not network tables.\n" );
		exit( 1 );
	}
}

echo "Multisite table deletion smoke passed.\n";
