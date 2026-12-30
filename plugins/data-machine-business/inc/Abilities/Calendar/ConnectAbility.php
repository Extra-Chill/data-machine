<?php
/** Registers a provider-specific mail and calendar sign-in ability. @package DataMachineBusiness */

namespace DataMachineBusiness\Abilities\Calendar;

use DataMachineBusiness\OAuth\ConnectionOwner;

defined( 'ABSPATH' ) || exit;

final class ConnectAbility {

	public static function register( string $provider, string $label, string $email_description, \Closure $connect ): void {
		wp_register_ability( 'datamachine/' . $provider . '-connect', array(
			'label'               => 'Connect ' . $label,
			'description'         => "Return a $label sign-in URL for a named connection with selected mail and/or calendar features and an email address when applicable.",
			'category'            => 'datamachine-auth',
			'input_schema'        => array(
				'type'                 => 'object',
				'required'             => array( 'connection', 'features' ),
				'properties'           => array(
					'connection' => array(
						'type'    => 'string',
						'pattern' => '^[a-z0-9][a-z0-9._-]{0,63}$',
					),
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
						'description' => $email_description,
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array( 'type' => 'object' ),
			'permission_callback' => array( ConnectionOwner::class, 'can_connect' ),
			'execute_callback'    => static fn( array $input ) => $connect( $input['connection'], $input['features'], $input['email'] ?? '' ),
			'meta'                => array( 'show_in_rest' => true ),
		) );
	}
}
