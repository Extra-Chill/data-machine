<?php
/** Permission for users to manage their own mail and calendar connections. @package DataMachineBusiness */

namespace DataMachineBusiness\OAuth;

use DataMachine\Abilities\PermissionHelper;

defined( 'ABSPATH' ) || exit;

final class ConnectionOwner {

	public static function can_connect(): bool {
		return ! PermissionHelper::get_acting_agent_id() && get_current_user_id() > 0
			&& get_current_user_id() === PermissionHelper::acting_user_id()
			&& ( PermissionHelper::can( 'use_tools' ) || PermissionHelper::can_manage() );
	}
}
