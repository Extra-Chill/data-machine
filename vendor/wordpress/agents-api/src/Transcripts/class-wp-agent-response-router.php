<?php
/**
 * Pure routing decision for a single conversation message.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

final class WP_Agent_Response_Router {
	/** Agent-triggered hops allowed after each user message. */
	public const DEFAULT_HOP_LIMIT = 3;

	/**
	 * Route only after the caller has authenticated the author, authorized the
	 * conversation, and resolved mention targets. This decision grants no access.
	 *
	 * @param list<array{member:string,policy?:array<string,mixed>}> $members Ordered conversation members and their effective policies.
	 * @param array{author:string,roles?:list<string>,is_owner?:bool,mentions?:list<array{type:string,id:string|int}>,last_addressed?:list<string>,is_command?:bool,is_new_conversation?:bool,hops?:int,hop_limit?:int,allow_self_mention?:bool} $message Trusted author principal (user:<id> or agent:<slug>) and message facts. last_addressed lists agent slugs from the author's last mention. For an agent author, hops counts the agent-triggered hops already taken since the user message.
	 * @param list<string> $authors Attributed principals in transcript order, before the incoming message. The first is the starter.
	 * @param array<string,mixed> $nonmember_policy Resolved defaults for mentioned agents outside the roster, if configured.
	 * @return array{decisions:array<string,array{outcome:string,judge?:true,criteria?:string}>,responders:list<string>,to_add:list<array{member:string,policy:array{respond:string}}>}
	 *         Decisions and responders use agent slugs; additions use member keys and the policy to persist.
	 */
	public static function decide( array $members, array $message, array $authors, array $nonmember_policy = array() ): array {
		$targets = array();
		foreach ( $message['mentions'] ?? array() as $mention ) {
			$member = $mention['type'] . ':' . $mention['id'];
			if ( 'agent' === $mention['type'] && WP_Agent_Response_Policy::is_member( $member ) ) {
				$targets[ $member ] = true;
			}
		}
		$agents = array();
		foreach ( $members as $member ) {
			if ( str_starts_with( $member['member'], 'agent:' ) ) {
				$agents[ $member['member'] ] = $member['policy'] ?? array();
			}
		}
		// Any mention (of a person or an agent) directs the message; agents it doesn't name stay quiet.
		$directed   = array() !== ( $message['mentions'] ?? array() );
		$candidates = $agents + array_fill_keys( array_keys( $targets ), $nonmember_policy );
		$result     = array(
			'decisions'  => array(),
			'responders' => array(),
			'to_add'     => array(),
		);
		$policies   = array();
		foreach ( $candidates as $key => $policy ) {
			$slug                         = substr( $key, strlen( 'agent:' ) );
			$is_member                    = isset( $agents[ $key ] );
			$policies[ $slug ]            = WP_Agent_Response_Policy::with_defaults( $policy );
			$decision                     = self::decide_agent( $key, $policies[ $slug ], $message, $authors, $targets, $is_member, $directed );
			$result['decisions'][ $slug ] = $decision;
			if ( 'respond' === $decision['outcome'] ) {
				$result['responders'][] = $slug;
				if ( ! $is_member ) {
					$result['to_add'][] = array(
						'member' => $key,
						'policy' => array( 'respond' => 'mention' ),
					);
				}
			}
		}
		// A message meant for one agent is never judged. Otherwise judging takes someone else who could answer or be addressed.
		$explicit = $directed || ( $message['is_command'] ?? false );
		$others   = array_filter( $authors, static fn( string $previous ): bool => $previous !== $message['author'] && str_starts_with( $previous, 'user:' ) );
		if ( ! $explicit && ( count( $result['responders'] ) > 1 || array() !== $others ) ) {
			foreach ( $result['responders'] as $slug ) {
				if ( 'judge' === $policies[ $slug ]['continue'] ) {
					$criteria                      = $policies[ $slug ]['criteria'] ?? '';
					$result['decisions'][ $slug ] += array( 'judge' => true ) + ( is_string( $criteria ) && '' !== trim( $criteria ) ? array( 'criteria' => $criteria ) : array() );
				}
			}
		}
		return $result;
	}

	/**
	 * @param string              $key     Candidate agent principal.
	 * @param array<string,mixed> $policy  Effective policy.
	 * @param array{author:string,roles?:list<string>,is_owner?:bool,last_addressed?:list<string>,is_command?:bool,is_new_conversation?:bool,hops?:int,hop_limit?:int,allow_self_mention?:bool} $message Message facts.
	 * @param list<string>        $authors Prior transcript authors.
	 * @param array<string,true>  $targets Mentioned agent principals.
	 * @param bool                $is_member Whether the agent is already in the roster.
	 * @param bool                $directed  Whether the message mentions anyone.
	 * @return array{outcome:string}
	 */
	private static function decide_agent( string $key, array $policy, array $message, array $authors, array $targets, bool $is_member, bool $directed ): array {
		$author    = $message['author'];
		$mentioned = isset( $targets[ $key ] );
		$is_agent  = str_starts_with( $author, 'agent:' );
		$bounced   = $is_agent && ( $message['hops'] ?? 0 ) >= ( $message['hop_limit'] ?? self::DEFAULT_HOP_LIMIT );
		$is_new    = $message['is_new_conversation'] ?? false;
		$command   = $message['is_command'] ?? false;
		$explicit  = $mentioned || $command;

		$addressed = 'addressed' === $policy['continue'];
		$follow_up = $addressed && ! $directed && ! $is_new && $is_member
			&& str_starts_with( $author, 'user:' ) && WP_Agent_Response_Policy::is_member( $author )
			&& in_array( substr( $key, 6 ), $message['last_addressed'] ?? array(), true );

		$ignore    = array( 'outcome' => 'ignore' );
		$respond   = array( 'outcome' => 'respond' );
		$otherwise = ! $is_new && $is_member && 'context' === $policy['other'] ? array( 'outcome' => 'context' ) : $ignore;

		if ( ( $key === $author && ( empty( $message['allow_self_mention'] ) || ! $mentioned ) ) || 'never' === $policy['respond'] || ( $is_agent && 'never' === $policy['agents'] ) || ! self::matches_who( $policy['who'], $message ) ) {
			return $ignore;
		}
		$needs_mention = ! $command && ( $addressed ? ! $follow_up : 'mention' === $policy['respond'] );
		if ( $bounced || ( ! $mentioned && ( ( $is_agent && 'message' !== $policy['agents'] ) || $directed || $needs_mention ) ) ) {
			return $otherwise;
		}
		if ( ! $is_member ) {
			return 'never' !== $policy['join'] ? $respond : $ignore;
		}
		if ( $is_new ) {
			return match ( $policy['start'] ) {
				'message' => $respond,
				'mention' => $explicit ? $respond : $ignore,
				'command' => $command ? $respond : $ignore,
				default   => $ignore,
			};
		}
		$continues = match ( $policy['continue'] ) {
			'eligible', 'judge' => true,
			'starter'           => ( $authors[0] ?? null ) === $author,
			'participants'      => in_array( $author, $authors, true ),
			'mention', 'addressed' => $explicit || $follow_up,
			default            => false,
		};
		return $continues || 'message' === $policy['join'] || ( 'mention' === $policy['join'] && $explicit ) ? $respond : $otherwise;
	}

	/**
	 * @param mixed $who Validated policy selector.
	 * @param array{author:string,roles?:list<string>,is_owner?:bool} $message Trusted author facts.
	 */
	private static function matches_who( mixed $who, array $message ): bool {
		if ( 'everyone' === $who ) {
			return true;
		}
		if ( ! is_array( $who ) ) {
			return false;
		}
		if ( in_array( $message['author'], $who, true ) || ( ! empty( $message['is_owner'] ) && in_array( 'owner', $who, true ) ) ) {
			return true;
		}
		if ( str_starts_with( $message['author'], 'user:' ) ) {
			foreach ( $message['roles'] ?? array() as $role ) {
				if ( in_array( 'role:' . $role, $who, true ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
