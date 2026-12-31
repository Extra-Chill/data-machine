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

	public const HOSTS = array(
		'sandbox'    => 'https://sandbox-quickbooks.api.intuit.com',
		'production' => 'https://quickbooks.api.intuit.com',
	);

	public const ENTITIES = array( 'Account', 'Customer', 'Vendor', 'Invoice', 'Purchase', 'Deposit', 'Payment', 'Bill', 'BillPayment', 'JournalEntry', 'Transfer', 'SalesReceipt', 'CreditMemo', 'RefundReceipt', 'VendorCredit' );
	public const REPORTS  = array( 'ProfitAndLoss', 'BalanceSheet', 'GeneralLedger', 'TransactionList' );

	public function __construct( private QuickBooksAuth $auth ) {}

	/**
	 * Accept only known GET routes and construct all query parameters locally.
	 * No caller-supplied URL, raw SQL, headers, operation flags, or body.
	 */
	public function request( string $company, string $method, string $path, array $args = array(), ?string $expected_connection = null ): array|\WP_Error {
		if ( 'GET' !== $method ) {
			return self::refused();
		}
		$is_company_info = QuickBooksAuth::valid_company( $company ) && 'companyinfo/' . $company === $path && ! $args;
		if ( 'preferences' === $path && ! $args ) {
			$params = array();
		} elseif ( 'query' === $path ) {
			$params = $this->query_params( $args );
		} elseif ( preg_match( '#\Areports/([a-zA-Z]+)\z#', $path, $parts ) && in_array( $parts[1], self::REPORTS, true ) ) {
			$params = $this->report_params( $parts[1], $args );
		} elseif ( $is_company_info ) {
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
		if ( null !== $expected_connection && $expected_connection !== $connection['connection'] ) {
			return new \WP_Error( 'quickbooks_connection_changed', __( 'The QuickBooks connection no longer matches the approved batch.', 'data-machine-business' ) );
		}
		$data = self::fetch( $company, $connection['host'], $connection['token'], $path, $params );
		if ( $is_company_info ) {
			$this->auth->backfill_company_name( $company, $connection['connection'], self::company_name( $data ) );
		}
		return $data;
	}

	/** Fetch details with a token just exchanged by the OAuth callback. */
	public static function fetch_company_info( string $company, string $environment, string $token ): array|\WP_Error {
		if ( ! QuickBooksAuth::valid_company( $company ) || ! isset( self::HOSTS[ $environment ] ) ) {
			return self::refused();
		}
		return self::fetch( $company, self::HOSTS[ $environment ], $token, 'companyinfo/' . $company, array() );
	}

	public static function company_name( array|\WP_Error $data ): string {
		$name = is_array( $data ) ? ( $data['CompanyInfo']['CompanyName'] ?? null ) : null;
		return is_string( $name ) ? sanitize_text_field( $name ) : '';
	}

	private static function fetch( string $company, string $host, string $token, string $path, array $params ): array|\WP_Error {
		$url = $host . '/v3/company/' . $company . '/' . $path;
		if ( $params ) {
			$url .= '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		}
		$result = HttpClient::get( $url, array(
			'headers'                   => array(
				'Authorization' => 'Bearer ' . $token,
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
		if ( ! in_array( $entity, self::ENTITIES, true ) || array_diff( array_keys( $args ), array( 'entity', 'start_position', 'limit', 'uncategorized_accounts', 'account_ids' ) )
			|| ! is_int( $start ) || $start < 1 || ! is_int( $limit ) || $limit < 1 || $limit > 1000 ) {
			return self::refused();
		}
		$where = '';
		if ( array_key_exists( 'uncategorized_accounts', $args ) ) {
			if ( 'Account' !== $entity || true !== $args['uncategorized_accounts'] ) {
				return self::refused();
			}
			$where = " WHERE Name IN ('Uncategorized Income', 'Uncategorized Expense', 'Uncategorized Asset')";
		} elseif ( array_key_exists( 'account_ids', $args ) ) {
			$ids = $args['account_ids'];
			if ( 'Account' !== $entity || ! is_array( $ids ) || ! $ids || array_filter( $ids, array( EntryBatch::class, 'valid_id' ) ) !== $ids ) {
				return self::refused();
			}
			$where = " WHERE Id IN ('" . implode( "', '", $ids ) . "')";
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
