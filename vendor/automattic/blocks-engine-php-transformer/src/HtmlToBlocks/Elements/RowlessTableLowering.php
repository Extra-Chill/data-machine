<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\SourceBlockCreator;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\EmptyElementFootprint;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Lowers a table without rows. `core/table` saves nothing for one, not even its
 * caption, so any stored `core/table` markup for it is invalid in the editor.
 *
 * - A table that a script or link can name stays the source `<table>`.
 * - A caption keeps its text in the group a layout table lowers to.
 * - A box that takes space becomes an empty group.
 * - Anything else renders nothing and gets no block.
 */
final class RowlessTableLowering
{
    /**
     * Gives the empty group a table's box model through support CSS. An empty
     * table with collapsed borders paints no border and no padding; a block
     * box with the same author classes would.
     */
    public const EMPTY_TABLE_BOX_CLASS = 'blocks-engine-empty-table-box';

    public function __construct(
        private readonly SourceBlockCreator $blocks,
        private readonly HtmlTransformerSession $session,
        private readonly StyleResolver $styleResolver,
        private readonly EmptyElementFootprint $footprint,
        private readonly RuntimeIslandAnalyzer $runtimeIslands,
        private readonly LayoutTableLowering $layoutTables
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $fallbacks
     * @return array<string, mixed>|null Null when the table renders nothing.
     */
    public function block(DOMElement $table, array &$fallbacks): ?array
    {
        if ( $this->runtimeIslands->shouldPreserveRowlessTable($table) ) {
            return $this->blocks->htmlPreservationBlock($table);
        }
        if ( '' !== SourceDom::renderedTextContent($table) || SourceDom::firstChildElement($table, 'caption') instanceof DOMElement ) {
            return $this->layoutTables->mediaLayoutTableColumnsBlock($table, $fallbacks);
        }

        return $this->footprint->rowlessTableOccupiesSpace($table) ? $this->emptyTableBox($table) : null;
    }

    /** @return array<string, mixed> */
    private function emptyTableBox(DOMElement $table): array
    {
        $attrs = $this->styleResolver->presentationAttributes($table);
        $attrs['className'] = SourceDom::mergeClassNames(
            (string) ($attrs['className'] ?? ''),
            HtmlTransformer::EMPTY_VISUAL_GROUP_CLASS . ' ' . self::EMPTY_TABLE_BOX_CLASS
        );
        $this->session->runtimeBehaviorState()->markEmptyVisualGroupGenerated();

        $block = $this->blocks->createBlock('core/group', $attrs, array(), $table);
        $block['_editability_visual_owned'] = true;

        return $block;
    }
}
