<?php
/**
 * Block Sanitizer
 *
 * Shared sanitization for block content editing abilities.
 * Single source of truth for how blocks get sanitized before saving.
 *
 * @package DataMachine\Abilities\Content
 * @since 0.28.0
 */

namespace DataMachine\Abilities\Content;

defined( 'ABSPATH' ) || exit;

class BlockSanitizer {

	/**
	 * Sanitize all block innerHTML/innerContent and serialize.
	 *
	 * Recursively sanitizes innerHTML, innerContent strings, and innerBlocks
	 * using wp_kses_post before serializing back to block markup.
	 *
	 * @param array $blocks Parsed blocks array from parse_blocks().
	 * @return string Serialized block content.
	 */
	public static function sanitizeAndSerialize( array $blocks ): string {
		return serialize_blocks( self::sanitizeBlocks( $blocks ) );
	}

	/**
	 * Sanitize model-authored content in its stored format.
	 *
	 * Core only filters post content for users without `unfiltered_html`. That
	 * right covers markup a person wrote, not text a model produced while
	 * acting for them, so model content is always reduced to post HTML.
	 *
	 * @param string $content       Content in stored format.
	 * @param string $stored_format Stored format slug.
	 * @return string Sanitized content.
	 */
	public static function sanitizeModelContent( string $content, string $stored_format ): string {
		if ( 'html' === $stored_format ) {
			return wp_kses_post( $content );
		}

		// Removing markup can join the text around it, so repeat until stable.
		for ( $pass = 0; $pass < 5; $pass++ ) {
			$sanitized = 'blocks' === $stored_format
				? serialize_blocks( self::sanitizeBlocks( self::sanitizeBlockAttributes( parse_blocks( $content ) ) ) )
				: self::sanitizeEmbeddedHtml( $content );
			if ( $sanitized === $content ) {
				return $content;
			}
			$content = $sanitized;
		}

		return wp_kses_post( $content );
	}

	/**
	 * Sanitize the HTML embedded in a text format such as markdown.
	 *
	 * Only tags and comments are filtered: running kses over the whole text
	 * would encode blockquote markers and ampersands.
	 */
	private static function sanitizeEmbeddedHtml( string $content ): string {
		$sanitized = preg_replace_callback(
			'~<!--.*?(?:-->|$)|<(?=[a-z/!?])[^>]*(?:>|$)~is',
			static function ( array $matches ): string {
				// Markdown autolinks are not HTML tags.
				if ( preg_match( '~^<(?:https?://|mailto:)[^\s<>"\']+>$~i', $matches[0] ) ) {
					return $matches[0];
				}
				return wp_kses_post( $matches[0] );
			},
			$content
		);

		return is_string( $sanitized ) ? $sanitized : wp_kses_post( $content );
	}

	/**
	 * Sanitize HTML held in block attributes, recursively.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array Blocks with sanitized attributes.
	 */
	private static function sanitizeBlockAttributes( array $blocks ): array {
		foreach ( $blocks as $index => $block ) {
			if ( ! empty( $block['attrs'] ) && is_array( $block['attrs'] ) ) {
				$blocks[ $index ]['attrs'] = self::sanitizeAttributeValue( $block['attrs'] );
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$blocks[ $index ]['innerBlocks'] = self::sanitizeBlockAttributes( $block['innerBlocks'] );
			}
		}

		return $blocks;
	}

	/**
	 * Sanitize one attribute value. Strings without markup are left as they
	 * are, so URLs and plain text keep their ampersands.
	 *
	 * @param mixed $value Attribute value.
	 * @return mixed
	 */
	private static function sanitizeAttributeValue( $value ) {
		if ( is_array( $value ) ) {
			$clean = array();
			foreach ( $value as $key => $item ) {
				$clean[ self::sanitizeAttributeValue( $key ) ] = self::sanitizeAttributeValue( $item );
			}
			return $clean;
		}

		return is_string( $value ) && str_contains( $value, '<' ) ? wp_kses_post( $value ) : $value;
	}

	/**
	 * Recursively sanitize an array of blocks.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array Sanitized blocks.
	 */
	public static function sanitizeBlocks( array $blocks ): array {
		return array_map( array( self::class, 'sanitizeBlock' ), $blocks );
	}

	/**
	 * Sanitize a single block and its children.
	 *
	 * @param array $block Single parsed block.
	 * @return array Sanitized block.
	 */
	private static function sanitizeBlock( array $block ): array {
		if ( isset( $block['innerHTML'] ) && '' !== $block['innerHTML'] ) {
			$block['innerHTML'] = wp_kses_post( $block['innerHTML'] );
		}

		if ( ! empty( $block['innerContent'] ) ) {
			$block['innerContent'] = array_map(
				function ( $content ) {
					if ( is_string( $content ) && '' !== $content ) {
						return wp_kses_post( $content );
					}
					return $content; // null entries represent inner block positions.
				},
				$block['innerContent']
			);
		}

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			$block['innerBlocks'] = self::sanitizeBlocks( $block['innerBlocks'] );
		}

		return $block;
	}
}
