<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssValueSplitter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/** Empty-box footprint policies. Conditional and structural evidence stay distinct. */
final class EmptyElementFootprint
{
    private const VERTICAL_SPACE = array( 'height', 'min-height', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' );

    private const MARGINS = array( 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-block', 'margin-block-start', 'margin-block-end', 'margin-inline', 'margin-inline-start', 'margin-inline-end' );

    private function isOutOfFlow(array $declarations, bool $stripImportant = true): bool
    {
        $position = (string) ($declarations['position'] ?? '');
        return in_array($stripImportant ? CssValueInspector::comparable($position) : strtolower(trim($position)), array( 'absolute', 'fixed' ), true);
    }

    private function hasPositiveLength(array $declarations, array $properties, ?DOMElement $element = null): bool
    {
        foreach ( $properties as $property ) {
            if ( ! isset($declarations[$property]) ) continue;
            $value = $this->styleResolver->customProperties->resolve($declarations[$property], $element);
            if ( $this->isPositiveLength($value) ) return true;
            // Percentage padding sizes even a childless box: its reference is
            // the containing block's width, not this element's content height.
            // Do not broaden definite-length checks (e.g. grid tracks) globally.
            if ( str_starts_with($property, 'padding')
                && 1 === preg_match('/^\+?(\d+(?:\.\d+)?|\.\d+)%$/', trim($value), $matches)
                && 0 < (float) $matches[1]
            ) return true;
        }
        return false;
    }

    /** A `clamp()`, `min()` or `max()` of lengths is positive when its result is. */
    private function isPositiveLength(string $value): bool
    {
        if ( 1 !== preg_match('/^(clamp|min|max)\((.*)\)$/is', trim($value), $function) ) {
            return $this->sourceElementClassifier->isPositiveCssLength($value);
        }
        $arguments = CssValueSplitter::splitTopLevel($function[2], array( ',' ));
        $positive = array_filter($arguments, $this->isPositiveLength(...));

        return match ( strtolower($function[1]) ) {
            'clamp' => isset($positive[0]) || isset($positive[1], $positive[2]),
            'min' => array() !== $arguments && count($positive) === count($arguments),
            'max' => array() !== $positive,
        };
    }

    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly HostBlockGapEncoder $sourceMargins,
        private readonly SourceStyleResolutionState $sourceStyles
    ) {
    }

    /**
     * Non-style policy is lazy: runtime/identity queries retain their original
     * ordering relative to footprint checks, without callbacks into compilation.
     * @param iterable<string, bool|array> $policy
     */
    public function shouldPreserveEmptyVisualElement(DOMElement $element, iterable $policy): bool
    {
        $paintDeclarations = null;
        foreach ( $policy as $reason => $value ) {
            switch ( $reason ) {
                case 'drop':
                    return false;
                case 'hidden':
                    $inline = SourceDeclarations::inline($element);
                    $opacity = CssValueInspector::declared($inline, 'opacity');
                    $paintDeclarations = array_merge($this->styleResolver->structuralPresentationDeclarations($element), $inline);
                    $authoredPaint = array() !== array_intersect_key($paintDeclarations, array_flip(array( 'background', 'background-color', 'background-image' )));
                    if ( $value && ! (is_numeric($opacity) && 0.0 === (float) $opacity && $authoredPaint) ) return false;
                    break;
                case 'keep':
                    if ( $value ) return true;
                    break;
                case 'layout':
                    if ( $this->isEmptyLayoutItemSpacer($element) ) return true;
                    break;
                case 'inline':
                    return $value || $this->isEmptyVisualInlineCandidate($element)
                        || ($this->hasEmptyVisualBlockDisplay($element) && $this->hasVisibleEmptyVisualPaint($paintDeclarations ?? array(), $element))
                        || $this->occupiesDefiniteGridCell($element);
                case 'block':
                    if ( $value || $this->hasFlowClear($element) || $this->hasRenderableEmptyBlockBox($element) ) return true;
                    break;
                case 'viewport':
                    if ( $this->hasRenderableEmptyBoxAtAnyViewport($element, $value) || $this->occupiesDefiniteGridCell($element) ) return true;
                    break;
            }
        }
        return $this->isEmptyVisualInlineCandidate($element);
    }

    /**
     * `opacity:0` and `visibility:hidden` stop a box from painting, not from
     * taking space: an in-flow box keeps its padding, border, and definite
     * size, and a painted ancestor shows that space. Only a box that is not
     * rendered, is out of flow, or is a zero box takes none.
     */
    public function occupiesInFlowSpace(DOMElement $element): bool
    {
        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        if ( $this->isOutOfFlow($declarations)
            || in_array(CssValueInspector::declared($declarations, 'display'), array( 'none', 'contents' ), true)
        ) {
            return false;
        }
        foreach ( array_merge(self::VERTICAL_SPACE, array( 'width', 'min-width', 'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-width', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width' )) as $property ) {
            $value = $this->styleResolver->customProperties->resolve((string) ($declarations[$property] ?? ''), $element);
            foreach ( preg_split('/\s+/', CssValueInspector::comparable($value)) ?: array() as $token ) {
                if ( $this->sourceElementClassifier->isPositiveCssLength($token) ) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether an element that renders nothing still takes a share of its
     * parent's layout: a sized table cell, or a sized or growing flex item.
     * Reads the element's cascaded declarations (every matching rule in
     * cascade order, then inline style), so a slot assembled from separate
     * rules counts the same as one declared in a single rule.
     */
    public function reservesLayoutSlot(DOMElement $element): bool
    {
        return $this->isEmptyLayoutItemSpacer($element);
    }

    private function isEmptyLayoutItemSpacer(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }
        // Callers ask only once the subtree has rendered nothing. A table
        // cell's own width holds even when it wraps empty descendants (#6768);
        // flex sizing evidence still requires a childless box.
        $tableCellOnly = 0 !== SourceDom::childElementCount($element);
        $parentProperties = array( 'display', 'flex-direction' );
        $properties = array( 'position', 'display', 'width', 'min-width', 'height', 'min-height', 'flex-basis', 'flex-grow', 'flex', ...self::MARGINS );
        $parentDeclared = $declared = array();
        $conditions = array('' => array());
        foreach (array(array($parent, $parentProperties), array($element, $properties)) as $index => [$node, $wanted]) {
            foreach ($wanted as $property) {
                $presentation = $this->styleResolver->conditionalStyle()->declaredPresentation($node, $property);
                if (0 === $index) $parentDeclared[$property] = $presentation;
                else $declared[$property] = $presentation;
                foreach ($presentation->conditionStacks() as $stack) {
                    $conditions[implode("\n", $stack)] = $stack;
                }
            }
        }
        $parentBase = $this->styleResolver->structuralPresentationDeclarations($parent);
        $base = $this->styleResolver->structuralPresentationDeclarations($element);
        $parentInline = SourceDeclarations::inline($parent);
        $inline = SourceDeclarations::inline($element);
        foreach ($conditions as $stack) {
            // Read both boxes in the same responsive state. Never combine a
            // phone flex parent with a size declared only for desktop (#4276).
            $read = static function (array $base, array $declared, array $inline) use ($stack): array {
                foreach ($declared as $property => $presentation) {
                    $value = $presentation->resolvedValueWhere(static fn (array $query): bool => array() === array_diff($query, $stack));
                    if ('' !== $value) $base[$property] = $value;
                }
                return array_merge($base, $inline);
            };
            if ($this->emptyLayoutItemHasFootprint($element, $read($parentBase, $parentDeclared, $parentInline), $read($base, $declared, $inline), $tableCellOnly)) {
                return true;
            }
        }
        return false;
    }

    private function emptyLayoutItemHasFootprint(DOMElement $element, array $parentDeclarations, array $declarations, bool $tableCellOnly = false): bool
    {
        if ( $this->isOutOfFlow($declarations)
            || in_array(CssValueInspector::declared($declarations, 'display'), array( 'none', 'contents' ), true)
        ) {
            return false;
        }
        $hasSize = fn (string $value): bool => $this->sourceElementClassifier->isPositiveCssLength($value)
            || (1 === preg_match('/^\+?(\d+(?:\.\d+)?|\.\d+)%$/', trim($value), $matches) && 0 < (float) $matches[1]);
        // A table cell takes its declared width out of the table's row even
        // when it is empty; dropping it hands that width to its siblings.
        if ( 'table-cell' === CssValueInspector::declared($declarations, 'display') ) {
            foreach ( array( 'width', 'min-width' ) as $property ) {
                if ( $hasSize($this->styleResolver->customProperties->resolve((string) ($declarations[$property] ?? ''), $element)) ) {
                    return true;
                }
            }
        }
        $display = CssValueInspector::declared($parentDeclarations, 'display');
        if ( $tableCellOnly || ! in_array($display, array( 'flex', 'inline-flex' ), true) ) {
            return false;
        }

        $column = in_array(CssValueInspector::declared($parentDeclarations, 'flex-direction'), array( 'column', 'column-reverse' ), true);
        $properties = $column ? array( 'height', 'min-height', 'flex-basis' ) : array( 'width', 'min-width', 'flex-basis' );
        foreach ( $properties as $property ) {
            $value = $this->styleResolver->customProperties->resolve((string) ($declarations[$property] ?? ''), $element);
            if ( $hasSize($value) ) {
                return true;
            }
        }
        // An auto margin along the main axis takes the row's free space, so an
        // empty item with one is what pushes its siblings to the far edge.
        if ( $this->hasAutoMainAxisMargin($element, $declarations, $column) ) {
            return true;
        }
        // Positive growth reserves free space even with a zero basis. A
        // shrink factor alone (including the default 0 1 auto) does not.
        $grow = CssValueInspector::declared($declarations, 'flex-grow');
        if ( is_numeric($grow) && 0 < (float) $grow ) {
            return true;
        }
        $flex = $this->styleResolver->customProperties->resolve((string) ($declarations['flex'] ?? ''), $element);
        $parts = SourceDom::tokens($flex);
        $basis = (string) (count($parts) >= 3 ? $parts[2] : (count($parts) === 2 && ! is_numeric($parts[1]) ? $parts[1] : ($parts[0] ?? '')));
        return 'auto' === $flex
            || (isset($parts[0]) && is_numeric($parts[0]) && 0 < (float) $parts[0])
            || $hasSize($basis);
    }

    /** @param array<string, string> $declarations */
    private function hasAutoMainAxisMargin(DOMElement $element, array $declarations, bool $column): bool
    {
        $axis = $column
            ? array( 'margin-top', 'margin-bottom', 'margin-block', 'margin-block-start', 'margin-block-end' )
            : array( 'margin-left', 'margin-right', 'margin-inline', 'margin-inline-start', 'margin-inline-end' );
        foreach ( $axis as $property ) {
            $value = CssValueInspector::comparable($this->styleResolver->customProperties->resolve((string) ($declarations[$property] ?? ''), $element));
            if ( in_array('auto', SourceDom::tokens($value), true) ) {
                return true;
            }
        }
        $margin = CssValueInspector::comparable($this->styleResolver->customProperties->resolve((string) ($declarations['margin'] ?? ''), $element));
        if ( ! str_contains($margin, 'auto') ) {
            return false;
        }
        $sides = CssValueInspector::expandBoxShorthand($margin);

        // A longhand states its own side over the shorthand.
        return ('auto' === $sides[ $column ? 0 : 1 ] && ! isset($declarations[ $axis[ $column ? 0 : 1 ] ]))
            || ('auto' === $sides[ $column ? 2 : 3 ] && ! isset($declarations[ $axis[ $column ? 1 : 0 ] ]));
    }

    /**
     * An empty element that clears floats still sizes its block container.
     * `clear` is outside the source-style allow-list, so it resolves from the
     * author analysis, which keeps every declaration, the element's inline
     * style included (#7649).
     */
    public function hasFlowClear(DOMElement $element): bool
    {
        $clear = $this->styleResolver->authorStructuralDeclarations($element)['clear'] ?? 'none';
        return 'none' !== CssValueInspector::comparable((string) $clear);
    }

    /**
     * Whether a table without rows still moves or paints anything. With
     * collapsed borders it has neither border nor padding, so only its height
     * and its effect on the margins around it count; an item of a flex or grid container also takes a gap
     * or a cell.
     */
    public function rowlessTableOccupiesSpace(DOMElement $table): bool
    {
        $conditional = $this->styleResolver->conditionalStyle();
        $declarations = $this->styleResolver->structuralPresentationDeclarations($table);
        if ( 'none' === CssValueInspector::declared($declarations, 'display')
            && array( 'none' ) === array_values(array_unique(array_map(CssValueInspector::comparable(...), $conditional->authorDeclaredValuesAtAnyViewport($table, array( 'display' ))['display'] ?? array( 'none' ))))
        ) {
            return false;
        }

        $box = array( 'height', 'min-height' );
        $paint = array( 'outline', 'box-shadow' );
        if ( 'collapse' !== CssValueInspector::declared($declarations, 'border-collapse') ) {
            $box = self::VERTICAL_SPACE;
            $paint = array_merge($paint, array( 'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-color', 'border-width' ));
        }
        if ( $this->hasPositiveLength($declarations, $box, $table)
            || $this->hasVisibleEmptyVisualPaint(array_intersect_key($declarations, array_flip($paint)), $table)
            || $this->hasFlowClear($table)
            || $this->subtreeHasPaintedPseudo($table, $this->sourceStyles->pseudoElementRules())
            || ( ! $this->isOutOfFlow($declarations) && $this->sourceMargins->emptyTableSpacesFlow($table) )
        ) {
            return true;
        }

        // A box or margin stated for some viewports only, or an item slot at any of them.
        foreach ( $this->sourceStyles->matchingRules($table, 'conditional') as $rule ) {
            foreach ( array_intersect_key($rule['declarations'], array_flip(array_merge($box, $paint, self::MARGINS))) as $value ) {
                if ( $this->cssValueIsNonZero((string) $value) ) {
                    return true;
                }
            }
        }
        $parent = $table->parentNode;
        foreach ( $parent instanceof DOMElement && ! $this->isOutOfFlow($declarations) ? $conditional->authorDeclaredValuesAtAnyViewport($parent, array( 'display' ))['display'] ?? array() : array() as $display ) {
            if ( in_array(CssValueInspector::comparable($display), array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a replaced element with nothing to show still moves or paints
     * anything: at some viewport it has a box that is in flow, or the author
     * gives that box paint of its own at rest or in a state.
     */
    public function unpaintedReplacedBoxIsVisible(DOMElement $element): bool
    {
        $conditional = $this->styleResolver->conditionalStyle();
        $everywhere = static fn (string $property, string $value): bool => $conditional->hasPropertyValueAtEveryViewport($element, $property, $value);
        $displays = $conditional->authorDeclaredValuesAtAnyViewport($element, array( 'display' ));
        // `contents` on a replaced element computes to `none`.
        if ( $everywhere('display', 'none') || $everywhere('display', 'contents') || ( $element->hasAttribute('hidden') && array() === $displays ) ) {
            return false;
        }
        if ( ! $everywhere('position', 'absolute') && ! $everywhere('position', 'fixed') ) {
            return true;
        }
        $declared = $conditional->authorDeclaredValuesAtAnyViewport($element, null);
        foreach ( $conditional->stateAndPseudoElementDeclarations($element) as $declarations ) {
            foreach ( $declarations as $property => $value ) {
                $declared[$property][] = $value;
            }
        }
        foreach ( $declared as $property => $values ) {
            foreach ( $values as $value ) {
                if ( $this->hasVisibleEmptyVisualPaint(array( $property => $value ), $element) ) {
                    return true;
                }
            }
        }

        return $this->declaresVisibleLine($declared, 'border', $element) || $this->declaresVisibleLine($declared, 'outline', $element);
    }

    /**
     * Whether style and width longhands together can draw a line. A style
     * without any declared width draws the initial `medium` one.
     *
     * @param array<string, list<string>> $declared
     */
    private function declaresVisibleLine(array $declared, string $family, DOMElement $element): bool
    {
        $styled = $zero = $wide = false;
        foreach ( $declared as $property => $values ) {
            if ( 1 !== preg_match('/^' . $family . '(?:-(?:top|right|bottom|left|block|inline)(?:-(?:start|end))?)?(?:-(?:style|width))?$/', $property) ) {
                continue;
            }
            foreach ( $values as $value ) {
                foreach ( SourceDom::tokens(CssValueInspector::comparable($this->styleResolver->customProperties->resolve($value, $element))) as $token ) {
                    if ( in_array($token, array( 'solid', 'dashed', 'dotted', 'double', 'groove', 'ridge', 'inset', 'outset', 'auto' ), true) ) {
                        $styled = true;
                    } elseif ( in_array($token, array( 'thin', 'medium', 'thick' ), true) || $this->sourceElementClassifier->isPositiveCssLength($token) ) {
                        $wide = true;
                    } elseif ( 1 === preg_match('/^0(?:\.0+)?[a-z]*$/', $token) ) {
                        $zero = true;
                    }
                }
            }
        }

        return $styled && ( $wide || ! $zero );
    }

    private function hasRenderableEmptyBlockBox(DOMElement $element): bool
    {
        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        if ( $this->hasAuthoredGridTracks($element) ) {
            return true;
        }
        if ( $this->hasPositiveLength($declarations, self::VERTICAL_SPACE, $element) || $this->hasVisibleEmptyVisualPaint($declarations, $element)
            || $this->sourceMargins->hasContributingEmptyMargin($element) ) {
            return true;
        }
        // Structural block policy historically compares the literal position.
        if ( ! $this->isOutOfFlow($declarations, false) ) {
            return false;
        }

        return $this->hasPositiveLength($declarations, array( 'width', 'min-width', 'height', 'min-height' ), $element)
            || isset($declarations['inset'])
            || ( isset($declarations['left']) && isset($declarations['right']) )
            || ( isset($declarations['top']) && isset($declarations['bottom']) );
    }

    public function hasVisibleEmptyVisualPaint(array $declarations, ?DOMElement $element = null): bool
    {
        if ( $element instanceof DOMElement ) {
            foreach ( array('background', 'background-color', 'background-image', 'box-shadow', 'outline', 'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-color') as $property ) {
                if ( isset($declarations[$property]) ) {
                    $declarations[$property] = $this->styleResolver->customProperties->resolvePossiblePaint($declarations[$property], $element);
                }
            }
        }

        foreach ( array( 'background', 'background-color', 'background-image', 'box-shadow', 'outline', 'border', 'border-top', 'border-right', 'border-bottom', 'border-left' ) as $property ) {
            if ( ! isset($declarations[$property]) ) continue;
            $value = $this->styleResolver->customProperties->resolve($declarations[$property], $element);
            if ( str_starts_with($property, 'border') ? $this->sourceElementClassifier->isVisibleEmptyVisualBorder($value) : $this->sourceElementClassifier->isVisibleEmptyVisualPaint($value) ) return true;
        }

        return isset($declarations['border-color'], $declarations['border-width'])
            && $this->sourceElementClassifier->isVisibleEmptyVisualPaint($this->styleResolver->customProperties->resolve($declarations['border-color'], $element))
            && $this->sourceElementClassifier->isPositiveCssLength($this->styleResolver->customProperties->resolve($declarations['border-width'], $element));
    }

    public function shouldPreserveEmptyVisualFigure(DOMElement $figure, string $renderedText, array $pseudoRules): bool
    {
        if ( '' !== $renderedText || 0 !== SourceDom::childElementCount($figure) ) {
            return false;
        }

        $declarations = $this->styleResolver->structuralPresentationDeclarations($figure);
        if ( ! $this->hasPositiveLength($declarations, array( 'height', 'min-height' ), $figure) ) {
            return false;
        }

        if ( $this->hasVisibleEmptyVisualPaint($declarations, $figure) ) {
            return true;
        }

        foreach ( $pseudoRules as $rule ) {
            if ( $this->sourceStyles->matches($figure, $rule['selector']) && $this->hasVisibleEmptyVisualPaint($rule['declarations'], $figure) ) {
                return true;
            }
        }

        return false;
    }

    public function cssDeclarationsPaintOrOccupySpace(string $declarations): bool
    {
        $declared = array();
        foreach ( SourceDeclarations::parse($declarations) as $property => $value ) {
            $declared[strtolower(trim((string) $property))] = trim((string) $value);
        }

        $hasHeight = ( isset($declared['height']) && $this->cssValueIsNonZero($declared['height']) )
            || ( isset($declared['min-height']) && $this->cssValueIsNonZero($declared['min-height']) );

        foreach ( $declared as $property => $value ) {
            if ( ! $this->cssPropertyPaintsOrOccupiesSpace($property, $hasHeight) ) {
                continue;
            }
            if ( $this->cssValueIsNonZero((string) $value) ) {
                return true;
            }
            // A background paints with any other value — even all-zero
            // colors like `#000`; only `none` stays quiet.
            $value = strtolower(trim((string) $value));
            if ( str_starts_with($property, 'background') && ! in_array($value, array( '', 'none' ), true) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an element renders nothing at all: its subtree has no text, no
     * line break, no replaced or interactive content, and no box in it takes
     * space, paints, clears floats, ends a line as an in-flow block or carries
     * a painted pseudo-element.
     */
    public function rendersNothing(DOMElement $element): bool
    {
        if ( '' !== SourceDom::renderedTextContent($element)
            || $this->subtreeHasPaintedPseudo($element, $this->sourceStyles->pseudoElementRules()) ) {
            return false;
        }
        foreach ( array_merge(array( $element ), SourceDom::descendantElements($element)) as $node ) {
            if ( in_array(strtolower($node->tagName), self::CONTENT_TAGS, true)
                // An icon-font hook may paint via a stylesheet absent from the capture.
                || 1 === preg_match('/(?:^|\s)(?:icon|icon-[\w-]+|fa[bsrl]?|fa-[\w-]+)(?=\s|$)/i', SourceDom::attr($node, 'class'))
                || $this->occupiesInFlowSpace($node)
                || $this->hasVisibleEmptyVisualPaint($this->styleResolver->structuralPresentationDeclarations($node), $node)
                || $this->hasFlowClear($node)
                || $this->isInFlowBlockBox($node)
                || $this->sourceMargins->hasContributingEmptyMargin($node) ) {
                return false;
            }
        }

        return true;
    }

    /** An in-flow block box splits the inline content around it onto separate lines, even when empty. */
    private function isInFlowBlockBox(DOMElement $element): bool
    {
        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        $display = CssValueInspector::comparable((string) ($declarations['display'] ?? ''));
        if ( '' === $display ) {
            $display = $this->sourceElementClassifier->isInlineContentElement(strtolower($element->tagName)) ? 'inline' : 'block';
        }

        return ! in_array($display, array( 'none', 'contents' ), true)
            && ! str_starts_with($display, 'inline')
            // `float` is outside the source-style allow-list, as `clear` is.
            && in_array(CssValueInspector::comparable((string) ($this->styleResolver->authorStructuralDeclarations($element)['float'] ?? 'none')), array( '', 'none' ), true)
            && ! $this->isOutOfFlow($declarations);
    }

    /** Elements that render or accept content without text of their own. */
    private const CONTENT_TAGS = array( 'audio', 'br', 'button', 'canvas', 'embed', 'hr', 'iframe', 'img', 'input', 'object', 'picture', 'select', 'svg', 'textarea', 'video' );

    public function subtreeHasPaintedPseudo(DOMElement $element, array $pseudoRules): bool
    {
        $nodes = array_merge(array( $element ), SourceDom::descendantElements($element));
        $classes = array();
        foreach ( $nodes as $node ) {
            foreach ( SourceDom::tokens(SourceDom::attr($node, 'class')) as $class ) {
                if ( '' !== $class ) {
                    $classes[$class] = true;
                }
            }
        }
        foreach ( $pseudoRules as $rule ) {
            $normalized = strtolower(trim((string) ($rule['declarations']['content'] ?? ''), " \t\"'"));
            if ( in_array($normalized, array( '', 'none', 'normal', 'open-quote', 'close-quote', 'no-open-quote', 'no-close-quote' ), true) || 1 === preg_match('/^attr\(\s*data-text\s*\)$/', $normalized) ) {
                continue;
            }
            $selector = (string) ($rule['selector'] ?? '');
            $relevant = false;
            foreach ( $classes as $class => $_ ) {
                if ( str_contains($selector, $class) ) {
                    $relevant = true;
                    break;
                }
            }
            if ( ! $relevant ) {
                continue;
            }
            foreach ( $nodes as $node ) {
                if ( $this->sourceStyles->matches($node, $selector) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether any box of a textless subtree is drawn by the author's styles at
     * some viewport: an element's own box, or its `::before`/`::after` box,
     * empty content included. A generated box that only clears floats or adds
     * space draws nothing.
     */
    public function subtreeIsDrawnByStyles(DOMElement $element): bool
    {
        if ( $this->styleResolver->conditionalStyle()->isDisplayNoneAtEveryViewport($element) ) {
            return false;
        }
        if ( $this->styleResolver->paintsGeneratedContent($element)
            || $this->declaresDrawnBox($this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, null), $element) ) {
            return true;
        }
        if ( $this->styleResolver->mayGeneratePseudoElementBox($element) ) {
            $generated = array();
            foreach ( $this->sourceStyles->pseudoElementRules() as $rule ) {
                $pseudo = (string) ($rule['pseudo'] ?? '');
                if ( ! in_array($pseudo, array( 'before', 'after' ), true) || ! $this->sourceStyles->matches($element, (string) $rule['selector']) ) {
                    continue;
                }
                foreach ( $rule['declarations'] as $property => $value ) {
                    $generated[$pseudo][$property][] = (string) $value;
                }
            }
            foreach ( $generated as $declared ) {
                if ( $this->declaresDrawnBox($declared, $element) ) {
                    return true;
                }
            }
        }
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && $this->subtreeIsDrawnByStyles($child) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether declared values include visible paint and, for a background, an
     * extent for it to fill; borders and shadows draw around an empty box.
     *
     * @param array<string, list<string>> $declared
     */
    private function declaresDrawnBox(array $declared, DOMElement $element): bool
    {
        // Opposing offsets, zero included, stretch a positioned box.
        $extent = isset($declared['inset']) || isset($declared['top'], $declared['bottom']);
        foreach ( array_merge(self::VERTICAL_SPACE, array( 'aspect-ratio' )) as $property ) {
            foreach ( $declared[$property] ?? array() as $value ) {
                $value = $this->styleResolver->customProperties->resolve($value, $element);
                $extent = $extent || ( 'auto' !== CssValueInspector::comparable($value) && $this->cssValueIsNonZero($value) );
            }
        }
        foreach ( $declared as $property => $values ) {
            if ( str_starts_with($property, 'background') && ! $extent ) continue;
            foreach ( $values as $value ) {
                if ( $this->hasVisibleEmptyVisualPaint(array( $property => $value ), $element) ) return true;
            }
        }

        return false;
    }

    public function declaresEmptyInlineLayoutBox(DOMElement $element): bool
    {
        foreach ( array_merge(array( $element ), SourceDom::descendantElements($element)) as $node ) {
            $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($node, array( 'display', 'gap', 'column-gap', 'row-gap', 'height', 'min-height', 'overflow', 'overflow-x', 'overflow-y' ));
            foreach ( $declared['display'] ?? array() as $value ) {
                if ( in_array(strtolower(trim($value)), array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) ) {
                    return true;
                }
            }
            foreach ( array( 'gap', 'column-gap', 'row-gap', 'height', 'min-height' ) as $property ) {
                foreach ( $declared[$property] ?? array() as $value ) {
                    if ( CssValueInspector::isNonZero($value) || str_contains($value, 'calc(') ) {
                        return true;
                    }
                }
            }
            foreach ( array( 'overflow', 'overflow-x', 'overflow-y' ) as $property ) {
                foreach ( $declared[$property] ?? array() as $value ) {
                    if ( in_array(strtolower(trim($value)), array( 'clip', 'hidden', 'auto', 'scroll' ), true) ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function cssPropertyPaintsOrOccupiesSpace(string $property, bool $hasHeight): bool
    {
        foreach ( array( 'background', 'border', 'outline', 'padding', 'margin', 'mask' ) as $prefix ) {
            if ( str_starts_with($property, $prefix) ) {
                return true;
            }
        }

        return in_array($property, array( 'aspect-ratio', 'box-shadow', 'clip-path', 'content', 'filter', 'flex-basis', 'height', 'min-height' ), true)
            || ( in_array($property, array( 'width', 'min-width' ), true) && $hasHeight );
    }

    private function cssValueIsNonZero(string $value): bool
    {
        $value = strtolower(trim($value));
        if ( '' === $value || 'none' === $value ) {
            return false;
        }
        if ( 0 === preg_match_all('/\d+(?:\.\d+)?/', $value, $numbers) ) {
            return true;
        }
        foreach ( $numbers[0] as $number ) {
            if ( 0.0 !== (float) $number ) {
                return true;
            }
        }

        return false;
    }

    private function occupiesDefiniteGridCell(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement || 0 !== SourceDom::childElementCount($element) || '' !== trim($element->textContent ?? '') ) {
            return false;
        }
        $parentDeclarations = $this->styleResolver->structuralPresentationDeclarations($parent);
        if ( ! in_array(CssValueInspector::declared($parentDeclarations, 'display'), array( 'grid', 'inline-grid' ), true) ) {
            return false;
        }
        foreach ( array( 'grid-template-rows', 'grid-template-columns' ) as $property ) {
            if ( ! $this->isDefiniteGridTrackList($this->styleResolver->customProperties->resolve((string) ($parentDeclarations[$property] ?? ''), $parent)) ) {
                return false;
            }
        }
        $declarations = array_merge(
            $this->styleResolver->structuralPresentationDeclarations($element),
            SourceDeclarations::inline($element)
        );
        return ! in_array(CssValueInspector::declared($declarations, 'display'), array( 'none', 'contents' ), true)
            && ! $this->isOutOfFlow($declarations);
    }

    private function isDefiniteGridTrackList(string $tracks): bool
    {
        $tracks = strtolower(trim($tracks));
        while ( 1 === preg_match('/repeat\(\s*\d+\s*,\s*([^()]*)\)/', $tracks, $match) ) {
            $tracks = str_replace($match[0], $match[1], $tracks);
        }
        $sizes = preg_split('/\s+/', $tracks) ?: array();
        if ( '' === $tracks || array() === $sizes ) {
            return false;
        }
        foreach ( $sizes as $size ) {
            if ( ! $this->sourceElementClassifier->isPositiveCssLength($size) ) {
                return false;
            }
        }
        return true;
    }

    public function hasAuthoredGridTracks(DOMElement $element): bool
    {
        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        if ( ! in_array(CssValueInspector::declared($declarations, 'display'), array( 'grid', 'inline-grid' ), true) ) {
            return false;
        }
        foreach ( array( 'grid-template-rows', 'grid-auto-rows' ) as $property ) {
            $tracks = strtolower(trim((string) ($declarations[$property] ?? '')));
            if ( '' !== $tracks && ! in_array($tracks, array( 'none', 'initial', 'unset' ), true) ) {
                return true;
            }
        }
        return false;
    }

    public function hasEmptyVisualBlockDisplay(DOMElement $element, bool $includeInline = true): bool
    {
        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        foreach ( array( 'width', 'height' ) as $property ) {
            $size = $this->styleResolver->customProperties->resolve((string) ($declarations[$property] ?? 'auto'), $element);
            if ( 1 === preg_match('/^[+-]?0(?:\.0+)?(?:[a-z]+|%)?$/i', trim($size)) ) {
                return false;
            }
        }
        $display = CssValueInspector::declared($declarations, 'display');
        return in_array($display, array( 'block', 'flow-root', 'flex', 'grid' ), true)
            || ($includeInline && in_array($display, array( 'inline-block', 'inline-flex', 'inline-grid' ), true));
    }

    public function isEmptyVisualInlineCandidate(DOMElement $element): bool
    {
        if ( '' !== trim($element->textContent ?? '') || 0 !== SourceDom::childElementCount($element) || ! $this->sourceElementClassifier->isInlineContentElement(strtolower($element->tagName)) ) {
            return false;
        }

        $declarations = $this->styleResolver->structuralPresentationDeclarations($element);
        return $this->hasExplicitEmptyVisualDimensions($declarations) && $this->hasVisibleEmptyVisualPaint($declarations);
    }

    private function hasExplicitEmptyVisualDimensions(array $declarations): bool
    {
        return $this->hasPositiveLength($declarations, array( 'width' ))
            && $this->hasPositiveLength($declarations, array( 'height' ));
    }

    private function hasRenderableEmptyBoxAtAnyViewport(DOMElement $element, array $evidence): bool
    {
        foreach ( $evidence as $evidence ) {
            $declarations = $evidence['declarations'];
            if ( $this->hasVisibleEmptyVisualPaint($declarations, $element) || $this->hasPositiveLength($declarations, self::VERTICAL_SPACE, $element) ) return true;
        }
        return false;
    }
}
