<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\SourceAttribute;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/** Builds the editable companion for browser-native input controls. */
final class AuthoredInputBlockGenerator
{
    public const LOCAL_NAME = 'authored-input';
    private const INDICATOR_TAGS = array('progress', 'meter', 'output');
    /** Block attribute keys in the order the host serializes them. */
    private const INDICATOR_KEYS = array('id', 'value', 'ariaLabel', 'className', 'style', 'min', 'max', 'low', 'high', 'optimum');
    private const INPUT_KEYS = array('type', 'id', 'name', 'form', 'value', 'placeholder', 'ariaLabel', 'className', 'style', 'min', 'max', 'step', 'size');
    private const IMAGE_KEYS = array('src', 'alt', 'width', 'height', 'title');
    private const BOOLEAN_KEYS = array('required', 'disabled', 'readOnly', 'checked');
    private const HTML_NAMES = array('className' => 'class', 'ariaLabel' => 'aria-label', 'readOnly' => 'readonly');

    /** Whether an element is one this block can host. */
    public static function hosts(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array('input', ...self::INDICATOR_TAGS), true);
    }

    /** Whether the host always keeps this source attribute. A data attribute of an input is kept only for a script's target. */
    public static function carries(DOMElement $control, string $name): bool
    {
        if (in_array(strtolower($control->tagName), self::INDICATOR_TAGS, true)) {
            $keys = self::INDICATOR_KEYS;
            if (array() !== SourceAttribute::staticAttributes(array($name => ''))) return true;
        } else {
            $keys = array_merge(self::INPUT_KEYS, self::BOOLEAN_KEYS, 'image' === FormControlClassifier::controlType($control) ? self::IMAGE_KEYS : array());
        }
        return in_array($name, array_map(static fn (string $key): string => self::HTML_NAMES[$key] ?? $key, $keys), true);
    }

    /** @return array<string,mixed> */
    public function blockJson(string $namespace): array
    {
        $attributes = array();
        foreach (array('tagName', 'fallbackText', 'low', 'high', 'optimum', 'type', 'id', 'name', 'form', 'value', 'placeholder', 'ariaLabel', 'className', 'style', 'min', 'max', 'step', 'size', 'src', 'alt', 'width', 'height', 'title', 'label', 'labelMarkup', 'labelId', 'labelClassName', 'labelStyle') as $name) {
            $attributes[$name] = array('type' => 'string', 'default' => 'type' === $name ? 'text' : '');
        }
        foreach (array('required', 'disabled', 'readOnly', 'checked', 'valueDeclared', 'indeterminate', 'labelAfterControl') as $name) $attributes[$name] = array('type' => 'boolean', 'default' => false);
        $attributes['indicatorAttributes'] = array('type' => 'object', 'default' => array());
        $attributes['initialValue'] = array('type' => 'string');
        $attributes['initialChecked'] = array('type' => 'boolean');
        $attributes['dataAttributes'] = array('type' => 'object', 'default' => array());
        return array('apiVersion' => 3, 'name' => $namespace . '/' . self::LOCAL_NAME, 'title' => 'Input Field', 'category' => 'widgets',
            'description' => 'An editable native input field.', 'editorScript' => 'file:./index.js', 'viewScript' => 'file:./view.js',
            'attributes' => $attributes, 'supports' => array('html' => false));
    }

    /** @return array<string,string> */
    public function assets(string $namespace): array
    {
        $script = EditorAsset::load('authored-input/index.js');
        $script = AuthoredFormLabelEditorScript::synchronize($script);
        return array('index.js' => EditorScript::bind($script, $namespace . '/' . self::LOCAL_NAME, $this->blockJson($namespace)['attributes'], array(
            '__CONTROL_HELPERS__' => AuthoredControlState::editorHelpers(),
            '__INDICATOR_POLICY__' => json_encode(SourceAttribute::staticPolicy(), JSON_THROW_ON_ERROR),
        )));
    }

    /** @param array<string,mixed> $attrs */
    public function markup(array $attrs): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        if (in_array($attrs['tagName'] ?? '', self::INDICATOR_TAGS, true)) {
            $tag = $attrs['tagName'];
            $html = '<' . $tag;
            foreach (self::INDICATOR_KEYS as $key) {
                $value = (string) ($attrs[$key] ?? '');
                if ('' !== $value) $html .= ' ' . (self::HTML_NAMES[$key] ?? $key) . '="' . $escape($value) . '"';
            }
            $source = SourceAttribute::staticAttributes(ArrayField::array($attrs, 'indicatorAttributes'));
            return $html . SourceDom::htmlAttributeString($source) . '>' . $escape($attrs['fallbackText'] ?? '') . '</' . $tag . '>';
        }
        $html = '<input';
        foreach (array_merge(self::INPUT_KEYS, self::IMAGE_KEYS) as $key) {
            if ('value' === $key && 'file' === ($attrs['type'] ?? '')) continue;
            $value = (string) ($attrs[$key] ?? '');
            if ('' !== $value || ('value' === $key && !empty($attrs['valueDeclared']))) $html .= ' ' . (self::HTML_NAMES[$key] ?? $key) . '="' . $escape($value) . '"';
        }
        $html .= AuthoredControlState::dataMarkup($attrs);
        foreach (self::BOOLEAN_KEYS as $key) if (!empty($attrs[$key])) $html .= ' ' . (self::HTML_NAMES[$key] ?? $key);
        $html .= AuthoredControlState::markup('input', $attrs) . '>';
        if (!empty($attrs['label'])) {
            $label = !empty($attrs['labelMarkup']) ? (string) $attrs['labelMarkup'] : $escape($attrs['label']);
            $html = '<label' . (!empty($attrs['labelId']) ? ' id="' . $escape($attrs['labelId']) . '"' : '') . (!empty($attrs['labelClassName']) ? ' class="' . $escape($attrs['labelClassName']) . '"' : '')
                . (!empty($attrs['labelStyle']) ? ' style="' . $escape($attrs['labelStyle']) . '"' : '') . '>' . (!empty($attrs['labelAfterControl']) ? $html . $label : $label . $html) . '</label>';
        }
        return $html;
    }

    /** @return array<string,mixed> */
    public function definition(string $namespace): array
    {
        return array('name' => self::LOCAL_NAME, 'block_json' => $this->blockJson($namespace),
            'script_dependencies' => array('index.js' => array('wp-blocks', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-element', 'wp-rich-text')),
            'assets' => $this->assets($namespace), 'view_js' => AuthoredControlState::viewScript());
    }
}
