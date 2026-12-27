<?php
/**
 * Pure-PHP smoke for the user-session requirement of the authorize flow.
 *
 *   php tests/agent-authorize-user-session-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public static int $lookups = 0;

		public function get_by_slug( string $slug ): ?array {
			unset( $slug );
			++self::$lookups;
			return null;
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ . '/' );
	}

	$GLOBALS['datamachine_test_app_password'] = null;

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_data(): mixed {
			return $this->data;
		}
	}

	class WP_REST_Request {
		public function __construct( private array $params ) {}
		public function get_param( string $key ): mixed {
			return $this->params[ $key ] ?? null;
		}
	}

	function add_filter( ...$args ): bool {
		unset( $args );
		return true;
	}
	function apply_filters( string $hook, $value, ...$args ) {
		unset( $hook, $args );
		return $value;
	}
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}
	function sanitize_text_field( $value ) {
		return trim( (string) $value );
	}
	function sanitize_key( $value ) {
		return strtolower( (string) $value );
	}
	function esc_url_raw( $value ) {
		return (string) $value;
	}
	function is_user_logged_in(): bool {
		return true;
	}
	function rest_get_authenticated_app_password() {
		return $GLOBALS['datamachine_test_app_password'];
	}

	require_once __DIR__ . '/smoke-bootstrap.php';

	use DataMachine\Abilities\PermissionHelper;
	use DataMachine\Core\Auth\AgentAuthorize;
	use DataMachine\Core\Auth\AgentTokenRequestScope;
	use DataMachine\Core\Database\Agents\Agents;

	$failures = 0;
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		echo ( $condition ? 'PASS' : 'FAIL' ) . ": {$message}\n";
		if ( ! $condition ) {
			++$failures;
		}
	};

	$authorize = ( new ReflectionClass( AgentAuthorize::class ) )->newInstanceWithoutConstructor();
	$request   = new WP_REST_Request( array( 'agent_slug' => 'helper', 'redirect_uri' => 'http://localhost/cb' ) );

	$refused = static function ( string $label ) use ( $assert, $authorize, $request ): void {
		Agents::$lookups = 0;
		$result          = $authorize->handle_authorize_get( $request );
		$assert( $result instanceof WP_Error && 'user_session_required' === $result->get_error_code(), $label );
		$assert( $result instanceof WP_Error && 403 === ( $result->get_error_data()['status'] ?? 0 ), $label . ' with a 403' );
		$assert( 0 === Agents::$lookups, $label . ' before resolving the agent' );
		if ( $result instanceof WP_Error && 'user_session_required' === $result->get_error_code() ) {
			$result = $authorize->handle_authorize_post( $request );
			$assert( $result instanceof WP_Error && 'user_session_required' === $result->get_error_code(), $label . ' on submission' );
		}
	};

	PermissionHelper::set_agent_context( 10, 7, array( 'datamachine_use_tools' ), 3 );
	$refused( 'agent token request is refused' );
	PermissionHelper::clear_agent_context();

	AgentTokenRequestScope::activate( 7, array( 'datamachine_use_tools' ) );
	$refused( 'request with an active token scope is refused' );
	AgentTokenRequestScope::deactivate();

	$GLOBALS['datamachine_test_app_password'] = 'uuid';
	$refused( 'application password request is refused' );
	$GLOBALS['datamachine_test_app_password'] = null;

	Agents::$lookups = 0;
	$result          = $authorize->handle_authorize_get( $request );
	$assert( $result instanceof WP_Error && 'agent_not_found' === $result->get_error_code(), 'logged-in session proceeds to agent resolution' );
	$assert( 1 === Agents::$lookups, 'logged-in session resolves the requested agent' );

	echo "\n" . ( 0 === $failures ? 'All assertions passed.' : "{$failures} assertion(s) failed." ) . "\n";
	exit( $failures > 0 ? 1 : 0 );
}
