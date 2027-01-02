<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;

/** Builds the editable companion for browser-native select controls. */
final class AuthoredSelectBlockGenerator
{
    public const LOCAL_NAME = 'authored-select';

    /** @return array<string,mixed> */
    public function blockJson(string $namespace): array
    {
        $attributes = array();
        foreach (array('id', 'name', 'form', 'size', 'ariaLabel', 'ariaLabelledby', 'placeholder', 'className', 'style', 'label', 'labelMarkup', 'labelClassName', 'labelStyle', 'selectedSummary') as $name) $attributes[$name] = array('type' => 'string', 'default' => '');
        foreach (array('required', 'disabled', 'multiple') as $name) $attributes[$name] = array('type' => 'boolean', 'default' => false);
        $attributes['options'] = array('type' => 'array', 'default' => array());
        $attributes['dataAttributes'] = array('type' => 'object', 'default' => array());
        return array('apiVersion' => 3, 'name' => $namespace . '/' . self::LOCAL_NAME, 'title' => 'Select Field', 'category' => 'widgets',
            'description' => 'An editable native select field.', 'editorScript' => 'file:./index.js', 'viewScript' => 'file:./view.js', 'style' => 'file:./style.css',
            'attributes' => $attributes, 'supports' => array('html' => false));
    }

    /** @return array<string,string> */
    public function assets(string $namespace): array
    {
        $script = EditorAsset::load('authored-select/index.js');
        $script = AuthoredFormLabelEditorScript::synchronize($script);
        return array('index.js' => EditorScript::bind($script, $namespace . '/' . self::LOCAL_NAME, $this->blockJson($namespace)['attributes'], array('__CONTROL_HELPERS__' => AuthoredControlState::editorHelpers())),
            'style.css' => '.wp-block-group.blocks-engine-authored-select-wrapper{display:contents}');
    }

    /** @param array<string,mixed> $attrs */
    public function markup(array $attrs): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<select';
        foreach (array('id', 'name', 'form', 'size', 'ariaLabel', 'ariaLabelledby', 'placeholder', 'className', 'style') as $key) if ('' !== (string) ($attrs[$key] ?? '')) {
            $html .= ' ' . (array('className' => 'class', 'ariaLabel' => 'aria-label', 'ariaLabelledby' => 'aria-labelledby')[$key] ?? $key) . '="' . $escape($attrs[$key]) . '"';
        }
        foreach (array('required', 'disabled', 'multiple') as $key) if (!empty($attrs[$key])) $html .= ' ' . $key;
        $html .= AuthoredControlState::dataMarkup($attrs) . AuthoredControlState::markup('select', $attrs) . '>';
        $group = 0;
        foreach ($attrs['options'] ?? array() as $option) {
            if (!is_array($option) || (!array_key_exists('initialSelected', $option) && '' === trim((string) ($option['label'] ?? '')))) continue;
            $next = $option['group']['index'] ?? 0;
            if ($next !== $group) {
                if ($group) $html .= '</optgroup>';
                if ($next) $html .= '<optgroup label="' . $escape($option['group']['label']) . '"' . (!empty($option['group']['disabled']) ? ' disabled' : '') . '>';
                $group = $next;
            }
            $value = $option['value'] ?? $option['label'];
            $html .= '<option' . (false === ($option['valueDeclared'] ?? true) ? '' : ' value="' . $escape($value) . '"')
                . (!empty($option['selected']) ? ' selected' : '') . (!empty($option['disabled']) ? ' disabled' : '') . '>' . $escape($option['label']) . '</option>';
        }
        if ($group) $html .= '</optgroup>';
        $html .= '</select>';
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
