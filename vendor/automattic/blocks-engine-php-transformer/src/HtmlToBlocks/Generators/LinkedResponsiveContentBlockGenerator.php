<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators;

use Automattic\BlocksEngine\PhpTransformer\Support\EditorAsset;
use Automattic\BlocksEngine\PhpTransformer\Support\EditorScript;

/**
 * One editable link around a responsive image and a text label.
 *
 * WordPress 7.1 core/group has no navigable href — supports.color.link is link
 * color, and the static save is a div. core/image href is sourced from
 * `figure > a`, which wraps only the image, and block.json has no srcset or
 * sizes attribute, so save() cannot keep density candidates. Putting the same
 * href on the image and the label would be two tab stops.
 */
final class LinkedResponsiveContentBlockGenerator
{
    public const LOCAL_NAME = 'linked-responsive-content';

    /** @var array<int, string> */
    private const LABEL_TAGS = array( 'span', 'strong', 'em', 'b', 'i', 'small', 'mark' );

    public const LABEL_SELECTOR = 'a > span, a > strong, a > em, a > b, a > i, a > small, a > mark';

    /** @return array<string, mixed> */
    public function blockJson(string $namespace): array
    {
        $from = static fn (string $selector, string $attribute): array => array(
            'type' => 'string',
            'default' => '',
            'source' => 'attribute',
            'selector' => $selector,
            'attribute' => $attribute,
        );
        $data = static fn (): array => array( 'type' => 'object', 'default' => array() );

        return array(
            'apiVersion' => 3,
            'name' => $namespace . '/' . self::LOCAL_NAME,
            'title' => 'Linked content',
            'category' => 'design',
            'description' => 'One link containing an editable image and label.',
            'editorScript' => 'file:./index.js',
            'attributes' => array(
                'href' => $from('a', 'href'),
                'src' => $from('img', 'src'),
                'srcset' => $from('img', 'srcset'),
                'sizes' => $from('img', 'sizes'),
                'alt' => $from('img', 'alt'),
                'width' => $from('img', 'width'),
                'height' => $from('img', 'height'),
                'loading' => $from('img', 'loading'),
                'decoding' => $from('img', 'decoding'),
                'className' => $from('a', 'class'),
                'anchorStyle' => $from('a', 'style'),
                'imageClassName' => $from('img', 'class'),
                'imageStyle' => $from('img', 'style'),
                'label' => array( 'type' => 'string', 'default' => '', 'source' => 'html', 'selector' => self::LABEL_SELECTOR ),
                'labelClassName' => $from(self::LABEL_SELECTOR, 'class'),
                'labelStyle' => $from(self::LABEL_SELECTOR, 'style'),
                'labelTag' => array( 'type' => 'string', 'default' => 'span', 'source' => 'tag', 'selector' => self::LABEL_SELECTOR ),
                'linkTarget' => $from('a', 'target'),
                'rel' => $from('a', 'rel'),
                'anchorId' => $from('a', 'id'),
                'anchorTitle' => $from('a', 'title'),
                'ariaLabel' => $from('a', 'aria-label'),
                'ariaLabelledBy' => $from('a', 'aria-labelledby'),
                'ariaDescribedBy' => $from('a', 'aria-describedby'),
                'imageId' => $from('img', 'id'),
                'imageTitle' => $from('img', 'title'),
                'imageLabelledBy' => $from('img', 'aria-labelledby'),
                'imageDescribedBy' => $from('img', 'aria-describedby'),
                'labelId' => $from(self::LABEL_SELECTOR, 'id'),
                'labelTitle' => $from(self::LABEL_SELECTOR, 'title'),
                'labelLabelledBy' => $from(self::LABEL_SELECTOR, 'aria-labelledby'),
                'labelDescribedBy' => $from(self::LABEL_SELECTOR, 'aria-describedby'),
                'contentOrder' => array( 'type' => 'string', 'default' => 'image-first' ),
                'anchorData' => $data(),
                'imageData' => $data(),
                'labelData' => $data(),
                'mediaId' => array( 'type' => 'number', 'default' => 0 ),
            ),
            'supports' => array( 'html' => false, 'customClassName' => false ),
        );
    }

    /** @return array<string, string> */
    public function assets(string $blockName): array
    {
        $script = EditorAsset::load('linked-responsive-content/index.js');

        return array(
            'index.js' => EditorScript::bind($script, $blockName, $this->blockJson(substr($blockName, 0, (int) strrpos($blockName, '/')))['attributes']),
        );
    }

    /** @param array<string, mixed> $attrs */
    public function markup(array $attrs): string
    {
        $escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $append = static function (string $markup, array $attrs, array $map) use ($escape): string {
            foreach ( $map as $key => $name ) {
                if ( '' !== (string) ($attrs[$key] ?? '') ) {
                    $markup .= ' ' . $name . '="' . $escape($attrs[$key]) . '"';
                }
            }

            return $markup;
        };
        $data = static function (mixed $bag) use ($escape): string {
            if ( ! is_array($bag) || array() === $bag ) {
                return '';
            }
            ksort($bag);
            $markup = '';
            foreach ( $bag as $name => $value ) {
                $markup .= ' ' . $name . '="' . $escape($value) . '"';
            }

            return $markup;
        };
        $markup = $append('<a', $attrs, array( 'className' => 'class', 'href' => 'href', 'anchorId' => 'id', 'linkTarget' => 'target', 'rel' => 'rel', 'ariaLabel' => 'aria-label', 'ariaLabelledBy' => 'aria-labelledby', 'ariaDescribedBy' => 'aria-describedby', 'anchorTitle' => 'title' ));
        $markup .= $data($attrs['anchorData'] ?? array());
        if ( '' !== (string) ($attrs['anchorStyle'] ?? '') ) {
            $markup .= ' style="' . $escape($attrs['anchorStyle']) . '"';
        }
        $image = $append('<img alt="' . $escape($attrs['alt'] ?? '') . '"', $attrs, array( 'imageClassName' => 'class', 'decoding' => 'decoding', 'height' => 'height', 'imageId' => 'id', 'loading' => 'loading', 'sizes' => 'sizes', 'src' => 'src', 'srcset' => 'srcset', 'imageTitle' => 'title', 'width' => 'width', 'imageLabelledBy' => 'aria-labelledby', 'imageDescribedBy' => 'aria-describedby' ));
        $image .= $data($attrs['imageData'] ?? array());
        if ( '' !== (string) ($attrs['imageStyle'] ?? '') ) {
            $image .= ' style="' . $escape($attrs['imageStyle']) . '"';
        }
        $image .= '>';
        $tag = in_array((string) ($attrs['labelTag'] ?? ''), self::LABEL_TAGS, true) ? (string) $attrs['labelTag'] : 'span';
        $label = $append('<' . $tag, $attrs, array( 'labelClassName' => 'class', 'labelId' => 'id', 'labelTitle' => 'title', 'labelLabelledBy' => 'aria-labelledby', 'labelDescribedBy' => 'aria-describedby' ));
        $label .= $data($attrs['labelData'] ?? array());
        if ( '' !== (string) ($attrs['labelStyle'] ?? '') ) {
            $label .= ' style="' . $escape($attrs['labelStyle']) . '"';
        }
        $label .= '>' . (string) ($attrs['label'] ?? '') . '</' . $tag . '>';
        $body = 'label-first' === ($attrs['contentOrder'] ?? '') ? $label . $image : $image . $label;

        return $markup . '>' . $body . '</a>';
    }

    /**
     * Comment attributes are only the fields Gutenberg does not extract from
     * saved markup. Markup-owned fields use source:attribute/html/tag.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function commentAttributes(array $attrs): array
    {
        $comment = array_diff_key($attrs, array_flip($this->sourcedAttributeNames()));
        foreach ( $this->blockJson('custom')['attributes'] as $key => $schema ) {
            if ( isset($schema['source']) || ! array_key_exists($key, $comment) ) {
                continue;
            }
            if ( ($schema['default'] ?? null) === $comment[$key] ) {
                unset($comment[$key]);
            }
        }

        return $comment;
    }

    /** @return array<int, string> */
    public function sourcedAttributeNames(): array
    {
        $names = array();
        foreach ( $this->blockJson('custom')['attributes'] as $key => $schema ) {
            if ( isset($schema['source']) ) {
                $names[] = $key;
            }
        }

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
