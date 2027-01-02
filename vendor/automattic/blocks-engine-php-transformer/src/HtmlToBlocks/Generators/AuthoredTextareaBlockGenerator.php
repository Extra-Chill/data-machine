<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;

/** Builds the editable companion for browser-native textarea controls. */
final class AuthoredTextareaBlockGenerator
{
    public const LOCAL_NAME = 'authored-textarea';

    /** @return array<string,mixed> */
    public function blockJson(string $namespace): array
    {
        $attributes = array();
        foreach (array('id', 'name', 'form', 'value', 'placeholder', 'ariaLabel', 'className', 'style', 'rows', 'cols', 'maxLength', 'label', 'labelMarkup', 'labelClassName', 'labelStyle') as $name) $attributes[$name] = array('type' => 'string', 'default' => '');
        foreach (array('required', 'disabled', 'readOnly') as $name) $attributes[$name] = array('type' => 'boolean', 'default' => false);
        $attributes['initialValue'] = array('type' => 'string');
        $attributes['dataAttributes'] = array('type' => 'object', 'default' => array());
        return array('apiVersion' => 3, 'name' => $namespace . '/' . self::LOCAL_NAME, 'title' => 'Textarea Field', 'category' => 'widgets',
            'description' => 'An editable native textarea field.', 'editorScript' => 'file:./index.js', 'viewScript' => 'file:./view.js',
            'attributes' => $attributes, 'supports' => array('html' => false));
    }

    /** @return array<string,string> */
    public function assets(string $namespace): array
    {
        $script = EditorAsset::load('authored-textarea/index.js');
        $script = AuthoredFormLabelEditorScript::synchronize($script);
        return array('index.js' => EditorScript::bind($script, $namespace . '/' . self::LOCAL_NAME, $this->blockJson($namespace)['attributes'], array('__CONTROL_HELPERS__' => AuthoredControlState::editorHelpers())));
    }

    /** @param array<string,mixed> $attrs */
    public function markup(array $attrs): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<textarea';
        foreach (array('id', 'name', 'form', 'placeholder', 'ariaLabel', 'className', 'style', 'rows', 'cols', 'maxLength') as $key) if ('' !== (string) ($attrs[$key] ?? '')) {
            $html .= ' ' . (array('className' => 'class', 'ariaLabel' => 'aria-label', 'maxLength' => 'maxlength')[$key] ?? $key) . '="' . $escape($attrs[$key]) . '"';
        }
        foreach (array('required', 'disabled', 'readOnly') as $key) if (!empty($attrs[$key])) $html .= ' ' . ('readOnly' === $key ? 'readonly' : $key);
        $value = $attrs['value'] ?? '';
        $html .= AuthoredControlState::dataMarkup($attrs) . AuthoredControlState::markup('textarea', $attrs) . '>' . (str_starts_with($value, "\n") ? "\n" : '') . $escape($value) . '</textarea>';
        if (!empty($attrs['label'])) $html = '<label' . (!empty($attrs['labelClassName']) ? ' class="' . $escape($attrs['labelClassName']) . '"' : '')
            . (!empty($attrs['labelStyle']) ? ' style="' . $escape($attrs['labelStyle']) . '"' : '') . '>' . ($attrs['labelMarkup'] ?? '') . (empty($attrs['labelMarkup']) ? $escape($attrs['label']) : '') . $html . '</label>';
        return $html;
    }

    /** @return array<string,mixed> */
    public function definition(string $namespace): array
    {
        return array('name' => self::LOCAL_NAME, 'block_json' => $this->blockJson($namespace),
            'script_dependencies' => array('index.js' => array('wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-rich-text')),
            'assets' => $this->assets($namespace), 'view_js' => AuthoredControlState::viewScript());
    }
}
