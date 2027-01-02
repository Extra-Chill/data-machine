<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements;

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;
use Automattic\BlocksEngine\PhpTransformer\Support\ArrayField;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

/**
 * Source ids of accordion panels, which WordPress replaces when it renders.
 *
 * core/accordion-item gives every panel a generated id to pair it with its
 * toggle, so an author rule naming the source id reaches nothing on the page.
 * The panel's editor anchor class carries the id, and releasing it projects
 * those rules onto the class as well
 * ({@see \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\ScopedAnchorSelectorProjection}).
 */
final class AccordionPanelIds
{
    /** @param array<int, array<string, mixed>> $blocks The final block tree. */
    public static function release(array $blocks, AuthorSelectorProjectionState $projections): void
    {
        foreach ( $blocks as $block ) {
            if ( ! is_array($block) ) {
                continue;
            }
            if ( 'core/accordion-panel' === ($block['blockName'] ?? null) ) {
                $className = ArrayField::array($block, 'attrs')['className'] ?? '';
                foreach ( preg_split('/\s+/', is_string($className) ? $className : '') ?: array() as $class ) {
                    $id = EngineMarker::editorAnchorId($class);
                    if ( null !== $id ) {
                        $projections->releaseId($id);
                    }
                }
            }
            self::release(ArrayField::array($block, 'innerBlocks'), $projections);
        }
    }
}
