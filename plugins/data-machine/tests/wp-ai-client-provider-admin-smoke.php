<?php
/**
 * Smoke test for wp-ai-client provider/admin settings migration.
 */

namespace {
	define( 'ABSPATH', __DIR__ );

	$GLOBALS['datamachine_provider_admin_options']      = array();
	$GLOBALS['datamachine_provider_admin_site_options'] = array();
	$GLOBALS['datamachine_provider_admin_updates']      = array();

	if ( ! function_exists( 'wp_supports_ai' ) ) {
		function wp_supports_ai(): bool {
			return true;
		}
	}

	if ( ! function_exists( 'sanitize_key' ) ) {
		function sanitize_key( $key ): string {
			$key = strtolower( (string) $key );
			return preg_replace( '/[^a-z0-9_\-]/', '', $key ) ?? '';
		}
	}

	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( $value ): string {
			return trim( (string) $value );
		}
	}

	if ( ! function_exists( 'get_option' ) ) {
		function get_option( string $name, $default_value = false ) {
			return $GLOBALS['datamachine_provider_admin_options'][ $name ] ?? $default_value;
		}
	}

	if ( ! function_exists( 'update_option' ) ) {
		function update_option( string $name, $value, bool $autoload = true ): bool {
			$GLOBALS['datamachine_provider_admin_options'][ $name ] = $value;
			$GLOBALS['datamachine_provider_admin_updates'][]        = array( $name, $value, $autoload );
			return true;
		}
	}

	if ( ! function_exists( 'get_site_option' ) ) {
		function get_site_option( string $name, $default_value = false ) {
			return $GLOBALS['datamachine_provider_admin_site_options'][ $name ] ?? $default_value;
		}
	}

	if ( ! function_exists( 'maybe_unserialize' ) ) {
		function maybe_unserialize( $value ) {
			if ( ! is_string( $value ) ) {
				return $value;
			}

			$decoded = @unserialize( $value );
			return false === $decoded && 'b:0;' !== $value ? $value : $decoded;
		}
	}

	function wp_get_connector( string $id ): ?array {
		$connectors = array(
			'openai' => array(
				'name'           => 'OpenAI',
				'type'           => 'ai_provider',
				'authentication' => array(
					'method'        => 'api_key',
					'setting_name'  => 'connectors_ai_openai_api_key',
					'env_var_name'  => 'OPENAI_API_KEY',
					'constant_name' => 'OPENAI_API_KEY',
				),
			),
			'gemini' => array(
				'name'           => 'Gemini',
				'type'           => 'ai_provider',
				'authentication' => array(
					'method'       => 'api_key',
					'setting_name' => 'connectors_ai_gemini_api_key',
				),
			),
		);

		return $connectors[ $id ] ?? null;
	}
}

namespace WordPress\AiClient {
	class AiClient {
		public static function defaultRegistry(): \WordPress\AiClient\Providers\ProviderRegistry {
			return new \WordPress\AiClient\Providers\ProviderRegistry();
		}
	}
}

namespace WordPress\AiClient\Providers {
	class ProviderRegistry {
		public array $auth = array();

		public function getRegisteredProviderIds(): array {
			return array( 'openai', 'gemini' );
		}

		public function getProviderClassName( string $provider ): string {
			return 'openai' === $provider ? \DataMachine\Tests\Smoke\OpenAiProviderDouble::class : \DataMachine\Tests\Smoke\GeminiProviderDouble::class;
		}

		public function setProviderRequestAuthentication( string $provider, $auth ): void {
			$this->auth[ $provider ] = $auth;
		}
	}
}

namespace WordPress\AiClient\Providers\Http\DTO {
	class ApiKeyRequestAuthentication {
		public function __construct( public string $api_key ) {}
	}
}

namespace DataMachine\Tests\Smoke {
	class ProviderMetadataDouble {
		public function __construct( private string $name ) {}

		public function getName(): string {
			return $this->name;
		}
	}

	class ModelMetadataDouble {
		public function __construct( private string $id, private string $name ) {}

		public function getId(): string {
			return $this->id;
		}

		public function getName(): string {
			return $this->name;
		}
	}

	class ModelDirectoryDouble {
		public function __construct( private array $models ) {}

		public function listModelMetadata(): array {
			return $this->models;
		}
	}

	class OpenAiProviderDouble {
		public static function metadata(): ProviderMetadataDouble {
			return new ProviderMetadataDouble( 'OpenAI Provider' );
		}

		public static function modelMetadataDirectory(): ModelDirectoryDouble {
			return new ModelDirectoryDouble(
				array(
					new ModelMetadataDouble( 'gpt-5.4', 'GPT 5.4' ),
					new ModelMetadataDouble( 'gpt-5.4-mini', 'GPT 5.4 Mini' ),
				)
			);
		}
	}

	class GeminiProviderDouble {
		public static function metadata(): ProviderMetadataDouble {
			return new ProviderMetadataDouble( 'Gemini Provider' );
		}

		public static function modelMetadataDirectory(): ModelDirectoryDouble {
			return new ModelDirectoryDouble( array( new ModelMetadataDouble( 'gemini-2.5-pro', 'Gemini 2.5 Pro' ) ) );
		}
	}
}

namespace {
	require_once __DIR__ . '/../inc/Engine/AI/WpAiClientCache.php';
	require_once __DIR__ . '/../inc/Engine/AI/WpAiClientProviderAdmin.php';

	use DataMachine\Engine\AI\WpAiClientProviderAdmin;

	$assertions = 0;
	$failures   = array();

	$assert = function ( bool $condition, string $message ) use ( &$assertions, &$failures ): void {
		++$assertions;
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};

	$GLOBALS['datamachine_provider_admin_options']['connectors_ai_openai_api_key'] = 'sk-openai-secret-1234';

	$providers = WpAiClientProviderAdmin::getProviders();
	$assert( isset( $providers['openai'] ), 'registered OpenAI provider is exposed' );
	$assert( 'OpenAI' === $providers['openai']['label'], 'connector label wins over provider metadata' );
	$assert( 'gpt-5.4' === ( $providers['openai']['models'][0]['id'] ?? null ), 'models are discovered from wp-ai-client metadata directory' );
	$assert( WpAiClientProviderAdmin::isProviderRegistered( 'openai' ), 'registered provider validates' );
	$assert( ! WpAiClientProviderAdmin::isProviderRegistered( 'google' ), 'historical google provider alias is not preserved' );
	$assert( ! WpAiClientProviderAdmin::isProviderRegistered( 'unknown' ), 'unknown provider fails validation' );
	$assert( 'sk-openai-secret-1234' === WpAiClientProviderAdmin::resolveApiKey( 'openai' ), 'connector option key resolves for runtime auth' );

	$masked = WpAiClientProviderAdmin::getMaskedApiKeys();
	$assert( 'sk-o****************1234' === ( $masked['openai'] ?? null ), 'settings response masks connector key' );

	WpAiClientProviderAdmin::updateApiKeys(
		array(
			'openai' => 'sk-new-secret',
			'gemini' => '****************',
		)
	);
	$assert( 'sk-new-secret' === get_option( 'connectors_ai_openai_api_key' ), 'settings update writes unmasked key to connector option' );
	$assert( '' === get_option( 'connectors_ai_gemini_api_key', '' ), 'settings update ignores masked round-trip value' );
	$last_update = end( $GLOBALS['datamachine_provider_admin_updates'] );
	$assert( array( 'connectors_ai_openai_api_key', 'sk-new-secret', false ) === $last_update, 'provider API key is stored with autoload disabled' );

	// Upgrade flips provider key rows that earlier releases stored autoloaded.
	$GLOBALS['wpdb'] = new class() {
		public string $options = 'wp_options';
		public array $rows     = array(
			'connectors_ai_openai_api_key'    => 'on',
			'connectors_ai_anthropic_api_key' => 'auto',
			'connectors_ai_gemini_api_key'    => 'off',
			'connectors_ai_openai_model'      => 'on',
			'blogname'                        => 'on',
		);
		public string $last_query = '';

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		public function prepare( string $query, ...$args ) {
			$args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
			return array( $query, $args );
		}

		public function get_col( $prepared ): array {
			list( $query, $args ) = $prepared;
			$this->last_query     = $query;
			$like                 = array_shift( $args );
			$regex                = '/^' . str_replace( array( '\\_', '%' ), array( '_', '.*' ), $like ) . '$/';
			$out                  = array();
			foreach ( $this->rows as $name => $autoload ) {
				if ( preg_match( $regex, $name ) && in_array( $autoload, $args, true ) ) {
					$out[] = $name;
				}
			}
			return $out;
		}
	};
	if ( ! function_exists( 'wp_set_option_autoload_values' ) ) {
		function wp_set_option_autoload_values( array $options ): array {
			foreach ( $options as $name => $autoload ) {
				$GLOBALS['wpdb']->rows[ $name ] = false === $autoload ? 'off' : 'on';
			}
			return array_fill_keys( array_keys( $options ), true );
		}
	}

	$flipped = WpAiClientProviderAdmin::disableApiKeyAutoload();
	sort( $flipped );
	$assert( array( 'connectors_ai_anthropic_api_key', 'connectors_ai_openai_api_key' ) === $flipped, 'upgrade disables autoload only for autoloaded provider key rows' );
	$assert( 'off' === $GLOBALS['wpdb']->rows['connectors_ai_openai_api_key'] && 'off' === $GLOBALS['wpdb']->rows['connectors_ai_anthropic_api_key'], 'provider key rows are no longer autoloaded' );
	$assert( 'on' === $GLOBALS['wpdb']->rows['connectors_ai_openai_model'] && 'on' === $GLOBALS['wpdb']->rows['blogname'], 'unrelated options keep their autoload flag' );
	$assert( array() === WpAiClientProviderAdmin::disableApiKeyAutoload(), 'upgrade flip is idempotent' );
	$assert( 'sk-new-secret' === WpAiClientProviderAdmin::resolveApiKey( 'openai' ), 'non-autoloaded provider key still resolves' );

	$schema     = (string) file_get_contents( dirname( __DIR__ ) . '/inc/setup/schema.php' );
	$activation = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Core/Bootstrap/ActivationServiceProvider.php' );
	$assert( str_contains( $schema, 'WpAiClientProviderAdmin::disableApiKeyAutoload()' ), 'version-bump setup flips provider key autoload' );
	$assert( str_contains( $activation, 'WpAiClientProviderAdmin::disableApiKeyAutoload()' ), 'activation flips provider key autoload' );

	if ( $failures ) {
		foreach ( $failures as $failure ) {
			fwrite( fopen( 'php://stderr', 'w' ), "FAIL: {$failure}\n" );
		}
		exit( 1 );
	}

	echo "wp-ai-client provider/admin smoke passed ({$assertions} assertions)\n";
}
