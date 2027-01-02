<?php
/**
 * Disk Agent Memory Store
 *
 * Default implementation of {@see WP_Agent_Memory_Store} that persists
 * agent memory records as markdown files under the private files root
 * ({@see DirectoryManager::get_private_base_directory()}). That root is never
 * web-served: it is a directory outside the web root or, when none is usable,
 * the database-backed `dmprivate://` stream wrapper
 * ({@see PrivateFilesBackend}). Both backends go through the same file APIs,
 * so the on-disk format is unchanged.
 *
 * This name describes the current Data Machine implementation. In a future
 * Agents API extraction, the same behavior may be documented as a markdown or
 * local-file memory store; no public rename happens in this PR.
 *
 * Concurrency: this implementation does not implement compare-and-swap.
 * The `$if_match` parameter on write() is accepted but ignored — the
 * single-host disk model historically relied on infrequent collisions.
 * Callers requiring CAS should use a store that supports it.
 *
 * @package DataMachine\Core\FilesRepository
 * @since   next
 */

namespace DataMachine\Core\FilesRepository;

use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_List_Entry;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Metadata;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Query;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Read_Result;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Scope;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Store_Capabilities;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Store;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Write_Result;
use DataMachine\Engine\AI\MemoryFileRegistry;

defined( 'ABSPATH' ) || exit;

class DiskAgentMemoryStore implements WP_Agent_Memory_Store {

	/**
	 * @var DirectoryManager
	 */
	private DirectoryManager $directory_manager;

	public function __construct( ?DirectoryManager $directory_manager = null ) {
		$this->directory_manager = $directory_manager ?? new DirectoryManager();
	}

	/**
	 * @inheritDoc
	 */
	public function capabilities(): WP_Agent_Memory_Store_Capabilities {
		return WP_Agent_Memory_Store_Capabilities::none();
	}

	/**
	 * @inheritDoc
	 */
	public function read( WP_Agent_Memory_Scope $scope, array $metadata_fields = WP_Agent_Memory_Metadata::FIELDS ): WP_Agent_Memory_Read_Result {
		$filepath = $this->resolve_filepath( $scope );

		if ( null === $filepath || ! file_exists( $filepath ) ) {
			return WP_Agent_Memory_Read_Result::not_found();
		}

		$fs = FilesystemHelper::get();
		if ( ! $fs ) {
			return WP_Agent_Memory_Read_Result::not_found();
		}

		$content    = (string) $fs->get_contents( $filepath );
		$bytes      = strlen( $content );
		$updated_at = filemtime( $filepath );

		return new WP_Agent_Memory_Read_Result(
			true,
			$content,
			sha1( $content ),
			$bytes,
			false === $updated_at ? null : (int) $updated_at,
			null,
			$this->capabilities()->unsupported_metadata_fields( $metadata_fields, 'read' )
		);
	}

	/**
	 * @inheritDoc
	 *
	 * `$if_match` is intentionally ignored — see class docblock.
	 */
	public function write( WP_Agent_Memory_Scope $scope, string $content, ?string $if_match = null, ?WP_Agent_Memory_Metadata $metadata = null ): WP_Agent_Memory_Write_Result {
		$filepath = $this->resolve_filepath( $scope );
		if ( null === $filepath ) {
			return WP_Agent_Memory_Write_Result::failure( 'invalid_path' );
		}
		$dir = dirname( $filepath );

		if ( ! $this->directory_manager->ensure_directory_exists( $dir ) ) {
			return WP_Agent_Memory_Write_Result::failure( 'io' );
		}

		if ( self::needs_replace_fallback( $filepath, $dir ) ) {
			// The file exists but this process cannot write it in place (e.g. a
			// 0644 file owned by www-data while the CLI runs as a group member).
			// The directory is writable, so replace the file atomically instead.
			$ok = self::replace_via_temp_file( $filepath, $content );
		} else {
			// Explicit group-writable mode, no FS_CHMOD_FILE chmod: avoids 0644
			// under umask 022 and EPERM warnings on non-owned files (#4327).
			$ok = FilesystemHelper::put_private_contents( $filepath, $content );
		}

		if ( false === $ok ) {
			return WP_Agent_Memory_Write_Result::failure( 'io' );
		}

		FilesystemHelper::make_group_writable( $filepath );

		$bytes = strlen( $content );
		return WP_Agent_Memory_Write_Result::ok(
			sha1( $content ),
			$bytes,
			null,
			null === $metadata ? array() : $this->capabilities()->unsupported_metadata_fields( array_keys( $metadata->to_array() ), 'persist' )
		);
	}

	/**
	 * Whether a write must replace the target instead of writing it in place.
	 *
	 * Only real filesystem paths qualify: the `dmprivate://` wrapper reports
	 * every file writable and access control there is the database.
	 *
	 * @param string $filepath Target file.
	 * @param string $dir      Directory holding the target.
	 */
	private static function needs_replace_fallback( string $filepath, string $dir ): bool {
		if ( PrivateFilesStreamWrapper::owns( $filepath ) ) {
			return false;
		}

		clearstatcache( true, $filepath );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Mirrors WP_Filesystem_Direct.
		return is_file( $filepath ) && ! is_writable( $filepath ) && is_writable( $dir );
	}

	/**
	 * Write a temporary file beside the target, verify it, then rename it over
	 * the target.
	 *
	 * @param string $filepath Target file.
	 * @param string $content  Full content.
	 * @return bool True when the target now holds exactly $content.
	 */
	private static function replace_via_temp_file( string $filepath, string $content ): bool {
		$temp = dirname( $filepath ) . '/.' . basename( $filepath ) . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported as io.
		$written = @file_put_contents( $temp, $content );
		clearstatcache( true, $temp );

		$verified = strlen( $content ) === $written
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable temp files fail verification.
			&& hash( 'sha256', $content ) === @hash_file( 'sha256', $temp );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- Same-directory atomic replace.
		if ( ! $verified || ! @rename( $temp, $filepath ) ) {
			clearstatcache( true, $temp );
			if ( file_exists( $temp ) ) {
				wp_delete_file( $temp );
			}
			return false;
		}

		clearstatcache( true, $filepath );
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function exists( WP_Agent_Memory_Scope $scope ): bool {
		$filepath = $this->resolve_filepath( $scope );
		return null !== $filepath && file_exists( $filepath );
	}

	/**
	 * @inheritDoc
	 */
	public function delete( WP_Agent_Memory_Scope $scope ): WP_Agent_Memory_Write_Result {
		$filepath = $this->resolve_filepath( $scope );
		if ( null === $filepath ) {
			return WP_Agent_Memory_Write_Result::failure( 'invalid_path' );
		}

		if ( ! file_exists( $filepath ) ) {
			// Idempotent: deleting a missing file is success.
			return WP_Agent_Memory_Write_Result::ok( '', 0 );
		}

		$deleted = wp_delete_file( $filepath );

		if ( ! $deleted ) {
			return WP_Agent_Memory_Write_Result::failure( 'io' );
		}

		return WP_Agent_Memory_Write_Result::ok( '', 0 );
	}

	/**
	 * @inheritDoc
	 */
	public function list_layer( WP_Agent_Memory_Scope $scope_query, ?WP_Agent_Memory_Query $query = null ): array {
		$layer_dir = $this->resolve_layer_directory( $scope_query );

		if ( ! is_dir( $layer_dir ) ) {
			return array();
		}

		$entries = array();

		foreach ( array_diff( scandir( $layer_dir ), array( '.', '..' ) ) as $entry ) {
			if ( 'index.php' === $entry ) {
				continue;
			}

			$path = $layer_dir . '/' . $entry;

			if ( ! is_file( $path ) ) {
				continue;
			}

			$mtime     = filemtime( $path );
			$entries[] = new WP_Agent_Memory_List_Entry(
				$entry,
				$scope_query->layer,
				(int) filesize( $path ),
				false === $mtime ? null : (int) $mtime,
				null,
				$this->unsupported_query_fields( $query )
			);
		}

		return $entries;
	}

	/**
	 * @inheritDoc
	 *
	 * Walks the filesystem recursively under `{layer_dir}/{prefix}/`.
	 * Returned filenames are relative paths from the layer root,
	 * including the prefix (e.g. `daily/2026/04/17.md`).
	 */
	public function list_subtree( WP_Agent_Memory_Scope $scope_query, string $prefix, ?WP_Agent_Memory_Query $query = null ): array {
		$prefix = trim( $prefix, '/' );
		if ( '' === $prefix ) {
			return array();
		}

		$layer_dir   = $this->resolve_layer_directory( $scope_query );
		$subtree_dir = $layer_dir . '/' . $prefix;

		if ( ! is_dir( $subtree_dir ) ) {
			return array();
		}

		$entries  = array();
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $subtree_dir, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file_info ) {
			if ( ! $file_info->isFile() ) {
				continue;
			}

			$path = $file_info->getPathname();
			if ( 'index.php' === basename( $path ) ) {
				continue;
			}

			// Compute filename relative to the layer root (with prefix).
			$relative = ltrim( substr( $path, strlen( $layer_dir ) ), '/' );

			$mtime     = $file_info->getMTime();
			$entries[] = new WP_Agent_Memory_List_Entry(
				$relative,
				$scope_query->layer,
				(int) $file_info->getSize(),
				false === $mtime ? null : (int) $mtime,
				null,
				$this->unsupported_query_fields( $query )
			);
		}

		// Stable ordering — callers can rely on filename-sorted output.
		usort(
			$entries,
			static fn( $a, $b ) => strcmp( $a->filename, $b->filename )
		);

		return $entries;
	}

	/**
	 * @return string[]
	 */
	private function unsupported_query_fields( ?WP_Agent_Memory_Query $query ): array {
		if ( null === $query ) {
			return array();
		}

		$capabilities = $this->capabilities();
		return array_values( array_unique( array_merge(
			$capabilities->unsupported_metadata_fields( $query->metadata_fields, 'read' ),
			$capabilities->unsupported_metadata_fields( $query->filter_fields(), 'filter' ),
			null === $query->order_by ? array() : $capabilities->unsupported_metadata_fields( array( $query->order_by ), 'rank' )
		) ) );
	}

	// =========================================================================
	// Internal path resolution
	// =========================================================================

	/**
	 * Resolve a scope to its absolute filesystem path, honoring registered
	 * convention paths (e.g. a composed AGENTS.md).
	 *
	 * Returns null when the filename is not a valid memory filename
	 * ({@see AgentMemory::filename_error()}) or when the resolved path would
	 * land outside the layer directory, so no read or write happens.
	 */
	private function resolve_filepath( WP_Agent_Memory_Scope $scope ): ?string {
		if ( null !== AgentMemory::filename_error( $scope->filename ) ) {
			return null;
		}

		$layer_dir = rtrim( $this->resolve_layer_directory( $scope ), '/' );

		// Convention-path files (e.g. AGENTS.md) override the layer directory.
		$convention = MemoryFileRegistry::resolve_filepath( $scope->filename, $layer_dir );
		if ( null !== $convention ) {
			return $convention;
		}

		$filepath = $layer_dir . '/' . $scope->filename;

		return self::is_contained( $filepath, $layer_dir ) ? $filepath : null;
	}

	/**
	 * Whether a file path stays inside a directory once symlinks resolve.
	 *
	 * The filename is already restricted to plain relative segments, so the
	 * lexical path is contained. This additionally resolves the deepest
	 * existing ancestor of the path (or the file itself) and requires it to
	 * stay under the resolved layer directory. Stream-wrapper paths
	 * (`dmprivate://`) have no symlinks and are accepted lexically.
	 *
	 * @param string $filepath  Candidate file path.
	 * @param string $layer_dir Layer directory without trailing slash.
	 */
	private static function is_contained( string $filepath, string $layer_dir ): bool {
		if ( ! str_starts_with( $filepath, $layer_dir . '/' ) ) {
			return false;
		}

		if ( str_contains( $layer_dir, '://' ) ) {
			return true;
		}

		$real_layer = realpath( $layer_dir );
		if ( false === $real_layer ) {
			// Nothing below a missing layer directory exists yet.
			return true;
		}

		$probe     = $filepath;
		$layer_len = strlen( $layer_dir );
		$probe_len = strlen( $probe );
		while ( $probe_len > $layer_len ) {
			if ( file_exists( $probe ) || is_link( $probe ) ) {
				$real_probe = realpath( $probe );
				return false !== $real_probe && str_starts_with( $real_probe, rtrim( $real_layer, '/' ) . '/' );
			}
			$probe     = dirname( $probe );
			$probe_len = strlen( $probe );
		}

		return true;
	}

	/**
	 * Resolve the on-disk directory for a given (layer, user_id, agent_id).
	 */
	private function resolve_layer_directory( WP_Agent_Memory_Scope $scope ): string {
		switch ( $scope->layer ) {
			case MemoryFileRegistry::LAYER_SHARED:
				return $this->directory_manager->get_shared_directory();
			case MemoryFileRegistry::LAYER_USER:
				return $this->directory_manager->get_user_directory( $scope->user_id );
			case MemoryFileRegistry::LAYER_PRINCIPAL:
				return $this->directory_manager->get_principal_directory( $scope->user_id, $scope->agent_id );
			case MemoryFileRegistry::LAYER_NETWORK:
				return $this->directory_manager->get_network_directory();
			case MemoryFileRegistry::LAYER_AGENT:
			default:
				return $this->directory_manager->resolve_agent_directory( array(
					'agent_id' => $scope->agent_id,
					'user_id'  => $scope->user_id,
				) );
		}
	}
}
