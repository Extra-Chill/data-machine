<?php
/**
 * Publication replies exercised through the WordPress handler and status hooks.
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Tests\Unit\Core\WordPress;

use DataMachine\Core\Bootstrap\AlwaysOnServiceProvider;
use DataMachine\Core\Email\MailboxEndpointPolicy;
use DataMachine\Core\Email\SourceReplyContext;
use DataMachine\Core\EngineData;
use DataMachine\Core\Steps\Publish\Handlers\WordPress\WordPress;
use DataMachine\Core\WordPress\PostTracking;
use WP_UnitTestCase;

class EmailSourcePublicationReplyTest extends WP_UnitTestCase {

	private array $mail = array();
	private array $logs = array();
	private array $resolution = array();

	public function set_up(): void {
		parent::set_up();
		AlwaysOnServiceProvider::register_wordpress_hooks();
		add_filter( 'datamachine_post_content_format', static fn () => 'html' );
		add_filter( 'datamachine_auth_providers', function ( array $providers ): array {
			$providers['email_imap'] = $this;
			return $providers;
		}, 100 );
		add_filter( 'pre_wp_mail', function ( $result, array $mail ): bool {
			$this->mail[] = $mail;
			return true;
		}, 10, 2 );
		add_action( 'datamachine_log', function ( $level, $message, $data = array() ): void {
			if ( isset( $data['reason'] ) ) {
				$this->logs[] = $data['reason'];
			}
		}, 10, 3 );
	}

	public function resolve_mailbox( string $ref, string $operation ): \WP_Error {
		return new \WP_Error( 'unexpected_current_user_resolution' );
	}

	public function resolve_mailbox_for_principal( string $ref, string $operation, array $principal ): array {
		$this->resolution[] = array( $ref, $operation, $principal );
		// Keep the best-effort IMAP Sent copy offline even with ext-imap installed.
		return array( 'credentials' => array( 'imap_user' => 'inbox@example.test', MailboxEndpointPolicy::RESTRICTED => true ) );
	}

	private function publish( string $status, array $settings, string $from = 'person@example.test', string $headers = 'Auto-Submitted: no', string $reply_to = '' ): int {
		$id   = '<original@example.test>';
		$seed = SourceReplyContext::fromFetch(
			array(
				'title'    => 'Original subject',
				'metadata' => array(
					'from'                   => $from,
					'reply_to'               => $reply_to,
					'message_id'             => $id,
					'publication_reply_skip' => SourceReplyContext::skipReason( $from, 'source@example.test', $headers, $reply_to ),
				),
			),
			'email_imap:source',
			array( 'user_id' => 8, 'agent_id' => 3 )
		);
		$handler = new class() extends WordPress {
			public function publish( array $parameters, array $settings ): array {
				return $this->executePublish( $parameters, $settings );
			}
		};
		$result = $handler->publish(
			array(
				'title'   => 'Published story',
				'content' => 'Story body',
				'engine'  => new EngineData( array( 'source_type' => 'email', 'item_identifier' => $id, SourceReplyContext::ENGINE_KEY => $seed ) ),
			),
			$settings + array( 'post_status' => $status, 'post_type' => 'post', 'dedup_enabled' => false )
		);
		$this->assertTrue( $result['success'], wp_json_encode( $result ) );
		return $result['data']['post_id'];
	}

	public function test_pending_post_persists_provenance_and_replies_only_once_on_publication(): void {
		$post_id = $this->publish( 'pending', array(
			'reply_to_email_source'       => true,
			'email_source_reply_body'     => '{post_title} on {site_name}: {post_url}',
			'email_source_reply_auth_ref' => 'email_imap:outbound',
		) );
		$meta = get_post_meta( $post_id, PostTracking::EMAIL_SOURCE_REPLY_META_KEY, true );
		$this->assertSame( 'email_imap:source', $meta['context']['auth_ref'] );
		$this->assertSame( '<original@example.test>', $meta['context']['message_id'] );
		$this->assertSame( 'person@example.test', $meta['context']['from'] );
		$this->assertSame( 'Original subject', $meta['context']['subject'] );
		$this->assertSame( '', get_post_meta( $post_id, PostTracking::SOURCE_URL_META_KEY, true ) );
		$this->assertSame( 'pending', get_post_status( $post_id ) );
		$this->assertSame( array(), $this->mail );

		wp_publish_post( $post_id );
		wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
		wp_publish_post( $post_id );

		$this->assertCount( 1, $this->mail );
		$this->assertSame( array( 'person@example.test' ), $this->mail[0]['to'] );
		$this->assertSame( 'Re: Original subject', $this->mail[0]['subject'] );
		$this->assertSame( 'Published story on ' . get_bloginfo( 'name' ) . ': ' . get_permalink( $post_id ), $this->mail[0]['message'] );
		$this->assertContains( 'In-Reply-To: <original@example.test>', $this->mail[0]['headers'] );
		$this->assertContains( 'References: <original@example.test>', $this->mail[0]['headers'] );
		$this->assertContains( 'Auto-Submitted: auto-replied', $this->mail[0]['headers'] );
		$this->assertSame( array( 'email_imap:outbound', 'reply', array( 'user_id' => 8, 'agent_id' => 3 ) ), $this->resolution[0] );
	}

	public function test_immediate_publication_uses_source_mailbox(): void {
		$post_id = $this->publish( 'publish', array( 'reply_to_email_source' => true ), 'person@example.test', "Auto-Submitted: no\r\nPrecedence: bulk" );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( 'email_imap:source', $this->resolution[0][0] );
		$this->assertStringContainsString( get_permalink( $post_id ), $this->mail[0]['message'] );
		$this->assertSame( array(), $this->logs );
	}

	public function test_default_off_and_automated_sender_skips(): void {
		$disabled = $this->publish( 'pending', array() );
		wp_publish_post( $disabled );
		$this->assertSame( '', get_post_meta( $disabled, PostTracking::EMAIL_SOURCE_REPLY_META_KEY, true ) );

		$settings = array( 'reply_to_email_source' => true );
		$this->publish( 'publish', $settings, 'do-not-reply@example.test' );
		$this->publish( 'publish', $settings, 'person@example.test', "Auto-Submitted:\r\n auto-generated" );
		$this->publish( 'publish', $settings, 'notifications@example.test', 'Precedence: bulk' );
		$this->publish( 'publish', $settings, 'source@example.test' );
		$this->publish( 'publish', $settings, 'inbox@example.test' );
		$this->assertSame( array(), $this->mail );
		$this->assertSame( array( 'no_reply_sender', 'auto_submitted', 'automated_list_sender', 'source_mailbox_sender', 'email_reply_mailbox_sender' ), $this->logs );
	}

	public function test_reply_goes_to_reply_to_when_present_and_valid(): void {
		$settings = array( 'reply_to_email_source' => true );
		$headers  = "Auto-Submitted: no\r\nList-Unsubscribe: <https://mailer.example.test/u>";
		$post_id  = $this->publish( 'pending', $settings, 'person=example.test@shared.mailer.example.test', $headers, 'person@example.test' );
		$meta     = get_post_meta( $post_id, PostTracking::EMAIL_SOURCE_REPLY_META_KEY, true );
		$this->assertSame( 'person=example.test@shared.mailer.example.test', $meta['context']['from'] );
		$this->assertSame( 'person@example.test', $meta['context']['reply_to'] );

		wp_publish_post( $post_id );
		$this->assertCount( 1, $this->mail );
		$this->assertSame( array( 'person@example.test' ), $this->mail[0]['to'] );
	}

	public function test_absent_or_invalid_reply_to_falls_back_to_from(): void {
		$settings = array( 'reply_to_email_source' => true );
		$absent   = $this->publish( 'publish', $settings, 'person@example.test' );
		$this->publish( 'publish', $settings, 'other@example.test', 'Auto-Submitted: no', 'not-an-address' );

		$this->assertSame( '', get_post_meta( $absent, PostTracking::EMAIL_SOURCE_REPLY_META_KEY, true )['context']['reply_to'] );
		$this->assertCount( 2, $this->mail );
		$this->assertSame( array( 'person@example.test' ), $this->mail[0]['to'] );
		$this->assertSame( array( 'other@example.test' ), $this->mail[1]['to'] );
	}

	public function test_automated_reply_to_is_skipped_even_with_human_from(): void {
		$settings = array( 'reply_to_email_source' => true );
		$this->publish( 'publish', $settings, 'person@example.test', 'Auto-Submitted: no', 'no-reply@example.test' );
		$this->publish( 'publish', $settings, 'person@example.test', 'Auto-Submitted: no', 'source@example.test' );
		$this->publish( 'publish', $settings, 'newsletter@example.test', "Auto-Submitted: no\r\nPrecedence: bulk", 'person@example.test' );
		$this->publish( 'publish', $settings, 'person@example.test', 'Auto-Submitted: auto-generated', 'other@example.test' );
		$this->assertSame( array(), $this->mail );
		$this->assertSame( array( 'no_reply_sender', 'source_mailbox_sender', 'automated_list_sender', 'auto_submitted' ), $this->logs );
	}
}
