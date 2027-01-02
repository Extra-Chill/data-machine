<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use DOMElement;

/**
 * A painted box around one bare label is that label's paragraph.
 *
 * A step number or a name plate is `<div class="badge"><div>1</div></div>`:
 * the outer box paints, pads and centres, the inner one only holds the
 * text. `<div class="badge">1</div>` already becomes one paragraph that is
 * the painted box ({@see InlineTextWrapperLowering}); the inner element adds
 * no box of its own, so the pair becomes the same paragraph.
 *
 * The box keeps its element, classes and rules. The label's text styles are
 * restated on it by a carrier that outranks the box's own text rules, as the
 * label's did by being nearer to the text. They are not important, so a
 * colour or size set on the block in the editor still wins.
 *
 * The label may state text styles only, the same at every width, and nothing
 * the box states may depend on the text styles it now takes.
 */
final class PaintedTextFrameFold
{
    private const TEXT_PROPERTY = '/^(?:font(?:-(?:family|size|style|weight|stretch))?|color|line-height|letter-spacing|word-spacing|text-(?:align|transform|indent))$/';

    /** What an ordinary block states without changing its box, by value. */
    private const NEUTRAL_VALUES = array(
        'display' => array( 'block' ),
        'position' => array( 'static' ),
        'box-sizing' => array( 'border-box', 'content-box' ),
        '-webkit-box-sizing' => array( 'border-box', 'content-box' ),
        '-moz-box-sizing' => array( 'border-box', 'content-box' ),
    );

    /** Boxes that lay a sole block out as they lay out its bare text. */
    private const BOX_DISPLAYS = array( 'block', 'flow-root', 'flex', 'inline-flex', 'grid', 'inline-grid', 'inline-block' );

    /** @var array<string, list<string>>|null */
    private ?array $variables = null;

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerSession $session,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly SourceBlockCreator $blocks,
        private readonly WrapperCoalescer $signals
    ) {
    }

    /**
     * @param array<string, mixed> $childBlock
     * @return array<string, mixed>|null
     */
    public function fold(DOMElement $box, array $childBlock): ?array
    {
        if ( 'core/paragraph' !== ($childBlock['blockName'] ?? null) || $this->signals->isBindingAnchor($childBlock) ) return null;
        $label = $this->signals->soleElementChildOf($box);
        if ( ! $label instanceof DOMElement || ! $this->isPlainBox($box) || ! $this->isPlainBox($label) ) return null;
        foreach ( $box->childNodes as $node ) {
            if ( XML_TEXT_NODE === $node->nodeType && '' !== trim((string) $node->nodeValue) ) return null;
        }
        // An inline element would become an item of its own in a flex box.
        if ( 0 !== SourceDom::childElementCount($label) || '' === trim($label->textContent) ) return null;

        $text = $this->labelTextStyles($label);
        if ( null === $text || ! $this->boxTakesTextStyles($box, $text) || ! $this->pseudoRulesAllow($box, $label) ) return null;

        // The block names the label's colour and family itself: its class list
        // is the box's, whose rules paint others.
        $attrs = self::withoutTextStyles($this->styleResolver->presentationAttributes($box), $text);
        if ( isset($text['color']) ) $attrs['style']['color']['text'] = $text['color'];
        if ( isset($text['font-family']) ) $attrs['style']['typography']['fontFamily'] = $text['font-family'];
        $own = ArrayField::array($childBlock, 'attrs');
        $content = $own['content'] ?? BlockFactory::paragraphContent($childBlock);
        if ( ! is_string($content) || '' === trim($content) ) return null;
        $attrs['content'] = $content;
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), HtmlCompilation::LOWERED_PARAGRAPH_CLASS, SourceDom::attr($label, 'class'), $this->carrier($box, $text));

        return $this->blocks->createBlock('core/paragraph', $attrs, array(), $box);
    }

    /** A `div` with no attribute but its classes and style, and no script role. */
    private function isPlainBox(DOMElement $element): bool
    {
        if ( 'div' !== strtolower($element->tagName) || SourceDom::hasClass($element, 'wp-block-group') ) return false;
        foreach ( BoxTree::authoredAttributes($element) as $attribute ) {
            if ( ! in_array(strtolower($attribute->nodeName), array( 'class', 'style' ), true) ) return false;
        }

        return ! $this->sourceElementClassifier->hasMotionStructureToken($element) && ! $this->runtimeIslands->isRuntimeDomTarget($element);
    }

    /**
     * The label's text styles, or null when it states anything else or a
     * value that some condition changes.
     *
     * @return array<string, string>|null
     */
    private function labelTextStyles(DOMElement $label): ?array
    {
        $text = array();
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($label, null) as $property => $values ) {
            $values = array_values(array_unique($values));
            if ( ! preg_match(self::TEXT_PROPERTY, $property) ) {
                foreach ( $values as $value ) {
                    if ( ! $this->isNeutral($property, CssValueInspector::comparable($value)) ) return null;
                }
                continue;
            }
            if ( 1 !== count($values) || CssValueInspector::isImportant($values[0]) ) return null;
            $text[ $property ] = $values[0];
        }
        if ( isset($text['font']) && array() !== preg_grep('/^(?:font-|line-height)/', array_keys($text)) ) return null;
        foreach ( $this->widths() as $width ) {
            $resolved = $this->styleResolver->authorViewport->atViewport($label, array_keys($text), $width);
            foreach ( $text as $property => $value ) {
                if ( CssValueInspector::comparable($resolved[ $property ] ?? '') !== CssValueInspector::comparable($value) ) return null;
            }
        }
        // The box holds the inherited value already.
        $text = array_filter($text, static fn (string $value): bool => ! in_array(CssValueInspector::comparable($value), array( 'inherit', 'unset', 'currentcolor' ), true));
        // A relative size would resolve against the box's parent instead.
        foreach ( array( 'font', 'font-size', 'font-weight' ) as $property ) {
            if ( isset($text[ $property ]) && ($this->readsVariable($text[ $property ], $label, '/%|\b(?:smaller|larger|bolder|lighter)\b/i') || self::isFontRelative($text[ $property ]) || preg_match('/%|\b(?:smaller|larger|bolder|lighter)\b/i', $text[ $property ])) ) return null;
        }

        return $text;
    }

    private function isNeutral(string $property, string $value): bool
    {
        if ( str_starts_with($property, '--') ) return false;
        if ( isset(self::NEUTRAL_VALUES[ $property ]) ) return in_array($value, self::NEUTRAL_VALUES[ $property ], true);

        return preg_match('/^(?:margin|padding)(?:-(?:top|right|bottom|left))?$/', $property)
            && array() === array_filter(CssValueSplitter::splitTopLevelWhitespace($value), static fn (string $length): bool => ! CssValueInspector::isZeroLength($length));
    }

    /**
     * Whether the box paints, lays its text out as it laid the label out,
     * and states no value that the label's text styles would change.
     *
     * @param array<string, string> $text
     */
    private function boxTakesTextStyles(DOMElement $box, array $text): bool
    {
        $setsFont = array() !== preg_grep('/^font/', array_keys($text));
        $paints = false;
        foreach ( $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($box, null) as $property => $values ) {
            $isText = 1 === preg_match(self::TEXT_PROPERTY, $property);
            foreach ( $values as $value ) {
                $comparable = CssValueInspector::comparable($value);
                if ( 'display' === $property && ! in_array($comparable, array_merge(self::BOX_DISPLAYS, array( 'none' )), true) ) return false;
                // These act on the box's own lines, which the label held.
                if ( preg_match('/^(?:text-(?:overflow|decoration.*)|-webkit-(?:line-clamp|box-orient)|line-clamp|columns?(?:-.+)?|writing-mode)$/', $property) ) return false;
                if ( $isText && CssValueInspector::isImportant($value) ) return false;
                if ( $setsFont && (self::isFontRelative($value) || $this->readsVariable($value, $box)) && ! preg_match('/^(?:color|background(?:-color|-image)?|border(?:-.+)?-color|font-family|font-weight)$/', $property) ) return false;
                if ( $setsFont && 'line-height' === $property && str_contains($value, '%') ) return false;
                if ( isset($text['color']) && ! $isText && (! $this->statesItsColor($property, $comparable) || $this->readsVariable($value, $box, '/currentcolor/i')) ) return false;
                $paints = $paints || (in_array($property, array( 'background', 'background-color', 'background-image' ), true) && CssValueInspector::backgroundPaints($value));
            }
        }

        return $paints;
    }

    /** Whether a painting declaration names a colour instead of taking the text's. */
    private function statesItsColor(string $property, string $value): bool
    {
        if ( str_contains($value, 'currentcolor') ) return false;
        if ( ! preg_match('/^(?:border(?:-(?:top|right|bottom|left))?|outline|box-shadow)$/', $property) ) {
            // A width or style alone leaves the colour to the text.
            return ! preg_match('/^(?:border(?:-(?:top|right|bottom|left))?|outline)-style$/', $property) || in_array($value, array( 'none', 'hidden' ), true);
        }

        return in_array($value, array( 'none', 'hidden', '0', '0px' ), true) || 1 === preg_match('/#[0-9a-f]{3,8}\b|\b(?:rgb|hsl|var)a?\(|\b(?:white|black|transparent)\b/', $value);
    }

    /**
     * Whether no rule for a state, a generated box or a line of either
     * element would be lost with the label or would take its text styles.
     */
    private function pseudoRulesAllow(DOMElement $box, DOMElement $label): bool
    {
        $cache = $this->session->sourceStyleResolutionState()->selectorMatchCache;
        foreach ( $this->session->authorStyleAnalysis()->styleRules() as $rule ) {
            foreach ( ArrayField::array($rule, 'selectors') as $entry ) {
                $selector = trim((string) ($entry['selector'] ?? ''));
                $hasElement = 1 === preg_match('/::|:(?:before|after|first-line|first-letter)\b/i', $selector);
                if ( ! $hasElement && (CssSelectorMatcher::parse($selector)['supported'] ?? false) && ! StyleResolver::selectorCarriesPseudoState($selector) ) continue;
                if ( $hasElement ) {
                    if ( str_contains(strtolower($selector), '::selection') ) continue;
                    $content = CssValueInspector::comparable((string) ($rule['declarations']['content'] ?? 'none'));
                    if ( preg_match('/:(?:before|after)\b/i', $selector) && in_array($content, array( 'none', 'normal' ), true) ) continue;
                }
                $host = WrapperCoalescer::widenedSelector($selector);
                $parsed = CssSelectorMatcher::parse($host);
                if ( ! $parsed['supported'] ) {
                    foreach ( array_merge(SourceDom::classNames($box), SourceDom::classNames($label)) as $class ) {
                        if ( str_contains($selector, '.' . $class) ) return false;
                    }
                    continue;
                }
                if ( $cache->matches($label, $host, $parsed, true)['matches'] || ($hasElement && $cache->matches($box, $host, $parsed, true)['matches']) ) return false;
            }
        }

        return true;
    }

    /**
     * The box's attributes without the text styles the label overrides: one
     * saved on the block would outrank the carrier.
     *
     * @param array<string, mixed> $attrs
     * @param array<string, string> $text
     * @return array<string, mixed>
     */
    private static function withoutTextStyles(array $attrs, array $text): array
    {
        foreach ( array_keys($text) as $property ) {
            if ( 'color' === $property ) {
                unset($attrs['textColor'], $attrs['style']['color']['text']);
                continue;
            }
            $names = 'font' === $property
                ? array( 'fontFamily', 'fontSize', 'fontStyle', 'fontWeight', 'lineHeight' )
                : array( lcfirst(str_replace('-', '', ucwords($property, '-'))) );
            foreach ( $names as $name ) {
                unset($attrs['style']['typography'][ $name ]);
                if ( in_array($name, array( 'fontFamily', 'fontSize' ), true) ) unset($attrs[ $name ]);
                if ( 'textAlign' === $name ) unset($attrs['align']);
            }
        }
        foreach ( array( 'color', 'typography' ) as $group ) {
            if ( array() === ($attrs['style'][ $group ] ?? null) ) unset($attrs['style'][ $group ]);
        }
        if ( array() === ($attrs['style'] ?? null) ) unset($attrs['style']);

        return $attrs;
    }

    /** @param array<string, string> $text */
    private function carrier(DOMElement $box, array $text): string
    {
        if ( array() === $text ) return '';
        $body = '';
        foreach ( $text as $property => $value ) $body .= $property . ':' . $value . ';';
        $ids = 0;
        foreach ( $this->session->authorStyleRuleCandidates($box) as $rule ) $ids = max($ids, substr_count($rule['selector'], '#'));
        $state = $this->session->layoutGeometryState();
        $carrier = $state->allocateCarrier('painted-text-frame' . "\n" . $ids . "\n" . $body);
        $state->registerRule($carrier, '.' . $carrier . str_repeat(':not(#' . $carrier . ')', 1 + $ids) . '{' . $body . '}');

        return $carrier;
    }

    /**
     * Whether a value reads a custom property that some rule sets to a
     * font-relative length or to something the pattern names, or whose value
     * is not known from the author's rules.
     *
     * @param list<string> $seen
     */
    private function readsVariable(string $value, DOMElement $element, string $pattern = '/(?!)/', array $seen = array()): bool
    {
        if ( ! str_contains($value, 'var(') ) return false;
        preg_match_all('/var\(\s*(--[\w-]+)/', $value, $names);
        if ( substr_count($value, 'var(') !== count($names[1]) ) return true;
        foreach ( array_diff(array_unique($names[1]), $seen) as $name ) {
            for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
                if ( preg_match('/' . preg_quote($name, '/') . '\s*:/', SourceDom::attr($node, 'style')) ) return true;
            }
            $values = $this->variableValues()[ $name ] ?? array();
            if ( array() === $values ) return true;
            foreach ( $values as $variable ) {
                if ( self::isFontRelative($variable) || preg_match($pattern, $variable) || $this->readsVariable($variable, $element, $pattern, array_merge($seen, array( $name ))) ) return true;
            }
        }

        return false;
    }

    /** @return array<string, list<string>> Every value the author's rules give each custom property. */
    private function variableValues(): array
    {
        if ( null !== $this->variables ) return $this->variables;
        $variables = array();
        foreach ( $this->session->authorStyleAnalysis()->styleRules() as $rule ) {
            foreach ( ArrayField::array($rule, 'declarations') as $property => $value ) {
                if ( str_starts_with((string) $property, '--') ) $variables[ $property ][] = (string) $value;
            }
        }

        return $this->variables = $variables;
    }

    /** @return list<float> A width in every range the author's breakpoints divide. */
    private function widths(): array
    {
        $breakpoints = $this->styleResolver->authorViewport->widthBreakpoints();
        $widths = array( max(1.0, ($breakpoints[0] ?? 1280.0) / 2) );
        foreach ( $breakpoints as $index => $breakpoint ) {
            $widths[] = $breakpoint;
            $widths[] = ($breakpoint + ($breakpoints[ $index + 1 ] ?? $breakpoint + 1000.0)) / 2;
        }

        return $widths;
    }

    private static function isFontRelative(string $value): bool
    {
        return 1 === preg_match('/(?<![\w-])[-+]?(?:\d+\.?\d*|\.\d+)(?:em|ex|ch|cap|ic|lh)\b/i', $value);
    }
}
