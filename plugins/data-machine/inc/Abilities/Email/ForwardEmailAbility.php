<?php
/** Forward original message content and every attachment from an authorized inbox. */

namespace DataMachine\Abilities\Email;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;

defined( 'ABSPATH' ) || exit;

final class ForwardEmailAbility {

	use EmailMailboxPermission;

	public function __construct() {
		AbilityRegistration::on_abilities_api_init( function (): void {
			wp_register_ability( 'datamachine/email-forward', array(
				'label'               => __( 'Forward Email', 'data-machine' ),
				'description'         => __( 'Forward one original email and all its attachments using the source mailbox identity. Preserve an original.eml copy and avoid duplicate delivery.', 'data-machine' ),
				'category'            => 'datamachine-email',
				'input_schema'        => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'auth_ref', 'uid', 'to' ),
					'properties'           => array(
						'auth_ref' => array( 'type' => 'string' ),
						'uid'      => array(
							'anyOf' => array(
								array(
									'type'      => 'string',
									'minLength' => 1,
								),
								array(
									'type'    => 'integer',
									'minimum' => 1,
								),
							),
						),
						'folder'   => array(
							'type'    => 'string',
							'default' => 'INBOX',
						),
						'to'       => array( 'type' => 'string' ),
						'body'     => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( $this, 'execute' ),
				'permission_callback' => array( $this, 'checkPermission' ),
				'meta'                => array( 'show_in_rest' => true ),
			) );
		} );
	}

	public function checkPermission( $input = null ): bool {
		return $this->authorizeMailboxRef( $input, array( 'read', 'send' ), new EmailAuth() );
	}

	public function execute( array $input ): array|\WP_Error {
		if ( ! $this->checkPermission() ) {
			return new \WP_Error( 'email_forward_forbidden', 'Email forwarding is not authorized.', array( 'status' => 403 ) );
		}
		$uid = $input['uid'] ?? 0;
		$to  = array_map( 'trim', explode( ',', $input['to'] ?? '' ) );
		if ( count( $to ) > 10 || count( array_filter( $to, static fn( string $email ): bool => false !== is_email( $email ) ) ) !== count( $to ) || ! ( is_int( $uid ) ? $uid > 0 : is_string( $uid ) && '' !== $uid ) ) {
			return new \WP_Error( 'email_forward_invalid', 'Provide a message UID and valid recipients.' );
		}
		$mailbox = ( new EmailAuth() )->resolve_mailbox( $input['auth_ref'] ?? '', array( 'read', 'send' ) );
		if ( is_wp_error( $mailbox ) ) {
			return $mailbox;
		}
		$provider = EmailAuth::mailbox_provider( $mailbox );
		return is_wp_error( $provider ) ? $provider : $provider->forward( $input, $to );
	}
}
