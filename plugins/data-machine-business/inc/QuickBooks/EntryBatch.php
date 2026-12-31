<?php
/**
 * Validate a written batch and freeze its exact QuickBooks write bodies.
 *
 * @package DataMachineBusiness
 */

namespace DataMachineBusiness\QuickBooks;

defined( 'ABSPATH' ) || exit;

final class EntryBatch {

	public const TRANSACTIONS = array( 'Purchase', 'Bill', 'Deposit' );
	public const MAX_ENTRIES  = 10;
	public const MAX_LINES    = 20;

	public static function valid_id( mixed $id ): bool {
		return is_string( $id ) && 1 === preg_match( '/\A[0-9]{1,32}\z/', $id );
	}

	public static function valid_date( mixed $date ): bool {
		return is_string( $date ) && preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts )
			&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	public static function prepare( array $entries ): array|\WP_Error {
		if ( ! array_is_list( $entries ) || ! $entries || count( $entries ) > self::MAX_ENTRIES ) {
			return self::invalid();
		}
		$items = array();
		$seen  = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! self::valid_date( $entry['date'] ?? null ) || ! self::valid_memo( $entry['memo'] ?? null ) ) {
				return self::invalid();
			}
			$item = match ( $entry['type'] ?? null ) {
				'journal'       => self::journal( $entry ),
				'recategorize'  => self::recategorize( $entry ),
				default         => null,
			};
			if ( null === $item ) {
				return self::invalid();
			}
			if ( isset( $item['body']['Id'] ) ) {
				$key = $item['entity'] . ':' . $item['body']['Id'];
				if ( isset( $seen[ $key ] ) ) {
					return self::invalid();
				}
				$seen[ $key ] = true;
			}
			$items[] = $item;
		}
		return $items;
	}

	private static function journal( array $entry ): ?array {
		$lines = $entry['lines'] ?? null;
		if ( array_diff( array_keys( $entry ), array( 'type', 'date', 'memo', 'lines' ) ) || ! is_array( $lines ) || ! array_is_list( $lines ) || count( $lines ) < 2 || count( $lines ) > self::MAX_LINES ) {
			return null;
		}
		$totals = array(
			'Debit'  => 0,
			'Credit' => 0,
		);
		$body   = array(
			'TxnDate'     => $entry['date'],
			'PrivateNote' => $entry['memo'],
			'Line'        => array(),
		);
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) || array_diff( array_keys( $line ), array( 'account_id', 'amount_cents', 'side', 'memo' ) ) || ! self::valid_id( $line['account_id'] ?? null )
				|| ! in_array( $line['side'] ?? null, array( 'Debit', 'Credit' ), true ) || ! is_int( $line['amount_cents'] ?? null ) || $line['amount_cents'] < 1 || $line['amount_cents'] > 999999999
				|| ( array_key_exists( 'memo', $line ) && ! self::valid_memo( $line['memo'] ) ) ) {
				return null;
			}
			$totals[ $line['side'] ] += $line['amount_cents'];
			$body['Line'][]           = array(
				'Amount'                 => $line['amount_cents'] / 100,
				'DetailType'             => 'JournalEntryLineDetail',
				'Description'            => $line['memo'] ?? $entry['memo'],
				'JournalEntryLineDetail' => array(
					'PostingType' => $line['side'],
					'AccountRef'  => array( 'value' => $line['account_id'] ),
				),
			);
		}
		return $totals['Debit'] === $totals['Credit'] ? array(
			'entity'  => 'JournalEntry',
			'date'    => $entry['date'],
			'body'    => $body,
			'preview' => $entry + array( 'totals_cents' => $totals ),
		) : null;
	}

	private static function recategorize( array $entry ): ?array {
		$entity = $entry['entity'] ?? '';
		$lines  = $entry['lines'] ?? null;
		if ( array_diff( array_keys( $entry ), array( 'type', 'entity', 'id', 'sync_token', 'date', 'memo', 'lines', 'line_id', 'account_id' ) )
			|| ! in_array( $entity, self::TRANSACTIONS, true ) || ! self::valid_id( $entry['id'] ?? null ) || ! self::valid_id( $entry['sync_token'] ?? null )
			|| ! self::valid_id( $entry['line_id'] ?? null ) || ! self::valid_id( $entry['account_id'] ?? null )
			|| ! is_array( $lines ) || ! array_is_list( $lines ) || ! $lines || count( $lines ) > self::MAX_LINES ) {
			return null;
		}
		$detail = 'Deposit' === $entity ? 'DepositLineDetail' : 'AccountBasedExpenseLineDetail';
		$after  = $lines;
		$before = null;
		$total  = 0;
		foreach ( $lines as $index => $line ) {
			$amount = $line['Amount'] ?? null;
			if ( ! is_array( $line ) || ( ! is_int( $amount ) && ! is_float( $amount ) ) || ! is_finite( (float) $amount ) ) {
				return null;
			}
			$total += $amount;
			if ( ( $line['Id'] ?? null ) !== $entry['line_id'] ) {
				continue;
			}
			$old = $line[ $detail ]['AccountRef']['value'] ?? null;
			if ( null !== $before || ( $line['DetailType'] ?? null ) !== $detail || ! self::valid_id( $old ) || $old === $entry['account_id'] ) {
				return null;
			}
			$before                                   = array(
				'account_id'  => $old,
				'line_id'     => $entry['line_id'],
				'amount'      => $amount,
				'description' => $line['Description'] ?? '',
			);
			$after[ $index ][ $detail ]['AccountRef'] = array( 'value' => $entry['account_id'] );
		}
		if ( null === $before || ! is_finite( (float) $total ) ) {
			return null;
		}
		return array(
			'entity'   => $entity,
			'date'     => $entry['date'],
			'snapshot' => array(
				'Line'        => $lines,
				'PrivateNote' => $entry['memo'],
			),
			'body'     => array(
				'Id'        => $entry['id'],
				'SyncToken' => $entry['sync_token'],
				'sparse'    => false,
				'Line'      => $after,
			),
			'preview'  => array_diff_key( $entry, array( 'lines' => true ) ) + array(
				'before'     => $before,
				'after'      => array( 'account_id' => $entry['account_id'] ) + $before,
				'line_total' => round( $total, 2 ),
			),
		);
	}

	/**
	 * Add account names to the previews, so a person can judge the accounts.
	 *
	 * @param array                $previews Item previews.
	 * @param array<string,string> $names    Active account names by ID.
	 * @return array|null Null when an entry would post to an account that isn't in the list.
	 */
	public static function name_accounts( array $previews, array $names ): ?array {
		foreach ( $previews as &$preview ) {
			if ( isset( $preview['after'] ) ) {
				$preview['before']['account_name'] = $names[ $preview['before']['account_id'] ] ?? '';
				$targets                           = array( &$preview['after'] );
			} else {
				$targets = array();
				foreach ( array_keys( $preview['lines'] ) as $index ) {
					$targets[] = &$preview['lines'][ $index ];
				}
			}
			foreach ( $targets as &$target ) {
				if ( ! isset( $names[ $target['account_id'] ] ) ) {
					return null;
				}
				$target['account_name'] = $names[ $target['account_id'] ];
			}
			unset( $target, $targets );
		}
		return $previews;
	}

	/** Every account ID the previews mention. */
	public static function account_ids( array $previews ): array {
		$ids = array();
		foreach ( $previews as $preview ) {
			$lines = isset( $preview['after'] ) ? array( $preview['before'], $preview['after'] ) : $preview['lines'];
			$ids   = array_merge( $ids, array_column( $lines, 'account_id' ) );
		}
		return array_values( array_unique( $ids ) );
	}

	/** Compare the staged snapshot with the live version, ignoring JSON object key order. */
	public static function matches( array $item, mixed $current ): bool {
		return is_array( $current ) && ( $current['Id'] ?? null ) === $item['body']['Id']
			&& ( $current['SyncToken'] ?? null ) === $item['body']['SyncToken'] && ( $current['TxnDate'] ?? null ) === $item['date']
			&& ( $current['PrivateNote'] ?? '' ) === $item['snapshot']['PrivateNote']
			&& self::canonical( $item['snapshot']['Line'] ) === self::canonical( $current['Line'] ?? null );
	}

	private static function canonical( mixed $value ): string|false {
		return wp_json_encode( self::sort_keys( $value ) );
	}

	private static function sort_keys( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}
		return array_map( array( self::class, 'sort_keys' ), $value );
	}

	private static function valid_memo( mixed $memo ): bool {
		return is_string( $memo ) && strlen( $memo ) <= 4000 && wp_check_invalid_utf8( $memo ) === $memo;
	}

	private static function invalid(): \WP_Error {
		return new \WP_Error( 'quickbooks_invalid_batch', __( 'Supply balanced journal entries or exact transaction snapshots with one replacement account per transaction.', 'data-machine-business' ), array( 'status' => 400 ) );
	}
}
