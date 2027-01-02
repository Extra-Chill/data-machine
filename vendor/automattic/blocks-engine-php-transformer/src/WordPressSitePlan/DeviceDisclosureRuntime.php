<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/**
 * A section one device folds behind a toggle and the others show in the open.
 *
 * One core/details stores the section for every device. The device-visibility
 * stylesheet hides its toggle where the source has none. Whether a details
 * element is open is an attribute, which no stylesheet can set, so a script
 * right behind the element sets it for the selected device before it paints.
 */
final class DeviceDisclosureRuntime
{
    public static function source(): string
    {
        return strtr(<<<'PHP'
add_filter( 'render_block_core/details', static function ( string $content, array $block ): string {
    $device = $block['attrs']['metadata']['__KEY__'] ?? null;
    if ( ! is_string( $device ) || 1 !== preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $device ) ) return $content;
    // The script leaves no element behind that a source `:last-child` rule could meet.
    return rtrim( $content ) . trim( wp_get_inline_script_tag( "(function(s){var d=s.previousElementSibling;if(d)d.open=(document.documentElement.getAttribute('__SELECTED__')||'desktop')!=='" . $device . "';s.remove();})(document.currentScript);" ) );
}, 10, 2 );
PHP, array('__KEY__' => RenderMetadataVocabulary::DEVICE_DISCLOSURE, '__SELECTED__' => CaptureEvidence::SELECTED_DOCUMENT));
    }
}
