<?php
/** Provider-neutral calendar reads and agent grants. @package DataMachineBusiness */

namespace DataMachineBusiness\Abilities\Calendar;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachineBusiness\Calendar\CalendarRange;
use DataMachineBusiness\OAuth\ConnectionOwner;

defined( 'ABSPATH' ) || exit;

final class CalendarAbilities {

	public function __construct() {
		AbilityRegistration::on_abilities_api_init( array( $this, 'register' ) );
	}

	public function register(): void {
		$name     = array(
			'type'    => 'string',
			'pattern' => '^[a-z0-9][a-z0-9._-]{0,63}$',
		);
		$provider = array(
			'provider' => array(
				'type'        => 'string',
				'description' => 'Optional calendar provider slug, e.g. google or microsoft.',
			),
		);
		$range    = CalendarRange::schema( $name );
		$can_read = array( self::class, 'can_read' );
		$this->register_ability( 'calendar-events', 'List calendar events', 'Return event occurrences and exceptions on the named connection’s default calendar for a date range and time zone, with an optional provider.', array_keys( $range ), $range + $provider, $can_read, fn( array $input ) => $this->read( $input, false ) );
		$this->register_ability( 'calendar-availability', 'Check calendar availability', 'Return merged busy and free intervals on the named connection’s default calendar for a date range and time zone, with an optional provider.', array_keys( $range ), $range + $provider, $can_read, fn( array $input ) => $this->read( $input, true ) );
		$this->register_ability( 'calendar-grant', 'Manage calendar access', 'Grant or revoke an agent’s read access to a named calendar connection using an agent ID, grant flag and optional provider. Returns the granted status.', array( 'connection', 'agent_id', 'grant' ), array(
			'connection' => $name,
			'agent_id'   => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'grant'      => array( 'type' => 'boolean' ),
		) + $provider, array( ConnectionOwner::class, 'can_connect' ), array( $this, 'grant' ), false );
	}

	private function register_ability( string $slug, string $label, string $description, array $required, array $properties, callable $permission, callable $execute, bool $only_reads = true ): void {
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
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => $only_reads ),
			),
		) );
	}

	public static function can_read(): bool {
		return PermissionHelper::get_acting_agent_id() ? PermissionHelper::can( 'use_tools' ) : ConnectionOwner::can_connect();
	}

	/** Resolve only visible connections, so an ungranted match cannot cause ambiguity. */
	private function resolve( array $input ): array|\WP_Error {
		/**
		 * Filter calendar adapters by provider slug. Each supplies three callbacks:
		 * `connection` (whether a name has a calendar, or null if the caller can't
		 * see it), `reader` and `grant`.
		 */
		$providers = apply_filters( 'datamachine_calendar_providers', array() );
		$providers = isset( $input['provider'] ) ? array_intersect_key( $providers, array( $input['provider'] => true ) ) : $providers;
		$found     = array_map( static fn( array $provider ): ?bool => $provider['connection']( $input['connection'] ?? '' ), $providers );
		// A mail-only connection matters only when no calendar has the name.
		$matches = array_intersect_key( $providers, in_array( true, $found, true ) ? array_filter( $found ) : array_filter( $found, 'is_bool' ) );
		if ( count( $matches ) > 1 ) {
			return new \WP_Error( 'calendar_connection_ambiguous', sprintf( 'This calendar connection matches multiple providers (%s). Specify the provider.', implode( ', ', array_keys( $matches ) ) ), array( 'status' => 400 ) );
		}
		return $matches ? reset( $matches ) : $this->forbidden();
	}

	private function forbidden(): \WP_Error {
		return new \WP_Error( 'calendar_connection_forbidden', 'This calendar connection is not available to the caller.', array( 'status' => 403 ) );
	}

	public function read( array $input, bool $availability ): array|\WP_Error {
		if ( ! self::can_read() ) {
			return $this->forbidden();
		}
		$provider = $this->resolve( $input );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}
		$reader = $provider['reader']( $input['connection'] );
		return is_wp_error( $reader ) ? $reader : $reader->read( $input, $availability );
	}

	public function grant( array $input ): array|\WP_Error {
		if ( ! ConnectionOwner::can_connect() ) {
			return $this->forbidden();
		}
		$provider = $this->resolve( $input );
		if ( is_wp_error( $provider ) ) {
			return $provider;
		}
		if ( $input['grant'] && ! ( new Agents() )->get_agent( $input['agent_id'] ) ) {
			return new \WP_Error( 'calendar_agent_missing', 'Specify an existing agent.' );
		}
		$result = $provider['grant']( $input['connection'], $input['agent_id'], $input['grant'] );
		return is_wp_error( $result ) ? $result : ( $result ? array( 'granted' => $input['grant'] ) : new \WP_Error( 'calendar_grant_failed', 'The calendar grant could not be saved.' ) );
	}
}
