<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support;

use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\SrcsetParser;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use DOMElement;

/**
 * The files each device showed an image from.
 *
 * The capture offers them through a `<picture>` it puts around the image
 * ({@see CaptureEvidence::DEVICE_SOURCES}). The source had a plain image, and
 * its styles, its link and its box are those of a plain image. So the picture
 * folds back into the image before anything reads the page, and its sources
 * travel with the image to the block's metadata.
 */
final class DeviceImageSources
{
    /** Internal note on the image; never leaves the compiler. */
    public const ATTRIBUTE = 'data-blocks-engine-device-image-sources';

    /**
     * @return array<string, string> Empty without such a picture. Else, per file, the note every image showing it agrees on, or ''.
     */
    public static function fold(DOMElement $root): array
    {
        foreach ( iterator_to_array($root->getElementsByTagName('picture'), false) as $picture ) {
            $image = $picture->hasAttribute(CaptureEvidence::DEVICE_SOURCES) ? SourceDom::firstChildElement($picture, 'img') : null;
            // A family described by widths lowers by its picture.
            if ( ! $image instanceof DOMElement || null === $picture->parentNode || 1 === preg_match('/\s\d+w\s*(?:,|$)/', $image->getAttribute('srcset')) ) {
                continue;
            }
            $sources = array();
            foreach ( $picture->getElementsByTagName('source') as $source ) {
                $sources[] = array_filter(array(
                    'media'  => $source->getAttribute('media'),
                    'srcset' => $source->getAttribute('srcset'),
                    'sizes'  => $source->getAttribute('sizes'),
                ), static fn (string $value): bool => '' !== $value);
            }
            $image->setAttribute(self::ATTRIBUTE, (string) json_encode($sources, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            $picture->parentNode->replaceChild($image, $picture);
        }
        $notes = array();
        foreach ( $root->getElementsByTagName('img') as $image ) {
            $notes[$image->getAttribute('src')][$image->getAttribute(self::ATTRIBUTE)] = true;
        }
        $agreed = array_map(static fn (array $known): string => 1 === count($known) ? (string) array_key_first($known) : '', $notes);

        return array() === array_filter($notes, static fn (array $known): bool => array( '' => true ) !== $known) ? array() : $agreed;
    }

    /**
     * Put the picture back around the images of markup that ships as it is,
     * and return the element that now stands for the given one.
     */
    public static function unfold(DOMElement $root): DOMElement
    {
        foreach ( array( $root, ...iterator_to_array($root->getElementsByTagName('img'), false) ) as $image ) {
            $sources = json_decode($image->getAttribute(self::ATTRIBUTE), true);
            $image->removeAttribute(self::ATTRIBUTE);
            if ( ! is_array($sources) || null === $image->ownerDocument ) {
                continue;
            }
            $picture = $image->ownerDocument->createElement('picture');
            $picture->setAttribute('style', 'display:contents');
            foreach ( $sources as $attributes ) {
                $source = $image->ownerDocument->createElement('source');
                foreach ( $attributes as $name => $value ) {
                    $source->setAttribute($name, $value);
                }
                $picture->appendChild($source);
            }
            $image->parentNode?->replaceChild($picture, $image);
            $picture->appendChild($image);
            if ( $image === $root ) {
                $root = $picture;
            }
        }

        return $root;
    }

    /**
     * Take the notes off images that are no Image block: those inside text (a
     * paragraph, a button label, a caption) and the picture of a block such as
     * core/media-text, which kept only the file.
     *
     * The block that holds the image keeps its sources in its metadata, and the
     * theme puts the picture back when it renders
     * ({@see \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\InlineImageSourcesRuntime}).
     *
     * @param array<int, array<string, mixed>> $blocks The final block tree.
     * @param array<string, string> $notes What {@see self::fold()} returned.
     * @param callable(string): string $resolve The published URL of a file.
     * @return array<int, array<string, mixed>>
     */
    public static function releaseInline(array $blocks, array $notes, callable $resolve): array
    {
        $published = array();
        foreach ( $notes as $file => $note ) {
            $published[$resolve((string) $file)] = $note;
        }

        return array() === $notes ? $blocks : self::release($blocks, $published + $notes, $resolve);
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     * @param array<string, string> $notes
     * @param callable(string): string $resolve
     * @return array<int, array<string, mixed>>
     */
    private static function release(array $blocks, array $notes, callable $resolve): array
    {
        foreach ( $blocks as $index => $block ) {
            if ( ! is_array($block) ) {
                continue;
            }
            $inner = ArrayField::array($block, 'innerBlocks');
            $images = array();
            $ownSources = isset($block['attrs']['metadata']['blocksEngineImageSelection']['sources']);
            $block = self::withoutNotes(array( 'innerBlocks' => array() ) + $block, $images, $ownSources ? array() : $notes, $resolve);
            $block['innerBlocks'] = self::release($inner, $notes, $resolve);
            if ( array() !== $images ) {
                $block['attrs']['metadata'] = array_merge(ArrayField::array(ArrayField::array($block, 'attrs'), 'metadata'), array( RenderMetadataVocabulary::INLINE_IMAGE_SOURCES => array_values($images) ));
            }
            $blocks[$index] = $block;
        }

        return $blocks;
    }

    /**
     * @param array<string, array{src: string, sources: list<array<string, string>>}> $images
     * @param array<string, string> $notes
     * @param callable(string): string $resolve
     */
    private static function withoutNotes(mixed $value, array &$images, array $notes, callable $resolve): mixed
    {
        if ( is_array($value) ) {
            foreach ( $value as $key => $item ) {
                $value[$key] = self::withoutNotes($item, $images, $notes, $resolve);
            }
            return $value;
        }
        if ( ! is_string($value) || ! str_contains($value, '<img') ) {
            return $value;
        }

        // An image that already stands in its picture needs nothing.
        return preg_replace_callback('/<picture\b.*?<\/picture>|<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/is', static function (array $tag) use (&$images, $notes, $resolve): string {
            if ( 0 !== stripos($tag[0], '<img') ) {
                return $tag[0];
            }
            $attributes = HtmlTagScanner::attributes($tag[0]);
            $file = $attributes['src'] ?? '';
            $sources = self::resolvedSources($attributes[self::ATTRIBUTE] ?? $notes[$file] ?? '', $resolve);
            if ( array() !== $sources && '' !== $file ) {
                $images[$file] ??= array( 'src' => $file, 'sources' => $sources );
            }
            return preg_replace('/\s+' . self::ATTRIBUTE . '=(?:"[^"]*"|\'[^\']*\')/', '', $tag[0]) ?? $tag[0];
        }, $value) ?? $value;
    }

    /** Whether the theme puts pictures back into the text of this serialized markup. */
    public static function replaysInline(string $serializedBlocks): bool
    {
        return str_contains($serializedBlocks, '"' . RenderMetadataVocabulary::INLINE_IMAGE_SOURCES . '"');
    }

    /**
     * Keep `p > img` on an image the theme puts a picture around: the picture
     * adds no weight, so the cascade between the source's rules stays.
     */
    public static function reachingInlineImages(string $css): string
    {
        return (new CssStylesheetTransformer())->transformStyleRules($css, static function (string $prelude, string $body): string {
            $arms = str_contains($prelude, '>') ? CssStylesheetTransformer::splitSelectorList($prelude) : null;
            $restated = array();
            foreach ( $arms ?? array() as $arm ) {
                $restated[] = $arm;
                $tokens = CssSelectorTokenizer::tokenize($arm);
                $last = count($tokens['compounds']) - 1;
                if ( $tokens['supported'] && $last > 0 && '>' === $tokens['combinators'][$last - 1] && ! str_contains($tokens['compounds'][$last - 1], '.wp-block-image')
                    && ':where(picture)' !== $tokens['compounds'][$last - 1] && 1 === preg_match('/^img(?![\w-])/i', $tokens['compounds'][$last]) ) {
                    $start = $tokens['compound_spans'][$last]['start'];
                    $restated[] = substr($arm, 0, $start) . ':where(picture) > ' . substr($arm, $start);
                }
            }
            return (null === $arms ? $prelude : implode(',', $restated)) . '{' . $body . '}';
        });
    }

    /**
     * What the theme needs to put the picture back around the rendered image.
     *
     * @param callable(string): string $resolve The published URL of a file.
     * @return array{picture: array<string, string>, sources: list<array<string, string>>}|array{}
     */
    public static function selection(DOMElement $image, callable $resolve): array
    {
        $sources = self::resolvedSources($image->getAttribute(self::ATTRIBUTE), $resolve);

        return array() === $sources ? array() : array( 'picture' => array( 'style' => 'display:contents' ), 'sources' => $sources );
    }

    /**
     * @param callable(string): string $resolve
     * @return list<array<string, string>>
     */
    private static function resolvedSources(string $note, callable $resolve): array
    {
        $sources = json_decode($note, true);

        return array_values(array_map(
            static fn (array $source): array => array_replace($source, array( 'srcset' => SrcsetParser::rewrite((string) ($source['srcset'] ?? ''), $resolve) )),
            array_filter(is_array($sources) ? $sources : array(), 'is_array')
        ));
    }
}
