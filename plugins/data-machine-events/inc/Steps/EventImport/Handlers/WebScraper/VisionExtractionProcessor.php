<?php
/**
 * Vision Extraction Processor
 *
 * Downloads flyer images to persistent storage and stores the path in engine data
 * for downstream AI step processing. Does not perform AI extraction directly -
 * AI processing belongs in the pipeline's AI step.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\WebScraper
 * @since   0.9.18
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper;

use DataMachine\Core\ExecutionContext;
use DataMachine\Core\Steps\Fetch\FreshCandidateCollector;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;
use DataMachineEvents\Steps\EventImport\Handlers\EventImportHandler;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\VisionExtractor;
use DataMachineEvents\Steps\EventImport\EventEngineData;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VisionExtractionProcessor {

	public function __construct( EventImportHandler $handler ) {
		// $handler retained for construction compatibility; no longer read internally.
		unset( $handler );
	}

	/**
	 * Process HTML content for flyer images and prepare for AI step.
	 *
	 * Downloads the first unprocessed image candidate to persistent storage,
	 * stores the path in engine data, and returns a minimal data packet.
	 * AI extraction is handled by the pipeline's AI step.
	 *
	 * @param string           $html               HTML content
	 * @param string           $url                Page URL
	 * @param array            $config             Handler configuration
	 * @param ExecutionContext $context            Execution context
	 * @param array|null       $pre_found_candidates Optional pre-found image candidates (e.g., from SquareOnlineExtractor)
	 * @return array|null Array with single data packet or null if no images found
	 */
	public function process(
		string $html,
		string $url,
		array $config,
		ExecutionContext $context,
		?array $pre_found_candidates = null
	): ?array {
		if ( null !== $pre_found_candidates ) {
			$candidates = $pre_found_candidates;
		} else {
			$extractor  = new VisionExtractor();
			$candidates = $extractor->getCandidates( $html, $url );
		}

		if ( empty( $candidates ) ) {
			$context->log(
				'debug',
				'VisionExtractor: No viable image candidates found',
				array( 'url' => $url )
			);
			return null;
		}

		$context->log(
			'info',
			'VisionExtractor: Found image candidates for vision analysis',
			array(
				'url'             => $url,
				'candidate_count' => count( $candidates ),
				'top_score'       => $candidates[0]['score'] ?? 0,
			)
		);

		// Selection-time prefilter via Data Machine core primitive.
		// FreshCandidateCollector skips already-processed and currently-claimed
		// images consistently with FetchHandler's authoritative dedup. Authoritative
		// dedup/claim/cap still runs in FetchHandler::get_fetch_data() after this.
		$collector = new FreshCandidateCollector( $context, 1 );
		foreach ( $candidates as $candidate ) {
			$image_url = $candidate['url'];
			// Content-based identifier for cross-run tracking.
			$image_identifier = md5( $url . $image_url );

			$collector->offer(
				$image_identifier,
				array(
					'image_url'        => $image_url,
					'image_identifier' => $image_identifier,
					'score'            => $candidate['score'] ?? 0,
				)
			);

			if ( $collector->isFull() ) {
				break;
			}
		}
		$collector->markExhausted();

		$accepted = $collector->getAccepted();
		if ( ! empty( $accepted ) ) {
			$selected         = $accepted[0];
			$image_url        = $selected['image_url'];
			$image_identifier = $selected['image_identifier'];

			$context->log(
				'debug',
				'VisionExtractor: Processing image candidate',
				array(
					'image_url' => $image_url,
					'score'     => $selected['score'],
				)
			);

			// Download to persistent storage.
			$file_path = $this->downloadImageToPersistentStorage( $image_url, $context );

			if ( ! $file_path ) {
				// Mark this candidate as processed even though download failed,
				// so the next run advances to the next candidate instead of
				// retrying a permanently broken URL. This is a retry-prevention
				// concern separate from candidate prefiltering - the collector
				// only reads processed state, it does not mark.
				$context->markItemProcessed( $image_identifier );

				$context->log(
					'warning',
					'VisionExtractor: Failed to download image, will try next candidate on next run',
					array( 'image_url' => $image_url )
				);
				return null;
			}

			$context->log(
				'info',
				'VisionExtractor: Image stored for AI processing',
				array(
					'image_url'  => $image_url,
					'file_path'  => $file_path,
					'source_url' => $url,
				)
			);

			// Return minimal packet - AI step will process the image.
			// Engine data passed via _engine_data for batch fan-out.
			$engine_data = array(
				'image_file_path'                => $file_path,
				'source_url'                     => $url,
				// The packet's source_type is not a handler slug, so say it here.
				EventIdentity::ITEM_IS_EVENT_KEY => true,
			);

			$configured_venue_engine_data = EventEngineData::buildConfiguredVenueEngineData( $config );
			if ( ! empty( $configured_venue_engine_data ) ) {
				$engine_data = array_merge( $engine_data, $configured_venue_engine_data );
			}

			return array(
				array(
					'source_type'      => 'vision_flyer',
					'image_url'        => $image_url,
					'page_url'         => $url,
					'image_identifier' => $image_identifier,
					'_engine_data'     => $engine_data,
				),
			);
		}

		// All candidates already processed.
		$context->log(
			'info',
			'VisionExtractor: All image candidates already processed',
			array( 'url' => $url )
		);
		return null;
	}

	/**
	 * Download image to persistent flow-isolated storage.
	 *
	 * Uses ExecutionContext::downloadFile() which delegates to RemoteFileDownloader
	 * for flow-isolated storage via FilesRepository.
	 *
	 * @param string           $url     Image URL
	 * @param ExecutionContext $context Execution context
	 * @return string|null File path on success, null on failure
	 */
	private function downloadImageToPersistentStorage( string $url, ExecutionContext $context ): ?string {
		$filename = $this->getFileName( $url );

		$result = $context->downloadFile(
			$url,
			$filename,
			array(
				'timeout' => 30,
			)
		);

		if ( ! $result || empty( $result['path'] ) ) {
			$context->log(
				'warning',
				'VisionExtractor: Failed to download image to persistent storage',
				array( 'url' => $url )
			);
			return null;
		}

		return $result['path'];
	}

	/**
	 * Generate filename from URL.
	 *
	 * @param string $url Image URL
	 * @return string Safe filename
	 */
	private function getFileName( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );

		if ( $path ) {
			$basename = basename( $path );
			// Remove query strings that might be in the basename.
			$basename = preg_replace( '/\?.*$/', '', $basename );

			if ( $basename && strlen( $basename ) > 4 ) {
				return sanitize_file_name( $basename );
			}
		}

		// Generate a unique filename with extension based on URL hash.
		$hash = substr( md5( $url ), 0, 12 );
		return "flyer-{$hash}.jpg";
	}
}
