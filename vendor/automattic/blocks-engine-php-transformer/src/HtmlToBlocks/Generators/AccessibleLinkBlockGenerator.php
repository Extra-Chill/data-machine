<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\UrlSafety;

/** Builds an editable link when core/button cannot retain its distinct accessible name. */
final class AccessibleLinkBlockGenerator
{
    public const LOCAL_NAME = 'accessible-link';

    /** @var list<string> */
    private const CONTENT_TAG_NAMES = array( 'span', 'div' );

    /** @return array<string, mixed> */
    public function blockJson(string $namespace): array
    {
        return array(
            'apiVersion' => 3,
            'name' => $namespace . '/' . self::LOCAL_NAME,
            'title' => 'Accessible Link',
            'category' => 'design',
            'description' => 'An editable link with separate visible and accessible labels.',
            'editorScript' => 'file:./index.js',
            'attributes' => array(
                'href' => array( 'type' => 'string', 'default' => '' ),
                'accessibleLabel' => array( 'type' => 'string', 'default' => '' ),
                'content' => array( 'type' => 'string', 'default' => '' ),
                'contentMode' => array( 'type' => 'string', 'default' => 'rich-text' ),
                'contentTagName' => array( 'type' => 'string', 'default' => 'span' ),
                'contentAttributes' => array( 'type' => 'object', 'default' => array() ),
                'className' => array( 'type' => 'string', 'default' => '' ),
                'style' => array( 'type' => 'string', 'default' => '' ),
                'id' => array( 'type' => 'string', 'default' => '' ),
                'linkTarget' => array( 'type' => 'string', 'default' => '' ),
                'rel' => array( 'type' => 'string', 'default' => '' ),
                'sourceAttributes' => array( 'type' => 'object', 'default' => array() ),
            ),
            'supports' => array( 'html' => false ),
        );
    }

    /** @return array<string, string> */
    public function assets(string $blockName): array
    {
        $script = EditorAsset::load('accessible-link/index.js');

        return array( 'index.js' => EditorScript::bind($script, $blockName, $this->blockJson(substr($blockName, 0, strrpos($blockName, '/')))['attributes']) );
    }

    /** @param array<string, mixed> $attrs */
    public function markup(array $attrs): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $href = UrlSafety::sanitize((string) ($attrs['href'] ?? ''));
        $markup = '<a' . ( '' !== $href ? ' href="' . $escape($href) . '"' : '' );
        $sourceAttributes = ArrayField::array($attrs, 'sourceAttributes');
        ksort($sourceAttributes);
        foreach ( $sourceAttributes as $name => $value ) {
            $markup .= ' ' . $name . '="' . $escape($value) . '"';
        }
        foreach ( array( 'accessibleLabel' => 'aria-label', 'className' => 'class', 'style' => 'style', 'id' => 'id', 'linkTarget' => 'target', 'rel' => 'rel' ) as $key => $name ) {
            if ( '' !== (string) ($attrs[$key] ?? '') ) {
                $markup .= ' ' . $name . '="' . $escape($attrs[$key]) . '"';
            }
        }

        // Without a source wrapper, the anchor itself is the RichText host.
        if ( in_array($attrs['contentMode'] ?? '', array( 'raw-source', 'inline-rich-text' ), true) ) {
            return $markup . '>' . (string) ($attrs['content'] ?? '') . '</a>';
        }

        // The RichText element stands in for the source's single wrapper
        // child, so it keeps that wrapper's tag and selector attributes.
        $tag = self::contentTagName((string) ($attrs['contentTagName'] ?? ''));
        $wrapper = '<' . $tag;
        $contentAttributes = ArrayField::array($attrs, 'contentAttributes');
        foreach ( self::contentAttributeNames($contentAttributes) as $name ) {
            $wrapper .= ' ' . $name . '="' . $escape($contentAttributes[$name]) . '"';
        }

        return $markup . '>' . $wrapper . '>' . (string) ($attrs['content'] ?? '') . '</' . $tag . '></a>';
    }

    /** The RichText element tags a source wrapper may keep inside the link. */
    public static function contentTagName(string $tag): string
    {
        $tag = strtolower($tag);
        return in_array($tag, self::CONTENT_TAG_NAMES, true) ? $tag : 'span';
    }

    /**
     * Whether a source attribute can ride on the RichText element: the class,
     * id and role, and data-/aria- attributes, which render unchanged as React
     * props. Inline style and handlers cannot.
     */
    public static function isContentAttributeName(string $name): bool
    {
        return in_array($name, array( 'class', 'id', 'role' ), true)
            || 1 === preg_match('/^(?:data|aria)-[a-z0-9_.-]+$/', $name);
    }

    /**
     * @param array<array-key, mixed> $attributes
     * @return list<string>
     */
    private static function contentAttributeNames(array $attributes): array
    {
        $names = array_values(array_filter(array_map('strval', array_keys($attributes)), static fn (string $name): bool => self::isContentAttributeName($name)));
        // Class first, then the rest in a stable order.
        usort($names, static fn (string $a, string $b): int => ('class' === $b) <=> ('class' === $a) ?: strcmp($a, $b));

        return $names;
    }

    /** @return array<string, mixed> */
    public function definition(string $namespace): array
    {
        return array(
            'name' => self::LOCAL_NAME,
            'block_json' => $this->blockJson($namespace),
            'script_dependencies' => array( 'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element' ) ),
            'assets' => $this->assets($namespace . '/' . self::LOCAL_NAME),
        );
    }
}
