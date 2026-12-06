<?php
/**
 * One bounded, resumable data migration.
 *
 * @package DataMachine\Core\Database\Migrations
 */

namespace DataMachine\Core\Database\Migrations;

defined( 'ABSPATH' ) || exit;

/**
 * A migration is inspectable without doing work and applyable in batches.
 *
 * Web requests must never call apply(). MigrationRunner enforces that: the
 * only callers are `wp datamachine migrate run` and the Action Scheduler
 * action MigrationRunner::ACTION_HOOK.
 */
abstract class Migration {

	/**
	 * Stable identifier, e.g. files.private-root.
	 */
	abstract public function id(): string;

	/**
	 * One-line operator description.
	 */
	abstract public function description(): string;

	/**
	 * Inspect durable progress without mutating data.
	 *
	 * @return array<string,mixed>
	 */
	abstract public function inspect(): array;

	/**
	 * Process one bounded batch.
	 *
	 * @param int $limit Maximum candidate entries this invocation may touch.
	 * @return array<string,mixed> Must include `success` and `complete`.
	 */
	abstract public function apply( int $limit ): array;

	/**
	 * Whether this site has nothing left to do.
	 *
	 * May do I/O. Web requests read MigrationRunner's completion record instead.
	 */
	abstract public function isComplete(): bool;

	/**
	 * Completion-record marker.
	 *
	 * MigrationRunner stores this value once isComplete() holds. When the
	 * marker changes (a new migration version, a different storage backend)
	 * the record goes stale and the migration is checked again.
	 */
	public function marker(): string {
		return '1';
	}
}
