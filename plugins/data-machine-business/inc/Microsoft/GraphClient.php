<?php
/** Restricted transport for a single delegated Graph connection. @package DataMachineBusiness */

namespace DataMachineBusiness\Microsoft;

defined( 'ABSPATH' ) || exit;

final class GraphClient {

	private const ROOT = 'https://graph.microsoft.com/v1.0';

	public function __construct( private \Closure $access_token ) {}

	public static function reconnect_error(): \WP_Error {
		return new \WP_Error( 'microsoft_reconnect', 'Microsoft access has expired or been revoked. Reconnect this Microsoft account.', array( 'status' => 403 ) );
	}

	/** @return ($raw is true ? string|\WP_Error : array|\WP_Error) */
	public function request( string $method, string $path, array $query = array(), ?array $body = null, bool $raw = false ): array|string|\WP_Error {
		$url   = str_starts_with( $path, '/me/' ) ? self::ROOT . $path : $path;
		$parts = wp_parse_url( $url );
		$route = $parts['path'] ?? '';
		if ( 'https' !== ( $parts['scheme'] ?? '' ) || 'graph.microsoft.com' !== ( $parts['host'] ?? '' )
			|| isset( $parts['port'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] )
			|| ! str_starts_with( $route, '/v1.0/me/' ) || preg_match( '#/(?:\.|%2e){1,2}(?:/|$)#i', $route )
			|| preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return new \WP_Error( 'microsoft_graph_url', 'Microsoft Graph returned an invalid request or paging URL.' );
		}
		if ( $query ) {
			$url .= '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		$token = ( $this->access_token )();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		// Use the WP transport directly so upstream error strings and paging URLs cannot enter logs.
		$args = array(
			'method'              => $method,
			'timeout'             => 15,
			'redirection'         => 0,
			'limit_response_size' => 24 * 1024 * 1024,
			'headers'             => array(
				'Authorization' => 'Bearer ' . $token,
				'Prefer'        => 'IdType="ImmutableId", outlook.body-content-type="text"',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
			if ( false === $args['body'] ) {
				return new \WP_Error( 'microsoft_graph_payload', 'The Microsoft Graph request could not be encoded.' );
			}
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'microsoft_graph_unavailable', 'Microsoft Graph is temporarily unavailable.', array( 'status' => 502 ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $status, array( 401, 403 ), true ) ) {
			return self::reconnect_error();
		}
		if ( $status < 200 || $status >= 300 ) {
			return new \WP_Error( 'microsoft_graph_failed', sprintf( 'Microsoft Graph rejected the operation (HTTP %d). Check the item and whether Outlook supports this operation.', $status ), array( 'status' => 404 === $status ? 404 : 502 ) );
		}
		$data = wp_remote_retrieve_body( $response );
		if ( $raw ) {
			return $data;
		}
		$result = '' === $data ? array() : json_decode( $data, true );
		return is_array( $result ) ? $result : new \WP_Error( 'microsoft_graph_response', 'Microsoft Graph returned an invalid response.' );
	}

	/** Visit collection rows in Graph order, stopping when the visitor returns false. */
	public function walk( string $path, array $query, callable $visit ): true|\WP_Error {
		for ( $page = 0; $page < 50; ++$page ) {
			$result = $this->request( 'GET', $path, $query );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( ! is_array( $result['value'] ?? null ) ) {
				return new \WP_Error( 'microsoft_graph_response', 'Microsoft Graph returned an invalid collection.' );
			}
			foreach ( $result['value'] as $row ) {
				if ( ! is_array( $row ) ) {
					return new \WP_Error( 'microsoft_graph_response', 'Microsoft Graph returned an invalid collection item.' );
				}
				if ( false === $visit( $row ) ) {
					return true;
				}
			}
			$path = $result['@odata.nextLink'] ?? '';
			if ( '' === $path ) {
				return true;
			}
			if ( ! is_string( $path ) || ! str_starts_with( $path, self::ROOT . '/me/' ) ) {
				return new \WP_Error( 'microsoft_graph_url', 'Microsoft Graph returned an invalid paging URL.' );
			}
			$query = array();
		}
		return new \WP_Error( 'microsoft_graph_page_limit', 'The Microsoft Graph result is too large. Narrow the search or date range.' );
	}
}
