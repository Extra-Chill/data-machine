<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockMaterializer;
use DOMElement;

/**
 * Keeps a folded wrapper's `lang` and `dir` on the block that takes its place.
 *
 * Both are inherited by everything the wrapper held, and no class or style the
 * fold restates carries them. Core blocks have no attribute for either on
 * every root, so they ride in the runtime attribute metadata, which the render
 * filter restores on the block root.
 */
final class FoldedWrapperLanguage
{
    /**
     * The `lang` and `dir` an element sets, less one that restates what it
     * inherits. A page with no `dir` is `ltr`; `auto` depends on the element's
     * own text, so it never restates.
     *
     * @return array<string, string>
     */
    public static function declaredBy(DOMElement $element): array
    {
        $declared = array();
        if ($element->hasAttribute('lang') && 0 !== strcasecmp($element->getAttribute('lang'), self::inherited($element, 'lang') ?? "\0")) {
            $declared['lang'] = $element->getAttribute('lang');
        }
        $direction = self::direction($element);
        if (null !== $direction && ('auto' === $direction || $direction !== (self::inherited($element, 'dir') ?? 'ltr'))) {
            $declared['dir'] = $direction;
        }
        return $declared;
    }

    /**
     * The block a wrapper folded into, carrying the wrapper's language and
     * direction. A value the block or the wrapper's only child sets itself is
     * nearer to the content and wins.
     *
     * @param array<string, mixed> $block @return array<string, mixed>
     */
    public static function carry(DOMElement $wrapper, array $block): array
    {
        $declared = self::declaredBy($wrapper);
        if (array() === $declared || '' === (string) ($block['blockName'] ?? '')) return $block;
        $child = 1 === $wrapper->childElementCount ? $wrapper->firstElementChild : null;
        if ($child instanceof DOMElement) $declared = self::declaredBy($child) + $declared;
        $block['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] = ($block['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] ?? array()) + $declared;
        return $block;
    }

    /** The value of the nearest ancestor that sets `$name`, or null when none does. */
    private static function inherited(DOMElement $element, string $name): ?string
    {
        for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            $value = 'dir' === $name ? self::direction($ancestor) : ($ancestor->hasAttribute($name) ? $ancestor->getAttribute($name) : null);
            if (null !== $value) return $value;
        }
        return null;
    }

    private static function direction(DOMElement $element): ?string
    {
        $direction = strtolower(trim($element->getAttribute('dir')));
        return in_array($direction, array('ltr', 'rtl', 'auto'), true) ? $direction : null;
    }
}
