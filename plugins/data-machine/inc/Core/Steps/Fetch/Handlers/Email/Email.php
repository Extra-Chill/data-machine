<?php
/**
 * Email fetch handler.
 *
 * Fetches emails from an IMAP inbox as a pipeline fetch step. Delegates to
 * FetchEmailAbility for core IMAP operations. The handler resolves IMAP
 * credentials from the auth provider and enriches search criteria from
 * handler config.
 *
 * @package DataMachine\Core\Steps\Fetch\Handlers\Email
 */

namespace DataMachine\Core\Steps\Fetch\Handlers\Email;

use DataMachine\Abilities\Fetch\FetchEmailAbility;
use DataMachine\Core\Email\SourceReplyContext;
use DataMachine\Core\ExecutionContext;
use DataMachine\Core\Steps\Fetch\Handlers\FetchHandler;
use DataMachine\Core\Steps\HandlerRegistrationTrait;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Email extends FetchHandler {
	use HandlerRegistrationTrait;

	public function __construct() {
		parent::__construct( 'email' );

		self::registerHandler(
			'email',
			'fetch',
			self::class,
			'Email Inbox',
			'Fetch emails from an IMAP inbox',
			true,
			EmailAuth::class,
			EmailFetchSettings::class,
			null,
			'email_imap'
		);
	}

	/**
	 * Fetch emails from IMAP inbox.
	 *
	 * Resolves IMAP credentials from auth provider, builds search criteria
	 * from handler config, and delegates to FetchEmailAbility.
	 *
	 * @param array            $config  Handler configuration.
	 * @param ExecutionContext  $context Execution context.
	 * @return array|\WP_Error Array with 'items' key containing fetched messages, or why the mailbox could not be read.
	 */
	protected function executeFetch( array $config, ExecutionContext $context ): array|\WP_Error {
		// An unlimited dry run is used to establish an automation's baseline.
		$baseline        = $context->isDirect() && 0 === ( $config['max_items'] ?? null );
		$search_criteria = $this->buildSearchCriteria( $config );

		// Build ability input.
		$ability_input = array(
			'auth_ref'             => $config['auth_ref'] ?? 'email_imap:default',
			'folder'               => $config['folder'] ?? 'INBOX',
			'search_criteria'      => $search_criteria,
			'max_messages'         => $baseline ? PHP_INT_MAX : (int) ( $config['max_messages'] ?? 10 ),
			'search'               => (string) ( $config['search'] ?? '' ),
			'exclude_keywords'     => (string) ( $config['exclude_keywords'] ?? '' ),
			'mark_as_read'         => ! $baseline && ! empty( $config['mark_as_read'] ),
			'download_attachments' => ! $baseline && ! empty( $config['download_attachments'] ),
		);

		// Delegate to ability.
		$ability         = new FetchEmailAbility();
		$trusted_context = array(
			'user_id'               => get_current_user_id(),
			'agent_id'              => $context->getAgentId(),
			'flow_id'               => $context->getFlowId(),
			'pipeline_id'           => $context->getPipelineId(),
			'flow_step_id'          => $context->getFlowStepId(),
			'job_id'                => $context->getJobId(),
			'principal_less_system' => null === $context->getAgentId() && 0 === get_current_user_id(),
		);
		$result          = $ability->executeWithContext( $ability_input, $trusted_context );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Relay ability logs.
		if ( ! empty( $result['logs'] ) && is_array( $result['logs'] ) ) {
			foreach ( $result['logs'] as $log_entry ) {
				$context->log(
					$log_entry['level'] ?? 'debug',
					$log_entry['message'] ?? '',
					$log_entry['data'] ?? array()
				);
			}
		}

		if ( $baseline && ! empty( $result['data']['has_more'] ) ) {
			return new \WP_Error( 'incomplete_mailbox_read', 'The mailbox read was incomplete. Narrow the source filters before starting from now.' );
		}
		$items = $result['data']['items'] ?? array();
		if ( empty( $items ) ) {
			return array();
		}

		$principal             = array_intersect_key( $trusted_context, array_flip( array( 'user_id', 'agent_id', 'principal_less_system' ) ) );
		$principal['agent_id'] = (int) $principal['agent_id'];
		foreach ( $items as &$item ) {
			$reply = SourceReplyContext::fromFetch( $item, $ability_input['auth_ref'], $principal );
			if ( $reply ) {
				$item['metadata']['_engine_data'][ SourceReplyContext::ENGINE_KEY ] = $reply;
			}
		}
		unset( $item );

		// Items already have item_identifier (message_id) set by ability.
		return array( 'items' => $items );
	}

	/**
	 * Build IMAP search criteria from handler config.
	 *
	 * Builds separate FROM, TO and CC alternatives, each constrained by the
	 * base criteria, subject and timeframe. PHP's c-client imap_search() rejects
	 * the IMAP OR keyword, so the ability merges and dedupes the matching UIDs.
	 *
	 * @param array $config Handler configuration.
	 * @return string|string[] One criteria string, or a list of OR'd alternatives.
	 */
	private function buildSearchCriteria( array $config ): string|array {
		$base       = (string) ( $config['search_criteria'] ?? 'UNSEEN' );
		$senders    = $this->splitFilterValues( (string) ( $config['from_filter'] ?? '' ) );
		$recipients = $this->splitFilterValues( (string) ( $config['to_filter'] ?? '' ) );
		$subjects   = $this->splitFilterValues( (string) ( $config['subject_filter'] ?? '' ) );

		$since = '';
		if ( ! empty( $config['timeframe_limit'] ) && 'all_time' !== $config['timeframe_limit'] ) {
			$since_date = $this->timeframeToDate( (string) $config['timeframe_limit'] );
			if ( null !== $since_date ) {
				$since = ' SINCE "' . $since_date . '"';
			}
		}

		$address_filters = array(
			'FROM' => $senders,
			'TO'   => $recipients,
			'CC'   => $recipients,
		);

		$address_searches = array();
		foreach ( $address_filters as $field => $addresses ) {
			foreach ( $addresses as $address ) {
				$address_searches[] = $base . ' ' . $field . ' "' . $this->quoteImapString( $address ) . '"';
			}
		}

		$searches = array();
		foreach ( ( empty( $address_searches ) ? array( $base ) : $address_searches ) as $address_search ) {
			foreach ( ( empty( $subjects ) ? array( '' ) : $subjects ) as $subject ) {
				$search = $address_search;
				if ( '' !== $subject ) {
					$search .= ' SUBJECT "' . $this->quoteImapString( $subject ) . '"';
				}
				$searches[] = $search . $since;
			}
		}

		return 1 === count( $searches ) ? $searches[0] : $searches;
	}

	/**
	 * Split a comma-separated filter value into trimmed, non-empty parts.
	 *
	 * @param string $value Raw filter value.
	 * @return string[]
	 */
	private function splitFilterValues( string $value ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), static fn( string $value ): bool => '' !== $value ) );
	}

	/**
	 * Escape a value for use inside an IMAP quoted string.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function quoteImapString( string $value ): string {
		return str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $value );
	}

	/**
	 * Convert timeframe limit to IMAP date string.
	 *
	 * @param string $timeframe Timeframe identifier.
	 * @return string|null IMAP-formatted date or null.
	 */
	private function timeframeToDate( string $timeframe ): ?string {
		$timestamp = apply_filters( 'datamachine_timeframe_limit', null, $timeframe );
		if ( ! is_numeric( $timestamp ) ) {
			do_action( 'datamachine_log', 'warning', 'Unknown email timeframe_limit: ' . $timeframe );
			return null;
		}
		return gmdate( 'j-M-Y', (int) $timestamp );
	}
}
