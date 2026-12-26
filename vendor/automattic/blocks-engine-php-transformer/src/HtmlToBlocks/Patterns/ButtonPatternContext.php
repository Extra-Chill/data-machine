<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NativeButtonChrome;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeIslandAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AccessibleLinkBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\UrlSafety;
use DOMElement;

/** Button recognition evidence, backed by real collaborators. */
final class ButtonPatternContext
{
    use \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ResolvedPatternStyle;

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

    /** @return array<string, string> */
    public function resolvedDeclarations(DOMElement $element): array
    {
        return SourceDeclarations::parse($this->resolvedStyle($element));
    }

    public function hostFloat(DOMElement $element): string
    {
        return CssValueInspector::declared($this->styleResolver?->authorViewport->reference($element, array( 'float' )) ?? array(), 'float');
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
        // A <button> keeps the user-agent padding (`1px 6px`) on each side its
        // author leaves unstated. The native attribute fills those sides with
        // zero, so a `py-*`-only button would lose its 6px inline padding, and
        // a button with no padding at all would take the theme's button padding.
        $paddingKeys = array_filter(array_keys($declarations), static fn (string $property): bool => str_starts_with($property, 'padding'));
        if ( 'button' === strtolower($element->tagName) && ! in_array('padding', $paddingKeys, true) ) {
            $declarations = array( 'padding' => '1px 6px' ) + $declarations;
        }
        // Source buttons without authored corners are square. Core/button instead
        // supplies a pill radius, so materialize the source default as native style.
        // Check before class-owned declarations are removed: those radii still
        // belong to the projected stylesheet, including individual corners.
        // A button painting the user-agent chrome reverts its corners in
        // generated support instead: an author radius drops the native frame.
        if ( 'button' === strtolower($element->tagName)
            && array() === array_intersect_key($declarations, array_flip(array(
                'border-radius', 'border-top-left-radius', 'border-top-right-radius',
                'border-bottom-left-radius', 'border-bottom-right-radius',
            )))
            && ! NativeButtonChrome::userAgentPainted($element, $this->styleResolver) ) {
            $declarations['border-radius'] = '0px';
        }

        return $this->styleResolver->stylesheetRuleAnalyzer()->cssDeclarationString($this->styleResolver->resolvedPresentationDeclarations(
            $element,
            $this->styleResolver->conditionalStyle()->classOwnedResponsiveDeclarations($element, $declarations),
            true
        ));
    }

    /** Inner markup as button RichText {@see StyleResolver::richTextSerializationSource()}. */
    public function richTextInnerHtml(DOMElement $element): string
    {
        $source = $this->styleResolver?->richTextSerializationSource($element) ?? $element;
        $copy = $source->cloneNode(true);
        if ( $copy instanceof DOMElement ) {
            if ( 'button' === strtolower($element->tagName) ) $this->lowerLabelDivs($element, $copy);
            $this->pruneUnpaintedHiddenLabels($element, $copy);
            return SourceDom::innerHtml($copy);
        }
        return SourceDom::innerHtml($source);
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
            if ( 'none' === $display && 'none' !== CssValueInspector::declared(SourceDeclarations::inline($span), 'display') ) {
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
