<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics;

use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\Support\DocumentVariantIds;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\DefaultCommentAttributes;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

/**
 * The post-serialization pass that settles fallback bindings: groups qualified
 * purchase control runs under one anchor, then resolves each fallback's
 * binding to the serialized block markup it addresses.
 */
final class FallbackBindingFinalizer
{
    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly HtmlTransformerSession $session,
        private readonly CommerceFallbackReporter $commerceReporter
    ) {
    }

    /** Group only qualified purchase control runs, without changing source qualification. */
    public function anchorPurchaseControlRuns(array &$blocks, array &$fallbacks): void
    {
        foreach ( $fallbacks as &$slotFallback ) {
            $paths = $slotFallback['binding']['_binding_control_slot_paths'] ?? null;
            unset($slotFallback['binding']['_binding_control_slot_paths']);
            $form = $slotFallback['binding']['_binding_anchor_selector'] ?? null;
            if ( is_array($paths) && is_string($form) && $this->anchorControlSlot($blocks, $form, $paths) ) {
                $slotFallback['binding']['_binding_anchor_selector'] = 'purchase-control-slot:' . $form;
            }
        }
        unset($slotFallback);
        $provenanceIndexes = array();
        $index = 0;
        $this->bindingProvenanceIndexes($blocks, $provenanceIndexes, $index);
        $anchors = $this->bindingAnchorSelectorIndexes($provenanceIndexes);
        $index = 0;
        $this->sourceAnchorSelectorIndexes($blocks, $anchors, $index);
        $runs = array();
        foreach ( $fallbacks as &$fallback ) {
            $selectors = $fallback['binding']['_binding_control_run_selectors'] ?? null;
            $boxes = $fallback['binding']['_binding_purchase_box_selectors'] ?? array();
            $keepBox = true === ($fallback['binding']['_binding_keeps_box'] ?? null);
            unset($fallback['binding']['_binding_control_run_selectors'], $fallback['binding']['_binding_purchase_box_selectors'], $fallback['binding']['_binding_keeps_box']);
            // A plain wrapper may have no block of its own, and a form cannot
            // replace one button of a shared buttons block. Without a usable
            // box the anchor stays as it was, on the whole row.
            foreach ( $boxes as $box ) {
                $boxIndex = $anchors[$box] ?? null;
                if ( null === $boxIndex || 'core/button' === $this->blockNameAt($blocks, $boxIndex) ) continue;
                $selectors = array($box);
                break;
            }
            if ( ! is_array($selectors) ) continue;
            $indexes = array_map(static fn (string $selector): ?int => $anchors[$selector] ?? null, $selectors);
            if ( in_array(null, $indexes, true) ) {
                $fallback['binding'] = array();
                continue;
            }
            // The form replaces what is inside a box that keeps its own space.
            if ( $keepBox && array() === $boxes && 'core/group' === $this->blockNameAt($blocks, $indexes[0]) ) {
                $inside = $this->childIndexesAt($blocks, $indexes[0]);
                if ( count($inside) > 1 ) $indexes = $inside;
            }
            $selector = count($indexes) > 1 ? 'purchase-control-run:' . $selectors[0] : $selectors[0];
            $fallback['binding']['_binding_anchor_selector'] = $selector;
            $runs[$indexes[0]] = array('end' => $indexes[count($indexes) - 1], 'selector' => $selector);
        }
        unset($fallback);
        $index = 0;
        $walk = function (array &$siblings, ?array &$innerContent = null) use (&$walk, &$index, $runs): void {
            $positions = array();
            foreach ( $siblings as &$block ) {
                $positions[] = '' !== (string) ($block['blockName'] ?? '') ? $index++ : null;
                if ( is_array($block['innerBlocks'] ?? null) ) $walk($block['innerBlocks'], $block['innerContent']);
            }
            unset($block);
            for ( $start = count($siblings) - 1; $start >= 0; --$start ) {
                $run = null === $positions[$start] ? null : ($runs[$positions[$start]] ?? null);
                if ( null === $run ) continue;
                $end = array_search($run['end'], $positions, true);
                if ( false === $end || $end < $start ) continue;
                if ( $end === $start ) continue;
                $group = $this->blocks->createBlock('core/group', array('layout' => array('type' => 'default')), array_slice($siblings, $start, $end - $start + 1));
                $group['_source_anchor_selector'] = $run['selector'];
                array_splice($siblings, $start, $end - $start + 1, array($group));
                // The run now occupies its first child's slot. Remove the
                // other slots at this same mutation boundary, preserving all
                // literal wrapper markup and inter-child whitespace.
                if ( null !== $innerContent ) {
                    $childIndex = 0;
                    $innerContent = array_values(array_filter($innerContent, static function ($part) use (&$childIndex, $start, $end): bool {
                        if ( null !== $part ) return true;
                        $slot = $childIndex++;
                        return $slot <= $start || $slot > $end;
                    }));
                }
            }
        };
        $walk($blocks);
    }

    /**
     * Group the blocks converted from a form's controls slot under one anchor
     * inside the form's block. A wrapper holding both slot and other content
     * (a section with the title, price and quantity) splits into one copy per
     * side, so the slot's blocks become one contiguous run. Leaves the blocks
     * unchanged, and the binding on the whole form, when the slot is not one
     * contiguous run.
     *
     * @param array<int,array<string,mixed>> $blocks
     * @param list<string> $paths Source node paths of the slot's elements.
     */
    private function anchorControlSlot(array &$blocks, string $formSelector, array $paths): bool
    {
        foreach ( $blocks as &$block ) {
            if ( ! is_array($block) ) continue;
            $id = $this->sourceId($block);
            if ( null !== $id && $formSelector === ($this->session->transformationProvenanceState()->source($id)['selector'] ?? null) ) {
                $pieces = $this->slotPieces(ArrayField::array($block, 'innerBlocks'), $paths);
                $in = array_keys(array_filter($pieces ?? array(), static fn (array $piece): bool => $piece['in']));
                if ( null === $pieces || array() === $in || count($in) === count($pieces) || count($in) !== end($in) - $in[0] + 1 ) return false;
                $group = $this->blocks->createBlock('core/group', array('layout' => array('type' => 'default')), array_column(array_slice($pieces, $in[0], count($in)), 'block'));
                $group['_source_anchor_selector'] = 'purchase-control-slot:' . $formSelector;
                $slot = array('slot' => $pieces[$in[0]]['slot'], 'end' => $pieces[end($in)]['end'], 'in' => true, 'block' => $group);
                $block = $this->withPieces($block, array_merge(array_slice($pieces, 0, $in[0]), array($slot), array_slice($pieces, end($in) + 1)));
                return true;
            }
            if ( is_array($block['innerBlocks'] ?? null) && $this->anchorControlSlot($block['innerBlocks'], $formSelector, $paths) ) return true;
        }
        unset($block);
        return false;
    }

    /**
     * Children as pieces wholly inside or outside the slot, each with its
     * original child slot. Null when a child's side cannot be told.
     *
     * @param array<int,mixed> $children
     * @param list<string> $paths
     * @return list<array{slot:int,end:int,in:bool,block:array<string,mixed>}>|null
     */
    private function slotPieces(array $children, array $paths): ?array
    {
        $pieces = array();
        foreach ( array_values($children) as $slot => $child ) {
            if ( ! is_array($child) ) return null;
            $side = $this->slotSide($child, $paths);
            if ( null === $side ) return null;
            if ( 'mixed' !== $side ) {
                $pieces[] = array('slot' => $slot, 'end' => $slot, 'in' => 'in' === $side, 'block' => $child);
                continue;
            }
            // A copied anchor would duplicate its HTML id.
            $inner = isset($child['attrs']['anchor']) ? null : $this->slotPieces(ArrayField::array($child, 'innerBlocks'), $paths);
            if ( null === $inner ) return null;
            $runs = array();
            foreach ( $inner as $piece ) {
                $last = array_key_last($runs);
                if ( null !== $last && $runs[$last][0]['in'] === $piece['in'] ) $runs[$last][] = $piece;
                else $runs[] = array($piece);
            }
            foreach ( $runs as $run ) {
                $pieces[] = array('slot' => $slot, 'end' => $slot, 'in' => $run[0]['in'], 'block' => $this->withPieces($child, $run));
            }
        }
        return $pieces;
    }

    /** @param array<string,mixed> $block @param list<string> $paths */
    private function slotSide(array $block, array $paths): ?string
    {
        $element = $this->sourceElement($block);
        if ( null === $element ) {
            $sides = array();
            foreach ( ArrayField::array($block, 'innerBlocks') as $child ) {
                $sides[] = is_array($child) ? $this->slotSide($child, $paths) : null;
            }
            $sides = array_values(array_unique($sides, SORT_REGULAR));
            if ( array() === $sides || in_array(null, $sides, true) ) return null;
            return 1 === count($sides) ? $sides[0] : 'mixed';
        }
        $path = $element->getNodePath();
        foreach ( $paths as $slotPath ) {
            if ( $path === $slotPath || str_starts_with($path, $slotPath . '/') ) return 'in';
        }
        foreach ( $paths as $slotPath ) {
            if ( str_starts_with($slotPath, $path . '/') ) return 'mixed';
        }
        return 'out';
    }

    /** @param array<string,mixed> $block */
    private function sourceElement(array $block): ?\DOMElement
    {
        $id = $this->sourceId($block);
        return null !== $id ? $this->session->transformationProvenanceState()->sourceElement($id) : null;
    }

    /** @param array<string,mixed> $block */
    private function sourceId(array $block): ?int
    {
        $ids = is_array($block['_source_provenance_ids'] ?? null) ? $block['_source_provenance_ids'] : array($block['_source_provenance_id'] ?? null);
        return is_int($ids[0] ?? null) ? $ids[0] : null;
    }

    /**
     * The block holding only `$pieces`, keeping its own opening and closing
     * markup and the literal markup between the original children it keeps.
     *
     * @param array<string,mixed> $block
     * @param list<array{slot:int,end:int,in:bool,block:array<string,mixed>}> $pieces
     * @return array<string,mixed>
     */
    private function withPieces(array $block, array $pieces): array
    {
        $gaps = array();
        $count = 0;
        foreach ( ArrayField::array($block, 'innerContent') as $part ) {
            if ( null === $part ) {
                ++$count;
                continue;
            }
            $gaps[$count] = ($gaps[$count] ?? '') . $part;
        }
        $content = array();
        if ( '' !== ($gaps[0] ?? '') ) $content[] = $gaps[0];
        $previous = null;
        foreach ( $pieces as $piece ) {
            for ( $slot = null === $previous ? $piece['slot'] + 1 : $previous + 1; $slot <= $piece['slot']; ++$slot ) {
                if ( '' !== ($gaps[$slot] ?? '') ) $content[] = $gaps[$slot];
            }
            $content[] = null;
            $previous = $piece['end'];
        }
        if ( $count > 0 && '' !== ($gaps[$count] ?? '') ) $content[] = $gaps[$count];
        $block['innerBlocks'] = array_column($pieces, 'block');
        $block['innerContent'] = $content;
        return $block;
    }

    /** @param array<int,array<string,mixed>> $fallbacks @param array<int,array<string,mixed>> $blocks */
    public function finalize(array &$fallbacks, array $blocks, string $markup): void
    {
        $provenanceIndexes = array(); $index = 0;
        $this->bindingProvenanceIndexes($blocks, $provenanceIndexes, $index);
        $anchorIndexes = $this->bindingAnchorSelectorIndexes($provenanceIndexes);
        $index = 0;
        $this->sourceAnchorSelectorIndexes($blocks, $anchorIndexes, $index);
        $ranges = $this->serializedBlockRanges($markup);
        $treeBlocks = array();
        $collect = static function (array $siblings) use (&$collect, &$treeBlocks): void {
            foreach ( $siblings as $block ) {
                if ( ! is_array($block) ) continue;
                if ( '' !== (string) ($block['blockName'] ?? '') ) $treeBlocks[] = $block;
                $collect(ArrayField::array($block, 'innerBlocks'));
            }
        };
        $collect($blocks);
        $finalize = function (array &$binding) use ($markup, $provenanceIndexes, $anchorIndexes, $ranges, $treeBlocks): void {
            $provenanceId = $binding['_binding_provenance_id'] ?? null;
            $blockIndex = is_int($provenanceId) ? ($provenanceIndexes[$provenanceId] ?? null) : null;
            $anchorSelector = $binding['_binding_anchor_selector'] ?? null;
            if ( ! is_int($blockIndex) && is_string($anchorSelector) ) $blockIndex = $anchorIndexes[$anchorSelector] ?? null;
            // Cart links address the control, not its layout-only buttons
            // wrapper, which shell extraction may merge or remove.
            if ( 'commerce_cart_link' === ($binding['role'] ?? null) && is_int($blockIndex) && isset($ranges[$blockIndex + 1]) && 'core/buttons' === ($treeBlocks[$blockIndex]['blockName'] ?? null) ) {
                ++$blockIndex;
            }
            $range = is_int($blockIndex) ? ($ranges[$blockIndex] ?? null) : null;
            if ( is_int($blockIndex) ) {
                $reason = count($treeBlocks) !== count($ranges) ? 'block_count_mismatch' : null;
                if ( null === $reason && is_array($range) && ! $this->rangeBelongsToBlock($binding, $treeBlocks[$blockIndex], substr($markup, $range['offset'], $range['length'])) ) {
                    $reason = 'anchor_identity_missing';
                }
                if ( null !== $reason ) {
                    $this->session->transformationEvidenceState()->recordConversionDiagnostic(array(
                        'code' => 'runtime_binding_declined',
                        'severity' => 'warning',
                        'message' => 'Declined an index-resolved binding whose serialized block identity could not be verified.',
                        'source' => self::class,
                        'context' => array('reason' => $reason, 'role' => $binding['role'] ?? '', 'block_index' => $blockIndex),
                    ));
                    $binding = array();
                    return;
                }
            }
            if (is_array($range)) {
                $search = substr($markup, $range['offset'], $range['length']);
                if (is_string($search) && '' !== $search) {
                    $binding['search_block_markup'] = $search;
                    $binding['occurrence'] = HtmlTagScanner::occurrenceAtOffset($markup, $search, $range['offset']);
                    $binding['position'] = array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => $blockIndex, 'offset' => $range['offset'], 'length' => $range['length']);
                } else {
                    $binding = array();
                }
            } else {
                if ( 'commerce_cart' === ($binding['role'] ?? null) ) {
                    $this->session->transformationEvidenceState()->recordConversionDiagnostic(array(
                        'code' => 'runtime_binding_declined',
                        'severity' => 'warning',
                        'message' => 'Declined a cart binding without an independently emitted cart block.',
                        'source' => self::class,
                        'context' => array('reason' => 'cart_anchor_unresolved', 'role' => 'commerce_cart'),
                    ));
                }
                $binding = array();
            }
            unset($binding['_binding_provenance_id'], $binding['_binding_anchor_selector'], $binding['_binding_control_run_selectors'], $binding['_binding_keeps_box'], $binding['_binding_purchase_box_selectors'], $binding['_binding_control_slot_paths']);
        };
        foreach ( $fallbacks as &$fallback ) {
            if (is_array($fallback['binding'] ?? null)) $finalize($fallback['binding']);
            if (is_array($fallback['listing'] ?? null)) {
                // A listing control a provider cannot locate is dropped; the
                // listing itself needs its region and at least one control.
                $finalize($fallback['listing']['binding']);
                $controls = array();
                foreach ($fallback['listing']['controls'] as $control) {
                    $finalize($control['binding']);

                    if (array() !== $control['binding']) $controls[] = $control;
                }
                $fallback['listing']['controls'] = $controls;
                if (array() === $fallback['listing']['binding'] || array() === $controls) unset($fallback['listing']);
            }
            if (is_array($fallback['products'] ?? null)) {
                $cardMarkups = array();
                foreach ($fallback['products'] as $product) {
                    $cardIndex = is_int($product['_card_provenance_id'] ?? null) ? ($provenanceIndexes[$product['_card_provenance_id']] ?? null) : null;
                    $cardRange = is_int($cardIndex) ? ($ranges[$cardIndex] ?? null) : null;
                    $cardMarkups[] = is_array($cardRange) ? substr($markup, $cardRange['offset'], $cardRange['length']) : '';
                }
                foreach ($fallback['products'] as &$product) {
                    if (is_array($product['binding'] ?? null)) {
                        // A `commerce_collection` anchor that fails to resolve
                        // here (its container has no emitted block a selector
                        // can identify) is declined rather than left dangling:
                        // `ArtifactCompiler` reports why via a diagnostic
                        // instead of silently omitting the whole grid's
                        // binding intent. See `_binding_anchor_selector` above
                        // for the only anchor shape that can hit this path.
                        $isCollectionAnchor = 'commerce_collection' === ($product['binding']['role'] ?? null) && is_string($product['binding']['_binding_anchor_selector'] ?? null);
                        $finalize($product['binding']);
                        if ( $isCollectionAnchor && array() === $product['binding'] ) {
                            unset($product['binding']);
                            $fallback['_collection_binding_declined'] = true;
                        }
                    }
                    unset($product['_card_provenance_id']);
                }
                unset($product);
                // The grid binding is only useful with an item template a
                // provider can repeat in its place, and vice versa.
                $template = is_array($fallback['binding'] ?? null) && array() !== $fallback['binding'] && ! in_array('', $cardMarkups, true)
                    ? $this->commerceReporter->itemTemplate($cardMarkups, $fallback['products'])
                    : array();
                if ( array() === $template ) {
                    unset($fallback['binding']);
                } else {
                    $fallback['item_template'] = $template['item_template'];
                    foreach ($template['items'] as $productIndex => $slotValues) {
                        $fallback['products'][$productIndex]['template_slots'] = $slotValues;
                    }
                }
            }
        }
        unset($fallback);
    }

    /** @param array<string,mixed> $binding @param array<string,mixed> $block */
    private function rangeBelongsToBlock(array $binding, array $block, string $search): bool
    {
        // Verify the tree block itself, not just its ordinal. This also covers
        // synthetic anchors (for example purchase-control runs) without IDs.
        $expected = (new Runtime())->serializeBlocks(DefaultCommentAttributes::strip(array($block)));
        if ( $expected !== $search ) return false;
        $id = $block['attrs']['anchor'] ?? '';
        $provenanceId = $binding['_binding_provenance_id'] ?? null;
        if ( is_int($provenanceId) ) {
            $element = $this->session->transformationProvenanceState()->sourceElement($provenanceId);
            if ( null !== $element && '' !== $element->getAttribute('id') ) $id = $element->getAttribute('id');
        }
        $selector = $binding['_binding_anchor_selector'] ?? '';
        if ( is_string($selector) && '' !== $selector ) {
            // Cart opener declarations must retain the actual control ID.
            // Other selector-only anchors may intentionally lower a source
            // control to a readable region (for example a listing facet).
            foreach ( $this->session->transformationProvenanceState()->sources() as $sourceId => $source ) {
                if ( $selector !== ($source['selector'] ?? null) ) continue;
                $element = $this->session->transformationProvenanceState()->sourceElement($sourceId);
                if ( 'commerce_cart_link' === ($binding['role'] ?? null) && null !== $element && '' !== $element->getAttribute('id') ) $id = $element->getAttribute('id');
                break;
            }
            if ( preg_match('/#([a-zA-Z0-9_-]+)$/', $selector, $match) ) $id = $match[1];
        }
        if ( ! is_string($id) || '' === $id ) return true;
        // Inspect tags only: an ID in comment attributes or a neighbouring
        // block's metadata is not an HTML anchor identity.
        $document = HtmlSerialization::parseDocument($search);
        foreach ( $document->getElementsByTagName('*') as $element ) {
            $actualId = $element->getAttribute('id');
            if ( $actualId === $id ) return true;
            // Shared source IDs are renamed on non-default document copies.
            $prefix = $id . CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX;
            if ( str_starts_with($actualId, $prefix) ) {
                $variant = substr($actualId, strlen($prefix));
                $suffix = DocumentVariantIds::suffixForClass('site-document-variant-' . $variant);
                if ( null !== $suffix && '' !== $suffix && $actualId === $id . $suffix ) return true;
            }
        }
        return false;
    }

    /** @param array<int,array<string,mixed>> $blocks @param array<int,int|null> $provenanceIndexes */
    private function bindingProvenanceIndexes(array $blocks, array &$provenanceIndexes, int &$index): void
    {
        foreach ( $blocks as $block ) {
            if ( ! is_array($block) ) continue;
            if ( '' === (string) ($block['blockName'] ?? '') ) {
                $this->bindingProvenanceIndexes(ArrayField::array($block, 'innerBlocks'), $provenanceIndexes, $index);
                continue;
            }
            $provenanceIds = is_array($block['_source_provenance_ids'] ?? null)
                ? $block['_source_provenance_ids']
                : array($block['_source_provenance_id'] ?? null);
            foreach (array_unique(array_filter($provenanceIds, 'is_int')) as $provenanceId) {
                if (!array_key_exists($provenanceId, $provenanceIndexes)) {
                    $provenanceIndexes[$provenanceId] = $index;
                } elseif ($index !== $provenanceIndexes[$provenanceId]) {
                    $provenanceIndexes[$provenanceId] = null;
                }
            }
            ++$index;
            $this->bindingProvenanceIndexes(ArrayField::array($block, 'innerBlocks'), $provenanceIndexes, $index);
        }
    }

    /**
     * Block indexes of the direct children of the block at an index.
     *
     * @param array<int,array<string,mixed>> $blocks
     * @return list<int>
     */
    private function childIndexesAt(array $blocks, int $target): array
    {
        $index = 0;
        $found = array();
        $walk = static function (array $siblings, bool $inside) use (&$walk, &$index, &$found, $target): void {
            foreach ( $siblings as $block ) {
                if ( ! is_array($block) ) continue;
                $own = '' !== (string) ($block['blockName'] ?? '') ? $index++ : null;
                if ( $inside && null !== $own ) $found[] = $own;
                $walk(ArrayField::array($block, 'innerBlocks'), null !== $own && $target === $own);
            }
        };
        $walk($blocks, false);
        return $found;
    }

    /**
     * The name of the block at a pre-order index, counting named blocks only.
     *
     * @param array<int,array<string,mixed>> $blocks
     */
    private function blockNameAt(array $blocks, int $target): ?string
    {
        $index = 0;
        $find = static function (array $siblings) use (&$find, &$index, $target): ?string {
            foreach ( $siblings as $block ) {
                if ( ! is_array($block) ) continue;
                $name = (string) ($block['blockName'] ?? '');
                if ( '' !== $name && $target === $index++ ) return $name;
                $found = $find(ArrayField::array($block, 'innerBlocks'));
                if ( null !== $found ) return $found;
            }
            return null;
        };
        return $find($blocks);
    }

    /**
     * Maps a source selector onto the outermost emitted block converted from
     * that element. `$provenanceIndexes` is populated in document pre-order, so
     * the first entry for a selector is the block that owns the whole converted
     * subtree. A selector whose outermost block is itself ambiguous stays
     * unresolved rather than anchoring on an arbitrary sibling.
     *
     * @param array<int,int|null> $provenanceIndexes
     * @return array<string,int|null>
     */
    private function bindingAnchorSelectorIndexes(array $provenanceIndexes): array
    {
        $anchorIndexes = array();
        foreach ( $provenanceIndexes as $provenanceId => $blockIndex ) {
            $selector = $this->session->transformationProvenanceState()->source($provenanceId)['selector'] ?? null;
            if ( ! is_string($selector) || '' === $selector || array_key_exists($selector, $anchorIndexes) ) continue;
            $anchorIndexes[$selector] = $blockIndex;
        }
        return $anchorIndexes;
    }

    /**
     * Adds anchor-only block identities (`_source_anchor_selector`) for
     * selectors no provenance source already claims.
     *
     * @param array<int,array<string,mixed>> $blocks
     * @param array<string,int|null> $anchorIndexes
     */
    private function sourceAnchorSelectorIndexes(array $blocks, array &$anchorIndexes, int &$index): void
    {
        foreach ( $blocks as $block ) {
            if ( ! is_array($block) ) continue;
            if ( '' === (string) ($block['blockName'] ?? '') ) {
                $this->sourceAnchorSelectorIndexes(ArrayField::array($block, 'innerBlocks'), $anchorIndexes, $index);
                continue;
            }
            $selector = $block['_source_anchor_selector'] ?? null;
            if ( is_string($selector) && '' !== $selector && ! array_key_exists($selector, $anchorIndexes) ) $anchorIndexes[$selector] = $index;
            ++$index;
            $this->sourceAnchorSelectorIndexes(ArrayField::array($block, 'innerBlocks'), $anchorIndexes, $index);
        }
    }

    /** @return array<int,array{offset:int,length:int}> */
    private function serializedBlockRanges(string $markup): array
    {
        $ranges = array(); $stack = array();
        if (!preg_match_all('/<!--\s*(\/?)wp:.*?-->/s', $markup, $matches, PREG_OFFSET_CAPTURE)) return $ranges;
        foreach ($matches[0] as $match) {
            $token = $match[0]; $offset = $match[1];
            if (str_starts_with($token, '<!-- /wp:')) {
                $open = array_pop($stack);
                if (is_array($open)) $ranges[$open['index']]['length'] = $offset + strlen($token) - $open['offset'];
            } elseif (str_ends_with(rtrim($token), '/-->')) {
                $ranges[] = array('offset' => $offset, 'length' => strlen($token));
            } else {
                $index = count($ranges); $ranges[] = array('offset' => $offset, 'length' => 0); $stack[] = array('index' => $index, 'offset' => $offset);
            }
        }
        return array_values(array_filter($ranges, static fn(array $range): bool => 0 < $range['length']));
    }

}
