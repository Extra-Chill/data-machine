<?php
/**
 * Stage a company-scoped accounting batch and apply it only on human approval.
 *
 * @package DataMachineBusiness
 */

namespace DataMachineBusiness\Abilities\QuickBooks;

use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Engine\AI\Actions\PendingActionHandler;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use DataMachineBusiness\OAuth\Providers\QuickBooksAuth;
use DataMachineBusiness\QuickBooks\EntryBatch;
use DataMachineBusiness\QuickBooks\EntryClient;
use DataMachineBusiness\QuickBooks\ReadClient;

defined( 'ABSPATH' ) || exit;

final class QuickBooksEntries {

	private const KIND = 'business_quickbooks_entries';

	public function __construct( private QuickBooksAuth $auth ) {
		add_filter( 'wp_agent_pending_action_handlers', array( $this, 'handlers' ) );
	}

	public function register( array $company ): void {
		$id   = array(
			'type'    => 'string',
			'pattern' => '^[0-9]{1,32}$',
		);
		$date = array(
			'type'    => 'string',
			'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
		);
		$memo = array(
			'type'      => 'string',
			'maxLength' => 4000,
		);
		wp_register_ability( 'datamachine/quickbooks-propose-entries', array(
			'label'               => __( 'Propose QuickBooks entries', 'data-machine-business' ),
			'description'         => __( 'Stage balanced journal entries and account recategorizations for one QuickBooks company. For a recategorization copy the exact transaction SyncToken, TxnDate, PrivateNote (or empty), and complete Line array from a preceding read. Only a human approval sends writes.', 'data-machine-business' ),
			'category'            => 'datamachine-analytics',
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'company', 'entries' ),
				'properties'           => array(
					'company' => $company,
					'entries' => array(
						'type'     => 'array',
						'minItems' => 1,
						'maxItems' => EntryBatch::MAX_ENTRIES,
						'items'    => array(
							'type'  => 'object',
							'oneOf' => array(
								array(
									'type'                 => 'object',
									'additionalProperties' => false,
									'required'             => array( 'type', 'date', 'memo', 'lines' ),
									'properties'           => array(
										'type'  => array(
											'type' => 'string',
											'enum' => array( 'journal' ),
										),
										'date'  => $date,
										'memo'  => $memo,
										'lines' => array(
											'type'     => 'array',
											'minItems' => 2,
											'maxItems' => EntryBatch::MAX_LINES,
											'items'    => array(
												'type'     => 'object',
												'additionalProperties' => false,
												'required' => array( 'account_id', 'amount_cents', 'side' ),
												'properties' => array(
													'account_id' => $id,
													'amount_cents' => array(
														'type' => 'integer',
														'minimum' => 1,
														'maximum' => 999999999,
													),
													'side' => array(
														'type' => 'string',
														'enum' => array( 'Debit', 'Credit' ),
													),
													'memo' => $memo,
												),
											),
										),
									),
								),
								array(
									'type'                 => 'object',
									'additionalProperties' => false,
									'required'             => array( 'type', 'entity', 'id', 'sync_token', 'date', 'memo', 'lines', 'line_id', 'account_id' ),
									'properties'           => array(
										'type'       => array(
											'type' => 'string',
											'enum' => array( 'recategorize' ),
										),
										'entity'     => array(
											'type' => 'string',
											'enum' => EntryBatch::TRANSACTIONS,
										),
										'id'         => $id,
										'sync_token' => $id,
										'date'       => $date,
										'memo'       => $memo,
										'lines'      => array(
											'type'     => 'array',
											'maxItems' => EntryBatch::MAX_LINES,
											'items'    => array( 'type' => 'object' ),
										),
										'line_id'    => $id,
										'account_id' => $id,
									),
								),
							),
						),
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => array( $this, 'can_propose' ),
			'execute_callback'    => array( $this, 'propose' ),
			'meta'                => array( 'show_in_rest' => true ),
		) );
	}

	public function handlers( array $handlers ): array {
		$handlers[ self::KIND ] = new PendingActionHandler(
			$this->apply( ... ),
			static fn(): bool => QuickBooksAuth::can_manage_companies() && current_user_can( 'manage_options' )
		);
		return $handlers;
	}

	public function can_propose( ?array $input = null ): bool {
		$agent_id = (int) PermissionHelper::get_acting_agent_id();
		$allowed  = $agent_id > 0 ? PermissionHelper::can( 'use_tools' ) : QuickBooksAuth::can_manage_companies() && current_user_can( 'manage_options' );
		return $allowed && ( null === $input || ( is_string( $input['company'] ?? null ) && null !== $this->auth->entry_access( $input['company'], $agent_id ) ) );
	}

	public function propose( array $input ): array|\WP_Error {
		if ( ! $this->can_propose( $input ) ) {
			return new \WP_Error( 'quickbooks_access_forbidden', __( 'You need access to this QuickBooks company.', 'data-machine-business' ), array( 'status' => 403 ) );
		}
		$agent_id = (int) PermissionHelper::get_acting_agent_id();
		$access   = $this->auth->entry_access( $input['company'], $agent_id );
		if ( null === $access ) {
			return new \WP_Error( 'quickbooks_access_forbidden', __( 'You need access to this QuickBooks company.', 'data-machine-business' ), array( 'status' => 403 ) );
		}
		$items = EntryBatch::prepare( is_array( $input['entries'] ?? null ) ? $input['entries'] : array() );
		if ( is_wp_error( $items ) ) {
			return $items;
		}
		$preview  = array_column( $items, 'preview' );
		$ids      = EntryBatch::account_ids( $preview );
		$accounts = ( new ReadClient( $this->auth ) )->request( $input['company'], 'GET', 'query', array(
			'entity'      => 'Account',
			'account_ids' => $ids,
			'limit'       => count( $ids ),
		), $access['connection'] );
		if ( is_wp_error( $accounts ) ) {
			return $accounts;
		}
		$accounts = $accounts['QueryResponse']['Account'] ?? array();
		$names    = array();
		foreach ( $accounts as $account ) {
			$names[ $account['Id'] ] = sanitize_text_field( $account['FullyQualifiedName'] ?? $account['Name'] ?? '' );
		}
		$preview = EntryBatch::name_accounts( $preview, array_filter( $names, static fn( string $name ): bool => '' !== $name ) );
		if ( null === $preview ) {
			return new \WP_Error( 'quickbooks_account_unavailable', __( 'An entry uses an account that does not exist or is inactive in this company.', 'data-machine-business' ), array( 'status' => 400 ) );
		}
		$totals = array(
			'Debit'  => 0,
			'Credit' => 0,
		);
		foreach ( $preview as $entry ) {
			$totals['Debit']  += $entry['totals_cents']['Debit'] ?? 0;
			$totals['Credit'] += $entry['totals_cents']['Credit'] ?? 0;
		}
		return PendingActionHelper::stage( array(
			'kind'         => self::KIND,
			'agent_id'     => $agent_id,
			/* translators: 1: entry count, 2: company name, 3: company ID, 4: environment. */
			'summary'      => sprintf( __( 'Post %1$d entries to %2$s (%3$s, %4$s)', 'data-machine-business' ), count( $items ), $access['name'], $access['company'], $access['environment'] ),
			'preview_data' => array_diff_key( $access, array( 'connection' => true ) ) + array(
				'entries'              => $preview,
				'journal_totals_cents' => $totals,
			),
			'apply_input'  => array(
				'company'    => $access['company'],
				'connection' => $access['connection'],
				'items'      => $items,
			),
		) );
	}

	private function apply( array $input, WP_Agent_Pending_Action $action, string $resolver ): array {
		$company    = $input['company'];
		$agent      = (int) substr( $action->get_agent() ?? '', strlen( 'agent:' ) );
		$access     = $this->auth->entry_access( $company, $agent );
		$reader     = new ReadClient( $this->auth );
		$failure    = null;
		$closing    = null;
		$connection = null;
		if ( ! QuickBooksAuth::can_manage_companies() || ! current_user_can( 'manage_options' ) || PendingActionHelper::user_principal( get_current_user_id() ) !== $resolver
			|| ( $access['connection'] ?? null ) !== $input['connection'] ) {
			$failure = 'quickbooks_access_changed';
		} else {
			$connection = $this->auth->get_company_connection( $company );
			if ( is_wp_error( $connection ) || $connection['connection'] !== $input['connection'] ) {
				$failure = 'quickbooks_connection_unavailable';
			} else {
				$prefs      = $reader->request( $company, 'GET', 'preferences', array(), $input['connection'] );
				$accounting = is_array( $prefs ) ? ( $prefs['Preferences']['AccountingInfoPrefs'] ?? null ) : null;
				$closing    = $accounting['BookCloseDate'] ?? null;
				if ( ! is_array( $accounting ) || ( null !== $closing && '' !== $closing && ! EntryBatch::valid_date( $closing ) ) ) {
					$failure = 'quickbooks_closing_date_unavailable';
				}
				$writer = new EntryClient( $company, $connection );
			}
		}
		$result = array(
			'company'     => $company,
			'approved_by' => $resolver,
			'posted'      => array(),
			'failed'      => array(),
		);
		foreach ( $input['items'] as $index => $item ) {
			$item_result = array(
				'index'  => $index,
				'entity' => $item['entity'],
				'id'     => $item['body']['Id'] ?? null,
			);
			$code        = $failure;
			$original    = array();
			if ( null === $code && $closing && $item['date'] <= $closing ) {
				$code = 'quickbooks_closed_period';
			}
			if ( null === $code && isset( $item['snapshot'] ) ) {
				$current = $reader->request( $company, 'GET', strtolower( $item['entity'] ) . '/' . $item['body']['Id'], array(), $input['connection'] );
				if ( is_wp_error( $current ) ) {
					$code = 'quickbooks_transaction_unavailable';
				} elseif ( ! EntryBatch::matches( $item, $current[ $item['entity'] ] ?? null ) ) {
					$code = 'quickbooks_transaction_changed';
				} else {
					$original = $current[ $item['entity'] ];
				}
			}
			if ( null === $code ) {
				// UUID plus item index fits Intuit's 50-character requestid limit.
				$request_id = $action->get_action_id() . '-' . $index;
				// QuickBooks can refuse a partial update that omits required fields, so send the transaction just verified, changed only as approved.
				$body   = $item['body'] + $original;
				$posted = $writer->post( $item['entity'], $body, $request_id );
				if ( ! is_wp_error( $posted ) ) {
					$result['posted'][] = $posted + $item_result;
					continue;
				}
				$code = $posted->get_error_code();
			}
			$result['failed'][] = $item_result + array( 'code' => $code );
		}
		return $result;
	}
}
