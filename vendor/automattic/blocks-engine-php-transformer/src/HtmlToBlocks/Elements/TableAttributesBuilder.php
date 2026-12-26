<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\Css\CssColor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\LayoutGeometryState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\SourceStyleResolutionState;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\NavigationToggleSuppressor;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\SourceDom;
use DOMElement;

/**
 * Builds the `core/table` attributes for a source table.
 *
 * Reads the header, body and footer rows into table cells, keeps the fixed
 * layout flag, and registers the presentation and cell geometry rules that
 * core's table styles would otherwise override.
 * {@see TableElementConverter} decides whether a table becomes `core/table`.
 */
final class TableAttributesBuilder
{
    public function __construct(
        private readonly StyleResolver $styleResolver,
        private readonly NavigationToggleSuppressor $navigationToggleSuppressor,
        private readonly HtmlTransformerSession $session,
        private readonly ?\Closure $ownedTextColorMarkup = null
    ) {
    }

    /** Source markup changed after selector analysis, so cached inputs are stale. */
    private function onSourceMarkupMutated(): void
    {
        $this->sourceStyles()->invalidateSelectorMatches();
        $this->navigationToggleSuppressor->forgetCoreNavigationRecognitions();
    }

    /**
     * @return array<string, mixed>
     */
    public function tableAttributes(DOMElement $table): array
    {
        $native = self::isNativeSavedTable($table);
        $attrs = array(
            'hasFixedLayout' => $native
                ? in_array('has-fixed-layout', self::classTokens($table), true)
                : 'fixed' === strtolower(trim((string) ($this->styleResolver->structuralPresentationDeclarations($table)['table-layout'] ?? ''))),
        );
        // core/table's own saved markup already looks the way core styles it, so
        // only captured tables are normalized away from core's table defaults.
        if ( ! $native ) {
            $this->registerTablePresentationNormalization($table);
        }
        $this->registerTablePresentationalHints($table);
        $this->registerTableCellGeometry($table);
        foreach ( array( 'thead' => 'head', 'tbody' => 'body', 'tfoot' => 'foot' ) as $sectionTag => $attrName ) {
            $rows = array();
            foreach ( $table->getElementsByTagName($sectionTag) as $section ) {
                if ( ! SourceDom::belongsToTable($section, $table) ) {
                    continue;
                }
                foreach ( $section->getElementsByTagName('tr') as $row ) {
                    if ( ! SourceDom::belongsToTable($row, $table) ) {
                        continue;
                    }
                    $rows[] = array( 'cells' => $this->tableCells($row) );
                }
            }
            if ( array() !== $rows ) {
                $attrs[$attrName] = $rows;
            }
        }

        if ( empty($attrs['body']) ) {
            $rows = array();
            foreach ( $table->getElementsByTagName('tr') as $row ) {
                if ( ! SourceDom::belongsToTable($row, $table) ) {
                    continue;
                }
                if ( in_array(SourceDom::closestTagName($row), array( 'thead', 'tfoot' ), true) ) {
                    continue;
                }
                $rows[] = array( 'cells' => $this->tableCells($row) );
            }
            if ( array() !== $rows ) {
                $attrs['body'] = $rows;
            }
        }

        $caption = SourceDom::firstChildElement($table, 'caption');
        if ( $caption instanceof DOMElement ) {
            $attrs['caption'] = SourceDom::innerHtml($caption);
            // core/table saves only the caption's RichText, not its source
            // element attributes. Keep visually hidden text inside that editable
            // value rather than adding unsupported attributes to figcaption.
            if ( 1 === preg_match('/(?:^|\s)(?:sr-only|screen-reader-only|screen-reader-text|visually-hidden)(?:\s|$)/i', $caption->getAttribute('class')) ) {
                $attrs['caption'] = '<span class="screen-reader-text">' . $attrs['caption'] . '</span>';
            }
        }

        return $attrs;
    }

    /**
     * A table inside the figure core/table saves that the engine did not
     * produce: WordPress's own markup. Engine output carries its table marker
     * and keeps the normalization that marker scopes.
     */
    public static function isNativeSavedTable(DOMElement $table): bool
    {
        $figure = $table->parentNode;
        if ( ! $figure instanceof DOMElement
            || 'figure' !== strtolower($figure->tagName)
            || ! in_array('wp-block-table', self::classTokens($figure), true)
        ) {
            return false;
        }
        foreach ( array_merge(self::classTokens($figure), self::classTokens($table)) as $class ) {
            if ( str_starts_with($class, 'blocks-engine-table-') ) {
                return false;
            }
        }
        return true;
    }

    /** @return list<string> */
    private static function classTokens(DOMElement $element): array
    {
        return array_values(array_filter(SourceDom::tokens($element->getAttribute('class')), static fn (string $class): bool => '' !== $class));
    }

    private function registerTablePresentationNormalization(DOMElement $table): void
    {
        $path = SourceDom::sourceElementIdentity($table);
        $marker = $this->authorSelectorProjections()->ensureTableMarker($path, $table);
        $tableDeclarations = $this->styleResolver->structuralPresentationDeclarations($table);
        // A single marker class ties core's .wp-block-table margin while later
        // source classes promoted onto the figure retain their authored margins.
        $rules = array( '.' . $marker . '{margin:0}' );
        $tablePresentation = array();
        foreach ( array( 'border-collapse', 'border-spacing', 'width' ) as $property ) {
            $value = trim((string) ($tableDeclarations[$property] ?? ''));
            if ( '' !== $value ) {
                $tablePresentation[] = $property . ':' . $value;
            }
        }
        // Core's unlayered `.wp-block-table table{width:100%}` beats the layered
        // `width` hint. Unless author CSS sets the width, roll core back to the
        // layers so the hint sizes the table as in source.
        if ( null !== self::widthHint($table) && array() === $this->styleResolver->authorDeclaredPropertyValues($table, array( 'width', 'inline-size' )) ) {
            $tablePresentation[] = 'width:revert-layer';
        }
        if ( array() !== $tablePresentation ) {
            $rules[] = '.' . $marker . '>table{' . implode(';', $tablePresentation) . '}';
        }

        $align = strtolower(trim($table->getAttribute('align')));
        if ( in_array($align, array( 'left', 'right' ), true)
            && array() === $this->styleResolver->authorDeclaredPropertyValues($table, array( 'float' ))
            && ! isset(SourceDeclarations::inline($table)['float'])
        ) {
            // Float the figure, not its inner table: following source content
            // must flow beside the entire block, outside core's overflow box.
            $float = $align;
            $rules[] = '.' . $marker . '{float:' . $float . '}';
            if ( in_array(strtolower($float), array( 'left', 'right' ), true) ) {
                // Percentage widths must resolve against the original containing
                // block, not the new shrink-to-fit figure introduced by core.
                $width = trim((string) ($tableDeclarations['width'] ?? self::widthHint($table) ?? ''));
                if ( '' !== $width ) {
                    $rules[] = '.' . $marker . '{width:' . $width . '}';
                    $rules[] = '.' . $marker . '>table{width:100%}';
                }
            }
        }

        $cellpadding = trim($table->getAttribute('cellpadding'));
        if ( 1 === preg_match('/^\d+(?:\.\d+)?$/', $cellpadding) ) {
            // Projected author cell selectors (and inline geometry below)
            // override this table-wide fallback, which beats core's default.
            $rules[] = '.' . $marker . '>table th,.' . $marker . '>table td{padding:' . $cellpadding . 'px}';
        }

        // Core supplies borders on every cell. Clear them before projected author
        // CSS restores only the source-declared cell sides.
        $rules[] = '.' . $marker . '>table th,.' . $marker . '>table td{border:0}';

        // Core's cell padding and border are unlayered, so they beat author
        // cell rules inside an `@layer` (Tailwind utilities) whatever their
        // specificity. When every author rule setting a property family on
        // these cells is layered, `revert-layer` drops the unlayered values
        // (core's and the reset above) and lets the author's layered cascade
        // decide, layer order and media queries included. A family an
        // unlayered author rule also sets keeps the existing behavior.
        $layering = array();
        foreach ( $table->getElementsByTagName('*') as $cell ) {
            if ( ! $cell instanceof DOMElement || ! in_array(strtolower($cell->tagName), array( 'td', 'th' ), true) || ! SourceDom::belongsToTable($cell, $table) ) {
                continue;
            }
            foreach ( $this->styleResolver->tableCellBoxLayering($cell) as $family => $layered ) {
                $layering[ $family ] = ( $layering[ $family ] ?? true ) && $layered;
            }
        }
        $reverted = array_keys(array_filter($layering));
        sort($reverted);
        if ( array() !== $reverted ) {
            $rules[] = '.' . $marker . '>table th,.' . $marker . '>table td{' . implode(';', array_map(static fn (string $family): string => $family . ':revert-layer', $reverted)) . '}';
        }

        $head = SourceDom::firstChildElement($table, 'thead');
        if ( $head instanceof DOMElement ) {
            $headDeclarations = $this->styleResolver->structuralPresentationDeclarations($head);
            if ( ! isset($headDeclarations['border']) && ! isset($headDeclarations['border-bottom']) && ! isset($headDeclarations['border-bottom-width']) ) {
                // core/table adds a 3px header separator that did not exist in source.
                $rules[] = '.' . $marker . '>table>thead{border-bottom:0}';
            }
        }

        // core/table saves its figcaption after the table, so it renders below.
        // A source caption on the top side keeps that markup and reorders the
        // figure's children for this block only.
        if ( $this->captionRendersAtTop($table) ) {
            $rules[] = '.' . $marker . '{display:flex;flex-direction:column}';
            $rules[] = '.' . $marker . '>figcaption{order:-1}';
        }

        $this->layoutGeometry()->registerRule($marker, implode("\n", $rules));
    }

    /**
     * Whether the table's visible caption renders above it. `caption-side`
     * inherits and defaults to `top`, so the nearest declared value from the
     * caption outward decides.
     */
    private function captionRendersAtTop(DOMElement $table): bool
    {
        $caption = SourceDom::firstChildElement($table, 'caption');
        if ( ! $caption instanceof DOMElement
            || '' === trim($caption->textContent)
            || 1 === preg_match('/(?:^|\s)(?:sr-only|screen-reader-only|screen-reader-text|visually-hidden)(?:\s|$)/i', $caption->getAttribute('class'))
        ) {
            return false;
        }
        for ( $node = $caption; $node instanceof DOMElement; $node = $node->parentNode ) {
            $side = strtolower(trim((string) ($this->styleResolver->structuralPresentationDeclarations($node)['caption-side'] ?? '')));
            $side = trim((string) preg_replace('/\s*!important$/', '', $side));
            if ( '' === $side || 'inherit' === $side || 'unset' === $side ) {
                continue;
            }
            return ! in_array($side, array( 'bottom', 'block-end' ), true);
        }
        return true;
    }

    /** `width`, `height` and `bgcolor` are hints, not inline styles: keep the entire selector at zero specificity. */
    private function registerTablePresentationalHints(DOMElement $table): void
    {
        $rules = array();
        $width = self::widthHint($table);
        if ( null !== $width ) {
            $rules['table'][] = 'width:' . $width;
        }
        $height = self::lengthHint($table, 'height');
        if ( null !== $height ) {
            $rules['table'][] = 'height:' . $height;
        }
        $background = self::backgroundHint($table);
        if ( null !== $background ) {
            $rules['table'][] = $background;
        }

        // core/table has no colgroup save shape. Project column hints onto
        // unmerged cells instead, accounting for spans in the source grid.
        $columns = array();
        foreach ( $table->getElementsByTagName('col') as $col ) {
            if ( ! SourceDom::belongsToTable($col, $table) ) {
                continue;
            }
            $span = max(1, min(1000, (int) $col->getAttribute('span')));
            for ( $i = 0; $i < $span; ++$i ) {
                $columns[] = self::widthHint($col);
            }
        }
        $sectionRows = array( 'thead' => 0, 'tbody' => 0, 'tfoot' => 0 );
        $occupied = array();
        foreach ( $table->getElementsByTagName('tr') as $row ) {
            if ( ! $row instanceof DOMElement || ! SourceDom::belongsToTable($row, $table) ) {
                continue;
            }
            $section = SourceDom::closestTagName($row);
            $section = isset($sectionRows[$section]) ? $section : 'tbody';
            $rowIndex = ++$sectionRows[$section];
            $rowSelector = 'table>' . $section . '>tr:nth-child(' . $rowIndex . ')';
            $rowHeight = self::lengthHint($row, 'height');
            if ( null !== $rowHeight ) {
                $rules[$rowSelector][] = 'height:' . $rowHeight;
            }
            $rowBackground = self::backgroundHint($row);
            if ( null !== $rowBackground ) {
                $rules[$rowSelector][] = $rowBackground;
            }
            $column = 0;
            $cellIndex = 0;
            foreach ( $row->childNodes as $cell ) {
                if ( ! $cell instanceof DOMElement || ! in_array(strtolower($cell->tagName), array( 'td', 'th' ), true) ) {
                    continue;
                }
                ++$cellIndex;
                while ( ($occupied[$section][$column] ?? 0) >= $rowIndex ) {
                    ++$column;
                }
                $colspan = max(1, min(1000, (int) $cell->getAttribute('colspan')));
                $rowspan = max(1, min(65534, (int) $cell->getAttribute('rowspan')));
                $width = self::widthHint($cell) ?? (1 === $colspan ? ($columns[$column] ?? null) : null);
                $cellSelector = 'table>' . $section . '>tr:nth-child(' . $rowIndex . ')>:nth-child(' . $cellIndex . ')';
                if ( null !== $width ) {
                    $rules[$cellSelector][] = 'width:' . $width;
                }
                $cellHeight = self::lengthHint($cell, 'height');
                if ( null !== $cellHeight ) {
                    $rules[$cellSelector][] = 'height:' . $cellHeight;
                }
                $cellBackground = self::backgroundHint($cell);
                if ( null !== $cellBackground ) {
                    $rules[$cellSelector][] = $cellBackground;
                }
                for ( $i = 0; $i < $colspan; ++$i ) {
                    $occupied[$section][$column++] = $rowIndex + $rowspan - 1;
                }
            }
        }
        if ( array() === $rules ) {
            return;
        }
        $marker = $this->authorSelectorProjections()->ensureTableMarker(SourceDom::sourceElementIdentity($table), $table);
        $css = array();
        foreach ( $rules as $selector => $declarations ) {
            $css[] = ':where(.' . $marker . '>' . $selector . '){' . implode(';', $declarations) . '}';
        }
        // The first, lowest-priority layer also lets layered author rules win;
        // zero specificity alone only handles rules in the same layer.
        $this->layoutGeometry()->appendRule($marker, '@layer blocks-engine-presentational-hints{' . implode("\n", $css) . '}');
    }

    private static function backgroundHint(DOMElement $element): ?string
    {
        $color = CssColor::legacy($element->getAttribute('bgcolor'));
        return null === $color ? null : 'background-color:' . $color;
    }

    private static function widthHint(DOMElement $element): ?string
    {
        return self::lengthHint($element, 'width');
    }

    private static function lengthHint(DOMElement $element, string $attribute): ?string
    {
        $value = trim($element->getAttribute($attribute));
        if ( 1 !== preg_match('/^(?:\d+(?:\.\d+)?|\.\d+)(%|px)?$/i', $value, $match) ) {
            return null;
        }
        return isset($match[1]) ? strtolower($value) : $value . 'px';
    }

    private function registerTableCellGeometry(DOMElement $table): void
    {
        $rules = array();
        // A table's height is a minimum in its formatting context. Putting it
        // on core/table's scrolling figure instead would clip overflowing rows.
        $height = trim((string) (SourceDeclarations::inline($table)['height'] ?? ''));
        $height = trim((string) preg_replace('/\s*!\s*important\s*$/i', '', $height));
        if ( '' !== $height && 1 !== preg_match('/[{};<>]/', $height) ) {
            $marker = $this->authorSelectorProjections()->ensureTableMarker(SourceDom::sourceElementIdentity($table), $table);
            $this->layoutGeometry()->appendRule($marker, '.' . $marker . '>table{height:' . $height . ' !important}');
        }
        $sectionRows = array( 'thead' => 0, 'tbody' => 0, 'tfoot' => 0 );
        foreach ( $table->getElementsByTagName('tr') as $row ) {
            if ( ! $row instanceof DOMElement || ! SourceDom::belongsToTable($row, $table) ) {
                continue;
            }
            $section = SourceDom::closestTagName($row);
            $section = isset($sectionRows[$section]) ? $section : 'tbody';
            $rowIndex = ++$sectionRows[$section];
            $cellIndex = 0;
            foreach ( $row->childNodes as $cell ) {
                if ( ! $cell instanceof DOMElement || ! in_array(strtolower($cell->tagName), array( 'td', 'th' ), true) ) {
                    continue;
                }
                ++$cellIndex;
                $declarations = SourceDeclarations::inline($cell);
                $geometry = array();
                $width = trim((string) ($declarations['width'] ?? ''));
                if ( '' !== $width && preg_match('/^(?:\d+(?:\.\d+)?(?:%|px|em|rem|vw|ch)|calc\(.+\)|var\(.+\))$/i', $width) ) {
                    $geometry[] = 'width:' . $width . '!important';
                }
                $padding = array( 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left' );
                foreach ( $padding as $property ) {
                    $value = trim((string) ($declarations[$property] ?? ''));
                    if ( '' !== $value && preg_match('/^(?:-?\d+(?:\.\d+)?(?:px|em|rem|%|vw|vh|ch)?)(?:\s+-?\d+(?:\.\d+)?(?:px|em|rem|%|vw|vh|ch)?){0,3}$/i', $value) ) {
                        $geometry[] = $property . ':' . $value . '!important';
                    }
                }
                // core/table cells have no style attribute: the rest of the
                // cell's inline presentation keeps its inline precedence here.
                $presentation = $this->styleResolver->stylesheetRuleAnalyzer()->safeVisualDeclarations($declarations);
                if ( isset($declarations['vertical-align']) ) {
                    $presentation['vertical-align'] = $declarations['vertical-align'];
                }
                foreach ( array_diff_key($presentation, array_flip(array_merge(array( 'width' ), $padding))) as $property => $value ) {
                    $value = trim((string) preg_replace('/\s*!\s*important\s*$/i', '', (string) $value));
                    if ( '' !== $value && 1 !== preg_match('/[{};<>]/', $value) ) {
                        $geometry[] = $property . ':' . $value . '!important';
                    }
                }
                if ( array() !== $geometry ) {
                    $rules[] = $section . '>tr:nth-child(' . $rowIndex . ')>' . strtolower($cell->tagName) . ':nth-child(' . $cellIndex . '){' . implode(';', $geometry) . '}';
                }
            }
        }
        if ( array() === $rules ) {
            return;
        }

        $path = SourceDom::sourceElementIdentity($table);
        $marker = $this->authorSelectorProjections()->ensureTableMarker($path, $table);
        $scopedRules = array_map(static fn (string $rule): string => '.' . $marker . '>table>' . $rule, $rules);
        $this->layoutGeometry()->appendRule($marker, implode("\n", $scopedRules));
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function tableCells(DOMElement $row): array
    {
        $cells = array();
        $sourceMarkupMutated = false;
        foreach ( $row->childNodes as $cell ) {
            if ( ! $cell instanceof DOMElement || ! in_array(strtolower($cell->tagName), array( 'td', 'th' ), true) ) {
                continue;
            }
            foreach ( $cell->getElementsByTagName('*') as $descendant ) {
                if ( ! $descendant instanceof DOMElement ) {
                    continue;
                }
                $sourceTagName = strtolower($descendant->tagName);
                $sourceTagMarker = $this->authorSelectorProjections()->tagMarker($sourceTagName);
                if ( '' !== $sourceTagMarker ) {
                    $descendant->setAttribute('class', SourceDom::mergeClassNames(SourceDom::attr($descendant, 'class'), $sourceTagMarker));
                    $sourceMarkupMutated = true;
                }
            }
            $entry = array(
                'content' => $this->cellContent($cell),
                'tag'     => strtolower($cell->tagName),
            );
            // core/table cells carry their own spans, so merged and ragged
            // rows stay one editable table.
            foreach ( array( 'colspan', 'rowspan' ) as $span ) {
                $value = trim(SourceDom::attr($cell, $span));
                if ( 1 === preg_match('/^[1-9][0-9]*$/', $value) && '1' !== $value ) {
                    $entry[$span] = $value;
                }
            }
            $cells[] = $entry;
        }
        if ( $sourceMarkupMutated ) {
            $this->onSourceMarkupMutated();
        }
        return $cells;
    }

    /**
     * A cell is RichText, and core/table has no cell colour support. As for an
     * image caption, the colour an author rule paints on the cell or on its
     * inline elements moves to an inline colour mark, so the cell's text
     * colour has a native owner instead of a stylesheet rule that silently
     * overrides the colour control of the block around the table.
     */
    private function cellContent(DOMElement $cell): string
    {
        return null === $this->ownedTextColorMarkup
            ? SourceDom::innerHtml($cell)
            : (string) ($this->ownedTextColorMarkup)($cell, false, true);
    }

    private function layoutGeometry(): LayoutGeometryState
    {
        return $this->session->layoutGeometryState();
    }

    private function sourceStyles(): SourceStyleResolutionState
    {
        return $this->session->sourceStyleResolutionState();
    }

    private function authorSelectorProjections(): AuthorSelectorProjectionState
    {
        return $this->session->authorSelectorProjectionState();
    }
}
