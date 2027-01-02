<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;
use DOMText;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;

/**
 * Builds the companion block for compact, editable native button controls.
 */
final class AuthoredButtonBlockGenerator
{
    public const LOCAL_NAME = 'authored-button';

    /** Marks a button that shows its surroundings' text colour on its surroundings' background. */
    public const SURROUNDING_TEXT_COLOR_CLASS = 'blocks-engine-surrounding-text-color';

    /** The elements a button label may be wrapped in or carried by. */
    public const LABEL_TAGS = array('div', 'p', 'span', 'small', 'strong', 'b', 'em', 'i', 'u', 's');

    public static function isRoleButton(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array('div', 'span'), true)
            ? ('button' === SourceDom::role($element) || self::isCapturedGalleryDirectionControl($element))
            : self::isCapturedDialogTriggerAnchor($element) || self::isCapturedDialogCloseIcon($element);
    }

    /**
     * A captured dialog close drawn by a lone SVG is a button by capture
     * evidence: the capture observed it closing its dialog.
     */
    public static function isCapturedDialogCloseIcon(DOMElement $element): bool
    {
        return 'svg' === strtolower($element->tagName)
            && '' !== trim(SourceDom::attr($element, CaptureEvidence::DIALOG_CLOSE))
            && in_array(SourceDom::role($element), array('', 'button'), true);
    }

    /**
     * An SVG cannot be the control root, so an inline host carries the button
     * semantics and close binding while the icon keeps its own presentation
     * (class, data hooks, geometry) for the page stylesheet.
     *
     * @return array<string, mixed>
     */
    public static function capturedDialogCloseIconAttributes(DOMElement $svg): array
    {
        $isHostAttribute = static fn (string $name): bool => in_array($name, array('role', 'tabindex', CaptureEvidence::DIALOG_CLOSE), true) || str_starts_with($name, 'aria-');
        $host = array_filter(self::sourceSafeAttributes($svg), $isHostAttribute, ARRAY_FILTER_USE_KEY) + array('role' => 'button', 'tabindex' => '0');
        ksort($host);
        $sourceAttributes = array();
        foreach ($host as $name => $value) {
            $sourceAttributes[] = array('name' => $name, 'value' => $value);
        }
        $icon = $svg->cloneNode(true);
        foreach (iterator_to_array($svg->attributes) as $attribute) {
            if ($icon instanceof DOMElement && $isHostAttribute(strtolower($attribute->nodeName))) $icon->removeAttribute($attribute->nodeName);
        }
        $html = $icon instanceof DOMElement ? SourceDom::safeFallbackHtmlString(SourceDom::outerHtml($icon)) : '';
        return array_filter(array(
            'tagName' => 'span',
            'type' => 'button',
            'ariaLabel' => SourceDom::attr($svg, 'aria-label'),
            'contentParts' => '' === $html ? array() : array(array('html' => $html)),
            'sourceAttributes' => $sourceAttributes,
        ), static fn (mixed $value): bool => array() !== $value && '' !== $value);
    }

    /**
     * A captured dialog trigger anchor is a button when its two capture
     * bindings agree, or once dialog projection has rebound it: the projector
     * points `aria-controls` at the native dialog it built and gives the
     * trigger the id that dialog's `data-blocks-engine-triggers` names, so
     * the capture key no longer matches `aria-controls` but the dialog
     * binding proves the same control.
     */
    public static function isCapturedDialogTriggerAnchor(DOMElement $element): bool
    {
        $key = trim(SourceDom::attr($element, CaptureEvidence::DIALOG_TRIGGER));
        if ('a' !== strtolower($element->tagName) || 'button' !== SourceDom::role($element) || '' === $key) {
            return false;
        }
        $controls = trim(SourceDom::attr($element, 'aria-controls'));
        return $key === $controls || ('' !== $controls && SourceDom::isBoundCapturedDialogTrigger($element));
    }

    /**
     * A captured gallery's previous/next control is a button by capture
     * evidence, whatever element paints it: the capture observed it stepping
     * its gallery. Icon-only sources paint the arrow from CSS alone.
     */
    public static function isCapturedGalleryDirectionControl(DOMElement $element): bool
    {
        if (!in_array(strtolower($element->tagName), array('div', 'span'), true)
            || !in_array(trim(SourceDom::attr($element, CaptureEvidence::GALLERY_DIRECTION)), array('-1', '1'), true)
            || !in_array(SourceDom::role($element), array('', 'button'), true)
        ) {
            return false;
        }
        for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->hasAttribute(CaptureEvidence::GALLERY)) return true;
        }
        return false;
    }

    /**
     * The role, focus stop, and accessible name a captured direction control
     * needs to be an identifiable button, without overriding source values.
     *
     * @return array{attributes: array<string, string>, ariaLabel: string}
     */
    public static function capturedGalleryDirectionSemantics(DOMElement $element): array
    {
        $attributes = array();
        if ('' === trim(SourceDom::attr($element, 'role'))) $attributes['role'] = 'button';
        if (!$element->hasAttribute('tabindex')) $attributes['tabindex'] = '0';
        $ariaLabel = '';
        if ('' === trim(SourceDom::attr($element, 'aria-label') . SourceDom::attr($element, 'title') . ($element->textContent ?? ''))) {
            $ariaLabel = '-1' === trim(SourceDom::attr($element, CaptureEvidence::GALLERY_DIRECTION)) ? 'Previous slide' : 'Next slide';
        }
        return array('attributes' => $attributes, 'ariaLabel' => $ariaLabel);
    }

    public static function canRetainRoleButton(DOMElement $element): bool
    {
        if (!self::isRoleButton($element)) return false;
        foreach (SourceDom::subtreeElements($element) as $node) {
            if (!$node instanceof DOMElement || array() !== SourceDom::eventMetadata($node) || ($node !== $element && in_array(strtolower($node->tagName), array('a', 'button', 'form', 'input', 'select', 'textarea', 'script', 'iframe', 'canvas'), true))) return false;
        }
        return true;
    }

    /** A bounded single-label chain keeps source selector ancestry without arbitrary HTML. */
    public static function labelWrappers(DOMElement $button): array
    {
        $wrappers = array();
        $parent = $button;
        for ($depth = 0; $depth < 16; ++$depth) {
            $children = array();
            $text = false;
            foreach ($parent->childNodes as $node) {
                if ($node instanceof DOMElement) $children[] = $node;
                if ($node instanceof DOMText && '' !== trim($node->textContent)) $text = true;
            }
            if (array() === $children) return $wrappers;
            if (1 !== count($children) || $text) return array();
            $child = $children[0];
            $tag = strtolower($child->tagName);
            if (!in_array($tag, self::LABEL_TAGS, true)) return array();
            $wrappers[] = array('tagName' => $tag, 'attributes' => self::wrapperAttributes($child));
            $parent = $child;
        }
        return array();
    }

    /** @return array<string, mixed> */
    public function blockJson(string $namespace): array
    {
        return array(
            'apiVersion' => 3,
            'name' => $namespace . '/' . self::LOCAL_NAME,
            'title' => 'Button Control',
            'category' => 'widgets',
            'description' => 'An editable native button control.',
            'editorScript' => 'file:./index.js',
            'viewScript' => 'file:./view.js',
            'attributes' => array(
                'tagName' => array( 'type' => 'string', 'default' => 'button' ),
                'href' => array( 'type' => 'string', 'default' => '' ),
                'type' => array( 'type' => 'string', 'default' => 'submit' ),
                'id' => array( 'type' => 'string', 'default' => '' ),
                'name' => array( 'type' => 'string', 'default' => '' ),
                'ariaLabel' => array( 'type' => 'string', 'default' => '' ),
                'ariaPressed' => array( 'type' => 'string', 'default' => '' ),
                'role' => array( 'type' => 'string', 'default' => '' ),
                'ariaChecked' => array( 'type' => 'string', 'default' => '' ),
                'title' => array( 'type' => 'string', 'default' => '' ),
                'tabIndex' => array( 'type' => 'string', 'default' => '' ),
                'className' => array( 'type' => 'string', 'default' => '' ),
                'iconSvg' => array( 'type' => 'string', 'default' => '' ),
                'sourceAttributes' => array( 'type' => 'array', 'default' => array() ),
                'style' => array( 'type' => 'string', 'default' => '' ),
                'text' => array( 'type' => 'string', 'default' => '' ),
                'labelWrappers' => array( 'type' => 'array', 'default' => array() ),
                'contentParts' => array( 'type' => 'array', 'default' => array() ),
                'disabled' => array( 'type' => 'boolean', 'default' => false ),
            ),
            'supports' => array( 'html' => false ),
        );
    }

    /** @return array<string, string> */
    public function assets(string $namespace): array
    {
        $script = EditorAsset::load('authored-button/index.js');

        $view = <<<'JS'
( function() {
    document.addEventListener( 'keydown', function( event ) {
        if ( event.key !== 'Enter' && event.key !== ' ' ) return;
        var control = event.target.closest && event.target.closest( '[role="button"][__DIRECTION_ATTRIBUTE__]:not(button)' );
        if ( ! control || control !== event.target ) return;
        event.preventDefault();
        control.click();
    } );
    document.addEventListener( 'click', function( event ) {
        var control = event.target.closest( 'button[data-blocks-engine-checkable="true"][role="checkbox"]' );
        if ( ! control || control.disabled ) return;
        var checked = control.getAttribute( 'aria-checked' );
        if ( checked !== 'true' && checked !== 'false' ) return;
        control.setAttribute( 'aria-checked', checked === 'true' ? 'false' : 'true' );
        control.dispatchEvent( new Event( 'change', { bubbles: true } ) );
    } );
} )();
JS;

        return array(
            'index.js' => EditorScript::bind($script, $namespace . '/' . self::LOCAL_NAME, $this->blockJson($namespace)['attributes'], array('__LABEL_TAGS__' => json_encode(self::LABEL_TAGS, JSON_THROW_ON_ERROR))),
            'view.js' => str_replace('__DIRECTION_ATTRIBUTE__', CaptureEvidence::GALLERY_DIRECTION, $view),
        );
    }

    /** @param array<string, mixed> $attrs */
    public function markup(array $attrs): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $type = (string) ($attrs['type'] ?? 'submit');
        if ( ! in_array($type, array( 'button', 'reset', 'submit' ), true) ) {
            $type = 'submit';
        }
        $rootTag = strtolower((string) ($attrs['tagName'] ?? 'button'));
        $source = $this->sourceAttributes($attrs);
        $isRoleButton = (bool) array_filter($source, static fn(array $attribute): bool => 'role' === $attribute['name'] && 'button' === strtolower($attribute['value']));
        if (!in_array($rootTag, array('div', 'span', 'a'), true) || !$isRoleButton) $rootTag = 'button';
        $markup = '<' . $rootTag . ('button' === $rootTag ? ' type="' . $escape($type) . '"' : '');
        $href = 'a' === $rootTag ? self::safeHref((string) ($attrs['href'] ?? '')) : '';
        if ( '' !== $href ) {
            $markup .= ' href="' . $escape($href) . '"';
        }
        foreach ( array( 'id', 'name', 'ariaLabel' ) as $key ) {
            $value = (string) ($attrs[$key] ?? '');
            if ( '' !== $value ) {
                $markup .= ' ' . ( 'ariaLabel' === $key ? 'aria-label' : $key ) . '="' . $escape($value) . '"';
            }
        }
        $pressed = strtolower(trim((string) ($attrs['ariaPressed'] ?? '')));
        if ( in_array($pressed, array( 'true', 'false', 'mixed' ), true) ) {
            $markup .= ' aria-pressed="' . $pressed . '"';
        }
        if ('checkbox' === ($attrs['role'] ?? null) && in_array($attrs['ariaChecked'] ?? null, array('true', 'false'), true)) {
            $markup .= ' role="checkbox" aria-checked="' . $attrs['ariaChecked'] . '" data-blocks-engine-checkable="true"';
        }
        foreach ( array( 'title', 'tabIndex', 'className', 'style' ) as $key ) {
            $value = (string) ($attrs[$key] ?? '');
            if ( '' !== $value ) {
                $markup .= ' ' . ( 'className' === $key ? 'class' : ('tabIndex' === $key ? 'tabindex' : $key) ) . '="' . $escape($value) . '"';
            }
        }
        foreach ( $this->sourceAttributes($attrs) as $attribute ) {
            $markup .= ' ' . $attribute['name'] . '="' . $escape($attribute['value']) . '"';
        }
        if ( 'button' === $rootTag && ! empty($attrs['disabled']) ) {
            $markup .= ' disabled';
        }

        $parts = $this->contentPartsMarkup($attrs, $escape);
        if ( null !== $parts ) {
            return $markup . '>' . $parts . '</' . $rootTag . '>';
        }

        $label = $escape($attrs['text'] ?? '');
        foreach (array_reverse(array_slice(ArrayField::array($attrs, 'labelWrappers'), 0, 16)) as $wrapper) {
            $tag = strtolower((string) ($wrapper['tagName'] ?? ''));
            if (!in_array($tag, self::LABEL_TAGS, true)) continue;
            $opening = '<' . $tag;
            foreach (ArrayField::array($wrapper, 'attributes') as $name => $value) {
                if (1 === preg_match('/^(?:class|id|style|data-(?!wp-)[a-z0-9_.:-]+)$/', (string) $name)) {
                    $opening .= ' ' . $name . '="' . $escape($value) . '"';
                }
            }
            $label = $opening . '>' . $label . '</' . $tag . '>';
        }
        return $markup . '>' . $this->safeIconSvg((string) ($attrs['iconSvg'] ?? '')) . $label . '</' . $rootTag . '>';
    }

    /**
     * The control's link is its `href` attribute, a key the site plan's route
     * resolution rewrites; the pairs carry every other source attribute.
     *
     * @param array<string, mixed> $attrs @return list<array{name: string, value: string}>
     */
    private function sourceAttributes(array $attrs): array
    {
        $attributes = array();
        foreach ( ArrayField::array($attrs, 'sourceAttributes') as $attribute ) {
            $name = strtolower((string) ($attribute['name'] ?? ''));
            if ( 'href' === $name || ! self::isSourceAttributeName($name) ) {
                continue;
            }
            $attributes[$name] = (string) ($attribute['value'] ?? '');
        }
        ksort($attributes);
        $sorted = array();
        foreach ( $attributes as $name => $value ) {
            $sorted[] = array( 'name' => $name, 'value' => $value );
        }

        return $sorted;
    }

    private function safeIconSvg(string $value): string
    {
        return SourceDom::isSafeInlineSvgMarkup($value) ? $value : '';
    }

    /** @return array<string, string> */
    public static function sourceSafeAttributes(DOMElement $element): array
    {
        $candidates = array();
        foreach ( $element->attributes ?? array() as $attribute ) {
            $name = strtolower($attribute->nodeName);
            if ( self::isSourceAttributeName($name) ) {
                $value = $attribute->nodeValue ?? '';
                if ('href' === $name) {
                    if ('a' !== strtolower($element->tagName)) continue;
                    $value = self::safeHref($value);
                    if ('' === $value) continue;
                }
                $candidates[$name] = $value;
            }
        }
        if ( array() === $candidates ) {
            return array();
        }
        ksort($candidates);
        $safeHtml = SourceDom::safeFallbackHtmlString('<b' . SourceDom::htmlAttributeString($candidates) . '></b>');
        $document = HtmlSerialization::parseFragment('<body>' . $safeHtml . '</body>');
        $node = $document->getElementsByTagName('b')->item(0);
        if ( ! $node instanceof DOMElement ) {
            return array();
        }
        $safe = SourceDom::htmlAttributes($node);
        ksort($safe);

        return $safe;
    }

    /** @return array<int, array<string, mixed>> */
    public static function contentParts(DOMElement $button): array
    {
        if ( array() !== self::labelWrappers($button) || 0 === SourceDom::childElementCount($button) ) {
            return array();
        }

        return array_slice(self::partsFrom($button, 0), 0, 32);
    }

    private static function safeHref(string $value): string
    {
        // Reject browser-stripped characters before classifying a URL's scheme.
        if ( 1 === preg_match('/[\x00-\x20\x7f]/', $value) ) {
            return '';
        }
        return '' !== $value && (1 !== preg_match('/^[a-z][a-z0-9+.-]*:/i', $value) || 1 === preg_match('/^(?:https?:|mailto:|tel:)/i', $value)) ? $value : '';
    }

    public static function isSourceAttributeName(string $name): bool
    {
        return 1 === preg_match('/^(?:href|role|tabindex|hidden|data-(?!wp-)[a-z0-9_.:-]+|aria-(?!label$)[a-z0-9-]+)$/', $name)
            && ! in_array($name, array( 'data-action', 'jsaction', EngineMarker::WRAPPED_NATIVE_DIALOG_TRIGGER ), true);
    }

    /** @param array<string, mixed> $attrs @param callable(mixed): string $escape */
    private function contentPartsMarkup(array $attrs, callable $escape): ?string
    {
        $parts = array_slice(ArrayField::array($attrs, 'contentParts'), 0, 32);
        if ( array() === $parts ) {
            return null;
        }

        return $this->renderParts($parts, $attrs, $escape);
    }

    /** @param array<int, mixed> $parts @param array<string, mixed> $attrs @param callable(mixed): string $escape */
    private function renderParts(array $parts, array $attrs, callable $escape): string
    {
        $markup = '';
        foreach ( $parts as $part ) {
            if ( ! is_array($part) ) {
                continue;
            }
            if ( is_string($part['html'] ?? null) ) {
                $markup .= $part['html'];
                continue;
            }
            if ( is_array($part['parts'] ?? null) ) {
                $markup .= $this->wrapPart($part, $this->renderParts($part['parts'], $attrs, $escape), $escape);
                continue;
            }
            if ( is_string($part['text'] ?? null) || true === ($part['text'] ?? null) ) {
                $literal = is_string($part['text'] ?? null) ? $part['text'] : (string) ($attrs['text'] ?? '');
                $markup .= $this->wrapPart($part, $escape($literal), $escape);
            }
        }

        return $markup;
    }

    /** @param array<string, mixed> $part @param callable(mixed): string $escape */
    private function wrapPart(array $part, string $inner, callable $escape): string
    {
        $tag = strtolower((string) ($part['tagName'] ?? ''));
        if ( ! in_array($tag, self::LABEL_TAGS, true) ) {
            return $inner;
        }
        $opening = '<' . $tag;
        foreach ( ArrayField::array($part, 'attributes') as $name => $value ) {
            if ( 1 === preg_match('/^(?:class|id|style|data-(?!wp-)[a-z0-9_.:-]+)$/', (string) $name) ) {
                $opening .= ' ' . $name . '="' . $escape($value) . '"';
            }
        }

        return $opening . '>' . $inner . '</' . $tag . '>';
    }

    /** @return array<int, array<string, mixed>> */
    private static function partsFrom(DOMElement $element, int $depth): array
    {
        if ( $depth > 16 ) {
            $html = SourceDom::safeFallbackHtmlString(SourceDom::outerHtml($element));

            return '' === $html ? array() : array( array( 'html' => $html ) );
        }
        $parts = array();
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMText ) {
                if ( '' === trim($child->textContent ?? '') ) {
                    continue;
                }
                $parts[] = array( 'text' => $child->textContent );
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ( ! in_array($tag, self::LABEL_TAGS, true) ) {
                $html = SourceDom::safeFallbackHtmlString(SourceDom::outerHtml($child));
                if ( '' !== $html ) {
                    $parts[] = array( 'html' => $html );
                }
                continue;
            }
            $inner = self::partsFrom($child, $depth + 1);
            if ( 1 === count($inner) && is_string($inner[0]['text'] ?? null) && ! isset($inner[0]['tagName'], $inner[0]['parts'], $inner[0]['html']) ) {
                $part = array( 'tagName' => $tag, 'text' => $inner[0]['text'] );
                $attributes = self::wrapperAttributes($child);
                if ( array() !== $attributes ) {
                    $part['attributes'] = $attributes;
                }
                $parts[] = $part;
                continue;
            }
            if ( array() === $inner ) {
                $html = SourceDom::safeFallbackHtmlString(SourceDom::outerHtml($child));
                if ( '' !== $html ) {
                    $parts[] = array( 'html' => $html );
                }
                continue;
            }
            $part = array( 'tagName' => $tag, 'parts' => $inner );
            $attributes = self::wrapperAttributes($child);
            if ( array() !== $attributes ) {
                $part['attributes'] = $attributes;
            }
            $parts[] = $part;
        }

        return $parts;
    }

    /** @return array<string, string> */
    private static function wrapperAttributes(DOMElement $element): array
    {
        $attributes = array();
        foreach ( $element->attributes as $attribute ) {
            $name = strtolower($attribute->name);
            if ( 1 === preg_match('/^(?:class|id|style|data-(?!wp-)[a-z0-9_.:-]+)$/', $name) ) {
                $attributes[$name] = $attribute->value;
            }
        }

        return $attributes;
    }

    /** @return array<string, mixed> */
    public function definition(string $namespace): array
    {
        return array( 'name' => self::LOCAL_NAME, 'block_json' => $this->blockJson($namespace), 'script_dependencies' => array( 'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element' ) ), 'assets' => $this->assets($namespace) );
    }
}
