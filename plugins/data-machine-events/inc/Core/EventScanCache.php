<?php
/**
 * Runtime cache boundaries for background event scans.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

final class EventScanCache {

	public const CHUNK = 50;

	/** Drop request-local entries without clearing persistent cache entries. */
	public static function flush(): void {
		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}
}
