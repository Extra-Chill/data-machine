<?php
/** Translate the mailbox search contract to Gmail message search operators. @package DataMachineBusiness */

namespace DataMachineBusiness\Google;

defined( 'ABSPATH' ) || exit;

final class MailSearch {

	public static function query( string|array $criteria ): string|\WP_Error {
		$alternatives = array();
		foreach ( (array) $criteria as $line ) {
			$terms = array();
			$line  = trim( $line );
			while ( '' !== $line ) {
				if ( ! preg_match( '/\A([A-Z]+)(?:\s+|$)/i', $line, $key ) ) {
					return self::unsupported();
				}
				$line = substr( $line, strlen( $key[0] ) );
				$kind = strtoupper( $key[1] );
				$flag = match ( $kind ) {
					'ALL' => '',
					'SEEN' => 'is:read',
					'UNSEEN' => 'is:unread',
					'FLAGGED' => 'is:starred',
					'UNFLAGGED' => '-is:starred',
					default => null,
				};
				if ( null !== $flag ) {
					if ( '' !== $flag ) {
						$terms[] = $flag;
					}
					continue;
				}
				if ( ! preg_match( '/\A(?:"([^"\r\n]+)"|([^\s"]+))(?:\s+|$)/', $line, $arg ) || str_contains( $arg[0], '\\' ) ) {
					return self::unsupported();
				}
				$line  = substr( $line, strlen( $arg[0] ) );
				$value = $arg[2] ?? $arg[1];
				if ( in_array( $kind, array( 'SINCE', 'BEFORE', 'ON' ), true ) ) {
					$date = \DateTimeImmutable::createFromFormat( '!j-M-Y', $value, new \DateTimeZone( 'UTC' ) );
					if ( false === $date || false !== \DateTimeImmutable::getLastErrors() ) {
						return self::unsupported();
					}
					if ( 'BEFORE' !== $kind ) {
						$terms[] = 'after:' . $date->getTimestamp();
					}
					if ( 'SINCE' !== $kind ) {
						$terms[] = 'before:' . ( 'ON' === $kind ? $date->modify( '+1 day' ) : $date )->getTimestamp();
					}
				} elseif ( in_array( $kind, array( 'FROM', 'TO', 'SUBJECT', 'TEXT' ), true ) ) {
					$terms[] = ( 'TEXT' === $kind ? '' : strtolower( $kind ) . ':' ) . '"' . $value . '"';
				} else {
					return self::unsupported();
				}
			}
			if ( ! $terms ) {
				return '';
			}
			$alternatives[] = implode( ' ', $terms );
		}
		return count( $alternatives ) > 1 ? '{(' . implode( ') (', $alternatives ) . ')}' : ( $alternatives[0] ?? '' );
	}

	private static function unsupported(): \WP_Error {
		return new \WP_Error( 'google_mail_search_unsupported', 'Gmail supports ALL, SEEN, UNSEEN, FLAGGED, UNFLAGGED, FROM, TO, SUBJECT, TEXT, SINCE, BEFORE and ON. Use an array for OR alternatives.', array( 'status' => 400 ) );
	}
}
