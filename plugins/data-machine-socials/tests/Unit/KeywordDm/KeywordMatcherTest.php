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
			'apostrophe boundary'     => array( "link's" ),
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
			'prefix word'      => array( 'linkedin' ),
			'suffix word'      => array( 'blink' ),
			'embedded'         => array( 'unlinked' ),
			'plural'           => array( 'links' ),
			'digits attached'  => array( 'link2' ),
			'underscore'       => array( 'link_here' ),
			'stretched plural' => array( 'linkkkks' ),
			'stretched prefix' => array( 'linkkkkedin' ),
			'stretched suffix' => array( 'blinkkkk' ),
			'unrelated'        => array( 'love this!' ),
			'empty'            => array( '' ),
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

	/**
	 * @return array<string, array{0: string, 1: string, 2: ?string}>
	 */
	public static function provide_stretched_comments(): array {
		return array(
			'uppercase stretch' => array( 'IKTRRRRRR', 'IKTR', 'IKTR' ),
			'lowercase stretch' => array( 'iktrrr', 'IKTR', 'IKTR' ),
			'punctuation'       => array( 'IKTR!!!', 'IKTR', 'IKTR' ),
			'attached letter'   => array( 'IKTRS', 'IKTR', null ),
			'one extra letter'  => array( 'IKTRR', 'IKTR', null ),
			'whole word'        => array( 'rightttt', 'right', 'right' ),
			'double letter'     => array( 'freeeee', 'free', 'free' ),
			'missing double'    => array( 'fre', 'free', null ),
			'phrase'            => array( "I knowww that's righttttt", "I know that's right", "I know that's right" ),
			'unicode stretch'   => array( 'caféÉÉ', 'café', 'café' ),
		);
	}

	/**
	 * @dataProvider provide_stretched_comments
	 */
	public function test_stretched_letters( string $text, string $keyword, ?string $expected ): void {
		$this->assertSame( $expected, KeywordMatcher::match( $text, array( $keyword ) ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function provide_apostrophe_comments(): array {
		return array(
			'right curly'     => array( 'I know that’s right' ),
			'left curly'      => array( 'I know that‘s right' ),
			'modifier letter' => array( 'I know thatʼs right' ),
			'acute accent'    => array( 'I know that´s right' ),
			'backtick'        => array( 'I know that`s right' ),
			'omitted'         => array( 'I know thats right' ),
			'straight'        => array( "i know that's right!!" ),
		);
	}

	/**
	 * @dataProvider provide_apostrophe_comments
	 */
	public function test_apostrophes_are_optional( string $text ): void {
		$this->assertSame( "I know that's right", KeywordMatcher::match( $text, array( 'IKTR', "I know that's right" ) ) );
		$this->assertSame( 'I know thats right', KeywordMatcher::match( $text, array( 'I know thats right' ) ) );
	}

	public function test_apostrophe_can_split_a_doubled_letter(): void {
		$this->assertTrue( KeywordMatcher::matches( "ma'am", array( 'maam' ) ) );
		$this->assertTrue( KeywordMatcher::matches( 'maam', array( "ma'am" ) ) );
	}

	public function test_returns_trimmed_keyword_with_original_quotes(): void {
		$this->assertSame( 'I know that’s right', KeywordMatcher::match( "I know that's right", array( ' I know that’s right ' ) ) );
		$this->assertSame( '“link”', KeywordMatcher::match( '"link"', array( '“link”' ) ) );
		$this->assertSame( '"link"', KeywordMatcher::match( '“link”', array( '"link"' ) ) );
	}

	public function test_nfkc_normalizes_both_sides(): void {
		if ( ! class_exists( 'Normalizer' ) ) {
			$this->markTestSkipped( 'NFKC requires the Normalizer class.' );
		}

		$this->assertSame( 'LINK', KeywordMatcher::match( 'ＬＩＮＫ', array( 'LINK' ) ) );
		$this->assertSame( 'ＬＩＮＫ', KeywordMatcher::match( 'LINK', array( 'ＬＩＮＫ' ) ) );
	}

	public function test_normalize_accepts_csv_and_arrays(): void {
		$this->assertSame( array( 'LINK', 'info' ), KeywordMatcher::normalize( ' LINK, info ,, LINK' ) );
		$this->assertSame( array( 'LINK' ), KeywordMatcher::normalize( array( 'LINK', '' ) ) );
		$this->assertSame( array(), KeywordMatcher::normalize( 42 ) );
	}
}
