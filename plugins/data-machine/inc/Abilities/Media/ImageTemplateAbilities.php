<?php
/**
 * Image Template Abilities
 *
 * Ability for rendering images from registered GD templates.
 * Complements ImageGenerationAbilities (AI image models) with
 * deterministic, text-heavy, brand-consistent graphic output.
 *
 * @package DataMachine\Abilities\Media
 * @since 0.32.0
 */

namespace DataMachine\Abilities\Media;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FilesystemHelper;
use DataMachine\Core\FilesRepository\FileStorage;

defined( 'ABSPATH' ) || exit;

class ImageTemplateAbilities {

	private static bool $registered = false;

	public function __construct() {
		self::ensure_registered();
	}

	/**
	 * Ensure the image-template abilities are registered.
	 *
	 * Safe to call multiple times — uses a static guard. Handles three
	 * timing states so registration is robust regardless of when the
	 * abilities registry is first touched in the request:
	 *
	 *   1. `doing_action( wp_abilities_api_init )` — register immediately
	 *      so the abilities land in this same dispatch pass.
	 *   2. `! did_action( wp_abilities_api_init )` — the action has not
	 *      fired yet. Attach a hook for the lazy fire.
	 *   3. otherwise — the action has already fired and completed. Do not
	 *      register; the public `wp_register_ability()` helper intentionally
	 *      enforces this lifecycle, and Data Machine must not bypass it by
	 *      writing through `WP_Abilities_Registry` directly.
	 *
	 * @return void
	 */
	public static function ensure_registered(): void {
		if ( self::$registered ) {
			return;
		}

		$definitions = self::get_ability_definitions();

		$register_via_helper = static function () use ( $definitions ): void {
			foreach ( $definitions as $name => $args ) {
				wp_register_ability( $name, $args );
			}
		};

		if ( doing_action( 'wp_abilities_api_init' ) ) {
			$register_via_helper();
			self::$registered = true;
			return;
		}

		if ( ! did_action( 'wp_abilities_api_init' ) ) {
			add_action(
				'wp_abilities_api_init',
				static function () use ( $register_via_helper ): void {
					if ( self::$registered ) {
						return;
					}
					$register_via_helper();
					self::$registered = true;
				}
			);
			return;
		}

		// The public Abilities API does not expose a late-registration surface.
		// Once the init action has fired, avoid mutating registry internals.
	}

	/**
	 * Ability definitions used by every registration path in
	 * `ensure_registered()`. Kept as a single source of truth so the
	 * three timing-state branches cannot drift.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function get_ability_definitions(): array {
		$renderer = self::render_image_template_definition();
		return AbilityRegistration::with_lazy_runtime( array(
			'datamachine/render-image-template' => $renderer,
			ChartAbility::NAME                  => ChartAbility::definition( $renderer ),
			'datamachine/list-image-templates'  => self::list_image_templates_definition(),
		) );
	}

	private static function render_image_template_definition(): array {
		return array(
			'label'               => 'Render Image Template',
			'description'         => 'Generate branded graphics from registered GD templates',
			'category'            => 'datamachine-media',
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'template_id', 'data' ),
				'properties' => array(
					'template_id' => array(
						'type'        => 'string',
						'description' => 'Template identifier (e.g. quote_card, event_roundup)',
					),
					'data'        => array(
						'type'        => 'object',
						'description' => 'Structured data matching the template fields. For stack, pass background, padding, align, width (output pixels), height (output pixels or auto), and ordered blocks. Blocks include text, image, qr, row (justify:between and valign:baseline), list, divider, spacer, card (nested blocks), columns (equal-width groups), chart (raw series), table (raw rows or segments), and share_bar (raw segments). See the list-image-templates ability for fields and docs/api/stack-image-template.md for the block reference.',
					),
					'brand'       => BrandTokens::override_schema(),
					'preset'      => array(
						'type'        => 'string',
						'description' => 'Platform preset override (e.g. instagram_feed_portrait)',
					),
					'dpi'         => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Output resolution in dots per inch; overrides the preset without resizing pixels.',
					),
					'format'      => array(
						'type'        => 'string',
						'description' => 'Output format: png or jpeg',
						'enum'        => array( 'png', 'jpeg' ),
						'default'     => 'png',
					),
					'context'     => array(
						'type'        => 'object',
						'description' => 'Storage context with pipeline_id and flow_id for repository storage',
					),
					'output'      => array(
						'type'        => 'string',
						'description' => 'Output destination: "files" returns file paths and public file_urls (default; temporary renders are copied to the file repository), "private" returns only local file_paths readable by their owner and publishes nothing — use it for internal data and delete the files when done, "cached_file" stores the rendered file under uploads/<bucket>/<key>.<ext> and returns a stable public URL — ideal for OG images and other long-lived public artifacts that should not pollute the media library.',
						'enum'        => array( 'files', 'private', 'cached_file' ),
						'default'     => 'files',
					),
					'cache'       => array(
						'type'        => 'object',
						'description' => 'Cache options when output=cached_file. Required when output=cached_file.',
						'properties'  => array(
							'bucket' => array(
								'type'        => 'string',
								'description' => 'Subdirectory under wp-content/uploads/ (slug-style; sanitized).',
							),
							'key'    => array(
								'type'        => 'string',
								'description' => 'Stable filename stem within the bucket (sanitized). Re-renders overwrite atomically.',
							),
						),
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success'        => array( 'type' => 'boolean' ),
					'file_paths'     => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'file_urls'      => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Public image URLs for files output, aligned index-for-index with file_paths. Cached output uses cached_urls.',
					),
					'cached_paths'   => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'cached_urls'    => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'template_id'    => array( 'type' => 'string' ),
					'dropped_fields' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Field keys the template omitted to make the layout fit. Empty when every field was drawn.',
					),
					'warnings'       => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Layout and asset warnings, including unresolved stack overflow. No blocks are removed to fit a stack.',
					),
					'message'        => array( 'type' => 'string' ),
				),
			),
			'execute_callback'    => array( self::class, 'renderTemplate' ),
			'permission_callback' => fn() => PermissionHelper::can( 'render_images' ),
			// Not a REST resource, but a deliberate tool for MCP clients:
			// the render_images permission is a real user boundary.
			'meta'                => array(
				'show_in_rest' => false,
				'mcp'          => array( 'public' => true ),
			),
		);
	}

	private static function list_image_templates_definition(): array {
		return array(
			'label'               => 'List Image Templates',
			'description'         => 'List all registered image generation templates',
			'category'            => 'datamachine-media',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success'   => array( 'type' => 'boolean' ),
					'templates' => array( 'type' => 'object' ),
				),
			),
			'execute_callback'    => array( self::class, 'listTemplates' ),
			'permission_callback' => fn() => PermissionHelper::can( 'render_images' ),
			// Not a REST resource, but a deliberate tool for MCP clients:
			// the render_images permission is a real user boundary.
			'meta'                => array(
				'annotations'  => array( 'readonly' => true ),
				'show_in_rest' => false,
				'mcp'          => array( 'public' => true ),
			),
		);
	}

	/**
	 * Render an image from a registered template.
	 *
	 * @param array $input Input parameters.
	 * @return array|\WP_Error Result with local paths and public URLs, or an error.
	 */
	public static function renderTemplate( array $input ): array|\WP_Error {
		if ( array_key_exists( 'dpi', $input ) && ( ! is_int( $input['dpi'] ) || $input['dpi'] < 1 ) ) {
			return new \WP_Error( 'invalid_dpi', 'dpi must be a positive integer.', array( 'status' => 400 ) );
		}

		$template_id = $input['template_id'] ?? '';
		$data        = $input['data'] ?? array();
		$preset      = $input['preset'] ?? '';
		$format      = $input['format'] ?? 'png';
		$context     = $input['context'] ?? array();
		$output      = $input['output'] ?? 'files';
		$cache_opts  = $input['cache'] ?? array();

		if ( empty( $template_id ) ) {
			return new \WP_Error( 'template_id_required', 'template_id is required.', array( 'status' => 400 ) );
		}

		$template = TemplateRegistry::get( $template_id );
		if ( ! $template ) {
			$available = implode( ', ', array_keys( TemplateRegistry::all() ) );
			return new \WP_Error( 'template_not_found', sprintf(
					'Template "%s" not found. Available templates: %s',
					$template_id,
					$available ? $available : 'none registered'
			), array( 'status' => 404 ) );
		}

		// Validate required fields for single-item mode.
		// Skip validation when data contains a batch array (e.g. 'quotes')
		// — the template handles per-item validation internally.
		$has_batch_data = false;
		foreach ( $data as $value ) {
			if ( is_array( $value ) && array_is_list( $value ) ) {
				$has_batch_data = true;
				break;
			}
		}

		if ( ! $has_batch_data ) {
			$missing = array();
			foreach ( $template->get_fields() as $field_key => $field_def ) {
				if ( ! empty( $field_def['required'] ) && empty( $data[ $field_key ] ) ) {
					$missing[] = $field_key;
				}
			}

			if ( ! empty( $missing ) ) {
				return new \WP_Error( 'template_fields_missing', sprintf(
						'Missing required fields for template "%s": %s',
						$template_id,
						implode( ', ', $missing )
				), array( 'status' => 400 ) );
			}
		}

		$renderer = new GDRenderer();
		if ( isset( $input['dpi'] ) ) {
			$renderer->set_dpi( $input['dpi'] );
		}
		$options = array(
			'format' => $format,
		);

		if ( ! empty( $preset ) ) {
			$options['preset'] = $preset;
		}

		if ( ! empty( $context ) && 'private' !== $output ) {
			$options['context'] = $context;
		}

		if ( isset( $input['brand'] ) && ! is_array( $input['brand'] ) ) {
			return new \WP_Error( 'invalid_brand', 'brand must be an object.', array( 'status' => 400 ) );
		}

		$file_paths = BrandTokens::with_overrides(
			$input['brand'] ?? array(),
			fn() => $template->render( $data, $renderer, $options )
		);

		if ( empty( $file_paths ) ) {
			return new \WP_Error( 'template_render_empty', sprintf( 'Template "%s" rendered but produced no output', $template_id ), array( 'status' => 500 ) );
		}

		// Fields the template omitted to make the layout fit (e.g. the poster
		// QR-hero fitting order) — surfaced so callers can tell a complete
		// render from one that silently lost copy.
		$dropped_fields = method_exists( $template, 'get_dropped_fields' )
			? array_values( array_map( 'strval', (array) $template->get_dropped_fields() ) )
			: array();

		$warnings = method_exists( $template, 'get_warnings' )
			? array_values( array_map( 'strval', (array) $template->get_warnings() ) )
			: array();

		if ( 'private' === $output ) {
			foreach ( $file_paths as $file_path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- A local temp file, not a site file.
				if ( ! chmod( $file_path, 0600 ) ) {
					array_map( 'wp_delete_file', $file_paths );
					return new \WP_Error( 'template_storage_failed', 'Failed to protect rendered template output.', array( 'status' => 500 ) );
				}
			}

			return array(
				'success'        => true,
				'file_paths'     => $file_paths,
				'template_id'    => $template_id,
				'dropped_fields' => $dropped_fields,
				'warnings'       => $warnings,
				'message'        => sprintf( 'Generated %d image(s) using template "%s"', count( $file_paths ), $template_id ),
			);
		}

		// Keep local paths intact for in-process callers; publish temp renders
		// through the existing repository for remote callers.
		if ( 'cached_file' !== $output ) {
			$storage         = new FileStorage();
			$directories     = new DirectoryManager();
			$repository_root = trailingslashit( wp_normalize_path( $directories->get_public_base_directory() ) );
			$private_root    = trailingslashit( wp_normalize_path( $directories->get_private_base_directory() ) );
			$file_urls       = array();

			foreach ( $file_paths as $index => $file_path ) {
				$public_path     = $file_path;
				$normalized_path = wp_normalize_path( $file_path );
				// Private-root files are never handed out by URL; publish a copy.
				if ( ! str_starts_with( $normalized_path, $repository_root ) || str_starts_with( $normalized_path, $private_root ) ) {
					$filename    = wp_generate_uuid4() . '.' . pathinfo( $file_path, PATHINFO_EXTENSION );
					$public_path = $storage->store_file( $file_path, $filename, $context );
				}

				if ( ! $public_path || ! is_file( $public_path ) ) {
					return new \WP_Error( 'template_storage_failed', 'Failed to publish rendered template output.', array( 'status' => 500 ) );
				}

				$file_urls[ $index ] = $storage->get_public_url( $public_path );
			}

			return array(
				'success'        => true,
				'file_paths'     => $file_paths,
				'file_urls'      => $file_urls,
				'template_id'    => $template_id,
				'dropped_fields' => $dropped_fields,
				'warnings'       => $warnings,
				'message'        => sprintf( 'Generated %d image(s) using template "%s"', count( $file_paths ), $template_id ),
			);
		}

		// Cached file output — copy each rendered file under uploads/<bucket>/<key>.<ext>.
		$cached_result = self::copyFilesToCachedLocation( $file_paths, $template_id, $cache_opts );
		if ( empty( $cached_result['cached_urls'] ) ) {
			$status = empty( $cache_opts['bucket'] ) || empty( $cache_opts['key'] ) ? 400 : 500;
			return new \WP_Error( 'template_cache_failed', $cached_result['message'] ?? 'Failed to cache rendered template output.', array( 'status' => $status ) );
		}

		return array_merge(
			array(
				'success'        => true,
				'template_id'    => $template_id,
				'dropped_fields' => $dropped_fields,
				'warnings'       => $warnings,
			),
			$cached_result
		);
	}

	/**
	 * Copy rendered template files to a stable cached location under uploads/.
	 *
	 * Files land at `wp-content/uploads/<bucket>/<key>[-<n>].<ext>`. Existing
	 * files at the destination are overwritten, so re-rendering the same key
	 * naturally invalidates and replaces. The bucket is intentionally outside
	 * the YYYY/MM media library tree so cached artifacts do not pollute the
	 * media browser, do not get resized, and do not interact with Imagify or
	 * other media-pipeline plugins.
	 *
	 * After each copy, the destination is normalized to
	 * `FilesystemHelper::SHARED_FILE_PERMISSIONS` (0664) via
	 * `FilesystemHelper::make_group_writable()` — the same shared-group
	 * permission helper `JobArtifacts` and `FileCleanup` already use for
	 * files written by one runtime user (the web process, www-data) and
	 * later read or overwritten by another (a CLI user in the www-data
	 * group). Without this, mode is whatever the writing process's umask
	 * produces, which is deterministic-but-inconsistent across processes:
	 * a restrictive umask yields `0644` (owner-only), and no other process —
	 * including the CLI whose entire purpose is bulk regeneration — can ever
	 * overwrite that file again. This only fixes files written going
	 * forward; a file that already landed at `0644` under the old code
	 * still needs deleting (or a separate, explicit repair pass) before any
	 * process can regenerate it, because the failing `copy()` is what would
	 * need to succeed for a chmod-on-write fix to even run. See
	 * https://github.com/Extra-Chill/data-machine/issues/3541.
	 *
	 * Source temp files are removed after the copy to avoid leaking PHP tmp.
	 *
	 * @param string[] $file_paths   Rendered file paths from the template.
	 * @param string   $template_id  Template identifier (for log/message context).
	 * @param array    $cache_opts   { bucket, key } — both required.
	 * @return array {
	 *     @type string[] $file_paths   Original file paths (for parity with files mode).
	 *     @type string[] $cached_paths Absolute filesystem paths of cached copies.
	 *     @type string[] $cached_urls  Public URLs of cached copies.
	 *     @type string   $message      Human-readable summary.
	 * }
	 */
	private static function copyFilesToCachedLocation( array $file_paths, string $template_id, array $cache_opts ): array {
		$bucket = isset( $cache_opts['bucket'] ) ? sanitize_file_name( (string) $cache_opts['bucket'] ) : '';
		$key    = isset( $cache_opts['key'] ) ? sanitize_file_name( (string) $cache_opts['key'] ) : '';

		if ( '' === $bucket || '' === $key ) {
			return array(
				'file_paths'   => $file_paths,
				'cached_paths' => array(),
				'cached_urls'  => array(),
				'message'      => 'cached_file output requires cache.bucket and cache.key',
			);
		}

		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) ) {
			return array(
				'file_paths'   => $file_paths,
				'cached_paths' => array(),
				'cached_urls'  => array(),
				'message'      => sprintf( 'Upload directory error: %s', $upload_dir['error'] ),
			);
		}

		$bucket_dir = trailingslashit( $upload_dir['basedir'] ) . $bucket;
		$bucket_url = trailingslashit( $upload_dir['baseurl'] ) . $bucket;

		if ( ! wp_mkdir_p( $bucket_dir ) ) {
			return array(
				'file_paths'   => $file_paths,
				'cached_paths' => array(),
				'cached_urls'  => array(),
				'message'      => sprintf( 'Failed to create cache directory: %s', $bucket_dir ),
			);
		}

		$cached_paths = array();
		$cached_urls  = array();
		$failures     = array();

		foreach ( $file_paths as $index => $source_path ) {
			if ( ! file_exists( $source_path ) ) {
				$failures[] = sprintf( '%s: source file missing', basename( $source_path ) );
				continue;
			}

			$ext       = strtolower( pathinfo( $source_path, PATHINFO_EXTENSION ) );
			$ext       = '' !== $ext ? $ext : 'png';
			$suffix    = count( $file_paths ) > 1 ? '-' . ( $index + 1 ) : '';
			$filename  = $key . $suffix . '.' . $ext;
			$dest_path = trailingslashit( $bucket_dir ) . $filename;
			$dest_url  = trailingslashit( $bucket_url ) . $filename;

			$copy_error = self::copyToCache( $source_path, $dest_path );
			if ( null !== $copy_error ) {
				$failures[] = $copy_error;
				continue;
			}

			wp_delete_file( $source_path );

			$cached_paths[] = $dest_path;
			$cached_urls[]  = $dest_url;
		}

		$message = sprintf(
			'Cached %d image(s) under %s/%s for template "%s"',
			count( $cached_paths ),
			$bucket,
			$key,
			$template_id
		);

		if ( ! empty( $failures ) ) {
			$message .= sprintf( ' — %d failed (%s)', count( $failures ), implode( ', ', $failures ) );
		}

		return array(
			'file_paths'   => $file_paths,
			'cached_paths' => $cached_paths,
			'cached_urls'  => $cached_urls,
			'message'      => $message,
		);
	}

	/**
	 * Copy a rendered file into the cache bucket and normalize its mode.
	 *
	 * @param string $source_path Rendered temp file to copy from.
	 * @param string $dest_path   Cache destination to copy to.
	 * @return string|null Null on success, a human-readable failure
	 *                      description (naming the destination, not the
	 *                      source) on failure.
	 */
	private static function copyToCache( string $source_path, string $dest_path ): ?string {
		if ( ! copy( $source_path, $dest_path ) ) {
			return self::describeCopyFailure( $dest_path );
		}

		FilesystemHelper::make_group_writable( $dest_path, FilesystemHelper::SHARED_FILE_PERMISSIONS );

		return null;
	}

	/**
	 * Describe why a copy into the cache bucket failed, naming the
	 * destination path so a denied write does not send investigation
	 * toward the (already-deleted-by-the-time-anyone-reads-the-log) source
	 * temp file.
	 *
	 * @param string $dest_path Cache destination that could not be written.
	 * @return string Human-readable failure description.
	 */
	private static function describeCopyFailure( string $dest_path ): string {
		if ( file_exists( $dest_path ) && ! wp_is_writable( $dest_path ) ) {
			return sprintf( '%s: destination exists and is not writable (permission denied)', $dest_path );
		}

		if ( ! wp_is_writable( dirname( $dest_path ) ) ) {
			return sprintf( '%s: destination directory is not writable', $dest_path );
		}

		return sprintf( '%s: copy failed', $dest_path );
	}

	/**
	 * List all registered templates with their metadata.
	 *
	 * @param array $input Input parameters (unused).
	 * @return array Result with template definitions.
	 */
	public static function listTemplates( array $input ): array {
		unset( $input );
		return array(
			'success'   => true,
			'templates' => TemplateRegistry::get_template_definitions(),
			'presets'   => PlatformPresets::all(),
		);
	}
}
