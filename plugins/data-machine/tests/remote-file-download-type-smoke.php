<?php
/**
 * Smoke test: remote downloads are type-checked before they are stored,
 * and upload-media never leaves a repository copy behind when the Media
 * Library import fails.
 *
 * Run with: php tests/remote-file-download-type-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace {
	$rfd_root = sys_get_temp_dir() . '/dm-rfd-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
	foreach ( array( 'file.php', 'media.php', 'image.php' ) as $rfd_include ) {
		@mkdir( $rfd_root . '/wp-admin/includes', 0777, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		file_put_contents( $rfd_root . '/wp-admin/includes/' . $rfd_include, "<?php\n" );
	}
	define( 'ABSPATH', $rfd_root . '/' );

	class WP_Error {
		private $code;
		private $message;
		public function __construct( $code = '', $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
	}
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function apply_filters( $hook, $value ) {
		return $value;
	}
	function do_action() {
	}
	function esc_url_raw( $url ) {
		return $url;
	}
	function sanitize_file_name( $name ) {
		return preg_replace( '/[^A-Za-z0-9._-]/', '', basename( (string) $name ) );
	}
	function sanitize_key( $key ) {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
	}
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- stub.
	}
	function trailingslashit( $path ) {
		return rtrim( $path, '/' ) . '/';
	}
	function wp_upload_dir() {
		return array(
			'basedir' => ABSPATH . 'uploads',
			'baseurl' => 'https://site.example/wp-content/uploads',
		);
	}
	function wp_mkdir_p( $dir ) {
		return is_dir( $dir ) || mkdir( $dir, 0777, true );
	}
	function wp_delete_file( $file ) {
		return @unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}
	function wp_max_upload_size() {
		return 8 * 1024 * 1024;
	}
	function wp_get_mime_types() {
		return array(
			'jpg|jpeg|jpe' => 'image/jpeg',
			'gif'          => 'image/gif',
			'png'          => 'image/png',
			'webp'         => 'image/webp',
			'mp4|m4v'      => 'video/mp4',
			'txt|asc|c'    => 'text/plain',
			'htm|html'     => 'text/html',
			'js'           => 'application/javascript',
			'pdf'          => 'application/pdf',
		);
	}
	function wp_check_filetype( $filename, $mimes = null ) {
		$mimes = $mimes ?? wp_get_mime_types();
		$type  = false;
		$ext   = false;
		foreach ( $mimes as $ext_preg => $mime_match ) {
			if ( preg_match( '!\.(' . $ext_preg . ')$!i', $filename, $m ) ) {
				$type = $mime_match;
				$ext  = $m[1];
				break;
			}
		}
		return compact( 'ext', 'type' );
	}
	function wp_get_image_mime( $file ) {
		$info = @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return $info['mime'] ?? false;
	}
	/** Mirrors the parts of core's wp_check_filetype_and_ext() this test relies on. */
	function wp_check_filetype_and_ext( $file, $filename, $mimes = null ) {
		$proper_filename = false;
		$check           = wp_check_filetype( $filename, $mimes );
		$ext             = $check['ext'];
		$type            = $check['type'];
		$real_mime       = false;
		if ( $type && str_starts_with( $type, 'image/' ) ) {
			$real_mime = wp_get_image_mime( $file );
			$map       = array(
				'image/jpeg' => 'jpg',
				'image/png'  => 'png',
				'image/gif'  => 'gif',
			);
			if ( $real_mime && $real_mime !== $type && isset( $map[ $real_mime ] ) ) {
				$parts = explode( '.', $filename );
				array_pop( $parts );
				$parts[]         = $map[ $real_mime ];
				$proper_filename = implode( '.', $parts );
				$check           = wp_check_filetype( $proper_filename, $mimes );
				$ext             = $check['ext'];
				$type            = $check['type'];
			}
		}
		if ( $type && ! $real_mime ) {
			$finfo     = finfo_open( FILEINFO_MIME_TYPE );
			$real_mime = finfo_file( $finfo, $file );
			$major     = static fn( $m ) => substr( $m, 0, strcspn( $m, '/' ) );
			if ( in_array( $major( $real_mime ), array( 'video', 'audio' ), true ) ) {
				if ( $major( $real_mime ) !== $major( $type ) ) {
					$type = false;
					$ext  = false;
				}
			} elseif ( $real_mime !== $type ) {
				$type = false;
				$ext  = false;
			}
		}
		return compact( 'ext', 'type', 'proper_filename' );
	}

	$GLOBALS['rfd_download_source'] = '';
	$GLOBALS['rfd_downloads']       = array();
	function download_url( $url, $timeout = 300 ) {
		$GLOBALS['rfd_downloads'][] = $url;
		$temp                       = tempnam( sys_get_temp_dir(), 'rfd' );
		file_put_contents( $temp, $GLOBALS['rfd_download_source'] );
		return $temp;
	}

	class WP_Filesystem_Base {
		public function copy( $from, $to, $overwrite = false ) {
			return copy( $from, $to );
		}
	}
	function WP_Filesystem() {
		$GLOBALS['wp_filesystem'] = new WP_Filesystem_Base();
		return true;
	}

	$GLOBALS['rfd_sideload'] = null;
	function media_handle_sideload( $file_array, $post_id ) {
		$GLOBALS['rfd_sideload_calls'][] = $file_array;
		return $GLOBALS['rfd_sideload'] ?? new WP_Error( 'upload_error', 'Sorry, you are not allowed to upload this file type.' );
	}
	function wp_get_attachment_url( $id ) {
		return false;
	}
	function get_attached_file( $id ) {
		return false;
	}
	function get_post_mime_type( $id ) {
		return false;
	}

	require_once dirname( __DIR__ ) . '/tests/smoke-bootstrap.php';

	use DataMachine\Abilities\Media\MediaAbilities;
	use DataMachine\Core\FilesRepository\RemoteFileDownloader;

	$failures = 0;
	$check    = static function ( bool $cond, string $msg ) use ( &$failures ): void {
		if ( ! $cond ) {
			++$failures;
			fwrite( STDERR, "FAIL: {$msg}\n" );
		} else {
			echo "ok - {$msg}\n";
		}
	};

	$gif      = "GIF89a\x01\x00\x01\x00\x80\x00\x00\xff\xff\xff\x00\x00\x00!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";
	$polyglot = $gif . "<?php echo 'x'; ?><script>alert(1)</script>";
	$php      = "<?php echo 'x'; ?>\n";

	$files_dir = ABSPATH . 'uploads/datamachine-files';
	$context   = array(
		'pipeline_id' => 3,
		'flow_id'     => 5,
	);
	$listing   = static function () use ( $files_dir ): array {
		$found = array();
		if ( ! is_dir( $files_dir ) ) {
			return $found;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $files_dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			$found[] = $file->getFilename();
		}
		sort( $found );
		return $found;
	};
	$stored_extensions = static function () use ( $listing ): array {
		$files = array_diff( $listing(), array( '.htaccess', 'index.php' ) );
		return array_values( array_map( static fn( $f ) => strtolower( pathinfo( $f, PATHINFO_EXTENSION ) ), $files ) );
	};

	/* Script and markup names are refused, whatever the content. */
	$downloader = new RemoteFileDownloader();
	foreach ( array( 'shell.php', 'page.html', 'x.phtml', 'x.svg', 'x.js', 'x.php5', 'rss_image_1_shell.php' ) as $name ) {
		$GLOBALS['rfd_download_source'] = $polyglot;
		$check( null === $downloader->download_remote_file( 'https://feed.example/a.gif', $name, $context ), "{$name} is not stored" );
	}
	$check( array() === array_values( array_diff( $listing(), array( '.htaccess', 'index.php' ) ) ), 'nothing is written for refused downloads' );

	/* Image extension with non-image content is refused. */
	$GLOBALS['rfd_download_source'] = $php;
	$check( null === $downloader->download_remote_file( 'https://feed.example/shell.php?.jpg', 'photo.jpg', $context ), 'PHP content named .jpg is refused' );

	/* Valid images are stored; extension corrected to the real type. */
	$GLOBALS['rfd_download_source'] = $gif;
	$stored                         = $downloader->download_remote_file( 'https://feed.example/a.jpg', 'photo.jpg', $context );
	$check( is_array( $stored ) && 'photo.gif' === $stored['filename'] && 'image/gif' === $stored['mime_type'], 'image stored under its real image extension' );
	$check( is_array( $stored ) && file_exists( $stored['path'] ), 'stored image exists' );

	/* Inner dot segments never carry a type. */
	$stored = $downloader->download_remote_file( 'https://feed.example/a.gif', 'shell.php.gif', $context );
	$check( is_array( $stored ) && 'shell-php.gif' === $stored['filename'], 'inner extensions are neutralized' );

	/* Extensionless names get the sniffed image extension. */
	$stored = $downloader->download_remote_file( 'https://cdn.example/img/12345', 'webhook_image_1_0_abc', $context );
	$check( is_array( $stored ) && 'webhook_image_1_0_abc.gif' === $stored['filename'], 'extensionless download gets the sniffed image extension' );
	$GLOBALS['rfd_download_source'] = $php;
	$check( null === $downloader->download_remote_file( 'https://cdn.example/img/1', 'webhook_image_1_1_abc', $context ), 'extensionless non-media download is refused' );

	/* Allowed list never contains script/markup types. */
	$allowed = RemoteFileDownloader::allowed_mime_types();
	$check( ! isset( $allowed['htm|html'] ) && ! isset( $allowed['js'] ) && ! isset( $allowed['txt|asc|c'] ) && isset( $allowed['jpg|jpeg|jpe'] ) && isset( $allowed['pdf'] ), 'allowed types are media and PDF only' );

	/* Public root protection files. */
	$htaccess = (string) @file_get_contents( $files_dir . '/.htaccess' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	$check( false !== strpos( $htaccess, 'FilesMatch' ) && false !== strpos( $htaccess, 'php' ) && false !== strpos( $htaccess, 'html' ), 'public root .htaccess refuses script and markup extensions' );
	$check( file_exists( $files_dir . '/index.php' ), 'public root has a silent index.php' );
	$check( array( 'gif', 'gif', 'gif' ) === $stored_extensions(), 'only image files were stored' );

	/* upload-media: a failed Media Library import leaves no repository copy. */
	$abilities = ( new ReflectionClass( MediaAbilities::class ) )->newInstanceWithoutConstructor();
	$before    = $listing();

	$GLOBALS['rfd_download_source'] = $polyglot;
	foreach ( array( 'shell.php', 'page.html' ) as $name ) {
		$result = $abilities->executeUploadMedia(
			array(
				'url'              => 'https://files.example/poly.gif',
				'filename'         => $name,
				'to_media_library' => true,
			)
		);
		$check( is_wp_error( $result ), "upload-media refuses filename {$name}" );
	}
	$check( $before === $listing(), 'refused upload-media names write nothing' );

	$GLOBALS['rfd_download_source'] = $gif;
	$GLOBALS['rfd_sideload_calls']  = array();
	$result                         = $abilities->executeUploadMedia(
		array(
			'url'              => 'https://files.example/pic.gif',
			'to_media_library' => true,
		)
	);
	$check( is_wp_error( $result ) && 'media_sideload_failed' === $result->get_error_code(), 'failed sideload is reported as an error' );
	$check( $before === $listing(), 'failed sideload deletes the stored copy' );
	$check( 'pic.gif' === ( $GLOBALS['rfd_sideload_calls'][0]['name'] ?? '' ), 'sideload uses the validated stored filename' );

	$GLOBALS['rfd_sideload'] = 42;
	$result                  = $abilities->executeUploadMedia(
		array(
			'url'              => 'https://files.example/pic.gif',
			'to_media_library' => true,
		)
	);
	$check( is_array( $result ) && 42 === $result['media_id'], 'successful sideload returns the attachment id' );

	/* URL query strings never supply the type for RSS / REST enclosures. */
	foreach ( array( 'Abilities/Fetch/FetchRssAbility.php', 'Abilities/Fetch/FetchWordPressApiAbility.php' ) as $source ) {
		$code = (string) file_get_contents( dirname( __DIR__ ) . '/inc/' . $source );
		$check( false !== strpos( $code, 'wp_check_filetype( basename( (string) wp_parse_url(' ), "{$source} checks the type from the URL path" );
	}

	// Cleanup.
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $rfd_root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $entry ) {
		$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
	}
	rmdir( $rfd_root );

	if ( $failures ) {
		fwrite( STDERR, "{$failures} failure(s).\n" );
		exit( 1 );
	}
	echo "Remote file download type smoke passed.\n";
}
