<?php
/**
 * Fetch Email Ability
 *
 * Abilities API primitive for retrieving emails from a mailbox.
 * Pure data retrieval — no dedup, no pipeline context.
 *
 * Supports three modes:
 * - List mode (headers_only=true): fast header-only fetch for browsing
 * - Detail mode (uid): fetch a single message with full body
 * - Full mode (default): fetch messages with bodies (pipeline use)
 *
 * @package DataMachine\Abilities\Fetch
 */

namespace DataMachine\Abilities\Fetch;

use DataMachine\Abilities\Email\EmailMailboxPermission;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;

defined( 'ABSPATH' ) || exit;

class FetchEmailAbility {
	use EmailMailboxPermission;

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
			wp_register_ability(
				'datamachine/fetch-email',
				array(
					'label'               => __( 'Fetch Emails', 'data-machine' ),
					'description'         => __( 'Retrieve emails from an IMAP inbox', 'data-machine' ),
					'category'            => 'datamachine-fetch',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array(),
						'properties' => array(
							'auth_ref'             => array(
								'type'        => 'string',
								'default'     => 'email_imap:default',
								'description' => __( 'Non-secret mailbox auth ref', 'data-machine' ),
							),
							'folder'               => array(
								'type'        => 'string',
								'default'     => 'INBOX',
								'description' => __( 'Mail folder to fetch from', 'data-machine' ),
							),
							'search_criteria'      => array(
								'anyOf'       => array(
									array( 'type' => 'string' ),
									array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
								),
								'default'     => 'UNSEEN',
								'description' => __( 'IMAP search string (UNSEEN, ALL, FROM "x", SINCE "1-Mar-2026"), or a list of strings whose results are merged (OR)', 'data-machine' ),
							),
							'max_messages'         => array(
								'type'        => 'integer',
								'default'     => 10,
								'description' => __( 'Maximum number of messages to retrieve', 'data-machine' ),
							),
							'offset'               => array(
								'type'        => 'integer',
								'default'     => 0,
								'description' => __( 'Number of messages to skip (for pagination)', 'data-machine' ),
							),
							'search'               => array(
								'type'        => 'string',
								'default'     => '',
								'description' => __( 'Comma-separated keywords; a message matches if its subject or body contains any of them', 'data-machine' ),
							),
							'exclude_keywords'     => array(
								'type'        => 'string',
								'default'     => '',
								'description' => __( 'Comma-separated keywords; a message is skipped if its subject or body contains any of them', 'data-machine' ),
							),
							'uid'                  => array(
								'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'integer' ) ),
								'default'     => 0,
								'description' => __( 'Fetch a single message by UID (detail mode)', 'data-machine' ),
							),
							'headers_only'         => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => __( 'Fetch headers only (fast list mode — no body parsing)', 'data-machine' ),
							),
							'download_attachments' => array(
								'type'        => 'boolean',
								'default'     => false,
								'description' => __( 'Download email attachments to local storage', 'data-machine' ),
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'data'    => array(
								'type'       => 'object',
								'properties' => array(
									'items'         => array( 'type' => 'array' ),
									'count'         => array( 'type' => 'integer' ),
									'total_matches' => array( 'type' => 'integer' ),
									'offset'        => array( 'type' => 'integer' ),
									'has_more'      => array( 'type' => 'boolean' ),
								),
							),
							'error'   => array( 'type' => 'string' ),
							'logs'    => array( 'type' => 'array' ),
						),
					),
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array( 'readonly' => true ),
					),
				)
			);
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Permission callback.
	 *
	 * @param mixed $input Normalized ability input.
	 * @return bool True if user has permission.
	 */
	public function checkPermission( $input = null ): bool {
		$normalized = is_array( $input ) ? $input : array();
		unset( $normalized['mark_as_read'] );
		return $this->authorizeMailboxRef( $input, $this->mailboxOperations( $this->normalizeConfig( $normalized ) ) );
	}

	private function mailboxOperations( array $config ): array {
		$operations = array( 'read' );
		if ( 0 === $config['uid'] && ! empty( $config['search_criteria'] ) ) {
			$operations[] = 'search';
		}
		if ( $config['mark_as_read'] ) {
			$operations[] = 'organize';
		}
		return $operations;
	}

	/**
	 * Execute email fetch.
	 *
	 * Three modes:
	 * - uid other than 0: fetch single message (detail view)
	 * - headers_only: fast header scan (list view)
	 * - default: fetch with bodies (pipeline mode)
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error Result with items or an error.
	 */
	public function execute( array $input ): array|\WP_Error {
		// The ability only reads. `email-flag` marks a message as read; flows do it through the context below.
		unset( $input['mark_as_read'] );
		return $this->executeWithContext( $input, array() );
	}

	public function executeWithContext( array $input, array $context ): array|\WP_Error {
		if ( empty( $context ) && ! $this->hasMailboxToolsPermission() ) {
			return new \WP_Error( 'email_mailbox_forbidden', 'Mailbox access is not authorized.', array( 'status' => 403 ) );
		}

		$config     = $this->normalizeConfig( $input );
		$operations = $this->mailboxOperations( $config );
		$auth       = $this->getAuthProvider();
		if ( ! $auth ) {
			return new \WP_Error( 'email_imap_not_configured', 'Email IMAP provider is not registered.', array( 'status' => 400 ) );
		}
		$resolved = empty( $context )
			? $auth->resolve_mailbox( $config['auth_ref'], $operations )
			: $auth->resolve_mailbox_for_principal( $config['auth_ref'], $operations, $context );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$provider = EmailAuth::mailbox_provider( $resolved );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}
		$config['capture_publication_reply'] = ! empty( $context );
		return $provider->fetch( $config );
	}

	/**
	 * Normalize input configuration with defaults.
	 */
	private function normalizeConfig( array $input ): array {
		$defaults = array(
			'auth_ref'             => 'email_imap:default',
			'folder'               => 'INBOX',
			'search_criteria'      => 'UNSEEN',
			'max_messages'         => 10,
			'offset'               => 0,
			'uid'                  => 0,
			'headers_only'         => false,
			'mark_as_read'         => false,
			'download_attachments' => false,
			'search'               => '',
			'exclude_keywords'     => '',
		);

		$config = array_merge( $defaults, array_intersect_key( $input, $defaults ) );
		if ( empty( $config['search_criteria'] ) ) {
			$config['search_criteria'] = array();
		}
		// Legacy 0 selects list mode. Opaque identifiers are not cast to integers.
		if ( null === $config['uid'] || '' === $config['uid'] || '0' === $config['uid'] ) {
			$config['uid'] = 0;
		}
		return $config;
	}

	private function getAuthProvider(): ?EmailAuth {
		$providers = apply_filters( 'datamachine_auth_providers', array() );
		$auth      = $providers['email_imap'] ?? null;
		return $auth instanceof EmailAuth ? $auth : null;
	}
}
