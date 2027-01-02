<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\HiddenStateResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use DOMElement;
use DOMText;

/** Diagnostic-only source evidence for a page that produced no blocks. */
final class EmptyPageSourceText
{
    /**
     * @param list<array<string,mixed>> $stylesheets
     * @param array<string,mixed> $boxTree
     */
    public static function message(string $html, array $stylesheets, array $boxTree): string
    {
        $message = 'Page compiled to empty block markup.';
        if ('' === trim($html)) return $message . ' Source text: 0 characters.';
        $document = HtmlSerialization::parseDocument($html);
        $root = $document->documentElement;
        if (!$root instanceof DOMElement) return $message . ' No source body text was available.';

        $viewport = null;
        $width = StyleResolver::DESKTOP_REFERENCE_WIDTH;
        $viewports = is_array($boxTree['viewports'] ?? null) ? $boxTree['viewports'] : array();
        foreach ($viewports as $name => $candidate) {
            $candidateWidth = $candidate['width'] ?? null;
            if (!is_numeric($candidateWidth)) continue;
            if (null === $viewport || $candidateWidth > $width) {
                $viewport = $name;
                $width = (float) $candidateWidth;
            }
        }
        $properties = HiddenStateResolver::VISUAL_HIDING_PROPERTIES;
        $resolve = AuthorStyleRules::resolver(AuthorStyleRules::declaring($stylesheets, $properties));
        $text = 0;
        $hiddenText = 0;
        $walk = static function (DOMElement $element, bool $hidden) use (&$walk, &$text, &$hiddenText, $boxTree, $viewport, $resolve, $properties, $width): void {
            if (in_array(strtolower($element->tagName), array('head', 'script', 'style', 'template'), true)) return;
            if (!$hidden) {
                $id = BoxTree::pageNodeId($element->getAttribute(BoxTree::NODE_ATTRIBUTE));
                $captured = null === $viewport || '' === $id ? array() : ($boxTree['nodes'][$id]['viewports'][$viewport]['used_styles'] ?? array());
                $hidden = $element->hasAttribute('hidden')
                    || HiddenStateResolver::visuallyHidden(is_array($captured) ? array_filter($captured, 'is_string') : array())
                    || HiddenStateResolver::visuallyHidden($resolve($element, $properties, $width));
            }
            foreach ($element->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $walk($child, $hidden);
                } elseif ($child instanceof DOMText) {
                    $length = mb_strlen(trim($child->textContent, " \t\n\r\0\x0B\u{00A0}"), 'UTF-8');
                    $text += $length;
                    if ($hidden) $hiddenText += $length;
                }
            }
        };
        $walk($root, false);

        return $message . sprintf(' Source text: %d characters; %d hidden by capture or source CSS.', $text, $hiddenText);
    }
}
