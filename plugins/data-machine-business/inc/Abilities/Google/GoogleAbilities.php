<?php
/** Connection management and read-only calendar abilities. @package DataMachineBusiness */

namespace DataMachineBusiness\Abilities\Google;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachineBusiness\Calendar\CalendarRange;
use DataMachineBusiness\Google\Calendar;
use DataMachineBusiness\OAuth\Providers\GoogleAuth;

defined( 'ABSPATH' ) || exit;

final class GoogleAbilities {

	public function __construct( private GoogleAuth $auth ) {
		AbilityRegistration::on_abilities_api_init( array( $this, 'register' ) );
	}

	public function register(): void {
		$name      = array(
			'type'    => 'string',
			'pattern' => '^[a-z0-9][a-z0-9._-]{0,63}$',
		);
		$condition = array( GoogleAuth::class, 'can_connect' );
		$this->register_ability( 'google-connect', 'Connect Google', 'Start Google sign-in for a named connection with only the selected features.', array( 'connection', 'features' ), array(
			'connection' => $name,
			'features'   => array(
				'type'     => 'array',
				'minItems' => 1,
				'maxItems' => 2,
				'items'    => array(
					'type' => 'string',
					'enum' => array( 'mail', 'calendar' ),
				),
			),
			'email'      => array(
				'type'        => 'string',
				'maxLength'   => 254,
				'description' => 'Optional email hint for the Google sign-in screen.',
			),
		), $condition, fn( array $input ) => $this->auth->begin_connection( $input['connection'], $input['features'], $input['email'] ?? '' ) );
		$this->register_ability( 'google-calendar-grant', 'Manage Google calendar access', 'Grant or revoke an agent’s read access to your named calendar.', array( 'connection', 'agent_id', 'grant' ), array(
			'connection' => $name,
			'agent_id'   => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'grant'      => array( 'type' => 'boolean' ),
		), $condition, array( $this, 'grant' ) );
		$range    = CalendarRange::schema( $name );
		$can_read = fn( $input = null ): bool => $this->can_read( $input );
		$this->register_ability( 'google-calendar-events', 'List Google calendar events', 'List occurrences and exceptions on the connected default calendar in a date range.', array_keys( $range ), $range, $can_read, fn( array $input ) => $this->read( $input, false ) );
		$this->register_ability( 'google-calendar-availability', 'Check Google calendar availability', 'Return merged busy and free intervals for the connected default calendar in a date range.', array_keys( $range ), $range, $can_read, fn( array $input ) => $this->read( $input, true ) );
	}

	private function register_ability( string $slug, string $label, string $description, array $required, array $properties, callable $permission, callable $execute ): void {
		wp_register_ability( 'datamachine/' . $slug, array(
			'label'               => $label,
			'description'         => $description,
			'category'            => 'datamachine-auth',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => $required,
				'properties'           => $properties,
				'additionalProperties' => false,
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => $permission,
			'execute_callback'    => $execute,
			'meta'                => array( 'show_in_rest' => true ),
		) );
	}

	private function can_read( $input ): bool {
		if ( ! ( PermissionHelper::get_acting_agent_id() ? PermissionHelper::can( 'use_tools' ) : GoogleAuth::can_connect() ) ) {
			return false;
		}
		return null === $input || ! is_wp_error( $this->auth->calendar_client( $input['connection'] ?? '' ) );
	}

	public function read( array $input, bool $availability ): array|\WP_Error {
		if ( ! $this->can_read( null ) ) {
			return new \WP_Error( 'google_calendar_forbidden', 'Calendar access is not authorized.', array( 'status' => 403 ) );
		}
		$client = $this->auth->calendar_client( $input['connection'] ?? '' );
		return is_wp_error( $client ) ? $client : ( new Calendar( $client ) )->read( $input, $availability );
	}

	public function grant( array $input ): array|\WP_Error {
		if ( ! GoogleAuth::can_connect() ) {
			return new \WP_Error( 'google_grant_forbidden', 'Only the connection owner can manage calendar grants.', array( 'status' => 403 ) );
		}
		if ( $input['grant'] && ! ( new Agents() )->get_agent( $input['agent_id'] ) ) {
			return new \WP_Error( 'google_agent_missing', 'Specify an existing agent.' );
		}
		$result = $this->auth->set_calendar_grant( $input['connection'], $input['agent_id'], $input['grant'] );
		return is_wp_error( $result ) ? $result : ( $result ? array( 'granted' => $input['grant'] ) : new \WP_Error( 'google_grant_failed', 'The calendar grant could not be saved.' ) );
	}
}
