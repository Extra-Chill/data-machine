<?php
/** Canonical ability result presentation smoke. */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

function __( string $message, string $domain = '' ): string { unset( $domain ); return $message; }

require_once dirname( __DIR__ ) . '/inc/Core/AbilityResult.php';

use DataMachine\Core\AbilityResult;

$failures = 0;
$assert = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) { ++$failures; fwrite( STDERR, "FAIL: {$message}\n" ); }
};

$tool = AbilityResult::tool_envelope( array( 'value' => 7 ), 'demo', array( 'source' => 'test' ) );
$assert( true === $tool['success'] && 'demo' === $tool['tool_name'] && 7 === $tool['result']['value'] && 'test' === $tool['metadata']['source'], 'tool envelope fills canonical fields' );
$failed_tool = AbilityResult::tool_envelope(
	array(
		'success' => false,
		'error'   => 'no',
	),
	'demo'
);
$assert( ! isset( $failed_tool['result'] ), 'tool envelope does not recast failures as results' );

$collection = AbilityResult::collection_envelope(
	array( 'items' => array( array( 'id' => 7 ) ), 'per_page' => 20, 'filters_applied' => array( 'status' ) ),
	'items',
	array( 'data_key' => 'rows', 'data_extra' => array( 'scope' => 'mine' ), 'top_extra' => array( 'filters_applied' ) )
);
$assert( 1 === $collection['total'] && 7 === $collection['data']['rows'][0]['id'] && 'mine' === $collection['data']['scope'], 'collection envelope applies data and inferred total' );

if ( $failures ) { exit( 1 ); }
echo "Ability result presentation smoke passed.\n";
