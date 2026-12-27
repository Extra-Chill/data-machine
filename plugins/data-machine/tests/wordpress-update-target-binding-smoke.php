<?php
/**
 * Pure-PHP smoke test: wordpress_update targets the job's fetched item.
 *
 * Run with: php tests/wordpress-update-target-binding-smoke.php
 *
 * Refs BET-203.
 *
 * @package DataMachine\Tests
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}

	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}

	/** Resolve ?p=N and /slug-N/ style URLs on example.test. */
	function url_to_postid( string $url ): int {
		if ( ! str_starts_with( $url, 'https://example.test/' ) ) {
			return 0;
		}
		if ( preg_match( '/[?&](?:p|page_id)=(\d+)/', $url, $m ) || preg_match( '#/post-(\d+)/?$#', $url, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}

	$GLOBALS['wp_update_smoke_allow'] = false;
	function apply_filters( string $hook, $value, ...$args ) {
		unset( $args );
		if ( 'datamachine_wordpress_update_allow_unbound_target' === $hook ) {
			return $GLOBALS['wp_update_smoke_allow'];
		}
		return $value;
	}
}

namespace DataMachine\Core\Steps {
	trait HandlerRegistrationTrait {}
}

namespace DataMachine\Core\Steps\Upsert\Handlers {
	abstract class UpsertHandler {
		abstract protected function executeUpsert( array $parameters, array $handler_config ): array;
	}
}

namespace DataMachine\Tests\WordPressUpdateTargetSmoke {
	use DataMachine\Core\EngineData;
	use DataMachine\Core\Steps\Upsert\Handlers\WordPress\WordPress;

	require_once dirname( __DIR__ ) . '/inc/Core/SourceDate.php';
	require_once dirname( __DIR__ ) . '/inc/Core/Flows/WebhookCredentials.php';
	require_once dirname( __DIR__ ) . '/inc/Core/EngineData.php';
	require_once dirname( __DIR__ ) . '/inc/Core/Steps/Upsert/Handlers/WordPress/WordPress.php';

	$failures = array();
	$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
		echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . "\n";
		if ( ! $condition ) {
			$failures[] = $label;
		}
	};

	$engine = new EngineData( array( 'source_url' => 'https://example.test/post-7/' ), 11 );

	$target = WordPress::resolveTargetUrl( array( 'engine' => $engine ), 11 );
	$assert( 'https://example.test/post-7/' === $target, 'engine item is the target when the model omits source_url' );

	$target = WordPress::resolveTargetUrl( array( 'engine' => $engine, 'source_url' => 'https://example.test/?p=7' ), 11 );
	$assert( 'https://example.test/post-7/' === $target, 'model URL resolving to the same post is accepted and the engine URL is used' );

	$target = WordPress::resolveTargetUrl( array( 'engine' => $engine, 'source_url' => 'https://example.test/?page_id=21' ), 11 );
	$assert( is_wp_error( $target ) && 'wordpress_update_target_mismatch' === $target->get_error_code(), 'model URL for a different post is refused' );

	$target = WordPress::resolveTargetUrl( array( 'source_url' => 'https://example.test/?page_id=21' ), 11 );
	$assert( is_wp_error( $target ) && 'wordpress_update_target_unbound' === $target->get_error_code(), 'model URL without an engine item is refused by default' );

	$target = WordPress::resolveTargetUrl( array( 'engine' => new EngineData( array(), 11 ) ), 11 );
	$assert( is_wp_error( $target ), 'missing target on both sides is refused' );

	$GLOBALS['wp_update_smoke_allow'] = true;
	$target                           = WordPress::resolveTargetUrl( array( 'source_url' => 'https://example.test/?page_id=21' ), 11 );
	$assert( 'https://example.test/?page_id=21' === $target, 'filter can allow a model-supplied target when the job has no fetched item' );
	$target = WordPress::resolveTargetUrl( array( 'engine' => $engine, 'source_url' => 'https://example.test/?page_id=21' ), 11 );
	$assert( is_wp_error( $target ), 'filter does not relax the mismatch check when an engine item exists' );

	if ( $failures ) {
		echo count( $failures ) . " failure(s).\n";
		exit( 1 );
	}

	echo "WordPress update target binding smoke passed.\n";
}
