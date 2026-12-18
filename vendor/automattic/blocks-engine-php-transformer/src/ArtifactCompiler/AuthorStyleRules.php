<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Support\StylesheetActivation;
use DOMElement;

/**
 * A document's author style rules for a few properties, read from its
 * stylesheet assets and resolved on an element through the source cascade.
 * For artifact-level evidence that needs one declared value (an element's
 * `display`, an image's `aspect-ratio`) without a full conversion session.
 */
final class AuthorStyleRules
{
    /**
     * Rules declaring any of `$properties`, in stylesheet order, with a
     * stylesheet's own media attribute folded into its conditions.
     *
     * @param list<array<string, mixed>> $stylesheets
     * @param list<string> $properties
     * @return list<array{selectors: list<string>, declarations: array<string, string>, conditions: list<string>}>
     */
    public static function declaring(array $stylesheets, array $properties): array
    {
        $rules = array();
        $wanted = array_flip($properties);
        $transformer = new CssStylesheetTransformer();
        foreach ($stylesheets as $sheet) {
            if (!StylesheetActivation::active($sheet)) continue;
            $media = trim((string) ($sheet['media'] ?? ''));
            $transformer->visitStyleRules((string) ($sheet['cascade_content'] ?? $sheet['content'] ?? ''), static function (string $selectorList, string $body, array $conditions) use ($media, $wanted, &$rules): void {
                $declarations = array_intersect_key(SourceDeclarations::parse($body), $wanted);
                if (!$declarations) return;
                if ('' !== $media && 'all' !== $media) $conditions[] = '@media ' . $media;
                $rules[] = array('selectors' => CssStylesheetTransformer::splitSelectorList($selectorList) ?? array(), 'declarations' => $declarations, 'conditions' => $conditions);
            });
        }
        return $rules;
    }

    /**
     * The winning declarations of `$properties` on `$element` at a viewport
     * width, from `$rules` and the element's own style attribute.
     *
     * @param list<string> $properties
     * @param list<array<string, mixed>> $rules
     * @return array<string, string>
     */
    public static function resolve(SourceCascade $cascade, DOMElement $element, array $properties, array $rules, float $width): array
    {
        return $cascade->declarationsAtViewport($element, $properties, $rules, static function (string $selector) use ($element): bool {
            $match = CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($selector));
            return ($match['supported'] ?? false) && ($match['matches'] ?? false);
        }, $width);
    }
}
