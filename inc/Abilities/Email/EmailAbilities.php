<?php
/**
 * Email Abilities
 *
 * WordPress 6.9 Abilities API primitives for email CRUD operations.
 * Registers abilities for inbox management: reply, delete, move, flag.
 *
 * Send and Fetch abilities are registered separately in their respective files.
 * This class covers the remaining mailbox management operations.
 *
 * @package DataMachine\Abilities\Email
 */

namespace DataMachine\Abilities\Email;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Core\Email\MailboxProvider;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;

defined( 'ABSPATH' ) || exit;

class EmailAbilities {

	use EmailAbilitiesPermissions;
	use EmailDraftsAndLabels;

	private static bool $registered = false;

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		$this->registerAbilities();
		self::$registered = true;
	}

	private function registerAbilities(): void {
		$register_callback = function () {
			$this->registerDraftAndLabelAbilities();

			// Reply to an email.
			$this->registerAbility(
				'datamachine/email-reply',
				'checkReplyPermission',
				array(
					'label'            => __( 'Reply to Email', 'data-machine' ),
					'description'      => __( 'Send a reply to an email, maintaining thread headers', 'data-machine' ),
					'category'         => 'datamachine-email',
					'input_schema'     => self::inputSchema( array( 'to', 'subject', 'body', 'in_reply_to' ), array(
						'auth_ref'     => self::authRefProperty(),
						'to'           => array(
							'type'        => 'string',
							'description' => __( 'Recipient email address', 'data-machine' ),
						),
						'subject'      => array(
							'type'        => 'string',
							'description' => __( 'Reply subject (typically Re: original subject)', 'data-machine' ),
						),
						'body'         => array(
							'type'        => 'string',
							'description' => __( 'Reply body content', 'data-machine' ),
						),
						'in_reply_to'  => array(
							'type'        => 'string',
							'description' => __( 'Message-ID of the email being replied to', 'data-machine' ),
						),
						'references'   => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'References header chain for threading', 'data-machine' ),
						),
						'cc'           => array(
							'type'    => 'string',
							'default' => '',
						),
						'content_type' => array(
							'type'    => 'string',
							'default' => 'text/html',
						),
					) ),
					'output_schema'    => self::resultSchema( array( 'logs' => array( 'type' => 'array' ) ) ),
					'execute_callback' => array( $this, 'executeReply' ),
				)
			);

			// Delete an email via IMAP.
			$this->registerAbility(
				'datamachine/email-delete',
				'checkDeletePermission',
				array(
					'label'            => __( 'Delete Email', 'data-machine' ),
					'description'      => __( 'Delete (expunge) an email by UID from the IMAP server', 'data-machine' ),
					'category'         => 'datamachine-email',
					'input_schema'     => self::inboxSchema( array( 'uid' ), array(
						'uid' => array(
							'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'integer' ) ),
							'description' => __( 'Message UID to delete', 'data-machine' ),
						),
					) ),
					'output_schema'    => self::resultSchema(),
					'execute_callback' => array( $this, 'executeDelete' ),
				)
			);

			// Move an email to a different folder.
			$this->registerAbility(
				'datamachine/email-move',
				'checkMovePermission',
				array(
					'label'            => __( 'Move Email', 'data-machine' ),
					'description'      => __( 'Move an email to a different IMAP folder', 'data-machine' ),
					'category'         => 'datamachine-email',
					'input_schema'     => self::inboxSchema( array( 'uid', 'destination' ), array(
						'uid'         => array(
							'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'integer' ) ),
							'description' => __( 'Message UID to move', 'data-machine' ),
						),
						'destination' => array(
							'type'        => 'string',
							'description' => __( 'Target folder (e.g., Archive, Trash)', 'data-machine' ),
						),
					) ),
					'output_schema'    => self::resultSchema(),
					'execute_callback' => array( $this, 'executeMove' ),
				)
			);

			// Flag/unflag an email.
			$this->registerAbility(
				'datamachine/email-flag',
				'checkFlagPermission',
				array(
					'label'            => __( 'Flag Email', 'data-machine' ),
					'description'      => __( 'Set or clear IMAP flags on an email (Seen, Flagged, etc.)', 'data-machine' ),
					'category'         => 'datamachine-email',
					'input_schema'     => self::inboxSchema( array( 'uid', 'flag' ), array(
						'uid'    => array(
							'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'integer' ) ),
							'description' => __( 'Message UID', 'data-machine' ),
						),
						'flag'   => array(
							'type'        => 'string',
							'description' => __( 'IMAP flag: Seen, Flagged, Answered, Deleted, Draft', 'data-machine' ),
						),
						'action' => array(
							'type'        => 'string',
							'default'     => 'set',
							'description' => __( 'set or clear the flag', 'data-machine' ),
						),
					) ),
					'output_schema'    => self::resultSchema(),
					'execute_callback' => array( $this, 'executeFlag' ),
				)
			);

			// Batch move: search → move all matches.
			$this->registerAbility(
				'datamachine/email-batch-move',
				'checkBatchMovePermission',
				array(
					'label'            => __( 'Batch Move Emails', 'data-machine' ),
					'description'      => __( 'Move all emails matching a search to a destination folder', 'data-machine' ),
					'category'         => 'datamachine-email',
					'input_schema'     => self::inboxSchema( array( 'search', 'destination' ), array(
						'search'      => array(
							'type'        => 'string',
							'description' => __( 'IMAP search criteria (e.g., FROM "github.com")', 'data-machine' ),
						),
						'destination' => array(
							'type'        => 'string',
							'description' => __( 'Target folder (e.g., Archive)', 'data-machine' ),
						),
						'max'         => self::maximumProperty( 500, __( 'Maximum messages to move (safety limit)', 'data-machine' ) ),
					) ),
					'output_schema'    => self::resultSchema( array(
						'moved_count'   => array( 'type' => 'integer' ),
						'total_matches' => array( 'type' => 'integer' ),
					) ),
					'execute_callback' => array( $this, 'executeBatchMove' ),
				)
			);

			// Batch flag: search → flag/unflag all matches.
			$this->registerAbility(
				'datamachine/email-batch-flag',
				'checkBatchFlagPermission',
				array(
					'label'            => __( 'Batch Flag Emails', 'data-machine' ),
					'description'      => __( 'Set or clear a flag on all emails matching a search', 'data-machine' ),
					'category'         => 'datamachine-email',
					'input_schema'     => self::inboxSchema( array( 'search', 'flag' ), array(
						'search' => self::searchProperty(),
						'flag'   => array(
							'type'        => 'string',
							'description' => __( 'Flag: Seen, Flagged, Answered, Deleted, Draft', 'data-machine' ),
						),
						'action' => array(
							'type'        => 'string',
							'default'     => 'set',
							'description' => __( 'set or clear', 'data-machine' ),
						),
						'max'    => self::maximumProperty( 500 ),
					) ),
					'output_schema'    => self::resultSchema( array(
						'flagged_count' => array( 'type' => 'integer' ),
						'total_matches' => array( 'type' => 'integer' ),
					) ),
					'execute_callback' => array( $this, 'executeBatchFlag' ),
				)
			);

			// Batch delete: search → delete all matches.
			$this->registerAbility(
				'datamachine/email-batch-delete',
				'checkBatchDeletePermission',
				array(
					'label'            => __( 'Batch Delete Emails', 'data-machine' ),
					'description'      => __( 'Delete all emails matching a search', 'data-machine' ),
					'category'         => 'datamachine-email',
					'input_schema'     => self::inboxSchema( array( 'search' ), array(
						'search' => self::searchProperty(),
						'max'    => self::maximumProperty( 100, __( 'Maximum messages to delete (safety limit, lower default)', 'data-machine' ) ),
					) ),
					'output_schema'    => self::resultSchema( array(
						'deleted_count' => array( 'type' => 'integer' ),
						'total_matches' => array( 'type' => 'integer' ),
					) ),
					'execute_callback' => array( $this, 'executeBatchDelete' ),
				)
			);

			// Unsubscribe from a mailing list.
			$this->registerAbility(
				'datamachine/email-unsubscribe',
				'checkUnsubscribePermission',
				array(
					'label'            => __( 'Unsubscribe from Email', 'data-machine' ),
					'description'      => __( 'Unsubscribe from a mailing list using List-Unsubscribe headers', 'data-machine' ),
					'category'         => 'datamachine-email',
					'input_schema'     => self::inboxSchema( array( 'uid' ), array(
						'uid' => array(
							'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'integer' ) ),
							'description' => __( 'Message UID to unsubscribe from', 'data-machine' ),
						),
					) ),
					'output_schema'    => self::resultSchema( array( 'method' => array( 'type' => 'string' ) ) ),
					'execute_callback' => array( $this, 'executeUnsubscribe' ),
				)
			);

			// Batch unsubscribe from all matching senders.
			$this->registerAbility(
				'datamachine/email-batch-unsubscribe',
				'checkBatchUnsubscribePermission',
				array(
					'label'            => __( 'Batch Unsubscribe', 'data-machine' ),
					'description'      => __( 'Unsubscribe from all mailing lists matching a search', 'data-machine' ),
					'category'         => 'datamachine-email',
					'input_schema'     => self::inboxSchema( array( 'search' ), array(
						'search' => self::searchProperty(),
						'max'    => self::maximumProperty( 20, __( 'Max unique senders to unsubscribe from (deduped by sender)', 'data-machine' ) ),
					) ),
					'output_schema'    => self::resultSchema( array(
						'results'      => array( 'type' => 'array' ),
						'unsubscribed' => array( 'type' => 'integer' ),
						'failed'       => array( 'type' => 'integer' ),
						'no_header'    => array( 'type' => 'integer' ),
					), false ),
					'execute_callback' => array( $this, 'executeBatchUnsubscribe' ),
				)
			);

			// Test IMAP connection.
			$this->registerAbility(
				'datamachine/email-test-connection',
				'checkTestConnectionPermission',
				array(
					'label'            => __( 'Test Email Connection', 'data-machine' ),
					'description'      => __( 'Test IMAP connection with stored credentials', 'data-machine' ),
					'category'         => 'datamachine-email',
					'input_schema'     => array(
						'type'       => 'object',
						'properties' => array( 'auth_ref' => self::authRefProperty() ),
					),
					'output_schema'    => self::resultSchema( array( 'mailbox_info' => array( 'type' => 'object' ) ) ),
					'execute_callback' => array( $this, 'executeTestConnection' ),
				)
			);
		};

		AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/** Shared integer limit property, retaining operation-specific defaults and descriptions. */
	private static function maximumProperty( int $default_value, ?string $description = null ): array {
		$property = array(
			'type'    => 'integer',
			'default' => $default_value,
		);
		if ( null !== $description ) {
			$property['description'] = $description;
		}
		return $property;
	}

	/** Shared authenticated inbox input contract. */
	private static function inboxSchema( array $required, array $properties ): array {
		return self::inputSchema( $required, array_merge(
			array(
				'auth_ref' => self::authRefProperty(),
				'folder'   => self::folderProperty(),
			),
			$properties
		) );
	}

	/** Shared source folder property. */
	private static function folderProperty(): array {
		return array(
			'type'    => 'string',
			'default' => 'INBOX',
		);
	}

	/** Shared IMAP search property. */
	private static function searchProperty(): array {
		return array(
			'type'        => 'string',
			'description' => __( 'IMAP search criteria', 'data-machine' ),
		);
	}

	/** Build the common object input contract without repeating registration scaffolding. */
	private static function inputSchema( array $required, array $properties ): array {
		return array(
			'type'       => 'object',
			'required'   => $required,
			'properties' => $properties,
		);
	}

	/** Attach operation-specific permissions and shared REST visibility. */
	private function registerAbility( string $name, string|\Closure $permission_callback, array $definition ): void {
		wp_register_ability( $name, array_merge(
			$definition,
			array(
				'permission_callback' => is_string( $permission_callback ) ? array( $this, $permission_callback ) : $permission_callback,
				'meta'                => array( 'show_in_rest' => true ) + ( $definition['meta'] ?? array() ),
			)
		) );
	}

	/** Shared mutation result contract, extended by operation-specific properties. */
	private static function resultSchema( array $properties = array(), bool $include_error = true ): array {
		$schema = array(
			'type'       => 'object',
			'properties' => array_merge(
				array(
					'success' => array( 'type' => 'boolean' ),
					'message' => array( 'type' => 'string' ),
					'error'   => array( 'type' => 'string' ),
				),
				$properties
			),
		);
		if ( ! $include_error ) {
			unset( $schema['properties']['error'] );
		}
		return $schema;
	}

	private static function authRefProperty(): array {
		return array(
			'type'        => 'string',
			'default'     => 'email_imap:default',
			'description' => __( 'Non-secret mailbox auth ref', 'data-machine' ),
		);
	}

	/**
	 * Reply to an email with threading headers.
	 */
	public function executeReply( array $input ): array|\WP_Error {
		return $this->sendReply( $input );
	}

	/** Internal publication callback; the principal comes from the verified fetch context. */
	public function executePublicationReply( array $input, array $principal ): array|\WP_Error {
		return $this->sendReply( $input, $principal );
	}

	private function sendReply( array $input, ?array $principal = null ): array|\WP_Error {
		$headers = array();

		$content_type = $input['content_type'] ?? 'text/html';
		$headers[]    = "Content-Type: {$content_type}; charset=UTF-8";

		// Threading headers.
		if ( ! empty( $input['in_reply_to'] ) ) {
			$headers[] = 'In-Reply-To: ' . $input['in_reply_to'];
		}

		$references = $input['references'] ?? '';
		if ( ! empty( $input['in_reply_to'] ) ) {
			$references = trim( $references . ' ' . $input['in_reply_to'] );
		}
		if ( ! empty( $references ) ) {
			$headers[] = 'References: ' . $references;
		}

		$cc_list = array();
		if ( ! empty( $input['cc'] ) ) {
			$cc_candidates = array_map( 'trim', explode( ',', $input['cc'] ) );
			foreach ( $cc_candidates as $cc ) {
				if ( is_email( $cc ) ) {
					$cc_list[] = $cc;
					$headers[] = 'Cc: ' . $cc;
				}
			}
		}

		$to = array_map( 'trim', explode( ',', $input['to'] ) );
		$to = array_filter( $to, static fn( string $email ): bool => false !== is_email( $email ) );

		if ( empty( $to ) ) {
			return new \WP_Error( 'invalid_email_recipient', 'No valid recipient address', array( 'status' => 400 ) );
		}

		$mailbox = $this->resolveMailbox( $input, 'reply', $principal );
		if ( is_wp_error( $mailbox ) ) {
			return $mailbox;
		}
		$address    = strtolower( trim( EmailAuth::mailbox_address( $mailbox['credentials'] ) ) );
		$recipients = array_map( 'strtolower', array_merge( $to, $cc_list ) );
		$to_mailbox = is_email( $address ) && in_array( $address, $recipients, true );
		if ( null !== $principal ) {
			if ( $to_mailbox ) {
				return new \WP_Error( 'email_reply_mailbox_sender' );
			}
			$headers[] = 'Auto-Submitted: auto-replied';
		}
		$headers[] = 'From: ' . EmailAuth::mailbox_address( $mailbox['credentials'] );
		$provider  = EmailAuth::mailbox_provider( $mailbox );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}

		$delivery = $provider->reply( $to, $input['subject'], $input['body'], array(
			'content_type'   => $content_type,
			'cc'             => $input['cc'] ?? '',
			'In-Reply-To'    => $input['in_reply_to'] ?? '',
			'References'     => $references,
			'Auto-Submitted' => null !== $principal ? 'auto-replied' : '',
			'headers'        => $headers,
			'save_sent_copy' => ! $to_mailbox,
		) );
		if ( is_wp_error( $delivery ) ) {
			return $delivery;
		}

		return array(
			'success' => true,
			'message' => 'Reply sent to ' . implode( ', ', $to ),
			'logs'    => array(),
		);
	}

	public function executeDelete( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, 'delete' );
		return is_wp_error( $provider ) ? $provider : $provider->delete( $input, false );
	}

	public function executeMove( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, array( 'organize', 'delete' ) );
		return is_wp_error( $provider ) ? $provider : $provider->move( $input, false );
	}

	public function executeFlag( array $input ): array|\WP_Error {
		$operation = 'deleted' === strtolower( (string) ( $input['flag'] ?? '' ) ) ? 'delete' : 'organize';
		$provider  = $this->resolveProvider( $input, $operation );
		return is_wp_error( $provider ) ? $provider : $provider->flag( $input, false );
	}

	public function executeUnsubscribe( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, array( 'unsubscribe', 'read' ) );
		return is_wp_error( $provider ) ? $provider : $provider->unsubscribe( $input, false );
	}

	public function executeBatchDelete( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, array( 'delete', 'search' ) );
		return is_wp_error( $provider ) ? $provider : $provider->delete( $input, true );
	}

	public function executeBatchMove( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, array( 'organize', 'delete', 'search' ) );
		return is_wp_error( $provider ) ? $provider : $provider->move( $input, true );
	}

	public function executeBatchFlag( array $input ): array|\WP_Error {
		$operation = 'deleted' === strtolower( (string) ( $input['flag'] ?? '' ) ) ? 'delete' : 'organize';
		$provider  = $this->resolveProvider( $input, array( $operation, 'search' ) );
		return is_wp_error( $provider ) ? $provider : $provider->flag( $input, true );
	}

	public function executeBatchUnsubscribe( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, array( 'unsubscribe', 'read', 'search' ) );
		return is_wp_error( $provider ) ? $provider : $provider->unsubscribe( $input, true );
	}

	public function executeTestConnection( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, 'read' );
		return is_wp_error( $provider ) ? $provider : $provider->testConnection();
	}

	private function resolveProvider( array $input, string|array $operations ): MailboxProvider|\WP_Error {
		$mailbox = $this->resolveMailbox( $input, $operations );
		return is_wp_error( $mailbox ) ? $mailbox : EmailAuth::mailbox_provider( $mailbox );
	}

	/**
	 * Get the IMAP auth provider.
	 *
	 * @return object|null The registered provider, if present.
	 */
	private function getAuthProvider(): ?object {
		$providers = apply_filters( 'datamachine_auth_providers', array() );
		return $providers['email_imap'] ?? null;
	}

	private function resolveMailbox( array $input, string|array $operation, ?array $principal = null ): array|\WP_Error {
		if ( null === $principal && ! $this->hasMailboxToolsPermission() ) {
			return new \WP_Error( 'email_mailbox_forbidden', 'Mailbox access is not authorized.', array( 'status' => 403 ) );
		}
		$auth = $this->getAuthProvider();
		if ( null !== $principal && ! $auth ) {
			// A publish transition can run without loading the pipeline handlers.
			$auth = new EmailAuth();
		}
		if ( ! $auth || ! method_exists( $auth, 'resolve_mailbox' ) ) {
			return new \WP_Error( 'email_imap_not_configured', 'IMAP credentials not configured', array( 'status' => 400 ) );
		}
		$ref     = $input['auth_ref'] ?? 'email_imap:default';
		$mailbox = null === $principal
			? $auth->resolve_mailbox( $ref, $operation )
			: ( method_exists( $auth, 'resolve_mailbox_for_principal' )
				? $auth->resolve_mailbox_for_principal( $ref, $operation, $principal )
				: new \WP_Error( 'email_imap_not_configured' ) );
		return $mailbox;
	}
}
