<?php
/**
 * Database storage for Data Machine private files.
 *
 * Backs the `dmprivate://` stream wrapper ({@see PrivateFilesStreamWrapper})
 * that DirectoryManager hands out as the private root when no directory
 * outside the web root is available. Every private layer (agent memory,
 * user/principal, network, shared, email attachments, DataPacket store, job
 * artifacts) then lives in the database, where the web server cannot serve
 * it, while path-based callers keep working unchanged.
 *
 * Rows are keyed by (blog_id, path). `path` is relative to the site's private
 * root (`agents/<slug>/MEMORY.md`). Directories are explicit rows so empty
 * directories survive and listings are one indexed query on `parent_hash`.
 *
 * @package DataMachine\Core\FilesRepository
 */

namespace DataMachine\Core\FilesRepository;

use DataMachine\Core\Database\BaseRepository;

defined( 'ABSPATH' ) || exit;

class PrivateFilesTable {

	/** Table name without prefix (network-global, on base_prefix). */
	public const TABLE_NAME = 'datamachine_private_files';

	/** Row type for a regular file. */
	public const TYPE_FILE = 'file';

	/** Row type for a directory. */
	public const TYPE_DIR = 'dir';

	/**
	 * Whether the table was verified this request.
	 *
	 * @var bool
	 */
	private static bool $ensured = false;

	/** Fully-qualified table name. */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->base_prefix . self::TABLE_NAME;
	}

	/** Create the table when missing. Safe to call repeatedly. */
	public static function create_table(): void {
		global $wpdb;

		$table_name = self::table_name();
		if ( BaseRepository::database_table_exists( $table_name, $wpdb ) ) {
			self::$ensured = true;
			return;
		}

		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE {$table_name} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			blog_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			path_hash CHAR(40) NOT NULL,
			parent_hash CHAR(40) NOT NULL,
			path TEXT NOT NULL,
			name VARCHAR(255) NOT NULL,
			type VARCHAR(8) NOT NULL DEFAULT 'file',
			encoding VARCHAR(8) NOT NULL DEFAULT 'raw',
			content LONGTEXT NULL,
			size BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			mtime BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			UNIQUE KEY blog_path (blog_id,path_hash),
			KEY blog_parent (blog_id,parent_hash)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		self::$ensured = true;
	}

	/** Ensure the table exists once per request. */
	public static function ensure(): void {
		if ( self::$ensured ) {
			return;
		}
		self::create_table();
	}

	/** Reset the request-local table check. For testing only. */
	public static function reset_cache(): void {
		self::$ensured = false;
	}

	/**
	 * Fetch one row.
	 *
	 * @param int    $blog_id Site ID.
	 * @param string $path    Normalized relative path ('' is the root).
	 * @param bool   $with_content Whether to load the content column.
	 * @return array<string,mixed>|null
	 */
	public static function get( int $blog_id, string $path, bool $with_content = false ): ?array {
		global $wpdb;
		self::ensure();

		$columns = $with_content ? 'id, path, name, type, encoding, content, size, mtime' : 'id, path, name, type, size, mtime';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Column list is a fixed literal.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$columns} FROM %i WHERE blog_id = %d AND path_hash = %s", self::table_name(), $blog_id, sha1( $path ) ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		if ( $with_content ) {
			$row['content'] = self::decode( (string) ( $row['content'] ?? '' ), (string) ( $row['encoding'] ?? 'raw' ) );
		}

		return $row;
	}

	public static function put_file( int $blog_id, string $path, string $content ): bool {
		$result = self::put_file_row( $blog_id, $path, $content );
		// PHP keeps stat results for user stream wrappers across
		// unlink/rename/mkdir/write, so file_exists() would keep
		// reporting a deleted row (and miss a new one).
		clearstatcache();
		return $result;
	}

	/**
	 * Write a file, creating missing parent directories.
	 *
	 * @param int    $blog_id Site ID.
	 * @param string $path    Normalized relative path.
	 * @param string $content File bytes.
	 */
	private static function put_file_row( int $blog_id, string $path, string $content ): bool {
		global $wpdb;

		if ( '' === $path ) {
			return false;
		}

		$parent = self::parent_of( $path );
		if ( '' !== $parent && ! self::make_directory( $blog_id, $parent ) ) {
			return false;
		}

		$existing = self::get( $blog_id, $path );
		if ( null !== $existing && self::TYPE_DIR === $existing['type'] ) {
			return false;
		}

		$encoding = self::encoding_for( $content );
		$data     = array(
			'encoding' => $encoding,
			'content'  => 'base64' === $encoding ? base64_encode( $content ) : $content, // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary-safe storage, not obfuscation.
			'size'     => strlen( $content ),
			'mtime'    => time(),
		);

		if ( null !== $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			return false !== $wpdb->update( self::table_name(), $data, array( 'id' => (int) $existing['id'] ) );
		}

		return self::insert_row( $blog_id, $path, self::TYPE_FILE, $data );
	}

	public static function make_directory( int $blog_id, string $path ): bool {
		$result = self::make_directory_row( $blog_id, $path );
		// PHP keeps stat results for user stream wrappers across
		// unlink/rename/mkdir/write, so file_exists() would keep
		// reporting a deleted row (and miss a new one).
		clearstatcache();
		return $result;
	}

	/**
	 * Create a directory and its ancestors.
	 *
	 * @param int    $blog_id Site ID.
	 * @param string $path    Normalized relative path.
	 */
	private static function make_directory_row( int $blog_id, string $path ): bool {
		if ( '' === $path ) {
			return true;
		}

		$existing = self::get( $blog_id, $path );
		if ( null !== $existing ) {
			return self::TYPE_DIR === $existing['type'];
		}

		$parent = self::parent_of( $path );
		if ( '' !== $parent && ! self::make_directory( $blog_id, $parent ) ) {
			return false;
		}

		return self::insert_row(
			$blog_id,
			$path,
			self::TYPE_DIR,
			array(
				'encoding' => 'raw',
				'content'  => null,
				'size'     => 0,
				'mtime'    => time(),
			)
		) || null !== self::get( $blog_id, $path );
	}

	public static function delete( int $blog_id, string $path ): bool {
		$result = self::delete_row( $blog_id, $path );
		// PHP keeps stat results for user stream wrappers across
		// unlink/rename/mkdir/write, so file_exists() would keep
		// reporting a deleted row (and miss a new one).
		clearstatcache();
		return $result;
	}

	/**
	 * Delete one row (a file, or an empty directory).
	 *
	 * @param int    $blog_id Site ID.
	 * @param string $path    Normalized relative path.
	 */
	private static function delete_row( int $blog_id, string $path ): bool {
		global $wpdb;
		self::ensure();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return false !== $wpdb->delete(
			self::table_name(),
			array(
				'blog_id'   => $blog_id,
				'path_hash' => sha1( $path ),
			)
		);
	}

	/**
	 * Immediate children of a directory.
	 *
	 * @param int    $blog_id Site ID.
	 * @param string $path    Normalized relative directory path.
	 * @return string[] Child names.
	 */
	public static function children( int $blog_id, string $path ): array {
		global $wpdb;
		self::ensure();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT name FROM %i WHERE blog_id = %d AND parent_hash = %s ORDER BY name ASC', self::table_name(), $blog_id, sha1( $path ) ) );

		return array_map( 'strval', is_array( $names ) ? $names : array() );
	}

	public static function rename( int $blog_id, string $from, string $to ): bool {
		$result = self::rename_row( $blog_id, $from, $to );
		// PHP keeps stat results for user stream wrappers across
		// unlink/rename/mkdir/write, so file_exists() would keep
		// reporting a deleted row (and miss a new one).
		clearstatcache();
		return $result;
	}

	/**
	 * Move a file or directory tree. The destination must not exist.
	 *
	 * @param int    $blog_id Site ID.
	 * @param string $from    Normalized source path.
	 * @param string $to      Normalized destination path.
	 */
	private static function rename_row( int $blog_id, string $from, string $to ): bool {
		global $wpdb;

		if ( '' === $from || '' === $to || $from === $to || str_starts_with( $to . '/', $from . '/' ) ) {
			return false;
		}

		$source = self::get( $blog_id, $from );
		if ( null === $source || null !== self::get( $blog_id, $to ) ) {
			return false;
		}

		$parent = self::parent_of( $to );
		if ( '' !== $parent && ! self::make_directory( $blog_id, $parent ) ) {
			return false;
		}

		$rows = array(
			array(
				'id'   => $source['id'],
				'path' => $from,
			),
		);
		if ( self::TYPE_DIR === $source['type'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$descendants = $wpdb->get_results( $wpdb->prepare( 'SELECT id, path FROM %i WHERE blog_id = %d AND path LIKE %s', self::table_name(), $blog_id, $wpdb->esc_like( $from . '/' ) . '%' ), ARRAY_A );
			$rows        = array_merge( $rows, is_array( $descendants ) ? $descendants : array() );
		}

		foreach ( $rows as $row ) {
			$new_path = $to . substr( (string) $row['path'], strlen( $from ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->update(
				self::table_name(),
				array(
					'path'        => $new_path,
					'path_hash'   => sha1( $new_path ),
					'parent_hash' => sha1( self::parent_of( $new_path ) ),
					'name'        => self::name_of( $new_path ),
				),
				array( 'id' => (int) $row['id'] )
			);
			if ( false === $updated ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Count stored files, optionally for one site.
	 *
	 * @param int|null $blog_id Site ID, or null for every site.
	 */
	public static function count_files( ?int $blog_id = null ): int {
		global $wpdb;
		self::ensure();

		if ( null === $blog_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s', self::table_name(), self::TYPE_FILE ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE blog_id = %d AND type = %s', self::table_name(), $blog_id, self::TYPE_FILE ) );
	}

	/**
	 * Parent of a normalized relative path ('' for top-level entries).
	 *
	 * @param string $path Normalized relative path.
	 */
	public static function parent_of( string $path ): string {
		$position = strrpos( $path, '/' );
		return false === $position ? '' : substr( $path, 0, $position );
	}

	/**
	 * Last segment of a normalized relative path.
	 *
	 * @param string $path Normalized relative path.
	 */
	private static function name_of( string $path ): string {
		$position = strrpos( $path, '/' );
		return false === $position ? $path : substr( $path, $position + 1 );
	}

	/**
	 * Insert a row.
	 *
	 * @param int                 $blog_id Site ID.
	 * @param string              $path    Normalized relative path.
	 * @param string              $type    Row type.
	 * @param array<string,mixed> $data    encoding/content/size/mtime.
	 */
	private static function insert_row( int $blog_id, string $path, string $type, array $data ): bool {
		global $wpdb;
		self::ensure();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			self::table_name(),
			array_merge(
				array(
					'blog_id'     => $blog_id,
					'path_hash'   => sha1( $path ),
					'parent_hash' => sha1( self::parent_of( $path ) ),
					'path'        => $path,
					'name'        => self::name_of( $path ),
					'type'        => $type,
				),
				$data
			)
		);

		return false !== $inserted && $inserted > 0;
	}

	/**
	 * Storage encoding for content: raw for valid UTF-8 text, base64 otherwise.
	 *
	 * @param string $content File bytes.
	 */
	private static function encoding_for( string $content ): string {
		if ( str_contains( $content, "\0" ) || ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $content, 'UTF-8' ) ) ) {
			return 'base64';
		}
		return 'raw';
	}

	/**
	 * Decode stored content.
	 *
	 * @param string $stored   Stored column value.
	 * @param string $encoding Storage encoding.
	 */
	private static function decode( string $stored, string $encoding ): string {
		if ( 'base64' !== $encoding ) {
			return $stored;
		}
		$decoded = base64_decode( $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary-safe storage, not obfuscation.
		return false === $decoded ? '' : $decoded;
	}
}
