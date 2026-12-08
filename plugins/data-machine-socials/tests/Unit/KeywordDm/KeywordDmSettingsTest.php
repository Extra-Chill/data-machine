<?php
/**
 * KeywordDmSettings tests (defaults, per-post overrides, template rendering).
 *
 * @package DataMachineSocials\Tests\Unit\KeywordDm
 */

namespace DataMachineSocials\Tests\Unit\KeywordDm;

use DataMachineSocials\KeywordDm\KeywordDmSettings;
use WP_UnitTestCase;

class KeywordDmSettingsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( KeywordDmSettings::OPTION );
	}

	public function test_site_defaults_start_empty_on_fresh_install(): void {
		$defaults = KeywordDmSettings::get_defaults();

		$this->assertSame( array(), $defaults['keywords'] );
		$this->assertSame( '', $defaults['template'] );
		$this->assertSame( '', $defaults['public_reply_text'] );
		$this->assertFalse( $defaults['public_reply'] );
		$this->assertFalse( $defaults['poll_enabled'] );
		$this->assertFalse( $defaults['enabled'] );
		// Reading defaults never writes a built-in value into the option.
		$this->assertFalse( get_option( KeywordDmSettings::OPTION ) );
		$this->assertSame( array( 'keywords', 'template' ), KeywordDmSettings::missing_in( KeywordDmSettings::resolve( 0 ) ) );
	}

	public function test_missing_requirements_considers_site_defaults(): void {
		$this->assertSame( array( 'keywords', 'template' ), KeywordDmSettings::missing_requirements( null, null ) );
		$this->assertSame( array( 'template' ), KeywordDmSettings::missing_requirements( 'GUIDE', '' ) );
		$this->assertSame( array( 'keywords' ), KeywordDmSettings::missing_requirements( array(), 'Here: {url}' ) );
		$this->assertSame( array(), KeywordDmSettings::missing_requirements( '🥶', 'Here: {url}' ) );

		KeywordDmSettings::update_defaults( array( 'keywords' => array( 'GUIDE' ) ) );
		$this->assertSame( array( 'template' ), KeywordDmSettings::missing_requirements( null, null ) );

		KeywordDmSettings::update_defaults( array( 'template' => 'Here: {url}' ) );
		$this->assertSame( array(), KeywordDmSettings::missing_requirements( null, null ) );

		$error = KeywordDmSettings::missing_requirements_error( array( 'keywords', 'template' ) );
		$this->assertSame( 'keyword_dm_not_configured', $error->get_error_code() );
		$this->assertStringContainsString( 'keyword', $error->get_error_message() );
		$this->assertStringContainsString( 'template', $error->get_error_message() );
	}

	public function test_emoji_keyword_and_template_round_trip_through_site_option(): void {
		KeywordDmSettings::update_defaults(
			array(
				'keywords'          => '🥶, COLD',
				'template'          => 'Stay warm 🥶❄️ "{title}": {url}',
				'public_reply_text' => 'Check your DMs 📩',
			)
		);
		wp_cache_flush();

		$defaults = KeywordDmSettings::get_defaults();
		$this->assertSame( array( '🥶', 'COLD' ), $defaults['keywords'] );
		$this->assertSame( 'Stay warm 🥶❄️ "{title}": {url}', $defaults['template'] );
		$this->assertSame( 'Check your DMs 📩', $defaults['public_reply_text'] );
	}

	public function test_emoji_keyword_and_template_round_trip_through_post_meta(): void {
		$post_id = self::factory()->post->create();
		KeywordDmSettings::update_post_overrides(
			$post_id,
			array(
				'keywords' => array( '🥶' ),
				'template' => 'Brr 🥶: {url}',
			)
		);
		wp_cache_flush();

		$overrides = KeywordDmSettings::get_post_overrides( $post_id );
		$this->assertSame( array( '🥶' ), $overrides['keywords'] );
		$this->assertSame( 'Brr 🥶: {url}', $overrides['template'] );
		$this->assertSame( array( '🥶' ), KeywordDmSettings::resolve( $post_id )['keywords'] );
	}

	public function test_keyword_dms_are_opt_in_and_cannot_be_enabled_site_wide(): void {
		$this->assertFalse( KeywordDmSettings::get_defaults()['enabled'] );

		KeywordDmSettings::update_defaults( array( 'enabled' => true ) );
		$this->assertFalse( KeywordDmSettings::get_defaults()['enabled'] );

		update_option( KeywordDmSettings::OPTION, array( 'enabled' => true ) );
		$this->assertFalse( KeywordDmSettings::resolve( 0 )['enabled'] );

		$post_id = self::factory()->post->create();
		$this->assertFalse( KeywordDmSettings::resolve( $post_id )['enabled'] );
		KeywordDmSettings::update_post_overrides( $post_id, array( 'enabled' => true ) );
		$this->assertTrue( KeywordDmSettings::resolve( $post_id )['enabled'] );
	}

	public function test_update_defaults_merges_and_sanitizes(): void {
		$saved = KeywordDmSettings::update_defaults(
			array(
				'keywords'      => 'LINK, info',
				'public_reply'  => 'yes',
				'poll_interval' => 1,
			)
		);

		$this->assertSame( array( 'LINK', 'info' ), $saved['keywords'] );
		$this->assertTrue( $saved['public_reply'] );
		$this->assertSame( KeywordDmSettings::MIN_POLL_INTERVAL, $saved['poll_interval'] );
		$this->assertSame( '', $saved['template'] );
	}

	public function test_post_overrides_layer_over_defaults_and_can_be_cleared(): void {
		$post_id = self::factory()->post->create();
		KeywordDmSettings::update_post_overrides(
			$post_id,
			array(
				'keywords'        => array( 'GALLERY' ),
				'template'        => 'Photos: {url}',
				'destination_url' => 'https://example.com/gallery',
			)
		);

		$effective = KeywordDmSettings::resolve( $post_id );
		$this->assertSame( array( 'GALLERY' ), $effective['keywords'] );
		$this->assertSame( 'Photos: {url}', $effective['template'] );
		$this->assertSame( 'https://example.com/gallery', $effective['destination_url'] );
		$this->assertFalse( $effective['public_reply'] );

		KeywordDmSettings::update_post_overrides( $post_id, array( 'keywords' => null ) );
		$this->assertSame( array(), KeywordDmSettings::resolve( $post_id )['keywords'] );

		KeywordDmSettings::update_defaults( array( 'keywords' => 'INFO' ) );
		$this->assertSame( array( 'INFO' ), KeywordDmSettings::resolve( $post_id )['keywords'] );
	}

	public function test_render_replaces_url_and_title(): void {
		$this->assertSame(
			'Read "Great Show" here: https://example.com/a',
			KeywordDmSettings::render( 'Read "{title}" here: {url}', 'https://example.com/a', 'Great Show' )
		);
	}

	public function test_render_decodes_title_entities(): void {
		$this->assertSame(
			'Rock & Roll: https://example.com/a',
			KeywordDmSettings::render( '{title}: {url}', 'https://example.com/a', 'Rock &amp; Roll' )
		);
	}

	public function test_render_with_missing_title_collapses_placeholder(): void {
		$this->assertSame(
			'Read here: https://example.com/a',
			KeywordDmSettings::render( 'Read "{title}" here: {url}', 'https://example.com/a', '' )
		);
		$this->assertSame(
			'https://example.com/a',
			KeywordDmSettings::render( '{title}: {url}', 'https://example.com/a' )
		);
		$this->assertStringNotContainsString( '{title}', KeywordDmSettings::render( 'Here you go {title}! {url}', 'https://example.com/a' ) );
	}

	public function test_render_appends_url_when_template_omits_it(): void {
		$this->assertSame(
			'Thanks for asking! https://example.com/a',
			KeywordDmSettings::render( 'Thanks for asking!', 'https://example.com/a' )
		);
	}
}
