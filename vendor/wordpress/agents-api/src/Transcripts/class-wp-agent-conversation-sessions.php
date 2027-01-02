<?php
/**
 * Host-store discovery for generic conversation sessions.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;
use function AgentsAPI\AI\Connectors\agents_chat_mentions;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the host-provided conversation transcript/session store.
 */
final class WP_Agent_Conversation_Sessions {

	/**
	 * Resolve the host-provided conversation store.
	 *
	 * Host plugins can pass a store directly in `$context['conversation_store']`
	 * or provide one through the `wp_agent_conversation_store` filter.
	 *
	 * @param array<string,mixed> $context Host-owned request context.
	 * @return WP_Agent_Conversation_Store|null
	 */
	public static function get_store( array $context = array() ): ?WP_Agent_Conversation_Store {
		if ( isset( $context['conversation_store'] ) && $context['conversation_store'] instanceof WP_Agent_Conversation_Store ) {
			return $context['conversation_store'];
		}

		$store = function_exists( 'apply_filters' ) ? apply_filters( 'wp_agent_conversation_store', null, $context ) : null;
		return $store instanceof WP_Agent_Conversation_Store ? $store : null;
	}

	/**
	 * Resolve a session only when its canonical store proves workspace ownership.
	 *
	 * @param array{type:string,key:string} $owner Canonical conversation owner.
	 * @return array<string,mixed>|null Session row, or null when absent/not owned.
	 */
	public static function get_owned_session( WP_Agent_Conversation_Store $store, string $session_id, WP_Agent_Workspace_Scope $workspace, array $owner ): ?array {
		if ( $store instanceof WP_Agent_Principal_Conversation_Session_Reader ) {
			return $store->get_session_for_owner( $workspace, $owner, $session_id );
		}

		$session = $store->get_session( $session_id );
		if ( ! is_array( $session ) || ! self::session_matches_workspace( $session, $workspace ) || ! self::session_matches_owner( $session, $owner ) ) {
			return null;
		}

		return $session;
	}

	/**
	 * Check explicit user membership without giving agent tokens their user's access.
	 * Membership counts only while the person can read this site.
	 *
	 * @param array{type:string,key:string} $owner Canonical owner.
	 */
	public static function has_user_member( WP_Agent_Execution_Principal $principal, array $owner, string $session_id = '' ): bool {
		if ( ! WP_Agent_Channel_Owner_Access::is_site_user( $principal ) || ! WP_Agent_Conversation_Member_Store::enabled() ) {
			return false;
		}
		$store = new WP_Agent_Conversation_Member_Store();
		if ( ! $store->maybe_install_schema() ) {
			return false;
		}
		$members = $store->resolve( WP_Agent_Conversation_Member_Store::scopes( $owner, $session_id ) );
		return in_array( 'user:' . $principal->acting_user_id, array_column( $members ?? array(), 'member' ), true );
	}

	/**
	 * Resolve the canonical owner of an existing session accessible to this user as a member.
	 *
	 * @return array{type:string,key:string}|null
	 */
	public static function member_session_owner( WP_Agent_Conversation_Store $store, string $session_id, WP_Agent_Workspace_Scope $workspace, WP_Agent_Execution_Principal $principal ): ?array {
		if ( ! WP_Agent_Conversation_Member_Store::enabled() ) {
			return null;
		}
		$session = $store->get_session( $session_id, false );
		if ( ! is_array( $session ) || ( $session['session_id'] ?? null ) !== $session_id || ! self::session_matches_workspace( $session, $workspace ) ) {
			return null;
		}
		$owner = agents_conversation_sessions_row_owner( $session );
		if ( null === $owner || ! in_array( $owner['type'], array( 'user', WP_Agent_Channel_Owner_Access::OWNER_TYPE ), true ) ) {
			return null;
		}
		return agents_conversation_session_owner_allowed( $principal, $owner, 'append', $session ) ? $owner : null;
	}

	/** @param array<string,mixed> $session */
	private static function session_matches_workspace( array $session, WP_Agent_Workspace_Scope $workspace ): bool {
		return self::string_value( $session['workspace_type'] ?? null ) === $workspace->workspace_type
			&& self::string_value( $session['workspace_id'] ?? null ) === $workspace->workspace_id;
	}

	/**
	 * @param array<string,mixed>           $session Session row.
	 * @param array{type:string,key:string} $owner   Canonical conversation owner.
	 */
	private static function session_matches_owner( array $session, array $owner ): bool {
		$owner_type = $session['owner_type'] ?? $session['principal_owner_type'] ?? null;
		$owner_key  = $session['owner_key'] ?? $session['principal_owner_key'] ?? null;
		if ( null !== $owner_type || null !== $owner_key ) {
			return self::string_value( $owner_type ) === $owner['type'] && self::string_value( $owner_key ) === $owner['key'];
		}

		$user_id = $session['user_id'] ?? 0;
		return 'user' === $owner['type'] && is_scalar( $user_id ) && (int) $user_id === (int) $owner['key'];
	}

	/**
	 * Return the starting agent and distinct agents attributed in a loaded transcript.
	 *
	 * @param array<string,mixed> $session Session with its messages included.
	 * @return list<string>
	 */
	public static function participating_agents( array $session ): array {
		$starter = self::string_value( $session['agent_slug'] ?? '' );
		$slugs   = '' === $starter ? array() : array( $starter );
		foreach ( is_array( $session['messages'] ?? null ) ? $session['messages'] : array() as $message ) {
			$slug = is_array( $message ) && is_array( $message['metadata'] ?? null ) ? $message['metadata']['agent_slug'] ?? null : null;
			if ( is_string( $slug ) && '' !== $slug && ! in_array( $slug, $slugs, true ) ) {
				$slugs[] = $slug;
			}
		}
		return $slugs;
	}

	/** Flatten message content to a single line for use in a session title. */
	public static function title_source_text( mixed $content ): string {
		if ( is_array( $content ) ) {
			$parts = array();
			foreach ( $content as $part ) {
				$text = is_array( $part ) ? ( $part['text'] ?? null ) : $part;
				if ( is_string( $text ) ) {
					$parts[] = $text;
				}
			}
			$content = implode( ' ', $parts );
		}
		return trim( preg_replace( '/\s+/u', ' ', self::string_value( $content ) ) ?? '' );
	}

	/** Name a thread after its source text, without the names it opens with to address someone. */
	public static function message_thread_title( mixed $content, mixed $metadata ): string {
		$text  = self::title_source_text( $content );
		$names = array();
		foreach ( agents_chat_mentions( is_array( $metadata ) ? $metadata['mentions'] ?? null : null ) as $mention ) {
			$name = self::title_source_text( agents_member_name( $mention['type'] . ':' . $mention['id'] ) );
			if ( '' !== $name ) {
				$names[] = preg_quote( $name, '/' );
			}
			if ( 'agent' === $mention['type'] ) {
				$names[] = preg_quote( $mention['id'], '/' );
			}
		}
		if ( array() !== $names ) {
			// The longest name first, so "@Sam Lee" isn't cut to "Lee".
			usort( $names, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
			$rest = preg_replace( '/^(?:@(?:' . implode( '|', $names ) . ')(?![\p{L}\p{N}_-])[\s,:]*)+/iu', '', $text ) ?? '';
			$text = '' === $rest ? $text : $rest;
		}
		if ( mb_strlen( $text, 'UTF-8' ) <= 80 ) {
			return $text;
		}
		// Leave room for the ellipsis. Cut inside a word only if no word fits.
		$prefix = mb_substr( $text, 0, 79, 'UTF-8' );
		if ( ' ' !== mb_substr( $text, 79, 1, 'UTF-8' ) ) {
			$space = strrpos( $prefix, ' ' );
			if ( false !== $space ) {
				$prefix = substr( $prefix, 0, $space );
			}
		}
		return rtrim( $prefix ) . '…';
	}

	private static function string_value( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
