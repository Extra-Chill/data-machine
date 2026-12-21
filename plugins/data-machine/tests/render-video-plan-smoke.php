<?php
/** Pure video render-plan contract smoke. */
declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . '/' );
require_once dirname( __DIR__ ) . '/inc/Abilities/Media/VideoRenderPlan.php';

$spec             = array(
	'segments' => array(
		array(
			'source' => 1,
			'kind'   => 'video',
			'in_ms'  => 1000,
			'out_ms' => 2000,
		),
		array(
			'source'      => 2,
			'kind'        => 'image',
			'duration_ms' => 1000,
			'motion'      => 'zoom_in',
		),
		array(
			'source' => 3,
			'kind'   => 'video',
			'in_ms'  => 500,
			'out_ms' => 1500,
			'motion' => 'zoom_out',
		),
	),
	'captions' => array(
		array(
			'text'     => 'Hello',
			'start_ms' => 500,
			'end_ms'   => 1500,
			'position' => 'top',
			'style'    => array(
				'font_size'  => 42,
				'color'      => '#ff8000',
				'background' => '#000000',
			),
		),
	),
	'audio'    => 4,
);
$plan             = \DataMachine\Abilities\Media\VideoRenderPlan::build( $spec, array(
	'/tmp/one.mp4',
	'/tmp/two.jpg',
	'/tmp/three.mp4',
	'audio' => '/tmp/audio.wav',
) );
$args             = implode( ' ', $plan['arguments'] );
$spec_without_bed = $spec;
unset( $spec_without_bed['audio'] );
$spec_without_bed['output'] = array( 'fit' => 'source' );
$source_plan                = \DataMachine\Abilities\Media\VideoRenderPlan::build(
	$spec_without_bed,
	array( '/tmp/one.mp4', '/tmp/two.jpg', '/tmp/three.mp4' ),
	array(
		array(
			'width'     => 640,
			'height'    => 480,
			'has_audio' => true,
		),
		array(),
		array( 'has_audio' => false ),
	)
);
$source_args                = implode( ' ', $source_plan['arguments'] );
$checks                     = array(
	'source framing'                       => 640 === $source_plan['width'] && 480 === $source_plan['height'] && ! str_contains( $source_args, 'crop=' ) && str_contains( $source_args, 'pad=640:480' ),
	'ordered video/audio pairs'            => str_contains( $source_args, '[v0][a0][v1][a1][v2][a2]concat=n=3:v=1:a=1[joined][outa]' ),
	'source audio mapping'                 => str_contains( $source_args, '[0:a:0]aresample' ) && ! str_contains( $source_args, '[2:a:0]' ) && str_contains( $source_args, '-map [outa]' ) && str_contains( $source_args, '-c:a aac' ),
	'image and silent clip audio'          => 2 === substr_count( $source_args, 'anullsrc=r=48000:cl=stereo' ),
	'replacement bed'                      => str_contains( $args, 'concat=n=3:v=1:a=0' ) && str_contains( $args, '[3:a:0]apad' ) && ! str_contains( $args, '[0:a:0]' ),
	'caption styling and filter'           => str_contains( $args, 'subtitles=filename=captions.ass' ) && str_contains( $plan['captions_ass'], '\\fs42\\1c&H0080ff&' ),
	'segment input order'                  => strpos( $args, '/tmp/one.mp4' ) < strpos( $args, '/tmp/two.jpg' ) && strpos( $args, '/tmp/two.jpg' ) < strpos( $args, '/tmp/three.mp4' ),
	'video trim offsets'                   => strpos( $args, '-ss 1.000 -t 1.000' ) !== false && strpos( $args, '-ss 0.500 -t 1.000' ) !== false,
	'image motion and duration'            => str_contains( $args, '1+on*0.0015' ) && str_contains( $args, '1.5-on*0.0015' ) && str_contains( $args, 'trim=end_frame=1,loop=loop=-1:size=1' ) && strpos( $args, "':d=1:" ) !== false,
	'cover crop to default portrait frame' => strpos( $args, 'scale=1080:1920:force_original_aspect_ratio=increase,crop=1080:1920' ) !== false,
	'audio trim and fade'                  => strpos( $args, 'atrim=duration=3.000,afade=' ) !== false,
	'ASS caption timing and position'      => strpos( $plan['captions_ass'], '0:00:00.50,0:00:01.50' ) !== false && strpos( $plan['captions_ass'], '{\\an8' ) !== false,
	'planned bounded duration'             => 3000 === $plan['duration_ms'],
);
foreach ( $checks as $name => $passed ) {
	echo ( $passed ? 'PASS: ' : 'FAIL: ' ) . $name . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI smoke output.
	if ( ! $passed ) {
		exit( 1 );
	}
}
