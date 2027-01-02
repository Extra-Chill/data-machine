<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ButtonLabelInset;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\LayoutParticipation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NativeButtonChrome;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeIslandAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AccessibleLinkBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\Support\UrlSafety;
use DOMElement;
use DOMNode;

/** Button recognition evidence, backed by real collaborators. */
final class ButtonPatternContext
{
    use \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ResolvedPatternStyle;

    /** Tags a saved label renders as themselves, unless a RichText marker carries their rules. */
    private const LABEL_FORMAT_TAGS = array( 'span', 'strong', 'b', 'em', 'i', 'mark', 'small', 'sub', 'sup', 'u', 's', 'del', 'ins', 'abbr', 'cite', 'code', 'kbd', 'samp', 'time', 'var' );

    public function __construct(
        private readonly ?StyleResolver $styleResolver = null,
        private readonly ?RichTextMaterialization $richTextMaterializer = null,
        private readonly ?SourceBlockCreator $createBlock = null,
        private readonly ?HtmlTransformerSession $session = null,
        private readonly ?RuntimeIslandAnalyzer $runtimeIslands = null
    ) {
    }

    /** @return array<string, mixed>|null */
    public function fileBlockFromAnchor(DOMElement $anchor): ?array
    {
        if ( ! $this->styleResolver instanceof StyleResolver || ! $this->createBlock instanceof SourceBlockCreator ) {
            return null;
        }

        $href = $this->safeFileUrl(SourceDom::attr($anchor, 'href'));
        if ( '' === $href ) {
            return null;
        }

        if ( $this->sitsInMixedLinkCluster($anchor) ) {
            return null;
        }

        $attrs = array_filter(array_merge($this->styleResolver->presentationAttributes($anchor), array(
            'href'               => $href,
            'fileName'           => $this->richText($anchor),
            'textLinkHref'       => $href,
            'showDownloadButton' => $anchor->hasAttribute('download'),
        )), static fn (mixed $value): bool => is_bool($value) ? true : '' !== $value);

        return $this->createBlock->createBlock('core/file', $attrs, array(), $anchor);
    }

    /**
     * Whether the anchor is one link among links rather than a document listing.
     *
     * core/file renders two affordances: the file link, plus a download button
     * whenever the source carried a `download` attribute. One authored anchor
     * therefore materialises as two, the author's own link is emptied of its
     * classes and loses `download` to the generated button, and both take the
     * button's smaller type. That is the right shape for a published document,
     * and the wrong one for a link that merely points at a file.
     *
     * A run of sibling anchors that all address files is a document listing, so
     * each one is a file. A cluster mixing a file link with ordinary
     * destinations — a footer reading `Email · Download CV · Work` — is a set of
     * links, and the file link is a link like the ones beside it.
     */
    private function sitsInMixedLinkCluster(DOMElement $anchor): bool
    {
        $parent = $anchor->parentNode;
        if ( ! $parent instanceof DOMElement ) {
            return false;
        }

        foreach ( $parent->childNodes as $sibling ) {
            if ( ! $sibling instanceof DOMElement || $sibling === $anchor || 'a' !== strtolower($sibling->tagName) ) {
                continue;
            }
            if ( '' === $this->safeFileUrl(SourceDom::attr($sibling, 'href')) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether the destination declares a core block support beyond the engine's baseline. */
    public function destinationSupports(string $blockName, string $support): bool
    {
        return in_array($support, $this->session?->destinationBlockSupports()[$blockName] ?? array(), true);
    }

    /** @return array<string, string> */
    public function resolvedDeclarations(DOMElement $element): array
    {
        return SourceDeclarations::parse($this->resolvedStyle($element));
    }

    /**
     * The declarations an element has only through rules that name a class of
     * an ancestor, as inline CSS. One that changes by breakpoint is left out:
     * a single value would freeze it.
     *
     * @param list<string> $classes
     */
    public function declarationsOwedToAncestorClasses(DOMElement $element, array $classes): string
    {
        $classes = array_diff($classes, SourceDom::classNames($element));
        if ( ! $this->styleResolver instanceof StyleResolver || array() === $classes ) {
            return '';
        }
        $names = '/\\.(?:' . implode('|', array_map(static fn (string $class): string => preg_quote($class, '/'), $classes)) . ')(?![\\w-])/';
        $without = SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle(
            $element,
            static fn (string $selector): bool => 1 === preg_match($names, $selector)
        ));
        $owed = array_diff_assoc(SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($element)), $without);
        foreach ( $owed as $property => $value ) {
            if ( $this->styleResolver->conditionalStyle()->declaredPresentation($element, (string) $property)->isConditional() ) {
                unset($owed[$property]);
                continue;
            }
            // Inline already beats a class rule; only an important one needs more.
            $value = CssValueInspector::isImportant($without[$property] ?? '') ? $value : CssValueInspector::withoutImportant($value);
            $owed[$property] = $this->styleResolver->customProperties->resolve($value, $element);
        }

        return $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($owed);
    }

    public function hostFloat(DOMElement $element): string
    {
        return CssValueInspector::declared($this->styleResolver?->authorViewport->reference($element, array( 'float' )) ?? array(), 'float');
    }

    /**
     * Where a native button that is a block of its own sits on its line, or
     * null for any other control. Its automatic width is fit-content, so its
     * side margins place it and the inherited `text-align` does not.
     */
    public function blockButtonAlignment(DOMElement $element): ?string
    {
        if ( ! $this->styleResolver instanceof StyleResolver
            || ! FormControlClassifier::isNativeButton($element)
            || ! in_array(CssValueInspector::declared($this->resolvedDeclarations($element), 'display'), array( 'block', 'flex', 'grid', 'table' ), true) ) {
            return null;
        }
        $participation = LayoutParticipation::resolve($element, $this->styleResolver);
        if ( LayoutParticipation::BLOCK !== $participation->context || $participation->positioned || ! in_array($this->hostFloat($element), array( '', 'none' ), true) ) {
            return null;
        }

        return ButtonLabelInset::autoMarginAlignment($this->styleResolver->authorViewport->reference($element, ButtonLabelInset::SPACING_PROPERTIES));
    }

    /**
     * Whether the element is a statically positioned `display:flex` box at
     * every breakpoint the source declares, so a core/buttons flex root can
     * stand in for it without changing its formatting context anywhere.
     */
    public function isUnconditionalFlexRow(DOMElement $element): bool
    {
        if ( ! $this->styleResolver instanceof StyleResolver ) {
            return false;
        }
        $inline = SourceDeclarations::inline($element)['display'] ?? null;
        $declared = $this->styleResolver->conditionalStyle()->declaredPresentation($element, 'display');
        $displays = null === $inline ? array_merge(array( $declared->base() ), array_values($declared->conditional())) : array( $inline );
        foreach ( $displays as $display ) {
            if ( 'flex' !== CssValueInspector::comparable($this->styleResolver->customProperties->resolve((string) $display, $element)) ) {
                return false;
            }
        }

        return in_array(CssValueInspector::declared($this->resolvedDeclarations($element), 'position'), array( '', 'static' ), true);
    }

    public function controlSurfaceStyle(DOMElement $element): string
    {
        if ( ! $this->styleResolver instanceof StyleResolver ) {
            return '';
        }

        return $this->styleResolver->customProperties->resolve(
            $this->styleResolver->conditionalStyle()->controlSurfaceResolvedStyle($element),
            $element
        );
    }

    /** Whether the source control paints the browser's own `buttonface` fill. */
    public function paintsUserAgentChrome(DOMElement $element): bool
    {
        return $this->styleResolver instanceof StyleResolver
            && NativeButtonChrome::userAgentBackground($element, $this->styleResolver);
    }

    public function controlStateOwnsBackground(DOMElement $element): bool
    {
        return FormControlClassifier::isNativeButton($element) && $this->styleResolver instanceof StyleResolver
            && $this->styleResolver->conditionalStyle()->controlStateOwnsProperty($element, 'background-color');
    }

    /** Native supports must leave conditional families on their projected author selectors. */
    public function nativePresentationStyle(DOMElement $element): string
    {
        if (! $this->styleResolver instanceof StyleResolver) {
            return '';
        }

        $declarations = SourceDeclarations::parse($this->styleResolver->specificityResolvedPresentationStyle($element));
        // Read before conditional/class-owned declarations are filtered: an
        // authored line-height must stay owned by its projected selector.
        $uaLineHeight = $this->styleResolver->typography()->buttonUserAgentLineHeight($element, $declarations);
        if ( null !== $uaLineHeight ) {
            $declarations['line-height'] = $uaLineHeight;
        }
        // Anchors have no UA padding. Promoting one to core/button must not
        // introduce theme button padding when the source owns no padding at all.
        if ('a' === strtolower($element->tagName)
            && array() === array_intersect_key($declarations, array_flip(array(
                'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
            )))) {
            $declarations['padding'] = '0px';
        }
        // A native button keeps the user-agent padding (`1px 6px`) on each side its
        // author leaves unstated. The native attribute fills those sides with
        // zero, so a `py-*`-only button would lose its 6px inline padding, and
        // a button with no padding at all would take the theme's button padding.
        $paddingKeys = array_filter(array_keys($declarations), static fn (string $property): bool => str_starts_with($property, 'padding'));
        if ( FormControlClassifier::isNativeButton($element) && ! in_array('padding', $paddingKeys, true) ) {
            $declarations = array( 'padding' => '1px 6px' ) + $declarations;
        }
        // Source buttons without authored corners are square. Core/button instead
        // supplies a pill radius, so materialize the source default as native style.
        // Check before class-owned declarations are removed: those radii still
        // belong to the projected stylesheet, including individual corners.
        // A button painting the user-agent chrome reverts its corners in
        // generated support instead: an author radius drops the native frame.
        if ( FormControlClassifier::isNativeButton($element)
            && array() === array_intersect_key($declarations, array_flip(array(
                'border-radius', 'border-top-left-radius', 'border-top-right-radius',
                'border-bottom-left-radius', 'border-bottom-right-radius',
            )))
            && ! NativeButtonChrome::userAgentFaceAndRadius($element, $this->styleResolver) ) {
            $declarations['border-radius'] = '0px';
        }

        $conditional = $this->styleResolver->conditionalStyle();
        if (FormControlClassifier::isNativeButton($element)) {
            $declarations = $conditional->withoutControlStateOwnedDeclarations($element, $declarations);
        }
        return $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($this->styleResolver->resolvedPresentationDeclarations(
            $element,
            $conditional->classOwnedResponsiveDeclarations($element, $declarations),
            true
        ));
    }

    /**
     * Inner markup as button RichText {@see StyleResolver::richTextSerializationSource()}.
     * With `$ownsColors`, coloured label spans state their colour as an editor format.
     */
    public function richTextInnerHtml(DOMElement $element, bool $ownsColors = false): string
    {
        $source = $this->styleResolver?->richTextSerializationSource($element) ?? $element;
        $copy = $source->cloneNode(true);
        if ( $copy instanceof DOMElement ) {
            if ( in_array(strtolower($element->tagName), array( 'button', 'a' ), true) ) $this->lowerLabelDivs($element, $copy);
            $this->pruneUnpaintedHiddenLabels($element, $copy);
            if ( $ownsColors ) $this->richTextMaterializer?->carryLabelColors($element, $copy);
            return SourceDom::innerHtml($copy);
        }
        return SourceDom::innerHtml($source);
    }

    /** Whether another width or an interaction state gives the element a visible display. */
    private function isShownElsewhere(DOMElement $element): bool
    {
        foreach ( $this->session?->sourceStyleResolutionState()->matchingRevealStateRules($element) ?? array() as $rule ) {
            if ( ! in_array(CssValueInspector::declared($rule['declarations'] ?? array(), 'display'), array( '', 'none' ), true) ) return true;
        }
        return $this->styleResolver?->conditionalStyle()->hasConditionalVisibleDisplay($element) ?? false;
    }

    /** Keep hidden, text-bearing DIV labels on RichText-safe carriers. */
    private function lowerLabelDivs(DOMElement $source, DOMElement $copy): bool
    {
        $changed = false;
        $sources = iterator_to_array($source->getElementsByTagName('*'));
        $copies = iterator_to_array($copy->getElementsByTagName('*'));
        foreach ( $sources as $index => $node ) {
            $target = $copies[$index] ?? null;
            if ( ! $target instanceof DOMElement || 'div' !== strtolower($node->tagName) ) continue;
            $display = CssValueInspector::declared($this->resolvedDeclarations($node), 'display');
            // Text-free DIVs must stay on the existing button-decoration path.
            if ( 'none' !== $display || '' === trim($node->textContent ?? '') ) continue;
            $span = $copy->ownerDocument->createElement('span');
            foreach ( $target->attributes as $attribute ) {
                $span->setAttribute($attribute->nodeName, $attribute->nodeValue ?? '');
            }
            // A label another width or a state shows keeps its class rules; an inline value would hide it there too.
            if ( ! $this->isShownElsewhere($node)
                && 'none' !== CssValueInspector::declared(SourceDeclarations::inline($span), 'display') ) {
                $span->setAttribute('style', ltrim(rtrim($span->getAttribute('style'), '; ') . ';display:none', ';'));
            }
            while ( null !== $target->firstChild ) $span->appendChild($target->firstChild);
            $target->parentNode?->replaceChild($span, $target);
            $changed = true;
        }
        return $changed;
    }

    /** Prune only unpainted hidden leaves; wrappers around retained paint stay. */
    private function pruneUnpaintedHiddenLabels(DOMElement $source, DOMElement $copy): void
    {
        $elements = static fn (DOMElement $node): array => array_values(array_filter(iterator_to_array($node->childNodes), static fn ($child): bool => $child instanceof DOMElement));
        $sources = $elements($source);
        $copies = $elements($copy);
        foreach ( $sources as $index => $child ) {
            $target = $copies[$index] ?? null;
            if ( !$target instanceof DOMElement ) {
                continue;
            }
            $this->pruneUnpaintedHiddenLabels($child, $target);
            if ( 'true' === $child->getAttribute('aria-hidden')
                && 0 === SourceDom::childElementCount($target)
                && '' === trim($target->textContent ?? '')
                && !$this->hasLabelPaint($child) ) {
                $target->parentNode?->removeChild($target);
            }
        }
    }

    /** Give the span the source div's selector identity, even for type selectors. */
    public function carryLabelBox(DOMElement $source, DOMElement $target): void
    {
        $marker = $this->session?->authorSelectorProjectionState()->ensureRichTextMarker(SourceDom::sourceElementIdentity($source)) ?? '';
        if ( '' !== $marker ) {
            $target->setAttribute('data-blocks-engine-richtext-marker', $marker);
        }
    }

    /** Look for a separate label box, including in media and device-scoped rules. */
    public function labelOwnsBox(DOMElement $element): bool
    {
        $declarationSets = array( SourceDeclarations::inline($element) );
        foreach ( $this->session?->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') ?? array() as $rule ) {
            $declarationSets[] = $rule['declarations'];
        }
        foreach ( $declarationSets as $declarations ) {
            if ( in_array(CssValueInspector::declared($declarations, 'position'), array( 'absolute', 'fixed' ), true)
                || ( $this->styleResolver instanceof StyleResolver && WrapperDecision::buttonLabelWrapper(
                    $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($declarations)
                )->isPreserve() ) ) {
                return true;
            }
        }
        return false;
    }

    /** Whether author CSS sizes a box that is a block only because its element is one by default. */
    public function sizesDefaultBlock(DOMElement $element): bool
    {
        $sized = false;
        $declarationSets = array_column($this->session?->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') ?? array(), 'declarations');
        foreach ( array( SourceDeclarations::inline($element), ...$declarationSets ) as $declarations ) {
            if ( '' !== CssValueInspector::declared($declarations, 'display') ) return false;
            foreach ( array( 'width', 'height' ) as $property ) {
                $sized = $sized || ! in_array(CssValueInspector::declared($declarations, $property), array( '', 'auto' ), true);
            }
        }
        return $sized;
    }

    /** Whether a box is a block on every device only because its element is one by default. */
    public function staysDefaultBlock(DOMElement $element, DOMElement $control): bool
    {
        $rules = $this->session?->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') ?? array();
        $declarationSets = array( SourceDeclarations::inline($element), ...array_column($rules, 'declarations') );
        // A class another device swaps in on or around the box can set it too.
        for ( $box = $element; $box instanceof DOMElement && ! $box->isSameNode($control); $box = $box->parentNode ) {
            foreach ( AuthorStyleAnalysis::swappedClasses($box) ?? array() as $class ) {
                array_push($declarationSets, ...array_column($this->session?->authorStyleAnalysis()->swappedClassRules($class) ?? array(), 1));
            }
        }
        foreach ( $declarationSets as $declarations ) {
            if ( '' !== CssValueInspector::declared($declarations, 'display') ) return false;
        }
        return true;
    }

    private function hasLabelPaint(DOMElement $element): bool
    {
        if ( $this->isRuntimeDomTarget($element) ) {
            return true;
        }
        foreach ( $this->resolvedDeclarations($element) as $property => $value ) {
            if ( preg_match('/^(?:width|height|min-width|min-height|max-width|max-height|background(?:-.+)?|border(?:-.+)?|box-shadow)$/', $property)
                && !in_array(strtolower(trim($value)), array('', 'none', 'auto', 'transparent', '0', '0px'), true) ) {
                return true;
            }
        }
        foreach ( $this->session?->sourceStyleResolutionState()->pseudoElementRules() ?? array() as $rule ) {
            if ( $this->session?->sourceStyleResolutionState()->matches($element, $rule['selector']) ) {
                return true;
            }
        }
        return false;
    }

    public function richText(DOMElement $element): string
    {
        if ( 'button' === strtolower($element->tagName) && $element->getElementsByTagName('div')->length > 0 ) {
            $copy = ($this->styleResolver?->richTextSerializationSource($element) ?? $element)->cloneNode(true);
            if ( $copy instanceof DOMElement && $this->lowerLabelDivs($element, $copy) ) {
                return SourceDom::innerHtml($copy);
            }
        }
        return $this->richTextMaterializer?->content($element) ?? SourceDom::innerHtml($element);
    }

    /** @param (\Closure(DOMElement, string): string)|null $imageMarkup */
    public function materializeSvgImages(DOMElement $element, string $content, ?\Closure $imageMarkup = null): ?string
    {
        return $this->richTextMaterializer?->contentWithMaterializedSvgImages($element, $content, $imageMarkup);
    }

    public function attribute(DOMElement $element, string $name): string
    {
        return SourceDom::attr($element, $name);
    }

    public function isGridItem(DOMElement $element): bool
    {
        return $element->parentNode instanceof DOMElement
            && in_array($this->authoredDisplay($element->parentNode), array( 'grid', 'inline-grid' ), true);
    }

    public function needsGridWidthPreset(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if ( ! $parent instanceof DOMElement || ! $this->isGridItem($element) ) {
            return false;
        }

        // The responsive stretch rules only apply to controls without an
        // authored width, even when the width appears in a media query.
        if ( isset(SourceDeclarations::inline($element)['width'])
            || array() !== $this->styleResolver?->authorDeclaredPropertyValues($element, array( 'width' )) ) {
            return true;
        }

        foreach ( $this->styleResolver?->conditionalStyle()->conditionalDisplayRules($parent) ?? array() as $display ) {
            if ( in_array(CssValueInspector::comparable($display), array( 'flex', 'inline-flex' ), true) ) {
                return false;
            }
        }

        return true;
    }

    /** Whether the capture recorded what pressing the button does. */
    public function hasCapturedAction(DOMElement $button): bool
    {
        return null !== $this->session?->capturedButtonAction($button);
    }

    public function isRuntimeDomTarget(DOMElement $element): bool
    {
        return $this->runtimeIslands?->isRuntimeDomTarget($element) ?? false;
    }

    /**
     * The control renders the anchor's descendants with their source identity
     * (classes, nesting), so author rules keep addressing them as written.
     * Rules that reach them through the anchor itself are projected onto the
     * emitted control element by the author selector projection. A surface
     * unwrapped into that control is projected, not retained label markup.
     * Logo labels can limit this override to predicted block/layout topology:
     * their materialized RichText carriers already agree with the saved label.
     * When supplied, $labelHtml identifies the RichText markers actually saved
     * in the label; those carriers keep their role and subject projection.
     */
    public function retainSourceDescendants(DOMElement $anchor, ?DOMElement $projectedSurface = null, bool $onlyProjectedTopology = false, string $labelHtml = ''): void
    {
        $projections = $this->session?->authorSelectorProjectionState();
        foreach ( $anchor->getElementsByTagName('*') as $descendant ) {
            if ( $descendant === $projectedSurface ) {
                continue;
            }
            $path = $descendant->getNodePath() ?? '';
            // Materialized RichText markers own their selector identity even
            // inside retained label topology. Treating them as raw source
            // suppresses subject classes while the richtext role excludes
            // them from the original author selector branch.
            $richTextMarker = $projections?->richTextMarker($path) ?? '';
            if ( '' !== $richTextMarker && str_contains($labelHtml, $richTextMarker) ) {
                continue;
            }
            // Logo labels are materialized through RichText before being saved.
            // Their existing carriers still own author styles (including universal
            // resets); only predicted block/carrier topology needs overriding.
            if ( $onlyProjectedTopology && null !== $projections
                && ! $projections->isInlineLayoutCarrierPath($path)
                && '' === $projections->semanticMarker($path)
                && '' === $projections->imageWrapperMarker($path) ) {
                continue;
            }
            $projections?->markRetainedSourcePath($path);
        }
    }

    /**
     * A tag the saved label renders bare (`<strong>` in `.card strong`, `<span>`
     * in `.card>span`) is its source element: it has no marker, so a rule naming
     * it through the anchor must follow the anchor onto the emitted link.
     */
    public function retainLabelFormats(DOMElement $anchor, DOMElement $projectedSurface, string $labelHtml): void
    {
        $projections = $this->session?->authorSelectorProjectionState();
        foreach ( $anchor->getElementsByTagName('*') as $descendant ) {
            $tag = strtolower($descendant->tagName);
            $path = $descendant->getNodePath() ?? '';
            if ( $descendant !== $projectedSurface && in_array($tag, self::LABEL_FORMAT_TAGS, true)
                && 1 === preg_match('/<' . $tag . '\\b/i', $labelHtml) && '' === ( $projections?->richTextMarker($path) ?? '' ) ) {
                $projections?->markRetainedSourcePath($path);
            }
        }
    }

    /**
     * Whether the saved label still renders this source descendant as its own
     * RichText carrier, so the descendant keeps its box inside the link
     * rather than being absorbed into it.
     */
    public function labelRendersDescendant(DOMElement $descendant, string $labelHtml): bool
    {
        $marker = $this->session?->authorSelectorProjectionState()->richTextMarker($descendant->getNodePath() ?? '') ?? '';

        return '' !== $marker && str_contains($labelHtml, $marker);
    }

    /**
     * Add the margin and padding of the label boxes the saved label
     * ($labelHtml) no longer renders to the button's own padding.
     *
     * One sum at every author breakpoint is native padding. A sum that changes
     * between breakpoints goes to generated rules on a marker class, since an
     * inline value would freeze one width; those rules stand down as soon as
     * the owner saves a padding of their own.
     *
     * @param array<string, mixed> $attrs core/button attributes.
     * @return array<string, mixed>
     */
    public function withLabelInset(DOMElement $control, string $labelHtml, array $attrs): array
    {
        $attrs = $this->withLabelAlignment($control, $labelHtml, $attrs);
        $boxes = $this->foldedLabelBoxes($control, $labelHtml, ButtonLabelInset::SPACING_PROPERTIES);
        if ( array() === $boxes || ! $this->styleResolver instanceof StyleResolver || null === $this->session ) {
            return $attrs;
        }
        $viewport = $this->styleResolver->authorViewport;
        $read = fn (DOMElement $element, float $width): array => array(
            'tag'          => strtolower($element->tagName),
            'declarations' => array_map(
                fn (string $value): string => $this->styleResolver->customProperties->resolve($value, $element),
                $viewport->atViewport($element, ButtonLabelInset::PROPERTIES, $width)
            ),
        );
        // Between two breakpoints nothing changes. `min-width` switches at its
        // width, `max-width` just after it.
        $widths = array( 0.0 );
        foreach ( $viewport->widthBreakpoints() as $breakpoint ) {
            array_push($widths, $breakpoint, $breakpoint + 0.02);
        }
        $steps = array();
        $adds = false;
        $last = null;
        foreach ( $widths as $width ) {
            $inset = ButtonLabelInset::padding($read($control, $width), array_map(static fn (DOMElement $box): array => $read($box, $width), $boxes));
            if ( null === $inset ) {
                return $attrs;
            }
            $adds = $adds || $inset['adds'];
            if ( $last !== $inset['padding'] ) {
                $steps[(string) $width] = $last = $inset['padding'];
            }
        }
        if ( ! $adds ) {
            return $attrs;
        }
        if ( 1 === count($steps) && isset($attrs['style']['spacing']['padding']) ) {
            $attrs['style']['spacing']['padding'] = array_combine(array( 'top', 'right', 'bottom', 'left' ), reset($steps));

            return $attrs;
        }
        unset($attrs['style']['spacing']['padding']);
        if ( array() === ($attrs['style']['spacing'] ?? null) ) unset($attrs['style']['spacing']);
        if ( array() === ($attrs['style'] ?? null) ) unset($attrs['style']);
        $marker = 'blocks-engine-button-label-inset-' . substr(hash('sha256', (string) json_encode($steps)), 0, 12);
        $css = '';
        foreach ( $steps as $width => $padding ) {
            $rule = '.' . $marker . '.' . $marker . '>.wp-block-button__link:not([style*="padding"]){padding:' . ButtonLabelInset::shorthand($padding) . '!important}';
            $css .= 0.0 === (float) $width ? $rule : '@media (min-width:' . $width . 'px){' . $rule . '}';
        }
        $this->session->generatedSupportStylesheetState()->registerNativeButton($marker, $css);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $marker);

        return $attrs;
    }

    /**
     * Keep a flex or grid box the source declares inline on the saved link.
     * Class rules reach the link through projected author selectors, but the
     * geometry carrier styles the wrapper, whose child is the link, so the
     * link's label items would lose their row, gap and alignment.
     *
     * @param array<string, mixed> $attrs core/button attributes.
     * @return array<string, mixed>
     */
    public function withInlineFormattingContext(DOMElement $control, array $attrs): array
    {
        $declarations = array_intersect_key(SourceDeclarations::inline($control), array_flip(array(
            'display', 'flex-direction', 'flex-wrap', 'flex-flow', 'align-items', 'align-content',
            'justify-content', 'justify-items', 'gap', 'row-gap', 'column-gap',
        )));
        if ( ! in_array(CssValueInspector::declared($declarations, 'display'), array( 'flex', 'inline-flex', 'grid', 'inline-grid' ), true) || null === $this->session ) {
            return $attrs;
        }
        $css = '';
        foreach ( $declarations as $property => $value ) {
            $css .= $property . ':' . CssValueInspector::withoutImportant($value) . '!important;';
        }
        $marker = 'blocks-engine-button-inline-layout-' . substr(hash('sha256', $css), 0, 12);
        $this->session->generatedSupportStylesheetState()->registerNativeButton($marker, '.' . $marker . '.' . $marker . '>.wp-block-button__link{' . rtrim($css, ';') . '}');
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $marker);

        return $attrs;
    }

    /**
     * Restate where the label boxes the saved label no longer renders placed
     * their text, by alignment or automatic margins, on the link, for each range between author breakpoints. The
     * rules stand down when the owner aligns the button's text.
     *
     * @param array<string, mixed> $attrs core/button attributes.
     * @return array<string, mixed>
     */
    private function withLabelAlignment(DOMElement $control, string $labelHtml, array $attrs): array
    {
        $boxes = $this->foldedLabelBoxes($control, $labelHtml, ButtonLabelInset::ALIGNMENT_PROPERTIES);
        if ( array() === $boxes || ! $this->styleResolver instanceof StyleResolver || null === $this->session ) {
            return $attrs;
        }
        $viewport = $this->styleResolver->authorViewport;
        $read = fn (DOMElement $element, float $width): array => array(
            'tag'          => strtolower($element->tagName),
            'declarations' => array_map(
                fn (string $value): string => $this->styleResolver->customProperties->resolve($value, $element),
                $viewport->atViewport($element, array( 'width', 'height', ...ButtonLabelInset::ITEM_PLACEMENT_PROPERTIES, ...ButtonLabelInset::ALIGNMENT_PROPERTIES ), $width)
            ),
        );
        $starts = array( 0.0 );
        foreach ( $viewport->widthBreakpoints() as $breakpoint ) {
            array_push($starts, $breakpoint, $breakpoint + 0.02);
        }
        $icon = $this->isIconLabel($boxes[0], $labelHtml);
        $last = $boxes[count($boxes) - 1];
        $items = array_values(array_filter(iterator_to_array($last->childNodes), static fn (DOMNode $node): bool => $node instanceof DOMElement));
        $steps = array();
        foreach ( $starts as $start ) {
            $outer = $read($control, $start);
            $inner = array_map(static fn (DOMElement $box): array => $read($box, $start), $boxes);
            $rule = $icon ? ButtonLabelInset::iconPlacement($outer, $inner) : '';
            $rule = '' === $rule
                ? ButtonLabelInset::alignment($outer, $inner, array_map(static fn (DOMElement $item): array => $read($item, $start), $items))
                : $rule;
            if ( array() === $steps || end($steps) !== $rule ) {
                $steps[(string) $start] = $rule;
            }
        }
        if ( array( '' ) === array_values($steps) ) {
            return $attrs;
        }
        $marker = 'blocks-engine-button-label-align-' . substr(hash('sha256', (string) json_encode($steps)), 0, 12);
        $css = '';
        $edges = array_keys($steps);
        foreach ( array_values($steps) as $index => $declarations ) {
            if ( '' === $declarations ) {
                continue;
            }
            $conditions = array();
            if ( 0 < $index ) $conditions[] = '(min-width:' . $edges[$index] . 'px)';
            if ( isset($edges[$index + 1]) ) $conditions[] = '(max-width:' . ((float) $edges[$index + 1] - 0.01) . 'px)';
            $rule = str_repeat('.' . $marker, 3) . '>.wp-block-button__link:not([class*="has-text-align-"]){' . $declarations . '}';
            $css .= array() === $conditions ? $rule : '@media ' . implode(' and ', $conditions) . '{' . $rule . '}';
        }
        $this->session->generatedSupportStylesheetState()->registerNativeButton($marker, $css);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $marker);

        return $attrs;
    }

    /**
     * The nested boxes that each hold the whole label, outermost first, up to
     * the first one the saved label still renders. A sibling hidden at every
     * width takes no space, so the box beside it still holds the whole label;
     * one shown at any width shares the row, and the spacing between the two
     * is not the control's padding. Empty when no box declares one of the
     * properties.
     *
     * @param list<string> $properties
     * @return list<DOMElement>
     */
    private function foldedLabelBoxes(DOMElement $control, string $labelHtml, array $properties): array
    {
        $boxes = array();
        $declares = false;
        for ( $element = $control; ; $element = $child ) {
            $child = null;
            foreach ( $element->childNodes as $node ) {
                if ( XML_COMMENT_NODE === $node->nodeType || ( XML_TEXT_NODE === $node->nodeType && '' === trim($node->textContent ?? '') ) ) {
                    continue;
                }
                if ( $node instanceof DOMElement && $this->isNeverDisplayed($node) ) {
                    continue;
                }
                if ( ! $node instanceof DOMElement || null !== $child ) {
                    break 2;
                }
                $child = $node;
            }
            // A label can be only an icon, which the saved label holds as a bare image.
            if ( null === $child || in_array(strtolower($child->tagName), array( 'svg', 'img', 'picture' ), true)
                || ( '' === trim($child->textContent ?? '') && ! $this->isIconLabel($child, $labelHtml) )
                || $this->labelRendersDescendant($child, $labelHtml) ) {
                break;
            }
            $class = trim($child->getAttribute('class'));
            if ( '' !== $class && str_contains($labelHtml, 'class="' . $class) ) {
                break;
            }
            $boxes[] = $child;
            $declares = $declares
                || array() !== array_intersect_key(SourceDeclarations::inline($child), array_flip($properties))
                || array() !== $this->styleResolver?->authorDeclaredPropertyValues($child, $properties);
        }

        return $declares ? $boxes : array();
    }

    /** Whether the box holds the one image that is the whole saved label. */
    private function isIconLabel(DOMElement $box, string $labelHtml): bool
    {
        return 1 === preg_match('/^\s*<img\b[^>]*>\s*$/i', $labelHtml)
            && 1 === $box->getElementsByTagName('svg')->length + $box->getElementsByTagName('img')->length;
    }

    private function isNeverDisplayed(DOMElement $element): bool
    {
        // An author `display` outranks the user agent's rule for `hidden`.
        if ( $element->hasAttribute('hidden')
            && '' === CssValueInspector::declared(SourceDeclarations::inline($element), 'display')
            && array() === $this->styleResolver?->authorDeclaredPropertyValues($element, array( 'display' )) ) {
            return true;
        }

        return $this->styleResolver?->conditionalStyle()->isDisplayNoneAtEveryViewport($element) ?? false;
    }

    /**
     * core/button's label is RichText, which cannot hold an element without
     * text. A text-free child the author paints at either edge of the button
     * (a selection dot beside the label, say) is the button's own decoration:
     * project its author rules onto the link's matching pseudo-element so it
     * keeps its box, order and states. Children the saved label still
     * renders ($labelHtml) keep their own box. Returns the class that scopes
     * those pseudo-elements, or '' when the button has no such child.
     */
    public function installEdgeDecorations(DOMElement $button, string $labelHtml): string
    {
        $projections = $this->session?->authorSelectorProjectionState();
        if ( null === $projections ) {
            return '';
        }
        $children = array();
        foreach ( $button->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $children[] = $child;
            } elseif ( XML_TEXT_NODE === $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                $children[] = null;
            }
        }
        if ( count($children) < 2 ) {
            return '';
        }
        $edges = array();
        if ( self::isDroppedEdgeDecoration($children[0], $labelHtml) ) {
            $edges['::before'] = $children[0];
        }
        if ( self::isDroppedEdgeDecoration($children[count($children) - 1], $labelHtml) ) {
            $edges['::after'] = $children[count($children) - 1];
        }
        if ( array() === $edges ) {
            return '';
        }
        $marker = 'blocks-engine-button-decoration-' . substr(hash('sha256', $button->getNodePath() ?? ''), 0, 12);
        $link = ':where(.wp-block-button.' . $marker . ')>:where(.wp-block-button__link)';
        $css = '';
        foreach ( $edges as $pseudo => $decoration ) {
            $projections->installInnerSubject($decoration->getNodePath() ?? '', $link, $pseudo);
            $css .= $link . $pseudo . '{content:"";display:block;box-sizing:border-box}';
        }
        $this->session?->generatedSupportStylesheetState()->appendNativeButton($marker, $css);

        return $marker;
    }

    /**
     * A text-free, childless element (source formatting whitespace aside),
     * painted only by author CSS, that the label no longer renders.
     */
    private static function isDroppedEdgeDecoration(?DOMElement $element, string $labelHtml): bool
    {
        $class = trim($element?->getAttribute('class') ?? '');

        return $element instanceof DOMElement
            && in_array(strtolower($element->tagName), array( 'div', 'span', 'i' ), true)
            && SourceDom::isEmptyInlineBox($element)
            && '' !== $class
            && ! str_contains($labelHtml, $class);
    }

    /**
     * `$wrapper` is the anchor's single wrapper child whose label `$content`
     * holds; the block's RichText element renders as that wrapper.
     */
    public function accessibleNameCompanion(DOMElement $anchor, string $content, ?DOMElement $wrapper = null, bool $sourceArtwork = false, ?DOMElement $sourceAnchor = null): PatternRecognitionResult
    {
        // The link keeps the anchor and the descendants its content renders
        // with their source identity, so author rules keep addressing them
        // as written instead of through a paragraph carrier it never emits.
        $sourceAnchor ??= $anchor;
        $this->session?->authorSelectorProjectionState()->markRetainedSourcePath($sourceAnchor->getNodePath() ?? '');
        $this->retainSourceDescendants($sourceAnchor);
        // Linked artwork must stay inline: a RichText span changes selector
        // topology and an external image cannot inherit hover/focus paint.
        $contentMode = $sourceArtwork || 0 < $anchor->getElementsByTagName('button')->length ? 'raw-source' : ($wrapper instanceof DOMElement ? 'rich-text' : 'inline-rich-text');
        if ( 'raw-source' === $contentMode ) {
            $wrapper = null;
        }
        $registry = $this->session?->generatedBlockRegistry()
            ?? throw new \LogicException('Generated block registry has not been prepared for this transform.');
        $generator = new AccessibleLinkBlockGenerator();
        $namespace = $registry->namespace();
        $registry->register(AccessibleLinkBlockGenerator::class, $generator->definition($namespace));
        $attrs = array_filter(array(
            'href' => UrlSafety::sanitize(SourceDom::attr($anchor, 'href')),
            'accessibleLabel' => SourceDom::attr($anchor, 'aria-label'),
            'content' => $content,
            'contentMode' => $contentMode,
            'contentTagName' => $wrapper instanceof DOMElement && 'span' !== strtolower($wrapper->tagName) ? AccessibleLinkBlockGenerator::contentTagName($wrapper->tagName) : '',
            'contentAttributes' => $wrapper instanceof DOMElement ? $this->accessibleLinkContentAttributes($wrapper) : array(),
            'className' => SourceDom::attr($anchor, 'class'),
            'style' => SourceDom::attr($anchor, 'style'),
            'id' => SourceDom::attr($anchor, 'id'),
            'linkTarget' => SourceDom::attr($anchor, 'target'),
            'rel' => SourceDom::attr($anchor, 'rel'),
            'sourceAttributes' => $this->accessibleLinkSourceAttributes($anchor),
        ), static fn (mixed $value, string $key): bool => '' !== $value && ( ! is_array($value) || array() !== $value || 'sourceAttributes' === $key ), ARRAY_FILTER_USE_BOTH);
        $markup = $generator->markup($attrs);

        return new PatternRecognitionResult(BlockFactory::leaf($namespace . '/' . AccessibleLinkBlockGenerator::LOCAL_NAME, $attrs, $markup));
    }

    /**
     * The companion for a link whose artwork must stay inline source SVG: its
     * sanitized children become the link's raw-source content.
     */
    public function sourceArtworkCompanion(DOMElement $anchor, MarkupPatternContext $markup): ?PatternRecognitionResult
    {
        $content = '';
        foreach ( $anchor->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $content .= $markup->safeArtworkHtml($child);
            } elseif ( $child instanceof \DOMText ) {
                $content .= htmlspecialchars($child->textContent, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
        }
        $safeAnchor = HtmlSerialization::parseDocument($markup->safeFallbackHtml($anchor))->getElementsByTagName('a')->item(0);

        return $safeAnchor instanceof DOMElement ? $this->accessibleNameCompanion($safeAnchor, $content, null, true, $anchor) : null;
    }

    /** @return array<string, string> */
    private function accessibleLinkContentAttributes(DOMElement $wrapper): array
    {
        $attributes = array();
        foreach ( $wrapper->attributes ?? array() as $attribute ) {
            $name = strtolower($attribute->name);
            if ( AccessibleLinkBlockGenerator::isContentAttributeName($name) ) {
                $attributes[$name] = $attribute->value;
            }
        }
        ksort($attributes);

        return $attributes;
    }

    /** @return array<string, string> */
    private function accessibleLinkSourceAttributes(DOMElement $anchor): array
    {
        $attributes = array();
        foreach ( $anchor->attributes ?? array() as $attribute ) {
            $name = strtolower($attribute->name);
            if ( 'role' === $name || str_starts_with($name, 'data-') || ( str_starts_with($name, 'aria-') && 'aria-label' !== $name ) ) {
                $attributes[$name] = $attribute->value;
            }
        }
        ksort($attributes);

        return $attributes;
    }

    private function authoredDisplay(DOMElement $element): string
    {
        if ( ! $this->styleResolver instanceof StyleResolver ) {
            return '';
        }

        $display = '';
        foreach ( $this->session?->sourceStyleResolutionState()->matchingRules($element, 'static') ?? array() as $rule ) {
            if ( isset($rule['declarations']['display']) ) {
                $display = (string) $rule['declarations']['display'];
            }
        }

        $inline = SourceDeclarations::inline($element);

        return CssValueInspector::comparable((string) ($inline['display'] ?? $display));
    }

    private function safeFileUrl(string $url): string
    {
        $url = UrlSafety::sanitize($url, wordpressProtocols: true);
        if ( '' === $url ) {
            return '';
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return in_array($extension, array( 'doc', 'docx', 'odp', 'ods', 'odt', 'pdf', 'ppt', 'pptx', 'rtf', 'txt', 'xls', 'xlsx', 'zip' ), true) ? $url : '';
    }
}
