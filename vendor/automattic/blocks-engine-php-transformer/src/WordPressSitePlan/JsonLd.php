<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

use Automattic\BlocksEngine\PhpTransformer\Support\HtmlTagScanner;

/**
 * A document's JSON-LD. A script-free import removes the script tags and
 * carries the same records as `metadata.structured_data`.
 */
final class JsonLd
{
    /**
     * @param array<string,mixed> $document
     * @return list<mixed> Decoded records in document order.
     */
    public static function records(array $document): array
    {
        $html = is_string($document['html'] ?? null) ? $document['html'] : '';
        if ('' === trim($html) && is_string($document['block_markup'] ?? null)) $html = $document['block_markup'];
        $records = array();
        foreach (HtmlTagScanner::scan($html, 'script') as $script) {
            if ('application/ld+json' === strtolower(trim(HtmlTagScanner::attribute($script['tag'], 'type')))) $records[] = json_decode($script['content'], true);
        }
        // Metadata repeats the scripts of a document that still has them.
        if (array() !== $records) return $records;
        $carried = $document['metadata']['structured_data'] ?? null;
        foreach (is_array($carried) ? $carried : array() as $record) {
            if (is_array($record) && 'application/ld+json' === ($record['type'] ?? null)) $records[] = $record['data'] ?? null;
        }
        return $records;
    }
}
