<?php
/**
 * Resolve and render the surface of a chat turn.
 *
 * @package AgentsAPI
 */

defined( 'ABSPATH' ) || exit;

/** Describes where the model is replying, independently of the runtime. */
final class WP_Agent_Turn_Surface {

	/**
	 * Resolve the surface without trusting caller-supplied channel or thread fields.
	 *
	 * @param array<mixed>             $client_context Caller-provided client hints.
	 * @param array<string,mixed>|null $session        Already-authorized session row from the store.
	 * @return array{client:string,channel?:array<string,mixed>,thread_title?:string,label?:string}
	 */
	public static function resolve( array $client_context, ?array $session ): array {
		$client  = self::slug( $client_context['client_name'] ?? null );
		$surface = array( 'client' => '' !== $client ? $client : self::slug( $client_context['source'] ?? null ) );

		$channels = array();
		$channel  = null === $session ? null : \AgentsAPI\AI\Connectors\agents_a2a_task_channel( $session, $channels );
		if ( null !== $channel ) {
			$surface['channel'] = $channel;
			$site_url           = self::one_line( $channels[ \AgentsAPI\AI\agents_api_numeric_to_int( $channel['id'] ) ]['site_url'] ?? null );
			if ( '' !== $site_url ) {
				$surface['channel']['site_url'] = $site_url;
			}
			$title = self::one_line( $session['title'] ?? null );
			if ( '' !== $title ) {
				$surface['thread_title'] = $title;
			}
		} else {
			// The client's own display name; channel sessions keep their server-side connector.
			$label = self::one_line( $client_context['client_label'] ?? null );
			if ( '' !== $label ) {
				$surface['label'] = $label;
			}
		}

		/**
		 * Filter the resolved chat surface before composing model context.
		 *
		 * @param array<mixed> $surface        Surface data. Set `label` to override the client display name.
		 * @param array<mixed> $client_context Caller-provided client hints.
		 */
		$filtered = apply_filters( 'agents_api_turn_surface', $surface, $client_context );
		$surface  = array( 'client' => self::slug( $filtered['client'] ?? null ) );
		if ( is_array( $filtered['channel'] ?? null ) ) {
			$surface['channel'] = \AgentsAPI\AI\agents_api_string_keyed_array( $filtered['channel'] );
		}
		foreach ( array( 'thread_title', 'label' ) as $field ) {
			$value = self::one_line( $filtered[ $field ] ?? null );
			if ( '' !== $value ) {
				$surface[ $field ] = $value;
			}
		}
		return $surface;
	}

	/**
	 * Render the chat registry section, or return an empty string when unknown.
	 *
	 * @param array<mixed> $context Runtime context with optional client hints and trusted session row.
	 */
	public static function render( array $context ): string {
		$surface = self::resolve(
			is_array( $context['client_context'] ?? null ) ? $context['client_context'] : array(),
			is_array( $context['session'] ?? null ) ? \AgentsAPI\AI\agents_api_string_keyed_array( $context['session'] ) : null
		);
		$channel = $surface['channel'] ?? null;
		$client  = $surface['client'];
		if ( null !== $channel ) {
			$connector = self::slug( $channel['connector'] ?? null );
			$client    = '' === $connector ? 'native-channel' : $connector;
		}

		$label = $surface['label'] ?? match ( $client ) {
			'wp-admin' => 'WP Admin',
			'cli'      => 'CLI',
			'rest'     => 'REST',
			'jsonrpc'  => 'JSON-RPC',
			default    => ucwords( str_replace( array( '-', '_' ), ' ', $client ) ),
		};
		if ( '' === $label ) {
			return '';
		}

		$parent = is_array( $channel['parent'] ?? null ) ? $channel['parent'] : array();
		$title  = self::one_line( $surface['thread_title'] ?? null );
		$parts  = array_filter(
			array( self::one_line( $parent['name'] ?? null ), self::one_line( $channel['name'] ?? null ), '' === $title ? '' : 'thread "' . addcslashes( $title, '\\"' ) . '"' ),
			static fn( string $part ): bool => '' !== $part
		);

		$site_url = self::one_line( $channel['site_url'] ?? null );
		return 'You are replying in ' . $label . ( array() === $parts ? '' : ': ' . implode( ' > ', $parts ) ) . '.'
			. ( '' === $site_url ? '' : ' This channel is about ' . $site_url );
	}

	/** @param mixed $value Raw client identifier. */
	private static function slug( mixed $value ): string {
		return is_string( $value ) ? trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $value ) ), '-' ) : '';
	}

	/** @param mixed $value Raw display text. */
	private static function one_line( mixed $value ): string {
		return is_string( $value ) ? trim( (string) preg_replace( '/[\p{C}\s]+/u', ' ', $value ) ) : '';
	}
}
