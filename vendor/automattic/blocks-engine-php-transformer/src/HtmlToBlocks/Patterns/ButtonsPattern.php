<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AccessibleLinkBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\AssetMaterializationState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\LayoutParticipation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\UrlSafety;
use DOMElement;
use DOMText;

final class ButtonsPattern
{
    public const FLOATED_HOST_CLASS_PREFIX = 'blocks-engine-buttons-host-float-';
    public const HOST_FLOATS = array( 'left', 'right', 'inline-start', 'inline-end' );

    private const BLOCK_LEVEL_LABEL_TAGS = 'address|article|aside|blockquote|div|dl|fieldset|figcaption|figure|footer|form|h[1-6]|header|hr|main|nav|ol|p|pre|section|table|ul';

    private readonly ButtonStyleResolver $styleResolver;
    private readonly ButtonSignalClassifier $signalClassifier;
    private readonly SourceElementClassifier $sourceElements;

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator $createBlock
    )
    {
        $this->styleResolver = new ButtonStyleResolver();
        $this->signalClassifier = new ButtonSignalClassifier();
        $this->sourceElements = new SourceElementClassifier();
    }

    public function matchAnchor(DOMElement $anchor, PatternContext $context, ButtonPatternContext $buttons): ?PatternRecognitionResult
    {
        // Entrance replay swaps attributes on the source link itself. Core/button
        // splits its identity across wrappers and cannot retain that contract.
        if ( $anchor->hasAttribute(CaptureEvidence::VIEWPORT_ENTRANCE) || $buttons->isRuntimeDomTarget($anchor) ) {
            return null;
        }

        // A file destination does not make an anchor a document link. An anchor
        // carrying its own control presentation is a button that happens to
        // point at a file, and core/file cannot hold that presentation: its
        // save() renders the label as a bare inline link and, for a `download`
        // anchor, adds a second download link beside it. One authored control
        // then materialises as two anchors, neither of them the authored pill.
        //
        // The recognizer already knows the difference, so ask it first.
        if ( ! $this->hasButtonSignal($anchor, $buttons) ) {
            $fileBlock = $buttons->fileBlockFromAnchor($anchor);
            if ( null !== $fileBlock ) {
                return new PatternRecognitionResult($fileBlock);
            }
        }

        // A native button cannot faithfully retain nested controls or runtime
        // handlers. Let the normal fallback path retain those diagnostics.
        if ( $this->wrappedButtonRequiresPreservation($anchor) ) {
            return new PatternRecognitionResult($this->createBlock->createBlock('core/html', array( 'content' => SourceDom::outerHtml($anchor) ), array(), $anchor));
        }

        if ( $this->hasUnsafeButtonContent($anchor) || $this->hasRuntimeBehaviorSignal($anchor) ) {
            return null;
        }

        if ( ! $this->isRichTextAnchorLabel($anchor, $buttons) ) {
            return null;
        }

        if ( $this->isPositionedFragmentNavigation($anchor, $buttons->resolvedStyle($anchor)) ) {
            return null;
        }

        if ( ! $this->hasButtonSignal($anchor, $buttons) ) {
            return null;
        }

        $text = $this->buttonText($anchor, $buttons->richTextInnerHtml($anchor), $buttons);
        if ( ( '' !== $this->plainText($text) || $this->requiresAccessibleLinkSurface($anchor) ) && $this->hasMateriallyDifferentAccessibleLabel($anchor, $text) ) {
            // The companion's RichText element replaces the anchor's single
            // wrapper child, so its content is that wrapper's label.
            $wrapper = $this->accessibleLinkContentWrapper($anchor);
            $wrapperText = $wrapper instanceof DOMElement ? $this->buttonText($wrapper, $buttons->richTextInnerHtml($wrapper), $buttons) : '';
            if ( '' !== $wrapperText ) {
                return $buttons->accessibleNameCompanion($anchor, $wrapperText, $wrapper);
            }
            return $buttons->accessibleNameCompanion($anchor, $text);
        }

        $block = $this->createBlock->createBlock('core/buttons', $this->buttonWrapperAttributes($anchor, $context, $buttons), array( $this->buttonBlockFromAnchor($anchor, $context, $buttons) ), $anchor);
        return new PatternRecognitionResult($block);
    }

    /** @return array<string, mixed>|null */
    public function matchButton(DOMElement $button, PatternContext $context, ButtonPatternContext $buttons): ?array
    {
        if ( $buttons->isRuntimeDomTarget($button) ) {
            return null;
        }

        $preservedAnchor = $this->guardedWrappedButtonAnchor($button);
        if ( $preservedAnchor instanceof DOMElement ) {
            return $this->createBlock->createBlock('core/html', array( 'content' => SourceDom::outerHtml($preservedAnchor) ), array(), $preservedAnchor);
        }

        if ( 'a' === strtolower($button->tagName) && $this->wrappedButtonRequiresPreservation($button) ) {
            return $this->createBlock->createBlock('core/html', array( 'content' => SourceDom::outerHtml($button) ), array(), $button);
        }

        if ( $button->parentNode instanceof DOMElement
            && 'a' === strtolower($button->parentNode->tagName)
            && $this->wrappedButtonRequiresPreservation($button->parentNode) ) {
            return $this->createBlock->createBlock('core/html', array( 'content' => SourceDom::outerHtml($button->parentNode) ), array(), $button->parentNode);
        }

        // Core/button cannot carry provider event handlers. Preserve the source
        // control for the fallback/behavior-loss path instead of emitting a dead button.
        if ( $this->hasUnportedRuntimeHandler($button) ) {
            return $this->createBlock->createBlock('core/html', array( 'content' => SourceDom::outerHtml($button) ), array(), $button);
        }

        // The control is resolved before its wrapper, as it always has been.
        $control = $this->nativeButtonBlock($button, $context, $buttons);
        return $this->createBlock->createBlock('core/buttons', $this->buttonWrapperAttributes($button, $context, $buttons), array( $control ), $button);
    }

    /**
     * A native `<button>` the guards in {@see self::matchButton()} let through,
     * as the core/button its synthesized core/buttons wrapper holds.
     *
     * @return array<string, mixed>
     */
    private function nativeButtonBlock(DOMElement $button, PatternContext $context, ButtonPatternContext $buttons): array
    {
        $createBlock = $this->createBlock->createBlock(...);
        $resolvedButtonStyle = trim($buttons->resolvedStyle($button));
        $attrs = $this->buttonPresentationAttributes($button, $context, $buttons);
        if ( $buttons->isGridItem($button) ) {
            $attrs['width'] = 100;
        }
        if ( 100 === (int) ($attrs['width'] ?? 0) && $resolvedButtonStyle !== trim($button->getAttribute('style')) ) {
            $this->removeSourceControlClasses($attrs, $button);
        }
        $text = $this->buttonText($button, $buttons->richText($button), $buttons);
        $decorations = '' === trim($text) ? '' : $buttons->installEdgeDecorations($button, $text);
        if ( '' !== $decorations ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), $decorations);
        }
        // core/button renders nothing for an empty element, so a text-less
        // control (a CSS-painted swatch or icon) carries its accessible name.
        $accessibleTitle = $this->buttonAccessibleTitle($button);
        if ( '' === trim($text) && '' !== $accessibleTitle ) {
            $text = SourceDom::visuallyHiddenLabel($accessibleTitle);
        }

        return $createBlock('core/button', array_filter(array_merge(
            $attrs,
            $this->buttonRuntimeAttributes($button),
            array(
                'tagName' => 'button',
                'text'    => $text,
                'title'   => $accessibleTitle,
            )
        ), static fn ($value): bool => is_array($value) ? array() !== $value : '' !== $value), array(), $button);
    }

    /** @return array<string, mixed>|null */
    public function matchContainer(DOMElement $element, PatternContext $context, ButtonPatternContext $buttons): ?array
    {
        $preservedAnchor = null;
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }
            if ( ! $child instanceof DOMElement
                || 'a' !== strtolower($child->tagName)
                || null !== $preservedAnchor
                || ! $this->wrappedButtonRequiresPreservation($child) ) {
                $preservedAnchor = null;
                break;
            }
            if ( $this->anchorsNativeRuntimeControl($child, $buttons) ) {
                // The wrapped control is a captured runtime control with a
                // native authored-button conversion. Leave the anchor to its
                // own conversion, which keeps the source anchor as the saved
                // link wrapper around the native control, instead of one
                // core/html island for the whole subtree.
                $preservedAnchor = null;
                break;
            }
            $preservedAnchor = $child;
        }
        if ( $preservedAnchor instanceof DOMElement ) {
            return $this->createBlock->createBlock('core/html', array( 'content' => SourceDom::outerHtml($preservedAnchor) ), array(), $preservedAnchor);
        }

        $rowButton = $this->soleNativeButtonOfFlexRow($element, $buttons);
        if ( $rowButton instanceof DOMElement ) {
            // The row is a real flex box (its margin, gap and alignment) and
            // core/buttons is itself a flex container: it takes the row's box
            // instead of nesting a synthesized display:contents core/buttons
            // inside a Group for the same element.
            $control = $this->nativeButtonBlock($rowButton, $context, $buttons);
            return $this->createBlock->createBlock('core/buttons', $context->presentationAttributes($element), array( $control ), $element);
        }

        $wrappedAnchor = $this->singleSimpleAnchorChild($element);
        if ( $wrappedAnchor instanceof DOMElement && $this->wrappedButtonRequiresPreservation($wrappedAnchor) ) {
            return $this->createBlock->createBlock('core/html', array( 'content' => SourceDom::outerHtml($wrappedAnchor) ), array(), $wrappedAnchor);
        }
        // The wrapper is only the control surface when the anchor inside it is
        // bare. An anchor carrying its own control presentation is the button,
        // and a styled wrapper around it is a second painted box (a fixed CTA
        // bar with its own background and responsive visibility, say): folding
        // the wrapper away repaints the link with the bar's paint and drops the
        // bar's box, so leave both in place — the wrapper keeps its group and
        // the anchor becomes the button through the plain anchor pattern.
        if ( null !== $wrappedAnchor
            && ! $wrappedAnchor->hasAttribute(CaptureEvidence::VIEWPORT_ENTRANCE)
            && $this->isRichTextAnchorLabel($wrappedAnchor, $buttons)
            && $this->hasWrapperButtonSignal($element, $buttons->resolvedStyle($element))
            && ! $this->hasButtonSignal($wrappedAnchor, $buttons) ) {
            $attrs = $this->buttonWrapperAttributes($element, $context, $buttons);
            // Buttons already carries the host's margins. Float that box
            // rather than the boxless Button inside it.
            $float = $buttons->hostFloat($element);
            if ( in_array($float, self::HOST_FLOATS, true) ) {
                $attrs['className'] = self::FLOATED_HOST_CLASS_PREFIX . $float;
            }
            return $this->createBlock->createBlock('core/buttons', $attrs, array( $this->buttonBlockFromAnchor($wrappedAnchor, $context, $buttons, $element) ), $element);
        }

        $buttonBlocks = array();
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }
            if ( ! $child instanceof DOMElement ) {
                return null;
            }
            // Controls may have a single presentational wrapper apiece. Keep
            // that ancestry intact until the anchor's class rules are resolved.
            $anchor = 'a' === strtolower($child->tagName) ? $child : $this->singleSimpleAnchorChild($child);
            if ( ! $anchor instanceof DOMElement ) {
                return null;
            }
            $nativeWrapper = $anchor !== $child
                && SourceDom::hasClass($element, 'wp-block-buttons')
                && SourceDom::hasClass($child, 'wp-block-button')
                && SourceDom::hasClass($anchor, 'wp-block-button__link');
            if ( $anchor !== $child && ! $nativeWrapper
                && ( $child->attributes->length > ($child->hasAttribute('class') ? 1 : 0) || '' !== trim($buttons->resolvedStyle($child)) ) ) {
                return null;
            }
            if ( '' === trim($anchor->textContent ?? '')
                || $anchor->hasAttribute(CaptureEvidence::VIEWPORT_ENTRANCE)
                || ! $this->isSimpleAnchor($anchor) || $buttons->isRuntimeDomTarget($anchor)
                || $this->isPositionedFragmentNavigation($anchor, $buttons->resolvedStyle($anchor))
                || ! $this->hasButtonSignal($anchor, $buttons) || ! $this->isRichTextAnchorLabel($anchor, $buttons) ) {
                return null;
            }
            $buttonBlocks[] = $this->buttonBlockFromAnchor($anchor, $context, $buttons, null, $nativeWrapper ? $child : null);
        }

        if ( array() === $buttonBlocks || (1 === count($buttonBlocks) && ! SourceDom::hasClass($element, 'wp-block-buttons')) ) {
            return null;
        }

        $attrs = $context->presentationAttributes($element);
        // Normal block flow stacks block-level anchors; Core's default row does not.
        if (ButtonStyleResolver::stacksBlockAnchors($element, $buttons->resolvedDeclarations(...))) {
            $attrs['layout'] = array('type' => 'flex', 'orientation' => 'vertical', 'justifyContent' => 'left');
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), 'is-vertical blocks-engine-stacked-buttons');
            $attrs['style']['spacing']['blockGap'] = '0';
        }
        return $this->createBlock->createBlock('core/buttons', $attrs, $buttonBlocks, $element);
    }

    /**
     * The only content of a source flex row, when it is a plain native
     * `<button>` ({@see self::matchButton()} would lower it to core/button).
     * The row must be a generic `div` with no identity, behavior or capture
     * marker of its own, and display:flex at every breakpoint, so the
     * core/buttons flex root reproduces its box and formatting context.
     */
    private function soleNativeButtonOfFlexRow(DOMElement $element, ButtonPatternContext $buttons): ?DOMElement
    {
        if ( 'div' !== strtolower($element->tagName) || SourceDom::hasClass($element, 'wp-block-buttons') || SourceDom::isDeviceVisibilityCarrier($element) ) {
            return null;
        }
        foreach ( $element->attributes as $attribute ) {
            if ( ! in_array(strtolower($attribute->nodeName), array( 'class', 'style', 'data-blocks-engine-node-id' ), true) ) {
                return null;
            }
        }
        $button = null;
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                if ( null !== $button || 'button' !== strtolower($child->tagName) ) {
                    return null;
                }
                $button = $child;
            } elseif ( XML_COMMENT_NODE !== $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return null;
            }
        }
        if ( ! $button instanceof DOMElement
            || $buttons->isRuntimeDomTarget($button) || $buttons->isRuntimeDomTarget($element)
            || null !== $this->guardedWrappedButtonAnchor($button)
            || $this->hasUnportedRuntimeHandler($button)
            || ! $buttons->isUnconditionalFlexRow($element) ) {
            return null;
        }

        return $button;
    }

    /** @return array<string, mixed> */
    private function buttonBlockFromAnchor(DOMElement $anchor, PatternContext $context, ButtonPatternContext $buttons, ?DOMElement $presentationElement = null, ?DOMElement $nativeWrapper = null): array
    {
        $text = $this->buttonText($anchor, $this->buttonHtml($anchor, $buttons), $buttons);
        $title = $this->buttonTitleForAnchor($anchor, $text);
        // Core's title attribute names icon-only links without a companion block.
        // Empty controls also need non-empty RichText or core/button omits them.
        if ( '' === trim($text) && '' !== $this->buttonAccessibleTitle($anchor) ) {
            $text = SourceDom::visuallyHiddenLabel($this->buttonAccessibleTitle($anchor));
        }
        $retainsDescendants = $this->rendersSourceDescendants($anchor, $text);
        // A static native button is unwrapped by buttonHtml(), so its box
        // becomes the link surface even when its label retains an icon.
        // Presentational wrappers that remain inside the link are descendants,
        // not the control surface: in that case the anchor still owns it.
        // A split control (the anchor paints, its label pads) whose label the
        // saved RichText still renders keeps that padded label box inside the
        // link: the anchor alone is the link surface, as in the source.
        $splitLabel = $this->splitControlLabel($anchor, $buttons);
        $keptLabel = null !== $splitLabel && $buttons->labelRendersDescendant($splitLabel, $text) ? $splitLabel : null;
        $presentationElement ??= $this->staticAnchorButtonSurface($anchor)
            ?? ($retainsDescendants || null !== $keptLabel || $this->signalClassifier->hasStyleSignal($anchor, $buttons->controlSurfaceStyle($anchor))
                ? $anchor
                : ($this->buttonSurfaceElement($anchor) ?? $anchor));
        if ( $retainsDescendants ) {
            // The native button is unwrapped into the link surface, not kept
            // as label markup. Its author selectors still need control carriers.
            $buttons->retainSourceDescendants($anchor, $presentationElement, false, $text);
        }
        $resolvedPresentation = trim($buttons->resolvedStyle($presentationElement));
        $hasAuthoredStyleRules = $resolvedPresentation !== trim($presentationElement->getAttribute('style'));
        $attrs = $this->buttonPresentationAttributes($presentationElement, $context, $buttons);
        // core/button only saves className on its wrapper. Anchor-root selectors
        // are projected through the generated control marker onto the saved link.
        if ( $hasAuthoredStyleRules && ($presentationElement === $anchor || $presentationElement->parentNode === $anchor) ) {
            $this->removeSourceControlClasses($attrs, $presentationElement);
        }
        $labelAttrs = $this->buttonLabelPresentationAttributes($anchor, $buttons, ! $retainsDescendants, $keptLabel);
        // A whole-label box can supply a missing fill, but must not replace the
        // control's paint. Conditional background families stay on projected
        // author selectors rather than native attrs, so check the cascade too.
        if (isset($attrs['style']['color']['background']) || array() !== CssRuleAnalyzer::declarations($resolvedPresentation, array( 'background', 'background-color' ))) {
            unset($labelAttrs['style']['color']['background']);
        }
        $attrs = array_replace_recursive($attrs, $labelAttrs);
        if ( $nativeWrapper instanceof DOMElement ) {
            // The saved wrapper owns width/alignment, while descendant author
            // rules paint the link. Neither is an authored outer Group.
            $wrapperAttrs = $this->buttonPresentationAttributes($nativeWrapper, $context, $buttons);
            $attrs = array_replace_recursive($wrapperAttrs, $attrs);
            $attrs['className'] = SourceDom::mergeClassNames((string) ($wrapperAttrs['className'] ?? ''), (string) ($attrs['className'] ?? ''));
            // This runtime strips the legacy width attribute on serialization.
            // Keep the native save class as well so core CSS still sizes the box.
            if ( preg_match('/(?:^|\s)(wp-block-button__width-(?:25|50|75|100))(?:\s|$)/', $nativeWrapper->getAttribute('class'), $widthClass) ) {
                $attrs['className'] = SourceDom::mergeClassNames($attrs['className'], 'has-custom-width ' . $widthClass[1]);
            }
        }

        return $this->createBlock->createBlock('core/button', array_filter(array_merge($attrs, array(
            'text'       => $text,
            'url'        => UrlSafety::sanitize($buttons->attribute($anchor, 'href'), wordpressProtocols: true),
            'title'      => $title,
            'linkTarget' => $buttons->attribute($anchor, 'target'),
            'rel'        => $buttons->attribute($anchor, 'rel'),
        )), static fn ($value): bool => is_array($value) ? array() !== $value : '' !== $value), array(), $presentationElement, $anchor);
    }

    /**
     * Whole-label boxes can own paint as well as text. When their markup is
     * absorbed into the control, carry their native supports too; otherwise
     * their author selectors no longer have a subject. Retained descendants,
     * and a split control's label the link still renders ($keptLabel), own
     * separate boxes and must not paint or pad the enclosing link.
     */
    private function buttonLabelPresentationAttributes(DOMElement $anchor, ButtonPatternContext $buttons, bool $absorbsBoxes, ?DOMElement $keptLabel = null): array
    {
        $text = $this->plainText(SourceDom::innerHtml($anchor));
        $style = array();
        foreach ($anchor->getElementsByTagName('*') as $label) {
            if (!$label instanceof DOMElement || '' === $text || $this->plainText(SourceDom::innerHtml($label)) !== $text) continue;
            $native = $this->styleResolver->nativeAttributes($buttons->nativePresentationStyle($label))['style'] ?? array();
            // 100% on a label inherits the control's winning size.
            if ('100%' === ($native['typography']['fontSize'] ?? '')) unset($native['typography']['fontSize']);
            if ($absorbsBoxes && $label !== $keptLabel) {
                $native = $this->withoutNonPresentationalValues($native);
                $style = array_replace_recursive($style, $native);
                continue;
            }
            if (isset($native['typography'])) $style['typography'] = array_replace($style['typography'] ?? array(), $native['typography']);
            if (isset($native['color']['text'])) $style['color']['text'] = $native['color']['text'];
        }
        return array() === $style ? array() : array('style' => $style);
    }

    /**
     * Absorbed labels may declare inherited/default values (or zero dimensions)
     * that describe no presentation of their own. Do not let these replace the
     * authored values on the outer link.
     *
     * @param array<string, mixed> $style
     * @return array<string, mixed>
     */
    private function withoutNonPresentationalValues(array $style): array
    {
        foreach ($style as $key => $value) {
            if (is_array($value)) {
                $style[$key] = $this->withoutNonPresentationalValues($value);
                if (array() === $style[$key]) unset($style[$key]);
                continue;
            }
            if (is_string($value) && (preg_match('/^(?:initial|inherit|unset|revert|revert-layer)$/i', trim($value)) || preg_match('/^0(?:\\.0+)?(?:[a-z%]+)?$/i', trim($value)))) {
                unset($style[$key]);
            }
        }
        return $style;
    }

    /**
     * External spacing belongs to the core/buttons flex item, not its child link.
     *
     * @return array<string, mixed>
     */
    private function buttonWrapperAttributes(DOMElement $element, PatternContext $context, ButtonPatternContext $buttons): array
    {
        $presentation = $context->presentationAttributes($element);
        $attrs = array();
        $margin = $presentation['style']['spacing']['margin'] ?? null;
        if ( is_array($margin) && array() !== $margin ) {
            $attrs['style']['spacing']['margin'] = $margin;
        }

        $alignment = $this->inheritedTextAlignment($element, $buttons);
        if ( in_array($alignment, array( 'left', 'center', 'right' ), true) ) {
            $attrs['layout'] = array(
                'type'           => 'flex',
                'justifyContent' => $alignment,
            );
        }

        return $attrs;
    }

    private function textAlignment(string $style): string
    {
        $alignment = CssValueInspector::declared(SourceDeclarations::parse($style), 'text-align');

        return in_array($alignment, array( 'left', 'center', 'right' ), true) ? $alignment : '';
    }

    /**
     * The alignment a synthesized core/buttons wrapper must justify with.
     *
     * `text-align` is an inherited property: the nearest ancestor whose own
     * cascade declares it decides where an inline-level control is placed,
     * however deeply that control nests under the declaring container. An
     * anchor centered only through an ancestor's `text-align:center` becomes a
     * flex core/buttons whose default main-axis alignment is `left`, so the
     * inherited alignment has to be restated as `layout.justifyContent` or the
     * source's centering is lost. Walking the ancestor chain mirrors the
     * browser's inheritance; the first explicit declaration wins. Start at the
     * containing element: the control surface's own text-align styles its label,
     * not its placement in that container.
     */
    private function inheritedTextAlignment(DOMElement $element, ButtonPatternContext $buttons): string
    {
        for ( $node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode ) {
            $alignment = $this->textAlignment($buttons->resolvedStyle($node));
            if ( '' !== $alignment ) {
                return $alignment;
            }
        }

        return '';
    }

    private function buttonSurfaceElement(DOMElement $anchor): ?DOMElement
    {
        $surface = null;
        foreach ( $anchor->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }
            if ( ! $child instanceof DOMElement || null !== $surface ) {
                return null;
            }
            $surface = $child;
        }

        $hasPresentationIdentity = $surface instanceof DOMElement
            && ( $surface->hasAttribute('class') || $surface->hasAttribute('id') || $surface->hasAttribute('style') );

        return $hasPresentationIdentity && in_array(strtolower($surface->tagName), array( 'button', 'div', 'span' ), true)
            ? $surface
            : null;
    }

    private function buttonText(DOMElement $element, string $html, ButtonPatternContext $buttons): string
    {
        // Source images collapse to their text alternative. An image that is
        // this engine's own materialized inline SVG is already the label's
        // native form, exactly as the transform that produced it emitted it.
        $html = preg_replace_callback(
            '/<img\b[^>]*>/is',
            static function (array $match): string {
                if ( preg_match('/\bsrc\s*=\s*(["\'])(.*?)\1/is', $match[0], $src) && AssetMaterializationState::isInlineSvgAssetReference(html_entity_decode($src[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ) {
                    return $match[0];
                }
                return preg_match('/\balt\s*=\s*(["\'])(.*?)\1/is', $match[0], $alt) ? $alt[2] : '';
            },
            $html
        ) ?? $html;
        $html = $buttons->materializeSvgImages($element, $html, $this->outOfFlowDecorationImage($element, $buttons)) ?? (preg_replace('/<svg\b[^>]*>.*?<\/svg>/is', '', $html) ?? $html);
        // aria-hidden controls accessibility, not paint. Keep decorative label
        // boxes and their wrapper topology so projected author CSS can paint them.
        $html = $this->inlineDecorationWrappers($html);
        $html = preg_replace('/<\/?(?:' . self::BLOCK_LEVEL_LABEL_TAGS . ')\b[^>]*>/i', '', $html) ?? $html;
        $html = $this->unwrapPresentationalSpan(trim($html));
        if ( '' !== trim($this->plainText($html)) || preg_match('/<img\b[^>]*>/i', $html) ) {
            return $html;
        }

        // Core omits buttons with empty RichText. A zero-width character keeps
        // the authored control box without inventing a visible or accessible name.
        return '' !== $this->buttonAccessibleTitle($element) ? '' : '&#8203;';
    }

    /** Keep an icon's authored layout boxes in the inline-only button label. */
    private function inlineDecorationWrappers(string $html): string
    {
        $document = HtmlSerialization::parseFragment('<body>' . $html . '</body>');
        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) return $html;
        $wrappers = array();
        foreach ( $body->getElementsByTagName('*') as $node ) {
            if ( 1 === preg_match('/^(?:' . self::BLOCK_LEVEL_LABEL_TAGS . ')$/i', $node->tagName)
                && '' === trim($node->textContent ?? '') && $node->getElementsByTagName('img')->length > 0 ) {
                $wrappers[] = $node;
            }
        }
        foreach ( $wrappers as $node ) {
            $span = $document->createElement('span');
            foreach ( $node->attributes as $attribute ) {
                $span->setAttribute($attribute->nodeName, $attribute->nodeValue ?? '');
            }
            while ( null !== $node->firstChild ) $span->appendChild($node->firstChild);
            $node->parentNode?->replaceChild($span, $node);
        }
        return SourceDom::innerHtml($body);
    }

    /**
     * Block-level wrappers are unwrapped from the label, so an SVG inside a
     * text-free, out-of-flow wrapper (a decoration layer such as a hover fill)
     * would otherwise land in label flow. Its image keeps the wrapper's
     * resolved out-of-flow box; the projected control wrapper stays its
     * positioned containing block.
     *
     * @return \Closure(DOMElement, string): string
     */
    private function outOfFlowDecorationImage(DOMElement $control, ButtonPatternContext $buttons): \Closure
    {
        return static function (DOMElement $svg, string $image) use ($control, $buttons): string {
            for ( $node = $svg->parentNode; $node instanceof DOMElement && $node !== $control; $node = $node->parentNode ) {
                if ( '' !== trim($node->textContent ?? '') ) {
                    return $image;
                }
                if ( 1 !== preg_match('/^(?:' . self::BLOCK_LEVEL_LABEL_TAGS . ')$/i', $node->tagName) ) {
                    continue;
                }
                $declarations = $buttons->resolvedDeclarations($node);
                $position = CssValueInspector::declared($declarations, 'position');
                if ( ! in_array($position, array( 'absolute', 'fixed' ), true) ) {
                    continue;
                }
                $box = array( 'position' => $position );
                $inset = isset($declarations['inset']) ? CssValueInspector::expandBoxShorthand(CssValueInspector::withoutImportant($declarations['inset'])) : array();
                foreach ( array( 'top', 'right', 'bottom', 'left' ) as $index => $side ) {
                    $value = CssValueInspector::withoutImportant((string) ($declarations[$side] ?? $inset[$index] ?? ''));
                    if ( '' !== $value ) {
                        $box[$side] = $value;
                    }
                }
                foreach ( array( 'z-index', 'pointer-events' ) as $property ) {
                    if ( isset($declarations[$property]) ) {
                        $box[$property] = CssValueInspector::withoutImportant($declarations[$property]);
                    }
                }
                $css = implode(';', array_map(static fn (string $property, string $value): string => $property . ':' . $value, array_keys($box), $box));
                $escaped = htmlspecialchars($css, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $styled = preg_replace_callback('/\sstyle\s*=\s*"([^"]*)"/i', static fn (array $match): string => ' style="' . rtrim($match[1], '; ') . ('' === trim($match[1]) ? '' : ';') . $escaped . '"', $image, 1, $count);

                return is_string($styled) && 1 === $count ? $styled : (preg_replace('/^<img\b/i', '<img style="' . $escaped . '"', $image, 1) ?? $image);
            }

            return $image;
        };
    }

    private function buttonHtml(DOMElement $anchor, ButtonPatternContext $buttons): string
    {
        $surface = $this->staticAnchorButtonSurface($anchor);
        if ( $surface instanceof DOMElement ) {
            return $buttons->richTextInnerHtml($surface);
        }

        $html = $buttons->richTextInnerHtml($anchor);
        return str_contains($html, 'data-blocks-engine-richtext-marker=') && $this->hasStandaloneButtonLabel($anchor)
            ? $buttons->richText($anchor)
            : $html;
    }

    private function hasStandaloneButtonLabel(DOMElement $anchor): bool
    {
        $label = trim($anchor->textContent ?? '');
        if ( '' === $label ) {
            return false;
        }
        $matches = 0;
        $spanCount = 0;
        foreach ( $anchor->getElementsByTagName('span') as $span ) {
            ++$spanCount;
            if ( trim($span->textContent ?? '') === $label ) {
                ++$matches;
            }
        }
        return 1 === $spanCount && 1 === $matches;
    }

    private function buttonTitle(DOMElement $element): string
    {
        return html_entity_decode(trim($element->getAttribute('title')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function buttonTitleForAnchor(DOMElement $anchor, string $text): string
    {
        // An icon-only core/button has no visible accessible name. `title` is
        // its supported content attribute and retains the source aria label.
        return '' === $this->normalizedAccessibleText($this->plainText($text))
            ? $this->buttonAccessibleTitle($anchor)
            : $this->buttonTitle($anchor);
    }

    private function buttonAccessibleTitle(DOMElement $element): string
    {
        foreach ( array( 'aria-label', 'title' ) as $attribute ) {
            $label = trim($element->getAttribute($attribute));
            if ( '' !== $label ) {
                return html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return '';
    }

    private function plainText(string $html): string
    {
        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }

    /**
     * The anchor's only child when it is a span or div wrapping the whole
     * label with attributes the accessible-link RichText element can carry.
     */
    private function accessibleLinkContentWrapper(DOMElement $anchor): ?DOMElement
    {
        // Whether the wrapper is restated as the RichText element is WrapperDecision's (#7471).
        return WrapperDecision::accessibleLinkContentWrapper(
            $anchor,
            static fn (string $name): bool => AccessibleLinkBlockGenerator::isContentAttributeName($name)
        )['wrapper'];
    }

    /** Core's title can name artwork that has no name or role of its own, but
     * must not replace the semantics of a nested control or a named graphic.
     */
    private function requiresAccessibleLinkSurface(DOMElement $anchor): bool
    {
        if ( $anchor->getElementsByTagName('button')->length > 0 ) {
            return true;
        }
        foreach ( $anchor->getElementsByTagName('svg') as $svg ) {
            if ( $this->isSemanticGraphic($svg) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * An SVG with no role, name or description adds nothing to its link's
     * accessible name, and lowers to an empty-alt image either way.
     */
    private function isSemanticGraphic(DOMElement $svg): bool
    {
        if ( SourceDom::isAriaHidden($svg) ) {
            return false;
        }
        $role = SourceDom::role($svg);
        if ( '' !== $role && 'presentation' !== $role && 'none' !== $role ) {
            return true;
        }
        foreach ( array( 'aria-label', 'aria-labelledby', 'aria-describedby' ) as $attribute ) {
            if ( '' !== trim($svg->getAttribute($attribute)) ) {
                return true;
            }
        }
        return $svg->getElementsByTagName('title')->length > 0 || $svg->getElementsByTagName('desc')->length > 0;
    }

    private function hasMateriallyDifferentAccessibleLabel(DOMElement $anchor, string $text): bool
    {
        $ariaLabel = $this->normalizedAccessibleText($anchor->getAttribute('aria-label'));
        $visibleLabel = $this->normalizedAccessibleText($this->plainText($text));
        return '' !== $ariaLabel && $ariaLabel !== $visibleLabel;
    }

    private function normalizedAccessibleText(string $text): string
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? ''));
    }

    /**
     * Strip a presentational <span> that wraps the entire button label.
     *
     * core/button stores its label as RichText, which only recognizes a fixed
     * set of inline formats (e.g. <strong>, <em>). A bare wrapping <span> is not
     * a format, so RichText drops it on parse: the saved markup no longer matches
     * the re-serialized block ("unexpected or invalid content") and the label is
     * captured as literal `<span>…</span>` markup instead of text. Removing the
     * non-format wrapper keeps the label as valid RichText that round-trips, while
     * genuine inline formats inside the span are preserved.
     */
    private function unwrapPresentationalSpan(string $html): string
    {
        $html = $this->semanticMarkerSpansAsMarks($html);
        $wrapped = $html;
        $identified = null;
        while ( preg_match('/^(<span\b[^>]*>)(.*)<\/span>$/is', $html, $matches) === 1 && $this->spanWrapsEntireContent($matches[2]) ) {
            // A bare span among the wrappers is not restorable: RichText drops it.
            $identified = (null === $identified || $identified) && $this->hasSourceIdentity($matches[1]);
            $html = trim($matches[2]);
        }

        // A label that still holds source elements of its own (a label run
        // beside an icon) is retained descendant markup, not a single text
        // run. Its source wrapper (a flex container, say) is part of that
        // markup: author rules lay the retained elements out through it, and
        // it carries attributes RichText keeps as an element. That holds
        // whether those elements stay plain authored markup or became RichText
        // marker carriers: either way they are separate items the wrapper
        // lays out, not one run the wrapper merely styles.
        $disposition = WrapperDecision::buttonLabelSpan(
            $identified,
            fn (): bool => $this->hasRetainedSourceElement($html),
            fn (): bool => $this->isSourceItemSequence($html)
        );

        return $disposition->isPreserve() ? $wrapped : $html;
    }

    /**
     * Whether the markup is a sequence of sibling source elements with no
     * bare text between them (a label span beside an icon span), at least one
     * of which keeps a source identity (an authored class or a RichText
     * marker). A wrapper around such a sequence is its layout container.
     */
    private function isSourceItemSequence(string $html): bool
    {
        if ( ! str_contains($html, '<') ) {
            return false;
        }
        $document = HtmlSerialization::parseFragment('<body>' . $html . '</body>');
        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return false;
        }

        $items = 0;
        $identified = false;
        foreach ( $body->childNodes as $child ) {
            if ( $child instanceof DOMElement ) {
                ++$items;
                $identified = $identified
                    || $child->hasAttribute('data-blocks-engine-richtext-marker')
                    || str_contains($child->getAttribute('style'), '--blocks-engine-richtext-marker:')
                    || $this->hasAuthoredClass($child->getAttribute('class'));
                continue;
            }
            if ( XML_COMMENT_NODE !== $child->nodeType && '' !== trim($child->textContent ?? '') ) {
                return false;
            }
        }

        return $items > 1 && $identified;
    }

    /** Whether the markup is a source-identified wrapper around a source item sequence. */
    private function isSourceItemWrapper(string $html): bool
    {
        $identified = null;
        $wrapped = false;
        while ( preg_match('/^(<span\b[^>]*>)(.*)<\/span>$/is', $html, $matches) === 1 && $this->spanWrapsEntireContent($matches[2]) ) {
            $identified = (null === $identified || $identified) && $this->hasSourceIdentity($matches[1]);
            $html = trim($matches[2]);
            $wrapped = true;
        }

        return $wrapped && true === $identified && $this->isSourceItemSequence($html);
    }

    /**
     * Whether the markup holds an element carrying an authored class: one
     * that is neither an engine marker nor a generated geometry class.
     */
    private function hasSourceIdentity(string $html): bool
    {
        if ( preg_match_all('/<[a-z][a-z0-9]*\b[^>]*\bclass\s*=\s*(["\'])(.*?)\1/is', $html, $matches) < 1 ) {
            return false;
        }
        foreach ( $matches[2] as $classes ) {
            if ( $this->hasAuthoredClass($classes) ) {
                return true;
            }
        }

        return false;
    }

    /** Whether a class list holds a class that is neither an engine marker nor generated geometry. */
    private function hasAuthoredClass(string $classes): bool
    {
        foreach ( SourceDom::tokens($classes) as $class ) {
            if ( '' !== $class && ! str_starts_with($class, 'blocks-engine-') && ! str_starts_with($class, 'be-') ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the markup holds a source element kept as authored markup
     * rather than as a RichText carrier: one carrying an authored class but
     * no RichText marker, so only author rules as written can reach it.
     *
     * @return array<string, true> The authored classes such elements carry.
     */
    private function retainedSourceElementClasses(string $html): array
    {
        if ( preg_match_all('/<[a-z][a-z0-9]*\b[^>]*>/is', $html, $tags) < 1 ) {
            return array();
        }
        $classes = array();
        foreach ( $tags[0] as $tag ) {
            if ( str_contains($tag, 'blocks-engine-richtext-marker') || 1 !== preg_match('/\bclass\s*=\s*(["\'])(.*?)\1/is', $tag, $class) ) {
                continue;
            }
            foreach ( SourceDom::tokens(html_entity_decode($class[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')) as $token ) {
                if ( '' !== $token && ! str_starts_with($token, 'blocks-engine-') && ! str_starts_with($token, 'be-') ) {
                    $classes[$token] = true;
                }
            }
        }

        return $classes;
    }

    private function hasRetainedSourceElement(string $html): bool
    {
        return array() !== $this->retainedSourceElementClasses($html);
    }

    /**
     * Whether the emitted label keeps any of the anchor's descendants as
     * authored markup inside the link (an icon beside the label run).
     */
    private function rendersSourceDescendants(DOMElement $anchor, string $html): bool
    {
        if ( $this->isSourceItemWrapper($html) ) {
            return true;
        }
        $emitted = $this->retainedSourceElementClasses($html);
        if ( array() === $emitted ) {
            return false;
        }
        foreach ( $anchor->getElementsByTagName('*') as $descendant ) {
            foreach ( SourceDom::tokens($descendant->getAttribute('class')) as $class ) {
                if ( '' !== $class && isset($emitted[$class]) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private function semanticMarkerSpansAsMarks(string $html): string
    {
        if ( ! str_contains($html, '--blocks-engine-richtext-marker:') ) {
            return $html;
        }

        $document = HtmlSerialization::parseFragment('<body>' . $html . '</body>');
        $body = $document->getElementsByTagName('body')->item(0);
        if ( ! $body instanceof DOMElement ) {
            return $html;
        }

        // RichText accepts mark but strips bare span wrappers on save. Convert
        // each marker carrier independently so sibling label/state spans keep
        // their boundaries and their own paint, including display:none.
        $spans = array();
        foreach ( $body->getElementsByTagName('span') as $span ) {
            if ( $span instanceof DOMElement && str_contains($span->getAttribute('style'), '--blocks-engine-richtext-marker:') ) {
                $spans[] = $span;
            }
        }
        foreach ( $spans as $span ) {
            $mark = $document->createElement('mark');
            foreach ( $span->attributes as $attribute ) {
                if ( 'data-blocks-engine-richtext-marker' !== $attribute->nodeName ) {
                    $mark->setAttribute($attribute->nodeName, $attribute->nodeValue ?? '');
                }
            }
            while ( null !== $span->firstChild ) {
                $mark->appendChild($span->firstChild);
            }
            $span->parentNode?->replaceChild($mark, $span);
        }

        return SourceDom::innerHtml($body);
    }

    /**
     * True when the outer span's matching close is the final </span>, i.e. a
     * single span wraps the whole label rather than two sibling spans
     * (`<span>A</span> <span>B</span>`), which must not be unwrapped.
     */
    private function spanWrapsEntireContent(string $inner): bool
    {
        $depth = 0;
        if ( preg_match_all('/<(\/?)span\b[^>]*>/i', $inner, $matches) ) {
            foreach ( $matches[1] as $slash ) {
                $depth += '' === $slash ? 1 : -1;
                if ( $depth < 0 ) {
                    return false;
                }
            }
        }

        return 0 === $depth;
    }

    /**
     * @return array<string, mixed>
     */
    private function buttonPresentationAttributes(DOMElement $element, PatternContext $context, ButtonPatternContext $buttons): array
    {
        $resolvedStyle = $buttons->resolvedStyle($element);
        $width = LayoutParticipation::widthPreset($resolvedStyle);
        if ( null === $width && SourceDom::hasClass($element, 'wp-block-button')
            && preg_match('/(?:^|\s)wp-block-button__width-(25|50|75|100)(?:\s|$)/', $element->getAttribute('class'), $matches) ) {
            $width = (int) $matches[1];
        }
        // Resolve native paint before classifying an outline: a generic reset such
        // as `button { background: none }` can precede a filled button variant.
        // It is also resolved before the presentation attributes so the carrier
        // can be told which properties the native supports have already claimed.
        $native = $this->styleResolver->nativeAttributes($buttons->nativePresentationStyle($element));
        // Native core/button width owns only its canonical percentage values.
        // Other anchors and width values retain their generated geometry carrier.
        $excludedGeometry = null !== $width ? array( 'width' ) : array();
        // The source control is re-emitted as core/button's own chrome — a
        // `wp-block-button` wrapper around a `wp-block-button__link` — so the
        // source element's own formatting context no longer describes the
        // rendered markup. This is the same reasoning that drops the `layout`
        // attribute below; carrying the declarations onto the wrapper instead
        // would fight the button chrome rather than preserve the source.
        $excludedGeometry = array_merge($excludedGeometry, array(
            'display',
            'flex-direction',
            'flex-wrap',
            'align-items',
            'justify-content',
            'gap',
        ));
        // The `shadow` support is the editor-visible owner of this box-shadow.
        // A carrier rule for the same property on the same element would be a
        // second, competing source, and would desynchronise what the block editor
        // shows from what the front end renders.
        if ( '' !== trim((string) ($native['style']['shadow'] ?? '')) ) {
            $excludedGeometry[] = 'box-shadow';
        }
        $attrs = $context->presentationAttributes($element, $excludedGeometry);
        // Buttons resolve styling from the raw merged CSS string, not the canonical
        // block style object, so the (now object-shaped) presentation `style` is
        // dropped and re-derived via ButtonStyleResolver below.
        unset($attrs['style']);
        // core/button does not support a `layout` attribute (a flex/grid layout
        // belongs on the parent core/buttons, not each button). Emitting it here
        // produces an unsupported attribute and invalid block markup, so drop it.
        unset($attrs['layout']);
        // Outline is a recognition decision, so it reads the same control
        // surface the button signal read: the cascade that renders at the
        // reference viewport, media-conditional rules included. The static
        // view alone can miss a fill authored behind a width query and would
        // then force a transparent background over the author's paint.
        // A control painting the user-agent chrome has the `buttonface` fill
        // and native frame on screen, whatever its class names suggest.
        $isOutline     = ! $buttons->paintsUserAgentChrome($element)
            && $this->hasOutlineSignal($element, $buttons->controlSurfaceStyle($element), $native);
        if ( $isOutline ) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), 'is-style-outline');
        }

        // Translate the resolved source CSS (inline style merged with the matched
        // <style>/linked CSS rules) into native core/button block attributes so the
        // button renders with its source colors/border instead of the theme default.
        // A button with no paintable styling resolves to no native attributes and
        // stays a default button.
        if ( array() !== $native ) {
            $attrs = array_merge($attrs, $native);
        }

		if ( null !== $width ) {
			$attrs['width'] = $width;
		}

        if ( $isOutline ) {
            if ( array() !== $native ) {
                // Consume source chrome classes without discarding the wrapper's
                // generated geometry (including positioned flex-item offsets).
                $this->removeSourceControlClasses($attrs, $element);
            }
            $attrs['style']['color']['background'] = 'transparent';
        }

        return $attrs;
    }

    /**
     * @return array<string, string>
     */
    private function buttonRuntimeAttributes(DOMElement $button): array
    {
        if ( ! $button->hasAttribute('type') ) {
            return array();
        }

        return array( 'type' => $button->getAttribute('type') );
    }

    private function hasRuntimeBehaviorSignal(DOMElement $element): bool
    {
        foreach ( array( 'aria-controls', 'aria-expanded', 'data-action', 'jsaction', 'onclick', 'onchange', 'onsubmit' ) as $attribute ) {
            if ( $element->hasAttribute($attribute) ) {
                return true;
            }
        }

        return false;
    }

    private function hasUnportedRuntimeHandler(DOMElement $element): bool
    {
        foreach ( array( 'data-action', 'jsaction', 'onclick', 'onchange', 'onsubmit' ) as $attribute ) {
            if ( $element->hasAttribute($attribute) ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $attrs */
    private function removeSourceControlClasses(array &$attrs, DOMElement $element): void
    {
        $sourceClasses = SourceDom::tokens($element->getAttribute('class'));
        $classes = array_filter(
            SourceDom::tokens((string) ($attrs['className'] ?? '')),
            static fn (string $class): bool => ! in_array($class, $sourceClasses, true)
        );
        if ( array() === $classes ) {
            unset($attrs['className']);
            return;
        }

        $attrs['className'] = implode(' ', $classes);
    }

    /** @param array<string, mixed> $native */
    private function hasOutlineSignal(DOMElement $element, string $style, array $native = array()): bool
    {
        // A resolved, visible fill outranks a name signal. Class-token evidence
        // ("outline", "ghost", …) also matches negating utilities such as
        // `focus-visible:outline-none`, so a painted control surface must
        // decide first: a filled surface is not an outline variant. The raw
        // cascade string is consulted because functional color spaces the
        // block-style mapper does not carry (oklch, lab, …) still paint.
        $background = trim((string) ($native['style']['color']['background'] ?? ''));
        if ( '' !== $background && ! in_array(strtolower($background), array( 'transparent', 'none' ), true) ) {
            return false;
        }

        $normalized = strtolower($style);
        // The resolved cascade is ordered from lower to higher priority. Both
        // shorthand and longhand set the fill; unrelated background-* properties
        // do not. Consult the last fill declaration, not an earlier reset.
        $resolvedBackground = '';
        $backgrounds = CssRuleAnalyzer::declarations($normalized, array( 'background', 'background-color' ));
        if ( array() !== $backgrounds ) {
            $resolvedBackground = end($backgrounds)['value'];
            if ( '' !== $resolvedBackground
                && ! in_array($resolvedBackground, array( 'transparent', 'none' ), true)
                && ! preg_match('/^rgba\(\s*0\s*,\s*0\s*,\s*0\s*,\s*0\s*\)$/i', $resolvedBackground) ) {
                return false;
            }
        }

        // A partial border is decoration, not an outline box. Even a name
        // signal must not introduce Core's default border on the missing sides.
        $border = $this->styleResolver->paintedBorder($style);
        unset($border['radius']);
        if ( ! isset($border['style']) && array() !== $border
            && count(array_intersect(array( 'top', 'right', 'bottom', 'left' ), array_keys($border))) < 4 ) {
            return false;
        }

        if ( $this->hasAnyToken($element, array( 'outline', 'ghost', 'hollow', 'bordered' )) ) {
            return true;
        }

        // Corner geometry and zero-width resets are not outline paint.
        if ( array() === $border ) {
            return false;
        }

        if ( '' === $resolvedBackground ) {
            return true;
        }

        return preg_match('/^(?:transparent|none|rgba\(\s*0\s*,\s*0\s*,\s*0\s*,\s*0\s*\))\s*$/i', $resolvedBackground) === 1;
    }

    private function isRichTextAnchorLabel(DOMElement $anchor, ButtonPatternContext $buttons): bool
    {
        $hasOwnSurface = $this->signalClassifier->hasStyleSignal($anchor, $buttons->controlSurfaceStyle($anchor));
        if ( $this->sourceElements->isRichTextButtonLabel($anchor, $hasOwnSurface) ) {
            return true;
        }
        // Builder markup commonly wraps the label in one unstyled box
        // (`<a class="cta"><div class="label"><p>Label</p></div></a>`). That
        // single wrapper chain is the already-supported `<a><p>` shape with
        // extra boxes, so classify the label element behind it instead of
        // keeping the whole subtree a linked container.
        $label = $this->singleLabelChainElement($anchor, $buttons);

        return null !== $label && $this->sourceElements->isRichTextButtonLabel($label, $hasOwnSurface);
    }

    /**
     * The single text element behind one chain of unstyled label wrappers.
     *
     * Each level after the anchor must hold exactly one element child and no
     * text of its own, and every descended element stays in the label tag
     * set. The element the chain ends on carries the label and keeps its own
     * paint (a styled label element is what `<a><p>` already supports); the
     * wrappers before it must not paint (no background, border, shadow, or
     * outline): a painted wrapper is a second box the control surface cannot
     * fold away, and branching or structural content (a card body, a heading)
     * is not a label. The label element is validated as RichText on its own,
     * so its content rules are exactly the unwrapped form's.
     */
    private function singleLabelChainElement(DOMElement $anchor, ButtonPatternContext $buttons): ?DOMElement
    {
        $element = $anchor;
        $chain = array();
        for ( $depth = 0; $depth < 16; ++$depth ) {
            $child = null;
            $text = false;
            foreach ( $element->childNodes as $node ) {
                if ( XML_COMMENT_NODE === $node->nodeType
                    || ( XML_TEXT_NODE === $node->nodeType && '' === trim($node->textContent ?? '') ) ) {
                    continue;
                }
                if ( $node instanceof DOMText ) {
                    $text = true;
                    continue;
                }
                if ( ! $node instanceof DOMElement || null !== $child ) {
                    return null;
                }
                $child = $node;
            }
            if ( $text || null === $child ) {
                break;
            }
            if ( ! in_array(strtolower($child->tagName), AuthoredButtonBlockGenerator::LABEL_TAGS, true) ) {
                return null;
            }
            $chain[] = $child;
            $element = $child;
        }
        if ( ! in_array(strtolower($element->tagName), AuthoredButtonBlockGenerator::LABEL_TAGS, true) ) {
            return null;
        }
        foreach ( array_slice($chain, 0, -1) as $wrapper ) {
            if ( $this->labelWrapperPaints($wrapper, $buttons) ) {
                return null;
            }
        }

        return $element;
    }

    /** Whether the wrapper box paints: fills, borders, shadows, or outlines. */
    private function labelWrapperPaints(DOMElement $wrapper, ButtonPatternContext $buttons): bool
    {
        return WrapperDecision::buttonLabelWrapper($buttons->resolvedStyle($wrapper))->isPreserve();
    }

    private function hasButtonSignal(DOMElement $anchor, ButtonPatternContext $buttons): bool
    {
        $resolvedStyle = $buttons->resolvedStyle($anchor);
        $hasNestedLabelAndSvg = $this->hasNestedLabelAndSvg($anchor);
        if ( $this->signalClassifier->hasTransformSignal($anchor, $resolvedStyle) || ( $hasNestedLabelAndSvg && $this->signalClassifier->hasClassSignal($anchor) ) ) {
            return true;
        }

        // Class-owned resting styling frequently lives behind media conditions
        // (a capture serialises its desktop stylesheet behind a width query), so
        // the static-cascade view above can miss an explicit control surface
        // entirely. Before declining, re-classify a phrasing-content anchor —
        // text plus an optional decorative inline svg — against the full authored
        // cascade. This only decides recognition; the class-owned declarations
        // still ride the author stylesheet, not the projected block attributes.
        if ( $this->hasPhrasingContentOnly($anchor) && $this->signalClassifier->hasStyleSignal($anchor, $buttons->controlSurfaceStyle($anchor)) ) {
            return true;
        }

        $surface = $this->buttonSurfaceElement($anchor);
        if ( null !== $surface && 'button' === strtolower($surface->tagName) && $this->staticAnchorButtonSurface($anchor) === $surface ) {
            return true;
        }
        if ( null !== $surface && $this->signalClassifier->hasStyleSignal($surface, $buttons->resolvedStyle($surface)) ) {
            return true;
        }
        if ( null !== $this->splitControlLabel($anchor, $buttons) ) {
            return true;
        }

        // A control can put its visual surface on a nested label span beside
        // a decorative SVG. The single-child surface rule above intentionally
        // rejects that topology, so inspect safe phrasing
        // labels without treating arbitrary nested content as a button. Empty
        // spans paint decoration, not the label's control surface: their padding,
        // background and radius must not promote an otherwise bare text link.
        foreach ( $anchor->getElementsByTagName('span') as $label ) {
            if ( $label instanceof DOMElement && '' !== trim($label->textContent) && ( ( $hasNestedLabelAndSvg && $this->signalClassifier->hasClassSignal($label) ) || $this->signalClassifier->hasTransformSignal($label, $buttons->resolvedStyle($label)) ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The sole phrasing label of an anchor whose control box is drawn by both:
     * the anchor paints it and the label pads it (`a{background:…;padding:0}`
     * around `span{padding:15px 32px}`). That is one authored control, not a
     * bare link, even when it points at a file. A label that paints a control
     * surface of its own is that surface, recognized as one already.
     */
    private function splitControlLabel(DOMElement $anchor, ButtonPatternContext $buttons): ?DOMElement
    {
        $label = $this->buttonSurfaceElement($anchor);
        if ( null === $label || 'span' !== strtolower($label->tagName) || ! $this->hasPhrasingContentOnly($label) ) {
            return null;
        }
        $labelStyle = $buttons->resolvedStyle($label);

        return ! $this->signalClassifier->hasStyleSignal($label, $labelStyle)
            && $this->signalClassifier->hasSplitSurfaceSignal($buttons->resolvedStyle($anchor), $labelStyle) ? $label : null;
    }

    private function hasNestedLabelAndSvg(DOMElement $anchor): bool
    {
        return $anchor->getElementsByTagName('span')->length > 0 && $anchor->getElementsByTagName('svg')->length > 0;
    }

    /**
     * Text plus an optional decorative inline svg, and no other elements: the
     * phrasing content a pill control carries as its label. Any structural child
     * (a card body, a list) keeps the anchor out of this recognition path.
     */
    private function hasPhrasingContentOnly(DOMElement $element): bool
    {
        foreach ( $element->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType ) {
                continue;
            }
            if ( ! $child instanceof DOMElement || 'svg' !== strtolower($child->tagName) ) {
                return false;
            }
        }

        return true;
    }

    private function isPositionedFragmentNavigation(DOMElement $anchor, string $resolvedStyle): bool
    {
        $href = trim($anchor->getAttribute('href'));
        if ( ! str_starts_with($href, '#') || '#' === $href || 'button' === strtolower($anchor->getAttribute('role')) ) {
            return false;
        }

        return in_array(CssValueInspector::declared(SourceDeclarations::parse($resolvedStyle), 'position'), array( 'fixed', 'absolute' ), true);
    }

    private function hasWrapperButtonSignal(DOMElement $element, string $resolvedStyle): bool
    {
        return null !== WrapperDecision::buttonControlWrapper($element, fn (): bool => $this->signalClassifier->hasStyleSignal($element, $resolvedStyle));
	}

	private function singleSimpleAnchorChild(DOMElement $element): ?DOMElement
	{
		$anchor = null;
		foreach ( $element->childNodes as $child ) {
			if ( $child instanceof DOMElement ) {
				if ( null !== $anchor || 'a' !== strtolower($child->tagName) || '' === trim($child->textContent ?? '') || ! $this->isSimpleAnchor($child) ) {
					return null;
				}
				$anchor = $child;
				continue;
			}

			if ( '' !== trim($child->textContent ?? '') ) {
				return null;
			}
		}

		return $anchor;
	}

	private function isSimpleAnchor(DOMElement $anchor): bool
	{
		if ( $this->hasRuntimeBehaviorSignal($anchor) ) {
			return false;
		}

		foreach ( $anchor->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}

			$tagName = strtolower($child->tagName);
			if ( ! in_array($tagName, array( 'abbr', 'b', 'br', 'cite', 'code', 'em', 'i', 'mark', 'small', 'span', 'strong', 'sub', 'sup', 'svg', 'time' ), true) ) {
				return false;
			}

			if ( 'svg' === $tagName ) {
				if ( $this->svgHasRuntimeBehaviorSignal($child) ) {
					return false;
				}
				continue;
			}

			if ( ! $this->isSimpleAnchor($child) ) {
				return false;
			}
		}

		return true;
	}

    private function svgHasRuntimeBehaviorSignal(DOMElement $svg): bool
    {
        foreach ( $svg->getElementsByTagName('*') as $descendant ) {
            if ( $descendant instanceof DOMElement && $this->hasRuntimeBehaviorSignal($descendant) ) {
                return true;
            }
        }

        return false;
    }

    private function hasUnsafeButtonContent(DOMElement $anchor): bool
    {
        foreach ( $anchor->getElementsByTagName('*') as $descendant ) {
            if ( ! $descendant instanceof DOMElement ) {
                continue;
            }

            if ( 'button' === strtolower($descendant->tagName) ) {
                if ( $this->staticAnchorButtonSurface($anchor) === $descendant ) {
                    continue;
                }

                return true;
            }

            if ( in_array(strtolower($descendant->tagName), array( 'a', 'audio', 'details', 'embed', 'form', 'iframe', 'img', 'input', 'picture', 'select', 'textarea', 'video' ), true)
                || $this->hasRuntimeBehaviorSignal($descendant) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A captured anchor can own navigation while its sole nested native button
     * supplies the visual surface. Lower that invalid source topology to one
     * core/button link only when the nested button is static presentation.
     */
    private function staticAnchorButtonSurface(DOMElement $anchor): ?DOMElement
    {
        $surface = $this->buttonSurfaceElement($anchor);
        if ( ! $surface instanceof DOMElement || 'button' !== strtolower($surface->tagName) || $this->hasRuntimeBehaviorSignal($surface) ) {
            return null;
        }

        return FormControlClassifier::hasWrappedButtonAction($surface) ? null : $surface;
    }

    /**
     * Whether an anchor's wrapped behavior button is a captured runtime
     * control with a native authored-button conversion — the same element
     * converts natively without a link. Such a link does not need the
     * wrapped-button preservation exit.
     */
    private function anchorsNativeRuntimeControl(DOMElement $anchor, ButtonPatternContext $buttons): bool
    {
        $surface = $this->buttonSurfaceElement($anchor);
        if ( null === $surface || 'button' !== strtolower($surface->tagName) ) {
            return false;
        }

        return $buttons->isRuntimeDomTarget($surface)
            && array() !== AuthoredButtonBlockGenerator::sourceSafeAttributes($surface);
    }

    private function guardedWrappedButtonAnchor(DOMElement $element): ?DOMElement
    {
        if ( 'a' === strtolower($element->tagName) && $this->wrappedButtonRequiresPreservation($element) ) {
            return $element;
        }

        foreach ( $element->getElementsByTagName('a') as $anchor ) {
            if ( $anchor instanceof DOMElement && $this->wrappedButtonRequiresPreservation($anchor) ) {
                return $anchor;
            }
        }

        return null;
    }

    private function wrappedButtonRequiresPreservation(DOMElement $anchor): bool
    {
        $surface = $this->buttonSurfaceElement($anchor);
        return $surface instanceof DOMElement
            && 'button' === strtolower($surface->tagName)
            && null === $this->staticAnchorButtonSurface($anchor);
    }

    public function requiresWrappedButtonPreservation(DOMElement $anchor): bool
    {
        return $this->wrappedButtonRequiresPreservation($anchor);
    }

    /**
     * @param array<int, string> $tokens
     */
    private function hasAnyToken(DOMElement $element, array $tokens): bool
    {
        foreach ( array( 'class', 'id' ) as $attribute ) {
            $value = $element->hasAttribute($attribute) ? $element->getAttribute($attribute) : '';
            foreach ( preg_split('/[^a-z0-9]+/', strtolower($value)) ?: array() as $token ) {
                if ( in_array($token, $tokens, true) ) {
                    return true;
                }
            }
        }

        return false;
    }

}
