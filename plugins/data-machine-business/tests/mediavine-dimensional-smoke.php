<?php
/**
 * Dependency-free smoke test for Mediavine report contracts.
 *
 * Run with: php tests/mediavine-dimensional-smoke.php
 *
 * @package DataMachineBusiness\Tests
 */

namespace DataMachine\Cli {
	class BaseCommand {
	}
}

namespace DataMachine\Core {
	class HttpClient {
		public static array $batches = array();
		public static array $requests = array();

		public static function post( string $url, array $options ): array {
			$request          = json_decode( $options['body'], true )['variables']['data'];
			self::$requests[] = $request;
			$pages            = self::$batches[ $request['page'] ] ?? array();

			return array(
				'success' => true,
				'data'    => \wp_json_encode(
					array(
						'data' => array(
							'pagesSummary' => array(
								'meta'  => array( 'totalCount' => 1001 ),
								'pages' => $pages,
							),
						),
					)
				),
			);
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ );

	class WP_Error {
		public function __construct( private string $code, private string $message ) {
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}
	}

	class WP_CLI {
	}

	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}

	function get_site_option( $option, $default ) {
		return array( 'email' => 'fixture@example.com', 'password' => 'fixture', 'site_id' => '42' );
	}

	function get_transient( $name ) {
		return 'fixture-token';
	}

	function sanitize_text_field( $value ) {
		return trim( $value );
	}

	function wp_json_encode( $value, int $flags = 0 ) {
		return json_encode( $value, $flags );
	}

	require_once dirname( __DIR__ ) . '/inc/Abilities/Analytics/MediavineReportsAbilities.php';
	require_once dirname( __DIR__ ) . '/inc/Cli/MediavineCommand.php';
	require_once dirname( __DIR__ ) . '/inc/Cli/CommandRegistry.php';

	use DataMachine\Core\HttpClient;
	use DataMachineBusiness\Abilities\Analytics\MediavineReportsAbilities;
	use DataMachineBusiness\Cli\MediavineCommand;
	use DataMachineBusiness\Cli\CommandRegistry;

	$fixtures = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/mediavine-dimensional-reports.json' ), true );
	$failures = array();
	$passes   = 0;

	$assert = static function ( bool $condition, string $label ) use ( &$failures, &$passes ): void {
		if ( $condition ) {
			$passes++;
			return;
		}
		$failures[] = $label;
	};

	$expected_contracts = array(
		'devices'   => array( 'DevicesMetricsSummaryQuery', 'GetDevicesMetricsSummaryInput!', 'devicesMetricsSummary' ),
		'countries' => array( 'CountriesReportQuery', 'GetCountriesReportInput!', 'countriesReport' ),
		'sources'   => array( 'SourceReportsQuery', 'GetSourceReportsInput!', 'sourceReports' ),
		'ad_units'  => array( 'AdunitsMetricsQuery', 'GetAdunitsMetricsInput!', 'adunitsMetrics' ),
	);

	foreach ( $expected_contracts as $action => $expected ) {
		$body   = MediavineReportsAbilities::buildDimensionalRequestBody( $action, 'relay-id', '2026-07-10', '2026-07-16' );
		$parsed = MediavineReportsAbilities::parseDimensionalPayload( $action, $fixtures[ $action ], '2026-07' );
		$assert( $expected[0] === $body['operationName'], $action . ' operation name' );
		$assert( str_contains( $body['query'], $expected[1] ), $action . ' input type' );
		$assert( str_contains( $body['query'], $expected[2] ), $action . ' root operation' );
		$assert( ! is_wp_error( $parsed ) && 2 === count( $parsed['rows'] ), $action . ' parses two fixture rows' );
		$assert( 2 === $parsed['meta']['totalCount'], $action . ' typed row count' );
	}

	$ad_units = MediavineReportsAbilities::parseDimensionalPayload( 'ad_units', $fixtures['ad_units'], '2026-07' );
	$assert( 'parent' === $ad_units['rows'][0]['grain'] && null === $ad_units['rows'][0]['deviceType'], 'parent ad-unit grain' );
	$assert( 'child' === $ad_units['rows'][1]['grain'] && 'Mobile' === $ad_units['rows'][1]['deviceType'], 'child ad-unit device grain' );
	$impossible = MediavineReportsAbilities::parseDimensionalPayload( 'devices', $fixtures['devices_impossible'], '2026-07' );
	$diagnosed  = MediavineReportsAbilities::buildDimensionalResult( 'devices', 'site', 'relay-id', '2026-04-17', '2026-07-16', '2026-07', $impossible );
	$assert( $impossible['rows'] === $diagnosed['results'], 'integrity diagnostics preserve raw normalized rows' );
	$assert( 'warning' === $diagnosed['diagnostics']['status'] && 2 === $diagnosed['diagnostics']['warning_count'], 'impossible device counts produce two warnings' );
	$assert( 'other' === $diagnosed['diagnostics']['warnings'][0]['row']['value'], 'warning identifies anomalous device bucket' );
	$assert( 'unknown_upstream' === $diagnosed['diagnostics']['warnings'][0]['source_semantics'], 'warning marks upstream semantics unknown' );
	$assert( 0 === MediavineReportsAbilities::diagnoseDimensionalIntegrity( 'countries', array( array( 'country' => 'Unknown', 'pageviews' => 0, 'sessions' => 0, 'monetizablePageviews' => 0, 'monetizableSessions' => 0 ) ) )['warning_count'], 'valid zero and unknown bucket is not warned' );
	$warning_messages = MediavineCommand::integrityWarningMessages( $diagnosed );
	$assert( 2 === count( $warning_messages ) && str_contains( $warning_messages[0], 'label=other' ), 'CLI renders visible integrity warnings' );

	$envelope = array( 'success' => true, 'action' => 'devices', 'results' => $diagnosed['results'], 'diagnostics' => $diagnosed['diagnostics'], 'provenance' => array( 'source' => array( 'operation' => 'DevicesMetricsSummaryQuery' ) ) );
	$assert( $envelope === json_decode( MediavineCommand::jsonOutput( $envelope ), true ), 'CLI JSON preserves envelope' );
	$assert( MediavineCommand::tableFields( 'devices' ) === array_keys( MediavineCommand::tabularRows( $envelope )[0] ), 'CLI table/CSV fields are stable' );
	$assert( MediavineCommand::class === CommandRegistry::map()['datamachine analytics mediavine'], 'CLI command is registered' );
	foreach ( array( 'password', 'Bearer ', 'accessToken', 'refreshToken', 'userId' ) as $secret_key ) {
		$assert( ! str_contains( (string) wp_json_encode( $fixtures ), $secret_key ), 'fixtures omit ' . $secret_key );
	}

	$period              = array( 'start_date' => '2026-11-01', 'end_date' => '2026-11-30', 'period' => '2026-11' );
	$first_batch         = array_map( static fn( int $i ): array => array( 'path' => '/post-' . $i, 'pageRevenue' => 0 ), range( 1, 1000 ) );
	HttpClient::$batches = array( 1 => $first_batch, 2 => array( array( 'path' => '/long-tail', 'pageRevenue' => 2.75 ) ) );
	$pages               = MediavineReportsAbilities::fetch( array( 'action' => 'pages' ) + $period );
	$assert( array( 1, 2 ) === array_column( HttpClient::$requests, 'page' ), 'pages requests both numbered batches' );
	$assert( array( 1000, 1000 ) === array_column( HttpClient::$requests, 'perPage' ), 'requests stay within the upstream page cap' );
	$assert( 1001 === ( $pages['results_count'] ?? null ) && 1001 === $pages['provenance']['period']['row_count'], 'all reported rows are returned' );
	$assert( 2.75 === ( $pages['results'][1000]['revenue'] ?? null ), 'revenue-bearing tail row survives pagination' );

	HttpClient::$batches = array( 1 => $first_batch, 2 => array( $first_batch[0] ) );
	$repeated            = MediavineReportsAbilities::fetch( array( 'action' => 'pages' ) + $period );
	$assert( is_wp_error( $repeated ) && 'mediavine_pages_incomplete' === $repeated->get_error_code(), 'duplicate path cannot satisfy totalCount' );

	HttpClient::$batches = array( 1 => $first_batch );
	$backfill            = MediavineReportsAbilities::fetch( array( 'action' => 'backfill', 'store' => true, 'periods' => array( $period ) ) );
	$assert( 0 === ( $backfill['results_count'] ?? null ) && str_contains( $backfill['periods'][0]['error'] ?? '', '1000 of 1001' ), 'short backfill reports a period error with counts and returns no partial rows' );
	$assert( array() === ( $backfill['ledger']['periods'] ?? null ), 'short backfill never sends a partial period to the ledger' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, "Mediavine dimensional smoke failed:\n - " . implode( "\n - ", $failures ) . "\n" );
		exit( 1 );
	}

	echo "Mediavine dimensional smoke: {$passes} assertions passed.\n";
}
