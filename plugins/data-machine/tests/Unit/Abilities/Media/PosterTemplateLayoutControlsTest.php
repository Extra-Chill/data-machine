<?php
/**
 * Poster template portrait layout controls tests (#4349).
 *
 * Covers the optional, brand-agnostic portrait controls:
 *  - content_position (auto|top|center|bottom), content_min_top,
 *    bottom_safe_area and title_max_size are declared and normalized
 *  - defaults keep the legacy geometry (SPARE_ABOVE split, logos
 *    following the content block) and render byte-identically
 *  - bottom + content_min_top 0.4 keeps a 5-line title's block at or
 *    below 540px on 1080x1350, shrinking the title to fit
 *  - title_max_size caps the title size
 *  - bottom_safe_area raises the content block
 *  - header logos stay pinned to the top margin whatever the position,
 *    and the title only narrows when it overlaps the logo band
 *
 * Runs pure (no WordPress) via guarded global stubs.
 *
 * @package DataMachine\Tests\Unit\Abilities\Media
 */

declare( strict_types = 1 );

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', '/tmp/' );
	}
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( $tag, $value, ...$rest ) {
			return $value;
		}
	}
	if ( ! function_exists( 'do_action' ) ) {
		function do_action( ...$args ) {}
	}
	if ( ! function_exists( 'wp_delete_file' ) ) {
		function wp_delete_file( $file ) {
			if ( is_string( $file ) && file_exists( $file ) ) {
				@unlink( $file ); // phpcs:ignore
			}
		}
	}
	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data ) {
			return json_encode( $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		}
	}
	if ( ! function_exists( 'get_option' ) ) {
		function get_option( $name, $default_value = false ) {
			return $default_value;
		}
	}
	if ( ! function_exists( 'get_template_directory' ) ) {
		function get_template_directory() {
			return '/tmp/datamachine-no-theme';
		}
	}
}

namespace DataMachine\Tests\Unit\Abilities\Media {

	use DataMachine\Abilities\Media\GDRenderer;
	use DataMachine\Abilities\Media\Templates\PosterTemplate;
	use PHPUnit\Framework\TestCase;

	class PosterTemplateLayoutControlsTest extends TestCase {

		/** GDRenderer's system fallback font; measurement needs a real font. */
		private const SYSTEM_FALLBACK_FONT = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';

		/** instagram_feed_portrait canvas. */
		private const WIDTH  = 1080;
		private const HEIGHT = 1350;

		/** Design margin and banner gap at 1080 wide. */
		private const MARGIN  = 80;
		private const MIN_GAP = 40;

		/** Empty footer block height (just its 20px pad). */
		private const FOOTER_H = 20;

		/** Article-card copy: a heading that wraps to 5 lines at the max size. */
		private const LONG_TITLE = 'Inside the quiet revolution reshaping how small towns fund their libraries, parks and public art programs this year';

		/** @var array<int, string> Files to delete in tearDown. */
		private array $cleanup = array();

		protected function setUp(): void {
			parent::setUp();
			if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagettftext' ) ) {
				$this->markTestSkipped( 'GD with FreeType is required for poster layout measurement.' );
			}
			if ( ! is_readable( self::SYSTEM_FALLBACK_FONT ) ) {
				$this->markTestSkipped( 'System DejaVu Sans font not present in this environment.' );
			}
		}

		protected function tearDown(): void {
			foreach ( $this->cleanup as $file ) {
				if ( file_exists( $file ) ) {
					@unlink( $file ); // phpcs:ignore
				}
			}
			$this->cleanup = array();
			parent::tearDown();
		}

		// ── Contract ───────────────────────────────────────────────────

		public function test_layout_fields_are_declared_and_normalized(): void {
			$fields = ( new PosterTemplate() )->get_fields();
			foreach ( array( 'content_position', 'content_min_top', 'bottom_safe_area', 'title_max_size' ) as $key ) {
				$this->assertArrayHasKey( $key, $fields );
				$this->assertFalse( (bool) $fields[ $key ]['required'], "{$key} is optional" );
			}

			$defaults = PosterTemplate::normalize_fields( array() );
			$this->assertSame( 'auto', $defaults['content_position'] );
			$this->assertNull( $defaults['content_min_top'] );
			$this->assertNull( $defaults['bottom_safe_area'] );
			$this->assertNull( $defaults['title_max_size'] );
			$this->assertFalse( PosterTemplate::has_layout_controls( $defaults ) );

			$n = PosterTemplate::normalize_fields(
				array(
					'content_position' => 'Bottom',
					'content_min_top'  => '1.5',
					'bottom_safe_area' => -10,
					'title_max_size'   => 200,
				)
			);
			$this->assertSame( 'bottom', $n['content_position'], 'case-insensitive' );
			$this->assertSame( 1.0, $n['content_min_top'], 'clamped to 1' );
			$this->assertSame( 0.0, $n['bottom_safe_area'], 'clamped to 0' );
			$this->assertSame( 84, $n['title_max_size'], 'clamped to TITLE_MAX_SIZE' );
			$this->assertTrue( PosterTemplate::has_layout_controls( $n ) );

			$this->assertSame( 52, PosterTemplate::normalize_fields( array( 'title_max_size' => 10 ) )['title_max_size'], 'clamped to TITLE_MIN_SIZE' );
			$this->assertSame( 'auto', PosterTemplate::normalize_fields( array( 'content_position' => 'middle' ) )['content_position'], 'unknown falls back to auto' );
			$this->assertNull( PosterTemplate::normalize_fields( array( 'content_min_top' => 'abc' ) )['content_min_top'] );
		}

		// ── Default geometry ───────────────────────────────────────────

		public function test_plan_layout_defaults_keep_the_legacy_split(): void {
			foreach ( array( 300, 700, 1100 ) as $content_h ) {
				$banner_top = self::HEIGHT - self::MARGIN - 200 - 120;
				$spare      = $banner_top - self::MIN_GAP - ( self::MARGIN + $content_h );
				$legacy_top = self::MARGIN + ( $spare > 0 ? (int) floor( $spare * 0.4 ) : 0 );

				$plan = PosterTemplate::plan_layout( self::HEIGHT, self::MARGIN, $content_h, 120, 200, self::MIN_GAP );
				$this->assertSame( $legacy_top, $plan['content_top'], "content {$content_h}: SPARE_ABOVE split" );
				$this->assertSame( $spare >= 0, $plan['fits'] );
				$this->assertSame( $banner_top, $plan['banner_top'] );
				$this->assertSame(
					$plan,
					PosterTemplate::plan_layout( self::HEIGHT, self::MARGIN, $content_h, 120, 200, self::MIN_GAP, 'auto', 0, 0 ),
					'explicit defaults are identical'
				);
			}
		}

		public function test_default_portrait_fit_keeps_logos_following_content(): void {
			$fit = $this->fit( array( 'title' => 'Short title' ), $this->cluster() );

			$this->assertSame( max( 20, $fit['plan']['content_top'] - 20 ), $fit['logo_top'], 'legacy: logos sit 20px above the content block' );
			$this->assertSame( self::WIDTH - 2 * self::MARGIN - 300 - 30, $fit['title_w'], 'legacy: title always narrows for the logos' );
			$this->assertSame( 84, $fit['title_size'] );
		}

		public function test_default_render_is_identical_to_explicit_auto(): void {
			$data     = array(
				'title'   => self::LONG_TITLE,
				'tagline' => 'By A. Contributor',
			);
			$default  = $this->render( $data );
			$explicit = $this->render( $data + array( 'content_position' => 'auto' ) );
			$this->assertNotSame( '', $default );
			$this->assertSame( sha1_file( $default ), sha1_file( $explicit ) );
		}

		// ── Controls ───────────────────────────────────────────────────

		public function test_bottom_with_min_top_keeps_five_line_title_in_lower_sixty_percent(): void {
			$r     = new GDRenderer();
			$lines = $r->wrap_text( self::LONG_TITLE, 84, 'display', self::WIDTH - 2 * self::MARGIN );
			$this->assertGreaterThanOrEqual( 5, count( $lines ), 'precondition: the title wraps to 5+ lines at the max size' );

			$data = array(
				'title'            => self::LONG_TITLE,
				'tagline'          => 'By A. Contributor',
				'content_position' => 'bottom',
				'content_min_top'  => 0.4,
			);
			$fit  = $this->fit( $data );
			$plan = $fit['plan'];

			$this->assertTrue( $plan['fits'], 'the title shrinks until the block fits below the floor' );
			$this->assertGreaterThanOrEqual( 540, $plan['content_top'], 'content starts in the lower 60% of 1350px' );
			$this->assertLessThan( 84, $fit['title_size'], 'the shrink loop ran' );
			$this->assertSame( $plan['banner_top'] - self::MIN_GAP, $plan['content_bottom'], 'bottom pins the block above the footer' );

			$this->assertNotSame( '', $this->render( $data ), 'the card renders' );
		}

		public function test_title_max_size_caps_the_title(): void {
			$this->assertSame( 84, $this->fit( array( 'title' => 'Short' ) )['title_size'] );
			$this->assertSame(
				60,
				$this->fit(
					array(
						'title'          => 'Short',
						'title_max_size' => 60,
					)
				)['title_size']
			);
			$this->assertSame(
				84,
				$this->fit(
					array(
						'title'          => 'Short',
						'title_max_size' => 500,
					)
				)['title_size'],
				'cap clamps to TITLE_MAX_SIZE'
			);
		}

		public function test_bottom_safe_area_raises_the_block(): void {
			$base  = array(
				'title'            => 'Short title',
				'content_position' => 'bottom',
			);
			$plain = $this->fit( $base );
			$safe  = $this->fit( $base + array( 'bottom_safe_area' => 120 ) );

			$this->assertSame( $plain['title_size'], $safe['title_size'] );
			$this->assertSame( $plain['plan']['content_top'] - 120, $safe['plan']['content_top'], 'block rises by the safe area' );
			$this->assertLessThanOrEqual( $safe['plan']['banner_top'] - self::MIN_GAP - 120, $safe['plan']['content_bottom'] );

			// Auto placement honors the safe area too.
			$auto = $this->fit(
				array(
					'title'            => 'Short title',
					'bottom_safe_area' => 300,
				)
			);
			$this->assertLessThanOrEqual( $auto['plan']['banner_top'] - self::MIN_GAP - 300, $auto['plan']['content_bottom'] );
		}

		public function test_logos_stay_pinned_regardless_of_content_position(): void {
			$cluster = $this->cluster();
			$pinned  = self::MARGIN - 20;
			$tops    = array();

			foreach ( array( 'top', 'center', 'bottom' ) as $position ) {
				$fit               = $this->fit(
					array(
						'title'            => 'Short title',
						'content_position' => $position,
					),
					$cluster
				);
				$tops[ $position ] = $fit['plan']['content_top'];
				$this->assertSame( $pinned, $fit['logo_top'], "{$position}: logos pinned to the top margin" );
			}
			$this->assertLessThan( $tops['center'], $tops['top'] );
			$this->assertLessThan( $tops['bottom'], $tops['center'] );

			$fit = $this->fit(
				array(
					'title'           => 'Short title',
					'content_min_top' => 0.4,
				),
				$cluster
			);
			$this->assertSame( $pinned, $fit['logo_top'], 'a content floor does not drag the logos down' );
		}

		public function test_title_only_narrows_when_it_overlaps_the_logo_band(): void {
			$cluster = $this->cluster();
			$max_w   = self::WIDTH - 2 * self::MARGIN;

			$low = $this->fit(
				array(
					'title'            => self::LONG_TITLE,
					'content_position' => 'bottom',
					'content_min_top'  => 0.4,
				),
				$cluster
			);
			$this->assertSame( $max_w, $low['title_w'], 'title below the logos uses the full width' );

			$high = $this->fit(
				array(
					'title'            => 'Short title',
					'content_position' => 'top',
				),
				$cluster
			);
			$this->assertSame( $max_w - 300 - 30, $high['title_w'], 'title beside the logos narrows to clear them' );
		}

		// ── Helpers ────────────────────────────────────────────────────

		/** A 300x150 header logo cluster (no real images needed for planning). */
		private function cluster(): array {
			return array(
				'logos'  => array(),
				'width'  => 300,
				'height' => 150,
				'gap'    => 24,
			);
		}

		/** Plan the portrait fit on 1080x1350 with no banner and an empty footer. */
		private function fit( array $data, array $cluster = array(
			'logos'  => array(),
			'width'  => 0,
			'height' => 0,
			'gap'    => 0,
		) ): array {
			$fields = PosterTemplate::normalize_fields( $data + array( 'kicker' => 'FEATURE' ) );
			return ( new PosterTemplate() )->plan_portrait_fit( new GDRenderer(), $fields, self::WIDTH, self::HEIGHT, $cluster, 0, self::FOOTER_H );
		}

		/** Render a poster on instagram_feed_portrait and return the output path ('' on failure). */
		private function render( array $data ): string {
			$paths = ( new PosterTemplate() )->render( $data + array( 'background' => 'none' ), new GDRenderer(), array( 'preset' => 'instagram_feed_portrait' ) );
			$path  = $paths[0] ?? '';
			if ( '' !== $path ) {
				$this->cleanup[] = $path;
			}
			return $path && file_exists( $path ) ? $path : '';
		}
	}
}
