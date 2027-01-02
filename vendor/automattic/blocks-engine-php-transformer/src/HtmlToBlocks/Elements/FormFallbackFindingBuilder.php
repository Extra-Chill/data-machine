<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\Css\CssLength;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockMaterializer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormControlTopologyBuilder;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;
use DOMElement;

/** Builds the provider-materializable diagnostic for a form-like element. */
final class FormFallbackFindingBuilder
{
    /** @var list<string> Canonical selectors for the accepted source groups. */
    private array $choiceGroupSelectors = array();

    public function __construct(
        private readonly \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession $session,
        private readonly FormFallbackFindingContext $context,
        private readonly FormControlMetadataBuilder $metadataBuilder,
        private readonly FormSuccessPanelMetadataBuilder $successPanelMetadataBuilder,
        private readonly PseudoFormAnalyzer $pseudoFormAnalyzer
    ) {
    }

    /**
     * @param array<string, mixed>|null $readableFormBlock
     * @param array<string, mixed>|null $bindingBlock
     * @param array<string, mixed>|null $layoutGraph
     * @return array<string, mixed>
     */
    public function build(DOMElement $element, ?array $readableFormBlock, ?array $bindingBlock = null, ?array $layoutGraph = null): array
    {
        $controlElements = FormWorkflowControlInventory::elements($element, $this->metadataBuilder, $this->session);
        $controls = $this->metadataBuilder->controls($element, array(), $controlElements);
        // A contact group's lone closing button submits it, so a provider
        // maps it to the form's submit rather than a plain button.
        $implicitSubmit = 'form' !== strtolower($element->tagName) ? $this->pseudoFormAnalyzer->implicitSubmitControl($element) : null;
        if ( null !== $implicitSubmit ) {
            $submitSelector = SourceDom::elementSelector($implicitSubmit);
            foreach ( $controls as $index => $control ) {
                if ( $submitSelector === ($control['selector'] ?? null) ) {
                    $controls[$index]['type'] = 'submit';
                }
            }
        }
        $layoutGraph ??= FormBuildScope::layoutGraph($element, null, $this->session->authorStyleAnalysis()->stylesheetAssets(true), $this->session->sourceStyleResolutionState()->formLayoutCss(), matchCache: $this->session->sourceStyleResolutionState()->selectorMatchCache);
        $presentationBuilder = new FormPresentationGraphBuilder(
            fn (DOMElement $control, string $value): string => $this->context->resolvePresentationValue($control, $value),
            fn (DOMElement $element): string => $this->context->sanitizeInlineSvgMarkup($element),
            fn (DOMElement $control): ?DOMElement => $this->metadataBuilder->requiredMarker($control),
            selectorMatchCache: $this->session->sourceStyleResolutionState()->selectorMatchCache
        );
        $formMetadata = $this->metadataBuilder->form($element);
        $containerPresentation = $presentationBuilder->buildContainer($element, $this->session->authorStyleAnalysis()->stylesheetAssets(true), $this->session->sourceStyleResolutionState()->formLayoutCss());
        if ($containerPresentation) $formMetadata['container_presentation'] = $containerPresentation;
        $choiceGroups = $this->choiceGroups($element);
        $boundedHtml = $this->context->boundedFallbackHtml($element);
        // A composed form binding replaces only its controls slot; the page
        // keeps the form's other content as native blocks. The provider
        // renders `readable_blocks` in place of the slot, so the readable form
        // holds that slot alone, or the page renders the surrounding content
        // twice.
        if ( null !== $readableFormBlock && null !== $bindingBlock ) {
            $slot = $this->readableSlot($readableFormBlock, $bindingBlock, $element);
            if ( null !== $slot ) {
                $readableFormBlock = $slot;
                $controls = $this->withPageLabelsUnseen($controls, $controlElements, $bindingBlock);
            }
        }
        $replacesRuntimeIsland = null !== $bindingBlock;
        $bindingBlock ??= $readableFormBlock;
        $supersededRuntimeSelectors = $this->context->runtimeDomSelectors($element);
        if ( $replacesRuntimeIsland ) {
            $supersededRuntimeSelectors[] = SourceDom::runtimeIslandSelector($element);
        }
        // A real `<form>`, and any explicit replacement block, is the block the
        // page emits for the element, so it anchors on itself. A div pseudo-form
        // is not replaced by the readable block built for it: the page emits its
        // own converted subtree instead. Anchor that binding on the source
        // element so the form entity keeps an exact anchor the page still owns.
        $pageOwnedAnchor = ! $replacesRuntimeIsland && 'form' !== strtolower($element->tagName) ? $element : null;
        // A purchase form of variant choices belongs to the shop's cart
        // runtime, not a form provider (#6442).
        $purchase = 'form' === strtolower($element->tagName) && FormRuntimeRequirementAnalyzer::collectsOnlyPurchaseChoices($element);
        $role = $purchase ? 'commerce_add_to_cart_form' : 'form';
        $binding = null !== $pageOwnedAnchor
            ? $this->context->blockBinding(array(), $role, $supersededRuntimeSelectors, $pageOwnedAnchor)
            : ( null !== $bindingBlock ? $this->context->blockBinding($bindingBlock, $role, $supersededRuntimeSelectors) : array() );
        if ( array() === $binding && array() !== $choiceGroups ) {
            $binding = $this->context->blockBinding(array(), $role, $supersededRuntimeSelectors, $element);
        }

        $finding = array(
            'type'             => 'html',
            'reason'           => 'form_requires_runtime',
            'diagnostic_code'  => 'html_form_fallback',
            'message'          => 'Form intent and controls were extracted as provider-materializable metadata; the source form markup is preserved until a form provider materializes it.',
            'source_format'    => 'html',
            'tag'              => strtolower($element->tagName),
            'selector'         => SourceDom::elementSelector($element),
            'attributes'       => SourceDom::htmlAttributes($element),
            'form'             => $formMetadata,
            'form_intent'      => FormRuntimeRequirementAnalyzer::formIntent($element),
            'success_panel'    => $this->successPanelMetadataBuilder->build($element),
            'context'          => $this->context->sourceElementDescription->sourceContext($element),
            'classification'   => $this->session->fallbackEmitter()->classifyFallbackSubtree($element),
            'events'           => SourceDom::eventMetadata($element),
            // Top-level block annotations (never attrs): form_control_index
            // addresses controls[], form_choice_group_index addresses
            // choice_groups[]. Page provenance resolution removes both before
            // serialization; providers can replace blocks without order guesses.
            'readable_blocks'  => array(),
            'binding'          => $binding,
            'controls'         => $controls,
            'control_topology' => array(),
            'sibling_relations' => array(),
            'layout_graph'     => $layoutGraph,
            'presentation_graph' => array(),
            'control_count'    => count($controls),
            'text_length'      => strlen(trim($element->textContent ?? '')),
            'child_count'      => SourceDom::childElementCount($element),
            'html'             => $boundedHtml['html'],
            'html_bytes'       => $boundedHtml['bytes'],
            'html_truncated'   => $boundedHtml['truncated'],
        );
        if ( 'client_side_tool' === $finding['form_intent'] ) {
            $finding['runtime_requirement'] = 'client_script_execution';
            $finding['materialization_path'] = 'preserved_runtime_island';
            $finding['required_scripts'] = $this->session->fallbackEmitter()->requiredScriptsForElement($element);
            $finding['message'] = 'Client-side tool controls remain editable; preserve the source script runtime and live result region.';
            $finding['suggested_repair_class'] = 'preserve_runtime_island';
            $finding['actionability'] = 'preserve_source_script_with_readable_controls';
            $finding['materialization_target'] = array();
        } elseif ( ! $purchase ) {
            // The provider renders each submit as a button of the site.
            foreach ( $controls as $index => $control ) {
                if ( 'submit' === ($control['type'] ?? null) && isset($controlElements[$index]) ) {
                    $this->session->transformationEvidenceState()->recordProviderFormSubmit($controlElements[$index]);
                }
            }
        }
        if ( array() !== $choiceGroups ) {
            $finding['choice_groups'] = $choiceGroups;
        }
        $steps = true === ($layoutGraph['truncated'] ?? true) ? null : FormBuildScope::stepTrack($element, $layoutGraph, $this->session->authorStyleAnalysis()->stylesheetAssets(true), $this->session->sourceStyleResolutionState()->formLayoutCss(), $this->session->sourceStyleResolutionState()->selectorMatchCache);
        if ( null !== $steps ) {
            $finding['steps'] = $steps;
        }
        // Metadata can omit elements. Build every indexed graph from the exact
        // surviving inventory, not from a fresh classifier enumeration.
        $topologyBuilder = new FormControlTopologyBuilder();
        $finding['control_topology'] = $topologyBuilder->build($element, $controlElements);
        $finding['sibling_relations'] = $topologyBuilder->directLabelControlPairs($element, $controlElements);
        $finding['layout_graph'] = FormBuildScope::layoutGraph($element, $controlElements, $this->session->authorStyleAnalysis()->stylesheetAssets(true), $this->session->sourceStyleResolutionState()->formLayoutCss(), matchCache: $this->session->sourceStyleResolutionState()->selectorMatchCache);
        $finding['presentation_graph'] = (new FormPresentationGraphBuilder(
            fn (DOMElement $control, string $value): string => $this->context->resolvePresentationValue($control, $value),
            fn (DOMElement $node): string => $this->context->sanitizeInlineSvgMarkup($node),
            fn (DOMElement $control): ?DOMElement => $this->metadataBuilder->requiredMarker($control),
            selectorMatchCache: $this->session->sourceStyleResolutionState()->selectorMatchCache,
            controlElements: $controlElements,
            carryLabelStrut: $purchase ? null : function (int $index, DOMElement $label, array $font, float $size, float $height) use (&$finding): void {
                $this->projectLabelStrut($finding['controls'][$index], $label, $font, $size, $height);
            },
            dropdownButtons: array_values(array_filter(
                $controlElements,
                static fn (DOMElement $control, int $index): bool => 'button' === strtolower($control->tagName) && 'combobox' === SourceDom::role($control) && ! empty($controls[$index]['options']),
                ARRAY_FILTER_USE_BOTH
            ))
        ))->build($element, $this->session->authorStyleAnalysis()->stylesheetAssets(true), $this->session->sourceStyleResolutionState()->formLayoutCss(), $this->context->styleResolver);
        if ( null !== $readableFormBlock ) {
            $graph = $finding['presentation_graph'];
            $labelColors = $purchase ? array() : $this->fieldBoxLabelColors($graph, $controls);
            $finding['readable_blocks'] = $this->identifyChoiceGroups(array($readableFormBlock), $choiceGroups, $labelColors);
            foreach ( $graph['controls'] ?? array() as $offset => $row ) {
                if ( $labelColors[$row['index']]['transferred'] ?? false ) {
                    $graph['controls'][$offset]['label']['styles']['color'] = 'inherit';
                }
            }
            $finding['presentation_graph'] = $graph;
        }
        if ( 'form' !== strtolower($element->tagName) ) {
            $finding['form_boundary'] = $this->pseudoFormAnalyzer->boundaryMetadata($element);
        }

        if ( $purchase ) {
            $finding['reason'] = 'commerce_controls_require_runtime';
            $finding['diagnostic_code'] = 'html_commerce_controls_fallback';
            $finding['kind'] = 'html_commerce_controls_fallback';
            $finding['message'] = 'An add-to-cart form with variant choices keeps native blocks and requires commerce runtime binding.';
        }

        $diagnostic = $this->context->buildFallbackDiagnostic($finding);
        if ( 'client_side_tool' === $finding['form_intent'] ) {
            $diagnostic['type'] = 'unsupported_html_fallback';
            $diagnostic['id'] = $diagnostic['fallback_identity'];
            $diagnostic['source_path'] = $diagnostic['source'] ?? '';
            $diagnostic['source_html_preview'] = $boundedHtml['html'];
            $diagnostic['acceptability'] = 'acceptable_preservation';
            $diagnostic['recoverability'] = 'recoverable_with_script_enqueue_or_component_runtime';
            $diagnostic['materialization_hint'] = 'preserve_source_script_with_readable_controls_and_live_results';
        }

        return $diagnostic;
    }

    /**
     * @param array<string, mixed> $control
     * @param array<string, string> $font
     */
    private function projectLabelStrut(array &$control, DOMElement $label, array $font, float $size, float $height): void
    {
        $sourceStyles = $this->session->sourceStyleResolutionState();
        foreach ( $sourceStyles->pseudoElementRules() as $rule ) {
            if ( 'before' === $rule['pseudo'] && isset($rule['declarations']['content']) && $sourceStyles->matches($label, $rule['selector']) ) {
                return;
            }
        }
        // The provider's block label supplies its own line box. An empty
        // inline pseudo-element restores the source parent's baseline without
        // adding text or guessing how the font divides ascent and descent.
        $family = $font['font_family'] ?? 'inherit';
        $style = $font['font_style'] ?? 'normal';
        $weight = $font['font_weight'] ?? '400';
        // Only interpolate plain font stacks; do not emit unresolved var()
        // references or a quoted family with an unterminated CSS string.
        if ( ! preg_match('/^(?:[\w ,-]|\'[\w ,-]+\'|"[\w ,-]+")+$/D', $family)
            || ! in_array($style, array( 'normal', 'italic', 'oblique' ), true)
            || ! preg_match('/^(?:normal|bold|[0-9]{1,4})$/D', $weight) ) {
            return;
        }
        $strut = 'content:"";display:inline;vertical-align:baseline;font-family:' . $family . ';font-style:' . $style
            . ';font-weight:' . $weight . ';font-size:' . CssLength::format($size) . ';line-height:' . CssLength::format($height);
        $marker = 'blocks-engine-form-label-strut-' . substr(hash('sha256', $strut), 0, 12);
        $control['label_class'] = trim(($control['label_class'] ?? '') . ' ' . $marker);
        // Override the provider's graph-only padding fallback, on marked
        // labels only. The sibling gap and the label typography still apply.
        $selector = '.contact-form label.' . $marker . '.' . $marker;
        $projections = $this->session->sourceTargetProjectionState();
        $source = SourceDom::elementSelector($label);
        $projections->record($source, $selector, 'padding-top:0;padding-bottom:0');
        $projections->record($source, $selector . '::before', $strut);
    }

    /**
     * Only static label paint can move to a block attribute; conditional paint
     * still needs the provider's stylesheet destinations.
     *
     * @param array<string, mixed> $graph
     * @param list<array<string, mixed>> $controls
     * @return array<int, array{value: string, transferred: bool}> Indexed by control.
     */
    private function fieldBoxLabelColors(array $graph, array $controls): array
    {
        if ( $graph['truncated'] ?? true ) return array();
        $conditional = array();
        foreach ( $graph['variants'] as $variant ) {
            if ( 'label' === $variant['role'] && isset($variant['style_patch']['color']) ) {
                $conditional[$variant['index']] = true;
            }
        }
        $colors = array();
        foreach ( $graph['controls'] as $row ) {
            $control = $controls[$row['index']] ?? array();
            // Choice controls have their own box and paint; only move the
            // caption colour for ordinary fields with a separate caption.
            if ( ! in_array($control['tag'] ?? '', array('select', 'textarea'), true)
                && ! in_array($control['type'] ?? '', array('text', 'email', 'tel', 'url', 'number'), true) ) continue;
            $color = $row['label']['styles']['color'] ?? null;
            // Preserve channel and alpha precision; do not approximate a
            // functional or wide-gamut colour with an 8-bit hex value.
            if ( is_string($color) && str_starts_with($color, '#') && ! isset($conditional[$row['index']]) && null !== ($hex = CssColor::hex($color)) ) {
                $colors[$row['index']] = array('value' => $hex, 'transferred' => false);
            }
        }
        return $colors;
    }

    /**
     * Match captured groups by source identity, not their tree position.
     * @param list<array<string, mixed>> $blocks
     * @param list<array<string, mixed>> $groups
     * @param array<int, array{value: string, transferred: bool}> $labelColors
     * @return list<array<string, mixed>>
     */
    private function identifyChoiceGroups(array $blocks, array $groups, array &$labelColors): array
    {
        foreach ($blocks as &$block) {
            // The field's box encloses the control: a substituted field keeps
            // it. The control's own frames enclose just the control, inside
            // the field box.
            $fieldShell = $block['_form_field_box'] ?? null;
            $controlShell = $block['_form_control_box'] ?? null;
            if (null !== $fieldShell || null !== $controlShell) {
                unset($block['_form_field_box'], $block['_form_control_box']);
                if ('core/group' === ($controlShell['blockName'] ?? null)) {
                    // No provider presents these frames: they are plain containers.
                    $block = $this->encloseInGroups($block, $controlShell);
                } elseif (null !== $controlShell) {
                    // Marked so a provider can present the control's own
                    // frames on its control instead of around its caption.
                    $controlShell['form_control_box'] = $block['form_control_index'];
                    $block = $this->encloseInBox($block, $controlShell, $labelColors);
                }
                if (null !== $fieldShell) {
                    $block = $this->encloseInBox($block, $fieldShell, $labelColors);
                }
                continue;
            }
            foreach ($groups as $index => $group) {
                if (isset($block['_source_anchor_selector']) && $block['_source_anchor_selector'] === ($this->choiceGroupSelectors[$index] ?? null)) {
                    $block['form_choice_group_index'] = $index;
                    break;
                }
            }
            if (!empty($block['innerBlocks'])) {
                $block['innerBlocks'] = $this->identifyChoiceGroups($block['innerBlocks'], $groups, $labelColors);
            }
            if ('group' === ($block['form_field']['kind'] ?? null)) {
                // The legend is stated once, as the group's label.
                foreach ($block['innerBlocks'] ?? array() as $child) {
                    if (!empty($child['_form_legend'])) {
                        $block['form_field']['label_attributes'] = array_diff_key($child['attrs'] ?? array(), array('content' => true));
                        // Outside a radio field, which has its own label, the
                        // provider renders the caption as a paragraph. A
                        // legend has no user-agent block margins.
                        if ('radio' !== $child['_form_legend']) {
                            $block['form_field']['label_attributes']['className'] = SourceDom::mergeClassNames((string) ($child['attrs']['className'] ?? ''), HtmlCompilation::LOWERED_PARAGRAPH_CLASS);
                        }
                    }
                }
                // Drop the legend's child slot along with the block, keeping innerContent aligned.
                $children = array();
                $content = array();
                $slot = 0;
                foreach ($block['innerContent'] ?? array() as $part) {
                    if (null !== $part) {
                        $content[] = $part;
                        continue;
                    }
                    $child = $block['innerBlocks'][$slot++] ?? null;
                    if (is_array($child) && empty($child['_form_legend'])) {
                        $children[] = $child;
                        $content[] = null;
                    }
                }
                $block['innerBlocks'] = $children;
                $block['innerContent'] = $content;
                // A fieldset framing one captured choice group is that group's node.
                $indexed = array_keys(array_filter($block['innerBlocks'], static fn (array $child): bool => isset($child['form_choice_group_index'])));
                if (1 === count($indexed) && ! isset($block['form_choice_group_index'])) {
                    $block['form_choice_group_index'] = $block['innerBlocks'][$indexed[0]]['form_choice_group_index'];
                    unset($block['innerBlocks'][$indexed[0]]['form_choice_group_index']);
                }
            }
        }
        unset($block);
        return $blocks;
    }

    /**
     * Nest the block inside the innermost of a chain of groups.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $group
     * @return array<string, mixed>
     */
    private function encloseInGroups(array $block, array $group): array
    {
        if (isset($group['innerBlocks'][0])) {
            $group['innerBlocks'][0] = $this->encloseInGroups($block, $group['innerBlocks'][0]);
            return $group;
        }
        $open = substr((string) $group['innerHTML'], 0, -strlen('</div>'));
        $group['innerBlocks'] = array($block);
        $group['innerContent'] = array($open, null, '</div>');
        return $group;
    }

    /**
     * Nest the block inside an empty box shell, keeping one innerContent slot
     * for it.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $shell
     * @param array<int, array{value: string, transferred: bool}> $labelColors
     * @return array<string, mixed>
     */
    private function encloseInBox(array $block, array $shell, array &$labelColors): array
    {
        // A field box framed by one element with a class and static data
        // attributes (a `<label class>` or `<div class>` around a control) is
        // a native group: same element, same class identity, one editable core
        // block instead of a shell. The attributes ride in its runtime metadata.
        $wrappers = $shell['attrs']['wrappers'] ?? null;
        $rendered = array_filter($shell['_form_box_attributes'] ?? array(), static fn (string $name): bool => str_starts_with($name, 'data-'), ARRAY_FILTER_USE_KEY);
        unset($shell['_form_box_attributes']);
        if ( ! isset($shell['form_control_box']) && str_ends_with((string) ($shell['blockName'] ?? ''), '/layout-shell')
            && is_array($wrappers) && 1 === count($wrappers) && 'div' === ($wrappers[0]['tagName'] ?? null)
            && array( 'class' ) === array_keys(array_diff_key((array) ($wrappers[0]['attributes'] ?? array()), $rendered))
            && '' !== trim((string) $wrappers[0]['attributes']['class']) ) {
            $class = trim((string) $wrappers[0]['attributes']['class']);
            $attrs = array('className' => $class);
            if ( array() !== $rendered ) {
                ksort($rendered);
                $attrs['metadata'][BlockMaterializer::RUNTIME_ATTRIBUTES_KEY] = $rendered;
            }
            $color = $this->takeFieldBoxLabelColor($block, $shell, $labelColors);
            $open = '<div class="wp-block-group' . (null === $color ? '' : ' has-text-color') . ' ' . htmlspecialchars($class, ENT_QUOTES) . '"'
                . (null === $color ? '' : ' style="color:' . $color . '"') . '>';
            if ( null !== $color ) $attrs['style']['color']['text'] = $color;
            return array_replace(array_diff_key($shell, array( 'attrs' => true )), array(
                'blockName' => 'core/group',
                'attrs' => $attrs,
                'innerBlocks' => array( $block ),
                'innerHTML' => $open . '</div>',
                'innerContent' => array( $open, null, '</div>' ),
            ));
        }
        $shell['innerBlocks'] = array($block);
        $shell['innerContent'] = array($shell['innerContent'][0] ?? '', null, $shell['innerContent'][1] ?? '');
        return $shell;
    }

    /**
     * A wrapping label is split into a field group and a provider caption.
     * Keep its colour on the group that replaces the source label, so the
     * caption inherits it rather than independently overriding group edits.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $shell
     * @param array<int, array{value: string, transferred: bool}> $labelColors
     */
    private function takeFieldBoxLabelColor(array $block, array $shell, array &$labelColors): ?string
    {
        $index = $block['form_control_index'] ?? null;
        $id = $shell['_source_provenance_id'] ?? null;
        if ( ! is_int($index) || ! is_int($id) || ! isset($labelColors[$index]) ) return null;
        $source = $this->session->transformationProvenanceState()->sourceElement($id);
        if ( 'label' !== $source?->tagName ) return null;
        // A separate caption element can paint its own text without painting
        // the field box. Leave that case on the provider caption.
        $child = $source->firstElementChild;
        if ( null === $child || null !== $child->nextElementSibling || ! in_array($child->tagName, array('input', 'select', 'textarea'), true) ) return null;
        $labelColors[$index]['transferred'] = true;
        return $labelColors[$index]['value'];
    }

    /** @return array<int, array<string, mixed>> */
    private function choiceGroups(DOMElement $form): array
    {
        $groups = array();
        $this->choiceGroupSelectors = array();
        foreach ( $form->getElementsByTagName('*') as $element ) {
            if ( ! $element instanceof DOMElement || 'true' !== strtolower($element->getAttribute('data-blocks-engine-choice-group')) ) {
                continue;
            }
            $config = json_decode($element->getAttribute('data-blocks-engine-choice-config'), true);
            if ( ! is_array($config) || ! is_array($config['group'] ?? null) || ! is_array($config['choices'] ?? null) || ! is_array($config['states'] ?? null) ) {
                continue;
            }
            $choices = array();
            foreach ( $config['choices'] as $choice ) {
                if ( ! is_array($choice) || ! is_int($choice['index'] ?? null) ) continue;
                $choices[] = array_filter(array(
                    'index' => $choice['index'],
                    'selector' => ArrayField::string($choice, 'selector'),
                    'tag' => ArrayField::string($choice, 'tag'),
                    'id' => ArrayField::string($choice, 'id'),
                    'role' => ArrayField::string($choice, 'role'),
                    'label' => ArrayField::string($choice, 'label'),
                    'observed_choice_key' => ArrayField::string($choice, 'observed_choice_key'),
                    'source_value' => is_scalar($choice['source_value'] ?? null) ? $choice['source_value'] : null,
                ), static fn (mixed $value): bool => null !== $value && '' !== $value);
                if ( ! array_key_exists('source_value', $choices[array_key_last($choices)]) ) $choices[array_key_last($choices)]['source_value'] = null;
            }
            if ( count($choices) < 2 ) continue;
            $this->choiceGroupSelectors[] = SourceDom::elementSelector($element);
            $groups[] = array(
                // The group is a flat record of named source facts (see
                // `CapturedChoiceGroupProjector::boundedGroup()`). Nested values
                // are not part of it, and source markup must not inject them
                // into the form's fallback and runtime entity.
                'group' => array_filter($config['group'], static fn (mixed $value, int|string $key): bool => is_string($key) && is_string($value), ARRAY_FILTER_USE_BOTH),
                'choices' => $choices,
                'observed_transition' => $this->sourceSelection($element, $choices),
            );
        }

        return $groups;
    }

    /**
     * The selection the source document shows, read from each choice's own
     * ARIA state. A choice that states none stays unknown (`null`).
     *
     * @param array<int, array<string, mixed>> $choices
     * @return array{selected_index: ?int, selected: array<int, ?bool>}
     */
    private function sourceSelection(DOMElement $group, array $choices): array
    {
        $selected = array();
        foreach ( $choices as $position => $choice ) {
            // The capture binds the nth choice to the nth control of its tag and role.
            $nodes = array();
            foreach ( '' === ($choice['tag'] ?? '') ? array() : $group->getElementsByTagName((string) $choice['tag']) as $node ) {
                if ( $node instanceof DOMElement && strtolower($node->getAttribute('role')) === strtolower((string) ($choice['role'] ?? '')) ) {
                    $nodes[] = $node;
                }
            }
            $node = $nodes[$choice['index']] ?? null;
            $selected[$position] = null;
            foreach ( array('aria-pressed', 'aria-checked', 'aria-selected') as $attribute ) {
                if ( $node instanceof DOMElement && $node->hasAttribute($attribute) ) {
                    $selected[$position] = 'true' === strtolower(trim($node->getAttribute($attribute)));
                    break;
                }
            }
        }
        $chosen = array_keys($selected, true, true);

        return array(
            'selected_index' => 1 === count($chosen) ? $chosen[0] : null,
            'selected' => $selected,
        );
    }

    /**
     * A label beside the controls slot stays on the page with the rest of the
     * form. The provider keeps it as the control's name and must not show it again.
     *
     * @param array<int, array<string, mixed>> $controls
     * @param array<int, DOMElement> $elements
     * @param array<string, mixed> $slot
     * @return array<int, array<string, mixed>>
     */
    private function withPageLabelsUnseen(array $controls, array $elements, array $slot): array
    {
        $id = $slot['_source_provenance_id'] ?? null;
        $slotPath = is_int($id) ? $this->session->transformationProvenanceState()->sourceElement($id)?->getNodePath() : null;
        foreach ( null === $slotPath ? array() : $elements as $element ) {
            $label = $this->metadataBuilder->labelElement($element);
            if ( null === $label || str_starts_with($label->getNodePath() . '/', $slotPath . '/') ) {
                continue;
            }
            $index = array_search(SourceDom::elementSelector($element), array_column($controls, 'selector'), true);
            if ( is_int($index) && isset($controls[$index]['label']) ) {
                $controls[$index]['label_visible'] = false;
            }
        }
        return $controls;
    }

    /**
     * @param array<string, mixed> $readable
     * @param array<string, mixed> $slot
     * @return array<string, mixed>|null
     */
    private function readableSlot(array $readable, array $slot, DOMElement $form): ?array
    {
        $provenance = $this->session->transformationProvenanceState();
        $path = static function (array $block) use ($provenance): ?string {
            $id = $block['_source_provenance_id'] ?? null;
            $source = is_int($id) ? $provenance->sourceElement($id) : null;
            return $source?->getNodePath();
        };
        $slotPath = $path($slot);
        if ( null === $slotPath || ! str_starts_with($slotPath, $form->getNodePath() . '/') ) {
            return null;
        }
        $find = static function (array $block) use (&$find, $path, $slotPath): ?array {
            if ( $slotPath === $path($block) ) {
                return $block;
            }
            foreach ( $block['innerBlocks'] ?? array() as $inner ) {
                $match = is_array($inner) ? $find($inner) : null;
                if ( null !== $match ) {
                    return $match;
                }
            }
            return null;
        };

        $match = $find($readable);
        $indexes = static function (array $block) use (&$indexes): array {
            $found = isset($block['form_control_index']) ? array($block['form_control_index']) : array();
            foreach ( $block['innerBlocks'] ?? array() as $inner ) {
                if ( is_array($inner) ) {
                    $found = array_merge($found, $indexes($inner));
                }
            }
            return $found;
        };

        // A control the form captures outside the slot (a `form=` peer)
        // still belongs to the provider form, so the whole form stays.
        if ( null === $match || count($indexes($match)) !== count($indexes($readable)) ) {
            return null;
        }

        // Providers read the root as the form itself; it keeps its frame and
        // holds the slot as its only content.
        $content = $readable['innerContent'] ?? array();
        $open = is_string($content[0] ?? null) ? $content[0] : '';
        $close = is_string($content[count($content) - 1] ?? null) && count($content) > 1 ? $content[count($content) - 1] : '';
        $readable['innerBlocks'] = array($match);
        $readable['innerContent'] = array($open, null, $close);

        return $readable;
    }
}
