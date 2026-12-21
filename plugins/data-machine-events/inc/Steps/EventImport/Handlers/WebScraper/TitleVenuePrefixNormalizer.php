<?php
/**
 * Per-flow room prefixes shared by structured calendar and HTML extraction.
 *
 * @package DataMachineEvents\Steps\EventImport\Handlers\WebScraper
 */

namespace DataMachineEvents\Steps\EventImport\Handlers\WebScraper;

use DataMachineEvents\Core\EventPerformers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TitleVenuePrefixNormalizer {

	/**
	 * Strip a configured leading prefix and select this event's venue config.
	 * Config is copied by the caller so an override never leaks to another item.
	 */
	public static function normalize( array $event, array &$config ): array {
		$default_room = sanitize_text_field( $config['event_room'] ?? '' );

		$lines = preg_split( '/\R/', $config['title_venue_prefixes'] ?? '' );
		foreach ( ( false === $lines ? array() : $lines ) as $line ) {
			$parts  = explode( '=>', $line, 3 );
			$prefix = trim( $parts[0] );
			$venue  = trim( $parts[1] ?? '' );
			// Merge migrations can pin a room mapping to a different physical venue.
			$room_rule = trim( $parts[2] ?? $venue );
			if ( isset( $parts[2] ) && ( str_starts_with( $venue, 'room:' ) || ! str_starts_with( $room_rule, 'room:' ) ) ) {
				$venue     = trim( $parts[1] . '=>' . $parts[2] );
				$room_rule = $venue;
			}
			$room    = str_starts_with( $room_rule, 'room:' ) ? sanitize_text_field( substr( $room_rule, 5 ) ) : '';
			$pattern = '/^\s*' . preg_quote( $prefix, '/' ) . '\s*:\s*/iu';
			if ( '' === $prefix ) {
				continue;
			}
			if ( ! preg_match( $pattern, $event['title'] ?? '' ) ) {
				if ( '' === $room ) {
					continue;
				}
				$venue_name = $config['venue_name'] ?? $event['venue'] ?? '';
				$venue_id   = is_numeric( $venue ) ? $venue : ( $config['venue'] ?? '' );
				if ( is_numeric( $venue_id ) ) {
					$term = get_term( (int) $venue_id, 'venue' );
					if ( $term instanceof \WP_Term ) {
						$venue_name = $term->name;
					}
				}
				$venue_suffix = '' === $venue_name ? '' : '(?:\s+at\s+' . preg_quote( $venue_name, '/' ) . ')?';
				$pattern      = '/' . $venue_suffix . '\s+[-–—]\s+' . preg_quote( $prefix, '/' ) . '\s*$/iu';
				if ( ! preg_match( $pattern, $event['title'] ?? '' ) ) {
					continue;
				}
			}

			$event['title'] = trim( preg_replace( $pattern, '', $event['title'], 1 ) );
			// Some HTML extractors infer a performer directly from the title.
			$strip_prefix = static fn( string $name ): string => 0 === strcasecmp( trim( $name ), $prefix )
				? '' : trim( preg_replace( $pattern, '', $name, 1 ) );
			if ( isset( $event['performer'] ) && is_string( $event['performer'] ) ) {
				$event['performer'] = $strip_prefix( $event['performer'] );
			}
			$performers = EventPerformers::fromPayload( $event );
			if ( ! empty( $performers ) ) {
				$event['performers'] = array_values( array_filter( array_map( $strip_prefix, $performers ) ) );
			}
			unset( $event['artist'], $event['lineup'], $event['headliner'] );

			if ( '' !== $room ) {
				$event['room'] = $room;
			}
			if ( '' !== $venue && ! str_starts_with( $venue, 'room:' ) ) {
				$term = is_numeric( $venue ) ? get_term( (int) $venue, 'venue' ) : get_term_by( 'name', $venue, 'venue' );
				// Invalid IDs must not discard the flow's fallback venue.
				if ( ( $term && ! is_wp_error( $term ) ) || ! is_numeric( $venue ) ) {
					$default_room = '';
					foreach ( array_keys( $config ) as $key ) {
						if ( 'venue' === $key || str_starts_with( $key, 'venue_' ) ) {
							unset( $config[ $key ] );
						}
					}
					foreach ( array_keys( $event ) as $key ) {
						if ( str_starts_with( $key, 'venue' ) ) {
							unset( $event[ $key ] );
						}
					}
					if ( $term && ! is_wp_error( $term ) ) {
						$config['venue'] = $term->term_id;
					} else {
						$config['venue_name'] = $venue;
					}
				}
			}
			break;
		}

		if ( '' !== $default_room && '' === ( $event['room'] ?? '' ) ) {
			$event['room'] = $default_room;
		}
		return $event;
	}
}
