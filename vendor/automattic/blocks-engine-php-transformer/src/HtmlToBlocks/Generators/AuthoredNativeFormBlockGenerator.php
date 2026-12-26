<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;
use Automattic\BlocksEngine\PhpTransformer\Support\UrlSafety;

/** Builds the editable companion that owns static browser-native forms. */
final class AuthoredNativeFormBlockGenerator
{
    public const LOCAL_NAME = 'authored-native-form';

    /** @return array<string, mixed> */
    public function blockJson(string $namespace): array
    {
        return array(
            'apiVersion' => 3,
            'name' => $namespace . '/' . self::LOCAL_NAME,
            'title' => 'Native Form',
            'category' => 'widgets',
            'description' => 'An editable browser-native form.',
            'editorScript' => 'file:./index.js',
            'attributes' => array(
                'action' => array( 'type' => 'string', 'default' => '' ),
                'method' => array( 'type' => 'string', 'default' => 'get' ),
                'methodDeclared' => array( 'type' => 'boolean', 'default' => false ),
                'className' => array( 'type' => 'string', 'default' => '' ),
                'id' => array( 'type' => 'string', 'default' => '' ),
                'name' => array( 'type' => 'string', 'default' => '' ),
                'ariaLabel' => array( 'type' => 'string', 'default' => '' ),
                'target' => array( 'type' => 'string', 'default' => '' ),
                'autocomplete' => array( 'type' => 'string', 'default' => '' ),
                'noValidate' => array( 'type' => 'boolean', 'default' => false ),
            ),
            'supports' => array( 'html' => false ),
        );
    }

    /** @return array<string, string> */
    public function assets(string $namespace): array
    {
        $script = EditorAsset::load('authored-native-form/index.js');

        return array( 'index.js' => EditorScript::bind($script, $namespace . '/' . self::LOCAL_NAME, $this->blockJson($namespace)['attributes']) );
    }

    /** @param array<string, mixed> $attrs @return array{opening: string, closing: string} */
    public function markup(array $attrs): array
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<form';
        foreach ( array( 'action', 'className', 'id', 'name', 'ariaLabel', 'target', 'autocomplete' ) as $key ) {
            $value = (string) ($attrs[$key] ?? '');
            if ( 'action' === $key ) {
                $value = UrlSafety::sanitize($value, formAction: true);
            }
            if ( '' !== $value ) {
                $html .= ' ' . ( 'className' === $key ? 'class' : ( 'ariaLabel' === $key ? 'aria-label' : $key ) ) . '="' . $escape($value) . '"';
            }
        }
        if ( ! empty($attrs['methodDeclared']) ) {
            $html .= ' method="' . ( 'post' === ($attrs['method'] ?? '') ? 'post' : 'get' ) . '"';
        }
        if ( ! empty($attrs['noValidate']) ) {
            $html .= ' novalidate';
        }
        return array( 'opening' => $html . '>', 'closing' => '</form>' );
    }

    /** @return array<string, mixed> */
    public function definition(string $namespace): array
    {
        return array( 'name' => self::LOCAL_NAME, 'block_json' => $this->blockJson($namespace), 'script_dependencies' => array( 'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element' ) ), 'assets' => $this->assets($namespace) );
    }
}
