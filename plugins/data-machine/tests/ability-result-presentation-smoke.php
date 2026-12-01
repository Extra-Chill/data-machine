<?php
/** Canonical ability result presentation smoke. */

declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
	public function __construct( private string $code, private string $message, private $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( string $message, string $domain = '' ): string { unset( $domain ); return $message; }

require_once dirname( __DIR__ ) . '/inc/Core/AbilityResult.php';

use DataMachine\Core\AbilityResult;

$failures = 0;
$assert = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) { ++$failures; fwrite( STDERR, "FAIL: {$message}\n" ); }
};

$error = new WP_Error( 'forbidden', 'Denied.', array( 'status' => 403 ) );
$normalized = AbilityResult::normalize( $error );
$assert( false === $normalized['success'] && 'forbidden' === $normalized['wp_error_code'] && 403 === $normalized['wp_error_data']['status'], 'normalize presents WP_Error diagnostics' );
$assert( array( 'success' => true, 'data' => 'scalar' ) === AbilityResult::normalize( 'scalar' ), 'normalize wraps scalar success' );
$assert( array( 'success' => true, 'id' => 7 ) === AbilityResult::normalize( array( 'success' => true, 'id' => 7 ) ), 'normalize preserves array payload' );

$tool = AbilityResult::normalize_tool_envelope( array( 'value' => 7 ), 'demo', array( 'source' => 'test' ) );
$assert( true === $tool['success'] && 'demo' === $tool['tool_name'] && 7 === $tool['result']['value'] && 'test' === $tool['metadata']['source'], 'tool envelope fills canonical fields' );
$failed_tool = AbilityResult::normalize_tool_envelope( array( 'success' => false, 'error' => 'no' ), 'demo' );
$assert( ! isset( $failed_tool['result'] ), 'tool envelope does not recast failures as results' );

$collection = AbilityResult::collection_envelope(
	array( 'items' => array( array( 'id' => 7 ) ), 'per_page' => 20, 'filters_applied' => array( 'status' ) ),
	'items',
	array( 'data_key' => 'rows', 'data_extra' => array( 'scope' => 'mine' ), 'top_extra' => array( 'filters_applied' ) )
);
$assert( 1 === $collection['total'] && 7 === $collection['data']['rows'][0]['id'] && 'mine' === $collection['data']['scope'], 'collection envelope applies data and inferred total' );
$assert( array( array( 'id' => 1 ) ) === AbilityResult::cli_collection_payload( array( array( 'id' => 1 ) ), array(), 'items' ), 'CLI collection defaults to rows' );
$cli_envelope = AbilityResult::cli_collection_payload( array( array( 'id' => 1 ) ), array( 'filters_applied' => array( 'agent' ) ), 'items', true );
$assert( 1 === $cli_envelope['total'] && array( 'agent' ) === $cli_envelope['filters_applied'], 'CLI collection supports explicit envelope' );

if ( $failures ) { exit( 1 ); }
echo "Ability result presentation smoke passed.\n";
