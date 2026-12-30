<?php
/** Standalone draft and label behavior through the registered email abilities. */

use DataMachine\Abilities\Email\EmailAbilities;
use DataMachine\Abilities\Email\MailboxAbilities;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Abilities\Publish\SendEmailAbility;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;
use DataMachine\Engine\AI\Tools\AbilityToolAdapter;
use DataMachine\Engine\AI\Tools\ToolPolicyResolver;

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );
require __DIR__ . '/smoke-bootstrap.php';

// Standalone WordPress host shims. Do not replace Data Machine classes.
class WP_Error {
	public function __construct( private string $code, private string $message = '', private array $data = array() ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = '' ): string { return $text; }
function absint( $value ): int { return abs( (int) $value ); }
function get_current_user_id(): int { return $GLOBALS['user_id'] ?? 1; }
function is_user_logged_in(): bool { return true; }
function user_can( $id, $cap ): bool { return ( 1 === $id && 'manage_options' === $cap ) || ( 2 === $id && 'datamachine_use_tools' === $cap ); }
function current_user_can( $cap ): bool { return user_can( get_current_user_id(), $cap ); }
function wp_doing_cron(): bool { return false; }
function is_multisite(): bool { return false; }
function get_current_blog_id(): int { return 1; }
function wp_cache_delete( ...$args ): bool { return true; }
function site_url( $path = '' ): string { return 'https://example.test' . $path; }
function home_url(): string { return site_url(); }
function wp_salt( $scheme = 'auth' ): string { return 'mailbox-smoke-salt-' . $scheme; }
function wp_unslash( $value ): string { return stripslashes( $value ); }
function sanitize_text_field( $value ): string { return trim( $value ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ); }
function maybe_serialize( $value ): string { return serialize( $value ); }
function add_query_arg( $args, $url ): string { return $url . '?' . http_build_query( $args ); }
function wp_parse_url( $url ) { return parse_url( $url ); }
function is_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function wp_generate_uuid4(): string { return bin2hex( random_bytes( 16 ) ); }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function set_transient( $name, $value, $ttl ): bool { return update_option( $name, $value ); }
function get_transient( $name ) { return get_option( $name ); }
function delete_transient( $name ): bool { return delete_option( $name ); }
function get_site_option( $name, $default = false ) { return get_option( $name, $default ); }
function update_site_option( $name, $value ): bool { return update_option( $name, $value ); }
function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
function add_option( $name, $value ): bool {
	return ! isset( $GLOBALS['options'][ $name ] ) && update_option( $name, $value );
}
function update_option( $name, $value ): bool {
	if ( isset( $GLOBALS['options'][ $name ] ) && $GLOBALS['options'][ $name ] === $value ) {
		return false;
	}
	$GLOBALS['options'][ $name ] = $value;
	return true;
}
function delete_option( $name ): bool { unset( $GLOBALS['options'][ $name ] ); return true; }
function add_filter( $name, $callback ): void { $GLOBALS['hooks'][ $name ][] = $callback; }
function apply_filters( $name, $value, ...$args ) {
	foreach ( $GLOBALS['hooks'][ $name ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function add_action( $name, $callback ): void { add_filter( $name, $callback ); }
function do_action( $name, ...$args ): void {
	foreach ( $GLOBALS['hooks'][ $name ] ?? array() as $callback ) {
		$callback( ...$args );
	}
}
function doing_action( $name ): bool { return false; }
function did_action( $name ): int { return 0; }
function wp_register_ability( $name, $definition ): void { $GLOBALS['abilities'][ $name ] = $definition; }
function wp_mail( ...$args ): bool { throw new RuntimeException( 'Draft behavior must not call site mail.' ); }
function wp_strip_all_tags( $text ): string { return strip_tags( $text ); }


$GLOBALS['wpdb'] = new class() {
	public string $base_prefix = 'wp_';
	public function prepare( $sql, ...$args ): array { return $args; }
	public function get_row( $query, $format ): ?array {
		return array( 'wp_datamachine_agents', 7 ) === $query ? array( 'agent_id' => 7, 'owner_id' => 1, 'agent_config' => $GLOBALS['agent_config'] ?? array() ) : null;
	}
};

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// Minimal WordPress registry host for the real ability-to-tool resolver.
class WP_Abilities_Registry {
	public static function get_instance(): self { return new self(); }
	public function get_registered( string $slug ): ?Smoke_Ability {
		return isset( $GLOBALS['abilities'][ $slug ] ) ? new Smoke_Ability( $slug, $GLOBALS['abilities'][ $slug ] ) : null;
	}
}
class Smoke_Ability {
	public function __construct( private string $slug, private array $definition ) {}
	public function execute( array $input ): array|WP_Error { return run_ability( substr( $this->slug, strlen( 'datamachine/' ) ), $input ); }
	public function get_category(): string { return $this->definition['category']; }
	public function get_description(): string { return $this->definition['description']; }
	public function get_input_schema(): array { return $this->definition['input_schema']; }
}
class WP_AI_Client_Ability_Function_Resolver {
	public static function ability_name_to_function_name( string $slug ): string { return str_replace( array( '/', '-' ), '_', $slug ); }
}

function run_ability( string $slug, array $input ): array|WP_Error {
	$ability = $GLOBALS['abilities'][ 'datamachine/' . $slug ];
	return true === $ability['permission_callback']( $input ) ? $ability['execute_callback']( $input ) : new WP_Error( 'forbidden' );
}

require dirname( __DIR__, 2 ) . '/data-machine-business/tests/fixtures/mailbox-draft-network.php';
add_filter( 'datamachine_auth_providers', static fn( array $providers ) => $providers + array( 'email_imap' => new EmailAuth() ) );
new EmailAbilities();
new MailboxAbilities();
SendEmailAbility::ensure_registered();
$ref = connect_draft_mailbox();
check( ! is_wp_error( run_ability( 'email-mailbox-grant', array( 'name' => 'work', 'agent_id' => 7, 'operations' => array( 'draft', 'send', 'reply', 'organize', 'read', 'search' ) ) ) ), 'Owner grants existing operations' );
PermissionHelper::set_agent_context( 7, 1 );
$GLOBALS['agent_config'] = array( 'tool_policy' => array( 'mode' => 'allow', 'tools' => array( 'datamachine/email-save-draft' ) ) );
$tools = ( new ToolPolicyResolver() )->resolve( array( 'agent_id' => 7, 'modes' => array( 'system' ), 'ability_tools' => array(
	'send_email' => array( 'ability' => 'datamachine/send-email', 'modes' => array( 'system' ) ),
	'reply_email' => array( 'ability' => 'datamachine/email-reply', 'modes' => array( 'system' ) ),
) ) );
$exposed = array_column( $tools, 'execution_ability' );
$draft_tool = array_search( 'datamachine/email-save-draft', array_map( static fn( array $tool ) => $tool['execution_ability'] ?? '', $tools ), true );
check( in_array( 'datamachine/email-save-draft', $exposed, true ) && ! array_intersect( array( 'datamachine/send-email', 'datamachine/email-reply' ), $exposed ), 'The existing agent policy exposes drafts but neither delivery tool' );
check( true === $GLOBALS['abilities']['datamachine/send-email']['permission_callback']( array( 'auth_ref' => $ref ) ), 'Sending is excluded by tool policy, not a missing mailbox grant' );

$dir = sys_get_temp_dir() . '/email-draft-smoke-' . bin2hex( random_bytes( 8 ) );
mkdir( $dir );
$file = $dir . '/invoice.txt';
file_put_contents( $file, 'invoice' );
add_filter( 'datamachine_email_attachment_allowed_directories', static fn( array $paths ) => array_merge( $paths, array( $dir ) ) );
try {
	$draft = array( 'auth_ref' => $ref, 'to' => 'vendor@example.test', 'subject' => 'Re: Invoice', 'body' => 'Please review.', 'in_reply_to' => '<original@example.test>', 'attachments' => array( $file ) );
	$result = AbilityToolAdapter::execute( $draft_tool, $draft, $tools[ $draft_tool ] );
	check( array( 'success' => true, 'uid' => 'draft/1', 'folder' => 'drafts' ) === ( $result['result'] ?? null ), 'The agent saves an unsent threaded draft and receives its ID' );
	unset( $draft['in_reply_to'] );
	$draft['subject'] = 'Invoice';
	$result = run_ability( 'email-save-draft', $draft );
	check( 'draft/2' === ( $result['uid'] ?? null ), 'A new unsent draft receives its own ID' );
	check( array( 'POST /me/messages/draft%2F1/attachments', 'POST /me/messages/draft%2F2/attachments' ) === ( $GLOBALS['draft_attachments'] ?? array() ), 'Both saved drafts have their attachment' );
} finally {
	unlink( $file );
	rmdir( $dir );
}

$GLOBALS['message_labels'] = array( 'Keep' );
$label = array( 'auth_ref' => $ref, 'label' => 'Review' );
check( 'Review' === run_ability( 'email-create-label', $label )['label'], 'Create a label' );
check( array( 'Review' ) === run_ability( 'email-list-labels', array( 'auth_ref' => $ref ) )['labels'], 'List the created label' );
$result = run_ability( 'email-label', $label + array( 'uid' => 'original/1', 'action' => 'add' ) );
check( 1 === ( $result['labeled_count'] ?? null ) && array( 'Keep', 'Review' ) === $GLOBALS['message_labels'], 'Add a label without overwriting existing labels' );
$result = run_ability( 'email-batch-label', $label + array( 'search' => 'ALL', 'max' => 1, 'action' => 'remove' ) );
check( 1 === ( $result['labeled_count'] ?? null ) && array( 'Keep' ) === $GLOBALS['message_labels'], 'Remove only the named label in a bounded batch' );
// The built-in provider runs against a separate IMAP transport peer.
require __DIR__ . '/fixtures/imap-draft-network.php';
if ( ! function_exists( 'imap_open' ) ) {
	function imap_open( ...$args ): never { throw new RuntimeException( 'Unexpected real IMAP connection.' ); }
	define( 'SE_UID', 1 );
	define( 'ST_UID', 1 );
	define( 'FT_UID', 1 );
	define( 'SA_UIDNEXT', 8 );
	define( 'SA_UIDVALIDITY', 16 );
}
PermissionHelper::clear_agent_context();
add_filter( 'datamachine_mailbox_allow_private_host', static fn( bool $allow, string $host ): bool => $allow || 'imap.example.test' === $host );
$connected = run_ability( 'email-mailbox-connect', array( 'name' => 'local', 'credentials' => array( 'imap_host' => 'imap.example.test', 'imap_user' => 'inbox@example.test', 'imap_password' => 'fixture', 'drafts_folder' => 'Drafts' ) ) );
check( ! is_wp_error( $connected ), 'Connect a built-in mailbox without SMTP' );
$label['auth_ref'] = $connected['auth_ref'];
$GLOBALS['keyword_uids'] = array();
check( 'email_label_list_unsupported' === run_ability( 'email-list-labels', array( 'auth_ref' => $label['auth_ref'] ) )->get_error_code(), 'IMAP does not claim to know every label' );
$result = run_ability( 'email-label', $label + array( 'uid' => 7, 'action' => 'add' ) );
check( 1 === ( $result['labeled_count'] ?? null ) && array( 7 ) === $GLOBALS['keyword_uids'], 'Apply the IMAP keyword' );
$result = run_ability( 'email-batch-label', $label + array( 'search' => 'ALL', 'max' => 1, 'action' => 'remove' ) );
check( 1 === ( $result['labeled_count'] ?? null ) && ! $GLOBALS['keyword_uids'], 'Remove the IMAP keyword on a bounded batch' );
$result = run_ability( 'email-batch-label', $label + array( 'search' => 'UNSEEN', 'action' => 'add' ) );
check( ! is_wp_error( $result ) && 0 === $result['labeled_count'], 'A search with no matches labels nothing' );
$GLOBALS['ignore_keyword_store'] = true;
$result = run_ability( 'email-label', $label + array( 'uid' => 7, 'action' => 'add' ) );
check( is_wp_error( $result ) && 'email_label_store_failed' === $result->get_error_code(), 'Report when the server does not store a keyword' );
// Use real MIME serialization when WordPress core is available, never a mailer fake.
$wp_root = getenv( 'HOMEBOY_WORDPRESS_CORE_ROOT' ) ?: getenv( 'WORDPRESS_PATH' );
if ( $wp_root && is_file( $wp_root . '/wp-includes/PHPMailer/PHPMailer.php' ) ) {
	foreach ( array( 'Exception', 'PHPMailer', 'SMTP' ) as $class ) {
		require_once $wp_root . '/wp-includes/PHPMailer/' . $class . '.php';
	}
	mkdir( $dir );
	file_put_contents( $file, 'invoice' );
	try {
		$result = run_ability( 'email-save-draft', array_replace( $draft, array(
			'auth_ref'    => $connected['auth_ref'],
			'in_reply_to' => '<original@example.test>',
			'references'  => '<parent@example.test>',
			'bcc'         => 'review@example.test',
		) ) );
		check( array( 'success' => true, 'uid' => 40, 'folder' => 'Drafts' ) === $result, 'IMAP returns the appended draft UID, not the concurrent arrival UID' );
	} finally {
		unlink( $file );
		rmdir( $dir );
	}
} else {
	echo "IMAP draft MIME check skipped: set WORDPRESS_PATH to a WordPress core directory.\n";
}
echo "Email drafts and labels smoke passed.\n";
