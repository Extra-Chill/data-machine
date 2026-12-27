<?php
/**
 * Pure-PHP smoke: repository workflows pin actions and scope token permissions.
 *
 * Run with: php tests/ci-workflow-policy-smoke.php
 *
 * @package DataMachine\Tests
 */

$workflow_dir = dirname( __DIR__, 3 ) . '/.github/workflows';
if ( ! is_dir( $workflow_dir ) ) {
	// The plugin is checked out or mounted outside the monorepo.
	fwrite( STDOUT, "SKIP: no repository workflows at {$workflow_dir}\n" );
	exit( 0 );
}
$workflows = glob( $workflow_dir . '/*.yml' );
$failures     = array();
$passes       = 0;

$assert = static function ( bool $condition, string $label ) use ( &$failures, &$passes ): void {
	if ( $condition ) {
		++$passes;
		return;
	}
	$failures[] = $label;
	fwrite( STDERR, "FAIL {$label}\n" );
};

$assert( is_array( $workflows ) && count( $workflows ) > 0, 'workflow directory contains workflows' );

foreach ( (array) $workflows as $path ) {
	$name = basename( $path );
	$yaml = (string) file_get_contents( $path );

	// Every remote action or reusable workflow is pinned to a full commit SHA with a version comment.
	preg_match_all( '/^\s*(?:-\s+)?uses:\s*(\S+)(.*)$/m', $yaml, $uses, PREG_SET_ORDER );
	foreach ( $uses as $use ) {
		$ref = $use[1];
		if ( str_starts_with( $ref, './' ) || str_starts_with( $ref, 'docker://' ) ) {
			continue;
		}
		$assert( 1 === preg_match( '/@[0-9a-f]{40}$/', $ref ), "{$name}: {$ref} is pinned to a commit SHA" );
		$assert( 1 === preg_match( '/^\s*#\s*v?\d/', $use[2] ), "{$name}: {$ref} carries a version comment" );
	}

	$assert( ! str_contains( $yaml, 'secrets: inherit' ), "{$name}: passes secrets explicitly" );
	$assert( ! str_contains( $yaml, 'pull_request_target' ), "{$name}: does not use pull_request_target" );

	// Workflow-level token is read-only; write scopes are granted per job.
	$assert( 1 === preg_match( '/^permissions:\n  contents: read\n(?!  )/m', $yaml ), "{$name}: workflow-level permissions are contents: read only" );
	$assert( ! str_contains( $yaml, 'id-token: write' ), "{$name}: does not request id-token" );

	$runs_on_pull_request = 1 === preg_match( '/^  pull_request:/m', $yaml );
	if ( $runs_on_pull_request ) {
		// Jobs defined here that run pull request code never mint a GitHub App token.
		$assert( ! str_contains( $yaml, 'create-github-app-token' ), "{$name}: pull request jobs do not mint a GitHub App token" );
	}
}

// The release flow keeps the scopes and credentials it needs.
$release = (string) file_get_contents( $workflow_dir . '/release.yml' );
$assert( 1 === preg_match( '/^  release:\n(?:    #[^\n]*\n)*    permissions:\n      contents: write\n      issues: write\n      pull-requests: write\n/m', $release ), 'release job grants contents, issues and pull-requests write' );
$assert( str_contains( $release, 'HOMEBOY_APP_ID: ${{ secrets.HOMEBOY_APP_ID }}' ) && str_contains( $release, 'HOMEBOY_APP_PRIVATE_KEY: ${{ secrets.HOMEBOY_APP_PRIVATE_KEY }}' ), 'release passes the Homeboy App credentials explicitly' );
$assert( 1 === preg_match( '/^      action-ref: [0-9a-f]{40}$/m', $release ), 'release runs the composite action at the pinned revision' );
$assert( ! preg_match( '/^  pull_request/m', $release ), 'release does not run on pull requests' );

if ( $failures ) {
	fwrite( STDERR, count( $failures ) . " failure(s)\n" );
	exit( 1 );
}
fwrite( STDOUT, "CI workflow policy smoke passed ({$passes} assertions).\n" );
