<?php
/**
 * Media Library upload ability for signed-in people.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;

// phpcs:disable WordPress.Files.FileName.InvalidClassFileName -- Ability registration file.
defined( 'ABSPATH' ) || exit;

add_action(
	'wp_abilities_api_init',
	static function (): void {
		if ( wp_has_ability( 'agents/upload-file' ) ) {
			return;
		}

		$string = array(
			'type'      => 'string',
			'minLength' => 1,
		);
		wp_register_ability(
			'agents/upload-file',
			array(
				'label'               => 'Upload File',
				'description'         => 'Saves a file to the WordPress Media Library as the signed-in user. Takes a file name and base64 data. WordPress determines the media type. Returns the attachment ID, URL, file name, media type, and size in bytes. Anyone with the URL can access the file.',
				'category'            => 'agents-api',
				'input_schema'        => agents_channel_object_schema(
					array(
						'filename' => $string,
						'data'     => $string,
					),
					array( 'filename', 'data' )
				),
				'output_schema'       => agents_channel_object_schema(
					array(
						'attachment_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'url'           => $string,
						'filename'      => $string,
						'media_type'    => $string,
						'size'          => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					array( 'attachment_id', 'url', 'filename', 'media_type', 'size' )
				),
				'permission_callback' => __NAMESPACE__ . '\\agents_upload_file_permission',
				'execute_callback'    => __NAMESPACE__ . '\\agents_upload_file',
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}
);

/**
 * Require a person with the same capability used by core media uploads.
 *
 * @param array<string,mixed> $input Ability input.
 */
function agents_upload_file_permission( array $input ): true|\WP_Error {
	// Keep the file data out of the principal resolver's request context.
	if ( null === WP_Agent_Ability_Dispatcher::current_model_call()
		&& agents_invite_user_id( array_intersect_key( $input, array( 'principal' => true ) ) ) > 0
		&& current_user_can( 'upload_files' ) ) {
		return true;
	}

	return new \WP_Error( 'agents_upload_file_forbidden', 'Only signed-in users with permission to upload files can use this ability.', array( 'status' => rest_authorization_required_code() ) );
}

/**
 * Validate and sideload the decoded file through the Media Library.
 *
 * @param array{filename:string,data:string} $input Ability input.
 * @return array{attachment_id:int,url:string,filename:string,media_type:string,size:int}|\WP_Error
 */
function agents_upload_file( array $input ): array|\WP_Error {
	$encoded = $input['data'];
	$limit   = wp_max_upload_size();
	// Bound the decoded size without allocating a second copy of the payload.
	$padding = str_ends_with( $encoded, '==' ) ? 2 : ( str_ends_with( $encoded, '=' ) ? 1 : 0 );
	if ( intdiv( strlen( $encoded ) * 3, 4 ) - $padding > $limit ) {
		return new \WP_Error( 'agents_upload_file_too_large', 'The file exceeds the site upload size limit.', array( 'status' => 413 ) );
	}

	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode file bytes for WordPress's upload checks.
	$data = base64_decode( $encoded, true );
	if ( false === $data || '' === $data ) {
		return new \WP_Error( 'agents_upload_file_invalid_data', 'The file data must be non-empty base64.', array( 'status' => 400 ) );
	}

	$filename = sanitize_file_name( wp_basename( $input['filename'] ) );
	if ( ! function_exists( 'wp_handle_sideload' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	if ( ! function_exists( 'media_handle_sideload' ) ) {
		require_once ABSPATH . 'wp-admin/includes/media.php';
	}
	if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	$temporary = wp_tempnam( $filename );
	if ( ! $temporary ) {
		return new \WP_Error( 'agents_upload_file_failed', 'Could not create a temporary file.', array( 'status' => 500 ) );
	}

	add_filter( 'upload_mimes', __NAMESPACE__ . '\\agents_upload_file_mimes' );
	add_filter( 'wp_check_filetype_and_ext', __NAMESPACE__ . '\\agents_upload_file_markdown_type', 10, 5 );
	try {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write only to the local file created by wp_tempnam().
		if ( file_put_contents( $temporary, $data ) !== strlen( $data ) ) {
			return new \WP_Error( 'agents_upload_file_failed', 'Could not write the temporary file.', array( 'status' => 500 ) );
		}
		unset( $data );

		$type = wp_check_filetype_and_ext( $temporary, $filename );
		if ( ! $type['ext'] || ! $type['type'] ) {
			return new \WP_Error( 'agents_upload_file_invalid_type', 'This file type is not allowed, or the file does not match its extension.', array( 'status' => 400 ) );
		}

		$attachment_id = media_handle_sideload(
			array(
				'name'     => $filename,
				'tmp_name' => $temporary,
				'type'     => $type['type'],
			),
			0
		);
		if ( is_wp_error( $attachment_id ) ) {
			return new \WP_Error( 'agents_upload_file_failed', $attachment_id->get_error_message(), array( 'status' => 500 ) );
		}
	} finally {
		remove_filter( 'upload_mimes', __NAMESPACE__ . '\\agents_upload_file_mimes' );
		remove_filter( 'wp_check_filetype_and_ext', __NAMESPACE__ . '\\agents_upload_file_markdown_type', 10 );
		if ( is_file( $temporary ) ) {
			wp_delete_file( $temporary );
		}
	}

	// The file WordPress serves, which can be a scaled or converted copy of an uploaded image.
	$url  = wp_get_attachment_url( $attachment_id );
	$path = get_attached_file( $attachment_id );
	if ( ! $url || ! $path ) {
		return new \WP_Error( 'agents_upload_file_failed', 'Could not get the uploaded attachment.', array( 'status' => 500 ) );
	}

	return array(
		'attachment_id' => $attachment_id,
		'url'           => $url,
		'filename'      => wp_basename( $path ),
		'media_type'    => (string) get_post_mime_type( $attachment_id ),
		'size'          => (int) filesize( $path ),
	);
}

/**
 * Accept Markdown, which core doesn't list, for this ability's uploads only.
 *
 * @param array<string,string> $mimes Allowed media types by extension pattern.
 * @return array<string,string>
 */
function agents_upload_file_mimes( array $mimes ): array {
	return $mimes + array( 'md|markdown' => 'text/markdown' );
}

/**
 * Core refuses Markdown whose content is detected as another text type, such as text/plain.
 *
 * @param array<string,mixed>       $type      Core's result.
 * @param string                    $file      File path.
 * @param string                    $filename  File name.
 * @param array<string,string>|null $mimes     Allowed media types.
 * @param string|false              $real_mime Type detected from the content.
 * @return array<string,mixed>
 */
function agents_upload_file_markdown_type( array $type, string $file, string $filename, ?array $mimes, string|false $real_mime ): array {
	unset( $file, $mimes );
	$extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
	if ( in_array( $extension, array( 'md', 'markdown' ), true ) && is_string( $real_mime ) && str_starts_with( $real_mime, 'text/' ) ) {
		$type['ext']  = $extension;
		$type['type'] = 'text/markdown';
	}
	return $type;
}
