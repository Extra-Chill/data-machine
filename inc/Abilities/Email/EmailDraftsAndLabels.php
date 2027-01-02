<?php
/** Draft and label operations for the registered email abilities. */

namespace DataMachine\Abilities\Email;

use DataMachine\Core\Email\AttachmentPathPolicy;

defined( 'ABSPATH' ) || exit;

trait EmailDraftsAndLabels {

	private function registerDraftAndLabelAbilities(): void {
		$string = array( 'type' => 'string' );
		$name   = array(
			'type'      => 'string',
			'minLength' => 1,
			'maxLength' => 255,
		);
		$label  = array(
			'label'  => $name,
			'action' => array(
				'type' => 'string',
				'enum' => array( 'add', 'remove' ),
			),
		);
		$draft  = self::inputSchema( array( 'to', 'subject', 'body' ), array(
			'auth_ref'     => self::authRefProperty(),
			'to'           => $string,
			'subject'      => $string,
			'body'         => $string,
			'cc'           => $string,
			'bcc'          => $string,
			'in_reply_to'  => $string + array( 'description' => __( 'Original RFC Message-ID for a threaded reply', 'data-machine' ) ),
			'references'   => $string,
			'content_type' => array(
				'type'    => 'string',
				'enum'    => array( 'text/plain', 'text/html' ),
				'default' => 'text/html',
			),
			'attachments'  => array(
				'type'  => 'array',
				'items' => $string,
			),
		) );
		$uid    = array( 'anyOf' => array( $string, array( 'type' => 'integer' ) ) );
		$defs   = array(
			'email-save-draft'   => array(
				__( 'Save Email Draft', 'data-machine' ),
				__( 'Save a new message or threaded reply with attachments in Drafts. Never sends mail.', 'data-machine' ),
				'draft',
				$draft,
				'executeSaveDraft',
				array(
					'uid'    => $uid,
					'folder' => $string,
				),
			),
			'email-list-labels'  => array(
				__( 'List Email Labels', 'data-machine' ),
				__( 'List labels available in the selected mailbox folder.', 'data-machine' ),
				'read',
				self::inboxSchema( array(), array() ),
				'executeListLabels',
				array(
					'labels' => array(
						'type'  => 'array',
						'items' => $string,
					),
				),
			),
			'email-create-label' => array( __( 'Create Email Label', 'data-machine' ), __( 'Create a label without applying it to any message.', 'data-machine' ), 'organize', self::inboxSchema( array( 'label' ), array( 'label' => $name ) ), 'executeCreateLabel', array( 'label' => $string ) ),
			'email-label'        => array( __( 'Label Email', 'data-machine' ), __( 'Add or remove a label on one message by UID.', 'data-machine' ), 'organize', self::inboxSchema( array( 'uid', 'label', 'action' ), $label + array( 'uid' => $uid ) ), 'executeLabel', array( 'labeled_count' => array( 'type' => 'integer' ) ) ),
			'email-batch-label'  => array(
				__( 'Batch Label Emails', 'data-machine' ),
				__( 'Add or remove a label on a bounded set of search matches.', 'data-machine' ),
				array( 'organize', 'search' ),
				self::inboxSchema( array( 'search', 'label', 'action' ), $label + array(
					'search' => self::searchProperty(),
					'max'    => self::maximumProperty( 100 ) + array(
						'minimum' => 1,
						'maximum' => 100,
					),
				) ),
				'executeBatchLabel',
				array( 'labeled_count' => array( 'type' => 'integer' ) ),
			),
		);
		foreach ( $defs as $slug => [ $title, $description, $operation, $schema, $callback, $result ] ) {
			$this->registerAbility( 'datamachine/' . $slug, fn( $input = null ): bool => $this->authorizeMailboxRef( $input, $operation ), array(
				'label'            => $title,
				'description'      => $description,
				'category'         => 'datamachine-email',
				'input_schema'     => $schema,
				'output_schema'    => self::resultSchema( $result ),
				'execute_callback' => array( $this, $callback ),
				'meta'             => array( 'annotations' => array( 'readonly' => 'executeListLabels' === $callback ) ),
			) );
		}
	}

	public function executeSaveDraft( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, 'draft' );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}
		$addresses = array();
		foreach ( array( 'to', 'cc', 'bcc' ) as $field ) {
			$addresses[ $field ] = array();
			foreach ( explode( ',', $input[ $field ] ?? '' ) as $address ) {
				$address = trim( $address );
				if ( '' !== $address && ! is_email( $address ) ) {
					return new \WP_Error( 'invalid_email_recipient', 'Provide valid recipient addresses.', array( 'status' => 400 ) );
				}
				if ( '' !== $address ) {
					$addresses[ $field ][] = $address;
				}
			}
		}
		$original   = $input['in_reply_to'] ?? '';
		$references = $input['references'] ?? '';
		foreach ( array( $input['subject'], $original, $references ) as $value ) {
			if ( preg_match( '/[\x00\r\n]/', $value ) ) {
				return new \WP_Error( 'email_draft_invalid_header', 'Draft header fields must be single-line values.', array( 'status' => 400 ) );
			}
		}
		if ( ! $addresses['to'] ) {
			return new \WP_Error( 'invalid_email_recipient', 'Provide at least one recipient address.', array( 'status' => 400 ) );
		}
		$attachments = array();
		foreach ( $input['attachments'] ?? array() as $path ) {
			$file = AttachmentPathPolicy::resolve( $path );
			if ( is_wp_error( $file ) ) {
				return $file;
			}
			$attachments[] = $file;
		}
		return $provider->saveDraft( $addresses['to'], $input['subject'], $input['body'], $attachments, array(
			'content_type' => $input['content_type'] ?? 'text/html',
			'cc'           => implode( ', ', $addresses['cc'] ),
			'bcc'          => implode( ', ', $addresses['bcc'] ),
			'In-Reply-To'  => $original,
			'References'   => trim( $references . ' ' . $original ),
		) );
	}

	public function executeListLabels( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, 'read' );
		return is_wp_error( $provider ) ? $provider : $provider->listLabels( $input );
	}

	public function executeCreateLabel( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, 'organize' );
		return is_wp_error( $provider ) ? $provider : $provider->createLabel( $input );
	}

	public function executeLabel( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, 'organize' );
		return is_wp_error( $provider ) ? $provider : $provider->label( $input, false );
	}

	public function executeBatchLabel( array $input ): array|\WP_Error {
		$provider = $this->resolveProvider( $input, array( 'organize', 'search' ) );
		return is_wp_error( $provider ) ? $provider : $provider->label( $input, true );
	}
}
