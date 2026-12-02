<?php
/**
 * Google Drive ability errors.
 *
 * @package DataMachineBusiness
 */

namespace DataMachineBusiness\Abilities\GoogleDrive;

defined( 'ABSPATH' ) || exit;

final class DriveFailure {

	public static function create( string $code, string $message, int $status, array $logs ): \WP_Error {
		$logs[] = array(
			'level'   => 'error',
			'message' => $message,
		);
		return new \WP_Error( $code, $message, array(
			'status' => $status,
			'logs'   => $logs,
		) );
	}

	public static function from_error( \WP_Error $error, int $default_status, array $logs ): \WP_Error {
		$code   = (string) $error->get_error_code();
		$status = match ( $code ) {
			'googledrive_not_found' => 404,
			'googledrive_unauthorized' => 401,
			'googledrive_forbidden', 'googledrive_scope_missing' => 403,
			'googledrive_rate_limited', 'googledrive_auth_unavailable' => 503,
			'googledrive_move_failed' => 500,
			'googledrive_invalid_destination' => 400,
			default => $default_status,
		};
		return self::create( $code, $error->get_error_message(), $status, $logs );
	}
}
