<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternTreeConverter;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\MathPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\NavigationPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\TransformationProvenanceState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStylesheetProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\AddressableInlineLayoutLeaf;
use Automattic\BlocksEngine\PhpTransformer\Support\StyleTagScanner;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorLayoutOwnership;
use Closure;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use DOMElement;

/**
 * Owns convertElement special-cases that run before ordered registry dispatch.
 *
 * Collaborators take existing converters, suppressors, and resolvers. Remaining
 * HtmlCompilation operations are explicit constructor closures — not a Context bag.
 */
final class ElementConversionPrelude implements ElementConverter
{
    /**
     * A menu its script opens in place. Core's generated list and items are
     * transport, so the source's own children stay the menu's layout items
     * and the state classes the script sets on the menu govern alone.
     */
    public const SCRIPT_NAVIGATION_CLASS = 'blocks-engine-script-navigation';

    /** Keep authored selectors on dynamic comment blocks. */
    private function commentAttributes(DOMElement $element): array
    {
        $attrs = $this->styleResolver->presentationAttributes($element);
        $attrs['className'] = implode(' ', array_unique(array_filter(SourceDom::tokens($element->getAttribute('class') . ' ' . ($attrs['className'] ?? '')))));
        return $attrs;
    }

    /** @return array<string, mixed> */
    private function commentList(): array
    {
        $list = $this->createBlock->createBlock('core/comment-template', array(), array_map(
            fn (string $name): array => $this->createBlock->createBlock('core/' . $name),
            array('comment-author-name', 'comment-date', 'comment-content', 'comment-reply-link')
        ));
        $list['innerContent'] = array_fill(0, count($list['innerBlocks']), null);

        return $list;
    }

    private function insideCommentsArea(DOMElement $element, string $areaClass): bool
    {
        for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            if (WordPressComments::hasClass($ancestor, $areaClass)) return true;
        }
        return false;
    }

    private function commentContainer(DOMElement $element, string $name, array $children): array
    {
        $block = $this->createBlock->createBlock($name, $this->commentAttributes($element), $children, $element);
        $open = '<div class="' . htmlspecialchars($element->getAttribute('class'), ENT_QUOTES, 'UTF-8') . '">';
        $block['innerHTML'] = $open . '</div>';
        $block['innerContent'] = array_merge(array($open), array_fill(0, count($children), null), array('</div>'));
        return $block;
    }

    /**
     * @param Closure(DOMElement, array<int, array<string, mixed>>&): ?array<string, mixed> $linkedRuntimeControl
     * @param Closure(DOMElement, array<int, array<string, mixed>>&): ?array<string, mixed> $proofBackedWrapperCoalescing
     * @param Closure(DOMElement): ?array<string, mixed> $layoutGeometryProofFor
     */
    public function __construct(
        private readonly NativeGetFormControlConverter $nativeGetFormControls,
        private readonly InertScaffoldingSuppressor $inertScaffolding,
        private readonly ProjectedNavigationConverter $projectedNavigation,
        private readonly PhrasingSvgConverter $phrasingSvg,
        private readonly CapturedDialogConverter $capturedDialog,
        private readonly CapturedChoiceGroupConverter $capturedChoiceGroup,
        private readonly CapturedListboxConverter $capturedListbox,
        private readonly CapturedSelectableSetConverter $capturedSelectableSet,
        private readonly ScrollStateConverter $scrollState,
        private readonly ThemeToggleConverter $themeToggle,
        private readonly CopyToClipboardConverter $copyToClipboard,
        private readonly FormDispatcher $formDispatcher,
        private readonly SearchBlockConverter $searchBlockConverter,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly StyleResolver $styleResolver,
        private readonly SourceBlockCreator $createBlock,
        private readonly RichTextMaterializer $richTextMaterializer,
        private readonly Runtime $runtime,
        private readonly SourceElementClassifier $sourceElementClassifier,
        private readonly TransformationProvenanceState $provenance,
        private readonly PatternTreeConverter $tree,
        private readonly Closure $linkedRuntimeControl,
        private readonly AuthorLayoutOwnership $authorLayoutOwnership,
        private readonly Closure $proofBackedWrapperCoalescing,
        private readonly Closure $layoutGeometryProofFor,
        private readonly HtmlTransformerSession $session,
        private readonly ?CapturedCollectionConverter $capturedCollection = null
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     */
    public function convert(DOMElement $element, string $tagName, array &$fallbacks, bool $captureUnsupported = false): ConversionOutcome
    {
        if (WordPressComments::hasClass($element, 'wp-block-comments')) {
            $children = $this->tree->children($element, $fallbacks, $captureUnsupported);
            return ConversionOutcome::handled($this->commentContainer($element, 'core/comments', $children));
        }
        if (WordPressComments::hasClass($element, 'wp-block-comment-template')) {
            foreach ($element->childNodes as $item) {
                if (!$item instanceof DOMElement || 'li' !== $item->tagName) continue;
                // Convert the real item (provenance must reference live source
                // nodes), with its nested replies set aside: the comment
                // template renders one representative comment.
                $xpath = new \DOMXPath($element->ownerDocument);
                $nestedReplies = array();
                foreach (iterator_to_array($xpath->query('.//ol[contains(concat(" ",normalize-space(@class)," ")," children ")]', $item)) as $nested) {
                    $nestedReplies[] = array($nested, $nested->parentNode, $nested->nextSibling);
                }
                foreach ($nestedReplies as [$nested, $parent]) $parent->removeChild($nested);
                try {
                    $children = $this->tree->children($item, $fallbacks, $captureUnsupported);
                } finally {
                    foreach (array_reverse($nestedReplies) as [$nested, $parent, $next]) $parent->insertBefore($nested, $next);
                }
                $block = $this->createBlock->createBlock('core/comment-template', $this->commentAttributes($element), $children, $element);
                $block['innerContent'] = array_fill(0, count($children), null);
                return ConversionOutcome::handled($block);
            }
            return ConversionOutcome::handled($this->createBlock->createBlock('core/comment-template'));
        }
        foreach (array('comments-title', 'comment-author-name', 'comment-date', 'comment-content', 'comment-reply-link', 'avatar') as $type) {
            if (!WordPressComments::hasClass($element, 'wp-block-' . $type)) continue;
            // These are dynamic blocks that render from comment context: only
            // a captured comments area supplies it.
            if (!$this->insideCommentsArea($element, 'comments-title' === $type ? 'wp-block-comments' : 'wp-block-comment-template')) break;
            $attrs = $this->commentAttributes($element);
            if ('comments-title' === $type) $attrs['level'] = (int) substr($element->tagName, 1) ?: 2;
            if ('avatar' === $type) {
                $image = $element->getElementsByTagName('img')->item(0);
                if ($image instanceof DOMElement && is_numeric($image->getAttribute('width'))) $attrs['size'] = (int) $image->getAttribute('width');
            }
            return ConversionOutcome::handled($this->createBlock->createBlock('core/' . $type, $attrs, array(), $element));
        }
        if (WordPressCommentForm::isReplyTitle($element)) return ConversionOutcome::handled(null);
        $capturedComposer = WordPressCommentForm::isCapturedComposer($element);
        if ($capturedComposer || WordPressCommentForm::matches($element)) {
            // This is a dynamic destination-site primitive. Source post IDs,
            // nonces, and form values must never become block attributes.
            $title = $capturedComposer ? null : WordPressCommentForm::replyTitle($element);
            $form = $this->createBlock->createBlock('core/post-comments-form', null === $title ? array() : array('metadata' => array(RenderMetadataVocabulary::COMMENT_REPLY_TITLE => $title)));
            if (!$capturedComposer) {
                $fonts = WordPressCommentForm::browserFontRules($element, $this->styleResolver);
                if ('' !== $fonts) $this->session->generatedSupportStylesheetState()->registerNativeButton('wp-block-post-comments-form', $fonts);
                if ($this->insideCommentsArea($element, 'wp-block-comments')) return ConversionOutcome::handled($form);
            }
            $area = array($form);
            $areaAttrs = array();
            if ($capturedComposer) {
                // The source lists comments with its own runtime. Core's list
                // shows a visitor the comment this form has just taken.
                $area[] = $this->commentList();
                $areaAttrs = array('metadata' => array(RenderMetadataVocabulary::COMMENT_AREA => WordPressCommentForm::isDefaultComposer($element)));
            }
            $comments = $this->createBlock->createBlock('core/comments', $areaAttrs, $area);
            $comments['innerHTML'] = '<div class="wp-block-comments"></div>';
            $comments['innerContent'] = array_merge(array('<div class="wp-block-comments">'), array_fill(0, count($area), null), array('</div>'));
            if (!$capturedComposer) return ConversionOutcome::handled($comments);

            $attrs = $this->styleResolver->presentationAttributes($element);
            $children = array();
            if (WordPressCommentForm::hasComposerLauncher($element)) {
                $children = $this->tree->children($element, $fallbacks, true);
                if (array() !== $children) {
                    $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), RenderMetadataVocabulary::COMMENT_LAUNCHER_CLASS);
                }
            }
            $children[] = $comments;
            return ConversionOutcome::handled($this->createBlock->createBlock('core/group', $attrs, $children, $element));
        }

        $collection = $this->capturedCollection?->convert($element, $tagName, $fallbacks);
        if ($collection?->handled) return $collection;
        $listbox = $this->capturedListbox->convert($element, $tagName, $fallbacks);
        if ( $listbox->handled ) {
            return $listbox;
        }

        if ( 'a' === $tagName && $this->requiresWrappedButtonPreservation($element) ) {
            // One captured runtime control inside the link converts natively
            // (the link stays as its saved wrapper); everything else keeps the
            // wrapped-button preservation the shape has always taken.
            $linked = ($this->linkedRuntimeControl)($element, $fallbacks);
            if ( null !== $linked ) {
                return ConversionOutcome::handled($linked);
            }
            return ConversionOutcome::handled($this->createBlock->htmlPreservationBlock($element));
        }

        $nativeForm = $this->nativeGetFormControls->convert($element, $tagName, $fallbacks);
        if ( $nativeForm->handled ) {
            return $nativeForm;
        }

        // Which wrapper is dropped, kept or folded here is WrapperDecision's (#7471).
        $wrapper = WrapperDecision::preludeWrapper(
            fn (): ?WrapperDisposition => WrapperDecision::inertScaffolding($this->inertScaffolding, $element, $tagName),
            fn (): bool => 'span' === $tagName && 0 < $element->getElementsByTagName('form')->length,
            fn (): bool => $this->authorLayoutOwnership->requiresStandaloneInlineLayoutLeaf($element) && $this->authorLayoutLeafSupportsRichText($element)
        );
        if ( null !== $wrapper && $wrapper->isDrop() ) {
            return ConversionOutcome::handled(null);
        }

        if ( null !== $wrapper && $wrapper->isPreserve() ) {
            $children = $this->tree->children($element, $fallbacks, $captureUnsupported);
            return ConversionOutcome::handled(array() === $children ? null : $this->createBlock->createBlock('core/group', $this->styleResolver->presentationAttributes($element), $children, $element));
        }

        if ( null !== $wrapper && $wrapper->isFold() ) {
            $leaf = $this->inlineLayoutCarrierBlock($element);
            if ( null !== $leaf ) {
                return ConversionOutcome::handled($leaf);
            }
        }

        $formControlSlotToken = $this->provenance->formControlSlotToken($element->getNodePath());
        if ( null !== $formControlSlotToken ) {
            $path = $element->getNodePath();
            $this->provenance->releaseFormControlSlot($path);
            try {
                $block = $this->tree->element($element, $fallbacks, $captureUnsupported);
            } finally {
                $this->provenance->restoreFormControlSlot($path, $formControlSlotToken);
            }
            if ( null === $block ) {
                return ConversionOutcome::handled(null);
            }
            $block['_binding_token'] = $formControlSlotToken;
            return ConversionOutcome::handled($block);
        }

        $projected = $this->projectedNavigation->convert($element, $tagName, $fallbacks);
        if ( $projected->handled ) {
            return $projected;
        }

        $phrasingSvg = $this->phrasingSvg->convert($element, $tagName, $fallbacks);
        if ( $phrasingSvg->handled ) {
            return $phrasingSvg;
        }

        $dialog = $this->capturedDialog->convert($element, $tagName, $fallbacks);
        if ( $dialog->handled ) {
            return $dialog;
        }

        $choiceGroup = $this->capturedChoiceGroup->convert($element, $tagName, $fallbacks);
        if ( $choiceGroup->handled ) {
            return $choiceGroup;
        }

        $selectableSet = $this->capturedSelectableSet->convert($element, $tagName, $fallbacks);
        if ( $selectableSet->handled ) {
            return $selectableSet;
        }

        $scrollState = $this->scrollState->convert($element, $tagName, $fallbacks);
        if ( $scrollState->handled ) {
            return $scrollState;
        }

        $themeToggle = $this->themeToggle->convert($element, $tagName, $fallbacks);
        if ( $themeToggle->handled ) {
            return $themeToggle;
        }

        $copyToClipboard = $this->copyToClipboard->convert($element, $tagName, $fallbacks);
        if ( $copyToClipboard->handled ) {
            return $copyToClipboard;
        }

        if ( $this->runtimeIslands->shouldPreserveRuntimeTable($element) ) {
            $targets = $this->runtimeIslands->runtimeTargetsInSubtree($element, 8);
            $this->runtimeIslands->recordRuntimeIsland($element, 'dom', 'runtime_dom_target', 'client_script_execution', array(
                'target_count' => count($targets),
                'targets' => $targets,
            ));
            return ConversionOutcome::handled($this->createBlock->htmlPreservationBlock($element));
        }

        if ( 'form' === $tagName ) {
            return ConversionOutcome::handled($this->formDispatcher->convert($element, $fallbacks));
        }

        if ( ! $this->containsCapturedProviderForm($element)
            && ! $this->isPortableSrcSwapGallery($element)
            && $this->runtimeIslands->shouldPreserveDataAttributeRuntimeTarget($element)
        ) {
            // A script-addressed menu stays a native navigation block; its hooks
            // render with it. Anything the pattern cannot claim stays an island.
            if ( 'nav' === $tagName ) {
                $navigation = $this->tree->patterns($element, $fallbacks, array( NavigationPattern::class ));
                if ( 'core/navigation' === ($navigation['blockName'] ?? null) ) {
                    if ( 'mobile' !== ($navigation['attrs']['overlayMenu'] ?? 'never') ) {
                        $navigation['attrs']['className'] = SourceDom::mergeClassNames((string) ($navigation['attrs']['className'] ?? ''), self::SCRIPT_NAVIGATION_CLASS);
                    }
                    return ConversionOutcome::handled($navigation);
                }
            }
            return ConversionOutcome::handled($this->createBlock->htmlPreservationBlock($element));
        }

        if ( ('div' === $tagName || str_contains($tagName, '-')) && null !== ($this->layoutGeometryProofFor)($element) ) {
            $proofBacked = ($this->proofBackedWrapperCoalescing)($element, $fallbacks);
            if ( null !== $proofBacked ) {
                return ConversionOutcome::handled($proofBacked);
            }
        }

        if ( 'link' === $tagName ) {
            return ConversionOutcome::handled(null);
        }

        if ( 'style' === $tagName && StyleTagScanner::isCssType(SourceDom::attr($element, 'type')) ) {
            return ConversionOutcome::handled(null);
        }

        $standaloneSearchTrigger = $this->searchBlockConverter->searchBlockFromStandaloneTrigger($element);
        if ( null !== $standaloneSearchTrigger ) {
            return ConversionOutcome::handled($standaloneSearchTrigger);
        }

        $mathBlock = $this->tree->patterns($element, $fallbacks, array(MathPattern::class));
        if ( null !== $mathBlock ) {
            return ConversionOutcome::handled($mathBlock);
        }

        return ConversionOutcome::unhandled();
    }

    public function responsiveNavigationToggleMarker(DOMElement $navigation): string
    {
        return $this->projectedNavigation->responsiveNavigationToggleMarker($navigation);
    }

    /** @param array<int, array<string, mixed>> $fallbacks */
    public function adoptedDialogPanel(DOMElement $element, array &$fallbacks): ConversionOutcome
    {
        return $this->capturedDialog->convertAdoptedPanel($element, $fallbacks);
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>
     */
    public function capturedDialogBlock(DOMElement $element, array &$fallbacks): array
    {
        return $this->capturedDialog->block($element, $fallbacks);
    }

    private function requiresWrappedButtonPreservation(DOMElement $anchor): bool
    {
        $button = null;
        foreach ( $anchor->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType && '' === trim($child->textContent ?? '') ) {
                continue;
            }
            if ( ! $child instanceof DOMElement || 'button' !== strtolower($child->tagName) || $button instanceof DOMElement ) {
                return false;
            }
            $button = $child;
        }
        if ( ! $button instanceof DOMElement || ! ($button->hasAttribute('class') || $button->hasAttribute('id') || $button->hasAttribute('style')) ) {
            return false;
        }

        return FormControlClassifier::hasWrappedButtonAction($button) || FormControlClassifier::hasUnportedButtonBehavior($button);
    }

    private function authorLayoutLeafSupportsRichText(DOMElement $element): bool
    {
        $supports = function (DOMElement $candidate) use (&$supports): bool {
            $tag = strtolower($candidate->tagName);
            if ( in_array($tag, array( 'img', 'svg' ), true) ) {
                return true;
            }
            if ( 'br' !== $tag && ! $this->sourceElementClassifier->isInlineContentElement($tag) ) {
                return false;
            }
            foreach ( $candidate->childNodes as $child ) {
                if ( $child instanceof DOMElement && ! $supports($child) ) {
                    return false;
                }
            }
            return true;
        };

        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && ! $supports($child) ) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string, mixed>|null */
    private function inlineLayoutCarrierBlock(DOMElement $element): ?array
    {
        // A lone addressable span becomes the paragraph's own native anchor.
        // RichText discards unknown <span id> wrappers when its text is edited;
        // keeping the ID on core/paragraph lets the edit survive save/reload.
        // A text-only span is the paragraph itself: the paragraph takes the
        // span's class and presentation, and the synthetic-paragraph inline
        // box lays it out as the span did. A boxless carrier around the span
        // cannot take focus, so the editor could not select its text.
        if (AddressableInlineLayoutLeaf::isPlainTextSpan($element)) {
            $attrs = $this->styleResolver->presentationAttributes($element);
            $attrs['content'] = SourceDom::innerHtml($element);
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS);
            $this->session->authorSelectorProjectionState()->adoptAsSemanticBlock($element->getNodePath() ?? '');
            return $this->createBlock->createBlock('core/paragraph', $attrs, array(), $element);
        }
        $identity = AddressableInlineLayoutLeaf::identity($element, $this->styleResolver);
        // The carrier keeps the source inline and its classes for layout; the
        // text it holds owns its colour inline, so a class rule on the kept
        // inline does not override the colour control of an enclosing block.
        $content = $this->richTextMaterializer->markupWithOwnedTextColors($element, null === $identity);
        $inlineSvgContent = $this->richTextMaterializer->contentWithMaterializedSvgImages($element, $content);
        if ( null !== $inlineSvgContent ) {
            $content = $inlineSvgContent;
        }
        if ( ! $this->runtime->hasVisibleText($content) || $this->richTextMaterializer->requiresHtmlFallbackWithoutNativeSvgImageObjects($content) ) {
            return null;
        }

        $className = AuthorStylesheetProjector::INLINE_LAYOUT_CARRIER_CLASS;
        if (null !== $identity) {
            $className .= ' blocks-engine-addressable-inline-' . ('inline-block' === $identity['display'] ? 'block' : 'text');
            $className .= ' ' . $identity['class_name'];
        } elseif ($this->isMetricNeutralTextLink($element)) {
            // The pushed-down link is boxless too, so its text already lays
            // out as an anonymous item of the parent. With nothing on the link
            // changing that text's metrics, an inline box blockifies into the
            // same item and lines up the same, and unlike display:contents it
            // can take focus: a click on the text selects the paragraph
            // instead of the group around it.
            $className .= ' ' . SourceBlockAttributeProjector::INLINE_ANCHOR_CARRIER_CLASS;
        }
        $attrs = array(
            'className' => trim($className),
            'content' => $content,
            'preserveInlineLayoutLeaf' => true,
        );
        if (null !== $identity) $attrs['anchor'] = $identity['id'];
        return $this->createBlock->createBlock('core/paragraph', $attrs);
    }

    /**
     * Whether $element is a link holding only text whose author rules, at any
     * viewport, leave that text's metrics and the link's display to the
     * paragraph around it. The carrier keeps the link display:contents, so
     * its box properties apply to no box either way; only a font or line
     * height of its own would size the text differently from the paragraph's
     * line box.
     */
    private function isMetricNeutralTextLink(DOMElement $element): bool
    {
        if ('a' !== strtolower($element->tagName) || 0 !== SourceDom::childElementCount($element) || '' === trim($element->textContent)) return false;
        $metrics = array('display', 'font', 'font-family', 'font-size', 'line-height');
        foreach ($this->styleResolver->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, $metrics) as $property => $values) {
            foreach ($values as $value) {
                $value = CssValueInspector::comparable((string) $value);
                if (!in_array($value, array('', 'inherit'), true) && !('display' === $property && 'inline' === $value)) return false;
            }
        }

        return true;
    }

    private function containsCapturedProviderForm(DOMElement $element): bool
    {
        foreach ( $element->getElementsByTagName('form') as $form ) {
            if ( '' !== trim(SourceDom::attr($form, 'data-ux')) ) {
                return true;
            }
        }

        return false;
    }

    private function isPortableSrcSwapGallery(DOMElement $element): bool
    {
        if (!$element->hasAttribute(CaptureEvidence::GALLERY) || !$element->hasAttribute(CaptureEvidence::GALLERY_SEQUENCE)) {
            return false;
        }
        $sequence = json_decode($element->getAttribute(CaptureEvidence::GALLERY_SEQUENCE), true);
        if (!is_array($sequence) || count($sequence) < 2) {
            return false;
        }
        foreach ($sequence as $url) {
            if (!is_string($url) || '' === trim($url)) return false;
        }
        foreach ($element->getElementsByTagName('img') as $image) {
            if ($image instanceof DOMElement && preg_match('/^-?[0-9]+$/D', trim($image->getAttribute(CaptureEvidence::GALLERY_SLOT)))) {
                return true;
            }
        }
        return false;
    }
}
