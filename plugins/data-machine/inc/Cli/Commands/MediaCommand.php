<?php
/**
 * Media CLI adapters.
 *
 * @package DataMachine\Cli\Commands
 */

namespace DataMachine\Cli\Commands;

use DataMachine\Abilities\Media\VideoRenderAbility;
use DataMachine\Cli\BaseCommand;
use DataMachine\Core\JobStatus;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

class MediaCommand extends BaseCommand {
	/**
	 * Queue a video render from a JSON edit spec.
	 *
	 * ## OPTIONS
	 *
	 * --spec=<file.json>
	 * : Local JSON edit spec.
	 *
	 * [--wait]
	 * : Run the queued action or wait for its result if a worker claimed it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine media render-video --spec=edit.json --wait
	 *
	 * @subcommand render-video
	 */
	public function render_video( array $args, array $assoc_args ): void {
		$path = $assoc_args['spec'];
		if ( ! is_file( $path ) || ! is_readable( $path ) || filesize( $path ) > 262144 ) {
			WP_CLI::error( 'Specify a readable local JSON spec (up to 256 KiB).' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Operator-supplied local CLI file.
		$spec = json_decode( (string) file_get_contents( $path ), true );
		if ( ! is_array( $spec ) || array_is_list( $spec ) ) {
			WP_CLI::error( 'The edit spec must be a JSON object.' );
		}
		$ability = wp_get_ability( 'datamachine/render-video' );
		$status  = wp_get_ability( 'datamachine/render-video-status' );
		if ( ! $ability || ! $status ) {
			WP_CLI::error( 'Video render abilities are not registered.' );
		}
		$result = $ability->execute( $spec );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		if ( ! isset( $assoc_args['wait'] ) ) {
			WP_CLI::line( (string) wp_json_encode( $result ) );
			return;
		}

		$id       = $result['job_id'];
		$deadline = microtime( true ) + 600;
		do {
			$result = $status->execute( array( 'job_id' => $id ) );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
			}
			if ( JobStatus::COMPLETED === $result['status'] ) {
				WP_CLI::line( (string) wp_json_encode( $result ) );
				return;
			}
			if ( JobStatus::isStatusFinal( $result['status'] ) ) {
				WP_CLI::error( sprintf( 'Video render job %d: %s', $id, $result['error'] ?? $result['status'] ) );
			}
			if ( JobStatus::PENDING === $result['status'] ) {
				DrainCommand::drain( array(
					'job_ids'    => array( $id ),
					'hooks'      => array( VideoRenderAbility::HOOK ),
					'limit'      => 1,
					'time_limit' => 600,
				) );
			}
			sleep( 1 );
		} while ( microtime( true ) < $deadline );
		WP_CLI::error( sprintf( 'Timed out waiting for video render job %d.', $id ) );
	}
}
