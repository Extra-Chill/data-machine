<?php
/**
 * Composable top-to-bottom image layout. All pixel values use a 1080px base
 * width and scale with the selected preset. Colors accept BrandTokens keys or
 * hex; fonts accept heading, body, display or brand token keys.
 *
 * Fields: background (default background_dark), padding (default 64), align
 * (center|left), blocks (ordered array). Every block accepts gap_before (px).
 * Block schema:
 * - text: text, font, color, size (32), fit (false), max_size, wrap (true),
 *   line_height (1.2), align. Fit shrinks words for wrapped text, or the entire
 *   line when wrap=false; max_size optionally supplies a larger starting size.
 * - image: path or attachment_id, width (fraction <=1 or base px), max_height.
 * - qr: url, size (content-width fraction, default .5), card_color (white),
 *   quiet_modules (1..4, default 4), logo (optional attachment ID or URL).
 *   Provider receives final QR pixel size and the opaque logo (or null).
 * - row: items (text/image blocks), gap (16px), justify (between), valign (baseline).
 * - card / columns: recursive groups with their own padding or column gutter.
 * - chart / table / share_bar: report blocks measured from raw data.
 * - list: items (strings or objects with text and optional color, font,
 *   marker_color overrides), style (numbered|bullets|plain), marker_color,
 *   font (heading|body|display|brand), color, size (32), line_height (1.2).
 * - divider: width (fraction or px), thickness (2), color.
 * - spacer: height (px), flex (false). Flex spacers receive spare height;
 *   otherwise spare height is distributed between blocks.
 *
 * Overflow shrinks fit text and lists proportionally to a minimum of 1px.
 * Blocks are never removed to fit. Warnings describe unresolved overflow,
 * invalid blocks and unavailable assets; skipped field paths are also exposed
 * through get_dropped_fields(), the existing ability reporting mechanism.
 *
 * @package DataMachine\Abilities\Media
 */
namespace DataMachine\Abilities\Media\Templates;

use DataMachine\Abilities\Media\BrandTokens;
use DataMachine\Abilities\Media\GDRenderer;
use DataMachine\Abilities\Media\PlatformPresets;
use DataMachine\Abilities\Media\TemplateInterface;
use DataMachine\Abilities\Media\Templates\Stack\ChartBlock;
use DataMachine\Abilities\Media\Templates\Stack\DataStyle;
use DataMachine\Abilities\Media\Templates\Stack\ShareBarBlock;
use DataMachine\Abilities\Media\Templates\Stack\TableBlock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StackTemplate implements TemplateInterface {
	private array $warnings = array();
	private array $dropped  = array();
	private DataStyle $style;
	private const MAX_SIDE    = 8192;
	private const MAX_AREA    = 20000000;
	private const DATA_BLOCKS = array(
		'chart'     => ChartBlock::class,
		'table'     => TableBlock::class,
		'share_bar' => ShareBarBlock::class,
	);

	public function get_id(): string {
		return 'stack';
	}
	public function get_name(): string {
		return 'Stack';
	}
	public function get_description(): string {
		return 'An ordered stack for graphics and reports, with cards, columns, charts, tables, share bars, text, images and QR codes.';
	}
	public function get_default_preset(): string {
		return 'instagram_feed_portrait';
	}
	public function get_warnings(): array {
		return $this->warnings;
	}
	public function get_dropped_fields(): array {
		return array_values( $this->dropped );
	}

	public function get_fields(): array {
		return array(
			'background' => array(
				'label'    => 'Background hex or brand color token (default background_dark)',
				'type'     => 'string',
				'required' => false,
			),
			'padding'    => array(
				'label'    => 'Padding in pixels at 1080px base width (default 64)',
				'type'     => 'number',
				'required' => false,
			),
			'align'      => array(
				'label'    => 'Default alignment: center or left',
				'type'     => 'string',
				'required' => false,
			),
			'width'      => array(
				'label'    => 'Optional output width in pixels; defaults to the preset width',
				'type'     => 'integer',
				'required' => false,
			),
			'height'     => array(
				'label'    => 'Optional output height in pixels, or auto to fit the content',
				'type'     => 'string',
				'required' => false,
			),
			'blocks'     => array(
				'label'    => self::BLOCK_REFERENCE,
				'type'     => 'array',
				'required' => true,
			),
		);
	}

	private function warn( string $key, string $message, bool $skip = true ): void {
		$this->warnings[ $key ] = $message;
		if ( $skip ) {
			$this->dropped[ $key ] = $key;
		}
	}

	public const BLOCK_REFERENCE = 'Ordered blocks, each with optional gap_before (1080px base). text: text/font/color/size/fit/max_size/wrap/line_height/align; image: path or attachment_id/width/max_height; qr: url/size/card_color/quiet_modules/logo; row: items (text/image), gap, justify:between, valign:baseline; list: items/style/marker_color/font/color/size; divider: width/thickness/color; spacer: height/flex; card: blocks/padding/background/border_color/radius; columns: columns (groups with blocks)/gap; share_bar: segments (label/value/color); table: columns (key/label/align/format/share_of/bold/weight), rows or segments, total; chart: kind (bar|line), stacked, labels, series (label/values/color, values may be {value,estimated}), format. Colors accept brand tokens or hex. See docs/api/stack-image-template.md.';

	private function color( GDRenderer $r, string $value ): int {
		return $this->style->color( $r, $value );
	}

	private function extent( float $value, int $width, float $scale ): int {
		return max( 1, min( $width, (int) round( $value <= 1 ? $value * $width : $value * $scale ) ) );
	}

	/** Measure without drawing or requesting QR files. Returned boxes are also used to draw. */
	private function measure( GDRenderer $r, array $b, int $width, float $scale, float $shrink, string $key, string $align, bool $dark, int $depth = 0 ): array {
		$type = is_string( $b['type'] ?? null ) ? $b['type'] : '';
		$p    = array(
			'type'   => $type,
			'width'  => $width,
			'height' => 0,
			'gap'    => max( 0, (int) round( (float) ( $b['gap_before'] ?? 0 ) * $scale ) ),
			'align'  => $b['align'] ?? $align,
			'key'    => $key,
		);
		if ( $depth > 24 ) {
			$p['type'] = '';
			$this->warn( $key, "$key: stack nesting limit exceeded." );
			return $p;
		}
		if ( isset( self::DATA_BLOCKS[ $type ] ) ) {
			$warn  = function ( string $field, string $message ) use ( $key ): void {
				$path = '' === $field ? $key : "$key.$field";
				$this->warn( $path, "$path: $message", false );
			};
			$class = self::DATA_BLOCKS[ $type ];
			return $class::measure( $r, $b, $width, $scale, $dark, $warn ) + $p;
		}
		if ( 'card' === $type || 'columns' === $type ) {
			return $this->measure_container( $r, $b, $p, $scale, $shrink, $dark, $depth );
		}
		if ( 'text' === $type || 'list' === $type ) {
			$p['font']        = in_array( $b['font'] ?? 'body', array( 'heading', 'body', 'display', 'brand' ), true ) ? ( $b['font'] ?? 'body' ) : 'body';
			$p['size']        = max( 1, (int) round( (float) ( ! empty( $b['fit'] ) ? ( $b['max_size'] ?? $b['size'] ?? 32 ) : ( $b['size'] ?? 32 ) ) * $scale * ( 'list' === $type || ! empty( $b['fit'] ) ? $shrink : 1 ) ) );
			$p['line_height'] = max( 1, (float) ( $b['line_height'] ?? 1.2 ) );
			$p['color']       = $b['color'] ?? 'text_inverse';
			$p['wrap']        = $b['wrap'] ?? true;
			$p['text']        = (string) ( $b['text'] ?? '' );
			if ( 'text' === $type ) {
				if ( ! empty( $b['fit'] ) ) {
					$p['size'] = TemplateHelpers::fit_text( $r, $p['text'], $p['size'], $p['font'], $width, (bool) $p['wrap'] );
				}
				$p['height'] = $p['wrap'] ? $r->measure_text_height( $p['text'], $p['size'], $p['font'], $width, $p['line_height'] ) : (int) ceil( $p['size'] * $p['line_height'] );
			} else {
				$p['style']        = $b['style'] ?? 'numbered';
				$p['marker_color'] = $b['marker_color'] ?? 'accent';
				$p['items']        = array();
				foreach ( (array) ( $b['items'] ?? array() ) as $i => $item ) {
					if ( is_scalar( $item ) ) {
						$item = array( 'text' => (string) $item );
					} elseif ( ! is_array( $item ) || ! isset( $item['text'] ) || ! is_scalar( $item['text'] ) ) {
						$this->warn( "$key.items.$i", "$key.items.$i: list item requires scalar text; skipped." );
						continue;
					}
					$p['items'][] = array(
						'text'         => (string) $item['text'],
						'font'         => in_array( $item['font'] ?? '', array( 'heading', 'body', 'display', 'brand' ), true ) ? $item['font'] : $p['font'],
						'color'        => $item['color'] ?? $p['color'],
						'marker_color' => $item['marker_color'] ?? $p['marker_color'],
					);
				}
				// Reserve one shared gutter, wide enough for every item's font.
				$p['gutter'] = 0;
				if ( 'plain' !== $p['style'] ) {
					$p['gutter'] = $r->measure_text_width( (string) count( $p['items'] ) . '.', $p['size'], $p['font'] ) + (int) ceil( $p['size'] * .6 );
					foreach ( $p['items'] as $item ) {
						$p['gutter'] = max( $p['gutter'], $r->measure_text_width( (string) count( $p['items'] ) . '.', $p['size'], $item['font'] ) + (int) ceil( $p['size'] * .6 ) );
					}
				}
				foreach ( $p['items'] as $item ) {
					$p['height'] += $r->measure_text_height( $item['text'], $p['size'], $item['font'], max( 1, $width - $p['gutter'] ), $p['line_height'] );
				}
			}
		} elseif ( 'image' === $type ) {
			$path = $b['path'] ?? $b['attachment_id'] ?? '';
			if ( is_numeric( $path ) ) {
				$path = get_attached_file( (int) $path );
			}
			$info = is_string( $path ) && is_readable( $path ) ? getimagesize( $path ) : false;
			if ( ! $info || ! in_array( $info[2], array( IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP ), true ) ) {
				$p['width'] = 0;
				$this->warn( $key, "$key: unreadable or unsupported image skipped." );
			} else {
				$p['path']   = $path;
				$p['width']  = $this->extent( (float) ( $b['width'] ?? 1 ), $width, $scale );
				$p['height'] = max( 1, (int) round( $p['width'] * $info[1] / $info[0] ) );
				$ratio       = min( 1, max( 1, (float) ( $b['max_height'] ?? $p['height'] / $scale ) * $scale ) / $p['height'] );
				$p['width']  = max( 1, (int) round( $p['width'] * $ratio ) );
				$p['height'] = max( 1, (int) round( $p['height'] * $ratio ) );
			}
		} elseif ( 'qr' === $type ) {
			$p['size'] = $this->extent( min( 1, max( .01, (float) ( $b['size'] ?? .5 ) ) ), $width, $scale );
			$p['pad']  = (int) ceil( $p['size'] * max( 1, min( 4, (int) ( $b['quiet_modules'] ?? 4 ) ) ) / 33 );
			// Keep the quiet-zone card inside the content area even at size=1.
			while ( $p['size'] > 1 && $p['size'] + 2 * $p['pad'] > $width ) {
				--$p['size'];
				$p['pad'] = (int) ceil( $p['size'] * max( 1, min( 4, (int) ( $b['quiet_modules'] ?? 4 ) ) ) / 33 );
			}
			$p['width']  = $p['size'] + 2 * $p['pad'];
			$p['height'] = $p['width'];
			$p['url']    = (string) ( $b['url'] ?? '' );
			$p['color']  = $b['card_color'] ?? '#ffffff';
			$p['logo']   = TemplateHelpers::qr_logo( $b['logo'] ?? null );
		} elseif ( 'row' === $type ) {
			$p['children'] = array();
			$p['row_gap']  = max( 0, (int) round( (float) ( $b['gap'] ?? 16 ) * $scale ) );
			$used          = 0;
			foreach ( (array) ( $b['items'] ?? array() ) as $i => $item ) {
				if ( ! is_array( $item ) || ! in_array( $item['type'] ?? '', array( 'text', 'image' ), true ) ) {
					$this->warn( "$key.items.$i", "$key.items.$i: row only supports text and image." );
					continue;
				}
				$item['wrap'] = false;
				$child        = $this->measure( $r, $item, $width, $scale, $shrink, "$key.items.$i", 'left', $dark, $depth + 1 );
				if ( 'text' === $child['type'] ) {
					$child['width'] = $r->measure_text_width( $child['text'], $child['size'], $child['font'] );
				}
				$child['x']      = $used;
				$used           += $child['width'] + $p['row_gap'];
				$p['height']     = max( $p['height'], $child['height'] );
				$p['children'][] = $child;
			}
			$p['width'] = max( 0, $used - $p['row_gap'] );
			if ( 'between' === ( $b['justify'] ?? '' ) && $p['children'] && $p['width'] <= $width ) {
				$extra = ( $width - $p['width'] ) / max( 1, count( $p['children'] ) - 1 );
				foreach ( $p['children'] as $i => &$child ) {
					$child['x'] += (int) round( $i * $extra );
				}
				unset( $child );
				$p['width'] = $width;
			}
			$ascent  = 0;
			$descent = 0;
			if ( 'baseline' === ( $b['valign'] ?? '' ) ) {
				foreach ( $p['children'] as $child ) {
					if ( 'text' === $child['type'] ) {
						$ascent  = max( $ascent, $child['size'] );
						$descent = max( $descent, $child['height'] - $child['size'] );
					}
				}
			}
			$p['height'] = max( $p['height'], $ascent + $descent );
			foreach ( $p['children'] as &$child ) {
				$child['y'] = $ascent && 'text' === $child['type']
					? intdiv( $p['height'] - $ascent - $descent, 2 ) + $ascent - $child['size']
					: (int) round( ( $p['height'] - $child['height'] ) / 2 );
			}
			unset( $child );
			if ( $p['width'] > $width ) {
				$this->warn( $key, "$key: row exceeds content width.", false );
			}
		} elseif ( 'divider' === $type ) {
			$p['width']  = $this->extent( (float) ( $b['width'] ?? 1 ), $width, $scale );
			$p['height'] = max( 1, (int) round( (float) ( $b['thickness'] ?? 2 ) * $scale ) );
			$p['color']  = $b['color'] ?? 'accent';
		} elseif ( 'spacer' === $type ) {
			$p['height'] = max( 0, (int) round( (float) ( $b['height'] ?? 0 ) * $scale ) );
			$p['flex']   = ! empty( $b['flex'] );
		} else {
			$this->warn( $key, "$key: unknown block type skipped." );
		}
		return $p;
	}

	/** Measure a vertical group at natural height, using positions relative to its origin. */
	private function measure_group( GDRenderer $r, array $blocks, int $width, float $scale, float $shrink, string $key, string $align, bool $dark, int $depth ): array {
		$boxes = array();
		$total = 0;
		foreach ( $blocks as $i => $block ) {
			if ( ! is_array( $block ) ) {
				$this->warn( "$key.$i", "$key.$i: invalid block skipped." );
				continue;
			}
			$box      = $this->measure( $r, $block, $width, $scale, $shrink, "$key.$i", $align, $dark, $depth );
			$total   += $box['gap'];
			$box['x'] = 'left' === $box['align'] ? 0 : (int) round( ( $width - $box['width'] ) / 2 );
			$box['y'] = $total;
			$total   += $box['height'];
			$boxes[]  = $box;
		}
		return array( $boxes, $total );
	}

	private function measure_container( GDRenderer $r, array $b, array $p, float $scale, float $shrink, bool $dark, int $depth ): array {
		$width = $p['width'];
		$key   = $p['key'];
		$align = $b['align'] ?? 'left';
		if ( 'card' === $p['type'] ) {
			$pad                        = max( 0, min( intdiv( $width - 1, 2 ), (int) round( (float) ( $b['padding'] ?? 28 ) * $scale ) ) );
			$p['pad']                   = $pad;
			$p['background']            = $b['background'] ?? ( $dark ? 'report_surface_dark' : 'surface' );
			$dark                       = $this->style->is_dark( $p['background'] );
			$p['border']                = $b['border_color'] ?? ( $dark ? 'report_rule_dark' : 'report_rule' );
			$p['radius']                = max( 0, (int) round( (float) ( $b['radius'] ?? 18 ) * $scale ) );
			[ $p['children'], $height ] = $this->measure_group( $r, (array) ( $b['blocks'] ?? array() ), $width - 2 * $pad, $scale, $shrink, "$key.blocks", $align, $dark, $depth + 1 );
			$p['height']                = $height + 2 * $pad;
			return $p;
		}
		$columns     = (array) ( $b['columns'] ?? array() );
		$count       = count( $columns );
		$p['groups'] = array();
		if ( ! $count || $count > $width ) {
			$this->warn( $key, "$key: columns require at least one pixel per group." );
			return $p;
		}
		$gap         = $count > 1 ? max( 0, min( intdiv( $width - $count, $count - 1 ), (int) round( (float) ( $b['gap'] ?? 24 ) * $scale ) ) ) : 0;
		$group_width = intdiv( $width - ( $count - 1 ) * $gap, $count );
		$offset      = 0;
		foreach ( $columns as $i => $group ) {
			[ $children, $height ] = $this->measure_group( $r, (array) ( $group['blocks'] ?? array() ), $group_width, $scale, $shrink, "$key.columns.$i.blocks", $group['align'] ?? $align, $dark, $depth + 1 );
			$p['groups'][]         = array(
				'x'        => $offset,
				'width'    => $group_width,
				'children' => $children,
			);
			$offset               += $group_width + $gap;
			$p['height']           = max( $p['height'], $height );
		}
		return $p;
	}

	/** Public measured layout for inspection; no assets are generated here. */
	public function plan_layout( GDRenderer $r, array $data ): array {
		$this->warnings = array();
		$this->dropped  = array();
		$width          = max( 1, (int) ( $data['width'] ?? $r->get_width() ) );
		$height         = 'auto' === ( $data['height'] ?? null ) ? null : max( 1, (int) ( $data['height'] ?? $r->get_height() ) );
		return $this->plan( $r, $data, $width, $height )['boxes'];
	}

	private function plan( GDRenderer $r, array $data, int $canvas_width, ?int $canvas_height ): array {
		$tokens      = BrandTokens::get( 'stack', $data );
		$this->style = new DataStyle( $tokens['colors'] );
		foreach ( array( 'heading', 'body', 'display', 'brand' ) as $font ) {
			$r->register_font( $font, (string) ( $tokens['fonts'][ $font ] ?? $tokens['fonts']['body'] ?? '' ) );
		}
		$dark      = $this->style->is_dark( $data['background'] ?? 'background_dark' );
		$scale     = $canvas_width / 1080;
		$padding   = max( 0, min( (int) round( (float) ( $data['padding'] ?? 64 ) * $scale ), intdiv( min( $canvas_width, $canvas_height ?? $canvas_width ), 2 ) - 1 ) );
		$width     = max( 1, $canvas_width - 2 * $padding );
		$available = null === $canvas_height ? PHP_INT_MAX : $canvas_height - 2 * $padding;
		$shrink    = 1;
		for ( $pass = 0; $pass < 80; ++$pass ) {
			// Rebuild diagnostics too: a row may stop overflowing after fitting.
			$this->warnings    = array();
			$this->dropped     = array();
			[ $boxes, $total ] = $this->measure_group( $r, (array) ( $data['blocks'] ?? array() ), $width, $scale, $shrink, 'blocks', $data['align'] ?? 'center', $dark, 0 );
			if ( $total <= $available || $shrink <= .001 ) {
				break;
			}
			$shrink *= max( .1, min( .9, $available / max( 1, $total ) ) );
		}
		if ( $total > $available ) {
			$this->warn( 'overflow', 'Stack content exceeds canvas height after fitting; no blocks were dropped.', false );
		}
		$flex    = count( array_filter( $boxes, static fn( $b ) => ! empty( $b['flex'] ) ) );
		$spare   = null === $canvas_height ? 0 : max( 0, $available - $total );
		$between = ! $flex && count( $boxes ) > 1 ? $spare / ( count( $boxes ) - 1 ) : 0;
		$y       = $padding;
		foreach ( $boxes as &$box ) {
			$y        += $box['gap'];
			$box['x'] += $padding;
			$box['y']  = (int) round( $y );
			if ( ! empty( $box['flex'] ) ) {
				$box['height'] += (int) floor( $spare / $flex );
			}
			$y += $box['height'] + $between;
		}
		unset( $box );
		return array(
			'boxes'  => $boxes,
			'height' => $canvas_height ?? max( 1, 2 * $padding + $total ),
		);
	}

	private function draw( GDRenderer $r, array $b, int $x, int $y ): void {
		if ( isset( self::DATA_BLOCKS[ $b['type'] ] ) && $b['height'] > 0 ) {
			self::DATA_BLOCKS[ $b['type'] ]::draw( $r, $this->style, $b, $x, $y );
		} elseif ( 'card' === $b['type'] && isset( $b['children'] ) && $b['height'] > 0 ) {
			$this->draw_card( $r, $b, $x, $y );
		} elseif ( 'columns' === $b['type'] ) {
			foreach ( $b['groups'] ?? array() as $group ) {
				$left = $x + $group['x'];
				// Clip sideways only; the card or canvas bounds the bottom, where descenders hang.
				$r->with_clip( $left, $y, $left + $group['width'] - 1, $r->get_height() - 1, function () use ( $r, $group, $left, $y ): void {
					$this->draw_group( $r, $group['children'], $left, $y );
				} );
			}
		} elseif ( 'text' === $b['type'] ) {
			$color = $this->color( $r, $b['color'] );
			if ( $b['wrap'] ) {
				$r->draw_text_wrapped( $b['text'], $b['size'], $x, $y, $color, $b['font'], $b['width'], $b['line_height'], $b['align'] );
			} else {
				$offset = 'left' === $b['align'] ? 0 : (int) round( ( $b['width'] - $r->measure_text_width( $b['text'], $b['size'], $b['font'] ) ) / 2 );
				$r->draw_text( $b['text'], $b['size'], $x + $offset, $y + $b['size'], $color, $b['font'] );
			}
		} elseif ( 'image' === $b['type'] && isset( $b['path'] ) ) {
			$r->overlay_image( $b['path'], $x, $y, $b['width'], $b['height'] );
		} elseif ( 'qr' === $b['type'] ) {
			$path = TemplateHelpers::qr_image_path( $b['url'], $b['size'], $b['logo'] ?? null );
			if ( ! $path ) {
				$this->warn( $b['key'], $b['key'] . ': QR provider unavailable.' );
				return;
			}
			try {
				$r->filled_rect( $x, $y, $x + $b['width'] - 1, $y + $b['height'] - 1, $this->color( $r, $b['color'] ) );
				$r->overlay_image( $path, $x + $b['pad'], $y + $b['pad'], $b['size'], $b['size'], 100, false );
			} finally {
				wp_delete_file( $path );
			}
		} elseif ( 'row' === $b['type'] ) {
			foreach ( $b['children'] as $child ) {
				$this->draw( $r, $child, $x + $child['x'], $y + $child['y'] );
			}
		} elseif ( 'list' === $b['type'] ) {
			foreach ( $b['items'] as $i => $item ) {
				$marker = 'numbered' === $b['style'] ? ( $i + 1 ) . '.' : ( 'bullets' === $b['style'] ? '•' : '' );
				if ( '' !== $marker ) {
					$r->draw_text( $marker, $b['size'], $x, $y + $b['size'], $this->color( $r, $item['marker_color'] ), $item['font'] );
				}
				$y = $r->draw_text_wrapped( $item['text'], $b['size'], $x + $b['gutter'], $y, $this->color( $r, $item['color'] ), $item['font'], max( 1, (int) ( $b['width'] - $b['gutter'] ) ), $b['line_height'] );
			}
		} elseif ( 'divider' === $b['type'] ) {
			$r->filled_rect( $x, $y, $x + $b['width'] - 1, $y + $b['height'] - 1, $this->color( $r, $b['color'] ) );
		}
	}

	private function draw_group( GDRenderer $r, array $boxes, int $x, int $y ): void {
		foreach ( $boxes as $box ) {
			$this->draw( $r, $box, $x + $box['x'], $y + $box['y'] );
		}
	}

	private function draw_card( GDRenderer $r, array $b, int $x, int $y ): void {
		$r->supersample( $x, $y, $b['width'], $b['height'], function ( GDRenderer $layer, int $s ) use ( $b ): void {
			$w      = $layer->get_width() - 1;
			$h      = $layer->get_height() - 1;
			$radius = $b['radius'] * $s;
			$layer->draw_rounded_rect( 0, 0, $w, $h, $this->color( $layer, $b['border'] ), $radius );
			if ( $w >= 2 * $s && $h >= 2 * $s ) {
				$layer->draw_rounded_rect( $s, $s, $w - 2 * $s, $h - 2 * $s, $this->color( $layer, $b['background'] ), max( 0, (int) $radius - $s ) );
			}
		} );
		$pad = $b['pad'];
		// Descenders on the last line hang into the bottom padding.
		$r->with_clip( $x + $pad, $y + $pad, $x + $b['width'] - $pad - 1, $y + $b['height'] - 2, function () use ( $r, $b, $x, $y, $pad ): void {
			$this->draw_group( $r, $b['children'], $x + $pad, $y + $pad );
		} );
	}

	public function render( array $data, GDRenderer $renderer, array $options = array() ): array {
		$preset = (string) ( $options['preset'] ?? $this->get_default_preset() );
		$dims   = PlatformPresets::get( $preset );
		if ( ! $dims ) {
			return array();
		}
		$width  = filter_var( $data['width'] ?? $dims['width'], FILTER_VALIDATE_INT );
		$height = 'auto' === ( $data['height'] ?? null ) ? null : filter_var( $data['height'] ?? $dims['height'], FILTER_VALIDATE_INT );
		if ( ! $width || $width < 1 || $width > self::MAX_SIDE || ( null !== $height && ( ! $height || $height < 1 || $height > self::MAX_SIDE || $width * $height > self::MAX_AREA ) ) ) {
			return array();
		}
		$plan = $this->plan( $renderer, $data, $width, $height );
		if ( $plan['height'] > self::MAX_SIDE || $width * $plan['height'] > self::MAX_AREA ) {
			return array();
		}
		$renderer->create_canvas( $width, $plan['height'], $dims['dpi'] ?? null );
		if ( ! $renderer->get_image() ) {
			return array();
		}
		$renderer->fill( $this->color( $renderer, $data['background'] ?? 'background_dark' ) );
		$this->draw_group( $renderer, $plan['boxes'], 0, 0 );
		$format   = (string) ( $options['format'] ?? 'png' );
		$context  = (array) ( $options['context'] ?? array() );
		$filename = (string) ( $options['filename'] ?? 'stack.' . ( 'jpeg' === $format ? 'jpg' : 'png' ) );
		$path     = ! empty( $context['pipeline_id'] ) && ! empty( $context['flow_id'] )
			? $renderer->save_to_repository( $filename, $context, $format )
			: $renderer->save_temp( $format );
		return $path ? array( $path ) : array();
	}
}
