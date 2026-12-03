<?php
/**
 * Headless renderer contract for the tiered fetcher.
 *
 * Implementations load a URL in a real browser engine, let page JavaScript
 * run, and return the resulting DOM. Unit tests inject a fake implementation;
 * production uses ChromiumRenderer.
 *
 * @package DataMachineEvents\Core\Fetch
 */

namespace DataMachineEvents\Core\Fetch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface HeadlessRenderer {

	/**
	 * Whether the renderer can run on this host (binary present, etc.).
	 */
	public function isAvailable(): bool;

	/**
	 * Render a URL and return its DOM.
	 *
	 * @param string $url     Absolute URL.
	 * @param array  $options {
	 *     @type string $proxy_url   Optional proxy URL.
	 *     @type string $profile_key Stable key (host) for a persistent browser profile.
	 *     @type int    $timeout     Wall-clock limit in seconds.
	 *     @type int    $budget_ms   JS virtual-time budget in milliseconds.
	 * }
	 * @return array{success: bool, data?: string, error?: string}
	 */
	public function render( string $url, array $options = array() ): array;
}
