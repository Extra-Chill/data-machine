<?php
/**
 * Shared, version-independent registry for bundled Agents API entry points.
 *
 * @package AgentsAPI
 */

namespace AgentsAPI\Bootstrap;

use Composer\Autoload\ClassLoader;

defined( 'ABSPATH' ) || exit;

/** Collects candidates and boots one runtime per request. */
final class Versions {

	/** @var array<string, string> Plugin file to version, in registration order. */
	private static array $copies = array();

	/** @var bool Whether the selection callback has been scheduled. */
	private static bool $scheduled = false;

	/**
	 * Register an entry point without loading its runtime.
	 *
	 * @param string $version Plugin header version.
	 * @param string $file    Absolute plugin file path.
	 */
	public static function register( string $version, string $file ): void {
		// Composer and direct includes can both reach register().
		$source = realpath( dirname( $file ) . '/src' );
		if ( false !== $source ) {
			self::disable_composer_classmap( $source );
		}
		if ( defined( 'AGENTS_API_LOADED' ) ) {
			return;
		}

		self::$copies[ $file ] = $version;
		if ( self::$scheduled ) {
			return;
		}

		if ( did_action( 'plugins_loaded' ) ) {
			self::boot();
		} else {
			self::$scheduled = true;
			add_action( 'plugins_loaded', array( self::class, 'boot' ), 0 );
		}
	}

	/** Boot the highest version, keeping the first registered copy on a tie. */
	public static function boot(): void {
		if ( defined( 'AGENTS_API_LOADED' ) ) {
			return;
		}

		$winner = null;
		foreach ( self::$copies as $file => $version ) {
			if ( null === $winner || version_compare( $version, self::$copies[ $winner ], '>' ) ) {
				$winner = $file;
			}
		}
		if ( null === $winner ) {
			return;
		}

		define( 'AGENTS_API_VERSION', self::$copies[ $winner ] );
		define( 'AGENTS_API_PATH', dirname( $winner ) . '/' );
		define( 'AGENTS_API_PLUGIN_FILE', $winner );
		define( 'AGENTS_API_LOADED', true );
		self::$copies = array();

		require AGENTS_API_PATH . 'bootstrap/runtime.php';

		/** Fires once, after the selected Agents API runtime registers its hooks and functions. */
		do_action( 'agents_api_loaded' );
	}

	/**
	 * Reserve runtime autoloading for the version registry. Prepending the winner
	 * alone would still let Composer supply a symbol absent from that version.
	 * Only disable mappings to this copy; other packages keep their autoloaders.
	 *
	 * @param string $source Canonical source directory.
	 */
	private static function disable_composer_classmap( string $source ): void {
		$roots = array();
		foreach ( spl_autoload_functions() as $autoload ) {
			if ( ! is_array( $autoload ) || ! $autoload[0] instanceof ClassLoader ) {
				continue;
			}

			$disabled = array();
			foreach ( $autoload[0]->getClassMap() as $class => $path ) {
				if ( '' === $path ) {
					continue;
				}

				// Composer paths can reach a copy through symlinks or ../ segments.
				$path = str_replace( '\\', '/', $path );
				$pos  = strrpos( $path, '/src/' );
				if ( false === $pos ) {
					continue;
				}
				$root           = substr( $path, 0, $pos + 4 );
				$canonical_root = $roots[ $root ] ??= realpath( $root );
				if ( $canonical_root === $source ) {
					$disabled[ $class ] = '';
				}
			}
			// Composer has no removeClassMap API. An empty path shadows the map
			// entry without including a file or falling back to PSR lookup.
			if ( array() !== $disabled ) {
				$autoload[0]->addClassMap( $disabled );
			}
		}
	}
}
