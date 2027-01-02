<?php
/** Measured, aligned table with numeric aggregates and optional share data.
 *
 * @package DataMachine\Abilities\Media
 */
namespace DataMachine\Abilities\Media\Templates\Stack;

use DataMachine\Abilities\Media\GDRenderer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TableBlock {
	public static function measure( GDRenderer $r, array $b, int $width, float $scale, bool $dark, callable $warn ): array {
		$columns = array_values( array_filter( (array) ( $b['columns'] ?? array() ), 'is_array' ) );
		$rows    = array_values( array_filter( (array) ( $b['rows'] ?? array() ), 'is_array' ) );
		if ( isset( $b['segments'] ) ) {
			$rows = ShareBarBlock::segments( (array) $b['segments'], $dark, $warn );
		}
		if ( ! $columns ) {
			$warn( '', 'Table requires columns.' );
			return array( 'height' => 0 );
		}
		$size       = max( 1, (int) round( (float) ( $b['size'] ?? 18 ) * $scale ) );
		$row_height = max( (int) ceil( $size * 1.65 ), (int) round( (float) ( $b['row_height'] ?? 36 ) * $scale ) );
		$gap        = min( (int) round( 12 * $scale ), intdiv( $width, 2 * count( $columns ) ) );
		$space      = $width - ( count( $columns ) - 1 ) * $gap;
		$weights    = array_map( static fn( $col ) => max( .01, min( 100, DataStyle::number( $col['weight'] ?? 1 ) ?? 1 ) ), $columns );
		$weight     = array_sum( $weights );
		$offset     = 0.0;
		$totals     = array();
		$dot        = max( 1, (int) round( 4 * $scale ) );
		$with_dots  = (bool) array_filter( array_column( $rows, 'color' ), 'is_string' );
		foreach ( $columns as $i => &$col ) {
			$col['x']            = (int) round( $offset ) + $i * $gap;
			$end                 = $offset + $space * $weights[ $i ] / $weight;
			$col['width']        = (int) round( $end ) - (int) round( $offset );
			$offset              = $end;
			$key                 = DataStyle::text( $col['key'] ?? $i );
			$source              = DataStyle::text( $col['share_of'] ?? $key );
			$values              = array_filter( array_map( static fn( $row ) => DataStyle::number( $row[ $source ] ?? null ), $rows ), static fn( $value ) => null !== $value );
			$totals[ $source ] ??= array_sum( $values );
			$col['key']          = $key;
			$col['source']       = $source;
			$col['numeric']      = isset( $col['share_of'] ) || isset( $col['format'] ) || (bool) $values;
			$col['format']       = isset( $col['share_of'] ) ? 'percent' : ( $col['format'] ?? $b['format'] ?? 'number' );
			if ( ! is_finite( $totals[ $source ] ) ) {
				$warn( 'columns.' . $i, 'Table total exceeds the supported numeric range.' );
			}
		}
		unset( $col );

		$lines = array();
		$kinds = array_merge( array( 'header' ), array_fill( 0, count( $rows ), 'body' ), empty( $b['total'] ) ? array() : array( 'total' ) );
		foreach ( $kinds as $line => $kind ) {
			$row       = $rows[ $line - 1 ] ?? array();
			$cells     = array();
			$dot_color = 'body' === $kind && is_string( $row['color'] ?? null ) ? $row['color'] : null;
			foreach ( $columns as $i => $col ) {
				$key     = $col['key'];
				$raw     = $row[ $key ] ?? null;
				$numeric = $col['numeric'];
				$font    = 'body' !== $kind || ! empty( $col['bold'] ) || (string) ( $b['bold_column'] ?? '' ) === $key ? 'heading' : 'body';
				$total   = $totals[ $col['source'] ];
				$value   = null;
				if ( 'header' === $kind ) {
					$text = DataStyle::text( $col['label'] ?? $key );
				} elseif ( 'total' === $kind && 0 === $i ) {
					$text    = is_string( $b['total'] ) ? $b['total'] : 'Total';
					$numeric = false;
				} elseif ( isset( $col['share_of'] ) ) {
					$part  = 'total' === $kind ? $total : DataStyle::number( $row[ $col['source'] ] ?? null );
					$value = is_finite( $total ) && 0.0 !== (float) $total && null !== $part ? $part / $total : null;
					$text  = DataStyle::format( $value, 'percent', '$', isset( $col['decimals'] ) ? (int) $col['decimals'] : null );
				} elseif ( $numeric ) {
					$value = 'total' === $kind ? $total : DataStyle::number( $raw );
					$text  = DataStyle::format( $value, $col['format'], $col['currency'] ?? $b['currency'] ?? '$', isset( $col['decimals'] ) ? (int) $col['decimals'] : null );
				} else {
					$text = DataStyle::text( $raw ?? '—' );
				}
				$indent     = 0 === $i && $with_dots && 'body' === $kind ? min( $col['width'], $dot * 4 ) : 0;
				$cell_width = max( 0, $col['width'] - $indent - 2 );
				$text       = DataStyle::truncate( $r, $text, $size, $font, $cell_width );
				$free       = $cell_width - $r->measure_text_width( $text, $size, $font );
				$x          = $col['x'] + $indent + 1 + match ( $col['align'] ?? ( $numeric && $i > 0 ? 'right' : 'left' ) ) {
					'right' => $free,
					'center' => intdiv( $free, 2 ),
					default => 0,
				};
				$cells[] = compact( 'x', 'text', 'font', 'value' );
			}
			$lines[] = array(
				'kind'  => $kind,
				'cells' => $cells,
				'dot'   => $dot_color,
			);
		}

		return array(
			'height'     => count( $lines ) * $row_height,
			'row_height' => $row_height,
			'rows'       => $lines,
			'totals'     => $totals,
			'size'       => $size,
			'dot_radius' => $dot,
			'color'      => $b['color'] ?? ( $dark ? 'text_inverse' : 'text_primary' ),
			'muted'      => $b['muted_color'] ?? ( $dark ? 'report_muted_dark' : 'text_muted' ),
			'rule'       => $b['rule_color'] ?? ( $dark ? 'report_rule_dark' : 'report_rule' ),
		);
	}

	public static function draw( GDRenderer $r, DataStyle $style, array $box, int $x, int $y ): void {
		foreach ( $box['rows'] ?? array() as $i => $row ) {
			if ( $i > 0 ) {
				$r->filled_rect( $x, $y, $x + $box['width'] - 1, $y, $style->color( $r, $box['rule'] ) );
			}
			$baseline = $y + intdiv( $box['row_height'] + $box['size'], 2 );
			if ( null !== $row['dot'] ) {
				$d = $box['dot_radius'];
				$r->supersample( $x, $baseline - intdiv( $box['size'], 2 ) - $d, 2 * $d + 1, 2 * $d + 1, static function ( GDRenderer $layer, int $s ) use ( $d, $style, $row ): void {
					$layer->draw_point( $d * $s, $d * $s, $style->color( $layer, $row['dot'] ), $d * $s );
				} );
			}
			foreach ( $row['cells'] as $cell ) {
				$r->draw_text( $cell['text'], $box['size'], $x + $cell['x'], $baseline, $style->color( $r, 'header' === $row['kind'] ? $box['muted'] : $box['color'] ), $cell['font'] );
			}
			$y += $box['row_height'];
		}
	}
}
