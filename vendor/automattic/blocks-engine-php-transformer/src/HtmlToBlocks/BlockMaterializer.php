<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks;

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedChoiceGroupProjector;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedPanelClassProjector;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RuntimeIslandAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\TransformationProvenanceState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorViewportDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\Support\SourceAttribute;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;

/** Records source ownership and builds the final canonical block representation. */
final class BlockMaterializer
{
    /** Block metadata key holding source hooks a dynamic block renders for scripts. */
    public const RUNTIME_ATTRIBUTES_KEY = 'blocksEngineRuntimeAttributes';

    /** Native resting state that the render filter restores on the block root. */
    public const CORE_CARRIED_STATE_ATTRIBUTES = array('hidden', 'inert');

    /** Capture presentation hooks every native block root restores on render. */
    public const RESTORED_CAPTURE_ATTRIBUTES = array(CaptureEvidence::DEVICE_INLINE, CaptureEvidence::DEVICE_CLASS, CaptureEvidence::VIEWPORT_ENTRANCE, CaptureEvidence::RESPONSIVE_FRAGMENT, CaptureEvidence::TRANSFORM_TOGGLE, CaptureEvidence::TRANSFORM_TOGGLE_TRIGGER, CaptureEvidence::FIELD_REVEAL, CaptureEvidence::FIELD_REVEAL_TRIGGER, CapturedChoiceGroupProjector::SCROLLER_ATTRIBUTE, CapturedPanelClassProjector::ATTRIBUTE, CaptureEvidence::DIALOG_TRIGGER_LABEL);

    public function __construct(
        private readonly BlockFactory $blockFactory,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly AuthorViewportDeclarations $authorViewport
    ) {}

    private bool $selectedDocumentVisibility = false;

    /**
     * The state attributes an element's captured viewport entrance sets when
     * it plays, as the element carries them now. They are restored with the
     * entrance on the block root the runtime observes.
     *
     * @param array<string, string>|null $interactionAttributes
     * @return array<string, string>
     */
    public static function viewportEntranceStateAttributes(\DOMElement $element, ?array $interactionAttributes = null): array
    {
        if (! $element->hasAttribute(CaptureEvidence::VIEWPORT_ENTRANCE)) return array();
        $entrance = json_decode($element->getAttribute(CaptureEvidence::VIEWPORT_ENTRANCE), true);
        $attributes = array();
        foreach (array_keys(is_array($entrance) && is_array($entrance['attributes'] ?? null) ? $entrance['attributes'] : array()) as $attribute) {
            $attribute = (string) $attribute;
            if (SourceAttribute::isFoldRuntimeAttribute($attribute, $interactionAttributes) && $element->hasAttribute($attribute)) {
                $attributes[$attribute] = $element->getAttribute($attribute);
            }
        }
        return $attributes;
    }

    public function configureDeviceVisibility(bool $selectedDocumentVisibility): void
    {
        $this->selectedDocumentVisibility = $selectedDocumentVisibility;
    }

    /**
     * @param array<string, mixed>              $attrs
     * @param array<int, array<string, mixed>> $innerBlocks
     * @return array<string, mixed>
     */
    public function materialize(
        string $name,
        array $attrs,
        array $innerBlocks,
        ?SourceBlockMaterializationFacts $sourceFacts,
        TransformationProvenanceState $provenance
    ): array {
        $provenanceId = null;
        $runtimeOwned = false;
        if ( $sourceFacts instanceof SourceBlockMaterializationFacts ) {
            $this->recordPresentationSignal($name, $attrs, $sourceFacts, $provenance);
            $this->recordStructureSignal($name, $sourceFacts, $provenance);
            $runtimeOwned = $this->runtimeIslands->recordBlockRuntimeDomContract($sourceFacts->sourceElement, $name);
            $runtimeAttributes = $this->runtimeIslands->runtimeAttributesCarriedBy($sourceFacts->sourceElement, $name);
            // Capture presentation hooks survive independently of author runtime
            // targeting. The render filter restores them on native block roots.
            foreach (self::RESTORED_CAPTURE_ATTRIBUTES as $evidenceAttribute) {
                if ($sourceFacts->sourceElement->hasAttribute($evidenceAttribute)
                    && !(in_array($evidenceAttribute, array(CaptureEvidence::VIEWPORT_ENTRANCE, CaptureEvidence::FIELD_REVEAL_TRIGGER, CapturedPanelClassProjector::ATTRIBUTE, CaptureEvidence::DIALOG_TRIGGER_LABEL), true) && 'core/buttons' === $name && in_array(strtolower($sourceFacts->sourceElement->tagName), array('a', 'button'), true))) {
                    $runtimeAttributes[$evidenceAttribute] = $sourceFacts->sourceElement->getAttribute($evidenceAttribute);
                }
            }
            if (isset($runtimeAttributes[CaptureEvidence::DEVICE_INLINE])) {
                $runtimeAttributes[CaptureEvidence::DEVICE_INLINE] = $this->authorViewport->withUnstyledBordersStated($sourceFacts->sourceElement, $runtimeAttributes[CaptureEvidence::DEVICE_INLINE]);
            }
            // Keep the observation with native className for chrome comparison only.
            if ($sourceFacts->sourceElement->hasAttribute(CaptureEvidence::RUNTIME_STATE_CLASSES)) {
                $runtimeAttributes[CaptureEvidence::RUNTIME_STATE_CLASSES] = $sourceFacts->sourceElement->getAttribute(CaptureEvidence::RUNTIME_STATE_CLASSES);
            }
            $interactionAttributes = SourceAttribute::interactionAttributes($sourceFacts->sourceElement);
            $runtimeAttributes = ($interactionAttributes ?? array()) + $runtimeAttributes;
            foreach (self::viewportEntranceStateAttributes($sourceFacts->sourceElement, $interactionAttributes) as $attribute => $value) {
                $runtimeAttributes[$attribute] = $value;
            }
            // A synthetic paragraph is only a validity carrier. Its retained
            // anchor already owns the entrance evidence and live class tokens.
            if ('core/paragraph' === $name
                && str_contains((string) ($attrs['className'] ?? ''), 'blocks-engine-synthetic-paragraph')
                && preg_match('/^\s*<a\b[^>]*\s' . preg_quote(CaptureEvidence::VIEWPORT_ENTRANCE, '/') . '=/i', (string) ($attrs['content'] ?? ''))) {
                unset($runtimeAttributes[CaptureEvidence::VIEWPORT_ENTRANCE]);
            }
            // Restore native resting state on the front end, not in the editor.
            $element = $sourceFacts->sourceElement;
            foreach (self::CORE_CARRIED_STATE_ATTRIBUTES as $stateAttribute) {
                // core/tabs hides its unselected panels, so its tabs stay reachable.
                if ($element->hasAttribute($stateAttribute) && ! ('hidden' === $stateAttribute && 'core/tab-list' === $name)) {
                    $runtimeAttributes[$stateAttribute] = $element->getAttribute($stateAttribute);
                }
            }
            $operated = $element->hasAttribute('inert') || $element->hasAttribute(CaptureEvidence::TRANSFORM_TOGGLE_TRIGGER) || $element->hasAttribute(CapturedChoiceGroupProjector::SCROLLER_ATTRIBUTE);
            // Inert slides and closed dialogs keep their role, ARIA state and the
            // tabindex a script focuses them by once they open, and what turns a
            // card stays a named control. A row that choices scroll keeps its
            // name and its keyboard focus. Hidden Groups and
            // paragraphs keep ARIA so their names and live regions still work
            // when revealed, but do not take over a hidden dialog's role.
            if ($operated || ($element->hasAttribute('hidden') && in_array($name, array('core/group', 'core/paragraph'), true))) {
                foreach ($element->attributes ?? array() as $attribute) {
                    $attributeName = strtolower($attribute->nodeName);
                    if (self::isHiddenCarriedAriaAttribute($attributeName) || ($operated && in_array($attributeName, array('role', 'tabindex'), true))) {
                        $runtimeAttributes[$attributeName] ??= (string) $attribute->nodeValue;
                    }
                }
            }
            if ( array() !== $runtimeAttributes ) {
                $attrs['metadata'][self::RUNTIME_ATTRIBUTES_KEY] = $runtimeAttributes + ($attrs['metadata'][self::RUNTIME_ATTRIBUTES_KEY] ?? array());
            }
            $dropped = self::deviceDroppedInline($element);
            if ('' !== $dropped) $attrs['metadata'][RenderMetadataVocabulary::DEVICE_DROPPED_INLINE] = $dropped;
            $dependent = array_filter(array_keys($this->authorViewport->overlayDifferences($element)), static fn(string $property): bool => !str_starts_with($property, '--'));
            if (array() !== $dependent) {
                sort($dependent, SORT_STRING);
                $attrs['metadata'][RenderMetadataVocabulary::DEVICE_DEPENDENT_PROPERTIES] = implode(' ', $dependent);
            }
            if (str_starts_with($name, 'core/') && 'core/html' !== $name) {
                $attrs = $this->withDeviceVisibility($attrs, $sourceFacts->sourceElement);
                foreach ($this->deviceMarkedWrappers($sourceFacts->sourceElement) as $wrapper) $attrs = $this->withDeviceVisibility($attrs, $wrapper);
                $innerBlocks = $this->withoutRepeatedDeviceVisibility($innerBlocks, $attrs);
            }
            $provenanceId = $provenance->registerSource($sourceFacts->sourceEntry, $sourceFacts->startsHidden, $sourceFacts->wrapperHiddenAtCollapsedViewport);
            $provenance->recordSourceElement($provenanceId, $sourceFacts->sourceElement);
        }

        $block = $this->blockFactory->create($name, $attrs, $innerBlocks);
        if ( null !== $provenanceId ) {
            $block['_source_provenance_id'] = $provenanceId;
        }
        if ( $runtimeOwned ) {
            $block['_editability_runtime_owned'] = true;
        }
        if ( null !== $provenanceId
            && $sourceFacts instanceof SourceBlockMaterializationFacts
            && array() !== $sourceFacts->visualTopologyEvidence
        ) {
            $block['_editability_visual_owned'] = true;
            $provenance->addSourceEvidence($provenanceId, array( 'visual_topology_evidence' => $sourceFacts->visualTopologyEvidence ));
        }

        return $block;
    }

    /**
     * Native block attributes with the element's captured device visibility:
     * core block visibility, or a class where the document selects the device.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    public function withDeviceVisibility(array $attrs, \DOMElement $element): array
    {
        $viewports = EngineMarker::deviceViewportVisibility($element, $this->selectedDocumentVisibility);
        if (array() !== $viewports) {
            $attrs['metadata']['blockVisibility']['viewport'] = $viewports + ($attrs['metadata']['blockVisibility']['viewport'] ?? array());
        }
        $deviceClasses = EngineMarker::deviceVisibilityClasses($element, $this->selectedDocumentVisibility);
        if (array() !== $deviceClasses) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), implode(' ', $deviceClasses));
        }
        return $attrs;
    }

    /**
     * Ancestors with a device mark whose whole content is this element. Such a
     * link or wrapper often gets no block, and its mark would go with it.
     *
     * @return list<\DOMElement>
     */
    private function deviceMarkedWrappers(\DOMElement $element): array
    {
        $wrappers = array();
        for ($node = $element; $node->parentNode instanceof \DOMElement && ! in_array(strtolower($node->parentNode->tagName), array('body', 'html'), true); $node = $node->parentNode) {
            foreach ($node->parentNode->childNodes as $sibling) {
                if (! $sibling->isSameNode($node) && ($sibling instanceof \DOMElement || ($sibling instanceof \DOMText && '' !== trim($sibling->data)))) return $wrappers;
            }
            if (SourceDom::isDeviceVisibilityCarrier($node->parentNode)) $wrappers[] = $node->parentNode;
        }
        return $wrappers;
    }

    /**
     * A wrapper that did become a block hides its content itself: its one
     * child need not say so again.
     *
     * @param array<int, array<string, mixed>> $innerBlocks
     * @param array<string, mixed> $attrs
     * @return array<int, array<string, mixed>>
     */
    private function withoutRepeatedDeviceVisibility(array $innerBlocks, array $attrs): array
    {
        $child = 1 === count($innerBlocks) ? reset($innerBlocks) : null;
        if (! is_array($child) || ! is_array($child['attrs'] ?? null)) return $innerBlocks;
        $childAttrs = $child['attrs'];
        $repeated = array_filter(
            array_intersect(SourceDom::tokens((string) ($childAttrs['className'] ?? '')), SourceDom::tokens((string) ($attrs['className'] ?? ''))),
            static fn (string $class): bool => str_starts_with($class, EngineMarker::DEVICE_ONLY_CLASS_PREFIX) || str_starts_with($class, EngineMarker::DEVICE_HIDE_CLASS_PREFIX)
        );
        if (array() !== $repeated) {
            $childAttrs['className'] = implode(' ', array_diff(SourceDom::tokens((string) $childAttrs['className']), $repeated));
            if ('' === $childAttrs['className']) unset($childAttrs['className']);
        }
        $viewports = $childAttrs['metadata']['blockVisibility']['viewport'] ?? null;
        if (is_array($viewports) && $viewports == ($attrs['metadata']['blockVisibility']['viewport'] ?? null)) {
            unset($childAttrs['metadata']['blockVisibility']);
            if (array() === $childAttrs['metadata']) unset($childAttrs['metadata']);
        }
        if ($childAttrs === $child['attrs']) return $innerBlocks;
        // The saved markup names the class on the block's own root. Building the
        // block again would lose what only that markup holds, such as a link.
        $withoutClasses = static fn (mixed $html): mixed => array() === $repeated || ! is_string($html) ? $html : (string) preg_replace_callback(
            '/^(\s*<[a-z][^>]*?)(\sclass=")([^"]*)"/i',
            static function (array $root) use ($repeated): string {
                $classes = implode(' ', array_diff(SourceDom::tokens($root[3]), $repeated));
                return $root[1] . ('' === $classes ? '' : $root[2] . $classes . '"');
            },
            $html,
            1
        );
        $child['attrs'] = $childAttrs;
        if (isset($child['innerHTML'])) $child['innerHTML'] = $withoutClasses($child['innerHTML']);
        if (isset($child['innerContent'][0])) $child['innerContent'][0] = $withoutClasses($child['innerContent'][0]);
        return array(array_key_first($innerBlocks) => $child);
    }

    /**
     * Preset-capable properties the element's own inline style declares and
     * some device's captured inline style does not. The block's style also
     * carries values resolved from classes, so only the source can tell them.
     */
    private static function deviceDroppedInline(\DOMElement $element): string
    {
        $devices = json_decode($element->getAttribute(CaptureEvidence::DEVICE_INLINE), true);
        if (!is_array($devices)) return '';
        $declared = array_intersect_key(SourceDeclarations::inline($element), array_flip(array('color', 'background', 'background-color', 'font-size', 'font-family')));
        $dropped = array();
        foreach ($devices as $style) {
            if (is_string($style)) $dropped += array_diff_key($declared, SourceDeclarations::parse($style));
        }
        ksort($dropped);
        return implode(' ', array_keys($dropped));
    }

    /** `aria-*` supported by the render filter alongside hidden or inert state. */
    public static function isHiddenCarriedAriaAttribute(string $name): bool
    {
        return 1 === preg_match('/^aria-[a-z]+$/D', $name);
    }

    /** @param array<string, mixed> $attrs */
    private function recordPresentationSignal(
        string $blockName,
        array $attrs,
        SourceBlockMaterializationFacts $facts,
        TransformationProvenanceState $provenance
    ): void {
        $signals = array_intersect_key($attrs, array_flip(array( 'className', 'style', 'layout' )));
        $signals = array_filter($signals, static fn ($value): bool => is_array($value) ? array() !== $value : '' !== trim((string) $value));
        if ( array() === $signals ) {
            return;
        }

        $provenance->recordPresentationSignal(array(
            'block_name'        => $blockName,
            'tag'               => $facts->sourceTag,
            'selector'          => $facts->sourceSelector,
            'signals'           => $signals,
            'source_attributes' => array_intersect_key($facts->sourceAttributes, array_flip(array( 'class', 'style', 'data-layout', 'data-wp-layout' ))),
        ));
    }

    private function recordStructureSignal(
        string $blockName,
        SourceBlockMaterializationFacts $facts,
        TransformationProvenanceState $provenance
    ): void {
        if ( array() === $facts->structureSignals ) {
            return;
        }

        $provenance->recordStructureSignal(array(
            'block_name'        => $blockName,
            'tag'               => $facts->sourceTag,
            'selector'          => $facts->sourceSelector,
            'signals'           => $facts->structureSignals,
            'source_attributes' => array_intersect_key($facts->sourceAttributes, array_flip(array( 'class', 'id', 'role', 'style', 'data-layout', 'data-wp-layout' ))),
        ));
    }
}
