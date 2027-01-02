<?php
/**
 * Render a chart from simple categorical data using the stack template.
 *
 * @package DataMachine\Abilities\Media
 */

namespace DataMachine\Abilities\Media;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Abilities\Media\Templates\Stack\DataStyle;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class ChartAbility {

	public const NAME = 'datamachine/render-chart';

	/** Labels per chart: each bar needs a visible width, a line does not. */
	private const MAX_POINTS = array(
		'bar'  => 100,
		'line' => 400,
	);
	private const MAX_SERIES = 5;
	private const MAX_BARS   = 200;

	/** Share the renderer's output contract and registration metadata. */
	public static function definition( array $renderer ): array {
		return array(
			'label'               => 'Render Chart',
			'description'         => 'Render a PNG bar or line chart from category labels and numeric series.',
			'input_schema'        => self::input_schema(),
			'execute_callback'    => array( self::class, 'render' ),
			'permission_callback' => static fn(): bool => PermissionHelper::can( 'render_images' ),
		) + $renderer;
	}

	public static function input_schema(): array {
		$string = array( 'type' => 'string' );
		$bool   = array( 'type' => 'boolean' );
		return array(
			'type'                 => 'object',
			'required'             => array( 'labels', 'series' ),
			'additionalProperties' => false,
			'properties'           => array(
				'labels'       => array(
					'type'        => 'array',
					'items'       => $string,
					'description' => 'Category labels in plotting order, up to 100 for bars and 400 for lines. Dates as YYYY-MM-DD are shown short, e.g. Apr 1.',
				),
				'series'       => array(
					'type'        => 'array',
					'description' => 'Up to five series, and up to 200 bars in total. Each series must have one value per label.',
					'items'       => array(
						'type'       => 'object',
						'required'   => array( 'values' ),
						'properties' => array(
							'label'  => $string,
							'values' => array(
								'type'  => 'array',
								'items' => array(
									'anyOf'       => array(
										array( 'type' => 'number' ),
										array( 'type' => 'null' ),
										array(
											'type'       => 'object',
											'required'   => array( 'value', 'estimated' ),
											'properties' => array(
												'value' => array( 'type' => 'number' ),
												'estimated' => array(
													'type' => 'boolean',
													'enum' => array( true ),
												),
											),
										),
									),
									'description' => 'A number, null for a gap, or { value, estimated: true } for an estimate.',
								),
							),
						),
					),
				),
				'type'         => $string + array(
					'enum'    => array( 'bar', 'line' ),
					'default' => 'bar',
				),
				'stacked'      => $bool + array( 'description' => 'Stack bars instead of grouping them; ignored for lines.' ),
				'title'        => $string,
				'subtitle'     => $string,
				'note'         => $string + array( 'description' => 'Highlighted note, such as Partial data.' ),
				'value_format' => $string + array(
					'enum'        => array( 'number', 'currency', 'percent', 'compact' ),
					'description' => 'Percent takes fractions: 0.25 becomes 25%.',
				),
				'currency'     => $string + array( 'description' => 'Currency prefix, e.g. $ or €.' ),
				'table'        => $bool + array( 'description' => 'Show the original numbers in a table below the chart.' ),
				'theme'        => $string + array(
					'enum'    => array( 'dark', 'light' ),
					'default' => 'dark',
				),
				'width'        => array(
					'type'    => 'integer',
					'minimum' => 320,
					'maximum' => 8192,
					'default' => 1080,
				),
				'output'       => $string + array(
					'enum'        => array( 'files', 'private' ),
					'default'     => 'files',
					'description' => 'Publish a PNG in the file repository, or return an owner-readable temporary file without publishing.',
				),
			),
		);
	}

	public static function render( array $input ): array|WP_Error {
		$labels = array_values( $input['labels'] ?? array() );
		$series = array_values( $input['series'] ?? array() );
		$count  = count( $labels );
		if ( '' === trim( implode( '', $labels ) ) ) {
			return self::invalid( 'Chart labels are required.' );
		}
		$type = $input['type'] ?? 'bar';
		$max  = self::MAX_POINTS[ $type ];
		if ( $count > $max || count( $series ) > self::MAX_SERIES || ( 'bar' === $type && $count * count( $series ) > self::MAX_BARS ) ) {
			return self::invalid( sprintf( 'Chart is too crowded: a %s chart takes at most %d labels and %d series%s.', $type, $max, self::MAX_SERIES, 'bar' === $type ? sprintf( ', and %d bars in total. Use a line chart for more', self::MAX_BARS ) : '' ) );
		}

		$numbers = array();
		foreach ( $series as $i => &$entry ) {
			$entry['values'] = array_values( $entry['values'] );
			if ( count( $entry['values'] ) !== $count ) {
				return self::invalid( sprintf( 'Series %d must have exactly %d values, one per label.', $i + 1, $count ) );
			}
			$entry['label'] = DataStyle::text( $entry['label'] ?? '' );
			if ( '' === $entry['label'] && count( $series ) > 1 ) {
				$entry['label'] = 'Series ' . ( $i + 1 );
			}
			// Only forward the public chart fields, not Stack block overrides.
			$entry = array_intersect_key( $entry, array(
				'label'  => true,
				'values' => true,
			) );
			foreach ( $entry['values'] as $value ) {
				$number = DataStyle::number( is_array( $value ) ? $value['value'] : $value );
				if ( null !== $number ) {
					$numbers[] = $number;
				}
			}
		}
		unset( $entry );
		if ( ! $numbers ) {
			return self::invalid( 'Chart requires at least one finite numeric value.' );
		}
		if ( ! function_exists( 'imagettfbbox' ) || ! function_exists( 'imagecreatetruecolor' ) ) {
			return new WP_Error( 'chart_renderer_unavailable', 'Chart rendering requires PHP GD with FreeType.', array( 'status' => 500 ) );
		}

		$renderer = wp_get_ability( 'datamachine/render-image-template' );
		if ( ! $renderer ) {
			return new WP_Error( 'chart_renderer_unavailable', 'The image template renderer is not registered.', array( 'status' => 500 ) );
		}

		return $renderer->execute( array(
			'template_id' => 'stack',
			'data'        => self::stack( $input, self::short_dates( $labels ), $series, $numbers ),
			'output'      => $input['output'] ?? 'files',
		) );
	}

	/** Shorten labels when all of them are calendar dates, with the year when they span a year or more. */
	private static function short_dates( array $labels ): array {
		$dates = array();
		foreach ( $labels as $label ) {
			if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', trim( $label ), $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
				return $labels;
			}
			$dates[] = (int) strtotime( $parts[0] . ' UTC' );
		}
		if ( ! $dates ) {
			return $labels;
		}
		$format = max( $dates ) - min( $dates ) >= 365 * DAY_IN_SECONDS ? 'M j, Y' : 'M j';
		return array_map( static fn( int $date ): string => gmdate( $format, $date ), $dates );
	}

	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'invalid_chart_data', $message, array( 'status' => 400 ) );
	}

	private static function stack( array $input, array $labels, array $series, array $numbers ): array {
		$light  = 'light' === ( $input['theme'] ?? 'dark' );
		$color  = $light ? '#182630' : '#f0f4f8';
		$muted  = $light ? '#465b69' : '#b8c5d1';
		$rule   = $light ? '#d5dee6' : '#425364';
		$format = $input['value_format'] ?? 'number';
		$whole  = ! array_filter( $numbers, static fn( float $value ): bool => floor( $value ) !== $value );
		$style  = array(
			'format'   => $format,
			'currency' => $input['currency'] ?? ( 'compact' === $format ? '' : '$' ),
		) + ( 'currency' === $format && $whole ? array( 'decimals' => 0 ) : array() );
		$text   = array(
			'type' => 'text',
			'fit'  => true,
			'wrap' => false,
		);
		$blocks = array(
			array(
				'type'  => 'row',
				'items' => array(
					$text + array(
						'text'  => self::title( $input ),
						'size'  => 38,
						'font'  => 'heading',
						'color' => $color,
					),
				),
			),
		);
		foreach ( array(
			'subtitle' => $muted,
			'note'     => $light ? '#854000' : '#ffcd88',
		) as $key => $text_color ) {
			if ( '' !== DataStyle::text( $input[ $key ] ?? '' ) ) {
				$blocks[] = $text + array(
					'text'       => $input[ $key ],
					'color'      => $text_color,
					'size'       => 22,
					'gap_before' => 12,
				);
			}
		}
		$colors   = array(
			'color'       => $color,
			'muted_color' => $muted,
			'rule_color'  => $rule,
		);
		$blocks[] = array(
			'type'        => 'chart',
			'kind'        => $input['type'] ?? 'bar',
			'wrap_labels' => true,
			'stacked'     => $input['stacked'] ?? false,
			'height'      => 340,
			'size'        => 15,
			'gap_before'  => 28,
			'labels'      => $labels,
			'series'      => $series,
		) + $style + $colors;
		if ( ! empty( $input['table'] ) ) {
			$columns = array(
				array(
					'key'   => 'label',
					'label' => 'Label',
					'bold'  => true,
				),
			);
			$rows    = array_map( static fn( string $label ): array => array( 'label' => $label ), $labels );
			foreach ( $series as $i => $entry ) {
				$key       = 'series_' . $i;
				$columns[] = array(
					'key'   => $key,
					'label' => '' !== $entry['label'] ? $entry['label'] : 'Value',
					'align' => 'right',
				) + $style;
				foreach ( $entry['values'] as $j => $value ) {
					$rows[ $j ][ $key ] = is_array( $value ) ? $value['value'] : $value;
				}
			}
			$blocks[] = array(
				'type'       => 'table',
				'columns'    => $columns,
				'rows'       => $rows,
				'gap_before' => 24,
			) + $colors;
		}

		return array(
			'width'      => $input['width'] ?? 1080,
			'height'     => 'auto',
			'background' => $light ? '#eaf0f5' : '#101922',
			'padding'    => 34,
			'blocks'     => array(
				array(
					'type'         => 'card',
					'background'   => $light ? '#ffffff' : '#1c2936',
					'border_color' => $rule,
					'padding'      => 36,
					'blocks'       => $blocks,
				),
			),
		);
	}

	public static function title( array $input ): string {
		$title = DataStyle::text( $input['title'] ?? '' );
		return '' === $title ? 'Data chart' : $title;
	}
}
