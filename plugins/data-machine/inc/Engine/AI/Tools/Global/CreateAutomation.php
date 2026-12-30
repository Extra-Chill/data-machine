<?php
/**
 * Lets an agent offer to do something on a schedule, or once at a later time.
 *
 * Each run can start by reading what is new somewhere. Then either the agent is asked something in
 * the conversation it was set up in, or AI writes something that goes to a destination, such as a
 * post, without a message. The agent only proposes it. Someone in the conversation who may manage
 * flows approves it, and then it's a flow that runs as that person.
 *
 * @package DataMachine\Engine\AI\Tools\Global
 */

namespace DataMachine\Engine\AI\Tools\Global;

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use DataMachine\Abilities\AgentToolAbilities;
use DataMachine\Abilities\AuthAbilities;
use DataMachine\Abilities\HandlerAbilities;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Network\SiteRequest;
use DataMachine\Engine\AI\Actions\PendingActionHandler;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use DataMachine\Engine\AI\Tools\AutomationToolPolicy;
use DataMachine\Engine\AI\Tools\BaseTool;
use DataMachine\Engine\Scheduling\FlowRoutines;

defined( 'ABSPATH' ) || exit;

class CreateAutomation extends BaseTool {

	private const TOOL    = 'create_automation';
	private const OPTIONS = 'list_automation_options';

	/** New items one message holds when the agent doesn't say. */
	private const ITEMS_PER_MESSAGE = 20;

	/** Choices of one setting shown at once. A site can have thousands of tags. */
	private const CHOICES_SHOWN = 40;

	public function __construct() {
		foreach ( array( self::TOOL => 'definition', self::OPTIONS => 'optionsDefinition' ) as $tool => $definition ) {
			$this->registerTool( $tool, array( self::class, $definition ), array( AgentToolAbilities::MODE_RUNTIME ), array( 'access_level' => 'public' ) );
		}
		SiteRequest::allow( self::OPTIONS, array( self::class, 'options' ) );
		SiteRequest::allow( self::TOOL . '/propose', array( self::class, 'propose' ) );
		SiteRequest::allow( self::TOOL . '/add', static fn( array $request ): array|\WP_Error => self::add( $request['input'], $request['agent_id'], '' ) );
		add_filter(
			'wp_agent_pending_action_handlers',
			static fn( array $handlers ): array => $handlers + array(
				self::TOOL => new PendingActionHandler( array( self::class, 'create' ), array( AutomationToolPolicy::class, 'canResolve' ) ),
			)
		);
	}

	public static function definition(): array {
		$place = static fn( string $description ): array => array(
			'type'        => 'object',
			'description' => $description,
			'properties'  => array(
				'type'     => self::text( 'Required. A type from ' . self::OPTIONS . '.' ),
				'settings' => array(
					'type'        => 'object',
					'description' => 'Values for its settings, by their keys.',
				),
			),
		);
		return array(
			'class'       => self::class,
			'method'      => 'handle_tool_call',
			'label'       => 'Create an Automation',
			'description' => 'Propose an automation: something done again and again on a schedule, or once at a later time. Without a destination, each run asks you the instruction in this conversation, where you answer. With one, AI follows the instruction and the result goes to the destination, such as a new post, with no message here. With a source, a run starts with what is new there, and does nothing when nothing is. Nothing is added until a person approves it.',
			'parameters'  => array(
				'type'       => 'object',
				'required'   => array( 'name', 'instruction', 'schedule' ),
				'properties' => array(
					'name'        => self::text( 'Short name people recognize the automation by.' ),
					'instruction' => self::text( 'What to do each time, complete enough to act on without the rest of this conversation.' ),
					'schedule'    => self::text( sprintf( 'When it runs: a five-field cron expression in the time zone of the site it runs on (here: %s), such as "0 9 * * 1" for every Monday at 9:00. For a single run, a date and time there instead: "2027-01-04 09:00".', wp_timezone_string() ) ),
					'source'      => $place( 'What to read first.' ),
					'destination' => $place( 'Where the result goes. Posts are saved as drafts unless the post_status setting says otherwise.' ),
				) + self::siteParameter( 'It needs a destination there.' ),
			),
			'runtime'     => array( 'duplicate_policy' => 'repeatable' ),
		);
	}

	public static function optionsDefinition(): array {
		return array(
			'class'       => self::class,
			'method'      => 'list_options',
			'label'       => 'List Automation Options',
			'description' => 'List what an automation on this site can read from and send its results to. With a type, list that one\'s settings instead.',
			'parameters'  => array(
				'type'       => 'object',
				'properties' => array(
					'type'   => self::text( 'A source or destination type.' ),
					'search' => self::text( 'With a type: only show choices of its settings whose name contains this.' ),
				) + self::siteParameter( 'Sites can offer different types and settings.' ),
			),
			'annotations' => array( 'readonly' => true ),
		);
	}

	/** On a network, the site to work on. */
	private static function siteParameter( string $note ): array {
		return is_multisite()
			? array( 'site' => self::text( 'Another site of this network, by its address, such as "news.example.com". Leave out for this one. ' . $note ) )
			: array();
	}

	private static function text( string $description ): array {
		return array(
			'type'        => 'string',
			'description' => $description,
		);
	}

	/**
	 * Ask for approval, in the conversation the agent is answering.
	 *
	 * @param array $parameters Tool parameters.
	 * @param array $tool_def   Tool definition.
	 * @return array Approval request, or an error.
	 */
	public function handle_tool_call( array $parameters, array $tool_def = array() ): array {
		unset( $tool_def );
		if ( '' === WP_Agent_Ability_Dispatcher::current_session_id() ) {
			return $this->buildErrorResponse( 'This works only while you answer a message in one of this site\'s conversations. Nothing was added.', self::TOOL );
		}
		$proposal = self::onSite( $parameters, self::TOOL . '/propose', array( self::class, 'propose' ) );
		if ( is_wp_error( $proposal ) ) {
			return $this->buildErrorResponse( $proposal->get_error_message(), self::TOOL );
		}

		$staged = PendingActionHelper::stage(
			array(
				'kind'        => self::TOOL,
				'summary'     => $proposal['summary'],
				'apply_input' => $proposal['input'],
				'agent_id'    => (int) PermissionHelper::get_acting_agent_id(),
			)
		);
		return empty( $staged['staged'] )
			? $this->buildErrorResponse( (string) ( $staged['error'] ?? 'The approval could not be requested.' ), self::TOOL )
			: $staged + array(
				'success'   => true,
				'tool_name' => self::TOOL,
			);
	}

	/**
	 * Do something here, or on the site the parameters name.
	 *
	 * @param array                                $parameters Tool parameters.
	 * @param string                               $operation  Its name on another site.
	 * @param callable(array):(array|\WP_Error) $here       The same on this one.
	 */
	private static function onSite( array $parameters, string $operation, callable $here ): array|\WP_Error {
		$site    = is_string( $parameters['site'] ?? null ) ? trim( $parameters['site'] ) : '';
		$blog_id = '' === $site ? get_current_blog_id() : SiteRequest::find( $site );
		if ( 0 === $blog_id ) {
			return new \WP_Error( 'site_not_found', "This network has no site \"{$site}\". " . self::OPTIONS . ' lists its sites.' );
		}
		if ( get_current_blog_id() === $blog_id ) {
			unset( $parameters['site'] );
			return $here( $parameters );
		}
		$result = SiteRequest::run( $blog_id, $operation, $parameters );
		return is_array( $result ) || is_wp_error( $result ) ? $result : new \WP_Error( 'site_request_failed', 'The other site gave no usable answer.' );
	}

	/**
	 * Check an automation for the site this runs on, whose time zone, settings and names it uses.
	 *
	 * @param array $parameters Tool parameters. A `site` means the conversation is on another one.
	 * @return array{input:array,summary:string}|\WP_Error What would be added, with every setting.
	 */
	public static function propose( array $parameters ): array|\WP_Error {
		$error = static fn( string $message ): \WP_Error => new \WP_Error( 'invalid_automation', $message );
		$input = array();
		foreach ( array( 'name', 'instruction', 'schedule' ) as $field ) {
			$input[ $field ] = is_string( $parameters[ $field ] ?? null ) ? trim( $parameters[ $field ] ) : '';
			if ( '' === $input[ $field ] ) {
				return $error( "The {$field} is missing." );
			}
		}
		if ( isset( $parameters['site'] ) ) {
			if ( ! PermissionHelper::can_manage() ) {
				return $error( 'Your owner may not manage automations on that site.' );
			}
			if ( empty( $parameters['destination'] ) ) {
				return $error( 'An automation on another site needs a destination there, because you answer only in this conversation.' );
			}
			$input['site'] = home_url();
		}
		$once = self::once( $input['schedule'] );
		if ( null !== $once && $once <= time() ) {
			return $error( sprintf( 'That time has passed. It is now %s.', wp_date( 'Y-m-d H:i' ) ) );
		}
		$first  = $once ?? FlowRoutines::next_cron_run( $input['schedule'], time() );
		$second = null === $first || null !== $once ? null : FlowRoutines::next_cron_run( $input['schedule'], $first );
		if ( null === $once && null === $second ) {
			return $error( 'The schedule is neither a cron expression that repeats nor a date and time such as "2027-01-04 09:00".' );
		}

		$chosen = array();
		foreach ( array( 'source', 'destination' ) as $role ) {
			if ( empty( $parameters[ $role ] ) ) {
				continue;
			}
			$place = is_array( $parameters[ $role ] ) ? $parameters[ $role ] : array();
			$type  = is_string( $place['type'] ?? null ) ? $place['type'] : '';
			$given = is_array( $place['settings'] ?? null ) ? $place['settings'] : array();
			if ( 'destination' === $role ) {
				// The site's own default can be to publish, which nobody here chose.
				$given += array_intersect_key( array( 'post_status' => 'draft' ), self::fields( $type ) );
			} elseif ( empty( $parameters['destination'] ) ) {
				$given += array_intersect_key( array( 'max_items' => self::ITEMS_PER_MESSAGE ), self::fields( $type ) );
			}
			$settings = self::settings( $role, $type, $given );
			if ( is_wp_error( $settings ) ) {
				return $settings;
			}
			$input[ $role ]  = array(
				'type'     => $type,
				'settings' => $settings,
			);
			$chosen[ $role ] = array_intersect_key( $settings, $given );
		}
		return array(
			'input'   => $input,
			'summary' => self::summary( $input, $chosen, $first, $second ),
		);
	}

	/**
	 * What an automation can read and where its results can go, or the settings of one of those.
	 *
	 * @param array $parameters Tool parameters.
	 * @param array $tool_def   Tool definition.
	 */
	public function list_options( array $parameters, array $tool_def = array() ): array {
		unset( $tool_def );
		$options = self::onSite( $parameters, self::OPTIONS, array( self::class, 'options' ) );
		return is_wp_error( $options )
			? $this->buildErrorResponse( $options->get_error_message(), self::OPTIONS )
			: array(
				'success'   => true,
				'tool_name' => self::OPTIONS,
			) + $options;
	}

	/**
	 * The options of the site this runs on.
	 *
	 * @param array $parameters Tool parameters. A `site` means it was asked from another one.
	 */
	public static function options( array $parameters ): array|\WP_Error {
		if ( isset( $parameters['site'] ) && ! PermissionHelper::can_manage() ) {
			return new \WP_Error( 'forbidden', 'Your owner may not manage automations on that site.' );
		}
		$type = is_string( $parameters['type'] ?? null ) ? trim( $parameters['type'] ) : '';
		if ( '' === $type ) {
			$listed = array();
			foreach ( array( 'source', 'destination' ) as $role ) {
				$listed[ $role . 's' ] = array();
				foreach ( self::places( $role ) as $slug => $handler ) {
					$listed[ $role . 's' ][] = array(
						'type'        => $slug,
						'name'        => (string) ( $handler['label'] ?? $slug ),
						'description' => (string) ( $handler['description'] ?? '' ),
					) + ( self::isConnected( $slug, $handler ) ? array() : array( 'needs' => 'An administrator has to connect an account in Data Machine first.' ) );
				}
			}
			// What other sites offer differs, so they're only named.
			$others = isset( $parameters['site'] ) ? array() : array_diff_key( SiteRequest::sites(), array( get_current_blog_id() => 1 ) );
			return $listed + ( $others ? array( 'other_sites' => array_values( $others ) ) : array() );
		}

		if ( ! isset( ( self::places( 'source' ) + self::places( 'destination' ) )[ $type ] ) ) {
			return new \WP_Error( 'not_found', "There is no source or destination \"{$type}\"." );
		}
		$search   = is_string( $parameters['search'] ?? null ) ? trim( $parameters['search'] ) : '';
		$settings = array();
		foreach ( self::fields( $type ) as $key => $field ) {
			$settings[ $key ] = array_filter(
				array(
					'name'        => (string) ( $field['label'] ?? $key ),
					'type'        => (string) ( $field['type'] ?? 'text' ),
					'description' => (string) ( $field['description'] ?? '' ),
					'required'    => ! empty( $field['required'] ),
				)
			);
			$choices          = self::choices( $field );
			if ( '' !== $search && count( $choices ) > self::CHOICES_SHOWN ) {
				$choices = array_filter( $choices, static fn( string $label ): bool => false !== mb_stripos( $label, $search ) );
			}
			if ( $choices ) {
				$settings[ $key ]['choices'] = (object) array_slice( $choices, 0, self::CHOICES_SHOWN, true );
			}
			if ( count( $choices ) > self::CHOICES_SHOWN ) {
				$settings[ $key ]['more'] = sprintf( '%d more. Use search to find one.', count( $choices ) - self::CHOICES_SHOWN );
			}
		}
		return array(
			'type'     => $type,
			'settings' => (object) $settings,
		);
	}

	/**
	 * Add the approved automation, on the site it was approved for.
	 *
	 * @param array $input Approved input, with every setting it runs with.
	 * @return array|\WP_Error
	 */
	public static function create( array $input, WP_Agent_Pending_Action $action ): array|\WP_Error {
		$agent_id = (int) substr( (string) $action->get_agent(), strlen( 'agent:' ) );
		if ( ! isset( $input['site'] ) ) {
			return self::add( $input, $agent_id, (string) $action->get_session_id() );
		}
		$blog_id = SiteRequest::find( $input['site'] );
		$added   = $blog_id ? SiteRequest::run(
			$blog_id,
			self::TOOL . '/add',
			array(
				'input'    => $input,
				'agent_id' => $agent_id,
			)
		) : null;
		return is_array( $added ) || is_wp_error( $added ) ? $added : new \WP_Error( 'site_not_found', 'The site is no longer in this network.', array( 'status' => 404 ) );
	}

	/** The time of a single run, on this site's clock, or null when the schedule isn't one. */
	private static function once( string $schedule ): ?int {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', str_replace( 'T', ' ', $schedule ), wp_timezone() );
		// PHP moves a day that doesn't exist to the next one.
		return $date && $date->format( 'Y-m-d H:i' ) === str_replace( 'T', ' ', $schedule ) ? $date->getTimestamp() : null;
	}

	/**
	 * Add an automation to the site this runs on, owned by the current user.
	 *
	 * @param array  $input      Approved input.
	 * @param int    $agent_id   Agent that proposed it.
	 * @param string $session_id Conversation it answers in, when it has no destination.
	 */
	private static function add( array $input, int $agent_id, string $session_id ): array|\WP_Error {
		if ( ! PermissionHelper::can_manage() ) {
			return new \WP_Error( 'forbidden', 'You may not manage automations on this site.', array( 'status' => 403 ) );
		}
		$once = self::once( $input['schedule'] );
		if ( null !== $once && $once <= time() ) {
			return new \WP_Error( 'time_passed', 'The time it was meant to run has passed. Ask for it again.', array( 'status' => 409 ) );
		}
		$agent = ( new Agents() )->get_agent( $agent_id );
		if ( ! $agent ) {
			return new \WP_Error( 'agent_not_found', 'The agent that proposed this is gone.', array( 'status' => 404 ) );
		}
		$steps = array();
		foreach ( array( 'source', 'destination' ) as $role ) {
			if ( ! isset( $input[ $role ] ) ) {
				continue;
			}
			$type    = $input[ $role ]['type'];
			$handler = self::places( $role )[ $type ] ?? null;
			if ( ! $handler ) {
				return new \WP_Error( 'handler_not_found', "The site no longer has the {$role} \"{$type}\".", array( 'status' => 404 ) );
			}
			$steps[ $role ] = array(
				'step_type'       => $handler['type'],
				'handler_slugs'   => array( $type ),
				'handler_configs' => array( $type => $input[ $role ]['settings'] ),
			);
		}
		$work = isset( $steps['destination'] )
			? array(
				'step_type'    => 'ai',
				'user_message' => $input['instruction'],
			)
			: array(
				'step_type'          => 'message',
				'flow_step_settings' => array(
					'message'    => $input['instruction'],
					'agent'      => $agent['agent_slug'],
					'session_id' => $session_id,
				),
			);

		$added = wp_get_ability( 'datamachine/create-pipeline' )->execute(
			array(
				'pipeline_name' => wp_slash( $input['name'] ),
				'agent_id'      => (int) $agent['agent_id'],
				'workflow'      => array( 'steps' => array_values( array_filter( array( $steps['source'] ?? null, $work, $steps['destination'] ?? null ) ) ) ),
				'flow_config'   => array(
					'flow_name'         => wp_slash( $input['name'] ),
					'scheduling_config' => null !== $once
						? array(
							'interval'  => 'one_time',
							'timestamp' => $once,
						)
						: array(
							'interval'        => 'cron',
							'cron_expression' => $input['schedule'],
						),
				),
			)
		);
		if ( is_wp_error( $added ) ) {
			return $added;
		}

		$flow_id = (int) ( $added['flow_id'] ?? 0 );
		if ( $flow_id <= 0 || ! ( new Flows() )->update_flow( $flow_id, array( 'user_id' => get_current_user_id() ) ) ) {
			wp_get_ability( 'datamachine/delete-pipeline' )->execute( array( 'pipeline_id' => (int) $added['pipeline_id'] ) );
			return new \WP_Error( 'create_automation_failed', 'The automation could not be added.', array( 'status' => 500 ) );
		}
		return array(
			'success'  => true,
			'flow_id'  => $flow_id,
			'next_run' => FlowRoutines::next_run( $flow_id ),
		);
	}

	/**
	 * Handlers that can be a source, or a destination.
	 *
	 * @return array<string,array<string,mixed>> Handler definitions by slug.
	 */
	private static function places( string $role ): array {
		$steps = apply_filters( 'datamachine_step_types', array() );
		return array_filter(
			( new HandlerAbilities() )->getAllHandlers(),
			static function ( $handler ) use ( $steps, $role ): bool {
				$step = is_array( $handler ) ? ( $steps[ $handler['type'] ?? '' ] ?? array() ) : array();
				return ! empty( $step['uses_handler'] ) && ( 'source' === $role ) === ! empty( $step['source_ingestion'] );
			}
		);
	}

	/** @return array<string,array<string,mixed>> Settings an agent may choose. Secrets stay with the site's administrators. */
	private static function fields( string $type ): array {
		return array_filter(
			( new HandlerAbilities() )->getConfigFields( $type ),
			static fn( $field ): bool => is_array( $field ) && ! in_array( $field['type'] ?? '', array( 'section', 'password' ), true )
		);
	}

	/** @return array<int|string,string> The values a setting takes, with what people call them. */
	private static function choices( array $field ): array {
		$choices = is_array( $field['options'] ?? null ) ? $field['options'] : array();
		unset( $choices['separator'] );
		return array_map( static fn( $label ): string => html_entity_decode( (string) $label ), array_filter( $choices, 'is_scalar' ) );
	}

	private static function isConnected( string $slug, array $handler ): bool {
		if ( empty( $handler['requires_auth'] ) ) {
			return true;
		}
		$account = ( new AuthAbilities() )->getProvider( $handler['auth_provider_key'] ?? $slug );
		return $account && method_exists( $account, 'is_authenticated' ) && $account->is_authenticated();
	}

	/**
	 * Every setting a source or destination runs with, or what is wrong with the ones given.
	 *
	 * @param array $given Settings by key.
	 */
	private static function settings( string $role, string $type, array $given ): array|\WP_Error {
		$error   = static fn( string $message ): \WP_Error => new \WP_Error( 'invalid_automation', $message . ' ' . self::OPTIONS . ' lists what is possible.' );
		$handler = self::places( $role )[ $type ] ?? null;
		if ( ! $handler ) {
			return $error( "There is no {$role} \"{$type}\"." );
		}
		if ( ! self::isConnected( $type, $handler ) ) {
			return $error( "The {$role} \"{$type}\" has no connected account. An administrator has to connect one first." );
		}
		$fields  = self::fields( $type );
		$unknown = array_diff_key( $given, $fields );
		if ( $unknown ) {
			return $error( "\"{$type}\" has no setting " . implode( ', ', array_keys( $unknown ) ) . '.' );
		}
		foreach ( $fields as $key => $field ) {
			$value = $given[ $key ] ?? '';
			if ( ! empty( $field['required'] ) && in_array( $value, array( '', array() ), true ) ) {
				return $error( "\"{$type}\" needs the setting {$key}." );
			}
			if ( 'select' === ( $field['type'] ?? '' ) && isset( $given[ $key ] ) && ( ! is_scalar( $value ) || ! isset( self::choices( $field )[ (string) $value ] ) ) ) {
				return $error( "The setting {$key} of \"{$type}\" doesn't take that value." );
			}
		}

		$abilities = new HandlerAbilities();
		$class     = $abilities->getSettingsClass( $type );
		if ( $class && method_exists( $class, 'sanitize' ) ) {
			try {
				$clean = $class->sanitize( $given );
			} catch ( \Exception $exception ) {
				return $error( $exception->getMessage() );
			}
			// It fills in what wasn't given, where the site's own defaults come first.
			$derived = method_exists( $class, 'derived_fields' ) ? array_flip( (array) call_user_func( array( $class, 'derived_fields' ) ) ) : array();
			$given   = array_intersect_key( $clean, $given + $derived );
		}
		return $abilities->applyDefaults( $type, $given );
	}

	/**
	 * Say what a person is asked to approve. The request itself holds every setting.
	 *
	 * @param array $input  What would be added.
	 * @param array $chosen The settings that were chosen rather than left as they are, by role.
	 */
	private static function summary( array $input, array $chosen, int $first, ?int $second ): string {
		// People can check dates, unlike a cron expression.
		$when  = static fn( int $time ): string => (string) wp_date( 'l, F j, Y \a\t g:i a', $time );
		$site  = isset( $input['site'] ) ? sprintf( ' to %1$s (%2$s)', html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ), (string) preg_replace( '#^https?://#', '', $input['site'] ) ) : '';
		$runs  = null === $second ? sprintf( 'once, on %s', $when( $first ) ) : sprintf( '%1$s, then %2$s, and so on', $when( $first ), $when( $second ) );
		$parts = array( sprintf( 'Add the automation “%1$s”%2$s. It runs %3$s.', $input['name'], $site, $runs ) );
		if ( isset( $input['source'] ) ) {
			$parts[] = 'It reads what is new from ' . self::describe( $input['source']['type'], $chosen['source'] ) . '.';
		}
		if ( isset( $input['destination'] ) ) {
			$parts[] = 'AI follows the instruction, and the result goes to ' . self::describe( $input['destination']['type'], array_diff_key( $chosen['destination'], array( 'post_status' => 1 ) ) ) . '.';
			$status  = $input['destination']['settings']['post_status'] ?? null;
			$parts[] = match ( $status ) {
				'draft', 'pending' => 'Someone has to publish each one: they are saved as ' . ( 'draft' === $status ? 'drafts.' : 'pending review.' ),
				'private'          => 'Each one is saved as private, without anyone reviewing it first.',
				default            => 'Each one goes out without anyone reviewing it first.',
			};
		}
		return implode( ' ', $parts );
	}

	/** A source or destination by name, with the settings that were chosen for it. */
	private static function describe( string $type, array $chosen ): string {
		$fields   = self::fields( $type );
		$settings = array();
		foreach ( $chosen as $key => $value ) {
			if ( ! isset( $fields[ $key ] ) || in_array( $value, array( '', array(), null ), true ) ) {
				continue;
			}
			$text       = is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : ( is_scalar( $value ) ? ( self::choices( $fields[ $key ] )[ (string) $value ] ?? (string) $value ) : (string) wp_json_encode( $value ) );
			$settings[] = ( $fields[ $key ]['label'] ?? $key ) . ': ' . $text;
		}
		$name = (string) ( ( new HandlerAbilities() )->getHandler( $type )['label'] ?? $type );
		return $name . ( $settings ? ' (' . implode( ', ', $settings ) . ')' : '' );
	}
}
