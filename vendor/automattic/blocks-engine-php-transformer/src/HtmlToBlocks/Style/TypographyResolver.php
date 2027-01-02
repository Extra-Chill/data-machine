<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style;

use Automattic\BlocksEngine\PhpTransformer\Css\CssFontFamily;
use Automattic\BlocksEngine\PhpTransformer\Css\CssFontShorthand;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Css\MediaCondition;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Closure;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use DOMElement;

/**
 * Source typography: font sizes a text block must bake or restate
 * responsively, the document root font size `rem` resolves against,
 * inherited typography and text alignment, and author `@font-face` glyphs.
 *
 * StyleResolver composes this class. The cascade and declaration lookups it
 * shares with StyleResolver are explicit constructor closures.
 */
final class TypographyResolver implements TypographyPresentation
{
    /**
     * Typography a tag sets itself in the user-agent stylesheet: an element
     * with one of these tags does not inherit that property from its parent.
     */
    private const TAG_TYPOGRAPHY_DEFAULTS = array(
        'a' => array( 'color' ),
        'b' => array( 'font-weight' ),
        'strong' => array( 'font-weight' ),
        'th' => array( 'font-weight' ),
        'em' => array( 'font-style' ),
        'i' => array( 'font-style' ),
        'cite' => array( 'font-style' ),
        'var' => array( 'font-style' ),
        'dfn' => array( 'font-style' ),
        'address' => array( 'font-style' ),
        'h1' => array( 'font-size', 'font-weight' ),
        'h2' => array( 'font-size', 'font-weight' ),
        'h3' => array( 'font-size', 'font-weight' ),
        'h4' => array( 'font-size', 'font-weight' ),
        'h5' => array( 'font-size', 'font-weight' ),
        'h6' => array( 'font-size', 'font-weight' ),
        'small' => array( 'font-size' ),
        'sub' => array( 'font-size' ),
        'sup' => array( 'font-size' ),
        'code' => array( 'font-family' ),
        'kbd' => array( 'font-family' ),
        'pre' => array( 'font-family' ),
        'samp' => array( 'font-family' ),
    );

    /** The size a browser gives a heading no rule sizes, relative to its parent. */
    private const HEADING_FONT_EMS = array( 'h1' => 2.0, 'h2' => 1.5, 'h3' => 1.17, 'h4' => 1.0, 'h5' => 0.83, 'h6' => 0.67 );

    /**
     * @param Closure(array<string, mixed>): array<string, mixed> $stylesheetCascadeFact
     * @param Closure(array<string, array<string, mixed>>, string, string, bool, array<int, int>, int, ?int): void $applyMediaTextCascadeDeclaration
     * @param Closure(DOMElement, string): DeclaredPresentation $declaredPresentation
     * @param Closure(DOMElement, list<string>): array<string, array<int, string>> $authorDeclaredPropertyValues
     * @param Closure(DOMElement): array<string, string> $beforePseudoDeclarations
     * @param Closure(DOMElement): ?DOMElement $documentRoot
     * @param Closure(DOMElement, string): bool $hasConditionalStyleFamily
     * @param Closure(DOMElement, string): bool $differsByCaptureDevice
     * @param Closure(DOMElement, string): bool $overlayChanges
     * @param Closure(DOMElement): array<string, string> $presentationDeclarations
     * @param Closure(DOMElement, string): ?string $resolvedSvgCascadeValue
     * @param Closure(DOMElement, ?callable, bool): string $specificityResolvedPresentationStyle
     * @param Closure(DOMElement): array<string, string> $structuralPresentationDeclarations
     */
    public function __construct(
        private readonly HtmlTransformerSession $session,
        private readonly SourceCascade $cascade,
        private readonly CustomPropertyResolver $customProperties,
        private readonly Closure $stylesheetCascadeFact,
        private readonly Closure $applyMediaTextCascadeDeclaration,
        private readonly Closure $declaredPresentation,
        private readonly Closure $authorDeclaredPropertyValues,
        private readonly Closure $beforePseudoDeclarations,
        private readonly Closure $documentRoot,
        private readonly Closure $hasConditionalStyleFamily,
        private readonly Closure $differsByCaptureDevice,
        private readonly Closure $overlayChanges,
        private readonly Closure $presentationDeclarations,
        private readonly Closure $resolvedSvgCascadeValue,
        private readonly Closure $specificityResolvedPresentationStyle,
        private readonly Closure $structuralPresentationDeclarations
    ) {
    }

    /**
     * The authored `font-size` that must be serialized inline on a text block
     * for the authored size to win at the WordPress runtime, or '' when nothing
     * needs baking.
     *
     * `classOwnedResponsiveDeclarations()` strips a static `font-size` from
     * presentation attributes whenever any conditional (media-scoped) rule
     * touches the `font-size` family, so media queries keep winning the
     * cascade through author-stylesheet ownership. On heading/paragraph text
     * blocks that ownership can hand rendering to the UNLAYERED WordPress
     * rules a projected theme ships — `h1{font-size:inherit}` and the
     * `.wp-block-heading` defaults. The inline declaration a typography
     * support serializes is the only authored value that beats them.
     *
     * Whether ownership actually fails is a cascade question, evaluated at the
     * desktop reference viewport:
     *  - An UNLAYERED class rule beats the element-scoped defaults on
     *    specificity, so ownership works and nothing is baked — unless a
     *    media-conditional rule the desktop capture RENDERS (a mobile-first
     *    `min-width` breakpoint) restates the property for the element. That
     *    conditional value is the desktop truth the static base was stripped
     *    in favour of, and it is what gets baked (`@media (max-width:…)`
     *    overrides do not apply at the capture width, so a desktop-first
     *    cascade keeps stylesheet ownership unchanged).
     *  - Declarations inside a cascade `@layer` (Tailwind v4 emits every
     *    utility inside `@layer utilities`) lose to the unlayered WordPress
     *    rules regardless of class specificity. When every matching
     *    declaration is layered, the desktop-evaluated winner is baked — an
     *    unlayered rule declaring the property keeps cascade ownership and is
     *    never overridden.
     *
     * Callers merge this into block attributes only when
     * `presentationAttributes()` did not already serialize a `fontSize`, and
     * an element whose own inline style declares `font-size` keeps that
     * normal priority.
     */
    public function bakedTypographyFontSize(DOMElement $element): string
    {
        if (($this->overlayChanges)($element, 'font-size')) return '';
        if ( isset(SourceDeclarations::inline($element)['font-size']) ) {
            return '';
        }

        // Both rescue paths only exist for stylesheets that carry conditional
        // rules or cascade layers; stylesheets without either already resolve
        // text-block font sizes through working author-stylesheet ownership.
        if ( array() === $this->session->sourceStyleResolutionState()->conditionalRules() && ! $this->session->sourceStyleResolutionState()->hasLayeredRules() ) {
            return '';
        }

        return CssValueInspector::carriableDeclarationValue($this->cascadeFontSizeWinner($element));
    }

    public function responsiveTypographyClassName(DOMElement $element): string
    {
        if (($this->overlayChanges)($element, 'font-size')) return '';
        if (isset(SourceDeclarations::inline($element)['font-size'])) {
            return '';
        }
        $hasConditionalFontSize = false;
        foreach ($this->session->sourceStyleResolutionState()->conditionalRules() as $rule) {
            if (isset($rule['declarations']['font-size'])) {
                $hasConditionalFontSize = true;
                break;
            }
        }
        if (!$hasConditionalFontSize) {
            return '';
        }

        $declared = ($this->declaredPresentation)($element, 'font-size');
        if (!$declared->isConditional()) {
            return '';
        }

        $sequence = $this->fontSizeSequence($element);
        $fact = $this->stylesheetCascadeFact;
        $baseEntry = null;
        foreach ($sequence as $entry) {
            if (array() !== $entry['queries']) {
                continue;
            }
            if (null === $baseEntry || CssCascade::wins($fact($entry), $fact($baseEntry))) {
                $baseEntry = $entry;
            }
        }
        $conditionalWinners = array();
        foreach ($sequence as $entry) {
            if (array() === $entry['queries'] || (null !== $baseEntry && !CssCascade::wins($fact($entry), $fact($baseEntry)))) {
                continue;
            }
            $query = implode('{', $entry['queries']);
            if (!isset($conditionalWinners[$query]) || CssCascade::wins($fact($entry), $fact($conditionalWinners[$query]))) {
                $conditionalWinners[$query] = $entry;
            }
        }
        $conditional = array_filter(array_map($this->carriedFontSizeValue(...), $conditionalWinners));
        $base = null === $baseEntry ? '' : $this->carriedFontSizeValue($baseEntry);
        $restatesImportant = null !== $baseEntry && $baseEntry['important'];
        if (('' === $base && array() === $conditional) || (array() === $conditional && !$restatesImportant && (null === $baseEntry || null === $baseEntry['layer']))) {
            return '';
        }

        // The class names its rules, not its element: every element carrying
        // the same responsive sizes shares one class and one emitted rule set.
        $className = 'blocks-engine-responsive-typography-' . substr(hash(
            'sha256',
            $base . "\n" . serialize($conditional)
        ), 0, 12);
        $this->session->generatedSupportStylesheetState()->registerResponsiveTypography($className, $base, $conditional);

        return $className;
    }

    /**
     * @return list<array{value: string, queries: list<string>, layer: string|null, layerRank: int|null, important: bool, order: int, specificity: array<int, int>}>
     */
    private function fontSizeSequence(DOMElement $element): array
    {
        $entries = array();
        foreach ($this->session->sourceStyleResolutionState()->matchingRulesInCascadeOrder($element, 'static-conditional') as $index => $rule) {
            $declared = trim((string) ($rule['declarations']['font-size'] ?? ''));
            $selector = (string) ($rule['selector'] ?? '');
            // A `font` shorthand left whole at parse time (a fluid or var()
            // size) still declares the size, and beats the rule's longhand
            // unless that longhand follows it. A size it cannot read still
            // owns the cascade slot, carrying nothing so the projected author
            // rule keeps that size.
            $font = $rule['pendingFont'] ?? null;
            $important = CssValueInspector::isImportant($declared);
            if (null !== $font && ('' === $declared || !in_array('font-size', $rule['pendingFontFollowingProperties'] ?? array(), true))) {
                $declared = CssFontShorthand::expand($this->customProperties->resolve($font, $element), true)['font-size'] ?? '';
                $important = CssValueInspector::isImportant($font);
            } elseif ('' === $declared) {
                continue;
            }
            $conditions = array_map('trim', $rule['conditions'] ?? array());
            $entries[] = array(
                'value' => $declared,
                'queries' => array_values(array_filter(
                    $conditions,
                    static fn (string $condition): bool => 1 !== preg_match('/^@layer\b/i', $condition)
                )),
                'layer' => $rule['layer'] ?? null,
                'layerRank' => $rule['layerRank'] ?? null,
                'important' => $important,
                'order' => (int) ($rule['cascadeOrder'] ?? $index),
                'specificity' => $this->cascade->specificity($selector),
            );
        }

        return $entries;
    }

    /** @param array{value: string, important: bool} $entry */
    private function carriedFontSizeValue(array $entry): string
    {
        $value = CssValueInspector::carriableDeclarationValue($entry['value']);

        return '' === $value || !$entry['important'] ? $value : $value . ' !important';
    }

    /**
     * The cascade-winning authored `font-size` for an element, evaluated at
     * the desktop reference viewport and restricted to declarations that
     * cannot win the WordPress runtime cascade through stylesheet ownership.
     *
     * @return string
     */
    private function cascadeFontSizeWinner(DOMElement $element): string
    {
        $declared  = ($this->declaredPresentation)($element, 'font-size');
        $unlayered = $declared->unlayered();
        $layered   = $declared->layered();

        // An unlayered conditional rule the desktop capture renders is the
        // desktop truth the static base was stripped in favour of. It has to be
        // a conditioned declaration that wins, not merely a winner alongside
        // some unrelated breakpoint.
        $applyingConditional = $unlayered->conditionalOnly()->resolvedValue();
        if ( '' !== $applyingConditional && $applyingConditional === $unlayered->resolvedValue() ) {
            return $applyingConditional;
        }

        // An unlayered declaration keeps cascade ownership and is never
        // overridden, so nothing needs baking; neither does an element the
        // stylesheet never gives a layered size.
        if ( ! $unlayered->isEmpty() || $layered->isEmpty() ) {
            return '';
        }

        // A responsive authored `font-size` is a set of viewport-specific values,
        // not one value. Baking freezes the reference viewport's winner into an
        // unconditional inline style that then wins at every width, so a phone
        // renders the desktop size. The author's own breakpoints stay in the
        // projected stylesheet and keep resolving per viewport, so responsive
        // typography is left to them.
        if ( $layered->isConditional() ) {
            return '';
        }

        return $layered->resolvedValue();
    }

    /**
     * The `font` shorthand that decides the element's resting font longhand when
     * that shorthand could not be expanded at parse time (`font: var(--type)`,
     * a system font), or null when the requested longhand or nothing
     * decides it. Such a shorthand is invisible to the classified cascade, yet
     * it resets longhands the element would otherwise inherit. The value is
     * returned as authored, before custom-property substitution.
     *
     * @param array<string,mixed>|null $origin Receives the winning declaration's `specificity`, `important` and `layer`.
     */
    public function restingFontShorthand(DOMElement $element, string $property = 'font-family', ?array &$origin = null): ?string
    {
        $cascade = array();
        $sequence = 0;
        $apply = function (string $kind, string $value, bool $inline, array $specificity, ?int $layer) use (&$cascade, &$sequence, $property): void {
            ($this->applyMediaTextCascadeDeclaration)($cascade, $property, $kind . ':' . $value, $inline, $specificity, ++$sequence, $layer);
        };
        foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static') as $rule ) {
            if ( ! empty($rule['conditions']) && ! $this->cascade->conditionsApplyAtViewport($rule['conditions'], StyleResolver::DESKTOP_REFERENCE_WIDTH) ) {
                continue;
            }
            $specificity = $this->cascade->specificity((string) $rule['selector']);
            // Apply the rule's shorthand and longhand in authored order.
            $entries = array();
            if ( isset($rule['declarations'][$property]) ) $entries[] = array( 'longhand', (string) $rule['declarations'][$property] );
            if ( isset($rule['pendingFont']) ) {
                $font = array( 'font', (string) $rule['pendingFont'] );
                if ( ! in_array($property, $rule['pendingFontFollowingProperties'] ?? array(), true) ) $entries[] = $font; else array_unshift($entries, $font);
            }
            foreach ( $entries as [$kind, $value] ) $apply($kind, $value, false, $specificity, $rule['layerRank'] ?? null);
        }
        foreach ( SourceDeclarations::inline($element) as $inlineProperty => $value ) {
            if ( $property === $inlineProperty || 'font' === $inlineProperty ) $apply('font' === $inlineProperty ? 'font' : 'longhand', (string) $value, true, array( PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX ), null);
        }
        $origin = $cascade[$property] ?? null;
        $winner = (string) ( $origin['value'] ?? '' );
        return str_starts_with($winner, 'font:') ? substr($winner, 5) : null;
    }

    /**
     * One `text-align` declaration on a container carrier restores its whole
     * subtree, which is the source's own inheritance semantics: it covers block
     * types with no `align` support at all (core/list, core/group) and emits one
     * declaration instead of N attributes. Leaves keep using createBlock()'s
     * element-scoped `align` attribute so the editor's alignment control still
     * reflects reality — this is the INHERITED case only.
     *
     * The caller only consults this once the element already has a carrier, so a
     * container whose ONLY inline declaration is an alignment is deliberately not
     * covered: minting a carrier for it would promote a bare wrapper into a
     * core/group and change the block tree.
     *
     * @param array<string, string> $declarations
     * @param array<int, string> $excludedProperties
     * @return array<string, string>
     */
    public function inlineInheritedTextAlignDeclaration(DOMElement $element, array $declarations, array $excludedProperties): array
    {
        if ( in_array('text-align', $excludedProperties, true) || 0 === SourceDom::childElementCount($element) ) {
            return array();
        }

        $value = CssValueInspector::carriableDeclarationValue((string) ($declarations['text-align'] ?? ''));
        if ( '' === $value ) {
            return array();
        }

        $rightToLeft = $this->isRightToLeftElement($element);
        if ( $this->comparableTextAlignment($value, $rightToLeft) === $this->effectiveTextAlignmentWithoutInline($element, $rightToLeft) ) {
            return array();
        }

        return array( 'text-align' => $value );
    }

    /**
     * The text alignment a block inherits from source wrappers the conversion
     * removes, or which an editor reset would otherwise hide. The nearest
     * cascaded declaration decides, including stylesheet-owned alignment.
     * Author rules need lifting only when they differ from the editor default,
     * and never when a media-conditional rule, or a sheet the capture limits to
     * one device, re-aligns the text on the path.
     */
    public function inheritedTextAlignmentDeclaration(DOMElement $element): string
    {
        $conditional = array() !== $this->session->sourceStyleResolutionState()->conditionalRules();
        $realigned = fn (DOMElement $node): bool => ( $conditional && ($this->hasConditionalStyleFamily)($node, 'text-align') )
            || ($this->differsByCaptureDevice)($node, 'text-align');
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $declarations = SourceDeclarations::parse(($this->specificityResolvedPresentationStyle)($node));
            $value = CssValueInspector::declared($declarations, 'text-align');
            if ( in_array($value, array( '', 'inherit', 'unset' ), true) ) {
                // Only resting at this width: a media-conditional rule here
                // overrides the inherited value elsewhere, so lifting the
                // ancestor's alignment onto the block would silence it.
                if ( $realigned($node) ) {
                    return '';
                }
                continue;
            }
            $local = array(
                CssValueInspector::comparable((string) ( SourceCascade::presentationalHints($node)['text-align'] ?? '' )),
                CssValueInspector::comparable((string) ( SourceDeclarations::inline($node)['text-align'] ?? '' )),
            );
            if ( ! in_array($value, $local, true)
                && 'start' === $this->comparableTextAlignment($value, $this->isRightToLeftElement($element)) ) {
                return '';
            }
            // A media-conditional rule on the deciding stylesheet owner
            // re-aligns the text at other widths; a static lift would
            // freeze the resting value over it.
            if ( ! in_array($value, $local, true) && $realigned($node) ) {
                return '';
            }

            return in_array($value, array( 'left', 'center', 'right', 'justify' ), true) ? $value : '';
        }

        return '';
    }

    /**
     * Whether an inherited `left`/`center`/`right` lifted onto $element's
     * block only reaches the source line when that block keeps a box.
     *
     * The element is inline-level, in flow, and the only content of a block
     * container's line, so the source alignment positioned the element itself
     * inside that container. A boxless carrier (`display:contents` or
     * `display:inline`) would hold the lifted alignment on no line box.
     * Inline content that shares the line with siblings, and flex/grid items
     * (blockified, so text-align never placed them), keep boxless carriers.
     */
    public function inheritedTextAlignmentNeedsLineBox(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement
            || ! in_array($this->inheritedTextAlignmentDeclaration($element), array( 'left', 'center', 'right' ), true) ) {
            return false;
        }
        foreach ( $parent->childNodes as $sibling ) {
            if ( $sibling === $element || XML_COMMENT_NODE === $sibling->nodeType
                || ( XML_TEXT_NODE === $sibling->nodeType && '' === trim($sibling->textContent ?? '') ) ) {
                continue;
            }
            return false;
        }
        $inlineLevelTags = array( 'a', 'abbr', 'b', 'cite', 'code', 'em', 'i', 'label', 'mark', 'q', 's', 'small', 'span', 'strong', 'sub', 'sup', 'u', 'button', 'input', 'img', 'select', 'textarea' );
        $own = ($this->structuralPresentationDeclarations)($element);
        $display = CssValueInspector::comparable((string) ($own['display'] ?? ''));
        if ( '' === $display ) {
            $display = in_array(strtolower($element->tagName), $inlineLevelTags, true) ? 'inline' : 'block';
        }
        $float = CssValueInspector::comparable((string) ($own['float'] ?? ''));
        $position = CssValueInspector::comparable((string) ($own['position'] ?? ''));
        if ( ! in_array($display, array( 'inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table' ), true)
            || ! in_array($float, array( '', 'none' ), true)
            || in_array($position, array( 'absolute', 'fixed' ), true) ) {
            return false;
        }
        $parentDisplay = CssValueInspector::comparable((string) (($this->structuralPresentationDeclarations)($parent)['display'] ?? ''));
        if ( '' === $parentDisplay ) {
            $parentDisplay = in_array(strtolower($parent->tagName), $inlineLevelTags, true) ? 'inline' : 'block';
        }

        return in_array($parentDisplay, array( 'block', 'flow-root', 'list-item', 'table-cell' ), true)
            && ! ($this->hasConditionalStyleFamily)($parent, 'layout');
    }

    /**
     * The alignment a text wrapper's GENERATED inner RichText blocks, or a
     * core/quote itself, must carry so the source's own alignment survives, or
     * '' when nothing is at risk.
     *
     * A wrapper that stays a core/group because it owns box chrome has no native alignment attribute, and its inline `text-align` only reaches
     * the generated stylesheet when the wrapper already mints a geometry carrier
     * for some other property. Padding, borders and radii are consumed into block
     * supports rather than a carrier, so the common "boxed, centred intro copy"
     * wrapper mints none and the alignment is dropped outright. The inner
     * paragraph the engine generates for that wrapper's own text is the native
     * carrier for it.
     *
     * The gate is the same one `inlineInheritedTextAlignDeclaration()` applies:
     * an alignment already reproduced by the wrapper's OWN preserved author rule,
     * or inherited from a preserved ancestor, is not at risk and is not restated.
     * Only `left`/`center`/`right` are returned, because `align` is what the
     * generated block carries and that attribute has no `start`/`end` spelling.
     */
    public function generatedRichTextAlignment(DOMElement $element): string
    {
        if (($this->overlayChanges)($element, 'text-align')) return '';
        $value = strtolower(CssValueInspector::carriableDeclarationValue((string) (($this->presentationDeclarations)($element)['text-align'] ?? '')));
        if ( ! in_array($value, array( 'left', 'center', 'right' ), true) ) {
            return '';
        }

        $rightToLeft = $this->isRightToLeftElement($element);
        if ( $this->comparableTextAlignment($value, $rightToLeft) === $this->effectiveTextAlignmentWithoutInline($element, $rightToLeft) ) {
            return '';
        }

        return $value;
    }

    /**
     * What this element's alignment would resolve to if the inline declaration
     * were removed: its OWN author-declared `text-align` when it has one, and
     * only otherwise the value inherited from its ancestors.
     *
     * Consulting the element's own author rule is the whole point. An element
     * whose class sets `text-align:center` and whose inline style sets `left` has
     * no ancestor alignment to compare against, so an ancestor-only walk resolves
     * to the document default, matches `left`, and skips the carrier — leaving the
     * class rule to win and render centred where the source rendered left. That is
     * the same inverted premise the conflict rescue exists to close.
     *
     * `structuralPresentationDeclarations()` is deliberately NOT used here: it
     * merges the inline style in, so comparing against it would always be equal
     * and would skip every carrier.
     */
    private function effectiveTextAlignmentWithoutInline(DOMElement $element, bool $rightToLeft): string
    {
        $authorDeclared = ($this->authorDeclaredPropertyValues)($element, array( 'text-align' ))['text-align'] ?? array();
        // Later declarations win at equal specificity, so the last match is the
        // closest available stand-in for the author cascade's own winner.
        for ( $index = count($authorDeclared) - 1; $index >= 0; $index-- ) {
            $own = $this->comparableTextAlignment((string) $authorDeclared[ $index ], $rightToLeft);
            if ( '' !== $own ) {
                return $own;
            }
        }

        return $this->inheritedTextAlignment($element, $rightToLeft);
    }

    /**
     * The alignment this element inherits, resolved from its ancestors and
     * falling back to the tag's own UA default. `text-align` is inherited, so a
     * carrier is warranted only when the inline value differs from what the
     * element would have resolved to anyway.
     */
    private function inheritedTextAlignment(DOMElement $element, bool $rightToLeft): string
    {
        for ( $ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            $inherited = $this->comparableTextAlignment(
                (string) (($this->structuralPresentationDeclarations)($ancestor)['text-align'] ?? ''),
                $rightToLeft
            );
            if ( '' !== $inherited ) {
                return $inherited;
            }
        }

        // The UA stylesheet centers table captions and header cells; every other
        // element starts at the writing-mode start edge.
        return in_array(strtolower($element->tagName), array( 'caption', 'th' ), true)
            ? 'center'
            : 'start';
    }

    /** `left` and `start` are one alignment in LTR, as are `right` and `start` in RTL. */
    private function comparableTextAlignment(string $value, bool $rightToLeft): string
    {
        $value = strtolower(trim(preg_replace('/\s*!\s*important\s*$/i', '', trim($value)) ?? $value));

        return $value === ( $rightToLeft ? 'right' : 'left' ) ? 'start' : $value;
    }

    private function isRightToLeftElement(DOMElement $element): bool
    {
        for ( $node = $element; $node instanceof DOMElement; $node = $node->parentNode ) {
            $direction = strtolower(trim(SourceDom::attr($node, 'dir')));
            if ( '' !== $direction ) {
                return 'rtl' === $direction;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $declarations
     * @return array<string, string>
     */
    public function withoutRedundantInheritedTypography(DOMElement $element, array $declarations): array
    {
        // These tag defaults override inheritance even when the authored value
        // equals the parent's value, so removing it would change rendering.
        $ownDefaults = self::TAG_TYPOGRAPHY_DEFAULTS[strtolower($element->tagName)] ?? array();
        $parent = $element->parentNode;
        if ( $parent instanceof DOMElement ) {
            $own = null;
            $properties = array_values(array_filter(
                array( 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height', 'letter-spacing', 'text-transform', 'color' ),
                static fn (string $property): bool => isset($declarations[$property]) && ! in_array($property, $ownDefaults, true)
            ));
            foreach ( $this->resolvedInheritedTypographyValues($parent, $properties) as $property => $inherited ) {
                $value = $this->customProperties->resolve(CssValueInspector::withoutImportant($declarations[$property]), $element);
                // The inline value is redundant only if dropping it lets the
                // element inherit; an own author rule with a different value
                // would win instead.
                $own ??= SourceDeclarations::parse(($this->specificityResolvedPresentationStyle)($element, null, false));
                $ownValue = $this->decidedTypographyValue($own, $property);
                // An own `font` kept whole still sets the property.
                if ( null === $ownValue ) {
                    continue;
                }
                if ( '' !== $ownValue && $this->comparableInheritedTypography($this->customProperties->resolve(CssValueInspector::withoutImportant($ownValue), $element)) !== $this->comparableInheritedTypography($value) ) {
                    continue;
                }
                // Equal relative expressions need not compute equally at two
                // levels (for example font-size:120% or font-weight:bolder).
                if ( ('font-size' === $property && preg_match('/(?:%|[0-9.](?:em|ex|ch)\b)|^(?:larger|smaller)$/i', $value))
                    || ('font-weight' === $property && in_array(strtolower(trim($value)), array( 'bolder', 'lighter' ), true)) ) {
                    continue;
                }
                if ( '' !== $inherited && $this->comparableInheritedTypography($value) === $this->comparableInheritedTypography($inherited)
                    && ! $this->inlineValueOutlastsInheritedOne($element, $parent, $property) ) {
                    unset($declarations[$property]);
                }
            }
        }
        return $declarations;
    }

    /**
     * Whether the element's own inline value matters although it equals the
     * inherited one: a media rule that changes what the parent passes down
     * does not change the inline value. A value from a stylesheet rule needs
     * no such care, because the projected rule still states it.
     */
    private function inlineValueOutlastsInheritedOne(DOMElement $element, DOMElement $parent, string $property): bool
    {
        $own = SourceDeclarations::parse(SourceDom::attr($element, 'style'))[$property] ?? '';
        if ( '' === $own ) {
            return false;
        }
        $own = $this->comparableInheritedTypography(CssValueInspector::withoutImportant($own));
        for ( $node = $parent; $node instanceof DOMElement; $node = $node->parentNode ) {
            $inline = SourceDeclarations::parse(SourceDom::attr($node, 'style'))[$property] ?? '';
            $presentation = ($this->declaredPresentation)($node, $property);
            $values = array_intersect_key($presentation->conditional(), $this->screenMediaConditionsInCascadeOrder($node, $node, $property));
            foreach ( $values as $value ) {
                if ( ('' === $inline || CssValueInspector::isImportant($value))
                    && $own !== $this->comparableInheritedTypography(CssValueInspector::withoutImportant($value)) ) {
                    return true;
                }
            }
            $resting = strtolower(CssValueInspector::withoutImportant('' !== $inline ? $inline : $presentation->base()));
            if ( ! in_array($resting, array( '', 'inherit', 'unset' ), true) ) {
                return false;
            }
        }

        return false;
    }

    private function comparableInheritedTypography(string $value): string
    {
        $value = CssValueInspector::comparable($value);
        $value = str_replace(array( '"', "'" ), '', $value);

        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }

    /**
     * Whether moving the font size of a text host's sole content span onto
     * the host would change the host's line box.
     *
     * In the source the host's own font and line height still set a minimum
     * line box (the strut), even when all of its text sits in a span with a
     * different size, and the text sits on that strut's baseline. Once the
     * span's size is on the host, a line height that follows the host's font
     * size (a unitless factor, or an em/% length declared on the host) scales
     * with the span's size instead, so the block's lines shrink or grow and
     * the text moves within them. False when nothing changes or the values
     * are not statically resolvable.
     *
     * @param list<string> $contentFontSizes the font sizes of the peeled spans, outermost first
     */
    public function contentSizeChangesLineBox(DOMElement $host, array $contentFontSizes): bool
    {
        $chain = array();
        for ( $node = $host; $node instanceof DOMElement; $node = $node->parentNode instanceof DOMElement ? $node->parentNode : null ) {
            $chain[] = $node;
        }
        $root   = $this->documentRootFontSize($host) ?? 16.0;
        $font   = $root;
        $factor = null;
        $line   = null;
        $scales = false;
        foreach ( array_reverse($chain) as $node ) {
            $declarations = SourceDeclarations::parse(($this->specificityResolvedPresentationStyle)($node));
            $size         = $this->resolvedTypographyDeclaration($declarations, 'font-size', $node);
            if ( '' !== $size && 'html' !== strtolower($node->tagName) ) {
                $font = self::fontSizePx($size, $root, $font);
                if ( null === $font ) {
                    return false;
                }
            } elseif ( '' === $size && $node === $host && 1 === preg_match('/^h[1-6]$/i', $node->tagName) ) {
                // This cascade does not see the browser's own heading sizes.
                $font *= self::HEADING_FONT_EMS[strtolower($node->tagName)];
            }
            $value = $this->resolvedTypographyDeclaration($declarations, 'line-height', $node);
            if ( '' === $value ) {
                continue;
            }
            $scales = false;
            if ( 'normal' === $value ) {
                $factor = $line = null;
                continue;
            }
            $factor = is_numeric($value) ? (float) $value : null;
            $line   = null !== $factor ? null : ( str_ends_with($value, '%') ? self::fontSizePx($value, $root, $font) : CssLength::toPx($value, $root, $font) );
            $scales = $node === $host && 1 === preg_match('/(?<!r)em$|%$/', $value);
        }

        $content = $font;
        foreach ( $contentFontSizes as $size ) {
            $content = self::fontSizePx($size, $root, $content);
            if ( null === $content ) {
                return false;
            }
        }
        if ( null === $factor && null === $line ) {
            // `normal` follows the font size like a factor of about this much.
            $factor = 1.2;
        }
        if ( null !== $factor ) {
            // Inline content inherits the factor, so the taller of the strut
            // and the span's own line sets the source line box.
            $source = max($factor * $font, $factor * $content);
            $moved  = $factor * $content;
        } elseif ( null !== $line && $scales ) {
            $source = $line;
            $moved  = $line / $font * $content;
        } else {
            return false;
        }

        return $source > 0 && abs($source - $moved) >= 0.5;
    }

    /**
     * A declared typography value with custom properties resolved, or '' when
     * the element only inherits it.
     *
     * @param array<string, string> $declarations
     */
    private function resolvedTypographyDeclaration(array $declarations, string $property, DOMElement $element): string
    {
        $value = strtolower(trim($this->customProperties->resolve(CssValueInspector::withoutImportant((string) ($declarations[$property] ?? '')), $element)));

        return in_array($value, array( 'inherit', 'unset' ), true) ? '' : $value;
    }

    /** A font size in px against its parent's size, or null when not static. */
    private static function fontSizePx(string $size, float $root, float $parent): ?float
    {
        if ( 1 === preg_match('/^(\d*\.?\d+)%$/', $size, $percent) ) {
            return $parent * (float) $percent[1] / 100;
        }
        $px = CssLength::FONT_SIZE_KEYWORDS[$size] ?? CssLength::toPx($size, $root, $parent);

        return null !== $px && $px > 0 ? $px : null;
    }

    /**
     * The declared value that decides a typography property, or '' when the
     * element only inherits it.
     *
     * A `font` shorthand left whole at parse time (`font: var(--type)`, a
     * system font) has no longhands in `$declarations`, but it still sets each
     * of them unless a stronger longhand follows it. Null when that shorthand
     * decides the property: its value follows custom properties scoped to
     * source ancestors, so it never proves another declaration redundant.
     *
     * @param array<string, string> $declarations Resolved cascade, weakest declaration first.
     */
    private function decidedTypographyValue(array $declarations, string $property): ?string
    {
        $declared = trim((string) ($declarations[$property] ?? ''));
        if ( ! isset($declarations['font']) || ! in_array($property, StyleResolver::FONT_SHORTHAND_LONGHANDS, true) ) {
            return $declared;
        }
        $order = array_flip(array_keys($declarations));
        if ( '' !== $declared && $order[$property] > $order['font'] ) {
            return $declared;
        }
        $font = strtolower(trim(CssValueInspector::withoutImportant($declarations['font'])));

        return in_array($font, array( 'inherit', 'unset' ), true) ? '' : null;
    }

    /** Read the source cascade, not the presentation declarations we prune. */
    public function resolvedInheritedTypographyValue(DOMElement $element, string $property): string
    {
        return $this->resolvedInheritedTypographyValues($element, array( $property ))[$property];
    }

    /** Ancestors whose cascade was read for an inherited typography value. */
    public static int $inheritedTypographySteps = 0;

    /**
     * {@see resolvedInheritedTypographyValue()} for several properties, in the
     * given order, from one walk up the ancestors.
     *
     * @param list<string> $properties
     * @return array<string, string>
     */
    private function resolvedInheritedTypographyValues(DOMElement $element, array $properties): array
    {
        $values = array_fill_keys($properties, '');
        $open = $properties;
        for ( $current = $element; array() !== $open && $current instanceof DOMElement; $current = $current->parentNode ) {
            ++self::$inheritedTypographySteps;
            $declarations = SourceDeclarations::parse(($this->specificityResolvedPresentationStyle)($current));
            foreach ( $open as $index => $property ) {
                $value = $this->decidedTypographyValue($declarations, $property);
                // The nearest `font` kept whole sets the property.
                if ( null === $value ) {
                    unset($open[$index]);
                    continue;
                }
                $value = '' === $value ? '' : $this->customProperties->resolve(CssValueInspector::withoutImportant($value), $current);
                $keyword = strtolower(trim($value));
                // A tag that sets the property itself (a heading's font size)
                // does not take it from its parent, and its default is not read.
                if ( '' === $keyword && in_array($property, self::TAG_TYPOGRAPHY_DEFAULTS[strtolower($current->tagName)] ?? array(), true) ) {
                    unset($open[$index]);
                    continue;
                }
                if ( '' === $keyword || in_array($keyword, array( 'inherit', 'unset' ), true) ) {
                    continue;
                }
                // Do not guess defaults or compare unresolved values as computed ones.
                if ( ! in_array($keyword, array( 'initial', 'revert', 'revert-layer' ), true) && ! str_contains($value, 'var(') ) {
                    $values[$property] = $value;
                }
                unset($open[$index]);
            }
        }

        return $values;
    }

    /**
     * The font size an element computes to, as a value that means the same
     * anywhere in the document: the nearest declared one, or px when that is
     * relative to its parent or absent. '' when it cannot be resolved.
     */
    public function inheritedFontSize(DOMElement $element): string
    {
        $value = $this->resolvedInheritedTypographyValue($element, 'font-size');
        if ( '' !== $value && 1 !== preg_match('/[\d.](?:%|em|ex|ch)(?![a-z])|^(?:larger|smaller)$/i', $value) ) {
            return $value;
        }
        $chain = array();
        for ( $node = $element; $node instanceof DOMElement && 'html' !== strtolower($node->tagName); $node = $node->parentNode ) {
            $chain[] = $node;
        }
        $root = $size = $this->documentRootFontSize($element);
        foreach ( array_reverse($chain) as $node ) {
            $declared = $this->decidedTypographyValue(SourceDeclarations::parse(($this->specificityResolvedPresentationStyle)($node)), 'font-size');
            if ( null === $root || null === $size || null === $declared ) {
                return '';
            }
            $own = $this->resolvedTypographyDeclaration(array( 'font-size' => $declared ), 'font-size', $node);
            $size = '' === $own ? $size : self::fontSizePx($own, $root, $size);
        }

        return null === $size ? '' : $size . 'px';
    }

    /**
     * Resolve the CSS root font size, in px, that `rem` lengths in the source
     * use. Body-only analysis documents do not retain the `html` element, so
     * `html` rules resolve against a detached root element through the same
     * selector and cascade machinery used for source elements.
     *
     * The root's own `em`, `rem` and `%` resolve against the 16px initial
     * value. Values that cannot be resolved statically return null.
     */
    public function documentRootFontSize(DOMElement $context): ?float
    {
        $root = ($this->documentRoot)($context);
        if ( null === $root ) {
            return null;
        }
        if (!$this->hasRootFontSizeRule($root) && !isset(SourceDeclarations::inline($root)['font-size'])) {
            return 16.0;
        }
        $declarations = ($this->structuralPresentationDeclarations)($root);
        $fontSize = trim(CssValueInspector::withoutImportant((string) ($declarations['font-size'] ?? '')));

        if ('' !== $fontSize) {
            return self::rootFontSizePx($fontSize);
        }

        // Without an unconditional declaration there is no viewport to choose.
        // Only a consensus of all conditional declarations is safe for rem.
        $resolved = null;
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($root, 'conditional') as $rule) {
            if (!isset($rule['declarations']['font-size'])) continue;
            $value = self::rootFontSizePx(trim(CssValueInspector::withoutImportant($rule['declarations']['font-size'])));
            if (null === $value || (null !== $resolved && abs($value - $resolved) > 0.000001)) return null;
            $resolved = $value;
        }
        return $resolved ?? 16.0;
    }

    /** Root author evidence, including html/:root rules in body-only analysis documents. */
    public function hasAuthoredHtmlFontSize(DOMElement $body): bool
    {
        $root = ($this->documentRoot)($body);
        if (null === $root) return false;
        if (isset(SourceDeclarations::inline($root)['font-size'])) return true;
        return $this->hasRootFontSizeRule($root);
    }

    /** Whether a matching root rule declares a font size, under any conditions. */
    private function hasRootFontSizeRule(DOMElement $root): bool
    {
        foreach ($this->session->sourceStyleResolutionState()->matchingRules($root, 'static-conditional') as $rule) {
            if (isset($rule['declarations']['font-size'])) return true;
        }
        return false;
    }

    /**
     * Resolve a font-size declared on the root element to px. Relative units
     * on the root resolve against the 16px initial value.
     */
    public static function rootFontSizePx(string $fontSize): ?float
    {
        $fontSize = trim($fontSize);
        if ( '' === $fontSize ) {
            return 16.0;
        }
        if ( 1 !== preg_match('/^(\d*\.?\d+)\s*(px|r?em|%)$/i', $fontSize, $matches) ) {
            return null;
        }
        $number = (float) $matches[1];
        if ( 0 >= $number ) {
            return null;
        }

        return match ( strtolower($matches[2]) ) {
            'px' => $number,
            '%' => 16 * $number / 100,
            default => 16 * $number,
        };
    }

    /**
     * Return the authored cascade winner for an inherited property. Theme and
     * user-agent defaults are deliberately absent: callers use this only when
     * preserving a value the source CSS actually states.
     */
    public function authoredInheritedPropertyWinner(DOMElement $element, string $property, bool $navigationEditor = false, array $conditions = array()): string
    {
        return $this->authoredInheritedPropertyOrigin($element, $property, $navigationEditor, $conditions, false)['value'];
    }

    /**
     * The authored inherited winner under exactly one media stack, and how
     * many boxes above the element declares it (0 is the element itself, -1
     * when no box does).
     *
     * Unlike {@see authoredInheritedPropertyWinner()}, a rule under some other
     * condition is left out rather than blocking inheritance: the answer is
     * the value for the part of the stack that condition does not cover. A
     * caller replaying several stacks orders them by that distance (or by
     * {@see screenMediaConditionsInCascadeOrder()}), so where
     * two stacks overlap the nearer declaration wins, as it does in the source.
     *
     * @param list<string> $conditions
     * @return array{value: string, depth: int}
     */
    public function conditionedInheritedPropertyOrigin(DOMElement $element, string $property, array $conditions): array
    {
        return $this->authoredInheritedPropertyOrigin($element, $property, true, $conditions, true);
    }

    /**
     * @param list<string> $conditions
     * @return array{value: string, depth: int}
     */
    private function authoredInheritedPropertyOrigin(DOMElement $element, string $property, bool $navigationEditor, array $conditions, bool $skipForeignConditions): array
    {
        $none = array( 'value' => '', 'depth' => -1 );
        $property = strtolower(trim($property));
        if ( ! in_array($property, array(
            'color',
            'font-family',
            'font-size',
            'font-style',
            'font-weight',
            'letter-spacing',
            'line-height',
            'text-align',
            'text-transform',
            'white-space',
            'white-space-collapse',
            'word-spacing',
        ), true) ) {
            return $none;
        }

        $depth = -1;
        for ( $current = $element; $current instanceof DOMElement; $current = $current->parentNode instanceof DOMElement ? $current->parentNode : null ) {
            ++$depth;
            $declarations = $this->authoredInheritedDeclarations($current, $navigationEditor, $conditions, $skipForeignConditions);
            if ( ! array_key_exists($property, $declarations) ) {
                continue;
            }

            $rawValue = (string) $declarations[$property];
            if ( 1 === preg_match('/\s*!\s*important\s*$/i', $rawValue) ) {
                return $none;
            }
            $value = trim($rawValue);
            $keyword = strtolower($value);
            if ( in_array($keyword, array( 'inherit', 'unset' ), true) ) {
                continue;
            }
            if ( in_array($keyword, array( 'initial', 'revert', 'revert-layer' ), true) ) {
                return $none;
            }

            return array( 'value' => $this->customProperties->resolve($value, $current), 'depth' => $depth );
        }

        return $none;
    }

    /** @return list<list<string>> Media stacks needed by omitted navigation boxes. */
    public function navigationEditorTypographyConditions(DOMElement $element): array
    {
        $stacks = array();
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            foreach ($this->session->sourceStyleResolutionState()->matchingRules($node, 'conditional') as $rule) {
                $conditions = $rule['conditions'] ?? array();
                if (array() === $conditions) continue;
                foreach ($conditions as $condition) {
                    if (!preg_match('/^@media\s+(.+)$/is', $condition, $match) || !MediaCondition::targetsScreen($match[1])) continue 2;
                }
                $stacks[serialize($conditions)] = $conditions;
            }
        }
        return array_values($stacks);
    }

    /**
     * Screen media stacks that can change the value `$element` takes or
     * inherits for a property from a box up to and including `$root`, weakest
     * first: a caller restating one value per stack on a single selector, in
     * this order, lets the source's winner win where stacks overlap.
     *
     * A stack an unconditional rule on the same or a nearer box overrides
     * cannot win anywhere and is left out.
     *
     * @return array<string, list<string>>
     */
    public function screenMediaConditionsInCascadeOrder(DOMElement $element, DOMElement $root, string $property): array
    {
        $stacks = array();
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            $presentation = ($this->declaredPresentation)($node, $property);
            $declared = array();
            foreach ($presentation->conditionStacks() as $conditions) $declared[implode('{', $conditions)] = $conditions;
            // conditional() orders the queries by their winning entry. A stack
            // that also names a cascade layer has no key here.
            $own = array();
            foreach (array_keys($presentation->conditional()) as $queries) {
                foreach ($declared[$queries] ?? array('') as $condition) {
                    if (!preg_match('/^@media\s*(.+)$/is', $condition, $match) || !MediaCondition::targetsScreen($match[1])) continue 2;
                }
                $own[$queries] = $declared[$queries];
            }
            // Any declaration on a nearer box beats an inherited one.
            $stacks = array_diff_key($own, $stacks) + $stacks;
            $base = strtolower(CssValueInspector::withoutImportant($presentation->base()));
            if (!in_array($base, array('', 'inherit', 'unset'), true) || $node->isSameNode($root)) break;
        }
        return $stacks;
    }

    /**
     * Expand pending font substitutions before choosing inherited longhands.
     * A shorthand that cannot be expanded still owns (and resets) its family:
     * it must not expose an ancestor's unrelated reset as an authored winner.
     * Conditional variants remain owned by the projected author stylesheet,
     * rather than being appended as unconditional, higher-priority values.
     *
     * @return array<string, string>
     */
    private function authoredInheritedDeclarations(DOMElement $element, bool $navigationEditor = false, array $conditions = array(), bool $skipForeignConditions = false): array
    {
        return $this->session->sourceStyleResolutionState()->authoredInheritedDeclarations(
            $element,
            $navigationEditor,
            $conditions,
            $skipForeignConditions,
            fn (DOMElement $element): array => $this->computeAuthoredInheritedDeclarations($element, $navigationEditor, $conditions, $skipForeignConditions)
        );
    }

    /**
     * @param list<string> $conditions
     * @return array<string, string>
     */
    private function computeAuthoredInheritedDeclarations(DOMElement $element, bool $navigationEditor, array $conditions, bool $skipForeignConditions): array
    {
        $cascade = array();
        $sequence = 0;
        $apply = function (array $declarations, ?string $font, array $following, bool $inline, array $specificity, ?int $layer) use (&$cascade, &$sequence, $element, $navigationEditor): void {
            if (null !== $font) {
                $resolvedFont = $this->customProperties->resolve($font, $element);
                if ($navigationEditor) {
                    // Preserve unresolved operands inside a fluid size while
                    // substituting the ancestor-scoped shorthand itself.
                    $properties = $this->cascade->customProperties($element);
                    $resolvedFont = CssVariableExpander::expand($font, static fn(string $name): ?string => $properties[$name] ?? null, 0, static fn(string $name): bool => !isset($properties[$name])) ?? $resolvedFont;
                }
                $expanded = CssFontShorthand::expand($resolvedFont, $navigationEditor);
                // CSS-wide values retain their inheritance semantics. Other
                // unexpandable values deliberately stop the ancestor search.
                $keyword = CssValueInspector::withoutImportant($font);
                $fallback = in_array(strtolower($keyword), array('inherit', 'unset', 'initial', 'revert', 'revert-layer'), true) ? $keyword : 'initial';
                $suffix = CssValueInspector::isImportant($font) ? ' !important' : '';
                foreach (array('font-family', 'font-size', 'font-style', 'font-weight', 'line-height') as $property) {
                    ($this->applyMediaTextCascadeDeclaration)($cascade, $property, $expanded[$property] ?? $fallback . $suffix, $inline, $specificity, ++$sequence, $layer);
                }
            }
            foreach ($declarations as $property => $value) {
                if ('font' === $property || (null !== $font && in_array($property, array('font-family', 'font-size', 'font-style', 'font-weight', 'line-height'), true) && !in_array($property, $following, true))) continue;
                ($this->applyMediaTextCascadeDeclaration)($cascade, (string) $property, (string) $value, $inline, $specificity, ++$sequence, $layer);
            }
        };
        // `$sequence` breaks specificity ties, so rules must arrive in source
        // order: the conditional collection lists media rules after static
        // ones, which let an overridden breakpoint value beat a later
        // unconditional rule and be restated on the navigation instance.
        foreach ($this->session->sourceStyleResolutionState()->matchingRulesInCascadeOrder($element, $navigationEditor ? 'static-conditional' : 'static') as $rule) {
            $declarations = $rule['declarations'];
            $font = $rule['pendingFont'] ?? null;
            $ruleConditions = $rule['conditions'] ?? array();
            // A conditional declaration still owns its longhands. Outside its
            // projected condition it blocks inheritance, rather than exposing
            // a body reset. Rank the blocker normally against base declarations.
            if ($navigationEditor && array() !== $ruleConditions && array() !== array_diff($ruleConditions, $conditions)) {
                if ($skipForeignConditions) continue;
                $declarations = array_map(static fn(string $value): string => 'initial' . (CssValueInspector::isImportant($value) ? ' !important' : ''), $declarations);
                if (null !== $font) $font = 'initial' . (CssValueInspector::isImportant($font) ? ' !important' : '');
            }
            $apply($declarations, $font, $rule['pendingFontFollowingProperties'] ?? array(), false, $this->cascade->specificity($rule['selector']), $rule['layerRank'] ?? null);
        }
        $inline = SourceDeclarations::inline($element);
        $order = array_flip(array_keys($inline));
        $apply($inline, $inline['font'] ?? null, isset($order['font']) ? array_slice(array_keys($inline), $order['font'] + 1) : array(), true, array(PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX), null);
        $declarations = array();
        foreach ($cascade as $property => $entry) {
            $declarations[$property] = $entry['value'] . ($entry['important'] ? ' !important' : '');
        }
        return $declarations;
    }

    /**
     * Buttons do not inherit line-height by default. Restate the UA line box
     * when a generated WordPress control would otherwise inherit page type.
     * Authored values (including inherit) and existing Core toggles keep theirs.
     *
     * @param array<string, string> $declarations Unfiltered source presentation.
     */
    public function buttonUserAgentLineHeight(DOMElement $element, array $declarations): ?string
    {
        if ( ! FormControlClassifier::isNativeButton($element) || isset($declarations['line-height'])
            || in_array('wp-block-accordion-heading__toggle', preg_split('/\s+/', $element->getAttribute('class')) ?: array(), true) ) {
            return null;
        }
        // The font shorthand sets line-height too: a global keyword (font:inherit)
        // or an explicit /line-height is authored; otherwise it resets to normal.
        $font = strtolower(trim(CssValueInspector::withoutImportant((string) ($declarations['font'] ?? ''))));
        if ( '' !== $font && ( in_array($font, array( 'inherit', 'unset', 'revert', 'revert-layer' ), true) || str_contains($font, '/') || str_contains($font, 'var(') ) ) {
            return null;
        }
        return 'normal';
    }

    /**
     * Lowercased, unquoted family names the author stylesheets declare through
     * `@font-face`. These faces exist only in the page document.
     *
     * @return array<string, true>
     */
    public function authorFontFaceFamilies(): array
    {
        $css = $this->session->sourceStyleResolutionState()->formLayoutCss();
        if ( $css === $this->fontFaceSource ) {
            return $this->fontFaceFamilies;
        }
        $families = array();
        if ( preg_match_all('/@font-face\s*\{[^{}]*?font-family\s*:\s*([^;{}]+)/i', $css, $matches) ) {
            foreach ( $matches[1] as $family ) {
                $family = strtolower(CssFontFamily::name(preg_replace('/\s*!\s*important\s*$/i', '', $family) ?? ''));
                if ( '' !== $family ) {
                    $families[$family] = true;
                }
            }
        }
        $this->fontFaceSource = $css;

        return $this->fontFaceFamilies = $families;
    }

    /** The stylesheet {@see self::$fontFaceFamilies} were read from. */
    private ?string $fontFaceSource = null;

    /** @var array<string, true> */
    private array $fontFaceFamilies = array();

    /** Evidence of generated text painted with a captured webfont, not a vendor class convention. */
    public function hasBeforeFontGlyph(DOMElement $element): bool
    {
        return null !== $this->beforeFontGlyphFamily($element);
    }

    /**
     * The `@font-face` family that paints the element's generated `::before`
     * text, read from the cascade-winning pseudo-element declarations and
     * falling back to the element's own family, which the pseudo inherits.
     */
    public function beforeFontGlyphFamily(DOMElement $element): ?string
    {
        $families = $this->authorFontFaceFamilies();
        if (array() === $families) return null;
        $declarations = ($this->beforePseudoDeclarations)($element);
        if (!preg_match('/^([\'"]).+\1$/s', trim($declarations['content'] ?? ''))) return null;
        $family = $declarations['font-family'] ?? trim(preg_replace('/\s*!\s*important\s*$/i', '', (string) ($this->resolvedSvgCascadeValue)($element, 'font-family')) ?? '');
        foreach (CssFontFamily::names($family) as $name) {
            if (isset($families[strtolower($name)])) return $family;
        }
        return null;
    }
}
