<?php
/**
 * Copy pending actions into the store built into Agents API.
 *
 * @package DataMachine\Core\Database\Migrations
 */

namespace DataMachine\Core\Database\Migrations;

use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Table_Pending_Action_Store;

use function AgentsAPI\AI\Approvals\agents_get_pending_action_store;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the retired table once.

/**
 * Walks the retired `datamachine_pending_actions` table, oldest row first.
 *
 * The table itself is left alone. A per-site option holds the position, so a
 * batch continues where the last one stopped, and the rows that could not be
 * converted, so they are reported instead of retried forever.
 */
final class LegacyPendingActionsMigration extends Migration {

	public const ID = 'approvals.agents-api-store';

	public const STATE_OPTION = 'datamachine_pending_actions_migration';

	public function id(): string {
		return self::ID;
	}

	public function description(): string {
		return 'Copy pending actions into the Agents API pending action store.';
	}

	public function inspect(): array {
		$remaining = self::remaining();
		$skipped   = self::state()['skipped'];

		return array(
			'remaining' => $remaining,
			'complete'  => 0 === $remaining,
			'status'    => null === $remaining ? 'error' : ( 0 === $remaining ? 'complete' : 'migration_required' ),
			'skipped'   => $skipped,
			'error'     => null === $remaining ? 'Could not read the old pending actions table.' : '',
		);
	}

	public function isComplete(): bool {
		return 0 === self::remaining();
	}

	public function apply( int $limit ): array {
		$state    = self::state();
		$store    = self::store();
		$rows     = null === $store ? array() : self::rows_after( $state, max( 1, $limit ) );
		$migrated = 0;
		$handled  = 0;
		$error    = null === $store ? 'The Agents API pending action store is not available.' : '';
		if ( null === $rows ) {
			$rows  = array();
			$error = 'Could not read the old pending actions table.';
		}

		foreach ( $rows as $row ) {
			$action_id = (string) $row['action_id'];
			try {
				$imported = $store->import( self::action_from_row( $row ) );
				if ( is_wp_error( $imported ) ) {
					$error = sprintf( 'Pending action %s: %s', $action_id, $imported->get_error_message() );
					break;
				}
				$migrated += $imported ? 1 : 0;
			} catch ( \InvalidArgumentException $invalid ) {
				$state['skipped'][ $action_id ] = $invalid->getMessage();
				do_action(
					'datamachine_log',
					'error',
					'A pending action could not be migrated and stays in the old table.',
					array(
						'action_id' => $action_id,
						'reason'    => $invalid->getMessage(),
					)
				);
			}

			++$handled;
			$state['created_at'] = (string) $row['created_at'];
			$state['action_id']  = $action_id;
		}

		if ( $handled > 0 ) {
			update_option( self::STATE_OPTION, $state, false );
		}
		$remaining = self::remaining();

		return array(
			'success'   => '' === $error,
			'complete'  => '' === $error && 0 === $remaining,
			'remaining' => $remaining,
			'migrated'  => $migrated,
			'skipped'   => $state['skipped'],
			'progress'  => $handled > 0,
			'error'     => $error,
		);
	}

	/**
	 * Bring over one action that is about to be looked up or decided.
	 *
	 * Does no query once this site's migration is recorded complete.
	 */
	public static function import_one( string $action_id ): void {
		if ( '' === $action_id || MigrationRunner::isRecordedComplete( new self() ) || ! self::has_table() ) {
			return;
		}

		global $wpdb;
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE action_id = %s', self::table_name(), $action_id ), ARRAY_A );
		$store = self::store();
		if ( ! is_array( $row ) || null === $store ) {
			return;
		}

		try {
			$imported = $store->import( self::action_from_row( $row ) );
			$error    = is_wp_error( $imported ) ? $imported->get_error_message() : '';
		} catch ( \InvalidArgumentException $invalid ) {
			$error = $invalid->getMessage();
		}
		if ( '' !== $error ) {
			do_action(
				'datamachine_log',
				'error',
				'A pending action could not be imported from the old table.',
				array(
					'action_id' => $action_id,
					'reason'    => $error,
				)
			);
		}
	}

	/** Name of the retired table on this site. */
	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'datamachine_pending_actions';
	}

	/**
	 * Convert a row of the retired table. Throws when a value can't be carried over as it is.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @throws \InvalidArgumentException When the row is not a valid action.
	 */
	private static function action_from_row( array $row ): WP_Agent_Pending_Action {
		$metadata    = self::decode( $row, 'metadata' ) ?? array();
		$metadata    = is_array( $metadata ) ? $metadata : array();
		$datamachine = is_array( $metadata['datamachine'] ?? null ) ? $metadata['datamachine'] : array();

		$metadata['datamachine'] = $datamachine + array( 'context' => self::decode( $row, 'context' ) ?? array() );

		$has_workspace = ! empty( $row['workspace_type'] ) && ! empty( $row['workspace_id'] );

		return WP_Agent_Pending_Action::from_array(
			array(
				'action_id'           => (string) $row['action_id'],
				'kind'                => (string) $row['kind'],
				'summary'             => (string) $row['summary'],
				'preview'             => self::decode( $row, 'preview_data' ) ?? array(),
				'apply_input'         => self::decode( $row, 'apply_input' ) ?? array(),
				'workspace'           => $has_workspace ? array(
					'workspace_type' => (string) $row['workspace_type'],
					'workspace_id'   => (string) $row['workspace_id'],
				) : null,
				'agent'               => self::text( $row, 'agent' ),
				'creator'             => self::text( $row, 'creator' ),
				'status'              => (string) $row['status'],
				'created_at'          => (string) self::date( $row, 'created_at' ),
				'expires_at'          => self::date( $row, 'expires_at' ),
				'resolved_at'         => self::date( $row, 'resolved_at' ),
				'resolver'            => self::text( $row, 'resolver' ),
				'resolution_result'   => self::decode( $row, 'resolution_result' ),
				'resolution_error'    => self::text( $row, 'resolution_error' ),
				'resolution_metadata' => self::decode( $row, 'resolution_metadata' ) ?? array(),
				'metadata'            => $metadata,
			)
		);
	}

	/**
	 * @param array<string,mixed> $row Database row.
	 * @throws \InvalidArgumentException When the column holds broken JSON.
	 */
	private static function decode( array $row, string $column ): mixed {
		$json = self::text( $row, $column );
		if ( null === $json ) {
			return null;
		}

		$value = json_decode( $json, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			throw new \InvalidArgumentException( esc_html( sprintf( 'The column %s does not hold valid JSON.', $column ) ) );
		}

		return $value;
	}

	/**
	 * @param array<string,mixed> $row Database row.
	 */
	private static function text( array $row, string $column ): ?string {
		$value = (string) ( $row[ $column ] ?? '' );
		return '' === trim( $value ) ? null : $value;
	}

	/**
	 * @param array<string,mixed> $row Database row.
	 */
	private static function date( array $row, string $column ): ?string {
		$value = self::text( $row, $column );
		if ( null === $value || str_starts_with( $value, '0000' ) ) {
			return null;
		}

		$timestamp = strtotime( $value . ' UTC' );
		return false === $timestamp ? null : gmdate( 'c', $timestamp );
	}

	private static function store(): ?WP_Agent_Table_Pending_Action_Store {
		$store = agents_get_pending_action_store();
		return $store instanceof WP_Agent_Table_Pending_Action_Store ? $store : null;
	}

	/**
	 * @return array{created_at:string,action_id:string,skipped:array<string,string>}
	 */
	private static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();

		return array(
			'created_at' => (string) ( $state['created_at'] ?? '' ),
			'action_id'  => (string) ( $state['action_id'] ?? '' ),
			'skipped'    => is_array( $state['skipped'] ?? null ) ? $state['skipped'] : array(),
		);
	}

	/**
	 * Rows after the saved position, or null when they can't be read.
	 *
	 * @param array{created_at:string,action_id:string,skipped:array<string,string>} $state Saved position.
	 * @param int                                                                    $limit Batch size.
	 * @return array<int,array<string,mixed>>|null
	 */
	private static function rows_after( array $state, int $limit ): ?array {
		if ( ! self::has_table() ) {
			return array();
		}

		global $wpdb;
		$from = '' === $state['created_at'] ? '0000-00-00 00:00:00' : $state['created_at'];
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE created_at > %s OR ( created_at = %s AND action_id > %s ) ORDER BY created_at, action_id LIMIT %d',
				self::table_name(),
				$from,
				$from,
				$state['action_id'],
				$limit
			),
			ARRAY_A
		);

		return '' === (string) $wpdb->last_error && is_array( $rows ) ? $rows : null;
	}

	/** Rows still to look at, or null when the table can't be read. */
	private static function remaining(): ?int {
		if ( ! self::has_table() ) {
			return 0;
		}

		global $wpdb;
		$state = self::state();
		$from  = '' === $state['created_at'] ? '0000-00-00 00:00:00' : $state['created_at'];
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE created_at > %s OR ( created_at = %s AND action_id > %s )',
				self::table_name(),
				$from,
				$from,
				$state['action_id']
			)
		);

		return null === $count ? null : (int) $count;
	}

	private static function has_table(): bool {
		global $wpdb;
		$table = self::table_name();
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
