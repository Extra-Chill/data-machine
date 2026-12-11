<?php
/**
 * Configure and inspect Instagram webhook subscriptions using stored credentials.
 *
 * @package DataMachineSocials\Abilities\Instagram
 */

namespace DataMachineSocials\Abilities\Instagram;

use DataMachine\Abilities\Flow\WebhookTriggerAbility;
use DataMachine\Api\WebhookAuthResolver;
use DataMachine\Api\WebhookVerifier;
use DataMachine\Core\Database\Flows\Flows;
use DataMachineSocials\Abilities\AbstractSocialAbility;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\Webhooks\InstagramWebhookSubscriptions;
use DataMachineSocials\Webhooks\MetaWebhookAuthPreset;
use WP_Error;

defined( 'ABSPATH' ) || exit;

class InstagramWebhookAbility extends AbstractSocialAbility {

	public function __construct( private ?Flows $flows = null ) {
		$this->registerAbility(
			function () {
				foreach ( array( 'subscribe', 'status' ) as $action ) {
					$subscribe = 'subscribe' === $action;
					wp_register_ability(
						'datamachine/instagram-webhook-' . $action,
						array(
							'label'               => $subscribe ? __( 'Subscribe Instagram Webhook', 'data-machine-socials' ) : __( 'Instagram Webhook Status', 'data-machine-socials' ),
							'description'         => $subscribe ? __( 'Subscribe the Instagram app and connected Page using an enabled Meta flow trigger.', 'data-machine-socials' ) : __( 'Read live Graph subscriptions for the Instagram app and connected Page.', 'data-machine-socials' ),
							'category'            => 'datamachine-socials',
							'input_schema'        => $subscribe ? array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'properties'           => array(
									'flow_id'          => array(
										'type'    => 'integer',
										'minimum' => 1,
									),
									'fields'           => array(
										'type'     => 'array',
										'minItems' => 1,
										'items'    => array(
											'type'    => 'string',
											'pattern' => '^[a-z][a-z0-9_]*$',
										),
									),
									'replace_callback' => array( 'type' => 'boolean' ),
								),
								'required'             => array( 'flow_id' ),
							) : array(),
							'output_schema'       => array( 'type' => 'object' ),
							'execute_callback'    => array( $this, $action ),
							'permission_callback' => static fn(): bool => ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' ),
						)
					);
				}
			},
			true
		);
	}

	public function subscribe( array $input ): array|WP_Error {
		$flow_id = (int) ( $input['flow_id'] ?? 0 );
		$fields  = InstagramWebhookSubscriptions::fields( $input['fields'] ?? array( 'comments' ) );
		if ( $flow_id < 1 || ! $fields ) {
			return new WP_Error( 'instagram_webhook_invalid_input', __( 'Provide a positive flow ID and at least one Instagram webhook field.', 'data-machine-socials' ) );
		}

		$context = $this->context();
		if ( is_wp_error( $context ) ) {
			return $context;
		}

		$flow     = ( $this->flows ?? new Flows() )->get_flow( $flow_id );
		$config   = $flow['scheduling_config'] ?? array();
		$auth     = WebhookAuthResolver::resolve( $config );
		$template = MetaWebhookAuthPreset::template();
		$url      = WebhookTriggerAbility::get_webhook_url( $flow_id );
		// Check that the trigger can accept both the handshake and signed POSTs.
		$body    = '{}';
		$headers = array( 'x-hub-signature-256' => 'sha256=' . hash_hmac( 'sha256', $body, $context['app_secret'] ) );
		if ( empty( $config['webhook_enabled'] ) || 'hmac' !== $auth['mode'] || ! $auth['verifier'] || ! $auth['challenge']
			|| array_diff_assoc( $template['challenge'], $auth['challenge'] )
			|| ! WebhookVerifier::verify( $body, $headers, array(), array(), $url, $auth['verifier'] )->ok ) {
			return new WP_Error( 'instagram_webhook_trigger_required', __( 'Enable the flow webhook with --preset=meta, the Instagram app secret, and --challenge-token before subscribing.', 'data-machine-socials' ) );
		}

		$apps = $context['graph']->app();
		if ( is_wp_error( $apps ) ) {
			return $apps;
		}
		foreach ( $apps as $app ) {
			if ( 'instagram' !== ( $app['object'] ?? '' ) ) {
				continue;
			}
			if ( ( $app['callback_url'] ?? '' ) !== $url && empty( $input['replace_callback'] ) ) {
				return new WP_Error( 'instagram_webhook_callback_conflict', __( 'This app already has a different Instagram callback. Inspect webhook status; set replace_callback (--replace-callback in WP-CLI) only to move all existing Instagram fields to this flow.', 'data-machine-socials' ) );
			}
			$fields = array_values( array_unique( array_merge( $fields, InstagramWebhookSubscriptions::fields( $app['fields'] ?? array() ) ) ) );
		}

		$pages = $context['graph']->page( $context['page'] );
		if ( is_wp_error( $pages ) ) {
			return $pages;
		}
		$page_fields = InstagramAuth::PAGE_SUBSCRIBED_FIELDS;
		foreach ( $pages as $page_app ) {
			if ( (string) ( $page_app['id'] ?? '' ) === $context['app_id'] ) {
				$page_fields = array_values( array_unique( array_merge( $page_fields, InstagramWebhookSubscriptions::fields( $page_app['subscribed_fields'] ?? array() ) ) ) );
			}
		}

		$result = $context['graph']->page( $context['page'], $page_fields );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result = $context['graph']->app(
			array(
				'object'       => 'instagram',
				'callback_url' => $url,
				'fields'       => implode( ',', $fields ),
				'verify_token' => $auth['challenge']['verify_token'],
			)
		);
		if ( is_wp_error( $result ) ) {
			return new WP_Error( $result->get_error_code(), __( 'Page subscription succeeded, but the app subscription failed. Check the public callback and Meta verification settings. ', 'data-machine-socials' ) . $result->get_error_message() );
		}

		return array(
			'flow_id'     => $flow_id,
			'callback'    => $url,
			'fields'      => $fields,
			'page_id'     => $context['page']['id'],
			'page_fields' => $page_fields,
		);
	}

	public function status(): array|WP_Error {
		$context = $this->context();
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$apps = $context['graph']->app();
		if ( is_wp_error( $apps ) ) {
			return $apps;
		}
		$pages = $context['graph']->page( $context['page'] );
		if ( is_wp_error( $pages ) ) {
			return $pages;
		}

		// Whitelist output keys rather than forwarding the raw Graph responses.
		return array(
			'app_id'            => $context['app_id'],
			'page_id'           => $context['page']['id'],
			'app_subscriptions' => array_map(
				static fn( $row ) => array(
					'object'       => $row['object'] ?? '',
					'callback_url' => $row['callback_url'] ?? '',
					'active'       => $row['active'] ?? null,
					'fields'       => InstagramWebhookSubscriptions::fields( $row['fields'] ?? array() ),
				),
				$apps
			),
			'page_apps'         => array_map(
				static fn( $row ) => array(
					'id'     => (string) ( $row['id'] ?? '' ),
					'name'   => $row['name'] ?? '',
					'fields' => InstagramWebhookSubscriptions::fields( $row['subscribed_fields'] ?? array() ),
				),
				$pages
			),
		);
	}

	private function context(): array|WP_Error {
		$provider = $this->resolveProvider( 'instagram', 'Instagram', false, InstagramAuth::class );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}
		$config = $provider->get_config();
		if ( empty( $config['app_id'] ) || empty( $config['app_secret'] ) ) {
			return new WP_Error( 'instagram_webhook_app_required', __( 'Configure the Instagram app ID and app secret first.', 'data-machine-socials' ) );
		}
		$page = $provider->get_page_context();
		if ( is_wp_error( $page ) ) {
			return $page;
		}

		return array(
			'app_id'     => (string) $config['app_id'],
			'app_secret' => $config['app_secret'],
			'page'       => $page,
			'graph'      => new InstagramWebhookSubscriptions( (string) $config['app_id'], $config['app_secret'] ),
		);
	}
}
