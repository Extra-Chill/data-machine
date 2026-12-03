<?php
/**
 * Pure-PHP smoke tests for memory bundle artifact policy (#1543-#1545).
 *
 * Run with: php tests/memory-bundle-policy-smoke.php
 *
 * @package DataMachine\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/../' );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'DATAMACHINE_PENDING_ACTION_TRANSIENT_FALLBACK' ) ) {
	define( 'DATAMACHINE_PENDING_ACTION_TRANSIENT_FALLBACK', true );
}

// The host-smoke backend runs under WordPress Playground (PHP WASM), which does
// not define the STDERR stream constant. Define it so the assert helper can
// report failures instead of crashing on an undefined constant.
if ( ! defined( 'STDERR' ) ) {
	define( 'STDERR', fopen( 'php://stderr', 'w' ) );
}

$GLOBALS['datamachine_memory_policy_filters']    = array();
$GLOBALS['datamachine_memory_policy_actions']    = array();
$GLOBALS['datamachine_memory_policy_transients'] = array();
$GLOBALS['datamachine_memory_policy_options']    = array();

if ( ! function_exists( 'absint' ) ) {
	function absint( $value ): int {
		return abs( (int) $value );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ): string {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) ?? '' );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ): string {
		return trim( wp_strip_all_tags( (string) $value ) );
	}
}

if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( string $filename ): string {
		return preg_replace( '/[^a-zA-Z0-9._\/-]/', '', $filename ) ?? '';
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $value ): string {
		return strip_tags( (string) $value );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ): string {
		return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return 7;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $option, $default = false ) {
		return $GLOBALS['datamachine_memory_policy_options'][ $option ] ?? $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $option, $value, $autoload = null ): bool {
		unset( $autoload );
		$GLOBALS['datamachine_memory_policy_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	function add_option( string $option, $value = '', $deprecated = '', $autoload = 'yes' ): bool {
		unset( $deprecated, $autoload );
		if ( array_key_exists( $option, $GLOBALS['datamachine_memory_policy_options'] ) ) {
			return false;
		}
		$GLOBALS['datamachine_memory_policy_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( string $option ): bool {
		unset( $GLOBALS['datamachine_memory_policy_options'][ $option ] );
		return true;
	}
}

if ( ! function_exists( 'get_users' ) ) {
	function get_users( array $_args ): array {
		unset( $_args );
		return array( 7 );
	}
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in(): bool {
		return true;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $_capability ): bool {
		unset( $_capability );
		return true;
	}
}

if ( ! function_exists( 'user_can' ) ) {
	function user_can( int $_user_id, string $_capability ): bool {
		unset( $_user_id, $_capability );
		return true;
	}
}

if ( ! function_exists( 'size_format' ) ) {
	function size_format( int $bytes ): string {
		return $bytes . ' B';
	}
}

if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4(): string {
		static $i = 0;
		++$i;
		return sprintf( '00000000-0000-4000-8000-%012d', $i );
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( string $key, $value, int $_expiration ): bool {
		unset( $_expiration );
		$GLOBALS['datamachine_memory_policy_transients'][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( string $key ) {
		return $GLOBALS['datamachine_memory_policy_transients'][ $key ] ?? false;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( string $key ): bool {
		unset( $GLOBALS['datamachine_memory_policy_transients'][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$GLOBALS['datamachine_memory_policy_filters'][ $hook ][ $priority ][] = array(
			'callback'      => $callback,
			'accepted_args' => $accepted_args,
		);
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		add_filter( $hook, $callback, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) {
		$filters = $GLOBALS['datamachine_memory_policy_filters'][ $hook ] ?? array();
		ksort( $filters );
		foreach ( $filters as $callbacks ) {
			foreach ( $callbacks as $filter ) {
				$value = $filter['callback']( ...array_slice( array_merge( array( $value ), $args ), 0, $filter['accepted_args'] ) );
			}
		}

		return $value;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( string $hook, ...$args ): void {
		$GLOBALS['datamachine_memory_policy_actions'][] = array(
			'hook' => $hook,
			'args' => $args,
		);
	}
}

if ( ! function_exists( 'doing_action' ) ) {
	function doing_action( string $_hook = '' ): bool {
		unset( $_hook );
		return false;
	}
}

if ( ! function_exists( 'did_action' ) ) {
	function did_action( string $_hook = '' ): int {
		unset( $_hook );
		return 0;
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $message;
		private $data;

		public function __construct( string $code = '', string $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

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
}

require_once __DIR__ . '/agents-api-loader.php';
datamachine_tests_require_agents_api();
datamachine_tests_stub_resolution_request();
$GLOBALS['wp_rest_auth_cookie'] = true;
$GLOBALS['datamachine_tests_rest_request'] = true;
require_once __DIR__ . '/../vendor/autoload.php';

use DataMachine\Abilities\PermissionHelper;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_List_Entry;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Metadata;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Query;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Read_Result;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Scope;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Store_Capabilities;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Store;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Write_Result;
use DataMachine\Core\FilesRepository\AgentMemory;
use DataMachine\Engine\AI\Actions\PendingActionAuthorizationReceipt;
use DataMachine\Engine\AI\Actions\PendingActionStore;
use DataMachine\Engine\AI\Actions\ResolvePendingActionAbility;
use DataMachine\Engine\AI\Memory\MemorySectionArtifact;
use DataMachine\Engine\AI\Memory\MemorySectionPendingAction;
use DataMachine\Engine\AI\Memory\SelfMemoryWritePolicy;
use WP_Agent_Package_Artifact_Status as AgentBundleArtifactStatus;
use DataMachine\Engine\Bundle\AgentBundleManifest;

class MemoryPolicyFakeStore implements WP_Agent_Memory_Store {

	/** @var array<string, string> */
	public array $files = array();

	public function capabilities(): WP_Agent_Memory_Store_Capabilities {
		return WP_Agent_Memory_Store_Capabilities::none();
	}

	public function read( WP_Agent_Memory_Scope $scope, array $metadata_fields = WP_Agent_Memory_Metadata::FIELDS ): WP_Agent_Memory_Read_Result {
		unset( $metadata_fields );
		if ( ! array_key_exists( $scope->key(), $this->files ) ) {
			return WP_Agent_Memory_Read_Result::not_found();
		}

		$content = $this->files[ $scope->key() ];
		return new WP_Agent_Memory_Read_Result( true, $content, sha1( $content ), strlen( $content ), 123 );
	}

	public function write( WP_Agent_Memory_Scope $scope, string $content, ?string $_if_match = null, ?WP_Agent_Memory_Metadata $metadata = null ): WP_Agent_Memory_Write_Result {
		unset( $_if_match, $metadata );
		$this->files[ $scope->key() ] = $content;
		return WP_Agent_Memory_Write_Result::ok( sha1( $content ), strlen( $content ) );
	}

	public function exists( WP_Agent_Memory_Scope $scope ): bool {
		return array_key_exists( $scope->key(), $this->files );
	}

	public function delete( WP_Agent_Memory_Scope $scope ): WP_Agent_Memory_Write_Result {
		unset( $this->files[ $scope->key() ] );
		return WP_Agent_Memory_Write_Result::ok( '', 0 );
	}

	public function list_layer( WP_Agent_Memory_Scope $_scope_query, ?WP_Agent_Memory_Query $query = null ): array {
		unset( $query );
		unset( $_scope_query );
		return array();
	}

	public function list_subtree( WP_Agent_Memory_Scope $_scope_query, string $_prefix, ?WP_Agent_Memory_Query $query = null ): array {
		unset( $query );
		unset( $_scope_query, $_prefix );
		return array();
	}
}

function memory_policy_assert( bool $condition, string $message ): void {
	static $assertions = 0;
	++$assertions;
	if ( ! $condition ) {
		fwrite( fopen( 'php://stderr', 'w' ), "Assertion failed: {$message}\n" );
		exit( 1 );
	}
	echo "ok {$assertions} - {$message}\n";
}

function memory_policy_sign_receipt( array $claims ): array {
	$encoded = rtrim( strtr( base64_encode( wp_json_encode( $claims ) ), '+/', '-_' ), '=' );
	$secret = (string) get_option( PendingActionAuthorizationReceipt::OPTION_SECRET, '' );
	$signature = rtrim( strtr( base64_encode( hash_hmac( 'sha256', $encoded, $secret, true ) ), '+/', '-_' ), '=' );
	return array( 'token' => $encoded . '.' . $signature, 'claims' => $claims );
}

$store = new MemoryPolicyFakeStore();
$memory_store_resolutions = 0;
add_filter(
	'wp_agent_memory_store',
	static function ( $_default, array $_context ) use ( $store, &$memory_store_resolutions ) {
		unset( $_default, $_context );
		++$memory_store_resolutions;
		return $store;
	},
	10,
	2
);
MemorySectionPendingAction::register();
add_filter( 'wp_agent_pending_action_store', static fn() => PendingActionStore::adapter() );
add_filter( 'wp_agent_pending_action_resolver', static fn() => ResolvePendingActionAbility::adapter() );
PermissionHelper::set_agent_context( 42, 7 );

$memory_seed = new AgentMemory( 7, 42, 'MEMORY.md' );
$seed_result = $memory_seed->replace_all( "# MEMORY.md\n\n## Source quirks\nExisting note.\n" );
memory_policy_assert( true === $seed_result['success'], 'memory seed writes through active memory store' );
$scope_key = array_key_first( $store->files );
memory_policy_assert( is_string( $scope_key ), 'memory seed creates a scope key' );

echo "\n[1] Memory sections are bundle artifacts with ownership/status metadata\n";
$manifest = AgentBundleManifest::from_array(
	array(
		'schema_version' => 1,
		'bundle_slug'    => 'WooCommerce Brain',
		'bundle_version' => '2026.04.28',
		'exported_at'    => '2026-04-28T00:00:00Z',
		'exported_by'    => 'test',
		'agent'          => array(
			'slug'         => 'wc-agent',
			'label'        => 'WooCommerce Agent',
			'description'  => 'Maintains WooCommerce knowledge.',
			'agent_config' => array(),
		),
		'included'       => array(
			'memory'       => array( 'source-quirks' ),
			'pipelines'    => array(),
			'flows'        => array(),
			'handler_auth' => 'refs',
		),
	)
);
$artifact = MemorySectionArtifact::from_bundle_section( $manifest, 42, 'Source quirks', 'source_quirk', 'memory/source-quirks.md', "Existing note.\n", '2026-04-28T00:00:00Z' );
$row      = $artifact->to_array();
memory_policy_assert( 'bundle' === $row['owner'], 'bundle owner is tracked' );
memory_policy_assert( 42 === $row['agent_id'], 'agent identity is tracked' );
memory_policy_assert( 'source-quirks' === $row['section_id'], 'section id is normalized' );
memory_policy_assert( AgentBundleArtifactStatus::CLEAN === $row['local_status'], 'fresh bundle section is clean' );
memory_policy_assert( true === $artifact->can_auto_update_from_bundle(), 'clean bundle section can auto-update from bundle' );
memory_policy_assert( AgentBundleArtifactStatus::MODIFIED === $artifact->with_current_content( "Local edit.\n", '2026-04-28T01:00:00Z' )->local_status(), 'edited bundle section is modified' );
memory_policy_assert( true === $artifact->with_current_content( "Local edit.\n", '2026-04-28T01:00:00Z' )->should_stage_bundle_update(), 'modified bundle section should stage bundle update' );
memory_policy_assert( AgentBundleArtifactStatus::MISSING === $artifact->with_current_content( null, '2026-04-28T01:00:00Z' )->local_status(), 'missing bundle section is missing' );

echo "\n[2] Self-memory writes are scoped to current agent and operational section types\n";
$write = SelfMemoryWritePolicy::execute(
	array(
		'section'      => 'Run lessons',
		'section_type' => 'run_lesson',
		'content'      => 'MGS source needed narrower query terms.',
		'reason'       => 'Observed noisy result set.',
	)
);
memory_policy_assert( true === $write['success'], 'allowed self-memory write succeeds' );
memory_policy_assert( str_contains( $store->files[ $scope_key ], 'MGS source needed narrower query terms.' ), 'allowed self-memory write reaches active memory store' );

$cross_agent = SelfMemoryWritePolicy::execute(
	array(
		'agent_id'     => 99,
		'section'      => 'Run lessons',
		'section_type' => 'run_lesson',
		'content'      => 'Should not write.',
	)
);
memory_policy_assert( false === $cross_agent['success'] && 'cross_agent_denied' === $cross_agent['error_code'], 'cross-agent write is denied by default' );

$durable_fact = SelfMemoryWritePolicy::execute(
	array(
		'section'      => 'Facts',
		'section_type' => 'domain_fact',
		'content'      => 'WooCommerce was founded in 2008.',
	)
);
memory_policy_assert( false === $durable_fact['success'] && 'durable_fact_denied' === $durable_fact['error_code'], 'durable fact writes are rejected' );

echo "\n[3] Bundle-owned section overwrites are staged with redacted PendingAction preview\n";

// The host-smoke backend provides a real $wpdb but does not run the plugin's
// deferred migrations, so the durable pending-actions table is absent while
// has_database() still reports true. Create the table when a real database is
// present; pure-PHP runs (no real $wpdb) keep using the transient fallback.
global $wpdb;
if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_charset_collate' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
	PendingActionStore::create_table();
}

// On the real-WP host-smoke backend the runner is unauthenticated, so resolution
// authorization fails. Act as an administrator (the pure-PHP stubs simulate this
// with current_user_can => true) so staging and resolution share an authorized
// operator identity.
if ( function_exists( 'wp_set_current_user' ) && function_exists( 'get_users' ) ) {
	$smoke_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	if ( ! empty( $smoke_admins ) ) {
		wp_set_current_user( (int) $smoke_admins[0] );
	}
}

add_filter(
	'datamachine_memory_section_artifact',
	static function ( $_artifact, array $context ) use ( $artifact ) {
		unset( $_artifact );
		return 'Source quirks' === $context['section'] ? $artifact : null;
	},
	10,
	2
);

$staged = SelfMemoryWritePolicy::execute(
	array(
		'section'      => 'Source quirks',
		'section_type' => 'source_quirk',
		'content'      => 'token=super-secret-value should not appear in preview.',
		'mode'         => 'set',
		'reason'       => 'Bundle seed needs local approval before overwrite.',
	)
);
memory_policy_assert( true === $staged['staged'], 'bundle-owned overwrite is staged instead of applied' );
memory_policy_assert( ! str_contains( $store->files[ $scope_key ], 'super-secret-value' ), 'staged overwrite does not mutate memory immediately' );
$staged_preview = $staged['payload']['preview'] ?? array();
memory_policy_assert( str_contains( $staged_preview['diff'] ?? '', '[redacted]' ), 'preview diff redacts secret-like values' );
memory_policy_assert( ! str_contains( $staged_preview['diff'] ?? '', 'super-secret-value' ), 'preview diff does not expose secret-like value' );

$payload = PendingActionStore::get( $staged['action_id'] );
memory_policy_assert( is_array( $payload ) && MemorySectionPendingAction::KIND === $payload['kind'], 'pending action stores memory section kind' );

echo "\n[4] Memory apply authorizes before constructing AgentMemory or touching its store\n";
$security_staged = SelfMemoryWritePolicy::execute(
	array(
		'section'      => 'Source quirks',
		'section_type' => 'source_quirk',
		'content'      => 'Receipt-protected memory content.',
		'mode'         => 'set',
	)
);
$security_claim = PendingActionStore::claim_for_resolution( $security_staged['action_id'], 'memory-security-smoke' );
$security_input = $security_claim['apply_input'];
$security_receipt = PendingActionAuthorizationReceipt::issue( $security_claim, 'memory-security-smoke' );
$before_security_content = $store->files[ $scope_key ];
$before_security_resolutions = $memory_store_resolutions;

$memory_absent = MemorySectionPendingAction::apply( $security_input, $security_claim, array() );
memory_policy_assert( is_wp_error( $memory_absent ), 'memory apply rejects an absent receipt' );
memory_policy_assert( $before_security_content === $store->files[ $scope_key ] && $before_security_resolutions === $memory_store_resolutions, 'absent memory receipt has zero file, directory, or store-construction side effects' );

$memory_mismatch_input = $security_input;
$memory_mismatch_input['content'] = 'Mismatched memory content.';
$memory_mismatch = MemorySectionPendingAction::apply( $memory_mismatch_input, $security_claim, $security_receipt );
memory_policy_assert( is_wp_error( $memory_mismatch ), 'memory apply rejects mismatched input' );
memory_policy_assert( $before_security_content === $store->files[ $scope_key ] && $before_security_resolutions === $memory_store_resolutions, 'mismatched memory receipt has zero file, directory, or store-construction side effects' );

$expired_memory_claims = $security_receipt['claims'];
$expired_memory_claims['expires_at'] = time() - 1;
$memory_expired = MemorySectionPendingAction::apply( $security_input, $security_claim, memory_policy_sign_receipt( $expired_memory_claims ) );
memory_policy_assert( is_wp_error( $memory_expired ), 'memory apply rejects an expired receipt' );
memory_policy_assert( $before_security_content === $store->files[ $scope_key ] && $before_security_resolutions === $memory_store_resolutions, 'expired memory receipt has zero file, directory, or store-construction side effects' );

$memory_success = MemorySectionPendingAction::apply( $security_input, $security_claim, $security_receipt );
memory_policy_assert( true === ( $memory_success['success'] ?? false ), 'memory apply succeeds exactly once with a valid receipt' );
$after_memory_success = $store->files[ $scope_key ];
$after_memory_resolutions = $memory_store_resolutions;
$memory_replay = MemorySectionPendingAction::apply( $security_input, $security_claim, $security_receipt );
memory_policy_assert( is_wp_error( $memory_replay ), 'memory apply rejects a replayed receipt' );
memory_policy_assert( $after_memory_success === $store->files[ $scope_key ] && $after_memory_resolutions === $memory_store_resolutions, 'memory replay has zero duplicate file, directory, or store-construction side effects' );
PendingActionStore::complete_claim( $security_staged['action_id'], (string) $security_claim['receipt_nonce'], 'accepted', $memory_success, null, 'memory-security-smoke' );

echo "\n[5] PendingAction accept applies only the approved section; reject leaves memory untouched\n";
$accepted = ResolvePendingActionAbility::execute(
	array(
		'action_id' => $staged['action_id'],
		'decision'  => 'accepted',
	)
);
memory_policy_assert( true === $accepted['success'], 'accepted memory PendingAction resolves successfully' );
memory_policy_assert( str_contains( $store->files[ $scope_key ], 'super-secret-value' ), 'accepted memory PendingAction applies raw content to the target section' );
memory_policy_assert( null === PendingActionStore::get( $staged['action_id'] ), 'accepted PendingAction is deleted after resolution' );

$before_reject = $store->files[ $scope_key ];
$rejectable    = SelfMemoryWritePolicy::execute(
	array(
		'section'      => 'Source quirks',
		'section_type' => 'source_quirk',
		'content'      => 'Rejected content.',
		'mode'         => 'set',
	)
);
$rejected = ResolvePendingActionAbility::execute(
	array(
		'action_id' => $rejectable['action_id'],
		'decision'  => 'rejected',
	)
);
memory_policy_assert( true === $rejected['success'], 'rejected memory PendingAction resolves successfully' );
memory_policy_assert( sha1( $before_reject ) === sha1( $store->files[ $scope_key ] ), 'rejected memory PendingAction leaves memory untouched' );
memory_policy_assert( ! str_contains( $store->files[ $scope_key ], 'Rejected content.' ), 'rejected memory PendingAction does not apply proposed content' );

PermissionHelper::clear_agent_context();

echo "Memory bundle policy smoke passed.\n";
