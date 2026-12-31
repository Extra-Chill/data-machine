<?php
/**
 * Per-media keyword DM opt-in tests: media-keyed config, enable/disable/list
 * abilities, permalink resolution, publish-time opt-in, and comment-based
 * 7-day window.
 *
 * @package DataMachineSocials\Tests\Unit\Abilities\Instagram
 */

namespace DataMachineSocials\Tests\Unit\Abilities\Instagram;

use DataMachineSocials\Abilities\Instagram\InstagramKeywordDmAbility;
use DataMachineSocials\Abilities\Instagram\InstagramKeywordDmMediaAbility;
use DataMachineSocials\Abilities\Instagram\InstagramPublishAbility;
use DataMachineSocials\Handlers\Instagram\Instagram;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\KeywordDm\DestinationResolver;
use DataMachineSocials\KeywordDm\KeywordDmSettings;
use DataMachineSocials\KeywordDm\KeywordDmStore;
use DataMachineSocials\KeywordDm\MediaKeywordDmConfig;
use DataMachineSocials\Publisher;
use DataMachineSocials\Tasks\InstagramKeywordDmTask;
use DataMachineSocials\Tracking\SocialShareTracker;
use WP_UnitTestCase;

class InstagramKeywordDmMediaTest extends WP_UnitTestCase {

	private const MEDIA_ID = '18125124394961514';

	private InstagramAuth $auth;

	/** @var array<int, array{url: string, method: string, body: mixed}> */
	private array $requests = array();

	/** @var array<string, mixed> Graph responses keyed by URL substring. */
	private array $routes = array();

	public function set_up(): void {
		parent::set_up();
		delete_site_option( 'datamachine_auth_data' );
		delete_option( KeywordDmSettings::OPTION );
		delete_option( MediaKeywordDmConfig::OPTION );
		delete_option( 'datamachine_socials_keyword_dm_db_version' );
		KeywordDmStore::install();
		// No built-in keyword/template exists: configure site defaults explicitly.
		KeywordDmSettings::update_defaults(
			array(
				'keywords' => array( 'LINK' ),
				'template' => 'Here you go: {url}',
			)
		);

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

		$this->requests = array();
		$this->routes   = array();
		add_filter( 'pre_http_request', function ( $preempt, $args, $url ) {
			$body             = $args['body'] ?? null;
			$this->requests[] = array(
				'url'    => $url,
				'method' => (string) ( $args['method'] ?? 'GET' ),
				'body'   => is_string( $body ) ? json_decode( $body, true ) : $body,
			);
			foreach ( $this->routes as $needle => $response ) {
				if ( str_contains( $url, $needle ) ) {
					return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $response ) );
				}
			}
			if ( str_contains( $url, '/messages' ) ) {
				return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'recipient_id' => 'igsid', 'message_id' => 'mid_1' ) ) );
			}

			return array( 'response' => array( 'code' => 404 ), 'body' => wp_json_encode( array( 'error' => array( 'message' => 'Unexpected request: ' . $url ) ) ) );
		}, 10, 3 );

		new InstagramKeywordDmMediaAbility();
		new InstagramPublishAbility();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'datamachine_auth_providers' );
		\DataMachine\Abilities\AuthAbilities::clearCache();
		delete_site_option( 'datamachine_auth_data' );
		delete_option( MediaKeywordDmConfig::OPTION );
		parent::tear_down();
	}

	private function comment( array $overrides = array() ): array {
		return array_merge(
			array(
				'comment_id'    => 'comment_1',
				'media_id'      => self::MEDIA_ID,
				'text'          => 'LINK',
				'from_id'       => 'fan_1',
				'from_username' => 'fan',
				'timestamp'     => time() - HOUR_IN_SECONDS,
			),
			$overrides
		);
	}

	private function sends(): array {
		return array_values( array_filter( $this->requests, static fn( $r ) => str_contains( $r['url'], '/page_1/messages' ) ) );
	}

	/** (d) Enable by media id, no WP post: the DM carries that destination_url. */
	public function test_enable_by_media_id_without_post_sends_destination(): void {
		$enabled = ( new InstagramKeywordDmMediaAbility() )->enable(
			array(
				'media_id'        => self::MEDIA_ID,
				'destination_url' => 'https://example.com/story',
				'title'           => 'Great Show',
				'template'        => "Love you <3 💜\nRead \"{title}\": {url}",
			)
		);
		$this->assertTrue( $enabled['success'] );
		$this->assertSame( 0, (int) ( $enabled['data']['config']['post_id'] ?? 0 ) );
		$this->assertNull( SocialShareTracker::find_by_platform_post_id( 'instagram', self::MEDIA_ID ) );

		$result = ( new InstagramKeywordDmAbility() )->execute( $this->comment() );

		$this->assertSame( 'sent', $result['data']['status'] );
		$this->assertSame( 'media_config', $result['data']['source'] );
		$sends = $this->sends();
		$this->assertCount( 1, $sends );
		$this->assertSame( "Love you <3 💜\nRead \"Great Show\": https://example.com/story", $sends[0]['body']['message']['text'] );
	}

	public function test_media_config_falls_back_to_site_keywords_and_template(): void {
		KeywordDmSettings::update_defaults( array( 'keywords' => array( 'INFO' ), 'template' => "More <3 & more:\n{url}\n" ) );
		MediaKeywordDmConfig::save( self::MEDIA_ID, array( 'enabled' => true, 'destination_url' => 'https://example.com/a' ) );

		$this->assertSame( InstagramKeywordDmAbility::SKIP_NO_KEYWORD, ( new InstagramKeywordDmAbility() )->execute( $this->comment() )['data']['reason'] );
		$result = ( new InstagramKeywordDmAbility() )->execute( $this->comment( array( 'text' => 'info please' ) ) );

		$this->assertSame( 'sent', $result['data']['status'] );
		$this->assertSame( "More <3 & more:\nhttps://example.com/a\n", $this->sends()[0]['body']['message']['text'] );
	}

	/** (c) Media not enabled sends nothing. */
	public function test_media_without_enabled_config_sends_nothing(): void {
		$ability = new InstagramKeywordDmAbility();

		$this->assertSame( InstagramKeywordDmAbility::SKIP_UNMAPPED_MEDIA, $ability->execute( $this->comment() )['data']['reason'] );

		MediaKeywordDmConfig::save( self::MEDIA_ID, array( 'enabled' => true, 'destination_url' => 'https://example.com/a' ) );
		$disabled = ( new InstagramKeywordDmMediaAbility() )->disable( array( 'media_id' => self::MEDIA_ID ) );
		$this->assertFalse( $disabled['data']['config']['enabled'] );

		$this->assertSame( InstagramKeywordDmAbility::SKIP_DISABLED, $ability->execute( $this->comment( array( 'comment_id' => 'comment_2' ) ) )['data']['reason'] );
		$this->assertCount( 0, $this->sends() );
	}

	public function test_media_config_wins_over_shared_post_overrides(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		SocialShareTracker::record( $post_id, 'instagram', self::MEDIA_ID, 'https://www.instagram.com/p/DgrF9tYjEjf/' );
		KeywordDmSettings::update_post_overrides( $post_id, array( 'enabled' => true, 'destination_url' => 'https://example.com/post' ) );
		MediaKeywordDmConfig::save( self::MEDIA_ID, array( 'enabled' => false, 'destination_url' => 'https://example.com/media' ) );

		$resolved = DestinationResolver::resolve( self::MEDIA_ID );
		$this->assertSame( 'media_config', $resolved['source'] );
		$this->assertFalse( $resolved['settings']['enabled'] );

		MediaKeywordDmConfig::delete( self::MEDIA_ID );
		$resolved = DestinationResolver::resolve( self::MEDIA_ID );
		$this->assertSame( 'post', $resolved['source'] );
		$this->assertSame( 'https://example.com/post', $resolved['url'] );
	}

	public function test_filter_requires_explicit_enable(): void {
		add_filter( 'datamachine_socials_keyword_dm_destination', static fn() => array( 'url' => 'https://example.com/f' ) );
		$this->assertFalse( DestinationResolver::resolve( 'other_media' )['settings']['enabled'] );

		remove_all_filters( 'datamachine_socials_keyword_dm_destination' );
		add_filter( 'datamachine_socials_keyword_dm_destination', static fn() => array( 'url' => 'https://example.com/f', 'enabled' => true ) );
		$this->assertTrue( DestinationResolver::resolve( 'other_media' )['settings']['enabled'] );
		remove_all_filters( 'datamachine_socials_keyword_dm_destination' );
	}

	public function test_enable_without_keywords_or_template_and_no_site_defaults_errors(): void {
		delete_option( KeywordDmSettings::OPTION );

		$result = ( new InstagramKeywordDmMediaAbility() )->enable(
			array(
				'media_id'        => self::MEDIA_ID,
				'destination_url' => 'https://example.com/story',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'keyword_dm_not_configured', $result->get_error_code() );
		$this->assertSame( array( 'keywords', 'template' ), $result->get_error_data()['missing'] );
		$this->assertStringContainsString( 'keyword', $result->get_error_message() );
		$this->assertStringContainsString( 'template', $result->get_error_message() );
		$this->assertNull( MediaKeywordDmConfig::get( self::MEDIA_ID ) );
	}

	public function test_enable_without_template_and_no_site_template_names_template(): void {
		delete_option( KeywordDmSettings::OPTION );

		$result = ( new InstagramKeywordDmMediaAbility() )->enable(
			array(
				'media_id'        => self::MEDIA_ID,
				'destination_url' => 'https://example.com/story',
				'keywords'        => 'GUIDE',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( array( 'template' ), $result->get_error_data()['missing'] );
		$this->assertNull( MediaKeywordDmConfig::get( self::MEDIA_ID ) );
	}

	public function test_enable_by_permalink_without_config_errors(): void {
		delete_option( KeywordDmSettings::OPTION );
		$this->routes['/own_ig_id/media'] = array(
			'data' => array(
				array( 'id' => self::MEDIA_ID, 'permalink' => 'https://www.instagram.com/p/DgrF9tYjEjf/' ),
			),
		);

		$result = ( new InstagramKeywordDmMediaAbility() )->enable(
			array(
				'permalink'       => 'https://www.instagram.com/p/DgrF9tYjEjf/',
				'destination_url' => 'https://example.com/story',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'keyword_dm_not_configured', $result->get_error_code() );
		$this->assertNull( MediaKeywordDmConfig::get( self::MEDIA_ID ) );
	}

	public function test_enable_without_keywords_uses_site_default_keywords(): void {
		delete_option( KeywordDmSettings::OPTION );
		KeywordDmSettings::update_defaults( array( 'keywords' => array( '🥶' ) ) );

		$result = ( new InstagramKeywordDmMediaAbility() )->enable(
			array(
				'media_id'        => self::MEDIA_ID,
				'destination_url' => 'https://example.com/story',
				'template'        => 'Stay warm: {url}',
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertArrayNotHasKey( 'keywords', $result['data']['config'] );

		$ability = new InstagramKeywordDmAbility();
		$this->assertSame( InstagramKeywordDmAbility::SKIP_NO_KEYWORD, $ability->execute( $this->comment( array( 'text' => 'LINK' ) ) )['data']['reason'] );

		$sent = $ability->execute( $this->comment( array( 'comment_id' => 'comment_2', 'text' => 'so cold 🥶' ) ) );
		$this->assertSame( 'sent', $sent['data']['status'] );
		$this->assertSame( '🥶', $sent['data']['keyword'] );
		$this->assertSame( 'Stay warm: https://example.com/story', $this->sends()[0]['body']['message']['text'] );
	}

	public function test_config_that_loses_site_defaults_sends_nothing(): void {
		MediaKeywordDmConfig::save( self::MEDIA_ID, array( 'enabled' => true, 'destination_url' => 'https://example.com/a' ) );
		// Operator clears the site defaults the config relied on: never fall back to a hardcoded value.
		delete_option( KeywordDmSettings::OPTION );

		$result = ( new InstagramKeywordDmAbility() )->execute( $this->comment() );

		$this->assertSame( InstagramKeywordDmAbility::SKIP_NOT_CONFIGURED, $result['data']['reason'] );
		$this->assertSame( array( 'keywords', 'template' ), $result['data']['missing'] );
		$this->assertCount( 0, $this->sends() );
	}

	public function test_emoji_keyword_and_template_round_trip_through_media_config(): void {
		$result = ( new InstagramKeywordDmMediaAbility() )->enable(
			array(
				'media_id'          => self::MEDIA_ID,
				'destination_url'   => 'https://example.com/story',
				'keywords'          => array( '🥶', 'LINK' ),
				'template'          => 'Stay warm 🥶❄️ "{title}": {url}',
				'public_reply_text' => 'Sent 📩',
				'title'             => 'Cold Snap 🥶',
			)
		);
		$this->assertTrue( $result['success'] );
		wp_cache_flush();

		$config = MediaKeywordDmConfig::get( self::MEDIA_ID );
		$this->assertSame( array( '🥶', 'LINK' ), $config['keywords'] );
		$this->assertSame( 'Stay warm 🥶❄️ "{title}": {url}', $config['template'] );
		$this->assertSame( 'Sent 📩', $config['public_reply_text'] );
		$this->assertSame( 'Cold Snap 🥶', $config['title'] );

		( new InstagramKeywordDmAbility() )->execute( $this->comment( array( 'text' => '🥶' ) ) );
		$this->assertSame( 'Stay warm 🥶❄️ "Cold Snap 🥶": https://example.com/story', $this->sends()[0]['body']['message']['text'] );
	}

	public function test_enable_requires_destination(): void {
		$result = ( new InstagramKeywordDmMediaAbility() )->enable( array( 'media_id' => self::MEDIA_ID ) );

		$this->assertWPError( $result );
		$this->assertNull( MediaKeywordDmConfig::get( self::MEDIA_ID ) );
	}

	public function test_enable_by_permalink_resolves_media_over_recent_media(): void {
		$this->routes['/own_ig_id/media'] = array(
			'data' => array(
				array( 'id' => '111', 'permalink' => 'https://www.instagram.com/p/OtherCode/' ),
				array( 'id' => self::MEDIA_ID, 'permalink' => 'https://www.instagram.com/p/DgrF9tYjEjf/', 'timestamp' => gmdate( 'c', time() - ( 40 * DAY_IN_SECONDS ) ) ),
			),
		);

		$result = ( new InstagramKeywordDmMediaAbility() )->enable(
			array(
				'permalink'       => 'https://www.instagram.com/p/DgrF9tYjEjf/?igsh=abc',
				'destination_url' => 'https://example.com/story',
				'keywords'        => 'LINK',
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( self::MEDIA_ID, $result['data']['media_id'] );
		$this->assertTrue( MediaKeywordDmConfig::get( self::MEDIA_ID )['enabled'] );

		$list = ( new InstagramKeywordDmMediaAbility() )->listConfigs( array( 'enabled_only' => true ) );
		$this->assertSame( 1, $list['data']['count'] );
		$this->assertSame( self::MEDIA_ID, $list['data']['media'][0]['media_id'] );

		// Disabling by permalink uses the stored permalink, no Graph lookup.
		$before = count( $this->requests );
		( new InstagramKeywordDmMediaAbility() )->disable( array( 'permalink' => 'https://www.instagram.com/p/DgrF9tYjEjf/' ) );
		$this->assertCount( $before, $this->requests );
		$this->assertFalse( MediaKeywordDmConfig::get( self::MEDIA_ID )['enabled'] );
	}

	public function test_permalink_not_found_returns_error(): void {
		$this->routes['/own_ig_id/media'] = array( 'data' => array() );

		$result = ( new InstagramKeywordDmMediaAbility() )->enable(
			array(
				'permalink'       => 'https://www.instagram.com/p/Missing/',
				'destination_url' => 'https://example.com/story',
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'media_not_found', $result->get_error_code() );
	}

	public function test_shortcode_extraction(): void {
		$this->assertSame( 'DgrF9tYjEjf', InstagramKeywordDmMediaAbility::shortcode( 'https://www.instagram.com/p/DgrF9tYjEjf/' ) );
		$this->assertSame( 'Abc_1-2', InstagramKeywordDmMediaAbility::shortcode( 'https://instagram.com/reel/Abc_1-2/?utm=x' ) );
		$this->assertSame( 'Xyz', InstagramKeywordDmMediaAbility::shortcode( 'https://www.instagram.com/someone/p/Xyz/' ) );
		$this->assertSame( '', InstagramKeywordDmMediaAbility::shortcode( 'https://example.com/p/abc' ) );
	}

	/** (a) Old media (published > 7 days ago) with a fresh comment: DM is sent. */
	public function test_old_media_with_fresh_comment_is_sent_via_poll(): void {
		MediaKeywordDmConfig::save( self::MEDIA_ID, array( 'enabled' => true, 'destination_url' => 'https://example.com/old' ) );
		$this->routes['/own_ig_id/media']                   = array(
			'data' => array(
				array( 'id' => self::MEDIA_ID, 'timestamp' => gmdate( 'c', time() - ( 60 * DAY_IN_SECONDS ) ), 'comments_count' => 2 ),
			),
		);
		$this->routes[ '/' . self::MEDIA_ID . '/comments' ] = array(
			'data' => array(
				array( 'id' => 'c_new', 'text' => 'LINK', 'timestamp' => gmdate( 'c', time() - 60 ), 'from' => array( 'id' => 'fan_new', 'username' => 'new' ) ),
				array( 'id' => 'c_old', 'text' => 'LINK', 'timestamp' => gmdate( 'c', time() - ( 30 * DAY_IN_SECONDS ) ), 'from' => array( 'id' => 'fan_old', 'username' => 'old' ) ),
			),
		);

		$result = ( new InstagramKeywordDmAbility() )->poll( array() );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 1, $result['data']['sent'] );
		$this->assertSame( 1, $result['data']['media_scanned'] );
		$sends = $this->sends();
		$this->assertCount( 1, $sends );
		$this->assertSame( array( 'comment_id' => 'c_new' ), $sends[0]['body']['recipient'] );
	}

	/** (a) Same via webhook: media age is irrelevant, the comment is fresh. */
	public function test_old_media_with_fresh_comment_is_sent_via_webhook(): void {
		MediaKeywordDmConfig::save( self::MEDIA_ID, array( 'enabled' => true, 'destination_url' => 'https://example.com/old' ) );

		$summary = InstagramKeywordDmTask::processPayload(
			array(
				'object' => 'instagram',
				'entry'  => array(
					array(
						'id'      => 'own_ig_id',
						'time'    => time(),
						'changes' => array(
							array(
								'field' => 'comments',
								'value' => array(
									'id'    => 'c_hook',
									'text'  => 'link',
									'from'  => array( 'id' => 'fan_hook', 'username' => 'hook' ),
									'media' => array( 'id' => self::MEDIA_ID, 'media_product_type' => 'FEED' ),
								),
							),
						),
					),
				),
			)
		);

		$this->assertSame( 1, $summary['sent'] );
		$this->assertCount( 1, $this->sends() );
	}

	/** (b) A comment older than 7 days is rejected even when the media is enabled. */
	public function test_comment_older_than_seven_days_is_rejected(): void {
		MediaKeywordDmConfig::save( self::MEDIA_ID, array( 'enabled' => true, 'destination_url' => 'https://example.com/old' ) );

		$result = ( new InstagramKeywordDmAbility() )->execute( $this->comment( array( 'timestamp' => time() - ( 8 * DAY_IN_SECONDS ) ) ) );

		$this->assertSame( InstagramKeywordDmAbility::SKIP_WINDOW_EXPIRED, $result['data']['reason'] );
		$this->assertCount( 0, $this->sends() );
	}

	/** (b) Comment timestamp looked up from Graph when absent (never the media's). */
	public function test_comment_timestamp_lookup_is_by_comment_id(): void {
		MediaKeywordDmConfig::save( self::MEDIA_ID, array( 'enabled' => true, 'destination_url' => 'https://example.com/old' ) );
		$this->routes['/comment_1?'] = array( 'id' => 'comment_1', 'timestamp' => gmdate( 'c', time() - ( 9 * DAY_IN_SECONDS ) ) );

		$result = ( new InstagramKeywordDmAbility() )->execute( $this->comment( array( 'timestamp' => null ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'instagram_private_reply_window_closed', $result->get_error_code() );
		$this->assertCount( 0, $this->sends() );
		$this->assertNull( KeywordDmStore::find( 'instagram', self::MEDIA_ID, 'id:fan_1' ) );
	}

	private function mockPublishGraph(): void {
		$this->routes['/own_ig_id/media_publish'] = array( 'id' => self::MEDIA_ID );
		$this->routes['status_code']              = array( 'status_code' => 'FINISHED' );
		$this->routes['fields=id,permalink']      = array( 'id' => self::MEDIA_ID, 'permalink' => 'https://www.instagram.com/p/DgrF9tYjEjf/' );
		$this->routes['/own_ig_id/media']         = array( 'id' => 'container_1' );
	}

	public function test_enable_replaces_flat_config_and_keeps_generated_ids_when_reordered(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$ability = new InstagramKeywordDmMediaAbility();
		$target  = array(
			'media_id' => self::MEDIA_ID,
			'post_id'  => $post_id,
		);
		$this->assertIsArray( $ability->enable( $target + array( 'keywords' => 'LINK' ) ) );
		$rules  = array(
			array( 'keywords' => 'CBTM' ),
			array(
				'keywords'        => '❤️',
				'destination_url' => 'https://example.com/tip',
			),
		);
		$first  = $ability->enable( $target + array( 'rules' => $rules ) );
		$config = $first['data']['config'];
		$this->assertArrayNotHasKey( 'keywords', $config );
		$this->assertCount( 2, $config['rules'] );
		$this->assertWPError( $ability->enable( $target + array( 'public_reply' => false ) ) );
		$second = $ability->enable( $target + array( 'rules' => array_reverse( $rules ) ) );
		$this->assertSame( array_reverse( $config['rules'] ), $second['data']['config']['rules'] );
		$this->assertSame( $second['data']['config']['rules'], $ability->listConfigs()['data']['media'][0]['rules'] );
		$sent = ( new InstagramKeywordDmAbility() )->execute( $this->comment( array( 'text' => 'CBTM' ) ) );
		$this->assertSame( get_permalink( $post_id ), $sent['data']['url'] );
	}

	public function test_publish_and_enable_validate_every_rule_without_writing(): void {
		$first = array(
			'keywords'        => 'CBTM',
			'id'              => 'event',
			'destination_url' => 'https://example.com/event',
		);
		$cases = array(
			array( 'rules' => array() ),
			array(
				'rules'    => array( $first ),
				'template' => 'Mixed fields',
			),
			array( 'rules' => array( $first, array( 'destination_url' => 'https://example.com/tip' ) ) ),
			array(
				'rules' => array(
					$first,
					array(
						'keywords'        => '❤️',
						'destination_url' => 'mailto:bad@example.com',
					),
				),
			),
			array( 'rules' => array( $first, array( 'keywords' => '❤️' ) ) ),
			array( 'rules' => array( $first, $first ) ),
		);
		foreach ( $cases as $options ) {
			$enable  = ( new InstagramKeywordDmMediaAbility() )->enable( array( 'media_id' => self::MEDIA_ID ) + $options );
			$publish = InstagramPublishAbility::execute_publish( array(
				'content'    => 'Comment CBTM or ❤️',
				'image_urls' => array( 'https://example.com/flyer.jpg' ),
				'keyword_dm' => $options,
			) );
			foreach ( array( $enable, $publish ) as $result ) {
				$this->assertWPError( $result );
				$this->assertSame( 400, $result->get_error_data()['status'] );
			}
		}
		$this->assertNull( MediaKeywordDmConfig::get( self::MEDIA_ID ) );
		$this->assertEmpty( $this->requests );
	}

	public function test_cross_post_passes_rules_through_publish_schema_and_persists_source_url_fallback(): void {
		$this->mockPublishGraph();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$options = array(
			'rules' => array(
				array(
					'id'       => 'event',
					'keywords' => 'CBTM',
				),
				array(
					'id'              => 'tip',
					'keywords'        => '❤️',
					'destination_url' => 'https://example.com/tip',
				),
			),
		);
		$this->assertSame( $options, Instagram::keywordDmOptions( array( 'keyword_dm' => $options ), array() ) );
		$result = Publisher::post_to_platform(
			'instagram',
			array( array( 'url' => 'https://example.com/flyer.jpg' ) ),
			'Comment CBTM or ❤️',
			'https://example.com/event',
			array( 'keyword_dm' => $options )
		);
		$this->assertTrue( $result['success'], $result['error'] ?? '' );
		$this->assertTrue( $result['keyword_dm']['enabled'] );
		$this->assertSame( array( 'https://example.com/event', 'https://example.com/tip' ), array_column( $result['keyword_dm']['config']['rules'], 'destination_url' ) );
	}

	/** (e) Publishing with keyword_dm persists the media-keyed config. */
	public function test_publish_with_keyword_dm_persists_media_config(): void {
		$this->mockPublishGraph();
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Source Post' ) );

		$result = InstagramPublishAbility::execute_publish(
			array(
				'content'    => 'Comment LINK for the story',
				'image_urls' => array( 'https://example.com/flyer.jpg' ),
				'post_id'    => $post_id,
				'keyword_dm' => array(
					'enabled'  => true,
					'keywords' => array( 'LINK', 'READ' ),
					'template' => 'Here: {url}',
				),
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['keyword_dm']['enabled'] );
		$config = MediaKeywordDmConfig::get( self::MEDIA_ID );
		$this->assertTrue( $config['enabled'] );
		$this->assertSame( get_permalink( $post_id ), $config['destination_url'] );
		$this->assertSame( array( 'LINK', 'READ' ), $config['keywords'] );
		$this->assertSame( $post_id, $config['post_id'] );
		$this->assertSame( 'publish', $config['source'] );
		$this->assertSame( 'https://www.instagram.com/p/DgrF9tYjEjf/', $config['permalink'] );

		$sent = ( new InstagramKeywordDmAbility() )->execute( $this->comment( array( 'text' => 'read' ) ) );
		$this->assertSame( 'sent', $sent['data']['status'] );
		$this->assertSame( 'Here: ' . get_permalink( $post_id ), $this->sends()[0]['body']['message']['text'] );
	}

	public function test_publish_keyword_dm_destination_url_overrides_post_permalink(): void {
		$this->mockPublishGraph();

		InstagramPublishAbility::execute_publish(
			array(
				'content'    => 'Comment LINK',
				'image_urls' => array( 'https://example.com/flyer.jpg' ),
				'source_url' => 'https://example.com/source',
				'keyword_dm' => array( 'destination_url' => 'https://example.com/tickets' ),
			)
		);

		$this->assertSame( 'https://example.com/tickets', MediaKeywordDmConfig::get( self::MEDIA_ID )['destination_url'] );
	}

	/** (c) Default-off: publishing without keyword_dm stores nothing and sends nothing. */
	public function test_publish_without_keyword_dm_sends_nothing(): void {
		$this->mockPublishGraph();

		$result = InstagramPublishAbility::execute_publish(
			array(
				'content'    => 'Plain post',
				'image_urls' => array( 'https://example.com/flyer.jpg' ),
				'source_url' => 'https://example.com/source',
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertArrayNotHasKey( 'keyword_dm', $result );
		$this->assertNull( MediaKeywordDmConfig::get( self::MEDIA_ID ) );

		$comment = ( new InstagramKeywordDmAbility() )->execute( $this->comment() );
		$this->assertSame( 'skipped', $comment['data']['status'] );
		$this->assertCount( 0, $this->sends() );
	}

	public function test_publish_rejects_keyword_dm_without_destination_before_publishing(): void {
		$result = InstagramPublishAbility::execute_publish(
			array(
				'content'    => 'Comment LINK',
				'image_urls' => array( 'https://example.com/flyer.jpg' ),
				'keyword_dm' => array( 'enabled' => true ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_keyword_dm', $result->get_error_code() );
		$this->assertCount( 0, $this->requests );
	}

	public function test_publish_rejects_keyword_dm_without_keywords_and_template_before_publishing(): void {
		delete_option( KeywordDmSettings::OPTION );

		$result = InstagramPublishAbility::execute_publish(
			array(
				'content'    => 'Comment for the guide',
				'image_urls' => array( 'https://example.com/flyer.jpg' ),
				'source_url' => 'https://example.com/source',
				'keyword_dm' => array( 'enabled' => true ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'keyword_dm_not_configured', $result->get_error_code() );
		$this->assertSame( array( 'keywords', 'template' ), $result->get_error_data()['missing'] );
		$this->assertCount( 0, $this->requests );
	}

	public function test_publish_keyword_dm_uses_site_default_keywords_when_omitted(): void {
		delete_option( KeywordDmSettings::OPTION );
		KeywordDmSettings::update_defaults( array( 'keywords' => array( 'GUIDE' ) ) );
		$this->mockPublishGraph();

		$result = InstagramPublishAbility::execute_publish(
			array(
				'content'    => 'Comment GUIDE',
				'image_urls' => array( 'https://example.com/flyer.jpg' ),
				'source_url' => 'https://example.com/source',
				'keyword_dm' => array( 'template' => 'Guide: {url}' ),
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['keyword_dm']['enabled'] );
		$sent = ( new InstagramKeywordDmAbility() )->execute( $this->comment( array( 'text' => 'guide' ) ) );
		$this->assertSame( 'sent', $sent['data']['status'] );
		$this->assertSame( 'Guide: https://example.com/source', $this->sends()[0]['body']['message']['text'] );
	}

	public function test_publish_persists_story_keyword_dm_rules(): void {
		$this->mockPublishGraph();
		$result = InstagramPublishAbility::execute_publish(
			array(
				'content'         => 'Story',
				'media_kind'      => 'story',
				'story_image_url' => 'https://example.com/s.jpg',
				'source_url'      => 'https://example.com/source',
				'keyword_dm'      => array( 'rules' => array( array( 'id' => 'story-link', 'keywords' => 'LINK' ) ) ),
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['keyword_dm']['enabled'] );
		$config = MediaKeywordDmConfig::get( self::MEDIA_ID );
		$this->assertTrue( $config['is_story'] );
		$this->assertSame( 'https://example.com/source', $config['rules'][0]['destination_url'] );
	}

	public function test_enable_live_story_by_id_or_url(): void {
		$url = 'https://www.instagram.com/stories/example_account/123/';
		$this->routes['/own_ig_id/stories?'] = array( 'data' => array( array( 'id' => '456', 'permalink' => $url ) ) );
		$ability = new InstagramKeywordDmMediaAbility();
		$options = array( 'destination_url' => 'https://example.com/source' );

		$result = $ability->enable( array( 'media_id' => '456', 'is_story' => true ) + $options );
		$this->assertTrue( $result['data']['config']['is_story'] );
		$this->assertSame( $url, $result['data']['config']['permalink'] );
		MediaKeywordDmConfig::delete( '456' );
		$result = $ability->enable( array( 'permalink' => $url . '?igsh=share' ) + $options );
		$this->assertSame( '456', $result['data']['media_id'] );
		$this->assertTrue( $result['data']['config']['is_story'] );

		$this->routes['/own_ig_id/stories?'] = array( 'data' => array() );
		$result = $ability->enable( array( 'permalink' => $url ) + $options );
		$this->assertWPError( $result );
		$this->assertSame( 'story_not_found', $result->get_error_code() );
		$this->assertFalse( $ability->disable( array( 'permalink' => $url ) )['data']['config']['enabled'] );
	}

	public function test_handler_keyword_dm_options_are_opt_in(): void {
		$this->assertNull( Instagram::keywordDmOptions( array(), array() ) );
		$this->assertSame(
			array( 'enabled' => true, 'keywords' => 'LINK' ),
			Instagram::keywordDmOptions( array(), array( 'keyword_dm_enabled' => true, 'keyword_dm_keywords' => 'LINK', 'keyword_dm_template' => '' ) )
		);
		$this->assertSame(
			array( 'destination_url' => 'https://example.com/x' ),
			Instagram::keywordDmOptions( array( 'keyword_dm' => array( 'destination_url' => 'https://example.com/x' ) ), array() )
		);
	}
}
