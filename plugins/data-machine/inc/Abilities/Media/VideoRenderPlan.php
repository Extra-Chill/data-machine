<?php
/**
 * Pure ffmpeg argument planning for video rendering.
 *
 * @package DataMachine\Abilities\Media
 */

namespace DataMachine\Abilities\Media;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

final class VideoRenderPlan {
	// Media demuxers only: never interpret a source as a playlist or concat script.
	public const INPUT_FORMATS = 'mov,mp4,m4a,3gp,3g2,mj2,matroska,webm,avi,asf,mpeg,mpegts,mpegvideo,jpeg_pipe,png_pipe,webp_pipe,gif,mp3,aac,wav,ogg,flac';
	/**
	 * Build the ordered arguments and caption content. The caller writes nonempty
	 * captions_ass to captions.ass in ffmpeg's working directory.
	 *
	 * @param array $spec Edit spec, with omitted video endpoints resolved.
	 * @param array $sources Ordered paths (plus optional 'audio' bed path).
	 * @param array $metadata Ordered source dimensions and has_audio flags.
	 * @return array{arguments: list<string>, duration_ms: int, width: int, height: int, captions_ass: string}
	 */
	public static function build( array $spec, array $sources, array $metadata = array() ): array {
		$segments = $spec['segments'] ?? array();
		if ( ! is_array( $segments ) || ! array_is_list( $segments ) || count( $segments ) < 1 || count( $segments ) > 20 ) {
			throw new InvalidArgumentException( 'segments must contain between 1 and 20 items.' );
		}

		$output     = $spec['output'] ?? array();
		$fit_source = 'source' === ( $output['fit'] ?? 'cover' );
		$width      = (int) ( $fit_source ? ( $metadata[0]['width'] ?? 0 ) : ( $output['width'] ?? 1080 ) );
		$height     = (int) ( $fit_source ? ( $metadata[0]['height'] ?? 0 ) : ( $output['height'] ?? 1920 ) );
		$fps        = (int) ( $output['fps'] ?? 30 );
		// yuv420p needs even dimensions. Source mode pads odd edges by one pixel.
		$width  += $fit_source ? $width % 2 : 0;
		$height += $fit_source ? $height % 2 : 0;
		if ( $width < 2 || $height < 2 || $width > 4096 || $height > 4096 || $width % 2 || $height % 2 || $fps < 1 || $fps > 60 ) {
			throw new InvalidArgumentException( 'Output needs even dimensions from 2 to 4096 and fps from 1 to 60.' );
		}

		$args      = array( '-y', '-nostdin', '-v', 'error', '-filter_complex_threads', '2' );
		$filters   = array();
		$durations = array();
		$bed       = ! empty( $spec['audio'] );
		foreach ( $segments as $index => $segment ) {
			$path = $sources[ $index ] ?? '';
			if ( ! is_string( $path ) || '' === $path ) {
				throw new InvalidArgumentException( 'Every segment requires a resolved source path.' );
			}
			$kind = $segment['kind'] ?? '';
			if ( ! in_array( $kind, array( 'video', 'image' ), true ) ) {
				throw new InvalidArgumentException( 'Segment kind must be video or image.' );
			}
			$in_ms       = (int) ( $segment['in_ms'] ?? 0 );
			$duration_ms = 'image' === $kind ? (int) ( $segment['duration_ms'] ?? 0 ) : (int) ( $segment['out_ms'] ?? 0 ) - $in_ms;
			if ( $in_ms < 0 || $duration_ms < 1 ) {
				throw new InvalidArgumentException( 'Each segment must have a positive duration and nonnegative start.' );
			}
			$durations[] = $duration_ms;
			if ( array_sum( $durations ) > 90000 ) {
				throw new InvalidArgumentException( 'Total video duration cannot exceed 90 seconds.' );
			}
			$seconds = self::seconds( $duration_ms );
			$args    = array_merge( $args, array( '-protocol_whitelist', 'file', '-format_whitelist', self::INPUT_FORMATS ) );
			if ( 'image' === $kind ) {
				// Decode a single still (also works for the first frame of GIF/WebP).
				$args = array_merge( $args, array( '-i', $path ) );
			} else {
				$args = array_merge( $args, array( '-ss', self::seconds( $in_ms ), '-t', $seconds, '-i', $path ) );
			}

			$framing = sprintf( 'scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d', $width, $height, $width, $height );
			if ( $fit_source ) {
				$framing = sprintf( "scale=w='min(iw,%d)':h='min(ih,%d)':force_original_aspect_ratio=decrease,pad=%d:%d:(ow-iw)/2:(oh-ih)/2", $width, $height, $width, $height );
			}
			$filter = sprintf( '[%d:V:0]', $index );
			if ( 'image' === $kind ) {
				$filter .= 'trim=end_frame=1,loop=loop=-1:size=1,setpts=N/(' . $fps . '*TB),';
			}
			$filter .= $framing . ',setsar=1,fps=' . $fps;
			$motion  = $segment['motion'] ?? 'none';
			if ( 'none' !== $motion ) {
				$zoom    = 'zoom_in' === $motion ? 'min(1+on*0.0015,1.5)' : ( 'zoom_out' === $motion ? 'max(1.5-on*0.0015,1)' : '1.15' );
				$x       = 'pan' === $motion ? sprintf( '(iw-iw/zoom)*min(on/%d,1)', max( 1, (int) ceil( $duration_ms * $fps / 1000 ) - 1 ) ) : '(iw-iw/zoom)/2';
				$filter .= sprintf( ",zoompan=z='%s':x='%s':y='(ih-ih/zoom)/2':d=1:s=%dx%d:fps=%d", $zoom, $x, $width, $height, $fps );
			}
			$filters[] = $filter . sprintf( ',tpad=stop_mode=clone:stop_duration=%s,trim=duration=%s,setpts=PTS-STARTPTS,format=yuv420p[v%d]', $seconds, $seconds, $index );
			if ( ! $bed ) {
				$audio = 'anullsrc=r=48000:cl=stereo';
				if ( 'video' === $kind && ( $metadata[ $index ]['has_audio'] ?? true ) ) {
					$audio = sprintf( '[%d:a:0]aresample=48000:async=1:first_pts=0,aformat=channel_layouts=stereo,apad', $index );
				}
				$filters[] = $audio . sprintf( ',atrim=duration=%s,asetpts=PTS-STARTPTS[a%d]', $seconds, $index );
			}
		}

		$total_ms = array_sum( $durations );
		if ( 'crossfade' === ( $spec['transition'] ?? 'cut' ) && count( $segments ) > 1 ) {
			$fade_ms = min( 500, intdiv( min( $durations ), 2 ) );
			if ( $fade_ms * $fps < 1000 ) {
				throw new InvalidArgumentException( 'Segments are too short for a crossfade at the selected fps.' );
			}
			$total_ms = $durations[0];
			$last     = count( $segments ) - 1;
			for ( $i = 1; $i <= $last; ++$i ) {
				$previous  = 1 === $i ? 'v0' : 'vx' . ( $i - 1 );
				$next      = $i === $last ? 'joined' : 'vx' . $i;
				$filters[] = sprintf( '[%s][v%d]xfade=duration=%s:offset=%s,format=yuv420p[%s]', $previous, $i, self::seconds( $fade_ms ), self::seconds( $total_ms - $fade_ms ), $next );
				if ( ! $bed ) {
					$previous  = 1 === $i ? 'a0' : 'ax' . ( $i - 1 );
					$next      = $i === $last ? 'outa' : 'ax' . $i;
					$filters[] = sprintf( '[%s][a%d]acrossfade=d=%s[%s]', $previous, $i, self::seconds( $fade_ms ), $next );
				}
				$total_ms += $durations[ $i ] - $fade_ms;
			}
		} else {
			$concat = '';
			foreach ( array_keys( $segments ) as $index ) {
				$concat .= '[v' . $index . ']' . ( $bed ? '' : '[a' . $index . ']' );
			}
			$filters[] = $concat . 'concat=n=' . count( $segments ) . ':v=1:a=' . ( $bed ? '0[joined]' : '1[joined][outa]' );
		}
		if ( $bed ) {
			$audio = $sources['audio'] ?? '';
			if ( '' === $audio ) {
				throw new InvalidArgumentException( 'Audio requires a resolved source path.' );
			}
			$args      = array_merge( $args, array( '-protocol_whitelist', 'file', '-format_whitelist', self::INPUT_FORMATS, '-i', $audio ) );
			$filters[] = sprintf( '[%d:a:0]apad,atrim=duration=%s,afade=t=out:st=%s:d=%s[outa]', count( $segments ), self::seconds( $total_ms ), self::seconds( max( 0, $total_ms - 1000 ) ), self::seconds( min( 1000, $total_ms ) ) );
		}
		$captions  = self::captions_ass( $spec['captions'] ?? array(), $width, $height );
		$filters[] = '[joined]' . ( '' !== $captions ? 'subtitles=filename=captions.ass,' : '' ) . 'format=yuv420p[outv]';
		$args      = array_merge( $args, array( '-filter_complex', implode( ';', $filters ), '-map', '[outv]', '-map', '[outa]', '-map_metadata', '-1', '-map_chapters', '-1', '-c:a', 'aac', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', '-r', (string) $fps, '-t', self::seconds( $total_ms ) ) );
		return array(
			'arguments'    => $args,
			'duration_ms'  => $total_ms,
			'width'        => $width,
			'height'       => $height,
			'captions_ass' => $captions,
		);
	}

	private static function seconds( int $milliseconds ): string {
		return sprintf( '%.3F', $milliseconds / 1000 );
	}

	private static function captions_ass( array $captions, int $width, int $height ): string {
		if ( ! $captions ) {
			return '';
		}
		$margin = max( 2, (int) ( $width / 18 ) );
		$size   = max( 8, (int) ( $width / 22.5 ) );
		$ass    = "[Script Info]\nScriptType: v4.00+\nWrapStyle: 0\nPlayResX: {$width}\nPlayResY: {$height}\n[V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\nStyle: Default,Arial,{$size},&H00FFFFFF,&H00FFFFFF,&H80000000,&H80000000,0,0,0,0,100,100,0,0,3,1,0,2,{$margin},{$margin},{$margin},1\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
		foreach ( $captions as $caption ) {
			$position = array(
				'bottom' => 2,
				'top'    => 8,
				'center' => 5,
			)[ $caption['position'] ?? 'bottom' ] ?? 2;
			$start    = max( 0, (int) ( $caption['start_ms'] ?? 0 ) );
			$end      = max( $start, (int) ( $caption['end_ms'] ?? $start ) );
			$style    = $caption['style'] ?? array();
			$tags     = '\\an' . $position;
			if ( isset( $style['font_size'] ) ) {
				$tags .= '\\fs' . max( 1, min( 300, (int) $style['font_size'] ) );
			}
			foreach ( array(
				'color'      => '1',
				'background' => '3',
			) as $key => $channel ) {
				if ( preg_match( '/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/iD', $style[ $key ] ?? '', $rgb ) ) {
					$tags .= '\\' . $channel . 'c&H' . $rgb[3] . $rgb[2] . $rgb[1] . '&\\' . $channel . 'a&H00&';
				}
			}
			// Keep user text out of ASS override blocks and dialogue record syntax.
			$text = str_replace( array( '\\', '{', '}', "\r\n", "\r", "\n", "\0" ), array( '＼', '｛', '｝', '\\N', '\\N', '\\N', '' ), (string) ( $caption['text'] ?? '' ) );
			$ass .= sprintf( "Dialogue: 0,%s,%s,Default,,0,0,0,,{%s}%s\n", self::ass_time( $start ), self::ass_time( $end ), $tags, $text );
		}
		return $ass;
	}

	private static function ass_time( int $milliseconds ): string {
		return sprintf( '%d:%02d:%02d.%02d', intdiv( $milliseconds, 3600000 ), intdiv( $milliseconds % 3600000, 60000 ), intdiv( $milliseconds % 60000, 1000 ), intdiv( $milliseconds % 1000, 10 ) );
	}
}
