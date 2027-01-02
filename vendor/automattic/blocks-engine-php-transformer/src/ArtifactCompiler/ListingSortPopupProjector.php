<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\ListingSortPopupLowering;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;

/** Records which popups offer orderings before the dialog projections release or rebuild them. */
final class ListingSortPopupProjector
{
    /**
     * @param array<int, array<string, mixed>> $files
     * @return array<int, array<string, mixed>>
     */
    public function project(array $files): array
    {
        foreach ( $files as $index => $file ) {
            $content = $file['content'] ?? null;
            if ( ! is_string($content) || 1 !== preg_match('/\.html?$/i', ArrayField::string($file, 'path'))
                || 1 !== preg_match('/\b(?:aria-controls|commandfor|popovertarget)\s*=/i', $content)
                || 1 !== preg_match('/\brole\s*=\s*["\']?(?:option|menuitem)|\btype\s*=\s*["\']?radio/i', $content) ) {
                continue;
            }
            $document = HtmlSerialization::parseFragment($content);
            $root = $document->documentElement;
            $output = null !== $root && ListingSortPopupLowering::record($root) ? HtmlSerialization::documentHtml($document) : null;
            if ( is_string($output) ) {
                $files[$index] = ArtifactNormalizer::withTextPayload($file, $output);
            }
        }

        return $files;
    }
}
