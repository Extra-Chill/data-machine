<?php
/** Shared formatting and visual defaults for stack data blocks.
 *
 * @package DataMachine\Abilities\Media
 */
namespace DataMachine\Abilities\Media\Templates\Stack;

use DataMachine\Abilities\Media\GDRenderer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DataStyle {
	public function __construct( private array $colors ) {}

	public function hex( string $value ): string {
		$hex = ltrim( $this->colors[ $value ] ?? $value, '#' );
		if ( preg_match( '/^[a-f0-9]{3}$/i', $hex ) ) {
			return $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		return preg_match( '/^[a-f0-9]{6}$/i', $hex ) ? $hex : 'ffffff';
	}

	public function color( GDRenderer $r, string $value ): int {
		$hex = $this->hex( $value );
		return $r->color_hex( $hex, $hex );
	}

	public function is_dark( string $background ): bool {
		$hex = $this->hex( $background );
		return .2126 * hexdec( substr( $hex, 0, 2 ) ) + .7152 * hexdec( substr( $hex, 2, 2 ) ) + .0722 * hexdec( substr( $hex, 4, 2 ) ) < 140;
	}

	public static function series_color( int $index, bool $dark ): string {
		$palette = $dark ? array( '#78A7FF', '#58DEC1', '#FFBB75', '#D3AEFF', '#FF9CB3' ) : array( '#3267C3', '#007F71', '#AD521B', '#8149AC', '#AC4361' );
		return $palette[ $index % count( $palette ) ];
	}

	public static function text( mixed $value ): string {
		return is_scalar( $value ) ? trim( str_replace( array( "\n", "\r", "\t" ), ' ', (string) $value ) ) : '';
	}

	public static function number( mixed $value ): ?float {
		return is_numeric( $value ) && is_finite( (float) $value ) ? (float) $value : null;
	}

	public static function format( ?float $value, string $format, string $currency = '$', ?int $decimals = null ): string {
		if ( null === $value || ! is_finite( $value ) ) {
			return '—';
		}
		$sign   = $value < 0 ? '−' : '';
		$value  = abs( $value );
		$suffix = '';
		$prefix = in_array( $format, array( 'compact', 'currency' ), true ) ? $currency : '';
		if ( 'percent' === $format ) {
			$value *= 100;
			$suffix = '%';
		} elseif ( 'compact' === $format ) {
			foreach ( array(
				't' => 1e12,
				'b' => 1e9,
				'm' => 1e6,
				'k' => 1e3,
			) as $unit => $divisor ) {
				if ( $value >= $divisor ) {
					$value /= $divisor;
					$suffix = $unit;
					break;
				}
			}
		}
		$digits = max( 0, min( 10, $decimals ?? ( 'currency' === $format ? 2 : ( 'number' === $format ? 2 : 1 ) ) ) );
		$text   = number_format( $value, $digits, '.', ',' );
		if ( null === $decimals && 'currency' !== $format && $digits > 0 ) {
			$text = rtrim( rtrim( $text, '0' ), '.' );
		}
		return $sign . $prefix . $text . $suffix;
	}

	/** Fit single-line labels. Binary search avoids measuring every prefix. */
	public static function truncate( GDRenderer $r, string $text, int $size, string $font, int $width ): string {
		if ( $width < 1 || $r->measure_text_width( '…', $size, $font ) > $width ) {
			return '';
		}
		if ( $r->measure_text_width( $text, $size, $font ) <= $width ) {
			return $text;
		}
		$low  = 0;
		$high = mb_strlen( $text );
		while ( $low < $high ) {
			$mid = intdiv( $low + $high + 1, 2 );
			if ( $r->measure_text_width( rtrim( mb_substr( $text, 0, $mid ) ) . '…', $size, $font ) <= $width ) {
				$low = $mid;
			} else {
				$high = $mid - 1;
			}
		}
		return rtrim( mb_substr( $text, 0, $low ) ) . '…';
	}
}
