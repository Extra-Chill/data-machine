<?php
/**
 * Instagram Comment-Keyword DM Abilities
 *
 * When a comment on one of the account's Instagram posts contains a
 * configured keyword, the commenter receives a private reply (DM) carrying
 * that post's destination link. Keywords and the DM template are always
 * operator-configured (per media/post, or as site defaults); nothing is
 * hardcoded, and a config without keywords or a template never triggers.
 *
 * Registers:
 * - datamachine/instagram-keyword-dm-process   Process one comment.
 * - datamachine/instagram-keyword-dm-poll      Polling fallback over recent media comments.
 * - datamachine/instagram-keyword-dm-settings  Read/update default and per-post settings.
 *
 * Opt-in: a media item sends only when its media-keyed config (set at publish
 * time or via datamachine/instagram-keyword-dm-enable) or its post's override
 * enables it; the site default is off. The 7-day window is measured from the
 * comment's own timestamp, never the media's.
 *
 * Guardrails: fixed operator-set template (`{url}`, `{title}`) — no generated
 * text; one DM per commenter per post (atomic dedupe table); the account's own
 * comments are skipped; optional public reply is off by default; every send and
 * every skip is logged.
 *
 * @package    DataMachineSocials
 * @subpackage Abilities\Instagram
 */

namespace DataMachineSocials\Abilities\Instagram;

use DataMachine\Core\HttpClient;
use DataMachineSocials\Auth\AccountAccess;
use DataMachineSocials\Abilities\AbstractSocialAbility;
use DataMachineSocials\Handlers\Facebook\FacebookAuth;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\KeywordDm\DestinationResolver;
use DataMachineSocials\KeywordDm\KeywordDmSettings;
use DataMachineSocials\KeywordDm\KeywordDmStore;
use DataMachineSocials\KeywordDm\KeywordMatcher;
use DataMachineSocials\KeywordDm\MediaKeywordDmConfig;
use DataMachineSocials\PublishAuthorization;

defined( 'ABSPATH' ) || exit;

class InstagramKeywordDmAbility extends AbstractSocialAbility {

	const GRAPH_API_URL = 'https://graph.facebook.com/' . FacebookAuth::GRAPH_API_VERSION;

	const PLATFORM = 'instagram';

	/** Skip reasons (stable strings for logs and callers). */
	const SKIP_OWN_ACCOUNT    = 'own_account';
	const SKIP_NO_KEYWORD     = 'no_keyword';
	const SKIP_UNMAPPED_MEDIA = 'unmapped_media';
	const SKIP_DISABLED       = 'disabled';
	const SKIP_WINDOW_EXPIRED = 'window_expired';
	const SKIP_DUPLICATE      = 'duplicate';
	const SKIP_NOT_CONFIGURED = 'not_configured';

	public function __construct() {
		$this->registerAbility( $this->registerCallback(), true );
	}

	private function registerCallback(): callable {
		return function () {
			$result_schema = array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'data'    => array( 'type' => 'object' ),
					'error'   => array( 'type' => 'string' ),
				),
			);

			wp_register_ability(
				'datamachine/instagram-keyword-dm-process',
				array(
					'label'               => __( 'Process Instagram Comment Keyword DM', 'data-machine-socials' ),
					'description'         => __( 'If an Instagram comment contains a configured keyword, send the commenter a private reply with the post destination link (deduped, templated, logged).', 'data-machine-socials' ),
					'category'            => 'datamachine-socials',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'account'       => AccountAccess::SCHEMA,
							'comment_id'    => array( 'type' => 'string' ),
							'media_id'      => array( 'type' => 'string' ),
							'text'          => array( 'type' => 'string' ),
							'from_id'       => array(
								'type'        => 'string',
								'description' => __( 'Commenter Instagram-scoped ID', 'data-machine-socials' ),
							),
							'from_username' => array( 'type' => 'string' ),
							'timestamp'     => array(
								'type'        => array( 'string', 'integer' ),
								'description' => __( 'Comment time (ISO 8601 or Unix seconds)', 'data-machine-socials' ),
							),
							'dry_run'       => array(
								'type'    => 'boolean',
								'default' => false,
							),
						),
						'required'   => array( 'comment_id', 'media_id', 'text' ),
					),
					'output_schema'       => $result_schema,
					'execute_callback'    => array( $this, 'execute' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);

			wp_register_ability(
				'datamachine/instagram-keyword-dm-poll',
				array(
					'label'               => __( 'Poll Instagram Comments for Keyword DMs', 'data-machine-socials' ),
					'description'         => __( 'Polling fallback: scan recent Instagram media comments (last 7 days) and process each through the keyword DM ability.', 'data-machine-socials' ),
					'category'            => 'datamachine-socials',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'account'     => AccountAccess::SCHEMA,
							'media_limit' => array(
								'type'        => 'integer',
								'description' => __( 'Number of recent media items to scan (default from settings)', 'data-machine-socials' ),
							),
							'media_id'    => array(
								'type'        => 'string',
								'description' => __( 'Scan only this media item', 'data-machine-socials' ),
							),
							'dry_run'     => array(
								'type'    => 'boolean',
								'default' => false,
							),
						),
					),
					'output_schema'       => $result_schema,
					'execute_callback'    => array( $this, 'poll' ),
					'permission_callback' => array( $this, 'checkPermission' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);

			wp_register_ability(
				'datamachine/instagram-keyword-dm-settings',
				array(
					'label'               => __( 'Instagram Keyword DM Settings', 'data-machine-socials' ),
					'description'         => __( 'Get or update comment-keyword DM defaults, or per-post overrides when post_id is given.', 'data-machine-socials' ),
					'category'            => 'datamachine-socials',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'account'  => AccountAccess::SCHEMA,
							'action'   => array(
								'type'    => 'string',
								'enum'    => array( 'get', 'update' ),
								'default' => 'get',
							),
							'post_id'  => array(
								'type'        => 'integer',
								'description' => __( 'WordPress post ID for per-post overrides (omit for site defaults)', 'data-machine-socials' ),
							),
							'settings' => array(
								'type'        => 'object',
								'description' => __( 'Settings patch: enabled, destination_url (per-post only; keyword DMs are opt-in), keywords, template, public_reply, public_reply_text (site defaults are fallbacks and start empty), poll_enabled, poll_interval, poll_media_limit (defaults)', 'data-machine-socials' ),
							),
						),
					),
					'output_schema'       => $result_schema,
					'execute_callback'    => array( $this, 'settings' ),
					'permission_callback' => array( PublishAuthorization::class, 'can_publish' ),
					'meta'                => array( 'show_in_rest' => true ),
				)
			);
		};
	}

	public function checkPermission( ?array $input = null ): bool|\WP_Error {
		return AccountAccess::permission( $input, static fn() => PublishAuthorization::can_publish() );
	}

	/**
	 * Process one comment.
	 *
	 * @param array $input Comment fields.
	 * @return array|\WP_Error
	 */
	public function execute( array $input ): array|\WP_Error {
		$account = (string) ( $input['account'] ?? '' );
		$auth    = $this->resolveProvider( 'instagram', 'Instagram', false, InstagramAuth::class, $account );
		return is_wp_error( $auth ) ? $auth : $this->process( $input, $account, $auth );
	}

	/** Process a signed webhook event in the slot that owns its campaign. */
	public function processWebhookComment( array $input ): array|\WP_Error {
		$site = $this->resolveProvider( 'instagram', 'Instagram', false, InstagramAuth::class );
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		$account  = (string) ( MediaKeywordDmConfig::get( (string) $input['media_id'] )['account'] ?? '' );
		$entry_id = (string) ( $input['entry_id'] ?? '' );
		if ( '' !== $account && '' !== $entry_id && $entry_id !== $site->get_user_id() ) {
			$auth = $site->forAccount( $account );
			if ( ! is_wp_error( $auth ) && $entry_id === $auth->get_user_id() ) {
				return $this->process( $input, $account, $auth );
			}
		}
		return $this->process( $input, '', $site );
	}

	private function process( array $input, string $account, InstagramAuth $auth ): array|\WP_Error {
		$comment = array(
			'comment_id'    => sanitize_text_field( (string) ( $input['comment_id'] ?? '' ) ),
			'media_id'      => sanitize_text_field( (string) ( $input['media_id'] ?? '' ) ),
			'text'          => sanitize_textarea_field( (string) ( $input['text'] ?? '' ) ),
			'from_id'       => sanitize_text_field( (string) ( $input['from_id'] ?? '' ) ),
			'from_username' => ltrim( sanitize_text_field( (string) ( $input['from_username'] ?? '' ) ), '@' ),
			'timestamp'     => $input['timestamp'] ?? null,
		);
		$dry_run = ! empty( $input['dry_run'] );

		if ( '' === $comment['comment_id'] ) {
			return new \WP_Error( 'missing_param', 'comment_id is required', array( 'status' => 400 ) );
		}
		if ( '' === $comment['media_id'] ) {
			return new \WP_Error( 'missing_param', 'media_id is required', array( 'status' => 400 ) );
		}

		if ( self::isOwnAccount( $comment, (array) $auth->get_account_details() ) ) {
			return $this->skip( $comment, self::SKIP_OWN_ACCOUNT );
		}

		$destination = DestinationResolver::resolve( $comment['media_id'], self::PLATFORM, $account );
		if ( null === $destination ) {
			return $this->skip( $comment, self::SKIP_UNMAPPED_MEDIA );
		}

		$settings = $destination['settings'];
		$post_id  = (int) $destination['post_id'];

		// Never fall back to a hardcoded keyword/template: without both, nothing triggers.
		$missing = KeywordDmSettings::missing_in( $settings );
		if ( ! empty( $missing ) ) {
			return $this->skip(
				$comment,
				self::SKIP_NOT_CONFIGURED,
				array(
					'post_id' => $post_id,
					'source'  => $destination['source'],
					'missing' => $missing,
				)
			);
		}

		$keyword = KeywordMatcher::match( $comment['text'], $settings['keywords'] );
		if ( null === $keyword ) {
			return $this->skip( $comment, self::SKIP_NO_KEYWORD );
		}

		if ( empty( $settings['enabled'] ) ) {
			// Opt-in: nothing is sent unless this media/post was explicitly enabled.
			return $this->skip(
				$comment,
				self::SKIP_DISABLED,
				array(
					'post_id' => $post_id,
					'source'  => $destination['source'],
				)
			);
		}

		// The 7-day window is measured from the comment, never from the media.
		$comment_time = InstagramPrivateReplyAbility::parseTimestamp( $comment['timestamp'] );
		if ( null !== $comment_time && ! InstagramPrivateReplyAbility::isWithinWindow( $comment_time ) ) {
			return $this->skip( $comment, self::SKIP_WINDOW_EXPIRED, array( 'post_id' => $post_id ) );
		}

		$commenter_key = self::commenterKey( $comment );
		$message       = KeywordDmSettings::render( $settings['template'], $destination['url'], $destination['title'] );

		if ( $dry_run ) {
			if ( null !== KeywordDmStore::find( self::PLATFORM, $comment['media_id'], $commenter_key, $account ) ) {
				return $this->skip( $comment, self::SKIP_DUPLICATE, array( 'post_id' => $post_id ) );
			}

			return array(
				'success' => true,
				'data'    => $this->resultData( $comment, 'would_send', '', $post_id ) + array(
					'keyword'      => $keyword,
					'message'      => $message,
					'public_reply' => ! empty( $settings['public_reply'] ),
				),
			);
		}

		if ( ! KeywordDmStore::claim( self::PLATFORM, $comment['media_id'], $commenter_key, $comment['comment_id'], $post_id, $account ) ) {
			return $this->skip( $comment, self::SKIP_DUPLICATE, array( 'post_id' => $post_id ) );
		}

		$sent = ( new InstagramPrivateReplyAbility() )->executeWithProvider(
			array(
				'comment_id'        => $comment['comment_id'],
				'message'           => $message,
				'comment_timestamp' => $comment_time,
			),
			$auth
		);

		if ( is_wp_error( $sent ) ) {
			KeywordDmStore::release( self::PLATFORM, $comment['media_id'], $commenter_key, $account );
			$this->log(
				'error',
				'Instagram keyword DM: private reply failed',
				$this->resultData( $comment, 'failed', (string) $sent->get_error_code(), $post_id ) + array( 'error' => $sent->get_error_message() )
			);

			return $sent;
		}

		$message_id = (string) ( $sent['data']['message_id'] ?? '' );
		KeywordDmStore::markSent( self::PLATFORM, $comment['media_id'], $commenter_key, $message_id, $account );

		$public_reply = null;
		if ( ! empty( $settings['public_reply'] ) && '' !== $settings['public_reply_text'] ) {
			$token        = $auth->get_valid_access_token();
			$reply        = empty( $token ) ? new \WP_Error( 'missing_auth', 'Instagram access token is missing or expired.' ) : ( new InstagramCommentReplyAbility() )->executeWithToken(
				array(
					'comment_id' => $comment['comment_id'],
					'message'    => $settings['public_reply_text'],
				),
				$token
			);
			$public_reply = is_wp_error( $reply )
				? array(
					'success' => false,
					'error'   => $reply->get_error_message(),
				)
				: array(
					'success'  => true,
					'reply_id' => (string) ( $reply['data']['reply_id'] ?? '' ),
				);
		}

		$data = $this->resultData( $comment, 'sent', '', $post_id ) + array(
			'keyword'      => $keyword,
			'message'      => $message,
			'message_id'   => $message_id,
			'url'          => $destination['url'],
			'source'       => $destination['source'],
			'public_reply' => $public_reply,
		);
		$this->log( 'info', 'Instagram keyword DM: private reply sent', $data );

		return array(
			'success' => true,
			'data'    => $data,
		);
	}

	/**
	 * Polling fallback: scan recent media comments and process each one.
	 *
	 * @param array $input Poll options.
	 * @return array|\WP_Error
	 */
	public function poll( array $input = array() ): array|\WP_Error {
		$account     = (string) ( $input['account'] ?? '' );
		$credentials = $this->resolveCredentials( 'instagram', 'Instagram', false, InstagramAuth::class, $account );
		if ( is_wp_error( $credentials ) ) {
			return $credentials;
		}

		return $this->pollAccount( $input, $account, $credentials['provider'], $credentials['token'] );
	}

	/** Cron may bind a named account only if that slot owns enabled media. */
	public function pollConfiguredAccount( string $account ): array|\WP_Error {
		if ( '' === $account ) {
			return $this->poll();
		}
		if ( ! array_filter( MediaKeywordDmConfig::forAccount( $account ), static fn( $config ) => ! empty( $config['enabled'] ) ) ) {
			return AccountAccess::denied();
		}
		$site = $this->resolveProvider( 'instagram', 'Instagram', false, InstagramAuth::class );
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		$auth = $site->forAccount( $account );
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}
		$token = $auth->get_valid_access_token();
		if ( empty( $token ) ) {
			return new \WP_Error( 'missing_auth', 'Instagram access token is missing or expired.', array( 'status' => 401 ) );
		}
		return $this->pollAccount( array(), $account, $auth, $token );
	}

	private function pollAccount( array $input, string $account, InstagramAuth $auth, string $token ): array|\WP_Error {
		$settings = KeywordDmSettings::get_defaults();
		$dry_run  = ! empty( $input['dry_run'] );
		$cutoff   = time() - InstagramPrivateReplyAbility::REPLY_WINDOW_SECONDS;

		$media_ids = array();
		if ( ! empty( $input['media_id'] ) ) {
			$media_ids[] = sanitize_text_field( (string) $input['media_id'] );
		} else {
			// Explicitly enabled media first: they may be older than the recent-media page.
			foreach ( MediaKeywordDmConfig::forAccount( $account ) as $media_id => $config ) {
				if ( ! empty( $config['enabled'] ) ) {
					$media_ids[] = (string) $media_id;
				}
			}

			if ( '' === $account ) {
				$limit = ! empty( $input['media_limit'] ) ? min( 50, max( 1, absint( $input['media_limit'] ) ) ) : (int) $settings['poll_media_limit'];
				$media = $this->graphGet(
					'/' . rawurlencode( (string) $auth->get_user_id() ) . '/media',
					array(
						'fields' => 'id,timestamp,comments_count',
						'limit'  => $limit,
					),
					$token
				);
				if ( is_wp_error( $media ) ) {
					return $media;
				}
				foreach ( (array) ( $media['data'] ?? array() ) as $item ) {
					/*
					 * The window is per comment, not per media: an old post can have a
					 * fresh comment, so media age is never a reason to skip. Only media
					 * without comments or without an enabled keyword-DM config is skipped.
					 */
					if ( empty( $item['id'] ) || (int) ( $item['comments_count'] ?? 1 ) <= 0 ) {
						continue;
					}
					$destination = DestinationResolver::resolve( (string) $item['id'], self::PLATFORM );
					if ( null !== $destination && ! empty( $destination['settings']['enabled'] ) ) {
						$media_ids[] = (string) $item['id'];
					}
				}
			}
			$media_ids = array_values( array_unique( $media_ids ) );
		}

		$summary = array(
			'media_scanned'    => 0,
			'comments_scanned' => 0,
			'sent'             => 0,
			'skipped'          => array(),
			'errors'           => array(),
			'results'          => array(),
		);

		foreach ( $media_ids as $media_id ) {
			++$summary['media_scanned'];
			$comments = $this->graphGet(
				'/' . rawurlencode( $media_id ) . '/comments',
				array(
					'fields' => 'id,text,timestamp,username,from',
					'limit'  => 50,
				),
				$token
			);
			if ( is_wp_error( $comments ) ) {
				$summary['errors'][] = array(
					'media_id' => $media_id,
					'error'    => $comments->get_error_message(),
				);
				continue;
			}

			foreach ( (array) ( $comments['data'] ?? array() ) as $comment ) {
				// Window check on the comment's own timestamp (never the media's).
				$time = InstagramPrivateReplyAbility::parseTimestamp( $comment['timestamp'] ?? null );
				if ( null !== $time && $time < $cutoff ) {
					continue;
				}
				++$summary['comments_scanned'];

				$result = $this->process(
					array(
						'comment_id'    => (string) ( $comment['id'] ?? '' ),
						'media_id'      => $media_id,
						'text'          => (string) ( $comment['text'] ?? '' ),
						'from_id'       => (string) ( $comment['from']['id'] ?? '' ),
						'from_username' => (string) ( $comment['from']['username'] ?? ( $comment['username'] ?? '' ) ),
						'timestamp'     => $comment['timestamp'] ?? null,
						'dry_run'       => $dry_run,
					),
					$account,
					$auth
				);

				if ( is_wp_error( $result ) ) {
					$summary['errors'][] = array(
						'comment_id' => (string) ( $comment['id'] ?? '' ),
						'error'      => $result->get_error_message(),
					);
					continue;
				}

				$status = (string) ( $result['data']['status'] ?? '' );
				if ( 'sent' === $status ) {
					++$summary['sent'];
				} elseif ( 'skipped' === $status ) {
					$reason                        = (string) ( $result['data']['reason'] ?? '' );
					$summary['skipped'][ $reason ] = ( $summary['skipped'][ $reason ] ?? 0 ) + 1;
				}
				if ( 'skipped' !== $status || self::SKIP_NO_KEYWORD !== ( $result['data']['reason'] ?? '' ) ) {
					$summary['results'][] = $result['data'];
				}
			}
		}

		return array(
			'success' => true,
			'data'    => $summary,
		);
	}

	/**
	 * Get or update settings.
	 *
	 * @param array $input Settings request.
	 * @return array|\WP_Error
	 */
	public function settings( array $input = array() ): array|\WP_Error {
		if ( '' !== (string) ( $input['account'] ?? '' ) ) {
			return new \WP_Error( 'invalid_param', 'Defaults and post overrides are site settings. Use media campaign commands for named accounts.', array( 'status' => 400 ) );
		}
		$action  = (string) ( $input['action'] ?? 'get' );
		$post_id = absint( $input['post_id'] ?? 0 );
		$patch   = is_array( $input['settings'] ?? null ) ? $input['settings'] : array();

		if ( $post_id && ! get_post( $post_id ) ) {
			return new \WP_Error( 'invalid_post', 'Post not found', array( 'status' => 404 ) );
		}

		if ( 'update' === $action ) {
			if ( empty( $patch ) ) {
				return new \WP_Error( 'missing_param', 'settings is required for update', array( 'status' => 400 ) );
			}
			if ( $post_id ) {
				$overrides = array_merge( KeywordDmSettings::get_post_overrides( $post_id ), $patch );
				if ( ! empty( $overrides['enabled'] ) && filter_var( $overrides['enabled'], FILTER_VALIDATE_BOOLEAN ) ) {
					$allowed = AccountAccess::canEnableKeywordDm( '', '' );
					if ( is_wp_error( $allowed ) ) {
						return $allowed;
					}
					$missing = KeywordDmSettings::missing_requirements( $overrides['keywords'] ?? null, $overrides['template'] ?? null );
					if ( ! empty( $missing ) ) {
						return KeywordDmSettings::missing_requirements_error( $missing );
					}
				}
				KeywordDmSettings::update_post_overrides( $post_id, $patch );
			} else {
				KeywordDmSettings::update_defaults( $patch );
				do_action( 'datamachine_socials_keyword_dm_settings_updated' );
			}
		} elseif ( 'get' !== $action ) {
			return new \WP_Error( 'invalid_param', 'action must be get or update', array( 'status' => 400 ) );
		}

		$data = $post_id
			? array(
				'post_id'   => $post_id,
				'overrides' => KeywordDmSettings::get_post_overrides( $post_id ),
				'effective' => KeywordDmSettings::resolve( $post_id ),
			)
			: array( 'defaults' => KeywordDmSettings::get_defaults() );

		return array(
			'success' => true,
			'data'    => $data,
		);
	}

	/**
	 * Whether the comment was made by the connected account itself.
	 *
	 * @param array $comment Normalized comment.
	 * @param array $account Stored Instagram account details.
	 */
	public static function isOwnAccount( array $comment, array $account ): bool {
		$own_id = (string) ( $account['user_id'] ?? '' );
		if ( '' !== $own_id && '' !== $comment['from_id'] && $own_id === $comment['from_id'] ) {
			return true;
		}

		$own_username = strtolower( ltrim( (string) ( $account['username'] ?? '' ), '@' ) );

		return '' !== $own_username && strtolower( $comment['from_username'] ) === $own_username;
	}

	/**
	 * Stable dedupe key for a commenter: IGSID, else username, else comment ID.
	 *
	 * @param array $comment Normalized comment.
	 */
	public static function commenterKey( array $comment ): string {
		if ( '' !== $comment['from_id'] ) {
			return 'id:' . $comment['from_id'];
		}
		if ( '' !== $comment['from_username'] ) {
			return 'user:' . strtolower( $comment['from_username'] );
		}

		return 'comment:' . $comment['comment_id'];
	}

	/**
	 * Build a skip result and log the reason.
	 */
	private function skip( array $comment, string $reason, array $extra = array() ): array {
		$data  = array_merge( $this->resultData( $comment, 'skipped', $reason, (int) ( $extra['post_id'] ?? 0 ) ), $extra );
		$quiet = in_array( $reason, array( self::SKIP_NO_KEYWORD, self::SKIP_UNMAPPED_MEDIA ), true );
		$this->log( $quiet ? 'debug' : 'info', 'Instagram keyword DM: skipped (' . $reason . ')', $data );

		return array(
			'success' => true,
			'data'    => $data,
		);
	}

	private function resultData( array $comment, string $status, string $reason, int $post_id ): array {
		return array(
			'status'        => $status,
			'reason'        => $reason,
			'comment_id'    => $comment['comment_id'],
			'media_id'      => $comment['media_id'],
			'from_id'       => $comment['from_id'],
			'from_username' => $comment['from_username'],
			'post_id'       => $post_id,
		);
	}

	private function log( string $level, string $message, array $context ): void {
		do_action( 'datamachine_log', $level, $message, $context );
	}

	/**
	 * GET a Graph path and decode it.
	 *
	 * @return array|\WP_Error
	 */
	private function graphGet( string $path, array $params, string $token ): array|\WP_Error {
		$params['access_token'] = $token;
		$result                 = HttpClient::get(
			self::GRAPH_API_URL . $path . '?' . http_build_query( $params ),
			array( 'context' => 'Instagram Keyword DM Poll' )
		);
		$body                   = isset( $result['data'] ) && is_string( $result['data'] ) ? json_decode( $result['data'], true ) : null;

		if ( empty( $result['success'] ) || ! is_array( $body ) || isset( $body['error'] ) ) {
			return $this->apiError( ( is_array( $body ) ? ( $body['error']['message'] ?? null ) : null ) ?? ( $result['error'] ?? 'Instagram Graph request failed' ) );
		}

		return $body;
	}
}
