<?php
/** Translate the supported subset of IMAP search to Graph queries and exact predicates. @package DataMachineBusiness */

namespace DataMachineBusiness\Microsoft;

defined( 'ABSPATH' ) || exit;

final class MailSearch {

	/**
	 * Outlook narrows the mailbox with `query`; `matches` then applies the exact criteria.
	 *
	 * @return array{matches:callable,query:array<string,string>}|\WP_Error
	 */
	public static function compile( string|array $criteria, string $keywords = '' ): array|\WP_Error {
		$alternatives = array();
		$searches     = array();
		$filters      = array();
		foreach ( (array) $criteria as $line ) {
			$tests  = array();
			$search = array();
			$filter = array();
			$line   = trim( $line );
			while ( '' !== $line ) {
				if ( ! preg_match( '/\A([A-Z]+)(?:\s+|$)/i', $line, $match ) ) {
					return self::unsupported();
				}
				$line = substr( $line, strlen( $match[0] ) );
				$key  = strtoupper( $match[1] );
				if ( 'ALL' === $key ) {
					continue;
				}
				if ( in_array( $key, array( 'SEEN', 'UNSEEN', 'FLAGGED', 'UNFLAGGED' ), true ) ) {
					$tests[] = static fn( array $m ): bool => match ( $key ) {
						'SEEN' => ! empty( $m['isRead'] ),
						'UNSEEN' => empty( $m['isRead'] ),
						'FLAGGED' => 'flagged' === ( $m['flag']['flagStatus'] ?? '' ),
						'UNFLAGGED' => 'flagged' !== ( $m['flag']['flagStatus'] ?? '' ),
					};
					if ( 'SEEN' === $key || 'UNSEEN' === $key ) {
						$filter[] = 'isRead eq ' . ( 'SEEN' === $key ? 'true' : 'false' );
					}
					continue;
				}
				if ( ! preg_match( '/\A(?:"([^"\r\n]*)"|([^\s"]+))(?:\s+|$)/', $line, $arg ) ) {
					return self::unsupported();
				}
				$line  = substr( $line, strlen( $arg[0] ) );
				$value = $arg[2] ?? $arg[1];
				if ( in_array( $key, array( 'SINCE', 'BEFORE', 'ON' ), true ) ) {
					$date = \DateTimeImmutable::createFromFormat( '!j-M-Y', $value, new \DateTimeZone( 'UTC' ) );
					if ( false === $date || false !== \DateTimeImmutable::getLastErrors() ) {
						return self::unsupported();
					}
					$day  = $date->format( 'Y-m-d' );
					$next = $date->modify( '+1 day' )->format( 'Y-m-d' );
					if ( 'BEFORE' !== $key ) {
						$filter[] = "receivedDateTime ge {$day}T00:00:00Z";
						// Search dates can follow the mailbox time zone, so allow a day either side.
						$search[] = 'received>=' . $date->modify( '-1 day' )->format( 'Y-m-d' );
					}
					if ( 'SINCE' !== $key ) {
						$filter[] = 'receivedDateTime lt ' . ( 'ON' === $key ? $next : $day ) . 'T00:00:00Z';
						$search[] = 'received<=' . $next;
					}
					$tests[] = static function ( array $m ) use ( $key, $day ): bool {
						$received = substr( $m['receivedDateTime'] ?? '', 0, 10 );
						return '' !== $received && match ( $key ) {
							'SINCE' => $received >= $day,
							'BEFORE' => $received < $day,
							'ON' => $received === $day,
						};
					};
				} elseif ( in_array( $key, array( 'FROM', 'TO', 'SUBJECT', 'TEXT', 'BODY' ), true ) ) {
					$search['text'][] = ( 'TEXT' === $key ? '' : strtolower( $key ) . ':' ) . self::phrase( $value );
					$tests[] = static fn( array $m ): bool => false !== stripos( match ( $key ) {
						'FROM' => ( $m['from']['emailAddress']['address'] ?? '' ) . ' ' . ( $m['from']['emailAddress']['name'] ?? '' ),
						'TO' => implode( ' ', array_map( static fn( array $r ): string => ( $r['emailAddress']['address'] ?? '' ) . ' ' . ( $r['emailAddress']['name'] ?? '' ), $m['toRecipients'] ?? array() ) ),
						'SUBJECT' => $m['subject'] ?? '',
						'TEXT' => ( $m['subject'] ?? '' ) . ' ' . ( $m['body']['content'] ?? '' ),
						'BODY' => $m['body']['content'] ?? '',
					}, $value );
				} else {
					return self::unsupported();
				}
			}
			$alternatives[] = $tests;
			$searches[]     = $search;
			$filters[]      = $filter;
		}
		$matches = static function ( array $row ) use ( $alternatives ): bool {
			foreach ( $alternatives as $tests ) {
				foreach ( $tests as $test ) {
					if ( ! $test( $row ) ) {
						continue 2;
					}
				}
				return true;
			}
			return empty( $alternatives );
		};
		return array(
			'matches' => $matches,
			'query'   => self::query( $searches, $filters, $keywords ),
		);
	}

	/** Graph cannot combine $search with $filter or $orderby; search results are already newest first. */
	private static function query( array $searches, array $filters, string $keywords ): array {
		$terms = array_map( array( self::class, 'phrase' ), array_filter( array_map( 'trim', explode( ',', $keywords ) ) ) );
		$all   = $terms ? array( '(' . implode( ' OR ', $terms ) . ')' ) : array();
		// Every alternative needs a text term, or searching would drop its matches.
		if ( $searches && count( array_filter( array_column( $searches, 'text' ) ) ) === count( $searches ) ) {
			$any   = array_map( static function ( array $search ): string {
				$text = $search['text'];
				unset( $search['text'] );
				return '(' . implode( ' AND ', array_merge( $text, $search ) ) . ')';
			}, $searches );
			$all[] = '(' . implode( ' OR ', $any ) . ')';
		}
		if ( $all ) {
			return array( '$search' => '"' . str_replace( '"', '\\"', implode( ' AND ', $all ) ) . '"' );
		}
		// Graph requires the $orderby property to come first in $filter.
		$filter = 1 === count( $filters ) ? $filters[0] : array();
		usort( $filter, static fn( string $a, string $b ): int => str_starts_with( $b, 'received' ) <=> str_starts_with( $a, 'received' ) );
		if ( $filter && ! str_starts_with( $filter[0], 'received' ) ) {
			array_unshift( $filter, 'receivedDateTime ge 1900-01-01T00:00:00Z' );
		}
		return array( '$orderby' => 'receivedDateTime desc' ) + ( $filter ? array( '$filter' => implode( ' and ', $filter ) ) : array() );
	}

	private static function phrase( string $value ): string {
		return '"' . trim( str_replace( array( '"', '\\' ), ' ', $value ) ) . '"';
	}

	private static function unsupported(): \WP_Error {
		return new \WP_Error( 'microsoft_search_unsupported', 'Outlook supports ALL, SEEN, UNSEEN, FLAGGED, UNFLAGGED, FROM, TO, SUBJECT, TEXT, BODY, SINCE, BEFORE and ON. Use an array for OR alternatives.', array( 'status' => 400 ) );
	}
}
