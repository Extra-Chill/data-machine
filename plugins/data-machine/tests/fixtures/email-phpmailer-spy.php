<?php
/**
 * Captures MailboxTransport's PHPMailer calls in the bare-PHP forwarding smoke test.
 * This test double does not encode MIME or open sockets.
 *
 * @package DataMachine\Tests
 */

namespace PHPMailer\PHPMailer;

final class PHPMailer {
	public static array $auth     = array();
	public static array $messages = array();

	public string $Host       = '';
	public int $Port          = 0;
	public string $SMTPSecure = '';
	public bool $SMTPAuth     = false;
	public string $Username   = '';
	public string $Password   = '';
	public int $Timeout       = 0;
	public string $CharSet    = '';
	public string $Subject    = '';
	public string $Body       = '';
	public string $AltBody    = '';

	private bool $smtp         = false;
	private bool $html         = false;
	private string $from       = '';
	private array $recipients  = array();
	private array $attachments = array();

	public function isSMTP(): void {
		$this->smtp = true;
	}

	public function setFrom( string $address, string $name ): void {
		$this->from = $address;
	}

	public function addReplyTo( string $address ): void {}

	public function addAddress( string $address ): void {
		$this->recipients[] = $address;
	}

	public function isHTML( bool $html ): void {
		$this->html = $html;
	}

	public function addStringAttachment( string $data, string $filename, string $encoding, string $mime_type ): void {
		$this->attachments[ $filename ] = array( $data, $encoding, $mime_type );
	}

	public function send(): bool {
		if ( ! $this->smtp || ! $this->SMTPAuth || empty( $this->recipients ) ) {
			return false;
		}
		self::$auth[]     = array( $this->Username, $this->Password );
		self::$messages[] = array(
			'from'        => $this->from,
			'html'        => $this->html,
			'body'        => $this->Body,
			'attachments' => $this->attachments,
		);
		return true;
	}

	public function getLastMessageID(): string {
		return '<fixture-' . count( self::$messages ) . '@example.test>';
	}

	public function getSentMIMEMessage(): string {
		return 'Fixture Sent copy for ' . $this->getLastMessageID();
	}

	public function smtpClose(): void {}
}
