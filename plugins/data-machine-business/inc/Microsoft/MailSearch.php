<?php
/** Translate the supported subset of IMAP search to predicates over Graph messages. @package DataMachineBusiness */

namespace DataMachineBusiness\Microsoft;

defined( 'ABSPATH' ) || exit;

final class MailSearch {

	public static function compile( string|array $criteria ): callable|\WP_Error {
		$alternatives = array();
		foreach ( (array) $criteria as $line ) {
			$tests = array();
			$line  = trim( $line );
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
					$day     = $date->format( 'Y-m-d' );
					$tests[] = static function ( array $m ) use ( $key, $day ): bool {
						$received = substr( $m['receivedDateTime'] ?? '', 0, 10 );
						return '' !== $received && match ( $key ) {
							'SINCE' => $received >= $day,
							'BEFORE' => $received < $day,
							'ON' => $received === $day,
						};
					};
				} elseif ( in_array( $key, array( 'FROM', 'TO', 'SUBJECT', 'TEXT', 'BODY' ), true ) ) {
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
		}
		return static function ( array $row ) use ( $alternatives ): bool {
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
	}

	private static function unsupported(): \WP_Error {
		return new \WP_Error( 'microsoft_search_unsupported', 'Outlook supports ALL, SEEN, UNSEEN, FLAGGED, UNFLAGGED, FROM, TO, SUBJECT, TEXT, BODY, SINCE, BEFORE and ON. Use an array for OR alternatives.', array( 'status' => 400 ) );
	}
}
