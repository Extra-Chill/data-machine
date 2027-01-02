<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\LayoutShellBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use DOMElement;

/**
 * Preserves a static source wrapper chain around editable inner blocks as one
 * generated layout-shell block.
 */
final class LayoutShellLowering
{
    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver,
        private readonly RuntimeIslandAnalyzer $runtimeIslands
    ) {
    }

    /**
     * One wrapper kept for the script-observed state it holds.
     *
     * A captured listbox trigger or panel is addressed by the capture's
     * listbox runtime through its capture key, and the runtime flips only the
     * panel's `hidden` and the trigger's `aria-expanded`. A core/group whose
     * control box publishes the source element on the front end keeps that
     * exact contract, so the surface stays core instead of a layout shell.
     * A captured dialog panel without a capture trigger (its opener was bound
     * to a projected dialog instead) only has to stay closed, which the same
     * control box does. A device-only modal can use the same published box
     * without losing its role, focus target or device hooks. Other script-state
     * wrappers keep their layout shells.
     *
     * @param list<array<string, mixed>> $innerBlocks
     * @return array<string, mixed>
     */
    public function scriptStateBlock(DOMElement $element, array $innerBlocks): array
    {
        return $this->capturedSurfaceBlock($element, $innerBlocks)
            ?? $this->blockForElements(array( $element ), $innerBlocks, $element);
    }

    /**
     * @param list<array<string, mixed>> $innerBlocks
     * @return array<string, mixed>|null
     */
    private function capturedSurfaceBlock(DOMElement $element, array $innerBlocks): ?array
    {
        $tagName = strtolower($element->tagName);
        if ( ! in_array($tagName, RenderMetadataVocabulary::GROUP_TAGS, true) || in_array($tagName, array( 'form', 'fieldset' ), true)
            || ( '' === trim($element->getAttribute(CaptureEvidence::LISTBOX_TRIGGER)) && '' === trim($element->getAttribute(CaptureEvidence::LISTBOX_PANEL))
                && ! $this->isUnwiredDialogPanel($element) && ! self::isDeviceOnlyModal($element) )
        ) {
            return null;
        }
        $box = array();
        foreach ( SourceDom::htmlAttributes($element) as $name => $value ) {
            $name = strtolower((string) $name);
            $safe = SourceDom::safeSourceAttribute($element, $name, (string) $value);
            if ( null !== $safe && 1 === preg_match('/^[a-z_:][a-z0-9_.:-]*$/', $name) ) {
                $box[$name] = $safe;
            }
        }

        return $this->blocks->createBlock('core/group', array_filter(array(
            'tagName' => 'div' === $tagName ? '' : $tagName,
            'className' => SourceDom::attr($element, 'class'),
            'metadata' => array( 'blocksEngineControlBox' => $box ),
        ), static fn (mixed $value): bool => '' !== $value), $innerBlocks, $element);
    }

    /** Only lower a device-only modal whose attributes the published box can restore. */
    private static function isDeviceOnlyModal(DOMElement $element): bool
    {
        if ('dialog' !== $element->getAttribute('role') || 'true' !== $element->getAttribute('aria-modal')
            || '' === trim($element->getAttribute(CaptureEvidence::DEVICE_ONLY)) || !EngineMarker::deviceVisibilityIsClassCarried($element)
            || $element->hasAttribute(CaptureEvidence::DOCUMENT_SCOPE) || $element->hasAttribute(CaptureEvidence::VIEWPORT_ENTRANCE)) {
            return false;
        }
        foreach (array_keys(SourceDom::htmlAttributes($element)) as $name) {
            if (!in_array($name, array('class', 'style', 'id', 'title', 'tabindex', 'hidden', 'role'), true)
                && 1 !== preg_match('/^(?:aria-[a-z0-9-]+|data-(?!wp-)[a-z0-9_.:-]+)$/D', $name)) {
                return false;
            }
        }
        return true;
    }

    /** A closed captured dialog panel that no capture trigger on the page opens. */
    private function isUnwiredDialogPanel(DOMElement $element): bool
    {
        return $element->hasAttribute('hidden')
            && '' !== trim($element->getAttribute(CaptureEvidence::DIALOG_PANEL))
            && ! $this->styleResolver->hiddenState()->hasRetainedCaptureDialogTrigger($element);
    }

    /**
     * Preserve a static source wrapper chain around editable inner blocks.
     *
     * @param list<DOMElement> $elements
     * @param list<array<string, mixed>> $innerBlocks
     * @param bool $formFrame The chain frames a form's converted fields.
     * @return array<string, mixed>
     */
    public function blockForElements(array $elements, array $innerBlocks, DOMElement $sourceElement, bool $fieldBox = false, bool $formFrame = false): array
    {
        $wrappers = array_map(fn (DOMElement $element): array => $this->layoutShellWrapper($element, $fieldBox, $formFrame), $elements);
        $blockName = $this->session->requireGeneratedBlockRegistry()->blockName('layout-shell');
        $this->session->requireGeneratedBlockRegistry()->register(LayoutShellBlockGenerator::class, (new LayoutShellBlockGenerator())->definition($blockName));
        $block = $this->blocks->createBlock(
            $blockName,
            array('wrappers' => array_map(static fn (array $wrapper): array => array('tagName' => $wrapper['tagName'], 'attributes' => $wrapper['attributes']), $wrappers)),
            $innerBlocks,
            $sourceElement
        );
        // layout-shell's save function reads wrappers only, not className.
        // Source block creation can add projected selector carriers, so retain
        // those on the outer wrapper in both the save attributes and HTML.
        // The render filter restores the block's runtime attributes on its
        // root, so the outer wrapper does not save a second copy of one.
        if (isset($elements[0])) {
            $runtime = $block['attrs']['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] ?? array();
            $restored = $elements[0]->hasAttribute(CaptureEvidence::DEVICE_INLINE) && is_array($runtime)
                && $elements[0]->getAttribute(CaptureEvidence::DEVICE_INLINE) === ($runtime[CaptureEvidence::DEVICE_INLINE] ?? null)
                ? array(CaptureEvidence::DEVICE_INLINE)
                : array();
            $wrappers[0] = $this->layoutShellWrapper($elements[0], $fieldBox, $formFrame, (string) ($block['attrs']['className'] ?? ''), $restored);
            $block['attrs']['wrappers'][0]['attributes'] = $wrappers[0]['attributes'];
        }
        $opening = implode('', array_column($wrappers, 'opening'));
        $closing = implode('', array_reverse(array_column($wrappers, 'closing')));
        $block['innerHTML'] = $opening . $closing;
        $block['innerContent'] = array_merge(array($opening), array_fill(0, count($innerBlocks), null), array($closing));
        $block['_layout_shell_wrappers'] = $wrappers;

        return $block;
    }

    /**
     * One source element as a layout-shell wrapper: its tag, its static
     * attributes and its projected class list. A field box frames a provider
     * field that renders its own label, so a source `<label>` box becomes a
     * `div` (its tag marker class keeps label selectors matching). So does a
     * `<p>` around a form's field blocks, which it could not hold.
     *
     * @return array{tagName: string, attributes: array<string, mixed>, opening: string, closing: string}
     */
    /**
     * @param list<string> $omit Attributes the block restores on render.
     */
    private function layoutShellWrapper(DOMElement $element, bool $fieldBox = false, bool $formFrame = false, string $className = '', array $omit = array()): array
    {
        // The tag restatement is WrapperDecision's (#7471).
        $tagName = WrapperDecision::layoutShellWrapper($element, $fieldBox, $formFrame)['tagName'];
        $attributes = array_diff_key(SourceDom::htmlAttributes($element), array_flip($omit));
        if ($fieldBox && 'label' === strtolower($element->tagName)) {
            unset($attributes['for']);
        }
        // Every wrapper of the chain is a host, not only the outer one that
        // block creation gives its selector carriers.
        $className = SourceDom::mergeClassNames(
            $this->layoutShellClassName($element),
            $className,
            ...$this->session->authorSelectorProjectionState()->attributeStateProjectionMarkers($element->getNodePath() ?? '')
        );
        if ( 'div' === $tagName && 'p' === strtolower($element->tagName) ) {
            $className = SourceDom::mergeClassNames($className, FormFieldFrame::boxClass($element));
        }
        if ( '' === $className ) {
            unset($attributes['class']);
        } else {
            $attributes['class'] = $className;
        }
        foreach ( $attributes as $name => $value ) {
            $safe = SourceDom::safeSourceAttribute($element, $name, $value);
            if ( null === $safe || ! preg_match('/^[a-z_:][a-z0-9_.:-]*$/i', $name) ) {
                unset($attributes[$name]);
                continue;
            }
            $attributes[$name] = $safe;
            if ( LayoutShellBlockGenerator::isBooleanAttribute($name) ) {
                $attributes[$name] = true;
            }
        }
        $opening = '<' . $tagName;
        foreach ( $attributes as $name => $value ) {
            $opening .= true === $value
                ? ' ' . $name . '=""'
                : ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }
        $opening .= '>';

        return array(
            'tagName' => $tagName,
            'attributes' => $attributes,
            'opening' => $opening,
            'closing' => '</' . $tagName . '>',
        );
    }

    private function layoutShellClassName(DOMElement $element): string
    {
        $classes = array_values(array_filter(preg_split('/\s+/', $this->styleResolver->promotedClassName(SourceDom::attr($element, 'class'))) ?: array()));
        $tagMarker = $this->session->authorSelectorProjectionState()->tagMarker(strtolower($element->tagName));
        if ( '' !== $tagMarker ) {
            $classes[] = $tagMarker;
        }
        if (null !== WrapperDecision::layoutShellSourceClasses($element)) return SourceDom::mergeClassNames(SourceDom::attr($element, 'class'), implode(' ', $classes));
        $runtime = array();
        foreach ( $this->runtimeIslands->runtimeDomSelectorsForElement($element) as $selector ) {
            if ( str_starts_with($selector, '.') ) {
                $runtime[substr($selector, 1)] = true;
            }
        }
        foreach ( SourceDom::classNames($element) as $class ) {
            if ( null !== WrapperDecision::layoutShellRestatedClass($class, $runtime) ) {
                $classes[] = $class;
            }
        }

        return implode(' ', array_values(array_unique(array_filter($classes, static fn (string $class): bool => '' !== $class))));
    }
}
