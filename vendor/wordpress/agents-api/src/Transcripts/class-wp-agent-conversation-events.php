<?php
/**
 * Post-commit conversation events shared by native and external runtimes.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use AgentsAPI\AI\WP_Agent_Message;
use AgentsAPI\Core\Workspace\WP_Agent_Workspace_Scope;

use function AgentsAPI\AI\Connectors\agents_a2a_task_channel;
use function AgentsAPI\AI\Connectors\agents_chat_mentions;

final class WP_Agent_Conversation_Events {
	private const NOTIFY_ACTION = 'agents_api_conversation_event';
	private const SAVED_ACTION  = 'agents_api_conversation_messages_saved';

	/**
	 * Append a transcript page. Routed ingress defers publication until its
	 * surrounding run-state mutation has also committed.
	 *
	 * @param list<array<string,mixed>> $messages Transcript items.
	 * @param array<string,mixed> $run Trusted run context, if known.
	 * @param (callable(\Closure():void):void)|null $defer Receives publication to run after the outer commit.
	 * @param array{type:string,key:string}|null $owner Expected owner for an authorized session append.
	 * @param callable(list<mixed>):bool|null $record_authors Trusted channel participant write.
	 */
	public static function append( WP_Agent_Conversation_Store $store, string $session_id, array $messages, array $run = array(), ?callable $defer = null, ?array $owner = null, ?callable $record_authors = null ): bool {
		$run_id  = self::nonempty_string( $run['run_id'] ?? null );
		$session = null;
		foreach ( $messages as &$message ) {
			if ( null !== $run_id && WP_Agent_Transcript_Visibility::is_tool_step( $message ) ) {
				$session ??= $store->get_session( $session_id, false ) ?? array();
			}
			$message = WP_Agent_Transcript_Visibility::stamp( $message, $run, $session ?? array() );
			if ( ! array_key_exists( 'attachments', $message ) ) {
				continue;
			}
			$files = WP_Agent_Message::url_attachments( $message['attachments'] );
			unset( $message['attachments'] );
			if ( array() !== $files ) {
				$message['attachments'] = $files;
				if ( null !== $run_id && 'user' === ( $message['role'] ?? null ) ) {
					$message['metadata'] = array( '_agents_chat_run_id' => $run_id ) + ( is_array( $message['metadata'] ?? null ) ? $message['metadata'] : array() );
				}
			}
		}
		unset( $message );

		$listen = self::has_listeners( self::NOTIFY_ACTION );
		if ( $store instanceof WP_Agent_Table_Conversation_Store ) {
			$written = $store->append_messages_with_owner( $session_id, $messages, $owner, $record_authors, $appended, self::user_id( self::metadata( $run )['message_author_user_id'] ?? null ) );
		} elseif ( $store instanceof WP_Agent_Cpt_Conversation_Store ) {
			$written = $store->append_message_page( $session_id, $messages, $appended );
		} else {
			// The public store interface returns only success, not the accepted
			// subset. Exclude already present IDs for third-party stores.
			$before   = $listen || self::has_listeners( self::SAVED_ACTION ) ? $store->get_session( $session_id ) : null;
			$appended = self::unseen( $messages, is_array( $before['messages'] ?? null ) ? $before['messages'] : array() );
			$written  = $store->append_messages( $session_id, $messages );
		}
		if ( $written && ! empty( $appended ) ) {
			$notify = static function () use ( $store, $session_id, $appended, $run, $listen ): void {
				self::messages_saved( $store, $session_id, $appended, $run );
				if ( $listen ) {
					self::messages_appended( $store, $session_id, $appended, $run );
				}
			};
			if ( null !== $defer ) {
				$defer( $notify );
			} else {
				$notify();
			}
		}
		return $written;
	}

	/**
	 * Announce a committed save. append() calls this itself; a path that saves
	 * messages another way calls it once its write has committed.
	 *
	 * @param list<array<string,mixed>> $messages Saved messages only.
	 * @param array<string,mixed> $run Trusted run context, if known.
	 */
	public static function messages_saved( WP_Agent_Conversation_Store $store, string $session_id, array $messages, array $run = array() ): void {
		if ( ! self::has_listeners( self::SAVED_ACTION ) ) {
			return;
		}
		try {
			$agent = self::nonempty_string( self::metadata( $run )['agent'] ?? null )
				?? self::nonempty_string( $store->get_session( $session_id, false )['agent_slug'] ?? null );
			$saved = array();
			foreach ( $messages as $message ) {
				$saved[] = array(
					'id'   => self::nonempty_string( $message['id'] ?? null ),
					'role' => self::nonempty_string( $message['role'] ?? null ),
				);
			}
			/**
			 * Fires once after each successful commit of messages to a conversation.
			 *
			 * Carries no message text; load the conversation to read it. Exceptions
			 * thrown by listeners are swallowed and cannot change the save.
			 *
			 * @param array $event session_id, agent_slug, run_id, and messages (the id and role of each saved message).
			 */
			do_action( 'agents_api_conversation_messages_saved', array(
				'session_id' => $session_id,
				'agent_slug' => $agent,
				'run_id'     => self::nonempty_string( $run['run_id'] ?? null ),
				'messages'   => $saved,
			) );
		} catch ( \Throwable $error ) {
			// The messages are saved, whatever a listener does.
			unset( $error );
		}
	}

	/**
	 * @param list<array<string,mixed>> $messages Incoming page.
	 * @param array<mixed> $before Existing transcript.
	 * @return list<array<string,mixed>>
	 */
	private static function unseen( array $messages, array $before ): array {
		$seen     = array_fill_keys( array_filter( array_column( $before, 'id' ), 'is_string' ), true );
		$appended = array();
		foreach ( $messages as $message ) {
			$id = self::nonempty_string( $message['id'] ?? null );
			if ( null !== $id ) {
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
			}
			$appended[] = $message;
		}
		return $appended;
	}

	/**
	 * @param list<array<string,mixed>> $messages Newly appended items only.
	 * @param array<string,mixed> $run Trusted run context.
	 */
	private static function messages_appended( WP_Agent_Conversation_Store $store, string $session_id, array $messages, array $run ): void {
		$session = $store->get_session( $session_id, false );
		$owner   = self::owner( $session );
		if ( null === $session || null === $owner ) {
			return;
		}
		$readers      = null;
		$run_metadata = self::metadata( $run );
		$principal    = is_array( $run_metadata['principal'] ?? null ) ? $run_metadata['principal'] : array();
		$answered_by  = self::user_id( $run_metadata['reply_to_user_id'] ?? ( WP_Agent_Execution_Principal::AUTH_SOURCE_AGENT_TOKEN === ( $principal['auth_source'] ?? null ) ? null : ( $principal['acting_user_id'] ?? null ) ) );
		$started_at   = strtotime( self::nonempty_string( $run['started_at'] ?? null ) ?? '' );
		foreach ( $messages as $message ) {
			$metadata = self::metadata( $message );
			$agent    = self::nonempty_string( $metadata['agent_slug'] ?? null );
			$author   = null === $agent && empty( $metadata['author_is_bot'] ) ? self::user_id( $metadata['author_id'] ?? $run_metadata['message_author_user_id'] ?? null ) : 0;
			$public   = WP_Agent_Transcript_Visibility::project( array( $message ) );
			$event    = self::envelope( $session_id, $session, $run, $agent, $public[0] );
			if ( 'user' === ( $message['role'] ?? null ) && WP_Agent_Message::TYPE_TOOL_RESULT !== WP_Agent_Message::type( $message ) ) {
				$answered_by = $author;
			}
			if ( null !== $agent && 'assistant' === ( $message['role'] ?? null ) ) {
				$readers ??= self::members( $owner, $session_id );
				/** Filter how many seconds must elapse before the requesting user also receives a reply event. */
				$away       = apply_filters( 'agents_api_conversation_event_away_seconds', 60 );
				$slow       = false !== $started_at && time() - $started_at > max( 0, is_numeric( $away ) ? (float) $away : 60 );
				$recipients = $slow ? $readers : array_diff( $readers, array( $answered_by ) );
				self::publish( 'reply', $event, $session, $owner, $recipients, $author );
			}
			$mentioned = array();
			foreach ( agents_chat_mentions( $metadata['mentions'] ?? null ) as $mention ) {
				if ( 'user' === $mention['type'] ) {
					$mentioned[] = self::user_id( $mention['id'] );
				}
			}
			self::publish( 'mention', $event, $session, $owner, $mentioned, $author );
		}
	}

	/** @param array<string,mixed> $run Committed approval transition. */
	public static function approval_required( array $run, ?WP_Agent_Workspace_Scope $workspace, ?WP_Agent_Conversation_Store $store = null ): void {
		if ( ! self::has_listeners( self::NOTIFY_ACTION ) ) {
			return;
		}
		$id = self::nonempty_string( $run['session_id'] ?? null );
		if ( null === $id || str_starts_with( $id, 'pending:' ) ) {
			return;
		}
		$store     ??= WP_Agent_Conversation_Sessions::get_store();
		$session     = $store?->get_session( $id, false );
		$owner       = self::owner( $session );
		$workspace ??= WP_Agent_Workspace_Scope::from_parts( 'site', agents_conversation_sessions_default_workspace_id() );
		if ( null === $session || null === $owner || ! agents_conversation_sessions_session_matches_workspace( $session, $workspace ) ) {
			return;
		}
		/** Filter the WordPress capability that allows a reader to decide an approval. */
		$capability = self::nonempty_string( apply_filters( 'agents_api_approval_capability', 'manage_options' ) );
		$recipients = 'user' === $owner['type'] ? array( self::user_id( $owner['key'] ) ) : array();
		if ( null !== $capability && function_exists( 'get_users' ) ) {
			foreach ( get_users( array( 'fields' => 'ID' ) ) as $candidate ) {
				$user_id = self::user_id( $candidate );
				if ( $user_id > 0 && user_can( $user_id, $capability ) ) {
					$recipients[] = $user_id;
				}
			}
		}
		$agent = self::nonempty_string( self::metadata( $run )['agent'] ?? null ) ?? self::nonempty_string( $session['agent_slug'] ?? null );
		self::publish( 'approval', self::envelope( $id, $session, $run, $agent ), $session, $owner, $recipients );
	}

	/**
	 * @param array{type:string,key:string} $owner Canonical owner.
	 * @return list<int>
	 */
	private static function members( array $owner, string $session_id ): array {
		$users = 'user' === $owner['type'] ? array( self::user_id( $owner['key'] ) ) : array();
		if ( WP_Agent_Conversation_Member_Store::enabled() ) {
			$store = new WP_Agent_Conversation_Member_Store();
			if ( $store->maybe_install_schema() ) {
				foreach ( $store->member_ids( WP_Agent_Conversation_Member_Store::scopes( $owner, $session_id ) ) as $member ) {
					if ( str_starts_with( $member, 'user:' ) ) {
						$users[] = self::user_id( substr( $member, 5 ) );
					}
				}
			}
		}
		return $users;
	}

	/**
	 * @param array<string,mixed> $event Event fields before recipient resolution.
	 * @param array<string,mixed> $session Current session row.
	 * @param array{type:string,key:string} $owner Canonical owner.
	 * @param array<int,int> $candidates Potential recipient IDs.
	 */
	private static function publish( string $type, array $event, array $session, array $owner, array $candidates, int $author = 0 ): void {
		$recipients = array();
		foreach ( array_unique( $candidates ) as $id ) {
			if ( $id <= 0 || ! user_can( $id, 'read' ) ) {
				continue;
			}
			$principal = WP_Agent_Execution_Principal::user_session( $id, '__wordpress_user__' );
			if ( agents_conversation_session_owner_allowed( $principal, $owner, 'read', $session ) ) {
				$recipients[] = $id;
			}
		}
		if ( array() === $recipients || array( $author ) === $recipients ) {
			return;
		}
		sort( $recipients, SORT_NUMERIC );
		/**
		 * Fires after a committed conversation append or approval status transition.
		 * Delivery and notification preferences belong to listeners.
		 *
		 * @param string $type  Event kind: reply, mention, or approval.
		 * @param array  $event Event envelope, including read-authorized WordPress user IDs.
		 */
		do_action( 'agents_api_conversation_event', $type, $event + array(
			'type'       => $type,
			'recipients' => $recipients,
		) );
	}

	/**
	 * @param array<string,mixed> $session Current session row.
	 * @param array<string,mixed> $run Trusted run context.
	 * @param array<mixed> $message Appended message, if applicable.
	 * @return array<string,mixed>
	 */
	private static function envelope( string $id, array $session, array $run, ?string $agent, array $message = array() ): array {
		$channels = array();
		return array(
			'session_id' => $id,
			'channel'    => agents_a2a_task_channel( $session, $channels ),
			'agent_slug' => $agent,
			'message_id' => self::nonempty_string( $message['id'] ?? null ),
			'run_id'     => self::nonempty_string( $run['run_id'] ?? null ),
			'preview'    => self::preview( $message['content'] ?? '' ),
		);
	}

	public static function preview( mixed $content, int $length = 140 ): string {
		if ( is_array( $content ) ) {
			$text = array();
			foreach ( $content as $part ) {
				if ( is_string( $part ) ) {
					$text[] = $part;
				} elseif ( is_array( $part ) && 'text' === ( $part['type'] ?? null ) ) {
					$value = $part['text'] ?? $part['content'] ?? null;
					if ( is_string( $value ) ) {
						$text[] = $value;
					}
				}
			}
			$content = implode( ' ', $text );
		}
		$plain = is_string( $content ) ? trim( wp_strip_all_tags( html_entity_decode( $content, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), true ) ) : '';
		return wp_html_excerpt( $plain, $length );
	}

	/**
	 * @param array<string,mixed>|null $session Current session row.
	 * @return array{type:string,key:string}|null
	 */
	private static function owner( ?array $session ): ?array {
		if ( null === $session ) {
			return null;
		}
		$owner = agents_conversation_sessions_row_owner( $session );
		$user  = self::user_id( $session['user_id'] ?? null );
		return $owner ?? ( $user > 0 ? array(
			'type' => 'user',
			'key'  => (string) $user,
		) : null );
	}

	/**
	 * @param array<string,mixed> $value Run or message.
	 * @return array<mixed>
	 */
	private static function metadata( array $value ): array {
		return is_array( $value['metadata'] ?? null ) ? $value['metadata'] : array();
	}

	private static function user_id( mixed $value ): int {
		return is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) && (string) (int) $value === $value ) ? max( 0, (int) $value ) : 0;
	}

	private static function nonempty_string( mixed $value ): ?string {
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	private static function has_listeners( string $action ): bool {
		return function_exists( 'has_action' ) && has_action( $action );
	}
}
