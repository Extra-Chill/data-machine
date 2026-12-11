<?php
/**
 * Regression test for the Instagram OAuth Page webhook subscription fields.
 *
 * @package DataMachineSocials\Tests\Unit\Handlers\Instagram
 */

namespace DataMachineSocials\Tests\Unit\Handlers\Instagram;

use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use WP_UnitTestCase;

class InstagramPageSubscriptionFieldsTest extends WP_UnitTestCase {

	public function test_page_subscription_uses_graph_field_names(): void {
		$this->assertSame(
			array( 'messages', 'messaging_postbacks', 'message_reads', 'message_reactions' ),
			InstagramAuth::PAGE_SUBSCRIBED_FIELDS
		);
	}
}
