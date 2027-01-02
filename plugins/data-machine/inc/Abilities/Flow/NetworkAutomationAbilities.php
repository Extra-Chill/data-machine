<?php
/**
 * See and change the automations of several sites of a network from one of them, when its sites
 * work together (see SiteRequest).
 *
 * Each automation belongs to one site, which says what it does and who may change it. On a single
 * site this lists that site's own.
 *
 * @package DataMachine\Abilities\Flow
 */

namespace DataMachine\Abilities\Flow;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Network\SiteRequest;

defined( 'ABSPATH' ) || exit;

final class NetworkAutomationAbilities {

	/** What run-on-site may run there. */
	private const ABILITIES = array(
		'datamachine/add-another-automation',
		'datamachine/create-automation',
		'datamachine/get-automation-options',
		'datamachine/get-flows',
		'datamachine/pause-flow',
		'datamachine/resume-flow',
		'datamachine/run-flow',
		'datamachine/delete-flow',
		'datamachine/update-flow',
		'datamachine/update-flow-step',
	);

	public function __construct() {
		AbilityRegistration::on_abilities_api_init( array( self::class, 'register' ) );
		SiteRequest::allow( 'automations/list', static fn(): array|\WP_Error => self::own() );
		SiteRequest::allow( 'automations/run', static fn( array $input ): mixed => self::execute( $input ) );
	}

	public static function register(): void {
		$site = array(
			'type'        => 'string',
			'description' => 'Address of a site in this network, such as "news.example.com".',
		);
		wp_register_ability(
			'datamachine/list-automations',
			array(
				'label'               => 'List Automations',
				'description'         => 'List the automations of this site and, on a network whose sites work together, of the other sites where the current user may manage them: what each reads, does and sends where, with its schedule and last run.',
				'category'            => 'datamachine-flow',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'network' => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => 'Whether to include other sites. They are only there when the network\'s sites work together.',
						),
					),
					'default'    => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'sites' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'site'        => array( 'type' => 'string' ),
									'name'        => array( 'type' => 'string' ),
									'editor'      => array( 'type' => 'string' ),
									'automations' => array( 'type' => 'array' ),
									'error'       => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'execute_callback'    => array( self::class, 'listAll' ),
				'permission_callback' => array( PermissionHelper::class, 'can_manage' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array( 'readonly' => true ),
				),
			)
		);
		wp_register_ability(
			'datamachine/run-on-site',
			array(
				'label'               => 'Run on Another Site',
				'description'         => 'Run one of the abilities that read or change automations on another site of this network, as the current user. That site checks what they may do.',
				'category'            => 'datamachine-flow',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'site', 'ability', 'input' ),
					'properties' => array(
						'site'    => $site,
						'ability' => array(
							'type' => 'string',
							'enum' => self::ABILITIES,
						),
						'input'   => array(
							'type'        => 'object',
							'description' => 'The ability\'s input.',
						),
					),
				),
				'execute_callback'    => array( self::class, 'runOnSite' ),
				'permission_callback' => array( PermissionHelper::class, 'can_manage' ),
				'meta'                => array( 'show_in_rest' => true ),
			)
		);
	}

	/** Every site's automations. One that doesn't answer is still named, so nobody takes it for empty. */
	public static function listAll( array $input = array() ): array|\WP_Error {
		$own = self::own();
		if ( is_wp_error( $own ) ) {
			return $own;
		}
		$listed = array( $own );
		foreach ( false === ( $input['network'] ?? true ) ? array() : SiteRequest::sites() as $blog_id => $site ) {
			if ( ! self::hasAny( $blog_id ) ) {
				continue;
			}
			$theirs = SiteRequest::run( $blog_id, 'automations/list', array() );
			if ( is_wp_error( $theirs ) && 'forbidden' === $theirs->get_error_code() ) {
				continue;
			}
			$listed[] = is_wp_error( $theirs )
				? $site + array(
					'automations' => array(),
					'error'       => $theirs->get_error_message(),
				)
				: (array) $theirs;
		}
		return array( 'sites' => $listed );
	}

	/** @param array{site:string,ability:string,input:array} $input Ability input. */
	public static function runOnSite( array $input ): mixed {
		$blog_id = SiteRequest::find( $input['site'] );
		if ( 0 === $blog_id ) {
			return new \WP_Error( 'site_not_found', 'This network has no such site.', array( 'status' => 404 ) );
		}
		$request = array(
			'ability' => $input['ability'],
			'input'   => (array) $input['input'],
		);
		return get_current_blog_id() === $blog_id ? self::execute( $request ) : SiteRequest::run( $blog_id, 'automations/run', $request );
	}

	private static function execute( array $request ): mixed {
		$ability = in_array( $request['ability'], self::ABILITIES, true ) ? wp_get_ability( $request['ability'] ) : null;
		return $ability ? $ability->execute( $request['input'] ) : new \WP_Error( 'ability_not_found', 'That cannot be run on another site.', array( 'status' => 400 ) );
	}

	/** The automations of the site this runs on. */
	private static function own(): array|\WP_Error {
		if ( ! PermissionHelper::can_manage() ) {
			return new \WP_Error( 'forbidden', 'You may not manage automations on this site.', array( 'status' => 403 ) );
		}
		$flows = wp_get_ability( 'datamachine/get-flows' )->execute(
			array(
				'per_page'    => 0,
				'output_mode' => 'overview',
			)
		);
		return is_wp_error( $flows ) ? $flows : array(
			'site'        => SiteRequest::address( home_url() ),
			'name'        => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			// The page that edits the steps of each.
			'editor'      => admin_url( 'admin.php?page=datamachine-pipelines' ),
			'automations' => $flows['flows'],
		);
	}

	/** Whether a site has automations, so the others aren't asked. */
	private static function hasAny( int $blog_id ): bool {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( $blog_id ) . Flows::TABLE_NAME;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) )
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			&& null !== $wpdb->get_var( $wpdb->prepare( 'SELECT flow_id FROM %i LIMIT 1', $table ) );
	}
}
