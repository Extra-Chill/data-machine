<?php
/**
 * Read-only QuickBooks Online accounting transport.
 *
 * @package DataMachineBusiness
 */

namespace DataMachineBusiness\QuickBooks;

use DataMachine\Core\HttpClient;
use DataMachineBusiness\OAuth\Providers\QuickBooksAuth;

defined( 'ABSPATH' ) || exit;

final class ReadClient {

	public const ENTITIES = array( 'Account', 'Customer', 'Vendor', 'Invoice', 'Purchase', 'Deposit', 'Payment', 'Bill', 'BillPayment', 'JournalEntry', 'Transfer', 'SalesReceipt', 'CreditMemo', 'RefundReceipt', 'VendorCredit' );
	public const REPORTS  = array( 'ProfitAndLoss', 'BalanceSheet', 'GeneralLedger', 'TransactionList' );

	public function __construct( private QuickBooksAuth $auth ) {}

	/**
	 * Accept only known GET routes and construct all query parameters locally.
	 * No caller-supplied URL, raw SQL, headers, operation flags, or body.
	 */
	public function request( string $company, string $method, string $path, array $args = array() ): array|\WP_Error {
		if ( 'GET' !== $method ) {
			return self::refused();
		}
		if ( 'query' === $path ) {
			$params = $this->query_params( $args );
		} elseif ( preg_match( '#\Areports/([a-zA-Z]+)\z#', $path, $parts ) && in_array( $parts[1], self::REPORTS, true ) ) {
			$params = $this->report_params( $parts[1], $args );
		} elseif ( QuickBooksAuth::valid_company( $company ) && 'companyinfo/' . $company === $path && ! $args ) {
			$params = array();
		} elseif ( preg_match( '#\A([a-z]+)/[0-9]{1,32}\z#', $path, $parts ) && in_array( $parts[1], array_map( 'strtolower', self::ENTITIES ), true ) && ! $args ) {
			$params = array();
		} else {
			return self::refused();
		}
		if ( is_wp_error( $params ) ) {
			return $params;
		}
		$connection = $this->auth->get_company_connection( $company );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}
		$url = $connection['host'] . '/v3/company/' . $company . '/' . $path;
		if ( $params ) {
			$url .= '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		}
		$result = HttpClient::get( $url, array(
			'headers'                   => array(
				'Authorization' => 'Bearer ' . $connection['token'],
				'Accept'        => 'application/json',
			),
			'timeout'                   => 30,
			'redirection'               => 0,
			'context'                   => 'QuickBooks read',
			'log_response_body_preview' => false,
		) );
		$data   = $result['success'] ? json_decode( $result['data'], true ) : null;
		if ( ! is_array( $data ) || isset( $data['Fault'] ) ) {
			return new \WP_Error( 'quickbooks_read_failed', __( 'QuickBooks did not return a successful read response.', 'data-machine-business' ), array( 'status' => 502 ) );
		}
		return $data;
	}

	private function query_params( array $args ): array|\WP_Error {
		$entity = $args['entity'] ?? '';
		$start  = $args['start_position'] ?? 1;
		$limit  = $args['limit'] ?? 100;
		if ( ! in_array( $entity, self::ENTITIES, true ) || array_diff( array_keys( $args ), array( 'entity', 'start_position', 'limit', 'uncategorized_accounts' ) )
			|| ! is_int( $start ) || $start < 1 || ! is_int( $limit ) || $limit < 1 || $limit > 1000 ) {
			return self::refused();
		}
		$where = '';
		if ( array_key_exists( 'uncategorized_accounts', $args ) ) {
			if ( 'Account' !== $entity || true !== $args['uncategorized_accounts'] ) {
				return self::refused();
			}
			$where = " WHERE Name IN ('Uncategorized Income', 'Uncategorized Expense', 'Uncategorized Asset')";
		}
		return array( 'query' => "SELECT * FROM {$entity}{$where} STARTPOSITION {$start} MAXRESULTS {$limit}" );
	}

	private function report_params( string $report, array $args ): array|\WP_Error {
		foreach ( $args as $key => $value ) {
			if ( 'account' === $key && 'GeneralLedger' === $report && is_string( $value ) && preg_match( '/\A[0-9]{1,32}(?:,[0-9]{1,32})*\z/', $value ) ) {
				continue;
			}
			if ( ! in_array( $key, array( 'start_date', 'end_date' ), true ) || ! is_string( $value ) || ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $date )
				|| ! checkdate( (int) $date[2], (int) $date[3], (int) $date[1] ) ) {
				return self::refused();
			}
		}
		return $args;
	}

	private static function refused(): \WP_Error {
		return new \WP_Error( 'quickbooks_read_only', __( 'Only supported QuickBooks read endpoints and parameters are allowed.', 'data-machine-business' ), array( 'status' => 400 ) );
	}
}
