<?php
/**
 * Company-scoped QuickBooks reads and admin-managed read grants.
 *
 * @package DataMachineBusiness
 */

namespace DataMachineBusiness\Abilities\QuickBooks;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachineBusiness\OAuth\Providers\QuickBooksAuth;
use DataMachineBusiness\QuickBooks\ReadClient;

defined( 'ABSPATH' ) || exit;

final class QuickBooksAbilities {

	private QuickBooksEntries $entries;

	public function __construct( private QuickBooksAuth $auth ) {
		$this->entries = new QuickBooksEntries( $auth );
		AbilityRegistration::on_abilities_api_init( array( $this, 'register' ) );
	}

	public function register(): void {
		$company = array(
			'type'        => 'string',
			'pattern'     => '^[0-9]{1,32}$',
			'description' => __( 'Explicit QuickBooks company (realm) ID.', 'data-machine-business' ),
		);
		$date    = array(
			'type'    => 'string',
			'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2}$',
		);
		$this->entries->register( $company );
		wp_register_ability( 'datamachine/quickbooks-read', array(
			'label'               => __( 'Read QuickBooks Online', 'data-machine-business' ),
			'description'         => __( 'Read company details, query or read an entity (including invoices and transactions), run a report, or list posted uncategorized transactions in one connected company.', 'data-machine-business' ),
			'category'            => 'datamachine-analytics',
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'company', 'action' ),
				'properties'           => array(
					'company'        => $company,
					'action'         => array(
						'type' => 'string',
						'enum' => array( 'company_info', 'query', 'entity', 'report', 'uncategorized_transactions' ),
					),
					'entity'         => array(
						'type' => 'string',
						'enum' => ReadClient::ENTITIES,
					),
					'id'             => array(
						'type'    => 'string',
						'pattern' => '^[0-9]{1,32}$',
					),
					'report'         => array(
						'type' => 'string',
						'enum' => ReadClient::REPORTS,
					),
					'limit'          => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 1000,
					),
					'start_position' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'start_date'     => $date,
					'end_date'       => $date,
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => array( $this, 'can_read' ),
			'execute_callback'    => array( $this, 'read' ),
			'meta'                => array( 'show_in_rest' => true ),
		) );
		wp_register_ability( 'datamachine/quickbooks-companies', array(
			'label'               => __( 'List QuickBooks companies', 'data-machine-business' ),
			'description'         => __( 'List connected QuickBooks companies you can read. Use the returned company ID for QuickBooks reads.', 'data-machine-business' ),
			'category'            => 'datamachine-analytics',
			'input_schema'        => array(
				'type'                 => 'object',
				'default'              => array(),
				'additionalProperties' => false,
				'properties'           => array(),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'required'   => array( 'companies' ),
				'properties' => array(
					'companies' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'required'   => array( 'company', 'name', 'environment' ),
							'properties' => array(
								'company'     => $company,
								'name'        => array( 'type' => 'string' ),
								'environment' => array( 'type' => 'string' ),
								'agent_ids'   => array(
									'type'  => 'array',
									'items' => array( 'type' => 'integer' ),
								),
							),
						),
					),
				),
			),
			'permission_callback' => array( $this, 'can_list_companies' ),
			'execute_callback'    => fn(): array => array( 'companies' => $this->auth->list_companies() ),
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		) );
		wp_register_ability( 'datamachine/quickbooks-grant', array(
			'label'               => __( 'Manage QuickBooks company access', 'data-machine-business' ),
			'description'         => __( 'Grant or revoke read or write access to one connected company for an agent. Defaults to read.', 'data-machine-business' ),
			'category'            => 'datamachine-analytics',
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'company', 'agent_id', 'grant' ),
				'properties'           => array(
					'company'   => $company,
					'agent_id'  => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'grant'     => array( 'type' => 'boolean' ),
					'operation' => array(
						'type'    => 'string',
						'enum'    => array( 'read', 'write' ),
						'default' => 'read',
					),
				),
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => array( QuickBooksAuth::class, 'can_manage_companies' ),
			'execute_callback'    => array( $this, 'grant' ),
			'meta'                => array( 'show_in_rest' => true ),
		) );
	}

	public function can_read( $input = null ): bool {
		// Discovery probes have no company input. Execution always checks a grant.
		if ( null === $input ) {
			return $this->can_list_companies();
		}
		return is_string( $input['company'] ?? null ) && $this->auth->can_read_company( $input['company'] );
	}

	public function can_list_companies(): bool {
		return PermissionHelper::get_acting_agent_id() ? PermissionHelper::can( 'use_tools' ) : QuickBooksAuth::can_manage_companies();
	}

	public function read( array $input ): array|\WP_Error {
		$company = $input['company'] ?? '';
		$client  = new ReadClient( $this->auth );
		$dates   = array_intersect_key( $input, array_flip( array( 'start_date', 'end_date' ) ) );
		$data    = match ( $input['action'] ?? '' ) {
			'company_info'              => $client->request( $company, 'GET', 'companyinfo/' . $company ),
			'query'                     => $client->request( $company, 'GET', 'query', array_intersect_key( $input, array_flip( array( 'entity', 'start_position', 'limit' ) ) ) ),
			'entity'                    => $client->request( $company, 'GET', strtolower( $input['entity'] ?? '' ) . '/' . ( $input['id'] ?? '' ) ),
			'report'                    => $client->request( $company, 'GET', 'reports/' . ( $input['report'] ?? '' ), $dates ),
			'uncategorized_transactions' => $this->uncategorized( $client, $company, $dates ),
			default                     => new \WP_Error( 'quickbooks_invalid_action', __( 'Choose a supported QuickBooks read action.', 'data-machine-business' ) ),
		};
		return is_wp_error( $data ) ? $data : array(
			'company' => $company,
			'data'    => $data,
		);
	}

	private function uncategorized( ReadClient $client, string $company, array $dates ): array|\WP_Error {
		$accounts = $client->request( $company, 'GET', 'query', array(
			'entity'                 => 'Account',
			'uncategorized_accounts' => true,
		) );
		if ( is_wp_error( $accounts ) ) {
			return $accounts;
		}
		$ids = array_column( $accounts['QueryResponse']['Account'] ?? array(), 'Id' );
		if ( ! $ids ) {
			return array(
				'account_ids' => array(),
				'Rows'        => array(),
			);
		}
		$report = $client->request( $company, 'GET', 'reports/GeneralLedger', $dates + array( 'account' => implode( ',', $ids ) ) );
		return is_wp_error( $report ) ? $report : array( 'account_ids' => $ids ) + $report;
	}

	public function grant( array $input ): array|\WP_Error {
		if ( ! QuickBooksAuth::can_manage_companies() ) {
			return new \WP_Error( 'quickbooks_grant_forbidden', __( 'You cannot manage QuickBooks access.', 'data-machine-business' ), array( 'status' => 403 ) );
		}
		$agent   = (int) ( $input['agent_id'] ?? 0 );
		$company = $input['company'] ?? '';
		$grant   = $input['grant'] ?? null;
		if ( ! is_bool( $grant ) || $agent <= 0 || ( $grant && ! ( new Agents() )->get_agent( $agent ) ) ) {
			return new \WP_Error( 'quickbooks_grant_invalid', __( 'Specify an agent and whether to grant or revoke access.', 'data-machine-business' ) );
		}
		$operation = $input['operation'] ?? 'read';
		if ( ! in_array( $operation, array( 'read', 'write' ), true ) ) {
			return new \WP_Error( 'quickbooks_grant_invalid', __( 'Specify read or write access.', 'data-machine-business' ) );
		}
		$result = $this->auth->set_agent_grant( $company, $agent, $grant, $operation );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $result ? array(
			'company'  => $company,
			'agent_id' => $agent,
			'granted'  => $grant,
		)
			: new \WP_Error( 'quickbooks_grant_failed', __( 'Could not update the grant for this QuickBooks company.', 'data-machine-business' ) );
	}
}
