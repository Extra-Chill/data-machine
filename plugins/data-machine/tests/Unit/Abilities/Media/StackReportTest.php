<?php
/** Behavior tests for dashboard layouts through the public stack interface.
 *
 * @package DataMachine\Tests
 */
namespace DataMachine\Tests\Unit\Abilities\Media;

use DataMachine\Abilities\Media\GDRenderer;
use DataMachine\Abilities\Media\Templates\StackTemplate;
use PHPUnit\Framework\TestCase;

class StackReportTest extends TestCase {
	protected function setUp(): void {
		if ( ! function_exists( 'imagettfbbox' ) ) {
			$this->markTestSkipped( 'GD with FreeType required.' );
		}
	}

	/** Some GD builds report FreeType support but fail the actual call. */
	private function require_text_rendering(): void {
		if ( false === @imagettfbbox( 12, 0, ( new GDRenderer() )->get_font( 'body' ), 'Example' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Capability probe may warn on builds without working FreeType.
			$this->markTestSkipped( 'GD with working FreeType is required to measure text.' );
		}
	}

	public function test_share_geometry_and_table_use_unrounded_values(): void {
		$segments        = array(
			array(
				'label' => 'First',
				'value' => 1.24,
			),
			array(
				'label' => 'Second',
				'value' => 2.24,
			),
		);
		$renderer        = ( new GDRenderer() )->create_canvas( 1080, 600 );
		$boxes           = ( new StackTemplate() )->plan_layout( $renderer, array(
			'blocks' => array(
				array(
					'type'     => 'share_bar',
					'segments' => $segments,
				),
				array(
					'type'     => 'table',
					'segments' => $segments,
					'total'    => true,
					'columns'  => array(
						array( 'key' => 'label' ),
						array(
							'key'      => 'value',
							'format'   => 'currency',
							'decimals' => 1,
						),
						array(
							'key'      => 'share',
							'share_of' => 'value',
						),
					),
				),
			),
		) );
		[ $bar, $table ] = $boxes;
		$this->assertEqualsWithDelta( 3.48, $bar['total'], 1e-8 );
		$this->assertEqualsWithDelta( $bar['total'], $table['totals']['value'], 1e-8 );
		$this->assertEqualsWithDelta( $bar['width'] * 1.24 / 3.48, $bar['segments'][0]['to'], 1e-8 );
		$this->assertSame( $bar['segments'][0]['share'], $table['rows'][1]['cells'][2]['value'] );
		$this->assertSame( '35.6%', $table['rows'][1]['cells'][2]['text'] );
		$this->assertSame( '$3.5', $table['rows'][3]['cells'][1]['text'] );
		$this->assertSame( '100%', $table['rows'][3]['cells'][2]['text'] );
	}

	public function test_auto_height_fits_nested_groups_without_spare_space(): void {
		$template = new StackTemplate();
		$renderer = new GDRenderer();
		$data     = array(
			'width'   => 540,
			'height'  => 'auto',
			'padding' => 40,
			'blocks'  => array(
				array(
					'type'    => 'columns',
					'gap'     => 24,
					'columns' => array(
						array(
							'blocks' => array(
								array(
									'type'    => 'card',
									'padding' => 20,
									'blocks'  => array(
										array(
											'type'       => 'spacer',
											'height'     => 100,
											'gap_before' => 10,
										),
									),
								),
							),
						),
						array(
							'blocks' => array(
								array(
									'type'   => 'spacer',
									'height' => 20,
								),
							),
						),
					),
				),
				array(
					'type'       => 'spacer',
					'height'     => 20,
					'gap_before' => 10,
					'flex'       => true,
				),
			),
		);
		$paths    = $template->render( $data, $renderer );
		$this->assertCount( 1, $paths );
		try {
			[ $width, $height ] = getimagesize( $paths[0] );
			$this->assertSame( 540, $width );
			$this->assertSame( 130, $height );
			$boxes = $template->plan_layout( $renderer, $data );
			$this->assertSame( $boxes[0]['groups'][0]['width'], $boxes[0]['groups'][1]['width'] );
			$this->assertSame( 100, $boxes[1]['y'] );
			$this->assertSame( array(), $template->get_warnings() );
		} finally {
			wp_delete_file( $paths[0] );
		}
	}

	public function test_chart_bars_keep_sign_and_proportion_and_labels_do_not_overlap(): void {
		$renderer = ( new GDRenderer() )->create_canvas( 540, 540 );
		$chart    = ( new StackTemplate() )->plan_layout( $renderer, array(
			'blocks' => array(
				array(
					'type'   => 'chart',
					'labels' => array_map( static fn( $i ) => "Week $i with a very long date label", range( 1, 40 ) ),
					'series' => array( array( 'values' => array( 25, 100, -50, null, 0 ) ) ),
				),
			),
		) )[0];

		[ $small, $large, $negative, $zero ] = $chart['bars'];
		$this->assertCount( 4, $chart['bars'] );
		$this->assertEqualsWithDelta( $large['height'] / 4, $small['height'], 1 );
		$this->assertEqualsWithDelta( $large['height'] / 2, $negative['height'], 1 );
		$this->assertSame( $large['y'] + $large['height'], $negative['y'] );
		$this->assertSame( 0, $zero['height'] );
		$this->assertGreaterThan( 1, count( $chart['x_labels'] ) );
		$this->assertLessThan( 40, count( $chart['x_labels'] ) );
		$right = -1;
		foreach ( $chart['x_labels'] as $label ) {
			$this->assertGreaterThan( $right, $label['x'] );
			$right = $label['x'] + $renderer->measure_text_width( $label['text'], $chart['size'], 'body' );
			$this->assertLessThanOrEqual( $chart['width'], $right );
		}
		$last_y = PHP_INT_MAX;
		foreach ( $chart['axis'] as $tick ) {
			$this->assertGreaterThan( $chart['size'], $last_y - $tick['y'] );
			$last_y = $tick['y'];
		}
	}

	public function test_between_row_aligns_text_baselines_with_bundled_fonts(): void {
		$renderer         = ( new GDRenderer() )->create_canvas( 1080, 500 );
		$row              = ( new StackTemplate() )->plan_layout( $renderer, array(
			'blocks' => array(
				array(
					'type'    => 'row',
					'justify' => 'between',
					'valign'  => 'baseline',
					'items'   => array(
						array(
							'type' => 'text',
							'font' => 'heading',
							'text' => 'Revenue',
							'size' => 48,
						),
						array(
							'type' => 'text',
							'text' => 'Current period',
							'size' => 22,
						),
					),
				),
			),
		) )[0];
		[ $left, $right ] = $row['children'];
		$this->assertSame( 0, $left['x'] );
		$this->assertSame( $row['width'], $right['x'] + $right['width'] );
		$this->assertSame( $left['size'] + $left['y'], $right['size'] + $right['y'] );
		$this->assertFileIsReadable( $renderer->get_font( 'body' ) );
		$this->assertFileIsReadable( $renderer->get_font( 'heading' ) );
		$this->assertNotSame( $renderer->get_font( 'body' ), $renderer->get_font( 'heading' ) );
	}

	public function test_table_cuts_text_only_when_the_columns_cannot_fit(): void {
		$this->require_text_rendering();
		$renderer = ( new GDRenderer() )->create_canvas( 1080, 600 );
		$labels   = function ( int $size ) use ( $renderer ): array {
			$table = ( new StackTemplate() )->plan_layout( $renderer, array(
				'blocks' => array(
					array(
						'type'    => 'table',
						'size'    => $size,
						'columns' => array( array( 'key' => 'label' ), array( 'key' => 'a' ), array( 'key' => 'b' ), array( 'key' => 'c' ) ),
						'rows'    => array(
							array(
								'label' => 'A category name wider than a quarter',
								'a'     => 1,
								'b'     => 2,
								'c'     => 3,
							),
						),
					),
				),
			) )[0];
			$right = $table['rows'][1]['cells'][3];
			$this->assertLessThanOrEqual( $table['width'], $right['x'] + $renderer->measure_text_width( $right['text'], $table['size'], $right['font'] ) );
			return array_column( $table['rows'][1]['cells'], 'text' );
		};
		$this->assertSame( array( 'A category name wider than a quarter', '1', '2', '3' ), $labels( 32 ) );
		$this->assertStringEndsWith( '…', $labels( 80 )[0] );
	}

	public function test_card_keeps_descenders_on_its_last_line(): void {
		$this->require_text_rendering();
		$paths = ( new StackTemplate() )->render( array(
			'width'   => 1080,
			'height'  => 'auto',
			'padding' => 0,
			'blocks'  => array(
				array(
					'type'       => 'card',
					'padding'    => 40,
					'background' => '#000000',
					'blocks'     => array(
						array(
							'type'        => 'text',
							'text'        => 'gyp',
							'size'        => 100,
							'line_height' => 1,
							'color'       => '#ffffff',
						),
					),
				),
			),
		), new GDRenderer() );
		try {
			$image = imagecreatefrompng( $paths[0] );
			$below = 0;
			// The text box ends 40px above the bottom; descenders reach past it.
			for ( $x = 40; $x < 400; ++$x ) {
				$below = max( $below, imagecolorat( $image, $x, imagesy( $image ) - 32 ) & 0xFF );
			}
			$this->assertGreaterThan( 200, $below );
		} finally {
			wp_delete_file( $paths[0] );
		}
	}

	public function test_dense_chart_keeps_dates_whole_and_labels_every_value_or_none(): void {
		$this->require_text_rendering();
		$renderer = ( new GDRenderer() )->create_canvas( 1080, 900 );
		$chart    = static fn( int $days, int $peak ): array => ( new StackTemplate() )->plan_layout( $renderer, array(
			'blocks' => array(
				array(
					'type'   => 'chart',
					'size'   => 15,
					'labels' => array_map( static fn( int $day ): string => "Dec $day", range( 10, 9 + $days ) ),
					'series' => array( array( 'values' => array_merge( array_fill( 0, $days - 1, 542 ), array( $peak ) ) ) ),
				),
			),
		) )[0];

		$fits = $chart( 14, 1334 );
		$this->assertSame( array( 'Dec 10', 'Dec 12', 'Dec 14', 'Dec 16', 'Dec 18', 'Dec 20', 'Dec 22' ), array_column( $fits['x_labels'], 'text' ) );
		$this->assertCount( 14, $fits['values'] );
		$this->assertSame( '1,334', $fits['values'][13]['text'] );
		$this->assertSame( array(), $chart( 14, 1334567890 )['values'] );
	}
}
