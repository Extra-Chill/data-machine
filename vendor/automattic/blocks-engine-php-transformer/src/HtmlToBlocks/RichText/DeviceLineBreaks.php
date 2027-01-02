<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

/**
 * Carries the device condition of a line break inside RichText.
 *
 * A responsive capture marks a break that only one device shows with a
 * device class (`<br class="data-blocks-engine-capture-mobile-only">`). Core
 * RichText keeps no attribute on a line break: the editor loads it as a bare
 * break, so both devices' breaks show and the text gains lines, and saving
 * from the editor drops the class from the post for good. A RichText format
 * element keeps its class, so the device class moves onto the engine's
 * neutral carrier around the break (`<mark role="none">` with a transparent
 * background and inherited color). The device sheet hides the carrier, and
 * with it the break, exactly where it hid the break.
 */
final class DeviceLineBreaks
{
    private const CARRIER_STYLE = 'background-color:transparent;color:inherit';

    public static function carry(string $content): string
    {
        if ( ! str_contains($content, '<br') ) {
            return $content;
        }
        $marked = false;
        foreach ( array( CaptureEvidence::DESKTOP_ONLY_CLASS, CaptureEvidence::MOBILE_ONLY_CLASS, EngineMarker::DEVICE_ONLY_CLASS_PREFIX, EngineMarker::DEVICE_HIDE_CLASS_PREFIX ) as $class ) {
            $marked = $marked || str_contains($content, $class);
        }
        if ( ! $marked ) {
            return $content;
        }

        return preg_replace_callback(
            '/<br\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i',
            static function (array $match): string {
                if ( 1 !== preg_match('/\sclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`\/]+))/i', $match[1], $class) ) {
                    return $match[0];
                }
                $tokens = preg_split('/\s+/', trim(html_entity_decode(($class[1] ?? '') . ($class[2] ?? '') . ($class[3] ?? ''), ENT_QUOTES | ENT_HTML5)), -1, PREG_SPLIT_NO_EMPTY) ?: array();
                $device = array_values(array_filter($tokens, self::isDeviceClass(...)));
                if ( array() === $device ) {
                    return $match[0];
                }

                return '<mark class="' . htmlspecialchars(implode(' ', $device), ENT_QUOTES) . '" role="none" style="' . self::CARRIER_STYLE . '"><br></mark>';
            },
            $content
        ) ?? $content;
    }

    private static function isDeviceClass(string $class): bool
    {
        return CaptureEvidence::isDeviceIslandClass($class)
            || 1 === preg_match('/^(?:' . preg_quote(EngineMarker::DEVICE_ONLY_CLASS_PREFIX, '/') . '|' . preg_quote(EngineMarker::DEVICE_HIDE_CLASS_PREFIX, '/') . ')[a-z][a-z0-9_-]{0,63}$/D', $class);
    }
}
