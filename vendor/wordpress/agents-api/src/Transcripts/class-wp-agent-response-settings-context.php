<?php
/**
 * Response settings guidance for chat turns composed by WP-CLI.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Core\Database\Chat;

final class WP_Agent_Response_Settings_Context {
	/** @param array<mixed> $context Runtime context with an already-authorized session. */
	public static function render( array $context ): string {
		if ( true !== ( $context['from_cli'] ?? false ) || ! WP_Agent_Conversation_Member_Store::enabled() || ! is_array( $context['session'] ?? null ) ) {
			return '';
		}
		$session = $context['session'];
		$id      = $session['session_id'] ?? null;
		$user_id = get_current_user_id();
		$slug    = $context['agent_slug'] ?? '';
		$slug    = '' === $slug ? ( $session['agent_slug'] ?? null ) : $slug;
		if ( $user_id <= 0 || ! is_string( $id ) || 1 !== preg_match( '/\A[a-zA-Z0-9_.:-]{1,191}\z/', $id ) || ! is_string( $slug ) ) {
			return '';
		}
		$member = 'agent:' . $slug;
		if ( ! WP_Agent_Response_Policy::is_member( $member ) || null === wp_get_agent( $slug ) ) {
			return '';
		}
		$scope = agents_member_scope(
			array(
				'scope' => array(
					'type' => 'session',
					'id'   => $id,
				),
			),
			true
		);
		if ( is_wp_error( $scope ) || ! empty( $scope['direct'] ) ) {
			return '';
		}
		$owner   = $scope['owner'];
		$channel = WP_Agent_Channel_Owner_Access::OWNER_TYPE === $owner['type'] ? WP_Agent_Channel_Owner_Access::store()?->get_channel( (int) $owner['key'] ) : null;
		// These main conversations don't route replies using their own member settings.
		if ( ( $channel['main_session_id'] ?? null ) === $id && in_array( $channel['effective_threads'] ?? null, array( 'per-message', 'existing-only' ), true ) ) {
			return '';
		}

		$store = new WP_Agent_Conversation_Member_Store();
		if ( ! $store->maybe_install_schema() ) {
			return '';
		}
		$roster_scope = null;
		$roster       = $store->resolve( agents_member_context_scopes( $scope ), agents_conversation_sessions_string_value( $session['agent_slug'] ?? '' ), $roster_scope );
		if ( null === $roster ) {
			return '';
		}
		$policies = array_column( $roster, 'policy', 'member' );
		$policy   = $policies[ $member ] ?? WP_Agent_Response_Policy::with_defaults( ( null === $roster_scope ? array( 'respond' => 'always' ) : array() ) + WP_Agent_Conversation_Member_Store::site_policy() );
		$answers  = wp_json_encode( array_intersect_key( $policy + array( 'criteria' => '' ), array_flip( array( 'respond', 'start', 'continue', 'criteria' ) ) ) );
		if ( false === $answers ) {
			return '';
		}

		$prefix        = "wp --user=$user_id agents members";
		$example       = ' --member=' . $member . ' --policy=\'{"respond":"mention","start":"mention","continue":"eligible","criteria":""}\'';
		$lines         = array(
			"Response settings for $member here: $answers",
			"Only when the person asks, change this thread's settings with: $prefix update --session=$id$example",
		);
		$channel_scope = array(
			'type' => 'channel',
			'id'   => $owner['key'],
		);
		if ( '' === ( $channel['connector'] ?? null ) && WP_Agent_Conversation_Member_Store::valid_scope( 'channel', $owner['key'] ) && agents_member_write_permission( array( 'scope' => $channel_scope ) ) ) {
			$lines[] = "For the whole channel: $prefix update --channel={$owner['key']}$example";
		}
		if ( agents_member_write_permission( array( 'scope' => array( 'type' => 'site' ) ) ) ) {
			$lines[] = "Only when the person asks for a site default wherever this agent is already a member: $prefix update --site$example";
			$lines[] = "To clear that default: $prefix update --site --member=$member --remove";
		}
		$lines[] = 'Conversation, thread, and channel overrides win field by field over the site default. Site defaults never add members or change how the starter or a direct chat answers.';
		$lines[] = 'For a conversation or channel, first use `list` with only the scope option. `policy_source` shows where each field comes from. Setting replaces overrides: keep any local `overrides` for who, join, other, and agents in the new JSON. To clear channel overrides without removing the member, set `--policy=\'{}\'`.';
		$lines[] = 'A site update replaces the agent’s entire site default. To see it first, use `list --site`.';
		$lines[] = 'Answer everything: {"respond":"always","start":"message","continue":"eligible","criteria":""}';
		$lines[] = 'Only when mentioned: {"respond":"mention","start":"mention","continue":"eligible","criteria":""}';
		$lines[] = 'Answer mentions and follow-ups: {"respond":"mention","start":"mention","continue":"addressed","criteria":""}. Each person can keep talking to the agents they last mentioned in this conversation without naming them again. Mentioning only a person ends that; a new conversation or thread needs a mention.';
		$lines[] = 'Only some messages: {"respond":"always","start":"message","continue":"judge","criteria":"<which messages>"}';
		$lines[] = 'Never: {"respond":"never"}';
		$lines[] = 'Shell-quote the policy JSON as one argument, then tell the person what changed.';
		return implode( "\n", $lines );
	}
}
