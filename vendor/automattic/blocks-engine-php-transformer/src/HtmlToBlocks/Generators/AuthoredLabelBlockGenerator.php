<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\SourceAttribute;

/** A RichText label host for the association that core/group cannot serialize. */
final class AuthoredLabelBlockGenerator
{
    public const LOCAL_NAME = 'authored-label';
    public const HOST_ATTRIBUTES = array('htmlFor' => 'for', 'id' => 'id', 'className' => 'class', 'style' => 'style');

    /** Whether the host keeps this source attribute. */
    public static function carries(string $name): bool
    {
        return in_array($name, self::HOST_ATTRIBUTES, true) || array() !== SourceAttribute::staticAttributes(array($name => ''));
    }

    /** @return array<string, mixed> */
    public function definition(string $namespace): array
    {
        $attributes = array();
        foreach (array('htmlFor', 'id', 'className', 'style', 'content') as $name) {
            $attributes[$name] = array('type' => 'string', 'default' => '');
        }
        $attributes['sourceAttributes'] = array('type' => 'object', 'default' => array());
        $script = EditorAsset::load('authored-label/index.js');
        return array(
            'name' => self::LOCAL_NAME,
            'block_json' => array(
                'apiVersion' => 3,
                'name' => $namespace . '/' . self::LOCAL_NAME,
                'title' => 'Control Label',
                'category' => 'text',
                'editorScript' => 'file:./index.js',
                'attributes' => $attributes,
                'supports' => array('html' => false),
            ),
            'assets' => array('index.js' => EditorScript::bind($script, $namespace . '/' . self::LOCAL_NAME, $attributes, array(
                '__HOST_ATTRIBUTES__' => json_encode(self::HOST_ATTRIBUTES, JSON_THROW_ON_ERROR),
                '__STATIC_POLICY__' => json_encode(SourceAttribute::staticPolicy(), JSON_THROW_ON_ERROR),
                '__BOOLEAN_ATTRIBUTES__' => json_encode(LayoutShellBlockGenerator::BOOLEAN_ATTRIBUTES, JSON_THROW_ON_ERROR),
            ), attributeJsonFlags: 0)),
            'script_dependencies' => array('index.js' => array('wp-blocks', 'wp-block-editor', 'wp-element')),
        );
    }

    /** @param array<string, mixed> $attrs */
    public function markup(array $attrs): string
    {
        $html = '<label';
        foreach (self::HOST_ATTRIBUTES as $key => $name) {
            if ('' !== (string) ($attrs[$key] ?? '')) {
                $html .= ' ' . $name . '="' . htmlspecialchars((string) $attrs[$key], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            }
        }
        $source = SourceAttribute::staticAttributes(ArrayField::array($attrs, 'sourceAttributes'), array_values(self::HOST_ATTRIBUTES));
        return $html . SourceDom::htmlAttributeString($source) . '>' . ($attrs['content'] ?? '') . '</label>';
    }
}
