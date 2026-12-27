<?php
/**
 * Keyword matcher for comment-to-DM automation.
 *
 * A comment matches a keyword when the keyword is the whole comment or a
 * standalone word inside it, compared case-insensitively. Punctuation and
 * emoji around the word are ignored; letters/digits glued to the keyword are
 * not (`link!` and `send me the link` match, `linkedin` and `blink` do not).
 *
 * Both sides use NFKC when available, fold typographic quotes and apostrophes,
 * and ignore emoji variation selectors (U+FE0E/U+FE0F). Apostrophes between
 * letters are optional, and runs of three or more identical letters can match
 * a shorter run (`IKTRRR` matches `IKTR`). Whitespace in phrases is flexible.
 * Emoji keywords work too (`🥶` matches `🥶🥶🥶`, and `❤️` matches `❤`).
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
		$text = trim( self::normalize_for_match( $text ) );
		if ( '' === $text ) {
			return null;
		}

		foreach ( $keywords as $keyword ) {
			$keyword = trim( (string) $keyword );
			$needle  = trim( self::normalize_for_match( $keyword ) );
			if ( '' === $needle ) {
				continue;
			}

			$pattern = self::keyword_pattern( $needle );

			if ( preg_match( '/(?<![\p{L}\p{N}_])' . $pattern . '(?![\p{L}\p{N}_])/iu', $text ) ) {
				return $keyword;
			}
		}

		return null;
	}

	/**
	 * Normalize both sides without removing apostrophe boundaries in comments.
	 *
	 * @param string $value Raw text.
	 */
	private static function normalize_for_match( string $value ): string {
		$quotes = array(
			'’' => "'",
			'‘' => "'",
			'ʼ' => "'",
			'´' => "'",
			'`' => "'",
			'“' => '"',
			'”' => '"',
		);

		// Fold before NFKC so the acute accent does not become a space plus a combining mark.
		$value = strtr( $value, $quotes );
		if ( class_exists( 'Normalizer' ) ) {
			$normalized = \Normalizer::normalize( $value, \Normalizer::FORM_KC );
			if ( false !== $normalized ) {
				$value = strtr( $normalized, $quotes );
			}
		}

		return str_replace( array( "\u{FE0E}", "\u{FE0F}" ), '', $value );
	}

	/**
	 * Build a regex fragment from letter runs, whitespace, and literal characters.
	 *
	 * @param string $needle Normalized keyword.
	 */
	private static function keyword_pattern( string $needle ): string {
		// Make contractions flexible without dropping literal quotes at keyword edges.
		$needle = preg_replace( "/(?<=\\p{L})'(?=\\p{L})/u", '', $needle ) ?? $needle;
		if ( false === preg_match_all( '/(\p{L})\1*|\s+|./ius', $needle, $tokens, PREG_SET_ORDER ) ) {
			return preg_quote( $needle, '/' );
		}

		$pattern         = '';
		$previous_letter = false;
		foreach ( $tokens as $token ) {
			$is_letter = isset( $token[1] );
			if ( $is_letter ) {
				if ( $previous_letter ) {
					$pattern .= "'?";
				}

				$letter = preg_quote( $token[1], '/' );
				$length = mb_strlen( $token[0], 'UTF-8' );
				// Keep the exact count (and allow ma'am), or accept a contiguous stretch.
				$exact    = implode( "'?", array_fill( 0, $length, $letter ) );
				$pattern .= '(?:' . $letter . '{3,}+|' . $exact . ')';
			} else {
				$pattern .= preg_match( '/^\s/u', $token[0] ) ? '\s+' : preg_quote( $token[0], '/' );
			}
			$previous_letter = $is_letter;
		}

		return $pattern;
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
