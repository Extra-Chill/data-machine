<?php
/**
 * Detail page fetcher for the enrichment stage.
 *
 * Thin transport over BaseExtractor::fetchUrl() so detail-page follows
 * inherit the centralised HttpClient error handling, timeouts, and any
 * pre_http_request guards. Exists so DetailPageEnricher can ship a real
 * fetcher default while tests inject a fake fetcher callable.
 *
 * Not an extractor — the ExtractorInterface methods are inert stubs
 * required by the abstract parent.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Enrichers
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Enrichers;

use DataMachineEvents\Core\Fetch\ChallengeDetector;
use DataMachineEvents\Core\Fetch\TieredFetcher;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\BaseExtractor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DetailPageFetcher extends BaseExtractor {

	/** {@inheritdoc} */
	public function canExtract( string $html ): bool {
		return false;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @return array<string, mixed> Always empty; this class only transports.
	 */
	public function extract( string $html, string $source_url ): array {
		return array();
	}

	/** {@inheritdoc} */
	public function getMethod(): string {
		return 'detail_page_fetch';
	}

	/**
	 * Fetch a detail/ticket page for enrichment.
	 *
	 * Uses the shared TieredFetcher (plain → browser headers → proxy →
	 * headless render) with a 15s HTTP timeout, so detail pages behind the
	 * same bot challenge as their listing page reuse the tier that worked.
	 *
	 * @param string $url URL to fetch.
	 * @return string|null Response body, or null on failure.
	 */
	public function fetch( string $url ): ?string {
		if ( ! class_exists( '\\DataMachine\\Core\\HttpClient' ) ) {
			return null;
		}

		$result = ( new TieredFetcher() )->fetch(
			$url,
			array(
				'timeout' => 15,
				'context' => 'DetailPageEnricher',
			)
		);

		return $result['success'] ? $result['data'] : null;
	}

	/**
	 * Whether a response body is a bot challenge rather than page content.
	 *
	 * @param string $body Response body.
	 */
	public static function isChallengePage( string $body ): bool {
		return ChallengeDetector::isChallenge( $body );
	}
}
