<?php
/**
 * Operator-only runner for registered data migrations.
 *
 * @package DataMachine\Core\Database\Migrations
 */

namespace DataMachine\Core\Database\Migrations;

use DataMachine\Core\Bootstrap\RuntimeEnvironment;
use DataMachine\Core\Database\Agents\ImportedAgentOwnerAccessMigration;
use DataMachine\Core\Database\Flows\MessageStepMigration;
use DataMachine\Core\FilesRepository\PrivateFilesBackendDrainMigration;
use DataMachine\Core\FilesRepository\PrivateFilesConflictDedupeMigration;
use DataMachine\Core\FilesRepository\PrivateFilesGroupWritableMigration;
use DataMachine\Core\FilesRepository\PrivateFilesMigration;
use DataMachine\Core\OAuth\AuthLegacyEnvelopeMigration;
use DataMachine\Core\OptionLeaseStore;

defined( 'ABSPATH' ) || exit;

/**
 * Discovers migrations, refuses web context, and serializes apply() with a lease.
 *
 * create_table() / ensure_all_tables() and request bootstrap must never call
 * apply(). Bounded data migrations run here, from two callers only:
 * `wp datamachine migrate run` and the Action Scheduler action ACTION_HOOK,
 * which processes one batch per invocation and reschedules itself while any
 * registered migration is incomplete. Web requests only read the completion
 * record and, when work remains, enqueue that action.
 */
class MigrationRunner {

	public const LEASE_OPTION = 'datamachine_migration_lease';

	public const LEASE_TTL = 120;

	/** Per-site option: migration id => marker recorded when it completed. */
	public const COMPLETED_OPTION = 'datamachine_migrations_completed';

	/** Action Scheduler hook that runs one bounded batch. */
	public const ACTION_HOOK = 'datamachine_migrations_run_next';

	/** Action Scheduler group for the background driver. */
	public const ACTION_GROUP = 'datamachine-maintenance';

	/** Entries one background batch may touch. */
	public const SCHEDULED_BATCH = 250;

	/** Seconds to wait before retrying when another invocation holds the lease. */
	public const LOCKED_RETRY_DELAY = 60;

	/**
	 * Seconds to wait before retrying a migration whose batch made no progress.
	 *
	 * Migrations report progress whenever their persisted state advanced, so
	 * this only applies to batches that left everything unchanged.
	 */
	public const STALLED_RETRY_DELAY = 3600;

	/**
	 * Registered migrations, in run order.
	 *
	 * runNext() applies the first incomplete one, so order matters:
	 * flows.message-step comes first because flows with the old steps fail until it ran,
	 * files.private-conflict-dedupe deletes redundant conflict-copy rows
	 * before files.private-backend-drain would copy them out to disk, and
	 * files.private-group-writable repairs file modes once every move ran.
	 *
	 * @return list<Migration>
	 */
	public static function registered(): array {
		$migrations = array(
			new MessageStepMigration(),
			new WebhookCredentialsMigration(),
			new AuthLegacyEnvelopeMigration(),
			new PrivateFilesConflictDedupeMigration(),
			new PrivateFilesBackendDrainMigration(),
			new PrivateFilesMigration(),
			new PrivateFilesGroupWritableMigration(),
			new ImportedAgentOwnerAccessMigration(),
			new LegacyPendingActionsMigration(),
		);

		/**
		 * Filter the registered Data Machine migrations.
		 *
		 * @param list<Migration> $migrations Default migrations.
		 */
		/**
		 * @var mixed $filtered
		 */
		$filtered = apply_filters( 'datamachine_migrations', $migrations );
		if ( ! is_array( $filtered ) ) {
			return $migrations;
		}

		$out = array();
		foreach ( $filtered as $item ) {
			if ( $item instanceof Migration ) {
				$out[] = $item;
			}
		}

		return $out;
	}

	/**
	 * Inspect every registered migration without mutating data.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function status(): array {
		$rows = array();
		foreach ( self::registered() as $migration ) {
			$inspect             = $migration->inspect();
			$inspect['id']       = $migration->id();
			$inspect['label']    = $migration->description();
			$inspect['recorded'] = self::isRecordedComplete( $migration );
			$rows[]              = $inspect;
		}

		return $rows;
	}

	/**
	 * Apply one bounded batch of one migration.
	 *
	 * @param string    $id       Migration id.
	 * @param int       $limit    Batch size.
	 * @param bool|null $operator Override operator-context detection. Null uses the runtime.
	 * @return array<string,mixed>
	 */
	public static function run( string $id, int $limit = 250, ?bool $operator = null ): array {
		if ( ! ( $operator ?? self::isOperatorContext() ) ) {
			return array(
				'success' => false,
				'code'    => 'web_context',
				'error'   => 'Migrations must not run in a web request. Use `wp datamachine migrate run`.',
				'id'      => $id,
			);
		}

		$migration = self::find( $id );
		if ( null === $migration ) {
			return array(
				'success' => false,
				'code'    => 'unknown_migration',
				'error'   => sprintf( 'Unknown migration: %s', $id ),
				'id'      => $id,
			);
		}

		if ( $migration->isComplete() ) {
			self::recordComplete( $migration );
			$inspect            = $migration->inspect();
			$inspect['success'] = true;
			$inspect['id']      = $id;
			$inspect['code']    = 'already_complete';

			return $inspect;
		}

		$now     = time();
		$token   = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 16 ) );
		$payload = array(
			'token'      => $token,
			'owner'      => $id,
			'started_at' => $now,
			'expires_at' => $now + self::LEASE_TTL,
			'ttl'        => self::LEASE_TTL,
		);
		$lease   = OptionLeaseStore::acquire( self::LEASE_OPTION, $payload, self::LEASE_TTL, $now, null, true );
		if ( ! $lease['acquired'] ) {
			return array(
				'success' => false,
				'code'    => 'locked',
				'error'   => 'Another migration invocation holds the lease. Retry after it finishes.',
				'id'      => $id,
				'holder'  => $lease['payload']['owner'] ?? '',
			);
		}

		try {
			$result         = $migration->apply( $limit );
			$result['id']   = $id;
			$result['code'] = ! empty( $result['complete'] ) ? 'complete' : 'in_progress';
			if ( ! empty( $result['complete'] ) ) {
				self::recordComplete( $migration );
			}

			return $result;
		} finally {
			OptionLeaseStore::release( self::LEASE_OPTION, $token );
		}
	}

	/**
	 * Apply one batch of the first incomplete migration.
	 *
	 * Migrations already recorded complete are skipped without I/O; a
	 * migration whose isComplete() now holds is recorded and skipped.
	 *
	 * @param int       $limit    Batch size.
	 * @param bool|null $operator Override operator-context detection. Null uses the runtime.
	 * @return array<string,mixed>
	 */
	public static function runNext( int $limit = 250, ?bool $operator = null ): array {
		if ( ! ( $operator ?? self::isOperatorContext() ) ) {
			return array(
				'success' => false,
				'code'    => 'web_context',
				'error'   => 'Migrations must not run in a web request. Use `wp datamachine migrate run`.',
			);
		}

		foreach ( self::registered() as $migration ) {
			if ( self::isRecordedComplete( $migration ) ) {
				continue;
			}
			if ( $migration->isComplete() ) {
				self::recordComplete( $migration );
				continue;
			}

			return self::run( $migration->id(), $limit, true );
		}

		return array(
			'success' => true,
			'code'    => 'all_complete',
			'error'   => '',
		);
	}

	/**
	 * Whether WP-CLI, the test suite or the background action is running.
	 */
	public static function isOperatorContext(): bool {
		return RuntimeEnvironment::is_wp_cli()
			|| RuntimeEnvironment::is_wordpress_tests()
			|| ( function_exists( 'doing_action' ) && doing_action( self::ACTION_HOOK ) );
	}

	public static function find( string $id ): ?Migration {
		foreach ( self::registered() as $migration ) {
			if ( $migration->id() === $id ) {
				return $migration;
			}
		}

		return null;
	}

	/**
	 * Whether the completion record matches the migration's current marker.
	 *
	 * @param Migration $migration Migration.
	 */
	public static function isRecordedComplete( Migration $migration ): bool {
		$records = get_option( self::COMPLETED_OPTION, array() );

		return is_array( $records ) && ( $records[ $migration->id() ] ?? null ) === $migration->marker();
	}

	/**
	 * Record a migration as complete for its current marker.
	 *
	 * @param Migration $migration Migration.
	 */
	public static function recordComplete( Migration $migration ): void {
		$records = get_option( self::COMPLETED_OPTION, array() );
		$records = is_array( $records ) ? $records : array();
		if ( ( $records[ $migration->id() ] ?? null ) === $migration->marker() ) {
			return;
		}

		$records[ $migration->id() ] = $migration->marker();
		update_option( self::COMPLETED_OPTION, $records, true );
	}

	/**
	 * Whether any registered migration lacks a current completion record.
	 *
	 * Reads one autoloaded option; never touches migration data.
	 */
	public static function hasPendingWork(): bool {
		foreach ( self::registered() as $migration ) {
			if ( ! self::isRecordedComplete( $migration ) ) {
				return true;
			}
		}

		return false;
	}

	/** Wire the background driver. */
	public static function register(): void {
		add_action( self::ACTION_HOOK, array( self::class, 'runScheduled' ) );
		add_action( 'action_scheduler_init', array( self::class, 'maybeSchedule' ) );
	}

	/**
	 * Request-time entry point: enqueue the background action when work remains.
	 *
	 * Never applies a migration. Cheap path: one autoloaded option read.
	 *
	 * @return bool Whether an action was enqueued.
	 */
	public static function maybeSchedule(): bool {
		if ( ( function_exists( 'wp_installing' ) && wp_installing() ) || ! self::hasPendingWork() ) {
			return false;
		}

		return self::schedule();
	}

	/**
	 * Enqueue the background action unless one is already pending or running.
	 *
	 * @param int $delay Seconds from now.
	 * @return bool Whether an action was enqueued.
	 */
	public static function schedule( int $delay = 0 ): bool {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}

		if ( as_has_scheduled_action( self::ACTION_HOOK, null, self::ACTION_GROUP ) ) {
			return false;
		}

		return (int) as_schedule_single_action( time() + max( 0, $delay ), self::ACTION_HOOK, array(), self::ACTION_GROUP, true ) > 0;
	}

	/**
	 * Action Scheduler callback: one bounded batch, then reschedule while work remains.
	 *
	 * @return array<string,mixed> The batch result.
	 */
	public static function runScheduled(): array {
		$result = self::runNext( self::SCHEDULED_BATCH, true );

		if ( self::hasPendingWork() ) {
			$delay = self::followUpDelay( $result );
			if ( self::STALLED_RETRY_DELAY === $delay ) {
				do_action(
					'datamachine_log',
					'warning',
					'A background migration batch made no progress; retrying after the stalled backoff.',
					array(
						'delay'  => $delay,
						'result' => $result,
					)
				);
			}
			self::scheduleFollowUp( $delay );
		}

		return $result;
	}

	/**
	 * Delay before the next background batch.
	 *
	 * @param array<string,mixed> $result Batch result.
	 */
	private static function followUpDelay( array $result ): int {
		$code = (string) ( $result['code'] ?? '' );
		if ( 'locked' === $code ) {
			return self::LOCKED_RETRY_DELAY;
		}
		if ( empty( $result['success'] ) || ( 'in_progress' === $code && empty( $result['progress'] ) ) ) {
			return self::STALLED_RETRY_DELAY;
		}

		return 0;
	}

	/**
	 * Schedule the next batch from inside the running action.
	 *
	 * The running action still counts as scheduled, so only a pending one
	 * suppresses the follow-up.
	 *
	 * @param int $delay Seconds from now.
	 */
	private static function scheduleFollowUp( int $delay ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}

		$pending = as_get_scheduled_actions(
			array(
				'hook'     => self::ACTION_HOOK,
				'group'    => self::ACTION_GROUP,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			),
			'ids'
		);
		if ( ! empty( $pending ) ) {
			return;
		}

		as_schedule_single_action( time() + max( 0, $delay ), self::ACTION_HOOK, array(), self::ACTION_GROUP );
	}
}
