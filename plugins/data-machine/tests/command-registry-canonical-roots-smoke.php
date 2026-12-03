<?php
/** Ensure command registration exposes canonical roots only. */

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CLI', true );

final class WP_CLI {
	/** @var array<string, class-string|array{0: class-string, 1: string}> */
	public static array $commands = array();
	public static array $routing_hooks = array();

	public static function add_command( string $command, string|array $class ): void {
		self::$commands[ $command ] = $class;
	}

	public static function add_hook( string $when, $callback ): void {
		if ( 'find_command_to_run_pre' === $when ) {
			self::$routing_hooks[] = $callback;
		}
	}
}

require_once dirname( __DIR__ ) . '/inc/Core/Bootstrap/CliServiceProvider.php';

\DataMachine\Core\Bootstrap\CliServiceProvider::register();

$map     = WP_CLI::$commands;
$aliases = array_values(
	array_filter(
		array_keys( $map ),
		static fn( string $command ): bool => in_array( $command, array( 'datamachine flow', 'datamachine agent', 'datamachine setting', 'datamachine job', 'datamachine cycles', 'datamachine pipeline', 'datamachine post', 'datamachine log', 'datamachine pending-action', 'datamachine handler', 'datamachine step-type', 'datamachine processed-item', 'datamachine tracked-item', 'datamachine fetch test', 'datamachine link', 'datamachine block' ), true )
	)
);

sort( $aliases );
if ( array() !== $aliases || array() !== WP_CLI::$routing_hooks ) {
	fwrite( STDERR, 'FAIL: provider exposes non-canonical command aliases.' . PHP_EOL );
	exit( 1 );
}
if ( array() === $map ) {
	fwrite( STDERR, 'FAIL: provider registered no commands.' . PHP_EOL );
	exit( 1 );
}
foreach ( $map as $command => $callable ) {
	$class = is_array( $callable ) ? $callable[0] : $callable;
	$path = dirname( __DIR__ ) . '/inc/' . str_replace( '\\', '/', substr( $class, strlen( 'DataMachine\\' ) ) ) . '.php';
	if ( ! str_starts_with( $command, 'datamachine ' ) || ! is_file( $path ) ) {
		fwrite( STDERR, "FAIL: invalid command registration {$command} => {$class}." . PHP_EOL );
		exit( 1 );
	}
	if ( preg_match( '/^\s*\*\s+@alias\s/m', (string) file_get_contents( $path ) ) ) {
		fwrite( STDERR, "FAIL: {$command} declares a duplicate subcommand spelling." . PHP_EOL );
		exit( 1 );
	}
}
if ( array( 'DataMachine\\Cli\\Commands\\CycleCommand', 'run' ) !== ( $map['datamachine cycle'] ?? null ) ) {
	fwrite( STDERR, 'FAIL: datamachine cycle must register the public CycleCommand::run() method as its leaf command.' . PHP_EOL );
	exit( 1 );
}
foreach ( array( 'Jobs', 'Batch', 'Cycle' ) as $family ) {
	if ( str_contains( (string) file_get_contents( dirname( __DIR__ ) . "/inc/Cli/Commands/{$family}Command.php" ), 'function __invoke' ) ) {
		fwrite( STDERR, "FAIL: {$family}Command must expose public subcommand methods instead of __invoke dispatch." . PHP_EOL );
		exit( 1 );
	}
}
if ( ! isset( $map['datamachine flows'], $map['datamachine agents'] ) ) {
	fwrite( STDERR, 'FAIL: canonical flow and agent roots are missing.' . PHP_EOL );
	exit( 1 );
}

$registered = $map;
\DataMachine\Core\Bootstrap\CliServiceProvider::register();
if ( $registered !== WP_CLI::$commands ) {
	fwrite( STDERR, 'FAIL: repeated provider registration changed the command map.' . PHP_EOL );
	exit( 1 );
}

// #4128: content/system families expose documented native subcommand methods and run abilities through AbilityRunner.
$routed = array( 'links' => 'InternalLinkingAbilities::', 'posts' => '->executeQueryPosts', 'blocks' => 'PostBlocksAbility::execute', 'system' => 'DrainJobAbility', 'image' => 'Abilities::generateImage' );
foreach ( array( 'links', 'system', 'image', 'posts', 'blocks', 'taxonomy', 'test', 'settings', 'pending-actions', 'tools' ) as $root ) {
	$source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/' . str_replace( '\\', '/', substr( $map[ "datamachine {$root}" ], strlen( 'DataMachine\\' ) ) ) . '.php' );
	preg_match_all( '#/\*\*((?:(?!\*/).)*)\*/\s*public function (\w+)\(#s', $source, $documented );
	preg_match_all( '#public function (\w+)\(#', $source, $public );
	$docblocks   = array_combine( $documented[2], $documented[1] );
	$subcommands = array_diff( $public[1], array( 'redactSecretsForDisplay' ) );
	$undocumented = array_filter( $subcommands, static fn( string $method ): bool => ! preg_match( '/## (OPTIONS|EXAMPLES)/', $docblocks[ $method ] ?? '' ) );
	$dispatches   = preg_match( '#===\s*\$args\[0\]|\$args\[0\]\s*===|function dispatch\(#', $source ) || ( 'test' !== $root && in_array( '__invoke', $subcommands, true ) );
	if ( array() === $subcommands || array() !== $undocumented || $dispatches || ( isset( $routed[ $root ] ) && ( ! str_contains( $source, 'AbilityRunner::execute(' ) || str_contains( $source, $routed[ $root ] ) ) ) ) {
		fwrite( STDERR, "FAIL: datamachine {$root} must use documented native subcommands routed through AbilityRunner." . PHP_EOL );
		exit( 1 );
	}
}

echo "CLI provider canonical roots smoke passed.\n";
