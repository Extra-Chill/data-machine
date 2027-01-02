<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\CaptureReplayScripts;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_string;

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
 *
 * A projected dialog's elements may also carry the id of their opened state
 * ({@see BoxTree::stateNodeId()}). The wrapper proofs then read the opened
 * boxes at the viewports where the page shows none of the dialog; a viewport
 * neither observed is missing, as it is for page content, unless a proof
 * shows by the rules that the element is laid out there as at the next wider
 * one ({@see self::withStandIns()}). Readers of the
 * resting page's layout ({@see self::renderedBoxes()} and its peers) never
 * read an opened state.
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

    /** Displays of a block-level box that is no list item: one box, in flow, filling its line. */
    private const BLOCK_LEVEL_DISPLAYS = array('block', 'flow-root', 'flex', 'grid');

    /** @var list<string> */
    private array $viewports = array();

    /** @var array<string, float> Captured viewport widths in CSS px, by name. */
    private array $viewportWidths = array();

    /** @var array<string, array<string, mixed>> */
    private array $nodes = array();

    /** @var array<string, array<string, array<string, mixed>>> Opened-state observations by node id, then viewport. */
    private array $stateNodes = array();

    /** @var \SplObjectStorage<DOMElement, array<string, mixed>> Nodes of elements that carry an opened state's id. */
    private \SplObjectStorage $openedNodes;

    /** @var \SplObjectStorage<DOMElement, array<string, string>> Unobserved viewports of an opened element, each with the one that stands in for it. */
    private \SplObjectStorage $standIns;

    /** Whether stand-ins are read, for the proof under way. */
    private bool $readsStandIns = false;

    /**
     * Bound source elements and their node ids. Strong references keep each
     * element's PHP object, and so its identity, alive for the transform.
     *
     * @var \SplObjectStorage<DOMElement, string>
     */
    private \SplObjectStorage $boundIds;

    /** @var \SplObjectStorage<DOMElement, null> Numbered menu candidates, even without an accepted sidecar. */
    private \SplObjectStorage $observedButtons;

    /** @var \SplObjectStorage<DOMElement, true> Unseen trees the page is saved without. */
    private \SplObjectStorage $omitted;

    /** The text of the bound document's inline scripts. */
    private string $sourceScriptText = '';

    /**
     * @param array<string, mixed> $tree A decoded box-tree sidecar, or an empty array.
     * @param array<array-key, mixed> $stateTrees Verified trees of opened states. They need the
     *        page's own tree, which names the viewports a proof has to cover.
     */
    public function __construct(array $tree = array(), array $stateTrees = array())
    {
        $this->openedNodes = new \SplObjectStorage();
        $this->standIns = new \SplObjectStorage();
        $this->boundIds = new \SplObjectStorage();
        $this->omitted = new \SplObjectStorage();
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
        foreach ($stateTrees as $stateTree) {
            if (! is_array($stateTree) || ! is_array($stateTree['viewports'] ?? null) || ! is_array($stateTree['nodes'] ?? null)) continue;
            // The same name at another size is another viewport.
            $shared = array_filter($viewports, static fn (string $name): bool => is_array($stateTree['viewports'][$name] ?? null)
                && ($stateTree['viewports'][$name]['width'] ?? null) == ($tree['viewports'][$name]['width'] ?? null)
                && ($stateTree['viewports'][$name]['height'] ?? null) == ($tree['viewports'][$name]['height'] ?? null));
            foreach ($stateTree['nodes'] as $id => $node) {
                if (! BoxTree::isStateNodeId($id) || ! is_array($node) || ! is_array($node['viewports'] ?? null)) continue;
                $observations = array_filter(array_intersect_key($node['viewports'], array_flip($shared)), 'is_array');
                if (array() !== $observations) $this->stateNodes[(string) $id] = $observations;
            }
        }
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
        $this->observedButtons = new \SplObjectStorage();
        $counts = array();
        $opened = array();
        foreach (iterator_to_array($document->getElementsByTagName('*')) as $element) {
            if (! $element instanceof DOMElement || ! $element->hasAttribute(BoxTree::NODE_ATTRIBUTE)) continue;
            $value = $element->getAttribute(BoxTree::NODE_ATTRIBUTE);
            foreach (BoxTree::stateNodeIds($value) as $stateId) {
                if (isset($this->stateNodes[$stateId])) $opened[$stateId][] = $element;
            }
            $id = BoxTree::pageNodeId($value);
            if ('' === $id) continue;
            if ('button' === strtolower($element->tagName) && $element->hasAttribute('aria-controls')) $this->observedButtons->offsetSet($element);
            $counts[$id] = ($counts[$id] ?? 0) + 1;
            $ids[] = array($element, $id);
        }
        // The document was parsed from the content of the source `<body>`,
        // whose own id is only on its tag there.
        $body = $document->getElementsByTagName('body')->item(0);
        $tag = $body instanceof DOMElement && ! $body->hasAttribute(BoxTree::NODE_ATTRIBUTE) ? (HtmlTagScanner::scan($sourceHtml, 'body')[0]['attributes'] ?? '') : '';
        $id = '' === $tag ? '' : HtmlTagScanner::attribute($tag, BoxTree::NODE_ATTRIBUTE);
        if ('' !== $id) {
            $counts[$id] = ($counts[$id] ?? 0) + 1;
            $ids[] = array($body, $id);
        }
        BoxTree::removeEvidenceAttributes($document);
        foreach ($ids as [$element, $id]) {
            // A duplicated id identifies no single source element.
            if (1 === $counts[$id] && isset($this->nodes[$id])) $this->boundIds[$element] = $id;
        }
        $this->bindOpenedStates($opened);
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

    /**
     * Gives each element of a projected dialog its opened boxes. Every device
     * document may hold one copy of the dialog; two copies in one document
     * identify no single observed element. Where the page itself shows part of
     * a copy at rest, the page's observations of that copy stand alone: boxes
     * of two states are never compared with each other.
     *
     * @param array<string, list<DOMElement>> $opened Elements by state node id.
     */
    private function bindOpenedStates(array $opened): void
    {
        $copies = array();
        $repeated = array();
        foreach ($opened as $id => $elements) {
            foreach ($elements as $element) {
                $variant = $element;
                while ($variant instanceof DOMElement && ! SourceDom::isDocumentVariantRoot($variant)) $variant = $variant->parentNode;
                $copy = strstr($id, ':', true) . ' ' . ($variant instanceof DOMElement ? spl_object_id($variant) : '');
                if (isset($copies[$copy][$id])) $repeated[$copy] = true;
                $copies[$copy][$id] = $element;
            }
        }
        foreach (array_diff_key($copies, $repeated) as $elements) {
            $shown = array();
            foreach ($elements as $element) {
                foreach ($this->viewports as $viewport) {
                    $observation = self::observation($this->pageNode($element) ?? array(), $viewport);
                    if (null !== $observation && 'none' !== self::style($observation['used_styles'], 'display') && $observation['border_box']['width'] > 0.0) $shown[$viewport] = true;
                }
            }
            foreach ($elements as $id => $element) {
                // A copy that serves several devices has a state for each of them:
                // the first one, of the page's own device, stands where two saw one viewport.
                $observed = $this->openedNodes->offsetExists($element) ? $this->openedNodes[$element]['opened'] : array();
                $node = $this->pageNode($element) ?? array('viewports' => array());
                $node['opened'] = $observed + array_diff_key($this->stateNodes[$id], $shown);
                $node['viewports'] = $node['opened'] + $node['viewports'];
                $this->openedNodes[$element] = $node;
            }
            foreach ($elements as $element) {
                $standIns = $this->viewportsStoodInFor(array_diff_key($this->openedNodes[$element]['opened'], $shown), $shown);
                if (array() !== $standIns) $this->standIns[$element] = $standIns;
            }
        }
    }

    /**
     * The viewports no opened state was observed at, each with the next wider
     * one that was, where a narrower one was observed too.
     *
     * @param array<string, mixed> $opened
     * @param array<string, true> $shown Viewports at which the page itself shows the dialog.
     * @return array<string, string>
     */
    private function viewportsStoodInFor(array $opened, array $shown): array
    {
        $standIns = array();
        $observed = array_intersect_key($this->viewportWidths, $opened);
        foreach (array_diff_key($this->viewportWidths, $opened, $shown) as $viewport => $width) {
            $wider = array_filter($observed, static fn (float $other): bool => $other > $width);
            if (array() === $wider || count($wider) === count($observed)) continue;
            $standIns[$viewport] = (string) array_search(min($wider), $wider, true);
        }
        return $standIns;
    }

    /**
     * Runs a proof that may read, for a viewport an opened state was not
     * observed at, the observation that stands in for it. The proof has to
     * show by the rules that the element is laid out alike at both
     * ({@see self::standInViewports()}); no other reader sees a stand-in.
     *
     * @template T
     * @param \Closure(): T $proof
     * @return T
     */
    public function withStandIns(\Closure $proof): mixed
    {
        $before = $this->readsStandIns;
        $this->readsStandIns = true;
        try {
            return $proof();
        } finally {
            $this->readsStandIns = $before;
        }
    }

    /** @return array<string, string> The viewports of the element read from another viewport, with that one. */
    public function standInViewports(DOMElement $element): array
    {
        return $this->standIns->offsetExists($element) ? $this->standIns[$element] : array();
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

    public function observedButton(DOMElement $element): bool
    {
        return isset($this->observedButtons) && $this->observedButtons->offsetExists($element);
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
        $emptyBoxes = array();
        foreach ($wrapper->childNodes as $childNode) {
            if ($childNode instanceof DOMText && '' !== trim($childNode->data)) return self::answer(self::LOAD_BEARING, 'text_content');
            if (! $childNode instanceof DOMElement || isset($this->omitted[$childNode])) continue;
            if ($this->isEmptyZeroBox($childNode)) {
                $emptyBoxes[] = $childNode;
                continue;
            }
            if ($this->isUnseenOverlay($childNode)) continue;
            if (null !== $child) return self::answer(self::LOAD_BEARING, 'not_single_child');
            $child = $childNode;
        }
        // An empty box that is all the wrapper holds, such as one that only
        // clears floats, is the child the wrapper folds into.
        if (null === $child && $restate && 1 === count($emptyBoxes)) $child = $emptyBoxes[0];
        if (null === $child) return self::answer(self::LOAD_BEARING, 'not_single_child');
        $childNode = $this->node($child);
        if (null === $childNode) return self::answer(self::LOAD_BEARING, 'child_no_evidence');

        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            $childObservation = self::observation($childNode, $viewport);
            if (null === $observation || null === $childObservation) return self::answer(self::LOAD_BEARING, 'missing_viewport:' . $viewport);
            $styles = $observation['used_styles'];
            $box = $observation['border_box'];
            if ('none' === self::style($styles, 'display') || $box['width'] <= 0.0) {
                // The panel not shown at capture is read from the one that was.
                if ($restate && null !== ($this->shownPeer($wrapper, $child, $viewport) ?? $this->shownCounterpart($wrapper, $child, $viewport))) continue;
                return self::answer(self::LOAD_BEARING, 'hidden:' . $viewport);
            }
            $paintStyles = $styles;
            if ($restate && '1' === self::style($childObservation['used_styles'], 'opacity')) $paintStyles['opacity'] = '1';
            if ($restate && $this->backgroundColorTransfersTo($wrapper, $child)) $paintStyles['background-color'] = 'transparent';
            $paint = self::paintReason($paintStyles);
            // A clip lands on a child sharing the wrapper's border box, with
            // no border on either: the same padding box clips the same content.
            if (null !== $paint && $restate && str_starts_with($paint, 'overflow-') && $this->clipTransfersTo($wrapper, $child)) $paint = self::paintReason($paintStyles, true);
            // So does a clip that a box below repeats on the same box.
            if (null !== $paint && $restate && str_starts_with($paint, 'overflow-') && $this->clipRepeatsBelow($wrapper, $child)) $paint = self::paintReason(array('overflow-x' => 'visible', 'overflow-y' => 'visible') + $paintStyles);
            if (null !== $paint) return self::answer(self::LOAD_BEARING, 'paint:' . $paint);
            // A float that fills its parent's content box, as its child
            // fills it, places nothing beside or after it differently.
            if ('none' !== self::style($styles, 'float') && ! $this->fillsParentContentBox($wrapper, $box, $viewport)
                && (! $restate || ! $this->floatTransfersTo($wrapper, $child))) return self::answer(self::LOAD_BEARING, 'float');
            // The stacking order moves with the position, onto the same box.
            if ('auto' !== self::style($styles, 'z-index') && (! $restate || ! $this->positionTransfersTo($wrapper, $child))) return self::answer(self::LOAD_BEARING, 'z_index');
            $animation = $styles['animation-name'] ?? 'none';
            if (! is_string($animation) || 'none' !== self::comparable($animation)) return self::answer(self::LOAD_BEARING, 'animation');
            $position = self::style($styles, 'position');
            if ('relative' === $position) {
                foreach (array('top', 'right', 'bottom', 'left') as $side) {
                    $offset = self::style($styles, $side);
                    // The offset moves with the position, from the same containing block.
                    if ('auto' !== $offset && ! self::zeroLength($offset) && (! $restate || ! $this->offsetTransfersTo($wrapper, $child))) return self::answer(self::LOAD_BEARING, 'inset:' . $side);
                }
                if ($this->containsOutOfFlowFor($wrapper, $viewport) && (! $restate || ! $this->positionTransfersTo($wrapper, $child))) return self::answer(self::LOAD_BEARING, 'containing_block');
            } elseif ('static' !== $position) {
                return self::answer(self::LOAD_BEARING, 'position:' . $position);
            }
            if (! self::sameBox($box, $childObservation['border_box']) && (! $restate || (! $this->isPassThroughFrame($wrapper, $child) && ! $this->isTransparent($wrapper, $child) && ! $this->isRigidFlexItem($wrapper, $child) && ! $this->isGridItemOfMarginBox($wrapper, $child)))) {
                $kind = self::geometryKind($styles);
                if (! $restate || ! $this->insetTransfersTo($wrapper, $child)) {
                    $detail = 'inset' === $kind && $restate ? ':' . $this->insetRefusal($wrapper, $child) : '';
                    return self::answer(self::LOAD_BEARING, 'child_box_differs:' . $kind . ':' . $viewport . $detail);
                }
            }
        }
        return self::answer(self::NEUTRAL, 'neutral');
    }

    /**
     * The sibling that shows, at the viewport, what a wrapper hidden there
     * looks like once shown, or null: the panels of a set, one of them open.
     * The sibling is rendered and itself a neutral wrapper of its only child.
     * It has the hidden wrapper's tag and classes, its state class aside, and
     * so has its child; the wrapper differs from it in being hidden, and
     * wrapper and child otherwise compute the same styles. A hidden box has
     * no used size, so what only a layout resolves is not compared.
     */
    public function shownPeer(DOMElement $wrapper, DOMElement $child, string $viewport): ?DOMElement
    {
        $hidden = self::observation($this->node($wrapper) ?? array(), $viewport);
        $hiddenChild = self::observation($this->node($child) ?? array(), $viewport);
        if (null === $hidden || null === $hiddenChild || 'none' !== self::style($hidden['used_styles'], 'display')
            || 'none' === self::style($hiddenChild['used_styles'], 'display')
            || isset($this->node($wrapper)['viewports'][$viewport]['pseudo']) || isset($this->node($child)['viewports'][$viewport]['pseudo'])) return null;
        foreach ($wrapper->parentNode?->childNodes ?? array() as $peer) {
            if (! $peer instanceof DOMElement || $peer->isSameNode($wrapper) || $peer->tagName !== $wrapper->tagName
                || array() !== array_diff(SourceDom::classNames($wrapper), SourceDom::classNames($peer))
                || SourceDom::attr($peer, 'style') !== SourceDom::attr($wrapper, 'style')) continue;
            $elements = array_values(array_filter(iterator_to_array($peer->childNodes), static fn (DOMNode $node): bool => $node instanceof DOMElement));
            $peerChild = 1 === count($elements) ? $elements[0] : null;
            if (! $peerChild instanceof DOMElement || $peerChild->tagName !== $child->tagName
                || SourceDom::classNames($peerChild) !== SourceDom::classNames($child) || SourceDom::attr($peerChild, 'style') !== SourceDom::attr($child, 'style')) continue;
            $shown = self::observation($this->node($peer) ?? array(), $viewport);
            $shownChild = self::observation($this->node($peerChild) ?? array(), $viewport);
            if (null === $shown || null === $shownChild || 'none' === self::style($shown['used_styles'], 'display') || $shown['border_box']['width'] <= 0.0
                || ! self::computesAlike($hidden['used_styles'], $shown['used_styles'], array('display')) || ! self::computesAlike($hiddenChild['used_styles'], $shownChild['used_styles'])
                || self::NEUTRAL !== $this->classify($peer, true)['state']) continue;
            return $peer;
        }
        return null;
    }

    /**
     * The box that shows, at the viewport, what a wrapper inside a hidden
     * panel looks like once the panel is shown, or null: the items of a set
     * of panels, one of them open. A shown sibling of the panel has its tag
     * and classes, the state class aside, and computes the same styles; so do
     * the elements on the way down to the counterpart, which is itself a
     * neutral wrapper of its only child. The panels may hold different
     * numbers of items.
     */
    public function shownCounterpart(DOMElement $wrapper, DOMElement $child, string $viewport): ?DOMElement
    {
        $path = array();
        for ($panel = $wrapper; $panel instanceof DOMElement; $panel = $panel->parentNode) {
            $observation = self::observation($this->node($panel) ?? array(), $viewport);
            if (null === $observation || isset($this->node($panel)['viewports'][$viewport]['pseudo'])) return null;
            if ('none' === self::style($observation['used_styles'], 'display')) break;
            array_unshift($path, $panel);
        }
        if (! $panel instanceof DOMElement || array() === $path) return null;
        $shown = array();
        foreach ($panel->parentNode?->childNodes ?? array() as $peer) {
            if (! $peer instanceof DOMElement || $peer->isSameNode($panel) || $peer->tagName !== $panel->tagName
                || array() !== array_diff(SourceDom::classNames($panel), SourceDom::classNames($peer))
                || SourceDom::attr($peer, 'style') !== SourceDom::attr($panel, 'style')) continue;
            $hidden = self::observation($this->node($panel) ?? array(), $viewport);
            $open = self::observation($this->node($peer) ?? array(), $viewport);
            if (null !== $hidden && null !== $open && $open['border_box']['width'] > 0.0 && ! isset($this->node($peer)['viewports'][$viewport]['pseudo'])
                && self::computesAlike($hidden['used_styles'], $open['used_styles'], array('display'), true)) $shown[] = $peer;
        }
        foreach ($path as $element) {
            $next = array();
            foreach ($shown as $parent) {
                foreach ($parent->childNodes as $candidate) {
                    if ($candidate instanceof DOMElement && $this->looksAlikeOnceShown($element, $candidate, $viewport)) $next[] = $candidate;
                }
            }
            $shown = $next;
        }
        foreach ($shown as $candidate) {
            $elements = array_values(array_filter(iterator_to_array($candidate->childNodes), static fn (DOMNode $node): bool => $node instanceof DOMElement));
            if (1 === count($elements) && $this->looksAlikeOnceShown($child, $elements[0], $viewport)
                && self::NEUTRAL === $this->classify($candidate, true)['state']) return $candidate;
        }
        return null;
    }

    /** Whether a rendered element has the tag, classes, inline style and computed styles of one in a hidden panel. */
    private function looksAlikeOnceShown(DOMElement $element, DOMElement $candidate, string $viewport): bool
    {
        if ($candidate->tagName !== $element->tagName || SourceDom::classNames($candidate) !== SourceDom::classNames($element)
            || SourceDom::attr($candidate, 'style') !== SourceDom::attr($element, 'style')) return false;
        $hidden = self::observation($this->node($element) ?? array(), $viewport);
        $shown = self::observation($this->node($candidate) ?? array(), $viewport);
        return null !== $hidden && null !== $shown && $shown['border_box']['width'] > 0.0
            && ! isset($this->node($element)['viewports'][$viewport]['pseudo']) && ! isset($this->node($candidate)['viewports'][$viewport]['pseudo'])
            && self::computesAlike($hidden['used_styles'], $shown['used_styles'], array(), true);
    }

    /**
     * Whether a hidden element computes the styles a shown one uses, besides
     * `$except` and the properties whose used value takes a layout: a size
     * or offset must then be `auto` on the hidden one.
     *
     * With `$unresolved` a percentage size and a list of as many grid tracks
     * agree too: the hidden element computes what was declared, the shown one
     * its length.
     *
     * @param array<string, mixed> $hidden
     * @param array<string, mixed> $shown
     * @param list<string> $except
     */
    private static function computesAlike(array $hidden, array $shown, array $except = array(), bool $unresolved = false): bool
    {
        foreach (array_keys($hidden + $shown) as $property) {
            if (in_array($property, $except, true) || in_array($property, array('transform-origin', 'perspective-origin'), true)) continue;
            $value = self::style($hidden, $property);
            if ($value === self::style($shown, $property)) continue;
            if ($unresolved && in_array($property, array('width', 'height'), true) && 1 === preg_match('/^[\d.]+%$/', $value)) continue;
            // A hidden flex or grid item computes an automatic minimum as `0px`.
            if ($unresolved && in_array($property, array('min-width', 'min-height'), true) && '0px' === $value && 'auto' === self::style($shown, $property)) continue;
            if ($unresolved && in_array($property, array('grid-template-columns', 'grid-template-rows'), true)
                && ('grid-template-rows' === $property && in_array($value, array('auto', 'none'), true)
                    || ! str_contains($value, '(') && count(preg_split('/\s+/', $value) ?: array()) === count(preg_split('/\s+/', self::style($shown, $property)) ?: array()))) continue;
            if ('auto' !== $value || ! in_array($property, array('width', 'height', 'top', 'right', 'bottom', 'left'), true)) return false;
        }
        return true;
    }

    /**
     * An empty element whose observed box has no area and paints nothing at
     * every viewport, holding nothing or only elements like it: it takes no
     * room beside its sibling and draws nothing, in flow or out of it, so the
     * wrapper's geometry is its other child's.
     */
    private function isEmptyZeroBox(DOMElement $element): bool
    {
        if ('' !== trim($element->textContent ?? '')) return false;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && ! $this->isEmptyZeroBox($child)) return false;
        }
        $node = $this->node($element);
        if (null === $node) return false;
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            if (null === $observation) return false;
            $box = $observation['border_box'];
            $styles = $observation['used_styles'];
            if ('none' === self::style($styles, 'display')) continue;
            if (($box['width'] > 0.0 && $box['height'] > 0.0) || null !== self::paintReason($styles)) return false;
            // A line break has no width, but the line it ends has a height.
            if ('br' === strtolower($element->tagName) && $box['height'] > 0.0) return false;
        }
        return true;
    }

    /**
     * Whether the element is placed out of flow at every captured viewport and
     * nothing in its subtree shows there: no box or generated box paints,
     * animates or scrolls, and each one stays inside the parent's border box,
     * so none adds scrollable overflow. Taking it out moves and unpaints nothing.
     */
    public function isUnseenOutOfFlowTree(DOMElement $element): bool
    {
        $positions = $this->usedValues($element, 'position');
        $parent = $element->parentNode;
        $parentNode = $parent instanceof DOMElement ? $this->node($parent) : null;
        if (null === $parentNode || null === $positions || array() === $positions || array() !== array_diff($positions, array('absolute', 'fixed'))) return false;
        foreach (array($element, ...SourceDom::descendantElements($element)) as $box) {
            $node = $this->node($box);
            if (null === $node || ! $this->generatedBoxesAreEmpty($box)) return false;
            foreach ($this->viewports as $viewport) {
                $observation = self::observation($node, $viewport);
                $container = self::observation($parentNode, $viewport);
                if (null === $observation || null === $container) return false;
                $styles = $observation['used_styles'];
                if ('none' === self::style($styles, 'display')) continue;
                foreach (array('overflow-x', 'overflow-y') as $property) {
                    if (! in_array(self::style($styles, $property), array('visible', 'hidden', 'clip'), true)) return false;
                    $styles[$property] = 'visible';
                }
                $animation = $styles['animation-name'] ?? 'none';
                if (null !== self::paintReason($styles) || ! is_string($animation) || ! in_array(self::comparable($animation), array('none', 'normal'), true)) return false;
                $inner = $observation['border_box'];
                $outer = $container['border_box'];
                if ($inner['x'] < $outer['x'] - self::BOX_TOLERANCE || $inner['y'] < $outer['y'] - self::BOX_TOLERANCE
                    || $inner['x'] + $inner['width'] > $outer['x'] + $outer['width'] + self::BOX_TOLERANCE
                    || $inner['y'] + $inner['height'] > $outer['y'] + $outer['height'] + self::BOX_TOLERANCE) return false;
            }
        }
        return true;
    }

    /**
     * Whether the element is a tree of empty boxes without any height, whose
     * removal moves and unpaints nothing. At every captured viewport:
     *
     * - it is a block among blocks, without height or vertical margins, and
     *   so is every rendered box in it. Whether a `clear` of its own finds a
     *   float is the caller's to prove, with {@see self::holdsItsFloats()};
     * - no box shows: each has no area, no shadow, no outline and no generated
     *   box. Nothing below a box that clips both axes counts, since that box
     *   has no area to show it in;
     * - it adds nothing to an area that scrolls;
     * - it separates no margins. Margins collapse through a plain block, but
     *   not through one that clips: the next box must then follow it directly
     *   and have no margin;
     * - floated, it has no width either and starts and ends no lower than
     *   an earlier float beside it, so no later float and no `clear` is placed by it.
     */
    public function isUnseenFlatTree(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if (array() === $this->viewports || ! $parent instanceof DOMElement) return false;
        foreach ($this->viewports as $viewport) {
            $root = self::observation($this->node($element) ?? array(), $viewport);
            // Read first: it answers for nearly every element of a page.
            if (null === $root || $root['border_box']['height'] > 0.0) return false;
            $around = self::observation($this->node($parent) ?? array(), $viewport);
            if (null === $around || ! in_array(self::style($around['used_styles'], 'display'), array('block', 'flow-root'), true)
                || ! $this->showsNothingFlat($element, $viewport, true)) return false;
            // A box that is not displayed separates and places nothing.
            if ('none' === self::style($root['used_styles'], 'display')) continue;
            if (! self::extendsNoScrollArea($root, $around)) return false;
            if (! ('none' === self::style($root['used_styles'], 'float') ? $this->separatesNoMargins($element, $root, $viewport) : $this->floatPlacesNothing($element, $root, $viewport))) return false;
        }
        foreach ($parent->childNodes as $sibling) {
            if ($sibling instanceof DOMText && '' !== trim($sibling->data)) return false;
        }
        return true;
    }

    private function showsNothingFlat(DOMElement $element, string $viewport, bool $mayClear = false): bool
    {
        $observation = self::observation($this->node($element) ?? array(), $viewport);
        if (null === $observation || ! $this->generatedBoxesAreEmpty($element)) return false;
        $styles = $observation['used_styles'];
        if ('none' === self::style($styles, 'display')) return true;
        $animation = self::style($styles, 'animation-name');
        if ($observation['border_box']['height'] > 0.0 || ! in_array(self::style($styles, 'display'), array('block', 'flow-root'), true)
            || ! in_array(self::style($styles, 'position'), array('static', 'relative'), true)
            || ! in_array($animation, array('', 'none', 'normal'), true)
            || (! $mayClear && ! in_array(self::style($styles, 'clear'), array('', 'none'), true))
            || ! self::shadowIsUnseen(self::style($styles, 'box-shadow')) || 1 !== preg_match('/(?:^|\s)none(?:\s|$)/', self::style($styles, 'outline'))) return false;
        $clips = in_array(self::style($styles, 'overflow-x'), array('hidden', 'clip'), true) && in_array(self::style($styles, 'overflow-y'), array('hidden', 'clip'), true);
        if (! $clips && ('visible' !== self::style($styles, 'overflow-x') || 'visible' !== self::style($styles, 'overflow-y'))) return false;
        foreach (array('margin-top', 'margin-bottom') as $side) {
            if (! self::zeroLength(self::style($styles, $side)) && 'none' === self::style($styles, 'float')) return false;
        }
        foreach ($clips ? array() : $element->childNodes as $child) {
            if ($child instanceof DOMElement && ! $this->showsNothingFlat($child, $viewport)) return false;
        }
        return true;
    }

    /**
     * Whether a flat box leaves the area its parent scrolls as it is without
     * it. Browsers add no box without area to that area, however far out it
     * lies, except a scroll container's own child, which extends the content
     * the container's padding surrounds: that one must lie in the content box.
     *
     * @param array{border_box: array{x: float, y: float, width: float, height: float}, used_styles: array<string, mixed>} $root
     * @param array{border_box: array{x: float, y: float, width: float, height: float}, used_styles: array<string, mixed>} $parent
     */
    private static function extendsNoScrollArea(array $root, array $parent): bool
    {
        $scrolls = array_diff(array(self::style($parent['used_styles'], 'overflow-x'), self::style($parent['used_styles'], 'overflow-y')), array('visible', 'clip'));
        if (array() === $scrolls) return true;
        $around = self::contentBox($parent);
        $box = $root['border_box'];
        return null !== $around
            && $box['x'] >= $around['x'] - self::BOX_TOLERANCE && $box['x'] + $box['width'] <= $around['x'] + $around['width'] + self::BOX_TOLERANCE
            && $box['y'] >= $around['y'] - self::BOX_TOLERANCE && $box['y'] <= $around['y'] + $around['height'] + self::BOX_TOLERANCE;
    }

    /**
     * Whether an unfloated flat box leaves the margins around it as they are
     * without it.
     *
     * @param array{border_box: array{x: float, y: float, width: float, height: float}, used_styles: array<string, mixed>} $root
     */
    private function separatesNoMargins(DOMElement $element, array $root, string $viewport): bool
    {
        if ('block' === self::style($root['used_styles'], 'display') && 'visible' === self::style($root['used_styles'], 'overflow-y')) return true;
        for ($next = $element->nextElementSibling; null !== $next; $next = $next->nextElementSibling) {
            $after = self::observation($this->node($next) ?? array(), $viewport);
            if (null === $after) return false;
            $styles = $after['used_styles'];
            if ('none' === self::style($styles, 'display') || self::outOfFlow($styles)) continue;
            return 'none' === self::style($styles, 'float') && in_array(self::style($styles, 'display'), self::BLOCK_LEVEL_DISPLAYS, true)
                && self::zeroLength(self::style($styles, 'margin-top'))
                && abs($after['border_box']['y'] - $root['border_box']['y'] - $root['border_box']['height']) <= self::BOX_TOLERANCE;
        }
        return false;
    }

    /** @param array{border_box: array{x: float, y: float, width: float, height: float}, used_styles: array<string, mixed>} $root */
    private function floatPlacesNothing(DOMElement $element, array $root, string $viewport): bool
    {
        $extent = static function (array $observation): ?array {
            $box = $observation['border_box'];
            $margins = array();
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                $margins[$side] = self::pixels(self::style($observation['used_styles'], 'margin-' . $side));
                if (null === $margins[$side]) return null;
            }
            return array($box['width'] + $margins['left'] + $margins['right'], $box['y'] - $margins['top'], $box['y'] + $box['height'] + $margins['bottom']);
        };
        $own = $extent($root);
        if (null === $own || abs($own[0]) > self::BOX_TOLERANCE) return false;
        for ($before = $element->previousElementSibling; null !== $before; $before = $before->previousElementSibling) {
            $observation = self::observation($this->node($before) ?? array(), $viewport);
            if (null === $observation || self::style($observation['used_styles'], 'float') !== self::style($root['used_styles'], 'float')) continue;
            $beside = $extent($observation);
            if (null !== $beside && $beside[1] >= $own[1] - self::BOX_TOLERANCE && $beside[2] >= $own[2] - self::BOX_TOLERANCE) return true;
        }
        return false;
    }

    /** Whether an ancestor may take its width from its content at a captured viewport, and so from an empty box that has a width there. */
    public function mayWidenAnAncestor(DOMElement $element): bool
    {
        foreach ($this->viewports as $viewport) {
            $own = $this->usedStyles($element, $viewport);
            if (null !== $own && 'none' !== self::style($own, 'float')) continue; // {@see self::floatPlacesNothing()}
            for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
                $styles = $this->usedStyles($node, $viewport);
                if (null === $styles) break;
                if (! in_array(self::style($styles, 'display'), array('block', 'flow-root'), true) || 'none' !== self::style($styles, 'float') || self::outOfFlow($styles)) return true;
            }
        }
        return false;
    }

    /** Whether the element is a formatting context of its own at every captured viewport, so that no float inside it reaches out, nor one outside it in. */
    public function holdsItsFloats(DOMElement $element): bool
    {
        foreach ($this->viewports as $viewport) {
            $styles = $this->usedStyles($element, $viewport);
            if (null === $styles) return false;
            if ('none' === self::style($styles, 'float') && ! self::outOfFlow($styles) && in_array(self::style($styles, 'overflow-y'), array('visible', 'clip'), true)
                && ! in_array(self::style($styles, 'display'), array('flow-root', 'flex', 'grid', 'inline-flex', 'inline-grid', 'inline-block', 'table-cell'), true)) return false;
        }
        return array() !== $this->viewports;
    }

    /** @return array<string, mixed>|null */
    private function usedStyles(DOMElement $element, string $viewport): ?array
    {
        return self::observation($this->node($element) ?? array(), $viewport)['used_styles'] ?? null;
    }

    /** Whether no layer of a shadow is offset, blurred or spread: it then lies wholly under its own box. */
    private static function shadowIsUnseen(string $value): bool
    {
        if ('' === $value) return false;
        if ('none' === $value) return true;
        foreach (preg_split('/,(?![^(]*\))/', $value) ?: array() as $layer) {
            if (! str_contains($layer, 'inset') && 1 === preg_match('/(?:^|\s)0(?:px)?(?:\s0(?:px)?){1,3}(?:\s|$)/', $layer) && 0 === preg_match('/[1-9][\d.]*px/', $layer)) continue;
            return false;
        }
        return true;
    }

    /**
     * Records an unseen tree the page is saved without: it is no
     * child of its wrapper there and needs no containing block from it.
     */
    public function omit(DOMElement $element): void
    {
        $this->omitted[$element] = true;
    }

    /** Whether the element is, or is inside, a tree the page is saved without. */
    public function isOmitted(DOMElement $element): bool
    {
        for ($node = 0 === count($this->omitted) ? null : $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if (isset($this->omitted[$node])) return true;
        }
        return false;
    }

    /**
     * Whether an empty box laid over its siblings is neither seen nor hit: at
     * every viewport it is out of flow, paints nothing and lets every pointer
     * through, and its parent, which places it, clips on both axes, so it
     * cannot give anything outside more to scroll. A transform only moves it.
     */
    public function isUnseenOverlay(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        if (0 !== SourceDom::childElementCount($element) || '' !== trim($element->textContent ?? '') || ! $parent instanceof DOMElement) return false;
        $node = $this->node($element);
        $parentNode = $this->node($parent);
        if (null === $node || null === $parentNode) return false;
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            $around = self::observation($parentNode, $viewport);
            if (null === $observation || null === $around) return false;
            $styles = $observation['used_styles'];
            if ('absolute' !== self::style($styles, 'position') || 'none' !== self::style($styles, 'pointer-events')
                || 'none' !== self::style($styles, 'animation-name') || null !== self::paintReason(array('transform' => 'none') + $styles)
                || ! in_array(self::style($around['used_styles'], 'position'), array('relative', 'absolute', 'fixed', 'sticky'), true)) return false;
            foreach (array('overflow-x', 'overflow-y') as $property) {
                if (! in_array(self::style($around['used_styles'], $property), array('hidden', 'clip'), true)) return false;
            }
        }
        return array() !== $this->viewports;
    }

    /**
     * Whether the wrapper only repeats its parent's content box to its child:
     * an anonymous `width: 100%; height: 100%` frame between a box and the
     * content that overflows it. Unlike every other fold, the child's box may
     * be taller than the wrapper's; nothing sees the difference when:
     *
     * - the wrapper has no class, id or attribute besides an inline style
     *   that sets nothing but those two sizes, so no box, paint or identity
     *   of its own moves onto the child, its sizes included;
     * - at every captured viewport it is the only rendered content of a block
     *   container, so no box, not even an out-of-flow one placed at its
     *   static position, follows it, and starts at that container's content edge, spanning it,
     *   without margin, padding, border or generated box. A percentage on
     *   the child then resolves against the same box, and `100%` of a height
     *   is definite exactly where the parent's height is;
     * - the child is a static or relative block-level box without margins at
     *   the wrapper's origin, its width and at least its height, so the
     *   parent's scrollable overflow ends where it did. It is empty or a
     *   formatting context, so no margin inside it reaches past its bottom
     *   edge, where the wrapper's fixed height stopped it. The parent has no
     *   bottom padding, which would move from under the wrapper to under the
     *   child.
     */
    public function isPassThroughFrame(DOMElement $wrapper, DOMElement $child): bool
    {
        $parent = $wrapper->parentNode;
        if (! $parent instanceof DOMElement || $child->parentNode !== $wrapper || ! self::onlyFillsItsParent($wrapper)
            || ! $this->bordersAndPaddingAreZero($wrapper) || ! $this->generatedBoxesAreEmpty($wrapper)) return false;
        $wrapperNode = $this->node($wrapper);
        $childNode = $this->node($child);
        $parentNode = $this->node($parent);
        if (null === $wrapperNode || null === $childNode || null === $parentNode) return false;
        $empty = '' === trim($child->textContent) && array() === SourceDom::descendantElements($child) && $this->generatedBoxesAreEmpty($child);
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($wrapperNode, $viewport);
            $inner = self::observation($childNode, $viewport);
            $container = self::observation($parentNode, $viewport);
            if (null === $outer || null === $inner || null === $container
                || ! in_array(self::style($container['used_styles'], 'display'), array('block', 'flow-root'), true)
                || ! self::zeroLength(self::style($container['used_styles'], 'padding-bottom'))
                || 'block' !== self::style($outer['used_styles'], 'display') || 'static' !== self::style($outer['used_styles'], 'position')
                || ! $this->fillsParentContentBox($wrapper, $outer['border_box'], $viewport)
                || ! $this->isOnlyInFlowContent($wrapper, $viewport, true)) return false;
            $styles = $inner['used_styles'];
            if (! $empty && 'block' === self::style($styles, 'display') && in_array(self::style($styles, 'overflow-y'), array('visible', 'clip'), true)) return false;
            if (! in_array(self::style($styles, 'display'), self::BLOCK_LEVEL_DISPLAYS, true)
                || ! in_array(self::style($styles, 'position'), array('static', 'relative'), true)
                || 'none' !== self::style($styles, 'float')) return false;
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                if (! self::zeroLength(self::style($styles, 'margin-' . $side)) || ! self::zeroLength(self::style($outer['used_styles'], 'margin-' . $side))) return false;
            }
            $frame = $outer['border_box'];
            $box = $inner['border_box'];
            if ($box['height'] < $frame['height'] - self::BOX_TOLERANCE || ! self::sameBox(array('height' => $frame['height']) + $box, $frame)) return false;
        }
        return true;
    }

    /**
     * Whether the wrapper adds no box: without it, the child is laid out at
     * the same place in the same containing block, although its side margins
     * may give it another box than the wrapper's. At every captured viewport:
     *
     * - the wrapper is static, or relative with nothing to contain
     *   ({@see self::positionContainsNothing()}), unfloated, without margin, padding, border or
     *   generated box. It is either inline, so its parent lays the block
     *   inside it out as a block of its own, or a block that spans the
     *   content box of a block container;
     * - the child is an in-flow block-level box as tall as the wrapper, whose
     *   side margins alone account for the rest: together they fill it, or
     *   the child has the wrapper's box and its margins overflow it. Or the
     *   child floats and a block wrapper around it has no height: it holds
     *   nothing in flow, so margins collapse through it and the float starts
     *   where it would without it.
     *
     * An inline wrapper has no containing block of its own; a block one hands
     * the child its parent's. What the wrapper's rules do on the child, and at
     * widths not captured, is {@see RestatedWrapperFold}'s to prove.
     */
    public function isTransparent(DOMElement $wrapper, DOMElement $child): bool
    {
        $parent = $wrapper->parentNode;
        $wrapperNode = $this->node($wrapper);
        $childNode = $this->node($child);
        $parentNode = $parent instanceof DOMElement ? $this->node($parent) : null;
        if (null === $wrapperNode || null === $childNode || null === $parentNode || $child->parentNode !== $wrapper
            || ! $this->bordersAndPaddingAreZero($wrapper) || ! $this->generatedBoxesAreEmpty($wrapper)) return false;
        // Asked of every viewport at once, and only when one is positioned.
        $containsNothing = null;
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($wrapperNode, $viewport);
            $inner = self::observation($childNode, $viewport);
            $container = self::observation($parentNode, $viewport);
            if (null === $outer || null === $inner || null === $container) return false;
            $styles = $outer['used_styles'];
            $childStyles = $inner['used_styles'];
            $display = self::style($styles, 'display');
            if (('static' !== self::style($styles, 'position') && ! ($containsNothing ??= $this->positionContainsNothing($wrapper, $child))) || 'none' !== self::style($styles, 'float')
                || ! in_array(self::style($childStyles, 'display'), self::BLOCK_LEVEL_DISPLAYS, true)
                || ! in_array(self::style($childStyles, 'position'), array('static', 'relative'), true)) return false;
            $floats = 'none' !== self::style($childStyles, 'float');
            if ($floats && ('block' !== $display || $outer['border_box']['height'] > 0.0)) return false;
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                if (! self::zeroLength(self::style($styles, 'margin-' . $side))) return false;
            }
            if ('block' === $display) {
                $content = in_array(self::style($container['used_styles'], 'display'), array('block', 'flow-root', 'list-item', 'inline'), true) ? self::contentBox($container) : null;
                if (null === $content || ! self::sameBox(array('x' => $content['x'], 'width' => $content['width']) + $outer['border_box'], $outer['border_box'])) return false;
            } elseif ('inline' !== $display) {
                return false;
            }
            if ($floats || ('block' === $display && self::sameBox($inner['border_box'], $outer['border_box']))) continue;
            $left = self::pixels(self::style($childStyles, 'margin-left'));
            $right = self::pixels(self::style($childStyles, 'margin-right'));
            if (null === $left || null === $right) return false;
            $filled = $inner['border_box'];
            $filled['x'] -= $left;
            $filled['width'] += $left + $right;
            if (! self::sameBox($filled, $outer['border_box'])) return false;
        }
        return true;
    }

    /**
     * Whether the wrapper is a flex item that is only as large as its child's
     * margin box, whatever room the line has: a plain block around a box of a
     * fixed size, such as an icon beside a label. The child then sits where
     * the wrapper put it when it becomes the flex item itself, except that a
     * flex item of a fixed width shrinks below it, which the automatic minimum
     * size of the wrapper did not: the fold must stop it from shrinking. At
     * every captured viewport:
     *
     * - the wrapper is a static block in a flex container, without padding,
     *   border, clip or generated box, and does not grow;
     * - the child is an in-flow block-level box without auto or negative
     *   margins, and its margin box starts at the wrapper's origin and spans
     *   it on one axis; on the other the wrapper may be stretched.
     *
     * A block child must hold nothing whose margin could reach through it
     * once the wrapper no longer contains it: at most one image, no text.
     * A wrapper sharing its child's box everywhere is not read as one. What
     * the author rules do at other widths is {@see RestatedWrapperFold}'s to
     * prove.
     */
    public function isRigidFlexItem(DOMElement $wrapper, DOMElement $child): bool
    {
        $parent = $wrapper->parentNode;
        $wrapperNode = $this->node($wrapper);
        $childNode = $this->node($child);
        $parentNode = $parent instanceof DOMElement ? $this->node($parent) : null;
        if (null === $wrapperNode || null === $childNode || null === $parentNode || $child->parentNode !== $wrapper
            || ! $this->bordersAndPaddingAreZero($wrapper) || ! $this->generatedBoxesAreEmpty($wrapper) || ! self::holdsAtMostAnImage($child)) return false;
        $shared = true;
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($wrapperNode, $viewport);
            $inner = self::observation($childNode, $viewport);
            $container = self::observation($parentNode, $viewport);
            if (null === $outer || null === $inner || null === $container) return false;
            $styles = $outer['used_styles'];
            $childStyles = $inner['used_styles'];
            if (! in_array(self::style($container['used_styles'], 'display'), array('flex', 'inline-flex'), true)
                || 'block' !== self::style($styles, 'display') || 'static' !== self::style($styles, 'position') || 'none' !== self::style($styles, 'float')
                || 'visible' !== self::style($styles, 'overflow-x') || 'visible' !== self::style($styles, 'overflow-y')
                || ! in_array(self::style($childStyles, 'display'), self::BLOCK_LEVEL_DISPLAYS, true)
                || ! in_array(self::style($childStyles, 'position'), array('static', 'relative'), true) || 'none' !== self::style($childStyles, 'float')) return false;
            $shared = $shared && self::sameBox($outer['border_box'], $inner['border_box']);
            $filled = $inner['border_box'];
            foreach (array('left' => array('x', 'width'), 'right' => array('', 'width'), 'top' => array('y', 'height'), 'bottom' => array('', 'height')) as $side => [$origin, $length]) {
                $margin = self::pixels(self::style($childStyles, 'margin-' . $side));
                if (null === $margin || $margin < 0) return false;
                if ('' !== $origin) $filled[$origin] -= $margin;
                $filled[$length] += $margin;
            }
            $box = $outer['border_box'];
            $spans = static fn (string $length): bool => abs($filled[$length] - $box[$length]) <= self::BOX_TOLERANCE;
            if (abs($filled['x'] - $box['x']) > self::BOX_TOLERANCE || abs($filled['y'] - $box['y']) > self::BOX_TOLERANCE
                || (! $spans('width') && ! $spans('height'))
                || $filled['width'] > $box['width'] + self::BOX_TOLERANCE || $filled['height'] > $box['height'] + self::BOX_TOLERANCE) return false;
        }
        return ! $shared;
    }

    /**
     * Whether the wrapper is a grid item that is exactly its child's margin
     * box, so the child lands in the same place as the grid item itself. The
     * child may be drawn elsewhere by its own transform, which moves no
     * layout: the captured border box is the drawn one, so the box the child
     * is laid out in is its used size at the wrapper's origin, and drawing
     * that box through the child's transform must give the captured one. At
     * every captured viewport:
     *
     * - the wrapper is an unfloated block without padding, border or
     *   generated box, in a grid, where no margin inside it leaves it;
     * - the child is an in-flow block-level box without top or side margins,
     *   as wide as the wrapper, whose height and bottom margin together are
     *   the wrapper's height, and which the grid places as it placed the wrapper.
     *
     * What the author rules do at other widths is {@see RestatedWrapperFold}'s
     * to prove.
     */
    public function isGridItemOfMarginBox(DOMElement $wrapper, DOMElement $child): bool
    {
        $parent = $wrapper->parentNode;
        if (! $parent instanceof DOMElement || $child->parentNode !== $wrapper
            || ! $this->bordersAndPaddingAreZero($wrapper) || ! $this->generatedBoxesAreEmpty($wrapper)) return false;
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($this->node($wrapper) ?? array(), $viewport);
            $inner = self::observation($this->node($child) ?? array(), $viewport);
            $container = self::observation($this->node($parent) ?? array(), $viewport);
            if (null === $outer || null === $inner || null === $container
                || ! in_array(self::style($container['used_styles'], 'display'), array('grid', 'inline-grid'), true)
                || 'block' !== self::style($outer['used_styles'], 'display') || 'none' !== self::style($outer['used_styles'], 'float')
                || ! self::takesGridPlacement($container['used_styles'], $outer['used_styles'], array('margin-bottom' => '0px') + $inner['used_styles'])) return false;
            $size = self::usedBorderBoxSize($inner['used_styles']);
            $margin = self::pixels(self::style($inner['used_styles'], 'margin-bottom'));
            if (null === $size || null === $margin) return false;
            $box = $outer['border_box'];
            $laidOut = array('x' => $box['x'], 'y' => $box['y']) + $size;
            if (! self::sameBox(array('height' => $size['height'] + $margin) + $laidOut, $box)) return false;
            $drawn = self::drawnBox($laidOut, $inner['used_styles']);
            if (null === $drawn || ! self::sameBox($drawn, $inner['border_box'])) return false;
        }
        return true;
    }

    /**
     * The border box a box's used `width` and `height` give it, or null when
     * they are not lengths.
     *
     * @param array<string, mixed> $styles
     * @return array{width: float, height: float}|null
     */
    private static function usedBorderBoxSize(array $styles): ?array
    {
        $width = self::pixels(self::style($styles, 'width'));
        $height = self::pixels(self::style($styles, 'height'));
        if (null === $width || null === $height || ('border-box' !== self::style($styles, 'box-sizing') && ! self::paddingAndBorderAreZero($styles))) return null;
        return array('width' => $width, 'height' => $height);
    }

    /**
     * The bounding box of a border box drawn through its own flat transform,
     * or null for a transform that is not one.
     *
     * @param array{x: float, y: float, width: float, height: float} $box
     * @param array<string, mixed> $styles
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    private static function drawnBox(array $box, array $styles): ?array
    {
        $transform = self::style($styles, 'transform');
        if ('none' === $transform) return $box;
        $number = '(-?[\d.]+(?:e[+-]?\d+)?)';
        if (1 !== preg_match('/^matrix\(' . implode(',', array_fill(0, 6, $number)) . '\)$/', $transform, $matrix)
            || 1 !== preg_match('/^' . $number . 'px ' . $number . 'px(?: 0px)?$/', self::style($styles, 'transform-origin'), $origin)) return null;
        [, $a, $b, $c, $d, $e, $f] = array_map(floatval(...), $matrix);
        [, $originX, $originY] = array_map(floatval(...), $origin);
        $xs = $ys = array();
        foreach (array(-$originX, $box['width'] - $originX) as $x) {
            foreach (array(-$originY, $box['height'] - $originY) as $y) {
                $xs[] = $box['x'] + $originX + $a * $x + $c * $y + $e;
                $ys[] = $box['y'] + $originY + $b * $x + $d * $y + $f;
            }
        }
        return array('x' => min($xs), 'y' => min($ys), 'width' => max($xs) - min($xs), 'height' => max($ys) - min($ys));
    }

    /** Whether an element holds no text and no element but one `img` or `svg`. */
    private static function holdsAtMostAnImage(DOMElement $element): bool
    {
        $images = 0;
        foreach ($element->childNodes as $node) {
            if ($node instanceof DOMText && '' !== trim($node->data)) return false;
            if (! $node instanceof DOMElement) continue;
            if (++$images > 1 || ! in_array(strtolower($node->tagName), array('img', 'svg'), true)) return false;
        }
        return true;
    }

    /** An element whose only attribute is an inline style that is exactly `width: 100%; height: 100%`. */
    private static function onlyFillsItsParent(DOMElement $element): bool
    {
        foreach (BoxTree::authoredAttributes($element) as $attribute) {
            if ('style' !== strtolower($attribute->nodeName)) return false;
        }
        $declarations = RestatedWrapperIdentity::provableInlineDeclarations($element) ?? array();
        ksort($declarations);
        return array('height' => '100%', 'width' => '100%') === $declarations;
    }

    /**
     * Whether nothing else in the element's parent, text and generated boxes
     * included, is in flow at the viewport, or with `$rendered` has a box at all.
     */
    private function isOnlyInFlowContent(DOMElement $element, string $viewport, bool $rendered = false): bool
    {
        $absent = static fn (array $styles): bool => $rendered ? 'none' === self::style($styles, 'display') : self::outOfFlow($styles);
        $parent = $element->parentNode;
        $parentNode = $parent instanceof DOMElement ? $this->node($parent) : null;
        if (! $parent instanceof DOMElement || null === $parentNode) return false;
        foreach ($parent->childNodes as $sibling) {
            if ($sibling === $element) continue;
            if ($sibling instanceof DOMText && '' !== trim($sibling->data)) return false;
            if (! $sibling instanceof DOMElement) continue;
            $observation = self::observation($this->node($sibling) ?? array(), $viewport);
            if (null === $observation || ! $absent($observation['used_styles'])) return false;
        }
        $pseudo = $parentNode['viewports'][$viewport]['pseudo'] ?? array();
        if (! is_array($pseudo)) return false;
        foreach ($pseudo as $box) {
            if (! is_array($box) || ! is_array($box['used_styles'] ?? null) || ! $absent($box['used_styles'])) return false;
        }
        return true;
    }

    /** Whether nothing of the element is seen or takes part in the layout around it: where its boxes land shows nowhere. */
    public function isUnseenBesideContent(DOMElement $element): bool
    {
        return $this->isOmitted($element) || $this->isUnseenOverlay($element) || $this->isUnseenOutOfFlowTree($element);
    }

    /** Whether the element has a height at every captured viewport. */
    public function hasHeight(DOMElement $element): bool
    {
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($this->node($element) ?? array(), $viewport);
            if (null === $observation || $observation['border_box']['height'] <= 0.0) return false;
        }
        return array() !== $this->viewports;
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
     * A grid or flex child lays its items out in that same content box; what
     * its rules do at other widths is {@see RestatedWrapperFold}'s to prove.
     * Missing evidence, child sizing, margins and any other display refuse.
     */
    public function insetTransfersTo(DOMElement $wrapper, DOMElement $child): bool
    {
        $parentNode = $this->node($wrapper);
        $childNode = $this->node($child);
        if (null === $parentNode || null === $childNode || $child->parentNode !== $wrapper) return false;
        // Without padding there is no inset: whether a grid or flex child shares
        // the box is for the shared-box proof alone to answer.
        $padded = ! $this->bordersAndPaddingAreZero($wrapper);
        foreach ($this->viewports as $viewport) {
            $parent = self::observation($parentNode, $viewport);
            $leaf = self::observation($childNode, $viewport);
            if (null === $parent || null === $leaf) return false;
            $styles = $leaf['used_styles'];
            if (null !== self::paintReason($styles) || ! in_array(self::style($styles, 'display'), $padded ? self::BLOCK_LEVEL_DISPLAYS : array('block'), true)
                || ! $this->keepsItsPlaceWhenInset($child, $styles, $viewport) || 'none' !== self::style($styles, 'float')) return false;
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
            if (! $padded && $this->minimumHeightLeavesRoomBelow($parent, $leaf)) $expanded['height'] = $parent['border_box']['height'];
            if (! self::sameBox($expanded, $parent['border_box'])) return false;
        }
        return true;
    }

    /**
     * Whether, at some captured viewport, its minimum height makes the wrapper
     * taller than its child, whatever the child states: a box folded into the
     * child before may be the one {@see self::insetTransfersTo()} compared.
     */
    public function minimumHeightMakesTaller(DOMElement $wrapper, DOMElement $child): bool
    {
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($this->node($wrapper) ?? array(), $viewport);
            $inner = self::observation($this->node($child) ?? array(), $viewport);
            $minimum = null === $outer ? null : self::pixels(self::style($outer['used_styles'], 'min-height'));
            if (null !== $outer && null !== $minimum && $minimum > 0 && abs($minimum - $outer['border_box']['height']) <= self::BOX_TOLERANCE
                && (null === $inner || $minimum - $inner['border_box']['height'] > self::BOX_TOLERANCE)) return true;
        }
        return false;
    }

    /**
     * Whether only its minimum height makes the wrapper taller than the child
     * at its top. The child, a plain block that paints nothing, ends as far
     * down once it has that minimum height itself, and its content, which
     * starts at its top, stays where it is.
     *
     * @param array{border_box: array{x: float, y: float, width: float, height: float}, used_styles: array<string, mixed>} $wrapper
     * @param array{border_box: array{x: float, y: float, width: float, height: float}, used_styles: array<string, mixed>} $child
     */
    private function minimumHeightLeavesRoomBelow(array $wrapper, array $child): bool
    {
        $minimum = self::pixels(self::style($wrapper['used_styles'], 'min-height'));
        return null !== $minimum && abs($minimum - $wrapper['border_box']['height']) <= self::BOX_TOLERANCE
            && $child['border_box']['height'] < $minimum && self::zeroLength(self::style($child['used_styles'], 'min-height'))
            && 'block' === self::style($wrapper['used_styles'], 'display')
            && in_array(self::style($child['used_styles'], 'align-content'), array('', 'normal'), true);
    }

    /**
     * Whether growing the child's box by the wrapper's padding moves nothing
     * placed against it. A relative child is the containing block of the
     * absolute boxes below it, and its padding box is what grows: it must
     * have none, and no offset or stacking order of its own.
     */
    private function keepsItsPlaceWhenInset(DOMElement $child, array $styles, string $viewport): bool
    {
        $position = self::style($styles, 'position');
        if ('static' === $position) return true;
        if ('relative' !== $position || 'auto' !== self::style($styles, 'z-index') || $this->containsOutOfFlowFor($child, $viewport)) return false;
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            $offset = self::style($styles, $side);
            if ('auto' !== $offset && ! self::zeroLength($offset)) return false;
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
            if (! in_array(self::style($styles, 'display'), self::BLOCK_LEVEL_DISPLAYS, true) || ! $this->keepsItsPlaceWhenInset($child, $styles, $viewport) || 'none' !== self::style($styles, 'float')) return 'child_formatting_context:' . $viewport;
        }
        return 'expanded_box_mismatch';
    }

    /** Elements read for the containing block a wrapper gives up, for tests that count work. */
    public static int $containingBlockReads = 0;

    /** The widest border a picture that fills its frame may have around it. */
    private const PICTURE_BORDER = 4.0;

    /** Whether the picture is the frame's box, but for a thin border, at every captured viewport. */
    public function pictureFills(DOMElement $frame, DOMElement $picture): bool
    {
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($this->node($frame) ?? array(), $viewport)['border_box'] ?? null;
            $inner = self::observation($this->node($picture) ?? array(), $viewport)['border_box'] ?? null;
            if (null === $outer || null === $inner || $inner['width'] <= 0.0 || $inner['height'] <= 0.0) return false;
            foreach (array(array('x', 'width'), array('y', 'height')) as [$start, $size]) {
                if (abs($inner[$start] - $outer[$start]) > self::PICTURE_BORDER || abs($inner[$start] + $inner[$size] - $outer[$start] - $outer[$size]) > self::PICTURE_BORDER) return false;
            }
        }
        return array() !== $this->viewports;
    }

    /**
     * Whether the wrapper's relative offset can move with its position onto a
     * child of the same box: the containing block moves with it, or nothing
     * the capture placed was placed against it.
     */
    public function offsetTransfersTo(DOMElement $wrapper, DOMElement $child): bool
    {
        if ($this->positionTransfersTo($wrapper, $child)) return true;
        if (! $this->sharesBorderBox($wrapper, $child) || ! $this->bordersAndPaddingAreZero($wrapper)) return false;
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($this->node($wrapper) ?? array(), $viewport)['used_styles'] ?? array();
            $inner = self::observation($this->node($child) ?? array(), $viewport)['used_styles'] ?? array();
            if ('relative' !== self::style($outer, 'position') || ! in_array(self::style($inner, 'position'), array('static', 'relative'), true)
                || 'auto' !== self::style($outer, 'z-index') || 'auto' !== self::style($inner, 'z-index') || $this->containsOutOfFlowFor($wrapper, $viewport)) return false;
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                $offset = self::style($inner, $side);
                if ('auto' !== $offset && ! self::zeroLength($offset)) return false;
            }
        }
        return true;
    }

    /**
     * A relative containing block moves only onto an equal padding box that
     * has no offset of its own: unpositioned, or itself relative. The wrapper's own offsets may move with it: they shifted
     * both boxes alike, and shift the child as far from the same place.
     */
    public function positionTransfersTo(DOMElement $wrapper, DOMElement $child): bool
    {
        if (! $this->insetTransfersTo($wrapper, $child) && ! $this->paddingBoxIsShared($wrapper, $child)) return false;
        $positions = $this->usedValues($wrapper, 'position');
        if (null === $positions) return false;
        foreach ($positions as $position) if ('relative' !== $position) return false;
        // Observe descendants too: missing evidence must not silently establish a
        // new containing block. One enclosed by an observed positioned element
        // below the child has its containing block there, observed or not.
        // Outside the child the wrapper itself is that element.
        // Read downwards: a list of hundreds of items asks each element once,
        // not every ancestor of every item again.
        $open = array(array($child, $this->viewports));
        while (null !== ($next = array_pop($open))) {
            [$parent, $viewports] = $next;
            foreach ($parent->childNodes as $node) {
                if (! $node instanceof DOMElement) continue;
                ++self::$containingBlockReads;
                if (null === $this->usedValues($node, 'position')) return false;
                if (null === $node->firstElementChild) continue;
                $below = array_filter($viewports, fn (string $viewport): bool => ! $this->isObservedPositioned($node, $viewport));
                if (array() !== $below) $open[] = array($node, $below);
            }
        }
        return true;
    }

    /**
     * Whether a float moves onto a child with the wrapper's own box: the child
     * is an in-flow block, which the wrapper's rules float in its place, or
     * floats to the same side itself. Neither has a margin at any captured
     * viewport, so the child starts at the edge the wrapper started at.
     */
    public function floatTransfersTo(DOMElement $wrapper, DOMElement $child): bool
    {
        if ($child->parentNode !== $wrapper || ! $this->bordersAndPaddingAreZero($wrapper)) return false;
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($this->node($wrapper) ?? array(), $viewport);
            $inner = self::observation($this->node($child) ?? array(), $viewport);
            if (null === $outer || null === $inner || ! self::sameBox($outer['border_box'], $inner['border_box'])) return false;
            $styles = $inner['used_styles'];
            if (! in_array(self::style($styles, 'display'), self::BLOCK_LEVEL_DISPLAYS, true)
                || ! in_array(self::style($styles, 'position'), array('static', 'relative'), true)
                || ! in_array(self::style($styles, 'float'), array('none', self::style($outer['used_styles'], 'float')), true)) return false;
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                if (! self::zeroLength(self::style($styles, 'margin-' . $side)) || ! self::zeroLength(self::style($outer['used_styles'], 'margin-' . $side))) return false;
            }
        }
        return true;
    }

    /**
     * Whether a relative position moves onto a child of another box because no
     * descendant takes its containing block from it: neither box is offset or
     * raised, and the child only paints where the wrapper's content painted.
     */
    public function positionContainsNothing(DOMElement $wrapper, DOMElement $child): bool
    {
        foreach ($this->viewports as $viewport) {
            foreach (array($wrapper, $child) as $element) {
                $observation = self::observation($this->node($element) ?? array(), $viewport);
                if (null === $observation || ! in_array(self::style($observation['used_styles'], 'position'), array('static', 'relative'), true)
                    || 'auto' !== self::style($observation['used_styles'], 'z-index')) return false;
                foreach (array('top', 'right', 'bottom', 'left') as $side) {
                    $offset = self::style($observation['used_styles'], $side);
                    if ('auto' !== $offset && ! self::zeroLength($offset)) return false;
                }
            }
            if ($this->containsOutOfFlowFor($wrapper, $viewport)) return false;
        }
        return true;
    }

    /** Whether an observed positioned element strictly between `$element` and `$boundary` encloses the element at the viewport. */
    public function enclosedByPositioned(DOMElement $element, DOMElement $boundary, string $viewport): bool
    {
        for ($ancestor = $element->parentNode; $ancestor instanceof DOMElement && $ancestor !== $boundary; $ancestor = $ancestor->parentNode) {
            if ($this->isObservedPositioned($ancestor, $viewport)) return true;
        }
        return false;
    }

    private function isObservedPositioned(DOMElement $element, string $viewport): bool
    {
        $observation = self::observation($this->node($element) ?? array(), $viewport);
        return null !== $observation && 'static' !== self::style($observation['used_styles'], 'position');
    }

    /**
     * Whether the child's padding box is the wrapper's at every captured
     * viewport, the containing block a relative wrapper gives positioned
     * descendants: neither has a border, the wrapper has no padding, and
     * their border boxes coincide. The child's own padding lies inside its
     * padding box, so it does not move that box. Becoming relative changes
     * nothing else on the child: it is an in-flow block-level box, whatever
     * it lays its own content out as, and its `z-index` and offsets are
     * `auto` (or zero), so neither starts to apply. A child that clips would
     * start clipping the absolute boxes that escaped to the wrapper, so it
     * takes the position only when there are none.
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
            if (! in_array(self::style($styles, 'display'), self::BLOCK_LEVEL_DISPLAYS, true) || ! in_array(self::style($styles, 'position'), array('static', 'relative'), true)
                || 'none' !== self::style($styles, 'float') || 'auto' !== self::style($styles, 'z-index')) return false;
            if (('visible' !== self::style($styles, 'overflow-x') || 'visible' !== self::style($styles, 'overflow-y')) && $this->containsOutOfFlowFor($wrapper, $viewport)) return false;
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
     *
     * With `$widthOnly` the parent need only be as wide as the wrapper, not
     * as tall: all a percentage width reads. It is a block container, or a
     * grid of one column however many items it stacks
     * ({@see self::gridColumnTransfers()}).
     */
    public function containingBlockTransfers(DOMElement $wrapper, DOMElement $child, bool $widthOnly = false): bool
    {
        if ($child->parentNode !== $wrapper || ! $this->bordersAndPaddingAreZero($wrapper)) return false;
        foreach ($this->viewports as $viewport) {
            if ($this->containingBlockTransfersAt($wrapper, $child, $viewport, $widthOnly)) continue;
            // Inside a panel hidden here nothing has a size: its counterpart in
            // the shown panel tells its width. Its height is its own content's.
            $counterpart = $widthOnly ? $this->shownCounterpart($wrapper, $child, $viewport) : null;
            $counterpartChild = null === $counterpart ? null : $this->soleRenderedChild($counterpart);
            if (null === $counterpart || null === $counterpartChild || ! $this->containingBlockTransfersAt($counterpart, $counterpartChild, $viewport, true)) return false;
        }
        return true;
    }

    /** {@see self::containingBlockTransfers()} at one viewport, for a wrapper without padding or border. */
    private function containingBlockTransfersAt(DOMElement $wrapper, DOMElement $child, string $viewport, bool $widthOnly): bool
    {
        $parent = $wrapper->parentNode;
        $outer = self::observation($this->node($wrapper) ?? array(), $viewport);
        $inner = self::observation($this->node($child) ?? array(), $viewport);
        $container = $parent instanceof DOMElement ? self::observation($this->node($parent) ?? array(), $viewport) : null;
        if (null === $outer || null === $inner || null === $container) return false;
        if (! in_array(self::style($outer['used_styles'], 'position'), array('static', 'relative'), true)
            || ! self::sameBox($outer['border_box'], $inner['border_box'])
            || ! $this->fillsParentContentBox($wrapper, $outer['border_box'], $viewport, $widthOnly)) return false;
        $display = self::style($container['used_styles'], 'display');
        if (in_array($display, array('block', 'flow-root', 'list-item'), true)) return true;
        return in_array($display, array('grid', 'inline-grid'), true)
            && ($widthOnly ? $this->gridColumnTransfers($wrapper, $child, $viewport) : $this->gridAreaTransfers($wrapper, $child, $viewport));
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
        if (! $this->isOnlyInFlowContent($wrapper, $viewport)) return false;
        return self::takesGridPlacement($gridStyles, $outer['used_styles'], $inner['used_styles']);
    }

    /**
     * Whether, at the viewport, the child of a wrapper in a grid of one
     * column would span that column after the fold, so a percentage width on
     * it resolves against the same length. The caller has proven the wrapper
     * in flow, without padding or border, as wide as the grid's content box
     * and sharing its border box with the child. The one column track is as
     * long as the content box, so each row's area is as wide, whichever row
     * the item lands in and whatever is stacked beside it.
     */
    private function gridColumnTransfers(DOMElement $wrapper, DOMElement $child, string $viewport): bool
    {
        $grid = $wrapper->parentNode;
        $gridNode = $grid instanceof DOMElement ? $this->node($grid) : null;
        $container = null === $gridNode ? null : self::observation($gridNode, $viewport);
        $outer = self::observation($this->node($wrapper) ?? array(), $viewport);
        $inner = self::observation($this->node($child) ?? array(), $viewport);
        if (null === $container || null === $outer || null === $inner) return false;
        $columns = self::style($container['used_styles'], 'grid-template-columns');
        $track = 1 === preg_match('/^\S+$/', $columns) ? self::pixels($columns) : null;
        if (null === $track || abs($track - $outer['border_box']['width']) > self::BOX_TOLERANCE) return false;
        return self::takesGridPlacement($container['used_styles'], $outer['used_styles'], $inner['used_styles']);
    }

    /**
     * Whether the child of a grid item takes the item's place unchanged: it is
     * block-level, so it is not blockified, neither floated nor out of flow,
     * without margins the grid would stop collapsing, and its line placement
     * and self-alignment agree with the item's.
     *
     * @param array<string, mixed> $grid
     * @param array<string, mixed> $item
     * @param array<string, mixed> $child
     */
    private static function takesGridPlacement(array $grid, array $item, array $child): bool
    {
        if (! in_array(self::style($child, 'display'), array('block', 'flow-root', 'list-item', 'flex', 'grid'), true)
            || ! in_array(self::style($child, 'position'), array('static', 'relative'), true)
            || 'none' !== self::style($child, 'float')) return false;
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            if (! self::zeroLength(self::style($child, 'margin-' . $side))) return false;
        }
        foreach (array('grid-row-start', 'grid-row-end', 'grid-column-start', 'grid-column-end') as $property) {
            // A child that names no line lands in the only area the grid has.
            if (! in_array(self::style($child, $property), array('auto', self::style($item, $property)), true)) return false;
        }
        foreach (array('justify-self' => 'justify-items', 'align-self' => 'align-items') as $property => $items) {
            $default = trim(str_replace('legacy', '', self::style($grid, $items)));
            $values = array();
            foreach (array($item, $child) as $itemStyles) {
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

    /**
     * Whether `$root` is out of flow and it and every element inside it lie
     * wholly before the canvas's left edge at every captured viewport, with
     * nothing painted beyond their boxes. A left-to-right document cannot
     * scroll there, so none of it is ever seen or hit. A missing observation
     * for any element fails.
     */
    public function subtreeIsLeftOfCanvas(DOMElement $root): bool
    {
        if (array() === $this->viewports) return false;
        foreach (SourceDom::subtreeElements($root) as $element) {
            $node = $this->node($element);
            if (null === $node) return false;
            foreach ($this->viewports as $viewport) {
                $observation = self::observation($node, $viewport);
                if (null === $observation) return false;
                $styles = $observation['used_styles'];
                if ($element === $root && ! in_array(self::style($styles, 'position'), array('absolute', 'fixed'), true)) return false;
                if ('none' === self::style($styles, 'display')) continue;
                if ($observation['border_box']['x'] + $observation['border_box']['width'] > 0.0
                    || 'none' !== self::style($styles, 'box-shadow') || ! in_array(self::style($styles, 'text-shadow'), array('none', 'normal'), true)) return false;
            }
        }
        return true;
    }

    /** Whether used styles take the box out of flow or leave it unrendered. */
    private static function outOfFlow(array $styles): bool
    {
        return 'none' === self::style($styles, 'display') || in_array(self::style($styles, 'position'), array('absolute', 'fixed'), true);
    }

    /** Whether both elements have the same border box at every captured viewport. */
    public function sharesBorderBox(DOMElement $wrapper, DOMElement $child): bool
    {
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($this->node($wrapper) ?? array(), $viewport);
            $inner = self::observation($this->node($child) ?? array(), $viewport);
            if (null === $outer || null === $inner || ! self::sameBox($outer['border_box'], $inner['border_box'])) return false;
        }
        return array() !== $this->viewports;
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
     * Whether an element's text reads as part of what surrounds it: at every
     * captured viewport it has its parent's text colour, and paints no fill
     * under it. An icon drawn once beside the text is no fill.
     */
    public function showsSurroundingTextColor(DOMElement $element): bool
    {
        $parent = $element->parentNode;
        $colors = $this->usedValues($element, 'color');
        $fills = $this->usedValues($element, 'background-color');
        if (! $parent instanceof DOMElement || null === $colors || null === $fills || $colors !== $this->usedValues($parent, 'color')) return false;
        foreach ($fills as $fill) if (! CssValueInspector::isTransparentColor($fill)) return false;
        $repeats = $this->usedValues($element, 'background-repeat') ?? array();
        $sizes = $this->usedValues($element, 'background-size') ?? array();
        foreach ($this->usedValues($element, 'background-image') ?? array('unobserved' => '') as $viewport => $image) {
            if ('none' === $image) continue;
            if (! str_starts_with($image, 'url(') || 'no-repeat' !== ($repeats[$viewport] ?? '') || in_array($sizes[$viewport] ?? 'cover', array('cover', 'contain', '100%', '100% 100%'), true)) return false;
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
     * Captured viewport widths in CSS px, by viewport name, or null when any
     * captured viewport lacks one.
     *
     * @return array<string, float>|null
     */
    public function viewportWidths(): ?array
    {
        if (array() === $this->viewports) return null;
        foreach ($this->viewports as $viewport) {
            if (! isset($this->viewportWidths[$viewport])) return null;
        }
        return $this->viewportWidths;
    }

    /**
     * Whether every generated box of `$element` is empty at every captured
     * viewport: its content is the empty string and its border box has no
     * area. Such a box paints nothing and lays out no line, whatever text
     * properties it inherits. A pseudo-element the capture did not record
     * generated no box. Missing evidence for the element fails.
     */
    public function generatedBoxesAreEmpty(DOMElement $element): bool
    {
        $node = $this->node($element);
        if (null === $node) return false;
        foreach ($this->viewports as $viewport) {
            if (null === self::observation($node, $viewport)) return false;
            $pseudo = $node['viewports'][$viewport]['pseudo'] ?? array();
            if (! is_array($pseudo)) return false;
            foreach ($pseudo as $generated) {
                if (! is_array($generated) || ! in_array(trim((string) ($generated['content'] ?? '')), array('""', "''"), true)) return false;
                $box = $generated['border_box'] ?? null;
                if (! is_array($box) || 0.0 !== (float) ($box['width'] ?? -1) || 0.0 !== (float) ($box['height'] ?? -1)) return false;
            }
        }
        return true;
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
        $node = $this->pageNode($element);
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
     * @param list<string>|null $shownViewports Restrict the observations to these capture profiles.
     * @return list<array{viewport: float, left: float, width: float}>|null
     */
    public function renderedBoxes(DOMElement $element, ?array $shownViewports = null): ?array
    {
        $node = $this->pageNode($element);
        if (null === $node) return null;
        $boxes = array();
        foreach ($this->viewports as $viewport) {
            if (null !== $shownViewports && !in_array($viewport, $shownViewports, true)) continue;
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
     * Where the element sits down the page at every captured viewport it
     * rendered a box at, keyed by that viewport's width: its position, its
     * border box's top, bottom and width, and the top of its content box.
     * Null when the element has no evidence.
     *
     * @return array<int, array{position: string, top: float, bottom: float, width: float, content_top: float}>|null
     */
    public function renderedPlacement(DOMElement $element): ?array
    {
        $rendered = $this->renderedBoxes($element);
        $node = $this->pageNode($element);
        if (null === $rendered || null === $node) return null;
        $placement = array();
        foreach ($this->viewports as $viewport) {
            $width = $this->viewportWidths[$viewport] ?? null;
            $observation = self::observation($node, $viewport);
            if (null === $observation || ! in_array($width, array_column($rendered, 'viewport'), true)) continue;
            $box = $observation['border_box'];
            $styles = $observation['used_styles'];
            $placement[(int) round($width)] = array(
                'position' => self::style($styles, 'position'), 'top' => $box['y'], 'bottom' => $box['y'] + $box['height'], 'width' => $box['width'],
                'content_top' => $box['y'] + (self::pixels(self::borderWidth(self::style($styles, 'border-top'))) ?? 0.0) + (self::pixels(self::style($styles, 'padding-top')) ?? 0.0),
            );
        }
        return $placement;
    }

    /**
     * The element's content box (its border box less its horizontal borders
     * and padding) at every captured viewport it has a box at, keyed by that
     * viewport's width; null when the element has no evidence. A viewport
     * whose insets are not lengths is left out.
     *
     * @return array<int, array{left: float, width: float}>|null
     */
    public function renderedContentBoxes(DOMElement $element): ?array
    {
        $node = $this->pageNode($element);
        if (null === $node) return null;
        $boxes = array();
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            if (! isset($this->viewportWidths[$viewport]) || null === $observation || $observation['border_box']['width'] <= 0.0) continue;
            $inset = array();
            foreach (array('left', 'right') as $side) {
                $border = self::pixels(self::borderWidth(self::style($observation['used_styles'], 'border-' . $side)));
                $padding = self::pixels(self::style($observation['used_styles'], 'padding-' . $side));
                if (null === $border || null === $padding) continue 2;
                $inset[$side] = $border + $padding;
            }
            $box = $observation['border_box'];
            $boxes[(int) round($this->viewportWidths[$viewport])] = array('left' => $box['x'] + $inset['left'], 'width' => $box['width'] - $inset['left'] - $inset['right']);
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
     * Whether the font of a text host itself makes its lines taller than its
     * line height, at any captured viewport.
     *
     * Every line of `$host` starts with an invisible inline box in the host's
     * own font (the strut). When all of the text sits in a span with another
     * font family or size but the same line height, the two baselines sit at
     * different heights within that line height, and the line box grows to
     * hold both: a 30px line height renders 31px lines. Moving the span's
     * font onto the host removes the second font and with it that height.
     *
     * Measured, not derived: the fonts' metrics are not in the source. False
     * without evidence, for a line height that is not a length, and when a
     * span inside has another line height than the host.
     */
    public function hostFontHeightensLines(DOMElement $host): bool
    {
        $node = $this->node($host);
        if (null === $node) return false;
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($node, $viewport);
            if (null === $observation) continue;
            $styles = $observation['used_styles'];
            $line = self::pixels(self::style($styles, 'line-height'));
            if (null === $line || $line <= 0.0) continue;
            $height = $observation['border_box']['height'];
            foreach (array('top', 'bottom') as $side) {
                $border = self::pixels(self::borderWidth(self::style($styles, 'border-' . $side)));
                $padding = self::pixels(self::style($styles, 'padding-' . $side));
                if (null === $border || null === $padding) continue 2;
                $height -= $border + $padding;
            }
            $differs = false;
            for ($span = $this->soleRenderedChild($host); $span instanceof DOMElement; $span = $this->soleRenderedChild($span)) {
                $spanNode = $this->node($span);
                $spanObservation = null === $spanNode ? null : self::observation($spanNode, $viewport);
                if (null === $spanObservation || 'inline' !== self::style($spanObservation['used_styles'], 'display')
                    || self::pixels(self::style($spanObservation['used_styles'], 'line-height')) !== $line) continue 2;
                foreach (array('font-family', 'font-size') as $property) {
                    $differs = $differs || self::style($spanObservation['used_styles'], $property) !== self::style($styles, $property);
                }
            }
            $lines = floor(($height + self::BOX_TOLERANCE) / $line);
            if (! $differs || $lines < 1.0) continue;
            // Less than half a line height per line: more is other content.
            $added = ($height - $lines * $line) / $lines;
            if ($height - $lines * $line > self::BOX_TOLERANCE && $added < $line / 2) return true;
        }
        return false;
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

    /** Whether the capture recorded the element at every captured viewport. */
    public function isObserved(DOMElement $element): bool
    {
        $node = $this->node($element);
        if (null === $node) return false;
        foreach ($this->viewports as $viewport) {
            if (null === self::observation($node, $viewport)) return false;
        }
        return array() !== $this->viewports;
    }

    /**
     * The one solid colour `$layer`, the first child of `$box`, lays behind the
     * rest of the box at every captured viewport, or null.
     *
     * The box paints no background, radius or generated box, and holds no text
     * of its own. A border hides what is behind it: each side is one opaque
     * line, or none. The layer is absolutely placed over exactly what is
     * inside it, is not stacked, clipped to a shape or given an effect, and one box
     * of its tree covers it with the colour; nothing else in it paints. The
     * layer is painted after the box's in-flow content and before what is
     * positioned after it, so every other rendered child of the box has to be
     * positioned, and nothing in the box may be stacked below it.
     */
    public function coveringLayerColor(DOMElement $box, DOMElement $layer): ?string
    {
        $boxNode = $this->node($box);
        if (null === $boxNode || $layer->parentNode !== $box || ! $this->generatedBoxesAreEmpty($box)) return null;
        $siblings = array();
        foreach ($box->childNodes as $child) {
            if ($child instanceof DOMText && '' !== trim($child->data)) return null;
            if (! $child instanceof DOMElement || $child->isSameNode($layer)) continue;
            $siblings[] = $child;
        }
        $parts = array($layer, ...SourceDom::descendantElements($layer));
        $colors = array();
        foreach ($this->viewports as $viewport) {
            $observation = self::observation($boxNode, $viewport);
            if (null === $observation || $observation['border_box']['width'] <= 0.0) return null;
            $styles = $observation['used_styles'];
            if (! in_array(self::style($styles, 'display'), self::BLOCK_LEVEL_DISPLAYS, true)
                || ! in_array(self::style($styles, 'position'), array('relative', 'absolute', 'fixed', 'sticky'), true)
                || ! self::transparent(self::style($styles, 'background-color')) || 'none' !== self::style($styles, 'background-image')
                || 'text' === self::style($styles, 'background-clip') || '0px' !== self::style($styles, 'border-radius')) return null;
            $inside = $observation['border_box'];
            foreach (array('border-top' => array('y', 'height'), 'border-right' => array('', 'width'), 'border-bottom' => array('', 'height'), 'border-left' => array('x', 'width')) as $property => [$edge, $size]) {
                $width = self::opaqueBorderWidth(self::style($styles, $property));
                if (null === $width) return null;
                if ('' !== $edge) $inside[$edge] += $width;
                $inside[$size] -= $width;
            }
            $color = null;
            foreach ($parts as $part) {
                $node = $this->node($part);
                $own = null === $node ? null : self::observation($node, $viewport);
                if (null === $own || ! $this->generatedBoxesAreEmpty($part)) return null;
                $painted = $own['used_styles'];
                if ('none' === self::style($painted, 'animation-name') || '' === self::style($painted, 'animation-name') || 'normal' === self::style($painted, 'animation-name')) {
                    $unclipped = array('overflow-x' => 'visible', 'overflow-y' => 'visible', 'background-color' => 'transparent') + $painted;
                } else return null;
                if (null !== self::paintReason($unclipped) || 'visible' !== self::style($painted, 'visibility')
                    || 'auto' !== self::style($painted, 'z-index') || '0px' !== self::style($painted, 'border-radius')
                    || ! in_array(self::style($painted, 'mix-blend-mode'), array('', 'normal'), true)) return null;
                if ($part->isSameNode($layer) && ('absolute' !== self::style($painted, 'position') || ! self::sameBox($inside, $own['border_box']))) return null;
                if (self::transparent(self::style($painted, 'background-color'))) continue;
                if (null !== $color || in_array(self::style($painted, 'display'), array('', 'none', 'contents'), true) || ! self::sameBox($inside, $own['border_box'])) return null;
                $color = self::solidColor(self::style($painted, 'background-color'));
                if (null === $color) return null;
            }
            if (null === $color) return null;
            $colors[$color] = true;
            foreach ($siblings as $sibling) {
                $node = $this->node($sibling);
                $beside = null === $node ? null : self::observation($node, $viewport);
                if (null === $beside) return null;
                if ('none' !== self::style($beside['used_styles'], 'display') && ! in_array(self::style($beside['used_styles'], 'position'), array('relative', 'absolute', 'fixed', 'sticky'), true)) return null;
                foreach (array($sibling, ...SourceDom::descendantElements($sibling)) as $element) {
                    $stacked = self::observation($this->node($element) ?? array(), $viewport);
                    if (null !== $stacked && str_starts_with(self::style($stacked['used_styles'], 'z-index'), '-')) return null;
                }
            }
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
     * viewport: the parent's border box less its borders and padding, or with
     * `$widthOnly` spans it from side to side.
     *
     * @param array{x: float, y: float, width: float, height: float} $box
     */
    private function fillsParentContentBox(DOMElement $element, array $box, string $viewport, bool $widthOnly = false): bool
    {
        $parent = $element->parentNode;
        if (! $parent instanceof DOMElement) return false;
        $node = $this->node($parent);
        $observation = null === $node ? null : self::observation($node, $viewport);
        if (null === $observation) return false;
        $content = self::contentBox($observation);
        if (null === $content) return false;
        if ($widthOnly) $content = array('x' => $content['x'], 'width' => $content['width']) + $box;
        return self::sameBox($box, $content);
    }

    /**
     * The observed border box less its borders and padding, or null when one is unreadable.
     *
     * @param array{border_box: array{x: float, y: float, width: float, height: float}, used_styles: array<string, mixed>} $observation
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    private static function contentBox(array $observation): ?array
    {
        $styles = $observation['used_styles'];
        $inset = array();
        foreach (array('top', 'right', 'bottom', 'left') as $side) {
            $border = self::pixels(self::borderWidth(self::style($styles, 'border-' . $side)));
            $padding = self::pixels(self::style($styles, 'padding-' . $side));
            if (null === $border || null === $padding) return null;
            $inset[$side] = $border + $padding;
        }
        $parentBox = $observation['border_box'];
        return array(
            'x' => $parentBox['x'] + $inset['left'],
            'y' => $parentBox['y'] + $inset['top'],
            'width' => $parentBox['width'] - $inset['left'] - $inset['right'],
            'height' => $parentBox['height'] - $inset['top'] - $inset['bottom'],
        );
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
        return ! $this->isOmitted($wrapper) && $this->placesOutOfFlowBelow($wrapper, $viewport);
    }

    /** {@see self::containsOutOfFlowFor()} below `$element`, which leaves out what an element between encloses. */
    private function placesOutOfFlowBelow(DOMElement $element, string $viewport): bool
    {
        foreach ($element->childNodes as $child) {
            // An unseen overlay emits no block, so nothing of it is placed.
            if (! $child instanceof DOMElement || isset($this->omitted[$child]) || $this->isUnseenOverlay($child)) continue;
            $observation = self::observation($this->node($child) ?? array(), $viewport);
            if (null === $observation) return true;
            $position = self::style($observation['used_styles'], 'position');
            if ('absolute' === $position) return true;
            // The containing block is the nearest positioned ancestor: under
            // an observed positioned element below the wrapper, a descendant
            // cannot rely on the wrapper, observed or not.
            if ('static' === $position && $this->placesOutOfFlowBelow($child, $viewport)) return true;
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

    /**
     * Whether the wrapper's plain background colour fills the same pixels as
     * its child's: at every captured viewport the two border boxes are equal,
     * neither has a border, and the child paints, clips and transforms
     * nothing of its own that would cover or change the colour.
     */
    public function backgroundColorTransfersTo(DOMElement $wrapper, DOMElement $child): bool
    {
        $wrapperNode = $this->node($wrapper);
        $childNode = $this->node($child);
        if (null === $wrapperNode || null === $childNode || $child->parentNode !== $wrapper) return false;
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($wrapperNode, $viewport);
            $inner = self::observation($childNode, $viewport);
            if (null === $outer || null === $inner || ! self::sameBox($outer['border_box'], $inner['border_box'])
                || 'none' !== self::style($outer['used_styles'], 'background-image') || null !== self::paintReason($inner['used_styles'])) return false;
            foreach (array('top', 'right', 'bottom', 'left') as $side) {
                if (! self::noBorder(self::style($outer['used_styles'], 'border-' . $side))) return false;
            }
        }
        return true;
    }

    /**
     * Whether the wrapper is a flex column, at some captured viewports, whose
     * only item renders as the same block without it: at every one the two
     * border boxes are equal, and the item is a block whose vertical padding
     * keeps its content's margins inside, as a flex item keeps them.
     */
    public function isColumnOfOneBlock(DOMElement $wrapper, DOMElement $child): bool
    {
        $wrapperNode = $this->node($wrapper);
        $childNode = $this->node($child);
        if (null === $wrapperNode || null === $childNode || $child->parentNode !== $wrapper || ! $this->bordersAndPaddingAreZero($wrapper)) return false;
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($wrapperNode, $viewport);
            $inner = self::observation($childNode, $viewport);
            if (null === $outer || null === $inner || ! self::sameBox($outer['border_box'], $inner['border_box'])) return false;
            $display = self::style($outer['used_styles'], 'display');
            if ('block' !== $display && ('flex' !== $display || 'column' !== self::style($outer['used_styles'], 'flex-direction'))) return false;
            if ('block' !== self::style($inner['used_styles'], 'display')) return false;
            foreach (array('top', 'bottom') as $side) {
                if (! ((float) self::pixels(self::style($inner['used_styles'], 'padding-' . $side)) > 0.0)) return false;
            }
        }
        return true;
    }

    /**
     * Whether the wrapper only holds one box of its own size: at every
     * captured viewport the child is the only thing in flow in it, neither has
     * room around the other, and where the wrapper is a grid its one column
     * and its one row are as long as both.
     */
    public function isFilledByOneItem(DOMElement $wrapper, DOMElement $child): bool
    {
        if ($child->parentNode !== $wrapper || ! $this->bordersAndPaddingAreZero($wrapper)) return false;
        foreach ($this->viewports as $viewport) {
            $outer = self::observation($this->node($wrapper) ?? array(), $viewport);
            $inner = self::observation($this->node($child) ?? array(), $viewport);
            if (null === $outer || null === $inner || ! self::sameBox($outer['border_box'], $inner['border_box'])) return false;
            $styles = $inner['used_styles'];
            if (! in_array(self::style($styles, 'display'), self::BLOCK_LEVEL_DISPLAYS, true) || ! in_array(self::style($styles, 'position'), array('static', 'relative'), true)
                || 'none' !== self::style($styles, 'float') || ! $this->isOnlyInFlowContent($child, $viewport)) return false;
            $display = self::style($outer['used_styles'], 'display');
            if (! in_array($display, array('block', 'flex', 'grid'), true)) return false;
            foreach ('grid' === $display ? array('columns' => 'width', 'rows' => 'height') : array() as $axis => $length) {
                $track = self::pixels(self::style($outer['used_styles'], 'grid-template-' . $axis));
                if (null === $track || abs($track - $outer['border_box'][$length]) > self::BOX_TOLERANCE) return false;
            }
        }
        return array() !== $this->viewports;
    }

    /**
     * Whether the wrapper's clip only repeats one below it, so that moving it
     * onto the child changes neither what is trimmed nor what can scroll: the
     * child, or a box reached from it through sole children, hides or clips
     * both axes the same way on the same box. At every captured viewport every
     * box of that run shares the wrapper's border box and has no border, so
     * all padding boxes coincide; the wrapper rounds no corner; and no box
     * below it paints outside its own edges, which only the wrapper would
     * trim. A box that scrolls has scrollbars of its own and refuses, unless the
     * child scrolls the same axis on the same box. `$value`
     * is a clip an inner fold already brought to the wrapper, which the
     * evidence of the source does not show there.
     */
    public function clipRepeatsBelow(DOMElement $wrapper, DOMElement $child, ?string $value = null): bool
    {
        $wrapperNode = $this->node($wrapper);
        if (null === $wrapperNode || array() === $this->viewports || $child->parentNode !== $wrapper) return false;
        for ($box = $child; null !== $box; $box = $this->soleRenderedChild($box)) {
            $node = $this->node($box);
            if (null === $node) return false;
            $repeats = true;
            foreach ($this->viewports as $viewport) {
                $outer = self::observation($wrapperNode, $viewport);
                $inner = self::observation($node, $viewport);
                if (null === $outer || null === $inner || ! self::sameBox($outer['border_box'], $inner['border_box'])
                    || 1 !== preg_match('/^(?:0(?:px|%)?\s*)+$/', self::style($outer['used_styles'], 'border-radius'))
                    || 'none' !== self::style($inner['used_styles'], 'box-shadow') || 1 !== preg_match('/(?:^|\s)none(?:\s|$)/', self::style($inner['used_styles'], 'outline'))) return false;
                foreach (array('top', 'right', 'bottom', 'left') as $side) {
                    if (! self::noBorder(self::style($outer['used_styles'], 'border-' . $side)) || ! self::noBorder(self::style($inner['used_styles'], 'border-' . $side))) return false;
                }
                foreach (array('overflow-x', 'overflow-y') as $property) {
                    $own = self::style($outer['used_styles'], $property);
                    $clip = $value ?? $own;
                    $below = self::style($inner['used_styles'], $property);
                    // Hiding one axis computes the other to `auto`. A child that
                    // does so on the same box leaves the wrapper nothing to scroll.
                    if ('auto' === $own && 'auto' === $below && $box->isSameNode($child)) continue;
                    if (! in_array($clip, array('hidden', 'clip'), true) || ! in_array($own, array('visible', $clip), true)) return false;
                    if ($below === $clip) continue;
                    if ('visible' !== $below) return false;
                    $repeats = false;
                }
            }
            if ($repeats) return true;
        }
        return false;
    }

    /** The one child element that renders anything, when no text stands beside it. */
    private function soleRenderedChild(DOMElement $element): ?DOMElement
    {
        $sole = null;
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText && '' !== trim($child->data)) return null;
            if (! $child instanceof DOMElement || $this->isEmptyZeroBox($child) || $this->isUnseenOverlay($child)) continue;
            if (null !== $sole) return null;
            $sole = $child;
        }
        return $sole;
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

    /** The width of a border that is one opaque line, 0 where there is none, null where what is behind it may show. */
    private static function opaqueBorderWidth(string $value): ?float
    {
        if (self::noBorder($value)) return 0.0;
        return 1 === preg_match('/^(\d+(?:\.\d+)?)px solid rgb\(\d+,\d+,\d+\)$/', $value, $border) ? (float) $border[1] : null;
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
        $value = trim($value);

        return strtolower(str_contains($value, ',') ? trim((string) preg_replace('/\s*,\s*/', ',', $value)) : $value);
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
        if (! $this->openedNodes->offsetExists($element)) return $this->pageNode($element);
        $node = $this->openedNodes[$element];
        if ($this->readsStandIns) foreach ($this->standInViewports($element) as $viewport => $other) $node['viewports'][$viewport] = $node['viewports'][$other];
        return $node;
    }

    /** @return array<string, mixed>|null What the page's own sidecar observed, at rest. */
    private function pageNode(DOMElement $element): ?array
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
