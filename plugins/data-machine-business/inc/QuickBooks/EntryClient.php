<?php
/**
 * Transport for the allowlisted accounting writes in an approved batch.
 *
 * @package DataMachineBusiness
 */

namespace DataMachineBusiness\QuickBooks;

use DataMachine\Core\HttpClient;

defined( 'ABSPATH' ) || exit;

final class EntryClient {

	public function __construct( private string $company, private array $connection ) {}

	/** Send a create or sparse update, replaying an ambiguous response once. */
	public function post( string $entity, array $body, string $request_id ): array|\WP_Error {
		if ( ! in_array( $entity, array( 'JournalEntry', 'Purchase', 'Bill', 'Deposit' ), true ) ) {
			return new \WP_Error( 'quickbooks_unsupported_entry', __( 'Unsupported entry type.', 'data-machine-business' ) );
		}
		$params = array( 'requestid' => $request_id );
		if ( 'JournalEntry' !== $entity ) {
			$params['operation'] = 'update';
		}
		$url  = $this->connection['host'] . '/v3/company/' . $this->company . '/' . strtolower( $entity ) . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		$json = wp_json_encode( $body );
		if ( false === $json ) {
			return new \WP_Error( 'quickbooks_encoding_failed', __( 'Could not encode the approved entry.', 'data-machine-business' ) );
		}
		$args      = array(
			'headers'                   => array(
				'Authorization' => 'Bearer ' . $this->connection['token'],
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
			),
			'body'                      => $json,
			'timeout'                   => 30,
			'redirection'               => 0,
			'context'                   => 'QuickBooks approved entry',
			'log_response_body_preview' => false,
		);
		$uncertain = false;
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$response = HttpClient::post( $url, $args );
			$data     = json_decode( (string) ( $response['data'] ?? '' ), true );
			$id       = $data[ $entity ]['Id'] ?? null;
			if ( $response['success'] && ! isset( $data['Fault'] ) && EntryBatch::valid_id( $id ) && ( ! isset( $body['Id'] ) || $body['Id'] === $id ) ) {
				return array( 'id' => $id );
			}
			// A transport failure, gateway error, or unusable success body may hide a committed write.
			$status = (int) ( $response['status_code'] ?? 0 );
			if ( 0 !== $status && $status < 500 && ! $response['success'] ) {
				break;
			}
			$uncertain = true;
		}
		return $uncertain
			? new \WP_Error( 'quickbooks_outcome_unknown', __( 'QuickBooks did not confirm the write after retry. Check QuickBooks before proposing this entry again.', 'data-machine-business' ) )
			: new \WP_Error( 'quickbooks_write_refused', __( 'QuickBooks refused the write. The transaction may have changed, or the accounts or date may not be eligible.', 'data-machine-business' ) );
	}
}
