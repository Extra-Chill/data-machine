<?php
/**
 * Data Machine - current schema bootstrap.
 *
 * Installs and deploy-in-place updates converge directly on the 1.0 schema.
 *
 * @package DataMachine
 * @since 0.84.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Ensure current deploy-time schema additions exist for the current site.
 *
 * Creates or updates every Data Machine database table and runs the
 * version-gated schema ensures. dbDelta is idempotent, so this is cheap to
 * re-run on every DATAMACHINE_VERSION bump and safe on fresh installs whose
 * activation hook never fired (test harness, deploy-in-place, etc).
 *
 * @since 0.84.0
 * @return bool Whether schema and data-preservation convergence succeeded.
 */
function datamachine_ensure_current_schema(): bool {
	return \DataMachine\Core\Bootstrap\ActivationServiceProvider::ensure_all_tables();
}

/**
 * Install the independently versioned post identity reservation schema.
 *
 * Identity-backed writes fail closed until this table exists on the current
 * site, so its rollout does not depend on the general plugin version gate.
 */
function datamachine_maybe_install_post_identity_reservations(): void {
	$version = \DataMachine\Core\Database\PostIdentityReservations\PostIdentityReservations::SCHEMA_VERSION;

	// Cheap path: the marker records a verified schema. Any reservation
	// database error clears it (PostIdentityReservations::log_failure), so a
	// table that disappears is revalidated and repaired on the next request
	// while the failing write itself still fails closed.
	if ( (int) get_option( 'datamachine_post_identity_reservations_schema', 0 ) === $version ) {
		return;
	}

	$repository = new \DataMachine\Core\Database\PostIdentityReservations\PostIdentityReservations();
	$validation = $repository->validate_schema();
	if ( true === $validation ) {
		update_option( 'datamachine_post_identity_reservations_schema', $version, true );
		return;
	}
	update_option( 'datamachine_post_identity_reservations_schema', 0, true );

	\DataMachine\Core\Database\PostIdentityReservations\PostIdentityReservations::create_table();
	$repository = new \DataMachine\Core\Database\PostIdentityReservations\PostIdentityReservations();
	if ( true === $repository->validate_schema() ) {
		update_option( 'datamachine_post_identity_reservations_schema', $version, true );
	}
}

/**
 * Maybe ensure current schema on plugins_loaded.
 *
 * Reads the persisted `datamachine_db_version` option and compares it to
 * the `DATAMACHINE_VERSION` constant. On mismatch, ensures the canonical
 * schema and bumps the option to the new version.
 *
 * Cheap-path early return: when the option matches the constant (the
 * common case on every request for a stable install), this function does
 * one option read and exits. The chain only re-enters when a deploy has
 * advanced the constant past the option.
 *
 * Network considerations: on multisite, `datamachine_db_version` is stored
 * per-site (autoloaded `wp_options`). The hook fires per-request which is
 * naturally per-blog, so each subsite converges independently on its own
 * first post-deploy request. Sites with no traffic don't pay the cost
 * until they're hit. Activation still uses the lifecycle service provider
 * to initialize every site eagerly when the operator explicitly activates
 * network-wide.
 *
 * Network-scoped agent tables don't need per-site setup because they live
 * on `base_prefix` and are touched once by activation.
 *
 * @since 0.84.0
 * @return void
 */
function datamachine_maybe_ensure_current_schema(): void {
	if ( function_exists( 'wp_installing' ) && wp_installing() ) {
		return;
	}

	// Cheap path: option matches code. Most requests on a stable install.
	$persisted = get_option( 'datamachine_db_version', '' );
	if ( DATAMACHINE_VERSION === $persisted ) {
		return;
	}

	// Mismatch: a deploy bumped the constant past the persisted option, or the
	// activation hook never fired for this install at all.
	if ( ! datamachine_ensure_current_schema() ) {
		return;
	}
	datamachine_run_deferred_site_setup();
	update_option( 'datamachine_db_version', DATAMACHINE_VERSION, true );
}

/**
 * Run the non-schema activation work that a deploy or a never-activated install
 * would otherwise skip.
 *
 * `datamachine_ensure_current_schema()` already covers every table, so an
 * install that was deployed in place rather than activated ends up with a
 * complete database and an incomplete site: no `datamachine_*` capabilities on
 * any role, and no seeded settings. That is a confusing half-working state —
 * the data is right and every capability check fails.
 *
 * Three ways an install reaches it:
 *
 * - deploy-in-place, where files are updated and activation is never toggled
 * - a test harness that loads the plugin without activating it
 * - a must-use plugin, for which `register_activation_hook` never fires at all
 *
 * Both calls below are idempotent by construction. `add_cap()` is a no-op for a
 * capability the role already has, and `activate_defaults_for_site()`
 * uses `add_option()`, which will not overwrite an operator's existing settings.
 * That matters because this runs on every version bump, not only once.
 *
 * Deliberately NOT included: `ComposableFileGenerator::regenerate_all()`. It is
 * expensive and activation-only by design, and the composable files have their
 * own invalidation path. Adding it here would put a full regeneration on the
 * first request after every deploy.
 *
 * @since 0.171.4
 * @return void
 */
function datamachine_run_deferred_site_setup(): void {
	\DataMachine\Core\Bootstrap\ActivationServiceProvider::register_capabilities();
	\DataMachine\Core\Bootstrap\ActivationServiceProvider::activate_defaults_for_site();
}

/**
 * Move private files out of public uploads on the first request after upgrade,
 * and again whenever the private files backend changes. Then schedule the
 * canary self-check once per version/backend.
 *
 * Gated by its own per-site marker rather than `datamachine_db_version`, so it
 * also runs on installs whose version gate was already advanced by activation
 * and retries on the next request when a move fails. Runs before any runtime
 * code (priority 5) can resolve or write a private path.
 *
 * @return void
 */
function datamachine_maybe_migrate_private_files(): void {
	if ( function_exists( 'wp_installing' ) && wp_installing() ) {
		return;
	}

	\DataMachine\Core\FilesRepository\PrivateFilesMigration::maybe_run();
	\DataMachine\Core\FilesRepository\PrivateFilesHealth::maybe_schedule();
}

// Ensure schema early in plugins_loaded (priority 5) so that
// RuntimeServiceProvider at priority 20 — and every consumer
// after it sees the current shape. Same hook fires for both activated
// and upgraded installs; the option-gate inside the function avoids
// double-running when activation already initialized this request.
add_action( 'plugins_loaded', 'datamachine_maybe_ensure_current_schema', 5 );
add_action( 'plugins_loaded', 'datamachine_maybe_install_post_identity_reservations', 5 );
add_action( 'plugins_loaded', 'datamachine_maybe_migrate_private_files', 5 );
add_action( 'plugins_loaded', array( \DataMachine\Core\FilesRepository\PrivateFilesHealth::class, 'register' ), 5 );
// The database private-files backend stores paths as dmprivate:// URLs.
add_action( 'plugins_loaded', array( \DataMachine\Core\FilesRepository\PrivateFilesStreamWrapper::class, 'register' ), 1 );
