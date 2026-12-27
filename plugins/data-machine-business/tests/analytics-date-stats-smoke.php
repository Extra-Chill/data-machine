<?php
/**
 * Regression coverage for daily analytics limits and CLI warnings (#3722).
 *
 * Run with: php tests/analytics-date-stats-smoke.php
 *
 * @package DataMachineBusiness\Tests
 */

namespace DataMachine\Core {
	class HttpClient {
		public static array $request = array();
		public static array $rows    = array();

		public static function post( string $url, array $options ): array {
			self::$request = json_decode( $options['body'], true, 512, JSON_THROW_ON_ERROR );
			if ( str_ends_with( $url, ':runReport' ) ) {
				$data = array(
					'dimensionHeaders' => self::$request['dimensions'],
					'metricHeaders'    => array( array( 'name' => 'sessions' ) ),
					'rowCount'         => count( self::$rows ),
					'rows'             => array_slice( self::$rows, 0, self::$request['limit'] ),
				);
			} else {
				// Return a shuffled page to exercise local ordering independently of Google.
				$data = array( 'rows' => array_reverse( array_slice( self::$rows, 0, self::$request['rowLimit'] ) ) );
			}

			return array( 'success' => true, 'data' => wp_json_encode( $data ) );
		}
	}
}

namespace DataMachineBusiness\OAuth\Providers {
	class GoogleServiceAccountAuth {
		public function get_access_token( string $scope ): string {
			return 'mock-token';
		}
	}
}

namespace DataMachine\Cli {
	abstract class BaseCommand {}
}

namespace {
	use DataMachine\Core\HttpClient;
	use DataMachineBusiness\Abilities\Analytics\DailyReportWindow;
	use DataMachineBusiness\Abilities\Analytics\GoogleAnalyticsAbilities;
	use DataMachineBusiness\Abilities\Analytics\GoogleSearchConsoleAbilities;
	use DataMachineBusiness\Cli\GoogleAnalyticsCommand;
	use DataMachineBusiness\Cli\GoogleSearchConsoleCommand;

	define( 'ABSPATH', dirname( __DIR__ ) . '/' );

	class WP_CLI {
		public static array $warnings = array();
		public static string $stdout  = '';

		public static function line( string $line ): void {
			self::$stdout .= $line . "\n";
		}

		public static function warning( string $warning ): void {
			self::$warnings[] = $warning;
		}

		public static function error( string $error ): void {
			throw new RuntimeException( $error );
		}
	}

	function wp_get_ability( string $slug ): object {
		return new class( $slug ) {
			public function __construct( private string $slug ) {}

			public function execute( array $input ): array {
				return match ( $this->slug ) {
					'datamachine/google-analytics'       => GoogleAnalyticsAbilities::fetchStats( $input ),
					'datamachine/google-search-console' => GoogleSearchConsoleAbilities::fetchStats( $input ),
				};
			}
		};
	}

	function get_site_option( string $option, array $default ): array {
		return match ( $option ) {
			GoogleAnalyticsAbilities::CONFIG_OPTION      => array( 'property_id' => '123' ),
			GoogleSearchConsoleAbilities::CONFIG_OPTION => array( 'site_url' => 'sc-domain:example.com' ),
			default => $default,
		};
	}

	function home_url(): string {
		return 'https://example.com';
	}

	function wp_parse_url( string $url, int $component = -1 ): mixed {
		return parse_url( $url, $component );
	}

	function is_wp_error( mixed $value ): bool {
		return $value instanceof WP_Error;
	}

	function sanitize_text_field( string $value ): string {
		return trim( $value );
	}

	function wp_json_encode( mixed $value, int $flags = 0 ): string {
		return json_encode( $value, $flags | JSON_THROW_ON_ERROR );
	}

	function wp_list_pluck( array $items, string $field ): array {
		return array_column( $items, $field );
	}

	require_once ABSPATH . 'inc/Abilities/Analytics/DailyReportWindow.php';
	require_once ABSPATH . 'inc/Abilities/Analytics/GoogleAnalyticsAbilities.php';
	require_once ABSPATH . 'inc/Abilities/Analytics/GoogleSearchConsoleAbilities.php';
	require_once ABSPATH . 'inc/Cli/GoogleAnalyticsCommand.php';
	require_once ABSPATH . 'inc/Cli/GoogleSearchConsoleCommand.php';

	function check( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}

	function run_command( object $command, array $flags, string $action = 'date_stats' ): array {
		WP_CLI::$warnings = array();
		WP_CLI::$stdout   = '';
		$command( array( $action ), $flags + array( 'format' => 'json' ) );
		return json_decode( WP_CLI::$stdout, true, 512, JSON_THROW_ON_ERROR );
	}

	$start = new DateTimeImmutable( '2026-11-11' );
	$dates = array();
	for ( $i = 0; $i <= DailyReportWindow::DEFAULT_MAX_ROWS; ++$i ) {
		$dates[] = $start->modify( "+{$i} days" )->format( 'Y-m-d' );
	}
	$window = array( 'start-date' => $dates[0], 'end-date' => $dates[27] );
	$wide   = array( 'start-date' => $dates[0], 'end-date' => end( $dates ) );

	foreach ( array( 'GA' => new GoogleAnalyticsCommand(), 'GSC' => new GoogleSearchConsoleCommand() ) as $provider => $command ) {
		$is_ga = 'GA' === $provider;
		$rows  = array_map(
			static fn( string $date ): array => $is_ga
				? array( 'dimensionValues' => array( array( 'value' => str_replace( '-', '', $date ) ) ), 'metricValues' => array( array( 'value' => '10' ) ) )
				: array( 'keys' => array( $date ), 'clicks' => 10 ),
			$dates
		);
		$get_date = static fn( array $row ): string => $is_ga ? $row['date'] : $row['keys'][0];

		HttpClient::$rows = array( $rows[0] );
		$result           = run_command( $command, array( 'start-date' => $dates[0], 'end-date' => $dates[0] ) );
		check( 1 === HttpClient::$request[ $is_ga ? 'limit' : 'rowLimit' ] && 1 === $result['results_count'] && ! WP_CLI::$warnings, "{$provider}: include a single-day window without warning." );

		HttpClient::$rows = array_slice( $rows, 0, 28 );
		$result           = run_command( $command, $window );
		$expected_dates   = array_slice( $dates, 0, 28 );
		if ( $is_ga ) {
			$expected_dates = str_replace( '-', '', $expected_dates );
			check( 'date' === HttpClient::$request['orderBys'][0]['dimension']['dimensionName'] && false === HttpClient::$request['orderBys'][0]['desc'], 'GA must request date-ascending ordering before applying the limit.' );
		}
		check( 28 === HttpClient::$request[ $is_ga ? 'limit' : 'rowLimit' ], "{$provider}: request the entire inclusive window by default." );
		check( $expected_dates === array_map( $get_date, $result['results'] ), "{$provider}: return all 28 dates oldest first." );
		check( false === $result['pagination']['truncated'] && ! WP_CLI::$warnings, "{$provider}: no truncation warning on a full series." );

		$result = run_command( $command, $window + array( 'limit' => 2 ) );
		check( array_slice( $expected_dates, 0, 2 ) === array_map( $get_date, $result['results'] ), "{$provider}: respect an explicit limit and keep earliest dates." );
		check( true === $result['pagination']['truncated'] && str_contains( WP_CLI::$warnings[0] ?? '', 'truncated' ), "{$provider}: flag and warn about an explicit low limit." );

		HttpClient::$rows = array( $rows[0], $rows[3] );
		$result           = run_command( $command, $window + array( 'limit' => 2 ) );
		check( 2 === $result['results_count'] && false === $result['pagination']['truncated'] && ! WP_CLI::$warnings, "{$provider}: missing days are not necessarily truncation, even at the requested limit." );

		HttpClient::$rows = $rows;
		$result           = run_command( $command, $wide );
		check( DailyReportWindow::DEFAULT_MAX_ROWS === $result['results_count'], "{$provider}: cap the default on large windows." );
		check( true === $result['pagination']['truncated'] && str_contains( WP_CLI::$warnings[0] ?? '', 'truncated' ), "{$provider}: flag and warn about the default cap truncating rows." );
	}

	// GA must warn for legacy reports other than date_stats, too.
	HttpClient::$rows = array_map(
		static fn( int $i ): array => array( 'dimensionValues' => array( array( 'value' => "event_{$i}" ) ), 'metricValues' => array( array( 'value' => '10' ) ) ),
		range( 1, 26 )
	);
	$result           = run_command( new GoogleAnalyticsCommand(), $window, 'top_events' );
	check( 25 === HttpClient::$request['limit'] && true === $result['pagination']['truncated'] && str_contains( WP_CLI::$warnings[0] ?? '', 'truncated' ), 'GA legacy reports retain the default of 25 and disclose truncation.' );

	echo "Analytics date_stats smoke passed for GA and GSC.\n";
}
