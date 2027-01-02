<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

/** Builds a bounded List View carrier for exact source wrapper chains. */
final class LayoutShellBlockGenerator
{
    /** @var list<string> */
    public const BOOLEAN_ATTRIBUTES = array(
        'async', 'autofocus', 'autoplay', 'checked', 'controls', 'defer', 'disabled', 'hidden',
        'inert', 'loop', 'multiple', 'muted', 'nomodule', 'open', 'readonly', 'required', 'selected',
    );

    /**
     * Editor-only marker on the node that carries the shell's inner blocks.
     *
     * `useInnerBlocksProps()` adds `block-editor-block-list__layout`, which
     * Gutenberg's `content.css` styles `position:relative`. Like the
     * `block-editor-block-list__block` class that `sourceBlockProps()` drops
     * from the outer wrapper, that default would make a source wrapper that
     * is static on the frontend the containing block of its absolutely
     * positioned children in the canvas. Gutenberg's in-between inserter
     * reads the layout class, so it stays; this marker lets
     * {@see self::EDITOR_INNER_BLOCKS_CARRIER_CSS} restore the wrapper's own
     * box behaviour instead. The marker never reaches saved markup.
     */
    public const INNER_BLOCKS_CARRIER_CLASS = 'blocks-engine-layout-shell-inner-blocks';

    /**
     * Cancels Gutenberg's `.block-editor-block-list__layout{position:relative}`
     * on the shell's inner-blocks carrier. Two classes outrank that one-class
     * default whatever the load order, and stay below every editor position
     * copy of authored CSS (`:root .editor-styles-wrapper …`, see
     * AuthorStylesheetProjector::editorOverrideRules()) and inline styles, so
     * an authored position on the wrapper still wins in the canvas.
     */
    public const EDITOR_INNER_BLOCKS_CARRIER_CSS = '.block-editor-block-list__layout.' . self::INNER_BLOCKS_CARRIER_CLASS . '{position:static}';

    public static function isBooleanAttribute(string $name): bool
    {
        return in_array(strtolower($name), self::BOOLEAN_ATTRIBUTES, true);
    }

    /** @return array<string, mixed> */
    public function definition(string $blockName): array
    {
        static $definitions = array();
        if (isset($definitions[$blockName])) return $definitions[$blockName];
        $script = EditorAsset::load('layout-shell/index.js');
        return $definitions[$blockName] = array(
            'name' => 'layout-shell',
            'block_json' => array(
                'apiVersion' => 3,
                'name' => $blockName,
                'title' => 'Layout Shell',
                'category' => 'design',
                'editorScript' => 'file:./index.js',
                'attributes' => array('wrappers' => array('type' => 'array', 'default' => array())),
                'supports' => array('html' => false, 'reusable' => false, 'renaming' => false),
            ),
            'assets' => array('index.js' => EditorScript::bind($script, $blockName, placeholders: array(
                '__BOOLEAN_ATTRIBUTES__' => json_encode(array_fill_keys(self::BOOLEAN_ATTRIBUTES, true), JSON_THROW_ON_ERROR),
                '__VIEWPORT_ENTRANCE__' => json_encode(CaptureEvidence::VIEWPORT_ENTRANCE, JSON_THROW_ON_ERROR),
                '__INNER_BLOCKS_CARRIER_CLASS__' => json_encode(self::INNER_BLOCKS_CARRIER_CLASS, JSON_THROW_ON_ERROR),
            ))),
            'script_dependencies' => array('index.js' => array('wp-blocks', 'wp-block-editor', 'wp-element')),
        );
    }
}
