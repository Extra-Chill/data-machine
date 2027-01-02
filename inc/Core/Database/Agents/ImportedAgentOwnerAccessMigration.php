<?php
/**
 * Give the owners of imported agents the access grant their import left out.
 *
 * @package DataMachine\Core\Database\Agents
 */

namespace DataMachine\Core\Database\Agents;

use DataMachine\Core\Database\Migrations\Migration;

defined( 'ABSPATH' ) || exit;

final class ImportedAgentOwnerAccessMigration extends Migration {

	public const ID = 'agents.imported-owner-access';

	public function id(): string {
		return self::ID;
	}

	public function description(): string {
		return 'Grant owners access to agents imported before imports did so.';
	}

	public function inspect(): array {
		$remaining = $this->remaining();
		$complete  = 0 === $remaining;
		return array(
			'remaining' => $remaining,
			'complete'  => $complete,
			'status'    => null === $remaining ? 'error' : ( $complete ? 'complete' : 'migration_required' ),
			'error'     => null === $remaining ? 'Could not read imported agents.' : '',
		);
	}

	public function isComplete(): bool {
		return 0 === $this->remaining();
	}

	public function apply( int $limit ): array {
		global $wpdb;

		$access   = new AgentAccess();
		$migrated = 0;
		$error    = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The query is prepared in query().
		$rows = $wpdb->get_results( $this->query( 'a.agent_id, a.owner_id' ) . $wpdb->prepare( ' ORDER BY a.agent_id LIMIT %d', max( 0, $limit ) ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! $access->bootstrap_owner_access( (int) $row['agent_id'], (int) $row['owner_id'] ) ) {
				$error = sprintf( 'Could not grant the owner of agent %d access.', (int) $row['agent_id'] );
				break;
			}
			++$migrated;
		}

		$remaining = $this->remaining();
		if ( null === $remaining ) {
			$error = 'Could not read imported agents.';
		}
		return array(
			'success'   => '' === $error,
			'complete'  => '' === $error && 0 === $remaining,
			'remaining' => $remaining,
			'migrated'  => $migrated,
			'progress'  => $migrated > 0,
			'error'     => $error,
		);
	}

	/** Imported agents whose owner has no grant, or null when they cannot be read. */
	private function remaining(): ?int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The query is prepared in query().
		$count = $wpdb->get_var( $this->query( 'COUNT(*)' ) );
		return null === $count ? null : (int) $count;
	}

	/**
	 * Select imported agents whose owner has no grant.
	 *
	 * @param string $columns Trusted select list.
	 */
	private function query( string $columns ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $columns is a literal from this class.
		$sql = "SELECT {$columns} FROM %i a LEFT JOIN %i g ON g.agent_id = a.agent_id AND g.user_id = a.owner_id WHERE a.owner_id > 0 AND g.id IS NULL AND a.agent_config LIKE %s";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		return (string) $wpdb->prepare( $sql, $wpdb->base_prefix . Agents::TABLE_NAME, $wpdb->base_prefix . AgentAccess::TABLE_NAME, '%' . $wpdb->esc_like( '"datamachine_bundle"' ) . '%' );
	}
}
