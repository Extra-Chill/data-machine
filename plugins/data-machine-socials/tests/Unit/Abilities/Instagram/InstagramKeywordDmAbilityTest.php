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
	private bool $fail_send = false;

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
			if ( $this->fail_send && str_contains( $url, '/messages' ) ) {
				return new \WP_Error( 'http_request_failed', 'Mock send failed' );
			}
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

	private function configure_rules( array $event = array() ): void {
		$this->assertIsArray( MediaKeywordDmConfig::save( 'media_1', array(
			'enabled' => true,
			'rules'   => array(
				$event + array(
					'id'                => 'event',
					'keywords'          => 'CBTM',
					'destination_url'   => 'https://example.com/event%20link',
					'public_reply'      => true,
					'public_reply_text' => 'Event sent!',
				),
				array(
					'id'                => 'tip',
					'keywords'          => '❤️',
					'destination_url'   => 'https://example.com/tip',
					'public_reply'      => true,
					'public_reply_text' => 'Tip sent!',
				),
			),
		) ) );
	}

	private function storyPayload( string $text = 'LINK', string $suffix = '1', string $media = 'story_1' ): array {
		return array(
			'object' => 'instagram',
			'entry'  => array( array( 'messaging' => array( array(
				'sender'  => array( 'id' => 'story_fan' ),
				'message' => array(
					'mid'      => str_repeat( 'long-message-id-', 10 ) . $suffix,
					'text'     => $text,
					'reply_to' => array( 'story' => array( 'id' => $media, 'url' => 'https://example.com/cdn' ) ),
				),
			) ) ) ),
		);
	}

	private function configureStory( array $patch = array() ): void {
		$this->assertIsArray( MediaKeywordDmConfig::save( 'story_1', $patch + array(
			'enabled'  => true,
			'is_story' => true,
		) + ( isset( $patch['rules'] ) ? array() : array(
			'destination_url'   => 'https://example.com/a%20b?x=%2F&y=2',
			'public_reply'      => true,
			'public_reply_text' => 'Not for stories',
		) ) ) );
	}

	public function test_story_match_preserves_link_and_dedupes_new_and_redelivered_replies(): void {
		$this->configureStory();
		$payload = $this->storyPayload();
		$result  = InstagramKeywordDmTask::processPayload( $payload );
		$this->assertSame( 1, $result['sent'] );
		$this->assertSame( 'duplicate', InstagramKeywordDmTask::processPayload( $payload )['results'][0]['reason'] );
		$this->assertSame( 'duplicate', InstagramKeywordDmTask::processPayload( $this->storyPayload( 'LINK', '2' ) )['results'][0]['reason'] );
		$sends = $this->urlsMatching( '/messages' );
		$this->assertCount( 1, $sends );
		$this->assertSame( array( 'id' => 'story_fan' ), $sends[0]['body']['recipient'] );
		$this->assertSame( 'RESPONSE', $sends[0]['body']['messaging_type'] );
		$this->assertSame( 'Here you go: https://example.com/a%20b?x=%2F&y=2', $sends[0]['body']['message']['text'] );
		$this->assertCount( 0, $this->urlsMatching( '/replies' ) );
		$this->assertStringNotContainsString( 'story_fan', wp_json_encode( $result ) );
		$row = KeywordDmStore::find( 'instagram', 'story_1', 'id:story_fan' );
		$this->assertSame( 64, strlen( $row['comment_id'] ) );
		$this->assertTrue( KeywordDmStore::hasComment( 'instagram', $row['comment_id'] ) );
	}

	public function test_story_ignores_nonmatches_unconfigured_stories_and_non_story_messages(): void {
		$this->configureStory();
		$this->assertSame( 'no_keyword', InstagramKeywordDmTask::processPayload( $this->storyPayload( 'no thanks' ) )['results'][0]['reason'] );
		$this->assertSame( 'unmapped_media', InstagramKeywordDmTask::processPayload( $this->storyPayload( 'LINK', '1', 'media_1' ) )['results'][0]['reason'] );
		$payload = $this->storyPayload( 'LINK private text' );
		$event   = $payload['entry'][0]['messaging'][0];
		$echo    = $event;
		$echo['message']['is_echo'] = true;
		$no_text = $event;
		unset( $no_text['message']['text'] );
		$inline = $event;
		$inline['message']['reply_to'] = array( 'mid' => 'other' );
		$dm = $event;
		unset( $dm['message']['reply_to'] );
		$payload['entry'][0]['messaging'] = array( $echo, $no_text, $inline, $dm );
		$logs = array();
		$log  = static function ( $level, $message, $data ) use ( &$logs ) {
			$logs[] = array( $message, $data );
		};
		add_action( 'datamachine_log', $log, 10, 3 );
		$result = InstagramKeywordDmTask::processPayload( $payload );
		remove_action( 'datamachine_log', $log, 10 );
		$this->assertSame( 0, $result['story_replies'] );
		$this->assertSame( array(), $result['results'] );
		$this->assertSame( array(), $logs );
		$this->assertCount( 0, $this->urlsMatching( '/messages' ) );
	}

	private function storyRules(): array {
		return array(
			array( 'id' => 'event', 'keywords' => 'LINK', 'destination_url' => 'https://example.com/event' ),
			array( 'id' => 'tip', 'keywords' => 'TIP', 'destination_url' => 'https://example.com/tip' ),
		);
	}

	public function test_story_rules_send_only_new_links(): void {
		$this->configureStory( array( 'rules' => $this->storyRules() ) );
		$this->assertSame( array( 'event' ), InstagramKeywordDmTask::processPayload( $this->storyPayload() )['results'][0]['sent_rules'] );
		$this->assertSame( array( 'tip' ), InstagramKeywordDmTask::processPayload( $this->storyPayload( 'LINK TIP', '2' ) )['results'][0]['sent_rules'] );
		$this->assertSame( 'Here you go: https://example.com/tip', $this->urlsMatching( '/messages' )[1]['body']['message']['text'] );
	}

	public function test_story_combines_matching_rules_and_retries_a_failed_send(): void {
		$this->configureStory( array( 'rules' => $this->storyRules() ) );
		$payload = $this->storyPayload( 'LINK TIP' );
		$this->fail_send = true;
		$failed = InstagramKeywordDmTask::processPayload( $payload );
		$this->assertCount( 1, $failed['errors'] );
		$this->assertNull( KeywordDmStore::find( 'instagram', 'story_1', 'id:story_fan', 'event' ) );
		$this->assertNull( KeywordDmStore::find( 'instagram', 'story_1', 'id:story_fan', 'tip' ) );
		$this->fail_send = false;
		$this->assertSame( array( 'event', 'tip' ), InstagramKeywordDmTask::processPayload( $payload )['results'][0]['sent_rules'] );
		$this->assertSame( 0, InstagramKeywordDmTask::processPayload( $payload )['sent'] );
		$sends = $this->urlsMatching( '/messages' );
		$this->assertCount( 2, $sends );
		$this->assertSame( "Here you go: https://example.com/event\n\nHere you go: https://example.com/tip", $sends[1]['body']['message']['text'] );
	}

	public function test_story_byte_budget_does_not_truncate_or_consume_overflow_rule(): void {
		$rules = $this->storyRules();
		$rules[0]['template'] = str_repeat( '💜', 242 ) . ' {url}';
		$this->configureStory( array( 'rules' => $rules ) );
		$this->assertSame( array( 'event' ), InstagramKeywordDmTask::processPayload( $this->storyPayload( 'LINK TIP' ) )['results'][0]['sent_rules'] );
		$this->assertSame( str_replace( '{url}', $rules[0]['destination_url'], $rules[0]['template'] ), $this->urlsMatching( '/messages' )[0]['body']['message']['text'] );
		$this->assertSame( array( 'tip' ), InstagramKeywordDmTask::processPayload( $this->storyPayload( 'TIP', '2' ) )['results'][0]['sent_rules'] );
	}

	public function test_mixed_delivery_uses_comment_and_story_transports(): void {
		$this->configureStory();
		$payload = $this->storyPayload();
		$payload['entry'][0]['time'] = time();
		$payload['entry'][0]['changes'] = array( array(
			'field' => 'comments',
			'value' => array( 'id' => 'mixed_comment', 'text' => 'LINK', 'from' => array( 'id' => 'fan' ), 'media' => array( 'id' => 'media_1' ) ),
		) );
		$result = InstagramKeywordDmTask::processPayload( $payload );
		$this->assertSame( 1, $result['comments'] );
		$this->assertSame( 1, $result['story_replies'] );
		$this->assertSame( 2, $result['sent'] );
		$this->assertSame( array( 'comment_id' => 'mixed_comment' ), $this->urlsMatching( '/messages' )[0]['body']['recipient'] );
		$this->assertSame( array( 'id' => 'story_fan' ), $this->urlsMatching( '/messages' )[1]['body']['recipient'] );
	}

	public function test_poll_skips_story_configs_in_default_and_explicit_scans(): void {
		$this->configureStory();
		$this->assertSame( 0, $this->ability->poll( array( 'media_id' => 'story_1' ) )['data']['media_scanned'] );
		$this->assertSame( 0, $this->ability->poll()['data']['media_scanned'] );
		$this->assertCount( 0, $this->urlsMatching( '/story_1/comments' ) );
	}

	public function test_commenter_can_get_each_rule_once_in_separate_comments(): void {
		$this->configure_rules();
		$event = $this->ability->execute( $this->comment( array( 'text' => 'CBTM' ) ) );
		$tip   = $this->ability->execute( $this->comment( array(
			'comment_id' => 'comment_2',
			'text'       => 'CBTM ❤️',
		) ) );
		$again = $this->ability->execute( $this->comment( array(
			'comment_id' => 'comment_3',
			'text'       => '❤️',
		) ) );

		$this->assertSame( array( 'event' ), $event['data']['sent_rules'] );
		$this->assertSame( array( 'event', 'tip' ), $tip['data']['matched_rules'] );
		$this->assertSame( array( 'tip' ), $tip['data']['sent_rules'] );
		$this->assertSame( 'duplicate', $again['data']['reason'] );
		$this->assertSame( array( 'Here you go: https://example.com/event%20link', 'Here you go: https://example.com/tip' ), array_map( static fn( $send ) => $send['body']['message']['text'], $this->urlsMatching( '/messages' ) ) );
	}

	public function test_combined_send_claims_both_rules_and_rejects_retry(): void {
		$url      = 'https://example.com/event?note=a%20b&ref=ig';
		$template = "Love you <3 💜\nTickets & info: https://example.com/info?q=a%20b&ref=ig\n{url}";
		$this->configure_rules( array( 'template' => $template, 'destination_url' => $url ) );
		$comment = $this->comment( array( 'text' => '❤️ CBTM' ) );
		// Webhook and poll may have different identity information for the same comment.
		$other_delivery = array(
			'from_id'       => '',
			'from_username' => 'another_key',
		) + $comment;
		$racing_reason  = null;
		add_filter( 'pre_http_request', function ( $preempt, $args, $url ) use ( $other_delivery, &$racing_reason ) {
			if ( null === $racing_reason && str_contains( $url, '/messages' ) ) {
				$racing_reason = 'unexpected_second_send';
				$result        = $this->ability->execute( $other_delivery );
				$racing_reason = $result['data']['reason'] ?? 'unexpected_second_send';
			}
			return $preempt;
		}, 5, 3 );

		$result = $this->ability->execute( $comment );
		$retry  = $this->ability->execute( $other_delivery );
		$this->assertSame( array( 'event', 'tip' ), $result['data']['sent_rules'] );
		$this->assertSame( 'duplicate', $racing_reason );
		$this->assertSame( 'duplicate', $retry['data']['reason'] );
		$sends = $this->urlsMatching( '/messages' );
		$this->assertCount( 1, $sends );
		$this->assertSame( str_replace( '{url}', $url, $template ) . "\n\nHere you go: https://example.com/tip", $sends[0]['body']['message']['text'] );
		foreach ( array( 'event', 'tip' ) as $id ) {
			$row = KeywordDmStore::find( 'instagram', 'media_1', 'id:fan_1', $id );
			$this->assertSame( 'sent', $row['status'] );
			$this->assertSame( $result['data']['message_id'], $row['message_id'] );
		}
		$replies = $this->urlsMatching( '/replies' );
		$this->assertCount( 1, $replies );
		$this->assertSame( 'Event sent!', $replies[0]['body']['message'] );
	}

	public function test_combined_send_failure_releases_comment_and_both_rules(): void {
		$this->configure_rules();
		$comment         = $this->comment( array( 'text' => 'CBTM ❤️' ) );
		$this->fail_send = true;
		$this->assertWPError( $this->ability->execute( $comment ) );
		$this->assertFalse( KeywordDmStore::hasComment( 'instagram', 'comment_1' ) );
		$this->assertNull( KeywordDmStore::find( 'instagram', 'media_1', 'id:fan_1', 'event' ) );
		$this->assertNull( KeywordDmStore::find( 'instagram', 'media_1', 'id:fan_1', 'tip' ) );

		$this->fail_send = false;
		$this->assertSame( array( 'event', 'tip' ), $this->ability->execute( $comment )['data']['sent_rules'] );
	}

	public function test_byte_budget_leaves_overflow_rule_available_for_another_comment(): void {
		$template = str_repeat( '🥶', 240 ) . ' {url}';
		$this->configure_rules( array( 'template' => $template ) );
		$comment = $this->comment( array( 'text' => 'CBTM ❤️' ) );
		$preview = $this->ability->execute( array( 'dry_run' => true ) + $comment );
		$this->assertSame( array( 'event' ), $preview['data']['would_send_rules'] );
		$this->assertFalse( KeywordDmStore::hasComment( 'instagram', 'comment_1' ) );
		$result = $this->ability->execute( $comment );
		$this->assertSame( array( 'event' ), $result['data']['sent_rules'] );
		$this->assertSame( str_replace( '{url}', 'https://example.com/event%20link', $template ), $this->urlsMatching( '/messages' )[0]['body']['message']['text'] );
		$this->assertNull( KeywordDmStore::find( 'instagram', 'media_1', 'id:fan_1', 'tip' ) );
		$this->assertSame( 'duplicate', $this->ability->execute( $comment )['data']['reason'] );
		$this->assertSame( array( 'tip' ), $this->ability->execute( array( 'comment_id' => 'comment_2' ) + $comment )['data']['sent_rules'] );
	}

	public function test_legacy_escaped_heart_is_decoded_before_combined_byte_check(): void {
		$inline_url = 'https://example.com/info?q=a%20b&lt;3=ig';
		$event      = "Love you <3 $inline_url https://example.com/event%20link";
		$tip        = 'Here you go: https://example.com/tip';
		// At exactly 1,000 bytes after restoring the heart, both rules must fit.
		$prefix = str_repeat( 'a', 1000 - strlen( $event . "\n\n" . $tip ) );
		$this->configure_rules();
		$configs                                    = MediaKeywordDmConfig::all();
		$configs['media_1']['rules'][0]['template'] = $prefix . "Love you &lt;3 $inline_url {url}";
		update_option( MediaKeywordDmConfig::OPTION, $configs );

		$result = $this->ability->execute( $this->comment( array( 'text' => 'CBTM ❤️' ) ) );
		$this->assertSame( array( 'event', 'tip' ), $result['data']['sent_rules'] );
		$sends = $this->urlsMatching( '/messages' );
		$this->assertCount( 1, $sends );
		$this->assertSame( $prefix . $event . "\n\n" . $tip, $sends[0]['body']['message']['text'] );
	}

	public function test_historical_flat_send_blocks_same_comment_after_rule_split(): void {
		// Model an existing send row from before comment reservations were introduced.
		$this->assertTrue( KeywordDmStore::claim( 'instagram', 'media_1', 'id:fan_1', 'comment_1', 0 ) );
		$this->assertTrue( KeywordDmStore::markSent( 'instagram', 'media_1', 'id:fan_1', 'old_message' ) );
		$this->assertSame( 'duplicate', $this->ability->execute( $this->comment( array( 'comment_id' => 'comment_2' ) ) )['data']['reason'] );
		$this->configure_rules();
		$comment = $this->comment( array( 'text' => 'CBTM' ) );
		$this->assertSame( 'duplicate', $this->ability->execute( $comment )['data']['reason'] );
		$this->assertSame( array( 'event' ), $this->ability->execute( array( 'comment_id' => 'comment_2' ) + $comment )['data']['sent_rules'] );
		$this->assertCount( 1, $this->urlsMatching( '/messages' ) );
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
				'template'        => "Tickets <3 & info 💜:\n{url}",
				'destination_url' => 'https://example.com/event/1?q=a%20b&ref=ig',
			)
		);

		$this->assertSame( InstagramKeywordDmAbility::SKIP_NO_KEYWORD, $this->ability->execute( $this->comment() )['data']['reason'] );

		$result = $this->ability->execute( $this->comment( array( 'text' => 'tickets?' ) ) );
		$this->assertSame( 'sent', $result['data']['status'] );
		$this->assertSame( "Tickets <3 & info 💜:\nhttps://example.com/event/1?q=a%20b&ref=ig", $this->urlsMatching( '/messages' )[0]['body']['message']['text'] );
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
