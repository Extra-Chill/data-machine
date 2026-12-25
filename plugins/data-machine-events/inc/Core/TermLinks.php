<?php
/**
 * Public link URL contract for event taxonomy profiles.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class TermLinks {
	/**
	 * Normalize a registered platform URL. An empty string clears the field.
	 */
	public static function normalize( string $platform, mixed $value ): string|WP_Error {
		/**
		 * Filters the link platforms. Use host lists (including optional `*.`
		 * subdomain patterns), or true to allow any public host.
		 */
		$platforms = apply_filters(
			'datamachine_events_term_link_platforms',
			array(
				'website'     => true,
				'spotify'     => array( 'open.spotify.com', 'spotify.com' ),
				'apple_music' => array( 'music.apple.com' ),
				'bandcamp'    => array( 'bandcamp.com', '*.bandcamp.com' ),
				'soundcloud'  => array( 'soundcloud.com', 'on.soundcloud.com' ),
				'youtube'     => array( 'youtube.com', 'm.youtube.com', 'youtu.be', 'music.youtube.com' ),
				'tiktok'      => array( 'tiktok.com' ),
				'facebook'    => array( 'facebook.com', 'fb.com' ),
				'x'           => array( 'x.com', 'twitter.com' ),
			)
		);
		$hosts     = $platforms[ $platform ] ?? null;
		if ( 'instagram' === $platform || ( true !== $hosts && ! is_array( $hosts ) ) ) {
			return new WP_Error( 'term_link_platform_invalid', 'Unknown term link platform.', array( 'status' => 400 ) );
		}
		$error = new WP_Error( 'term_link_url_invalid', 'Expected a public HTTP(S) URL on an allowed host for ' . $platform . '.', array( 'status' => 400 ) );
		if ( ! is_string( $value ) ) {
			return $error;
		}
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		if ( str_contains( $value, '\\' ) || preg_match( '/[\x00-\x20\x7f]/', $value ) ) {
			return $error;
		}
		if ( str_starts_with( $value, '//' ) ) {
			$value = 'https:' . $value;
		} elseif ( ! preg_match( '~^[a-z][a-z\d+.-]*://~i', $value ) ) {
			$value = 'https://' . $value;
		}

		$parts = wp_parse_url( $value );
		if ( ! isset( $parts['host'], $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || 0 === ( $parts['port'] ?? null ) ) {
			return $error;
		}
		$host   = strtolower( $parts['host'] );
		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! self::isPublicHost( $host ) ) {
			return $error;
		}
		if ( true !== $hosts && ! self::matchesHost( $host, $hosts ) ) {
			return $error;
		}

		$scheme = 'website' === $platform ? $scheme : 'https';
		$url    = esc_url_raw( $scheme . substr( $value, strlen( $parts['scheme'] ) ), array( 'http', 'https' ) );
		return wp_parse_url( $url, PHP_URL_HOST ) === $parts['host'] ? $url : $error;
	}

	/** Check link syntax without DNS lookups or HTTP requests. */
	private static function isPublicHost( string $host ): bool {
		$ip = trim( $host, '[]' );
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE );
		}

		$host   = rtrim( $host, '.' );
		$suffix = strrchr( $host, '.' );
		$tld    = false === $suffix ? '' : substr( $suffix, 1 );
		return '' !== $tld
			&& ! in_array( $tld, array( 'localhost', 'local', 'internal', 'invalid', 'test', 'onion' ), true )
			&& ! preg_match( '/^(?:[0-9]+|0x[0-9a-f]*)$/D', $tld )
			&& false !== filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME );
	}

	private static function matchesHost( string $host, array $allowed ): bool {
		$host = preg_replace( '/^www\./', '', $host );
		foreach ( $allowed as $pattern ) {
			$pattern = preg_replace( '/^www\./i', '', strtolower( $pattern ) );
			if ( $host === $pattern || ( str_starts_with( $pattern, '*.' ) && str_ends_with( $host, substr( $pattern, 1 ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Return the validated URL map from term meta. */
	public static function read( int $term_id ): array {
		$stored = get_term_meta( $term_id, 'links', true );
		$links  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $platform => $value ) {
			$url = self::normalize( (string) $platform, $value );
			if ( is_string( $url ) && '' !== $url ) {
				$links[ $platform ] = $url;
			}
		}
		return $links;
	}

	/** Include the canonical venue website rather than any duplicate in links meta. */
	public static function readForTerm( int $term_id, string $taxonomy ): array {
		$links = self::read( $term_id );
		if ( 'venue' === $taxonomy ) {
			unset( $links['website'] );
			$website = self::normalize( 'website', get_term_meta( $term_id, '_venue_website', true ) );
			if ( is_string( $website ) && '' !== $website ) {
				$links['website'] = $website;
			}
		}
		return $links;
	}
}
