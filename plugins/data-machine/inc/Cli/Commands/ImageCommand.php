<?php
/**
 * WP-CLI Image Command
 *
 * Provides CLI access to AI image generation (wp-ai-client) and
 * GD template rendering. Wraps ImageGenerationAbilities and
 * ImageTemplateAbilities.
 *
 * @package DataMachine\Cli\Commands
 * @since 0.33.0
 */

namespace DataMachine\Cli\Commands;

use WP_CLI;
use DataMachine\Cli\AbilityRunner;
use DataMachine\Cli\BaseCommand;
use DataMachine\Abilities\Media\ImageGenerationAbilities;
use DataMachine\Abilities\Media\ImageTemplateAbilities;

defined( 'ABSPATH' ) || exit;

class ImageCommand extends BaseCommand {

	/**
	 * Repair attachments stored in Data Machine flow scratch directories.
	 *
	 * Previews changes by default. Missing files are reported even if no post
	 * uses them as a featured image. Attachment records are not deleted.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Re-home surviving files and detach missing featured images.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * @subcommand repair-attachments
	 */
	public function repair_attachments( array $args, array $assoc_args ): void {
		$result = AbilityRunner::execute(
			'datamachine/repair-flow-file-attachments',
			array( 'apply' => (bool) ( $assoc_args['apply'] ?? false ) )
		);
		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['error'] ?? 'Attachment repair failed.' );
			return;
		}

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::line( self::encode_json( $result ) );
			return;
		}

		WP_CLI::log( $result['dry_run'] ? 'Dry run: no changes made. Use --apply to repair.' : 'Attachment repair results:' );
		$items = $result['items'];
		foreach ( $items as &$item ) {
			$item['post_ids'] = implode( ', ', $item['post_ids'] );
		}
		unset( $item );
		$this->format_items( $items, array( 'attachment_id', 'status', 'path', 'post_ids', 'error' ), $assoc_args );
	}

	/**
	 * Generate an AI image via wp-ai-client.
	 *
	 * Generates the image through wp-ai-client and schedules a System Agent
	 * task for media handling and post updates. Optionally refines the prompt via the
	 * configured AI provider before sending to the image model.
	 *
	 * ## OPTIONS
	 *
	 * <prompt>
	 * : Image generation prompt text.
	 *
	 * [--post_id=<id>]
	 * : Post ID to attach the generated image to.
	 *
	 * [--model=<model>]
	 * : wp-ai-client model identifier.
	 *
	 * [--provider=<provider>]
	 * : wp-ai-client provider identifier.
	 *
	 * [--aspect_ratio=<ratio>]
	 * : Image aspect ratio: 1:1, 3:4, 4:3, 9:16, 16:9 (default: 3:4).
	 *
	 * [--mode=<mode>]
	 * : Post-sideload behavior: featured (default) or insert.
	 *
	 * [--position=<position>]
	 * : Where to insert image in content (insert mode only): after_intro, before_heading, end, or index:N.
	 *
	 * [--post_context=<context>]
	 * : Post content/excerpt for context-aware prompt refinement.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Generate a featured image for a post
	 *     $ wp datamachine image generate "Sunset over Austin skyline" --post_id=123
	 *
	 *     # Generate with a specific model and aspect ratio
	 *     $ wp datamachine image generate "Abstract watercolor" --model=black-forest-labs/flux-1.1-pro --aspect_ratio=16:9
	 *
	 *     # Insert image into post content after the intro
	 *     $ wp datamachine image generate "Jazz band on stage" --post_id=456 --mode=insert --position=after_intro
	 *
	 *     # Generate with post context for smarter prompt refinement
	 *     $ wp datamachine image generate "Article header" --post_id=789 --post_context="A deep dive into coral reef conservation..."
	 *
	 * @subcommand generate
	 */
	public function generate( array $args, array $assoc_args ): void {
		$prompt = $args[0] ?? '';

		if ( empty( $prompt ) ) {
			WP_CLI::error( 'Required: <prompt> (image generation prompt text).' );
			return;
		}

		if ( ! ImageGenerationAbilities::is_configured() ) {
			WP_CLI::error( 'Image generation not configured. Select a wp-ai-client provider/model in Settings → Image Generation and configure provider credentials.' );
			return;
		}

		$input = array( 'prompt' => $prompt );

		if ( ! empty( $assoc_args['post_id'] ) ) {
			$input['post_id'] = \absint( $assoc_args['post_id'] );
		}
		if ( ! empty( $assoc_args['model'] ) ) {
			$input['model'] = $assoc_args['model'];
		}
		if ( ! empty( $assoc_args['provider'] ) ) {
			$input['provider'] = $assoc_args['provider'];
		}
		if ( ! empty( $assoc_args['aspect_ratio'] ) ) {
			$input['aspect_ratio'] = $assoc_args['aspect_ratio'];
		}
		if ( ! empty( $assoc_args['mode'] ) ) {
			$input['mode'] = $assoc_args['mode'];
		}
		if ( ! empty( $assoc_args['position'] ) ) {
			$input['position'] = $assoc_args['position'];
		}
		if ( ! empty( $assoc_args['post_context'] ) ) {
			$input['post_context'] = $assoc_args['post_context'];
		}

		WP_CLI::log( 'Starting image generation...' );

		$result = ImageGenerationAbilities::generateImage( $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['error'] ?? 'Failed to start image generation.' );
			return;
		}

		$format = $assoc_args['format'] ?? 'table';

		if ( 'json' === $format ) {
			WP_CLI::line( self::encode_json( $result ) );
			return;
		}

		WP_CLI::success( $result['message'] ?? 'Image generation scheduled.' );

		$items = array(
			array(
				'job_id'    => $result['job_id'] ?? '',
				'image_url' => $result['image_url'] ?? '',
				'status'    => $result['pending'] ? 'pending' : 'complete',
			),
		);

		$this->format_items( $items, array( 'job_id', 'image_url', 'status' ), $assoc_args );
	}

	/**
	 * Render an image from a registered GD template.
	 *
	 * Generates deterministic, brand-consistent graphics from structured data
	 * using server-side GD rendering. No external API calls required. When the
	 * template drops fields to make the layout fit (e.g. the poster QR-hero
	 * fitting order), a warning names the dropped fields.
	 *
	 * ## OPTIONS
	 *
	 * --template_id=<template>
	 * : Template identifier (e.g. quote_card, event_roundup). Use 'templates' subcommand to list available templates.
	 *
	 * --data=<json>
	 * : JSON string of structured data matching the template fields.
	 *
	 * [--brand=<json>]
	 * : Per-render brand tokens: colors, fonts, logo_path, logo_path_inverse, brand_text. Asset values accept readable paths or attachment IDs.
	 *
	 * [--preset=<preset>]
	 * : Platform preset override (e.g. instagram_feed_portrait).
	 *
	 * [--format=<format>]
	 * : Output image format: png or jpeg (default: png). Note: this controls the image format, not the CLI output format.
	 *
	 * [--dpi=<n>]
	 * : Positive integer output DPI; overrides the platform preset resolution.
	 *
	 * [--pipeline_id=<id>]
	 * : Pipeline ID for file repository storage context.
	 *
	 * [--flow_id=<id>]
	 * : Flow ID for file repository storage context.
	 *
	 * ## EXAMPLES
	 *
	 *     # Render a quote card
	 *     $ wp datamachine image render --template_id=quote_card --data='{"quote":"Be the change","author":"Gandhi"}'
	 *
	 *     # Render with a platform preset
	 *     $ wp datamachine image render --template_id=event_roundup --data='{"events":[...]}' --preset=instagram_feed_portrait
	 *
	 *     # Render as JPEG
	 *     $ wp datamachine image render --template_id=quote_card --data='{"quote":"Hello world","author":"Dev"}' --format=jpeg
	 *
	 * @subcommand render
	 */
	public function render( array $args, array $assoc_args ): void {
		$template_id = $assoc_args['template_id'] ?? '';
		$data_json   = $assoc_args['data'] ?? '';

		if ( empty( $template_id ) ) {
			WP_CLI::error( 'Required: --template_id=<template>. Use "wp datamachine image templates" to list available templates.' );
			return;
		}

		if ( empty( $data_json ) ) {
			WP_CLI::error( 'Required: --data=<json> (JSON string of template data).' );
			return;
		}

		$data = json_decode( $data_json, true );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			WP_CLI::error( 'Invalid JSON in --data: ' . json_last_error_msg() );
			return;
		}

		$input = array(
			'template_id' => $template_id,
			'data'        => $data,
		);

		if ( array_key_exists( 'dpi', $assoc_args ) ) {
			$dpi = filter_var( $assoc_args['dpi'], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
			if ( false === $dpi || is_bool( $assoc_args['dpi'] ) ) {
				WP_CLI::error( 'Invalid --dpi: expected a positive integer.' );
				return;
			}
			$input['dpi'] = $dpi;
		}

		if ( isset( $assoc_args['brand'] ) ) {
			$brand = json_decode( $assoc_args['brand'] );
			if ( json_last_error() !== JSON_ERROR_NONE || ! is_object( $brand ) ) {
				WP_CLI::error( 'Invalid --brand: expected a JSON object.' );
				return;
			}
			$input['brand'] = json_decode( $assoc_args['brand'], true );
		}

		if ( ! empty( $assoc_args['preset'] ) ) {
			$input['preset'] = $assoc_args['preset'];
		}
		if ( ! empty( $assoc_args['format'] ) ) {
			$input['format'] = $assoc_args['format'];
		}

		$context = array();
		if ( ! empty( $assoc_args['pipeline_id'] ) ) {
			$context['pipeline_id'] = \absint( $assoc_args['pipeline_id'] );
		}
		if ( ! empty( $assoc_args['flow_id'] ) ) {
			$context['flow_id'] = \absint( $assoc_args['flow_id'] );
		}
		if ( ! empty( $context ) ) {
			$input['context'] = $context;
		}

		WP_CLI::log( "Rendering template \"{$template_id}\"..." );

		$result = ImageTemplateAbilities::renderTemplate( $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['message'] ?? 'Template rendering failed.' );
			return;
		}

		WP_CLI::success( $result['message'] ?? 'Template rendered.' );

		foreach ( $result['warnings'] ?? array() as $warning ) {
			WP_CLI::warning( $warning );
		}

		$dropped_fields = $result['dropped_fields'] ?? array();
		if ( ! empty( $dropped_fields ) ) {
			WP_CLI::warning( sprintf( 'Dropped fields to fit the layout: %s', implode( ', ', $dropped_fields ) ) );
		}

		$file_paths = $result['file_paths'] ?? array();
		$items      = array();
		foreach ( $file_paths as $i => $path ) {
			$items[] = array(
				'index' => $i + 1,
				'path'  => $path,
			);
		}

		if ( ! empty( $items ) ) {
			$this->format_items( $items, array( 'index', 'path' ), $assoc_args );
		}
	}

	/**
	 * List available image templates.
	 *
	 * Shows all registered GD image templates with their fields and presets.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # List all templates
	 *     $ wp datamachine image templates
	 *
	 *     # JSON output
	 *     $ wp datamachine image templates --format=json
	 *
	 * @subcommand templates
	 */
	public function templates( array $args, array $assoc_args ): void {
		$result = ImageTemplateAbilities::listTemplates( array() );
		$format = $assoc_args['format'] ?? 'table';

		if ( 'json' === $format ) {
			WP_CLI::line( self::encode_json( $result ) );
			return;
		}

		$templates = $result['templates'] ?? array();

		if ( empty( $templates ) ) {
			WP_CLI::log( 'No image templates registered. Templates are registered by downstream plugins via the datamachine/image_generation/templates filter.' );
			return;
		}

		$items = array();
		foreach ( $templates as $id => $def ) {
			$fields   = $def['fields'] ?? array();
			$required = array();
			$optional = array();

			foreach ( $fields as $field_key => $field_def ) {
				if ( ! empty( $field_def['required'] ) ) {
					$required[] = $field_key;
				} else {
					$optional[] = $field_key;
				}
			}

			$items[] = array(
				'template_id' => $id,
				'label'       => $def['label'] ?? $id,
				'required'    => empty( $required ) ? '-' : implode( ', ', $required ),
				'optional'    => empty( $optional ) ? '-' : implode( ', ', $optional ),
			);
		}

		$this->format_items( $items, array( 'template_id', 'label', 'required', 'optional' ), $assoc_args );

		// Show presets.
		$presets = $result['presets'] ?? array();
		if ( ! empty( $presets ) ) {
			WP_CLI::log( '' );
			WP_CLI::log( WP_CLI::colorize( '%GAvailable presets:%n' ) );

			$preset_items = array();
			foreach ( $presets as $preset_id => $preset_def ) {
				$preset_items[] = array(
					'preset'      => $preset_id,
					'width'       => $preset_def['width'] ?? '',
					'height'      => $preset_def['height'] ?? '',
					'description' => $preset_def['description'] ?? '',
				);
			}

			$this->format_items( $preset_items, array( 'preset', 'width', 'height', 'description' ), $assoc_args );
		}
	}

	/**
	 * Check image generation configuration status.
	 *
	 * Shows whether wp-ai-client image generation is configured and prompt
	 * refinement is enabled.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp datamachine image status
	 *
	 * @subcommand status
	 */
	public function status( array $args, array $assoc_args ): void {
		$configured    = ImageGenerationAbilities::is_configured();
		$refinement    = ImageGenerationAbilities::is_refinement_enabled();
		$config        = ImageGenerationAbilities::get_config();
		$provider      = $config['default_provider'] ?? '';
		$default_model = $config['default_model'] ?? '';
		$default_ratio = $config['default_aspect_ratio'] ?? ImageGenerationAbilities::DEFAULT_ASPECT_RATIO;

		$items = array(
			array(
				'setting' => 'wp-ai-client Image Provider',
				'value'   => $configured ? 'Configured' : 'Not configured',
			),
			array(
				'setting' => 'Default Provider',
				'value'   => $provider,
			),
			array(
				'setting' => 'Prompt Refinement',
				'value'   => $refinement ? 'Enabled' : 'Disabled',
			),
			array(
				'setting' => 'Default Model',
				'value'   => $default_model,
			),
			array(
				'setting' => 'Default Aspect Ratio',
				'value'   => $default_ratio,
			),
		);

		$this->format_items( $items, array( 'setting', 'value' ), $assoc_args );
	}

	/**
	 * Diagnose image optimization issues in the media library.
	 *
	 * Scans for oversized images, missing WebP variants, and reports
	 * potential savings from compression.
	 *
	 * ## OPTIONS
	 *
	 * [--size_threshold=<bytes>]
	 * : File size threshold in bytes. Images larger are flagged.
	 * ---
	 * default: 204800
	 * ---
	 *
	 * [--limit=<number>]
	 * : Maximum images to scan.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Limit output to specific fields (comma-separated).
	 *
	 * ## EXAMPLES
	 *
	 *     # Diagnose with default 200KB threshold
	 *     wp datamachine image diagnose
	 *
	 *     # Flag images over 100KB
	 *     wp datamachine image diagnose --size_threshold=102400
	 *
	 *     # JSON output
	 *     wp datamachine image diagnose --format=json
	 *
	 * @subcommand diagnose
	 */
	public function diagnose( array $args, array $assoc_args ): void {
		$format         = $assoc_args['format'] ?? 'table';
		$size_threshold = absint( $assoc_args['size_threshold'] ?? 204800 );
		$limit          = absint( $assoc_args['limit'] ?? 500 );

		WP_CLI::log( sprintf( 'Scanning up to %d images (threshold: %s)...', $limit, size_format( $size_threshold ) ) );

		$result = AbilityRunner::execute(
			'datamachine/diagnose-images',
			array(
				'size_threshold' => $size_threshold,
				'limit'          => $limit,
			)
		);
		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['error'] ?? 'Image diagnostics are not available.' );
			return;
		}

		if ( 'json' === $format ) {
			WP_CLI::line( self::encode_json( $result ) );
			return;
		}

		$total   = $result['total_images'] ?? 0;
		$over    = $result['oversized_count'] ?? 0;
		$webp    = $result['missing_webp_count'] ?? 0;
		$savings = $result['potential_savings_hr'] ?? '0 B';

		WP_CLI::log( '' );
		WP_CLI::log( sprintf( 'Total images scanned:  %d', $total ) );
		WP_CLI::log( sprintf( 'Total size:            %s', $result['total_size_hr'] ?? '0 B' ) );
		WP_CLI::log( sprintf( 'Oversized (>%s):  %d', $result['size_threshold_hr'] ?? '200 KB', $over ) );
		WP_CLI::log( sprintf( 'Missing WebP:          %d', $webp ) );
		WP_CLI::log( sprintf( 'Potential savings:     ~%s', $savings ) );
		WP_CLI::log( '' );

		$oversized = $result['oversized_images'] ?? array();
		if ( empty( $oversized ) ) {
			WP_CLI::success( 'No oversized images found.' );
			return;
		}

		$this->format_items(
			$oversized,
			array( 'attachment_id', 'title', 'file_size_hr', 'dimensions', 'mime_type', 'has_webp' ),
			$assoc_args
		);

		WP_CLI::warning( sprintf(
			'%d oversized image(s) found. Run "wp datamachine image optimize" to compress them.',
			$over
		) );
	}

	/**
	 * Optimize oversized images in the media library.
	 *
	 * Compresses images and generates WebP variants using WordPress image
	 * editor (Imagick or GD). No external API dependencies.
	 *
	 * ## OPTIONS
	 *
	 * [--attachment_id=<id>]
	 * : Specific attachment ID to optimize.
	 *
	 * [--size_threshold=<bytes>]
	 * : Only optimize images larger than this (bytes).
	 * ---
	 * default: 204800
	 * ---
	 *
	 * [--quality=<number>]
	 * : JPEG/WebP compression quality (1-100).
	 * ---
	 * default: 82
	 * ---
	 *
	 * [--no-webp]
	 * : Skip WebP generation.
	 *
	 * [--limit=<number>]
	 * : Maximum images to optimize.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--dry-run]
	 * : Preview what would be optimized without making changes.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Optimize all oversized images
	 *     wp datamachine image optimize
	 *
	 *     # Dry run to preview
	 *     wp datamachine image optimize --dry-run
	 *
	 *     # Optimize a specific image at quality 75
	 *     wp datamachine image optimize --attachment_id=1527 --quality=75
	 *
	 *     # Skip WebP generation
	 *     wp datamachine image optimize --no-webp
	 *
	 * @subcommand optimize
	 */
	public function optimize( array $args, array $assoc_args ): void {
		$format         = $assoc_args['format'] ?? 'table';
		$attachment_id  = absint( $assoc_args['attachment_id'] ?? 0 );
		$size_threshold = absint( $assoc_args['size_threshold'] ?? 204800 );
		$quality        = absint( $assoc_args['quality'] ?? 82 );
		$webp           = ! isset( $assoc_args['no-webp'] );
		$limit          = absint( $assoc_args['limit'] ?? 50 );
		$dry_run        = isset( $assoc_args['dry-run'] );

		if ( $dry_run ) {
			WP_CLI::log( 'Dry run — previewing what would be optimized...' );
		} else {
			WP_CLI::log( sprintf( 'Optimizing images (quality: %d, WebP: %s)...', $quality, $webp ? 'yes' : 'no' ) );
		}

		$result = AbilityRunner::execute(
			'datamachine/optimize-images',
			array(
				'attachment_id'  => $attachment_id,
				'size_threshold' => $size_threshold,
				'quality'        => $quality,
				'webp'           => $webp,
				'limit'          => $limit,
				'dry_run'        => $dry_run,
			)
		);

		if ( 'json' === $format ) {
			WP_CLI::line( self::encode_json( $result ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['error'] ?? 'Optimization failed.' );
			return;
		}

		if ( $dry_run ) {
			$preview = $result['would_optimize'] ?? array();
			if ( empty( $preview ) ) {
				WP_CLI::success( 'No images need optimization.' );
				return;
			}

			$this->format_items(
				$preview,
				array( 'attachment_id', 'title', 'file_size', 'mime_type' ),
				$assoc_args
			);

			WP_CLI::log( $result['message'] ?? '' );
			return;
		}

		$queued = $result['queued_count'] ?? 0;
		if ( 0 === $queued ) {
			WP_CLI::success( 'No oversized images found to optimize.' );
			return;
		}

		WP_CLI::success( $result['message'] ?? sprintf( '%d image(s) queued for optimization.', $queued ) );

		if ( ! empty( $result['batch_id'] ) ) {
			WP_CLI::log( sprintf( 'Batch ID: %d — track progress with: wp datamachine jobs list --parent_id=%d', $result['batch_id'], $result['batch_id'] ) );
		}
	}

	/**
	 * Diagnose broken image references in published post content.
	 *
	 * Scans post HTML for <img> references (src, srcset candidates, and common
	 * lazy-load attributes) and reports those whose local files are missing.
	 * Multisite-aware: each reference URL is resolved to its owning site's upload
	 * directory, including cross-site references where a post on one blog embeds
	 * an upload hosted by another network blog. Read-only; never mutates posts
	 * or files.
	 *
	 * ## OPTIONS
	 *
	 * [--post_type=<type>]
	 * : Post type to scan.
	 * ---
	 * default: post
	 * ---
	 *
	 * [--post_id=<id>]
	 * : Limit the scan to a single post ID on the current site.
	 *
	 * [--limit=<number>]
	 * : Maximum posts to scan. 0 for no limit.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--network]
	 * : Scan every site on the network (multisite only). Default: current site only.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Limit output to specific fields (comma-separated).
	 *
	 * ## EXAMPLES
	 *
	 *     # Scan the current site for missing image files
	 *     $ wp datamachine image broken
	 *
	 *     # Scan a single post
	 *     $ wp datamachine image broken --post_id=123
	 *
	 *     # Scan every site on the network
	 *     $ wp datamachine image broken --network
	 *
	 *     # JSON output
	 *     $ wp datamachine image broken --format=json
	 *
	 * @subcommand broken
	 */
	public function broken( array $args, array $assoc_args ): void {
		$format    = $assoc_args['format'] ?? 'table';
		$post_type = sanitize_text_field( $assoc_args['post_type'] ?? 'post' );
		$post_id   = isset( $assoc_args['post_id'] ) ? absint( $assoc_args['post_id'] ) : 0;
		$limit     = absint( $assoc_args['limit'] ?? 0 );
		$network   = isset( $assoc_args['network'] );

		$scope_label = $network ? 'network (all sites)' : 'current site';
		WP_CLI::log( sprintf( 'Scanning %s for broken image references...', $scope_label ) );

		$result = AbilityRunner::execute(
			'datamachine/diagnose-broken-image-references',
			array(
				'post_type' => $post_type,
				'post_id'   => $post_id,
				'limit'     => $limit,
				'network'   => $network,
			)
		);

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['error'] ?? 'Failed to scan broken image references.' );
			return;
		}

		$posts_scanned = (int) ( $result['posts_scanned'] ?? 0 );
		$refs_found    = (int) ( $result['references_found'] ?? 0 );
		$broken_count  = (int) ( $result['broken_count'] ?? 0 );

		if ( 'json' === $format ) {
			WP_CLI::line( self::encode_json( $result ) );
			return;
		}

		WP_CLI::log( '' );
		WP_CLI::log( sprintf( 'Posts scanned:        %d', $posts_scanned ) );
		WP_CLI::log( sprintf( 'Image references:     %d', $refs_found ) );
		WP_CLI::log( sprintf( 'Missing local files:  %d', $broken_count ) );
		WP_CLI::log( '' );

		$broken = $result['broken_references'] ?? array();
		if ( empty( $broken ) ) {
			WP_CLI::success( sprintf( 'No missing local image files found (%d posts, %d references).', $posts_scanned, $refs_found ) );
			return;
		}

		$this->format_items(
			$broken,
			array( 'blog_id', 'post_id', 'post_title', 'url', 'attribute', 'host_blog', 'reason' ),
			$assoc_args
		);

		WP_CLI::warning( sprintf( '%d missing local image reference(s) found.', $broken_count ) );
	}

	/**
	 * Encode CLI JSON output.
	 *
	 * @param array $data Data to encode.
	 * @return string JSON payload.
	 */
	private static function encode_json( array $data ): string {
		$encoded = \wp_json_encode( $data, JSON_PRETTY_PRINT );
		return false === $encoded ? '{}' : $encoded;
	}
}
