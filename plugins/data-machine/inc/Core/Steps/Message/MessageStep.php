<?php
/**
 * Message Step - Send a message to an agent, or out through a connector.
 *
 * To an agent, the message goes through `agents/chat`, so whichever runtime the
 * agent uses answers it, and the step waits for the reply. A runtime that replies within the request finishes the step at
 * once. One that replies later parks the job in "waiting" until its chat run
 * ends, and the job then takes the outcome of that run.
 *
 * To a connector, it goes through `agents/dispatch-message`, and the step is done
 * once the message is sent.
 *
 * @package DataMachine\Core\Steps\Message
 */

namespace DataMachine\Core\Steps\Message;

use AgentsAPI\AI\WP_Agent_Chat_Run_Control;
use AgentsAPI\AI\WP_Agent_Run_Outcome;
use AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Sessions;
use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Auth\JobAuthority;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Database\ProcessedItems\ProcessedItems;
use DataMachine\Core\DataPacket;
use DataMachine\Core\JobStatus;
use DataMachine\Core\Steps\Step;
use DataMachine\Core\Steps\StepTypeRegistrationTrait;
use DataMachine\Engine\StepNavigator;

defined( 'ABSPATH' ) || exit;

class MessageStep extends Step {

	use StepTypeRegistrationTrait;

	/** The job ID follows this prefix in the chat run's ID. */
	private const RUN_ID_PREFIX = 'datamachine-job-';

	/** `{{title}}`, `{{content}}`, `{{body}}` or `{{metadata.<path>}}` of an earlier step's result. */
	private const PLACEHOLDER = '/\{\{\s*([A-Za-z0-9_.-]+)\s*\}\}/';

	/** Type of the packet that says a message was sent. */
	private const SENT = 'message_sent';

	/** Settings that can hold placeholders. */
	private const TEMPLATED = array( 'message', 'recipient', 'session_id' );

	public function __construct() {
		parent::__construct( 'message' );

		self::registerStepType(
			slug: 'message',
			label: 'Message',
			description: 'Message an agent and wait for its reply, or send a message out through a connector',
			class_name: self::class,
			position: 65,
			usesHandler: false,
			hasPipelineConfig: false,
			consumeAllPackets: true,
			stepSettings: array(
				'config_type' => 'inline',
				'modal_type'  => 'configure-step',
				'button_text' => 'Configure',
				'label'       => 'Message Configuration',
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
				if ( null === $handler_slug || 'message' === $handler_slug ) {
					$all_settings['message'] = new MessageSettings();
				}
				return $all_settings;
			},
			10,
			2
		);
		add_action( 'agents_chat_run_terminal', array( self::class, 'handleRunEnded' ) );
	}

	/** A message and somewhere to send it are required; the agent defaults to the one that owns the flow. */
	protected function validateStepConfiguration(): bool {
		if ( $this->leavesSite() && '' !== $this->getSetting( 'agent' ) ) {
			$this->logConfigurationError( 'Message step takes flow_step_settings.agent or flow_step_settings.connector, not both.' );
			return false;
		}
		$required = array( 'message' => $this->getSetting( 'message' ) );
		if ( $this->leavesSite() ) {
			$required['connector'] = $this->getSetting( 'connector' );
			$required['recipient'] = $this->getSetting( 'recipient' );
		} else {
			$required['agent'] = $this->getAgent();
		}
		$missing = array_search( '', $required, true );
		if ( false === $missing ) {
			return true;
		}
		$this->logConfigurationError( "Message step requires flow_step_settings.{$missing}." );
		return false;
	}

	/** Whether the message goes out through a connector instead of to an agent. */
	private function leavesSite(): bool {
		return '' !== $this->getSetting( 'connector' ) . $this->getSetting( 'recipient' );
	}

	private function getSetting( string $name ): string {
		$value = $this->getHandlerConfig()[ $name ] ?? '';
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	private function getAgent(): string {
		$agent = $this->getSetting( 'agent' );
		return '' !== $agent ? $agent : (string) ( $this->engine->getJobContext()['agent_slug'] ?? '' );
	}

	/** The person who set the flow up, or else the owner of its agent. */
	private function getOwner(): int {
		return Flows::get_owner_id( $this->engine->getJobContext() );
	}

	/** Send the message as the flow's owner. */
	protected function executeStep(): array {
		return $this->leavesSite() ? $this->sendOut() : $this->messageAgent();
	}

	private function messageAgent(): array {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'agents/chat' ) : null;
		if ( ! $ability ) {
			return $this->failure( 'agents_chat_missing', 'Ability agents/chat not registered.' );
		}

		$agent   = $this->getAgent();
		$session = $this->fill( $this->getSetting( 'session_id' ) );
		$run_id  = WP_Agent_Chat_Run_Control::generate_run_id( self::RUN_ID_PREFIX . $this->job_id . '-' );
		$input   = array(
			'agent'    => $agent,
			'message'  => $this->composeMessage(),
			'run_id'   => $run_id,
			// Other agents in the chat leave the message to this one.
			'mentions' => array(
				array(
					'type' => 'agent',
					'id'   => $agent,
				),
			),
		);
		if ( '' !== $session ) {
			$input['session_id'] = $session;
		}

		// Recorded first, so the run can find its job as soon as it ends.
		datamachine_merge_engine_data(
			$this->job_id,
			array(
				'message_run' => array(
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
		if ( ! empty( $result['queued'] ) ) {
			return $this->failure( 'chat_busy', "Agent {$agent} is busy in this chat. It answers there when it is done, too late for this job." );
		}
		if ( array() === ( $result['responders'] ?? null ) ) {
			return $this->failure( 'agent_did_not_answer', "Agent {$agent} did not take the message." );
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
				$this->log( 'info', 'Message: waiting for the reply', array( 'run_id' => $run_id ) );
				return self::replyPacket( $this->job_id, $agent, $session, $run_id, $this->flow_step_id, '' )->addTo( array() );
			}
			datamachine_merge_engine_data( $this->job_id, array( 'job_status' => null ) );
			$reply = self::readReply( $session, $agent );
		}

		if ( WP_Agent_Chat_Run_Control::STATUS_COMPLETED !== $status ) {
			return $this->failure( 'chat_run_' . $status, "The chat run ended as {$status}." );
		}
		return self::replyPacket( $this->job_id, $agent, $session, $run_id, $this->flow_step_id, $reply )->addTo( array() );
	}

	/** Send the message through the connector, held to what the flow's agent may do. */
	private function sendOut(): array {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'agents/dispatch-message' ) : null;
		if ( ! $ability ) {
			return $this->failure( 'agents_dispatch_message_missing', 'Ability agents/dispatch-message not registered.' );
		}

		$options = $this->getHandlerConfig()['options'] ?? array();
		// The settings form saves them as JSON text.
		$options = is_string( $options ) ? json_decode( $options, true ) : $options;
		$session = $this->fill( $this->getSetting( 'session_id' ) );
		$input   = array(
			'connector' => $this->getSetting( 'connector' ),
			'recipient' => $this->fill( $this->getSetting( 'recipient' ) ),
			'message'   => $this->composeMessage(),
		) + ( '' === $session ? array() : array( 'conversation_id' => $session ) ) + ( is_array( $options ) ? $options : array() );

		$previous_user = get_current_user_id();
		$owner         = $this->getOwner();
		$agent_id      = (int) ( $this->engine->getJobContext()['agent_id'] ?? 0 );
		try {
			if ( $owner > 0 ) {
				wp_set_current_user( $owner );
				if ( $agent_id > 0 ) {
					$job = ( new Jobs() )->get_job( $this->job_id );
					PermissionHelper::set_system_agent_context( $agent_id, $owner, JobAuthority::normalize( $job['execution_authority'] ?? null ) );
				}
			}
			$result = $ability->execute( $input );
		} finally {
			if ( $owner > 0 && $agent_id > 0 ) {
				PermissionHelper::clear_agent_context();
			}
			wp_set_current_user( $previous_user );
		}

		if ( is_wp_error( $result ) ) {
			return $this->failure( (string) $result->get_error_code(), $result->get_error_message() );
		}
		$packet = new DataPacket(
			array(
				'title' => 'Message Sent',
				'body'  => $input['message'],
			),
			array(
				'source_type'  => 'message',
				'flow_step_id' => $this->flow_step_id,
				'connector'    => (string) ( $result['connector'] ?? $input['connector'] ),
				'recipient'    => (string) ( $result['recipient'] ?? $input['recipient'] ),
				'message_id'   => $result['message_id'] ?? null,
				'success'      => true,
			),
			self::SENT
		);
		return $packet->addTo( $this->dataPackets );
	}

	/** @return array<string,mixed> Explicit failed step result. */
	private function failure( string $reason, string $error ): array {
		$this->log( 'error', 'Message: ' . $error );
		return array(
			'status'  => 'failed',
			'reason'  => $reason,
			'error'   => $error,
			'packets' => $this->dataPackets,
		);
	}

	/**
	 * Whether a step's settings place an earlier result themselves, so that each result gets its own message.
	 *
	 * @param array<string,mixed> $step_config Flow step configuration.
	 */
	public static function usesPlaceholders( array $step_config ): bool {
		$settings = $step_config['flow_step_settings'] ?? array();
		foreach ( self::TEMPLATED as $name ) {
			if ( is_string( $settings[ $name ] ?? null ) && preg_match( self::PLACEHOLDER, $settings[ $name ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What earlier steps found, newest first, without the receipts of sent messages.
	 *
	 * @param array<int,mixed> $packets Data packets.
	 * @return list<array<string,mixed>>
	 */
	public static function getResults( array $packets ): array {
		return array_values( array_filter( $packets, static fn( $packet ): bool => is_array( $packet ) && self::SENT !== ( $packet['type'] ?? '' ) ) );
	}

	/** Fill the placeholders with the latest result. Without one, the text stays as written. */
	private function fill( string $text ): string {
		$packet = self::getResults( $this->dataPackets )[0] ?? null;
		if ( null === $packet ) {
			return $text;
		}
		$data   = is_array( $packet['data'] ?? null ) ? $packet['data'] : array();
		$values = array(
			'title'    => $data['title'] ?? '',
			'content'  => $data['body'] ?? '',
			'body'     => $data['body'] ?? '',
			'metadata' => $packet['metadata'] ?? array(),
		);
		return (string) preg_replace_callback(
			self::PLACEHOLDER,
			static function ( array $matches ) use ( $values ): string {
				$value = $values;
				foreach ( explode( '.', $matches[1] ) as $key ) {
					$value = is_array( $value ) ? $value[ $key ] ?? null : null;
				}
				return is_string( $value ) ? $value : ( null === $value ? '' : (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			},
			$text
		);
	}

	/** The message with what earlier steps found, where it places that or else below it. */
	private function composeMessage(): string {
		$message = $this->getSetting( 'message' );
		if ( preg_match( self::PLACEHOLDER, $message ) ) {
			return $this->fill( $message );
		}
		foreach ( self::getResults( $this->dataPackets ) as $packet ) {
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
		$step   = $engine['message_run'] ?? array();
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
		$packet  = self::replyPacket( $job_id, $agent, $session, $run_id, $step['flow_step_id'], self::readReply( $session, $agent ) );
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

	/** The reply answers for the source items the agent was sent, so it carries their claims. */
	private static function replyPacket( int $job_id, string $agent, string $session_id, string $run_id, string $flow_step_id, string $reply ): DataPacket {
		$claims = ProcessedItems::disposition_claims( datamachine_get_engine_data( $job_id ) );
		return new DataPacket(
			array(
				'title' => 'Agent Reply',
				'body'  => $reply,
			),
			array(
				'source_type'  => 'message',
				'flow_step_id' => $flow_step_id,
				'agent'        => $agent,
				'session_id'   => $session_id,
				'run_id'       => $run_id,
				'success'      => true,
			) + ( array() === $claims ? array() : array( ProcessedItems::CLAIMS_METADATA_KEY => array_values( $claims ) ) ),
			'agent_reply'
		);
	}
}
