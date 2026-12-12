<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedChoiceGroupScript;

/** Defines the editable companion block for captured choice transitions. */
final class CapturedChoiceGroupBlockGenerator
{
    public const LOCAL_NAME = 'captured-choice-group';

    /** @return array<string, mixed> */
    public function definition(string $blockName): array
    {
        $attributes = array(
            'tagName' => array('type' => 'string', 'default' => 'div'),
            'anchor' => array('type' => 'string', 'default' => ''),
            'className' => array('type' => 'string', 'default' => ''),
            'ariaLabel' => array('type' => 'string', 'default' => ''),
            'config' => array('type' => 'string', 'default' => '{}'),
        );
        $editor = EditorAsset::load('captured-choice-group/index.js');


        return array(
            'name' => self::LOCAL_NAME,
            'block_json' => array(
                'apiVersion' => 3,
                'name' => $blockName,
                'title' => 'Choice Group',
                'category' => 'widgets',
                'description' => 'Editable choice controls with captured, replayable state transitions.',
                'editorScript' => 'file:./index.js',
                'viewScript' => 'file:./view.js',
                'attributes' => $attributes,
                'supports' => array('html' => false, 'customClassName' => false, 'anchor' => true),
            ),
            'assets' => array(
                'index.js' => EditorScript::bind($editor, $blockName, $attributes),
            ),
            'view_js' => AuthoredControlState::viewScript() . "\n" . CapturedChoiceGroupScript::viewScript(),
            'script_dependencies' => array('index.js' => array('wp-blocks', 'wp-block-editor', 'wp-element')),
        );
    }
}
