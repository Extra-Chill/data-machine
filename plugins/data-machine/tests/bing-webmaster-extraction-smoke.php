<?php
/**
 * Smoke test for Bing Webmaster extraction from Data Machine core.
 *
 * Run with: php tests/bing-webmaster-extraction-smoke.php
 */

$root     = dirname( __DIR__ );
$failures = array();

$must_not_contain = array(
	'data-machine.php'                         => 'BingWebmasterAbilities',
	'inc/Core/Bootstrap/RuntimeServiceProvider.php' => 'BingWebmaster',
	'uninstall.php'                            => 'datamachine_bing_webmaster_config',
);

foreach ( $must_not_contain as $relative_path => $needle ) {
	$contents = file_get_contents( $root . '/' . $relative_path );
	if ( false !== strpos( $contents, $needle ) ) {
		$failures[] = "{$relative_path} still contains {$needle}.";
	}
}

if ( file_exists( $root . '/inc/Api/Analytics.php' ) ) {
	$failures[] = 'Core Analytics REST API still exists.';
}

$business_root = dirname( $root ) . '/data-machine-business';
if ( is_dir( $business_root ) ) {
	$business_main = (string) file_get_contents( $business_root . '/data-machine-business.php' );
	if ( false !== strpos( $business_main, 'datamachine_analytics_ability_map' ) ) {
		$failures[] = 'Business still contributes analytics REST routes.';
	}
	$bing_ability = (string) file_get_contents( $business_root . '/inc/Abilities/Analytics/BingWebmasterAbilities.php' );
	if ( false === strpos( $bing_ability, "'datamachine/bing-webmaster'" ) ) {
		$failures[] = 'Business no longer registers the datamachine/bing-webmaster ability.';
	}
}

if ( file_exists( $root . '/inc/Abilities/Analytics/BingWebmasterAbilities.php' ) ) {
	$failures[] = 'Core BingWebmasterAbilities file still exists.';
}

if ( file_exists( $root . '/inc/Engine/AI/Tools/Global/BingWebmaster.php' ) ) {
	$failures[] = 'Core BingWebmaster tool file still exists.';
}

if ( $failures ) {
	fwrite( fopen( 'php://stderr', 'w' ), "FAILED: " . count( $failures ) . " Bing extraction assertion(s) failed.\n" );
	foreach ( $failures as $failure ) {
		fwrite( fopen( 'php://stderr', 'w' ), "- {$failure}\n" );
	}
	exit( 1 );
}

echo "All Bing Webmaster extraction smoke assertions passed.\n";
