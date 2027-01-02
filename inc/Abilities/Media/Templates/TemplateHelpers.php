<?php
/**
 * Small shared image-template primitives.
 *
 * @package DataMachine\Abilities\Media
 */
namespace DataMachine\Abilities\Media\Templates;

use DataMachine\Abilities\Media\GDRenderer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TemplateHelpers {
	/**
	 * Resolve a provider-owned temporary QR file; caller deletes it after drawing.
	 *
	 * The optional logo (attachment ID or URL) is opaque to Data Machine and is
	 * passed through untouched as the filter's 4th argument (null when unset).
	 *
	 * @param string          $url  QR payload.
	 * @param int             $size QR pixel size.
	 * @param string|int|null $logo Optional opaque center-logo value for the provider.
	 */
	public static function qr_image_path( string $url, int $size, string|int|null $logo = null ): ?string {
		if ( '' === $url ) {
			return null;
		}
		// phpcs:ignore WordPress.NamingConventions.ValidHookName
		$path = apply_filters( 'datamachine/image_generation/qr_image_path', null, $url, $size, self::qr_logo( $logo ) );
		return is_string( $path ) && is_readable( $path ) ? $path : null;
	}

	/**
	 * Normalize an optional QR logo input: integers and non-empty strings pass
	 * through unchanged (trimmed); anything else becomes null.
	 *
	 * @param mixed $logo Raw template input.
	 */
	public static function qr_logo( mixed $logo ): string|int|null {
		if ( is_int( $logo ) ) {
			return $logo;
		}
		if ( is_string( $logo ) && '' !== trim( $logo ) ) {
			return trim( $logo );
		}
		return null;
	}

	/** Shrink until every word (or the whole unwrapped line) fits the width. */
	public static function fit_text( GDRenderer $r, string $text, int $size, string $font, int $width, bool $wrap = true, int $minimum = 1 ): int {
		$parts = $wrap ? preg_split( '/\s+/', trim( $text ) ) : array( $text );
		while ( $size > $minimum ) {
			$widest = 0;
			foreach ( (array) $parts as $part ) {
				$widest = max( $widest, $r->measure_text_width( (string) $part, $size, $font ) );
			}
			if ( $widest <= $width ) {
				break;
			}
			--$size;
		}
		return $size;
	}
}
