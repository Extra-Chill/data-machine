<?php
/** Operations on one authorized mailbox. @package DataMachine\Core\Email */

namespace DataMachine\Core\Email;

defined( 'ABSPATH' ) || exit;

interface MailboxProvider {

	/** List/search or fetch by uid; includes attachment downloads when requested. */
	public function fetch( array $input ): array|\WP_Error;

	/** Deliver as this mailbox, with validated file paths and composed mail headers. */
	public function send( array $to, string $subject, string $body, array $attachments, array $options ): array|\WP_Error;

	/** Deliver a threaded reply, optionally saving a Sent copy. */
	public function reply( array $to, string $subject, string $body, array $options ): array|\WP_Error;

	/** Save a new or threaded draft without delivering it; return its folder and uid. */
	public function saveDraft( array $to, string $subject, string $body, array $attachments, array $options ): array|\WP_Error;

	/** List labels available for the source folder. */
	public function listLabels( array $input ): array|\WP_Error;

	/** Create a label and return its name. */
	public function createLabel( array $input ): array|\WP_Error;

	/** Add or remove a label by uid or bounded search. */
	public function label( array $input, bool $batch ): array|\WP_Error;

	/** Forward a complete original message, including attachments. */
	public function forward( array $input, array $to ): array|\WP_Error;

	/** Move one uid, or a bounded batch selected by search. */
	public function move( array $input, bool $batch ): array|\WP_Error;

	/** Set or clear a flag on one uid, or a bounded batch selected by search. */
	public function flag( array $input, bool $batch ): array|\WP_Error;

	/** Delete one uid, or a bounded batch selected by search. */
	public function delete( array $input, bool $batch ): array|\WP_Error;

	/** Unsubscribe using headers of one uid, or a bounded batch selected by search. */
	public function unsubscribe( array $input, bool $batch ): array|\WP_Error;

	/** Test the mailbox connection and return connection information. */
	public function testConnection(): array|\WP_Error;
}
