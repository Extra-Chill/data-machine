<?php
/**
 * Remove job copies of webhook credentials and encrypt the authoritative flow values.
 *
 * @package DataMachine\Core\Database\Migrations
 */

namespace DataMachine\Core\Database\Migrations;

use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Flows\WebhookCredentials;

defined( 'ABSPATH' ) || exit;

final class WebhookCredentialsMigration extends Migration {

	public const ID           = 'webhooks.protect-credentials';
	public const STATE_OPTION = 'datamachine_webhook_credentials_migration';

	public function id(): string {
		return self::ID;
	}

	public function description(): string {
		return 'Scrub webhook credentials from job snapshots and encrypt them on flow rows.';
	}

	public function inspect(): array {
		$state = $this->state();
		return array(
			'phase'    => $state['phase'],
			'cursor'   => $state['phase'] . ':' . $state['after_id'],
			'status'   => 'done' === $state['phase'] ? 'complete' : 'migration_required',
			'complete' => 'done' === $state['phase'],
		);
	}

	public function isComplete(): bool {
		return 'done' === $this->state()['phase'];
	}

	private function state(): array {
		return get_option( self::STATE_OPTION, array(
			'phase'    => 'jobs',
			'after_id' => 0,
		) );
	}

	public function apply( int $limit ): array {
		global $wpdb;

		$state = $this->state();
		$phase = $state['phase'];
		$after = (int) $state['after_id'];
		$upper = $state['upper_id'] ?? null;
		$limit = min( 250, max( 1, $limit ) );
		$error = '';

		if ( 'done' === $phase ) {
			return array(
				'success'  => true,
				'complete' => true,
				'progress' => false,
				'error'    => '',
			);
		}

		// The runner holds a per-blog lease. Bound each invocation by primary-key
		// rows visited, not matches, so a sparse table doesn't cause an unbounded scan.
		$jobs   = 'jobs' === $phase;
		$table  = $jobs ? ( new Jobs() )->get_table_name() : ( new Flows() )->get_table_name();
		$id_col = $jobs ? 'job_id' : 'flow_id';
		$quiet  = $wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		try {
			// Do not chase inserts indefinitely on a busy site. New writes are already protected.
			if ( null === $upper ) {
				$max_id = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(%i) FROM %i', $id_col, $table ) );
				if ( '' === $wpdb->last_error ) {
					$upper = (int) $max_id;
				}
			}
			$ids = null === $upper ? array() : $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i WHERE %i > %d AND %i <= %d ORDER BY %i LIMIT %d', $id_col, $table, $id_col, $after, $id_col, $upper, $id_col, $limit ) );
			if ( null === $upper || '' !== $wpdb->last_error ) {
				$error = 'Could not read the next webhook credential migration batch.';
			} else {
				if ( $jobs ) {
					if ( $ids && ! $this->scrub_jobs( $table, $ids ) ) {
						$error = 'Could not scrub the webhook credential job batch.';
					} elseif ( $ids ) {
						$after = (int) end( $ids );
					}
				} else {
					foreach ( $ids as $id ) {
						if ( ! $this->encrypt_flow( $table, (int) $id ) ) {
							$error = sprintf( 'Could not encrypt or update webhook credentials for flow %d. The row was not overwritten; retry the batch.', $id );
							break;
						}
						$after = (int) $id;
					}
				}
				if ( '' === $error && ( count( $ids ) < $limit || $after >= $upper ) ) {
					$phase = $jobs ? 'flows' : 'done';
					$after = 0;
					$upper = null;
				}
			}
		} finally {
			$wpdb->suppress_errors( $quiet );
		}

		$next     = array(
			'phase'    => $phase,
			'after_id' => $after,
			'upper_id' => $upper,
		);
		$progress = $state !== $next && update_option( self::STATE_OPTION, $next, false );
		if ( $state !== $next && ! $progress ) {
			$error = 'Could not save the webhook credential migration cursor.';
		}

		return array(
			'success'  => '' === $error,
			'complete' => '' === $error && 'done' === $phase,
			'progress' => $progress,
			'cursor'   => $phase . ':' . $after,
			'error'    => $error,
		);
	}

	/** Patch only matching JSON paths, without loading blobs or overwriting concurrent changes. */
	private function scrub_jobs( string $table, array $ids ): bool {
		global $wpdb;

		$paths      = WebhookCredentials::job_json_paths();
		$path_slots = implode( ', ', array_fill( 0, count( $paths ), '%s' ) );
		$id_slots   = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$has_path   = Jobs::is_sqlite()
			? implode( ' OR ', array_fill( 0, count( $paths ), 'JSON_TYPE(engine_data, %s) IS NOT NULL' ) )
			: "JSON_CONTAINS_PATH(engine_data, 'one', {$path_slots})";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only fixed SQL fragments and placeholder lists are interpolated.
		$query  = "UPDATE %i SET engine_data = JSON_REMOVE(engine_data, {$path_slots}) WHERE job_id IN ({$id_slots}) AND CASE WHEN JSON_VALID(engine_data) THEN ({$has_path}) ELSE 0 END";
		$result = $wpdb->query( $wpdb->prepare( $query, array_merge( array( $table ), $paths, $ids, $paths ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( false === $result ) {
			return false;
		}
		foreach ( $ids as $id ) {
			wp_cache_delete( (int) $id, 'datamachine_engine_data' );
		}
		return true;
	}

	private function encrypt_flow( string $table, int $id ): bool {
		global $wpdb;

		$original = $wpdb->get_var( $wpdb->prepare( 'SELECT scheduling_config FROM %i WHERE flow_id = %d', $table, $id ) );
		if ( ! is_string( $original ) ) {
			return '' === $wpdb->last_error;
		}

		// Keep objects (including empty maps) in the rest of scheduling_config.
		$decoded = json_decode( $original );
		if ( ! $decoded instanceof \stdClass ) {
			return true;
		}
		$config    = (array) $decoded;
		$encrypted = WebhookCredentials::encrypt( $config );
		if ( null === $encrypted ) {
			return false;
		}
		$replacement = wp_json_encode( (object) $encrypted );
		if ( false === $replacement ) {
			return false;
		}
		if ( wp_json_encode( $decoded ) === $replacement ) {
			return true;
		}

		// Byte-exact CAS protects edits/rotations without touching other columns.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET scheduling_config = %s WHERE flow_id = %d AND HEX(scheduling_config) = HEX(%s)', $table, $replacement, $id, $original ) );
		if ( 1 !== $updated ) {
			return false;
		}
		( new Flows() )->invalidate_flow_schedules_cache();
		return true;
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
}
