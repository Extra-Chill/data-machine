<?php
/**
 * Named social account references and consumer authorization gates.
 *
 * @package DataMachineSocials\Auth
 */

namespace DataMachineSocials\Auth;

use DataMachine\Core\OAuth\BaseAuthProvider;

defined( 'ABSPATH' ) || exit;

final class AccountAccess {

	public const SCHEMA = array(
		'type'        => 'string',
		'description' => 'Connected account (owner_type:owner_id:name); omit for the site account.',
	);

	/** Parse a canonical reference, in the argument order of Data Machine's named account APIs. */
	public static function parse( string $ref ): ?array {
		if ( strlen( $ref ) > 128 || ! preg_match( '/\A([a-z0-9][a-z0-9_-]*):(0|[1-9][0-9]*):([a-z0-9][a-z0-9._-]*)\z/', $ref, $parts ) ) {
			return null;
		}
		$id = (int) $parts[2];
		if ( (string) $id !== $parts[2] || ( 'site' === $parts[1] ) !== ( 0 === $id ) ) {
			return null;
		}

		return array( $parts[3], $parts[1], $id );
	}

	/** Authorize use without touching the named slot or its credentials. */
	public static function authorize( BaseAuthProvider $provider, string $platform, string $ref, string $context ): true|\WP_Error {
		$parts = self::parse( $ref );
		if ( null === $parts ) {
			return self::denied();
		}
		list( $name, $type, $id ) = $parts;
		$user_id                  = get_current_user_id();
		$default                  = in_array( $type, array( 'site', 'user', 'agent' ), true )
			? current_user_can( 'manage_options' )
			: $provider->can_use_owner_account( $type, $id, $name, $user_id );

		$allowed = apply_filters( 'datamachine_socials_can_use_account', $default, $platform, $ref, $user_id, array( 'operation' => $context ) );

		return true === $allowed ? true : self::denied();
	}

	/** Named accounts use owner policy rather than site publishing capabilities. */
	public static function permission( ?array $input, callable $site_permission ): bool|\WP_Error {
		$ref = (string) ( $input['account'] ?? '' );
		if ( '' === $ref ) {
			return $site_permission();
		}
		$provider = CredentialResolver::provider( 'instagram', 'Instagram', false, account: $ref );
		return is_wp_error( $provider ) ? $provider : true;
	}

	/** Consumer quota check, after account authorization and before connecting. */
	public static function canAdd( string $platform, string $ref ): true|\WP_Error {
		return self::gateResult( apply_filters( 'datamachine_socials_can_add_account', true, $platform, $ref ) );
	}

	/** Consumer quota check, before enabling a campaign (media ID is empty before publish). */
	public static function canEnableKeywordDm( string $ref, string $media_id ): true|\WP_Error {
		return self::gateResult( apply_filters( 'datamachine_socials_can_enable_keyword_dm', true, 'instagram', $ref, $media_id ) );
	}

	private static function gateResult( mixed $allowed ): true|\WP_Error {
		return true === $allowed || is_wp_error( $allowed ) ? $allowed : self::denied();
	}

	public static function denied(): \WP_Error {
		return new \WP_Error( CredentialResolver::ERROR_CODE, 'You are not allowed to use this social account.', array( 'status' => 403 ) );
	}
}
