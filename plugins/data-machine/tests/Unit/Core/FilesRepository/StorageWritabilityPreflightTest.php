<?php
/**
 * Job storage writability preflight coverage (#4272).
 *
 * @package DataMachine\Tests\Unit\Core\FilesRepository
 */

namespace DataMachine\Tests\Unit\Core\FilesRepository;

use DataMachine\Cli\Commands\WorkerCommand;
use DataMachine\Cli\WorkerLock;
use DataMachine\Core\FilesRepository\StorageWritabilityPreflight;
use WP_UnitTestCase;

class StorageWritabilityPreflightTest extends WP_UnitTestCase {

	private string $tmp_root;

	public function set_up(): void {
		parent::set_up();
		$this->tmp_root = trailingslashit( get_temp_dir() ) . 'dm-storage-preflight-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->tmp_root );
	}

	public function tear_down(): void {
		remove_all_filters( StorageWritabilityPreflight::FILTER );
		$this->removeTree( $this->tmp_root );
		parent::tear_down();
	}

	public function test_writable_directory_passes_and_leaves_no_probe_file(): void {
		$base = $this->tmp_root . '/datamachine-files';

		$result = StorageWritabilityPreflight::check( $base );

		$this->assertTrue( $result['writable'], (string) $result['message'] );
		$this->assertNull( $result['message'] );
		$this->assertSame( $base, $result['path'] );
		$this->assertNotSame( '', $result['user'] );
		$this->assertDirectoryExists( $base );
		$this->assertSame( array(), glob( $base . '/.datamachine-write-probe-*' ) );
	}

	public function test_uncreatable_directory_fails_with_user_path_and_remediation(): void {
		// A regular file blocks directory creation even for privileged users.
		$blocker = $this->tmp_root . '/not-a-directory';
		file_put_contents( $blocker, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$base = $blocker . '/datamachine-files';

		$result = StorageWritabilityPreflight::check( $base );

		$this->assertFalse( $result['writable'] );
		$this->assertSame( $base, $result['path'] );
		$this->assertNotEmpty( $result['error'] );
		$this->assertStringContainsString( 'user: ' . $result['user'], (string) $result['message'] );
		$this->assertStringContainsString( $base, (string) $result['message'] );
		$this->assertStringContainsString( 'web server / file-owner user', (string) $result['message'] );
	}

	public function test_guard_refuses_to_run_work_when_storage_unwritable(): void {
		$this->forceUnwritable();
		$claimed = 0;

		$guarded = StorageWritabilityPreflight::guard(
			static function () use ( &$claimed ): string {
				++$claimed;
				return 'claimed';
			},
			$this->tmp_root . '/datamachine-files'
		);

		$this->assertTrue( $guarded['refused'] );
		$this->assertNull( $guarded['result'] );
		$this->assertSame( 0, $claimed, 'No work may be claimed when storage is unwritable.' );
		$this->assertFalse( $guarded['preflight']['writable'] );
		$this->assertStringContainsString( 'Refusing to claim work', (string) $guarded['preflight']['message'] );
	}

	public function test_guard_runs_work_when_storage_writable(): void {
		$guarded = StorageWritabilityPreflight::guard(
			static fn (): string => 'claimed',
			$this->tmp_root . '/datamachine-files'
		);

		$this->assertFalse( $guarded['refused'] );
		$this->assertSame( 'claimed', $guarded['result'] );
	}

	public function test_worker_run_loop_refuses_to_claim_when_storage_unwritable(): void {
		if ( ! class_exists( '\WP_CLI_Command' ) ) {
			require_once dirname( __DIR__, 3 ) . '/Doubles/AccessActionsCliCommand.php';
		}
		$this->forceUnwritable();

		foreach ( array( 'queue', 'job' ) as $mode ) {
			$stats = WorkerCommand::runLoop(
				array(
					'mode'          => $mode,
					'once'          => true,
					'recover_stuck' => false,
					'time_limit'    => 30,
				)
			);

			$this->assertSame( StorageWritabilityPreflight::REASON, $stats['stop_reason'], $mode );
			$this->assertSame( 0, $stats['passes'], $mode );
			$this->assertSame( 0, $stats['job_claims'], $mode );
			$this->assertSame( $mode, $stats['mode'] );
			$this->assertSame( '/srv/uploads/datamachine-files/pipeline-1', $stats['storage_path'] );
			$this->assertStringContainsString( 'opencode', $stats['storage_message'] );
			$this->assertStringContainsString( 'Refusing to claim work', $stats['storage_message'] );

			$lock = WorkerLock::snapshot();
			$this->assertNotSame( 'held', (string) ( $lock['lock_status'] ?? '' ), 'Refused worker must not take the worker lock.' );
		}
	}

	private function forceUnwritable(): void {
		add_filter(
			StorageWritabilityPreflight::FILTER,
			static fn ( array $result ): array => array_merge(
				$result,
				array(
					'writable'         => false,
					'path'             => '/srv/uploads/datamachine-files/pipeline-1',
					'user'             => 'opencode',
					'error'            => 'Existing job storage directories are not writable.',
					'unwritable_paths' => array( '/srv/uploads/datamachine-files/pipeline-1' ),
				)
			)
		);
	}

	private function removeTree( string $path ): void {
		if ( is_file( $path ) || is_link( $path ) ) {
			wp_delete_file( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( (array) scandir( $path ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$this->removeTree( $path . '/' . $entry );
		}
		rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
