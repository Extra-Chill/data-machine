<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredButtonBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredInputBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredLabelBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredSelectBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredTextareaBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceBlockAttributeProjector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CommentTextRunBoundaries;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NativeControlState;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\Support\SourceAttribute;
use Closure;
use DOMElement;

/** Converts native input, select, textarea, and button controls into editable block representations. */
final class AuthoredFormControlBlockConverter
{
    /** @var Closure(DOMElement): string */
    private readonly Closure $richTextLabelContent;
    /** @var Closure(DOMElement): string */
    private readonly Closure $editableLabelContent;

    /**
     * @param Closure(DOMElement): array<string, mixed>                                                     $authoredPresentationDeclarations
     * @param Closure(DOMElement): ?DOMElement                                                               $projectSourceTags
     * @param (Closure(DOMElement): ?DOMElement)|null                                                        $projectRuntimeControlContent
     * @param (Closure(DOMElement): ?array<string, mixed>)|null                                              $materializeControlSprite
     * @param Closure(DOMElement): string|null                                                                $richTextLabelContent
     * @param Closure(DOMElement): string|null                                                                $editableLabelContent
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
        private readonly ?Closure $materializeControlSprite = null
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
            'className' => SourceDom::attr($projected, 'class'),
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
        $markup = $generator->markup($attrs);
        $registry = $this->session->requireGeneratedBlockRegistry();
        $registry->register(AuthoredLabelBlockGenerator::class, $generator->definition($registry->namespace()));
        return BlockFactory::leaf($registry->blockName(AuthoredLabelBlockGenerator::LOCAL_NAME), $attrs, $markup);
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
    public function select(DOMElement $select, bool $forceNative = false, ?DOMElement $labelElement = null, bool $runtimeTarget = false): ?array
    {
        $state = NativeControlState::attributes($select);
        $forceNative = $forceNative || $runtimeTarget || null !== $state;
        $label = $this->metadataBuilder->readableLabel($select);
        $this->session->transformationEvidenceState()->recordFormControlEcho($label);
        $options = $this->metadataBuilder->options($select);
        if ( array() === $options && null === $state ) {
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
            'placeholder' => SourceDom::attr($select, 'placeholder'),
            'className' => SourceDom::attr($select, 'class'),
            'style' => SourceDom::attr($select, 'style'),
            'options' => $options,
            'selectedSummary' => $this->selectedOptionSummary($options),
            'label' => $labelElement instanceof DOMElement ? $this->metadataBuilder->labelText($labelElement) : ($this->metadataBuilder->precedingLabel($select)['text'] ?? ''),
            'labelMarkup' => $labelElement instanceof DOMElement ? ($this->richTextLabelContent)($labelElement) : '',
            'labelClassName' => $labelElement instanceof DOMElement ? SourceDom::attr($labelElement, 'class') : '',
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
                    && $candidate->getAttribute(CaptureEvidence::LISTBOX_PANEL) === $key
                    && 'listbox' === SourceDom::role($candidate)) {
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
        $forceNative = $forceNative || null !== $state;
        if ( ! $forceNative && array() === ($this->authoredPresentationDeclarations)($input) ) {
            return null;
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
            'className' => SourceDom::attr($input, 'class'),
            'style' => SourceDom::attr($input, 'style'),
            'min' => SourceDom::attr($input, 'min'),
            'max' => SourceDom::attr($input, 'max'),
            'low' => $indicator ? SourceDom::attr($input, 'low') : '',
            'high' => $indicator ? SourceDom::attr($input, 'high') : '',
            'optimum' => $indicator ? SourceDom::attr($input, 'optimum') : '',
            'step' => SourceDom::attr($input, 'step'),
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
            'labelClassName' => $label instanceof DOMElement ? SourceDom::attr($label, 'class') : '',
            'labelStyle' => $label instanceof DOMElement ? SourceDom::attr($label, 'style') : '',
        ), static fn (mixed $value): bool => is_array($value) ? array() !== $value : (is_bool($value) ? $value : '' !== $value));
        $attrs = array_replace($attrs, $state ?? array());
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
    public function textarea(DOMElement $textarea, ?DOMElement $label = null, bool $forceNative = false): ?array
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
            'dataAttributes' => null !== $state ? $this->dataAttributes($textarea) : array(),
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
            'labelClassName' => $label instanceof DOMElement ? SourceDom::attr($label, 'class') : '',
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
     * native button tag; controls needing unsupported attributes or their
     * original containing block retain the authored representation.
     *
     * @return array<string, mixed>|null
     */
    public function button(DOMElement $button, bool $forceNative = false, bool $preserveContainingBlock = false): ?array
    {
        if ( ! $forceNative && array() === ($this->authoredPresentationDeclarations)($button) ) {
            return null;
        }

        // Core/button supports native form actions. Plain labels do not need
        // a companion merely because their source has authored presentation.
        // Let the normal source projection own the wrapper/control selectors.
        if (!$preserveContainingBlock && $this->hasPlainCoreButtonLabel($button)) {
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
            'className' => SourceDom::mergeClassNames(SourceDom::attr($button, 'class')),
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
    public function runtimeButton(DOMElement $element): array
    {
        // The authored control saves its descendants as source markup, not
        // semantic/RichText carriers. Keep author selectors addressing those
        // actual nodes (including empty CSS-painted icons). A lone close icon is
        // itself saved inside its inline host.
        if ( AuthoredButtonBlockGenerator::isCapturedDialogCloseIcon($element) ) {
            $this->session->authorSelectorProjectionState()->markRetainedSourcePath($element->getNodePath() ?? '');
        }
        foreach ( $element->getElementsByTagName('*') as $descendant ) {
            $this->session->authorSelectorProjectionState()->markRetainedSourcePath($descendant->getNodePath() ?? '');
        }
        $generated = $this->runtimeButtonBlock($element);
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

    /** @return array<string, mixed> */
    private function runtimeButtonBlock(DOMElement $button): array
    {
        if ($this->hasPlainCoreButtonLabel($button)) {
            return $this->plainCoreButton($button);
        }

        // SVG controls have no RichText label. Model their artwork as core
        // images and containers rather than an opaque contentParts tree.
        // Inline-only icons and CSS-painted controls still use the native
        // authored button. Only block-container artwork needs a container tree;
        // inline content already belongs to the button's editable label path.
        if ('button' === strtolower($button->tagName) && SourceDom::isBoundCapturedDialogTrigger($button) && $button->getElementsByTagName('div')->length > 0 && $button->getElementsByTagName('svg')->length > 0 && $this->isCssDrawnControl($button)) {
            return $this->cssDrawnControlGroup($button);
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

    private function hasPlainCoreButtonLabel(DOMElement $button): bool
    {
        if ('button' !== strtolower($button->tagName) || '' === trim($button->textContent) || SourceDom::childElementCount($button) > 0) return false;
        // Bound controls and provider form actions keep their existing owning
        // pipeline. Captured native forms, however, already retain their fields
        // and need an editable, source-shaped action, like captured choices.
        foreach ($button->attributes as $attribute) {
            if (!in_array(strtolower($attribute->nodeName), array('type', 'class', 'style', CaptureEvidence::CHOICE_INDEX), true)) return false;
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
        // wrappers. The inner button is an editor-only RichText carrier.
        $this->session->authorSelectorProjectionState()->recordAuthoredControlCandidate($button);
        $this->session->authorSelectorProjectionState()->markRetainedSourcePath($button->getNodePath() ?? '');
        $attributes = array();
        foreach ($button->attributes as $attribute) {
            $attributes[strtolower($attribute->nodeName)] = $attribute->nodeValue ?? '';
        }
        if (!isset($attributes['type'])) $attributes['type'] = 'submit';
        $labelAttrs = array(
            'tagName' => 'button',
            'type' => $attributes['type'],
            'text' => $this->runtime->escapeHtml($button->textContent),
        );
        $textColor = $this->sourceClassTextColor($button);
        if ('' !== $textColor) $labelAttrs['style'] = array('color' => array('text' => $textColor));
        $label = $this->createBlock->createBlock('core/button', $labelAttrs, array());
        return $this->createBlock->createBlock('core/group', array(
            'tagName' => 'div',
            'metadata' => array('blocksEngineControlBox' => $attributes, 'blocksEngineControlTagName' => 'button', 'blocksEngineControlLabel' => true),
        ), array($label), $button);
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

    private function isCssDrawnControl(DOMElement $element): bool
    {
        if ('svg' === strtolower($element->tagName)) {
            $html = SourceDom::outerHtml($element);
            return SourceDom::isSafeSvgContent($html) && !preg_match('/<(?:script|foreignObject)\b|\son[a-z]+\s*=/i', $html);
        }
        if ('' !== trim($element->textContent) || array() !== SourceDom::eventMetadata($element)) return false;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && (!in_array(strtolower($child->tagName), array('div', 'span', 'i', 'b', 'em', 'strong', 'small', 'svg'), true) || !$this->isCssDrawnControl($child))) return false;
        }
        return true;
    }

    /** Each source box is independently selectable in the core container tree. */
    private function cssDrawnControlGroup(DOMElement $element): array
    {
        if ('svg' === strtolower($element->tagName)) {
            // Resolve sprite artwork at the image leaf, not at the control boundary.
            if (0 < $element->getElementsByTagName('use')->length && null !== $this->materializeControlSprite) {
                $image = ($this->materializeControlSprite)($element);
                if (null !== $image) return $image;
            }
            $svg = SourceDom::outerHtml($element);
            $src = 'data:image/svg+xml;base64,' . base64_encode($svg);
            return $this->createBlock->createBlock('core/image', array(
                'url' => $src,
                'alt' => '',
                'metadata' => array('blocksEngineInlineSvg' => array('svg' => $svg, 'src' => $src)),
            ), array(), $element);
        }
        $children = array();
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) $children[] = $this->cssDrawnControlGroup($child);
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
        return $this->createBlock->createBlock('core/group', array(
            'tagName' => strtolower($element->tagName),
            'className' => SourceDom::attr($element, 'class'),
            'metadata' => array('blocksEngineControlBox' => $attributes),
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
            'className' => SourceDom::mergeClassNames(SourceDom::attr($button, 'class')),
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
