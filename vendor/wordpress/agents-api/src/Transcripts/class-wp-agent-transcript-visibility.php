<?php
/**
 * Tool step disclosure for conversation transcript readers.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\AI\WP_Agent_Message;

defined( 'ABSPATH' ) || exit;

final class WP_Agent_Transcript_Visibility {
	private const REQUESTER = '_agents_tool_requester';
	private const RUN       = '_agents_tool_run';

	/** @param array<mixed> $message Stored message. */
	public static function is_tool_step( array $message ): bool {
		$metadata = is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
		return ( 'tool' === ( $message['role'] ?? null ) && ! in_array( $message['type'] ?? null, array( WP_Agent_Message::TYPE_INPUT_REQUIRED, WP_Agent_Message::TYPE_APPROVAL_REQUIRED ), true ) )
			|| in_array( $message['type'] ?? null, array( WP_Agent_Message::TYPE_TOOL_CALL, WP_Agent_Message::TYPE_TOOL_RESULT ), true )
			|| in_array( $metadata['type'] ?? null, array( WP_Agent_Message::TYPE_TOOL_CALL, WP_Agent_Message::TYPE_TOOL_RESULT ), true );
	}

	/**
	 * Resolve the requester from the original server-side run record. A run
	 * without a human requester can belong to a WordPress user (an automation owner).
	 *
	 * @param array<string,mixed> $run Stored run.
	 * @param array<mixed> $session Stored session, used for an owner-backed automation.
	 */
	public static function requester( array $run, array $session ): int {
		$metadata  = is_array( $run['metadata'] ?? null ) ? $run['metadata'] : array();
		$principal = is_array( $metadata['principal'] ?? null ) ? $metadata['principal'] : array();
		$user      = $principal['acting_user_id'] ?? 0;
		if ( ! empty( $metadata['_untrusted_tool_requester'] ) ) {
			return 0;
		}
		if ( is_int( $user ) && $user > 0 ) {
			return $user;
		}
		$source = $principal['auth_source'] ?? null;
		$mode   = $session['context'] ?? null;
		if ( ! in_array( $source, array( WP_Agent_Execution_Principal::AUTH_SOURCE_SYSTEM, WP_Agent_Execution_Principal::AUTH_SOURCE_RUNTIME ), true ) && ( ! is_string( $mode ) || in_array( $mode, array( '', 'chat', 'interactive', 'rest' ), true ) ) ) {
			return 0;
		}
		$owner = $session['owner_key'] ?? null;
		return 'user' === ( $session['owner_type'] ?? null ) && is_string( $owner ) && ctype_digit( $owner ) ? (int) $owner : 0;
	}

	/**
	 * Overwrite provenance at the write boundary, including for unclaimed writes.
	 *
	 * @param array<string,mixed> $message Incoming message.
	 * @param array<string,mixed> $run Trusted run, if any.
	 * @param array<mixed> $session Stored session.
	 * @return array<string,mixed>
	 */
	public static function stamp( array $message, array $run, array $session ): array {
		$metadata = is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
		unset( $metadata[ self::REQUESTER ], $metadata[ self::RUN ], $metadata['details_withheld'] );
		if ( self::is_tool_step( $message ) && is_string( $run['run_id'] ?? null ) && '' !== $run['run_id'] ) {
			$metadata[ self::REQUESTER ] = self::requester( $run, $session );
			$metadata[ self::RUN ]       = $run['run_id'];
		}
		if ( array() !== $metadata || isset( $message['metadata'] ) ) {
			$message['metadata'] = $metadata;
		}
		return $message;
	}

	/** Model calls must not inherit ambient user access. */
	private static function model_requester(): ?int {
		if ( null === WP_Agent_Ability_Dispatcher::current_model_call() ) {
			return null;
		}
		$binding = WP_Agent_Ability_Dispatcher::current_chat_claim();
		$claim   = null === $binding ? null : WP_Agent_Chat_Run_Control::transcript_read_claim( WP_Agent_Ability_Dispatcher::current_session_id(), $binding['run_id'], $binding['token'], $binding['workspace'] );
		return null === $claim ? 0 : self::requester( $claim, array() );
	}

	/** @param array<mixed> $message Projected message. */
	public static function details_withheld( array $message ): bool {
		return is_array( $message['metadata'] ?? null ) && true === ( $message['metadata']['details_withheld'] ?? null );
	}

	/**
	 * The disclosure rule, applied only after conversation access is established.
	 * An explicit requester is for agent turns; it never inherits ambient admin
	 * privileges. The own-run override requires a server-verified claim upstream.
	 *
	 * @template TKey of array-key
	 * @template TItem
	 * @param array<TKey,TItem> $messages Stored transcript or page, in transcript order.
	 * @return array<TKey,TItem|array<mixed>>
	 */
	public static function project( array $messages, ?WP_Agent_Execution_Principal $viewer = null, ?int $requester = null, ?string $claimed_run = null ): array {
		$requester ??= null === $viewer ? null : self::model_requester();
		$user        = $requester ?? ( null !== $viewer && function_exists( 'user_can' ) && WP_Agent_Channel_Owner_Access::is_site_user( $viewer ) ? $viewer->acting_user_id : 0 );
		$admin       = null === $requester && $user > 0 && function_exists( 'user_can' ) && user_can( $user, 'manage_options' );
		foreach ( $messages as &$message ) {
			if ( ! is_array( $message ) ) {
				continue;
			}
			$metadata = is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array();
			$allowed  = $admin || ( $user > 0 && ( $metadata[ self::REQUESTER ] ?? null ) === $user ) || ( null !== $claimed_run && ( $metadata[ self::RUN ] ?? null ) === $claimed_run );
			unset( $metadata[ self::REQUESTER ], $metadata[ self::RUN ] );
			if ( self::is_tool_step( $message ) && ! $allowed ) {
				$payload = is_array( $message['payload'] ?? null ) ? $message['payload'] : ( is_array( $message['data'] ?? null ) ? $message['data'] : array() );
				$public  = array();
				foreach ( array( 'tool_name', 'tool_call_id', 'label', 'turn', 'success' ) as $field ) {
					$value = $payload[ $field ] ?? $metadata[ $field ] ?? null;
					if ( ( 'success' === $field && is_bool( $value ) ) || ( 'turn' === $field && is_int( $value ) ) || ( in_array( $field, array( 'tool_name', 'tool_call_id', 'label' ), true ) && is_string( $value ) ) ) {
						$public[ $field ] = $value;
					}
				}
				if ( ! isset( $public['success'] ) && ( WP_Agent_Message::TYPE_TOOL_RESULT === ( $message['type'] ?? $metadata['type'] ?? null ) || 'tool' === ( $message['role'] ?? null ) ) && ( isset( $payload['error'] ) || isset( $metadata['error'] ) ) ) {
					$public['success'] = false;
				}
				$message = array_intersect_key( $message, array_flip( array( 'id', 'schema', 'version', 'role', 'type', 'created_at', 'updated_at', 'thread' ) ) ) + array(
					'type'     => ( WP_Agent_Message::TYPE_TOOL_CALL === ( $metadata['type'] ?? null ) ? WP_Agent_Message::TYPE_TOOL_CALL : WP_Agent_Message::TYPE_TOOL_RESULT ),
					'payload'  => $public,
					'metadata' => array_intersect_key( $metadata, array_flip( array( 'agent_slug', 'tool_call_id', '_agents_chat_run_id' ) ) ) + array( 'details_withheld' => true ),
				);
			} elseif ( isset( $message['metadata'] ) ) {
				$message['metadata'] = $metadata;
			}
		}
		return $messages;
	}
}
