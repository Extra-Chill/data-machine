<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LinkedResponsiveContentBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EmptyElementFootprint;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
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
    public const IMAGE_LABEL_LINK_CARRIER_CLASS = 'blocks-engine-image-label-link-carrier';

    /** Properties with which a link draws a frame of its own around its content. */
    private const LINK_FRAME_PROPERTIES = array(
        'background', 'background-color', 'background-image',
        'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'box-shadow', 'outline', 'transform', 'rotate', 'scale', 'translate', 'filter',
    );

    /** What an image does to its own picture and core/image's figure would do to the link in it. */
    private const IMAGE_CLIP_PROPERTIES = array( 'overflow', 'overflow-x', 'overflow-y', 'clip-path', 'mask', 'mask-image', '-webkit-mask', '-webkit-mask-image' );

    private const NO_CLIP_VALUES = array( '', 'none', 'visible', 'initial', 'unset', 'revert' );

    /** Declarations an image mat may make: its fit around the image, its clip and its paint. */
    private const IMAGE_MAT_PROPERTIES = array(
        'display', 'width', 'aspect-ratio', 'position', 'box-sizing',
        'overflow', 'overflow-x', 'overflow-y',
        'place-items', 'align-items', 'justify-items', 'place-content', 'align-content', 'justify-content',
        'border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius',
        'background', 'background-color', 'background-image', 'background-position', 'background-size',
        'background-repeat', 'background-origin', 'background-clip', 'background-attachment', 'background-blend-mode',
    );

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
        private readonly CustomImageHostLowering $customImageHosts,
        /** @var \Closure(DOMElement, array<string, mixed>, list<string>): (array<string, mixed>|null) */
        private readonly \Closure $foldedLinkWrapper,
        private readonly EmptyVisualRetention $emptyVisualRetention,
        private readonly EmptyElementFootprint $emptyElementFootprint,
        private readonly RichTextMaterialization $richText
    ) {
    }

    public function imageBlockFromAnchor(DOMElement $anchor): ?array
    {
        $href = LinkUrlSanitizer::sanitize(SourceDom::attr($anchor, 'href'));
        if ( ! $this->imageLowering->isImageOnlyAnchor($anchor) ) {
            return null;
        }
        if ( '' === $href ) {
            $overlaid = $this->overlaidImageGroup($anchor);
            if ( null !== $overlaid ) {
                return $overlaid;
            }
            $picture = SourceDom::firstChildElement($anchor, 'picture');
            if ( $picture instanceof DOMElement ) {
                $image = SourceDom::firstChildElement($picture, 'img');
                return $image instanceof DOMElement ? $this->imageLowering->convertImage($image, null, $picture, $anchor) : null;
            }
            $image = SourceDom::firstChildElement($anchor, 'img');
            $media = $image instanceof DOMElement ? $this->imageLowering->convertImage($image, null, null, $anchor) : null;
            if ( null === $media || ! $this->linkSizesRatioBox($anchor, $anchor) ) {
                return $media;
            }
            // An unlinked anchor whose own padding gives the image its height
            // is a plain box: without it the image's line box sets the height.
            $attrs = $this->styleResolver->presentationAttributes($anchor);
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), implode(' ', $this->linkBoxCarrierClasses($anchor)));
            return $this->blocks->createBlock('core/group', $attrs, array( $media ), $anchor);
        }
        if ( $this->runtimeIslands->isRuntimeDomTarget($anchor)
            || array() !== SourceDom::eventMetadata($anchor)
            || ( array() !== $this->sourceElementDescription->interactiveAttributes($anchor) && ! $this->isUnfocusableImageLink($anchor) )
            || SourceDom::hasRouteBearingDataAttributes($anchor)
        ) {
            return $this->imageLowering->responsiveMediaBlock($anchor);
        }
        $overlaid = $this->overlaidImageGroup($anchor);
        if ( null !== $overlaid ) {
            return $overlaid;
        }
        $picture = SourceDom::firstChildElement($anchor, 'picture');
        $image = $picture instanceof DOMElement
            ? SourceDom::firstChildElement($picture, 'img')
            : SourceDom::firstChildElement($anchor, 'img');
        if ( $image instanceof DOMElement && SourceDom::hasRouteBearingDataAttributes($image) ) {
            return $this->imageLowering->responsiveMediaBlock($anchor);
        }
        $framed = $image instanceof DOMElement ? $this->framedClippedImageGroup($anchor, $image) : null;
        if ( null !== $framed ) {
            return $framed;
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
                            $boxes = array();
                            for ( $node = $host->parentNode; $node instanceof DOMElement && ! $node->isSameNode($anchor); $node = $node->parentNode ) {
                                array_unshift($boxes, $node);
                            }
                            // A link that lays nothing out and scopes no author
                            // rule leaves its destination to core/image, as it
                            // does for a link straight around the host.
                            // A link that is a box of its own keeps that box as
                            // a group around the linked image.
                            if ( '' !== $href ) {
                                $media = $this->linkPresentsContents($anchor, array( ...$boxes, $host, $image ))
                                    ? $this->boxedLinkedHostImageBlock($anchor, $boxes, $host, $image)
                                    : $this->customImageHosts->nativeImageThroughBoxes($boxes, $host, $image, $anchor);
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
                        // A framed mat keeps its source ancestry (`figure.frame
                        // > a.mat > img`), so rules that size it through the
                        // link still select it.
                        $framesBox = '' !== $href && $this->linkFramesImageBox($anchor);
                        $matted = $framesBox ? $this->framedImageMatBlock($anchor, $image, $carrier) : null;
                        if ( null !== $matted ) {
                            return $matted;
                        }
                        if ( '' !== $href && $this->linkIdentityScopesImageBox($anchor, $carrier) ) {
                            return $this->linkedSizedImageBoxBlock($anchor, $image, $carrier, $href);
                        }
                        if ( $framesBox ) {
                            return $this->framedLinkedImageBoxBlock($anchor, $image, $carrier)
                                ?? $this->linkedSizedImageBoxBlock($anchor, $image, $carrier, $href);
                        }
                        return $this->imageLowering->convertImage($image, $carrier, null, $anchor);
                    }
                }
            }
            return $this->imageLowering->responsiveMediaBlock($anchor);
        }
        return $image instanceof DOMElement ? $this->imageLowering->convertImage($image, null, null, $anchor) : null;
    }

    /**
     * core/image has no place for a box drawn over it, such as the play button
     * of a video thumbnail. The link's own box becomes a group around the
     * linked image and that overlay.
     *
     * @return array<string, mixed>|null
     */
    private function overlaidImageGroup(DOMElement $anchor): ?array
    {
        $image = $anchor->getElementsByTagName('img')->item(0);
        if ( ! $image instanceof DOMElement || ! $this->hasPaintedOverlay($anchor) ) {
            return null;
        }
        $fallbacks = array();

        return $this->convertLinkWrapperGroup($anchor, $fallbacks, $image);
    }

    /**
     * core/image puts its link inside the figure that takes the image's
     * classes. What an image does to its own picture (a clip, a mask) would
     * then also cut the border and shadow of the link around it. Such a link
     * keeps its box as a group around the linked image.
     *
     * @return array<string, mixed>|null
     */
    private function framedClippedImageGroup(DOMElement $anchor, DOMElement $image): ?array
    {
        $clips = array_filter(
            $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($image, self::IMAGE_CLIP_PROPERTIES),
            static fn (array $values): bool => array() !== array_filter($values, static fn (string $value): bool => ! in_array(CssValueInspector::comparable($value), self::NO_CLIP_VALUES, true))
        );
        if ( array() === $clips || ! $this->isBlockLevelLink($anchor) || ! $this->linkFramesImageBox($anchor) ) {
            return null;
        }
        $fallbacks = array();

        return $this->convertLinkWrapperGroup($anchor, $fallbacks, $image);
    }

    /** Whether an image link also holds an empty element the author's styles draw at rest. */
    public function hasPaintedOverlay(DOMElement $anchor): bool
    {
        foreach ( SourceDom::elementElementChildren($anchor) as $child ) {
            if ( '' === trim($child->textContent)
                && ! in_array(strtolower($child->tagName), array( 'img', 'picture', 'svg' ), true)
                && 0 === $child->getElementsByTagName('img')->length
                && $this->emptyVisualRetention->shouldPreserveEmptyVisualElement($child)
                && $this->emptyElementFootprint->subtreeIsDrawnByStyles($child)
                && ! $this->isTransparentAtRest($child) ) {
                return true;
            }
        }

        return false;
    }

    private function isTransparentAtRest(DOMElement $element): bool
    {
        $opacity = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'opacity' ))['opacity'] ?? array();

        return array() !== $opacity && array() === array_filter($opacity, CssValueInspector::isNonZero(...));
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
        // A plain image and span are admissible in Paragraph RichText. Keep
        // the single anchor; its image and label must not become separate links.
        if ( array() === array_diff_key($attrs, array_flip(array( 'href', 'src', 'alt', 'width', 'height', 'label' ))) ) {
            $label = $anchor->getElementsByTagName('span')->item(0);
            if ( $label instanceof DOMElement ) {
                $attrs['label'] = $this->richText->markupWithOwnedTextColors($label, false);
                return $this->blocks->createBlock('core/paragraph', array(
                    'className' => self::IMAGE_LABEL_LINK_CARRIER_CLASS,
                    'content' => $generator->markup($attrs),
                ));
            }
        }

        $this->session->requireGeneratedBlockRegistry()->register(LinkedResponsiveContentBlockGenerator::class, $generator->definition($this->session->requireGeneratedBlockRegistry()->namespace()));

        return BlockFactory::leaf($this->session->requireGeneratedBlockRegistry()->blockName(LinkedResponsiveContentBlockGenerator::LOCAL_NAME), $generator->commentAttributes($attrs), $generator->markup($attrs));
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
     * box that an authored rule sizes through its ancestry (`.card .art{height}`).
     * The box must then keep sitting inside the link rather than becoming the
     * figure around it, where that rule no longer matches. A rule that reads
     * only the box (`.mat{width:100%}`) still matches the figure.
     */
    private function linkIdentityScopesImageBox(DOMElement $anchor, DOMElement $box): bool
    {
        if ( '' === trim(SourceDom::attr($anchor, 'class') . SourceDom::attr($anchor, 'id')) ) {
            return false;
        }
        $rules = $this->session->sourceStyleResolutionState();
        foreach ( $rules->matchingRules($box, 'static-conditional') as $rule ) {
            if ( CssSelectorMatcher::dependsOnlyOnSubject($rules->parsedSelector((string) ($rule['selector'] ?? ''))) ) {
                continue;
            }
            foreach ( array( 'width', 'height', 'max-width', 'max-height', 'min-width', 'min-height', 'aspect-ratio' ) as $property ) {
                $value = CssValueInspector::comparable((string) ($rule['declarations'][$property] ?? ''));
                if ( '' !== $value && ! in_array($value, array( 'auto', 'none', 'initial', 'unset', 'inherit' ), true) ) {
                    return true;
                }
            }
        }

        return $this->linkSizesRatioBox($anchor, $box);
    }

    /**
     * Whether a link with its own identity (class or id) presents the elements
     * inside it: author declarations that lay out or paint its own box, or a
     * rule that reaches one of them through that identity.
     *
     * @param list<DOMElement> $contents
     */
    private function linkPresentsContents(DOMElement $anchor, array $contents): bool
    {
        $identity = SourceDom::classNames($anchor);
        if ( '' !== SourceDom::attr($anchor, 'id') ) {
            $identity[] = SourceDom::attr($anchor, 'id');
        }
        if ( array() === $identity ) {
            return false;
        }
        if ( $this->linkFramesImageBox($anchor) ) {
            return true;
        }
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($anchor, null);
        foreach ( array_diff_key($declared, array_flip(self::LINK_FRAME_PROPERTIES), array( 'cursor' => true )) as $property => $values ) {
            foreach ( $values as $value ) {
                $neutral = str_starts_with($property, 'margin') ? ! CssValueInspector::isNonZero($value)
                    : in_array(CssValueInspector::comparable($value), array( 'inline', 'baseline' ), true);
                if ( ! $neutral
                    && $this->sourceElementClassifier->isNonNeutralVisualTopologyDeclaration($property, $value) ) {
                    return true;
                }
            }
        }
        $scoped = '/[.#](?:' . implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $identity)) . ')(?![\\w-])/';
        foreach ( $contents as $element ) {
            foreach ( $this->session->sourceStyleResolutionState()->matchingRules($element, 'static-conditional') as $rule ) {
                if ( 1 === preg_match($scoped, (string) ($rule['selector'] ?? '')) ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the link draws a frame of its own around the image box: paint,
     * a border, padding or a transform. Folding the link into core/image as
     * `figure.box > a > img` would draw that frame inside the box it frames
     * (and clip it there). The image-link swap only neutralizes the moved
     * link's display, position and size.
     */
    private function linkFramesImageBox(DOMElement $anchor): bool
    {
        $declared = $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($anchor, self::LINK_FRAME_PROPERTIES);
        foreach ( $declared as $property => $values ) {
            foreach ( $values as $value ) {
                $frames = match ( true ) {
                    str_starts_with($property, 'background') => CssValueInspector::backgroundPaints($value),
                    str_starts_with($property, 'border'), 'outline' === $property => $this->sourceElementClassifier->isVisibleEmptyVisualBorder($value),
                    str_starts_with($property, 'padding') => CssValueInspector::isNonZero($value),
                    default => $this->sourceElementClassifier->isNonNeutralVisualTopologyDeclaration($property, $value),
                };
                if ( $frames ) {
                    return true;
                }
            }
        }

        return false;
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
        if ( ! $this->isBlockLevelLink($anchor) ) {
            return false;
        }
        foreach ( $this->styleResolver->conditionalStyle()->authoredPresentationDeclarations($box) as $property => $value ) {
            if ( str_starts_with($property, 'padding') && str_contains($value, '%') ) {
                return true;
            }
        }

        return false;
    }

    /** Whether the link is laid out as a block at any viewport, by its own display or as a flex or grid item. */
    private function isBlockLevelLink(DOMElement $anchor): bool
    {
        $displays = fn (DOMElement $element): array => array_map(
            CssValueInspector::comparable(...),
            $this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array( 'display' ))['display'] ?? array()
        );
        $parent = $anchor->parentNode;
        return array() !== array_diff($displays($anchor), array( 'inline', 'contents', 'none' ))
            || ( $parent instanceof DOMElement && array() !== preg_grep('/(?:^|-)(?:flex|grid)$/', $displays($parent)) );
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
     * Lower `a.frame > mat > img` as one core/image, `figure.frame > a.mat >
     * img`: the figure is the link's frame, and the link moves inside it to be
     * the mat's box, with the mat's classes. All three source boxes survive,
     * so the mat clips and paints where it did and rules keyed on the frame or
     * the mat (`.frame .mat img`) still select the image. Null when the box is
     * not such a mat.
     *
     * @return array<string, mixed>|null
     */
    private function framedImageMatBlock(DOMElement $anchor, DOMElement $image, DOMElement $box): ?array
    {
        if ( ! $this->isImageMat($image, $box) ) {
            return null;
        }
        $markers = $this->linkBoxCarrierClasses($anchor);
        $markers[] = $this->styleResolver->imageBox()->imageMatLinkClassName($box, $anchor, self::IMAGE_MAT_PROPERTIES);
        $children = array( $this->imageLowering->convertImage($image, $anchor, null, null, false, $markers, true) );
        $matLink = $this->imageLinkPropagationAttributes($anchor, $image) + array( 'linkClass' => SourceDom::mergeClassNames(
            SourceDom::attr($box, 'class'),
            ...$this->session->authorSelectorProjectionState()->sourceProjectionMarkersForPath($box->getNodePath() ?? '')
        ) );

        return null !== $children[0] && $this->linkWrapperPropagator->propagateLinkWrapper($children, $matLink) ? $children[0] : null;
    }

    /**
     * Lower `a.frame > box > img` with the link's frame kept outside a box
     * that is more than a mat: a core/group around the core/image whose figure
     * is the image box, with the link on the image.
     *
     * @return array<string, mixed>|null
     */
    private function framedLinkedImageBoxBlock(DOMElement $anchor, DOMElement $image, DOMElement $box): ?array
    {
        return $this->linkBoxGroup($anchor, $image, $this->imageLowering->convertImage($image, $box));
    }

    /**
     * Lower `a.link > box... > host > img` where the link is laid out as a
     * block, as {@see framedLinkedImageBoxBlock()} does without a host: a
     * core/group is the link's box, the boxes and the host stay groups inside
     * it, and core/image carries the destination.
     *
     * @param list<DOMElement> $boxes Outermost first.
     * @return array<string, mixed>|null
     */
    private function boxedLinkedHostImageBlock(DOMElement $anchor, array $boxes, DOMElement $host, DOMElement $image): ?array
    {
        if ( ! $this->isBlockLevelLink($anchor) ) {
            return null;
        }

        return $this->linkBoxGroup($anchor, $image, $this->customImageHosts->nativeImageThroughBoxes($boxes, $host, $image));
    }

    /**
     * The link's box as a core/group around its image, which takes the link.
     *
     * @param array<string, mixed>|null $media
     * @return array<string, mixed>|null
     */
    private function linkBoxGroup(DOMElement $anchor, DOMElement $image, ?array $media): ?array
    {
        $children = array( $media );
        if ( null === $media || ! $this->linkWrapperPropagator->propagateLinkWrapper($children, $this->imageLinkPropagationAttributes($anchor, $image)) ) {
            return null;
        }

        $attrs = $this->styleResolver->presentationAttributes($anchor);
        $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), ...$this->linkBoxCarrierClasses($anchor));

        return $this->blocks->createBlock('core/group', $attrs, $children, $anchor);
    }

    /**
     * Attributes that move the link onto its image. The image is then the
     * link's whole content, so an unnamed image takes the link's name.
     *
     * @return array<string, string>
     */
    private function imageLinkPropagationAttributes(DOMElement $anchor, DOMElement $image): array
    {
        return array( 'imageAlt' => $this->imageLowering->imageLinkAccessibleName($anchor, $image) ) + $this->linkWrapperPropagator->linkPropagationAttributes($anchor);
    }

    /**
     * Whether the box only mats the image: a block-level box whose only
     * content is an image filling it exactly. The image is 100% of its width,
     * and either the box's height is the image's (no ratio of its own, or the
     * same ratio the image keeps) or the box's one ratio sets the height the
     * image fills. Its declarations are limited to that fit, its alignment,
     * clip, corners and paint, plus transition timing (nothing ever changes on
     * the mat for it to animate).
     */
    private function isImageMat(DOMElement $image, DOMElement $box): bool
    {
        if ( ! $image->parentNode?->isSameNode($box) || ! $box->parentNode instanceof DOMElement ) {
            return false;
        }
        foreach ( array( $box, $box->parentNode ) as $parent ) {
            foreach ( $parent->childNodes as $child ) {
                if ( ( $child instanceof DOMElement && ! $child->isSameNode($image) && ! $child->isSameNode($box) )
                    || ( $child instanceof \DOMText && '' !== trim($child->textContent) ) ) {
                    return false;
                }
            }
        }
        $conditional = $this->styleResolver->conditionalStyle();
        $boxDeclared = $conditional->authorDeclaredValuesAtAnyViewport($box, null);
        $imageDeclared = $conditional->authorDeclaredValuesAtAnyViewport($image, null);
        // The values that win, at rest and under each condition.
        $values = static function (DOMElement $element, string $property) use ($conditional): array {
            $winners = array_filter(array_column($conditional->authoredControlPresentation($element, array( $property )), $property));

            return array_values(array_unique(array_map(
                static fn (string $value): string => str_replace(' ', '', CssValueInspector::withoutImportant(CssValueInspector::comparable($value))),
                $winners
            )));
        };
        $within = static fn (DOMElement $element, string $property, array $allowed): bool => array() === array_diff($values($element, $property), $allowed);

        $ratio = array_values(array_diff($values($box, 'aspect-ratio'), array( 'auto' )));
        $imageRatio = array_values(array_diff($values($image, 'aspect-ratio'), array( 'auto' )));
        $display = $values($box, 'display');
        $blockified = array() !== $display && array() === array_diff($display, array( 'grid', 'flex' ));
        $fillsHeight = array( '100%' ) === $values($image, 'height')
            ? 1 === count($ratio) && $ratio === $values($box, 'aspect-ratio') && array() === $imageRatio
            : $within($image, 'height', array( 'auto' )) && count($ratio) <= 1 && $ratio === $imageRatio;
        if ( ! $fillsHeight
            || ( array() === $display && 'div' !== strtolower($box->tagName) )
            || ! $within($box, 'display', array( 'block', 'flow-root', 'grid', 'flex' ))
            || ( ! $blockified && array( 'block' ) !== $values($image, 'display') )
            || ! $within($box, 'width', array( 'auto', '100%' ))
            || ! $within($box, 'position', array( 'static', 'relative' ))
            || array( '100%' ) !== $values($image, 'width')
            || ! $within($image, 'position', array( 'static', 'relative' )) ) {
            return false;
        }
        foreach ( array_keys($imageDeclared) as $property ) {
            if ( str_starts_with($property, 'margin') && ! $within($image, $property, array( '0', '0px', '0auto', 'auto' )) ) {
                return false;
            }
        }
        foreach ( $boxDeclared as $property => $declared ) {
            // A file the mat paints is addressed from its own stylesheet, so
            // that declaration cannot be restated in another one.
            if ( ( ! str_starts_with($property, '--') && ! str_starts_with($property, 'transition')
                && ! in_array($property, self::IMAGE_MAT_PROPERTIES, true) )
                || ( str_starts_with($property, 'background') && str_contains(strtolower(implode(' ', $declared)), 'url(') ) ) {
                return false;
            }
        }

        return array() === $this->session->sourceStyleResolutionState()->matchingRules($box, 'state-families');
    }

    /**
     * The link now lives on the group's children, so the group is the
     * anchor's box. An author rule that selects the anchor (a card link laid
     * out as a flex column) must follow it onto the group via a semantic marker.
     *
     * @return list<string>
     */
    private function linkBoxCarrierClasses(DOMElement $anchor): array
    {
        $path = $anchor->getNodePath() ?? '';
        $projections = $this->session->authorSelectorProjectionState();
        if ( '' === $path || ! $projections->isControlPath($path) ) {
            return array();
        }

        return $projections->semanticCarrierClasses($projections->ensureSemanticMarker($path), $path);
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
     * need a visual region separate from the text carrying the destination.
     */
    private function isStretchedLinkCard(DOMElement $anchor, ?DOMElement &$mediaTitle): bool
    {
        if ( '' === LinkUrlSanitizer::sanitize(SourceDom::attr($anchor, 'href'))
            || ! $this->sourceElementClassifier->isFlowContentAnchor($anchor)
            || $this->declaresInlineTextDecoration($anchor)
            // Per-post media painted on the link box itself is projected by
            // listing recognition from the retained wrapper.
            || '' !== CssValueInspector::declared(SourceDeclarations::inline($anchor), 'background-image') ) {
            return false;
        }
        // Microdata cards keep their source anchor for commerce and listing
        // recognition, but a heading-only link is just the item's title link
        // (a Blogger post title), which a native heading link preserves.
        $headingOnly = $this->wrapsOnlyHeading($anchor);
        for ( $parent = $anchor; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( in_array(strtolower($parent->tagName), array('header', 'nav', 'footer'), true)
                || ( ! $headingOnly && ( $parent->hasAttribute('itemscope') || $parent->hasAttribute('itemtype') ) ) ) {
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
            // Media must sit in its own visual region, apart from the text
            // that carries the destination. A direct-child image is its own
            // region; a wrapper that also holds text is not.
            foreach ( $anchor->getElementsByTagName('img') as $image ) {
                if ( $image->parentNode === $anchor ) {
                    continue;
                }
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
        if ( $hasImage && ! $hasHeading ) {
            $mediaTitle = $this->mediaCardTitle($anchor);
        }
        $hasSummary = null !== $mediaTitle;
        foreach ( $anchor->getElementsByTagName('*') as $descendant ) {
            // A control role names a separate hitbox only on an element the
            // keyboard can reach. Without tabindex it is a label inside the
            // card link (a "Continue Reading" span), which the link owns.
            if ( ( $descendant->hasAttribute('tabindex') || $descendant->hasAttribute('contenteditable') )
                && in_array(strtolower($descendant->getAttribute('role')), array('button', 'link', 'checkbox', 'textbox', 'combobox'), true) ) {
                return false;
            }
            // A layer stacked above the card would cover the stretched hitbox.
            if ( $this->stacksAboveCard($descendant) ) {
                return false;
            }
            if ( 'p' === strtolower($descendant->tagName)
                && ! str_contains(SourceDom::attr($descendant, 'class'), 'blocks-engine-synthetic-paragraph') ) {
                $hasSummary = true;
            }
            // Beside a heading, a text-only div is the card's summary line,
            // its text plain or in inline elements (a price and its label).
            if ( $hasHeading && 'div' === strtolower($descendant->tagName) && $this->holdsOnlyInlineText($descendant) ) {
                $hasSummary = true;
            }
        }
        if ( ! $hasSummary ) {
            // A heading is a complete label, with or without an adjacent
            // image. The stretched hitbox covers both without a second link.
            return $headingOnly || $this->wrapsImageAndHeading($anchor);
        }
        foreach ( $anchor->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! in_array(strtolower($child->tagName), array('div', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'img', 'picture'), true)
                && ! ($hasHeading && $this->isTextCueSpan($child)) ) {
                return false;
            }
        }
        return $hasHeading || $hasImage
            || (null !== SourceDom::firstChildElement($anchor, 'div')
                && null !== SourceDom::firstChildElement($anchor, 'p'))
            || $this->wrapsSingleLabel($anchor)
            || $this->labelsNestedDetails($anchor);
    }

    /**
     * A media card can put its title and excerpt in sibling plain-text divs
     * instead of using a heading and paragraph. Use the first of that pair,
     * not an earlier metadata row with dates, badges or reading time.
     */
    private function mediaCardTitle(DOMElement $anchor): ?DOMElement
    {
        $regions = SourceDom::elementElementChildren($anchor);
        if ( count($regions) < 2 || 'div' !== $regions[0]->tagName || 'div' !== $regions[1]->tagName
            || SourceDom::isAriaHidden($anchor) || $anchor->hasAttribute('aria-label') || $anchor->hasAttribute('aria-labelledby')
            || $anchor->hasAttribute('aria-current') || $anchor->hasAttribute('role')
            || array() !== $this->sourceElementDescription->interactiveAttributes($anchor)
            || $this->runtimeIslands->isRuntimeDomTarget($anchor) || SourceDom::hasRouteBearingDataAttributes($anchor) ) {
            return null;
        }
        $visual = $regions[0];
        if ( '' !== trim($visual->textContent) || 1 !== $visual->getElementsByTagName('img')->length ) {
            return null;
        }
        foreach ( $regions[1]->getElementsByTagName('div') as $box ) {
            $lines = SourceDom::elementElementChildren($box);
            if ( 2 !== count($lines) || SourceDom::hasDirectText($box) ) {
                continue;
            }
            foreach ( $lines as $line ) {
                if ( 'div' !== $line->tagName || 0 !== $line->childElementCount || '' === trim($line->textContent) ) {
                    continue 2;
                }
            }
            // The link overlay must be positioned against the card, not a
            // nearer positioned or transformed text box.
            for ( $node = $lines[0]; $node instanceof DOMElement && $node !== $anchor; $node = $node->parentNode ) {
                $placed = $this->authoredValues($node, array('position', 'transform', 'filter', 'perspective', 'contain'));
                if ( SourceDom::isAriaHidden($node) || $this->styleResolver->hiddenState()->isVisuallyHiddenAtRest($node)
                    || array() !== array_diff($placed['position'] ?? array(), array('static'))
                    || array() !== array_diff(array_merge(...array_values(array_diff_key($placed, array('position' => true)))), array('none')) ) {
                    continue 2;
                }
            }
            return $lines[0];
        }

        return null;
    }

    /**
     * Whether a headingless text card opens with a label paragraph and goes on
     * with details of its own (a product's name, then its price), all inside
     * plain div boxes. The label names the destination, as a heading would.
     * The hitbox of the link on it covers the card only when no box between
     * them is a containing block, and nothing positioned lies over it. Only
     * the label stays a link, so the browser's own link colour and underline
     * must not be what paints the details.
     */
    private function labelsNestedDetails(DOMElement $anchor): bool
    {
        $label = null;
        foreach ( $anchor->getElementsByTagName('p') as $paragraph ) {
            if ( '' !== trim($paragraph->textContent) ) {
                $label = $paragraph;
                break;
            }
        }
        if ( null === $label || $anchor->hasAttribute('aria-current')
            || str_contains(SourceDom::attr($label, 'class'), 'blocks-engine-synthetic-paragraph') ) {
            return false;
        }
        $text = trim($anchor->textContent);
        $name = trim($label->textContent);
        if ( $text === $name || ! str_starts_with($text, $name) ) {
            return false;
        }
        for ( $box = $label->parentNode; $box !== $anchor; $box = $box->parentNode ) {
            if ( ! $box instanceof DOMElement || 'div' !== strtolower($box->tagName) ) {
                return false;
            }
        }
        $decorations = array_merge(...array_values($this->authoredValues($anchor, array('text-decoration', 'text-decoration-line'))));
        if ( array() === $decorations || array() !== array_diff($decorations, array('none')) ) {
            return false;
        }
        $hidden = $this->styleResolver->hiddenState();
        $colored = array() !== $this->authoredValues($anchor, array('color'));
        foreach ( SourceDom::descendantElements($anchor) as $descendant ) {
            // A screen-reader label is taken out of flow, but covers nothing.
            if ( $hidden->isVisuallyHiddenAtRest($descendant) ) {
                continue;
            }
            if ( ! $colored && SourceDom::hasDirectText($descendant) ) {
                for ( $box = $descendant; $box !== $anchor && array() === $this->authoredValues($box, array('color')); $box = $box->parentNode );
                if ( $box === $anchor ) {
                    return false;
                }
            }
            $placed = $this->authoredValues($descendant, array('position', 'transform'));
            if ( array() !== array_diff($placed['position'] ?? array(), array('static')) || array() !== array_diff($placed['transform'] ?? array(), array('none')) ) {
                return false;
            }
        }

        return true;
    }

    private function holdsOnlyInlineText(DOMElement $element): bool
    {
        foreach ( SourceDom::descendantElements($element) as $descendant ) {
            if ( ! in_array(strtolower($descendant->tagName), array('span', 'b', 'strong', 'i', 'em', 'small', 'mark', 's', 'del', 'ins', 'sub', 'sup', 'br'), true) ) {
                return false;
            }
        }

        return '' !== trim($element->textContent);
    }

    /**
     * Whether a button inside a link is a product card's add-to-cart button
     * with no action of its own, so pressing it only opens the product. Any
     * other button, or one with a script, a popover, a dialog, a menu, a form
     * or a state of its own, keeps its own hitbox.
     */
    private function cartButtonOnlyFollowsLink(DOMElement $button): bool
    {
        if ( ! CommerceStructureRecognizer::namesAddToCart(trim($button->textContent))
            || 'true' === strtolower(trim($button->getAttribute('aria-disabled')))
            // A button takes focus with or without a tabindex.
            || array() !== array_diff_key($this->sourceElementDescription->interactiveAttributes($button), array('tabindex' => true))
            || array() !== SourceDom::eventMetadata($button)
            || $this->runtimeIslands->isRuntimeDomTarget($button)
            || SourceDom::isBoundCapturedDialogTrigger($button)
            || SourceDom::isBoundCapturedDialogCloser($button) ) {
            return false;
        }
        foreach ( array('disabled', 'form', 'formaction', 'popovertarget', 'commandfor', 'aria-haspopup', 'aria-pressed') as $attribute ) {
            if ( $button->hasAttribute($attribute) ) {
                return false;
            }
        }
        for ( $parent = $button->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode ) {
            if ( 'form' === strtolower($parent->tagName) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every value author rules or the inline style give these properties.
     *
     * @param array<int, string> $properties
     * @return array<string, array<int, string>>
     */
    private function authoredValues(DOMElement $element, array $properties): array
    {
        $values = $this->styleResolver->authorDeclaredPropertyValues($element, $properties);
        foreach ( array_intersect_key(SourceDeclarations::inline($element), array_flip($properties)) as $property => $value ) {
            $values[$property][] = $value;
        }

        return array_map(static fn (array $each): array => array_map(static fn (string $value): string => strtolower(trim(str_replace('!important', '', $value))), $each), array_filter($values));
    }

    /**
     * Whether a card descendant declares a positive z-index. It paints over
     * the carrier link's stretched hitbox, which stacks at z-index auto.
     */
    private function stacksAboveCard(DOMElement $descendant): bool
    {
        $values = $this->styleResolver->authorDeclaredPropertyValues($descendant, array('z-index'))['z-index'] ?? array();
        $values[] = (string) CssValueInspector::declared(SourceDeclarations::inline($descendant), 'z-index');
        foreach ( $values as $value ) {
            if ( 1 === preg_match('/^\+?\d+$/', trim($value)) && 0 < (int) $value ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the anchor's inline style decorates its text. `none` is carried
     * onto the stretched carrier link (see linkPropagationAttributes()), so
     * only a visible inline decoration keeps the source wrapper.
     */
    private function declaresInlineTextDecoration(DOMElement $anchor): bool
    {
        foreach ( explode(';', strtolower(SourceDom::attr($anchor, 'style'))) as $declaration ) {
            [$property, $value] = array_map('trim', explode(':', $declaration, 2) + array('', ''));
            if ( str_starts_with($property, 'text-decoration')
                && 'none' !== trim(str_replace('!important', '', $value)) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an identity-less anchor holds one label paragraph inside a chain
     * of plain div wrappers (a text link laid out by block boxes). The
     * paragraph is the whole link label, so it can carry the destination.
     * An anchor with a class or id keeps its source wrapper: author rules and
     * route-state neutralization key on that identity (a current-item class
     * in shared chrome, paint inherited from the wrapper's class). Without
     * one, only its inline style and type rules apply, which the stretched
     * group carries. A carrier link would not keep aria-current.
     */
    private function wrapsSingleLabel(DOMElement $anchor): bool
    {
        if ( $anchor->hasAttribute('class') || $anchor->hasAttribute('id') || $anchor->hasAttribute('aria-current') ) {
            return false;
        }
        for ( $node = $anchor; ; ) {
            $only = null;
            foreach ( $node->childNodes as $child ) {
                if ( $child instanceof DOMElement ) {
                    if ( null !== $only ) {
                        return false;
                    }
                    $only = $child;
                } elseif ( '' !== trim($child->textContent) ) {
                    return false;
                }
            }
            if ( ! $only instanceof DOMElement ) {
                return false;
            }
            $tag = strtolower($only->tagName);
            if ( 'p' === $tag ) {
                return '' !== trim($only->textContent);
            }
            if ( 'div' !== $tag ) {
                return false;
            }
            $node = $only;
        }
    }

    /** Whether the anchor holds one heading, directly or inside boxes that hold nothing else. */
    private function wrapsOnlyHeading(DOMElement $anchor): bool
    {
        for ( $node = $anchor; null === SourceDom::onlyChildHeading($node); $node = $children[0] ) {
            $children = SourceDom::elementElementChildren($node);
            if ( 1 !== count($children) || 'div' !== strtolower($children[0]->tagName)
                || trim($node->textContent) !== trim($children[0]->textContent) ) {
                return false;
            }
        }

        return true;
    }

    /** Whether the link contains only a direct image and a heading. */
    private function wrapsImageAndHeading(DOMElement $anchor): bool
    {
        $image = null;
        $heading = null;
        foreach ( $anchor->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                $tag = strtolower($child->tagName);
                if ( null === $image && 'img' === $tag ) {
                    $image = $child;
                } elseif ( null === $heading && 1 === preg_match('/^h[1-6]$/', $tag) ) {
                    $heading = $child;
                } else {
                    return false;
                }
            } elseif ( $child instanceof \DOMText && '' !== trim($child->textContent) ) {
                return false;
            }
        }

        return null !== $image && null !== $heading && '' !== trim($heading->textContent);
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
     * @param DOMElement|null $overlaidImage The link's one image, when all else in the link is drawn over it.
     * @return array<string, mixed>|null
     */
    public function convertLinkWrapperGroup(DOMElement $anchor, array &$fallbacks, ?DOMElement $overlaidImage = null): ?array
    {
        $isFlowContent = null === $overlaidImage && $this->sourceElementClassifier->isFlowContentAnchor($anchor);
        $mediaTitle = null;
        $eligible = WrapperDecision::linkWrapper($anchor, function () use ($anchor, &$mediaTitle): bool {
            return $this->isStretchedLinkCard($anchor, $mediaTitle);
        }, $this->cartButtonOnlyFollowsLink(...))->isFold();
        $preserveContainers = ! $eligible;
        $children = $this->tree->children($anchor, $fallbacks, true, $preserveContainers && $isFlowContent);
        if ( array() === $children && $isFlowContent ) {
            $children = $this->tree->children($anchor, $fallbacks, true, true);
        }
        if ( array() === $children ) {
            return null;
        }

        $linkAttrs = null === $overlaidImage
            ? $this->linkWrapperPropagator->linkPropagationAttributes($anchor)
            : $this->imageLinkPropagationAttributes($anchor, $overlaidImage);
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
        if ( $isFlowContent ) {
            $provenance = $this->session->transformationProvenanceState();
            $matchesTitle = null === $mediaTitle ? null : static fn (array $block): bool =>
                $mediaTitle === $provenance->sourceElement((int) ($block['_source_provenance_id'] ?? 0));
            $stretched = $eligible && array() !== $linkAttrs
                && $this->linkWrapperPropagator->propagateButtonLinks($children, $linkAttrs, $anchor->getElementsByTagName('button')->length)
                && $this->linkWrapperPropagator->propagateStretchedLink($children, $linkAttrs, $matchesTitle, $this->wrapsImageAndHeading($anchor));
        }
        if ( $isFlowContent && ! $stretched ) {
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
        $carriers = $this->linkBoxCarrierClasses($anchor);
        // With its destination on the content, the wrapper is a box like any
        // other: it folds into its only child when that is proven to change
        // nothing. The link's type rules reach the child by the carriers.
        if ( 'link_restated_on_children' === $propagation?->reason && 1 === count($children) && array() !== $carriers ) {
            $folded = ($this->foldedLinkWrapper)($anchor, $children[0], $carriers);
            if ( null !== $folded ) {
                return $folded;
            }
        }
        $attrs = $this->styleResolver->presentationAttributes($anchor);
        if ( null !== $overlaidImage ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), LinkWrapperPropagator::OVERLAID_LINK_GROUP_CLASS);
        }
        if ( $stretched ) {
            $this->session->authorSelectorProjectionState()->recordStretchedLinkCard($anchor->getNodePath() ?? '');
            $id = SourceDom::safeAnchor(SourceDom::attr($anchor, 'id'));
            if ( '' !== $id ) {
                $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), EngineMarker::editorAnchorClass($id));
            }
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), LinkWrapperPropagator::STRETCHED_LINK_GROUP_CLASS);
        }
        if ( array() !== $carriers ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), ...$carriers);
        }

        return $this->blocks->createBlock('core/group', $attrs, $children, $anchor);
    }
}
