<?php
/**
 * Smoke test: email attachments are restricted to allowed directories.
 *
 * Run with: php tests/email-attachment-path-policy-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace {
	$eap_root = sys_get_temp_dir() . '/dm-eap-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
	mkdir( $eap_root . '/uploads/datamachine-files/pipeline-1/flow-2/flow-2-files', 0777, true );
	mkdir( $eap_root . '/private', 0777, true );
	mkdir( $eap_root . '/outside', 0777, true );
	define( 'ABSPATH', $eap_root . '/' );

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
	function wp_upload_dir( $time = null, $create = true ) {
		return array( 'basedir' => ABSPATH . 'uploads' );
	}
	$GLOBALS['eap_filter'] = null;
	function apply_filters( $hook, $value ) {
		return is_callable( $GLOBALS['eap_filter'] ) && 'datamachine_email_attachment_allowed_directories' === $hook ? ( $GLOBALS['eap_filter'] )( $value ) : $value;
	}
}

namespace DataMachine\Core\FilesRepository {
	class DirectoryManager {
		public function get_private_base_directory(): string {
			return ABSPATH . 'private';
		}
	}
}

namespace {
	require dirname( __DIR__ ) . '/inc/Core/Email/AttachmentPathPolicy.php';

	use DataMachine\Core\Email\AttachmentPathPolicy as P;

	$failures = 0;
	$check    = static function ( bool $cond, string $msg ) use ( &$failures ): void {
		if ( ! $cond ) {
			++$failures;
			fwrite( STDERR, "FAIL: {$msg}\n" );
		} else {
			echo "ok - {$msg}\n";
		}
	};

	$flow_file    = $eap_root . '/uploads/datamachine-files/pipeline-1/flow-2/flow-2-files/report.pdf';
	$private_file = $eap_root . '/private/email-attachments/invoice.pdf';
	$wp_config    = $eap_root . '/wp-config.php';
	$outside      = $eap_root . '/outside/secret.txt';
	mkdir( dirname( $private_file ), 0777, true );
	file_put_contents( $flow_file, '%PDF-1.4' );
	file_put_contents( $private_file, '%PDF-1.4' );
	file_put_contents( $wp_config, "<?php define( 'DB_PASSWORD', 'x' );" );
	file_put_contents( $outside, 'secret' );
	file_put_contents( $eap_root . '/uploads/wp-config.php', '<?php' );
	file_put_contents( $eap_root . '/uploads/.env', 'X=1' );
	file_put_contents( $eap_root . '/uploads/shell.php', '<?php' );
	symlink( $wp_config, $eap_root . '/uploads/linked-config.pdf' );
	symlink( $eap_root . '/outside', $eap_root . '/uploads/escape' );

	$check( realpath( $flow_file ) === P::resolve( $flow_file ), 'flow files are attachable' );
	$check( realpath( $private_file ) === P::resolve( $private_file ), 'private files root is attachable' );
	$check( realpath( $flow_file ) === P::resolve( $eap_root . '/uploads/datamachine-files/pipeline-1/../pipeline-1/flow-2/flow-2-files/report.pdf' ), 'paths are normalized' );

	$refused = array(
		'wp-config.php outside uploads'    => $wp_config,
		'traversal to wp-config.php'       => $eap_root . '/uploads/../wp-config.php',
		'file outside allowed dirs'        => $outside,
		'system file'                      => '/etc/passwd',
		'wp-config.php inside uploads'     => $eap_root . '/uploads/wp-config.php',
		'dot file inside uploads'          => $eap_root . '/uploads/.env',
		'php inside uploads'               => $eap_root . '/uploads/shell.php',
		'symlinked file escaping uploads'  => $eap_root . '/uploads/linked-config.pdf',
		'symlinked dir escaping uploads'   => $eap_root . '/uploads/escape/secret.txt',
		'missing file'                     => $eap_root . '/uploads/missing.pdf',
		'stream wrapper'                   => 'php://filter/resource=' . $wp_config,
		'null byte'                        => $flow_file . "\0.pdf",
		'non-string'                       => array( $flow_file ),
	);
	foreach ( $refused as $label => $path ) {
		$result = P::resolve( $path );
		$check( is_wp_error( $result ) && 'email_attachment_not_allowed' === $result->get_error_code(), "refused: {$label}" );
	}
	$check( P::resolve( $outside )->get_error_message() === P::resolve( $eap_root . '/outside/nope.txt' )->get_error_message(), 'missing and outside paths are indistinguishable' );

	$GLOBALS['eap_filter'] = static fn( $dirs ) => array_merge( $dirs, array( $eap_root . '/outside' ) );
	$check( realpath( $outside ) === P::resolve( $outside ), 'directories can be added through the filter' );
	$GLOBALS['eap_filter'] = null;

	/* send-email and the SMTP transport both go through the policy. */
	$send      = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Abilities/Publish/SendEmailAbility.php' );
	$transport = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Core/Email/MailboxTransport.php' );
	$check( false !== strpos( $send, 'AttachmentPathPolicy::resolve(' ) && false === strpos( $send, 'file_exists( $path ) && is_readable( $path )' ), 'send-email resolves attachments through the policy' );
	$check( false !== strpos( $transport, 'AttachmentPathPolicy::resolve(' ), 'SMTP transport resolves path attachments through the policy' );

	// Cleanup.
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $eap_root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $entry ) {
		( $entry->isDir() && ! $entry->isLink() ) ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
	}
	rmdir( $eap_root );

	if ( $failures ) {
		fwrite( STDERR, "{$failures} failure(s).\n" );
		exit( 1 );
	}
	echo "Email attachment path policy smoke passed.\n";
}
