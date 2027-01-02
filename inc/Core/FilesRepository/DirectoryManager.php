<?php
/**
 * Directory path management for hierarchical file storage.
 *
 * Provides pipeline → flow → job directory structure with WordPress-native
 * path operations. Public job media (pipeline-*, standalone) lives under
 * `uploads/datamachine-files/`. Private layers (agent memory, user profiles,
 * network/shared context, email attachments, the DataPacket store and job
 * artifacts) resolve through get_private_base_directory(), which owns the
 * private root.
 *
 * @package DataMachine\Core\FilesRepository
 * @since 0.2.1
 */

namespace DataMachine\Core\FilesRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DirectoryManager {

	/**
	 * Repository directory name
	 */
	private const REPOSITORY_DIR = 'datamachine-files';

	/**
	 * Constant a host may define with an absolute path for the private root.
	 */
	public const PRIVATE_DIR_CONSTANT = 'DATAMACHINE_PRIVATE_FILES_DIR';

	/**
	 * Network option holding the 0.229.x private-root key (migration source only).
	 */
	public const PRIVATE_KEY_OPTION = 'datamachine_private_files_key';

	/**
	 * Directory under the private root that holds job artifact files.
	 *
	 * Artifact records store paths relative to the private root
	 * (`datamachine-artifacts/jobs/<id>/<file>.json`).
	 */
	public const JOB_ARTIFACTS_DIR = 'datamachine-artifacts';

	/**
	 * Private roots whose protection files were verified this request.
	 *
	 * @var array<string,bool>
	 */
	private static array $protected_roots = array();

	/**
	 * Whether agent file scaffolding has been verified this request.
	 *
	 * @var bool
	 */
	private static bool $agent_files_ensured   = false;
	private static ?int $default_agent_user_id = null;

	/**
	 * Ensure default memory files exist across layers (SOUL.md + MEMORY.md in agent, USER.md in user).
	 *
	 * Lazy self-healing: runs at most once per PHP request on the first
	 * call. If any registered memory files are missing, recreates them
	 * from scaffold defaults without overwriting existing files.
	 *
	 * Call this from any read path that depends on agent files existing
	 * (directives, REST API, CLI, etc.). The static flag makes repeated
	 * calls free.
	 *
	 * @since 0.32.0
	 * @return void
	 */
	public static function ensure_agent_files(): void {
		if ( self::$agent_files_ensured ) {
			return;
		}

		self::$agent_files_ensured = true;

		if ( function_exists( 'datamachine_ensure_default_memory_files' ) ) {
			datamachine_ensure_default_memory_files();
		}
	}

	/**
	 * Reset the ensure-agent-files flag. For testing only.
	 *
	 * @since 0.32.0
	 * @return void
	 */
	public static function reset_ensure_flag(): void {
		self::$agent_files_ensured = false;
	}

	/** Reset the request-local default owner lookup. */
	public static function reset_default_agent_user_id_cache(): void {
		self::$default_agent_user_id = null;
	}

	/**
	 * Get pipeline directory path
	 *
	 * @param int|string $pipeline_id Pipeline ID or 'direct' for direct execution
	 * @return string Full path to pipeline directory
	 */
	public function get_pipeline_directory( int|string $pipeline_id ): string {
		return $this->get_public_base_directory() . "/pipeline-{$pipeline_id}";
	}

	/**
	 * Get the public repository root for the current site.
	 *
	 * Holds job media that publish handlers hand out by URL (pipeline-*,
	 * standalone). Never put private files here.
	 *
	 * @return string Base directory path (without trailing slash).
	 */
	public function get_public_base_directory(): string {
		$upload_dir = wp_upload_dir();
		return trailingslashit( $upload_dir['basedir'] ) . self::REPOSITORY_DIR;
	}

	/**
	 * Get the private root for the current site.
	 *
	 * The root is never web-served by default ({@see PrivateFilesBackend}):
	 * 1) DATAMACHINE_PRIVATE_FILES_DIR (absolute path) when defined.
	 * 2) A writable directory outside every web root, detected once.
	 * 3) Otherwise `dmprivate://<blog_id>`, a stream wrapper over the
	 *    database ({@see PrivateFilesStreamWrapper}).
	 *
	 * For directory roots, subsites nest under `<dir>/sites/<blog_id>` and the
	 * root is created on first use with an index.php and an Apache deny
	 * .htaccess as defense in depth.
	 *
	 * @return string Private root path (without trailing slash).
	 */
	public function get_private_base_directory(): string {
		$backend = PrivateFilesBackend::resolve();

		if ( PrivateFilesBackend::TYPE_DATABASE === $backend['type'] ) {
			PrivateFilesStreamWrapper::register();
			return PrivateFilesStreamWrapper::root_for( (int) get_current_blog_id() );
		}

		$root = self::site_root_for( $backend['path'] );
		self::protect_private_root( $root );

		return $root;
	}

	/**
	 * The current site's root inside a network-level private directory.
	 *
	 * @param string $network_root Network-level directory.
	 */
	public static function site_root_for( string $network_root ): string {
		$root = rtrim( $network_root, '/\\' );
		if ( is_multisite() && ! is_main_site() ) {
			$root .= '/sites/' . get_current_blog_id();
		}
		return $root;
	}

	/**
	 * The 0.229.x private root, `uploads/datamachine-files/private-<key>`.
	 *
	 * That directory is web-served on hosts that ignore .htaccess, so it is
	 * only used as a migration source. Null when no key was ever generated.
	 */
	public function get_legacy_private_directory(): ?string {
		$stored = (string) get_site_option( self::PRIVATE_KEY_OPTION, '' );
		if ( ! self::is_valid_private_key( $stored ) ) {
			return null;
		}

		return $this->get_public_base_directory() . '/private-' . $stored;
	}

	/** Reset request-local private-root caches. For testing only. */
	public static function reset_private_base_cache(): void {
		self::$protected_roots = array();
		PrivateFilesBackend::reset();
		PrivateFilesTable::reset_cache();
	}

	/**
	 * Whether a stored key is usable as a private-root key.
	 *
	 * @param string $key Candidate key.
	 */
	private static function is_valid_private_key( string $key ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9]{32,}$/', $key );
	}

	/**
	 * Create the private root with its protection files, once per request.
	 *
	 * @param string $root Private root path.
	 */
	private static function protect_private_root( string $root ): void {
		if ( isset( self::$protected_roots[ $root ] ) || PrivateFilesStreamWrapper::owns( $root ) ) {
			return;
		}
		self::$protected_roots[ $root ] = true;

		$created = false;
		if ( ! is_dir( $root ) ) {
			if ( ! wp_mkdir_p( $root ) ) {
				return;
			}
			$created = true;
		}

		self::write_index_file( $root );
		PrivateRootOwnership::claim( $root, $created );

		$htaccess = $root . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "# Data Machine private files. Never served over HTTP.\n"
				. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
				. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Bootstrap protection file; WP_Filesystem may not be initialized.
			file_put_contents( $htaccess, $rules );
		}
	}

	/**
	 * Add protection files to the public repository root, once per request.
	 *
	 * The public root only ever holds downloaded media. A silent index.php
	 * stops directory listing, and an Apache .htaccess (inherited by every
	 * pipeline/flow files directory below it) refuses script and markup
	 * extensions as defense in depth behind download type validation.
	 */
	public function protect_public_root(): void {
		$root = $this->get_public_base_directory();
		if ( isset( self::$protected_roots[ $root ] ) ) {
			return;
		}
		self::$protected_roots[ $root ] = true;

		if ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) {
			return;
		}

		self::write_index_file( $root );

		$htaccess = $root . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "# Data Machine public files. Static media only.\n"
				. "<FilesMatch \"(?i)\\.(php[0-9]?|phtml|pht|phar|phps|s?html?|xhtml|svgz?|js|mjs|cgi|pl|py|sh|asp|aspx|jsp)$\">\n"
				. "\t<IfModule mod_authz_core.c>\n\t\tRequire all denied\n\t</IfModule>\n"
				. "\t<IfModule !mod_authz_core.c>\n\t\tOrder deny,allow\n\t\tDeny from all\n\t</IfModule>\n"
				. "</FilesMatch>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Bootstrap protection file; WP_Filesystem may not be initialized.
			file_put_contents( $htaccess, $rules );
		}
	}

	/**
	 * Write a silent index.php so the directory is never listed.
	 *
	 * @param string $directory Existing directory.
	 */
	private static function write_index_file( string $directory ): void {
		$index = $directory . '/index.php';
		if ( ! is_dir( $directory ) || file_exists( $index ) ) {
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Bootstrap protection file; WP_Filesystem may not be initialized.
		file_put_contents( $index, "<?php\n// Silence is golden.\n" );
	}

	/**
	 * Get flow directory path
	 *
	 * @param int|string $pipeline_id Pipeline ID or 'direct' for direct execution
	 * @param int|string $flow_id Flow ID or 'direct' for direct execution
	 * @return string Full path to flow directory
	 */
	public function get_flow_directory( int|string $pipeline_id, int|string $flow_id ): string {
		$pipeline_dir = $this->get_pipeline_directory( $pipeline_id );
		return "{$pipeline_dir}/flow-{$flow_id}";
	}

	/**
	 * Get job directory path
	 *
	 * @param int|string $pipeline_id Pipeline ID or 'direct' for direct execution
	 * @param int|string $flow_id Flow ID or 'direct' for direct execution
	 * @param int|string $job_id Job ID
	 * @return string Full path to job directory
	 */
	public function get_job_directory( int|string $pipeline_id, int|string $flow_id, int|string $job_id ): string {
		$flow_dir = $this->get_flow_directory( $pipeline_id, $flow_id );
		return "{$flow_dir}/jobs/job-{$job_id}";
	}

	/**
	 * Get the content-addressed DataPacket directory for a hash.
	 *
	 * @param int    $schema_version Packet store schema version.
	 * @param string $content_hash Content hash.
	 * @return string Full path to packet directory.
	 */
	public function get_data_packet_store_directory( int $schema_version, string $content_hash ): string {
		$prefix = substr( $content_hash, 0, 2 );

		return $this->get_data_packet_store_root() . "/v{$schema_version}/{$prefix}";
	}

	/**
	 * Get the DataPacket store root (private).
	 *
	 * @return string Full path to the packet store root.
	 */
	public function get_data_packet_store_root(): string {
		return $this->get_private_base_directory() . '/data-packets';
	}

	/**
	 * Get the directory for downloaded email attachments (private).
	 *
	 * @return string Full path to the email attachments directory.
	 */
	public function get_email_attachments_directory(): string {
		return $this->get_private_base_directory() . '/email-attachments';
	}

	/** Private generated documents subject to the existing file retention window. */
	public function get_filled_documents_directory(): string {
		return $this->get_private_base_directory() . '/filled-documents';
	}

	/**
	 * Get the job artifacts directory root (private).
	 *
	 * @return string Full path to `<private>/datamachine-artifacts/jobs`.
	 */
	public function get_job_artifacts_directory(): string {
		return $this->get_private_base_directory() . '/' . self::JOB_ARTIFACTS_DIR . '/jobs';
	}

	/**
	 * Get flow files directory path
	 *
	 * @param int|string $pipeline_id Pipeline ID or 'direct' for direct execution
	 * @param int|string $flow_id Flow ID or 'direct' for direct execution
	 * @return string Full path to flow files directory
	 */
	public function get_flow_files_directory( int|string $pipeline_id, int|string $flow_id ): string {
		$flow_dir = $this->get_flow_directory( $pipeline_id, $flow_id );
		return "{$flow_dir}/flow-{$flow_id}-files";
	}

	/**
	 * Get the files directory for standalone execution.
	 *
	 * Standalone contexts run outside any pipeline or flow, so their files
	 * live in an isolated bucket, scoped to the job when one is known.
	 *
	 * @param int|string|null $job_id Optional job ID.
	 * @return string Full path to standalone files directory
	 */
	public function get_standalone_files_directory( int|string|null $job_id = null ): string {
		$base = $this->get_public_base_directory() . '/standalone';

		if ( null !== $job_id && '' !== (string) $job_id ) {
			$base .= '/job-' . sanitize_file_name( (string) $job_id );
		}

		return "{$base}/files";
	}

	/**
	 * Resolve the files directory for a file context.
	 *
	 * Flow and direct contexts carry pipeline/flow identifiers and map to the
	 * flow files directory. Standalone contexts carry null identifiers and map
	 * to the standalone files bucket.
	 *
	 * @param array $context File context (pipeline_id, flow_id, optional job_id).
	 * @return string Full path to the files directory
	 */
	public function get_files_directory_for_context( array $context ): string {
		$pipeline_id = $context['pipeline_id'] ?? null;
		$flow_id     = $context['flow_id'] ?? null;

		if ( null === $pipeline_id || '' === $pipeline_id || null === $flow_id || '' === $flow_id ) {
			return $this->get_standalone_files_directory( $context['job_id'] ?? null );
		}

		return $this->get_flow_files_directory( $pipeline_id, $flow_id );
	}

	/**
	 * Get shared site directory path.
	 *
	 * @since 0.36.1
	 * @return string Full path to shared directory.
	 */
	public function get_shared_directory(): string {
		return $this->get_private_base_directory() . '/shared';
	}

	/**
	 * Get first-class agent directory path by slug.
	 *
	 * @since 0.36.1
	 * @param string $agent_slug Agent slug.
	 * @return string Full path to agent identity directory.
	 */
	public function get_agent_identity_directory( string $agent_slug ): string {
		$safe_slug = sanitize_title( $agent_slug );

		return $this->get_private_base_directory() . "/agents/{$safe_slug}";
	}

	/**
	 * Get user layer directory path.
	 *
	 * On multisite, users are network-wide so USER.md must live in a
	 * network-global location — the main site's private root. On
	 * single-site installs, this is the site's private root.
	 *
	 * @since 0.36.1
	 * @since 0.48.0 Network-scoped on multisite (resolves to the main site's private root).
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string Full path to user layer directory.
	 */
	public function get_user_directory( int $user_id ): string {
		$base    = $this->get_network_base_directory();
		$user_id = absint( $user_id );

		return "{$base}/users/{$user_id}";
	}

	/**
	 * Get learned-memory storage private to one user of one agent.
	 *
	 * @param int $user_id  Authenticated WordPress user ID.
	 * @param int $agent_id Effective agent ID.
	 * @return string Full principal memory directory path.
	 */
	public function get_principal_directory( int $user_id, int $agent_id ): string {
		$user_id  = absint( $user_id );
		$agent_id = absint( $agent_id );
		if ( 0 === $user_id || 0 === $agent_id ) {
			throw new \InvalidArgumentException( 'Principal memory requires a positive user ID and agent ID.' );
		}

		$agent = $this->resolve_agent_directory( array( 'agent_id' => $agent_id ) );

		return "{$agent}/users/{$user_id}";
	}

	/**
	 * Get network-level directory path.
	 *
	 * Returns the network/ subdirectory under the network-global base.
	 * Used for NETWORK.md and other network-scoped files on multisite.
	 * On single-site installs, this resolves to the same base as shared/.
	 *
	 * @since 0.48.0
	 * @return string Full path to network directory.
	 */
	public function get_network_directory(): string {
		return $this->get_network_base_directory() . '/network';
	}

	/**
	 * Get the network-global private root.
	 *
	 * On multisite, resolves to the main site's private root so that
	 * network-scoped files (users/, network/) live in a single location
	 * regardless of which subsite is active. On single-site installs, this is
	 * the site's private root.
	 *
	 * @since 0.48.0
	 * @return string Base directory path (without trailing slash).
	 */
	public function get_network_base_directory(): string {
		if ( ! is_multisite() || get_current_blog_id() === get_main_site_id() ) {
			return $this->get_private_base_directory();
		}

		switch_to_blog( get_main_site_id() );
		try {
			return $this->get_private_base_directory();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Resolve effective user ID for layered memory context.
	 *
	 * @since 0.37.0
	 * @param int $user_id Optional user ID from request/payload.
	 * @return int Effective user ID.
	 */
	public function get_effective_user_id( int $user_id = 0 ): int {
		$user_id = absint( $user_id );

		if ( $user_id > 0 ) {
			return $user_id;
		}

		return self::get_default_agent_user_id();
	}

	/**
	 * Resolve the first-class agent slug for a user.
	 *
	 * Resolution order:
	 * 1) datamachine_agents.owner_id mapping
	 * 2) WordPress user_login
	 * 3) deterministic user-{id} fallback
	 *
	 * For multi-agent resolution, use resolve_agent_slug() instead — it
	 * accepts agent_id or agent_slug directly and only falls back to
	 * user-based lookup when neither is provided.
	 *
	 * @since 0.37.0
	 * @param int $user_id WordPress user ID.
	 * @return string Agent slug.
	 */
	public function get_agent_slug_for_user( int $user_id ): string {
		$user_id = $this->get_effective_user_id( $user_id );

		if ( class_exists( '\\DataMachine\\Core\\Database\\Agents\\Agents' ) ) {
			$agents_repo = new \DataMachine\Core\Database\Agents\Agents();
			$agent       = $agents_repo->get_by_owner_id( $user_id );

			if ( ! empty( $agent['agent_slug'] ) ) {
				return sanitize_title( (string) $agent['agent_slug'] );
			}
		}

		$user = get_user_by( 'id', $user_id );
		if ( $user && ! empty( $user->user_login ) ) {
			return sanitize_title( (string) $user->user_login );
		}

		return 'user-' . $user_id;
	}

	/**
	 * Resolve agent slug from the best available identifier.
	 *
	 * Multi-agent safe. Resolution order:
	 * 1) Explicit agent_slug (already resolved — just sanitize)
	 * 2) agent_id → lookup slug from agents table
	 * 3) user_id → fallback to get_agent_slug_for_user() (single-agent compat)
	 *
	 * @since 0.41.0
	 * @param array $context {
	 *     @type string $agent_slug Explicit agent slug.
	 *     @type int    $agent_id   Agent ID for DB lookup.
	 *     @type int    $user_id    WordPress user ID (fallback).
	 * }
	 * @return string Agent slug.
	 */
	public function resolve_agent_slug( array $context ): string {
		// 1) Explicit slug — fastest path.
		if ( ! empty( $context['agent_slug'] ) ) {
			return sanitize_title( (string) $context['agent_slug'] );
		}

		// 2) Agent ID → lookup.
		$agent_id = (int) ( $context['agent_id'] ?? 0 );
		if ( $agent_id > 0 && class_exists( '\\DataMachine\\Core\\Database\\Agents\\Agents' ) ) {
			$agents_repo = new \DataMachine\Core\Database\Agents\Agents();
			$agent       = $agents_repo->get_agent( $agent_id );

			if ( ! empty( $agent['agent_slug'] ) ) {
				return sanitize_title( (string) $agent['agent_slug'] );
			}
		}

		// 3) User ID fallback (single-agent compat).
		$user_id = (int) ( $context['user_id'] ?? 0 );
		return $this->get_agent_slug_for_user( $user_id );
	}

	/**
	 * Get first-class agent identity directory from the best available identifier.
	 *
	 * Multi-agent safe. Accepts the same context array as resolve_agent_slug().
	 *
	 * @since 0.41.0
	 * @param array $context See resolve_agent_slug() for keys.
	 * @return string Full path to agent identity directory.
	 */
	public function resolve_agent_directory( array $context ): string {
		$agent_id = (int) ( $context['agent_id'] ?? 0 );
		if ( $agent_id > 0 && class_exists( '\\DataMachine\\Core\\Database\\Agents\\Agents' ) ) {
			$agents_repo = new \DataMachine\Core\Database\Agents\Agents();
			$agent       = $agents_repo->get_agent( $agent_id );
			if ( is_array( $agent ) && ! empty( $agent['agent_slug'] ) ) {
				$slug      = sanitize_title( (string) $agent['agent_slug'] );
				$canonical = $agents_repo->get_by_slug( $slug );
				$is_legacy = 'default' === (string) ( $agent['instance_key'] ?? 'default' )
					&& (int) ( $canonical['agent_id'] ?? 0 ) === $agent_id;
				if ( ! $is_legacy ) {
					$scope_key = sprintf( '%s:%d:%s', $slug, (int) ( $agent['owner_id'] ?? 0 ), (string) ( $agent['instance_key'] ?? 'default' ) );
					$slug     .= '--' . substr( hash( 'sha256', $scope_key ), 0, 16 );
				}
				return $this->get_agent_identity_directory( $slug );
			}
		}

		return $this->get_agent_identity_directory( $this->resolve_agent_slug( $context ) );
	}

	/**
	 * Get first-class agent identity directory for a user context.
	 *
	 * For multi-agent resolution, use resolve_agent_directory() instead.
	 *
	 * @since 0.37.0
	 * @param int $user_id WordPress user ID (0 resolves to default user).
	 * @return string Full path to agent identity directory.
	 */
	public function get_agent_identity_directory_for_user( int $user_id = 0 ): string {
		$agent_slug = $this->get_agent_slug_for_user( $user_id );
		return $this->get_agent_identity_directory( $agent_slug );
	}

	/**
	 * Get the default agent user ID.
	 *
	 * For single-agent installs, returns the configured default or the first admin user.
	 *
	 * @since 0.37.0
	 * @return int Default agent user ID.
	 */
	public static function get_default_agent_user_id(): int {
		if ( defined( 'DATAMACHINE_DEFAULT_AGENT_USER' ) ) {
			return absint( DATAMACHINE_DEFAULT_AGENT_USER );
		}

		if ( null !== self::$default_agent_user_id ) {
			return self::$default_agent_user_id;
		}
		// Activation can run before the users table exists in WP-PHPUnit/Playground bootstraps.
		try {
			$admins = get_users( array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			) );
		} catch ( \Throwable $e ) {
			$admins = array();
		}

		self::$default_agent_user_id = ! empty( $admins ) ? absint( $admins[0] ) : 1;
		return self::$default_agent_user_id;
	}


	/**
	 * Ensure directory exists
	 *
	 * @param string $directory Directory path
	 * @return bool True if exists or was created
	 */
	public function ensure_directory_exists( string $directory ): bool {
		if ( ! file_exists( $directory ) ) {
			$created = wp_mkdir_p( $directory );
			if ( ! $created ) {
				do_action(
					'datamachine_log',
					'error',
					'DirectoryManager: Failed to create directory.',
					array(
						'path' => $directory,
					)
				);
				return false;
			}
		}
		return true;
	}
}
