<?php
/**
 * Resolve, validate and render local media in the video job worker.
 *
 * @package DataMachine\Abilities\Media
 */

namespace DataMachine\Abilities\Media;

use DataMachine\Core\FilesRepository\ImageValidator;
use DataMachine\Core\FilesRepository\MediaValidator;
use DataMachine\Core\FilesRepository\VideoValidator;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

final class VideoRenderer {
	/** Check executables on PATH, as VideoMetadata does for ffprobe. */
	public static function unavailable_reason(): string {
		if ( ! function_exists( 'exec' ) || ! function_exists( 'proc_open' ) ) {
			return 'Video rendering is unavailable: PHP must allow exec and proc_open.';
		}
		static $missing = null;
		if ( null === $missing ) {
			$missing = '';
			foreach ( array( 'ffmpeg', 'ffprobe' ) as $binary ) {
				$output = array();
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Discover a fixed system binary on PATH.
				exec( 'which ' . escapeshellarg( $binary ) . ' 2>/dev/null', $output, $code );
				if ( 0 !== $code || empty( $output ) ) {
					$missing = "Video rendering is unavailable: install {$binary} and make it available on PHP's PATH.";
					break;
				}
			}
		}
		return $missing;
	}

	/** Render a validated edit spec and import the MP4 as a Media Library attachment. */
	public static function render( array $spec, int $author_id ): array {
		$unavailable = self::unavailable_reason();
		if ( '' !== $unavailable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text job error, not HTML output.
			throw new RuntimeException( $unavailable );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$directory = trailingslashit( get_temp_dir() ) . 'datamachine-video-' . wp_generate_uuid4();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- ffmpeg needs a private local working directory.
		if ( ! mkdir( $directory, 0700 ) ) {
			throw new RuntimeException( 'Could not create a private video working directory.' );
		}

		try {
			$sources  = array();
			$metadata = array();
			$total_ms = 0;
			foreach ( $spec['segments'] as $index => $segment ) {
				$path      = self::resolve( $segment['source'], $directory . '/segment-' . $index );
				$sources[] = $path;
				$video     = 'video' === $segment['kind'];
				self::validate_file( $path, $video ? new VideoValidator() : new ImageValidator() );
				$data       = self::probe( $path );
				$metadata[] = $data;
				if ( empty( $data['width'] ) || empty( $data['height'] ) ) {
					throw new RuntimeException( 'A segment has no readable video or image stream.' );
				}
				if ( $video ) {
					$end_ms = $segment['out_ms'] ?? $data['duration_ms'];
					if ( $end_ms > $data['duration_ms'] || $end_ms <= ( $segment['in_ms'] ?? 0 ) ) {
						throw new RuntimeException( 'Video trim endpoints must fall within the source duration.' );
					}
					$spec['segments'][ $index ]['out_ms'] = $end_ms;
					$total_ms                            += $end_ms - ( $segment['in_ms'] ?? 0 );
				} else {
					$total_ms += $segment['duration_ms'];
				}
				if ( $total_ms > 90000 ) {
					throw new RuntimeException( 'Total video duration cannot exceed 90 seconds.' );
				}
			}
			if ( isset( $spec['audio'] ) ) {
				$path = self::resolve( $spec['audio'], '' );
				self::validate_file( $path, new AudioBedValidator() );
				if ( ! self::probe( $path )['has_audio'] ) {
					throw new RuntimeException( 'The audio bed has no readable audio stream.' );
				}
				$sources['audio'] = $path;
			}

			$file   = $directory . '/rendered.mp4';
			$result = self::render_file( $spec, $sources, $metadata, $directory );
			$title  = sanitize_text_field( $spec['title'] ?? 'Rendered video' );
			$name   = sanitize_file_name( $title );
			$id     = media_handle_sideload( array(
				'name'     => ( '' === $name ? 'rendered-video' : $name ) . '.mp4',
				'tmp_name' => $file,
			), 0, null, array(
				'post_title'  => $title,
				'post_author' => $author_id,
			) );
			if ( is_wp_error( $id ) ) {
				throw new RuntimeException( 'Could not import the rendered MP4: ' . $id->get_error_message() );
			}
			return array(
				'attachment_id' => $id,
				'url'           => (string) wp_get_attachment_url( $id ),
			) + $result;
		} finally {
			$temporary_files = glob( $directory . '/*' );
			foreach ( false === $temporary_files ? array() : $temporary_files as $path ) {
				wp_delete_file( $path );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the private local working directory.
			rmdir( $directory );
		}
	}

	/** Execute the plan in an isolated working directory and measure the output. */
	public static function render_file( array $spec, array $sources, array $metadata, string $directory ): array {
		$plan = VideoRenderPlan::build( $spec, $sources, $metadata );
		if ( '' !== $plan['captions_ass'] ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local ASS input for ffmpeg.
			if ( false === file_put_contents( $directory . '/captions.ass', $plan['captions_ass'] ) ) {
				throw new RuntimeException( 'Could not write the ASS caption file.' );
			}
		}
		self::run( array_merge( array( 'ffmpeg' ), $plan['arguments'], array( 'rendered.mp4' ) ), 240, $directory );
		$result = self::probe( $directory . '/rendered.mp4' );
		unset( $result['has_audio'] );
		if ( $result['duration_ms'] < 1 || $result['width'] !== $plan['width'] || $result['height'] !== $plan['height'] ) {
			throw new RuntimeException( 'Rendered MP4 did not match the requested dimensions or had no duration.' );
		}
		return $result;
	}

	/** Return display dimensions, duration and audio availability using ffprobe. */
	public static function probe( string $path ): array {
		$output = self::run( array( 'ffprobe', '-v', 'error', '-protocol_whitelist', 'file', '-format_whitelist', VideoRenderPlan::INPUT_FORMATS, '-show_entries', 'format=duration:stream=codec_type,width,height,duration:stream_disposition=attached_pic:stream_side_data=rotation', '-of', 'json', '-i', $path ), 15 );
		$data   = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
		$result = array(
			'width'       => 0,
			'height'      => 0,
			'duration_ms' => 0,
			'has_audio'   => false,
		);
		foreach ( $data['streams'] ?? array() as $stream ) {
			if ( 'audio' === $stream['codec_type'] ) {
				$result['has_audio'] = true;
			}
			if ( 'video' === $stream['codec_type'] && ! $result['width'] ) {
				if ( ! empty( $stream['disposition']['attached_pic'] ) ) {
					continue;
				}
				$rotated               = 90 === abs( (int) ( $stream['side_data_list'][0]['rotation'] ?? 0 ) ) % 180;
				$result['width']       = (int) ( $stream[ $rotated ? 'height' : 'width' ] ?? 0 );
				$result['height']      = (int) ( $stream[ $rotated ? 'width' : 'height' ] ?? 0 );
				$duration              = $stream['duration'] ?? $data['format']['duration'] ?? 0;
				$result['duration_ms'] = (int) round( 1000 * (float) $duration );
			}
		}
		return $result;
	}

	private static function resolve( int|string $source, string $destination ): string {
		if ( is_int( $source ) ) {
			$path = 'attachment' === get_post_type( $source ) ? get_attached_file( $source ) : false;
			$path = is_string( $path ) ? realpath( $path ) : false;
			if ( ! $path || ! is_file( $path ) ) {
				throw new RuntimeException( 'A source attachment is not available as a local file.' );
			}
			return $path;
		}

		// Stream with WordPress's safe URL/redirect validation and a download cap.
		$max_bytes = wp_max_upload_size();
		$response  = wp_safe_remote_get( $source, array(
			'timeout'             => 20,
			'stream'              => true,
			'filename'            => $destination,
			'limit_response_size' => $max_bytes + 1,
		) );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) || ! is_file( $destination ) ) {
			throw new RuntimeException( 'Could not download a video segment source.' );
		}
		return $destination;
	}

	private static function validate_file( string $path, MediaValidator $validator ): void {
		$result = $validator->validate_repository_file( $path );
		if ( ! $result['valid'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text job error, not HTML output.
			throw new RuntimeException( implode( '; ', $result['errors'] ) );
		}
	}

	/**
	 * Run a local executable with no shell, bounded diagnostics and a wall-clock deadline.
	 *
	 * @param non-empty-list<string> $argv Executable name followed by its arguments.
	 */
	private static function run( array $argv, int $timeout, ?string $directory = null ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Argument vector bypasses shell parsing and allows a render timeout.
		$process = proc_open( $argv, array( array( 'file', '/dev/null', 'r' ), array( 'pipe', 'w' ), array( 'redirect', 1 ) ), $pipes, $directory ); // @phpstan-ignore argument.type (PHP requires an integer redirect target, which the descriptor stub does not cover.)
		if ( ! is_resource( $process ) ) {
			throw new RuntimeException( 'Could not start the media processing executable.' );
		}
		stream_set_blocking( $pipes[1], false );
		$deadline = microtime( true ) + $timeout;
		$output   = '';
		try {
			while ( true ) {
				$output .= (string) stream_get_contents( $pipes[1], 65536 );
				if ( strlen( $output ) > 262144 || microtime( true ) > $deadline ) {
					proc_terminate( $process, 9 );
					throw new RuntimeException( $argv[0] . ' exceeded its time or diagnostics limit.' );
				}
				$status = proc_get_status( $process );
				if ( ! $status['running'] ) {
					if ( 0 !== $status['exitcode'] ) {
						throw new RuntimeException( $argv[0] . ' failed to process media. Check source integrity and ffmpeg support for H.264, AAC and libass.' );
					}
					return $output . (string) stream_get_contents( $pipes[1], 65536 );
				}
				usleep( 20000 );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- This is the subprocess pipe, not a file.
			fclose( $pipes[1] );
			proc_close( $process );
		}
	}
}
