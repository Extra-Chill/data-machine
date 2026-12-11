<?php
/**
 * Abstract Social Ability
 *
 * Base class for the social primitive abilities in inc/Abilities. Routes
 * registration through Data Machine's AbilityRegistration lifecycle and
 * centralizes the auth-resolve preamble that every platform ability repeated.
 *
 * HTTP transport (request dispatch + response normalization) is handled by the
 * shared DataMachine\Core\HttpClient, which every read, auth, and write ability
 * now calls directly — so the base no longer carries a wp_remote normalizer.
 *
 * The base intentionally exposes reusable helpers rather than a rigid template
 * method: the per-platform execute bodies differ substantially (endpoints,
 * payloads, multi-step media flows, error field paths), so subclasses keep
 * their own execute logic and opt into the shared scaffold via:
 *
 * - registerAbility()        Register one or more abilities once, guarded.
 * - resolveProvider()        Resolve + authenticate the platform provider.
 * - resolveAccessToken()     Resolve a valid OAuth access token server-side.
 * - resolveCredentials()     Resolve the provider and its access token together.
 * - apiError()               Build the standard api_error WP_Error.
 *
 * The three resolve* helpers delegate to CredentialResolver, which is also
 * what static ability callbacks, handlers, and CLI commands call directly.
 *
 * @package    DataMachineSocials
 * @subpackage Abilities
 * @since      0.6.0
 */

namespace DataMachineSocials\Abilities;

use DataMachineSocials\Auth\CredentialResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Abstract base for social abilities.
 */
abstract class AbstractSocialAbility {

	/**
	 * Declaring ability classes whose registration callback was handed off.
	 *
	 * @var array<string, true>
	 */
	private static array $registered_classes = array();

	/**
	 * Register the ability's wp_register_ability() calls on the Abilities API lifecycle.
	 *
	 * Delegates to Data Machine's AbilityRegistration, which registers inside the
	 * wp_abilities_api_init context even when that action already fired.
	 *
	 * @param callable $register_callback Closure that performs the
	 *                                    wp_register_ability() call(s).
	 * @param bool     $require_wp_ability When true, bail if WP_Ability is not
	 *                                     yet available.
	 * @return void
	 */
	protected function registerAbility( callable $register_callback, bool $require_wp_ability = false ): void {
		if ( $require_wp_ability && ! class_exists( 'WP_Ability' ) ) {
			return;
		}

		// One registration per declaring ability class, so subclasses (including
		// test doubles) reuse the parent's registered abilities.
		$declaring_class = ( new \ReflectionFunction( \Closure::fromCallable( $register_callback ) ) )->getClosureScopeClass()?->getName() ?? static::class;
		if ( isset( self::$registered_classes[ $declaring_class ] ) ) {
			return;
		}
		self::$registered_classes[ $declaring_class ] = true;

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Resolve and authenticate the platform auth provider.
	 *
	 * Delegates to CredentialResolver, the single credential implementation.
	 *
	 * @template T of object
	 *
	 * @param string               $platform              Provider key (e.g. 'threads').
	 * @param string               $label                 Human-readable platform label for errors.
	 * @param bool                 $require_authenticated When true, enforce is_authenticated().
	 * @param class-string<T>|null $expected_class        Expected provider class, if any.
	 * @return ($expected_class is null ? object : T|\WP_Error) The provider on success, WP_Error otherwise.
	 */
	protected function resolveProvider( string $platform, string $label, bool $require_authenticated = true, ?string $expected_class = null, string $account = '' ): object {
		return CredentialResolver::provider( $platform, $label, $require_authenticated, $expected_class, $account );
	}

	/**
	 * Resolve a valid OAuth access token for a platform, entirely server-side.
	 *
	 * Resolves the provider and asks it for a valid (refreshed if needed)
	 * access token. Secrets never travel through ability input.
	 *
	 * @param string $platform Provider key (e.g. 'reddit').
	 * @param string $label    Human-readable platform label for errors.
	 * @return string|\WP_Error Access token, or a missing_auth WP_Error.
	 */
	protected function resolveAccessToken( string $platform, string $label ): string|\WP_Error {
		$resolved = CredentialResolver::token( $platform, $label );

		return is_wp_error( $resolved ) ? $resolved : $resolved['token'];
	}

	/**
	 * Resolve a platform's provider plus a valid access token.
	 *
	 * @template T of object
	 *
	 * @param string               $platform              Provider key.
	 * @param string               $label                 Human-readable platform label for errors.
	 * @param bool                 $require_authenticated Enforce is_authenticated() for providers without a token lifecycle.
	 * @param class-string<T>|null $expected_class        Expected provider class, if any.
	 * @return ($expected_class is null ? array{provider: object, token: string}|\WP_Error : array{provider: T, token: string}|\WP_Error)
	 */
	protected function resolveCredentials( string $platform, string $label, bool $require_authenticated = true, ?string $expected_class = null, string $account = '' ): array|\WP_Error {
		return CredentialResolver::token( $platform, $label, $require_authenticated, $expected_class, $account );
	}

	/**
	 * Build the standard api_error WP_Error returned by social abilities.
	 *
	 * @param string $message Error message.
	 * @param int    $status  HTTP status to attach. Default 500.
	 * @return \WP_Error
	 */
	protected function apiError( string $message, int $status = 500 ): \WP_Error {
		return new \WP_Error( 'api_error', $message, array( 'status' => $status ) );
	}

	/**
	 * Extract a human-readable message from a provider ability result.
	 *
	 * @param array|\WP_Error $result   Provider result envelope or error.
	 * @param string          $fallback Message when the result carries none.
	 * @return string
	 */
	protected function errorMessage( $result, string $fallback ): string {
		return is_wp_error( $result ) ? $result->get_error_message() : ( $result['error'] ?? $fallback );
	}
}
