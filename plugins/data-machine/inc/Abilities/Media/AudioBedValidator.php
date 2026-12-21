<?php
/**
 * MediaValidator for video render soundtrack attachments.
 *
 * @package DataMachine\Abilities\Media
 */

namespace DataMachine\Abilities\Media;

use DataMachine\Core\FilesRepository\MediaValidator;

defined( 'ABSPATH' ) || exit;

final class AudioBedValidator extends MediaValidator {
	protected function supported_mime_types(): array {
		return array( 'audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/wav', 'audio/x-wav', 'audio/vnd.wave', 'audio/ogg', 'audio/flac', 'audio/x-flac', 'video/mp4' );
	}

	protected function media_label(): string {
		return 'Audio bed';
	}
}
