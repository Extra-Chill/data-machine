<?php
/**
 * Agent Message Step - Message an agent in a chat and wait for its reply.
 *
 * Sends the message through `agents/chat`, so whichever runtime the agent uses
 * answers it. A runtime that replies within the request finishes the step at
 * once. One that replies later parks the job in "waiting" until its chat run
 * ends, and the job then takes the outcome of that run.
 *
 * @package DataMachine\Core\Steps\AgentMessage
 */

namespace DataMachine\Core\Steps\AgentMessage;

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Run_Outcome;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use DataMachine\Core\Agents\AgentIdentityResolver;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\DataPacket;
use DataMachine\Core\JobStatus;
use DataMachine\Core\Steps\Step;
use DataMachine\Core\Steps\StepTypeRegistrationTrait;
use DataMachine\Engine\StepNavigator;

defined( 'ABSPATH' ) || exit;

class AgentMessageStep extends Step {

	use StepTypeRegistrationTrait;

	/** The job ID follows this prefix in the chat run's ID. */
	private const RUN_ID_PREFIX = 'datamachine-job-';

	public function __construct() {
		parent::__construct( 'agent_message' );

		self::registerStepType(
			slug: 'agent_message',
			label: 'Agent Message',
			description: 'Message an agent in a chat and wait for its reply',
			class_name: self::class,
			position: 65,
			usesHandler: false,
			hasPipelineConfig: false,
			consumeAllPackets: true,
			stepSettings: array(
				'config_type' => 'inline',
				'modal_type'  => 'configure-step',
				'button_text' => 'Configure',
				'label'       => 'Agent Message Configuration',
			),
			showSettingsDisplay: false
		);

		self::registerHooks();
	}

	private static function registerHooks(): void {
		static $registered = false;
		if ( $registered ) {
			return;
		}
		$registered = true;

		add_filter(
			'datamachine_handler_settings',
			static function ( $all_settings, $handler_slug = null ) {
				if ( null === $handler_slug || 'agent_message' === $handler_slug ) {
					$all_settings['agent_message'] = new AgentMessageSettings();
				}
				return $all_settings;
			},
			10,
			2
		);
		add_action( 'agents_chat_run_terminal', array( self::class, 'handleRunEnded' ) );
	}

	/** A message is required; the agent defaults to the one that owns the flow. */
	protected function validateStepConfiguration(): bool {
		$config = $this->getHandlerConfig();
		$error  = '' === trim( (string) ( $config['message'] ?? '' ) ) ? 'message' : ( '' === $this->getAgent() ? 'agent' : '' );
		if ( '' === $error ) {
			return true;
		}
		$this->logConfigurationError( "Agent Message step requires flow_step_settings.{$error}." );
		return false;
	}

	private function getAgent(): string {
		$agent = trim( (string) ( $this->getHandlerConfig()['agent'] ?? '' ) );
		return '' !== $agent ? $agent : (string) ( $this->engine->getJobContext()['agent_slug'] ?? '' );
	}

	/** The person who set the flow up, or else the owner of its agent. */
	private function getOwner(): int {
		$job   = $this->engine->getJobContext();
		$owner = (int) ( $job['user_id'] ?? 0 );
		if ( $owner <= 0 && ! empty( $job['agent_id'] ) ) {
			$owner = ( new AgentIdentityResolver() )->resolve_agent_identity( (int) $job['agent_id'] )->owner_id;
		}
		return $owner;
	}

	/** Send the message as the flow's owner. */
	protected function executeStep(): array {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'agents/chat' ) : null;
		if ( ! $ability ) {
			return $this->failure( 'agents_chat_missing', 'Ability agents/chat not registered.' );
		}

		$config = $this->getHandlerConfig();
		$agent  = $this->getAgent();
		$run_id = WP_Agent_Chat_Run_Control::generate_run_id( self::RUN_ID_PREFIX . $this->job_id . '-' );
		$input  = array(
			'agent'    => $agent,
			'message'  => $this->withPackets( trim( (string) $config['message'] ) ),
			'run_id'   => $run_id,
			// Other agents in the chat leave the message to this one.
			'mentions' => array(
				array(
					'type' => 'agent',
					'id'   => $agent,
				),
			),
		);
		if ( ! empty( $config['session_id'] ) ) {
			$input['session_id'] = (string) $config['session_id'];
		}

		// Recorded first, so the run can find its job as soon as it ends.
		datamachine_merge_engine_data(
			$this->job_id,
			array(
				'agent_message' => array(
					'run_id'       => $run_id,
					'flow_step_id' => $this->flow_step_id,
				),
			)
		);

		$previous_user = get_current_user_id();
		$owner         = $this->getOwner();
		try {
			if ( $owner > 0 ) {
				wp_set_current_user( $owner );
			}
			$result = $ability->execute( $input );
		} finally {
			wp_set_current_user( $previous_user );
		}

		if ( is_wp_error( $result ) ) {
			return $this->failure( (string) $result->get_error_code(), $result->get_error_message() );
		}
		if ( array() === ( $result['responders'] ?? null ) ) {
			return $this->failure( 'agent_did_not_answer', "Agent {$agent} did not take the message." );
		}

		if ( ! empty( $result['queued'] ) ) {
			return $this->failure( 'chat_busy', 'The chat is busy with another message.' );
		}

		$session = (string) ( $result['session_id'] ?? '' );
		$reply   = (string) ( $result['reply'] ?? '' );
		$status  = WP_Agent_Run_Outcome::run_control_status( $result );
		if ( ! WP_Agent_Chat_Run_Control::is_terminal_status( $status ) ) {
			$jobs = new Jobs();
			datamachine_merge_engine_data( $this->job_id, array( 'job_status' => JobStatus::WAITING ) );
			$jobs->update_job_status( $this->job_id, JobStatus::WAITING );

			// A run that ended before the job was waiting has nobody left to wake it.
			$run    = WP_Agent_Chat_Run_Control::get_run(
				$run_id,
				null,
				array(
					'type' => 'user',
					'key'  => (string) ( $owner > 0 ? $owner : $previous_user ),
				)
			);
			$status = $run['status'] ?? $status;
			if ( ! WP_Agent_Chat_Run_Control::is_terminal_status( $status ) || ! $jobs->transition_job_status_result( $this->job_id, JobStatus::PROCESSING )['changed'] ) {
				$this->log( 'info', 'Agent Message: waiting for the reply', array( 'run_id' => $run_id ) );
				return self::replyPacket( $agent, $session, $run_id, $this->flow_step_id, '' )->addTo( array() );
			}
			datamachine_merge_engine_data( $this->job_id, array( 'job_status' => null ) );
			$reply = self::readReply( $session, $agent );
		}

		if ( WP_Agent_Chat_Run_Control::STATUS_COMPLETED !== $status ) {
			return $this->failure( 'chat_run_' . $status, "The chat run ended as {$status}." );
		}
		return self::replyPacket( $agent, $session, $run_id, $this->flow_step_id, $reply )->addTo( array() );
	}

	/** @return array<string,mixed> Explicit failed step result. */
	private function failure( string $reason, string $error ): array {
		$this->log( 'error', 'Agent Message: ' . $error );
		return array(
			'status'  => 'failed',
			'reason'  => $reason,
			'error'   => $error,
			'packets' => $this->dataPackets,
		);
	}

	/** Add what earlier steps produced below the message. */
	private function withPackets( string $message ): string {
		foreach ( $this->dataPackets as $packet ) {
			$data    = is_array( $packet['data'] ?? null ) ? $packet['data'] : array();
			$body    = $data['body'] ?? '';
			$body    = is_string( $body ) ? $body : (string) wp_json_encode( $body );
			$url     = $packet['metadata']['source_url'] ?? '';
			$lines   = array_filter( array( (string) ( $data['title'] ?? '' ), is_string( $url ) ? $url : '', $body ), static fn( string $line ): bool => '' !== $line );
			$message = rtrim( $message . "\n\n" . implode( "\n", $lines ) );
		}
		return $message;
	}

	/**
	 * Give a waiting job the outcome of its chat run.
	 *
	 * @param array<string,mixed> $run Ended chat run.
	 */
	public static function handleRunEnded( array $run ): void {
		$run_id = (string) ( $run['run_id'] ?? '' );
		if ( 1 !== preg_match( '/^' . self::RUN_ID_PREFIX . '(\d+)-/', $run_id, $match ) ) {
			return;
		}
		$job_id = (int) $match[1];
		$engine = datamachine_get_engine_data( $job_id );
		$step   = $engine['agent_message'] ?? array();
		$jobs   = new Jobs();
		$job    = $jobs->get_job( $job_id );
		// A run that ended within its step is that step's to report.
		if ( ( $step['run_id'] ?? '' ) !== $run_id || JobStatus::WAITING !== ( $job['status'] ?? '' ) ) {
			return;
		}

		if ( WP_Agent_Chat_Run_Control::STATUS_CANCELLED === $run['status'] ) {
			$jobs->complete_job( $job_id, JobStatus::CANCELLED );
			return;
		}
		if ( WP_Agent_Chat_Run_Control::STATUS_COMPLETED !== $run['status'] ) {
			$jobs->complete_job( $job_id, JobStatus::failed( 'chat_run_' . $run['status'] )->toString() );
			return;
		}

		$next = ( new StepNavigator() )->get_next_flow_step_id( $step['flow_step_id'], array( 'job_id' => $job_id ) );
		if ( ! $next ) {
			$jobs->complete_job( $job_id, JobStatus::COMPLETED );
			return;
		}
		if ( ! $jobs->transition_job_status_result( $job_id, JobStatus::PROCESSING )['changed'] ) {
			return;
		}
		datamachine_merge_engine_data( $job_id, array( 'job_status' => null ) );
		$session = (string) ( $run['session_id'] ?? '' );
		$agent   = (string) ( $run['metadata']['agent'] ?? '' );
		$packet  = self::replyPacket( $agent, $session, $run_id, $step['flow_step_id'], self::readReply( $session, $agent ) );
		do_action( 'datamachine_schedule_next_step', $job_id, $next, $packet->addTo( array() ) );
	}

	/** The agent's text at the end of the chat, which is its reply while its run still holds the chat. */
	private static function readReply( string $session_id, string $agent ): string {
		$session  = WP_Agent_Conversation_Sessions::get_store()?->get_session( $session_id );
		$messages = is_array( $session['messages'] ?? null ) ? $session['messages'] : array();
		$replies  = array();
		foreach ( array_reverse( $messages ) as $message ) {
			if ( 'user' === ( $message['role'] ?? '' ) ) {
				break;
			}
			if ( 'text' === ( $message['type'] ?? '' ) && ( $message['metadata']['agent_slug'] ?? '' ) === $agent && is_string( $message['content'] ?? null ) ) {
				array_unshift( $replies, $message['content'] );
			}
		}
		return implode( "\n\n", $replies );
	}

	private static function replyPacket( string $agent, string $session_id, string $run_id, string $flow_step_id, string $reply ): DataPacket {
		return new DataPacket(
			array(
				'title' => 'Agent Reply',
				'body'  => $reply,
			),
			array(
				'source_type'  => 'agent_message',
				'flow_step_id' => $flow_step_id,
				'agent'        => $agent,
				'session_id'   => $session_id,
				'run_id'       => $run_id,
				'success'      => true,
			),
			'agent_reply'
		);
	}
}
