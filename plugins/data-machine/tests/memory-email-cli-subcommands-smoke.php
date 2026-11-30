<?php
/**
 * Native WP-CLI subcommand contracts for `wp datamachine memory` and `email`.
 *
 * Run with: php tests/memory-email-cli-subcommands-smoke.php
 *
 * @package DataMachine\Tests
 */

$root     = dirname( __DIR__ );
$provider = (string) file_get_contents( $root . '/inc/Core/Bootstrap/CliServiceProvider.php' );
$failures = array();

$assert = static function ( bool $condition, string $message ) use ( &$failures ): void {
	echo ( $condition ? 'PASS' : 'FAIL' ) . ": {$message}\n";
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

/**
 * Map each `@subcommand <name>` docblock to the public method it documents.
 *
 * @param string $file Command class file.
 * @return array<string, string> Subcommand spelling => method name.
 */
$subcommands = static function ( string $file ) use ( $root ): array {
	preg_match_all(
		'/@subcommand ([a-z-]+)\s*(?:\*[^\n]*\n\s*)*\*\/\s*public function ([a-z_]+)\( array \$args, array \$(?:assoc_args|flags) \)/',
		(string) file_get_contents( $root . '/' . $file ),
		$matches
	);
	return array_combine( $matches[1], $matches[2] );
};

$expected = array(
	'datamachine memory'       => array( 'inc/Cli/Commands/MemoryCommand.php', 'MemoryCommand', array( 'read', 'sections', 'write', 'delete', 'search', 'injectable-files', 'compose', 'compose-status', 'section-list', 'explain', 'paths' ) ),
	'datamachine memory daily' => array( 'inc/Cli/Commands/Memory/DailyCommand.php', 'Memory\\DailyCommand', array( 'list', 'read', 'write', 'append', 'delete', 'search' ) ),
	'datamachine memory files' => array( 'inc/Cli/Commands/Memory/FilesCommand.php', 'Memory\\FilesCommand', array( 'list', 'check' ) ),
	'datamachine email'        => array( 'inc/Cli/Commands/EmailCommand.php', 'EmailCommand', array( 'mailboxes', 'mailbox-connect', 'mailbox-grant', 'forward', 'send', 'send-queued', 'fetch', 'read', 'reply', 'delete', 'move', 'flag', 'batch-move', 'batch-flag', 'batch-delete', 'unsubscribe', 'batch-unsubscribe', 'test-connection' ) ),
);

foreach ( $expected as $command => list( $file, $class, $spellings ) ) {
	$registered = str_contains( $provider, "'{$command}'" ) && str_contains( $provider, '\\DataMachine\\Cli\\Commands\\' . $class . '::class' );
	$assert( $registered, "{$command} is registered natively in CliServiceProvider" );

	$map = $subcommands( $file );
	$assert( array() === array_diff( $spellings, array_keys( $map ) ), "{$command} exposes every subcommand as a public documented method" );
	$assert( array() === array_diff( array_keys( $map ), $spellings ), "{$command} exposes no unexpected subcommands" );

	$source = (string) file_get_contents( $root . '/' . $file );
	$assert( ! str_contains( $source, 'function __invoke' ) && ! str_contains( $source, 'function dispatch' ), "{$command} has no hand-rolled dispatcher" );
	$assert( ! preg_match( '/switch \( \$action \)/', $source ), "{$command} does not switch on a positional action" );
}

$memory = (string) file_get_contents( $root . '/inc/Cli/Commands/MemoryCommand.php' );
$email  = (string) file_get_contents( $root . '/inc/Cli/Commands/EmailCommand.php' );
$assert( ! str_contains( $memory, 'function daily' ) && ! str_contains( $memory, 'function files' ), 'memory daily/files are nested commands, not action positionals' );
$assert( ! str_contains( $memory, 'wp_get_ability' ) && ! str_contains( $email, 'wp_get_ability' ), 'memory and email execute abilities through AbilityRunner' );
$assert( str_contains( $email, 'AbilityRunner::execute(' ) && str_contains( $memory, "AbilityRunner::execute( 'datamachine/list-injectable-memory-files'" ), 'AbilityRunner is the ability boundary for memory and email' );

if ( $failures ) {
	exit( 1 );
}

echo 'memory-email-cli-subcommands-smoke: ok' . PHP_EOL;
