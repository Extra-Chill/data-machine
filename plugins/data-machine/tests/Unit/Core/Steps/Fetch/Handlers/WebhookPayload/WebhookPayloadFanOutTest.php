<?php
/**
 * Tests for webhook_payload items_path fan-out and image_url_path download (#4184).
 *
 * @package DataMachine\Tests\Unit\Core\Steps\Fetch\Handlers\WebhookPayload
 */

namespace DataMachine\Tests\Unit\Core\Steps\Fetch\Handlers\WebhookPayload;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\DataPacket;
use DataMachine\Core\EngineData;
use DataMachine\Core\ExecutionContext;
use DataMachine\Core\Steps\Fetch\Handlers\WebhookPayload\WebhookPayload;
use DataMachine\Core\Steps\Fetch\Handlers\WebhookPayload\WebhookPayloadSettings;
use ReflectionMethod;
use WP_UnitTestCase;

class WebhookPayloadFanOutTest extends WP_UnitTestCase {

	/**
	 * Files created by the download stub.
	 *
	 * @var string[]
	 */
	private array $temp_files = array();

	public function tear_down(): void {
		foreach ( $this->temp_files as $file ) {
			foreach ( array( $file, $file . '.png' ) as $path ) {
				if ( file_exists( $path ) ) {
					unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				}
			}
		}
		$this->temp_files = array();
		parent::tear_down();
	}

	/**
	 * Messaging-style batched delivery: entry[].messaging[].
	 *
	 * Includes a read receipt and a text-only message that carry no attachment.
	 */
	private function nestedPayload(): array {
		return array(
			'object' => 'account',
			'entry'  => array(
				array(
					'id'        => 'acct-1',
					'time'      => 1700000000,
					'messaging' => array(
						array(
							'sender'  => array( 'id' => 'user-a' ),
							'message' => array(
								'mid'         => 'mid-001',
								'text'        => 'look at this flyer',
								'attachments' => array(
									array(
										'type'    => 'share',
										'payload' => array( 'url' => 'https://cdn.example.test/media/asset?id=1' ),
									),
								),
							),
						),
						array(
							'sender' => array( 'id' => 'user-b' ),
							'read'   => array( 'watermark' => 1700000001 ),
						),
					),
				),
				array(
					'id'        => 'acct-2',
					'time'      => 1700000005,
					'messaging' => array(
						array(
							'sender'  => array( 'id' => 'user-c' ),
							'message' => array(
								'mid'  => 'mid-002',
								'text' => 'text only',
							),
						),
						array(
							'sender'  => array( 'id' => 'user-d' ),
							'message' => array(
								'mid'         => 'mid-003',
								'attachments' => array(
									array(
										'type'    => 'share',
										'payload' => array( 'url' => 'https://cdn.example.test/media/flyer.png' ),
									),
								),
							),
						),
					),
				),
			),
		);
	}

	private function fanOutConfig( array $overrides = array() ): array {
		return array_merge(
			array(
				'source_type'              => 'messaging_webhook',
				'items_path'               => 'entry.*.messaging.*',
				'title_path'               => 'sender.id',
				'content_path'             => 'message.attachments.0.payload.url',
				'metadata'                 => array(
					'message_id' => 'message.mid',
					'sender_id'  => 'sender.id',
				),
				'item_identifier_template' => 'message:{message.mid}',
				'ignore_missing_paths'     => true,
			),
			$overrides
		);
	}

	/**
	 * Build a mocked execution context carrying a webhook payload.
	 *
	 * @param array         $payload  Webhook payload.
	 * @param callable|null $download downloadFile() stub.
	 * @param array         $logs     Captured log entries (by reference).
	 */
	private function context( array $payload, ?callable $download = null, array &$logs = array() ): ExecutionContext {
		$context = $this->getMockBuilder( ExecutionContext::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'getEngine', 'downloadFile', 'log' ) )
			->getMock();

		$context->method( 'getEngine' )->willReturn(
			new EngineData( array( 'webhook_trigger' => array( 'payload' => $payload ) ) )
		);
		$context->method( 'downloadFile' )->willReturnCallback(
			$download ?? static function () {
				return null;
			}
		);
		$context->method( 'log' )->willReturnCallback(
			static function ( string $level, string $message, array $extra = array() ) use ( &$logs ): void {
				$logs[] = array(
					'level'   => $level,
					'message' => $message,
					'extra'   => $extra,
				);
			}
		);

		return $context;
	}

	private function execute( array $config, ExecutionContext $context ): array {
		$method = new ReflectionMethod( WebhookPayload::class, 'executeFetch' );
		$method->setAccessible( true );

		return $method->invoke( new WebhookPayload(), $config, $context );
	}

	/**
	 * Write a tiny real PNG so MIME detection runs against actual bytes.
	 */
	private function writePng( string $name ): string {
		$path = trailingslashit( get_temp_dir() ) . $name;
		// 1x1 transparent PNG.
		file_put_contents( $path, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->temp_files[] = $path;

		return $path;
	}

	public function test_get_items_flattens_nested_wildcard_lists(): void {
		$elements = WebhookPayload::getItems( $this->nestedPayload(), 'entry.*.messaging.*' );

		$this->assertCount( 4, $elements );
		$this->assertSame( 'user-a', $elements[0]['sender']['id'] );
		$this->assertSame( 'user-d', $elements[3]['sender']['id'] );
	}

	public function test_get_items_expands_list_without_trailing_wildcard(): void {
		$this->assertCount( 2, WebhookPayload::getItems( $this->nestedPayload(), 'entry' ) );
		$this->assertCount( 2, WebhookPayload::getItems( $this->nestedPayload(), 'entry.0.messaging' ) );
		$this->assertCount( 4, WebhookPayload::getItems( $this->nestedPayload(), 'entry.*.messaging' ) );
	}

	public function test_get_items_reports_missing_path_and_empty_list_distinctly(): void {
		$this->assertNull( WebhookPayload::getItems( $this->nestedPayload(), 'changes.*' ) );
		$this->assertSame( array(), WebhookPayload::getItems( array( 'entry' => array() ), 'entry.*' ) );
	}

	public function test_fan_out_maps_relative_paths_and_identifiers_and_skips_missing_elements(): void {
		$logs   = array();
		$result = $this->execute( $this->fanOutConfig(), $this->context( $this->nestedPayload(), null, $logs ) );

		$this->assertCount( 2, $result['items'] );

		$first  = $result['items'][0];
		$second = $result['items'][1];

		$this->assertSame( 'user-a', $first['title'] );
		$this->assertSame( 'https://cdn.example.test/media/asset?id=1', $first['content'] );
		$this->assertSame( 'mid-001', $first['metadata']['message_id'] );
		$this->assertSame( 'user-a', $first['metadata']['sender_id'] );
		$this->assertSame( 'message:mid-001', $first['metadata']['item_identifier'] );
		$this->assertSame( 'messaging_webhook', $first['metadata']['source_type'] );

		$this->assertSame( 'user-d', $second['title'] );
		$this->assertSame( 'message:mid-003', $second['metadata']['item_identifier'] );

		$this->assertArrayNotHasKey( 'file_info', $first );
		$fanout_log = array_values( array_filter( $logs, static fn( $log ) => 'Webhook payload fan-out mapped elements' === $log['message'] ) );
		$this->assertSame( 2, $fanout_log[0]['extra']['skipped'] );
	}

	public function test_fan_out_with_no_surviving_elements_returns_empty(): void {
		$config = $this->fanOutConfig( array( 'content_path' => 'message.missing_field' ) );

		$this->assertSame( array(), $this->execute( $config, $this->context( $this->nestedPayload() ) ) );
	}

	public function test_fan_out_missing_element_path_fails_without_ignore_flag(): void {
		$this->expectException( \UnexpectedValueException::class );
		$this->execute( $this->fanOutConfig( array( 'ignore_missing_paths' => false ) ), $this->context( $this->nestedPayload() ) );
	}

	public function test_fan_out_missing_items_path_respects_ignore_flag(): void {
		$config = $this->fanOutConfig( array( 'items_path' => 'changes.*' ) );
		$this->assertSame( array(), $this->execute( $config, $this->context( $this->nestedPayload() ) ) );

		$this->expectException( \UnexpectedValueException::class );
		$this->execute( array_merge( $config, array( 'ignore_missing_paths' => false ) ), $this->context( $this->nestedPayload() ) );
	}

	public function test_root_prefix_reads_from_whole_payload(): void {
		$config = $this->fanOutConfig(
			array(
				'metadata'                 => array( 'object' => '$root.object' ),
				'item_identifier_template' => '{$root.object}:{message.mid}',
			)
		);

		$result = $this->execute( $config, $this->context( $this->nestedPayload() ) );

		$this->assertSame( 'account', $result['items'][0]['metadata']['object'] );
		$this->assertSame( 'account:mid-001', $result['items'][0]['metadata']['item_identifier'] );
	}

	public function test_single_item_behaviour_is_unchanged_without_items_path(): void {
		$payload = array(
			'repository'   => array( 'full_name' => 'Example/repo' ),
			'pull_request' => array(
				'number' => 7,
				'title'  => 'Title',
				'body'   => 'Body',
			),
		);
		$config  = array(
			'source_type'              => 'git_webhook',
			'title_path'               => 'pull_request.title',
			'content_path'             => 'pull_request.body',
			'metadata'                 => array( 'pull_number' => 'pull_request.number' ),
			'item_identifier_template' => '{repository.full_name}#{pull_request.number}',
		);

		$result = $this->execute( $config, $this->context( $payload ) );

		$this->assertSame(
			array(
				'items' => array(
					array(
						'title'    => 'Title',
						'content'  => 'Body',
						'metadata' => array(
							'source_type'     => 'git_webhook',
							'pull_number'     => 7,
							'item_identifier' => 'Example/repo#7',
						),
					),
				),
			),
			$result
		);
		$this->assertSame( WebhookPayload::mapPayloadToItem( $payload, $config ), $result['items'][0] );

		// A whole-payload missing path still skips the tick or fails loudly.
		$missing = array_merge( $config, array( 'content_path' => 'pull_request.missing' ) );
		$this->assertSame( array(), $this->execute( array_merge( $missing, array( 'ignore_missing_paths' => true ) ), $this->context( $payload ) ) );
		$this->expectException( \UnexpectedValueException::class );
		$this->execute( $missing, $this->context( $payload ) );
	}

	public function test_image_download_success_sets_file_info_and_engine_image(): void {
		$requested = array();
		$download  = function ( string $url, string $filename ) use ( &$requested ): array {
			$requested[] = array( $url, $filename );
			$path        = $this->writePng( $filename );
			return array(
				'path' => $path,
				'size' => filesize( $path ),
			);
		};

		$config = $this->fanOutConfig( array( 'image_url_path' => 'message.attachments.0.payload.url' ) );
		$result = $this->execute( $config, $this->context( $this->nestedPayload(), $download ) );

		$this->assertCount( 2, $requested );
		$this->assertSame( 'https://cdn.example.test/media/asset?id=1', $requested[0][0] );
		$this->assertStringStartsWith( 'webhook_image_', $requested[0][1] );
		$this->assertNotSame( $requested[0][1], $requested[1][1] );

		foreach ( $result['items'] as $item ) {
			$file_info = $item['file_info'];
			$this->assertSame( 'image/png', $file_info['mime_type'] );
			$this->assertFileExists( $file_info['file_path'] );
			$this->assertSame( filesize( $file_info['file_path'] ), $file_info['file_size'] );
			$this->assertSame( $file_info['file_path'], $item['metadata']['_engine_data']['image_file_path'] );
			$this->assertSame( 'image/png', wp_check_filetype( $file_info['file_path'] )['type'], 'Downloaded image path must carry an extension matching its MIME type.' );
		}

		// Extensionless CDN download was renamed to carry a .png extension.
		$this->assertStringEndsWith( '.png', $result['items'][0]['file_info']['file_path'] );
	}

	public function test_image_download_failure_keeps_item_without_image_and_warns(): void {
		$logs   = array();
		$config = $this->fanOutConfig( array( 'image_url_path' => 'message.attachments.0.payload.url' ) );
		$result = $this->execute( $config, $this->context( $this->nestedPayload(), null, $logs ) );

		$this->assertCount( 2, $result['items'] );
		foreach ( $result['items'] as $item ) {
			$this->assertArrayNotHasKey( 'file_info', $item );
			$this->assertArrayNotHasKey( '_engine_data', $item['metadata'] );
		}

		$warnings = array_filter( $logs, static fn( $log ) => 'warning' === $log['level'] );
		$this->assertCount( 2, $warnings );
	}

	public function test_image_url_path_ignores_non_http_values(): void {
		$payload = array(
			'title' => 'Hello',
			'image' => 'file:///etc/passwd',
		);
		$called  = false;
		$result  = $this->execute(
			array(
				'title_path'     => 'title',
				'image_url_path' => 'image',
			),
			$this->context(
				$payload,
				static function () use ( &$called ) {
					$called = true;
					return null;
				}
			)
		);

		$this->assertFalse( $called );
		$this->assertArrayNotHasKey( 'file_info', $result['items'][0] );
	}

	public function test_get_fetch_data_returns_one_packet_per_fanned_out_item(): void {
		$job_id = ( new Jobs() )->create_job(
			array(
				'source' => 'pipeline',
				'label'  => 'Webhook payload fan-out',
			)
		);
		$this->assertGreaterThan( 0, (int) $job_id );
		datamachine_set_engine_data( (int) $job_id, array( 'webhook_trigger' => array( 'payload' => $this->nestedPayload() ) ) );

		$config  = array_merge(
			$this->fanOutConfig(),
			array(
				'pipeline_id'  => 'direct',
				'flow_id'      => 'direct',
				'flow_step_id' => 'direct_webhook_payload_step',
			)
		);
		$packets = ( new WebhookPayload() )->get_fetch_data( 'direct', $config, (string) $job_id );

		$this->assertIsArray( $packets );
		$this->assertCount( 2, $packets, 'Fan-out must not be capped by the base max_items default of 1.' );
		$this->assertContainsOnlyInstancesOf( DataPacket::class, $packets );

		$identifiers = array_map(
			static function ( DataPacket $packet ): string {
				return $packet->addTo( array() )[0]['metadata']['item_identifier'];
			},
			$packets
		);
		$this->assertSame( array( 'message:mid-001', 'message:mid-003' ), $identifiers );
	}

	public function test_explicit_max_items_still_caps_fan_out(): void {
		$default = new ReflectionMethod( WebhookPayload::class, 'getDefaultMaxItems' );
		$default->setAccessible( true );
		$this->assertSame( 0, $default->invoke( new WebhookPayload() ) );

		$job_id = ( new Jobs() )->create_job(
			array(
				'source' => 'pipeline',
				'label'  => 'Webhook payload fan-out cap',
			)
		);
		datamachine_set_engine_data( (int) $job_id, array( 'webhook_trigger' => array( 'payload' => $this->nestedPayload() ) ) );

		$config  = array_merge(
			$this->fanOutConfig(),
			array(
				'pipeline_id'  => 'direct',
				'flow_id'      => 'direct',
				'flow_step_id' => 'direct_webhook_payload_cap_step',
				'max_items'    => 1,
			)
		);
		$packets = ( new WebhookPayload() )->get_fetch_data( 'direct', $config, (string) $job_id );

		$this->assertCount( 1, $packets );
	}

	public function test_settings_expose_items_and_image_paths(): void {
		$fields = WebhookPayloadSettings::get_fields();

		$this->assertArrayHasKey( 'items_path', $fields );
		$this->assertArrayHasKey( 'image_url_path', $fields );
		$this->assertSame( 0, $fields['max_items']['default'] );

		$sanitized = WebhookPayloadSettings::sanitize(
			array(
				'items_path'     => 'entry.*.messaging.*',
				'image_url_path' => 'message.attachments.0.payload.url',
				'title_path'     => '$root.object',
			)
		);
		$this->assertSame( 'entry.*.messaging.*', $sanitized['items_path'] );
		$this->assertSame( 'message.attachments.0.payload.url', $sanitized['image_url_path'] );
		$this->assertSame( '$root.object', $sanitized['title_path'] );
	}
}
