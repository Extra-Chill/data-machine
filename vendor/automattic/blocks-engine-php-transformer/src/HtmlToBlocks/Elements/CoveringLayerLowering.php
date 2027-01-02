<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * A solid layer laid behind a box's content is the box's background.
 *
 * Site builders paint a section with an empty, absolutely positioned layer
 * before its content: `<section><div class="layer"><div class="fill"></div>
 * <div class="media"></div></div><div class="content">…</div></section>`.
 * Lowered as written, the section holds a Group around an empty Group, and
 * its colour is on neither the section nor anything an editor would look for.
 *
 * The box takes the colour as its own background and the layer is dropped when
 * the box tree proves both paint the same pixels at every captured viewport
 * ({@see BoxTreeWrapperEvidence::coveringLayerColor()}). Between those widths,
 * no author rule may change the colour, the layer's position or its display,
 * no interaction state may repaint either box, no other element's rules may
 * read the layer, and nothing may name it.
 */
final class CoveringLayerLowering
{
    private const BOX_TAGS = array('div', 'section', 'header', 'footer', 'main', 'article', 'aside');
    private const LAYER_TAGS = array('div', 'span');
    private const STATES = array('hover', 'focus', 'focus-visible', 'focus-within', 'active');
    private const MAX_VARIABLE_DEPTH = 8;

    /** The values that keep an absolutely placed part on its box's edges. */
    private const COVERING_VALUES = array(
        'width' => '/^(?:100%|auto)$/', 'height' => '/^(?:100%|auto)$/',
        'min-width' => '/^(?:0(?:px)?|auto|100%)$/', 'min-height' => '/^(?:0(?:px)?|auto|100%)$/',
        'max-width' => '/^(?:none|100%)$/', 'max-height' => '/^(?:none|100%)$/',
        'top' => '/^(?:0(?:px)?|auto)$/', 'right' => '/^(?:0(?:px)?|auto)$/', 'bottom' => '/^(?:0(?:px)?|auto)$/', 'left' => '/^(?:0(?:px)?|auto)$/',
        'inset' => '/^(?:0(?:px)?\s*){1,4}$/', 'transform' => '/^none$/', 'translate' => '/^none$/', 'scale' => '/^none$/',
        'margin' => '/^(?:0(?:px)?\s*){1,4}$/', 'padding' => '/^(?:0(?:px)?\s*){1,4}$/', 'border' => '/^(?:0(?:px)?|none)$/',
        'border-radius' => '/^0(?:px)?$/', 'clip-path' => '/^none$/',
    );

    public function __construct(
        private readonly BoxTreeWrapperEvidence $evidence,
        private readonly AuthorStyleAnalysis $authorStyles,
        private readonly StyleResolver $styles,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly SolidFillLayerLowering $fills,
        private readonly AuthorSelectorProjectionState $projections
    ) {
    }

    /** Paint every proven box with its layer's colour; returns how many layers were dropped. */
    public function lower(DOMElement $root): int
    {
        if (! $this->evidence->hasEvidence()) return 0;
        $folds = array();
        $references = SolidFillLayerLowering::references($root);
        foreach ($root->getElementsByTagName('*') as $box) {
            if (! $box instanceof DOMElement || ! in_array(strtolower($box->tagName), self::BOX_TAGS, true)) continue;
            $layer = $box->firstElementChild;
            if (null === $layer || null === $layer->nextElementSibling || ! self::isEmptyLayer($layer)) continue;
            $color = $this->color($box, $layer, $references);
            if (null !== $color) $folds[] = array($box, $layer, $color);
        }
        if (array() === $folds) return 0;
        // Selector markers are recorded by node path, and dropping a layer
        // renumbers the elements beside it and everything in them.
        $paths = array();
        foreach ($root->ownerDocument?->getElementsByTagName('*') ?? array() as $element) $paths[] = array($element, $element->getNodePath() ?? '');
        foreach ($folds as [$box, $layer, $color]) {
            SourceDeclarations::addInline($box, 'background-color:' . $color);
            $box->removeChild($layer);
        }
        $moves = array();
        foreach ($paths as [$element, $path]) $moves[$path] = $element->isConnected ? $element->getNodePath() : null;
        $this->projections->moveSourcePaths($moves);

        return count($folds);
    }

    /** A plain container tree with no text, name, role or behaviour. */
    private static function isEmptyLayer(DOMElement $layer): bool
    {
        if ('' !== trim((string) $layer->textContent)) return false;
        foreach (array($layer, ...SourceDom::descendantElements($layer)) as $part) {
            if (! in_array(strtolower($part->tagName), self::LAYER_TAGS, true)) return false;
            foreach ($part->attributes ?? array() as $attribute) {
                $name = strtolower($attribute->name);
                if (! in_array($name, array('class', 'style', 'id'), true) && ! str_starts_with($name, 'data-')) return false;
            }
        }

        return true;
    }

    /** @param array<string, list<DOMElement>> $references */
    private function color(DOMElement $box, DOMElement $layer, array $references): ?string
    {
        $color = $this->evidence->coveringLayerColor($box, $layer);
        if (null === $color || ! $this->boxTakesColor($box)) return null;
        $parts = array($layer, ...SourceDom::descendantElements($layer));
        foreach ($parts as $part) {
            if ($this->runtimeIslands->isRuntimeDomTarget($part) || $this->fills->referenced($part, $references) || ! $this->paintIsSettled($part)) return null;
        }
        if (! $this->coversAtEveryWidth($box, $layer)) return null;
        foreach (SourceDom::descendantElements($box) as $element) {
            // Markup only another device shows was not observed.
            if (! $this->evidence->isObserved($element) && $this->declaresNegativeLayer($element)) return null;
        }

        return $this->authorStyles->isUnreadByOtherElements($layer) ? $color : null;
    }

    /**
     * Whether the layer and the part that paints it stay as large as the box
     * between the captured widths: every size and offset a rule gives them, at
     * any width, is the box's own edge, and the box has no padding a layer
     * without offsets would start inside.
     */
    private function coversAtEveryWidth(DOMElement $box, DOMElement $layer): bool
    {
        $conditional = $this->styles->conditionalStyle();
        foreach (array($layer, ...SourceDom::descendantElements($layer)) as $part) {
            foreach ($conditional->authorDeclaredValuesAtAnyViewport($part, array_keys(self::COVERING_VALUES)) as $property => $values) {
                foreach ($values as $value) {
                    if (1 !== preg_match(self::COVERING_VALUES[$property], self::comparable($value))) return false;
                }
            }
        }
        foreach ($conditional->authorDeclaredValuesAtAnyViewport($layer, array('position'))['position'] ?? array() as $position) {
            if ('absolute' !== self::comparable($position)) return false;
        }
        foreach ($conditional->authorDeclaredValuesAtAnyViewport($box, array('padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', ...self::BORDER_PROPERTIES)) as $property => $values) {
            foreach ($values as $value) {
                if (1 === preg_match('/^(?:(?:0(?:px)?|none)(?:\s+|$))+$/', self::comparable($value))) continue;
                if (! str_starts_with($property, 'border') || ! self::isOpaqueBorder($property, self::comparable($value)) || $this->isChangedByState($box, self::BORDER_PROPERTIES)) return false;
            }
        }

        return true;
    }

    /** Everything that says how a box's border looks. */
    private const BORDER_PROPERTIES = array(
        'border', 'border-width', 'border-style', 'border-color', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
        'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
    );

    /** Whether nothing behind the border shows through it: its lines are solid or none, its colours are written and opaque. */
    private static function isOpaqueBorder(string $property, string $value): bool
    {
        $rest = preg_replace('/rgb\(\s*\d+\s*,\s*\d+\s*,\s*\d+\s*\)|rgba\(\s*\d+\s*,\s*\d+\s*,\s*\d+\s*,\s*1(?:\.0+)?\s*\)|#(?:[0-9a-f]{3}|[0-9a-f]{6})(?![0-9a-f])/', '', $value, -1, $colors);
        // A shorthand that names no colour takes the text's.
        if (0 === $colors && str_contains((string) $rest, 'solid') && ! str_ends_with($property, '-style')) return false;

        return 1 === preg_match('/^(?:\s*(?:solid|none|\d*\.?\d+(?:px)?))*\s*$/', (string) $rest);
    }

    /** @param list<string> $properties */
    private function isChangedByState(DOMElement $box, array $properties): bool
    {
        foreach (self::STATES as $state) {
            foreach ($properties as $property) if (null !== $this->styles->statePaintValue($box, $state, $property)) return true;
        }

        return false;
    }

    /** Whether an inline colour on the box shows at rest, in every state and at every width. */
    private function boxTakesColor(DOMElement $box): bool
    {
        $declared = $this->styles->conditionalStyle()->authorDeclaredValuesAtAnyViewport($box, array('background', 'background-color', 'background-image', 'background-clip'));
        foreach ($declared as $values) {
            foreach ($values as $value) {
                // Shorthands that reset the background, as `none` or `0 0`.
                if (1 !== preg_match('/^(?:(?:none|transparent|initial|unset|repeat|scroll|border-box|0(?:px|%)?)(?:\s+|$))+$/i', trim($value))) return false;
            }
        }

        return ! $this->isRepaintedByState($box);
    }

    /** Whether the part paints the same colour, or none, at every width and in every state. */
    private function paintIsSettled(DOMElement $part): bool
    {
        if ($this->isRepaintedByState($part)) return false;
        $declared = $this->styles->conditionalStyle()->authorDeclaredValuesAtAnyViewport($part, array('background', 'background-color', 'background-image', 'display', 'visibility', 'opacity'));
        foreach ($declared as $property => $values) {
            if (1 < count(array_unique(array_map(self::comparable(...), $values))) && ! str_starts_with($property, 'background')) return false;
        }
        foreach (array('background', 'background-color', 'background-image') as $property) {
            foreach ($declared[$property] ?? array() as $value) {
                if (! $this->variablesAreSettled($value, $part, self::MAX_VARIABLE_DEPTH)) return false;
            }
        }

        return ! $this->styles->conditionalStyle()->hasConditionalStyleFamily($part, 'background')
            || $this->styles->conditionalStyle()->conditionalStyleFamilyRepeatsResting($part, 'background');
    }

    /** Whether every custom property the value reads is stated once, with one value, where it is inherited from. */
    private function variablesAreSettled(string $value, DOMElement $reader, int $depth): bool
    {
        if (0 === (int) preg_match_all('/var\(\s*(--[\w-]+)/', $value, $names)) return true;
        if (0 === $depth) return false;
        foreach (array_unique($names[1]) as $name) {
            for ($element = $reader; $element instanceof DOMElement; $element = $element->parentNode) {
                $values = array_values(array_unique(array_map(self::comparable(...), $this->styles->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array($name))[strtolower($name)] ?? array())));
                if (array() === $values) continue;
                if (1 < count($values) || ! $this->variablesAreSettled($values[0], $element, $depth - 1)) return false;
                break;
            }
        }

        return true;
    }

    private function isRepaintedByState(DOMElement $element): bool
    {
        foreach (self::STATES as $state) {
            if (null !== $this->styles->statePaintValue($element, $state, 'background-color')) return true;
        }

        return false;
    }

    private function declaresNegativeLayer(DOMElement $element): bool
    {
        foreach ($this->styles->conditionalStyle()->authorDeclaredValuesAtAnyViewport($element, array('z-index'))['z-index'] ?? array() as $value) {
            if (1 !== preg_match('/^(?:auto|\+?\d+)$/', self::comparable($value))) return true;
        }

        return false;
    }

    private static function comparable(string $value): string
    {
        return CssValueInspector::comparable(CssValueInspector::withoutImportant($value));
    }
}
