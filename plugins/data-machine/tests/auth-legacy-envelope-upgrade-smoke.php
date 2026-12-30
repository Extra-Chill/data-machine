<?php
/**
 * Standalone smoke coverage for the one-time credential envelope migration.
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Standalone WordPress stubs.

use DataMachine\Core\OAuth\AuthLegacyEnvelopeMigration;
use DataMachine\Core\OAuth\BaseAuthProvider;

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'AUTH_KEY', 'configured-test-key' );
define( 'AUTH_SALT', 'configured-test-salt' );

set_error_handler(
	static function ( int $severity, string $message, string $file, int $line ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only test diagnostic.
		throw new ErrorException( $message, 0, $severity, $file, $line );
	},
	E_WARNING | E_USER_WARNING | E_DEPRECATED | E_USER_DEPRECATED
);

function wp_salt( string $scheme ): string {
	if ( 'auth' !== $scheme ) {
		throw new RuntimeException( 'Expected the auth scheme.' );
	}
	return AUTH_KEY . AUTH_SALT;
}

function get_site_option( string $option, mixed $fallback = false ): mixed {
	return $GLOBALS['auth_legacy_options'][ $option ] ?? $fallback;
}

function update_site_option( string $option, mixed $value ): bool {
	if ( 'datamachine_auth_data' === $option ) {
		++$GLOBALS['auth_legacy_writes'];
	}
	$GLOBALS['auth_legacy_options'][ $option ] = $value;
	return true;
}

function __( string $message, string $domain ): string {
	unset( $domain );
	return $message;
}

class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}

require_once dirname( __DIR__ ) . '/inc/Core/Database/Migrations/Migration.php';
require_once dirname( __DIR__ ) . '/inc/Core/Auth/CredentialCipher.php';
require_once dirname( __DIR__ ) . '/inc/Core/Network/Network.php';
require_once dirname( __DIR__ ) . '/inc/Core/OAuth/AuthStorage.php';
require_once dirname( __DIR__ ) . '/inc/Core/OAuth/BaseAuthProvider.php';
require_once dirname( __DIR__ ) . '/inc/Core/OAuth/AuthLegacyEnvelopeMigration.php';

$provider = new class( 'example' ) extends BaseAuthProvider {
	public function get_config_fields(): array {
		return array();
	}

	public function is_authenticated(): bool {
		return false;
	}

	public function encrypt( array $data ): array {
		return $this->encrypt_fields( $data );
	}
};

$check = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only test diagnostic.
		throw new RuntimeException( $message );
	}
};

$legacy_envelope = static function ( string $plaintext, string $salt ): string {
	$key = hash( 'sha256', $salt . 'datamachine-oauth', true );
	$iv  = random_bytes( (int) openssl_cipher_iv_length( BaseAuthProvider::CIPHER_ALGO ) );
	$tag = '';
	$ct  = openssl_encrypt( $plaintext, BaseAuthProvider::CIPHER_ALGO, $key, OPENSSL_RAW_DATA, $iv, $tag, '', BaseAuthProvider::AUTH_TAG_LENGTH );
	if ( false === $ct ) {
		throw new RuntimeException( 'Could not build the legacy fixture.' );
	}
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding binary envelope fields for the smoke test.
	return BaseAuthProvider::ENCRYPTION_PREFIX . base64_encode( $iv ) . ':' . base64_encode( $tag ) . ':' . base64_encode( $ct );
};

$current_envelope = $provider->encrypt( array( 'access_token' => 'already-current' ) )['access_token'];
$site_legacy      = $legacy_envelope( 'site-secret', wp_salt( 'auth' ) );
$foreign_legacy   = $legacy_envelope( 'foreign-secret', 'different-test-salt' );
$named_legacy     = $legacy_envelope( 'named-secret', wp_salt( 'auth' ) );

$option                         = 'datamachine_auth_data';
$original                       = array(
	'example' => array(
		'config'     => array(
			'client_id'     => 'public-id',
			'client_secret' => $site_legacy,
		),
		'account'    => array( 'access_token' => $current_envelope ),
		'principals' => array(
			'user:42' => array(
				'accounts' => array(
					'nightly' => array( 'access_token' => $named_legacy ),
				),
			),
		),
	),
	'foreign' => array( 'account' => array( 'access_token' => $foreign_legacy ) ),
);
$GLOBALS['auth_legacy_options'] = array( $option => $original );
$GLOBALS['auth_legacy_writes']  = 0;

$check( null === $provider->get_config()['client_secret'], 'Normal reads must refuse legacy envelopes before migration.' );
$check( str_contains( $provider->get_last_decryption_error()?->message ?? '', 'legacy envelope' ), 'Readers must explain why the legacy envelope was withheld.' );
$audit = BaseAuthProvider::audit_stored_credentials();
$check( array(
	'example' => 2,
	'foreign' => 1,
) === $audit['legacy_counts'], 'Audit must count legacy envelopes separately for each provider.' );

$migration = new AuthLegacyEnvelopeMigration();
$check(
	array(
		'legacy_found'  => 3,
		'rewrapped'     => 0,
		'undecryptable' => 1,
		'status'        => 'migration_required',
	) === $migration->inspect(),
	'Inspection must report only counts and status.'
);
$check( 0 === $GLOBALS['auth_legacy_writes'], 'Inspection must not write the option.' );
$check( ! $migration->isComplete(), 'The migration must be pending while recoverable envelopes remain.' );

$result = $migration->apply( 1 );
$check(
	array(
		'legacy_found'  => 3,
		'rewrapped'     => 2,
		'undecryptable' => 1,
		'success'       => true,
		'complete'      => true,
	) === $result,
	'Two legacy envelopes should be rewrapped and the wrong-key envelope counted.'
);
$upgraded = get_site_option( $option );
$check( 1 === $GLOBALS['auth_legacy_writes'], 'The migration must write the option once.' );
$check( 'site-secret' === $provider->get_config()['client_secret'], 'The rewrapped site credential must decrypt to the original.' );
$check( 'named-secret' === ( $provider->get_named_account( 'nightly', 'user', 42 )['access_token'] ?? null ), 'The nested named account must decrypt to the original.' );

$expected                                       = $original;
$expected['example']['config']['client_secret'] = $upgraded['example']['config']['client_secret'];
$expected['example']['principals']['user:42']['accounts']['nightly']['access_token'] = $upgraded['example']['principals']['user:42']['accounts']['nightly']['access_token'];
$check( $expected === $upgraded, 'Modern envelopes, non-secret data and the wrong-key envelope must be unchanged.' );

$check( $migration->isComplete(), 'The remaining wrong-key envelope must not prevent completion.' );
$check( 2 === $migration->inspect()['rewrapped'], 'Inspection must report how many envelopes were successfully rewrapped.' );
$check(
	array(
		'legacy_found'  => 1,
		'rewrapped'     => 0,
		'undecryptable' => 1,
		'success'       => true,
		'complete'      => true,
	) === $migration->apply( 1 ),
	'A second run must not rewrap anything.'
);
$check( 1 === $GLOBALS['auth_legacy_writes'] && get_site_option( $option ) === $upgraded, 'A second run must not change or write the option.' );

echo "auth-legacy-envelope-upgrade-smoke passed.\n";
