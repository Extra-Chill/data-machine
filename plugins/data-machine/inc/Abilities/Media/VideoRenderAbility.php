<?php
/**
 * Queue video renders and read their job results.
 *
 * @package DataMachine\Abilities\Media
 */

namespace DataMachine\Abilities\Media;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\ActionScheduler\GroupRegistrar;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\JobStatus;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class VideoRenderAbility {
	public const HOOK    = 'datamachine_render_video_job';
	private const SOURCE = 'video_render';

	/** Register along with the other media abilities. */
	public static function register(): void {
		$job_id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$result = array(
			'type'       => 'object',
			'properties' => array(
				'job_id'        => $job_id,
				'status'        => array( 'type' => 'string' ),
				'error'         => array( 'type' => 'string' ),
				'attachment_id' => $job_id,
				'url'           => array( 'type' => 'string' ),
				'duration_ms'   => array( 'type' => 'integer' ),
				'width'         => array( 'type' => 'integer' ),
				'height'        => array( 'type' => 'integer' ),
			),
		);
		foreach ( array(
			'render-video'        => array( 'Render Video', 'Queue an MP4 render. Poll datamachine/render-video-status with the returned job ID.', self::input_schema(), 'enqueue' ),
			'render-video-status' => array( 'Video Render Status', 'Read the state and attachment result of a queued video render.', self::object_schema( array( 'job_id' => $job_id ), array( 'job_id' ) ), 'status' ),
		) as $name => [$label, $description, $input, $method] ) {
			wp_register_ability(
				'datamachine/' . $name,
				array(
					'label'               => $label,
					'description'         => $description,
					'category'            => 'datamachine-media',
					'input_schema'        => $input,
					'output_schema'       => $result,
					'execute_callback'    => array( self::class, $method ),
					'permission_callback' => static fn() => PermissionHelper::can_manage(),
					'meta'                => array(
						'show_in_rest' => true,
						'annotations'  => array( 'readonly' => 'status' === $method ),
					),
				)
			);
		}
	}

	private static function object_schema( array $properties, array $required = array() ): array {
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		);
	}

	private static function input_schema(): array {
		$id   = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$ms   = array(
			'type'    => 'integer',
			'minimum' => 0,
			'maximum' => 2147483647,
		);
		$size = array(
			'type'       => 'integer',
			'minimum'    => 2,
			'maximum'    => 4096,
			'multipleOf' => 2,
		);
		$rgb  = array(
			'type'    => 'string',
			'pattern' => '^#[a-fA-F0-9]{6}$',
		);
		return self::object_schema(
			array(
				'segments'   => array(
					'type'     => 'array',
					'minItems' => 1,
					'maxItems' => 20,
					'items'    => self::object_schema(
						array(
							'source'      => array(
								'anyOf'       => array(
									$id,
									array(
										'type'      => 'string',
										'pattern'   => '^https?://',
										'maxLength' => 2048,
									),
								),
								'description' => 'Attachment ID or public HTTP(S) URL.',
							),
							'kind'        => array(
								'type' => 'string',
								'enum' => array( 'video', 'image' ),
							),
							'in_ms'       => $ms,
							'out_ms'      => $ms + array( 'description' => 'Defaults to the end of the video stream.' ),
							'duration_ms' => array(
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => 90000,
								'description' => 'Required for still images.',
							),
							'motion'      => array(
								'type' => 'string',
								'enum' => array( 'none', 'zoom_in', 'zoom_out', 'pan' ),
							),
						),
						array( 'source', 'kind' )
					),
				),
				'captions'   => array(
					'type'     => 'array',
					'maxItems' => 100,
					'items'    => self::object_schema(
						array(
							'text'     => array(
								'type'      => 'string',
								'maxLength' => 500,
							),
							'start_ms' => $ms,
							'end_ms'   => $ms,
							'position' => array(
								'type' => 'string',
								'enum' => array( 'top', 'center', 'bottom' ),
							),
							'style'    => self::object_schema( array(
								'font_size'  => array(
									'type'    => 'integer',
									'minimum' => 1,
									'maximum' => 300,
								),
								'color'      => $rgb,
								'background' => $rgb,
							) ),
						),
						array( 'text', 'start_ms', 'end_ms' )
					),
				),
				'output'     => self::object_schema(
					array(
						'width'  => $size + array( 'description' => 'Defaults to 1080 for cover.' ),
						'height' => $size + array( 'description' => 'Defaults to 1920 for cover.' ),
						'fps'    => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 60,
							'description' => 'Defaults to 30.',
						),
						'fit'    => array(
							'type'        => 'string',
							'enum'        => array( 'cover', 'source' ),
							'description' => 'Source uses the first segment canvas without cropping to fill.',
						),
					)
				),
				'audio'      => $id + array( 'description' => 'Optional attachment ID for a replacement audio bed.' ),
				'title'      => array(
					'type'      => 'string',
					'maxLength' => 200,
				),
				'transition' => array(
					'type' => 'string',
					'enum' => array( 'cut', 'crossfade' ),
				),
			),
			array( 'segments' )
		);
	}

	/** Validate the edit shape and enqueue source resolution and rendering. */
	public static function enqueue( array $input ): array|WP_Error {
		$unavailable = VideoRenderer::unavailable_reason();
		if ( '' !== $unavailable ) {
			return new WP_Error( 'video_render_unavailable', $unavailable, array( 'status' => 503 ) );
		}
		$total = 0;
		foreach ( $input['segments'] as &$segment ) {
			if ( is_numeric( $segment['source'] ) ) {
				$segment['source'] = (int) $segment['source'];
			}
			$duration = 'image' === $segment['kind'] ? ( $segment['duration_ms'] ?? 0 ) : ( isset( $segment['out_ms'] ) ? $segment['out_ms'] - ( $segment['in_ms'] ?? 0 ) : null );
			if ( null !== $duration && $duration <= 0 ) {
				return new WP_Error( 'invalid_segment_duration', 'Each segment must have a positive duration.', array( 'status' => 400 ) );
			}
			$total += $duration ?? 0;
		}
		unset( $segment );
		if ( $total > 90000 ) {
			return new WP_Error( 'video_too_long', 'Total video duration cannot exceed 90 seconds.', array( 'status' => 400 ) );
		}
		foreach ( $input['captions'] ?? array() as $caption ) {
			if ( $caption['end_ms'] <= $caption['start_ms'] ) {
				return new WP_Error( 'invalid_caption_duration', 'Caption end_ms must be greater than start_ms.', array( 'status' => 400 ) );
			}
		}
		if ( isset( $input['audio'] ) ) {
			$input['audio'] = (int) $input['audio'];
		}
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return new WP_Error( 'video_queue_unavailable', 'Video rendering requires Action Scheduler.', array( 'status' => 503 ) );
		}
		$jobs   = new Jobs();
		$job_id = $jobs->create_job(
			array(
				'source'      => self::SOURCE,
				'label'       => 'Render Video',
				'user_id'     => PermissionHelper::acting_user_id(),
				'agent_id'    => PermissionHelper::get_acting_agent_id(),
				'engine_data' => array( 'video_render_spec' => $input ),
			)
		);
		if ( ! $job_id ) {
			return new WP_Error( 'video_job_failed', 'Could not create the video render job.', array( 'status' => 500 ) );
		}
		try {
			$action_id = as_enqueue_async_action( self::HOOK, array( 'job_id' => $job_id ), GroupRegistrar::GROUP, true );
		} catch ( \Throwable ) {
			$action_id = 0;
		}
		if ( ! $action_id ) {
			$jobs->complete_job( $job_id, JobStatus::failed( 'Could not enqueue the video render.' )->toString() );
			return new WP_Error( 'video_queue_failed', 'Could not enqueue the video render.', array(
				'status' => 503,
				'job_id' => $job_id,
			) );
		}
		return array(
			'job_id' => $job_id,
			'status' => JobStatus::PENDING,
		);
	}

	/** Action Scheduler worker; only a winning pending-to-processing transition renders. */
	public static function run( int $job_id ): void {
		$jobs = new Jobs();
		$job  = $jobs->get_job( $job_id );
		if ( self::SOURCE !== ( $job['source'] ?? '' ) || JobStatus::PENDING !== $job['status'] ) {
			return;
		}
		$claim = $jobs->transition_job_status_result( $job_id, JobStatus::PROCESSING );
		if ( ! $claim['changed'] ) {
			return;
		}
		try {
			$result = VideoRenderer::render( $job['engine_data']['video_render_spec'], (int) $job['user_id'] );
			if ( ! $jobs->store_engine_data( $job_id, array( 'video_render_result' => $result ) ) || ! $jobs->complete_job( $job_id, JobStatus::COMPLETED ) ) {
				wp_delete_attachment( $result['attachment_id'], true );
				throw new \RuntimeException( 'Could not persist the video render result.' );
			}
		} catch ( \Throwable $error ) {
			$message = $error instanceof \RuntimeException || $error instanceof \InvalidArgumentException ? $error->getMessage() : 'Unexpected video render error.';
			$jobs->store_engine_data( $job_id, array( 'error' => $message ) );
			$jobs->complete_job( $job_id, JobStatus::failed( $message )->toString() );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Action Scheduler receives a plain-text failure reason.
			throw new \RuntimeException( $message );
		}
	}

	/** Read only the render result, never the queued source spec. */
	public static function status( array $input ): array|WP_Error {
		$id  = (int) $input['job_id'];
		$job = ( new Jobs() )->get_job( $id );
		if ( self::SOURCE !== ( $job['source'] ?? '' ) ) {
			return new WP_Error( 'video_job_not_found', 'Video render job not found.', array( 'status' => 404 ) );
		}
		$user_id  = (int) $job['user_id'];
		$agent_id = isset( $job['agent_id'] ) ? (int) $job['agent_id'] : null;
		if ( ( $user_id > 0 || $agent_id ) && ! PermissionHelper::owns_agent_resource( $agent_id, $user_id ) ) {
			return new WP_Error( 'video_job_access_denied', 'You do not have permission to read this video render job.', array( 'status' => 403 ) );
		}
		$status = $job['status'];
		$reply  = array(
			'job_id' => $id,
			'status' => $status,
		);
		if ( JobStatus::COMPLETED === $status ) {
			$reply += $job['engine_data']['video_render_result'] ?? array();
		} elseif ( JobStatus::isStatusFailure( $status ) ) {
			$reply['error'] = $job['engine_data']['error'] ?? $job['status_reason'] ?? 'Video render failed.';
		}
		return $reply;
	}
}
