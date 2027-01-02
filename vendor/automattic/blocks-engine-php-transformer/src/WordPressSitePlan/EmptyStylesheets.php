<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan;

/**
 * Stylesheets projection emptied. Dead selectors, absent carriers and the
 * @font-face rules theme.json now registers can consume a sheet's last rule;
 * writing and enqueueing it then costs a request that styles nothing.
 */
final class EmptyStylesheets
{
    /** @param array<string,mixed> $asset */
    public static function isEmpty(array $asset): bool
    {
        return 'css' === ($asset['kind'] ?? null) && is_string($asset['content'] ?? null) && '' === trim($asset['content']) && !isset($asset['payload_reference']);
    }

    /**
     * Writing a sheet canonicalizes it and can still drop rules: a face whose
     * local font source is missing goes, and a font sheet holding only such
     * faces is written empty. A row whose write came out empty takes the
     * written bytes, so its bytes and hashes describe what is written and
     * isEmpty() judges the same thing the write delivers.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $writes Theme asset writes of $assets.
     * @return array<int,array<string,mixed>>
     */
    public static function describingWrites(array $assets, array $writes): array
    {
        $stylesheets = array_fill_keys(array_column(array_filter($assets, static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null)), 'target_path'), true);
        $written = self::writtenText($writes, $stylesheets);
        foreach ($assets as &$asset) {
            if ('css' !== ($asset['kind'] ?? null) || isset($asset['payload_reference']) || self::isEmpty($asset)) continue;
            $text = $written[$asset['target_path'] ?? ''] ?? null;
            if (is_string($text) && '' === trim($text)) $asset = CompiledAssets::withRewrittenTextContent($asset, $text);
        }
        unset($asset);
        return $assets;
    }

    /**
     * An `@import` of an empty sheet loads nothing, so it goes from the
     * importer's written bytes, and the importer describes those bytes. An
     * importer that held only such imports is empty in turn, so this runs to
     * a fixed point: a sheet of `@import`s whose targets all emptied ends up
     * with no consumers, and elide() can drop the whole chain. An import that
     * declares a cascade layer still orders that layer, so it stays.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $writes Theme asset writes of $assets.
     * @return array{assets:array<int,array<string,mixed>>,writes:array<int,array<string,mixed>>}
     */
    public static function withoutEmptyImports(array $assets, array $writes): array
    {
        $writeIndex = array();
        foreach ($writes as $index => $write) if ('theme_asset' === ($write['kind'] ?? null) && 'utf8' === ($write['payload']['encoding'] ?? null) && is_string($write['target_path'] ?? null)) $writeIndex[$write['target_path']] = $index;
        do {
            $assets = self::withoutEmptyParts($assets);
            $delivering = self::delivering($assets);
            $empty = array();
            foreach ($assets as $asset) if (self::isEmpty($asset) && is_string($asset['token'] ?? null) && !self::delivers($asset, $delivering)) $empty[$asset['token']] = true;
            $changed = false;
            foreach ($assets as &$asset) {
                $index = $writeIndex[$asset['target_path'] ?? ''] ?? null;
                if (array() === $empty || 'css' !== ($asset['kind'] ?? null) || null === $index || self::isEmpty($asset)) continue;
                $text = $writes[$index]['payload']['data'];
                $kept = self::withoutImports($text, $empty);
                if ($kept === $text) continue;
                $writes[$index] = PlanWrites::inline('theme_asset', $writes[$index]['target_path'], $kept, $writes[$index]['source_path'], 'utf8');
                $asset = CompiledAssets::withRewrittenTextContent($asset, $kept);
                $changed = true;
            }
            unset($asset);
        } while ($changed);
        return array('assets' => $assets, 'writes' => $writes);
    }

    /** @param array<string,true> $tokens @return string $css without its leading `@import`s of those tokens. */
    private static function withoutImports(string $css, array $tokens): string
    {
        if (false === stripos($css, '@import')) return $css;
        $output = '';
        $offset = 0;
        // Imports precede every rule but @charset and @layer statements. A
        // statement's only braces are the plan's reference tokens.
        while (preg_match('/\G(?:\s+|\/\*.*?\*\/|(?:@(?:charset|layer)\s|' . \Automattic\BlocksEngine\PhpTransformer\Css\CssImport::PREFIX . ')(?:[^;{]|\{\{[^{}]*\}\})*;)/As', $css, $match, 0, $offset)) {
            $offset += strlen($match[0]);
            $import = preg_match('/^' . \Automattic\BlocksEngine\PhpTransformer\Css\CssImport::PREFIX . '(?:url\(\s*)?(["\']?)' . preg_quote(WordPressSitePlan::TOKEN_PREFIX, '/') . '([^}]+)\}\}\1\s*\)?([^;]*);$/is', $match[0], $parts);
            if (1 === $import && isset($tokens[$parts[2]]) && !preg_match('/\blayer\b/i', $parts[3])) continue;
            $output .= $match[0];
        }
        $output .= substr($css, $offset);
        return '' === trim($output) ? '' : $output;
    }

    /**
     * Empty stylesheet writes: theme asset writes of a stylesheet asset whose
     * written text holds nothing but whitespace.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<int,array<string,mixed>> $writes
     */
    public static function countWrites(array $assets, array $writes): int
    {
        $stylesheets = array_fill_keys(array_column(array_filter($assets, static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null)), 'target_path'), true);
        return count(array_filter(self::writtenText($writes, $stylesheets), static fn(string $text): bool => '' === trim($text)));
    }

    /** @param array<int,array<string,mixed>> $assets @return array<int,array<string,mixed>> */
    private static function withoutEmptyParts(array $assets): array
    {
        $empty = array();
        foreach ($assets as $asset) if (self::isEmpty($asset)) $empty[$asset['target_path']] = true;
        $owners = array();
        $prune = static function (array $asset) use (&$prune, &$owners, $empty): array {
            if (isset($asset['stylesheet_parts'])) {
                $asset['stylesheet_parts'] = array_values(array_filter($asset['stylesheet_parts'], static fn(string $path): bool => !isset($empty[$path])));
                if (array() === $asset['stylesheet_parts']) {
                    unset($asset['stylesheet_parts']);
                    $asset = CompiledAssets::withRewrittenTextContent($asset, '');
                }
            }
            if (isset($asset['stylesheet_replays'])) {
                $replays = array();
                foreach ($asset['stylesheet_replays'] as $replay) {
                    $replay = $prune($replay);
                    if (self::isEmpty($replay) && !isset($replay['stylesheet_parts'])) $owners[] = $replay;
                    else $replays[] = $replay;
                }
                unset($asset['stylesheet_replays']);
                if (array() !== $replays) $asset['stylesheet_replays'] = $replays;
            }
            return $asset;
        };
        $assets = array_map($prune, $assets);
        // An empty resource must not survive just to host replay metadata.
        // Move each occurrence to its first remaining resource; an exhausted
        // owner becomes an ordinary empty sheet, subject to the usual rules.
        $byTarget = array();
        foreach ($assets as $index => $asset) $byTarget[$asset['target_path']] = $index;
        foreach ($assets as &$asset) {
            if (!self::isEmpty($asset) || !isset($asset['stylesheet_replays'])) continue;
            array_push($owners, ...$asset['stylesheet_replays']);
            unset($asset['stylesheet_replays']);
        }
        unset($asset);
        foreach ($owners as $owner) {
            $target = $owner['stylesheet_parts'][0] ?? null;
            if (null !== $target && isset($byTarget[$target])) $assets[$byTarget[$target]]['stylesheet_replays'][] = $owner;
            else $assets[] = $owner;
        }
        return $assets;
    }

    /** @param array<int,array<string,mixed>> $assets @return array<string,true> Sheets another asset delivers through. */
    private static function delivering(array $assets): array
    {
        $delivering = array();
        // Replays own delivery references just like top-level assets.
        $owners = array_values($assets);
        while (array() !== $owners) {
            $asset = array_pop($owners);
            if (is_string($asset['stylesheet_parent'] ?? null)) $delivering['source:' . $asset['stylesheet_parent']] = true;
            foreach ($asset['stylesheet_parts'] ?? array() as $path) $delivering['target:' . $path] = true;
            foreach ($asset['stylesheet_replays'] ?? array() as $replay) $owners[] = $replay;
        }
        return $delivering;
    }

    /** @param array<string,mixed> $asset @param array<string,true> $delivering */
    private static function delivers(array $asset, array $delivering): bool
    {
        return isset($asset['stylesheet_parts']) || isset($asset['stylesheet_replays']) || isset($delivering['source:' . ($asset['source_path'] ?? '')]) || isset($delivering['target:' . ($asset['target_path'] ?? '')]);
    }

    /** @param array<int,array<string,mixed>> $writes @param array<string,true> $targets @return array<string,string> Decoded stylesheet writes, by target. */
    private static function writtenText(array $writes, array $targets): array
    {
        $text = array();
        foreach ($writes as $write) {
            if (!isset($targets[$write['target_path'] ?? ''])) continue;
            $data = self::writeText($write);
            if (null !== $data) $text[$write['target_path']] = $data;
        }
        return $text;
    }

    /** @param array<string,mixed> $write */
    private static function writeText(array $write): ?string
    {
        if ('theme_asset' !== ($write['kind'] ?? null) || !is_string($write['payload']['data'] ?? null)) return null;
        $data = $write['payload']['data'];
        $text = match ($write['payload']['encoding'] ?? null) {
            'base64' => base64_decode($data, true),
            'utf8' => $data,
            default => false,
        };
        return false === $text ? null : $text;
    }

    /** @param array<string,int> $counts */
    private static function countReferences(string $text, array &$counts): void
    {
        if (!str_contains($text, WordPressSitePlan::TOKEN_PREFIX)) return;
        foreach ($counts as $reference => &$count) $count += substr_count($text, $reference);
        unset($count);
    }

    /**
     * Drop each empty stylesheet whose removal leaves delivery unchanged,
     * together with the head link declarations naming it. A sheet stays when
     * anything else names its token (an @import, a runtime declaration), when
     * another asset delivers through it (a slice's parent, a part or replay
     * owner), or when dropping it would change which documents the bootstrap's
     * route table selects or where any other sheet is enqueued.
     *
     * @param array<int,array<string,mixed>> $assets
     * @param array<string,list<array<string,mixed>>> $documentSets Emitted documents by kind; their head links may name a sheet.
     * @param array<int,array<string,mixed>> $pages
     * @param array<int,array<string,mixed>> $rootDocuments
     * @param string $consumers Serialized declarations outside the documents that may name an asset token.
     * @param array<int,array<string,mixed>> $writes Theme asset writes of $assets.
     * @return array{assets:array<int,array<string,mixed>>,document_sets:array<string,list<array<string,mixed>>>,tokens:array<string,true>}
     */
    public static function elide(array $assets, array $documentSets, array $pages, array $rootDocuments, string $consumers, array $writes = array()): array
    {
        $assets = self::withoutEmptyParts($assets);
        $unchanged = array('assets' => $assets, 'document_sets' => $documentSets, 'tokens' => array());
        $delivering = self::delivering($assets);
        $stylesheets = array();
        foreach ($assets as $asset) if ('css' === ($asset['kind'] ?? null) && is_string($asset['source_path'] ?? null)) $stylesheets[$asset['source_path']] = true;
        $candidates = array();
        foreach ($assets as $index => $asset) {
            // Another source reference (an @import in a document) resolves to
            // the sheet when that document is written. A stylesheet's own
            // reference is counted below in its written bytes.
            $countable = array() === array_filter(is_array($asset['references'] ?? null) ? $asset['references'] : array(), static fn(mixed $reference): bool => !is_array($reference) || ('link' !== ($reference['element'] ?? null) && !(in_array($reference['context'] ?? null, array('css-import', 'css-url'), true) && isset($stylesheets[$reference['source_path'] ?? '']))));
            if (!self::isEmpty($asset) || !$countable || !is_string($asset['token'] ?? null) || self::delivers($asset, $delivering)) continue;
            $candidates[$index] = WordPressSitePlan::TOKEN_PREFIX . $asset['token'] . '}}';
        }
        if (array() === $candidates) return $unchanged;

        // Only a sheet's own head link declarations may name it.
        $links = array_fill_keys($candidates, 0);
        foreach ($documentSets as $documents) foreach ($documents as $document) foreach ($document['document_metadata']['links'] ?? array() as $link) {
            if (is_array($link) && isset($links[$link['asset_reference'] ?? ''])) ++$links[$link['asset_reference']];
        }
        // Writing resolves a sheet's source URLs to tokens: its written bytes
        // name every sheet it imports.
        // Count each input separately. A complete token cannot cross a JSON
        // document boundary or the newline between assets. In particular, do
        // not assemble a second copy of all written asset bytes to scan them.
        $counts = array_fill_keys(array_keys($links), 0);
        self::countReferences($consumers, $counts);
        foreach ($documentSets as $documents) foreach ($documents as $document) {
            $encoded = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (false === $encoded) return $unchanged;
            self::countReferences($encoded, $counts);
            unset($encoded);
        }
        $byTarget = array();
        foreach ($writes as $write) {
            if ('theme_asset' === ($write['kind'] ?? null) && is_string($write['target_path'] ?? null)) $byTarget[$write['target_path']][] = $write;
        }
        foreach ($assets as $asset) {
            $text = null;
            foreach (array_reverse($byTarget[$asset['target_path'] ?? ''] ?? array()) as $write) {
                $text = self::writeText($write);
                if (null !== $text) break;
            }
            self::countReferences($text ?? (is_string($asset['content'] ?? null) ? $asset['content'] : ''), $counts);
            unset($text);
        }
        $candidates = array_filter($candidates, static fn(string $reference): bool => $counts[$reference] === $links[$reference]);
        if (array() === $candidates) return $unchanged;

        $delivery = static function (array $kept) use ($pages, $rootDocuments): array {
            return ThemeBootstrap::stylesheetDelivery(array_values($kept), $pages, $rootDocuments);
        };
        $expected = static function (array $before, array $elided): array {
            $targets = array_fill_keys(array_column($elided, 'target_path'), true);
            $before['enqueues'] = array_values(array_filter($before['enqueues'], static fn(array $enqueue): bool => !isset($targets[$enqueue['target_path']])));
            return $before;
        };
        $before = $delivery($assets);
        $kept = $assets;
        $elided = array_intersect_key($assets, $candidates);
        if ($expected($before, $elided) === $delivery(array_diff_key($assets, $candidates))) {
            $kept = array_diff_key($assets, $candidates);
        } else {
            // Some sheet still carries route selection: decide one at a time.
            $elided = array();
            foreach (array_keys($candidates) as $index) {
                $trial = $kept;
                unset($trial[$index]);
                if ($expected($before, $elided + array($index => $assets[$index])) !== $delivery($trial)) continue;
                $kept = $trial;
                $elided[$index] = $assets[$index];
            }
        }
        if (array() === $elided) return $unchanged;

        $tokens = array();
        foreach ($elided as $index => $asset) $tokens[$asset['token']] = true;
        $references = array_fill_keys(array_intersect_key($candidates, $elided), true);
        foreach ($documentSets as &$documents) foreach ($documents as &$document) {
            if (!is_array($document['document_metadata']['links'] ?? null)) continue;
            $declarations = array_values(array_filter($document['document_metadata']['links'], static fn(mixed $link): bool => !is_array($link) || !isset($references[$link['asset_reference'] ?? ''])));
            // Declarations are numbered by position; the survivors close ranks.
            foreach ($declarations as $order => &$declaration) if (is_array($declaration)) $declaration['order'] = $order;
            unset($declaration);
            $document['document_metadata']['links'] = $declarations;
        }
        unset($documents, $document);
        return array('assets' => array_values($kept), 'document_sets' => $documentSets, 'tokens' => $tokens);
    }
}
