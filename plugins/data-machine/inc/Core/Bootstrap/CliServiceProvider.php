<?php
/**
 * CLI service provider.
 *
 * @package DataMachine\Core\Bootstrap
 */

namespace DataMachine\Core\Bootstrap;

defined( 'ABSPATH' ) || exit;

use WP_CLI;

/**
 * Loads the Data Machine command surface in WP-CLI requests.
 */
final class CliServiceProvider {

	/**
	 * Register CLI commands when WP-CLI is active.
	 */
	public static function register(): void {
		// @phpstan-ignore-next-line Runtime constant may be defined false outside PHPStan's configured CLI context.
		if ( ! defined( 'WP_CLI' ) || ! (bool) constant( 'WP_CLI' ) ) {
			return;
		}

		static $registered = false;
		if ( $registered ) {
			return;
		}
		$registered = true;

		$cli_root = dirname( __DIR__, 2 ) . '/Cli';
		require_once $cli_root . '/ActionSchedulerWPCLICompat.php';

		// Bare `pipelines` and `pipelines <pipeline_id>` keep listing/showing pipelines.
		WP_CLI::add_hook( 'find_command_to_run_pre', array( \DataMachine\Cli\Commands\PipelinesCommand::class, 'route_bare_list_spelling' ) );

		$commands = array(
			'datamachine settings'          => \DataMachine\Cli\Commands\SettingsCommand::class,
			'datamachine flows'             => \DataMachine\Cli\Commands\Flows\FlowsCommand::class,
			'datamachine flows queue'       => \DataMachine\Cli\Commands\Flows\QueueCommand::class,
			'datamachine flows webhook'     => \DataMachine\Cli\Commands\Flows\WebhookCommand::class,
			'datamachine flows bulk-config' => \DataMachine\Cli\Commands\Flows\BulkConfigCommand::class,
			'datamachine alt-text'          => \DataMachine\Cli\Commands\AltTextCommand::class,
			'datamachine jobs'              => \DataMachine\Cli\Commands\JobsCommand::class,
			'datamachine migrate'           => \DataMachine\Cli\Commands\MigrateCommand::class,
			'datamachine cycle'             => array( \DataMachine\Cli\Commands\CycleCommand::class, 'run' ),
			'datamachine drain'             => \DataMachine\Cli\Commands\DrainCommand::class,
			'datamachine worker'            => \DataMachine\Cli\Commands\WorkerCommand::class,
			'datamachine ai'                => \DataMachine\Cli\Commands\AICommand::class,
			'datamachine pipelines'         => \DataMachine\Cli\Commands\PipelinesCommand::class,
			'datamachine posts'             => \DataMachine\Cli\Commands\PostsCommand::class,
			'datamachine logs'              => \DataMachine\Cli\Commands\LogsCommand::class,
			'datamachine agents'            => \DataMachine\Cli\Commands\AgentsCommand::class,
			'datamachine agents active'     => \DataMachine\Cli\Commands\Agents\ActiveCommand::class,
			'datamachine agents access'     => \DataMachine\Cli\Commands\Agents\AccessCommand::class,
			'datamachine agents token'      => \DataMachine\Cli\Commands\Agents\TokenCommand::class,
			'datamachine pending-actions'   => \DataMachine\Cli\Commands\PendingActionsCommand::class,
			'datamachine memory'            => \DataMachine\Cli\Commands\MemoryCommand::class,
			'datamachine memory daily'      => \DataMachine\Cli\Commands\Memory\DailyCommand::class,
			'datamachine memory files'      => \DataMachine\Cli\Commands\Memory\FilesCommand::class,
			'datamachine batch'             => \DataMachine\Cli\Commands\BatchCommand::class,
			'datamachine image'             => \DataMachine\Cli\Commands\ImageCommand::class,
			'datamachine auth'              => \DataMachine\Cli\Commands\AuthCommand::class,
			'datamachine tools'             => \DataMachine\Cli\Commands\ToolsCommand::class,
			'datamachine email'             => \DataMachine\Cli\Commands\EmailCommand::class,
			'datamachine system'            => \DataMachine\Cli\Commands\SystemCommand::class,
			'datamachine handlers'          => \DataMachine\Cli\Commands\HandlersCommand::class,
			'datamachine taxonomy'          => \DataMachine\Cli\Commands\TaxonomyCommand::class,
			'datamachine step-types'        => \DataMachine\Cli\Commands\StepTypesCommand::class,
			'datamachine processed-items'   => \DataMachine\Cli\Commands\ProcessedItemsCommand::class,
			'datamachine tracked-items'     => \DataMachine\Cli\Commands\TrackedItemsCommand::class,
			'datamachine retention'         => \DataMachine\Cli\Commands\RetentionCommand::class,
			'datamachine test'              => \DataMachine\Cli\Commands\TestCommand::class,
			'datamachine external'          => \DataMachine\Cli\Commands\ExternalCommand::class,
			'datamachine links'             => \DataMachine\Cli\Commands\LinksCommand::class,
			'datamachine blocks'            => \DataMachine\Cli\Commands\BlocksCommand::class,
			'datamachine meta-description'  => \DataMachine\Cli\Commands\MetaDescriptionCommand::class,
			'datamachine chat-identity'     => \DataMachine\Cli\Commands\ChatIdentityCommand::class,
		);

		foreach ( $commands as $command => $callable ) {
			// WP-CLI instantiates `array( class-string, method )` lazily; PHPStan cannot treat it as callable.
			// @phpstan-ignore-next-line
			WP_CLI::add_command( $command, $callable );
		}

		// Bare `flows` and `flows <pipeline_id>` keep listing flows.
		WP_CLI::add_hook( 'find_command_to_run_pre', array( \DataMachine\Cli\Commands\Flows\FlowsCommand::class, 'route_bare_list_spelling' ) );
	}
}
