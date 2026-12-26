<?php
/**
 * `dmprivate://` stream wrapper over the private files table.
 *
 * When no directory outside the web root is available, DirectoryManager
 * returns `dmprivate://<blog_id>` as the private root. Ordinary filesystem
 * calls (file_get_contents, file_put_contents, fopen, file_exists, is_dir,
 * mkdir, rename, unlink, rmdir, scandir, RecursiveDirectoryIterator, filemtime,
 * WP_Filesystem_Direct...) then read and write rows in
 * {@see PrivateFilesTable}, so private files are never on a web-served path.
 *
 * URL shape: `dmprivate://<blog_id>/<relative/path>`.
 *
 * @package DataMachine\Core\FilesRepository
 */

namespace DataMachine\Core\FilesRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- PHP's streamWrapper prototype fixes these method names.

class PrivateFilesStreamWrapper {

	/** Stream wrapper protocol. */
	public const SCHEME = 'dmprivate';

	/**
	 * Stream context, set by PHP.
	 *
	 * @var resource|null
	 */
	public $context;

	private int $blog_id   = 0;
	private string $path   = '';
	private string $buffer = '';
	private int $position  = 0;
	private bool $dirty    = false;
	private bool $writable = false;
	private bool $readable = true;
	private bool $append   = false;
	private string $lock   = '';

	/** @var string[] */
	private array $listing = array();

	/** Register the protocol once. */
	public static function register(): void {
		if ( ! in_array( self::SCHEME, stream_get_wrappers(), true ) ) {
			stream_wrapper_register( self::SCHEME, self::class );
		}
	}

	/**
	 * Root URL for a site.
	 *
	 * @param int $blog_id Site ID.
	 */
	public static function root_for( int $blog_id ): string {
		return self::SCHEME . '://' . $blog_id;
	}

	/**
	 * Whether a path belongs to this wrapper.
	 *
	 * @param string $path Any path.
	 */
	public static function owns( string $path ): bool {
		return str_starts_with( $path, self::SCHEME . '://' );
	}

	/**
	 * Split a URL into blog ID and normalized relative path.
	 *
	 * @param string $url Wrapper URL.
	 * @return array{0:int,1:string}|null Null for malformed or traversing paths.
	 */
	public static function parse( string $url ): ?array {
		if ( ! self::owns( $url ) ) {
			return null;
		}

		$rest     = substr( $url, strlen( self::SCHEME ) + 3 );
		$rest     = str_replace( '\\', '/', $rest );
		$segments = explode( '/', $rest );
		$blog     = array_shift( $segments );
		if ( ! ctype_digit( (string) $blog ) ) {
			return null;
		}

		$clean = array();
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment || str_contains( $segment, "\0" ) ) {
				return null;
			}
			$clean[] = $segment;
		}

		return array( (int) $blog, implode( '/', $clean ) );
	}

	/**
	 * Open a file.
	 *
	 * @param string      $path        URL.
	 * @param string      $mode        fopen mode.
	 * @param int         $options     Flags.
	 * @param string|null $opened_path Unused.
	 */
	public function stream_open( string $path, string $mode, int $options, ?string &$opened_path ): bool {
		unset( $opened_path );
		$parsed = self::parse( $path );
		if ( null === $parsed || '' === $parsed[1] ) {
			return $this->fail( $options, 'Invalid private file path.' );
		}
		list( $this->blog_id, $this->path ) = $parsed;

		$base = str_replace( array( 'b', 't' ), '', $mode );
		$plus = str_contains( $base, '+' );
		$kind = $base[0] ?? 'r';
		$row  = PrivateFilesTable::get( $this->blog_id, $this->path, true );

		if ( null !== $row && PrivateFilesTable::TYPE_DIR === $row['type'] ) {
			return $this->fail( $options, 'Is a directory.' );
		}

		switch ( $kind ) {
			case 'r':
				if ( null === $row ) {
					return $this->fail( $options, 'No such file.' );
				}
				$this->buffer   = (string) $row['content'];
				$this->writable = $plus;
				break;
			case 'w':
				$this->buffer   = '';
				$this->writable = true;
				$this->readable = $plus;
				$this->dirty    = true;
				break;
			case 'a':
				$this->buffer   = null === $row ? '' : (string) $row['content'];
				$this->writable = true;
				$this->readable = $plus;
				$this->append   = true;
				$this->dirty    = null === $row;
				$this->position = strlen( $this->buffer );
				break;
			case 'x':
				if ( null !== $row ) {
					return $this->fail( $options, 'File exists.' );
				}
				$this->writable = true;
				$this->readable = $plus;
				$this->dirty    = true;
				break;
			case 'c':
				$this->buffer   = null === $row ? '' : (string) $row['content'];
				$this->writable = true;
				$this->readable = $plus;
				$this->dirty    = null === $row;
				break;
			default:
				return $this->fail( $options, 'Unsupported mode.' );
		}

		if ( $this->dirty && ! $this->persist() ) {
			return $this->fail( $options, 'Could not create private file.' );
		}

		return true;
	}

	/** @param int $count Bytes. */
	public function stream_read( int $count ): string|false {
		if ( ! $this->readable ) {
			return false;
		}
		$chunk           = (string) substr( $this->buffer, $this->position, $count );
		$this->position += strlen( $chunk );
		return $chunk;
	}

	/** @param string $data Bytes. */
	public function stream_write( string $data ): int {
		if ( ! $this->writable ) {
			return 0;
		}
		if ( $this->append ) {
			$this->position = strlen( $this->buffer );
		}
		$length = strlen( $data );
		if ( $this->position > strlen( $this->buffer ) ) {
			$this->buffer = str_pad( $this->buffer, $this->position, "\0" );
		}
		$this->buffer    = substr( $this->buffer, 0, $this->position ) . $data . substr( $this->buffer, $this->position + $length );
		$this->position += $length;
		$this->dirty     = true;
		return $length;
	}

	public function stream_eof(): bool {
		return $this->position >= strlen( $this->buffer );
	}

	public function stream_tell(): int {
		return $this->position;
	}

	/**
	 * @param int $offset Offset.
	 * @param int $whence SEEK_*.
	 */
	public function stream_seek( int $offset, int $whence = SEEK_SET ): bool {
		$length = strlen( $this->buffer );
		switch ( $whence ) {
			case SEEK_CUR:
				$target = $this->position + $offset;
				break;
			case SEEK_END:
				$target = $length + $offset;
				break;
			default:
				$target = $offset;
		}
		if ( $target < 0 ) {
			return false;
		}
		$this->position = $target;
		return true;
	}

	/** @param int $new_size Size. */
	public function stream_truncate( int $new_size ): bool {
		if ( ! $this->writable || $new_size < 0 ) {
			return false;
		}
		$this->buffer = strlen( $this->buffer ) > $new_size ? substr( $this->buffer, 0, $new_size ) : str_pad( $this->buffer, $new_size, "\0" );
		$this->dirty  = true;
		return true;
	}

	public function stream_flush(): bool {
		return ! $this->dirty || $this->persist();
	}

	public function stream_close(): void {
		if ( $this->dirty ) {
			$this->persist();
		}
		$this->release_lock();
	}

	/** @param int $operation LOCK_*. */
	public function stream_lock( int $operation ): bool {
		global $wpdb;

		// SQLite serializes writers itself; named locks are MySQL-only.
		if ( \DataMachine\Core\Database\BaseRepository::is_sqlite() || ! ( $wpdb instanceof \wpdb ) ) {
			return true;
		}

		if ( LOCK_UN === ( $operation & ~LOCK_NB ) ) {
			$this->release_lock();
			return true;
		}

		if ( '' !== $this->lock ) {
			return true;
		}

		// Shared and exclusive locks both map to one MySQL named lock per file,
		// held by this connection until unlock or close.
		$name    = 'dmpf_' . sha1( $this->blog_id . ':' . $this->path );
		$timeout = ( $operation & LOCK_NB ) ? 0 : 30;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) ) ) {
			return false;
		}

		$this->lock = $name;
		return true;
	}

	/** Release a held named lock. */
	private function release_lock(): void {
		global $wpdb;
		if ( '' === $this->lock ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock, not data.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lock ) );
		$this->lock = '';
	}

	/**
	 * @param int $option Option.
	 * @param int $arg1   Arg.
	 * @param int $arg2   Arg.
	 */
	public function stream_set_option( int $option, int $arg1, ?int $arg2 ): bool {
		unset( $option, $arg1, $arg2 );
		return false;
	}

	/** @return array<int|string,int> */
	public function stream_stat(): array {
		return self::stat_array( false, strlen( $this->buffer ), time() );
	}

	/**
	 * @param string $path  URL.
	 * @param int    $flags STREAM_URL_STAT_*.
	 * @return array<int|string,int>|false
	 */
	public function url_stat( string $path, int $flags ): array|false {
		$parsed = self::parse( $path );
		if ( null === $parsed ) {
			return false;
		}
		list( $blog_id, $relative ) = $parsed;

		if ( '' === $relative ) {
			return self::stat_array( true, 0, 0 );
		}

		unset( $flags );
		$row = PrivateFilesTable::get( $blog_id, $relative );
		if ( null === $row ) {
			return false;
		}

		return self::stat_array( PrivateFilesTable::TYPE_DIR === $row['type'], (int) $row['size'], (int) $row['mtime'] );
	}

	/** @param string $path URL. */
	public function unlink( string $path ): bool {
		$parsed = self::parse( $path );
		if ( null === $parsed || '' === $parsed[1] ) {
			return false;
		}
		$row = PrivateFilesTable::get( $parsed[0], $parsed[1] );
		if ( null === $row || PrivateFilesTable::TYPE_FILE !== $row['type'] ) {
			return false;
		}
		return PrivateFilesTable::delete( $parsed[0], $parsed[1] );
	}

	/**
	 * @param string $path_from Source URL.
	 * @param string $path_to   Destination URL.
	 */
	public function rename( string $path_from, string $path_to ): bool {
		$from = self::parse( $path_from );
		$to   = self::parse( $path_to );
		if ( null === $from || null === $to || $from[0] !== $to[0] ) {
			return false;
		}

		$target = PrivateFilesTable::get( $to[0], $to[1] );
		if ( null !== $target ) {
			// rename() replaces an existing file, like POSIX.
			if ( PrivateFilesTable::TYPE_FILE !== $target['type'] || ! PrivateFilesTable::delete( $to[0], $to[1] ) ) {
				return false;
			}
		}

		return PrivateFilesTable::rename( $from[0], $from[1], $to[1] );
	}

	/**
	 * @param string $path    URL.
	 * @param int    $mode    Permissions (ignored).
	 * @param int    $options STREAM_MKDIR_RECURSIVE.
	 */
	public function mkdir( string $path, int $mode, int $options ): bool {
		unset( $mode );
		$parsed = self::parse( $path );
		if ( null === $parsed ) {
			return false;
		}
		list( $blog_id, $relative ) = $parsed;
		if ( '' === $relative || null !== PrivateFilesTable::get( $blog_id, $relative ) ) {
			return false;
		}

		$parent = PrivateFilesTable::parent_of( $relative );
		if ( ! ( $options & STREAM_MKDIR_RECURSIVE ) && '' !== $parent ) {
			$parent_row = PrivateFilesTable::get( $blog_id, $parent );
			if ( null === $parent_row || PrivateFilesTable::TYPE_DIR !== $parent_row['type'] ) {
				return false;
			}
		}

		return PrivateFilesTable::make_directory( $blog_id, $relative );
	}

	/**
	 * @param string $path    URL.
	 * @param int    $options Flags.
	 */
	public function rmdir( string $path, int $options ): bool {
		unset( $options );
		$parsed = self::parse( $path );
		if ( null === $parsed || '' === $parsed[1] ) {
			return false;
		}
		$row = PrivateFilesTable::get( $parsed[0], $parsed[1] );
		if ( null === $row || PrivateFilesTable::TYPE_DIR !== $row['type'] || array() !== PrivateFilesTable::children( $parsed[0], $parsed[1] ) ) {
			return false;
		}
		return PrivateFilesTable::delete( $parsed[0], $parsed[1] );
	}

	/**
	 * @param string $path    URL.
	 * @param int    $options Flags.
	 */
	public function dir_opendir( string $path, int $options ): bool {
		unset( $options );
		$parsed = self::parse( $path );
		if ( null === $parsed ) {
			return false;
		}
		if ( '' !== $parsed[1] ) {
			$row = PrivateFilesTable::get( $parsed[0], $parsed[1] );
			if ( null === $row || PrivateFilesTable::TYPE_DIR !== $row['type'] ) {
				return false;
			}
		}
		$this->listing = PrivateFilesTable::children( $parsed[0], $parsed[1] );
		return true;
	}

	public function dir_readdir(): string|false {
		$entry = current( $this->listing );
		if ( false === $entry ) {
			return false;
		}
		next( $this->listing );
		return $entry;
	}

	public function dir_rewinddir(): bool {
		reset( $this->listing );
		return true;
	}

	public function dir_closedir(): bool {
		$this->listing = array();
		return true;
	}

	/**
	 * touch() creates a missing file; chmod/chown/chgrp are accepted no-ops.
	 *
	 * @param string $path   URL.
	 * @param int    $option STREAM_META_*.
	 * @param mixed  $value  Value.
	 */
	public function stream_metadata( string $path, int $option, mixed $value ): bool {
		unset( $value );
		$parsed = self::parse( $path );
		if ( null === $parsed ) {
			return false;
		}
		if ( STREAM_META_TOUCH === $option && '' !== $parsed[1] && null === PrivateFilesTable::get( $parsed[0], $parsed[1] ) ) {
			return PrivateFilesTable::put_file( $parsed[0], $parsed[1], '' );
		}
		return '' === $parsed[1] || null !== PrivateFilesTable::get( $parsed[0], $parsed[1] );
	}

	/** Write the buffer to the table. */
	private function persist(): bool {
		$saved       = PrivateFilesTable::put_file( $this->blog_id, $this->path, $this->buffer );
		$this->dirty = ! $saved;
		return $saved;
	}

	/**
	 * Report an open failure.
	 *
	 * @param int    $options Stream options.
	 * @param string $message Message.
	 */
	private function fail( int $options, string $message ): bool {
		if ( $options & STREAM_REPORT_ERRORS ) {
			trigger_error( esc_html( $message ), E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- Mirrors native fopen() warnings.
		}
		return false;
	}

	/**
	 * Build a stat() array.
	 *
	 * @param bool $is_dir Directory flag.
	 * @param int  $size   Size in bytes.
	 * @param int  $mtime  Modification time.
	 * @return array<int|string,int>
	 */
	private static function stat_array( bool $is_dir, int $size, int $mtime ): array {
		// World bits keep is_writable()/is_readable() true regardless of the
		// process uid; access control is the database, not file modes.
		$mode = $is_dir ? 0040777 : 0100666;
		$stat = array(
			'dev'     => 0,
			'ino'     => 0,
			'mode'    => $mode,
			'nlink'   => 1,
			'uid'     => function_exists( 'posix_geteuid' ) ? posix_geteuid() : 0,
			'gid'     => function_exists( 'posix_getegid' ) ? posix_getegid() : 0,
			'rdev'    => 0,
			'size'    => $size,
			'atime'   => $mtime,
			'mtime'   => $mtime,
			'ctime'   => $mtime,
			'blksize' => -1,
			'blocks'  => -1,
		);
		return array_merge( array_values( $stat ), $stat );
	}
}
