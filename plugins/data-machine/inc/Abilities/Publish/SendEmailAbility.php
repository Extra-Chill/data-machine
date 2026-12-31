<?php
/**
 * Send Email Ability
 *
 * Abilities API primitive for sending emails via wp_mail().
 * Centralizes email composition, header building, attachment validation,
 * placeholder replacement, optional template rendering via the
 * `datamachine_email_templates` filter, and optional per-site SMTP routing
 * via `switch_to_blog()`.
 *
 * This is the bottom layer — pure business logic, no handler config,
 * no engine data, no pipeline context. Any caller (REST, CLI, AI tool,
 * pipeline handler) can invoke this directly.
 *
 * Placeholder ordering: template render runs FIRST, then placeholder
 * replacement runs on the rendered body. Templates may therefore emit
 * `{site_name}`, `{date}`, etc. and have them resolved by the standard
 * replacement pass.
 *
 * @package DataMachine\Abilities\Publish
 */

namespace DataMachine\Abilities\Publish;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\Email\EmailMailboxPermission;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use DataMachine\Engine\AI\Actions\PendingActionHandler;
use DataMachine\Engine\AI\Actions\PendingActionHelper;

defined( 'ABSPATH' ) || exit;

class SendEmailAbility {

	use EmailMailboxPermission;

	public const PENDING_KIND = 'send_email';

	private static bool $registered           = false;
	private static bool $registration_pending = false;
	private static ?self $instance            = null;

	public function __construct() {
		if ( null === self::$instance ) {
			self::$instance = $this;
			add_filter( 'wp_agent_pending_action_handlers', array( self::class, 'pendingActionHandlers' ) );
		}

		self::ensure_registered();
	}

	/**
	 * Ensure the send-email ability is registered across all registry timing states.
	 *
	 * @return void
	 */
	public static function ensure_registered(): void {
		if ( self::$registered || self::$registration_pending ) {
			return;
		}

		if ( null === self::$instance ) {
			new self();
			return;
		}

		$register_via_helper = static function (): void {
			if ( null === self::$instance ) {
				return;
			}

			$definitions = self::get_ability_definitions( self::$instance );
			foreach ( $definitions as $name => $args ) {
				wp_register_ability( $name, $args );
			}
		};

		if ( doing_action( 'wp_abilities_api_init' ) ) {
			$register_via_helper();
			self::$registered = true;
			return;
		}

		if ( ! did_action( 'wp_abilities_api_init' ) ) {
			self::$registration_pending = true;
			add_action(
				'wp_abilities_api_init',
				static function () use ( $register_via_helper ): void {
					if ( self::$registered ) {
						return;
					}
					$register_via_helper();
					self::$registered           = true;
					self::$registration_pending = false;
				}
			);
			return;
		}

		// The public Abilities API does not expose a late-registration surface.
		// Once the init action has fired, avoid mutating registry internals.
	}

	/**
	 * Ability definitions used by every registration path in ensure_registered().
	 *
	 * @param self $instance Instance used for execute and permission callbacks.
	 * @return array<string, array<string, mixed>>
	 */
	private static function get_ability_definitions( self $instance ): array {
		return AbilityRegistration::with_lazy_runtime( array(
			'datamachine/send-email' => array(
				'label'               => __( 'Send Email', 'data-machine' ),
				'description'         => __( 'Send an email with optional attachments via wp_mail(). Body may be supplied directly or rendered from a template registered via the datamachine_email_templates filter. Optionally routes the wp_mail() call through a specific site via switch_to_blog() on multisite.', 'data-machine' ),
				'category'            => 'datamachine-publishing',
				'input_schema'        => array(
					'type'       => 'object',
					// `body` is no longer hard-required: callers may supply `template` instead.
					// Validation is enforced in execute() so existing callers passing `body`
					// continue to work unchanged.
					'required'   => array( 'to', 'subject' ),
					'properties' => array(
						'on_behalf_of' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Optional WordPress user ID. Stage the email for approval; only this user can resolve it.', 'data-machine' ),
						),
						'auth_ref'     => array(
							'type'        => 'string',
							'description' => __( 'Optional non-secret mailbox auth ref authorizing the sender identity', 'data-machine' ),
						),
						'to'           => array(
							'type'        => 'string',
							'description' => __( 'Comma-separated recipient email addresses', 'data-machine' ),
						),
						'cc'           => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Comma-separated CC addresses', 'data-machine' ),
						),
						'bcc'          => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Comma-separated BCC addresses', 'data-machine' ),
						),
						'subject'      => array(
							'type'        => 'string',
							'description' => __( 'Email subject line. Supports {month}, {year}, {site_name}, {date}, {admin_email} placeholders. Placeholders are resolved after template render.', 'data-machine' ),
						),
						'body'         => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Email body content (HTML or plain text). Plain text is formatted for HTML delivery. Ignored when an explicit template id other than `none` is supplied. Supports {month}, {year}, {site_name}, {date}, {admin_email} placeholders.', 'data-machine' ),
						),
						'template'     => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Optional template id resolved via datamachine_email_templates. Omit to allow a site default for HTML mail without a mailbox ref, or pass `none` to send the supplied body without a template.', 'data-machine' ),
						),
						'context'      => array(
							'type'        => 'object',
							'default'     => array(),
							'description' => __( 'Context passed to the template callable. For the site default, missing body_html, subject, and subject_html keys are filled automatically.', 'data-machine' ),
						),
						'mail_site_id' => array(
							'type'        => 'integer',
							'default'     => 0,
							'description' => __( 'Optional multisite blog id. When > 0 and multisite is active, the wp_mail() call is wrapped in switch_to_blog()/restore_current_blog() so site-scoped SMTP config applies. Validation, header building, and template rendering run in the original site context.', 'data-machine' ),
						),
						'content_type' => array(
							'type'        => 'string',
							'default'     => 'text/html',
							'description' => __( 'Content type: text/html or text/plain', 'data-machine' ),
						),
						'from_name'    => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Sender name override for managers or system sends without a mailbox ref. Defaults to the site sender name.', 'data-machine' ),
						),
						'from_email'   => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Sender address override for managers or system sends without a mailbox ref. Defaults to the site sender address.', 'data-machine' ),
						),
						'reply_to'     => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Reply-to email address', 'data-machine' ),
						),
						'attachments'  => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'default'     => array(),
							'description' => __( 'Array of server file paths to attach. Files must be inside the uploads or Data Machine files directories.', 'data-machine' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'staged'     => array( 'type' => 'boolean' ),
						'action_id'  => array( 'type' => 'string' ),
						'success'    => array( 'type' => 'boolean' ),
						'message'    => array( 'type' => 'string' ),
						'recipients' => array( 'type' => 'array' ),
						'subject'    => array( 'type' => 'string' ),
						'error'      => array( 'type' => 'string' ),
						'logs'       => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( $instance, 'execute' ),
				'permission_callback' => array( $instance, 'checkPermission' ),
				'meta'                => array(
					'show_in_rest'    => true,
					'stages_approval' => true,
				),
			),
		) );
	}

	/**
	 * Permission callback for ability.
	 *
	 * When the normalized input carries a signed `_mailbox_grant` — the
	 * shape `SendEmailQueuedAbility`'s worker forwards on dispatch — mailbox
	 * authorization is intentionally left to execute()'s
	 * `verifiedMailboxContext()` + `resolve_mailbox_for_principal()` check
	 * against the grant's own issuer identity. That grant was already
	 * authorized once at queue time and is independently re-verified via its
	 * HMAC signature at dispatch time; Action Scheduler's run-queue context
	 * carries no ambient acting user/agent, so re-deriving ownership here
	 * from `PermissionHelper`'s (empty) ambient context would incorrectly
	 * deny a previously-authorized send. Only the capability floor applies
	 * in that case — which the Action Scheduler bypass in
	 * `PermissionHelper::can()` already satisfies.
	 *
	 * Every other call — direct REST/CLI/chat-tool invocation with an
	 * explicit `auth_ref` and no grant — is gated on ownership of that ref,
	 * closing the hole where any `use_tools` holder could send as whatever
	 * mailbox happened to be configured.
	 *
	 * @param mixed $input Normalized ability input.
	 * @return bool True if user has permission.
	 */
	public function checkPermission( $input = null ): bool {
		$normalized = is_array( $input ) ? $input : array();
		if ( isset( $normalized['_mailbox_grant'] ) ) {
			return $this->hasMailboxToolsPermission();
		}

		return $this->authorizeMailboxRef( $input, 'send' );
	}

	/**
	 * Execute email send ability.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error Result with success data or an error.
	 */
	public function execute( array $input ): array|\WP_Error {
		$logs           = array();
		$queued_context = $this->verifiedMailboxContext( $input );
		if ( is_wp_error( $queued_context ) ) {
			return $queued_context;
		}
		if ( isset( $input['on_behalf_of'] ) ) {
			$user_id = filter_var( $input['on_behalf_of'], FILTER_VALIDATE_INT );
			if ( false === $user_id || $user_id <= 0 || ! get_userdata( $user_id ) ) {
				return new \WP_Error( 'email_invalid_principal', 'on_behalf_of must identify an existing WordPress user.', array( 'status' => 400 ) );
			}
			$input['on_behalf_of'] = $user_id;
			$envelope              = PendingActionHelper::stage( array(
				'kind'         => self::PENDING_KIND,
				'summary'      => sprintf( 'Send email "%s" to %s.', $input['subject'] ?? '', $input['to'] ?? '' ),
				'user_id'      => $user_id,
				'apply_input'  => $input,
				'preview_data' => array_intersect_key( $input, array_flip( array( 'to', 'cc', 'bcc', 'subject', 'body', 'template', 'on_behalf_of' ) ) ),
			) );
			if ( empty( $envelope['staged'] ) ) {
				return new \WP_Error( 'email_stage_failed', $envelope['error'] ?? 'Failed to stage email.', array( 'status' => 500 ) );
			}
			return $envelope;
		}
		$config = $this->normalizeConfig( $input );

		// 1. Parse and validate recipients.
		$to = array_map( 'trim', explode( ',', $config['to'] ) );
		$to = array_filter(
			$to,
			static fn( string $email ): bool => false !== is_email( $email )
		);

		if ( empty( $to ) ) {
			$logs[] = array(
				'level'   => 'error',
				'message' => 'Email: No valid recipient addresses provided',
				'data'    => array( 'raw_to' => $config['to'] ),
			);
			return new \WP_Error( 'invalid_email_recipient', 'No valid recipient email addresses', array( 'status' => 400 ) );
		}

		if ( ! empty( $config['auth_ref'] ) ) {
			if ( ! $this->hasMailboxToolsPermission() ) {
				return new \WP_Error( 'email_mailbox_forbidden', 'Mailbox access is not authorized.', array( 'status' => 403 ) );
			}
			$providers = apply_filters( 'datamachine_auth_providers', array() );
			$auth      = $providers['email_imap'] ?? null;
			if ( ! is_object( $auth ) || ! method_exists( $auth, 'resolve_mailbox' ) || ! method_exists( $auth, 'resolve_mailbox_for_principal' ) ) {
				return new \WP_Error( 'email_imap_not_configured', 'Email IMAP provider is not registered.', array( 'status' => 400 ) );
			}
			$resolved = null === $queued_context
				? $auth->resolve_mailbox( $config['auth_ref'], 'send' )
				: $auth->resolve_mailbox_for_principal( $config['auth_ref'], 'send', $queued_context );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$config['from_email'] = EmailAuth::mailbox_address( $resolved['credentials'] );
			$config['reply_to']   = $config['from_email'];
			$config['from_name']  = (string) ( $resolved['credentials']['display_name'] ?? '' );
		} else {
			if ( null === $queued_context ) {
				$can_override_sender   = $this->canOverrideLegacySender();
				$legacy_sender_allowed = $can_override_sender || $this->canUseLegacySender();
			} else {
				// Use the signed issuer, never the worker's ambient permissions.
				$user_id             = absint( $queued_context['user_id'] ?? 0 );
				$can_override_sender = 'system' === $queued_context['issuer_type'] || $this->userCanManageLegacySender( $user_id );
				// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Data Machine defines this opt-in capability; no role receives it by default.
				$legacy_sender_allowed = $queued_context['legacy_sender'] && ( $can_override_sender || ( $user_id > 0 && user_can( $user_id, 'datamachine_send_site_email' ) ) );
			}
			if ( ! $legacy_sender_allowed ) {
				return new \WP_Error( 'email_auth_ref_required', 'An authorized mailbox ref is required to send email.', array( 'status' => 403 ) );
			}
			if ( ! $can_override_sender ) {
				$config['from_name']  = '';
				$config['from_email'] = '';
			}
		}

		// 2. Build headers.
		$headers = array();

		// Content type.
		$content_type = $config['content_type'];
		if ( ! in_array( $content_type, array( 'text/html', 'text/plain' ), true ) ) {
			$content_type = 'text/html';
		}
		$headers[] = "Content-Type: {$content_type}; charset=UTF-8";

		// From.
		$site_sender = empty( $config['from_name'] ) || empty( $config['from_email'] ) ? self::siteSender() : array(
			'name'  => '',
			'email' => '',
		);
		$from_name   = ! empty( $config['from_name'] ) ? $config['from_name'] : $site_sender['name'];
		$from_email  = ! empty( $config['from_email'] ) ? $config['from_email'] : $site_sender['email'];
		if ( $from_email ) {
			$headers[] = $from_name ? sprintf( 'From: %s <%s>', $from_name, $from_email ) : 'From: ' . $from_email;
		}

		// Reply-To.
		if ( ! empty( $config['reply_to'] ) && is_email( $config['reply_to'] ) ) {
			$headers[] = 'Reply-To: ' . $config['reply_to'];
		}

		// CC.
		if ( ! empty( $config['cc'] ) ) {
			$cc_addresses = array_map( 'trim', explode( ',', $config['cc'] ) );
			foreach ( $cc_addresses as $cc ) {
				if ( is_email( $cc ) ) {
					$headers[] = 'Cc: ' . $cc;
				}
			}
		}

		// BCC.
		if ( ! empty( $config['bcc'] ) ) {
			$bcc_addresses = array_map( 'trim', explode( ',', $config['bcc'] ) );
			foreach ( $bcc_addresses as $bcc ) {
				if ( is_email( $bcc ) ) {
					$headers[] = 'Bcc: ' . $bcc;
				}
			}
		}

		// 3. Format the supplied body and resolve any template before replacing placeholders.
		$template_id      = is_string( $config['template'] ) ? trim( $config['template'] ) : '';
		$body_source      = $config['body'];
		$has_body         = '' !== trim( (string) $body_source );
		$is_default       = false;
		$has_auth_ref     = ! empty( $config['auth_ref'] );
		$is_html_document = 1 === preg_match( '/<(?:!doctype|html)(?=[\s\/>]|$)/i', (string) $body_source );
		// Queued sends use the verified issuer, not the worker's ambient context.
		$is_system = null === $queued_context ? PermissionHelper::is_system_context() : 'system' === $queued_context['issuer_type'];
		if ( in_array( $template_id, array( '', 'none' ), true ) && $has_body && 'text/html' === $content_type && ! $is_html_document && wp_strip_all_tags( $body_source ) === trim( $body_source ) ) {
			$body_source = wpautop( $body_source );
		}

		if ( 'none' === $template_id ) {
			$template_id = '';
		} elseif ( '' === $template_id && ! $has_auth_ref && 'text/html' === $content_type && $has_body && ! $is_system && ! $is_html_document ) {
			$input_context = array(
				'has_auth_ref' => $has_auth_ref,
				'content_type' => $content_type,
				'is_system'    => $is_system,
			);
			/**
			 * Selects a registered template for user or agent HTML email with a body and no explicit template or mailbox ref.
			 *
			 * System sends (including system-issued queued sends) choose their own template.
			 * Bodies containing a document root (`<!doctype` or `<html`, case-insensitive)
			 * also bypass this filter and are not passed through wpautop().
			 *
			 * The default renderer receives the caller's context plus missing keys:
			 * `body_html` (formatted body), `subject` (raw subject), and `subject_html`
			 * (subject escaped with esc_html()). Placeholders are replaced after rendering.
			 * An unknown default id logs a warning and sends the formatted body without a wrapper.
			 * A non-string return is treated as no default.
			 *
			 * @param string $template_id   ID from datamachine_email_templates, or an empty string for no default.
			 * @param array  $input_context Eligibility context with `has_auth_ref` (bool), `content_type` (string),
			 *                              and `is_system` (bool, false for eligible sends).
			 *
			 * @var mixed $template_id Filter callbacks can return values outside the documented contract.
			 */
			$template_id = apply_filters( 'datamachine_email_default_template', '', $input_context );
			$template_id = is_string( $template_id ) ? trim( $template_id ) : '';
			$is_default  = '' !== $template_id;
		}

		$renderer = null;
		if ( '' !== $template_id ) {
			// Apply the filter lazily inside execute() so consumers can hook at any
			// priority before the first call. Shape: [ id => callable( array $context ): string ].
			$templates = apply_filters( 'datamachine_email_templates', array() );
			$renderer  = is_array( $templates ) ? ( $templates[ $template_id ] ?? null ) : null;

			if ( ! is_callable( $renderer ) ) {
				if ( ! $is_default ) {
					return new \WP_Error( 'email_template_not_found', sprintf( 'Unknown email template: %s', $template_id ), array( 'status' => 400 ) );
				}

				$message = 'Email: Unknown default template; sending without a wrapper';
				$data    = array( 'template' => $template_id );
				$logs[]  = array(
					'level'   => 'warning',
					'message' => $message,
					'data'    => $data,
				);
				do_action( 'datamachine_log', 'warning', $message, $data );
				$template_id = '';
			}
		}

		if ( is_callable( $renderer ) ) {
			$context = is_array( $config['context'] ) ? $config['context'] : array();
			if ( $is_default ) {
				$context += array(
					'body_html'    => $body_source,
					'subject'      => $config['subject'],
					'subject_html' => esc_html( $config['subject'] ),
				);
			}

			try {
				$rendered = call_user_func( $renderer, $context );
			} catch ( \Throwable $e ) {
				$logs[] = array(
					'level'   => 'error',
					'message' => 'Email: Template render threw - ' . $e->getMessage(),
					'data'    => array( 'template' => $template_id ),
				);
				return new \WP_Error( 'email_template_render_failed', 'Template render failed: ' . $e->getMessage(), array( 'status' => 400 ) );
			}

			if ( ! is_string( $rendered ) ) {
				$logs[] = array(
					'level'   => 'error',
					'message' => 'Email: Template did not return a string',
					'data'    => array(
						'template'      => $template_id,
						'returned_type' => gettype( $rendered ),
					),
				);
				return new \WP_Error( 'invalid_email_template_result', sprintf( 'Template "%s" did not return a string', $template_id ), array( 'status' => 400 ) );
			}

			$body_source = $rendered;

			$logs[] = array(
				'level'   => 'debug',
				'message' => 'Email: Template rendered',
				'data'    => array(
					'template'    => $template_id,
					'body_length' => strlen( $body_source ),
				),
			);
		} elseif ( ! $has_body ) {
			// No template and no body — nothing to send.
			$logs[] = array(
				'level'   => 'error',
				'message' => 'Email: Neither `body` nor `template` provided',
			);
			return new \WP_Error( 'email_body_required', 'Either `body` or `template` is required', array( 'status' => 400 ) );
		}

		// 4. Process subject + body placeholders. Runs AFTER template render so
		//    templates can emit placeholders too.
		$subject = $this->replacePlaceholders( $config['subject'] );
		$body    = $this->replacePlaceholders( $body_source );

		// 5. Validate attachments: real files inside the allowed directories only.
		$attachments = array();
		foreach ( (array) $config['attachments'] as $path ) {
			$resolved_path = \DataMachine\Core\Email\AttachmentPathPolicy::resolve( $path );
			if ( is_wp_error( $resolved_path ) ) {
				$logs[] = array(
					'level'   => 'warning',
					'message' => 'Email: Attachment skipped: ' . ( is_string( $path ) ? basename( $path ) : '(invalid)' ) . '. ' . $resolved_path->get_error_message(),
				);
				continue;
			}

			$attachments[] = $resolved_path;
			$logs[]        = array(
				'level'   => 'info',
				'message' => 'Email: Attachment validated: ' . basename( $resolved_path ),
				'data'    => array(
					'size' => filesize( $resolved_path ),
				),
			);
		}

		// 6. Resolve optional per-site SMTP routing.
		$mail_site_id  = (int) $config['mail_site_id'];
		$should_switch = false;

		if ( $mail_site_id > 0 ) {
			if ( ! is_multisite() ) {
				$logs[] = array(
					'level'   => 'error',
					'message' => 'Email: mail_site_id provided but multisite is not active',
					'data'    => array( 'mail_site_id' => $mail_site_id ),
				);
				return new \WP_Error( 'email_mail_site_requires_multisite', 'mail_site_id requires a multisite install', array( 'status' => 400 ) );
			}

			$blog_details = get_blog_details( $mail_site_id );
			if ( ! $blog_details ) {
				$logs[] = array(
					'level'   => 'error',
					'message' => 'Email: mail_site_id refers to an unknown blog',
					'data'    => array( 'mail_site_id' => $mail_site_id ),
				);
				return new \WP_Error( 'email_mail_site_not_found', sprintf( 'Unknown mail_site_id: %d', $mail_site_id ), array( 'status' => 400 ) );
			}

			$should_switch = true;
		}

		$logs[] = array(
			'level'   => 'debug',
			'message' => 'Email: Sending',
			'data'    => array(
				'to'               => $to,
				'subject'          => $subject,
				'content_type'     => $content_type,
				'attachment_count' => count( $attachments ),
				'body_length'      => strlen( $body ),
				'template'         => $template_id,
				'mail_site_id'     => $should_switch ? $mail_site_id : 0,
			),
		);

		$provider = isset( $resolved ) ? EmailAuth::mailbox_provider( $resolved ) : null;
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}

		// 7. Route only delivery through the selected site.
		if ( $should_switch ) {
			switch_to_blog( $mail_site_id );
		}
		try {
			if ( null !== $provider ) {
				$delivery = $provider->send( $to, $subject, $body, $attachments, array(
					'content_type' => $content_type,
					'cc'           => $config['cc'],
					'bcc'          => $config['bcc'],
					'headers'      => $headers,
				) );
				$sent     = ! is_wp_error( $delivery );
			} else {
				$sent = wp_mail( $to, $subject, $body, $headers, $attachments );
			}
		} finally {
			if ( $should_switch ) {
				restore_current_blog();
			}
		}
		$error_msg = '';

		if ( ! $sent ) {
			global $phpmailer;
			$error_msg = 'wp_mail() returned false';
			if ( isset( $delivery ) && is_wp_error( $delivery ) ) {
				$error_msg = $delivery->get_error_message();
			}
			if ( ! isset( $delivery ) && isset( $phpmailer ) && $phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer ) {
				$error_msg = ! empty( $phpmailer->ErrorInfo ) ? $phpmailer->ErrorInfo : $error_msg;
			}
		}

		if ( $sent ) {
			$logs[] = array(
				'level'   => 'info',
				'message' => 'Email: Sent successfully to ' . implode( ', ', $to ),
			);

			return array(
				'success'    => true,
				'message'    => 'Email sent to ' . implode( ', ', $to ),
				'recipients' => $to,
				'subject'    => $subject,
				'logs'       => $logs,
			);
		}

		$logs[] = array(
			'level'   => 'error',
			'message' => 'Email: Send failed - ' . $error_msg,
		);

		return new \WP_Error( 'email_send_failed', $error_msg, array( 'status' => 400 ) );
	}

	/** Register the email approval handler. Only the person the email is sent for may decide. */
	public static function pendingActionHandlers( array $handlers ): array {
		$handlers[ self::PENDING_KIND ] = new PendingActionHandler(
			array( self::class, 'applyApproved' ),
			static function ( WP_Agent_Pending_Action $action ): bool {
				$input = $action->get_apply_input();
				return get_current_user_id() > 0 && is_array( $input ) && ( $input['on_behalf_of'] ?? null ) === get_current_user_id();
			}
		);
		return $handlers;
	}

	/** Send an approved email without staging it again. Only the pending-action handler calls this. */
	public static function applyApproved( array $input ): array|\WP_Error {
		// Approval does not carry queue-worker credentials into a different principal.
		unset( $input['on_behalf_of'], $input['_mailbox_grant'] );
		return ( new self() )->execute( $input );
	}

	/**
	 * Normalize input configuration with defaults.
	 *
	 * @param array $input Raw input.
	 * @return array Normalized config.
	 */
	private function normalizeConfig( array $input ): array {
		$defaults = array(
			'auth_ref'     => '',
			'to'           => '',
			'cc'           => '',
			'bcc'          => '',
			'subject'      => '',
			'body'         => '',
			'template'     => '',
			'context'      => array(),
			'mail_site_id' => 0,
			'content_type' => 'text/html',
			'from_name'    => '',
			'from_email'   => '',
			'reply_to'     => '',
			'attachments'  => array(),
		);

		return array_merge( $defaults, $input );
	}

	private function verifiedMailboxContext( array $config ): array|null|\WP_Error {
		$grant = $config['_mailbox_grant'] ?? null;
		if ( null === $grant ) {
			return null;
		}
		if ( ! is_array( $grant ) || empty( $grant['signature'] ) ) {
			return new \WP_Error( 'email_queue_grant_invalid', 'Queued mailbox authorization is invalid.', array( 'status' => 403 ) );
		}
		$user_id   = absint( $grant['user_id'] ?? 0 );
		$agent_id  = absint( $grant['agent_id'] ?? 0 );
		$issued_at = absint( $grant['issued_at'] ?? 0 );
		$nonce     = (string) ( $grant['nonce'] ?? '' );
		$payload   = $this->mailboxGrantPayload( $config, $user_id, $agent_id, $issued_at, $nonce );
		$expected  = hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
		if ( ! hash_equals( $expected, (string) $grant['signature'] ) ) {
			return new \WP_Error( 'email_queue_grant_invalid', 'Queued mailbox authorization is invalid.', array( 'status' => 403 ) );
		}
		return array(
			'user_id'       => $user_id,
			'agent_id'      => $agent_id,
			'token_id'      => absint( $grant['token_id'] ?? 0 ),
			'issuer_type'   => (string) ( $grant['issuer_type'] ?? '' ),
			'legacy_sender' => ! empty( $grant['legacy_sender'] ),
		);
	}

	private function mailboxGrantPayload( array $config, int $user_id, int $agent_id, int $issued_at, string $nonce ): string {
		$payload = $config;
		unset( $payload['_attempt'], $payload['_mailbox_grant'] );
		$payload = $this->canonicalizeGrantValue( $payload );
		return implode( '|', array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Canonical internal data is hashed for an HMAC and never unserialized.
			hash( 'sha256', serialize( $payload ) ),
			(string) $user_id,
			(string) $agent_id,
			(string) absint( $config['_mailbox_grant']['token_id'] ?? 0 ),
			(string) ( $config['_mailbox_grant']['issuer_type'] ?? '' ),
			(string) $issued_at,
			$nonce,
			! empty( $config['_mailbox_grant']['legacy_sender'] ) ? '1' : '0',
		) );
	}

	private function canonicalizeGrantValue( array $value ): array {
		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = $this->canonicalizeGrantValue( $item );
			}
		}
		return $value;
	}

	private function canUseLegacySender(): bool {
		return PermissionHelper::acting_user_id() > 0 && PermissionHelper::can( 'send_site_email' );
	}

	private function canOverrideLegacySender(): bool {
		// Trusted server code sending as the system (PermissionHelper::run_as_system())
		// carries the same trust as WP-CLI for the site default sender.
		if ( PermissionHelper::is_system_context() ) {
			return true;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return PermissionHelper::can_manage();
		}
		return PermissionHelper::acting_user_id() > 0 && PermissionHelper::can_manage();
	}

	private function userCanManageLegacySender( int $user_id ): bool {
		if ( $user_id <= 0 || ! function_exists( 'user_can' ) ) {
			return false;
		}
		foreach ( array( 'manage_options', 'datamachine_manage_flows', 'datamachine_manage_settings', 'datamachine_manage_agents' ) as $capability ) {
			if ( user_can( $user_id, $capability ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve the site From identity using the same default address as wp_mail().
	 *
	 * @return array{name: string, email: string}
	 */
	public static function siteSender(): array {
		$host = (string) wp_parse_url( network_home_url(), PHP_URL_HOST );
		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		return apply_filters(
			'datamachine_email_site_sender',
			array(
				'name'  => get_bloginfo( 'name' ),
				'email' => apply_filters( 'wp_mail_from', 'wordpress@' . $host ),
			)
		);
	}

	/**
	 * Replace placeholders in a string.
	 *
	 * Supports: {month}, {year}, {site_name}, {date}, {admin_email}
	 *
	 * @param string $text Text with placeholders.
	 * @return string Text with placeholders replaced.
	 */
	private function replacePlaceholders( string $text ): string {
		$replacements = array(
			'{month}'       => gmdate( 'F' ),
			'{year}'        => gmdate( 'Y' ),
			'{site_name}'   => get_bloginfo( 'name' ),
			'{date}'        => wp_date( get_option( 'date_format' ) ),
			'{admin_email}' => get_option( 'admin_email' ),
		);

		return str_replace( array_keys( $replacements ), array_map( 'strval', array_values( $replacements ) ), $text );
	}
}
