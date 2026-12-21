<?php
/**
 * Video render planning tests.
 *
 * @package DataMachine\Tests\Unit\Abilities\Media
 */

namespace DataMachine\Tests\Unit\Abilities\Media;

use DataMachine\Abilities\Media\VideoRenderPlan;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class VideoRenderPlanTest extends TestCase {
	public function test_source_framing_and_ordered_audio(): void {
		$plan      = VideoRenderPlan::build(
			array(
				'segments' => array(
					array(
						'kind'   => 'video',
						'in_ms'  => 250,
						'out_ms' => 1250,
					),
					array(
						'kind'        => 'image',
						'duration_ms' => 500,
					),
				),
				'output'   => array( 'fit' => 'source' ),
			),
			array( '/tmp/clip.mp4', '/tmp/still.jpg' ),
			array(
				array(
					'width'     => 640,
					'height'    => 480,
					'has_audio' => true,
				),
			)
		);
		$arguments = implode( ' ', $plan['arguments'] );
		$this->assertSame( 1500, $plan['duration_ms'] );
		$this->assertSame( 640, $plan['width'] );
		$this->assertSame( 480, $plan['height'] );
		$this->assertStringNotContainsString( 'crop=', $arguments );
		$this->assertStringContainsString( '-ss 0.250 -t 1.000 -i /tmp/clip.mp4', $arguments );
		$this->assertStringContainsString( '[0:a:0]aresample', $arguments );
		$this->assertStringContainsString( 'anullsrc=r=48000:cl=stereo,atrim=duration=0.500', $arguments );
		$this->assertStringContainsString( '[v0][a0][v1][a1]concat=n=2:v=1:a=1', $arguments );
		$this->assertSame( '', $plan['captions_ass'] );
	}

	public function test_rejects_selected_media_over_ninety_seconds(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( '90 seconds' );
		VideoRenderPlan::build( array(
			'segments' => array(
				array(
					'kind'   => 'video',
					'out_ms' => 90001,
				),
			),
		), array( '/tmp/clip.mp4' ) );
	}

	public function test_rejects_more_than_twenty_segments(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'between 1 and 20' );
		VideoRenderPlan::build( array(
			'segments' => array_fill( 0, 21, array(
				'kind'        => 'image',
				'duration_ms' => 500,
			) ),
		), array_fill( 0, 21, '/tmp/still.jpg' ) );
	}
}
