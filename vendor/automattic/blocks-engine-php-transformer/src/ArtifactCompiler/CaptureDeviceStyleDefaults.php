<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/**
 * Activates the default device's stylesheets in documents that arrive without
 * a device-selection script.
 *
 * A device-selected capture keeps every device stylesheet inert
 * (`media="not all"`) and relies on its head selection script to activate the
 * chosen device's sheets at their source media. An importer that drops
 * untrusted scripts may remove that script before compilation. Nothing in the
 * document can then activate the inert sheets, so the import would render
 * without the stylesheets the source always applies.
 *
 * When a document has device stylesheets but no selection script, the default
 * (desktop) device's sheets get their source media back and lose the device
 * markers, the same default the editor canvas uses. Other devices' sheets keep
 * their inert media. A document that still has its selection script is left
 * alone, because the runtime chooses the device.
 */
final class CaptureDeviceStyleDefaults
{
    public const DEFAULT_DEVICE = 'desktop';

    /**
     * @param array<int,array<string,mixed>> $files
     * @param callable(array<string,mixed>,string):string $content Reads a file's text payload.
     * @return array<int,array<string,mixed>>
     */
    public static function complete(array $files, callable $content): array
    {
        foreach ($files as $index => $file) {
            $path = ArtifactPath::safeRelativePath((string) ($file['path'] ?? ''));
            if ('' === $path || !preg_match('/\.html?$/i', $path)) continue;
            $html = $content($file, $path);
            if (false === stripos($html, CaptureEvidence::DEVICE_STYLE)) continue;
            $resolved = self::resolved($html);
            if ($resolved !== $html) $files[$index] = ArtifactNormalizer::withTextPayload($file, $resolved);
        }
        return $files;
    }

    private static function resolved(string $html): string
    {
        foreach (HtmlTagScanner::scan($html, 'script') as $script) {
            if (array_key_exists(CaptureEvidence::DEVICE_SELECTION, HtmlTagScanner::attributes($script['tag']))) return $html;
        }
        $replacements = array();
        foreach (array('style', 'link') as $name) {
            foreach (HtmlTagScanner::scan($html, $name) as $element) {
                $attributes = HtmlTagScanner::attributes($element['tag']);
                $devices = preg_split('/\s+/', trim($attributes[CaptureEvidence::DEVICE_STYLE] ?? '')) ?: array();
                if (!in_array(self::DEFAULT_DEVICE, $devices, true) || !array_key_exists(CaptureEvidence::SOURCE_MEDIA, $attributes)) continue;
                $media = trim($attributes[CaptureEvidence::SOURCE_MEDIA]);
                unset($attributes[CaptureEvidence::DEVICE_STYLE], $attributes[CaptureEvidence::SOURCE_MEDIA], $attributes['media']);
                if ('' !== $media) $attributes['media'] = $media;
                $tag = '<' . $name;
                foreach ($attributes as $attribute => $value) $tag .= ' ' . $attribute . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '"';
                $replacements[$element['offset']] = array(strlen($element['tag']), $tag . '>');
            }
        }
        krsort($replacements);
        foreach ($replacements as $offset => [$length, $tag]) $html = substr_replace($html, $tag, $offset, $length);
        return $html;
    }
}
