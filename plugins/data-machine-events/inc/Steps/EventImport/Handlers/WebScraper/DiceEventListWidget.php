<?php
/**
 * Dice event list widget (partner API source).
 *
 * Venue sites embed Dice's event list with an inline config and no event
 * data in the HTML:
 *
 *     DiceEventListWidget.create({"partnerId":"...","apiKey":"...",
 *         "numberOfEvents":"12","venues":["El Club Detroit"]});
 *
 * Site builders may also repeat the same call JSON-escaped (`\"apiKey\"`)
 * inside page data. The widget then loads its events from the Dice partner
 * API with that key and those filters. This helper discovers the configs and
 * makes the same request through DicePartnerApi.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\WebScraper
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper;

use DataMachineEvents\Core\Fetch\ProbeLimits;
use DataMachineEvents\Steps\EventImport\Handlers\DiceFm\DicePartnerApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Discovers and requests Dice event list widget feeds.
 */
class DiceEventListWidget {

	/** Extraction method reported for widget events. */
	public const METHOD = 'dice_widget';

	/**
	 * Hard ceiling on API pages requested for one scraped page, across all of
	 * its widgets (1,000 events; the largest known widget needs one page).
	 */
	public const MAX_PAGES = 10;

	/** Bytes read after `create(`; real configs are under 2 KB. */
	private const CONFIG_WINDOW = 50000;

	/** Levels of JSON string escaping undone before giving up on a config. */
	private const MAX_ESCAPE_LEVELS = 3;

	/**
	 * Find the distinct widget configs in a page.
	 *
	 * `numberOfEvents` and the styling keys only affect display and are
	 * ignored, so configs differing in nothing else count as one.
	 *
	 * @param string $html Page HTML.
	 * @return array<int, array{api_key: string, filters: array<string, string[]>}>
	 */
	public static function discover( string $html ): array {
		if ( ! preg_match_all( '/DiceEventListWidget\s*\.\s*create\s*\(/', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}

		$configs = array();
		foreach ( $matches[0] as $match ) {
			$raw = self::parseConfig( substr( $html, $match[1] + strlen( $match[0] ), self::CONFIG_WINDOW ) );
			if ( null === $raw ) {
				continue;
			}

			$api_key = is_string( $raw['apiKey'] ?? null ) ? trim( $raw['apiKey'] ) : '';
			$config  = array(
				// The key becomes a header value: printable ASCII only.
				'api_key' => preg_match( '/^[\x21-\x7E]+$/', $api_key ) ? $api_key : '',
				'filters' => self::filters( $raw ),
			);

			$configs[ md5( (string) wp_json_encode( $config ) ) ] = $config;
		}

		return array_values( $configs );
	}

	/**
	 * Why a config must not be requested, or '' when it is usable.
	 *
	 * Without a filter the API returns Dice's whole catalog.
	 *
	 * @param array{api_key: string, filters: array<string, string[]>} $config Config from discover().
	 */
	public static function skipReason( array $config ): string {
		if ( '' === $config['api_key'] ) {
			return 'missing_api_key';
		}

		return empty( $config['filters'] ) ? 'missing_filter' : '';
	}

	/**
	 * Request the events of every usable config.
	 *
	 * @param array    $configs  Configs from discover().
	 * @param string   $page_url Page the configs came from (for logs).
	 * @param callable $log      Logger with the ExecutionContext::log() signature.
	 * @return array<int, array> Standardized events, unique by Dice event ID.
	 */
	public static function fetch( array $configs, string $page_url, callable $log ): array {
		$probe_max_pages = ProbeLimits::maxPages();
		$pages_left      = null === $probe_max_pages ? self::MAX_PAGES : min( self::MAX_PAGES, $probe_max_pages );
		$events          = array();

		foreach ( $configs as $config ) {
			$log_context = array(
				'source_url' => $page_url,
				'filters'    => $config['filters'],
			);

			$skip_reason = self::skipReason( $config );
			if ( '' !== $skip_reason ) {
				$log( 'warning', 'Universal Web Scraper: Skipping Dice widget config', $log_context + array( 'reason' => $skip_reason ) );
				continue;
			}
			if ( $pages_left < 1 ) {
				$log( 'warning', 'Universal Web Scraper: Skipping Dice widget config', $log_context + array( 'reason' => 'page_limit_reached' ) );
				continue;
			}

			$api         = new DicePartnerApi(
				$config['api_key'],
				'',
				$log,
				'Universal Web Scraper: Dice widget',
				'Universal Web Scraper (Dice widget)',
				'warning'
			);
			$result      = $api->fetchEvents( $config['filters'], $pages_left, 0, $log_context );
			$pages_left -= $result['pages'];

			foreach ( $result['events'] as $raw_event ) {
				$event = self::convertEvent( $raw_event );
				if ( '' === $event['source_item_id'] ) {
					$events[] = $event;
				} else {
					$events[ 'id:' . $event['source_item_id'] ] ??= $event;
				}
			}
		}

		return array_values( $events );
	}

	/**
	 * Convert a raw Dice event, adding what a venue's own calendar needs.
	 *
	 * @param array $raw_event Raw Dice event.
	 * @return array Standardized event.
	 */
	private static function convertEvent( array $raw_event ): array {
		$event = DicePartnerApi::convertEvent( $raw_event );

		// `linkout` events are sold elsewhere: `url` is null and the ticket
		// link is in `external_url`.
		if ( '' === $event['ticketUrl'] && is_string( $raw_event['external_url'] ?? null ) ) {
			$event['ticketUrl'] = esc_url_raw( $raw_event['external_url'] );
		}

		// Dice keeps cancelled shows in the list.
		if ( 'cancelled' === ( $raw_event['status'] ?? null ) ) {
			$event['eventStatus'] = 'EventCancelled';
		}

		return $event;
	}

	/**
	 * Non-empty API filters from a widget config.
	 *
	 * @param array $raw Decoded widget config.
	 * @return array<string, string[]>
	 */
	private static function filters( array $raw ): array {
		$filters = array();
		foreach ( DicePartnerApi::FILTERS as $name ) {
			$values = array();
			foreach ( (array) ( $raw[ $name ] ?? array() ) as $value ) {
				$value = is_string( $value ) || is_int( $value ) ? trim( (string) $value ) : '';
				if ( '' !== $value ) {
					$values[] = $value;
				}
			}
			if ( ! empty( $values ) ) {
				$filters[ $name ] = array_values( array_unique( $values ) );
			}
		}

		return $filters;
	}

	/**
	 * Decode the object literal at the start of a string, plain or JSON-escaped.
	 *
	 * @param string $text Text following `create(`.
	 */
	private static function parseConfig( string $text ): ?array {
		for ( $level = 0; $level <= self::MAX_ESCAPE_LEVELS; $level++ ) {
			$object = self::leadingObject( ltrim( $text ) );
			$config = null === $object ? null : json_decode( $object, true );
			if ( is_array( $config ) ) {
				return $config;
			}
			$text = self::unescapeOnce( $text );
		}

		return null;
	}

	/**
	 * The balanced `{...}` a string starts with, ignoring braces in JSON strings.
	 *
	 * @param string $text Text to scan.
	 */
	private static function leadingObject( string $text ): ?string {
		if ( ! str_starts_with( $text, '{' ) ) {
			return null;
		}

		$depth     = 0;
		$in_string = false;
		$length    = strlen( $text );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $text[ $i ];
			if ( '\\' === $char ) {
				++$i;
			} elseif ( '"' === $char ) {
				$in_string = ! $in_string;
			} elseif ( ! $in_string && '{' === $char ) {
				++$depth;
			} elseif ( ! $in_string && '}' === $char && 0 === --$depth ) {
				return substr( $text, 0, $i + 1 );
			}
		}

		return null;
	}

	/**
	 * Undo one level of JSON string escaping.
	 *
	 * @param string $text Escaped text.
	 */
	private static function unescapeOnce( string $text ): string {
		return (string) preg_replace_callback(
			'/(?:\\\\u[0-9a-fA-F]{4})+|\\\\./s',
			static function ( array $m ): string {
				$decoded = json_decode( '"' . $m[0] . '"' );
				return is_string( $decoded ) ? $decoded : substr( $m[0], 1 );
			},
			$text
		);
	}
}
