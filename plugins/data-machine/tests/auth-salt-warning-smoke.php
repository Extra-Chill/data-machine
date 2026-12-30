<?php
/**
 * Smoke coverage for credential encryption with database-backed auth salts.
 */

use DataMachine\Core\OAuth\BaseAuthProvider;

// Constants cannot be redefined, so run each configuration in its own process.
if ( ! isset( $argv[1] ) ) {
	foreach ( array( 'placeholder', 'missing-key', 'empty-salt', 'unique' ) as $salt_case ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_passthru -- Standalone CLI smoke test.
		passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $salt_case ), $status );
		if ( 0 !== $status ) {
			exit( 1 );
		}
	}
	return;
}

$auth_salt_smoke_case = $argv[1];
$placeholder          = 'put your unique phrase here';
if ( 'missing-key' !== $auth_salt_smoke_case ) {
	define( 'AUTH_KEY', 'placeholder' === $auth_salt_smoke_case ? $placeholder : 'configured-test-key' );
}
define( 'AUTH_SALT', match ( $auth_salt_smoke_case ) {
	'placeholder' => $placeholder,
	'empty-salt'  => '',
	default       => 'configured-test-salt',
} );
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

function wp_salt( string $scheme ): string {
	if ( 'auth' !== $scheme ) {
		throw new RuntimeException( 'Expected the auth scheme.' );
	}
	// Core returns resolved material, not the placeholder from wp-config.php.
	return match ( $GLOBALS['auth_salt_smoke_case'] ) {
		'placeholder' => 'database-test-keydatabase-test-salt',
		'missing-key' => 'database-test-key' . AUTH_SALT,
		'empty-salt'  => AUTH_KEY . 'database-test-salt',
		default       => AUTH_KEY . AUTH_SALT,
	};
}

function do_action( string $hook, mixed ...$args ): void {
	if ( 'datamachine_log' === $hook ) {
		$GLOBALS['auth_salt_smoke_logs'][] = $args;
	}
}

require_once dirname( __DIR__ ) . '/inc/Core/Auth/CredentialCipher.php';
require_once dirname( __DIR__ ) . '/inc/Core/Network/Network.php';
require_once dirname( __DIR__ ) . '/inc/Core/OAuth/AuthStorage.php';
require_once dirname( __DIR__ ) . '/inc/Core/OAuth/BaseAuthProvider.php';

$provider = new class( 'salt-smoke' ) extends BaseAuthProvider {
	public function get_config_fields(): array {
		return array();
	}

	public function is_authenticated(): bool {
		return false;
	}

	protected function get_encrypted_fields(): array {
		return array( 'token' );
	}

	public function encrypt( array $data ): array {
		return $this->encrypt_fields( $data );
	}

	public function decrypt( array $data ): array {
		return $this->decrypt_fields( $data );
	}
};

$check_logs = static function ( string $operation ) use ( $auth_salt_smoke_case ): void {
	$logs                            = $GLOBALS['auth_salt_smoke_logs'] ?? array();
	$GLOBALS['auth_salt_smoke_logs'] = array();
	if ( count( $logs ) !== ( 'unique' === $auth_salt_smoke_case ? 0 : 1 ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only test diagnostic.
		throw new RuntimeException( "Unexpected number of warnings for $auth_salt_smoke_case during $operation." );
	}
	if ( empty( $logs ) ) {
		return;
	}

	$message = $logs[0][1];
	if ( ! str_contains( $message, 'database restores' ) || ! str_contains( $message, 'wp-config.php' ) ) {
		throw new RuntimeException( 'The warning must explain the durability risk and how to address it.' );
	}
	if ( array( 'provider' => 'salt-smoke' ) !== $logs[0][2] || str_contains( $message, 'database-test-' ) || str_contains( $message, 'configured-test-' ) || str_contains( $message, 'private-test-token' ) ) {
		throw new RuntimeException( 'The warning must not contain salt or credential material.' );
	}
};

$credential = array( 'token' => 'private-test-token' );
$encrypted  = $provider->encrypt( $credential );
$check_logs( 'encryption' );
if ( ! str_starts_with( $encrypted['token'], BaseAuthProvider::ENCRYPTION_PREFIX ) || $credential !== $provider->decrypt( $encrypted ) ) {
	throw new RuntimeException( 'The warning must not interfere with encryption or decryption.' );
}
$check_logs( 'decryption' );
