<?php
/**
 * Mediavine revenue refresh, from schedule definitions through ledger storage.
 *
 * @package DataMachineBusiness\Tests
 */

namespace DataMachineBusiness\Tests\Unit\Engine\AI\System\Tasks;

use AgentsAPI\AI\Routines\WP_Agent_Routine_Registry;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Engine\Scheduling\FlowRoutines;
use DataMachine\Engine\Tasks\RecurringScheduleRegistry;
use DataMachineBusiness\Abilities\Analytics\MediavineReportsAbilities;
use DataMachineBusiness\Abilities\Revenue\RevenueLedger;
use DataMachineBusiness\Abilities\Revenue\RevenueLedgerAbilities;
use DataMachineBusiness\Engine\AI\System\Tasks\MediavineRevenueRefreshTask;
use WP_UnitTestCase;

class MediavineRevenueRefreshTaskTest extends WP_UnitTestCase {

	private const RUN_AT = 1772517600; // 2026-03-03 06:00 UTC.

	private array $requests   = array();
	private bool $repeat_page = false;
	private float $revenue    = 1.25;

	public function set_up(): void {
		parent::set_up();
		Jobs::create_table();
		RevenueLedger::create_table();
		update_site_option( MediavineReportsAbilities::CONFIG_OPTION, array(
			'email'    => 'publisher@example.test',
			'password' => 'test-password',
			'site_id'  => '912345',
		) );
		set_transient( MediavineReportsAbilities::TOKEN_TRANSIENT, 'test-token', HOUR_IN_SECONDS );
		RecurringScheduleRegistry::reset();
		add_filter( 'pre_http_request', array( $this, 'interceptReport' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'interceptReport' ), 10 );
		delete_transient( MediavineReportsAbilities::TOKEN_TRANSIENT );
		delete_site_option( MediavineReportsAbilities::CONFIG_OPTION );
		RecurringScheduleRegistry::reset();
		parent::tear_down();
	}

	public function interceptReport( $pre, array $args, string $url ): array {
		$this->assertStringEndsWith( '/graphql', $url );
		$variables        = json_decode( $args['body'], true )['variables']['data'];
		$this->requests[] = $variables;
		$page             = $variables['page'];
		$size             = $variables['perPage'];
		$paths            = 1 === $page ? range( 1, $size ) : array( $this->repeat_page ? 1 : $size + 1 );
		$rows             = array_map( fn( int $path ): array => array( 'path' => '/page-' . $path, 'pageRevenue' => $this->revenue ), $paths );

		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'data' => array( 'pagesSummary' => array(
				'meta'  => array( 'totalCount' => $size + 1 ),
				'pages' => $rows,
			) ) ) ),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
		);
	}

	private function createJob(): int {
		$job_id = ( new Jobs() )->create_job( array(
			'pipeline_id' => 'direct',
			'flow_id'     => 'direct',
			'source'      => 'system',
			'label'       => 'Mediavine Revenue Refresh',
		) );
		$this->assertGreaterThan( 0, (int) $job_id );
		return (int) $job_id;
	}

	public function test_registered_schedules_are_disabled_without_complete_config(): void {
		$this->assertSame( MediavineRevenueRefreshTask::class, apply_filters( 'datamachine_tasks', array() )[ MediavineRevenueRefreshTask::TASK_TYPE ] );
		$bindings = array(
			MediavineRevenueRefreshTask::TASK_TYPE               => array( '0 6 * * *', 'current' ),
			MediavineRevenueRefreshTask::PREVIOUS_MONTH_SCHEDULE => array( '0 6 3 * *', 'previous' ),
		);
		FlowRoutines::boot();
		foreach ( $bindings as $id => list( $cron, $window ) ) {
			$schedule = RecurringScheduleRegistry::get( $id );
			$this->assertSame( MediavineRevenueRefreshTask::TASK_TYPE, $schedule['task_type'] );
			$this->assertSame( 'cron', $schedule['interval'] );
			$this->assertSame( $cron, $schedule['cron_expression'] );
			$this->assertSame( array( 'window' => $window ), $schedule['task_params'] );
			$this->assertTrue( $schedule['network_only'] );
			$this->assertTrue( RecurringScheduleRegistry::isEnabled( $schedule ) );
			$routine = WP_Agent_Routine_Registry::find( FlowRoutines::system_routine_id( $id ) );
			$this->assertNotNull( $routine );
			$this->assertSame( $cron, $routine->get_expression() );
		}

		delete_site_option( MediavineReportsAbilities::CONFIG_OPTION );
		RecurringScheduleRegistry::reset();
		FlowRoutines::boot();
		foreach ( array_keys( $bindings ) as $id ) {
			$this->assertFalse( RecurringScheduleRegistry::isEnabled( RecurringScheduleRegistry::get( $id ) ) );
			$this->assertNull( WP_Agent_Routine_Registry::find( FlowRoutines::system_routine_id( $id ) ) );
		}
		$job_id = $this->createJob();
		( new MediavineRevenueRefreshTask() )->executeTask( $job_id, array() );
		$this->assertSame( array(), $this->requests );
		$this->assertTrue( ( new Jobs() )->retrieve_engine_data( $job_id )['skipped'] );
	}

	public function test_refresh_periods_handle_leap_day_and_month_rollover(): void {
		$this->assertSame( array(
			'previous' => array( 'period' => '2024-02', 'start_date' => '2024-02-01', 'end_date' => '2024-02-29' ),
			'current'  => array( 'period' => '2024-03', 'start_date' => '2024-03-01', 'end_date' => '2024-03-02' ),
		), MediavineRevenueRefreshTask::refreshPeriods( strtotime( '2024-03-03 UTC' ) ) );
		$this->assertSame( array(
			'previous' => array( 'period' => '2025-12', 'start_date' => '2025-12-01', 'end_date' => '2025-12-31' ),
		), MediavineRevenueRefreshTask::refreshPeriods( strtotime( '2026-01-01 UTC' ) ) );
	}

	public function test_run_replaces_complete_paginated_snapshots_and_preserves_them_on_fetch_error(): void {
		$periods = MediavineRevenueRefreshTask::refreshPeriods( self::RUN_AT );
		$task    = new class( self::RUN_AT ) extends MediavineRevenueRefreshTask {
			public function __construct( private int $timestamp ) {
			}

			protected function now(): int {
				return $this->timestamp;
			}
		};
		$jobs    = new Jobs();
		$count   = MediavineReportsAbilities::PAGES_PER_PAGE + 1;
		foreach ( array( 1.25, 2.5 ) as $index => $revenue ) {
			$this->revenue  = $revenue;
			$this->requests = array();
			$job_id         = $this->createJob();
			$task->executeTask( $job_id, array() );
			$this->assertStringStartsWith( 'completed', strtolower( $jobs->get_job( $job_id )['status'] ) );
			$this->assertSame( array_values( $periods ), $jobs->retrieve_engine_data( $job_id )['periods'] );
			$this->assertSame( array( 1, 2, 1, 2 ), array_column( $this->requests, 'page' ) );
			$this->assertSame( array( '2026-02-01', '2026-02-01', '2026-03-01', '2026-03-01' ), array_map( static fn( string $date ): string => substr( $date, 0, 10 ), array_column( $this->requests, 'startDate' ) ) );
			foreach ( $periods as $period ) {
				$this->assertSame( array( 'replaced' => $index * $count, 'inserted' => $count ), $jobs->retrieve_engine_data( $job_id )['ledger'][ $period['period'] ] );
			}
		}

		$this->repeat_page = true;
		$this->revenue     = 99.0;
		$failed_id         = $this->createJob();
		$task->executeTask( $failed_id, array() );
		$this->assertStringStartsWith( 'failed', strtolower( $jobs->get_job( $failed_id )['status'] ) );
		foreach ( $periods as $period ) {
			$query = RevenueLedgerAbilities::query( array(
				'source'       => 'mediavine',
				'account'      => '912345',
				'start_date'   => $period['start_date'],
				'end_date'     => $period['end_date'],
				'include_rows' => true,
				'limit'        => 1000,
			) );
			$this->assertIsArray( $query );
			// Page rows are breakdowns, excluded from ledger totals; verify the stored snapshot survived.
			$this->assertSame( $count, $query['counts']['page_breakdown_rows'] );
			$this->assertSame( array( 2.5 ), array_values( array_unique( array_map( static fn( array $row ): float => (float) $row['amount'], $query['rows'] ) ) ) );
		}
	}
}
