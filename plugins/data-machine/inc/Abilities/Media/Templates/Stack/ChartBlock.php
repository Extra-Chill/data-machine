<?php
/** Measured categorical charts with shared axes and a collision-aware label layout.
 *
 * @package DataMachine\Abilities\Media
 */
namespace DataMachine\Abilities\Media\Templates\Stack;

use DataMachine\Abilities\Media\GDRenderer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ChartBlock {
	public static function measure( GDRenderer $r, array $b, int $width, float $scale, bool $dark, callable $warn ): array {
		$labels = array_map( array( DataStyle::class, 'text' ), array_values( (array) ( $b['labels'] ?? array() ) ) );
		$kind   = $b['kind'] ?? 'bar';
		if ( ! in_array( $kind, array( 'bar', 'line' ), true ) ) {
			$warn( '', 'Chart kind must be bar or line.' );
			return array( 'height' => 0 );
		}
		$stacked = 'bar' === $kind && ! empty( $b['stacked'] );
		$series  = array();
		foreach ( (array) ( $b['series'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry['values'] ?? null ) ) {
				$warn( 'series', 'Chart series without values were ignored.' );
				continue;
			}
			$i        = count( $series );
			$series[] = array(
				'label'     => DataStyle::text( $entry['label'] ?? 'Series ' . ( $i + 1 ) ),
				'values'    => $entry['values'],
				'estimated' => (array) ( $entry['estimated'] ?? array() ),
				'color'     => is_string( $entry['color'] ?? null ) ? $entry['color'] : DataStyle::series_color( $i, $dark ),
			);
		}
		if ( ! $labels || ! $series ) {
			$warn( '', 'Chart requires labels and at least one series.' );
			return array( 'height' => 0 );
		}

		$min        = 0.0;
		$max        = 0.0;
		$has_values = false;
		$estimated  = false;
		$groups     = array();
		foreach ( $labels as $i => $label ) {
			$positive = 0.0;
			$negative = 0.0;
			$points   = array();
			foreach ( $series as $j => $entry ) {
				$raw   = $entry['values'][ $i ] ?? null;
				$value = DataStyle::number( is_array( $raw ) ? ( $raw['value'] ?? null ) : $raw );
				if ( null === $value ) {
					continue;
				}
				$has_values   = true;
				$estimate     = ! empty( $raw['estimated'] ) || ! empty( $entry['estimated'][ $i ] );
				$estimated    = $estimated || $estimate;
				$start        = ! $stacked ? 0.0 : ( $value < 0 ? $negative : $positive );
				$end          = $start + $value;
				$points[ $j ] = array(
					'value'     => $value,
					'start'     => $start,
					'end'       => $end,
					'estimated' => $estimate,
				);
				if ( $value < 0 ) {
					$negative += $value;
				} else {
					$positive += $value;
				}
				$min = min( $min, $end );
				$max = max( $max, $end );
			}
			$groups[] = compact( 'points', 'positive', 'negative' );
		}
		if ( ! $has_values ) {
			$warn( '', 'Chart has no finite values.' );
		}
		$range = $max - $min;
		if ( ! is_finite( $range ) || $range > 1e100 || ( $range > 0 && $range < 1e-100 ) ) {
			$warn( '', 'Chart values exceed the supported axis range.' );
			return array( 'height' => 0 );
		}

		$size       = max( 1, (int) round( (float) ( $b['size'] ?? 15 ) * $scale ) );
		$height     = max( 15 * $size, (int) round( (float) ( $b['height'] ?? 235 ) * $scale ) );
		$top        = 2 * $size;
		$bottom     = $height - ( $min < 0 ? 4 : 3 ) * $size;
		$decimals   = isset( $b['decimals'] ) ? (int) $b['decimals'] : null;
		$ticks      = self::ticks( $min, $max, 0 === $decimals ? 1.0 : 0.0 );
		$axis_min   = $ticks[0];
		$axis_max   = $ticks[ count( $ticks ) - 1 ];
		$project    = static fn( float $value ): int => $bottom - (int) round( ( $value - $axis_min ) / ( $axis_max - $axis_min ) * ( $bottom - $top ) );
		$format     = $b['format'] ?? 'number';
		$currency   = $b['currency'] ?? '$';
		$format_val = static fn( float $value ): string => DataStyle::format( $value, $format, $currency, $decimals );
		$axis       = array();
		$left       = 0;
		foreach ( $ticks as $tick ) {
			$text = $format_val( $tick );
			// Small values may round to identical default labels. Use significant digits in that case.
			if ( 0.0 !== $tick && $text === $format_val( 0.0 ) && ! isset( $b['decimals'] ) ) {
				$text = DataStyle::format( $tick, $format, $currency, 6 );
			}
			$text   = DataStyle::truncate( $r, $text, $size, 'body', intdiv( $width, 4 ) );
			$extent = $r->measure_text_width( $text, $size, 'body' );
			$left   = max( $left, $extent );
			$axis[] = array(
				'value' => $tick,
				'text'  => $text,
				'width' => $extent,
				'y'     => $project( $tick ),
			);
		}
		$left     = min( $width - 1, $left + $size );
		$right    = max( $left + 1, $width - max( 1, intdiv( $size, 2 ) ) );
		$slot     = ( $right - $left ) / count( $labels );
		$bar_slot = .74 * $slot / ( $stacked ? 1 : count( $series ) );
		$x_labels = array();
		$bars     = array();
		$points   = array();
		$values   = array();
		// Dates and other numbered labels read fine with some skipped, but not shortened.
		// Names are the reverse: each one identifies its own bar.
		$numbered  = array() === preg_grep( '/^\D*$/', $labels );
		$widest    = max( array_map( static fn( string $label ): int => $r->measure_text_width( $label, $size, 'body' ), $labels ) );
		$stride    = max( 1, (int) ceil( ( max( 2.2 * $size, $numbered ? $widest : 0 ) + .45 * $size ) / $slot ) );
		$label_end = -$size;
		$label_y   = $bottom + (int) ceil( ( $min < 0 ? 2.6 : 1.7 ) * $size );
		$wrap      = ! $numbered && ! empty( $b['wrap_labels'] ) && $stride <= 1 && $widest > $slot - .45 * $size;
		$x_size    = $wrap ? max( 1, (int) round( .9 * $size ) ) : $size;
		$height   += $wrap ? (int) ceil( 1.3 * $size ) : 0;
		foreach ( $groups as $i => $group ) {
			$center = $left + ( $i + .5 ) * $slot;
			if ( 0 === $i % $stride ) {
				$limit = (int) floor( min( $stride * $slot - .45 * $size, 2 * $center - 2, 2 * ( $width - $center ) - 2 ) );
				if ( $numbered ) {
					// Shift edge labels inward rather than cutting a date in half.
					$extent = $r->measure_text_width( $labels[ $i ], $size, 'body' );
					$x      = (int) round( max( 0, min( $center - $extent / 2, $width - $extent - 1 ) ) );
					if ( $extent < $width && $x >= $label_end + .45 * $size ) {
						$x_labels[] = array(
							'text'     => $labels[ $i ],
							'x'        => $x,
							'baseline' => $label_y,
						);
						$label_end  = $x + $extent;
					}
				} else {
					$lines = $wrap ? $r->wrap_text( $labels[ $i ], $x_size, 'body', max( 1, $limit ) ) : array( $labels[ $i ] );
					if ( count( $lines ) > 2 ) {
						$lines = array( $lines[0], implode( ' ', array_slice( $lines, 1 ) ) );
					}
					foreach ( $lines as $line => $text ) {
						$x_labels[] = self::label( $r, $text, $center, $label_y + (int) ceil( $line * 1.3 * $size ), $x_size, 'body', $limit );
					}
				}
			}
			foreach ( $group['points'] as $j => $point ) {
				$cx    = $stacked || 'line' === $kind ? $center : $center - .37 * $slot + ( $j + .5 ) * $bar_slot;
				$py    = $project( $point['end'] );
				$color = $series[ $j ]['color'];
				if ( 'bar' === $kind ) {
					$start  = $project( $point['start'] );
					$bars[] = $point + array(
						'x'      => $cx - .44 * $bar_slot,
						'y'      => min( $start, $py ),
						'width'  => .88 * $bar_slot,
						'height' => abs( $start - $py ),
						'color'  => $color,
					);
				} else {
					$points[ $j ][ $i ] = $point + array(
						'x'     => (int) round( $cx ),
						'y'     => $py,
						'color' => $color,
					);
				}
				if ( ! $stacked ) {
					$values[] = array(
						'text'   => $format_val( $point['value'] ),
						'center' => $cx,
						'y'      => $py,
						'below'  => $point['value'] < 0,
					);
				}
			}
			if ( $stacked && $group['points'] ) {
				$net      = $group['positive'] + $group['negative'];
				$negative = $group['positive'] <= 0 && $net < 0;
				$values[] = array(
					'text'   => $format_val( $net ),
					'center' => $center,
					'y'      => $project( $negative ? $group['negative'] : $group['positive'] ),
					'below'  => $negative,
				);
			}
		}
		// Label every value or none: a partly labeled chart hides its widest values, often the peaks.
		$value_size = $size;
		$value_slot = $stacked || 'line' === $kind || 1 === count( $series ) ? $slot : $bar_slot;
		$value_min  = (int) ceil( .7 * $size );
		$candidates = $values;
		do {
			$values = self::value_labels( $r, $candidates, $value_size, $width, $value_slot );
		} while ( null === $values && --$value_size >= $value_min );
		$values = $values ?? array();
		$legend = self::legend( $r, $series, $estimated, $width, $height, $size );
		return compact( 'bars', 'points', 'axis', 'left', 'right', 'x_labels', 'values', 'value_size', 'legend', 'size', 'x_size' ) + array(
			'height'      => $legend ? end( $legend )['baseline'] + (int) ceil( .45 * $size ) : $height,
			'plot_height' => $height,
			'color'       => $b['color'] ?? ( $dark ? 'text_inverse' : 'text_primary' ),
			'muted'       => $b['muted_color'] ?? ( $dark ? 'report_muted_dark' : 'text_muted' ),
			'rule'        => $b['rule_color'] ?? ( $dark ? 'report_rule_dark' : 'report_rule' ),
			'stripe'      => $dark ? array( 16, 24, 39 ) : array( 255, 255, 255 ),
			'stroke'      => max( 1, (int) round( 2 * $scale ) ),
			// Markers closer together than this would hide the line.
			'markers'     => $slot >= 12 * $scale,
		);
	}

	/** Generate up to six intervals at a rounded 1/2/2.5/5/10 step. */
	private static function ticks( float $min, float $max, float $minimum_step ): array {
		$max  = $min === $max ? 1.0 : $max;
		$span = ( $max - $min ) / 5;
		$unit = pow( 10, floor( log10( $span ) ) );
		$step = 10 * $unit;
		foreach ( array( 1, 2, 2.5, 5 ) as $factor ) {
			if ( $span <= $factor * $unit ) {
				$step = $factor * $unit;
				break;
			}
		}
		$step  = max( $minimum_step, $step );
		$ticks = array();
		for ( $i = (int) floor( $min / $step ), $last = (int) ceil( $max / $step ); $i <= $last; ++$i ) {
			$ticks[] = $i * $step;
		}
		return $ticks;
	}

	private static function label( GDRenderer $r, string $text, float $center, int $baseline, int $size, string $font, int $limit ): array {
		$text  = DataStyle::truncate( $r, $text, $size, $font, $limit );
		$width = $r->measure_text_width( $text, $size, $font );
		$x     = (int) round( $center - $width / 2 );
		return compact( 'text', 'width', 'x', 'baseline' );
	}

	/** Place all value labels at one size, or return null when any of them does not fit. */
	private static function value_labels( GDRenderer $r, array $values, int $size, int $width, float $slot ): ?array {
		$labels = array();
		foreach ( $values as $value ) {
			$center   = $value['center'];
			$baseline = $value['y'] + ( $value['below'] ? (int) ceil( 1.12 * $size ) : - (int) ceil( .43 * $size ) );
			$limit    = (int) floor( min( $slot - .15 * $size, 2 * $center - 2, 2 * ( $width - $center ) - 2 ) );
			if ( $r->measure_text_width( $value['text'], $size, 'heading' ) > $limit ) {
				return null;
			}
			$label = self::label( $r, $value['text'], $center, $baseline, $size, 'heading', $limit );
			foreach ( $labels as $other ) {
				if ( abs( $other['baseline'] - $baseline ) < 1.3 * $size && $other['x'] < $label['x'] + $label['width'] + 2 && $label['x'] < $other['x'] + $other['width'] + 2 ) {
					return null;
				}
			}
			$labels[] = $label;
		}
		return $labels;
	}

	private static function legend( GDRenderer $r, array $series, bool $estimated, int $width, int $height, int $size ): array {
		if ( $estimated ) {
			$series[] = array(
				'label' => 'Estimated',
				'color' => null,
			);
		}
		$x        = 0;
		$baseline = $height + $size;
		$legend   = array();
		foreach ( $series as $entry ) {
			$text = DataStyle::truncate( $r, $entry['label'], $size, 'body', $width - 2 * $size );
			if ( '' === $text ) {
				continue;
			}
			$extent = 2 * $size + $r->measure_text_width( $text, $size, 'body' );
			if ( $x + $extent > $width ) {
				$x         = 0;
				$baseline += 2 * $size;
			}
			$legend[] = compact( 'x', 'baseline', 'text' ) + array( 'color' => $entry['color'] );
			$x       += $extent + $size;
		}
		return $legend;
	}

	public static function draw( GDRenderer $r, DataStyle $style, array $b, int $x, int $y ): void {
		if ( ! isset( $b['axis'] ) ) {
			return;
		}
		$size  = $b['size'];
		$muted = $style->color( $r, $b['muted'] );
		$rule  = $style->color( $r, $b['rule'] );
		foreach ( $b['axis'] as $tick ) {
			$r->filled_rect( $x + $b['left'], $y + $tick['y'], $x + $b['right'] - 1, $y + $tick['y'], $rule );
			$r->draw_text( $tick['text'], $size, $x + $b['left'] - $size - $tick['width'], $y + $tick['y'] + intdiv( $size, 2 ), $muted, 'body' );
		}
		$r->supersample( $x, $y, $b['width'], $b['plot_height'], static function ( GDRenderer $layer, int $s ) use ( $style, $b ): void {
			self::draw_marks( $layer, $style, $b, $s );
		} );
		foreach ( $b['x_labels'] as $label ) {
			$r->draw_text( $label['text'], $b['x_size'], $x + $label['x'], $y + $label['baseline'], $muted, 'body' );
		}
		foreach ( $b['values'] as $label ) {
			$r->draw_text( $label['text'], $b['value_size'], $x + $label['x'], $y + $label['baseline'], $style->color( $r, $b['color'] ), 'heading' );
		}
		foreach ( $b['legend'] as $entry ) {
			$dim = max( 1, (int) round( .65 * $size ) );
			$r->supersample( $x + $entry['x'], $y + $entry['baseline'] - (int) round( .74 * $size ), $dim, $dim, static function ( GDRenderer $layer, int $s ) use ( $style, $entry, $dim, $b ): void {
				$color = $style->color( $layer, $entry['color'] ?? $b['muted'] );
				$end   = $dim * $s - 1;
				if ( null === $entry['color'] ) {
					$layer->filled_rect( 0, 0, $end, $end, $color );
					self::stripes( $layer, 0, 0, $end, $end, $layer->color( 'stripe', ...array_merge( $b['stripe'], array( 50 ) ) ), $s );
				} else {
					$layer->draw_rounded_rect( 0, 0, $end, $end, $color, $s * 2 );
				}
			} );
			$r->draw_text( $entry['text'], $size, $x + $entry['x'] + $size, $y + $entry['baseline'], $muted, 'body' );
		}
	}

	private static function draw_marks( GDRenderer $r, DataStyle $style, array $b, int $s ): void {
		$stripe = $r->color( 'stripe', ...array_merge( $b['stripe'], array( 50 ) ) );
		foreach ( $b['bars'] as $bar ) {
			$x1 = (int) round( $bar['x'] * $s );
			$x2 = (int) round( ( $bar['x'] + $bar['width'] ) * $s ) - 1;
			$y1 = $bar['y'] * $s;
			$y2 = ( $bar['y'] + $bar['height'] ) * $s - 1;
			if ( $x2 >= $x1 && $y2 >= $y1 ) {
				$r->filled_rect( $x1, $y1, $x2, $y2, $style->color( $r, $bar['color'] ) );
				if ( $bar['estimated'] ) {
					self::stripes( $r, $x1, $y1, $x2, $y2, $stripe, $s );
				}
			}
		}
		foreach ( $b['points'] as $series ) {
			foreach ( $series as $i => $point ) {
				$previous = $series[ $i - 1 ] ?? null;
				if ( $previous ) {
					$r->draw_line( $previous['x'] * $s, $previous['y'] * $s, $point['x'] * $s, $point['y'] * $s, $style->color( $r, $point['color'] ), $b['stroke'] * $s );
				}
			}
			foreach ( $series as $i => $point ) {
				if ( ! $b['markers'] && ! $point['estimated'] && ( isset( $series[ $i - 1 ] ) || isset( $series[ $i + 1 ] ) ) ) {
					continue;
				}
				$x = $point['x'] * $s;
				$y = $point['y'] * $s;
				$d = ( $b['stroke'] + ( $point['estimated'] ? 3 : 1 ) ) * $s;
				$r->draw_point( $x, $y, $style->color( $r, $point['color'] ), $d );
				if ( $point['estimated'] ) {
					for ( $offset = -$d; $offset <= $d; $offset += 3 * $s ) {
						$half = (int) floor( sqrt( $d ** 2 - $offset ** 2 ) / sqrt( 2 ) );
						$mid  = (int) round( $offset / sqrt( 2 ) );
						$r->draw_line( $x + $mid - $half, $y + $mid + $half, $x + $mid + $half, $y + $mid - $half, $stripe, $s );
					}
				}
			}
		}
	}

	private static function stripes( GDRenderer $r, int $x1, int $y1, int $x2, int $y2, int $color, int $s ): void {
		$r->with_clip( $x1, $y1, $x2, $y2, static function () use ( $r, $x1, $y1, $x2, $y2, $color, $s ): void {
			$height = $y2 - $y1;
			for ( $x = $x1 - $height; $x <= $x2; $x += 6 * $s ) {
				$r->draw_line( $x, $y2, $x + $height, $y1, $color, 2 * $s );
			}
		} );
	}
}
