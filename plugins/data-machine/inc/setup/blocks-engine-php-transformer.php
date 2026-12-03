<?php
/**
 * Load the bundled Blocks Engine PHP Transformer bootstrap.
 *
 * The split `automattic/blocks-engine-php-transformer` package only declares
 * PSR-4 autoloading for its classes. Its global helper functions
 * (`blocks_engine_php_transformer_convert_format()` and friends) live in the
 * package's root `php-transformer.php`, which is not Composer-autoloaded and
 * declares its functions without `function_exists()` guards. Load it here,
 * via Data Machine's Composer `files` autoload, unless another plugin has
 * already loaded a copy.
 *
 * @package DataMachine
 */

if ( ! function_exists( 'blocks_engine_php_transformer_convert_format' ) ) {
	$datamachine_blocks_engine_bootstrap = dirname( __DIR__, 2 ) . '/vendor/automattic/blocks-engine-php-transformer/php-transformer.php';

	if ( is_readable( $datamachine_blocks_engine_bootstrap ) ) {
		require_once $datamachine_blocks_engine_bootstrap;
	}

	unset( $datamachine_blocks_engine_bootstrap );
}
