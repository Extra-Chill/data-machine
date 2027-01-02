<?php
/** Proportional stacked share bar.
 *
 * @package DataMachine\Abilities\Media
 */
namespace DataMachine\Abilities\Media\Templates\Stack;

use DataMachine\Abilities\Media\GDRenderer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ShareBarBlock {
	/** The table uses the same normalized values and colors as the bar. */
	public static function segments( array $source, bool $dark, callable $warn ): array {
		$segments = array();
		foreach ( $source as $i => $segment ) {
			$value = DataStyle::number( $segment['value'] ?? null );
			if ( null === $value || $value < 0 ) {
				$warn( 'segments.' . $i, 'Share segments require a nonnegative number; ignored.' );
				continue;
			}
			$segments[] = array(
				'label' => DataStyle::text( $segment['label'] ?? '' ),
				'value' => $value,
				'color' => is_string( $segment['color'] ?? null ) ? $segment['color'] : DataStyle::series_color( count( $segments ), $dark ),
			);
		}
		return $segments;
	}

	public static function measure( GDRenderer $renderer, array $b, int $width, float $scale, bool $dark, callable $warn ): array {
		unset( $renderer ); // This block has no text to measure.
		$segments = self::segments( (array) ( $b['segments'] ?? array() ), $dark, $warn );
		$total    = array_sum( array_column( $segments, 'value' ) );
		$offset   = 0.0;
		foreach ( $segments as &$segment ) {
			$segment['share'] = $total > 0 ? $segment['value'] / $total : 0.0;
			$segment['from']  = $offset;
			$offset          += $segment['share'] * $width;
			$segment['to']    = min( $width, $offset );
		}
		unset( $segment );
		if ( ! is_finite( $total ) ) {
			$warn( '', 'Share total exceeds the supported numeric range.' );
		}
		return array(
			'height'   => max( 1, (int) round( (float) ( $b['height'] ?? 18 ) * $scale ) ),
			'track'    => $b['track_color'] ?? ( $dark ? 'report_rule_dark' : 'report_rule' ),
			'total'    => $total,
			'segments' => $segments,
		);
	}

	public static function draw( GDRenderer $r, DataStyle $style, array $box, int $x, int $y ): void {
		$r->supersample(
			$x,
			$y,
			$box['width'],
			$box['height'],
			static function ( GDRenderer $layer, int $scale ) use ( $box, $style ): void {
				$width  = $layer->get_width();
				$height = $layer->get_height();
				$radius = intdiv( $height, 2 );
				$layer->draw_rounded_rect( 0, 0, $width - 1, $height - 1, $style->color( $layer, $box['track'] ), $radius );
				foreach ( $box['segments'] as $segment ) {
					$from = (int) round( $segment['from'] * $scale );
					$to   = (int) round( $segment['to'] * $scale );
					$layer->with_clip( $from, 0, $to - 1, $height - 1, static function () use ( $layer, $width, $height, $style, $segment, $radius ): void {
						$layer->draw_rounded_rect( 0, 0, $width - 1, $height - 1, $style->color( $layer, $segment['color'] ), $radius );
					} );
				}
			}
		);
	}
}
