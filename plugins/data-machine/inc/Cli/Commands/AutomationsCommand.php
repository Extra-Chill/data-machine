<?php
/**
 * WP-CLI Automations Command
 *
 * Thin adapter over the datamachine/list-automations ability: finds automations by what they do and
 * where, on every site of a network that works together.
 *
 * @package DataMachine\Cli\Commands
 */

namespace DataMachine\Cli\Commands;

use WP_CLI;
use DataMachine\Cli\AbilityRunner;
use DataMachine\Cli\BaseCommand;
use DataMachine\Core\Network\SiteRequest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AutomationsCommand extends BaseCommand {

	/**
	 * Find automations, on this site and on the others of a network that works together.
	 *
	 * Without options it counts them by site. With any, it lists those that match. Use
	 * `wp datamachine flows` with the site's --url to see all of one, or to change it.
	 *
	 * ## OPTIONS
	 *
	 * [--search=<text>]
	 * : Only those with this in their name, group, source, destination or web address.
	 *
	 * [--site=<address>]
	 * : Only those of one site, such as news.example.com.
	 *
	 * [--failed]
	 * : Only those whose last run failed. Paused ones are left out.
	 *
	 * [--all]
	 * : List every one.
	 *
	 * [--fields=<fields>]
	 * : Columns to show.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # How many each site has, and how many failed
	 *     wp datamachine automations
	 *
	 *     # Those about a subject, on any site
	 *     wp datamachine automations --search=reddit
	 *
	 *     # What needs a look
	 *     wp datamachine automations --failed
	 *
	 * @when after_wp_load
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		unset( $args );
		if ( SiteRequest::enabled() && 0 === get_current_user_id() ) {
			WP_CLI::warning( 'Only this site is included. Add --user=<login> to include the other sites that user manages.' );
		}
		$listed = AbilityRunner::execute( 'datamachine/list-automations' );
		if ( is_wp_error( $listed ) ) {
			WP_CLI::error( $listed->get_error_message() );
			return;
		}

		$wanted  = mb_strtolower( trim( (string) ( $assoc_args['search'] ?? '' ) ) );
		$site    = isset( $assoc_args['site'] ) ? SiteRequest::address( (string) $assoc_args['site'] ) : '';
		$counts  = array();
		$matches = array();
		foreach ( $listed['sites'] as $listing ) {
			if ( isset( $listing['error'] ) ) {
				WP_CLI::warning( "{$listing['site']}: {$listing['error']}" );
			}
			$rows     = array_map( static fn( array $automation ): array => self::row( $listing['site'], (array) $automation ), $listing['automations'] );
			$counts[] = array(
				'site'        => $listing['site'],
				'automations' => count( $rows ),
				'failed'      => count( array_filter( $rows, array( self::class, 'has_failed' ) ) ),
				'paused'      => count( array_filter( $rows, static fn( array $row ): bool => 'paused' === $row['status'] ) ),
			);
			foreach ( $rows as $row ) {
				if ( ( '' === $site || $site === $row['site'] )
					&& ( empty( $assoc_args['failed'] ) || self::has_failed( $row ) )
					&& ( '' === $wanted || str_contains( mb_strtolower( implode( ' ', array( $row['name'], $row['group'], $row['does'], $row['address'] ) ) ), $wanted ) ) ) {
					$matches[] = $row;
				}
			}
		}

		if ( '' === $wanted && '' === $site && empty( $assoc_args['failed'] ) && empty( $assoc_args['all'] ) ) {
			$this->format_items( $counts, array( 'site', 'automations', 'failed', 'paused' ), $assoc_args );
			return;
		}
		$this->format_items( $matches, array( 'site', 'id', 'name', 'does', 'schedule', 'status', 'last_run', 'next_run' ), $assoc_args, 'id' );
	}

	private static function has_failed( array $row ): bool {
		return str_starts_with( $row['status'], 'failed' );
	}

	/** One automation in the words of a person. Times are UTC. */
	private static function row( string $site, array $automation ): array {
		$work        = (array) ( $automation['work'] ?? array() );
		$destination = (array) ( $automation['destination'] ?? array() );
		$to          = ( $destination['post_type'] ?? '' ) !== '' ? $destination['post_type'] . ( isset( $destination['post_status'] ) ? " ({$destination['post_status']})" : '' ) : ( $destination['name'] ?? '' );
		if ( '' === $to && 'message' === ( $work['type'] ?? '' ) ) {
			$to = 'message to ' . ( $work['agent'] ?? $work['connector'] ?? 'an agent' );
		}
		return array(
			'site'     => $site,
			'id'       => $automation['flow_id'],
			'name'     => $automation['flow_name'],
			'group'    => $automation['group'],
			'does'     => implode( ' → ', array_filter( array( $automation['source']['name'] ?? '', $to ) ) ),
			'address'  => $automation['source']['url'] ?? '',
			'schedule' => $automation['schedule'],
			'status'   => $automation['enabled'] ? (string) ( $automation['last_run_status'] ?? 'never ran' ) : 'paused',
			'last_run' => (string) $automation['last_run'],
			'next_run' => (string) $automation['next_run'],
		);
	}
}
