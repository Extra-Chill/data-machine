<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CaptureReplayScripts;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMDocument;
use DOMElement;
use DOMText;

/**
 * Reads one route's box-tree evidence (`box-tree/<route>.json`, schema
 * `blocks-engine/box-tree/v2` or compact v3, read through
 * {@see BoxTree::read()}) and answers, for a source wrapper, whether
 * its box is neutral or can be restated at every captured viewport (ADR 0006).
 *
 * Source elements map to evidence nodes by `data-blocks-engine-node-id`. The
 * carrier is read once, when the parsed source document is bound
 * ({@see self::bindSourceDocument()}): each element's id is recorded here and
 * the attribute is removed from the DOM, so the document every later stage
 * reads and serializes is the one a route without evidence would read. An
 * element whose id is missing, unknown, invalid or duplicated in the document,
 * or that a later stage created, has no evidence and is `load_bearing`.
 *
 * A wrapper is `neutral` when at every viewport it is visible, paints nothing,
 * clips nothing, is static (or relative with inert offsets and no absolute
 * descendant relying on it as a containing block), has no explicit z-index or
 * animation, fills its parent's content box if it floats, and its single
 * element child's border box equals its own. Offsets are read
 * as `getComputedStyle` reports them, resolved to px, so `auto` and `0px` are
 * both inert; a static wrapper's offsets apply to nothing and are ignored.
 * A relative wrapper with a non-zero offset moves its box and is
 * `load_bearing`. Each answer carries the first failing reason.
 */
final class BoxTreeWrapperEvidence
{
    public const NEUTRAL = 'neutral';
    public const LOAD_BEARING = 'load_bearing';

    /**
     * The captured text styles a block's inline content takes from it: the
     * inherited text properties and the decoration its parent propagates.
     */
    /** Used styles that size an inline box and place its baseline. */
    private const LINE_METRIC_PROPERTIES = array('font-family', 'font-size', 'font-weight', 'font-style', 'line-height');

    /** Elements whose inline box is their replaced content, not their font. */
    private const REPLACED_ELEMENTS = array(
        'img', 'svg', 'video', 'audio', 'canvas', 'iframe', 'object', 'embed', 'picture', 'input', 'select', 'textarea', 'button', 'math',
    );

    private const PARENT_TEXT_PROPERTIES = array(
        'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height',
        'letter-spacing', 'word-spacing', 'text-align', 'text-transform', 'text-indent', 'text-shadow',
        'white-space', 'word-break', 'overflow-wrap', 'visibility',
        'text-decoration-line', 'text-decoration-color', 'text-decoration-style',
    );

    /** Border boxes within this many CSS pixels are equal. */
    private const BOX_TOLERANCE = 0.5;

    /** @var list<string> */
    private array $viewports = array();

    /** @var array<string, float> Captured viewport widths in CSS px, by name. */
    private array $viewportWidths = array();

    /** @var array<string, array<string, mixed>> */
    private array $nodes = array();

    /**
     * Bound source elements and their node ids. Strong references keep each
     * element's PHP object, and so its identity, alive for the transform.
     *
     * @var \SplObjectStorage<DOMElement, string>
     */
    private \SplObjectStorage $boundIds;

    /** The text of the bound document's inline scripts. */
    private string $sourceScriptText = '';

    /** @param array<string, mixed> $tree A decoded box-tree sidecar, or an empty array. */
    public function __construct(array $tree = array())
    {
        $this->boundIds = new \SplObjectStorage();
        $tree = BoxTree::read($tree);
        if (null === $tree || ! is_array($tree['viewports'] ?? null) || ! is_array($tree['nodes'] ?? null)) return;
        $viewports = array();
        $widths = array();
        foreach ($tree['viewports'] as $name => $viewport) {
            if (! is_string($name) || '' === $name || ! is_array($viewport)) return;
            $viewports[] = $name;
            $width = $viewport['width'] ?? null;
            if ((is_int($width) || is_float($width)) && $width > 0) $widths[$name] = (float) $width;
        }
        if (array() === $viewports) return;
        $nodes = array();
        foreach ($tree['nodes'] as $id => $node) {
            if (! BoxTree::validId($id) || ! is_array($node) || ! is_array($node['viewports'] ?? null)) continue;
            $nodes[(string) $id] = $node;
        }
        $this->viewports = $viewports;
        $this->viewportWidths = $widths;
        $this->nodes = $nodes;
    }

    /**
     * Reads and removes the capture node-id carrier from a parsed source
     * document. Every element whose id names an evidence node, and is unique
     * in the document, is bound to it; the carrier is removed from every
     * element either way, so it never reaches any emitted artifact. Inline
     * script text of the whole source (`$sourceHtml`) is kept as what page
     * scripts may read.
     */
    public function bindSourceDocument(DOMDocument $document, string $sourceHtml = ''): void
    {
        $ids = array();
        $counts = array();
        foreach (iterator_to_array($document->getElementsByTagName('*')) as $element) {
            if (! $element instanceof DOMElement || ! $element->hasAttribute(BoxTree::NODE_ATTRIBUTE)) continue;
            $id = $element->getAttribute(BoxTree::NODE_ATTRIBUTE);
            if ('' === $id) continue;
            $counts[$id] = ($counts[$id] ?? 0) + 1;
            $ids[] = array($element, $id);
        }
        BoxTree::removeEvidenceAttributes($document);
        foreach ($ids as [$element, $id]) {
            // A duplicated id identifies no single source element.
            if (1 === $counts[$id] && isset($this->nodes[$id])) $this->boundIds[$element] = $id;
        }
        // Head and body scripts alike, as authored.
        $scripts = array();
        preg_match_all('@<script\b([^>]*)>(.*?)</script\s*>@is', CaptureReplayScripts::withoutReplayScripts($sourceHtml), $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            // Data blocks (JSON, templates) are not scripts.
            if (1 === preg_match('/\btype\s*=\s*["\']?\s*([^"\'\s>]+)/i', $match[1], $type)
                && ! in_array(strtolower($type[1]), array('module', 'text/javascript', 'application/javascript', 'text/ecmascript', 'application/ecmascript'), true)) continue;
            $scripts[] = $match[2];
        }
        $this->sourceScriptText = implode("\n", $scripts);
    }

    /** The bound source document's inline script text: what page scripts may read. */
    public function sourceScriptText(): string
    {
        return $this->sourceScriptText;
    }

    /** The evidence node id bound to a source element, if any. */
    public function nodeId(DOMElement $element): ?string
    {
        return $this->boundIds->offsetExists($element) ? $this->boundIds[$element] : null;
    }

    /** Whether this route carries any usable evidence. */
    public function hasEvidence(): bool
    {
        return array() !== $this->nodes;
    }

    public function isNeutral(DOMElement $wrapper): bool
    {
        return self::NEUTRAL === $this->classify($wrapper)['state'];
    }

    /**
     * @return array{state: string, reason: string}
     */
    public function classify(DOMElement $wrapper, bool $restate = false): array
    {
        $node = $this->node($wrapper);
        if (null === $node) return self::answer(self::LOAD_BEARING, 'no_evidence');
        $child = null;
        foreach ($wrapper->childNodes as $childNode) {
            if ($childNode instanceof DOMText && '' !== trim($childNode->data)) return self::answer(self::LOAD_BEARING, 'text_content');
            if (! $childNode instanceof DOMElement) continue;
            if (null !== $child) return self::answer(self::LOAD_BEARING, 'not_single_child');
            $child = $childNode;
        }
        if (null === $child) return self::answer(self::LOAD_BEARING, 'not_single_child');
        $childNode = $this->node($child);
        if (null === $childNode) return self::answer(self::LOAD_BEARING, 'child_no_evidence');

        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            $childObservation = self::observation($childNode, $viewport);
            if (null === $observation || null === $childObservation) return self::answer(self::LOAD_BEARING, 'missing_viewport:' . $viewport);
            $styles = $observation['used_styles'];
            $box = $observation['border_box'];
            if ('none' === self::style($styles, 'display') || $box['width'] <= 0.0) return self::answer(self::LOAD_BEARING, 'hidden:' . $viewport);
            $paintStyles = $styles;
            if ($restate && '1' === self::style($childObservation['used_styles'], 'opacity')) $paintStyles['opacity'] = '1';
            $paint = self::paintReason($paintStyles);
            // A clip lands on a child sharing the wrapper's border box, with
            // no border on either: the same padding box clips the same content.
            if (null !== $paint && $restate && str_starts_with($paint, 'overflow-') && $this->clipTransfersTo($wrapper, $child)) $paint = self::paintReason($paintStyles, true);
            if (null !== $paint) return self::answer(self::LOAD_BEARING, 'paint:' . $paint);
            // A float that fills its parent's content box, as its child
            // fills it, places nothing beside or after it differently.
            if ('none' !== self::style($styles, 'float') && ! $this->fillsParentContentBox($wrapper, $box, $viewport)) return self::answer(self::LOAD_BEARING, 'float');
            if ('auto' !== self::style($styles, 'z-index')) return self::answer(self::LOAD_BEARING, 'z_index');
            $animation = $styles['animation-name'] ?? 'none';
            if (! is_string($animation) || 'none' !== self::comparable($animation)) return self::answer(self::LOAD_BEARING, 'animation');
            $position = self::style($styles, 'position');
            if ('relative' === $position) {
                foreach (array('top', 'right', 'bottom', 'left') as $side) {
                    $offset = self::style($styles, $side);
                    if ('auto' !== $offset && ! self::zeroLength($offset)) return self::answer(self::LOAD_BEARING, 'inset:' . $side);
                }
                if ($this->containsOutOfFlowFor($wrapper, $viewport) && (! $restate || ! $this->positionTransfersTo($wrapper, $child))) return self::answer(self::LOAD_BEARING, 'containing_block');
            } elseif ('static' !== $position) {
                return self::answer(self::LOAD_BEARING, 'position:' . $position);
            }
            if (! self::sameBox($box, $childObservation['border_box'])) {
                $kind = self::geometryKind($styles);
                if (! $restate || ! $this->insetTransfersTo($wrapper, $child)) {
                    $detail = 'inset' === $kind && $restate ? ':' . $this->insetRefusal($wrapper, $child) : '';
                    return self::answer(self::LOAD_BEARING, 'child_box_differs:' . $kind . ':' . $viewport . $detail);
                }
            }
        }
        return self::answer(self::NEUTRAL, 'neutral');
    }

    /** Classify the observed geometry, not selector or site names. */
    private static function geometryKind(array $styles): string
    {
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            $padding = self::pixels(self::style($styles, 'padding-' . $side));
            if (null !== $padding && $padding > 0) return 'inset';
        }
        if ('auto' === self::style($styles, 'margin-left') && 'auto' === self::style($styles, 'margin-right')
            && ('none' !== self::style($styles, 'max-width') || 'auto' !== self::style($styles, 'width'))) return 'width_centering';
        $height = self::pixels(self::style($styles, 'min-height'));
        return null !== $height && $height > 0 ? 'min_height' : 'other';
    }

    /**
     * Inset restatement expands a paint-free, geometry-free child border box
     * by exactly the wrapper padding. Its content stays at the same coordinates.
     * Missing evidence, child sizing, margins and formatting contexts refuse.
     */
    public function insetTransfersTo(DOMElement $wrapper, DOMElement $child): bool
    {
        $parentNode = $this->node($wrapper);
        $childNode = $this->node($child);
        if (null === $parentNode || null === $childNode || $child->parentNode !== $wrapper) return false;
        foreach ($this->viewports as $viewport) {
            $parent = self::observation($parentNode, $viewport);
            $leaf = self::observation($childNode, $viewport);
            if (null === $parent || null === $leaf) return false;
            $styles = $leaf['used_styles'];
            if (null !== self::paintReason($styles) || 'block' !== self::style($styles, 'display')
                || 'static' !== self::style($styles, 'position') || 'none' !== self::style($styles, 'float')) return false;
            $expanded = $leaf['border_box'];
            $padding = array();
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                if (! self::zeroLength(self::style($styles, 'padding-' . $side))
                    || ! self::zeroLength(self::style($styles, 'margin-' . $side))
                    || ! self::noBorder(self::style($styles, 'border-' . $side))) return false;
                $padding[$side] = self::pixels(self::style($parent['used_styles'], 'padding-' . $side));
                if (null === $padding[$side] || $padding[$side] < 0) return false;
            }
            $expanded['x'] -= $padding['left'];
            $expanded['y'] -= $padding['top'];
            $expanded['width'] += $padding['left'] + $padding['right'];
            $expanded['height'] += $padding['top'] + $padding['bottom'];
            if (! self::sameBox($expanded, $parent['border_box'])) return false;
        }
        return true;
    }

    /** Explain the first unproven inset without changing the all-viewport proof. */
    private function insetRefusal(DOMElement $wrapper, DOMElement $child): string
    {
        foreach ($this->viewports as $viewport) {
            $parent = self::observation($this->node($wrapper) ?? array(), $viewport);
            $leaf = self::observation($this->node($child) ?? array(), $viewport);
            if (null === $parent || null === $leaf) return 'missing_evidence:' . $viewport;
            $styles = $leaf['used_styles'];
            $paint = self::paintReason($styles);
            if (null !== $paint) return 'child_paints:' . $paint . ':' . $viewport;
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                if (! self::zeroLength(self::style($styles, 'margin-' . $side))) return 'child_margin:' . $side . ':' . $viewport;
                if (! self::zeroLength(self::style($styles, 'padding-' . $side))) return 'child_padding:' . $side . ':' . $viewport;
            }
            if ('block' !== self::style($styles, 'display') || 'static' !== self::style($styles, 'position') || 'none' !== self::style($styles, 'float')) return 'child_formatting_context:' . $viewport;
        }
        return 'expanded_box_mismatch';
    }

    /** A relative containing block moves only onto an unpositioned equal padding box. */
    public function positionTransfersTo(DOMElement $wrapper, DOMElement $child): bool
    {
        if (! $this->insetTransfersTo($wrapper, $child) && ! $this->paddingBoxIsShared($wrapper, $child)) return false;
        $positions = $this->usedValues($wrapper, 'position');
        if (null === $positions) return false;
        foreach ($positions as $position) if ('relative' !== $position) return false;
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            $values = $this->usedValues($wrapper, $side);
            if (null === $values) return false;
            foreach ($values as $value) if ('auto' !== $value && ! self::zeroLength($value)) return false;
        }
        // Observe descendants too: missing evidence must not silently establish a new containing block.
        foreach ($wrapper->getElementsByTagName('*') as $descendant) {
            if (null === $this->usedValues($descendant, 'position')) return false;
        }
        return true;
    }

    /**
     * Whether the child's padding box is the wrapper's at every captured
     * viewport, the containing block a relative wrapper gives positioned
     * descendants: neither has a border, the wrapper has no padding, and
     * their border boxes coincide. The child's own padding lies inside its
     * padding box, so it does not move that box. Becoming relative changes
     * nothing else on the child: it is an in-flow block, and its `z-index`
     * and offsets are `auto` (or zero), so neither starts to apply.
     */
    private function paddingBoxIsShared(DOMElement $wrapper, DOMElement $child): bool
    {
        $wrapperNode = $this->node($wrapper);
        $childNode = $this->node($child);
        if (null === $wrapperNode || null === $childNode || $child->parentNode !== $wrapper || ! $this->bordersAndPaddingAreZero($wrapper)) return false;
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($wrapperNode, $viewport);
            $inner = self::observation($childNode, $viewport);
            if (null === $outer || null === $inner || ! self::sameBox($outer['border_box'], $inner['border_box'])) return false;
            $styles = $inner['used_styles'];
            if ('block' !== self::style($styles, 'display') || 'static' !== self::style($styles, 'position')
                || 'none' !== self::style($styles, 'float') || 'auto' !== self::style($styles, 'z-index')) return false;
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                if (! self::noBorder(self::style($styles, 'border-' . $side))) return false;
                $offset = self::style($styles, $side);
                if ('auto' !== $offset && ! self::zeroLength($offset)) return false;
            }
        }
        return true;
    }

    /**
     * Whether a percentage on the child resolves after the fold as it did
     * before (#8270): the child's containing block moves from the wrapper's
     * content box to the wrapper's own containing block, and the two are the
     * same box at every captured viewport. The wrapper is in flow (static or
     * relative) in a block container, has no padding or border, fills that
     * parent's content box, and shares its border box with the child.
     *
     * A grid parent qualifies too ({@see self::gridAreaTransfers()}): the
     * wrapper's containing block is then its grid area, which the child takes
     * over as the grid's sole item.
     */
    public function containingBlockTransfers(DOMElement $wrapper, DOMElement $child): bool
    {
        $wrapperNode = $this->node($wrapper);
        $childNode = $this->node($child);
        $parent = $wrapper->parentNode;
        $parentNode = $parent instanceof DOMElement ? $this->node($parent) : null;
        if (null === $wrapperNode || null === $childNode || null === $parentNode || $child->parentNode !== $wrapper || ! $this->bordersAndPaddingAreZero($wrapper)) return false;
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($wrapperNode, $viewport);
            $inner = self::observation($childNode, $viewport);
            $container = self::observation($parentNode, $viewport);
            if (null === $outer || null === $inner || null === $container) return false;
            $display = self::style($container['used_styles'], 'display');
            if (! in_array(self::style($outer['used_styles'], 'position'), array('static', 'relative'), true)
                || ! self::sameBox($outer['border_box'], $inner['border_box'])
                || ! $this->fillsParentContentBox($wrapper, $outer['border_box'], $viewport)) return false;
            if (in_array($display, array('block', 'flow-root', 'list-item'), true)) continue;
            if (! in_array($display, array('grid', 'inline-grid'), true) || ! $this->gridAreaTransfers($wrapper, $child, $viewport)) return false;
        }
        return true;
    }

    /**
     * Whether, at the viewport, the child of a wrapper in a grid would sit in
     * the wrapper's grid area after the fold, so a percentage on it resolves
     * against the same box. The caller has proven the wrapper in flow,
     * without padding or border, filling the grid's content box and sharing
     * its border box with the child.
     *
     * - The grid has one column track and one row track (the used track
     *   lists, implicit tracks included), each as long as the content box
     *   is: its only grid area is the content box, and every placement lands
     *   in it.
     * - The wrapper is the grid's only in-flow item: every other element
     *   child is out of flow or not rendered, there is no text beside it,
     *   and no generated box of the grid is in flow.
     * - The child takes the wrapper's place unchanged: it is block-level, so
     *   it is not blockified, neither floated nor out of flow, and has no
     *   margin that the grid would stop collapsing; its line placement and
     *   self-alignment agree with the wrapper's (`auto` reads the grid's
     *   `*-items`; `normal` and `stretch` alike fill the area).
     */
    private function gridAreaTransfers(DOMElement $wrapper, DOMElement $child, string $viewport): bool
    {
        $grid = $wrapper->parentNode;
        if (! $grid instanceof DOMElement) return false;
        $gridNode = $this->node($grid);
        $container = null === $gridNode ? null : self::observation($gridNode, $viewport);
        $outer = self::observation($this->node($wrapper) ?? array(), $viewport);
        $inner = self::observation($this->node($child) ?? array(), $viewport);
        if (null === $container || null === $outer || null === $inner) return false;
        $gridStyles = $container['used_styles'];
        $tracks = array();
        foreach (array('columns' => 'width', 'rows' => 'height') as $axis => $length) {
            $list = self::style($gridStyles, 'grid-template-' . $axis);
            $track = 1 === preg_match('/^\S+$/', $list) ? self::pixels($list) : null;
            if (null === $track) return false;
            $tracks[$length] = $track;
        }
        // The wrapper fills the content box, so tracks of its length span it.
        if (abs($tracks['width'] - $outer['border_box']['width']) > self::BOX_TOLERANCE
            || abs($tracks['height'] - $outer['border_box']['height']) > self::BOX_TOLERANCE) return false;
        foreach ($grid->childNodes as $sibling) {
            if ($sibling === $wrapper) continue;
            if ($sibling instanceof DOMText && '' !== trim($sibling->data)) return false;
            if (! $sibling instanceof DOMElement) continue;
            $siblingNode = $this->node($sibling);
            $observation = null === $siblingNode ? null : self::observation($siblingNode, $viewport);
            if (null === $observation || ! self::outOfFlow($observation['used_styles'])) return false;
        }
        $pseudo = $gridNode['viewports'][$viewport]['pseudo'] ?? array();
        if (! is_array($pseudo)) return false;
        foreach ($pseudo as $box) {
            if (! is_array($box) || ! is_array($box['used_styles'] ?? null) || ! self::outOfFlow($box['used_styles'])) return false;
        }
        $styles = $inner['used_styles'];
        if (! in_array(self::style($styles, 'display'), array('block', 'flow-root', 'list-item', 'flex', 'grid'), true)
            || ! in_array(self::style($styles, 'position'), array('static', 'relative'), true)
            || 'none' !== self::style($styles, 'float')) return false;
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            if (! self::zeroLength(self::style($styles, 'margin-' . $side))) return false;
        }
        foreach (array('grid-row-start', 'grid-row-end', 'grid-column-start', 'grid-column-end') as $property) {
            if (self::style($outer['used_styles'], $property) !== self::style($styles, $property)) return false;
        }
        foreach (array('justify-self' => 'justify-items', 'align-self' => 'align-items') as $property => $items) {
            $default = trim(str_replace('legacy', '', self::style($gridStyles, $items)));
            $values = array();
            foreach (array($outer['used_styles'], $styles) as $itemStyles) {
                $value = self::style($itemStyles, $property);
                $value = 'auto' === $value ? $default : $value;
                $values[] = in_array($value, array('', 'normal', 'stretch'), true) ? 'stretch' : $value;
            }
            if ($values[0] !== $values[1]) return false;
        }
        return true;
    }

    /**
     * Whether inline-size containment on `$wrapper` acts on `$child` alike,
     * at every captured viewport, once the child takes the wrapper's place:
     * the child does so in flow ({@see self::containingBlockTransfers()}),
     * neither box has padding or border, so the content box a container
     * query reads is the border box they share, and the child is an in-flow
     * block-level box without margins. Its inline size then comes from its
     * containing block, not its content, contained or not. Layout
     * containment encloses on it what it enclosed on the wrapper: a float or
     * margin inside already ended within the box they share.
     */
    public function inlineSizeContainmentTransfers(DOMElement $wrapper, DOMElement $child): bool
    {
        if (! $this->containingBlockTransfers($wrapper, $child) || ! $this->bordersAndPaddingAreZero($wrapper) || ! $this->bordersAndPaddingAreZero($child)) return false;
        $node = $this->node($child);
        if (null === $node) return false;
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            if (null === $observation) return false;
            $styles = $observation['used_styles'];
            if (! in_array(self::style($styles, 'display'), array('block', 'flow-root', 'list-item', 'flex', 'grid'), true)
                || ! in_array(self::style($styles, 'position'), array('static', 'relative'), true)
                || 'none' !== self::style($styles, 'float')) return false;
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                if (! self::zeroLength(self::style($styles, 'margin-' . $side))) return false;
            }
        }
        return true;
    }

    /** Whether used styles take the box out of flow or leave it unrendered. */
    private static function outOfFlow(array $styles): bool
    {
        return 'none' === self::style($styles, 'display') || in_array(self::style($styles, 'position'), array('absolute', 'fixed'), true);
    }

    /**
     * Whether `$leaf` resolves a moved size declaration to the border box it
     * already has: it sizes its border box, or has no padding or border at any
     * captured viewport.
     */
    public function sizeTransfersTo(DOMElement $leaf): bool
    {
        return $this->bordersAndPaddingAreZero($leaf, true);
    }

    /**
     * Whether a `box-sizing` of `$value` on `$element` leaves every box below
     * it as it was, at every captured viewport. A descendant element, or a
     * generated box of `$element` or of a descendant, may inherit the value
     * (`* { box-sizing: inherit }`). Each one must either already use
     * `$value`, so nothing it inherits changes, or have no padding or border,
     * so either sizing gives the same box. Missing evidence fails.
     */
    public function boxSizingChangeIsInert(DOMElement $element, string $value): bool
    {
        foreach (array_merge(array($element), SourceDom::descendantElements($element)) as $index => $box) {
            $node = $this->node($box);
            if (null === $node) return false;
            foreach ($this->viewports as $viewport) {
                $observation = self::observation($node, $viewport);
                if (null === $observation) return false;
                $styles = 0 === $index ? array() : array($observation['used_styles']);
                $pseudo = $node['viewports'][$viewport]['pseudo'] ?? array();
                if (! is_array($pseudo)) return false;
                foreach ($pseudo as $generated) {
                    if (! is_array($generated) || ! is_array($generated['used_styles'] ?? null)) return false;
                    $styles[] = $generated['used_styles'];
                }
                foreach ($styles as $used) {
                    if ($value !== self::style($used, 'box-sizing') && ! self::paddingAndBorderAreZero($used)) return false;
                }
            }
        }
        return true;
    }

    /**
     * Whether `$element` has no padding or border at any captured viewport,
     * so its content and border boxes coincide and `box-sizing` selects
     * nothing. With `$borderBoxSuffices`, a border-box viewport also passes.
     */
    public function bordersAndPaddingAreZero(DOMElement $element, bool $borderBoxSuffices = false): bool
    {
        $node = $this->node($element);
        if (null === $node) return false;
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            if (null === $observation) return false;
            $styles = $observation['used_styles'];
            if ($borderBoxSuffices && 'border-box' === self::style($styles, 'box-sizing')) continue;
            if (! self::paddingAndBorderAreZero($styles)) return false;
        }
        return true;
    }

    /** @param array<string, mixed> $styles */
    private static function paddingAndBorderAreZero(array $styles): bool
    {
        foreach (array('padding-top', 'padding-right', 'padding-bottom', 'padding-left') as $property) {
            if (! self::zeroLength(self::style($styles, $property))) return false;
        }
        foreach (array('border-top', 'border-right', 'border-bottom', 'border-left') as $property) {
            if (! self::noBorder(self::style($styles, $property))) return false;
        }
        return true;
    }

    /**
     * The element's used value of `$property` at every captured viewport,
     * normalized for comparison, or null when the element (or any viewport
     * of it) has no evidence.
     *
     * @return array<string, string>|null
     */
    public function usedValues(DOMElement $element, string $property): ?array
    {
        $node = $this->node($element);
        if (null === $node) return null;
        $values = array();
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            if (null === $observation || ! array_key_exists($property, $observation['used_styles'])) return null;
            $values[$viewport] = self::style($observation['used_styles'], $property);
        }
        return $values;
    }

    /**
     * The element's observed border-box width and height at every captured
     * viewport, ordered narrowest first, or null when any viewport lacks
     * a width, an observation, or a positive box width.
     *
     * @return list<array{viewport: float, width: float, height: float}>|null
     */
    public function borderBoxWidths(DOMElement $element): ?array
    {
        $node = $this->node($element);
        if (null === $node) return null;
        $widths = array();
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            if (! isset($this->viewportWidths[$viewport]) || null === $observation || $observation['border_box']['width'] <= 0.0) return null;
            $widths[] = array('viewport' => $this->viewportWidths[$viewport], 'width' => $observation['border_box']['width'], 'height' => $observation['border_box']['height']);
        }
        usort($widths, static fn (array $a, array $b): int => $a['viewport'] <=> $b['viewport']);
        return $widths;
    }

    /**
     * The element's border box at every captured viewport it rendered a box
     * at: that viewport's width, the box's left edge and its width. A viewport
     * where the element is `display: none`, invisible or has no painted area
     * is left out; null when the element has no evidence.
     *
     * @return list<array{viewport: float, left: float, width: float}>|null
     */
    public function renderedBoxes(DOMElement $element): ?array
    {
        $node = $this->node($element);
        if (null === $node) return null;
        $boxes = array();
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            if (! isset($this->viewportWidths[$viewport]) || null === $observation) continue;
            $box = $observation['border_box'];
            if ($box['width'] <= 0.0 || $box['height'] <= 0.0 || 'none' === self::style($observation['used_styles'], 'display')
                || in_array(self::style($observation['used_styles'], 'visibility'), array('hidden', 'collapse'), true)) continue;
            $boxes[] = array('viewport' => $this->viewportWidths[$viewport], 'left' => $box['x'], 'width' => $box['width']);
        }
        return $boxes;
    }

    /**
     * The axes of `$pixels` (a pixel length per axis, `width` and/or
     * `height`) that `$element` did not keep: its border box is its parent's
     * content box at every captured viewport, and on each returned axis it
     * differs from the given length at one viewport at least. Such a length
     * was measured from the parent, not authored as the element's size. Empty
     * when any viewport lacks evidence or the element has padding or a border.
     *
     * @param array<string, float> $pixels
     * @return list<string>
     */
    public function parentFilledAxesUnlike(DOMElement $element, array $pixels): array
    {
        $node = $this->node($element);
        if (null === $node || ! $this->bordersAndPaddingAreZero($element)) return array();
        $differs = array();
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            if (null === $observation) return array();
            $box = $observation['border_box'];
            if ($box['width'] <= 0.0 || $box['height'] <= 0.0 || ! $this->fillsParentContentBox($element, $box, $viewport)) return array();
            foreach ($pixels as $axis => $length) {
                if (in_array($axis, array('width', 'height'), true) && abs($box[$axis] - $length) > self::BOX_TOLERANCE) $differs[$axis] = true;
            }
        }
        return array_keys($differs);
    }

    /**
     * Whether line-relative alignment (`vertical-align: top` or `bottom`)
     * leaves `$element` where baseline alignment put it, at every captured
     * viewport. A box that is not inline-level ignores `vertical-align`. An
     * inline box sits in lines whose every inline box, and the strut, has
     * the same font and line height and is baseline-aligned: each inline box
     * then spans its whole line box, so its top and bottom already meet the
     * line box's. Replaced or atomic inline content, or any differing
     * metrics, refuse.
     */
    public function lineAlignmentIsInert(DOMElement $element): bool
    {
        $node = $this->node($element);
        if (null === $node) return false;
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            if (null === $observation) return false;
            $display = self::style($observation['used_styles'], 'display');
            if ('table-cell' !== $display && ! str_starts_with($display, 'inline')) continue;
            if ('inline' !== $display) return false;
            // The nearest block container holds the line boxes.
            $container = $element->parentNode;
            $containerStyles = null;
            while ($container instanceof DOMElement) {
                $containerNode = $this->node($container);
                $containerObservation = null === $containerNode ? null : self::observation($containerNode, $viewport);
                if (null === $containerObservation) return false;
                if ('inline' !== self::style($containerObservation['used_styles'], 'display')) {
                    $containerStyles = $containerObservation['used_styles'];
                    break;
                }
                $container = $container->parentNode;
            }
            if (! $container instanceof DOMElement || null === $containerStyles) return false;
            foreach ($container->getElementsByTagName('*') as $descendant) {
                $tag = strtolower($descendant->tagName);
                if (in_array($tag, self::REPLACED_ELEMENTS, true)) return false;
                if ('br' === $tag) continue;
                $descendantNode = $this->node($descendant);
                $descendantObservation = null === $descendantNode ? null : self::observation($descendantNode, $viewport);
                if (null === $descendantObservation) return false;
                $styles = $descendantObservation['used_styles'];
                if ('inline' !== self::style($styles, 'display') || 'baseline' !== self::style($styles, 'vertical-align')) return false;
                foreach (self::LINE_METRIC_PROPERTIES as $property) {
                    if (! array_key_exists($property, $styles) || self::style($styles, $property) !== self::style($containerStyles, $property)) return false;
                }
            }
        }
        return true;
    }

    /**
     * Whether `$element` renders as its parent's own text at every captured
     * viewport: a visible, static, non-floating block that paints and clips
     * nothing, has no margin, padding or border, fills its parent's content
     * box, and uses its parent's text styles (including the decoration its
     * parent propagates). Its inline content then lays out exactly as it
     * would directly in the parent.
     */
    public function rendersAsParentText(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        $node = $this->node($element);
        $parentNode = $parent instanceof DOMElement ? $this->node($parent) : null;
        if (null === $node || null === $parentNode) return false;
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            $parentObservation = self::observation($parentNode, $viewport);
            if (null === $observation || null === $parentObservation) return false;
            $styles = $observation['used_styles'];
            $box = $observation['border_box'];
            if ('block' !== self::style($styles, 'display') || 'static' !== self::style($styles, 'position') || 'none' !== self::style($styles, 'float') || $box['width'] <= 0.0) return false;
            if (null !== self::paintReason($styles) || 'auto' !== self::style($styles, 'z-index')) return false;
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                if (! self::zeroLength(self::style($styles, 'margin-' . $side)) || ! self::zeroLength(self::style($styles, 'padding-' . $side)) || ! self::noBorder(self::style($styles, 'border-' . $side))) return false;
            }
            if (! $this->fillsParentContentBox($element, $box, $viewport)) return false;
            foreach (self::PARENT_TEXT_PROPERTIES as $property) {
                if (! array_key_exists($property, $styles) || self::style($styles, $property) !== self::style($parentObservation['used_styles'], $property)) return false;
            }
        }
        return true;
    }

    /**
     * The one solid colour `$fill` paints over the whole box of `$layer`, its
     * parent, at every captured viewport, or null.
     *
     * The layer must be visible and paint nothing a covering child would
     * hide: no background, inset-capable shadow or border. Its clip, radius,
     * opacity, transform and filter apply to its own background exactly as
     * they applied to the fill's, so they are not inspected. The fill's
     * border box must equal the layer's, and the fill must paint only a
     * background colour: no image, border, radius, shadow, outline, effect,
     * blend, stacking, animation or generated box that paints or has text.
     * The colour must be the same at every viewport.
     */
    public function solidFillColor(DOMElement $layer, DOMElement $fill): ?string
    {
        $layerNode = $this->node($layer);
        $fillNode = $this->node($fill);
        if (null === $layerNode || null === $fillNode || $fill->parentNode !== $layer) return null;
        $colors = array();
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($layerNode, $viewport);
            $fillObservation = self::observation($fillNode, $viewport);
            if (null === $observation || null === $fillObservation) return null;
            $styles = $observation['used_styles'];
            $own = $fillObservation['used_styles'];
            if ('none' === self::style($styles, 'display') || $observation['border_box']['width'] <= 0.0) return null;
            if (! self::transparent(self::style($styles, 'background-color'))) return null;
            foreach (array('background-image', 'box-shadow', 'backdrop-filter') as $property) {
                if ('none' !== self::style($styles, $property)) return null;
            }
            foreach (array('border-top', 'border-right', 'border-bottom', 'border-left') as $property) {
                if (! self::noBorder(self::style($styles, $property)) || ! self::noBorder(self::style($own, $property))) return null;
            }
            if (! self::sameBox($observation['border_box'], $fillObservation['border_box'])) return null;
            if (in_array(self::style($own, 'display'), array('', 'none', 'contents'), true) || 'visible' !== self::style($own, 'visibility')) return null;
            foreach (array('background-image' => 'none', 'box-shadow' => 'none', 'transform' => 'none', 'filter' => 'none', 'backdrop-filter' => 'none', 'mask-image' => 'none', 'clip-path' => 'none', 'mix-blend-mode' => 'normal', 'z-index' => 'auto', 'animation-name' => 'none', 'border-radius' => '0px') as $property => $neutral) {
                if ($neutral !== self::style($own + array('animation-name' => 'none'), $property)) return null;
            }
            if (! in_array(self::style($own, 'opacity'), array('1', '1.0'), true) || ! preg_match('/(?:^|\s)none(?:\s|$)/', self::style($own, 'outline'))) return null;
            $pseudo = $fillNode['viewports'][$viewport]['pseudo'] ?? array();
            if (! is_array($pseudo)) return null;
            foreach ($pseudo as $box) {
                $pseudoStyles = is_array($box) && is_array($box['used_styles'] ?? null) ? $box['used_styles'] : null;
                if (null === $pseudoStyles || '' !== trim((string) ($box['content'] ?? ''), " \"'")
                    || ! self::transparent(self::style($pseudoStyles, 'background-color'))
                    || 'none' !== self::style($pseudoStyles, 'background-image') || 'none' !== self::style($pseudoStyles, 'box-shadow')
                    || ! preg_match('/(?:^|\s)none(?:\s|$)/', self::style($pseudoStyles, 'outline'))) return null;
                foreach (array('border-top', 'border-right', 'border-bottom', 'border-left') as $property) {
                    if (! self::noBorder(self::style($pseudoStyles, $property))) return null;
                }
            }
            $color = self::solidColor(self::style($own, 'background-color'));
            if (null === $color) return null;
            $colors[$color] = true;
        }
        return 1 === count($colors) ? (string) array_key_first($colors) : null;
    }

    private static function transparent(string $color): bool
    {
        return in_array($color, array('transparent', 'rgba(0,0,0,0)', 'color(srgb 0 0 0 / 0)'), true);
    }

    /** A captured opaque or translucent colour as `rgb()`/`rgba()`, or null for transparent or unreadable values. */
    private static function solidColor(string $value): ?string
    {
        if (1 === preg_match('/^rgba?\((\d{1,3}),(\d{1,3}),(\d{1,3})(?:,(0?\.\d+|1|0|1\.0))?\)$/', $value, $parts)) {
            $channels = array((int) $parts[1], (int) $parts[2], (int) $parts[3]);
            $alpha = isset($parts[4]) && '' !== $parts[4] ? (float) $parts[4] : 1.0;
        } elseif (1 === preg_match('/^color\(srgb\s+([0-9.]+)\s+([0-9.]+)\s+([0-9.]+)(?:\s*\/\s*([0-9.]+))?\s*\)$/', $value, $parts)) {
            $channels = array();
            foreach (array(1, 2, 3) as $index) {
                $channel = (float) $parts[$index];
                if ($channel > 1.0) return null;
                $channels[] = (int) round($channel * 255);
            }
            $alpha = isset($parts[4]) && '' !== $parts[4] ? (float) $parts[4] : 1.0;
        } else {
            return null;
        }
        foreach ($channels as $channel) {
            if ($channel > 255) return null;
        }
        if ($alpha <= 0.0 || $alpha > 1.0) return null;
        return $alpha < 1.0
            ? sprintf('rgba(%d, %d, %d, %s)', $channels[0], $channels[1], $channels[2], rtrim(rtrim(sprintf('%.3F', $alpha), '0'), '.'))
            : sprintf('rgb(%d, %d, %d)', ...$channels);
    }

    /**
     * Whether `$box` equals the content box of the element's parent at the
     * viewport: the parent's border box less its borders and padding.
     *
     * @param array{x: float, y: float, width: float, height: float} $box
     */
    private function fillsParentContentBox(DOMElement $element, array $box, string $viewport): bool
    {
        $parent = $element->parentNode;
        if (! $parent instanceof DOMElement) return false;
        $node = $this->node($parent);
        $observation = null === $node ? null : self::observation($node, $viewport);
        if (null === $observation) return false;
        $styles = $observation['used_styles'];
        $inset = array();
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            $border = self::pixels(self::borderWidth(self::style($styles, 'border-' . $side)));
            $padding = self::pixels(self::style($styles, 'padding-' . $side));
            if (null === $border || null === $padding) return false;
            $inset[$side] = $border + $padding;
        }
        $parentBox = $observation['border_box'];
        $content = array(
            'x' => $parentBox['x'] + $inset['left'],
            'y' => $parentBox['y'] + $inset['top'],
            'width' => $parentBox['width'] - $inset['left'] - $inset['right'],
            'height' => $parentBox['height'] - $inset['top'] - $inset['bottom'],
        );
        return self::sameBox($box, $content);
    }

    /** The width part of a computed border shorthand (`0px none rgb(0, 0, 0)`), `0px` when its style is none. */
    private static function borderWidth(string $value): string
    {
        if ('' === $value) return '';
        if (self::noBorder($value)) return '0px';
        foreach (preg_split('/\s+/', $value) ?: array() as $part) {
            if (preg_match('/^-?[0-9.]+(?:px)?$/', $part)) return $part;
        }
        return '';
    }

    private static function pixels(string $value): ?float
    {
        return 1 === preg_match('/^(-?(?:\d+(?:\.\d*)?|\.\d+))(?:px)?$/', $value, $match) ? (float) $match[1] : null;
    }

    /**
     * Whether an observed descendant is absolutely positioned against this
     * wrapper at the viewport. An unobserved descendant cannot be proven
     * otherwise, so it counts, unless an observed positioned element inside
     * the wrapper encloses it: whatever its position, its containing block is
     * then that element or one nearer, never the wrapper.
     */
    private function containsOutOfFlowFor(DOMElement $wrapper, string $viewport): bool
    {
        foreach ($wrapper->getElementsByTagName('*') as $descendant) {
            // The containing block is the nearest positioned ancestor: under
            // an observed positioned element below the wrapper, a descendant
            // cannot rely on the wrapper, observed or not.
            for ($ancestor = $descendant->parentNode; $ancestor instanceof DOMElement && $ancestor !== $wrapper; $ancestor = $ancestor->parentNode) {
                $ancestorNode = $this->node($ancestor);
                $ancestorObservation = null === $ancestorNode ? null : self::observation($ancestorNode, $viewport);
                if (null !== $ancestorObservation && 'static' !== self::style($ancestorObservation['used_styles'], 'position')) continue 2;
            }
            $node = $this->node($descendant);
            $observation = null === $node ? null : self::observation($node, $viewport);
            if (null === $observation) return true;
            if ('absolute' === self::style($observation['used_styles'], 'position')) return true;
        }
        return false;
    }

    /**
     * Whether the wrapper's overflow clip, and the corner radii that shape
     * it, land on its child without changing what either clips (#8270): at
     * every captured viewport the two border boxes are equal, neither has a
     * border, so the padding boxes coincide, the wrapper clips with `clip`
     * (no scroll container, no new formatting context) or not at all, and
     * the child clips nothing of its own and paints nothing a clip of its
     * own box would trim (its own background is already trimmed by its
     * radii). The child's content then meets the same clip edge.
     */
    public function clipTransfersTo(DOMElement $wrapper, DOMElement $child): bool
    {
        $wrapperNode = $this->node($wrapper);
        $childNode = $this->node($child);
        if (null === $wrapperNode || null === $childNode || $child->parentNode !== $wrapper) return false;
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($wrapperNode, $viewport);
            $inner = self::observation($childNode, $viewport);
            if (null === $outer || null === $inner || ! self::sameBox($outer['border_box'], $inner['border_box'])) return false;
            foreach (array('overflow-x', 'overflow-y') as $property) {
                if (! in_array(self::style($outer['used_styles'], $property), array('visible', 'clip'), true)) return false;
                if ('visible' !== self::style($inner['used_styles'], $property)) return false;
            }
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                if (! self::noBorder(self::style($outer['used_styles'], 'border-' . $side)) || ! self::noBorder(self::style($inner['used_styles'], 'border-' . $side))) return false;
            }
            foreach (array('box-shadow', 'outline') as $property) {
                $value = self::style($inner['used_styles'], $property);
                if ('box-shadow' === $property ? 'none' !== $value : ! preg_match('/(?:^|\s)none(?:\s|$)/', $value)) return false;
            }
        }
        return true;
    }

    /** The first property that makes the wrapper paint or clip, if any; with `$clipTransfers`, a clip does not count. */
    private static function paintReason(array $styles, bool $clipTransfers = false): ?string
    {
        $color = self::style($styles, 'background-color');
        if (! in_array($color, array('transparent', 'rgba(0,0,0,0)'), true)) return 'background-color';
        foreach (array('background-image', 'box-shadow', 'transform', 'filter', 'mask-image', 'clip-path', 'backdrop-filter') as $property) {
            if ('none' !== self::style($styles, $property)) return $property;
        }
        foreach (array('border-top', 'border-right', 'border-bottom', 'border-left') as $property) {
            if (! self::noBorder(self::style($styles, $property))) return $property;
        }
        if (! preg_match('/(?:^|\s)none(?:\s|$)/', self::style($styles, 'outline'))) return 'outline';
        if (! in_array(self::style($styles, 'opacity'), array('1', '1.0'), true)) return 'opacity';
        foreach (array('overflow-x', 'overflow-y') as $property) {
            if ('visible' !== self::style($styles, $property) && ! ($clipTransfers && 'clip' === self::style($styles, $property))) return $property;
        }
        return null;
    }

    private static function noBorder(string $value): bool
    {
        if ('' === $value) return false;
        if ('none' === $value || preg_match('/(?:^|\s)(?:none|hidden)(?:\s|$)/', $value)) return true;
        foreach (preg_split('/\s+/', $value) ?: array() as $part) {
            if (preg_match('/^-?[0-9.]+(?:px)?$/', $part)) return self::zeroLength($part);
        }
        return false;
    }

    private static function zeroLength(string $value): bool
    {
        return 1 === preg_match('/^-?(?:0+(?:\.0+)?|\.0+)(?:px)?$/', $value);
    }

    /** @param array{x: float, y: float, width: float, height: float} $a @param array{x: float, y: float, width: float, height: float} $b */
    private static function sameBox(array $a, array $b): bool
    {
        foreach (array('x', 'y', 'width', 'height') as $axis) {
            if (abs($a[$axis] - $b[$axis]) > self::BOX_TOLERANCE) return false;
        }
        return true;
    }

    /** @param array<string, mixed> $styles */
    private static function style(array $styles, string $property): string
    {
        $value = $styles[$property] ?? null;
        return is_string($value) || is_int($value) || is_float($value) ? self::comparable((string) $value) : '';
    }

    private static function comparable(string $value): string
    {
        return strtolower(trim((string) preg_replace('/\s*,\s*/', ',', trim($value))));
    }

    /**
     * @param array<string, mixed> $node
     * @return array{border_box: array{x: float, y: float, width: float, height: float}, used_styles: array<string, mixed>}|null
     */
    private static function observation(array $node, string $viewport): ?array
    {
        $observation = $node['viewports'][$viewport] ?? null;
        if (! is_array($observation) || ! is_array($observation['used_styles'] ?? null) || ! is_array($observation['border_box'] ?? null)) return null;
        $box = array();
        foreach (array('x', 'y', 'width', 'height') as $axis) {
            $value = $observation['border_box'][$axis] ?? null;
            if (! is_int($value) && ! is_float($value)) return null;
            $box[$axis] = (float) $value;
        }
        return array('border_box' => $box, 'used_styles' => $observation['used_styles']);
    }

    /** @return array<string, mixed>|null */
    private function node(DOMElement $element): ?array
    {
        if (array() === $this->nodes || ! $this->boundIds->offsetExists($element)) return null;
        return $this->nodes[$this->boundIds[$element]] ?? null;
    }

    /** @return array{state: string, reason: string} */
    private static function answer(string $state, string $reason): array
    {
        return array('state' => $state, 'reason' => $reason);
    }
}
