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

	public function test_defaults_use_link_keyword_and_public_reply_off(): void {
		$defaults = KeywordDmSettings::get_defaults();

		$this->assertSame( array( 'LINK' ), $defaults['keywords'] );
		$this->assertFalse( $defaults['public_reply'] );
		$this->assertFalse( $defaults['poll_enabled'] );
		$this->assertStringContainsString( '{url}', $defaults['template'] );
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
		$this->assertSame( KeywordDmSettings::DEFAULT_TEMPLATE, $saved['template'] );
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
		$this->assertSame( array( 'LINK' ), KeywordDmSettings::resolve( $post_id )['keywords'] );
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
