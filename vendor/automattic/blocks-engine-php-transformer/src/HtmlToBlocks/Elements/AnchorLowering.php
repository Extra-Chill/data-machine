<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LinkedResponsiveContentBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\ImageUrlResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LinkUrlSanitizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use DOMElement;

/**
 * Lowers anchors: image-only and linked-image anchors, responsive linked
 * content, and link wrappers around block content, including the mixed-media
 * link groups a paragraph unwraps into.
 */
final class AnchorLowering implements ButtonLinkLeftovers
{
    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly PatternTreeConverter $tree,
        private readonly StyleResolver $styleResolver,
        private readonly HtmlTransformerSession $session,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly SourceElementDescription $sourceElementDescription,
        private readonly ImageLowering $imageLowering,
        private readonly ImageUrlResolver $imageUrls,
        private readonly LayoutShellLowering $layoutShells,
        private readonly LinkWrapperPropagator $linkWrapperPropagator,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly CustomImageHostLowering $customImageHosts
    ) {
    }

    public function imageBlockFromAnchor(DOMElement $anchor): ?array
    {
        $href = LinkUrlSanitizer::sanitize(SourceDom::attr($anchor, 'href'));
        if ( ! $this->imageLowering->isImageOnlyAnchor($anchor) ) {
            return null;
        }
        if ( '' === $href ) {
            $picture = SourceDom::firstChildElement($anchor, 'picture');
            if ( $picture instanceof DOMElement ) {
                $image = SourceDom::firstChildElement($picture, 'img');
                return $image instanceof DOMElement ? $this->imageLowering->convertImage($image, null, $picture, $anchor) : null;
            }
            $image = SourceDom::firstChildElement($anchor, 'img');
            return $image instanceof DOMElement ? $this->imageLowering->convertImage($image, null, null, $anchor) : null;
        }
        if ( $this->runtimeIslands->isRuntimeDomTarget($anchor)
            || array() !== SourceDom::eventMetadata($anchor)
            || ( array() !== $this->sourceElementDescription->interactiveAttributes($anchor) && ! $this->isUnfocusableImageLink($anchor) )
            || SourceDom::hasRouteBearingDataAttributes($anchor)
        ) {
            return $this->imageLowering->responsiveMediaBlock($anchor);
        }
        $picture = SourceDom::firstChildElement($anchor, 'picture');
        $image = $picture instanceof DOMElement
            ? SourceDom::firstChildElement($picture, 'img')
            : SourceDom::firstChildElement($anchor, 'img');
        if ( $image instanceof DOMElement && SourceDom::hasRouteBearingDataAttributes($image) ) {
            return $this->imageLowering->responsiveMediaBlock($anchor);
        }
        if ( $picture instanceof DOMElement ) {
            return $image instanceof DOMElement ? $this->imageLowering->convertImage($image, null, $picture, $anchor) : null;
        }
        if ( ! $image instanceof DOMElement && 0 < $anchor->getElementsByTagName('img')->length ) {
            $host = SourceDom::elementElementChildren($anchor);
            if (1 === count($host) && ($customImage = SourceDom::imageOnlyCustomElement($host[0])) instanceof DOMElement) {
                // A single retained host does not need a separate link
                // editing surface. Let core/image own the destination while
                // the host continues to own its captured presentation box.
                $media = $this->customImageHosts->nativeImageIn($host[0], $customImage, $anchor);
                if (null !== $media) {
                    return $media;
                }
            }
            // Flatten a single image nested in inert presentation boxes just as
            // a directly linked image, while retaining the outer box's styling
            // on the replacement core/image figure.
            if ( 1 === $anchor->getElementsByTagName('img')->length ) {
                $carrier = null;
                foreach ( $anchor->childNodes as $child ) {
                    if ( $child instanceof DOMElement && SourceDom::imageOnlyCarrierElement($child) instanceof DOMElement ) {
                        $carrier = $child;
                        break;
                    }
                }
                if ( $carrier instanceof DOMElement ) {
                    $image = SourceDom::imageOnlyCarrierElement($carrier);
                    $safe = true;
                    for ( $node = $image?->parentNode; $node instanceof DOMElement && ! $node->isSameNode($anchor); $node = $node->parentNode ) {
                        if ( 'picture' === strtolower($node->tagName) ) {
                            if ( $this->sourceElementClassifier->hasPictureSourceSelection($node) ) {
                                $safe = false;
                                break;
                            }
                        }
                        $customHost = ! in_array(strtolower($node->tagName), array('div', 'span', 'picture'), true);
                        if ( $customHost && ( null === SourceDom::imageOnlyCustomElement($node)
                            || null === $this->customImageHosts->nativeImageIn($node, $image) ) ) {
                            $safe = false;
                            break;
                        }
                        if ( $this->runtimeIslands->isRuntimeDomTarget($node)
                            || array() !== SourceDom::eventMetadata($node)
                            || array() !== $this->sourceElementDescription->interactiveAttributes($node)
                            || SourceDom::hasRouteBearingDataAttributes($node) ) {
                            $safe = false;
                            break;
                        }
                    }
                    if ( $safe && $image instanceof DOMElement ) {
                        $host = $image->parentNode;
                        if ( $host instanceof DOMElement && 'picture' === strtolower($host->tagName) ) {
                            $host = $host->parentNode;
                        }
                        if ( $host instanceof DOMElement && null !== SourceDom::imageOnlyCustomElement($host) ) {
                            // A link without identity of its own scopes no
                            // author rule, so core/image owns its destination
                            // as it does for a link straight around the host.
                            if ( '' !== $href && '' === trim(SourceDom::attr($anchor, 'class') . SourceDom::attr($anchor, 'id')) ) {
                                $boxes = array();
                                for ( $node = $host->parentNode; $node instanceof DOMElement && ! $node->isSameNode($anchor); $node = $node->parentNode ) {
                                    array_unshift($boxes, $node);
                                }
                                $media = $this->customImageHosts->linkedNativeImageThroughBoxes($boxes, $host, $image, $anchor);
                                if ( null !== $media ) {
                                    return $media;
                                }
                            }
                            $media = $this->customImageHosts->nativeImageIn($host, $image);
                            if ( null !== $media ) {
                                // The custom-host block already retains the host and
                                // picture. Keep every outer presentation box as well,
                                // in source order, rather than flattening the chain.
                                $wrappers = array();
                                for ( $node = $host->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
                                    array_unshift($wrappers, $node);
                                    if ( $node->isSameNode($anchor) ) {
                                        break;
                                    }
                                }
                                return $this->layoutShells->blockForElements($wrappers, array($media), $anchor);
                            }
                        }
                        if ( '' !== $href && $this->linkIdentityScopesImageBox($anchor, $carrier) ) {
                            return $this->linkedSizedImageBoxBlock($anchor, $image, $carrier, $href);
                        }
                        return $this->imageLowering->convertImage($image, $carrier, null, $anchor);
                    }
                }
            }
            return $this->imageLowering->responsiveMediaBlock($anchor);
        }
        return $image instanceof DOMElement ? $this->imageLowering->convertImage($image, null, null, $anchor) : null;
    }

    /** @return array<string, mixed>|null */
    public function linkedResponsiveContentBlockFromAnchor(DOMElement $anchor): ?array
    {
        $attrs = (new LinkedResponsiveContentProjector(
            $this->styleResolver,
            $this->imageUrls->sourceUrl(...),
            $this->imageUrls->resolvedAssetUrl(...),
            fn (string $url): int => (int) ($this->imageLowering->assetMetadataImageAttributes($url)['id'] ?? 0),
            $this->runtimeIslands,
            fn (DOMElement $element): bool => array() !== SourceDom::eventMetadata($element),
            fn (DOMElement $element): bool => array() !== $this->sourceElementDescription->interactiveAttributes($element),
        ))->project($anchor);
        if ( null === $attrs ) {
            return null;
        }

        $generator = new LinkedResponsiveContentBlockGenerator();
        $this->session->requireGeneratedBlockRegistry()->register(LinkedResponsiveContentBlockGenerator::class, $generator->definition($this->session->requireGeneratedBlockRegistry()->namespace()));
        $markup = $generator->markup($attrs);

        return BlockFactory::leaf($this->session->requireGeneratedBlockRegistry()->blockName(LinkedResponsiveContentBlockGenerator::LOCAL_NAME), $generator->commentAttributes($attrs), $markup);
    }

    /**
     * A paragraph that only wraps one anchor mixing an image with text is not
     * RichText — RichText rejects images — but it is not an unsupported
     * fragment either. The container conversion path turns the same anchor
     * shape into a link-wrapper group: an image block plus text blocks with
     * the anchor propagated onto them. Offer the paragraph that same lowering
     * before its RichText gate rejects the image as a core/html island.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    public function mixedMediaLinkGroupFromParagraph(DOMElement $paragraph, array &$fallbacks): ?array
    {
        $anchor = null;
        foreach ( $paragraph->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( $anchor instanceof DOMElement || 'a' !== strtolower($child->tagName) ) {
                    return null;
                }
                $anchor = $child;
                continue;
            }
            if ( '' !== trim($child->textContent ?? '') ) {
                return null;
            }
        }

        if ( ! $anchor instanceof DOMElement
            || $this->imageLowering->isImageOnlyAnchor($anchor)
            || '' === trim($anchor->textContent ?? '')
            || 0 === $anchor->getElementsByTagName('img')->length
        ) {
            return null;
        }

        $linkedContent = $this->linkedResponsiveContentBlockFromAnchor($anchor);
        if ( null !== $linkedContent ) {
            if ( '' === trim(SourceDom::attr($paragraph, 'class')) && '' === trim(SourceDom::attr($paragraph, 'id')) && '' === trim(SourceDom::attr($paragraph, 'style')) ) {
                return $linkedContent;
            }

            return $this->blocks->createBlock('core/group', $this->styleResolver->presentationAttributes($paragraph), array( $linkedContent ), $paragraph);
        }

        $group = $this->convertLinkWrapperGroup($anchor, $fallbacks);
        if ( null === $group ) {
            return null;
        }

        // The paragraph is the box this group replaces. Its presentation leads
        // so source selectors addressing the paragraph keep a styled host; the
        // unwrapped anchor's own presentation fills the attributes it alone set.
        $attrs         = (array) ($group['attrs'] ?? array());
        $paragraphAttrs = $this->styleResolver->presentationAttributes($paragraph);
        if ( isset($attrs['style'], $paragraphAttrs['style']) && is_array($attrs['style']) && is_array($paragraphAttrs['style']) ) {
            $attrs['style'] = array_merge($attrs['style'], $paragraphAttrs['style']);
            unset($paragraphAttrs['style']);
        }
        $group['attrs'] = array_merge($attrs, $paragraphAttrs);

        return $group;
    }

    /**
     * Card thumbnails mark their link tabindex="-1" so keyboard users meet only
     * the title link to the same URL. core/image cannot store a link tabindex,
     * so an image-only link that opts out of focus lowers natively and drops it.
     * A link also hidden from assistive technology stays retained: lowering it
     * would expose a hidden duplicate link, not just add a tab stop.
     */
    private function isUnfocusableImageLink(DOMElement $anchor): bool
    {
        return 'a' === strtolower($anchor->tagName)
            && '-1' === trim(SourceDom::attr($anchor, 'tabindex'))
            && ! SourceDom::isAriaHidden($anchor)
            && 1 === $anchor->getElementsByTagName('img')->length;
    }

    /**
     * Whether a link with its own identity (class or id) wraps an image-only
     * box that sets its own size. Authored rules can then size that box
     * through the link (`.card .art{height}`), so it must keep sitting inside
     * the link rather than becoming the figure around it.
     */
    private function linkIdentityScopesImageBox(DOMElement $anchor, DOMElement $box): bool
    {
        if ( '' === trim(SourceDom::attr($anchor, 'class') . SourceDom::attr($anchor, 'id')) ) {
            return false;
        }
        $declarations = $this->styleResolver->presentationDeclarations($box);
        foreach ( array( 'width', 'height', 'max-width', 'max-height', 'min-width', 'min-height', 'aspect-ratio' ) as $property ) {
            $value = CssValueInspector::declared($declarations, $property);
            if ( '' !== $value && ! in_array($value, array( 'auto', 'none', 'initial', 'unset', 'inherit' ), true) ) {
                return true;
            }
        }

        return $this->linkSizesRatioBox($anchor, $box);
    }

    /**
     * Percentage padding (the `padding-bottom:75%` ratio box) resolves against
     * the containing block's width. A block-level link is that containing
     * block in the source; once the box becomes the figure around the link,
     * the link's parent is, and the ratio follows the wrong width. An inline
     * link never was the containing block, so folding it changes nothing.
     * Display is read at any viewport: a device copy may only state it in
     * its own media rule.
     */
    private function linkSizesRatioBox(DOMElement $anchor, DOMElement $box): bool
    {
        $displays = fn (DOMElement $element): array => array_map(
            CssValueInspector::comparable(...),
            $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'display' ))['display'] ?? array()
        );
        $parent = $anchor->parentNode;
        $blockLevel = array() !== array_diff($displays($anchor), array( 'inline', 'contents', 'none' ))
            || ( $parent instanceof DOMElement && array() !== preg_grep('/(?:^|-)(?:flex|grid)$/', $displays($parent)) );
        if ( ! $blockLevel ) {
            return false;
        }
        foreach ( $this->styleResolver->conditionalStyle()->authoredPresentationDeclarations($box) as $property => $value ) {
            if ( str_starts_with($property, 'padding') && str_contains($value, '%') ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lower `a > sized box > img` in source order: the anchor stays the outer
     * link (a layout-shell wrapper, as for flow-content anchors) around the
     * core/image whose figure is the sized box. Folding the link into the
     * image instead yields `figure.box > a > img`, inverting the ancestry
     * that descendant selectors written against the source rely on.
     *
     * @return array<string, mixed>|null
     */
    private function linkedSizedImageBoxBlock(DOMElement $anchor, DOMElement $image, DOMElement $box, string $href): ?array
    {
        // A ratio box keeps its own box, lowered as it would be without the
        // link, so its padding and the image it fills both stay authored.
        $fallbacks = array();
        $imageBlock = $this->linkSizesRatioBox($anchor, $box)
            ? $this->tree->element($box, $fallbacks, true)
            : $this->imageLowering->convertImage($image, $box);
        if ( null === $imageBlock ) {
            return null;
        }
        $anchor->setAttribute('href', $href);

        return $this->layoutShells->blockForElements(array( $anchor ), array( $imageBlock ), $anchor);
    }

    /**
     * @return array<string, string>
     */
    private function cardLinkAttributes(DOMElement $anchor): array
    {
        $href = LinkUrlSanitizer::sanitize(SourceDom::attr($anchor, 'href'));
        if ( '' === $href ) {
            return array();
        }

        return array_filter(array(
            'href'      => $href,
            'target'    => SourceDom::attr($anchor, 'target'),
            'rel'       => SourceDom::attr($anchor, 'rel'),
            'ariaLabel' => SourceDom::attr($anchor, 'aria-label'),
        ), static fn (string $value): bool => '' !== trim($value));
    }

    /**
     * Record a content-wrapping anchor whose link could not be preserved on any
     * native link-bearing inner block, because the resulting core/group exposes
     * no native link attribute of its own (#260). The link details (selector +
     * href) are captured for diagnostics so the navigation loss is detectable
     * and a downstream repair loop can act on it, rather than the link being
     * silently dropped.
     */
    private function recordDroppedLinkWrapper(DOMElement $anchor): void
    {
        $link = $this->cardLinkAttributes($anchor);
        if ( array() === $link ) {
            return;
        }

        $this->session->transformationEvidenceState()->recordDroppedLinkWrapper(array_merge(
            array(
                'kind'     => 'source link wrapper dropped / content no longer navigable',
                'tag'      => strtolower($anchor->tagName),
                'selector' => SourceDom::elementSelector($anchor),
            ),
            $link
        ));
    }

    /**
     * Heading-only links, editorial cards and headingless media cards can
     * expose their destination on native RichText. Media-led heading cards
     * need a separate visual region; direct-image listings keep their
     * specialized lowering paths.
     */
    private function isStretchedLinkCard(DOMElement $anchor): bool
    {
        if ( '' === LinkUrlSanitizer::sanitize(SourceDom::attr($anchor, 'href'))
            || ! $this->sourceElementClassifier->isFlowContentAnchor($anchor)
            || str_contains(strtolower(SourceDom::attr($anchor, 'style')), 'text-decoration') ) {
            return false;
        }
        for ( $parent = $anchor; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( in_array(strtolower($parent->tagName), array('header', 'nav', 'footer'), true)
                || $parent->hasAttribute('itemscope') || $parent->hasAttribute('itemtype') ) {
                return false;
            }
        }
        $hasHeading = false;
        foreach ( array('h1', 'h2', 'h3', 'h4', 'h5', 'h6') as $tag ) {
            $hasHeading = $hasHeading || 0 < $anchor->getElementsByTagName($tag)->length;
        }
        $hasImage = 0 < $anchor->getElementsByTagName('img')->length;
        foreach ( array('video', 'audio', 'time') as $tag ) {
            if ( 0 < $anchor->getElementsByTagName($tag)->length ) {
                return false;
            }
        }
        if ( $hasImage && $hasHeading ) {
            // A separate visual region distinguishes an editorial card from
            // direct-image listing/featured-image links. Those must retain
            // their source anchor for site-wide post and query recognition.
            foreach ( $anchor->getElementsByTagName('img') as $image ) {
                $visual = $image->parentNode;
                if ( $visual instanceof DOMElement && 'picture' === strtolower($visual->tagName) ) {
                    $visual = $visual->parentNode;
                }
                // Image-only frames and gallery figures belong to the visual
                // region. Captioned figures still carry content of their own.
                if ( $visual instanceof DOMElement && in_array(strtolower($visual->tagName), array('span', 'figure'), true)
                    && $this->wrapsOnlyMedia($visual) ) {
                    $visual = $visual->parentNode;
                }
                if ( ! $visual instanceof DOMElement || $visual === $anchor
                    || 'div' !== strtolower($visual->tagName) ) {
                    return false;
                }
                foreach ( array('h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p') as $tag ) {
                    if ( 0 < $visual->getElementsByTagName($tag)->length ) {
                        return false;
                    }
                }
            }
        }
        // Icon labels and headings drawn as SVG retain their source wrapper.
        foreach ( $anchor->getElementsByTagName('svg') as $svg ) {
            for ( $parent = $svg->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
                if ( $parent === $anchor || 1 === preg_match('/^h[1-6]$/', strtolower($parent->tagName)) ) {
                    return false;
                }
                if ( $parent->parentNode === $anchor ) {
                    break;
                }
            }
        }
        $hasSummary = false;
        foreach ( $anchor->getElementsByTagName('*') as $descendant ) {
            if ( $descendant->hasAttribute('role') && in_array(strtolower($descendant->getAttribute('role')), array('button', 'link', 'checkbox', 'textbox', 'combobox'), true) ) {
                return false;
            }
            if ( 'p' === strtolower($descendant->tagName)
                && ! str_contains(SourceDom::attr($descendant, 'class'), 'blocks-engine-synthetic-paragraph') ) {
                $hasSummary = true;
            }
        }
        if ( ! $hasSummary ) {
            // A single heading is already a complete link label. Leave other
            // summary-less shapes to their existing lowering paths.
            return $hasHeading && null !== SourceDom::onlyChildHeading($anchor);
        }
        foreach ( $anchor->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! in_array(strtolower($child->tagName), array('div', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'img', 'picture'), true)
                && ! ($hasHeading && $this->isTextCueSpan($child)) ) {
                return false;
            }
        }
        return $hasHeading || $hasImage
            || (null !== SourceDom::firstChildElement($anchor, 'div')
                && null !== SourceDom::firstChildElement($anchor, 'p'));
    }

    /**
     * Whether a card child is a text-only phrasing cue (a trailing "→" or
     * "View" label). It lowers to a non-interactive paragraph beside the
     * card's heading, which still owns the single destination.
     */
    private function isTextCueSpan(DOMElement $child): bool
    {
        return 'span' === strtolower($child->tagName)
            && 0 === $child->childElementCount
            && ! $child->hasAttribute('role')
            && '' !== trim($child->textContent);
    }

    /**
     * Whether a visual frame contains nothing but one image or picture.
     */
    private function wrapsOnlyMedia(DOMElement $frame): bool
    {
        $media = null;
        foreach ( $frame->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( null !== $media || ! in_array(strtolower($child->tagName), array('img', 'picture'), true) ) {
                    return false;
                }
                $media = $child;
            } elseif ( '' !== trim($child->textContent) ) {
                return false;
            }
        }

        return null !== $media;
    }

    /**
     * Preserve a flow-content link as a stretched native card, or a layout shell around editable
     * inner blocks. Bare divs keep their line-box boundaries rather than being
     * coalesced across media. Phrasing-only buttons are handled upstream.
     * Media-only wrappers retain native image-link/lightbox handling; if no
     * inner block can carry that link, emit the existing structured finding.
     *
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null
     */
    public function convertLinkWrapperGroup(DOMElement $anchor, array &$fallbacks): ?array
    {
        $eligible = WrapperDecision::linkWrapper($anchor, fn (): bool => $this->isStretchedLinkCard($anchor))->isFold();
        $preserveContainers = ! $eligible;
        $children = $this->tree->children($anchor, $fallbacks, true, $preserveContainers && $this->sourceElementClassifier->isFlowContentAnchor($anchor));
        if ( array() === $children && $this->sourceElementClassifier->isFlowContentAnchor($anchor) ) {
            $children = $this->tree->children($anchor, $fallbacks, true, true);
        }
        if ( array() === $children ) {
            return null;
        }

        $linkAttrs = $this->linkWrapperPropagator->linkPropagationAttributes($anchor);
        // A gallery thumbnail wraps its image, and often a caption overlay, in
        // a lightbox trigger. That link is the viewer, not a destination, so
        // core's native lightbox replaces it rather than propagating an href
        // that would navigate away from the page.
        if ( $this->imageLowering->imageLinkOpensNativeLightbox($anchor) && $this->imageLowering->enableNativeLightboxOnImages($children) ) {
            return $this->blocks->createBlock('core/group', $this->styleResolver->presentationAttributes($anchor), $children, $anchor);
        }
        // Native cards use one RichText destination and a stretched hitbox.
        // Retain the exact wrapper when another control needs its own hitbox,
        // or when there is no editable text that can own the destination.
        $stretched = false;
        if ( $this->sourceElementClassifier->isFlowContentAnchor($anchor) ) {
            $stretched = $eligible && array() !== $linkAttrs
                && $this->linkWrapperPropagator->propagateStretchedLink($children, $linkAttrs);
        }
        if ( $this->sourceElementClassifier->isFlowContentAnchor($anchor) && ! $stretched ) {
            if ( ! $preserveContainers ) {
                $children = $this->tree->children($anchor, $fallbacks, true, true);
            }
            $href = LinkUrlSanitizer::sanitize(SourceDom::attr($anchor, 'href'));
            if ( '' === $href ) {
                $anchor->removeAttribute('href');
            } else {
                $anchor->setAttribute('href', $href);
            }
            return $this->layoutShells->blockForElements(array($anchor), $children, $anchor);
        }
        $propagation = WrapperDecision::linkWrapperPropagation(
            $stretched,
            array() !== $linkAttrs,
            function () use (&$children, $linkAttrs): bool {
                return $this->linkWrapperPropagator->propagateLinkWrapper($children, $linkAttrs);
            }
        );
        if ( 'link_wrapper_dropped' === $propagation?->reason ) {
            $this->recordDroppedLinkWrapper($anchor);
        }
        // The link now lives on the children, so the group is the anchor's box.
        // An author rule that selects the anchor (a card link laid out as a
        // flex column) must follow it onto the group via a semantic marker.
        $attrs = $this->styleResolver->presentationAttributes($anchor);
        if ( $stretched ) {
            $id = SourceDom::safeAnchor(SourceDom::attr($anchor, 'id'));
            if ( '' !== $id ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), EngineMarker::editorAnchorClass($id));
            }
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), LinkWrapperPropagator::STRETCHED_LINK_GROUP_CLASS);
        }
        $path = $anchor->getNodePath() ?? '';
        $projections = $this->session->authorSelectorProjectionState();
        if ( '' !== $path && $projections->isControlPath($path) ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), ...$projections->semanticCarrierClasses($projections->ensureSemanticMarker($path), $path));
        }

        return $this->blocks->createBlock('core/group', $attrs, $children, $anchor);
    }
}
