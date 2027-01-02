<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorTokenizer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSyntaxScanner;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * An empty solid fill that covers a paint-free layer is the layer's paint.
 *
 * Site builders paint a box as `<div class="layer"><div class="fill"></div>
 * </div>`, which lowers to a Group holding only an empty Group. When the box
 * tree proves the fill paints one solid colour over exactly the layer's box
 * ({@see BoxTreeWrapperEvidence::solidFillColor()}), the layer takes that
 * colour inline, keeps its classes, and the fill is dropped. Content, other
 * attributes, references, interaction-state rules, or author selectors whose
 * match could depend on the fill keep both.
 */
final class SolidFillLayerLowering
{
    private const TAGS = array('div', 'span');

    /** Interaction states whose rules could repaint the fill. */
    private const STATES = array('hover', 'focus', 'focus-visible', 'focus-within', 'active');

    /** @var list<array{0: 'has'|'empty', 1: string}>|null */
    private ?array $structureSelectors = null;

    public function __construct(
        private readonly BoxTreeWrapperEvidence $evidence,
        private readonly AuthorStyleAnalysis $authorStyles,
        private readonly SourceStyleResolutionState $styles,
        private readonly StyleResolver $styleResolver,
        private readonly RuntimeIslandAnalyzer $runtimeIslands
    ) {
    }

    /** Fold every proven fill into its layer; returns how many were folded. */
    public function lower(DOMElement $root): int
    {
        if (! $this->evidence->hasEvidence()) return 0;
        $folds = array();
        $references = self::references($root);
        foreach ($root->getElementsByTagName('*') as $fill) {
            if (! $fill instanceof DOMElement) continue;
            $layer = $fill->parentNode;
            if (! $layer instanceof DOMElement) continue;
            $color = $this->fillColor($layer, $fill, $references);
            if (null !== $color) $folds[] = array($layer, $fill, $color);
        }
        $folded = 0;
        foreach ($folds as [$layer, $fill, $color]) {
            SourceDeclarations::addInline($layer, 'background-color:' . $color);
            while (null !== $layer->firstChild) $layer->removeChild($layer->firstChild);
            ++$folded;
        }
        if (0 < $folded) $this->styles->invalidateSelectorMatches();
        return $folded;
    }

    /** @param array<string, list<DOMElement>> $references */
    private function fillColor(DOMElement $layer, DOMElement $fill, array $references): ?string
    {
        if (! in_array(strtolower($layer->tagName), self::TAGS, true) || ! in_array(strtolower($fill->tagName), self::TAGS, true)) return null;
        foreach ($layer->childNodes as $child) {
            if ($child instanceof DOMElement ? ! $child->isSameNode($fill) : (XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent))) return null;
        }
        foreach ($fill->childNodes as $child) {
            if ($child instanceof DOMElement || (XML_TEXT_NODE === $child->nodeType && '' !== trim((string) $child->textContent))) return null;
        }
        foreach (array($layer, $fill) as $element) {
            foreach ($element->attributes ?? array() as $attribute) {
                $name = strtolower($attribute->name);
                if (! in_array($name, array('class', 'style', 'id'), true) && ! str_starts_with($name, 'data-')) return null;
            }
        }
        $color = $this->evidence->solidFillColor($layer, $fill);
        if (null === $color) return null;
        if ($this->runtimeIslands->isRuntimeDomTarget($fill) || $this->referenced($fill, $references)) return null;
        if (array() !== $this->styles->matchingRules($fill, 'state-families')) return null;
        foreach (self::STATES as $state) {
            if (null !== $this->styleResolver->statePaintValue($fill, $state, 'background-color')) return null;
        }
        return $this->structureSelectorsHold($layer, $fill) ? $color : null;
    }

    /**
     * Whether no author selector can match differently once the fill is gone.
     *
     * The fill is an empty only child, so dropping it changes no sibling
     * position, and only two selector shapes can read it: `:has(R)` where the
     * fill can be the subject of R, and `:empty` or `:blank` on the layer. Any
     * other selector matches the same elements before and after. Each shape is
     * tested over-broadly (R anchored at any element, the layer against the
     * compound without the emptiness test), and a selector the matcher does not
     * support keeps the fill.
     */
    private function structureSelectorsHold(DOMElement $layer, DOMElement $fill): bool
    {
        foreach ($this->structureSelectors() as [$kind, $selector]) {
            $match = CssSelectorMatcher::matches('has' === $kind ? $fill : $layer, $this->styles->parsedSelector($selector), true);
            if (! $match['supported'] || $match['matches']) return false;
        }
        return true;
    }

    /**
     * Selectors a dropped fill could change, from every author rule: each
     * `:has()` argument anchored at any element, and each compound that tests
     * emptiness with the test removed.
     *
     * @return list<array{0: 'has'|'empty', 1: string}>
     */
    private function structureSelectors(): array
    {
        if (null !== $this->structureSelectors) return $this->structureSelectors;
        $selectors = array();
        foreach ($this->authorStyles->styleRules() as $rule) {
            foreach ((array) ($rule['selectors'] ?? array()) as $entry) {
                $text = (string) ($entry['selector'] ?? '');
                if (1 !== preg_match('/:(?:has\(|empty\b|blank\b)/i', $text)) continue;
                foreach (self::hasArguments($text) as $argument) {
                    $selectors[] = array('has', '* ' . self::withoutFocus($argument));
                }
                foreach (self::emptinessCompounds($text) as $compound) {
                    $selectors[] = array('empty', $compound);
                }
            }
        }
        return $this->structureSelectors = $selectors;
    }

    /** @return list<string> The relative selectors inside every `:has()`; an unreadable one is `''`, which matches anything. */
    private static function hasArguments(string $selector): array
    {
        $arguments = array();
        for ($offset = 0; false !== ($at = stripos($selector, ':has(', $offset)); $offset = $open + 1) {
            $open = $at + 4;
            $close = CssSyntaxScanner::matchingClose($selector, $open);
            $list = null === $close ? null : CssStylesheetTransformer::splitSelectorList(substr($selector, $open + 1, $close - $open - 1));
            if (null === $list) return array('');
            foreach ($list as $argument) $arguments[] = trim($argument);
        }
        return $arguments;
    }

    /**
     * A `:has()` argument with its focus tests settled for the fill.
     *
     * The fill holds only class, id, style and data attributes and no
     * children, so it is never focused and contains no focus: a focus test in
     * the argument's subject compound is false for it. Elsewhere one is
     * widened to match any element, unless the argument negates something,
     * where widening would narrow; there it stays and keeps the fill.
     */
    private static function withoutFocus(string $argument): string
    {
        $focus = '/:focus(?:-visible|-within)?(?![\w(-])/i';
        // Blank a leading relative combinator without moving offsets.
        $spans = CssSelectorTokenizer::tokenize((string) preg_replace('/^(\s*)[>+~]/', '$1 ', $argument))['compound_spans'];
        $subject = array() === $spans ? strlen($argument) : $spans[count($spans) - 1]['start'];
        $context = substr($argument, 0, $subject);
        if (! str_contains(strtolower($context), ':not(')) $context = (string) preg_replace($focus, ':is(*)', $context);
        return $context . preg_replace($focus, ':not(*)', substr($argument, $subject));
    }

    /**
     * Each selector prefix ending at a compound that tests `:empty` or
     * `:blank`, without the test. A test nested in a function argument or a
     * string yields `''`, which the matcher does not support, so it keeps the fill.
     *
     * @return list<string>
     */
    private static function emptinessCompounds(string $selector): array
    {
        $compounds = array();
        foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array($selector) as $alternative) {
            if (1 !== preg_match('/:(?:empty|blank)\b/i', $alternative, $found, PREG_OFFSET_CAPTURE)) continue;
            $state = CssSyntaxScanner::state();
            for ($i = 0; $i < $found[0][1];) $i = CssSyntaxScanner::consume($alternative, $i, $state) ?? $i + 1;
            if (! CssSyntaxScanner::isTopLevel($state)) {
                $compounds[] = '';
                continue;
            }
            $end = strlen($alternative);
            foreach (CssSelectorTokenizer::tokenize($alternative)['compound_spans'] as $span) {
                if ($span['end'] > $found[0][1]) {
                    $end = $span['end'];
                    break;
                }
            }
            $prefix = (string) preg_replace('/:(?:empty|blank)\b|::?(?:before|after|marker|placeholder|selection|first-line|first-letter)\b/i', '', substr($alternative, 0, $end));
            $compounds[] = '' === trim($prefix) || 1 === preg_match('/[\s>+~]$/', rtrim($prefix, ' ')) ? '*' : trim($prefix);
        }
        return $compounds;
    }

    /**
     * Whether a link, label, ARIA relation or page script names the fill by its id.
     *
     * @param array<string, list<DOMElement>> $references {@see references()}
     */
    public function referenced(DOMElement $fill, array $references): bool
    {
        $id = trim($fill->getAttribute('id'));
        if ('' === $id) return false;
        if (str_contains($this->evidence->sourceScriptText(), $id)) return true;
        foreach ($references[$id] ?? array() as $element) {
            if (! $element->isSameNode($fill)) return true;
        }
        return false;
    }

    /**
     * The elements of the root's document that name another by id, per id they name.
     *
     * @return array<string, list<DOMElement>>
     */
    public static function references(DOMElement $root): array
    {
        $references = array();
        foreach ($root->ownerDocument?->getElementsByTagName('*') ?? array() as $element) {
            $href = $element->getAttribute('href');
            if (false !== ($hash = strpos($href, '#'))) $references[rawurldecode(substr($href, $hash + 1))][] = $element;
            foreach (array('for', 'aria-labelledby', 'aria-describedby', 'aria-controls', 'aria-owns', 'aria-activedescendant', 'list', 'form', 'headers', 'popovertarget', 'commandfor') as $attribute) {
                if (! $element->hasAttribute($attribute)) continue;
                foreach (SourceDom::tokens($element->getAttribute($attribute)) as $id) $references[$id][] = $element;
            }
        }
        return $references;
    }
}
