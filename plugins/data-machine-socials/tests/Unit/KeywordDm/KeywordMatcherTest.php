<?php
/**
 * KeywordMatcher tests.
 *
 * @package DataMachineSocials\Tests\Unit\KeywordDm
 */

namespace DataMachineSocials\Tests\Unit\KeywordDm;

use DataMachineSocials\KeywordDm\KeywordMatcher;
use WP_UnitTestCase;

class KeywordMatcherTest extends WP_UnitTestCase {

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_matching_comments(): array {
		return array(
			'whole comment uppercase' => array( 'LINK' ),
			'whole comment lowercase' => array( 'link' ),
			'mixed case'              => array( 'LiNk' ),
			'trailing punctuation'    => array( 'LINK!' ),
			'surrounding whitespace'  => array( '  link  ' ),
			'standalone word'         => array( 'send me the link' ),
			'word with punctuation'   => array( 'Link, please!!' ),
			'emoji after'             => array( 'link 🙏' ),
			'quoted'                  => array( '"link"' ),
			'hashtag style'           => array( '#link' ),
			'multi line'              => array( "wow\nLINK" ),
		);
	}

	/**
	 * @dataProvider provide_matching_comments
	 */
	public function test_matches_keyword( string $text ): void {
		$this->assertTrue( KeywordMatcher::matches( $text, array( 'LINK' ) ), $text );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_non_matching_comments(): array {
		return array(
			'prefix word'     => array( 'linkedin' ),
			'suffix word'     => array( 'blink' ),
			'embedded'        => array( 'unlinked' ),
			'plural'          => array( 'links' ),
			'digits attached' => array( 'link2' ),
			'underscore'      => array( 'link_here' ),
			'unrelated'       => array( 'love this!' ),
			'empty'           => array( '' ),
		);
	}

	/**
	 * @dataProvider provide_non_matching_comments
	 */
	public function test_does_not_match( string $text ): void {
		$this->assertFalse( KeywordMatcher::matches( $text, array( 'LINK' ) ), $text );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_emoji_matching_comments(): array {
		return array(
			'emoji alone'              => array( '🥶' ),
			'emoji repeated'           => array( '🥶🥶🥶' ),
			'emoji after text'         => array( 'so cold 🥶' ),
			'emoji variation selector' => array( "🥶\u{FE0F}" ),
		);
	}

	/**
	 * @dataProvider provide_emoji_matching_comments
	 */
	public function test_emoji_keyword_matches( string $text ): void {
		$this->assertSame( '🥶', KeywordMatcher::match( $text, array( '🥶' ) ), $text );
	}

	public function test_emoji_keyword_does_not_match_other_emoji(): void {
		$this->assertFalse( KeywordMatcher::matches( '😎', array( '🥶' ) ) );
		$this->assertFalse( KeywordMatcher::matches( 'cold', array( '🥶' ) ) );
	}

	public function test_mixed_emoji_and_text_keywords_match_either(): void {
		$keywords = array( '🥶', 'LINK' );

		$this->assertSame( '🥶', KeywordMatcher::match( 'brr 🥶', $keywords ) );
		$this->assertSame( 'LINK', KeywordMatcher::match( 'link please', $keywords ) );
		$this->assertNull( KeywordMatcher::match( '😎 nice', $keywords ) );
	}

	public function test_variation_selector_on_keyword_is_ignored(): void {
		$this->assertTrue( KeywordMatcher::matches( '❤', array( "❤\u{FE0F}" ) ) );
		$this->assertTrue( KeywordMatcher::matches( "❤\u{FE0F}", array( '❤' ) ) );
	}

	public function test_normalize_keeps_emoji_intact(): void {
		$this->assertSame( array( '🥶', 'LINK' ), KeywordMatcher::normalize( '🥶, LINK' ) );
		$this->assertSame( array( '🥶' ), KeywordMatcher::normalize( array( ' 🥶 ' ) ) );
	}

	public function test_returns_first_configured_keyword_matched(): void {
		$this->assertSame( 'info', KeywordMatcher::match( 'more INFO please', array( 'LINK', 'info' ) ) );
		$this->assertNull( KeywordMatcher::match( 'link', array() ) );
	}

	public function test_multi_word_keyword_matches_with_flexible_whitespace(): void {
		$this->assertTrue( KeywordMatcher::matches( 'can I READ   MORE?', array( 'read more' ) ) );
		$this->assertFalse( KeywordMatcher::matches( 'reading more', array( 'read more' ) ) );
	}

	public function test_normalize_accepts_csv_and_arrays(): void {
		$this->assertSame( array( 'LINK', 'info' ), KeywordMatcher::normalize( ' LINK, info ,, LINK' ) );
		$this->assertSame( array( 'LINK' ), KeywordMatcher::normalize( array( 'LINK', '' ) ) );
		$this->assertSame( array(), KeywordMatcher::normalize( 42 ) );
	}
}
