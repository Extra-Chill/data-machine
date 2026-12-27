<?php
/**
 * Webhook payload fetch handler.
 *
 * Converts explicitly mapped webhook trigger payload fields into DataPackets.
 * Optionally fans out a nested list (items_path) into one item per element and
 * downloads an image URL (image_url_path) into the flow file bucket.
 *
 * @package DataMachine\Core\Steps\Fetch\Handlers\WebhookPayload
 */

namespace DataMachine\Core\Steps\Fetch\Handlers\WebhookPayload;

use DataMachine\Core\ExecutionContext;
use DataMachine\Core\FilesRepository\FilesystemHelper;
use DataMachine\Core\Steps\Fetch\Handlers\FetchHandler;
use DataMachine\Core\Steps\HandlerRegistrationTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WebhookPayload extends FetchHandler {

	use HandlerRegistrationTrait;

	/**
	 * Path prefix resolving against the root payload during fan-out.
	 */
	public const ROOT_PREFIX = '$root.';

	public function __construct() {
		parent::__construct( 'webhook_payload' );

		self::registerHandler(
			'webhook_payload',
			'fetch',
			self::class,
			'Webhook Payload',
			'Convert selected webhook payload fields into a DataPacket',
			false,
			null,
			WebhookPayloadSettings::class,
			null
		);
	}

	/**
	 * Default to an unlimited item cap when max_items is not configured.
	 *
	 * A webhook payload is consumed once per job: fanned-out items cut by the
	 * base default (1) would never be fetched again. Without items_path the
	 * handler yields at most one item, so the cap has no effect there.
	 *
	 * @return int Default max items. 0 = unlimited.
	 */
	protected function getDefaultMaxItems(): int {
		return 0;
	}

	/**
	 * Build packet items from the stored webhook trigger payload.
	 *
	 * Without items_path the whole payload maps to one item. With items_path,
	 * every element found at that path maps to its own item, with mapping paths
	 * resolved relative to the element.
	 *
	 * @param array            $config  Handler configuration.
	 * @param ExecutionContext $context Execution context.
	 * @return array Handler result.
	 */
	protected function executeFetch( array $config, ExecutionContext $context ): array {
		$trigger = $context->getEngine()->get( 'webhook_trigger', array() );
		$payload = is_array( $trigger ) && is_array( $trigger['payload'] ?? null )
			? $trigger['payload']
			: array();

		if ( empty( $payload ) ) {
			$context->log( 'info', 'Webhook payload fetch skipped: no webhook payload found' );
			return array();
		}

		$items_path = trim( (string) ( $config['items_path'] ?? '' ) );
		if ( '' === $items_path ) {
			try {
				$item = self::mapPayloadToItem( $payload, $config );
			} catch ( \UnexpectedValueException $e ) {
				if ( ! empty( $config['ignore_missing_paths'] ) ) {
					$context->log(
						'info',
						'Webhook payload fetch skipped: mapped payload field is missing',
						array( 'reason' => $e->getMessage() )
					);
					return array();
				}

				throw $e;
			}

			if ( empty( $item ) ) {
				return array();
			}

			$item = $this->attachImage( $item, $payload, $payload, $config, $context, 0 );
			return array( 'items' => array( $item ) );
		}

		$items = $this->mapPayloadElements( $payload, $items_path, $config, $context );

		return empty( $items ) ? array() : array( 'items' => $items );
	}

	/**
	 * Map every element at items_path into a fetch item.
	 *
	 * @param array            $payload    Root webhook payload.
	 * @param string           $items_path Items dot path (supports `*`).
	 * @param array            $config     Handler configuration.
	 * @param ExecutionContext $context    Execution context.
	 * @return array Mapped items.
	 * @throws \UnexpectedValueException When items_path or a mapped path is missing and ignore_missing_paths is off.
	 */
	private function mapPayloadElements( array $payload, string $items_path, array $config, ExecutionContext $context ): array {
		$ignore_missing = ! empty( $config['ignore_missing_paths'] );
		$elements       = self::getItems( $payload, $items_path );

		if ( null === $elements ) {
			if ( $ignore_missing ) {
				$context->log(
					'info',
					'Webhook payload fetch skipped: items_path is missing',
					array( 'items_path' => $items_path )
				);
				return array();
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is not rendered directly.
			throw new \UnexpectedValueException( sprintf( 'Missing webhook payload items path "%s".', $items_path ) );
		}

		$items   = array();
		$skipped = 0;
		foreach ( $elements as $index => $element ) {
			try {
				if ( ! is_array( $element ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is not rendered directly.
					throw new \UnexpectedValueException( sprintf( 'Webhook payload element %d at "%s" is not an object.', $index, $items_path ) );
				}
				$item = self::mapPayloadToItem( $element, $config, $payload );
			} catch ( \UnexpectedValueException $e ) {
				if ( ! $ignore_missing ) {
					throw $e;
				}
				++$skipped;
				$context->log(
					'debug',
					'Webhook payload element skipped: mapped payload field is missing',
					array(
						'element_index' => $index,
						'reason'        => $e->getMessage(),
					)
				);
				continue;
			}

			if ( empty( $item ) ) {
				continue;
			}

			$items[] = $this->attachImage( $item, $element, $payload, $config, $context, $index );
		}

		$context->log(
			'info',
			'Webhook payload fan-out mapped elements',
			array(
				'items_path' => $items_path,
				'elements'   => count( $elements ),
				'items'      => count( $items ),
				'skipped'    => $skipped,
			)
		);

		return $items;
	}

	/**
	 * Download the image at image_url_path and attach it to the item.
	 *
	 * Sets `file_info` on the item and, for image MIME types, the per-item
	 * `_engine_data.image_file_path` so downstream steps reading the job image
	 * (ExecutionContext::getImagePath()) receive it. A missing path or failed
	 * download leaves the item unchanged (failures log a warning).
	 *
	 * @param array            $item    Mapped item.
	 * @param array            $source  Element (or whole payload) the path is relative to.
	 * @param array            $root    Root webhook payload.
	 * @param array            $config  Handler configuration.
	 * @param ExecutionContext $context Execution context.
	 * @param int|string       $index   Element index, used for unique filenames.
	 * @return array Item, with file_info when the download succeeded.
	 */
	private function attachImage( array $item, array $source, array $root, array $config, ExecutionContext $context, int|string $index ): array {
		$image_url_path = trim( (string) ( $config['image_url_path'] ?? '' ) );
		if ( '' === $image_url_path ) {
			return $item;
		}

		$image_url = self::resolvePath( $source, $root, $image_url_path );
		if ( ! is_string( $image_url ) || '' === trim( $image_url ) || ! preg_match( '#^https?://#i', trim( $image_url ) ) ) {
			$context->log(
				'debug',
				'Webhook payload image skipped: image_url_path did not resolve to an http(s) URL',
				array( 'image_url_path' => $image_url_path )
			);
			return $item;
		}

		$image_url = trim( $image_url );
		$download  = $context->downloadFile( $image_url, self::buildImageFilename( $image_url, $index ) );

		if ( empty( $download['path'] ) ) {
			$context->log(
				'warning',
				'Webhook payload: Failed to download remote image',
				array(
					'image_url'       => $image_url,
					'item_identifier' => $item['metadata']['item_identifier'] ?? null,
				)
			);
			return $item;
		}

		$file_path = (string) $download['path'];
		$mime_type = self::detectMimeType( $file_path );
		$file_path = self::ensureFileExtension( $file_path, $mime_type );
		$file_size = $download['size'] ?? ( file_exists( $file_path ) ? filesize( $file_path ) : 0 );

		$file_info = array(
			'file_path' => $file_path,
			'file_name' => basename( $file_path ),
			'file_size' => (int) $file_size,
		);
		if ( '' !== $mime_type ) {
			$file_info['mime_type'] = $mime_type;
		}
		$item['file_info'] = $file_info;

		if ( '' === $mime_type || str_starts_with( $mime_type, 'image/' ) ) {
			$engine_data                    = is_array( $item['metadata']['_engine_data'] ?? null ) ? $item['metadata']['_engine_data'] : array();
			$engine_data['image_file_path'] = $file_path;

			$item['metadata']['_engine_data'] = $engine_data;
		} else {
			$context->log(
				'warning',
				'Webhook payload: downloaded file is not an image; not exposing it as the job image',
				array(
					'image_url' => $image_url,
					'mime_type' => $mime_type,
				)
			);
		}

		return $item;
	}

	/**
	 * Build a unique, sanitized filename for a downloaded image.
	 *
	 * @param string     $url   Image URL.
	 * @param int|string $index Element index.
	 * @return string Filename.
	 */
	private static function buildImageFilename( string $url, int|string $index ): string {
		$path     = (string) wp_parse_url( $url, PHP_URL_PATH );
		$basename = sanitize_file_name( basename( $path ) );
		$stem     = trim( substr( str_replace( '.', '-', (string) pathinfo( $basename, PATHINFO_FILENAME ) ), -70 ), '-' );
		$ext      = strtolower( (string) pathinfo( $basename, PATHINFO_EXTENSION ) );
		$filetype = '' !== $ext ? wp_check_filetype( $basename ) : array( 'type' => false );
		// Keep the URL extension only when it names an image; otherwise the
		// downloader derives the extension from the downloaded content.
		$basename = $stem . ( ! empty( $filetype['type'] ) && str_starts_with( (string) $filetype['type'], 'image/' ) ? '.' . $ext : '' );
		$filename = 'webhook_image_' . time() . '_' . sanitize_key( (string) $index ) . '_' . substr( md5( $url ), 0, 12 );

		return '' === $basename ? $filename : $filename . '_' . $basename;
	}

	/**
	 * Detect the MIME type of a downloaded file.
	 *
	 * @param string $file_path Absolute file path.
	 * @return string MIME type, or empty string when undeterminable.
	 */
	private static function detectMimeType( string $file_path ): string {
		if ( file_exists( $file_path ) && function_exists( 'wp_get_image_mime' ) ) {
			$mime = wp_get_image_mime( $file_path );
			if ( is_string( $mime ) && '' !== $mime ) {
				return $mime;
			}
		}

		if ( file_exists( $file_path ) && function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			if ( $finfo ) {
				$mime = finfo_file( $finfo, $file_path );
				finfo_close( $finfo );
				if ( is_string( $mime ) && '' !== $mime && 'application/octet-stream' !== $mime ) {
					return $mime;
				}
			}
		}

		$filetype = wp_check_filetype( $file_path );
		return is_string( $filetype['type'] ) ? $filetype['type'] : '';
	}

	/**
	 * Give an extensionless download an extension matching its MIME type.
	 *
	 * Image URLs from CDNs often carry no file extension, while downstream
	 * steps derive the image MIME type from the extension.
	 *
	 * @param string $file_path Absolute file path.
	 * @param string $mime_type Detected MIME type.
	 * @return string Final file path.
	 */
	private static function ensureFileExtension( string $file_path, string $mime_type ): string {
		if ( '' === $mime_type || ! file_exists( $file_path ) ) {
			return $file_path;
		}

		$current = wp_check_filetype( $file_path );
		if ( ! empty( $current['type'] ) ) {
			return $file_path;
		}

		$extensions = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
			'image/avif' => 'avif',
			'image/heic' => 'heic',
			'image/bmp'  => 'bmp',
		);
		if ( ! isset( $extensions[ $mime_type ] ) ) {
			return $file_path;
		}

		$target = $file_path . '.' . $extensions[ $mime_type ];
		$fs     = FilesystemHelper::get();
		if ( $fs && $fs->move( $file_path, $target, true ) ) {
			return $target;
		}

		return $file_path;
	}

	/**
	 * Map a webhook payload into one normalized fetch item.
	 *
	 * Paths resolve against `$payload`. When `$root` is provided (fan-out),
	 * paths prefixed with `$root.` resolve against the root payload instead.
	 *
	 * @param array      $payload Webhook payload, or one fanned-out element.
	 * @param array      $config  Mapping configuration.
	 * @param array|null $root    Root payload for `$root.` paths (defaults to `$payload`).
	 * @return array Normalized fetch item.
	 */
	public static function mapPayloadToItem( array $payload, array $config, ?array $root = null ): array {
		$root         = $root ?? $payload;
		$title_path   = trim( (string) ( $config['title_path'] ?? '' ) );
		$content_path = trim( (string) ( $config['content_path'] ?? '' ) );

		if ( '' === $title_path && '' === $content_path ) {
			throw new \InvalidArgumentException( 'Webhook payload mapping requires title_path, content_path, or both.' );
		}

		$title   = '' === $title_path ? '' : self::stringifyValue( self::getRequiredPath( $payload, $title_path, $root ) );
		$content = '' === $content_path ? '' : self::stringifyValue( self::getRequiredPath( $payload, $content_path, $root ) );

		$metadata = array(
			'source_type' => sanitize_key( (string) ( $config['source_type'] ?? 'webhook_payload' ) ),
		);

		foreach ( self::normalizeMetadataMapping( $config['metadata'] ?? array() ) as $key => $path ) {
			$metadata[ $key ] = self::getRequiredPath( $payload, $path, $root );
		}

		$template = trim( (string) ( $config['item_identifier_template'] ?? '' ) );
		if ( '' !== $template ) {
			$metadata['item_identifier'] = self::interpolateTemplate( $template, $payload, $root );
		}

		return array(
			'title'    => $title,
			'content'  => $content,
			'metadata' => $metadata,
		);
	}

	/**
	 * Collect the elements found at an items path.
	 *
	 * Segments are dot-separated; a `*` segment iterates every value of the
	 * current array, flattening nested lists (e.g. `entry.*.messaging.*`).
	 * A path ending at a list expands that list (an implicit trailing `*`).
	 * Branches that do not contain the path are dropped.
	 *
	 * @param array  $payload    Payload array.
	 * @param string $items_path Items path.
	 * @return array|null List of elements, or null when no branch contains the path.
	 */
	public static function getItems( array $payload, string $items_path ): ?array {
		$items_path = trim( $items_path );
		if ( '' === $items_path ) {
			return null;
		}

		$current = array( $payload );
		$missing = false;
		foreach ( explode( '.', $items_path ) as $segment ) {
			$next = array();
			foreach ( $current as $value ) {
				if ( '' === $segment || ! is_array( $value ) ) {
					$missing = true;
					continue;
				}
				if ( '*' === $segment ) {
					foreach ( $value as $child ) {
						$next[] = $child;
					}
					continue;
				}
				if ( ! array_key_exists( $segment, $value ) ) {
					$missing = true;
					continue;
				}
				$next[] = $value[ $segment ];
			}
			$current = $next;
		}

		if ( empty( $current ) && $missing ) {
			return null;
		}

		if ( str_ends_with( $items_path, '*' ) ) {
			return $current;
		}

		// A path ending at a list (no trailing `*`) fans out that list; a path
		// ending at an object yields that object as a single element.
		$elements = array();
		foreach ( $current as $value ) {
			if ( is_array( $value ) && array_is_list( $value ) ) {
				foreach ( $value as $child ) {
					$elements[] = $child;
				}
				continue;
			}
			$elements[] = $value;
		}

		return $elements;
	}

	/**
	 * Extract a nested payload value using dot-path notation.
	 *
	 * @param array  $payload Payload array.
	 * @param string $path    Dot path.
	 * @return mixed Extracted value.
	 */
	public static function getPath( array $payload, string $path ) {
		$path = trim( $path );
		if ( '' === $path ) {
			return null;
		}

		$value = $payload;
		foreach ( explode( '.', $path ) as $segment ) {
			if ( '' === $segment || ! is_array( $value ) || ! array_key_exists( $segment, $value ) ) {
				return null;
			}
			$value = $value[ $segment ];
		}

		return $value;
	}

	/**
	 * Resolve a mapping path relative to an element, or to the root payload
	 * when prefixed with `$root.`.
	 *
	 * @param array  $payload Element (or whole payload).
	 * @param array  $root    Root payload.
	 * @param string $path    Dot path.
	 * @return mixed Extracted value, or null when missing.
	 */
	public static function resolvePath( array $payload, array $root, string $path ) {
		$path = trim( $path );
		if ( str_starts_with( $path, self::ROOT_PREFIX ) ) {
			return self::getPath( $root, substr( $path, strlen( self::ROOT_PREFIX ) ) );
		}

		return self::getPath( $payload, $path );
	}

	/**
	 * Return a nested value or throw a clear missing-path exception.
	 *
	 * @param array      $payload Payload array.
	 * @param string     $path    Dot path.
	 * @param array|null $root    Root payload for `$root.` paths.
	 * @return mixed Extracted value.
	 */
	private static function getRequiredPath( array $payload, string $path, ?array $root = null ) {
		$value = self::resolvePath( $payload, $root ?? $payload, $path );
		if ( null === $value ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception text is not rendered directly.
			throw new \UnexpectedValueException( sprintf( 'Missing webhook payload path "%s".', $path ) );
		}

		return $value;
	}

	/**
	 * Interpolate `{path.to.value}` placeholders from the payload.
	 *
	 * @param string     $template Identifier template.
	 * @param array      $payload  Payload array.
	 * @param array|null $root     Root payload for `$root.` placeholders.
	 * @return string Interpolated value.
	 */
	private static function interpolateTemplate( string $template, array $payload, ?array $root = null ): string {
		return (string) preg_replace_callback(
			'/\{([^{}]+)\}/',
			static function ( array $matches ) use ( $payload, $root ): string {
				return self::stringifyValue( self::getRequiredPath( $payload, trim( $matches[1] ), $root ) );
			},
			$template
		);
	}

	/**
	 * Normalize metadata mapping from an array or JSON object string.
	 *
	 * @param mixed $mapping Metadata mapping.
	 * @return array<string,string> Normalized mapping.
	 */
	private static function normalizeMetadataMapping( $mapping ): array {
		if ( is_string( $mapping ) ) {
			$decoded = json_decode( $mapping, true );
			$mapping = is_array( $decoded ) ? $decoded : array();
		}

		if ( ! is_array( $mapping ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $mapping as $key => $path ) {
			$key  = sanitize_key( (string) $key );
			$path = trim( (string) $path );
			if ( '' !== $key && '' !== $path ) {
				$normalized[ $key ] = $path;
			}
		}

		return $normalized;
	}

	/**
	 * Convert payload values into model-visible strings.
	 *
	 * @param mixed $value Payload value.
	 * @return string String value.
	 */
	private static function stringifyValue( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		if ( is_scalar( $value ) ) {
			return (string) $value;
		}

		$encoded = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return is_string( $encoded ) ? $encoded : '';
	}

	/**
	 * Get the display label for the webhook payload handler.
	 *
	 * @return string Handler label.
	 */
	public static function get_label(): string {
		return __( 'Webhook Payload', 'data-machine' );
	}
}
