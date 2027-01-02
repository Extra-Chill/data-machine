<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * A source element around form fields, restated as a `div`.
 *
 * A form's `<p>` and `<span>` wrappers hold blocks once their fields are
 * converted, so they are containers, saved as the `div` a core/group (or a
 * provider's shell) writes. A `div` lays out differently from either: a `<p>`
 * has user-agent block margins and a `<span>` an inline box. Each is a class
 * whose support rule ({@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EngineSupportCss})
 * yields to every author rule.
 */
final class FormFieldFrame
{
    /** Stands for a `<p>`. */
    public const PARAGRAPH_CLASS = 'blocks-engine-form-paragraph-frame';

    /** Stands for a `<span>`. */
    public const INLINE_CLASS = 'blocks-engine-form-inline-frame';

    /** Source tags a core/group saves as its own `tagName`. */
    public const GROUP_TAGS = array('header', 'section', 'article', 'aside', 'footer');

    public static function isNativeTag(DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), array('div', 'p', 'span', ...self::GROUP_TAGS), true);
    }

    /** The class a `div` needs to keep the source tag's own box, or an empty string. */
    public static function boxClass(DOMElement $element): string
    {
        return match (strtolower($element->tagName)) {
            'p' => self::PARAGRAPH_CLASS,
            'span' => self::INLINE_CLASS,
            default => '',
        };
    }

    /**
     * Author rules reach a `<span>` in a label through its RichText marker,
     * which only an inline element can state. As a block of its own it takes
     * a semantic marker, which block creation writes with its classes.
     */
    public static function claimAuthorRules(DOMElement $element, HtmlTransformerSession $session): void
    {
        $path = (string) $element->getNodePath();
        $projections = $session->authorSelectorProjectionState();
        if ('span' === strtolower($element->tagName) && '' !== $projections->richTextMarker($path)) {
            $projections->ensureSemanticMarker($path);
        }
    }

    /**
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public static function withBoxClass(array $attrs, DOMElement $element): array
    {
        $class = self::boxClass($element);
        if ('' !== $class) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $class);
        }
        return $attrs;
    }
}
