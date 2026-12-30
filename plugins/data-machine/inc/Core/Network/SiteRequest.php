<?php
/**
 * Does a piece of work on another site of the network, with that site's own plugins loaded.
 *
 * switch_to_blog() only changes which tables WordPress reads. It doesn't load what the other site
 * has active, such as a plugin's handlers and post types. This starts a request there instead.
 *
 * The sites of a network can belong to different people, so this is off until a network
 * administrator turns it on. Even then, whoever asks has to be able to manage automations on the
 * other site, and so does the owner of an agent that asks for them.
 *
 * The request carries only a random, single-use token. What to do, and as whom, waits in a site
 * transient, which nobody can write without already running code on the network.
 *
 * @package DataMachine\Core\Network
 */

namespace DataMachine\Core\Network;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;

defined( 'ABSPATH' ) || exit;

final class SiteRequest {

	/** Network option a network administrator sets. */
	private const OPTION = 'datamachine_sites_work_together';

	private const ROUTE   = 'site-request';
	private const KEY     = 'datamachine_site_request_';
	private const EXPIRES = 60;
	private const TIMEOUT = 30;

	/** @var array<string,callable(array<string,mixed>):mixed> */
	private static array $operations = array();

	/** Whether the sites of this network may work on each other. */
	public static function enabled(): bool {
		/**
		 * Filters whether the sites of this network work together: whether someone who manages
		 * several of them can see and change the automations of each from any of them.
		 *
		 * @param bool $enabled What the network administrator set. Off by default.
		 */
		return is_multisite() && true === apply_filters( 'datamachine_sites_work_together', (bool) get_site_option( self::OPTION, false ) );
	}

	public static function register(): void {
		if ( self::enabled() ) {
			add_action( 'rest_api_init', array( self::class, 'register_route' ) );
		}
	}

	/**
	 * Name something other sites of the network may ask this one to do.
	 *
	 * @param string   $name     Operation name.
	 * @param callable $callback Receives the input, with the person set as the current user. It checks what they may do.
	 */
	public static function allow( string $name, callable $callback ): void {
		self::$operations[ $name ] = $callback;
	}

	/**
	 * Do it on another site, as the current user. An agent also needs its owner's permission there.
	 *
	 * @param int    $blog_id   Site.
	 * @param string $operation A name given to allow().
	 * @param array  $input     Its input.
	 * @return mixed What the operation returned, or a WP_Error.
	 */
	public static function run( int $blog_id, string $operation, array $input ): mixed {
		if ( ! self::enabled() ) {
			return new \WP_Error( 'sites_are_separate', 'The sites of this network do not work together.', array( 'status' => 403 ) );
		}
		$agent = PermissionHelper::get_acting_agent_id();
		$token = wp_generate_password( 64, false );
		set_site_transient(
			self::KEY . $token,
			array(
				'blog_id'   => $blog_id,
				'user_id'   => get_current_user_id(),
				'owner_id'  => $agent ? (int) ( ( new Agents() )->get_agent( $agent )['owner_id'] ?? 0 ) : null,
				'operation' => $operation,
				'input'     => $input,
			),
			self::EXPIRES
		);
		$response = wp_remote_post(
			get_rest_url( $blog_id, 'datamachine/v1/' . self::ROUTE ),
			array(
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				// It goes out by the site's public name, so it has to be that site that answers.
				'sslverify'   => 'local' !== wp_get_environment_type(),
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => (string) wp_json_encode( array( 'token' => $token ) ),
			)
		);
		delete_site_transient( self::KEY . $token );

		$body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		if ( is_array( $body ) && isset( $body['error']['code'], $body['error']['message'] ) ) {
			return new \WP_Error( (string) $body['error']['code'], (string) $body['error']['message'] );
		}
		if ( ! is_array( $body ) || ! array_key_exists( 'result', $body ) ) {
			return new \WP_Error( 'site_request_failed', 'The other site did not answer. Data Machine may not be active there.', array( 'status' => 502 ) );
		}
		return $body['result'];
	}

	public static function register_route(): void {
		register_rest_route(
			'datamachine/v1',
			'/' . self::ROUTE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'handle' ),
				// The token is the permission, and handle() uses it up.
				'permission_callback' => '__return_true',
				'show_in_index'       => false,
				'args'                => array(
					'token' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[A-Za-z0-9]{64}$',
					),
				),
			)
		);
	}

	public static function handle( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$key  = self::KEY . $request['token'];
		$work = get_site_transient( $key );
		// Only whoever deletes it may do it, so a token works once.
		if ( ! is_array( $work ) || get_current_blog_id() !== $work['blog_id'] || ! delete_site_transient( $key ) ) {
			return new \WP_Error( 'rest_forbidden', 'This request is not valid.', array( 'status' => 403 ) );
		}

		$operation = self::$operations[ $work['operation'] ] ?? null;
		$previous  = get_current_user_id();
		wp_set_current_user( $work['user_id'] );
		try {
			$allowed = PermissionHelper::can_manage() && ( null === $work['owner_id'] || PermissionHelper::user_can_manage( $work['owner_id'] ) );
			if ( ! $allowed ) {
				$result = new \WP_Error( 'forbidden', 'You may not manage automations on that site.' );
			} else {
				$result = $operation ? $operation( $work['input'] ) : new \WP_Error( 'unknown_operation', 'The other site cannot do this. Its Data Machine may be older.' );
			}
		} finally {
			wp_set_current_user( $previous );
		}
		return new \WP_REST_Response(
			is_wp_error( $result )
				? array(
					'error' => array(
						'code'    => $result->get_error_code(),
						'message' => $result->get_error_message(),
					),
				)
				: array( 'result' => $result )
		);
	}

	/**
	 * The other sites of the network that whoever asks may work on, as people name them.
	 *
	 * @return array<int,array{site:string,name:string}> By blog ID.
	 */
	public static function sites(): array {
		// A network this large isn't one team's, and asking about each site would take too long.
		if ( ! self::enabled() || wp_is_large_network() ) {
			return array();
		}
		$sites = array();
		foreach ( get_sites(
			array(
				'number'       => 0,
				'archived'     => 0,
				'deleted'      => 0,
				'spam'         => 0,
				'site__not_in' => array( get_current_blog_id() ),
			)
		) as $site ) {
			$blog_id = (int) $site->blog_id;
			switch_to_blog( $blog_id );
			try {
				if ( PermissionHelper::can_manage() ) {
					$sites[ $blog_id ] = array(
						'site' => self::address( home_url() ),
						'name' => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
					);
				}
			} finally {
				restore_current_blog();
			}
		}
		return $sites;
	}

	/** The blog ID of an address, however it is written. 0 when there is none, or whoever asks may not work on it. */
	public static function find( string $address ): int {
		$address = self::address( $address );
		if ( self::address( home_url() ) === $address ) {
			return get_current_blog_id();
		}
		foreach ( self::sites() as $blog_id => $site ) {
			if ( $address === $site['site'] ) {
				return $blog_id;
			}
		}
		return 0;
	}

	/** An address as people write it: no scheme, no slash at the end. */
	public static function address( string $url ): string {
		return strtolower( untrailingslashit( (string) preg_replace( '#^https?://#i', '', trim( $url ) ) ) );
	}
}
