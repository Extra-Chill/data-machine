<?php
/**
 * Keyword matcher for comment-to-DM automation.
 *
 * A comment matches a keyword when the keyword is the whole comment or a
 * standalone word inside it, compared case-insensitively. Punctuation and
 * emoji around the word are ignored; letters/digits glued to the keyword are
 * not (`link!` and `send me the link` match, `linkedin` and `blink` do not).
 *
 * Emoji keywords work the same way (`🥶` matches `🥶🥶🥶` and `so cold 🥶`).
 * Emoji variation selectors (U+FE0E/U+FE0F) are ignored on both sides, so
 * `❤️` and `❤` are treated as the same keyword.
 *
 * @package    DataMachineSocials
 * @subpackage KeywordDm
 */

namespace DataMachineSocials\KeywordDm;

defined( 'ABSPATH' ) || exit;

final class KeywordMatcher {

	/**
	 * Return the first configured keyword found in the comment, or null.
	 *
	 * @param string   $text     Comment text.
	 * @param string[] $keywords Configured keywords (single words or phrases).
	 * @return string|null Matched keyword as configured.
	 */
	public static function match( string $text, array $keywords ): ?string {
		$text = trim( self::strip_variation_selectors( $text ) );
		if ( '' === $text ) {
			return null;
		}

		foreach ( $keywords as $keyword ) {
			$keyword = trim( (string) $keyword );
			$needle  = trim( self::strip_variation_selectors( $keyword ) );
			if ( '' === $needle ) {
				continue;
			}

			// Collapse whitespace inside multi-word keywords so "read  more" still matches.
			$parts   = preg_split( '/\s+/u', $needle );
			$parts   = false === $parts ? array( $needle ) : $parts;
			$pattern = implode( '\s+', array_map( static fn( string $part ): string => preg_quote( $part, '/' ), $parts ) );

			if ( preg_match( '/(?<![\p{L}\p{N}_])' . $pattern . '(?![\p{L}\p{N}_])/iu', $text ) ) {
				return $keyword;
			}
		}

		return null;
	}

	/**
	 * Remove emoji variation selectors (text/emoji presentation hints).
	 *
	 * @param string $value Raw text.
	 */
	private static function strip_variation_selectors( string $value ): string {
		return str_replace( array( "\u{FE0E}", "\u{FE0F}" ), '', $value );
	}

	/**
	 * Whether the comment matches any configured keyword.
	 *
	 * @param string   $text     Comment text.
	 * @param string[] $keywords Configured keywords.
	 */
	public static function matches( string $text, array $keywords ): bool {
		return null !== self::match( $text, $keywords );
	}

	/**
	 * Normalize keyword input (array or comma-separated string) to a clean list.
	 *
	 * @param mixed $keywords Raw keywords.
	 * @return string[]
	 */
	public static function normalize( $keywords ): array {
		if ( is_string( $keywords ) ) {
			$keywords = explode( ',', $keywords );
		}
		if ( ! is_array( $keywords ) ) {
			return array();
		}

		$clean = array();
		foreach ( $keywords as $keyword ) {
			$keyword = trim( sanitize_text_field( (string) $keyword ) );
			if ( '' !== $keyword ) {
				$clean[] = $keyword;
			}
		}

		return array_values( array_unique( $clean ) );
	}
}
