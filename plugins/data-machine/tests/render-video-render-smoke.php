<?php
/** Optional real ffmpeg/ffprobe render smoke. */
declare( strict_types=1 );

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone temporary fixture files and diagnostics without WordPress.

use DataMachine\Abilities\Media\VideoRenderer;

define( 'ABSPATH', __DIR__ . '/' );
require_once dirname( __DIR__ ) . '/inc/Abilities/Media/VideoRenderPlan.php';
require_once dirname( __DIR__ ) . '/inc/Abilities/Media/VideoRenderer.php';

$missing = VideoRenderer::unavailable_reason();
if ( '' !== $missing ) {
	echo 'SKIP: ' . $missing . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI smoke output.
	exit( 0 );
}
$dir = sys_get_temp_dir() . '/datamachine-render-' . bin2hex( random_bytes( 5 ) );
if ( ! mkdir( $dir, 0700 ) ) {
	throw new RuntimeException( 'Unable to create render smoke directory.' );
}
try {
	$paths    = array( $dir . '/one.mp4', $dir . '/still.jpg', $dir . '/three.mp4' );
	$commands = array(
		'ffmpeg -v error -f lavfi -i color=c=red:s=320x240:d=2 -f lavfi -i sine=frequency=440:duration=2 -c:a aac -c:v libx264 -pix_fmt yuv420p -y ' . escapeshellarg( $paths[0] ),
		'ffmpeg -v error -filter_threads 1 -f lavfi -i color=c=green:s=320x240 -frames:v 1 -threads 1 -y ' . escapeshellarg( $paths[1] ),
		'ffmpeg -v error -f lavfi -i color=c=blue:s=320x240:d=1 -an -c:v libx264 -pix_fmt yuv420p -y ' . escapeshellarg( $paths[2] ),
	);
	foreach ( $commands as $command ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Generate local media fixtures with ffmpeg.
		exec( $command, $output, $exit_code );
		if ( 0 !== $exit_code ) {
			throw new RuntimeException( 'Failed to generate render smoke input.' );
		}
	}
	$spec    = array(
		'segments' => array(
			array(
				'kind'   => 'video',
				'in_ms'  => 500,
				'out_ms' => 1500,
			),
			array(
				'kind'        => 'image',
				'duration_ms' => 1000,
				'motion'      => 'pan',
			),
			array(
				'kind'   => 'video',
				'out_ms' => 1000,
			),
		),
		'captions' => array(
			array(
				'text'     => 'Rendered caption',
				'start_ms' => 0,
				'end_ms'   => 1000,
				'position' => 'center',
			),
		),
		'output'   => array(
			'width'  => 180,
			'height' => 320,
			'fps'    => 10,
		),
	);
	$sources = array_map( array( VideoRenderer::class, 'probe' ), $paths );
	foreach ( array(
		array(
			'cut',
			array(
				'width'  => 180,
				'height' => 320,
			),
			3000,
		),
		array( 'crossfade', array( 'fit' => 'source' ), 2000 ),
	) as [$transition, $framing, $duration] ) {
		$spec['transition'] = $transition;
		$spec['output']     = $framing + array( 'fps' => 10 );
		$result             = VideoRenderer::render_file( $spec, $paths, $sources, $dir );
		$metadata           = VideoRenderer::probe( $dir . '/rendered.mp4' );
		if ( ( $framing['width'] ?? 320 ) !== $result['width'] || ( $framing['height'] ?? 240 ) !== $result['height'] || abs( $result['duration_ms'] - $duration ) > 120 || ! $metadata['has_audio'] ) {
			throw new RuntimeException( 'Rendered output did not match expected dimensions, duration or audio: ' . json_encode( $metadata ) );
		}
		echo 'PASS: three-segment ' . $transition . " render has expected dimensions, duration and audio.\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI smoke output.
	}
} finally {
	foreach ( glob( $dir . '/*' ) as $fixture_path ) {
		unlink( $fixture_path );
	}
	rmdir( $dir );
}
