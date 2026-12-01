<?php
/** Behavioral smoke test for JobsCommand reconcile-status target resolution. */

namespace DataMachine\Cli {
	class BaseCommand {}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	require_once __DIR__ . '/../inc/Cli/Commands/JobsCommand.php';

	use DataMachine\Cli\Commands\JobsCommand;

	$failed = 0;
	$total  = 0;
	$assert = static function ( string $label, bool $condition ) use ( &$failed, &$total ): void {
		++$total;
		if ( $condition ) {
			echo "  [PASS] {$label}\n";
			return;
		}
		++$failed;
		echo "  [FAIL] {$label}\n";
	};

	$reflection = new \ReflectionClass( JobsCommand::class );
	$command    = $reflection->newInstanceWithoutConstructor();
	$resolver   = $reflection->getMethod( 'resolve_reconciled_job_status' );

	echo "=== jobs-command-reconciliation-smoke ===\n";

	$skipped = $resolver->invoke(
		$command,
		array(
			'status'      => 'failed',
			'engine_data' => json_encode( array( 'job_status' => 'agent_skipped - source-rejected' ) ),
		)
	);
	$assert( 'engine skip status is the reconciled target', 'agent_skipped - source-rejected' === $skipped );

	$runtime_success = $resolver->invoke(
		$command,
		array(
			'status'      => 'failed',
			'engine_data' => json_encode(
				array(
					'runtime_provenance'     => array( 'status' => array( 'completed' => true ) ),
					'tool_execution_summary' => array( array( 'tool_name' => 'wiki_upsert', 'success' => true ) ),
				)
			),
		)
	);
	$assert( 'successful runtime and handler evidence reconciles to completed', 'completed' === $runtime_success );

	$no_evidence = $resolver->invoke(
		$command,
		array(
			'status'      => 'failed',
			'engine_data' => json_encode( array() ),
		)
	);
	$assert( 'rows without evidence are left alone', '' === $no_evidence );

	echo "\nJobs command reconciliation smoke complete: {$total} assertions, {$failed} failures.\n";
	exit( $failed > 0 ? 1 : 0 );
}
