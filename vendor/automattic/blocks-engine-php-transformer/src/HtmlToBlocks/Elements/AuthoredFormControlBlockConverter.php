<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredInputBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredLabelBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredSelectBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredTextareaBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ButtonLabelColorGuard;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CommentTextRunBoundaries;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NativeControlState;
use Automattic\BlocksEngine\PhpTransformer\Support\RequestToken;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\Support\SourceAttribute;
use Closure;
use DOMElement;
use DOMText;

/** Converts native input, select, textarea, and button controls into editable block representations. */
final class AuthoredFormControlBlockConverter
{
    /** The elements an icon-drawn control composes its glyphs and label from. */
    private const ICON_BOX_TAGS = array('div', 'span', 'i', 'b', 'em', 'strong', 'small');

    /** @var Closure(DOMElement): string */
    private readonly Closure $richTextLabelContent;
    /** @var Closure(DOMElement): string */
    private readonly Closure $editableLabelContent;

    /**
     * @param Closure(DOMElement): array<string, mixed>                                                     $authoredPresentationDeclarations
     * @param Closure(DOMElement): ?DOMElement                                                               $projectSourceTags
     * @param (Closure(DOMElement): ?DOMElement)|null                                                        $projectRuntimeControlContent
     * @param (Closure(DOMElement, bool=): ?array<string, mixed>)|null                                       $materializeControlArtwork
     * @param Closure(DOMElement): string|null                                                                $richTextLabelContent
     * @param Closure(DOMElement): string|null                                                                $editableLabelContent
     * @param (Closure(DOMElement): ?array<string, mixed>)|null                                              $lowerNativeButton
     * @param (Closure(DOMElement): string)|null                                                             $userAgentTextClasses
     */
    public function __construct(
        private readonly FormControlMetadataBuilder $metadataBuilder,
        private readonly Closure $authoredPresentationDeclarations,
        private readonly ElementPresentationResolver $presentation,
        private readonly SourceBlockCreator $createBlock,
        private readonly HtmlTransformerSession $session,
        private readonly Runtime $runtime,
        private readonly Closure $projectSourceTags,
        ?Closure $richTextLabelContent = null,
        ?Closure $editableLabelContent = null,
        private readonly ?WrapperCoalescer $wrapperCoalescer = null,
        private readonly ?Closure $controlTextColor = null,
        private readonly ?Closure $projectRuntimeControlContent = null,
        private readonly ?Closure $materializeControlArtwork = null,
        private readonly ?Closure $lowerNativeButton = null,
        private readonly ?Closure $userAgentTextClasses = null
    ) {
        $this->richTextLabelContent = $richTextLabelContent ?? static fn (DOMElement $label): string => '';
        $this->editableLabelContent = $editableLabelContent ?? $this->richTextLabelContent;
    }

    /** A label's inline rich text without the controls it wraps. */
    public function labelMarkup(DOMElement $label): string
    {
        return ($this->richTextLabelContent)($label);
    }

    public function labelContent(DOMElement $label): string
    {
        $content = ($this->editableLabelContent)($label);
        if ( '' === $content ) {
            return $this->runtime->escapeHtml($this->metadataBuilder->labelText($label));
        }
        // Label content is RichText: source comments become editor chips, but
        // the text-run boundaries they make still shape the text.
        return str_contains($content, '<!--') ? CommentTextRunBoundaries::apply($content) : $content;
    }

    /** Keep an explicit external association, or a native form's unassociated label host. */
    public function label(DOMElement $label, bool $preserveHost = false): ?array
    {
        if (!FormControlClassifier::isExternalAssociatedLabel($label)) {
            return null;
        }
        $generator = new AuthoredLabelBlockGenerator();
        $projected = ($this->projectSourceTags)($label) ?? $label;
        $attrs = array_filter(array(
            'htmlFor' => SourceDom::attr($label, 'for'),
            'id' => SourceDom::attr($label, 'id'),
            'className' => $this->hostClassName($label, SourceDom::attr($projected, 'class')),
            'style' => SourceDom::attr($label, 'style'),
            'content' => $this->labelContent($label),
            'sourceAttributes' => SourceAttribute::staticAttributes(SourceDom::htmlAttributes($label), array_values(AuthoredLabelBlockGenerator::HOST_ATTRIBUTES)),
        ), static fn (mixed $value): bool => is_array($value) ? array() !== $value : '' !== $value);
        if (! $preserveHost && FormControlClassifier::isDanglingCaptionLabel($label)) {
            // Caption text, not an association: the caption is the core
            // paragraph's own box, carrying the label's classes and its text as
            // core RichText (a <label> inside RichText is structural markup the
            // editor cannot edit). It keeps the source label's box: an inline
            // label stays an inline carrier, so its line box is still its
            // parent's strut, not the label's own (often smaller,
            // `leading-none`) line height; a label the author made a block
            // keeps a block box.
            $box = $this->labelIsInline($label) ? '' : ' ' . SourceBlockAttributeProjector::SOURCE_BOX_PARAGRAPH_CLASS;
            return $this->createBlock->createBlock('core/paragraph', array_filter(array(
                'className' => SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . $box),
                'anchor' => (string) ($attrs['id'] ?? ''),
                'content' => (string) ($attrs['content'] ?? ''),
            ), static fn (string $value): bool => '' !== $value), array(), $label);
        }
        if (! $preserveHost && isset($attrs['htmlFor']) && ! isset($attrs['style']) && ! isset($attrs['sourceAttributes']) && $this->labelsCoreControl($label)) {
            // The control is a core block whose theme renderer publishes it
            // native, so its label is core RichText too. It stays its own
            // sibling box (author CSS sees the label and the control as two
            // boxes, as in the source) and keeps the source box like a
            // caption; the theme publishes it as the source `<label for>`,
            // so the control keeps its accessible name.
            $box = $this->labelIsInline($label) ? '' : ' ' . SourceBlockAttributeProjector::SOURCE_BOX_PARAGRAPH_CLASS;
            return $this->createBlock->createBlock('core/paragraph', array_filter(array(
                'className' => SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), SourceBlockAttributeProjector::SYNTHETIC_PARAGRAPH_CLASS . $box),
                'anchor' => (string) ($attrs['id'] ?? ''),
                'content' => (string) ($attrs['content'] ?? ''),
                'metadata' => array(RenderMetadataVocabulary::LABEL_FOR => (string) $attrs['htmlFor']),
            ), static fn (string|array $value): bool => '' !== $value), array(), $label);
        }
        // Explicitly associated labels carrying static data predicates are
        // native CSS subjects. Keep the existing projection for other labels.
        $hasStaticData = false;
        foreach ( array_keys($attrs['sourceAttributes'] ?? array()) as $name ) {
            if ( str_starts_with($name, 'data-') ) {
                $hasStaticData = true;
                break;
            }
        }
        $tagMarker = $this->session->authorSelectorProjectionState()->tagMarker('label');
        if ( $hasStaticData && isset($attrs['htmlFor'], $attrs['className']) && '' !== $tagMarker ) {
            $classes = preg_split('/[\t\n\f\r ]+/', $attrs['className'], -1, PREG_SPLIT_NO_EMPTY) ?: array();
            $attrs['className'] = implode(' ', array_diff($classes, array( $tagMarker )));
            if ( '' === $attrs['className'] ) {
                unset($attrs['className']);
            }
        }
        $path = $label->getNodePath() ?? '';
        $projections = $this->session->authorSelectorProjectionState();
        $attrs['className'] = implode(' ', array_diff(
            SourceDom::tokens($attrs['className'] ?? ''),
            array_diff($projections->attributeStateProjectionMarkers($path), $projections->attributeStateProjectionMarkersForHost($path, AuthoredLabelBlockGenerator::carries(...)))
        ));
        if ( '' === $attrs['className'] ) {
            unset($attrs['className']);
        }
        $markup = $generator->markup($attrs);
        $registry = $this->session->requireGeneratedBlockRegistry();
        $registry->register(AuthoredLabelBlockGenerator::class, $generator->definition($registry->namespace()));
        return BlockFactory::leaf($registry->blockName(AuthoredLabelBlockGenerator::LOCAL_NAME), $attrs, $markup);
    }

    /**
     * A generated host keeps only the attributes its block declares. The
     * attribute-state classes stand in for the ones an author selector tests.
     */
    private function hostClassName(DOMElement $source, string $className): string
    {
        return SourceDom::mergeClassNames(
            $className,
            ...$this->session->authorSelectorProjectionState()->attributeStateProjectionMarkers($source->getNodePath() ?? '')
        );
    }

    /**
     * A label folded into its control's host is still the subject of rewritten
     * `label` rules, so it carries the label marker those rules select.
     */
    private function foldedLabelClassName(DOMElement $label): string
    {
        return $this->hostClassName($label, SourceDom::mergeClassNames(
            SourceDom::attr($label, 'class'),
            $this->session->authorSelectorProjectionState()->tagMarker('label')
        ));
    }

    /**
     * Whether the label's `for` names a captured control that lowers to a
     * core block: a textarea (core/preformatted), a select (core/list) or a
     * text-entry input at its default state (core/search).
     */
    private function labelsCoreControl(DOMElement $label): bool
    {
        $document = $label->ownerDocument;
        $for = SourceDom::attr($label, 'for');
        if (null === $document || '' === $for) {
            return false;
        }
        $target = (new \DOMXPath($document))->query('//*[@id = ' . SourceDom::xpathLiteral($for) . ']')?->item(0);
        if (! $target instanceof DOMElement) {
            return false;
        }
        $state = NativeControlState::attributes($target);
        if (null === $state) {
            return false;
        }
        if ('input' !== strtolower($target->tagName)) {
            return in_array(strtolower($target->tagName), array('textarea', 'select'), true);
        }
        return in_array(FormControlClassifier::controlType($target), RenderMetadataVocabulary::NATIVE_TEXT_INPUT_TYPES, true)
            && ! array_key_exists('initialValue', $state) && ! array_key_exists('initialChecked', $state) && empty($state['indeterminate']);
    }

    /** A label whose display the source never changes from the UA's inline. */
    private function labelIsInline(DOMElement $label): bool
    {
        return $this->presentation->conditionalStyle()->declaredPresentation($label, 'display')->isEmpty()
            || $this->presentation->conditionalStyle()->hasPropertyValueAtEveryViewport($label, 'display', 'inline');
    }

    /**
     * @param bool $runtimeTarget The control is a script's DOM target: it stays native and keeps
     *                            the data-* hooks and the id the script finds it by.
     * @return array<string, mixed>|null
     */
    public function select(DOMElement $select, bool $forceNative = false, ?DOMElement $labelElement = null, bool $runtimeTarget = false, bool $allowEmpty = false): ?array
    {
        $state = NativeControlState::attributes($select);
        $forceNative = $forceNative || $runtimeTarget || null !== $state;
        $label = $this->metadataBuilder->readableLabel($select);
        $this->session->transformationEvidenceState()->recordFormControlEcho($label);
        $options = $this->metadataBuilder->options($select);
        if ( array() === $options && null === $state && !$allowEmpty ) {
            return null;
        }

        // Class/id presence alone does not justify a generated native block;
        // require authored presentation proven by the resolved cascade.
        if ( ! $forceNative && array() === ($this->authoredPresentationDeclarations)($select) ) {
            $optionBlocks = array();
            foreach ( $options as $option ) {
                $optionLabel = trim((string) ($option['label'] ?? ''));
                if ( '' === $optionLabel ) {
                    continue;
                }
                if ( true === ($option['selected'] ?? false) ) {
                    $optionLabel .= ' (selected)';
                }
                $this->session->transformationEvidenceState()->recordFormControlEcho($optionLabel);
                $optionBlocks[] = $this->createBlock->createBlock('core/list-item', array( 'content' => $this->runtime->escapeHtml($optionLabel) ));
            }

            return $this->createBlock->createBlock('core/group', $this->presentation->presentationAttributes($select), array(
                $this->createBlock->createBlock('core/paragraph', array( 'content' => $this->runtime->escapeHtml($label) ), array(), $select),
                $this->createBlock->createBlock('core/list', array(), $optionBlocks, $select),
            ), $select);
        }

        $attrs = array_filter(array(
            'id' => SourceDom::attr($select, 'id'),
            'name' => SourceDom::attr($select, 'name'),
            'form' => SourceDom::attr($select, 'form'),
            'multiple' => $select->hasAttribute('multiple'),
            'size' => SourceDom::attr($select, 'size'),
            'dataAttributes' => $runtimeTarget || null !== $state ? $this->dataAttributes($select) : array(),
            'ariaLabel' => SourceDom::attr($select, 'aria-label'),
            'ariaLabelledby' => SourceDom::attr($select, 'aria-labelledby'),
            'placeholder' => SourceDom::attr($select, 'placeholder'),
            'className' => SourceDom::attr($select, 'class'),
            'style' => SourceDom::attr($select, 'style'),
            'options' => $options,
            'selectedSummary' => $this->selectedOptionSummary($options),
            'label' => $labelElement instanceof DOMElement ? $this->metadataBuilder->labelText($labelElement) : ($this->metadataBuilder->precedingLabel($select)['text'] ?? ''),
            'labelMarkup' => $labelElement instanceof DOMElement ? ($this->richTextLabelContent)($labelElement) : '',
            'labelClassName' => $labelElement instanceof DOMElement ? $this->foldedLabelClassName($labelElement) : '',
            'labelStyle' => $labelElement instanceof DOMElement ? SourceDom::attr($labelElement, 'style') : '',
            'required' => $select->hasAttribute('required'),
            'disabled' => $select->hasAttribute('disabled'),
        ), static fn (mixed $value): bool => is_array($value) ? array() !== $value : '' !== $value);
        $attrs = array_replace($attrs, $state ?? array());
        // Capture-backed controls have an explicit state contract for the core
        // option-list renderer. Ordinary authored controls must keep their saved
        // native markup (including form submission and source CSS topology).
        if (null !== $state) {
            return $this->nativeSelect($attrs, $select);
        }
        $generator = new AuthoredSelectBlockGenerator();
        $registry = $this->session->requireGeneratedBlockRegistry();
        $registry->register(AuthoredSelectBlockGenerator::class, $generator->definition($registry->namespace()));
        $markup = $generator->markup($attrs);
        // The theme restores each device's own look on the select, as on any block.
        foreach (array(CaptureEvidence::DEVICE_INLINE, CaptureEvidence::DEVICE_CLASS) as $evidence) {
            if ($select->hasAttribute($evidence)) $attrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY][$evidence] = $select->getAttribute($evidence);
        }
        return array(
            'blockName' => $registry->blockName(AuthoredSelectBlockGenerator::LOCAL_NAME),
            'attrs' => $attrs,
            'innerBlocks' => array(),
            'innerHTML' => $markup,
            'innerContent' => array($markup),
            '_source_anchor_selector' => SourceDom::elementSelector($select),
        );
    }

    public function listbox(DOMElement $trigger, ?DOMElement $panel = null): ?array
    {
        if (!$panel instanceof DOMElement) {
            $key = trim(SourceDom::attr($trigger, CaptureEvidence::LISTBOX_TRIGGER));
            $document = $trigger->ownerDocument;
            if ('' === $key || !$document instanceof \DOMDocument) {
                return null;
            }
            foreach ($document->getElementsByTagName('*') as $candidate) {
                if ($candidate instanceof DOMElement
                    && $candidate->getAttribute(CaptureEvidence::LISTBOX_PANEL) === $key) {
                    $panel = $candidate;
                    break;
                }
            }
        }
        if (!$panel instanceof DOMElement) {
            return null;
        }
        $triggerLabel = trim(preg_replace('/\s+/', ' ', $trigger->textContent ?? '') ?? '');
        $options = array();
        foreach ($panel->getElementsByTagName('*') as $option) {
            if (!$option instanceof DOMElement || 'option' !== strtolower($option->getAttribute('role'))) {
                continue;
            }
            $label = trim(preg_replace('/\s+/', ' ', $option->textContent ?? '') ?? '');
            if ('' === $label) {
                continue;
            }
            $value = $option->getAttribute('data-value');
            $value = '' === $value ? $label : $value;
            $options[] = array(
                'label' => $label,
                'value' => $value,
                'selected' => 'true' === strtolower(trim($option->getAttribute('aria-selected'))) || $label === $triggerLabel,
                'disabled' => 'true' === strtolower(trim($option->getAttribute('aria-disabled'))),
            );
        }
        if (array() === $options) {
            return null;
        }
        $selected = array_values(array_filter($options, static fn (array $option): bool => !empty($option['selected'])));
        if (array() === $selected && '' !== $triggerLabel && !in_array($triggerLabel, array_column($options, 'label'), true)) {
            array_unshift($options, array('label' => $triggerLabel, 'value' => '', 'selected' => true, 'disabled' => true, 'placeholder' => true));
        }
        $attrs = array_filter(array(
            'id' => SourceDom::attr($trigger, 'id'),
            'name' => SourceDom::attr($trigger, 'name'),
            'ariaLabel' => SourceDom::attr($trigger, 'aria-label'),
            'className' => SourceDom::attr($trigger, 'class'),
            'style' => SourceDom::attr($trigger, 'style'),
            'options' => $options,
            'placeholder' => $triggerLabel,
        ), static fn (mixed $value): bool => is_array($value) ? array() !== $value : '' !== $value);
        $control = $this->nativeSelect($attrs, $trigger);
        return $this->createBlock->createBlock('core/group', array('className' => 'blocks-engine-authored-select-wrapper'), array($control), null);
    }

    /**
     * Core list items own editable option labels and ordering. Native semantics
     * are metadata, consumed by the theme renderer instead of a companion block.
     * @param array<string, mixed> $attrs
     */
    private function nativeSelect(array $attrs, DOMElement $source): array
    {
        $items = array();
        foreach ($attrs['options'] ?? array() as $option) {
            $label = (string) ($option['label'] ?? '');
            unset($option['label']);
            $items[] = $this->createBlock->createBlock('core/list-item', array(
                'content' => $this->runtime->escapeHtml($label),
                'metadata' => array('blocksEngineSelectOption' => $option),
            ));
        }
        unset($attrs['options'], $attrs['selectedSummary']);
        return $this->createBlock->createBlock('core/list', array(
            'metadata' => array('blocksEngineSelect' => $attrs),
        ), $items, $source);
    }

    /**
     * Return a compact native input only when the resolved cascade proves
     * authored presentation that a readable paragraph cannot retain.
     *
     * @return array<string, mixed>|null
     */
    public function input(DOMElement $input, ?DOMElement $label = null, bool $preserveDataAttributes = false, bool $forceNative = false): ?array
    {
        $state = NativeControlState::attributes($input);
        // Keep input-specific semantics and runtime ownership on authored inputs.
        $canLowerButton = null !== $this->lowerNativeButton && null === $state && null === $label && ! $preserveDataAttributes
            && FormControlClassifier::isNativeButton($input);
        if ( $canLowerButton || (!$forceNative && null === $state) ) {
            $hasPresentation = array() !== ($this->authoredPresentationDeclarations)($input);
            if ( ! $hasPresentation && ! $forceNative ) return null;
            if ( $hasPresentation && $canLowerButton && $this->canLowerInputButton($input) ) {
                $button = ($this->lowerNativeButton)($input);
                if ( null !== $button ) return $button;
            }
        }

        $isImage = 'image' === FormControlClassifier::controlType($input);
        $indicator = in_array(strtolower($input->tagName), array('progress', 'meter', 'output'), true);
        $attrs = array_filter(array(
            'tagName' => $indicator ? strtolower($input->tagName) : '',
            'fallbackText' => $indicator ? $input->textContent : '',
            'indicatorAttributes' => $indicator ? SourceAttribute::staticAttributes(SourceDom::htmlAttributes($input), array('id', 'class', 'style', 'value', 'min', 'max', 'aria-label')) : array(),
            'type' => $indicator ? '' : FormControlClassifier::controlType($input),
            'id' => SourceDom::attr($input, 'id'),
            'name' => SourceDom::attr($input, 'name'),
            'form' => SourceDom::attr($input, 'form'),
            'value' => SourceDom::attr($input, 'value'),
            'placeholder' => SourceDom::attr($input, 'placeholder'),
            'ariaLabel' => SourceDom::attr($input, 'aria-label'),
            'className' => $this->hostClassName($input, SourceDom::attr($input, 'class')),
            'style' => SourceDom::attr($input, 'style'),
            'min' => SourceDom::attr($input, 'min'),
            'max' => SourceDom::attr($input, 'max'),
            'low' => $indicator ? SourceDom::attr($input, 'low') : '',
            'high' => $indicator ? SourceDom::attr($input, 'high') : '',
            'optimum' => $indicator ? SourceDom::attr($input, 'optimum') : '',
            'step' => SourceDom::attr($input, 'step'),
            // The visible character count sizes an unstyled text field.
            'size' => $indicator ? '' : SourceDom::attr($input, 'size'),
            // An image submit is painted by its picture; without it the control has no face.
            'src' => $isImage ? SourceDom::attr($input, 'src') : '',
            'alt' => $isImage ? SourceDom::attr($input, 'alt') : '',
            'width' => $isImage ? SourceDom::attr($input, 'width') : '',
            'height' => $isImage ? SourceDom::attr($input, 'height') : '',
            'title' => $isImage ? SourceDom::attr($input, 'title') : '',
            'required' => $input->hasAttribute('required'),
            'disabled' => $input->hasAttribute('disabled'),
            'readOnly' => $input->hasAttribute('readonly'),
            'checked' => $input->hasAttribute('checked'),
            'dataAttributes' => $preserveDataAttributes || null !== $state ? $this->dataAttributes($input) : array(),
            'label' => $label instanceof DOMElement ? $this->metadataBuilder->labelText($label) : ($this->metadataBuilder->precedingLabel($input)['text'] ?? ''),
            'labelMarkup' => $label instanceof DOMElement ? ($this->richTextLabelContent)($label) : '',
            'labelId' => $label instanceof DOMElement ? SourceDom::attr($label, 'id') : '',
            'labelAfterControl' => $label instanceof DOMElement && $this->inputBeforeCaption($input, $label),
            'labelClassName' => $label instanceof DOMElement ? $this->foldedLabelClassName($label) : '',
            'labelStyle' => $label instanceof DOMElement ? SourceDom::attr($label, 'style') : '',
        ), static fn (mixed $value): bool => is_array($value) ? array() !== $value : (is_bool($value) ? $value : '' !== $value));
        // The space between a box to tick and its caption is drawn, so it stays in the label.
        if ( !empty($attrs['labelAfterControl']) && in_array($attrs['type'] ?? '', array('checkbox', 'radio'), true)
            && $input->nextSibling instanceof \DOMText && 1 === preg_match('/^\s/', $input->nextSibling->data) ) {
            $attrs['labelMarkup'] = ' ' . ($attrs['labelMarkup'] ?? $this->runtime->escapeHtml((string) ($attrs['label'] ?? '')));
        }
        // A hidden token the server issued for the captured page view is spent.
        // The field stays; publishing its value would serve every visitor one
        // capture's token.
        $attrs = RequestToken::withoutControlValue(array_replace($attrs, $state ?? array()));
        // A captured text-entry field whose default is its current state has an
        // editable core text surface, like captured selects: the theme renders it native.
        if (null !== $state && !$indicator) {
            $native = $this->nativeTextInput($attrs, $input);
            if (null !== $native) {
                return $native;
            }
        }
        $generator = new AuthoredInputBlockGenerator();
        $registry = $this->session->requireGeneratedBlockRegistry();
        $registry->register(AuthoredInputBlockGenerator::class, $generator->definition($registry->namespace()));
        $markup = $generator->markup($attrs);

        return array(
            'blockName' => $registry->blockName(AuthoredInputBlockGenerator::LOCAL_NAME),
            'attrs' => $attrs,
            'innerBlocks' => array(),
            'innerHTML' => $markup,
            'innerContent' => array( $markup ),
            '_source_anchor_selector' => SourceDom::elementSelector($input),
        );
    }

    private function canLowerInputButton(DOMElement $input): bool
    {
        // An omitted/empty value can trigger a localized UA label which a
        // RichText button cannot reproduce.
        if ( '' === trim($input->getAttribute('value')) ) return false;
        foreach ( $input->attributes as $attribute ) {
            if ( ! in_array(strtolower($attribute->nodeName), array( 'type', 'value', 'id', 'class', 'style', BoxTree::NODE_ATTRIBUTE ), true) ) return false;
        }
        $form = SourceDom::ancestorElement($input, 'form');
        // Unresolved choice forms disable their authored controls as a group.
        return null === $this->metadataBuilder->associatedLabel($input)
            && (null === $form || 'choice_submission' !== FormBuildScope::remember(
                $form,
                'input_button_form_intent',
                array(),
                static fn (): string => FormRuntimeRequirementAnalyzer::formIntent($form)
            ));
    }

    /**
     * Core search is the core block whose editor surface is a text field: its
     * placeholder and label are edited with core tools, and the editor canvas
     * shows a field where the front end does, not body text. Native semantics
     * (type, name, constraints, value, label wrapper) are metadata, consumed
     * by the theme renderer instead of a companion block.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>|null
     */
    private function nativeTextInput(array $attrs, DOMElement $input): ?array
    {
        if (!in_array($attrs['type'] ?? '', RenderMetadataVocabulary::NATIVE_TEXT_INPUT_TYPES, true) || array_key_exists('initialValue', $attrs) || array_key_exists('initialChecked', $attrs) || !empty($attrs['indeterminate'])) {
            return null;
        }
        $placeholder = (string) ($attrs['placeholder'] ?? '');
        $label = (string) ($attrs['labelMarkup'] ?? '');
        $label = '' !== $label ? $label : $this->runtime->escapeHtml((string) ($attrs['label'] ?? ''));
        unset($attrs['placeholder'], $attrs['checked'], $attrs['indeterminate'], $attrs['labelMarkup']);
        foreach (array('minLength' => 'minlength', 'maxLength' => 'maxlength', 'pattern' => 'pattern', 'autocomplete' => 'autocomplete', 'inputMode' => 'inputmode') as $key => $name) {
            if ($input->hasAttribute($name)) {
                $attrs[$key] = $input->getAttribute($name);
            }
        }

        return $this->createBlock->createBlock('core/search', array_filter(array(
            'label' => $label,
            'showLabel' => '' !== $label,
            'placeholder' => $placeholder,
            'buttonPosition' => 'no-button',
            'metadata' => array('blocksEngineInput' => $attrs),
        ), static fn (mixed $value): bool => '' !== $value), array(), $input);
    }

    private function inputBeforeCaption(DOMElement $input, DOMElement $label): bool
    {
        if (!$input->parentNode?->isSameNode($label)) return false;
        foreach ($label->childNodes as $child) {
            if ($child instanceof \DOMText && '' === trim($child->textContent)) continue;
            return $child->isSameNode($input);
        }
        return false;
    }

    /**
     * Return a compact native textarea on the same terms as `input()`: a
     * multiline control the source styles has no readable prose equivalent,
     * because a paragraph keeps neither the entry field nor its authored height.
     *
     * @return array<string, mixed>|null
     */
    public function textarea(DOMElement $textarea, ?DOMElement $label = null, bool $forceNative = false, bool $preserveDataAttributes = false): ?array
    {
        $state = NativeControlState::attributes($textarea);
        $forceNative = $forceNative || null !== $state;
        if ( ! $forceNative && array() === ($this->authoredPresentationDeclarations)($textarea) ) {
            return null;
        }

        $attrs = array_filter(array(
            'id' => SourceDom::attr($textarea, 'id'),
            'name' => SourceDom::attr($textarea, 'name'),
            'form' => SourceDom::attr($textarea, 'form'),
            'dataAttributes' => $preserveDataAttributes || null !== $state ? $this->dataAttributes($textarea) : array(),
            // libxml keeps the newline that the HTML parser drops right after
            // `<textarea>`; the model holds the browser's default value.
            'value' => preg_replace('/^(?:\r\n?|\n)/', '', $textarea->textContent ?? '', 1),
            'placeholder' => SourceDom::attr($textarea, 'placeholder'),
            'ariaLabel' => SourceDom::attr($textarea, 'aria-label'),
            'className' => SourceDom::attr($textarea, 'class'),
            'style' => SourceDom::attr($textarea, 'style'),
            'rows' => SourceDom::attr($textarea, 'rows'),
            'cols' => SourceDom::attr($textarea, 'cols'),
            'maxLength' => SourceDom::attr($textarea, 'maxlength'),
            'minLength' => null !== $state ? SourceDom::attr($textarea, 'minlength') : '',
            'required' => $textarea->hasAttribute('required'),
            'disabled' => $textarea->hasAttribute('disabled'),
            'readOnly' => $textarea->hasAttribute('readonly'),
            'label' => $label instanceof DOMElement ? $this->metadataBuilder->labelText($label) : ($this->metadataBuilder->precedingLabel($textarea)['text'] ?? ''),
            'labelMarkup' => $label instanceof DOMElement ? ($this->richTextLabelContent)($label) : '',
            'labelClassName' => $label instanceof DOMElement ? $this->foldedLabelClassName($label) : '',
            'labelStyle' => $label instanceof DOMElement ? SourceDom::attr($label, 'style') : '',
        ), static fn (mixed $value): bool => is_array($value) ? array() !== $value : (is_bool($value) ? $value : '' !== $value));
        $attrs = array_replace($attrs, $state ?? array());
        // Capture-backed controls have an explicit state contract for the core
        // preformatted renderer. Ordinary authored controls keep their saved
        // native markup (including form submission and source CSS topology).
        if (null !== $state) {
            return $this->nativeTextarea($attrs, $textarea);
        }
        $generator = new AuthoredTextareaBlockGenerator();
        $registry = $this->session->requireGeneratedBlockRegistry();
        $registry->register(AuthoredTextareaBlockGenerator::class, $generator->definition($registry->namespace()));
        $markup = $generator->markup($attrs);

        return BlockFactory::leaf($registry->blockName(AuthoredTextareaBlockGenerator::LOCAL_NAME), $attrs, $markup);
    }

    /**
     * A core preformatted block owns the editable default text: like the
     * control it keeps the value's line breaks, and the editor canvas does not
     * show the entry field as a prose paragraph the front end never renders.
     * Native semantics are metadata, consumed by the theme renderer instead of
     * a companion block.
     * @param array<string, mixed> $attrs
     */
    private function nativeTextarea(array $attrs, DOMElement $source): array
    {
        // `value` stays as the captured default (it keeps the metadata an
        // object); the renderer reads the saved block text instead. Line
        // breaks are `<br>`, so a leading one survives the `<pre>` parser.
        $value = (string) ($attrs['value'] ?? '');
        $content = str_replace(array("\r\n", "\r", "\n"), '<br>', $this->runtime->escapeHtml(str_replace(array("\r\n", "\r"), "\n", $value)));
        return $this->createBlock->createBlock('core/preformatted', array_filter(array(
            'content' => $content,
            'metadata' => array('blocksEngineTextarea' => $attrs),
        ), static fn (mixed $value): bool => '' !== $value), array(), $source);
    }

    /**
     * Return an editable native form action. Plain labels use core/button's
     * native button tag in a box published as the control itself, so relative
     * sizes keep their containing block. Controls needing unsupported
     * attributes retain the authored representation.
     *
     * @return array<string, mixed>|null
     */
    public function button(DOMElement $button, bool $forceNative = false): ?array
    {
        if ( ! $forceNative && array() === ($this->authoredPresentationDeclarations)($button) ) {
            return null;
        }

        // Core/button supports native form actions. Plain labels do not need
        // a companion merely because their source has authored presentation.
        // Let the normal source projection own the wrapper/control selectors.
        if ($this->hasPlainCoreButtonLabel($button)) {
            return $this->plainCoreButton($button);
        }

        $this->session->authorSelectorProjectionState()->recordAuthoredControlCandidate($button);
        $generator = new AuthoredButtonBlockGenerator();
        $registry = $this->session->requireGeneratedBlockRegistry();
        $registry->register(AuthoredButtonBlockGenerator::class, $generator->definition($registry->namespace()));
        $type = FormControlClassifier::controlType($button);
        if ( ! in_array($type, array( 'button', 'reset', 'submit' ), true) ) {
            $type = 'submit';
        }
        $projected = $this->projectedControlContent($button);
        $contentParts = AuthoredButtonBlockGenerator::contentParts($projected);
        $text = trim(preg_replace('/\\s+/', ' ', $button->textContent ?? '') ?? '');
        $attrs = array_filter(array(
            'type' => $type,
            'id' => SourceDom::attr($button, 'id'),
            'name' => SourceDom::attr($button, 'name'),
            'ariaLabel' => SourceDom::attr($button, 'aria-label'),
            'className' => SourceDom::mergeClassNames(SourceDom::attr($button, 'class'), $this->surroundingTextColorClass($button)),
            'style' => SourceDom::attr($button, 'style'),
            'text' => '' === $text && array() !== $contentParts ? '' : $this->metadataBuilder->submitText($button, 'Submit'),
            'contentParts' => $contentParts,
            'labelWrappers' => AuthoredButtonBlockGenerator::labelWrappers(($this->projectSourceTags)($button) ?? $button),
            'disabled' => $button->hasAttribute('disabled'),
        ), static fn (mixed $value): bool => is_array($value) ? array() !== $value : (is_bool($value) ? $value : '' !== $value));
        $markup = $generator->markup($attrs);

        return BlockFactory::leaf($registry->blockName(AuthoredButtonBlockGenerator::LOCAL_NAME), $attrs, $markup);
    }

    /**
     * The authored button block for a runtime-owned control, carrying the
     * provenance of the source element it materializes.
     *
     * @return array<string, mixed>
     */
    /**
     * @param bool $iconOnlyArtwork The caller found an accessible icon-only control.
     */
    public function runtimeButton(DOMElement $element, bool $iconOnlyArtwork = false): array
    {
        // The authored control saves its descendants as source markup, not
        // semantic/RichText carriers. Keep author selectors addressing those
        // actual nodes (including empty CSS-painted icons). A lone close icon is
        // itself saved inside its inline host. An icon-drawn control's parts are
        // core blocks, which take the projected markers of any other block.
        if ( $this->isIconDrawnDialogControl($element) ) {
            return $this->iconControlBox($element);
        }
        if ( AuthoredButtonBlockGenerator::isCapturedDialogCloseIcon($element) ) {
            $this->session->authorSelectorProjectionState()->markRetainedSourcePath($element->getNodePath() ?? '');
        }
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            $this->session->authorSelectorProjectionState()->markRetainedSourcePath($descendant->getNodePath() ?? '');
        }
        $generated = $this->runtimeButtonBlock($element, $iconOnlyArtwork);
        $materialized = $this->createBlock->createBlock(
            (string) ($generated['blockName'] ?? ''),
            ArrayField::array($generated, 'attrs'),
            array(),
            $element
        );
        if ( isset($materialized['_source_provenance_id']) ) {
            $generated['_source_provenance_id'] = $materialized['_source_provenance_id'];
        }

        return $generated;
    }

    /**
     * A button whose sole artwork is an SVG that can still render inline
     * after conversion, so its authored selectors continue to style it.
     *
     * @return array<string, mixed>|null
     */
    public function inlineSvgButton(DOMElement $button, DOMElement $icon): ?array
    {
        if (null === $this->materializeControlArtwork || SourceDom::isBoundCapturedDialogTrigger($button)) return null;
        $artwork = ($this->materializeControlArtwork)($icon, true);
        if (null === $artwork) return null;

        return $this->cssDrawnControlGroup($button, true, array($artwork));
    }

    /** @return array<string, mixed> */
    private function runtimeButtonBlock(DOMElement $button, bool $iconOnlyArtwork = false): array
    {
        if ($this->hasPlainCoreButtonLabel($button)) {
            return $this->plainCoreButton($button);
        }

        // Drawn controls have no RichText label. Model their artwork, SVG
        // icons and the boxes styles draw, as core images and containers
        // rather than an opaque contentParts tree. A bound dialog trigger
        // does so only for wrapped SVG; its other artwork keeps the native
        // saved button. Raster artwork stays authored too.
        $bound = SourceDom::isBoundCapturedDialogTrigger($button);
        $drawn = $bound ? $this->hasWrappedSvg($button) : $iconOnlyArtwork;
        if ('button' === strtolower($button->tagName) && $drawn && $this->isCssDrawnControl($button)) {
            // The editor's selectable group publishes as the native button
            // itself: a div in its place takes no keyboard focus and sets its
            // icon on the line of the text around it.
            return $this->cssDrawnControlGroup($button, true);
        }

        $generator = new AuthoredButtonBlockGenerator();
        $registry = $this->session->requireGeneratedBlockRegistry();
        $registry->register(AuthoredButtonBlockGenerator::class, $generator->definition($registry->namespace()));
        $attrs = AuthoredButtonBlockGenerator::isCapturedDialogCloseIcon($button)
            ? AuthoredButtonBlockGenerator::capturedDialogCloseIconAttributes($button)
            : $this->runtimeButtonAttributes($button);
        $markup = $generator->markup($attrs);

        return BlockFactory::leaf($registry->blockName(AuthoredButtonBlockGenerator::LOCAL_NAME), $attrs, $markup);
    }

    /** The label of a button with no fill sits on the block around it, so it follows that block's text colour control. */
    private function surroundingTextColorClass(DOMElement $button): string
    {
        return '' !== trim($button->textContent) && $this->session->boxTreeWrapperEvidence()->showsSurroundingTextColor($button)
            ? AuthoredButtonBlockGenerator::SURROUNDING_TEXT_COLOR_CLASS
            : '';
    }

    private function hasPlainCoreButtonLabel(DOMElement $button): bool
    {
        if ('button' !== strtolower($button->tagName) || '' === trim($button->textContent) || SourceDom::childElementCount($button) > 0) return false;
        // Bound controls and provider form actions keep their existing owning
        // pipeline. Captured native forms, however, already retain their fields
        // and need an editable, source-shaped action, like captured choices.
        foreach ($button->attributes as $attribute) {
            if (!in_array(strtolower($attribute->nodeName), array('type', 'id', 'class', 'style', CaptureEvidence::CHOICE_INDEX), true)) return false;
        }
        for ($ancestor = $button->parentNode; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode) {
            if ('form' === strtolower($ancestor->tagName)) {
                foreach ($ancestor->getElementsByTagName('*') as $field) {
                    if ($field->hasAttribute(CaptureEvidence::NATIVE_CONTROL_STATE)) return true;
                }
                return false;
            }
        }
        return $button->hasAttribute(CaptureEvidence::CHOICE_INDEX);
    }

    private function plainCoreButton(DOMElement $button): array
    {
        // Keep source selectors on the native control, not on synthetic button
        // wrappers. The inner button is an editor-only RichText carrier. It is
        // a candidate only: a form provider may publish the button as its own
        // control, which then needs the source's classes.
        $this->session->authorSelectorProjectionState()->recordAuthoredControlCandidate($button);
        $attributes = array();
        foreach ($button->attributes as $attribute) {
            $attributes[strtolower($attribute->nodeName)] = $attribute->nodeValue ?? '';
        }
        if (!isset($attributes['type'])) $attributes['type'] = 'submit';
        // The group's anchor saves the id, so id rules reach the control in the editor too.
        $anchor = $attributes['id'] ?? '';
        unset($attributes['id']);
        $labelAttrs = array(
            'tagName' => 'button',
            'type' => $attributes['type'],
            'text' => $this->runtime->escapeHtml($button->textContent),
        );
        $textColor = $this->sourceClassTextColor($button);
        if ('' !== $textColor) $labelAttrs['style'] = array('color' => array('text' => $textColor));
        if ('100%' === CssValueInspector::declared(($this->authoredPresentationDeclarations)($button), 'width')) {
            $labelAttrs['className'] = SourceBlockAttributeProjector::FULL_WIDTH_CONTROL_LABEL_CLASS;
        }
        $label = $this->createBlock->createBlock('core/button', $labelAttrs, array());
        return $this->createBlock->createBlock('core/group', array_filter(array(
            'tagName' => 'div',
            'anchor' => $anchor,
            'metadata' => array('blocksEngineControlBox' => $attributes, 'blocksEngineControlTagName' => 'button', 'blocksEngineControlLabel' => true),
        ), static fn(mixed $value): bool => '' !== $value), array($label), $button);
    }

    /**
     * The text colour a source class recipe paints on a native control. The
     * published control keeps its author classes, so without a block setting
     * that class rule, not the block, decides the label's colour and a colour
     * set on any containing block never reaches it. Promoting it to the
     * label's native colour support makes the block own it (#7227). Colour
     * the class does not own alone (inline, contextual, conditional) stays
     * where it is.
     */
    private function sourceClassTextColor(DOMElement $control): string
    {
        return null === $this->controlTextColor ? '' : (string) ($this->controlTextColor)($control);
    }

    private function hasWrappedSvg(DOMElement $control): bool
    {
        foreach ($control->getElementsByTagName('svg') as $svg) {
            if (!$svg->parentNode?->isSameNode($control)) return true;
        }
        return false;
    }

    private function isCssDrawnControl(DOMElement $element): bool
    {
        if ('svg' === strtolower($element->tagName)) {
            $html = SourceDom::outerHtml($element);
            return SourceDom::isSafeSvgContent($html) && !preg_match('/<(?:script|foreignObject)\b|\son[a-z]+\s*=/i', $html);
        }
        if ('' !== trim($element->textContent) || array() !== SourceDom::eventMetadata($element)) return false;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && (!in_array(strtolower($child->tagName), array('svg', 'ul', 'ol', 'li', 'p', ...self::ICON_BOX_TAGS), true) || !$this->isCssDrawnControl($child))) return false;
        }
        return true;
    }

    /**
     * Whether a captured dialog's opener or close control is drawn by icon
     * elements (an icon font's glyph hosts, CSS-painted bars, SVG artwork),
     * with at most a text label beside them. Its open and closed icons are
     * siblings an ancestor's state class swaps, so each must stay an element
     * of its own: core/button's RichText label drops an element that holds no
     * text. A source <button> is not taken: its saved markup must stay a
     * native button. Neither is a link with a target, which the owner edits
     * as a link.
     */
    private function isIconDrawnDialogControl(DOMElement $element): bool
    {
        $opener = '' !== trim(SourceDom::attr($element, 'aria-label') . $element->textContent)
            && SourceDom::isBoundCapturedDialogTrigger($element);
        $closer = '' !== trim(SourceDom::attr($element, CaptureEvidence::DIALOG_CLOSE))
            && SourceDom::isInsideProjectedDialog($element);

        return in_array(strtolower($element->tagName), array('a', 'div', 'span'), true)
            && 'button' === SourceDom::role($element)
            && !$element->hasAttribute('href')
            && ($opener || $closer)
            && 0 < ($this->controlIconCount($element) ?? 0);
    }

    /** The icons drawing a control, or null when it holds anything besides icons, boxes and text. */
    private function controlIconCount(DOMElement $box): ?int
    {
        if (array() !== SourceDom::eventMetadata($box)) return null;
        $icons = 0;
        foreach ($box->childNodes as $child) {
            if (!$child instanceof DOMElement) continue;
            $tagName = strtolower($child->tagName);
            if ('svg' === $tagName) {
                if (!$this->isCssDrawnControl($child)) return null;
                ++$icons;
                continue;
            }
            $inner = in_array($tagName, self::ICON_BOX_TAGS, true) ? $this->controlIconCount($child) : null;
            if (null === $inner) return null;
            $icons += $inner;
            if (0 === SourceDom::childElementCount($child) && '' === trim($child->textContent)) ++$icons;
        }

        return $icons;
    }

    /**
     * An icon-drawn control as core containers that publish as the source
     * elements: {@see \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RuntimeAttributesRuntime}
     * restores each box's tag and attributes, so the dialog's view script, the
     * authored icon swap and assistive technology meet the source control.
     * Sources repeat the button role on a box inside the control. The control
     * is the one button, so it takes that box's name and focus stop: the
     * dialog's view script resolves a click to the nearest button.
     *
     * @return array<string, mixed>
     */
    private function iconControlBox(DOMElement $element, bool $isControl = true): array
    {
        $tagName = strtolower($element->tagName);
        $children = array();
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && 'svg' === strtolower($child->tagName)) {
                $children[] = $this->cssDrawnControlGroup($child);
            } elseif ($child instanceof DOMElement) {
                // The editor draws the box as a div, where a rule for the
                // source tag (`.toggle i`) needs the block's own marker.
                $this->session->authorSelectorProjectionState()->adoptAsSemanticBlock($child->getNodePath() ?? '');
                $children[] = $this->iconControlBox($child, false);
            } elseif ($child instanceof DOMText && '' !== trim($child->textContent)) {
                // Published as the bare label text, editable in the editor.
                $children[] = $this->createBlock->createBlock('core/paragraph', array(
                    'content' => $this->runtime->escapeHtml((string) preg_replace('/\s+/', ' ', $child->textContent)),
                    'metadata' => array('blocksEngineControlLabel' => true),
                ));
            }
        }
        $attributes = array();
        foreach ($element->attributes as $attribute) {
            $attributes[strtolower($attribute->nodeName)] = $attribute->nodeValue ?? '';
        }
        if ($isControl && '' === trim(SourceDom::attr($element, 'aria-label') . SourceDom::attr($element, 'title') . $element->textContent)) {
            $name = $this->nestedButtonName($element);
            if ('' !== $name) $attributes['aria-label'] = $name;
        } elseif (!$isControl && 'button' === SourceDom::role($element)) {
            unset($attributes['role'], $attributes['tabindex'], $attributes['aria-label']);
        }
        // The part is a block now, addressed by its semantic marker.
        unset($attributes['data-blocks-engine-richtext-marker']);
        $className = SourceDom::attr($element, 'class');
        // The published box takes its id from the metadata. The editor wrapper
        // has its own id, so author `#id` rules reach it through this class.
        $anchor = SourceDom::safeAnchor(SourceDom::attr($element, 'id'));
        if ('' !== $anchor) $className = SourceDom::mergeClassNames($className, EngineMarker::editorAnchorClass($anchor));
        if (array() === $children) {
            // The box paints a glyph and has nothing to insert into: the
            // editor withholds core's empty-group layout picker over it.
            $className = SourceDom::mergeClassNames($className, HtmlTransformer::EMPTY_VISUAL_GROUP_CLASS);
            $this->session->runtimeBehaviorState()->markEmptyVisualGroupGenerated();
        }
        if ($isControl && '' !== trim($element->textContent)) $className = SourceDom::mergeClassNames($className, ButtonLabelColorGuard::LOWERED_CONTROL_CLASS);
        $metadata = array('blocksEngineControlBox' => $attributes);
        if ('div' !== $tagName) $metadata['blocksEngineControlTagName'] = $tagName;

        return $this->createBlock->createBlock('core/group', array(
            'tagName' => 'div',
            'className' => $className,
            'metadata' => $metadata,
        ), $children, $element);
    }

    private function nestedButtonName(DOMElement $control): string
    {
        foreach (SourceDom::subtreeElements($control) as $node) {
            if ($node->isSameNode($control) || 'button' !== SourceDom::role($node)) continue;
            $label = trim(SourceDom::attr($node, 'aria-label'));
            $name = '' !== $label ? $label : trim(SourceDom::attr($node, 'title'));
            if ('' !== $name) return $name;
        }

        return '';
    }

    /**
     * Each source box is independently selectable in the core container tree.
     *
     * @param list<array<string, mixed>>|null $children
     */
    private function cssDrawnControlGroup(DOMElement $element, bool $publishAsButton = false, ?array $children = null): array
    {
        if ('svg' === strtolower($element->tagName)) {
            // Resolve artwork at the image leaf, not at the control boundary,
            // so the image keeps the SVG's own size and position.
            $image = null === $this->materializeControlArtwork ? null : ($this->materializeControlArtwork)($element);
            if (null !== $image) return $image;
            $svg = SourceDom::outerHtml($element);
            $src = 'data:image/svg+xml;base64,' . base64_encode($svg);
            return $this->createBlock->createBlock('core/image', array(
                'url' => $src,
                'alt' => '',
                'metadata' => array('blocksEngineInlineSvg' => array('svg' => $svg, 'src' => $src)),
            ), array(), $element);
        }
        if (null === $children) {
            $children = array();
            foreach ($element->childNodes as $child) {
                if ($child instanceof DOMElement) $children[] = $this->cssDrawnControlGroup($child);
            }
        }
        // Artwork containers use the same selector- and geometry-safe
        // coalescing as ordinary source containers. The actual button retains
        // its runtime boundary and is never promoted onto its artwork.
        if ('div' === strtolower($element->tagName) && 1 === count($children)) {
            $coalesced = $this->wrapperCoalescer?->coalescedSingleGroupWrapper($element, $children[0]);
            if (null !== $coalesced) return $coalesced;
        }
        $attributes = array();
        foreach ($element->attributes as $attribute) {
            $attributes[strtolower($attribute->nodeName)] = $attribute->nodeValue ?? '';
        }
        if ('button' === strtolower($element->tagName) && !isset($attributes['type'])) $attributes['type'] = 'submit';
        $className = SourceDom::attr($element, 'class');
        if (array() === $children) {
            // The box is paint and has nothing to insert into: the editor
            // withholds core's empty-group layout picker over it.
            $className = SourceDom::mergeClassNames($className, HtmlTransformer::EMPTY_VISUAL_GROUP_CLASS);
            $this->session->runtimeBehaviorState()->markEmptyVisualGroupGenerated();
        }
        $metadata = array('blocksEngineControlBox' => $attributes);
        if ($publishAsButton) {
            $metadata['blocksEngineControlTagName'] = 'button';
            // The editor's div would inherit the page's text colour and font
            // where the published button takes the user agent's.
            $textClasses = null === $this->userAgentTextClasses ? '' : (string) ($this->userAgentTextClasses)($element);
            $className = SourceDom::mergeClassNames($className, $textClasses);
        }
        // The editor draws an inline icon host as a div; it publishes as the
        // inline element it was, so its line box does not change.
        $tagName = strtolower($element->tagName);
        if ('div' !== $tagName && in_array($tagName, self::ICON_BOX_TAGS, true)) $metadata['blocksEngineControlTagName'] = $tagName;
        return $this->createBlock->createBlock('core/group', array(
            'tagName' => $tagName,
            'className' => $className,
            'metadata' => $metadata,
        ), $children, $element);
    }

    /** @return array<string, mixed> */
    private function runtimeButtonAttributes(DOMElement $button): array
    {
        $type = FormControlClassifier::controlType($button);
        if ( ! in_array($type, array( 'button', 'reset', 'submit' ), true) ) {
            $type = 'submit';
        }
        $projected = $this->projectedControlContent($button, true);
        $parts = AuthoredButtonBlockGenerator::contentParts($projected);
        $safeAttributes = AuthoredButtonBlockGenerator::sourceSafeAttributes($button);
        $ariaLabel = SourceDom::attr($button, 'aria-label');
        if ( AuthoredButtonBlockGenerator::isCapturedGalleryDirectionControl($button) ) {
            $semantics = AuthoredButtonBlockGenerator::capturedGalleryDirectionSemantics($button);
            $safeAttributes += $semantics['attributes'];
            ksort($safeAttributes);
            $ariaLabel = '' !== $semantics['ariaLabel'] ? $semantics['ariaLabel'] : $ariaLabel;
        }
        $href = $safeAttributes['href'] ?? '';
        unset($safeAttributes['href']);
        $sourceAttributes = array();
        foreach ($safeAttributes as $name => $value) {
            $sourceAttributes[] = array('name' => $name, 'value' => $value);
        }
        return array_filter(array(
            'tagName' => AuthoredButtonBlockGenerator::isRoleButton($button) ? strtolower($button->tagName) : '',
            'href' => $href,
            'type' => $type,
            'id' => SourceDom::attr($button, 'id'),
            'name' => SourceDom::attr($button, 'name'),
            'ariaLabel' => $ariaLabel,
            'className' => SourceDom::mergeClassNames(SourceDom::attr($button, 'class'), $this->surroundingTextColorClass($button)),
            'style' => SourceDom::attr($button, 'style'),
            'text' => array() === $parts ? trim(preg_replace('/\s+/', ' ', $button->textContent ?? '') ?? '') : '',
            'labelWrappers' => AuthoredButtonBlockGenerator::labelWrappers($projected),
            'contentParts' => $parts,
            'sourceAttributes' => $sourceAttributes,
            'disabled' => $button->hasAttribute('disabled'),
        ), static fn (mixed $value): bool => is_array($value) ? array() !== $value : (is_bool($value) ? $value : '' !== $value));
    }

    /**
     * The control's saved source markup: its descendants keep their source
     * classes plus their author-selector tag markers.
     */
    private function projectedControlContent(DOMElement $control, bool $runtime = false): DOMElement
    {
        $project = $runtime ? ($this->projectRuntimeControlContent ?? $this->projectSourceTags) : $this->projectSourceTags;
        $projected = $project($control);
        // Keep serialization changes off the source DOM.
        if (!$projected instanceof DOMElement || $projected->isSameNode($control)) {
            $projected = $control->cloneNode(true);
            if (!$projected instanceof DOMElement) return $control;
        }
        // Content parts serialize this clone; its icons keep their sprite symbols.
        return SourceDom::copyReferencedSvgDefinitions($projected);
    }

    /** @return array<string, string> */
    private function dataAttributes(DOMElement $input): array
    {
        $attributes = array();
        foreach ( $input->attributes as $attribute ) {
            $name = strtolower($attribute->nodeName);
            if ( 1 !== preg_match('/^data-(?!wp-)[a-z0-9_.:-]+$/', $name) || in_array($name, array(CaptureEvidence::NATIVE_CONTROL_STATE, 'data-blocks-engine-control-state'), true) ) {
                continue;
            }
            $attributes[$name] = $attribute->nodeValue ?? '';
        }

        ksort($attributes);

        return $attributes;
    }

    /**
     * @param array<int, array<string, mixed>> $options
     */
    private function selectedOptionSummary(array $options): string
    {
        $selected = array();
        foreach ( $options as $option ) {
            if ( ! empty($option['selected']) && '' !== trim((string) ($option['label'] ?? '')) ) {
                $selected[] = (string) $option['label'];
            }
        }

        return array() === $selected ? '' : implode(', ', $selected) . ' (selected)';
    }
}
