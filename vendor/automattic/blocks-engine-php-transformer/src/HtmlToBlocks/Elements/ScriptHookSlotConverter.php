<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\FormControlClassifier;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\ScriptHookEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorLayoutOwnership;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ElementPresentationResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/** Native carriers for script-addressed slots with no useful static fallback. */
final class ScriptHookSlotConverter
{
    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly ElementPresentationResolver $styles,
        private readonly AuthorLayoutOwnership $layout,
        private readonly ImageLowering $images,
        private readonly AuthoredFormControlBlockConverter $controls,
        private readonly InertScaffoldingSuppressor $scaffolding
    ) {}

    /** @return array<string,mixed>|null */
    public function emptySlot(DOMElement $element, string $tag): ?array
    {
        $heading = 1 === preg_match('/^h[1-6]$/D', $tag);
        if ((!$heading && !in_array($tag, array('img', 'div', 'section', 'ul', 'p', 'span'), true))
            || 0 !== $element->childElementCount || '' !== trim($element->textContent)
            || $this->scaffolding->isCascadedMeasurementCopy($element)
            || $this->scaffolding->isOffCanvasMeasuringCopy($element)
            || $this->scaffolding->isReplacedMenuHolder($element)) {
            return null;
        }
        if ('img' === $tag) return $this->images->convertImage($element, allowEmpty: true);
        if (in_array($tag, array('div', 'section', 'span'), true)) {
            $attrs = $this->layout->cssOwnedGroupAttributes($element);
            // A standalone span has no block footprint until author CSS gives it one.
            if ('span' === $tag) {
                $attrs['tagName'] = 'span';
                $attrs['metadata'][BlockFactory::SCRIPT_HOOK_INLINE_SLOT] = true;
            }
            return $this->blocks->createBlock('core/group', $attrs, array(), $element);
        }
        $attrs = 'ul' === $tag && $this->layout->isCssOwnedGridElement($element)
            ? $this->layout->cssOwnedGridAttributes($element)
            : $this->styles->presentationAttributes($element, array(), array('text-align'));
        if ($heading) $attrs['level'] = (int) $tag[1];
        if ('p' === $tag || $heading) {
            $attrs['className'] = SourceDom::mergeClassNames((string) ($attrs['className'] ?? ''), RichTextElementConverter::EMPTY_SOURCE_PARAGRAPH_CLASS);
        }
        return $this->blocks->createBlock($heading ? 'core/heading' : ('ul' === $tag ? 'core/list' : 'core/paragraph'), $attrs, array(), $element);
    }

    /** @param array<string,mixed>|null $block */
    private static function needsFieldCarrier(?array $block, DOMElement $element): bool
    {
        if (null === $block || 'core/paragraph' === $block['blockName']) return true;
        if (isset($block['attrs']['metadata']['blocksEngineInput']) || isset($block['attrs']['metadata']['blocksEngineTextarea']) || isset($block['attrs']['metadata']['blocksEngineSelect'])) return false;
        $tag = strtolower($element->tagName);
        if (!preg_match('/<' . $tag . '\b/i', $block['innerHTML'] ?? '')) return false;
        // Some existing control blocks lower without copying the data hooks.
        return (bool) array_diff_assoc(SourceDom::safeDataAttributes($element), $block['attrs']['dataAttributes'] ?? array());
    }

    /** @param array<string,mixed>|null $block @return array<string,mixed>|null */
    public function field(DOMElement $element, ScriptHookEvidence $evidence, ?array $block): ?array
    {
        $label = null;
        if ('label' === strtolower($element->tagName)) {
            $fields = FormControlClassifier::controlElements($element);
            if (1 !== count($fields)) return null;
            $label = $element;
            $element = $fields[0];
        }
        if (!ScriptHookEvidence::isStandaloneField($element) || !$evidence->retains($element) || !self::needsFieldCarrier($block, $element)) return null;
        return match (strtolower($element->tagName)) {
            'input' => $this->controls->input($element, $label, true, true),
            'select' => $this->controls->select($element, true, $label, true, allowEmpty: true),
            'textarea' => $this->controls->textarea($element, $label, true, preserveDataAttributes: true),
            'output' => 0 === $element->childElementCount ? $this->controls->input($element, null, true, true) : null,
            default => null,
        };
    }
}
