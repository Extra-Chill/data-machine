<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\UrlSafety;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleAttributeMapper;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\GeneratedGutenbergClassPolicy;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

/** Canonical block shape and saved-markup construction. */
final class BlockFactory
{
    /**
     * Semantic container tags `core/group` may render as its wrapper element.
     * `div` is the canonical default; the rest mirror the semantic HTML5
     * landmarks core's group block exposes via its `tagName` attribute.
     *
     * @var array<int, string>
     */
    private const GROUP_TAG_NAMES = array( 'div', 'header', 'nav', 'section', 'article', 'aside', 'footer', 'main', 'search', 'ul', 'ol', 'menu', 'li', 'form', 'picture' );

    public const SCRIPT_HOOK_INLINE_SLOT = 'blocksEngineScriptHookInlineSlot';

    /** Wrapper elements core/cover's HTML element control offers. */
    public const COVER_TAG_NAMES = array( 'div', 'header', 'main', 'section', 'article', 'aside', 'footer' );

    private ?StyleAttributeMapper $styleMapper = null;

    private ?Runtime $runtime = null;

    private function styleMapper(): StyleAttributeMapper
    {
        return $this->styleMapper ??= new StyleAttributeMapper();
    }

    private function runtime(): Runtime
    {
        return $this->runtime ??= new Runtime();
    }

    /**
     * A block with no inner blocks whose saved markup is already rendered:
     * the attributes and HTML are carried as given.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public static function leaf(string $name, array $attrs, string $html): array
    {
        return array(
            'blockName'    => $name,
            'attrs'        => $attrs,
            'innerBlocks'  => array(),
            'innerHTML'    => $html,
            'innerContent' => array( $html ),
        );
    }

    /**
     * @param array<string, mixed> $attrs
     * @param array<int, array<string, mixed>> $innerBlocks
     * @return array<string, mixed>
     */
    public function create(string $name, array $attrs = array(), array $innerBlocks = array()): array
    {
        $attrs = $this->normalizeAttrsForBlock($name, $attrs);
        // Recognizers can supply preserved source markup directly. Filter it
        // before either the block attributes or saved HTML can carry it out.
        if ( 'core/html' === $name && is_string($attrs['content'] ?? null) ) {
            $attrs['content'] = SourceDom::safeFallbackHtmlString($attrs['content']);
        }
        if ( in_array($name, array( 'core/navigation-link', 'core/navigation-submenu' ), true) && is_string($attrs['label'] ?? null) ) {
            $attrs['label'] = SourceDom::safeFallbackHtmlString($attrs['label'], false, true);
        }
        if ( 'core/table' === $name ) {
            foreach ( array( 'head', 'body', 'foot' ) as $section ) {
                foreach ( $attrs[$section] ?? array() as $rowIndex => $row ) {
                    foreach ( $row['cells'] ?? array() as $cellIndex => $cell ) {
                        if ( is_string($cell['content'] ?? null) ) {
                            $attrs[$section][$rowIndex]['cells'][$cellIndex]['content'] = SourceDom::safeFallbackHtmlString($cell['content'], false);
                        }
                    }
                }
            }
        }
        $innerHtml = $this->blockHtml($name, $attrs, $innerBlocks);
        if ( is_array($innerHtml) ) {
            $innerContent = array( $innerHtml['opening'] );
            foreach ( $innerBlocks as $_ ) {
                $innerContent[] = null;
            }
            $innerContent[] = $innerHtml['closing'];
            $innerHtml      = $innerHtml['opening'] . $innerHtml['closing'];
        } else {
            $innerContent = array( $innerHtml );
        }

        return array(
            'blockName'    => $name,
            'attrs'        => $this->commentAttrs($name, $attrs),
            'innerBlocks'  => $innerBlocks,
            'innerHTML'    => $innerHtml,
            'innerContent' => $innerContent,
        );
    }

    /**
     * The block rebuilt from `$attrs`. A paragraph's RichText the attributes
     * no longer carry (the serialized comment omits a link-leading
     * paragraph's content, see {@see self::commentAttrs()}) is read back from
     * its saved markup, so the rebuilt paragraph keeps its text.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function rebuild(array $block, array $attrs): array
    {
        $name = (string) ($block['blockName'] ?? '');
        $innerBlocks = ArrayField::array($block, 'innerBlocks');
        if ( 'core/paragraph' === $name && ! array_key_exists('content', $attrs) ) {
            $content = self::paragraphContent($block);
            if ( null !== $content ) {
                $attrs['content'] = $content;
            }
        }
        $rebuilt = $this->create($name, $attrs, $innerBlocks);
        // Generated/custom blocks own their save implementation. The core
        // factory cannot regenerate it from attributes; retain its literal
        // fragments and child slots rather than replacing them with ''.
        if ( ! str_starts_with($name, 'core/') ) {
            $rebuilt['innerHTML'] = $block['innerHTML'] ?? '';
            $rebuilt['innerContent'] = $block['innerContent'] ?? array();
        }
        foreach ( $block as $key => $value ) {
            if ( is_string($key) && str_starts_with($key, '_') ) {
                $rebuilt[$key] = $value;
            }
        }

        return $rebuilt;
    }

    /**
     * A paragraph block's RichText: its `content` attribute, else the inner
     * HTML of its saved `<p>`, which carries it when the comment omits it.
     *
     * @param array<string, mixed> $block
     */
    public static function paragraphContent(array $block): ?string
    {
        if ( is_string($block['attrs']['content'] ?? null) ) {
            return $block['attrs']['content'];
        }
        return 1 === preg_match('/^\s*<p\b[^>]*>(.*)<\/p>\s*$/is', (string) ($block['innerHTML'] ?? ''), $match) ? $match[1] : null;
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function normalizeAttrsForBlock(string $name, array $attrs): array
    {
        // Normalize before both attribute storage and markup generation. The
        // registered schema (or bundled core snapshot) identifies these values
        // generically, including URL, alt, title, target and rel attributes.
        foreach ( ($this->runtime()->blockMetadata($name)['attributes'] ?? array()) as $attribute => $schema ) {
            if ( in_array($schema['source'] ?? null, array( 'html', 'rich-text' ), true) && is_string($attrs[$attribute] ?? null) ) {
                // Button, disclosure and quotation saves can contain flow markup
                // and decorative CSS subjects in their saved fragments.
                $inline = 'rich-text' === ($schema['source'] ?? null) && ! in_array($name, array( 'core/button', 'core/details', 'core/pullquote', 'core/quote' ), true);
                $attrs[$attribute] = SourceDom::safeFallbackHtmlString($attrs[$attribute], false, $inline);
            }
            if ( 'attribute' === ($schema['source'] ?? null) && is_string($attrs[$attribute] ?? null) ) {
                $attrs[$attribute] = $this->runtime()->normalizeAttributeValue($attrs[$attribute]);
            }
        }

        // Some URL attributes (e.g. a file's download URL) also live in block comments.
        foreach ( array( 'href', 'url', 'textLinkHref', 'mediaUrl', 'src', 'poster' ) as $attribute ) {
            $value = $attrs[$attribute] ?? null;
            if ( ! is_string($value) || '' === $value ) {
                continue;
            }
            $safe = UrlSafety::sanitize($value, wordpressProtocols: true);
            // Data images are supported only in image-loading contexts.
            if ( '' === $safe && str_starts_with(strtolower($value), 'data:image/')
                && ((in_array($name, array( 'core/image', 'core/cover' ), true) && 'url' === $attribute)
                || ('core/media-text' === $name && 'mediaUrl' === $attribute && 'image' === ($attrs['mediaType'] ?? 'image')))
                && SourceDom::safeFallbackUrl($value, 'src', 'img') ) {
                $safe = $value;
            }
            if ( '' === $safe ) {
                unset($attrs[$attribute]);
            } else {
                $attrs[$attribute] = $safe;
            }
        }

        if ( 'core/social-links' === $name ) {
            // Core saves size verbatim as a class, not as a preset slug.
            if ( in_array($attrs['size'] ?? '', array('small', 'normal', 'large', 'huge'), true) ) {
                $attrs['size'] = 'has-' . $attrs['size'] . '-icon-size';
            }
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), 'blocks-engine-social-source-cluster');
            // Social Links has no typography support. Source glyph sizing lives
            // in the projected stylesheet, never in unregistered inline HTML.
            unset($attrs['inlineGeometryStyle']);
        }

        $attrs = $this->normalizeClassNameAttr($attrs, $name);

        // Group save() renders the stored tagName, so the attribute must name the
        // tag the markup uses; an unsupported tag falls back to the default div.
        if ( 'core/group' === $name && array_key_exists('tagName', $attrs) ) {
            $attrs['tagName'] = $this->groupTagName($attrs);
        }

        $attrs = $this->runtime()->normalizeBlockSupportAttributes($name, $attrs)['attrs'];

        // These core save functions do not reproduce dimensions.maxWidth. Inline
        // max-width is retained by the generated geometry carrier stylesheet.
        if ( in_array($name, array( 'core/group', 'core/column', 'core/columns', 'core/image', 'core/list-item', 'core/media-text', 'core/paragraph', 'core/separator' ), true) ) {
            unset($attrs['style']['dimensions']['maxWidth']);
            if ( empty($attrs['style']['dimensions']) ) {
                unset($attrs['style']['dimensions']);
            }
            if ( empty($attrs['style']) ) {
                unset($attrs['style']);
            }
        }

        if ( 'core/media-text' === $name ) {
            $supportedStyleGroups = array( 'border', 'color', 'elements', 'spacing', 'typography' );
            if ( is_array($attrs['style'] ?? null) ) {
                foreach ( array_keys($attrs['style']) as $styleGroup ) {
                    if ( ! in_array($styleGroup, $supportedStyleGroups, true) ) {
                        unset($attrs['style'][ $styleGroup ]);
                    }
                }
                if ( empty($attrs['style']) ) {
                    unset($attrs['style']);
                }
            } else {
                unset($attrs['style']);
            }
            unset($attrs['inlineGeometryStyle']);
        }

        // Layout declarations in this transport-only field are never reproduced
        // by core save(). Keep other geometry available to block-specific save
        // paths, but do not let display make the stored wrapper diverge from
        // Gutenberg save(); a required authored override remains on its carrier.
        if ( str_starts_with($name, 'core/') && is_string($attrs['inlineGeometryStyle'] ?? null) ) {
            $attrs['inlineGeometryStyle'] = $this->withoutDisplayDeclarations($attrs['inlineGeometryStyle']);
            if ( '' === $attrs['inlineGeometryStyle'] ) {
                unset($attrs['inlineGeometryStyle']);
            }
        }
        if ( str_starts_with($name, 'core/') && preg_match('/(?:^|\s)be-inline-geometry-[^\s]+(?:\s|$)/', (string) ($attrs['className'] ?? '')) ) {
            unset($attrs['inlineGeometryStyle']);
        }

        if ( 'core/separator' === $name ) {
            unset($attrs['style']['spacing']['margin']['left'], $attrs['style']['spacing']['margin']['right']);
            if ( empty($attrs['style']['spacing']['margin']) ) {
                unset($attrs['style']['spacing']['margin']);
            }
            if ( empty($attrs['style']['spacing']) ) {
                unset($attrs['style']['spacing']);
            }
            if ( empty($attrs['style']) ) {
                unset($attrs['style']);
            }
        }

        if ( in_array($name, array( 'core/buttons', 'core/column', 'core/columns', 'core/group', 'core/heading', 'core/list', 'core/list-item', 'core/media-text', 'core/paragraph' ), true) ) {
            unset($attrs['style']['spacing']['blockGap']);
            if ( empty($attrs['style']['spacing']) ) {
                unset($attrs['style']['spacing']);
            }
            if ( empty($attrs['style']) ) {
                unset($attrs['style']);
            }
        }

        return $attrs;
    }

    private function withoutDisplayDeclarations(string $style): string
    {
        $kept = array();
        foreach ( CssValueSplitter::splitTopLevel($style, array(';')) as $declaration ) {
            $colon = strpos($declaration, ':');
            if ( false !== $colon && 'display' === strtolower(trim(substr($declaration, 0, $colon))) ) {
                continue;
            }
            $kept[] = $declaration;
        }

        return implode(';', $kept);
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function normalizeClassNameAttr(array $attrs, string $blockName): array
    {
        if ( ! is_string($attrs['className'] ?? null) ) {
            return $attrs;
        }

        $classes = array();
        foreach ( SourceDom::tokens($attrs['className']) as $class ) {
            $nativeButtonWidth = 'core/button' === $blockName && 1 === preg_match('/^wp-block-button__width-(25|50|75|100)$/', $class);
            $commentClass = in_array($blockName, array('core/comments', 'core/comments-title', 'core/comment-template', 'core/comment-content', 'core/comment-author-name', 'core/comment-date', 'core/comment-reply-link', 'core/avatar'), true);
            if ( '' === $class || (! $commentClass && ! $nativeButtonWidth && GeneratedGutenbergClassPolicy::isGeneratedClassName($class)) || in_array($class, $classes, true) ) {
                continue;
            }
            $classes[] = $class;
        }

        if ( array() === $classes ) {
            unset($attrs['className']);
            return $attrs;
        }

        $attrs['className'] = implode(' ', $classes);
        return $attrs;
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function commentAttrs(string $name, array $attrs): array
    {
        unset($attrs['inlineGeometryStyle']);
        if ( 'core/paragraph' === $name && preg_match('/^\s*<a\b/i', (string) ($attrs['content'] ?? '')) ) {
            unset($attrs['content']);
        }
        if ( 'core/cover' === $name && 'px' === ($attrs['minHeightUnit'] ?? null) ) {
            unset($attrs['minHeightUnit']);
        }
        if ( 'core/image' === $name ) {
            // Legacy internal channel, not a core/image attribute. Core save
            // keeps only wp-element-caption; author styles use figure carriers.
            unset($attrs['captionClassName']);
        }
        if ( 'core/media-text' === $name ) {
            // Internal-only: consumed by mediaTextHtml() to build the media
            // pane's class list, but not a real core/media-text attribute —
            // core's save() never reads it back, so it never belongs in the
            // serialized comment.
            unset($attrs['mediaFigureClassName']);
            if ( '' === ($attrs['mediaAlt'] ?? null) ) {
                unset($attrs['mediaAlt']);
            }
            if ( 'left' === ($attrs['mediaPosition'] ?? null) ) {
                unset($attrs['mediaPosition']);
            }
            if ( is_numeric($attrs['mediaWidth'] ?? null) && 50.0 === (float) $attrs['mediaWidth'] ) {
                unset($attrs['mediaWidth']);
            }
            if ( true === ($attrs['isStackedOnMobile'] ?? null) ) {
                unset($attrs['isStackedOnMobile']);
            }
        }

        return $attrs;
    }

    /**
     * @param array<string, mixed> $attrs
     * @param array<int, array<string, mixed>> $innerBlocks
     * @return string|array{opening: string, closing: string}
     */
    private function blockHtml(string $name, array $attrs, array $innerBlocks): string|array
    {
        if ( 'core/heading' === $name ) {
            $level = (int) ($attrs['level'] ?? 2);
            $level = max(1, min(6, $level));
            return '<h' . $level . $this->blockSupportAttrs($attrs, 'wp-block-heading') . '>' . $this->preserveRichTextPunctuation((string) ($attrs['content'] ?? '')) . '</h' . $level . '>';
        }

        if ( 'core/paragraph' === $name ) {
            // core/paragraph save() renders its `direction` attribute as `dir`.
            $direction = in_array($attrs['direction'] ?? null, array( 'ltr', 'rtl' ), true) ? ' dir="' . $attrs['direction'] . '"' : '';
            return '<p' . $this->blockSupportAttrs($attrs) . $direction . '>' . $this->preserveRichTextPunctuation((string) ($attrs['content'] ?? '')) . '</p>';
        }

        if ( 'core/list-item' === $name ) {
            $content = $this->preserveRichTextPunctuation((string) ($attrs['content'] ?? ''));
            if ( array() !== $innerBlocks ) {
                return array( 'opening' => '<li' . $this->blockSupportAttrs($attrs) . '>' . $content, 'closing' => '</li>' );
            }

            return '<li' . $this->blockSupportAttrs($attrs) . '>' . $content . '</li>';
        }

        if ( 'core/list' === $name ) {
            $tagName = ! empty($attrs['ordered']) ? 'ol' : 'ul';
            return array( 'opening' => '<' . $tagName . $this->blockSupportAttrs($attrs, 'wp-block-list') . '>', 'closing' => '</' . $tagName . '>' );
        }

        if ( 'core/quote' === $name ) {
            $citation = $this->preserveRichTextPunctuation((string) ($attrs['citation'] ?? ''));
            $closing = '' !== $citation ? '<cite>' . $citation . '</cite></blockquote>' : '</blockquote>';
            return array( 'opening' => '<blockquote' . $this->blockSupportAttrs($attrs, 'wp-block-quote') . '>', 'closing' => $closing );
        }

        if ( 'core/pullquote' === $name ) {
            $citation = $this->preserveRichTextPunctuation((string) ($attrs['citation'] ?? ''));
            $citation = '' !== $citation ? '<cite>' . $citation . '</cite>' : '';
            return '<figure' . $this->blockSupportAttrs($attrs, 'wp-block-pullquote') . '><blockquote>' . $this->preserveRichTextPunctuation((string) ($attrs['value'] ?? '')) . $citation . '</blockquote></figure>';
        }

        if ( 'core/code' === $name ) {
            // `content` is the escaped RichText value (see codeContent()); never
            // guess from its bytes, or code text that mentions a tag becomes one.
            // The engine class keys the code-shape support rule in
            // EngineSupportCss so the selector does not stand on the bare core
            // class alone.
            $codeAttrs = $attrs;
            $codeAttrs['className'] = SourceDom::mergeClassNames('blocks-engine-source-code', (string) ($attrs['className'] ?? ''));
            return '<pre' . $this->blockSupportAttrs($codeAttrs, 'wp-block-code') . '><code>' . (string) ($attrs['content'] ?? '') . '</code></pre>';
        }

        if ( 'core/math' === $name ) {
            return '<div' . $this->blockSupportAttrs($attrs, 'wp-block-math') . '>' . ($attrs['content'] ?? '') . '</div>';
        }

        if ( 'core/icon' === $name ) {
            return '';
        }

        if ( 'core/preformatted' === $name ) {
            return '<pre' . $this->blockSupportAttrs($attrs, 'wp-block-preformatted') . '>' . ($attrs['content'] ?? '') . '</pre>';
        }

        if ( 'core/table' === $name ) {
            return $this->tableHtml($attrs);
        }

        if ( 'core/separator' === $name ) {
            return '<hr' . $this->blockSupportAttrs($attrs, implode(' ', GeneratedGutenbergClassPolicy::classesForBlock('core/separator'))) . ' />';
        }

        if ( 'core/spacer' === $name ) {
            $height = (string) ($attrs['height'] ?? '');
            $width = (string) ($attrs['width'] ?? '');
            $style = trim(implode(';', array_filter(array(
                '' !== $height ? 'height:' . $height : (ArrayField::string($attrs, 'style')),
                '' !== $width ? 'width:' . $width : '',
                (string) ($attrs['inlineGeometryStyle'] ?? ''),
            ))), ';');
            if ( is_array($attrs['style'] ?? null) ) {
                $attrs['inlineGeometryStyle'] = $style;
            } else {
                $attrs['style'] = $style;
            }
            return '<div' . $this->blockSupportAttrs($attrs, 'wp-block-spacer') . ' aria-hidden="true"></div>';
        }

        if ( 'core/columns' === $name ) {
            $classes = 'wp-block-columns' . (false === ($attrs['isStackedOnMobile'] ?? null) ? ' is-not-stacked-on-mobile' : '');
            return array( 'opening' => '<div' . $this->blockSupportAttrs($attrs, $classes) . '>', 'closing' => '</div>' );
        }

        if ( 'core/column' === $name ) {
            $width = trim((string) ($attrs['width'] ?? ''));
            $columnStyle = trim((string) ($attrs['inlineGeometryStyle'] ?? '') . ($this->isColumnFlexBasis($width) ? ';flex-basis:' . $width : ''), ';');
            return array( 'opening' => '<div' . $this->blockSupportAttrs($attrs, 'wp-block-column', $columnStyle) . '>', 'closing' => '</div>' );
        }

        if ( 'core/details' === $name ) {
            return array(
                'opening' => '<details' . $this->blockSupportAttrs($attrs, 'wp-block-details') . ( ! empty($attrs['showContent']) ? ' open' : '' ) . '><summary>' . ($attrs['summary'] ?? '') . '</summary>',
                'closing' => '</details>',
            );
        }

        if ( 'core/accordion' === $name ) {
            return $this->roleWrapperHtml('group', $attrs, 'wp-block-accordion');
        }

        if ( 'core/accordion-item' === $name ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), ! empty($attrs['openByDefault']) ? 'is-open' : '');
            return array( 'opening' => '<div' . $this->blockSupportAttrs($attrs, 'wp-block-accordion-item') . '>', 'closing' => '</div>' );
        }

        if ( 'core/accordion-heading' === $name ) {
            $level = (int) ($attrs['level'] ?? 3);
            $level = max(1, min(6, $level));
            $showIcon = ! array_key_exists('showIcon', $attrs) || false !== $attrs['showIcon'];
            if ( $showIcon ) {
                $attrs['className'] = SourceDom::mergeClassNames('has-icon has-icon-' . ('left' === ($attrs['iconPosition'] ?? 'right') ? 'left' : 'right'), (string) ($attrs['className'] ?? ''));
            }
            $icon = $showIcon ? '<span class="wp-block-accordion-heading__toggle-icon" aria-hidden="true">+</span>' : '';
            $title = '<span class="wp-block-accordion-heading__toggle-title">' . ($attrs['title'] ?? '') . '</span>';
            $children = 'left' === ($attrs['iconPosition'] ?? 'right') ? $icon . $title : $title . $icon;
            return '<h' . $level . $this->blockSupportAttrs($attrs, 'wp-block-accordion-heading') . '><button type="button" class="wp-block-accordion-heading__toggle">' . $children . '</button></h' . $level . '>';
        }

        if ( 'core/accordion-panel' === $name ) {
            // The importer class keys the `[hidden]` support rule in
            // EngineSupportCss so it does not stand on the bare generated core
            // class alone.
            $attrs['className'] = SourceDom::mergeClassNames('blocks-engine-accordion-panel', (string) ($attrs['className'] ?? ''));
            return $this->roleWrapperHtml('region', $attrs, 'wp-block-accordion-panel');
        }

        if ( 'core/tabs' === $name ) {
            return array( 'opening' => '<div' . $this->blockSupportAttrs($attrs, 'wp-block-tabs') . '>', 'closing' => '</div>' );
        }

        if ( 'core/tab-list' === $name ) {
            // Core saves the block's text colour on every button, not on the list.
            $textColor = array_intersect_key(ArrayField::array(ArrayField::array($attrs, 'style'), 'color'), array( 'text' => true ));
            unset($attrs['style']['color']['text']);
            $buttonAttributes = $this->blockSupportAttrs(array( 'textColor' => $attrs['textColor'] ?? '', 'style' => array( 'color' => $textColor ) ));
            unset($attrs['textColor']);
            $buttons = '';
            foreach ( ArrayField::array($attrs, 'tabs') as $tab ) {
                $label = is_array($tab) ? (string) ($tab['label'] ?? '') : '';
                $buttons .= '<button' . $buttonAttributes . ' type="button" role="tab">' . $this->preserveRichTextPunctuation($label) . '</button>';
            }
            // Layout renders blockGap as scoped CSS, not a saved inline gap.
            // Retain the attribute for the editor and server layout engine.
            unset($attrs['style']['spacing']['blockGap']);
            $ariaLabel = HtmlSerialization::attributes(array('aria-label' => (string) ($attrs['ariaLabel'] ?? '')));
            return '<div' . $this->blockSupportAttrs($attrs, 'wp-block-tab-list') . ' role="tablist"' . $ariaLabel . '>' . $buttons . '</div>';
        }

        if ( 'core/tab-panels' === $name ) {
            return array( 'opening' => '<div' . $this->blockSupportAttrs($attrs, 'wp-block-tab-panels') . '>', 'closing' => '</div>' );
        }

        if ( 'core/tab-panel' === $name ) {
            return array( 'opening' => '<section' . $this->blockSupportAttrs($attrs, 'wp-block-tab-panel') . ' role="tabpanel" tabindex="0">', 'closing' => '</section>' );
        }

        if ( 'core/image' === $name ) {
            return $this->imageHtml($attrs);
        }

        if ( 'core/gallery' === $name ) {
            $caption = ! empty($attrs['caption']) ? '<figcaption class="blocks-gallery-caption wp-element-caption">' . $attrs['caption'] . '</figcaption>' : '';
            return array( 'opening' => '<figure' . $this->blockSupportAttrs($attrs, $this->galleryClasses($attrs)) . '>', 'closing' => $caption . '</figure>' );
        }

        if ( 'core/embed' === $name ) {
            return $this->embedHtml($attrs);
        }

        if ( 'core/file' === $name ) {
            return $this->fileHtml($attrs);
        }

        if ( 'core/video' === $name ) {
            return $this->mediaHtml('video', $attrs);
        }

        if ( 'core/audio' === $name ) {
            return $this->mediaHtml('audio', $attrs);
        }

        if ( 'core/search' === $name ) {
            return $this->searchHtml($attrs);
        }

        if ( 'core/html' === $name ) {
            return (string) ($attrs['content'] ?? '');
        }

        if ( 'core/buttons' === $name ) {
            return array( 'opening' => '<div' . $this->blockSupportAttrs($attrs, 'wp-block-buttons') . '>', 'closing' => '</div>' );
        }

        if ( 'core/button' === $name ) {
            return $this->buttonHtml($attrs);
        }

        // The navigation family (`core/navigation`, `core/navigation-link`,
        // `core/navigation-submenu`) are dynamic, server-rendered blocks:
        // `supports.html` is false and each registers a `render_callback`, so
        // their `save()` returns null. WordPress stores only the block comment
        // delimiters (plus serialized inner blocks); the `<nav>`/`<ul>`/`<li>`
        // chrome is produced at render time. Emitting that static markup into the
        // stored block makes `wp.blocks.validateBlock` re-run `save()` (empty),
        // see the leftover tags, and flag every navigation block invalid in the
        // editor. The label/url/className ride in the comment attributes, so the
        // canonical save()-matching shape carries no inner HTML at all.
        if ( 'core/navigation' === $name || 'core/navigation-submenu' === $name ) {
            return array( 'opening' => '', 'closing' => '' );
        }

        if ( 'core/navigation-link' === $name ) {
            return '';
        }

        // Social Links persists its static list wrapper, but each provider-backed
        // social-link child renders dynamically and therefore saves no HTML.
        if ( 'core/social-links' === $name ) {
            $size = $this->safeSlug((string) ($attrs['size'] ?? ''));
            $sizeClass = $size;
            $labelsClass = ! empty($attrs['showLabels']) ? 'has-visible-labels' : '';
            $justification = $this->safeSlug((string) ($attrs['justifyContent'] ?? ''));
            $justificationClass = in_array($justification, array( 'left', 'center', 'right', 'space-between' ), true) ? 'is-content-justification-' . $justification : '';
            $iconColorClass = '' !== trim((string) ($attrs['iconColorValue'] ?? '')) ? 'has-icon-color' : '';
            $iconBackgroundClass = '' !== trim((string) ($attrs['iconBackgroundColorValue'] ?? '')) ? 'has-icon-background-color' : '';
            // Importer selectors ride in className (normalized above), so
            // core save() can reproduce them rather than seeing extra classes.
            return array( 'opening' => '<ul' . $this->blockSupportAttrs($attrs, trim('wp-block-social-links ' . $sizeClass . ' ' . $labelsClass . ' ' . $justificationClass . ' ' . $iconColorClass . ' ' . $iconBackgroundClass)) . '>', 'closing' => '</ul>' );
        }

        if ( 'core/social-link' === $name ) {
            return '';
        }

        if ( 'core/shortcode' === $name ) {
            return '<div class="wp-block-shortcode">' . htmlspecialchars((string) ($attrs['text'] ?? ''), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
        }

        if ( 'core/cover' === $name ) {
            return $this->coverHtml($attrs, $innerBlocks);
        }

        if ( 'core/media-text' === $name ) {
            return $this->mediaTextHtml($attrs, $innerBlocks);
        }

        if ( 'core/group' === $name ) {
            $tag = $this->groupTagName($attrs);
            // Core's ariaLabel block support saves the attribute as aria-label.
            $ariaLabel = HtmlSerialization::attributes(array( 'aria-label' => (string) ($attrs['ariaLabel'] ?? '') ));
            return array( 'opening' => '<' . $tag . $this->blockSupportAttrs($attrs, 'wp-block-group') . $ariaLabel . '>', 'closing' => '</' . $tag . '>' );
        }

        return '';
    }

    /**
     * @param array<string, mixed> $attrs
     * @param array<int, array<string, mixed>> $innerBlocks
     * @return array{opening: string, closing: string}
     */
    private function coverHtml(array $attrs, array $innerBlocks): array
    {
        unset($innerBlocks);

        $wrapperAttrs = $attrs;
        unset($wrapperAttrs['layout']);
        if ( ! empty($attrs['minHeight']) ) {
            $unit = '' !== (string) ($attrs['minHeightUnit'] ?? '') ? (string) $attrs['minHeightUnit'] : 'px';
            // Only the minHeight floor rides the inline style: cover's save()
            // regenerates it from the minHeight attribute, so the stored
            // markup round-trips. A definite source height is pinned through
            // the generated geometry carrier instead (CoverPattern).
            $wrapperAttrs['inlineGeometryStyle'] = trim(
                (string) ($wrapperAttrs['inlineGeometryStyle'] ?? '') . ';min-height:' . (string) $attrs['minHeight'] . $unit,
                ';'
            );
        }

        $hasParallax = true === ($attrs['hasParallax'] ?? false);
        $position = (string) ($attrs['contentPosition'] ?? '');
        $wrapperClasses = $hasParallax ? array( 'has-parallax' ) : array();
        if ( '' !== $position && 'center center' !== $position ) {
            $wrapperClasses[] = 'has-custom-content-position is-position-' . str_replace(' ', '-', $position);
        }
        if ( array() !== $wrapperClasses ) {
            $wrapperAttrs['className'] = trim(implode(' ', $wrapperClasses) . ' ' . (string) ($wrapperAttrs['className'] ?? ''));
        }

        $imageHtml = '';
        $url = (string) ($attrs['url'] ?? '');
        if ( '' !== $url && $hasParallax ) {
            // core/cover save(): a parallax image is a fixed background layer.
            $focal = is_array($attrs['focalPoint'] ?? null) ? $attrs['focalPoint'] : array();
            $imageHtml = '<div' . HtmlSerialization::attributes(array(
                'role'       => '' !== (string) ($attrs['alt'] ?? '') ? 'img' : '',
                'aria-label' => (string) ($attrs['alt'] ?? ''),
                'class'      => 'wp-block-cover__image-background has-parallax',
                'style'      => 'background-position:' . (string) (int) round((float) ($focal['x'] ?? 0.5) * 100) . '% '
                    . (string) (int) round((float) ($focal['y'] ?? 0.5) * 100) . '%;background-image:url(' . $url . ')',
            )) . '></div>';
        } elseif ( '' !== $url ) {
            $imageAttrs = array(
                'class'                => 'wp-block-cover__image-background',
                'alt'                  => (string) ($attrs['alt'] ?? ''),
                'src'                  => $url,
                'style'                => '',
                'data-object-fit'      => 'cover',
                'data-object-position' => '',
            );
            if ( is_array($attrs['focalPoint'] ?? null) ) {
                $objectPosition = (string) (int) round((float) ($attrs['focalPoint']['x'] ?? 0.5) * 100)
                    . '% '
                    . (string) (int) round((float) ($attrs['focalPoint']['y'] ?? 0.5) * 100)
                    . '%';
                $imageAttrs['style'] = 'object-position:' . $objectPosition;
                $imageAttrs['data-object-position'] = $objectPosition;
            }
            $imageHtml = '<img' . HtmlSerialization::attributes($imageAttrs, array( 'alt' )) . '/>';
        }

        $overlayClasses = array( 'wp-block-cover__background' );
        $dimRatio = array_key_exists('dimRatio', $attrs) ? (int) $attrs['dimRatio'] : null;
        if ( null !== $dimRatio ) {
            if ( 50 !== $dimRatio ) {
                $overlayClasses[] = 'has-background-dim-' . (string) (10 * round($dimRatio / 10));
            }
            $overlayClasses[] = 'has-background-dim';
        }
        $customGradient = (string) ($attrs['customGradient'] ?? '');
        if ( '' !== $url && '' !== $customGradient && 0 !== $dimRatio ) {
            $overlayClasses[] = 'wp-block-cover__gradient-background';
        }
        if ( '' !== $customGradient ) {
            $overlayClasses[] = 'has-background-gradient';
        }
        $overlayStyles = array();
        if ( '' !== (string) ($attrs['customOverlayColor'] ?? '') ) {
            $overlayStyles[] = 'background-color:' . (string) $attrs['customOverlayColor'];
        }
        if ( '' !== $customGradient ) {
            $overlayStyles[] = 'background:' . $customGradient;
        }
        $overlayHtml = '<span' . HtmlSerialization::attributes(array(
            'aria-hidden' => 'true',
            'class'       => implode(' ', $overlayClasses),
            'style'       => implode(';', $overlayStyles),
        )) . '></span>';

        $tag = in_array($attrs['tagName'] ?? null, self::COVER_TAG_NAMES, true) ? (string) $attrs['tagName'] : 'div';

        return array(
            'opening' => '<' . $tag . $this->blockSupportAttrs($wrapperAttrs, 'wp-block-cover') . '>'
                . $imageHtml
                . $overlayHtml
                . '<div class="wp-block-cover__inner-container">',
            'closing' => '</div></' . $tag . '>',
        );
    }

    /**
     * @param array<string, mixed> $attrs
     * @param array<int, array<string, mixed>> $innerBlocks
     * @return array{opening: string, closing: string}
     */
    private function mediaTextHtml(array $attrs, array $innerBlocks): array
    {
        unset($innerBlocks);

        $mediaOnRight = 'right' === ($attrs['mediaPosition'] ?? 'left');
        $verticalAlignment = (string) ($attrs['verticalAlignment'] ?? '');
        if ( ! in_array($verticalAlignment, array( 'top', 'center', 'bottom' ), true) ) {
            $verticalAlignment = '';
        }

        $wrapperClasses = array( 'wp-block-media-text' );
        if ( $mediaOnRight ) {
            $wrapperClasses[] = 'has-media-on-the-right';
        }
        if ( ! array_key_exists('isStackedOnMobile', $attrs) || false !== $attrs['isStackedOnMobile'] ) {
            $wrapperClasses[] = 'is-stacked-on-mobile';
        }
        if ( '' !== $verticalAlignment ) {
            $wrapperClasses[] = 'is-vertically-aligned-' . $verticalAlignment;
        }
        if ( ! empty($attrs['style']['elements']['link']['color']) ) {
            $wrapperClasses[] = 'has-link-color';
        }

        $wrapperAttrs = $attrs;
        $wrapperStyle = '';
        if ( is_numeric($attrs['mediaWidth'] ?? null) ) {
            $mediaWidth = (int) round((float) $attrs['mediaWidth']);
            if ( 50 !== $mediaWidth ) {
                $gridTemplateColumns = $mediaOnRight
                    ? 'auto ' . (string) $mediaWidth . '%'
                    : (string) $mediaWidth . '% auto';
                $wrapperStyle = 'grid-template-columns:' . $gridTemplateColumns;
            }
        }

        $wrapperOpening = '<div' . $this->blockSupportAttrs($wrapperAttrs, implode(' ', $wrapperClasses), $wrapperStyle) . '>';
        $contentOpening = '<div class="wp-block-media-text__content">';
        // `mediaFigureClassName` is an internal-only key (stripped from the
        // serialized comment attrs in commentAttrs()): core's own save() has
        // no attribute that reaches this figure, so a source `<figure>`'s
        // classes are carried here directly rather than dropped. See
        // MediaTextPattern::enclosingSourceFigure() for why.
        $mediaFigureClass = SourceDom::mergeClassNames('wp-block-media-text__media', (string) ($attrs['mediaFigureClassName'] ?? ''));
        $figure = '<figure class="' . htmlspecialchars($mediaFigureClass, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $this->mediaTextMediaHtml($attrs) . '</figure>';

        if ( $mediaOnRight ) {
            return array(
                'opening' => $wrapperOpening . $contentOpening,
                'closing' => '</div>' . $figure . '</div>',
            );
        }

        return array(
            'opening' => $wrapperOpening . $figure . $contentOpening,
            'closing' => '</div></div>',
        );
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function mediaTextMediaHtml(array $attrs): string
    {
        $mediaUrl = (string) ($attrs['mediaUrl'] ?? '');
        if ( 'video' === ($attrs['mediaType'] ?? '') ) {
            return '<video controls' . HtmlSerialization::attributes(array('src' => $mediaUrl)) . '></video>';
        }

        if ( 'image' !== ($attrs['mediaType'] ?? '') ) {
            return '';
        }

        $image = '';
        if ( '' !== $mediaUrl ) {
            $image = '<img' . HtmlSerialization::attributes(array(
                'src' => $mediaUrl,
                'alt' => (string) ($attrs['mediaAlt'] ?? ''),
            ), array( 'alt' )) . '/>';
        }

        $href = (string) ($attrs['href'] ?? '');
        if ( '' === $href ) {
            return $image;
        }

        return '<a' . HtmlSerialization::attributes(array(
            'class'  => (string) ($attrs['linkClass'] ?? ''),
            'href'   => $href,
            'target' => (string) ($attrs['linkTarget'] ?? ''),
            'rel'    => (string) ($attrs['rel'] ?? ''),
        )) . '>' . $image . '</a>';
    }

    /**
     * Resolve the wrapper tag for a `core/group`. Core's group `save()` renders
     * `<TagName>` from the `tagName` attribute, defaulting to `div`. Only the
     * container, picture, and list tags used by the transformer are honored;
     * other values generally fall back to `div` so output matches save().
     *
     * @param array<string, mixed> $attrs
     */
    private function groupTagName(array $attrs): string
    {
        $tagName = $attrs['tagName'] ?? null;
        // Keep the inline tag only for script slots. Ordinary span wrappers
        // still need the original normalization (including in drawn controls).
        if ( 'span' === $tagName && true === ($attrs['metadata'][self::SCRIPT_HOOK_INLINE_SLOT] ?? false) ) {
            return 'span';
        }
        return is_string($tagName) && in_array($tagName, self::GROUP_TAG_NAMES, true) ? $tagName : 'div';
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array{opening: string, closing: string}
     */
    private function roleWrapperHtml(string $role, array $attrs, string $baseClass): array
    {
        return array( 'opening' => '<div role="' . $role . '"' . $this->blockSupportAttrs($attrs, $baseClass) . '>', 'closing' => '</div>' );
    }

    /**
     * Match core/button save(): useBlockProps.save() lives on the OUTER wrapper
     * <div>, so the block className and anchor id belong on the wrapper. The
     * inner <a>/<button> carries only structural classes plus color/border
     * support classes/styles.
     *
     * @param array<string, mixed> $attrs
     */
    private function buttonHtml(array $attrs): string
    {
        $support = $this->buttonStyleSupport($attrs);

        $wrapperAttrs = array(
            'id'    => (string) ($attrs['anchor'] ?? ''),
            'class' => SourceDom::mergeClassNames('wp-block-button', (string) ($attrs['className'] ?? '')),
            'style' => (string) ($attrs['inlineGeometryStyle'] ?? ''),
        );

        $controlAttrs = array(
            'class' => SourceDom::mergeClassNames('wp-block-button__link', $support['classes'], 'wp-element-button'),
            'style' => $support['style'],
            'title' => (string) ($attrs['title'] ?? ''),
        );

        if ( 'button' === ($attrs['tagName'] ?? '') ) {
            $controlAttrs = array( 'type' => (string) ($attrs['type'] ?? 'button') ) + $controlAttrs;

            return '<div' . HtmlSerialization::attributes($wrapperAttrs) . '><button' . HtmlSerialization::attributes($controlAttrs) . '>' . $this->preserveRichTextPunctuation((string) ($attrs['text'] ?? '')) . '</button></div>';
        }

        $href = '' !== ($attrs['url'] ?? '') ? ' href="' . htmlspecialchars((string) $attrs['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"' : '';
        $linkAttrs = HtmlSerialization::attributes(array(
            'target' => (string) ($attrs['linkTarget'] ?? ''),
            'rel'    => (string) ($attrs['rel'] ?? ''),
            // Core saves the name only on a link that has a destination.
            'aria-label' => '' !== $href ? (string) ($attrs['ariaLabel'] ?? '') : '',
        ));
        return '<div' . HtmlSerialization::attributes($wrapperAttrs) . '><a' . HtmlSerialization::attributes($controlAttrs) . $href . $linkAttrs . '>' . $this->preserveRichTextPunctuation((string) ($attrs['text'] ?? '')) . '</a></div>';
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function tableHtml(array $attrs): string
    {
        $tableAttrs = array(
            'class' => empty($attrs['hasFixedLayout']) && array_key_exists('hasFixedLayout', $attrs) ? '' : 'has-fixed-layout',
        );
        $html = '<figure' . $this->blockSupportAttrs($attrs, 'wp-block-table') . '><table' . HtmlSerialization::attributes($tableAttrs) . '>';
        foreach ( array( 'head' => 'thead', 'body' => 'tbody', 'foot' => 'tfoot' ) as $attrName => $tagName ) {
            if ( empty($attrs[$attrName]) || ! is_array($attrs[$attrName]) ) {
                continue;
            }
            $html .= '<' . $tagName . '>';
            foreach ( $attrs[$attrName] as $row ) {
                $html .= '<tr>';
                foreach ( $row['cells'] ?? array() as $cell ) {
                    $cellTag = 'th' === ($cell['tag'] ?? '') ? 'th' : 'td';
                    $cellAttrs = HtmlSerialization::attributes(array(
                        'scope' => 'th' === $cellTag ? (string) ($cell['scope'] ?? '') : '',
                        'colspan' => (string) ($cell['colspan'] ?? ''),
                        'rowspan' => (string) ($cell['rowspan'] ?? ''),
                    ));
                    $html .= '<' . $cellTag . $cellAttrs . '>' . $this->preserveRichTextPunctuation((string) ($cell['content'] ?? '')) . '</' . $cellTag . '>';
                }
                $html .= '</tr>';
            }
            $html .= '</' . $tagName . '>';
        }
        $html .= '</table>';
        if ( ! empty($attrs['caption']) ) {
            $html .= '<figcaption class="wp-element-caption">' . $this->preserveRichTextPunctuation((string) $attrs['caption']) . '</figcaption>';
        }
        return $html . '</figure>';
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function imageHtml(array $attrs): string
    {
        $figureAttrs = $attrs;
        // A scope key only: unlike semantic markers, this must not change
        // which source box owns an author's image declarations.
        $figureAttrs['className'] = SourceDom::mergeClassNames((string) ($figureAttrs['className'] ?? ''), 'blocks-engine-image');
        $baseClass = 'wp-block-image';
        $border = is_array($attrs['style']['border'] ?? null) ? $attrs['style']['border'] : array();
        $borderSupport = $this->styleSupport(array( 'border' => $border ));
        if ( array() !== $border ) {
            $baseClass = SourceDom::mergeClassNames('wp-block-image has-custom-border', $borderSupport['classes']);
            unset($figureAttrs['style']['border']);
            if ( empty($figureAttrs['style']) ) {
                unset($figureAttrs['style']);
            }
        }
        if ( ! empty($attrs['sizeSlug']) ) {
            $figureAttrs['className'] = SourceDom::mergeClassNames((string) ($figureAttrs['className'] ?? ''), 'size-' . (string) $attrs['sizeSlug']);
        }
        if ( '' !== (string) ($attrs['width'] ?? '') || '' !== (string) ($attrs['height'] ?? '') ) {
            $figureAttrs['className'] = SourceDom::mergeClassNames('is-resized', (string) ($figureAttrs['className'] ?? ''));
        }

        $imageAttrs = array(
            'src'   => $attrs['url'] ?? '',
            'alt'   => $attrs['alt'] ?? '',
            'title' => $attrs['title'] ?? '',
            'class' => SourceDom::mergeClassNames(! empty($attrs['id']) ? 'wp-image-' . (string) $attrs['id'] : '', $borderSupport['classes']),
            'style' => trim($this->imageDimensionStyle($attrs) . ';' . $borderSupport['style'], ';'),
        );

        $img = '<img' . HtmlSerialization::attributes($imageAttrs, array( 'alt' )) . '/>';
        if ( ! empty($attrs['href']) ) {
            // The linked-image relay in EngineSupportCss replicates core's
            // `:where(.wp-block-image)>a` geometry inheritance for this
            // importer's markup. Keying it on this importer-emitted class
            // instead of the bare core class keeps the rule off blocks a
            // host adds to the served page later.
            $figureAttrs['className'] = SourceDom::mergeClassNames((string) ($figureAttrs['className'] ?? ''), 'blocks-engine-linked-image-figure');
            $linkAttrs = array(
                'href'        => (string) $attrs['href'],
                'target'      => (string) ($attrs['linkTarget'] ?? ''),
                'rel'         => (string) ($attrs['rel'] ?? ''),
                'class'       => (string) ($attrs['linkClass'] ?? ''),
            );
            $img = '<a' . HtmlSerialization::attributes($linkAttrs) . '>' . $img . '</a>';
        }
        // Core's save() emits only wp-element-caption; presentation rules for
        // source caption classes are projected onto the figure carrier instead.
        $caption = ! empty($attrs['caption']) ? '<figcaption class="wp-element-caption">' . $this->preserveRichTextPunctuation((string) $attrs['caption']) . '</figcaption>' : '';
        return '<figure' . $this->blockSupportAttrs($figureAttrs, $baseClass) . '>' . $img . $caption . '</figure>';
    }

    /**
     * Match the structural classes emitted by core/gallery save().
     *
     * @param array<string, mixed> $attrs
     */
    private function galleryClasses(array $attrs): string
    {
        $columns = (int) ($attrs['columns'] ?? 0);
        $classes = array('wp-block-gallery', 'has-nested-images', $columns > 0 ? 'columns-' . $columns : 'columns-default');
        if ( ! array_key_exists('imageCrop', $attrs) || false !== $attrs['imageCrop'] ) {
            $classes[] = 'is-cropped';
        }

        return implode(' ', $classes);
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function imageDimensionStyle(array $attrs): string
    {
        if ( ! array_key_exists('width', $attrs) && ! array_key_exists('height', $attrs) && ! array_key_exists('scale', $attrs) && ! array_key_exists('aspectRatio', $attrs) ) {
            return '';
        }

        $style = array();
        // WordPress' image save writes aspect-ratio ahead of object-fit when an
        // aspectRatio attribute is present (typically alongside scale).
        if ( array_key_exists('aspectRatio', $attrs) && null !== $attrs['aspectRatio'] && '' !== (string) $attrs['aspectRatio'] ) {
            $style[] = 'aspect-ratio:' . (string) $attrs['aspectRatio'];
        }

        if ( array_key_exists('scale', $attrs) && null !== $attrs['scale'] ) {
            $style[] = 'object-fit:' . (string) $attrs['scale'];
        }

        // WordPress' image save applies dimension styles (including the forced
        // height:auto) only when a width or height attribute is provided; an
        // aspectRatio/scale-only image carries no width/height styles at all.
        if ( array_key_exists('width', $attrs) || array_key_exists('height', $attrs) ) {
            if ( array_key_exists('width', $attrs) && null !== $attrs['width'] ) {
                $style[] = 'width:' . $this->imageDimensionCssValue((string) $attrs['width']);
            }

            if ( ! array_key_exists('height', $attrs) || null === $attrs['height'] ) {
                $style[] = 'height:auto';
            } else {
                $style[] = 'height:' . $this->imageDimensionCssValue((string) $attrs['height']);
            }
        }

        return implode(';', $style);
    }

    private function imageDimensionCssValue(string $value): string
    {
        $value = trim($value);
        return preg_match('/^(?:\d+|\d*\.\d+)$/', $value) ? $value . 'px' : $value;
    }

    private function isColumnFlexBasis(string $width): bool
    {
        return 1 === preg_match('/^\d+(?:\.\d+)?(?:%|px|em|rem|ch|vw|vmin|vmax)$/', trim($width));
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function embedHtml(array $attrs): string
    {
        $url = htmlspecialchars((string) ($attrs['url'] ?? ''), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $classes = array('wp-block-embed');
        if ( ! empty($attrs['type']) ) {
            $classes[] = 'is-type-' . (string) $attrs['type'];
        }
        if ( ! empty($attrs['providerNameSlug']) ) {
            $classes[] = 'is-provider-' . (string) $attrs['providerNameSlug'];
            $classes[] = 'wp-block-embed-' . (string) $attrs['providerNameSlug'];
        }

        $figureAttrs = $attrs;
        $figureAttrs['className'] = SourceDom::mergeClassNames(implode(' ', $classes), (string) ($attrs['className'] ?? ''));

        // Core's save.js renders the URL as a lone text node inside the wrapper
        // div (`{`\n${url}\n`}`), and the surrounding markup carries a newline
        // right after the opening `<!-- wp:embed -->` comment and right before
        // the closing one too — see packages/blocks-engine/src/embed.ts.
        // WP_Embed::autoembed() only autoembeds a URL that sits alone on its
        // own line (`|^(\s*)(https?://[^\s<>"]+)(\s*)$|im`), so this exact
        // newline placement is load-bearing, not cosmetic.
        return "\n<figure" . $this->blockSupportAttrs($figureAttrs) . '><div class="wp-block-embed__wrapper">' . "\n" . $url . "\n" . '</div></figure>' . "\n";
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function fileHtml(array $attrs): string
    {
        $href = (string) ($attrs['href'] ?? $attrs['url'] ?? '');
        $textLinkHref = (string) ($attrs['textLinkHref'] ?? $href);
        $fileName = (string) ($attrs['fileName'] ?? ($href !== '' ? HtmlSerialization::text(basename(parse_url($href, PHP_URL_PATH) ?: $href)) : ''));
        $linkAttrs = array(
            'href' => $textLinkHref,
        );

        $downloadButton = '';
        if ( ! empty($attrs['showDownloadButton']) ) {
            $downloadButton = '<a class="wp-block-file__button wp-element-button" href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" download>Download</a>';
        }

        return '<div' . $this->blockSupportAttrs($attrs, 'wp-block-file') . '><a' . HtmlSerialization::attributes($linkAttrs) . '>' . $this->preserveRichTextPunctuation($fileName) . '</a>' . $downloadButton . '</div>';
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function mediaHtml(string $tagName, array $attrs): string
    {
        $mediaAttrs = array(
            'src'      => (string) ($attrs['src'] ?? ''),
            'poster'   => (string) ($attrs['poster'] ?? ''),
            // Core video omits its default preload value from save markup.
            'preload'  => 'video' === $tagName && 'metadata' === ($attrs['preload'] ?? '') ? '' : (string) ($attrs['preload'] ?? ''),
            // Core video save() does not support HTML dimension attributes.
            'width'    => 'video' === $tagName ? '' : (string) ($attrs['width'] ?? ''),
            'height'   => 'video' === $tagName ? '' : (string) ($attrs['height'] ?? ''),
            'controls' => ! empty($attrs['controls']) ? 'controls' : '',
        );
        if ( 'video' === $tagName ) {
            $mediaAttrs['autoplay']   = ! empty($attrs['autoplay']) ? 'autoplay' : '';
            $mediaAttrs['loop']       = ! empty($attrs['loop']) ? 'loop' : '';
            $mediaAttrs['muted']      = ! empty($attrs['muted']) ? 'muted' : '';
            $mediaAttrs['playsinline'] = ! empty($attrs['playsInline']) ? 'playsinline' : '';
        }
        $caption = ! empty($attrs['caption']) ? '<figcaption class="wp-element-caption">' . $this->preserveRichTextPunctuation((string) $attrs['caption']) . '</figcaption>' : '';
        $tracks = '';
        if ( 'video' === $tagName && is_array($attrs['tracks'] ?? null) ) {
            foreach ( $attrs['tracks'] as $track ) {
                if ( ! is_array($track) ) {
                    continue;
                }
                $tracks .= '<track' . HtmlSerialization::attributes(array(
                    'kind'    => (string) ($track['kind'] ?? ''),
                    'src'     => (string) ($track['src'] ?? ''),
                    'srclang' => (string) ($track['srcLang'] ?? ''),
                    'label'   => (string) ($track['label'] ?? ''),
                    'default' => ! empty($track['default']) ? 'default' : '',
                )) . '>';
            }
        }

        return '<figure' . $this->blockSupportAttrs($attrs, 'wp-block-' . $tagName) . '><' . $tagName . HtmlSerialization::attributes($mediaAttrs) . '>' . $tracks . '</' . $tagName . '>' . $caption . '</figure>';
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function searchHtml(array $attrs): string
    {
        // core/search is dynamic in the supported runtime: save() returns null,
        // so stored blocks must carry no static form markup.
        return '';
    }

    /**
     * Translate a core/button block's native style support into the rendered
     * has-* support classes and the inline style string WordPress emits for
     * custom colors and borders. Accepts the canonical `style` object; falls back
     * to a legacy raw `style` string when present for backward compatibility.
     *
     * @param array<string, mixed> $attrs
     * @return array{classes: string, style: string}
     */
    private function buttonStyleSupport(array $attrs): array
    {
        $style = $attrs['style'] ?? null;
        if ( ! is_array($style) ) {
            return array(
                'classes' => '',
                'style'   => is_string($style) ? $style : '',
            );
        }

        $classes = array();
        $declarations = array();

        $background = (string) ($style['color']['background'] ?? '');
        $gradient = (string) ($style['color']['gradient'] ?? '');
        $text = (string) ($style['color']['text'] ?? '');
        if ( '' !== $text ) {
            $classes[] = 'has-text-color';
        }
        if ( '' !== $background || '' !== $gradient ) {
            $classes[] = 'has-background';
        }

        $border = ArrayField::array($style, 'border');
        if ( isset($border['color']) && '' !== (string) $border['color'] ) {
            $classes[] = 'has-border-color';
            $declarations[] = 'border-color:' . (string) $border['color'];
        }
        if ( isset($border['style']) && '' !== (string) $border['style'] ) {
            $declarations[] = 'border-style:' . (string) $border['style'];
        }
        if ( isset($border['width']) && '' !== (string) $border['width'] ) {
            $declarations[] = 'border-width:' . (string) $border['width'];
        }
        if ( isset($border['radius']) && '' !== (string) $border['radius'] ) {
            $declarations[] = 'border-radius:' . (string) $border['radius'];
        }
        // Split borders: save() emits each side's longhands and no support class,
        // the same shape StyleAttributeMapper::serialize() writes for other blocks.
        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
            $sideBorder = is_array($border[$side] ?? null) ? $border[$side] : array();
            foreach ( array( 'color', 'style', 'width' ) as $component ) {
                if ( '' !== trim((string) ($sideBorder[$component] ?? '')) ) {
                    $declarations[] = 'border-' . $side . '-' . $component . ':' . trim((string) $sideBorder[$component]);
                }
            }
        }

        if ( '' !== $text ) {
            $declarations[] = 'color:' . $text;
        }
        if ( '' !== $background ) {
            $declarations[] = 'background-color:' . $background;
        }
        if ( '' !== $gradient ) {
            $declarations[] = 'background:' . $gradient;
        }

        $shadow = trim((string) ($style['shadow'] ?? ''));
        if ( '' !== $shadow ) {
            $declarations[] = 'box-shadow:' . $shadow;
        }

        $padding = is_array($style['spacing']['padding'] ?? null) ? $style['spacing']['padding'] : array();
        foreach ( array( 'top', 'right', 'bottom', 'left' ) as $side ) {
            if ( isset($padding[$side]) && '' !== (string) $padding[$side] ) {
                $declarations[] = 'padding-' . $side . ':' . (string) $padding[$side];
            }
        }

        $typography = ArrayField::array($style, 'typography');
        if ( isset($typography['fontSize']) && '' !== (string) $typography['fontSize'] ) {
            $classes[] = 'has-custom-font-size';
        }
        $typographyMap = array(
            // A raw authored family is a custom value, so core's style engine
            // serializes it inline rather than as a has-*-font-family class.
            'fontFamily'     => 'font-family',
            'fontSize'       => 'font-size',
            // core/button supports every typography key below, and save()
            // inlines each one: a key the attributes carry but the markup
            // omits fails block validation in the editor.
            'fontStyle'      => 'font-style',
            'fontWeight'     => 'font-weight',
            'letterSpacing'  => 'letter-spacing',
            'lineHeight'     => 'line-height',
            'textDecoration' => 'text-decoration',
            'textTransform'  => 'text-transform',
            'writingMode'    => 'writing-mode',
        );
        foreach ( $typographyMap as $attrName => $cssName ) {
            if ( isset($typography[$attrName]) && '' !== (string) $typography[$attrName] ) {
                $declarations[] = $cssName . ':' . (string) $typography[$attrName];
            }
        }

        return array(
            'classes' => implode(' ', $classes),
            'style'   => implode(';', $declarations),
        );
    }
    /**
     * @param array<string, mixed> $attrs
     */
    private function blockSupportAttrs(array $attrs, string $baseClass = '', ?string $styleOverride = null): string
    {
        $support = $this->styleSupport($attrs['style'] ?? null);
        $presetClasses = $this->presetColorClasses($attrs);
        $layoutClasses = $this->layoutClasses($attrs['layout'] ?? null, $baseClass);
        $alignmentClasses = $this->textAlignmentClasses($attrs);
        $classes = SourceDom::mergeClassNames($baseClass, $presetClasses, $support['classes'], $layoutClasses, $alignmentClasses, (string) ($attrs['className'] ?? ''), $this->fitTextClasses($attrs));
        $style = trim(
            (string) $support['style'] . ';' . (null === $styleOverride
                ? (string) ($attrs['inlineGeometryStyle'] ?? '')
                : $styleOverride),
            ';'
        );
        return HtmlSerialization::attributes(array(
            'id'    => (string) ($attrs['anchor'] ?? ''),
            'class' => $classes,
            'style' => $style,
        ));
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function textAlignmentClasses(array $attrs): string
    {
        $align = strtolower(trim((string) ($attrs['style']['typography']['textAlign'] ?? $attrs['textAlign'] ?? $attrs['align'] ?? '')));
        return in_array($align, array( 'left', 'center', 'right' ), true) ? 'has-text-align-' . $align : '';
    }

    /**
     * Core's fit-text typography support (core/paragraph, core/heading) derives
     * the `has-fit-text` class in `save()` whenever the `fitText` attribute is
     * true — the same supports-derived path as the other `has-*` classes above.
     * The class belongs only in the saved element's class list, after the
     * `className` tokens exactly as core serializes it (`class="src-p
     * has-fit-text"`); the `className` attribute itself stays clean, so the
     * stored markup round-trips the editor's save() validation unchanged.
     *
     * @param array<string, mixed> $attrs
     */
    private function fitTextClasses(array $attrs): string
    {
        return true === ($attrs['fitText'] ?? null) ? 'has-fit-text' : '';
    }

    /**
     * Serialize the canonical block `style` OBJECT into the has-* support classes
     * and inline CSS string WordPress emits in `save()`. A legacy raw `style`
     * string is passed through unchanged for backward compatibility.
     *
     * @param mixed $style
     * @return array{classes: string, style: string}
     */
    private function styleSupport(mixed $style): array
    {
        if ( is_array($style) ) {
            return $this->styleMapper()->serialize($style, true);
        }

        return array(
            'classes' => '',
            'style'   => is_string($style) ? $style : '',
        );
    }

    /**
     * @param array<string, mixed> $attrs
     */
    private function presetColorClasses(array $attrs): string
    {
        $classes = array();
        $textColor = $this->safeSlug((string) ($attrs['textColor'] ?? ''));
        if ( '' !== $textColor ) {
            $classes[] = 'has-' . $textColor . '-color';
            $classes[] = 'has-text-color';
        }

        $backgroundColor = $this->safeSlug((string) ($attrs['backgroundColor'] ?? ''));
        if ( '' !== $backgroundColor ) {
            $classes[] = 'has-' . $backgroundColor . '-background-color';
            $classes[] = 'has-background';
        }

        return implode(' ', $classes);
    }

    private function layoutClasses(mixed $layout, string $baseClass): string
    {
        if ( ! is_array($layout) ) {
            return '';
        }

        $type = $this->safeSlug((string) ($layout['type'] ?? ''));
        if ( ! in_array($type, array( 'constrained', 'flex', 'flow', 'grid' ), true) ) {
            return '';
        }

        return SourceDom::mergeClassNames(
            'is-layout-' . $type,
            '' !== $baseClass ? $baseClass . '-is-layout-' . $type : ''
        );
    }

    private function safeSlug(string $value): string
    {
        $value = strtolower(trim($value));
        return preg_match('/^[a-z0-9_-]+$/', $value) ? $value : '';
    }

    /**
     * Keep source-authored straight punctuation stable through wptexturize.
     */
    private function preserveRichTextPunctuation(string $html): string
    {
        $output = '';
        $inTag = false;
        $attributeQuote = '';
        $length = strlen($html);

        for ( $index = 0; $index < $length; ++$index ) {
            $character = $html[$index];
            if ( ! $inTag && '<' === $character ) {
                $inTag = true;
                $output .= $character;
                continue;
            }
            if ( $inTag ) {
                if ( '' !== $attributeQuote ) {
                    if ( $attributeQuote === $character ) {
                        $attributeQuote = '';
                    }
                } elseif ( '"' === $character || "'" === $character ) {
                    $attributeQuote = $character;
                } elseif ( '>' === $character ) {
                    $inTag = false;
                }
                $output .= $character;
                continue;
            }

            $output .= match ( $character ) {
                '"' => '&quot;',
                "'" => '&#039;',
                default => $character,
            };
        }

        return $output;
    }
}
