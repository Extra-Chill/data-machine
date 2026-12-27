<?php
/**
 * SQLite identity fence coverage against a real SQLite database.
 *
 * MySQL serializes identity-backed upserts with GET_LOCK(); SQLite has no
 * equivalent, so PostIdentityReservations fences an identity with an atomic
 * option-row lease. This smoke runs that lease against a real SQLite file
 * (pdo_sqlite) whose options table has WordPress's unique option_name key,
 * including a second PHP process that holds the lease.
 *
 * Run with: php tests/post-identity-sqlite-lease-smoke.php
 *
 * @package DataMachine\Tests
 */

declare(strict_types=1);

namespace {
	defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );
	defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
	defined( 'DB_ENGINE' ) || define( 'DB_ENGINE', 'sqlite' );

	if ( ! extension_loaded( 'pdo_sqlite' ) ) {
		echo "SKIP: pdo_sqlite is not available.\n";
		exit( 0 );
	}

	/** Minimal wpdb over PDO SQLite: enough for the option-row lease statements. */
	final class PostIdentitySqliteLeaseWpdb {
		public string $prefix  = 'wp_';
		public string $options = 'wp_options';
		public string $posts   = 'wp_posts';
		public string $last_error = '';
		public int $insert_id     = 0;

		public function __construct( private \PDO $pdo ) {}

		public function prepare( string $query, mixed ...$args ): string {
			$args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
			$i    = 0;
			return preg_replace_callback(
				'/%[isd]/',
				function ( array $m ) use ( &$i, $args ): string {
					$value = $args[ $i++ ];
					return match ( $m[0] ) {
						'%i' => '"' . str_replace( '"', '""', (string) $value ) . '"',
						'%d' => (string) (int) $value,
						default => $this->pdo->quote( (string) $value ),
					};
				},
				$query
			);
		}

		public function query( string $query ): int|false {
			$this->last_error = '';
			try {
				$affected = $this->pdo->exec( $query );
			} catch ( \PDOException $e ) {
				$this->last_error = $e->getMessage();
				return false;
			}
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return false === $affected ? false : (int) $affected;
		}

		public function get_var( string $query ): mixed {
			$row = $this->pdo->query( $query )->fetch( \PDO::FETCH_NUM );
			return false === $row ? null : $row[0];
		}

		public function suppress_errors( bool $suppress = true ): bool {
			unset( $suppress );
			return false;
		}
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		/** Minimal WP_Error for the repository's error returns. */
		class WP_Error {
			public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
			public function get_error_code(): string {
				return $this->code;
			}
			public function get_error_message(): string {
				return $this->message;
			}
			public function get_error_data(): mixed {
				return $this->data;
			}
		}
	}

	function maybe_unserialize( $value ) { return is_string( $value ) && false !== @unserialize( $value ) ? unserialize( $value ) : $value; }
	function maybe_serialize( mixed $data ): mixed {
		return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}

	function get_option( string $option, mixed $default = false ): mixed {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
		if ( null === $value ) {
			return $default;
		}
		$unserialized = @unserialize( (string) $value ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		return false === $unserialized ? $value : $unserialized;
	}

	function wp_cache_delete( string $key, string $group = '' ): bool {
		unset( $key, $group );
		return true;
	}

	function wp_generate_uuid4(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	function update_option( string $option, mixed $value, bool $autoload = true ): bool {
		unset( $option, $value, $autoload );
		return true;
	}

	function do_action( string $hook, mixed ...$args ): void {
		unset( $hook, $args );
	}

	require_once __DIR__ . '/../inc/Core/OptionLeaseStore.php';
	require_once __DIR__ . '/../inc/Core/Database/BaseRepository.php';
	require_once __DIR__ . '/../inc/Core/Database/TransactionScope.php';
	require_once __DIR__ . '/../inc/Core/Database/PostIdentityReservations/PostIdentityReservations.php';

	use DataMachine\Core\Database\PostIdentityReservations\PostIdentityReservations;

	$database = $argv[2] ?? ( sys_get_temp_dir() . '/dm-identity-lease-' . getmypid() . '.sqlite' );
	$pdo      = new \PDO( 'sqlite:' . $database, null, null, array( \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION ) );
	$pdo->exec( 'PRAGMA busy_timeout = 5000' );
	$pdo->exec( "CREATE TABLE IF NOT EXISTS wp_options (option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT NOT NULL DEFAULT '' UNIQUE, option_value TEXT NOT NULL, autoload TEXT NOT NULL DEFAULT 'yes')" );
	$GLOBALS['wpdb'] = new PostIdentitySqliteLeaseWpdb( $pdo );

	$identity = str_repeat( 'a', 64 );

	// Child mode: hold the lease for the parent, then exit without releasing.
	if ( 'hold' === ( $argv[1] ?? '' ) ) {
		$held = ( new PostIdentityReservations() )->acquire_lock( $identity );
		echo true === $held ? "HELD\n" : "NOT_HELD\n";
		fflush( STDOUT );
		fgets( STDIN );
		exit( 0 );
	}

	$failures = 0;
	$assert   = static function ( bool $condition, string $label ) use ( &$failures ): void {
		echo ( $condition ? '[PASS] ' : '[FAIL] ' ) . $label . "\n";
		if ( ! $condition ) {
			++$failures;
		}
	};

	$repository = new PostIdentityReservations();
	$option     = $repository->sqlite_lease_option_name( $identity );
	$lease_row  = static fn(): ?string => $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', 'wp_options', $option ) );

	$assert( '' === $GLOBALS['wpdb']->last_error && str_starts_with( $option, 'datamachine_post_identity_lease_' ) && strlen( $option ) <= 191, 'lease option name is scoped and fits option_name' );

	// Acquire, then release, an uncontended identity.
	$assert( true === $repository->acquire_lock( $identity ), 'uncontended identity is fenced' );
	$assert( null !== $lease_row(), 'the fence is a stored lease row' );
	$reentrant = $repository->acquire_lock( $identity );
	$assert( $reentrant instanceof \WP_Error && 'identity_lock_reentrant' === $reentrant->get_error_code(), 'recursive acquisition in one request is refused' );
	$assert( true === $repository->release_lock( $identity ), 'owner releases its lease' );
	$assert( null === $lease_row(), 'release deletes the lease row' );

	// A second process holds the lease: this one waits, then reports retryable contention.
	$child = proc_open(
		array( PHP_BINARY, __FILE__, 'hold', $database ),
		array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
		$pipes
	);
	$assert( "HELD\n" === fgets( $pipes[1] ), 'another process acquires the lease' );
	$started   = microtime( true );
	$contended = ( new PostIdentityReservations() )->acquire_lock( $identity );
	$waited    = microtime( true ) - $started;
	$assert( $contended instanceof \WP_Error && 'identity_lock_unavailable' === $contended->get_error_code() && true === ( $contended->get_error_data()['retryable'] ?? null ), 'a held lease refuses another process with a retryable error' );
	$assert( $waited >= PostIdentityReservations::LOCK_TIMEOUT - 0.1, 'contention waits for the lock timeout like GET_LOCK()' );

	// The holder dies without releasing: the live lease keeps fencing the identity.
	fwrite( $pipes[0], "exit\n" );
	fclose( $pipes[0] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	proc_close( $child );
	$stale_payload = unserialize( (string) $lease_row() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
	$assert( is_array( $stale_payload ) && $stale_payload['expires_at'] - $stale_payload['started_at'] === PostIdentityReservations::SQLITE_LEASE_TTL, 'a dead holder leaves a lease bounded by the TTL' );

	// Once that lease expires, the next caller takes it over atomically.
	$stale_payload['expires_at'] = time() - 1;
	$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s', 'wp_options', serialize( $stale_payload ), $option ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$taker = new PostIdentityReservations();
	$assert( true === $taker->acquire_lock( $identity ), 'an expired lease is taken over' );
	$current = unserialize( (string) $lease_row() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
	$assert( is_array( $current ) && $current['token'] !== $stale_payload['token'], 'takeover stores the new owner token' );

	// A holder whose lease was taken over cannot delete the new owner's lease.
	$other = array(
		'token'      => 'other-owner',
		'started_at' => time(),
		'expires_at' => time() + 60,
	);
	$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s', 'wp_options', serialize( $other ), $option ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	$assert( false === $taker->release_lock( $identity ), 'release reports a lost lease' );
	$assert( serialize( $other ) === $lease_row(), 'release leaves the new owner lease in place' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

	unset( $pdo, $GLOBALS['wpdb'] );
	@unlink( $database ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink

	echo 0 === $failures ? "OK\n" : "{$failures} failure(s)\n";
	exit( 0 === $failures ? 0 : 1 );
}
