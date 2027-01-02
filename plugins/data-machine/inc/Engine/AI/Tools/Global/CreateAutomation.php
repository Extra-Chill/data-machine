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
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Network\SiteRequest;
use DataMachine\Engine\AI\Actions\PendingActionHandler;
use DataMachine\Engine\AI\Actions\PendingActionHelper;
use DataMachine\Engine\AI\Tools\AutomationToolPolicy;
use DataMachine\Engine\AI\Tools\BaseTool;
use DataMachine\Engine\Automations\AutomationBuilder;

defined( 'ABSPATH' ) || exit;

class CreateAutomation extends BaseTool {

	private const TOOL    = 'create_automation';
	private const OPTIONS = 'list_automation_options';

	public function __construct() {
		foreach ( array( self::TOOL => 'definition', self::OPTIONS => 'optionsDefinition' ) as $tool => $definition ) {
			$this->registerTool( $tool, array( self::class, $definition ), array( AgentToolAbilities::MODE_RUNTIME ), array( 'access_level' => 'public' ) );
		}
		SiteRequest::allow( self::OPTIONS, array( AutomationBuilder::class, 'options' ) );
		SiteRequest::allow( self::TOOL . '/propose', array( AutomationBuilder::class, 'propose' ) );
		SiteRequest::allow( self::TOOL . '/add', static fn( array $request ): array|\WP_Error => AutomationBuilder::add( $request['input'], $request['agent_id'], '' ) );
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
			'stages_approval' => true,
			'description' => 'Propose an automation: something done again and again on a schedule, or once at a later time. Without a destination, each run asks you the instruction in this conversation, where you answer. With one, AI follows the instruction and the result goes to the destination, such as a new post, with no message here. With a source, a run starts with what is new there, and does nothing when nothing is. Nothing is added until a person approves it.',
			'parameters'  => array(
				'type'       => 'object',
				'required'   => array( 'name', 'instruction', 'schedule' ),
				'properties' => array(
					'name'        => self::text( 'Short name people recognize the automation by.' ),
					'instruction' => self::text( 'What to do each time, complete enough to act on without the rest of this conversation.' ),
					'schedule'    => self::text( sprintf( 'When it runs: a five-field cron expression in the time zone of the site it runs on (here: %s), such as "0 9 * * 1" for every Monday at 9:00. For a single run, a date and time there instead: "2027-01-04 09:00".', wp_timezone_string() ) ),
					'source'         => $place( 'What to read first.' ),
					'start_from_now' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Skip items already available from the source when this automation is added.',
					),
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
		return SiteRequest::enabled()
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
		// It asks for the approval of the person it answers, who has to be able to give it.
		if ( PermissionHelper::in_agent_person_context() && ! PermissionHelper::can( 'manage_flows' ) ) {
			return $this->buildErrorResponse( __( "You don't have permission to do this on the site.", 'data-machine' ), self::TOOL );
		}
		if ( '' === WP_Agent_Ability_Dispatcher::current_session_id() ) {
			return $this->buildErrorResponse( 'This works only while you answer a message in one of this site\'s conversations. Nothing was added.', self::TOOL );
		}
		$proposal = self::onSite( $parameters, self::TOOL . '/propose', array( AutomationBuilder::class, 'propose' ) );
		if ( is_wp_error( $proposal ) ) {
			$hint = 'invalid_settings' === $proposal->get_error_code() ? ' ' . self::OPTIONS . ' lists what is possible.' : '';
			return $this->buildErrorResponse( $proposal->get_error_message() . $hint, self::TOOL );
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
	 * What an automation can read and where its results can go, or the settings of one of those.
	 *
	 * @param array $parameters Tool parameters.
	 * @param array $tool_def   Tool definition.
	 */
	public function list_options( array $parameters, array $tool_def = array() ): array {
		unset( $tool_def );
		$options = self::onSite( $parameters, self::OPTIONS, array( AutomationBuilder::class, 'options' ) );
		return is_wp_error( $options )
			? $this->buildErrorResponse( $options->get_error_message(), self::OPTIONS )
			: array(
				'success'   => true,
				'tool_name' => self::OPTIONS,
			) + $options;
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
			return AutomationBuilder::add( $input, $agent_id, (string) $action->get_session_id() );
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
}
