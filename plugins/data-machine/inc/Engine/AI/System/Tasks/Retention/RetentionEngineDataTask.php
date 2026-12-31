<?php

namespace DataMachine\Engine\AI\System\Tasks\Retention;

defined( 'ABSPATH' ) || exit;

class RetentionEngineDataTask extends RetentionTask {

	public function getTaskType(): string {
		return RetentionCleanup::TASK_ENGINE_DATA;
	}

	public static function getTaskMeta(): array {
		return array(
			'label'           => 'Retention: terminal-job engine_data',
			'description'     => 'Sheds runtime-only engine_data more than one hour after successful completion for jobs created in the last two days. Older jobs keep remaining data until row retention.',
			'setting_key'     => 'retention_engine_data_enabled',
			'default_enabled' => true,
			'supports_run'    => true,
		);
	}

	protected function runRetentionCleanup(): array {
		return RetentionCleanup::cleanupEngineData();
	}
}
