<?php
/**
 * Pure-PHP smoke test for recipient-aware email reply Sent copies (#3045).
 *
 * Run with: php tests/email-reply-sent-copy-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Abilities {
	class PermissionHelper {
		public static function is_limited_to_site(): bool {
			return false;
		}
		public static function can( string $operation ): bool {
			return 'use_tools' === $operation;
		}
	}
}

namespace DataMachine\Core\Email {
	function imap_open( string $mailbox, string $user, string $password ): object {
		return (object) array( 'mailbox' => $mailbox );
	}

	function imap_append( object $connection, string $folder, string $message, string $flags ): bool {
		$GLOBALS['email_reply_sent_copies'][] = $message;
		return true;
	}

	function imap_close( object $connection ): bool {
		return true;
	}
}

namespace {
	if ( ! function_exists( 'imap_open' ) ) {
		function imap_open( mixed ...$args ): bool {
			return false;
		}
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	$failed = 0;
	$total  = 0;

	function email_reply_assert( string $name, bool $condition ): void {
		global $failed, $total;
		++$total;

		if ( $condition ) {
			echo "  [PASS] {$name}\n";
			return;
		}

		++$failed;
		echo "  [FAIL] {$name}\n";
	}

	function apply_filters( string $hook, $value ) {
		return 'datamachine_auth_providers' === $hook ? array( 'email_imap' => new class() {
			public function resolve_mailbox( string $ref, string $operation ): array {
				return array( 'credentials' => array( 'imap_user' => 'Mailbox@Example.com', 'imap_host' => 'imap.example.com', 'imap_password' => 'fixture' ) );
			}

			public function resolve_mailbox_for_principal( string $ref, string $operation, array $principal ): array {
				return $this->resolve_mailbox( $ref, $operation );
			}
		} ) : $value;
	}

	function is_email( $email ) {
		return is_string( $email ) && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
	}

	function wp_parse_url( string $url ) {
		return parse_url( $url );
	}

	$GLOBALS['email_reply_mail_calls']  = array();
	$GLOBALS['email_reply_sent_copies'] = array();
	function wp_mail( $to, $subject, $body, $headers = array() ): bool {
		$GLOBALS['email_reply_mail_calls'][] = compact( 'to', 'subject', 'body', 'headers' );
		return true;
	}

	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}

	class WP_Error {
		public function __construct( private string $code, private string $message = '', private array $data = array() ) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_data(): array {
			return $this->data;
		}
	}

	require_once dirname( __DIR__ ) . '/inc/Abilities/Email/EmailMailboxPermission.php';
	require_once dirname( __DIR__ ) . '/inc/Abilities/Email/EmailAbilitiesPermissions.php';
	require_once dirname( __DIR__ ) . '/inc/Abilities/Email/EmailDraftsAndLabels.php';
	require_once dirname( __DIR__ ) . '/inc/Abilities/Email/EmailAbilities.php';
	require_once dirname( __DIR__ ) . '/inc/Abilities/Publish/SendEmailAbility.php';

	require_once __DIR__ . '/fixtures/email-mailbox-provider-autoload.php';

	$reflection = new ReflectionClass( DataMachine\Abilities\Email\EmailAbilities::class );
	$ability    = $reflection->newInstanceWithoutConstructor();
	$principal  = array( 'user_id' => 42 );
	$input      = array( 'to' => 'person@example.net', 'subject' => 'Re: Hello', 'body' => 'Thanks', 'in_reply_to' => '<message@example.com>' );

	echo "\n[1] Configured mailbox recipient detection\n";
	$result = $ability->executePublicationReply( $input + array( 'cc' => 'mailbox@example.com' ), $principal );
	email_reply_assert( 'publication reply refuses a mailbox recipient', is_wp_error( $result ) && 'email_reply_mailbox_sender' === $result->get_error_code() );
	foreach ( array(
		'Cc' => $input + array( 'cc' => 'mailbox@example.com' ),
		'To' => array( 'to' => 'MAILBOX@EXAMPLE.COM' ) + $input,
	) as $field => $reply ) {
		$result = $ability->executeReply( $reply );
		email_reply_assert( "{$field} identity skips the synthetic Sent copy", ! is_wp_error( $result ) && $result['success'] && empty( $GLOBALS['email_reply_sent_copies'] ) );
	}
	$result = $ability->executePublicationReply( $input, $principal );
	email_reply_assert( 'external-only recipients retain the synthetic Sent copy', ! is_wp_error( $result ) && $result['success'] && 1 === count( $GLOBALS['email_reply_sent_copies'] ) );

	echo "\n[2] Mailto unsubscribe sender identity\n";
	$provider = new DataMachine\Core\Email\ImapMailboxProvider( array( 'imap_user' => 'authorized@example.com' ), 'email_imap:authorized', array() );
	$mailto_method = new ReflectionMethod( $provider, 'executeMailtoUnsubscribe' );
	$result = $mailto_method->invoke( $provider, 'mailto:unsubscribe@example.net?subject=remove' );
	$headers = end( $GLOBALS['email_reply_mail_calls'] )['headers'] ?? array();
	email_reply_assert( 'mailto unsubscribe succeeds', true === ( $result['success'] ?? false ) );
	email_reply_assert( 'mailto unsubscribe pins From identity', in_array( 'From: authorized@example.com', $headers, true ) );
	email_reply_assert( 'mailto unsubscribe pins Reply-To identity', in_array( 'Reply-To: authorized@example.com', $headers, true ) );

	echo "\n[3] Reply ability failure channel\n";
	$result = $ability->executeReply(
		array(
			'to'          => 'not-an-email',
			'subject'     => 'Re: Hello',
			'body'        => 'Thanks',
			'in_reply_to' => '<message@example.com>',
		)
	);
	email_reply_assert( 'invalid recipient returns WP_Error', is_wp_error( $result ) );
	email_reply_assert( 'invalid recipient has useful code', 'invalid_email_recipient' === $result->get_error_code() );
	email_reply_assert( 'invalid recipient preserves HTTP status', 400 === ( $result->get_error_data()['status'] ?? null ) );

	$reflection = new ReflectionClass( DataMachine\Abilities\Publish\SendEmailAbility::class );
	$send       = $reflection->newInstanceWithoutConstructor();
	$result     = $send->execute(
		array(
			'to'      => 'not-an-email',
			'subject' => 'Hello',
			'body'    => 'World',
		)
	);
	email_reply_assert( 'send invalid recipient returns WP_Error', is_wp_error( $result ) );
	email_reply_assert( 'send invalid recipient has useful code', 'invalid_email_recipient' === $result->get_error_code() );
	email_reply_assert( 'send invalid recipient preserves HTTP status', 400 === ( $result->get_error_data()['status'] ?? null ) );

	if ( 0 === $failed ) {
		echo "\n=== email-reply-sent-copy-smoke: all {$total} assertions passed ===\n";
		exit( 0 );
	}

	echo "\n=== email-reply-sent-copy-smoke: {$failed} FAIL of {$total} ===\n";
	exit( 1 );
}
