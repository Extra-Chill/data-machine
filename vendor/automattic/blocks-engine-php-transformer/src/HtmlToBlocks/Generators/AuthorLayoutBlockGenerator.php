<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;

/** Builds the editable companion block for source CSS-owned layout islands. */
final class AuthorLayoutBlockGenerator
{
    public const LOCAL_NAME = 'author-layout';

    /** @return array<string, mixed> */
    public function blockJson(string $namespace): array
    {
        return array(
            'apiVersion' => 3,
            'name' => $namespace . '/' . self::LOCAL_NAME,
            'title' => 'Author Layout',
            'category' => 'design',
            'description' => 'An editable semantic container whose layout remains owned by author CSS.',
            'editorScript' => 'file:./index.js',
            'attributes' => array(
                'anchor' => array( 'type' => 'string', 'default' => '' ),
                'className' => array( 'type' => 'string', 'default' => '' ),
                'content' => array( 'type' => 'string', 'default' => '' ),
                'contentMode' => array( 'type' => 'string', 'default' => 'inner-blocks' ),
                'sourceAttributes' => array( 'type' => 'object', 'default' => array() ),
                'tagName' => array( 'type' => 'string', 'default' => 'div' ),
                'url' => array( 'type' => 'string', 'default' => '' ),
            ),
            'supports' => array(
                'html' => false,
                'layout' => false,
                'spacing' => array( 'blockGap' => false ),
            ),
        );
    }

    /** @return array<string, string> */
    public function assets(string $namespace): array
    {
        $script = EditorAsset::load('author-layout/index.js');

        return array(
            'index.js' => EditorScript::bind($script, $namespace . '/' . self::LOCAL_NAME, $this->blockJson($namespace)['attributes']),
        );
    }

    /** @return array<string, mixed> */
    public function definition(string $namespace): array
    {
        return array( 'name' => self::LOCAL_NAME, 'block_json' => $this->blockJson($namespace), 'script_dependencies' => array( 'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-element' ) ), 'assets' => $this->assets($namespace) );
    }
}
