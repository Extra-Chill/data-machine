<?php
/**
 * Exa web search provider (core default).
 *
 * Moved from data-machine-business (#3971) so a core-only install can search
 * once an Exa API key is configured.
 *
 * @package DataMachine\Abilities\WebSearch
 */

namespace DataMachine\Abilities\WebSearch;

use DataMachine\Core\HttpClient;

defined( 'ABSPATH' ) || exit;

class ExaWebSearchProvider implements WebSearchProvider {

	public const ID            = 'exa';
	public const ENDPOINT      = 'https://api.exa.ai/search';
	public const TYPES         = array( 'auto', 'neural', 'keyword', 'fast' );
	public const TEXT_CHARS    = 2000;
	public const SNIPPET_CHARS = 300;

	/**
	 * HTTP POST override for tests: callable( string $url, array $options ): array.
	 *
	 * @var callable|null
	 */
	public static $http_post = null;

	public function get_id(): string {
		return self::ID;
	}

	public function get_label(): string {
		return 'Exa';
	}

	public function get_config_fields(): array {
		return array(
			'api_key' => array(
				'type'        => 'password',
				'label'       => __( 'Exa API Key', 'data-machine' ),
				'placeholder' => __( 'Enter your Exa API key', 'data-machine' ),
				'required'    => false,
				'description' => __( 'Get your API key from https://dashboard.exa.ai/api-keys', 'data-machine' ),
			),
		);
	}

	public function is_configured( array $config ): bool {
		return '' !== trim( (string) ( $config['api_key'] ?? '' ) );
	}

	public function get_setup_instructions(): string {
		return 'Exa: add an Exa API key (https://dashboard.exa.ai/api-keys) under Data Machine > Agent > Tools > Web Search, or run datamachine/save-tool-config with tool_id "web_search" and config_data {"exa_api_key": "..."}.';
	}

	public function search( array $input, array $config ) {
		$options = (array) ( $input['provider_options'] ?? array() );
		$type    = (string) ( $options['type'] ?? 'auto' );
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return new \WP_Error( 'web_search_invalid_option', 'Invalid Exa search type. Use one of: ' . implode( ', ', self::TYPES ) . '.', array( 'status' => 400 ) );
		}

		$include_text = ! empty( $input['include_text'] );
		$body         = array(
			'query'      => (string) $input['query'],
			'numResults' => (int) $input['num_results'],
			'type'       => $type,
		);
		if ( ! empty( $input['include_domains'] ) ) {
			$body['includeDomains'] = array_values( $input['include_domains'] );
		}
		if ( ! empty( $input['exclude_domains'] ) ) {
			$body['excludeDomains'] = array_values( $input['exclude_domains'] );
		}
		if ( ! empty( $input['start_published_date'] ) ) {
			$body['startPublishedDate'] = (string) $input['start_published_date'];
		}
		if ( $include_text ) {
			$body['contents'] = array( 'text' => array( 'maxCharacters' => self::TEXT_CHARS ) );
		}

		$request = array(
			'timeout' => 30,
			'headers' => array(
				'x-api-key'    => (string) $config['api_key'],
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode( $body ),
			'context' => 'Exa Search',
		);
		$result  = is_callable( self::$http_post )
			? (array) call_user_func( self::$http_post, self::ENDPOINT, $request )
			: HttpClient::post( self::ENDPOINT, $request );

		$data   = json_decode( (string) ( $result['data'] ?? '' ), true );
		$status = isset( $result['status_code'] ) ? (int) $result['status_code'] : null;
		if ( empty( $result['success'] ) || ( null !== $status && ( $status < 200 || $status >= 300 ) ) ) {
			$message = ( is_array( $data ) ? ( $data['error'] ?? $data['message'] ?? null ) : null ) ?? $result['error'] ?? 'unknown error';
			if ( is_array( $message ) ) {
				$message = $message['message'] ?? wp_json_encode( $message );
			}
			$tag  = is_array( $data ) ? ( $data['tag'] ?? null ) : null;
			$code = match ( true ) {
				429 === $status => 'web_search_rate_limited',
				402 === $status, in_array( $tag, array( 'NO_MORE_CREDITS', 'API_KEY_BUDGET_EXCEEDED', 'TEAM_BUDGET_EXCEEDED' ), true ) => 'web_search_quota_exceeded',
				default => 'web_search_failed',
			};
			$transient = null === $status || 408 === $status || ( $status >= 500 && $status < 600 );
			$retryable = 'web_search_rate_limited' === $code || ( 'web_search_failed' === $code && $transient );
			return self::upstream_error( $code, 'Exa Search request failed: ' . (string) $message, $status, $retryable );
		}
		if ( ! is_array( $data ) || ! isset( $data['results'] ) || ! is_array( $data['results'] ) ) {
			return self::upstream_error( 'web_search_failed', 'Exa Search returned an unreadable response.', $status, false );
		}

		$rows = array();
		foreach ( $data['results'] as $item ) {
			$item = (array) $item;
			$text = isset( $item['text'] ) ? (string) $item['text'] : '';
			$row  = array(
				'title'          => (string) ( $item['title'] ?? '' ),
				'url'            => (string) ( $item['url'] ?? '' ),
				'published_date' => (string) ( $item['publishedDate'] ?? '' ),
				'author'         => (string) ( $item['author'] ?? '' ),
				'snippet'        => self::snippet( $text ),
			);
			if ( $include_text && isset( $item['text'] ) ) {
				$row['text'] = $text;
			}
			$rows[] = $row;
		}

		return $rows;
	}

	private static function upstream_error( string $code, string $message, ?int $status, bool $retryable ): \WP_Error {
		return new \WP_Error(
			$code,
			$message,
			array(
				'status'          => 502,
				'upstream_status' => $status,
				'provider'        => self::ID,
				'retryable'       => $retryable,
			)
		);
	}

	/**
	 * Short, whitespace-collapsed excerpt of the result text.
	 *
	 * @param string $text Result text.
	 */
	private static function snippet( string $text ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > self::SNIPPET_CHARS ) {
			return rtrim( mb_substr( $text, 0, self::SNIPPET_CHARS ) ) . '…';
		}
		return $text;
	}
}
