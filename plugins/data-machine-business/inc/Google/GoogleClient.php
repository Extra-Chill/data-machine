<?php
/** Fixed-origin transport for the Gmail and Calendar REST APIs. @package DataMachineBusiness */

namespace DataMachineBusiness\Google;

defined( 'ABSPATH' ) || exit;

final class GoogleClient {

	public const MAIL     = 'https://gmail.googleapis.com/gmail/v1/users/me';
	public const CALENDAR = 'https://www.googleapis.com/calendar/v3';

	public function __construct( private \Closure $access_token ) {}

	public static function reconnect_error(): \WP_Error {
		return new \WP_Error( 'google_reconnect', 'Google access has expired or been revoked. Reconnect this Google account.', array( 'status' => 403 ) );
	}

	public function request( string $method, string $url, array $query = array(), ?array $body = null ): array|\WP_Error {
		if ( ! str_starts_with( $url, self::MAIL . '/' ) && ! str_starts_with( $url, self::CALENDAR . '/' ) ) {
			return self::response_error();
		}
		$token = ( $this->access_token )();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'method'              => $method,
			'timeout'             => 15,
			'redirection'         => 0,
			'limit_response_size' => 32 * 1024 * 1024,
			'headers'             => array( 'Authorization' => 'Bearer ' . $token ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
			if ( false === $args['body'] ) {
				return new \WP_Error( 'google_api_payload', 'Could not encode the Google API request.' );
			}
		}
		if ( $query ) {
			// Repeated query parameters use the same key, not PHP array bracket notation.
			$pairs = array();
			foreach ( $query as $key => $values ) {
				foreach ( (array) $values as $value ) {
					$pairs[] = rawurlencode( $key ) . '=' . rawurlencode( (string) $value );
				}
			}
			$url .= '?' . implode( '&', $pairs );
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'google_api_unavailable', 'Google is temporarily unavailable.', array( 'status' => 502 ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 401 === $status || ( 403 === $status && in_array( $data['error']['errors'][0]['reason'] ?? '', array( 'insufficientPermissions', 'authError' ), true ) ) ) {
			return self::reconnect_error();
		}
		if ( $status < 200 || $status >= 300 ) {
			return new \WP_Error( 'google_api_failed', sprintf( 'Google rejected the operation (HTTP %d).', $status ), array( 'status' => 404 === $status ? 404 : 502 ) );
		}
		return is_array( $data ) ? $data : self::response_error();
	}

	public function walk( string $url, array $query, string $collection, callable $visit ): true|\WP_Error {
		for ( $page = 0; $page < 50; ++$page ) {
			$data = $this->request( 'GET', $url, $query );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$rows = $data[ $collection ] ?? array();
			if ( ! is_array( $rows ) ) {
				return self::response_error();
			}
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					return self::response_error();
				}
				$result = $visit( $row );
				if ( is_wp_error( $result ) || false === $result ) {
					return is_wp_error( $result ) ? $result : true;
				}
			}
			$next = $data['nextPageToken'] ?? '';
			if ( '' === $next ) {
				return true;
			}
			if ( ! is_string( $next ) ) {
				return self::response_error();
			}
			$query['pageToken'] = $next;
		}
		return new \WP_Error( 'google_page_limit', 'The Google result is too large. Narrow the search or date range.' );
	}

	public static function response_error(): \WP_Error {
		return new \WP_Error( 'google_api_response', 'Google returned an invalid response.', array( 'status' => 502 ) );
	}
}
