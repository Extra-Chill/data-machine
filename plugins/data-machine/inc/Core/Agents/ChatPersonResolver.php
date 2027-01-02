<?php
/**
 * Chat person resolver.
 *
 * Resolves a chat actor (platform + external actor ID) to a WordPress person
 * for a given agent: who they are, whether they may talk to the agent, which
 * role they hold, and the memory sections that should be injected for them.
 *
 * Fails closed: unlinked actors, unknown agents and unauthorized users all
 * resolve to `allowed: false` with no sections.
 *
 * Agent context without a speaker: a non-turn event with no actor (for
 * example a session started by a scheduler or the system rather than a
 * person) resolves to `allowed: false`, `reason: no_actor` and the
 * agent-layer sections (shared, agent, network). No speaker is admitted and
 * personal layers are never read. A turn event always needs a linked,
 * authorized actor.
 *
 * @package DataMachine\Core\Agents
 */

namespace DataMachine\Core\Agents;

use DataMachine\Core\Database\Agents\AgentAccess;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\FilesRepository\AgentMemory;
use DataMachine\Engine\AI\MemoryFileRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves chat actors to WordPress users, roles and memory sections.
 */
class ChatPersonResolver {

	/**
	 * Event that carries the speaker's personal (user/principal) layers.
	 */
	const EVENT_TURN = 'turn';

	/**
	 * Denial reason when the request carries no actor.
	 */
	const REASON_NO_ACTOR = 'no_actor';

	/**
	 * Name of the synthetic section stating the current speaker.
	 */
	const CURRENT_USER_SECTION = 'wordpress-current-user';

	/**
	 * Per-file size cap in bytes.
	 */
	const MAX_FILE_BYTES = 65536;

	/**
	 * Total size cap in bytes across memory sections.
	 */
	const MAX_TOTAL_BYTES = 131072;

	/**
	 * Maximum number of memory sections.
	 */
	const MAX_SECTIONS = 50;

	/**
	 * Layers that are not tied to a person; injected on non-turn events.
	 */
	const AGENT_LAYERS = array(
		MemoryFileRegistry::LAYER_SHARED,
		MemoryFileRegistry::LAYER_AGENT,
		MemoryFileRegistry::LAYER_NETWORK,
	);

	/**
	 * Layers owned by the speaker; injected on turn events only.
	 */
	const PERSON_LAYERS = array(
		MemoryFileRegistry::LAYER_USER,
		MemoryFileRegistry::LAYER_PRINCIPAL,
	);

	/**
	 * Resolve a chat actor for an agent.
	 *
	 * @param string $agent_slug Agent slug.
	 * @param string $platform   Chat platform name (data, not interpreted).
	 * @param string $actor_id   External actor ID on that platform. Empty when the
	 *                           event has no speaker.
	 * @param string $event      Event name; 'turn' selects the speaker's personal layers.
	 * @return array{allowed: bool, user_id: int, role: string, sections: array, reason: string}|\WP_Error
	 */
	public function resolve( string $agent_slug, string $platform, string $actor_id, string $event = '' ): array|\WP_Error {
		$is_turn = self::EVENT_TURN === $event;

		if ( '' === trim( $actor_id ) ) {
			return $is_turn ? self::denied( 0, self::REASON_NO_ACTOR ) : $this->resolve_agent_context( $agent_slug );
		}

		$access = $this->resolve_access( $agent_slug, $platform, $actor_id );
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		if ( null === $access['identity'] ) {
			return self::denied( $access['user_id'], $access['reason'] );
		}

		$identity = $access['identity'];
		$user_id  = $access['user_id'];
		$role     = $access['role'];

		$sections = $this->build_sections( $identity, $user_id, $is_turn );

		if ( $is_turn ) {
			array_unshift(
				$sections,
				array(
					'name'     => self::CURRENT_USER_SECTION,
					'layer'    => 'runtime',
					'priority' => 0,
					'content'  => self::current_speaker_line( $user_id ),
				)
			);
		}

		return array(
			'allowed'  => true,
			'user_id'  => $user_id,
			'role'     => $role,
			'sections' => $sections,
			'reason'   => '',
		);
	}

	/**
	 * Resolve who a chat actor is and which role they hold on an agent,
	 * without reading any memory.
	 *
	 * @param string $agent_slug Agent slug.
	 * @param string $platform   Chat platform name (data, not interpreted).
	 * @param string $actor_id   External actor ID on that platform.
	 * @return array{identity: ?AgentIdentity, user_id: int, role: string, reason: string}|\WP_Error `identity` is null when access is denied.
	 */
	public function resolve_access( string $agent_slug, string $platform, string $actor_id ): array|\WP_Error {
		$result = array(
			'identity' => null,
			'user_id'  => 0,
			'role'     => '',
			'reason'   => '',
		);

		if ( '' === trim( $actor_id ) ) {
			$result['reason'] = self::REASON_NO_ACTOR;
			return $result;
		}

		$user_id = ChatIdentityLinks::resolve_user_id( $platform, $actor_id );
		if ( is_wp_error( $user_id ) ) {
			return self::lookup_failed();
		}
		if ( $user_id <= 0 ) {
			$result['reason'] = 'actor_not_linked';
			return $result;
		}
		$result['user_id'] = $user_id;

		$identity = $this->lookup_agent( $agent_slug );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		if ( null === $identity ) {
			$result['reason'] = 'agent_not_found';
			return $result;
		}

		$role = $this->resolve_role( $identity, $user_id );
		if ( is_wp_error( $role ) ) {
			return $role;
		}
		if ( null === $role ) {
			$result['reason'] = 'access_denied';
			return $result;
		}

		$result['identity'] = $identity;
		$result['role']     = $role;

		return $result;
	}

	/**
	 * Resolve agent-layer context for a non-turn event that has no speaker.
	 *
	 * Nobody is admitted (`allowed` stays false and `role` empty); only the
	 * agent-layer sections are returned, read as the agent owner. Personal
	 * layers are never read on this path.
	 *
	 * @param string $agent_slug Agent slug.
	 * @return array{allowed: bool, user_id: int, role: string, sections: array, reason: string}|\WP_Error
	 */
	private function resolve_agent_context( string $agent_slug ): array|\WP_Error {
		$identity = $this->lookup_agent( $agent_slug );
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		if ( null === $identity ) {
			return self::denied( 0, 'agent_not_found' );
		}

		$result             = self::denied( 0, self::REASON_NO_ACTOR );
		$result['sections'] = $this->build_sections( $identity, 0, false );

		return $result;
	}

	/** Resolve an agent without collapsing a failed read into a missing agent. */
	private function lookup_agent( string $agent_slug ): AgentIdentity|\WP_Error|null {
		$agents = new Agents();
		if ( is_numeric( $agent_slug ) ) {
			$row = $agents->read_agent( (int) $agent_slug );
		} else {
			$slug = AgentIdentityResolver::normalize_agent_slug( $agent_slug );
			$row  = '' === $slug ? null : $agents->read_by_slug( $slug );
		}

		if ( false === $row ) {
			return self::lookup_failed();
		}

		try {
			return null === $row ? null : AgentIdentity::from_row( $row );
		} catch ( \InvalidArgumentException $e ) {
			return null;
		}
	}

	private static function lookup_failed(): \WP_Error {
		return new \WP_Error( 'chat_person_lookup_failed', 'Could not verify chat actor access. Try again later.', array( 'status' => 503 ) );
	}

	/**
	 * Resolve the role a user holds on an agent.
	 *
	 * Allowed when the user owns the agent, has manage_options, or holds an
	 * AgentAccess grant at 'viewer' or above; the result is then filtered through
	 * `datamachine_can_access_agent`. Owner and manage_options resolve to admin.
	 *
	 * @param AgentIdentity $identity Agent identity.
	 * @param int           $user_id  WordPress user ID.
	 * @return string|\WP_Error|null Role (admin|operator|viewer), null when denied, or an error on read failure.
	 */
	private function resolve_role( AgentIdentity $identity, int $user_id ): string|\WP_Error|null {
		$is_admin = $user_id === $identity->owner_id || user_can( $user_id, 'manage_options' );

		$grant = ( new AgentAccess() )->read_access( (string) $identity->agent_id, $user_id );
		if ( false === $grant ) {
			return self::lookup_failed();
		}

		$has_grant  = $grant instanceof \WP_Agent_Access_Grant && $grant->role_meets( 'viewer' );
		$can_access = $is_admin || $has_grant;

		/** This filter is documented in inc/Abilities/PermissionHelper.php */
		$can_access = (bool) apply_filters( 'datamachine_can_access_agent', $can_access, $identity->agent_id, $user_id, 'viewer' );
		if ( ! $can_access ) {
			return null;
		}

		if ( $is_admin ) {
			return \WP_Agent_Access_Grant::ROLE_ADMIN;
		}

		return $has_grant ? $grant->role : \WP_Agent_Access_Grant::ROLE_VIEWER;
	}

	/**
	 * Build capped memory sections.
	 *
	 * Uses explicit layers on every AgentMemory so a missing user never falls
	 * back to the default (owner) user. Sections whose registry entry declares
	 * a `convention_path` (e.g. AGENTS.md) carry it, so a runtime that already
	 * loads that file from disk can skip the duplicate.
	 *
	 * @param AgentIdentity $identity Agent identity.
	 * @param int           $user_id  Speaker user ID.
	 * @param bool          $is_turn  Whether to build the speaker's personal layers.
	 * @return array<int, array{name: string, layer: string, priority: int, content: string, convention_path?: string}>
	 */
	private function build_sections( AgentIdentity $identity, int $user_id, bool $is_turn ): array {
		$layers = $is_turn ? self::PERSON_LAYERS : self::AGENT_LAYERS;

		$files = MemoryFileRegistry::get_for_modes(
			array( MemoryFileRegistry::MODE_ALL ),
			array(
				MemoryFileRegistry::INJECTION_AGENT_IDENTITY,
				MemoryFileRegistry::INJECTION_AGENT_MEMORY,
				MemoryFileRegistry::INJECTION_USER_PROFILE,
			)
		);

		$candidates = array();
		foreach ( $files as $filename => $meta ) {
			$layer = (string) ( $meta['layer'] ?? MemoryFileRegistry::LAYER_AGENT );
			if ( in_array( $layer, $layers, true ) ) {
				$candidates[ (string) $filename ] = array(
					'layer'           => $layer,
					'priority'        => (int) ( $meta['priority'] ?? 50 ),
					'convention_path' => null !== MemoryFileRegistry::convention_filepath( $meta ) && is_string( $meta['convention_path'] ?? null ) ? $meta['convention_path'] : '',
				);
			}
		}

		uksort(
			$candidates,
			static function ( string $a, string $b ) use ( $candidates ): int {
				return array( $candidates[ $a ]['priority'], $a ) <=> array( $candidates[ $b ]['priority'], $b );
			}
		);

		$sections = array();
		$total    = 0;
		foreach ( $candidates as $filename => $info ) {
			if ( count( $sections ) >= self::MAX_SECTIONS || $total >= self::MAX_TOTAL_BYTES ) {
				break;
			}

			// Agent-scoped layers read as the agent owner; personal layers as the speaker.
			$read_user_id = $is_turn ? $user_id : $identity->owner_id;
			$memory       = new AgentMemory( $read_user_id, $identity->agent_id, $filename, $info['layer'] );
			$read         = $memory->read();
			if ( ! $read->exists || '' === trim( (string) $read->content ) ) {
				continue;
			}

			$limit   = min( self::MAX_FILE_BYTES, self::MAX_TOTAL_BYTES - $total );
			$content = (string) $read->content;
			if ( strlen( $content ) > $limit ) {
				$content = function_exists( 'mb_strcut' ) ? mb_strcut( $content, 0, $limit, 'UTF-8' ) : substr( $content, 0, $limit );
			}

			$section = array(
				'name'     => $filename,
				'layer'    => $info['layer'],
				'priority' => $info['priority'],
				'content'  => $content,
			);
			if ( '' !== $info['convention_path'] ) {
				$section['convention_path'] = $info['convention_path'];
			}

			$total     += strlen( $content );
			$sections[] = $section;
		}

		return $sections;
	}

	/**
	 * Build the current-speaker line, including the speaker's live role
	 * display names on the current site.
	 *
	 * Resolved at turn time so it always reflects role changes; scaffolded
	 * USER.md files deliberately carry no role snapshot.
	 *
	 * @param int $user_id Speaker user ID.
	 * @return string
	 */
	private static function current_speaker_line( int $user_id ): string {
		$roles = self::current_role_names( $user_id );
		if ( empty( $roles ) ) {
			return sprintf( 'The current speaker is WordPress user ID %d.', $user_id );
		}

		return sprintf( 'The current speaker is WordPress user ID %d (roles on this site: %s).', $user_id, implode( ', ', $roles ) );
	}

	/**
	 * Resolve a user's role display names on the current blog.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string[] Translated role display names; unknown role slugs fall back to the slug.
	 */
	private static function current_role_names( int $user_id ): array {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || empty( $user->roles ) ) {
			return array();
		}

		$role_names = wp_roles()->role_names;
		$names      = array();
		foreach ( $user->roles as $slug ) {
			$slug = (string) $slug;
			if ( '' === $slug ) {
				continue;
			}
			$names[] = isset( $role_names[ $slug ] ) ? translate_user_role( $role_names[ $slug ] ) : $slug;
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Build a fail-closed result.
	 *
	 * @param int    $user_id Linked user ID when known, else 0.
	 * @param string $reason  Machine-readable denial reason.
	 * @return array{allowed: bool, user_id: int, role: string, sections: array, reason: string}
	 */
	private static function denied( int $user_id, string $reason ): array {
		return array(
			'allowed'  => false,
			'user_id'  => $user_id,
			'role'     => '',
			'sections' => array(),
			'reason'   => $reason,
		);
	}
}
