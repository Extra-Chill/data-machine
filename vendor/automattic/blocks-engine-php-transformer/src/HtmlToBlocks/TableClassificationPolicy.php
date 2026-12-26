<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssValueInspector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RichTextRoundTrip;
use DOMElement;

final class TableClassificationPolicy
{
    public const DATA = 'data';
    public const PARAMETER = 'parameter';
    public const LAYOUT_SIMPLE = 'layout_simple';
    public const COMPLEX_NESTED = 'complex_nested';

    /**
     * @return array{classification: string, representable: bool, signals: array<string, mixed>}
     */
    public function classify(DOMElement $element): array
    {
        if ( 'table' !== strtolower($element->tagName) ) {
            return array(
                'classification' => self::LAYOUT_SIMPLE,
                'representable'  => false,
                'signals'        => array(),
            );
        }

        $signals = $this->tableSignals($element);
        if ( true === $signals['has_descendant_table'] ) {
            return array(
                'classification' => self::COMPLEX_NESTED,
                'representable'  => false,
                'signals'        => $signals,
            );
        }

        return array(
            'classification' => true === $signals['data_signals'] ? self::DATA : self::LAYOUT_SIMPLE,
            'representable'  => true,
            'signals'        => $signals,
        );
    }

    /**
     * core/table saves each cell as RichText. A cell holding markup RichText
     * drops, such as a bare `<hr>`, saves differently from what was stored, so
     * the editor flags the table invalid (a spanned cell has no deprecated save
     * to fall back on). Layout lowerings own their cells' blocks and need not ask.
     */
    public function cellsRoundTripRichText(DOMElement $table): bool
    {
        foreach ( $this->rowsForTable($table) as $row ) {
            foreach ( $this->cellsForRow($row) as $cell ) {
                if ( ! RichTextRoundTrip::keepsContent(SourceDom::canonicalizedSerializationClone($cell)) ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Nested layout tables lower to columns. Descendant tables must each be a
     * single headerless layout row. The outer table may stack several such
     * rows so long as it has no data-table signals.
     * Nested data tables stay outside this conversion.
     */
    public function isNestedLayoutTable(DOMElement $table): bool
    {
        if ( 'table' !== strtolower($table->tagName) || ! $this->hasDescendantTable($table) ) {
            return false;
        }

        $signals = $this->tableSignals($table);
        if ( true === $signals['data_signals'] ) {
            return false;
        }

        foreach ( $table->getElementsByTagName('table') as $descendant ) {
            if ( ! $descendant instanceof DOMElement || $descendant->isSameNode($table) ) {
                continue;
            }
            if ( true === $this->tableSignals($descendant)['data_signals'] ) {
                return false;
            }
        }

        return true;
    }

    public function isNestedLayoutTableMember(DOMElement $table): bool
    {
        for ( $ancestor = $table; $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            if ( 'table' === strtolower($ancestor->tagName) && $this->isNestedLayoutTable($ancestor) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A legacy page shell: a headerless table whose every row holds exactly
     * one cell and that authors a box for it - a `width` on the table or a
     * cell, `align="center"`, or an enclosing `<center>`. Its rows are stacked
     * page regions, not tabular data. A one-column table without that box
     * geometry keeps data-table classification.
     */
    public function isSingleColumnLayoutTable(DOMElement $table): bool
    {
        $signals = $this->tableSignals($table);
        if ( 'table' !== strtolower($table->tagName)
            || true === $signals['has_descendant_table']
            || true === $signals['data_signals']
            || true === $signals['has_colspan']
            || true === $signals['has_rowspan']
            || 0 === $signals['row_count'] ) {
            return false;
        }

        if ( array() !== array_diff($signals['column_counts'], array( 1 )) || $this->paintsBackgroundHint($table) ) {
            return false;
        }

        return $this->authorsLayoutBox($table);
    }

    /**
     * A full-width constrained Group cannot paint a box at the table's width,
     * so a table that paints a `bgcolor` keeps core/table, which carries it.
     */
    private function paintsBackgroundHint(DOMElement $table): bool
    {
        if ( $table->hasAttribute('bgcolor') ) {
            return true;
        }
        foreach ( $this->rowsForTable($table) as $row ) {
            if ( $row->hasAttribute('bgcolor') ) {
                return true;
            }
            foreach ( $this->cellsForRow($row) as $cell ) {
                if ( $cell->hasAttribute('bgcolor') ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The edge a table box aligns to: its own `align`, else the nearest
     * `<center>` or `<div align>` around it. Null is the default left edge.
     */
    public static function boxAlignment(DOMElement $table): ?string
    {
        $align = strtolower(trim($table->getAttribute('align')));
        for ( $ancestor = $table->parentNode; '' === $align && $ancestor instanceof DOMElement; $ancestor = $ancestor->parentNode ) {
            $tag = strtolower($ancestor->tagName);
            if ( in_array($tag, array( 'td', 'th' ), true) ) {
                break;
            }
            $align = 'center' === $tag ? 'center' : ( 'div' === $tag ? strtolower(trim($ancestor->getAttribute('align'))) : '' );
        }

        return in_array($align, array( 'center', 'right' ), true) ? $align : null;
    }

    private function authorsLayoutBox(DOMElement $table): bool
    {
        if ( $table->hasAttribute('width') || null !== self::boxAlignment($table) ) {
            return true;
        }
        foreach ( $this->rowsForTable($table) as $row ) {
            foreach ( $this->cellsForRow($row) as $cell ) {
                if ( $cell->hasAttribute('width') ) {
                    return true;
                }
            }
        }

        return false;
    }

    public function lowersToColumns(DOMElement $table): bool
    {
        return $this->isNestedLayoutTableMember($table)
            || $this->isMediaLayoutTable($table)
            || $this->isStructuredLayoutTable($table)
            || $this->isMetadataLayoutTable($table)
            || $this->isPercentLayoutTable($table);
    }

    /**
     * A headerless table whose cells hold block structure - a list, a form, a
     * nav, a heading, a quotation - is page chrome laid out in a grid. A
     * core/table cell is rich text: it keeps that markup only as an opaque
     * string and drops the cell's own id and class, so every source rule keyed
     * on the cell (`#menu-cell ul li a`) stops matching. Columns keep each cell
     * as a block that owns its identity and converts its content natively.
     */
    public function isStructuredLayoutTable(DOMElement $table): bool
    {
        if ( ! $this->isMultiCellLayoutTable($table) ) {
            return false;
        }

        foreach ( self::STRUCTURED_CELL_CONTENT as $tagName ) {
            foreach ( $table->getElementsByTagName($tagName) as $content ) {
                if ( $content instanceof DOMElement && SourceDom::belongsToTable($content, $table) ) {
                    return true;
                }
            }
        }

        return false;
    }

    private const STRUCTURED_CELL_CONTENT = array( 'ul', 'ol', 'dl', 'form', 'nav', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote' );

    /**
     * Representable, headerless, and at least two cells in every row: the
     * shape a grid of side-by-side regions has.
     */
    private function isMultiCellLayoutTable(DOMElement $table): bool
    {
        $classification = $this->classify($table);
        if ( self::LAYOUT_SIMPLE !== $classification['classification']
            || false === $classification['representable']
            || empty($classification['signals']['row_count'])
        ) {
            return false;
        }

        foreach ( $classification['signals']['column_counts'] as $columnCount ) {
            if ( $columnCount < 2 ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Legacy tables used for media composition have no tabular semantics, no
     * spanning, and at least one image-bearing cell. Those can become Columns
     * without changing the meaning of genuine data tables.
     */
    public function isMediaLayoutTable(DOMElement $table): bool
    {
        if ( ! $this->isMultiCellLayoutTable($table) ) {
            return false;
        }

        foreach ($table->getElementsByTagName('img') as $image) {
            if ($image instanceof DOMElement && SourceDom::belongsToTable($image, $table)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A table used to caption a thing rather than to tabulate data.
     *
     * Builders emit these around a file or a media item: one row states the
     * visible label across the whole width, and any remaining rows are
     * label/value metadata the source keeps hidden. Nothing here is tabular -
     * there is no header, no caption, and no cell that shares a row with
     * another visible cell - so a full-width cell is a row rather than a merge
     * that only a spanning grid could express.
     *
     * The grid width is the widest row counted the way HTML counts it, by
     * `colspan`, not by cells. A page header laid out as a table has one
     * `colspan="4"` cell per row and no row with two cells; the colspan is the
     * only thing that made it a spanning table. A one-column table without
     * any colspan has a grid width of one and stays with data-table
     * classification.
     */
    public function isMetadataLayoutTable(DOMElement $table): bool
    {
        if ( 'table' !== strtolower($table->tagName) || $this->hasDescendantTable($table) ) {
            return false;
        }

        $signals = $this->tableSignals($table);
        if ( true === $signals['data_signals'] || true === $signals['has_rowspan'] ) {
            return false;
        }

        $columns = 0;
        foreach ( $this->rowsForTable($table) as $row ) {
            $columns = max($columns, $this->rowGridWidth($row));
        }
        if ( 2 > $columns ) {
            return false;
        }

        $visibleFullWidthRows = 0;
        foreach ( $this->rowsForTable($table) as $row ) {
            $cells = $this->cellsForRow($row);
            if ( array() === $cells ) {
                continue;
            }
            if ( $this->isHiddenRow($row) ) {
                continue;
            }
            if ( 1 !== count($cells) || $columns !== (int) ($cells[0]->getAttribute('colspan') ?: 1) ) {
                return false;
            }
            ++$visibleFullWidthRows;
        }

        return 0 < $visibleFullWidthRows;
    }

    private function isHiddenRow(DOMElement $row): bool
    {
        return 'none' === CssValueInspector::declared(SourceDeclarations::inline($row), 'display');
    }

    /**
     * A single headerless row whose cells all declare percentage widths is a
     * layout grid, not a data table.
     */
    public function isPercentLayoutTable(DOMElement $table): bool
    {
        $className = strtolower($table->getAttribute('class'));
        if ( 'table' !== strtolower($table->tagName)
            || $this->hasDescendantTable($table)
            || ! $this->isSingleRowLayoutTable($table)
            || 1 !== preg_match('/(?:^|[\s_-])(?:multi)?col(?:umns?|s)?(?:[\s_-]|$)|multicol/', $className)
        ) {
            return false;
        }

        $rows = $this->rowsForTable($table);
        $cells = $this->cellsForRow($rows[0]);
        if ( count($cells) < 2 ) {
            return false;
        }

        foreach ( $cells as $cell ) {
            if ( 1 !== preg_match('/^\d+(?:\.\d+)?%$/D', CssValueInspector::declared(SourceDeclarations::inline($cell), 'width')) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function tableSignals(DOMElement $table): array
    {
        $rows = $this->rowsForTable($table);
        $columnCounts = array();
        $hasColspan = false;
        $hasRowspan = false;
        $hasHeaderCell = false;

        foreach ( $rows as $row ) {
            $columnCount = 0;
            foreach ( $this->cellsForRow($row) as $cell ) {
                ++$columnCount;
                $tagName = strtolower($cell->tagName);
                $hasHeaderCell = $hasHeaderCell || 'th' === $tagName;
                $hasColspan = $hasColspan || $cell->hasAttribute('colspan');
                $hasRowspan = $hasRowspan || $cell->hasAttribute('rowspan');
            }
            $columnCounts[] = $columnCount;
        }

        $nonEmptyColumnCounts = array_values(array_filter($columnCounts, static fn (int $count): bool => $count > 0));
        $rectangular = array() !== $nonEmptyColumnCounts && 1 === count(array_unique($nonEmptyColumnCounts));
        $hasCaption = null !== $this->firstDirectChild($table, 'caption');
        $hasSection = null !== $this->firstDirectChild($table, 'thead') || null !== $this->firstDirectChild($table, 'tfoot');

        return array(
            'has_descendant_table' => $this->hasDescendantTable($table),
            'has_colspan'          => $hasColspan,
            'has_rowspan'          => $hasRowspan,
            'row_count'            => count($rows),
            'column_counts'        => $columnCounts,
            'rectangular'          => $rectangular,
            'data_signals'         => $hasHeaderCell || $hasCaption || $hasSection
                || in_array(strtolower($table->getAttribute('role')), array('table', 'grid', 'treegrid'), true)
                || $table->hasAttribute('summary') || $table->hasAttribute('aria-label') || $table->hasAttribute('aria-labelledby'),
        );
    }

    private function isSingleRowLayoutTable(DOMElement $table): bool
    {
        $signals = $this->tableSignals($table);
        if ( 1 !== $signals['row_count']
            || true === $signals['data_signals']
            || true === $signals['has_colspan']
            || true === $signals['has_rowspan']
            || false === $signals['rectangular']
        ) {
            return false;
        }

        foreach ( $this->rowsForTable($table) as $row ) {
            foreach ( $this->cellsForRow($row) as $cell ) {
                if ( 'th' === strtolower($cell->tagName) ) {
                    return false;
                }
            }
        }

        foreach ( $table->getElementsByTagName('table') as $descendant ) {
            if ( $descendant instanceof DOMElement && ! $descendant->isSameNode($table) && ! $this->isSingleRowLayoutTable($descendant) ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<int, DOMElement>
     */
    private function rowsForTable(DOMElement $table): array
    {
        $rows = array();
        foreach ( $table->getElementsByTagName('tr') as $row ) {
            if ( $row instanceof DOMElement && SourceDom::belongsToTable($row, $table) ) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return array<int, DOMElement>
     */
    private function cellsForRow(DOMElement $row): array
    {
        $cells = array();
        foreach ( $row->childNodes as $cell ) {
            if ( $cell instanceof DOMElement && in_array(strtolower($cell->tagName), array( 'td', 'th' ), true) ) {
                $cells[] = $cell;
            }
        }

        return $cells;
    }

    /**
     * The number of grid columns one row occupies: the sum of its cells'
     * `colspan` values, each at least one.
     */
    private function rowGridWidth(DOMElement $row): int
    {
        $width = 0;
        foreach ( $this->cellsForRow($row) as $cell ) {
            $width += max(1, (int) $cell->getAttribute('colspan'));
        }

        return $width;
    }

    private function hasDescendantTable(DOMElement $table): bool
    {
        foreach ( $table->getElementsByTagName('table') as $descendant ) {
            if ( $descendant instanceof DOMElement && ! $descendant->isSameNode($table) ) {
                return true;
            }
        }

        return false;
    }

    private function firstDirectChild(DOMElement $element, string $tagName): ?DOMElement
    {
        foreach ( $element->childNodes as $child ) {
            if ( $child instanceof DOMElement && $tagName === strtolower($child->tagName) ) {
                return $child;
            }
        }

        return null;
    }
}
