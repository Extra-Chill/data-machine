<?php
/**
 * InstagramKeywordDmAbility tests.
 *
 * @package DataMachineSocials\Tests\Unit\Abilities\Instagram
 */

namespace DataMachineSocials\Tests\Unit\Abilities\Instagram;

use DataMachineSocials\Abilities\Instagram\InstagramKeywordDmAbility;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\KeywordDm\KeywordDmSettings;
use DataMachineSocials\KeywordDm\KeywordDmStore;
use DataMachineSocials\KeywordDm\MediaKeywordDmConfig;
use DataMachineSocials\Tasks\InstagramKeywordDmTask;
use DataMachineSocials\Tracking\SocialShareTracker;
use WP_UnitTestCase;

class InstagramKeywordDmAbilityTest extends WP_UnitTestCase {

	private InstagramKeywordDmAbility $ability;
	private InstagramAuth $auth;
	private int $post_id;

	/** @var array<int, array{url: string, body: mixed}> */
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();
		delete_site_option( 'datamachine_auth_data' );
		delete_option( KeywordDmSettings::OPTION );
		delete_option( MediaKeywordDmConfig::OPTION );
		delete_option( 'datamachine_socials_keyword_dm_db_version' );
		KeywordDmStore::install();

		$this->auth = new InstagramAuth();
		\DataMachine\Abilities\AuthAbilities::clearCache();
		add_filter( 'datamachine_auth_providers', function ( $providers ) {
			$providers['instagram'] = $this->auth;
			return $providers;
		} );
		$this->auth->save_account( array(
			'access_token'      => 'ig_user_tok',
			'user_id'           => 'own_ig_id',
			'username'          => 'example_account',
			'page_id'           => 'page_1',
			'page_access_token' => 'page_tok',
			'token_expires_at'  => time() + ( 30 * DAY_IN_SECONDS ),
		) );

		$this->post_id = self::factory()->post->create( array(
			'post_title'  => 'Great Show',
			'post_status' => 'publish',
		) );
		SocialShareTracker::record( $this->post_id, 'instagram', 'media_1', 'https://www.instagram.com/p/abc/' );
		// No built-in keyword/template exists: configure site defaults explicitly.
		KeywordDmSettings::update_defaults(
			array(
				'keywords' => array( 'LINK' ),
				'template' => 'Here you go: {url}',
			)
		);
		// Keyword DMs are opt-in per post/media.
		KeywordDmSettings::update_post_overrides( $this->post_id, array( 'enabled' => true ) );

		$this->requests = array();
		add_filter( 'pre_http_request', function ( $preempt, $args, $url ) {
			$body             = $args['body'] ?? null;
			$this->requests[] = array(
				'url'  => $url,
				'body' => is_string( $body ) ? json_decode( $body, true ) : $body,
			);
			if ( str_contains( $url, '/replies' ) ) {
				return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'id' => 'reply_1' ) ) );
			}

			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( array( 'recipient_id' => 'igsid', 'message_id' => 'mid_' . count( $this->requests ) ) ),
			);
		}, 10, 3 );

		$this->ability = new InstagramKeywordDmAbility();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'datamachine_auth_providers' );
		remove_all_filters( 'datamachine_socials_keyword_dm_destination' );
		\DataMachine\Abilities\AuthAbilities::clearCache();
		delete_site_option( 'datamachine_auth_data' );
		parent::tear_down();
	}

	private function comment( array $overrides = array() ): array {
		return array_merge(
			array(
				'comment_id'    => 'comment_1',
				'media_id'      => 'media_1',
				'text'          => 'Send me the LINK!',
				'from_id'       => 'fan_1',
				'from_username' => 'fan',
				'timestamp'     => time() - HOUR_IN_SECONDS,
			),
			$overrides
		);
	}

	private function urlsMatching( string $needle ): array {
		return array_values( array_filter( $this->requests, static fn( $r ) => str_contains( $r['url'], $needle ) ) );
	}

	public function test_sends_private_reply_with_rendered_template(): void {
		KeywordDmSettings::update_defaults( array( 'template' => 'Read "{title}": {url}' ) );

		$result = $this->ability->execute( $this->comment() );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'sent', $result['data']['status'] );
		$this->assertSame( $this->post_id, $result['data']['post_id'] );
		$sends = $this->urlsMatching( '/page_1/messages' );
		$this->assertCount( 1, $sends );
		$this->assertSame( array( 'comment_id' => 'comment_1' ), $sends[0]['body']['recipient'] );
		$this->assertSame( 'Read "Great Show": ' . get_permalink( $this->post_id ), $sends[0]['body']['message']['text'] );
		$this->assertSame( KeywordDmStore::STATUS_SENT, KeywordDmStore::find( 'instagram', 'media_1', 'id:fan_1' )['status'] );
	}

	public function test_second_comment_from_same_user_on_same_post_does_not_send(): void {
		$this->ability->execute( $this->comment() );
		$second = $this->ability->execute( $this->comment( array( 'comment_id' => 'comment_2', 'text' => 'link' ) ) );

		$this->assertSame( 'skipped', $second['data']['status'] );
		$this->assertSame( InstagramKeywordDmAbility::SKIP_DUPLICATE, $second['data']['reason'] );
		$this->assertCount( 1, $this->urlsMatching( '/messages' ) );
	}

	public function test_same_user_on_different_post_is_sent(): void {
		$other = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		SocialShareTracker::record( $other, 'instagram', 'media_2', 'https://www.instagram.com/p/def/' );
		KeywordDmSettings::update_post_overrides( $other, array( 'enabled' => true ) );

		$this->ability->execute( $this->comment() );
		$result = $this->ability->execute( $this->comment( array( 'comment_id' => 'comment_9', 'media_id' => 'media_2' ) ) );

		$this->assertSame( 'sent', $result['data']['status'] );
		$this->assertCount( 2, $this->urlsMatching( '/messages' ) );
	}

	public function test_failed_send_releases_claim_for_retry(): void {
		remove_all_filters( 'pre_http_request' );
		add_filter( 'pre_http_request', static fn() => array(
			'response' => array( 'code' => 500 ),
			'body'     => wp_json_encode( array( 'error' => array( 'message' => 'Temporary failure' ) ) ),
		) );

		$result = $this->ability->execute( $this->comment() );

		$this->assertWPError( $result );
		$this->assertNull( KeywordDmStore::find( 'instagram', 'media_1', 'id:fan_1' ) );
	}

	public function test_skips_own_account_comments(): void {
		$by_id       = $this->ability->execute( $this->comment( array( 'from_id' => 'own_ig_id' ) ) );
		$by_username = $this->ability->execute( $this->comment( array( 'from_id' => '', 'from_username' => '@Example_Account' ) ) );

		$this->assertSame( InstagramKeywordDmAbility::SKIP_OWN_ACCOUNT, $by_id['data']['reason'] );
		$this->assertSame( InstagramKeywordDmAbility::SKIP_OWN_ACCOUNT, $by_username['data']['reason'] );
		$this->assertCount( 0, $this->requests );
	}

	public function test_skips_non_matching_comment(): void {
		$result = $this->ability->execute( $this->comment( array( 'text' => 'Saw this on linkedin' ) ) );

		$this->assertSame( InstagramKeywordDmAbility::SKIP_NO_KEYWORD, $result['data']['reason'] );
		$this->assertCount( 0, $this->requests );
	}

	public function test_skips_comment_outside_seven_day_window(): void {
		$result = $this->ability->execute( $this->comment( array( 'timestamp' => time() - ( 8 * DAY_IN_SECONDS ) ) ) );

		$this->assertSame( InstagramKeywordDmAbility::SKIP_WINDOW_EXPIRED, $result['data']['reason'] );
		$this->assertCount( 0, $this->requests );
	}

	public function test_skips_unmapped_media(): void {
		$result = $this->ability->execute( $this->comment( array( 'media_id' => 'unknown_media' ) ) );

		$this->assertSame( InstagramKeywordDmAbility::SKIP_UNMAPPED_MEDIA, $result['data']['reason'] );
		$this->assertCount( 0, $this->requests );
	}

	public function test_public_reply_is_off_by_default(): void {
		$result = $this->ability->execute( $this->comment() );

		$this->assertNull( $result['data']['public_reply'] );
		$this->assertCount( 0, $this->urlsMatching( '/replies' ) );
	}

	public function test_public_reply_when_enabled_per_post(): void {
		KeywordDmSettings::update_post_overrides( $this->post_id, array( 'public_reply' => true, 'public_reply_text' => 'Sent!' ) );

		$result  = $this->ability->execute( $this->comment() );
		$replies = $this->urlsMatching( '/comment_1/replies' );

		$this->assertTrue( $result['data']['public_reply']['success'] );
		$this->assertCount( 1, $replies );
		$this->assertSame( 'Sent!', $replies[0]['body']['message'] );
	}

	public function test_per_post_keyword_and_destination_override(): void {
		KeywordDmSettings::update_post_overrides(
			$this->post_id,
			array(
				'keywords'        => array( 'TICKETS' ),
				'template'        => 'Tickets: {url}',
				'destination_url' => 'https://example.com/event/1',
			)
		);

		$this->assertSame( InstagramKeywordDmAbility::SKIP_NO_KEYWORD, $this->ability->execute( $this->comment() )['data']['reason'] );

		$result = $this->ability->execute( $this->comment( array( 'text' => 'tickets?' ) ) );
		$this->assertSame( 'sent', $result['data']['status'] );
		$this->assertSame( 'Tickets: https://example.com/event/1', $this->urlsMatching( '/messages' )[0]['body']['message']['text'] );
	}

	public function test_shared_post_without_opt_in_sends_nothing(): void {
		$other = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		SocialShareTracker::record( $other, 'instagram', 'media_3', 'https://www.instagram.com/p/ghi/' );

		$result = $this->ability->execute( $this->comment( array( 'media_id' => 'media_3' ) ) );

		$this->assertSame( InstagramKeywordDmAbility::SKIP_DISABLED, $result['data']['reason'] );
		$this->assertCount( 0, $this->requests );
	}

	public function test_webhook_window_uses_comment_timestamp_not_delivery_or_media_time(): void {
		$payload = array(
			'object' => 'instagram',
			'entry'  => array(
				array(
					'id'      => 'own_ig_id',
					'time'    => time(),
					'changes' => array(
						array(
							'field' => 'comments',
							'value' => array(
								'id'        => 'comment_old',
								'text'      => 'LINK',
								'timestamp' => gmdate( 'c', time() - ( 8 * DAY_IN_SECONDS ) ),
								'from'      => array( 'id' => 'fan_old', 'username' => 'oldfan' ),
								'media'     => array( 'id' => 'media_1' ),
							),
						),
					),
				),
			),
		);

		$summary = InstagramKeywordDmTask::processPayload( $payload );

		$this->assertSame( 0, $summary['sent'] );
		$this->assertSame( InstagramKeywordDmAbility::SKIP_WINDOW_EXPIRED, $summary['results'][0]['reason'] );
		$this->assertCount( 0, $this->urlsMatching( '/messages' ) );
	}

	public function test_empty_effective_config_sends_nothing(): void {
		delete_option( KeywordDmSettings::OPTION );

		$result = $this->ability->execute( $this->comment() );

		$this->assertSame( 'skipped', $result['data']['status'] );
		$this->assertSame( InstagramKeywordDmAbility::SKIP_NOT_CONFIGURED, $result['data']['reason'] );
		$this->assertSame( array( 'keywords', 'template' ), $result['data']['missing'] );
		$this->assertCount( 0, $this->requests );
		$this->assertNull( KeywordDmStore::find( 'instagram', 'media_1', 'id:fan_1' ) );
	}

	public function test_missing_template_sends_nothing_even_when_keyword_matches(): void {
		delete_option( KeywordDmSettings::OPTION );
		KeywordDmSettings::update_post_overrides( $this->post_id, array( 'keywords' => array( 'LINK' ) ) );

		$result = $this->ability->execute( $this->comment() );

		$this->assertSame( InstagramKeywordDmAbility::SKIP_NOT_CONFIGURED, $result['data']['reason'] );
		$this->assertSame( array( 'template' ), $result['data']['missing'] );
		$this->assertCount( 0, $this->requests );
	}

	public function test_per_post_emoji_keyword_sends(): void {
		delete_option( KeywordDmSettings::OPTION );
		KeywordDmSettings::update_post_overrides(
			$this->post_id,
			array(
				'keywords' => array( '🥶' ),
				'template' => 'Stay warm 🥶: {url}',
			)
		);

		$this->assertSame( InstagramKeywordDmAbility::SKIP_NO_KEYWORD, $this->ability->execute( $this->comment( array( 'text' => '😎' ) ) )['data']['reason'] );

		$result = $this->ability->execute( $this->comment( array( 'text' => 'so cold 🥶🥶' ) ) );
		$this->assertSame( 'sent', $result['data']['status'] );
		$this->assertSame( '🥶', $result['data']['keyword'] );
		$this->assertSame( 'Stay warm 🥶: ' . get_permalink( $this->post_id ), $this->urlsMatching( '/messages' )[0]['body']['message']['text'] );
	}

	public function test_settings_rejects_per_post_enable_without_keywords_or_template(): void {
		delete_option( KeywordDmSettings::OPTION );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$result = $this->ability->settings(
			array(
				'action'   => 'update',
				'post_id'  => $post_id,
				'settings' => array( 'enabled' => true ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'keyword_dm_not_configured', $result->get_error_code() );
		$this->assertSame( array(), KeywordDmSettings::get_post_overrides( $post_id ) );

		$ok = $this->ability->settings(
			array(
				'action'   => 'update',
				'post_id'  => $post_id,
				'settings' => array(
					'enabled'  => true,
					'keywords' => 'GUIDE',
					'template' => 'Guide: {url}',
				),
			)
		);
		$this->assertTrue( $ok['success'] );
		$this->assertTrue( $ok['data']['effective']['enabled'] );
	}

	public function test_settings_sets_site_defaults(): void {
		delete_option( KeywordDmSettings::OPTION );

		$result = $this->ability->settings(
			array(
				'action'   => 'update',
				'settings' => array(
					'keywords' => '🥶,LINK',
					'template' => 'Brr 🥶 {url}',
				),
			)
		);

		$this->assertSame( array( '🥶', 'LINK' ), $result['data']['defaults']['keywords'] );
		$this->assertSame( 'Brr 🥶 {url}', get_option( KeywordDmSettings::OPTION )['template'] );
	}

	public function test_disabled_post_is_skipped(): void {
		KeywordDmSettings::update_post_overrides( $this->post_id, array( 'enabled' => false ) );

		$this->assertSame( InstagramKeywordDmAbility::SKIP_DISABLED, $this->ability->execute( $this->comment() )['data']['reason'] );
	}

	public function test_dry_run_does_not_send_or_claim(): void {
		$result = $this->ability->execute( $this->comment( array( 'dry_run' => true ) ) );

		$this->assertSame( 'would_send', $result['data']['status'] );
		$this->assertCount( 0, $this->requests );
		$this->assertNull( KeywordDmStore::find( 'instagram', 'media_1', 'id:fan_1' ) );
	}

	public function test_meta_webhook_payload_is_processed_by_task(): void {
		$payload = array(
			'object' => 'instagram',
			'entry'  => array(
				array(
					'id'      => 'own_ig_id',
					'time'    => time(),
					'changes' => array(
						array(
							'field' => 'comments',
							'value' => array(
								'id'    => 'comment_w1',
								'text'  => 'LINK',
								'from'  => array( 'id' => 'fan_w', 'username' => 'webfan' ),
								'media' => array( 'id' => 'media_1', 'media_product_type' => 'FEED' ),
							),
						),
						array(
							'field' => 'mentions',
							'value' => array( 'comment_id' => 'x' ),
						),
					),
				),
			),
		);

		$summary = InstagramKeywordDmTask::processPayload(
			InstagramKeywordDmTask::payloadFromParams( array( 'engine_data' => array( 'webhook_trigger' => array( 'payload' => $payload ) ) ) )
		);

		$this->assertSame( 1, $summary['comments'] );
		$this->assertSame( 1, $summary['sent'] );
		$this->assertCount( 1, $this->urlsMatching( '/page_1/messages' ) );
	}

	public function test_legacy_campaign_polls_with_the_existing_page_credentials(): void {
		$media_id = '18156940360540724';
		SocialShareTracker::record( $this->post_id, 'instagram', $media_id, 'https://www.instagram.com/p/example/' );
		$this->assertArrayNotHasKey( 'auth_method', $this->auth->get_account() );
		remove_all_filters( 'pre_http_request' );
		$urls = array();
		add_filter( 'pre_http_request', function ( $preempt, $args, $url ) use ( $media_id, &$urls ) {
			$urls[] = $url;
			if ( 1 === count( $urls ) ) {
				$this->assertStringStartsWith( 'https://graph.facebook.com/v23.0/' . $media_id . '/comments?', $url );
				parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$this->assertSame( 'page_tok', $query['access_token'] );
				$body = array( 'data' => array( array( 'id' => 'legacy-comment', 'text' => 'LINK', 'timestamp' => gmdate( 'c' ), 'from' => array( 'id' => 'fan_a' ) ) ) );
			} else {
				$this->assertSame( 'https://graph.facebook.com/v23.0/page_1/messages', $url );
				$payload = json_decode( $args['body'], true );
				$this->assertSame( 'page_tok', $payload['access_token'] );
				$this->assertSame( array( 'comment_id' => 'legacy-comment' ), $payload['recipient'] );
				$body = array( 'message_id' => 'mid' );
			}
			return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $body ) );
		}, 10, 3 );

		$result = $this->ability->poll( array( 'media_id' => $media_id ) );
		$this->assertNotWPError( $result );
		$this->assertSame( 1, $result['data']['sent'] );
		$this->assertCount( 2, $urls );
	}

	public function test_poll_processes_recent_comments_with_same_ability(): void {
		remove_all_filters( 'pre_http_request' );
		$sends = 0;
		add_filter( 'pre_http_request', function ( $preempt, $args, $url ) use ( &$sends ) {
			if ( str_contains( $url, '/own_ig_id/media' ) ) {
				return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'data' => array( array( 'id' => 'media_1', 'comments_count' => 3 ) ) ) ) );
			}
			if ( str_contains( $url, '/media_1/comments' ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( array(
						'data' => array(
							array( 'id' => 'c1', 'text' => 'LINK', 'timestamp' => gmdate( 'c', time() - 60 ), 'from' => array( 'id' => 'fan_a', 'username' => 'a' ) ),
							array( 'id' => 'c2', 'text' => 'link pls', 'timestamp' => gmdate( 'c', time() - 120 ), 'from' => array( 'id' => 'fan_a', 'username' => 'a' ) ),
							array( 'id' => 'c3', 'text' => 'nice', 'timestamp' => gmdate( 'c', time() - 180 ), 'from' => array( 'id' => 'fan_b', 'username' => 'b' ) ),
							array( 'id' => 'c4', 'text' => 'LINK', 'timestamp' => gmdate( 'c', time() - ( 9 * DAY_IN_SECONDS ) ), 'from' => array( 'id' => 'fan_c', 'username' => 'c' ) ),
						),
					) ),
				);
			}
			if ( str_contains( $url, '/messages' ) ) {
				++$sends;
				return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'message_id' => 'mid' ) ) );
			}
			$this->fail( 'Unexpected request: ' . $url );
		}, 10, 3 );

		$result = $this->ability->poll( array() );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 1, $result['data']['sent'] );
		$this->assertSame( 3, $result['data']['comments_scanned'] );
		$this->assertSame( 1, $result['data']['skipped'][ InstagramKeywordDmAbility::SKIP_DUPLICATE ] );
		$this->assertSame( 1, $sends );
	}
}
