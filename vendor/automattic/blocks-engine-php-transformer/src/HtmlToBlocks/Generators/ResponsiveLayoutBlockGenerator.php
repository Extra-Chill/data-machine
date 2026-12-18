<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;

/** Builds the bounded companion block for captured static layout markup. */
final class ResponsiveLayoutBlockGenerator
{
    use \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\GeneratedBlockDefinition;

    public const LOCAL_NAME = 'responsive-layout';
    public const RENDERER = 'blocks-engine/responsive-layout/v1';

    /** @return array<string, mixed> */
    public function blockJson(string $namespace): array
    {
        return array(
            'apiVersion' => 3,
            'blocksEngine' => \Automattic\BlocksEngine\PhpTransformer\Contract\GeneratedBlockEditingSurface::RAW_HTML,
            'name' => $namespace . '/' . self::LOCAL_NAME,
            'title' => 'Responsive Layout',
            'category' => 'design',
            'description' => 'An editable captured static layout boundary.',
            'editorScript' => 'file:./index.js',
            'attributes' => array(
                'content' => array( 'type' => 'string', 'default' => '', 'role' => 'content' ),
            ),
            'supports' => array( 'html' => false ),
        );
    }

    /** @return array<string, string> */
    public function assets(string $blockName): array
    {
        $script = EditorAsset::load('responsive-layout/index.js');

        return array( 'index.js' => EditorScript::bind(RawHtmlEditorRoot::script($script), $blockName) );
    }

}
