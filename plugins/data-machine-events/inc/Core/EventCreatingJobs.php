<?php
/**
 * Finds the import job that created an event.
 *
 * Only the creating job stores the event ID in its engine data. That column has
 * no index and holds long text, so searching it over a week of jobs can take
 * more than a minute (#4589). The lookup starts with the event's own flow, which
 * is indexed, and then reads a limited number of jobs of any flow.
 *
 * Filters:
 *   - `datamachine_events_creating_job_scan_limit` ( int $limit ): most jobs of
 *     any flow read for one event.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachine\Core\Database\Jobs\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One instance reads each job at most once while it looks through all flows.
 */
class EventCreatingJobs {

	public const DEFAULT_SCAN_LIMIT = 1000;

	private const FLOW_META_KEY = '_datamachine_post_flow_id';

	/** Jobs whose engine data is read by one query. */
	private const SCAN_CHUNK = 100;

	/** Most jobs remembered as read. */
	private const MAX_SCANNED = 50000;

	/** Jobs start before their post exists; this allows for small clock differences. */
	private const NEAR_SECONDS = 5 * MINUTE_IN_SECONDS;

	/** @var array<int, int> Event created by each job read so far; 0 for none. */
	private array $scanned = array();

	/**
	 * Engine data of the jobs that created an event.
	 *
	 * @param int $event_id Event post ID.
	 * @return array<int, array<string, mixed>>|null Empty when no such job exists, null when that is not certain.
	 */
	public function engine_data( int $event_id ): ?array {
		if ( ! class_exists( Jobs::class ) ) {
			return array();
		}
		// An event that was never published has no creation time to search by.
		$date    = get_post_field( 'post_date_gmt', $event_id, 'raw' );
		$created = is_string( $date ) ? (int) strtotime( $date . ' UTC' ) : 0;
		if ( $created <= 0 ) {
			return null;
		}
		$in_flow = $this->find_in_flow( $event_id, $created );
		return array() === $in_flow ? $this->find_in_any_flow( $event_id, $created ) : $in_flow;
	}

	/**
	 * Search the jobs of the event's own flow.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $created  Unix time the event was created.
	 * @return array<int, array<string, mixed>>|null Empty when no job matches; null on error or overflow.
	 */
	private function find_in_flow( int $event_id, int $created ): ?array {
		$flow_id = (int) get_post_meta( $event_id, self::FLOW_META_KEY, true );
		if ( $flow_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The jobs API has no lookup by event; callers cache the result.
			$wpdb->prepare(
				// flow_id is a string column; comparing it with a number would not use its index.
				'SELECT engine_data FROM %i WHERE flow_id = %s AND created_at BETWEEN %s AND %s AND engine_data LIKE %s LIMIT %d',
				$this->table(),
				(string) $flow_id,
				$this->first_start( $created ),
				$this->last_start( $created ),
				// Stored JSON may have a space after the colon; decode() compares the exact ID.
				'%' . $wpdb->esc_like( '"event_id":' ) . '%' . $event_id . '%',
				self::DEFAULT_SCAN_LIMIT + 1
			)
		);
		return '' === $wpdb->last_error && count( $rows ) <= self::DEFAULT_SCAN_LIMIT ? $this->decode( $rows, $event_id ) : null;
	}

	/**
	 * Search jobs of all flows, those started last before the event first.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $created  Unix time the event was created.
	 * @return array<int, array<string, mixed>>|null Null when some jobs were not read.
	 */
	private function find_in_any_flow( int $event_id, int $created ): ?array {
		$limit = max( 1, (int) apply_filters( 'datamachine_events_creating_job_scan_limit', self::DEFAULT_SCAN_LIMIT ) );
		$ids   = $this->candidate_ids( $created, $limit + 1 );
		if ( null === $ids ) {
			return null;
		}
		foreach ( array_chunk( array_slice( $ids, 0, $limit ), self::SCAN_CHUNK ) as $chunk ) {
			if ( ! $this->scan( $chunk ) ) {
				return null;
			}
			$found = array_keys( array_intersect_key( $this->scanned, array_flip( $chunk ) ), $event_id, true );
			if ( $found ) {
				$rows = $this->read( $found );
				return null === $rows ? null : $this->decode( array_column( $rows, 'engine_data' ), $event_id );
			}
		}
		return count( $ids ) > $limit ? null : array();
	}

	/**
	 * Jobs that may have created an event, most likely first. Reads only an index.
	 *
	 * @param int $created Unix time the event was created.
	 * @param int $limit   Most IDs to return.
	 * @return int[]|null Null when the query failed.
	 */
	private function candidate_ids( int $created, int $limit ): ?array {
		global $wpdb;
		$near = gmdate( 'Y-m-d H:i:s', $created + self::NEAR_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The jobs API has no lookup by event; callers cache the result.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT job_id FROM %i WHERE created_at BETWEEN %s AND %s ORDER BY created_at DESC, job_id DESC LIMIT %d',
				$this->table(),
				$this->first_start( $created ),
				$near,
				$limit
			)
		);
		if ( '' === $wpdb->last_error && count( $ids ) < $limit ) {
			$later = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT job_id FROM %i WHERE created_at > %s AND created_at <= %s ORDER BY created_at ASC, job_id ASC LIMIT %d',
					$this->table(),
					$near,
					$this->last_start( $created ),
					$limit - count( $ids )
				)
			);
			$ids   = array_merge( $ids, $later );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return '' === $wpdb->last_error ? array_map( 'intval', $ids ) : null;
	}

	/**
	 * Remember which events the given jobs created.
	 *
	 * @param int[] $job_ids Job IDs.
	 * @return bool False when the query failed.
	 */
	private function scan( array $job_ids ): bool {
		if ( count( $this->scanned ) > self::MAX_SCANNED ) {
			$this->scanned = array();
		}
		$unread = array_values( array_diff( $job_ids, array_keys( array_intersect_key( $this->scanned, array_flip( $job_ids ) ) ) ) );
		if ( ! $unread ) {
			return true;
		}
		$rows = $this->read( $unread );
		if ( null === $rows ) {
			return false;
		}
		$this->scanned += array_fill_keys( $unread, 0 );
		foreach ( $rows as $row ) {
			$data = json_decode( (string) $row->engine_data, true );

			$this->scanned[ (int) $row->job_id ] = is_array( $data ) ? (int) ( $data['event_id'] ?? 0 ) : 0;
		}
		return true;
	}

	/**
	 * Read the given jobs, leaving out those that name no event.
	 *
	 * @param int[] $job_ids Job IDs.
	 * @return array<int, object{job_id:string, engine_data:string}>|null Null when the query failed.
	 */
	private function read( array $job_ids ): ?array {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $job_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Generated %d placeholders; reads by primary key.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT job_id, engine_data FROM %i WHERE job_id IN ({$placeholders}) AND engine_data LIKE %s",
				array_merge( array( $this->table() ), $job_ids, array( '%' . $wpdb->esc_like( '"event_id":' ) . '%' ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		return '' === $wpdb->last_error && is_array( $rows ) ? $rows : null;
	}

	/**
	 * Decode engine data, keeping only that of jobs that created the event.
	 *
	 * @param array<int, string|null> $rows     Engine data as JSON.
	 * @param int                     $event_id Event post ID.
	 * @return array<int, array<string, mixed>>
	 */
	private function decode( array $rows, int $event_id ): array {
		$found = array();
		foreach ( $rows as $json ) {
			$data = json_decode( (string) $json, true );
			if ( is_array( $data ) && (int) ( $data['event_id'] ?? 0 ) === $event_id ) {
				$found[] = $data;
			}
		}
		return $found;
	}

	/**
	 * Earliest start of a job that may have created the event.
	 *
	 * @param int $created Unix time the event was created.
	 */
	private function first_start( int $created ): string {
		return gmdate( 'Y-m-d H:i:s', $created - WEEK_IN_SECONDS );
	}

	/**
	 * Latest start of a job that may have created the event.
	 *
	 * @param int $created Unix time the event was created.
	 */
	private function last_start( int $created ): string {
		return gmdate( 'Y-m-d H:i:s', $created + DAY_IN_SECONDS );
	}

	/** Name of the jobs table. */
	private function table(): string {
		return ( new Jobs() )->get_table_name();
	}
}
