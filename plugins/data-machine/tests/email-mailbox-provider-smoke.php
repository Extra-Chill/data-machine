<?php
/** Exercise registered email abilities against a connected account without IMAP or SMTP. */

namespace DataMachine\Abilities {
	class AbilityRegistration {
		public static function on_abilities_api_init( callable $callback ): void {
			$callback();
		}
	}

	class PermissionHelper {
		public static function is_limited_to_site(): bool {
			return false;
		}
		public static int $agent = 0;

		public static function can( string $operation ): bool {
			return 'use_tools' === $operation;
		}

		public static function can_manage(): bool {
			return false;
		}

		public static function acting_user_id(): int {
			return 42;
		}

		public static function get_acting_agent_id(): int {
			return self::$agent;
		}
	}
}

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public function get_agent( int $id ): ?array {
			return 7 === $id ? array( 'owner_id' => 42 ) : null;
		}
	}
}

namespace {
	use DataMachine\Abilities\Email\EmailAbilities;
	use DataMachine\Abilities\Email\MailboxAbilities;
	use DataMachine\Abilities\Fetch\FetchEmailAbility;
	use DataMachine\Abilities\PermissionHelper;
	use DataMachine\Core\Email\MailboxProvider;
	use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;

	define( 'ABSPATH', __DIR__ . '/' );
	require_once __DIR__ . '/fixtures/email-mailbox-provider-autoload.php';

	function __( string $text, string $domain = '' ): string {
		return $text;
	}

	class WP_Error {
		public function __construct( public string $code, public string $message, public array $data = array() ) {}

		public function get_error_code(): string {
			return $this->code;
		}
	}

	function is_wp_error( mixed $value ): bool {
		return $value instanceof WP_Error;
	}

	function is_email( mixed $value ): string|false {
		return filter_var( $value, FILTER_VALIDATE_EMAIL );
	}

	function absint( mixed $value ): int {
		return abs( (int) $value );
	}

	function sanitize_key( string $value ): string {
		return $value;
	}

	function get_site_option( string $name, mixed $default = false ): mixed {
		return $GLOBALS['mailbox_options'][ $name ] ?? $default;
	}

	function update_site_option( string $name, mixed $value ): bool {
		$GLOBALS['mailbox_options'][ $name ] = $value;
		return true;
	}

	function add_filter( string $name, callable $callback ): void {
		$GLOBALS['mailbox_filters'][ $name ] = $callback;
	}

	function apply_filters( string $name, mixed $value ): mixed {
		return isset( $GLOBALS['mailbox_filters'][ $name ] ) ? $GLOBALS['mailbox_filters'][ $name ]( $value ) : $value;
	}

	function wp_register_ability( string $name, array $definition ): void {
		$GLOBALS['mailbox_abilities'][ $name ] = $definition;
	}

	function run_mailbox_ability( string $name, array $input ): array|WP_Error {
		$ability = $GLOBALS['mailbox_abilities'][ 'datamachine/' . $name ];
		return $ability['permission_callback']( $input ) ? $ability['execute_callback']( $input ) : new WP_Error( 'ability_forbidden', 'Permission denied.' );
	}

	function check_mailbox( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
		echo "PASS: {$message}\n";
	}

	$provider = new class() implements MailboxProvider {
		public string $folder = 'INBOX';
		public bool $deleted  = false;
		public array $reply   = array();

		public function fetch( array $input ): array|WP_Error {
			if ( 'INBOX/id=01' !== $input['uid'] && 0 !== $input['uid'] ) {
				return new WP_Error( 'email_message_not_found', 'Unexpected identifier.' );
			}
			$items = $this->deleted || $input['folder'] !== $this->folder ? array() : array(
				array(
					'title'    => 'Hello',
					'content'  => $input['headers_only'] ? '' : 'Original body',
					'metadata' => array( 'uid' => 'INBOX/id=01', 'message_id' => '<message@example.test>' ),
				),
			);
			return array(
				'success' => true,
				'data'    => array( 'items' => $items, 'count' => count( $items ), 'total_matches' => count( $items ), 'offset' => 0, 'has_more' => false ),
				'logs'    => array(),
			);
		}

		public function reply( array $to, string $subject, string $body, array $options ): array|WP_Error {
			$this->reply = array( $to, $subject, $body, $options['In-Reply-To'] );
			return array( 'success' => true );
		}

		public function move( array $input, bool $batch ): array|WP_Error {
			if ( $batch || 'INBOX/id=01' !== $input['uid'] ) {
				return new WP_Error( 'email_move_failed', 'Unexpected identifier or mode.' );
			}
			$this->folder = $input['destination'];
			return array( 'success' => true );
		}

		public function delete( array $input, bool $batch ): array|WP_Error {
			if ( $batch || 'INBOX/id=01' !== $input['uid'] || $input['folder'] !== $this->folder ) {
				return new WP_Error( 'email_message_not_found', 'Unexpected identifier or folder.' );
			}
			$this->deleted = true;
			return array( 'success' => true );
		}

		public function send( array $to, string $subject, string $body, array $attachments, array $options ): array|WP_Error {
			throw new RuntimeException( 'Unexpected send.' );
		}

		public function forward( array $input, array $to ): array|WP_Error {
			throw new RuntimeException( 'Unexpected forward.' );
		}

		public function flag( array $input, bool $batch ): array|WP_Error {
			throw new RuntimeException( 'Unexpected flag.' );
		}

		public function unsubscribe( array $input, bool $batch ): array|WP_Error {
			throw new RuntimeException( 'Unexpected unsubscribe.' );
		}

		public function saveDraft( array $to, string $subject, string $body, array $attachments, array $options ): array|WP_Error {
			return new WP_Error( 'email_draft_unsupported' );
		}

		public function listLabels( array $input ): array|WP_Error {
			return new WP_Error( 'email_labels_unsupported' );
		}

		public function createLabel( array $input ): array|WP_Error {
			return new WP_Error( 'email_labels_unsupported' );
		}

		public function label( array $input, bool $batch ): array|WP_Error {
			return new WP_Error( 'email_labels_unsupported' );
		}

		public function testConnection(): array|WP_Error {
			throw new RuntimeException( 'Unexpected connection test.' );
		}
	};

	$auth          = new EmailAuth();
	$factory_calls = 0;
	add_filter( 'datamachine_auth_providers', static fn() => array( 'email_imap' => $auth ) );
	add_filter( 'datamachine_email_mailbox_providers', static function ( array $factories ) use ( $provider, &$factory_calls ): array {
		$factories['memory'] = static function ( array $account ) use ( $provider, &$factory_calls ): MailboxProvider {
			if ( 'connection-42' !== $account['credentials']['account_id'] || 'email_imap:connected' !== $account['ref'] || array( 'type' => 'user', 'id' => 42 ) !== $account['owner'] ) {
				throw new RuntimeException( 'Wrong account resolved.' );
			}
			++$factory_calls;
			return $provider;
		};
		return $factories;
	} );
	new MailboxAbilities();
	new EmailAbilities();
	new FetchEmailAbility();

	foreach ( array( 'fetch-email', 'email-move', 'email-delete' ) as $name ) {
		$types = array_column( $GLOBALS['mailbox_abilities'][ 'datamachine/' . $name ]['input_schema']['properties']['uid']['anyOf'], 'type' );
		check_mailbox( in_array( 'string', $types, true ) && in_array( 'integer', $types, true ), "{$name} accepts opaque and numeric message IDs" );
	}

	check_mailbox( $auth->save_named_account( 'connected', array( 'mailbox_provider' => 'memory', 'account_id' => 'connection-42', 'email' => 'connected@example.test' ), 'user', 42 ), 'saves an account with no IMAP credentials' );
	$ref    = array( 'auth_ref' => 'email_imap:connected' );
	$listed = run_mailbox_ability( 'email-mailboxes', array() );
	check_mailbox( $ref['auth_ref'] === $listed['mailboxes'][0]['auth_ref'] && 'connected@example.test' === $listed['mailboxes'][0]['email'] && ! isset( $listed['mailboxes'][0]['account_id'] ) && 0 === $factory_calls, 'discovery returns the same non-secret mailbox handle without invoking the factory' );
	check_mailbox( run_mailbox_ability( 'email-mailbox-grant', array( 'name' => 'connected', 'agent_id' => 7, 'operations' => array( 'read', 'search' ) ) )['success'], 'owner grants read and search through the registered ability' );

	PermissionHelper::$agent = 7;
	$list = run_mailbox_ability( 'fetch-email', $ref + array( 'headers_only' => true ) );
	$item = $list['data']['items'][0];
	$uid  = array( 'uid' => $item['metadata']['uid'] );
	check_mailbox( 'INBOX/id=01' === $uid['uid'] && '' === $item['content'], 'delegated agent lists headers with an opaque message ID' );
	$detail = run_mailbox_ability( 'fetch-email', $ref + $uid );
	check_mailbox( 'Original body' === $detail['data']['items'][0]['content'], 'detail fetch preserves the opaque identifier' );
	$delete = $ref + $uid + array( 'folder' => 'Archive' );
	$before = $factory_calls;
	$denied = run_mailbox_ability( 'email-delete', $delete );
	check_mailbox( is_wp_error( $denied ) && 'ability_forbidden' === $denied->get_error_code(), 'agent without delete grant is refused' );
	$denied = $GLOBALS['mailbox_abilities']['datamachine/email-delete']['execute_callback']( $delete );
	check_mailbox( is_wp_error( $denied ) && 'email_mailbox_forbidden' === $denied->get_error_code() && $before === $factory_calls && ! $provider->deleted, 'execute-time grant check likewise refuses before factory or operations' );

	PermissionHelper::$agent = 0;
	$result = run_mailbox_ability( 'email-reply', $ref + array( 'to' => 'person@example.test', 'subject' => 'Re: Hello', 'body' => 'Thanks', 'in_reply_to' => $item['metadata']['message_id'] ) );
	check_mailbox( $result['success'] && array( array( 'person@example.test' ), 'Re: Hello', 'Thanks', '<message@example.test>' ) === $provider->reply, 'reply uses the account implementation and keeps threading' );
	$result = run_mailbox_ability( 'email-move', $ref + $uid + array( 'destination' => 'Archive' ) );
	check_mailbox( $result['success'] && 'Archive' === $provider->folder, 'move uses the opaque identifier' );
	$result = run_mailbox_ability( 'email-delete', $delete );
	check_mailbox( $result['success'] && $provider->deleted, 'delete removes the moved message by opaque identifier' );
}
