<?php
/**
 * Agent-owned bundle skill files and explicit shared skill selection.
 *
 * @package DataMachine\Core\Agents
 */

namespace DataMachine\Core\Agents;

use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\BaseRepository;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FilesystemHelper;
use DataMachine\Core\FilesRepository\PrivateFilesStreamWrapper;
use DataMachine\Core\FilesRepository\PrivateFilesTable;
use DataMachine\Engine\Bundle\BundleRelativePath;
use DataMachine\Engine\Bundle\BundleValidationException;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class AgentSkills {

	public const NAME_PATTERN    = '^[a-z0-9]+(?:-[a-z0-9]+)*$';
	public const MAX_NAME        = 64;
	public const MAX_DESCRIPTION = 1024;
	public const MAX_BODY        = 65536;
	private const MAX_DOCUMENT   = self::MAX_BODY + 8192;

	public function __construct( private array $agent ) {}

	public static function valid_name( mixed $name ): bool {
		return is_string( $name ) && strlen( $name ) <= self::MAX_NAME && 1 === preg_match( '/' . self::NAME_PATTERN . '/D', $name );
	}

	/** An empty policy clears the selection. Unknown names are portable. */
	public static function normalize_policy( mixed $policy ): array|WP_Error {
		if ( array() === $policy ) {
			return array(
				'mode'    => 'explicit',
				'allowed' => array(),
			);
		}
		if ( ! is_array( $policy ) || 'explicit' !== ( $policy['mode'] ?? null ) || ! is_array( $policy['allowed'] ?? null ) || ! array_is_list( $policy['allowed'] ) || array_diff( array_keys( $policy ), array( 'mode', 'allowed' ) ) || array_filter( $policy['allowed'], static fn( $name ) => ! self::valid_name( $name ) ) ) {
			return self::error( 'skill_policy must have mode "explicit" and an allowed list of skill slugs.', 400 );
		}
		return array(
			'mode'    => 'explicit',
			'allowed' => array_values( array_unique( $policy['allowed'] ) ),
		);
	}

	public function listing(): array|WP_Error {
		try {
			$own     = array_map( array( self::class, 'summary' ), $this->own() );
			$shared  = array();
			$allowed = $this->allowed();
			foreach ( $this->shared() as $name => $skill ) {
				$shared[ $name ] = self::summary( $skill ) + array(
					'picked'    => in_array( $skill['name'], $allowed, true ),
					'available' => true,
				);
			}
			foreach ( $allowed as $name ) {
				$shared[ $name ] ??= array(
					'name'        => $name,
					'description' => '',
					'picked'      => true,
					'available'   => false,
				);
			}
			ksort( $shared, SORT_STRING );
			return array(
				'own'    => array_values( $own ),
				'shared' => array_values( $shared ),
			);
		} catch ( BundleValidationException $error ) {
			return self::error( $error->getMessage(), 409 );
		}
	}

	public function read( string $name ): array|WP_Error {
		if ( ! self::valid_name( $name ) ) {
			return self::error( 'Skill name must be a lowercase slug of at most 64 bytes.', 400 );
		}
		try {
			$own = $this->own();
			if ( isset( $own[ $name ] ) ) {
				return array_intersect_key( $own[ $name ], array_flip( array( 'name', 'description', 'instructions', 'files' ) ) );
			}
		} catch ( BundleValidationException $error ) {
			return self::error( $error->getMessage(), 409 );
		}
		$shared = in_array( $name, $this->allowed(), true ) ? ( $this->shared()[ $name ] ?? null ) : null;
		if ( null === $shared ) {
			return self::error( 'Skill is not available to this agent.', 404 );
		}
		try {
			$body = ( $shared['read'] )();
		} catch ( \Throwable $error ) {
			return self::error( 'Shared skill instructions could not be read.', 503 );
		}
		if ( ! is_string( $body ) || strlen( $body ) > self::MAX_BODY ) {
			return self::error( 'Shared skill instructions must be text of at most 65536 bytes.', 503 );
		}
		return self::summary( $shared ) + array(
			'instructions' => $body,
			'files'        => array(),
		);
	}

	public function save( string $name, string $description, string $instructions ): array|WP_Error {
		$description = trim( $description );
		if ( '' === $description || strlen( $description ) > self::MAX_DESCRIPTION || preg_match( '/[\x00-\x1f\x7f]/', $description ) || ! preg_match( '//u', $description ) ) {
			return self::error( 'Skill description must be a single line of UTF-8 text, 1–1024 bytes.', 400 );
		}
		if ( strlen( $instructions ) > self::MAX_BODY || str_contains( $instructions, "\0" ) || ! preg_match( '//u', $instructions ) ) {
			return self::error( 'Skill instructions must be UTF-8 text of at most 65536 bytes.', 400 );
		}
		$document = "---\nname: {$name}\ndescription: " . wp_json_encode( $description, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n---\n" . $instructions;
		return $this->mutate( $name, $document );
	}

	public function delete( string $name ): array|WP_Error {
		return $this->mutate( $name, null );
	}

	private static function summary( array $skill ): array {
		return array_intersect_key( $skill, array_flip( array( 'name', 'description' ) ) );
	}

	private function allowed(): array {
		$policy = self::normalize_policy( $this->agent['agent_config']['datamachine_subagent']['skill_policy'] ?? array() );
		return is_wp_error( $policy ) ? array() : $policy['allowed'];
	}

	private function shared(): array {
		$shared = array();
		/**
		 * Registers site-wide shared skills. Keys are skill slugs; values contain
		 * a description and a zero-argument `read` callable returning instructions.
		 *
		 * @param array $skills Shared skill definitions.
		 */
		foreach ( (array) apply_filters( 'datamachine_shared_skills', array() ) as $key => $definition ) {
			$name = (string) $key;
			if ( self::valid_name( $name ) && is_array( $definition ) && is_string( $definition['description'] ?? null ) && strlen( $definition['description'] ) <= self::MAX_DESCRIPTION && is_callable( $definition['read'] ?? null ) ) {
				$shared[ $name ] = array(
					'name'        => $name,
					'description' => $definition['description'],
					'read'        => $definition['read'],
				);
			}
		}
		return $shared;
	}

	private function hashes(): array {
		return (array) ( $this->agent['agent_config']['datamachine_subagent']['skills'] ?? array() );
	}

	/** Use the bundle path validator and reject symlinks even within the private root. */
	private function path( string $relative ): string {
		$directory = new DirectoryManager();
		$identity  = $directory->get_agent_identity_directory( $this->agent['agent_slug'] );
		$root      = $directory->get_private_base_directory();
		$path      = BundleRelativePath::contained_join( $identity . '/skills', $relative, 'skill' );
		$cursor    = $root;
		foreach ( explode( '/', substr( $path, strlen( $root ) + 1 ) ) as $segment ) {
			$cursor .= '/' . $segment;
			if ( is_link( $cursor ) ) {
				throw new BundleValidationException( 'Skill paths cannot contain symbolic links.' );
			}
		}
		return $path;
	}

	private function own(): array {
		$skills = array();
		$hashes = $this->hashes();
		foreach ( $hashes as $relative => $hash ) {
			$relative  = (string) $relative;
			$path      = $this->path( $relative );
			$is_flat   = ! str_contains( $relative, '/' ) && str_ends_with( $relative, '.md' );
			$is_folder = 1 === preg_match( '~^[^/]+/SKILL\.md$~D', $relative );
			if ( ! $is_flat && ! $is_folder ) {
				continue;
			}
			$contents = is_file( $path ) ? file_get_contents( $path, false, null, 0, self::MAX_DOCUMENT + 1 ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Validated private path.
			if ( ! is_string( $contents ) || strlen( $contents ) > self::MAX_DOCUMENT || ! is_string( $hash ) || ! hash_equals( $hash, hash( 'sha256', $contents ) ) ) {
				throw new BundleValidationException( 'Skill file is missing, too large, or does not match its recorded hash.' );
			}
			$folder = $is_folder ? dirname( $relative ) : '';
			$fields = self::parse( $contents );
			$name   = $fields['name'] ?? ( $is_flat ? pathinfo( $relative, PATHINFO_FILENAME ) : $folder );
			if ( ! self::valid_name( $name ) ) {
				continue;
			}
			$files = array();
			foreach ( array_keys( $hashes ) as $file ) {
				if ( '' !== $folder && $relative !== $file && str_starts_with( (string) $file, $folder . '/' ) ) {
					$files[] = substr( $file, strlen( $folder ) + 1 );
				}
			}
			sort( $files, SORT_STRING );
			$skills[ $name ] = array(
				'name'         => $name,
				'description'  => $fields['description'] ?? '',
				'instructions' => $fields['instructions'],
				'files'        => $files,
				'document'     => $contents,
				'entry'        => $relative,
				'folder'       => $folder,
			);
		}
		ksort( $skills, SORT_STRING );
		return $skills;
	}

	/** Read the two scalar front-matter fields without interpreting other YAML keys. */
	private static function parse( string $contents ): array {
		if ( ! preg_match( '/\A---[ \t]*\r?\n(.*?)\r?\n---[ \t]*(?:\r?\n|\z)/s', $contents, $header ) ) {
			return array( 'instructions' => $contents );
		}
		$fields = array( 'instructions' => substr( $contents, strlen( $header[0] ) ) );
		foreach ( array( 'name', 'description' ) as $key ) {
			if ( ! preg_match( '/^' . $key . ':[ \t]*(.*)((?:\n[ \t]+[^\n]*)*)/m', $header[1], $match ) ) {
				continue;
			}
			$value = trim( $match[1] );
			if ( preg_match( '/^[>|][-+]?$/D', $value ) ) {
				$value = trim( (string) preg_replace( '/\n[ \t]+/', ' ', $match[2] ) );
			} elseif ( str_starts_with( $value, '"' ) ) {
				$value = json_decode( $value, true );
			} elseif ( str_starts_with( $value, "'" ) && str_ends_with( $value, "'" ) ) {
				$value = str_replace( "''", "'", substr( $value, 1, -1 ) );
			} else {
				$value = trim( (string) preg_replace( '/[ \t]+#.*/', '', $value ) );
			}
			if ( is_string( $value ) ) {
				$fields[ $key ] = substr( $value, 0, self::MAX_DESCRIPTION );
			}
		}
		return $fields;
	}

	/** Stage complete writes; roll back the private file changes if metadata cannot be saved. */
	private function mutate( string $name, ?string $document ): array|WP_Error {
		if ( ! self::valid_name( $name ) ) {
			return self::error( 'Skill name must be a lowercase slug of at most 64 bytes.', 400 );
		}
		global $wpdb;
		$agents      = new Agents();
		$id          = (int) $this->agent['agent_id'];
		$directory   = new DirectoryManager();
		$stage       = '';
		$undo        = array();
		$transaction = false;
		$stream      = false;
		try {
			$stage  = $this->path( '.skill-' . bin2hex( random_bytes( 12 ) ) );
			$stream = PrivateFilesStreamWrapper::owns( $stage );
			// Resolve the private table before opening a transaction (DDL can commit implicitly).
			if ( $stream ) {
				PrivateFilesTable::ensure();
			}
			$transaction = self::query( 'START TRANSACTION' );
			if ( ! $transaction ) {
				return self::error( 'Could not start the skill update.', 500 );
			}
			if ( ! BaseRepository::is_sqlite() ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the agent row for the file/hash update.
				$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT agent_id FROM %i WHERE agent_id = %d FOR UPDATE', $agents->get_table_name(), $id ) );
				if ( $id !== (int) $locked ) {
					return self::error( 'Could not lock the agent for the skill update.', 409 );
				}
			}
			$this->agent = $agents->get_agent( $id ) ?? array();
			if ( ! $this->agent ) {
				return self::error( 'Agent not found.', 404 );
			}
			$skill = $this->own()[ $name ] ?? null;
			if ( null === $document && null === $skill ) {
				return self::error( 'Agent-owned skill not found.', 404 );
			}
			$hashes = $this->hashes();
			$entry  = $skill['entry'] ?? $name . '/SKILL.md';
			$target = $this->path( $entry );
			if ( null === $skill && ( file_exists( dirname( $target ) ) || isset( $hashes[ $entry ] ) ) ) {
				return self::error( 'Skill folder is already in use.', 409 );
			}
			if ( ! $directory->ensure_directory_exists( $stage ) ) {
				return self::error( 'Could not stage the skill update.', 500 );
			}
			if ( null === $document ) {
				$folder = $skill['folder'];
				$target = '' === $folder ? $target : $this->path( $folder );
				self::move( $target, $stage . '/old' );
				$undo[] = array( $stage . '/old', $target );
				foreach ( array_keys( $hashes ) as $file ) {
					if ( $entry === $file || ( '' !== $folder && str_starts_with( (string) $file, $folder . '/' ) ) ) {
						unset( $hashes[ $file ] );
					}
				}
			} else {
				if ( ! FilesystemHelper::put_private_contents( $stage . '/new', $document ) || ! is_file( $stage . '/new' ) ) {
					throw new BundleValidationException( 'Could not write skill instructions.' );
				}
				if ( null === $skill ) {
					$staged_folder = $stage . '/folder';
					if ( ! $directory->ensure_directory_exists( $staged_folder ) ) {
						throw new BundleValidationException( 'Could not create the skill folder.' );
					}
					self::move( $stage . '/new', $staged_folder . '/SKILL.md' );
					self::move( $staged_folder, dirname( $target ) );
					$undo[] = array( dirname( $target ), $staged_folder );
				} else {
					// Preserve companion files and keep replacement of the entry atomic on disk.
					if ( ! $stream && ! FilesystemHelper::put_private_contents( $stage . '/old', $skill['document'] ) ) {
						throw new BundleValidationException( 'Could not back up the skill instructions.' );
					}
					self::move( $stage . '/new', $target );
					$undo[] = array( $stage . '/old', $target );
				}
				$hashes[ $entry ] = hash( 'sha256', $document );
			}
			$config                                   = $this->agent['agent_config'];
			$config['datamachine_subagent']['skills'] = $hashes;
			if ( ! $agents->update_agent( $id, array( 'agent_config' => $config ) ) || ! self::query( 'COMMIT' ) ) {
				return self::error( 'Could not commit the skill update.', 500 );
			}
			$transaction                 = false;
			$this->agent['agent_config'] = $config;
			return array( 'name' => $name );
		} catch ( BundleValidationException $error ) {
			return self::error( $error->getMessage(), 409 );
		} finally {
			if ( $transaction ) {
				try {
					if ( ! $stream ) {
						foreach ( array_reverse( $undo ) as list( $from, $to ) ) {
							self::move( $from, $to );
						}
					}
				} finally {
					self::query( 'ROLLBACK' );
				}
			}
			if ( '' !== $stage && is_dir( $stage ) ) {
				self::remove_stage( $stage );
			}
		}
	}

	private static function query( string $sql ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Fixed transaction commands only.
		return false !== $wpdb->query( $sql );
	}

	private static function move( string $from, string $to ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- Private stream or local atomic rename.
		if ( ! @rename( $from, $to ) ) {
			throw new BundleValidationException( 'Could not move staged skill files.' );
		}
	}

	private static function remove_stage( string $stage ): void {
		$entries = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $stage, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $entries as $file ) {
			if ( ! $file->isLink() && $file->isDir() ) {
				rmdir( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Supports the private stream wrapper.
			} else {
				wp_delete_file( $file->getPathname() );
			}
		}
		rmdir( $stage ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Supports the private stream wrapper.
	}

	private static function error( string $message, int $status ): WP_Error {
		return new WP_Error( 'datamachine_agent_skill_error', $message, array( 'status' => $status ) );
	}
}
