<?php
/**
 * Compare all existing email registrations against the immutable pre-feature contract.
 *
 * Fixture captured from inc/Abilities/Email/EmailAbilities.php at
 * 5a8c7c894547e610164846636e1c43c306466d2d using the registration stub below.
 * Only operation-specific permissions, neutral folder examples, and string UIDs may differ.
 */

namespace DataMachine\Abilities {
	class AbilityRegistration {
		public static function on_abilities_api_init( callable $callback ): void { $callback(); }
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['email_contracts'] = array();
	function __( string $text, string $domain = '' ): string { return $text; }
	function wp_register_ability( string $name, array $definition ): void {
		if ( ! is_callable( $definition['permission_callback'] ) ) {
			throw new RuntimeException( 'Invalid permission callback for ' . $name );
		}
		foreach ( array( 'execute_callback', 'permission_callback' ) as $key ) {
			$definition[ $key ] = is_array( $definition[ $key ] ) ? $definition[ $key ][1] : null;
		}
		$GLOBALS['email_contracts'][ $name ] = $definition;
	}
	function normalize_contract( array $value ): array {
		ksort( $value );
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) { $value[ $key ] = normalize_contract( $item ); }
		}
		return $value;
	}
	$before = normalize_contract( json_decode(
		file_get_contents( __DIR__ . '/fixtures/email-registration-pre-feature.json' ),
		true,
		512,
		JSON_THROW_ON_ERROR
	) );
	foreach ( $before as &$contract ) {
		if ( isset( $contract['input_schema']['properties']['uid'] ) ) {
			$contract['input_schema']['properties']['uid'] = array(
				'anyOf'       => array( array( 'type' => 'string' ), array( 'type' => 'integer' ) ),
				'description' => $contract['input_schema']['properties']['uid']['description'],
			);
		}
		$contract['permission_callback'] = 'check' . substr( $contract['execute_callback'], strlen( 'execute' ) ) . 'Permission';
	}
	$before['datamachine/email-move']['input_schema']['properties']['destination']['description'] = 'Target folder (e.g., Archive, Trash)';
	$before['datamachine/email-batch-move']['input_schema']['properties']['destination']['description'] = 'Target folder (e.g., Archive)';
	unset( $contract );

	require_once dirname( __DIR__ ) . '/inc/Abilities/Email/EmailMailboxPermission.php';
	require_once dirname( __DIR__ ) . '/inc/Abilities/Email/EmailAbilitiesPermissions.php';
	require_once dirname( __DIR__ ) . '/inc/Abilities/Email/EmailDraftsAndLabels.php';
	require_once dirname( __DIR__ ) . '/inc/Abilities/Email/EmailAbilities.php';
	new \DataMachine\Abilities\Email\EmailAbilities();
	$after = normalize_contract( array_intersect_key( $GLOBALS['email_contracts'], $before ) );
	if ( 10 !== count( $after ) || $before !== $after ) {
		throw new RuntimeException( 'Existing email schemas, callbacks, permissions, or REST visibility changed.' );
	}
	echo "PASS: all 10 email abilities use operation-specific permissions and preserve their schemas and REST visibility.\n";
}
