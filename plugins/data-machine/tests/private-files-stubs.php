<?php
/**
 * Minimal network-option and filesystem stubs for pure-PHP smokes that resolve
 * Data Machine's private root (DirectoryManager::get_private_base_directory()).
 */

$GLOBALS['datamachine_smoke_site_options'] = $GLOBALS['datamachine_smoke_site_options'] ?? array();

if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( $option, $default_value = false ) {
		return $GLOBALS['datamachine_smoke_site_options'][ $option ] ?? $default_value;
	}
}

if ( ! function_exists( 'add_site_option' ) ) {
	function add_site_option( $option, $value ) {
		if ( array_key_exists( $option, $GLOBALS['datamachine_smoke_site_options'] ) ) {
			return false;
		}
		$GLOBALS['datamachine_smoke_site_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'update_site_option' ) ) {
	function update_site_option( $option, $value ) {
		$GLOBALS['datamachine_smoke_site_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( $target ) {
		return is_dir( $target ) || mkdir( $target, 0777, true );
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return false;
	}
}

if ( ! function_exists( 'delete_site_option' ) ) {
	function delete_site_option( $option ) {
		unset( $GLOBALS['datamachine_smoke_site_options'][ $option ] );
		return true;
	}
}

if ( ! function_exists( 'is_main_site' ) ) {
	function is_main_site() {
		return true;
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return 1;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		unset( $args );
		$callback = $GLOBALS['datamachine_smoke_filters'][ $hook ] ?? null;
		return is_callable( $callback ) ? $callback( $value ) : $value;
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return trim( (string) $value );
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

if ( ! function_exists( 'site_url' ) ) {
	function site_url( $path = '' ) {
		return 'https://example.test' . $path;
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://example.test' . $path;
	}
}

if ( ! class_exists( 'DataMachine\\Core\\Database\\Migrations\\Migration' ) ) {
	require_once __DIR__ . '/../inc/Core/Database/Migrations/Migration.php';
}

/**
 * Drive the files.private-root migration batch by batch, as MigrationRunner does.
 *
 * @param int $limit       Entries per batch.
 * @param int $max_batches Safety cap.
 * @return bool Whether the migration completed.
 */
function datamachine_smoke_drive_private_files_migration( int $limit = 1000, int $max_batches = 1000 ): bool {
	$migration = new \DataMachine\Core\FilesRepository\PrivateFilesMigration();
	for ( $i = 0; $i < $max_batches; $i++ ) {
		if ( $migration->isComplete() ) {
			return true;
		}
		$result = $migration->apply( $limit );
		if ( ! empty( $result['complete'] ) ) {
			return true;
		}
	}

	return $migration->isComplete();
}

foreach ( array( 'PrivateFilesTable', 'PrivateFilesStreamWrapper', 'PrivateFilesBackend' ) as $datamachine_smoke_class ) {
	if ( ! class_exists( 'DataMachine\\Core\\FilesRepository\\' . $datamachine_smoke_class ) ) {
		require_once __DIR__ . '/../inc/Core/FilesRepository/' . $datamachine_smoke_class . '.php';
	}
}
unset( $datamachine_smoke_class );

/*
 * Point the private root at a per-process temp directory outside the smoke's
 * uploads, as backend detection would on a real host, instead of probing
 * siblings of ABSPATH (the plugin checkout). Smokes that exercise detection
 * set $GLOBALS['datamachine_smoke_detect_private_root'] = true first.
 */
if ( empty( $GLOBALS['datamachine_smoke_detect_private_root'] ) && ! isset( $GLOBALS['datamachine_smoke_site_options']['datamachine_private_files_backend'] ) ) {
	$GLOBALS['datamachine_smoke_private_root'] = sys_get_temp_dir() . '/datamachine-smoke-private-' . getmypid() . '-' . bin2hex( random_bytes( 3 ) );
	if ( ! is_dir( $GLOBALS['datamachine_smoke_private_root'] ) ) {
		mkdir( $GLOBALS['datamachine_smoke_private_root'], 0777, true );
	}
	$GLOBALS['datamachine_smoke_site_options']['datamachine_private_files_backend'] = array(
		'type' => 'directory',
		'path' => $GLOBALS['datamachine_smoke_private_root'],
	);
	register_shutdown_function(
		static function (): void {
			$root = $GLOBALS['datamachine_smoke_private_root'] ?? '';
			if ( '' === $root || ! is_dir( $root ) ) {
				return;
			}
			$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $items as $item ) {
				$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
			}
			rmdir( $root );
		}
	);
}
