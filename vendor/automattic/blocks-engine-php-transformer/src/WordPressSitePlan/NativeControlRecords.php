<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

/** @internal Bind render-time control metadata to the generated theme's import records. */
final class NativeControlRecords
{
    /** @param list<array<string,mixed>> $documents */
    public static function source(array $documents, string $blockName, string $key, string $filter): string
    {
        $records = array();
        $runtime = new Runtime();
        foreach ($documents as $document) {
            $markup = (string) ($document['canonical_block_markup'] ?? $document['block_markup'] ?? '');
            if (!str_contains($markup, $key)) continue;
            self::collect($runtime->parseBlocks($markup), $blockName, $key, $records);
        }
        return str_replace('__CONTROL_RECORDS__', var_export(array_values($records), true), $filter);
    }

    /** @param list<array<string,mixed>> $blocks @param array<string,array> $records */
    private static function collect(array $blocks, string $blockName, string $key, array &$records): void
    {
        foreach ($blocks as $block) {
            $attrs = $block['attrs']['metadata'][$key] ?? null;
            if ($blockName === ($block['blockName'] ?? null) && is_array($attrs)) {
                $record = array($attrs);
                if ('core/list' === $blockName) {
                    $options = array();
                    foreach ($block['innerBlocks'] ?? array() as $item) {
                        if ('core/list-item' === ($item['blockName'] ?? null)) $options[] = $item['attrs']['metadata']['blocksEngineSelectOption'] ?? array();
                    }
                    $record[] = $options;
                }
                $records[serialize($record)] = $record;
            }
            self::collect($block['innerBlocks'] ?? array(), $blockName, $key, $records);
        }
    }
}
